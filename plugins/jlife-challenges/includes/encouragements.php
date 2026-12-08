<?php
/**
 * Encouragement on group shares (#298 Slice 1; amends #55 D6, which excluded
 * reactions from the MVP, with the owner's approval of 2026-11-30).
 *
 * A member taps "Encourage" under a released post another member shared to their
 * group. It is a simple, reversible acknowledgment: one per person per post, no
 * points, no ranking, no notification. The group sees a count and, on tap, the
 * first names of the people who encouraged (docs/challenges-engine-design.md §4m).
 *
 * Rules (owner decisions on #298, 2026-11-30):
 * - Only current members of THAT group can see or give encouragement, and only
 *   on a `shared` post; hidden, scheduled and removed posts show and take none.
 * - Share IDs are reused (UNIQUE entry + group), so each encouragement records
 *   the share's incarnation. Removing or withdrawing a post deletes its
 *   encouragements, and a tap made for an earlier incarnation never attaches to
 *   a re-shared post.
 * - A closed campaign is read-only. Former members can withdraw their own
 *   encouragements in a group they left, without seeing anything in it again.
 * - Off by default (option jlife_challenges_encourage_enabled); switched on by an
 *   organizer on J-Life → Groups.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer; every query goes through the gate; WordPress has no API for them.

const JLIFE_CHALLENGES_ENCOURAGE_OPTION = 'jlife_challenges_encourage_enabled';

/**
 * Most first names listed under one post; the rest are counted ("and 12 more").
 */
const JLIFE_CHALLENGES_ENCOURAGE_NAMES_MAX = 30;

/**
 * Is the Encourage feature switched on? Default off.
 *
 * @return bool
 */
function jlife_challenges_encourage_enabled() {
	return '1' === (string) get_option( JLIFE_CHALLENGES_ENCOURAGE_OPTION, '0' );
}

/**
 * Switch Encourage on or off (J-Life → Groups). Organizers only; audited.
 * Switching off hides the button and the counts; nothing is deleted.
 *
 * @param int  $actor_id Organizer.
 * @param bool $on       New state.
 * @return true|WP_Error
 */
function jlife_challenges_set_encourage_enabled( $actor_id, $on ) {
	if ( ! jlife_challenges_is_organizer( (int) $actor_id ) ) {
		return jlife_challenges_denied();
	}
	$before = jlife_challenges_encourage_enabled();
	update_option( JLIFE_CHALLENGES_ENCOURAGE_OPTION, $on ? '1' : '0' );
	jlife_challenges_audit( (int) $actor_id, 'encourage_toggled', 'settings', 0, 0, array( 'enabled' => array( $before, (bool) $on ) ) );
	return true;
}

/**
 * May this person give or take back encouragement in this group right now?
 * The feature is on, they are an active member of the group, the campaign takes
 * writes, and (where a deployment requires it) a guardian has agreed (D19).
 *
 * @param int   $user_id Viewer.
 * @param array $group   Group row.
 * @return bool
 */
function jlife_challenges_can_encourage_in_group( $user_id, $group ) {
	return jlife_challenges_encourage_enabled() && jlife_challenges_group_interaction_allowed( (int) $user_id, $group );
}

/**
 * May this person act on posts in this group right now (encourage or reply,
 * #298)? They are an active member of the group, the campaign takes writes, and
 * (where a deployment requires it) a guardian has agreed (D19). Each feature's
 * own switch is checked by its caller.
 *
 * @param int        $user_id Viewer.
 * @param array|null $group   Group row.
 * @return bool
 */
function jlife_challenges_group_interaction_allowed( $user_id, $group ) {
	if ( ! $group || ! jlife_challenges_can_read_feed( (int) $user_id, (int) $group['id'] ) ) {
		return false;
	}
	if ( ! jlife_challenges_campaign_accepts_writes( (int) $group['campaign_id'] ) ) {
		return false;
	}
	$enrollment = jlife_challenges_active_enrollment( (int) $group['campaign_id'], (int) $user_id );
	return $enrollment && ! jlife_challenges_needs_guardian_consent( $enrollment );
}

