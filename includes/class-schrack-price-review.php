<?php
/** Preview and repair legacy Schrack quotations in short, resumable admin requests. */
defined( 'ABSPATH' ) || exit;

final class Schrack_Price_Review {
	public const ACTION = 'schrack_price_review';
	private const SCAN_LIMIT  = 200;
	private const APPLY_LIMIT = 20;
	private const PAGE_SIZE   = 25;

	private string $table;
	private Schrack_Category_Markup $markup;

	public function __construct( Schrack_Settings $settings ) {
		global $wpdb;
		$this->table  = $wpdb->prefix . 'schrack_price_review';
		$this->markup = new Schrack_Category_Markup( $settings );
	}

	/**
	 * Returns only inconsistencies and unverifiable quotes. The exact same plan
	 * is computed again under a row lock before applying an approved change.
	 */
	public function plan( int $id ): ?array {
		$meta = static fn( string $key ) => get_post_meta( $id, $key, true );
		if ( ! Schrack_Manual_Price::is_supplier_product( $id, array( 'schrack' ) )
			|| $meta( '_edoc_entity_id' ) || $meta( '_telesystem_item_number' )
			|| str_starts_with( strtoupper( (string) $meta( '_sku' ) ), 'TS-' ) ) {
			return null;
		}
		$basis = Schrack_Price_Unit::for_product( $id );
		$unit  = $basis['unit'];
		if ( 1.0 === $unit ) {
			return null;
		}

		$raw     = Schrack_Price_Unit::positive( $meta( '_schrack_purchase_price_raw' ) );
		$cost    = Schrack_Price_Unit::positive( $meta( '_schrack_purchase_price' ) );
		$regular = Schrack_Price_Unit::positive( $meta( '_regular_price' ) );
		$auto    = Schrack_Price_Unit::positive( $meta( Schrack_Manual_Price::META_AUTOMATIC ) );
		$current = Schrack_Price_Unit::positive( $meta( '_price' ) );
		$sku     = trim( (string) $meta( '_sku' ) );
		$item    = trim( (string) $meta( '_schrack_item_number' ) );
		$row     = array(
			'id'       => $id,
			'sku'      => $sku,
			'item'     => $item,
			'name'     => (string) get_post_field( 'post_title', $id, 'raw' ),
			'measure'  => (string) $meta( '_schrack_unit' ),
			'unit'     => $unit,
			'source'   => $basis['source'],
			'raw'      => $raw,
			'cost'     => $cost,
			'old'      => $regular,
			'sync'     => (string) $meta( '_schrack_last_price_sync' ),
			'new_cost' => null,
			'new'      => null,
			'status'   => 'review',
			'reason'   => '',
		);

		if ( null === $unit || $unit < 1 ) {
			$row['reason'] = $basis['error'] ?: 'Lipsește o bază de preț verificabilă. Verifică oferta Schrack.';
		} elseif ( ! $raw || ! $cost || ! $regular ) {
			$row['reason'] = 'Lipsește prețul original, costul sau prețul obișnuit.';
		} else {
			$normalized = Schrack_Price_Unit::cost( $raw, $unit );
			$proposed   = Schrack_Manual_Price::format_price( $this->markup->calculate_sale_price( $normalized, $id ) );
			$already    = abs( $cost - $normalized ) < 0.0000001;
			if ( $already && $regular === (float) $proposed ) {
				return null;
			}

			$row['new_cost'] = $normalized;
			$row['new']      = $proposed;
			if ( $meta( Schrack_Manual_Price::META_PRICE ) !== '' || 'active' === $meta( Schrack_Manual_Price::META_STATUS )
				|| '' !== $meta( '_sale_price' ) || $current !== $regular || $auto !== $regular ) {
				$row['status'] = 'protected';
				$row['reason'] = 'Preț manual, promoție sau preț automat neconfirmat.';
			} elseif ( '' === $sku || ( '' !== $item && $item !== $sku ) ) {
				$row['reason'] = 'Verifică asocierea dintre SKU și codul furnizorului.';
			} elseif ( $already ) {
				// A general markup change does not constitute a price-unit error.
				$unscaled = Schrack_Manual_Price::format_price( $this->markup->calculate_sale_price( $raw, $id ) );
				if ( $regular !== (float) $unscaled ) {
					return null;
				}
			} elseif ( $cost !== $raw ) {
				$row['reason'] = 'Costul diferă atât de oferta originală, cât și de costul unitar.';
			}

			if ( '' === $row['reason'] ) {
				$product = wc_get_product( $id );
				if ( ! $product || ! $product->is_type( 'simple' ) || $product->get_sku( 'edit' ) !== $sku ) {
					$row['reason'] = 'Verifică tipul și codul produsului.';
				} elseif ( (float) $proposed <= 0 || (float) $proposed > $regular ) {
					$row['reason'] = 'Prețul calculat este zero sau mai mare decât prețul curent.';
				} else {
					$row['status'] = 'pending';
					$row['reason'] = $already ? 'Prețul de vânzare este pe lot.' : 'Costul este încă pe lot.';
					$row['vat']    = $this->markup->vat_rate();
				}
			}
		}

		return $row;
	}

