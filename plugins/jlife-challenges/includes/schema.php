<?php
/**
 * Custom tables for the Bible Marathon engine (docs/challenges-engine-design.md §2).
 *
 * Uniqueness that protects scoring and privacy is enforced by the database:
 * one enrollment per person per campaign, one membership per person per group,
 * one entry per person per day, one ledger row per person per day, one share per
 * entry per group.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_CHALLENGES_DB_VERSION = '16';

/**
 * Table name helper.
 *
 * @param string $name Short name, e.g. 'soap_entries'.
 * @return string
 */
function jlife_challenges_table( $name ) {
	global $wpdb;
	return $wpdb->prefix . 'jlife_' . $name;
}

/**
 * Create or upgrade the engine's tables (idempotent).
 */
function jlife_challenges_install_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$c = $wpdb->get_charset_collate();
	$t = 'jlife_challenges_table';

	dbDelta(
		'CREATE TABLE ' . $t( 'campaigns' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_key VARCHAR(64) NOT NULL,
			plan_id VARCHAR(100) NOT NULL,
			title VARCHAR(200) NOT NULL,
			start_date DATE NOT NULL,
			end_date DATE NOT NULL,
			timezone VARCHAR(64) NOT NULL,
			grace_days TINYINT(3) UNSIGNED NOT NULL DEFAULT 1,
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			scoring_engine VARCHAR(40) NOT NULL DEFAULT 'soap-regex',
			accepts_photos TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			created DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY campaign_key (campaign_key)
		) {$c};"
	);

	dbDelta(
		'CREATE TABLE ' . $t( 'groups' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			name VARCHAR(100) NOT NULL,
			invite_hash CHAR(64) NOT NULL DEFAULT '',
			invite_expires DATETIME NULL,
			invite_secret VARCHAR(200) NULL DEFAULT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			started_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY campaign (campaign_id),
			KEY invite_hash (invite_hash),
			KEY started_by (started_by, campaign_id)
		) {$c};"
	);

	dbDelta(
		'CREATE TABLE ' . $t( 'enrollments' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			group_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			age_band VARCHAR(10) NOT NULL DEFAULT 'adult',
			guardian_consent DATETIME NULL,
			consent_version VARCHAR(20) NOT NULL DEFAULT '',
			consented DATETIME NULL,
			joined DATETIME NOT NULL,
			left_at DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY campaign_user (campaign_id, user_id),
			KEY group_status (group_id, status)
		) {$c};"
	);

	// Group membership (#112, D14 changed): a participant is solo (no active row)
	// or in up to jlife_challenges_max_groups() groups per campaign. The enrollment
	// above stays one per person per campaign; its group_id column is retired
	// (kept, default 0, read only by the one-time migration; see upgrade.php).
	dbDelta(
		'CREATE TABLE ' . $t( 'group_members' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			enrollment_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			group_id BIGINT(20) UNSIGNED NOT NULL,
			role VARCHAR(20) NOT NULL DEFAULT 'member',
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			joined_at DATETIME NOT NULL,
			left_at DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY group_user (group_id, user_id),
			KEY user_campaign (user_id, campaign_id, status),
			KEY campaign_status (campaign_id, status),
			KEY enrollment (enrollment_id)
		) {$c};"
	);

	dbDelta(
		'CREATE TABLE ' . $t( 'soap_entries' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			campaign_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			day_key VARCHAR(20) NOT NULL,
			body LONGTEXT NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			revision INT(10) UNSIGNED NOT NULL DEFAULT 0,
			submitted DATETIME NULL,
			created DATETIME NOT NULL,
			updated DATETIME NOT NULL,
			carried_from BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			carried_untouched TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			carried_ticks VARCHAR(191) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY user_campaign_day (user_id, campaign_id, day_key),
			KEY campaign_day (campaign_id, day_key)
		) {$c};"
	);

	dbDelta(
		'CREATE TABLE ' . $t( 'soap_revisions' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			entry_id BIGINT(20) UNSIGNED NOT NULL,
			revision INT(10) UNSIGNED NOT NULL,
			body LONGTEXT NOT NULL,
			saved DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY entry (entry_id)
		) {$c};"
	);

	dbDelta(
		'CREATE TABLE ' . $t( 'score_ledger' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			day_key VARCHAR(20) NOT NULL,
			entry_id BIGINT(20) UNSIGNED NOT NULL,
			points TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL,
			reason VARCHAR(100) NOT NULL DEFAULT '',
			source VARCHAR(20) NOT NULL DEFAULT 'platform',
			engine VARCHAR(40) NOT NULL DEFAULT '',
			engine_version VARCHAR(20) NOT NULL DEFAULT '',
			submission_type VARCHAR(10) NOT NULL DEFAULT 'text',
			early TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			early_hours SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
			created DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY campaign_user_day (campaign_id, user_id, day_key),
			KEY campaign_day (campaign_id, day_key)
		) {$c};"
	);

	dbDelta(
		'CREATE TABLE ' . $t( 'group_shares' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			entry_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			group_id BIGINT(20) UNSIGNED NOT NULL,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			day_key VARCHAR(20) NOT NULL,
			body LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'shared',
			advance TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			starter TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			incarnation INT(10) UNSIGNED NOT NULL DEFAULT 1,
			hidden_reason VARCHAR(200) NOT NULL DEFAULT '',
			content_hash VARCHAR(40) NOT NULL DEFAULT '',
			edited DATETIME NULL,
			created DATETIME NOT NULL,
			updated DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY entry_group (entry_id, group_id),
			KEY group_status (group_id, status)
		) {$c};"
	);

	// Encouragement on group shares (#298): one row per person per post, bound to
	// the post's incarnation (share IDs are reused). No text; see encouragements.php.
	dbDelta(
		'CREATE TABLE ' . $t( 'share_encouragements' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			share_id BIGINT(20) UNSIGNED NOT NULL,
			incarnation INT(10) UNSIGNED NOT NULL DEFAULT 1,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			group_id BIGINT(20) UNSIGNED NOT NULL,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			created DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY share_user (share_id, user_id),
			KEY user_campaign (user_id, campaign_id),
			KEY campaign (campaign_id)
		) {$c};"
	);

	// Replies on group shares (#298 Slice 2): one level, group-visible, bound to the
	// post's incarnation. client_key makes a repeated form submission a no-op
	// (UNIQUE user + key); status 'hidden' is for organizer moderation and 'deleted'
	// is a tombstone with no text (the key stays used). See replies.php.
	dbDelta(
		'CREATE TABLE ' . $t( 'share_replies' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			share_id BIGINT(20) UNSIGNED NOT NULL,
			incarnation INT(10) UNSIGNED NOT NULL DEFAULT 1,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			group_id BIGINT(20) UNSIGNED NOT NULL,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			body TEXT NOT NULL,
			client_key CHAR(32) NOT NULL,
			status VARCHAR(10) NOT NULL DEFAULT 'visible',
			hidden_reason VARCHAR(200) NOT NULL DEFAULT '',
			created DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY user_key (user_id, client_key),
			KEY share_incarnation (share_id, incarnation),
			KEY user_campaign (user_id, campaign_id),
			KEY campaign (campaign_id)
		) {$c};"
	);

	// Reports on group posts and replies (#298 Slice 2 part 2): the item's ID and
	// the posting and content version it was made against, never a copy of the
	// text. One report per person per item version (UNIQUE). See reports.php.
	dbDelta(
		'CREATE TABLE ' . $t( 'content_reports' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			kind VARCHAR(10) NOT NULL,
			item_id BIGINT(20) UNSIGNED NOT NULL,
			share_id BIGINT(20) UNSIGNED NOT NULL,
			incarnation INT(10) UNSIGNED NOT NULL DEFAULT 1,
			version VARCHAR(19) NOT NULL DEFAULT '',
			group_id BIGINT(20) UNSIGNED NOT NULL,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			author_id BIGINT(20) UNSIGNED NOT NULL,
			reporter_id BIGINT(20) UNSIGNED NOT NULL,
			reason VARCHAR(1000) NOT NULL DEFAULT '',
			status VARCHAR(10) NOT NULL DEFAULT 'open',
			resolved_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			resolved_at DATETIME NULL,
			created DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY reporter_item (reporter_id, kind, item_id, incarnation, version),
			KEY status_created (status, created),
			KEY item (kind, item_id),
			KEY author (author_id),
			KEY campaign (campaign_id)
		) {$c};"
	);

	// Photos of handwritten reflections (#244): one private draft photo per entry
	// (kind 'entry') and one frozen copy per group share (kind 'share'). The files
	// live outside the Media Library under random names (see photos.php); a row
	// holds only those names, never a path.
	dbDelta(
		'CREATE TABLE ' . $t( 'photos' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			kind VARCHAR(10) NOT NULL DEFAULT 'entry',
			entry_id BIGINT(20) UNSIGNED NOT NULL,
			share_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			day_key VARCHAR(20) NOT NULL,
			file CHAR(32) NOT NULL,
			thumb CHAR(32) NOT NULL,
			bytes INT(10) UNSIGNED NOT NULL DEFAULT 0,
			created DATETIME NOT NULL,
			updated DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY kind_entry_share (kind, entry_id, share_id),
			KEY user (user_id),
			KEY campaign (campaign_id),
			KEY share (share_id)
		) {$c};"
	);

	// Daily reading reminder choices (#63 Phase B). One row per person per
	// campaign, written only by the person (or an organizer for them). No email
	// address here: sending looks it up from the account at send time.
	dbDelta(
		'CREATE TABLE ' . $t( 'reminder_prefs' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			opted_in DATETIME NULL,
			opted_out DATETIME NULL,
			consent_version VARCHAR(20) NOT NULL DEFAULT '',
			locale VARCHAR(10) NOT NULL DEFAULT 'en_US',
			updated DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY campaign_user (campaign_id, user_id)
		) {$c};"
	);

	// Daily reminder send log and queue (#63 Phase B, part 2). One row per person
	// per campaign day: the UNIQUE key is the duplicate guard. Only IDs, a status,
	// counters, times and a fixed error class: no email address, subject, body or
	// raw error text.
	dbDelta(
		'CREATE TABLE ' . $t( 'reminder_sends' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			campaign_id BIGINT(20) UNSIGNED NOT NULL,
			day_key VARCHAR(20) NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'queued',
			attempts TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
			next_attempt DATETIME NOT NULL,
			last_error_class VARCHAR(40) NULL,
			created DATETIME NOT NULL,
			updated DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY campaign_day_user (campaign_id, day_key, user_id),
			KEY status_due (status, next_attempt),
			KEY user (user_id)
		) {$c};"
	);

	dbDelta(
		'CREATE TABLE ' . $t( 'audit_log' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			actor_user_id BIGINT(20) UNSIGNED NOT NULL,
			action VARCHAR(50) NOT NULL,
			object_type VARCHAR(30) NOT NULL,
			object_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			campaign_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			detail TEXT NOT NULL,
			created DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY campaign (campaign_id),
			KEY object (object_type, object_id)
		) {$c};"
	);

	// Ask the Pastors (#249): private Bible questions, kept apart from entries, shares and scores. No retention job; see questions.php.
	dbDelta(
		'CREATE TABLE ' . $t( 'bible_questions' ) . " (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			campaign_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			day_key VARCHAR(20) NOT NULL DEFAULT '',
			reference VARCHAR(100) NOT NULL DEFAULT '',
			body TEXT NOT NULL,
			minor TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'new',
			pastor_note TEXT NOT NULL,
			created DATETIME NOT NULL,
			status_changed DATETIME NOT NULL,
			status_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY user_created (user_id, campaign_id, created),
			KEY status_id (status, id),
			KEY campaign (campaign_id)
		) {$c};"
	);

	// Move rows written before the single-text entry (#98) into the new column,
	// and enrollments' single group into membership rows (#112), then record the
	// version. Both are idempotent.
	jlife_challenges_upgrade_data();
	jlife_challenges_upgrade_memberships();
	update_option( 'jlife_challenges_db_version', JLIFE_CHALLENGES_DB_VERSION, false );
}

