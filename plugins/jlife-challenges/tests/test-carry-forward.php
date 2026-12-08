<?php
/**
 * Practice entries carry into the Marathon as drafts (#305,
 * docs/challenges-engine-design.md §3e and matrix §4p).
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixtures and assertions read the custom tables.

/**
 * Carry-forward tests.
 */
class Test_Carry_Forward extends JLife_Challenges_TestCase {

	/**
	 * The practice campaign.
	 *
	 * @var int
	 */
	private $pilot = 0;

	/**
	 * The official Marathon.
	 *
	 * @var int
	 */
	private $official = 0;

	/**
	 * People: me, peer, solo, newcomer.
	 *
	 * @var int[]
	 */
	private $p = array();

	/**
	 * Practice group IDs: friday, youth, dropped.
	 *
	 * @var int[]
	 */
	private $pg = array();

	/**
	 * Marathon group IDs made from friday and youth.
	 *
	 * @var int[]
	 */
	private $mg = array();

	/**
	 * Private photo folder for this test.
	 *
	 * @var string
	 */
	private $base = '';

	/**
	 * The story: two photo-accepting campaigns; "me" writes d001 (shared to all
	 * three practice groups, with a photo), d002 (private), d003 (a draft only);
	 * the practice closes, people and two of the three groups are rolled over.
	 * It is then Dec 20, Marathon Day 1.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->base = trailingslashit( get_temp_dir() ) . 'jlife-carry-' . wp_generate_password( 10, false );
		add_filter( 'jlife_challenges_photo_dir', array( $this, 'photo_base' ) );
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'status' => 'draft' ), array( 'id' => $this->campaign ) );
		$org = $this->u['organizer'];

		$this->set_now( '2026-11-29 04:00:00' );
		$this->pilot    = (int) jlife_challenges_create_pilot_campaign( $org )['campaign_id'];
		$this->official = (int) jlife_challenges_create_official_campaign( $org )['campaign_id'];
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'campaigns' ) . ' SET accepts_photos = 1 WHERE id IN (%d, %d)', $this->pilot, $this->official ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.

		$codes = array();
		foreach ( array( 'friday', 'youth', 'dropped' ) as $key ) {
			$g                = jlife_challenges_create_group( $org, $this->pilot, 'Group ' . $key );
			$this->pg[ $key ] = (int) $g['id'];
			$codes[ $key ]    = (string) $g['invite_code'];
		}
		foreach ( array( 'me', 'peer', 'solo', 'newcomer' ) as $who ) {
			$this->p[ $who ] = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		}
		foreach ( array( 'friday', 'youth', 'dropped' ) as $key ) {
			$this->assertIsInt( jlife_challenges_join_with_code( $this->p['me'], $codes[ $key ], 'adult' ) );
		}
		$this->assertIsInt( jlife_challenges_join_with_code( $this->p['peer'], $codes['friday'], 'adult' ) );
		$this->assertIsInt( jlife_challenges_enroll_solo( $this->p['solo'], $this->pilot, 'adult' ) );

		// Practice Day 1.
		$this->set_now( '2026-11-29 18:00:00' );
		wp_set_current_user( $this->p['me'] );
		$this->assertIsArray( jlife_challenges_photo_attach( $this->p['me'], $this->pilot, 'd001', $this->upload() ) );
		$this->submitted( 'me', 'd001', 'mine one', array( $this->pg['friday'], $this->pg['youth'], $this->pg['dropped'] ) );
		$this->submitted( 'peer', 'd001', 'peer one', array( $this->pg['friday'] ) );
		$this->submitted( 'solo', 'd001', 'solo one' );
		$this->set_now( '2026-11-30 18:00:00' );
		$this->submitted( 'me', 'd002', 'mine private' );
		$this->set_now( '2026-12-01 18:00:00' );
		$this->assertIsInt( jlife_challenges_save_draft( $this->p['me'], $this->pilot, 'd003', $this->text( 'never sent' ) ) );

		// Dec 14 close; Dec 15 rollover of people and of two groups.
		$this->set_now( '2026-12-14 18:00:00' );
		jlife_challenges_close_campaign( $org, $this->pilot );
		$this->set_now( '2026-12-15 18:00:00' );
		jlife_challenges_rollover_execute( $org, $this->pilot, $this->official );
		$this->assertIsInt( jlife_challenges_enroll_solo( $this->p['newcomer'], $this->official, 'adult' ) );
		$plan = trailingslashit( get_temp_dir() ) . 'jlife-plan-' . wp_generate_password( 8, false ) . '.csv';
		$this->assertIsArray( jlife_challenges_rollover_groups_write_plan( $org, $this->pilot, $this->official, $plan ) );
		$lines = array_filter( file( $plan ), fn( $line ) => 0 !== strpos( $line, 'g' . $this->pg['dropped'] . ',' ) );
		file_put_contents( $plan, implode( '', $lines ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$this->assertIsArray( jlife_challenges_rollover_groups_execute( $org, $this->pilot, $this->official, $plan ) );
		wp_delete_file( $plan );
		wp_delete_file( $plan . '.codes.csv' );
		$map = jlife_challenges_rollover_groups_map( $this->official );
		foreach ( array( 'friday', 'youth' ) as $key ) {
			$this->mg[ $key ] = $map[ 'g' . $this->pg[ $key ] ];
		}

		$this->set_now( '2026-12-20 18:00:00' );
		wp_set_current_user( $this->p['me'] );
	}

	/**
	 * Remove the private folder and the simulated request.
	 */
	public function tear_down() {
		remove_filter( 'jlife_challenges_photo_dir', array( $this, 'photo_base' ) );
		foreach ( (array) glob( $this->base . '/*/*' ) as $file ) {
			wp_delete_file( $file );
		}
		foreach ( array( 'jl_action', 'jl_day', 'jl_text', 'jl_share_groups', 'jl_fresh', '_jlife_soap' ) as $key ) {
			unset( $_POST[ $key ], $_REQUEST[ $key ] );
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Filter callback: where the photos go in tests.
	 *
	 * @return string
	 */
	public function photo_base() {
		return $this->base;
	}

	/**
	 * A text that passes the reflection rule.
	 *
	 * @param string $tag Marker.
	 * @return string
	 */
	private function text( $tag ) {
		return $this->soap( $tag ) . " Today Jesus showed me patience while I was reading quietly this early morning, so I will call my brother ($tag).";
	}

	/**
	 * One uploaded JPEG.
	 *
	 * @return array
	 */
	private function upload() {
		$path = trailingslashit( get_temp_dir() ) . 'jlife-up-' . wp_generate_password( 8, false );
		$im   = imagecreatetruecolor( 400, 300 );
		imagejpeg( $im, $path, 90 );
		imagedestroy( $im );
		return array(
			'tmp_name' => $path,
			'error'    => UPLOAD_ERR_OK,
		);
	}

	/**
	 * Submit a practice entry.
	 *
	 * @param string $who    Person.
	 * @param string $day    Day.
	 * @param string $tag    Text marker.
	 * @param int[]  $groups Boxes ticked.
	 */
	private function submitted( $who, $day, $tag, $groups = array() ) {
		$r = jlife_challenges_save_and_share( $this->p[ $who ], $this->pilot, $day, $this->text( $tag ), $groups );
		$this->assertTrue( $r['passes'] );
	}

	/**
	 * Open a Marathon day as a screen does.
	 *
	 * @param string      $who Person.
	 * @param string|null $day Day.
	 * @return array|null The person's Marathon entry.
	 */
	private function open_day( $who = 'me', $day = 'd001' ) {
		wp_set_current_user( $this->p[ $who ] );
		return jlife_challenges_screen_day_view( $this->p[ $who ], $day )['entry'];
	}

	/**
	 * Count rows of a table in the Marathon.
	 *
	 * @param string $table Short name.
	 * @return int
	 */
	private function official_rows( $table ) {
		return jlife_challenges_close_count( $table, $this->official );
	}

	/**
	 * Sorted copy.
	 *
	 * @param int[] $ids IDs.
	 * @return int[]
	 */
	private function sorted( $ids ) {
		sort( $ids );
		return array_values( $ids );
	}

	/**
	 * The text and the mapped groups come over; the unmapped group stays unticked.
	 */
	public function test_carried_text_and_pre_ticked_groups() {
		$view = jlife_challenges_screen_day_view( $this->p['me'] );
		$this->assertSame( 'd001', $view['day_key'] );
		$this->assertSame( $this->text( 'mine one' ), $view['entry']['body'] );
		$this->assertSame( 'draft', $view['entry']['status'] );
		$this->assertSame( $this->sorted( array_values( $this->mg ) ), $this->sorted( jlife_challenges_carried_ticks( $view['entry'] ) ) );

		$state = jlife_challenges_process_soap_request( $this->p['me'], $view, 'today' );
		$html  = jlife_challenges_today_body( $view, $state );
		$this->assertStringContainsString( 'data-carried="untouched"', $html );
		$this->assertStringContainsString( 'jl-carried-note', $html );
		$this->assertSame( 2, substr_count( $html, "checked='checked'" ) );
		foreach ( $this->mg as $id ) {
			$this->assertStringContainsString( 'value="' . $id . '" checked', $html );
		}
	}

	/**
	 * A mapped group the person left in the Marathon is not ticked.
	 */
	public function test_a_left_group_is_not_ticked() {
		$this->assertTrue( jlife_challenges_leave_group( $this->p['me'], $this->mg['youth'] ) );
		$this->assertSame( array( $this->mg['friday'] ), jlife_challenges_carried_ticks( $this->open_day() ) );
	}

	/**
	 * A post the person removed, or an organizer hid, ticks nothing.
	 */
	public function test_removed_and_hidden_posts_tick_nothing() {
		global $wpdb;
		$t = jlife_challenges_table( 'group_shares' );
		$wpdb->update(
			$t,
			array( 'status' => 'removed' ),
			array(
				'user_id'  => $this->p['me'],
				'group_id' => $this->pg['youth'],
			)
		);
		$wpdb->update(
			$t,
			array( 'status' => 'hidden' ),
			array(
				'user_id'  => $this->p['me'],
				'group_id' => $this->pg['friday'],
			)
		);
		$entry = $this->open_day();
		$this->assertSame( $this->text( 'mine one' ), $entry['body'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $entry ) );
	}

	/**
	 * A private entry is carried with no box ticked; a practice draft is not carried.
	 */
	public function test_private_entry_carried_unticked_and_practice_drafts_not() {
		$this->set_now( '2026-12-22 18:00:00' );
		$entry = $this->open_day( 'me', 'd002' );
		$this->assertSame( $this->text( 'mine private' ), $entry['body'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $entry ) );
		$this->assertNull( $this->open_day( 'me', 'd003' ) );
	}

	/**
	 * The draft's photo is its own: removing it leaves the practice photo.
	 */
	public function test_photo_copy_is_independent() {
		$source = jlife_challenges_day_photo( $this->p['me'], $this->pilot, 'd001' );
		$this->open_day();
		$copy = jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' );
		$this->assertNotNull( $copy );
		$this->assertNotSame( $source['id'], $copy['id'] );
		$this->assertNotSame( $source['file'], $copy['file'] );
		$this->assertSame( md5_file( jlife_challenges_photo_path( $source['file'] ) ), md5_file( jlife_challenges_photo_path( $copy['file'] ) ) );
		$this->assertNull( jlife_challenges_photo_file_for( $this->p['peer'], (int) $copy['id'] ) );

		$this->assertTrue( jlife_challenges_photo_remove( $this->p['me'], $this->official, 'd001' ) );
		$this->assertFileExists( jlife_challenges_photo_path( $source['file'] ) );
		$this->assertNotNull( jlife_challenges_day_photo( $this->p['me'], $this->pilot, 'd001' ) );
		// Removed from the draft, not offered again.
		$this->open_day();
		$this->assertNull( jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' ) );
	}

	/**
	 * A photo-only practice entry carries its photo; a campaign without photos gets nothing.
	 */
	public function test_photo_only_entries_and_photos_off() {
		global $wpdb;
		$wpdb->update(
			jlife_challenges_table( 'soap_entries' ),
			array( 'body' => '' ),
			array(
				'user_id'     => $this->p['me'],
				'campaign_id' => $this->pilot,
				'day_key'     => 'd001',
			)
		);
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'accepts_photos' => 0 ), array( 'id' => $this->official ) );
		$this->assertNull( $this->open_day() );
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'accepts_photos' => 1 ), array( 'id' => $this->official ) );
		$this->assertSame( '', $this->open_day()['body'] );
		$this->assertNotNull( jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' ) );
	}

