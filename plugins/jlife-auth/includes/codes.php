<?php
/**
 * One-time sign-in codes (#58, D7).
 *
 * - 6 digits, single use, valid 10 minutes, stored only as a keyed hash.
 * - At most 5 wrong guesses per code; then the code is void.
 * - Requests are rate-limited per email address and per IP address.
 * - No account enumeration: requesting a code answers the same way whether
 *   or not the address belongs to an account.
 * - The email contains the code only, never a sign-in link.
 * - Codes are for participant accounts only (see eligibility.php).
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_AUTH_CODE_TTL        = 600; // 10 minutes.
const JLIFE_AUTH_MAX_ATTEMPTS    = 5;
const JLIFE_AUTH_EMAIL_LIMIT     = 3; // Codes per email per window.
const JLIFE_AUTH_EMAIL_WINDOW    = 900; // 15 minutes.
const JLIFE_AUTH_IP_LIMIT        = 30; // Codes per IP per window (see jlife_auth_ip_limit()).
const JLIFE_AUTH_IP_LIMIT_MAX    = 200; // Highest override honored.
const JLIFE_AUTH_IP_LIMIT_OPTION = 'jlife_auth_ip_limit_override';
const JLIFE_AUTH_IP_WINDOW       = 3600; // 1 hour.
const JLIFE_AUTH_PURPOSES        = array( 'signin', 'join' );
const JLIFE_AUTH_CODE_KEY_PREFIX = 'jlife_auth_code_';

/**
 * Normalize an email address.
 *
 * @param string $email Raw email.
 * @return string Lowercased, trimmed; '' if invalid.
 */
function jlife_auth_normalize_email( $email ) {
	$email = strtolower( trim( (string) $email ) );
	return is_email( $email ) ? $email : '';
}

/**
 * Keyed hash used for storage keys and code hashes (never the raw value).
 *
 * @param string $value Value.
 * @return string
 */
function jlife_auth_hash( $value ) {
	return hash_hmac( 'sha256', (string) $value, wp_salt( 'auth' ) );
}

/**
 * Transient key for an email's pending code.
 *
 * @param string $email Normalized email.
 * @return string
 */
function jlife_auth_code_key( $email ) {
	return JLIFE_AUTH_CODE_KEY_PREFIX . substr( jlife_auth_hash( 'code|' . $email ), 0, 40 );
}

/**
 * Count a request against a rate-limit bucket.
 *
 * @param string $bucket Bucket identity.
 * @param int    $limit  Max requests per window.
 * @param int    $window Window in seconds.
 * @return bool True if this request is within the limit.
 */
function jlife_auth_rate_ok( $bucket, $limit, $window ) {
	$key   = 'jlife_auth_rl_' . substr( jlife_auth_hash( 'rl|' . $bucket ), 0, 40 );
	$state = get_transient( $key );
	$now   = time();
	if ( ! is_array( $state ) || $state['reset'] <= $now ) {
		$state = array(
			'count' => 0,
			'reset' => $now + $window,
		);
	}
	++$state['count'];
	set_transient( $key, $state, max( 1, $state['reset'] - $now ) );
	return $state['count'] <= $limit;
}

/**
 * A whole number from 1 up, as an integer or a string of digits; else 0.
 *
 * @param mixed $value Value.
 * @return int
 */
function jlife_auth_positive_int( $value ) {
	if ( is_string( $value ) && ctype_digit( $value ) ) {
		$value = (int) $value;
	}
	return is_int( $value ) && $value > 0 ? $value : 0;
}

/**
 * This site's event-day override, while it is valid and has not lapsed.
 *
 * It is a stored option, not a wp-config.php constant: the portable installer
 * generates and hash-checks wp-config.php, so that file cannot be edited.
 *
 * @return array|null { limit: int, expires: int (Unix time) }
 */
function jlife_auth_ip_limit_override() {
	$stored  = get_option( JLIFE_AUTH_IP_LIMIT_OPTION );
	$limit   = is_array( $stored ) ? jlife_auth_positive_int( $stored['limit'] ?? null ) : 0;
	$expires = is_array( $stored ) ? jlife_auth_positive_int( $stored['expires'] ?? null ) : 0;
	if ( ! $limit || $expires <= time() ) {
		return null;
	}
	return array(
		'limit'   => min( $limit, JLIFE_AUTH_IP_LIMIT_MAX ),
		'expires' => $expires,
	);
}

