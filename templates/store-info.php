<?php
/** Public documents share the same identity, delivery terms and withdrawal procedure. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
$key     = get_query_var( 'schrack_store_document' );
$details = Schrack_Store_Policies::details();
$email   = '<a href="mailto:' . esc_attr( $details['email'] ) . '">' . esc_html( $details['email'] ) . '</a>';
$phone   = '<a href="tel:+40749235958">0749 235 958</a>';
$address = esc_html( $details['street'] . ', Satu Mare, jud. Satu Mare, România' );
// Render before wp_head so the same shop assets work with block themes and Elementor canvas pages.
$shop_header = ( new Schrack_Header_Renderer() )->render( array() );
$shop_footer = ( new Schrack_Footer_Renderer() )->render( array() );
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
</head>
<body <?php body_class( 'schrack-info-page' ); ?>>
<?php wp_body_open(); ?>
<?php echo $shop_header; ?>
<main class="schrack-info" lang="ro">
	<nav aria-label="Informații pentru clienți">
		<?php foreach ( Schrack_Store_Policies::TITLES as $id => $title ) : ?>
			<a href="<?php echo esc_url( Schrack_Store_Policies::url( $id ) ); ?>" <?php if ( $key === $id ) { echo 'aria-current="page"'; } ?>><?php echo esc_html( $title ); ?></a>
		<?php endforeach; ?>
	</nav>
	<article>
		<h1><?php echo esc_html( Schrack_Store_Policies::TITLES[ $key ] ); ?></h1>
		<address>
			<strong>GENE SYS SECURITY SRL</strong> · CUI RO 38322763 · Reg. Com. J2017001105304<br>
			Sediu social · <?php echo $address; ?><br>
			<?php echo $phone; ?> · <?php echo $email; ?>
		</address>

		<?php if ( 'contact' === $key ) : ?>
			<h2>Comenzi și asistență</h2>
			<p>Pentru stocuri, compatibilitate tehnică sau o ofertă de montaj, sunați la <?php echo $phone; ?> sau scrieți la <?php echo $email; ?>. Pentru o comandă existentă indicați numărul comenzii. Nu trimiteți parole, CNP sau datele cardului prin e-mail.</p>
			<p><a href="https://syshub.ro/contact#formular-contact">Deschideți formularul de contact</a></p>
			<h2>Livrare și ridicare</h2>
			<p>Termen estimat de <?php echo esc_html( $details['time'] ); ?>. <?php echo esc_html( $details['cost'] ); ?> Așteptați confirmarea înainte de deplasare.</p>
			<p><?php echo Schrack_Store_Policies::link( 'terms', 'Condiții de livrare', 'livrare' ); ?> · <?php echo Schrack_Store_Policies::link( 'terms', 'Anulare comandă', 'anulare' ); ?></p>
			<?php Schrack_Store_Policies::withdrawal_link(); ?>
		<?php elseif ( 'privacy' === $key ) : ?>
			<h2>Cine folosește datele</h2>
			<p>GENE SYS SECURITY SRL este operatorul datelor din magazinul shop.syshub.ro. Pentru întrebări sau cereri privind datele personale, scrieți la <?php echo $email; ?> sau la sediul indicat mai sus.</p>
			<h2>Ce date folosim și de ce</h2>
			<ul>
				<li>Pentru oferte, cont, comenzi, livrare, montaj, plăți și retururi folosim numele, datele de contact, adresele, produsele, istoricul comenzilor, corespondența și referințele plății. Temeiul este executarea contractului sau demersurile cerute înaintea încheierii lui.</li>
				<li>Pentru facturi, evidență fiscală, garanții și exercitarea drepturilor consumatorului prelucrăm datele necesare îndeplinirii obligațiilor legale. CNP-ul este opțional la finalizarea comenzii. Dacă îl furnizați pentru identificarea fiscală, este folosit în fluxul de facturare. Pentru firme putem prelucra CUI și datele reprezentantului.</li>
				<li>În interesul legitim de a proteja magazinul, de a preveni abuzurile și de a apăra drepturi în litigii, folosim date tehnice precum adresa IP, jurnale de acces și dovezi ale operațiunilor.</li>
				<li>Pentru newsletter și cookie-uri opționale cerem acord separat. Îl puteți retrage oricând din cont, prin dezabonare, din setările cookie sau prin e-mail. Retragerea nu afectează prelucrările anterioare.</li>
			</ul>
			<p>Fără datele marcate obligatoriu este posibil să nu putem procesa comanda sau livra produsele. Abonarea la mesaje comerciale este opțională.</p>
			<h2>Cine primește datele</h2>
			<p>În funcție de serviciu, datele necesare ajung la personalul autorizat, furnizorii de găzduire, e-mail și mentenanță, sistemul de gestiune și facturare eDoc, contabili, curieri, instalatori, bănci, NETOPIA Payments și autorități, inclusiv ANAF, când legea o cere. Pentru plata online introduceți datele cardului în interfața de plată a procesatorului. Consultați și <a href="https://netopia-payments.com/termeni-si-conditii-platitori/">informațiile NETOPIA pentru plătitori</a>.</p>
			<p>În cazul transferurilor în afara Spațiului Economic European se aplică mecanismele prevăzute de GDPR, precum o decizie de adecvare sau clauze contractuale standard. Puteți solicita informații și o copie a garanțiilor aplicabile prin e-mail.</p>
			<h2>Păstrarea și protejarea datelor</h2>
			<p>Păstrăm datele contului cât timp îl utilizați, datele de executare a comenzii pe durata contractului, a garanțiilor și a termenelor aplicabile de prescripție, iar documentele justificative pe perioada impusă de legislația fiscală și contabilă. Datele de marketing sunt folosite până la dezabonare. Putem păstra dovada opțiunii pentru respectarea acesteia.</p>
			<p>Magazinul folosește HTTPS pentru transmiterea datelor și limitează accesul la comenzi și facturi în funcție de rol și autentificare. Nu comunicați nimănui parola contului ori codurile primite de la bancă. Semnalați imediat accesul suspect la <?php echo $email; ?>.</p>
			<h2 id="cookie">Politica privind cookie-urile</h2>
			<p>Cookie-urile necesare mențin sesiunea WooCommerce, conținutul coșului, autentificarea și alegerea de confidențialitate. Pentru analiza traficului și personalizare puteți accepta sau refuza categoriile opționale din panoul de preferințe cookie. Puteți reveni la preferințe sau șterge cookie-urile din browser. Blocarea celor necesare poate afecta autentificarea și coșul.</p>
			<h2>Drepturile dumneavoastră</h2>
			<p>Puteți cere accesul la date, rectificarea, ștergerea, restricționarea sau portabilitatea și vă puteți opune prelucrării în condițiile GDPR, inclusiv oricând pentru marketing direct. Puteți cere intervenție umană și contesta o decizie exclusiv automatizată cu efecte semnificative, dacă este cazul. Trimiteți cererea la <?php echo $email; ?>. Aveți dreptul să depuneți plângere la <a href="https://www.dataprotection.ro/">ANSPDCP</a> și să vă adresați instanței.</p>
		<?php else : ?>
			<?php if ( 'terms' === $key ) : ?>
				<h2>Vânzătorul și emitentul facturii</h2>
				<p><strong>GENE SYS SECURITY SRL</strong> este comerciantul care vinde în nume propriu produsele, prestează serviciile, încheie contractul cu clientul și emite factura fiscală pentru fiecare comandă pe shop.syshub.ro. NETOPIA Payments procesează plățile cu cardul. Furnizorii de echipamente nu sunt părți în contractul de vânzare dintre magazin și client.</p>
				<p>Condițiile se aplică persoanelor fizice și juridice. Drepturile specifice consumatorilor se aplică persoanelor fizice care cumpără în scopuri din afara activității lor profesionale. Pentru achizițiile profesionale se aplică și oferta sau contractul convenit.</p>
				<h2>Produse, oferte și servicii</h2>
				<p>Verificați înainte de comandă modelul, specificațiile, unitatea de vânzare, cantitatea și compatibilitatea. Pentru proiectare, instalare sau mentenanță, oferta individuală indică lucrările, materialele, termenele, plata și recepția. Oferta devine obligatorie după acceptare. <?php echo esc_html( $details['service'] ); ?></p>
				<h2>Comanda, prețul și plata</h2>
				<p>Adăugați articolele în coș și verificați adresa, serviciile asociate, transportul și totalul înainte de trimitere. Prețurile pentru consumatori sunt în lei românești (RON), cu TVA inclus. În funcție de opțiunile afișate la finalizarea comenzii, puteți plăti cu cardul prin NETOPIA Payments, prin transfer bancar sau ramburs la livrare. Factura este transmisă electronic sau, la cerere, pe hârtie.</p>
				<p>Trimiterea comenzii este o solicitare de cumpărare. Contractul se încheie când vă comunicăm pe un suport durabil acceptarea comenzii. În caz de stoc indisponibil, eroare evidentă sau plată refuzată vă anunțăm. Modificările necesită acordul dumneavoastră. Dacă nu onorăm comanda, restituim integral și fără întârziere sumele încasate.</p>
				<h2 id="livrare">Politica de livrare</h2>
				<p>GENE SYS SECURITY SRL primește produsele de la furnizori și le predă direct clientului la ridicare sau curierului pentru livrare. Furnizorii nu expediază comenzile direct clienților.</p>
				<p>Termenul estimat este de <strong><?php echo esc_html( $details['time'] ); ?></strong>. <?php echo esc_html( $details['cost'] ); ?> Selectați metoda disponibilă pentru destinație. Pentru ridicare vă comunicăm când comanda este pregătită și locul de predare.</p>
				<p>Dacă termenul nu poate fi respectat, vă informăm și puteți accepta o nouă dată sau anula comanda cu rambursare integrală. Riscul se transferă la primirea bunurilor de către consumator sau persoana desemnată, în condițiile legii. Semnalați eventualele deteriorări și păstrați documentele de transport pentru verificare.</p>
				<h2 id="anulare">Politica de anulare a comenzii</h2>
				<p>Înainte de expediere, ridicare sau începerea serviciului, solicitați anularea la <?php echo $email; ?> sau <?php echo $phone; ?>. Indicați numele și numărul comenzii, iar pentru anulare parțială și articolele vizate. Vă confirmăm prin e-mail dacă am putut opri expedierea ori lucrarea. Pentru anularea integrală înainte de expediere sau prestare, restituim integral suma încasată prin aceeași metodă, fără întârzieri nejustificate.</p>
				<p>Dacă expedierea sau prestarea a început, ne puteți transmite declarația de retragere în condițiile de mai jos. Pentru reprogramări, contactați-ne înaintea programării.</p>
				<h2>Garanții și reclamații</h2>
				<p>Răspundem pentru neconformitățile bunurilor în condițiile OUG 140/2021, de regulă timp de doi ani de la livrare. Puteți solicita repararea sau înlocuirea fără costuri și, în cazurile prevăzute de lege, reducerea prețului ori încetarea contractului. Garanțiile comerciale și garanția lucrărilor se aplică potrivit certificatelor și documentelor de recepție, fără a limita drepturile legale.</p>
				<p>Trimiteți reclamația la <?php echo $email; ?>, cu numărul comenzii și descrierea problemei. Dacă nu ajungem la o soluție, puteți contacta <a href="https://anpc.ro/">ANPC</a>, folosi <a href="<?php echo esc_url( Schrack_Store_Policies::SAL_URL ); ?>">portalul ANPC pentru soluționarea alternativă a litigiilor (SAL)</a> sau sesiza instanțele competente. Consultați și <a href="https://consumer-redress.ec.europa.eu/index_ro">opțiunile de soluționare a litigiilor în UE</a>. Se aplică legislația română, fără a limita protecția imperativă a consumatorului.</p>
				<h2>Utilizarea magazinului și condiții contractuale</h2>
				<p>Clientul comunică date corecte și păstrează confidențialitatea accesului la cont. Textele, imaginile și documentația aparțin vânzătorului sau titularilor de drepturi. Utilizarea lor respectă legislația privind proprietatea intelectuală.</p>
				<p>În cazul unor împrejurări de forță majoră, partea afectată anunță cealaltă parte și ia măsuri pentru limitarea efectelor. Orice limitare de răspundere se aplică numai în limitele permise de lege. Nu sunt afectate drepturile obligatorii ale consumatorilor.</p>
				<p>Versiunea acceptată la comandă guvernează contractul. Consultați <?php echo Schrack_Store_Policies::link( 'privacy' ); ?> pentru date, cookie-uri și comunicări comerciale.</p>
				<h2>Politica de retur și retragere</h2>
				<?php Schrack_Store_Policies::withdrawal_link(); ?>
			<?php else : ?>
				<section id="retragere" class="schrack-account">
					<?php echo ( new Schrack_Return_Manager() )->render_guest_form( Schrack_Store_Policies::url( 'returns', 'retragere' ) ); ?>
				</section>
			<?php endif; ?>
			<h2>Termenul și procedura de retragere</h2>
			<p>Conform OUG 34/2014, în cazul contractelor la distanță, consumatorul se poate retrage fără justificare în 14 zile calendaristice de la primirea fizică a bunului de către el sau o persoană desemnată, alta decât transportatorul. Pentru o singură comandă livrată separat, termenul curge de la primirea ultimului produs, lot sau a ultimei piese. Pentru servicii curge de la încheierea contractului.</p>
			<p>Folosiți opțiunea „Retrageți-vă din contract aici” din subsolul magazinului, inclusiv fără cont, completați datele și apăsați „Confirmați retragerea”. Vă trimitem fără întârziere un e-mail cu declarația, data și ora transmiterii. Puteți trimite și orice declarație neechivocă prin e-mail sau poștă la adresele de mai sus. Este suficientă expedierea declarației înainte de expirarea termenului.</p>
			<h2>Restituirea produselor și a banilor</h2>
			<p>Expediați sau predați bunurile la adresa de mai sus fără întârzieri nejustificate, în cel mult 14 zile de la comunicarea retragerii. Suportați costul direct al returului, cu excepția cazurilor în care acesta revine vânzătorului. Răspundeți doar pentru diminuarea valorii provocată de manipulări care depășesc verificarea naturii, caracteristicilor și funcționării bunului.</p>
			<p>La retragerea integrală rambursăm toate sumele încasate, inclusiv livrarea standard, în cel mult 14 zile de la notificare. Diferența pentru o livrare mai scumpă aleasă expres nu se restituie. Folosim aceeași metodă de plată, fără comision, dacă nu convenim expres altfel. Pentru bunuri putem aștepta primirea lor sau dovada expedierii, oricare intervine prima, dacă nu ne-am oferit să le recuperăm.</p>
			<h2>Servicii și excepții</h2>
			<p>Se aplică excepțiile din art. 16 al OUG 34/2014, inclusiv pentru bunurile realizate după specificațiile clientului sau clar personalizate. Dacă solicitați expres începerea serviciului în perioada de retragere, puteți datora partea proporțională deja prestată, în condițiile legii. Pentru servicii plătite executate integral dreptul încetează numai în condițiile acordului expres prealabil și confirmării că înțelegeți pierderea dreptului după executarea integrală.</p>
			<h2>Model opțional de declarație</h2>
			<blockquote>Către GENE SYS SECURITY SRL, <?php echo $address; ?>, <?php echo $email; ?>. Vă notific retragerea mea din contractul privind următoarele bunuri sau servicii … Comandate la … Primite la … Numele și adresa consumatorului … Data … Semnătura (doar pentru hârtie) …</blockquote>
		<?php endif; ?>
	</article>
</main>
<?php echo $shop_footer; ?>
<?php wp_footer(); ?>
</body>
</html>
