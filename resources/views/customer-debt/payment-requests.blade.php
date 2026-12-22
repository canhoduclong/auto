@php
    $warehouseView = session('active_role') === 'warehouse' || !auth()->user()->canManageCustomerDebt();
    $pageTitle = 'In Phiếu Thu';
    $dateQuery = $batchFilters + ['q' => $search ?: null];
    $allDatesActive = !$from && !$to;
@endphp
@extends($warehouseView ? 'layouts.warehouse' : (auth()->user()->isAdmin() ? 'layouts.admin' : 'layouts.accounting'))
@section('title', $pageTitle)

@if($warehouseView)
    @push('styles')
        <style>
            .payment-requests .btn-register {
                --bs-btn-color: #0f766e;
                --bs-btn-border-color: #0f766e;
                --bs-btn-hover-color: #fff;
                --bs-btn-hover-bg: #0f766e;
                --bs-btn-hover-border-color: #0f766e;
                --bs-btn-active-color: #fff;
                --bs-btn-active-bg: #0f766e;
                --bs-btn-active-border-color: #0f766e;
                --bs-btn-focus-shadow-rgb: 15, 118, 110;
            }
            .payment-requests .btn-register.active {
                color: #fff;
                background-color: #0f766e;
            }
            .payment-requests .register-toolbar {
                display: flex;
                flex-wrap: wrap;
                align-items: end;
                gap: 1rem;
            }
            .payment-requests .register-quick-dates {
                flex: 1 1 40rem;
            }
            .payment-requests .register-search {
                flex: 1 1 36rem;
            }
            .payment-requests .table {
                min-width: 68rem;
            }
            .payment-requests .table tr > :first-child {
                padding-inline-start: 1.5rem;
            }
            .payment-requests .table tr > :last-child {
                padding-inline-end: 1.5rem;
            }
            .payment-requests .table tbody tr:last-child td {
                border-bottom: 0;
            }
            .payment-requests .pagination {
                gap: .25rem;
            }
            .payment-requests .pagination .page-link {
                margin: 0;
                border-radius: 0;
            }
        </style>
    @endpush
@endif

