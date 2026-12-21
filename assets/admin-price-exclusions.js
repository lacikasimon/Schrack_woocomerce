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
	root.closest('#schrack-price-review').addEventListener('schrack-exclusion-changed', event => {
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
