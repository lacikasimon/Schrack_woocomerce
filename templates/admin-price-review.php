<?php
/** Schrack price-unit audit. All actions run through authenticated admin AJAX. */
defined( 'ABSPATH' ) || exit;
?>
<div class="wrap schrack-sync-admin" id="schrack-price-review"
	data-nonce="<?php echo esc_attr( wp_create_nonce( Schrack_Price_Review::ACTION ) ); ?>"
	data-currency="<?php echo esc_attr( get_woocommerce_currency() ); ?>"
	data-decimals="<?php echo (int) wc_get_price_decimals(); ?>">
	<h1>Prețuri unitare Schrack</h1>
	<?php $this->render_tabs( 'units' ); ?>
	<section class="schrack-panel" data-price-exclusions data-nonce="<?php echo esc_attr( wp_create_nonce( Schrack_Price_Review::ACTION ) ); ?>">
		<h2>Excluderi manuale de la actualizarea prețurilor</h2>
		<p>Caută orice produs Schrack, inclusiv cele fără erori. Excluderea oprește actualizarea și corectarea prețului. Stocul se sincronizează în continuare. Reincluderea păstrează regulile de aprobare individuală.</p>
		<form class="spr-controls" data-exclusion-search>
			<label>SKU sau denumire <input type="search" name="term" maxlength="100" placeholder="Cod sau nume produs"></label>
			<button class="button" type="submit">Caută în catalog</button>
			<button class="button" type="button" data-only>Excluse manual</button>
		</form>
		<div class="spr-controls">
			<button class="button" type="button" data-export="txt">Descarcă TXT</button>
			<button class="button" type="button" data-export="csv">Descarcă CSV</button>
			<span class="description">Toate excluderile manuale, indiferent de căutare sau pagină. Un cod pe rând, fără antet, pentru reimport.</span>
		</div>
		<div data-downloads hidden></div>
		<div role="status" data-notice></div>
		<div data-products></div>
		<div class="spr-controls" data-nav hidden>
			<button type="button" class="button" data-back>Pagina anterioară</button>
			<span data-index></span>
			<button type="button" class="button" data-forward>Pagina următoare</button>
		</div>
	</section>
	<section class="schrack-panel" data-automatic-exclusions>
		<h2>Excluderi automate de la actualizarea prețurilor</h2>
		<p>Raportul include toate produsele Schrack pentru care actualizarea este blocată automat, inclusiv cele excluse și manual. Se verifică întregul catalog, fără a înlocui previzualizarea.</p>
		<div class="spr-controls">
			<button class="button" type="button" data-export-automatic>Descarcă CSV cu excluderile automate</button>
			<span class="description">SKU, preț actual de vânzare și motivul excluderii. Poți încărca raportul mai jos pentru aprobarea ofertelor. Se folosește doar coloana SKU.</span>
		</div>
		<div role="status" data-report-status></div>
		<a data-report-file hidden></a>
	</section>
	<section class="schrack-panel" data-exclusion-batch>
		<h2>Excludere, reincludere sau aprobare după lista de coduri</h2>
		<p>Lipește coduri SKU sau coduri Schrack, ori încarcă o listă TXT sau CSV cu o singură coloană, fără antet. Separă codurile prin rânduri noi, virgulă, punct și virgulă sau tab. Limita este de 10.000 de coduri și 1 MB.</p>
		<form data-list-form>
			<label for="spe-codes"><strong>Lista de coduri</strong></label>
			<textarea id="spe-codes" class="large-text code" rows="5" name="codes" spellcheck="false" required></textarea>
			<div class="spr-controls">
				<label>Importă lista <input name="file" type="file" accept=".txt,.csv,text/plain,text/csv"></label>
				<label>Operație
					<select name="mode">
						<option value="exclude">Exclude de la actualizarea prețurilor</option>
						<option value="include">Reinclude în actualizarea prețurilor</option>
						<option value="approve">Aprobă ofertele blocate automat</option>
					</select>
				</label>
				<button class="button button-primary" type="submit" disabled>Previzualizează lista</button>
			</div>
		</form>
		<p class="description" data-manual-help>Previzualizarea nu modifică produsele. Excluderea și reincluderea schimbă doar excluderea manuală. Prețurile, stocul și cerințele de aprobare rămân neschimbate.</p>
		<div class="spr-approval" data-approval-help hidden>
			<strong>Aprobarea va modifica prețurile de vânzare și costurile doar pentru produsele selectate.</strong>
			<p>Poți încărca și un raport CSV al excluderilor automate sau un CSV exportat din previzualizare. Păstrează antetul. În coloana <strong>Aprobare</strong> sau <strong>Aprobare nouă</strong> scrie <strong>DA</strong>, <strong>IGEN</strong>, <strong>X</strong> sau <strong>1</strong> pentru ofertele dorite. Lasă celelalte celule din coloană goale.</p>
			<p>Previzualizarea recalculează prețurile din ofertele salvate. Se bifează doar ofertele marcate și eligibile cu același preț propus și aceeași monedă. Poți modifica selecția înainte de confirmare. Importul CSV nu modifică prețurile.</p>
			<p>În <strong>Rezultat</strong>, alege <strong>Marcate în CSV cu preț modificat</strong> pentru a compara prețul propus din fișier cu cel recalculat. Aceste oferte rămân nebifate până le selectezi tu.</p>
			<p>Produsele excluse manual, prețurile protejate și ofertele fără o cantitate verificabilă sunt omise. Pentru cantități lipsă folosește aprobarea individuală. O ofertă nouă va necesita o nouă aprobare.</p>
		</div>
		<div class="spr-controls">
			<button class="button" type="button" data-list="refresh">Verifică starea listei</button>
			<button class="button" type="button" data-list="pause" hidden>Pauză</button>
			<button class="button" type="button" data-list="resume" hidden>Continuă lista</button>
			<span role="status" data-list-progress></span>
		</div>
		<p role="alert" data-list-error></p>
		<div data-list-results hidden>
			<h3 data-list-title></h3>
			<dl class="spr-counts" data-list-counts></dl>
			<p data-list-dirty hidden>Lista sau operația diferă de previzualizare. Rulează o previzualizare nouă înainte de confirmare.</p>
			<form class="spr-controls" data-change-filter hidden>
				<fieldset>
					<legend>Variație față de prețul din magazin (%)</legend>
					<label>Min. <input type="text" name="min_change" inputmode="decimal" placeholder="−10" maxlength="23" autocomplete="off"></label>
					<label>Max. <input type="text" name="max_change" inputmode="decimal" placeholder="10" maxlength="23" autocomplete="off"></label>
				</fieldset>
				<fieldset data-csv-range hidden>
					<legend>Diferență față de oferta din CSV (%)</legend>
					<label>Min. <input type="text" name="min_csv_change" inputmode="decimal" placeholder="−5" maxlength="23" autocomplete="off"></label>
					<label>Max. <input type="text" name="max_csv_change" inputmode="decimal" placeholder="5" maxlength="23" autocomplete="off"></label>
				</fieldset>
				<label>Ordine
					<select name="sort_change">
						<option value="">Ordinea din listă</option>
						<option value="asc">Variație magazin crescătoare</option>
						<option value="desc">Variație magazin descrescătoare</option>
						<option value="csv_asc" hidden>Diferență CSV crescătoare</option>
						<option value="csv_desc" hidden>Diferență CSV descrescătoare</option>
					</select>
				</label>
				<button type="submit" class="button">Filtrează</button>
				<button type="button" class="button-link" data-list="reset-change">Resetează variația</button>
				<span role="status" data-change-summary></span>
				<span class="description" data-csv-explanation hidden>Diferența CSV arată cu cât a crescut sau a scăzut oferta față de prețul din fișier. „—” indică o ofertă nemarcată, un preț lipsă sau nevalid, un preț CSV zero ori monede diferite.</span>
			</form>
			<div class="spr-controls" data-offer-selection hidden>
				<strong role="status" data-selected-count></strong>
				<button type="button" class="button" data-list="select-filtered">Selectează doar ofertele filtrate</button>
				<button type="button" class="button" data-list="select-all">Selectează toate ofertele eligibile de pe toate paginile</button>
				<button type="button" class="button" data-list="clear-selection">Deselectează tot</button>
				<span class="description">Bifa din antet se aplică doar paginii curente. Filtrarea păstrează selecția. „Selectează doar ofertele filtrate” o înlocuiește cu rezultatele eligibile de pe toate paginile.</span>
			</div>
			<div class="spr-controls" data-offer-export hidden>
				<button type="button" class="button" data-list="export-filtered">Exportă produsele filtrate (CSV)</button>
				<button type="button" class="button" data-list="export-selected">Exportă produsele selectate (CSV)</button>
				<span class="description">Exporturile includ toate paginile, în ordinea afișată. Exportul selecției include și produsele bifate care sunt ascunse de filtre. Coloana „Aprobare” este inițial goală.</span>
				<div class="spr-controls" data-changed-exports hidden role="group" aria-labelledby="spe-changed-title">
					<strong id="spe-changed-title">Exportă ofertele modificate (CSV)</strong>
					<button type="button" class="button" data-list="export-changed">Toate · <span data-count-export></span></button>
					<button type="button" class="button" data-list="export-changed-filtered">Doar cele filtrate · <span data-count-export></span></button>
					<button type="button" class="button" data-list="export-changed-selected">Doar cele selectate · <span data-count-export></span></button>
					<span class="description">Se exportă doar ofertele marcate în CSV pentru care s-a schimbat prețul propus sau moneda. Selecția include și ofertele bifate ascunse de filtre. Scrie DA în coloana goală „Aprobare nouă” pentru a selecta „Preț propus acum” la următoarea previzualizare.</span>
				</div>
				<span role="status" data-offer-export-status></span>
				<a data-offer-download hidden></a>
			</div>
			<div class="spr-controls">
				<button type="button" class="button button-primary" data-list="apply" disabled>Confirmă modificările</button>
				<label>Rezultat
					<select data-list-filter>
						<option value="">Toate pozițiile</option>
						<option value="csv_changed" hidden>Marcate în CSV cu preț modificat</option>
					</select>
				</label>
				<div class="spr-controls spr-pager">
					<button type="button" class="button" data-list="previous" aria-label="Pagina anterioară din listă">‹</button>
					<span data-list-page></span>
					<button type="button" class="button" data-list="next" aria-label="Pagina următoare din listă">›</button>
				</div>
			</div>
			<div class="spr-table">
				<table class="widefat striped">
					<thead><tr>
						<th data-offer-column hidden class="spe-check"><input type="checkbox" data-select-page aria-label="Selectează ofertele eligibile de pe pagina curentă" title="Selectează ofertele eligibile de pe pagina curentă"></th>
						<th>Nr.</th><th>Cod introdus</th><th>Produs / SKU</th>
						<th data-manual-column>Înainte → după</th>
						<th data-offer-column hidden>Ofertă / cantitate</th>
						<th data-offer-column data-current-price hidden>Preț actual</th>
						<th data-csv-price hidden>Preț propus în CSV</th>
						<th data-offer-column data-proposed-price hidden>Preț nou propus</th>
						<th data-csv-percent hidden>Diferență CSV (%)</th>
						<th data-offer-column data-shop-percent hidden>Variație (%)</th>
						<th>Rezultat</th>
					</tr></thead>
					<tbody></tbody>
				</table>
			</div>
		</div>
	</section>
	<section class="schrack-panel">
		<h2>Verifică prețurile din magazin</h2>
		<p>Analiza include toate produsele Schrack importate, inclusiv cele fără stoc. Folosește ultima ofertă salvată și baza de preț din catalog (Preț unitar). Cantitatea din ambalaj (VPE) nu stabilește prețul.</p>
		<p>Previzualizarea nu modifică produsele. Prețurile propuse includ adaosul, TVA și rotunjirea configurate în magazin. Prețurile manuale, promoțiile și cazurile neclare se verifică separat.</p>
		<div class="spr-controls">
			<button class="button button-primary" type="button" data-op="preview" disabled>Previzualizare nouă</button>
			<button class="button" type="button" data-op="pause" hidden>Pauză</button>
			<button class="button" type="button" data-op="resume" hidden>Continuă</button>
			<button class="button" type="button" data-op="status">Actualizează starea</button>
		</div>
		<p data-progress role="status" aria-live="polite">Se citește starea…</p>
		<progress hidden aria-label="Progresul operației"></progress>
		<p class="description">Păstrează fila deschisă și vizibilă în timpul procesării. Poți continua de la ultimul lot salvat.</p>
		<p data-error role="alert"></p>
		<noscript>Activează JavaScript pentru a verifica și corecta prețurile.</noscript>
	</section>
	<section class="schrack-panel" data-results hidden>
		<h2>Rezultatele verificării</h2>
		<dl class="spr-counts">
			<?php foreach ( array( 'scanned' => 'Verificate', 'pending' => 'De corectat', 'blocked' => 'Blocate', 'approved' => 'Aprobate', 'protected' => 'Protejate', 'review' => 'De verificat', 'fixed' => 'Corectate', 'changed' => 'Omise', 'failed' => 'Erori' ) as $key => $label ) : ?>
				<div><dt><?php echo esc_html( $label ); ?></dt><dd data-count="<?php echo esc_attr( $key ); ?>">0</dd></div>
			<?php endforeach; ?>
		</dl>
		<div class="spr-approval">
			<h3>Aprobare individuală</h3>
			<p>Cablurile cu oferte neobișnuite, codurile incerte și produsele fără o bază de preț validă nu se actualizează automat. Corectarea în masă le omite. Verifică suma și cantitatea din oferta Schrack România. Dacă lipsește cantitatea, completeaz-o doar după confirmarea furnizorului.</p>
			<p>Aprobarea salvează prețul calculat doar pentru oferta verificată. O ofertă modificată necesită o nouă aprobare. Pornește o previzualizare nouă pentru a vedea ofertele primite între timp.</p>
			<button class="button" type="button" data-op="blocked">Oferte blocate</button>
			<button class="button" type="button" data-op="approved">Oferte aprobate</button>
			<span role="status" data-feedback></span>
		</div>
		<div class="spr-controls">
			<button class="button button-primary" type="button" data-op="apply" disabled>Corectează toate prețurile eligibile</button>
			<span class="description">Se aplică tuturor paginilor, indiferent de filtru. Pentru un singur produs, folosește butonul din rând.</span>
		</div>
		<form class="spr-controls" data-search>
			<label>SKU <input type="search" name="sku" placeholder="Caută după cod" maxlength="100"></label>
			<label>Stare
				<select name="status">
					<option value="">Toate rezultatele</option>
					<option value="pending">De corectat</option>
					<option value="blocked">Blocate</option>
					<option value="approved">Aprobate</option>
					<option value="protected">Protejate</option>
					<option value="review">De verificat</option>
					<option value="fixed">Corectate</option>
					<option value="changed">Omise</option>
					<option value="failed">Erori</option>
				</select>
			</label>
			<button type="submit" class="button">Filtrează</button>
			<div class="spr-controls spr-pager">
				<button type="button" class="button" data-op="prev" aria-label="Pagina anterioară">‹</button>
				<span data-page></span>
				<button type="button" class="button" data-op="next" aria-label="Pagina următoare">›</button>
			</div>
		</form>
		<div class="spr-table">
			<table class="widefat striped">
				<thead><tr>
					<th>Produs / SKU</th>
					<th>Ofertă / cantitate</th>
					<th>Cost unitar<br>actual → propus</th>
					<th>Preț obișnuit<br>actual → propus</th>
					<th>Rezultat</th>
					<th>Acțiune</th>
				</tr></thead>
				<tbody></tbody>
			</table>
		</div>
		<p class="description">Tabelul păstrează valorile de la previzualizare. Produsele modificate între timp sunt omise. Rulează o analiză nouă pentru a le verifica.</p>
	</section>
</div>
