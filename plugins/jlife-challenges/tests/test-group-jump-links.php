<?php
/**
 * My Group's jump links to the start and join forms (#323 item 2).
 *
 * @package jlife-challenges
 */

/**
 * The link row names only forms that are on the page.
 */
class Test_Group_Jump_Links extends Jlife_Challenges_TestCase {

	const START = '<a href="#jl-start-group">Start a group</a>';
	const JOIN  = '<a href="#jl-join-group">Join with an invitation code</a>';

	/**
	 * Each link is present exactly when its anchor target is.
	 *
	 * @param string $html  Page body.
	 * @param bool   $start Start form expected.
	 * @param bool   $join  Join form expected.
	 */
	private function assert_links( $html, $start, $join ) {
		foreach ( array(
			array( $start, self::START, 'id="jl-start-group"' ),
			array( $join, self::JOIN, 'id="jl-join-group"' ),
		) as list( $expected, $link, $target ) ) {
			$this->assertSame( $expected ? 1 : 0, substr_count( $html, $link ), $link );
			$this->assertSame( $expected ? 1 : 0, substr_count( $html, $target ), $target );
		}
		$this->assertSame( ( $start || $join ) ? 1 : 0, substr_count( $html, 'jl-group-jumps' ) );
	}

	/**
	 * A member, with and without the right to start; and a solo reader.
	 */
	public function test_links_follow_the_rendered_forms() {
		$view              = jlife_challenges_group_view( $this->u['a'], $this->g['g1'] );
		$view['can_start'] = true;
		$html              = jlife_challenges_group_body( $view );
		$this->assert_links( $html, true, true );
		$this->assertLessThan( strpos( $html, 'jl-group-layout' ), strpos( $html, 'jl-group-jumps' ), 'above the feed' );

		$view['can_start']  = false;
		$view['start_note'] = 'Synthetic note';
		$this->assert_links( jlife_challenges_group_body( $view ), false, true );

		$solo = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		jlife_challenges_enroll_solo( $solo, $this->campaign, 'adult' );
		$view              = jlife_challenges_group_view( $solo );
		$view['can_start'] = true;
		$this->assert_links( jlife_challenges_group_body( $view ), true, true );
		$view['can_start'] = false;
		$this->assert_links( jlife_challenges_group_body( $view ), false, true );
	}

	/**
	 * At the group limit neither form is shown, so neither link is.
	 */
	public function test_no_links_at_the_group_limit() {
		update_option( 'jlife_challenges_max_groups', 1 );
		$view              = jlife_challenges_group_view( $this->u['a'], $this->g['g1'] );
		$view['can_start'] = true;
		$this->assert_links( jlife_challenges_group_body( $view ), false, false );
	}

	/**
	 * A person who is not enrolled, or is refused the group, has no forms and no links.
	 */
	public function test_no_links_without_forms() {
		foreach ( array(
			jlife_challenges_group_view( $this->u['outsider'] ),
			jlife_challenges_group_view( $this->u['a'], $this->g['g2'] ),
		) as $view ) {
			$this->assert_links( jlife_challenges_group_body( $view ), false, false );
		}
	}
}
