@php
    $acknowledgedOrders = $orders->filter(fn ($order) => collect($order->sale_changes_acknowledged)->isNotEmpty())->sortBy('daily_sequence');
@endphp
<div class="card border-success mb-3" id="warehouse-sale-change-confirmed" @if($acknowledgedOrders->isEmpty()) hidden @endif>
    <div class="card-header bg-success-subtle fw-bold">
        Thay đổi từ sale đã xác nhận <span class="badge bg-success ms-1" data-confirmed-count>{{ $acknowledgedOrders->count() }}</span>
    </div>
    <div class="table-responsive">
        <table class="table mb-0 align-middle">
            <thead><tr><th scope="col">STT ưu tiên</th><th scope="col">Khách</th><th scope="col">Nội dung đã xác nhận</th></tr></thead>
            <tbody>
                @foreach($acknowledgedOrders as $changedOrder)
                    @include('warehouse.orders._sale_change_row', [
                        'displayedSaleChanges' => $changedOrder->sale_changes_acknowledged,
                    ])
                @endforeach
            </tbody>
        </table>
    </div>
</div>
