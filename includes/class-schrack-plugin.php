<?php
/**
 * Main plugin bootstrap.
 *
 * @package SchrackWooCommerceSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Schrack_Plugin {
	/**
	 * Singleton instance.
	 *
	 * @var Schrack_Plugin|null
	 */
	private static ?Schrack_Plugin $instance = null;

	/**
	 * Settings service.
	 *
	 * @var Schrack_Settings|null
	 */
	private ?Schrack_Settings $settings = null;

	/**
	 * Logger service.
	 *
	 * @var Schrack_Logger|null
	 */
	private ?Schrack_Logger $logger = null;

	/**
	 * Admin service.
	 *
	 * @var Schrack_Admin|null
	 */
	private ?Schrack_Admin $admin = null;

	/**
	 * Product edit screen admin fields (supplier box, raw feed data box).
	 *
	 * @var Schrack_Product_Admin_Fields|null
	 */
	private ?Schrack_Product_Admin_Fields $product_admin_fields = null;

	/**
	 * Cron service.
	 *
	 * @var Schrack_Cron|null
	 */
	private ?Schrack_Cron $cron = null;

	/**
	 * Resumable product and supplier CSV exporter.
	 *
	 * @var Schrack_Product_Exporter|null
	 */
	private ?Schrack_Product_Exporter $product_exporter = null;

	/**
	 * Resumable WooCommerce product CSV importer.
	 *
	 * @var Schrack_Product_Importer|null
	 */
	private ?Schrack_Product_Importer $product_importer = null;

	/**
	 * Elementor integration.
	 *
	 * @var Schrack_Elementor|null
	 */
	private ?Schrack_Elementor $elementor = null;

	/**
	 * Frontend image loader.
	 *
	 * @var Schrack_Frontend_Image_Loader|null
	 */
	private ?Schrack_Frontend_Image_Loader $frontend_image_loader = null;

	/**
	 * B2B pricing service.
	 *
	 * @var Schrack_B2B_Pricing|null
	 */
	private ?Schrack_B2B_Pricing $b2b_pricing = null;

	/**
	 * Newsletter subscription service.
	 *
	 * @var Schrack_Newsletter|null
	 */
	private ?Schrack_Newsletter $newsletter = null;

	/**
	 * Customer return request service.
	 *
	 * @var Schrack_Return_Manager|null
	 */
	private ?Schrack_Return_Manager $return_manager = null;

	/**
	 * Returns the singleton instance.
	 */
	public static function instance(): Schrack_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initializes the plugin.
	 */
	public function init(): void {
		$this->load_dependencies();

		$this->settings = new Schrack_Settings();
		$this->logger   = new Schrack_Logger( $this->settings );
		$this->cron     = new Schrack_Cron( $this->settings, $this->logger );
		$this->cron->init();
		( new Schrack_EDoc_Bridge( $this->settings ) )->init();
		( new Schrack_EDoc_Test_Orders() )->init();
		$this->product_exporter = new Schrack_Product_Exporter( $this->settings, $this->logger );
		$this->product_exporter->init();
		$this->product_importer = new Schrack_Product_Importer( $this->settings, $this->logger );
		$this->product_importer->init();
		( new Schrack_Attribute_Merge_Job() )->init();
		$this->frontend_image_loader = new Schrack_Frontend_Image_Loader( $this->settings, $this->logger );
		$this->frontend_image_loader->init();
		( new Schrack_Product_Hero_Cache() )->init();
		( new Schrack_Frontend_Performance() )->init();
		( new Schrack_Critical_Woo_Styles() )->init();
		( new Schrack_Consent_Renderer() )->init();
		( new Schrack_Elementor_Assets() )->init();
		( new Schrack_Cache_Warmer() )->init();
		( new Schrack_Cache_Invalidation() )->init();
		( new Schrack_Catalog_Facet_Cache() )->init();
		( new Schrack_Search_Index() )->init();
		( new Schrack_Log_Archive() )->init();
		( new Schrack_Performance_Tools() )->init();
		( new Schrack_Media_Maintenance() )->init();
		$this->b2b_pricing = new Schrack_B2B_Pricing();
		$this->b2b_pricing->init();
		$this->newsletter = new Schrack_Newsletter();
		$this->newsletter->init();
		add_action( 'before_woocommerce_init', array( $this, 'configure_cash_on_delivery' ) );
		( new Schrack_Checkout_Identity() )->init();
		( new Schrack_Store_Policies() )->init();
		$this->return_manager = new Schrack_Return_Manager();
		$this->return_manager->init();
		$this->elementor = new Schrack_Elementor();
		$this->elementor->init();
		( new Schrack_Product_Services() )->init();
		( new Schrack_Required_Services_Cart() )->init();

		add_action( 'wp_head', array( $this, 'render_favicons' ), 100 );
		add_action( 'admin_head', array( $this, 'render_favicons' ), 100 );
		add_action( 'login_head', array( $this, 'render_favicons' ), 100 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_support_widget_assets' ) );
		add_action( 'wp_footer', array( $this, 'render_support_widget' ), 5 );

		if ( is_admin() ) {
			add_action( 'wp_ajax_' . Schrack_Price_Review::ACTION, array( new Schrack_Price_Review( $this->settings ), 'ajax' ) );
			$this->admin = new Schrack_Admin( $this->settings, $this->logger, $this->cron, $this->product_exporter, $this->product_importer );
			$this->admin->init();

			$this->product_admin_fields = new Schrack_Product_Admin_Fields();
			$this->product_admin_fields->init();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Schrack_WP_CLI::register( $this->settings, $this->logger, $this->cron );
		}

		add_action( 'admin_notices', array( $this, 'dependency_notices' ) );
	}

	/**
	 * Enable the native gateway once on install or Git update. Subsequent
	 * changes, including disabling it, belong to WooCommerce payment settings.
	 */
	public function configure_cash_on_delivery(): void {
		if ( 'yes' === get_option( 'schrack_cod_configured' ) ) {
			return;
		}

		$stored = get_option( 'woocommerce_cod_settings', array() );
		if ( ! is_array( $stored ) ) {
			return;
		}

		$settings            = $stored;
		$settings['enabled'] = 'yes';
		$settings['title']   = 'Ramburs – plată la livrare';
		$settings['description']  ??= 'Plătești la primirea comenzii.';
		$settings['instructions'] ??= 'Plata se face la primirea comenzii.';

		if ( $stored === $settings || update_option( 'woocommerce_cod_settings', $settings ) ) {
			update_option( 'schrack_cod_configured', 'yes' );
		}
	}

	/**
	 * Loads required class files.
	 */
	private function load_dependencies(): void {
		$files = array(
			'class-schrack-settings.php',
			'class-schrack-logger.php',
			'class-schrack-memory-guard.php',
			'class-schrack-category-markup.php',
			'class-schrack-manual-price.php',
			'class-schrack-price-unit.php',
			'class-schrack-price-approval.php',
			'class-schrack-price-exclusions.php',
			'class-schrack-price-exclusion-batch.php',
			'class-schrack-price-review.php',
			'class-schrack-category-csv-importer.php',
			'class-schrack-product-exporter.php',
			'class-schrack-product-importer.php',
			'class-schrack-attribute-extractor.php',
			'class-schrack-attribute-merger.php',
			'class-schrack-attribute-merge-job.php',
			'class-schrack-soap-client.php',
			'class-schrack-product-mapper.php',
			'class-schrack-frontend-image-loader.php',
			'class-schrack-product-hero-cache.php',
			'class-schrack-consent-renderer.php',
			'class-schrack-frontend-performance.php',
			'class-schrack-critical-woo-styles.php',
			'class-schrack-elementor-assets.php',
			'class-schrack-cache-warmer.php',
			'class-schrack-cache-invalidation.php',
			'class-schrack-catalog-facet-cache.php',
			'class-schrack-search-index.php',
			'class-schrack-log-archive.php',
			'class-schrack-performance-tools.php',
			'class-schrack-media-maintenance.php',
			'class-schrack-seo-compatibility.php',
			'class-schrack-stock-label.php',
			'class-schrack-b2b-pricing.php',
			'class-schrack-newsletter.php',
			'class-schrack-checkout-identity.php',
			'class-schrack-catalog-importer.php',
			'class-schrack-telesystem-importer.php',
			'class-schrack-edoc-client.php',
			'class-schrack-edoc-orders.php',
			'class-schrack-edoc-commands.php',
			'class-schrack-edoc-invoices.php',
			'class-schrack-edoc-invoice-mail.php',
			'class-schrack-edoc-importer.php',
			'class-schrack-edoc-bridge.php',
			'class-schrack-edoc-test-orders.php',
			'class-schrack-image-sync.php',
			'class-schrack-price-sync.php',
			'class-schrack-stock-sync.php',
			'class-schrack-product-filter-renderer.php',
			'class-schrack-navigation.php',
			'class-schrack-header-renderer.php',
			'class-schrack-header-search-renderer.php',
			'class-schrack-product-page-renderer.php',
			'class-schrack-product-services.php',
			'class-schrack-required-services-cart.php',
			'class-schrack-registration-renderer.php',
			'class-schrack-store-policies.php',
			'class-schrack-return-manager.php',
			'class-schrack-account-renderer.php',
			'class-schrack-cart-checkout-renderer.php',
			'class-schrack-catalog-query.php',
			'class-schrack-homepage-renderer.php',
			'class-schrack-featured-categories-renderer.php',
			'class-schrack-footer-renderer.php',
			'class-schrack-funding-renderer.php',
			'class-schrack-support-renderer.php',
			'class-schrack-elementor.php',
			'class-schrack-cron.php',
			'class-schrack-admin.php',
			'class-schrack-product-admin-fields.php',
			'class-schrack-wp-cli.php',
		);

		foreach ( $files as $file ) {
			require_once SCHRACK_WC_SYNC_PATH . 'includes/' . $file;
		}
	}

	/**
	 * Activation checks and setup.
	 */
	public static function activate(): void {
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			wp_die( esc_html__( 'Product furnizor importer requires PHP 8.1 or newer.', 'schrack-woocommerce-sync' ) );
		}

		if ( ! extension_loaded( 'soap' ) ) {
			wp_die( esc_html__( 'Product furnizor importer requires the PHP SOAP extension.', 'schrack-woocommerce-sync' ) );
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! class_exists( 'WooCommerce' ) && ! is_plugin_active( 'woocommerce/woocommerce.php' ) ) {
			wp_die( esc_html__( 'Product furnizor importer requires WooCommerce to be installed and active.', 'schrack-woocommerce-sync' ) );
		}

		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-settings.php';
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-logger.php';
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-newsletter.php';

		Schrack_Settings::install_defaults();
		Schrack_Logger::create_table();
		Schrack_Newsletter::install_table();
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-edoc-bridge.php';
		Schrack_EDoc_Bridge::install();
	}

	/**
	 * Deactivation cleanup.
	 */
	public static function deactivate(): void {
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-settings.php';
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-cron.php';

		Schrack_Cron::clear_scheduled_actions();
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-edoc-bridge.php';
		Schrack_EDoc_Bridge::clear_schedule();
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-edoc-invoice-mail.php';
		Schrack_EDoc_Invoice_Mail::clear_schedule();
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-cache-warmer.php';
		Schrack_Cache_Warmer::clear_schedule();
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-search-index.php';
		Schrack_Search_Index::clear_schedule();
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-log-archive.php';
		Schrack_Log_Archive::clear_schedule();
		require_once SCHRACK_WC_SYNC_PATH . 'includes/class-schrack-media-maintenance.php';
		Schrack_Media_Maintenance::clear_schedule();
	}

	/**
	 * Shows dependency notices after activation-time checks are no longer enough.
	 */
	public function dependency_notices(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Product furnizor importer is inactive until WooCommerce is active.', 'schrack-woocommerce-sync' )
			);
		}

		if ( ! extension_loaded( 'soap' ) ) {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Product furnizor importer requires the PHP SOAP extension.', 'schrack-woocommerce-sync' )
			);
		}
	}

	/**
	 * Enqueues global frontend support widget assets when enabled.
	 */
	public function enqueue_support_widget_assets(): void {
		if ( ! $this->is_support_widget_enabled() ) {
			return;
		}

		wp_enqueue_style( 'schrack-wc-support' );
		wp_enqueue_script( 'schrack-wc-support' );
	}

	/**
	 * Renders the global frontend support widget when enabled.
	 */
	public function render_support_widget(): void {
		if ( ! $this->is_support_widget_enabled() ) {
			return;
		}

		$renderer = new Schrack_Support_Renderer();

		echo $renderer->render( array(), 'global' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Prints the Syshub favicon used by the React website.
	 */
	public function render_favicons(): void {
		$svg_url = esc_url( SCHRACK_WC_SYNC_URL . 'assets/favicons/favicon.svg' );

		printf( '<link rel="icon" href="%s" type="image/svg+xml">' . "\n", $svg_url );
		printf( '<link rel="alternate icon" href="%s">' . "\n", $svg_url );
	}

	/**
	 * Checks whether the global support widget should be visible.
	 */
	private function is_support_widget_enabled(): bool {
		return ! is_admin() && $this->settings instanceof Schrack_Settings && 'yes' === $this->settings->get( 'support_widget_enabled', 'no' );
	}

	/**
	 * Returns settings.
	 */
	public function settings(): ?Schrack_Settings {
		return $this->settings;
	}

	/**
	 * Returns logger.
	 */
	public function logger(): ?Schrack_Logger {
		return $this->logger;
	}
}
