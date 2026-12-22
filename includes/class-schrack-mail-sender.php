<?php
/** Shared sender for WordPress, WooCommerce and eDoc mail. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Schrack_Mail_Sender {
	private const ADDRESS = 'office@syshub.ro';
	private const NAME    = 'SysHUB';
	public const FROM_HEADER = 'From: ' . self::NAME . ' <' . self::ADDRESS . '>';

	public static function init(): void {
		$address = static fn(): string => self::ADDRESS;
		$name    = static fn(): string => self::NAME;

		// WooCommerce also reads the sender when building headers before wp_mail().
		add_filter( 'woocommerce_email_from_address', $address, PHP_INT_MAX );
		add_filter( 'woocommerce_email_from_name', $name, PHP_INT_MAX );
		add_filter( 'wp_mail_from', $address, PHP_INT_MAX );
		add_filter( 'wp_mail_from_name', $name, PHP_INT_MAX );
	}
}
