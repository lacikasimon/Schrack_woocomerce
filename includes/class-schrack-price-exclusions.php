<?php
/** Per-product opt-out, independent of supplier approval and manual selling prices. */
defined( 'ABSPATH' ) || exit;

final class Schrack_Price_Exclusions {
	public const META = '_schrack_price_sync_excluded';
	private const PAGE_SIZE = 10;

	public static function excluded( int $id ): bool {
		return 'yes' === get_post_meta( $id, self::META, true );
	}

	/** Automatic holds remain in force independently of a manual exclusion. */
	public static function automatic_reason( int $id ): string {
		$basis = Schrack_Price_Unit::for_product( $id );
		return $basis['error'] ?: Schrack_Price_Approval::hold( $id, $basis );
	}

	/** Shared by the one-column restore lists and the price reports. */
	public static function csv_cell( string $value ): string {
		// Escape spreadsheet formula prefixes, including the escape marker itself.
		if ( preg_match( "/^['=+@-]/", $value ) ) {
			$value = "'" . $value;
		} elseif ( false === strpbrk( $value, "\",;\r\n\t" ) ) {
			return $value;
		}
		return '"' . str_replace( '"', '""', $value ) . '"';
	}

	/** Preserve zero and the stored decimal precision. Leave unavailable prices blank. */
	public static function csv_price( ?string $price ): string {
		return preg_match( '/^\d+(?:\.\d+)?$/D', $price ?? '' ) ? $price : '';
	}

	/** Filter just the price request. Stock shares the product batch and its cursor. */
	public static function in_batch( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$excluded = $wpdb->get_col( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value='yes' AND post_id IN ({$placeholders})",
			array_merge( array( self::META ), array_values( $ids ) )
		) );
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Nu s-au putut verifica excluderile de preț.' );
		}
		return array_fill_keys( $excluded, true );
	}

	/** Use identical supplier and edit permissions for search, changes and export. */
	public static function identity( int $id ): ?array {
		if ( $id < 1 || 'product' !== get_post_type( $id ) || in_array( get_post_status( $id ), array( 'trash', 'auto-draft' ), true )
			|| ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) || ! current_user_can( 'edit_post', $id )
			|| ! Schrack_Manual_Price::is_supplier_product( $id, array( 'schrack' ) )
			|| get_post_meta( $id, '_edoc_entity_id', true ) || get_post_meta( $id, '_telesystem_item_number', true ) ) {
			return null;
		}
		$sku = trim( (string) get_post_meta( $id, '_sku', true ) );
		if ( str_starts_with( strtoupper( $sku ), 'TS-' ) ) {
			return null;
		}
		$item = trim( (string) get_post_meta( $id, '_schrack_item_number', true ) );
		return array( 'sku' => $sku, 'item' => $item );
	}

	public static function product( int $id ): ?array {
		$identity = self::identity( $id );
		if ( ! $identity ) {
			return null;
		}
		$sku      = $identity['sku'];
		$item     = $identity['item'];
		$excluded = self::excluded( $id );
		return array(
			'id'       => $id,
			'sku'      => '' !== $sku ? $sku : $item,
			'item'     => $item,
			'name'     => (string) get_post_field( 'post_title', $id, 'raw' ),
			'excluded' => $excluded,
			'reason'   => self::automatic_reason( $id ),
			'ticket'   => wp_create_nonce( self::META . wp_json_encode( array( $id, $sku, $item, $excluded ) ) ),
		);
	}

	/** Search the whole Schrack catalog, including products absent from the last preview. */
	public static function search( array $input ): array {
		global $wpdb;
		$term = trim( sanitize_text_field( $input['search'] ?? '' ) );
		$page = max( 1, absint( $input['page'] ?? 1 ) );
		$args = array();
		$where = '';
		if ( 'yes' === ( $input['only'] ?? '' ) ) {
			$where .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} x WHERE x.post_id=p.ID AND x.meta_key=%s AND x.meta_value='yes')";
			$args[] = self::META;
		}
		if ( '' !== $term ) {
			$like = '%' . $wpdb->esc_like( $term ) . '%';
			$where .= " AND (p.post_title LIKE %s OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} s
				WHERE s.post_id=p.ID AND s.meta_key IN ('_sku','_schrack_item_number') AND s.meta_value LIKE %s))";
			$args[] = $like;
			$args[] = $like;
		}
		$args[] = self::PAGE_SIZE + 1;
		$args[] = ( $page - 1 ) * self::PAGE_SIZE;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			WHERE p.post_type='product' AND p.post_status NOT IN ('trash','auto-draft')
			{$where}
			AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id=p.ID AND
				((m.meta_key='_schrack_item_number' AND m.meta_value<>'') OR
				(m.meta_key='_schrack_catalog_source' AND m.meta_value='schrack')))
			AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} e WHERE e.post_id=p.ID AND
				((e.meta_key='_schrack_catalog_source' AND e.meta_value NOT IN ('','schrack')) OR
				(e.meta_key IN ('_edoc_entity_id','_telesystem_item_number') AND e.meta_value<>'') OR
				(e.meta_key='_sku' AND e.meta_value LIKE 'TS-%%')))
			ORDER BY p.ID DESC LIMIT %d OFFSET %d", $args
		) );
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Căutarea produselor Schrack a eșuat.' );
		}
		$more = count( $ids ) > self::PAGE_SIZE;
		$ids  = array_slice( $ids, 0, self::PAGE_SIZE );
		_prime_post_caches( $ids, false, true );
		$rows = array_filter( array_map( array( self::class, 'product' ), $ids ) );
		return array( 'rows' => array_values( $rows ), 'page' => $page, 'more' => $more );
	}

	/** Called under the review writer lock. Never touch a quote, approval or selling price. */
	public static function change( array $input ): array {
		$id = absint( $input['product'] ?? 0 );
		$row = self::product( $id );
		$exclude = 'exclude' === ( $input['operation'] ?? '' );
		if ( ! $row || 'yes' !== ( $input['confirm'] ?? '' ) || ! in_array( $input['operation'] ?? '', array( 'exclude', 'include' ), true )
			|| $exclude === $row['excluded'] || ! is_string( $input['ticket'] ?? null ) || ! hash_equals( $row['ticket'], $input['ticket'] ) ) {
			throw new RuntimeException( 'Produsul sau starea s-a schimbat. Verifică din nou produsul și permisiunile.' );
		}
		$ok = $exclude ? update_post_meta( $id, self::META, 'yes' ) : delete_post_meta( $id, self::META );
		if ( ! $ok || self::excluded( $id ) !== $exclude ) {
			throw new RuntimeException( 'Modificarea excluderii nu a putut fi confirmată.' );
		}
		return self::product( $id );
	}
}
