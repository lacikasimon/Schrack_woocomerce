<?php
/**
 * Run via wp eval-file in a disposable local WP/WooCommerce instance only.
 * Creates synthetic orders and pages. All mail is intercepted.
 */
if ( 'http://127.0.0.1:18761' !== get_option( 'home' ) || 'local' !== wp_get_environment_type()
	|| ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
	throw new RuntimeException( 'Disposable store only.' );
}
foreach ( array( 'schrack_enabled', 'telesystem_enabled', 'automatic_sync_enabled' ) as $flag ) {
	if ( 'no' !== ( get_option( 'schrack_wc_sync_settings' )[ $flag ] ?? '' ) ) { throw new RuntimeException( 'Disable all suppliers.' ); }
}
$count = 0;
$check = static function ( $ok, $label ) use ( &$count ) {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$count;
};
$mail = array();
$deliver = true;
add_filter( 'pre_wp_mail', static function ( $result, $args ) use ( &$mail, &$deliver ) {
	$mail[] = $args;
	return $deliver;
}, 100, 2 );

foreach ( array( 'terms-conditions', 'terms-and-conditions', 'privacy', 'contact-2', 'refund-and-returns-policy' ) as $slug ) {
	if ( ! get_page_by_path( $slug ) ) {
		wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => $slug, 'post_title' => $slug, 'post_content' => 'stale template' ) );
	}
}
update_option( 'wp_page_for_privacy_policy', 99999 );
update_option( 'woocommerce_terms_page_id', get_page_by_path( 'terms-and-conditions' )->ID );
$check( wc_terms_and_conditions_page_id() === get_page_by_path( 'terms-conditions' )->ID, 'Wrong terms page' );
$check( wc_privacy_policy_page_id() === get_page_by_path( 'privacy' )->ID, 'Wrong privacy page' );
ob_start();
wc_get_template( 'checkout/terms.php' );
$checkout = ob_get_clean();
foreach ( array( 'name="terms"', '/terms-conditions/', '/privacy/', '#retragere', '#anulare', '#livrare', '7–10', 'RON' ) as $token ) {
	$check( str_contains( $checkout, $token ), 'Checkout missing ' . $token );
}
$check( ! str_contains( $checkout, 'stale template' ) && ! str_contains( $checkout, '/terms-and-conditions/' ), 'Checkout shows old template' );
$footer = ( new Schrack_Footer_Renderer() )->render( array( 'address_two' => 'Baritiu 88' ) );
foreach ( array( 'office@syshub.ro', 'Barițiu 86', '#retragere', 'NETOPIA', 'SAL ANPC', 'href="https://reclamatiisal.anpc.ro/"' ) as $token ) {
	$check( str_contains( $footer, $token ), 'Footer missing ' . $token );
}
$check( ! str_contains( $footer, 'Baritiu 88' ), 'Obsolete Elementor address' );
$check( ! str_contains( $footer, 'anpc-sol-' ) && ! str_contains( $footer, 'ce-este-sal' ), 'Retired dispute links' );
$product = new WC_Product_Simple();
$product->set_slug( 'servicii-de-montaj-baterie-pentru-sistemul-fotovoltaic' );
$check( str_contains( $product->get_short_description(), 'manopera' ), 'Service scope missing' );
$product->set_short_description( 'Manual' );
$check( 'Manual' === $product->get_short_description(), 'Manual product copy lost' );
$product->set_regular_price( '305.10' );
$product->set_name( 'Test lamp' );
$product->save();
WC()->customer->set_billing_country( 'RO' );
WC()->customer->set_shipping_country( 'RO' );
WC()->cart->empty_cart();
WC()->cart->add_to_cart( $product->get_id() );
WC()->cart->calculate_totals();
$gateways = WC()->payment_gateways()->get_available_payment_gateways();
$check( ( $gateways['cod'] ?? null ) instanceof WC_Gateway_COD, 'Native cash on delivery unavailable for a physical product' );
$check( 'Ramburs – plată la livrare' === $gateways['cod']->get_title(), 'Wrong checkout title for cash on delivery' );
$header = ( new Schrack_Header_Renderer() )->cart_total_fragment();
$check( str_contains( apply_filters( 'woocommerce_order_button_text', 'Trimite comanda' ), 'obligație de plată' ), 'Order button text' );
// wp_kses_post normalizes numeric currency entities (e.g. &#36; becomes &#036;).
$visible = static fn( $html ) => html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
$check( $visible( $header ) === $visible( WC()->cart->get_total() ), 'Header differs from checkout' );
$manager = new Schrack_Return_Manager();
$form = $manager->render_guest_form( home_url() );
$check( str_contains( $form, 'Confirmați retragerea' ) && str_contains( $form, 'name="declarant"' )
	&& ! str_contains( $form, 'name="return_reason" required' ), 'Invalid guest form' );
