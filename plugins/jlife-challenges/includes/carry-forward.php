<?php
/**
 * Practice entries carry into the Marathon as drafts
 * (docs/challenges-engine-design.md §3e, #305).
 *
 * - Lazy: a draft is made when the person opens a day they have no entry for. An
 *   existing row, even an empty one, is never touched.
 * - Only the person's own submitted entry, from the campaign the #180 rollover
 *   recorded as the source, on the same site and reading plan.
 * - The draft gets its own copy of the photo. Group boxes are pre-ticked through
 *   the #182 plan-key map.
 * - Nothing is shared, scored or audited here: only Submit does that.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer; every query goes through the gate; WordPress has no API for them.

/**
 * The campaign this person's writing may carry from: a recorded #180 rollover
 * source of the destination (newest first) with the same reading plan, in which
 * the person has an active enrollment. Never guessed from a key or a date.
 *
 * @param int   $user_id  Participant.
 * @param array $campaign Destination campaign row.
 * @return array|null Source campaign row.
 */
function jlife_challenges_carry_source( $user_id, $campaign ) {
	global $wpdb;
	$t = jlife_challenges_table( 'audit_log' );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name from $wpdb->prefix.
	$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM {$t} WHERE action = 'campaign_rollover' AND object_type = 'campaign' AND campaign_id = %d ORDER BY id DESC", (int) $campaign['id'] ) );
	foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
		$source = $id === (int) $campaign['id'] ? null : jlife_challenges_get_campaign( $id );
		if ( $source && (string) $source['plan_id'] === (string) $campaign['plan_id'] && jlife_challenges_active_enrollment( $id, (int) $user_id ) ) {
			return $source;
		}
	}
	return null;
}

/**
 * The destination groups to pre-tick: those made (by rollover-groups, plan key
 * `g<source group id>`) from a group the source entry is shared to, in which the
 * person is an active member. A removed or hidden post ticks nothing.
 *
 * @param int $user_id     Author.
 * @param int $entry_id    Source entry.
 * @param int $campaign_id Destination campaign.
 * @return int[] Group IDs.
 */
function jlife_challenges_carry_groups( $user_id, $entry_id, $campaign_id ) {
	global $wpdb;
	$t = jlife_challenges_table( 'group_shares' );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name from $wpdb->prefix.
	$shared = (array) $wpdb->get_col( $wpdb->prepare( "SELECT group_id FROM {$t} WHERE entry_id = %d AND user_id = %d AND status IN ('shared', 'scheduled')", (int) $entry_id, (int) $user_id ) );
	$map    = jlife_challenges_rollover_groups_map( $campaign_id );
	$mapped = array();
	foreach ( $shared as $group_id ) {
		$key = 'g' . (int) $group_id;
		if ( isset( $map[ $key ] ) ) {
			$mapped[] = (int) $map[ $key ];
		}
	}
	return jlife_challenges_carry_own_groups( $user_id, $campaign_id, $mapped );
}

/**
 * Keep only the groups the person is an active member of in the campaign.
 *
 * @param int   $user_id     Participant.
 * @param int   $campaign_id Campaign.
 * @param mixed $group_ids   Group IDs.
 * @return int[]
 */
function jlife_challenges_carry_own_groups( $user_id, $campaign_id, $group_ids ) {
	$own = array_map( 'intval', array_column( jlife_challenges_active_memberships( (int) $campaign_id, (int) $user_id ), 'group_id' ) );
	return array_values( array_intersect( jlife_challenges_clean_group_ids( $group_ids ), $own ) );
}

/**
 * Make the carried draft for a day, if there is something to carry and the
 * person has no entry there yet.
 *
 * @param int    $user_id  Participant.
 * @param array  $campaign Destination campaign row.
 * @param string $day_key  Day.
 * @return bool Whether a draft was made.
 */
function jlife_challenges_carry_forward( $user_id, $campaign, $day_key ) {
	$user_id = (int) $user_id;
	$cid     = (int) $campaign['id'];
	$index   = jlife_challenges_day_index( $campaign, (string) $day_key );
	if ( $index < 1 || ! jlife_challenges_day_is_open( $campaign, $index ) || ! jlife_challenges_active_enrollment( $cid, $user_id ) || ! jlife_challenges_campaign_accepts_writes( $campaign ) ) {
		return false;
	}
	if ( jlife_challenges_find_entry( $user_id, $cid, $day_key ) ) {
		return false;
	}
	$source = jlife_challenges_carry_source( $user_id, $campaign );
	$from   = $source ? jlife_challenges_find_entry( $user_id, (int) $source['id'], $day_key ) : null;
	if ( ! $from || 'submitted' !== $from['status'] || ! jlife_challenges_can_read_entry( $user_id, $from ) ) {
		return false;
	}
	$body  = jlife_challenges_clean_text( $from['body'] );
	$photo = jlife_challenges_campaign_accepts_photos( $campaign ) && jlife_challenges_entry_has_photo( (int) $from['id'] ) ? jlife_challenges_entry_photo( (int) $from['id'] ) : null;
	if ( '' === $body && ! $photo ) {
		return false;
	}
	global $wpdb;
	$t   = jlife_challenges_table( 'soap_entries' );
	$now = current_time( 'mysql', true );
	// INSERT IGNORE on UNIQUE (user_id, campaign_id, day_key): a row another request made first is left exactly as it is.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name from $wpdb->prefix.
	$made = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$t} (user_id, campaign_id, day_key, body, status, revision, created, updated, carried_from, carried_untouched, carried_ticks) VALUES (%d, %d, %s, %s, 'draft', 0, %s, %s, %d, 1, %s)", $user_id, $cid, (string) $day_key, $body, $now, $now, (int) $from['id'], implode( ',', jlife_challenges_carry_groups( $user_id, (int) $from['id'], $cid ) ) ) );
	if ( 1 !== $made ) {
		return false;
	}
	$entry_id = (int) $wpdb->insert_id;
	if ( $photo && ! jlife_challenges_carry_photo( $photo, $entry_id, $user_id, $cid, (string) $day_key ) && '' === $body ) {
		$wpdb->delete( $t, array( 'id' => $entry_id ), array( '%d' ) ); // Nothing to show: the next view tries again.
		return false;
	}
	return true;
}

