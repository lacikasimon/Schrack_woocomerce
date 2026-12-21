<?php
/**
 * Only for a disposable database, with WooCommerce and this plugin active.
 * Disable supplier sync, external HTTP and WP-Cron. Use local admin and wp eval-file.
 * Run with a fresh site for the integration test. Pass "seed" for UI testing only.
 */
defined( 'ABSPATH' ) || exit;
$settings = new Schrack_Settings();
if ( 'http://127.0.0.1:18957' !== get_option( 'home' ) || get_option( 'home' ) !== get_option( 'siteurl' )
	|| 'local' !== wp_get_environment_type() || ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON
	|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || ! current_user_can( 'manage_woocommerce' )
	|| 'no' !== $settings->get( 'automatic_sync_enabled' ) || 'no' !== $settings->get( 'schrack_enabled' )
	|| 'no' !== $settings->get( 'telesystem_enabled' ) || $settings->get( 'webshop_password' ) || get_option( 'schrack_edoc_connection' ) ) {
	throw new RuntimeException( 'Fresh local WooCommerce test site with suppliers disabled required.' );
}
global $wpdb;
function review_check( $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

update_option( 'woocommerce_currency', 'RON' );
update_option( Schrack_Settings::OPTION_NAME, array_merge( get_option( Schrack_Settings::OPTION_NAME ), array( 'default_markup' => 50, 'vat_rate' => 21 ) ) );
update_option( Schrack_Settings::MARKUPS_OPTION_NAME, array() );
$settings = new Schrack_Settings();
$mapper   = new Schrack_Product_Mapper( $settings, new Schrack_Logger( $settings ) );
$seed = static function ( string $sku, array $meta = array(), int $qty = 1, string $raw = '6339' ): int {
	$product = new WC_Product_Simple();
	$product->set_sku( $sku );
	$product->set_name( 'Test ' . $sku );
	$product->set_status( 'publish' );
	$price = Schrack_Manual_Price::format_price( (float) $raw * 1.5 * 1.21 );
	$product->set_regular_price( $price );
	$product->set_price( $price );
	$feed = array(
		array( 'label' => 'Produs', 'value' => $sku ),
		array( 'label' => 'Pretunitar', 'value' => '100' ),
		array( 'label' => 'Vpe', 'value' => (string) $qty ),
	);
	foreach ( $meta + array(
		'_schrack_item_number' => $sku, '_schrack_unit' => 'm.',
		'_schrack_automatic_price' => $price, '_schrack_purchase_price' => $raw,
		'_schrack_purchase_price_raw' => $raw, '_schrack_raw_feed_data' => wp_json_encode( $feed ),
		'_schrack_last_price_sync' => '2026-09-10 06:00:16',
	) as $key => $value ) {
		$product->update_meta_data( $key, $value );
	}
	return $product->save();
};
$prefix   = wp_generate_password( 6, false ) . '-';
$catalog  = new Schrack_Catalog_Importer( $settings, new Schrack_Logger( $settings ) );
$rows     = $catalog->parse_catalog_response( "Produs;Text produs;Preț unitar;VPE;Unitate de măsură\n{$prefix}CSV;Cablu de test;100;1;m.", 'CSV' );
review_check( '100' === $rows[0]['price_unit'] && '1' === $rows[0]['package_quantity'], 'Romanian CSV header and independent packaging' );
$fingerprint = $mapper->catalog_fingerprint( $rows[0], array( 'source' => 'schrack' ) );
$created     = $mapper->upsert_product_if_changed( $rows[0], $fingerprint );
$csv_id      = $created['product_id'];
review_check( '100' === get_post_meta( $csv_id, '_schrack_price_unit', true ), 'Newly imported price basis' );
delete_post_meta( $csv_id, '_schrack_price_unit' );
$unchanged = $mapper->upsert_product_if_changed( $rows[0], $fingerprint );
review_check( 'unchanged' === $unchanged['status'] && '100' === get_post_meta( $csv_id, '_schrack_price_unit', true ), 'Unchanged catalogue repairs missing metadata' );
delete_post_meta( $csv_id, '_schrack_price_unit' );
$mapper->upsert( array( 'sku' => $prefix . 'CSV', 'name' => 'Sparse' ) );
review_check( '100' === get_post_meta( $csv_id, '_schrack_price_unit', true ), 'Sparse import preserves legacy basis' );
$mapper->update_price_fast( $csv_id, 200 );
$one      = $seed( $prefix . 'XC070247JZ' );
$two      = $seed( $prefix . 'X070217JZF', array( '_schrack_catalog_source' => 'schrack' ), 100, '4754' );
$manual   = $seed( $prefix . 'MANUAL', array( '_schrack_manual_price' => '200', '_schrack_manual_price_status' => 'active' ) );
$conflict = $seed( $prefix . 'CONFLICT', array( '_schrack_price_unit' => '1' ) );
$missing  = $seed( $prefix . 'MISSING', array( '_schrack_purchase_price_raw' => '' ) );
$other    = $seed( $prefix . 'ERP', array( '_schrack_catalog_source' => 'edoc' ) );
$ts       = $seed( 'TS-' . $prefix . 'OTHER', array( '_schrack_catalog_source' => 'telesystem' ) );
$changed  = $seed( $prefix . 'CHANGED' );
$correct  = $seed( $prefix . 'OK' );
$fast     = $seed( $prefix . 'FAST' );
$promo    = $seed( $prefix . 'PROMO' );
update_post_meta( $promo, '_sale_price', '29.99' );
$piece    = $seed( $prefix . 'PIECE', array( '_schrack_unit' => 'buc.', '_schrack_price_unit' => 100 ), 5, '200' );
if ( 'seed' === ( $args[0] ?? '' ) ) {
	for ( $i = 0; $i < 45; ++$i ) {
		$seed( $prefix . 'ITEM-' . $i );
	}
	echo "UI fixture $prefix\n";
	return;
}
$mapper->update_price( $correct, 6339 );
$mapper->update_price( $correct, 6339 );
$mapper->update_price_fast( $fast, 6339 );
$mapper->update_price_fast( $fast, 6339 );
$mapper->update_price_fast( $conflict, 10 );
review_check( '6339' === get_post_meta( $conflict, '_schrack_purchase_price_raw', true ), 'Conflicts cannot alter prices during sync' );
foreach ( array( $correct, $fast ) as $id ) {
	review_check( 63.39 === (float) get_post_meta( $id, '_schrack_purchase_price', true ), 'Exactly one conversion' );
	review_check( 100 === (int) get_post_meta( $id, '_schrack_price_unit', true ), 'Metadata recovered' );
	review_check( 115.05 === (float) wc_get_product( $id )->get_price( 'edit' ), 'Final price after markup and VAT' );
}
$before = get_post_meta( $one );
$review = new Schrack_Price_Review( $settings );
$view = $review->request( array() );
$user = get_current_user_id();
wp_set_current_user( 0 );
$forbidden = false;
try { $review->request( array( 'operation' => 'preview' ) ); } catch ( RuntimeException $error ) { $forbidden = true; }
wp_set_current_user( $user );
review_check( $forbidden, 'Unauthorized request rejected' );
$run = static function ( string $op, array $params = array() ) use ( &$view, $review ): void {
	$view = $review->request( $params + array( 'operation' => $op, 'job' => $view['state']['id'], 'revision' => $view['state']['revision'] ) );
};
$finish = static function () use ( &$view, $run ): void {
	for ( $i = 0; $i < 100 && in_array( $view['state']['phase'], array( 'scan', 'apply' ), true ); ++$i ) {
		$run( 'step' );
	}
};
$run( 'preview' );
$finish();
review_check( 'ready' === $view['state']['phase'] && $before === get_post_meta( $one ), 'Read-only preview' );
review_check( null === $review->plan( $other ) && null === $review->plan( $ts ) && null === $review->plan( $correct ), 'Unrelated and correct products' );
review_check( 'protected' === $review->plan( $manual )['status'] && 'protected' === $review->plan( $promo )['status'], 'Manual and sale prices' );
review_check( 'review' === $review->plan( $conflict )['status'] && 'review' === $review->plan( $missing )['status'], 'Uncertain data' );
review_check( '115.05' === $review->plan( $one )['new'] && '86.29' === $review->plan( $two )['new'], 'Preview includes markup once' );
foreach ( array( array( 'job' => 'other', 'confirm' => 'yes' ), array( 'revision' => -1, 'confirm' => 'yes' ), array() ) as $params ) {
	$blocked = false;
	try { $run( 'apply', $params ); } catch ( RuntimeException $error ) { $blocked = true; }
	review_check( $blocked, 'Stale or unconfirmed operation must fail' );
}
$run( 'one', array( 'confirm' => 'yes', 'product' => $one, 'new' => '0.01' ) );
review_check( 115.05 === (float) wc_get_product( $one )->get_price( 'edit' ) && 8628.51 === (float) wc_get_product( $two )->get_price( 'edit' ), 'Single repair is scoped and ignores client price' );
update_post_meta( $changed, '_schrack_manual_price', '12.30' );
$run( 'apply', array( 'confirm' => 'yes' ) );
$finish();
review_check( 'done' === $view['state']['phase'] && $view['counts']['changed'] >= 1 && ! $view['counts']['failed'], 'Completion and stale-row skip' );
foreach ( array( $one => 115.05, $two => 86.29, $piece => 3.63 ) as $id => $price ) {
	$lookup = $wpdb->get_var( $wpdb->prepare( "SELECT min_price FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id=%d", $id ) );
	review_check( (float) $lookup === $price && (float) wc_get_product( $id )->get_regular_price( 'edit' ) === $price, 'WooCommerce price and lookup' );
	review_check( '2026-09-10 06:00:16' === get_post_meta( $id, '_schrack_last_price_sync', true ), 'Original sync date' );
}
review_check( '6339' === get_post_meta( $one, '_schrack_purchase_price_raw', true ) && '12.30' === get_post_meta( $changed, '_schrack_manual_price', true ), 'Source and intervening manual price retained' );
// A future full or sparse import must not undo the repair. A matching basis
// must still allow genuine changes to the underlying supplier quote.
$refresh = array( 'sku' => $prefix . 'XC070247JZ', 'name' => 'Updated cable' );
$mapper->upsert( $refresh );
$mapper->update_price_fast( $one, 6339 );
review_check( '100' === get_post_meta( $one, '_schrack_price_unit', true ) && 115.05 === (float) get_post_meta( $one, '_price', true ), 'Sparse refresh must not reset corrected price' );
foreach ( array( '1', '0', '1000' ) as $bad ) {
	$mapper->upsert( $refresh + array( 'price_unit' => $bad ) );
	$mapper->update_price_fast( $one, 7000 );
	$mapper->update_price( $one, 7000 );
	review_check( '100' === get_post_meta( $one, '_schrack_price_unit', true ) && '6339' === get_post_meta( $one, '_schrack_purchase_price_raw', true ), 'Changed unit cannot overwrite the last quote' );
	review_check( 115.05 === (float) get_post_meta( $one, '_price', true ) && 'review' === $review->plan( $one )['status'], 'Changed unit must hold re-pricing for review' );
}
$mapper->upsert( $refresh + array( 'price_unit' => '100,00', 'package_quantity' => '500' ) );
$mapper->update_price( $one, 7000 );
review_check( 127.05 === (float) get_post_meta( $one, '_price', true ) && 70.0 === (float) get_post_meta( $one, '_schrack_purchase_price', true ), 'A real supplier change must still update per-unit prices' );
$mapper->update_price_fast( $one, 7000 );
review_check( 127.05 === (float) get_post_meta( $one, '_price', true ), 'Fast sync must not re-divide the normalized price' );
foreach ( array( '', '1' ) as $reset ) {
	update_post_meta( $one, '_schrack_price_unit', $reset );
	$mapper->update_price_fast( $one, 9000 );
	review_check( 127.05 === (float) get_post_meta( $one, '_price', true ) && 'review' === $review->plan( $one )['status'], 'A lost or reset unit must not revert normalized prices' );
}
$mapper->upsert( $refresh + array( 'price_unit' => '100' ) );
$run( 'preview' );
$finish();
review_check( 0 === $view['counts']['pending'], 'Second preview is idempotent' );
echo "Price review integration checks passed.\n";
