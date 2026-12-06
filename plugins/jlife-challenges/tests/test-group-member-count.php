<?php
/**
 * The member count beside the selected group's heading on My Group (#360).
 *
 * @package jlife-challenges
 */

/**
 * Member count tests.
 */
class Test_Group_Member_Count extends Jlife_Challenges_TestCase {

	/**
	 * The count markup on one viewer's My Group page for one group ('' = none).
	 *
	 * @param int $user_id  Viewer.
	 * @param int $group_id Group asked for.
	 * @return string The heading's text, name and count.
	 */
	private function heading( $user_id, $group_id ) {
		$html = jlife_challenges_group_body( jlife_challenges_group_view( $user_id, $group_id ) );
		return preg_match( '#<p class="jl-day">([^<]*) <span class="jl-member-count">([^<]*)</span></p>#', $html, $m ) ? $m[1] . ' ' . $m[2] : '';
	}

	/**
	 * A fresh adult, solo in the campaign.
	 *
	 * @return int
	 */
	private function adult() {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertNotWPError( jlife_challenges_enroll_solo( $id, $this->campaign, 'adult' ) );
		return $id;
	}

	/**
	 * A starter alone is 1 member; a joiner makes 2 for both; leaving takes it back. The feed is empty throughout.
	 */
	public function test_count_follows_joining_and_leaving_with_an_empty_feed() {
		$starter = $this->adult();
		$joiner  = $this->adult();
		$group   = jlife_challenges_start_group( $starter, 'Synthetic' );
		$this->assertNotWPError( $group );
		$id = (int) $group['id'];
		$this->assertSame( array(), jlife_challenges_group_view( $starter, $id )['posts'] );
		$this->assertSame( 'Synthetic (1 member)', $this->heading( $starter, $id ) );

		$this->assertNotWPError( jlife_challenges_join_with_code( $joiner, $group['invite_code'], 'adult' ) );
		$this->assertSame( 'Synthetic (2 members)', $this->heading( $starter, $id ) );
		$this->assertSame( 'Synthetic (2 members)', $this->heading( $joiner, $id ) );

		$this->assertTrue( jlife_challenges_leave_group( $joiner, $id ) );
		$this->assertSame( 'Synthetic (1 member)', $this->heading( $starter, $id ) );
		$this->assertSame( '', $this->heading( $joiner, $id ), 'someone who left sees no count' );

		// Rejoining reuses the one membership row, so the person is counted once.
		$this->assertNotWPError( jlife_challenges_join_with_code( $joiner, $group['invite_code'], 'adult' ) );
		$this->assertSame( 'Synthetic (2 members)', $this->heading( $starter, $id ) );
	}

	/**
	 * Each group shows its own count, only for the selected heading, never on the pills.
	 */
	public function test_switching_groups_shows_each_own_count() {
		$a = $this->u['a'];
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $a, $this->g['g2'] ) );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->adult(), $this->g['g2'] ) );
		$this->assertSame( 'Group One (2 members)', $this->heading( $a, $this->g['g1'] ) );
		$this->assertSame( 'Group Two (3 members)', $this->heading( $a, $this->g['g2'] ) );
		$html = jlife_challenges_group_body( jlife_challenges_group_view( $a, $this->g['g2'] ) );
		$this->assertSame( 1, substr_count( $html, 'jl-member-count' ) );
	}

	/**
	 * An inactive enrollment is not counted, and a disabled group shows no count.
	 */
	public function test_inactive_enrollment_and_disabled_group() {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
			jlife_challenges_table( 'enrollments' ),
			array( 'status' => 'withdrawn' ),
			array(
				'campaign_id' => $this->campaign,
				'user_id'     => $this->u['b'],
			)
		);
		$this->assertSame( 'Group One (1 member)', $this->heading( $this->u['a'], $this->g['g1'] ) );
		$this->assertSame( '', $this->heading( $this->u['b'], $this->g['g1'] ) );

		$this->assertNotWPError( jlife_challenges_disable_group( $this->u['organizer'], $this->g['g1'] ) );
		$view = jlife_challenges_group_view( $this->u['a'], $this->g['g1'] );
		$this->assertArrayNotHasKey( 'member_count', $view );
		$this->assertStringNotContainsString( 'jl-member-count', jlife_challenges_group_body( $view ) );
	}

	/**
	 * Outsiders, members of other groups and people in another campaign get no count.
	 */
	public function test_no_count_without_feed_access() {
		$other = jlife_challenges_create_campaign(
			$this->u['organizer'],
			array(
				'campaign_key' => 'practice-' . wp_generate_password( 6, false ),
				'plan_id'      => 'rpl-life-and-teachings-of-jesus-2026',
				'title'        => 'Practice (test)',
				'start_date'   => '2026-12-20',
				'end_date'     => '2027-04-02',
				'status'       => 'active',
			)
		);
		$this->assertIsInt( $other );
		$elsewhere = jlife_challenges_create_group( $this->u['organizer'], $other, 'Elsewhere' )['id'];
		$stranger  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $stranger, $elsewhere ) );

		foreach ( array(
			array( $this->u['outsider'], $this->g['g1'] ),
			array( $this->u['organizer'], $this->g['g1'] ),
			array( $this->u['c'], $this->g['g1'] ),
			array( $stranger, $this->g['g1'] ),
			array( $this->u['a'], $elsewhere ),
		) as list( $viewer, $group_id ) ) {
			$view = jlife_challenges_group_view( $viewer, $group_id );
			$this->assertNotSame( 'ok', $view['state'] );
			$this->assertArrayNotHasKey( 'member_count', $view );
			$this->assertStringNotContainsString( 'jl-member-count', jlife_challenges_group_body( $view ) );
		}
		$this->assertSame( 'Elsewhere (1 member)', $this->heading( $stranger, $elsewhere ) );
		$this->assertSame( 'Group One (2 members)', $this->heading( $this->u['a'], $this->g['g1'] ) );
	}

	/**
	 * Vietnamese has one form for both numbers.
	 */
	public function test_vietnamese_wording() {
		$force = static fn() => 'vi';
		$dir   = static fn( $path, $domain ) => 'jlife-challenges' === $domain ? dirname( __DIR__ ) . '/languages/' : $path;
		add_filter( 'determine_locale', $force, 99 );
		add_filter( 'lang_dir_for_domain', $dir, 10, 2 );
		unload_textdomain( 'jlife-challenges', true );
		$one = jlife_challenges_member_count_html( 1 );
		$two = jlife_challenges_member_count_html( 2 );
		remove_filter( 'determine_locale', $force, 99 );
		remove_filter( 'lang_dir_for_domain', $dir, 10 );
		unload_textdomain( 'jlife-challenges', true );
		$this->assertStringContainsString( '>(1 thành viên)<', $one );
		$this->assertStringContainsString( '>(2 thành viên)<', $two );
		$this->assertStringContainsString( '>(1 member)<', jlife_challenges_member_count_html( 1 ) );
	}
}
