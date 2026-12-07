<?php
/**
 * Accounts: joining with an invite code or on one's own, finishing sign-in,
 * consent (#58, #112).
 *
 * - Three ways in: an invite code (a group; also how an existing participant
 *   joins another group later, up to the limit), "Read on my own" (no code,
 *   no group; `mode=solo`) and "Start a group" (`mode=start`, adults only: a
 *   group name, then the invite code and link are shown once). All record the
 *   age band and need the same consent.
 * - Participants are 13 or older; the age band (adult|minor) is recorded at
 *   join (D19). Under-13s cannot join.
 * - Language (English / Tiếng Việt) is chosen at join and stored as the
 *   user's WordPress locale (D13).
 * - Each of the three waits, saved for the signed-in person, until they confirm
 *   what they are shown (#323); see jlife_auth_pending_join().
 * - Consent is accepted once per wording version (D15) and recorded on the
 *   user and on each active enrollment.
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_AUTH_LOCALES = array(
	'en_US' => 'English',
	'vi'    => 'Tiếng Việt',
);

/**
 * Current consent wording version. Bump it when the owner changes the
 * wording (#65) so everyone is asked again.
 */
const JLIFE_AUTH_CONSENT_VERSION = 'draft-2026-11-28';

/**
 * Which way in the join page is on: 'solo' ("Read on my own", no code),
 * 'start' ("Start a group", adults only) or the default 'invite'. The route is
 * /join/?mode=solo or ?mode=start; the form carries it on.
 *
 * @param string $raw Requested mode.
 * @return string invite|solo|start|wait
 */
function jlife_auth_join_mode( $raw ) {
	return in_array( $raw, array( 'solo', 'start', 'wait' ), true ) ? $raw : 'invite';
}

/**
 * How long a join waits for the person to confirm it, in seconds.
 */
const JLIFE_AUTH_PENDING_JOIN_TTL = 3600;

/**
 * Is "I'll start Dec 20" offered right now (#178)? Only while the pilot is what
 * new people join: the join rule's pick is the pilot campaign. Before it and
 * after Dec 14 everyone joins the one campaign that is open, so there is
 * nothing to wait out.
 *
 * @return bool
 */
function jlife_auth_wait_offered() {
	if ( ! function_exists( 'jlife_challenges_open_campaign' ) || ! function_exists( 'jlife_challenges_is_pilot_campaign' ) ) {
		return false;
	}
	$campaign = jlife_challenges_open_campaign();
	return $campaign && jlife_challenges_is_pilot_campaign( $campaign );
}

/**
 * Is this consent for the pilot (#186)? The campaign is the one the person is
 * about to join, else their current one; for someone not enrolled
 * anywhere, the one new people join.
 *
 * @param int $user_id     Participant (0 = nobody).
 * @param int $campaign_id Campaign being joined, or 0.
 * @return bool
 */
function jlife_auth_consent_is_for_pilot( $user_id, $campaign_id = 0 ) {
	if ( ! function_exists( 'jlife_challenges_participant_campaign' ) || ! function_exists( 'jlife_challenges_is_pilot_campaign' ) ) {
		return false;
	}
	$current  = jlife_challenges_participant_campaign( $user_id );
	$campaign = $current ? $current['campaign'] : jlife_challenges_open_campaign();
	if ( $campaign_id > 0 ) {
		$campaign = jlife_challenges_get_campaign( $campaign_id );
	}
	return $campaign && jlife_challenges_is_pilot_campaign( $campaign );
}

/**
 * Errors after the emailed code is checked that must not stop sign-in: the
 * person is signed in and told, on /join, what did not happen.
 */
const JLIFE_AUTH_SOFT_JOIN_ERRORS = array(
	'jlife_already_enrolled',
	'jlife_group_limit',
	'jlife_minor_cannot_start',
	'jlife_start_limit',
	'jlife_start_rate',
	'jlife_group_name_invalid',
	'jlife_denied',
);

/**
 * What is wrong with a person's name and age for a way in, if anything.
 *
 * @param string $first First name.
 * @param string $band  Age band.
 * @param string $mode  invite|solo|start|wait.
 * @return WP_Error|null
 */
