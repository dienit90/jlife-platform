<?php
/**
 * Recoverable group invitations (#330 PR 2; owner decision 2026-12-04,
 * Option A). Design doc §2 (`groups`), §4c and the access matrix.
 *
 * Next to the unchanged HMAC lookup hash (`invite_hash`), a group keeps an
 * encrypted copy of its current code in `invite_secret`, so the same code can be
 * shared again on later visits, by the group's active members (#372; the
 * starter only until then):
 *
 * - libsodium XChaCha20-Poly1305 (IETF) AEAD; stored as `v1:` + base64(nonce ‖
 *   ciphertext) with a fresh random 24-byte nonce every time, so the same code
 *   never gives the same value. The additional data binds the value to its
 *   group and campaign: copied onto another row it no longer decrypts.
 * - The key is the constant JLIFE_INVITE_KEY in wp-config.php (32 random bytes,
 *   base64). It is separate from wp_salt(), never stored in the database, and
 *   never printed. Without a usable key nothing is encrypted and starters get
 *   today's one-time reveal; operators see an admin notice and
 *   `wp jlife invite-key status` fails until the key is set.
 * - Nothing rotates automatically. A value that does not decrypt is
 *   unreadable; one that decrypts to a code that no longer matches the stored
 *   hash (e.g. after a salt rotation) is a mismatch. Neither is ever shown.
 *
 * This is a narrow application-layer encryption of an invitation credential,
 * not participant data (docs/integration-boundaries.md).
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer.

/**
 * The stored format's prefix.
 */
const JLIFE_CHALLENGES_INVITE_SECRET_PREFIX = 'v1:';

/**
 * The configured key as text (base64), from the JLIFE_INVITE_KEY constant.
 *
 * @return string '' when none is set.
 */
function jlife_challenges_invite_key_text() {
	$text = defined( 'JLIFE_INVITE_KEY' ) ? (string) constant( 'JLIFE_INVITE_KEY' ) : '';
	/**
	 * Filters the invitation key text (base64 of 32 bytes). For tests and
	 * unusual hosting only; production sets JLIFE_INVITE_KEY in wp-config.php.
	 *
	 * @param string $text The key as configured.
	 */
	return trim( (string) apply_filters( 'jlife_challenges_invite_key', $text ) );
}

/**
 * Can this server do the AEAD (PHP's sodium or WordPress's bundled sodium_compat)?
 *
 * @return bool
 */
function jlife_challenges_invite_crypto_available() {
	return function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' )
		&& function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' );
}

/**
 * The key's state.
 *
 * @return string ready|missing|invalid|unsupported
 */
