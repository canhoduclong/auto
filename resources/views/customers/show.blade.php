@extends('layouts.app')

@section('content')
<div class="container-fluid py-3">
    <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-start gap-3 mb-3">
        <div>
            <h3 class="mb-1">Chi tiết khách hàng</h3>
            <div class="text-muted">
                {{ $customer->name }}
                @if($customer->phone)
                    - {{ $customer->phone }}
                @endif
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('customers.edit', ['customer' => $customer, 'return_to_profile' => 1]) }}" class="btn btn-outline-primary">Chỉnh sửa thông tin</a>
            @if($customer->phone)
                <a href="tel:{{ preg_replace('/\D+/', '', $customer->phone) }}" class="btn btn-outline-success">Gọi nhanh</a>
            @endif
            @if(auth()->user()->hasRole(['admin', 'sale', 'leader', 'leader_sale', 'sale_manager', 'manager', 'manager_sale']))
                <a href="{{ route('my_customer.order.create', $customer) }}" class="btn btn-primary">Tạo đơn hàng mới</a>
            @endif
            <a href="{{ route('customers.index') }}" class="btn btn-outline-secondary">Quay lại</a>
        </div>
    </div>

    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    @if($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0 ps-3">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @php
        $defaultAddress = $customer->addresses->firstWhere('is_default', 1) ?? $customer->addresses->first();
        $region = collect([$defaultAddress?->ward, $defaultAddress?->district, $defaultAddress?->city])
            ->filter()->unique()->implode(', ');
        $priceAdjustment = (int) $customer->selling_price_markup;

        $customerDebtStatus = 'Da thanh toan du';
        $customerDebtClass = 'success';
        $hasOverdueDebt = false;

        foreach ($debtOrders as $order) {
            $orderPaid = (float) $order->transactions->where('type', 'payment')->sum('amount') - (float) $order->transactions->where('type', 'refund')->sum('amount');
            $orderOutstanding = max((float) $order->total - $orderPaid, 0);
            $isOverdue = $orderOutstanding > 0 && optional($order->created_at)->copy()->addDays(30)->isPast();
            if ($isOverdue) {
                $hasOverdueDebt = true;
                break;
            }
        }

        if ($totalOutstandingAmount > 0) {
            if ($hasOverdueDebt) {
                $customerDebtStatus = 'No qua han';
                $customerDebtClass = 'danger';
            } else {
                $customerDebtStatus = 'Con no';
                $customerDebtClass = 'warning';
            }
        }

        $periodLabel = match($period) {
            'today' => 'Hôm nay',
            'week' => 'Tuần này',
            'custom' => 'Tùy chọn',
            'all' => 'Toàn bộ lịch sử',
            default => 'Tháng này',
        };

        $queryParams = request()->except('tab', 'customer', 'orders_page', 'debt_page', 'payments_page', 'purchases_page', 'sheet_page');
    @endphp

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body">
            <form method="GET" action="{{ route('customers.show', $customer) }}" class="row g-2 align-items-end">
                <input type="hidden" name="tab" value="{{ $activeTab }}">
                <div class="col-md-2">
                    <label class="form-label">Thời gian</label>
                    <select name="period" class="form-select" onchange="toggleDateRange(this.value)">
                        @if($sheetRows !== null)
                            <option value="all" @selected($period === 'all')>Toàn bộ lịch sử</option>
                        @endif
                        <option value="today" {{ $period === 'today' ? 'selected' : '' }}>Hôm nay</option>
                        <option value="week" {{ $period === 'week' ? 'selected' : '' }}>Tuần này</option>
                        <option value="month" {{ $period === 'month' ? 'selected' : '' }}>Tháng này</option>
                        <option value="custom" {{ $period === 'custom' ? 'selected' : '' }}>Khoảng tùy chọn</option>
                    </select>
                </div>
                <div class="col-md-2 date-range-input" style="display: {{ $period === 'custom' ? 'block' : 'none' }};">
                    <label class="form-label">Từ ngày</label>
                    <input type="date" name="from_date" value="{{ $fromDate->toDateString() }}" class="form-control">
                </div>
                <div class="col-md-2 date-range-input" style="display: {{ $period === 'custom' ? 'block' : 'none' }};">
                    <label class="form-label">Đến ngày</label>
                    <input type="date" name="to_date" value="{{ $toDate->toDateString() }}" class="form-control">
                </div>
                @if($sheetRows === null)
                    <div class="col-md-2">
                        <label class="form-label">Trạng thái đơn</label>
                        <select name="order_status" class="form-select">
                            <option value="">Tất cả</option>
                            @foreach($orderStatuses as $status)
                                <option value="{{ $status }}" {{ request('order_status') === $status ? 'selected' : '' }}>{{ $status }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="col-md-4 d-flex gap-2">
                    <button type="submit" class="btn btn-primary">Lọc dữ liệu</button>
                    <a href="{{ route('customers.show', ['customer' => $customer, 'tab' => $activeTab]) }}" class="btn btn-outline-secondary">Xóa bộ lọc</a>
                    <div class="ms-auto text-muted align-self-center small">Bộ lọc: {{ $periodLabel }} @if($period !== 'all')({{ $fromDate->format('d/m/Y') }} - {{ $toDate->format('d/m/Y') }})@endif</div>
                </div>
            </form>
        </div>
    </div>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <a class="nav-link {{ $activeTab === 'info' ? 'active' : '' }}" href="{{ route('customers.show', array_merge(['customer' => $customer, 'tab' => 'info'], $queryParams)) }}">Thông tin</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $activeTab === 'debt' ? 'active' : '' }}" href="{{ route('customers.show', array_merge(['customer' => $customer, 'tab' => 'debt'], $queryParams)) }}">Công nợ</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $activeTab === 'orders' ? 'active' : '' }}" href="{{ route('customers.show', array_merge(['customer' => $customer, 'tab' => 'orders'], $queryParams)) }}">Đơn hàng</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $activeTab === 'purchases' ? 'active' : '' }}" href="{{ route('customers.show', array_merge(['customer' => $customer, 'tab' => 'purchases'], $queryParams)) }}">Lịch sử lấy hàng</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $activeTab === 'payments' ? 'active' : '' }}" href="{{ route('customers.show', array_merge(['customer' => $customer, 'tab' => 'payments'], $queryParams)) }}">Thanh toán</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $activeTab === 'reports' ? 'active' : '' }}" href="{{ route('customers.show', array_merge(['customer' => $customer, 'tab' => 'reports'], $queryParams)) }}">Báo cáo</a>
        </li>
        @if($hasSheetHistory)
            @foreach(['sheet-purchases' => 'Lấy hàng Google Sheet', 'sheet-payments' => 'Thanh toán Google Sheet'] as $sheetTab => $label)
                <li class="nav-item">
                    <a class="nav-link {{ $activeTab === $sheetTab ? 'active' : '' }}"
                        href="{{ route('customers.show', ['customer' => $customer, 'tab' => $sheetTab] + request()->only('period', 'from_date', 'to_date')) }}">{{ $label }}</a>
                </li>
            @endforeach
        @endif
    </ul>

    @if($activeTab === 'info')
        <div class="row g-3">
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white fw-semibold">Thông tin khách hàng</div>
                    <div class="card-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="text-muted small">Tên khách hàng</div>
                                <div class="fw-semibold">{{ $customer->name }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Số điện thoại</div>
                                <div class="fw-semibold">{{ $customer->phone ?: '-' }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Email</div>
                                <div class="fw-semibold">{{ $customer->email ?: '-' }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Điều chỉnh giá bán</div>
                                <div class="fw-semibold">
                                    @if($priceAdjustment !== 0)
                                        {{ $priceAdjustment > 0 ? 'Tăng' : 'Giảm' }} {{ number_format(abs($priceAdjustment), 0, ',', '.') }} đ
                                    @else
                                        Theo giá bán hiện tại
                                    @endif
                                </div>
                                <div class="small text-muted">Theo kg hoặc đơn vị bán của sản phẩm, có áp dụng mức giá tối thiểu của hệ thống.</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Loại khách hàng</div>
                                <div class="fw-semibold">{{ optional($customer->type)->name ?: '-' }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Khu vực / tỉnh thành</div>
                                <div class="fw-semibold">{{ $region ?: '-' }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Sale phụ trách</div>
                                <div class="fw-semibold">{{ $customer->currentOwner?->name ?? $customer->assignedTo?->name ?? '—' }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Ngày tạo khách</div>
                                <div class="fw-semibold">{{ optional($customer->created_at)->format('d/m/Y H:i') ?: '-' }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Địa chỉ</div>
                                <div class="fw-semibold">{{ optional($defaultAddress)->note ?: ($customer->address ?: '-') }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Mã khách hàng</div>
                                <div class="fw-semibold">{{ $customer->customer_code ?: '—' }}</div>
                                @if($customer->legacy_code)<div class="small text-muted">Mã cũ {{ $customer->legacy_code }}</div>@endif
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Giờ giao hàng</div>
                                <div class="fw-semibold">{{ $customer->delivery_time ?: '—' }}</div>
                                @if($customer->delivery_time_note)<div class="small text-muted">{{ $customer->delivery_time_note }}</div>@endif
                            </div>
                            <div class="col-md-6">
                                <div class="text-muted small">Người giao hàng mặc định</div>
                                <div class="fw-semibold">{{ $customer->defaultShipper?->name ?: '—' }}</div>
                            </div>
                            @if($customer->use_truck_station)
                                <div class="col-md-6">
                                    <div class="text-muted small">Trạm xe</div>
                                    <div class="fw-semibold">{{ $customer->truckStation?->name ?: '—' }}</div>
                                    <div class="small text-muted">{{ $customer->truck_station_address ?: $customer->truckStation?->address }}</div>
                                </div>
                            @endif
                            @if($customer->company_name || $customer->tax_code)
                                <div class="col-md-6">
                                    <div class="text-muted small">Thông tin xuất hóa đơn</div>
                                    <div class="fw-semibold">{{ $customer->company_name ?: '—' }}</div>
                                    @if($customer->tax_code)<div class="small">Mã số thuế {{ $customer->tax_code }}</div>@endif
                                    <div class="small text-muted">{{ $customer->company_address }}</div>
                                    <div class="small text-muted">{{ $customer->company_email }}</div>
                                </div>
                            @endif
                            @if($customer->note)
                                <div class="col-12">
                                    <div class="text-muted small">Ghi chú khách hàng</div>
                                    <div>{{ $customer->note }}</div>
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white fw-semibold">Tổng quan công nợ theo kỳ</div>
                    <div class="card-body d-grid gap-3">
                        <div class="p-3 rounded border bg-light">
                            <div class="text-muted small">Tổng tiền đơn hàng</div>
                            <div class="fs-5 fw-bold">{{ number_format($totalOrderAmount, 0, ',', '.') }} đ</div>
                        </div>
                        <div class="p-3 rounded border bg-light">
                            <div class="text-muted small">Tổng đã thanh toán</div>
                            <div class="fs-5 fw-bold text-success">{{ number_format($totalPaidAmount, 0, ',', '.') }} đ</div>
                        </div>
                        <div class="p-3 rounded border bg-light">
                            <div class="text-muted small">Công nợ của các đơn trong kỳ</div>
                            <div class="fs-5 fw-bold {{ $totalOutstandingAmount > 0 ? 'text-danger' : 'text-success' }}">{{ number_format($totalOutstandingAmount, 0, ',', '.') }} đ</div>
                            <span class="badge bg-{{ $customerDebtClass }} mt-2">{{ $customerDebtStatus }}</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if($activeTab === 'debt')
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Tổng tiền đơn hàng</div>
                        <div class="fs-5 fw-bold">{{ number_format($totalOrderAmount, 0, ',', '.') }} đ</div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Tổng đã thanh toán</div>
                        <div class="fs-5 fw-bold text-success">{{ number_format($totalPaidAmount, 0, ',', '.') }} đ</div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Công nợ của các đơn trong kỳ</div>
                        <div class="fs-5 fw-bold {{ $totalOutstandingAmount > 0 ? 'text-danger' : 'text-success' }}">{{ number_format($totalOutstandingAmount, 0, ',', '.') }} đ</div>
                        <span class="badge bg-{{ $customerDebtClass }} mt-1">{{ $customerDebtStatus }}</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-header bg-white fw-semibold">Điều kiện công nợ</div>
            <dl class="card-body row g-3 mb-0">
                <div class="col-12 col-md-4">
                    <dt class="small text-muted fw-normal">Trần công nợ</dt>
                    <dd class="fw-semibold mb-0">{{ number_format($debtPolicy['credit_limit'], 0, ',', '.') }} đ</dd>
                </div>
                <div class="col-12 col-md-4">
                    <dt class="small text-muted fw-normal">Thời hạn công nợ</dt>
                    <dd class="fw-semibold mb-0">{{ $debtPolicy['due_days'] }} ngày</dd>
                </div>
                <div class="col-12 col-md-4">
                    <dt class="small text-muted fw-normal">Công nợ cố định</dt>
                    <dd class="fw-semibold mb-0">{{ $debtPolicy['fixed_debt'] === null ? 'Chưa đặt · '.$debtPolicy['allowed_orders'].' Bill' : number_format($debtPolicy['fixed_debt'], 0, ',', '.').' đ' }}</dd>
                </div>
            </dl>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Chi tiet cong no theo don hang</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Ma don</th>
                                <th>Gia tri don</th>
                                <th>Da thanh toan</th>
                                <th>Con lai</th>
                                <th>Han thanh toan</th>
                                <th>Trang thai cong no</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($debtOrders as $order)
                                @php
                                    $paid = (float) $order->transactions->where('type', 'payment')->sum('amount') - (float) $order->transactions->where('type', 'refund')->sum('amount');
                                    $remaining = max((float) $order->total - $paid, 0);
                                    $dueDate = optional($order->created_at)->copy()->addDays(30);
                                    $isOverdue = $remaining > 0 && $dueDate && $dueDate->isPast();
                                    $debtLabel = $remaining <= 0 ? 'Da thanh toan du' : ($isOverdue ? 'No qua han' : 'Con no');
                                    $debtClass = $remaining <= 0 ? 'success' : ($isOverdue ? 'danger' : 'warning');
                                @endphp
                                <tr>
                                    <td>
                                        <a href="{{ route('orders.show', $order) }}" class="fw-semibold">{{ $order->code ?: ('#' . $order->id) }}</a>
                                    </td>
                                    <td>{{ number_format((float) $order->total, 0, ',', '.') }} đ</td>
                                    <td class="text-success">{{ number_format($paid, 0, ',', '.') }} đ</td>
                                    <td class="{{ $remaining > 0 ? 'text-danger' : 'text-success' }} fw-semibold">{{ number_format($remaining, 0, ',', '.') }} đ</td>
                                    <td>{{ $dueDate ? $dueDate->format('d/m/Y') : '-' }}</td>
                                    <td><span class="badge bg-{{ $debtClass }}">{{ $debtLabel }}</span></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">Khong co du lieu cong no trong khoang thoi gian da loc.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer bg-white">
                {{ $debtOrders->links() }}
            </div>
        </div>
    @endif

    @if($activeTab === 'orders')
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Tong so don (bo loc hien tai)</div>
                        <div class="fs-5 fw-bold">{{ number_format($filteredOrderCount, 0, ',', '.') }}</div>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Tong gia tri don (bo loc hien tai)</div>
                        <div class="fs-5 fw-bold">{{ number_format((float) $filteredOrderTotal, 0, ',', '.') }} đ</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Danh sach don hang cua khach</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Ma don hang</th>
                                <th>Ngay tao</th>
                                <th>Tong tien</th>
                                <th>Trang thai</th>
                                <th>Xem chi tiet</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($orders as $order)
                                @php
                                    $statusClass = 'secondary';
                                    $status = (string) $order->status;
                                    if (in_array($status, ['completed', 'delivered'], true)) {
                                        $statusClass = 'success';
                                    } elseif (in_array($status, ['shipping', 'delivering', 'in_delivery'], true)) {
                                        $statusClass = 'info';
                                    } elseif (in_array($status, ['returned', 'returning', 'returned_completed'], true)) {
                                        $statusClass = 'dark';
                                    } elseif (in_array($status, ['cancelled', 'rejected'], true)) {
                                        $statusClass = 'danger';
                                    } elseif (in_array($status, ['pending', 'order_placed', 'approved', 'packing', 'ready_to_pack'], true)) {
                                        $statusClass = 'warning';
                                    }
                                @endphp
                                <tr>
                                    <td class="fw-semibold">{{ $order->code ?: ('#' . $order->id) }}</td>
                                    <td>{{ optional($order->created_at)->format('d/m/Y H:i') }}</td>
                                    <td>{{ number_format((float) $order->total, 0, ',', '.') }} đ</td>
                                    <td><span class="badge bg-{{ $statusClass }}">{{ $status }}</span></td>
                                    <td>
                                        <a href="{{ route('orders.show', $order) }}" class="btn btn-sm btn-outline-primary">Xem don</a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">Khong co don hang trong khoang loc.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer bg-white">
                {{ $orders->links() }}
            </div>
        </div>
    @endif

    @if($sheetRows !== null)
        @include('customers.google-sheet-history', ['isPurchaseHistory' => $activeTab === 'sheet-purchases'])
    @endif

    @if($activeTab === 'purchases')
        @include('customers.purchase-history')
    @endif

    @if($activeTab === 'payments')
        <div class="row g-3 mb-3">
            <div class="col-lg-4">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white fw-semibold">Them thanh toan</div>
                    <div class="card-body">
                        <form action="{{ route('customers.payments.store', $customer) }}" method="POST" enctype="multipart/form-data">
                            @csrf
                            <input type="hidden" name="tab" value="payments">
                            <input type="hidden" name="period" value="{{ $period }}">
                            <input type="hidden" name="from_date" value="{{ $fromDate->toDateString() }}">
                            <input type="hidden" name="to_date" value="{{ $toDate->toDateString() }}">
                            <input type="hidden" name="order_status" value="{{ request('order_status') }}">
                            <input type="hidden" name="orders_per_page" value="{{ request('orders_per_page', 10) }}">
                            <input type="hidden" name="debt_per_page" value="{{ request('debt_per_page', 10) }}">
                            <input type="hidden" name="payments_per_page" value="{{ request('payments_per_page', 10) }}">

                            <div class="mb-3">
                                <label class="form-label">So tien</label>
                                <input type="number" name="amount" min="0.01" step="0.01" max="{{ max($totalOutstandingAmount, 0) }}" class="form-control" value="{{ old('amount') }}" required>
                                <div class="form-text">Gia tri > 0 va khong vuot qua cong no hien tai ({{ number_format($totalOutstandingAmount, 0, ',', '.') }} đ).</div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Phương thức</label>
                                <select name="method" class="form-select" required>
                                    <option value="cash" {{ old('method') === 'cash' ? 'selected' : '' }}>Tien mat</option>
                                    <option value="bank_transfer" {{ old('method') === 'bank_transfer' ? 'selected' : '' }}>Chuyen khoan</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Ghi chu</label>
                                <textarea name="note" rows="3" class="form-control" @required($debtPolicy['settlement_method'] !== 'batch')>{{ old('note') }}</textarea>
                                @if($debtPolicy['settlement_method'] !== 'batch')
                                    <div class="form-text">Ghi nội dung theo mẫu <strong>Bill 13/11/2026 | Mã đơn: DH123</strong>. @if($debtPolicy['settlement_method'] === 'mixed') Khoản gộp cần ghi <strong>Theo đợt</strong>. @endif</div>
                                @endif
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Upload chung tu (tuy chon)</label>
                                <input type="file" name="receipt_image" class="form-control" accept="image/*">
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Them thanh toan</button>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-lg-8">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white d-flex flex-wrap justify-content-between gap-2">
                        <span class="fw-semibold">Lịch sử thanh toán</span>
                        <span>{{ number_format($payments->total(), 0, ',', '.') }} khoản · {{ number_format($paymentTotal, 0, ',', '.') }} đ</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th>Ngày thanh toán</th>
                                        <th>Đơn hàng</th>
                                        <th>So tien</th>
                                        <th>Phương thức</th>
                                        <th>Người xác nhận</th>
                                        <th>Ghi chu</th>
                                        <th>Chung tu</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($payments as $payment)
                                        @php
                                            $methodLabel = match($payment->method) {
                                                'cash' => 'Tien mat',
                                                'bank_transfer' => 'Chuyen khoan',
                                                default => $payment->method ?: '-',
                                            };
                                            $actorId = $transactionActorIds[$payment->id] ?? null;
                                            $actorName = $actorId ? ($actorNames[$actorId] ?? '-') : '-';
                                        @endphp
                                        <tr>
                                            <td>{{ optional($payment->created_at)->format('d/m/Y H:i') }}</td>
                                            <td>
                                                @if($payment->order)
                                                    <a href="{{ route('orders.show', $payment->order) }}">{{ $payment->order->code ?: ('#' . $payment->order->id) }}</a>
                                                @else
                                                    -
                                                @endif
                                            </td>
                                            <td class="text-success fw-semibold">{{ number_format((float) $payment->amount, 0, ',', '.') }} đ</td>
                                            <td>{{ $methodLabel }}</td>
                                            <td>{{ $actorName }}</td>
                                            <td>{{ $payment->note ?: '-' }}</td>
                                            <td>
                                                @if($payment->receipt_image_path)
                                                    <a target="_blank" href="{{ asset('storage/' . $payment->receipt_image_path) }}" class="btn btn-sm btn-outline-secondary">Xem</a>
                                                @else
                                                    -
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="7" class="text-center text-muted py-4">Chưa có lịch sử thanh toán trong khoảng đã lọc.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="card-footer bg-white">
                        {{ $payments->links() }}
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if($activeTab === 'reports')
        @php
            $reportOrderCount = (int) $reportByMonth->sum('order_count');
            $reportSubtotalAmount = (float) $reportByMonth->sum('subtotal_amount');
            $reportItemDiscountAmount = (float) $reportByMonth->sum('item_discount_total');
            $reportExtraDiscountAmount = (float) $reportByMonth->sum('extra_discount_total');
            $reportOrderTotal = (float) $reportByMonth->sum('order_total');
            $reportOutstandingTotal = (float) $reportByMonth->sum('outstanding_total');
        @endphp

        <div class="row g-3 mb-3">
            <div class="col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Tien hang</div>
                        <div class="fs-5 fw-bold">{{ number_format($reportSubtotalAmount, 0, ',', '.') }} đ</div>
                        <div class="text-muted small">Tong truoc khi giam gia</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Tien giam</div>
                        <div class="fs-5 fw-bold">{{ number_format($reportItemDiscountAmount + $reportExtraDiscountAmount, 0, ',', '.') }} đ</div>
                        <div class="text-muted small">Discount + discount ngoai</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Tong tien cuoi</div>
                        <div class="fs-5 fw-bold">{{ number_format($reportOrderTotal, 0, ',', '.') }} đ</div>
                        <div class="text-muted small">Gia tri don sau giam gia</div>
                    </div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body">
                        <div class="text-muted small">Cong no theo thoi gian</div>
                        <div class="fs-5 fw-bold {{ $reportOutstandingTotal > 0 ? 'text-danger' : 'text-success' }}">{{ number_format($reportOutstandingTotal, 0, ',', '.') }} đ</div>
                        <div class="text-muted small">Tong cong no cua cac thang</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-semibold">Tong hop theo thang</div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Thang</th>
                                <th>So don</th>
                                <th>Tien hang</th>
                                <th>Tien giam</th>
                                <th>Giam them</th>
                                <th>Tong gia tri don</th>
                                <th>Tổng đã thanh toán</th>
                                <th>Công nợ</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($reportByMonth as $row)
                                <tr>
                                    <td>{{ $row['period'] ?: '-' }}</td>
                                    <td>{{ number_format((int) $row['order_count'], 0, ',', '.') }}</td>
                                    <td>{{ number_format((float) ($row['subtotal_amount'] ?? 0), 0, ',', '.') }} đ</td>
                                    <td>{{ number_format((float) ($row['item_discount_total'] ?? 0), 0, ',', '.') }} đ</td>
                                    <td>{{ number_format((float) ($row['extra_discount_total'] ?? 0), 0, ',', '.') }} đ</td>
                                    <td>{{ number_format((float) $row['order_total'], 0, ',', '.') }} đ</td>
                                    <td class="text-success">{{ number_format((float) $row['paid_total'], 0, ',', '.') }} đ</td>
                                    <td class="{{ (float) $row['outstanding_total'] > 0 ? 'text-danger' : 'text-success' }} fw-semibold">{{ number_format((float) $row['outstanding_total'], 0, ',', '.') }} đ</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="text-center text-muted py-4">Khong co du lieu bao cao.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif
</div>

<script>
function toggleDateRange(period) {
    const wrappers = document.querySelectorAll('.date-range-input');
    wrappers.forEach((item) => {
        item.style.display = period === 'custom' ? 'block' : 'none';
    });
}
</script>
@endsection
