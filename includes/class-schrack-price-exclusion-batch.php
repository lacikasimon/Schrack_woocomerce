<?php
/** Per-manager preview and resumable changes to exclusions and held offers by SKU. */
defined( 'ABSPATH' ) || exit;

final class Schrack_Price_Exclusion_Batch {
	private const SCAN_SIZE = 100;
	private const MAX_ROWS  = 10000;
	private const MAX_BYTES = 1048576;
	private const SAVE_SIZE = 20;
	private const PAGE_SIZE = 25;
	private const CSV_CHANGED = 'csv_changed';
	private const STATUSES  = array( 'scan', 'pending', 'unchanged', 'ineligible', 'unselected', 'duplicate', 'missing', 'ambiguous', 'restricted', 'saved', 'stale', 'failed' );
	private string $table;
	private int $owner;

	public function __construct() {
		global $wpdb;
		$this->owner = get_current_user_id();
		$this->table = $wpdb->prefix . 'schrack_price_exclusion_list';
	}

	private function check( mixed $result ): mixed {
		global $wpdb;
		if ( false === $result || $wpdb->last_error ) {
			throw new RuntimeException( 'Lista nu a putut fi procesată. Verifică starea înainte de a continua.' );
		}
		return $result;
	}

	/** Compare the marked proposal exactly, allowing decimal commas and trailing zeros. */
	private static function csv_amount( string $value ): string {
		$amount = Schrack_Price_Exclusions::csv_price( str_replace( ',', '.', trim( $value ) ) );
		return str_contains( $amount, '.' ) ? rtrim( rtrim( $amount, '0' ), '.' ) : $amount;
	}

	/** Only the proposal in column three can be marked. Older reports supply SKUs only. */
	private static function approval_currency( array $header ): ?string {
		$columns = count( $header );
		if ( 5 === $columns && preg_match( '/^Preț propus inițial \(.+\)$/D', $header[1] )
			&& preg_match( '/^Preț propus acum \((.+)\)$/D', $header[2], $currency )
			&& 'Diferență CSV (%)' === $header[3] && 'Aprobare nouă' === $header[4] ) {
			return $currency[1];
		}
		if ( preg_match( '/^Preț actual \((.+)\)$/D', $header[1] ?? '', $currency ) ) {
			if ( 3 === $columns && 'Motivul excluderii' === $header[2] ) {
				return null;
			}
			if ( ( 5 === $columns || ( 6 === $columns && 'Aprobare' === $header[5] ) )
				&& "Preț nou propus ({$currency[1]})" === $header[2]
				&& 'Variație (%)' === $header[3] && 'Motivul excluderii' === $header[4] ) {
				return 6 === $columns ? $currency[1] : null;
			}
		}
		throw new RuntimeException( 'Păstrează antetul original al raportului CSV.' );
	}

	private static function parse_codes( string $text, string $mode ): array {
		$text   = preg_replace( '/^\xEF\xBB\xBF/', '', $text );
		$codes  = array();
		$csv    = null;
		$lines  = preg_split( '/[\r\n]+/', $text, self::MAX_ROWS + 2, PREG_SPLIT_NO_EMPTY );
		$report = preg_match( '/^"?SKU"?([,;\t])"?Preț (?:actual|propus) /D', $lines[0] ?? '', $match );
		if ( $report ) {
			if ( 'approve' !== $mode ) {
				throw new RuntimeException( 'Pentru raportul CSV alege aprobarea ofertelor.' );
			}
			$header = str_getcsv( array_shift( $lines ), $match[1], '"', '' );
			$columns = count( $header );
			$currency = self::approval_currency( $header );
			if ( null !== $currency ) {
				$csv = array( 'currency' => $currency, 'prices' => array(), 'marked' => 0, 'selected' => array(), 'changed' => array() );
			}
		}
		foreach ( $lines as $line ) {
			if ( $report || preg_match( '/^"(?:[^"]++|"")*"$/D', $line ) ) {
				// Neither the exported price nor the explanation is a code or a price instruction.
				$cells = str_getcsv( $line, $report ? $match[1] : ',', '"', '' );
				if ( $report && ( $columns !== count( $cells ) || '' === trim( $cells[0] ) ) ) {
					throw new RuntimeException( 'Verifică formatul raportului CSV.' );
				}
				$code = $cells[0];
				$codes[] = preg_match( "/^'['=+@-]/", $code ) ? substr( $code, 1 ) : $code;
				if ( null !== $csv ) {
					$mark = strtoupper( trim( $cells[ $columns - 1 ] ) );
					if ( in_array( $mark, array( 'DA', 'IGEN', 'X', '1' ), true ) ) {
						++$csv['marked'];
						$csv['prices'][ count( $codes ) ] = self::csv_amount( $cells[2] );
					} elseif ( ! in_array( $mark, array( '', 'NU', 'NEM', '0' ), true ) ) {
						throw new RuntimeException( sprintf( 'Marcaj nevalid la poziția %d. În ultima coloană scrie DA, IGEN, X sau 1 pentru selectare ori lasă celula goală.', count( $codes ) ) );
					}
				}
			} else {
				// Keep accepting simple pasted lists with multiple codes per line.
				$fields = preg_split( '/[,;\t]+/', $line, self::MAX_ROWS + 1, PREG_SPLIT_NO_EMPTY );
				array_push( $codes, ...$fields );
			}
			if ( count( $codes ) > self::MAX_ROWS ) {
				throw new RuntimeException( 'Lista depășește 10.000 de poziții. Împarte codurile în mai multe liste.' );
			}
		}
		return array( $codes, $csv );
	}

