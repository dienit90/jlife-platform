<?php
/**
 * Encouragement on group shares (#298 Slice 1; docs/challenges-engine-design.md
 * §4m): only current members of that group, only released posts, bound to the
 * post's incarnation, removed with the post or the account, and off by default.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tests read the plugin's own tables directly.

/**
 * Encouragement tests.
 */
class Test_Encouragements extends Jlife_Challenges_TestCase {

	/**
	 * Clear any posted fields a handler test left behind.
	 */
	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Switch the feature on (it is off by default).
	 */
	private function enable() {
		update_option( JLIFE_CHALLENGES_ENCOURAGE_OPTION, '1' );
	}

	/**
	 * A fixture user submits today's entry and shares it with a group.
	 *
	 * @param string   $who   Fixture user.
	 * @param int|null $group Group ID (default Group One).
	 * @return array { entry: int, share: int }
	 */
	private function post( $who = 'a', $group = null ) {
		$r = jlife_challenges_submit( $this->u[ $who ], $this->campaign, null, $this->soap( $who ) );
		$this->assertIsArray( $r );
		$share = jlife_challenges_share( $this->u[ $who ], (int) $r['entry_id'], $group ?? $this->g['g1'] );
		$this->assertIsInt( $share );
		return array(
			'entry' => (int) $r['entry_id'],
			'share' => $share,
		);
	}

