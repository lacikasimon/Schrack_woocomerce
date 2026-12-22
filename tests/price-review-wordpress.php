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
$cable    = $seed( 'XC150512--', array(), 1, '1000000' );
$unknown  = $seed( 'HSEKU423H1', array( '_schrack_raw_feed_data' => '[]' ) );
$suspect  = $seed( 'HSKF423HB1', array( '_schrack_raw_feed_data' => '[]', '_schrack_price_unit' => 1 ) );
$no_unit  = $seed( $prefix . 'NO-UNIT', array( '_schrack_raw_feed_data' => '[]' ) );
$locked   = $seed( 'XC020304--', array( '_schrack_manual_price' => '20', '_schrack_manual_price_status' => 'active' ) );
$on_sale  = $seed( 'XC01140103' );
$legacy   = $seed( 'X020302--D' );
update_post_meta( $on_sale, '_sale_price', '29.99' );
$held = array( $cable, $unknown, $suspect, $no_unit, $locked, $on_sale );
$prices = static function ( int $id ): array {
	return array_intersect_key( get_post_meta( $id ), array_flip( array(
		'_regular_price', '_price', '_sale_price', '_schrack_purchase_price', '_schrack_purchase_price_raw',
		'_schrack_last_price_sync', '_schrack_manual_price', '_schrack_manual_price_status', '_schrack_automatic_price',
	) ) );
};
foreach ( $held as $id ) {
	$before_sync[ $id ] = $prices( $id );
	$mapper->update_price( $id, 1000000 );
	$mapper->update_price_fast( $id, 1200 );
	review_check( $prices( $id ) === $before_sync[ $id ] && 1200.0 === get_post_meta( $id, Schrack_Price_Approval::PENDING, true )['raw'], 'Only a proposal may change on either sync path' );
}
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
$automatic = static function ( int $after = 0, int $last = 0 ) use ( $review ): array {
	return $review->request( array(
		'operation' => 'export_automatic_exclusions', 'after' => $after, 'last' => $last,
		'search' => 'ignored-filter', 'page' => 999, 'filter' => 'fixed',
	) );
};
review_check( count( $automatic()['lines'] ) === count( $held ) + 2 && $view === $review->request( array() ), 'Automatic report before any preview includes legacy cable and conflicting basis' );
$user = get_current_user_id();
wp_set_current_user( 0 );
$forbidden = false;
try { $review->request( array( 'operation' => 'preview' ) ); } catch ( RuntimeException $error ) { $forbidden = true; }
$denied = false;
try { $automatic(); } catch ( RuntimeException $error ) { $denied = true; }
wp_set_current_user( $user );
review_check( $forbidden && $denied, 'Unauthorized preview and automatic report rejected' );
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
review_check( count( $held ) + 1 === $view['counts']['blocked'], 'Held products have a separate queue' );
foreach ( $held as $id ) {
	review_check( $prices( $id ) === $before_sync[ $id ], 'Bulk repair must not change a held price' );
}
$action = static function ( string $op, int $id, array $params = array() ) use ( &$view, $review ): array {
	return $review->request( $params + array( 'operation' => $op, 'job' => $view['state']['id'], 'revision' => $view['state']['revision'], 'product' => $id ) );
};
$reject = static function ( string $op, int $id, array $params = array() ) use ( $action ): void {
	try {
		$action( $op, $id, $params );
	} catch ( RuntimeException $error ) {
		return;
	}
	throw new RuntimeException( 'Unsafe approval accepted for ' . $id );
};
$reject( 'inspect', $locked );
$reject( 'inspect', $on_sale );
$reject( 'inspect', $one );
$old_offer = $action( 'inspect', $legacy )['offer'];
review_check( '115.05' === $old_offer['new'] && '6339' === get_post_meta( $legacy, '_schrack_purchase_price', true ), 'Known cable protected before first sync' );
$view = $action( 'approve', $legacy, array( 'ticket' => $old_offer['ticket'], 'confirm' => 'yes' ) );
review_check( '2026-09-10 06:00:16' === get_post_meta( $legacy, '_schrack_last_price_sync', true ), 'Approving saved offer does not fabricate a new sync' );
$mapper->upsert( array( 'sku' => 'X020302--D', 'name' => 'Updated', 'price_unit' => '100' ) );
$mapper->update_price_fast( $legacy, 1000000 );
review_check( 115.05 === (float) get_post_meta( $legacy, '_price', true ) && 'blocked' === $review->plan( $legacy )['status'], 'Catalogue refresh cannot remove approval requirement' );
$mapper->update_price( $legacy, 0 );
review_check( false === $review->plan( $legacy )['can_sign'], 'Empty quote invalidates previous offer' );
foreach ( array( '', '0', '-1', '1e2', '1.1', '100 m', array( 1 ) ) as $bad ) {
	$reject( 'inspect', $unknown, array( 'unit' => $bad ) );
}
$offer = $action( 'inspect', $unknown, array( 'unit' => '100' ) )['offer'];
review_check( '21.78' === $offer['new'] && $prices( $unknown ) === $before_sync[ $unknown ], 'Server preview only' );
$confirm = array( 'unit' => '100', 'ticket' => $offer['ticket'], 'confirm' => 'yes' );
$reject( 'approve', $unknown, array( 'unit' => '1' ) + $confirm );
$reject( 'approve', $unknown, array( 'confirm' => 'no' ) + $confirm );
$reject( 'approve', $cable, $confirm );
$view = $action( 'approve', $unknown, array( 'new' => '0.01', 'raw' => '0.01' ) + $confirm );
review_check( 21.78 === (float) wc_get_product( $unknown )->get_price( 'edit' ) && 12.0 === (float) get_post_meta( $unknown, '_schrack_purchase_price', true ), 'Approval uses server quote and verified quantity' );
review_check( 100 === (int) get_post_meta( $unknown, '_schrack_price_unit', true ) && $user === get_post_meta( $unknown, Schrack_Price_Approval::APPROVED, true )['user'], 'Quantity and approving manager persisted' );
$reject( 'approve', $unknown, $confirm );
$offer = $action( 'inspect', $cable, array( 'unit' => '1' ) )['offer'];
review_check( '21.78' === $offer['new'] && 100.0 === $offer['unit'], 'Cannot override known basis' );
$view = $action( 'approve', $cable, array( 'ticket' => $offer['ticket'], 'confirm' => 'yes', 'filter' => 'approved' ) );
review_check( 3 === count( $view['rows'] ) && 3 === $view['counts']['approved'], 'Individual approvals after bulk completion' );
$offer = $action( 'inspect', $suspect )['offer'];
$mapper->update_price_fast( $suspect, 2222 );
$reject( 'approve', $suspect, array( 'ticket' => $offer['ticket'], 'confirm' => 'yes' ) );
review_check( $prices( $suspect ) === $before_sync[ $suspect ], 'Changed quote is not approved' );
foreach ( array( $unknown, $cable ) as $id ) {
	$approved_prices = $prices( $id );
	$mapper->update_price_fast( $id, 1200 );
	review_check( 'approved' === $review->plan( $id )['status'], 'Same quote stays approved' );
	$mapper->update_price( $id, 1400 );
	review_check( 'blocked' === $review->plan( $id )['status'] && $prices( $id ) === $approved_prices, 'Future offers require another approval' );
}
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

