<?php

declare(strict_types=1);

namespace support\crontab\process;

use Throwable;
use mon\log\Logger;
use mon\env\Config;
use RuntimeException;
use mon\thinkORM\ORM;
use Workerman\Worker;
use mon\util\Network;
use gaia\ProcessTrait;
use mon\util\Container;
use gaia\interfaces\ProcessInterface;
use Workerman\Connection\TcpConnection;
use gaia\crontab\driver\mixins\Variable;

/**
 * 异步处理定时任务进程
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0 2023-11-23
 */
class Task implements ProcessInterface
{
    use ProcessTrait, Variable;

    /**
     * 获取进程配置
     *
     * @return array
     */
    public static function getProcessConfig(): array
    {
        $config = Config::instance()->get('crontab.app.process.task', []);
        $config['count'] = $config['count'] == 0 ? \gaia\App::cpuCount() : $config['count'];
        return $config;
    }

    /**
     * 进程启动
     *
     * @param Worker $worker worker进程
     * @return void
     */
    public function onWorkerStart(Worker $worker)
    {
        // 日志通道初始化
        $log_channel = Config::instance()->get('crontab.app.log.channel', 'crontab');
        $log_config = Config::instance()->get('crontab.app.log.config', []);
        Logger::instance()->createChannel($log_channel, $log_config);
        Logger::instance()->setDefaultChannel($log_channel);

        // 定义数据库配置，自动识别是否已安装ORM库
        if (class_exists(ORM::class)) {
            ORM::register(true);
        }
    }


    /**
     * 当客户端通过连接发来数据时触发的回调函数
     *
     * @param TcpConnection $connection
     * @param string $data
     * @return void
     */
    public function onMessage(TcpConnection $connection, string $data)
    {
        // 存活判断
        if ($data == 'ping') {
            $connection->send('pong');
            return;
        }
        $event = json_decode($data, true);
        // 报文校验，非法报文直接返回错误信息
        if (!is_array($event) || !isset($event['type'])) {
            $connection->send(json_encode(['code' => 0, 'msg' => '非法的请求报文'], JSON_UNESCAPED_UNICODE));
            return;
        }
        switch ($event['type']) {
            case $this->getType('class'):
                // 类对象方法
                $result = $this->classHandler($event['data'] ?? []);
                break;
            case $this->getType('http'):
                // HTTP请求任务
                $result = $this->httpHandler($event['data'] ?? []);
                break;
            default:
                $result = ['code' => 0, 'msg' => '未支持的异步处理任务类型'];
                break;
        }

        $connection->send(json_encode($result, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 执行类对象方法
     *
     * @param array $class
     * @return array
     */
    protected function classHandler(array $class): array
    {
        $className = is_string($class['class'] ?? null) ? $class['class'] : '';
        $method = is_string($class['method'] ?? null) ? $class['method'] : '';
        if ($className === '' || !class_exists($className) || !method_exists($className, $method)) {
            return ['code' => 0, 'msg' => '对象或方法不存在'];
        }

        // 任务对象命名空间白名单校验，限制任务只能调用配置前缀下的类方法
        $prefix = (string) Config::instance()->get('crontab.app.class_prefix', '\\app\\crontab\\');
        if ($prefix !== '' && strpos($className, $prefix) !== 0) {
            return ['code' => 0, 'msg' => '不允许执行的任务对象: ' . $className];
        }

        try {
            $code = 1;
            $params = $class['params'] ?? [];
            $timeout = (int) Config::instance()->get('crontab.app.class_timeout', 300);
            $msg = $this->invokeTask([$className, $method], [$params], $timeout);
        } catch (Throwable $e) {
            $code = 0;
            $msg = 'Msg: ' . $e->getMessage() . ' , File: ' . $e->getFile() . ' , Line: ' . $e->getLine();
        }

        return ['code' => $code, 'msg' => $msg];
    }

    /**
     * 调用任务方法，支持超时中断
     *
     * @param array  $callback 任务回调，eg: [类名, 方法名]
     * @param array  $params   任务参数
     * @param integer $timeout 超时时间（秒），0则不限制，仅在安装pcntl扩展的环境下生效
     * @return mixed
     */
    protected function invokeTask(array $callback, array $params, int $timeout)
    {
        if ($timeout <= 0 || !function_exists('pcntl_alarm')) {
            return Container::instance()->invokeMethod($callback, $params);
        }

        // 注册SIGALRM超时中断，执行结束恢复默认处理，避免影响其他信号
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () {
            throw new RuntimeException('Task execution timeout');
        });
        pcntl_alarm($timeout);
        try {
            return Container::instance()->invokeMethod($callback, $params);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }
    }

    /**
     * 发起HTTP请求
     *
     * @param array $query
     * @return array
     */
    protected function httpHandler(array $query): array
    {
        if (!isset($query['url']) || empty($query['url'])) {
            return ['code' => 0, 'msg' => '请求地址不能为空'];
        }
        try {
            $method = $query['method'] ?? 'GET';
            $timeout = $query['timeout'] ?? 5;
            $ua = $query['ua'] ?? '';
            $data = $query['data'] ?? [];
            $sendData = [];
            foreach ($data as $v) {
                $sendData[$v['name']] = $v['value'];
            }
            $header = $query['header'] ?? [];
            $sendHeader = [];
            foreach ($header as $v) {
                $sendHeader[$v['name']] = $v['value'];
            }
            Network::sendHTTP($query['url'], $sendData, $method, $sendHeader, false, $timeout, $ua);
            // 发起网络请求不记录响应内容
            $code = 1;
            $msg = '发起HTTP请求成功';
        } catch (Throwable $e) {
            $code = 0;
            $msg = $e->getMessage();
        }

        return ['code' => $code, 'msg' => $msg];
    }
}