	/**
	 * Enroll one more fixture user into a group, as of the sign-up period.
	 *
	 * @param string $key      Key for $this->u.
	 * @param int    $group    Group ID.
	 * @param string $age_band adult|minor.
	 * @return int User ID.
	 */
	private function add_member( $key, $group, $age_band = 'adult' ) {
		$this->u[ $key ] = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'first_name' => ucfirst( $key ) . 'name',
				'last_name'  => 'Private',
			)
		);
		$now             = $this->now;
		$this->set_now( '2026-12-01 18:00:00' );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->u[ $key ], $group, $age_band ) );
		$this->now = $now;
		return $this->u[ $key ];
	}

	/**
	 * The post's current incarnation.
	 *
	 * @param int $share Share ID.
	 * @return int
	 */
	private function incarnation( $share ) {
		return (int) jlife_challenges_find_share( $share )['incarnation'];
	}

	/**
	 * Tap Encourage (or take it back) as a fixture user.
	 *
	 * @param string   $who         Fixture user.
	 * @param int      $share       Share ID.
	 * @param bool     $on          Desired state.
	 * @param int|null $incarnation Incarnation shown to the viewer (default: the current one).
	 * @return true|WP_Error
	 */
	private function tap( $who, $share, $on = true, $incarnation = null ) {
		if ( null === $incarnation ) {
			$row         = jlife_challenges_find_share( $share );
			$incarnation = $row ? (int) $row['incarnation'] : 1;
		}
		return jlife_challenges_set_encouragement( $this->u[ $who ], $share, $incarnation, $on );
	}

	/**
	 * Encouragement on one post as a fixture user would be shown it.
	 *
	 * @param string $who   Viewer.
	 * @param int    $share Share ID.
	 * @return array { count, mine, names, more }
	 */
	private function seen( $who, $share ) {
		return jlife_challenges_share_encouragements( $this->u[ $who ], array( $share ) )[ $share ];
	}

	/**
	 * Stored encouragement rows.
	 *
	 * @param int $share Share ID (0 = all).
	 * @param int $user  User ID (0 = all).
	 * @return int
	 */
	private function rows( $share = 0, $user = 0 ) {
		global $wpdb;
		$where  = '1=1';
		$where .= $share ? $wpdb->prepare( ' AND share_id = %d', $share ) : '';
		$where .= $user ? $wpdb->prepare( ' AND user_id = %d', $user ) : '';
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'share_encouragements' ) . " WHERE {$where}" );
	}

	/**
	 * One post of a group view.
	 *
	 * @param string   $who   Viewer.
	 * @param int      $share Share ID.
	 * @param int|null $group Group ID (default Group One).
	 * @return array
	 */
	private function view_post( $who, $share, $group = null ) {
		$view = jlife_challenges_group_view( $this->u[ $who ], $group ?? $this->g['g1'] );
		$this->assertSame( 'ok', $view['state'] );
		foreach ( $view['posts'] as $p ) {
			if ( (int) $p['id'] === (int) $share ) {
				return $p;
			}
		}
		$this->fail( 'the post is not in the feed' );
	}

	/**
	 * Assert the one uniform refusal.
	 *
	 * @param mixed  $r   Result.
	 * @param string $msg Message.
	 */
	private function assert_denied( $r, $msg = '' ) {
		$this->assertWPError( $r, $msg );
		$this->assertSame( 'jlife_denied', $r->get_error_code(), $msg );
		$this->assertSame( jlife_challenges_denied()->get_error_message(), $r->get_error_message(), $msg );
	}

	/**
	 * Audit rows for the switch.
	 *
	 * @return array[]
	 */
	private function toggles() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ) . " WHERE action = 'encourage_toggled' ORDER BY id", ARRAY_A );
	}

	/**
	 * Off by default: no write, and the feed carries nothing about encouragement.
	 */
	public function test_off_by_default() {
		$share = $this->post()['share'];
		$this->assertFalse( jlife_challenges_encourage_enabled() );
		$this->assert_denied( $this->tap( 'b', $share ) );
		$this->assertSame( 0, $this->rows() );

		$p = $this->view_post( 'b', $share );
		$this->assertArrayNotHasKey( 'encourage', $p );
		$this->assertSame( '', jlife_challenges_encourage_html( $p ) );
		$this->assertStringNotContainsString( 'jl-encourage', jlife_challenges_group_post_html( $p ) );
	}

	/**
	 * Switching off hides the counts without deleting; switching on shows them again.
	 */
	public function test_switching_off_hides_without_deleting() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertTrue( $this->tap( 'b', $share ) );

		update_option( JLIFE_CHALLENGES_ENCOURAGE_OPTION, '0' );
		$this->assertSame( 0, $this->seen( 'b', $share )['count'] );
		$this->assertSame( array(), $this->seen( 'b', $share )['names'] );
		$this->assertArrayNotHasKey( 'encourage', $this->view_post( 'b', $share ) );
		$this->assert_denied( $this->tap( 'b', $share, false ) );
		$this->assertSame( 1, $this->rows( $share ) );

		$this->enable();
		$this->assertSame( 1, $this->seen( 'b', $share )['count'] );
	}

	/**
	 * A member encourages another's post once, however often they tap, and can take it back.
	 */
	public function test_encourage_and_take_back() {
		$this->enable();
		$share = $this->post()['share'];

		$this->assertTrue( $this->tap( 'b', $share ) );
		$this->assertTrue( $this->tap( 'b', $share ), 'a repeat tap is fine' );
		$this->assertSame( 1, $this->rows( $share ) );
		$this->assertSame(
			array(
				'count' => 1,
				'mine'  => true,
				'names' => array( 'Bname' ),
				'more'  => 0,
			),
			$this->seen( 'b', $share )
		);
		$this->assertFalse( $this->seen( 'a', $share )['mine'] );

		$p = $this->view_post( 'b', $share );
		$this->assertSame( 1, $p['encourage']['count'] );
		$this->assertTrue( $p['encourage']['mine'] );
		$this->assertTrue( $p['encourage']['can'] );
		$own = $this->view_post( 'a', $share );
		$this->assertSame( 1, $own['encourage']['count'], 'the author sees the count' );
		$this->assertFalse( $own['encourage']['can'], 'but gets no button' );

		$this->assertTrue( $this->tap( 'b', $share, false ) );
		$this->assertSame( 0, $this->rows( $share ) );
		$this->assertSame( 0, $this->seen( 'b', $share )['count'] );
		$this->assertTrue( $this->tap( 'b', $share, false ), 'taking back twice is fine' );
		$this->assertSame( 0, $this->rows( $share ) );
	}

	/**
	 * Encouraging never changes points.
	 */
	public function test_encouragement_does_not_score() {
		$this->enable();
		$share  = $this->post()['share'];
		$before = array( $this->ledger_rows( $this->u['a'] ), $this->ledger_rows( $this->u['b'] ) );
		$this->assertTrue( $this->tap( 'b', $share ) );
		$this->assertSame( $before, array( $this->ledger_rows( $this->u['a'] ), $this->ledger_rows( $this->u['b'] ) ) );
	}

	/**
	 * The author, outsiders, other groups, organizers who are not members and
	 * guessed IDs all get the same refusal, whether giving or taking back.
	 */
	public function test_who_cannot_encourage() {
		$this->enable();
		$share = $this->post()['share'];
		foreach ( array( true, false ) as $on ) {
			$this->assert_denied( $this->tap( 'a', $share, $on ), 'own post' );
			$this->assert_denied( $this->tap( 'outsider', $share, $on ), 'not enrolled' );
			$this->assert_denied( $this->tap( 'c', $share, $on ), 'another group' );
			$this->assert_denied( $this->tap( 'organizer', $share, $on ), 'organizer, not a member' );
			$this->assert_denied( jlife_challenges_set_encouragement( 0, $share, 1, $on ), 'signed out' );
			$this->assert_denied( $this->tap( 'b', 999999, $on ), 'unknown share' );
			$this->assert_denied( $this->tap( 'c', 999999, $on ), 'unknown share, outsider' );
		}
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * Leaving the group ends both giving and taking back through the post.
	 */
	public function test_former_member_cannot_tap() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertTrue( $this->tap( 'b', $share ) );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assert_denied( $this->tap( 'b', $share ) );
		$this->assert_denied( $this->tap( 'b', $share, false ) );
		$this->assertSame( 1, $this->rows( $share ), 'only the left-group withdrawal removes it' );
	}

	/**
	 * A disabled group takes no encouragement.
	 */
	public function test_disabled_group_denies() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertTrue( jlife_challenges_disable_group( $this->u['organizer'], $this->g['g1'] ) );
		$this->assert_denied( $this->tap( 'b', $share ) );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * Where guardian consent is required (D19), a minor waits for it.
	 */
	public function test_minor_waits_for_guardian_consent_when_required() {
		$this->enable();
		update_option( 'jlife_challenges_require_guardian_consent', '1' );
		$share = $this->post()['share'];
		$teen  = $this->add_member( 'teen', $this->g['g1'], 'minor' );
		$this->assert_denied( $this->tap( 'teen', $share ) );
		$this->assertFalse( $this->view_post( 'teen', $share )['encourage']['can'] );
		$this->assertTrue( jlife_challenges_record_guardian_consent( $this->u['organizer'], $this->campaign, $teen ) );
		$this->assertTrue( $this->tap( 'teen', $share ) );
	}

	/**
	 * A scheduled post takes nothing until its day opens and it is released.
	 */
	public function test_scheduled_post_takes_nothing_until_released() {
		$this->enable();
		$starter = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'first_name' => 'Sam',
			)
		);
		$this->assertIsInt( jlife_challenges_enroll_solo( $starter, $this->campaign, 'adult' ) );
		$made = jlife_challenges_start_group( $starter, 'Alpha' );
		$this->assertIsArray( $made );
		$this->u['starter'] = $starter;
		$group              = (int) $made['id'];
		$this->add_member( 'mia', $group );

		$r = jlife_challenges_submit( $starter, $this->campaign, 'd002', $this->soap( 'early' ) );
		$this->assertIsArray( $r );
		$share = jlife_challenges_share( $starter, (int) $r['entry_id'], $group );
		$this->assertIsInt( $share );
		$this->assertSame( 'scheduled', jlife_challenges_find_share( $share )['status'] );

		$this->assert_denied( $this->tap( 'mia', $share ) );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 0, $this->seen( 'mia', $share )['count'] );

		$this->set_now( '2026-12-21 09:00:00' ); // Day 2 is open in Pacific time.
		$this->assertCount( 1, jlife_challenges_group_feed( $this->u['mia'], $group ), 'released on read' );
		$this->assertTrue( $this->tap( 'mia', $share ) );
		$this->assertSame( 1, $this->seen( 'mia', $share )['count'] );
	}

	/**
	 * A hidden post takes no encouragement and shows none.
	 */
	public function test_hidden_post_takes_and_shows_nothing() {
		$this->enable();
		$share = $this->post()['share'];
		$this->add_member( 'dee', $this->g['g1'] );
		$this->assertTrue( $this->tap( 'b', $share ) );
		$this->assertTrue( jlife_challenges_hide_share( $this->u['organizer'], $share, 'Reported' ) );

		$this->assert_denied( $this->tap( 'dee', $share ) );
		$this->assert_denied( $this->tap( 'b', $share, false ) );
		$this->assertSame(
			array(
				'count' => 0,
				'mine'  => false,
				'names' => array(),
				'more'  => 0,
			),
			$this->seen( 'b', $share )
		);
		$this->assertSame( 0, $this->rows( $share, $this->u['dee'] ) );
	}

	/**
	 * A removed post takes nothing, and its encouragement goes with it.
	 */
	public function test_removed_post_takes_nothing() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertTrue( $this->tap( 'b', $share ) );
		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $share ) );
		$this->assertSame( 0, $this->rows( $share ) );
		$this->assert_denied( $this->tap( 'b', $share ) );
		$this->assertSame( 0, $this->rows( $share ) );
	}

	/**
	 * Share IDs are reused: a re-share starts fresh, and a tap made for the earlier
	 * posting never attaches to the new one.
	 */
	public function test_reshare_starts_fresh_and_refuses_a_stale_tap() {
		$this->enable();
		$post = $this->post();
		$old  = $this->incarnation( $post['share'] );
		$this->assertSame( 1, $old );
		$this->assertTrue( $this->tap( 'b', $post['share'] ) );

		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		$this->assertSame( 0, $this->rows( $post['share'] ), 'deleted with the post' );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ), 'same row, so the same ID' );
		$this->assertSame( $old + 1, $this->incarnation( $post['share'] ) );
		$this->assertSame( 0, $this->seen( 'b', $post['share'] )['count'] );
		$this->assertSame( $old + 1, $this->view_post( 'b', $post['share'] )['incarnation'] );

		$stale = $this->tap( 'b', $post['share'], true, $old );
		$this->assertWPError( $stale );
		$this->assertSame( 'jlife_encourage_stale', $stale->get_error_code() );
		$this->assertSame( 0, $this->rows( $post['share'] ) );

		$this->assertTrue( $this->tap( 'b', $post['share'], true, $old + 1 ) );
		$this->assertSame( 1, $this->seen( 'b', $post['share'] )['count'] );
	}

	/**
	 * Updating a post that was never removed keeps its encouragement.
	 */
	public function test_editing_a_post_keeps_encouragement() {
		$this->enable();
		$post = $this->post();
		$this->assertTrue( $this->tap( 'b', $post['share'] ) );
		$this->assertIsArray( jlife_challenges_submit( $this->u['a'], $this->campaign, null, $this->soap( 'edited' ) ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );

		$this->assertSame( 1, $this->incarnation( $post['share'] ) );
		$p = $this->view_post( 'b', $post['share'] );
		$this->assertStringContainsString( '(edited)', $p['body'] );
		$this->assertSame( 1, $p['encourage']['count'] );
		$this->assertTrue( $p['encourage']['mine'] );
	}

	/**
	 * A row left from an earlier posting is never counted.
	 */
	public function test_rows_of_an_earlier_posting_are_not_counted() {
		global $wpdb;
		$this->enable();
		$share = $this->post()['share'];
		$this->assertTrue( $this->tap( 'b', $share ) );
		$wpdb->update( jlife_challenges_table( 'group_shares' ), array( 'incarnation' => 2 ), array( 'id' => $share ) );
		$this->assertSame( 0, $this->seen( 'b', $share )['count'] );
		$this->assertFalse( $this->seen( 'b', $share )['mine'] );

		// The leftover row never blocks encouraging the new posting (review finding 1).
		$this->assertTrue( $this->tap( 'b', $share, true, 2 ) );
		$this->assertSame( 1, $this->rows( $share ) );
		$this->assertSame( 1, $this->seen( 'b', $share )['count'] );
		$this->assertTrue( $this->seen( 'b', $share )['mine'] );
		$this->assertTrue( $this->tap( 'b', $share, true, 2 ), 'a repeat tap is still one row' );
		$this->assertSame( 1, $this->rows( $share ) );
	}

	/**
	 * A late cleanup for a removed posting never deletes the next posting's
	 * encouragement (review finding 2).
	 */
	public function test_cleanup_spares_a_newer_posting() {
		global $wpdb;
		$this->enable();
		$share = $this->post()['share'];
		$wpdb->update( jlife_challenges_table( 'group_shares' ), array( 'incarnation' => 2 ), array( 'id' => $share ) );
		$this->assertTrue( $this->tap( 'b', $share, true, 2 ) );
		$this->assertSame( 0, jlife_challenges_delete_share_encouragements( $share, 1 ), 'cleanup for posting 1' );
		$this->assertSame( 1, $this->seen( 'b', $share )['count'] );
		$this->assertSame( 1, jlife_challenges_delete_share_encouragements( $share, 2 ) );
	}

	/**
	 * The same entry posted to two groups keeps two separate counts.
	 */
	public function test_each_group_has_its_own_count() {
		$this->enable();
		$post = $this->post();
		$this->set_now( '2026-12-01 18:00:00' );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->u['a'], $this->g['g2'] ) );
		$this->set_now( '2026-12-20 18:00:00' );
		$two = jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g2'] );
		$this->assertIsInt( $two );
		$this->assertNotSame( $post['share'], $two );

		$this->assertTrue( $this->tap( 'b', $post['share'] ) );
		$this->assert_denied( $this->tap( 'b', $two ), 'b is not in Group Two' );
		$this->assert_denied( $this->tap( 'c', $post['share'] ), 'c is not in Group One' );
		$this->assertSame( 0, $this->seen( 'c', $two )['count'] );
		$this->assertTrue( $this->tap( 'c', $two ) );

		$this->assertSame( array( 'Bname' ), $this->view_post( 'b', $post['share'] )['encourage']['names'] );
		$this->assertSame( array( 'Cname' ), $this->view_post( 'c', $two, $this->g['g2'] )['encourage']['names'] );

		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		$this->assertSame( 1, $this->rows( $two ), 'removing one post leaves the other alone' );
	}

	/**
	 * A closed campaign is read-only; outsiders still learn nothing from it.
	 */
	public function test_closed_campaign_is_read_only() {
		$this->enable();
		$share = $this->post()['share'];
		$this->add_member( 'dee', $this->g['g1'] );
		$this->assertTrue( $this->tap( 'b', $share ) );
		$this->assertIsArray( jlife_challenges_close_campaign( $this->u['organizer'], $this->campaign ) );

		foreach ( array( array( 'dee', true ), array( 'b', false ) ) as $case ) {
			$r = $this->tap( $case[0], $share, $case[1] );
			$this->assertWPError( $r );
			$this->assertSame( 'jlife_campaign_closed', $r->get_error_code() );
		}
		$this->assert_denied( $this->tap( 'outsider', $share ) );
		$this->assert_denied( $this->tap( 'c', $share ) );
		$this->assertSame( 1, $this->rows() );

		$p = $this->view_post( 'b', $share );
		$this->assertSame( 1, $p['encourage']['count'], 'still readable' );
		$this->assertFalse( $p['encourage']['can'] );
		$this->assertStringNotContainsString( '<button', jlife_challenges_encourage_html( $p ) );
	}

	/**
	 * After leaving, a person sees only the group's name and their own count, and
	 * can take their encouragements back without touching anyone else's.
	 */
	public function test_former_member_withdraws() {
		$this->enable();
		$first = $this->post()['share'];
		$this->add_member( 'dee', $this->g['g1'] );
		$second = $this->post( 'dee' )['share'];
		$this->assertTrue( $this->tap( 'b', $first ) );
		$this->assertTrue( $this->tap( 'b', $second ) );
		$this->assertTrue( $this->tap( 'dee', $first ) );

		$this->assertSame( array(), jlife_challenges_left_group_encouragements( $this->u['b'], $this->campaign ), 'still a member' );
		$this->assert_denied( jlife_challenges_withdraw_left_group_encouragements( $this->u['b'], $this->campaign, $this->g['g1'] ), 'still a member' );
		$this->assertSame( 3, $this->rows() );

		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assertSame(
			array(
				array(
					'group_id'   => (int) $this->g['g1'],
					'group_name' => 'Group One',
					'count'      => 2,
				),
			),
			jlife_challenges_left_group_encouragements( $this->u['b'], $this->campaign )
		);
		$html = jlife_challenges_left_encourage_section( $this->u['b'] );
		$this->assertStringContainsString( 'Group One', $html );
		$this->assertStringNotContainsString( '2', wp_strip_all_tags( $html ), 'no number: a dropping count would hint that a post was removed' );
		$this->assertStringContainsString( 'name="jl_unencourage_group"', $html );
		foreach ( array( 'Aname', 'Deename', 'John 1:14' ) as $private ) {
			$this->assertStringNotContainsString( $private, $html );
		}

		$this->assert_denied( jlife_challenges_withdraw_left_group_encouragements( $this->u['b'], $this->campaign, $this->g['g2'] ), 'never had any there' );
		$this->assert_denied( jlife_challenges_withdraw_left_group_encouragements( $this->u['c'], $this->campaign, $this->g['g1'] ), 'never in it' );
		$this->assertSame( 3, $this->rows() );

		$this->assertSame( 2, jlife_challenges_withdraw_left_group_encouragements( $this->u['b'], $this->campaign, $this->g['g1'] ) );
		$this->assertSame( 0, $this->rows( 0, $this->u['b'] ) );
		$this->assertSame( 1, $this->rows( 0, $this->u['dee'] ), 'others keep theirs' );
		$this->assertSame( array(), jlife_challenges_left_group_encouragements( $this->u['b'], $this->campaign ) );
		$this->assertSame( '', jlife_challenges_left_encourage_section( $this->u['b'] ) );
		$this->assert_denied( jlife_challenges_withdraw_left_group_encouragements( $this->u['b'], $this->campaign, $this->g['g1'] ), 'nothing left' );
	}

	/**
	 * Withdrawing after leaving works even once the campaign has closed.
	 */
	public function test_former_member_can_withdraw_after_close() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertTrue( $this->tap( 'b', $share ) );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assertIsArray( jlife_challenges_close_campaign( $this->u['organizer'], $this->campaign ) );
		$this->assertSame( 1, jlife_challenges_withdraw_left_group_encouragements( $this->u['b'], $this->campaign, $this->g['g1'] ) );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * Deleting an account removes what they gave and everything on their posts.
	 */
	public function test_account_deletion_removes_given_and_received() {
		$this->enable();
		$a_post = $this->post()['share'];
		$this->add_member( 'dee', $this->g['g1'] );
		$d_post = $this->post( 'dee' )['share'];
		$this->assertTrue( $this->tap( 'b', $a_post ) );
		$this->assertTrue( $this->tap( 'dee', $a_post ) );
		$this->assertTrue( $this->tap( 'a', $d_post ) );
		$this->assertTrue( $this->tap( 'b', $d_post ) );
		$a = $this->u['a'];

		wp_delete_user( $a );

		$this->assertSame( 0, $this->rows( $a_post ), 'everyone\'s on their post' );
		$this->assertSame( 0, $this->rows( 0, $a ), 'theirs on other posts' );
		$this->assertSame( 1, $this->rows( $d_post ), 'unrelated rows stay' );
		$this->assertSame( 1, $this->rows() );
	}

	/**
	 * The row under a post: names escaped, pressed state, and a summary only when someone encouraged.
	 */
	public function test_rendering() {
		$p    = array(
			'id'          => 5,
			'incarnation' => 3,
			'encourage'   => array(
				'can'   => true,
				'mine'  => false,
				'count' => 2,
				'names' => array( '<script>alert(1)</script>', 'A & "B"' ),
				'more'  => 0,
			),
		);
		$html = jlife_challenges_encourage_html( $p );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringContainsString( 'A &amp; &quot;B&quot;', $html );
		$this->assertStringContainsString( 'aria-pressed="false"', $html );
		$this->assertStringContainsString( 'value="5-3-on"', $html );
		$this->assertStringContainsString( 'data-jl-busy-form', $html );
		$this->assertStringContainsString( 'name="_jlife_encourage"', $html );
		$this->assertStringContainsString( '<summary>2 people encouraged this</summary>', $html );

		$p['encourage']['mine']  = true;
		$p['encourage']['count'] = 1;
		$p['encourage']['names'] = array( 'Bname' );
		$html                    = jlife_challenges_encourage_html( $p );
		$this->assertStringContainsString( 'aria-pressed="true"', $html );
		$this->assertStringContainsString( 'value="5-3-off"', $html );
		$this->assertStringContainsString( '<summary>1 person encouraged this</summary>', $html );

		$p['encourage']['count'] = 3;
		$p['encourage']['more']  = 2;
		$this->assertStringContainsString( 'Bname and 2 more', jlife_challenges_encourage_html( $p ) );

		$p['encourage']['count'] = 0;
		$p['encourage']['names'] = array();
		$p['encourage']['more']  = 0;
		$html                    = jlife_challenges_encourage_html( $p );
		$this->assertStringContainsString( '<button', $html );
		$this->assertStringNotContainsString( '<details', $html );
		$this->assertStringNotContainsString( 'encouraged this', $html );

		$p['encourage']['can'] = false;
		$this->assertStringNotContainsString( '<button', jlife_challenges_encourage_html( $p ) );
		$this->assertSame( '', jlife_challenges_encourage_html( array( 'id' => 5 ) ) );
	}

	/**
	 * In the real feed, the author gets the count but no button; others get the button.
	 */
	public function test_post_card_has_no_button_on_own_post() {
		$this->enable();
		$share = $this->post()['share'];

		$own = jlife_challenges_group_post_html( $this->view_post( 'a', $share ) );
		$this->assertStringNotContainsString( 'name="jl_encourage"', $own );
		$this->assertStringNotContainsString( 'encouraged this', $own, 'nothing yet' );

		$other = jlife_challenges_group_post_html( $this->view_post( 'b', $share ) );
		$this->assertStringContainsString( 'id="jl-post-' . $share . '"', $other );
		$this->assertStringContainsString( 'value="' . $share . '-1-on"', $other );

		$this->assertTrue( $this->tap( 'b', $share ) );
		$own = jlife_challenges_group_post_html( $this->view_post( 'a', $share ) );
		$this->assertStringContainsString( '1 person encouraged this', $own );
		$this->assertStringContainsString( 'Bname', $own );
		$this->assertStringNotContainsString( 'Private', $own, 'first names only' );
		$this->assertStringNotContainsString( 'name="jl_encourage"', $own );
	}

	/**
	 * Both POST handlers refuse a request without their nonce and write nothing.
	 */
	public function test_post_handlers_require_a_nonce() {
		$this->enable();
		$share = $this->post()['share'];
		wp_set_current_user( $this->u['b'] );

		$_POST    = array( 'jl_encourage' => $share . '-1-on' );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- a request with no nonce is the point of this test.
		try {
			jlife_challenges_handle_encourage_post( $this->u['b'] );
			$this->fail( 'accepted without a nonce' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 0, $this->rows() );
		}

		$this->assertTrue( $this->tap( 'b', $share ) );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$_POST    = array( 'jl_unencourage_group' => (string) $this->g['g1'] );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- a request with no nonce is the point of this test.
		try {
			jlife_challenges_handle_left_encourage_post( $this->u['b'] );
			$this->fail( 'accepted without a nonce' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 1, $this->rows() );
		}
	}

	/**
	 * Only an organizer can switch it, and each switch is audited.
	 */
	public function test_only_an_organizer_switches_it_and_it_is_audited() {
		foreach ( array( 'a', 'outsider' ) as $who ) {
			$this->assert_denied( jlife_challenges_set_encourage_enabled( $this->u[ $who ], true ), $who );
		}
		$this->assert_denied( jlife_challenges_set_encourage_enabled( 0, true ) );
		$this->assertFalse( jlife_challenges_encourage_enabled() );
		$this->assertCount( 0, $this->toggles() );

		$this->assertTrue( jlife_challenges_set_encourage_enabled( $this->u['organizer'], true ) );
		$this->assertTrue( jlife_challenges_encourage_enabled() );
		$audit = $this->toggles();
		$this->assertCount( 1, $audit );
		$this->assertSame( $this->u['organizer'], (int) $audit[0]['actor_user_id'] );
		$this->assertSame( array( false, true ), json_decode( $audit[0]['detail'], true )['enabled'] );

		$this->assertTrue( jlife_challenges_set_encourage_enabled( $this->u['organizer'], false ) );
		$this->assertFalse( jlife_challenges_encourage_enabled() );
		$this->assertCount( 2, $this->toggles() );
	}

	/**
	 * The J-Life → Groups form: organizers with a valid nonce only.
	 */
	public function test_groups_admin_switch() {
		$fields = array(
			'op'        => 'encourage',
			'group_id'  => 0,
			'encourage' => true,
		);
		wp_set_current_user( $this->u['a'] );
		$fields['nonce'] = wp_create_nonce( jlife_challenges_groups_admin_nonce_action( 'encourage', 0 ) );
		$this->assertSame( 'forbidden', jlife_challenges_groups_admin_apply( 'POST', $fields )['code'] );

		wp_set_current_user( $this->u['organizer'] );
		$this->assertSame( 'bad_nonce', jlife_challenges_groups_admin_apply( 'POST', array( 'nonce' => 'wrong' ) + $fields )['code'] );
		$fields['nonce'] = wp_create_nonce( jlife_challenges_groups_admin_nonce_action( 'encourage', 0 ) );
		$this->assertSame( 'bad_method', jlife_challenges_groups_admin_apply( 'GET', $fields )['code'] );
		$this->assertFalse( jlife_challenges_encourage_enabled() );
		$this->assertCount( 0, $this->toggles() );

		$this->assertSame( 'encourage_on', jlife_challenges_groups_admin_apply( 'POST', $fields )['code'] );
		$this->assertTrue( jlife_challenges_encourage_enabled() );
		$fields['encourage'] = false;
		$this->assertSame( 'encourage_off', jlife_challenges_groups_admin_apply( 'POST', $fields )['code'] );
		$this->assertFalse( jlife_challenges_encourage_enabled() );
		$this->assertCount( 2, $this->toggles() );
	}
}