function jlife_auth_details_error( $first, $band, $mode ) {
	if ( '' === $first ) {
		return new WP_Error( 'jlife_auth_name', __( 'Please enter your first name.', 'jlife-auth' ) );
	}
	if ( ! in_array( $band, array( 'adult', 'minor' ), true ) ) {
		return new WP_Error( 'jlife_auth_age', __( 'Please choose your age group. J-Life is for ages 13 and up.', 'jlife-auth' ) );
	}
	if ( 'start' === $mode && 'adult' !== $band ) {
		return new WP_Error( 'jlife_auth_minor_cannot_start', __( 'Only adults (18 or older) can start a group. You can join a group with an invitation code, or read on your own.', 'jlife-auth' ) );
	}
	return null;
}

/**
 * Validate join details and send a join code.
 *
 * @param array  $input { email, first_name, invite_code, group_name, age_band (adult|minor), locale, mode (invite|solo|start|wait), reminders (truthy = the unticked-by-default box was ticked) }.
 * @param string $ip    Requester IP.
 * @return true|WP_Error
 */
function jlife_auth_start_join( $input, $ip = '' ) {
	$first = sanitize_text_field( (string) ( $input['first_name'] ?? '' ) );
	$band  = (string) ( $input['age_band'] ?? '' );
	$loc   = (string) ( $input['locale'] ?? 'en_US' );
	$code  = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $input['invite_code'] ?? '' ) ) );
	$mode  = jlife_auth_join_mode( (string) ( $input['mode'] ?? '' ) );
	$wrong = jlife_auth_details_error( $first, $band, $mode ); // The age is checked again, on the stored band, when a group is made.
	if ( $wrong ) {
		return $wrong;
	}
	if ( ! array_key_exists( $loc, JLIFE_AUTH_LOCALES ) ) {
		$loc = 'en_US';
	}
	$campaign_id = 0;
	$group_name  = '';
	if ( 'solo' === $mode || 'start' === $mode ) {
		// Read on my own / start a group: no code. A code typed anyway is ignored.
		$campaign    = function_exists( 'jlife_challenges_open_campaign' ) ? jlife_challenges_open_campaign() : null;
		$campaign_id = $campaign ? (int) $campaign['id'] : 0;
		$code        = '';
		if ( ! $campaign_id ) {
			return new WP_Error( 'jlife_auth_no_campaign', __( 'There is no Marathon open to join right now. Please try again later.', 'jlife-auth' ) );
		}
	}
	if ( 'wait' === $mode ) {
		// "I'll start Dec 20": an account and a flag, no campaign, no group, no reminder choice. A code typed anyway is ignored.
		$code = '';
		if ( ! jlife_auth_wait_offered() ) {
			return new WP_Error( 'jlife_auth_wait_closed', __( 'That choice is no longer offered. You can join the Marathon now instead.', 'jlife-auth' ) );
		}
	} elseif ( 'start' === $mode ) {
		$group_name = jlife_challenges_clean_group_name( (string) ( $input['group_name'] ?? '' ) );
		if ( is_wp_error( $group_name ) ) {
			return $group_name;
		}
	} elseif ( 'solo' !== $mode && ( ! function_exists( 'jlife_challenges_joinable_group_for_invite' ) || ! jlife_challenges_joinable_group_for_invite( $code ) ) ) {
		return new WP_Error( 'jlife_invite_invalid', __( 'That group invitation code is not valid. Please ask your group for a new one.', 'jlife-auth' ) );
	}
	return jlife_auth_request_code(
		(string) ( $input['email'] ?? '' ),
		'join',
		array(
			'first_name'  => mb_substr( $first, 0, 60 ),
			'invite_code' => $code,
			'group_name'  => $group_name,
			'mode'        => $mode,
			'campaign_id' => $campaign_id,
			'age_band'    => $band,
			'locale'      => $loc,
			// The box is only offered in saved Live mode (#189); a crafted post outside it opts in nobody.
			'reminders'   => ( 'wait' !== $mode && jlife_auth_reminder_optin_offered() && ! empty( $input['reminders'] ) ) ? 1 : 0,
		),
		$ip
	);
}

/**
 * Is the join form's "Email me each morning's reading" box offered? Only while
 * the site's saved reminder mode is Live (#189; jlife-challenges decides).
 *
 * @return bool
 */
function jlife_auth_reminder_optin_offered() {
	return function_exists( 'jlife_challenges_reminder_optin_offered' ) && jlife_challenges_reminder_optin_offered();
}

/**
 * Create a participant account for a verified email address.
 *
 * @param string $email   Normalized, verified email.
 * @param array  $payload Join payload.
 * @return int|WP_Error User ID.
 */
