<?php

declare(strict_types=1);

namespace app\crontab;

use mon\util\File;
use mon\log\Logger;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

/**
 * 定时清除日志文件任务
 * 
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class ClearLogTask
{
    /**
     * 执行定时任务
     *
     * @return void
     */
    public function handler()
    {
        $logPath = RUNTIME_PATH . '/log';
        if (!is_dir($logPath)) {
            return '日志目录不存在，无需清理';
        }
        $clearLog = $this->getClearLog();
        $clearLock = $this->getClearLock();
        Logger::instance()->channel()->info('Clear Before ' . $clearLog . ' Log File Task Start');
        $dir_iterator = new RecursiveDirectoryIterator($logPath, RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS);
        $iterator = new RecursiveIteratorIterator($dir_iterator);
        /** @var RecursiveDirectoryIterator $iterator */
        foreach ($iterator as $file) {
            $extension = $file->getExtension();
            // 日志文件：清理一个月前的
            if ($extension === 'log') {
                $date = substr($file->getBasename('.log'), 0, 8);
                if (is_numeric($date) && $date < $clearLog) {
                    $filePath = $file->getPathname();
                    Logger::instance()->channel()->info('Clear Log File: ' . $filePath);
                    File::removeFile($filePath);
                }
                continue;
            }
            // 日志伴生锁文件（xxx.log.lock）：仅当天在用，隔天即可清理；
            // 文件名前缀同样是日志日期，可沿用日期判断
            if ($extension === 'lock' && substr($file->getFilename(), -9) === '.log.lock') {
                $date = substr($file->getFilename(), 0, 8);
                if (!is_numeric($date) || $date >= $clearLock) {
                    continue;
                }
                $filePath = $file->getPathname();
                // 锁仍被写入进程持有时跳过，避免破坏并发写同一日志文件的互斥
                if ($this->isLocked($filePath)) {
                    continue;
                }
                Logger::instance()->channel()->info('Clear Log Lock File: ' . $filePath);
                File::removeFile($filePath);
            }
        }
        Logger::instance()->channel()->info('Clear Before ' . $clearLog . ' Log File Task End');
        return '清除' . $clearLog . '日前日志文件及' . $clearLock . '日前日志锁文件完成';
    }

    /**
     * 获取清除日志的时间
     *
     * @return integer
     */
    protected function getClearLog(): int
    {
        // 清除一个月前的日志
        $clearLog = date('Ym01', strtotime('-1 month'));
        return intval($clearLog);
    }

    /**
     * 获取清除日志锁文件的时间
     *
     * @return integer
     */
    protected function getClearLock(): int
    {
        // 锁文件仅当天在用，隔天即清理，不保留历史锁文件
        return intval(date('Ymd'));
    }

    /**
     * 判断锁文件是否正被占用
     *
     * @param  string $filePath 锁文件路径
     * @return boolean
     */
    protected function isLocked(string $filePath): bool
    {
        $handle = @fopen($filePath, 'c');
        if ($handle === false) {
            // 打不开时按占用处理，交由下次任务重试
            return true;
        }
        // 能立即取到排他锁说明当前没有进程在写日志
        $locked = !@flock($handle, LOCK_EX | LOCK_NB);
        if (!$locked) {
            @flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $locked;
    }
}
