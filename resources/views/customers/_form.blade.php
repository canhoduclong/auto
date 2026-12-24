@php
    $defaultAddress = isset($customer)
        ? ($customer->addresses->where('is_default', 1)->first() ?? $customer->addresses->first())
        : null;

    $selectedProvinceId = old('province_id', $defaultAddress->province_id ?? '');
    $selectedWardId = old('ward_id', $defaultAddress->ward_id ?? '');
@endphp

<div class="row gy-3">
    <div class="col-md-6">
        <label class="form-label">{{ __('customers.form.name') }}</label>
        <input type="text" name="name" class="form-control" value="{{ old('name', $customer->name ?? '') }}" required>
        @error('name') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-6">
        <label class="form-label">{{ __('customers.form.phone') }}</label>
        <input type="text" name="phone" class="form-control" value="{{ old('phone', $customer->phone ?? '') }}">
        @error('phone') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-6">
        <label class="form-label">{{ __('customers.form.email') }}</label>
        <input type="email" name="email" class="form-control" value="{{ old('email', $customer->email ?? '') }}">
        @error('email') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-6">
        <label class="form-label">{{ __('customers.form.website') }}</label>
        <input type="url" name="website" class="form-control" value="{{ old('website', $customer->website ?? '') }}">
        @error('website') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>


@if(auth()->user()?->isAdmin())
<div class="col-12 my-3">
    <input type="hidden" name="special_pickup_enabled" value="0">
    <div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" role="switch" id="special_pickup_enabled" name="special_pickup_enabled" value="1" @checked(old('special_pickup_enabled', $customer->special_pickup_enabled ?? false))>
        <label class="form-check-label fw-semibold" for="special_pickup_enabled">Hàng đặc biệt — khách tự lấy và hoàn tất giao hàng tại kho</label>
    </div>
    <div class="form-text">Chỉ cho phép “Tạo và hoàn tất tại kho” khi cả khách hàng và toàn bộ sản phẩm đều bật. Hoàn tất giao hàng và xuất kho, giữ shipper mặc định của khách. Đơn chờ kế toán xác nhận doanh thu và cập nhật thanh toán sau.</div>
