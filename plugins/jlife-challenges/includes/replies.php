<?php
/**
 * Replies on group shares (#298 Slice 2; amends #55 D6 and #62, which excluded
 * replies from the MVP, with the owner's approval of 2026-11-30).
 *
 * A member writes a short reply under a released post in their group. One level
 * only (no replies to replies), group-visible, no mentions, attachments, private
 * messages or notifications, and never any points (docs/challenges-engine-design.md §4n).
 *
 * Rules (owner decisions on #298, 2026-11-30):
 * - Only current members of THAT group can read or write replies, and only under
 *   a `shared` post; hidden, scheduled and removed posts show and take none.
 * - Each reply records the post's incarnation (share IDs are reused). Removing or
 *   withdrawing a post deletes its replies; a reply typed for an earlier
 *   incarnation never lands under a re-shared post.
 * - Editing a post keeps its replies; the post shows "Edited" with the time
 *   (group_shares.edited, set only when the content really changes).
 * - Duplicate submissions (double tap, retry, replayed form) are stopped by a
 *   server-checked key per form (UNIQUE user + key), not by the nonce. A modest
 *   per-person rate limit and a length limit are enforced on the server.
 * - Authors delete their own replies (the text is gone for good; a tombstone row
 *   keeps the form key used and still counts toward the hourly limit). Former members can remove
 *   all of their replies in a group they left without seeing anything in it.
 * - A closed campaign is read-only, except that deleting one's own replies is
 *   always allowed.
 * - Off by default (option jlife_challenges_replies_enabled); switched on by an
 *   organizer on J-Life → Groups. While it is on, members can report posts and
 *   replies; organizers hide or dismiss on J-Life → Reports (reports.php).
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer; every query goes through the gate; WordPress has no API for them.

const JLIFE_CHALLENGES_REPLIES_OPTION = 'jlife_challenges_replies_enabled';

/**
 * Longest reply, in characters (line breaks count as one).
 */
const JLIFE_CHALLENGES_REPLY_MAX_CHARS = 500;

/**
 * Most replies one person can post in an hour, across all groups.
 */
const JLIFE_CHALLENGES_REPLY_RATE_PER_HOUR = 20;

/**
 * Is the Reply feature switched on? Default off.
 *
 * @return bool
 */
function jlife_challenges_replies_enabled() {
	return '1' === (string) get_option( JLIFE_CHALLENGES_REPLIES_OPTION, '0' );
}

/**
 * Switch Reply on or off (J-Life → Groups). Organizers only; audited. Switching
 * off hides replies and the form; nothing is deleted.
 *
 * @param int  $actor_id Organizer.
 * @param bool $on       New state.
 * @return true|WP_Error
 */
function jlife_challenges_set_replies_enabled( $actor_id, $on ) {
	if ( ! jlife_challenges_is_organizer( (int) $actor_id ) ) {
		return jlife_challenges_denied();
	}
	$before = jlife_challenges_replies_enabled();
	update_option( JLIFE_CHALLENGES_REPLIES_OPTION, $on ? '1' : '0' );
	jlife_challenges_audit( (int) $actor_id, 'replies_toggled', 'settings', 0, 0, array( 'enabled' => array( $before, (bool) $on ) ) );
	return true;
}

/**
 * May this person write replies in this group right now? The feature is on and
 * the person may interact there (active member, campaign takes writes, guardian
 * agreed where required).
 *
 * @param int   $user_id Viewer.
 * @param array $group   Group row.
 * @return bool
 */
function jlife_challenges_can_reply_in_group( $user_id, $group ) {
	return jlife_challenges_replies_enabled() && jlife_challenges_group_interaction_allowed( (int) $user_id, $group );
}

/**
 * A fresh key for one reply form (32 hex characters). The server stores it with
 * the reply, so submitting the same form twice can only ever create one reply.
 *
 * @return string
 */
function jlife_challenges_new_reply_key() {
	return bin2hex( random_bytes( 16 ) );
}

