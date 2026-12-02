<?php
// +----------------------------------------------------------------------
// | XFrp 缓存配置 - 增加 Redis 驱动
// +----------------------------------------------------------------------

return [
    // 默认驱动
    'default' => env('CACHE_DRIVER', 'file'),

    // 缓存连接方式
    'stores'  => [
        'file' => [
            'type'       => 'File',
            'path'       => '',
            'prefix'     => '',
            'expire'     => 0,
            'tag_prefix' => 'tag:',
            'serialize'  => [],
        ],
        'redis' => [
            'type'    => 'Redis',
            'host'    => env('REDIS_HOST', '127.0.0.1'),
            'port'    => env('REDIS_PORT', 6379),
            'password' => env('REDIS_PASSWORD', ''),
            'select'  => 0,
            'timeout' => 0,
            'expire'  => 0,
            'persistent' => false,
            'prefix'  => 'xfrp:',
            'tag_prefix' => 'xfrp_tag:',
            'serialize' => [],
        ],
    ],
];
