@extends('layouts.admin')
@section('title', 'Đồng bộ sao lưu')

@section('content')
@php
    $labels = ['running' => 'Đang chạy', 'completed' => 'Hoàn tất', 'unchanged' => 'Không có bản mới', 'failed' => 'Thất bại'];
    $colors = ['running' => 'primary', 'completed' => 'success', 'unchanged' => 'secondary', 'failed' => 'danger'];
    $timezone = config('app.display_timezone') ?: config('app.timezone');
    $formatDate = fn ($value) => $value ? \Carbon\Carbon::parse($value)->timezone($timezone)->format('d/m/Y H:i:s') : '—';
    $last = $status['last'] ?? null;
    $latest = $status['latest'] ?? null;
@endphp

<div class="container-fluid py-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h1 class="h4 mb-0">Đồng bộ sao lưu</h1>
        <a class="btn btn-outline-secondary" href="{{ route('admin.backups.replica.index', ['kind' => $kind]) }}">Làm mới</a>
    </div>

    @if(session('success'))
        <div class="alert alert-success" role="status">{{ session('success') }}</div>
    @endif
    @if(!$role)
        <div class="alert alert-warning">
            Chọn một vai trò trong cấu hình triển khai. Trên máy chủ chính bật <code>BACKUP_REPLICA_PUBLISH</code>. Trên máy local bật <code>BACKUP_REPLICA_PULL</code>.
        </div>
    @else
        <section class="card mb-3">
            <div class="card-body d-flex flex-wrap align-items-start justify-content-between gap-3">
                <div>
                    <h2 class="h6 mb-2">{{ $role === 'publish' ? 'Máy chủ tạo bản sao' : 'Máy local nhận bản sao' }}</h2>
                    <span class="badge bg-{{ $enabled ? 'success' : 'secondary' }}">{{ $enabled ? 'Đang bật' : 'Đã tạm dừng' }}</span>
                    @if($role === 'pull' && config('backup_replica.source_url'))
                        <div class="small text-muted mt-2">Máy nguồn {{ parse_url(config('backup_replica.source_url'), PHP_URL_HOST) }}</div>
                    @endif
                </div>
                <form method="POST" action="{{ route('admin.backups.replica.toggle') }}">
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $enabled ? 0 : 1 }}">
                    <button class="btn {{ $enabled ? 'btn-outline-warning' : 'btn-success' }}" type="submit">{{ $enabled ? 'Tạm dừng' : 'Bật đồng bộ' }}</button>
                </form>
            </div>
        </section>

        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
            <nav class="d-flex gap-2" aria-label="Loại bản sao">
                @foreach(['database' => 'Cơ sở dữ liệu', 'full' => 'Cơ sở dữ liệu và tài liệu'] as $value => $label)
                    <a class="btn {{ $kind === $value ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('admin.backups.replica.index', ['kind' => $value]) }}" @if($kind === $value) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <form method="POST" action="{{ route('admin.backups.replica.run') }}">
                @csrf
                <input type="hidden" name="kind" value="{{ $kind }}">
                <button class="btn btn-outline-primary" type="submit" @disabled(!$enabled || !empty($status['pending']))>{{ $role === 'publish' ? 'Tạo bản sao ngay' : 'Kiểm tra và tải ngay' }}</button>
            </form>
        </div>

        <section class="card mb-3">
            <div class="card-body">
                <h2 class="h6">Trạng thái gần nhất</h2>
                <dl class="row mb-0">
                    <dt class="col-sm-4">Lượt chạy gần nhất</dt>
                    <dd class="col-sm-8">
                        @if($last)
                            {{ $formatDate($last['at']) }}
                            <span class="badge bg-{{ $colors[$last['state']] }}">{{ $labels[$last['state']] }}</span>
                            @if($last['state'] === 'failed')<span class="small text-muted">Xem nhật ký Laravel để biết chi tiết.</span>@endif
                        @else
                            —
                        @endif
                    </dd>
                    <dt class="col-sm-4">Bản chụp mới nhất</dt>
                    <dd class="col-sm-8">{{ $formatDate($latest['captured_at'] ?? null) }}</dd>
                    <dt class="col-sm-4">Mã bản sao</dt>
                    <dd class="col-sm-8">{{ $latest['id'] ?? '—' }}</dd>
                </dl>
                @if(!empty($status['pending']))
                    <p class="small text-muted mb-0">Yêu cầu lúc {{ $formatDate($status['pending']['requested_at']) }} đang chờ Scheduler.</p>
                @endif
            </div>
        </section>

        <div class="row g-3">
            <section class="col-lg-6">
                <div class="card">
                    <div class="card-header"><h2 class="h6 mb-0">Lịch sử đồng bộ</h2></div>
                    <div class="table-responsive" style="max-height: 24rem">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Thời gian</th><th>Kết quả</th><th>Mã bản sao</th></tr></thead>
                            <tbody>
                                @forelse($status['history'] ?? [] as $event)
                                    <tr><td>{{ $formatDate($event['at']) }}</td><td><span class="badge bg-{{ $colors[$event['state']] }}">{{ $labels[$event['state']] }}</span></td><td>{{ $event['id'] ?? '—' }}</td></tr>
                                @empty
                                    <tr><td colspan="3" class="text-muted">Chưa có lịch sử đồng bộ.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
            <section class="col-lg-6">
                <div class="card">
                    <div class="card-header"><h2 class="h6 mb-0">Bản sao đang lưu <span class="badge bg-secondary">{{ count($status['files']) }}</span></h2></div>
                    <div class="table-responsive" style="max-height: 24rem">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>Mã bản sao</th><th>Thời gian lưu</th><th class="text-end">Dung lượng</th></tr></thead>
                            <tbody>
                                @forelse($status['files'] as $file)
                                    <tr><td>{{ $file['id'] }}</td><td>{{ $formatDate(\Carbon\Carbon::createFromTimestamp($file['stored_at'])) }}</td><td class="text-end">{{ number_format($file['bytes'] / 1048576, 2, ',', '.') }} MB</td></tr>
                                @empty
                                    <tr><td colspan="3" class="text-muted">Chưa có bản sao trên máy này.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </div>
    @endif
</div>
@endsection
