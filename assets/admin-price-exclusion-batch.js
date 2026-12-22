(() => {
	'use strict';
	const root = document.querySelector('[data-exclusion-batch]');
	if (!root) return;

	const get = selector => root.querySelector(selector);
	const control = name => get('[data-list="' + name + '"]');
	const form = get('[data-list-form]');
	const { codes, mode, file } = form.elements;
	const filter = get('[data-list-filter]');
	const error = get('[data-list-error]');
	const progress = get('[data-list-progress]');
	const decimals = Number(root.closest('#schrack-price-review').dataset.decimals);
	const price = new Intl.NumberFormat('ro-RO', { minimumFractionDigits: decimals, maximumFractionDigits: Math.max(decimals, 6) });
	const quantity = new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 6 });
	const amount = (value, currency) => value == null || value === '' || !Number.isFinite(Number(value))
		? '—' : price.format(value) + ' ' + currency;
	const labels = {
		scan: 'De verificat', pending: 'De modificat', unchanged: 'Deja în starea cerută',
		ineligible: 'Neeligibile pentru aprobare',
		duplicate: 'Duplicat', missing: 'Cod negăsit', ambiguous: 'Mai multe produse',
		restricted: 'Altă sursă sau fără acces', saved: 'Salvate',
		stale: 'Date schimbate, omise', failed: 'Erori la salvare'
	};
	for (const [value, label] of Object.entries(labels)) filter.add(new Option(label, value));
	let view, original, busy = false, running = false, changed = false, failures = 0, timer;
	const active = () => ['scan', 'apply'].includes(view?.state.phase);
	const dirty = () => view?.state.id && (original !== codes.value || view.state.mode !== mode.value);
	const operations = { exclude: 'Excludere', include: 'Reincludere', approve: 'Aprobarea ofertelor' };

	function controls() {
		const phase = view?.state.phase;
		const locked = busy || running;
		form.querySelector('button').disabled = locked || !view || failures > 0;
		codes.readOnly = locked;
		mode.disabled = file.disabled = locked;
		get('[data-manual-help]').hidden = mode.value === 'approve';
		get('[data-approval-help]').hidden = mode.value !== 'approve';
		control('refresh').disabled = locked;
		control('pause').hidden = !running;
		control('resume').hidden = !active() || running;
		control('resume').disabled = busy || failures > 0 || dirty();
		control('apply').disabled = locked || failures > 0 || phase !== 'ready' || !view.counts.pending || dirty();
		control('apply').hidden = phase === 'apply' || phase === 'done';
		filter.disabled = locked;
		control('previous').disabled = locked || !view || view.page <= 1;
		control('next').disabled = locked || !view || view.page >= view.pages;
		get('[data-list-dirty]').hidden = !dirty();
		if (!view) return;
		const { state, counts } = view;
		if (phase === 'idle') progress.textContent = '';
		if (phase === 'ready') progress.textContent = 'Previzualizare finalizată. Verifică rezultatele înainte de confirmare.';
		if (phase === 'done') {
			progress.textContent = 'Procesare încheiată. ' + (state.mode === 'approve' ? 'Prețuri aprobate: ' : 'Modificări salvate: ') + counts.saved + '.';
			if (counts.stale) progress.textContent += ' Reia previzualizarea pentru produsele cu date schimbate.';
		}
		if (active()) {
			const action = phase === 'scan' ? 'Verificare' : 'Salvare';
			const done = phase === 'scan' ? state.total - counts.scan : counts.saved + counts.stale + counts.failed;
			const total = phase === 'scan' ? state.total : done + counts.pending;
			progress.textContent = action + ' · ' + done + ' / ' + total + (running ? '' : ' · În pauză. Progresul este salvat.');
		}
	}

	function add(parent, tag, text) {
		const node = document.createElement(tag);
		node.textContent = text;
		parent.append(node);
		return node;
	}

	function render() {
		const { state, counts } = view;
		get('[data-list-results]').hidden = !state.id;
		if (!state.id) return;
		const pricing = state.mode === 'approve';
		get('[data-manual-column]').hidden = pricing;
		root.querySelectorAll('[data-offer-column]').forEach(th => { th.hidden = !pricing; });
		get('[data-current-price]').textContent = ['apply', 'done'].includes(state.phase) ? 'Preț la previzualizare' : 'Preț actual';
		labels.pending = pricing ? 'De aprobat' : 'De modificat';
		labels.saved = pricing ? 'Aprobate' : 'Salvate';
		for (const opt of filter.options) {
			if (opt.value) opt.textContent = labels[opt.value];
			opt.hidden = (pricing && opt.value === 'unchanged') || (!pricing && opt.value === 'ineligible');
		}
		get('[data-list-title]').textContent = operations[state.mode] + ' · ' + state.total + ' poziții';
		control('apply').textContent = (pricing ? 'Aprobă prețurile' : 'Confirmă ' + (state.mode === 'exclude' ? 'excluderea' : 'reincluderea')) + ' (' + counts.pending + ')';
		get('[data-list-page]').textContent = view.page + ' / ' + view.pages;
		const summary = document.createDocumentFragment();
		for (const [key, count] of Object.entries(counts)) {
			if (!count) continue;
			const group = document.createElement('div');
			add(group, 'dt', labels[key]);
			add(group, 'dd', count);
			summary.append(group);
		}
		get('[data-list-counts]').replaceChildren(summary);

		const body = document.createDocumentFragment();
		for (const row of view.rows) {
			const tr = document.createElement('tr');
			const p = row.product;
			add(tr, 'td', row.position);
			add(tr, 'td', row.code);
			add(tr, 'td', p ? p.sku + ' · ' + p.name : '—');
			if (pricing) {
				const basis = p?.unit ? quantity.format(p.unit) + ' ' + p.measure : '?';
				add(tr, 'td', p?.raw ? amount(p.raw, p.currency) + ' / ' + basis : '—');
				add(tr, 'td', amount(p?.current, p?.currency));
				const proposal = add(tr, 'td', amount(p?.new, p?.currency));
				if (p?.new && p.current !== '' && Number(p.new) > Number(p.current)) {
					add(proposal, 'strong', 'Creștere').className = 'spe-held';
				}
			} else {
				const changes = ['pending', 'saved'].includes(row.status);
				const before = p?.excluded ? 'Exclus manual' : (p?.reason ? 'Blocat' : 'Inclus');
				const after = state.mode === 'exclude' ? 'Exclus manual' : (p?.reason ? 'Blocat în continuare' : 'Inclus');
				add(tr, 'td', p ? before + (changes ? ' → ' + after : '') : '—');
			}
			const status = add(tr, 'td', labels[row.status]);
			status.className = 'spe-' + row.status;
			if (p?.reason) add(status, 'div', p.reason).className = 'spe-held';
			body.append(tr);
		}
		if (!view.rows.length) add(add(body, 'tr', ''), 'td', 'Niciun rezultat pentru acest filtru.').colSpan = pricing ? 7 : 5;
		get('tbody').replaceChildren(body);
	}

	function schedule() {
		clearTimeout(timer);
		if (changed && !busy && !running && !document.hidden) {
			changed = false;
			root.dispatchEvent(new CustomEvent('schrack-exclusion-changed', { bubbles: true }));
		}
		if (busy || document.hidden) return;
		if (failures) timer = setTimeout(() => send('status'), Math.min(30000, 1500 * 2 ** failures));
		else if (running && active()) timer = setTimeout(() => send('step'), 200);
	}

	async function send(action, page = view?.page || 1) {
		if (busy || document.hidden) return;
		const focused = document.activeElement;
		clearTimeout(timer);
		busy = true;
		controls();
		const data = new URLSearchParams({
			action: 'schrack_price_review', nonce: root.closest('#schrack-price-review').dataset.nonce,
			operation: 'bulk_' + action, job: view?.state.id || '', revision: view?.state.revision || 0,
			mode: mode.value, page, filter: filter.value
		});
		if (action === 'preview') data.set('codes', codes.value);
		if (action === 'apply') data.set('confirm', 'yes');
		if (!view) data.set('restore', 'yes');
		if (!failures) error.textContent = '';
		let denied = false;
		try {
			const response = await fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: data });
			denied = response.status === 401 || response.status === 403;
			const result = await response.json();
			if (!response.ok || !result.success) throw new Error(result?.data?.message || 'Cerere refuzată.');
			const next = result.data;
			if (!view && next.source !== undefined) {
				original = next.source;
				if (!codes.value) {
					codes.value = original;
					mode.value = next.state.mode;
				}
			} else if (action === 'preview') {
				original = codes.value;
			} else if (view?.state.id !== next.state.id) {
				original = undefined;
				running = false;
			}
			if (view && next.state.id === view.state.id && next.counts.saved > view.counts.saved) changed = true;
			view = next;
			if (failures) error.textContent += ' Stare actualizată. Verifică rezultatele înainte de a continua.';
			failures = 0;
			if (!active()) running = false;
			render();
		} catch (err) {
			running = false;
			failures = denied ? 0 : failures + 1;
			error.textContent = (err.message || 'Conexiune întreruptă.') + (denied ? '' : ' Se verifică starea. Operația nu se repetă automat.');
		} finally {
			busy = false;
			controls();
			if (document.activeElement === document.body && root.contains(focused) && !focused.disabled && !focused.hidden) {
				focused.focus({ preventScroll: true });
			}
			schedule();
		}
	}

	file.addEventListener('change', async () => {
		const source = file.files[0];
		if (!source || busy) return;
		busy = true;
		controls();
		try {
			if (source.size > 1048576) throw new Error('Fișierul depășește 1 MB.');
			const text = await source.text();
			if (codes.value && !window.confirm('Înlocuiești codurile din câmp cu cele din fișier?')) return;
			codes.value = text;
			error.textContent = '';
		} catch (err) {
			error.textContent = err.message || 'Fișierul nu poate fi citit.';
		} finally {
			busy = false;
			controls();
			schedule();
		}
	});
	codes.addEventListener('input', controls);
	mode.addEventListener('change', controls);
	filter.addEventListener('change', () => send('status', 1));
	form.addEventListener('submit', event => {
		event.preventDefault();
		if (!view || busy || running) return;
		if (active() && !window.confirm('Înlocuiești lista întreruptă? Modificările deja salvate se păstrează.')) return;
		if (view.state.mode !== mode.value && ['unchanged', 'ineligible'].includes(filter.value)) filter.value = '';
		running = true;
		send('preview', 1);
	});
	control('apply').addEventListener('click', () => {
		if (busy || running || dirty() || view.state.phase !== 'ready') return;
		const message = view.state.mode === 'approve'
			? 'Ai verificat ofertele și cantitățile? Aprobi costurile și prețurile propuse pentru toate cele ' + view.counts.pending + ' produse eligibile de pe toate paginile, indiferent de filtru? Prețurile de vânzare se vor actualiza imediat.'
			: operations[view.state.mode] + ' · ' + view.counts.pending + ' produse de pe toate paginile, indiferent de filtru. Confirmi?';
		if (!window.confirm(message)) return;
		running = true;
		send('apply', 1);
	});
	control('previous').addEventListener('click', () => send('status', view.page - 1));
	control('next').addEventListener('click', () => send('status', view.page + 1));
	control('refresh').addEventListener('click', () => send('status'));
	control('pause').addEventListener('click', () => {
		running = false;
		controls();
		schedule();
	});
	control('resume').addEventListener('click', () => {
		if (busy || running || dirty() || !active()) return;
		running = true;
		send('step');
	});
	document.addEventListener('visibilitychange', () => {
		if (!document.hidden && !view && !failures) send('status');
		else schedule();
	});
	send('status');
})();
