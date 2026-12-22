(() => {
	'use strict';
	const root = document.querySelector('[data-exclusion-batch]');
	if (!root) return;

	const get = selector => root.querySelector(selector);
	const control = name => get('[data-list="' + name + '"]');
	const form = get('[data-list-form]');
	const { codes, mode, file } = form.elements;
	const filter = get('[data-list-filter]');
	const csvFilter = filter.querySelector('[value="csv_changed"]');
	const csvFilterLabel = csvFilter.textContent;
	const changeFilter = get('[data-change-filter]');
	const { min_change: minChange, max_change: maxChange, min_csv_change: minCsv, max_csv_change: maxCsv,
		sort_change: sortChange } = changeFilter.elements;
	const limits = [[minChange, maxChange], [minCsv, maxCsv]];
	const limit = field => field.value.trim().replace('−', '-').replace(',', '.');
	const rangeInput = () => ({
		min_change: limit(minChange), max_change: limit(maxChange),
		min_csv_change: limit(minCsv), max_csv_change: limit(maxCsv), sort_change: sortChange.value
	});
	let range = { min_change: '', max_change: '', min_csv_change: '', max_csv_change: '', sort_change: '' };
	let displayedFilter = '';
	const rangeDirty = () => view?.state.mode === 'approve' && Object.entries(rangeInput()).some(([key, value]) => value !== range[key]);
	const pageCheck = get('[data-select-page]');
	const selected = new Set();
	const exportNames = {
		filtered: 'filtrate', selected: 'selectate', changed: 'modificate',
		'changed-filtered': 'modificate-filtrate', 'changed-selected': 'modificate-selectate'
	};
	let changedOffers = new Set();
	const exportStatus = get('[data-offer-export-status]');
	const download = get('[data-offer-download]');
	const error = get('[data-list-error]');
	const progress = get('[data-list-progress]');
	const decimals = Number(root.closest('#schrack-price-review').dataset.decimals);
	const price = new Intl.NumberFormat('ro-RO', { minimumFractionDigits: decimals, maximumFractionDigits: Math.max(decimals, 6) });
	const quantity = new Intl.NumberFormat('ro-RO', { maximumFractionDigits: 6 });
	const percent = new Intl.NumberFormat('ro-RO', { signDisplay: 'exceptZero', minimumFractionDigits: 2, maximumFractionDigits: 2 });
	const precisePercent = new Intl.NumberFormat('ro-RO', { signDisplay: 'exceptZero', minimumFractionDigits: 2, maximumFractionDigits: 6 });
	function variation(value) {
		if (!Number.isFinite(value)) return '—';
		// Avoid showing no change or a complete discount for a very small non-zero price.
		const precise = Math.abs(value) < 0.01 || value < -99.99;
		return (precise ? precisePercent : percent).format(value) + '%';
	}
	const amount = (value, currency) => value == null || value === '' || !Number.isFinite(Number(value))
		? '—' : price.format(value) + ' ' + currency;
	const labels = {
		scan: 'De verificat', pending: 'De modificat', unchanged: 'Deja în starea cerută',
		ineligible: 'Neeligibile pentru aprobare', unselected: 'Neselectate',
		duplicate: 'Duplicat', missing: 'Cod negăsit', ambiguous: 'Mai multe produse',
		restricted: 'Altă sursă sau fără acces', saved: 'Salvate',
		stale: 'Date schimbate, omise', failed: 'Erori la salvare'
	};
	for (const [value, label] of Object.entries(labels)) filter.add(new Option(label, value));
	let view, original, busy = false, running = false, changed = false, failures = 0, timer;
	const active = () => ['scan', 'apply'].includes(view?.state.phase);
	const dirty = () => view?.state.id && (original !== codes.value || view.state.mode !== mode.value);
	const operations = { exclude: 'Excludere', include: 'Reincludere', approve: 'Aprobarea ofertelor' };

	function exportCounts() {
		return {
			filtered: view.total,
			selected: selected.size,
			changed: changedOffers.size,
			'changed-filtered': view.filtered_eligible.reduce((n, pos) => n + Number(changedOffers.has(pos)), 0),
			'changed-selected': view.csv?.changed.reduce((n, pos) => n + Number(selected.has(pos)), 0) || 0
		};
	}

	function selectionControls(locked) {
		const ready = view?.state.mode === 'approve' && view.state.phase === 'ready';
		get('[data-offer-selection]').hidden = !ready;
		get('[data-offer-export]').hidden = !ready;
		if (!ready) return;
		const boxes = root.querySelectorAll('[data-offer-position]');
		let checked = 0;
		for (const box of boxes) {
			box.disabled = locked;
			box.checked = selected.has(Number(box.dataset.offerPosition));
			box.closest('tr').classList.toggle('spe-selected', box.checked);
			if (box.checked) checked++;
		}
		pageCheck.disabled = locked || !boxes.length;
		pageCheck.checked = checked > 0 && checked === boxes.length;
		pageCheck.indeterminate = checked > 0 && checked < boxes.length;
		const matches = view.filtered_eligible;
		const inside = matches.reduce((count, position) => count + Number(selected.has(position)), 0);
		const outside = selected.size - inside;
		control('select-filtered').disabled = locked || !matches.length;
		control('select-filtered').textContent = 'Selectează doar ofertele filtrate (' + matches.length + ')';
		control('select-all').disabled = locked || selected.size === view.eligible.length;
		control('clear-selection').disabled = locked || !selected.size;
		get('[data-changed-exports]').hidden = !view.csv?.can_compare;
		for (const [scope, count] of Object.entries(exportCounts())) {
			const button = control('export-' + scope);
			button.disabled = locked || !count;
			const counter = button.querySelector('[data-count-export]');
			if (counter) counter.textContent = count;
		}
		control('apply').disabled = locked || !selected.size;
		control('apply').textContent = 'Aprobă prețurile selectate (' + selected.size + ')';
		get('[data-selected-count]').textContent = 'Selectate: ' + selected.size + ' din ' + view.eligible.length
			+ ' · Pe pagina curentă: ' + checked + (outside ? ' · În afara filtrului: ' + outside : '');
	}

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
		const editingRange = rangeDirty();
		for (const field of changeFilter.elements) field.disabled = locked;
		filter.disabled = locked || editingRange;
		control('previous').disabled = locked || editingRange || !view || view.page <= 1;
		control('next').disabled = locked || editingRange || !view || view.page >= view.pages;
		get('[data-list-dirty]').hidden = !dirty();
		selectionControls(locked || failures > 0 || dirty() || editingRange || displayedFilter !== filter.value);
		if (!view) return;
		const { state, counts } = view;
		get('[data-change-summary]').textContent = editingRange ? 'Aplică filtrul pentru a actualiza rezultatele.'
			: 'Rezultate: ' + view.total + ' din ' + state.total;
		if (phase === 'idle') progress.textContent = '';
		if (phase === 'ready') {
			progress.textContent = 'Previzualizare finalizată. Verifică rezultatele înainte de confirmare.';
			if (view.csv) {
				const { marked, selected: initial, changed, missing = [] } = view.csv;
				const skipped = marked - initial.length - changed.length - missing.length;
				progress.textContent += ' Marcaje CSV: ' + marked + ' · Preselectate la import: ' + initial.length + '.';
				if (!view.csv.can_compare) progress.textContent += ' Reîncarcă fișierul CSV original pentru a compara prețurile.';
				else if (changed.length) progress.textContent += ' Preț propus sau monedă schimbată: ' + changed.length + '.';
				if (missing.length) progress.textContent += ' Preț lipsă sau nevalid în CSV: ' + missing.length + '.';
				if (skipped) progress.textContent += ' Poziții marcate neeligibile, duplicate sau fără produs unic accesibil: ' + skipped + '.';
			}
		}
		if (phase === 'done') {
			progress.textContent = 'Procesare încheiată. ' + (state.mode === 'approve' ? 'Prețuri aprobate: ' : 'Modificări salvate: ') + counts.saved + '.';
			if (counts.unselected) progress.textContent += ' Oferte neselectate: ' + counts.unselected + '.';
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

	function addPercent(row, value) {
		const cell = add(row, 'td', variation(value));
		cell.className = 'spe-percent';
		if (Number.isFinite(value)) cell.title = precisePercent.format(value) + '%';
		return cell;
	}

	function render() {
		const { state, counts } = view;
		get('[data-list-results]').hidden = !state.id;
		if (!state.id) return;
		const pricing = state.mode === 'approve';
		const choosing = pricing && state.phase === 'ready';
		const comparing = choosing && Boolean(view.csv?.can_compare);
		changeFilter.hidden = !pricing;
		get('[data-csv-range]').hidden = !comparing;
		get('[data-csv-explanation]').hidden = !comparing;
		for (const opt of sortChange.options) {
			if (opt.value.startsWith('csv_')) opt.disabled = opt.hidden = !comparing;
		}
		get('table').classList.toggle('spe-offers', pricing);
		get('table').classList.toggle('spe-comparison', comparing);
		get('[data-manual-column]').hidden = pricing;
		root.querySelectorAll('[data-offer-column]').forEach(th => { th.hidden = !pricing; });
		pageCheck.closest('th').hidden = !choosing;
		get('[data-current-price]').textContent = ['apply', 'done'].includes(state.phase) ? 'Preț la previzualizare' : 'Preț actual';
		get('[data-csv-price]').hidden = !comparing;
		get('[data-csv-percent]').hidden = !comparing;
		get('[data-shop-percent]').textContent = comparing ? 'Variație magazin (%)' : 'Variație (%)';
		get('[data-proposed-price]').textContent = comparing ? 'Preț propus acum' : 'Preț nou propus';
		labels.pending = pricing ? (state.phase === 'apply' ? 'De aprobat' : 'Eligibile') : 'De modificat';
		labels.saved = pricing ? 'Aprobate' : 'Salvate';
		for (const opt of filter.options) {
			if (opt === csvFilter) {
				opt.hidden = opt.disabled = !comparing;
				opt.textContent = comparing ? csvFilterLabel + ' (' + view.csv.changed.length + ')' : csvFilterLabel;
				continue;
			}
			if (opt.value) opt.textContent = labels[opt.value];
			opt.hidden = (pricing && opt.value === 'unchanged') || (!pricing && ['ineligible', 'unselected'].includes(opt.value));
		}
		get('[data-list-title]').textContent = operations[state.mode] + ' · ' + state.total + ' poziții';
		if (!pricing) control('apply').textContent = 'Confirmă ' + (state.mode === 'exclude' ? 'excluderea' : 'reincluderea') + ' (' + counts.pending + ')';
		else if (!choosing) control('apply').textContent = 'Aprobă prețurile selectate';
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
		changedOffers = new Set(view.csv?.changed);
		for (const row of view.rows) {
			const tr = document.createElement('tr');
			const p = row.product;
			if (choosing) {
				const cell = add(tr, 'td', '');
				cell.className = 'spe-check';
				if (row.status === 'pending') {
					const box = document.createElement('input');
					box.type = 'checkbox';
					box.dataset.offerPosition = row.position;
					box.setAttribute('aria-label', 'Selectează oferta pentru ' + row.code);
					cell.append(box);
				}
			}
			add(tr, 'td', row.position).className = 'spe-position';
			add(tr, 'td', row.code).className = 'spe-code';
			add(tr, 'td', p ? p.sku + ' · ' + p.name : '—');
			if (pricing) {
				const basis = p?.unit ? quantity.format(p.unit) + ' ' + p.measure : '?';
				add(tr, 'td', p?.raw ? amount(p.raw, p.currency) + ' / ' + basis : '—');
				add(tr, 'td', amount(p?.current, p?.currency));
				if (comparing) {
					const csvPrice = add(tr, 'td', row.csv_price === null ? 'Nemarcat' : amount(row.csv_price, view.csv.currency));
					if (changedOffers.has(row.position)) csvPrice.className = 'spe-held';
				}
				const proposal = add(tr, 'td', amount(p?.new, p?.currency));
				if (comparing) addPercent(tr, row.csv_change_percent);
				const shopChange = addPercent(tr, p?.change_percent);
				if (p?.new && p.current !== '' && Number(p.new) > Number(p.current)) {
					add(comparing ? shopChange : proposal, 'strong', 'Creștere').className = 'spe-held';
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
			if (comparing && row.csv_price === '') {
				add(status, 'strong', 'Preț lipsă sau nevalid în CSV.').className = 'spe-held';
			} else if (changedOffers.has(row.position)) {
				add(status, 'strong', 'Verifică oferta. Prețul propus sau moneda diferă de datele din CSV.').className = 'spe-held';
			}
			body.append(tr);
		}
		if (!view.rows.length) add(add(body, 'tr', ''), 'td', 'Niciun rezultat pentru acest filtru.').colSpan = root.querySelectorAll('thead th:not([hidden])').length;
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

	function clearExport() {
		if (download.href) URL.revokeObjectURL(download.href);
		download.hidden = true;
		download.removeAttribute('href');
		exportStatus.textContent = '';
	}

	function requestData(action, params) {
		return new URLSearchParams({
			action: 'schrack_price_review', nonce: root.closest('#schrack-price-review').dataset.nonce,
			operation: 'bulk_' + action, job: view?.state.id || '', revision: view?.state.revision || 0,
			...params
		});
	}

	async function readResult(response) {
		const result = await response.json();
		if (!response.ok || !result.success) throw new Error(result?.data?.message || 'Cerere refuzată.');
		return result.data;
	}

	function finishRequest(focused) {
		busy = false;
		controls();
		if (document.activeElement === document.body && root.contains(focused) && !focused.disabled && !focused.hidden) {
			focused.focus({ preventScroll: true });
		}
		schedule();
	}

	async function exportPreview(scope) {
		if (busy || running || document.hidden || control('export-' + scope).disabled) return;
		const focused = document.activeElement;
		clearTimeout(timer);
		clearExport();
		busy = true;
		controls();
		const data = requestData('export', { scope, filter: displayedFilter, ...range });
		if (scope === 'selected' || scope === 'changed-selected') data.set('selected', JSON.stringify([...selected]));
		const total = exportCounts()[scope];
		const parts = ['\uFEFF'];
		let count = 0, skipped = 0, header = '', offset = 0;
		try {
			do {
				exportStatus.textContent = 'Se pregătește CSV-ul… ' + offset + ' / ' + total;
				while (document.hidden) await new Promise(resolve => document.addEventListener('visibilitychange', resolve, { once: true }));
				data.set('offset', offset);
				const response = await fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: data });
				const page = await readResult(response);
				if (page.lines.length) {
					if (header && header !== page.header) throw new Error('Moneda s-a schimbat. Reia previzualizarea.');
					if (!header) {
						header = page.header;
						parts.push(header + '\r\n');
					}
					parts.push(page.lines.join('\r\n') + '\r\n');
				}
				count += page.lines.length;
				skipped += page.skipped;
				if (page.next && (page.next <= offset || page.next !== count + skipped || page.next >= total)) {
					throw new Error('Lista s-a schimbat.');
				}
				offset = page.next;
			} while (offset);
			if (count + skipped !== total) throw new Error('Lista este incompletă. Reia previzualizarea.');
			exportStatus.textContent = 'Produse exportate: ' + count + (skipped ? ' · Poziții omise (duplicate, fără produs unic sau fără acces): ' + skipped : '');
			if (!count) return;
			download.download = 'schrack-oferte-' + exportNames[scope] + '-' + new Date().toISOString().slice(0, 10) + '.csv';
			download.href = URL.createObjectURL(new Blob(parts, { type: 'text/csv;charset=utf-8' }));
			download.textContent = download.download;
			download.hidden = false;
			download.click();
		} catch (err) {
			exportStatus.textContent = (err.message || 'Conexiune întreruptă.') + ' Fișierul nu a fost generat. Reia exportul.';
		} finally {
			finishRequest(focused);
		}
	}

	async function send(action, page = view?.page || 1, requestedRange = range) {
		if (busy || document.hidden) return;
		const focused = document.activeElement;
		clearTimeout(timer);
		clearExport();
		busy = true;
		controls();
		if (action === 'preview') progress.textContent = 'Se pregătește previzualizarea listei…';
		if (action === 'apply') progress.textContent = 'Se verifică și se salvează modificările…';
		const data = requestData(action, { mode: mode.value, page, filter: filter.value, ...requestedRange });
		if (action === 'preview') data.set('codes', codes.value);
		if (action === 'apply') {
			data.set('confirm', 'yes');
			if (mode.value === 'approve') data.set('selected', JSON.stringify([...selected]));
		}
		if (!view) data.set('restore', 'yes');
		if (!failures) error.textContent = '';
		let denied = false;
		try {
			const response = await fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: data });
			denied = response.status === 401 || response.status === 403;
			const next = await readResult(response);
			// A failed refresh must never let a new filter select rows from the old result.
			range = { ...requestedRange };
			if (!next.csv?.can_compare) {
				// Do not carry invisible CSV limits into a new list or the approval results.
				minCsv.value = maxCsv.value = range.min_csv_change = range.max_csv_change = '';
				minCsv.setCustomValidity('');
				maxCsv.setCustomValidity('');
				if (sortChange.value.startsWith('csv_')) sortChange.value = '';
				if (range.sort_change.startsWith('csv_')) range.sort_change = '';
			}
			displayedFilter = next.filter;
			filter.value = displayedFilter;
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
			if (view?.state.id !== next.state.id || next.state.phase !== 'ready') selected.clear();
			// Seed only once. Paging, filtering and status refreshes must preserve manual edits.
			if (next.csv && (view?.state.id !== next.state.id || view.state.phase !== 'ready')) {
				for (const position of next.csv.selected) selected.add(position);
			}
			if (selected.size) {
				const eligible = new Set(next.eligible);
				for (const position of selected) if (!eligible.has(position)) selected.delete(position);
			}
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
			finishRequest(focused);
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
	root.addEventListener('input', clearExport);
	for (const scope of Object.keys(exportNames)) {
		control('export-' + scope).addEventListener('click', () => exportPreview(scope));
	}
	codes.addEventListener('input', controls);
	mode.addEventListener('change', controls);
	function validateRange() {
		for (const [minimum, maximum] of limits) {
			for (const field of [minimum, maximum]) {
				const value = limit(field);
				field.setCustomValidity(!value || /^[+-]?[0-9]{1,15}(?:\.[0-9]{1,6})?$/.test(value)
					? '' : 'Introdu un procent cu cel mult șase zecimale.');
			}
			if (limit(minimum) && limit(maximum) && Number(limit(minimum)) > Number(limit(maximum))) {
				maximum.setCustomValidity('Limita maximă trebuie să fie cel puțin egală cu limita minimă.');
			}
		}
		controls();
	}
	changeFilter.addEventListener('input', validateRange);
	changeFilter.addEventListener('submit', event => {
		event.preventDefault();
		if (busy || running || !view || document.hidden) return;
		send('status', 1, rangeInput());
	});
	sortChange.addEventListener('change', () => changeFilter.requestSubmit());
	control('reset-change').addEventListener('click', () => {
		for (const field of limits.flat()) field.value = '';
		sortChange.value = '';
		validateRange();
		changeFilter.requestSubmit();
	});
	filter.addEventListener('change', () => send('status', 1));
	get('tbody').addEventListener('change', event => {
		const box = event.target.closest('[data-offer-position]');
		if (!box || box.disabled) return;
		const position = Number(box.dataset.offerPosition);
		if (box.checked) selected.add(position);
		else selected.delete(position);
		controls();
	});
	pageCheck.addEventListener('change', () => {
		for (const row of view.rows) {
			if (row.status !== 'pending') continue;
			if (pageCheck.checked) selected.add(row.position);
			else selected.delete(row.position);
		}
		controls();
	});
	control('select-all').addEventListener('click', () => {
		clearExport();
		for (const position of view.eligible) selected.add(position);
		controls();
	});
	control('select-filtered').addEventListener('click', () => {
		clearExport();
		selected.clear();
		for (const position of view.filtered_eligible) selected.add(position);
		controls();
	});
	control('clear-selection').addEventListener('click', () => {
		clearExport();
		selected.clear();
		controls();
	});
	form.addEventListener('submit', event => {
		event.preventDefault();
		if (!view || busy || running) return;
		if (active() && !window.confirm('Înlocuiești lista întreruptă? Modificările deja salvate se păstrează.')) return;
		if (view.state.mode !== mode.value && ['unchanged', 'ineligible', 'unselected'].includes(filter.value)) filter.value = '';
		running = true;
		send('preview', 1);
	});
	control('apply').addEventListener('click', () => {
		if (busy || running || dirty() || rangeDirty() || view.state.phase !== 'ready') return;
		if (view.state.mode === 'approve' && !selected.size) return;
		const message = view.state.mode === 'approve'
			? 'Ai verificat ofertele și cantitățile? Aprobi costurile și prețurile selectate pe toate paginile, inclusiv cele ascunse de filtru? Produse selectate: ' + selected.size + ' din ' + view.counts.pending + '. Prețurile de vânzare se vor actualiza imediat.'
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
