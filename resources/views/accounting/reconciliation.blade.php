@extends(accounting_layout())

@section('title', 'Đối soát đơn giao hàng')
@section('subtitle', 'Kế toán xác nhận doanh thu sau khi đơn giao/thu tiền hoàn tất')

@section('accounting_content')
@php
    $money = fn ($value) => number_format((float) $value, 0, ',', '.') . 'đ';
    $deliveryStatuses = [
        '' => 'Tất cả',
        'delivered' => 'Đã giao',
        'completed' => 'Hoàn thành',
        'returning' => 'Đang trả',
        'returned_completed' => 'Đã trả xong',
        'cancelled' => 'Đã hủy',
    ];
    $paymentStatuses = [
        '' => 'Tất cả',
        'paid' => 'Đã thanh toán',
        'partially_paid' => 'Thanh toán một phần',
        'partial' => 'Thanh toán một phần',
        'unpaid' => 'Chưa thanh toán',
    ];
    $deliveryStatusMeta = [
        'order_placed' => ['Đã đặt hàng', 'text-bg-secondary'],
        'order_confirmed' => ['Đã xác nhận', 'text-bg-info'],
        'approved' => ['Đã duyệt', 'text-bg-info'],
        'ready_to_pack' => ['Chờ đóng gói', 'text-bg-warning'],
        'packing' => ['Đang đóng gói', 'text-bg-warning'],
        'packed' => ['Đã đóng gói', 'text-bg-primary'],
        'ready_to_ship' => ['Chờ vận chuyển', 'text-bg-primary'],
        'shipping' => ['Đang vận chuyển', 'text-bg-primary'],
        'delivering' => ['Đang giao hàng', 'text-bg-primary'],
        'in_delivery' => ['Đang giao hàng', 'text-bg-primary'],
        'delivered' => ['Đã giao hàng', 'text-bg-success'],
        'completed' => ['Hoàn thành', 'text-bg-success'],
        'returning' => ['Đang trả hàng', 'text-bg-warning'],
        'returned' => ['Hoàn trả', 'text-bg-danger'],
        'returned_completed' => ['Đã trả xong', 'text-bg-danger'],
        'cancelled' => ['Đã hủy', 'text-bg-danger'],
    ];
    $listedMissingOrders = $orders->currentPage() === 1 ? ($missingOrders ?? collect()) : collect();
    $sortLink = function (string $column) use ($sort, $sortDirection): string {
        $nextDirection = $sort === $column && $sortDirection === 'asc' ? 'desc' : 'asc';

        return request()->fullUrlWithQuery([
            'sort' => $column,
            'direction' => $nextDirection,
            'page' => 1,
        ]);
    };
    $sortIcon = fn (string $column): string => $sort === $column
        ? ($sortDirection === 'asc' ? 'bi-caret-up-fill' : 'bi-caret-down-fill')
        : 'bi-arrow-down-up';
@endphp

@include('accounting.partials.reconciliation-adjustments')


