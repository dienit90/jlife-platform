<?php
/**
 * Reporting and organizer moderation of group posts and replies (#298 Slice 2
 * part 2; owner decisions on #298, 2026-11-30).
 *
 * A member who can read a group's feed may report someone else's post or reply
 * there, with an optional short reason. A report stores the item's ID, the
 * posting it was made against (share incarnation and content version), the
 * group and campaign, and the reason: never a copy of the post or reply.
 *
 * An organizer works through J-Life → Reports. The list shows reports with the
 * author's and reporter's names (for pastoral follow-up, owner 2026-11-30) but
 * no content. Opening one report shows that one item's text and photo, only while it is
 * still the version that was reported (a stale report can never reveal or
 * moderate a replacement post). Each opening is audited. The organizer hides
 * the item (the author is told, with the reason) or dismisses the report. The
 * person who reported is not told the outcome.
 *
 * Organizers still cannot browse feeds (D17). Report reasons stay out of the
 * audit log, exports and notifications: the audit records IDs only.
 *
 * Reporting has no switch (owner decision 2026-11-30 on #298): posts can be
 * reported whatever the Reply and Encourage switches are. Replies are shown only
 * while Reply is on, so only then can they be reported. The organizer screen
 * works either way, including for reports already filed on replies.
 *
 * A closed campaign takes no new reports (owner decision 2026-11-30 on #298);
 * reports already filed can still be reviewed, hidden and dismissed.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer; every query goes through the gate; WordPress has no API for them.

/**
 * Longest report reason, in characters.
 */
const JLIFE_CHALLENGES_REPORT_REASON_MAX = 200;

/**
 * Most reports one person can send in an hour.
 */
const JLIFE_CHALLENGES_REPORT_RATE_PER_HOUR = 10;

/**
 * A post's content version as a report stores it: its last content edit time,
 * or '' when it was never edited. Anything else is not a version.
 *
 * @param mixed $edited group_shares.edited, or a submitted value.
 * @return string|null Normalized version, or null when malformed.
 */
function jlife_challenges_report_version( $edited ) {
	$v = is_scalar( $edited ) ? trim( (string) $edited ) : '';
	if ( '' === $v ) {
		return '';
	}
	return 1 === preg_match( '/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $v ) ? $v : null;
}

/**
 * The current state of a reportable item. `state` is `live` (shown in its group
 * now), `hidden` (hidden by an organizer) or `gone` (removed, withdrawn,
 * deleted, or its post was re-shared since).
 *
 * @param string $kind    `share` or `reply`.
 * @param int    $item_id Share or reply ID.
 * @return array|null { kind, item_id, share_id, incarnation, version, group_id, campaign_id, author_id, state, body, day_key }
 */
function jlife_challenges_report_target( $kind, $item_id ) {
	global $wpdb;
	if ( 'share' === $kind ) {
		$s = jlife_challenges_find_share( (int) $item_id );
		if ( ! $s ) {
			return null;
		}
		$states = array(
			'shared' => 'live',
			'hidden' => 'hidden',
		);
		return array(
			'kind'        => 'share',
			'item_id'     => (int) $s['id'],
			'share_id'    => (int) $s['id'],
			'incarnation' => (int) $s['incarnation'],
			'version'     => (string) jlife_challenges_report_version( $s['edited'] ?? '' ),
			'group_id'    => (int) $s['group_id'],
			'campaign_id' => (int) $s['campaign_id'],
			'author_id'   => (int) $s['user_id'],
			'state'       => $states[ $s['status'] ] ?? 'gone',
			'body'        => (string) $s['body'],
			'day_key'     => (string) $s['day_key'],
		);
	}
	if ( 'reply' !== $kind ) {
		return null;
	}
	$r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, share_id, incarnation, user_id, group_id, campaign_id, body, status FROM ' . jlife_challenges_table( 'share_replies' ) . ' WHERE id = %d', (int) $item_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	if ( ! $r ) {
		return null;
	}
	$s     = jlife_challenges_find_share( (int) $r['share_id'] );
	$under = $s && 'shared' === $s['status'] && (int) $s['incarnation'] === (int) $r['incarnation'];
	$state = 'gone';
	if ( 'hidden' === $r['status'] ) {
		$state = 'hidden';
	} elseif ( 'visible' === $r['status'] && $under ) {
		$state = 'live';
	}
	return array(
		'kind'        => 'reply',
		'item_id'     => (int) $r['id'],
		'share_id'    => (int) $r['share_id'],
		'incarnation' => (int) $r['incarnation'],
		'version'     => '', // A reply cannot be edited.
		'group_id'    => (int) $r['group_id'],
		'campaign_id' => (int) $r['campaign_id'],
		'author_id'   => (int) $r['user_id'],
		'state'       => $state,
		'body'        => (string) $r['body'],
		'day_key'     => $s ? (string) $s['day_key'] : '',
	);
}

