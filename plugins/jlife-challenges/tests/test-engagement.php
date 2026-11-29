<?php
/**
 * J-Life → Engagement overview (#287 part 1, docs/challenges-engine-design.md §4l):
 * organizers only, people counted once however many groups they are in, the
 * definitions of reflections and shares, and no names or text on the page.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tests read and set the custom tables directly.

/**
 * Engagement overview tests.
 */
class Test_Engagement extends Jlife_Challenges_TestCase {

	/**
	 * The picture on Day 3 (2026-12-22):
	 * - a (Group One, also joins Group Two) sent Day 1 on time and shared it to both groups;
	 * - b (Group One) has only a draft; c (Group Two) nothing;
	 * - d reads alone and sent Day 1 late;
	 * - e started a group and, as its starter, sent Day 5 ahead with a scheduled share.
	 */
	public function set_up() {
		parent::set_up();
		foreach ( array( 'd', 'e' ) as $name ) {
			$this->u[ $name ] = self::factory()->user->create(
				array(
					'role'         => 'subscriber',
					'display_name' => ucfirst( $name ) . 'name Private',
				)
			);
		}
		$this->u['editor'] = self::factory()->user->create( array( 'role' => 'editor' ) );
		jlife_challenges_enroll_solo( $this->u['d'], $this->campaign, 'adult' );
		jlife_challenges_enroll_solo( $this->u['e'], $this->campaign, 'adult' );
		$this->assertIsArray( jlife_challenges_start_group( $this->u['e'], 'Started Group' ) );
		$code = jlife_challenges_reset_invite( $this->u['organizer'], $this->g['g2'] );
		$this->assertIsInt( jlife_challenges_join_with_code( $this->u['a'], $code, 'adult' ) );

		$this->assertIsArray( jlife_challenges_save_and_share( $this->u['a'], $this->campaign, 'd001', $this->soap( 'SHARED-A-MARKER' ), array( $this->g['g1'], $this->g['g2'] ) ) );
		$this->assertIsInt( jlife_challenges_save_draft( $this->u['b'], $this->campaign, 'd001', $this->soap( 'DRAFT-B-MARKER' ) ) );
		$this->set_now( '2026-12-22 18:00:00' ); // Day 3.
		$this->assertIsArray( jlife_challenges_submit( $this->u['d'], $this->campaign, 'd001', $this->soap( 'LATE-D-MARKER' ) ) );
		$started = jlife_challenges_active_memberships( $this->campaign, $this->u['e'] )[0]['group_id'];
		$this->assertIsArray( jlife_challenges_save_and_share( $this->u['e'], $this->campaign, 'd005', $this->soap( 'AHEAD-E-MARKER' ), array( (int) $started ) ) );

		// Stored times come from the real clock; pin them to the test calendar.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'enrollments' ) . " SET joined = '2026-12-01 18:00:00' WHERE campaign_id = %d", $this->campaign ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'enrollments' ) . " SET joined = '2026-12-21 18:00:00' WHERE campaign_id = %d AND user_id = %d", $this->campaign, $this->u['d'] ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'score_ledger' ) . " SET created = '2026-12-22 17:00:00' WHERE campaign_id = %d", $this->campaign ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'group_shares' ) . " SET created = '2026-12-20 18:00:00' WHERE campaign_id = %d", $this->campaign ) );
	}

