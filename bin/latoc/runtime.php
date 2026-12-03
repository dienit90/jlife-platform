<?php
/**
 * Installation-local safety and mail policy. GPL-2.0-or-later.
 * Installed as an MU plugin by installer.php; no provider/account defaults.
 */
defined( 'ABSPATH' ) || exit;

// Block requests before ordinary plugins load while taking a matched snapshot.
if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) && is_file( JLIFE_INSTALL_STATE . '/maintenance' ) ) {
	http_response_code( 503 );
	header( 'Retry-After: 120' );
	exit( 'Temporarily unavailable for maintenance.' );
}

/** Read only this installation's separately managed private mail policy. */
function latoc_operator_mail_policy() {
	$policy = json_decode( (string) @file_get_contents( JLIFE_INSTALL_MAIL ), true );
	return is_array( $policy ) && ( $policy['site_url'] ?? '' ) === untrailingslashit( home_url() ) ? $policy : array();
}

// Reminders and automatic HTTP/cron dispatch require a later, separate review.
add_filter( 'pre_option_jlife_reminders_mode', static fn() => 'off' );
add_filter( 'pre_wp_mail', static function ( $pre, $atts ) {
	$p = latoc_operator_mail_policy();
	$mode = $p['mode'] ?? 'blocked';
	if ( ! in_array( $mode, array( 'capture', 'smtp' ), true ) ) { return false; }
	// No hidden Cc/Bcc delivery outside the approved roster.
	$headers = is_array( $atts['headers'] ?? null ) ? implode( "\n", $atts['headers'] ) : (string) ( $atts['headers'] ?? '' );
	if ( preg_match( '/^[ \t]*(cc|bcc)[ \t]*:/im', $headers ) ) { return false; }
	$addresses = array();
	foreach ( (array) $atts['to'] as $to ) {
		foreach ( explode( ',', $to ) as $address ) {
			if ( preg_match( '/<([^<>]+)>/', $address, $m ) ) { $address = $m[1]; }
			$address = strtolower( trim( $address ) );
			if ( ! is_email( $address ) ) { return false; }
			$addresses[] = $address;
		}
	}
	if ( ! $addresses ) { return false; }
	if ( 'capture' === $mode ) {
		foreach ( $addresses as $address ) { if ( ! str_ends_with( $address, '.test' ) ) { return false; } }
		$old = umask( 0077 );
		$ok = file_put_contents( JLIFE_INSTALL_STATE . '/mail/messages.jsonl', wp_json_encode( array( 'at' => gmdate( 'c' ), 'to' => $addresses, 'subject' => $atts['subject'], 'message' => $atts['message'] ) ) . "\n", FILE_APPEND | LOCK_EX );
		umask( $old );
		return false !== $ok;
	}
	$allowed = array_map( 'strtolower', (array) ( $p['approved_recipients'] ?? array() ) );
	foreach ( $addresses as $address ) { if ( ! in_array( $address, $allowed, true ) ) { return false; } }
	foreach ( array( 'host', 'username', 'password', 'from_email', 'from_name' ) as $key ) {
		if ( ! is_string( $p[$key] ?? null ) || '' === $p[$key] || preg_match( '/[\r\n]/', $p[$key] ) ) { return false; }
	}
	if ( ! is_email( $p['from_email'] ) || ! in_array( $p['encryption'] ?? '', array( 'tls', 'ssl' ), true ) || ! in_array( (int) ( $p['port'] ?? 0 ), array( 465, 587 ), true ) ) { return false; }
	return $pre;
}, 1, 2 );

add_action( 'phpmailer_init', static function ( $mailer ) {
	$p = latoc_operator_mail_policy();
	if ( 'smtp' !== ( $p['mode'] ?? '' ) ) { return; }
	$mailer->isSMTP();
	$mailer->Host = $p['host'];
	$mailer->Port = (int) $p['port'];
	$mailer->SMTPSecure = $p['encryption'];
	$mailer->SMTPAutoTLS = false;
	$mailer->SMTPAuth = true;
	$mailer->Username = $p['username'];
	$mailer->Password = $p['password'];
	$mailer->SMTPDebug = 0;
	$mailer->Timeout = 10;
	$mailer->SMTPKeepAlive = false;
	$mailer->SMTPOptions = array( 'ssl' => array( 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false ) );
	$mailer->setFrom( $p['from_email'], $p['from_name'], false );
	$mailer->Sender = $p['from_email'];
	$mailer->clearReplyTos();
	$mailer->addReplyTo( $p['reply_to'] ?? $p['from_email'] );
} );

add_action( 'send_headers', static function () {
	header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
	header( 'Cache-Control: no-store' );
} );
