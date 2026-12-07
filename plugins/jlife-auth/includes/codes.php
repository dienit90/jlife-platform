<?php
/**
 * One-time sign-in codes (#58, D7).
 *
 * - 6 digits, single use, valid 10 minutes, stored only as a keyed hash.
 * - At most 5 wrong guesses per code; then the code is void.
 * - Requests are rate-limited per email address and per IP address.
 * - No account enumeration: requesting a code answers the same way whether
 *   or not the address belongs to an account.
 * - The email has a "Continue signing in" button (#323). It only reopens the
 *   code screen, in any browser, for 60 minutes: it never signs anyone in, and
 *   opening it changes nothing. The code is always required.
 * - Codes are for participant accounts only (see eligibility.php).
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_AUTH_CODE_TTL        = 600; // 10 minutes.
const JLIFE_AUTH_RESUME_TTL      = 3600; // 60 minutes: the email's button, and the details behind it.
const JLIFE_AUTH_MAX_ATTEMPTS    = 5;
const JLIFE_AUTH_EMAIL_LIMIT     = 3; // Codes per email per window.
const JLIFE_AUTH_EMAIL_WINDOW    = 900; // 15 minutes.
const JLIFE_AUTH_IP_LIMIT        = 30; // Codes per IP per window (see jlife_auth_ip_limit()).
const JLIFE_AUTH_IP_LIMIT_MAX    = 200; // Highest override honored.
const JLIFE_AUTH_IP_LIMIT_OPTION = 'jlife_auth_ip_limit_override';
const JLIFE_AUTH_IP_WINDOW       = 3600; // 1 hour.
const JLIFE_AUTH_REPEAT_WINDOW   = 30; // Seconds in which the same form sent again sends nothing (a double tap).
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
 * Keyed hash of a resume token. Only this is stored, never the token.
 *
 * @param string $token Token from the email's button.
 * @return string
 */
function jlife_auth_resume_hash( $token ) {
	return jlife_auth_hash( 'resume|' . $token );
}

/**
 * Transient key that leads from a resume token to the email address.
 *
 * @param string $hash jlife_auth_resume_hash().
 * @return string
 */
function jlife_auth_resume_key( $hash ) {
	return 'jlife_auth_resume_' . substr( $hash, 0, 40 );
}

/**
 * Transient key for one code's wrong guesses. Kept apart from the code itself,
 * so a wrong guess that lands late can never bring a used code back.
 *
 * @param array $state Pending record.
 * @return string
 */
function jlife_auth_tries_key( $state ) {
	return 'jlife_auth_tries_' . substr( jlife_auth_hash( 'tries|' . ( $state['resume'] ?? $state['hash'] ) ), 0, 40 );
}

/**
 * Can this pending record's code still be entered (not expired, not guessed out)?
 *
 * @param array $state Pending record.
 * @return bool
 */
function jlife_auth_code_is_live( $state ) {
	return $state['expires'] >= time() && (int) get_transient( jlife_auth_tries_key( $state ) ) < JLIFE_AUTH_MAX_ATTEMPTS;
}

/**
 * What a resume link leads to. Reads only. A link works only with the code of
 * its own email, and the newest email wins.
 *
 * @param string $token Token from the address or form.
 * @return array { status: live|expired|older|gone, email: string, state: array } `expired` means the code is, not the link.
 */
function jlife_auth_resume_lookup( $token ) {
	$out = array(
		'status' => 'gone',
		'email'  => '',
		'state'  => array(),
	);
	if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', (string) $token ) ) {
		return $out;
	}
	$hash  = jlife_auth_resume_hash( $token );
	$email = get_transient( jlife_auth_resume_key( $hash ) );
	$state = is_string( $email ) ? get_transient( jlife_auth_code_key( $email ) ) : false;
	if ( ! is_array( $state ) ) {
		return $out;
	}
	$out['email'] = $email;
	if ( ! hash_equals( (string) ( $state['resume'] ?? '' ), $hash ) ) {
		$out['status'] = 'older';
		return $out;
	}
	$out['state']  = $state;
	$out['status'] = jlife_auth_code_is_live( $state ) ? 'live' : 'expired';
	return $out;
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
 * Wait up to 5 seconds for a database lock. It ends with the request, or with
 * jlife_auth_unlock(). Callers must stay correct without it: it may time out, or
 * the host may not allow it.
 *
 * @param string $what What is locked, on this site.
 * @return string Lock name.
 */
