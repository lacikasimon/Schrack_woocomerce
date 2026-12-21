<?php
/**
 * Customer return requests for WooCommerce orders.
 *
 * @package SchrackWooCommerceSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Schrack_Return_Manager {
	public const ACTION       = 'schrack_wc_sync_submit_return';
	public const NONCE_ACTION = 'schrack_wc_sync_return';

	private const META_KEY                = '_schrack_return_requests';
	private const NOTICE_QUERY_ARG        = 'schrack_return_notice';
	private const NOTICE_TRANSIENT_PREFIX = 'schrack_return_notice_';
	private const RATE_TRANSIENT_PREFIX   = 'schrack_return_rate_';
	private const RETURN_WINDOW_DAYS      = 14;

	/**
	 * Registers return hooks.
	 */
	public function init(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_submission' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle_submission' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle_submission' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'handle_submission' ) );
		add_action( 'wp_ajax_schrack_resend_receipt', array( $this, 'resend_receipt' ) );
		add_shortcode( 'schrack_return_form', array( $this, 'return_shortcode' ) );
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 20 );

		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'add_account_order_action' ), 20, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_native_order_panel' ), 20 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'render_admin_order_data' ) );

		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_admin_return_column' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_admin_return_column' ), 20, 2 );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_admin_return_column' ), 20 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_hpos_admin_return_column' ), 20, 2 );
	}

	/**
	 * Registers the central return-request screen below WooCommerce.
	 */
	public function register_admin_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Cereri de retur', 'schrack-woocommerce-sync' ),
			__( 'Retururi', 'schrack-woocommerce-sync' ),
			'manage_woocommerce',
			'schrack-sync-returns',
			array( $this, 'render_admin_returns_page' )
		);
	}

	/**
	 * Renders a paginated overview of all orders with return requests.
	 */
	public function render_admin_returns_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Nu ai permisiunea de a vedea cererile de retur.', 'schrack-woocommerce-sync' ) );
		}

		$page     = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( (string) $_GET['paged'] ) ) ) : 1;
		$per_page = max( 10, min( 100, (int) apply_filters( 'schrack_wc_admin_returns_per_page', 20 ) ) );
		$orders   = array();
		$total    = 0;
		$pages    = 0;
		$error    = '';

		if ( function_exists( 'wc_get_orders' ) ) {
			try {
				$result = wc_get_orders(
					array(
						'limit'      => $per_page,
						'page'       => $page,
						'paginate'   => true,
						'orderby'    => 'date',
						'order'      => 'DESC',
						'meta_query' => array(
							array(
								'key'     => self::META_KEY,
								'compare' => 'EXISTS',
							),
						),
					)
				);

				if ( is_object( $result ) && isset( $result->orders ) ) {
					$orders = is_array( $result->orders ) ? $result->orders : array();
					$total  = isset( $result->total ) ? absint( $result->total ) : count( $orders );
					$pages  = isset( $result->max_num_pages ) ? absint( $result->max_num_pages ) : 1;
				} elseif ( is_array( $result ) ) {
					$orders = $result;
					$total  = count( $orders );
					$pages  = 1;
				}
			} catch ( Throwable $exception ) {
				$error = $exception->getMessage();
			}
		}

		?>
		<div class="wrap schrack-sync-admin schrack-returns-admin">
			<h1><?php esc_html_e( 'Cereri de retur', 'schrack-woocommerce-sync' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Toate solicitarile de retur trimise din contul clientului sau din formularul pentru comenzi fara cont.', 'schrack-woocommerce-sync' ); ?></p>

			<div class="schrack-returns-admin__summary">
				<div>
					<span><?php esc_html_e( 'Cereri gasite', 'schrack-woocommerce-sync' ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( $total ) ); ?></strong>
				</div>
				<a class="button" href="<?php echo esc_url( $this->admin_orders_url() ); ?>"><?php esc_html_e( 'Vezi toate comenzile', 'schrack-woocommerce-sync' ); ?></a>
			</div>

			<?php if ( '' !== $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( sprintf( __( 'Cererile de retur nu au putut fi incarcate: %s', 'schrack-woocommerce-sync' ), $error ) ); ?></p></div>
			<?php elseif ( empty( $orders ) ) : ?>
				<div class="schrack-panel schrack-returns-admin__empty">
					<h2><?php esc_html_e( 'Nu exista cereri de retur', 'schrack-woocommerce-sync' ); ?></h2>
					<p><?php esc_html_e( 'Cererile noi vor aparea automat aici dupa trimiterea formularului.', 'schrack-woocommerce-sync' ); ?></p>
				</div>
			<?php else : ?>
				<div class="schrack-returns-admin__table-wrap">
					<table class="widefat fixed striped schrack-returns-admin__table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Retur', 'schrack-woocommerce-sync' ); ?></th>
								<th><?php esc_html_e( 'Comanda', 'schrack-woocommerce-sync' ); ?></th>
								<th><?php esc_html_e( 'Client', 'schrack-woocommerce-sync' ); ?></th>
								<th><?php esc_html_e( 'Produse', 'schrack-woocommerce-sync' ); ?></th>
								<th><?php esc_html_e( 'Motiv', 'schrack-woocommerce-sync' ); ?></th>
								<th><?php esc_html_e( 'Status', 'schrack-woocommerce-sync' ); ?></th>
								<th><?php esc_html_e( 'Actiuni', 'schrack-woocommerce-sync' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $orders as $order ) : ?>
								<?php if ( $order instanceof WC_Order ) : ?>
									<?php foreach ( $this->requests( $order ) as $request ) : ?>
										<?php echo $this->admin_return_row( $order, $request ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<?php endforeach; ?>
								<?php endif; ?>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<?php if ( $pages > 1 ) : ?>
					<div class="tablenav bottom">
						<div class="tablenav-pages">
							<?php
							echo wp_kses_post(
								paginate_links(
									array(
										'base'      => add_query_arg( 'paged', '%#%', menu_page_url( 'schrack-sync-returns', false ) ),
										'format'    => '',
										'current'   => $page,
										'total'     => $pages,
										'prev_text' => __( '‹ Anterior', 'schrack-woocommerce-sync' ),
										'next_text' => __( 'Urmator ›', 'schrack-woocommerce-sync' ),
									)
								)
							);
							?>
						</div>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders one request row on the central admin screen.
	 *
	 * @param array<string,mixed> $request Request data.
	 */
	private function admin_return_row( WC_Order $order, array $request ): string {
		$created_at   = $this->format_gmt_date( (string) ( $request['created_at'] ?? '' ) );
		$customer     = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$company      = trim( (string) $order->get_billing_company() );
		$email        = sanitize_email( (string) ( $request['email'] ?? $order->get_billing_email() ) );
		$phone        = sanitize_text_field( (string) ( $request['phone'] ?? $order->get_billing_phone() ) );
		$status       = sanitize_key( (string) ( $request['status'] ?? 'requested' ) );
		$status_class = 'is-' . sanitize_html_class( $status );
		$source       = 'account' === ( $request['source'] ?? '' ) ? __( 'Cont client', 'schrack-woocommerce-sync' ) : __( 'Formular vizitator', 'schrack-woocommerce-sync' );
		$order_url    = method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : admin_url( 'post.php?post=' . $order->get_id() . '&action=edit' );
		$products     = $this->request_product_lines( $request );
		$message      = trim( (string) ( $request['message'] ?? '' ) );

		ob_start();
		?>
		<tr>
			<td data-label="<?php esc_attr_e( 'Retur', 'schrack-woocommerce-sync' ); ?>">
				<strong><?php echo esc_html( (string) ( $request['id'] ?? '-' ) ); ?></strong>
				<small><?php echo esc_html( $created_at ); ?></small>
				<small><?php echo esc_html( $source ); ?></small>
			</td>
			<td data-label="<?php esc_attr_e( 'Comanda', 'schrack-woocommerce-sync' ); ?>">
				<a href="<?php echo esc_url( $order_url ); ?>"><strong>#<?php echo esc_html( $order->get_order_number() ); ?></strong></a>
				<small><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></small>
				<small><?php echo wp_kses_post( $order->get_formatted_order_total() ); ?></small>
			</td>
			<td data-label="<?php esc_attr_e( 'Client', 'schrack-woocommerce-sync' ); ?>">
				<strong><?php echo esc_html( '' !== $company ? $company : ( '' !== $customer ? $customer : __( 'Client fara nume', 'schrack-woocommerce-sync' ) ) ); ?></strong>
				<?php if ( '' !== $email ) : ?><a href="mailto:<?php echo esc_attr( $email ); ?>"><?php echo esc_html( $email ); ?></a><?php endif; ?>
				<?php if ( '' !== $phone ) : ?><small><?php echo esc_html( $phone ); ?></small><?php endif; ?>
			</td>
			<td data-label="<?php esc_attr_e( 'Produse', 'schrack-woocommerce-sync' ); ?>">
				<?php if ( empty( $products ) ) : ?>
					<span>—</span>
				<?php else : ?>
					<ul>
						<?php foreach ( $products as $product_line ) : ?>
							<li><?php echo esc_html( $product_line ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</td>
			<td data-label="<?php esc_attr_e( 'Motiv', 'schrack-woocommerce-sync' ); ?>">
				<strong><?php echo esc_html( (string) ( $request['reason_label'] ?? '-' ) ); ?></strong>
				<?php if ( '' !== $message ) : ?><small><?php echo nl2br( esc_html( $message ) ); ?></small><?php endif; ?>
			</td>
			<td data-label="<?php esc_attr_e( 'Status', 'schrack-woocommerce-sync' ); ?>">
				<span class="schrack-returns-admin__status <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $this->request_status_label( $status ) ); ?></span>
			</td>
			<td data-label="<?php esc_attr_e( 'Actiuni', 'schrack-woocommerce-sync' ); ?>">
				<a class="button button-primary" href="<?php echo esc_url( $order_url ); ?>"><?php esc_html_e( 'Deschide comanda', 'schrack-woocommerce-sync' ); ?></a>
			</td>
		</tr>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Returns readable product lines for an admin return row.
	 *
	 * @param array<string,mixed> $request Request data.
	 * @return array<int,string>
	 */
	private function request_product_lines( array $request ): array {
		$lines = array();
		$items = isset( $request['items'] ) && is_array( $request['items'] ) ? $request['items'] : array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$quantity = max( 0, (int) ( $item['quantity'] ?? 0 ) );
			$name     = sanitize_text_field( (string) ( $item['name'] ?? '' ) );
			$sku      = sanitize_text_field( (string) ( $item['sku'] ?? '' ) );

			if ( '' !== $name ) {
				$lines[] = sprintf( '%d × %s%s', $quantity, $name, '' !== $sku ? ' (SKU: ' . $sku . ')' : '' );
			}
		}

		if ( empty( $lines ) && ! empty( $request['guest_description'] ) ) {
			$description = sanitize_textarea_field( (string) $request['guest_description'] );
			$lines       = array_values( array_filter( array_map( 'trim', preg_split( '/\R/', $description ) ?: array() ) ) );
		}

		return $lines;
	}

	/**
	 * Returns the main WooCommerce order-list URL.
	 */
	private function admin_orders_url(): string {
		return admin_url( 'admin.php?page=wc-orders' );
	}

	/**
	 * Renders the guest return form.
	 */
	public function render_guest_form( string $redirect = '' ): string {
		$redirect = '' !== $redirect ? $redirect : $this->current_url();

		ob_start();
		?>
		<div class="schrack-account__panel schrack-account__panel--wide schrack-account__return-panel" id="schrack-guest-return">
			<?php echo $this->render_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<div class="schrack-account__panel-head">
				<div>
					<span class="schrack-account__tag"><?php esc_html_e( 'Retragere din contract', 'schrack-woocommerce-sync' ); ?></span>
					<h3><?php esc_html_e( 'Retrageți-vă din contract aici', 'schrack-woocommerce-sync' ); ?></h3>
					<p><?php esc_html_e( 'Nu aveți nevoie de cont sau de un motiv. Introduceți numărul comenzii și adresa de e-mail folosită la cumpărare. Veți primi confirmarea la această adresă.', 'schrack-woocommerce-sync' ); ?></p>
				</div>
			</div>

			<form class="schrack-account__return-form" data-schrack-store-form="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="return_mode" value="guest">
				<input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect ); ?>">
				<input class="schrack-account__website" type="text" name="website" value="" tabindex="-1" autocomplete="off" aria-hidden="true">
				<?php wp_nonce_field( self::NONCE_ACTION, 'schrack_return_nonce' ); ?>

				<div class="schrack-account__register-grid">
					<?php echo $this->input_field( 'declarant', 'Nume și prenume', 'text', true, 'name' ); ?>
					<?php echo $this->input_field( 'order_number', 'Numărul comenzii', 'text', true, 'off', '#' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $this->input_field( 'billing_email', 'E-mailul comenzii pentru confirmare', 'email', true, 'email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $this->input_field( 'phone', __( 'Telefon (opțional)', 'schrack-woocommerce-sync' ), 'tel', false, 'tel' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo $this->textarea_field( 'products_description', 'Produse și cantități, doar pentru retragere parțială', false, 'Lăsați gol pentru întreaga comandă' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</div>
				<details>
					<summary>Motiv și detalii suplimentare (opțional)</summary>
					<div class="schrack-account__register-grid">
						<?php echo $this->reason_field(); ?>
						<?php echo $this->textarea_field( 'return_message', 'Detalii suplimentare', false, '' ); ?>
					</div>
				</details>
				<?php $this->confirmation(); ?>
			</form>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Renders the return panel for one authenticated customer's order.
	 */
	public function render_order_return_panel( WC_Order $order, string $redirect = '' ): string {
		$redirect    = '' !== $redirect ? $redirect : $this->current_url();
		$eligibility = $this->get_eligibility( $order );
		$request     = $this->latest_request( $order );

		ob_start();
		?>
		<section class="schrack-account__return-panel" id="schrack-order-return">
			<?php echo $this->render_notice(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<div class="schrack-account__return-head">
				<div>
					<span class="schrack-account__tag"><?php esc_html_e( 'Retur produse', 'schrack-woocommerce-sync' ); ?></span>
					<h4><?php esc_html_e( 'Retrageți-vă din contract aici', 'schrack-woocommerce-sync' ); ?></h4>
				</div>
				<?php if ( '' !== $eligibility['deadline'] ) : ?>
					<span class="schrack-account__return-deadline">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: return deadline. */
								__( 'Termen orientativ: %s', 'schrack-woocommerce-sync' ),
								$eligibility['deadline']
							)
						);
						?>
					</span>
				<?php endif; ?>
			</div>

			<?php if ( is_array( $request ) ) : ?>
				<?php echo $this->render_request_status( $request ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php endif; ?>
			<?php if ( ! $eligibility['eligible'] ) : ?>
				<div class="schrack-account__return-message is-unavailable">
					<strong><?php esc_html_e( 'Retur indisponibil', 'schrack-woocommerce-sync' ); ?></strong>
					<p><?php echo esc_html( $eligibility['message'] ); ?></p>
				</div>
			<?php else : ?>
				<p class="schrack-account__return-intro">Indicați cantitățile pentru care vă retrageți sau folosiți formularul din subsol pentru întreaga comandă. Nu este necesară justificarea.</p>

				<form class="schrack-account__return-form" data-schrack-store-form="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
					<input type="hidden" name="return_mode" value="account">
					<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>">
					<input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect ); ?>">
					<input class="schrack-account__website" type="text" name="website" value="" tabindex="-1" autocomplete="off" aria-hidden="true">
					<?php wp_nonce_field( self::NONCE_ACTION, 'schrack_return_nonce' ); ?>

					<div class="schrack-account__register-grid">
						<?php echo $this->input_field( 'declarant', 'Nume și prenume', 'text', true, 'name', '', trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ); ?>
						<p>Comanda #<?php echo esc_html( $order->get_order_number() ); ?><br>Confirmare prin e-mail la <?php echo esc_html( $order->get_billing_email() ); ?></p>
					</div>
					<div class="schrack-account__return-items">
						<div class="schrack-account__return-items-head">
							<span><?php esc_html_e( 'Produs', 'schrack-woocommerce-sync' ); ?></span>
							<span><?php esc_html_e( 'Cantitate de returnat', 'schrack-woocommerce-sync' ); ?></span>
						</div>
						<?php foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) : ?>
							<?php
							$product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
							$sku     = $product instanceof WC_Product ? $product->get_sku() : '';
							$maximum = max( 0, (int) $item->get_quantity() );
							?>
							<label class="schrack-account__return-item">
								<span>
									<strong><?php echo esc_html( $item->get_name() ); ?></strong>
									<small><?php echo esc_html( '' !== $sku ? 'SKU: ' . $sku : __( 'Fara SKU', 'schrack-woocommerce-sync' ) ); ?></small>
								</span>
								<input type="number" name="return_items[<?php echo esc_attr( (string) $item_id ); ?>]" value="0" min="0" max="<?php echo esc_attr( (string) $maximum ); ?>" step="1" inputmode="numeric" aria-label="<?php echo esc_attr( sprintf( __( 'Cantitate pentru %s', 'schrack-woocommerce-sync' ), $item->get_name() ) ); ?>">
							</label>
						<?php endforeach; ?>
					</div>

					<div class="schrack-account__register-grid">
						<?php echo $this->reason_field(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php echo $this->input_field( 'phone', __( 'Telefon de contact', 'schrack-woocommerce-sync' ), 'tel', false, 'tel', '', $order->get_billing_phone() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php echo $this->textarea_field( 'return_message', __( 'Detalii suplimentare', 'schrack-woocommerce-sync' ), false, __( 'Descrie pe scurt motivul sau starea produsului.', 'schrack-woocommerce-sync' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>

					<?php $this->confirmation(); ?>
				</form>
			<?php endif; ?>
		</section>
		<?php

		return (string) ob_get_clean();
	}

	private function confirmation(): void {
		wp_enqueue_script( 'schrack-store-forms', SCHRACK_WC_SYNC_URL . 'assets/store-forms.js', array(), SCHRACK_WC_SYNC_VERSION, true );
		?>
		<p class="schrack-account__return-intro">Termenul obișnuit este de 14 zile de la primirea bunului sau a ultimului colet pentru livrări separate. Pentru servicii curge de la încheierea contractului. <?php echo Schrack_Store_Policies::link( 'privacy' ); ?></p>
		<label class="schrack-account__terms">
			<input type="checkbox" name="return_terms" value="yes" required>
			<span>Declar că mă retrag din contractul indicat, pentru întreaga comandă sau pentru articolele precizate mai sus.</span>
		</label>
		<button class="schrack-account__button" type="submit">Confirmați retragerea</button>
		<div data-store-result role="status" aria-live="polite"></div>
		<p class="schrack-account__return-intro">Dacă întâmpinați dificultăți, trimiteți declarația la <?php echo esc_html( Schrack_Store_Policies::details()['email'] ); ?>.</p>
		<?php
	}

	/**
	 * Handles both account and guest return submissions.
	 */
	public function handle_submission(): void {
		$redirect = $this->posted_url( 'redirect_to', $this->account_url() );
		$nonce    = $this->posted_text( 'schrack_return_nonce' );

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			$this->redirect_with_notice( $redirect, 'error', __( 'Sesiunea a expirat. Redeschideți formularul sau trimiteți declarația prin e-mail.', 'schrack-woocommerce-sync' ) );
		}

		if ( '' !== $this->posted_text( 'website' ) ) {
			$this->redirect_with_notice( $redirect, 'error', __( 'Cererea nu a putut fi trimisa.', 'schrack-woocommerce-sync' ) );
		}

		$mode = $this->posted_text( 'return_mode' );

		if ( ! in_array( $mode, array( 'account', 'guest' ), true ) ) {
			$this->redirect_with_notice( $redirect, 'error', __( 'Tip de cerere necunoscut.', 'schrack-woocommerce-sync' ) );
		}

		if ( 'yes' !== $this->posted_text( 'return_terms' ) ) {
			$this->redirect_with_notice( $redirect, 'error', __( 'Confirma datele cererii de retur.', 'schrack-woocommerce-sync' ) );
		}

		$reason  = $this->posted_text( 'return_reason' );
		$reasons = $this->return_reasons();

		$declarant = $this->posted_text( 'declarant' );
		if ( '' === $declarant || strlen( $declarant ) > 500 ) {
			$this->redirect_with_notice( $redirect, 'error', 'Completați numele și prenumele.' );
		}
		if ( '' !== $reason && ! isset( $reasons[ $reason ] ) ) {
			$this->redirect_with_notice( $redirect, 'error', __( 'Selecteaza motivul returului.', 'schrack-woocommerce-sync' ) );
		}

		$order = null;
		$items = array();
		$email = '';
		$guest_description = '';

		if ( 'account' === $mode ) {
			if ( ! is_user_logged_in() ) {
				$this->redirect_with_notice( $redirect, 'error', __( 'Trebuie sa fii autentificat pentru acest retur.', 'schrack-woocommerce-sync' ) );
			}

			$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $this->posted_text( 'order_id' ) ) ) : null;

			if ( ! $order instanceof WC_Order || (int) $order->get_user_id() !== get_current_user_id() ) {
				$this->redirect_with_notice( $redirect, 'error', __( 'Comanda nu a fost gasita in contul tau.', 'schrack-woocommerce-sync' ) );
			}

			$items = $this->validated_account_items( $order );

			if ( empty( $items ) ) {
				$this->redirect_with_notice( $redirect, 'error', 'Verificați cantitățile selectate.' );
			}

			$email = sanitize_email( $order->get_billing_email() );
		} else {
			$email = sanitize_email( $this->posted_text( 'billing_email' ) );

			if ( $this->guest_rate_limited() ) {
				$this->redirect_with_notice( $redirect, 'error', __( 'Au fost trimise prea multe cereri. Te rugam sa incerci din nou mai tarziu.', 'schrack-woocommerce-sync' ) );
			}

			$order = $this->find_guest_order( $this->posted_text( 'order_number' ), $email );

			if ( ! $order instanceof WC_Order || ! is_email( $email ) || strtolower( $email ) !== strtolower( sanitize_email( $order->get_billing_email() ) ) ) {
				$this->redirect_with_notice( $redirect, 'error', __( 'Nu am putut valida comanda si adresa de email. Verifica datele introduse.', 'schrack-woocommerce-sync' ) );
			}

			$email = sanitize_email( $order->get_billing_email() );
			$guest_description = $this->posted_textarea( 'products_description' );

			if ( '' === $guest_description ) {
				$guest_description = 'Întreaga comandă';
			}
		}

		if ( ! is_email( $email ) ) {
			$this->redirect_with_notice( $redirect, 'error', 'Adresa de e-mail nu este validă. Contactați magazinul.' );
		}
		$eligibility = $this->get_eligibility( $order );

		if ( ! $eligibility['eligible'] ) {
			$this->redirect_with_notice( $redirect, 'error', $eligibility['message'] );
		}

		$request = array(
			'id'                 => $this->request_id( $order ),
			'status'             => 'requested',
			'created_at'         => current_time( 'mysql', true ),
			'source'             => $mode,
			'customer_user_id'   => 'account' === $mode ? get_current_user_id() : 0,
			'email'              => $email,
			'phone'              => $this->posted_text( 'phone' ),
			'reason'             => $reason,
			'reason_label'       => $reasons[ $reason ] ?? 'Fără motiv declarat',
			'declarant'          => $declarant,
			'order_number'       => $order->get_order_number(),
			'message'            => $this->posted_textarea( 'return_message' ),
			'items'              => $items,
			'guest_description'  => $guest_description,
			'return_deadline'    => $eligibility['deadline'],
		);

		$result = $this->store_declaration( $order, $request );
		$this->redirect_with_notice( $redirect, $result[0], $result[1] );
	}

	/**
	 * Returns eligibility data for an order.
	 *
	 * @return array{eligible:bool,message:string,deadline:string,days_remaining:int}
	 */
	public function get_eligibility( WC_Order $order ): array {
		// Woo order creation/completion are not proof of receipt. Only an authoritative
		// delivery/contract integration can provide the applicable reference instant.
		$reference = (int) apply_filters( 'schrack_wc_return_reference_timestamp', 0, $order );
		$days = max( self::RETURN_WINDOW_DAYS, (int) apply_filters( 'schrack_wc_return_window_days', self::RETURN_WINDOW_DAYS, $order ) );
		$deadline = $reference > 0 ? ( new DateTimeImmutable( '@' . $reference ) )->setTimezone( wp_timezone() )->modify( '+' . $days . ' days' )->setTime( 23, 59, 59 ) : null;
		// Record declarations for manual review even if the date is uncertain, an
		// extension may apply, or the customer already withdrew from another item.
		$allowed = (array) apply_filters( 'schrack_wc_return_eligible_statuses', array( 'pending', 'on-hold', 'processing', 'completed' ), $order );
		$eligible = in_array( $order->get_status(), $allowed, true );
		return array(
			'eligible'       => $eligible,
			'message'        => $eligible ? '' : 'Comanda nu este activă. Puteți transmite declarația prin e-mail.',
			'deadline'       => $deadline ? $deadline->format( get_option( 'date_format' ) ) : '',
			'days_remaining' => $deadline ? max( 0, (int) ceil( ( $deadline->getTimestamp() - time() ) / DAY_IN_SECONDS ) ) : 0,
		);
	}

	/**
	 * Returns the most recent request stored on an order.
	 *
	 * @return array<string,mixed>|null
	 */
	public function latest_request( WC_Order $order ): ?array {
		$requests = $this->requests( $order );

		if ( empty( $requests ) ) {
			return null;
		}

		$request = end( $requests );

		return is_array( $request ) ? $request : null;
	}

	/**
	 * Shortcode for a standalone guest return page.
	 */
	public function return_shortcode( array|string $atts = array() ): string {
		unset( $atts );

		if ( wp_style_is( 'schrack-wc-account', 'registered' ) ) {
			wp_enqueue_style( 'schrack-wc-account' );
		}

		ob_start();
		?>
		<section class="schrack-account schrack-account--returns">
			<div class="schrack-account__inner">
				<?php echo $this->render_guest_form( $this->current_url() ); ?>
			</div>
		</section>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Adds a return action to the native WooCommerce orders table.
	 *
	 * @param array<string,array<string,string>> $actions Existing actions.
	 * @return array<string,array<string,string>>
	 */
	public function add_account_order_action( array $actions, WC_Order $order ): array {
		$eligibility = $this->get_eligibility( $order );
		$request     = $this->latest_request( $order );

		if ( $eligibility['eligible'] || is_array( $request ) ) {
			$actions['schrack-return'] = array(
				'url'  => $order->get_view_order_url() . '#schrack-order-return',
				'name' => is_array( $request ) ? __( 'Vezi returul', 'schrack-woocommerce-sync' ) : __( 'Retrageți-vă din contract aici', 'schrack-woocommerce-sync' ),
			);
		}

		return $actions;
	}

	/**
	 * Renders the panel after the native WooCommerce order table.
	 */
	public function render_native_order_panel( WC_Order $order ): void {
		if ( is_admin() || ! is_user_logged_in() || (int) $order->get_user_id() !== get_current_user_id() ) {
			return;
		}

		if ( function_exists( 'is_account_page' ) && ! is_account_page() ) {
			return;
		}

		if ( wp_style_is( 'schrack-wc-account', 'registered' ) ) {
			wp_enqueue_style( 'schrack-wc-account' );
		}

		echo '<div class="schrack-account schrack-account--native-return">';
		echo $this->render_order_return_panel( $order, $order->get_view_order_url() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	/**
	 * Displays return information in the WooCommerce order edit screen.
	 */
	public function render_admin_order_data( WC_Order $order ): void {
		$requests = $this->requests( $order );

		if ( empty( $requests ) ) {
			return;
		}

		?>
		<div class="order_data_column schrack-admin-return-data">
			<h4><?php esc_html_e( 'Cerere de retur', 'schrack-woocommerce-sync' ); ?></h4>
			<?php foreach ( $requests as $request ) : ?>
				<?php
				$created_at = isset( $request['created_at'] ) ? (string) $request['created_at'] : '';
				$items      = isset( $request['items'] ) && is_array( $request['items'] ) ? $request['items'] : array();
				?>
				<div style="border-left:4px solid #b32d2e;margin:0 0 14px;padding:2px 0 2px 12px;">
					<p><strong><?php echo esc_html( (string) ( $request['id'] ?? __( 'Retur', 'schrack-woocommerce-sync' ) ) ); ?></strong><br>
						<?php echo esc_html( $this->request_status_label( (string) ( $request['status'] ?? 'requested' ) ) ); ?> · <?php echo esc_html( $this->format_gmt_date( $created_at ) ); ?></p>
					<p><strong><?php esc_html_e( 'Motiv:', 'schrack-woocommerce-sync' ); ?></strong> <?php echo esc_html( (string) ( $request['reason_label'] ?? '-' ) ); ?><br>
						<strong><?php esc_html_e( 'Email:', 'schrack-woocommerce-sync' ); ?></strong> <?php echo esc_html( (string) ( $request['email'] ?? '-' ) ); ?><br>
						<strong><?php esc_html_e( 'Telefon:', 'schrack-woocommerce-sync' ); ?></strong> <?php echo esc_html( (string) ( $request['phone'] ?? '-' ) ); ?></p>

					<?php if ( ! empty( $request['receipt'] ) ) : ?>
						<details><summary>Declarația transmisă</summary><?php echo nl2br( esc_html( $request['receipt'] ) ); ?></details>
						<?php if ( ! $order->get_meta( '_schrack_receipt_' . $request['id'] ) && current_user_can( 'manage_woocommerce' ) ) : ?>
							<?php wp_enqueue_script( 'schrack-store-forms', SCHRACK_WC_SYNC_URL . 'assets/store-forms.js', array(), SCHRACK_WC_SYNC_VERSION, true ); ?>
							<div>
								<button type="button" class="button" data-resend-receipt="<?php echo esc_attr( $request['id'] ); ?>"
									data-order="<?php echo (int) $order->get_id(); ?>"
									data-nonce="<?php echo esc_attr( wp_create_nonce( 'schrack_resend_' . $order->get_id() . '_' . $request['id'] ) ); ?>">Retrimite confirmarea</button>
								<span data-store-result role="status">Confirmare netrimisă.</span>
							</div>
						<?php endif; ?>
					<?php endif; ?>
					<?php if ( ! empty( $items ) ) : ?>
						<ul style="margin:0 0 10px 18px;">
							<?php foreach ( $items as $item ) : ?>
								<li><?php echo esc_html( (string) ( $item['quantity'] ?? 0 ) . ' × ' . (string) ( $item['name'] ?? '' ) . ( ! empty( $item['sku'] ) ? ' (SKU: ' . (string) $item['sku'] . ')' : '' ) ); ?></li>
							<?php endforeach; ?>
						</ul>
					<?php elseif ( ! empty( $request['guest_description'] ) ) : ?>
						<p><strong><?php esc_html_e( 'Produse:', 'schrack-woocommerce-sync' ); ?></strong><br><?php echo nl2br( esc_html( (string) $request['guest_description'] ) ); ?></p>
					<?php endif; ?>

					<?php if ( ! empty( $request['message'] ) ) : ?>
						<p><strong><?php esc_html_e( 'Detalii:', 'schrack-woocommerce-sync' ); ?></strong><br><?php echo nl2br( esc_html( (string) $request['message'] ) ); ?></p>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Adds the return column to legacy and HPOS order lists.
	 *
	 * @param array<string,string> $columns Existing columns.
	 * @return array<string,string>
	 */
	public function add_admin_return_column( array $columns ): array {
		$result   = array();
		$inserted = false;

		foreach ( $columns as $key => $label ) {
			$result[ $key ] = $label;

			if ( 'order_status' === $key ) {
				$result['schrack_return'] = __( 'Retur', 'schrack-woocommerce-sync' );
				$inserted = true;
			}
		}

		if ( ! $inserted ) {
			$result['schrack_return'] = __( 'Retur', 'schrack-woocommerce-sync' );
		}

		return $result;
	}

	/**
	 * Renders the return column for legacy order storage.
	 */
	public function render_legacy_admin_return_column( string $column, int $post_id ): void {
		if ( 'schrack_return' !== $column || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $post_id );

		if ( $order instanceof WC_Order ) {
			$this->render_admin_return_column_value( $order );
		}
	}

	/**
	 * Renders the return column for HPOS order storage.
	 */
	public function render_hpos_admin_return_column( string $column, mixed $order ): void {
		if ( 'schrack_return' !== $column ) {
			return;
		}

		if ( ! $order instanceof WC_Order && is_numeric( $order ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( absint( $order ) );
		}

		if ( $order instanceof WC_Order ) {
			$this->render_admin_return_column_value( $order );
		}
	}

	/**
	 * Returns all valid request records from order meta.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function requests( WC_Order $order ): array {
		$value = $order->get_meta( self::META_KEY, true );

		if ( ! is_array( $value ) ) {
			return array();
		}

		if ( isset( $value['id'] ) ) {
			$value = array( $value );
		}

		return array_values( array_filter( $value, 'is_array' ) );
	}

	/**
	 * Validates item quantities posted by an authenticated customer.
	 *
	 * @return array<int,array<string,mixed>>|null
	 */
	private function validated_account_items( WC_Order $order ): ?array {
		$posted = isset( $_POST['return_items'] ) && is_array( $_POST['return_items'] ) ? wp_unslash( $_POST['return_items'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$items  = array();

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			$input = $posted[ $item_id ] ?? '0';
			unset( $posted[ $item_id ] );
			if ( ! is_string( $input ) || ( '' !== $input && ! ctype_digit( $input ) ) ) { return null; }
			$quantity = (int) $input;
			$maximum  = max( 0, (int) $item->get_quantity() );

			if ( $quantity > $maximum ) { return null; }
			if ( 0 === $quantity ) {
				continue;
			}

			$product = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
			$items[] = array(
				'order_item_id' => (int) $item_id,
				'product_id'    => $product instanceof WC_Product ? (int) $product->get_id() : 0,
				'name'          => sanitize_text_field( $item->get_name() ),
				'sku'           => $product instanceof WC_Product ? sanitize_text_field( $product->get_sku() ) : '',
				'quantity'      => $quantity,
			);
		}

		return $posted ? null : $items;
	}

	/**
	 * Finds a guest order by public order number plus billing email.
	 */
	private function find_guest_order( string $order_number, string $email ): ?WC_Order {
		$order_number = ltrim( trim( $order_number ), "# \t\n\r\0\x0B" );

		if ( '' === $order_number || ! is_email( $email ) || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}

		if ( ctype_digit( $order_number ) ) {
			$order = wc_get_order( absint( $order_number ) );

			if ( $order instanceof WC_Order && ( (string) $order->get_id() === $order_number || (string) $order->get_order_number() === $order_number ) ) {
				return $order;
			}
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}

		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => 50,
				'orderby'       => 'date',
				'order'         => 'DESC',
			)
		);

		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( $order instanceof WC_Order && (string) $order->get_order_number() === $order_number ) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * Rate limits guest lookup/submission attempts by IP.
	 */
	private function guest_rate_limited(): bool {
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key   = self::RATE_TRANSIENT_PREFIX . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 32 );
		$count = absint( get_transient( $key ) );

		if ( $count >= 5 ) {
			return true;
		}

		set_transient( $key, $count + 1, 15 * MINUTE_IN_SECONDS );

		return false;
	}

	/**
	 * Creates a readable unique request ID.
	 */
	private function request_id( WC_Order $order ): string {
		$random = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( '', true );
		$random = strtoupper( substr( preg_replace( '/[^a-zA-Z0-9]/', '', $random ) ?: 'RETURN', 0, 8 ) );

		return sprintf( 'RET-%d-%s', $order->get_id(), $random );
	}

	/** Serialize changes to the order's request list, never the mail transports. */
	private function store_declaration( WC_Order $order, array $request ): array {
		global $wpdb;
		$lock = 'schrack_returns_' . md5( $wpdb->prefix . ':' . $order->get_id() );
		$error = array( 'error', 'Nu am putut confirma înregistrarea. Verificați e-mailul sau trimiteți declarația la ' . Schrack_Store_Policies::details()['email'] . '.' );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) ) {
			return $error;
		}
		try {
			$order->read_meta_data( true );
			$requests = $this->requests( $order );
			// Suppress an accidental double submit, not subsequent partial withdrawals.
			$fields = array( 'source', 'declarant', 'email', 'phone', 'reason', 'items', 'message', 'guest_description' );
			$payload = array_intersect_key( $request, array_flip( $fields ) );
			foreach ( array_reverse( $requests ) as $previous ) {
				if ( ! empty( $previous['created_at'] ) && strtotime( $previous['created_at'] . ' UTC' ) > time() - 300
					&& $payload === array_intersect_key( $previous, $payload ) ) {
					return array( 'success', 'Declarația a fost deja înregistrată. Referință ' . $previous['id'] . '.' );
				}
			}
			$request['receipt'] = $this->receipt( $request );
			$requests[] = $request;
			$order->update_meta_data( self::META_KEY, $requests );
			$order->save_meta_data();
			$order->read_meta_data( true );
			if ( ( $this->latest_request( $order )['id'] ?? '' ) !== $request['id'] ) { return $error; }
		} catch ( Throwable $exception ) {
			return $error;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}

		$sent = $this->email_receipt( $order, $request );
		$order->add_order_note( 'Declarație de retragere ' . $request['id'] . '. Verificați termenul în funcție de primirea ultimului produs sau de încheierea contractului de servicii.' );
		$subject = 'Retragere din contract · comanda #' . $request['order_number'];
		$body = $request['receipt'] . "\n\n" . $order->get_edit_order_url();
		if ( ! $sent ) { $body .= "\nConfirmarea prin e-mail a eșuat. Retrimiteți-o din comandă."; }
		try {
			$notified = wp_mail( Schrack_Store_Policies::details()['email'], $subject, $body );
		} catch ( Throwable $exception ) {
			$notified = false;
		}
		if ( ! $notified ) {
			$order->add_order_note( 'Notificarea magazinului privind retragerea nu a putut fi trimisă.' );
		}
		$status = 'Declarația a fost înregistrată. Referință ' . $request['id'] . '. ';
		$status .= $sent ? 'Verificați e-mailul pentru confirmare.' : 'Trimiterea e-mailului a eșuat. Magazinul va putea retrimite confirmarea. Nu retrimiteți declarația.';
		return array( 'success', $status );
	}

	/** Preserve the original declaration, including the instant of transmission, for resends. */
	private function receipt( array $request ): string {
		$when = wp_date( 'd.m.Y H:i:s P', strtotime( $request['created_at'] . ' UTC' ) );
		return implode( "\n", array(
			'GENE SYS SECURITY SRL · Confirmăm primirea declarației de retragere ' . $request['id'] . '.',
			'Data și ora transmiterii: ' . $when,
			'Declarant: ' . $request['declarant'],
			'E-mail pentru confirmare: ' . $request['email'],
			'Telefon: ' . ( $request['phone'] ?: '—' ),
			'Declar că mă retrag din contractul aferent comenzii #' . $request['order_number'] . '.',
			'Bunuri sau servicii: ' . implode( "\n", $this->request_product_lines( $request ) ),
			'Motiv: ' . $request['reason_label'],
			'Detalii: ' . $request['message'],
			'Informații despre retur și rambursare: ' . Schrack_Store_Policies::url( 'returns' ),
		) );
	}

	private function email_receipt( WC_Order $order, array $request ): bool {
		try {
			$sent = wp_mail( $request['email'], 'Confirmare de primire a retragerii · ' . $request['id'], $request['receipt'] );
		} catch ( Throwable $exception ) {
			$sent = false;
		}
		if ( $sent ) {
			$order->update_meta_data( '_schrack_receipt_' . $request['id'], current_time( 'mysql', true ) );
			$order->save_meta_data();
		} else {
			$order->add_order_note( 'E-mailul de confirmare a retragerii ' . $request['id'] . ' nu a fost trimis. Retrimiteți-l din detaliile comenzii.' );
		}
		return $sent;
	}

	public function resend_receipt(): void {
		$order_id = absint( $this->posted_text( 'order_id' ) );
		$id = $this->posted_text( 'receipt_id' );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_shop_order', $order_id )
			|| ! wp_verify_nonce( $this->posted_text( 'receipt_nonce' ), 'schrack_resend_' . $order_id . '_' . $id ) ) {
			wp_die( 'Acces interzis.', '', array( 'response' => 403 ) );
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			foreach ( $this->requests( $order ) as $request ) {
				if ( $id === $request['id'] && ! empty( $request['receipt'] ) && is_email( $request['email'] ) ) {
					if ( $order->get_meta( '_schrack_receipt_' . $id ) || $this->email_receipt( $order, $request ) ) {
						wp_send_json_success( 'Confirmarea a fost trimisă.' );
					}
					wp_send_json_error( 'Trimiterea a eșuat. Verificați serviciul de e-mail.', 500 );
				}
			}
		}
		wp_send_json_error( 'Declarația nu a fost găsită.', 404 );
	}


	/**
	 * Renders a saved request to the customer.
	 *
	 * @param array<string,mixed> $request Request data.
	 */
	private function render_request_status( array $request ): string {
		$created_at = isset( $request['created_at'] ) ? $this->format_gmt_date( (string) $request['created_at'] ) : '';

		ob_start();
		?>
		<div class="schrack-account__return-message is-requested">
			<strong><?php echo esc_html( $this->request_status_label( (string) ( $request['status'] ?? 'requested' ) ) ); ?></strong>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: request ID, 2: request date. */
						__( 'Cererea %1$s a fost inregistrata la %2$s. Te vom contacta cu pasii urmatori.', 'schrack-woocommerce-sync' ),
						(string) ( $request['id'] ?? '-' ),
						$created_at
					)
				);
				?>
			</p>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Renders a value in the admin order-list return column.
	 */
	private function render_admin_return_column_value( WC_Order $order ): void {
		$request = $this->latest_request( $order );

		if ( ! is_array( $request ) ) {
			echo '<span aria-hidden="true">—</span>';
			return;
		}

		$created_at = isset( $request['created_at'] ) ? $this->format_gmt_date( (string) $request['created_at'], true ) : '';
		printf(
			'<mark class="order-status status-on-hold"><span>%1$s</span></mark><br><small>%2$s</small>',
			esc_html( $this->request_status_label( (string) ( $request['status'] ?? 'requested' ) ) ),
			esc_html( $created_at )
		);
	}

	/**
	 * Renders the return notice stored for the current redirect.
	 */
	private function render_notice(): string {
		$key = isset( $_GET[ self::NOTICE_QUERY_ARG ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::NOTICE_QUERY_ARG ] ) ) : '';

		if ( '' === $key ) {
			return '';
		}

		$notice = get_transient( self::NOTICE_TRANSIENT_PREFIX . $key );

		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return '';
		}

		delete_transient( self::NOTICE_TRANSIENT_PREFIX . $key );
		$type = 'success' === ( $notice['type'] ?? '' ) ? 'success' : 'error';

		return sprintf(
			'<div class="schrack-account__notice is-%1$s" role="status">%2$s</div>',
			esc_attr( $type ),
			esc_html( (string) $notice['message'] )
		);
	}

	/**
	 * Redirects with a short-lived return notice.
	 */
	private function redirect_with_notice( string $redirect, string $type, string $message ): never {
		if ( wp_doing_ajax() ) {
			if ( 'success' === $type ) { wp_send_json_success( $message ); }
			wp_send_json_error( $message, 400 );
		}
		$key = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'return_', true );
		$key = sanitize_key( $key );

		set_transient(
			self::NOTICE_TRANSIENT_PREFIX . $key,
			array(
				'type'    => 'success' === $type ? 'success' : 'error',
				'message' => sanitize_text_field( $message ),
			),
			10 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( add_query_arg( self::NOTICE_QUERY_ARG, $key, $redirect ) );
		exit;
	}

	/**
	 * Return reason options.
	 *
	 * @return array<string,string>
	 */
	private function return_reasons(): array {
		return array(
			'changed_mind'    => __( 'M-am razgandit', 'schrack-woocommerce-sync' ),
			'wrong_product'   => __( 'Produs comandat sau livrat gresit', 'schrack-woocommerce-sync' ),
			'defective'       => __( 'Produs defect sau deteriorat', 'schrack-woocommerce-sync' ),
			'not_as_expected' => __( 'Produsul nu corespunde asteptarilor', 'schrack-woocommerce-sync' ),
			'other'           => __( 'Alt motiv', 'schrack-woocommerce-sync' ),
		);
	}

	/**
	 * Renders the return reason select.
	 */
	private function reason_field(): string {
		ob_start();
		?>
		<label class="schrack-account__field">
			<span>Motivul retragerii (opțional)</span>
			<select name="return_reason">
				<option value=""><?php esc_html_e( 'Fără motiv declarat', 'schrack-woocommerce-sync' ); ?></option>
				<?php foreach ( $this->return_reasons() as $value => $label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Renders an input field using account styles.
	 */
	private function input_field( string $name, string $label, string $type, bool $required, string $autocomplete, string $placeholder = '', string $value = '' ): string {
		return sprintf(
			'<label class="schrack-account__field"><span>%1$s%2$s</span><input type="%3$s" name="%4$s" value="%5$s" autocomplete="%6$s" placeholder="%7$s"%8$s></label>',
			esc_html( $label ),
			$required ? ' *' : '',
			esc_attr( $type ),
			esc_attr( $name ),
			esc_attr( $value ),
			esc_attr( $autocomplete ),
			esc_attr( $placeholder ),
			$required ? ' required' : ''
		);
	}

	/**
	 * Renders a textarea field using account styles.
	 */
	private function textarea_field( string $name, string $label, bool $required, string $placeholder ): string {
		return sprintf(
			'<label class="schrack-account__field schrack-account__field--wide"><span>%1$s%2$s</span><textarea name="%3$s" rows="4" maxlength="2000" placeholder="%4$s"%5$s></textarea></label>',
			esc_html( $label ),
			$required ? ' *' : '',
			esc_attr( $name ),
			esc_attr( $placeholder ),
			$required ? ' required' : ''
		);
	}

	/**
	 * Returns a translated request status.
	 */
	private function request_status_label( string $status ): string {
		return match ( sanitize_key( $status ) ) {
			'approved'  => __( 'Retur aprobat', 'schrack-woocommerce-sync' ),
			'rejected'  => __( 'Retur respins', 'schrack-woocommerce-sync' ),
			'received'  => __( 'Produse receptionate', 'schrack-woocommerce-sync' ),
			'refunded'  => __( 'Suma rambursata', 'schrack-woocommerce-sync' ),
			default     => __( 'Retur solicitat', 'schrack-woocommerce-sync' ),
		};
	}

	/**
	 * Formats a stored GMT timestamp in the site's timezone.
	 */
	private function format_gmt_date( string $value, bool $date_only = false ): string {
		if ( '' === $value ) {
			return '-';
		}

		$local = get_date_from_gmt( $value, $date_only ? 'Y-m-d' : get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );

		return '' !== $local ? $local : $value;
	}

	/**
	 * Reads sanitized single-line POST text.
	 */
	private function posted_text( string $key ): string {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : '';
	}

	/**
	 * Reads sanitized multiline POST text.
	 */
	private function posted_textarea( string $key ): string {
		$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST[ $key ] ) ) : '';

		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 2000 ) : substr( $value, 0, 2000 );
	}

	/**
	 * Reads a safe redirect URL from POST.
	 */
	private function posted_url( string $key, string $fallback ): string {
		$value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? esc_url_raw( wp_unslash( (string) $_POST[ $key ] ) ) : '';

		return '' !== $value ? wp_validate_redirect( $value, $fallback ) : $fallback;
	}

	/**
	 * Returns the current URL without an old return notice.
	 */
	private function current_url(): string {
		$scheme      = is_ssl() ? 'https://' : 'http://';
		$host        = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_HOST'] ) ) : '';
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : '/';
		$url         = esc_url_raw( $scheme . $host . $request_uri );

		return remove_query_arg( self::NOTICE_QUERY_ARG, $url );
	}

	/**
	 * Returns the configured account URL.
	 */
	private function account_url(): string {
		$url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : '';

		return is_string( $url ) && '' !== $url ? $url : home_url( '/' );
	}
}
