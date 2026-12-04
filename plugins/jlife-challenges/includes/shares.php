<?php
/**
 * Group shares (docs/challenges-engine-design.md §2, §4; D6, D17, D18, D19).
 *
 * A share is a deliberate, author-chosen SNAPSHOT of the whole entry (one text,
 * #98), posted to ONE group the author is in (a person may be in up to 3, #112,
 * and chooses per group; there is no "share with all"). Editing the private
 * entry never changes it on its own; sharing again to that group (its box on a
 * save, or /share) replaces it. A share to group A is never visible in group B.
 * Shares never affect points, and a solo reader (no group) has nothing to share
 * to.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer; every query goes through the gate; WordPress has no API for them.

/**
 * Read a share row (no gate; internal).
 *
 * @param int $share_id Share ID.
 * @return array|null
 */
function jlife_challenges_find_share( $share_id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'group_shares' ) . ' WHERE id = %d', (int) $share_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	return $row ? $row : null;
}

/**
 * Share the whole of one's own campaign entry with ONE of one's groups.
 * Repeating it updates that group's one post (idempotent: UNIQUE entry + group).
 * The snapshot is the text as last saved. Needs some text; the entry doesn't
 * have to have earned its point, since sharing never depends on scoring.
 *
 * The group must be one the author is an active member of, in the entry's
 * campaign: a guessed ID, another campaign's group, a group they left and a solo
 * reader's attempt are all denied the same way.
 *
 * @param int $user_id  Author.
 * @param int $entry_id Entry.
 * @param int $group_id Group to post to.
 * @return int|WP_Error Share ID.
 */
