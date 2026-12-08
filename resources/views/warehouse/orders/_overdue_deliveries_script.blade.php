        const overdueForm = document.getElementById('warehouse-overdue-form');
        if (overdueForm) {
            const modal = overdueForm.closest('.modal');
            const title = document.getElementById('warehouse-overdue-title');
            const listBody = overdueForm.querySelector('.modal-body');
            const selected = document.getElementById('warehouse-overdue-selected');
            const close = document.getElementById('warehouse-overdue-close');
            const rows = document.getElementById('warehouse-overdue-rows');
            const checkAll = document.getElementById('warehouse-overdue-all');
            const submit = overdueForm.querySelector('[type="submit"]');
            const result = document.getElementById('warehouse-overdue-result');
            const spinner = submit.querySelector('[data-overdue-spinner]');
            const submitLabel = submit.querySelector('[data-overdue-submit-label]');
            const checkboxes = () => Array.from(rows.querySelectorAll('input[type="checkbox"]'));
            let saving = false;

            function updateOverdueSelection() {
                const boxes = checkboxes();
                const count = boxes.filter(box => box.checked).length;
                selected.textContent = `Đã chọn ${count} đơn`;
                document.getElementById('warehouse-overdue-empty').hidden = boxes.length > 0;
                document.querySelector('[data-overdue-count]').textContent = boxes.length;
                document.getElementById('warehouse-overdue-trigger').disabled = boxes.length === 0;
                checkAll.checked = boxes.length > 0 && count === boxes.length;
                checkAll.indeterminate = count > 0 && count < boxes.length;
                checkAll.disabled = saving || boxes.length === 0;
                boxes.forEach(box => { box.disabled = saving; });
                submit.disabled = saving || count === 0;
            }

            function showOverdueResult(message, tone) {
                result.textContent = message;
                result.className = `alert alert-${tone} mx-3 mt-2 mb-2`;
                result.hidden = false;
            }

            function setOverdueCompletion(completed) {
                title.textContent = completed ? 'Hoàn thành' : 'Danh sách đơn giao trễ';
                listBody.hidden = completed;
                selected.hidden = completed;
                submit.hidden = completed;
                close.classList.toggle('btn-success', completed);
                close.classList.toggle('btn-outline-secondary', !completed);
                if (completed && modal.classList.contains('show')) close.focus();
            }

            modal.addEventListener('show.bs.modal', () => {
                if (saving) return;
                setOverdueCompletion(false);
                result.hidden = true;
            });

            async function refreshOverdueOrders(ids) {
                const url = new URL(window.location.href);
                url.searchParams.set('date', overdueForm.elements.date.value);
                url.searchParams.set('packing_update', '1');
                const response = await fetch(url, {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    cache: 'no-store',
                });
                if (!response.ok) throw new Error();
                const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
                const freshList = fresh.getElementById('warehouse-packing-list');
                const freshRows = fresh.getElementById(rows.id);
                const summary = document.getElementById('warehouse-packing-summary');
                const freshSummary = fresh.getElementById(summary.id);
                if (!freshList || !freshRows || !freshSummary) throw new Error();

                const checkedIds = new Set(checkboxes().filter(box => box.checked).map(box => box.value));
                rows.replaceChildren(...freshRows.children);
                checkboxes().forEach(box => { box.checked = checkedIds.has(box.value); });
                summary.replaceChildren(...freshSummary.children);
                document.getElementById('warehouse-packing-tab-count').textContent = freshSummary.dataset.orderCount;
                const freshPrint = fresh.querySelector('.wh-orders-print-sheet');
                if (freshPrint) document.querySelector('.wh-orders-print-sheet')?.replaceWith(freshPrint);

                const list = document.getElementById(freshList.id);
                const hasOrders = freshList.querySelector('.js-order-card') !== null;
                for (const id of ids) {
                    const card = document.getElementById(`order-card-${id}`);
                    const nextCard = fresh.getElementById(`order-card-${id}`);
                    const observed = card?.querySelector('.js-order-card');
                    if (observed) priorityObserver?.unobserve(observed);
                    if (card && nextCard) {
                        const collapsed = card.querySelector('.wh-order-card-grid')?.classList.contains('is-order-collapsed');
                        card.replaceWith(nextCard);
                        const grid = nextCard.querySelector('.wh-order-card-grid');
                        if (grid && collapsed) setOrderCardCollapsed(grid, true);
                        bindOrderCardControls(nextCard);
                    } else {
                        card?.remove();
                    }

                    for (const selector of [`.wh-order-nav-pill[data-order-id="${id}"]`, `[data-priority-order-id="${id}"]`]) {
                        const current = list.querySelector(selector);
                        const updated = freshList.querySelector(selector);
                        if (current && updated) current.replaceWith(updated);
                        else current?.remove();
                    }
                }

                if (!hasOrders) {
                    list.replaceChildren(...freshList.children);
                    if (allDetailsToggle) allDetailsToggle.hidden = true;
                }
                syncAllDetailsToggle();
            }

            checkAll.addEventListener('change', () => {
                checkboxes().forEach(box => { box.checked = checkAll.checked; });
                updateOverdueSelection();
            });
            rows.addEventListener('change', updateOverdueSelection);
            overdueForm.addEventListener('submit', async event => {
                event.preventDefault();
                if (saving || submit.disabled) return;

                const body = new FormData(overdueForm);
                saving = true;
                spinner.hidden = false;
                submitLabel.textContent = 'Đang lưu…';
                const selectedCount = body.getAll('order_ids[]').length;
                showOverdueResult(`Đang cho phép ${selectedCount} đơn tiếp tục giao…`, 'info');
                updateOverdueSelection();

                try {
                    const response = await fetch(overdueForm.action, {
                        method: 'POST',
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        body,
                    });
                    const payload = await response.json();
                    if (!response.ok) throw new Error(payload.message || 'Không thể cập nhật đơn giao trễ.');

                    const resumed = new Set(payload.resumed_ids.map(String));
                    checkboxes().filter(box => resumed.has(box.value)).forEach(box => box.closest('label').remove());
                    submitLabel.textContent = 'Đang làm mới…';
                    showOverdueResult(payload.message + ' Đang cập nhật danh sách…', 'info');

                    try {
                        await refreshOverdueOrders(payload.resumed_ids);
                        const completed = resumed.size > 0 && payload.skipped_count === 0;
                        showOverdueResult(payload.message, completed ? 'success' : 'warning');
                        setOverdueCompletion(completed);
                    } catch {
                        showOverdueResult(payload.message + ' Danh sách trên màn hình chưa đồng bộ. Hãy tải lại khi thuận tiện.', 'warning');
                    }
                } catch (error) {
                    showOverdueResult(error.message || 'Không thể cập nhật đơn giao trễ.', 'danger');
                } finally {
                    saving = false;
                    spinner.hidden = true;
                    submitLabel.textContent = 'Cho phép tiếp tục giao';
                    updateOverdueSelection();
                }
            });
            updateOverdueSelection();
        }
