@php
    $packingOrder = $packingOrder ?? null;
    $packingVariants = \App\Models\ProductVariant::with('product:id,name,warehouse_quantity_change_default')->get(['id', 'product_id', 'size']);
    $packingCatalog = $packingVariants->map(fn ($variant) => [
        'id' => $variant->id, 'product_id' => $variant->product_id,
        'name' => $variant->product?->name ?? 'Sản phẩm', 'size' => (float) $variant->size,
        'quantity_default' => (bool) $variant->product?->warehouse_quantity_change_default,
    ])->values();
    $packingPolicy = old('warehouse_product_permissions', $packingOrder?->warehouse_product_permissions);
@endphp
<div class="border rounded p-3 js-sale-packing-permissions"
     data-catalog="{{ $packingCatalog->toJson() }}"
     data-policy="{{ json_encode($packingPolicy) }}"
     data-new-order="{{ (int) ($packingOrder === null) }}"
     data-legacy-quantity="{{ (int) ($packingOrder?->warehouse_can_adjust ?? false) }}"
     data-legacy-sizes="{{ json_encode($packingOrder ? $packingOrder->warehouse_allowed_sizes : []) }}">
    <div class="fw-bold mb-2">Cho phép kho linh động chọn size</div>
    <div class="form-text mb-2">Bấm vào nhãn size để cho phép kho chọn thêm size khi đóng hàng. Size trong đơn luôn được giữ.</div>
    <div class="js-product-packing-options"></div>