add_action( 'plugins_loaded', 'jlife_challenges_maybe_upgrade' );

/**
 * DB version 15 (#330): extend, never shorten. For every active group with a
 * stored code that is still valid, the code's expiry moves to the end of its
 * campaign (jlife_challenges_invite_expiry_for_campaign()) when that is later.
 * A code is never rotated, and these are left alone: revoked codes (empty
 * hash), expired codes (so nothing is revived), codes with no expiry, longer
 * expiries, and disabled groups. Idempotent: a second run finds nothing to
 * extend. One audit row with counts only (never a name or code), written only
 * when something changed.
 *
 * Failure is reported, not swallowed: a failed SELECT or a failed UPDATE
 * returns a WP_Error (after auditing any rows already extended), so the caller
 * keeps the stored version and the next request runs it again. An UPDATE that
 * matches no row is not a failure: the row changed after it was read (a reset,
 * a revoke, a disabled group), and that newer state is left alone.
 *
 * @return array|WP_Error { examined: int, extended: int, skipped: int } Counts, or the failure.
 */
function jlife_challenges_upgrade_invite_expiry() {
	global $wpdb;
	$groups    = jlife_challenges_table( 'groups' );
	$campaigns = jlife_challenges_table( 'campaigns' );
	$now       = jlife_challenges_now_mysql();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables; names from $wpdb->prefix.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT g.id, g.invite_hash, g.invite_expires, c.end_date, c.timezone FROM {$groups} g INNER JOIN {$campaigns} c ON c.id = g.campaign_id WHERE g.status = 'active' AND g.invite_hash <> '' AND g.invite_expires IS NOT NULL AND g.invite_expires >= %s", $now ), ARRAY_A );
	if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
		return new WP_Error( 'jlife_upgrade_failed', 'Invite expiry upgrade: could not read groups.' );
	}
	$extended = 0;
	$skipped  = 0;
	$failed   = false;
	foreach ( $rows as $row ) {
		$end = jlife_challenges_invite_expiry_for_campaign( $row );
		if ( null === $end || $end <= (string) $row['invite_expires'] ) {
			continue;
		}
		// Only the row as it was read, and only while active: a code replaced, revoked or disabled meanwhile is left alone.
		$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table; the guarded write is the migration.
			$groups,
			array( 'invite_expires' => $end ),
			array(
				'id'             => (int) $row['id'],
				'status'         => 'active',
				'invite_hash'    => (string) $row['invite_hash'],
				'invite_expires' => (string) $row['invite_expires'],
			),
			array( '%s' ),
			array( '%d', '%s', '%s', '%s' )
		);
		if ( false === $done ) {
			$failed = true;
			break;
		}
		if ( $done > 0 ) {
			++$extended;
		} else {
			++$skipped;
		}
	}
	$counts = array(
		'examined' => count( $rows ),
		'extended' => $extended,
		'skipped'  => $skipped,
	);
	if ( $extended > 0 || $failed ) {
		jlife_challenges_audit( 0, 'invite_expiry_extended', 'system', 0, 0, $counts + array( 'failed' => $failed ? 1 : 0 ) );
	}
	if ( $failed ) {
		return new WP_Error( 'jlife_upgrade_failed', 'Invite expiry upgrade: a write failed; it will run again.' );
	}
	return $counts;
}