function jlife_auth_lock( $what ) {
	global $wpdb;
	$name = 'jlife_auth_' . substr( jlife_auth_hash( 'lock|' . $wpdb->prefix . '|' . $what ), 0, 40 );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a database lock, not data.
	$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) );
	return $name;
}

/**
 * Free a lock before the request ends. Does nothing if this request never got it.
 *
 * @param string $name From jlife_auth_lock().
 */
function jlife_auth_unlock( $name ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a database lock, not data.
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
}

/**
 * Transient key for the last code request accepted for an address. It holds only
 * a keyed hash of what was asked, and is set whether or not there is an account.
 *
 * @param string $email Normalized email.
 * @return string
 */
function jlife_auth_asked_key( $email ) {
	return 'jlife_auth_asked_' . substr( jlife_auth_hash( 'asked|' . $email ), 0, 40 );
}

/**
 * Count a code request against the limits, unless it only repeats the last one.
 * One request at a time per address, so two taps at once cannot both pass.
 * Without the lock the request goes on as usual: at worst a second email, within
 * the limits.
 *
 * @param string $email Normalized email.
 * @param string $asked Keyed hash of what is asked.
 * @param string $ip    Requester IP, or ''.
 * @param bool   $once  Is a repeat within JLIFE_AUTH_REPEAT_WINDOW to be skipped.
 * @return string ok|repeat|limited
 */
