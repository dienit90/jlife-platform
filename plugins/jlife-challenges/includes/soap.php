<?php
/**
 * SOAP entries and scoring (docs/challenges-engine-design.md §3, §3a).
 *
 * - An entry is ONE free text (#98), private to its author. Drafts save
 *   server-side. New entries start from the S/O/A/P heading template.
 * - Submitting saves the text first, then runs it through the campaign's
 *   scoring engine (scoring-engine.php) synchronously. If the engine passes
 *   it, the first passing submission for a campaign day writes the ledger row
 *   once (database UNIQUE key): 1 point if on time (D1), 0 with a reason if
 *   late (D2). If it doesn't, the text stays saved with no point and the
 *   reasons are returned; submitting again after editing can still earn it.
 *   Later edits keep a revision history and never change the ledger (D3), and
 *   a point is never taken back.
 * - Personal entries (campaign 0) are unscored, one per calendar day (P4).
 * - Never pre-filled with Bible text.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables are this plugin's data layer; every query goes through the gate; WordPress has no API for them.

const JLIFE_CHALLENGES_BODY_MAX   = 20000;
const JLIFE_CHALLENGES_LATE_RULE  = 'after_grace_window';
const JLIFE_CHALLENGES_DAY_FORMAT = '/^\d{4}-\d{2}-\d{2}$/';

/**
 * Normalize an entry's text: plain text, line breaks kept as "\n", trimmed, capped.
 *
 * @param mixed $text Raw text.
 * @return string
 */
function jlife_challenges_clean_text( $text ) {
	$text = sanitize_textarea_field( is_scalar( $text ) ? (string) $text : '' );
	$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
	return mb_substr( trim( $text ), 0, JLIFE_CHALLENGES_BODY_MAX );
}

/**
 * Resolve and check the day an entry belongs to.
 *
 * @param int         $campaign_id Campaign (0 = personal).
 * @param string|null $day_key     Requested day key (campaign: d###; personal: Y-m-d); null = today.
 * @param int|null    $user_id     Who asks (a day that has not opened is available only to an active group starter, #209).
 * @return array|WP_Error { campaign: ?array, day_key: string, index: int, ahead: bool }
 */
function jlife_challenges_resolve_day( $campaign_id, $day_key, $user_id = null ) {
	if ( 0 === (int) $campaign_id ) {
		$today = wp_date( 'Y-m-d', jlife_challenges_now()->getTimestamp() );
		$key   = null === $day_key ? $today : (string) $day_key;
		if ( ! preg_match( JLIFE_CHALLENGES_DAY_FORMAT, $key ) || $key > $today ) {
			return new WP_Error( 'jlife_day_invalid', __( 'That day is not available.', 'jlife-challenges' ) );
		}
		return array(
			'campaign' => null,
			'day_key'  => $key,
			'index'    => 0,
			'ahead'    => false,
		);
	}
	$campaign = jlife_challenges_get_campaign( $campaign_id );
	if ( ! $campaign ) {
		return jlife_challenges_denied();
	}
	$index = null === $day_key ? jlife_challenges_current_day( $campaign ) : jlife_challenges_day_index( $campaign, $day_key );
	// A day that has not opened is available only to an active starter of an active group (#209); everyone else keeps the reading-day rule.
	$ahead = $index >= 1 && ! jlife_challenges_day_is_open( $campaign, $index );
	if ( $index < 1 || ( $ahead && ( null === $user_id || ! jlife_challenges_can_read_ahead( (int) $user_id, $campaign ) ) ) ) {
		return new WP_Error( 'jlife_day_invalid', __( 'That day is not available.', 'jlife-challenges' ) );
	}
	return array(
		'campaign' => $campaign,
		'day_key'  => jlife_challenges_day_key( $index ),
		'index'    => $index,
		'ahead'    => $ahead,
	);
}

/**
 * Find an entry row by owner, campaign and day (no gate; internal).
 *
 * @param int    $user_id     Owner.
 * @param int    $campaign_id Campaign.
 * @param string $day_key     Day key.
 * @return array|null
 */
function jlife_challenges_find_entry( $user_id, $campaign_id, $day_key ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'soap_entries' ) . ' WHERE user_id = %d AND campaign_id = %d AND day_key = %s', (int) $user_id, (int) $campaign_id, (string) $day_key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	return $row ? $row : null;
}