function jlife_challenges_share( $user_id, $entry_id, $group_id ) {
	$entry = jlife_challenges_get_entry( $user_id, $entry_id );
	if ( is_wp_error( $entry ) || (int) $entry['campaign_id'] < 1 ) {
		return jlife_challenges_denied();
	}
	$enrollment = jlife_challenges_active_enrollment( (int) $entry['campaign_id'], $user_id );
	$group      = jlife_challenges_get_group( $group_id );
	if ( ! $enrollment || ! $group || (int) $group['campaign_id'] !== (int) $entry['campaign_id'] || ! jlife_challenges_is_group_member( $user_id, $group_id ) ) {
		return jlife_challenges_denied();
	}
	if ( ! jlife_challenges_campaign_accepts_writes( (int) $entry['campaign_id'] ) ) {
		return jlife_challenges_campaign_closed_error();
	}
	if ( jlife_challenges_needs_guardian_consent( $enrollment ) ) {
		return new WP_Error( 'jlife_guardian_consent_required', __( 'Sharing with your group starts once a parent or guardian has agreed.', 'jlife-challenges' ) );
	}
	$campaign = jlife_challenges_get_campaign( (int) $entry['campaign_id'] );
	// A photo of a handwritten page is shared along with any text, as a frozen copy (#244); a photo alone is enough to share.
	$has_photo = $campaign && jlife_challenges_campaign_accepts_photos( $campaign ) && jlife_challenges_entry_has_photo( (int) $entry_id );
	if ( '' === trim( (string) $entry['body'] ) && ! $has_photo ) {
		return new WP_Error( 'jlife_share_empty', __( 'There is nothing to share yet.', 'jlife-challenges' ) );
	}
	$group_id = (int) $group_id;
	$index    = $campaign ? jlife_challenges_day_index( $campaign, (string) $entry['day_key'] ) : 0;
	$ahead    = $index >= 1 && ! jlife_challenges_day_is_open( $campaign, $index );
	if ( $ahead && ! jlife_challenges_can_schedule_share( $user_id, $campaign, $group_id ) ) {
		// Before the day opens only the person who started THIS group may schedule for it (#209); membership alone is not enough.
		return new WP_Error( 'jlife_schedule_starter_only', __( 'Only the person who started this group can schedule a share for it before the reading day.', 'jlife-challenges' ) );
	}
	if ( ! $ahead ) {
		// A share scheduled earlier for a day that has now opened is released first, so this update is the one normal post.
		jlife_challenges_release_due_shares( $group_id );
	}
	$existing = jlife_challenges_current_share( $user_id, (int) $entry_id, $group_id );
	if ( $existing && 'hidden' === $existing['status'] ) {
		return new WP_Error( 'jlife_share_hidden', __( 'An organizer hid your post for this day, so it was not posted again.', 'jlife-challenges' ) );
	}

	// What the group sees: the text and which photo. An unchanged re-post is not an edit (#298).
	$photo = $has_photo ? jlife_challenges_entry_photo( (int) $entry_id ) : null;
	$hash  = sha1( (string) $entry['body'] . "\0" . ( $photo ? (string) $photo['file'] : '' ) );
	// Starter guidance (#333): recorded from the authoritative membership role at the time of this share, for THIS group only. Like `advance` it stays set while the post lives, so a later role loss never retracts a released post, and a post made as an ordinary member is never promoted by a role change alone (only the author's own later share, made while they are the starter, counts).
	$starter = jlife_challenges_is_group_starter( $user_id, $group_id ) ? 1 : 0;

	global $wpdb;
	$now = current_time( 'mysql', true );
	$t   = jlife_challenges_table( 'group_shares' );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name from $wpdb->prefix; UNIQUE (entry_id, group_id) makes this an upsert.
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$t} (entry_id, user_id, group_id, campaign_id, day_key, body, status, advance, starter, hidden_reason, content_hash, created, updated)
			VALUES (%d, %d, %d, %d, %s, %s, %s, %d, %d, '', %s, %s, %s)
			ON DUPLICATE KEY UPDATE edited = IF(status = 'removed', NULL, IF(status = 'shared' AND IF(content_hash = '', NOT (body <=> VALUES(body)), content_hash <> VALUES(content_hash)), VALUES(updated), edited)), content_hash = IF(status = 'hidden', content_hash, VALUES(content_hash)), incarnation = IF(status = 'removed', incarnation + 1, incarnation), body = IF(status = 'hidden', body, VALUES(body)), advance = IF(status = 'hidden', advance, IF(VALUES(advance) = 1, 1, IF(status IN ('scheduled', 'shared'), advance, 0))), starter = IF(status = 'hidden', starter, IF(VALUES(starter) = 1, 1, IF(status IN ('scheduled', 'shared'), starter, 0))), status = IF(status = 'hidden', 'hidden', VALUES(status)), updated = VALUES(updated)",
			(int) $entry_id,
			(int) $user_id,
			$group_id,
			(int) $entry['campaign_id'],
			(string) $entry['day_key'],
			(string) $entry['body'],
			$ahead ? 'scheduled' : 'shared',
			$ahead ? 1 : 0,
			$starter,
			$hash,
			$now,
			$now
		)
	);
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, incarnation FROM {$t} WHERE entry_id = %d AND group_id = %d", (int) $entry_id, $group_id ), ARRAY_A );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$id = $row ? (int) $row['id'] : 0;
	if ( $id > 0 ) {
		jlife_challenges_photo_sync_share( $id, $entry, $has_photo ); // The copy is made now and never changes by itself.
		if ( (int) $row['incarnation'] > 1 ) {
			// Anything still attached to an earlier posting (a reply or tap that raced the removal) goes now: a re-share starts fresh (#298).
			jlife_challenges_delete_share_encouragements( $id, (int) $row['incarnation'] - 1 );
			jlife_challenges_delete_share_replies( $id, (int) $row['incarnation'] - 1 );
		}
	}
	return $id > 0 ? $id : new WP_Error( 'jlife_db', 'Could not share.' );
}

