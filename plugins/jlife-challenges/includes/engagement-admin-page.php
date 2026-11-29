<?php
/**
 * J-Life → Engagement: the organizer overview (#287 part 1,
 * docs/challenges-engine-design.md §4l).
 *
 * - `manage_options` only (organizers and site admins), through
 *   jlife_challenges_can_read_counts(). Everyone else gets no menu entry and a 403.
 * - Read-only, from data the plugin already keeps: enrollments, memberships, the
 *   score ledger and group shares. Nothing new is collected. Counts only: no names,
 *   no entry or share text, no email addresses, codes or tokens.
 * - One campaign at a time, so the practice and the official Marathon are never
 *   mixed. People are counted once each, however many groups they are in.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer; every query goes through the gate; WordPress has no API for them.

/**
 * Page slug.
 */
const JLIFE_CHALLENGES_ENGAGEMENT_PAGE = 'jlife-engagement';

add_action( 'admin_menu', 'jlife_challenges_engagement_admin_menu', 22 );

/**
 * Add J-Life → Engagement under the J-Life menu that the Reminders page creates.
 */
function jlife_challenges_engagement_admin_menu() {
	add_submenu_page( JLIFE_CHALLENGES_REMINDERS_PAGE, __( 'Engagement', 'jlife-challenges' ), __( 'Engagement', 'jlife-challenges' ), 'manage_options', JLIFE_CHALLENGES_ENGAGEMENT_PAGE, 'jlife_challenges_engagement_admin_page' );
}

/**
 * The campaign date (Y-m-d, campaign time) of a stored UTC time.
 *
 * @param array  $campaign Campaign row.
 * @param string $utc      'Y-m-d H:i:s' in UTC.
 * @return string
 */
function jlife_challenges_engagement_local_date( $campaign, $utc ) {
	return jlife_challenges_local_date( $campaign, new DateTimeImmutable( (string) $utc, new DateTimeZone( 'UTC' ) ) );
}

/**
 * The overview for one campaign: headline counts as of now and one row per
 * campaign week so far. Organizers only.
 *
 * Definitions (also shown on the page):
 * - people: active enrollments, one per person; solo = no active membership in an active group.
 * - reflections: score-ledger rows (one per person and reading day, on time or late),
 *   by reading day for the weeks and by the time they were sent for "past 7 days".
 * - shares: posts live in a group (status `shared`); scheduled read-ahead posts,
 *   hidden and withdrawn ones are left out. One post shared to two groups counts twice
 *   as a share and once as a person who shared.
 *
 * @param int $viewer_user_id Viewer.
 * @param int $campaign_id    Campaign.
 * @return array|WP_Error { campaign, as_of, totals: {...}, weeks: [ {...} ] }
 */