/**
 * Report someone else's post or reply. Only a member who can read that group's
 * feed now, only an item shown there now, and only the posting and version the
 * reporter saw. Reporting the same thing again is a no-op that returns the
 * first report. Refused once the campaign is closed (reading still is allowed).
 *
 * @param int    $user_id     Reporter.
 * @param string $kind        `share` or `reply`.
 * @param int    $item_id     Share or reply ID.
 * @param int    $incarnation The post's incarnation as shown to the reporter.
 * @param mixed  $version     The post's content version as shown ('' for a reply).
 * @param mixed  $reason      Optional reason (unslashed).
 * @return int|WP_Error Report ID, or jlife_denied (uniform), jlife_campaign_closed,
 *                      jlife_report_stale, jlife_report_too_long or jlife_report_rate.
 */
function jlife_challenges_report_item( $user_id, $kind, $item_id, $incarnation, $version, $reason ) {
	$user_id = (int) $user_id;
	$version = jlife_challenges_report_version( $version );
	if ( $user_id < 1 || null === $version ) {
		return jlife_challenges_denied();
	}
	$target = jlife_challenges_report_target( (string) $kind, (int) $item_id );
	if ( ! $target || ! jlife_challenges_can_read_feed( $user_id, $target['group_id'] ) || $target['author_id'] === $user_id ) {
		return jlife_challenges_denied();
	}
	// Replies are shown only while Reply is on; one nobody can see cannot be reported.
	if ( 'reply' === $target['kind'] && ! jlife_challenges_replies_enabled() ) {
		return jlife_challenges_denied();
	}
	if ( ! jlife_challenges_campaign_accepts_writes( $target['campaign_id'] ) ) {
		return jlife_challenges_campaign_closed_error();
	}
	if ( 'live' !== $target['state'] || $target['incarnation'] !== (int) $incarnation || $target['version'] !== $version ) {
		// Only a group reader gets here; it tells them no more than that the item moved on.
		return new WP_Error( 'jlife_report_stale', __( 'That post or reply has changed or is no longer shown, so it was not reported. Please look again.', 'jlife-challenges' ) );
	}
	$reason = is_scalar( $reason ) ? trim( sanitize_textarea_field( str_replace( array( "\r\n", "\r" ), "\n", (string) $reason ) ) ) : '';
	if ( mb_strlen( wp_specialchars_decode( $reason, ENT_QUOTES ) ) > JLIFE_CHALLENGES_REPORT_REASON_MAX ) {
		/* translators: %d: most characters a report reason may have. */
		return new WP_Error( 'jlife_report_too_long', sprintf( __( 'A reason can be up to %d characters.', 'jlife-challenges' ), JLIFE_CHALLENGES_REPORT_REASON_MAX ) );
	}
	global $wpdb;
	$t = jlife_challenges_table( 'content_reports' );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name from $wpdb->prefix.
	$find = $wpdb->prepare( "SELECT id FROM {$t} WHERE reporter_id = %d AND kind = %s AND item_id = %d AND incarnation = %d AND version = %s", $user_id, $target['kind'], $target['item_id'], $target['incarnation'], $version );
	$done = (int) $wpdb->get_var( $find ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	if ( $done > 0 ) {
		return $done;
	}
	$since  = jlife_challenges_now()->setTimezone( new DateTimeZone( 'UTC' ) )->modify( '-1 hour' )->format( 'Y-m-d H:i:s' );
	$recent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE reporter_id = %d AND created > %s", $user_id, $since ) );
	if ( $recent >= JLIFE_CHALLENGES_REPORT_RATE_PER_HOUR ) {
		return new WP_Error( 'jlife_report_rate', __( 'You have sent many reports in the last hour. Please wait a little, or speak to your group starter or an organizer.', 'jlife-challenges' ) );
	}
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$t} (kind, item_id, share_id, incarnation, version, group_id, campaign_id, author_id, reporter_id, reason, status, resolved_by, resolved_at, created)
			VALUES (%s, %d, %d, %d, %s, %d, %d, %d, %d, %s, 'open', 0, NULL, %s)
			ON DUPLICATE KEY UPDATE {$t}.id = {$t}.id",
			$target['kind'],
			$target['item_id'],
			$target['share_id'],
			$target['incarnation'],
			$version,
			$target['group_id'],
			$target['campaign_id'],
			$target['author_id'],
			$user_id,
			$reason,
			jlife_challenges_now_mysql()
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$id = (int) $wpdb->get_var( $find ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
	if ( $id < 1 ) {
		return jlife_challenges_denied();
	}
	jlife_challenges_audit( $user_id, 'item_reported', 'content_report', $id, $target['campaign_id'], array( 'group_id' => $target['group_id'] ) );
	return $id;
}

/**
 * Is a report still about what is in the group now: the same posting and
 * version, live or already hidden?
 *
 * @param array      $report Report row.
 * @param array|null $target jlife_challenges_report_target() of its item.
 * @return bool
 */
function jlife_challenges_report_is_current( array $report, $target ) {
	return $target
		&& in_array( $target['state'], array( 'live', 'hidden' ), true )
		&& (int) $report['incarnation'] === $target['incarnation']
		&& (string) $report['version'] === $target['version'];
}

/**
 * One report row.
 *
 * @param int $report_id Report.
 * @return array|null
 */
function jlife_challenges_get_report( $report_id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'content_reports' ) . ' WHERE id = %d', (int) $report_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	return $row ? $row : null;
}

