        const saleChangeForm = document.getElementById('warehouse-sale-change-form');
        if (saleChangeForm) {
            const table = document.getElementById('warehouse-sale-change-table');
            const pendingTitle = document.getElementById('warehouse-sale-change-pending-title');
            const confirmedPanel = document.getElementById('warehouse-sale-change-confirmed');
            const confirmedRows = confirmedPanel.querySelector('tbody');
            const confirmedCount = confirmedPanel.querySelector('[data-confirmed-count]');
            const checkAll = document.getElementById('warehouse-sale-change-all');
            const submit = saleChangeForm.querySelector('[type="submit"]');
            const spinner = submit.querySelector('.spinner-border');
            const label = submit.querySelector('[data-confirm-label]');
            const count = saleChangeForm.querySelector('[data-selected-count]');
            const result = document.getElementById('warehouse-sale-change-result');
            const boxes = () => Array.from(table.querySelectorAll('[data-sale-change-select]'));
            let saving = false;

            function syncSaleChangeSelection() {
                const available = boxes();
                const selected = available.filter(box => box.checked).length;
                checkAll.checked = available.length > 0 && selected === available.length;
                checkAll.indeterminate = selected > 0 && selected < available.length;
                checkAll.disabled = saving || available.length === 0;
                submit.disabled = saving || selected === 0;
                available.forEach(box => { box.disabled = saving; });
                count.textContent = `Đã chọn ${selected} đơn`;
                saleChangeForm.hidden = available.length === 0;
                table.hidden = table.querySelector('tbody tr') === null;
                pendingTitle.hidden = table.hidden;
            }

            function showSaleChangeResult(message, tone) {
                result.className = `alert alert-${tone} m-2`;
                result.textContent = message;
                result.hidden = false;
            }

            checkAll.addEventListener('change', () => {
                boxes().forEach(box => { box.checked = checkAll.checked; });
                syncSaleChangeSelection();
            });
            table.addEventListener('change', syncSaleChangeSelection);

            saleChangeForm.addEventListener('submit', async event => {
                event.preventDefault();
                const selected = boxes().filter(box => box.checked);
                if (saving || selected.length === 0) return;

                const body = new FormData(saleChangeForm);
                selected.forEach((box, index) => {
                    body.append(`changes[${index}][order_id]`, box.value);
                    body.append(`changes[${index}][through_id]`, box.dataset.throughId);
                });
                saving = true;
                spinner.hidden = false;
                label.textContent = 'Đang xác nhận…';
                showSaleChangeResult(`Đang xác nhận thay đổi cho ${selected.length} đơn…`, 'info');
                syncSaleChangeSelection();

                try {
                    const response = await fetch(saleChangeForm.action, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        body,
                    });
                    const payload = await response.json();
                    if (!response.ok) throw new Error(payload.message || 'Không thể xác nhận thay đổi.');

                    for (const update of payload.orders) {
                        const row = table.querySelector(`[data-sale-change-order="${update.id}"]`);
                        if (update.pending) row?.insertAdjacentHTML('beforebegin', update.row);
                        row?.remove();

                        const confirmedRow = confirmedRows.querySelector(`[data-sale-change-order="${update.id}"]`);
                        if (confirmedRow) {
                            confirmedRow.insertAdjacentHTML('beforebegin', update.confirmed_row);
                            confirmedRow.remove();
                        } else {
                            confirmedRows.insertAdjacentHTML('beforeend', update.confirmed_row);
                        }

                        const card = document.getElementById(`order-card-${update.id}`)?.querySelector('.js-order-card');
                        if (card) {
                            card.classList.toggle('sale-change-pending', update.pending);
                            card.classList.toggle('sale-change-confirmed', !update.pending);
                            card.querySelector('[data-sale-change-banner]')?.remove();
                            card.insertAdjacentHTML('afterbegin', update.banner);
                        }
                    }
                    const acknowledged = Array.from(confirmedRows.rows);
                    acknowledged.sort((a, b) => Number(a.dataset.sequence) - Number(b.dataset.sequence));
                    confirmedRows.append(...acknowledged);
                    confirmedCount.textContent = acknowledged.length;
                    confirmedPanel.hidden = acknowledged.length === 0;
                    showSaleChangeResult(payload.message, payload.skipped ? 'warning' : 'success');
                } catch (error) {
                    showSaleChangeResult(error.message || 'Không thể xác nhận thay đổi.', 'danger');
                } finally {
                    saving = false;
                    spinner.hidden = true;
                    label.textContent = 'Xác nhận';
                    syncSaleChangeSelection();
                }
            });

            syncSaleChangeSelection();
        }