function jlife_challenges_invite_key_status() {
	if ( ! jlife_challenges_invite_crypto_available() ) {
		return 'unsupported';
	}
	$text = jlife_challenges_invite_key_text();
	if ( '' === $text ) {
		return 'missing';
	}
	$raw = base64_decode( $text, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key's configured format.
	return ( false !== $raw && 32 === strlen( $raw ) ) ? 'ready' : 'invalid';
}

/**
 * The key bytes, or null when it is not ready.
 *
 * @return string|null 32 raw bytes.
 */
function jlife_challenges_invite_key() {
	if ( 'ready' !== jlife_challenges_invite_key_status() ) {
		return null;
	}
	return (string) base64_decode( jlife_challenges_invite_key_text(), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key's configured format.
}

/**
 * Decode a base64 key given to a command (an old key for re-encryption).
 *
 * @param string $text Base64 text.
 * @return string|null 32 raw bytes, or null when malformed.
 */
function jlife_challenges_invite_key_from_text( $text ) {
	$raw = base64_decode( trim( (string) $text ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key's configured format.
	return ( false !== $raw && 32 === strlen( $raw ) ) ? $raw : null;
}

/**
 * A short, non-secret identifier of the current key, so an operator can tell
 * after a restore whether a host has the same key. 8 hex characters of a
 * domain-separated hash: nothing about the key can be recovered from it.
 *
 * @param string|null $key Raw key (default: the configured one).
 * @return string '' when there is no key.
 */
function jlife_challenges_invite_key_id( $key = null ) {
	$key = null === $key ? jlife_challenges_invite_key() : $key;
	return null === $key ? '' : substr( hash( 'sha256', 'jlife-invite-key-id|' . $key ), 0, 8 );
}

/**
 * The additional authenticated data for a group's secret.
 *
 * @param int $group_id    Group.
 * @param int $campaign_id Campaign.
 * @return string
 */
function jlife_challenges_invite_aad( $group_id, $campaign_id ) {
	return 'jlife-invite|group:' . (int) $group_id . '|campaign:' . (int) $campaign_id;
}

/**
 * Encrypt a code for one group.
 *
 * @param string      $code        Invite code.
 * @param int         $group_id    Group.
 * @param int         $campaign_id The group's campaign.
 * @param string|null $key         Raw key (default: the configured one).
 * @return string|null The stored value, or null (no key, or the encryption failed).
 */
function jlife_challenges_encrypt_invite( $code, $group_id, $campaign_id, $key = null ) {
	$key = null === $key ? jlife_challenges_invite_key() : $key;
	if ( null === $key || ! jlife_challenges_invite_crypto_available() ) {
		return null;
	}
	try {
		$nonce  = random_bytes( 24 );
		$cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( strtoupper( trim( (string) $code ) ), jlife_challenges_invite_aad( $group_id, $campaign_id ), $nonce, $key );
		$value  = JLIFE_CHALLENGES_INVITE_SECRET_PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage format.
	} catch ( Throwable $e ) {
		$value = null;
	}
	/**
	 * Filters a freshly encrypted invite value (a fault-injection point for the
	 * fail-closed tests). A value that does not decrypt back is never stored.
	 *
	 * @param string|null $value    The value, or null on failure.
	 * @param int         $group_id Group.
	 */
	$value = apply_filters( 'jlife_challenges_invite_encrypted', $value, (int) $group_id );
	return is_string( $value ) && '' !== $value ? $value : null;
}

/**
 * Decrypt a group's stored value.
 *
 * @param string      $value       Stored value.
 * @param int         $group_id    Group.
 * @param int         $campaign_id The group's campaign.
 * @param string|null $key         Raw key (default: the configured one).
 * @return string|null The code, or null (no key, wrong key, tampered, moved, unknown format).
 */
function jlife_challenges_decrypt_invite( $value, $group_id, $campaign_id, $key = null ) {
	$key   = null === $key ? jlife_challenges_invite_key() : $key;
	$value = (string) $value;
	if ( null === $key || 0 !== strpos( $value, JLIFE_CHALLENGES_INVITE_SECRET_PREFIX ) || ! jlife_challenges_invite_crypto_available() ) {
		return null;
	}
	$raw = base64_decode( substr( $value, strlen( JLIFE_CHALLENGES_INVITE_SECRET_PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage format.
	if ( false === $raw || strlen( $raw ) < 24 + 16 + 1 ) {
		return null;
	}
	try {
		$code = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, 24 ), jlife_challenges_invite_aad( $group_id, $campaign_id ), substr( $raw, 0, 24 ), $key );
	} catch ( Throwable $e ) {
		return null;
	}
	return is_string( $code ) && '' !== $code ? $code : null;
}

/**
 * What an active member of a group can be shown on My Group (#372, owner
 * decision 2026-12-07, revising the starter-only reading of #330). The gate is
 * the group feed's (jlife_challenges_can_read_feed()): an active membership on
 * an active enrollment in that exact, active group. Everyone else, organizers
 * who are not members included, gets `denied` and no code. Reading never
 * creates, replaces or extends a code.
 *
 * States: denied | closed (the campaign takes no new members) | none (no code,
 * e.g. revoked) | expired | unavailable (the key is not ready: one-time reveal
 * only) | legacy (made before PR 2: hash only) | unreadable (does not decrypt: wrong or lost
 * key, damaged or moved value; the hashed code still works) | mismatch (decrypts,
 * but no longer matches the stored hash, e.g. after a salt rotation: the code no
 * longer works) | ok (with the code).
 *
 * @param int $user_id  Viewer.
 * @param int $group_id Group.
 * @return array { state: string, code: string }
 */
function jlife_challenges_member_invite( $user_id, $group_id ) {
	$out = static fn( $state, $code = '' ) => array(
		'state' => $state,
		'code'  => $code,
	);
	if ( ! jlife_challenges_can_read_feed( (int) $user_id, (int) $group_id ) ) {
		return $out( 'denied' );
	}
	$group    = jlife_challenges_get_group( (int) $group_id );
	$campaign = $group ? jlife_challenges_get_campaign( (int) $group['campaign_id'] ) : null;
	if ( ! $group || 'active' !== $group['status'] ) {
		return $out( 'denied' );
	}
	if ( ! $campaign || ! jlife_challenges_campaign_is_open( $campaign ) ) {
		return $out( 'closed' );
	}
	if ( '' === (string) $group['invite_hash'] ) {
		return $out( 'none' );
	}
	if ( ! empty( $group['invite_expires'] ) && strtotime( $group['invite_expires'] . ' UTC' ) < jlife_challenges_now()->getTimestamp() ) {
		return $out( 'expired' );
	}
	if ( 'ready' !== jlife_challenges_invite_key_status() ) {
		return $out( 'unavailable' );
	}
	if ( '' === (string) ( $group['invite_secret'] ?? '' ) ) {
		return $out( 'legacy' );
	}
	$code = jlife_challenges_decrypt_invite( (string) $group['invite_secret'], (int) $group['id'], (int) $group['campaign_id'] );
	if ( null === $code ) {
		return $out( 'unreadable' );
	}
	if ( ! hash_equals( (string) $group['invite_hash'], jlife_challenges_hash_invite( $code ) ) ) {
		return $out( 'mismatch' );
	}
	return $out( 'ok', $code );
}

/**
 * The same states for the group's active starter only
 * (jlife_challenges_is_group_starter()): `denied` for everyone else, other
 * members included. Starter-only actions (the replayed new-code form) use this;
 * showing and sharing the code uses jlife_challenges_member_invite().
 *
 * @param int $user_id  Viewer.
 * @param int $group_id Group.
 * @return array { state: string, code: string }
 */
function jlife_challenges_starter_invite( $user_id, $group_id ) {
	if ( ! jlife_challenges_is_group_starter( (int) $user_id, (int) $group_id ) ) {
		return array(
			'state' => 'denied',
			'code'  => '',
		);
	}
	return jlife_challenges_member_invite( $user_id, $group_id );
}

/**
 * The selected group's current invite code, for its active starter only.
 *
 * @param int $user_id  Viewer.
 * @param int $group_id Group.
 * @return string|null The code, or null for anyone else and on any failure.
 */
function jlife_challenges_get_invite_for_starter( $user_id, $group_id ) {
	$r = jlife_challenges_starter_invite( $user_id, $group_id );
	return 'ok' === $r['state'] ? $r['code'] : null;
}

/**
 * Is this exact code stored retrievably for the group (so the page need not
 * say "this is the only time we show it")?
 *
 * @param int    $group_id Group.
 * @param string $code     The code just shown.
 * @return bool
 */
function jlife_challenges_invite_is_retrievable( $group_id, $code ) {
	$group = (int) $group_id > 0 ? jlife_challenges_get_group( (int) $group_id ) : null;
	if ( ! $group || '' === (string) ( $group['invite_secret'] ?? '' ) ) {
		return false;
	}
	$stored = jlife_challenges_decrypt_invite( (string) $group['invite_secret'], (int) $group['id'], (int) $group['campaign_id'] );
	return null !== $stored && hash_equals( $stored, strtoupper( trim( (string) $code ) ) );
}

/**
 * The readiness report for operators (WP-CLI and the admin notice). Never
 * contains the key.
 *
 * @return array { status, key_id, stored, legacy, message }
 */
function jlife_challenges_invite_key_report() {
	global $wpdb;
	$t      = jlife_challenges_table( 'groups' );
	$status = jlife_challenges_invite_key_status();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
	$counts   = (array) $wpdb->get_row( "SELECT SUM(invite_secret IS NOT NULL AND invite_secret <> '') AS stored, SUM(invite_secret IS NULL OR invite_secret = '') AS legacy FROM {$t} WHERE status = 'active' AND invite_hash <> ''", ARRAY_A );
	$messages = array(
		'ready'       => __( 'Group invitations can be shown again to the group\'s starter.', 'jlife-challenges' ),
		'missing'     => __( 'JLIFE_INVITE_KEY is not set in wp-config.php.', 'jlife-challenges' ),
		'invalid'     => __( 'JLIFE_INVITE_KEY is not a valid key (it must be 32 random bytes, base64).', 'jlife-challenges' ),
		'unsupported' => __( 'This server cannot use the libsodium XChaCha20-Poly1305 cipher.', 'jlife-challenges' ),
	);
	return array(
		'status'  => $status,
		'key_id'  => jlife_challenges_invite_key_id(),
		'stored'  => (int) ( $counts['stored'] ?? 0 ),
		'legacy'  => (int) ( $counts['legacy'] ?? 0 ),
		'message' => $messages[ $status ],
	);
}

/**
 * The operator notice in wp-admin when invitations cannot be stored
 * retrievably. Shown to administrators only; never contains the key.
 */
function jlife_challenges_invite_key_notice() {
	if ( ! current_user_can( 'manage_options' ) || 'ready' === jlife_challenges_invite_key_status() ) {
		return;
	}
	$report = jlife_challenges_invite_key_report();
	echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'J-Life: group invitations are in one-time mode.', 'jlife-challenges' ) . '</strong> '
		. esc_html( $report['message'] ) . ' '
		. esc_html__( 'Starters see a new invitation code only once and cannot share it again later. Set the key as described in the invitation-key runbook, then check with: wp jlife invite-key status', 'jlife-challenges' )
		. '</p></div>';
}
add_action( 'admin_notices', 'jlife_challenges_invite_key_notice' );
add_action( 'network_admin_notices', 'jlife_challenges_invite_key_notice' );

/**
 * Store encrypted copies of codes an organizer legitimately holds in plaintext:
 * the 0600 `<plan>.codes.csv` that `rollover-groups --execute` writes. Each
 * code is matched by its HMAC to an active group; only an exact hash match is
 * encrypted, and only into a group that has no readable copy yet. Nothing
 * rotates, no expiry changes. One audit row with counts only.
 *
 * @param int    $actor   Organizer.
 * @param string $file    Codes file (header with an `invite_code` column).
 * @param bool   $dry_run Count only, write nothing.
 * @return array|WP_Error { rows, stored, already, no_match, failed }
 */
function jlife_challenges_backfill_invites( $actor, $file, $dry_run = false ) {
	if ( ! jlife_challenges_is_organizer( (int) $actor ) ) {
		return jlife_challenges_denied();
	}
	if ( 'ready' !== jlife_challenges_invite_key_status() ) {
		return new WP_Error( 'jlife_invite_key_not_ready', 'JLIFE_INVITE_KEY is not ready; run: wp jlife invite-key status' );
	}
	$h = is_readable( (string) $file ) ? fopen( (string) $file, 'r' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- CLI-only owner file.
	if ( false === $h ) {
		return new WP_Error( 'jlife_codes_file', 'Cannot read the codes file.' );
	}
	$header = fgetcsv( $h, 0, ',', '"', '\\' );
	$header = is_array( $header ) ? array_map( static fn( $c ) => trim( str_replace( "\xEF\xBB\xBF", '', (string) $c ) ), $header ) : array();
	$col    = array_search( 'invite_code', $header, true );
	if ( false === $col ) {
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CLI-only owner file.
		return new WP_Error( 'jlife_codes_file', 'The codes file has no invite_code column.' );
	}
	global $wpdb;
	$t      = jlife_challenges_table( 'groups' );
	$counts = array(
		'rows'     => 0,
		'stored'   => 0,
		'already'  => 0,
		'no_match' => 0,
		'failed'   => 0,
	);
	while ( false !== ( $row = fgetcsv( $h, 0, ',', '"', '\\' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- line by line.
		$code = strtoupper( trim( (string) ( $row[ $col ] ?? '' ) ) );
		if ( '' === $code ) {
			continue;
		}
		++$counts['rows'];
		$hash = jlife_challenges_hash_invite( $code );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		$group = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE invite_hash = %s AND status = 'active'", $hash ), ARRAY_A );
		if ( ! $group || ! hash_equals( (string) $group['invite_hash'], $hash ) ) {
			++$counts['no_match'];
			continue;
		}
		$current = '' !== (string) $group['invite_secret'] ? jlife_challenges_decrypt_invite( (string) $group['invite_secret'], (int) $group['id'], (int) $group['campaign_id'] ) : null;
		if ( null !== $current && hash_equals( $code, $current ) ) {
			++$counts['already'];
			continue;
		}
		if ( $dry_run ) {
			++$counts['stored'];
			continue;
		}
		$secret = jlife_challenges_encrypt_invite( $code, (int) $group['id'], (int) $group['campaign_id'] );
		if ( null === $secret || jlife_challenges_decrypt_invite( $secret, (int) $group['id'], (int) $group['campaign_id'] ) !== $code ) {
			++$counts['failed'];
			continue;
		}
		// Only while the row still has this hash: a code replaced meanwhile is left alone.
		$done = $wpdb->update(
			$t,
			array( 'invite_secret' => $secret ),
			array(
				'id'          => (int) $group['id'],
				'invite_hash' => $hash,
				'status'      => 'active',
			),
			array( '%s' ),
			array( '%d', '%s', '%s' )
		);
		if ( $done ) {
			++$counts['stored'];
		} else {
			++$counts['failed'];
		}
	}
	fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CLI-only owner file.
	if ( ! $dry_run ) {
		jlife_challenges_audit( (int) $actor, 'invite_backfill', 'system', 0, 0, $counts );
	}
	return $counts;
}

/**
 * Re-encrypt every stored invite under the current key (after a key rotation).
 * Each value is first tried with the current key (already done: counted as
 * `current`), then with the old key; it is re-encrypted only when the
 * decrypted code still matches the row's hash. Codes never change. Values that
 * neither key opens are counted and left alone. Idempotent. One audit row with
 * counts only.
 *
 * @param int    $actor   Organizer.
 * @param string $old_key The previous key (base64).
 * @return array|WP_Error { examined, reencrypted, current, unreadable, failed }
 */
function jlife_challenges_reencrypt_invites( $actor, $old_key ) {
	if ( ! jlife_challenges_is_organizer( (int) $actor ) ) {
		return jlife_challenges_denied();
	}
	$old = jlife_challenges_invite_key_from_text( (string) $old_key );
	$new = jlife_challenges_invite_key();
	if ( null === $new ) {
		return new WP_Error( 'jlife_invite_key_not_ready', 'JLIFE_INVITE_KEY is not ready; run: wp jlife invite-key status' );
	}
	if ( null === $old ) {
		return new WP_Error( 'jlife_invite_old_key', 'The old key is not a valid key (32 bytes, base64).' );
	}
	global $wpdb;
	$t = jlife_challenges_table( 'groups' );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
	$rows   = (array) $wpdb->get_results( "SELECT id, campaign_id, invite_hash, invite_secret FROM {$t} WHERE invite_secret IS NOT NULL AND invite_secret <> ''", ARRAY_A );
	$counts = array(
		'examined'    => count( $rows ),
		'reencrypted' => 0,
		'current'     => 0,
		'unreadable'  => 0,
		'failed'      => 0,
	);
	foreach ( $rows as $row ) {
		$id  = (int) $row['id'];
		$cid = (int) $row['campaign_id'];
		if ( null !== jlife_challenges_decrypt_invite( (string) $row['invite_secret'], $id, $cid, $new ) ) {
			++$counts['current'];
			continue;
		}
		$code = jlife_challenges_decrypt_invite( (string) $row['invite_secret'], $id, $cid, $old );
		if ( null === $code || ! hash_equals( (string) $row['invite_hash'], jlife_challenges_hash_invite( $code ) ) ) {
			++$counts['unreadable'];
			continue;
		}
		$secret = jlife_challenges_encrypt_invite( $code, $id, $cid, $new );
		if ( null === $secret || jlife_challenges_decrypt_invite( $secret, $id, $cid, $new ) !== $code ) {
			++$counts['failed'];
			continue;
		}
		$done = $wpdb->update(
			$t,
			array( 'invite_secret' => $secret ),
			array(
				'id'            => $id,
				'invite_secret' => (string) $row['invite_secret'],
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		if ( $done ) {
			++$counts['reencrypted'];
		} else {
			++$counts['failed'];
		}
	}
	jlife_challenges_audit( (int) $actor, 'invite_reencrypted', 'system', 0, 0, $counts );
	return $counts;
}
