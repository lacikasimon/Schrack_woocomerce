<?php
/**
 * Elementor footer renderer matching the Syshub footer.
 *
 * @package SchrackWooCommerceSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Schrack_Footer_Renderer {
	/**
	 * Renders the footer module.
	 *
	 * @param array<string,mixed> $settings Widget settings.
	 */
	public function render( array $settings, string $instance_id = '' ): string {
		$settings = $this->sanitize_settings( $settings );
		$store = Schrack_Store_Policies::details();
		// Old Elementor templates contain a different street number.
		$settings['address_two'] = $store['street'];

		wp_enqueue_style( 'schrack-wc-footer' );
		$defer_render = ! is_admin() && ! is_preview() && ! isset( $_GET['elementor-preview'] )
			&& ( ( function_exists( 'is_shop' ) && is_shop() )
				|| ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) )
			&& apply_filters( 'schrack_wc_sync_defer_footer_render', true );

		$style = sprintf(
			'--schrack-footer-accent:%1$s;--schrack-footer-deep:%2$s;--schrack-footer-radius:%3$dpx;--schrack-footer-width:%4$dpx;',
			esc_attr( $settings['accent_color'] ),
			esc_attr( $settings['deep_color'] ),
			(int) $settings['radius'],
			(int) $settings['max_width']
		);

		ob_start();
		?>
		<footer
			id="<?php echo esc_attr( '' !== $instance_id ? 'schrack-footer-' . $instance_id : 'schrack-footer' ); ?>"
			class="<?php echo esc_attr( 'schrack-footer' . ( $defer_render ? ' schrack-footer--defer-render' : '' ) ); ?>"
			style="<?php echo esc_attr( $style ); ?>"
		>
			<?php echo $this->regional_program_footer(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

			<?php if ( '' !== $settings['top_message'] ) : ?>
				<div class="schrack-footer__top">
					<p><?php echo esc_html( $settings['top_message'] ); ?></p>
				</div>
			<?php endif; ?>

			<div class="schrack-footer__inner">
				<div class="schrack-footer__grid">
					<div class="schrack-footer__brand">
						<a class="schrack-footer__logo-link" href="<?php echo esc_url( $settings['site_url'] ); ?>" aria-label="<?php echo esc_attr( $settings['brand_name'] ); ?>">
							<img src="<?php echo esc_url( $settings['logo_url'] ); ?>" alt="" width="40" height="40" loading="lazy" decoding="async">
							<span>
								<strong><?php echo esc_html( $settings['brand_name'] ); ?></strong>
								<?php if ( '' !== $settings['brand_suffix'] ) : ?>
									<small><?php echo esc_html( $settings['brand_suffix'] ); ?></small>
								<?php endif; ?>
							</span>
						</a>

						<?php if ( '' !== $settings['brand_lead'] ) : ?>
							<p class="schrack-footer__lead"><?php echo esc_html( $settings['brand_lead'] ); ?></p>
						<?php endif; ?>

						<?php if ( '' !== $settings['brand_text'] ) : ?>
							<p><?php echo esc_html( $settings['brand_text'] ); ?></p>
						<?php endif; ?>

						<?php if ( 'yes' === $settings['show_social'] ) : ?>
							<div class="schrack-footer__social">
								<h2><?php esc_html_e( 'Retele sociale', 'schrack-woocommerce-sync' ); ?></h2>
								<div>
									<?php foreach ( $this->social_links( $settings['site_url'], $settings['company_name'] ) as $link ) : ?>
										<a href="<?php echo esc_url( $link['href'] ); ?>" target="_blank" rel="noopener noreferrer" aria-label="<?php echo esc_attr( $link['label'] ); ?>">
											<span aria-hidden="true"><?php echo esc_html( $link['short'] ); ?></span>
											<?php echo esc_html( $link['label'] ); ?>
										</a>
									<?php endforeach; ?>
								</div>
							</div>
						<?php endif; ?>
					</div>

					<nav class="schrack-footer__links" aria-label="<?php esc_attr_e( 'Servicii', 'schrack-woocommerce-sync' ); ?>">
						<h2><?php esc_html_e( 'Servicii', 'schrack-woocommerce-sync' ); ?></h2>
						<ul>
							<?php foreach ( $this->service_links() as $link ) : ?>
								<li><a href="<?php echo esc_url( $link['href'] ); ?>"><?php echo esc_html( $link['label'] ); ?></a></li>
							<?php endforeach; ?>
						</ul>
					</nav>

					<nav class="schrack-footer__links" aria-label="<?php esc_attr_e( 'Companie', 'schrack-woocommerce-sync' ); ?>">
						<h2><?php esc_html_e( 'Companie', 'schrack-woocommerce-sync' ); ?></h2>
						<ul>
							<?php foreach ( $this->company_links() as $link ) : ?>
								<li><a href="<?php echo esc_url( $link['href'] ); ?>"><?php echo esc_html( $link['label'] ); ?></a></li>
							<?php endforeach; ?>
						</ul>
					</nav>

					<div class="schrack-footer__contact">
						<h2><?php esc_html_e( 'Contact', 'schrack-woocommerce-sync' ); ?></h2>
						<div class="schrack-footer__contact-list">
							<a href="<?php echo esc_url( 'tel:' . $settings['phone_tel'] ); ?>">
								<span aria-hidden="true"></span>
								<?php echo esc_html( $settings['phone_display'] ); ?>
							</a>
							<a href="mailto:<?php echo esc_attr( $store['email'] ); ?>"><?php echo esc_html( $store['email'] ); ?></a>
							<div>
								<span aria-hidden="true"></span>
								<p>
									<?php foreach ( $this->address_lines( $settings ) as $line ) : ?>
										<em><?php echo esc_html( $line ); ?></em>
									<?php endforeach; ?>
								</p>
							</div>
						</div>
					</div>
				</div>

				<?php if ( 'yes' === $settings['show_anpc'] || 'yes' === $settings['show_payments'] ) : ?>
					<div class="schrack-footer__compliance">
						<?php if ( 'yes' === $settings['show_anpc'] || 'yes' === $settings['show_payments'] ) : ?>
							<div class="schrack-footer__service-tags" aria-label="<?php esc_attr_e( 'Servicii complete', 'schrack-woocommerce-sync' ); ?>">
								<h3><?php esc_html_e( 'Servicii complete:', 'schrack-woocommerce-sync' ); ?></h3>
								<div>
									<?php foreach ( array( __( 'Consultanta', 'schrack-woocommerce-sync' ), __( 'Proiectare', 'schrack-woocommerce-sync' ), __( 'Executie', 'schrack-woocommerce-sync' ), __( 'Mentenanta', 'schrack-woocommerce-sync' ) ) as $tag ) : ?>
										<span><?php echo esc_html( $tag ); ?></span>
									<?php endforeach; ?>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( 'yes' === $settings['show_anpc'] ) : ?>
							<div class="schrack-footer__anpc">
								<h3><?php esc_html_e( 'ANPC', 'schrack-woocommerce-sync' ); ?></h3>
								<div>
									<?php foreach ( $this->anpc_links() as $link ) : ?>
										<a href="<?php echo esc_url( $link['href'] ); ?>" target="_blank" rel="nofollow noopener noreferrer" aria-label="<?php echo esc_attr( $link['label'] ); ?>">
											<img src="<?php echo esc_url( $link['src'] ); ?>" alt="<?php echo esc_attr( $link['label'] ); ?>" width="<?php echo esc_attr( $link['width'] ); ?>" height="<?php echo esc_attr( $link['height'] ); ?>" loading="lazy" decoding="async">
										</a>
									<?php endforeach; ?>
								</div>
							</div>
						<?php endif; ?>

						<?php if ( 'yes' === $settings['show_payments'] ) : ?>
							<div class="schrack-footer__payments" aria-label="<?php esc_attr_e( 'Metode de plata acceptate', 'schrack-woocommerce-sync' ); ?>">
								<img
									src="<?php echo esc_url( $this->payment_logo_src() ); ?>"
									alt="<?php esc_attr_e( 'NETOPIA Payments, Mastercard si Visa', 'schrack-woocommerce-sync' ); ?>"
									width="1852"
									height="349"
									loading="lazy"
									decoding="async"
								>
							</div>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<div class="schrack-footer__bottom">
					<?php Schrack_Store_Policies::withdrawal_link(); ?>
					<p class="schrack-footer__legal">
						<?php echo esc_html( $settings['company_name'] ); ?> · CUI <?php echo esc_html( $settings['cui'] ); ?> · Reg. Com. <?php echo esc_html( $settings['reg_com'] ); ?> · <?php echo esc_html( $settings['cui_note'] ); ?> · EUID <?php echo esc_html( $settings['euid'] ); ?>
					</p>

					<div class="schrack-footer__bottom-row">
						<p><?php echo esc_html( sprintf( __( '© %1$d %2$s. Toate drepturile rezervate.', 'schrack-woocommerce-sync' ), (int) gmdate( 'Y' ), $settings['brand_name'] ) ); ?></p>
						<nav aria-label="<?php esc_attr_e( 'Linkuri legale', 'schrack-woocommerce-sync' ); ?>">
							<?php foreach ( $this->legal_links() as $link ) : ?>
								<a href="<?php echo esc_url( $link['href'] ); ?>" <?php echo $link['external'] ? 'target="_blank" rel="noopener noreferrer"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
									<?php echo esc_html( $link['label'] ); ?>
								</a>
							<?php endforeach; ?>
						</nav>
					</div>
				</div>
			</div>
		</footer>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Returns the mandatory Programul Regional Nord-Vest footer strip.
	 */
	private function regional_program_footer(): string {
		$regional_links = $this->regional_links();

		ob_start();
		?>
		<section class="schrack-footer__regional" aria-label="<?php esc_attr_e( 'Subsol obligatoriu Programul Regional Nord-Vest', 'schrack-woocommerce-sync' ); ?>">
			<p class="schrack-footer__regional-slogan"><?php esc_html_e( 'Investim în viitorul regiunii!', 'schrack-woocommerce-sync' ); ?></p>
			<div class="schrack-footer__county-band" aria-label="<?php esc_attr_e( 'Judetele Regiunii de Dezvoltare Nord-Vest', 'schrack-woocommerce-sync' ); ?>">
				<?php foreach ( $this->county_band() as $county ) : ?>
					<span style="<?php echo esc_attr( 'background-color:' . $county['color'] . ';color:' . $county['text'] . ';' ); ?>"><?php echo esc_html( $county['label'] ); ?></span>
				<?php endforeach; ?>
			</div>
			<div class="schrack-footer__regional-links">
				<?php foreach ( $regional_links as $index => $link ) : ?>
					<span>
						<a href="<?php echo esc_url( $link['href'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $link['label'] ); ?></a>
						<?php if ( $index < count( $regional_links ) - 1 ) : ?>
							<i aria-hidden="true">|</i>
						<?php endif; ?>
					</span>
				<?php endforeach; ?>
			</div>
			<div class="schrack-footer__opportunities">
				<p>
					<?php esc_html_e( 'Pentru informații detaliate despre celelalte programe cofinanțate de Uniunea Europeană, vă invităm să vizitați', 'schrack-woocommerce-sync' ); ?>
					<a href="https://www.oportunitati-ue.gov.ro/" target="_blank" rel="noopener noreferrer">www.oportunitati-ue.gov.ro</a>.
				</p>
			</div>
		</section>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Normalizes widget settings.
	 *
	 * @param array<string,mixed> $settings Raw settings.
	 * @return array<string,string|int>
	 */
	private function sanitize_settings( array $settings ): array {
		$defaults = array(
			'top_message'   => __( 'Instalatii electrice · Fotovoltaice · Securitate — solutii integrate pentru proiectul tau', 'schrack-woocommerce-sync' ),
			'company_name'  => 'GENE SYS SECURITY SRL',
			'brand_name'    => 'SysHUB',
			'brand_suffix'  => '',
			'brand_lead'    => __( 'Proiectare, executie si mentenanta pentru instalatii electrice, fotovoltaice si sisteme de securitate.', 'schrack-woocommerce-sync' ),
			'brand_text'    => __( 'Lucram cu beneficiari privati, firme de constructii si administratori de patrimoniu — oferte clare, documentatie conforma si suport dupa receptie.', 'schrack-woocommerce-sync' ),
			'logo_url'      => 'https://syshub.ro/assets/genesys-logo-D16z0xlU.svg',
			'site_url'      => 'https://syshub.ro/',
			'phone_display' => '0749 235 958',
			'phone_tel'     => '+40749235958',
			'address_one'   => __( 'Judet Satu Mare, loc. Satu Mare', 'schrack-woocommerce-sync' ),
			'address_two'   => __( 'Str. Gheorghe Baritiu 86, cod postal 440135', 'schrack-woocommerce-sync' ),
			'cui'           => 'RO 38322763',
			'cui_note'      => __( 'Platitor de TVA (la facturare)', 'schrack-woocommerce-sync' ),
			'reg_com'       => 'J2017001105304',
			'euid'          => 'ROONRC.J2017001105304',
			'show_social'       => 'yes',
			'show_anpc'         => 'yes',
			'show_payments'     => 'yes',
			'accent_color'      => '#1e40af',
			'deep_color'        => '#172554',
			'max_width'         => 1280,
			'radius'            => 8,
		);

		$settings = wp_parse_args( $settings, $defaults );

		foreach ( array( 'top_message', 'company_name', 'brand_name', 'brand_suffix', 'brand_lead', 'brand_text', 'phone_display', 'phone_tel', 'address_one', 'address_two', 'cui', 'cui_note', 'reg_com', 'euid' ) as $key ) {
			$settings[ $key ] = sanitize_text_field( (string) $settings[ $key ] );
		}

		$settings = $this->normalize_brand_display( $settings );

		foreach ( array( 'show_social', 'show_anpc', 'show_payments' ) as $key ) {
			$settings[ $key ] = 'yes' === (string) $settings[ $key ] ? 'yes' : 'no';
		}

		$settings['logo_url']     = esc_url_raw( (string) $settings['logo_url'] );
		$settings['site_url']     = esc_url_raw( (string) $settings['site_url'] );
		$settings['accent_color'] = sanitize_hex_color( (string) $settings['accent_color'] ) ?: $defaults['accent_color'];
		$settings['deep_color']   = sanitize_hex_color( (string) $settings['deep_color'] ) ?: $defaults['deep_color'];
		$settings['max_width']    = max( 960, min( 1440, absint( $settings['max_width'] ) ) );
		$settings['radius']       = max( 0, min( 8, absint( $settings['radius'] ) ) );

		if ( '' === $settings['logo_url'] ) {
			$settings['logo_url'] = $defaults['logo_url'];
		}

		if ( '' === $settings['site_url'] ) {
			$settings['site_url'] = $defaults['site_url'];
		}

		return $settings;
	}

	/**
	 * Keeps older Elementor instances aligned with the current public brand name.
	 *
	 * @param array<string,string|int> $settings Sanitized settings.
	 * @return array<string,string|int>
	 */
	private function normalize_brand_display( array $settings ): array {
		$legacy_brand_names = array( 'GENE SYS SECURITY', 'GENE SYS SECURITY SRL', 'SYSHUB' );

		if ( in_array( strtoupper( (string) $settings['brand_name'] ), $legacy_brand_names, true ) ) {
			$settings['brand_name'] = 'SysHUB';
		}

		if ( 'syshub' === strtolower( (string) $settings['brand_name'] ) ) {
			$settings['brand_suffix'] = '';
		}

		return $settings;
	}

	/**
	 * Returns footer service links.
	 *
	 * @return array<int,array{label:string,href:string}>
	 */
	private function service_links(): array {
		return array(
			array( 'label' => __( 'Instalatii electrice & proiectare', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/servicii/instalatii-electrice' ),
			array( 'label' => __( 'Sisteme fotovoltaice (on-grid / off-grid)', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/servicii/fotovoltaice' ),
			array( 'label' => __( 'Supraveghere video (CCTV)', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/servicii/securitate-cctv' ),
			array( 'label' => __( 'Detectie la efractie & alarmare', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/servicii/detectie-efractie' ),
			array( 'label' => __( 'Mentenanta tehnica', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/servicii/mentenanta' ),
			array( 'label' => __( 'Consultanta & infrastructura electrica', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/servicii/consultanta' ),
		);
	}

	/**
	 * Returns Programul Regional Nord-Vest official links.
	 *
	 * @return array<int,array{label:string,href:string}>
	 */
	private function regional_links(): array {
		return array(
			array( 'label' => 'www.regionordvest.ro', 'href' => 'https://regionordvest.ro/' ),
			array( 'label' => 'www.nord-vest.ro', 'href' => 'https://www.nord-vest.ro/' ),
		);
	}

	/**
	 * Returns Regiunea de Dezvoltare Nord-Vest county band colors.
	 *
	 * The three lightest swatches (BH, BN, CJ) get the dark footer slate as
	 * their text color instead of white -- white-on-light-blue fails WCAG AA
	 * contrast (as low as 1.79:1) while the mandated background colors
	 * themselves must stay unchanged.
	 *
	 * @return array<int,array{label:string,color:string,text:string}>
	 */
	private function county_band(): array {
		return array(
			array(
				'label' => 'BH',
				'color' => '#84CDDD',
				'text'  => 'var(--schrack-footer-slate)',
			),
			array(
				'label' => 'BN',
				'color' => '#2EBBD5',
				'text'  => 'var(--schrack-footer-slate)',
			),
			array(
				'label' => 'CJ',
				'color' => '#188CB1',
				'text'  => 'var(--schrack-footer-slate)',
			),
			array(
				'label' => 'MM',
				'color' => '#196194',
				'text'  => '#fff',
			),
			array(
				'label' => 'SJ',
				'color' => '#1E528F',
				'text'  => '#fff',
			),
			array(
				'label' => 'SM',
				'color' => '#2A416F',
				'text'  => '#fff',
			),
		);
	}

	/**
	 * Returns footer company links.
	 *
	 * @return array<int,array{label:string,href:string}>
	 */
	private function company_links(): array {
		return array(
			array( 'label' => __( 'Despre Noi', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/#despre-noi' ),
			array( 'label' => __( 'De ce noi', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/#de-ce-noi' ),
			array( 'label' => __( 'Servicii', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/#servicii' ),
			array( 'label' => __( 'Sectoare', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/#sectoare' ),
			array( 'label' => __( 'Proces', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/#proces' ),
			array( 'label' => __( 'Certificari', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/#certificari' ),
			array( 'label' => __( 'Experienta', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/#experienta' ),
			array( 'label' => __( 'Intrebari', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/#intrebari' ),
			array( 'label' => __( 'Proiecte', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/proiecte' ),
			array( 'label' => __( 'Finantare UE', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/finantare-ue' ),
			array( 'label' => __( 'Contact', 'schrack-woocommerce-sync' ), 'href' => Schrack_Store_Policies::url( 'contact' ) ),
		);
	}

	/**
	 * Returns legal links.
	 *
	 * @return array<int,array{label:string,href:string,external:bool}>
	 */
	private function legal_links(): array {
		return array(
			array( 'label' => __( 'Finantare UE', 'schrack-woocommerce-sync' ), 'href' => 'https://syshub.ro/finantare-ue', 'external' => true ),
			array( 'label' => 'Termeni și condiții', 'href' => Schrack_Store_Policies::url( 'terms' ), 'external' => false ),
			array( 'label' => 'Livrare', 'href' => Schrack_Store_Policies::url( 'terms', 'livrare' ), 'external' => false ),
			array( 'label' => 'Anulare comandă', 'href' => Schrack_Store_Policies::url( 'terms', 'anulare' ), 'external' => false ),
			array( 'label' => 'Politica de retur', 'href' => Schrack_Store_Policies::url( 'returns' ), 'external' => false ),
			array( 'label' => 'Confidențialitate și GDPR', 'href' => Schrack_Store_Policies::url( 'privacy' ), 'external' => false ),
			array( 'label' => 'Cookie-uri', 'href' => Schrack_Store_Policies::url( 'privacy', 'cookie' ), 'external' => false ),
		);
	}

	/**
	 * Returns the local NETOPIA payments logo URL.
	 */
	private function payment_logo_src(): string {
		return SCHRACK_WC_SYNC_URL . 'assets/netopia-payments-bg-white.png';
	}

	/**
	 * Returns ANPC image links.
	 *
	 * Width/height mirror each SVG's native viewBox ratio at the 250px display
	 * width set by .schrack-footer__anpc img, so the browser can reserve the
	 * correct box before the (lazy-loaded) image arrives and avoid a layout shift.
	 *
	 * @return array<int,array{label:string,href:string,src:string,width:int,height:int}>
	 */
	private function anpc_links(): array {
		return array(
			array(
				'label'  => __( 'ANPC - Autoritatea Nationala pentru Protectia Consumatorilor', 'schrack-woocommerce-sync' ),
				'href'   => 'https://anpc.ro/',
				'src'    => 'https://syshub.ro/assets/anpc-logo-C3lA3zda.svg',
				'width'  => 250,
				'height' => 119,
			),
			array(
				'label'  => __( 'SAL ANPC', 'schrack-woocommerce-sync' ),
				'href'   => 'https://anpc.ro/ce-este-sal/',
				'src'    => 'https://syshub.ro/assets/anpc-sal-BLYQEtJZ.svg',
				'width'  => 250,
				'height' => 62,
			),
			array(
				'label'  => __( 'Redresare consumatori UE', 'schrack-woocommerce-sync' ),
				'href'   => 'https://consumer-redress.ec.europa.eu/site-relocation_en',
				'src'    => 'https://syshub.ro/assets/anpc-sol-vgITSumg.svg',
				'width'  => 250,
				'height' => 62,
			),
		);
	}

	/**
	 * Returns share links used by the Syshub footer.
	 *
	 * @return array<int,array{label:string,href:string,short:string}>
	 */
	private function social_links( string $site_url, string $company_name ): array {
		return array(
			array(
				'label' => 'Facebook',
				'href'  => 'https://www.facebook.com/profile.php?id=61590108433393',
				'short' => 'f',
			),
			array(
				'label' => 'LinkedIn',
				'href'  => 'https://www.linkedin.com/sharing/share-offsite/?url=' . rawurlencode( $site_url ),
				'short' => 'in',
			),
			array(
				'label' => 'WhatsApp',
				'href'  => 'https://wa.me/?text=' . rawurlencode( $company_name . ' - ' . $site_url ),
				'short' => 'wa',
			),
		);
	}

	/**
	 * Returns address lines.
	 *
	 * @param array<string,mixed> $settings Widget settings.
	 * @return array<int,string>
	 */
	private function address_lines( array $settings ): array {
		return array_values(
			array_filter(
				array(
					(string) $settings['address_one'],
					(string) $settings['address_two'],
				),
				static fn( string $line ): bool => '' !== $line
			)
		);
	}
}