/**
 * Give (or take back) one's encouragement on a post. Desired-state and
 * idempotent: a double tap, a retry or a replayed form leaves exactly one row
 * (or none). The insert reads the post in the same statement, so it lands only
 * while the post is `shared` AND still the incarnation the person saw. A row
 * left over from an earlier posting (a removal racing a tap) is taken over, not
 * kept, so it can never block encouraging the new posting.
 *
 * @param int  $user_id     Viewer.
 * @param int  $share_id    Post.
 * @param int  $incarnation The post's incarnation as shown to the viewer.
 * @param bool $on          True to encourage, false to take it back.
 * @return true|WP_Error jlife_denied (uniform), jlife_campaign_closed, or jlife_encourage_stale.
 */
function jlife_challenges_set_encouragement( $user_id, $share_id, $incarnation, $on ) {
	$user_id = (int) $user_id;
	$share   = jlife_challenges_find_share( (int) $share_id );
	if ( ! $share || 'shared' !== $share['status'] || (int) $share['user_id'] === $user_id ) {
		return jlife_challenges_denied();
	}
	$group = jlife_challenges_get_group( (int) $share['group_id'] );
	if ( ! jlife_challenges_encourage_enabled() || ! $group || ! jlife_challenges_can_read_feed( $user_id, (int) $group['id'] ) ) {
		return jlife_challenges_denied();
	}
	if ( ! jlife_challenges_campaign_accepts_writes( (int) $group['campaign_id'] ) ) {
		return jlife_challenges_campaign_closed_error();
	}
	if ( ! jlife_challenges_can_encourage_in_group( $user_id, $group ) ) {
		return jlife_challenges_denied();
	}

	global $wpdb;
	$t = jlife_challenges_table( 'share_encouragements' );
	$s = jlife_challenges_table( 'group_shares' );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables; names from $wpdb->prefix.
	if ( ! $on ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE share_id = %d AND user_id = %d", (int) $share_id, $user_id ) );
		return true;
	}
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$t} (share_id, incarnation, user_id, group_id, campaign_id, created)
			SELECT id, incarnation, %d, group_id, campaign_id, %s FROM {$s} WHERE id = %d AND status = 'shared' AND incarnation = %d AND user_id <> %d
			ON DUPLICATE KEY UPDATE created = IF({$t}.incarnation = VALUES(incarnation), {$t}.created, VALUES(created)), incarnation = VALUES(incarnation)",
			$user_id,
			current_time( 'mysql', true ),
			(int) $share_id,
			(int) $incarnation,
			$user_id
		)
	);
	$has = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} e JOIN {$s} s ON s.id = e.share_id AND s.incarnation = e.incarnation WHERE e.share_id = %d AND e.user_id = %d AND s.incarnation = %d", (int) $share_id, $user_id, (int) $incarnation ) );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( $has < 1 ) {
		return new WP_Error( 'jlife_encourage_stale', __( 'That post was changed or removed, so your encouragement was not added. Please look again.', 'jlife-challenges' ) );
	}
	return true;
}

/**
 * Encouragement for a batch of posts the viewer is already allowed to read (one
 * query, never one per card). Only rows that match the post's current
 * incarnation, on a `shared` post, count; anything else is invisible.
 *
 * @param int   $viewer_user_id Viewer.
 * @param int[] $share_ids      Posts from jlife_challenges_group_feed() (already gated).
 * @return array<int,array> By share ID: { count: int, mine: bool, names: string[], more: int }.
 */