function jlife_auth_create_participant( $email, $payload ) {
	$base = sanitize_user( strtok( $email, '@' ), true );
	$base = '' === $base ? 'participant' : $base;
	do {
		$login = $base . '-' . strtolower( wp_generate_password( 5, false ) );
	} while ( username_exists( $login ) );
	$user_id = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_email'   => $email,
			'user_pass'    => wp_generate_password( 32, true, true ), // Never used: sign-in is by code.
			'first_name'   => $payload['first_name'],
			'display_name' => $payload['first_name'],
			'nickname'     => $payload['first_name'],
			'role'         => 'subscriber',
			'locale'       => $payload['locale'],
		)
	);
	return is_wp_error( $user_id ) ? $user_id : (int) $user_id;
}

/**
 * Finish sign-in or join after the code is checked. Does not set cookies
 * (see jlife_auth_log_in) so it can be tested directly.
 *
 * An invitation, solo or start join is only saved here (`pending`): the person
 * first sees what it is, because someone else may have typed their address into
 * the form.
 *
 * @param string $email Email address.
 * @param string $code  Code as typed.
 * @param string $token Resume token, when the code was entered from the email's button.
 * @return array|WP_Error { user_id, purpose, notice, notice_code, redirect_to?, pending?, group_id?, waiting? } `redirect_to` is where a sign-in was going (validate it before use); `group_id` is the invitation's group when the person is already in it; `waiting` is true after "I'll start Dec 20"; `notice` explains a join that did not happen (the person is still signed in).
 */
function jlife_auth_complete( $email, $code, $token = '' ) {
	$checked = jlife_auth_check_code( $email, $code, $token );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$email = jlife_auth_normalize_email( $email );
	$user  = get_user_by( 'email', $email );
	if ( $user && ! jlife_auth_email_code_allowed( $user->ID ) ) {
		// Checked again here: an account that became staff after the code was sent cannot use it (the code is already spent).
		return new WP_Error( 'jlife_auth_code', __( 'That verification code is not valid. Please check it or ask for a new one.', 'jlife-auth' ) );
	}

	if ( 'signin' === $checked['purpose'] ) {
		return $user ? array(
			'user_id'     => (int) $user->ID,
			'purpose'     => 'signin',
			'notice'      => '',
			'notice_code' => '',
			'redirect_to' => (string) ( $checked['payload']['redirect_to'] ?? '' ),
		) : new WP_Error( 'jlife_auth_code', __( 'That verification code is not valid. Please check it or ask for a new one.', 'jlife-auth' ) );
	}

	$payload  = (array) $checked['payload'];
	$mode     = jlife_auth_join_mode( (string) ( $payload['mode'] ?? '' ) );
	$group    = null;
	$campaign = null;
	if ( 'invite' === $mode ) {
		$group = jlife_challenges_joinable_group_for_invite( (string) $payload['invite_code'] );
		if ( ! $group ) {
			// Replaced or expired since the form was sent: refused before an account is made.
			return new WP_Error( 'jlife_invite_invalid', __( 'That group invitation code is not valid. Please ask your group for a new one.', 'jlife-auth' ) );
		}
	} elseif ( 'wait' !== $mode ) {
		$campaign = jlife_challenges_open_campaign();
		if ( ! $campaign ) {
			return new WP_Error( 'jlife_auth_no_campaign', __( 'There is no Marathon open to join right now. Please try again later.', 'jlife-auth' ) );
		}
		$payload['campaign_id'] = (int) $campaign['id'];
	}
	$user_id = $user ? (int) $user->ID : jlife_auth_create_participant( $email, $payload );
	if ( is_wp_error( $user_id ) ) {
		return $user_id;
	}
	delete_transient( jlife_auth_pending_join_key( $user_id ) ); // The newest choice replaces one that was never confirmed.
	$minor   = 'start' === $mode && 'minor' === jlife_auth_stored_age_band( $user_id );
	$already = ( $group && jlife_auth_is_in_group( $user_id, $group ) )
		|| ( 'solo' === $mode && $campaign && jlife_challenges_active_enrollment( (int) $campaign['id'], $user_id ) );
	if ( 'wait' !== $mode && ! $minor && ! $already ) {
		// Even if the save fails, nothing is joined without the confirmation.
		jlife_auth_save_pending_join( $user_id, $payload, $group );
		return array(
			'user_id'     => $user_id,
			'purpose'     => 'join',
			'notice'      => '',
			'notice_code' => '',
			'pending'     => true,
		);
	}
	// Messages from the join work are written in the person's own language (D13): their account's, else the one chosen on the form.
	$chosen = $user ? (string) get_user_meta( $user_id, 'locale', true ) : (string) ( $payload['locale'] ?? '' );
	$done   = jlife_auth_in_locale(
		$chosen,
		static function () use ( $user_id, $payload, $minor ) {
			return $minor ? array(
				'error'       => null,
				'notice'      => jlife_auth_details_error( (string) $payload['first_name'], 'minor', 'start' )->get_error_message(),
				'notice_code' => 'jlife_minor_cannot_start',
			) : jlife_auth_do_join( $user_id, $payload );
		}
	);
	if ( is_wp_error( $done['error'] ) ) {
		return $done['error'];
	}
	$result = array(
		'user_id'     => $user_id,
		'purpose'     => 'join',
		'notice'      => $done['notice'],
		'notice_code' => $done['notice_code'],
	);
	if ( $group ) {
		$result['group_id'] = (int) $group['id'];
	}
	if ( ! empty( $done['waiting'] ) ) {
		$result['waiting'] = true;
	}
	return $result;
}

