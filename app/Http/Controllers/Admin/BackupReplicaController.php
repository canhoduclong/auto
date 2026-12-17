<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Backup\LocalReplica;
use App\Services\Backup\ReplicaControl;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BackupReplicaController extends Controller
{
    public function index(Request $request, ReplicaControl $control, LocalReplica $local)
    {
        $data = $request->validate(['kind' => ['nullable', Rule::in(ReplicaControl::KINDS)]]);
        $kind = $data['kind'] ?? 'database';
        $role = $control->role();
        $enabled = $control->enabled();
        $status = $control->status($kind);

        $localView = $local->available();
        $settings = $localView ? $local->settings() : [];
        $configured = (bool) $settings;
        $databaseKeep = $settings['database_keep'] ?? config('backup_replica.database_keep');
        $fullKeep = $settings['full_keep'] ?? config('backup_replica.full_keep');
        $current = $localView ? $local->current() : null;

        return view('admin.backups.replica', compact('localView', 'configured', 'databaseKeep', 'fullKeep', 'current', 'role', 'enabled', 'kind', 'status'));
    }

    public function connection(Request $request, LocalReplica $local)
    {
        abort_unless($local->available(), 403);
        $previous = $local->settings();
        $input = [
            'token' => $request->input('password') ?: ($previous['token'] ?? config('backup_replica.token')),
            'key' => $request->input('current_password') ?: ($previous['key'] ?? ''),
        ] + $request->only('database_keep', 'full_keep');
        $error = fn ($message) => back()->with('replica_error', $message);
        if (validator($input, ['token' => 'required|string|min:32|max:512|regex:/^[!-~]+$/D',
            'database_keep' => 'required|integer|min:1|max:1000', 'full_keep' => 'required|integer|min:1|max:100'])->fails()) {
            return $error('Kiểm tra token (tối thiểu 32 ký tự), số bản dữ liệu (1–1000) và bản đầy đủ (1–100).');
        }
        try {
            if (! $local->probe($input['token'])) {
                return $error('Máy nguồn chưa trả về bản dữ liệu. Kiểm tra token, API và bản sao đầu tiên.');
            }
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return $error('Không kết nối được tới máy nguồn qua HTTPS.');
        }
        if ($request->input('action') === 'probe') {
            return back()->with('success', 'Đã kết nối API. Chưa lưu thay đổi hoặc kiểm tra khóa giải mã.');
        }
        if (! is_string($input['key']) || strlen((string) base64_decode($input['key'], true)) !== 32) {
            return $error('Cần khóa mã hóa bản sao của máy nguồn (32 byte dạng base64).');
        }
        $local->save($input);

        return back()->with('success', 'Đã lưu kết nối. Khóa sẽ được kiểm tra khi nhập bản mới.');
    }

    public function preview(Request $request, LocalReplica $local)
    {
        abort_unless($local->available() && ($current = $local->current()), 404);
        $data = $request->validate(['q' => 'nullable|string|max:80', 'page' => 'nullable|integer|min:1|max:100000']);
        $page = (int) ($data['page'] ?? 1);
        $q = trim($data['q'] ?? '');
        $offset = ($page - 1) * 30;
        $query = $local->reader($current['slot'])->prepare("SELECT code,recipient_name,total,status,payment_status,amount_due,created_at
            FROM orders WHERE code LIKE ? OR recipient_name LIKE ? ORDER BY id DESC LIMIT 31 OFFSET $offset");
        $query->execute(["%$q%", "%$q%"]);
        $orders = $query->fetchAll(\PDO::FETCH_OBJ);

        return response()->view('admin.backups.replica-preview', compact('orders', 'current', 'q', 'page'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function toggle(Request $request, ReplicaControl $control)
    {
        abort_unless($control->role(), 409, 'Chưa xác định vai trò máy.');
        $data = $request->validate(['enabled' => 'required|boolean']);
        $control->setEnabled((bool) $data['enabled']);

        return back()->with('success', $data['enabled'] ? 'Đã bật đồng bộ.' : 'Đã tạm dừng đồng bộ.');
    }

    public function run(Request $request, ReplicaControl $control)
    {
        abort_unless($control->enabled(), 409, 'Đồng bộ đang tắt.');
        $data = $request->validate(['kind' => ['required', Rule::in(ReplicaControl::KINDS)]]);
        $control->requestRun($data['kind']);

        return redirect()->route('admin.backups.replica.index', ['kind' => $data['kind']])
            ->with('success', 'Đã yêu cầu chạy. Laravel Scheduler sẽ xử lý ở lượt tiếp theo.');
    }
}