// Exclusions work independently of the review results and the approval workflow.
$target = $seed( $prefix . 'PAUSE' );
wp_update_post( array( 'ID' => $target, 'post_title' => 'Cablu test suspendare' ) );
$list = static function ( string $term, string $only = 'no' ) use ( $review ): array {
	return $review->request( array( 'operation' => 'products', 'search' => $term, 'only' => $only ) )['rows'];
};
$set = static function ( int $id, string $op ) use ( $review ): array {
	$product = $review->request( array( 'operation' => 'product', 'product' => $id ) )['product'];
	return $review->request( array(
		'operation' => $op, 'product' => $id, 'ticket' => $product['ticket'], 'confirm' => 'yes',
	) )['product'];
};
review_check( $target === $list( 'test suspendare' )[0]['id'] && $correct === $list( $prefix . 'OK' )[0]['id'], 'Find by title or SKU even outside the preview' );
review_check( ! $list( $prefix . 'ERP' ) && ! $list( $prefix . 'OTHER' ) && ! $list( '%' ), 'Other suppliers and wildcard search' );
$run( 'preview' );
$finish();
review_check( 1 === $view['counts']['pending'], 'Eligible before exclusion' );
$ticket = $list( $prefix . 'PAUSE' )[0]['ticket'];
$reject( 'exclude', $target, array( 'ticket' => $ticket ) );
$reject( 'exclude', $other, array( 'ticket' => $ticket, 'confirm' => 'yes' ) );
$reject( 'exclude', $correct, array( 'ticket' => $ticket, 'confirm' => 'yes' ) );
$reject( 'exclude', $target, array( 'ticket' => 'bad', 'confirm' => 'yes' ) );
$initial = $prices( $target );
review_check( $set( $target, 'exclude' )['excluded'] && null === $review->plan( $target ), 'Manual exclusion prevents repairs' );
$reject( 'include', $target, array( 'ticket' => $ticket, 'confirm' => 'yes' ) );
review_check( array( $target ) === array_column( $list( '', 'yes' ), 'id' ), 'Independent list of excluded products' );
$mapper->upsert( array( 'sku' => $prefix . 'PAUSE', 'name' => 'Cablu test suspendare', 'price_unit' => '100' ) );
$mapper->update_price( $target, 2000 );
$mapper->update_price_fast( $target, 3000 );
review_check( $initial === $prices( $target ) && ! get_post_meta( $target, Schrack_Price_Approval::PENDING, true ), 'Import and both mapper paths preserve excluded prices without creating approval holds' );
$fake = new class() extends Schrack_Soap_Client {
	public array $asked = array();
	public int $exclude_during_request = 0;
	public function __construct() {}
	public function get_item_price( string $sku ): mixed {
		$this->asked[] = $sku;
		if ( $this->exclude_during_request ) {
			update_post_meta( $this->exclude_during_request, Schrack_Price_Exclusions::META, 'yes' );
		}
		return array( 'ItemId' => $sku, 'Price' => '1200' );
	}
	public function get_item_prices( array $skus ): mixed {
		$this->asked = array_merge( $this->asked, $skus );
		return array();
	}
};
$sync = new Schrack_Price_Sync( $settings, new Schrack_Logger( $settings ), $fake, $mapper );
review_check( null === $sync->sync_product( $target ) && ! $fake->asked, 'Single sync skips excluded product' );
$sync->sync_batch( 100 );
review_check( in_array( $prefix . 'OK', $fake->asked, true ) && ! in_array( $prefix . 'PAUSE', $fake->asked, true ), 'Batch skips excluded SKU only' );
review_check( isset( $mapper->schrack_skus_by_product_ids( array( $target ) )[ $target ] ), 'Stock batch still sees the SKU' );
$row = $set( $target, 'include' );
review_check( ! $row['excluded'] && ! $row['reason'] && ! $list( '', 'yes' ) && $initial === $prices( $target ), 'Opt-in does not immediately reprice' );
$reject( 'one', $target, array( 'confirm' => 'yes' ) );
$fake->exclude_during_request = $target;
review_check( null === $sync->sync_product( $target ) && $prices( $target ) === $initial, 'Discard response if excluded while fetching' );
$fake->exclude_during_request = 0;
$set( $target, 'include' );
$sync->sync_product( $target );
review_check( 21.78 === (float) wc_get_product( $target )->get_price( 'edit' ), 'Next sync reprices the included product' );
$old_quote = get_post_meta( $cable, Schrack_Price_Approval::PENDING, true );
$set( $cable, 'exclude' );
$mapper->update_price_fast( $cable, 2222 );
review_check( $set( $cable, 'include' )['reason'] && $old_quote === get_post_meta( $cable, Schrack_Price_Approval::PENDING, true ), 'Manual opt-in never clears built-in protection or replaces a pending quote' );
review_check( 'blocked' === $review->plan( $cable )['status'], 'Approval still required after opt-in' );

// Per-manager SKU lists never take product IDs, prices or eligibility from the browser.
$batch = $review->request( array( 'operation' => 'bulk_status' ) );
$bulk = static function ( string $op, array $params = array() ) use ( &$batch, $review ): void {
	$batch = $review->request( $params + array(
		'operation' => 'bulk_' . $op,
		'job'       => $batch['state']['id'],
		'revision'  => $batch['state']['revision'],
	) );
};
$bad_list = static function ( string $op, array $params = array() ) use ( $bulk ): void {
	try {
		$bulk( $op, $params );
	} catch ( RuntimeException $error ) {
		return;
	}
	throw new RuntimeException( 'Unsafe list operation accepted: ' . $op );
};
$bad_list( 'preview', array( 'mode' => 'exclude', 'codes' => " ,\n;" ) );
$bad_list( 'preview', array( 'mode' => 'delete', 'codes' => 'TEST' ) );
$bad_list( 'preview', array( 'mode' => 'exclude', 'codes' => str_repeat( "TEST\n", 10001 ) ) );
$first = $prefix . 'PAUSE';
$alias = $seed( $prefix . 'ALIAS', array( '_schrack_item_number' => '000007', '_schrack_price_unit' => 1, '_schrack_raw_feed_data' => '[]' ) );
$seed( $prefix . 'AMB1', array( '_schrack_item_number' => 'SHARED-CODE' ) );
$seed( $prefix . 'AMB2', array( '_schrack_item_number' => 'SHARED-CODE' ) );
$codes = "\xEF\xBB\xBF" . strtolower( $first ) . "\r\n $first ; 000007,{$prefix}ALIAS\tXC150512--\nSHARED-CODE\n{$prefix}ERP\n{$prefix}PAUS\n7";
$initial = $prices( $target );
$bulk( 'preview', array( 'mode' => 'exclude', 'codes' => $codes ) );
$bad_list( 'apply', array( 'mode' => 'exclude', 'confirm' => 'yes' ) );
$bulk( 'step' );
review_check( 'ready' === $batch['state']['phase'] && ! Schrack_Price_Exclusions::excluded( $target ), 'Preview cannot write product data' );
$bad_list( 'export', array( 'scope' => 'filtered' ) );
review_check( 3 === $batch['counts']['pending'] && 2 === $batch['counts']['duplicate'] && 1 === $batch['counts']['ambiguous']
	&& 1 === $batch['counts']['restricted'] && 2 === $batch['counts']['missing'], 'Exact matches, alternative item number, numeric codes, ambiguous and duplicate rows' );
review_check( $batch['rows'][4]['product']['reason'] && '000007' === $batch['rows'][2]['code'], 'Show built-in hold and keep leading zeros' );
$bad_list( 'apply', array( 'mode' => 'exclude' ) );
$bad_list( 'apply', array( 'mode' => 'include', 'confirm' => 'yes' ) );
$bad_list( 'apply', array( 'mode' => 'exclude', 'confirm' => 'yes', 'revision' => 0 ) );
$bad_list( 'step' );
$second_user = wp_create_user( 'bulk-test-' . $prefix, wp_generate_password() );
( new WP_User( $second_user ) )->set_role( 'administrator' );
wp_set_current_user( $second_user );
review_check( 'idle' === $review->request( array( 'operation' => 'bulk_status' ) )['state']['phase'], 'Preview is private to the manager' );
$bad_list( 'apply', array( 'mode' => 'exclude', 'confirm' => 'yes' ) );
wp_set_current_user( $user );
update_post_meta( $alias, '_schrack_item_number', '000008' );
$bulk( 'apply', array( 'mode' => 'exclude', 'confirm' => 'yes', 'codes' => $prefix . 'OK', 'product' => $correct, 'filter' => 'missing' ) );
review_check( 2 === $batch['counts']['saved'] && 1 === $batch['counts']['stale'] && ! Schrack_Price_Exclusions::excluded( $alias )
	&& ! Schrack_Price_Exclusions::excluded( $correct ) && Schrack_Price_Exclusions::excluded( $target )
	&& Schrack_Price_Exclusions::excluded( $cable ), 'Use only server preview, all pages, skip changed SKU' );