/**
 * Create the entry row if missing (race-safe through the UNIQUE key).
 *
 * @param int    $user_id     Owner.
 * @param int    $campaign_id Campaign.
 * @param string $day_key     Day key.
 * @return array Entry row.
 */
function jlife_challenges_ensure_entry( $user_id, $campaign_id, $day_key ) {
	global $wpdb;
	$now = current_time( 'mysql', true );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; INSERT IGNORE relies on the UNIQUE key.
	$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . jlife_challenges_table( 'soap_entries' ) . " (user_id, campaign_id, day_key, body, status, revision, created, updated) VALUES (%d, %d, %s, '', 'draft', 0, %s, %s)", (int) $user_id, (int) $campaign_id, (string) $day_key, $now, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	return jlife_challenges_find_entry( $user_id, $campaign_id, $day_key );
}

/**
 * Save a draft (any text, even none). Only while the entry is a draft. A draft
 * is never shared, whatever else is on the form.
 *
 * @param int         $user_id     Author.
 * @param int         $campaign_id Campaign (0 = personal).
 * @param string|null $day_key     Day (null = today).
 * @param string      $text        The entry text.
 * @param int[]|null  $ticks       The group boxes ticked now, remembered only for a carried practice draft (#305, §3e); null = leave as they are.
 * @return int|WP_Error Entry ID.
 */
function jlife_challenges_save_draft( $user_id, $campaign_id, $day_key, $text, $ticks = null ) {
	if ( ! jlife_challenges_can_write_entry( $user_id, $campaign_id ) ) {
		return jlife_challenges_denied();
	}
	if ( ! jlife_challenges_campaign_accepts_writes( (int) $campaign_id ) ) {
		return jlife_challenges_campaign_closed_error();
	}
	$day = jlife_challenges_resolve_day( $campaign_id, $day_key, $user_id );
	if ( is_wp_error( $day ) ) {
		return $day;
	}
	$entry = jlife_challenges_ensure_entry( $user_id, $campaign_id, $day['day_key'] );
	if ( ! $entry ) {
		return new WP_Error( 'jlife_db', 'Could not save.' );
	}
	if ( 'draft' !== $entry['status'] ) {
		return new WP_Error( 'jlife_already_submitted', __( 'This entry is already submitted. Use Save changes instead.', 'jlife-challenges' ) );
	}
	global $wpdb;
	$clean = jlife_challenges_clean_text( $text );
	$set   = array(
		'body'    => $clean,
		'updated' => current_time( 'mysql', true ),
	);
	if ( (int) $entry['carried_from'] > 0 ) {
		if ( null !== $ticks ) {
			$set['carried_ticks'] = implode( ',', jlife_challenges_carry_own_groups( $user_id, (int) $campaign_id, $ticks ) );
		}
		if ( $clean !== (string) $entry['body'] || ( isset( $set['carried_ticks'] ) && $set['carried_ticks'] !== (string) $entry['carried_ticks'] ) ) {
			$set['carried_untouched'] = 0;
		}
	}
	$saved = $wpdb->update(
		jlife_challenges_table( 'soap_entries' ),
		$set,
		array(
			'id'     => (int) $entry['id'],
			'status' => 'draft',
		)
	);
	if ( false === $saved ) {
		return new WP_Error( 'jlife_db', 'Could not save.' );
	}
	if ( 0 === $saved ) {
		$current = jlife_challenges_find_entry( $user_id, $campaign_id, $day['day_key'] );
		if ( 'draft' !== ( $current['status'] ?? '' ) || ( $current['body'] ?? null ) !== $clean ) {
			return new WP_Error( 'jlife_already_submitted', __( 'This entry is already submitted. Use Save changes instead.', 'jlife-challenges' ) );
		}
	}
	return (int) $entry['id'];
}

/**
 * Submit an entry (or save changes to a submitted one): save the text, then
 * score it with the campaign's engine. Idempotent: repeating a submission never
 * creates a second point. An entry that doesn't pass is still saved.
 *
 * @param int         $user_id     Author.
 * @param int         $campaign_id Campaign (0 = personal).
 * @param string|null $day_key     Day (null = today).
 * @param string      $text        The entry text.
 * @return array|WP_Error { entry_id, day_key, revision, points, status, reason, first_submission, passes, reasons, engine, engine_version }
 */
