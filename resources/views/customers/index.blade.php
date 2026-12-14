@extends('layouts.app')

@push('styles')
<style>
.cust-page { padding: 28px 0 52px; }
.cust-header {
    background: linear-gradient(135deg, #1e3a5f 0%, #2c5282 60%, #3a6ea5 100%);
    border-radius: 9px;
    color: #fff;
    padding: 24px 28px;
    margin-bottom: 22px;
    position: relative;
    overflow: hidden;
    box-shadow: 0 8px 28px rgba(30,58,95,.18);
}
.cust-header::after {
    content: '';
    position: absolute;
    width: 180px; height: 180px;
    right: -50px; top: -50px;
    border-radius: 50%;
    background: rgba(255,255,255,.07);
}
.cust-stat {
    background: rgba(255,255,255,.1);
    border: 1px solid rgba(255,255,255,.12);
    border-radius: 9px;
    padding: 14px 20px;
    backdrop-filter: blur(4px);
}
.cust-stat-label { font-size: .72rem; letter-spacing: .08em; text-transform: uppercase; color: rgba(255,255,255,.65); margin-bottom: 4px; }
.cust-stat-value { font-size: 1.5rem; font-weight: 800; line-height: 1; }
.cust-panel {
    background: #fff;
    border: 1px solid rgba(15,23,42,.08);
    border-radius: 9px;
    box-shadow: 0 4px 18px rgba(15,23,42,.06);
    margin-bottom: 18px;
}
.cust-filter-bar { padding: 10px 16px; border-bottom: 1px solid #eef2f7; }
.cust-filter-bar .form-control,
.cust-filter-bar .form-select {
    height: 34px;
    border-radius: 7px;
    border-color: #d8deea;
    font-size: .875rem;
}
.cust-filter-bar .btn { min-height: 34px; border-radius: 7px; font-size: .875rem; }
.cust-actions-bar { padding: 10px 16px; border-bottom: 1px solid #eef2f7; background: #f8fafc; border-radius: 9px 9px 0 0; }
.cust-action-group { position: relative; }
.cust-action-group > summary { list-style: none; }
.cust-action-group > summary::-webkit-details-marker { display: none; }
.cust-action-group > summary::after { content: '▾'; margin-left: .35rem; }
.cust-action-group[open] > summary::after { content: '▴'; }
.cust-action-menu {
    position: absolute;
    z-index: 5;
    inset-inline-start: 0;
    top: calc(100% + .4rem);
    width: max-content;
    max-width: min(32rem, calc(100vw - 2rem));
    padding: .75rem;
    background: white;
    border: 1px solid #d8deea;
    border-radius: 8px;
    box-shadow: 0 8px 24px rgba(15,23,42,.12);
}
@media (max-width: 991.98px) {
    .cust-actions-bar { position: relative; }
    .cust-action-group { position: static; }
    .cust-action-menu { inset-inline-start: .5rem; top: calc(100% + .25rem); }
}
.cust-list { min-width: 0; max-width: 100%; container: customer-list / inline-size; }
.cust-table { width: 100%; table-layout: fixed; margin: 0; }
.cust-col-select { width: 2.5rem; }
.cust-col-revenue { width: 9rem; }
.cust-col-product { width: 17%; }
.cust-col-unit { width: 3.5rem; }
.cust-col-volume { width: 6rem; }
.cust-col-date { width: 8rem; }
.cust-col-actions { width: 9.5rem; }
.cust-select-caption { display: none; }
.cust-revenue, .cust-volume { text-align: right; }
.cust-identity, .cust-metric { overflow-wrap: anywhere; }
.cust-row-details summary { cursor: pointer; width: fit-content; }
.cust-row-detail-panel { margin-top: .4rem; padding: .65rem; background: #f4f7fb; border-radius: 6px; }
.cust-actions { white-space: normal; }
@container customer-list (max-width: 880px) {
    .cust-table, .cust-table thead, .cust-table tbody { display: block; }
    .cust-table thead tr { display: block; }
    .cust-table thead th:not(.cust-select), .cust-table colgroup { display: none; }
    .cust-table thead .cust-select, .cust-select-caption { display: block; }
    .cust-table tbody tr {
        display: grid;
        grid-template-columns: auto repeat(3, minmax(0, 1fr));
        border-bottom: 1px solid #e2e8f0;
        padding: .55rem;
    }
    .cust-table tbody tr > td { padding: .35rem .4rem; border: 0; box-shadow: none; min-width: 0; }
    .cust-table tbody .cust-select { grid-column: 1; }
    .cust-identity, .cust-actions { grid-column: 2 / -1; }
    .cust-table tbody .cust-revenue, .cust-table tbody .cust-unit { grid-column: 2; }
    .cust-product { grid-column: 3 / -1; }
    .cust-metric { text-align: left; }
    .cust-metric::before { content: attr(data-label); display: block; color: #64748b; font-size: .72rem; font-weight: 600; }
    .cust-empty-cell { grid-column: 1 / -1; }
}

.cust-table thead th {
    background: #f1f5fb;
    font-size: .75rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .06em;
    color: #64748b;
    border-bottom: 2px solid #e2e8f0;
    padding: 9px 10px;
}
.cust-table tbody td { padding: 9px 10px; vertical-align: middle; font-size: .875rem; border-color: #eef2f7; }
.cust-table tbody tr:hover { background: #f8faff; }
.cust-name { font-weight: 600; color: #1e293b; }
.cust-dob { font-size: .75rem; color: #94a3b8; margin-top: 2px; }
.cust-phone { font-weight: 500; color: #334155; }
.cust-email { color: #475569; font-size: .8rem; }
.cust-meta-title { font-size: .78rem; font-weight: 700; color: #0f172a; }
.cust-meta-sub { font-size: .73rem; color: #64748b; }
.badge-free { background: #fff3cd; color: #92400e; border: 1px solid #fcd34d; font-size: .72rem; font-weight: 700; padding: 3px 8px; border-radius: 5px; }
.badge-employee { background: #e0f2fe; color: #0c4a6e; border: 1px solid #7dd3fc; font-size: .72rem; font-weight: 700; padding: 3px 8px; border-radius: 5px; }
.sale-name { font-weight: 600; color: #1e40af; }
.sale-prev { font-size: .72rem; color: #94a3b8; }
.expires-date { font-size: .8rem; color: #374151; }
.expires-note { font-size: .7rem; color: #94a3b8; }
.assign-form select { height: 32px; font-size: .8rem; border-radius: 6px; border-color: #d8deea; min-width: 160px; }
.assign-form .btn-assign { height: 32px; font-size: .78rem; padding: 0 10px; border-radius: 6px; white-space: nowrap; }
.cust-actions .btn { font-size: .75rem; padding: 4px 9px; border-radius: 5px; }
.cust-pin-btn {
    width: 32px;
    height: 32px;
    padding: 0;
    border-radius: 8px;
}
.cust-pin-btn.is-pinned {
    background: #f59e0b;
    border-color: #f59e0b;
    color: #fff;
}
.cust-sort-input {
    width: 72px;
    height: 32px;
    border-radius: 8px;
    font-size: .8rem;
}
.cust-empty { padding: 52px 0; text-align: center; color: #94a3b8; }
.cust-empty i { font-size: 2.8rem; margin-bottom: 12px; opacity: .4; }
.cust-pagination { padding: 16px 20px; border-top: 1px solid #eef2f7; }
.row-check { width: 15px; height: 15px; cursor: pointer; }
</style>
@endpush

@section('content')
@php
    $isAdmin = auth()->user()?->isAdmin();
    $totalCount = $customers->total();
    $freeCount  = $customers->getCollection()->filter(fn($c) => $c->isFree())->count();
@endphp

<div class="container-fluid cust-page">

    {{-- Header --}}
    <div class="cust-header mb-3">
        <div class="d-flex align-items-start justify-content-between flex-wrap gap-3">
            <div>
                <h4 class="fw-bold mb-1" style="letter-spacing:-.01em;">{{ __('customers.index.title') }}</h4>
                <div style="font-size:.85rem;color:rgba(255,255,255,.7);">Quản lý danh sách khách hàng &amp; phân công sale</div>
            </div>
            <div class="d-flex gap-3 flex-wrap">
                <div class="cust-stat">
                    <div class="cust-stat-label">Tổng khách</div>
                    <div class="cust-stat-value">{{ number_format($totalCount) }}</div>
                </div>
                @if($isAdmin)
                <div class="cust-stat">
                    <div class="cust-stat-label">Tự do (trang này)</div>
                    <div class="cust-stat-value">{{ $freeCount }}</div>
                </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Flash --}}
    @if(session('success'))
        <div class="alert alert-success border-0 rounded-3 mb-3 py-2 px-3" style="font-size:.875rem;">
            <i class="ph ph-check-circle me-1"></i>{{ session('success') }}
        </div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger border-0 rounded-3 mb-3 py-2 px-3" style="font-size:.875rem;">
            <i class="ph ph-warning-circle me-1"></i>{{ $errors->first() }}
        </div>
    @endif

    <div class="cust-panel">

        <div class="cust-actions-bar d-flex flex-wrap gap-2 align-items-center">
            @if(auth()->user()?->isAdmin())
                <a href="{{ route('admin.customer-print-templates.edit') }}" class="btn btn-sm btn-outline-primary">
                    <i class="ph ph-printer me-1" aria-hidden="true"></i>Mẫu in khách hàng
                </a>
            @endif
            <details class="cust-action-group" name="customer-actions">
                <summary class="btn btn-sm btn-outline-primary">
                    <i class="ph ph-upload-simple me-1" aria-hidden="true"></i>Nhập dữ liệu
                </summary>
                <div class="cust-action-menu d-flex flex-column align-items-start gap-2">
                    @can('import', \App\Models\Customer::class)<a href="{{ route('customers.sheet-import.index') }}" class="btn btn-sm btn-primary text-nowrap">Import / Đồng bộ Google Sheet</a>@endcan
                    <a href="{{ route('customers.import.form') }}" class="btn btn-sm btn-outline-primary text-nowrap">
                        <i class="ph ph-table me-1"></i>Import văn bản
                    </a>

                    <form action="{{ route('customers.import') }}" method="POST" enctype="multipart/form-data" class="d-flex flex-wrap align-items-center gap-2">
                        @csrf
                        <input type="file" name="file" accept=".xlsx,.xls" class="form-control form-control-sm" style="max-width:210px;" required>
                        <button class="btn btn-sm btn-outline-warning text-nowrap">
                            <i class="ph ph-upload me-1"></i>{{ __('customers.index.import_excel') }}
                        </button>
                    </form>
                </div>
            </details>

            <details class="cust-action-group" name="customer-actions">
                <summary class="btn btn-sm btn-outline-secondary">
                    <i class="ph ph-list-checks me-1" aria-hidden="true"></i>Thao tác hàng loạt
                </summary>
                <div class="cust-action-menu d-grid gap-3">
                    <div class="d-flex flex-wrap gap-2">
                        <form id="bulkDeleteForm" action="{{ route('customers.bulkDelete') }}" method="POST" class="d-inline-flex">
                            @csrf
                            <input type="hidden" name="ids" id="bulkDeleteIds">
                            <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('{{ __('customers.index.bulk_delete_confirm') }}')">
                                <i class="ph ph-trash me-1"></i>{{ __('customers.index.bulk_delete') }}
                            </button>
                        </form>

                        @if($isAdmin)
                        <form id="bulkMarkEmployeeForm" action="{{ route('customers.bulkMarkEmployee') }}" method="POST" class="d-inline-flex">
                            @csrf
                            <input type="hidden" name="ids" id="bulkMarkEmployeeIds">
                            <input type="hidden" name="q" value="{{ request('q') }}">
                            <input type="hidden" name="type_id" value="{{ request('type_id') }}">
                            <input type="hidden" name="assigned_to" value="{{ request('assigned_to') }}">
                            <input type="hidden" name="user_id" value="{{ request('user_id') }}">
                            <input type="hidden" name="ownership_status" value="{{ request('ownership_status') }}">
                            <input type="hidden" name="order_status" value="{{ request('order_status') }}">
                            <input type="hidden" name="order_from" value="{{ request('order_from') }}">
                            <input type="hidden" name="order_to" value="{{ request('order_to') }}">
                            <input type="hidden" name="per_page" value="{{ request('per_page', 15) }}">
                            <input type="hidden" name="is_employee" value="{{ request('is_employee') }}">
                            <input type="hidden" name="page" value="{{ request('page', 1) }}">
                            <button type="submit" class="btn btn-sm btn-outline-primary" onclick="return confirm('{{ __('customers.index.bulk_mark_employee_confirm') }}')">
                                <i class="ph ph-identification-card me-1"></i>{{ __('customers.index.bulk_mark_employee') }}
                            </button>
                        </form>

                        @if(request()->boolean('is_employee'))
                        <form id="bulkUnmarkEmployeeForm" action="{{ route('customers.bulkUnmarkEmployee') }}" method="POST" class="d-inline-flex">
                            @csrf
                            <input type="hidden" name="ids" id="bulkUnmarkEmployeeIds">
                            <input type="hidden" name="q" value="{{ request('q') }}">
                            <input type="hidden" name="type_id" value="{{ request('type_id') }}">
                            <input type="hidden" name="assigned_to" value="{{ request('assigned_to') }}">
                            <input type="hidden" name="user_id" value="{{ request('user_id') }}">
                            <input type="hidden" name="ownership_status" value="{{ request('ownership_status') }}">
                            <input type="hidden" name="order_status" value="{{ request('order_status') }}">
                            <input type="hidden" name="order_from" value="{{ request('order_from') }}">
                            <input type="hidden" name="order_to" value="{{ request('order_to') }}">
                            <input type="hidden" name="per_page" value="{{ request('per_page', 15) }}">
                            <input type="hidden" name="is_employee" value="1">
                            <input type="hidden" name="page" value="{{ request('page', 1) }}">
                            <button type="submit" class="btn btn-sm btn-outline-secondary" onclick="return confirm('{{ __('customers.index.bulk_unmark_employee_confirm') }}')">
                                <i class="ph ph-identification-card-slash me-1"></i>{{ __('customers.index.bulk_unmark_employee') }}
                            </button>
                        </form>
                        @endif
                        @endif
                    </div>
                    @if($isAdmin)
                    <form id="bulkPrintClassificationForm" action="{{ route('customers.bulk-print-classification') }}" method="POST"
                          class="d-flex flex-wrap align-items-end gap-2">
                        @csrf
                        <div>
                            <label class="form-label small mb-1" for="bulk-customer-kind">Loại khách hàng</label>
                            <select id="bulk-customer-kind" name="document_customer_kind" class="form-select form-select-sm" required>
                                <option value="">Chọn loại khách hàng</option>
                                @foreach(\App\Services\CustomerPrintTemplates::CUSTOMER_KINDS as $key => $label)
                                    <option value="{{ $key }}" @selected(old('document_customer_kind') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="form-label small mb-1" for="bulk-customer-print-template">Mẫu in</label>
                            <select id="bulk-customer-print-template" name="print_template_override" class="form-select form-select-sm">
                                @foreach(\App\Services\CustomerPrintTemplates::TEMPLATES as $key => $label)
                                    <option value="{{ $key }}" @selected(old('print_template_override', \App\Services\CustomerPrintTemplates::DEFAULT_TEMPLATE) === $key)>{{ $label }}</option>
                                @endforeach
                                <option value="" @selected(old('print_template_override', \App\Services\CustomerPrintTemplates::DEFAULT_TEMPLATE) === null)>Theo cấu hình của nhóm</option>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary">Cập nhật loại và mẫu in</button>
                    </form>

                    <form id="bulkAssignSaleForm" action="{{ route('customers.bulkAssignSale') }}" method="POST" class="d-flex flex-wrap align-items-center gap-2">
                        @csrf
                        <input type="hidden" name="ids" id="bulkAssignSaleIds">
                        <select name="assigned_to" class="form-select form-select-sm" style="max-width:220px;" required>
                            <option value="">-- Chọn sale để gán --</option>
                            @foreach($users as $u)
                                <option value="{{ $u->id }}">{{ $u->name }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="btn btn-sm btn-primary">Gán sale cho khách đã chọn</button>
                    </form>

                    <form id="bulkCommissionForm" action="{{ route('customers.bulkUpdateCommission') }}" method="POST" class="d-flex flex-wrap align-items-center gap-2">
                        @csrf
                        <input type="hidden" name="ids" id="bulkCommissionIds">
                        <div class="input-group input-group-sm" style="max-width:210px;">
                            <span class="input-group-text"><i class="ph ph-percent"></i></span>
                            <input type="number" name="commission_percent" class="form-control" min="0" max="100" step="0.01" placeholder="% hoa hồng sale" required>
                            <span class="input-group-text">%</span>
                        </div>
                        <div class="form-check mb-0">
                            <input type="hidden" name="recalculate_existing" value="0">
                            <input class="form-check-input" type="checkbox" name="recalculate_existing" value="1" id="bulkCommissionRecalculate">
                            <label class="form-check-label small" for="bulkCommissionRecalculate">Tính lại đơn đã có hoa hồng</label>
                        </div>
                        <button type="submit" class="btn btn-sm btn-success">
                            <i class="ph ph-coins me-1"></i>Gán % hoa hồng cho khách đã chọn
                        </button>
                    </form>
                    @endif
                </div>
            </details>

            @if($isAdmin || auth()->user()->hasPermission('customers.export'))
                <details class="cust-action-group" name="customer-actions">
                    <summary class="btn btn-sm btn-outline-info">
                        <i class="ph ph-download-simple me-1" aria-hidden="true"></i>Xuất Excel
                    </summary>
                    <section id="customer-export-selection" class="cust-action-menu"
                        data-export-key="customer-export-{{ auth()->id() }}"
                        data-export-choices="{{ route('customers.export', request()->only(['q', 'type_id', 'assigned_to', 'user_id', 'ownership_status', 'order_status', 'order_from', 'order_to', 'is_employee']) + ['export_choices' => 1]) }}">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <button type="button" class="btn btn-sm btn-outline-primary" data-export-add>Thêm khách đã chọn</button>
                            <button type="button" class="btn btn-sm btn-outline-primary" data-export-all>Chọn tất cả theo bộ lọc</button>
                            <details>
                                <summary class="small" data-export-count aria-live="polite">0 khách trong danh sách xuất</summary>
                                <ul class="list-group mt-2 overflow-auto" style="max-height:15rem" data-export-list></ul>
                            </details>
                            <form method="POST" action="{{ route('customers.export') }}" data-export-form>
                                @csrf
                                <input type="hidden" name="selection">
                                <button type="submit" class="btn btn-sm btn-outline-info" disabled>Xuất Excel</button>
                            </form>
                            <button type="button" class="btn btn-sm btn-link" data-export-clear disabled>Bỏ chọn tất cả</button>
                        </div>
                        <div class="small text-muted mt-2" data-export-status role="status">Tích khách trong bảng rồi bấm Thêm khách đã chọn.</div>
                    </section>
                </details>
            @endif

            @can('import', \App\Models\Customer::class)
                <a href="{{ route('customers.sheet-import.index', ['status' => 'pending_link']) }}" class="btn btn-sm btn-outline-primary">
                    <i class="ph ph-link me-1" aria-hidden="true"></i>Khách Google Sheet chờ ghép
                </a>
            @endcan

            <a href="{{ route('customers.create') }}" class="btn btn-sm btn-success ms-auto text-nowrap">
                <i class="ph ph-plus me-1"></i>{{ __('customers.index.add') }}
            </a>
        </div>

        {{-- Filter bar --}}
        <div class="cust-filter-bar">
            <form class="row g-2 align-items-center" method="GET" action="{{ route('customers.index') }}">
                <div class="col-auto">
                    <input type="text" name="q" value="{{ request('q') }}" class="form-control"
                        placeholder="{{ __('customers.index.search_placeholder') }}" style="min-width:200px;">
                </div>
                <div class="col-auto">
                    <select name="type_id" class="form-select">
                        <option value="">{{ __('customers.index.all_types') }}</option>
                        @foreach($types as $t)
                            <option value="{{ $t->id }}" {{ (string)$t->id === request('type_id') ? 'selected' : '' }}>
                                {{ $t->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                @if($users)
                <div class="col-auto">
                    <select name="assigned_to" class="form-select" onchange="this.form.submit()">
                        <option value="">{{ __('customers.index.all_staff') }}</option>
                        @foreach($users as $u)
                            <option value="{{ $u->id }}" {{ (string)$u->id === request('assigned_to') ? 'selected' : '' }}>
                                {{ $u->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                @endif
                @if($isAdmin && $creatorUsers)
                <div class="col-auto">
                    <select name="user_id" class="form-select" onchange="this.form.submit()">
                        <option value="">Người tạo (tất cả)</option>
                        @foreach($creatorUsers as $creator)
                            <option value="{{ $creator->id }}" {{ (string)$creator->id === request('user_id') ? 'selected' : '' }}>
                                {{ $creator->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                @endif
                @if($isAdmin)
                <div class="col-auto">
                    <select name="ownership_status" class="form-select" onchange="this.form.submit()">
                        <option value="">Tất cả trạng thái</option>
                        <option value="managed" {{ request('ownership_status') === 'managed' ? 'selected' : '' }}>Đang thuộc sale</option>
                        <option value="free"    {{ request('ownership_status') === 'free'    ? 'selected' : '' }}>Khách tự do</option>
                    </select>
                </div>
                @endif
                <div class="col-auto">
                    <select name="order_status" class="form-select" aria-label="Lọc theo đơn hàng">
                        <option value="">Tất cả khách theo đơn</option>
                        <option value="has_orders" @selected(request('order_status') === 'has_orders')>Có đơn</option>
                        <option value="no_orders" @selected(request('order_status') === 'no_orders')>Chưa có đơn</option>
                    </select>
                </div>
                <div class="col-auto d-flex flex-wrap gap-2">
                    <label class="d-flex align-items-center gap-1 small">
                        <span class="text-nowrap">Từ ngày đơn</span>
                        <input type="date" name="order_from" value="{{ old('order_from', request('order_from')) }}" class="form-control">
                    </label>
                    <label class="d-flex align-items-center gap-1 small">
                        <span class="text-nowrap">Đến ngày đơn</span>
                        <input type="date" name="order_to" value="{{ old('order_to', request('order_to')) }}" class="form-control">
                    </label>
                </div>
                <div class="col-auto">
                    <select name="per_page" class="form-select" onchange="this.form.submit()">
                        @foreach([10,15,25,50,100] as $pp)
                            <option value="{{ $pp }}" {{ request('per_page',15)==$pp ? 'selected' : '' }}>
                                {{ $pp }} {{ __('customers.index.per_page_suffix') }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-auto d-flex gap-2">
                    <button class="btn btn-primary">
                        <i class="ph ph-funnel me-1"></i>{{ __('common.actions.filter') }}
                    </button>
                    <a href="{{ route('customers.index') }}" class="btn btn-outline-secondary">
                        <i class="ph ph-arrow-counter-clockwise me-1"></i>{{ __('common.actions.reset') }}
                    </a>
                    <a href="{{ route('customers.index', array_merge(request()->except(['page', 'is_employee']), ['is_employee' => 1])) }}"
                        class="btn {{ request()->boolean('is_employee') ? 'btn-info' : 'btn-outline-info' }}">
                        <i class="ph ph-identification-card me-1"></i>{{ __('customers.index.employee_button') }}
                    </a>
                </div>
            </form>
        </div>

        <div class="cust-list">
            <table class="table cust-table mb-0" role="table">
                <colgroup>
                    <col class="cust-col-select">
                    <col>
                    <col class="cust-col-revenue">
                    <col class="cust-col-product">
                    <col class="cust-col-unit">
                    <col class="cust-col-volume">
                    <col class="cust-col-date">
                    <col class="cust-col-actions">
                </colgroup>
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" class="cust-select"><label class="d-inline-flex gap-2 align-items-center"><input type="checkbox" id="checkAll" class="row-check" aria-label="Chọn tất cả khách trên trang này"><span class="cust-select-caption">Chọn cả trang</span></label></th>
                        <th scope="col">Khách hàng</th>
                        <th scope="col" class="text-end" title="Tổng giá trị đơn đã giao hoặc hoàn tất">Doanh thu</th>
                        <th scope="col" title="Sản phẩm có số lượng đặt cao nhất trong các đơn đã giao hoặc hoàn tất">Sản phẩm</th>
                        <th scope="col">ĐVT</th>
                        <th scope="col" class="text-end" title="Sản lượng theo đơn">Sản lượng</th>
                        <th scope="col">Đơn gần nhất</th>
                        <th scope="col">Thao tác</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @forelse($customers as $customer)
                    @php
                        $canViewCustomer = auth()->user()->can('view', $customer);
                        $defaultAddr = $customer->addresses->firstWhere('is_default', 1) ?? $customer->addresses->first();
                    @endphp
                    <tr role="row">
                        <td class="cust-select"><input type="checkbox" class="row-check" value="{{ $customer->id }}" data-customer-name="{{ $customer->name }}" aria-label="Chọn {{ $customer->name }}"></td>
                        <td class="cust-identity">
                            <div class="cust-name">
                                @if($canViewCustomer)
                                    <a href="{{ route('customers.show', $customer) }}">{{ $customer->name }}</a>
                                @else
                                    {{ $customer->name }}
                                @endif
                                <span class="text-muted fw-normal small">#{{ $customer->id }}</span>
                            </div>
                            @if(auth()->user()?->isAdmin())
                                <div class="small text-muted">{{ \App\Services\CustomerPrintTemplates::CUSTOMER_KINDS[$customer->document_customer_kind ?? 'other'] ?? 'Khác' }}</div>
                            @endif
                            @if($customer->is_employee)
                                <div class="mt-1"><span class="badge-employee">{{ __('customers.index.employee_badge') }}</span></div>
                            @endif
                            @if($customer->dob)
                                <div class="cust-dob">
                                    {{ $customer->dob->format('d/m/Y') }} &bull; {{ $customer->dob->age }} tuổi
                                </div>
                            @endif
                            <div class="cust-dob mt-1" style="font-size:.78rem;color:#64748b;">
                                {{ $defaultAddr?->note ?: 'Chưa có địa chỉ mặc định' }}
                            </div>
                            @if($customer->phone)<div class="cust-phone mt-1">{{ $customer->phone }}</div>@endif
                            @if($customer->email)<div class="cust-email">{{ $customer->email }}</div>@endif
                            <details class="cust-row-details mt-1">
                                <summary class="small text-primary">Hồ sơ &amp; phân công</summary>
                                <div class="cust-row-detail-panel d-grid gap-2">
                                    <div class="small text-muted">Ưu tiên</div>
                                    <div class="d-flex align-items-center gap-2">
                                        <button type="button"
                                            class="btn btn-sm btn-outline-warning cust-pin-btn js-customer-pin {{ $customer->is_pinned ? 'is-pinned' : '' }}"
                                            data-url="{{ route('customers.sort-settings', $customer) }}"
                                            data-pinned="{{ $customer->is_pinned ? '1' : '0' }}"
                                            title="{{ $customer->is_pinned ? 'Bỏ ghim khách hàng' : 'Ghim khách hàng' }}">
                                            <i class="ph {{ $customer->is_pinned ? 'ph-star-fill' : 'ph-star' }}"></i>
                                        </button>
                                        <input type="number"
                                            class="form-control form-control-sm cust-sort-input js-customer-sort-order"
                                            data-url="{{ route('customers.sort-settings', $customer) }}"
                                            min="0"
                                            max="999999"
                                            value="{{ (int) ($customer->sort_order ?? 0) }}"
                                            title="Thứ tự nhỏ hơn sẽ lên trước">
                                    </div>
                                    <div>
                                        <div class="cust-meta-sub">Mã cũ
                                        @if($customer->legacy_code)
                                            <span class="badge rounded-pill" style="background:#f0fdf4;color:#166534;font-size:.72rem;font-weight:600;">
                                                {{ $customer->legacy_code }}
                                            </span>
                                        @else
                                            <span class="text-muted" style="font-size:.78rem;">—</span>
                                        @endif
                                        </div>
                                        <div class="cust-meta-sub mt-1">Người tạo: {{ optional($customer->user)->name ?? '—' }}</div>
                                        <div class="cust-meta-sub">Ngày tạo: {{ optional($customer->created_at)?->format('d/m/Y H:i') ?? '—' }}</div>
                                    </div>

                                    <div>
                                        <div class="cust-meta-title">
                                            @if($customer->is_employee)
                                                Không áp dụng cho khách Nhân viên
                                            @elseif($customer->isFree())
                                                <span class="text-muted fst-italic" style="font-size:.8rem;">Khách tự do</span>
                                            @else
                                                Sale: <span class="sale-name">{{ optional($customer->assignedTo)->name ?? '—' }}</span>
                                            @endif
                                        </div>
                                        <div class="mt-1">
                                            @if($customer->is_employee)
                                                <span class="text-muted" style="font-size:.78rem;">Không áp dụng hạn giữ</span>
                                            @elseif($customer->isFree())
                                                <span class="badge-free" style="font-size:.7rem;">Có thể gán</span>
                                                @if($customer->assignedTo)
                                                    <div class="sale-prev">Sale gần nhất: {{ $customer->assignedTo->name }}</div>
                                                @endif
                                            @elseif(($expiresAt = $customer->assignmentExpiresAt()))
                                                <div class="expires-date">Hạn: {{ $expiresAt->format('d/m/Y H:i') }}</div>
                                                <div class="expires-note">Chu kỳ {{ $customerFreeDays }} ngày</div>
                                            @else
                                                <span class="text-muted" style="font-size:.78rem;">Không giới hạn</span>
                                            @endif
                                        </div>
                                    </div>

                                    @if($isAdmin)
                                    <div class="small">Hoa hồng Sale
                                        <span class="badge {{ (float)$customer->commission_percent > 0 ? 'bg-success' : 'bg-secondary' }}">
                                            {{ number_format((float)$customer->commission_percent, 2, ',', '.') }}%
                                        </span>
                                    </div>
                                    <div>
                                        @if($customer->is_employee)
                                            <span class="text-muted" style="font-size:.78rem;">Không áp dụng</span>
                                        @elseif($customer->isFree())
                                            <form action="{{ route('customers.assign-sale', $customer) }}" method="POST" class="assign-form d-flex flex-wrap gap-2 align-items-center">
                                                @csrf
                                                <input type="hidden" name="q"               value="{{ request('q') }}">
                                                <input type="hidden" name="type_id"         value="{{ request('type_id') }}">
                                                <input type="hidden" name="assigned_to"     value="{{ request('assigned_to') }}">
                                                <input type="hidden" name="user_id"         value="{{ request('user_id') }}">
                                                <input type="hidden" name="ownership_status" value="{{ request('ownership_status') }}">
                                                <input type="hidden" name="order_status" value="{{ request('order_status') }}">
                                                <input type="hidden" name="order_from" value="{{ request('order_from') }}">
                                                <input type="hidden" name="order_to" value="{{ request('order_to') }}">
                                                <input type="hidden" name="per_page"        value="{{ request('per_page', 15) }}">
                                                <input type="hidden" name="is_employee"     value="{{ request('is_employee') }}">
                                                <input type="hidden" name="page"            value="{{ request('page', 1) }}">
                                                <select name="assigned_to" class="form-select form-select-sm">
                                                    <option value="">— Tự do —</option>
                                                    @foreach($users as $u)
                                                        <option value="{{ $u->id }}">{{ $u->name }}</option>
                                                    @endforeach
                                                </select>
                                                <button type="submit" class="btn btn-sm btn-primary btn-assign">Lưu</button>
                                            </form>
                                        @else
                                            <span class="text-muted" style="font-size:.78rem;">Chưa tới hạn tự do</span>
                                        @endif
                                    </div>
                                    @endif
                                </div>
                            </details>
                        </td>

                        <td class="cust-metric cust-revenue" data-label="Doanh thu">{{ number_format($customer->sales_revenue ?? 0, 0, ',', '.') }} đ</td>
                        @php
                            $product = $topProducts->get($customer->id);
                            $unit = $product ? \App\Enums\ProductUnit::tryFrom((string) $product->unit) : null;
                        @endphp
                        <td class="cust-metric cust-product fw-semibold" data-label="Sản phẩm">{{ $product?->name ?? '—' }}</td>
                        <td class="cust-metric cust-unit" data-label="ĐVT">{{ $unit?->label() ?? ($product?->unit ?: '—') }}</td>
                        <td class="cust-metric cust-volume" data-label="Sản lượng">
                            @if($product)
                                {{ rtrim(rtrim(number_format($product->ordered_volume, 3, ',', '.'), '0'), ',') }}
                            @else
                                —
                            @endif
                        </td>
                        <td class="cust-metric" data-label="Đơn gần nhất">{{ $customer->latestValidCustomerOrder?->created_at?->format('d/m/Y') ?? '—' }}</td>

                        <td class="cust-actions">
                            <div class="d-flex flex-wrap gap-1">
                                <a href="{{ route('customers.edit', $customer) }}" class="btn btn-sm btn-outline-warning" title="Sửa" aria-label="Sửa {{ $customer->name }}">
                                    <i class="ph ph-pencil"></i>
                                </a>
                                <a href="{{ route('customers.addresses.index', $customer->id) }}" class="btn btn-sm btn-outline-info" title="Địa chỉ" aria-label="Địa chỉ của {{ $customer->name }}">
                                    <i class="ph ph-map-pin"></i>
                                </a>
                                @if($canViewCustomer)
                                    <a href="{{ route('customers.show', $customer) }}" class="btn btn-sm btn-outline-primary" title="Xem chi tiết" aria-label="Xem chi tiết {{ $customer->name }}">
                                        <i class="ph ph-eye"></i>
                                    </a>
                                @endif
                                <form action="{{ route('customers.destroy', $customer) }}" method="POST" class="d-inline"
                                    onsubmit="return confirm('{{ __('customers.index.delete_confirm') }}')">
                                    @csrf @method('DELETE')
                                    <button class="btn btn-sm btn-outline-danger" title="Xóa" aria-label="Xóa {{ $customer->name }}">
                                        <i class="ph ph-trash"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td class="cust-empty-cell" colspan="8">
                            <div class="cust-empty">
                                <div><i class="ph ph-users"></i></div>
                                <div style="font-weight:600;">{{ __('customers.index.empty') }}</div>
                            </div>
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Pagination --}}
        <div class="cust-pagination d-flex align-items-center justify-content-between flex-wrap gap-2">
            <div style="font-size:.8rem;color:#64748b;">
                Hiển thị {{ $customers->firstItem() ?? 0 }}–{{ $customers->lastItem() ?? 0 }}
                / {{ number_format($customers->total()) }} khách hàng
            </div>
            <div>
                {{ $customers->appends(request()->except('page'))->links() }}
            </div>
        </div>

    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const actionBar = document.querySelector('.cust-actions-bar');
    document.addEventListener('click', event => {
        if (!actionBar.contains(event.target)) {
            actionBar.querySelectorAll('.cust-action-group[open]').forEach(group => { group.open = false; });
        }
    });
    actionBar.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const group = actionBar.querySelector('.cust-action-group[open]');
        if (group) {
            group.open = false;
            group.querySelector('summary').focus();
        }
    });

    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';
    const checkAll  = document.getElementById('checkAll');
    const rowChecks = document.querySelectorAll('.row-check:not(#checkAll)');

    checkAll && checkAll.addEventListener('change', function () {
        rowChecks.forEach(cb => cb.checked = checkAll.checked);
    });

    const bulkPrintClassificationForm = document.getElementById('bulkPrintClassificationForm');
    if (bulkPrintClassificationForm) {
        const selectedRows = () => Array.from(rowChecks).filter(row => row.checked);
        bulkPrintClassificationForm.addEventListener('submit', event => {
            const count = selectedRows().length;
            if (!count) {
                event.preventDefault();
                alert('Vui lòng chọn ít nhất một khách hàng.');
            } else if (!confirm('Cập nhật loại khách hàng và mẫu in cho ' + count + ' khách đã chọn?')) {
                event.preventDefault();
            }
        });
        bulkPrintClassificationForm.addEventListener('formdata', event => {
            selectedRows().forEach(row => event.formData.append('customer_ids[]', row.value));
        });
    }

    const bulkForm = document.getElementById('bulkDeleteForm');
    if (bulkForm) {
        bulkForm.addEventListener('submit', function (e) {
            const ids = Array.from(document.querySelectorAll('.row-check:not(#checkAll):checked')).map(cb => cb.value);
            if (ids.length === 0) {
                alert(@json(__('customers.index.choose_one_for_bulk_delete')));
                e.preventDefault();
                return false;
            }
            document.getElementById('bulkDeleteIds').value = ids.join(',');
        });
    }

    const bulkMarkEmployeeForm = document.getElementById('bulkMarkEmployeeForm');
    if (bulkMarkEmployeeForm) {
        bulkMarkEmployeeForm.addEventListener('submit', function (e) {
            const ids = Array.from(document.querySelectorAll('.row-check:not(#checkAll):checked')).map(cb => cb.value);
            if (ids.length === 0) {
                alert(@json(__('customers.index.choose_one_for_bulk_mark_employee')));
                e.preventDefault();
                return false;
            }
            document.getElementById('bulkMarkEmployeeIds').value = ids.join(',');
        });
    }

    const bulkUnmarkEmployeeForm = document.getElementById('bulkUnmarkEmployeeForm');
    if (bulkUnmarkEmployeeForm) {
        bulkUnmarkEmployeeForm.addEventListener('submit', function (e) {
            const ids = Array.from(document.querySelectorAll('.row-check:not(#checkAll):checked')).map(cb => cb.value);
            if (ids.length === 0) {
                alert(@json(__('customers.index.choose_one_for_bulk_unmark_employee')));
                e.preventDefault();
                return false;
            }
            document.getElementById('bulkUnmarkEmployeeIds').value = ids.join(',');
        });
    }

    const bulkAssignSaleForm = document.getElementById('bulkAssignSaleForm');
    if (bulkAssignSaleForm) {
        bulkAssignSaleForm.addEventListener('submit', function (e) {
            const ids = Array.from(document.querySelectorAll('.row-check:not(#checkAll):checked')).map(cb => cb.value);
            if (ids.length === 0) {
                alert('Vui lòng chọn ít nhất 1 khách hàng!');
                e.preventDefault();
                return false;
            }
            document.getElementById('bulkAssignSaleIds').value = ids.join(',');
        });
    }

    const bulkCommissionForm = document.getElementById('bulkCommissionForm');
    if (bulkCommissionForm) {
        bulkCommissionForm.addEventListener('submit', function (e) {
            const ids = Array.from(document.querySelectorAll('.row-check:not(#checkAll):checked')).map(cb => cb.value);
            if (ids.length === 0) {
                alert('Vui lòng chọn ít nhất 1 khách hàng để gán hoa hồng!');
                e.preventDefault();
                return false;
            }

            const percent = bulkCommissionForm.querySelector('[name="commission_percent"]').value;
            const recalculate = document.getElementById('bulkCommissionRecalculate')?.checked;
            const message = 'Áp dụng hoa hồng ' + percent + '% cho ' + ids.length + ' khách hàng đã chọn?'
                + (recalculate ? '\nHoa hồng của các đơn hiện có cũng sẽ được tính lại.' : '');
            if (!confirm(message)) {
                e.preventDefault();
                return false;
            }
            document.getElementById('bulkCommissionIds').value = ids.join(',');
        });
    }

    async function saveCustomerSort(url, payload) {
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify(payload),
        });
        if (!res.ok) {
            throw new Error('Không thể lưu ưu tiên khách hàng.');
        }
        return res.json();
    }

    document.addEventListener('click', async function (event) {
        const pinButton = event.target.closest('.js-customer-pin');
        if (!pinButton) return;

        const nextPinned = pinButton.dataset.pinned !== '1';
        pinButton.disabled = true;
        try {
            const data = await saveCustomerSort(pinButton.dataset.url, { is_pinned: nextPinned });
            const pinned = data.is_pinned === true;
            pinButton.dataset.pinned = pinned ? '1' : '0';
            pinButton.classList.toggle('is-pinned', pinned);
            pinButton.innerHTML = `<i class="ph ${pinned ? 'ph-star-fill' : 'ph-star'}"></i>`;
            pinButton.title = pinned ? 'Bỏ ghim khách hàng' : 'Ghim khách hàng';
        } catch (error) {
            alert(error.message);
        } finally {
            pinButton.disabled = false;
        }
    });

    document.addEventListener('change', async function (event) {
        const input = event.target.closest('.js-customer-sort-order');
        if (!input) return;

        input.disabled = true;
        try {
            await saveCustomerSort(input.dataset.url, { sort_order: Number(input.value || 0) });
        } catch (error) {
            alert(error.message);
        } finally {
            input.disabled = false;
        }
    });
});
</script>
@endsection

@push('scripts')
    <script src="{{ asset('js/customer-export-selection.js') }}?v={{ filemtime(public_path('js/customer-export-selection.js')) }}" defer></script>
@endpush
