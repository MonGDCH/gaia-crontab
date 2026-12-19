<?php

declare(strict_types=1);

namespace support\crontab\command;

use mon\util\File;
use ReflectionClass;
use mon\console\Input;
use mon\console\Output;
use mon\console\Command;
use gaia\crontab\Install;

/**
 * 发布定时任务进程启动入口指令
 *
 * @author Mon <985558837@qq.com>
 * @version 1.0.0
 */
class CrontabBinCommand extends Command
{
    /**
     * 指令名
     *
     * @var string
     */
    protected static $defaultName = 'crontab:bin';

    /**
     * 指令描述
     *
     * @var string
     */
    protected static $defaultDescription = 'Publish crontab process start file to bin directory.';

    /**
     * 指令分组
     *
     * @var string
     */
    protected static $defaultGroup = 'mon-crontab';

    /**
     * 执行指令
     *
     * @param  Input  $input  输入实例
     * @param  Output $output 输出实例
     * @return mixed
     */
    public function execute(Input $input, Output $output)
    {
        // 通过 Install 驱动所在目录定位插件源码，兼容源码目录与 vendor 安装
        $source = dirname((new ReflectionClass(Install::class))->getFileName()) . DIRECTORY_SEPARATOR . 'crontab.php';
        if (!is_file($source)) {
            $output->write("[error] Crontab process start file not found: {$source}");
            return;
        }

        if (!File::createDir(BIN_PATH)) {
            $output->write('[error] Create bin directory failed!');
            return;
        }

        $dest = BIN_PATH . DIRECTORY_SEPARATOR . 'crontab.php';
        if (!File::copyFile($source, $dest, true)) {
            $output->write("[error] Publish crontab process start file failed: {$dest}");
            return;
        }

        $output->write("Publish crontab process start file success: {$dest}");
    }
}