/**
 * The stored override read past the object cache, to check what was persisted.
 *
 * @return mixed False when there is none.
 */
function jlife_auth_stored_ip_limit_override() {
	wp_cache_delete( JLIFE_AUTH_IP_LIMIT_OPTION, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	return get_option( JLIFE_AUTH_IP_LIMIT_OPTION );
}

/**
 * Set the event-day override (`wp jlife auth ip-limit`).
 *
 * @param mixed    $limit Codes per IP per window; capped at JLIFE_AUTH_IP_LIMIT_MAX.
 * @param mixed    $hours Hours until it lapses, 1 to 72.
 * @param int|null $now   Unix time the hours count from; null for the current time.
 * @return string|WP_Error 'saved', or 'unchanged' when exactly this was already
 *                         stored; an error for an invalid value or a failed write.
 */
function jlife_auth_set_ip_limit_override( $limit, $hours = 24, $now = null ) {
	$limit = jlife_auth_positive_int( $limit );
	$hours = jlife_auth_positive_int( $hours );
	if ( ! $limit || ! $hours || $hours > 72 ) {
		return new WP_Error( 'jlife_auth_ip_limit_value', 'Nothing changed. The limit must be a whole number from 1 up, and --hours a whole number from 1 to 72.' );
	}
	$intended = array(
		'limit'   => min( $limit, JLIFE_AUTH_IP_LIMIT_MAX ),
		'expires' => ( $now ?? time() ) + $hours * HOUR_IN_SECONDS,
	);
	if ( update_option( JLIFE_AUTH_IP_LIMIT_OPTION, $intended, false ) ) {
		return 'saved';
	}
	// False means either "already that value" or a failed write.
	if ( jlife_auth_stored_ip_limit_override() === $intended ) {
		return 'unchanged';
	}
	return new WP_Error( 'jlife_auth_ip_limit_save', 'The override could not be saved. Check the current limit and the database.' );
}

/**
 * Remove the event-day override.
 *
 * @return string|WP_Error 'removed', or 'absent' when none was stored; an error
 *                         when it is still there.
 */
function jlife_auth_clear_ip_limit_override() {
	if ( delete_option( JLIFE_AUTH_IP_LIMIT_OPTION ) ) {
		return 'removed';
	}
	// False means either "nothing to delete" or a failed delete.
	if ( false === jlife_auth_stored_ip_limit_override() ) {
		return 'absent';
	}
	return new WP_Error( 'jlife_auth_ip_limit_clear', 'The override could not be removed and may still apply. Check the database.' );
}

/**
 * Codes one IP address may request per window (#323 D2). All sent mail shares
 * the provider's daily quota (docs/staging-latoc.md, "Email budget").
 *
 * @return int
 */
function jlife_auth_ip_limit() {
	$override = jlife_auth_ip_limit_override();
	return $override ? $override['limit'] : JLIFE_AUTH_IP_LIMIT;
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/class-jlife-auth-command.php';
	WP_CLI::add_command( 'jlife auth', 'Jlife_Auth_Command' );
}

/**
 * Request a sign-in or join code.
 *
 * For 'signin', a code is emailed only if the address has an account; the
 * answer is the same either way. For 'join', the invite is checked first by
 * the caller and the code is always sent (the account is created on verify).
 *
 * @param string $email   Email address.
 * @param string $purpose signin|join.
 * @param array  $payload Join details (first_name, invite_code, age_band, locale).
 * @param string $ip      Requester IP (for rate limiting).
 * @return true|WP_Error  WP_Error only for a malformed address or rate limiting.
 */
function jlife_auth_request_code( $email, $purpose = 'signin', $payload = array(), $ip = '' ) {
	$email = jlife_auth_normalize_email( $email );
	if ( '' === $email ) {
		return new WP_Error( 'jlife_auth_email', __( 'Please enter a valid email address.', 'jlife-auth' ) );
	}
	if ( ! in_array( $purpose, JLIFE_AUTH_PURPOSES, true ) ) {
		return new WP_Error( 'jlife_auth_purpose', 'Unknown purpose.' );
	}
	$email_ok = jlife_auth_rate_ok( 'email|' . $email, JLIFE_AUTH_EMAIL_LIMIT, JLIFE_AUTH_EMAIL_WINDOW );
	$ip_ok    = '' === $ip || jlife_auth_rate_ok( 'ip|' . $ip, jlife_auth_ip_limit(), JLIFE_AUTH_IP_WINDOW );
	if ( ! $email_ok || ! $ip_ok ) {
		return new WP_Error( 'jlife_auth_slow_down', __( 'Too many verification code requests from this network or for this email. Please wait up to an hour, or try again on mobile data.', 'jlife-auth' ) );
	}
	$existing = get_user_by( 'email', $email );
	if ( 'signin' === $purpose && ! $existing ) {
		return true; // Same answer as a real send: no account enumeration.
	}
	if ( $existing && ! jlife_auth_email_code_allowed( $existing->ID ) ) {
		// Staff sign in on the standard login, never with an emailed code. Same answer on screen.
		jlife_auth_send_staff_notice( $email, $payload );
		return true;
	}

	$code = sprintf( '%06d', random_int( 0, 999999 ) );
	set_transient(
		jlife_auth_code_key( $email ),
		array(
			'hash'     => jlife_auth_hash( 'otp|' . $email . '|' . $code ),
			'expires'  => time() + JLIFE_AUTH_CODE_TTL,
			'attempts' => 0,
			'purpose'  => $purpose,
			'payload'  => $payload,
		),
		JLIFE_AUTH_CODE_TTL
	);

	// The email is in the language the person chose on the form (D13), else the page's.
	list( $subject, $body ) = jlife_auth_in_locale(
		(string) ( $payload['locale'] ?? '' ),
		static function () use ( $code ) {
			return array(
				/* translators: %s: site name. */
				sprintf( __( 'Your %s verification code', 'jlife-auth' ), wp_specialchars_decode( apply_filters( 'jlife_auth_email_site_name', get_bloginfo( 'name' ) ), ENT_QUOTES ) ),
				sprintf(
					/* translators: %s: 6-digit code. */
					__( "Your 6-digit verification code is: %s\n\nIt works once and expires in 10 minutes.\nIf you did not ask for it, you can ignore this email.", 'jlife-auth' ),
					$code
				),
			);
		}
	);
	if ( ! wp_mail( $email, $subject, $body ) ) {
		// The participant sees the same answer either way (no enumeration);
		// organizers find delivery problems in the server log.
		error_log( 'jlife-auth: sign-in code email could not be sent.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational signal, no personal data.
	}
	return true;
}

/**
 * Check a code. Single use; void after too many wrong guesses or expiry.
 *
 * @param string $email Email address.
 * @param string $code  Code as typed.
 * @return array|WP_Error { purpose, payload } on success.
 */
function jlife_auth_check_code( $email, $code ) {
	$email   = jlife_auth_normalize_email( $email );
	$invalid = new WP_Error( 'jlife_auth_code', __( 'That verification code is not valid. Please check it or ask for a new one.', 'jlife-auth' ) );
	if ( '' === $email ) {
		return $invalid;
	}
	$key   = jlife_auth_code_key( $email );
	$state = get_transient( $key );
	if ( ! is_array( $state ) || $state['expires'] < time() || $state['attempts'] >= JLIFE_AUTH_MAX_ATTEMPTS ) {
		delete_transient( $key );
		return $invalid;
	}
	$code = preg_replace( '/\D/', '', (string) $code );
	if ( ! hash_equals( $state['hash'], jlife_auth_hash( 'otp|' . $email . '|' . $code ) ) ) {
		++$state['attempts'];
		set_transient( $key, $state, max( 1, $state['expires'] - time() ) );
		return $invalid;
	}
	delete_transient( $key );
	return array(
		'purpose' => $state['purpose'],
		'payload' => $state['payload'],
	);
}