	/** The table holds the last preview only. Nothing here is autoloaded or public. */
	private function start(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$this->check( $wpdb->query( "CREATE TABLE IF NOT EXISTS {$this->table} (
			product_id bigint(20) unsigned NOT NULL,
			sku varchar(255) NOT NULL,
			status varchar(16) NOT NULL,
			details longtext NOT NULL,
			PRIMARY KEY (product_id),
			KEY status_id (status,product_id)
		) ENGINE=InnoDB {$collate}" ) );
		$last = $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type='product'" );
		$this->check( $last );
		$this->check( $wpdb->query( "DELETE FROM {$this->table}" ) );
		return array(
			'id'       => wp_generate_uuid4(),
			'revision' => 0,
			'phase'    => 'scan',
			'last'     => (int) $last,
			'cursor'   => 0,
			'scanned'  => 0,
			'started'  => current_time( 'mysql' ),
		);
	}

	private function check( mixed $result ): void {
		global $wpdb;
		if ( false === $result || $wpdb->last_error ) {
			throw new RuntimeException( 'Operația în baza de date a eșuat. Verifică starea înainte de a continua.' );
		}
	}

	private function scan( array &$state ): void {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			 WHERE p.ID > %d AND p.ID <= %d AND p.post_type='product'
			 AND p.post_status NOT IN ('trash','auto-draft')
			 AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id=p.ID AND
			 ((m.meta_key='_schrack_item_number' AND m.meta_value<>'') OR
			  (m.meta_key='_schrack_catalog_source' AND m.meta_value='schrack')))
			 ORDER BY p.ID LIMIT %d",
			$state['cursor'], $state['last'], self::SCAN_LIMIT
		) );
		$this->check( $ids );
		_prime_post_caches( $ids, true, true );
		$deadline = microtime( true ) + 3;
		foreach ( $ids as $id ) {
			$id  = (int) $id;
			$row = $this->plan( $id );
			if ( $row ) {
				$this->check( $wpdb->replace( $this->table, array(
					'product_id' => $id,
					'sku'        => $row['sku'],
					'status'     => $row['status'],
					'details'    => wp_json_encode( $row, JSON_THROW_ON_ERROR ),
				) ) );
			}
			$state['cursor'] = $id;
			++$state['scanned'];
			if ( microtime( true ) >= $deadline ) {
				return;
			}
		}
		if ( count( $ids ) < self::SCAN_LIMIT ) {
			$state['phase'] = 'ready';
		}
	}

	/** Read prices and permission again inside the transaction. Never accept prices from the browser. */
	private function repair( int $id, string $snapshot ): void {
		global $wpdb;
		$this->check( $wpdb->query( 'START TRANSACTION' ) );
		try {
			$this->check( $wpdb->query( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d FOR UPDATE", $id ) ) );
			clean_post_cache( $id );
			wp_cache_delete( $id, 'post_meta' );
			$plan   = $this->plan( $id );
			$status = 'changed';
			if ( 'pending' === ( $plan['status'] ?? '' ) && $snapshot === wp_json_encode( $plan, JSON_THROW_ON_ERROR )
				&& current_user_can( 'edit_post', $id ) && 'product' === get_post_type( $id )
				&& ! in_array( get_post_status( $id ), array( 'trash', 'auto-draft' ), true ) ) {
				$product = wc_get_product( $id );
				$product->update_meta_data( Schrack_Price_Unit::META, $plan['unit'] );
				$product->update_meta_data( '_schrack_purchase_price', $plan['new_cost'] );
				$product->update_meta_data( '_schrack_vat_rate', $plan['vat'] );
				$product->update_meta_data( Schrack_Manual_Price::META_AUTOMATIC, $plan['new'] );
				$product->set_regular_price( $plan['new'] );
				$product->set_price( $plan['new'] );
				// Preserve the raw quote and its actual supplier sync timestamp.
				if ( ! $product->save() ) {
					throw new RuntimeException( 'Prețul salvat nu a putut fi verificat.' );
				}
				wp_cache_delete( $id, 'post_meta' );
				foreach ( array(
					'_regular_price' => $plan['new'], '_price' => $plan['new'],
					Schrack_Manual_Price::META_AUTOMATIC => $plan['new'],
					Schrack_Price_Unit::META => $plan['unit'],
					'_schrack_purchase_price' => $plan['new_cost'],
					'_schrack_purchase_price_raw' => $plan['raw'],
				) as $key => $expected ) {
					$saved = Schrack_Price_Unit::positive( get_post_meta( $id, $key, true ) );
					if ( null === $saved || abs( $saved - (float) $expected ) > 0.0000001 ) {
						throw new RuntimeException( 'Valoarea salvată diferă de previzualizare.' );
					}
				}
				$status = 'fixed';
			}
			$this->check( $wpdb->update( $this->table, array( 'status' => $status ), array( 'product_id' => $id ) ) );
			$this->check( $wpdb->query( 'COMMIT' ) );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			clean_post_cache( $id );
			wc_delete_product_transients( $id );
			$this->check( $wpdb->update( $this->table, array( 'status' => 'failed' ), array( 'product_id' => $id ) ) );
		}
	}

	private function apply( array &$state, int $only ): void {
		global $wpdb;
		if ( Schrack_Attribute_Merge_Job::blocks_imports() || in_array( get_option( Schrack_Product_Importer::STATUS_OPTION, array() )['state'] ?? '', array( 'queued', 'running', 'finalizing' ), true ) ) {
			throw new RuntimeException( 'Așteaptă finalizarea importului sau a unificării atributelor.' );
		}
		$filter = $only ? $wpdb->prepare( 'AND product_id=%d', $only ) : '';
		$batch  = $wpdb->get_results( $wpdb->prepare(
			"SELECT product_id,details FROM {$this->table} WHERE status='pending' {$filter} ORDER BY product_id LIMIT %d", self::APPLY_LIMIT
		) );
		$this->check( $batch );
		if ( $only && ! $batch ) {
			throw new RuntimeException( 'Produsul nu mai este disponibil pentru corectare.' );
		}
		$deadline = microtime( true ) + 3;
		foreach ( $batch as $item ) {
			$this->repair( (int) $item->product_id, $item->details );
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		$remaining = $wpdb->get_var( "SELECT 1 FROM {$this->table} WHERE status='pending' LIMIT 1" );
		$this->check( $remaining );
		$state['phase'] = $remaining ? ( $only ? 'ready' : 'apply' ) : 'done';
	}

	private function view( array $state, string $search, string $filter, int $page ): array {
		global $wpdb;
		$counts = array_fill_keys( array( 'pending', 'protected', 'review', 'fixed', 'changed', 'failed' ), 0 );
		$rows   = array();
		$pages  = 1;
		if ( ! empty( $state['id'] ) ) {
			$groups = $wpdb->get_results( "SELECT status,COUNT(*) AS total FROM {$this->table} GROUP BY status" );
			$this->check( $groups );
			foreach ( $groups as $group ) {
				$counts[ $group->status ] = (int) $group->total;
			}
			$where = '1=1';
			if ( isset( $counts[ $filter ] ) ) {
				$where .= $wpdb->prepare( ' AND status=%s', $filter );
			}
			if ( '' !== $search ) {
				$where .= $wpdb->prepare( ' AND sku LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' );
			}
			$total = $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table} WHERE {$where}" );
			$this->check( $total );
			$pages = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
			$page  = min( $pages, max( 1, $page ) );
			$limit = $wpdb->prepare( 'LIMIT %d OFFSET %d', self::PAGE_SIZE, ( $page - 1 ) * self::PAGE_SIZE );
			$items = $wpdb->get_results( "SELECT status,details FROM {$this->table} WHERE {$where} ORDER BY product_id {$limit}" );
			$this->check( $items );
			foreach ( $items as $item ) {
				$row = json_decode( $item->details, true, 32, JSON_THROW_ON_ERROR );
				$row['status'] = $item->status;
				$rows[] = $row;
			}
		}
		return array( 'state' => $state, 'counts' => $counts, 'rows' => $rows, 'page' => $page, 'pages' => $pages );
	}

	/** A single writer per site. A second tab or duplicate POST cannot advance a newer preview. */
	public function request( array $input ): array {
		global $wpdb;
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) ) {
			throw new RuntimeException( 'Nu ai permisiunea de a verifica prețurile.' );
		}
		$lock = 'schrack-price-' . md5( DB_NAME . $wpdb->prefix );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			throw new RuntimeException( 'Un lot este în curs. Verifică din nou starea.' );
		}
		try {
			wp_cache_delete( self::ACTION, 'options' );
			$state = get_option( self::ACTION, array( 'id' => '', 'phase' => 'idle', 'revision' => 0 ) );
			$op    = $input['operation'] ?? 'status';
			if ( 'status' !== $op ) {
				if ( ( $input['job'] ?? '' ) !== $state['id'] || (int) ( $input['revision'] ?? -1 ) !== $state['revision'] ) {
					throw new RuntimeException( 'Starea s-a schimbat. Verifică rezultatele actuale.' );
				}
				if ( 'preview' === $op ) {
					$state = $this->start();
				} elseif ( 'step' === $op && 'scan' === $state['phase'] ) {
					$this->scan( $state );
				} elseif ( 'step' === $op && 'apply' === $state['phase'] ) {
					$this->apply( $state, 0 );
				} elseif ( in_array( $op, array( 'one', 'apply' ), true ) && 'ready' === $state['phase'] && 'yes' === ( $input['confirm'] ?? '' ) ) {
					$only = 'one' === $op ? absint( $input['product'] ?? 0 ) : 0;
					if ( 'one' === $op && ! $only ) {
						throw new RuntimeException( 'Selectează un produs.' );
					}
					$this->apply( $state, $only );
				} else {
					throw new RuntimeException( 'Finalizează previzualizarea și confirmă operația.' );
				}
				++$state['revision'];
				if ( ! update_option( self::ACTION, $state, false ) ) {
					throw new RuntimeException( 'Progresul nu a putut fi salvat. Verifică starea.' );
				}
			}
			return $this->view(
				$state, sanitize_text_field( $input['search'] ?? '' ),
				sanitize_key( $input['filter'] ?? '' ), max( 1, absint( $input['page'] ?? 1 ) )
			);
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public function ajax(): void {
		if ( ! check_ajax_referer( self::ACTION, 'nonce', false ) || ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => 'Sesiune expirată sau acces restricționat. Verifică autentificarea.' ), 403 );
		}
		try {
			$view = $this->request( wp_unslash( $_POST ) );
		} catch ( RuntimeException $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 409 );
		} catch ( Throwable $error ) {
			wp_send_json_error( array( 'message' => 'Verificarea s-a oprit. Consultă starea înainte de a continua.' ), 500 );
		}
		wp_send_json_success( $view );
	}
}
