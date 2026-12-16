<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Backup\ReplicaControl;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BackupReplicaController extends Controller
{
    public function index(Request $request, ReplicaControl $control)
    {
        $data = $request->validate(['kind' => ['nullable', Rule::in(ReplicaControl::KINDS)]]);
        $kind = $data['kind'] ?? 'database';
        $role = $control->role();
        $enabled = $control->enabled();
        $status = $control->status($kind);

        return view('admin.backups.replica', compact('role', 'enabled', 'kind', 'status'));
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
