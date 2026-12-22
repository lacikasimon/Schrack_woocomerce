<?php
/** Background delivery of issued eDoc invoices to the order's billing address. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Schrack_EDoc_Invoice_Mail {
	private const HOOK = 'schrack_edoc_invoice_mail';
	private const TEST_ORDER_META = '_schrack_edoc_test_batch';
	private const MAX_ATTEMPTS = 6;

	public function __construct( private Schrack_EDoc_Bridge $bridge ) {}

	public function init(): void {
		add_action( 'init', array( $this, 'schedule' ), 20 );
		add_action( self::HOOK, array( $this, 'work' ) );
	}

	public function schedule(): void {
		if ( ! Schrack_EDoc_Client::enabled() ) { return; }
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK, array(), Schrack_EDoc_Bridge::GROUP ) ) {
				as_schedule_recurring_action( time() + 60, 60, self::HOOK, array(), Schrack_EDoc_Bridge::GROUP, true );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'schrack_edoc_minute', self::HOOK );
		}
	}

	public static function clear_schedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, null, Schrack_EDoc_Bridge::GROUP );
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	private static function source( array $connection ): string {
		return hash( 'sha256', $connection['url'] . "\n" . $connection['key_id'] );
	}

	/** Called under the order lock, before saving the association. The worker verifies both. */
	public static function enqueue( int $order_id, int $invoice_id ): void {
		global $wpdb;
		$table = Schrack_EDoc_Bridge::table( 'invoice_mail' );
		$source = self::source( Schrack_EDoc_Client::config() );
		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT INTO $table (order_id,erp_invoice_id,source) VALUES (%d,%d,%s)
			ON DUPLICATE KEY UPDATE order_id=VALUES(order_id)",
			$order_id, $invoice_id, $source
		) );
		if ( false === $inserted ) { throw new Schrack_EDoc_Exception( 'Trimiterea facturii nu poate fi pusă în coadă.' ); }

		if ( 0 === $inserted ) {
			$reset = $wpdb->query( $wpdb->prepare(
				"UPDATE $table SET source=%s,state='pending',attempts=0,next_attempt=0,last_error=''
				WHERE order_id=%d AND erp_invoice_id=%d
				AND (state='skipped' OR (state IN ('pending','failed') AND source<>%s))",
				$source, $order_id, $invoice_id, $source
			) );
			if ( false === $reset ) { throw new Schrack_EDoc_Exception( 'Trimiterea facturii nu poate fi pusă în coadă.' ); }
		}
	}

	public function work(): void {
		if ( ! Schrack_EDoc_Client::enabled() || ! function_exists( 'wc_get_order' ) ) { return; }
		$this->bridge->locked( 'invoice_mail_worker', function () {
			global $wpdb;
			$started = microtime( true );
			$table = Schrack_EDoc_Bridge::table( 'invoice_mail' );
			$jobs = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM $table WHERE state='pending' AND next_attempt<=%d ORDER BY next_attempt,order_id,erp_invoice_id LIMIT 5",
				time()
			), ARRAY_A );
			foreach ( $jobs as $job ) {
				if ( microtime( true ) - $started >= 20 ) { break; }
				try {
					$this->deliver( $job );
				} catch ( Schrack_EDoc_Exception $e ) {
					// A lock or persistence failure leaves the durable state for the next run.
					continue;
				}
			}
		} );
	}

	private function deliver( array $job ): void {
		$order_id = (int) $job['order_id'];
		$connection = Schrack_EDoc_Client::config( true );
		$recipient = $this->bridge->locked( 'order_' . $order_id, fn() => $this->recipient( $job, $connection ) );
		if ( ! $recipient ) { return; }

		try {
			$pdf = ( new Schrack_EDoc_Client( $connection ) )->download( '/api/webshop/v1/invoices/' . $job['erp_invoice_id'] . '/pdf' );
		} catch ( Throwable $e ) {
			$this->retry( $job, 'PDF-ul facturii nu a putut fi descărcat din eDoc.' );
			return;
		}

		$directory = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'schrack-invoice-' . wp_generate_uuid4();
		if ( ! @mkdir( $directory, 0700 ) ) {
			$this->retry( $job, 'Directorul temporar pentru factură nu este disponibil.' );
			return;
		}
		$file = $directory . DIRECTORY_SEPARATOR . $pdf['filename'];
		try {
			if ( @file_put_contents( $file, $pdf['body'] ) !== strlen( $pdf['body'] ) ) {
				$this->retry( $job, 'PDF-ul facturii nu a putut fi pregătit pentru e-mail.' );
				return;
			}

			// Claim before handing off to WordPress. An interrupted handoff is never retried automatically.
			$recipient = $this->bridge->locked( 'order_' . $order_id, function () use ( $job ) {
				$recipient = $this->recipient( $job, Schrack_EDoc_Client::config( true ) );
				if ( ! $recipient || ! $this->update( $job, 'pending', array( 'state' => 'sending', 'last_error' => '' ) ) ) { return null; }
				return $recipient;
			} );
			if ( ! $recipient ) { return; }

			$subject = sprintf( 'Factura pentru comanda #%s', $recipient['number'] );
			$message = "Bună ziua,\n\nGăsiți în atașament factura în format PDF pentru comanda dvs.\n\nVă mulțumim!";
			$headers = array( 'From: SysHUB <office@syshub.ro>' );
			try {
				$accepted = wp_mail( $recipient['email'], $subject, $message, $headers, array( $file ) );
			} catch ( Throwable $e ) {
				// The mail transport may have accepted the attachment before it failed.
				return;
			}
			if ( $accepted ) {
				$this->update( $job, 'sending', array( 'state' => 'sent' ) );
			} else {
				$this->retry( $job, 'WordPress nu a putut trimite e-mailul cu factura.', 'sending' );
			}
		} finally {
			if ( is_file( $file ) ) { unlink( $file ); }
			rmdir( $directory );
		}
	}

	private function recipient( array $job, array $connection ): ?array {
		if ( empty( $connection['enabled'] ) ) { return null; }
		if ( ! hash_equals( $job['source'], self::source( $connection ) ) ) {
			$this->update( $job, 'pending', array( 'state' => 'failed', 'last_error' => 'Conexiunea eDoc s-a schimbat după emiterea facturii.' ) );
			return null;
		}

		$order = wc_get_order( (int) $job['order_id'] );
		if ( $order instanceof WC_Order ) {
			$order->get_data_store()->read( $order );
			$order->read_meta_data( true );
			$invoice = $order->get_meta( '_edoc_invoice', true );
			if ( 'shop_order' === $order->get_type() && ! $order->get_meta( self::TEST_ORDER_META ) && is_array( $invoice )
				&& 'issued' === ( $invoice['state'] ?? '' ) && (int) $job['erp_invoice_id'] === ( $invoice['erp_invoice_id'] ?? null ) ) {
				$email = $order->get_billing_email();
				if ( is_email( $email ) ) {
					return array( 'email' => $email, 'number' => sanitize_text_field( (string) $order->get_order_number() ) );
				}
				$this->retry( $job, 'Adresa de e-mail de facturare lipsește sau nu este validă.' );
				return null;
			}
		}

		$this->update( $job, 'pending', array( 'state' => 'skipped' ) );
		return null;
	}

	private function retry( array $job, string $message, string $state = 'pending' ): void {
		$attempts = (int) $job['attempts'] + 1;
		$this->update( $job, $state, array(
			'state'        => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
			'attempts'     => $attempts,
			'next_attempt' => time() + 60 * ( 2 ** $attempts ),
			'last_error'   => $message,
		) );
	}

	private function update( array $job, string $state, array $values ): bool {
		global $wpdb;
		$result = $wpdb->update( Schrack_EDoc_Bridge::table( 'invoice_mail' ), $values, array(
			'order_id' => (int) $job['order_id'],
			'erp_invoice_id' => (int) $job['erp_invoice_id'],
			'source' => $job['source'],
			'state' => $state,
		) );
		if ( false === $result ) { throw new Schrack_EDoc_Exception( 'Starea trimiterii facturii nu poate fi salvată.' ); }
		return 1 === $result;
	}

	public static function status( int $order_id, int $invoice_id ): string {
		global $wpdb;
		$table = Schrack_EDoc_Bridge::table( 'invoice_mail' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT state,last_error FROM $table WHERE order_id=%d AND erp_invoice_id=%d", $order_id, $invoice_id ), ARRAY_A );
		$labels = array(
			'pending' => 'În așteptare',
			'sending' => 'Trimitere neconfirmată',
			'sent'    => 'Trimis',
			'failed'  => 'Trimitere eșuată',
			'skipped' => 'Trimitere omisă',
		);
		$label = $labels[ $row['state'] ?? '' ] ?? '';
		return $label && ! empty( $row['last_error'] ) ? $label . '. ' . $row['last_error'] : $label;
	}
}