/**
 * Clean up a reply's text: plain text, line breaks kept as "\n", trimmed.
 *
 * @param mixed $body Raw text (already unslashed).
 * @return string
 */
function jlife_challenges_clean_reply_body( $body ) {
	$body = is_scalar( $body ) ? str_replace( array( "\r\n", "\r" ), "\n", (string) $body ) : '';
	return trim( sanitize_textarea_field( $body ) );
}

/**
 * Post a reply under a post. Idempotent per form key: the same key returns the
 * reply it already made. The insert reads the post in the same statement, so it
 * lands only while the post is `shared` AND still the incarnation the person saw.
 *
 * @param int    $user_id     Writer.
 * @param int    $share_id    Post.
 * @param int    $incarnation The post's incarnation as shown to the writer.
 * @param string $body        Reply text (unslashed).
 * @param mixed  $key         The form's key (jlife_challenges_new_reply_key()).
 * @return int|WP_Error Reply ID, or jlife_denied (uniform), jlife_campaign_closed,
 *                      jlife_reply_empty, jlife_reply_too_long, jlife_reply_rate or jlife_reply_stale.
 */
function jlife_challenges_post_reply( $user_id, $share_id, $incarnation, $body, $key ) {
	$user_id = (int) $user_id;
	$key     = is_string( $key ) ? strtolower( $key ) : '';
	if ( $user_id < 1 || 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $key ) ) {
		return jlife_challenges_denied();
	}
	$share = jlife_challenges_find_share( (int) $share_id );
	if ( ! $share || 'shared' !== $share['status'] ) {
		return jlife_challenges_denied();
	}
	$group = jlife_challenges_get_group( (int) $share['group_id'] );
	if ( ! jlife_challenges_replies_enabled() || ! $group || ! jlife_challenges_can_read_feed( $user_id, (int) $group['id'] ) ) {
		return jlife_challenges_denied();
	}
	if ( ! jlife_challenges_campaign_accepts_writes( (int) $group['campaign_id'] ) ) {
		return jlife_challenges_campaign_closed_error();
	}
	if ( ! jlife_challenges_can_reply_in_group( $user_id, $group ) ) {
		return jlife_challenges_denied();
	}

	global $wpdb;
	$t = jlife_challenges_table( 'share_replies' );
	$s = jlife_challenges_table( 'group_shares' );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables; names from $wpdb->prefix.
	$done = $wpdb->get_row( $wpdb->prepare( "SELECT id, share_id FROM {$t} WHERE user_id = %d AND client_key = %s", $user_id, $key ), ARRAY_A );
	if ( $done ) {
		// The same form again (a double tap or a retry): the reply it made, never a second one.
		return (int) $done['share_id'] === (int) $share_id ? (int) $done['id'] : jlife_challenges_denied();
	}
	$body = jlife_challenges_clean_reply_body( $body );
	if ( '' === $body ) {
		return new WP_Error( 'jlife_reply_empty', __( 'Write something before posting your reply.', 'jlife-challenges' ) );
	}
	// Counted as typed: sanitizing turns a lone "<" into "&lt;", which must not eat the limit.
	if ( mb_strlen( wp_specialchars_decode( $body, ENT_QUOTES ) ) > JLIFE_CHALLENGES_REPLY_MAX_CHARS ) {
		/* translators: %d: most characters a reply may have. */
		return new WP_Error( 'jlife_reply_too_long', sprintf( __( 'A reply can be up to %d characters.', 'jlife-challenges' ), JLIFE_CHALLENGES_REPLY_MAX_CHARS ) );
	}
	$now    = jlife_challenges_now_mysql();
	$since  = jlife_challenges_now()->setTimezone( new DateTimeZone( 'UTC' ) )->modify( '-1 hour' )->format( 'Y-m-d H:i:s' );
	$recent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE user_id = %d AND created > %s", $user_id, $since ) ); // Deleted replies stay as rows without text, so deleting never frees a slot.
	if ( $recent >= JLIFE_CHALLENGES_REPLY_RATE_PER_HOUR ) {
		return new WP_Error( 'jlife_reply_rate', __( 'You have posted many replies in the last hour. Please wait a little before posting another.', 'jlife-challenges' ) );
	}
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$t} (share_id, incarnation, user_id, group_id, campaign_id, body, client_key, status, hidden_reason, created)
			SELECT id, incarnation, %d, group_id, campaign_id, %s, %s, 'visible', '', %s FROM {$s} WHERE id = %d AND status = 'shared' AND incarnation = %d
			ON DUPLICATE KEY UPDATE {$t}.id = {$t}.id",
			$user_id,
			$body,
			$key,
			$now,
			(int) $share_id,
			(int) $incarnation
		)
	);
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, share_id FROM {$t} WHERE user_id = %d AND client_key = %s", $user_id, $key ), ARRAY_A );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( ! $row ) {
		return new WP_Error( 'jlife_reply_stale', __( 'That post was changed or removed, so your reply was not posted. Please look again.', 'jlife-challenges' ) );
	}
	return (int) $row['share_id'] === (int) $share_id ? (int) $row['id'] : jlife_challenges_denied();
}

