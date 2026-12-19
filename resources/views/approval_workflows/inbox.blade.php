@extends('layouts.site')
@section('content')
<div class="container py-4">
    <h3 class="mb-3">Đơn chờ tôi duyệt ({{ $orders->total() }})</h3>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if(session('error') || $errors->any())<div class="alert alert-danger">{{ session('error') ?: $errors->first() }}</div>@endif
    @if($assigned || $orders->total())
        <details class="card p-3 mb-4">
            <summary>Duyệt tự động của tôi · {{ $rule?->enabled ? 'Đang bật' : 'Đang tắt' }}</summary>
            <form method="post" action="{{ route('assigned-orders.save') }}" class="mt-3">
                @csrf
                <label class="d-block"><input type="checkbox" name="enabled" value="1" @checked($rule?->enabled)> Tự động duyệt cả đơn đang chờ và đơn mới đến lượt tôi</label>
                <label class="d-block"><input type="checkbox" name="require_min_price" value="1" @checked($rule?->require_min_price ?? true)> Kiểm tra giá tối thiểu từng sản phẩm</label>
                <label class="d-block"><input type="checkbox" name="allow_bulk_below_min" value="1" @checked($rule?->allow_bulk_below_min)> Cho phép dưới giá tối thiểu khi đủ số lượng</label>
                <label>Tổng số lượng từ <input class="form-control" type="number" min="1" name="bulk_min_quantity" required value="{{ $rule?->bulk_min_quantity ?? 100 }}"></label>
                <label>Thấp hơn tối đa (đ) <input class="form-control" type="number" step="0.01" min="0" name="bulk_below_min_amount" required value="{{ $rule?->bulk_below_min_amount ?? 0 }}"></label>
                <button class="btn btn-primary">Lưu cấu hình</button>
            </form>
        </details>
    @endif
    @forelse($orders as $order)
        <article class="card p-3 mb-3">
            <h5>{{ $order->code }} · {{ $order->recipient_name }} · {{ number_format($order->total,0,',','.') }} đ</h5>
            <div>Sale: {{ $order->user?->name }} · {{ $order->created_at?->format('d/m/Y H:i') }}</div>
            <div class="my-2">
                @foreach($order->approvals->sortBy('step.step_order') as $approval)
                    <span class="badge {{ $approval->status === 'approved' ? 'bg-success' : 'bg-secondary' }} text-white">
                        Cấp {{ $approval->step->approval_level ?? ($approval->step->parallel ? 1 : $loop->iteration) }} · {{ $approval->step->assignee?->name }}
                        · {{ match ($approval->status) { 'approved' => 'Đã duyệt', 'skipped' => 'Bỏ qua', 'rejected' => 'Từ chối', default => 'Chờ duyệt' } }}
                    </span>
                @endforeach
            </div>
            @foreach($order->items as $item)
                <div>{{ $item->variant?->product?->name ?? 'Sản phẩm #'.$item->product_variant_id }} · {{ $item->variant?->name }} · {{ $item->quantity }} × {{ number_format($item->price,0,',','.') }} đ</div>
            @endforeach
            <form method="post" class="mt-3" action="{{ route('site.orders.approve', $order) }}">
                @csrf
                <input type="text" name="note" maxlength="1000" placeholder="Ghi chú duyệt hoặc lý do từ chối" class="form-control mb-2">
                <button class="btn btn-success" type="submit">Duyệt đơn</button>
                <button class="btn btn-outline-danger" type="submit" formaction="{{ route('site.orders.reject', $order) }}">Từ chối</button>
            </form>
        </article>
    @empty
        <div class="alert alert-light">Không có đơn đến lượt bạn duyệt.</div>
    @endforelse
    {{ $orders->links() }}
</div>
@endsection