</div>
@endif
    <div class="col-12">
        <label class="form-label">{{ __('customers.form.address') }}</label>
        <textarea name="address" class="form-control" rows="3">{{ old('address', $defaultAddress->note ?? '') }}</textarea>
        @error('address') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-6">
        <label class="form-label">Tỉnh/Thành</label>
        <select name="province_id" id="province_id" class="form-select" data-selected-province="{{ $selectedProvinceId }}">
            <option value="">-- Chọn Tỉnh/Thành --</option>
            @foreach(($provinces ?? []) as $province)
                <option value="{{ $province->id }}" {{ (string) $selectedProvinceId === (string) $province->id ? 'selected' : '' }}>{{ $province->name }}</option>
            @endforeach
        </select>
        @error('province_id') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-6">
        <label class="form-label">Phường/Xã</label>
        <select name="ward_id" id="ward_id" class="form-select" data-selected-ward="{{ $selectedWardId }}">
            <option value="">-- Chọn Phường/Xã --</option>
        </select>
        @error('ward_id') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-3">
        <label class="form-label">{{ __('customers.form.gender') }}</label>
        <select name="gender" class="form-select">
            <option value="">{{ __('customers.form.gender_placeholder') }}</option>
            <option value="male" {{ old('gender', $customer->gender ?? '') === 'male' ? 'selected' : '' }}>{{ __('customers.form.gender_male') }}</option>
            <option value="female" {{ old('gender', $customer->gender ?? '') === 'female' ? 'selected' : '' }}>{{ __('customers.form.gender_female') }}</option>
            <option value="other" {{ old('gender', $customer->gender ?? '') === 'other' ? 'selected' : '' }}>{{ __('customers.form.gender_other') }}</option>
        </select>
        @error('gender') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-3">
        <label class="form-label">{{ __('customers.form.dob') }}</label>
        <input type="date" name="dob" class="form-control" value="{{ old('dob', isset($customer) && $customer->dob ? $customer->dob->format('Y-m-d') : '') }}">
        @error('dob') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    @if(auth()->user()?->isAdmin())
        <div class="col-12">
            <div class="row g-3">
                <div class="col-md-6">
                    <label for="document-customer-kind" class="form-label">Loại khách hàng</label>
                    <select id="document-customer-kind" name="document_customer_kind" class="form-select">
                        @foreach(\App\Services\CustomerPrintTemplates::CUSTOMER_KINDS as $value => $label)
                            <option value="{{ $value }}" @selected(old('document_customer_kind', $customer->document_customer_kind ?? 'other') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('document_customer_kind')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-6">
                    @php
                        $selectedPrintTemplate = old('print_template_override', isset($customer) && $customer->exists
                            ? $customer->print_template_override
                            : \App\Services\CustomerPrintTemplates::DEFAULT_TEMPLATE);
                    @endphp
                    <label for="customer-print-template" class="form-label">Mẫu in</label>
                    <select id="customer-print-template" name="print_template_override" class="form-select" aria-describedby="customer-print-template-help">
                        <option value="" @selected(!$selectedPrintTemplate)>Theo cấu hình của nhóm</option>
                        @foreach(\App\Services\CustomerPrintTemplates::TEMPLATES as $value => $label)
                            <option value="{{ $value }}" @selected($selectedPrintTemplate === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('print_template_override')<div class="text-danger small">{{ $message }}</div>@enderror
                    <div id="customer-print-template-help" class="form-text">
                        Mẫu riêng áp dụng cho phiếu giao hàng, phiếu đề nghị thanh toán và phiếu thu.
                        <a href="{{ route('admin.customer-print-templates.edit') }}">Cấu hình mẫu theo nhóm</a>
                    </div>
                </div>
            </div>
        </div>
    @else
    <div class="col-md-6">
        <label class="form-label">{{ __('customers.form.customer_type') }}</label>
        <select name="customer_type_id" class="form-select">
            <option value="">{{ __('customers.form.customer_type_placeholder') }}</option>
            @foreach($types as $t)
                <option value="{{ $t->id }}" {{ (string)$t->id === (string) old('customer_type_id', $customer->customer_type_id ?? '') ? 'selected' : '' }}>
                    {{ $t->name }}
                </option>
            @endforeach
        </select>
        @error('customer_type_id') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>
    @endif

    <div class="col-md-6">
        <label class="form-label">% hoa hồng sale</label>
        <input
            type="number"
            name="commission_percent"
            class="form-control"
            min="0"
            max="100"
            step="0.01"
            value="{{ old('commission_percent', $customer->commission_percent ?? 0) }}"
            placeholder="Ví dụ: 3.50"
        >
        @error('commission_percent') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-6">
        <label class="form-label" for="selling_price_markup">Tăng / giảm giá bán (đ)</label>
        <input type="number" id="selling_price_markup" name="selling_price_markup"
            class="form-control @error('selling_price_markup') is-invalid @enderror"
            min="-999999999999" max="999999999999" step="1"
            value="{{ old('selling_price_markup', $customer->selling_price_markup ?? '') }}">
        <div class="form-text">Nhập 3000 để tăng, -2000 để giảm. Mức này tính theo kg hoặc đơn vị bán của sản phẩm.</div>
        @error('selling_price_markup') <div class="invalid-feedback">{{ $message }}</div> @enderror
    </div>

            @if(auth()->user()?->isAdmin())
            @php
                $promotionRows = old('promotions');
                if ($promotionRows === null) {
                    $promotionRows = isset($customer) && $customer
                        ? $customer->promotions->map(fn ($promotion) => [
                            'product_id' => $promotion->product_id,
                            'description' => $promotion->description,
                            'discount_percent' => (float) $promotion->discount_percent,
                            'starts_at' => optional($promotion->starts_at)->toDateString(),
                            'ends_at' => optional($promotion->ends_at)->toDateString(),
                        ])->all()
                        : [];
                }
                $promotionRows = $promotionRows ?: [[]];
            @endphp
            <div class="col-12 mt-3">
                <div class="border rounded p-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div>
                            <div class="fw-semibold">Khuyến mãi theo sản phẩm</div>
                            <div class="small text-muted">Tỷ lệ khuyến mãi được trừ vào thành tiền khi đơn còn trong thời gian áp dụng.</div>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="addCustomerPromotion">Thêm khuyến mãi</button>
                    </div>
                    <div id="customerPromotionRows">
                        @foreach($promotionRows as $promotionIndex => $promotion)
                            <div class="row g-2 align-items-end border-top pt-3 mt-2 customer-promotion-row">
                                <div class="col-md-3">
                                    <label class="form-label">Sản phẩm</label>
                                    <select name="promotions[{{ $promotionIndex }}][product_id]" class="form-select" required>
                                        <option value="">Chọn sản phẩm</option>
                                        @foreach(($products ?? collect()) as $promotionProduct)
                                            <option value="{{ $promotionProduct->id }}" @selected((string) ($promotion['product_id'] ?? '') === (string) $promotionProduct->id)>
                                                {{ $promotionProduct->name }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Khuyến mãi (%)</label>
                                    <input type="number" name="promotions[{{ $promotionIndex }}][discount_percent]" class="form-control" min="0" max="100" step="0.01" value="{{ $promotion['discount_percent'] ?? '' }}" required>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Từ ngày</label>
                                    <input type="date" name="promotions[{{ $promotionIndex }}][starts_at]" class="form-control" value="{{ $promotion['starts_at'] ?? '' }}" required>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Đến ngày</label>
                                    <input type="date" name="promotions[{{ $promotionIndex }}][ends_at]" class="form-control" value="{{ $promotion['ends_at'] ?? '' }}">
                                    <div class="form-text">Để trống nếu không kết thúc.</div>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label">Diễn giải</label>
                                    <input type="text" name="promotions[{{ $promotionIndex }}][description]" class="form-control" maxlength="1000" value="{{ $promotion['description'] ?? '' }}">
                                </div>
                                <div class="col-md-1">
                                    <button type="button" class="btn btn-outline-danger w-100 remove-customer-promotion" aria-label="Xóa khuyến mãi">&times;</button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
            @endif

    <div class="col-md-6">
        <label class="form-label">Mã Code cũ <span class="text-muted small">(hệ thống cũ)</span></label>
        <input
            type="text"
            name="legacy_code"
            class="form-control"
            value="{{ old('legacy_code', $customer->legacy_code ?? '') }}"
            placeholder="Mã từ hệ thống cũ"
            maxlength="50"
        >
        @error('legacy_code') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-6">
        <label class="form-label" for="old-name">Tên cũ (hệ thống cũ / Google Sheet)</label>
        <textarea id="old-name" name="old_name" class="form-control" rows="2" maxlength="5000">{{ old('old_name', $customer->old_name ?? '') }}</textarea>
        @error('old_name')<div class="text-danger small">{{ $message }}</div>@enderror
    </div>

    <div class="col-12">
        <label class="form-label">{{ __('customers.form.note') }}</label>
        <textarea name="note" class="form-control" rows="3">{{ old('note', $customer->note ?? '') }}</textarea>
        @error('note') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-12 mt-1">
        <h6 class="fw-bold mb-2">Thông tin xuất hóa đơn</h6>
    </div>
    <div class="col-md-4">
        <label class="form-label">Tên công ty</label>
        <input type="text" name="company_name" class="form-control" value="{{ old('company_name', $customer->company_name ?? '') }}">
        @error('company_name') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4">
        <label class="form-label">Mã số thuế</label>
        <input type="text" name="tax_code" class="form-control" value="{{ old('tax_code', $customer->tax_code ?? '') }}">
        @error('tax_code') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4">
        <label class="form-label">Email công ty</label>
        <input type="email" name="company_email" class="form-control" value="{{ old('company_email', $customer->company_email ?? '') }}">
        @error('company_email') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>
    <div class="col-12">
        <label class="form-label">Địa chỉ công ty</label>
        <input type="text" name="company_address" class="form-control" value="{{ old('company_address', $customer->company_address ?? '') }}">
        @error('company_address') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div class="col-md-4">
        <label class="form-label">{{ __('customers.form.delivery_time') }} <span class="text-danger">*</span></label>
        <input type="time" name="delivery_time" class="form-control" value="{{ old('delivery_time', $customer->delivery_time ?? '') }}" required>
        @error('delivery_time') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-8">
        <label class="form-label">Ghi chú giờ giao</label>
        <input type="text" name="delivery_time_note" class="form-control" value="{{ old('delivery_time_note', $customer->delivery_time_note ?? '') }}" placeholder="Ví dụ: giao trước giờ nghỉ trưa, gọi trước khi giao">
        @error('delivery_time_note') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4">
        <label class="form-label">{{ __('customers.form.foam_box_required') }}</label>
        <select name="foam_box_required" class="form-select">
            <option value="0" {{ old('foam_box_required', $customer->foam_box_required ?? 0)==0?'selected':'' }}>{{ __('customers.form.no') }}</option>
            <option value="1" {{ old('foam_box_required', $customer->foam_box_required ?? 0)==1?'selected':'' }}>{{ __('customers.form.yes_with_fee') }}</option>
        </select>
        @error('foam_box_required') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>
    <div class="col-md-4">
        <label class="form-label">{{ __('customers.form.truck_station_enabled') }}</label>
        <select name="use_truck_station" class="form-select" id="use_truck_station">
            <option value="0" {{ old('use_truck_station', $customer->use_truck_station ?? 0)==0?'selected':'' }}>{{ __('customers.form.no') }}</option>
            <option value="1" {{ old('use_truck_station', $customer->use_truck_station ?? 0)==1?'selected':'' }}>{{ __('customers.form.yes') }}</option>
        </select>
        @error('use_truck_station') <div class="text-danger small">{{ $message }}</div> @enderror
    </div>

    <div id="truck_fields" style="display: none;">
        <div class="col-md-6">
            <label class="form-label">Nhà xe</label>
            <select name="truck_station_id" class="form-select">
                <option value="">-- Chọn nhà xe --</option>
                @foreach(($truckStations ?? []) as $station)
                    <option value="{{ $station->id }}" {{ (string) old('truck_station_id', $customer->truck_station_id ?? '') === (string) $station->id ? 'selected' : '' }}>
                        {{ $station->name }}
                    </option>
                @endforeach
            </select>
            @error('truck_station_id') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-6">
            <label class="form-label">{{ __('customers.form.truck_station_address') }}</label>
            <input type="text" name="truck_station_address" class="form-control" value="{{ old('truck_station_address', $customer->truck_station_address ?? '') }}">
            @error('truck_station_address') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-3">
            <label class="form-label">{{ __('customers.form.truck_receive_time') }}</label>
            <input type="text" name="truck_receive_time" class="form-control" value="{{ old('truck_receive_time', $customer->truck_receive_time ?? '') }}">
            @error('truck_receive_time') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-3">
            <label class="form-label">{{ __('customers.form.truck_return_time') }}</label>
            <input type="text" name="truck_return_time" class="form-control" value="{{ old('truck_return_time', $customer->truck_return_time ?? '') }}">
            @error('truck_return_time') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-6">
            <label class="form-label">{{ __('customers.form.truck_return_address') }}</label>
            <input type="text" name="truck_return_address" class="form-control" value="{{ old('truck_return_address', $customer->truck_return_address ?? '') }}">
            @error('truck_return_address') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-6">
            <label class="form-label">{{ __('customers.form.truck_station_phone') }}</label>
            <input type="text" name="truck_station_phone" class="form-control" value="{{ old('truck_station_phone', $customer->truck_station_phone ?? '') }}">
            @error('truck_station_phone') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-3">
            <label class="form-label">{{ __('customers.form.truck_fee') }}</label>
            <input type="number" name="truck_fee" class="form-control" value="{{ old('truck_fee', $customer->truck_fee ?? '') }}">
            @error('truck_fee') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-6">
            <label class="form-label">{{ __('customers.form.truck_invoice_image') }}</label>
            <input type="text" name="truck_invoice_image" class="form-control" value="{{ old('truck_invoice_image', $customer->truck_invoice_image ?? '') }}">
            @error('truck_invoice_image') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
        <div class="col-md-6">
            <label class="form-label">{{ __('customers.form.truck_delivery_image') }}</label>
            <input type="text" name="truck_delivery_image" class="form-control" value="{{ old('truck_delivery_image', $customer->truck_delivery_image ?? '') }}">
            @error('truck_delivery_image') <div class="text-danger small">{{ $message }}</div> @enderror
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const provinceSelect = document.getElementById('province_id');
    const wardSelect = document.getElementById('ward_id');

    function loadWards(provinceId, selectedWardId) {
        if (!provinceId) {
            wardSelect.innerHTML = '<option value="">-- Chọn Phường/Xã --</option>';
            return;
        }

        fetch(`{{ route('api.wards') }}?province_id=${provinceId}`)
            .then((response) => response.json())
            .then((wards) => {
                let html = '<option value="">-- Chọn Phường/Xã --</option>';
                wards.forEach((ward) => {
                    const selected = String(selectedWardId || '') === String(ward.id) ? 'selected' : '';
                    html += `<option value="${ward.id}" ${selected}>${ward.name}</option>`;
                });
                wardSelect.innerHTML = html;
            })
            .catch(() => {
                wardSelect.innerHTML = '<option value="">-- Chọn Phường/Xã --</option>';
            });
    }

    if (provinceSelect && wardSelect) {
        const selectedWard = wardSelect.dataset.selectedWard || '';

        if (provinceSelect.value) {
            loadWards(provinceSelect.value, selectedWard);
        }

        provinceSelect.addEventListener('change', function () {
            loadWards(this.value, '');
        });
    }

    function toggleTruckFields() {
        var val = document.getElementById('use_truck_station').value;
        document.getElementById('truck_fields').style.display = val == '1' ? '' : 'none';
    }
    document.getElementById('use_truck_station').addEventListener('change', toggleTruckFields);
    toggleTruckFields();

    const promotionRows = document.getElementById('customerPromotionRows');
    const addPromotion = document.getElementById('addCustomerPromotion');
    if (promotionRows && addPromotion) {
        const renumberPromotions = () => {
            promotionRows.querySelectorAll('.customer-promotion-row').forEach((row, index) => {
                row.querySelectorAll('[name]').forEach(input => {
                    input.name = input.name.replace(/promotions\[\d+\]/, `promotions[${index}]`);
                });
            });
        };
        addPromotion.addEventListener('click', () => {
            const firstRow = promotionRows.querySelector('.customer-promotion-row');
            if (!firstRow) return;
            const clone = firstRow.cloneNode(true);
            clone.querySelectorAll('input').forEach(input => input.value = '');
            clone.querySelectorAll('select').forEach(select => select.selectedIndex = 0);
            promotionRows.appendChild(clone);
            renumberPromotions();
        });
        promotionRows.addEventListener('click', event => {
            if (!event.target.closest('.remove-customer-promotion')) return;
            const rows = promotionRows.querySelectorAll('.customer-promotion-row');
            if (rows.length <= 1) {
                event.target.closest('.customer-promotion-row').querySelectorAll('input, select').forEach(input => {
                    if (input.type !== 'button') input.value = '';
                });
            } else {
                event.target.closest('.customer-promotion-row').remove();
            }
            renumberPromotions();
        });
    }
});
</script>