/**
 * Upgrade an already-installed site on its first request after a deploy (the
 * activation hook doesn't run again). Sites without the version option are
 * left to activation.
 *
 * A data step that fails stops the upgrade before the tables and the stored
 * version change, releases the lock and logs (no names, no codes), so the next
 * request tries again; the steps are idempotent.
 */
function jlife_challenges_maybe_upgrade() {
	$installed = get_option( 'jlife_challenges_db_version' );
	if ( false === $installed || version_compare( (string) $installed, JLIFE_CHALLENGES_DB_VERSION, '>=' ) ) {
		return;
	}
	// One request upgrades; a stale lock (a crashed upgrade) expires after a minute.
	$held = (int) get_option( 'jlife_challenges_upgrading', 0 );
	if ( $held > time() - MINUTE_IN_SECONDS ) {
		return;
	}
	update_option( 'jlife_challenges_upgrading', time(), false );
	// v15 (#330) first: on failure nothing below runs, the version stays, and the next request tries again.
	if ( version_compare( (string) $installed, '15', '<' ) ) {
		$step = jlife_challenges_upgrade_invite_expiry();
		if ( is_wp_error( $step ) ) {
			delete_option( 'jlife_challenges_upgrading' );
			error_log( 'jlife-challenges: upgrade to DB version ' . JLIFE_CHALLENGES_DB_VERSION . ' stopped: ' . $step->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operator signal; counts only.
			return;
		}
	}
	jlife_challenges_install_tables();
	// A deploy may add a route (v5: /unsubscribe/); regenerate the rewrite rules on the next request.
	delete_option( 'rewrite_rules' );
	// v16 (#330 PR 2): groups.invite_secret, added by dbDelta above: a nullable encrypted copy of the current invite code (invite-secret.php). Existing rows stay NULL: their codes keep working through the unchanged hash, nothing rotates, and their starters get the one-time replacement prompt. Rollover groups can be backfilled from the codes file (`wp jlife group backfill-invites`). Runs for sites at v14 and v15 alike; a rerun changes nothing.
	// v15 (#330): invite codes last until the campaign end. The step above extends still-valid codes of active groups to 23:59:59 of the campaign's end_date (its own timezone) only when that is later: never shortened, never rotated, and expired, revoked, disabled and no-expiry groups are not touched. No table or column changes. One audit row with counts only. Runs for sites at v13 and at v14 (#333 already deployed).
	// v11 (#298 Slice 2): group_shares.content_hash and .edited (empty/NULL on existing rows, so nothing shows as edited until its content really changes; on such a row only a text change counts the first time, since its photo was never recorded) and the share_replies table are added by dbDelta above. Reply stays off until an organizer switches it on.
	// v14 (#333): group_shares.starter, added by dbDelta above: 1 when the author was the active starter of that group when they shared. Existing rows default to 0 and are NOT backfilled (owner review): a historical same-day share by a starter stays an ordinary post, while released advance shares (advance = 1) keep showing as starter thoughts exactly as before.
	// v13 (#305): soap_entries.carried_from / carried_untouched / carried_ticks, added by dbDelta above; 0/'' on every existing entry, so none counts as carried.
	// v12 (#298 Slice 2 part 2): the content_reports table, added by dbDelta above. Nothing to migrate.
	// v10 (#298): group_shares.incarnation (default 1: every existing post is its first posting) and the share_encouragements table are added by dbDelta above. Nothing existing changes, and Encourage stays off until an organizer switches it on.
	// v9 (#249): the bible_questions table is added by dbDelta above and the /ask/ route needs the rewrite flush just above. Nothing existing changes, and the feature stays off until an administrator switches it on.
	// v8 (#244): campaigns.accepts_photos (default 0: every existing campaign stays text-only), score_ledger.submission_type (default 'text': every existing point was typed) and the photos table are added by dbDelta above; and the /photo/ route needs the rewrite flush just above.
	// v7 (#209): score_ledger.early / early_hours and group_shares.advance are added by dbDelta above; existing rows default to 0, so nothing already shared or scored changes.
	// v6: the reminder cron event (the activation hook does not run on a deploy).
	jlife_challenges_reminders_schedule();
	delete_option( 'jlife_challenges_upgrading' );
}
