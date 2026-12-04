<?php
/**
 * Starter's thoughts on the daily screens (#333, broadening #209): a group
 * starter's released share for the selected day shows to that group's other
 * members whether it was scheduled ahead or shared on the day, above the
 * writing heading; Ask the Pastors follows the form's buttons. Access-control
 * cases for docs/challenges-engine-design.md §4i ("Starter's thoughts").
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tests read the plugin's own tables directly.

/**
 * Starter's thoughts tests.
 */
class Test_Starter_Thoughts extends Jlife_Challenges_TestCase {

	/**
	 * The starter, their group "Alpha" and a plain member of it.
	 *
	 * @var array
	 */
	private $s = array();

	/**
	 * Day 2 opens Dec 21 00:00 Pacific = 08:00 UTC.
	 */
	const DAY2_OPENS = '2026-12-21 08:00:00';

	/**
	 * A starter (own group "Alpha") and a member of it, on Day 1.
	 */
	public function set_up() {
		parent::set_up();
		$starter = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'first_name' => 'Sam',
			)
		);
		$member  = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'first_name' => 'Mia',
			)
		);
		$this->assertIsInt( jlife_challenges_enroll_solo( $starter, $this->campaign, 'adult' ) );
		$made = jlife_challenges_start_group( $starter, 'Alpha' );
		$this->assertIsArray( $made );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $member, (int) $made['id'] ) );
		$this->s = array(
			'starter' => $starter,
			'member'  => $member,
			'group'   => (int) $made['id'],
		);
	}

	/**
	 * Submit a complete entry for a day and share it with the given groups.
	 *
	 * @param int    $user_id   Author.
	 * @param string $day       Day key.
	 * @param string $tag       Text marker.
	 * @param int[]  $group_ids Groups.
	 * @return int Entry ID.
	 */
	private function post( $user_id, $day, $tag, $group_ids ) {
		$r = jlife_challenges_save_and_share( $user_id, $this->campaign, $day, $this->soap( $tag ), $group_ids );
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_code() : '' );
		$this->assertSame( 'shared', $r['share']['status'], wp_json_encode( $r['share'] ) );
		return (int) $r['entry_id'];
	}

	/**
	 * One share row.
	 *
	 * @param int $entry_id Entry.
	 * @param int $group_id Group.
	 * @return array|null
	 */
	private function share_row( $entry_id, $group_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'group_shares' ) . ' WHERE entry_id = %d AND group_id = %d', $entry_id, $group_id ), ARRAY_A );
	}

	/**
	 * Set a person's role in a group directly (a role change with no membership event).
	 *
	 * @param int    $user_id  User.
	 * @param int    $group_id Group.
	 * @param string $role     starter|member.
	 */
	private function set_role( $user_id, $group_id, $role ) {
		global $wpdb;
		$wpdb->update(
			jlife_challenges_table( 'group_members' ),
			array( 'role' => $role ),
			array(
				'group_id' => $group_id,
				'user_id'  => $user_id,
			)
		);
	}

	/**
	 * The marker tags of the thoughts a viewer gets for a day ('' = none).
	 *
	 * @param int    $viewer Viewer.
	 * @param string $day    Day key.
	 * @return string
	 */
	private function thoughts( $viewer, $day = 'd001' ) {
		$tags = array();
		foreach ( jlife_challenges_leader_thoughts( $viewer, jlife_challenges_get_campaign( $this->campaign ), $day ) as $t ) {
			$tags[] = preg_match( '/\(([^)]+)\)/', (string) $t['body'], $m ) ? $m[1] : '?';
		}
		return implode( '|', $tags );
	}

	/**
	 * A starter's same-day share shows at once to the group's members, without advance metadata, a second share or a cron run.
	 */
	public function test_a_same_day_starter_share_shows_at_once() {
		$entry = $this->post( $this->s['starter'], 'd001', 'same-day-words', array( $this->s['group'] ) );
		$row   = $this->share_row( $entry, $this->s['group'] );
		$this->assertSame( 'shared', $row['status'] );
		$this->assertSame( '0', (string) $row['advance'], 'The advance flag keeps its meaning.' );
		$this->assertSame( '1', (string) $row['starter'] );

		$view = jlife_challenges_day_view( $this->s['member'], 'd001' );
		$this->assertCount( 1, $view['leader_thoughts'] );
		$html = jlife_challenges_render_leader_thoughts( $view );
		$this->assertStringContainsString( '<details class="jl-leader-thoughts"><summary>Alpha’s Starter’s thoughts</summary>', $html );
		$this->assertStringContainsString( 'same-day-words', $html );
		$this->assertStringContainsString( '>Sam<', $html );

		// My Group is unchanged: a same-day post is not badged or sorted as an advance post.
		$posts = jlife_challenges_group_view( $this->s['member'], $this->s['group'] )['posts'];
		$this->assertFalse( $posts[0]['leader'] );
		// The author's own post is not repeated for them.
		$this->assertSame( '', $this->thoughts( $this->s['starter'] ) );
	}

	/**
	 * A share made after the reading day (late) by the starter counts too, for that day only.
	 */
	public function test_a_late_starter_share_shows_for_its_own_day() {
		$this->set_now( self::DAY2_OPENS );
		$this->post( $this->s['starter'], 'd001', 'late-words', array( $this->s['group'] ) );
		$this->assertSame( 'late-words', $this->thoughts( $this->s['member'], 'd001' ) );
		$this->assertSame( '', $this->thoughts( $this->s['member'], 'd002' ), 'A revisited day shows its own thoughts, not today\'s.' );
	}

	/**
	 * Scheduled ahead: invisible before release, then the same collapsed panel.
	 */
	public function test_a_scheduled_share_shows_only_after_release() {
		$r = jlife_challenges_save_and_share( $this->s['starter'], $this->campaign, 'd002', $this->soap( 'ahead-words' ), array( $this->s['group'] ) );
		$this->assertSame( 'scheduled', $this->share_row( (int) $r['entry_id'], $this->s['group'] )['status'] );
		$this->assertSame( '', $this->thoughts( $this->s['member'], 'd002' ) );
		$this->set_now( self::DAY2_OPENS );
		$this->assertSame( 'ahead-words', $this->thoughts( $this->s['member'], 'd002' ) );
	}

	/**
	 * Starter of A and member of B: only A gets starter guidance; ordinary members' posts never qualify.
	 */
	public function test_starter_guidance_is_per_group_and_never_from_ordinary_members() {
		$enrollment = jlife_challenges_active_enrollment( $this->campaign, $this->s['starter'] );
		$this->assertIsInt( jlife_challenges_add_membership( $this->u['organizer'], $enrollment, jlife_challenges_get_group( $this->g['g1'] ) ) );
		$entry = $this->post( $this->s['starter'], 'd001', 'both-groups', array( $this->s['group'], $this->g['g1'] ) );
		$this->assertSame( '0', (string) $this->share_row( $entry, $this->g['g1'] )['starter'] );
		$this->assertSame( 'both-groups', $this->thoughts( $this->s['member'] ) );
		$this->assertSame( '', $this->thoughts( $this->u['a'] ), 'Group One gets an ordinary post, not guidance.' );

		$this->post( $this->s['member'], 'd001', 'member-words', array( $this->s['group'] ) );
		$this->post( $this->u['b'], 'd001', 'b-words', array( $this->g['g1'] ) );
		$this->assertSame( '', $this->thoughts( $this->u['a'] ) );
		$this->assertStringNotContainsString( 'member-words', $this->thoughts( $this->s['starter'] ) );
		// Outsiders, another group and a person with no group get nothing.
		$this->assertSame( '', $this->thoughts( $this->u['c'] ) );
		$this->assertSame( '', $this->thoughts( $this->u['outsider'] ) );
		$this->assertSame( '', $this->thoughts( 0 ) );
	}

	/**
	 * Role-time policy: the role at the time of the share decides; role changes alone never promote or retract.
	 */
	public function test_role_is_recorded_at_share_time() {
		// An ordinary member's post is not promoted when they later become a starter.
		$plain = $this->post( $this->s['member'], 'd001', 'was-plain', array( $this->s['group'] ) );
		$this->set_role( $this->s['member'], $this->s['group'], 'starter' );
		$this->assertSame( '', $this->thoughts( $this->s['starter'] ) );
		$this->assertSame( '0', (string) $this->share_row( $plain, $this->s['group'] )['starter'] );
		$this->set_role( $this->s['member'], $this->s['group'], 'member' );

		// A released starter post stays after the author loses the role (as #209's released advance shares do).
		$this->post( $this->s['starter'], 'd001', 'kept-words', array( $this->s['group'] ) );
		$this->set_role( $this->s['starter'], $this->s['group'], 'member' );
		$this->assertSame( 'kept-words', $this->thoughts( $this->s['member'] ) );

		// A re-share by someone who is no longer the starter neither adds nor drops the flag it already had.
		$entry = $this->post( $this->s['starter'], 'd001', 'kept-edited', array( $this->s['group'] ) );
		$this->assertSame( '1', (string) $this->share_row( $entry, $this->s['group'] )['starter'] );
		$this->assertSame( 'kept-edited', $this->thoughts( $this->s['member'] ) );
	}

	/**
	 * Historical rows (before v14) are not backfilled: a same-day starter post stays ordinary; an advance post still shows.
	 */
	public function test_historical_rows_are_not_backfilled() {
		$entry = $this->post( $this->s['starter'], 'd001', 'historical', array( $this->s['group'] ) );
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'group_shares' ), array( 'starter' => 0 ), array( 'id' => (int) $this->share_row( $entry, $this->s['group'] )['id'] ) );
		$this->assertSame( '', $this->thoughts( $this->s['member'] ) );
		$wpdb->update(
			jlife_challenges_table( 'group_shares' ),
			array( 'advance' => 1 ),
			array( 'id' => (int) $this->share_row( $entry, $this->s['group'] )['id'] )
		);
		$this->assertSame( 'historical', $this->thoughts( $this->s['member'] ) );
	}

	/**
	 * Drafts, private submissions, removed and hidden shares, and readers who left never see starter thoughts.
	 */
	public function test_private_removed_hidden_and_departed_cases_expose_nothing() {
		$this->assertIsInt( jlife_challenges_save_draft( $this->s['starter'], $this->campaign, 'd001', $this->soap( 'draft-words' ) ) );
		$this->assertSame( '', $this->thoughts( $this->s['member'] ) );
		$private = jlife_challenges_save_and_share( $this->s['starter'], $this->campaign, 'd001', $this->soap( 'private-first' ), array() );
		$this->assertSame( 'none', $private['share']['status'] );
		$this->assertSame( '', $this->thoughts( $this->s['member'] ), 'A submitted entry stays private until shared.' );
		$this->post( $this->s['starter'], 'd001', 'private-first', array( $this->s['group'] ) );
		$share = $this->share_row( (int) $private['entry_id'], $this->s['group'] );
		$this->assertSame( 'private-first', $this->thoughts( $this->s['member'] ) );

		$this->assertTrue( jlife_challenges_unshare( $this->s['starter'], (int) $share['id'] ) );
		$this->assertSame( '', $this->thoughts( $this->s['member'] ), 'Removed is gone from both screens.' );
		$this->assertStringNotContainsString( 'private-first', wp_json_encode( jlife_challenges_group_view( $this->s['member'], $this->s['group'] ) ) );

		$this->post( $this->s['starter'], 'd001', 'shared-again', array( $this->s['group'] ) );
		$this->assertSame( 'shared-again', $this->thoughts( $this->s['member'] ) );
		$this->assertTrue( jlife_challenges_hide_share( $this->u['organizer'], (int) $share['id'], 'reason' ) );
		$this->assertSame( '', $this->thoughts( $this->s['member'] ), 'Hidden is never shown.' );
	}

	/**
	 * A member who leaves stops seeing the group's starter thoughts at once.
	 */
	public function test_a_member_who_leaves_sees_nothing() {
		$this->post( $this->s['starter'], 'd001', 'for-members', array( $this->s['group'] ) );
		$this->assertSame( 'for-members', $this->thoughts( $this->s['member'] ) );
		$this->assertTrue( jlife_challenges_leave_group( $this->s['member'], $this->s['group'] ) );
		$this->assertSame( '', $this->thoughts( $this->s['member'] ) );
	}

	/**
	 * Two groups with starter posts render one labelled, collapsed panel each.
	 */
	public function test_one_panel_per_group() {
		$this->set_role( $this->u['b'], $this->g['g1'], 'starter' );
		$enrollment = jlife_challenges_active_enrollment( $this->campaign, $this->s['member'] );
		$this->assertIsInt( jlife_challenges_add_membership( $this->u['organizer'], $enrollment, jlife_challenges_get_group( $this->g['g1'] ) ) );
		$this->post( $this->s['starter'], 'd001', 'alpha-words', array( $this->s['group'] ) );
		$this->post( $this->u['b'], 'd001', 'one-words', array( $this->g['g1'] ) );

		$html = jlife_challenges_render_leader_thoughts( jlife_challenges_day_view( $this->s['member'], 'd001' ) );
		$this->assertSame( 2, substr_count( $html, '<details class="jl-leader-thoughts">' ) );
		$this->assertStringContainsString( 'Alpha’s Starter’s thoughts', $html );
		$this->assertStringContainsString( 'Group One’s Starter’s thoughts', $html );
		$this->assertStringNotContainsString( '<details class="jl-leader-thoughts" open', $html );
	}

	/**
	 * The panels sit in the writing column right before the form's heading; Ask the Pastors follows the buttons, outside the form.
	 */
	public function test_order_on_today_and_soap() {
		update_option( 'jlife_questions_enabled', '1' );
		$this->post( $this->s['starter'], 'd001', 'order-words', array( $this->s['group'] ) );
		wp_set_current_user( $this->s['member'] );
		foreach ( array( 'new', 'submitted' ) as $state ) {
			if ( 'submitted' === $state ) {
				$this->post( $this->s['member'], 'd001', 'mine', array( $this->s['group'] ) );
			}
			$view = jlife_challenges_day_view( $this->s['member'], 'd001' );
			foreach ( array( jlife_challenges_today_body( $view ), jlife_challenges_soap_body( $view ) ) as $html ) {
				$write  = strpos( $html, 'class="jl-col-write"' );
				$panel  = strpos( $html, 'jl-leader-thoughts' );
				$form   = strpos( $html, '<form method="post" class="jl-soap"' );
				$label  = strpos( $html, '<label for="jl-text">' );
				$button = strpos( $html, 'value="submit" class="jl-button jl-primary"' );
				$end    = strpos( $html, '</form>', $form );
				$ask    = strpos( $html, 'Have a Bible question? Ask the Pastors' );
				$this->assertNotFalse( $panel );
				$this->assertLessThan( $panel, $write, 'In the writing column.' );
				$this->assertLessThan( $form, $panel, 'Before the form.' );
				$this->assertLessThan( $label, $form );
				$this->assertStringContainsString( '</details><form method="post" class="jl-soap"', $html, 'Nothing else between the panel and the form.' );
				$this->assertLessThan( $end, $button );
				$this->assertGreaterThan( $end, $ask, 'Ask the Pastors after the form, outside it.' );
				$this->assertSame( 1, substr_count( $html, 'Have a Bible question? Ask the Pastors' ), 'One entry point.' );
				$this->assertStringContainsString( '/ask/?day=d001', $html );
			}
		}
		$this->assertStringContainsString( 'Save changes', jlife_challenges_today_body( jlife_challenges_day_view( $this->s['member'], 'd001' ) ) );
	}

	/**
	 * The new label reads naturally in Vietnamese.
	 */
	public function test_label_has_vietnamese() {
		$catalog = include dirname( __DIR__ ) . '/languages/jlife-challenges-vi.l10n.php';
		$this->assertSame( 'Suy nghĩ của người lập nhóm %s', $catalog['messages']['%s’s Starter’s thoughts'] );
	}
}