function jlife_auth_admit_request( $email, $asked, $ip, $once ) {
	$lock = jlife_auth_lock( 'request|' . $email );
	$key  = jlife_auth_asked_key( $email );
	if ( $once && hash_equals( $asked, (string) get_transient( $key ) ) ) {
		jlife_auth_unlock( $lock );
		return 'repeat';
	}
	$email_ok = jlife_auth_rate_ok( 'email|' . $email, JLIFE_AUTH_EMAIL_LIMIT, JLIFE_AUTH_EMAIL_WINDOW );
	$ip_ok    = '' === $ip || jlife_auth_rate_ok( 'ip|' . $ip, jlife_auth_ip_limit(), JLIFE_AUTH_IP_WINDOW );
	if ( $email_ok && $ip_ok ) {
		set_transient( $key, $asked, JLIFE_AUTH_REPEAT_WINDOW );
	}
	jlife_auth_unlock( $lock );
	return $email_ok && $ip_ok ? 'ok' : 'limited';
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
 * @param bool   $once    True for the sign-in and join forms: the same request again within 30 seconds (a double tap) sends and counts nothing. "Send a new code" always sends.
 * @return true|WP_Error  WP_Error only for a malformed address or rate limiting.
 */
function jlife_auth_request_code( $email, $purpose = 'signin', $payload = array(), $ip = '', $once = false ) {
	$email = jlife_auth_normalize_email( $email );
	if ( '' === $email ) {
		return new WP_Error( 'jlife_auth_email', __( 'Please enter a valid email address.', 'jlife-auth' ) );
	}
	if ( ! in_array( $purpose, JLIFE_AUTH_PURPOSES, true ) ) {
		return new WP_Error( 'jlife_auth_purpose', 'Unknown purpose.' );
	}
	// Before the account lookup, so the answer never depends on it. The page's language counts: it is a sign-in email's language.
	$asked    = jlife_auth_hash( 'asked|' . wp_json_encode( array( $email, $purpose, $payload, determine_locale() ) ) );
	$admitted = jlife_auth_admit_request( $email, $asked, $ip, $once );
	if ( 'repeat' === $admitted ) {
		return true;
	}
	if ( 'limited' === $admitted ) {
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

	$code   = sprintf( '%06d', random_int( 0, 999999 ) );
	$token  = bin2hex( random_bytes( 32 ) );
	$resume = jlife_auth_resume_hash( $token );
	set_transient(
		jlife_auth_code_key( $email ),
		array(
			'hash'    => jlife_auth_hash( 'otp|' . $email . '|' . $code ),
			'expires' => time() + JLIFE_AUTH_CODE_TTL,
			'resume'  => $resume,
			'purpose' => $purpose,
			'payload' => $payload,
		),
		JLIFE_AUTH_RESUME_TTL
	);
	set_transient( jlife_auth_resume_key( $resume ), $email, JLIFE_AUTH_RESUME_TTL );

	// The email is in the language the person chose on the form (D13), else the page's.
	$message = jlife_auth_in_locale(
		(string) ( $payload['locale'] ?? '' ),
		static function () use ( $code, $token, $purpose, $payload ) {
			return jlife_auth_code_message( $code, $token, 'join' === $purpose ? jlife_auth_join_mode( (string) ( $payload['mode'] ?? '' ) ) : 'signin' );
		}
	);
	if ( ! jlife_auth_send_code_mail( $email, $message ) ) {
		// The participant sees the same answer either way (no enumeration);
		// organizers find delivery problems in the server log.
		error_log( 'jlife-auth: sign-in code email could not be sent.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational signal, no personal data.
	}
	return true;
}

/**
 * The site's name as emails and the code page give it (LATOC).
 *
 * @return string Plain text.
 */
function jlife_auth_site_name() {
	return wp_specialchars_decode( apply_filters( 'jlife_auth_email_site_name', get_bloginfo( 'name' ) ), ENT_QUOTES );
}

/**
 * The code email, in the language in effect. Its first line says what the code
 * is for. Nothing the requester typed (a name, a group name) is ever in it,
 * because the requester may not be the person who owns the address.
 *
 * @param string $code  6-digit code.
 * @param string $token Resume token.
 * @param string $kind  signin|invite|solo|start|wait.
 * @return array { subject, text, html }
 */
function jlife_auth_code_message( $code, $token, $kind ) {
	$site  = jlife_auth_site_name();
	$kinds = array(
		/* translators: %s: site name. */
		'signin' => __( "You're signing in to %s.", 'jlife-auth' ),
		/* translators: %s: site name. */
		'invite' => __( "You're joining a group on %s.", 'jlife-auth' ),
		/* translators: %s: site name. */
		'solo'   => __( "You're joining %s to read on your own.", 'jlife-auth' ),
		/* translators: %s: site name. */
		'start'  => __( "You're starting a group on %s.", 'jlife-auth' ),
		/* translators: %s: site name. */
		'wait'   => __( "You're signing up on %s to start Dec 20.", 'jlife-auth' ),
	);
	$vi    = 0 === strpos( determine_locale(), 'vi' );
	$url   = add_query_arg(
		array(
			'resume' => $token,
			'lang'   => $vi ? 'vi' : 'en',
		),
		home_url( '/signin/' )
	);
	$what  = sprintf( $kinds[ $kind ], $site );
	$label = __( 'Your 6-digit verification code:', 'jlife-auth' );
	$tap   = __( 'Copy the code, then tap:', 'jlife-auth' );
	/* translators: %s: site name. */
	$button = sprintf( __( 'Continue signing in to %s', 'jlife-auth' ), $site );
	$once   = sprintf(
		/* translators: %d: minutes the code lasts. */
		__( 'The code works once and expires in %d minutes. If you have more than one email, use the newest.', 'jlife-auth' ),
		(int) ( JLIFE_AUTH_CODE_TTL / MINUTE_IN_SECONDS )
	);
	$ignore = __( "Didn't ask for this? Ignore this email and don't share the code.", 'jlife-auth' );
	return array(
		/* translators: %s: site name. */
		'subject' => sprintf( __( 'Your %s verification code', 'jlife-auth' ), $site ),
		'text'    => "{$what}\n\n{$label} {$code}\n\n{$tap}\n{$button}:\n{$url}\n\n{$once}\n{$ignore}\n",
		'html'    => '<!doctype html><html lang="' . ( $vi ? 'vi' : 'en' ) . '"><body style="margin:0;padding:20px;font-family:Arial,sans-serif;font-size:16px;line-height:1.5;color:#222">' . "\n"
			. '<p>' . esc_html( $what ) . "</p>\n"
			. '<p>' . esc_html( $label ) . '<br><strong style="font-size:28px;letter-spacing:4px">' . esc_html( $code ) . "</strong></p>\n"
			. '<p>' . esc_html( $tap ) . "</p>\n"
			. '<p><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:14px 20px;border-radius:8px;background:#2b5cab;color:#fff;text-decoration:none;font-weight:bold">' . esc_html( $button ) . "</a></p>\n"
			. '<p>' . esc_html( $once ) . '<br>' . esc_html( $ignore ) . "</p>\n</body></html>",
	);
}

/**
 * Send the code email as HTML with a plain-text part, like the reminders.
 *
 * @param string $email   Recipient.
 * @param array  $message jlife_auth_code_message().
 * @return bool
 */
function jlife_auth_send_code_mail( $email, $message ) {
	$alt = static function ( $mailer ) use ( $message ) {
		$mailer->AltBody = $message['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's property.
	};
	add_action( 'phpmailer_init', $alt, 5 );
	try {
		return wp_mail( $email, $message['subject'], $message['html'], array( 'Content-Type: text/html; charset=UTF-8' ) );
	} finally {
		remove_action( 'phpmailer_init', $alt, 5 );
	}
}

/**
 * Use up the code that was just checked, atomically: two requests at once never
 * both use it, and a newer code saved in the meantime is left alone (this one is
 * then refused). The row stays, emptied, until it expires.
 *
 * @param string $key   jlife_auth_code_key().
 * @param array  $state The pending record that was checked.
 * @return bool
 */
function jlife_auth_claim_code( $key, $state ) {
	if ( wp_using_ext_object_cache() ) {
		return delete_transient( $key ); // Not in the options table: single use still holds, but a newer code saved at that instant is lost.
	}
	global $wpdb;
	$unique = $state['resume'] ?? $state['hash']; // The email's own token: two emails can carry the same six digits. A record from before #323 has none.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the atomic claim; the cached copy is dropped below.
	$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = '' WHERE option_name = %s AND option_value LIKE %s", '_transient_' . $key, '%' . $wpdb->esc_like( $unique ) . '%' ) );
	wp_cache_delete( '_transient_' . $key, 'options' );
	return 1 === $claimed;
}

/**
 * Check a code. Single use; void after too many wrong guesses or expiry. The
 * record of an unusable code is kept, so its email's button can still offer a
 * new one.
 *
 * @param string $email Email address.
 * @param string $code  Code as typed.
 * @param string $token Resume token, when the code was entered from the email's button: only that email's code counts.
 * @return array|WP_Error { purpose, payload } on success.
 */
function jlife_auth_check_code( $email, $code, $token = '' ) {
	$email   = jlife_auth_normalize_email( $email );
	$invalid = new WP_Error( 'jlife_auth_code', __( 'That verification code is not valid. Please check it or ask for a new one.', 'jlife-auth' ) );
	if ( '' === $email ) {
		return $invalid;
	}
	$key   = jlife_auth_code_key( $email );
	$state = get_transient( $key );
	if ( ! is_array( $state ) || ! jlife_auth_code_is_live( $state ) ) {
		return $invalid;
	}
	if ( '' !== $token && ! hash_equals( (string) ( $state['resume'] ?? '' ), jlife_auth_resume_hash( $token ) ) ) {
		return $invalid; // A newer email was sent; this is not a guess at its code.
	}
	$code = preg_replace( '/\D/', '', (string) $code );
	if ( ! hash_equals( $state['hash'], jlife_auth_hash( 'otp|' . $email . '|' . $code ) ) ) {
		$tries = jlife_auth_tries_key( $state );
		set_transient( $tries, (int) get_transient( $tries ) + 1, JLIFE_AUTH_CODE_TTL );
		return $invalid;
	}
	if ( ! jlife_auth_claim_code( $key, $state ) ) {
		return $invalid;
	}
	delete_transient( jlife_auth_resume_key( (string) ( $state['resume'] ?? '' ) ) );
	delete_transient( jlife_auth_asked_key( $email ) ); // Signing out and in again at once sends a new code.
	return array(
		'purpose' => $state['purpose'],
		'payload' => $state['payload'],
	);
}