	/**
	 * Back to nobody.
	 */
	public function tear_down() {
		$_GET = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The organizer's overview.
	 *
	 * @return array
	 */
	private function overview() {
		$o = jlife_challenges_engagement_overview( $this->u['organizer'], $this->campaign );
		$this->assertIsArray( $o );
		return $o;
	}

	/**
	 * Only an organizer gets the numbers.
	 */
	public function test_only_an_organizer_reads_the_overview() {
		foreach ( array( 'a', 'e', 'editor', 'outsider' ) as $who ) {
			$this->assertWPError( jlife_challenges_engagement_overview( $this->u[ $who ], $this->campaign ), $who );
		}
		$this->assertWPError( jlife_challenges_engagement_overview( 0, $this->campaign ) );
		$this->assertWPError( jlife_challenges_engagement_overview( $this->u['organizer'], 999999 ) );
	}

	/**
	 * A participant or an editor opening the page gets a 403 and no numbers.
	 */
	public function test_the_page_refuses_anyone_but_an_organizer() {
		wp_set_current_user( $this->u['e'] );
		$this->expectException( 'WPDieException' );
		jlife_challenges_engagement_admin_page();
	}

	/**
	 * People are counted once each; memberships are counted separately.
	 */
	public function test_people_are_counted_once() {
		$t = $this->overview()['totals'];
		$this->assertSame( 5, $t['people'], 'a, b, c, d, e' );
		$this->assertSame( 1, $t['solo'], 'd' );
		$this->assertSame( 4, $t['in_group'] );
		$this->assertSame( 5, $t['memberships'], 'a is in two groups' );
		$this->assertSame( 3, $t['groups'] );
		$this->assertSame( 1, $t['joined_7'], 'd joined yesterday' );
		$this->assertSame( 3, $t['max_groups'] );
	}

	/**
	 * Reflections: one per person and day, drafts left out, read-ahead shown apart.
	 */
	public function test_reflections_count_people_not_drafts() {
		$t = $this->overview()['totals'];
		$this->assertSame( 3, $t['reflected'], 'a, d (late) and e (ahead); not b, who has only a draft' );
		$this->assertSame( 2, $t['not_yet'] );
		$this->assertSame( 3, $t['active_7'] );
		$this->assertSame( 1, $t['read_ahead'] );
	}

	/**
	 * Shares: a post in two groups is two shares by one person; scheduled and hidden
	 * posts are not counted.
	 */
	public function test_shares_count_live_posts_and_people() {
		$t = $this->overview()['totals'];
		$this->assertSame( 1, $t['sharers'], 'e only scheduled one' );
		$this->assertSame( 2, $t['shares_7'] );
		$this->assertSame( 1, $t['sharers_7'] );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . jlife_challenges_table( 'group_shares' ) . " SET status = 'hidden' WHERE campaign_id = %d AND group_id = %d", $this->campaign, $this->g['g2'] ) );
		$this->assertSame( 1, $this->overview()['totals']['shares_7'] );
	}

	/**
	 * The weeks so far, by reading day; and "past 7 days" moves with the clock.
	 */
	public function test_week_by_week() {
		$o = $this->overview();
		$this->assertSame( 3, $o['today'] );
		$this->assertCount( 1, $o['weeks'] );
		$w = $o['weeks'][0];
		$this->assertSame( '2026-12-20', $w['from'] );
		$this->assertSame( '2026-12-26', $w['to'] );
		$this->assertSame( 5, $w['joined'], 'joining before Day 1 counts in week 1' );
		$this->assertSame( 3, $w['reflections'] );
		$this->assertSame( 3, $w['reflectors'] );
		$this->assertSame( 2, $w['shares'] );
		$this->assertSame( 1, $w['sharers'] );

		$this->set_now( '2027-01-05 18:00:00' ); // Day 17.
		$o = $this->overview();
		$this->assertCount( 3, $o['weeks'] );
		$this->assertSame( 0, $o['totals']['active_7'] );
		$this->assertSame( 0, $o['weeks'][2]['reflections'] );
	}

	/**
	 * Before Day 1 there are no weeks yet; after the end, every week shows.
	 */
	public function test_before_and_after_the_campaign() {
		$this->set_now( '2026-12-10 18:00:00' );
		$this->assertSame( array(), $this->overview()['weeks'] );
		$this->set_now( '2027-05-01 18:00:00' );
		$this->assertCount( (int) ceil( jlife_challenges_day_count( $this->campaign_row() ) / 7 ), $this->overview()['weeks'] );
	}

	/**
	 * The page shows numbers only: no names, no entry or share text.
	 */
	public function test_the_page_shows_no_names_or_text() {
		wp_set_current_user( $this->u['organizer'] );
		$html = jlife_challenges_engagement_admin_html(
			array(
				'campaigns' => jlife_challenges_admin_campaigns(),
				'overview'  => $this->overview(),
			)
		);
		$this->assertStringContainsString( 'People in this campaign', $html );
		$this->assertStringContainsString( 'Week by week', $html );
		foreach ( array( 'SHARED-A-MARKER', 'DRAFT-B-MARKER', 'LATE-D-MARKER', 'AHEAD-E-MARKER', 'Private', 'Started Group', 'Group One' ) as $never ) {
			$this->assertStringNotContainsString( $never, $html, $never );
		}
	}
}