function jlife_challenges_submit( $user_id, $campaign_id, $day_key, $text ) {
	if ( ! jlife_challenges_can_write_entry( $user_id, $campaign_id ) ) {
		return jlife_challenges_denied();
	}
	if ( ! jlife_challenges_campaign_accepts_writes( (int) $campaign_id ) ) {
		return jlife_challenges_campaign_closed_error();
	}
	$day = jlife_challenges_resolve_day( $campaign_id, $day_key, $user_id );
	if ( is_wp_error( $day ) ) {
		return $day;
	}
	$entry = jlife_challenges_ensure_entry( $user_id, $campaign_id, $day['day_key'] );
	if ( ! $entry ) {
		return new WP_Error( 'jlife_db', 'Could not save.' );
	}
	$clean    = jlife_challenges_clean_text( $text );
	$now      = current_time( 'mysql', true );
	$revision = (int) $entry['revision'] + 1;
	$table    = jlife_challenges_table( 'soap_entries' );

	// 1. Save the text first, whatever the engine says.
	global $wpdb;
	$wpdb->update(
		$table,
		array(
			'body'              => $clean,
			'revision'          => $revision,
			'updated'           => $now,
			// A carried practice draft (#305) is the person's own from here: its pre-ticks end with the first Submit.
			'carried_untouched' => 0,
			'carried_ticks'     => '',
		),
		array( 'id' => (int) $entry['id'] )
	);
	$wpdb->insert(
		jlife_challenges_table( 'soap_revisions' ),
		array(
			'entry_id' => (int) $entry['id'],
			'revision' => $revision,
			'body'     => $clean,
			'saved'    => $now,
		)
	);

	// 2. Then score it, synchronously.
	$score = jlife_challenges_score_entry(
		$clean,
		array(
			'campaign' => $day['campaign'],
			'day_key'  => $day['day_key'],
			'index'    => $day['index'],
			'ahead'    => $day['ahead'],
		)
	);
	// A typed text that passes is a text point. Only when it does not, a photo that is stored and complete (and a campaign that accepts photos) is a photo point (#244). Choosing a file never gets here: only this Submit decides.
	$type = 'text';
	if ( ! $score['passes'] && $day['campaign'] && jlife_challenges_campaign_accepts_photos( $day['campaign'] ) && jlife_challenges_entry_has_photo( (int) $entry['id'] ) ) {
		$type  = 'photo';
		$score = array(
			'passes'  => true,
			'reasons' => array(),
			'engine'  => JLIFE_CHALLENGES_PHOTO_ENGINE,
			'version' => '1',
		);
	}
	$first = $score['passes'] && 'draft' === $entry['status'];
	if ( $score['passes'] ) {
		$wpdb->update(
			$table,
			array_merge(
				array( 'status' => 'submitted' ),
				$first ? array( 'submitted' => $now ) : array()
			),
			array( 'id' => (int) $entry['id'] )
		);
	}

	$result = array(
		'entry_id'         => (int) $entry['id'],
		'day_key'          => $day['day_key'],
		'revision'         => $revision,
		'points'           => 0,
		'status'           => 'unscored',
		'reason'           => '',
		'first_submission' => $first,
		'passes'           => $score['passes'],
		'reasons'          => $score['reasons'],
		'engine'           => $score['engine'],
		'engine_version'   => $score['version'],
		'submission_type'  => $type,
	);
	if ( $day['campaign'] ) {
		$ledger = $score['passes']
			? jlife_challenges_record_score( $day['campaign'], $user_id, $day['index'], (int) $entry['id'], $score, $day['ahead'], $type )
			: jlife_challenges_ledger_row( (int) $day['campaign']['id'], $user_id, $day['day_key'] );
		if ( $ledger ) {
			$result = array_merge( $result, $ledger );
		}
	}
	return $result;
}

/**
 * The day's ledger row for a participant, as { points, status, reason }, or null.
 *
 * @param int    $campaign_id Campaign.
 * @param int    $user_id     Participant.
 * @param string $day_key     Day key.
 * @return array|null
 */