$bad_list( 'apply', array( 'mode' => 'exclude', 'confirm' => 'yes' ) );
$bulk( 'preview', array( 'mode' => 'include', 'codes' => "$first,XC150512--,{$prefix}OK" ) );
$bulk( 'step' );
review_check( 2 === $batch['counts']['pending'] && 1 === $batch['counts']['unchanged'], 'Only remove existing exclusions' );
$bulk( 'apply', array( 'mode' => 'include', 'confirm' => 'yes' ) );
review_check( 2 === $batch['counts']['saved'] && ! Schrack_Price_Exclusions::excluded( $target ) && ! Schrack_Price_Exclusions::excluded( $cable )
	&& 'blocked' === $review->plan( $cable )['status'] && $old_quote === get_post_meta( $cable, Schrack_Price_Approval::PENDING, true )
	&& $initial === $prices( $target ), 'Bulk opt-in preserves approval policy, pending quotes and prices' );
$many = array();
for ( $i = 1; $i <= 27; ++$i ) {
	$code = sprintf( 'BULK-TEST-%03d', $i );
	$many[] = $code;
	$seed( $code, array( '_schrack_price_unit' => 1, '_schrack_raw_feed_data' => '[]' ) );
}
$large = implode( "\n", array_merge( $many, array( '000008' ), array_map( static fn( $n ) => 'UNMATCHED-' . $n, range( 1, 84 ) ), array( $prefix . 'ALIAS' ) ) );
$bulk( 'preview', array( 'mode' => 'exclude', 'codes' => $large ) );
$bulk( 'step' );
review_check( 'scan' === $batch['state']['phase'] && $batch['counts']['scan'] > 0, 'Bounded preview' );
$bulk( 'status', array( 'restore' => 'yes', 'page' => 2 ) );
review_check( $large === $batch['source'] && 26 === $batch['rows'][0]['position'], 'Restore list and page' );
while ( 'scan' === $batch['state']['phase'] ) {
	$bulk( 'step' );
}
review_check( 1 === $batch['counts']['duplicate'] && 28 === $batch['counts']['pending'], 'De-duplicate aliases across scan batches' );
$bulk( 'apply', array( 'mode' => 'exclude', 'confirm' => 'yes' ) );
review_check( 'apply' === $batch['state']['phase'] && $batch['counts']['saved'] <= 20, 'Bounded apply' );
$old_version = $batch['state']['revision'];
$bulk( 'status' );
$bulk( 'step' );
$bad_list( 'step', array( 'revision' => $old_version ) );
while ( 'apply' === $batch['state']['phase'] ) {
	$bulk( 'step' );
}
review_check( 28 === $batch['counts']['saved'] && ! $batch['counts']['failed'], 'Resume until complete' );
$bulk( 'preview', array( 'mode' => 'include', 'codes' => implode( "\n", array_merge( $many, array( '000008' ) ) ) ) );
$bulk( 'step' );
$bulk( 'apply', array( 'mode' => 'include', 'confirm' => 'yes' ) );
while ( 'apply' === $batch['state']['phase'] ) {
	$bulk( 'step' );
}
review_check( 28 === $batch['counts']['saved'] && ! $list( '', 'yes' ), 'All test exclusions released' );

// The export only contains editable manual exclusions, including all pages.
$export = static function ( int $cursor = 0 ) use ( $review ): array {
	return $review->request( array( 'operation' => 'export_exclusions', 'after' => $cursor, 'search' => 'ignored-filter', 'page' => 999 ) );
};
review_check( ! $export()['codes'], 'An approval hold alone is not a manual exclusion' );
wp_set_current_user( 0 );
$denied = false;
try {
	$export();
} catch ( RuntimeException $error ) {
	$denied = true;
}
wp_set_current_user( $user );
review_check( $denied, 'Export requires manager permissions' );

$flag = array( Schrack_Price_Exclusions::META => 'yes' );
foreach ( array( $other, $ts ) as $id ) {
	update_post_meta( $id, Schrack_Price_Exclusions::META, 'yes' );
}
$set( $cable, 'exclude' );
$before_export = $prices( $cable );
$seed( 'EXPORT-COLLISION', $flag + array( '_schrack_item_number' => 'SUPPLIER-SAFE' ) );
$seed( 'UNRELATED-ALIAS', array( '_schrack_item_number' => 'EXPORT-COLLISION' ) );
$seed( '', $flag + array( '_schrack_item_number' => '00000007' ) );
$ambiguous = $seed( '', $flag + array( '_schrack_item_number' => 'SHARED-CODE' ) );
$special = array( '00000123', 'SKU;TWO', 'SKU,THREE', 'A"B', '=FOUR', '+FIVE', '@SIX', '-SEVEN', "'EIGHT" );
foreach ( $special as $code ) {
	$seed( $code, $flag );
}
for ( $i = 1; $i <= 102; ++$i ) {
	$seed( sprintf( 'EXPORT-%03d', $i ), $flag );
}
$first_part = $export();
review_check( $first_part['next'] > 0, 'More than one export page' );
$last_part = $export( $first_part['next'] );
$lines = array_merge( $first_part['codes'], $last_part['codes'] );
review_check( 0 === $last_part['next'] && array( $ambiguous ) === array_merge( $first_part['skipped'], $last_part['skipped'] ), 'Ambiguous supplier fallback reported' );
review_check( 114 === count( $lines ) && $lines === array_unique( $lines ) && 'EXPORT-102' === end( $lines ), 'All manual exclusions exported exactly once' );
foreach ( array( '00000123', '00000007', 'SUPPLIER-SAFE', 'XC150512--', '"SKU;TWO"', '"SKU,THREE"', '"A""B"', '"\'=FOUR"' ) as $code ) {
	review_check( in_array( $code, $lines, true ), 'Exported cell ' . $code );
}
review_check( ! array_filter( $lines, static fn( $line ) => preg_match( '/^[=+@-]/', $line ) ), 'No spreadsheet formulas' );
$current_job = $batch['state'];
$bulk( 'status' );
review_check( $current_job === $batch['state'] && $before_export === $prices( $cable ), 'Export never replaces a preview or changes prices' );
foreach ( array( "\n", "\r\n" ) as $separator ) {
	$bulk( 'preview', array( 'mode' => 'include', 'codes' => implode( $separator, $lines ) . $separator ) );
	while ( 'scan' === $batch['state']['phase'] ) {
		$bulk( 'step' );
	}
	$bulk( 'status', array( 'restore' => 'yes' ) );
	review_check( count( $lines ) === $batch['counts']['pending'] && $batch['source'] === implode( "\n", $lines ), 'Every TXT and CSV cell survives preview and restore' );
}
review_check( Schrack_Price_Exclusions::excluded( $cable ) && $before_export === $prices( $cable ), 'Reimport preview is read only' );
foreach ( array( 'include', 'exclude' ) as $direction ) {
	if ( 'exclude' === $direction ) {
		$bulk( 'preview', array( 'mode' => 'exclude', 'codes' => implode( "\n", $lines ) ) );
		while ( 'scan' === $batch['state']['phase'] ) {
			$bulk( 'step' );
		}
	}
	$bulk( 'apply', array( 'mode' => $direction, 'confirm' => 'yes' ) );
	while ( 'apply' === $batch['state']['phase'] ) {
		$bulk( 'step' );
	}
	review_check( count( $lines ) === $batch['counts']['saved'] && $before_export === $prices( $cable ), 'Apply exported list without changing prices' );
}
review_check( $first_part === $export() && $last_part === $export( $first_part['next'] ), 'Reapplying the exported list restores the original manual exclusions' );

