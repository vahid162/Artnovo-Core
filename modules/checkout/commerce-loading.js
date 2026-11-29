(($) => {
	if (!$) return;

	const checkout = 'form.checkout.woocommerce-checkout';
	const submission = 'در حال ثبت سفارش';
	const gateway = (form) => form.querySelector('[name="payment_method"]:checked')?.value === 'artnovo_gpante';
	const transfer = (sanpay) => sanpay ? 'در حال انتقال به درگاه SanPay' : 'در حال انتقال';

	function show(form, message) {
		const button = form.querySelector('button#place_order');
		if (!button || form.classList.contains('has-custom-place-order-button')) return;
		let status = form.querySelector('[data-artnovo-order-announcement]');
		if (message) {
			if (!status) {
				status = document.createElement('span');
				status.className = 'screen-reader-text';
				status.setAttribute('role', 'status');
				status.setAttribute('data-artnovo-order-announcement', '');
				form.append(status);
			}
			button.setAttribute('data-artnovo-order-status', message);
		} else {
			button.removeAttribute('data-artnovo-order-status');
		}
		if (status) status.textContent = message;
	}

	$.ajaxPrefilter((options, original, request) => {
		let url;
		try { url = new URL(options.url, location.href); } catch { return; }
		if (url.origin !== location.origin || url.searchParams.get('wc-ajax') !== 'checkout') return;
		const form = document.querySelector(checkout + '.processing');
		if (!form) return;

		show(form, submission);
		const sanpay = gateway(form);
		const nativeForm = $(form);
		nativeForm.one('checkout_place_order_success.artnovoLoading', (event) => {
			if (event.result !== false) show(form, transfer(sanpay));
		});
		request.always(() => {
			// WooCommerce installs its per-request callbacks after prefilters run.
			queueMicrotask(() => {
				nativeForm.off('checkout_place_order_success.artnovoLoading');
				if (!form.classList.contains('processing')) show(form, '');
			});
		});
	});

	document.addEventListener('submit', (event) => {
		const form = event.target;
		if (!form.matches('body.woocommerce-order-pay form#order_review')) return;
		queueMicrotask(() => {
			if (!event.defaultPrevented) show(form, gateway(form) ? transfer(true) : submission);
		});
	});

	window.addEventListener('pageshow', (event) => {
		if (!event.persisted) return;
		for (const form of document.querySelectorAll(checkout + ', body.woocommerce-order-pay form#order_review')) {
			show(form, '');
		}
	});
})(window.jQuery);
