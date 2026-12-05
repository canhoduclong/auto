const sellingPrices = document.getElementById('selling-prices');

if (sellingPrices) {
    const basePrice = sellingPrices.elements.base_price;
    const discount = Number(sellingPrices.dataset.minDiscount);
    const apply = sellingPrices.querySelector('[value="apply"]');
    const rows = [...sellingPrices.querySelectorAll('[data-pricing-row]')].map(row => ({
        factor: Number(row.dataset.factor),
        price: row.querySelector('[data-price]'),
        min: row.querySelector('[data-min]'),
        selected: row.querySelector('[name="selected[]"]'),
    }));

    function updateMin(row) {
        if (row.min.dataset.override !== '1') {
            row.min.value = row.price.value ? Math.max(0, Number(row.price.value) - discount) : '';
        }
    }

    function updateSelection() {
        apply.disabled = !rows.some(row => row.selected.checked);
    }

    basePrice.addEventListener('input', () => {
        for (const row of rows) {
            if (row.price.dataset.override !== '1' && row.factor > 0) {
                row.price.value = basePrice.value ? Math.max(1, Math.round(Number(basePrice.value) * row.factor)) : '';
                updateMin(row);
            }
        }
    });

    for (const row of rows) {
        row.price.addEventListener('input', () => {
            row.price.dataset.override = row.price.value ? '1' : '0';
            updateMin(row);
        });
        row.min.addEventListener('input', () => {
            row.min.dataset.override = row.min.value ? '1' : '0';
        });
        row.selected.addEventListener('change', updateSelection);
    }

    updateSelection();
}