/**
 * Is the person an active member of this group?
 *
 * @param int   $user_id Participant.
 * @param array $group   Group row.
 * @return bool
 */
function jlife_auth_is_in_group( $user_id, $group ) {
	$ids = array_column( jlife_challenges_active_memberships( (int) $group['campaign_id'], $user_id ), 'group_id' );
	return in_array( (int) $group['id'], array_map( 'intval', $ids ), true );
}

/**
 * Transient key for a person's saved join.
 *
 * @param int $user_id Participant.
 * @return string
 */
function jlife_auth_pending_join_key( $user_id ) {
	return 'jlife_auth_pending_join_' . (int) $user_id;
}

/**
 * Save a join until the person confirms it. A newer one replaces it.
 *
 * @param int        $user_id Participant whose email was just verified.
 * @param array      $payload Join details from the code request.
 * @param array|null $group   Group row the invitation opens; null for solo and start.
 */
function jlife_auth_save_pending_join( $user_id, $payload, $group ) {
	$group_id = $group ? (int) $group['id'] : 0;
	set_transient(
		jlife_auth_pending_join_key( $user_id ),
		array(
			// The group (0 for none) and a random part: a form carries this, so it can only confirm what it showed.
			'id'       => $group_id . '-' . bin2hex( random_bytes( 16 ) ),
			'group_id' => $group_id,
			'payload'  => $payload,
		),
		JLIFE_AUTH_PENDING_JOIN_TTL
	);
}

/**
 * The person's saved join, while it can still be made: an invitation that still
 * opens its group, which they are not in yet; or solo or start, in the campaign
 * open now (solo only while they are not enrolled in it).
 *
 * @param int $user_id Signed-in participant.
 * @return array|null { id: string, mode: invite|solo|start, payload: array, group: array|null, campaign_id: int }
 */
function jlife_auth_pending_join( $user_id ) {
	$saved = $user_id > 0 && jlife_auth_email_code_allowed( $user_id ) ? get_transient( jlife_auth_pending_join_key( $user_id ) ) : false;
	if ( ! is_array( $saved ) ) {
		return null;
	}
	$payload = $saved['payload'];
	$mode    = jlife_auth_join_mode( (string) ( $payload['mode'] ?? '' ) );
	$group   = null;
	if ( 'invite' === $mode ) {
		$group = jlife_challenges_joinable_group_for_invite( (string) $payload['invite_code'] );
		if ( ! $group || (int) $group['id'] !== $saved['group_id'] || jlife_auth_is_in_group( $user_id, $group ) ) {
			return null;
		}
		$campaign_id = (int) $group['campaign_id'];
	} else {
		$campaign    = jlife_challenges_open_campaign();
		$campaign_id = $campaign ? (int) $campaign['id'] : 0;
		if ( ! $campaign_id || ( 'solo' === $mode && jlife_challenges_active_enrollment( $campaign_id, $user_id ) ) ) {
			return null;
		}
		$payload['campaign_id'] = $campaign_id;
	}
	return array(
		'id'          => $saved['id'],
		'mode'        => $mode,
		'payload'     => $payload,
		'group'       => $group,
		'campaign_id' => $campaign_id,
	);
}

/**
 * Take the saved join a form showed, to make it or to drop it. Only one request
 * can; anything replaced, used or expired since the form was shown gives null.
 *
 * @param int    $user_id Signed-in participant.
 * @param string $shown   The `id` the form carried.
 * @return array|null As jlife_auth_pending_join().
 */
