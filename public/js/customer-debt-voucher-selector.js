document.querySelectorAll('[data-voucher-workspace]').forEach(workspace => {
    const form = workspace.querySelector('[data-voucher-create]');
    const initial = workspace.parentElement.querySelector('[data-voucher-selected-data]');
    const days = new Map(Object.entries(JSON.parse(initial?.textContent || '{}')));

    function purchaseUrl(href) {
        const url = new URL(href, window.location.href);
        for (const name of new Set(url.searchParams.keys())) {
            if (name.startsWith('voucher_selected[')) url.searchParams.delete(name);
        }
        Array.from(days.keys()).forEach((date, index) => url.searchParams.set(`voucher_selected[${index}]`, date));
        return url.href;
    }

    const money = new Intl.NumberFormat('vi-VN');
    const findButtons = () => [...workspace.querySelectorAll('[data-voucher-date]')];
    const list = form?.querySelector('[data-voucher-selected-list]');
    const fields = form?.querySelector('[data-voucher-purchase-fields]');
    const totalLabel = form?.querySelector('[data-voucher-purchase-total]');
    const amountInput = form?.querySelector('[data-voucher-amount]');
    const cutoff = form?.querySelector('[data-voucher-cutoff]');
    const dateInput = cutoff?.querySelector('input');
    const fixedAmount = form?.querySelector('[data-voucher-fixed-amount]');
    const fixedInput = fixedAmount?.querySelector('input');
    const voucherType = form?.elements.type;
    const debtSummary = form?.querySelector('[data-voucher-debt-summary]');
    const amountOnlyOption = form?.querySelector('[data-voucher-amount-only-option]');
    const amountOnlyInput = amountOnlyOption?.querySelector('input');
    const usesAmountOnly = () => Boolean(amountOnlyInput?.checked && voucherType.value === 'payment-request');
    function updateVoucherMode() {
        const isRequest = voucherType.value === 'payment-request';
        amountOnlyOption.hidden = amountOnlyInput.disabled = !isRequest;
        const amountOnly = usesAmountOnly();
        fixedInput.required = amountOnly;
        form.querySelector('[data-voucher-purchase-selection]').hidden = amountOnly;
        form.querySelector('[data-voucher-calculated-amount]').hidden = amountOnly;
        form.querySelectorAll('[data-voucher-date-amount-help]').forEach(hint => { hint.hidden = amountOnly; });
        form.querySelectorAll('[data-voucher-payment-field]').forEach(field => {
            field.hidden = amountOnly;
            field.querySelector('input, select').disabled = amountOnly;
        });
        render();
    }

    function renderDebtAfterRequest() {
        if (!fixedInput || !debtSummary) return;
        const visible = voucherType.value === 'payment-request';
        fixedAmount.hidden = fixedInput.disabled = !visible;
        const raw = fixedInput.value.trim();
        debtSummary.hidden = !visible || raw === '';
        const amount = /^(?:\d{1,15}|\d{1,3}(?:\.\d{3}){1,4})$/.test(raw) ? Number(raw.replaceAll('.', '')) : 0;
        const total = Number(debtSummary.dataset.voucherDebtSummary);
        debtSummary.querySelector('[data-voucher-debt-after]').textContent =
            amount > 0 && amount <= (usesAmountOnly() ? total : Number(amountInput.value)) ? `${money.format(Math.max(0, total - amount))} đ` : '—';
    }
    voucherType?.addEventListener('change', updateVoucherMode);
    amountOnlyInput?.addEventListener('change', updateVoucherMode);
    fixedInput?.addEventListener('input', renderDebtAfterRequest);
    fixedInput?.addEventListener('blur', () => {
        const value = fixedInput.value.trim().replaceAll('.', '');
        if (/^\d{1,15}$/.test(value)) fixedInput.value = money.format(Number(value));
        renderDebtAfterRequest();
    });
    const picker = workspace.querySelector('[data-voucher-picker]');
    const choices = JSON.parse(workspace.querySelector('[data-voucher-picker-data]')?.textContent || '[]');
    const search = picker?.querySelector('[data-voucher-picker-search]');
    const results = picker?.querySelector('[data-voucher-picker-results]');
    const formatDate = date => date.split('-').reverse().join('/');
    const holdDialog = workspace.querySelector('[data-voucher-hold-dialog]');
    const holdForm = holdDialog?.querySelector('[data-voucher-hold-form]');
    holdDialog?.querySelector('[data-voucher-hold-close]').addEventListener('click', () => holdDialog.close());
    holdForm?.addEventListener('submit', () => {
        if (form) window.history.replaceState(window.history.state, '', purchaseUrl(window.location.href));
    });
    let pickerSource;
    let transferLimit;
    const transferForm = picker?.querySelector('[data-voucher-transfer-form]');

    function renderChoices() {
        const query = search.value.trim();
        results.replaceChildren();
        for (const {date, count, remaining} of choices) {
            const label = formatDate(date);
            if ((!label.includes(query) && !date.includes(query)) || date === pickerSource) continue;

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'list-group-item list-group-item-action d-flex justify-content-between gap-2';
            const description = document.createElement('span');
            description.textContent = `${label} · ${count} Bill`;
            const amount = document.createElement('strong');
            amount.textContent = `${money.format(remaining)} đ`;
            button.append(description, amount);
            button.addEventListener('click', () => {
                const moved = Math.min(remaining, transferLimit);
                const difference = transferLimit - remaining;
                const differenceNote = difference === 0 ? '' : ` Chênh lệch ${difference > 0 ? 'dư' : 'thiếu'} ${money.format(Math.abs(difference))} đ sẽ được lưu riêng.`;
                if (window.confirm(`Chuyển ${money.format(moved)} đ từ ngày ${formatDate(pickerSource)} sang ngày ${label}?${differenceNote}`)) {
                    transferForm.elements.paid_date.value = pickerSource;
                    transferForm.elements.open_date.value = date;
                    transferForm.requestSubmit();
                }
            });
            results.append(button);
        }
        if (!results.childElementCount) results.textContent = 'Không tìm thấy ngày mua còn phải thu để chọn.';
    }

    function openTransferPicker(date, paid) {
        transferLimit = paid;
        pickerSource = date;
        picker.querySelector('[data-voucher-picker-context]').textContent =
            `Chọn ngày nhận khoản thu đã phân bổ cho ngày ${formatDate(date)}.`;
        search.value = '';
        renderChoices();
        picker.showModal();
        search.focus();
    }

    search?.addEventListener('input', renderChoices);
    const cutoffAmounts = Object.entries(JSON.parse(workspace.parentElement.querySelector('[data-voucher-cutoff-amounts]')?.textContent || '{}'));
    dateInput?.addEventListener('change', render);

    function render() {
        if (!form) return;
        list.replaceChildren();
        fields.replaceChildren();
        let total = 0;
        for (const [date, amount] of [...days].sort()) {
            total += Number(amount);
            const label = formatDate(date);
            const hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'purchase_dates[]';
            hidden.value = date;
            if (!usesAmountOnly()) fields.append(hidden);

            const row = document.createElement('li');
            row.textContent = `${label} · ${money.format(amount)} đ `;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm btn-link py-0';
            remove.textContent = 'Bỏ';
            remove.setAttribute('aria-label', `Bỏ ngày ${label} khỏi phiếu`);
            remove.addEventListener('click', () => {
                days.delete(date);
                render();
                (findButtons().find(button => button.dataset.voucherDate === date) ?? amountInput).focus();
            });
            row.append(remove);
            list.append(row);
        }
        if (cutoff) {
            cutoff.hidden = dateInput.disabled = usesAmountOnly() || days.size > 0;
        }
        amountInput.value = !cutoff || days.size ? total : cutoffAmounts.reduce(
            (sum, [date, amount]) => date <= dateInput.value ? sum + Number(amount) : sum, 0
        );
        renderDebtAfterRequest();
        totalLabel.textContent = days.size ? `${days.size} ngày · Phải thu ${money.format(total)} đ` : 'Chưa chọn ngày mua.';
        for (const button of findButtons()) {
            const date = button.dataset.voucherDate;
            const selected = days.has(date);
            button.textContent = selected ? 'Bỏ' : 'Thêm';
            button.setAttribute('aria-label', `${button.textContent} ngày ${formatDate(date)}`);
            button.setAttribute('aria-pressed', String(selected));
            button.disabled = usesAmountOnly() || (!selected && days.size >= 100);
        }
        workspace.querySelectorAll('[data-voucher-purchase-pagination] a').forEach(link => {
            link.href = purchaseUrl(link.href);
        });
    }

    let loading;
    async function loadPurchases(href) {
        const url = purchaseUrl(href);
        const panel = workspace.querySelector('#debt-voucher-purchases');
        loading?.abort();
        const request = new AbortController();
        loading = request;
        panel.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(url, {signal: request.signal});
            if (!response.ok) throw new Error('Could not load purchases');
            const html = new DOMParser().parseFromString(await response.text(), 'text/html');
            const next = html.querySelector('#debt-voucher-purchases');
            if (!next) throw new Error('Purchase list missing');
            if (request.signal.aborted) return;
            panel.replaceWith(next);
            render();
        } catch {
            if (!request.signal.aborted) window.location.assign(url);
        } finally {
            if (loading === request) {
                loading = null;
                panel.removeAttribute('aria-busy');
            }
        }
    }

    workspace.addEventListener('change', event => {
        if (event.target.matches('[data-voucher-purchase-size]')) loadPurchases(event.target.value);
    });
    workspace.addEventListener('click', event => {
        const hold = event.target.closest('[data-voucher-hold]');
        if (hold) {
            const date = hold.dataset.voucherHold;
            const remaining = hold.dataset.remaining;
            holdForm.reset();
            holdForm.querySelector('[data-voucher-hold-date]').value = date;
            holdForm.elements.review_amount.value = remaining;
            holdForm.elements.review_amount.max = remaining;
            holdDialog.querySelector('[data-voucher-hold-context]').textContent =
                `Ngày mua ${formatDate(date)} · Còn phải thu ${money.format(remaining)} đ`;
            holdDialog.showModal();
            holdForm.elements.review_amount.focus();
            return;
        }
        const transferTrigger = event.target.closest('[data-voucher-transfer]');
        if (transferTrigger) {
            openTransferPicker(transferTrigger.dataset.voucherTransfer, Number(transferTrigger.dataset.paid));
            return;
        }
        const button = event.target.closest('[data-voucher-date]');
        if (button) {
            const date = button.dataset.voucherDate;
            if (days.has(date)) days.delete(date);
            else if (days.size < 100) {
                days.set(date, Number(button.dataset.amount));
            }
            render();
            return;
        }
        const link = event.target.closest('[data-voucher-purchase-pagination] a');
        if (link && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0) {
            event.preventDefault();
            loadPurchases(link.href);
        }
    });
    if (amountOnlyInput) updateVoucherMode();
    else render();
});
