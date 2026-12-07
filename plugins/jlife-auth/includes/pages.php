<?php
/**
 * Participant pages: /join, /signin, /consent (#58).
 *
 * Minimal, mobile-first, self-contained pages (styled properly in M6).
 * Every form carries a nonce; every output is escaped; pages are noindex.
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'jlife_auth_add_rewrites' );

/**
 * Routes.
 */
function jlife_auth_add_rewrites() {
	add_rewrite_rule( '^(join|signin|consent)/?$', 'index.php?jlife_auth=$matches[1]', 'top' );
}

add_filter( 'query_vars', 'jlife_auth_query_vars' );

/**
 * Register the route query var.
 *
 * @param array $vars Query vars.
 * @return array
 */
function jlife_auth_query_vars( $vars ) {
	$vars[] = 'jlife_auth';
	return $vars;
}

/**
 * Is the visitor inside an app's built-in browser (sessions may not stick)?
 *
 * @return bool
 */
function jlife_auth_in_app_browser() {
	$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
	return (bool) preg_match( '/FBAN|FBAV|FB_IAB|Messenger|Instagram|Zalo|Line\/|MicroMessenger/i', $ua );
}

/**
 * Where to go after signing in (validated local path only).
 *
 * @return string
 */
function jlife_auth_redirect_target() {
	// phpcs:ignore WordPress.Security.NonceVerification -- read-only redirect target, validated by jlife_auth_local_url().
	return jlife_auth_local_url( isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '' );
}

/**
 * An address on this site, or the home page when it is empty, elsewhere or over 2,000 characters.
 *
 * @param string $raw Address.
 * @return string
 */
function jlife_auth_local_url( $raw ) {
	// wp_validate_redirect() accepts '' as a valid (relative) location, so an
	// empty target must fall back explicitly or the redirect goes nowhere.
	$target = '' === $raw ? '' : wp_validate_redirect( $raw, '' );
	return '' === $target || strlen( $target ) > 2000 ? home_url( '/' ) : $target;
}

/**
 * Send a complete page and stop.
 *
 * @param string $title Page title.
 * @param string $body  Escaped HTML body.
 */
function jlife_auth_send_page( $title, $body ) {
	$headers = jlife_auth_page_headers();
	// A seam for tests, which cannot survive the exit below: a callback may throw to stop here.
	do_action( 'jlife_auth_page_will_send', $title, $body );
	nocache_headers();
	foreach ( $headers as $name => $value ) {
		header( $name . ': ' . $value );
	}
	echo jlife_auth_page_html( $title, $body ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- body is built from escaped parts.
	exit;
}

/**
 * The headers every sign-in, join and consent page sends (besides the no-cache
 * ones). `Referrer-Policy: no-referrer` because /join?code= carries an invite
 * code in its address: a link or asset on the page must never pass that address
 * on (#330). The same pattern as the unsubscribe page's token link.
 *
 * @return array<string, string> Header name => value.
 */
function jlife_auth_page_headers() {
	/**
	 * Filters the headers of a sign-in page (a seam for tests; do not weaken the referrer policy).
	 *
	 * @param array<string, string> $headers Header name => value.
	 */
	return (array) apply_filters(
		'jlife_auth_page_headers',
		array(
			'Content-Type'    => 'text/html; charset=utf-8',
			'X-Robots-Tag'    => 'noindex, nofollow',
			'Referrer-Policy' => 'no-referrer',
		)
	);
}

/**
 * A complete sign-in page: language links, the body and the Help, Rules and
 * Privacy links at the foot.
 *
 * @param string $title Page title.
 * @param string $body  Escaped HTML body.
 * @return string
 */
function jlife_auth_page_html( $title, $body ) {
	$hint = jlife_auth_in_app_browser()
		? '<p class="jl-hint">' . esc_html__( 'Tip: open this page in Safari or Chrome so you stay signed in. (Tap ••• then "Open in browser".)', 'jlife-auth' ) . '</p>'
		: '';
	$lang = jlife_auth_language_links( false !== strpos( $body, 'id="jl-form"' ) );
	// After a language button (a POST), turn this history entry into a plain visit of its address
	// (?lang= and any invite code are in it), so Back from LATOC Home or Help reloads the form instead
	// of asking to resend it (ERR_CACHE_MISS, R18-01). Only here: re-showing a "Send my code" answer
	// that way could get a second code sent.
	$history = jlife_auth_is_relang() ? '<script>if(window.history&&history.replaceState){history.replaceState(null,"",location.href);}</script>' : '';
	return '<!doctype html><html lang="' . esc_attr( str_replace( '_', '-', determine_locale() ) ) . '"><head><meta charset="utf-8">'
		. '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer">'
		. jlife_auth_launcher_head_tags()
		. '<title>' . esc_html( $title ) . '</title>'
		. '<style>body{font-family:system-ui,-apple-system,sans-serif;max-width:30rem;margin:0 auto;padding:1.25rem;line-height:1.5;color:#1d1d1f;background:#fff;display:flex;flex-direction:column}'
		. 'h1{overflow-wrap:anywhere}a:focus-visible,button:focus-visible,input:focus-visible,select:focus-visible{outline:3px solid #b45309;outline-offset:2px}'
		. 'label{display:block;margin:1rem 0 .25rem;font-weight:600}input[type=text],input[type=email],select{width:100%;box-sizing:border-box;padding:.75rem;font-size:1.1rem;border:1px solid #888;border-radius:.5rem}'
		. 'input[inputmode=numeric]{letter-spacing:.3em;font-size:1.4rem}button{margin-top:1.25rem;width:100%;padding:.9rem;font-size:1.1rem;border:0;border-radius:.5rem;background:#2b5cab;color:#fff}'
		. '.jl-err{background:#fde8e8;padding:.75rem;border-radius:.5rem}.jl-ok{background:#e7f5ea;padding:.75rem;border-radius:.5rem}.jl-hint{background:#fff6dc;padding:.75rem;border-radius:.5rem}'
		. 'button.jl-secondary{min-height:44px;background:#fff;color:#2b5cab;border:2px solid #2b5cab;font-size:1rem;margin-top:.75rem}'
		. 'fieldset{border:0;padding:0;margin:1rem 0 0}.jl-radio label{font-weight:400;margin:.4rem 0}'
		. '.jl-lang{order:-1;text-align:right;font-size:.9rem;margin:0}.jl-lang button{display:inline-block;width:auto;min-width:44px;min-height:44px;margin:0;padding:.5rem .6rem;font-size:.9rem;background:none;color:#2b5cab;text-decoration:underline;cursor:pointer}'
		. '.jl-lang a{display:inline-block;box-sizing:border-box;min-width:44px;min-height:44px;padding:.6rem .5rem}.jl-lang [aria-current]{font-weight:700;color:#1d1d1f;text-decoration:none}'
		. 'a.jl-btn{display:block;margin-top:1.25rem;padding:.9rem;text-align:center;border-radius:.5rem;background:#2b5cab;color:#fff;text-decoration:none;font-size:1.1rem}'
		. '.jl-help-links{margin-top:2rem;text-align:center;font-size:.875rem}.jl-help-links a{display:inline-block;box-sizing:border-box;min-width:44px;min-height:44px;padding:.75rem .5rem}</style></head><body>'
		// The language switch comes last in the markup so Enter in a field still presses the form's own button; CSS shows it first.
		. $hint . $body . jlife_auth_help_footer() . $lang . $history . '</body></html>';
}

/**
 * The home-screen launcher tags (#251): the shared helper belongs to
 * jlife-challenges, so signed-out pages ask it. Empty when it is not active.
 *
 * @return string Escaped HTML.
 */
function jlife_auth_launcher_head_tags() {
	return function_exists( 'jlife_challenges_launcher_head_tags' ) ? jlife_challenges_launcher_head_tags() : '';
}

/**
 * The Help, Rules and Privacy links for the foot of the page (#65): the pages and
 * their language belong to jlife-challenges, so this asks it. Empty when none of
 * the three pages is set up and published.
 *
 * @return string Escaped HTML.
 */
function jlife_auth_help_footer() {
	return function_exists( 'jlife_challenges_help_footer' ) ? jlife_challenges_help_footer() : '';
}

/**
 * Carry a signed-out visitor's picked language (`?lang=`) onto a link to another
 * sign-in page, so "Already joined? Sign in." from the Vietnamese form stays
 * Vietnamese. Signed-in people see their own chosen language, so nothing is added.
 *
 * @param string $url Link.
 * @return string
 */
function jlife_auth_keep_lang( $url ) {
	if ( is_user_logged_in() ) {
		return $url;
	}
	$lang = jlife_auth_visitor_pick();
	return '' === $lang ? $url : add_query_arg( 'lang', $lang, $url );
}

/**
 * "English | Tiếng Việt" switch for a signed-out visitor, so someone who reads
 * Vietnamese can change the page before signing up. Signed-in people see their own
 * chosen language (D13), so they get none.
 *
 * On a page with a form (`$in_form`) the two are buttons that send that form to
 * itself (POST, `jl_relang`, no validation, nothing saved): the page comes back in
 * the other language with everything typed still in place, and the email address
 * never goes in the address bar. Without a form they are plain `?lang=` links, only
 * on a page view.
 *
 * @param bool $in_form Does the page have the form `#jl-form`.
 * @return string Escaped HTML.
 */
function jlife_auth_language_links( $in_form = false ) {
	if ( is_user_logged_in() ) {
		return '';
	}
	if ( ! $in_form && ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) ) {
		return '';
	}
	$current = 0 === strpos( determine_locale(), 'vi' ) ? 'vi' : 'en';
	$items   = array();
	foreach ( array(
		'en' => 'English',
		'vi' => 'Tiếng Việt',
	) as $code => $label ) {
		$mark = $code === $current ? ' aria-current="true"' : '';
		$url  = esc_url( add_query_arg( 'lang', $code ) );
		if ( $in_form ) {
			$items[] = '<button type="submit" form="jl-form" name="jl_relang" value="' . esc_attr( $code ) . '" formaction="' . $url . '" formnovalidate formmethod="post" lang="' . esc_attr( $code ) . '"' . $mark . '>' . esc_html( $label ) . '</button>';
		} else {
			$items[] = '<a href="' . $url . '" hreflang="' . esc_attr( $code ) . '" lang="' . esc_attr( $code ) . '"' . $mark . '>' . esc_html( $label ) . '</a>';
		}
	}
	return '<p class="jl-lang" role="group" aria-label="' . esc_attr__( 'Language', 'jlife-auth' ) . '">' . implode( ' | ', $items ) . '</p>';
}