/**
 * Share one entry with each of the named groups, independently: one group's
 * refusal (hidden there, not a member, guardian wait) never stops another.
 *
 * @param int   $user_id   Author.
 * @param int   $entry_id  Entry.
 * @param int[] $group_ids Groups to post to (duplicates and non-positive IDs are dropped).
 * @return array<int,int|WP_Error> Share ID or error, by group ID.
 */
function jlife_challenges_share_to_groups( $user_id, $entry_id, $group_ids ) {
	$out = array();
	foreach ( jlife_challenges_clean_group_ids( $group_ids ) as $group_id ) {
		$out[ $group_id ] = jlife_challenges_share( $user_id, $entry_id, $group_id );
	}
	return $out;
}

/**
 * Normalize a list of requested group IDs: positive, unique integers, at most
 * twice the highest group limit an organizer can set (anything beyond could
 * only be guesses). The ceiling, not the current setting: someone still in
 * more groups than a lowered limit must keep sharing to all of them (#284).
 *
 * @param mixed $group_ids Requested IDs (anything but an array means none).
 * @return int[]
 */
function jlife_challenges_clean_group_ids( $group_ids ) {
	if ( ! is_array( $group_ids ) ) {
		return array();
	}
	$ids = array();
	foreach ( $group_ids as $id ) {
		$id = is_scalar( $id ) ? (int) $id : 0;
		if ( $id > 0 ) {
			$ids[ $id ] = $id;
		}
	}
	return array_slice( array_values( $ids ), 0, JLIFE_CHALLENGES_GROUP_LIMIT_CEILING * 2 );
}

/**
 * Save an entry and post it to each group whose box is ticked. The save (and any
 * point) never depends on the shares: if one fails the result says so and the
 * save stands. No ticked group = no post (there is no "share with all": a bare
 * `true` from the old single box means nothing), and a failed save posts nothing.
 *
 * @param int         $user_id     Author.
 * @param int         $campaign_id Campaign.
 * @param string|null $day_key     Day (null = today).
 * @param string      $text        Entry text.
 * @param int[]       $group_ids   Groups whose box was ticked.
 * @return array|WP_Error jlife_challenges_submit()'s result plus
 *                        share: { requested: int[], status: none|shared|partial|failed,
 *                        results: { group_id: { status: shared|failed, code, message, share_id } } }.
 */
function jlife_challenges_save_and_share( $user_id, $campaign_id, $day_key, $text, $group_ids = array() ) {
	$result = jlife_challenges_submit( $user_id, $campaign_id, $day_key, $text );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$requested       = jlife_challenges_clean_group_ids( $group_ids );
	$result['share'] = array(
		'requested' => $requested,
		'status'    => 'none',
		'results'   => array(),
	);
	if ( ! $requested ) {
		return $result;
	}
	$shared = 0;
	foreach ( jlife_challenges_share_to_groups( $user_id, (int) $result['entry_id'], $requested ) as $group_id => $id ) {
		if ( is_wp_error( $id ) ) {
			$result['share']['results'][ $group_id ] = array(
				'status'   => 'failed',
				'code'     => $id->get_error_code(),
				'message'  => $id->get_error_message(),
				'share_id' => 0,
			);
		} else {
			++$shared;
			$result['share']['results'][ $group_id ] = array(
				'status'   => 'shared',
				'code'     => '',
				'message'  => '',
				'share_id' => $id,
			);
		}
	}
	$result['share']['status'] = count( $requested ) === $shared ? 'shared' : ( $shared > 0 ? 'partial' : 'failed' );
	return $result;
}

/**
 * Remove one's own share (the text is cleared; points are untouched). Allowed
 * in a closed campaign too: removing only reduces what others can see (owner
 * decision 2026-11-20, docs/challenges-engine-design.md §3c). Removing a share
 * that is already gone is a no-op (true, no second audit row); a failed
 * database write is an error and is not audited.
 *
 * @param int $user_id  Author.
 * @param int $share_id Share.
 * @return true|WP_Error `jlife_denied`, or `jlife_unshare_failed` when the write failed.
 */