function jlife_auth_claim_pending_join( $user_id, $shown ) {
	$pending = jlife_auth_pending_join( $user_id );
	if ( ! $pending || ! hash_equals( $pending['id'], (string) $shown ) ) {
		return null;
	}
	if ( ! delete_transient( jlife_auth_pending_join_key( $user_id ) ) ) {
		wp_cache_delete( '_transient_' . jlife_auth_pending_join_key( $user_id ), 'options' ); // Another request took it: forget the copy read above.
		return null;
	}
	return $pending;
}

/**
 * Let one confirm form at a time work for a person: a second tap waits here until
 * the first request has ended (which frees the lock), then finds its result.
 * Without the lock (a timeout) jlife_auth_claim_pending_join() still lets only
 * one request make the join.
 *
 * @param int $user_id Signed-in participant.
 */
function jlife_auth_lock_confirm( $user_id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a database lock, not data.
	$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', 'jlife_auth_' . substr( jlife_auth_hash( 'confirm|' . $wpdb->prefix . '|' . (int) $user_id ), 0, 40 ) ) );
}

/**
 * Take the saved join a form confirmed. The name and age are checked first, so a
 * mistake loses nothing. They count only for an account with no stored age band;
 * otherwise what was posted is ignored.
 *
 * @param int    $user_id Signed-in participant.
 * @param string $shown   The `id` the form carried.
 * @param array  $typed   { first_name?, age_band? } as posted.
 * @return array|WP_Error|null As jlife_auth_claim_pending_join(), or what to correct.
 */
function jlife_auth_confirm_pending_join( $user_id, $shown, $typed ) {
	$pending = jlife_auth_pending_join( $user_id );
	if ( ! $pending || ! hash_equals( $pending['id'], (string) $shown ) ) {
		return null;
	}
	$user  = get_userdata( $user_id );
	$first = trim( mb_substr( (string) ( $typed['first_name'] ?? '' ), 0, 60 ) );
	$band  = jlife_auth_stored_age_band( $user_id );
	$asked = '' === $band;
	if ( $asked ) {
		$band = (string) ( $typed['age_band'] ?? '' );
	}
	$wrong = jlife_auth_details_error( $asked ? $first : $user->user_login, $band, $pending['mode'] );
	if ( $wrong ) {
		return $wrong;
	}
	$pending = jlife_auth_claim_pending_join( $user_id, $shown );
	if ( ! $pending ) {
		return null;
	}
	$pending['payload']['age_band'] = $band;
	if ( $asked && $user->first_name !== $first ) {
		wp_update_user(
			array(
				'ID'           => $user_id,
				'first_name'   => wp_slash( $first ),
				'nickname'     => wp_slash( $first ),
				'display_name' => wp_slash( $first ),
			)
		);
	}
	return $pending;
}

/**
 * Make a confirmed join. Every rule is checked again by the join itself, and a
 * stored age band wins over the one typed on the form.
 *
 * @param int   $user_id Signed-in participant.
 * @param array $pending jlife_auth_claim_pending_join().
 * @return array { notice: string, started: array|null } `notice` is why it was not made, or ''; `started` is the new group: { id, invite_code, name }.
 */
function jlife_auth_make_pending_join( $user_id, $pending ) {
	$payload = $pending['payload'];
	$band    = jlife_auth_stored_age_band( $user_id );
	if ( '' !== $band ) {
		$payload['age_band'] = $band;
	}
	$done = jlife_auth_do_join( $user_id, $payload );
	if ( is_wp_error( $done['error'] ) ) {
		$done['notice'] = $done['error']->get_error_message();
	}
	return array(
		'notice'  => 'jlife_already_enrolled' === $done['notice_code'] ? '' : $done['notice'],
		'started' => $done['started'],
	);
}

/**
 * The join itself, after the emailed code is checked: a group by invite code,
 * "Read on my own", or "Start a group". Errors that must not stop sign-in come
 * back as a notice.
 *
 * @param int   $user_id Participant.
 * @param array $payload Join details from the code request.
 * @return array { error: WP_Error|null, notice: string, notice_code: string, started: array|null, waiting?: bool }
 */
