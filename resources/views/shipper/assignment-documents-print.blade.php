<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>{{ $printTitle ?? 'Phiếu giao hàng' }} {{ date('d-m-Y', strtotime($selectedDate)) }}</title>
    <style>
        @page { size: A5 landscape; margin: 6mm; }
        * { box-sizing: border-box; }
        body { margin:0; color:#111827; font:10px/1.35 Arial, sans-serif; }
        .sheet { position:relative; isolation:isolate; break-after: page; page-break-after: always; }
        .delivery-print-details { position:relative; isolation:isolate; }
        .delivery-print-details::after { content:"DRAFT"; position:absolute; top:45%; left:50%; transform:translate(-50%, -50%) rotate(-30deg); font:800 100px/1 Arial, sans-serif; letter-spacing:10px; color:rgba(100,116,139,.055); pointer-events:none; z-index:1; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
        .sheet:last-child { break-after:auto; page-break-after:auto; }
        .company { display:grid; grid-template-columns:minmax(0, 72%) minmax(0, 28%); align-items:center; gap:8px; min-height:12mm; padding:0 2mm; }
        .company-brand { display:flex; align-items:center; gap:6mm; min-width:0; }
        /* Let the logo occupy the left of the title rows without pushing them down. */
        .company-logo { position:relative; flex:0 0 22mm; width:22mm; height:12mm; }
        .logo { position:absolute; top:0; left:0; display:block; width:18.7mm; height:18.7mm; object-fit:contain; }
        .company-details { min-width:0; }
        .company-name { font-size:12px; font-weight:800; text-transform:uppercase; }
        .company-info { font-size:8.5px; }
        .company-meta { font-size:11px; line-height:1.55; white-space:nowrap; }
        .company-meta strong { font-size:11.5px; }
        h1 { text-align:center; font-size:18px; color:#1f4e79; margin:0; }
        .subtitle { text-align:center; font-size:9px; font-style:italic; color:#1f4e79; margin-bottom:0; }
        .plain-delivery-header { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; }
        .plain-delivery-header h1, .plain-delivery-header .subtitle { text-align:left; }
        .info { display:grid; grid-template-columns:51% 24% 25%; border:1px solid #6b7280; margin-bottom:7px; }
        .info.info-with-inline-driver-phone { grid-template-columns:45.5% 24% 30.5%; }
        .info div { padding:2px 5px; min-height:18px; border-bottom:1px solid #d1d5db; border-right:1px solid #d1d5db; min-width:0; overflow-wrap:anywhere; }
        .info .info-row-end { border-right:0; }
        .info .info-last-row { border-bottom:0; }
        .info .info-note { grid-column:span 2; }
        .info .info-delivery-note { grid-column:1 / -1; white-space:pre-line; }
        .info .info-address { font-size:9.5px; }
        .info-driver-phone { white-space:nowrap; }
        .label { font-weight:700; }
        table { width:100%; border-collapse:collapse; table-layout:fixed; }
        .items th, .items td { border:1px solid #4b5563; padding:3px 3px; vertical-align:middle; }
        .print-notice { width:100%; margin:8px auto 6px; }
        .print-notice > div { margin:0 !important; padding-top:0 !important; border-top:0 !important; font-size:7.5px !important; line-height:1.2 !important; }
        .items th, .items td.center { text-align:center; vertical-align:middle; }
        .items { margin-left:auto; margin-right:auto; }
        .signatures { justify-items:stretch; align-items:start; }
        .items th { white-space:nowrap; background:#e8eef5; color:#1f4e79; text-align:center; }
        .center { text-align:center; } .right { text-align:right; }
        .totals { width:45%; margin:6px 0 8px auto; }
        .totals td { padding:1px 5px; border-bottom:1px solid #d1d5db; }
        .totals td:last-child { text-align:right; font-weight:700; }
        .signatures { display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; text-align:center; margin-top:8px; page-break-inside:avoid; }
        .signature { min-height:78px; font-weight:700; }
        .signature small { display:block; font-weight:400; font-style:italic; }
        .space { height:44px; }
        .print-actions { display:none; }
        @media screen { body { background:#e5e7eb; } .sheet { width:210mm; min-height:148mm; margin:12px auto; padding:6mm; background:#fff; box-shadow:0 2px 10px #94a3b8; } }
        @media screen {
            .print-actions { display:flex; justify-content:center; gap:12px; padding:12px; font-size:13px; }
            .print-actions button { border:1px solid #0f766e; border-radius:6px; background:#0f766e; color:#fff; padding:6px 12px; cursor:pointer; }
        }
        @media print { .sheet { padding:0; } }
    </style>
</head>
<body>
@php
    $companyName = \App\Models\Setting::get('company_legal_name', \App\Models\Setting::get('brand_name', 'CÔNG TY CỔ PHẦN THỰC PHẨM HOÀNG LONG TNT'));
    $companyAddress = \App\Models\Setting::get('company_address', \App\Models\Setting::get('address', ''));
    $companyPhone = \App\Models\Setting::get('company_phone', \App\Models\Setting::get('phone', ''));
    $companyTax = \App\Models\Setting::get('company_tax_code', '');
    $companyLogo = 'https://hoanglongtnt.com/storage/media/1XrclAQJcTDneyC1SUTth1Qk976G0W20LO0e51oO.png';
    $printTemplates = app(\App\Services\CustomerPrintTemplates::class);
@endphp
@if($orders->isEmpty())
<p style="padding:24px;text-align:center">Không có đơn đã xuất kho trong bộ lọc đã chọn.</p>
@elseif($hideOrderNote ?? false)
<div class="print-actions">
    <button type="button" onclick="window.print()">In phiếu giao hàng</button>
</div>
@endif
@foreach($orders as $order)
@php
    $totalQuantity = $order->items->sum(fn ($item) => (float) ($item->packed_quantity ?? $item->quantity));
    $oldDebtAmount = $oldDebtCollections[$order->id]['amount'] ?? 0;
    $printSummary = app(\App\Services\WarehousePackedOrderService::class)->deliveryNoteSummary($order, $oldDebtAmount);
    $vatAmount = $printSummary['vat_amount'];
    $hasItemPackageCounts = $order->items->contains(fn ($item) => $item->usesBagCount() && $item->package_count !== null);
    $totalWeight = $order->items->sum(fn ($item) => $item->effective_priced_by_kg ? (float) ($item->actual_weight ?? $item->packed_weight ?? $item->total_weight ?? 0) : 0);
    $hasDeliveryNote = filled($order->delivery_time_note);
    $lastContactRow = ($hideOrderNote ?? false) && !$hasDeliveryNote;
@endphp
<section class="sheet">
    @if($printTemplates->usesBranding($order->customer, 'delivery'))
    <div class="company">
        <div class="company-brand">
            <div class="company-logo"><img class="logo" src="{{ $companyLogo }}" alt="Logo"></div>
            <div class="company-details">
                <div class="company-name">{{ $companyName }}</div>
                @if($companyTax)<div class="company-info">MST: {{ $companyTax }}</div>@endif
                @if($companyAddress)<div class="company-info">Địa chỉ: {{ $companyAddress }}</div>@endif
                @if($companyPhone)<div class="company-info">Điện thoại: {{ $companyPhone }}</div>@endif
            </div>
        </div>
        <div class="company-meta right">
            Kho xuất: <strong>{{ $order->warehouse?->name ?? '—' }}</strong><br>
            Ngày phiếu: <strong>{{ date('d/m/Y', strtotime($selectedDate)) }}</strong>
        </div>
    </div>
    <h1>{{ $printTitle ?? 'PHIẾU GIAO HÀNG' }}</h1>
    <div class="subtitle">Số chứng từ: <strong>PXK-{{ $order->code ?: $order->id }}</strong></div>
    @else
        <header class="plain-delivery-header">
            <div>
                <h1>{{ $printTitle ?? 'PHIẾU GIAO HÀNG' }}</h1>
                <div class="subtitle">Số chứng từ: <strong>PXK-{{ $order->code ?: $order->id }}</strong></div>
            </div>
            <div class="company-meta right">
                @if(filled($order->warehouse?->short_name))<strong>{{ $order->warehouse->short_name }}</strong>, @endif
                Ngày phiếu: <strong>{{ date('d/m/Y', strtotime($selectedDate)) }}</strong>
            </div>
        </header>
    @endif
    <div class="print-notice">
        @include('shared.print-testing-disclaimer')
    </div>
    <div @class(['info', 'info-with-inline-driver-phone' => $hideOrderNote ?? false])>
        <div><span class="label">Khách hàng:</span> {{ $order->recipient_name ?: $order->customer?->name ?: '—' }}</div>
        <div><span class="label">Mã đơn:</span> {{ $order->code ?: '#'.$order->id }}</div>
        <div class="info-row-end"><span class="label">Người lập:</span> {{ $order->user?->name ?? auth()->user()?->name ?? '—' }}</div>
        <div @class(['info-address', 'info-last-row' => $lastContactRow])><span class="label">Địa chỉ giao:</span> {{ $order->recipient_address ?: $order->customer?->address ?: '—' }}</div>
        <div @class(['info-last-row' => $lastContactRow])><span class="label">Điện thoại:</span> {{ $order->recipient_phone ?: $order->customer?->phone ?: '—' }}</div>
        <div @class(['info-row-end', 'info-last-row' => $lastContactRow])>
            <span class="label">Tài xế:</span> {{ $order->shipper?->name ?? '—' }}
            @if($hideOrderNote ?? false)
                <span class="info-driver-phone">- {{ $order->shipper?->phone ?: '—' }}</span>
            @endif
        </div>
        @unless($hideOrderNote ?? false)
            <div @class(['info-note', 'info-last-row' => !$hasDeliveryNote])><span class="label">Ghi chú:</span> {{ $order->note ?: '—' }}</div>
            <div @class(['info-row-end', 'info-last-row' => !$hasDeliveryNote])><span class="label">SĐT tài xế:</span> {{ $order->shipper?->phone ?? '—' }}</div>
        @endunless
        @if($hasDeliveryNote)
            <div class="info-delivery-note info-row-end info-last-row"><span class="label">Ghi chú giao hàng:</span> {{ $order->delivery_time_note }}</div>
        @endif
    </div>
    <div class="delivery-print-details">
    <table class="items">
        <thead><tr><th style="width:5%">STT</th><th style="width:10%">Mã hàng</th><th style="width:23%">Tên sản phẩm</th><th style="width:6%">ĐVT</th><th style="width:8%">Số lượng</th><th style="width:5%" title="Số bọc của từng dòng hàng">Bọc</th><th style="width:12%">Khối lượng giao</th><th style="width:10%">Thực giao</th><th style="width:9%">Đơn giá</th><th style="width:12%">Thành tiền</th></tr></thead>
        <tbody>
        @forelse($order->items as $item)
            @php
                $itemPackageCount = $item->package_count ?? ($loop->count === 1 ? $order->package_count : null);
                $product = $item->variant?->product ?: $item->product;
                $unit = $product?->unit_label ?? 'Cái';
                $weight = $item->effective_priced_by_kg ? ($item->actual_weight ?? $item->packed_weight ?? $item->total_weight) : null;
                $amount = round(($item->effective_priced_by_kg ? ($item->export_actual_weight ?? $item->display_total_value) : (float) ($item->packed_quantity ?? $item->quantity)) * (float) $item->price, 2);
            @endphp
            <tr>
                <td class="center">{{ $loop->iteration }}</td>
                <td class="center">{{ $item->variant?->sku ?? '—' }}</td>
                <td><strong>{{ $product?->name ?? $item->imported_name ?? '—' }}</strong>@if(filled($item->variant?->name)) - {{ $item->variant->name }}@endif</td>
                <td class="center">{{ $unit }}</td>
                <td class="center">{{ number_format((float) ($item->packed_quantity ?? $item->quantity), 0, ',', '.') }}</td>
                <td class="center">{{ !$item->usesBagCount() ? '-' : ($itemPackageCount !== null ? number_format($itemPackageCount, 0, ',', '.') : '—') }}</td>
                <td class="center">{{ $weight !== null ? format_kg((float) $weight) : '—' }}</td>
                <td></td>
                <td class="center">{{ number_format((float) $item->price, 0, ',', '.') }}đ</td>
                <td class="right">{{ number_format($amount, 0, ',', '.') }}đ</td>
            </tr>
        @empty
            <tr><td colspan="10" class="center">Không có hàng hóa.</td></tr>
        @endforelse
        </tbody>
    </table>
    <div style="position:relative;break-inside:avoid;">
        @if((float) $vatAmount == 0)
            <div style="position:absolute;top:3px;left:5px;max-width:50%;font-size:10px;font-style:italic;">Giá trên chưa bao gồm VAT</div>
        @endif
    <table class="totals">
        <tr><td>Tổng số lượng</td><td>{{ number_format((float) $totalQuantity, 0, ',', '.') }}</td></tr>
        @if($hasItemPackageCounts || ($order->items->count() > 1 && $printSummary['package_count'] > 0))
            <tr><td>{{ $hasItemPackageCounts ? 'Tổng số bọc đã ghi' : 'Số bọc chung của đơn' }}</td><td>{{ number_format($printSummary['package_count'], 0, ',', '.') }}</td></tr>
        @endif
        <tr><td>Khối lượng thực tế</td><td>{{ $totalWeight > 0 ? format_kg($totalWeight) : '—' }}</td></tr>
        <tr><td>Tiền hàng</td><td>{{ number_format((float) $printSummary['items_subtotal'], 0, ',', '.') }}đ</td></tr>
        @if((float) $printSummary['extra_discount_total'] != 0)
        <tr><td>{{ $printSummary['extra_discount_total'] > 0 ? 'Chiết khấu tiền hàng' : 'Điều chỉnh tăng' }}</td><td>{{ $printSummary['extra_discount_total'] > 0 ? '-' : '+' }}{{ number_format(abs((float) $printSummary['extra_discount_total']), 0, ',', '.') }}đ</td></tr>
        @endif
        @if($printSummary['extra_discount_total'] > 0)
        @if($printSummary['goods_after_discount'] == 0)<tr><td colspan="2">Toàn bộ giá trị hàng</td></tr>@endif
        <tr><td>Tiền hàng sau chiết khấu</td><td>{{ number_format($printSummary['goods_after_discount'], 0, ',', '.') }}đ</td></tr>
        @endif
        @if($printSummary['shipping_fee'] > 0)
            <tr><td>Phí ship</td><td>{{ number_format((float) $printSummary['shipping_fee'], 0, ',', '.') }}đ</td></tr>
        @endif
        @if($oldDebtAmount > 0)
            <tr><td><strong>Thu tiền cũ</strong></td><td>{{ number_format($oldDebtAmount, 0, ',', '.') }}đ</td></tr>
        @endif
        <tr><td>VAT{{ $printSummary['vat_percent'] > 0 ? ' ('.number_format($printSummary['vat_percent'], 0, ',', '.').'%)' : '' }}</td><td>{{ number_format((float) $vatAmount, 0, ',', '.') }}đ</td></tr>
        @if((float) $printSummary['foam_box_fee'] > 0)
        <tr><td>Phí thùng xốp</td><td>{{ number_format((float) $printSummary['foam_box_fee'], 0, ',', '.') }}đ</td></tr>
        @endif
        <tr><td>Tổng thanh toán</td><td>{{ number_format($printSummary['total_payable'], 0, ',', '.') }}đ</td></tr>
    </table>
    </div>
    </div>
    <div style="break-inside:avoid;page-break-inside:avoid;">
    <div class="signatures">
        <div class="signature">NGƯỜI LẬP PHIẾU<small>(Ký, ghi rõ họ tên)</small><div class="space"></div>{{ $order->user?->name ?? auth()->user()?->name }}</div>
        <div class="signature">NGƯỜI GIAO HÀNG<small>(Ký, ghi rõ họ tên)</small><div class="space"></div></div>
        <div class="signature">NGƯỜI NHẬN HÀNG<small>(Ký, ghi rõ họ tên)</small><div class="space"></div></div>
        <div class="signature">THỦ KHO<small>(Ký, ghi rõ họ tên)</small><div class="space"></div></div>
    </div>
    </div>
</section>
@endforeach
<script>window.addEventListener('load', function () { if (@json($orders->isNotEmpty())) window.print(); });</script>
</body>
</html>
