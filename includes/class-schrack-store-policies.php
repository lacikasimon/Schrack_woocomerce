<?php
/** Public SysHUB shop information. Keep existing WordPress/Elementor documents intact. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Schrack_Store_Policies {
	public const SAL_URL = 'https://reclamatiisal.anpc.ro/';
	private const OPTION = 'schrack_store_details';
	private const PAGES = array(
		'terms'   => 'terms-conditions',
		'privacy' => 'privacy',
		'returns' => 'refund-and-returns-policy',
		'contact' => 'contact-2',
	);
	public const TITLES = array(
		'terms'   => 'Termeni și condiții',
		'privacy' => 'Politica de confidențialitate și GDPR',
		'returns' => 'Retur și retragere din contract',
		'contact' => 'Contact',
	);
	private const EXCERPTS = array(
		'terms'   => 'Condițiile de cumpărare de la GENE SYS SECURITY SRL. Informații despre prețuri, facturare, plată, livrare, anulare, garanții și retragere.',
		'privacy' => 'Cum folosește GENE SYS SECURITY SRL datele personale în magazinul SysHUB, ce cookie-uri utilizăm și cum vă puteți exercita drepturile GDPR.',
		'returns' => 'Transmiteți online declarația de retragere din contract, inclusiv fără cont. Aflați termenele, pașii pentru retur și condițiile de rambursare.',
		'contact' => 'Contactați GENE SYS SECURITY SRL pentru informații despre comenzi, livrare, ridicare personală și servicii de montaj.',
		'account' => 'Accesați contul SysHUB pentru comenzi, facturi, adrese de livrare și retrageri din contract.',
	);
	private const DEFAULTS = array(
		'email'   => 'office@syshub.ro',
		'street'  => 'Str. Gheorghe Barițiu 86, cod poștal 440135',
		'time'    => '7–10 zile lucrătoare de la confirmarea comenzii, atât pentru produsele din stoc, cât și pentru cele aduse de la furnizor',
		'cost'    => 'Ridicarea personală este gratuită. Dacă este disponibilă livrarea prin curier, costul apare după completarea adresei, înainte de trimiterea comenzii.',
		'service' => 'Serviciul acoperă exclusiv manopera pentru montarea unei baterii într-un sistem fotovoltaic. Prețul nu include bateria, materialele sau deplasarea. Înainte de comandă, comunicați-ne localitatea și modelele bateriei și invertorului pentru verificarea compatibilității, a disponibilității în zonă și pentru programare. Lucrările suplimentare se ofertează separat și necesită acordul dumneavoastră.',
	);

	public function init(): void {
		add_filter( 'template_include', array( $this, 'template' ), 100 );
		add_action( 'template_redirect', array( $this, 'legacy_links' ), 1 );
		add_filter( 'woocommerce_order_button_text', static function ( $label ) {
			return WC()->cart && WC()->cart->needs_payment() ? 'Comandă cu obligație de plată' : $label;
		}, 100 );
		add_filter( 'woocommerce_get_terms_page_id', static fn( $id ) => self::page_id( 'terms' ) ?: $id );
		add_filter( 'woocommerce_privacy_policy_page_id', static fn( $id ) => self::page_id( 'privacy' ) ?: $id );
		add_filter( 'privacy_policy_url', static fn() => self::url( 'privacy' ) );
		add_filter( 'woocommerce_get_terms_and_conditions_checkbox_text', static fn() => 'Am citit și accept ' . self::link( 'terms', 'termenii și condițiile' ) . '.' );
		add_filter( 'woocommerce_get_privacy_policy_text', static function ( $text, $type ) {
			$purpose = 'registration' === $type ? 'administrarea contului' : 'procesarea comenzii';
			return 'Folosim datele pentru ' . $purpose . '. Consultați ' . self::link( 'privacy' ) . '.';
		}, 20, 2 );
		// WooCommerce otherwise embeds the original Elementor placeholder under the checkbox.
		add_action( 'wp_loaded', static function () {
			remove_action( 'woocommerce_checkout_terms_and_conditions', 'wc_terms_and_conditions_page_content', 30 );
		} );
		add_action( 'woocommerce_checkout_terms_and_conditions', array( $this, 'checkout_info' ), 25 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'withdrawal_link' ) );
		add_filter( 'woocommerce_product_get_short_description', array( $this, 'service_description' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'admin_menu' ), 30 );
		add_action( 'wp_ajax_schrack_store_details', array( $this, 'save' ) );
		add_action( 'admin_post_schrack_store_details', array( $this, 'save' ) );
	}

	public static function details(): array {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::DEFAULTS );
	}

	private static function page_id( string $key ): int {
		$page = get_page_by_path( self::PAGES[ $key ], OBJECT, array( 'page' ) );
		return $page && 'publish' === $page->post_status && ! $page->post_password ? (int) $page->ID : 0;
	}

	public static function url( string $key, string $anchor = '' ): string {
		$id = self::page_id( $key );
		$url = $id ? get_permalink( $id ) : add_query_arg( 'schrack_info', $key, home_url( '/' ) );
		return $url . ( $anchor ? '#' . $anchor : '' );
	}

	public static function link( string $key, string $label = '', string $anchor = '' ): string {
		return sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( self::url( $key, $anchor ) ), esc_html( $label ?: self::TITLES[ $key ] ) );
	}

	public static function withdrawal_link(): void {
		echo '<a class="schrack-withdrawal-link" href="' . esc_url( self::url( 'returns', 'retragere' ) ) . '">Retrageți-vă din contract aici</a>';
	}

	public function checkout_info(): void {
		$data = self::details();
		echo '<div class="schrack-checkout-info"><strong>GENE SYS SECURITY SRL</strong> vinde și facturează în lei (RON). ';
		echo 'Livrare estimată în ' . esc_html( $data['time'] ) . '. ' . esc_html( $data['cost'] ) . '<br>';
		echo self::link( 'terms', 'Livrare', 'livrare' ) . ' · ' . self::link( 'terms', 'Anulare comandă', 'anulare' ) . ' · ';
		echo self::link( 'returns', 'Retrageți-vă din contract aici', 'retragere' ) . '</div>';
	}

	public function service_description( $value, $product ) {
		if ( 'servicii-de-montaj-baterie-pentru-sistemul-fotovoltaic' !== $product->get_slug()
			|| ( '' !== trim( wp_strip_all_tags( $value ) ) && trim( wp_strip_all_tags( $value ) ) !== $product->get_name() ) ) {
			return $value;
		}
		return self::details()['service'];
	}

	public function legacy_links(): void {
		if ( is_preview() || ( isset( $_GET['elementor-preview'] ) && current_user_can( 'edit_pages' ) ) || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'GET', 'HEAD' ), true ) ) { return; }
		$target = '';
		if ( is_page( 'terms-and-conditions' ) ) {
			$target = 'terms';
		} elseif ( is_404() && get_query_var( 'page_id' ) && (int) get_query_var( 'page_id' ) === (int) get_option( 'wp_page_for_privacy_policy' ) ) {
			$target = 'privacy';
		} elseif ( is_404() && 'contact' === get_query_var( 'pagename' ) ) {
			$target = 'contact';
		}
		if ( $target ) {
			wp_safe_redirect( self::url( $target ), 302 );
			exit;
		}
	}

	/** SiteSEO builds page descriptions from the saved Elementor excerpt, before rendering the body. */
	private function page_preview( int $page_id, string $key ): void {
		$title = self::TITLES[ $key ] ?? 'Contul meu';
		add_filter( 'get_the_excerpt', static function ( $excerpt, $post ) use ( $page_id, $key ) {
			return $post instanceof WP_Post && $page_id === $post->ID ? self::EXCERPTS[ $key ] : $excerpt;
		}, 1, 2 );
		if ( 'account' === $key && is_wc_endpoint_url() ) { return; }
		add_filter( 'the_title', static function ( $original, $id = 0 ) use ( $page_id, $title ) {
			return $page_id === $id ? $title : $original;
		}, 10, 2 );
	}

	/** Elementor's document cache can bypass the per-container rendering hooks. */
	public function account_banner( string $html ): string {
		if ( ! str_contains( $html, 'data-id="fb436e1"' ) ) { return $html; }
		return str_replace(
			array( '>Găsiți piese pentru mașina dvs.</h2>', 'Veți găsi piese de schimb pentru mașini electrice, oferte exclusive și informații utile.' ),
			array( '>Contul dumneavoastră SysHUB</h2>', self::EXCERPTS['account'] ),
			$html
		);
	}

	/** Use a single public view for each policy, including sites without the old demo pages. */
	public function template( string $template ): string {
		if ( is_preview() || ( isset( $_GET['elementor-preview'] ) && current_user_can( 'edit_pages' ) ) || is_feed() || is_embed() ) { return $template; }
		$key = '';
		if ( is_page() ) {
			$page = get_queried_object();
			if ( $page instanceof WP_Post && ! $page->post_parent && ! $page->post_password && 'publish' === $page->post_status ) {
				$key = array_search( $page->post_name, self::PAGES, true );
				if ( $key ) {
					$this->page_preview( $page->ID, $key );
				} elseif ( function_exists( 'is_account_page' ) && is_account_page() && $page->ID === wc_get_page_id( 'myaccount' ) ) {
					$this->page_preview( $page->ID, 'account' );
					add_filter( 'elementor/frontend/the_content', array( $this, 'account_banner' ) );
				}
			}
		}
		if ( ( is_front_page() || is_home() ) && isset( $_GET['schrack_info'] ) && is_string( $_GET['schrack_info'] ) ) {
			$key = sanitize_key( wp_unslash( $_GET['schrack_info'] ) );
		}
		if ( ! is_string( $key ) || ! isset( self::TITLES[ $key ] ) ) { return $template; }
		set_query_var( 'schrack_store_document', $key );
		add_filter( 'pre_get_document_title', static fn() => self::TITLES[ $key ] . ' – SysHUB', 100 );
		if ( 'returns' === $key ) {
			nocache_headers();
			do_action( 'litespeed_control_set_nocache', 'Formular de retragere' );
			wp_enqueue_style( 'schrack-wc-account' );
		}
		wp_enqueue_style( 'schrack-store-info', SCHRACK_WC_SYNC_URL . 'assets/store-info.css', array(), SCHRACK_WC_SYNC_VERSION );
		return SCHRACK_WC_SYNC_PATH . 'templates/store-info.php';
	}

	public function admin_menu(): void {
		add_submenu_page( 'woocommerce', 'Date magazin și politici', 'Date magazin și politici', 'manage_woocommerce', 'schrack-store', array( $this, 'admin' ) );
	}

	public function admin(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Acces interzis.' ); }
		$data = self::details();
		$fields = array( 'email' => 'E-mail public și notificări de retragere', 'street' => 'Stradă și cod poștal, Satu Mare', 'time' => 'Termen de livrare estimat', 'cost' => 'Condiții și costuri de livrare', 'service' => 'Manoperă montaj baterie fotovoltaică' );
		wp_enqueue_script( 'schrack-store-forms', SCHRACK_WC_SYNC_URL . 'assets/store-forms.js', array(), SCHRACK_WC_SYNC_VERSION, true );
		?>
		<div class="wrap">
			<h1>Date magazin și politici</h1>
			<p>Verificați informațiile afișate clienților. Tarifele și zonele de livrare se configurează separat în WooCommerce.</p>
			<p><?php foreach ( self::TITLES as $key => $title ) { echo self::link( $key ) . ' &nbsp; '; } ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-schrack-store-form="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
				<input type="hidden" name="action" value="schrack_store_details">
				<?php wp_nonce_field( 'schrack_store_details', 'store_nonce' ); ?>
				<?php foreach ( $fields as $key => $label ) : ?>
					<p><label><strong><?php echo esc_html( $label ); ?></strong><br>
					<?php if ( 'email' === $key ) : ?>
						<input type="email" name="email" class="regular-text" value="<?php echo esc_attr( $data['email'] ); ?>" required>
					<?php else : ?>
						<textarea class="large-text" name="<?php echo esc_attr( $key ); ?>" rows="3" required><?php echo esc_textarea( $data[ $key ] ); ?></textarea>
					<?php endif; ?>
					</label></p>
				<?php endforeach; ?>
				<button type="submit" class="button button-primary">Salvează</button>
				<p role="status" data-store-result></p>
			</form>
		</div>
		<?php
	}

	public function save(): void {
		$nonce = isset( $_POST['store_nonce'] ) && is_string( $_POST['store_nonce'] ) ? wp_unslash( $_POST['store_nonce'] ) : '';
		if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( $nonce, 'schrack_store_details' ) ) {
			wp_die( 'Acces interzis.', '', array( 'response' => 403 ) );
		}
		$data = array();
		foreach ( self::DEFAULTS as $field => $default ) {
			$value = $_POST[ $field ] ?? '';
			$data[ $field ] = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
			if ( '' === $data[ $field ] || ( 'email' === $field && ! is_email( $data[ $field ] ) ) ) {
				if ( wp_doing_ajax() ) { wp_send_json_error( 'Completați toate câmpurile și verificați adresa de e-mail.', 400 ); }
				wp_die( 'Date incomplete.' );
			}
		}
		if ( update_option( self::OPTION, $data, false ) ) {
			do_action( 'litespeed_purge', '*' );
			do_action( 'schrack_catalog_pages_purged' );
		} elseif ( self::details() !== $data ) {
			if ( wp_doing_ajax() ) { wp_send_json_error( 'Salvarea a eșuat.', 500 ); }
			wp_die( 'Salvarea a eșuat.' );
		}
		if ( wp_doing_ajax() ) { wp_send_json_success( 'Datele au fost salvate.' ); }
		wp_safe_redirect( admin_url( 'admin.php?page=schrack-store' ) );
		exit;
	}
}