	/**
	 * Nothing the person already has for the day is touched, even an empty row.
	 */
	public function test_existing_marathon_writing_is_never_overwritten() {
		jlife_challenges_save_draft( $this->p['me'], $this->official, 'd001', 'My new words.' );
		$entry = $this->open_day();
		$this->assertSame( 'My new words.', $entry['body'] );
		$this->assertFalse( jlife_challenges_is_carried_draft( $entry ) );
		$this->assertNull( jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' ) );

		jlife_challenges_save_draft( $this->p['peer'], $this->official, 'd001', '' );
		$this->assertSame( '', $this->open_day( 'peer' )['body'] );

		$this->assertIsArray( jlife_challenges_submit( $this->p['solo'], $this->official, 'd001', $this->text( 'marathon' ) ) );
		$this->assertSame( $this->text( 'marathon' ), $this->open_day( 'solo' )['body'] );
	}

	/**
	 * A form post is the person's own writing on its way: no draft is made for it.
	 */
	public function test_a_form_post_does_not_carry() {
		$_POST['jl_action'] = 'submit';
		$this->assertNull( $this->open_day() );
		$this->assertSame( 0, $this->official_rows( 'soap_entries' ) );
	}

	/**
	 * Reopening changes nothing and makes no second row or photo; a cleared draft stays cleared.
	 */
	public function test_no_duplicate_on_reopen() {
		$first = $this->open_day();
		$this->assertSame( $first, $this->open_day() );
		$this->assertFalse( jlife_challenges_carry_forward( $this->p['me'], jlife_challenges_get_campaign( $this->official ), 'd001' ) );
		$this->assertSame( 1, $this->official_rows( 'soap_entries' ) );
		$this->assertSame( 1, $this->official_rows( 'photos' ) );
		jlife_challenges_save_draft( $this->p['me'], $this->official, 'd001', '' );
		$this->assertSame( '', $this->open_day()['body'] );
	}

	/**
	 * Before Submit: no share, point or audit row, and nothing in the organizer's daily view.
	 */
	public function test_nothing_is_shared_scored_or_counted_before_submit() {
		global $wpdb;
		$audit = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'audit_log' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
		$this->open_day();
		$this->assertSame( 0, $this->official_rows( 'group_shares' ) );
		$this->assertSame( 0, $this->official_rows( 'score_ledger' ) );
		$this->assertSame( $audit, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'audit_log' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix.
		$status = fn() => array_column( jlife_challenges_daily_roster( $this->official, 'd001' ), 'status', 'user_id' )[ $this->p['me'] ];
		$this->assertSame( 'none', $status() );
		jlife_challenges_save_draft( $this->p['me'], $this->official, 'd001', 'Edited.' );
		$this->assertSame( 'draft', $status() );
	}

	/**
	 * Submit shares to the ticked groups and scores the day under the normal rules.
	 */
	public function test_submit_shares_and_scores() {
		$entry = $this->open_day();
		$r     = jlife_challenges_save_and_share( $this->p['me'], $this->official, 'd001', $entry['body'], jlife_challenges_carried_ticks( $entry ) );
		$this->assertSame( 1, $r['points'] );
		$this->assertSame( 'shared', $r['share']['status'] );
		$this->assertSame( 2, $this->official_rows( 'group_shares' ) );
		$after = $this->open_day();
		$this->assertSame( 'submitted', $after['status'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $after ) );
		$this->assertSame( '', $after['carried_ticks'] );
		// Replies and encouragements stay with the practice.
		$this->assertSame( 0, $this->official_rows( 'share_replies' ) + $this->official_rows( 'share_encouragements' ) );
	}

	/**
	 * Ticks the person changed are remembered (autosave and Save draft), and only their own groups.
	 */
	public function test_the_persons_ticks_are_remembered() {
		$entry   = $this->open_day();
		$request = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$request->set_body_params(
			array(
				'campaign_id'  => $this->official,
				'day_key'      => 'd001',
				'text'         => $entry['body'],
				'share_groups' => array( $this->mg['friday'], $this->g['g1'] ),
			)
		);
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( array( $this->mg['friday'] ), jlife_challenges_carried_ticks( $this->open_day() ) );

		// Save draft without JavaScript, every box unticked.
		$view                 = jlife_challenges_screen_day_view( $this->p['me'], 'd001' );
		$_POST['jl_action']   = 'draft';
		$_POST['jl_text']     = $entry['body'];
		$_POST['jl_day']      = 'd001';
		$_POST['jl_campaign'] = (string) $this->official;
		$_POST['_jlife_soap'] = wp_create_nonce( 'jlife_soap_' . $this->official . '_d001' );
		$this->assertSame( '', jlife_challenges_process_soap_request( $this->p['me'], $view, 'today' )['error'] );
		unset( $_POST['jl_action'] );
		$this->assertSame( array(), jlife_challenges_carried_ticks( $this->open_day() ) );
	}

	/**
	 * Writing that was only on the device replaces an untouched carried draft, photo and ticks included.
	 */
	public function test_device_writing_replaces_an_untouched_draft_only() {
		$this->open_day();
		$request = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$request->set_body_params(
			array(
				'campaign_id' => $this->official,
				'day_key'     => 'd001',
				'text'        => 'Written offline.',
				'fresh'       => true,
			)
		);
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$entry = $this->open_day();
		$this->assertSame( 'Written offline.', $entry['body'] );
		$this->assertFalse( jlife_challenges_is_carried_draft( $entry ) );
		$this->assertSame( 0, $this->official_rows( 'photos' ) );
		$this->assertNotNull( jlife_challenges_day_photo( $this->p['me'], $this->pilot, 'd001' ) );

		// Once the person has worked on a carried draft, nothing can drop it.
		$this->set_now( '2026-12-22 18:00:00' );
		$this->open_day( 'me', 'd002' );
		jlife_challenges_save_draft( $this->p['me'], $this->official, 'd002', 'Changed here.' );
		$this->assertFalse( jlife_challenges_carry_discard( $this->p['me'], $this->official, 'd002' ) );
		$this->assertSame( 'Changed here.', $this->open_day( 'me', 'd002' )['body'] );
	}

	/**
	 * Each person gets only their own words; someone new to the Marathon gets nothing.
	 */
	public function test_nobody_gets_another_persons_entry() {
		$this->assertSame( $this->text( 'peer one' ), $this->open_day( 'peer' )['body'] );
		$this->assertSame( $this->text( 'solo one' ), $this->open_day( 'solo' )['body'] );
		$this->assertNull( $this->open_day( 'newcomer' ) );
		$this->set_now( '2026-12-22 18:00:00' );
		$this->assertNull( $this->open_day( 'peer', 'd002' ), 'me wrote Day 2; peer did not' );
		$this->assertNull( jlife_challenges_day_photo( $this->p['peer'], $this->official, 'd001' ) );
	}

	/**
	 * No draft before the day opens, from a campaign no rollover recorded, or after leaving the practice.
	 */
	public function test_when_nothing_is_carried() {
		global $wpdb;
		$this->set_now( '2026-12-19 18:00:00' );
		$this->assertFalse( jlife_challenges_carry_forward( $this->p['me'], jlife_challenges_get_campaign( $this->official ), 'd001' ) );
		$this->set_now( '2026-12-20 18:00:00' );

		$wpdb->update(
			jlife_challenges_table( 'enrollments' ),
			array( 'status' => 'removed' ),
			array(
				'user_id'     => $this->p['solo'],
				'campaign_id' => $this->pilot,
			)
		);
		$this->assertNull( $this->open_day( 'solo' ) );

		$wpdb->delete( jlife_challenges_table( 'audit_log' ), array( 'action' => 'campaign_rollover' ) );
		$this->assertNull( $this->open_day() );
	}

	/**
	 * Account deletion removes the carried draft and its photo copy.
	 */
	public function test_account_deletion_purges_the_draft_and_photo() {
		$this->open_day();
		$copy = jlife_challenges_day_photo( $this->p['me'], $this->official, 'd001' );
		$file = jlife_challenges_photo_path( $copy['file'] );
		$this->assertFileExists( $file );
		jlife_challenges_purge_user_data( $this->p['me'] );
		$this->assertFileDoesNotExist( $file );
		$this->assertNull( jlife_challenges_find_entry( $this->p['me'], $this->official, 'd001' ) );
		$this->assertSame( 0, $this->official_rows( 'photos' ) );
	}
}