function jlife_challenges_unshare( $user_id, $share_id ) {
	$share = jlife_challenges_find_share( $share_id );
	if ( ! $share || $user_id < 1 || (int) $share['user_id'] !== (int) $user_id ) {
		return jlife_challenges_denied();
	}
	// Already gone from the group (removed, or hidden with its text cleared):
	// nothing left to clear, so no second write and no second audit row.
	if ( 'removed' === $share['status'] || ( 'hidden' === $share['status'] && null === $share['body'] ) ) {
		return true;
	}
	global $wpdb;
	// An organizer-hidden post stays hidden (D17): the author's text is cleared,
	// but removing it must not let them post again by sidestepping the hide.
	$updated = $wpdb->update(
		jlife_challenges_table( 'group_shares' ),
		array(
			'status'  => 'hidden' === $share['status'] ? 'hidden' : 'removed',
			'body'    => null,
			'updated' => current_time( 'mysql', true ),
		),
		array( 'id' => (int) $share_id )
	);
	if ( false === $updated ) {
		// The snapshot may still be visible: never audit or report it as removed.
		return new WP_Error( 'jlife_unshare_failed', __( 'Your post could not be removed. Please try again.', 'jlife-challenges' ) );
	}
	jlife_challenges_delete_share_photo( (int) $share_id ); // The shared copy of a photo goes with the text (#244).
	jlife_challenges_delete_share_encouragements( (int) $share_id, (int) ( $share['incarnation'] ?? 1 ) ); // So does its encouragement: a re-share starts fresh (#298).
	jlife_challenges_delete_share_replies( (int) $share_id, (int) ( $share['incarnation'] ?? 1 ) ); // And its replies (#298 Slice 2).
	jlife_challenges_audit( $user_id, 'scheduled' === $share['status'] ? 'share_withdrawn' : 'share_removed', 'group_share', (int) $share_id, (int) $share['campaign_id'], array( 'group_id' => (int) $share['group_id'] ) );
	return true;
}

/**
 * Hide a reported share (D17). Organizers only; audited; the author is told.
 * Organizers cannot browse feeds, so this acts on a share ID from a report.
 *
 * With $expect (from a report, #298 §4o), only the reported posting and version
 * is hidden, checked in the same UPDATE: if the post was removed, re-shared or
 * edited since, nothing changes and jlife_report_changed comes back.
 *
 * @param int        $actor    Organizer.
 * @param int        $share_id Share.
 * @param string     $reason   Short reason (shown to the author).
 * @param array|null $expect   Optional { incarnation: int, version: '' or 'Y-m-d H:i:s' }.
 * @return true|WP_Error
 */
function jlife_challenges_hide_share( $actor, $share_id, $reason, $expect = null ) {
	$share = jlife_challenges_find_share( $share_id );
	if ( ! jlife_challenges_is_organizer( $actor ) || ! $share ) {
		return jlife_challenges_denied();
	}
	$reason = mb_substr( sanitize_text_field( (string) $reason ), 0, 200 );
	global $wpdb;
	if ( is_array( $expect ) ) {
		// Report version '' means never edited since shared (edited IS NULL).
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'group_shares' ) . " SET status = 'hidden', hidden_reason = %s, updated = %s WHERE id = %d AND status = 'shared' AND incarnation = %d AND IFNULL( edited, '' ) = %s", $reason, current_time( 'mysql', true ), (int) $share_id, (int) ( $expect['incarnation'] ?? 0 ), (string) ( $expect['version'] ?? '' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
		if ( 0 === $n ) {
			return new WP_Error( 'jlife_report_changed', __( 'This item has changed or been removed since it was reported, so it cannot be hidden through this report.', 'jlife-challenges' ) );
		}
	} else {
		$wpdb->update(
			jlife_challenges_table( 'group_shares' ),
			array(
				'status'        => 'hidden',
				'hidden_reason' => $reason,
				'updated'       => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $share_id )
		);
	}
	jlife_challenges_audit( $actor, 'share_hidden', 'group_share', (int) $share_id, (int) $share['campaign_id'], array( 'group_id' => (int) $share['group_id'] ) );
	$notices   = (array) get_user_meta( (int) $share['user_id'], 'jlife_challenges_notices', true );
	$notices[] = array(
		'type'     => 'share_hidden',
		'share_id' => (int) $share_id,
		'reason'   => $reason,
		'at'       => current_time( 'mysql', true ),
	);
	update_user_meta( (int) $share['user_id'], 'jlife_challenges_notices', array_values( array_filter( $notices ) ) );
	return true;
}