</div>
<style>
    .js-sale-packing-permissions .js-packing-product-title {
        color: #0f172a;
        font-size: .9rem;
        font-weight: 800;
    }
    .js-sale-packing-permissions .js-packing-option-label {
        color: #334155;
        font-size: .82rem;
        font-weight: 600;
    }
    .js-sale-packing-permissions .js-packing-size-label {
        color: #475569;
        font-size: .8rem;
        font-weight: 600;
        border: 1px solid #d7e1ee;
        border-radius: 8px;
        padding: 7px 10px;
        cursor: pointer;
        user-select: none;
    }
    .js-sale-packing-permissions .js-packing-size-label .form-check-input { position:absolute; opacity:0; pointer-events:none; }
    .js-sale-packing-permissions .js-packing-size-label:has(.form-check-input:checked) { border-color:#6ee7b7; background:#ecfdf5; }
    .js-sale-packing-permissions .js-packing-size-locked { cursor:default; }
    .js-sale-packing-permissions .js-packing-quantity-label { border:1px solid #d7e1ee;border-radius:8px;padding:7px 10px;cursor:pointer;user-select:none; }
    .js-sale-packing-permissions .js-packing-quantity-label .form-check-input { position:absolute;opacity:0;pointer-events:none; }
    .js-sale-packing-permissions .js-packing-quantity-label:has(.form-check-input:checked) { border-color:#6ee7b7;background:#ecfdf5; }
</style>
@once
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.js-sale-packing-permissions').forEach(box => {
        const form = box.closest('form');
        if (!form) return;
        const catalog = JSON.parse(box.dataset.catalog);
        const storedPolicy = JSON.parse(box.dataset.policy);
        const legacySizes = JSON.parse(box.dataset.legacySizes);
        const state = storedPolicy || {};
        const container = box.querySelector('.js-product-packing-options');
        let signature = null;
        const allowsQuantityChange = policy => [true, 1, '1'].includes(policy?.quantity);
        function syncWeightFields() {
            form.querySelectorAll('.js-create-line-total-weight').forEach(input => {
                const row = input.closest('.cart-item-row');
                const productId = catalog.find(variant => variant.id === Number(row.dataset.variantId))?.product_id;
                input.disabled = !allowsQuantityChange(state[productId]);
                input.closest('label').hidden = input.disabled;
            });
        }
        function render() {
            const ids = Array.from(form.querySelectorAll('.cart-item-row[data-variant-id], [data-monitor-edit-item][data-variant-id]')).map(row => Number(row.dataset.variantId));
            const products = [...new Set(catalog.filter(v => ids.includes(v.id)).map(v => v.product_id))];
            const nextSignature = ids.join(',');
            if (signature === nextSignature) return;
            signature = nextSignature;
            container.replaceChildren();
            products.forEach(productId => {
                const variants = catalog.filter(v => v.product_id === productId);
                const sizes = [...new Set(variants.map(v => v.size).filter(s => s > 0))].sort((a,b) => a-b);
                const orderedSizes = [...new Set(variants.filter(v => ids.includes(v.id)).map(v => v.size).filter(s => s > 0))];
                state[productId] ||= {
                    quantity: box.dataset.newOrder === '1' ? variants[0].quantity_default : storedPolicy === null && box.dataset.legacyQuantity === '1',
                    sizes: storedPolicy === null ? (legacySizes ?? []) : []
                };
                if (state[productId].inherit_sizes) state[productId].sizes ??= legacySizes ?? [];
                const policy = state[productId];
                const section = document.createElement('div');
                section.className = 'mb-3';
                const title = document.createElement('strong');
                title.className = 'd-block mb-2 js-packing-product-title';
                title.textContent = variants[0].name;
                section.append(title);
                const hidden = document.createElement('input');
                hidden.type = 'hidden'; hidden.name = `warehouse_product_permissions[${productId}][quantity]`; hidden.value = '0';
                section.append(hidden);
                function checkbox(labelText, name, checked, change) {
                    const label = document.createElement('label');
                    label.className = 'd-inline-flex align-items-center gap-2 me-3 mb-2 js-packing-option-label';
                    const input = document.createElement('input'); input.type = 'checkbox'; input.className = 'form-check-input m-0';
                    if (name) input.name = name;
                    input.checked = checked; input.value = '1'; input.addEventListener('change', () => change(input));
                    label.append(input, document.createTextNode(labelText)); section.append(label); return input;
                }
                function lockSize(input, size) {
                    input.checked = true;
                    input.disabled = true;
                    const hiddenSize = document.createElement('input');
                    hiddenSize.type = 'hidden';
                    hiddenSize.name = `warehouse_product_permissions[${productId}][sizes][]`;
                    hiddenSize.value = String(size);
                    section.append(hiddenSize);
                    input.parentElement.classList.add('js-packing-size-locked');
                }
                const quantityInput = checkbox('Cho phép kho thay đổi số lượng', hidden.name, allowsQuantityChange(policy), input => {
                    policy.quantity = input.checked;
                    syncWeightFields();
                    form.dispatchEvent(new Event('packing-quantity-change'));
                });
                quantityInput.parentElement.classList.add('js-packing-quantity-label');
                section.append(document.createElement('br'));
                const sizeInputs = [];
                const lockedSizes = orderedSizes;
                policy.sizes = [...new Set([...(policy.sizes || []).map(Number), ...lockedSizes])];
                sizes.forEach(size => {
                    const isLocked = lockedSizes.some(locked => Math.abs(locked - size) < 0.0001);
                    const text = `Size ${size.toLocaleString('vi-VN', {maximumFractionDigits: 3})}`;
                    const input = checkbox(text, `warehouse_product_permissions[${productId}][sizes][]`, (policy.sizes || []).map(Number).includes(size), () => {
                        policy.sizes = sizeInputs.filter(i => i.checked).map(i => Number(i.value));
                    });
                    input.parentElement.classList.add('js-packing-size-label');
                    input.value = String(size);
                    sizeInputs.push(input);
                    if (isLocked) lockSize(input, size);
                });
                container.append(section);
            });
            syncWeightFields();
            form.dispatchEvent(new Event('packing-quantity-change'));
            if (!products.length) container.textContent = 'Chọn sản phẩm để cấu hình quyền đóng hàng.';
        }
        render();
        new MutationObserver(records => {if (records.some(r => !box.contains(r.target))) render();}).observe(form, {childList:true, subtree:true, attributes:true, attributeFilter:['data-variant-id']});
    });
});
</script>
@endpush
@endonce
