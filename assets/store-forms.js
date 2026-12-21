/* Store settings, declarations and manual receipts. Never replay a mutation. */
(function () {
	'use strict';

	async function submit(scope, button, url, data, once) {
		if (scope.dataset.sending || scope.dataset.submitted) return;
		const result = scope.querySelector('[data-store-result]');
		scope.dataset.sending = '1';
		button.setAttribute('aria-disabled', 'true');
		result.textContent = 'Se transmite…';
		const controller = new AbortController();
		const timer = setTimeout(() => controller.abort(), 45000);
		try {
			const response = await fetch(url, {
				method: 'POST', credentials: 'same-origin', body: data, signal: controller.signal
			});
			const payload = await response.json();
			if (typeof payload.data !== 'string') throw new Error('Invalid response');
			result.textContent = payload.data;
			result.classList.toggle('is-error', !payload.success);
			if (response.ok && payload.success && once) {
				scope.dataset.submitted = '1';
				button.textContent = scope.matches('form') ? 'Retragere înregistrată' : 'Confirmare trimisă';
			}
		} catch (error) {
			result.classList.add('is-error');
			result.textContent = 'Rezultatul nu poate fi confirmat. Verificați înregistrarea înainte de a retrimite.';
		} finally {
			clearTimeout(timer);
			delete scope.dataset.sending;
			if (!scope.dataset.submitted) button.removeAttribute('aria-disabled');
		}
	}

	document.addEventListener('submit', function (event) {
		const form = event.target;
		if (!form.matches('form[data-schrack-store-form]')) return;
		event.preventDefault();
		const button = form.querySelector('button[type="submit"]');
		submit(form, button, form.dataset.schrackStoreForm, new FormData(form), form.classList.contains('schrack-account__return-form'));
	});

	document.addEventListener('click', function (event) {
		const button = event.target.closest('button[data-resend-receipt]');
		if (!button) return;
		const data = new FormData();
		data.set('action', 'schrack_resend_receipt');
		data.set('receipt_id', button.dataset.resendReceipt);
		data.set('order_id', button.dataset.order);
		data.set('receipt_nonce', button.dataset.nonce);
		submit(button.parentElement, button, window.ajaxurl, data, true);
	});
}());