/**
 * Is this POST only a language switch (the buttons above)? Nothing is processed or
 * saved then: the page is shown again, in the other language, with the typed values.
 *
 * @return bool
 */
function jlife_auth_is_relang() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- shows the same page again; nothing is read beyond a display language or changed.
	return isset( $_POST['jl_relang'] ) && '' !== jlife_auth_visitor_pick();
}

/**
 * The language to pre-select on the join form: the page's own.
 *
 * @return string en_US|vi
 */
function jlife_auth_default_form_locale() {
	return 0 === strpos( determine_locale(), 'vi' ) ? 'vi' : 'en_US';
}

/**
 * Message box.
 *
 * @param string $text  Message.
 * @param string $kind  jl-err|jl-ok.
 * @return string
 */
function jlife_auth_box( $text, $kind = 'jl-err' ) {
	return '' === $text ? '' : '<p class="' . esc_attr( $kind ) . '" role="alert">' . esc_html( $text ) . '</p>';
}

/**
 * The join keys carried between the code page, its forms and the join work.
 *
 * @return string[]
 */
function jlife_auth_join_keys() {
	return array( 'mode', 'invite_code', 'group_name', 'first_name', 'age_band', 'locale', 'reminders' );
}

/**
 * The join details a posted form carries (empty for a plain sign-in). Used to
 * keep them through an error page, because the pending code may already be gone.
 * The caller has verified the nonce.
 *
 * @return array
 */
