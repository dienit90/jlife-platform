<?php
/**
 * Progress, counts and the score export. Points only; never SOAP text,
 * email addresses or tokens (D5).
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer; every query goes through the gate; WordPress has no API for them.

/**
 * A participant's progress: total points and each day's status.
 *
 * @param int $viewer_user_id  Viewer (self or organizer).
 * @param int $subject_user_id Participant.
 * @param int $campaign_id     Campaign.
 * @return array|WP_Error { points, day_count, days: { d###: earned|late_no_point|removed_by_review }, types: { d###: text|photo } (what earned each day, #244) }
 */
function jlife_challenges_progress( $viewer_user_id, $subject_user_id, $campaign_id ) {
	$campaign = jlife_challenges_get_campaign( $campaign_id );
	if ( ! $campaign || ! jlife_challenges_can_read_progress( $viewer_user_id, $subject_user_id ) ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT day_key, points, status, submission_type FROM ' . jlife_challenges_table( 'score_ledger' ) . ' WHERE campaign_id = %d AND user_id = %d ORDER BY day_key', (int) $campaign_id, (int) $subject_user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	$days   = array();
	$types  = array();
	$points = 0;
	foreach ( $rows as $r ) {
		$days[ $r['day_key'] ]  = $r['status'];
		$types[ $r['day_key'] ] = $r['submission_type'];
		$points                += (int) $r['points'];
	}
	return array(
		'points'    => $points,
		'day_count' => jlife_challenges_day_count( $campaign ),
		'days'      => $days,
		'types'     => $types,
	);
}

/**
 * Membership history for a campaign: for each person with an active enrollment, the
 * groups they have been in, each with the campaign dates it covers. A membership covers
 * a date from its `joined_at` date (campaign time) up to, not including, its `left_at`
 * date; an active one has no end. Someone who left and came back has one row per group,
 * from their latest join. No gate: callers check the organizer first.
 *
 * @param array $campaign Campaign row.
 * @return array<int,array[]> User ID => list of { group_id, name, active_group, from, to ('' = still in) }.
 */
function jlife_challenges_membership_spans( $campaign ) {
	global $wpdb;
	$m = jlife_challenges_table( 'group_members' );
	$e = jlife_challenges_table( 'enrollments' );
	$g = jlife_challenges_table( 'groups' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables; names from $wpdb->prefix.
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT m.user_id, m.group_id, m.status, m.joined_at, m.left_at, g.name, g.status AS group_status FROM {$m} m JOIN {$e} e ON e.id = m.enrollment_id AND e.status = 'active' JOIN {$g} g ON g.id = m.group_id WHERE m.campaign_id = %d ORDER BY m.joined_at, m.id", (int) $campaign['id'] ), ARRAY_A );
	$utc  = new DateTimeZone( 'UTC' );
	$out  = array();
	foreach ( $rows as $r ) {
		$from = jlife_challenges_local_date( $campaign, new DateTimeImmutable( (string) $r['joined_at'], $utc ) );
		$to   = '';
		if ( 'active' !== $r['status'] ) {
			$to = empty( $r['left_at'] ) ? $from : jlife_challenges_local_date( $campaign, new DateTimeImmutable( (string) $r['left_at'], $utc ) );
		}
		$out[ (int) $r['user_id'] ][] = array(
			'group_id'     => (int) $r['group_id'],
			'name'         => (string) $r['name'],
			'active_group' => 'active' === $r['group_status'],
			'from'         => $from,
			'to'           => $to,
		);
	}
	return $out;
}

/**
 * The groups a person was in on a campaign date, from jlife_challenges_membership_spans().
 *
 * @param array  $spans       From jlife_challenges_membership_spans().
 * @param int    $user_id     Person.
 * @param string $date        Campaign date (Y-m-d).
 * @param bool   $active_only Only groups that are not disabled.
 * @return array<int,string> Group ID => name, in joining order.
 */
function jlife_challenges_groups_on_date( array $spans, $user_id, $date, $active_only = true ) {
	$out = array();
	foreach ( $spans[ (int) $user_id ] ?? array() as $s ) {
		if ( ( ! $active_only || $s['active_group'] ) && $s['from'] <= $date && ( '' === $s['to'] || $date < $s['to'] ) ) {
			$out[ $s['group_id'] ] = $s['name'];
		}
	}
	return $out;
}

/**
 * Per-day counts for a campaign, per group. Organizers only. Each day's results count
 * for the groups the person was in on that day (#287): a late joiner's earlier days stay
 * with their earlier groups (or solo), and someone who left keeps counting for the days
 * they were in. A person in several groups that day is counted once in each of them, and
 * a solo reader under group_id 0, so summing the rows double-counts: use the ledger for totals.
 *
 * @param int $viewer_user_id Viewer.
 * @param int $campaign_id    Campaign.
 * @return array|WP_Error rows of { day_key, group_id, submitted, points }
 */
function jlife_challenges_day_counts( $viewer_user_id, $campaign_id ) {
	$campaign = jlife_challenges_get_campaign( $campaign_id );
	if ( ! jlife_challenges_can_read_counts( $viewer_user_id ) || ! $campaign ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- custom table; name from $wpdb->prefix.
	$ledger = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, day_key, points FROM ' . jlife_challenges_table( 'score_ledger' ) . ' WHERE campaign_id = %d', (int) $campaign['id'] ), ARRAY_A );
	$spans  = jlife_challenges_membership_spans( $campaign );
	$counts = array();
	foreach ( $ledger as $r ) {
		$i    = jlife_challenges_day_index( $campaign, (string) $r['day_key'] );
		$gids = $i > 0 ? array_keys( jlife_challenges_groups_on_date( $spans, (int) $r['user_id'], jlife_challenges_day_date( $campaign, $i ) ) ) : array();
		foreach ( $gids ? $gids : array( 0 ) as $gid ) {
			$key = $r['day_key'] . '|' . sprintf( '%020d', $gid );
			if ( ! isset( $counts[ $key ] ) ) {
				$counts[ $key ] = array(
					'day_key'   => (string) $r['day_key'],
					'group_id'  => (int) $gid,
					'submitted' => 0,
					'points'    => 0,
				);
			}
			++$counts[ $key ]['submitted'];
			$counts[ $key ]['points'] += (int) $r['points'];
		}
	}
	ksort( $counts );
	return array_values( $counts );
}

/**
 * Score export rows for reconciliation and the prize: one row per
 * participant and day. `group` lists the groups the person was in on that day
 * ("A; B", #287), empty for a solo reader. No SOAP text, no email, no tokens. Organizers only; every
 * export is audited.
 *
 * @param int $viewer_user_id Viewer.
 * @param int $campaign_id    Campaign.
 * @return array|WP_Error rows of { user_id, name, group, day_key, points, status }
 */
function jlife_challenges_export_scores( $viewer_user_id, $campaign_id ) {
	$campaign = jlife_challenges_get_campaign( $campaign_id );
	if ( ! jlife_challenges_can_read_counts( $viewer_user_id ) || ! $campaign ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- custom table; name from $wpdb->prefix.
	$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, day_key, points, status FROM ' . jlife_challenges_table( 'score_ledger' ) . ' WHERE campaign_id = %d ORDER BY user_id, day_key', (int) $campaign['id'] ), ARRAY_A );
	$spans = jlife_challenges_membership_spans( $campaign );
	$out   = array();
	foreach ( $rows as $r ) {
		$u     = get_userdata( (int) $r['user_id'] );
		$i     = max( 1, jlife_challenges_day_index( $campaign, (string) $r['day_key'] ) );
		$out[] = array(
			'user_id' => (int) $r['user_id'],
			'name'    => $u ? $u->display_name : '',
			'group'   => implode( '; ', jlife_challenges_groups_on_date( $spans, (int) $r['user_id'], jlife_challenges_day_date( $campaign, $i ) ) ),
			'day_key' => $r['day_key'],
			'points'  => (int) $r['points'],
			'status'  => $r['status'],
		);
	}
	jlife_challenges_audit( $viewer_user_id, 'scores_exported', 'campaign', (int) $campaign_id, (int) $campaign_id, array( 'rows' => count( $out ) ) );
	return $out;
}
