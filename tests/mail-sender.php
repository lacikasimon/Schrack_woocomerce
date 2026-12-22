<?php
/**
 * Run: php tests/mail-sender.php /path/to/wordpress /path/to/woocommerce
 * Use the real mail and hook implementations without a database or delivery.
 */
if ( PHP_SAPI !== 'cli' ) { exit; }
if ( $argc !== 3 ) {
	fwrite( STDERR, "Usage: php tests/mail-sender.php /path/to/wordpress /path/to/woocommerce\n" );
	exit( 1 );
}
define( 'ABSPATH', rtrim( $argv[1], '/' ) . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_PLUGIN_DIR', dirname( __DIR__, 2 ) );
define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );
$wp_plugin_paths = array();
require ABSPATH . WPINC . '/plugin.php';
require ABSPATH . WPINC . '/pluggable.php';
require ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require ABSPATH . WPINC . '/PHPMailer/Exception.php';

function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function trailingslashit( $path ) { return rtrim( $path, '/' ) . '/'; }
function plugins_url() { return 'https://shop.example.invalid/wp-content/plugins'; }
function network_home_url() { return 'https://shop.example.invalid'; }
function wp_parse_url( $url, $component ) { return parse_url( $url, $component ); }
function get_bloginfo( $key ) { return 'charset' === $key ? 'UTF-8' : 'Test shop'; }
function get_option( $key, $default = false ) {
	return 'woocommerce_email_from_address' === $key ? 'old@example.invalid' : $default;
}
function wp_specialchars_decode( $text ) { return htmlspecialchars_decode( $text ); }
function esc_html( $text ) { return htmlspecialchars( $text ); }
function sanitize_email( $email ) { return filter_var( $email, FILTER_SANITIZE_EMAIL ); }
class WC_Settings_API {}
require $argv[2] . '/includes/emails/class-wc-email.php';
require __DIR__ . '/../schrack-woocommerce-sync.php';

function check_sender( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
}

$phpmailer = new class extends PHPMailer\PHPMailer\PHPMailer {
	public int $calls = 0;
	public function send(): bool {
		++$this->calls;
		check_sender( 'office@syshub.ro' === $this->From && 'SysHUB' === $this->FromName, 'Unexpected sender' );
		check_sender( 'buyer@example.invalid' === $this->getToAddresses()[0][0], 'Recipient changed' );
		return true;
	}
};

$to = 'buyer@example.invalid';
wp_mail( $to, 'Reset password', 'Test' );
wp_mail( $to, 'Notification', 'Test', array( 'From: Other <old@example.invalid>', 'Reply-To: support@example.invalid' ) );
check_sender( array( 'support@example.invalid' ) === array_column( $phpmailer->getReplyToAddresses(), 0 ), 'Explicit Reply-To changed' );

$email = ( new ReflectionClass( WC_Email::class ) )->newInstanceWithoutConstructor();
$email->id = 'customer_processing_order';
$email->email_type = 'plain';
check_sender( 'office@syshub.ro' === $email->get_from_address() && 'SysHUB' === $email->get_from_name(), 'Wrong WooCommerce sender' );
$email->send( $to, 'Order', 'Test', "Reply-To: orders@example.invalid\r\n", array() );
check_sender( array( 'orders@example.invalid' ) === array_column( $phpmailer->getReplyToAddresses(), 0 ), 'WooCommerce Reply-To changed' );
wp_mail( $to, 'Return confirmation', 'Test' );
check_sender( 4 === $phpmailer->calls && ! $phpmailer->getReplyToAddresses(), 'Unexpected message count or leaked Reply-To' );
echo "OK: WordPress and WooCommerce sender, recipient and Reply-To. No mail delivered.\n";
