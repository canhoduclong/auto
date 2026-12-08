@if(collect($order->sale_changes_pending)->isNotEmpty())
    <div class="p-3 border-bottom" data-sale-change-banner>
        <strong class="text-warning-emphasis">Đơn điều chỉnh từ sale — chờ xác nhận</strong>
        @foreach($order->sale_changes_pending as $saleChange)
            <div class="small mt-1">{{ $saleChange->note }}</div>
        @endforeach
        @if(!$orderCardReadonly)
            <form method="POST" action="{{ route(request()->routeIs('package.*') ? 'package.orders.confirm-sale-changes' : 'warehouse.orders.confirm-sale-changes', $order) }}" class="mt-2">
                @csrf
                <input type="hidden" name="through_id" value="{{ $order->sale_changes_latest_id }}">
                <button type="submit" class="btn btn-warning fw-bold">Xác Nhận</button>
            </form>
        @endif
    </div>
@elseif($order->sale_changes_confirmed)
    <div class="p-2 text-success fw-semibold" data-sale-change-banner>Đã xác nhận thay đổi từ sale</div>
@endif