function jlife_challenges_ledger_row( $campaign_id, $user_id, $day_key ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT points, status, reason, submission_type FROM ' . jlife_challenges_table( 'score_ledger' ) . ' WHERE campaign_id = %d AND user_id = %d AND day_key = %s', (int) $campaign_id, (int) $user_id, (string) $day_key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	return $row ? array(
		'points'          => (int) $row['points'],
		'status'          => (string) $row['status'],
		'reason'          => (string) $row['reason'],
		'submission_type' => (string) $row['submission_type'],
	) : null;
}

/**
 * Write the day's ledger row once (UNIQUE campaign/user/day) and return it. The
 * row records which scoring engine and version passed the entry. It is only
 * ever added: a later submission or engine never changes or removes it.
 *
 * @param array  $campaign Campaign row.
 * @param int    $user_id  Participant.
 * @param int    $index    Day index.
 * @param int    $entry_id Entry ID.
 * @param array  $score    Engine result ({ engine, version }).
 * @param bool   $ahead    The day had not opened yet (an authorized starter, #209): on time by definition; only "early" and the whole hours before it opens are recorded, never text.
 * @param string $type     What earned the day: text (the typed words passed the engine) or photo (#244). Written once with the row and never inferred later.
 * @return array|null { points, status, reason }; null for a closed campaign (no row is written).
 */
function jlife_challenges_record_score( $campaign, $user_id, $index, $entry_id, $score, $ahead = false, $type = 'text' ) {
	if ( ! jlife_challenges_campaign_accepts_writes( $campaign ) ) {
		return null;
	}
	global $wpdb;
	$ahead   = (bool) $ahead && ! jlife_challenges_day_is_open( $campaign, $index );
	$on_time = $ahead || jlife_challenges_is_on_time( $campaign, $index );
	$day_key = jlife_challenges_day_key( $index );
	$hours   = $ahead ? jlife_challenges_hours_before_release( $campaign, $index ) : 0;
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- custom table; name from $wpdb->prefix; INSERT IGNORE relies on the UNIQUE key.
	$wpdb->query(
		$wpdb->prepare(
			'INSERT IGNORE INTO ' . jlife_challenges_table( 'score_ledger' ) . " (campaign_id, user_id, day_key, entry_id, points, status, reason, source, engine, engine_version, submission_type, early, early_hours, created) VALUES (%d, %d, %s, %d, %d, %s, %s, 'platform', %s, %s, %s, %d, %d, %s)",
			(int) $campaign['id'],
			(int) $user_id,
			$day_key,
			(int) $entry_id,
			$on_time ? 1 : 0,
			$on_time ? 'earned' : 'late_no_point',
			$on_time ? '' : JLIFE_CHALLENGES_LATE_RULE,
			(string) $score['engine'],
			(string) $score['version'],
			'photo' === $type ? 'photo' : 'text',
			$ahead ? 1 : 0,
			$hours,
			current_time( 'mysql', true )
		)
	);
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	$row = jlife_challenges_ledger_row( (int) $campaign['id'], $user_id, $day_key );
	return $row ? $row : array(
		'points' => 0,
		'status' => '',
		'reason' => '',
	);
}

/**
 * Read an entry by ID. Author only; anything else looks like "not found".
 *
 * @param int $viewer_user_id Viewer.
 * @param int $entry_id       Entry ID.
 * @return array|WP_Error
 */
function jlife_challenges_get_entry( $viewer_user_id, $entry_id ) {
	global $wpdb;
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'soap_entries' ) . ' WHERE id = %d', (int) $entry_id ), ARRAY_A );
	// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
	if ( ! $row || ! jlife_challenges_can_read_entry( $viewer_user_id, $row ) ) {
		return jlife_challenges_denied();
	}
	return $row;
}

/**
 * The viewer's own entry for a day, or null if none yet.
 *
 * @param int         $user_id     Author.
 * @param int         $campaign_id Campaign (0 = personal).
 * @param string|null $day_key     Day (null = today).
 * @return array|null|WP_Error
 */
function jlife_challenges_get_my_entry( $user_id, $campaign_id, $day_key = null ) {
	if ( ! jlife_challenges_can_write_entry( $user_id, $campaign_id ) ) {
		return jlife_challenges_denied();
	}
	$day = jlife_challenges_resolve_day( $campaign_id, $day_key, $user_id );
	if ( is_wp_error( $day ) ) {
		return $day;
	}
	return jlife_challenges_find_entry( $user_id, $campaign_id, $day['day_key'] );
}
