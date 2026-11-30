<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $row['number'] }} · {{ $selected['name'] }}</title>
    <link rel="stylesheet" href="{{ asset('css/customer-debt-voucher.css') }}?v={{ filemtime(public_path('css/customer-debt-voucher.css')) }}">
</head>
<body>
<main>
    <div class="voucher-tools">
        <a href="{{ request()->boolean('from_register') || !auth()->user()?->canManageCustomerDebt() ? route('customer-debt.payment-requests') : route('customer-debt.index', $query + ['debt_section' => 'vouchers']).'#debt-vouchers' }}">Về danh sách phiếu</a>
        <button type="button" onclick="window.print()">In / Lưu PDF</button>
    </div>
    @include('customer-debt.voucher-print-content')
</main>
</body>
</html>
