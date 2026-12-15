@if($voucherRegister['orderDiscountChoices']->isNotEmpty())
    <form method="POST" action="{{ route('customer-debt.vouchers.debt-review') }}" data-order-discount-form>
        @csrf
        @foreach($identity as $field => $value)
            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
        @endforeach
        <input type="hidden" name="revision" value="{{ $voucherRegister['revision'] }}">
        <input type="hidden" name="other_discount" value="1">
        <div class="d-flex justify-content-between flex-wrap align-items-center gap-2 my-2">
            <strong class="small">Chiết khấu theo đơn</strong>
            <button type="button" class="btn btn-sm btn-outline-primary" data-add-discount-order>+ Chọn đơn</button>
        </div>
        <div data-discount-editor hidden>
            <p class="small text-muted mb-2">Tỷ lệ tính trên số phải thu ban đầu của đơn. Khoản giảm tối đa bằng số còn phải thu của đơn đó.</p>
            <div class="d-grid gap-2 mb-2" data-discount-orders></div>
            <div class="d-flex flex-wrap align-items-end gap-2">
                <label class="flex-grow-1">
                    <span class="form-label">Lý do</span>
                    <input class="form-control" name="review_note" maxlength="1000" value="{{ old('order_discounts') ? old('review_note') : '' }}" required>
                </label>
                <span class="small py-2">Tổng chiết khấu <output class="fw-bold" data-discount-total aria-live="polite">0 đ</output></span>
                <button type="submit" class="btn btn-primary">Lưu chiết khấu theo đơn</button>
            </div>
        </div>
        <template data-discount-order-template>
            <div class="row g-2 align-items-end p-2 border rounded mx-0">
                <label class="col-lg-5">
                    <span class="form-label small">Đơn mua hàng</span>
                    <select class="form-select form-select-sm" data-field="order" required>
                        <option value="">Chọn đơn</option>
                        @foreach($voucherRegister['orderDiscountChoices'] as $id => $order)
                            <option value="{{ $id }}" data-base="{{ $order['base'] }}" data-remaining="{{ $order['remaining'] }}">
                                {{ \Carbon\Carbon::parse($order['date'])->format('d/m/Y') }} · {{ $order['label'] }} · Còn {{ $currency($order['remaining']) }}
                            </option>
                        @endforeach
                    </select>
                </label>
                <label class="col-5 col-lg-2">
                    <span class="form-label small">Cách tính</span>
                    <select class="form-select form-select-sm" data-field="mode" required>
                        <option value="percent">Tỷ lệ (%)</option>
                        <option value="amount">Số tiền (đ)</option>
                    </select>
                </label>
                <label class="col-5 col-lg-2">
                    <span class="form-label small">Mức giảm</span>
                    <input class="form-control form-control-sm" type="number" data-field="value" required>
                </label>
                <div class="col-10 col-lg-2 text-end">
                    <small class="text-muted d-block" data-discount-base></small>
                    <output class="small fw-semibold" data-discount-amount>0 đ</output>
                </div>
                <div class="col-2 col-lg-1 text-end">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-remove-discount-order aria-label="Bỏ dòng chiết khấu">×</button>
                </div>
            </div>
        </template>
    </form>
    @push('scripts')
        <script>
            (() => {
                const form = document.querySelector('[data-order-discount-form]');
                const editor = form.querySelector('[data-discount-editor]');
                const rows = form.querySelector('[data-discount-orders]');
                const template = form.querySelector('[data-discount-order-template]');
                const addButton = form.querySelector('[data-add-discount-order]');
                const money = amount => amount.toLocaleString('vi-VN') + ' đ';

                function updateTotals() {
                    const seen = new Set();
                    let total = 0n;
                    Array.from(rows.children).forEach((row, index) => {
                        const [order, mode, value] = row.querySelectorAll('[data-field]');
                        [order, mode, value].forEach(field => { field.name = `order_discounts[${index}][${field.dataset.field}]`; });
                        const {base, remaining} = order.selectedOptions[0].dataset;
                        const percent = mode.value === 'percent';
                        value.step = percent ? '0.01' : '1';
                        value.min = percent ? '0.01' : '1';
                        value.max = percent ? '100' : (remaining || '999999999999999');
                        row.querySelector('[data-discount-base]').textContent = base ? 'Giá trị ' + money(BigInt(base)) : '';
                        const duplicate = order.value && seen.has(order.value);
                        order.setCustomValidity(duplicate ? 'Đơn này đã được chọn.' : '');
                        if (order.value) seen.add(order.value);
                        value.setCustomValidity('');
                        let amount = 0n;
                        if (base && value.value && value.validity.valid) {
                            amount = percent
                                ? (BigInt(base) * BigInt(Math.round(Number(value.value) * 100)) + 5000n) / 10000n
                                : BigInt(value.valueAsNumber);
                            if (amount < 1n || amount > BigInt(remaining)) {
                                value.setCustomValidity('Chiết khấu phải từ 1 đ và không vượt số còn phải thu.');
                            } else if (!duplicate) {
                                total += amount;
                            }
                        }
                        row.querySelector('[data-discount-amount]').textContent = money(amount);
                    });
                    form.querySelector('[data-discount-total]').textContent = money(total);
                    editor.hidden = rows.children.length === 0;
                    addButton.disabled = rows.children.length >= Math.min(100, template.content.querySelector('select').options.length - 1);
                }

                function addRow(saved = {}) {
                    const row = template.content.firstElementChild.cloneNode(true);
                    row.querySelector('[data-field="order"]').value = saved.order || '';
                    row.querySelector('[data-field="mode"]').value = saved.mode === 'amount' ? 'amount' : 'percent';
                    row.querySelector('[data-field="value"]').value = saved.value || '';
                    rows.append(row);
                    updateTotals();
                    return row;
                }

                addButton.addEventListener('click', () => addRow().querySelector('select').focus());
                rows.addEventListener('input', updateTotals);
                rows.addEventListener('change', updateTotals);
                rows.addEventListener('click', event => {
                    const remove = event.target.closest('[data-remove-discount-order]');
                    if (!remove) return;
                    remove.closest('.row').remove();
                    updateTotals();
                    addButton.focus();
                });
                const saved = @js(old('order_discounts', []));
                if (Array.isArray(saved)) saved.forEach(addRow);
            })();
        </script>
    @endpush
@endif
