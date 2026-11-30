<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chứng từ chốt định kỳ {{ \Carbon\Carbon::parse($close)->format('d/m/Y') }}</title>
    <link rel="stylesheet" href="{{ asset('css/customer-debt-voucher.css') }}">
    <style>@media print { .voucher + .voucher { break-before: page; } }</style>
</head>
<body>
<main>
    <div class="voucher-tools">
        <a href="{{ route('customer-debt.payment-requests', ['cycle_close' => $close, 'close_batch' => $batchId]) }}">Về danh sách chứng từ</a>
        @if($documents->isNotEmpty())<button type="button" onclick="window.print()">In / Lưu PDF cả đợt</button>@endif
    </div>
    @forelse($documents as $document)
        @include('customer-debt.voucher-print-content', $document)
    @empty
        <p>Ngày chốt này chưa có chứng từ để in.</p>
    @endforelse
</main>
</body>
</html>