$order = wc_create_order();
$order->set_billing_email( 'customer@example.invalid' );
$order->set_customer_id( 1 );
$line = $order->add_product( $product, 2 );
$order->set_date_created( time() - 70 * DAY_IN_SECONDS );
$order->set_status( 'completed' );
$order->set_date_completed( time() - 30 * DAY_IN_SECONDS );
$order->save();
$check( $manager->get_eligibility( $order )['eligible'] && '' === $manager->get_eligibility( $order )['deadline'], 'Creation or completion used instead of delivery' );
$instant = new DateTimeImmutable( '2026-03-20 23:45:00', wp_timezone() );
add_filter( 'schrack_wc_return_reference_timestamp', static fn() => $instant->getTimestamp() );
$check( $manager->get_eligibility( $order )['deadline'] === wp_date( get_option( 'date_format' ), $instant->modify( '+14 days' )->getTimestamp() ), 'Calendar deadline across DST' );
$mail = array();
$_SERVER['REMOTE_ADDR'] = '2001:db8::' . dechex( $order->get_id() );
wp_set_current_user( 0 );
add_filter( 'wp_doing_ajax', '__return_true' );
class Store_Ajax_End extends Exception {}
add_filter( 'wp_die_ajax_handler', static fn() => static function () { throw new Store_Ajax_End(); } );
$submit = static function ( array $data, string $method = 'handle_submission' ) use ( $manager ) {
	$_POST = $_REQUEST = wp_slash( $data );
	ob_start();
	try { $manager->$method(); } catch ( Store_Ajax_End $stop ) {}
	return json_decode( ob_get_clean(), true, 512, JSON_THROW_ON_ERROR );
};
$base = array(
	'return_mode' => 'guest', 'return_terms' => 'yes', 'declarant' => 'Client Test',
	'schrack_return_nonce' => wp_create_nonce( Schrack_Return_Manager::NONCE_ACTION ),
	'order_number' => (string) $order->get_id(), 'billing_email' => 'customer@example.invalid',
);
$check( ! $submit( array_merge( $base, array( 'schrack_return_nonce' => 'bad' ) ) )['success'], 'Invalid nonce' );
$check( ! $submit( array_merge( $base, array( 'billing_email' => 'other@example.invalid' ) ) )['success'], 'Guest identity' );
$check( ! $submit( array_merge( $base, array( 'return_terms' => '' ) ) )['success'], 'Unconfirmed withdrawal' );
$check( ! $submit( array_merge( $base, array( 'declarant' => '' ) ) )['success'], 'Missing declarant' );
$check( ! $mail && ! $manager->latest_request( wc_get_order( $order->get_id() ) ), 'Invalid submission persisted' );
$response = $submit( $base );
$check( $response['success'], 'Guest acceptance: ' . $response['data'] );
$request = $manager->latest_request( wc_get_order( $order->get_id() ) );
$check( count( $mail ) === 2 && $mail[0]['to'] === $base['billing_email'] && $mail[1]['to'] === 'office@syshub.ro', 'Wrong receipt recipients' );
foreach ( array( 'Client Test', 'Întreaga comandă', 'mă retrag', '#' . $order->get_order_number(), $request['id'], wp_date( 'd.m.Y H:i:s P', strtotime( $request['created_at'] . ' UTC' ) ) ) as $token ) {
	$check( str_contains( $mail[0]['message'], $token ), 'Receipt missing ' . $token );
}
$check( $submit( $base )['success'] && count( $mail ) === 2, 'Double submit' );
$account = array_merge( $base, array( 'return_mode' => 'account', 'order_id' => (string) $order->get_id(), 'return_items' => array( $line => '1' ) ) );
$check( ! $submit( $account )['success'], 'Account login required' );
wp_set_current_user( 1 );
$account['schrack_return_nonce'] = wp_create_nonce( Schrack_Return_Manager::NONCE_ACTION );
$check( ! $submit( array_merge( $account, array( 'return_items' => array( $line => '3' ) ) ) )['success'], 'Excess quantity' );
$deliver = false;
$result = $submit( $account );
$check( $result['success'] && str_contains( $result['data'], 'eșuat' ), 'Mail failure must not undo the declaration ' . $result['data'] );
$order = wc_get_order( $order->get_id() );
$partial = $manager->latest_request( $order );
$check( count( $order->get_meta( '_schrack_return_requests' ) ) === 2 && str_contains( $partial['receipt'], '1 × Test lamp' ), 'Partial withdrawal' );
$deliver = true;
$retry = array( 'order_id' => (string) $order->get_id(), 'receipt_id' => $partial['id'], 'receipt_nonce' => wp_create_nonce( 'schrack_resend_' . $order->get_id() . '_' . $partial['id'] ) );
$check( $submit( $retry, 'resend_receipt' )['success'] && end( $mail )['message'] === $partial['receipt'], 'Manual resend of original declaration' );
$check( $submit( $retry, 'resend_receipt' )['success'] && count( $mail ) === 5, 'Resend once' );
$policies = new Schrack_Store_Policies();
$settings = Schrack_Store_Policies::details();
$save = static function ( $data ) use ( $policies ) {
	$_POST = wp_slash( $data );
	ob_start();
	try { $policies->save(); } catch ( Store_Ajax_End $stop ) {}
	return json_decode( ob_get_clean(), true );
};
$check( ! $save( array_merge( $settings, array( 'store_nonce' => 'bad', 'street' => 'Invalid' ) ) ) && $settings === Schrack_Store_Policies::details(), 'Admin nonce required' );
$settings['store_nonce'] = wp_create_nonce( 'schrack_store_details' );
$check( ! $save( array_merge( $settings, array( 'email' => 'invalid' ) ) )['success'], 'Invalid public address' );
$check( $save( array_merge( $settings, array( 'street' => 'Str. Test 42' ) ) )['success'] && 'Str. Test 42' === Schrack_Store_Policies::details()['street'], 'Store settings update' );
$check( $save( $settings )['success'], 'Restore defaults' );
wp_set_current_user( 0 );
$check( ! $save( array_merge( $settings, array( 'street' => 'Invalid', 'store_nonce' => wp_create_nonce( 'schrack_store_details' ) ) ) ) && Schrack_Store_Policies::details()['street'] === $settings['street'], 'Guest settings rejected' );
remove_filter( 'wp_doing_ajax', '__return_true' );
foreach ( array( 'privacy' => 'GDPR', 'terms-conditions' => 'facturare', 'contact-2' => 'GENE SYS SECURITY SRL', 'refund-and-returns-policy' => 'retragere' ) as $slug => $word ) {
	$id = get_page_by_path( $slug )->ID;
	query_posts( array( 'page_id' => $id ) );
	$check( str_ends_with( $policies->template( 'original.php' ), '/store-info.php' ) && str_contains( get_the_excerpt( $id ), $word ), 'Public preview missing for ' . $slug );
	$check( get_post( $id )->post_content === 'stale template' && get_the_title( $product->get_id() ) === 'Test lamp', 'Preview changed stored content or product title' );
	wp_reset_query();
}
$account_id = wc_get_page_id( 'myaccount' );
$check( $account_id > 0, 'Install the WooCommerce My Account page on the test site' );
query_posts( array( 'page_id' => $account_id ) );
$check( 'original.php' === $policies->template( 'original.php' ) && str_contains( get_the_excerpt( $account_id ), 'SysHUB' ), 'Keep native account page with shop excerpt' );
$banner = '<div data-id="fb436e1"><h2>Găsiți piese pentru mașina dvs.</h2></div><form id="login"></form>';
$clean = apply_filters( 'elementor/frontend/the_content', $banner );
$check( ! str_contains( $clean, 'piese pentru' ) && str_contains( $clean, '<form id="login"></form>' ), 'Cached Elementor banner and form' );
$other = str_replace( 'fb436e1', 'unrelated', $banner );
$check( apply_filters( 'elementor/frontend/the_content', $other ) === $other, 'Other Elementor containers must stay intact' );
wp_reset_query();
echo "Store policies: $count checks passed.\n";