// A live report includes overlapping holds, independently of manual flags or the last preview.
for ( $i = 1; $i <= 50; ++$i ) {
	$seed( 'REGULAR-' . $i );
}
$no_basis = array( '_schrack_raw_feed_data' => '[]' );
$zero     = $seed( '', $no_basis + array( '_schrack_item_number' => '00000042' ) );
$no_code  = $seed( '', $no_basis + array( '_schrack_catalog_source' => 'schrack' ) );
$unpriced = $seed( '=TEST,"CSV"', $no_basis );
$seed( 'APPROVED-ONLY', array( Schrack_Price_Approval::APPROVED => array( 'sku' => 'APPROVED-ONLY' ) ) );
$hidden   = $seed( 'CANNOT-EDIT', $no_basis );
update_post_meta( $zero, '_price', '0' );
delete_post_meta( $unpriced, '_price' );
update_post_meta( $on_sale, '_price', '29.99' );
foreach ( array( $other, $ts ) as $id ) {
	update_post_meta( $id, '_schrack_raw_feed_data', '[]' );
}
$restrict = static function ( $caps, $cap, $user_id, $args ) use ( $hidden ) {
	return 'edit_post' === $cap && $hidden === ( $args[0] ?? 0 ) ? array( 'do_not_allow' ) : $caps;
};
add_filter( 'map_meta_cap', $restrict, 10, 4 );
$preview = $review->request( array() );
$page1 = $automatic();
review_check( 'SKU,Preț actual (RON),Motivul excluderii' === $page1['header'] && $page1['next'] > 0, 'Currency and bounded automatic export' );
$seed( 'AFTER-START', $no_basis );
$page2 = $automatic( $page1['next'], $page1['last'] );
remove_filter( 'map_meta_cap', $restrict );
review_check( ! $page2['next'] && $page2['lines'], 'Export continues to the original end of the catalog' );
$report = array();
foreach ( array_merge( $page1['lines'], $page2['lines'] ) as $line ) {
	$cells = str_getcsv( $line, ',', '"', '' );
	review_check( 3 === count( $cells ) && '' !== $cells[2] && ! isset( $report[ $cells[0] ] ), 'Three CSV cells and one row per held product' );
	$report[ $cells[0] ] = $cells;
}
review_check( '29.99' === $report['XC01140103'][1] && (string) get_post_meta( $cable, '_price', true ) === $report['XC150512--'][1], 'Current sale and selling prices even for overlapping manual exclusions' );
review_check( Schrack_Price_Approval::reason( 'XC150512--' ) === $report['XC150512--'][2] && Schrack_Price_Approval::reason( 'HSEKU423H1' ) === $report['HSEKU423H1'][2], 'Cable and uncertain code reasons' );
review_check( str_contains( $report[ $prefix . 'CONFLICT' ][2], 'contradictorii' ) && str_contains( $report['APPROVED-ONLY'][2], 'aprobare' ), 'Conflicts and ongoing approvals' );
review_check( str_contains( $report[ $prefix . 'NO-UNIT' ][2], 'cantitatea' ), 'Pending quote retains the specific missing quantity reason' );
review_check( isset( $report[ '#' . $no_code ] ), 'A held product without either code remains identifiable' );
review_check( '0' === $report['00000042'][1] && '' === $report["'=TEST,\"CSV\""][1] && str_contains( $report['00000042'][2], 'cantitatea' ), 'Fallback supplier code, zero, blank price and spreadsheet-safe SKU' );
foreach ( array( 'EXPORT-102', $prefix . 'MANUAL', $prefix . 'OK', $prefix . 'ERP', 'TS-' . $prefix . 'OTHER', 'CANNOT-EDIT', 'AFTER-START' ) as $omitted ) {
	review_check( ! isset( $report[ $omitted ] ), 'Automatic export must omit ' . $omitted );
}
review_check( $preview === $review->request( array() ) && $before_export === $prices( $cable ) && $old_quote === get_post_meta( $cable, Schrack_Price_Approval::PENDING, true ), 'Report preserves preview, prices and quotes' );

// Approvals use only the saved offer and never change manual exclusion flags.
$preview_offers = static function ( string $codes ) use ( $bulk, &$batch ): void {
	$bulk( 'preview', array( 'mode' => 'approve', 'codes' => $codes ) );
	while ( 'scan' === $batch['state']['phase'] ) {
		$bulk( 'step' );
	}
};
$confirm_offers = array( 'mode' => 'approve', 'confirm' => 'yes', 'selected' => '[1]' );
$candidate = $seed( 'XC01140106' );
$mapper->update_price_fast( $candidate, 1200 );
$initial_candidate = get_post_meta( $candidate );
$csv = "\xEF\xBB\xBF" . $page1['header'] . "\r\nXC01140106,0.01,HSKF423HB1\r\n" . implode( "\r\n", $page2['lines'] );
$bad_list( 'preview', array( 'mode' => 'exclude', 'codes' => $csv ) );
$bad_list( 'preview', array( 'mode' => 'approve', 'codes' => $page1['header'] . "\nXC01140106,10" ) );
$preview_offers( "\"SKU\";\"Preț actual (RON)\";\"Motivul excluderii\"\nXC01140106;0,01;HSKF423HB1" );
review_check( 1 === $batch['state']['total'] && '21.78' === $batch['rows'][0]['product']['new'], 'Spreadsheet CSV cannot provide a replacement price or extra product' );
$preview_offers( $csv );
review_check( 1 + count( $page2['lines'] ) === $batch['state']['total'] && ! in_array( 'HSKF423HB1', array_column( $batch['rows'], 'code' ), true )
	&& in_array( '=TEST,"CSV"', array_column( $batch['rows'], 'code' ), true ), 'Report reads only SKU, preserving protected cells' );
$preview_offers( "xc01140106\nXC01140106\nXC150512--\nXC020304--\nXC01140103\n{$prefix}NO-UNIT\n{$prefix}CONFLICT\n{$prefix}OK\nSHARED-CODE\n{$prefix}ERP\nNOT-FOUND" );
$first_offer = $batch['rows'][0]['product'];
review_check( 'ready' === $batch['state']['phase'] && 1 === $batch['counts']['pending'] && 1 === $batch['counts']['duplicate']
	&& 6 === $batch['counts']['ineligible'] && 1 === $batch['counts']['ambiguous'] && 1 === $batch['counts']['restricted']
	&& 1 === $batch['counts']['missing'], 'Only eligible, uniquely matched automatic holds can be approved' );
review_check( 11505.29 === (float) $first_offer['current'] && '21.78' === $first_offer['new'] && 'RON' === $first_offer['currency']
	&& 1200 === $first_offer['raw'] && 100 === $first_offer['unit'] && ! isset( $first_offer['plan'] ), 'Exact selling prices and quote visible, server snapshot private' );
review_check( array( 1 ) === $batch['eligible'] && abs( $first_offer['change_percent'] - ( 21.78 / 11505.29 - 1 ) * 100 ) < 0.000001
	&& null === $batch['rows'][4]['product']['change_percent'], 'Percentage uses the current selling price and is absent for a protected offer' );
review_check( '29.99' === $batch['rows'][4]['product']['current'] && null === $batch['rows'][4]['product']['new']
	&& str_contains( $batch['rows'][5]['product']['reason'], 'individuală' ), 'Sale price and missing unit retained for review' );
review_check( $initial_candidate === get_post_meta( $candidate ) && $preview === $review->request( array() ), 'List preview is independent and read only' );
$bad_list( 'apply', array( 'mode' => 'approve' ) );
$bad_list( 'apply', array( 'mode' => 'approve', 'confirm' => 'yes' ) );
foreach ( array( '', '[]', 'null', '[1,', '{"a":1}', '["1"]', '[1.5]', '[true]', '[0]', '[-1]', '[1,1]', '[1,2]', '[1,3]', '[1,99]', array( 1 ) ) as $invalid ) {
	$bad_list( 'apply', array( 'selected' => $invalid ) + $confirm_offers );
	$bad_list( 'export', array( 'scope' => 'selected', 'selected' => $invalid ) );
}
$bad_list( 'apply', array( 'mode' => 'include', 'confirm' => 'yes' ) );
$bad_list( 'apply', array( 'revision' => 0 ) + $confirm_offers );
$bad_list( 'step' );
wp_set_current_user( $second_user );
$bad_list( 'apply', $confirm_offers );
wp_set_current_user( $user );
$import_state = get_option( Schrack_Product_Importer::STATUS_OPTION, array() );
update_option( Schrack_Product_Importer::STATUS_OPTION, array( 'state' => 'running' ) );
$bad_list( 'apply', $confirm_offers );
update_option( Schrack_Product_Importer::STATUS_OPTION, $import_state );
review_check( $initial_candidate === get_post_meta( $candidate ), 'Rejected requests do not touch prices or proposals' );
$bulk( 'apply', $confirm_offers + array( 'filter' => 'missing', 'product' => $cable, 'unit' => '1', 'new' => '0.01', 'codes' => 'XC150512--' ) );
$signed = get_post_meta( $candidate, Schrack_Price_Approval::APPROVED, true );
review_check( 1 === $batch['counts']['saved'] && 'done' === $batch['state']['phase'] && 'approved' === $review->plan( $candidate )['status']
	&& $user === $signed['user'] && 100.0 === $signed['unit'] && 1200.0 === $signed['raw'] && '21.78' === $signed['price']
	&& 12.0 === (float) get_post_meta( $candidate, '_schrack_purchase_price', true ) && ! get_post_meta( $candidate, Schrack_Price_Approval::PENDING, true ), 'Approval uses server quote, basis, current user and normalized cost' );