/**
 * First name only, for group feeds (#77 default).
 *
 * @param int $user_id User.
 * @return string
 */
function jlife_challenges_feed_name( $user_id ) {
	$u = get_userdata( (int) $user_id );
	if ( ! $u ) {
		return '';
	}
	$first = trim( (string) $u->first_name );
	if ( '' === $first ) {
		$parts = preg_split( '/\s+/', trim( (string) $u->display_name ) );
		$first = (string) ( $parts[0] ?? '' );
	}
	return $first;
}

/**
 * One group's feed: shared posts only, newest first. Only an active member of
 * THAT group may read it; the posts are the ones made to that group and nothing
 * made to any of the viewer's other groups.
 *
 * @param int $viewer_user_id Viewer.
 * @param int $group_id       Group.
 * @param int $limit          Max posts.
 * @return array|WP_Error rows of { id, author, author_id (server-only, never rendered), day_key, body, updated, mine, leader, photo_id (the frozen photo copy, 0 = none; opened only through /photo/<id>/) }
 */
function jlife_challenges_group_feed( $viewer_user_id, $group_id, $limit = 50 ) {
	if ( ! jlife_challenges_can_read_feed( $viewer_user_id, (int) $group_id ) ) {
		return jlife_challenges_denied();
	}
	// A share whose day has opened is released on this read (no browser session or cron needed); one still scheduled is never selected below.
	jlife_challenges_release_due_shares( (int) $group_id );
	global $wpdb;
	$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'group_shares' ) . " WHERE group_id = %d AND status = 'shared' ORDER BY day_key DESC, advance DESC, updated DESC LIMIT %d", (int) $group_id, max( 1, (int) $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	$out    = array();
	$photos = jlife_challenges_share_photo_ids( array_column( (array) $rows, 'id' ) );
	foreach ( $rows as $r ) {
		$out[] = array(
			'id'          => (int) $r['id'],
			'author'      => jlife_challenges_feed_name( (int) $r['user_id'] ),
			// Server-only (#308): jlife_challenges_group_view() turns it into a per-day flag and drops it; never rendered.
			'author_id'   => (int) $r['user_id'],
			'day_key'     => $r['day_key'],
			'body'        => (string) $r['body'],
			'updated'     => $r['updated'],
			'mine'        => (int) $r['user_id'] === (int) $viewer_user_id,
			'leader'      => 1 === (int) $r['advance'],
			'photo_id'    => $photos[ (int) $r['id'] ] ?? 0,
			// Which posting of this row the viewer sees: share IDs are reused, so an Encourage tap carries it (#298).
			'incarnation' => (int) ( $r['incarnation'] ?? 1 ),
			// When the author last changed what the group sees ('' = never); replies stay, so the card says so (#298).
			'edited'      => (string) ( $r['edited'] ?? '' ),
		);
	}
	return $out;
}

/**
 * The author's own shares in a campaign, in any group (D18: visible and
 * removable after leaving or a move), including hidden ones with the reason.
 *
 * @param int $user_id     Author.
 * @param int $campaign_id Campaign.
 * @return array|WP_Error
 */
