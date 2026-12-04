(() => {
    const selector = '[data-order-unit-price]';
    const maxPrice = 9_999_999_999_999; // Integer portion of DECIMAL(15, 2).
    const format = value => Number(value).toLocaleString('vi-VN');

    function warn(input, message) {
        const stepper = input.parentElement;
        let feedback = stepper.nextElementSibling;
        if (!feedback?.matches('[data-unit-price-feedback]')) {
            if (!message) return;
            feedback = document.createElement('div');
            feedback.dataset.unitPriceFeedback = '';
            feedback.className = 'small text-danger';
            feedback.setAttribute('role', 'status');
            stepper.after(feedback);
        }
        feedback.textContent = message;
    }

    window.OrderUnitPrice = {
        resolve(event, currentPrice, minPrice, increaseClass) {
            if (event.type === 'click') {
                const button = event.target.closest('button');
                const controls = button.parentElement;
                const input = controls.querySelector(selector) ?? controls.parentElement?.querySelector(selector);
                if (input) warn(input, '');
                const step = button.classList.contains(increaseClass) ? 100 : -100;
                return Math.max(minPrice, currentPrice + step);
            }

            const input = event.target;
            const value = Number(input.value);
            const rounded = Math.round(value / 100) * 100;
            if (!/^\d+$/.test(input.value)) {
                warn(input, 'Đơn giá chỉ được nhập bằng chữ số.');
                return currentPrice;
            }

            const minimum = Math.ceil(minPrice / 100) * 100;
            const price = Math.max(minimum, rounded);
            if (value > maxPrice || price > maxPrice) {
                warn(input, 'Đơn giá vượt quá giới hạn cho phép.');
                return currentPrice;
            }
            const messages = [];
            if (rounded !== value) messages.push(`Đã làm tròn đến hàng trăm: ${format(rounded)}đ.`);
            if (price > rounded) messages.push(`Đơn giá tối thiểu theo hàng trăm là ${format(minimum)}đ.`);
            warn(input, messages.join(' '));
            return price;
        }
    };

    document.addEventListener('input', event => {
        if (!event.target.matches(selector)) return;
        const value = event.target.value;
        warn(event.target, value && !/^\d+$/.test(value) ? 'Đơn giá chỉ được nhập bằng chữ số.' : '');
    });

    document.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.isComposing || !event.target.matches(selector)) return;
        event.preventDefault();
        event.target.blur();
    });
})();
