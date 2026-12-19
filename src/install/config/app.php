<?php
/*
|--------------------------------------------------------------------------
| 定时任务配置文件
|--------------------------------------------------------------------------
| 定义定时任务配置信息
|
*/

declare(strict_types=1);

return [
    // 定时任务驱动对象
    'driver'        => \gaia\crontab\driver\Job::class,
    // 类方法任务对象命名空间白名单，空则不限制
    'class_prefix'  => '\\app\\crontab\\',
    // 类方法任务执行超时时间（秒），0则不限制，仅在安装pcntl扩展的环境下生效
    'class_timeout' => 0,
    // 业务锁缓存前缀
    'lock_prefix'   => 'mon_crontab_',
    // 业务锁缓存时间
    'lock_expire'   => 600,
    // 任务表表名
    'task_table'    => env('CRONTAB_TASK_TABLE', 'crontab'),
    // 日志表表名
    'log_table'     => env('CRONTAB_LOG_TABLE', 'crontab_log'),
    // 日志时间格式，空则为时间戳
    'log_time_format' => env('CRONTAB_LOG_TIME_FORMAT', 'Y-m-d H:i:s'),
    // 配置变量对应值
    'variable' => [
        // 任务状态
        'status' => [
            // 禁用
            'disable'   => 0,
            // 启用
            'enable'    => 1
        ],
        // 任务类型
        'type'  => [
            // 执行对象方法
            'class' => 0,
            // HTTP网络请求
            'http'  => 1,
        ],
        // 执行频率
        'singleton' => [
            // 多次
            'more'  => 0,
            // 单次
            'once'  => 1,
        ],
    ],
    // 定时任务进程配置
    'process'       => [
        // 主服务进程
        'server'    => [
            // 监听协议端口，采用text协议，方便通信
            'listen'        => 'text://127.0.0.1:' . env('CRONTAB_SERVER_PORT', 7234),
            // 额外参数
            'context'       => [],
            // 进程数，服务主进程，只能1个
            'count'         => 1,
            // 通信协议，一般不需要修改
            'transport'     => 'tcp',
            // 进程用户
            'user'          => '',
            // 进程用户组
            'group'         => '',
            // 是否开启端口复用
            'reusePort'     => false,
            // 是否允许进程重载
            'reloadable'    => true
        ],
        // 任务处理进程
        'task'      => [
            // 监听协议端口，采用text协议，方便通信
            'listen'        => 'text://127.0.0.1:' . env('CRONTAB_TASK_PORT', 7235),
            // 额外参数
            'context'       => [],
            // 进程数，异步任务处理进程，按需配置，0则默认cpu数量
            'count'         => env('CRONTAB_TASK_COUNT', 0),
            // 通信协议，一般不需要修改
            'transport'     => 'tcp',
            // 进程用户
            'user'          => '',
            // 进程用户组
            'group'         => '',
            // 是否开启端口复用
            'reusePort'     => false,
            // 是否允许进程重载
            'reloadable'    => true,
        ],
    ],
    // 日志配置
    'log'           => [
        // 日志通道名
        'channel'   => 'crontab',
        // 通道配置
        'config'    => [
            // 解析器
            'format'    => [
                // 类名
                'handler'   => \mon\log\format\LineFormat::class,
                // 配置信息
                'config'    => [
                    // 日志是否包含级别
                    'level'         => true,
                    // 日志是否包含时间
                    'date'          => true,
                    // 时间格式，启用日志时间时有效
                    'date_format'   => 'Y-m-d H:i:s',
                    // 是否启用日志追踪
                    'trace'         => false,
                    // 追踪层级，启用日志追踪时有效
                    'layer'         => 3
                ]
            ],
            // 记录器
            'record'    => [
                // 类名
                'handler'   => \mon\log\record\FileRecord::class,
                // 配置信息
                'config'    => [
                    // 是否自动写入文件
                    'save'      => true,
                    // 写入文件后，清除缓存日志
                    'clear'     => true,
                    // 日志名称，空则使用当前日期作为名称       
                    'logName'   => '',
                    // 日志文件大小
                    'maxSize'   => 20480000,
                    // 日志目录
                    'logPath'   => RUNTIME_PATH . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'crontab',
                    // 日志滚动卷数   
                    'rollNum'   => 3
                ]
            ]
        ]
    ]
];
