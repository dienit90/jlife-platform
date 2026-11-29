<?php
/**
 * Group limits set in wp-admin (#284): defaults, the J-Life → Groups form,
 * and changing a limit in the middle of a campaign.
 *
 * @package jlife-challenges
 */

/**
 * Tests for the group-limit settings.
 */
class Test_Group_Limits extends Jlife_Challenges_TestCase {

	/**
	 * A fresh adult, solo in the campaign.
	 *
	 * @return int User ID.
	 */
	private function adult() {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertIsInt( jlife_challenges_enroll_solo( $id, $this->campaign, 'adult' ) );
		return $id;
	}

	/**
	 * IDs of a user's active groups.
	 *
	 * @param int $user_id User.
	 * @return int[]
	 */
	private function groups_of( $user_id ) {
		return array_map( 'intval', array_column( jlife_challenges_active_memberships( $this->campaign, $user_id ), 'group_id' ) );
	}

	/**
	 * Post the limits form as a user.
	 *
	 * @param int         $user_id     Acting user.
	 * @param int         $max_groups  Posted group limit.
	 * @param int         $max_started Posted start limit.
	 * @param string|null $nonce       Nonce (null = a valid one).
	 * @return array Result.
	 */
	private function post_limits( $user_id, $max_groups, $max_started, $nonce = null ) {
		wp_set_current_user( $user_id );
		return jlife_challenges_groups_admin_apply(
			'POST',
			array(
				'op'          => 'limits',
				'group_id'    => 0,
				'nonce'       => null === $nonce ? wp_create_nonce( jlife_challenges_groups_admin_nonce_action( 'limits', 0 ) ) : $nonce,
				'max_groups'  => $max_groups,
				'max_started' => $max_started,
			)
		);
	}

	/**
	 * With nothing saved, both limits are 4 (owner decision on #284).
	 */
	public function test_defaults_are_four() {
		delete_option( 'jlife_challenges_max_groups' );
		delete_option( 'jlife_challenges_max_started_groups' );
		$this->assertSame( 4, jlife_challenges_max_groups() );
		$this->assertSame( 4, jlife_challenges_max_started_groups() );
	}

	/**
	 * At the default, an adult can start four groups and a fifth is refused.
	 */
	public function test_an_adult_can_start_four_groups_by_default() {
		delete_option( 'jlife_challenges_max_groups' );
		delete_option( 'jlife_challenges_max_started_groups' );
		$u = $this->adult();
		foreach ( array( 'One', 'Two', 'Three', 'Four' ) as $name ) {
			$this->assertIsArray( jlife_challenges_start_group( $u, $name ) );
		}
		$this->assertCount( 4, $this->groups_of( $u ) );
		$this->assertFalse( jlife_challenges_can_start_group( $u ) );
		$this->assertWPError( jlife_challenges_start_group( $u, 'Five' ) );
		$this->assertCount( 4, $this->groups_of( $u ) );
	}

	/**
	 * An organizer saves both limits from J-Life → Groups; the change is audited.
	 */
	public function test_an_organizer_saves_the_limits() {
		$r = $this->post_limits( $this->u['organizer'], 5, 2 );
		$this->assertSame( 'limits_saved', $r['code'] );
		$this->assertSame( 5, jlife_challenges_max_groups() );
		$this->assertSame( 2, jlife_challenges_max_started_groups() );
		global $wpdb;
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'audit_log' ) . ' WHERE action = %s', 'group_limits_changed' ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * A participant, a bad nonce, or out-of-range numbers change nothing.
	 */
	public function test_refused_changes_leave_the_limits_alone() {
		$this->assertSame( 'forbidden', $this->post_limits( $this->u['a'], 6, 6 )['code'] );
		$this->assertSame( 'bad_nonce', $this->post_limits( $this->u['organizer'], 6, 6, 'nope' )['code'] );
		$this->assertSame( 'limits_invalid', $this->post_limits( $this->u['organizer'], 0, 1 )['code'] );
		$this->assertSame( 'limits_invalid', $this->post_limits( $this->u['organizer'], JLIFE_CHALLENGES_GROUP_LIMIT_CEILING + 1, 1 )['code'] );
		$this->assertSame( 'limits_invalid', $this->post_limits( $this->u['organizer'], 3, 4 )['code'], 'no more starts than groups' );
		$this->assertSame( 3, jlife_challenges_max_groups() );
		$this->assertSame( 3, jlife_challenges_max_started_groups() );
		$this->assertWPError( jlife_challenges_set_group_limits( $this->u['a'], 4, 4 ) );
	}

	/**
	 * Raising the limit mid-campaign opens a slot at once.
	 */
	public function test_raising_mid_campaign_opens_a_slot() {
		$u = $this->adult();
		foreach ( array( 'One', 'Two', 'Three' ) as $name ) {
			jlife_challenges_start_group( $u, $name );
		}
		$this->assertFalse( jlife_challenges_can_start_group( $u ) );
		$this->assertTrue( jlife_challenges_set_group_limits( $this->u['organizer'], 4, 4 ) );
		$this->assertTrue( jlife_challenges_can_start_group( $u ) );
		$this->assertIsArray( jlife_challenges_start_group( $u, 'Four' ) );
	}

	/**
	 * Lowering the limit mid-campaign removes nobody and keeps their sharing,
	 * but refuses a new join until they are under it.
	 */
	public function test_lowering_mid_campaign_removes_nobody() {
		$u = $this->adult();
		foreach ( array( 'One', 'Two', 'Three' ) as $name ) {
			jlife_challenges_start_group( $u, $name );
		}
		$mine = $this->groups_of( $u );
		$this->assertTrue( jlife_challenges_set_group_limits( $this->u['organizer'], 1, 1 ) );
		$this->assertSame( $mine, $this->groups_of( $u ), 'still in all three groups' );
		$this->assertSame( $mine, jlife_challenges_clean_group_ids( $mine ), 'can still share to every group they are in' );
		$code = jlife_challenges_reset_invite( $this->u['organizer'], $this->g['g1'] );
		$this->assertSame( 'jlife_group_limit', jlife_challenges_join_with_code( $u, $code, 'adult' )->get_error_code() );
		$this->assertFalse( jlife_challenges_can_start_group( $u ) );
	}

	/**
	 * The Groups page shows the form with the current values.
	 */
	public function test_the_groups_page_shows_the_limits_form() {
		wp_set_current_user( $this->u['organizer'] );
		$html = jlife_challenges_groups_admin_html( jlife_challenges_groups_admin_view( $this->u['organizer'] ) );
		$this->assertStringContainsString( 'Group limits', $html );
		$this->assertStringContainsString( 'name="jl_max_groups"', $html );
		$this->assertStringContainsString( '<option value="3" selected=\'selected\'>3</option>', $html );
		$this->assertStringContainsString( 'value="limits"', $html );
	}
}
