(() => {
	'use strict';
	const root = document.querySelector('[data-price-exclusions]');
	if (!root) return;

	const get = selector => root.querySelector(selector);
	const form = get('[data-exclusion-search]');
	const list = get('[data-products]');
	const notice = get('[data-notice]');
	const editor = root.dataset.product ? JSON.parse(root.dataset.product) : null;
	let busy = false, page = 1, more = false, only = false, search = '';

	async function request(operation, params) {
		const body = new URLSearchParams({
			action: 'schrack_price_review', nonce: root.dataset.nonce, operation, ...params
		});
		const response = await fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body });
		const result = await response.json();
		if (!response.ok || !result.success) throw new Error(result?.data?.message || 'Cerere refuzată.');
		return result.data;
	}

	function row(product) {
		const entry = document.createElement('div');
		entry.className = 'spe-row';
		const info = document.createElement('div');
		if (!editor) {
			const name = document.createElement('strong');
			name.textContent = (product.sku || '#' + product.id) + ' · ' + product.name;
			info.append(name);
		}
		const state = document.createElement('div');
		state.textContent = product.excluded ? 'Exclus manual' : (product.reason ? 'Actualizare blocată' : 'Inclus în sincronizarea prețurilor');
		if (product.reason) state.textContent += ' · ' + product.reason;
		if (product.excluded || product.reason) state.className = 'spe-held';
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'button';
		button.textContent = product.excluded ? 'Reinclude' : 'Exclude';
		button.setAttribute('aria-label', button.textContent + ' ' + (product.sku || product.name));
		button.addEventListener('click', () => change(product, entry));
		info.append(state);
		entry.append(info, button);
		return entry;
	}

	function controls() {
		root.setAttribute('aria-busy', String(busy));
		root.querySelectorAll('button').forEach(button => { button.disabled = busy; });
		if (form) {
			get('[data-back]').disabled = busy || page <= 1;
			get('[data-forward]').disabled = busy || !more;
		}
	}

	async function run(work) {
		if (busy) return;
		const focus = document.activeElement;
		busy = true;
		controls();
		notice.textContent = 'Se verifică starea…';
		let nextFocus;
		try {
			nextFocus = await work();
		} catch (error) {
			notice.textContent = (error.message || 'Conexiune întreruptă.') + ' Verifică starea înainte de a continua.';
			get('[data-recheck]').hidden = false;
		} finally {
			busy = false;
			controls();
			if (document.activeElement === document.body && root.contains(nextFocus || focus)) {
				(nextFocus || focus).focus({ preventScroll: true });
			}
		}
	}

	async function load(target, excluded, term) {
		const res = await request('products', { search: term, page: target, only: excluded ? 'yes' : 'no' });
		if (!res.rows.length && !res.more && target > 1) return load(target - 1, excluded, term);
		page = res.page;
		more = res.more;
		search = term;
		only = excluded;
		list.replaceChildren(...res.rows.map(row));
		get('[data-nav]').hidden = page === 1 && !more;
		get('[data-index]').textContent = 'Pagina ' + page;
		get('[data-only]').setAttribute('aria-pressed', String(only));
		notice.textContent = only ? 'Produse excluse manual.' : 'Catalog Schrack.';
		if (!res.rows.length) notice.textContent += ' Niciun produs găsit.';
		get('[data-recheck]').hidden = true;
	}

	function change(product, entry) {
		const include = product.excluded;
		const name = (product.sku || '#' + product.id) + ' · ' + product.name;
		const question = include
			? 'Elimini excluderea manuală? ' + (product.reason ? 'Actualizarea rămâne blocată. ' + product.reason : 'Prețul se poate modifica la următoarea sincronizare.')
			: 'Excluzi produsul de la actualizarea și corectarea prețului? Stocul se sincronizează în continuare.';
		if (busy || !window.confirm(name + '\n\n' + question)) return;
		run(async () => {
			const { product: saved } = await request(include ? 'include' : 'exclude', {
				product: product.id, ticket: product.ticket, confirm: 'yes'
			});
			root.dispatchEvent(new CustomEvent('schrack-exclusion-changed', { bubbles: true }));
			const index = Array.from(list.children).indexOf(entry);
			if (only && include) await load(page, only, search);
			else entry.replaceWith(row(saved));
			notice.textContent = (saved.sku || saved.name) + ' · ' + (saved.excluded
				? 'Excluderea a fost salvată.'
				: 'Excluderea a fost eliminată. ' + (saved.reason ? 'Actualizarea rămâne blocată. ' + saved.reason : 'Actualizarea este permisă la următoarea sincronizare.'));
			get('[data-recheck]').hidden = true;
			return (list.children[index] || list.lastElementChild)?.querySelector('button') || get('[data-only]');
		});
	}

	const recheck = document.createElement('button');
	recheck.type = 'button';
	recheck.className = 'button';
	recheck.dataset.recheck = '';
	recheck.hidden = true;
	recheck.textContent = 'Verifică din nou starea';
	notice.after(recheck);
	recheck.addEventListener('click', () => run(async () => {
		if (!editor) return load(page, only, search);
		const res = await request('product', { product: editor.id });
		list.replaceChildren(row(res.product));
		notice.textContent = 'Stare actualizată.';
		recheck.hidden = true;
		return list.querySelector('button');
	}));
	if (editor) {
		list.append(row(editor));
		return;
	}
	const downloads = get('[data-downloads]');
	let generation = 0;
	function clearDownloads() {
		generation++;
		downloads.querySelectorAll('a').forEach(link => URL.revokeObjectURL(link.href));
		downloads.replaceChildren();
		downloads.hidden = true;
	}

	async function* exportPages(operation) {
		let after = 0, last = 0;
		do {
			if (document.hidden) {
				await new Promise(resolve => document.addEventListener('visibilitychange', resolve, { once: true }));
			}
			const page = await request(operation, { after, last });
			yield page;
			after = page.next;
			last = page.last || 0;
		} while (after);
	}

	async function exportList(format) {
		clearDownloads();
		const version = generation;
		const csv = format === 'csv';
		const encoder = new TextEncoder();
		const parts = [];
		const skipped = [];
		let count = 0, lines = [], bytes = 0;
		for await (const page of exportPages('export_exclusions')) {
			if (version !== generation) throw new Error('Lista s-a modificat. Reia exportul.');
			for (const code of page.codes) {
				const line = code + (csv ? '\r\n' : '\n');
				const size = encoder.encode(line).length;
				if (lines.length >= page.maxRows || bytes + size > page.maxBytes) {
					parts.push(lines);
					lines = [];
					bytes = 0;
				}
				lines.push(line);
				bytes += size;
				count++;
			}
			skipped.push(...page.skipped);
			notice.textContent = 'Se exportă lista… ' + count + ' coduri';
		}
		if (lines.length) parts.push(lines);

		const date = new Date().toISOString().slice(0, 10);
		parts.forEach((lines, index) => {
			const blob = new Blob(lines, { type: (csv ? 'text/csv' : 'text/plain') + ';charset=utf-8' });
			const link = document.createElement('a');
			const suffix = parts.length > 1 ? '-' + (index + 1) : '';
			link.download = 'schrack-excluse-manual-' + date + suffix + '.' + format;
			link.href = URL.createObjectURL(blob);
			link.textContent = link.download + ' (' + lines.length + ')';
			downloads.append(link, document.createElement('br'));
		});
		downloads.hidden = !parts.length;
		get('[data-recheck]').hidden = true;
		notice.textContent = count ? 'Coduri exportate: ' + count + '.' : 'Nu există excluderi manuale de exportat.';
		if (parts.length === 1) downloads.querySelector('a').click();
		if (parts.length > 1) notice.textContent += ' Descarcă și reimportă separat fiecare fișier pentru a respecta limitele listei.';
		if (skipped.length) {
			notice.textContent += ' Produse omise fără cod unic valid: ' + skipped.length + '.';
			const details = document.createElement('details');
			const summary = document.createElement('summary');
			summary.textContent = 'Vezi ID-urile produselor omise';
			details.append(summary, document.createTextNode(skipped.map(id => '#' + id).join(', ')));
			downloads.append(details);
			downloads.hidden = false;
		}
	}
	root.querySelectorAll('[data-export]').forEach(button => {
		button.addEventListener('click', () => run(() => exportList(button.dataset.export)));
	});

	const report = document.querySelector('[data-automatic-exclusions]');
	const exportButton = report?.querySelector('[data-export-automatic]');
	exportButton?.addEventListener('click', async () => {
		const status = report.querySelector('[data-report-status]');
		const file = report.querySelector('[data-report-file]');
		const focused = document.activeElement === exportButton;
		exportButton.disabled = true;
		if (file.href) URL.revokeObjectURL(file.href);
		file.hidden = true;
		file.removeAttribute('href');
		status.textContent = 'Se verifică excluderile automate…';
		const parts = ['\uFEFF'];
		let count = 0, scanned = 0;
		try {
			for await (const page of exportPages('export_automatic_exclusions')) {
				if (!scanned) parts.push(page.header + '\r\n');
				if (page.lines.length) parts.push(page.lines.join('\r\n') + '\r\n');
				scanned += page.scanned;
				count += page.lines.length;
				status.textContent = 'Produse verificate: ' + scanned + ' · Excluse automat: ' + count;
			}
			if (!count) {
				status.textContent = 'Nu există excluderi automate de exportat.';
				return;
			}
			file.download = 'schrack-excluse-automat-' + new Date().toISOString().slice(0, 10) + '.csv';
			file.href = URL.createObjectURL(new Blob(parts, { type: 'text/csv;charset=utf-8' }));
			file.textContent = file.download;
			file.hidden = false;
			file.click();
		} catch (error) {
			status.textContent = (error.message || 'Conexiune întreruptă.') + ' Raportul nu a fost generat. Reia exportul.';
		} finally {
			exportButton.disabled = false;
			if (focused && document.activeElement === document.body) exportButton.focus({ preventScroll: true });
		}
	});

	root.closest('#schrack-price-review').addEventListener('schrack-exclusion-changed', event => {
		clearDownloads();
		if (event.target !== root && !busy && (list.children.length || only)) run(() => load(page, only, search));
	});
	form.addEventListener('submit', event => {
		event.preventDefault();
		run(() => load(1, false, form.elements.term.value.trim()));
	});
	get('[data-only]').addEventListener('click', () => run(() => load(1, true, '')));
	get('[data-back]').addEventListener('click', () => run(() => load(page - 1, only, search)));
	get('[data-forward]').addEventListener('click', () => run(() => load(page + 1, only, search)));
})();
