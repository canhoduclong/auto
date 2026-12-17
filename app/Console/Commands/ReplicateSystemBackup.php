<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupArchive;
use App\Services\Backup\BackupReplica;
use App\Services\Backup\LocalReplica;
use App\Services\Backup\ReplicaControl;
use App\Services\Backup\SystemBackupService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class ReplicateSystemBackup extends Command
{
    protected $signature = 'backup-replica:run {direction : publish hoặc pull} {kind : database hoặc full} {--requested : Chỉ chạy khi có yêu cầu từ Admin}';

    protected $description = 'Tạo hoặc tải bản sao một chiều của hệ thống';

    public function handle(BackupReplica $replica, SystemBackupService $backups, BackupArchive $archive, ReplicaControl $control, LocalReplica $local): int
    {
        $direction = $this->argument('direction');
        $kind = $this->argument('kind');
        if (! in_array($direction, ['publish', 'pull'], true) || ! in_array($kind, ['database', 'full'], true)) {
            $this->error('Chọn publish hoặc pull, kèm database hoặc full.');

            return self::INVALID;
        }
        if ($control->role() !== $direction) {
            $this->error('Chế độ này chưa bật trên máy hiện tại.');

            return self::FAILURE;
        }

        try {
            $settings = $local->available() ? $local->settings() : [];
            if ($local->available() && ! $settings) {
                $this->warn('Chưa lưu kết nối máy nguồn trong Admin.');

                return self::FAILURE;
            }
            if ($settings) {
                config(['backup_replica.token' => $settings['token'],
                    'backup_replica.database_keep' => $settings['database_keep'],
                    'backup_replica.full_keep' => $settings['full_keep']]);
            }
            $id = $control->run($kind, (bool) $this->option('requested'), function () use ($direction, $kind, $replica, $backups, $archive, $local, $settings) {
                if ($direction === 'publish' && strlen((string) config('backup_replica.token')) < 32) {
                    throw new RuntimeException('Cần cấu hình token sao lưu từ 32 ký tự.');
                }

                if ($direction === 'publish') {
                    return $replica->publish($kind, $backups, $archive);
                }
                $id = $replica->pull($kind);
                if ($settings && $kind === 'database') {
                    return $local->refresh($archive, base64_decode($settings['key'], true)) ?? $id;
                }

                return $id;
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