/**
 * Delete one's own reply. The text is gone for good; the row stays as a
 * tombstone (status `deleted`, empty body) so its form key stays used (a replayed
 * form cannot post it again) and it still counts toward the hourly limit. Always
 * allowed for the author (also in a closed campaign or after leaving the group);
 * denied for anyone else. Deleting an already deleted reply is a no-op.
 *
 * @param int $user_id  Author of the reply.
 * @param int $reply_id Reply.
 * @return true|WP_Error
 */
function jlife_challenges_delete_reply( $user_id, $reply_id ) {
	global $wpdb;
	$t   = jlife_challenges_table( 'share_replies' );
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, user_id, group_id, campaign_id, status FROM ' . $t . ' WHERE id = %d', (int) $reply_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	if ( ! $row || (int) $user_id < 1 || (int) $row['user_id'] !== (int) $user_id ) {
		return jlife_challenges_denied();
	}
	if ( 'deleted' === $row['status'] ) {
		return true;
	}
	$wpdb->update(
		$t,
		array(
			'status'        => 'deleted',
			'body'          => '',
			'hidden_reason' => '',
		),
		array( 'id' => (int) $reply_id ),
		array( '%s', '%s', '%s' ),
		array( '%d' )
	);
	jlife_challenges_audit( (int) $user_id, 'reply_deleted', 'share_reply', (int) $reply_id, (int) $row['campaign_id'], array( 'group_id' => (int) $row['group_id'] ) );
	return true;
}

/**
 * Replies for a batch of posts the viewer is already allowed to read (one query,
 * never one per card), oldest first. Only visible replies of the post's current
 * incarnation, on a `shared` post, are returned, plus the viewer's own replies an
 * organizer hid (with the reason), which only their author sees.
 *
 * @param int   $viewer_user_id Viewer.
 * @param int[] $share_ids      Posts from jlife_challenges_group_feed() (already gated).
 * @return array<int,array[]> By share ID: rows of { id, author, body, created, mine, hidden, reason }.
 */