function jlife_challenges_engagement_overview( $viewer_user_id, $campaign_id ) {
	$campaign = jlife_challenges_get_campaign( $campaign_id );
	if ( ! jlife_challenges_can_read_counts( $viewer_user_id ) || ! $campaign ) {
		return jlife_challenges_denied();
	}
	global $wpdb;
	$cid = (int) $campaign['id'];
	$e   = jlife_challenges_table( 'enrollments' );
	$m   = jlife_challenges_table( 'group_members' );
	$g   = jlife_challenges_table( 'groups' );
	$l   = jlife_challenges_table( 'score_ledger' );
	$h   = jlife_challenges_table( 'group_shares' );

	$now       = jlife_challenges_now();
	$week_ago  = $now->modify( '-7 days' )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	$today     = jlife_challenges_current_day( $campaign, $now );
	$day_count = jlife_challenges_day_count( $campaign );
	$last_day  = jlife_challenges_local_date( $campaign, $now ) > (string) $campaign['end_date'] ? $day_count : $today; // A past campaign shows every week.

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables; names from $wpdb->prefix.
	$people = array_column( (array) $wpdb->get_results( $wpdb->prepare( "SELECT user_id, joined FROM {$e} WHERE campaign_id = %d AND status = 'active'", $cid ), ARRAY_A ), 'joined', 'user_id' );
	$member = (array) $wpdb->get_results( $wpdb->prepare( "SELECT m.user_id, m.group_id FROM {$m} m JOIN {$g} gr ON gr.id = m.group_id AND gr.status = 'active' WHERE m.campaign_id = %d AND m.status = 'active'", $cid ), ARRAY_A );
	$ledger = (array) $wpdb->get_results( $wpdb->prepare( "SELECT user_id, day_key, early, created FROM {$l} WHERE campaign_id = %d", $cid ), ARRAY_A );
	$shares = (array) $wpdb->get_results( $wpdb->prepare( "SELECT user_id, group_id, day_key, created FROM {$h} WHERE campaign_id = %d AND status = 'shared'", $cid ), ARRAY_A );
	// phpcs:enable

	$in_group    = array();
	$memberships = 0;
	$groups      = array();
	foreach ( $member as $r ) {
		if ( isset( $people[ $r['user_id'] ] ) ) {
			$in_group[ (int) $r['user_id'] ] = true;
			$groups[ (int) $r['group_id'] ]  = true;
			++$memberships;
		}
	}

	$weeks_so_far = $last_day > 0 ? (int) ceil( $last_day / 7 ) : 0;
	$weeks        = array();
	for ( $w = 1; $w <= $weeks_so_far; $w++ ) {
		$first       = ( $w - 1 ) * 7 + 1;
		$weeks[ $w ] = array(
			'week'        => $w,
			'from'        => jlife_challenges_day_date( $campaign, $first ),
			'to'          => jlife_challenges_day_date( $campaign, min( $w * 7, $day_count ) ),
			'joined'      => 0,
			'reflections' => 0,
			'reflectors'  => array(),
			'shares'      => 0,
			'sharers'     => array(),
		);
	}
	$week_of_day = static function ( $day_key ) use ( $campaign ) {
		$i = jlife_challenges_day_index( $campaign, $day_key );
		return $i > 0 ? (int) ceil( $i / 7 ) : 0;
	};

	$joined_7 = 0;
	foreach ( $people as $joined ) {
		if ( (string) $joined >= $week_ago ) {
			++$joined_7;
		}
		$i = jlife_challenges_days_between( (string) $campaign['start_date'], jlife_challenges_engagement_local_date( $campaign, (string) $joined ) ) + 1;
		$w = (int) ceil( max( 1, $i ) / 7 ); // Joined before day 1: counted in week 1.
		if ( isset( $weeks[ $w ] ) ) {
			++$weeks[ $w ]['joined'];
		}
	}

	$reflected = array();
	$active_7  = array();
	$early     = 0;
	foreach ( $ledger as $r ) {
		$u = (int) $r['user_id'];
		if ( ! isset( $people[ $u ] ) ) {
			continue;
		}
		$reflected[ $u ] = true;
		if ( (string) $r['created'] >= $week_ago ) {
			$active_7[ $u ] = true;
		}
		$early += (int) $r['early'];

		$w = $week_of_day( (string) $r['day_key'] );
		if ( isset( $weeks[ $w ] ) ) {
			++$weeks[ $w ]['reflections'];
			$weeks[ $w ]['reflectors'][ $u ] = true;
		}
	}

	$shares_7  = 0;
	$sharers_7 = array();
	$sharers   = array();
	foreach ( $shares as $r ) {
		$u = (int) $r['user_id'];
		if ( ! isset( $people[ $u ] ) ) {
			continue;
		}
		$sharers[ $u ] = true;
		if ( (string) $r['created'] >= $week_ago ) {
			++$shares_7;
			$sharers_7[ $u ] = true;
		}
		$w = $week_of_day( (string) $r['day_key'] );
		if ( isset( $weeks[ $w ] ) ) {
			++$weeks[ $w ]['shares'];
			$weeks[ $w ]['sharers'][ $u ] = true;
		}
	}

	$rows = array();
	foreach ( $weeks as $w ) {
		$w['reflectors'] = count( $w['reflectors'] );
		$w['sharers']    = count( $w['sharers'] );
		$rows[]          = $w;
	}

	return array(
		'campaign' => $campaign,
		'as_of'    => $now->setTimezone( new DateTimeZone( (string) $campaign['timezone'] ) )->format( 'Y-m-d H:i' ),
		'today'    => $today,
		'totals'   => array(
			'people'      => count( $people ),
			'solo'        => count( $people ) - count( $in_group ),
			'in_group'    => count( $in_group ),
			'memberships' => $memberships,
			'groups'      => count( $groups ),
			'joined_7'    => $joined_7,
			'reflected'   => count( $reflected ),
			'not_yet'     => count( $people ) - count( $reflected ),
			'active_7'    => count( $active_7 ),
			'read_ahead'  => $early,
			'sharers'     => count( $sharers ),
			'shares_7'    => $shares_7,
			'sharers_7'   => count( $sharers_7 ),
			'max_groups'  => jlife_challenges_max_groups(),
		),
		'weeks'    => $rows,
	);
}

