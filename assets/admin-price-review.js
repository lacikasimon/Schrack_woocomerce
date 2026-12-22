(() => {
	'use strict';
	const root = document.getElementById('schrack-price-review');
	if (!root) return;

	const get = selector => root.querySelector(selector);
	const control = name => get('[data-op="' + name + '"]');
	const form = get('[data-search]');
	const body = get('[data-results] tbody');
	const number = new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 6 });
	const money = new Intl.NumberFormat('ro-RO', {
		style: 'currency', currency: root.dataset.currency,
		minimumFractionDigits: Number(root.dataset.decimals), maximumFractionDigits: Number(root.dataset.decimals)
	});
	const names = {
		blocked: 'Blocat', approved: 'Aprobat',
		pending: 'De corectat', review: 'De verificat', protected: 'Protejat',
		fixed: 'Corectat', changed: 'Omis', failed: 'Eroare'
	};
	const phases = {
		idle: 'Pornește o previzualizare pentru a verifica produsele.',
		scan: 'Se verifică produsele.', ready: 'Previzualizarea este gata.',
		apply: 'Se corectează prețurile.', done: 'Procesarea s-a încheiat.'
	};
	let view, busy = false, running = false, timer, failures = 0, lastRows = '';
	let filter = '', search = '', page = 1;
	const quantities = new Map();
	const feedback = get('[data-feedback]');
	const active = () => ['scan', 'apply'].includes(view?.state.phase);

	function controls() {
		const state = view?.state;
		const canApply = !busy && !running && state?.phase === 'ready' && view.counts.pending > 0;
		const canInspect = !busy && !running && ['ready', 'done'].includes(state?.phase);
		control('blocked').disabled = control('approved').disabled = busy;
		control('preview').disabled = busy || running || !view;
		control('status').disabled = busy || running;
		control('apply').disabled = !canApply;
		control('pause').hidden = !running;
		control('resume').hidden = running || !active();
		control('resume').disabled = busy;
		control('prev').disabled = busy || page <= 1;
		control('next').disabled = busy || !view || page >= view.pages;
		body.querySelectorAll('button').forEach(button => {
			button.disabled = button.dataset.op === 'inspect' ? !canInspect : !canApply;
		});
		body.querySelectorAll('input').forEach(field => { field.readOnly = !canInspect; });
		form.querySelector('[type=submit]').disabled = busy;
		if (!view) return;
		const progress = get('progress');
		progress.hidden = !active();
		const applying = state.phase === 'apply';
		const completed = view.counts.fixed + view.counts.failed + view.counts.changed;
		progress.max = Math.max(1, applying ? completed + view.counts.pending : state.last ?? 1);
		progress.value = applying ? completed : state.cursor ?? 0;
		const text = active() && !running ? 'Procesare întreruptă. Progresul este salvat.' : phases[state.phase];
		get('[data-progress]').textContent = text + (state.id ?
			' Verificate ' + number.format(state.scanned) + ' · Corectate ' + number.format(view.counts.fixed) + ' · Început la ' + state.started : '');
	}

	function cell(tr, main, detail = '') {
		const td = tr.insertCell();
		const label = document.createElement('strong');
		label.textContent = main;
		td.append(label, document.createTextNode(detail));
		return td;
	}

	function render() {
		get('[data-results]').hidden = !view.state.id;
		root.querySelectorAll('[data-count]').forEach(node => {
			node.textContent = number.format(node.dataset.count === 'scanned' ? view.state.scanned : view.counts[node.dataset.count]);
		});
		get('[data-page]').textContent = page + ' / ' + view.pages;
		const signature = JSON.stringify([view.rows, active()]);
		if (signature === lastRows) return;
		lastRows = signature;
		const content = document.createDocumentFragment();
		for (const item of view.rows) {
			const tr = document.createElement('tr');
			const product = cell(tr, item.sku || '#' + item.id, item.name);
			if (item.sync) {
				const sync = document.createElement('small');
				sync.textContent = 'Sincronizat ' + item.sync;
				product.append(document.createElement('br'), sync);
			}
			const basis = item.unit ? number.format(item.unit) + ' ' + item.measure : '—';
			const quote = cell(tr, item.raw ? money.format(item.raw) : '—', '/ ' + basis + (item.source === 'catalog' ? ' · catalog' : ''));
			if (item.received) {
				const info = document.createElement('small');
				info.textContent = 'Ofertă primită la ' + item.received;
				quote.append(document.createElement('br'), info);
			}
			cell(tr, item.cost ? number.format(item.cost) : '—', item.new_cost ? '→ ' + number.format(item.new_cost) : '');
			cell(tr, item.old ? money.format(item.old) : '—', item.new ? '→ ' + money.format(item.new) : '');
			const message = {
				fixed: 'Prețul unitar a fost salvat.',
				changed: 'Date schimbate sau acces restricționat. Reia analiza.',
				failed: 'Salvarea nu a putut fi confirmată. Verifică produsul.'
			}[item.status] || item.reason;
			cell(tr, names[item.status], message).className = 'spr-' + item.status;
			const td = tr.insertCell();
			const inspect = item.status === 'blocked' && item.can_sign;
			if (inspect && !item.unit) {
				const label = document.createElement('label');
				label.textContent = 'Cantitate confirmată ' + item.measure;
				const field = document.createElement('input');
				field.type = 'text';
				field.inputMode = 'numeric';
				field.className = 'spr-quantity';
				field.maxLength = 9;
				field.value = quantities.get(item.id) || '';
				field.addEventListener('input', () => quantities.set(item.id, field.value));
				label.append(field);
				td.append(label);
			}
			if (item.status === 'pending' || inspect) {
				const button = document.createElement('button');
				button.type = 'button';
				button.className = 'button';
				button.textContent = inspect ? 'Verifică oferta' : 'Corectează';
				button.dataset.op = inspect ? 'inspect' : 'one';
				button.dataset.id = item.id;
				button.setAttribute('aria-label', button.textContent + ' ' + item.sku);
				td.append(button);
			}
			content.append(tr);
		}
		if (!view.rows.length) {
			const tr = document.createElement('tr');
			cell(tr, active() ? 'Niciun rezultat pentru filtrul actual până acum.' : 'Niciun rezultat pentru filtrul actual.').colSpan = 6;
			content.append(tr);
		}
		body.replaceChildren(content);
	}

	function schedule() {
		clearTimeout(timer);
		if (busy || document.hidden) return;
		if (failures) {
			timer = setTimeout(() => send('status'), Math.min(30000, 1500 * 2 ** failures));
		} else if (running && active()) {
			timer = setTimeout(() => send('step'), 180);
		}
	}

	async function send(operation, id = '', extra = {}) {
		if (busy || document.hidden) return;
		clearTimeout(timer);
		const focused = document.activeElement;
		const readOnly = operation === 'status';
		busy = true;
		controls();
		if (operation === 'preview') get('[data-progress]').textContent = 'Se pregătește previzualizarea…';
		if (operation === 'apply' || operation === 'one') get('[data-progress]').textContent = 'Se verifică din nou datele și se salvează prețurile…';
		const data = new URLSearchParams({
			action: 'schrack_price_review', nonce: root.dataset.nonce, operation,
			job: view?.state.id || '', revision: view?.state.revision || 0,
			confirm: ['one', 'apply', 'approve'].includes(operation) ? 'yes' : '',
			product: id, filter, search, page, ...extra
		});
		const errorBox = get('[data-error]');
		if (!failures) errorBox.textContent = '';
		let denied = false;
		try {
			const response = await fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: data });
			denied = response.status === 401 || response.status === 403;
			const result = await response.json();
			if (!response.ok || !result.success) {
				throw new Error(result?.data?.message || 'Cerere refuzată. Verifică sesiunea și permisiunile.');
			}
			if (operation === 'inspect') return result.data.offer;
			if (view?.state.id !== result.data.state.id) {
				quantities.clear();
				feedback.textContent = '';
			}
			if (readOnly && view && (view.state.id !== result.data.state.id || view.state.revision !== result.data.state.revision)) running = false;
			view = result.data;
			page = view.page;
			if (failures) errorBox.textContent = 'Starea a fost actualizată după întrerupere. Verifică rezultatele înainte de a continua.';
			failures = 0;
			if (!active()) running = false;
			render();
			return true;
		} catch (error) {
			// A lost response might have committed. Retry only the read-only status call.
			running = false;
			failures = denied ? 0 : failures + 1;
			errorBox.textContent = (error.message || 'Conexiune întreruptă.') + (denied ? '' : ' Se verifică starea. Operația nu se repetă automat.');
			if (['inspect', 'approve'].includes(operation)) feedback.textContent = errorBox.textContent;
		} finally {
			busy = false;
			controls();
			if (document.activeElement === document.body && root.contains(focused) && !focused.disabled && !focused.hidden) {
				focused.focus({ preventScroll: true });
			} else if (document.activeElement === document.body && id) {
				form.elements.sku.focus({ preventScroll: true });
			}
			schedule();
		}
	}

	form.addEventListener('submit', event => {
		event.preventDefault();
		if (busy) return;
		search = form.elements.sku.value.trim();
		filter = form.elements.status.value;
		page = 1;
		send('status');
	});

	root.addEventListener('click', async event => {
		const button = event.target.closest('button[data-op]');
		if (!button || button.disabled) return;
		const op = button.dataset.op;
		if (op === 'pause') {
			running = false;
			clearTimeout(timer);
			controls();
			return;
		}
		if (busy) return;
		if (op === 'blocked' || op === 'approved') {
			form.elements.status.value = op;
			form.requestSubmit();
			return;
		}
		if (op === 'inspect') {
			const id = button.dataset.id;
			const input = button.closest('td').querySelector('input');
			const unit = input?.value.trim() || '';
			if (input && !/^[1-9][0-9]{0,8}$/.test(unit)) {
				input.setCustomValidity('Introdu cantitatea întreagă confirmată de Schrack.');
				input.reportValidity();
				input.setCustomValidity('');
				return;
			}
			feedback.textContent = 'Se verifică oferta…';
			const offer = await send('inspect', id, { unit });
			if (!offer) return;
			const details = [
				offer.sku + ' · ' + offer.name,
				'Ofertă: ' + number.format(offer.raw) + ' ' + root.dataset.currency + ' / ' + number.format(offer.unit) + ' ' + offer.measure,
				'Cost unitar: ' + number.format(offer.new_cost) + ' ' + root.dataset.currency,
				'Preț actual: ' + (offer.old ? money.format(offer.old) : '—'),
				'Preț nou: ' + money.format(offer.new),
				'',
				'Ai verificat suma și cantitatea la Schrack și aprobi acest preț doar pentru oferta afișată?'
			];
			if (document.hidden || !window.confirm(details.join('\n'))) {
				feedback.textContent = 'Oferta nu a fost aprobată. Prețul a rămas neschimbat.';
				return;
			}
			feedback.textContent = 'Se salvează aprobarea…';
			if (await send('approve', id, { unit, ticket: offer.ticket })) {
				quantities.delete(offer.id);
				feedback.textContent = offer.sku + ' · Preț aprobat și salvat: ' + money.format(offer.new) + '.';
			}
			return;
		}
		if (op === 'prev' || op === 'next') {
			page += op === 'prev' ? -1 : 1;
			send('status');
			return;
		}
		if (op === 'preview') {
			if (view.state.id && !window.confirm('Înlocuiești rezultatele anterioare cu o analiză nouă? Produsele nu vor fi modificate.')) return;
			page = 1;
		}
		if (op === 'apply' && !window.confirm('Corectezi toate cele ' + view.counts.pending + ' produse eligibile de pe toate paginile, inclusiv cele ascunse de filtru?')) return;
		if (op === 'one') {
			const item = view.rows.find(row => String(row.id) === button.dataset.id);
			if (!item || !window.confirm('Corectezi ' + item.sku + ' de la ' + money.format(item.old) + ' la ' + money.format(item.new) + '?')) return;
		}
		running = ['preview', 'resume', 'apply'].includes(op);
		send(op === 'resume' ? 'step' : op, button.dataset.id);
	});
	root.addEventListener('schrack-exclusion-changed', () => {
		if (!busy && !running && view?.state.id) send('status');
	});
	document.addEventListener('visibilitychange', () => {
		if (!document.hidden && !view && !failures) send('status');
		else schedule();
	});
	send('status');
})();
