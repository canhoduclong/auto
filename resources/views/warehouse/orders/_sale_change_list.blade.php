@if($saleChangedOrders->isNotEmpty())
    @php
        $saleChangeActor = auth()->user();
        $saleChangeWarehouse = (int) $saleChangeActor->warehouse_id;
        $showSaleChangeSelection = ($orderRoutePrefix ?? 'warehouse') === 'warehouse'
            && ($saleChangeActor->hasRole('admin') || $saleChangeWarehouse > 0);
    @endphp
    <div class="card border-warning mb-3">
        <div class="card-header bg-warning-subtle fw-bold" id="warehouse-sale-change-pending-title">Thay đổi từ sale — chờ xác nhận</div>
        @if($showSaleChangeSelection)
            <form id="warehouse-sale-change-form"
                action="{{ route('warehouse.orders.confirm-selected-sale-changes') }}" method="POST">
                @csrf
                <input type="hidden" name="date" value="{{ $selectedDate }}">
                <div class="d-flex gap-2 p-2 align-items-center flex-wrap">
                    <div class="form-check mb-0">
                        <input type="checkbox" class="form-check-input" id="warehouse-sale-change-all">
                        <label class="form-check-label" for="warehouse-sale-change-all">Chọn tất cả</label>
                    </div>
                    <button type="submit" class="btn btn-warning btn-sm" disabled>
                        <span class="spinner-border spinner-border-sm me-1" aria-hidden="true" hidden></span>
                        <span data-confirm-label>Xác nhận</span>
                    </button>
                    <span class="small text-muted" data-selected-count aria-live="polite"></span>
                </div>
            </form>
            <div id="warehouse-sale-change-result" role="status" aria-atomic="true" hidden></div>
        @endif
        <div class="table-responsive" id="warehouse-sale-change-table">
            <table class="table mb-0 align-middle">
                <thead><tr>@if($showSaleChangeSelection)<th scope="col">Chọn</th>@endif<th>STT ưu tiên</th><th>Khách</th><th>Nội dung thay đổi</th></tr></thead>
                <tbody>
                    @foreach($saleChangedOrders as $changedOrder)
                        @include('warehouse.orders._sale_change_row', $showSaleChangeSelection ? [
                            'canSelectSaleChange' => $saleChangeActor->hasRole('admin') || $saleChangeWarehouse === (int) $changedOrder->warehouse_id,
                        ] : [])
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