/**
 * Open reports for the organizer list, oldest first. No post or reply text:
 * what was reported, where, when, by whom and about whose item, the reason and
 * whether the item is still the reported version.
 *
 * @param int $actor Organizer.
 * @param int $limit Most rows.
 * @return array[]|WP_Error Rows of { id, kind, group_id, group_name, author, reporter, campaign_id, reason, created, current }.
 */
function jlife_challenges_open_reports( $actor, $limit = 100 ) {
	if ( ! jlife_challenges_is_organizer( (int) $actor ) ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'content_reports' ) . " WHERE status = 'open' ORDER BY created ASC, id ASC LIMIT %d", max( 1, (int) $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	$out  = array();
	foreach ( $rows as $r ) {
		$group = jlife_challenges_get_group( (int) $r['group_id'] );
		$out[] = array(
			'id'          => (int) $r['id'],
			'kind'        => (string) $r['kind'],
			'group_id'    => (int) $r['group_id'],
			'group_name'  => $group ? (string) $group['name'] : '',
			'author'      => jlife_challenges_admin_person_name( (int) $r['author_id'] ),
			'reporter'    => jlife_challenges_admin_person_name( (int) $r['reporter_id'] ),
			'campaign_id' => (int) $r['campaign_id'],
			'reason'      => (string) $r['reason'],
			'created'     => (string) $r['created'],
			'current'     => jlife_challenges_report_is_current( $r, jlife_challenges_report_target( (string) $r['kind'], (int) $r['item_id'] ) ),
		);
	}
	return $out;
}

/**
 * Open one report for review: the reported item's own text, only while it is
 * still the reported version (never a replacement, never its post's other
 * replies or the group's feed). Every opening is audited.
 *
 * @param int $actor     Organizer.
 * @param int $report_id Report.
 * @return array|WP_Error { report, group_name, current, state, body, day_key, others }
 *                        (`body` is '' unless current; `others` = other open reports on the same item and version).
 */
function jlife_challenges_review_report( $actor, $report_id ) {
	$report = jlife_challenges_get_report( (int) $report_id );
	if ( ! jlife_challenges_is_organizer( (int) $actor ) || ! $report ) {
		return jlife_challenges_denied();
	}
	$target = jlife_challenges_report_target( (string) $report['kind'], (int) $report['item_id'] );
	// A resolved report shows no text: review is for deciding, not for reading again.
	$current = 'open' === $report['status'] && jlife_challenges_report_is_current( $report, $target );
	$group   = jlife_challenges_get_group( (int) $report['group_id'] );
	global $wpdb;
	$others = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'content_reports' ) . " WHERE kind = %s AND item_id = %d AND incarnation = %d AND version = %s AND status = 'open' AND id <> %d", $report['kind'], (int) $report['item_id'], (int) $report['incarnation'], (string) $report['version'], (int) $report['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	jlife_challenges_audit( (int) $actor, 'report_viewed', 'content_report', (int) $report['id'], (int) $report['campaign_id'], array( 'current' => $current ) );
	// Names for pastoral follow-up (owner, 2026-11-30): the author and everyone with an open report on this item version.
	$same = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT reporter_id, reason, created FROM ' . jlife_challenges_table( 'content_reports' ) . ' WHERE kind = %s AND item_id = %d AND incarnation = %d AND version = %s AND ( status = %s OR id = %d ) ORDER BY created ASC, id ASC', $report['kind'], (int) $report['item_id'], (int) $report['incarnation'], (string) $report['version'], 'open', (int) $report['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	$by   = array();
	foreach ( $same as $s ) {
		$by[] = array(
			'name'    => jlife_challenges_admin_person_name( (int) $s['reporter_id'] ),
			'reason'  => (string) $s['reason'],
			'created' => (string) $s['created'],
		);
	}
	return array(
		'report'     => $report,
		'group_name' => $group ? (string) $group['name'] : '',
		'author'     => jlife_challenges_admin_person_name( (int) $report['author_id'] ),
		'reporters'  => $by,
		'current'    => $current,
		'state'      => $current && $target ? $target['state'] : 'changed',
		'body'       => $current && $target ? $target['body'] : '',
		'day_key'    => $current && $target ? $target['day_key'] : '',
		'photo'      => $current ? jlife_challenges_report_photo_id( $report ) > 0 : false,
		'others'     => $others,
	);
}

/**
 * The photo copy on a reported post (0 = none, or the report is about a reply).
 *
 * @param array $report Report row.
 * @return int
 */
function jlife_challenges_report_photo_id( array $report ) {
	if ( 'share' !== $report['kind'] ) {
		return 0;
	}
	return (int) ( jlife_challenges_share_photo_ids( array( (int) $report['share_id'] ) )[ (int) $report['share_id'] ] ?? 0 );
}

/**
 * The photo file an organizer may be sent for a report: only for an open report
 * on a post that is still the reported version (the same rule as its text).
 *
 * @param int    $actor     Organizer.
 * @param int    $report_id Report.
 * @param string $size      'thumb' for the small version.
 * @return string|null Path, or null for every refusal.
 */
function jlife_challenges_report_photo_file( $actor, $report_id, $size = '' ) {
	$report = jlife_challenges_get_report( (int) $report_id );
	if ( ! jlife_challenges_is_organizer( (int) $actor ) || ! $report || 'open' !== $report['status'] ) {
		return null;
	}
	if ( ! jlife_challenges_report_is_current( $report, jlife_challenges_report_target( (string) $report['kind'], (int) $report['item_id'] ) ) ) {
		return null;
	}
	$row = jlife_challenges_find_photo( jlife_challenges_report_photo_id( $report ) );
	if ( ! $row ) {
		return null;
	}
	$path = jlife_challenges_photo_path( (string) ( 'thumb' === $size ? $row['thumb'] : $row['file'] ) );
	return '' !== $path && is_file( $path ) ? $path : null;
}

/**
 * Hide one reply (organizer, from a report). Audited; the author is told, with
 * the reason, under the post where the reply was. The text is kept for
 * moderation until the author deletes it or the post is removed.
 *
 * @param int    $actor    Organizer.
 * @param int    $reply_id Reply.
 * @param string $reason   Short reason (shown to the author).
 * @return true|WP_Error
 */
function jlife_challenges_hide_reply( $actor, $reply_id, $reason ) {
	$target = jlife_challenges_report_target( 'reply', (int) $reply_id );
	if ( ! jlife_challenges_is_organizer( (int) $actor ) || ! $target || 'gone' === $target['state'] ) {
		return jlife_challenges_denied();
	}
	$reason = mb_substr( sanitize_text_field( (string) $reason ), 0, 200 );
	global $wpdb;
	// Only a still-visible reply: a reply hidden or deleted since the check is not touched.
	$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'share_replies' ) . " SET status = 'hidden', hidden_reason = %s WHERE id = %d AND status = 'visible'", $reason, (int) $reply_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	if ( 0 === $n ) {
		return new WP_Error( 'jlife_report_changed', __( 'This item has changed or been removed since it was reported, so it cannot be hidden through this report.', 'jlife-challenges' ) );
	}
	jlife_challenges_audit( (int) $actor, 'reply_hidden', 'share_reply', (int) $reply_id, $target['campaign_id'], array( 'group_id' => $target['group_id'] ) );
	return true;
}

