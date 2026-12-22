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
		if ( Schrack_Price_Exclusions::excluded( $id ) || ! Schrack_Manual_Price::is_supplier_product( $id, array( 'schrack' ) )
			|| $meta( '_edoc_entity_id' ) || $meta( '_telesystem_item_number' )
			|| str_starts_with( strtoupper( (string) $meta( '_sku' ) ), 'TS-' ) ) {
			return null;
		}
		$basis = Schrack_Price_Unit::for_product( $id );
		$unit  = $basis['unit'];
		$hold  = Schrack_Price_Approval::hold( $id, $basis );
		if ( 1.0 === $unit && '' === $hold ) {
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

		$protected = $meta( Schrack_Manual_Price::META_PRICE ) !== '' || 'active' === $meta( Schrack_Manual_Price::META_STATUS )
			|| '' !== $meta( '_sale_price' ) || $current !== $regular || $auto !== $regular;
		if ( '' !== $hold ) {
			return $this->held_plan( $row, $hold, $basis['error'], $protected );
		}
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
			if ( $protected ) {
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

	/** Held quotes are never eligible for the ordinary single or bulk correction. */
	private function held_plan( array $row, string $reason, string $error, bool $protected ): array {
		$id       = $row['id'];
		$pending  = get_post_meta( $id, Schrack_Price_Approval::PENDING, true );
		$approved = get_post_meta( $id, Schrack_Price_Approval::APPROVED, true );
		$row['status']    = 'blocked';
		$row['reason']    = $reason;
		$row['can_sign']  = false;
		$row['saved_raw'] = $row['raw'];
		$row['received']  = '';
		if ( is_array( $pending ) ) {
			$row['raw']      = Schrack_Price_Unit::positive( $pending['raw'] ?? null );
			$row['received'] = (string) ( $pending['received'] ?? '' );
		}
		$offer = $pending ?: $approved;
		if ( '' !== $error ) {
			$row['reason'] .= ' ' . $error;
		} elseif ( '' === $row['sku'] || ( '' !== $row['item'] && $row['sku'] !== $row['item'] ) ) {
			$row['reason'] .= ' Verifică corespondența codului cu SKU.';
		} elseif ( $protected || ( ! $row['old'] && ( '' !== get_post_meta( $id, '_regular_price', true ) || '' !== get_post_meta( $id, '_price', true ) ) ) ) {
			$row['reason'] .= ' Preț manual, promoție sau preț automat neconfirmat. Prețul rămâne protejat.';
		} elseif ( ! $row['raw'] || ( null !== $row['unit'] && $row['unit'] < 1 ) ) {
			$row['reason'] .= ' Este necesară o ofertă validă.';
		} elseif ( $offer && ( ! is_array( $offer ) || ( $offer['sku'] ?? '' ) !== $row['sku'] || ( $offer['measure'] ?? '' ) !== $row['measure']
			|| ( isset( $offer['unit'] ) && (float) $offer['unit'] !== $row['unit'] ) ) ) {
			$row['reason'] .= ' Codul sau unitatea s-a schimbat. Sincronizează din nou oferta.';
		} elseif ( ! $pending && isset( $approved['raw'], $approved['price'], $approved['at'], $approved['user'] )
			&& (float) $approved['raw'] === $row['raw'] && (float) $approved['price'] === $row['old']
			&& $row['unit'] && $row['cost'] && abs( $row['cost'] - Schrack_Price_Unit::cost( $row['raw'], $row['unit'] ) ) < 0.0000001 ) {
			$row['status'] = 'approved';
			$row['reason'] = 'Aprobat la ' . $approved['at'] . ' de utilizatorul #' . $approved['user'] . '. O ofertă nouă necesită o nouă aprobare.';
		} else {
			$product = wc_get_product( $id );
			if ( ! $product || ! $product->is_type( 'simple' ) || $product->get_sku( 'edit' ) !== $row['sku'] ) {
				$row['reason'] .= ' Verifică tipul și codul produsului.';
			} else {
				$row['can_sign'] = true;
				if ( $row['unit'] ) {
					$row = $this->calculate_offer( $row, $row['unit'] );
				}
			}
		}
		return $row;
	}

	private function calculate_offer( array $row, float $unit ): array {
		$row['unit']     = $unit;
		$row['new_cost'] = Schrack_Price_Unit::cost( $row['raw'], $unit );
		$row['new']      = Schrack_Manual_Price::format_price( $this->markup->calculate_sale_price( $row['new_cost'], $row['id'] ) );
		$row['vat']      = $this->markup->vat_rate();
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
		$last = $this->catalog_end();
		$this->check( $wpdb->query( "DELETE FROM {$this->table}" ) );
		return array(
			'id'       => wp_generate_uuid4(),
			'revision' => 0,
			'phase'    => 'scan',
			'last'     => $last,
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

	private function catalog_end(): int {
		global $wpdb;
		$last = $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type='product'" );
		$this->check( $last );
		return (int) $last;
	}

	private function catalog_ids( int $after, int $last ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			 WHERE p.ID > %d AND p.ID <= %d AND p.post_type='product'
			 AND p.post_status NOT IN ('trash','auto-draft')
			 AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id=p.ID AND
			 ((m.meta_key='_schrack_item_number' AND m.meta_value<>'') OR
			  (m.meta_key='_schrack_catalog_source' AND m.meta_value='schrack')))
			 ORDER BY p.ID LIMIT %d",
			$after, $last, self::SCAN_LIMIT
		) );
		$this->check( $ids );
		return $ids;
	}

	/** Read current holds and selling prices without creating or replacing a preview. */
	private function export_automatic_exclusions( int $after, int $last ): array {
		if ( ! $after ) {
			$last = $this->catalog_end();
		}
		$ids = $this->catalog_ids( $after, $last );
		_prime_post_caches( $ids, false, true );
		$lines = array();
		foreach ( $ids as $id ) {
			$id       = (int) $id;
			$identity = Schrack_Price_Exclusions::identity( $id );
			if ( ! $identity ) {
				continue;
			}
			$reason = Schrack_Price_Exclusions::automatic_reason( $id );
			if ( '' === $reason ) {
				continue;
			}
			$code = '' !== $identity['sku'] ? $identity['sku'] : $identity['item'];
			// _price includes active promotions. Preserve a genuine zero and leave missing prices blank.
			$price = (string) get_post_meta( $id, '_price', true );
			$lines[] = implode( ',', array(
				Schrack_Price_Exclusions::csv_cell( '' !== $code ? $code : '#' . $id ),
				Schrack_Price_Exclusions::csv_price( $price ),
				Schrack_Price_Exclusions::csv_cell( $reason ),
			) );
		}
		$cursor = (int) end( $ids );
		return array(
			'header'  => 'SKU,' . Schrack_Price_Exclusions::csv_cell( 'Preț actual (' . get_woocommerce_currency() . ')' ) . ',Motivul excluderii',
			'lines'   => $lines,
			'scanned' => count( $ids ),
			'next'    => count( $ids ) === self::SCAN_LIMIT && $cursor < $last ? $cursor : 0,
			'last'    => $last,
		);
	}

	private function scan( array &$state ): void {
		global $wpdb;
		$ids = $this->catalog_ids( $state['cursor'], $state['last'] );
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

	private function save_plan( array $plan, array $approval = array() ): void {
		$id      = $plan['id'];
		$product = wc_get_product( $id );
		$product->update_meta_data( Schrack_Price_Unit::META, $plan['unit'] );
		$product->update_meta_data( '_schrack_purchase_price', $plan['new_cost'] );
		$product->update_meta_data( '_schrack_vat_rate', $plan['vat'] );
		$product->update_meta_data( Schrack_Manual_Price::META_AUTOMATIC, $plan['new'] );
		$product->set_regular_price( $plan['new'] );
		$product->set_price( $plan['new'] );
		if ( $approval ) {
			$product->update_meta_data( Schrack_Price_Approval::APPROVED, $approval );
			$product->delete_meta_data( Schrack_Price_Approval::PENDING );
			if ( $plan['received'] ) {
				$product->update_meta_data( '_schrack_purchase_price_raw', $plan['raw'] );
				$product->update_meta_data( '_schrack_last_price_sync', $plan['received'] );
			}
		}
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
		if ( $approval && ( get_post_meta( $id, Schrack_Price_Approval::APPROVED, true ) !== $approval || get_post_meta( $id, Schrack_Price_Approval::PENDING, true ) ) ) {
			throw new RuntimeException( 'Aprobarea nu a putut fi confirmată.' );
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
				$this->save_plan( $plan );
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

	public static function check_imports(): void {
		if ( Schrack_Attribute_Merge_Job::blocks_imports() || in_array( get_option( Schrack_Product_Importer::STATUS_OPTION, array() )['state'] ?? '', array( 'queued', 'running', 'finalizing' ), true ) ) {
			throw new RuntimeException( 'Așteaptă finalizarea importului sau a unificării atributelor.' );
		}
	}

	private function apply( array &$state, int $only ): void {
		global $wpdb;
		self::check_imports();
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

	/** Show the exact effective price before allowing a manager to approve it. */
	private function inspect_offer( int $id, array $input ): array {
		global $wpdb;
		if ( ! $id || ! current_user_can( 'edit_post', $id ) || 'product' !== get_post_type( $id )
			|| in_array( get_post_status( $id ), array( 'trash', 'auto-draft' ), true ) ) {
			throw new RuntimeException( 'Nu poți aproba acest produs.' );
		}
		$snapshot = $wpdb->get_var( $wpdb->prepare( "SELECT details FROM {$this->table} WHERE product_id=%d AND status='blocked'", $id ) );
		$plan     = $this->plan( $id );
		if ( ! $snapshot || empty( $plan['can_sign'] ) || $snapshot !== wp_json_encode( $plan, JSON_THROW_ON_ERROR ) ) {
			throw new RuntimeException( 'Oferta nu mai poate fi aprobată. Verifică produsul și reia previzualizarea.' );
		}
		if ( null === $plan['unit'] ) {
			$unit = $input['unit'] ?? '';
			if ( ! is_string( $unit ) || ! preg_match( '/^[1-9][0-9]{0,8}$/D', $unit ) ) {
				throw new RuntimeException( 'Introdu cantitatea întreagă confirmată de Schrack.' );
			}
			$plan = $this->calculate_offer( $plan, (float) $unit );
		}
		if ( ! Schrack_Price_Unit::positive( $plan['new'] ) || ! is_finite( $plan['new_cost'] ) ) {
			throw new RuntimeException( 'Prețul calculat nu este valid.' );
		}
		$plan['ticket'] = wp_create_nonce( self::ACTION . $input['job'] . wp_json_encode( $plan, JSON_THROW_ON_ERROR ) );
		return $plan;
	}

	/** Only a blocked offer with an established price unit can be approved from a code list. */
	private function list_offer( int $id ): ?array {
		$product = Schrack_Price_Exclusions::product( $id );
		if ( ! $product ) {
			return null;
		}
		unset( $product['ticket'] );
		$product['current']  = (string) get_post_meta( $id, '_price', true );
		$product['currency'] = get_woocommerce_currency();
		$product['new']      = null;
		if ( $product['excluded'] ) {
			$product['reason'] = 'Exclus manual. Reincluderea se face separat.';
			return $product;
		}
		if ( '' === $product['reason'] ) {
			$product['reason'] = 'Produsul nu are o excludere automată.';
			return $product;
		}
		$plan = $this->plan( $id );
		if ( ! in_array( $plan['status'] ?? '', array( 'blocked', 'approved' ), true ) ) {
			return $product;
		}
		$product['reason']  = $plan['reason'];
		$product['raw']     = $plan['raw'];
		$product['unit']    = $plan['unit'];
		$product['measure'] = $plan['measure'];
		if ( empty( $plan['can_sign'] ) ) {
			return $product;
		}
		if ( null === $plan['unit'] ) {
			$product['reason'] .= ' Confirmă cantitatea prin aprobarea individuală.';
		} elseif ( ! Schrack_Price_Unit::positive( $plan['new'] ) || ! is_finite( $plan['new_cost'] ) ) {
			$product['reason'] .= ' Prețul calculat nu este valid.';
		} else {
			$product['new']  = $plan['new'];
			$product['plan'] = $plan;
		}
		return $product;
	}

	/** The optional snapshot comes only from the manager's saved list, never from POST. */
	private function approve( int $id, array $input, ?string $snapshot = null ): bool {
		global $wpdb;
		self::check_imports();
		$this->check( $wpdb->query( 'START TRANSACTION' ) );
		try {
			$this->check( $wpdb->query( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id=%d FOR UPDATE", $id ) ) );
			clean_post_cache( $id );
			wp_cache_delete( $id, 'post_meta' );
			if ( null !== $snapshot ) {
				$product = $this->list_offer( $id );
				if ( empty( $product['plan'] ) || $snapshot !== wp_json_encode( $product, JSON_THROW_ON_ERROR ) ) {
					$this->check( $wpdb->query( 'ROLLBACK' ) );
					return false;
				}
				$plan = $product['plan'];
			} else {
				$plan = $this->inspect_offer( $id, $input );
				if ( ! is_string( $input['ticket'] ?? null ) || ! hash_equals( $plan['ticket'], $input['ticket'] ) ) {
					throw new RuntimeException( 'Verifică oferta și confirmă prețul calculat înainte de aprobare.' );
				}
			}
			$approval = array(
				'sku'     => $plan['sku'],
				'raw'     => $plan['raw'],
				'unit'    => $plan['unit'],
				'measure' => $plan['measure'],
				'price'   => $plan['new'],
				'user'    => get_current_user_id(),
				'at'      => current_time( 'mysql' ),
			);
			$this->save_plan( $plan, $approval );
			$saved = $this->plan( $id );
			if ( 'approved' !== ( $saved['status'] ?? '' ) ) {
				throw new RuntimeException( 'Prețul aprobat nu a putut fi confirmat.' );
			}
			// A list preview can precede the very first full catalog scan.
			if ( ! empty( get_option( self::ACTION, array() )['id'] ) ) {
				$this->check( $wpdb->update( $this->table, array(
					'status'  => 'approved',
					'details' => wp_json_encode( $saved, JSON_THROW_ON_ERROR ),
				), array( 'product_id' => $id ) ) );
			}
			$this->check( $wpdb->query( 'COMMIT' ) );
			return true;
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			clean_post_cache( $id );
			wc_delete_product_transients( $id );
			throw $error;
		}
	}

	private function view( array $state, string $search, string $filter, int $page ): array {
		global $wpdb;
		$counts = array_fill_keys( array( 'pending', 'blocked', 'approved', 'protected', 'review', 'fixed', 'changed', 'failed' ), 0 );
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

	/** Both individual and list changes invalidate an earlier offer of repair. */
	private function change_exclusion( array $input ): array {
		global $wpdb;
		$product = Schrack_Price_Exclusions::change( $input );
		if ( $product['excluded'] && ! empty( get_option( self::ACTION, array() )['id'] ) ) {
			$this->check( $wpdb->query( $wpdb->prepare(
				"UPDATE {$this->table} SET status='changed' WHERE product_id=%d AND status IN ('pending','blocked')",
				$product['id']
			) ) );
		}
		return $product;
	}

	/** A single writer per site. A second tab or duplicate POST cannot advance a newer preview. */
	public function request( array $input ): array {
		global $wpdb;
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) ) {
			throw new RuntimeException( 'Nu ai permisiunea de a verifica prețurile.' );
		}
		$op = $input['operation'] ?? 'status';
		if ( 'products' === $op ) {
			return Schrack_Price_Exclusions::search( $input );
		}
		if ( 'export_exclusions' === $op ) {
			return ( new Schrack_Price_Exclusion_Batch() )->export( absint( $input['after'] ?? 0 ) );
		}
		if ( 'export_automatic_exclusions' === $op ) {
			return $this->export_automatic_exclusions( absint( $input['after'] ?? 0 ), absint( $input['last'] ?? 0 ) );
		}
		if ( 'product' === $op ) {
			$product = Schrack_Price_Exclusions::product( absint( $input['product'] ?? 0 ) );
			if ( ! $product ) {
				throw new RuntimeException( 'Produsul Schrack nu este disponibil.' );
			}
			return array( 'product' => $product );
		}
		$lock = 'schrack-price-' . md5( DB_NAME . $wpdb->prefix );
		// The catalog preview and code-list panel can request their initial status together.
		$wait = in_array( $op, array( 'status', 'bulk_status', 'bulk_export' ), true ) ? 3 : 0;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,%d)', $lock, $wait ) ) ) {
			throw new RuntimeException( 'Un lot este în curs. Verifică din nou starea.' );
		}
		try {
			wp_cache_delete( self::ACTION, 'options' );
			if ( in_array( $op, array( 'exclude', 'include' ), true ) ) {
				return array( 'product' => $this->change_exclusion( $input ) );
			}
			if ( in_array( $op, array( 'bulk_status', 'bulk_preview', 'bulk_step', 'bulk_apply', 'bulk_export' ), true ) ) {
				return ( new Schrack_Price_Exclusion_Batch() )->request(
					$input, $this->change_exclusion(...), $this->list_offer(...),
					fn( int $id, string $snapshot ): bool => $this->approve( $id, array(), $snapshot )
				);
			}
			$state = get_option( self::ACTION, array( 'id' => '', 'phase' => 'idle', 'revision' => 0 ) );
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
				} elseif ( in_array( $op, array( 'inspect', 'approve' ), true ) && in_array( $state['phase'], array( 'ready', 'done' ), true ) ) {
					$id = absint( $input['product'] ?? 0 );
					if ( 'inspect' === $op ) {
						return array( 'offer' => $this->inspect_offer( $id, $input ) );
					}
					if ( ! $id || 'yes' !== ( $input['confirm'] ?? '' ) ) {
						throw new RuntimeException( 'Confirmă individual oferta selectată.' );
					}
					$this->approve( $id, $input );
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