function jlife_challenges_my_shares( $user_id, $campaign_id ) {
	if ( $user_id < 1 ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT id, entry_id, group_id, day_key, status, hidden_reason, updated FROM ' . jlife_challenges_table( 'group_shares' ) . " WHERE user_id = %d AND campaign_id = %d AND status <> 'removed' ORDER BY day_key DESC", (int) $user_id, (int) $campaign_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
}

/**
 * The author's own live shares in groups they are no longer an active member of
 * (they left, an organizer removed them, or the group was disabled), oldest day
 * last, with the group's name: the "Groups you left" list on /share (D18). The
 * author was in these groups, so they may see the name; nobody else is shown
 * anything here. Hidden posts are listed too (removing one clears its text and
 * keeps it hidden).
 *
 * @param int $user_id     Author.
 * @param int $campaign_id Campaign.
 * @return array[] Rows of { id, group_id, group_name, group_status, day_key, index, status, hidden_reason, updated }.
 */
function jlife_challenges_left_group_shares( $user_id, $campaign_id ) {
	$mine = jlife_challenges_my_shares( (int) $user_id, (int) $campaign_id );
	if ( is_wp_error( $mine ) || ! $mine ) {
		return array();
	}
	$campaign = jlife_challenges_get_campaign( $campaign_id );
	$active   = array_map( 'intval', array_column( jlife_challenges_active_memberships( (int) $campaign_id, (int) $user_id ), 'group_id' ) );
	$out      = array();
	foreach ( $mine as $s ) {
		if ( in_array( (int) $s['group_id'], $active, true ) ) {
			continue;
		}
		$group = jlife_challenges_get_group( (int) $s['group_id'] );
		$out[] = array(
			'id'            => (int) $s['id'],
			'group_id'      => (int) $s['group_id'],
			'group_name'    => $group ? (string) $group['name'] : '',
			'group_status'  => $group ? (string) $group['status'] : '',
			'day_key'       => (string) $s['day_key'],
			'index'         => $campaign ? (int) jlife_challenges_day_index( $campaign, (string) $s['day_key'] ) : 0,
			'status'        => (string) $s['status'],
			'hidden_reason' => (string) $s['hidden_reason'],
			'updated'       => (string) $s['updated'],
		);
	}
	return $out;
}

/**
 * May this person schedule a share for this group before its day opens (#209)?
 * They must be the active starter of THAT group, in a campaign that is running or
 * upcoming. Being a member of the group, or a starter of a different group, is not
 * enough, so a post is never copied into a group the person only belongs to.
 *
 * @param int   $user_id  Author.
 * @param array $campaign Campaign row.
 * @param int   $group_id Group.
 * @return bool
 */
function jlife_challenges_can_schedule_share( $user_id, $campaign, $group_id ) {
	$group = jlife_challenges_get_group( $group_id );
	return $group
		&& (int) $group['campaign_id'] === (int) $campaign['id']
		&& jlife_challenges_can_read_ahead( $user_id, $campaign )
		&& jlife_challenges_is_group_starter( $user_id, $group_id );
}

/**
 * Withdraw one scheduled share: the text is cleared and the row is `removed`, so
 * nothing can bring it back except the author scheduling again on purpose.
 *
 * @param int $share_id Share.
 * @return bool Whether a row changed.
 */
function jlife_challenges_withdraw_share_row( $share_id ) {
	global $wpdb;
	$before  = jlife_challenges_find_share( (int) $share_id );
	$changed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'group_shares' ) . " SET status = 'removed', body = NULL, updated = %s WHERE id = %d AND status = 'scheduled'", current_time( 'mysql', true ), (int) $share_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	if ( (int) $changed > 0 ) {
		jlife_challenges_delete_share_photo( (int) $share_id );
		jlife_challenges_delete_share_encouragements( (int) $share_id, (int) ( $before['incarnation'] ?? 1 ) );
		jlife_challenges_delete_share_replies( (int) $share_id, (int) ( $before['incarnation'] ?? 1 ) );
	}
	return (int) $changed > 0;
}

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- custom table; names from $wpdb->prefix, fixed column names, every value prepared.

