<?php
/** Run: php tests/checkout-identity.php — no WordPress or database required. */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['hooks'] = array();
function add_filter( $hook, $callback, $priority = 10, $arguments = 1 ) { $GLOBALS['hooks'][ $hook ] = array( $callback, $priority, $arguments ); }
function add_action( $hook, $callback, $priority = 10, $arguments = 1 ) { $GLOBALS['hooks'][ $hook ] = array( $callback, $priority, $arguments ); }
function __( $text, $domain ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function sanitize_text_field( $text ) { return trim( strip_tags( $text ) ); }
class WP_Error {
	public array $errors = array();
	public function add( $code, $message ) { $this->errors[ $code ] = $message; }
}
class WC_Order {
	public array $meta = array();
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
	public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
}
require __DIR__ . '/../includes/class-schrack-checkout-identity.php';
function expect_identity( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }

$identity = new Schrack_Checkout_Identity();
$identity->init();
expect_identity( isset( $GLOBALS['hooks']['woocommerce_checkout_fields'], $GLOBALS['hooks']['woocommerce_after_checkout_validation'], $GLOBALS['hooks']['woocommerce_checkout_create_order'], $GLOBALS['hooks']['woocommerce_admin_order_data_after_billing_address'] ), 'checkout and order-admin hooks registered' );
$fields = $identity->fields( array( 'billing' => array( 'billing_company' => array( 'required' => false ) ) ) );
expect_identity( false === $fields['billing']['schrack_billing_cnp']['required'] && false === $fields['billing']['billing_vat_number']['required'], 'both identifiers optional' );
expect_identity( isset( $fields['billing']['billing_company'] ), 'existing billing fields preserved' );
$errors = new WP_Error();
$identity->validate( array( 'schrack_billing_cnp' => '', 'billing_vat_number' => '' ), $errors );
expect_identity( array() === $errors->errors, 'empty identifiers accepted' );
$identity->validate( array( 'schrack_billing_cnp' => '123', 'billing_vat_number' => '' ), $errors );
expect_identity( isset( $errors->errors['schrack_billing_cnp_invalid'] ), 'invalid CNP rejected' );
$errors = new WP_Error();
$identity->validate( array( 'schrack_billing_cnp' => '1234567890123', 'billing_vat_number' => 'RO12345678' ), $errors );
expect_identity( array() === $errors->errors, 'personal and company identifiers accepted' );
$identity->validate( array( 'schrack_billing_cnp' => array( '1234567890123' ), 'billing_vat_number' => array( 'RO12345678' ) ), $errors );
expect_identity( isset( $errors->errors['schrack_billing_cnp_invalid'], $errors->errors['billing_vat_number_invalid'] ), 'array input rejected without PHP warnings' );
$order = new WC_Order();
$identity->save_order( $order, array( 'schrack_billing_cnp' => '1234567890123', 'billing_vat_number' => '' ) );
expect_identity( array( '_billing_cnp' => '1234567890123' ) === $order->meta, 'personal checkout saves only CNP' );
$identity->save_order( $order, array( 'schrack_billing_cnp' => '', 'billing_vat_number' => 'RO12345678' ) );
expect_identity( array( '_billing_vat_number' => 'RO12345678' ) === $order->meta, 'company checkout saves only CUI' );
$identity->save_order( $order, array( 'schrack_billing_cnp' => '1234567890123', 'billing_vat_number' => ' RO12345678 ' ) );
expect_identity( '1234567890123' === $order->meta['_billing_cnp'] && 'RO12345678' === $order->meta['_billing_vat_number'] && 2 === count( $order->meta ), 'both identifiers saved to order metadata' );
ob_start();
$identity->show_order_identifiers( $order );
$admin_html = ob_get_clean();
expect_identity( str_contains( $admin_html, '1234567890123' ) && str_contains( $admin_html, 'RO12345678' ), 'identifiers shown on order admin screen' );
$order->update_meta_data( '_billing_vat_number', '<script>bad</script>' );
ob_start();
$identity->show_order_identifiers( $order );
$escaped_html = ob_get_clean();
expect_identity( ! str_contains( $escaped_html, '<script>' ) && str_contains( $escaped_html, '&lt;script&gt;' ), 'order admin escapes identifier values' );
$identity->save_order( $order, array( 'schrack_billing_cnp' => '', 'billing_vat_number' => '' ) );
expect_identity( array() === $order->meta, 'blank identifiers clear order metadata' );
echo "OK: checkout identity fields, validation and order metadata\n";
