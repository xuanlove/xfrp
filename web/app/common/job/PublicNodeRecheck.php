<?php
declare(strict_types=1);

namespace app\common\job;

final class PublicNodeRecheck extends NodeRecheck
{
    public static function type(): string
    {
        return 'public_node_recheck';
    }
}