@section('content')
<div @class(['payment-requests' => $warehouseView])>
    <section class="card mb-4" aria-label="Bộ lọc đề nghị thanh toán">
        <div class="card-body">
            @if(auth()->user()->canManageCustomerDebt() && request('close_batch') && $rows->total())
                <a class="btn btn-outline-primary mb-3" target="_blank" rel="noopener"
                    href="{{ route('customer-debt.payment-requests', ['cycle_close' => request('cycle_close'), 'close_batch' => request('close_batch'), 'print_batch' => 1]) }}">In / Lưu PDF cả đợt</a>
            @endif
            @if(session('success'))<p class="alert alert-success">{{ session('success') }}</p>@endif
            @if($errors->any())<p class="alert alert-danger">{{ $errors->first() }}</p>@endif
            @if(request('cycle_close'))
                <p class="small">Ngày chốt {{ \Carbon\Carbon::parse(request('cycle_close'))->format('d/m/Y') }} · <a href="{{ route('customer-debt.payment-requests') }}">Xem tất cả phiếu</a></p>
            @endif
            <div class="register-toolbar">
                <div class="register-quick-dates">
                    <h1 class="h5 mb-2">{{ $pageTitle }}</h1>
                    <nav class="d-flex flex-wrap gap-2" aria-label="Lọc theo ngày lập">
                        <a class="btn btn-sm {{ $warehouseView ? 'btn-register'.($allDatesActive ? ' active' : '') : ($allDatesActive ? 'btn-primary' : 'btn-outline-primary') }}"
                            @if($allDatesActive) aria-current="true" @endif
                            href="{{ route('customer-debt.payment-requests', $dateQuery) }}">Tất cả</a>
                        @foreach($quickDates as $day)
                            @php($active = $from === $day['date'] && $to === $day['date'])
                            <a class="btn btn-sm {{ $warehouseView ? 'btn-register'.($active ? ' active' : '') : ($active ? 'btn-primary' : 'btn-outline-primary') }}"
                                @if($active) aria-current="true" @endif
                                href="{{ route('customer-debt.payment-requests', $dateQuery + ['from' => $day['date'], 'to' => $day['date']]) }}">{{ $day['label'] }} ({{ number_format($day['count'], 0, ',', '.') }})</a>
                        @endforeach
                    </nav>
                </div>
                <form method="GET" action="{{ route('customer-debt.payment-requests') }}" class="register-search row g-2 align-items-end">
                    @foreach($batchFilters as $name => $value)
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endforeach
                    <label class="col-12 col-sm">Tên công ty / khách hàng
                        <input class="form-control mt-1" name="q" value="{{ $search }}" maxlength="150" type="search">
                    </label>
                    <label class="col-6 col-sm-3">Từ ngày lập
                        <input class="form-control mt-1" type="date" name="from" value="{{ $from }}">
                    </label>
                    <label class="col-6 col-sm-3">Đến ngày lập
                        <input class="form-control mt-1" type="date" name="to" value="{{ $to }}">
                    </label>
                    <div class="col-auto"><button type="submit" class="btn {{ $warehouseView ? 'btn-register active' : 'btn-primary' }}">Lọc</button></div>
                </form>
            </div>
        </div>
    </section>
    <section class="card mb-3" aria-label="Danh sách đề nghị thanh toán">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th scope="col">Ngày lập</th>
                        <th scope="col">Số đề nghị</th>
                        <th scope="col">Khách hàng</th>
                        <th scope="col" class="text-end">Phải thu</th>
                        <th scope="col" class="text-end">Đã thu</th>
                        <th scope="col" class="text-end">Còn lại</th>
                        <th scope="col">In chứng từ</th>
                        <th scope="col">Trạng thái</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($rows as $row)
                    @php($printQuery = ['voucher' => $row['id'], 'from_register' => 1] + $row['customer_query'])
                    <tr>
                        <td class="text-nowrap">{{ \Carbon\Carbon::parse($row['issued_date'])->format('d/m/Y') }}</td>
                        <td class="text-nowrap fw-semibold">{{ $row['number'] }}
                            @if($row['issued_date'] === $todayDate)<span class="badge bg-danger ms-1">New</span>@endif
                            @if(!empty($row['cycle_close']))<div class="small text-muted">Chốt {{ \Carbon\Carbon::parse($row['cycle_close'])->format('d/m/Y') }}</div>@endif
                            @if($row['batch_outcome'] === 'existing_today')<div class="small text-muted">Đã có đề nghị hôm nay</div>@endif
                            @if($row['batch_outcome'] === 'existing_cycle')<div class="small text-muted">Đã có phiếu kỳ này</div>@endif
                        </td>
                        <td>
                            {{ $row['customer_name'] }}
                            @if($row['company_name'] && $row['company_name'] !== $row['customer_name'])
                                <div class="small text-muted">{{ $row['company_name'] }}</div>
                            @endif
                        </td>
                        @foreach(['total', 'paid', 'remaining'] as $key)
                            <td class="text-end text-nowrap">{{ number_format($row[$key], 0, ',', '.') }} đ</td>
                        @endforeach
                        <td>
                            <div class="d-flex flex-wrap gap-2">
                                <a class="btn btn-sm {{ $warehouseView ? 'btn-register' : 'btn-outline-primary' }}" target="_blank" rel="noopener" href="{{ route('customer-debt.vouchers.print', $printQuery) }}">In đề nghị</a>
                                <a class="btn btn-sm {{ $warehouseView ? 'btn-register' : 'btn-outline-primary' }}" target="_blank" rel="noopener" href="{{ route('customer-debt.vouchers.print-receipt', $printQuery) }}">In phiếu thu</a>
                                @if(auth()->user()->canManageCustomerDebt() && session('active_role') !== 'warehouse')
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('customer-debt.index', $row['customer_query'] + ['debt_section' => 'vouchers', 'edit_voucher' => $row['id'], 'window' => 'all', 'tab' => 'all']) }}#debt-voucher-paid">Ghi nhận tiền về</a>
                                    @if($row['paid'] > 0)
                                        <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="{{ route('customer-debt.vouchers.print-payment-confirmation', $printQuery) }}">In xác nhận đã nhận tiền</a>
                                    @endif
                                @endif
                            </div>
                        </td>
                        <td>{{ \App\Services\CustomerDebtVouchers::STATUSES[$row['status']] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-muted">Không có đề nghị thanh toán phù hợp.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
    {{ $rows->links('pagination::bootstrap-5') }}
    @if($summary['count'])
        @include('customer-debt.collection-summary')
    @elseif($rows->total())
        <p class="alert alert-success mt-3">Các đề nghị thanh toán theo bộ lọc đã hết số tiền cần thu.</p>
    @endif
</div>
@endsection
