<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupArchive;
use App\Services\Backup\BackupReplica;
use App\Services\Backup\ReplicaControl;
use App\Services\Backup\SystemBackupService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class ReplicateSystemBackup extends Command
{
    protected $signature = 'backup-replica:run {direction : publish hoặc pull} {kind : database hoặc full} {--requested : Chỉ chạy khi có yêu cầu từ Admin}';

    protected $description = 'Tạo hoặc tải bản sao một chiều của hệ thống';

    public function handle(BackupReplica $replica, SystemBackupService $backups, BackupArchive $archive, ReplicaControl $control): int
    {
        $direction = $this->argument('direction');
        $kind = $this->argument('kind');
        if (!in_array($direction, ['publish', 'pull'], true) || !in_array($kind, ['database', 'full'], true)) {
            $this->error('Chọn publish hoặc pull, kèm database hoặc full.');

            return self::INVALID;
        }
        if ($control->role() !== $direction) {
            $this->error('Chế độ này chưa bật trên máy hiện tại.');

            return self::FAILURE;
        }

        try {
            $id = $control->run($kind, (bool) $this->option('requested'), function () use ($direction, $kind, $replica, $backups, $archive) {
                if ($direction === 'publish' && strlen((string) config('backup_replica.token')) < 32) {
                    throw new RuntimeException('Cần cấu hình token sao lưu từ 32 ký tự.');
                }

                return $direction === 'publish' ? $replica->publish($kind, $backups, $archive) : $replica->pull($kind);
            });
            if ($id !== null) {
                $this->info($kind.' '.$id.' hoàn tất.');
            }

            return self::SUCCESS;
        } catch (Throwable $error) {
            report($error);
            $this->error('Đồng bộ bản sao thất bại. Xem log Laravel để biết chi tiết.');

            return self::FAILURE;
        }
    }
}