review_check( $before_export === $prices( $cable ) && Schrack_Price_Exclusions::excluded( $cable ) && $old_quote === get_post_meta( $cable, Schrack_Price_Approval::PENDING, true ), 'Manual exclusion wins over automatic approval' );
$bad_list( 'apply', $confirm_offers );
$preview_offers( 'XC01140106' );
review_check( 1 === $batch['counts']['ineligible'], 'Already approved offer cannot be approved twice' );
$mapper->update_price_fast( $candidate, 1500 );
review_check( 'blocked' === $review->plan( $candidate )['status'] && 21.78 === (float) get_post_meta( $candidate, '_price', true ), 'Approval never removes future price protection' );

$pending_codes = array();
$pending_ids = array();
for ( $i = 0; $i < 29; ++$i ) {
	$code = sprintf( 'BULK-OFFER-%02d', $i );
	$pending_codes[] = $code;
	$pending_ids[] = $seed( $code, array( Schrack_Price_Approval::PENDING => array(
		'sku' => $code, 'raw' => 1200.0, 'unit' => 100.0, 'measure' => 'm.', 'received' => '2026-12-01 10:11:12',
	) ), 1, array( 4 => '8', 5 => '12', 6 => '24' )[ $i ] ?? '6339' );
}
$preview_offers( implode( "\n", $pending_codes ) );
review_check( 29 === $batch['counts']['pending'] && 2 === $batch['pages'] && range( 1, 29 ) === $batch['eligible'], 'Multi-page approval preview' );
foreach ( array( 4 => 50.0, 5 => 0.0, 6 => -50.0 ) as $index => $expected ) {
	review_check( $expected === $batch['rows'][ $index ]['product']['change_percent'], 'Increase, flat or decrease as a percentage' );
}
$bulk( 'status', array( 'filter' => 'ineligible' ) );
review_check( ! $batch['rows'] && ! $batch['filtered_eligible'] && range( 1, 29 ) === $batch['eligible'], 'Full selection and filtered selection are independent' );
$negative_positions = array_values( array_diff( range( 1, 29 ), array( 5, 6 ) ) );
$bulk( 'status', array( 'filter' => 'pending', 'max_change' => '-0,01', 'sort_change' => 'desc' ) );
review_check( 27 === $batch['total'] && 2 === $batch['pages'] && 7 === $batch['rows'][0]['position']
	&& $negative_positions === $batch['filtered_eligible'], 'A negative bound includes all matching pages, with numeric descending sort' );
$bulk( 'status', array( 'max_change' => '-0.01', 'sort_change' => 'asc', 'page' => 2 ) );
review_check( array( 29, 7 ) === array_column( $batch['rows'], 'position' ) && $negative_positions === $batch['filtered_eligible'], 'Stable tie order and page two of the ascending result' );
$bulk( 'status', array( 'min_change' => '0', 'max_change' => '+50,000000', 'sort_change' => 'asc' ) );
review_check( array( 6, 5 ) === array_column( $batch['rows'], 'position' ) && array( 5, 6 ) === $batch['filtered_eligible'], 'Both bounds are inclusive and selection uses original positions' );
$bulk( 'status', array( 'min_change' => '0', 'max_change' => '0' ) );
review_check( array( 6 ) === $batch['filtered_eligible'], 'Zero is a filter, not an empty input' );
$bulk( 'status', array( 'min_change' => '50.01' ) );
review_check( 0 === $batch['total'] && ! $batch['rows'] && ! $batch['filtered_eligible'], 'No matches cannot select the whole preview' );
foreach ( array( array( 'min_change' => '3', 'max_change' => '2' ), array( 'max_change' => '0abc' ), array( 'min_change' => array( 0 ) ), array( 'sort_change' => 'invalid' ) ) as $bad_filter ) {
	$bad_list( 'status', $bad_filter );
	$bad_list( 'apply', $bad_filter + $confirm_offers );
}
$omitted = array( 5, 11, 26, 28 );
$selected = array_values( array_diff( $batch['eligible'], $omitted ) );
foreach ( $omitted as $position ) {
	$unchanged_offers[ $position ] = get_post_meta( $pending_ids[ $position - 1 ] );
}
$mapper->update_price_fast( $pending_ids[0], 1700 );
update_post_meta( $pending_ids[1], '_price', '30.00' );
$set( $pending_ids[2], 'exclude' );
update_post_meta( $pending_ids[3], '_schrack_price_unit', '10' );
$bulk( 'apply', array( 'selected' => wp_json_encode( $selected ), 'filter' => 'unselected' ) + $confirm_offers );
review_check( $omitted === array_column( $batch['rows'], 'position' ) && 4 === $batch['counts']['unselected'], 'Only confirmed selections are queued across pages' );
review_check( 'apply' === $batch['state']['phase'] && 4 === $batch['counts']['stale'] && $batch['counts']['saved'] <= 16, 'Changed quote, current price, opt-out and basis skipped in bounded approval' );
$bulk( 'status', array( 'restore' => 'yes', 'page' => 2 ) );
review_check( implode( "\n", $pending_codes ) === $batch['source'] && 'approve' === $batch['state']['mode'], 'Restore suspended approval' );
while ( 'apply' === $batch['state']['phase'] ) {
	$bulk( 'step', array( 'selected' => wp_json_encode( $omitted ) ) );
}
review_check( 21 === $batch['counts']['saved'] && ! $batch['counts']['failed'] && 4 === $batch['counts']['stale']
	&& 4 === $batch['counts']['unselected'], 'Resuming cannot widen the confirmed selection' );
foreach ( $pending_ids as $index => $id ) {
	$expected = $index >= 4 && in_array( $index + 1, $selected, true );
	review_check( $expected === (bool) get_post_meta( $id, Schrack_Price_Approval::APPROVED, true ), 'Correct approval for product ' . $id );
	if ( isset( $unchanged_offers[ $index + 1 ] ) ) {
		review_check( $unchanged_offers[ $index + 1 ] === get_post_meta( $id ), 'Unselected prices and pending offers stay untouched' );
	}
}
$preview_offers( $pending_codes[4] . "\n" . $pending_codes[25] . "\nXC150512--\nNOT-FOUND" );
review_check( array( 1, 2 ) === $batch['eligible'], 'Unselected products can be previewed again' );
$bulk( 'status', array( 'sort_change' => 'asc' ) );
review_check( array( 2, 1, 3, 4 ) === array_column( $batch['rows'], 'position' ), 'Unavailable percentages come last in ascending order' );
$bulk( 'status', array( 'sort_change' => 'desc' ) );
review_check( array( 1, 2, 3, 4 ) === array_column( $batch['rows'], 'position' ), 'Unavailable percentages come last in descending order' );
$bulk( 'status', array( 'min_change' => '-100', 'filter' => 'ineligible' ) );
review_check( 0 === $batch['total'] && ! $batch['filtered_eligible'], 'Missing percentages are excluded by a numeric range' );
$bulk( 'status', array( 'min_change' => '50', 'sort_change' => 'desc' ) );
review_check( array( 1 ) === $batch['filtered_eligible'], 'Only the increase matches' );
$bulk( 'apply', array( 'selected' => wp_json_encode( $batch['filtered_eligible'] ), 'min_change' => '50' ) + $confirm_offers );
review_check( 1 === $batch['counts']['saved'] && 1 === $batch['counts']['unselected'] && 1 === $batch['total']
	&& $unchanged_offers[26] === get_post_meta( $pending_ids[25] ), 'Applying the filtered positions leaves all other products untouched' );
$bad_list( 'export', array( 'scope' => 'filtered' ) );

