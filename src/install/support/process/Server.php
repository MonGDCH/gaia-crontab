<?php

declare(strict_types=1);

namespace support\crontab\process;

use Throwable;
use mon\util\OS;
use mon\log\Logger;
use mon\env\Config;
use Workerman\Timer;
use mon\thinkORM\ORM;
use Workerman\Worker;
use gaia\ProcessTrait;
use gaia\crontab\TaskManage;
use app\service\RedisService;
use Workerman\Crontab\Crontab;
use gaia\interfaces\ProcessInterface;
use Workerman\Connection\TcpConnection;
use gaia\crontab\driver\mixins\Variable;
use Workerman\Connection\AsyncTcpConnection;

/**
 * 定时任务服务进程
 *
 * Class Server
 * @author Mon <985558837@qq.com>
 * @copyright Gaia
 * @version 1.0.0 2023-11-23
 */
class Server implements ProcessInterface
{
    use ProcessTrait, Variable;

    /**
     * 任务池
     * 
     * @var array
     */
    protected $pool = [];

    /**
     * 业务锁有效时间
     * 
     * @var integer
     */
    protected $lock_expires = 600;

    /**
     * 业务锁缓存前缀
     *
     * @var string
     */
    protected $lock_prefix = 'mon_crontab_';

    /**
     * 允许指令调用调用方法名
     *
     * @var array
     */
    protected $allow_fn = ['reload', 'getPool'];

    /**
     * 获取进程配置
     *
     * @return array
     */
    public static function getProcessConfig(): array
    {
        $config = Config::instance()->get('crontab.app.process.server', []);
        // 服务主进程承载任务池与业务锁，必须单进程运行，强制覆盖配置
        $config['count'] = 1;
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
        // 配置信息
        $this->lock_expires = Config::instance()->get('crontab.app.lock_expire', 600);
        $this->lock_prefix = Config::instance()->get('crontab.app.lock_prefix', 'mon_crontab_');
        // 日志通道初始化
        $log_channel = Config::instance()->get('crontab.app.log.channel', 'crontab');
        $log_config = Config::instance()->get('crontab.app.log.config', []);
        Logger::instance()->createChannel($log_channel, $log_config);
        Logger::instance()->setDefaultChannel($log_channel);

        // 定义数据库配置，自动识别是否已安装ORM库
        if (class_exists(ORM::class)) {
            ORM::register(true);
        }

        // 初始化加载现有启动的定时任务
        $taskList = TaskManage::instance()->getTaskList();
        foreach ($taskList as $item) {
            $this->runTask($item['id']);
        }

        // 定期续期服务锁：进程长期运行时避免锁过期后被其他实例重复加载任务
        // 锁均带 EX TTL，异常残留的锁会自动过期，无需启动时批量删除（多机部署下批量删除会误删其他实例的锁）
        $renewInterval = max(1, (int) ($this->lock_expires / 2));
        Timer::add($renewInterval, function () {
            foreach ($this->pool as $item) {
                $this->renewServerLock($item);
            }
        });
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

        $data = json_decode($data, true);
        if ($data && isset($data['fn']) && in_array($data['fn'], $this->allow_fn)) {
            $params = $data['data'] ?? [];
            $connection->send(call_user_func([$this, $data['fn']], $params));
            return;
        }

        $connection->send('Not support fn');
    }

