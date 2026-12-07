@extends(auth()->user()->isAdmin() ? 'layouts.admin' : 'layouts.accounting')
@section('title','Báo cáo công nợ')
@section('content')
@php($canManageReport = auth()->user()->canManageCustomerDebt())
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
        <div class="debt-filter-field"><label class="form-label" for="collection-balance">Công nợ</label><select id="collection-balance" class="form-select" name="balance">@foreach(['debt'=>'Đang có nợ','all'=>'Tất cả số dư','settled'=>'Đã cân đối','credit'=>'Khách trả trước'] as $value=>$label)<option value="{{ $value }}" @selected(request('balance','debt')===$value)>{{ $label }}</option>@endforeach</select></div>
        @include('customer-debt.min-debt-filter')
        <div class="debt-filter-field"><label class="form-label" for="collection-status">Kết quả nhắc nợ</label><select id="collection-status" class="form-select" name="status"><option value="all">Tất cả</option>@foreach(\App\Services\DebtCollectionService::STATUSES+['follow_up_due'=>'Đến lần nhắc tiếp'] as $value=>$label)<option value="{{ $value }}" @selected(request('status')===$value)>{{ $label }}</option>@endforeach</select></div>
        <div class="debt-filter-field"><label class="form-label" for="collection-recovery">Khả năng thu hồi</label><select id="collection-recovery" class="form-select" name="recovery">@foreach(['normal'=>'Đang theo dõi','all'=>'Tất cả','difficult'=>'Khó thu hồi','unrecoverable'=>'Không có khả năng thu hồi'] as $value=>$label)<option value="{{ $value }}" @selected(request('recovery','normal')===$value)>{{ $label }}</option>@endforeach</select></div>
        <div class="debt-filter-actions"><button class="btn btn-primary">Lọc</button><a class="btn btn-light" href="{{ route('customer-debt.report',['report_source' => $reportSource, 'payment_mode' => request('payment_mode')]) }}">Xóa lọc</a></div>
    </form>
    <section class="collection-report-summary" aria-label="Tổng hợp báo cáo công nợ">
        <div class="collection-summary-panel"><header><h2>Tổng hợp danh sách khách đang lọc</h2><span>Toàn bộ lịch sử · Tất cả các trang</span></header><div class="collection-summary-metrics">
            <div><span>Tổng khách hàng</span><strong>{{ number_format($summary['customers'],0,',','.') }} <small>khách</small></strong></div>
            <div><span>Doanh thu bán hàng tổng</span><strong>{{ number_format($summary['sales'],0,',','.') }} <small>đ</small></strong></div>
            <div><span>Công nợ tổng</span><strong class="text-danger">{{ number_format($summary['balance'],0,',','.') }} <small>đ</small></strong></div>
        </div><p>Thanh toán tổng: <b>{{ number_format($summary['payments'],0,',','.') }} đ</b> · Thu ghi nhận sau nhắc: <b>{{ number_format($summary['received'],0,',','.') }} đ</b></p></div>
        <div class="collection-summary-panel collection-summary-period"><header><h2>Phát sinh trong kỳ</h2><span>Thống kê từ ngày <b>{{ \Carbon\Carbon::parse($period['from'])->format('d/m/Y') }}</b> đến ngày <b>{{ \Carbon\Carbon::parse($period['to'])->format('d/m/Y') }}</b></span></header><div class="collection-summary-metrics">
            <div><span>Doanh thu bán hàng</span><strong>{{ number_format($period['sales'],0,',','.') }} <small>đ</small></strong></div>
            <div><span>Thanh toán</span><strong class="text-success">{{ number_format($period['payments'],0,',','.') }} <small>đ</small></strong></div>
            <div><span>{{ $reportSource === 'sheet' ? 'Nợ phát sinh còn lại' : 'Công nợ phát sinh thêm' }}</span><strong class="{{ $period['increase']>0?'text-danger':'text-success' }}">{{ number_format($period['increase'],0,',','.') }} <small>đ</small></strong></div>
        </div><p>Tặng: <b>{{ number_format($period['gifts'],0,',','.') }} đ</b>@if($period['adjustments']!=0) · Điều chỉnh: <b>{{ number_format($period['adjustments'],0,',','.') }} đ</b>@endif · @if($reportSource === 'sheet') Tổng nợ mới còn lại của từng khách sau khi trừ thanh toán trong kỳ và tiền trả dư đầu kỳ. @else Phát sinh thêm = Doanh thu − Tặng − Thanh toán + Điều chỉnh. Số âm là giảm nợ. @endif</p></div>
    </section>
    @if($period['undated_payments']!=0)<div class="small text-muted mb-2">Có {{ number_format($period['undated_payments'],0,',','.') }} đ thanh toán tổng hợp chưa rõ ngày thu; đã tính vào số dư tổng, chưa đưa vào thanh toán trong kỳ.</div>@endif

    <div class="collection-report-toolbar">
        <nav class="collection-recovery-tabs" aria-label="Theo dõi khả năng thu hồi công nợ">
            @foreach(['all'=>'Tất cả','normal'=>'Đang theo dõi','difficult'=>'Khó thu hồi','unrecoverable'=>'Không có khả năng thu hồi'] as $value=>$label)
            <a class="collection-recovery-tab {{ request('recovery','normal') === $value ? 'is-active' : '' }}" href="{{ request()->fullUrlWithQuery(['recovery'=>$value,'page'=>1]) }}" @if(request('recovery','normal') === $value) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>

        @if($canManageReport)
        <div class="collection-bulk-actions" data-collection-bulk data-from="{{ $hasPeriodFilter ? \Carbon\Carbon::parse($period['from'])->format('d/m') : '' }}" data-to="{{ $hasPeriodFilter ? \Carbon\Carbon::parse($period['to'])->format('d/m') : '' }}" data-date="{{ now()->format('d/m') }}" data-today="{{ now()->toDateString() }}" data-url="{{ route('customer-debt.report.remind') }}" data-source="{{ $reportSource }}">
            <span data-selection-count>Đã chọn 0 khách</span>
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
    <div class="card"><div class="table-responsive"><table class="table table-hover collection-table collection-report-table"><thead><tr><th class="collection-select-column"><input type="checkbox" data-collection-select-all @disabled(!$canManageReport) aria-label="Chọn tất cả khách trên trang này"></th><th class="collection-compact">STT</th><th class="collection-compact">Mã KH</th><th class="collection-name">Tên khách hàng</th><th class="collection-negotiation">Chốt công nợ</th><th class="text-end">Ngưỡng cảnh báo</th><th class="text-end">Ngày cho nợ</th><th class="collection-compact">Sale</th><th class="text-end">Doanh thu</th><th class="text-end">Tặng</th><th class="text-end">Thanh toán</th>
        @foreach($sortColumns as $column => $label)
            @php($rank = array_search($column, array_keys($sortOrder), true))
            @php($direction = $sortOrder[$column] ?? null)
            @php($nextDirection = $direction === 'desc' ? 'asc' : 'desc')
            @php($sortQuery = $customSort
                ? ['sort_order' => array_replace($sortOrder, [$column => $nextDirection])]
                : ['sort' => $column, 'direction' => $nextDirection])
            <th class="text-end {{ str_starts_with($column, 'days_') ? 'collection-days' : '' }}">
                <a class="debt-sort-link {{ $column === 'balance' ? 'text-wrap' : '' }}"
                    @if($column === 'balance')
                        title="{{ $reportSource === 'system'
                            ? ($hasTrackingDateFilter ? 'Nợ phát sinh còn lại trong khoảng lọc' : 'Số dư phải thu từ đơn hệ thống')
                            : ($hasTrackingDateFilter ? 'Nợ phát sinh còn lại sau khi trừ các khoản khoanh có ngày mua trong khoảng lọc' : 'Số dư đến hôm nay sau khi trừ nợ đang khoanh') }}"
                    @elseif($column === 'period_increase')
                        title="{{ $reportSource === 'sheet' ? 'Nợ mới còn lại sau khi trừ thanh toán trong kỳ và tiền trả dư đầu kỳ' : 'Doanh thu − Tặng − Thanh toán + Điều chỉnh trong khoảng ngày đang lọc; số âm là giảm nợ' }}"
                    @endif
                    href="{{ request()->fullUrlWithQuery($sortQuery + ['page' => 1]) }}">
                    {{ $label }} <span aria-hidden="true">{{ $direction === 'desc' ? '↓' : ($direction === 'asc' ? '↑' : '↕') }}</span>@if($customSort && $rank !== false)<sup aria-label="Ưu tiên {{ $rank + 1 }}">{{ $rank + 1 }}</sup>@endif
                </a>
            </th>
        @endforeach
        <th class="collection-status">Trạng thái</th><th class="collection-warnings">Cảnh báo</th><th class="collection-tools"><span class="visually-hidden">Thao tác</span></th></tr></thead><tbody>
        @forelse($rows as $debt)
        @php($reminderNote = \App\Services\DebtCollectionService::reminderNote((int) $debt['balance'], $debt['last_payment_date'], $debt['last_purchase_date']))
        @php($latest = $debt['collection']['latest'])
        @php($isPeriodic = \App\Services\CustomerDebtPolicyService::currentSettlementMethod($debt['policy']) === 'cycle')
        <tr class="{{ $debt['reminded_today'] ? 'collection-reminded-today' : '' }}"><td class="collection-select-column"><input type="checkbox" data-collection-select data-reminder-note="{{ $reminderNote }}" data-sale-key="{{ $debt['sale_key'] }}" data-sale-label="{{ $debt['sale_label'] }}" aria-label="Chọn {{ $debt['name'] }}" data-name="{{ $debt['name'] }}" data-key="{{ $debt['key'] }}" data-customer="{{ $debt['customer_id'] }}" data-balance="{{ $debt['balance'] }}" data-period-increase="{{ $debt['period_increase'] ?? '' }}" data-purchase="{{ $debt['last_purchase_date'] ? \Carbon\Carbon::parse($debt['last_purchase_date'])->format('j/n') : '' }}" data-purchase-days="{{ $debt['days_without_purchase'] }}" data-payment-days="{{ $debt['days_without_payment'] }}" data-request-id="{{ \Illuminate\Support\Str::uuid() }}" @disabled(!$canManageReport || !$debt['data_available'] || $debt['balance']<=0)></td><td class="collection-compact">{{ $rows->firstItem()+$loop->index }}</td><td class="collection-compact">{{ $debt['code'] ?: '—' }}</td><td class="collection-name">
            <strong>{{ $debt['name'] }}</strong>
            @if(!$debt['customer_id'])<div class="small text-muted">Khách nguồn · chưa ghép</div>@endif
            <div class="small">
                <span class="text-muted">Công nợ tổng</span>
                <strong class="{{ $debt['balance'] > 0 ? 'text-danger' : '' }}">{{ $debt['data_available'] ? number_format($debt['balance'], 0, ',', '.').' đ' : '—' }}</strong>
            </div>
        </td>
        @php($creditLimit = (int) $debt['policy']['credit_limit'])
        <td class="collection-negotiation" title="Trần công nợ và số ngày được phép nợ kể từ ngày giao hàng gần nhất"><strong>{{ number_format($creditLimit,0,',','.') }} đ</strong>, <strong>{{ $debt['policy']['due_days'] }} ngày</strong></td>
        <td class="text-end collection-money">{{ number_format($debt['policy']['warning_threshold'], 0, ',', '.') }} đ</td>
        <td class="text-end">{{ $debt['policy']['threshold_days'] }} ngày</td>
        <td class="collection-compact">{{ $debt['sale_label'] }}</td><td class="text-end collection-money">{{ $debt['data_available']?number_format($debt['sales'],0,',','.'):'—' }}</td><td class="text-end collection-money">{{ $debt['data_available']?number_format($debt['gifts'],0,',','.'):'—' }}</td><td class="text-end collection-money">@if($reportSource === 'sheet' && $debt['data_available'])<a href="{{ route('customer-debt.payments', $debt['customer_id'] ? ['customer_id'=>$debt['customer_id']] : ['customer_source_key'=>$debt['key']]) }}" title="Xem các khoản thu từ nhatkybanhang và 5 tab dòng tiền">{{ number_format($debt['payments'],0,',','.') }}</a>@else {{ $debt['data_available']?number_format($debt['payments'],0,',','.'):'—' }} @endif</td><td class="text-end collection-money fw-semibold {{ $debt['tracked_balance'] > 0 ? 'text-danger' : '' }}" data-tracked-balance="{{ $debt['tracked_balance'] ?? '' }}">{{ $debt['tracked_balance'] !== null ? number_format($debt['tracked_balance'], 0, ',', '.').' đ' : '—' }}</td>@if($hasPeriodFilter)<td class="text-end collection-money {{ ($debt['period_increase'] ?? 0)>0?'text-danger':'text-success' }}">{{ $debt['period_increase']!==null?number_format($debt['period_increase'],0,',','.').' đ':'—' }}</td>@endif<td class="text-end collection-days" title="Ngày mua: {{ $debt['last_purchase_date'] ?? 'Chưa có' }}">{{ $debt['days_without_purchase']!==null?$debt['days_without_purchase'].' ngày':'—' }}</td><td class="text-end collection-days" title="Ngày thanh toán: {{ $debt['last_payment_date'] ?? 'Chưa có' }}">{{ $debt['days_without_payment']!==null?$debt['days_without_payment'].' ngày':(!empty($debt['payment_date_unknown'])?'Chưa rõ ngày':'Chưa có') }}</td>

        <td class="collection-status">
            <div class="collection-status-items">
                @if(!$debt['data_available'])<span class="badge bg-light text-dark">Chưa có dữ liệu</span>@elseif($debt['balance']===0)<span class="badge bg-success">Đã cân đối</span>@elseif($debt['balance']<0)<span class="badge bg-info text-dark">Khách trả trước</span>@endif
                <span class="badge {{ in_array($debt['collection']['status'],['met','met_on_time'],true)?'bg-success':($debt['collection']['status']==='overdue'?'bg-danger':'bg-light text-dark') }}">{{ $debt['collection']['label'] }}</span>
            </div>
            @if($latest)
                <div class="text-muted">Nhắc {{ \Carbon\Carbon::parse($latest['record']->reminded_at)->format('d/m H:i') }} · Thu {{ number_format($latest['paid'],0,',','.') }} / {{ number_format($latest['target'],0,',','.') }} đ</div>
                @if($latest['follow_up_due'])<div class="text-danger">Đến lần nhắc tiếp</div>@endif
            @endif
            @if($isPeriodic)
                <div class="collection-payment-cycle">
                    @include('customer-debt.cycle-status', ['policy' => $debt['policy'], 'alerts' => $debt['alerts'], 'showCycleBadge' => false])
                </div>
            @endif
        </td>
        <td class="collection-warnings">
            <div class="collection-status-items">
                <span class="text-muted">{{ \App\Services\CustomerDebtPolicyService::PAYMENT_FORMS[\App\Services\CustomerDebtPolicyService::currentSettlementMethod($debt['policy'])] }}</span>
                @if($isPeriodic)<span class="badge bg-info text-dark">Định kỳ</span>@endif
                @include('customer-debt.threshold-alert', ['alert' => $debt['alerts']])
                @if(($debt['alerts']['overdue_days'] ?? 0)>0)<span class="badge bg-danger">Trễ {{ $debt['alerts']['overdue_days'] }} ngày</span>@endif
                @if($debt['recovery']['status'] !== 'normal')<span class="badge bg-warning text-dark">{{ $debt['recovery']['label'] }}</span>@endif
            </div>
        </td>
        <td class="collection-tools">
            <details class="collection-more">
                <summary class="btn btn-sm btn-light" aria-label="Thao tác cho {{ $debt['name'] }}">⋯</summary>
                <div>
                    @if($canManageReport && $debt['data_available'] && $debt['balance']>0)<button type="button" class="btn btn-sm btn-primary collection-remind" data-reminder-note="{{ $reminderNote }}" title="Ghi nhận đã nhắc nợ" data-key="{{ $debt['key'] }}" data-customer="{{ $debt['customer_id'] }}" data-name="{{ $debt['name'] }}" data-balance="{{ $debt['balance'] }}" data-request-id="{{ \Illuminate\Support\Str::uuid() }}" data-report-source="{{ $reportSource }}">Ghi nhận đã nhắc</button>@endif
                    @if($canManageReport)<button type="button" class="btn btn-sm btn-light collection-history" data-key="{{ $debt['key'] }}" data-customer="{{ $debt['customer_id'] }}" data-name="{{ $debt['name'] }}" data-report-source="{{ $reportSource }}">Lịch sử nhắc nợ</button>@endif
                    @if($canManageReport)<div class="collection-priority-menu"><span class="small text-muted">Ưu tiên theo dõi</span><form class="collection-priority" method="POST" action="{{ route('customer-debt.report.priority') }}" data-collection-priority aria-label="Ưu tiên theo dõi {{ $debt['name'] }}">@csrf<input type="hidden" name="report_source" value="{{ $reportSource }}"><input type="hidden" name="source_key" value="{{ $debt['key'] }}"><input type="hidden" name="customer_id" value="{{ $debt['customer_id'] }}"><input type="hidden" name="priority_version" value="{{ $debt['priority']['version'] }}">@for($star=1;$star<=5;$star++)<button type="submit" name="stars" value="{{ $star }}" class="collection-star {{ $star<=$debt['priority']['stars']?'is-active':'' }}" title="Ưu tiên {{ $star }} sao" aria-label="Ưu tiên {{ $star }} sao" aria-pressed="{{ $star===$debt['priority']['stars']?'true':'false' }}">★</button>@endfor @if($debt['priority']['stars']>0)<button type="submit" name="stars" value="0" class="collection-star-clear" title="Bỏ ưu tiên" aria-label="Bỏ ưu tiên">×</button>@endif<span class="collection-priority-error" role="status"></span></form></div>@endif
                    @if($debt['data_available'])
                        @if($canManageReport && $reportSource === 'sheet') @include('customer-debt.balance-button') @elseif($canManageReport)<a class="btn btn-sm btn-light" href="{{ accounting_route('customer-debts.show',$debt['customer_id']) }}">Cập nhật công nợ hệ thống</a>@endif
                        @if($canManageReport)<button type="button" class="btn btn-sm btn-light debt-recovery-button" data-key="{{ $debt['key'] }}" data-name="{{ $debt['name'] }}" data-status="{{ $debt['recovery']['status'] }}" data-note="{{ $debt['recovery']['note'] }}" data-version="{{ $debt['recovery']['version'] }}" data-customer="{{ $debt['customer_id'] }}" data-report-source="{{ $reportSource }}">Khả năng thu hồi</button>@endif
                        <a class="btn btn-sm btn-light" href="{{ $reportSource === 'system' ? accounting_route('customer-debts.show',$debt['customer_id']) : route('customer-debt.index',['tab'=>'all','customer'=>$debt['key'],'window'=>'all','recovery'=>'all']).'#debt-detail' }}">{{ $reportSource === 'sheet' ? 'Đối chiếu công nợ' : 'Chi tiết công nợ' }}</a>
                    @else<a class="btn btn-sm btn-light" href="{{ route('customer-debt.index',['tab'=>'all','search'=>$debt['name'],'recovery'=>'all']) }}">Kiểm tra nguồn / ghép khách</a>@endif
                    @if($canManageReport && ($debt['customer_id'] || ($reportSource === 'sheet' && $debt['key'] && empty($debt['manual_only']))))
                        <button type="button" class="btn btn-sm btn-light debt-policy-button"
                            data-policy-action="{{ $debt['customer_id'] ? route('customers.debt-policy.update', $debt['customer_id']) : route('customer-debt.policy') }}"
                            data-key="{{ $debt['key'] }}" data-name="{{ $debt['name'] }}"
                            @include('customer-debt.policy-cycle-values', ['policy' => $debt['policy']]) data-fixed="{{ $debt['policy']['fixed_debt'] }}" data-limit="{{ $debt['policy']['credit_limit'] }}"
                            data-threshold-days="{{ $debt['policy']['threshold_days'] }}" data-version="{{ $debt['policy']['edit_version'] }}">Sửa tiêu chí công nợ</button>
                        @if($debt['customer_id'] && $debt['policy']['staff_edit_locked'])
                            <form method="POST" action="{{ route('customers.debt-policy.unlock', $debt['customer_id']) }}">
                                @csrf
                                <input type="hidden" name="policy_version" value="{{ $debt['policy']['edit_version'] }}">
                                <input type="hidden" name="return_to_report" value="1">
                                <button type="submit" class="btn btn-sm btn-light w-100">Mở khóa cho sale sửa 1 lần</button>
                            </form>
                        @endif
                    @endif
                    @if($debt['customer_id'])<a class="btn btn-sm btn-light" href="{{ route('customers.show',$debt['customer_id']) }}">Hồ sơ khách</a>@endif
                </div>
            </details>
        </td></tr>
        @empty<tr><td colspan="{{ $hasPeriodFilter ? 18 : 17 }}" class="text-center text-muted py-4">Không có khách phù hợp với bộ lọc.</td></tr>@endforelse
        </tbody></table></div>
        <div class="card-body collection-pagination">
            {{ $rows->links() }}
            <form method="GET">
                @foreach(request()->except(['page', 'per_page', 'sort_order']) as $key => $value)
                    @if(is_scalar($value))
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endif
                @endforeach
                @foreach(request('sort_order', []) as $column => $direction)
                    <input type="hidden" name="sort_order[{{ $column }}]" value="{{ $direction }}">
                @endforeach
                <select class="form-select form-select-sm" name="per_page" aria-label="Khách mỗi trang" onchange="this.form.submit()">
                    @foreach([20, 30, 50, 100, 200, 300] as $size)
                        <option value="{{ $size }}" @selected((int) request('per_page', 30) === $size)>{{ $size }} khách/trang</option>
                    @endforeach
                </select>
            </form>
        </div>
    </div>
    <details class="small text-muted mt-2"><summary>Cách đọc báo cáo</summary><p class="mt-2">Mỗi khách hệ thống hiển thị một dòng, gộp các mã nguồn đã ghép. Doanh thu, thanh toán và công nợ là tổng lịch sử nguồn; bộ lọc ngày và cột “Chưa mua” luôn dùng cùng nguồn đang chọn, không giới hạn số dư theo kỳ. Google Sheet dùng chung bản cập nhật với trang Thanh toán, lấy cột Thanh toán của nhatkybanhang và các khoản Thu – TTBH tại 5 tab dòng tiền; nguồn gồm {{ implode(', ', \App\Services\CustomerDebtSheetService::SETTLEMENT_TABS) }} theo khách đã ghép; khoản chưa xác định khách chỉ xuất hiện ở trang Thanh toán, chưa trừ công nợ. Bấm số tiền Thanh toán để đối chiếu từng khoản. Tổng trên báo cáo theo danh sách khách đang lọc; bộ lọc ngày chọn phạm vi khách có mua hàng khi chọn “Có mua hàng”; doanh thu và thanh toán trong phần Phát sinh trong kỳ chỉ cộng giao dịch có ngày trong khoảng thống kê. Cột Công nợ là số dư toàn lịch sử. Đơn hệ thống chỉ ghi nhận đơn đã đối soát xác nhận; doanh thu là giá trị được ghi nhận sau trả hàng / chi phí theo kế toán, thanh toán gồm phiếu đã duyệt và số đã thu trên đơn / đối soát theo số lớn nhất để tránh cộng trùng. Ngày mua hệ thống theo ngày giao, thiếu thì dùng ngày tạo; số đã thu tổng hợp thiếu phiếu không tự coi là khoản thu mới sau nhắc. Công nợ = doanh thu − tặng − thanh toán + điều chỉnh. Ngày chưa mua / chưa thanh toán tính từ giao dịch gần nhất; chưa có thanh toán hiển thị “Chưa có”.</p><p>Thanh toán được đối chiếu với bản dữ liệu tại lần nhắc, mỗi khoản chỉ ghi nhận cho một lần nhắc. Khoản Sheet cùng ngày nhắc, dòng thu bị sửa hoặc khoản thu hệ thống có số tổng hợp thiếu phiếu cần admin đối chiếu trong lịch sử. “Đạt” khi thu đủ mục tiêu; ngày hẹn dùng để phân biệt đúng hẹn / trễ hẹn. Đây là kết quả đối chiếu thanh toán, không khẳng định việc nhắc là nguyên nhân thanh toán. Bấm cập nhật Sheet để đánh giá với dữ liệu mới nhất.</p></details>
    @if($reportSource === 'sheet')
        @include('customer-debt.balance-adjustment-dialog')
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