function jlife_challenges_share_encouragements( $viewer_user_id, $share_ids ) {
	$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $share_ids ) ) ) );
	$out = array();
	foreach ( $ids as $id ) {
		$out[ $id ] = array(
			'count' => 0,
			'mine'  => false,
			'names' => array(),
			'more'  => 0,
		);
	}
	if ( ! $ids || ! jlife_challenges_encourage_enabled() ) {
		return $out;
	}
	global $wpdb;
	$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$sql   = 'SELECT e.share_id, e.user_id FROM ' . jlife_challenges_table( 'share_encouragements' ) . ' e JOIN ' . jlife_challenges_table( 'group_shares' ) . ' s ON s.id = e.share_id AND s.incarnation = e.incarnation WHERE e.share_id IN (' . $marks . ") AND s.status = 'shared' ORDER BY e.created ASC, e.id ASC";
	$rows  = (array) $wpdb->get_results( $wpdb->prepare( $sql, $ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names from $wpdb->prefix; one %d per ID.
	cache_users( array_values( array_unique( array_map( 'intval', array_column( $rows, 'user_id' ) ) ) ) ); // One query for every name below.
	foreach ( $rows as $r ) {
		$sid = (int) $r['share_id'];
		$uid = (int) $r['user_id'];
		++$out[ $sid ]['count'];
		if ( $uid === (int) $viewer_user_id ) {
			$out[ $sid ]['mine'] = true;
		}
		if ( count( $out[ $sid ]['names'] ) < JLIFE_CHALLENGES_ENCOURAGE_NAMES_MAX ) {
			$name = jlife_challenges_feed_name( $uid );
			if ( '' !== $name ) {
				$out[ $sid ]['names'][] = $name;
				continue;
			}
		}
		++$out[ $sid ]['more'];
	}
	return $out;
}

/**
 * Delete the encouragements on one post up to the posting being removed: called
 * when its author removes it or withdraws a scheduled one, so a later re-share
 * starts fresh (owner decision 1). Rows of a newer posting (the author shared
 * again before this ran) are left alone.
 *
 * @param int $share_id    Post.
 * @param int $incarnation The posting being removed (its incarnation before the removal).
 * @return int Rows deleted.
 */
function jlife_challenges_delete_share_encouragements( $share_id, $incarnation ) {
	global $wpdb;
	return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . jlife_challenges_table( 'share_encouragements' ) . ' WHERE share_id = %d AND incarnation <= %d', (int) $share_id, (int) $incarnation ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
}

/**
 * Delete what an account deletion (D15) must remove: the person's own
 * encouragements, and every encouragement on posts they shared.
 *
 * @param int $user_id Deleted user.
 */
function jlife_challenges_purge_user_encouragements( $user_id ) {
	global $wpdb;
	$t = jlife_challenges_table( 'share_encouragements' );
	$s = jlife_challenges_table( 'group_shares' );
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables; names from $wpdb->prefix.
	$wpdb->query( $wpdb->prepare( "DELETE e FROM {$t} e JOIN {$s} s ON s.id = e.share_id WHERE s.user_id = %d", (int) $user_id ) );
	$wpdb->delete( $t, array( 'user_id' => (int) $user_id ), array( '%d' ) );
	// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * The groups in a campaign where this person still has encouragements but is no
 * longer an active member (they left, were moved or removed, or the group was
 * disabled). Never the posts, other people or their names (owner decision 4).
 * The count is for the withdraw path; the screen shows the group name only.
 *
 * @param int $user_id     Person.
 * @param int $campaign_id Campaign.
 * @return array[] Rows of { group_id, group_name, count }.
 */
function jlife_challenges_left_group_encouragements( $user_id, $campaign_id ) {
	global $wpdb;
	$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT group_id, COUNT(*) AS n FROM ' . jlife_challenges_table( 'share_encouragements' ) . ' WHERE user_id = %d AND campaign_id = %d GROUP BY group_id ORDER BY group_id', (int) $user_id, (int) $campaign_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	$active = array_map( 'intval', array_column( jlife_challenges_active_memberships( (int) $campaign_id, (int) $user_id ), 'group_id' ) );
	$out    = array();
	foreach ( $rows as $r ) {
		if ( in_array( (int) $r['group_id'], $active, true ) ) {
			continue;
		}
		$group = jlife_challenges_get_group( (int) $r['group_id'] );
		$out[] = array(
			'group_id'   => (int) $r['group_id'],
			'group_name' => $group ? (string) $group['name'] : '',
			'count'      => (int) $r['n'],
		);
	}
	return $out;
}

/**
 * Withdraw all of one's own encouragements in a group one is no longer an active
 * member of. Gives no access to the group; denied for a group one is still in
 * (the Encourage button is the way there) or has none in. Allowed even in a
 * closed campaign: it only removes the person's own acknowledgments.
 *
 * @param int $user_id     Person.
 * @param int $campaign_id Campaign.
 * @param int $group_id    Group they left.
 * @return int|WP_Error Rows removed.
 */
function jlife_challenges_withdraw_left_group_encouragements( $user_id, $campaign_id, $group_id ) {
	$allowed = array_map( 'intval', array_column( jlife_challenges_left_group_encouragements( $user_id, $campaign_id ), 'group_id' ) );
	if ( ! in_array( (int) $group_id, $allowed, true ) ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	return (int) $wpdb->delete(
		jlife_challenges_table( 'share_encouragements' ),
		array(
			'user_id'     => (int) $user_id,
			'group_id'    => (int) $group_id,
			'campaign_id' => (int) $campaign_id,
		),
		array( '%d', '%d', '%d' )
	);
}

/**
 * Handle an Encourage tap on /group (POST, nonce, then redirect back to the
 * post, so a refresh never re-posts). The button value is
 * `<share_id>-<incarnation>-<on|off>`.
 *
 * @param int $user_id Viewer.
 */
function jlife_challenges_handle_encourage_post( $user_id ) {
	if ( ! isset( $_POST['jl_encourage'] ) ) {
		return;
	}
	check_admin_referer( 'jlife_encourage', '_jlife_encourage' );
	$value = sanitize_key( wp_unslash( $_POST['jl_encourage'] ) );
	$back  = home_url( '/group/' );
	if ( 1 === preg_match( '/^(\d+)-(\d+)-(on|off)$/', $value, $m ) ) {
		$share = jlife_challenges_find_share( (int) $m[1] );
		$r     = jlife_challenges_set_encouragement( $user_id, (int) $m[1], (int) $m[2], 'on' === $m[3] );
		if ( $share && jlife_challenges_can_read_feed( $user_id, (int) $share['group_id'] ) ) {
			$back = add_query_arg( 'g', (int) $share['group_id'], $back );
		}
		if ( is_wp_error( $r ) ) {
			$back = add_query_arg( 'enc', 'jlife_encourage_stale' === $r->get_error_code() ? 'stale' : 'no', $back );
		} elseif ( $share && jlife_challenges_can_read_feed( $user_id, (int) $share['group_id'] ) ) {
			$back .= '#jl-post-' . (int) $m[1];
		}
	}
	wp_safe_redirect( $back );
	exit;
}

/**
 * The message on /group after an Encourage tap that did not land.
 *
 * @param string $flag `stale`, `no` or '' (the `enc` query flag).
 * @return string Plain text ('' = nothing to say).
 */
function jlife_challenges_encourage_notice( $flag ) {
	if ( 'stale' === $flag ) {
		return __( 'That post was changed or removed, so your encouragement was not added. Please look again.', 'jlife-challenges' );
	}
	return 'no' === $flag ? jlife_challenges_denied()->get_error_message() : '';
}

/**
 * Handle "Remove my encouragements" for a group one left, on /share.
 *
 * @param int $user_id Person.
 */
function jlife_challenges_handle_left_encourage_post( $user_id ) {
	if ( ! isset( $_POST['jl_unencourage_group'] ) ) {
		return;
	}
	check_admin_referer( 'jlife_unencourage_old', '_jlife_unencourage' );
	$group_id = absint( wp_unslash( $_POST['jl_unencourage_group'] ) );
	$group    = jlife_challenges_get_group( $group_id );
	$r        = $group ? jlife_challenges_withdraw_left_group_encouragements( $user_id, (int) $group['campaign_id'], $group_id ) : jlife_challenges_denied();
	wp_safe_redirect( add_query_arg( 'unencouraged', is_wp_error( $r ) ? 'no' : 'ok', home_url( '/share/' ) ) );
	exit;
}

/**
 * The Encourage row under one post: the button (for someone else's post, when
 * the viewer may act) and the count, which opens to the first names. Native
 * details/summary, so it works without JavaScript and for screen readers.
 *
 * @param array $p Feed row with `encourage` (see jlife_challenges_group_view()).
 * @return string Escaped HTML ('' when the feature is off for this card).
 */
function jlife_challenges_encourage_html( $p ) {
	if ( empty( $p['encourage'] ) ) {
		return '';
	}
	$e   = $p['encourage'];
	$out = '<div class="jl-encourage">';
	if ( ! empty( $e['can'] ) ) {
		$mine = ! empty( $e['mine'] );
		$out .= '<form method="post" action="' . esc_url( home_url( '/group/' ) ) . '" class="jl-inline" data-jl-busy-form>' . wp_nonce_field( 'jlife_encourage', '_jlife_encourage', true, false )
			. '<button type="submit" name="jl_encourage" value="' . esc_attr( (int) $p['id'] . '-' . (int) $p['incarnation'] . '-' . ( $mine ? 'off' : 'on' ) ) . '" class="jl-button jl-encourage-btn" aria-pressed="' . ( $mine ? 'true' : 'false' ) . '">'
			. esc_html( $mine ? __( 'Encouraged', 'jlife-challenges' ) : __( 'Encourage', 'jlife-challenges' ) ) . '</button></form>';
	}
	$count = (int) $e['count'];
	if ( $count > 0 ) {
		$names = implode( ', ', (array) $e['names'] );
		if ( (int) $e['more'] > 0 ) {
			/* translators: 1: list of first names, 2: how many more people. */
			$names = sprintf( __( '%1$s and %2$d more', 'jlife-challenges' ), $names, (int) $e['more'] );
		}
		/* translators: %d: number of people who encouraged this post. */
		$label = sprintf( _n( '%d person encouraged this', '%d people encouraged this', $count, 'jlife-challenges' ), $count );
		$out  .= '<details class="jl-encouragers"><summary>' . esc_html( $label ) . '</summary><p>' . esc_html( '' !== $names ? $names : $label ) . '</p></details>';
	}
	return $out . '</div>';
}

/**
 * "Your encouragements in groups you left" on /share: group names and counts,
 * each with a button that withdraws them. Nothing from the group is shown.
 *
 * @param int $user_id Person.
 * @return string Escaped HTML ('' when there is nothing to withdraw).
 */
function jlife_challenges_left_encourage_section( $user_id ) {
	$pc = jlife_challenges_participant_campaign( $user_id );
	if ( ! $pc ) {
		return '';
	}
	$rows = jlife_challenges_left_group_encouragements( $user_id, (int) $pc['campaign']['id'] );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag after a redirect.
	$done = isset( $_GET['unencouraged'] ) ? sanitize_key( wp_unslash( $_GET['unencouraged'] ) ) : '';
	$flag = 'ok' === $done ? '<p class="jl-ok" role="status">' . esc_html__( 'Your encouragements in that group were removed.', 'jlife-challenges' ) . '</p>' : '';
	if ( 'no' === $done ) {
		$flag = '<p class="jl-err" role="alert">' . esc_html( jlife_challenges_denied()->get_error_message() ) . '</p>';
	}
	if ( ! $rows ) {
		return '' === $flag ? '' : '<section class="jl-left-encourage">' . $flag . '</section>';
	}
	$out = '<section class="jl-left-encourage"><h2>' . esc_html__( 'Your encouragements in groups you left', 'jlife-challenges' ) . '</h2>' . $flag
		. '<p>' . esc_html__( 'Members of those groups can still see that you encouraged their posts. You can take your encouragements back.', 'jlife-challenges' ) . '</p>'
		. '<form method="post">' . wp_nonce_field( 'jlife_unencourage_old', '_jlife_unencourage', true, false ) . '<ul class="jl-passages">';
	foreach ( $rows as $r ) {
		// The group name only, no number: a count that drops would tell a leaver that someone there removed a post.
		$out .= '<li>' . esc_html( '' !== $r['group_name'] ? $r['group_name'] : __( 'A group', 'jlife-challenges' ) )
			. ' <button type="submit" name="jl_unencourage_group" value="' . esc_attr( (string) $r['group_id'] ) . '" class="jl-button">' . esc_html__( 'Remove my encouragements', 'jlife-challenges' ) . '</button></li>';
	}
	return $out . '</ul></form></section>';
}
