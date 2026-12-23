@extends(auth()->user()->isAdmin() ? 'layouts.admin' : 'layouts.accounting')
@section('title','Báo cáo công nợ')
@section('content')
@php($canManageReport = auth()->user()->canManageCustomerDebt())
@php($recoveryTabs = ['all' => 'Tất cả', 'normal' => 'Đang theo dõi', 'difficult' => 'Khó thu hồi', 'unrecoverable' => 'Không có khả năng thu hồi', 'discounted' => 'Khách hàng chiết khấu'])
<div class="debt-page debt-collection-page">
    <header class="debt-page-header">
        <div><h1>Báo cáo công nợ</h1><div class="debt-updated">@if($reportSource === 'system')Dữ liệu trực tiếp · Đơn hệ thống đã đối soát @elseif($snapshot)Dữ liệu Google Sheet {{ \Carbon\Carbon::parse($snapshot['loaded_at'])->timezone(config('app.timezone'))->format('d/m/Y H:i') }} @else Chưa có dữ liệu Sheet @endif</div></div>
        <div class="debt-header-actions">
            <div class="btn-group collection-source-toggle" role="group" aria-label="Nguồn dữ liệu báo cáo"><a class="btn {{ $reportSource === 'system' ? 'btn-primary' : 'btn-light' }}" href="{{ request()->fullUrlWithQuery(['report_source'=>'system','page'=>1]) }}" aria-current="{{ $reportSource === 'system' ? 'page' : 'false' }}">Đơn hệ thống</a><a class="btn {{ $reportSource === 'sheet' ? 'btn-primary' : 'btn-light' }}" href="{{ request()->fullUrlWithQuery(['report_source'=>'sheet','page'=>1]) }}" aria-current="{{ $reportSource === 'sheet' ? 'page' : 'false' }}">Google Sheet</a></div>
            @if($reportSource === 'sheet')<a class="btn btn-light" href="{{ route('customer-debt.payments') }}">Đối chiếu thanh toán</a>@endif
            <a class="btn btn-light" href="{{ $reportSource === 'system' ? accounting_route('customer-debts') : route('customer-debt.index',['tab'=>'all']) }}">Nguồn & quản lý công nợ</a>
            @if($reportSource === 'sheet' && !empty($pendingGoogleUpdate['rows']))<a class="btn btn-outline-primary" href="#google-sheet-errors">Dòng chờ xem xét</a>@endif
            @if($purchaseReviews->isNotEmpty())
                <a class="btn btn-outline-primary" href="#google-sheet-purchase-reviews">Mua hàng nghi trùng · {{ $purchaseReviews->where('purchase_review.status', 'pending')->count() }} chờ duyệt</a>
            @endif
            @if($reportSource === 'sheet')<form method="POST" action="{{ route('customer-debt.load') }}" data-report-sheet-refresh>@csrf<input type="hidden" name="source" value="google"><button class="btn btn-primary">Cập nhật Google Sheet</button></form>@else<a class="btn btn-outline-primary" href="{{ request()->fullUrl() }}">Tải lại hệ thống</a>@endif
        </div>
    </header>
    @foreach(['success'=>'success','error'=>'danger'] as $key=>$color)
    @if(session($key))<div class="alert alert-{{ $color }} py-2">{{ session($key) }}</div>@endif
    @endforeach
    @if(session('payment_update_id'))<div class="small mb-3"><a href="{{ route('customer-debt.payments',['batch'=>session('payment_update_id'),'change'=>'all']) }}">Xem danh sách thanh toán của lần cập nhật vừa xong →</a></div>@endif
    @if($errors->any())<div class="alert alert-danger py-2">{{ $errors->first() }}</div>@endif
    @if(!empty($pendingGoogleUpdate['rows']))
        @include('customer-debt.google-sheet-errors')
    @endif
    @if($purchaseReviews->isNotEmpty())
        @include('customer-debt.purchase-reviews', ['showPurchaseReviewCustomer' => true])
    @endif
    @if($reportSource === 'sheet' && $snapshot && array_diff(\App\Services\CustomerDebtSheetService::SETTLEMENT_TABS, $snapshot['payment_tabs'] ?? []))<div class="small text-muted mb-2">Bản đang hiển thị còn thiếu: {{ implode(', ', array_diff(\App\Services\CustomerDebtSheetService::SETTLEMENT_TABS, $snapshot['payment_tabs'] ?? [])) }}. Bấm <strong>Cập nhật Google Sheet</strong> để lấy đủ 6 nguồn thanh toán / giảm trừ.</div>@endif
    <nav class="collection-recovery-tabs mb-3" aria-label="Lịch thanh toán khách hàng">
        @foreach(['all' => 'Tất cả lịch thanh toán', 'cycle' => 'Thanh toán định kỳ'] as $mode => $label)
            <a class="collection-recovery-tab {{ request('payment_mode', 'all') === $mode ? 'is-active' : '' }}"
                href="{{ request()->fullUrlWithQuery(['payment_mode' => $mode === 'all' ? null : $mode, 'page' => null]) }}"
                @if(request('payment_mode', 'all') === $mode) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    <form method="GET" class="debt-filters collection-filters"><input type="hidden" name="report_source" value="{{ $reportSource }}">
        @foreach(request('sort_order', []) as $column => $direction)
            <input type="hidden" name="sort_order[{{ $column }}]" value="{{ $direction }}">
        @endforeach
        @foreach(['sort', 'direction', 'per_page'] as $key)
            @if(request()->filled($key))<input type="hidden" name="{{ $key }}" value="{{ request($key) }}">@endif
        @endforeach
        @if(request('payment_mode') === 'cycle')<input type="hidden" name="payment_mode" value="cycle">@endif
        <div class="debt-filter-field"><label class="form-label" for="collection-scope">Phạm vi khách</label><select id="collection-scope" class="form-select" name="scope"><option value="all" @selected(request('scope','all')==='all')>Tất cả khách hàng</option><option value="orders" @selected(request('scope')==='orders')>{{ $reportSource === 'system' ? 'Có đơn đã đối soát' : 'Có mua hàng trên Sheet' }}</option></select></div>
        <div class="debt-filter-field"><label class="form-label" for="collection-from">Thống kê từ ngày</label><input id="collection-from" class="form-control" type="date" name="from" value="{{ request('from') }}"></div>
        <div class="debt-filter-field"><label class="form-label" for="collection-to">Đến ngày</label><input id="collection-to" class="form-control" type="date" name="to" value="{{ request('to') }}"></div>
        <div class="debt-filter-field debt-filter-search"><label class="form-label" for="collection-search">Tên / mã khách</label><input id="collection-search" class="form-control" name="search" value="{{ request('search') }}" maxlength="150"></div>
        <div class="debt-filter-field"><label class="form-label" for="collection-sale">sale</label><select id="collection-sale" class="form-select" name="sale"><option value="">Tất cả sale</option>@foreach($sales as $sale)<option value="{{ $sale['key'] }}" @selected(request('sale')===$sale['key'])>{{ $sale['label'] }}</option>@endforeach</select></div>
        <div class="debt-filter-field"><label class="form-label" for="collection-balance">Công nợ</label><select id="collection-balance" class="form-select" name="balance">@foreach(['debt'=>'Đang có nợ','all'=>'Tất cả số dư','settled'=>'Đã cân đối','credit'=>'Khách trả trước'] as $value=>$label)<option value="{{ $value }}" @selected(request('balance','all')===$value)>{{ $label }}</option>@endforeach</select></div>
        @include('customer-debt.min-debt-filter')
        <div class="debt-filter-field"><label class="form-label" for="collection-status">Kết quả nhắc nợ</label><select id="collection-status" class="form-select" name="status"><option value="all">Tất cả</option>@foreach(\App\Services\DebtCollectionService::STATUSES+['follow_up_due'=>'Đến lần nhắc tiếp'] as $value=>$label)<option value="{{ $value }}" @selected(request('status')===$value)>{{ $label }}</option>@endforeach</select></div>
        <div class="debt-filter-field"><label class="form-label" for="collection-recovery">Khả năng thu hồi</label><select id="collection-recovery" class="form-select" name="recovery">@foreach($recoveryTabs as $value => $label)<option value="{{ $value }}" @selected(request('recovery','normal')===$value)>{{ $label }}</option>@endforeach</select></div>
        <div class="debt-filter-actions"><button class="btn btn-primary">Lọc</button><a class="btn btn-light" href="{{ route('customer-debt.report',['report_source' => $reportSource, 'payment_mode' => request('payment_mode')]) }}">Xóa lọc</a></div>
    </form>
    @include('customer-debt.report-summary')

    <div class="collection-report-toolbar">
        <nav class="collection-recovery-tabs" aria-label="Theo dõi khả năng thu hồi công nợ">
            @foreach($recoveryTabs as $value => $label)
            <a class="collection-recovery-tab {{ request('recovery','normal') === $value ? 'is-active' : '' }}" href="{{ request()->fullUrlWithQuery(['recovery'=>$value,'page'=>1]) }}" @if(request('recovery','normal') === $value) aria-current="page" @endif>
                {{ $label }} <span class="badge rounded-pill bg-light text-dark ms-1" data-recovery-tab-count="{{ $value }}">{{ number_format($recoveryTabCounts[$value], 0, ',', '.') }}</span>
            </a>
            @endforeach
        </nav>

        @if($canManageReport)
        <div class="collection-bulk-actions" data-collection-bulk data-recovery-filter="{{ request('recovery', 'normal') }}" data-from="{{ $hasPeriodFilter ? \Carbon\Carbon::parse($period['from'])->format('d/m') : '' }}" data-to="{{ $hasPeriodFilter ? \Carbon\Carbon::parse($period['to'])->format('d/m') : '' }}" data-date="{{ now()->format('d/m') }}" data-today="{{ now()->toDateString() }}" data-url="{{ route('customer-debt.report.remind') }}" data-source="{{ $reportSource }}">
            @if(request('recovery') === 'discounted')
                <form method="POST" id="discount-export" action="{{ request()->fullUrlWithQuery(['export' => 'xlsx', 'page' => null, 'selected' => null]) }}">
                    @csrf
                    <button class="btn btn-outline-success btn-sm" data-discount-export>Xuất Excel theo bộ lọc</button>
                    <small class="text-muted">Tính theo ngày mua được chiết khấu. Nếu tích chọn, chỉ xuất khách đã chọn.</small>
                </form>
            @elseif($compactDebtTable)
                <a class="btn btn-outline-success btn-sm" href="{{ request()->fullUrlWithQuery(['export' => 'xlsx', 'page' => null]) }}">Xuất Excel</a>
            @endif
            <span data-selection-count>Đã chọn 0 khách</span>
            <button type="button" class="btn btn-outline-primary btn-sm" data-bulk-recovery disabled>Cập nhật khả năng thu hồi</button>
            <dialog class="debt-balance-dialog" data-bulk-recovery-dialog aria-labelledby="bulk-recovery-title">
                <form method="POST" action="{{ route('customer-debt.report.recovery.bulk') }}">
                    @csrf
                    @method('PATCH')
                    <h2 class="h6 mb-3" id="bulk-recovery-title">Cập nhật khả năng thu hồi</h2>
                    <p class="small text-muted" data-bulk-recovery-count></p>
                    <input type="hidden" name="report_source" value="{{ $reportSource }}">
                    <div data-bulk-recovery-targets></div>
                    <label for="bulk-recovery-status" class="form-label">Chuyển sang nhóm</label>
                    <select id="bulk-recovery-status" class="form-select mb-3" name="recovery_status" required>
                        <option value="">Chọn trạng thái</option>
                        @foreach(\Illuminate\Support\Arr::only(\App\Services\CustomerDebtRecoveryService::LABELS, ['difficult', 'unrecoverable']) as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <label for="bulk-recovery-note" class="form-label">Ghi chú chung</label>
                    <textarea id="bulk-recovery-note" class="form-control" name="recovery_note" rows="2" maxlength="1000" placeholder="Để trống để giữ ghi chú hiện có"></textarea>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-light" data-bulk-recovery-cancel>Hủy</button>
                        <button type="submit" class="btn btn-primary">Cập nhật</button>
                    </div>
                </form>
            </dialog>
            @if($reportSource === 'sheet')
                <button type="button" class="btn btn-outline-primary btn-sm" data-bulk-discount disabled>Chiết khấu hàng loạt</button>
                <dialog class="debt-balance-dialog" data-bulk-discount-dialog aria-labelledby="bulk-discount-title">
                    <form method="POST" action="{{ route('customer-debt.report.discount.bulk') }}">
                        @csrf
                        <h2 class="h6 mb-2" id="bulk-discount-title">Chiết khấu toàn bộ số còn phải thu</h2>
                        <p class="small text-muted">Số tiền lấy từ công nợ hiện tại trong đối chiếu, tính trên toàn bộ lịch sử mua hàng.</p>
                        <div class="table-responsive mb-2" style="max-height: 35vh">
                            <table class="table table-sm mb-0">
                                <thead><tr><th scope="col">Khách hàng</th><th scope="col" class="text-end">Chiết khấu</th></tr></thead>
                                <tbody data-bulk-discount-rows></tbody>
                            </table>
                        </div>
                        <p class="small fw-semibold text-end" data-bulk-discount-total></p>
                        <label for="bulk-discount-note" class="form-label">Lý do chiết khấu</label>
                        <textarea id="bulk-discount-note" class="form-control" name="note" rows="2" maxlength="1000" required></textarea>
                        <p class="small mt-2 mb-0" role="status" data-bulk-discount-status></p>
                        <div class="d-flex justify-content-end gap-2 mt-3">
                            <button type="button" class="btn btn-light" data-bulk-discount-cancel>Đóng</button>
                            <button type="submit" class="btn btn-primary" disabled>Xác nhận chiết khấu</button>
                        </div>
                    </form>
                </dialog>
            @endif
            @if($reportSource === 'sheet' && request('payment_mode') === 'cycle')
                <button type="button" class="btn btn-outline-primary btn-sm" data-bulk-close-periodic disabled>Chốt và xuất phiếu định kỳ</button>
                <dialog class="border rounded p-3" data-periodic-close-dialog aria-labelledby="periodic-close-title">
                    <h2 class="h6" id="periodic-close-title">Chốt và xuất phiếu định kỳ</h2>
                    <form method="POST" action="{{ route('customer-debt.payment-requests.close-periodic') }}">
                        @csrf
                        <p class="small" data-periodic-close-count></p>
                        <label class="form-label">Ngày chốt
                            <input class="form-control" name="cycle_close" type="date" value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}" required>
                        </label>
                        <div data-periodic-close-targets></div>
                        <div class="d-flex gap-2 mt-2">
                            <button class="btn btn-primary">Chốt và xuất</button>
                            <button class="btn btn-light" type="button" data-periodic-close-cancel>Đóng</button>
                        </div>
                    </form>
                </dialog>
            @endif
            <button type="button" class="btn btn-primary btn-sm" data-bulk-remind disabled>Nhắc nhở</button>
            <button type="button" class="btn btn-light btn-sm" data-bulk-copy disabled>Chép nội dung</button>
            <button type="button" class="btn btn-outline-primary btn-sm" data-copy-reminded
                title="Chép khách còn nợ đã được nhắc ở tất cả các trang theo bộ lọc" disabled>Chép khách đã nhắc</button>
            <script type="application/json" data-reminded-copy-rows>@json($remindedCopyRows)</script>
            <span role="status" data-bulk-status></span>
        </div>
        @endif
    </div>
    @if($reportSource === 'sheet')
        @include('customer-debt.periodic-alerts')
    @endif
    <form method="GET" class="collection-sort-bar" data-report-sort aria-labelledby="collection-sort-title">
        @foreach(request()->except(['page', 'sort', 'direction', 'sort_order']) as $key => $value)
            @if(is_scalar($value))<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
        @endforeach
        <div class="collection-sort-main">
            <h2 id="collection-sort-title">Ưu tiên sắp xếp</h2>
            <details class="collection-sort-help">
                <summary aria-label="Cách sắp xếp" title="Cách sắp xếp">?</summary>
                <div>
                    <p>Kéo ngang hoặc dùng nút trái/phải để đổi vị trí. Khi hai khách bằng nhau ở một tiêu chí, hệ thống so tiếp theo tiêu chí kế bên.</p>
                    @if($customSort || in_array(request('sort'), ['days_without_purchase', 'days_without_payment'], true))
                        <p>Giá trị chưa có nằm cuối trong từng tiêu chí.</p>
                    @else
                        <p>Đang ưu tiên khách đã nhắc hôm nay và số sao. Bấm “Áp dụng” để ưu tiên các cột đã chọn.</p>
                    @endif
                </div>
            </details>
            <ol class="collection-sort-list" data-sort-list aria-label="Thứ tự tiêu chí sắp xếp">
                @foreach(array_intersect_key($sortOrder, $sortColumns) + array_fill_keys(array_keys($sortColumns), 'desc') as $column => $direction)
                    <li data-sort-column="{{ $column }}" @if(!isset($sortOrder[$column])) hidden @endif>
                        <div class="collection-sort-item">
                            <span draggable="true" data-sort-handle aria-hidden="true">⠿</span>
                            <label for="collection-order-{{ $column }}">{{ $sortColumns[$column] }}</label>
                            <select id="collection-order-{{ $column }}" class="form-select form-select-sm" name="sort_order[{{ $column }}]" aria-label="Chiều sắp xếp {{ $sortColumns[$column] }}" @disabled(!isset($sortOrder[$column]))>
                                <option value="desc" @selected($direction === 'desc')>Giảm dần</option>
                                <option value="asc" @selected($direction === 'asc')>Tăng dần</option>
                            </select>
                            <button type="button" class="btn btn-sm" data-sort-move="-1" aria-label="Đưa {{ $sortColumns[$column] }} sang trái">←</button>
                            <button type="button" class="btn btn-sm" data-sort-move="1" aria-label="Đưa {{ $sortColumns[$column] }} sang phải">→</button>
                            <button type="button" class="btn btn-sm" data-sort-remove aria-label="Bỏ tiêu chí {{ $sortColumns[$column] }}">×</button>
                        </div>
                    </li>
                @endforeach
            </ol>
        </div>
        <div class="collection-sort-actions">
            <select class="form-select form-select-sm w-auto" data-sort-add aria-label="Thêm tiêu chí">
                <option value="">Thêm tiêu chí…</option>
                @foreach($sortColumns as $column => $label)
                    <option value="{{ $column }}" @disabled(isset($sortOrder[$column]))>{{ $label }}</option>
                @endforeach
            </select>
            <button class="btn btn-primary btn-sm">Áp dụng</button>
            <a class="btn btn-light btn-sm" href="{{ request()->fullUrlWithoutQuery(['sort_order', 'sort', 'direction', 'page']) }}">Về mặc định</a>
        </div>
    </form>
    @include('customer-debt.report-table')
    <details class="small text-muted mt-2"><summary>Cách đọc báo cáo</summary><p class="mt-2">Mỗi khách hệ thống hiển thị một dòng, gộp các mã nguồn đã ghép. Doanh thu, thanh toán và công nợ là tổng lịch sử nguồn; bộ lọc ngày và cột “Chưa mua” luôn dùng cùng nguồn đang chọn, không giới hạn số dư theo kỳ. Google Sheet dùng chung bản cập nhật với trang Thanh toán, lấy cột Thanh toán của nhatkybanhang và các khoản Thu – TTBH tại 5 tab dòng tiền; nguồn gồm {{ implode(', ', \App\Services\CustomerDebtSheetService::SETTLEMENT_TABS) }} theo khách đã ghép; khoản chưa xác định khách chỉ xuất hiện ở trang Thanh toán, chưa trừ công nợ. Bấm số tiền Thanh toán để đối chiếu từng khoản. Tổng trên báo cáo theo danh sách khách đang lọc; bộ lọc ngày chọn phạm vi khách có mua hàng khi chọn “Có mua hàng”; doanh thu và thanh toán trong phần Phát sinh trong kỳ chỉ cộng giao dịch có ngày trong khoảng thống kê. Cột Công nợ là số dư toàn lịch sử. Đơn hệ thống chỉ ghi nhận đơn đã đối soát xác nhận; doanh thu là giá trị được ghi nhận sau trả hàng / chi phí theo kế toán, thanh toán gồm phiếu đã duyệt và số đã thu trên đơn / đối soát theo số lớn nhất để tránh cộng trùng. Ngày mua hệ thống theo ngày giao, thiếu thì dùng ngày tạo; số đã thu tổng hợp thiếu phiếu không tự coi là khoản thu mới sau nhắc. Công nợ = doanh thu − tặng − thanh toán + điều chỉnh. Ngày chưa mua / chưa thanh toán tính từ giao dịch gần nhất; chưa có thanh toán hiển thị “Chưa có”.</p><p>Thanh toán được đối chiếu với bản dữ liệu tại lần nhắc, mỗi khoản chỉ ghi nhận cho một lần nhắc. Khoản Sheet cùng ngày nhắc, dòng thu bị sửa hoặc khoản thu hệ thống có số tổng hợp thiếu phiếu cần admin đối chiếu trong lịch sử. “Đạt” khi thu đủ mục tiêu; ngày hẹn dùng để phân biệt đúng hẹn / trễ hẹn. Đây là kết quả đối chiếu thanh toán, không khẳng định việc nhắc là nguyên nhân thanh toán. Bấm cập nhật Sheet để đánh giá với dữ liệu mới nhất.</p></details>
    @if($reportSource === 'sheet')
        @include('customer-debt.balance-adjustment-dialog', ['balanceFromReport' => true])
    @endif
    @include('customer-debt.policy-dialog', ['policyFromReport' => true])
    @include('customer-debt.recovery-dialog',['recoveryAction'=>route('customer-debt.report.recovery')])
    @include('customer-debt.report-dialogs')
</div>
@endsection
@push('styles')
<link rel="stylesheet" href="{{ asset('css/customer-debt.css') }}?v={{ filemtime(public_path('css/customer-debt.css')) }}">
<link rel="stylesheet" href="{{ asset('css/customer-debt-report.css') }}?v={{ filemtime(public_path('css/customer-debt-report.css')) }}">
@endpush
@push('scripts')
<script src="{{ asset('js/customer-debt-report.js') }}?v={{ hash_file('sha256', public_path('js/customer-debt-report.js')) }}"></script>
@endpush