    /**
     * 重载任务
     *
     * @param string|array $data    任务ID列表
     * @return string
     */
    protected function reload($data)
    {
        if (is_string($data)) {
            $data = explode(',', $data);
        }

        foreach ($data as $id) {
            // 先删除原任务
            if (isset($this->pool[$id])) {
                $this->pool[$id]['crontab']->destroy();
                unset($this->pool[$id]);
            }

            $this->runTask($id);
        }

        return json_encode(['code' => 1, 'msg' => 'ok'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 获取任务池数据
     *
     * @return string
     */
    protected function getPool()
    {
        $data = [];
        foreach ($this->pool as $item) {
            $data[] = [
                'id'            => $item['id'],
                'type'          => $item['type'],
                'title'         => $item['title'],
                'target'        => $item['target'],
                'rule'          => $item['rule'],
                'params'        => $item['params'],
                'singleton'     => $item['singleton'],
                'create_time'   => $item['create_time'],
                'running_times' => $item['running_times'],
                'last_running_time' => $item['last_running_time']
            ];
        }
        return json_encode(['code' => 1, 'msg' => 'ok', 'data' => $data], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 运行定时任务
     *
     * @param mixed $id
     * @return string
     */
    protected function runTask($id)
    {
        $data = TaskManage::instance()->getTask($id);
        if ($data && $this->runOnOneServer($data)) {
            $classKey = $this->getType('class');
            $httpKey = $this->getType('http');
            // 处理定时任务
            if (in_array($data['type'], [$classKey, $httpKey])) {
                // 创建定时任务，引用自身实例，用于识别已销毁任务残留的定时器回调
                $crontab = null;
                $crontab = new Crontab($data['rule'], function () use ($data, $classKey, $httpKey, &$crontab) {
                    // 任务已被销毁（单次任务执行完成、重载、禁用）时，忽略本分钟内已排队的残留回调
                    if (!isset($this->pool[$data['id']]) || $this->pool[$data['id']]['crontab'] !== $crontab) {
                        return;
                    }

                    $time = date('Y-m-d H:i:s', time());

                    // 获取投递任务信息
                    $deliveryData = [];
                    switch ($data['type']) {
                        case $classKey:
                            // 对象方法调用
                            $class = trim($data['target']);
                            if ($class && strpos($class, '@') !== false) {
                                list($class, $method) = explode('@', $class, 2);
                            } else {
                                $method = 'handler';
                            }
                            $deliveryData = [
                                'class'     => $class,
                                'method'    => $method,
                                'params'    => [],
                            ];
                            break;
                        case $httpKey:
                            // URL网络请求
                            $url = trim($data['target']);
                            $params = $data['params'] ?? [];
                            $method = $params['method'] ?? 'GET';
                            $header = $params['header'] ?? [];
                            $timeout = $params['timeout'] ?? 5;
                            $ua = $params['ua'] ?? '';
                            $deliveryData = [
                                'url'       => $url,
                                'method'    => $method,
                                'header'    => $header,
                                'timeout'   => $timeout,
                                'ua'        => $ua,
                                'data'      => $params['data'] ?? []
                            ];
                            break;
                    }

                    // 触发时获取任务锁，保证任务同一时刻只会被一个实例执行
                    if (!$this->runInSingleton($data)) {
                        Logger::instance()->channel()->info('Task[' . $data['id'] . '] ' . $data['title'] . ' is running on another server, skip');
                        return;
                    }

                    try {
                        // 异步处理任务，任务锁在投递结果返回后释放
                        $sendData = ['type' => $data['type'], 'data' => $deliveryData];
                        $this->delivery($sendData, $data);
                    } catch (Throwable $e) {
                        // 投递失败仅记录日志并释放任务锁，不向外抛出异常，避免中断定时器
                        Logger::instance()->channel()->error('Delivery crontab task error: ' . $e->getMessage());
                        RedisService::instance()->delete($this->getTaskLockName($data));
                    }
                    // 处理单次运行
                    $this->isSingleton($data);

                    // 记录日志，这里不使用事务，不判断结果，因为日志记录失败不会影响任务执行
                    TaskManage::instance()->updateTaskRunning($data['id'], $time);
                    if (isset($this->pool[$data['id']])) {
                        $this->pool[$data['id']]['last_running_time'] = $time;
                        $this->pool[$data['id']]['running_times']++;
                    }
                });
                // 注册定时任务池
                $this->pool[$data['id']] = [
                    'id'            => $data['id'],
                    'type'          => $data['type'],
                    'title'         => $data['title'],
                    'target'        => $data['target'],
                    'rule'          => $data['rule'],
                    'params'        => $data['params'],
                    'singleton'     => $data['singleton'],
                    'create_time'   => date('Y-m-d H:i:s', time()),
                    'running_times' => 0,
                    'last_running_time' => '',
                    'crontab'       => $crontab
                ];
            }
        }
    }

    /**
     * 投递到异步进程
     *
     * @param array $data   投递数据
     * @param array $task   任务信息
     * @return void
     */
    protected function delivery(array $data, array $task): void
    {
        $startTime = microtime(true);
        $now = date('Y-m-d H:i:s', time());
        $lockName = $this->getTaskLockName($task);
        // 是否已处理，避免 onError/onClose 重复处理
        $handled = false;
        $conn = new AsyncTcpConnection(Config::instance()->get('crontab.app.process.task.listen'));
        $conn->onConnect = function (AsyncTcpConnection $conn) use ($data) {
            $conn->send(json_encode($data, JSON_UNESCAPED_UNICODE));
        };
        $conn->onMessage = function (AsyncTcpConnection $conn, $result) use ($startTime, $task, $now, $lockName, &$handled) {
            $handled = true;
            $endTime = microtime(true);
            // 断开链接
            $conn->close();
            // 任务执行完成，释放任务锁
            RedisService::instance()->delete($lockName);
            // 异步处理响应结果
            Logger::instance()->channel()->info($result);
            // 记录运行日志
            $info = json_decode($result, true);
            $result = '';
            if (isset($info['msg'])) {
                if (is_array($info['msg'])) {
                    $result = json_encode($info['msg'], JSON_UNESCAPED_UNICODE);
                }
                if (is_string($info['msg'])) {
                    $result = $info['msg'];
                }
            }
            TaskManage::instance()->recordTaskLog([
                'crontab_id'    => $task['id'],
                'running_time'  => round($endTime - $startTime, 6),
                'run_time'      => $now,
                'status'        => $info['code'] ?? 0,
                'result'        => $result,
                'target'        => $task['target'],
                'params'        => $task['params'] ? json_encode($task['params'], JSON_UNESCAPED_UNICODE) : ''
            ]);
        };
        $conn->onError = function (AsyncTcpConnection $conn, $code, $msg) use ($startTime, $task, $now, $lockName, &$handled) {
            if ($handled) {
                return;
            }
            $handled = true;
            $conn->close();
            // 投递失败，释放任务锁并记录失败日志，避免任务静默丢失
            RedisService::instance()->delete($lockName);
            Logger::instance()->channel()->error('Delivery crontab task failed, code: ' . $code . ', msg: ' . $msg);
            $this->recordFailLog($task, $now, $startTime, 'Delivery error: ' . $msg);
        };
        $conn->onClose = function (AsyncTcpConnection $conn) use ($startTime, $task, $now, $lockName, &$handled) {
            if ($handled) {
                return;
            }
            $handled = true;
            // 未收到响应即断开，任务结果未知，释放任务锁并记录失败日志
            RedisService::instance()->delete($lockName);
            Logger::instance()->channel()->error('Delivery crontab task closed without response');
            $this->recordFailLog($task, $now, $startTime, 'Task process closed without response');
        };
        $conn->connect();
    }

    /**
     * 记录任务投递失败日志
     *
     * @param array  $task      任务信息
     * @param string $runTime   任务触发时间
     * @param float  $startTime 投递开始时间
     * @param string $result    失败描述
     * @return void
     */
    protected function recordFailLog(array $task, string $runTime, float $startTime, string $result): void
    {
        TaskManage::instance()->recordTaskLog([
            'crontab_id'    => $task['id'],
            'running_time'  => round(microtime(true) - $startTime, 6),
            'run_time'      => $runTime,
            'status'        => 0,
            'result'        => $result,
            'target'        => $task['target'],
            'params'        => $task['params'] ? json_encode($task['params'], JSON_UNESCAPED_UNICODE) : ''
        ]);
    }

    /**
     * 处理单次任务
     *
     * @param array $crontab
     * @return void
     */
    protected function isSingleton(array $crontab)
    {
        if ($crontab['singleton'] == $this->getSingleton('once') && isset($this->pool[$crontab['id']])) {
            $this->pool[$crontab['id']]['crontab']->destroy();
            unset($this->pool[$crontab['id']]);
            // 更新任务状态
            TaskManage::instance()->finishSingletonTask($crontab['id']);
        }
    }

    /**
     * 续期服务锁，锁丢失时尝试重新持有
     *
     * @param array $crontab
     * @return void
     */
    protected function renewServerLock(array $crontab): void
    {
        $lockName = $this->getServerLockName($crontab);
        $identity = $this->getServerIdentity();
        $redis = RedisService::instance();
        if ($redis->get($lockName) === $identity) {
            // 仍是本实例持有时续期
            if (method_exists($redis, 'expire')) {
                $redis->expire($lockName, $this->lock_expires);
            }
            return;
        }

        // 锁已过期或被误删，尝试重新持有；持有失败说明其他实例已接管，等待触发时的任务锁兜底
        $redis->set($lockName, $identity, ['NX', 'EX' => $this->lock_expires]);
    }

    /**
     * 处理单一服务运行，服务实例永远只会同时加载运行1个
     *
     * @param array $crontab
     * @return boolean
     */
    protected function runOnOneServer(array $crontab): bool
    {
        $lockName = $this->getServerLockName($crontab);
        $identity = $this->getServerIdentity();
        $result = RedisService::instance()->set($lockName, $identity, ['NX', 'EX' => $this->lock_expires]);
        if ($result) {
            return true;
        }

        return RedisService::instance()->get($lockName) === $identity;
    }

    /**
     * 解决任务的并发执行问题，任务每次触发时只会被一个实例执行
     *
     * @param array $crontab
     * @return bool
     */
    protected function runInSingleton(array $crontab): bool
    {
        $lockName = $this->getTaskLockName($crontab);
        if (RedisService::instance()->exists($lockName) || !RedisService::instance()->set($lockName, $crontab['title'] . '_' . $crontab['id'], ['NX', 'EX' => $this->lock_expires])) {
            return false;
        }

        return true;
    }

    /**
     * 获取服务实例身份标识
     *
     * @return string
     */
    protected function getServerIdentity(): string
    {
        try {
            $mac = OS::getMac();
            if ($mac !== '') {
                return $mac;
            }
        } catch (Throwable $e) {
            // exec被禁用或获取失败时降级为主机名标识
        }
        return 'host_' . sha1((string) gethostname());
    }

    /**
     * 获取任务锁标志名称
     *
     * @param array $crontab
     * @return string
     */
    protected function getTaskLockName(array $crontab): string
    {
        return $this->lock_prefix . 'task_' . sha1($crontab['title'] . '_' . $crontab['id'] . $crontab['rule']);
    }

    /**
     * 获取服务锁标志名称
     *
     * @param array $crontab
     * @return string
     */
    protected function getServerLockName(array $crontab): string
    {
        return $this->lock_prefix . 'server_' . sha1($crontab['title'] . '_' . $crontab['id'] . $crontab['rule']);
    }
}