function jlife_auth_join_fields_from_post() {
	$join = array();
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by caller.
	if ( ! empty( $_POST['jl_join'] ) ) {
		foreach ( jlife_auth_join_keys() as $k ) {
			$join[ $k ] = isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	return $join;
}

/**
 * Hidden inputs that carry the join details (empty string for a sign-in).
 *
 * @param array $join Join form fields, or empty.
 * @return string Escaped HTML.
 */
function jlife_auth_join_hidden_inputs( $join ) {
	if ( empty( $join ) ) {
		return '';
	}
	$out = '<input type="hidden" name="jl_join" value="1">';
	foreach ( jlife_auth_join_keys() as $k ) {
		$out .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( (string) ( $join[ $k ] ?? '' ) ) . '">';
	}
	return $out;
}

/**
 * The "Send a new code" form: its own POST (nonce, email in the body, never in an
 * address). For a join it carries the join details, which are checked again as on
 * the first request.
 *
 * @param string $email Email the code went to.
 * @param array  $join  Join form fields, or empty for a sign-in.
 * @return string Escaped HTML.
 */
function jlife_auth_resend_form( $email, $join ) {
	$out = '<form method="post" id="jl-resend" class="jl-resend" novalidate>' . wp_nonce_field( 'jlife_auth_resend', '_jlife_resend', false, false )
		. '<input type="hidden" name="step" value="resend"><input type="hidden" name="email" value="' . esc_attr( $email ) . '">'
		. '<input type="hidden" name="jl_lang" value="' . esc_attr( 0 === strpos( determine_locale(), 'vi' ) ? 'vi' : 'en' ) . '">'
		. '<input type="hidden" name="redirect_to" value="' . esc_attr( jlife_auth_redirect_target() ) . '">';
	return $out . jlife_auth_join_hidden_inputs( $join ) . '<button type="submit" class="jl-secondary">' . esc_html__( 'Send a new code', 'jlife-auth' ) . '</button></form>';
}

/**
 * The "Your age" choice.
 *
 * @param string $band Chosen band, or ''.
 * @return string Escaped HTML.
 */
function jlife_auth_age_field( $band ) {
	return '<fieldset class="jl-radio"><legend><strong>' . esc_html__( 'Your age', 'jlife-auth' ) . '</strong></legend>'
		. '<label><input type="radio" name="age_band" value="adult"' . checked( $band, 'adult', false ) . ' required> ' . esc_html__( '18 or older', 'jlife-auth' ) . '</label>'
		. '<label><input type="radio" name="age_band" value="minor"' . checked( $band, 'minor', false ) . '> ' . esc_html__( '13 to 17', 'jlife-auth' ) . '</label>'
		. '<small>' . esc_html__( 'J-Life is for ages 13 and up.', 'jlife-auth' ) . '</small></fieldset>';
}

/**
 * The code field and its button.
 *
 * @return string Escaped HTML.
 */
function jlife_auth_code_field() {
	return '<label for="jl-code">' . esc_html__( '6-digit verification code', 'jlife-auth' ) . '</label>'
		. '<input id="jl-code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="7" required autofocus>'
		. '<button type="submit">' . esc_html__( 'Sign in', 'jlife-auth' ) . '</button>';
}

/**
 * Switch a form's buttons off once it is sent, so a double tap does not send it
 * twice; back on when the page is shown again from history.
 *
 * With `$sending` (the sign-in and join forms, whose button has no name to post)
 * the button is off at once and shows that text, and comes back after 15 seconds
 * if the page is still there. A language button changes nothing then.
 *
 * @param string $sending Text while sending, or ''.
 * @return string
 */
function jlife_auth_send_once_script( $sending = '' ) {
	return '<script>(function(t){var lang=false;'
		// A click always comes before the submit it causes, also for Enter and for the language field.
		. 'document.addEventListener("click",function(e){lang=!!(t&&e.target.closest&&e.target.closest("button[name=jl_relang]"));});'
		. 'document.querySelectorAll("form").forEach(function(f){var timer,all=f.querySelectorAll("button");'
		. 'if(t){all.forEach(function(b){b.jlText=b.textContent;b.setAttribute("aria-live","polite");});}'
		. 'function off(v){clearTimeout(timer);all.forEach(function(b){b.disabled=v;var s=v?t:b.jlText;if(t&&b.textContent!==s){b.textContent=s;}});}'
		. 'f.addEventListener("submit",function(){if(!t){setTimeout(function(){off(true);},0);}else if(!lang){off(true);timer=setTimeout(function(){off(false);},15000);}});'
		. 'window.addEventListener("pageshow",function(){off(false);});});})(' . wp_json_encode( $sending, JSON_HEX_TAG ) . ');</script>';
}

/**
 * The code-entry form.
 *
 * @param string $email  Email the code went to.
 * @param string $error  Error message.
 * @param array  $join   Join form fields this request sent, to keep for "Send a new code"; empty for a sign-in.
 * @param string $notice Status line, e.g. after a resend.
 * @return string
 */
function jlife_auth_code_form( $email, $error = '', $join = array(), $notice = '' ) {
	return '<h1>' . esc_html__( 'Check your email', 'jlife-auth' ) . '</h1>'
		/* translators: %s: email address. */
		. '<p>' . esc_html( sprintf( __( 'If %s can sign in, we just sent it a 6-digit verification code.', 'jlife-auth' ), $email ) ) . '</p>'
		/* translators: %s: site name. The quoted words are the button in the email. */
		. '<p>' . esc_html( sprintf( __( 'Open the email, copy the code and tap “Continue signing in to %s”. You can also enter the code here.', 'jlife-auth' ), jlife_auth_site_name() ) ) . '</p>'
		. '<p class="jl-hint">' . esc_html(
			sprintf(
				/* translators: %d: minutes the code lasts. */
				__( 'It usually arrives within a minute. Don’t see it? Check your Spam or Junk folder and mark it “Not spam”. The code works once and expires in %d minutes. If you ask for another code, use the newest email.', 'jlife-auth' ),
				(int) ( JLIFE_AUTH_CODE_TTL / MINUTE_IN_SECONDS )
			)
		) . '</p>'
		. jlife_auth_box( $notice, 'jl-ok' )
		. jlife_auth_box( $error )
		. '<form method="post" id="jl-form" novalidate>' . wp_nonce_field( 'jlife_auth_verify', '_jlife_auth', true, false )
		. '<input type="hidden" name="step" value="verify"><input type="hidden" name="email" value="' . esc_attr( $email ) . '">'
		. '<input type="hidden" name="jl_lang" value="' . esc_attr( 0 === strpos( determine_locale(), 'vi' ) ? 'vi' : 'en' ) . '">'
		. '<input type="hidden" name="redirect_to" value="' . esc_attr( jlife_auth_redirect_target() ) . '">'
		. jlife_auth_join_hidden_inputs( $join )
		. jlife_auth_code_field() . '</form>'
		. jlife_auth_resend_form( $email, $join ) . jlife_auth_send_once_script();
}

/**
 * The resume token a form carries ('' for the ordinary code page).
 *
 * @return string
 */
function jlife_auth_posted_token() {
	return isset( $_POST['resume'] ) ? sanitize_key( wp_unslash( $_POST['resume'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by caller.
}

/**
 * The screen behind the email's "Continue signing in" button (#323). Showing it
 * changes nothing. Until the code is entered it says nothing about the person or
 * what they are joining, because anyone holding the link can open it.
 *
 * @param string $status live|expired|older|gone (jlife_auth_resume_lookup()).
 * @param string $token  Resume token.
 * @param string $error  Error message.
 * @return string Escaped HTML.
 */
function jlife_auth_resume_body( $status, $token, $error = '' ) {
	if ( 'older' === $status || 'gone' === $status ) {
		if ( '' === $error ) {
			$error = 'older' === $status
				? __( 'We sent you a newer email. Please use the button in that one.', 'jlife-auth' )
				: __( 'This link no longer works. Sign in, or open your invitation again.', 'jlife-auth' );
		}
		return '<h1>' . esc_html__( 'Sign in', 'jlife-auth' ) . '</h1>' . jlife_auth_box( $error, 'jl-hint' )
			. '<p><a href="' . esc_url( jlife_auth_keep_lang( home_url( '/signin/' ) ) ) . '">' . esc_html__( 'Sign in', 'jlife-auth' ) . '</a></p>';
	}
	$hidden = '<input type="hidden" name="resume" value="' . esc_attr( $token ) . '">'
		. '<input type="hidden" name="jl_lang" value="' . esc_attr( 0 === strpos( determine_locale(), 'vi' ) ? 'vi' : 'en' ) . '">';
	$verify = '';
	if ( 'live' === $status ) {
		$verify = '<form method="post" id="jl-form" novalidate>' . wp_nonce_field( 'jlife_auth_verify', '_jlife_auth', false, false )
			. '<input type="hidden" name="step" value="verify">' . $hidden . jlife_auth_code_field() . '</form>';
	} elseif ( '' === $error ) {
		$error = __( 'That code has expired.', 'jlife-auth' );
	}
	return '<h1>' . esc_html__( 'Enter your 6-digit code', 'jlife-auth' ) . '</h1>' . jlife_auth_box( $error ) . $verify
		. '<form method="post" id="jl-resend" class="jl-resend" novalidate>' . wp_nonce_field( 'jlife_auth_resend', '_jlife_resend', false, false )
		. '<input type="hidden" name="step" value="resend">' . $hidden
		. '<button type="submit" class="jl-secondary">' . esc_html__( 'Send a new code', 'jlife-auth' ) . '</button></form>' . jlife_auth_send_once_script();
}

/**
 * Send the resume screen for a token, as things stand now.
 *
 * @param string        $token Resume token.
 * @param WP_Error|null $error What went wrong, if anything.
 */
function jlife_auth_send_resume_page( $token, $error = null ) {
	$status = jlife_auth_resume_lookup( $token )['status'];
	$me     = jlife_auth_shortcut_user();
	if ( 'gone' === $status && ! $error && $me > 0 ) {
		// The button tapped again after signing in: carry on.
		wp_safe_redirect( jlife_auth_next_url( $me, home_url( '/' ) ) );
		exit;
	}
	// "Not valid" only helps while a code can still be entered; otherwise the status says more.
	$text = $error && ( 'live' === $status || 'jlife_auth_code' !== $error->get_error_code() ) ? $error->get_error_message() : '';
	jlife_auth_send_page( __( 'Sign in', 'jlife-auth' ), jlife_auth_resume_body( $status, $token, $text ) );
}

/**
 * "Send a new code" from the resume screen: the details stay on the server and
 * go through the same checks and limits as the first request. The new email has
 * its own button, so this link then says to use that one.
 *
 * @param string $token Resume token.
 */
function jlife_auth_handle_resume_resend( $token ) {
	$found = jlife_auth_resume_lookup( $token );
	if ( ! $found['state'] ) {
		jlife_auth_send_resume_page( $token );
	}
	$sent = 'join' === $found['state']['purpose']
		? jlife_auth_start_join( array( 'email' => $found['email'] ) + $found['state']['payload'], jlife_auth_ip() )
		: jlife_auth_request_code( $found['email'], 'signin', $found['state']['payload'], jlife_auth_ip() );
	if ( is_wp_error( $sent ) ) {
		jlife_auth_send_resume_page( $token, $sent );
	}
	wp_safe_redirect( jlife_auth_keep_lang( add_query_arg( 'resume', $token, home_url( '/signin/' ) ) ) );
	exit;
}

/**
 * Where a signed-in participant goes next: consent if needed, then a join
 * waiting to be confirmed, else the given page.
 *
 * @param int    $user_id Participant.
 * @param string $target  Page to end on.
 * @return string
 */
function jlife_auth_next_url( $user_id, $target ) {
	if ( jlife_auth_needs_consent( $user_id ) ) {
		return add_query_arg( 'redirect_to', rawurlencode( $target ), home_url( '/consent/' ) );
	}
	if ( ! jlife_auth_pending_join( $user_id ) ) {
		return $target;
	}
	return home_url( '/' ) === $target ? home_url( '/join/' ) : add_query_arg( 'redirect_to', rawurlencode( $target ), home_url( '/join/' ) );
}

/**
 * My Group, showing one group. The page itself checks membership.
 *
 * @param int $group_id Group.
 * @return string
 */
function jlife_auth_group_url( $group_id ) {
	return add_query_arg( 'g', (int) $group_id, home_url( '/group/' ) );
}

/**
 * Check the code form's nonce. A code page left open in another tab has an old
 * nonce once its person has signed in: send them on instead of an error.
 */
function jlife_auth_check_verify_nonce() {
	$me    = jlife_auth_shortcut_user();
	$nonce = isset( $_POST['_jlife_auth'] ) ? sanitize_key( wp_unslash( $_POST['_jlife_auth'] ) ) : '';
	if ( $me > 0 && ! wp_verify_nonce( $nonce, 'jlife_auth_verify' ) ) {
		$token = jlife_auth_posted_token();
		$email = '' !== $token ? jlife_auth_resume_lookup( $token )['email'] : jlife_auth_normalize_email( isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '' );
		$used  = '' !== $token && '' === $email; // The link was used, so its person is most likely the one signed in.
		if ( $used || jlife_auth_normalize_email( get_userdata( $me )->user_email ) === $email ) {
			wp_safe_redirect( jlife_auth_next_url( $me, home_url( '/' ) ) );
			exit;
		}
	}
	check_admin_referer( 'jlife_auth_verify', '_jlife_auth' );
}

/**
 * Handle "Send a new code": the same request path as the first one (so the same
 * limits, eligibility and non-disclosing page), then the code page again.
 */
function jlife_auth_handle_resend() {
	$token = jlife_auth_posted_token();
	if ( '' !== $token ) {
		jlife_auth_handle_resume_resend( $token );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by caller.
	$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	$join = jlife_auth_join_fields_from_post();
	if ( ! empty( $join ) ) {
		$join['email'] = $email;
		$sent          = jlife_auth_start_join( $join, jlife_auth_ip() );
	} else {
		$sent = jlife_auth_request_code( $email, 'signin', array( 'redirect_to' => jlife_auth_redirect_target() ), jlife_auth_ip() );
	}
	$title = ! empty( $join ) ? __( 'Join', 'jlife-auth' ) : __( 'Sign in', 'jlife-auth' );
	$email = jlife_auth_normalize_email( $email );
	if ( is_wp_error( $sent ) ) {
		jlife_auth_send_page( $title, jlife_auth_code_form( $email, $sent->get_error_message(), $join ) );
	}
	jlife_auth_send_page( $title, jlife_auth_code_form( $email, '', $join, __( 'We sent a new verification code.', 'jlife-auth' ) ) );
}

/**
 * Handle a POSTed code: sign in and continue (to consent if needed).
 */
function jlife_auth_handle_verify() {
	$token = jlife_auth_posted_token();
	if ( '' !== $token && jlife_auth_is_relang() ) {
		jlife_auth_send_resume_page( $token );
	}
	if ( jlife_auth_is_relang() ) {
		// Only the language button: show the code page again, in the other language. The code is not checked or used up.
		jlife_auth_send_page( __( 'Sign in', 'jlife-auth' ), jlife_auth_code_form( isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '', '', jlife_auth_join_fields_from_post() ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by caller.
	}
	$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by caller.
	$code  = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by caller.
	if ( '' !== $token ) {
		$email = jlife_auth_resume_lookup( $token )['email'];
	}
	$result = jlife_auth_complete( $email, $code, $token );
	if ( is_wp_error( $result ) && '' !== $token ) {
		jlife_auth_send_resume_page( $token, $result );
	}
	if ( is_wp_error( $result ) ) {
		jlife_auth_send_page( __( 'Sign in', 'jlife-auth' ), jlife_auth_code_form( $email, $result->get_error_message(), jlife_auth_join_fields_from_post() ) );
	}
	jlife_auth_log_in( $result['user_id'] );
	jlife_auth_refresh_translations(); // The page was first built for a visitor; from here it is the person's own language.
	// Already in the invitation's group: nothing to confirm or explain, just open it.
	$member = 'jlife_already_enrolled' === $result['notice_code'] && ! empty( $result['group_id'] );
	// The email's button may open another browser, so there the page to return to comes from the code request.
	$back   = '' !== $token ? jlife_auth_local_url( $result['redirect_to'] ?? '' ) : jlife_auth_redirect_target();
	$target = jlife_auth_next_url( $result['user_id'], $member ? jlife_auth_group_url( $result['group_id'] ) : $back );
	if ( 'join' === $result['purpose'] && ! $member && ( '' !== $result['notice'] || ! empty( $result['waiting'] ) ) ) {
		jlife_auth_send_page( __( 'Join', 'jlife-auth' ), jlife_auth_join_result_html( $result, $target ) );
	}
	wp_safe_redirect( $target );
	exit;
}

/**
 * The page between a join and the app, when there is something to
 * say: the new group's invite code and link (shown once), and/or why a join did
 * not happen (already in that group, at the 3-group limit, a minor cannot start
 * a group). The person is signed in either way. A group name appears only for
 * the group the person just started.
 *
 * @param array  $result { notice, started?, waiting? } from jlife_auth_complete() or jlife_auth_make_pending_join().
 * @param string $next   Where "Continue" goes (consent or the app).
 * @return string Escaped HTML.
 */
function jlife_auth_join_result_html( $result, $next ) {
	$out = '';
	if ( ! empty( $result['waiting'] ) ) {
		$out .= '<h1>' . esc_html__( 'You are on the list', 'jlife-auth' ) . '</h1>'
			. '<p>' . esc_html__( 'Your account is ready. The Marathon starts Dec 20. We will sign you up for it, so there is nothing else to do. Sign in then with an emailed verification code.', 'jlife-auth' ) . '</p>';
	} elseif ( ! empty( $result['started'] ) ) {
		$out .= '<h1>' . esc_html__( 'Your group is ready', 'jlife-auth' ) . '</h1>'
			. '<p>' . esc_html__( 'Share the invitation code or the link with the people you want to invite.', 'jlife-auth' ) . '</p>'
			. jlife_challenges_invite_reveal_html( (string) $result['started']['name'], (string) $result['started']['invite_code'], (int) ( $result['started']['id'] ?? 0 ) );
	} else {
		$out .= '<h1>' . esc_html__( 'You are signed in', 'jlife-auth' ) . '</h1>';
	}
	$out .= jlife_auth_box( (string) ( $result['notice'] ?? '' ), ! empty( $result['started'] ) ? 'jl-hint' : 'jl-err' );
	return $out . '<a class="jl-btn" href="' . esc_url( $next ) . '">' . esc_html__( 'Continue', 'jlife-auth' ) . '</a>';
}

/**
 * Requester IP for rate limiting.
 *
 * @return string
 */
function jlife_auth_ip() {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/**
 * /signin
 */
function jlife_auth_page_signin() {
	$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked per step below.
	if ( '' === $step && isset( $_GET['resume'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the email's button: shows the code screen, changes nothing.
		jlife_auth_send_resume_page( sanitize_key( wp_unslash( $_GET['resume'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
	}
	if ( 'verify' === $step ) {
		jlife_auth_check_verify_nonce();
		jlife_auth_handle_verify();
	}
	if ( 'resend' === $step ) {
		check_admin_referer( 'jlife_auth_resend', '_jlife_resend' );
		jlife_auth_handle_resend();
	}
	$error = '';
	$email = isset( $_POST['email'] ) ? sanitize_text_field( wp_unslash( $_POST['email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only echoed back into the form, escaped; a real request checks its nonce below.
	if ( 'request' === $step && jlife_auth_is_relang() ) {
		jlife_auth_send_page( __( 'Sign in', 'jlife-auth' ), jlife_auth_signin_body( '', $email ) ); // A language button: same page, other language.
	}
	if ( 'request' === $step ) {
		check_admin_referer( 'jlife_auth_signin', '_jlife_auth' );
		$email = sanitize_email( $email );
		$sent  = jlife_auth_request_code( $email, 'signin', array( 'redirect_to' => jlife_auth_redirect_target() ), jlife_auth_ip(), true );
		if ( ! is_wp_error( $sent ) ) {
			jlife_auth_send_page( __( 'Sign in', 'jlife-auth' ), jlife_auth_code_form( jlife_auth_normalize_email( $email ) ) );
		}
		$error = $sent->get_error_message();
	}
	jlife_auth_send_page( __( 'Sign in', 'jlife-auth' ), jlife_auth_signin_body( $error, '' !== $error ? $email : '' ) );
}

/**
 * The /signin page body.
 *
 * @param string $error Error message.
 * @param string $email Email to keep in the field.
 * @return string Escaped HTML.
 */
function jlife_auth_signin_body( $error = '', $email = '' ) {
	return '<h1>' . esc_html__( 'Sign in', 'jlife-auth' ) . '</h1>'
		. '<p>' . esc_html__( 'Enter your email and we will send you a 6-digit verification code. No password needed.', 'jlife-auth' ) . '</p>'
		. jlife_auth_box( $error )
		. '<form method="post" id="jl-form" novalidate>' . wp_nonce_field( 'jlife_auth_signin', '_jlife_auth', true, false )
		. '<input type="hidden" name="step" value="request"><input type="hidden" name="redirect_to" value="' . esc_attr( jlife_auth_redirect_target() ) . '">'
		. '<input type="hidden" name="jl_lang" value="' . esc_attr( 0 === strpos( determine_locale(), 'vi' ) ? 'vi' : 'en' ) . '">'
		. '<label for="jl-email">' . esc_html__( 'Email', 'jlife-auth' ) . '</label>'
		. '<input id="jl-email" type="email" name="email" value="' . esc_attr( $email ) . '" autocomplete="email" required autofocus>'
		. '<button type="submit">' . esc_html__( 'Send verification code', 'jlife-auth' ) . '</button></form>' . jlife_auth_send_once_script( __( 'Sending…', 'jlife-auth' ) )
		. '<p><a href="' . esc_url( jlife_auth_keep_lang( home_url( '/join/' ) ) ) . '">' . esc_html__( 'New here? Join with a group invitation code, read on your own, or start a group.', 'jlife-auth' ) . '</a></p>';
}

/**
 * The join form for one of the three ways in.
 *
 * - invite (default, /join/): a group invite code, then name, email, age, language.
 * - solo (/join/?mode=solo, "Read on my own"): the same without the code; you can
 *   join a group later.
 * - start (/join/?mode=start, "Start a group"): adults only; a group name instead
 *   of a code. The code and link come after the emailed code is checked.
 *
 * @param string $mode  invite|solo|start.
 * @param array  $input Values to keep in the fields; `invited` true when opened from an invite link.
 * @param string $error Error message.
 * @return string Escaped HTML.
 */
function jlife_auth_join_form( $mode, $input, $error = '' ) {
	$mode  = jlife_auth_join_mode( $mode );
	$in    = wp_parse_args(
		$input,
		array(
			'invite_code' => '',
			'group_name'  => '',
			'first_name'  => '',
			'email'       => '',
			'age_band'    => '',
			'locale'      => jlife_auth_default_form_locale(),
			'reminders'   => '',
		)
	);
	$langs = '';
	foreach ( JLIFE_AUTH_LOCALES as $code => $label ) {
		$langs .= '<option value="' . esc_attr( $code ) . '"' . selected( $in['locale'], $code, false ) . '>' . esc_html( $label ) . '</option>';
	}
	$join = jlife_auth_keep_lang( home_url( '/join/' ) );
	if ( 'solo' === $mode ) {
		$head = '<h1>' . esc_html__( 'Read the Bible Marathon on my own', 'jlife-auth' ) . '</h1>'
			. '<p>' . esc_html__( 'No group needed. Your SOAP entries are private. You can join a group later with an invitation code.', 'jlife-auth' ) . '</p>';
	} elseif ( 'wait' === $mode ) {
		$head = '<h1>' . esc_html__( "I'll start Dec 20", 'jlife-auth' ) . '</h1>'
			. '<p>' . esc_html__( 'Skip the practice period. We will create your account now and sign you up for the Marathon that starts Dec 20. Nothing is shared and you will not be emailed until you choose.', 'jlife-auth' ) . '</p>';
	} elseif ( 'start' === $mode ) {
		$head = '<h1>' . esc_html__( 'Start a group', 'jlife-auth' ) . '</h1>'
			. '<p>' . esc_html__( 'For adults (18 or older). Name your group, and you will get a group invitation code (letters and numbers) and a link to share with friends or the people you mentor. As the starter you can make a new code later; you do not see anyone else\'s SOAP.', 'jlife-auth' ) . '</p>';
	} elseif ( ! empty( $in['invited'] ) ) {
		$head = '<h1>' . esc_html__( "You've been invited to a group", 'jlife-auth' ) . '</h1>'
			. '<p>' . esc_html__( "Enter your information below. We'll email you a 6-digit verification code to join the group.", 'jlife-auth' ) . '</p>';
	} else {
		$head = '<h1>' . esc_html__( 'Join the Bible Marathon', 'jlife-auth' ) . '</h1>';
	}
	$code  = 'invite' === $mode ? '<label for="jl-invite">' . esc_html__( 'Group invitation code (letters and numbers)', 'jlife-auth' ) . '</label>'
		. '<input id="jl-invite" type="text" name="invite_code" value="' . esc_attr( $in['invite_code'] ) . '" autocapitalize="characters" required>' : '';
	$code .= 'start' === $mode ? '<label for="jl-group">' . esc_html__( 'Group name', 'jlife-auth' ) . '</label>'
		. '<input id="jl-group" type="text" name="group_name" value="' . esc_attr( $in['group_name'] ) . '" maxlength="' . (int) JLIFE_CHALLENGES_GROUP_NAME_MAX . '" autocomplete="off" required>' : '';

	// The other two ways in.
	$links = array(
		'invite' => '<a href="' . esc_url( $join ) . '">' . esc_html__( 'I have an invitation code', 'jlife-auth' ) . '</a>',
		'solo'   => '<a href="' . esc_url( add_query_arg( 'mode', 'solo', $join ) ) . '">' . esc_html__( 'Read on my own', 'jlife-auth' ) . '</a>',
		'start'  => '<a href="' . esc_url( add_query_arg( 'mode', 'start', $join ) ) . '">' . esc_html__( 'Start a group', 'jlife-auth' ) . '</a>',
	);

	$links['wait'] = '<a href="' . esc_url( add_query_arg( 'mode', 'wait', $join ) ) . '">' . esc_html__( "I'll start Dec 20", 'jlife-auth' ) . '</a>';
	if ( ! jlife_auth_wait_offered() ) {
		unset( $links['wait'] );
	}
	unset( $links[ $mode ] );
	$swap = '<p>' . implode( ' · ', $links ) . '</p>';
	return $head
		. jlife_auth_box( $error )
		. '<form method="post" id="jl-form" novalidate>' . wp_nonce_field( 'jlife_auth_join', '_jlife_auth', true, false ) . '<input type="hidden" name="step" value="request">'
		. '<input type="hidden" name="mode" value="' . esc_attr( $mode ) . '">'
		. $code
		. '<label for="jl-first">' . esc_html__( 'First name', 'jlife-auth' ) . '</label>'
		. '<input id="jl-first" type="text" name="first_name" value="' . esc_attr( $in['first_name'] ) . '" autocomplete="given-name" required>'
		. '<label for="jl-email">' . esc_html__( 'Email', 'jlife-auth' ) . '</label>'
		. '<input id="jl-email" type="email" name="email" value="' . esc_attr( $in['email'] ) . '" autocomplete="email" required>'
		. jlife_auth_age_field( $in['age_band'] )
		. '<label for="jl-lang">' . esc_html__( 'Language', 'jlife-auth' ) . '</label><select id="jl-lang" name="locale" aria-describedby="jl-lang-note">' . $langs . '</select>'
		. '<small id="jl-lang-note">' . esc_html__( 'This is the language of this app and of your emails.', 'jlife-auth' ) . '</small>'
		. ( 'wait' === $mode || ! jlife_auth_reminder_optin_offered() ? '' : '<label><input type="checkbox" name="reminders" value="1"' . checked( '' !== (string) $in['reminders'], true, false ) . '> ' . esc_html__( 'Email me each morning\'s reading', 'jlife-auth' ) . '</label>'
		. '<small>' . esc_html__( 'Optional. We write in the language you chose above. You can turn it off at any time.', 'jlife-auth' ) . '</small>' )
		. '<button type="submit">' . esc_html__( 'Send verification code', 'jlife-auth' ) . '</button></form>' . jlife_auth_send_once_script( __( 'Sending…', 'jlife-auth' ) )
		// With JavaScript, choosing a language in the field also switches this page at once (it presses the language button); without it, the page follows after the next step.
		. '<script>(function(){var s=document.getElementById("jl-lang");if(s){s.addEventListener("change",function(){var b=document.querySelector(\'button[name=jl_relang][value="\'+(s.value==="vi"?"vi":"en")+\'"]\');if(b){b.click();}});}})();</script>'
		. $swap
		. '<p><a href="' . esc_url( jlife_auth_keep_lang( home_url( '/signin/' ) ) ) . '">' . esc_html__( 'Already joined? Sign in.', 'jlife-auth' ) . '</a></p>';
}

/**
 * The signed-in participant on this request, or 0. Only an account that may use
 * emailed codes counts (participant roles only, never staff or super admins),
 * so the /join/ shortcut (#323 D1) is never offered to a staff session.
 *
 * @return int User ID or 0.
 */
function jlife_auth_shortcut_user() {
	$user_id = get_current_user_id();
	return ( $user_id > 0 && jlife_auth_email_code_allowed( $user_id ) ) ? $user_id : 0;
}

/**
 * An email address masked for the confirm screen (#323 D1, owner-approved
 * format): the first character, "•••", then "@" and the whole domain, e.g.
 * p•••@example.test. Enough to recognize one's own account on a shared phone
 * without printing the full address.
 *
 * @param string $email Email address.
 * @return string Plain text (escape on output).
 */
function jlife_auth_mask_email( $email ) {
	$email = (string) $email;
	$at    = strrpos( $email, '@' );
	if ( false === $at || 0 === $at ) {
		return '•••';
	}
	return mb_substr( $email, 0, 1 ) . '•••' . substr( $email, $at );
}

/**
 * The age band already stored for an account, or '' if none (#323 D1). A stored
 * band always wins over the form, which asks only when nothing is stored.
 *
 * 1. An active enrollment: the current campaign's, then any other. This is the
 *    band the start rule already reads (docs/challenges-engine-design.md §4).
 * 2. With no active enrollment, the history: earlier enrollments that were left
 *    or removed, and the band kept with "I'll start Dec 20". If any of them says
 *    13-17 the account counts as 13-17, so a returning minor cannot become an
 *    adult by answering the form again; otherwise adult if any says adult.
 *
 * @param int $user_id Participant.
 * @return string adult|minor|''
 */
function jlife_auth_stored_age_band( $user_id ) {
	$valid = array( 'adult', 'minor' );
	if ( function_exists( 'jlife_challenges_participant_campaign' ) ) {
		$current = jlife_challenges_participant_campaign( $user_id );
		$band    = $current ? (string) ( $current['enrollment']['age_band'] ?? '' ) : '';
		if ( in_array( $band, $valid, true ) ) {
			return $band;
		}
	}
	$history = array();
	if ( function_exists( 'jlife_challenges_user_enrollments_any_status' ) ) {
		foreach ( jlife_challenges_user_enrollments_any_status( $user_id ) as $e ) {
			if ( 'active' === ( $e['status'] ?? '' ) && in_array( (string) ( $e['age_band'] ?? '' ), $valid, true ) ) {
				return (string) $e['age_band'];
			}
			$history[] = (string) ( $e['age_band'] ?? '' );
		}
	}
	if ( function_exists( 'jlife_challenges_waiting_age_band' ) ) {
		$history[] = jlife_challenges_waiting_age_band( $user_id );
	}
	if ( in_array( 'minor', $history, true ) ) {
		return 'minor';
	}
	return in_array( 'adult', $history, true ) ? 'adult' : '';
}

/**
 * This /join/ page's own address (mode and invite code kept), built from the
 * known parameters only, for "Not you?" to come back to after signing out.
 *
 * @param string $mode invite|start.
 * @param string $code Invite code from the link, or ''.
 * @return string
 */
function jlife_auth_join_return_url( $mode, $code ) {
	$url = home_url( '/join/' );
	if ( 'invite' !== $mode ) {
		$url = add_query_arg( 'mode', $mode, $url );
	}
	if ( '' !== $code ) {
		$url = add_query_arg( 'code', rawurlencode( $code ), $url );
	}
	return $url;
}

/**
 * Claim a "Start the group" form's one-time token, atomically: the same form
 * sent again (a reload, a second tap, two requests at once) never starts a
 * second group. The same pattern as My Group's new-code token (#330).
 *
 * @param int    $user_id Participant.
 * @param string $token   The form's token.
 * @return string 'claimed' (first claim), 'duplicate' (already claimed) or
 *                'error' (the database did not answer; nothing was claimed).
 */
function jlife_auth_claim_start_token( $user_id, $token ) {
	global $wpdb;
	$prefix = 'jlife_auth_start_tok_' . (int) $user_id . '_';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- housekeeping of this feature's own claim rows.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( $prefix ) . '%', time() - DAY_IN_SECONDS ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the atomic claim; never read through the options cache.
	$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $prefix . md5( $token ), (string) time() ) );
	if ( 1 === $claimed ) {
		return 'claimed';
	}
	if ( 0 === $claimed && '' === (string) $wpdb->last_error ) { // query() clears last_error first; INSERT IGNORE reports a duplicate as 0 rows.
		return 'duplicate';
	}
	return 'error';
}

/**
 * Give a claimed start token back when no group was made, so the same form
 * can be sent again (for example after fixing the group name).
 *
 * @param int    $user_id Participant.
 * @param string $token   The form's token.
 */
function jlife_auth_release_start_token( $user_id, $token ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the claim row written above.
	$wpdb->delete( $wpdb->options, array( 'option_name' => 'jlife_auth_start_tok_' . (int) $user_id . '_' . md5( $token ) ), array( '%s' ) );
}

/**
 * The confirm form a signed-in participant sees on /join/ in invite or start
 * mode (#323 D1), instead of the signed-out form: it names the account (first
 * name and masked email), offers "Not you?" (sign out, back to this same link),
 * and asks only for what the join needs. No email, name or language fields;
 * the age only when the account has no stored band. Building it changes
 * nothing and never looks up the invite code (no code oracle on a page view).
 *
 * With a saved join (#323) it says what one tap will do, and asks for the name
 * and age only when the account has no stored band.
 *
 * @param string     $mode    invite|start; also solo with a saved join.
 * @param int        $user_id Signed-in participant.
 * @param array      $in      { invite_code, group_name, age_band, first_name } to keep in the fields.
 * @param string     $error   Error message.
 * @param array|null $pending jlife_auth_pending_join().
 * @return string Escaped HTML.
 */
function jlife_auth_signed_in_join_form( $mode, $user_id, $in, $error = '', $pending = null ) {
	$user   = get_userdata( $user_id );
	$first  = $user ? trim( (string) $user->first_name ) : '';
	$masked = jlife_auth_mask_email( $user ? (string) $user->user_email : '' );
	$code   = (string) ( $pending ? $pending['payload']['invite_code'] : ( $in['invite_code'] ?? '' ) );
	$step   = $pending ? 'confirm' : 'signed_in';
	$skip   = '';
	$who    = '' === $first
		/* translators: %s: the account's masked email address, e.g. p•••@example.test. */
		? sprintf( __( 'You’re signed in as %s.', 'jlife-auth' ), $masked )
		/* translators: 1: first name, 2: the account's masked email address, e.g. p•••@example.test. */
		: sprintf( __( 'You’re signed in as %1$s (%2$s).', 'jlife-auth' ), $first, $masked );
	$logout = wp_logout_url( jlife_auth_join_return_url( $mode, 'invite' === $mode ? $code : '' ) );

	if ( $pending ) {
		$parts  = jlife_auth_pending_join_parts( $pending, $in );
		$head   = '<h1>' . esc_html( $parts['title'] ) . '</h1>' . $parts['line'];
		$fields = $parts['fields'];
		$button = $parts['button'];
		$skip   = $parts['skip'];
	} elseif ( 'start' === $mode ) {
		$head   = '<h1>' . esc_html__( 'Start a group', 'jlife-auth' ) . '</h1>'
			. '<p>' . esc_html__( 'Name your group. You will get an invitation link and a group invitation code to share. No email verification code is needed.', 'jlife-auth' ) . '</p>';
		$fields = '<input type="hidden" name="jl_start_token" value="' . esc_attr( strtolower( wp_generate_password( 20, false ) ) ) . '">'
			. '<label for="jl-group">' . esc_html__( 'Group name', 'jlife-auth' ) . '</label>'
			. '<input id="jl-group" type="text" name="group_name" value="' . esc_attr( (string) ( $in['group_name'] ?? '' ) ) . '" maxlength="' . (int) JLIFE_CHALLENGES_GROUP_NAME_MAX . '" autocomplete="off" required>';
		$button = __( 'Start the group', 'jlife-auth' );
	} else {
		$head   = '<h1>' . esc_html__( 'Join a group', 'jlife-auth' ) . '</h1>'
			. '<p>' . esc_html__( 'Enter the group invitation code (letters and numbers) from the person who invited you. No email verification code is needed.', 'jlife-auth' ) . '</p>';
		$fields = '<label for="jl-invite">' . esc_html__( 'Group invitation code', 'jlife-auth' ) . '</label>'
			. '<input id="jl-invite" type="text" name="invite_code" value="' . esc_attr( $code ) . '" autocapitalize="characters" autocomplete="off" required>';
		$button = __( 'Join the group', 'jlife-auth' );
	}
	if ( ! $pending && '' === jlife_auth_stored_age_band( $user_id ) ) {
		$fields .= jlife_auth_age_field( (string) ( $in['age_band'] ?? '' ) );
	}
	return $head
		. '<p class="jl-hint">' . esc_html( $who ) . ' <a href="' . esc_url( $logout ) . '">' . esc_html__( 'Not you? Sign out and continue with your own email.', 'jlife-auth' ) . '</a></p>'
		. jlife_auth_box( $error )
		. '<form method="post" id="jl-form" novalidate>' . wp_nonce_field( 'jlife_auth_join_' . $step, '_jlife_auth', true, false )
		. '<input type="hidden" name="step" value="' . $step . '"><input type="hidden" name="mode" value="' . esc_attr( $mode ) . '">'
		. $fields
		. '<button type="submit">' . esc_html( $button ) . '</button>' . $skip . '</form>' . ( $pending ? jlife_auth_send_once_script() : '' );
}

/**
 * Check the signed-in confirm form and build the join details for
 * jlife_auth_do_join() (#323 D1). The stored age band always wins; the form's
 * answer counts only for an account with none. Nothing is looked up or changed
 * here: the invite code is checked (and a wrong one counted) by the join itself.
 *
 * @param int    $user_id Signed-in participant.
 * @param string $mode    invite|start.
 * @param array  $in      { invite_code, group_name, age_band } as posted.
 * @return array|WP_Error Join details, or why not.
 */
function jlife_auth_signed_in_join_payload( $user_id, $mode, $in ) {
	$band = jlife_auth_stored_age_band( $user_id );
	if ( '' === $band ) {
		$band = (string) ( $in['age_band'] ?? '' );
		if ( ! in_array( $band, array( 'adult', 'minor' ), true ) ) {
			return new WP_Error( 'jlife_auth_age', __( 'Please choose your age group. J-Life is for ages 13 and up.', 'jlife-auth' ) );
		}
	}
	$code = '';
	$name = '';
	if ( 'start' === $mode ) {
		if ( 'adult' !== $band ) {
			return new WP_Error( 'jlife_auth_minor_cannot_start', __( 'Only adults (18 or older) can start a group. You can join a group with an invitation code, or read on your own.', 'jlife-auth' ) );
		}
		if ( ! function_exists( 'jlife_challenges_open_campaign' ) || ! jlife_challenges_open_campaign() ) {
			return new WP_Error( 'jlife_auth_no_campaign', __( 'There is no Marathon open to join right now. Please try again later.', 'jlife-auth' ) );
		}
		$name = jlife_challenges_clean_group_name( (string) ( $in['group_name'] ?? '' ) );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
	} else {
		$code = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $in['invite_code'] ?? '' ) ) );
		if ( '' === $code ) {
			return new WP_Error( 'jlife_auth_invite_missing', __( 'Please enter the group invitation code.', 'jlife-auth' ) );
		}
	}
	return array(
		'first_name'  => '',
		'invite_code' => $code,
		'group_name'  => (string) $name,
		'mode'        => $mode,
		'campaign_id' => 0,
		'age_band'    => $band,
		'locale'      => (string) get_user_meta( $user_id, 'locale', true ),
		'reminders'   => 0,
	);
}

/**
 * Handle the signed-in confirm form (#323 D1). The caller has checked the
 * session-bound nonce. The person is checked again here, and the join goes
 * through the same jlife_auth_do_join() as the signed-out flow after its code,
 * so every limit and rule is unchanged (adults-only starting by the stored age
 * band, the group and started-groups limits, the start rate, the wrong-code
 * limit, the campaign check). No email is sent and no email-code limit is used.
 * Sends a page or redirects; returns (nothing done) when the person no longer
 * qualifies or the mode is not invite or start.
 */
function jlife_auth_handle_join_signed_in() {
	$user_id = jlife_auth_shortcut_user();
	if ( $user_id < 1 ) {
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by caller.
	$mode  = jlife_auth_join_mode( isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '' );
	$in    = array(
		'invite_code' => isset( $_POST['invite_code'] ) ? sanitize_text_field( wp_unslash( $_POST['invite_code'] ) ) : '',
		'group_name'  => isset( $_POST['group_name'] ) ? sanitize_text_field( wp_unslash( $_POST['group_name'] ) ) : '',
		'age_band'    => isset( $_POST['age_band'] ) ? sanitize_key( wp_unslash( $_POST['age_band'] ) ) : '',
	);
	$token = isset( $_POST['jl_start_token'] ) ? sanitize_key( wp_unslash( $_POST['jl_start_token'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	if ( ! in_array( $mode, array( 'invite', 'start' ), true ) ) {
		return; // The shortcut covers only invite and start (D1): solo and wait keep their usual form.
	}
	$title   = 'start' === $mode ? __( 'Start a group', 'jlife-auth' ) : __( 'Join a group', 'jlife-auth' );
	$payload = jlife_auth_signed_in_join_payload( $user_id, $mode, $in );
	if ( is_wp_error( $payload ) ) {
		jlife_auth_send_page( $title, jlife_auth_signed_in_join_form( $mode, $user_id, $in, $payload->get_error_message() ) );
	}
	$payload = (array) $payload;
	if ( 'start' === $mode && '' === $token ) {
		// A form without its token (not one this page made): nothing is done.
		jlife_auth_send_page( $title, jlife_auth_signed_in_join_form( $mode, $user_id, $in, __( 'Nothing was changed. Please try again.', 'jlife-auth' ) ) );
	}
	$claim = 'start' === $mode ? jlife_auth_claim_start_token( $user_id, $token ) : '';
	if ( 'error' === $claim ) {
		// The database failed: nothing was claimed or changed. Never "already started" for this.
		error_log( 'jlife-auth: a group start token could not be claimed (database error).' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational signal, no personal data.
		jlife_auth_send_page( $title, jlife_auth_signed_in_join_form( $mode, $user_id, $in, __( 'Something went wrong; nothing was changed. Please try again.', 'jlife-auth' ) ) );
	}
	if ( 'duplicate' === $claim ) {
		// A reload or a second tap of a form that was already sent: never a second group.
		jlife_auth_send_page(
			$title,
			'<h1>' . esc_html__( 'Start a group', 'jlife-auth' ) . '</h1>'
			. jlife_auth_box( __( 'That group was already started. Open My Group to see it.', 'jlife-auth' ), 'jl-hint' )
			. '<a class="jl-btn" href="' . esc_url( home_url( '/group/' ) ) . '">' . esc_html__( 'My Group', 'jlife-auth' ) . '</a>'
		);
	}
	$done = jlife_auth_in_locale(
		$payload['locale'],
		static function () use ( $user_id, $payload ) {
			return jlife_auth_do_join( $user_id, $payload );
		}
	);
	if ( 'start' === $mode && empty( $done['started'] ) ) {
		jlife_auth_release_start_token( $user_id, $token ); // No group was made: the same form may try again.
	}
	if ( is_wp_error( $done['error'] ) ) {
		// A wrong code (counted as a wrong guess by jlife-challenges), the wrong-code limit, a closed campaign.
		jlife_auth_send_page( $title, jlife_auth_signed_in_join_form( $mode, $user_id, $in, $done['error']->get_error_message() ) );
	}
	$target = jlife_auth_needs_consent( $user_id )
		? add_query_arg( 'redirect_to', rawurlencode( jlife_auth_redirect_target() ), home_url( '/consent/' ) )
		: jlife_auth_redirect_target();
	$result = array(
		'notice'  => $done['notice'],
		'started' => $done['started'],
	);
	if ( '' !== $done['notice'] || ! empty( $done['started'] ) ) {
		jlife_auth_send_page( $title, jlife_auth_join_result_html( $result, $target ) );
	}
	wp_safe_redirect( $target );
	exit;
}

/**
 * /join (invite code) and /join?mode=solo (Read on my own).
 *
 * A signed-in participant gets the confirm form on the invite and start ways
 * in (#323 D1); solo and wait keep their usual form; a staff session
 * gets the usual form with a note to use a participant account.
 */
function jlife_auth_page_join() {
	$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked per step below.
	if ( 'signed_in' === $step ) {
		check_admin_referer( 'jlife_auth_join_signed_in', '_jlife_auth' );
		jlife_auth_handle_join_signed_in(); // Returns only when nothing was done: the page below.
	}
	if ( 'verify' === $step ) {
		jlife_auth_check_verify_nonce();
		jlife_auth_handle_verify();
	}
	if ( 'resend' === $step ) {
		check_admin_referer( 'jlife_auth_resend', '_jlife_resend' );
		jlife_auth_handle_resend();
	}
	$error = '';
	$in    = array(
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- prefill from the invite link only.
		'invite_code' => isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '',
		'group_name'  => '',
		'first_name'  => '',
		'email'       => '',
		'age_band'    => '',
		'locale'      => jlife_auth_default_form_locale(),
		'reminders'   => '',
	);
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page selector; the POST below re-reads it with its nonce.
	$mode = jlife_auth_join_mode( isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : '' );
	$me   = jlife_auth_shortcut_user();
	// A saved join (#323): confirmed here, or on the consent page when that comes first.
	$pending = '' === $step && 'invite' === $mode && '' === $in['invite_code'] ? jlife_auth_pending_join( $me ) : null;
	if ( $me > 0 && ( $pending || 'confirm' === $step ) ) {
		if ( jlife_auth_needs_consent( $me ) ) {
			wp_safe_redirect( home_url( '/consent/' ) );
			exit;
		}
		if ( 'confirm' === $step ) {
			check_admin_referer( 'jlife_auth_join_confirm', '_jlife_auth' );
			jlife_auth_handle_confirm_join( $me );
		}
		jlife_auth_send_confirm_page( $me, array(), '', $pending );
	}
	if ( $me > 0 && 'request' !== $step && ( 'invite' === $mode || 'start' === $mode ) ) {
		// A page view changes nothing and does not look the code up (no code oracle). Solo and wait
		// are not part of the shortcut (D1): a signed-in person gets their usual form, as before.
		jlife_auth_send_page( 'start' === $mode ? __( 'Start a group', 'jlife-auth' ) : __( 'Join a group', 'jlife-auth' ), jlife_auth_signed_in_join_form( $mode, $me, $in ) );
	}
	if ( 'request' === $step ) {
		check_admin_referer( 'jlife_auth_join', '_jlife_auth' );
		foreach ( array_keys( $in ) as $k ) {
			$in[ $k ] = isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		}
		$mode       = jlife_auth_join_mode( isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '' );
		$in['mode'] = $mode;
		if ( jlife_auth_is_relang() ) {
			// Only a language button: show the form again as typed; the language field follows the page. Nothing is sent or saved.
			$in['locale'] = jlife_auth_default_form_locale();
		} else {
			$sent = jlife_auth_start_join( $in, jlife_auth_ip(), true );
			if ( ! is_wp_error( $sent ) ) {
				jlife_auth_send_page( __( 'Join', 'jlife-auth' ), jlife_auth_code_form( jlife_auth_normalize_email( $in['email'] ), '', $in ) );
			}
			$error = $sent->get_error_message();
		}
	}
	$titles = array(
		'solo'   => __( 'Read on my own', 'jlife-auth' ),
		'start'  => __( 'Start a group', 'jlife-auth' ),
		'invite' => __( 'Join the Bible Marathon', 'jlife-auth' ),
		'wait'   => __( "I'll start Dec 20", 'jlife-auth' ),
	);
	$staff  = is_user_logged_in() && 0 === $me
		? jlife_auth_box( __( 'You are signed in with a staff account. To take part as a participant, sign out and join with your participant email.', 'jlife-auth' ), 'jl-hint' )
		: '';
	// An invite link carries ?code=; the form posts back to the same address, so an error keeps the invited heading (#323 item 2).
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses a heading only.
	$in['invited'] = ! empty( $_GET['code'] );
	jlife_auth_send_page( $titles[ $mode ], $staff . jlife_auth_join_form( $mode, $in, $error ) );
}

/**
 * /consent
 */
function jlife_auth_page_consent() {
	$user_id = get_current_user_id();
	if ( $user_id < 1 ) {
		wp_safe_redirect( home_url( '/signin/' ) );
		exit;
	}
	$error = '';
	$typed = array();
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked here.
	if ( isset( $_POST['step'] ) ) {
		check_admin_referer( 'jlife_auth_consent', '_jlife_auth' );
		$shown = isset( $_POST['jl_pending'] ) ? sanitize_key( wp_unslash( $_POST['jl_pending'] ) ) : '';
		$typed = jlife_auth_posted_details();
		if ( '' !== $shown ) {
			jlife_auth_lock_confirm( $user_id );
		}
		if ( ! empty( $_POST['jl_skip'] ) ) {
			jlife_auth_claim_pending_join( $user_id, $shown ); // Dropped; the same page comes back without it.
		} elseif ( empty( $_POST['agree'] ) ) {
			$error = __( 'Please tick the box to continue.', 'jlife-auth' );
		} elseif ( '' === $shown ) {
			jlife_auth_record_consent( $user_id );
			wp_safe_redirect( jlife_auth_next_url( $user_id, jlife_auth_redirect_target() ) );
			exit;
		} else {
			$pending = jlife_auth_confirm_pending_join( $user_id, $shown, $typed );
			if ( is_wp_error( $pending ) ) {
				$error          = $pending->get_error_message();
				$typed['agree'] = '1';
			} elseif ( $pending ) {
				jlife_auth_record_consent( $user_id ); // Before the join, so a new enrollment carries it.
				jlife_auth_finish_pending_join( $user_id, $pending );
			} else {
				$error = jlife_auth_unclaimed_join( $user_id, $shown );
			}
		}
	}
	jlife_auth_send_page( __( 'Before you start', 'jlife-auth' ), jlife_auth_consent_body( $error, jlife_auth_pending_join( $user_id ), $typed ) );
}

/**
 * The name and age a confirm form sent, if it had them. The caller has verified the nonce.
 *
 * @return array { first_name?, age_band? }
 */
function jlife_auth_posted_details() {
	$typed = array();
	foreach ( array( 'first_name', 'age_band' ) as $k ) {
		if ( isset( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by caller.
			$typed[ $k ] = sanitize_text_field( wp_unslash( $_POST[ $k ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		}
	}
	return $typed;
}

/**
 * Transient key for where a confirmed join led, so the same form sent again goes there.
 *
 * @param int    $user_id Participant.
 * @param string $id      The saved join's `id`.
 * @return string
 */
function jlife_auth_joined_key( $user_id, $id ) {
	return 'jlife_auth_joined_' . (int) $user_id . '_' . md5( $id );
}

/**
 * Make a confirmed join, then open My Group (invitation) or Today (solo), or show
 * the new group's invitation (start); or say why it was not made.
 *
 * @param int   $user_id Signed-in participant.
 * @param array $pending jlife_auth_claim_pending_join().
 */
function jlife_auth_finish_pending_join( $user_id, $pending ) {
	$done  = jlife_auth_make_pending_join( $user_id, $pending );
	$group = $done['started'] ? $done['started'] : $pending['group'];
	$url   = $group ? jlife_auth_group_url( (int) $group['id'] ) : home_url( '/today/' );
	if ( '' === $done['notice'] ) {
		set_transient( jlife_auth_joined_key( $user_id, $pending['id'] ), $url, DAY_IN_SECONDS ); // As long as the form's nonce can last.
	}
	if ( '' !== $done['notice'] || $done['started'] ) {
		jlife_auth_send_page( __( 'Join', 'jlife-auth' ), jlife_auth_join_result_html( $done, home_url( $done['started'] ? '/today/' : '/' ) ) );
	}
	wp_safe_redirect( $url );
	exit;
}

/**
 * A form confirmed a saved join that is no longer there. If that is because the
 * same form was sent before (a double tap, a reload), go where that led.
 *
 * @param int    $user_id Signed-in participant.
 * @param string $shown   The saved join's `id` the form carried (it starts with the group's ID, or 0).
 * @return string Message for the page, which then shows how things stand now.
 */
function jlife_auth_unclaimed_join( $user_id, $shown ) {
	$url   = (string) get_transient( jlife_auth_joined_key( $user_id, $shown ) );
	$group = jlife_challenges_get_group( (int) $shown );
	if ( '' === $url && $group && jlife_auth_is_in_group( $user_id, $group ) ) {
		$url = jlife_auth_group_url( (int) $group['id'] );
	}
	if ( '' !== $url ) {
		wp_safe_redirect( $url );
		exit;
	}
	if ( (int) $shown < 1 ) {
		return __( 'This page is out of date. Check My Marathon and My Group before you try again.', 'jlife-auth' );
	}
	return __( 'You were not added to a group, because the invitation changed or expired. Check below, or open your invitation again.', 'jlife-auth' );
}

/**
 * Handle the one-tap confirmation on /join/ (#323). The caller has checked the nonce.
 *
 * @param int $user_id Signed-in participant who has accepted the consent.
 */
function jlife_auth_handle_confirm_join( $user_id ) {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by caller.
	$shown = isset( $_POST['jl_pending'] ) ? sanitize_key( wp_unslash( $_POST['jl_pending'] ) ) : '';
	$skip  = ! empty( $_POST['jl_skip'] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing
	$typed = jlife_auth_posted_details();
	jlife_auth_lock_confirm( $user_id );
	if ( $skip ) {
		jlife_auth_claim_pending_join( $user_id, $shown );
		wp_safe_redirect( jlife_auth_redirect_target() );
		exit;
	}
	$pending = jlife_auth_confirm_pending_join( $user_id, $shown, $typed );
	if ( is_array( $pending ) ) {
		jlife_auth_finish_pending_join( $user_id, $pending );
	}
	$error = is_wp_error( $pending ) ? $pending->get_error_message() : jlife_auth_unclaimed_join( $user_id, $shown );
	jlife_auth_send_confirm_page( $user_id, $typed, $error, jlife_auth_pending_join( $user_id ) );
}

/**
 * Send the one-tap /join/ form for a saved join, or the usual "Join a group" form when there is none.
 *
 * @param int        $user_id Signed-in participant.
 * @param array      $typed   { first_name?, age_band? } to keep in the fields.
 * @param string     $error   Error message.
 * @param array|null $pending jlife_auth_pending_join().
 */
function jlife_auth_send_confirm_page( $user_id, $typed, $error, $pending ) {
	$title = $pending ? jlife_auth_pending_join_parts( $pending )['title'] : __( 'Join a group', 'jlife-auth' );
	jlife_auth_send_page( $title, jlife_auth_signed_in_join_form( $pending ? $pending['mode'] : 'invite', $user_id, $typed, $error, $pending ) );
}

/**
 * What a form says and carries for a saved join: what it will do, the field that
 * ties the form to this exact join, the name and age when the account has no
 * stored band, and the way out.
 *
 * @param array $pending jlife_auth_pending_join() of the current user.
 * @param array $typed   { first_name?, age_band? } to keep in the fields; else the account's name and the request's age.
 * @return string[] { title, button } plain text; { line, fields, skip } escaped HTML.
 */
function jlife_auth_pending_join_parts( $pending, $typed = array() ) {
	if ( 'solo' === $pending['mode'] ) {
		$title  = __( 'Read on my own', 'jlife-auth' );
		$line   = esc_html__( 'You’re joining the Bible Marathon to read on your own.', 'jlife-auth' );
		$button = __( 'Start the Marathon', 'jlife-auth' );
		$skip   = __( 'Not now', 'jlife-auth' );
	} elseif ( 'start' === $pending['mode'] ) {
		$title = __( 'Start a group', 'jlife-auth' );
		/* translators: %s: group name. */
		$line   = sprintf( esc_html__( 'You’re starting the group %s.', 'jlife-auth' ), '<strong>' . esc_html( $pending['payload']['group_name'] ) . '</strong>' );
		$button = __( 'Start the group', 'jlife-auth' );
		$skip   = __( 'Continue without starting a group', 'jlife-auth' );
	} else {
		$title = __( 'Join a group', 'jlife-auth' );
		/* translators: %s: group name. */
		$line   = sprintf( esc_html__( 'You’re joining %s.', 'jlife-auth' ), '<strong>' . esc_html( $pending['group']['name'] ) . '</strong>' );
		$button = __( 'Join the group', 'jlife-auth' );
		$skip   = __( 'Continue without this group', 'jlife-auth' );
	}
	$fields = '<input type="hidden" name="jl_pending" value="' . esc_attr( $pending['id'] ) . '">';
	if ( '' === jlife_auth_stored_age_band( get_current_user_id() ) ) {
		$fields .= '<label for="jl-first">' . esc_html__( 'First name', 'jlife-auth' ) . '</label>'
			. '<input id="jl-first" type="text" name="first_name" value="' . esc_attr( $typed['first_name'] ?? wp_get_current_user()->first_name ) . '" maxlength="60" autocomplete="given-name" required>'
			. jlife_auth_age_field( $typed['age_band'] ?? $pending['payload']['age_band'] );
	}
	return array(
		'title'  => $title,
		'button' => $button,
		'line'   => '<p>' . $line . '</p>',
		'fields' => $fields,
		'skip'   => '<button type="submit" name="jl_skip" value="1" class="jl-secondary" formnovalidate>' . esc_html( $skip ) . '</button>',
	);
}

/**
 * The /consent page body (the wording is versioned: JLIFE_AUTH_CONSENT_VERSION).
 * With a saved join it says what accepting will do, and accepting does it.
 *
 * @param string     $error   Error message.
 * @param array|null $pending jlife_auth_pending_join().
 * @param array      $typed   { first_name?, age_band?, agree? } to keep in the fields.
 * @return string Escaped HTML.
 */
function jlife_auth_consent_body( $error = '', $pending = null, $typed = array() ) {
	$points = array(
		__( 'Your SOAP entries are private. Only you can read them. Group leaders and organizers cannot see what you write.', 'jlife-auth' ),
		__( 'Entries are private by default. You choose what to share: when you tick a group\'s box as you save, that group\'s members see the whole entry, including your Prayer, with your first name.', 'jlife-auth' ),
		__( 'You can update or remove a share at any time on the share page (/share).', 'jlife-auth' ),
		__( 'You earn one point for each day you submit, on time, a reflection that meets your campaign\'s rule (see Rules); one point per day at most. Points never depend on what you write. Organizers see points and counts, not your words.', 'jlife-auth' ),
		__( 'If your campaign accepts photos, a photo of your handwritten page is private to you, stored apart from the website\'s public files, and shown to a group only if you tick that group\'s box when you submit. The project owner may look at the photos of prize finalists before a prize is given.', 'jlife-auth' ),
		__( 'If you choose daily reminders, we email you each morning\'s reading. You can turn them off at any time from My Marathon or the link in any reminder.', 'jlife-auth' ),
		__( 'You can delete your account and everything you have written at any time.', 'jlife-auth' ),
	);
	if ( jlife_auth_consent_is_for_pilot( get_current_user_id(), $pending ? $pending['campaign_id'] : 0 ) ) {
		// What carries over from the pilot (#186; owner decision of 2026-11-28 on #174).
		$points[] = __( "Your account and group carry into the 104-day journey on Dec 20, where everyone starts again at Day 1 with zero points. Practice-period reflections are kept privately but might not be shown in the journey; we don't promise to keep them more than 60 days after LATOC ends on April 2, 2027.", 'jlife-auth' );
	}
	$list = '';
	foreach ( $points as $p ) {
		$list .= '<li>' . esc_html( $p ) . '</li>';
	}
	// A link to the full privacy summary, only when that page is published (#65).
	$privacy = function_exists( 'jlife_challenges_help_page_url' ) ? jlife_challenges_help_page_url( 'privacy' ) : '';
	$summary = '' === $privacy ? '' : '<p><a href="' . esc_url( $privacy ) . '">' . esc_html__( 'Read the full privacy summary', 'jlife-auth' ) . '</a></p>';
	// With no saved join, accepting starts the Marathon only for someone enrolled or waiting for Dec 20.
	$me    = get_current_user_id();
	$in    = function_exists( 'jlife_challenges_user_enrollments' ) && ( jlife_challenges_user_enrollments( $me ) || jlife_challenges_is_waiting_for_official( $me ) );
	$parts = $pending ? jlife_auth_pending_join_parts( $pending, $typed ) : array(
		'line'   => '',
		'fields' => '',
		'button' => $in ? __( 'Start the Marathon', 'jlife-auth' ) : __( 'Continue', 'jlife-auth' ),
	);
	$skip  = $pending && 'solo' !== $pending['mode'] ? $parts['skip'] : ''; // Solo has no group to leave out.

	// Name and age come before the terms, next to what they are for and to any message about them.
	return '<h1>' . esc_html__( 'Before you start', 'jlife-auth' ) . '</h1>' . jlife_auth_box( $error ) . $parts['line']
		. '<form method="post">' . wp_nonce_field( 'jlife_auth_consent', '_jlife_auth', true, false )
		. '<input type="hidden" name="step" value="agree">' . $parts['fields'] . '<input type="hidden" name="redirect_to" value="' . esc_attr( jlife_auth_redirect_target() ) . '">'
		. '<ul>' . $list . '</ul>' . $summary
		. '<label><input type="checkbox" name="agree" value="1"' . checked( ! empty( $typed['agree'] ), true, false ) . ' required> ' . esc_html__( 'I am 13 or older, and I agree to take part on these terms.', 'jlife-auth' ) . '</label>'
		. '<button type="submit">' . esc_html( $parts['button'] ) . '</button>' . $skip . '</form>' . jlife_auth_send_once_script();
}

add_action( 'template_redirect', 'jlife_auth_route' );

/**
 * Dispatch the participant pages.
 */
function jlife_auth_route() {
	$page = (string) get_query_var( 'jlife_auth' );
	if ( 'signin' === $page ) {
		jlife_auth_page_signin();
	} elseif ( 'join' === $page ) {
		jlife_auth_page_join();
	} elseif ( 'consent' === $page ) {
		jlife_auth_page_consent();
	}
}