@push('styles')
<style>
    .recon-grid {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 16px;
        align-items: start;
    }
    .recon-panel {
        background: #fff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        box-shadow: 0 8px 22px rgba(15, 23, 42, .06);
    }
    .recon-panel .panel-head {
        padding: 14px 16px;
        border-bottom: 1px solid #e2e8f0;
        font-weight: 800;
        color: #0f172a;
    }
    .recon-panel .panel-body { padding: 16px; }
    .recon-filter-panel { position:static; width:100%; min-width:0; }
    .recon-filter-panel.is-pinned { position:sticky; top:var(--recon-sticky-top,72px); z-index:30; }
    .recon-filter-top { display:flex; flex-wrap:wrap; align-items:center; gap:10px; padding:10px 16px; border-bottom:1px solid #e2e8f0; }
    .recon-filter-top > strong { white-space:nowrap; }
    .recon-filter-top .recon-date-shortcuts { flex:1 1 430px; padding:0; border:0; }
    .recon-date-range { display:flex; align-items:center; gap:8px; min-width:0; }
    .recon-date-range label { white-space:nowrap; font-size:.8rem; margin:0; }
    .recon-date-range input { width:145px; min-width:0; }
    @media(max-width:992px) {
        .recon-filter-top .recon-date-shortcuts { order:4; flex-basis:100%; }
        .recon-date-range { flex:1 1 100%; }
        .recon-date-range input { flex:1; width:0; }
        .recon-filter-top .recon-filter-actions { margin-left:auto; }
    }
    .recon-filter-panel.is-collapsed .js-filter-body { display:none; }
    .recon-grid.filter-collapsed { grid-template-columns:minmax(0,1fr); }
    .recon-filter-actions { display:flex; gap:5px; flex:0 0 auto; }
    .recon-stats {
        display: grid;
        grid-template-columns: repeat(5, minmax(0, 1fr));
        gap: 8px;
    }
    .recon-stat {
        display: flex;
        justify-content: space-between;
        gap: 10px;
        padding: 9px 10px;
        border-radius: 10px;
        background: #f8fafc;
        font-size: .88rem;
    }
    .recon-stat strong { color: #0f172a; }
    .recon-order-row {
        cursor: pointer;
    }
    .recon-order-row.active > * {
        background: #fffbeb !important;
    }
    .recon-detail {
        min-height: 260px;
    }
    .recon-detail-layout { display:grid; grid-template-columns:minmax(0,1.45fr) minmax(280px,.75fr); gap:16px; align-items:start; }
    .recon-detail-flow { position:sticky; top:72px; }
    .recon-detail-toolbar { display:flex; gap:6px; }
    .recon-icon-button { width:34px; height:34px; display:inline-flex; align-items:center; justify-content:center; }
    .recon-inline-detail-row.is-pinned > td { background:#eff6ff !important; }
    .recon-inline-detail-row > td {
        padding: 0 0 12px !important;
        border-top: 0;
        background: #f8fafc !important;
    }
    .recon-inline-detail-row:hover > td {
        background: #f8fafc !important;
    }
    .recon-inline-detail-row .recon-detail {
        padding: 10px;
    }
    .recon-bulk-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 10px 12px;
        margin-bottom: 12px;
        border: 1px solid #dbeafe;
        border-radius: 10px;
        background: #eff6ff;
    }
    .recon-detail-section {
        border-top: 1px solid #e2e8f0;
        padding-top: 12px;
        margin-top: 12px;
    }
    .recon-detail-title {
        font-weight: 800;
        color: #0f172a;
        margin-bottom: 8px;
    }
    .recon-kv {
        display: grid;
        grid-template-columns: 150px minmax(0, 1fr);
        gap: 6px 10px;
        font-size: .9rem;
    }
    .recon-kv .k { color: #64748b; }
    .recon-kv .v { font-weight: 650; color: #0f172a; }
    .recon-info-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 10px;
    }
    .recon-info-card {
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        background: #f8fafc;
        padding: 10px 12px;
    }
    .recon-info-card .title {
        font-size: .78rem;
        font-weight: 800;
        text-transform: uppercase;
        letter-spacing: .03em;
        color: #475569;
        margin-bottom: 8px;
    }
    .recon-mini-row {
        display: flex;
        justify-content: space-between;
        gap: 8px;
        font-size: .86rem;
        padding: 2px 0;
    }
    .recon-mini-row span:first-child { color: #64748b; }
    .recon-mini-row span:last-child {
        color: #0f172a;
        font-weight: 700;
        text-align: right;
    }
    .recon-product-discount-row td {
        color: #dc2626;
        border-top: 0;
        padding-top: 2px;
        padding-bottom: 8px;
    }
    .recon-product-discount-row.text-primary td { color: #2563eb; }
    .recon-product-main-row:has(+ .recon-product-discount-row) td { border-bottom: 0; }
    .recon-sort-link {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        color: inherit;
        text-decoration: none;
        white-space: nowrap;
    }
    .recon-sort-link:hover { color: var(--bs-primary); }
    .recon-sort-link .bi { font-size: .72rem; opacity: .7; }
    @media (max-width: 992px) {
        .recon-grid { grid-template-columns: 1fr; }
        .recon-stats { grid-template-columns:repeat(2,minmax(0,1fr)); }
        .recon-detail-layout { grid-template-columns:1fr; }
        .recon-detail-flow { position:static; }
    }

    .recon-panel { min-width: 0; }
    .recon-detail-totals { width: 360px; max-width: 100%; }
    .recon-mobile-tools { display: none; }
    @media (max-width: 992px) {
        .recon-grid, .recon-grid.filter-collapsed { grid-template-columns: minmax(0, 1fr); }
        .recon-filter-panel, .recon-filter-panel.is-collapsed { position: static; width: 100%; min-width: 0; }
        .recon-filter-panel.is-collapsed .js-filter-title { display: block; }
        .recon-filter-panel.is-collapsed .panel-head { justify-content: space-between !important; }

    }
    @media (max-width: 992px) {
        .recon-panel .panel-body, .recon-panel .panel-head { padding: 12px; }
        .recon-mobile-tools { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 12px; }
        .recon-mobile-tools details { width: 100%; }
        .recon-mobile-tools details a { display: inline-block; padding: 10px; }
        .recon-bulk-toolbar { flex-direction: column; align-items: stretch; }
        .recon-bulk-toolbar .btn { flex: 1 1 140px; white-space: normal; }
        .recon-orders-table, .recon-orders-table > tbody { display: block; width: 100%; min-width: 0 !important; }
        .recon-orders-table > thead { display: none; }
        .recon-orders-table > tbody > tr:not(.d-none) { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); margin-bottom: 12px; border: 1px solid #cbd5e1; border-radius: 8px; overflow: hidden; }
        .recon-orders-table > tbody > tr > td { display: block; min-width: 0; padding: 10px; overflow-wrap: anywhere; text-align: left !important; }
        .recon-orders-table td[data-label]::before { content: attr(data-label); display: block; font-size: .75rem; color: #475569; font-weight: 600; margin-bottom: 4px; }
        .recon-orders-table td:nth-child(3), .recon-orders-table td:last-child, .recon-orders-table td[colspan] { grid-column: 1 / -1; }
        .recon-orders-table td:last-child > .d-flex { flex-wrap: wrap; gap: 8px !important; }
        .recon-orders-table .btn { min-height: 44px; white-space: normal; }
        .recon-orders-table .badge { white-space: normal; text-align: left; line-height: 1.5; }
        .recon-orders-table .form-check-input { width: 22px; height: 22px; }
        .recon-detail-layout, .recon-info-grid { grid-template-columns: minmax(0, 1fr); }
        .recon-kv { grid-template-columns: minmax(0, 1fr); }
        .recon-mini-row { flex-wrap: wrap; }
        .recon-detail-toolbar { flex-wrap: wrap; }
        .recon-stat { flex-wrap: wrap; }
        .recon-panel input, .recon-panel select { max-width: 100%; min-width: 0; font-size: 16px; }
        .recon-panel .pagination { flex-wrap: wrap; }
    }
    @media (max-width: 767.98px) {
        .recon-mobile-extra { display:none!important; }
        .recon-inline-detail-row > td { padding:0!important; }
        .recon-inline-detail-row .recon-detail { margin:0; padding:0; }
        .recon-inline-detail-row .panel-head { flex-wrap:wrap; gap:8px; padding:10px; }
        .recon-inline-detail-row .panel-head > span { width:100%; min-width:0; font-size:14px; overflow-wrap:anywhere; }
        .recon-inline-detail-row .recon-detail-toolbar { width:100%; align-items:center; }
        .recon-inline-detail-row .recon-detail-toolbar .badge { white-space:nowrap; }
        .recon-inline-detail-row .js-detail-pin { display:none; }
        .recon-inline-detail-row .recon-detail-section { margin-bottom:10px; padding:0; }
        .recon-product-table,.recon-product-table tbody { display:block; width:100%; }
        .recon-product-table thead { display:none; }
        .recon-product-table tbody tr { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:8px 4px; border-bottom:1px solid #dbe3ec; padding:12px 0; }
        .recon-product-table tbody td { display:block; padding:4px 0!important; min-width:0; border:0; font-size:13px; text-align:left!important; overflow-wrap:anywhere; }
        .recon-product-table tbody td:first-child { grid-column:1/-1; font-size:15px; padding-bottom:8px!important; }
        .recon-product-table tbody td:last-child { text-align:right!important; font-weight:700; }
        .recon-product-table tbody .recon-product-main-row:has(+ .recon-product-discount-row) { border-bottom:0; padding-bottom:4px; }
        .recon-product-table tbody .recon-product-discount-row { padding-top:4px; }
        .recon-product-table td[data-product-label]::before { margin-bottom:4px; }
        .recon-product-table td[data-product-label]:not(:first-child)::before { content:attr(data-product-label); display:block; font-size:11px; color:#64748b; }
        .recon-detail-totals { width:100%; font-size:14px; }
        .recon-detail-totals .recon-mini-row { display:grid; grid-template-columns:minmax(0,1fr) auto; gap:8px; }
    }
    @media (max-width: 360px) {
        .recon-orders-table > tbody > tr:not(.d-none) { grid-template-columns: minmax(0, 1fr); }
        .recon-filter-panel .row > [class*="col-"] { width: 100%; }
        .recon-stats { grid-template-columns:minmax(0,1fr); }
    }
    .recon-date-shortcuts { display: flex; gap: 6px; overflow-x: auto; max-width: 100%; padding: 10px; border-bottom: 1px solid #e2e8f0; scrollbar-width: thin; }
    .recon-date-shortcut { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 5px; min-height: 38px; padding: 6px 9px; border: 1px solid #cbd5e1; border-radius: 999px; text-decoration: none; color: #334155; background: #fff; font-size: .78rem; font-weight: 600; }
    .recon-date-shortcut:hover, .recon-date-shortcut:focus-visible { background: #eff6ff; border-color: #2563eb; color: #1d4ed8; }
    .recon-date-shortcut.is-active { color: #1d4ed8; background: #eff6ff; border-color: #2563eb; }
    .recon-date-count { padding: 2px 5px; border-radius: 999px; background: #e2e8f0; font-size: .7rem; }
    .recon-date-shortcut.is-active .recon-date-count { background: #2563eb; color: white; }
    @media (max-width: 992px) { .recon-date-shortcut { min-height: 44px; } }
</style>
@endpush

<div class="recon-grid" id="reconGrid">
    <div class="recon-panel recon-filter-panel" id="reconFilterPanel">
        <form method="GET" id="reconFilters">
        <input type="hidden" name="sort" value="{{ $sort }}">
        <input type="hidden" name="direction" value="{{ $sortDirection }}">
        <div class="recon-filter-top">
            <strong>Tổng quan</strong>
        <nav class="recon-date-shortcuts" aria-label="Chọn nhanh ngày nghiệp vụ">
            @foreach($businessDateShortcuts as $shortcut)
                <a class="recon-date-shortcut {{ $shortcut['active'] ? 'is-active' : '' }}"
                   href="{{ request()->fullUrlWithQuery(['business_date_from' => $shortcut['date'], 'business_date_to' => $shortcut['date'], 'business_date' => null, 'date' => null, 'date_field' => null, 'page' => null]) }}"
                   @if($shortcut['active']) aria-current="date" @endif
                   title="Ngày {{ $shortcut['date'] }}: {{ $shortcut['count'] }} đơn hiện có, chưa áp dụng các bộ lọc khác">
                    <span>{{ $shortcut['label'] }}</span>
                    <span class="recon-date-count">{{ $shortcut['count'] }}</span>
                </a>
            @endforeach
        </nav>
            <div class="recon-date-range">
                <label for="recon-business-from">Ngày tạo</label>
                <input id="recon-business-from" class="form-control" aria-label="Ngày lên đơn từ" type="date" name="business_date_from" value="{{ $businessDateFrom }}">
                <input class="form-control" aria-label="Ngày lên đơn đến" type="date" name="business_date_to" value="{{ $businessDateTo }}">
            </div>
            <div class="recon-date-range">
                <label for="recon-delivered-from">Ngày giao</label>
                <input id="recon-delivered-from" class="form-control" aria-label="Ngày giao từ" type="date" name="delivered_date_from" value="{{ $deliveredDateFrom }}">
                <input class="form-control" aria-label="Ngày giao đến" type="date" name="delivered_date_to" value="{{ $deliveredDateTo }}">
            </div>
            <div class="recon-filter-actions">
                <button type="button" class="btn btn-sm btn-outline-primary recon-icon-button" id="reconFilterPin" aria-pressed="true" title="Bỏ neo bộ lọc"><i class="bi bi-pin-angle-fill"></i></button>
                <button type="button" class="btn btn-sm btn-outline-secondary recon-icon-button" id="reconFilterToggle" title="Thu gọn bộ lọc"><i class="bi bi-chevron-up"></i></button>
            </div>
        </div>
        <div class="panel-body js-filter-body">
            <div class="row g-2">
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label">Sale</label>
                    <select class="form-select" name="sale_id">
                        <option value="0">Tất cả</option>
                        @foreach($sales as $sale)
                            <option value="{{ $sale->id }}" {{ (int) $saleId === (int) $sale->id ? 'selected' : '' }}>{{ $sale->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label">Shipper</label>
                    <select class="form-select" name="shipper_id">
                        <option value="0">Tất cả</option>
                        @foreach($shippers as $shipper)
                            <option value="{{ $shipper->id }}" {{ (int) $shipperId === (int) $shipper->id ? 'selected' : '' }}>{{ $shipper->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label">Giao hàng</label>
                    <select class="form-select" name="status">
                        @foreach($deliveryStatuses as $value => $label)
                            <option value="{{ $value }}" {{ $status === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label">Thanh toán</label>
                    <select class="form-select" name="payment_status">
                        @foreach($paymentStatuses as $value => $label)
                            <option value="{{ $value }}" {{ $paymentStatus === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-4 col-xl-2">
                    <label class="form-label">Xác nhận kế toán</label>
                    <select class="form-select" name="accounting_status">
                        <option value="" {{ $accountingStatus === '' ? 'selected' : '' }}>Tất cả</option>
                        <option value="pending" {{ $accountingStatus === 'pending' ? 'selected' : '' }}>Chưa xác nhận</option>
                        <option value="confirmed" {{ $accountingStatus === 'confirmed' ? 'selected' : '' }}>Đã xác nhận</option>
                    </select>
                </div>
                <div class="col-12 col-md-4 col-xl-2 d-grid align-self-end">
                    <button class="btn btn-primary">Lọc đối soát</button>
                </div>
            </div>
        </div>
        </form>
    </div>

    <div class="recon-panel">
        <div class="panel-head d-flex justify-content-between align-items-center">
            <span>Danh sách đơn hàng</span>
            <span class="badge text-bg-light border">{{ $orders->total() }} đơn</span>
        </div>
        <div class="panel-body">
            <div class="recon-bulk-toolbar">
                <div>
                    <div class="fw-bold">Quản trị đối soát</div>
                    <div class="small text-muted" id="reconSelectionText">Chưa chọn đơn nào</div>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button class="btn btn-success" type="button" id="bulkConfirmButton" disabled>
                        Xác nhận đã chọn
                    </button>
                    <button class="btn btn-outline-danger" type="button" id="bulkCancelButton" disabled>
                        Hủy xác nhận đã chọn
                    </button>
                </div>
            </div>
            <div class="alert d-none" id="reconBulkResult" role="alert"></div>
            <div class="recon-mobile-tools">
                <button type="button" class="btn btn-outline-primary" onclick="document.getElementById('selectAllReconciliation').click()">Chọn / bỏ chọn tất cả</button>
                <details>
                    <summary>Sắp xếp danh sách</summary>
                    @foreach(['customer' => 'Khách hàng', 'status' => 'Giao hàng', 'paid' => 'Đã thu', 'due' => 'Còn thiếu', 'sale' => 'Sale', 'shipper' => 'Shipper', 'shipping_fee' => 'Phí giao hàng', 'accounting_status' => 'Kế toán', 'date' => 'Ngày giao'] as $column => $label)
                        <a href="{{ $sortLink($column) }}">{{ $label }} <i class="bi {{ $sortIcon($column) }}"></i></a>
                    @endforeach
                </details>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle recon-orders-table">
                    <thead>
                        <tr>
                            <th style="width: 38px">
                                <input class="form-check-input" type="checkbox" id="selectAllReconciliation" aria-label="Chọn tất cả đơn có thể xử lý đối soát">
                            </th>
                            <th class="text-center" style="width: 52px">STT</th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('customer') }}">Khách hàng <i class="bi {{ $sortIcon('customer') }}"></i></a></th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('status') }}">Giao hàng <i class="bi {{ $sortIcon('status') }}"></i></a></th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('paid') }}">Đã thu <i class="bi {{ $sortIcon('paid') }}"></i></a></th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('due') }}">Còn thiếu <i class="bi {{ $sortIcon('due') }}"></i></a></th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('sale') }}">Sale <i class="bi {{ $sortIcon('sale') }}"></i></a></th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('shipper') }}">Shipper <i class="bi {{ $sortIcon('shipper') }}"></i></a></th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('shipping_fee') }}">Phí giao hàng thu khách <i class="bi {{ $sortIcon('shipping_fee') }}"></i></a></th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('accounting_status') }}">Kế toán <i class="bi {{ $sortIcon('accounting_status') }}"></i></a></th>
                            <th><a class="recon-sort-link" href="{{ $sortLink('date') }}">Giao <i class="bi {{ $sortIcon('date') }}"></i></a></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($listedMissingOrders as $missingOrder)
                        @php
                            $missingDue = max(0, $missingOrder->total - $missingOrder->paid_amount);
                            try {
                                $missingCreatedDate = $missingOrder->created_at
                                    ? \Carbon\Carbon::parse($missingOrder->created_at)->format('d/m/Y')
                                    : '-';
                            } catch (\Throwable) {
                                $missingCreatedDate = '-';
                            }
                        @endphp
                        <tr class="table-danger">
                            <td data-label="Chọn"><input class="form-check-input" type="checkbox" disabled title="Đơn gốc đã bị xóa"></td>
                            <td data-label="STT" class="text-center text-muted">{{ $loop->iteration }}</td>
                            <td data-label="Khách hàng" class="fw-bold">
                                {{ $missingOrder->customer_name }}
                                <span class="small text-muted fw-normal d-block mt-1">{{ $missingOrder->code }}, Ngày {{ $missingCreatedDate }}</span>
                                <span class="badge text-bg-dark d-block mt-1">Không còn dữ liệu đơn thực tế</span>
                                <span class="small text-danger d-block mt-1">Admin xóa: {{ $missingOrder->admin_delete_reason }}</span>
                            </td>
                            <td data-label="Giao hàng"><span class="badge text-bg-secondary">Đã xóa</span></td>
                            <td data-label="Đã thu" class="text-success fw-semibold">{{ $money($missingOrder->paid_amount) }}</td>
                            <td data-label="Còn thiếu" class="{{ $missingDue > 0 ? 'text-danger' : 'text-success' }} fw-semibold">{{ $money($missingDue) }}</td>
                            <td data-label="Sale">{{ $missingOrder->sale_name }}</td>
                            <td data-label="Shipper">{{ $missingOrder->shipper_name }}</td>
                            <td data-label="Phí giao hàng thu khách">{{ $money($missingOrder->shipping_fee) }}</td>
                            <td data-label="Kế toán"><span class="badge text-bg-danger">Không thể đối soát</span></td>
                            <td data-label="Ngày giao">{{ $missingOrder->delivered_at ? \Carbon\Carbon::parse($missingOrder->delivered_at)->format('d/m/Y H:i') : '-' }}</td>
                            <td data-label="Thao tác">
                                @if($canExcludeMissingOrders ?? false)
                                <form method="POST" action="{{ route('accounting.reconciliation.exclude-missing', $missingOrder->deleted_record_id) }}" class="js-exclude-invalid-order-form">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="reason" value="">
                                    <button class="btn btn-sm btn-danger" type="submit">
                                        <i class="bi bi-trash me-1"></i>Xóa khỏi kế toán
                                    </button>
                                </form>
                                @else
                                    <span class="small text-muted">Chờ cập nhật dữ liệu để xóa</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    @forelse($orders as $order)
                        @php
                            $recon = $order->accountingReconciliation;
                            $oldDebt = $oldDebtCollections->get($order->id);
                            $isConfirmed = $recon?->status === \App\Models\AccountingReconciliation::STATUS_CONFIRMED;
                            $isMissingOrder = $order->trash_at !== null;
                            $isCancelledOrder = $order->status === \App\Models\Order::STATUS_CANCELLED;
                            $isInvalidOrder = $isMissingOrder || $isCancelledOrder;
                            $canCancel = ! $isInvalidOrder && $isConfirmed && ! $order->accounting_sales_import_batch_id;
                            $canConfirm = ! $isInvalidOrder && (bool) $order->reconciliation_can_confirm;
                            $canSelect = $canConfirm || $canCancel;
                            $selectionTitle = $canConfirm
                                ? 'Chọn đơn để xác nhận'
                                : ($canCancel ? 'Chọn đơn để hủy xác nhận' : ($order->reconciliation_block_reason ?: 'Không thể xử lý đơn này'));
                            $paidAmount = (float) ($order->reconciliation_paid_amount ?? $order->amount_paid ?? 0);
                            $dueAmount = (float) ($order->reconciliation_due_amount ?? $order->amount_due ?? 0);
                        @endphp
                        <tr class="recon-order-row {{ $isInvalidOrder ? 'table-danger' : '' }}" data-order-id="{{ $order->id }}" data-can-confirm="{{ $canConfirm ? '1' : '0' }}" data-can-cancel="{{ $canCancel ? '1' : '0' }}" data-cancel-allowed="{{ $order->accounting_sales_import_batch_id ? '0' : '1' }}" data-detail-url="{{ route('accounting.reconciliation.detail', $order) }}" data-confirm-url="{{ route('accounting.reconciliation.confirm', $order) }}" data-old-debt-url="{{ route('accounting.reconciliation.old-debt.approve', $order) }}" data-cancel-url="{{ route('accounting.reconciliation.cancel', $order) }}">
                            <td data-label="Chọn">
                                <input
                                    class="form-check-input js-recon-select"
                                    type="checkbox"
                                    value="{{ $order->id }}"
                                    aria-label="Chọn đơn {{ $order->code }}"
                                    title="{{ $selectionTitle }}"
                                    {{ $canSelect ? '' : 'disabled' }}
                                >
                            </td>
                            <td data-label="STT" class="text-center text-muted">{{ ($orders->firstItem() ?? 1) + $loop->index + ($missingOrders ?? collect())->count() }}</td>
                            <td data-label="Khách hàng" class="fw-bold">
                                {{ $order->customer?->name ?? '-' }}
                                @if(\App\Support\AccountingOrderAmounts::orderDiscount($order) > 0)
                                <div class="small text-danger fw-normal">Chiết khấu tiền hàng: −{{ $money(\App\Support\AccountingOrderAmounts::orderDiscount($order)) }}</div>
                                @endif
                                @if(($oldDebt['amount'] ?? 0) > 0)
                                    <div class="small fw-normal">
                                        Thu tiền công nợ: <strong>{{ $money($oldDebt['amount']) }}</strong>
                                        <span class="badge js-old-debt-status {{ $oldDebt['approved'] ? 'text-bg-success' : 'text-bg-warning' }}">{{ $oldDebt['approved'] ? 'Đã duyệt' : 'Chờ duyệt' }}</span>
                                    </div>
                                @endif
                                <span class="small text-muted fw-normal d-block mt-1">{{ $order->code }}, Ngày {{ optional($order->created_at)->format('d/m/Y') ?: '-' }}</span>
                                @if($isMissingOrder)
                                    <span class="badge text-bg-dark d-block mt-1">Không còn tồn tại</span>
                                @elseif($isCancelledOrder)
                                    <span class="badge text-bg-danger d-block mt-1">Đơn đã hủy</span>
                                @endif
                            </td>
                            @php($orderStatusMeta = $deliveryStatusMeta[$order->status] ?? [$order->status, 'text-bg-secondary'])
                            <td data-label="Giao hàng"><span class="badge {{ $orderStatusMeta[1] }}">{{ $orderStatusMeta[0] }}</span></td>
                            <td data-label="Đã thu" class="text-success fw-semibold">{{ $money($paidAmount) }}</td>
                            <td data-label="Còn thiếu" class="{{ $dueAmount > 0 ? 'text-danger' : 'text-success' }} fw-semibold">{{ $money($dueAmount) }}</td>
                            <td data-label="Sale">{{ $order->user?->short_name ?: ($order->user?->name ?? '-') }}</td>
                            <td data-label="Shipper">{{ $order->shipper?->name ?? '-' }}</td>
                            <td data-label="Phí giao hàng thu khách">{{ $money(($order->collect_customer_shipping_fee ?? false) ? $order->customer_shipping_fee : 0) }}</td>
                            <td data-label="Kế toán" class="js-accounting-status">
                                <span class="badge {{ $isConfirmed ? 'text-bg-success' : 'text-bg-warning' }}">
                                    {{ $isConfirmed ? 'Đã xác nhận' : 'Chưa xác nhận' }}
                                </span>
                            </td>
                            <td data-label="Ngày giao">{{ optional($order->delivered_at)->format('d/m/Y H:i') ?: '-' }}</td>
                            <td data-label="Thao tác">
                                <div class="d-flex gap-1">
                                    <button class="btn btn-sm btn-outline-primary js-recon-toggle" type="button">Xem</button>
                                    <button
                                        class="btn btn-sm btn-outline-success js-recon-confirm {{ $isConfirmed ? 'd-none' : '' }}"
                                        type="button"
                                        title="{{ $canConfirm ? 'Xác nhận riêng đơn này' : ($order->reconciliation_block_reason ?: 'Không thể xác nhận đơn này') }}"
                                        {{ $canConfirm ? '' : 'disabled' }}
                                    >Xác nhận</button>
                                    <button
                                        class="btn btn-sm btn-outline-danger js-recon-cancel {{ $canCancel ? '' : 'd-none' }}"
                                        type="button"
                                        title="Hủy xác nhận đối soát và gỡ doanh thu, hoa hồng của đơn"
                                    >Hủy</button>
                                    @if($isInvalidOrder && ($canExcludeReconciliationOrders ?? false))
                                        <form method="POST" action="{{ route('accounting.reconciliation.exclude', $order) }}" class="js-exclude-invalid-order-form">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="reason" value="">
                                            <button class="btn btn-sm btn-danger" type="submit" title="Xóa đơn lỗi khỏi danh sách đối soát">
                                                <i class="bi bi-trash me-1"></i>Xóa
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        @if($listedMissingOrders->isEmpty())
                        <tr><td colspan="12" class="text-center text-muted py-4">Không có đơn giao hàng cần đối soát.</td></tr>
                        @endif
                    @endforelse
                    @if($orders->isNotEmpty())
                        <tr class="recon-inline-detail-row d-none" id="reconciliationDetailRow">
                            <td colspan="12">
                                <div class="recon-detail" id="reconciliationDetail"></div>
                            </td>
                        </tr>
                    @endif
                    </tbody>
                </table>
            </div>

            {{ $orders->links() }}
            <footer class="border-top mt-3 pt-3" aria-label="Tổng hợp đối soát">
            <div class="recon-stats">
                <div class="recon-stat"><span>Tổng số đơn</span><strong>{{ number_format($stats['total_orders']) }}</strong></div>
                <div class="recon-stat"><span>Tổng mặt hàng bán</span><strong>{{ number_format($stats['total_items']) }}</strong></div>
                <div class="recon-stat"><span>Tổng giá trị hàng bán</span><strong>{{ $money($stats['total_goods']) }}</strong></div>
                <div class="recon-stat"><span>Chiết khấu đơn hàng</span><strong class="text-danger">{{ $money($stats['total_order_discount']) }}</strong></div>
                <div class="recon-stat"><span>Tổng doanh thu</span><strong>{{ $money($stats['total_revenue']) }}</strong></div>
                <div class="recon-stat"><span>Tổng đã thanh toán</span><strong class="text-success">{{ $money($stats['total_paid']) }}</strong></div>
                <div class="recon-stat"><span>Tổng còn thiếu</span><strong class="text-danger">{{ $money($stats['total_due']) }}</strong></div>
                <div class="recon-stat"><span>Tổng phí giao hàng thu khách</span><strong>{{ $money($stats['total_shipping_fee']) }}</strong></div>
                <div class="recon-stat"><span>Tổng đơn hoàn/trả</span><strong>{{ number_format($stats['return_orders']) }}</strong></div>
                <div class="recon-stat"><span>Đã kế toán xác nhận</span><strong class="text-success">{{ number_format($stats['confirmed']) }}</strong></div>
                <div class="recon-stat"><span>Chưa kế toán xác nhận</span><strong class="text-warning">{{ number_format($stats['pending']) }}</strong></div>
            </div>
            </footer>
        </div>
    </div>
</div>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const filterPanel = document.getElementById('reconFilterPanel');
    const filterToggle = document.getElementById('reconFilterToggle');
    const filterPin = document.getElementById('reconFilterPin');
    let filterPinned = localStorage.getItem('accountingReconciliationTopFilterPinned') !== '0';
    function paintFilterPin() {
        const topbar = document.querySelector('.acc-topbar');
        const top = topbar && getComputedStyle(topbar).position === 'sticky' ? topbar.getBoundingClientRect().height : 0;
        filterPanel?.style.setProperty('--recon-sticky-top', `${top}px`);
        filterPanel?.classList.toggle('is-pinned', filterPinned);
        filterPin?.setAttribute('aria-pressed', String(filterPinned));
        if (filterPin) {
            filterPin.title = filterPinned ? 'Bỏ neo bộ lọc' : 'Neo bộ lọc khi cuộn';
            filterPin.querySelector('i').className = filterPinned ? 'bi bi-pin-angle-fill' : 'bi bi-pin-angle';
        }
    }
    filterPin?.addEventListener('click', function () {
        filterPinned = !filterPinned;
        localStorage.setItem('accountingReconciliationTopFilterPinned', filterPinned ? '1' : '0');
        paintFilterPin();
    });
    window.addEventListener('resize', paintFilterPin);
    paintFilterPin();
    let filterCollapsed = false;
    filterToggle?.addEventListener('click', function () {
        filterCollapsed = !filterCollapsed;
        filterPanel?.classList.toggle('is-collapsed', filterCollapsed);
        filterToggle.setAttribute('aria-expanded', String(!filterCollapsed));
        filterToggle.title = filterCollapsed ? 'Mở bộ lọc' : 'Thu gọn bộ lọc';
        filterToggle.setAttribute('aria-label', filterToggle.title);
        filterToggle.querySelector('i').className = filterCollapsed ? 'bi bi-chevron-down' : 'bi bi-chevron-up';
    });
    filterToggle?.setAttribute('aria-expanded', 'true');

    document.querySelectorAll('.js-exclude-invalid-order-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!confirm('Xóa đơn này khỏi danh sách đối soát kế toán? Dữ liệu gốc của đơn vẫn được giữ lại.')) return;

            const reason = prompt('Nhập lý do xóa khỏi đối soát:', 'Đơn không còn hiệu lực');
            if (reason === null || reason.trim() === '') return;

            form.querySelector('input[name="reason"]').value = reason.trim();
            form.submit();
        });
    });

    const detailBox = document.getElementById('reconciliationDetail');
    const detailRow = document.getElementById('reconciliationDetailRow');
    const selectAllCheckbox = document.getElementById('selectAllReconciliation');
    const bulkConfirmButton = document.getElementById('bulkConfirmButton');
    const bulkCancelButton = document.getElementById('bulkCancelButton');
    const selectionText = document.getElementById('reconSelectionText');
    const bulkResult = document.getElementById('reconBulkResult');
    const bulkConfirmUrl = @json(route('accounting.reconciliation.bulk-confirm'));
    const bulkCancelUrl = @json(route('accounting.reconciliation.bulk-cancel'));
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const money = (value) => new Intl.NumberFormat('vi-VN').format(Number(value || 0)) + 'đ';
    const esc = (value) => String(value ?? '-').replace(/[&<>"']/g, (ch) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[ch]));
    let activeOrderId = null;
    let detailRequestId = 0;

    function section(title, rows) {
        return `<div class="recon-detail-section"><div class="recon-detail-title">${esc(title)}</div><div class="recon-kv">${rows.map(([k, v]) => `<div class="k">${esc(k)}</div><div class="v">${v}</div>`).join('')}</div></div>`;
    }

    function infoCard(title, rows) {
        return `<div class="recon-info-card">
            <div class="title">${esc(title)}</div>
            ${rows.map(([k, v]) => `<div class="recon-mini-row"><span>${esc(k)}</span><span>${v}</span></div>`).join('')}
        </div>`;
    }

    function selectedOrderIds() {
        return Array.from(document.querySelectorAll('.js-recon-select:checked')).map(input => input.value);
    }

    function selectedActionOrderIds(action) {
        return Array.from(document.querySelectorAll('.js-recon-select:checked'))
            .filter(input => input.closest('.recon-order-row')?.dataset[action] === '1')
            .map(input => input.value);
    }

    function updateSelectionState() {
        const available = Array.from(document.querySelectorAll('.js-recon-select:not(:disabled)'));
        const selected = selectedOrderIds();
        const confirmable = selectedActionOrderIds('canConfirm');
        const cancellable = selectedActionOrderIds('canCancel');
        if (selectionText) {
            selectionText.textContent = selected.length
                ? `Đã chọn ${selected.length} đơn (${confirmable.length} có thể xác nhận, ${cancellable.length} có thể hủy)`
                : 'Chưa chọn đơn nào';
        }
        if (bulkConfirmButton) {
            bulkConfirmButton.disabled = confirmable.length === 0;
            bulkConfirmButton.textContent = confirmable.length ? `Xác nhận ${confirmable.length} đơn đã chọn` : 'Xác nhận đã chọn';
        }
        if (bulkCancelButton) {
            bulkCancelButton.disabled = cancellable.length === 0;
            bulkCancelButton.textContent = cancellable.length ? `Hủy xác nhận ${cancellable.length} đơn đã chọn` : 'Hủy xác nhận đã chọn';
        }
        if (selectAllCheckbox) {
            selectAllCheckbox.disabled = available.length === 0;
            selectAllCheckbox.checked = available.length > 0 && selected.length === available.length;
            selectAllCheckbox.indeterminate = selected.length > 0 && selected.length < available.length;
        }
    }

    function markRowConfirmed(orderId) {
        const row = document.querySelector(`.recon-order-row[data-order-id="${CSS.escape(String(orderId))}"]`);
        if (!row) return;
        row.dataset.canConfirm = '0';
        row.dataset.canCancel = row.dataset.cancelAllowed;
        const statusCell = row.querySelector('.js-accounting-status');
        if (statusCell) statusCell.innerHTML = '<span class="badge text-bg-success">Đã xác nhận</span>';
        const checkbox = row.querySelector('.js-recon-select');
        if (checkbox) {
            checkbox.checked = false;
            checkbox.disabled = row.dataset.canCancel !== '1';
            checkbox.title = row.dataset.canCancel === '1' ? 'Chọn đơn để hủy xác nhận' : 'Đơn đã được kế toán xác nhận.';
        }
        const confirmButton = row.querySelector('.js-recon-confirm');
        if (confirmButton) {
            confirmButton.disabled = true;
            confirmButton.classList.add('d-none');
            confirmButton.title = 'Đơn đã được kế toán xác nhận.';
        }
        if (row.dataset.canCancel === '1') row.querySelector('.js-recon-cancel')?.classList.remove('d-none');
        updateSelectionState();
    }

    function markRowPending(orderId) {
        const row = document.querySelector(`.recon-order-row[data-order-id="${CSS.escape(String(orderId))}"]`);
        if (!row) return;
        row.dataset.canConfirm = '1';
        row.dataset.canCancel = '0';
        const statusCell = row.querySelector('.js-accounting-status');
        if (statusCell) statusCell.innerHTML = '<span class="badge text-bg-warning">Chưa xác nhận</span>';
        const checkbox = row.querySelector('.js-recon-select');
        if (checkbox) {
            checkbox.checked = false;
            checkbox.disabled = false;
            checkbox.title = 'Chọn đơn để xác nhận';
        }
        const confirmButton = row.querySelector('.js-recon-confirm');
        if (confirmButton) {
            confirmButton.disabled = false;
            confirmButton.classList.remove('d-none');
            confirmButton.title = 'Xác nhận riêng đơn này';
        }
        row.querySelector('.js-recon-cancel')?.classList.add('d-none');
        updateSelectionState();
    }

    function showBulkResult(message, isSuccess = true) {
        if (!bulkResult) return;
        bulkResult.textContent = message;
        bulkResult.className = `alert ${isSuccess ? 'alert-success' : 'alert-danger'}`;
    }

    function renderDetail(data, row) {
        const order = data.order || {};
        const recon = data.reconciliation || {};
        const weight = value => value == null ? 'Chưa có' : Number(value).toLocaleString('vi-VN', {maximumFractionDigits: 3}) + ' kg';
        const chargeMoney = value => value == null ? 'Chờ xác nhận khối lượng' : money(value);
        const difference = order.current_calculated_total == null ? 0 : Math.round((Number(order.current_calculated_total || 0) - Number(order.total || 0)) * 100) / 100;
        const items = (data.items || []).map(item => {
            const quantity = Number(item.packed_quantity ?? item.quantity ?? 0).toLocaleString('vi-VN');
            const quantitySource = item.packed_quantity != null ? 'Kho đóng' : 'Theo đơn';
            const adjustmentType = item.discount_type === 'increase' ? 'increase' : 'decrease';
            const adjustmentAmount = Number(item.discount_total || 0);
            const inUse = source => item.pricing_source === source ? '<div class="small text-success">Dùng tính tiền</div>' : '';
            const adjustedWeight = item.adjusted_weight_pending
                ? `${weight(item.adjusted_weight)}<div class="small text-muted">Chờ áp dụng</div>
                    ${item.approved_adjusted_weight != null ? `<div class="small text-success">Đang tính theo ${weight(item.approved_adjusted_weight)}</div>` : ''}`
                : `${weight(item.adjusted_weight)}${inUse('Khối lượng điều chỉnh đã xác nhận')}`;
            const adjustmentRow = adjustmentAmount > 0 ? `
            <tr class="recon-product-discount-row ${adjustmentType === 'increase' ? 'text-primary' : 'text-danger'}">
                <td><span class="fw-semibold">${adjustmentType === 'increase' ? 'Điều chỉnh tăng:' : 'Giảm giá:'}</span></td>
                <td>${esc(item.size || '-')}</td>
                <td class="text-end">${quantity}</td>
                <td class="text-end">${esc(item.total_label || 'Chưa có')}</td>
                <td class="text-end">${weight(item.packed_weight)}</td>
                <td class="text-end">${weight(item.delivered_weight)}</td>
                <td class="text-end">${weight(item.adjusted_weight)}</td>
                <td class="text-end">${adjustmentType === 'increase' ? '+' : '-'}${money(item.unit_discount)}</td>
                <td class="text-end fw-semibold">${adjustmentType === 'increase' ? '+' : '-'}${money(adjustmentAmount)}</td>
            </tr>` : '';

            return `<tr class="recon-product-main-row">
                <td>
                    <div class="fw-semibold">${esc(item.product_name || item.name)} <span class="small text-muted fw-normal">${item.variant_name ? esc(item.variant_name) : ''} ${item.sku ? `(${esc(item.sku)})` : ''}</span></div>
                </td>
                <td>${esc(item.size || '-')}</td>
                <td class="text-end">${quantity}<div class="small text-muted">${quantitySource}</div></td>
                <td class="text-end">${esc(item.total_label || 'Chưa có')}</td>
                <td class="text-end">${weight(item.packed_weight)}${inUse('Khối lượng tại kho')}</td>
                <td class="text-end">${weight(item.delivered_weight)}${inUse('Khối lượng thực giao')}</td>
                <td class="text-end">${adjustedWeight}</td>
                <td class="text-end">${money(item.unit_price)}</td>
                <td class="text-end fw-semibold">${item.pricing_quantity == null ? 'Chưa tính' : money(item.line_total)}</td>
            </tr>${adjustmentRow}`;
        }).join('');
        const returns = (data.returns || []).length
            ? (data.returns || []).map(ret => `<div class="border rounded p-2 mb-2">
                <div class="fw-semibold">Trạng thái: ${esc(ret.status)} | Hoàn: ${money(ret.refund_amount)}</div>
                <div class="small text-muted">Lý do: ${esc(ret.reason)} | Kho: ${esc(ret.warehouse)} | Nhận: ${esc(ret.confirmed_by)} ${esc(ret.confirmed_at || '')}</div>
                <ul class="mb-0 small">${(ret.items || []).map(item => `<li>${esc(item.name)} - SL ${Number(item.quantity || 0).toLocaleString('vi-VN')}</li>`).join('')}</ul>
            </div>`).join('')
            : '<div class="text-muted">Không có hàng trả.</div>';

        const confirmUrl = row?.dataset.confirmUrl;
        const cancelUrl = row?.dataset.cancelUrl;
        const confirmButton = recon.status === 'confirmed'
            ? `<div>
                <span class="badge text-bg-success">Đã xác nhận bởi ${esc(recon.confirmed_by || '-')} lúc ${esc(recon.confirmed_at || '-')}</span>
                ${recon.can_cancel ? `<form id="reconCancelForm" data-cancel-url="${esc(cancelUrl)}" class="mt-3">
                    <label class="form-label">Lý do hủy đối soát</label>
                    <textarea class="form-control mb-2" name="reason" rows="2" minlength="3" maxlength="1000" required></textarea>
                    <button class="btn btn-outline-danger" type="submit">Hủy</button>
                </form>` : ''}
            </div>`
            : `<form id="reconConfirmForm" data-confirm-url="${esc(confirmUrl)}" class="mt-2">
                <label class="form-label">Ghi chú xác nhận</label>
                <textarea class="form-control mb-2" name="note" rows="2" maxlength="1000"></textarea>
                <button class="btn btn-success" type="submit" ${recon.can_confirm ? '' : 'disabled'}>Kế toán xác nhận</button>
                ${recon.can_confirm ? '' : `<div class="text-danger small mt-2">${esc(recon.block_reason || 'Chưa đủ điều kiện xác nhận.')}</div>`}
            </form>`;

        const oldDebt = data.old_debt_collection;
        const deliveryNote = data.delivery_note;
        const deliveryNoteRows = [
            ['Bọc', Number(deliveryNote.package_count) > 0 ? Number(deliveryNote.package_count).toLocaleString('vi-VN') : '—'],
            ['Tiền hàng sau chiết khấu', money(deliveryNote.goods_after_discount)],
        ];
        if (Number(deliveryNote.shipping_fee) > 0) {
            deliveryNoteRows.push(['Phí ship', money(deliveryNote.shipping_fee)]);
        }
        if (Number(deliveryNote.old_debt_amount) > 0) {
            deliveryNoteRows.push(['Thu tiền công nợ', money(deliveryNote.old_debt_amount)]);
        }
        const deliveryVatPercent = Number(deliveryNote.vat_percent);
        const deliveryVatLabel = deliveryVatPercent > 0
            ? `VAT (${deliveryVatPercent.toLocaleString('vi-VN', {maximumFractionDigits: 0})}%)`
            : 'VAT';
        deliveryNoteRows.push([deliveryVatLabel, money(deliveryNote.vat_amount)]);
        if (Number(deliveryNote.foam_box_fee) > 0) {
            deliveryNoteRows.push(['Phí thùng xốp', money(deliveryNote.foam_box_fee)]);
        }
        deliveryNoteRows.push(['Tổng thanh toán', `<strong>${money(deliveryNote.total_payable)}</strong>`]);
        const oldDebtSection = Number(oldDebt?.amount) > 0 ? `
            <div class="border rounded p-2 mt-2">
                <strong>Thu tiền công nợ</strong> · ${money(oldDebt.amount)}
                ${oldDebt.approved ? `<span class="badge text-bg-success">Đã duyệt</span>
                    <span class="small text-muted">${esc(oldDebt.approved_at)}</span>` : ''}
                ${oldDebt.can_approve ? `<form class="mt-2 js-old-debt-approve">
                    <input name="amount" type="hidden" value="${esc(oldDebt.amount)}">
                    <button class="btn btn-sm btn-outline-success" type="submit">Duyệt đã thu công nợ cũ</button>
                    <span class="small ms-2" role="status"></span>
                </form>` : ''}
            </div>` : '';

        detailBox.innerHTML = `
            <div class="recon-panel">
                <div class="panel-head d-flex justify-content-between align-items-center">
                    <span>Chi tiết ${esc(order.code)}, Ngày ${esc(order.created_date)}</span>
                    <div class="recon-detail-toolbar">
                        <span class="badge align-self-center ${recon.status === 'confirmed' ? 'text-bg-success' : 'text-bg-warning'}">${recon.status === 'confirmed' ? 'Đã xác nhận' : 'Chưa xác nhận'}</span>
                        <button type="button" class="btn btn-sm btn-outline-secondary recon-icon-button js-detail-collapse" title="Thu gọn (dê chuột để mở lại)"><i class="bi bi-chevron-up"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-primary recon-icon-button js-detail-pin" title="Neo chi tiết"><i class="bi bi-pin-angle"></i></button>
                    </div>
                </div>
                <div class="panel-body js-detail-body">
                    ${section('Thông tin đơn hàng', [
                        ['Khách hàng', esc(order.customer?.name)],
                        ['Số điện thoại', esc(order.customer?.phone)],
                        ['Địa chỉ', esc(order.customer?.address)],
                        ['Tổng tiền hàng', money(order.current_goods_total)],
                        ['Tổng Giảm giá sản phẩm', `<span class="text-danger">-${money(order.current_item_discount_total)}</span>`],
                        ['Chiết khấu đơn hàng', `${Number(order.current_order_discount) < 0 ? '+' : '-'}${money(Math.abs(Number(order.current_order_discount || 0)))}`],
                        ['Tiền hàng sau chiết khấu', money(order.current_goods_after_discount)],
                        ['Tổng giá trị theo khối lượng tính tiền', chargeMoney(order.current_calculated_total)],
                        ['Giá trị đơn đã lưu', money(order.total)],
                        ...(difference ? [['Chênh lệch tính lại so với đã lưu', `<span class="text-warning">${difference > 0 ? '+' : '-'}${money(Math.abs(difference))}</span>`]] : []),
                        ...(Number(data.payment?.internal_shipping_cost || 0) > 0 ? [['Phí giao hàng trừ vào doanh thu', money(data.payment.internal_shipping_cost)]] : []),
                        ...(Number(order.return_amount || 0) > 0 ? [['Hoàn hàng trừ vào doanh thu', money(order.return_amount)]] : []),
                        [recon.status === 'confirmed' ? 'Doanh thu ghi nhận' : 'Doanh thu dự kiến', `<span class="text-success">${chargeMoney(order.missing_billable_weight ? null : order.recognized_revenue)}</span>`],
                    ])}
                    <div class="recon-detail-section">
                        <div class="recon-detail-title">Danh sách sản phẩm</div>
                        <div class="table-responsive">
                            <table class="table table-sm recon-product-table">
                                <thead>
                                    <tr>
                                        <th>Sản phẩm</th>
                                        <th>Size</th>
                                        <th class="text-end">SL</th>
                                        <th class="text-end">Khối lượng theo đơn</th>
                                        <th class="text-end">Khối lượng tại kho</th>
                                        <th class="text-end">Khối lượng thực giao</th>
                                        <th class="text-end">Khối lượng điều chỉnh</th>
                                        <th class="text-end">Đơn giá</th>
                                        <th class="text-end">Thành tiền</th>
                                    </tr>
                                </thead>
                                <tbody>${items || '<tr><td colspan="9" class="text-muted text-center">Không có sản phẩm.</td></tr>'}</tbody>
                            </table>
                        </div>
                        <div class="d-flex justify-content-end"><div class="recon-detail-totals">
                            <div class="recon-mini-row"><span>Tổng tiền hàng</span><span>${money(order.current_goods_total)}</span></div>
                            <div class="recon-mini-row text-danger"><span>Tổng giảm giá sản phẩm</span><span>-${money(order.current_item_discount_total)}</span></div>
                            ${Number(order.current_item_increase_total || 0) > 0 ? `<div class="recon-mini-row text-primary"><span>Điều chỉnh tăng sản phẩm</span><span>+${money(order.current_item_increase_total)}</span></div>` : ''}
                            <div class="recon-mini-row"><span>Chiết khấu đơn hàng${Number(order.current_order_discount) > 0 && Number(order.current_goods_after_discount) === 0 ? ' · Toàn bộ giá trị hàng' : ' (tiền hàng)'}</span><span class="${Number(order.current_order_discount) < 0 ? 'text-primary' : 'text-danger'}">${Number(order.current_order_discount) < 0 ? '+' : '-'}${money(Math.abs(Number(order.current_order_discount || 0)))}</span></div>
                            <div class="recon-mini-row"><span>Tiền hàng sau chiết khấu</span><strong>${money(order.current_goods_after_discount)}</strong></div>
                            <div class="recon-mini-row"><span>Phí giao hàng thu khách</span><span>${money(order.customer_shipping_fee)}</span></div>
                            ${Number(order.foam_box_fee || 0) > 0 ? `<div class="recon-mini-row"><span>Phí thùng xốp</span><span>${money(order.foam_box_fee)}</span></div>` : ''}
                            <div class="recon-mini-row"><span>VAT ${Number(order.vat_percent || 0) > 0 ? `(${Number(order.vat_percent).toLocaleString('vi-VN')}%)` : ''}</span><span>${money(order.current_vat_amount)}</span></div>
                            <div class="recon-mini-row border-top mt-1 pt-2 fs-6"><strong>Tổng giá trị đơn hàng</strong><strong>${chargeMoney(order.current_calculated_total)}</strong></div>
                        </div></div>
                    </div>
                    <div class="recon-detail-section">
                        <div class="recon-detail-title">Luồng xử lý</div>
                        <div class="recon-info-grid">
                            ${infoCard('Duyệt đơn', [
                                ['Người tạo/Sale', esc(data.approval?.created_by)],
                                ['Người duyệt', esc(data.approval?.approved_by)],
                                ['Thời gian', esc(data.approval?.approved_at)],
                                ['Ghi chú', esc(data.approval?.note)],
                            ])}
                            ${infoCard('Đóng gói', [
                                ['Người đóng gói', esc(data.packing?.packed_by)],
                                ['Thời gian', esc(data.packing?.packed_at)],
                                ['Tổng KL đóng đã ghi nhận', weight(data.packing?.recorded_weight)],
                                ['Kho xuất', esc(data.packing?.warehouse)],
                                ['Ghi chú', esc(data.packing?.note)],
                            ])}
                            ${infoCard('Giao hàng', [
                                ['Shipper', esc(data.delivery?.shipper)],
                                ['Trạng thái', esc(data.delivery?.status)],
                                ['Thời gian giao', esc(data.delivery?.delivered_at)],
                                ['Tổng KL giao đã ghi nhận', weight(data.delivery?.recorded_weight)],
                                ['Ghi chú', esc(data.delivery?.note)],
                            ])}
                        </div>
                    </div>
                    <div class="recon-detail-section">
                        <div class="recon-detail-title">Thông tin thanh toán</div>
                        <div class="recon-info-grid">
                            ${infoCard('Đối soát thu tiền', [
                                ['Phải thu của đơn hàng', chargeMoney(order.missing_billable_weight ? null : data.payment?.total_due)],
                                ['Kế toán ghi nhận', money(data.payment?.accounting_paid_amount)],
                                ['Shipper đã thu', money(data.payment?.shipper_collected_amount)],
                                ['Đã thu hiệu lực', `<span class="text-success">${money(data.payment?.paid_amount)}</span>`],
                                ['Còn thiếu', `<span class="${Number(data.payment?.amount_due || 0) > 0 ? 'text-danger' : 'text-success'}">${chargeMoney(order.missing_billable_weight ? null : data.payment?.amount_due)}</span>`],
                            ])}
                            ${infoCard('Theo phiếu giao hàng', deliveryNoteRows)}
                            ${infoCard('Xác nhận thanh toán', [
                                ['Phương thức', esc(data.payment?.method)],
                                ['Thời gian', esc(data.payment?.paid_at)],
                                ['Người xác nhận', esc(data.payment?.confirmed_by)],
                            ])}
                        </div>
                        ${oldDebtSection}
                    </div>
                    <div class="recon-detail-section"><div class="recon-detail-title">Thông tin đơn trả / hoàn hàng</div>${returns}</div>
                    <div class="recon-detail-section"><div class="recon-detail-title">Kế toán xác nhận</div>${confirmButton}</div>
                </div>
            </div>
        `;

        const sections = detailBox.querySelectorAll('.js-detail-body > .recon-detail-section');
        [0, 2, 3, 4].forEach(index => sections[index]?.classList.add('recon-mobile-extra'));
        detailBox.querySelectorAll('.recon-product-table tbody tr').forEach(productRow => {
            const labels = ['Sản phẩm', 'Size', 'SL', 'Khối lượng theo đơn', 'Khối lượng tại kho', 'Khối lượng thực giao', 'Khối lượng điều chỉnh', 'Đơn giá', 'Thành tiền'];
            productRow.querySelectorAll('td').forEach((cell, index) => cell.dataset.productLabel = labels[index] || '');
        });
        const detailPanel = detailBox.querySelector('.recon-panel');
        const detailBody = detailBox.querySelector('.js-detail-body');
        detailBox.querySelector('.js-detail-collapse')?.addEventListener('click', function () {
            detailBody.classList.toggle('d-none');
            this.querySelector('i').className = detailBody.classList.contains('d-none') ? 'bi bi-chevron-down' : 'bi bi-chevron-up';
        });
        detailPanel?.addEventListener('mouseenter', function () {
            if (window.matchMedia('(hover: hover) and (pointer: fine)').matches && detailBody.classList.contains('d-none')) detailBody.classList.remove('d-none');
        });
        detailBox.querySelector('.js-detail-pin')?.addEventListener('click', function () {
            const pinned = detailRow.classList.toggle('is-pinned');
            this.classList.toggle('btn-primary', pinned);
            this.classList.toggle('btn-outline-primary', !pinned);
            this.title = pinned ? 'Tắt neo chi tiết' : 'Neo chi tiết';
            this.querySelector('i').className = pinned ? 'bi bi-pin-angle-fill' : 'bi bi-pin-angle';
        });

        detailBox.querySelector('.js-old-debt-approve')?.addEventListener('submit', async event => {
            event.preventDefault();
            if (!confirm('Xác nhận đã thực thu khoản công nợ cũ này?')) return;
            const form = event.currentTarget;
            const button = form.querySelector('button');
            const status = form.querySelector('[role="status"]');
            button.disabled = true;
            status.textContent = 'Đang duyệt…';
            try {
                const response = await fetch(row.dataset.oldDebtUrl, {
                    method: 'POST',
                    headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body: new FormData(form),
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Không duyệt được khoản thu.');
                const badge = row.querySelector('.js-old-debt-status');
                if (badge) {
                    badge.classList.replace('text-bg-warning', 'text-bg-success');
                    badge.textContent = 'Đã duyệt';
                }
                status.textContent = payload.message;
                if (activeOrderId === row.dataset.orderId && form.isConnected) await loadDetail(row);
            } catch (error) {
                status.textContent = error.message || 'Không duyệt được khoản thu.';
                button.disabled = false;
            }
        });

        detailBox.querySelector('#reconConfirmForm')?.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (!confirm('Xác nhận ghi nhận doanh thu cho đơn này?')) return;
            const form = event.currentTarget;
            const button = form.querySelector('button');
            button.disabled = true;
            try {
                const response = await fetch(form.dataset.confirmUrl, {
                    method: 'POST',
                    headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body: new FormData(form),
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Xác nhận thất bại.');
                markRowConfirmed(row.dataset.orderId);
                await loadDetail(row);
            } catch (error) {
                alert(error.message || 'Xác nhận thất bại.');
                button.disabled = false;
            }
        });

        detailBox.querySelector('#reconCancelForm')?.addEventListener('submit', async function (event) {
            event.preventDefault();
            const form = event.currentTarget;
            const reason = form.querySelector('[name="reason"]')?.value?.trim() || '';
            if (reason.length < 3 || !confirm('Hủy đối soát và gỡ doanh thu, hoa hồng của đơn này?')) return;
            const button = form.querySelector('button');
            button.disabled = true;
            try {
                const response = await fetch(form.dataset.cancelUrl, {
                    method: 'POST',
                    headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body: new FormData(form),
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Hủy đối soát thất bại.');
                markRowPending(row.dataset.orderId);
                showBulkResult(payload.message || 'Đã hủy đối soát đơn hàng.');
                await loadDetail(row);
            } catch (error) {
                showBulkResult(error.message || 'Hủy đối soát thất bại.', false);
                button.disabled = false;
            }
        });
    }

    function resetToggleButtons() {
        document.querySelectorAll('.js-recon-toggle').forEach(button => {
            button.textContent = 'Xem';
            button.classList.remove('btn-primary');
            button.classList.add('btn-outline-primary');
        });
    }

    function collapseDetail() {
        detailRow?.classList.remove('is-pinned');
        document.querySelectorAll('.recon-order-row').forEach(item => item.classList.remove('active'));
        resetToggleButtons();
        activeOrderId = null;
        detailRequestId++;
        detailRow?.classList.add('d-none');
        if (detailBox) detailBox.innerHTML = '';
    }

    function markOpen(row) {
        document.querySelectorAll('.recon-order-row').forEach(item => item.classList.remove('active'));
        resetToggleButtons();
        row.classList.add('active');
        activeOrderId = row.dataset.orderId;
        row.insertAdjacentElement('afterend', detailRow);
        detailRow.classList.remove('d-none');

        const button = row.querySelector('.js-recon-toggle');
        if (button) {
            button.textContent = 'Thu gọn';
            button.classList.remove('btn-outline-primary');
            button.classList.add('btn-primary');
        }
    }

    function toggleDetail(row) {
        if (detailRow?.classList.contains('is-pinned') && activeOrderId !== row.dataset.orderId) return;
        if (activeOrderId === row.dataset.orderId) {
            if (detailRow?.classList.contains('is-pinned')) return;
            collapseDetail();
            return;
        }

        loadDetail(row);
    }

    async function loadDetail(row) {
        if (!detailBox || !detailRow) return;
        const requestId = ++detailRequestId;
        markOpen(row);
        detailBox.innerHTML = '<div class="text-center text-muted py-4">Đang tải chi tiết...</div>';
        try {
            const response = await fetch(row.dataset.detailUrl, {headers: {'Accept': 'application/json'}});
            const data = await response.json();
            if (requestId !== detailRequestId || activeOrderId !== row.dataset.orderId) return;
            if (!response.ok) throw new Error(data.message || 'Không tải được chi tiết đơn.');
            renderDetail(data, row);
        } catch (error) {
            if (requestId !== detailRequestId || activeOrderId !== row.dataset.orderId) return;
            detailBox.innerHTML = `<div class="alert alert-danger mb-0">${esc(error.message || 'Không tải được chi tiết đơn.')}</div>`;
        }
    }

    document.querySelectorAll('.recon-order-row').forEach(row => {
        row.addEventListener('click', (event) => {
            if (event.target.closest('button, input, a, label')) {
                return;
            }

            toggleDetail(row);
        });
        row.querySelector('.js-recon-toggle')?.addEventListener('click', (event) => {
            event.stopPropagation();
            toggleDetail(row);
        });
        row.querySelector('.js-recon-select')?.addEventListener('change', updateSelectionState);
        row.querySelector('.js-recon-confirm')?.addEventListener('click', async (event) => {
            event.stopPropagation();
            if (!confirm(`Xác nhận kế toán cho đơn ${row.querySelector('.fw-bold')?.textContent?.trim() || ''}?`)) return;
            const button = event.currentTarget;
            button.disabled = true;
            try {
                const response = await fetch(row.dataset.confirmUrl, {
                    method: 'POST',
                    headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Xác nhận thất bại.');
                markRowConfirmed(row.dataset.orderId);
                showBulkResult(payload.message || 'Đã xác nhận đơn hàng.');
                if (activeOrderId === row.dataset.orderId) await loadDetail(row);
            } catch (error) {
                showBulkResult(error.message || 'Xác nhận thất bại.', false);
                button.disabled = false;
            }
        });
        row.querySelector('.js-recon-cancel')?.addEventListener('click', async (event) => {
            event.stopPropagation();
            const reason = prompt('Nhập lý do hủy đối soát đơn hàng:');
            if (reason === null) return;
            if (reason.trim().length < 3) {
                showBulkResult('Vui lòng nhập lý do hủy đối soát (ít nhất 3 ký tự).', false);
                return;
            }
            if (!confirm('Hủy đối soát và gỡ doanh thu, hoa hồng của đơn này?')) return;
            const button = event.currentTarget;
            button.disabled = true;
            try {
                const body = new FormData();
                body.append('reason', reason.trim());
                const response = await fetch(row.dataset.cancelUrl, {
                    method: 'POST',
                    headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body,
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Hủy đối soát thất bại.');
                markRowPending(row.dataset.orderId);
                showBulkResult(payload.message || 'Đã hủy đối soát đơn hàng.');
                if (activeOrderId === row.dataset.orderId) await loadDetail(row);
            } catch (error) {
                showBulkResult(error.message || 'Hủy đối soát thất bại.', false);
                button.disabled = false;
            }
        });
    });

    selectAllCheckbox?.addEventListener('change', function () {
        document.querySelectorAll('.js-recon-select:not(:disabled)').forEach(input => {
            input.checked = selectAllCheckbox.checked;
        });
        updateSelectionState();
    });

    bulkConfirmButton?.addEventListener('click', async function () {
        const orderIds = selectedActionOrderIds('canConfirm');
        if (!orderIds.length || !confirm(`Xác nhận kế toán hàng loạt cho ${orderIds.length} đơn đã chọn?`)) return;

        bulkConfirmButton.disabled = true;
        bulkConfirmButton.textContent = 'Đang xác nhận...';
        try {
            const response = await fetch(bulkConfirmUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrf,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({order_ids: orderIds}),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(payload.message || 'Xác nhận hàng loạt thất bại.');
            (payload.confirmed_order_ids || []).forEach(markRowConfirmed);
            showBulkResult(payload.message || 'Đã xác nhận các đơn được chọn.', (payload.confirmed_order_ids || []).length > 0);
            if ((payload.confirmed_order_ids || []).map(String).includes(String(activeOrderId))) {
                const activeRow = document.querySelector(`.recon-order-row[data-order-id="${CSS.escape(String(activeOrderId))}"]`);
                if (activeRow) await loadDetail(activeRow);
            }
        } catch (error) {
            showBulkResult(error.message || 'Xác nhận hàng loạt thất bại.', false);
        } finally {
            updateSelectionState();
        }
    });

    bulkCancelButton?.addEventListener('click', async function () {
        const orderIds = selectedActionOrderIds('canCancel');
        if (!orderIds.length) return;

        const reason = prompt(`Nhập lý do hủy xác nhận đối soát cho ${orderIds.length} đơn đã chọn:`);
        if (reason === null) return;
        if (reason.trim().length < 3) {
            showBulkResult('Vui lòng nhập lý do hủy đối soát (ít nhất 3 ký tự).', false);
            return;
        }
        if (!confirm(`Hủy xác nhận ${orderIds.length} đơn và gỡ doanh thu, hoa hồng liên quan?`)) return;

        bulkCancelButton.disabled = true;
        bulkCancelButton.textContent = 'Đang hủy xác nhận...';
        try {
            const response = await fetch(bulkCancelUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrf,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({order_ids: orderIds, reason: reason.trim()}),
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(payload.message || 'Hủy xác nhận hàng loạt thất bại.');
            (payload.cancelled_order_ids || []).forEach(markRowPending);
            showBulkResult(payload.message || 'Đã hủy xác nhận các đơn được chọn.', (payload.cancelled_order_ids || []).length > 0);
            if ((payload.cancelled_order_ids || []).map(String).includes(String(activeOrderId))) {
                const activeRow = document.querySelector(`.recon-order-row[data-order-id="${CSS.escape(String(activeOrderId))}"]`);
                if (activeRow) await loadDetail(activeRow);
            }
        } catch (error) {
            showBulkResult(error.message || 'Hủy xác nhận hàng loạt thất bại.', false);
        } finally {
            updateSelectionState();
        }
    });

    updateSelectionState();

    const requestedOrderId = new URLSearchParams(window.location.search).get('order_id');
    if (requestedOrderId) {
        const requestedRow = document.querySelector(`.recon-order-row[data-order-id="${CSS.escape(requestedOrderId)}"]`);
        if (requestedRow) {
            loadDetail(requestedRow);
            requestedRow.scrollIntoView({behavior: 'smooth', block: 'center'});
        }
    }
});
</script>
@endpush
@endsection
