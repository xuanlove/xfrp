<?php

// +----------------------------------------------------------------------
// | XFrp 数据库配置（支持 MySQL / SQLite 双数据库）
// +----------------------------------------------------------------------
// | 通过 .env 中的 DB_DRIVER 切换：
// |   DB_DRIVER = mysql   使用 MySQL（生产环境推荐）
// |   DB_DRIVER = sqlite  使用 SQLite（本地开发/轻量部署）
// +----------------------------------------------------------------------

return [
    // 默认使用的数据库连接配置（mysql / sqlite）
    'default'         => env('DB_DRIVER', 'mysql'),

    // 自定义时间查询规则
    'time_query_rule' => [],

    // 自动写入时间戳字段
    // true为自动识别类型 false关闭
    // 字符串则明确指定时间字段类型 支持 int timestamp datetime date
    'auto_timestamp'  => true,

    // 时间字段取出后的默认时间格式
    'datetime_format' => 'Y-m-d H:i:s',

    // 时间字段配置 配置格式：create_time,update_time
    'datetime_field'  => '',

    // 数据库连接配置信息
    'connections'     => [

        // ------------------------------------------------------------------
        // MySQL 连接（生产环境推荐）
        // ------------------------------------------------------------------
        'mysql' => [
            // 数据库类型
            'type'            => 'mysql',
            // 服务器地址
            'hostname'        => env('DB_HOST', '127.0.0.1'),
            // 数据库名
            'database'        => env('DB_NAME', 'xfrp'),
            // 用户名
            'username'        => env('DB_USER', 'root'),
            // 密码
            'password'        => env('DB_PASS', ''),
            // 端口
            'hostport'        => env('DB_PORT', '3306'),
            // 数据库连接参数
            'params'          => [],
            // 数据库编码
            'charset'         => env('DB_CHARSET', 'utf8mb4'),
            // 数据库表前缀
            'prefix'          => env('DB_PREFIX', 'xfrp_'),

            // 数据库部署方式:0 集中式(单一服务器),1 分布式(主从服务器)
            'deploy'          => 0,
            // 数据库读写是否分离 主从式有效
            'rw_separate'     => false,
            // 读写分离后 主服务器数量
            'master_num'      => 1,
            // 指定从服务器序号
            'slave_no'        => '',
            // 是否严格检查字段是否存在
            'fields_strict'   => true,
            // 是否需要断线重连
            'break_reconnect' => true,
            // 监听SQL
            'trigger_sql'     => env('APP_DEBUG', false),
            // 开启字段缓存
            'fields_cache'    => false,
        ],

        // ------------------------------------------------------------------
        // SQLite 连接（本地开发/轻量部署）
        // ------------------------------------------------------------------
        'sqlite' => [
            // 数据库类型
            'type'            => 'sqlite',
            // 数据库文件路径（使用绝对路径避免工作目录差异）
            'database'        => dirname(__DIR__) . DIRECTORY_SEPARATOR . env('SQLITE_PATH', 'database/xfrp.sqlite'),
            // 数据库表前缀（与 MySQL 保持一致）
            'prefix'          => env('DB_PREFIX', 'xfrp_'),
            // 数据库连接参数
            'params'          => [],
            // 是否严格检查字段是否存在（SQLite 字段检查较宽松）
            'fields_strict'   => false,
            // 是否需要断线重连
            'break_reconnect' => false,
            // 监听SQL
            'trigger_sql'     => env('APP_DEBUG', false),
            // 开启字段缓存
            'fields_cache'    => false,
        ],

        // 更多的数据库配置信息
    ],
];
