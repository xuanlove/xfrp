<?php
declare(strict_types=1);

namespace Tests\Unit;

use app\command\XfrpBackup;
use PHPUnit\Framework\TestCase;
use think\console\Output;

final class XfrpBackupTest extends TestCase
{
    public function testSqliteBackupCanBeOpenedIndependently(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xfrp-backup-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700));
        $backup = new class extends XfrpBackup {
            public function snapshot(string $directory): ?string
            {
                return $this->backupSqlite($directory, 'fixture', new Output('buffer'));
            }
        };

        try {
            $file = $backup->snapshot($directory);
            self::assertSame($directory . DIRECTORY_SEPARATOR . 'xfrp_fixture.sqlite', $file);
            $copy = new \PDO('sqlite:' . $file);
            self::assertSame('admin', $copy->query('SELECT username FROM xfrp_users')->fetchColumn());
            self::assertSame('ok', $copy->query('PRAGMA quick_check')->fetchColumn());
        } finally {
            unset($copy);
            foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
