<?php

namespace App\Services\Backup;

use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;

class ReplicaControl
{
    public const KINDS = ['database', 'full'];

    public function role(): ?string
    {
        $publish = config('backup_replica.publish');
        $pull = config('backup_replica.pull');

        return $publish === $pull ? null : ($publish ? 'publish' : 'pull');
    }

    public function enabled(): bool
    {
        return $this->role() !== null && ($this->read('settings')['enabled'] ?? true);
    }

    public function setEnabled(bool $enabled): void
    {
        $this->withLock('settings', fn () => $this->write('settings', ['enabled' => $enabled]));
    }

    public function requestRun(string $kind): void
    {
        $this->withLock("queue-{$kind}", fn () => $this->write("queue-{$kind}", ['requested_at' => now()->toIso8601String()]));
    }

    public function run(string $kind, bool $requestedOnly, Closure $operation): ?string
    {
        return $this->withLock("run-{$kind}", function () use ($kind, $requestedOnly, $operation) {
            if (!$this->enabled()) {
                return null;
            }
            $requested = $this->withLock("queue-{$kind}", function () use ($kind) {
                $path = $this->path("queue-{$kind}");
                return is_file($path) && unlink($path);
            });
            if ($requestedOnly && !$requested) {
                return null;
            }
            $previous = $this->read("activity-{$kind}");
            $event = ['at' => now()->toIso8601String(), 'state' => 'running'];
            $this->write("activity-{$kind}", ['last' => $event, 'history' => $previous['history'] ?? []]);
            try {
                $id = $operation();
                $this->finish($kind, $previous, $id ? 'completed' : 'unchanged', $id);

                return $id;
            } catch (\Throwable $error) {
                $this->finish($kind, $previous, 'failed');

                throw $error;
            }
        }, blocking: false);
    }

    public function status(string $kind): array
    {
        $role = $this->role();
        if ($role === null) {
            return [];
        }
        $directory = rtrim(config('backup_replica.root'), '/').'/'.$role.'/'.$kind;
        $latest = is_file($directory.'/latest.json') ? json_decode(File::get($directory.'/latest.json'), true) : null;
        $paths = glob($directory.'/*.hlbackup') ?: [];
        rsort($paths, SORT_STRING);
        $files = [];
        foreach ($paths as $path) {
            // A completed run can prune an old file while the Admin page is loading.
            $stat = @stat($path);
            if ($stat !== false) {
                $files[] = ['id' => basename($path, '.hlbackup'), 'bytes' => $stat['size'], 'stored_at' => $stat['mtime']];
            }
        }

        return $this->read("activity-{$kind}") + [
            'pending' => $this->read("queue-{$kind}"),
            'latest' => $latest,
            'files' => $files,
        ];
    }

    private function finish(string $kind, array $previous, string $state, ?string $id = null): void
    {
        $entry = ['at' => now()->toIso8601String(), 'state' => $state, 'id' => $id];
        $history = $previous['history'] ?? [];
        if ($state !== 'unchanged' || ($previous['last']['state'] ?? null) === 'failed') {
            array_unshift($history, $entry);
        }
        $this->write("activity-{$kind}", ['last' => $entry, 'history' => array_slice($history, 0, 100)]);
    }

    private function withLock(string $name, Closure $operation, bool $blocking = true): mixed
    {
        $path = $this->path($name);
        File::ensureDirectoryExists(dirname($path), 0700);
        $handle = fopen($path.'.lock', 'c');
        if (!$handle) {
            throw new RuntimeException('Không thể mở khóa đồng bộ.');
        }
        try {
            if (!flock($handle, $blocking ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                return null;
            }

            return $operation();
        } finally {
            fclose($handle);
        }
    }

    private function read(string $name): array
    {
        $path = $this->path($name);

        return is_file($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    private function write(string $name, array $data): void
    {
        $path = $this->path($name);
        $temporary = $path.'.tmp';
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        if (File::put($temporary, $json) !== strlen($json) || !chmod($temporary, config('backup_replica.local_view') && $this->role() === 'pull' ? 0640 : 0600) || !rename($temporary, $path)) {
            throw new RuntimeException('Không thể lưu trạng thái đồng bộ.');
        }
    }

    private function path(string $name): string
    {
        return rtrim(config('backup_replica.root'), '/').'/control/'.$this->role().'/'.$name.'.json';
    }
}
