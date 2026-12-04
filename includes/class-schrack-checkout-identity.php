<?php
/** Optional Romanian billing identifiers on the classic WooCommerce checkout. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Schrack_Checkout_Identity {
	public function init(): void {
		add_filter( 'woocommerce_checkout_fields', array( $this, 'fields' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_order' ), 20, 2 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'show_order_identifiers' ) );
	}

	/** The CNP key deliberately avoids WooCommerce's billing_ customer-profile sync. */
	public function fields( array $fields ): array {
		$fields['billing']['schrack_billing_cnp'] = array(
			'type'              => 'text',
			'label'             => __( 'CNP (persoană fizică, opțional)', 'schrack-woocommerce-sync' ),
			'required'          => false,
			'priority'          => 36,
			'class'             => array( 'form-row-wide' ),
			'input_class'       => array( 'input-text' ),
			'autocomplete'      => 'off',
			'custom_attributes' => array( 'inputmode' => 'numeric', 'maxlength' => '13' ),
		);
		$fields['billing']['billing_vat_number'] = array(
			'type'              => 'text',
			'label'             => __( 'CUI (pentru firmă, opțional)', 'schrack-woocommerce-sync' ),
			'required'          => false,
			'priority'          => 37,
			'class'             => array( 'form-row-wide' ),
			'input_class'       => array( 'input-text' ),
			'autocomplete'      => 'off',
			'custom_attributes' => array( 'maxlength' => '32' ),
		);
		return $fields;
	}

	/** An invalid CNP must not reach WooCommerce order metadata or the ERP. */
	public function validate( array $data, WP_Error $errors ): void {
		$cnp = $data['schrack_billing_cnp'] ?? '';
		if ( ! is_scalar( $cnp ) || ( '' !== trim( (string) $cnp ) && 1 !== preg_match( '/^[0-9]{13}$/D', trim( (string) $cnp ) ) ) ) {
			$errors->add( 'schrack_billing_cnp_invalid', __( 'CNP trebuie să conțină 13 cifre.', 'schrack-woocommerce-sync' ) );
		}
		$cui = $data['billing_vat_number'] ?? '';
		if ( ! is_scalar( $cui ) || strlen( trim( (string) $cui ) ) > 32 ) {
			$errors->add( 'billing_vat_number_invalid', __( 'CUI poate avea cel mult 32 de caractere.', 'schrack-woocommerce-sync' ) );
		}
	}

	/** Save only on the order; a customer's CNP is not copied into their profile. */
	public function save_order( WC_Order $order, array $data ): void {
		if ( array_key_exists( 'schrack_billing_cnp', $data ) ) {
			$cnp = is_scalar( $data['schrack_billing_cnp'] ) ? trim( (string) $data['schrack_billing_cnp'] ) : '';
			if ( '' !== $cnp && 1 === preg_match( '/^[0-9]{13}$/D', $cnp ) ) {
				$order->update_meta_data( '_billing_cnp', $cnp );
			} else {
				$order->delete_meta_data( '_billing_cnp' );
			}
		}
		if ( array_key_exists( 'billing_vat_number', $data ) ) {
			$cui = is_scalar( $data['billing_vat_number'] ) ? sanitize_text_field( (string) $data['billing_vat_number'] ) : '';
			if ( '' !== $cui && strlen( $cui ) <= 32 ) {
				$order->update_meta_data( '_billing_vat_number', $cui );
			} else {
				$order->delete_meta_data( '_billing_vat_number' );
			}
			$order->delete_meta_data( 'billing_vat_number' );
		}
	}

	/** Show submitted identifiers to staff on the WooCommerce order screen. */
	public function show_order_identifiers( WC_Order $order ): void {
		$cnp = (string) $order->get_meta( '_billing_cnp', true );
		$cui = (string) ( $order->get_meta( '_billing_vat_number', true ) ?: $order->get_meta( 'billing_vat_number', true ) );
		foreach ( array( 'CNP' => $cnp, 'CUI' => $cui ) as $label => $value ) {
			if ( '' !== $value ) {
				echo '<p><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value ) . '</p>';
			}
		}
	}
}
