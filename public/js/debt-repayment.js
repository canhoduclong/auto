(() => {
    const root = document.getElementById('debt-repayment-plan');
    if (!root) return;
    const panel = root.querySelector('#rp-message');
    const text = root.querySelector('#rp-text');
    const status = root.querySelector('#rp-status');
    const preview = root.querySelector('#rp-preview');
    const show = visible => {
        panel.hidden = !visible;
        preview.setAttribute('aria-expanded', String(visible));
    };
    preview.addEventListener('click', () => show(panel.hidden));
    root.querySelector('#rp-close').addEventListener('click', () => show(false));
    root.querySelectorAll('[data-rp-copy]').forEach(button => button.addEventListener('click', async () => {
        const wasHidden = panel.hidden;
        try {
            if (window.isSecureContext && navigator.clipboard) {
                await navigator.clipboard.writeText(text.value);
            } else {
                show(true);
                text.focus({preventScroll:true});
                text.select();
                if (!document.execCommand('copy')) throw new Error('copy');
                show(!wasHidden);
                button.focus({preventScroll:true});
            }
            status.textContent = 'Đã sao chép số liệu đã lưu. Bạn có thể dán vào Zalo.';
        } catch {
            show(true);
            text.focus();
            text.select();
            status.textContent = 'Hãy nhấn Ctrl+C hoặc chọn Sao chép để lấy nội dung đã chọn.';
        }
    }));
    root.querySelector('#rp-size').addEventListener('change', event => {
        const url = new URL(location.href);
        url.searchParams.set('repayment_size', event.target.value);
        url.searchParams.delete('repayment_page');
        url.hash = 'repayment-payments';
        location.assign(url);
    });
})();
