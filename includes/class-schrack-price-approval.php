<?php
/** Schrack offers that must never go through automatic pricing or bulk repair. */
defined( 'ABSPATH' ) || exit;

final class Schrack_Price_Approval {
	public const PENDING  = '_schrack_quote_pending';
	public const APPROVED = '_schrack_quote_approved';

	// Exact supplier codes from the December 2026 review. No price or packaging heuristic.
	private const CABLES = array(
		'X020302--D', 'X020303--C', 'X020303--D', 'X020304--C', 'X020304--D', 'XC01140103',
		'XC01140106', 'XC01140112', 'XC020302--', 'XC020303--', 'XC020304--', 'XC142304--',
		'XC150512--',
	);
	private const UNCERTAIN = array(
		'GI5587503-', 'GI5587541-', 'HSEKP822HB', 'HSEKP822HK', 'HSKF423HB1', 'HSKF823HB5',
		'HSKP822HA5', 'HSKP823GA5', 'HVKP423H05', 'X01020404C', 'X150103--C', 'X150103--D',
		'X150103--L', 'XC150102--', 'XC150104--', 'XC150105--', 'XC150109--', 'XC150115--',
		'BSB00115--', 'DTWE095445', 'DTWE165445', 'HSATS516ER', 'HSEKU423H1', 'HSKP423HP1',
		'IS01121102', 'IS211240-A', 'IS506142--', 'LI461060--', 'LID13417--', 'LID14729--',
		'LID15112--', 'LIFS014002', 'LIMT0016--', 'LIMT0025--', 'LITP0041--', 'LIVB0016-E',
		'LIVB0018-E', 'MT326024--', 'MX296730--', 'MY150838B-', 'MZ1ZS230--', 'MZAZAN11--',
		'NLK5U413SC', 'NLKCWPT33S', 'PVI11530-A', 'PVI50011--', 'PVI50013--', 'PVI50014--',
		'PVI50301--', 'PVI50303--', 'PVI50371--', 'PVI50401--', 'PVI50501--', 'PVI50503--',
		'PVI50803--', 'PVI51003--', 'PVI51503--', 'PVI52003--', 'PVI52503--', 'PVI53003--',
		'PVI53303--', 'PVI60401BA', 'PVI60501BA', 'PVI60601BA', 'PVI70301-G', 'PVI70401-G',
		'PVI70501-G', 'PVI70601-G', 'PVI71203-G', 'PVI71503-G', 'PVI7EMAN--', 'ROH291529-',
		'ROH291531-', 'ROLE000078', 'ROLE000079', 'ROLE000080', 'ROLE000081', 'ROLE000082',
		'ROLE000083', 'ROLE000084', 'ROLE000086', 'ROLE000088', 'ROLE000090', 'SR5SAHOS13',
		'SR5SAROK51', 'SR5SARTD59', 'X01150412C', 'X03010203C', 'X150102--C', 'XC01020404',
		'XC170253--', 'XC3060105L',
	);

	public static function reason( string $sku ): string {
		$sku = strtoupper( trim( $sku ) );
		if ( in_array( $sku, self::CABLES, true ) ) {
			return 'Cablu cu ofertă neobișnuit de mare. Confirmă suma și cantitatea la Schrack.';
		}
		if ( in_array( $sku, self::UNCERTAIN, true ) ) {
			return 'Cod cu bază de preț incertă. Verifică oferta Schrack România.';
		}
		return '';
	}

	/** A pending or approved exception stays under manual review across catalog refreshes. */
	public static function hold( int $id, array $basis ): string {
		$reason = self::reason( (string) get_post_meta( $id, '_schrack_item_number', true ) );
		if ( '' === $reason ) {
			$reason = self::reason( (string) get_post_meta( $id, '_sku', true ) );
		}
		if ( '' !== $reason ) {
			return $reason;
		}
		// Keep the missing quantity visible even after the first quote is deferred.
		if ( '' === $basis['error'] && ( null === $basis['unit'] || $basis['unit'] < 1 ) ) {
			return 'Lipsește cantitatea pentru care este valabilă oferta. Verifică lista Schrack.';
		}
		if ( get_post_meta( $id, self::PENDING, true ) || get_post_meta( $id, self::APPROVED, true ) ) {
			return 'Prețul acestui produs necesită aprobare individuală.';
		}
		return '';
	}

	/** Capture a candidate only. Do not change cost, automatic/manual price, lookup or sync date. */
	public static function defer( int $id, array $basis, float $raw ): bool {
		if ( '' === self::hold( $id, $basis ) ) {
			return false;
		}
		$sku  = trim( (string) get_post_meta( $id, '_sku', true ) );
		$item = trim( (string) get_post_meta( $id, '_schrack_item_number', true ) );
		if ( '' === $sku || ( '' !== $item && $sku !== $item ) ) {
			return true;
		}
		// Invalidate an older candidate even if the latest quote is unusable.
		$offer = array(
			'sku'     => $sku,
			'raw'     => is_finite( $raw ) && $raw > 0 ? $raw : null,
			'unit'    => $basis['unit'],
			'measure' => (string) get_post_meta( $id, '_schrack_unit', true ),
		);
		$pending = get_post_meta( $id, self::PENDING, true );
		$last    = $pending ?: get_post_meta( $id, self::APPROVED, true );
		if ( ! is_array( $last ) || array_intersect_key( $last, $offer ) !== $offer ) {
			update_post_meta( $id, self::PENDING, $offer + array( 'received' => current_time( 'mysql' ) ) );
		}
		return true;
	}
}
