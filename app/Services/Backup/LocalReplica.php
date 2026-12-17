<?php

namespace App\Services\Backup;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

class LocalReplica
{
    public function available(): bool
    {
        return app()->environment('local') && config('backup_replica.local_view')
            && config('backup_replica.pull') && ! config('backup_replica.publish');
    }

    private function path(string $file): string
    {
        abort_unless($this->available(), 403);

        return config('backup_replica.root').'/'.$file;
    }

    public function settings(): array
    {
        $path = $this->path('connection.enc');

        return is_file($path) ? json_decode(Crypt::decryptString(File::get($path)), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public function save(array $settings): void
    {
        $path = $this->path('connection.enc');
        File::ensureDirectoryExists(dirname($path), 0700);
        File::replace($path, Crypt::encryptString(json_encode($settings, JSON_THROW_ON_ERROR)), 0640);
    }

    public function probe(string $token): bool
    {
        $source = rtrim((string) config('backup_replica.source_url'), '/');
        if (! filter_var($source, FILTER_VALIDATE_URL) || parse_url($source, PHP_URL_SCHEME) !== 'https') {
            return false;
        }
        $response = Http::withToken($token)->withoutRedirecting()->timeout(10)
            ->get($source.'/api/backup-replica/database/latest');

        return $response->ok() && $response->json('kind') === 'database'
            && preg_match('/^'.BackupReplica::ID_PATTERN.'$/D', $response->json('id') ?? '');
    }

    public function current(): ?array
    {
        $path = $this->path('current.json');

        return is_file($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    private function credentials(string $user): string
    {
        return json_decode(File::get($this->path('mysql.json')), true, flags: JSON_THROW_ON_ERROR)[$user];
    }

    public function reader(string $slot): PDO
    {
        abort_unless(in_array($slot, ['a', 'b'], true), 409);

        return new PDO("mysql:host=127.0.0.1;dbname=app_replica_$slot;charset=utf8mb4", 'apprep_read',
            $this->credentials('apprep_read'), [PDO::ATTR_EMULATE_PREPARES => false]);
    }

    // Called under ReplicaControl's database lock, including after an unchanged download.
    public function refresh(BackupArchive $archive, string $key): ?string
    {
        $dir = $this->path('pull/database');
        $meta = json_decode(File::get($dir.'/latest.json'), true, flags: JSON_THROW_ON_ERROR);
        $id = $meta['id'];
        $current = $this->current();
        if (($current['id'] ?? null) === $id) {
            return null;
        }
        $slot = ($current['slot'] ?? null) === 'a' ? 'b' : 'a';
        $db = 'app_replica_'.$slot;
        if (! preg_match('/^'.BackupReplica::ID_PATTERN.'$/D', $id)
            || in_array($db, array_column(config('database.connections'), 'database'), true)) {
            throw new RuntimeException('Đích nhập hoặc mã bản sao không hợp lệ.');
        }
        $input = $dir.'/'.$id.'.hlbackup';
        if (! hash_equals($meta['sha256'], hash_file('sha256', $input))) {
            throw new RuntimeException('Sai mã kiểm tra bản tải.');
        }
        $work = $dir.'/.restore-'.bin2hex(random_bytes(8));
        File::makeDirectory($work, 0700);
        try {
            $archive->decrypt($input, $work.'/backup.zip', $key);
            $zip = new ZipArchive;
            if ($zip->open($work.'/backup.zip') !== true) {
                throw new RuntimeException('ZIP không hợp lệ.');
            }
            $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $sql = collect($manifest['files'])->sole('path', 'database.sql');
            $archive->verify($work.'/backup.zip', $manifest);
            $stream = $zip->getStream('database.sql');
            if (! $stream || ! $sql['bytes'] || File::put($work.'/database.sql', $stream) !== $sql['bytes']
                || ! hash_equals($sql['sha256'], hash_file('sha256', $work.'/database.sql'))) {
                throw new RuntimeException('Tệp SQL không đầy đủ.');
            }
            fclose($stream);
            $zip->close();
            $user = 'apprep_'.$slot;
            $password = $this->credentials($user);
            $writer = new PDO('mysql:host=127.0.0.1', $user, $password);
            $writer->exec("DROP DATABASE IF EXISTS `$db`");
            $writer->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4");
            $process = new Process(['mysql', '--no-defaults', '--binary-mode', '--local-infile=0', '--host=127.0.0.1', '--user='.$user, $db],
                $work, ['MYSQL_PWD' => $password], fopen($work.'/database.sql', 'rb'), 1800);
            $process->disableOutput()->run();
            if (! $process->isSuccessful()) {
                throw new RuntimeException('Nhập MySQL thất bại.');
            }
            $this->reader($slot)->query('SELECT id,code,recipient_name,total,status,payment_status,amount_due,created_at FROM orders LIMIT 1');
            File::replace($this->path('current.json'), json_encode([
                'id' => $id, 'slot' => $slot, 'captured_at' => $meta['captured_at'], 'imported_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR), 0640);

            return $id;
        } finally {
            File::deleteDirectory($work);
        }
    }
}