	/** Read-only keyset pagination. Never export approval-only holds or the last preview. */
	public function export( int $after ): array {
		global $wpdb;
		$ids = $this->check( $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta}
			WHERE meta_key=%s AND meta_value='yes' AND post_id>%d
			ORDER BY post_id LIMIT %d",
			Schrack_Price_Exclusions::META, $after, self::SCAN_SIZE + 1
		) ) );
		$more = count( $ids ) > self::SCAN_SIZE;
		$ids  = array_slice( $ids, 0, self::SCAN_SIZE );
		_prime_post_caches( $ids, false, true );
		$options = array();
		$lookup  = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			$identity = Schrack_Price_Exclusions::identity( $id );
			if ( ! $identity || ! Schrack_Price_Exclusions::excluded( $id ) ) {
				continue;
			}
			$options[ $id ] = array();
			foreach ( $identity as $code ) {
				if ( '' !== $code && strlen( $code ) <= 255 && ! preg_match( '/[\x00-\x1F\x7F]/', $code ) ) {
					$options[ $id ][] = $code;
					$lookup[] = $code;
				}
			}
		}
		// Prefer the WooCommerce SKU. Fall back to an unambiguous supplier code.
		$matches = $lookup ? $this->matches( array_unique( $lookup ) ) : array();
		$codes   = array();
		$skipped = array();
		foreach ( $options as $id => $choices ) {
			foreach ( $choices as $code ) {
				$found = $matches[ strtoupper( $code ) ] ?? array();
				if ( 1 === count( $found ) && isset( $found[ $id ] ) ) {
					$codes[] = Schrack_Price_Exclusions::csv_cell( $code );
					continue 2;
				}
			}
			$skipped[] = $id;
		}
		return array(
			'codes'    => $codes,
			'skipped'  => $skipped,
			'next'     => $more ? (int) end( $ids ) : 0,
			'maxRows'  => self::MAX_ROWS,
			'maxBytes' => self::MAX_BYTES,
		);
	}

	/** Preserve punctuation and leading zeros. Never turn malformed input into a different SKU. */
	private function start( array $input ): array {
		global $wpdb;
		$mode = $input['mode'] ?? '';
		$text = $input['codes'] ?? '';
		if ( ! in_array( $mode, array( 'exclude', 'include', 'approve' ), true ) || ! is_string( $text ) || strlen( $text ) > self::MAX_BYTES ) {
			throw new RuntimeException( 'Alege operația și introdu o listă de maximum 1 MB.' );
		}
		[ $codes, $csv ] = self::parse_codes( $text, $mode );
		$rows  = array();
		$seen  = array();
		foreach ( $codes as $code ) {
			$code = trim( $code, ' ' );
			if ( '' === $code ) {
				continue;
			}
			if ( strlen( $code ) > 255 || preg_match( '/[\x00-\x1F\x7F]/', $code ) ) {
				throw new RuntimeException( 'Folosește cel mult 10.000 de coduri, fiecare de maximum 255 de octeți, fără caractere de control.' );
			}
			$key = strtoupper( $code );
			$rows[] = array( $code, isset( $seen[ $key ] ) ? 'duplicate' : 'scan' );
			$seen[ $key ] = true;
		}
		if ( ! $rows ) {
			throw new RuntimeException( 'Introdu cel puțin un cod de produs.' );
		}

		$collate = $wpdb->get_charset_collate();
		$this->check( $wpdb->query( "CREATE TABLE IF NOT EXISTS {$this->table} (
			owner_id bigint(20) unsigned NOT NULL,
			job_id char(36) NOT NULL,
			position_no int unsigned NOT NULL,
			code varchar(255) NOT NULL,
			status varchar(16) NOT NULL,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			details longtext NULL,
			change_percent decimal(40,6) NULL,
			csv_change_percent decimal(40,6) NULL,
			PRIMARY KEY (owner_id,position_no),
			KEY job_status (job_id,status,position_no),
			KEY job_product (job_id,product_id)
		) ENGINE=InnoDB {$collate}" ) );
		$this->ensure_percent_columns();
		$id = wp_generate_uuid4();
		$this->check( $wpdb->query( 'START TRANSACTION' ) );
		try {
			$this->check( $wpdb->delete( $this->table, array( 'owner_id' => $this->owner ) ) );
			foreach ( array_chunk( $rows, 250, true ) as $chunk ) {
				$values = array();
				foreach ( $chunk as $index => [ $code, $status ] ) {
					$values[] = $wpdb->prepare( '(%d,%s,%d,%s,%s)', $this->owner, $id, $index + 1, $code, $status );
				}
				$this->check( $wpdb->query( "INSERT INTO {$this->table} (owner_id,job_id,position_no,code,status) VALUES " . implode( ',', $values ) ) );
			}
			$this->check( $wpdb->query( 'COMMIT' ) );
		} catch ( Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		}
		$state = array( 'id' => $id, 'revision' => 0, 'phase' => 'scan', 'mode' => $mode, 'total' => count( $rows ), 'percent_ready' => true );
		if ( null !== $csv ) {
			$state['csv'] = $csv;
			$state['csv_percent_ready'] = true;
		}
		return $state;
	}

	/** Keep the sortable value separate from the exact offer snapshot used for approval. */
	private static function percentage( ?array $product, ?array $csv = null, int $position = 0 ): ?float {
		if ( null !== $csv && $csv['currency'] !== ( $product['currency'] ?? null ) ) {
			return null;
		}
		$base    = null === $csv ? ( $product['current'] ?? null ) : ( $csv['prices'][ $position ] ?? null );
		$current = Schrack_Price_Unit::positive( $base );
		$new     = Schrack_Price_Unit::positive( $product['new'] ?? null );
		$percent = $current && $new ? ( $new - $current ) / $current * 100 : null;
		// An extremely small CSV amount can exceed the range of decimal(40,6).
		return null !== $percent && is_finite( $percent ) && abs( $percent ) < 1e34 ? round( $percent, 6 ) : null;
	}

	private function ensure_percent_columns(): void {
		global $wpdb;
		$columns = $this->check( $wpdb->get_col( "SHOW COLUMNS FROM {$this->table}" ) );
		foreach ( array( 'change_percent', 'csv_change_percent' ) as $column ) {
			if ( ! in_array( $column, $columns, true ) ) {
				$this->check( $wpdb->query( "ALTER TABLE {$this->table} ADD COLUMN {$column} decimal(40,6) NULL" ) );
			}
		}
	}

	/** Upgrade only this manager's earlier preview, using saved prices even if the catalog changed. */
	private function upgrade_percentages( string $job, ?array $csv = null ): void {
		global $wpdb;
		$this->ensure_percent_columns();
		$column = null === $csv ? 'change_percent' : 'csv_change_percent';
		$scope = $wpdb->prepare( 'owner_id=%d AND job_id=%s', $this->owner, $job );
		if ( null !== $csv ) {
			$scope .= " AND status='pending'";
		}
		$cursor = 0;
		do {
			$rows = $this->check( $wpdb->get_results( $wpdb->prepare(
				"SELECT position_no,details FROM {$this->table} WHERE {$scope} AND position_no>%d
				AND details IS NOT NULL ORDER BY position_no LIMIT %d", $cursor, self::SCAN_SIZE
			) ) );
			$cases = array();
			$start = $cursor;
			foreach ( $rows as $row ) {
				$cursor = (int) $row->position_no;
				$value = self::percentage( json_decode( $row->details, true, 16, JSON_THROW_ON_ERROR ), $csv, $cursor );
				if ( null !== $value ) {
					$cases[] = $wpdb->prepare( 'WHEN %d THEN %f', $cursor, $value );
				}
			}
			if ( $cases ) {
				$where = $wpdb->prepare( "{$scope} AND position_no>%d AND position_no<=%d", $start, $cursor );
				$this->check( $wpdb->query( "UPDATE {$this->table} SET {$column}=CASE position_no " . implode( ' ', $cases ) . " END WHERE {$where}" ) );
			}
		} while ( count( $rows ) === self::SCAN_SIZE );
	}

	/** Exact SKU or supplier code. One product may match both fields. */
	private function matches( array $codes ): array {
		global $wpdb;
		$codes = array_map( 'strtoupper', array_values( $codes ) );
		$slots = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
		$found = $this->check( $wpdb->get_results( $wpdb->prepare(
			"SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m
			JOIN {$wpdb->posts} p ON p.ID=m.post_id
			WHERE m.meta_key IN ('_sku','_schrack_item_number') AND UPPER(m.meta_value) IN ({$slots})
			AND p.post_type='product' AND p.post_status NOT IN ('trash','auto-draft')",
			$codes
		) ) );
		$matches = array();
		foreach ( $found as $item ) {
			$matches[ strtoupper( $item->meta_value ) ][ (int) $item->post_id ] = true;
		}
		return $matches;
	}

	/** Positions belong to this manager's preview, independently of page and filter. */
	private function eligible_positions( array $state ): array {
		global $wpdb;
		return array_map( 'intval', $this->check( $wpdb->get_col( $wpdb->prepare(
			"SELECT position_no FROM {$this->table} WHERE owner_id=%d AND job_id=%s AND status='pending' ORDER BY position_no",
			$this->owner, $state['id']
		) ) ) );
	}

	/** Validate positions against this manager's entire preview, including hidden selections. */
	private function checked_selection( array $state, mixed $selection ): array {
		$positions = is_string( $selection ) && strlen( $selection ) <= self::MAX_ROWS * 8
			? json_decode( $selection, false, 3 ) : null;
		if ( ! is_array( $positions ) || ! $positions || count( $positions ) > $state['total'] ) {
			throw new RuntimeException( 'Selectează cel puțin o ofertă eligibilă din previzualizare.' );
		}
		$skipped = array_fill_keys( $this->eligible_positions( $state ), true );
		foreach ( $positions as $position ) {
			if ( ! is_int( $position ) || ! isset( $skipped[ $position ] ) ) {
				throw new RuntimeException( 'Selecția nu corespunde ofertelor eligibile. Verifică previzualizarea.' );
			}
			unset( $skipped[ $position ] );
		}
		return array( $positions, array_keys( $skipped ) );
	}

	/** Freeze the selection before the first write. Resume processes only the remaining pending rows. */
	private function select_offers( array $state, mixed $selection ): void {
		global $wpdb;
		[ , $skipped ] = $this->checked_selection( $state, $selection );
		if ( $skipped ) {
			$slots = implode( ',', array_fill( 0, count( $skipped ), '%d' ) );
			$count = $this->check( $wpdb->query( $wpdb->prepare(
				"UPDATE {$this->table} SET status='unselected' WHERE owner_id=%d AND job_id=%s
				AND status='pending' AND position_no IN ({$slots})",
				array_merge( array( $this->owner, $state['id'] ), $skipped )
			) ) );
			if ( $count !== count( $skipped ) ) {
				throw new RuntimeException( 'Selecția nu a putut fi salvată. Reia previzualizarea.' );
			}
		}
	}

	private function process( array &$state, callable $change, callable $offer, callable $approve, array $input ): void {
		global $wpdb;
		$save    = 'apply' === $state['phase'];
		$pricing = 'approve' === $state['mode'];
		if ( $pricing && $save ) {
			Schrack_Price_Review::check_imports();
			if ( 'bulk_apply' === $input['operation'] ) {
				$this->select_offers( $state, $input['selected'] ?? null );
			}
		}
		$status = $save ? 'pending' : 'scan';
		$rows   = $this->check( $wpdb->get_results( $wpdb->prepare(
			"SELECT position_no,code,product_id,details FROM {$this->table} WHERE job_id=%s AND status=%s ORDER BY position_no LIMIT %d",
			$state['id'], $status, $save ? self::SAVE_SIZE : self::SCAN_SIZE
		) ) );
		if ( $rows ) {
			$matches = $this->matches( array_column( $rows, 'code' ) );
			$ids = array();
			foreach ( $matches as $candidates ) {
				if ( 1 === count( $candidates ) ) {
					$ids += $candidates;
				}
			}
			$seen = array();
			if ( $ids ) {
				_prime_post_caches( array_keys( $ids ), false, true );
				if ( ! $save ) {
					$slots = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
					$known = $this->check( $wpdb->get_col( $wpdb->prepare(
						"SELECT product_id FROM {$this->table} WHERE job_id=%s AND product_id IN ({$slots})",
						array_merge( array( $state['id'] ), array_keys( $ids ) )
					) ) );
					$seen = array_fill_keys( $known, true );
				}
			}

			$deadline = microtime( true ) + 3;
			foreach ( $rows as $row ) {
				$code = strtoupper( $row->code );
				// A report may use #ID to identify a product without codes. Never approve by ID.
				$candidates = $pricing && preg_match( '/^#\d+$/D', $code ) ? array() : ( $matches[ $code ] ?? array() );
				$id = 1 === count( $candidates ) ? array_key_first( $candidates ) : 0;
				$product = null;
				if ( $id ) {
					$product = $pricing && ! $save ? $offer( $id ) : Schrack_Price_Exclusions::product( $id );
				}
				if ( $product && $code !== strtoupper( $product['sku'] ) && $code !== strtoupper( $product['item'] ) ) {
					// Ignore an obsolete duplicate meta value rather than targeting a different SKU.
					$product = null;
				}
				$ticket = $product['ticket'] ?? '';
				unset( $product['ticket'] );
				$details = $product ? wp_json_encode( $product, JSON_THROW_ON_ERROR ) : null;
				$where = array( 'job_id' => $state['id'], 'position_no' => $row->position_no );
				if ( $save ) {
					$result = 'stale';
					if ( $product && $id === (int) $row->product_id ) {
						try {
							if ( $pricing ) {
								// The entire offer snapshot is compared again under the product lock.
								$result = $approve( $id, $row->details ) ? 'saved' : 'stale';
							} elseif ( $row->details === $details ) {
								$change( array( 'operation' => $state['mode'], 'product' => $id, 'ticket' => $ticket, 'confirm' => 'yes' ) );
								$result = 'saved';
							}
						} catch ( RuntimeException $error ) {
							$result = 'failed';
						}
					}
					$this->check( $wpdb->update( $this->table, array( 'status' => $result ), $where ) );
				} else {
					$result = match ( true ) {
						! $candidates => 'missing',
						! $id => 'ambiguous',
						! $product => 'restricted',
						isset( $seen[ $id ] ) => 'duplicate',
						$pricing => isset( $product['plan'] ) ? 'pending' : 'ineligible',
						$product['excluded'] === ( 'exclude' === $state['mode'] ) => 'unchanged',
						default => 'pending',
					};
					if ( $product ) {
						$seen[ $id ] = true;
					}
					$values = array( 'status' => $result, 'product_id' => $product ? $id : 0, 'details' => $details );
					if ( $pricing ) {
						$values['change_percent'] = self::percentage( $product );
						// Marks are suggestions only. Never copy CSV values into the approval snapshot.
						$position = (int) $row->position_no;
						if ( 'pending' === $result && isset( $state['csv']['prices'][ $position ] ) ) {
							$values['csv_change_percent'] = self::percentage( $product, $state['csv'], $position );
							if ( '' === $state['csv']['prices'][ $position ] ) {
								$state['csv']['missing'][] = $position;
							} elseif ( $state['csv']['currency'] === $product['currency']
								&& $state['csv']['prices'][ $position ] === self::csv_amount( $product['new'] ) ) {
								$state['csv']['selected'][] = $position;
							} else {
								$state['csv']['changed'][] = $position;
							}
						}
					}
					$this->check( $wpdb->update( $this->table, $values, $where ) );
				}
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
		}
		$left = $this->check( $wpdb->get_var( $wpdb->prepare(
			"SELECT 1 FROM {$this->table} WHERE job_id=%s AND status=%s LIMIT 1", $state['id'], $status
		) ) );
		if ( ! $left ) {
			$state['phase'] = $save ? 'done' : 'ready';
		}
	}

	private static function percent_limit( mixed $value ): ?float {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			throw new RuntimeException( 'Procent nevalid.' );
		}
		$text = trim( (string) $value );
		if ( '' === $text ) {
			return null;
		}
		if ( ! preg_match( '/^[+-]?[0-9]{1,15}(?:[.,][0-9]{1,6})?$/D', $text ) ) {
			throw new RuntimeException( 'Introdu un procent cu cel mult șase zecimale.' );
		}
		return (float) str_replace( ',', '.', $text );
	}

	/** Validate display parameters before an apply request can change any data. */
	private static function percent_filter( array $input ): array {
		$bounds = array();
		foreach ( array( 'change_percent' => 'change', 'csv_change_percent' => 'csv_change' ) as $column => $key ) {
			$min = self::percent_limit( $input[ 'min_' . $key ] ?? '' );
			$max = self::percent_limit( $input[ 'max_' . $key ] ?? '' );
			if ( null !== $min && null !== $max && $min > $max ) {
				throw new RuntimeException( 'Limita minimă nu poate depăși limita maximă.' );
			}
			if ( null !== $min || null !== $max ) {
				$bounds[ $column ] = compact( 'min', 'max' );
			}
		}
		$sort = $input['sort_change'] ?? '';
		if ( ! in_array( $sort, array( '', 'asc', 'desc', 'csv_asc', 'csv_desc' ), true ) ) {
			throw new RuntimeException( 'Ordinea de sortare nu este validă.' );
		}
		return compact( 'bounds', 'sort' );
	}

	/** Use identical filtering and stable ordering for the table and all CSV pages. */
	private function list_query( array $state, string $filter, array $range, ?array $positions = null ): array {
		global $wpdb;
		$where = $wpdb->prepare( 'owner_id=%d AND job_id=%s', $this->owner, $state['id'] );
		$order = 'position_no';
		if ( self::CSV_CHANGED === $filter ) {
			// A changed proposal is still pending. Only use the saved marks for this job.
			$filter = 'pending';
			$changed = isset( $state['csv']['prices'] ) ? $state['csv']['changed'] : array();
			$positions = null === $positions ? $changed : array_values( array_intersect( $changed, $positions ) );
		}
		if ( '' !== $filter ) {
			$where .= $wpdb->prepare( ' AND status=%s', $filter );
		}
		if ( null !== $positions ) {
			if ( ! $positions ) {
				$where .= ' AND 1=0';
			} else {
				$slots = implode( ',', array_fill( 0, count( $positions ), '%d' ) );
				$where .= $wpdb->prepare( " AND position_no IN ({$slots})", $positions );
			}
		}
		foreach ( $range['bounds'] as $column => $limits ) {
			if ( null !== $limits['min'] ) {
				$where .= $wpdb->prepare( " AND {$column} >= %f", $limits['min'] );
			}
			if ( null !== $limits['max'] ) {
				$where .= $wpdb->prepare( " AND {$column} <= %f", $limits['max'] );
			}
		}
		if ( '' !== $range['sort'] ) {
			$column = str_starts_with( $range['sort'], 'csv_' ) ? 'csv_change_percent' : 'change_percent';
			$direction = str_ends_with( $range['sort'], 'asc' ) ? 'ASC' : 'DESC';
			$order = "{$column} IS NULL, {$column} {$direction}, position_no";
		}
		return array( $where, $order );
	}

	/** Export frozen prices only. Live product data is used solely to recheck access. */
	private function export_preview( array $state, array $input, array $range ): array {
		global $wpdb;
		if ( 'approve' !== ( $state['mode'] ?? '' ) || 'ready' !== $state['phase'] || empty( $state['percent_ready'] ) ) {
			throw new RuntimeException( 'Finalizează previzualizarea ofertelor înainte de export.' );
		}
		[ $scope, $changed ] = match ( $input['scope'] ?? '' ) {
			'filtered'         => array( 'filtered', false ),
			'selected'         => array( 'selected', false ),
			'changed'          => array( 'all', true ),
			'changed-filtered' => array( 'filtered', true ),
			'changed-selected' => array( 'selected', true ),
			default            => throw new RuntimeException( 'Cererea de export nu este validă.' ),
		};
		if ( ( $changed || isset( $range['bounds']['csv_change_percent'] ) || str_starts_with( $range['sort'], 'csv_' ) )
			&& ( ! isset( $state['csv']['prices'] ) || empty( $state['csv_percent_ready'] ) ) ) {
			throw new RuntimeException( 'Actualizează previzualizarea CSV înainte de export.' );
		}
		$offset = $input['offset'] ?? 0;
		if ( ! is_scalar( $offset ) || ! preg_match( '/^\d{1,5}$/D', (string) $offset ) || (int) $offset >= $state['total'] ) {
			throw new RuntimeException( 'Cererea de export nu este validă.' );
		}
		$offset = (int) $offset;
		$filter = $input['filter'] ?? '';
		$positions = null;
		if ( 'filtered' !== $scope ) {
			// Keep the preview sort order, including for changes hidden by active filters.
			$range['bounds'] = array();
			$filter = 'pending';
			if ( 'selected' === $scope ) {
				[ $positions ] = $this->checked_selection( $state, $input['selected'] ?? null );
			}
		}
		if ( $changed ) {
			// A status other than pending cannot match a changed, eligible offer.
			if ( ! in_array( $filter, array( '', 'pending', self::CSV_CHANGED ), true ) ) {
				$positions = array();
			}
			$filter = self::CSV_CHANGED;
		}
		[ $where, $order ] = $this->list_query( $state, $filter, $range, $positions );
		$percent_column = $changed ? 'csv_change_percent' : 'change_percent';
		$items = $this->check( $wpdb->get_results( $wpdb->prepare(
			"SELECT position_no,product_id,status,details,{$percent_column} AS percent_value FROM {$this->table}
			WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", self::SCAN_SIZE + 1, $offset
		) ) );
		$more = count( $items ) > self::SCAN_SIZE;
		$items = array_slice( $items, 0, self::SCAN_SIZE );
		_prime_post_caches( array_filter( array_column( $items, 'product_id' ) ), false, true );
		$lines = array();
		$currency = '';
		foreach ( $items as $item ) {
			$id = (int) $item->product_id;
			if ( ! $id || 'duplicate' === $item->status || ! Schrack_Price_Exclusions::identity( $id ) ) {
				continue;
			}
			$product = json_decode( $item->details, true, 16, JSON_THROW_ON_ERROR );
			if ( $id !== $product['id'] || ( '' !== $currency && $currency !== $product['currency'] ) ) {
				throw new RuntimeException( 'Datele ofertelor nu sunt coerente. Reia previzualizarea.' );
			}
			$currency = $product['currency'];
			$base = $changed ? $state['csv']['prices'][ $item->position_no ] : $product['current'];
			$cells = array(
				Schrack_Price_Exclusions::csv_cell( $product['sku'] ),
				Schrack_Price_Exclusions::csv_price( $base ),
				Schrack_Price_Exclusions::csv_price( $product['new'] ),
				null === $item->percent_value ? '' : rtrim( rtrim( $item->percent_value, '0' ), '.' ),
			);
			if ( ! $changed ) {
				$cells[] = Schrack_Price_Exclusions::csv_cell( $product['reason'] );
			}
			$cells[] = ''; // A previous mark never approves a new proposal.
			$lines[] = implode( ',', $cells );
		}
		$header = $changed
			? array( 'SKU', "Preț propus inițial ({$state['csv']['currency']})", "Preț propus acum ({$currency})", 'Diferență CSV (%)', 'Aprobare nouă' )
			: array( 'SKU', "Preț actual ({$currency})", "Preț nou propus ({$currency})", 'Variație (%)', 'Motivul excluderii', 'Aprobare' );
		return array(
			'header'  => implode( ',', array_map( array( Schrack_Price_Exclusions::class, 'csv_cell' ), $header ) ),
			'lines'   => $lines,
			'skipped' => count( $items ) - count( $lines ),
			'next'    => $more ? $offset + self::SCAN_SIZE : 0,
		);
	}

	private function view( array $state, array $input, array $range ): array {
		global $wpdb;
		$counts = array_fill_keys( self::STATUSES, 0 );
		$rows   = array();
		$page   = 1;
		$pages  = 1;
		$total  = 0;
		$csv = 'ready' === $state['phase'] ? ( $state['csv'] ?? null ) : null;
		$filter = $input['filter'] ?? '';
		if ( ! isset( $csv['prices'] ) ) {
			// The comparison ends when a different list starts or approval is confirmed.
			if ( self::CSV_CHANGED === $filter ) {
				$filter = '';
			}
			unset( $range['bounds']['csv_change_percent'] );
			if ( str_starts_with( $range['sort'], 'csv_' ) ) {
				$range['sort'] = '';
			}
		}
		$filtered_eligible = array();
		$eligible = 'ready' === $state['phase'] && 'approve' === $state['mode'] ? $this->eligible_positions( $state ) : array();
		if ( $state['id'] ) {
			$groups = $this->check( $wpdb->get_results( $wpdb->prepare(
				"SELECT status,COUNT(*) AS total FROM {$this->table} WHERE job_id=%s GROUP BY status", $state['id']
			) ) );
			foreach ( $groups as $group ) {
				$counts[ $group->status ] = (int) $group->total;
			}
			if ( array_sum( $counts ) !== $state['total'] ) {
				throw new RuntimeException( 'Lista salvată este incompletă. Reia previzualizarea.' );
			}
			[ $where, $order ] = $this->list_query( $state, $filter, $range );
			$total  = $counts[ $filter ] ?? $state['total'];
			$column = '';
			if ( 'approve' === $state['mode'] ) {
				$column = isset( $csv['prices'] ) ? ',change_percent,csv_change_percent' : ',change_percent';
				if ( self::CSV_CHANGED === $filter || $range['bounds'] ) {
					$total = (int) $this->check( $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table} WHERE {$where}" ) );
					if ( $eligible && $total ) {
						$filtered_eligible = array_map( 'intval', $this->check( $wpdb->get_col(
							"SELECT position_no FROM {$this->table} WHERE {$where} AND status='pending' ORDER BY position_no"
						) ) );
					}
				} elseif ( '' === $filter || 'pending' === $filter ) {
					$filtered_eligible = $eligible;
				}
			}
			$pages = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
			$page  = min( $pages, max( 1, absint( $input['page'] ?? 1 ) ) );
			$items = $this->check( $wpdb->get_results( $wpdb->prepare(
				"SELECT position_no,code,status,details{$column} FROM {$this->table} WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d",
				self::PAGE_SIZE, ( $page - 1 ) * self::PAGE_SIZE
			) ) );
			foreach ( $items as $item ) {
				$product = $item->details ? json_decode( $item->details, true, 16, JSON_THROW_ON_ERROR ) : null;
				unset( $product['plan'] );
				if ( $product && 'approve' === $state['mode'] ) {
					$product['change_percent'] = null === $item->change_percent ? null : (float) $item->change_percent;
				}
				$rows[] = array(
					'position'           => (int) $item->position_no,
					'code'               => $item->code,
					'status'             => $item->status,
					'product'            => $product,
					'csv_price'          => $csv['prices'][ $item->position_no ] ?? null,
					'csv_change_percent' => isset( $item->csv_change_percent ) ? (float) $item->csv_change_percent : null,
				);
			}
		}
		// Older completed previews discarded the imported amounts. Never infer them from live prices.
		if ( $csv ) {
			$csv['can_compare'] = isset( $csv['prices'] );
		}
		unset( $state['csv'], $csv['prices'] );
		return compact( 'state', 'counts', 'rows', 'page', 'pages', 'total', 'filter', 'eligible', 'filtered_eligible', 'csv' );
	}

	/** Called by the authenticated price-review handler under the same writer lock. */
	public function request( array $input, callable $change, callable $offer, callable $approve ): array {
		global $wpdb;
		$key = 'schrack_exclusion_batch_' . $this->owner;
		wp_cache_delete( $key, 'options' );
		$state = get_option( $key, array( 'id' => '', 'phase' => 'idle', 'revision' => 0 ) );
		$op = $input['operation'];
		$filter = $input['filter'] ?? '';
		if ( '' !== $filter && self::CSV_CHANGED !== $filter && ! in_array( $filter, self::STATUSES, true ) ) {
			throw new RuntimeException( 'Filtrul de rezultat nu este valid.' );
		}
		$mode = 'bulk_preview' === $op ? ( $input['mode'] ?? '' ) : ( $state['mode'] ?? '' );
		$range = self::percent_filter( 'approve' === $mode ? $input : array() );
		if ( ! in_array( $op, array( 'bulk_preview', 'bulk_export' ), true ) && 'approve' === $mode ) {
			if ( empty( $state['percent_ready'] ) ) {
				$this->upgrade_percentages( $state['id'] );
				$state['percent_ready'] = true;
				update_option( $key, $state, false );
			}
			if ( isset( $state['csv']['prices'] ) && empty( $state['csv_percent_ready'] ) ) {
				$this->upgrade_percentages( $state['id'], $state['csv'] );
				$state['csv_percent_ready'] = true;
				update_option( $key, $state, false );
			}
		}
		if ( 'bulk_status' === $op ) {
			$view = $this->view( $state, $input, $range );
			if ( $state['id'] && 'yes' === ( $input['restore'] ?? '' ) ) {
				$codes = $this->check( $wpdb->get_col( $wpdb->prepare(
					"SELECT code FROM {$this->table} WHERE job_id=%s ORDER BY position_no", $state['id']
				) ) );
				$view['source'] = implode( "\n", array_map( array( Schrack_Price_Exclusions::class, 'csv_cell' ), $codes ) );
			}
			return $view;
		}
		if ( ( $input['job'] ?? '' ) !== $state['id'] || (int) ( $input['revision'] ?? -1 ) !== $state['revision'] ) {
			throw new RuntimeException( 'Lista s-a schimbat. Verifică starea actuală.' );
		}
		if ( 'bulk_export' === $op ) {
			return $this->export_preview( $state, $input, $range );
		}
		if ( 'bulk_preview' === $op ) {
			$state = $this->start( $input );
		} elseif ( 'bulk_apply' === $op && 'ready' === $state['phase'] && 'yes' === ( $input['confirm'] ?? '' )
			&& ( $input['mode'] ?? '' ) === $state['mode'] ) {
			$state['phase'] = 'apply';
			unset( $state['csv'] );
			$this->process( $state, $change, $offer, $approve, $input );
		} elseif ( 'bulk_step' === $op && in_array( $state['phase'], array( 'scan', 'apply' ), true ) ) {
			$this->process( $state, $change, $offer, $approve, $input );
		} else {
			throw new RuntimeException( 'Finalizează previzualizarea și confirmă operația aleasă.' );
		}
		++$state['revision'];
		if ( ! update_option( $key, $state, false ) ) {
			throw new RuntimeException( 'Progresul listei nu a putut fi salvat. Verifică starea actuală.' );
		}
		return $this->view( $state, $input, $range );
	}
}
