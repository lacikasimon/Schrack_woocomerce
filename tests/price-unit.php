<?php
/** Run php tests/price-unit.php without WordPress, network or supplier credentials. */
define( 'ABSPATH', __DIR__ );
require_once __DIR__ . '/../includes/class-schrack-price-unit.php';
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
echo "Schrack price-unit checks passed.\n";