// Export the same preview across table and CSV pages, without confirming any offers.
$export_offers = static function ( array $params = array() ) use ( &$batch, $review ): array {
	return $review->request( $params + array(
		'operation' => 'bulk_export', 'scope' => 'filtered',
		'job' => $batch['state']['id'], 'revision' => $batch['state']['revision'],
	) );
};
$cells = static fn( string $line ): array => str_getcsv( $line, ',', '"', '' );
$changed_scope = array( 'scope' => 'changed' );
$changed_filtered = array( 'scope' => 'changed-filtered' );
$changed_selected = array( 'scope' => 'changed-selected' );
$preview_offers( "00000042\n" . Schrack_Price_Exclusions::csv_cell( '=TEST,"CSV"' ) . "\nXC150512--\nCANNOT-EDIT\nNOT-FOUND\n00000042\nSHARED-CODE" );
add_filter( 'map_meta_cap', $restrict, 10, 4 );
$report = $export_offers();
remove_filter( 'map_meta_cap', $restrict );
$lines = array_map( $cells, $report['lines'] );
review_check( 4 === $report['skipped'] && 3 === count( $lines ) && ! $report['next'], 'Skip duplicates, ambiguous, missing and newly inaccessible products' );
review_check( array( '00000042', '0', '', '' ) === array_slice( $lines[0], 0, 4 )
	&& array( "'=TEST,\"CSV\"", '', '', '' ) === array_slice( $lines[1], 0, 4 )
	&& str_contains( $lines[2][4], 'Exclus manual' ), 'CSV protects special codes and distinguishes zero from unavailable prices and changes' );
$preview_offers( $report['header'] . "\r\n" . implode( "\r\n", $report['lines'] ) );
review_check( array( '00000042', '=TEST,"CSV"', 'XC150512--' ) === array_column( $batch['rows'], 'code' ), 'Preview CSV round-trips protected SKUs' );

$csv_codes = $csv_ids = array();
for ( $i = 1; $i <= 111; ++$i ) {
	$sku = sprintf( 'CSV-OFFER-%03d', $i );
	$csv_codes[] = $sku;
	$csv_ids[ $i ] = $seed( $sku, array( Schrack_Price_Approval::PENDING => array(
		'sku' => $sku, 'raw' => 1200.0, 'unit' => 100.0, 'measure' => 'm.', 'received' => '2026-12-01 10:11:12',
	) ), 1, array( 1 => '8', 2 => '12', 3 => '24', 109 => '8', 110 => '12', 111 => '24' )[ $i ] ?? '10' );
}
$preview_offers( implode( "\n", $csv_codes ) );
$before = $batch;
$bad_list( 'export', $changed_scope );
$bad_list( 'export', $changed_filtered );
$bad_list( 'export', $changed_selected + array( 'selected' => '[1]' ) );
$bad_list( 'export', array( 'scope' => 'all' ) );
$bad_list( 'export', array( 'scope' => 'filtered', 'revision' => 0 ) );
$bad_list( 'export', array( 'scope' => 'filtered', 'offset' => -1 ) );
$bad_list( 'export', array( 'scope' => 'filtered', 'filter' => 'unknown' ) );
wp_set_current_user( $second_user );
$bad_list( 'export', array( 'scope' => 'filtered' ) );
wp_set_current_user( $user );
$range = array( 'filter' => 'pending', 'min_change' => '20,0', 'max_change' => '20', 'sort_change' => 'desc' );
$first_csv = $export_offers( $range );
$last_csv = $export_offers( $range + array( 'offset' => $first_csv['next'] ) );
$lines = array_map( $cells, array_merge( $first_csv['lines'], $last_csv['lines'] ) );
review_check( 'SKU,Preț actual (RON),Preț nou propus (RON),Variație (%),Motivul excluderii,Aprobare' === $first_csv['header']
	&& 100 === $first_csv['next'] && ! $last_csv['next'] && array_slice( $csv_codes, 3, 105 ) === array_column( $lines, 0 )
	&& array( '18.15', '21.78', '20', $batch['rows'][3]['product']['reason'], '' ) === array_slice( $lines[0], 1 ), 'All filtered products, stable ties across pages and blank approval column' );
review_check( ! $export_offers( array( 'filter' => 'ineligible' ) )['lines'], 'An empty filter cannot export all products' );
update_post_meta( $csv_ids[1], '_price', '7.00' );
$original = get_post_meta( $csv_ids[1] );
$chosen = $export_offers( array( 'scope' => 'selected', 'selected' => '[3,110,111,1]', 'new' => '0.01' ) + $range );
$lines = array_map( $cells, $chosen['lines'] );
review_check( $chosen['header'] === $first_csv['header'] && array_fill( 0, 4, '' ) === array_column( $lines, 5 ), 'Exporting selected offers never implies approval' );
review_check( array( 'CSV-OFFER-001', 'CSV-OFFER-110', 'CSV-OFFER-003', 'CSV-OFFER-111' ) === array_column( $lines, 0 )
	&& array( '50', '0', '-50', '-50' ) === array_column( $lines, 3 ) && '14.52' === $lines[0][1] && '21.78' === $lines[0][2], 'Hidden selections use preview prices and signed sort order' );
$bulk( 'status' );
review_check( $before === $batch && $original === get_post_meta( $csv_ids[1] ), 'Preview export neither approves nor changes state or prices' );
$legacy = str_replace( ',Aprobare', '', $chosen['header'] ) . "\n" . substr( $chosen['lines'][1], 0, -1 );
$preview_offers( str_replace( '21.78', '0.01', $legacy ) );
review_check( null === $batch['csv'] && 1 === $batch['state']['total'] && '21.78' === $batch['rows'][0]['product']['new'], 'Legacy five-column reports still use only SKUs' );

$header = $chosen['header'] . "\r\n";
$blank = $header . implode( "\r\n", $chosen['lines'] );
$preview_offers( $blank );
review_check( ! $batch['csv']['selected'] && ! $batch['csv']['marked'], 'Empty markers leave all offers unchecked' );
$differences = array( 'filter' => 'csv_changed' );
$bulk( 'status', $differences );
review_check( 0 === $batch['total'] && ! $batch['filtered_eligible'] && ! $export_offers( $differences )['lines'], 'An empty comparison never matches the full preview' );
review_check( ! $export_offers( $changed_scope )['lines'], 'No marked differences means no rows for reapproval' );
$bad_list( 'preview', array( 'mode' => 'include', 'codes' => $blank ) );
foreach ( array( $blank . '=1+1', $blank . 'maybe', $blank . ',DA', substr( $blank, 0, -1 ), str_replace( 'Aprobare', 'Wrong column', $blank ) ) as $bad_csv ) {
	$bad_list( 'preview', array( 'mode' => 'approve', 'codes' => $bad_csv ) );
}
$preview_offers( str_replace( ',', ';', $header ) . "CSV-OFFER-003;0,01;21,780;-50;\"Text; citat\"; x \nCSV-OFFER-110;21,78;21,78;0;DA;NU" );
review_check( array( 1 ) === $batch['csv']['selected'] && '43.56' === $batch['rows'][0]['product']['current'], 'Decimal commas, quoted separators and case-insensitive markers cannot supply prices' );
$preview_offers( str_replace( 'RON', 'EUR', $header ) . $chosen['lines'][1] . 'DA' );
$bulk( 'status', $differences );
review_check( ! $batch['csv']['selected'] && array( 1 ) === $batch['csv']['changed'] && 'EUR' === $batch['csv']['currency']
	&& 'RON' === $batch['rows'][0]['product']['currency'] && null === $batch['rows'][0]['csv_change_percent'], 'Different currencies cannot produce a percentage' );
$currency_csv = $export_offers( $changed_scope );
review_check( 'SKU,Preț propus inițial (EUR),Preț propus acum (RON),Diferență CSV (%),Aprobare nouă' === $currency_csv['header']
	&& array( 'CSV-OFFER-110', '21.78', '21.78', '', '' ) === $cells( $currency_csv['lines'][0] ), 'Both currencies are labeled and no cross-currency percentage is invented' );
$preview_offers( $currency_csv['header'] . "\r\n" . $currency_csv['lines'][0] . 'DA' );
review_check( array( 1 ) === $batch['csv']['selected'] && 'RON' === $batch['csv']['currency'], 'New mark applies to the recalculated proposal currency' );
$preview_offers( $header . str_replace( '21.78', '0.01', $chosen['lines'][1] ) . 'DA' );
review_check( ! $batch['csv']['selected'] && array( 1 ) === $batch['csv']['changed'] && '21.78' === $batch['rows'][0]['product']['new'], 'Changed price is neither imported nor checked' );