/**
 * The page body. Counts only; escapes everything.
 *
 * @param array $view { campaigns, overview } (overview null when there is no campaign).
 * @return string Escaped HTML.
 */
function jlife_challenges_engagement_admin_html( array $view ) {
	$html = '<div class="wrap"><h1>' . esc_html__( 'Engagement', 'jlife-challenges' ) . '</h1>';
	if ( empty( $view['overview'] ) ) {
		return $html . '<p>' . esc_html__( 'There is no campaign yet.', 'jlife-challenges' ) . '</p></div>';
	}
	$o   = $view['overview'];
	$cid = (int) $o['campaign']['id'];
	$t   = $o['totals'];

	if ( count( $view['campaigns'] ) > 1 ) {
		$html .= '<form method="get" action="' . esc_url( get_admin_url( get_current_blog_id(), 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( JLIFE_CHALLENGES_ENGAGEMENT_PAGE ) . '">'
			. '<label for="jl-campaign">' . esc_html__( 'Campaign', 'jlife-challenges' ) . '</label> <select id="jl-campaign" name="campaign">';
		foreach ( $view['campaigns'] as $c ) {
			$html .= '<option value="' . (int) $c['id'] . '"' . selected( $cid, (int) $c['id'], false ) . '>' . esc_html( (string) $c['title'] ) . '</option>';
		}
		$html .= '</select> <button type="submit" class="button">' . esc_html__( 'Show', 'jlife-challenges' ) . '</button></form>';
	}

	$html .= '<h2>' . esc_html( (string) $o['campaign']['title'] ) . '</h2><p class="description">'
		/* translators: 1: date and time, 2: time zone name. */
		. esc_html( sprintf( __( 'As of %1$s (%2$s). Counts only: no names and no entries.', 'jlife-challenges' ), $o['as_of'], (string) $o['campaign']['timezone'] ) );
	if ( $o['today'] > 0 ) {
		/* translators: %d: campaign day number. */
		$html .= ' ' . esc_html( sprintf( __( 'Today is Day %d.', 'jlife-challenges' ), (int) $o['today'] ) );
	}
	$html .= '</p>';

	$people   = array(
		array( __( 'People in this campaign', 'jlife-challenges' ), $t['people'], __( 'Each person once, however many groups they are in.', 'jlife-challenges' ) ),
		array( __( 'Reading on their own', 'jlife-challenges' ), $t['solo'], __( 'In no group.', 'jlife-challenges' ) ),
		array( __( 'In at least one group', 'jlife-challenges' ), $t['in_group'], '' ),
		/* translators: %d: the most groups one person may be in. */
		array( __( 'Group memberships', 'jlife-challenges' ), $t['memberships'], sprintf( __( 'A person can be in up to %d groups, so this can be more than the people in groups.', 'jlife-challenges' ), (int) $t['max_groups'] ) ),
		array( __( 'Active groups with members', 'jlife-challenges' ), $t['groups'], '' ),
		array( __( 'Joined in the past 7 days', 'jlife-challenges' ), $t['joined_7'], '' ),
	);
	$reflect  = array(
		array( __( 'Have sent at least one reflection', 'jlife-challenges' ), $t['reflected'], '' ),
		array( __( 'Have not sent a reflection yet', 'jlife-challenges' ), $t['not_yet'], __( 'If this stays high, the first step may need to be simpler.', 'jlife-challenges' ) ),
		array( __( 'Sent a reflection in the past 7 days', 'jlife-challenges' ), $t['active_7'], '' ),
		array( __( 'Reflections sent ahead of the day', 'jlife-challenges' ), $t['read_ahead'], __( 'Group starters can read ahead. These are preparation, not that day\'s conversation.', 'jlife-challenges' ) ),
	);
	$sharing  = array(
		array( __( 'People who have shared with a group', 'jlife-challenges' ), $t['sharers'], '' ),
		array( __( 'Shares in the past 7 days', 'jlife-challenges' ), $t['shares_7'], __( 'One post shared to two groups counts twice here.', 'jlife-challenges' ) ),
		array( __( 'People who shared in the past 7 days', 'jlife-challenges' ), $t['sharers_7'], '' ),
	);
	$sections = array(
		array( __( 'People', 'jlife-challenges' ), $people ),
		array( __( 'Reflections', 'jlife-challenges' ), $reflect ),
		array( __( 'Sharing', 'jlife-challenges' ), $sharing ),
	);
	foreach ( $sections as list( $title, $rows ) ) {
		$html .= '<h3>' . esc_html( $title ) . '</h3><table class="widefat striped" style="max-width:720px"><tbody>';
		foreach ( $rows as $row ) {
			$html .= '<tr><th scope="row" style="width:40%">' . esc_html( $row[0] ) . '</th><td style="width:10%"><strong>' . (int) $row[1] . '</strong></td><td class="description">' . esc_html( $row[2] ) . '</td></tr>';
		}
		$html .= '</tbody></table>';
	}

	$html .= '<h2>' . esc_html__( 'Week by week', 'jlife-challenges' ) . '</h2>';
	if ( ! $o['weeks'] ) {
		$html .= '<p>' . esc_html__( 'The campaign has not started yet.', 'jlife-challenges' ) . '</p>';
	} else {
		$html .= '<table class="wp-list-table widefat striped" style="max-width:900px"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Week', 'jlife-challenges' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'New people', 'jlife-challenges' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'People who sent reflections', 'jlife-challenges' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Reflections', 'jlife-challenges' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'People who shared', 'jlife-challenges' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Shares', 'jlife-challenges' ) . '</th></tr></thead><tbody>';
		foreach ( $o['weeks'] as $w ) {
			/* translators: 1: week number, 2: first date, 3: last date. */
			$label = sprintf( __( 'Week %1$d · %2$s – %3$s', 'jlife-challenges' ), (int) $w['week'], jlife_challenges_format_date( $w['from'] ), jlife_challenges_format_date( $w['to'] ) );
			$html  .= '<tr><td>' . esc_html( $label ) . '</td><td>' . (int) $w['joined'] . '</td><td>' . (int) $w['reflectors'] . '</td><td>' . (int) $w['reflections'] . '</td><td>' . (int) $w['sharers'] . '</td><td>' . (int) $w['shares'] . '</td></tr>';
		}
		$html .= '</tbody></table><p class="description">' . esc_html__( 'Reflections and shares are counted by the reading day they belong to, so a week can still grow when people catch up. The current week is not finished yet.', 'jlife-challenges' ) . '</p>';
	}

	return $html . '<p class="description">' . esc_html__( 'These numbers show where people may need help or encouragement. They cannot measure faith or spiritual growth, and they are not a ranking.', 'jlife-challenges' ) . '</p></div>';
}

/**
 * The J-Life → Engagement page.
 */
function jlife_challenges_engagement_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to see this page.', 'jlife-challenges' ), '', array( 'response' => 403 ) );
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: chooses what to show and changes nothing.
	$campaign_id = isset( $_GET['campaign'] ) ? absint( $_GET['campaign'] ) : 0;
	$campaigns   = jlife_challenges_admin_campaigns();
	$chosen      = jlife_challenges_admin_default_campaign( $campaigns, $campaign_id );
	$overview    = $chosen ? jlife_challenges_engagement_overview( get_current_user_id(), (int) $chosen['id'] ) : null;
	echo jlife_challenges_engagement_admin_html( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped.
		array(
			'campaigns' => $campaigns,
			'overview'  => is_wp_error( $overview ) ? null : $overview,
		)
	);
}