/**
 * Release the scheduled shares whose reading day has opened, and withdraw any
 * that are no longer allowed (#209). This is the single release function: it
 * runs before every feed read, so release needs no timer and no browser session,
 * and a deploy cannot release early because the day's opening is computed from
 * the campaign calendar (jlife_challenges_day_is_open()), never stored.
 *
 * A share is released only if its day is open in ITS campaign AND its author is
 * still the active starter of that active group in a campaign that still takes
 * writes. If the author is no longer eligible the share is withdrawn instead.
 * Releasing never scores anything.
 *
 * @param int $group_id Only this group (0 = every group).
 * @return int Number of shares released.
 */
function jlife_challenges_release_due_shares( $group_id = 0 ) {
	global $wpdb;
	$t     = jlife_challenges_table( 'group_shares' );
	$where = "status = 'scheduled'" . ( (int) $group_id > 0 ? $wpdb->prepare( ' AND group_id = %d', (int) $group_id ) : '' );
	$rows  = (array) $wpdb->get_results( "SELECT id, user_id, group_id, campaign_id, day_key FROM {$t} WHERE {$where} ORDER BY id LIMIT 500", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix; the group ID is prepared.
	$cache = array();
	$count = 0;
	foreach ( $rows as $r ) {
		$cid = (int) $r['campaign_id'];
		if ( ! array_key_exists( $cid, $cache ) ) {
			$cache[ $cid ] = jlife_challenges_get_campaign( $cid );
		}
		$campaign = $cache[ $cid ];
		$index    = $campaign ? jlife_challenges_day_index( $campaign, (string) $r['day_key'] ) : 0;
		$eligible = $campaign && $index >= 1 && jlife_challenges_campaign_accepts_writes( $campaign ) && 'active' === (string) $campaign['status'] && jlife_challenges_is_group_starter( (int) $r['user_id'], (int) $r['group_id'] );
		if ( ! $eligible ) {
			jlife_challenges_withdraw_share_row( (int) $r['id'] );
			continue;
		}
		if ( jlife_challenges_day_is_open( $campaign, $index ) ) {
			$count += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'shared' WHERE id = %d AND status = 'scheduled'", (int) $r['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
		}
	}
	return $count;
}

/**
 * Withdraw every share that has not been released yet for a person, a group or a
 * campaign (any of them may be 0 = all). Call it right AFTER a membership,
 * group or campaign change, and call jlife_challenges_release_due_shares() right
 * BEFORE it, so a share whose day had already opened is released while its author
 * was still eligible and only the genuinely unreleased ones are withdrawn. Audited
 * with IDs and a count only, never text.
 *
 * @param int $user_id     Author (0 = any).
 * @param int $group_id    Group (0 = any).
 * @param int $campaign_id Campaign (0 = any).
 * @return int Number withdrawn.
 */
function jlife_challenges_withdraw_unreleased_shares( $user_id = 0, $group_id = 0, $campaign_id = 0 ) {
	global $wpdb;
	$t     = jlife_challenges_table( 'group_shares' );
	$where = "status = 'scheduled'";
	foreach ( array(
		'user_id'     => (int) $user_id,
		'group_id'    => (int) $group_id,
		'campaign_id' => (int) $campaign_id,
	) as $column => $value ) {
		$where .= $value > 0 ? $wpdb->prepare( " AND {$column} = %d", $value ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the column is one of three fixed names; the value is prepared.
	}
	$ids   = array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$t} WHERE {$where}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix; values prepared above.
	$count = 0;
	foreach ( $ids as $id ) {
		$count += jlife_challenges_withdraw_share_row( $id ) ? 1 : 0;
	}
	if ( $count > 0 ) {
		$detail = array(
			'group_id' => (int) $group_id,
			'count'    => $count,
		);
		jlife_challenges_audit( (int) $user_id, 'share_withdrawn', 'group_share', 0, (int) $campaign_id, $detail );
	}
	return $count;
}
// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
