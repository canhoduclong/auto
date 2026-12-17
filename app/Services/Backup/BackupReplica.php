<?php

namespace App\Services\Backup;

use App\Models\SystemBackup;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class BackupReplica
{
    public const ID_PATTERN = '[0-9a-hjkmnp-tv-z]{26}';

    public function latest(string $kind): ?array
    {
        $path = $this->directory('publish', $kind).'/latest.json';

        return is_file($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function archivePath(string $kind, string $id): string
    {
        return $this->directory('publish', $kind).'/'.$id.'.hlbackup';
    }

    public function publish(string $kind, SystemBackupService $backups, BackupArchive $archive): ?string
    {
        $dir = $this->directory('publish', $kind);

        return $this->locked($dir, function () use ($kind, $backups, $archive, $dir) {
            $archive->key();
            $id = strtolower((string) Str::ulid());
            $work = $dir.'/.work';
            File::deleteDirectory($work);
            File::ensureDirectoryExists($work, 0700);
            $snapshot = new SystemBackup(['code' => 'REPLICA-'.$id, 'started_at' => now()]);
            $previous = $this->latest($kind);

            try {
                $directories = $kind === 'database' ? [] : array_unique([
                    ...config('system_backup.directories'),
                    ...config('backup_replica.private_directories'),
                ]);
                foreach ($directories as $directory) {
                    $base = realpath(base_path($directory));
                    if ($base && str_starts_with(realpath($work).'/', $base.'/')) {
                        throw new RuntimeException('Thư mục nhận bản sao phải nằm ngoài thư mục được đóng gói.');
                    }
                }
                $digest = null;
                $backups->build($snapshot, $work, $archive, $directories, function (string $sql) use ($kind, $previous, &$digest) {
                    $digest = hash_file('sha256', $sql);

                    return $kind === 'full' || !$previous || $digest !== $previous['database_sha256']
                        || !is_file($this->archivePath($kind, $previous['id']));
                });
                if (!is_file($work.'/archive.hlbackup')) {
                    $previous['checked_at'] = now()->toIso8601String();
                    $this->writeMetadata($dir, $previous);

                    return null;
                }

                $path = $work.'/archive.hlbackup';
                $metadata = [
                    'kind' => $kind,
                    'id' => $id,
                    'captured_at' => $snapshot->started_at->toIso8601String(),
                    'checked_at' => now()->toIso8601String(),
                    'bytes' => filesize($path),
                    'sha256' => hash_file('sha256', $path),
                    'database_sha256' => $digest,
                ];
                $this->move($path, $this->archivePath($kind, $id));
                $this->writeMetadata($dir, $metadata);
                $this->prune($dir, (int) config('backup_replica.source_keep'), $id);

                return $id;
            } finally {
                File::deleteDirectory($work);
            }
        });
    }

    public function pull(string $kind): ?string
    {
        $dir = $this->directory('pull', $kind);

        return $this->locked($dir, function () use ($kind, $dir) {
            $source = rtrim((string) config('backup_replica.source_url'), '/');
            $token = (string) config('backup_replica.token');
            if (!filter_var($source, FILTER_VALIDATE_URL) || parse_url($source, PHP_URL_SCHEME) !== 'https' || strlen($token) < 32) {
                throw new RuntimeException('Cần cấu hình URL HTTPS và token sao lưu từ 32 ký tự.');
            }
            $client = Http::withToken($token)->withoutRedirecting()->connectTimeout(10)->timeout(config('backup_replica.timeout'));
            $url = $source.'/api/backup-replica/'.$kind;
            $response = $client->get($url.'/latest');
            if ($response->status() === 404) {
                throw new RuntimeException('Máy chủ chưa có bản sao để tải hoặc API chưa được bật.');
            }
            $metadata = $response->throw()->json();
            if (!is_array($metadata) || ($metadata['kind'] ?? '') !== $kind
                || !preg_match('/^'.self::ID_PATTERN.'$/D', $metadata['id'] ?? '')
                || !preg_match('/^[a-f0-9]{64}$/D', $metadata['sha256'] ?? '')
                || !is_int($metadata['bytes'] ?? null) || $metadata['bytes'] <= 0) {
                throw new RuntimeException('Thông tin bản sao từ máy chủ không hợp lệ.');
            }

            $id = $metadata['id'];
            $target = $dir.'/'.$id.'.hlbackup';
            $latestPath = $dir.'/latest.json';
            if (is_file($target) && filesize($target) === $metadata['bytes'] && is_file($latestPath)
                && (json_decode(File::get($latestPath), true)['id'] ?? null) === $id) {
                $this->writeMetadata($dir, $metadata);

                return null;
            }

            $temporary = $dir.'/.download';
            try {
                File::put($temporary, '');
                chmod($temporary, 0600);
                $file = $client->sink($temporary)->get($url.'/'.$id);
                clearstatcache(true, $temporary);
                if (!$file->successful() || filesize($temporary) !== $metadata['bytes']
                    || !hash_equals($metadata['sha256'], hash_file('sha256', $temporary))) {
                    throw new RuntimeException('Tệp tải về bị thiếu hoặc sai mã kiểm tra. Bản sao trước vẫn có thể sử dụng.');
                }
                $this->move($temporary, $target);
                $this->writeMetadata($dir, $metadata);
                $this->prune($dir, (int) config('backup_replica.'.$kind.'_keep'), $id);

                return $id;
            } finally {
                File::delete($temporary);
            }
        });
    }

    private function directory(string $role, string $kind): string
    {
        return rtrim(config('backup_replica.root'), '/').'/'.$role.'/'.$kind;
    }

    private function locked(string $directory, Closure $callback): ?string
    {
        File::ensureDirectoryExists($directory, 0700);
        $lock = fopen($directory.'/.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Không mở được khóa đồng bộ.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return null;
            }

            return $callback();
        } finally {
            fclose($lock);
        }
    }

    private function writeMetadata(string $directory, array $metadata): void
    {
        $temporary = $directory.'/.latest';
        $json = json_encode($metadata, JSON_THROW_ON_ERROR);
        if (File::put($temporary, $json) !== strlen($json)) {
            throw new RuntimeException('Không thể ghi thông tin bản sao.');
        }
        chmod($temporary, config('backup_replica.local_view') && config('backup_replica.pull') ? 0640 : 0600);
        $this->move($temporary, $directory.'/latest.json');
    }

    private function move(string $source, string $target): void
    {
        if (!rename($source, $target)) {
            throw new RuntimeException('Không thể hoàn tất tệp sao lưu.');
        }
    }

    private function prune(string $directory, int $keep, string $latest): void
    {
        $files = glob($directory.'/*.hlbackup') ?: [];
        rsort($files, SORT_STRING);
        foreach (array_slice($files, max(1, $keep)) as $path) {
            if (basename($path) !== $latest.'.hlbackup') {
                File::delete($path);
            }
        }
    }
}
