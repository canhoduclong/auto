(() => {
    if (window.DebtMoney) return;

    const selector = '[data-debt-money]';
    const format = value => {
        const text = String(value ?? '');
        if (!/^\d[\d.]*$/.test(text)) return text;
        return text.replace(/\./g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    };
    const parse = value => Number(value.replace(/\./g, ''));
    window.DebtMoney = {format, parse};

    document.querySelectorAll(selector).forEach(input => {
        input.value = format(input.value);
    });
    document.addEventListener('input', event => {
        const input = event.target;
        if (!input.matches(selector) || event.isComposing) return;

        const formatted = format(input.value);
        if (formatted === input.value) return;

        let digitsLeft = input.value.slice(0, input.selectionStart).replace(/\D/g, '').length;
        input.value = formatted;
        let caret = 0;
        while (digitsLeft > 0 && caret < formatted.length) {
            if (formatted[caret] !== '.') digitsLeft--;
            caret++;
        }
        input.setSelectionRange(caret, caret);
    }, true);
    document.addEventListener('formdata', event => {
        event.target.querySelectorAll(selector).forEach(input => {
            if (input.name && !input.disabled && input.value && input.validity.valid) {
                event.formData.set(input.name, String(parse(input.value)));
            }
        });
    });
})();
