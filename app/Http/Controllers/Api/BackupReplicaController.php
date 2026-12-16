<?php

namespace App\Http\Controllers\Api;

use App\Services\Backup\BackupReplica;
use App\Services\Backup\ReplicaControl;
use Illuminate\Http\Request;

class BackupReplicaController
{
    public function latest(Request $request, BackupReplica $backup, string $kind)
    {
        $this->authorizeReplica($request);
        $metadata = $backup->latest($kind);
        abort_unless($metadata && is_file($backup->archivePath($kind, $metadata['id'])), 404);

        return response()->json($metadata)->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, BackupReplica $backup, string $kind, string $id)
    {
        $this->authorizeReplica($request);
        $path = $backup->archivePath($kind, $id);
        abort_unless(is_file($path), 404);

        return response()->download($path, $id.'.hlbackup', [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    private function authorizeReplica(Request $request): void
    {
        $control = app(ReplicaControl::class);
        abort_unless($control->role() === 'publish' && $control->enabled(), 404);
        $token = (string) config('backup_replica.token');
        abort_unless(strlen($token) >= 32 && hash_equals($token, (string) $request->bearerToken()), 401);
    }
}