function jlife_challenges_share_replies( $viewer_user_id, $share_ids ) {
	$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $share_ids ) ) ) );
	$out = array_fill_keys( $ids, array() );
	if ( ! $ids || ! jlife_challenges_replies_enabled() ) {
		return $out;
	}
	global $wpdb;
	$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$sql   = 'SELECT r.id, r.share_id, r.user_id, r.body, r.created, r.status, r.hidden_reason FROM ' . jlife_challenges_table( 'share_replies' ) . ' r JOIN ' . jlife_challenges_table( 'group_shares' ) . ' s ON s.id = r.share_id AND s.incarnation = r.incarnation WHERE r.share_id IN (' . $marks . ") AND s.status = 'shared' AND ( r.status = 'visible' OR ( r.status = 'hidden' AND r.user_id = %d ) ) ORDER BY r.created ASC, r.id ASC";
	$rows  = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $ids, array( (int) $viewer_user_id ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from $wpdb->prefix; one %d per ID, then the viewer.
	cache_users( array_values( array_unique( array_map( 'intval', array_column( $rows, 'user_id' ) ) ) ) ); // One query for every name below.
	foreach ( $rows as $r ) {
		$out[ (int) $r['share_id'] ][] = array(
			'id'      => (int) $r['id'],
			'author'  => jlife_challenges_feed_name( (int) $r['user_id'] ),
			'body'    => (string) $r['body'],
			'created' => (string) $r['created'],
			'mine'    => (int) $r['user_id'] === (int) $viewer_user_id,
			'hidden'  => 'hidden' === $r['status'],
			'reason'  => 'hidden' === $r['status'] ? (string) $r['hidden_reason'] : '',
		);
	}
	return $out;
}

/**
 * Delete the replies on one post up to the posting being removed: called when its
 * author removes it or withdraws a scheduled one, so a later re-share starts
 * fresh (owner decision 1). Replies to a newer posting are left alone.
 *
 * @param int $share_id    Post.
 * @param int $incarnation The posting being removed (its incarnation before the removal).
 * @return int Rows deleted.
 */
function jlife_challenges_delete_share_replies( $share_id, $incarnation ) {
	global $wpdb;
	return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . jlife_challenges_table( 'share_replies' ) . ' WHERE share_id = %d AND incarnation <= %d', (int) $share_id, (int) $incarnation ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
}

/**
 * Delete what an account deletion (D15) must remove: the person's own replies,
 * and every reply under posts they shared.
 *
 * @param int $user_id Deleted user.
 */
function jlife_challenges_purge_user_replies( $user_id ) {
	global $wpdb;
	$t = jlife_challenges_table( 'share_replies' );
	$s = jlife_challenges_table( 'group_shares' );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables; names from $wpdb->prefix.
	$wpdb->query( $wpdb->prepare( "DELETE r FROM {$t} r JOIN {$s} s ON s.id = r.share_id WHERE s.user_id = %d", (int) $user_id ) );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->delete( $t, array( 'user_id' => (int) $user_id ), array( '%d' ) );
	// A failed reply's typed text waits up to 15 minutes (jlife_challenges_reply_draft_key()); it goes with the account too.
	$like = $wpdb->esc_like( 'jlife_reply_draft_' . (int) $user_id . '_' ) . '%';
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", '_transient_' . $like, '_transient_timeout_' . $like ) );
}

/**
 * The groups in a campaign where this person still has replies but is no longer
 * an active member. Group names only: never the posts, the replies, other people
 * or counts (owner decision 4).
 *
 * @param int $user_id     Person.
 * @param int $campaign_id Campaign.
 * @return array[] Rows of { group_id, group_name }.
 */
function jlife_challenges_left_group_replies( $user_id, $campaign_id ) {
	global $wpdb;
	$ids    = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT group_id FROM ' . jlife_challenges_table( 'share_replies' ) . " WHERE user_id = %d AND campaign_id = %d AND status <> 'deleted' ORDER BY group_id", (int) $user_id, (int) $campaign_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	$active = array_map( 'intval', array_column( jlife_challenges_active_memberships( (int) $campaign_id, (int) $user_id ), 'group_id' ) );
	$out    = array();
	foreach ( $ids as $gid ) {
		if ( in_array( $gid, $active, true ) ) {
			continue;
		}
		$group = jlife_challenges_get_group( $gid );
		$out[] = array(
			'group_id'   => $gid,
			'group_name' => $group ? (string) $group['name'] : '',
		);
	}
	return $out;
}

/**
 * Delete all of one's own replies in a group one is no longer an active member
 * of. Gives no access to the group; denied for a group one is still in (each
 * reply's Delete button is the way there) or has none in. Allowed in a closed
 * campaign too.
 *
 * @param int $user_id     Person.
 * @param int $campaign_id Campaign.
 * @param int $group_id    Group they left.
 * @return int|WP_Error Rows removed.
 */
