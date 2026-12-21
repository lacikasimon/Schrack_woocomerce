<?php
/** Schrack quotation basis, independent of order quantity, packaging and stock. */
defined( 'ABSPATH' ) || exit;

final class Schrack_Price_Unit {
	public const META = '_schrack_price_unit';
	public const KEYS = array( 'pretunitar', 'priceunit', 'pricingunit' );
	private const CONFLICT = '_schrack_price_unit_conflict';

	public static function key( string $name ): string {
		$name = strtr( $name, array( 'ț' => 't', 'ţ' => 't', 'Ț' => 'T', 'Ţ' => 'T' ) );
		return strtolower( (string) preg_replace( '/[^a-z0-9]/i', '', $name ) );
	}

	public static function positive( mixed $value ): ?float {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return null;
		}
		$text = trim( (string) $value );
		if ( ! preg_match( '/^\d+(?:[.,]\d+)?$/D', $text ) ) {
			return null;
		}
		$number = (float) str_replace( ',', '.', $text );
		return is_finite( $number ) && $number > 0 ? $number : null;
	}

	/**
	 * Legacy products may have only the flattened [{label,value}] catalogue.
	 * Do not interpret VPE, the product title or a high price as a divisor.
	 *
	 * @return array{unit:?float,source:string,error:string}
	 */
	public static function resolve( mixed $stored, mixed $raw, string $sku ): array {
		$meta     = self::positive( $stored );
		$feed     = null;
		$invalid  = false;
		$mismatch = false;
		$conflict = false;
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		foreach ( is_array( $raw ) ? $raw : array() as $key => $value ) {
			if ( is_array( $value ) && isset( $value['label'] ) && is_string( $value['label'] ) ) {
				$key   = $value['label'];
				$value = $value['value'] ?? null;
			}
			$key = self::key( (string) $key );
			if ( in_array( $key, array( 'produs', 'sku', 'itemnumber', 'itemno' ), true ) && is_scalar( $value ) && '' !== $sku && '' !== trim( (string) $value ) ) {
				$mismatch = $mismatch || 0 !== strcasecmp( trim( (string) $value ), $sku );
			}
			if ( ! in_array( $key, self::KEYS, true ) ) {
				continue;
			}
			$number = self::positive( $value );
			if ( null === $number ) {
				$invalid = true;
				continue;
			}
			$conflict = $conflict || ( null !== $feed && $number !== $feed );
			$feed     = $number;
		}
		$error = '';
		if ( null !== $feed && $mismatch ) {
			$error = 'Codul din catalog diferă de codul importat.';
		} elseif ( $conflict || ( null !== $meta && null !== $feed && $meta !== $feed ) ) {
			$error = 'Unități de preț contradictorii. Verifică lista Schrack.';
		} elseif ( $invalid || ( null === $meta && null === $feed && ! in_array( $stored, array( '', null ), true ) ) ) {
			$error = 'Unitate de preț nevalidă.';
		}
		return array(
			'unit'   => '' === $error ? ( $meta ?? $feed ) : null,
			'source' => null !== $meta ? 'meta' : ( null !== $feed ? 'catalog' : '' ),
			'error'  => $error,
		);
	}

	private static function read( WC_Product|int $product, string $key ): mixed {
		return $product instanceof WC_Product
			? $product->get_meta( $key, true, 'edit' )
			: get_post_meta( $product, $key, true );
	}

	public static function for_product( WC_Product|int $product ): array {
		if ( self::read( $product, self::CONFLICT ) ) {
			return array( 'unit' => null, 'source' => '', 'error' => 'Catalogul indică o bază diferită sau nevalidă. Prețul anterior este păstrat.' );
		}
		$sku = trim( (string) self::read( $product, '_schrack_item_number' ) );
		if ( '' === $sku ) {
			$sku = $product instanceof WC_Product ? $product->get_sku( 'edit' ) : (string) self::read( $product, '_sku' );
		}
		$basis = self::resolve( self::read( $product, self::META ), self::read( $product, '_schrack_raw_feed_data' ), $sku );
		// If a transfer removed or reset the basis, the prior normalization
		// is evidence of a conflict, never evidence for a guessed divisor.
		if ( '' === $basis['error'] && ( null === $basis['unit'] || 1.0 === $basis['unit'] ) ) {
			$raw  = self::positive( self::read( $product, '_schrack_purchase_price_raw' ) );
			$cost = self::positive( self::read( $product, '_schrack_purchase_price' ) );
			if ( null !== $raw && null !== $cost && $raw !== $cost ) {
				$basis['unit']  = null;
				$basis['error'] = 'Baza de preț nu corespunde costului unitar salvat anterior.';
			}
		}
		return $basis;
	}

	/**
	 * Run before replacing the old raw feed, including on fingerprint hits.
	 * A new quote may change the price, but a change of basis is ambiguous.
	 * Preserve the last known lot and suspend repricing until a matching import.
	 */
	public static function import_basis( WC_Product|int $product, string $sku, array $data ): void {
		$incoming = self::resolve( $data['price_unit'] ?? '', $data['raw_feed_data'] ?? array(), $sku );
		$stored   = self::positive( self::read( $product, self::META ) );
		$previous = $stored;
		if ( null === $previous && $sku === self::read( $product, '_schrack_item_number' ) ) {
			$previous = self::resolve( '', self::read( $product, '_schrack_raw_feed_data' ), $sku )['unit'];
		}
		$unit = $incoming['unit'] ?? $previous;
		$hold = '' !== $incoming['error'] || ( $previous > 1 && $unit !== $previous );
		if ( $hold ) {
			$unit = $previous;
			if ( $product instanceof WC_Product ) {
				$product->update_meta_data( self::CONFLICT, 'yes' );
			} else {
				update_post_meta( $product, self::CONFLICT, 'yes' );
			}
		} elseif ( null !== $incoming['unit'] && self::read( $product, self::CONFLICT ) ) {
			if ( $product instanceof WC_Product ) {
				$product->delete_meta_data( self::CONFLICT );
			} else {
				delete_post_meta( $product, self::CONFLICT );
			}
		}
		if ( null !== $unit && $unit !== $stored ) {
			if ( $product instanceof WC_Product ) {
				$product->update_meta_data( self::META, $unit );
			} else {
				update_post_meta( $product, self::META, $unit );
			}
		}
	}

	/** Always start with the original supplier quote, never a normalized cost. */
	public static function cost( float $raw, float $unit ): float {
		return max( 0.0, $raw ) / $unit;
	}
}
