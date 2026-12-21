<div class="checkout-kpi" id="orderFees">
    <div class="row g-2">
        <label class="col-8 small">Phí giao hàng thu khách (đ)
            <input type="number" class="form-control form-control-sm mt-1" name="customer_shipping_fee"
                   min="0" max="999999999999" step="1" placeholder="0"
                   value="{{ old('customer_shipping_fee', round($customer->shipping_fee ?? 0)) }}">
        </label>
        <label class="col-4 small">VAT (%)
            <input type="number" class="form-control form-control-sm mt-1" name="vat_percent"
                   min="0" max="100" step="0.01" placeholder="0" value="{{ old('vat_percent') }}">
        </label>
    </div>
    <div class="small text-muted mt-1">VAT tính trên tiền hàng sau điều chỉnh tổng đơn.</div>
    <div class="checkout-kpi-label border-top pt-2 mt-2">Phí và chiết khấu khác</div>
    <div id="manualFeeList"></div>
    <template id="manualFeeTemplate">
        <div class="border-bottom pb-2 mb-2" data-fee-row>
            <div class="d-flex gap-1 mb-1">
                <input class="form-control form-control-sm" data-field="name" required maxlength="150" pattern=".*\S.*"
                       aria-label="Tên khoản" placeholder="Tên khoản, ví dụ phí bốc xếp">
                <button type="button" class="btn btn-sm btn-outline-danger" data-remove-fee aria-label="Xóa khoản">Xóa</button>
            </div>
            <div class="input-group input-group-sm">
                <select class="form-select" data-field="direction" aria-label="Loại khoản">
                    <option value="charge">+ Phí</option>
                    <option value="discount">− Chiết khấu</option>
                </select>
                <input type="number" required min="1" max="999999999999" step="1" data-field="amount"
                       class="form-control text-end" placeholder="Số tiền" aria-label="Số tiền">
                <span class="input-group-text">đ</span>
            </div>
        </div>
    </template>
    <div class="d-flex gap-2 flex-wrap">
        <button type="button" class="btn btn-sm btn-outline-primary" data-add-fee="charge">+ Thêm phí</button>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add-fee="discount">+ Thêm chiết khấu</button>
    </div>
    <div class="small text-danger mt-1" id="feeError" role="alert" hidden>Chiết khấu vượt tổng tiền đơn hàng.</div>
</div>
