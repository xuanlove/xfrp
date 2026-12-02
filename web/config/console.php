<?php
// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        'xfrp:install' => \app\command\XfrpInstall::class,
        'xfrp:ai-audit' => \app\command\XfrpAiAudit::class,
        'xfrp:queue-work' => \app\command\XfrpQueueWork::class,
        'xfrp:node-monitor' => \app\command\XfrpNodeMonitor::class,
        'xfrp:public-node-monitor' => \app\command\XfrpPublicNodeMonitor::class,
        'xfrp:token-refresh' => \app\command\XfrpTokenRefresh::class,
        'xfrp:cleanup' => \app\command\XfrpCleanup::class,
        'xfrp:doctor' => \app\command\XfrpDoctor::class,
        'xfrp:backup' => \app\command\XfrpBackup::class,
        'xfrp:key-rotate' => \app\command\XfrpKeyRotate::class,
    ],
];