// Compare the saved proposal with the CSV amount independently of the shop price and the file's percentage.
$preview_offers( $header . implode( "\n", array(
	'CSV-OFFER-002,1,43.56,999,Test,DA', 'CSV-OFFER-003,1,"14,520",999,Test,DA',
	'CSV-OFFER-004,1,21.780,999,Test,DA', 'CSV-OFFER-005,1,0,999,Test,DA',
	'CSV-OFFER-006,1,10,999,Test,NU', 'CSV-OFFER-007,1,0.000000000000000000000000000000000001,999,Test,DA',
	'CSV-OFFER-008,1,14.52,999,Test,DA',
) ) );
review_check( array( -50.0, 50.0, 0.0, null, null, null, 50.0 ) === array_column( $batch['rows'], 'csv_change_percent' )
	&& -50.0 === $batch['rows'][1]['product']['change_percent'] && array( 3 ) === $batch['csv']['selected'], 'Signed CSV differences, zero, non-comparable rows and independent shop change' );
foreach ( array( 'csv_asc' => array( 1, 3, 2, 7, 4, 5, 6 ), 'csv_desc' => array( 2, 7, 3, 1, 4, 5, 6 ) ) as $sort => $expected ) {
	$bulk( 'status', array( 'sort_change' => $sort ) );
	review_check( $expected === array_column( $batch['rows'], 'position' ), 'CSV sort breaks ties by position and puts unavailable differences last' );
}
$bulk( 'status', array( 'min_csv_change' => '0', 'max_csv_change' => '0' ) );
review_check( array( 3 ) === $batch['filtered_eligible'], 'Exactly zero CSV difference excludes missing bases' );
$bulk( 'status', array( 'max_csv_change' => '-50,0' ) );
review_check( array( 1 ) === $batch['filtered_eligible'], 'Negative upper bound is inclusive' );
$combined = $differences + array( 'min_csv_change' => '+50,000000', 'max_csv_change' => '50', 'min_change' => '0', 'sort_change' => 'csv_desc' );
$bulk( 'status', $combined );
review_check( array( 7 ) === $batch['filtered_eligible'] && 'CSV-OFFER-008' === $cells( $export_offers( $combined )['lines'][0] )[0], 'CSV and shop ranges combine with the result filter for selection and export' );
$hidden_csv = $export_offers( array( 'scope' => 'selected', 'selected' => '[1,3,7]' ) + $combined );
review_check( array( 'CSV-OFFER-008', 'CSV-OFFER-004', 'CSV-OFFER-002' ) === array_column( array_map( $cells, $hidden_csv['lines'] ), 0 ), 'Export of selected rows ignores both ranges but keeps the CSV sort' );
foreach ( array( array( 'min_csv_change' => '1', 'max_csv_change' => '0' ), array( 'min_csv_change' => '2%' ),
	array( 'max_csv_change' => array( 1 ) ), array( 'sort_change' => 'csv_bad' ) ) as $bad_filter ) {
	$bad_list( 'status', $bad_filter );
	$bad_list( 'apply', $bad_filter + $confirm_offers );
}

$bad_list( 'export', $changed_scope + array( 'revision' => 0 ) );
$bad_list( 'export', $changed_filtered + array( 'revision' => 0 ) );
foreach ( array( null, '[]', '[1,1]', '[1,8]', '["1"]' ) as $invalid ) {
	$bad_list( 'export', $changed_selected + array( 'selected' => $invalid ) );
}
wp_set_current_user( $second_user );
$bad_list( 'export', $changed_scope );
$bad_list( 'export', $changed_selected + array( 'selected' => '[1]' ) );
wp_set_current_user( $user );
$before = $batch;
$changed_csv = $export_offers( $changed_scope + array( 'filter' => 'missing', 'selected' => '[3]', 'new' => '0.01' ) + $combined );
$changed_lines = array_map( $cells, $changed_csv['lines'] );
review_check( 'SKU,Preț propus inițial (RON),Preț propus acum (RON),Diferență CSV (%),Aprobare nouă' === $changed_csv['header']
	&& array( 'CSV-OFFER-003', 'CSV-OFFER-008', 'CSV-OFFER-002', 'CSV-OFFER-005', 'CSV-OFFER-007' ) === array_column( $changed_lines, 0 )
	&& array( '50', '50', '-50', '', '' ) === array_column( $changed_lines, 3 )
	&& array( 'CSV-OFFER-002', '43.56', '21.78', '-50', '' ) === $changed_lines[2]
	&& '0' === $changed_lines[3][1] && array_fill( 0, 5, '' ) === array_column( $changed_lines, 4 ), 'Only changed marked offers, sorted across filters with fresh blank marks and original CSV bases' );
$subset = $export_offers( $changed_filtered + $combined );
review_check( $changed_csv['header'] === $subset['header'] && array( $changed_csv['lines'][1] ) === $subset['lines'],
	'Filtered changes combine both percentage ranges and keep the fresh approval column' );
review_check( ! $export_offers( $changed_filtered + array( 'filter' => 'missing' ) )['lines']
	&& ! $export_offers( $changed_filtered + array( 'min_csv_change' => '0', 'max_csv_change' => '0' ) )['lines'],
	'An incompatible status or a range matching only unchanged offers exports no changes' );
$subset = $export_offers( $changed_selected + array( 'selected' => '[1,3,7,5]' ) + $combined );
review_check( $changed_csv['header'] === $subset['header'] && array_slice( $changed_csv['lines'], 1, 2 ) === $subset['lines']
	&& ! $export_offers( $changed_selected + array( 'selected' => '[3,5]' ) )['lines'],
	'Selected changes keep hidden choices in sort order and exclude unchanged and unmarked rows' );
$bulk( 'status', $combined );
review_check( $batch === $before, 'Reapproval export leaves preview and selections intact' );
$again = "\xEF\xBB\xBF" . $changed_csv['header'] . "\r\n" . implode( "\r\n", $changed_csv['lines'] );
$bad_list( 'preview', array( 'mode' => 'exclude', 'codes' => $again ) );
foreach ( array( $again . 'maybe', $again . ',X', str_replace( 'Aprobare nouă', 'Aprobare', $again ) ) as $invalid ) {
	$bad_list( 'preview', array( 'mode' => 'approve', 'codes' => $invalid ) );
}
$preview_offers( $again );
review_check( ! $batch['csv']['selected'] && ! $batch['csv']['marked'] && 5 === $batch['counts']['pending'], 'The original approval marks do not carry over' );
$preview_offers( str_replace( ',', ';', $changed_csv['header'] ) . "\nCSV-OFFER-002;0,01;21,780;999;IGEN\nCSV-OFFER-003;21,78;14,52;0;X" );
review_check( array( 1 ) === $batch['csv']['selected'] && array( 2 ) === $batch['csv']['changed']
	&& '21.78' === $batch['rows'][1]['product']['new'] && 50.0 === $batch['rows'][1]['csv_change_percent'], 'Only the current proposal column is compared on reimport, with percentages recalculated' );

$marked = array_merge( $first_csv['lines'], $last_csv['lines'] );
foreach ( array( 1 => 'da', 2 => '0', 3 => 'NEM', 26 => ' Igen ', 100 => 'x', 105 => '1' ) as $position => $marker ) {
	$marked[ $position - 1 ] .= $marker;
}
$prior = get_post_meta( $csv_ids[4] );
$marked[] = $marked[0];
$marked[] = 'NOT-FOUND,0,21.78,1,Unknown,DA';
$marked[] = 'XC150512--,0,21.78,1,Excluded,DA';
$bulk( 'preview', array( 'mode' => 'approve', 'codes' => "\xEF\xBB\xBF" . $header . implode( "\r\n", $marked ) ) );
$bulk( 'step' );
review_check( 'scan' === $batch['state']['phase'] && null === $batch['csv'] && ! isset( $batch['state']['csv'] ), 'Partial scans never offer selections or expose imported price data' );
$bulk( 'status', array( 'restore' => 'yes' ) );
while ( 'scan' === $batch['state']['phase'] ) {
	$bulk( 'step' );
}
$bulk( 'status', array( 'filter' => 'missing', 'sort_change' => 'desc' ) );
review_check( 7 === $batch['csv']['marked'] && array( 1, 26, 100, 105 ) === $batch['csv']['selected']
	&& ! $batch['csv']['changed'] && ! $batch['filtered_eligible'] && $prior === get_post_meta( $csv_ids[4] ), 'Only marked eligible offers preselect across batches and hidden pages, without writing prices' );

