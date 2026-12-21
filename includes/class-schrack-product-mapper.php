<?php
/**
 * Maps Schrack data to WooCommerce products.
 *
 * @package SchrackWooCommerceSync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Schrack_Product_Mapper {
	/**
	 * Site option registry of dynamically-discovered attribute taxonomy slugs
	 * (beyond the curated Schrack_Attribute_Extractor set), so the shop filter
	 * sidebar can offer them without a hardcoded list.
	 */
	private const DYNAMIC_ATTRIBUTE_REGISTRY_OPTION = 'schrack_wc_sync_dynamic_attributes';

	/**
	 * Increment when normalized catalog data maps to a materially different
	 * WooCommerce representation. This invalidates stored row fingerprints
	 * without tying full-catalog rewrites to unrelated plugin releases.
	 */
	private const CATALOG_FINGERPRINT_VERSION = '2026-07-10-1';

	/**
	 * Settings service.
	 *
	 * @var Schrack_Settings
	 */
	private Schrack_Settings $settings;

	/**
	 * Logger service.
	 *
	 * @var Schrack_Logger
	 */
	private Schrack_Logger $logger;

	/**
	 * Category markup service.
	 *
	 * @var Schrack_Category_Markup
	 */
	private Schrack_Category_Markup $markup;

	/**
	 * Per-request SKU to product ID cache.
	 *
	 * @var array<string,int>
	 */
	private array $sku_product_id_cache = array();

	/**
	 * Per-request source item number to product ID cache.
	 *
	 * @var array<string,int>
	 */
	private array $source_item_product_id_cache = array();

	/**
	 * Per-request category lookup cache.
	 *
	 * @var array<string,int>
	 */
	private array $category_term_cache = array();

	/**
	 * Whether the full product_cat term tree has already been preloaded this request.
	 */
	private bool $category_terms_primed = false;

	/**
	 * Per-request category path assignment cache.
	 *
	 * @var array<string,array<int,int>>
	 */
	private array $category_path_cache = array();

	/**
	 * Per-request extracted-attribute slug to pa_ taxonomy name cache.
	 *
	 * @var array<string,string>
	 */
	private array $attribute_taxonomy_cache = array();

	/**
	 * Per-request "taxonomy:value" to term ID cache for extracted attributes.
	 *
	 * @var array<string,int>
	 */
	private array $attribute_term_cache = array();

	/**
	 * Per-request copy of the dynamic-attribute registry.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $dynamic_attribute_registry_cache = null;

	/** Redirects persisted by the opt-in duplicate-attribute migration. */
	private ?array $merged_attribute_registry_cache = null;

	/**
	 * Per-request normalized image URL to attachment ID cache.
	 *
	 * @var array<string,int>
	 */
	private array $image_attachment_cache = array();

	/**
	 * Constructor.
	 */
	public function __construct( Schrack_Settings $settings, Schrack_Logger $logger, ?Schrack_Category_Markup $markup = null ) {
		$this->settings = $settings;
		$this->logger   = $logger;
		$this->markup   = $markup ?: new Schrack_Category_Markup( $settings );
	}

	/**
	 * Finds a product by SKU.
	 */
	public function find_product_by_sku( string $sku ): int {
		$sku = sanitize_text_field( $sku );

		if ( '' === $sku ) {
			return 0;
		}

		if ( array_key_exists( $sku, $this->sku_product_id_cache ) ) {
			return $this->sku_product_id_cache[ $sku ];
		}

		if ( ! function_exists( 'wc_get_product_id_by_sku' ) ) {
			$this->sku_product_id_cache[ $sku ] = 0;
			return 0;
		}

		$product_id = (int) wc_get_product_id_by_sku( $sku );

		$this->sku_product_id_cache[ $sku ] = $product_id;

		return $product_id;
	}

	/**
	 * Finds a product by source-specific supplier item number.
	 */
	private function find_product_by_source_item_number( string $source, string $item_number ): int {
		global $wpdb;

		$source      = sanitize_key( $source );
		$item_number = sanitize_text_field( trim( $item_number ) );

		if ( '' === $source || '' === $item_number || 'schrack' === $source ) {
			return 0;
		}

		$cache_key = $source . ':' . $item_number;

		if ( array_key_exists( $cache_key, $this->source_item_product_id_cache ) ) {
			return $this->source_item_product_id_cache[ $cache_key ];
		}

		$item_meta_key = $this->source_meta_key( $source, 'item_number' );
		$sql           = "
			SELECT item_meta.post_id
			FROM {$wpdb->postmeta} AS item_meta
			INNER JOIN {$wpdb->posts} AS products
				ON products.ID = item_meta.post_id
			LEFT JOIN {$wpdb->postmeta} AS source_meta
				ON source_meta.post_id = products.ID
				AND source_meta.meta_key = '_schrack_catalog_source'
			WHERE item_meta.meta_key = %s
				AND item_meta.meta_value = %s
				AND (source_meta.meta_value = %s OR source_meta.meta_id IS NULL)
				AND products.post_type IN ('product', 'product_variation')
				AND products.post_status NOT IN ('trash', 'auto-draft')
			ORDER BY item_meta.post_id ASC
			LIMIT 1
		";
		$product_id    = absint( $wpdb->get_var( $wpdb->prepare( $sql, $item_meta_key, $item_number, $source ) ) );

		$this->source_item_product_id_cache[ $cache_key ] = $product_id;

		return $product_id;
	}

	/**
	 * Primes source-specific supplier item number lookups for a batch so each row does
	 * not run its own JOIN query in find_product_by_source_item_number().
	 *
	 * @param array<int,string> $item_numbers Source item numbers.
	 */
	public function prime_product_ids_by_source_item_numbers( string $source, array $item_numbers ): void {
		global $wpdb;

		$source = sanitize_key( $source );

		if ( '' === $source || 'schrack' === $source ) {
			return;
		}

		$item_numbers = array_values(
			array_unique(
				array_filter(
					array_map(
						static fn( mixed $item_number ): string => is_scalar( $item_number ) ? sanitize_text_field( trim( (string) $item_number ) ) : '',
						$item_numbers
					)
				)
			)
		);

		$missing = array();

		foreach ( $item_numbers as $item_number ) {
			$cache_key = $source . ':' . $item_number;

			if ( ! array_key_exists( $cache_key, $this->source_item_product_id_cache ) ) {
				$missing[] = $item_number;
			}
		}

		if ( empty( $missing ) ) {
			return;
		}

		$item_meta_key = $this->source_meta_key( $source, 'item_number' );
		$resolved_ids  = array();

		foreach ( array_chunk( $missing, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$sql          = "
				SELECT item_meta.meta_value AS item_number, item_meta.post_id AS product_id
				FROM {$wpdb->postmeta} AS item_meta
				INNER JOIN {$wpdb->posts} AS products
					ON products.ID = item_meta.post_id
				LEFT JOIN {$wpdb->postmeta} AS source_meta
					ON source_meta.post_id = products.ID
					AND source_meta.meta_key = '_schrack_catalog_source'
				WHERE item_meta.meta_key = %s
					AND item_meta.meta_value IN ({$placeholders})
					AND (source_meta.meta_value = %s OR source_meta.meta_id IS NULL)
					AND products.post_type IN ('product', 'product_variation')
					AND products.post_status NOT IN ('trash', 'auto-draft')
				ORDER BY item_meta.post_id ASC
			";
			$params       = array_merge( array( $item_meta_key ), $chunk, array( $source ) );
			$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$item_number = isset( $row['item_number'] ) ? sanitize_text_field( (string) $row['item_number'] ) : '';
					$product_id  = absint( $row['product_id'] ?? 0 );
					$cache_key   = $source . ':' . $item_number;

					if ( '' !== $item_number && $product_id > 0 && ! array_key_exists( $cache_key, $this->source_item_product_id_cache ) ) {
						$this->source_item_product_id_cache[ $cache_key ] = $product_id;
						$resolved_ids[]                                   = $product_id;
					}
				}
			}

			foreach ( $chunk as $item_number ) {
				$cache_key = $source . ':' . $item_number;

				if ( ! array_key_exists( $cache_key, $this->source_item_product_id_cache ) ) {
					$this->source_item_product_id_cache[ $cache_key ] = 0;
				}
			}
		}

		$this->prime_post_and_meta_cache( $resolved_ids );
	}

	/**
	 * Primes product IDs for a catalog batch so each row does not run its own SKU query.
	 *
	 * @param array<int,string> $skus Product SKUs.
	 */
	public function prime_product_ids_by_skus( array $skus ): void {
		global $wpdb;

		$skus = array_values(
			array_unique(
				array_filter(
					array_map(
						static fn( mixed $sku ): string => is_scalar( $sku ) ? sanitize_text_field( trim( (string) $sku ) ) : '',
						$skus
					)
				)
			)
		);

		$missing = array();

		foreach ( $skus as $sku ) {
			if ( ! array_key_exists( $sku, $this->sku_product_id_cache ) ) {
				$missing[] = $sku;
			}
		}

		if ( empty( $missing ) ) {
			return;
		}

		$resolved_ids = array();
		$lookup_table = isset( $wpdb->wc_product_meta_lookup )
			? (string) $wpdb->wc_product_meta_lookup
			: $wpdb->prefix . 'wc_product_meta_lookup';

		foreach ( array_chunk( $missing, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$sql          = "
				SELECT product_lookup.sku AS sku, product_lookup.product_id AS product_id
				FROM {$lookup_table} AS product_lookup
				INNER JOIN {$wpdb->posts} AS products
					ON products.ID = product_lookup.product_id
				WHERE product_lookup.sku IN ({$placeholders})
					AND products.post_type IN ('product', 'product_variation')
					AND products.post_status NOT IN ('trash', 'auto-draft')
				ORDER BY product_lookup.product_id ASC
			";
			$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $chunk ), ARRAY_A );

			// Older or partially-migrated WooCommerce installs may not have the
			// lookup table yet. Keep imports functional by falling back to postmeta;
			// healthy stores stay on the indexed lookup-table path above.
			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				$sql  = "
					SELECT sku_meta.meta_value AS sku, sku_meta.post_id AS product_id
					FROM {$wpdb->postmeta} AS sku_meta
					INNER JOIN {$wpdb->posts} AS products
						ON products.ID = sku_meta.post_id
					WHERE sku_meta.meta_key = '_sku'
						AND sku_meta.meta_value IN ({$placeholders})
						AND products.post_type IN ('product', 'product_variation')
						AND products.post_status NOT IN ('trash', 'auto-draft')
					ORDER BY sku_meta.post_id ASC
				";
				$rows = $wpdb->get_results( $wpdb->prepare( $sql, $chunk ), ARRAY_A );
			}

			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$sku        = isset( $row['sku'] ) ? sanitize_text_field( (string) $row['sku'] ) : '';
					$product_id = absint( $row['product_id'] ?? 0 );

					if ( '' !== $sku && $product_id > 0 && ! array_key_exists( $sku, $this->sku_product_id_cache ) ) {
						$this->sku_product_id_cache[ $sku ] = $product_id;
						$resolved_ids[]                     = $product_id;
					}
				}
			}

			foreach ( $chunk as $sku ) {
				if ( ! array_key_exists( $sku, $this->sku_product_id_cache ) ) {
					$this->sku_product_id_cache[ $sku ] = 0;
				}
			}
		}

		$this->prime_post_and_meta_cache( $resolved_ids );
	}

	/**
	 * Warms the WordPress post and postmeta object cache for a batch of product IDs
	 * so that wc_get_product() calls later in the same batch hit cache instead of
	 * issuing one post-row query and one meta query per product.
	 *
	 * @param array<int,int> $product_ids Product IDs.
	 */
	private function prime_post_and_meta_cache( array $product_ids ): void {
		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );

		if ( empty( $product_ids ) || ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		foreach ( array_chunk( $product_ids, 500 ) as $chunk ) {
			_prime_post_caches( $chunk, true, true );
		}
	}

	/**
	 * Reads Schrack SKUs for a product batch without loading WooCommerce product objects.
	 *
	 * @param array<int,int> $product_ids Product IDs.
	 * @return array<int,string>
	 */
	public function schrack_skus_by_product_ids( array $product_ids ): array {
		global $wpdb;

		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );

		if ( empty( $product_ids ) ) {
			return array();
		}

		$skus = array();

		foreach ( array_chunk( $product_ids, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql          = "
				SELECT products.ID AS product_id,
					MAX(CASE WHEN meta.meta_key = '_schrack_item_number' THEN meta.meta_value ELSE '' END) AS schrack_sku,
					MAX(CASE WHEN meta.meta_key = '_sku' THEN meta.meta_value ELSE '' END) AS product_sku
				FROM {$wpdb->posts} AS products
				LEFT JOIN {$wpdb->postmeta} AS meta
					ON meta.post_id = products.ID
					AND meta.meta_key IN ('_schrack_item_number', '_sku')
				WHERE products.ID IN ({$placeholders})
					AND products.post_type IN ('product', 'product_variation')
					AND products.post_status NOT IN ('trash', 'auto-draft')
				GROUP BY products.ID
			";
			$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $chunk ), ARRAY_A );

			if ( ! is_array( $rows ) ) {
				continue;
			}

			foreach ( $rows as $row ) {
				$product_id = absint( $row['product_id'] ?? 0 );
				$sku        = isset( $row['schrack_sku'] ) && '' !== trim( (string) $row['schrack_sku'] )
					? (string) $row['schrack_sku']
					: (string) ( $row['product_sku'] ?? '' );
				$sku        = sanitize_text_field( trim( $sku ) );

				if ( $product_id > 0 && '' !== $sku ) {
					$skus[ $product_id ] = $sku;
				}
			}
		}

		return $skus;
	}

	/**
	 * Returns a stable batch of products that have a Schrack item number.
	 *
	 * @return array{product_ids:array<int,int>,total_products:int,batch_start:int}
	 */
	public function schrack_product_batch( int $limit, int $offset ): array {
		global $wpdb;

		$limit  = max( 1, $limit );
		$offset = max( 0, $offset );
		$sql    = "
			SELECT products.ID
			FROM {$wpdb->posts} AS products
			INNER JOIN {$wpdb->postmeta} AS item_meta
				ON item_meta.post_id = products.ID
				AND item_meta.meta_key = '_schrack_item_number'
				AND item_meta.meta_value <> ''
			WHERE products.post_type = 'product'
				AND products.post_status IN ('publish', 'draft', 'private')
			GROUP BY products.ID
			ORDER BY products.ID ASC
			LIMIT %d OFFSET %d
		";
		$product_ids = $wpdb->get_col( $wpdb->prepare( $sql, $limit, $offset ) );
		$total_sql   = "
			SELECT COUNT(DISTINCT products.ID)
			FROM {$wpdb->posts} AS products
			INNER JOIN {$wpdb->postmeta} AS item_meta
				ON item_meta.post_id = products.ID
				AND item_meta.meta_key = '_schrack_item_number'
				AND item_meta.meta_value <> ''
			WHERE products.post_type = 'product'
				AND products.post_status IN ('publish', 'draft', 'private')
		";

		return array(
			'product_ids'    => array_map( 'absint', is_array( $product_ids ) ? $product_ids : array() ),
			'total_products' => (int) $wpdb->get_var( $total_sql ),
			'batch_start'    => $offset,
		);
	}

	/**
	 * Creates or updates a product by SKU.
	 *
	 * @param array<string,mixed> $data Normalized product data.
	 */
	public function upsert( array $data ): int {
		return $this->upsert_product( $data )->get_id();
	}

	/**
	 * Creates or updates a product by SKU and returns the saved product object,
	 * so callers that need to apply further changes (e.g. a second commercial-data
	 * pass) can reuse it instead of reloading via wc_get_product().
	 *
	 * @param array<string,mixed> $data Normalized product data.
	 */
	public function upsert_product( array $data ): WC_Product {
		$sku = isset( $data['sku'] ) ? sanitize_text_field( $this->string_value( $data['sku'] ) ) : '';

		if ( '' === $sku ) {
			throw new InvalidArgumentException( 'SKU is required for Schrack product import.' );
		}

		$product_id = $this->resolve_product_id( $data, $sku );

		if ( $product_id > 0 ) {
			return $this->update_product_object( $product_id, $data );
		}

		return $this->create_product_object( $data );
	}

	/**
	 * Creates or updates a catalog product only when its normalized supplier row
	 * changed since the last successful import.
	 *
	 * The optional callback can apply source-specific values to the in-memory
	 * product before the single save (used by Telesystem commercial data).
	 *
	 * @param callable(WC_Product,bool):mixed|null $before_save Called after core catalog mapping.
	 * @return array{product_id:int,status:string,product:WC_Product|null,callback_result:mixed}
	 */
	public function upsert_product_if_changed( array $data, string $fingerprint, ?callable $before_save = null, bool $persist_fingerprint = true ): array {
		$sku = isset( $data['sku'] ) ? sanitize_text_field( $this->string_value( $data['sku'] ) ) : '';

		if ( '' === $sku ) {
			throw new InvalidArgumentException( 'SKU is required for Schrack product import.' );
		}

		$source     = $this->catalog_source( $data );
		$product_id = $this->resolve_product_id( $data, $sku );
		$meta_key   = $this->catalog_fingerprint_meta_key( $source );

		if ( $product_id > 0 && '' !== $fingerprint ) {
			$stored = (string) get_post_meta( $product_id, $meta_key, true );

			if ( '' !== $stored && hash_equals( $stored, $fingerprint ) ) {
				// A matching fingerprint only describes the input row. Older imports
				// and CSV transfers can lack the persisted pricing basis.
				if ( 'schrack' === $source && Schrack_Manual_Price::is_supplier_product( $product_id, array( 'schrack' ) ) ) {
					Schrack_Price_Unit::import_basis( $product_id, $sku, $data );
				}
				return array(
					'product_id'      => $product_id,
					'status'          => 'unchanged',
					'product'         => null,
					'callback_result' => null,
				);
			}
		}

		$is_new  = $product_id <= 0;

		if ( $is_new && ! class_exists( 'WC_Product_Simple' ) ) {
			throw new RuntimeException( 'WooCommerce product classes are not available.' );
		}

		$product = $is_new ? new WC_Product_Simple() : wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			throw new RuntimeException( 'WooCommerce product was not found.' );
		}

		$this->apply_product_data( $product, $data, $is_new );
		$callback_result = null !== $before_save ? $before_save( $product, $is_new ) : null;

		if ( $persist_fingerprint && '' !== $fingerprint ) {
			$this->set_catalog_fingerprint( $product, $data, $fingerprint );
		}

		$product_id = (int) $product->save();
		$this->remember_product_identity( $product_id, $data, $sku );

		$item_number = $this->source_item_number( $data, $sku );
		$this->logger->debug(
			'catalog',
			( $is_new ? 'Created ' : 'Updated ' ) . $this->catalog_source_label( $source ) . ' product.',
			$item_number,
			array( 'product_id' => $product_id, 'fingerprint' => $persist_fingerprint && '' !== $fingerprint ? 'yes' : 'deferred' )
		);

		return array(
			'product_id'      => $product_id,
			'status'          => $is_new ? 'created' : 'updated',
			'product'         => $product,
			'callback_result' => $callback_result,
		);
	}

	/**
	 * Applies a previously calculated source-specific row fingerprint to an
	 * in-memory product. Exposed for the rare two-save compatibility path where
	 * category-based pricing must see persisted terms before the final save.
	 */
	public function set_catalog_fingerprint( WC_Product $product, array $data, string $fingerprint ): void {
		if ( '' === $fingerprint ) {
			return;
		}

		$product->update_meta_data(
			$this->catalog_fingerprint_meta_key( $this->catalog_source( $data ) ),
			$fingerprint
		);
	}

	/**
	 * Builds a deterministic, versioned fingerprint for normalized catalog data.
	 *
	 * @param array<string,mixed> $context Source/output settings affecting persistence.
	 */
	public function catalog_fingerprint( array $data, array $context = array() ): string {
		$payload = $this->canonical_fingerprint_value(
			array(
				'version' => self::CATALOG_FINGERPRINT_VERSION,
				'context' => $context,
				'data'    => $data,
			)
		);
		$json    = wp_json_encode(
			$payload,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
		);

		return hash( 'sha256', is_string( $json ) ? $json : serialize( $payload ) );
	}

	/**
	 * Resolves an existing catalog product by indexed WooCommerce SKU first,
	 * falling back to a source item number only for legacy supplier migrations.
	 */
	private function resolve_product_id( array $data, string $sku ): int {
		$product_id = $this->find_product_by_sku( $sku );

		if ( $product_id > 0 ) {
			return $product_id;
		}

		$source = $this->catalog_source( $data );

		return $this->find_product_by_source_item_number(
			$source,
			$this->source_item_number( $data, $sku )
		);
	}

	/**
	 * Updates in-memory lookup caches after a successful product save.
	 */
	private function remember_product_identity( int $product_id, array $data, string $sku ): void {
		$source      = $this->catalog_source( $data );
		$item_number = $this->source_item_number( $data, $sku );

		$this->sku_product_id_cache[ $sku ] = $product_id;

		if ( 'schrack' !== $source && '' !== $item_number ) {
			$this->source_item_product_id_cache[ $source . ':' . $item_number ] = $product_id;
		}
	}

	/**
	 * Returns the source-specific row-fingerprint meta key.
	 */
	private function catalog_fingerprint_meta_key( string $source ): string {
		return 'schrack' === $source
			? '_schrack_catalog_fingerprint'
			: '_' . sanitize_key( $source ) . '_catalog_fingerprint';
	}

	/**
	 * Recursively sorts associative arrays while preserving list order.
	 */
	private function canonical_fingerprint_value( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( array_is_list( $value ) ) {
			return array_map( array( $this, 'canonical_fingerprint_value' ), $value );
		}

		ksort( $value, SORT_STRING );

		foreach ( $value as $key => $item ) {
			$value[ $key ] = $this->canonical_fingerprint_value( $item );
		}

		return $value;
	}

	/**
	 * Creates a simple WooCommerce product.
	 *
	 * @param array<string,mixed> $data Normalized product data.
	 */
	public function create_product( array $data ): int {
		return $this->create_product_object( $data )->get_id();
	}

	/**
	 * Creates a simple WooCommerce product and returns the saved product object.
	 *
	 * @param array<string,mixed> $data Normalized product data.
	 */
	private function create_product_object( array $data ): WC_Product {
		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			throw new RuntimeException( 'WooCommerce product classes are not available.' );
		}

		$product = new WC_Product_Simple();
		$this->apply_product_data( $product, $data, true );
		$product_id = $product->save();
		$source      = $this->catalog_source( $data );
		$sku         = sanitize_text_field( $this->string_value( $data['sku'] ?? '' ) );
		$item_number = $this->source_item_number( $data, $sku );
		$item_key    = $source . ':' . $item_number;

		$this->sku_product_id_cache[ $sku ] = (int) $product_id;

		if ( 'schrack' !== $source && '' !== $item_number ) {
			$this->source_item_product_id_cache[ $item_key ] = (int) $product_id;
		}

		$this->logger->debug( 'catalog', 'Created ' . $this->catalog_source_label( $source ) . ' product.', $item_number, array( 'product_id' => $product_id ) );

		return $product;
	}

	/**
	 * Updates an existing product.
	 *
	 * @param int                 $product_id Product ID.
	 * @param array<string,mixed> $data Normalized product data.
	 */
	public function update_product( int $product_id, array $data ): int {
		return $this->update_product_object( $product_id, $data )->get_id();
	}

	/**
	 * Updates an existing product and returns the saved product object.
	 *
	 * @param int                 $product_id Product ID.
	 * @param array<string,mixed> $data Normalized product data.
	 */
	private function update_product_object( int $product_id, array $data ): WC_Product {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			throw new RuntimeException( 'WooCommerce product was not found.' );
		}

		$this->apply_product_data( $product, $data, false );
		$product->save();
		$source      = $this->catalog_source( $data );
		$sku         = sanitize_text_field( $this->string_value( $data['sku'] ?? '' ) );
		$item_number = $this->source_item_number( $data, $sku );
		$item_key    = $source . ':' . $item_number;

		$this->sku_product_id_cache[ $sku ] = $product_id;

		if ( 'schrack' !== $source && '' !== $item_number ) {
			$this->source_item_product_id_cache[ $item_key ] = $product_id;
		}

		$this->logger->debug( 'catalog', 'Updated ' . $this->catalog_source_label( $source ) . ' product.', $item_number, array( 'product_id' => $product_id ) );

		return $product;
	}

	/**
	 * Updates WooCommerce regular price from a Schrack purchase price.
	 */
	public function update_price( int $product_id, float $purchase_price ): float {
		$raw_purchase_price = max( 0.0, $purchase_price );
		$product            = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			throw new RuntimeException( 'WooCommerce product was not found.' );
		}

		if ( ! Schrack_Manual_Price::is_supplier_product( $product, array( 'schrack' ) ) ) {
			return (float) $product->get_price( 'edit' );
		}

		$price_unit = $this->product_price_unit( $product_id, $raw_purchase_price, $product );
		if ( null === $price_unit ) {
			return (float) $product->get_price( 'edit' );
		}
		$purchase_price  = Schrack_Price_Unit::cost( $raw_purchase_price, $price_unit );
		$automatic_price = $this->markup->calculate_sale_price( $purchase_price, $product_id );
		$resolution      = Schrack_Manual_Price::resolve_product( $product, $automatic_price );
		$sale_price      = $resolution['price'];
		$price           = Schrack_Manual_Price::format_price( $sale_price );

		$product->set_regular_price( $price );
		$product->set_price( $price );
		$product->update_meta_data( '_schrack_purchase_price', $purchase_price );
		$product->update_meta_data( '_schrack_purchase_price_raw', $raw_purchase_price );
		$product->update_meta_data( '_schrack_vat_rate', $this->markup->vat_rate() );
		$product->update_meta_data( '_schrack_last_price_sync', current_time( 'mysql' ) );
		$product->save();

		$this->logger->debug(
			'price',
			'Updated WooCommerce price from Schrack purchase price.',
			$product->get_sku(),
			array(
				'product_id'         => $product_id,
				'raw_purchase_price' => $raw_purchase_price,
				'price_unit'         => $price_unit,
				'purchase_price'     => $purchase_price,
				'automatic_price'    => $automatic_price,
				'woocommerce_price'  => $sale_price,
				'manual_active'      => $resolution['manual_active'] ? 'yes' : 'no',
				'manual_overridden'  => $resolution['manual_overridden'] ? 'yes' : 'no',
				'vat_rate'           => $this->markup->vat_rate(),
			)
		);

		return $sale_price;
	}

	/**
	 * Updates price metadata and WooCommerce lookup rows without loading the product object.
	 */
	public function update_price_fast( int $product_id, float $purchase_price ): float {
		if ( ! Schrack_Manual_Price::is_supplier_product( $product_id, array( 'schrack' ) ) ) {
			return (float) get_post_meta( $product_id, '_price', true );
		}

		$raw_purchase_price = max( 0.0, $purchase_price );
		$price_unit         = $this->product_price_unit( $product_id, $raw_purchase_price );
		if ( null === $price_unit ) {
			return (float) get_post_meta( $product_id, '_price', true );
		}
		$purchase_price  = Schrack_Price_Unit::cost( $raw_purchase_price, $price_unit );
		$automatic_price = $this->markup->calculate_sale_price( $purchase_price, $product_id );
		$resolution      = Schrack_Manual_Price::resolve_product_id( $product_id, $automatic_price );
		$sale_price      = $resolution['price'];
		$price           = Schrack_Manual_Price::format_price( $sale_price );

		update_post_meta( $product_id, '_regular_price', $price );
		update_post_meta( $product_id, '_price', $price );
		update_post_meta( $product_id, '_schrack_purchase_price', $purchase_price );
		update_post_meta( $product_id, '_schrack_purchase_price_raw', $raw_purchase_price );
		update_post_meta( $product_id, '_schrack_vat_rate', $this->markup->vat_rate() );
		update_post_meta( $product_id, '_schrack_last_price_sync', current_time( 'mysql' ) );

		$this->update_price_lookup( $product_id, (float) $price );
		$this->clean_product_runtime_cache( $product_id );

		$this->logger->debug(
			'price',
			'Updated WooCommerce price from Schrack purchase price.',
			null,
			array(
				'product_id'         => $product_id,
				'raw_purchase_price' => $raw_purchase_price,
				'price_unit'         => $price_unit,
				'purchase_price'     => $purchase_price,
				'automatic_price'     => $automatic_price,
				'woocommerce_price'   => $sale_price,
				'manual_active'       => $resolution['manual_active'] ? 'yes' : 'no',
				'manual_overridden'   => $resolution['manual_overridden'] ? 'yes' : 'no',
				'vat_rate'           => $this->markup->vat_rate(),
				'update_mode'        => 'fast_meta',
			)
		);

		return $sale_price;
	}

	/**
	 * Recover the quotation basis before computing either an object or a fast
	 * update. Never turn conflicting evidence into a default package price.
	 */
	private function product_price_unit( int $product_id, float $raw, ?WC_Product $product = null ): ?float {
		// Check here too, before a direct update can even stage a supplier quote.
		if ( Schrack_Price_Exclusions::excluded( $product_id ) ) {
			return null;
		}
		$basis = Schrack_Price_Unit::for_product( $product ?? $product_id );
		if ( Schrack_Price_Approval::defer( $product_id, $basis, $raw ) ) {
			return null;
		}
		if ( '' !== $basis['error'] ) {
			$this->logger->warning( 'price', $basis['error'], null, array( 'product_id' => $product_id ) );
			return null;
		}
		if ( 'catalog' === $basis['source'] ) {
			if ( $product ) {
				$product->update_meta_data( Schrack_Price_Unit::META, $basis['unit'] );
			} else {
				update_post_meta( $product_id, Schrack_Price_Unit::META, $basis['unit'] );
			}
		}

		return $basis['unit'];
	}

	/**
	 * Updates WooCommerce stock fields.
	 *
	 * @param int                 $product_id Product ID.
	 * @param array<string,mixed> $stock_data Stock data.
	 */
	public function update_stock( int $product_id, array $stock_data ): float {
		if ( 'yes' !== $this->settings->get( 'stock_handling_enabled', 'yes' ) ) {
			$this->logger->info( 'stock', 'Skipped stock update because stock handling is disabled.', null, array( 'product_id' => $product_id ) );
			return 0.0;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product ) {
			throw new RuntimeException( 'WooCommerce product was not found.' );
		}

		$total_stock = isset( $stock_data['total_stock'] ) ? max( 0, (float) $stock_data['total_stock'] ) : 0.0;

		$product->set_manage_stock( true );
		$product->set_stock_quantity( $total_stock );
		$product->set_stock_status( $total_stock > 0 ? 'instock' : 'outofstock' );
		$product->update_meta_data( '_schrack_last_stock_sync', current_time( 'mysql' ) );
		$product->update_meta_data( '_schrack_stock_breakdown', wp_json_encode( $stock_data['warehouses'] ?? array() ) );
		$product->save();

		$this->logger->debug(
			'stock',
			'Updated WooCommerce stock from Schrack quantities.',
			$product->get_sku(),
			array(
				'product_id'   => $product_id,
				'total_stock'  => $total_stock,
				'stock_source' => $this->settings->get( 'stock_source', 'all' ),
			)
		);

		return $total_stock;
	}

	/**
	 * Updates stock metadata and WooCommerce lookup rows without loading the product object.
	 *
	 * @param int                 $product_id Product ID.
	 * @param array<string,mixed> $stock_data Stock data.
	 */
	public function update_stock_fast( int $product_id, array $stock_data ): float {
		if ( 'yes' !== $this->settings->get( 'stock_handling_enabled', 'yes' ) ) {
			$this->logger->debug( 'stock', 'Skipped stock update because stock handling is disabled.', null, array( 'product_id' => $product_id ) );
			return 0.0;
		}

		$total_stock    = isset( $stock_data['total_stock'] ) ? max( 0, (float) $stock_data['total_stock'] ) : 0.0;
		$stock_quantity = function_exists( 'wc_stock_amount' ) ? wc_stock_amount( $total_stock ) : $total_stock;
		$stock_status   = $total_stock > 0 ? 'instock' : 'outofstock';

		update_post_meta( $product_id, '_manage_stock', 'yes' );
		update_post_meta( $product_id, '_stock', $stock_quantity );
		update_post_meta( $product_id, '_stock_status', $stock_status );
		update_post_meta( $product_id, '_schrack_last_stock_sync', current_time( 'mysql' ) );
		update_post_meta( $product_id, '_schrack_stock_breakdown', wp_json_encode( $stock_data['warehouses'] ?? array() ) );

		$this->update_stock_lookup( $product_id, (float) $stock_quantity, $stock_status );
		$this->update_stock_visibility_term( $product_id, $stock_status );
		$this->clean_product_runtime_cache( $product_id );

		$this->logger->debug(
			'stock',
			'Updated WooCommerce stock from Schrack quantities.',
			null,
			array(
				'product_id'   => $product_id,
				'total_stock'  => $total_stock,
				'stock_source' => $this->settings->get( 'stock_source', 'all' ),
				'update_mode'  => 'fast_meta',
			)
		);

		return $total_stock;
	}

	/**
	 * Preloads all existing product_cat terms into the category lookup cache so
	 * assign_categories() does not run a term_exists() query per new path segment
	 * encountered during a batch. Safe to call multiple times per request; only
	 * queries once.
	 */
	public function prime_category_cache(): void {
		if ( $this->category_terms_primed ) {
			return;
		}

		$this->category_terms_primed = true;

		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);

		if ( ! is_array( $terms ) ) {
			return;
		}

		foreach ( $terms as $term ) {
			if ( ! ( $term instanceof WP_Term ) ) {
				continue;
			}

			$cache_key = $this->category_cache_key( (int) $term->parent, (string) $term->name );

			if ( ! isset( $this->category_term_cache[ $cache_key ] ) ) {
				$this->category_term_cache[ $cache_key ] = (int) $term->term_id;
			}
		}
	}

	/**
	 * Assigns product categories from a category path.
	 *
	 * @param string|array<int,string> $category_path Category path.
	 * @return array<int,int>
	 */
	public function assign_categories( string|array $category_path ): array {
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return array();
		}

		$parts = is_array( $category_path )
			? array_map( static fn ( mixed $part ): string => sanitize_text_field( is_scalar( $part ) ? (string) $part : '' ), $category_path )
			: preg_split( '/\s*(?:>|\/|\|)\s*/', sanitize_text_field( $category_path ) );

		$parts = array_values( array_filter( array_map( 'trim', (array) $parts ) ) );

		if ( empty( $parts ) ) {
			return array();
		}

		$path_key = implode( ' > ', array_map( array( $this, 'category_cache_name' ), $parts ) );

		if ( isset( $this->category_path_cache[ $path_key ] ) ) {
			return $this->category_path_cache[ $path_key ];
		}

		$parent = 0;
		$ids    = array();

		foreach ( $parts as $name ) {
			$cache_key = $this->category_cache_key( $parent, $name );

			if ( isset( $this->category_term_cache[ $cache_key ] ) ) {
				$term_id = $this->category_term_cache[ $cache_key ];
				$ids[]   = $term_id;
				$parent  = $term_id;
				continue;
			}

			$existing = term_exists( $name, 'product_cat', $parent );

			if ( is_wp_error( $existing ) ) {
				continue;
			}

			if ( 0 === $existing || null === $existing ) {
				$created = wp_insert_term( $name, 'product_cat', array( 'parent' => $parent ) );

				if ( is_wp_error( $created ) ) {
					continue;
				}

				$term_id = (int) $created['term_id'];
			} elseif ( is_array( $existing ) ) {
				$term_id = (int) $existing['term_id'];
			} else {
				$term_id = (int) $existing;
			}

			$this->category_term_cache[ $cache_key ] = $term_id;
			$ids[]  = $term_id;
			$parent = $term_id;
		}

		$this->category_path_cache[ $path_key ] = $ids;

		return $ids;
	}

	/**
	 * Applies normalized data to a WooCommerce product.
	 *
	 * @param WC_Product          $product Product object.
	 * @param array<string,mixed> $data Product data.
	 * @param bool                $is_new Whether this is a new product.
	 */
	private function apply_product_data( WC_Product $product, array $data, bool $is_new ): void {
		$source       = $this->catalog_source( $data );
		$source_label = $this->catalog_source_label( $source );
		$sku          = sanitize_text_field( $this->string_value( $data['sku'] ?? '' ) );
		$source_item  = $this->source_item_number( $data, $sku );
		$name         = trim( sanitize_text_field( $this->string_value( $data['name'] ?? '' ) ) );

		if ( $is_new && '' === $name ) {
			$name = $source_label . ' ' . $source_item;
		}

		if ( $is_new ) {
			$product->set_sku( $sku );
			$product->set_status( (string) $this->settings->get( 'publish_status', 'draft' ) );
			$product->set_catalog_visibility( 'visible' );
		} elseif ( 'schrack' !== $source && '' !== $sku && $sku !== (string) $product->get_sku() ) {
			$sku_owner_id = $this->find_product_by_sku( $sku );

			if ( $sku_owner_id <= 0 || $sku_owner_id === absint( $product->get_id() ) ) {
				$product->set_sku( $sku );
			}
		}

		if ( '' !== $name ) {
			$product->set_name( $name );
		}

		if ( $is_new || $this->has_text_value( $data, 'short_description' ) ) {
			$product->set_short_description( wp_kses_post( $this->string_value( $data['short_description'] ?? '' ) ) );
		}

		if ( $is_new || $this->has_text_value( $data, 'description' ) ) {
			$product->set_description( wp_kses_post( $this->string_value( $data['description'] ?? '' ) ) );
		}

		if ( ! empty( $data['category_path'] ) ) {
			$category_ids = $this->assign_categories( is_array( $data['category_path'] ) ? $data['category_path'] : $this->string_value( $data['category_path'] ) );
			if ( ! empty( $category_ids ) ) {
				$product->set_category_ids( $category_ids );
			}
		}

		$product->update_meta_data( '_schrack_catalog_source', $source );
		$this->update_optional_meta( $product, '_schrack_supplier', $data, 'supplier', $is_new );
		if ( 'schrack' === $source ) {
			Schrack_Price_Unit::import_basis( $product, $source_item, $data );
			$product->update_meta_data( '_schrack_item_number', $source_item );
			$this->update_optional_meta( $product, '_schrack_ean', $data, 'ean', $is_new );
			$this->update_optional_meta( $product, '_schrack_manufacturer', $data, 'manufacturer', $is_new );
			$this->update_optional_meta( $product, '_schrack_unit', $data, 'unit', $is_new );
			$this->update_optional_meta( $product, '_schrack_package_quantity', $data, 'package_quantity', $is_new );
			$this->update_optional_meta( $product, '_schrack_catalog_status', $data, 'catalog_status', $is_new );
			$this->update_optional_meta( $product, '_schrack_product_line', $data, 'product_line', $is_new );
		} else {
			$product->update_meta_data( $this->source_meta_key( $source, 'item_number' ), $source_item );
			$this->update_optional_meta( $product, $this->source_meta_key( $source, 'ean' ), $data, 'ean', $is_new );
			$this->update_optional_meta( $product, $this->source_meta_key( $source, 'manufacturer' ), $data, 'manufacturer', $is_new );
			$this->update_optional_meta( $product, $this->source_meta_key( $source, 'unit' ), $data, 'unit', $is_new );
			$this->update_optional_meta( $product, $this->source_meta_key( $source, 'catalog_status' ), $data, 'catalog_status', $is_new );

			$product->delete_meta_data( '_schrack_item_number' );
		}

		$product->update_meta_data( '_schrack_raw_feed_data', wp_json_encode( is_array( $data['raw_feed_data'] ?? null ) ? $data['raw_feed_data'] : array() ) );
		$this->update_product_image_url( $product, $data, $is_new );

		if ( $is_new || ! empty( $data['category_path'] ) ) {
			$category_meta_key = 'schrack' === $source ? '_schrack_raw_category' : $this->source_meta_key( $source, 'raw_category' );
			$product->update_meta_data( $category_meta_key, $this->category_path_label( $data['category_path'] ?? '' ) );
		}

		if ( ! empty( $data['technical_attributes'] ) ) {
			$technical_meta_key = 'schrack' === $source ? '_schrack_technical_attributes' : $this->source_meta_key( $source, 'technical_attributes' );
			$product->update_meta_data( $technical_meta_key, wp_json_encode( $data['technical_attributes'] ) );
		}

		if ( ! empty( $data['documents'] ) && is_array( $data['documents'] ) ) {
			$documents_meta_key = 'schrack' === $source ? '_schrack_documents' : $this->source_meta_key( $source, 'documents' );
			$product->update_meta_data( $documents_meta_key, wp_json_encode( $data['documents'] ) );
		}

		$this->assign_extracted_attributes( $product, $data );
	}

	/**
	 * Assigns both the curated attributes recovered by Schrack_Attribute_Extractor
	 * (IP rating, voltage, wattage, etc.) and any other categorical feed column
	 * (dynamic_technical_attributes -- e.g. Telesystem's per-category "Rezolutie
	 * Megapixel", "Standard WiFi", etc.) as real, global WooCommerce product
	 * attributes (pa_ taxonomies), so they show on the product page and can power
	 * shop filters instead of being buried in an opaque technical_attributes blob.
	 *
	 * Existing attributes (including any set manually or by another source) are
	 * preserved; only these specific taxonomy slots are added or updated.
	 *
	 * @param array<string,mixed> $data Normalized product data.
	 */
	private function assign_extracted_attributes( WC_Product $product, array $data ): void {
		$extracted = is_array( $data['extracted_attributes'] ?? null ) ? $data['extracted_attributes'] : array();
		$dynamic   = $this->normalized_dynamic_attributes( is_array( $data['dynamic_technical_attributes'] ?? null ) ? $data['dynamic_technical_attributes'] : array() );

		if ( empty( $extracted ) && empty( $dynamic ) ) {
			return;
		}

		if ( ! class_exists( 'WC_Product_Attribute' ) || ! function_exists( 'wc_create_attribute' ) ) {
			return;
		}

		$attributes     = $product->get_attributes();
		$position       = count( $attributes );
		$dynamic_slugs  = array();
		$assigned_slugs = array();

		foreach ( $extracted as $slug => $info ) {
			$slug = $this->canonical_attribute_slug( (string) $slug, (string) ( $info['label'] ?? '' ) );
			if ( ! isset( $assigned_slugs[ $slug ] ) && $this->apply_taxonomy_attribute( $attributes, $position, $slug, $info ) ) {
				$assigned_slugs[ $slug ] = true;
			}
		}

		foreach ( $dynamic as $slug => $info ) {
			if ( isset( $assigned_slugs[ $slug ], $this->merged_attribute_registry_cache['slugs'][ $slug ] ) ) {
				continue;
			}
			if ( $this->apply_taxonomy_attribute( $attributes, $position, $slug, $info ) ) {
				$assigned_slugs[ $slug ] = true;
				$dynamic_slugs[ $slug ] = (string) ( $info['label'] ?? $slug );
			}
		}

		$product->set_attributes( $attributes );

		if ( ! empty( $dynamic_slugs ) ) {
			$this->register_dynamic_attributes( $dynamic_slugs );
		}
	}

	/**
	 * Pre-creates every category and pa_ attribute term a batch of catalog
	 * items references, without touching any product. Parallel catalog import
	 * workers each run in their own PHP process, so two workers can otherwise
	 * both encounter the same brand-new category/attribute value at the same
	 * moment and both try to create it -- WordPress has no DB-level unique
	 * constraint stopping that race. Running this sequentially, once, before
	 * any worker starts means every worker afterwards only ever reads an
	 * existing term ID instead of trying to insert one.
	 *
	 * @param array<int,array<string,mixed>> $items Normalized catalog items.
	 */
	public function prime_terms_for_items( array $items ): void {
		$dynamic_slugs = array();

		foreach ( $items as $item ) {
			if ( ! empty( $item['category_path'] ) ) {
				$this->assign_categories( is_array( $item['category_path'] ) ? $item['category_path'] : $this->string_value( $item['category_path'] ) );
			}

			$extracted = is_array( $item['extracted_attributes'] ?? null ) ? $item['extracted_attributes'] : array();
			$dynamic   = $this->normalized_dynamic_attributes( is_array( $item['dynamic_technical_attributes'] ?? null ) ? $item['dynamic_technical_attributes'] : array() );

			if ( empty( $extracted ) && empty( $dynamic ) ) {
				continue;
			}

			if ( ! class_exists( 'WC_Product_Attribute' ) || ! function_exists( 'wc_create_attribute' ) ) {
				continue;
			}

			foreach ( $extracted as $slug => $info ) {
				$this->prime_taxonomy_attribute( (string) $slug, $info );
			}

			foreach ( $dynamic as $slug => $info ) {
				if ( $this->prime_taxonomy_attribute( $slug, $info ) ) {
					$dynamic_slugs[ $slug ] = (string) ( $info['label'] ?? $slug );
				}
			}
		}

		if ( ! empty( $dynamic_slugs ) ) {
			$this->register_dynamic_attributes( $dynamic_slugs );
		}
	}

	/**
	 * Ensures one attribute taxonomy and value term exist without constructing a
	 * throwaway WC_Product_Attribute object during the dispatcher preflight pass.
	 *
	 * @param array{label:string,value:string} $info Attribute label/value.
	 */
	private function prime_taxonomy_attribute( string $slug, array $info ): bool {
		$label = sanitize_text_field( (string) ( $info['label'] ?? Schrack_Attribute_Extractor::label_for_slug( $slug ) ) );
		$value = sanitize_text_field( (string) ( $info['value'] ?? '' ) );

		if ( '' === $value ) {
			return false;
		}

		$taxonomy = $this->ensure_attribute_taxonomy( $slug, $label );

		return '' !== $taxonomy && $this->ensure_attribute_term( $taxonomy, $value ) > 0;
	}

	/**
	 * Remaps raw dynamic technical-attribute entries into taxonomy-ready slugs.
	 * "Culoare"/"Material" labels merge into the same shared color/material
	 * taxonomies Schrack_Attribute_Extractor already uses -- color and material
	 * mean the same thing regardless of supplier or product category. Everything
	 * else keeps its own per-feed-column slug until the administrator explicitly
	 * consolidates that label with merge-attributes. Saved redirects then combine
	 * existing and newly introduced feed columns, retaining the first filled value.
	 *
	 * @param array<string,array{label:string,value:string}> $entries Raw key => {label, value}.
	 * @return array<string,array{label:string,value:string}> Taxonomy slug => {label, value}.
	 */
	private function normalized_dynamic_attributes( array $entries ): array {
		$shared_slugs_by_label = array(
			'culoare'                  => 'color',
			'color'                    => 'color',
			'material'                 => 'material',
			'grad de protectie ip'     => 'ip-rating',
			'grad protectie ip'        => 'ip-rating',
			'ip rating'                => 'ip-rating',
			'tensiune'                 => 'voltage',
			'tensiune nominala'        => 'voltage',
			'putere'                   => 'wattage',
			'curent nominal'           => 'amperage',
			'numar poli'               => 'poles',
			'numar de poli'            => 'poles',
			'capacitate de rupere'     => 'breaking-capacity',
			'temperatura de culoare'   => 'color-temperature',
			'flux luminos'             => 'lumens',
			'curent rezidual'          => 'residual-current',
			'protocol'                 => 'protocol',
			'unghi'                    => 'beam-angle',
			'unghi fascicul'           => 'beam-angle',
		);

		$result = array();

		foreach ( $entries as $key => $info ) {
			$label = trim( (string) ( $info['label'] ?? '' ) );
			$value = trim( (string) ( $info['value'] ?? '' ) );

			if ( '' === $label || '' === $value ) {
				continue;
			}

			$normalized_label = function_exists( 'remove_accents' ) ? remove_accents( $label ) : $label;
			$normalized_label = strtolower( trim( preg_replace( '/[^a-z0-9]+/i', ' ', $normalized_label ) ?? $normalized_label ) );
			$slug             = $shared_slugs_by_label[ $normalized_label ] ?? sanitize_key( (string) $key );
			$slug             = $this->canonical_attribute_slug( $slug, $label );

			if ( '' === $slug || isset( $result[ $slug ] ) ) {
				continue;
			}

			$result[ $slug ] = array(
				'label' => sanitize_text_field( $label ),
				'value' => sanitize_text_field( $value ),
			);
		}

		return $result;
	}

	/**
	 * Ensures the taxonomy/term for one attribute slug exist and assigns it on
	 * the product's in-memory attribute list (by reference). Returns whether the
	 * attribute was actually applied, so callers can track which dynamic slugs
	 * are genuinely in use.
	 *
	 * @param array<string,WC_Product_Attribute> $attributes Product attributes, keyed by taxonomy (by reference).
	 * @param array{label:string,value:string}    $info       Attribute label/value.
	 */
	private function apply_taxonomy_attribute( array &$attributes, int &$position, string $slug, array $info ): bool {
		$label = sanitize_text_field( (string) ( $info['label'] ?? Schrack_Attribute_Extractor::label_for_slug( $slug ) ) );
		$value = sanitize_text_field( (string) ( $info['value'] ?? '' ) );

		if ( '' === $value ) {
			return false;
		}

		$taxonomy = $this->ensure_attribute_taxonomy( $slug, $label );

		if ( '' === $taxonomy ) {
			return false;
		}

		$term_id = $this->ensure_attribute_term( $taxonomy, $value );

		if ( $term_id <= 0 ) {
			return false;
		}

		$attribute = new WC_Product_Attribute();
		$attribute->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
		$attribute->set_name( $taxonomy );
		$attribute->set_options( array( $term_id ) );
		$attribute->set_position( $position++ );
		$attribute->set_visible( true );
		$attribute->set_variation( false );

		$attributes[ $taxonomy ] = $attribute;

		return true;
	}

	/**
	 * Records newly-used dynamic attribute taxonomy slugs in a site option, so
	 * the shop filter sidebar can discover and offer them without a hardcoded
	 * list. Only writes when something actually changed, since this runs once
	 * per product during a sync.
	 *
	 * @param array<string,string> $slugs Taxonomy slug => human label.
	 */
	private function register_dynamic_attributes( array $slugs ): void {
		$registry = $this->dynamic_attribute_registry_cache;

		if ( null === $registry ) {
			$stored   = get_option( self::DYNAMIC_ATTRIBUTE_REGISTRY_OPTION, array() );
			$registry = is_array( $stored ) ? $stored : array();
		}

		if ( ! is_array( $registry ) ) {
			$registry = array();
		}

		$changed = false;

		foreach ( $slugs as $slug => $label ) {
			if ( ! isset( $registry[ $slug ] ) || $registry[ $slug ] !== $label ) {
				$registry[ $slug ] = $label;
				$changed            = true;
			}
		}

		if ( $changed ) {
			update_option( self::DYNAMIC_ATTRIBUTE_REGISTRY_OPTION, $registry, false );
		}

		$this->dynamic_attribute_registry_cache = $registry;
	}

	/**
	 * Finds or creates the global pa_ attribute taxonomy for an extracted
	 * attribute slug, registering it immediately so terms can be attached
	 * within the same request.
	 */
	private function ensure_attribute_taxonomy( string $slug, string $label ): string {
		$slug = $this->canonical_attribute_slug( $slug, $label );
		if ( isset( $this->attribute_taxonomy_cache[ $slug ] ) ) {
			return $this->attribute_taxonomy_cache[ $slug ];
		}

		if ( ! function_exists( 'wc_attribute_taxonomy_name' ) || ! function_exists( 'wc_attribute_taxonomy_id_by_name' ) ) {
			return '';
		}

		$taxonomy     = wc_attribute_taxonomy_name( $slug );
		$attribute_id = wc_attribute_taxonomy_id_by_name( $taxonomy );

		if ( $attribute_id <= 0 ) {
			$result = wc_create_attribute(
				array(
					'name'         => $label,
					'slug'         => $slug,
					'type'         => 'select',
					'order_by'     => 'menu_order',
					'has_archives' => false,
				)
			);

			if ( is_wp_error( $result ) ) {
				$this->logger->warning(
					'catalog',
					'Could not create Schrack attribute taxonomy.',
					null,
					array( 'slug' => $slug, 'error' => $result->get_error_message() )
				);
				$this->attribute_taxonomy_cache[ $slug ] = '';

				return '';
			}

			$this->register_woocommerce_attribute_taxonomies();
		} elseif ( ! taxonomy_exists( $taxonomy ) ) {
			$this->register_woocommerce_attribute_taxonomies();
		}

		$this->attribute_taxonomy_cache[ $slug ] = $taxonomy;

		return $taxonomy;
	}

	/** Reuse the migrated identity instead of recreating a removed feed-column slug. */
	private function canonical_attribute_slug( string $slug, string $label ): string {
		if ( null === $this->merged_attribute_registry_cache ) {
			$stored = get_option( 'schrack_wc_sync_merged_attributes', array() );
			$this->merged_attribute_registry_cache = is_array( $stored ) ? $stored : array();
		}
		$registry  = $this->merged_attribute_registry_cache;
		$label_key = class_exists( 'Schrack_Attribute_Merger' ) ? Schrack_Attribute_Merger::label_key( $label ) : '';
		return (string) ( $registry['slugs'][ $slug ] ?? $registry['labels'][ $label_key ] ?? $slug );
	}

	/**
	 * Re-runs WooCommerce's own attribute taxonomy registration so a taxonomy
	 * created mid-request (after the init hook already ran) is available
	 * immediately for term assignment, without needing a second page load.
	 */
	private function register_woocommerce_attribute_taxonomies(): void {
		if ( class_exists( 'WC_Post_Types' ) && method_exists( 'WC_Post_Types', 'register_taxonomies' ) ) {
			WC_Post_Types::register_taxonomies();
		}
	}

	/**
	 * Finds or creates a term within an attribute taxonomy for one extracted value.
	 */
	private function ensure_attribute_term( string $taxonomy, string $value ): int {
		$cache_key = $taxonomy . ':' . strtolower( $value );

		if ( isset( $this->attribute_term_cache[ $cache_key ] ) ) {
			return $this->attribute_term_cache[ $cache_key ];
		}

		$existing = term_exists( $value, $taxonomy );

		if ( is_wp_error( $existing ) ) {
			$this->attribute_term_cache[ $cache_key ] = 0;

			return 0;
		}

		if ( 0 === $existing || null === $existing ) {
			$created = wp_insert_term( $value, $taxonomy );

			if ( is_wp_error( $created ) ) {
				$this->attribute_term_cache[ $cache_key ] = 0;

				return 0;
			}

			$term_id = (int) $created['term_id'];
		} elseif ( is_array( $existing ) ) {
			$term_id = (int) $existing['term_id'];
		} else {
			$term_id = (int) $existing;
		}

		$this->attribute_term_cache[ $cache_key ] = $term_id;

		return $term_id;
	}

	/**
	 * Keeps WooCommerce price lookup data in sync for fast direct price updates.
	 */
	private function update_price_lookup( int $product_id, float $price ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'wc_product_meta_lookup';

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (product_id, min_price, max_price)
				VALUES (%d, %f, %f)
				ON DUPLICATE KEY UPDATE min_price = VALUES(min_price), max_price = VALUES(max_price)",
				$product_id,
				$price,
				$price
			)
		);
	}

	/**
	 * Keeps WooCommerce stock lookup data in sync for fast direct stock updates.
	 */
	private function update_stock_lookup( int $product_id, float $stock_quantity, string $stock_status ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'wc_product_meta_lookup';

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (product_id, stock_quantity, stock_status)
				VALUES (%d, %f, %s)
				ON DUPLICATE KEY UPDATE stock_quantity = VALUES(stock_quantity), stock_status = VALUES(stock_status)",
				$product_id,
				$stock_quantity,
				$stock_status
			)
		);
	}

	/**
	 * Mirrors WooCommerce's out-of-stock visibility term without a full product save.
	 */
	private function update_stock_visibility_term( int $product_id, string $stock_status ): void {
		if ( ! taxonomy_exists( 'product_visibility' ) ) {
			return;
		}

		if ( 'outofstock' === $stock_status ) {
			wp_set_object_terms( $product_id, 'outofstock', 'product_visibility', true );
			return;
		}

		wp_remove_object_terms( $product_id, 'outofstock', 'product_visibility' );
	}

	/**
	 * Clears the lightweight runtime caches affected by direct product metadata writes.
	 */
	private function clean_product_runtime_cache( int $product_id ): void {
		wp_cache_delete( $product_id, 'post_meta' );
		clean_post_cache( $product_id );

		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}
	}

	/**
	 * Checks whether an optional text value has meaningful content.
	 *
	 * @param array<string,mixed> $data Product data.
	 */
	private function has_text_value( array $data, string $key ): bool {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && '' !== trim( (string) $data[ $key ] );
	}

	/**
	 * Updates optional Schrack metadata without wiping existing values on sparse imports.
	 *
	 * @param array<string,mixed> $data Product data.
	 */
	private function update_optional_meta( WC_Product $product, string $meta_key, array $data, string $data_key, bool $is_new ): void {
		if ( ! $is_new && ! $this->has_text_value( $data, $data_key ) ) {
			return;
		}

		$product->update_meta_data( $meta_key, sanitize_text_field( $this->string_value( $data[ $data_key ] ?? '' ) ) );
	}

	/**
	 * Returns the catalog source for source-specific supplier metadata.
	 *
	 * @param array<string,mixed> $data Product data.
	 */
	private function catalog_source( array $data ): string {
		$source = sanitize_key( $this->string_value( $data['source'] ?? ( $data['catalog_source'] ?? 'schrack' ) ) );

		return '' !== $source ? $source : 'schrack';
	}

	/**
	 * Returns the supplier item number, falling back to the WooCommerce SKU.
	 *
	 * @param array<string,mixed> $data Product data.
	 */
	private function source_item_number( array $data, string $fallback_sku = '' ): string {
		$item_number = isset( $data['source_item_number'] ) && is_scalar( $data['source_item_number'] )
			? sanitize_text_field( trim( (string) $data['source_item_number'] ) )
			: '';

		return '' !== $item_number ? $item_number : sanitize_text_field( trim( $fallback_sku ) );
	}

	/**
	 * Returns a readable source label for fallback product names.
	 */
	private function catalog_source_label( string $source ): string {
		return match ( sanitize_key( $source ) ) {
			'telesystem' => 'Telesystem',
			'edoc' => 'eDoc ERP',
			'schrack'    => 'Schrack',
			default      => ucwords( str_replace( array( '-', '_' ), ' ', sanitize_key( $source ) ) ),
		};
	}

	/**
	 * Builds a source-specific product meta key.
	 */
	private function source_meta_key( string $source, string $suffix ): string {
		$source = sanitize_key( $source );
		$suffix = sanitize_key( $suffix );

		return '_' . ( '' !== $source ? $source : 'catalog' ) . '_' . $suffix;
	}

	/**
	 * Stores the Schrack catalog photo URL without slowing down product creation.
	 *
	 * @param array<string,mixed> $data Product data.
	 */
	private function update_product_image_url( WC_Product $product, array $data, bool $is_new ): void {
		$image_url = isset( $data['image_url'] ) ? $this->normalize_image_url( $this->string_value( $data['image_url'] ) ) : '';
		$source    = $this->catalog_source( $data );

		if ( '' === $image_url && ! $is_new ) {
			return;
		}

		$current_url = $this->normalize_image_url( $this->string_value( $product->get_meta( '_schrack_image_url', true ) ) );

		$product->update_meta_data( '_schrack_image_url', $image_url );

		if ( 'schrack' !== $source ) {
			$product->update_meta_data( $this->source_meta_key( $source, 'image_url' ), $image_url );
		}

		if ( '' !== $image_url && $image_url !== $current_url ) {
			$product->update_meta_data( '_schrack_image_status', 'pending' );
			$product->delete_meta_data( '_schrack_image_error' );
		}
	}

	/**
	 * Imports a stored Schrack catalog photo as the WooCommerce featured image.
	 */
	public function import_product_image( int $product_id ): int {
		$result = $this->import_product_image_with_result( $product_id );

		return absint( $result['attachment_id'] ?? 0 );
	}

	/**
	 * Imports a stored Schrack catalog photo and returns a detailed sync result.
	 *
	 * @return array<string,mixed>
	 */
	public function import_product_image_with_result( int $product_id, array $prefetched_meta = array() ): array {
		global $wpdb;
		if ( 'yes' !== $this->settings->get( 'image_import_enabled', 'yes' ) ) {
			return array( 'status' => 'skipped_disabled', 'attachment_id' => 0 );
		}
		$image_url = $this->normalize_image_url( $this->prefetched_meta_value( $prefetched_meta, '_schrack_image_url', $product_id ) );
		// Bind the operation to the exact URL protected by this lock, including an empty URL.
		$prefetched_meta['_schrack_image_url'] = $image_url;
		if ( '' === $image_url ) {
			return $this->import_product_image_locked( $product_id, $prefetched_meta );
		}
		// Different products can share one supplier photo. Lock before looking it up.
		$lock = 'schrack_image_' . substr( hash( 'sha256', $wpdb->posts . ':' . $image_url ), 0, 48 );
		$acquired = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) );
		if ( null === $acquired ) {
			$error = 'Blocarea descărcării imaginii furnizorului nu este disponibilă.';
			$this->mark_product_image_sync_meta( $product_id, 'failed', $image_url, 0, $error );
			return array( 'status' => 'failed', 'attachment_id' => 0, 'image_url' => $image_url, 'error' => $error );
		}
		if ( '1' !== (string) $acquired ) {
			return array( 'status' => 'deferred_busy', 'attachment_id' => 0, 'image_url' => $image_url );
		}
		try {
			// A negative request cache may predate the other worker's attachment.
			unset( $this->image_attachment_cache[ $image_url ] );
			return $this->import_product_image_locked( $product_id, $prefetched_meta );
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}

	private function import_product_image_locked( int $product_id, array $prefetched_meta ): array {
		if ( 'yes' !== $this->settings->get( 'image_import_enabled', 'yes' ) ) {
			return array(
				'status'        => 'skipped_disabled',
				'attachment_id' => 0,
			);
		}

		if ( ! in_array( get_post_type( $product_id ), array( 'product', 'product_variation' ), true ) ) {
			return array(
				'status'        => 'missing_product',
				'attachment_id' => 0,
				'error'         => 'WooCommerce product was not found.',
			);
		}

		$image_url            = $this->normalize_image_url( $this->prefetched_meta_value( $prefetched_meta, '_schrack_image_url', $product_id ) );
		$imported_url         = $this->normalize_image_url( $this->prefetched_meta_value( $prefetched_meta, '_schrack_imported_image_url', $product_id ) );
		$stored_attachment_id = absint( $this->prefetched_meta_value( $prefetched_meta, '_schrack_image_attachment_id', $product_id ) );
		$thumbnail_id         = absint( $this->prefetched_meta_value( $prefetched_meta, '_thumbnail_id', $product_id ) );
		$sku                  = sanitize_text_field( $this->prefetched_meta_value( $prefetched_meta, '_sku', $product_id ) );

		if ( '' === $sku ) {
			$sku = sanitize_text_field( $this->prefetched_meta_value( $prefetched_meta, '_schrack_item_number', $product_id ) );
		}

		if ( '' === $image_url ) {
			$this->mark_product_image_sync_meta( $product_id, 'missing_url', '', 0 );

			return array(
				'status'        => 'missing_url',
				'attachment_id' => 0,
			);
		}

		if ( $imported_url === $image_url && $this->is_valid_image_attachment( $thumbnail_id ) ) {
			$attachment_id = $thumbnail_id;
			update_post_meta( $product_id, '_schrack_imported_image_url', $image_url );
			$this->mark_attachment_image_source( $attachment_id, $image_url );
			$this->mark_product_image_sync_meta( $product_id, 'already_imported', $image_url, $attachment_id );

			return array(
				'status'        => 'already_imported',
				'attachment_id' => $attachment_id,
				'image_url'     => $image_url,
			);
		}

		if ( $imported_url === $image_url && $this->is_valid_image_attachment( $stored_attachment_id ) ) {
			$this->attach_existing_product_image_meta( $product_id, $stored_attachment_id, $image_url, 'reused_existing', $sku );

			return array(
				'status'        => 'reused_existing',
				'attachment_id' => $stored_attachment_id,
				'image_url'     => $image_url,
			);
		}

		$existing_attachment_id = $this->find_existing_image_attachment( $image_url );

		if ( $existing_attachment_id > 0 ) {
			$this->attach_existing_product_image_meta( $product_id, $existing_attachment_id, $image_url, 'reused_existing', $sku );

			return array(
				'status'        => 'reused_existing',
				'attachment_id' => $existing_attachment_id,
				'image_url'     => $image_url,
			);
		}

		$product_name  = trim( sanitize_text_field( (string) get_post_field( 'post_title', $product_id ) ) );
		$product_name  = '' !== $product_name ? $product_name : ( '' !== $sku ? 'Schrack ' . $sku : 'Schrack product ' . $product_id );
		$attachment_id = $this->sideload_product_image( $image_url, $product_id, $product_name, $sku );

		if ( is_wp_error( $attachment_id ) ) {
			$error = $attachment_id->get_error_message();
			$this->mark_product_image_sync_meta( $product_id, 'failed', $image_url, 0, $error );

			return array(
				'status'        => 'failed',
				'attachment_id' => 0,
				'image_url'     => $image_url,
				'error'         => $error,
			);
		}

		update_post_meta( $product_id, '_thumbnail_id', $attachment_id );
		update_post_meta( $product_id, '_schrack_image_attachment_id', $attachment_id );
		update_post_meta( $product_id, '_schrack_imported_image_url', $image_url );
		$this->mark_attachment_image_source( $attachment_id, $image_url );
		$this->mark_product_image_sync_meta( $product_id, 'imported', $image_url, $attachment_id );

		$this->logger->debug(
			'images',
			'Imported Schrack product image.',
			'' !== $sku ? $sku : null,
			array(
				'image_url'     => $image_url,
				'attachment_id' => $attachment_id,
				'product_id'    => $product_id,
				'update_mode'   => 'fast_meta',
			)
		);

		return array(
			'status'        => 'imported',
			'attachment_id' => $attachment_id,
			'image_url'     => $image_url,
		);
	}

	/**
	 * Reuses a previously imported attachment without downloading it again.
	 */
	private function attach_existing_product_image( WC_Product $product, int $attachment_id, string $image_url, string $status ): void {
		$product->set_image_id( $attachment_id );
		$product->update_meta_data( '_schrack_image_attachment_id', $attachment_id );
		$product->update_meta_data( '_schrack_imported_image_url', $image_url );
		$this->mark_attachment_image_source( $attachment_id, $image_url );
		$this->mark_product_image_sync( $product, $status, $image_url, $attachment_id );
		$product->save();

		$this->logger->debug(
			'images',
			'Reused existing Schrack product image attachment.',
			$product->get_sku(),
			array(
				'image_url'     => $image_url,
				'attachment_id' => $attachment_id,
				'product_id'    => (int) $product->get_id(),
			)
		);
	}

	/**
	 * Reuses an existing image attachment without loading and saving a product object.
	 */
	private function attach_existing_product_image_meta( int $product_id, int $attachment_id, string $image_url, string $status, string $sku = '' ): void {
		update_post_meta( $product_id, '_thumbnail_id', $attachment_id );
		update_post_meta( $product_id, '_schrack_image_attachment_id', $attachment_id );
		update_post_meta( $product_id, '_schrack_imported_image_url', $image_url );
		$this->mark_attachment_image_source( $attachment_id, $image_url );
		$this->mark_product_image_sync_meta( $product_id, $status, $image_url, $attachment_id );
		$this->clean_product_runtime_cache( $product_id );

		$this->logger->debug(
			'images',
			'Reused existing Schrack product image attachment.',
			'' !== $sku ? $sku : null,
			array(
				'image_url'     => $image_url,
				'attachment_id' => $attachment_id,
				'product_id'    => $product_id,
				'update_mode'   => 'fast_meta',
			)
		);
	}

	/**
	 * Finds an existing media-library attachment for a normalized Schrack image URL.
	 */
	private function find_existing_image_attachment( string $image_url ): int {
		$image_url = $this->normalize_image_url( $image_url );

		if ( '' === $image_url ) {
			return 0;
		}

		if ( array_key_exists( $image_url, $this->image_attachment_cache ) ) {
			return $this->image_attachment_cache[ $image_url ];
		}

		$attachment_id = $this->find_attachment_by_source_hash( $image_url );

		if ( $attachment_id > 0 ) {
			$this->image_attachment_cache[ $image_url ] = $attachment_id;
			return $attachment_id;
		}

		$attachment_id = $this->find_legacy_product_attachment_by_url( $image_url );

		$this->image_attachment_cache[ $image_url ] = $attachment_id;

		return $attachment_id;
	}

	/**
	 * Finds attachments imported by current plugin versions.
	 */
	private function find_attachment_by_source_hash( string $image_url ): int {
		global $wpdb;

		$hash = $this->image_source_hash( $image_url );

		if ( '' === $hash ) {
			return 0;
		}

		$attachment_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT source_meta.post_id
				FROM {$wpdb->postmeta} AS source_meta
				INNER JOIN {$wpdb->posts} AS attachments
					ON attachments.ID = source_meta.post_id
				WHERE source_meta.meta_key = '_schrack_image_source_hash'
					AND source_meta.meta_value = %s
					AND attachments.post_type = 'attachment'
					AND attachments.post_status = 'inherit'
				ORDER BY source_meta.post_id ASC
				LIMIT 5",
				$hash
			)
		);

		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = absint( $attachment_id );

			if ( $this->attachment_matches_image_url( $attachment_id, $image_url ) ) {
				return $attachment_id;
			}
		}

		return 0;
	}

	/**
	 * Finds attachments imported by older plugin versions via product meta.
	 */
	private function find_legacy_product_attachment_by_url( string $image_url ): int {
		global $wpdb;

		if ( '' === $image_url ) {
			return 0;
		}

		$attachment_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT CAST(attachment_meta.meta_value AS UNSIGNED)
				FROM {$wpdb->postmeta} AS imported_meta
				INNER JOIN {$wpdb->posts} AS products
					ON products.ID = imported_meta.post_id AND products.post_type = 'product'
				INNER JOIN {$wpdb->postmeta} AS attachment_meta
					ON attachment_meta.post_id = imported_meta.post_id AND attachment_meta.meta_key = '_schrack_image_attachment_id'
				WHERE imported_meta.meta_key = '_schrack_imported_image_url'
					AND imported_meta.meta_value = %s
					AND attachment_meta.meta_value <> ''
				LIMIT 10",
				$image_url
			)
		);

		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = absint( $attachment_id );

			if ( $this->is_valid_image_attachment( $attachment_id ) ) {
				$this->mark_attachment_image_source( $attachment_id, $image_url );
				return $attachment_id;
			}
		}

		return 0;
	}

	/**
	 * Tags an imported attachment so future products can reuse it by URL.
	 */
	private function mark_attachment_image_source( int $attachment_id, string $image_url ): void {
		$image_url = $this->normalize_image_url( $image_url );

		if ( ! $this->is_valid_image_attachment( $attachment_id ) || '' === $image_url ) {
			return;
		}

		update_post_meta( $attachment_id, '_schrack_image_source_url', $image_url );
		update_post_meta( $attachment_id, '_schrack_image_source_hash', $this->image_source_hash( $image_url ) );

		$this->image_attachment_cache[ $image_url ] = $attachment_id;
	}

	/**
	 * Checks whether an attachment is a usable image.
	 */
	private function is_valid_image_attachment( int $attachment_id ): bool {
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return false;
		}

		return function_exists( 'wp_attachment_is_image' )
			? wp_attachment_is_image( $attachment_id )
			: '' !== (string) wp_get_attachment_url( $attachment_id );
	}

	/**
	 * Confirms an attachment was imported from the same normalized image URL.
	 */
	private function attachment_matches_image_url( int $attachment_id, string $image_url ): bool {
		if ( ! $this->is_valid_image_attachment( $attachment_id ) ) {
			return false;
		}

		$stored_url = $this->normalize_image_url( $this->string_value( get_post_meta( $attachment_id, '_schrack_image_source_url', true ) ) );

		return $stored_url === $image_url;
	}

	/**
	 * Builds a stable hash for source image URL lookups.
	 */
	private function image_source_hash( string $image_url ): string {
		$image_url = $this->normalize_image_url( $image_url );

		return '' === $image_url ? '' : hash( 'sha256', $image_url );
	}

	/**
	 * Downloads one remote catalog image into the WordPress media library.
	 */
	private function sideload_product_image( string $image_url, int $product_id, string $product_name, string $sku = '' ): int|WP_Error {
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$default_timeout = max( 5, min( 60, (int) $this->settings->get( 'image_download_timeout', 15 ) ) );
		$timeout         = max( 5, min( 60, (int) apply_filters( 'schrack_wc_sync_image_download_timeout', $default_timeout, $image_url, $product_id ) ) );
		$temp_file = download_url( $image_url, $timeout );

		if ( is_wp_error( $temp_file ) ) {
			$this->logger->warning(
				'images',
				'Failed to download Schrack product image.',
				'' !== $sku ? $sku : null,
				array(
					'image_url' => $image_url,
					'error'     => $temp_file->get_error_message(),
					'product_id' => $product_id,
				)
			);
			return $temp_file;
		}

		$file = array(
			'name'     => $this->image_filename_from_url( $image_url ),
			'tmp_name' => $temp_file,
		);

		$limit_sizes = 'yes' === (string) apply_filters( 'schrack_wc_sync_limit_generated_image_sizes', 'yes', $image_url, $product_id );

		if ( $limit_sizes ) {
			add_filter( 'intermediate_image_sizes_advanced', array( $this, 'limit_generated_image_sizes' ), 10, 2 );
		}

		try {
			$attachment_id = media_handle_sideload( $file, $product_id, $product_name );
		} finally {
			if ( $limit_sizes ) {
				remove_filter( 'intermediate_image_sizes_advanced', array( $this, 'limit_generated_image_sizes' ), 10 );
			}
		}

		if ( is_wp_error( $attachment_id ) ) {
			@unlink( $temp_file );
			$this->logger->warning(
				'images',
				'Failed to attach Schrack product image.',
				'' !== $sku ? $sku : null,
				array(
					'image_url' => $image_url,
					'error'     => $attachment_id->get_error_message(),
					'product_id' => $product_id,
				)
			);
			return $attachment_id;
		}

		return (int) $attachment_id;
	}

	/**
	 * Limits generated image sizes during Schrack imports to the sizes used by product UI.
	 *
	 * @param array<string,array<string,mixed>> $sizes Registered intermediate sizes.
	 * @return array<string,array<string,mixed>>
	 */
	public function limit_generated_image_sizes( array $sizes ): array {
		$preferred = array(
			'thumbnail',
			'medium',
			'woocommerce_thumbnail',
			'woocommerce_single',
			'woocommerce_gallery_thumbnail',
		);
		$limited = array_intersect_key( $sizes, array_flip( $preferred ) );

		if ( count( $limited ) > 1 ) {
			return $limited;
		}

		$allowed = array_merge(
			$preferred,
			array(
				'shop_catalog',
				'shop_single',
				'shop_thumbnail',
			)
		);
		$limited = array_intersect_key( $sizes, array_flip( $allowed ) );

		return empty( $limited ) ? $sizes : $limited;
	}

	/**
	 * Stores image sync bookkeeping on the product.
	 */
	private function mark_product_image_sync( WC_Product $product, string $status, string $image_url, int $attachment_id = 0, string $error = '' ): void {
		$product->update_meta_data( '_schrack_last_image_sync', current_time( 'mysql' ) );
		$product->update_meta_data( '_schrack_last_image_attempt_ts', time() );
		$product->update_meta_data( '_schrack_image_status', sanitize_key( $status ) );

		if ( '' !== $image_url ) {
			$product->update_meta_data( '_schrack_image_url', $image_url );
		}

		if ( $attachment_id > 0 ) {
			$product->update_meta_data( '_schrack_image_attachment_id', $attachment_id );
		}

		if ( '' !== $error ) {
			$product->update_meta_data( '_schrack_image_error', sanitize_text_field( $error ) );
		} else {
			$product->delete_meta_data( '_schrack_image_error' );
		}
	}

	/**
	 * Stores image sync bookkeeping directly on product meta.
	 */
	private function mark_product_image_sync_meta( int $product_id, string $status, string $image_url, int $attachment_id = 0, string $error = '' ): void {
		update_post_meta( $product_id, '_schrack_last_image_sync', current_time( 'mysql' ) );
		update_post_meta( $product_id, '_schrack_last_image_attempt_ts', time() );
		update_post_meta( $product_id, '_schrack_image_status', sanitize_key( $status ) );

		if ( '' !== $image_url ) {
			update_post_meta( $product_id, '_schrack_image_url', $image_url );
		}

		if ( $attachment_id > 0 ) {
			update_post_meta( $product_id, '_schrack_image_attachment_id', $attachment_id );
		}

		if ( '' !== $error ) {
			update_post_meta( $product_id, '_schrack_image_error', sanitize_text_field( $error ) );
		} else {
			delete_post_meta( $product_id, '_schrack_image_error' );
		}

		$this->clean_product_runtime_cache( $product_id );
	}

	/**
	 * Reads a prefetched product meta value, falling back to get_post_meta when needed.
	 *
	 * @param array<string,mixed> $prefetched_meta Prefetched meta values.
	 */
	private function prefetched_meta_value( array $prefetched_meta, string $key, int $product_id ): string {
		if ( array_key_exists( $key, $prefetched_meta ) && is_scalar( $prefetched_meta[ $key ] ) ) {
			return (string) $prefetched_meta[ $key ];
		}

		return $this->string_value( get_post_meta( $product_id, $key, true ) );
	}

	/**
	 * Normalizes an image URL stored in catalog data or product meta.
	 */
	private function normalize_image_url( string $image_url ): string {
		$image_url = html_entity_decode( trim( $image_url ), ENT_QUOTES );

		if ( '' === $image_url ) {
			return '';
		}

		if ( preg_match( '/\bsrc=[\'"]([^\'"]+)[\'"]/i', $image_url, $matches ) ) {
			$image_url = $matches[1];
		} elseif ( preg_match( '/https?:\/\/[^\s,;"\'<>|]+/i', $image_url, $matches ) ) {
			$image_url = $matches[0];
		} elseif ( str_starts_with( $image_url, '//' ) ) {
			$image_url = 'https:' . $image_url;
		}

		$image_url = esc_url_raw( $image_url );

		if ( preg_match( '/^http:\/\//i', $image_url ) ) {
			$image_url = 'https://' . substr( $image_url, 7 );
		}

		return $image_url;
	}

	/**
	 * Builds a stable media filename from a Schrack image URL.
	 */
	private function image_filename_from_url( string $image_url ): string {
		$path     = (string) wp_parse_url( $image_url, PHP_URL_PATH );
		$filename = sanitize_file_name( wp_basename( $path ) );

		return '' !== $filename ? $filename : 'schrack-product-image.jpg';
	}

	/**
	 * Formats a category path for metadata without array-to-string notices.
	 */
	private function category_path_label( mixed $category_path ): string {
		if ( is_array( $category_path ) ) {
			$parts = array_map(
				static fn ( mixed $part ): string => sanitize_text_field( is_scalar( $part ) ? (string) $part : '' ),
				$category_path
			);

			return implode( ' > ', array_values( array_filter( array_map( 'trim', $parts ) ) ) );
		}

		return sanitize_text_field( $this->string_value( $category_path ) );
	}

	/**
	 * Builds a cache key for one category level.
	 */
	private function category_cache_key( int $parent_id, string $name ): string {
		return $parent_id . '|' . $this->category_cache_name( $name );
	}

	/**
	 * Normalizes category names for per-request cache keys.
	 */
	private function category_cache_name( string $name ): string {
		$name = trim( $name );

		if ( function_exists( 'remove_accents' ) ) {
			$name = remove_accents( $name );
		}

		$name = strtolower( $name );
		$name = preg_replace( '/\s+/', ' ', $name );

		return null === $name ? '' : $name;
	}

	/**
	 * Safely converts scalar input to a string.
	 */
	private function string_value( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