function jlife_challenges_withdraw_left_group_replies( $user_id, $campaign_id, $group_id ) {
	$allowed = array_map( 'intval', array_column( jlife_challenges_left_group_replies( $user_id, $campaign_id ), 'group_id' ) );
	if ( ! in_array( (int) $group_id, $allowed, true ) ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	// Tombstones, as for one reply: the text is gone, the rows keep their keys.
	$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'share_replies' ) . " SET status = 'deleted', body = '', hidden_reason = '' WHERE user_id = %d AND group_id = %d AND campaign_id = %d AND status <> 'deleted'", (int) $user_id, (int) $group_id, (int) $campaign_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	jlife_challenges_audit( (int) $user_id, 'replies_withdrawn', 'group', (int) $group_id, (int) $campaign_id, array( 'count' => $n ) );
	return $n;
}

/**
 * Handle a reply or a reply deletion on /group (POST, nonce, then redirect back
 * to the post with its replies open, so a refresh never re-posts). The post
 * button's value is `<share_id>-<incarnation>`.
 *
 * @param int $user_id Viewer.
 */
function jlife_challenges_handle_reply_post( $user_id ) {
	if ( ! isset( $_POST['jl_reply_share'] ) && ! isset( $_POST['jl_reply_delete'] ) ) {
		return;
	}
	check_admin_referer( 'jlife_reply', '_jlife_reply' );
	$back = home_url( '/group/' );
	if ( isset( $_POST['jl_reply_delete'] ) ) {
		$reply_id = absint( wp_unslash( $_POST['jl_reply_delete'] ) );
		$share_id = absint( wp_unslash( $_POST['jl_reply_post'] ?? 0 ) );
		$r        = jlife_challenges_delete_reply( $user_id, $reply_id );
		$code     = is_wp_error( $r ) ? 'no' : '';
	} else {
		$m        = array();
		$value    = sanitize_key( wp_unslash( $_POST['jl_reply_share'] ) );
		$share_id = 1 === preg_match( '/^(\d+)-(\d+)$/', $value, $m ) ? (int) $m[1] : 0;
		$key      = isset( $_POST['jl_reply_key'] ) ? sanitize_key( wp_unslash( $_POST['jl_reply_key'] ) ) : '';
		$body     = isset( $_POST['jl_reply_body'] ) ? wp_unslash( $_POST['jl_reply_body'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned by jlife_challenges_clean_reply_body() in post_reply().
		$r        = $share_id > 0 ? jlife_challenges_post_reply( $user_id, $share_id, (int) $m[2], $body, $key ) : jlife_challenges_denied();
		$codes    = array(
			'jlife_reply_stale'    => 'stale',
			'jlife_reply_empty'    => 'empty',
			'jlife_reply_too_long' => 'long',
			'jlife_reply_rate'     => 'rate',
		);
		$code     = is_wp_error( $r ) ? ( $codes[ $r->get_error_code() ] ?? 'no' ) : '';
		if ( in_array( $code, array( 'stale', 'long', 'rate' ), true ) && $share_id > 0 ) {
			// Keep what they typed for the page they land on, briefly and only for them.
			set_transient( jlife_challenges_reply_draft_key( $user_id, $share_id ), mb_substr( (string) $body, 0, 4 * JLIFE_CHALLENGES_REPLY_MAX_CHARS ), 15 * MINUTE_IN_SECONDS );
		}
	}
	$share = $share_id > 0 ? jlife_challenges_find_share( $share_id ) : null;
	if ( $share && jlife_challenges_can_read_feed( $user_id, (int) $share['group_id'] ) ) {
		$back = add_query_arg(
			array(
				'g'     => (int) $share['group_id'],
				'reply' => $share_id,
			),
			$back
		);
		$back = '' !== $code ? add_query_arg( 'rep', $code, $back ) : $back . '#jl-post-' . $share_id;
	} elseif ( '' !== $code ) {
		$back = add_query_arg( 'rep', $code, $back );
	}
	wp_safe_redirect( $back );
	exit;
}

/**
 * Where a reply that did not land is kept for its writer: one per person and
 * post, for 15 minutes, read once when /group shows that post again.
 *
 * @param int $user_id  Writer.
 * @param int $share_id Post.
 * @return string Transient name.
 */
function jlife_challenges_reply_draft_key( $user_id, $share_id ) {
	return 'jlife_reply_draft_' . (int) $user_id . '_' . (int) $share_id;
}

/**
 * Take back (and forget) the text of a reply that did not land.
 *
 * @param int $user_id  Writer.
 * @param int $share_id Post.
 * @return string '' when there is none.
 */
function jlife_challenges_take_reply_draft( $user_id, $share_id ) {
	$name  = jlife_challenges_reply_draft_key( $user_id, $share_id );
	$draft = get_transient( $name );
	delete_transient( $name );
	return is_string( $draft ) ? $draft : '';
}

/**
 * The message on /group after a reply that did not land.
 *
 * @param string $flag `stale`, `empty`, `long`, `rate`, `no` or '' (the `rep` query flag).
 * @return string Plain text ('' = nothing to say).
 */
function jlife_challenges_reply_notice( $flag ) {
	switch ( $flag ) {
		case 'stale':
			return __( 'That post was changed or removed, so your reply was not posted. Please look again.', 'jlife-challenges' );
		case 'empty':
			return __( 'Write something before posting your reply.', 'jlife-challenges' );
		case 'long':
			/* translators: %d: most characters a reply may have. */
			return sprintf( __( 'A reply can be up to %d characters.', 'jlife-challenges' ), JLIFE_CHALLENGES_REPLY_MAX_CHARS );
		case 'rate':
			return __( 'You have posted many replies in the last hour. Please wait a little before posting another.', 'jlife-challenges' );
		case 'no':
			return jlife_challenges_denied()->get_error_message();
	}
	return '';
}

/**
 * Handle "Remove my replies" for a group one left, on /share.
 *
 * @param int $user_id Person.
 */
function jlife_challenges_handle_left_reply_post( $user_id ) {
	if ( ! isset( $_POST['jl_unreply_group'] ) ) {
		return;
	}
	check_admin_referer( 'jlife_unreply_old', '_jlife_unreply' );
	$group_id = absint( wp_unslash( $_POST['jl_unreply_group'] ) );
	$group    = jlife_challenges_get_group( $group_id );
	$r        = $group ? jlife_challenges_withdraw_left_group_replies( $user_id, (int) $group['campaign_id'], $group_id ) : jlife_challenges_denied();
	wp_safe_redirect( add_query_arg( 'unreplied', is_wp_error( $r ) ? 'no' : 'ok', home_url( '/share/' ) ) );
	exit;
}

/**
 * A stored UTC time as labeled campaign time ("December 5, 2026 at 4:56 PM PST"),
 * plain text (#340). Never the WordPress site timezone, which is UTC on some sites
 * and was shown without saying so.
 *
 * @param mixed  $utc      MySQL DATETIME in UTC.
 * @param string $timezone The campaign's IANA timezone ('' = UTC).
 * @return string '' for an empty or unreadable time.
 */
function jlife_challenges_feed_time( $utc, $timezone ) {
	$moment = jlife_challenges_stored_moment( $utc );
	return $moment ? jlife_challenges_feed_moment_label( $moment, $timezone ) : '';
}

/**
 * The same time for a participant page: a <time> element that assets/local-time.js
 * rewrites in the reader's own timezone. Labeled campaign time without the script.
 *
 * @param mixed  $utc      MySQL DATETIME in UTC.
 * @param string $timezone The campaign's IANA timezone ('' = UTC).
 * @return string Escaped HTML, '' for an empty or unreadable time.
 */
function jlife_challenges_feed_time_html( $utc, $timezone ) {
	$moment = jlife_challenges_stored_moment( $utc );
	return $moment ? '<time class="jl-time" datetime="' . esc_attr( $moment->format( 'Y-m-d\TH:i:s\Z' ) ) . '">' . esc_html( jlife_challenges_feed_moment_label( $moment, $timezone ) ) . '</time>' : '';
}

/**
 * Display a UTC moment in the campaign timezone, or in UTC if it is unavailable.
 *
 * @param DateTimeImmutable $moment   The stored UTC moment.
 * @param string            $timezone Campaign timezone.
 * @return string
 */
function jlife_challenges_feed_moment_label( DateTimeImmutable $moment, $timezone ) {
	if ( '' !== $timezone ) {
		try {
			$moment = $moment->setTimezone( new DateTimeZone( $timezone ) );
		} catch ( Exception $e ) {
			// Older or unavailable campaign metadata must not hide the timestamp.
			$moment = $moment->setTimezone( new DateTimeZone( 'UTC' ) );
		}
	}
	return jlife_challenges_moment_label( $moment );
}

/**
 * A stored MySQL DATETIME (UTC) as a moment.
 *
 * @param mixed $utc MySQL DATETIME in UTC.
 * @return DateTimeImmutable|null Null for an empty, zero or unreadable value.
 */
function jlife_challenges_stored_moment( $utc ) {
	if ( ! is_string( $utc ) || ! preg_match( '/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $utc ) ) {
		return null;
	}
	$moment = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $utc, new DateTimeZone( 'UTC' ) );
	return $moment && $moment->format( 'Y-m-d H:i:s' ) === $utc ? $moment : null;
}

/**
 * The replies under one post: a compact count that opens to the replies (oldest
 * first), each reply's Delete button for its author, and the reply form for a
 * member who may write. Native details/summary, so it works without JavaScript
 * and for screen readers.
 *
 * @param array $p Feed row with `replies` (see jlife_challenges_group_view()).
 * @return string Escaped HTML ('' when the feature is off for this card).
 */
function jlife_challenges_replies_html( $p ) {
	if ( empty( $p['replies'] ) ) {
		return '';
	}
	$r     = $p['replies'];
	$items = (array) ( $r['items'] ?? array() );
	$count = count( array_filter( $items, static fn( $it ) => empty( $it['hidden'] ) ) ); // What the group sees.
	if ( ! $items && empty( $r['can'] ) ) {
		return '';
	}
	/* translators: %d: number of replies under a post. */
	$label = $count > 0 ? sprintf( _n( '%d reply', '%d replies', $count, 'jlife-challenges' ), $count ) : __( 'Reply', 'jlife-challenges' );
	$nonce = wp_nonce_field( 'jlife_reply', '_jlife_reply', true, false );
	$url   = esc_url( home_url( '/group/' ) );
	$out   = '<details class="jl-replies"' . ( ! empty( $r['open'] ) ? ' open' : '' ) . '><summary>' . esc_html( $label ) . '</summary>';
	if ( $items ) {
		$out .= '<ol class="jl-reply-list">';
		foreach ( $items as $it ) {
			$out .= '<li id="jl-reply-' . (int) $it['id'] . '" class="jl-reply' . ( $it['mine'] ? ' jl-mine' : '' ) . '"><p class="jl-post-meta"><strong>' . esc_html( (string) $it['author'] ) . '</strong> · ' . jlife_challenges_feed_time_html( (string) $it['created'], (string) ( $p['timezone'] ?? '' ) ) . '</p>'
				. '<p class="jl-excerpt">' . jlife_challenges_linkify_text( (string) $it['body'] ) . '</p>';
			if ( ! empty( $it['hidden'] ) ) {
				/* translators: %s: the organizer's reason. */
				$out .= '<p class="jl-err">' . esc_html( sprintf( __( 'An organizer hid your reply from the group: %s', 'jlife-challenges' ), (string) $it['reason'] ) ) . '</p>';
			}
			if ( $it['mine'] ) {
				$out .= '<form method="post" action="' . $url . '" class="jl-inline">' . $nonce
					. '<input type="hidden" name="jl_reply_post" value="' . (int) $p['id'] . '">'
					. '<button type="submit" name="jl_reply_delete" value="' . (int) $it['id'] . '" class="jl-button jl-reply-delete">' . esc_html__( 'Delete my reply', 'jlife-challenges' ) . '</button></form>';
			} elseif ( empty( $p['closed'] ) ) {
				$out .= jlife_challenges_report_html( 'reply', (int) $it['id'], (int) $p['incarnation'], '' );
			}
			$out .= '</li>';
		}
		$out .= '</ol>';
	}
	if ( ! empty( $r['can'] ) ) {
		$field = 'jl-reply-body-' . (int) $p['id'];
		$out  .= '<form method="post" action="' . $url . '" class="jl-reply-form">' . $nonce
			. '<input type="hidden" name="jl_reply_key" value="' . esc_attr( jlife_challenges_new_reply_key() ) . '">'
			. '<label for="' . esc_attr( $field ) . '">' . esc_html__( 'Your reply', 'jlife-challenges' ) . '</label>'
			. '<textarea id="' . esc_attr( $field ) . '" name="jl_reply_body" rows="3" maxlength="' . (int) JLIFE_CHALLENGES_REPLY_MAX_CHARS . '" required>' . esc_textarea( (string) ( $r['draft'] ?? '' ) ) . '</textarea>'
			. '<p class="jl-hint">' . esc_html__( 'Only members of this group see replies.', 'jlife-challenges' ) . '</p>'
			. '<button type="submit" name="jl_reply_share" value="' . esc_attr( (int) $p['id'] . '-' . (int) $p['incarnation'] ) . '" class="jl-button">' . esc_html__( 'Post reply', 'jlife-challenges' ) . '</button></form>';
	}
	return $out . '</details>';
}

/**
 * "Your replies in groups you left" on /share: group names only, each with a
 * button that deletes the person's replies there. Nothing from the group is shown.
 *
 * @param int $user_id Person.
 * @return string Escaped HTML ('' when there is nothing to delete).
 */
function jlife_challenges_left_reply_section( $user_id ) {
	$pc = jlife_challenges_participant_campaign( $user_id );
	if ( ! $pc ) {
		return '';
	}
	$rows = jlife_challenges_left_group_replies( $user_id, (int) $pc['campaign']['id'] );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag after a redirect.
	$done = isset( $_GET['unreplied'] ) ? sanitize_key( wp_unslash( $_GET['unreplied'] ) ) : '';
	$flag = 'ok' === $done ? '<p class="jl-ok" role="status">' . esc_html__( 'Your replies in that group were deleted.', 'jlife-challenges' ) . '</p>' : '';
	if ( 'no' === $done ) {
		$flag = '<p class="jl-err" role="alert">' . esc_html( jlife_challenges_denied()->get_error_message() ) . '</p>';
	}
	if ( ! $rows ) {
		return '' === $flag ? '' : '<section class="jl-left-replies">' . $flag . '</section>';
	}
	$out = '<section class="jl-left-replies"><h2>' . esc_html__( 'Your replies in groups you left', 'jlife-challenges' ) . '</h2>' . $flag
		. '<p>' . esc_html__( 'Members of those groups can still read your replies. You can delete them.', 'jlife-challenges' ) . '</p>'
		. '<form method="post">' . wp_nonce_field( 'jlife_unreply_old', '_jlife_unreply', true, false ) . '<ul class="jl-passages">';
	foreach ( $rows as $r ) {
		$out .= '<li>' . esc_html( '' !== $r['group_name'] ? $r['group_name'] : __( 'A group', 'jlife-challenges' ) )
			. ' <button type="submit" name="jl_unreply_group" value="' . esc_attr( (string) $r['group_id'] ) . '" class="jl-button">' . esc_html__( 'Delete my replies', 'jlife-challenges' ) . '</button></li>';
	}
	return $out . '</ul></form></section>';
}
