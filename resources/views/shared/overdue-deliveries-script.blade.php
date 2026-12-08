        function bindOverdueDeliveries(refreshOverdueOrders) {
            const overdueForm = document.getElementById('delivery-overdue-form');
            if (!overdueForm) return;
            const modal = overdueForm.closest('.modal');
            const title = document.getElementById('delivery-overdue-title');
            const listBody = overdueForm.querySelector('.modal-body');
            const selected = document.getElementById('delivery-overdue-selected');
            const close = document.getElementById('delivery-overdue-close');
            const rows = document.getElementById('delivery-overdue-rows');
            const checkAll = document.getElementById('delivery-overdue-all');
            const submit = overdueForm.querySelector('[type="submit"]');
            const result = document.getElementById('delivery-overdue-result');
            const spinner = submit.querySelector('[data-overdue-spinner]');
            const submitLabel = submit.querySelector('[data-overdue-submit-label]');
            const checkboxes = () => Array.from(rows.querySelectorAll('input[type="checkbox"]'));
            let saving = false;

            function updateOverdueSelection() {
                const boxes = checkboxes();
                const count = boxes.filter(box => box.checked).length;
                selected.textContent = `Đã chọn ${count} đơn`;
                document.getElementById('delivery-overdue-empty').hidden = boxes.length > 0;
                document.querySelector('[data-overdue-count]').textContent = boxes.length;
                document.getElementById('delivery-overdue-trigger').disabled = boxes.length === 0;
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

            function refreshRows(fresh) {
                const freshRows = fresh.getElementById(rows.id);
                if (!freshRows) throw new Error('Không thể tải danh sách đơn giao trễ.');
                const checkedIds = new Set(checkboxes().filter(box => box.checked).map(box => box.value));
                rows.replaceChildren(...freshRows.children);
                checkboxes().forEach(box => { box.checked = checkedIds.has(box.value); });
                updateOverdueSelection();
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

                    const completed = resumed.size > 0 && payload.skipped_count === 0;
                    try {
                        await refreshOverdueOrders(payload.resumed_ids, refreshRows, overdueForm);
                        showOverdueResult(payload.message, completed ? 'success' : 'warning');
                    } catch {
                        showOverdueResult(payload.message + ' Danh sách trên màn hình chưa đồng bộ. Hãy tải lại khi thuận tiện.', 'warning');
                    }
                    setOverdueCompletion(completed);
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
            return refreshRows;
        }