/**
 * Give a carried draft its own copy of the source photo (new files and row).
 *
 * @param array  $photo       Source entry photo row.
 * @param int    $entry_id    The new draft.
 * @param int    $user_id     Author.
 * @param int    $campaign_id Destination campaign.
 * @param string $day_key     Day.
 * @return bool Copied.
 */
function jlife_challenges_carry_photo( $photo, $entry_id, $user_id, $campaign_id, $day_key ) {
	$full  = jlife_challenges_photo_path( (string) $photo['file'] );
	$thumb = jlife_challenges_photo_path( (string) $photo['thumb'] );
	if ( '' === $full || '' === $thumb || ! is_file( $full ) || ! is_file( $thumb ) ) {
		return false;
	}
	$row = jlife_challenges_photo_store(
		'entry',
		array(
			'entry_id'    => (int) $entry_id,
			'share_id'    => 0,
			'user_id'     => (int) $user_id,
			'campaign_id' => (int) $campaign_id,
			'day_key'     => (string) $day_key,
		),
		(string) file_get_contents( $full ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a private local file, as in photos.php.
		(string) file_get_contents( $thumb ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a private local file, as in photos.php.
	);
	return ! is_wp_error( $row );
}

/**
 * The day view for a screen: on a page view (never a form post, where the
 * person's own text is on its way) of a day with no entry, first make the
 * carried draft if there is one.
 *
 * @param int         $user_id Participant.
 * @param string|null $day_key Day (null = today).
 * @return array See jlife_challenges_day_view().
 */
function jlife_challenges_screen_day_view( $user_id, $day_key = null ) {
	$view = jlife_challenges_day_view( $user_id, $day_key );
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only tells a form post from a page view; nothing is read from it.
	if ( 'active' === $view['state'] && ! $view['entry'] && ! isset( $_POST['jl_action'] ) && jlife_challenges_carry_forward( $user_id, $view['campaign'], $view['day_key'] ) ) {
		$view = jlife_challenges_day_view( $user_id, $day_key );
	}
	return $view;
}

/**
 * Is this a carried draft the person has not yet submitted?
 *
 * @param array|null $entry Entry row.
 * @return bool
 */
function jlife_challenges_is_carried_draft( $entry ) {
	return $entry && (int) ( $entry['carried_from'] ?? 0 ) > 0 && 'draft' === $entry['status'] && 0 === (int) $entry['revision'];
}

/**
 * The group boxes a carried draft shows ticked.
 *
 * @param array|null $entry Entry row.
 * @return int[]
 */
function jlife_challenges_carried_ticks( $entry ) {
	if ( ! jlife_challenges_is_carried_draft( $entry ) || '' === (string) $entry['carried_ticks'] ) {
		return array();
	}
	return jlife_challenges_clean_group_ids( explode( ',', (string) $entry['carried_ticks'] ) );
}

/**
 * The person wrote something else before they saw the carried draft (text kept
 * only on their device): take the carried photo and ticks away, so their own
 * writing wins. Only while the draft is untouched, so it never removes anything
 * they did to it. The text is replaced by the save that follows.
 *
 * @param int    $user_id     Author.
 * @param int    $campaign_id Campaign.
 * @param string $day_key     Day.
 * @return bool Whether a carried draft was dropped.
 */
function jlife_challenges_carry_discard( $user_id, $campaign_id, $day_key ) {
	$entry = jlife_challenges_can_write_entry( $user_id, $campaign_id ) ? jlife_challenges_find_entry( $user_id, $campaign_id, $day_key ) : null;
	if ( ! jlife_challenges_is_carried_draft( $entry ) || ! (int) $entry['carried_untouched'] || ! jlife_challenges_campaign_accepts_writes( (int) $campaign_id ) ) {
		return false;
	}
	jlife_challenges_delete_photos(
		array(
			'user_id'  => (int) $user_id,
			'entry_id' => (int) $entry['id'],
		)
	);
	global $wpdb;
	$wpdb->update(
		jlife_challenges_table( 'soap_entries' ),
		array(
			'body'              => '',
			'carried_from'      => 0,
			'carried_untouched' => 0,
			'carried_ticks'     => '',
		),
		array( 'id' => (int) $entry['id'] )
	);
	return true;
}

/**
 * Mark a carried draft as the person's own: they changed its photo.
 *
 * @param int $entry_id Entry.
 */
function jlife_challenges_carry_touched( $entry_id ) {
	global $wpdb;
	$wpdb->update( jlife_challenges_table( 'soap_entries' ), array( 'carried_untouched' => 0 ), array( 'id' => (int) $entry_id ), array( '%d' ), array( '%d' ) );
}
