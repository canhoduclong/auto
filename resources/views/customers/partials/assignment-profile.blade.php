<div class="d-grid gap-3">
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
            @elseif($isFree)
                <span class="text-muted fst-italic" style="font-size:.8rem;">Khách tự do</span>
            @else
                Sale: <span class="sale-name">{{ optional($customer->assignedTo)->name ?? '—' }}</span>
            @endif
        </div>
        <div class="mt-1">
            @if($customer->is_employee)
                <span class="text-muted" style="font-size:.78rem;">Không áp dụng hạn giữ</span>
            @elseif($isFree)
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
        @elseif($isFree)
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
                <input type="hidden" name="per_page"        value="{{ $customers->perPage() }}">
                <input type="hidden" name="is_employee"     value="{{ request('is_employee') }}">
                <input type="hidden" name="page"            value="{{ request('page', 1) }}">
                <select name="assigned_to" class="form-select form-select-sm js-profile-sale-select" aria-label="Sale phụ trách">
                    <option value="">— Tự do —</option>
                </select>
                <button type="submit" class="btn btn-sm btn-primary btn-assign">Lưu</button>
            </form>
        @else
            <span class="text-muted" style="font-size:.78rem;">Chưa tới hạn tự do</span>
        @endif
    </div>
    @endif
</div>