/**
 * Resolve a report: hide the item or dismiss. Resolving closes every open
 * report on the same item and version. Hiding needs the report to be current
 * (a stale report can only be dismissed), so a report on an earlier posting or
 * version can never hide what replaced it.
 *
 * @param int    $actor     Organizer.
 * @param int    $report_id Report.
 * @param string $action    `hide` or `dismiss`.
 * @param string $reason    Reason shown to the author (hide only; required).
 * @return int|WP_Error Reports closed, or jlife_denied, jlife_report_closed,
 *                      jlife_report_changed or jlife_report_reason.
 */
function jlife_challenges_resolve_report( $actor, $report_id, $action, $reason = '' ) {
	$report = jlife_challenges_get_report( (int) $report_id );
	if ( ! jlife_challenges_is_organizer( (int) $actor ) || ! $report || ! in_array( $action, array( 'hide', 'dismiss' ), true ) ) {
		return jlife_challenges_denied();
	}
	if ( 'open' !== $report['status'] ) {
		return new WP_Error( 'jlife_report_closed', __( 'This report was already resolved.', 'jlife-challenges' ) );
	}
	$outcome = 'dismissed';
	if ( 'hide' === $action ) {
		$target = jlife_challenges_report_target( (string) $report['kind'], (int) $report['item_id'] );
		if ( ! jlife_challenges_report_is_current( $report, $target ) ) {
			return new WP_Error( 'jlife_report_changed', __( 'This item has changed or been removed since it was reported, so it cannot be hidden through this report.', 'jlife-challenges' ) );
		}
		$reason = trim( sanitize_text_field( (string) $reason ) );
		if ( 'live' === $target['state'] ) {
			if ( '' === $reason ) {
				return new WP_Error( 'jlife_report_reason', __( 'Give a short reason. The author sees it.', 'jlife-challenges' ) );
			}
			$r = 'share' === $target['kind']
				? jlife_challenges_hide_share(
					(int) $actor,
					$target['item_id'],
					$reason,
					array(
						'incarnation' => (int) $report['incarnation'],
						'version'     => (string) $report['version'],
					)
				)
				: jlife_challenges_hide_reply( (int) $actor, $target['item_id'], $reason );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		$outcome = 'hidden';
	}
	global $wpdb;
	$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'content_reports' ) . " SET status = %s, resolved_by = %d, resolved_at = %s WHERE kind = %s AND item_id = %d AND incarnation = %d AND version = %s AND status = 'open'", $outcome, (int) $actor, jlife_challenges_now_mysql(), $report['kind'], (int) $report['item_id'], (int) $report['incarnation'], (string) $report['version'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	jlife_challenges_audit(
		(int) $actor,
		'report_resolved',
		'content_report',
		(int) $report['id'],
		(int) $report['campaign_id'],
		array(
			'outcome' => $outcome,
			'closed'  => $n,
		)
	);
	return $n;
}

/**
 * Delete what an account deletion (D15) must remove: reports the person sent
 * (their reasons), reports about their posts and replies, and reports about
 * other people's replies under their posts (those replies go with the posts).
 * Runs before the person's group_shares rows are deleted.
 *
 * @param int $user_id Deleted user.
 */
function jlife_challenges_purge_user_reports( $user_id ) {
	global $wpdb;
	$t = jlife_challenges_table( 'content_reports' );
	$s = jlife_challenges_table( 'group_shares' );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables; names from $wpdb->prefix.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE reporter_id = %d OR author_id = %d OR share_id IN ( SELECT id FROM {$s} WHERE user_id = %d )", (int) $user_id, (int) $user_id, (int) $user_id ) );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * Handle a Report form on /group (POST, nonce, then redirect back to the post).
 *
 * @param int $user_id Reporter.
 */
function jlife_challenges_handle_report_post( $user_id ) {
	if ( ! isset( $_POST['jl_report_item'] ) ) {
		return;
	}
	check_admin_referer( 'jlife_report', '_jlife_report' );
	$kind    = isset( $_POST['jl_report_kind'] ) ? sanitize_key( wp_unslash( $_POST['jl_report_kind'] ) ) : '';
	$item_id = absint( wp_unslash( $_POST['jl_report_item'] ) );
	$inc     = isset( $_POST['jl_report_inc'] ) ? absint( wp_unslash( $_POST['jl_report_inc'] ) ) : 0;
	$version = isset( $_POST['jl_report_ver'] ) ? sanitize_text_field( wp_unslash( $_POST['jl_report_ver'] ) ) : '';
	$reason  = isset( $_POST['jl_report_reason'] ) ? wp_unslash( $_POST['jl_report_reason'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in jlife_challenges_report_item().
	$r       = jlife_challenges_report_item( $user_id, $kind, $item_id, $inc, $version, $reason );
	$codes   = array(
		'jlife_campaign_closed' => 'closed',
		'jlife_report_stale'    => 'stale',
		'jlife_report_too_long' => 'long',
		'jlife_report_rate'     => 'rate',
	);
	$code    = is_wp_error( $r ) ? ( $codes[ $r->get_error_code() ] ?? 'no' ) : 'ok';
	$back    = add_query_arg( 'rpt', $code, home_url( '/group/' ) );
	$target  = jlife_challenges_report_target( $kind, $item_id );
	if ( $target && jlife_challenges_can_read_feed( $user_id, $target['group_id'] ) ) {
		$back = add_query_arg( 'g', $target['group_id'], $back ) . '#jl-post-' . $target['share_id'];
	}
	wp_safe_redirect( $back );
	exit;
}

/**
 * The message on /group after a report.
 *
 * @param string $flag `ok`, `closed`, `stale`, `long`, `rate`, `no` or '' (the `rpt` query flag).
 * @return string Plain text ('' = nothing to say).
 */
function jlife_challenges_report_notice( $flag ) {
	switch ( $flag ) {
		case 'ok':
			return __( 'Thank you. Your report was sent to the organizers. They will look at it; the author is not told who reported it.', 'jlife-challenges' );
		case 'closed':
			return jlife_challenges_campaign_closed_error()->get_error_message();
		case 'stale':
			return __( 'That post or reply has changed or is no longer shown, so it was not reported. Please look again.', 'jlife-challenges' );
		case 'long':
			/* translators: %d: most characters a report reason may have. */
			return sprintf( __( 'A reason can be up to %d characters.', 'jlife-challenges' ), JLIFE_CHALLENGES_REPORT_REASON_MAX );
		case 'rate':
			return __( 'You have sent many reports in the last hour. Please wait a little, or speak to your group starter or an organizer.', 'jlife-challenges' );
		case 'no':
			return jlife_challenges_denied()->get_error_message();
	}
	return '';
}

/**
 * A small Report control for someone else's post or reply: a native
 * details/summary that opens to an optional reason and a Send button.
 *
 * @param string $kind        `share` or `reply`.
 * @param int    $item_id     Share or reply ID.
 * @param int    $incarnation The post's incarnation.
 * @param string $version     The post's content version ('' for a reply).
 * @return string Escaped HTML ('' for a reply while Reply is off).
 */
function jlife_challenges_report_html( $kind, $item_id, $incarnation, $version ) {
	if ( 'reply' === $kind && ! jlife_challenges_replies_enabled() ) {
		return '';
	}
	$field = 'jl-report-' . $kind . '-' . (int) $item_id;
	return '<details class="jl-report"><summary>' . esc_html( 'reply' === $kind ? __( 'Report this reply', 'jlife-challenges' ) : __( 'Report this post', 'jlife-challenges' ) ) . '</summary>'
		. '<form method="post" action="' . esc_url( home_url( '/group/' ) ) . '" class="jl-report-form">' . wp_nonce_field( 'jlife_report', '_jlife_report', true, false )
		. '<input type="hidden" name="jl_report_kind" value="' . esc_attr( $kind ) . '">'
		. '<input type="hidden" name="jl_report_inc" value="' . (int) $incarnation . '">'
		. '<input type="hidden" name="jl_report_ver" value="' . esc_attr( (string) $version ) . '">'
		. '<label for="' . esc_attr( $field ) . '">' . esc_html__( 'Reason (optional)', 'jlife-challenges' ) . '</label>'
		. '<textarea id="' . esc_attr( $field ) . '" name="jl_report_reason" rows="2" maxlength="' . (int) JLIFE_CHALLENGES_REPORT_REASON_MAX . '"></textarea>'
		. '<p class="jl-hint">' . esc_html__( 'Only the organizers see a report: this item, your name and your reason, so they can follow up. The author is not told who reported it.', 'jlife-challenges' ) . '</p>'
		. '<button type="submit" name="jl_report_item" value="' . (int) $item_id . '" class="jl-button">' . esc_html__( 'Send report', 'jlife-challenges' ) . '</button></form></details>';
}
