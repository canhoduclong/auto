@extends('layouts.admin')
@section('title', 'Tra cứu đơn hàng dự phòng')
@section('content')
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between flex-wrap gap-2 mb-3">
        <h1 class="h4">Đơn hàng dự phòng <span class="badge bg-secondary">Chỉ đọc</span></h1>
        <a class="btn btn-outline-secondary" href="{{ route('admin.backups.replica.index') }}">Quay lại quản trị local</a>
    </div>
    <div class="alert alert-info">Dữ liệu chụp lúc {{ \Carbon\Carbon::parse($current['captured_at'])->timezone(config('app.display_timezone') ?: config('app.timezone'))->format('d/m/Y H:i:s') }}. Các mục khác vẫn sử dụng dữ liệu lập trình.</div>
    <form class="d-flex gap-2 mb-3" method="get">
        <input class="form-control" name="q" maxlength="80" value="{{ $q }}" aria-label="Tìm đơn" placeholder="Mã đơn hoặc tên người nhận">
        <button class="btn btn-primary text-nowrap">Tìm đơn</button>
    </form>
    <div class="table-responsive">
        <table class="table table-hover bg-white">
            <thead><tr><th>Mã đơn</th><th>Ngày tạo</th><th>Người nhận</th><th>Trạng thái</th><th>Thanh toán</th><th class="text-end">Tổng (₫)</th><th class="text-end">Còn nợ (₫)</th></tr></thead>
            <tbody>
            @forelse(array_slice($orders,0,30) as $order)
                <tr>
                    <td>{{ $order->code }}</td><td>{{ $order->created_at }}</td><td>{{ $order->recipient_name }}</td>
                    <td>{{ $order->status }}</td><td>{{ $order->payment_status }}</td>
                    <td class="text-end">{{ number_format((float)$order->total,0,',','.') }}</td>
                    <td class="text-end">{{ number_format((float)$order->amount_due,0,',','.') }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center py-4">Không tìm thấy đơn hàng.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @if($page > 1)<a class="btn btn-outline-secondary" href="{{ request()->fullUrlWithQuery(['page'=>$page-1]) }}">Trang trước</a>@endif
    @if(count($orders)>30)<a class="btn btn-outline-primary" href="{{ request()->fullUrlWithQuery(['page'=>$page+1]) }}">Trang sau</a>@endif
</div>
@endsection
