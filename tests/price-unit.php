<?php
/** Run php tests/price-unit.php without WordPress, network or supplier credentials. */
define( 'ABSPATH', __DIR__ );
require_once __DIR__ . '/../includes/class-schrack-price-unit.php';
require_once __DIR__ . '/../includes/class-schrack-price-approval.php';
require_once __DIR__ . '/../includes/class-schrack-price-sync.php';

function price_expect( mixed $expected, mixed $got ): void {
	if ( $expected !== $got ) {
		throw new RuntimeException( var_export( array( $expected, $got ), true ) );
	}
}

$sync = ( new ReflectionClass( Schrack_Price_Sync::class ) )->newInstanceWithoutConstructor();
foreach ( array( 'Pretunitar', 'Preț unitar', 'Preţ unitar', 'PRET_UNITAR', 'PriceUnit', 'Pricing Unit' ) as $label ) {
	$feed = json_encode( array( array( 'label' => $label, 'value' => '100,00' ), array( 'label' => 'Vpe', 'value' => '500' ) ) );
	price_expect( 100.0, Schrack_Price_Unit::resolve( '', $feed, 'TEST' )['unit'] );
	price_expect( 100.0, Schrack_Price_Unit::resolve( '0', $feed, 'TEST' )['unit'] );
	price_expect( null, Schrack_Price_Unit::resolve( 1, $feed, 'TEST' )['unit'] );
	price_expect( 4754.0, $sync->extract_price( array( $label => '100', 'Price' => '4754,00' ) ) );
	price_expect( null, $sync->extract_price( array( $label => 100 ) ) );
}
foreach ( array( 0, '0', -1, null, false, array(), '1e100', '100 m', 'per 100' ) as $value ) {
	price_expect( null, Schrack_Price_Unit::positive( $value ) );
}
price_expect( 1.0, Schrack_Price_Unit::resolve( '1', array( 'vpe' => '100' ), '' )['unit'] );
price_expect( null, Schrack_Price_Unit::resolve( '', array( 'Vpe' => 100, 'Unit' => 'm.', 'Name' => '100m' ), '' )['unit'] );
price_expect( null, Schrack_Price_Unit::resolve( '', array( 'Produs' => 'OTHER', 'Pretunitar' => 100 ), 'SKU' )['unit'] );
price_expect( null, Schrack_Price_Unit::resolve( '', array( 'PriceUnit' => 100, 'Pretunitar' => 10 ), 'SKU' )['unit'] );
price_expect( 63.39, Schrack_Price_Unit::cost( 6339, 100 ) );
price_expect( 47.54, Schrack_Price_Unit::cost( 4754, 100 ) );
price_expect( 1.2345, Schrack_Price_Unit::cost( 1234.5, 1000 ) );
$policy = new ReflectionClass( Schrack_Price_Approval::class );
$cables = $policy->getConstant( 'CABLES' );
$uncertain = $policy->getConstant( 'UNCERTAIN' );
price_expect( 13, count( $cables ) );
price_expect( 92, count( $uncertain ) );
price_expect( 105, count( array_unique( array_merge( $cables, $uncertain ) ) ) );
foreach ( array( ' x020302--D ', 'XC150512--', 'HSKF423HB1', 'HSEKU423H1', 'HSKP423HP1', 'IS01121102' ) as $sku ) {
	price_expect( true, '' !== Schrack_Price_Approval::reason( $sku ) );
}
foreach ( array( 'XC070247JZ', 'X070217JZF', 'XC150512-', 'TS-HSEKU423H1' ) as $sku ) {
	price_expect( '', Schrack_Price_Approval::reason( $sku ) );
}
echo "Schrack price-unit checks passed.\n";
