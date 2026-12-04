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
function latoc_operator_mail_guard( $pre, $atts ) {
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
	// Recipients: an exact-address roster (default), or "any" for a staging vhost whose
	// whole site is behind private HTTP access, so testers can invite testers without an
	// operator. Anything else fails closed. Cc/Bcc stay refused either way.
	$recipients = $p['recipient_policy'] ?? 'allowlist';
	if ( 'allowlist' === $recipients ) {
		$allowed = array_map( 'strtolower', (array) ( $p['approved_recipients'] ?? array() ) );
		foreach ( $addresses as $address ) { if ( ! in_array( $address, $allowed, true ) ) { return false; } }
	} elseif ( 'any' !== $recipients ) {
		return false;
	}
	foreach ( array( 'host', 'username', 'password', 'from_email', 'from_name' ) as $key ) {
		if ( ! is_string( $p[$key] ?? null ) || '' === $p[$key] || preg_match( '/[\r\n]/', $p[$key] ) ) { return false; }
	}
	if ( ! is_email( $p['from_email'] ) || ! in_array( $p['encryption'] ?? '', array( 'tls', 'ssl' ), true ) || ! in_array( (int) ( $p['port'] ?? 0 ), array( 465, 587 ), true ) ) { return false; }
	return null !== $pre ? $pre : latoc_operator_smtp_send( $atts, $p );
}
add_filter( 'pre_wp_mail', 'latoc_operator_mail_guard', 1, 2 );

/** Configure from the validated per-send snapshot, never a second file read. */
function latoc_operator_configure_smtp( $mailer, $p ) {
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
}

/**
 * Keep WordPress's header/attachment handling with a fresh, isolated mailer.
 * Reuses jlife-auth's temporary-hook/restore pattern; policy changes apply to
 * the next send, never turn this already validated send into PHP mail().
 */
function latoc_operator_smtp_send( $atts, $policy ) {
	global $phpmailer;
	$previous = $phpmailer;
	$configure = static function ( $mailer ) use ( $policy ) {
		latoc_operator_configure_smtp( $mailer, $policy );
	};
	remove_filter( 'pre_wp_mail', 'latoc_operator_mail_guard', 1 );
	add_action( 'phpmailer_init', $configure, PHP_INT_MAX );
	$sent = false;
	try {
		$class = is_object( $previous ) ? get_class( $previous ) : null;
		$phpmailer = $class ? new $class( true ) : null;
		$sent = wp_mail( $atts['to'], $atts['subject'], $atts['message'], $atts['headers'] ?? array(), $atts['attachments'] ?? array(), $atts['embeds'] ?? array() );
	} catch ( Throwable $error ) {
		// No raw SMTP errors, secrets, recipients or message bodies in logs.
		$sent = false;
	} finally {
		if ( is_object( $phpmailer ) && $phpmailer !== $previous ) { $phpmailer->smtpClose(); }
		$phpmailer = $previous;
		remove_action( 'phpmailer_init', $configure, PHP_INT_MAX );
		add_filter( 'pre_wp_mail', 'latoc_operator_mail_guard', 1, 2 );
	}
	return $sent;
}

add_action( 'send_headers', static function () {
	header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
	header( 'Cache-Control: no-store' );
} );
