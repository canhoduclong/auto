        @include('shared.overdue-deliveries-script')

        async function refreshPackingOverdueOrders(ids, refreshRows, overdueForm) {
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
            const summary = document.getElementById('warehouse-packing-summary');
            const freshSummary = fresh.getElementById(summary.id);
            if (!freshList || !freshSummary) throw new Error();

            refreshRows(fresh);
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

        bindOverdueDeliveries(refreshPackingOverdueOrders);
