<?php
/**
 * The selected group's name line on My Group: the member count (#360) and the
 * invite icon after it (#372).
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
		return preg_match( '#<div class="jl-group-head"><details class="jl-group-name"><summary>([^<]*)</summary></details> <span class="jl-member-count">([^<]*)</span>#', $html, $m ) ? $m[1] . ' ' . $m[2] : '';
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
	 * The icon follows the count on the same line, links to the selected group's own invite section and has a
	 * name for people who cannot see it (#372).
	 */
	public function test_invite_icon_follows_the_count_and_targets_the_selected_group() {
		$a = $this->u['a'];
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $a, $this->g['g2'] ) );
		foreach ( array( 'g1', 'g2' ) as $key ) {
			$id   = (int) $this->g[ $key ];
			$html = jlife_challenges_group_body( jlife_challenges_group_view( $a, $id ) );
			$this->assertMatchesRegularExpression( '#<span class="jl-member-count">[^<]*</span><a class="jl-invite-icon" href="\#jl-invite-group-' . $id . '" aria-label="Invite someone" title="Invite someone"><svg [^>]*aria-hidden="true" focusable="false">(<(circle|path) [^>]*/>)+</svg></a></div>#', $html );
			$this->assertSame( 1, substr_count( $html, 'class="jl-invite-icon"' ) );
			$this->assertSame( 1, substr_count( $html, 'id="jl-invite-group-' . $id . '"' ), 'the target is on the page' );
			$this->assertSame( 1, substr_count( $html, 'class="jl-invite-target"' ) );
		}
	}

	/**
	 * A hostile or very long name is escaped and printed whole; truncation is only visual.
	 */
	public function test_group_name_is_escaped_and_never_shortened() {
		global $wpdb;
		$name = '"><img src=x onerror=alert(1)> & O\'Neil ' . str_repeat( 'Nhóm đọc Kinh Thánh ', 2 );
		$wpdb->update( jlife_challenges_table( 'groups' ), array( 'name' => $name ), array( 'id' => (int) $this->g['g1'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture: stored past the input filter.
		$html = jlife_challenges_group_body( jlife_challenges_group_view( $this->u['a'], $this->g['g1'] ) );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( '<summary>' . esc_html( $name ) . '</summary>', $html );
	}

	/**
	 * The icon and the member's no-code line in Vietnamese.
	 */
	public function test_vietnamese_invite_labels() {
		$force = static fn() => 'vi';
		$dir   = static fn( $path, $domain ) => 'jlife-challenges' === $domain ? dirname( __DIR__ ) . '/languages/' : $path;
		add_filter( 'determine_locale', $force, 99 );
		add_filter( 'lang_dir_for_domain', $dir, 10, 2 );
		unload_textdomain( 'jlife-challenges', true );
		$html = jlife_challenges_group_body( jlife_challenges_group_view( $this->u['a'], $this->g['g1'] ) );
		remove_filter( 'determine_locale', $force, 99 );
		remove_filter( 'lang_dir_for_domain', $dir, 10 );
		unload_textdomain( 'jlife-challenges', true );
		$this->assertStringContainsString( 'aria-label="Mời thêm người" title="Mời thêm người"', $html );
		$this->assertStringContainsString( 'Người lập nhóm hoặc ban tổ chức có thể giúp bạn.', $html );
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