// Change a supplier quote after export. An edited, unmarked amount and missing prices are not price changes.
$quote_before = get_post_meta( $csv_ids[4], Schrack_Price_Approval::PENDING, true );
update_post_meta( $csv_ids[4], Schrack_Price_Approval::PENDING, array( 'raw' => 1600.0 ) + $quote_before );
$compare = array(
	$first_csv['lines'][0] . 'DA', $first_csv['lines'][1] . 'X',
	'CSV-OFFER-006,18.15,12,20,Unmarked,NU', 'CSV-OFFER-007,18.15,,20,Missing,X',
	'CSV-OFFER-008,18.15,=1+1,20,Invalid,X', 'XC150512--,0,1,0,Excluded,DA',
	'NOT-FOUND,0,1,0,Unknown,DA', $first_csv['lines'][0] . 'DA',
);
foreach ( array_slice( array_merge( $first_csv['lines'], $last_csv['lines'] ), 5 ) as $index => $line ) {
	$compare[] = str_replace( '21.78', sprintf( '19.%02d', $index ), $line ) . 'DA';
}
$preview_offers( $header . implode( "\r\n", $compare ) );
review_check( array( 2 ) === $batch['csv']['selected'] && array( 4, 5 ) === $batch['csv']['missing']
	&& null === $batch['rows'][2]['csv_price'] && '' === $batch['rows'][4]['csv_price']
	&& array_fill( 0, 6, null ) === array_slice( array_column( $batch['rows'], 'csv_change_percent' ), 2, 6 ), 'Missing, invalid, duplicate, excluded and unmarked amounts have no CSV percentage' );
$bulk( 'status', $differences + array( 'restore' => 'yes', 'sort_change' => 'desc' ) );
$positions = array_merge( array( 1 ), range( 9, 108 ) );
review_check( $batch['csv']['can_compare'] && ! isset( $batch['csv']['prices'] ) && ! isset( $batch['state']['csv'] )
	&& $positions === $batch['filtered_eligible'] && $positions === $batch['csv']['changed'] && 101 === $batch['total']
	&& 5 === $batch['pages'] && '21.78' === $batch['rows'][0]['csv_price'] && '29.04' === $batch['rows'][0]['product']['new']
	&& '18.15' === $batch['rows'][0]['product']['current'], 'Restored comparison keeps three distinct prices and only returns CSV amounts for the requested page' );
$bulk( 'status', $differences + array( 'sort_change' => 'asc', 'page' => 5 ) );
review_check( array( 1 ) === array_column( $batch['rows'], 'position' ) && '21.78' === $batch['rows'][0]['csv_price'], 'The CSV price follows its original position after sorting and paging' );
$bulk( 'status', $differences + array( 'min_change' => '21' ) );
review_check( 1 === $batch['total'] && array( 1 ) === $batch['filtered_eligible'] && array( 2 ) === $batch['csv']['selected'], 'Percentage bounds narrow the comparison without selecting changed offers' );
$filtered = $export_offers( $differences + array( 'sort_change' => 'asc' ) );
$tail = $export_offers( $differences + array( 'sort_change' => 'asc', 'offset' => $filtered['next'] ) );
review_check( 100 === count( $filtered['lines'] ) && 1 === count( $tail['lines'] ) && 'CSV-OFFER-004' === $cells( $tail['lines'][0] )[0]
	&& '29.04' === $cells( $tail['lines'][0] )[2] && '' === $cells( $tail['lines'][0] )[5], 'Filtered export uses recalculated proposals, never the old CSV amount or mark' );
$changed_request = $changed_scope + array( 'sort_change' => 'csv_asc', 'min_csv_change' => '99' );
$changed_page = $export_offers( $changed_request );
$changed_tail = $export_offers( $changed_request + array( 'offset' => $changed_page['next'] ) );
review_check( 100 === $changed_page['next'] && 100 === count( $changed_page['lines'] ) && ! $changed_tail['next']
	&& $changed_page['header'] === $changed_tail['header'] && array( 'CSV-OFFER-004,21.78,29.04,33.333333,' ) === $changed_tail['lines'], 'Changed report spans CSV pages and preserves the exact signed CSV percentage' );
$bad_list( 'export', $changed_selected + array( 'selected' => '[1,7]' ) );
foreach ( array(
	$changed_filtered + array( 'filter' => 'pending', 'min_csv_change' => '0' ),
	$changed_selected + array( 'filter' => 'missing', 'selected' => wp_json_encode( array_merge( $positions, array( 2, 3 ) ) ) ),
) as $params ) {
	$page = $export_offers( $params + $changed_request );
	$tail = $export_offers( $params + $changed_request + array( 'offset' => $page['next'] ) );
	review_check( $changed_page === $page && $changed_tail === $tail, 'Both changed subsets span all pages in preview order without unrelated offers' );
}
update_post_meta( $csv_ids[4], Schrack_Price_Approval::PENDING, $quote_before );
$key = 'schrack_exclusion_batch_' . $user;
$old_preview = get_option( $key );
// Simulate an existing 0.1.179 preview after the live quote has changed again.
unset( $old_preview['csv_percent_ready'] );
update_option( $key, $old_preview, false );
$wpdb->update( $wpdb->prefix . 'schrack_price_exclusion_list', array( 'csv_change_percent' => null ), array( 'owner_id' => $user, 'job_id' => $old_preview['id'] ) );
$bulk( 'status', $differences + array( 'sort_change' => 'csv_asc', 'page' => 5 ) );
review_check( 101 === $batch['total'] && 1 === $batch['rows'][0]['position'] && 33.333333 === $batch['rows'][0]['csv_change_percent']
	&& 60.0 === $batch['rows'][0]['product']['change_percent'], 'CSV backfill uses frozen prices and sorts across pages' );
$bulk( 'status', $differences + array( 'min_csv_change' => '0', 'max_csv_change' => '20', 'sort_change' => 'csv_asc' ) );
review_check( range( 9, 108 ) === $batch['filtered_eligible'] && 108 === $batch['rows'][0]['position']
	&& 100 === $batch['total'] && 4 === $batch['pages'], 'CSV filter covers all batches and correctly reorders prices' );
$old_preview = get_option( $key );
unset( $old_preview['csv']['prices'] );
update_option( $key, $old_preview, false );
$bulk( 'status', $differences );
review_check( ! $batch['csv']['can_compare'] && '' === $batch['filter'] && null === $batch['rows'][0]['csv_price'], 'Older previews without stored amounts require a new CSV import' );
$bad_list( 'export', $changed_scope );
$preview_offers( $changed_tail['header'] . "\n" . $changed_tail['lines'][0] . 'DA' );
review_check( ! $batch['csv']['selected'] && array( 1 ) === $batch['csv']['changed'] && '29.04' === $batch['rows'][0]['csv_price']
	&& array( 'CSV-OFFER-004,29.04,21.78,-25,' ) === $export_offers( $changed_scope )['lines'], 'A second supplier change requires a fresh mark against the most recent export' );

$preview_offers( $header . $pending_codes[25] . ",0,21.78,0,Test,DA\n" . $pending_codes[10] . ',0,21.78,0,Test,' );
review_check( array( 1 ) === $batch['csv']['selected'] && 2 === $batch['counts']['pending'], 'The unmarked offer remains reviewable' );
$bad_list( 'apply', array( 'mode' => 'approve', 'confirm' => 'yes' ) );
$bulk( 'apply', array( 'mode' => 'approve', 'confirm' => 'yes', 'selected' => wp_json_encode( $batch['csv']['selected'] ) ) );
review_check( 1 === $batch['counts']['saved'] && 1 === $batch['counts']['unselected'] && null === $batch['csv']
	&& $unchanged_offers[11] === get_post_meta( $pending_ids[10] ), 'Explicit confirmation still checks the exact server snapshot and leaves unselected offers untouched' );
$preview_offers( $header . $pending_codes[10] . ',0,12.34,0,Test,DA' );
$bulk( 'status', $differences );
review_check( ! $batch['csv']['selected'] && array( 1 ) === $batch['filtered_eligible'] && '12.34' === $batch['rows'][0]['csv_price'], 'Changed offer requires a new selection' );
$bulk( 'apply', $differences + $confirm_offers );
review_check( 1 === $batch['counts']['saved'] && '' === $batch['filter'] && null === $batch['csv']
	&& '21.78' === get_post_meta( $pending_ids[10], Schrack_Price_Approval::APPROVED, true )['price']
	&& 21.78 === (float) get_post_meta( $pending_ids[10], '_price', true ), 'Manual approval from the comparison saves the recalculated price and clears the comparison filter' );
echo "Price review integration checks passed.\n";