function jlife_auth_do_join( $user_id, $payload ) {
	$out  = array(
		'error'       => null,
		'notice'      => '',
		'notice_code' => '',
		'started'     => null,
	);
	$mode = jlife_auth_join_mode( (string) ( $payload['mode'] ?? '' ) );
	if ( 'wait' === $mode ) {
		// The person chose to start on Dec 20 (#178). Only that choice is kept here,
		// with no enrollment, consent or reminder; the rollover (#180) enrolls them later.
		if ( function_exists( 'jlife_challenges_set_waiting_for_official' ) ) {
			jlife_challenges_set_waiting_for_official( $user_id, (string) ( $payload['age_band'] ?? '' ) );
			$out['waiting'] = true;
		}
		return $out;
	}
	$enrolled = array_map( 'intval', array_column( jlife_challenges_user_enrollments( $user_id ), 'campaign_id' ) );
	if ( 'solo' === $mode ) {
		$joined = jlife_challenges_enroll_solo( $user_id, (int) ( $payload['campaign_id'] ?? 0 ), $payload['age_band'] );
	} elseif ( 'start' === $mode ) {
		// The enrollment keeps its stored age band: a person already enrolled as 13-17 stays a minor here.
		$campaign = jlife_challenges_open_campaign();
		$joined   = $campaign ? jlife_challenges_enroll_solo( $user_id, (int) $campaign['id'], $payload['age_band'] ) : jlife_challenges_denied();
		if ( ! is_wp_error( $joined ) ) {
			$joined = jlife_challenges_start_group( $user_id, (string) ( $payload['group_name'] ?? '' ) );
			if ( ! is_wp_error( $joined ) ) {
				$out['started'] = array(
					'id'          => (int) $joined['id'],
					'invite_code' => (string) $joined['invite_code'],
					'name'        => (string) $joined['name'],
				);
			}
		}
	} else {
		$joined = jlife_challenges_join_with_code( $user_id, $payload['invite_code'], $payload['age_band'] );
	}
	if ( is_wp_error( $joined ) ) {
		// Already in that group, at the group limit, or could not start a group: they are signed in; tell them.
		if ( ! in_array( $joined->get_error_code(), JLIFE_AUTH_SOFT_JOIN_ERRORS, true ) ) {
			$out['error'] = $joined;
			return $out;
		}
		$out['notice']      = $joined->get_error_message();
		$out['notice_code'] = $joined->get_error_code();
	}
	// The unticked "email me each morning's reading" box: only a ticked box opts in, in the language chosen on the form.
	// Someone already enrolled in that campaign keeps the choice they have; they change it on Today or My Marathon.
	if ( ! empty( $payload['reminders'] ) && function_exists( 'jlife_challenges_reminder_campaign_id' ) ) {
		$campaign_id = jlife_challenges_reminder_campaign_id( $user_id );
		if ( $campaign_id > 0 && ! in_array( $campaign_id, $enrolled, true ) ) {
			jlife_challenges_set_reminder( $user_id, $user_id, $campaign_id, true, (string) ( $payload['locale'] ?? '' ) );
		}
	}
	return $out;
}

/**
 * Does the user still need to accept the current consent wording?
 *
 * @param int $user_id User.
 * @return bool
 */
function jlife_auth_needs_consent( $user_id ) {
	return jlife_auth_is_participant( $user_id ) && JLIFE_AUTH_CONSENT_VERSION !== get_user_meta( $user_id, 'jlife_consent_version', true );
}

/**
 * Record acceptance of the current consent wording.
 *
 * @param int $user_id User.
 */
function jlife_auth_record_consent( $user_id ) {
	$old_version = (string) get_user_meta( $user_id, 'jlife_consent_version', true );
	if ( '' !== $old_version && JLIFE_AUTH_CONSENT_VERSION !== $old_version && function_exists( 'jlife_challenges_audit' ) ) {
		// Keep the earlier acceptance in the audit log: ids, versions and the time only.
		jlife_challenges_audit(
			$user_id,
			'consent_superseded',
			'user',
			$user_id,
			0,
			array(
				'old_version' => $old_version,
				'old_at'      => (string) get_user_meta( $user_id, 'jlife_consent_at', true ),
				'new_version' => JLIFE_AUTH_CONSENT_VERSION,
			)
		);
	}
	update_user_meta( $user_id, 'jlife_consent_version', JLIFE_AUTH_CONSENT_VERSION );
	update_user_meta( $user_id, 'jlife_consent_at', current_time( 'mysql', true ) );
	if ( function_exists( 'jlife_challenges_user_enrollments' ) ) {
		foreach ( jlife_challenges_user_enrollments( $user_id ) as $e ) {
			jlife_challenges_record_consent( $user_id, (int) $e['campaign_id'], JLIFE_AUTH_CONSENT_VERSION );
		}
	}
}
