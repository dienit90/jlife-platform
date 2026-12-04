<?php
/**
 * Invite codes last until the campaign ends (#330, under #323): the expiry
 * helper and its date/time boundaries, the starter and organizer paths, the
 * extend-only migration, and the fail-closed reset. Written before the code.
 * Test data is fake (.test) only; no real tokens.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.Security.NonceVerification, WordPress.DB.DirectDatabaseQuery -- tests drive the handlers with crafted requests and read the plugin's own tables.

/**
 * Invite expiry tests.
 */
class Test_Invite_Expiry extends Jlife_Challenges_TestCase {

	/**
	 * The query filter that makes invite writes fail, while one is set.
	 *
	 * @var callable|null
	 */
	private $fault = null;

	/**
	 * Clean request state and any query fault.
	 */
	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		$this->heal();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * A campaign in a given timezone, ending on a given date.
	 *
	 * @param string $end_date Y-m-d.
	 * @param string $tz       Timezone.
	 * @return int Campaign ID.
	 */
	private function campaign_in( $end_date, $tz ) {
		$id = jlife_challenges_create_campaign(
			$this->u['organizer'],
			array(
				'campaign_key' => 'exp-' . wp_generate_password( 6, false ),
				'plan_id'      => 'rpl-life-and-teachings-of-jesus-2026',
				'title'        => 'Expiry test',
				'start_date'   => '2026-12-20',
				'end_date'     => $end_date,
				'timezone'     => $tz,
				'status'       => 'active',
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * A group row.
	 *
	 * @param int $group_id Group.
	 * @return array
	 */
	private function group( $group_id ) {
		return jlife_challenges_get_group( $group_id );
	}

	/**
	 * Audit rows for an action.
	 *
	 * @param string $action Action.
	 * @return array[]
	 */
	private function audits( $action ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ) . ' WHERE action = %s ORDER BY id', $action ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}

	/**
	 * A fresh adult, solo in the base campaign.
	 *
	 * @return int
	 */
	private function adult() {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertIsInt( jlife_challenges_enroll_solo( $id, $this->campaign, 'adult' ) );
		return $id;
	}

	/**
	 * Make the next write to the groups table's invite columns fail (a DB error) or change no rows.
	 *
	 * @param string $mode 'error' (the query fails) or 'noop' (it matches no row).
	 */
	private function break_invite_writes( $mode ) {
		$groups      = jlife_challenges_table( 'groups' );
		$this->fault = static function ( $sql ) use ( $mode, $groups ) {
			if ( 0 === strpos( ltrim( $sql ), 'UPDATE `' . $groups . '`' ) && false !== strpos( $sql, 'invite_hash' ) ) {
				return 'error' === $mode ? 'UPDATE jlife_no_such_table SET x = 1' : 'UPDATE `' . $groups . '` SET name = name WHERE id = -1';
			}
			return $sql;
		};
		add_filter( 'query', $this->fault );
	}

	/**
	 * Let invite writes work again.
	 */
	private function heal() {
		if ( $this->fault ) {
			remove_filter( 'query', $this->fault );
			$this->fault = null;
		}
	}

	/**
	 * The helper: 23:59:59 on the end date in the campaign's timezone, as UTC.
	 */
	public function test_campaign_end_is_the_last_second_of_end_date_in_the_campaign_timezone() {
		$la = $this->campaign_in( '2027-04-02', 'America/Los_Angeles' ); // PDT, UTC-7.
		$this->assertSame( '2027-04-03 06:59:59', jlife_challenges_invite_expiry_for_campaign( jlife_challenges_get_campaign( $la ) ) );
		$nz = $this->campaign_in( '2027-04-02', 'Pacific/Auckland' ); // NZDT until Apr 4: UTC+13.
		$this->assertSame( '2027-04-02 10:59:59', jlife_challenges_invite_expiry_for_campaign( jlife_challenges_get_campaign( $nz ) ) );
		$vn = $this->campaign_in( '2027-04-02', 'Asia/Ho_Chi_Minh' ); // UTC+7, no DST.
		$this->assertSame( '2027-04-02 16:59:59', jlife_challenges_invite_expiry_for_campaign( jlife_challenges_get_campaign( $vn ) ) );
		$utc = $this->campaign_in( '2027-04-02', 'UTC' );
		$this->assertSame( '2027-04-02 23:59:59', jlife_challenges_invite_expiry_for_campaign( jlife_challenges_get_campaign( $utc ) ) );
		// Winter: Pacific is UTC-8.
		$winter = $this->campaign_in( '2027-02-01', 'America/Los_Angeles' );
		$this->assertSame( '2027-02-02 07:59:59', jlife_challenges_invite_expiry_for_campaign( jlife_challenges_get_campaign( $winter ) ) );
	}

	/**
	 * A code works through 23:59:59 local on the end date and not from the next local midnight (a non-UTC timezone).
	 */
	public function test_code_is_valid_until_the_end_of_the_end_date_local_time_and_not_after() {
		foreach ( array( 'America/Los_Angeles', 'Pacific/Auckland', 'Asia/Ho_Chi_Minh' ) as $tz ) {
			$cid  = $this->campaign_in( '2027-04-02', $tz );
			$g    = jlife_challenges_create_group( $this->u['organizer'], $cid, 'Boundary ' . $tz );
			$code = $g['invite_code'];
			$zone = new DateTimeZone( $tz );
			$last = new DateTimeImmutable( '2027-04-02 23:59:00', $zone );
			$this->set_now( $last->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) );
			$this->assertNotNull( jlife_challenges_group_for_invite( $code ), "{$tz}: valid at 23:59 local on the end date" );
			$this->assertNotNull( jlife_challenges_joinable_group_for_invite( $code ), "{$tz}: joinable at 23:59 local on the end date" );
			$sec = new DateTimeImmutable( '2027-04-02 23:59:59', $zone );
			$this->set_now( $sec->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) );
			$this->assertNotNull( jlife_challenges_group_for_invite( $code ), "{$tz}: valid on the last second" );
			$next = new DateTimeImmutable( '2027-04-03 00:00:00', $zone );
			$this->set_now( $next->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) );
			$this->assertNull( jlife_challenges_group_for_invite( $code ), "{$tz}: invalid from local midnight after the end date" );
			$this->assertNull( jlife_challenges_joinable_group_for_invite( $code ), "{$tz}: not joinable after the end date" );
		}
	}

	/**
	 * Starting a group and making a new code as the starter both last until the campaign ends, not 60 days.
	 */
	public function test_starter_start_and_reset_expire_at_campaign_end() {
		$u   = $this->adult();
		$r   = jlife_challenges_start_group( $u, 'Tuesday friends' );
		$end = jlife_challenges_invite_expiry_for_campaign( $this->campaign_row() );
		$this->assertSame( '2027-04-03 06:59:59', $end );
		$this->assertSame( $end, $this->group( $r['id'] )['invite_expires'], 'start' );
		$new = jlife_challenges_reset_invite( $u, $r['id'] );
		$this->assertIsString( $new );
		$this->assertSame( $end, $this->group( $r['id'] )['invite_expires'], 'starter reset' );
		$this->assertNull( jlife_challenges_group_for_invite( $r['invite_code'] ), 'the old code stops' );
		// Still valid long after the old 60-day limit (Day 1 + 90 days).
		$this->set_now( '2027-03-20 18:00:00' );
		$this->assertNotNull( jlife_challenges_group_for_invite( $new ) );
	}

	/**
	 * An organizer's reset and a group made by an organizer default to the campaign end; a chosen number of days still works.
	 */
	public function test_organizer_paths_default_to_campaign_end_and_an_explicit_choice_still_works() {
		$end  = jlife_challenges_invite_expiry_for_campaign( $this->campaign_row() );
		$code = jlife_challenges_reset_invite( $this->u['organizer'], $this->g['g1'] );
		$this->assertIsString( $code );
		$this->assertSame( $end, $this->group( $this->g['g1'] )['invite_expires'] );
		$made = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Organizer made' );
		$this->assertSame( $end, $this->group( $made['id'] )['invite_expires'] );

		$this->assertIsString( jlife_challenges_reset_invite( $this->u['organizer'], $this->g['g1'], 14 ) );
		$this->assertEqualsWithDelta( $this->now->getTimestamp() + 14 * DAY_IN_SECONDS, strtotime( $this->group( $this->g['g1'] )['invite_expires'] . ' UTC' ), 5, 'an explicit 14 days is kept' );
	}

	/**
	 * The /group new-code handler stores the campaign-end expiry too.
	 */
	public function test_the_group_screen_new_code_uses_campaign_end() {
		$u = $this->adult();
		$g = jlife_challenges_start_group( $u, 'Mine' );
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'groups' ), array( 'invite_expires' => '2026-12-25 00:00:00' ), array( 'id' => $g['id'] ) );
		wp_set_current_user( $u );
		$_POST    = array(
			'jl_group_action' => 'reset',
			'jl_reset_token'  => 'tokreset',
			'jl_group_id'     => $g['id'],
			'_jlife_group'    => wp_create_nonce( 'jlife_group_manage' ),
		);
		$_REQUEST = $_POST;
		$r        = jlife_challenges_handle_manage_post( $u );
		$this->assertSame( '', $r['error'] );
		$this->assertSame( jlife_challenges_invite_expiry_for_campaign( $this->campaign_row() ), $this->group( $g['id'] )['invite_expires'] );
	}

	/**
	 * Migration: a valid, active, earlier-expiring code is extended to the campaign end.
	 */
	public function test_migration_extends_valid_codes_and_nothing_else() {
		global $wpdb;
		$t   = jlife_challenges_table( 'groups' );
		$end = jlife_challenges_invite_expiry_for_campaign( $this->campaign_row() );

		$valid     = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Valid', 60 );
		$longer    = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Longer', 60 );
		$expired   = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Expired', 60 );
		$revoked   = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Revoked', 60 );
		$disabled  = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Disabled', 60 );
		$noexpiry  = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'No expiry', 60 );
		$other     = $this->campaign_in( '2027-06-30', 'Asia/Ho_Chi_Minh' );
		$elsewhere = jlife_challenges_create_group( $this->u['organizer'], $other, 'Other campaign', 60 );

		$wpdb->update( $t, array( 'invite_expires' => '2027-02-05 00:00:00' ), array( 'id' => $valid['id'] ) );
		$wpdb->update( $t, array( 'invite_expires' => '2027-05-01 00:00:00' ), array( 'id' => $longer['id'] ) );
		$wpdb->update( $t, array( 'invite_expires' => '2026-12-10 00:00:00' ), array( 'id' => $expired['id'] ) ); // Before "now" (Dec 20).
		$wpdb->update(
			$t,
			array(
				'invite_hash'    => '',
				'invite_expires' => null,
			),
			array( 'id' => $revoked['id'] )
		);
		$wpdb->update( $t, array( 'invite_expires' => '2027-02-05 00:00:00' ), array( 'id' => $disabled['id'] ) );
		$this->assertTrue( jlife_challenges_disable_group( $this->u['organizer'], $disabled['id'] ) );
		$wpdb->update( $t, array( 'invite_expires' => null ), array( 'id' => $noexpiry['id'] ) );
		$wpdb->update( $t, array( 'invite_expires' => '2027-03-01 00:00:00' ), array( 'id' => $elsewhere['id'] ) );

		$before = array(
			'longer'  => $this->group( $longer['id'] ),
			'valid'   => $this->group( $valid['id'] ),
			'revoked' => $this->group( $revoked['id'] ),
		);

		$counts = jlife_challenges_upgrade_invite_expiry();
		$this->assertSame( 2, $counts['extended'], 'the valid one, and the other-campaign one' );

		$this->assertSame( $end, $this->group( $valid['id'] )['invite_expires'], 'extended' );
		$this->assertSame( $before['valid']['invite_hash'], $this->group( $valid['id'] )['invite_hash'], 'never rotated' );
		$this->assertSame( '2027-05-01 00:00:00', $this->group( $longer['id'] )['invite_expires'], 'a later expiry is never shortened' );
		$this->assertSame( '2026-12-10 00:00:00', $this->group( $expired['id'] )['invite_expires'], 'an expired code is not revived' );
		$this->assertNull( jlife_challenges_group_for_invite( $expired['invite_code'] ) );
		$this->assertSame( '', $this->group( $revoked['id'] )['invite_hash'], 'a revoked code stays revoked' );
		$this->assertNull( $this->group( $revoked['id'] )['invite_expires'] );
		$this->assertSame( '2027-02-05 00:00:00', $this->group( $disabled['id'] )['invite_expires'], 'a disabled group is untouched' );
		$this->assertNull( $this->group( $noexpiry['id'] )['invite_expires'], 'no expiry stays no expiry' );
		$this->assertSame( '2027-06-30 16:59:59', $this->group( $elsewhere['id'] )['invite_expires'], "that campaign's own timezone and end" );
		$this->assertSame( $before['longer']['invite_hash'], $this->group( $longer['id'] )['invite_hash'] );

		// The existing code still joins.
		$this->assertNotNull( jlife_challenges_group_for_invite( $valid['invite_code'] ) );

		// Idempotent: a second run changes nothing and writes no second audit row.
		$snapshot = $wpdb->get_results( "SELECT id, invite_hash, invite_expires, status FROM {$t} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB
		$again    = jlife_challenges_upgrade_invite_expiry();
		$this->assertSame( 0, $again['extended'] );
		$this->assertSame( $snapshot, $wpdb->get_results( "SELECT id, invite_hash, invite_expires, status FROM {$t} ORDER BY id", ARRAY_A ), 'nothing changed' ); // phpcs:ignore WordPress.DB
		$rows = $this->audits( 'invite_expiry_extended' );
		$this->assertCount( 1, $rows, 'one audit row' );
		$detail = json_decode( (string) $rows[0]['detail'], true );
		$this->assertSame( array( 'extended' => 2 ), array_intersect_key( $detail, array( 'extended' => 1 ) ) );
		foreach ( $detail as $what => $n ) {
			$this->assertIsInt( $n, "audit {$what} is a count" );
		}
		$this->assertStringNotContainsString( $valid['invite_code'], (string) $rows[0]['detail'] );
	}

	/**
	 * The upgrade step runs the migration from maybe_upgrade, once, for a site below the new version:
	 * at v13, and at v14 (#333 already deployed, so the invite step must not be skipped).
	 *
	 * @dataProvider installed_versions
	 *
	 * @param string $installed The stored version before the deploy.
	 */
	public function test_maybe_upgrade_runs_the_migration_once( $installed ) {
		global $wpdb;
		$t     = jlife_challenges_table( 'groups' );
		$valid = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Valid', 60 );
		$wpdb->update( $t, array( 'invite_expires' => '2027-02-05 00:00:00' ), array( 'id' => $valid['id'] ) );
		update_option( 'jlife_challenges_db_version', $installed, false );
		delete_option( 'jlife_challenges_upgrading' );
		jlife_challenges_maybe_upgrade();
		$this->assertSame( jlife_challenges_invite_expiry_for_campaign( $this->campaign_row() ), $this->group( $valid['id'] )['invite_expires'] );
		$this->assertSame( JLIFE_CHALLENGES_DB_VERSION, get_option( 'jlife_challenges_db_version' ) );
		$this->assertSame( '16', JLIFE_CHALLENGES_DB_VERSION );
		$wpdb->update( $t, array( 'invite_expires' => '2027-02-05 00:00:00' ), array( 'id' => $valid['id'] ) );
		jlife_challenges_maybe_upgrade();
		$this->assertSame( '2027-02-05 00:00:00', $this->group( $valid['id'] )['invite_expires'], 'a site already at the version is not migrated again' );
	}

	/**
	 * A failed database write returns an error, keeps the old code and expiry, and writes no audit row.
	 *
	 * @dataProvider failure_modes
	 *
	 * @param string $mode 'error' or 'noop'.
	 */
	public function test_a_failed_write_fails_closed( $mode ) {
		$u     = $this->adult();
		$g     = jlife_challenges_start_group( $u, 'Mine' );
		$old   = $this->group( $g['id'] );
		$audit = count( $this->audits( 'invite_reset' ) );
		$this->break_invite_writes( $mode );
		global $wpdb;
		$wpdb->suppress_errors( true );
		$r = jlife_challenges_reset_invite( $u, $g['id'] );
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertWPError( $r );
		$this->assertSame( 'jlife_invite_save_failed', $r->get_error_code() );
		$this->assertNotSame( '', $r->get_error_message() );
		$new = $this->group( $g['id'] );
		$this->assertSame( $old['invite_hash'], $new['invite_hash'], 'the old hash is untouched' );
		$this->assertSame( $old['invite_expires'], $new['invite_expires'], 'the old expiry is untouched' );
		$this->assertCount( $audit, $this->audits( 'invite_reset' ), 'no invite_reset audit row' );
		$this->assertNotNull( jlife_challenges_group_for_invite( $g['invite_code'] ), 'the old code still works' );
		$joiner = self::factory()->user->create();
		$this->assertIsInt( jlife_challenges_join_with_code( $joiner, $g['invite_code'], 'adult' ), 'and still joins' );
	}

	/**
	 * Failure modes: a DB error, and an update that changes no row.
	 *
	 * @return array<string, array>
	 */
	public function failure_modes() {
		return array(
			'db error' => array( 'error' ),
			'no row'   => array( 'noop' ),
		);
	}

	/**
	 * An organizer's failed reset and a failed group creation also return the error, with no code.
	 */
	public function test_organizer_failure_returns_the_error_and_no_code() {
		global $wpdb;
		$old    = $this->group( $this->g['g1'] );
		$groups = jlife_challenges_table( 'groups' );
		$rows   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$groups}" ); // phpcs:ignore WordPress.DB
		$resets = count( $this->audits( 'invite_reset' ) );
		$this->break_invite_writes( 'error' );
		$wpdb->suppress_errors( true );
		$r = jlife_challenges_reset_invite( $this->u['organizer'], $this->g['g1'] );
		$c = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Never gets a code' );
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertWPError( $r );
		$this->assertWPError( $c, 'create_group does not report a code that was not stored' );
		$this->assertSame( $rows, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$groups}" ), 'and leaves no group without a code' ); // phpcs:ignore WordPress.DB
		$this->assertSame( $old['invite_hash'], $this->group( $this->g['g1'] )['invite_hash'] );
		$this->assertCount( $resets, $this->audits( 'invite_reset' ), 'no invite_reset audit row' );
	}

	/**
	 * Starting a group whose code cannot be stored fails as a whole: no half-made group, no slot used, nothing shown.
	 */
	public function test_start_group_with_a_failed_code_write_leaves_nothing_behind() {
		global $wpdb;
		$u      = $this->adult();
		$groups = jlife_challenges_table( 'groups' );
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$groups}" ); // phpcs:ignore WordPress.DB
		$resets = count( $this->audits( 'invite_reset' ) );
		$this->break_invite_writes( 'error' );
		$wpdb->suppress_errors( true );
		$r = jlife_challenges_start_group( $u, 'Half made' );
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertWPError( $r );
		$this->assertSame( 'jlife_invite_save_failed', $r->get_error_code() );
		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$groups}" ), 'the group row is gone' ); // phpcs:ignore WordPress.DB
		$this->assertSame( array(), jlife_challenges_active_memberships( $this->campaign, $u ), 'no membership left' );
		$this->assertSame( 0, jlife_challenges_started_count( $u, $this->campaign ), 'no start slot used' );
		$this->assertCount( $resets, $this->audits( 'invite_reset' ), 'no invite_reset audit row' );
		$this->assertCount( 1, $this->audits( 'group_discarded' ), 'the take-back is audited' );
		// Trying again works.
		$again = jlife_challenges_start_group( $u, 'Half made' );
		$this->assertIsArray( $again );
		$this->assertNotNull( jlife_challenges_group_for_invite( $again['invite_code'] ) );
	}

	/**
	 * The /group handlers show the error and never a code when the write fails (start and new code).
	 */
	public function test_group_handlers_show_the_error_and_no_code_on_a_failed_write() {
		global $wpdb;
		$u      = $this->adult();
		$g      = jlife_challenges_start_group( $u, 'Existing' );
		$resets = count( $this->audits( 'invite_reset' ) );
		wp_set_current_user( $u );

		// New code.
		$_POST    = array(
			'jl_group_action' => 'reset',
			'jl_reset_token'  => 'tokreset',
			'jl_group_id'     => $g['id'],
			'_jlife_group'    => wp_create_nonce( 'jlife_group_manage' ),
		);
		$_REQUEST = $_POST;
		$this->break_invite_writes( 'error' );
		$wpdb->suppress_errors( true );
		$r = jlife_challenges_handle_manage_post( $u );
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertSame( '', $r['body'], 'no reveal page' );
		$this->assertNotSame( '', $r['error'] );
		$this->assertStringNotContainsString( 'jl-code', $r['body'] );
		$this->assertNotNull( jlife_challenges_group_for_invite( $g['invite_code'] ), 'the old code still works' );
		$this->assertCount( $resets, $this->audits( 'invite_reset' ), 'no invite_reset audit row' );

		// Start.
		$u2 = $this->adult();
		wp_set_current_user( $u2 );

		$_POST    = array(
			'jl_group_action' => 'start',
			'jl_group_name'   => 'Second try',
			'jl_start_token'  => 'tokfail',
			'_jlife_group'    => wp_create_nonce( 'jlife_group_manage' ),
		);
		$_REQUEST = $_POST;
		$this->break_invite_writes( 'error' );
		$wpdb->suppress_errors( true );
		$s = jlife_challenges_handle_manage_post( $u2 );
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertSame( '', $s['body'] );
		$this->assertNotSame( '', $s['error'] );
		$this->assertSame( 'Second try', $s['start_name'], 'what was typed is kept' );
		$this->assertFalse( get_transient( 'jlife_chal_start_tok_tokfail' ), 'the form token is not spent, so retry works' );
		$this->assertSame( array(), jlife_challenges_active_memberships( $this->campaign, $u2 ) );
	}

	/**
	 * Other groups are unchanged by a reset, start or migration.
	 */
	public function test_other_groups_are_unchanged() {
		$other = $this->group( $this->g['g2'] );
		$u     = $this->adult();
		jlife_challenges_start_group( $u, 'Mine' );
		jlife_challenges_reset_invite( $this->u['organizer'], $this->g['g1'] );
		$this->assertSame( $other['invite_hash'], $this->group( $this->g['g2'] )['invite_hash'] );
		$this->assertSame( $other['invite_expires'], $this->group( $this->g['g2'] )['invite_expires'] );
	}

	/**
	 * Stored versions a deployed site can have before this upgrade.
	 *
	 * @return array[]
	 */
	public function installed_versions() {
		return array(
			'before #333' => array( '13' ),
			'after #333'  => array( '14' ),
		);
	}

	/**
	 * Two groups whose codes are still valid but end before the campaign does.
	 *
	 * @return int[] Group IDs.
	 */
	private function two_short_codes() {
		global $wpdb;
		$t   = jlife_challenges_table( 'groups' );
		$ids = array();
		foreach ( array( 'Short A', 'Short B' ) as $name ) {
			$g = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, $name, 60 );
			$wpdb->update( $t, array( 'invite_expires' => '2027-02-05 00:00:00' ), array( 'id' => $g['id'] ) );
			$ids[] = (int) $g['id'];
		}
		return $ids;
	}

	/**
	 * Make the migration's UPDATEs (they set invite_expires guarded by the hash) fail from the Nth on.
	 *
	 * @param int    $from 1-based UPDATE that fails first.
	 * @param string $mode 'error' or 'noop'.
	 */
	private function break_migration_updates( $from, $mode = 'error' ) {
		$groups      = jlife_challenges_table( 'groups' );
		$seen        = 0;
		$this->fault = static function ( $sql ) use ( $from, $mode, $groups, &$seen ) {
			if ( 0 === strpos( ltrim( $sql ), 'UPDATE `' . $groups . '` SET `invite_expires`' ) ) {
				++$seen;
				if ( $seen >= $from ) {
					return 'error' === $mode ? 'UPDATE jlife_no_such_table SET x = 1' : 'UPDATE `' . $groups . '` SET name = name WHERE id = -1';
				}
			}
			return $sql;
		};
		add_filter( 'query', $this->fault );
	}

	/**
	 * A failed read returns an error; maybe_upgrade then keeps the version, releases the lock, and a later request finishes.
	 */
	public function test_a_failed_read_stops_the_upgrade_and_it_is_retried() {
		$ids         = $this->two_short_codes();
		$groups      = jlife_challenges_table( 'groups' );
		$this->fault = static function ( $sql ) use ( $groups ) {
			return ( 0 === strpos( ltrim( $sql ), 'SELECT g.id, g.invite_hash' ) ) ? 'SELECT * FROM jlife_no_such_table' : $sql;
		};
		add_filter( 'query', $this->fault );
		global $wpdb;
		$wpdb->suppress_errors( true );
		$this->assertWPError( jlife_challenges_upgrade_invite_expiry() );
		update_option( 'jlife_challenges_db_version', '14', false );
		delete_option( 'jlife_challenges_upgrading' );
		jlife_challenges_maybe_upgrade();
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertSame( '14', get_option( 'jlife_challenges_db_version' ), 'the version is not advanced' );
		$this->assertFalse( get_option( 'jlife_challenges_upgrading' ), 'the lock is released' );
		$this->assertSame( '2027-02-05 00:00:00', $this->group( $ids[0] )['invite_expires'] );
		// The next request finishes the job.
		jlife_challenges_maybe_upgrade();
		$this->assertSame( JLIFE_CHALLENGES_DB_VERSION, get_option( 'jlife_challenges_db_version' ) );
		$end = jlife_challenges_invite_expiry_for_campaign( $this->campaign_row() );
		$this->assertSame( $end, $this->group( $ids[0] )['invite_expires'] );
		$this->assertSame( $end, $this->group( $ids[1] )['invite_expires'] );
	}

	/**
	 * A write that fails part-way: the first group is extended, the run reports failure, the version
	 * stays, and the rerun extends the rest; a third run changes nothing.
	 */
	public function test_a_failed_write_part_way_is_reported_and_the_rerun_finishes() {
		global $wpdb;
		$ids = $this->two_short_codes();
		$end = jlife_challenges_invite_expiry_for_campaign( $this->campaign_row() );
		$this->break_migration_updates( 2 );
		update_option( 'jlife_challenges_db_version', '14', false );
		delete_option( 'jlife_challenges_upgrading' );
		$wpdb->suppress_errors( true );
		jlife_challenges_maybe_upgrade();
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertSame( '14', get_option( 'jlife_challenges_db_version' ), 'a failed write does not advance the version' );
		$extended = array_filter(
			$ids,
			function ( $id ) use ( $end ) {
				return $this->group( $id )['invite_expires'] === $end;
			}
		);
		$this->assertCount( 1, $extended, 'partial progress is kept (and is safe: extend-only)' );
		$rows = $this->audits( 'invite_expiry_extended' );
		$this->assertCount( 1, $rows );
		$detail = json_decode( (string) $rows[0]['detail'], true );
		$this->assertSame( 1, $detail['failed'] );
		$this->assertSame( 1, $detail['extended'] );

		jlife_challenges_maybe_upgrade();
		$this->assertSame( JLIFE_CHALLENGES_DB_VERSION, get_option( 'jlife_challenges_db_version' ) );
		foreach ( $ids as $id ) {
			$this->assertSame( $end, $this->group( $id )['invite_expires'] );
		}
		$again = jlife_challenges_upgrade_invite_expiry();
		$this->assertSame( 0, $again['extended'], 'idempotent' );
	}

	/**
	 * An update that matches no row (the group changed after it was read) is skipped, not a failure.
	 */
	public function test_a_row_changed_meanwhile_is_skipped_not_failed() {
		$this->two_short_codes();
		$this->break_migration_updates( 1, 'noop' );
		$r = jlife_challenges_upgrade_invite_expiry();
		$this->heal();
		$this->assertIsArray( $r );
		$this->assertSame( 0, $r['extended'] );
		$this->assertSame( 2, $r['skipped'] );
	}

	/**
	 * A group disabled after the migration read it is not extended (the update requires active).
	 */
	public function test_the_update_requires_an_active_group() {
		global $wpdb;
		$ids         = $this->two_short_codes();
		$groups      = jlife_challenges_table( 'groups' );
		$target      = $ids[0];
		$this->fault = static function ( $sql ) use ( $groups, $target ) {
			global $wpdb;
			static $done = false;
			if ( ! $done && 0 === strpos( ltrim( $sql ), 'UPDATE `' . $groups . '` SET `invite_expires`' ) ) {
				$done = true;
				// Simulate an organizer disabling the group between the read and the write.
				$wpdb->query( $wpdb->prepare( "UPDATE {$groups} SET status = 'disabled' WHERE id = %d", $target ) ); // phpcs:ignore WordPress.DB
			}
			return $sql;
		};
		add_filter( 'query', $this->fault );
		$r = jlife_challenges_upgrade_invite_expiry();
		$this->heal();
		$this->assertIsArray( $r );
		$this->assertSame( '2027-02-05 00:00:00', $this->group( $target )['invite_expires'], 'not extended once disabled' );
	}

	/**
	 * If taking a half-made group back fails, the caller is told so (not "nothing was created"),
	 * the leftovers are made harmless, the slot is freed and the failure is audited.
	 */
	public function test_a_failed_take_back_is_reported_and_made_harmless() {
		global $wpdb;
		$u      = $this->adult();
		$groups = jlife_challenges_table( 'groups' );
		$this->break_invite_writes( 'error' );
		$inner       = $this->fault;
		$this->fault = static function ( $sql ) use ( $inner, $groups ) {
			if ( 0 === strpos( ltrim( $sql ), 'DELETE FROM `' . $groups . '`' ) ) {
				return 'DELETE FROM jlife_no_such_table WHERE 1 = 0';
			}
			// The take-back's own fallback (disable the leftover) is allowed through.
			if ( 0 === strpos( ltrim( $sql ), 'UPDATE `' . $groups . '` SET `status`' ) ) {
				return $sql;
			}
			return $inner( $sql );
		};
		remove_filter( 'query', $inner );
		add_filter( 'query', $this->fault );
		$wpdb->suppress_errors( true );
		$r = jlife_challenges_start_group( $u, 'Stuck' );
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertWPError( $r );
		$this->assertSame( 'jlife_group_cleanup_failed', $r->get_error_code() );
		$this->assertStringNotContainsString( 'Nothing was created', $r->get_error_message() );
		$this->assertCount( 0, $this->audits( 'group_discarded' ), 'no false success audit' );
		$failed = $this->audits( 'group_discard_failed' );
		$this->assertCount( 1, $failed );
		foreach ( (array) json_decode( (string) $failed[0]['detail'], true ) as $what => $n ) {
			$this->assertIsInt( $n, "audit {$what} is a count" );
		}
		$row = $this->group( (int) $failed[0]['object_id'] );
		$this->assertSame( 'disabled', $row['status'] );
		$this->assertSame( '', (string) $row['invite_hash'] );
		$this->assertSame( 0, jlife_challenges_started_count( $u, $this->campaign ), 'the start slot is freed' );
		$this->assertSame( array(), jlife_challenges_active_memberships( $this->campaign, $u ), 'no active membership left' );
	}

	/**
	 * Same for an organizer-made group.
	 */
	public function test_a_failed_take_back_of_an_organizer_group_is_reported() {
		global $wpdb;
		$groups = jlife_challenges_table( 'groups' );
		$this->break_invite_writes( 'error' );
		$inner       = $this->fault;
		$this->fault = static function ( $sql ) use ( $inner, $groups ) {
			if ( 0 === strpos( ltrim( $sql ), 'UPDATE `' . $groups . '` SET `status`' ) ) {
				return $sql;
			}
			return 0 === strpos( ltrim( $sql ), 'DELETE FROM `' . $groups . '`' ) ? 'DELETE FROM jlife_no_such_table WHERE 1 = 0' : $inner( $sql );
		};
		remove_filter( 'query', $inner );
		add_filter( 'query', $this->fault );
		$wpdb->suppress_errors( true );
		$r = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Stuck too' );
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertWPError( $r );
		$this->assertSame( 'jlife_group_cleanup_failed', $r->get_error_code() );
		$this->assertCount( 1, $this->audits( 'group_discard_failed' ) );
	}
}
