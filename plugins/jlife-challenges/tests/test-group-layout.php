<?php
/**
 * Responsive group layout keeps the existing gated content intact (#315 PR B).
 *
 * @package jlife-challenges
 */

/**
 * Layout-only regression checks.
 */
class Test_Group_Layout extends Jlife_Challenges_TestCase {

	/**
	 * The feed and all forms remain single copies in their original source order.
	 */
	public function test_phone_source_order_and_controls_are_unchanged() {
		$a = $this->u['a'];
		wp_set_current_user( $a );
		jlife_challenges_save_and_share( $a, $this->campaign, 'd001', $this->soap( 'Layout post A' ), array( $this->g['g1'] ) );
		foreach ( array( false, true ) as $two_groups ) {
			if ( $two_groups ) {
				$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $a, $this->g['g2'] ) );
			}
			$view              = jlife_challenges_group_view( $a, $this->g['g1'] );
			$view['can_start'] = true; // Exercise the existing form renderer without changing permissions.
			$view['role']      = 'starter';
			$invite            = jlife_challenges_group_invite_html( $view );
			$body              = jlife_challenges_group_body( $view, 'Join error', 'Synthetic joined group', array( 'notice' => 'Synthetic notice' ) );
			$picker            = '';
			$this->assertNotSame( '', $invite );
			if ( $two_groups ) {
				$picker = '<nav class="jl-chips" aria-label="Your groups">';
				foreach ( $view['groups'] as $group ) {
					$picker .= '<a class="jl-chip" href="' . esc_url( add_query_arg( 'g', (int) $group['id'], home_url( '/group/' ) ) ) . '"' . ( $group['selected'] ? ' aria-current="page"' : '' ) . '>' . esc_html( $group['name'] ) . '</a>';
				}
				$picker .= '</nav>';
			}
			$jumps    = count( $view['groups'] ) < jlife_challenges_max_groups() ? '<p class="jl-group-jumps"><a href="#jl-start-group">Start a group</a> · <a href="#jl-join-group">Join with an invitation code</a></p>' : '';
			$expected = '<h1>My Group</h1>' . $jumps . '<p class="jl-ok" role="status">You joined Synthetic joined group. Entries you saved before joining stay private unless you share them.</p><p class="jl-err" role="alert">Synthetic notice</p>'
				. $picker . jlife_challenges_group_head_html( $view, true )
				. '<p>What members chose to share from their daily reading. Only this group can see this. Points are personal and never shown here.</p>'
				. jlife_challenges_group_days_html( $view['posts'] )
				. jlife_challenges_group_controls( $view, $invite )
				. jlife_challenges_join_prompt( 'Join error' ) . jlife_challenges_start_form();
			$plain    = str_replace( array( '<div class="jl-group-layout"><div class="jl-group-main">', '</div><div class="jl-group-side">' ), '', substr( $body, 0, -12 ) );
			// The start form generates a fresh anti-replay token on each render; compare everything except its random value.
			$token = '/(name="jl_start_token" value=")[^"]+/';
			$this->assertSame( preg_replace( $token, '$1TOKEN', $expected ), preg_replace( $token, '$1TOKEN', $plain ), 'removing only wrappers recovers the complete previous phone document, including fields, labels and aria links' );
			$this->assertSame( 1, substr_count( $body, 'class="jl-group-layout"' ) );
			$dom = new DOMDocument();
			@$dom->loadHTML( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- HTML5 elements in the fragment.
			$xpath = new DOMXPath( $dom );
			$this->assertSame( 1, $xpath->query( '//div[@class="jl-group-main"]//div[@class="jl-group-feed"]' )->length );
			$this->assertSame( $two_groups ? 1 : 0, $xpath->query( '//div[@class="jl-group-main"]//nav[@class="jl-chips"]' )->length );
			$line = array();
			foreach ( $xpath->query( '//div[@class="jl-group-main"]/div[@class="jl-group-head"]/*' ) as $element ) {
				$line[] = $element->nodeName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM property.
			}
			$this->assertSame( array( 'details', 'span', 'a' ), $line, 'name, member count, invite icon' );
			$this->assertSame( 1, $xpath->query( '//div[@class="jl-group-side"]/section[@class="jl-manage"]' )->length );
			$this->assertSame( 2, $xpath->query( '//div[@class="jl-group-side"]//form' )->length );
			$this->assertSame( 0, $xpath->query( '//div[@class="jl-group-main"]//form' )->length, 'own post has no report or reply form in this fixture' );
			$ids = array();
			foreach ( $xpath->query( '//*[@id]' ) as $element ) {
				$ids[] = $element->getAttribute( 'id' );
			}
			$this->assertSame( $ids, array_values( array_unique( $ids ) ), 'no duplicated IDs' );
			$this->assertSame( 1, $xpath->query( '//article' )->length );
		}
	}

	/**
	 * Membership remains the authority for what reaches the wrapped page.
	 */
	public function test_wrapped_feed_contains_no_other_group_post() {
		jlife_challenges_save_and_share( $this->u['b'], $this->campaign, 'd001', $this->soap( 'GROUP_A_ONLY' ), array( $this->g['g1'] ) );
		jlife_challenges_save_and_share( $this->u['c'], $this->campaign, 'd001', $this->soap( 'GROUP_B_SECRET' ), array( $this->g['g2'] ) );
		$html = jlife_challenges_group_body( jlife_challenges_group_view( $this->u['a'], $this->g['g1'] ) );
		$this->assertStringContainsString( 'jl-group-layout', $html );
		$this->assertStringContainsString( 'GROUP_A_ONLY', $html );
		$this->assertStringNotContainsString( 'GROUP_B_SECRET', $html );
	}

	/**
	 * Early-return states, confirmations and My shares retain their narrow shell.
	 */
	public function test_short_states_and_share_have_no_wrapper() {
		$solo = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		jlife_challenges_enroll_solo( $solo, $this->campaign, 'adult' );
		foreach ( array(
			jlife_challenges_group_view( $solo ),
			jlife_challenges_group_view( $this->u['outsider'] ),
			jlife_challenges_group_view( $this->u['a'], $this->g['g2'] ),
		) as $view ) {
			$this->assertNotSame( 'ok', $view['state'] );
			$this->assertStringNotContainsString( 'jl-group-layout', jlife_challenges_group_body( $view ) );
		}
		$share = jlife_challenges_share_view( $this->u['a'], 'd001' );
		$this->assertStringNotContainsString( 'jl-group-layout', jlife_challenges_share_body( $share ) );
		$view = jlife_challenges_group_view( $this->u['a'], $this->g['g1'] );
		foreach ( array( 'leave', 'reset' ) as $what ) {
			$this->assertStringNotContainsString( 'jl-group-layout', jlife_challenges_group_confirm( $view, $what ) );
		}
	}

	/**
	 * The name line (#372): only the name gives way, the icon is a 44px (2.75rem) target, and the line may wrap
	 * rather than scroll sideways.
	 */
	public function test_group_name_line_css() {
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own stylesheet.
		foreach ( array(
			'.jl-group-head{display:flex;flex-wrap:wrap;',
			'.jl-group-name{flex:1 1 6rem;min-width:0;max-width:max-content}',
			'text-overflow:ellipsis;white-space:nowrap;',
			'.jl-group-name[open]>summary{overflow:visible;white-space:normal;overflow-wrap:anywhere}',
			'.jl-group-head .jl-member-count{flex:none}',
			'.jl-invite-icon{flex:none;display:inline-flex;align-items:center;justify-content:center;width:2.75rem;height:2.75rem;',
			'.jl-invite [data-share-url][hidden]{display:none}',
		) as $rule ) {
			$this->assertStringContainsString( $rule, $css );
		}
	}

	/**
	 * All group layout rules require a wide screen and the new wrapper.
	 */
	public function test_group_css_guards() {
		$css  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own stylesheet.
		$tail = substr( $css, (int) strpos( $css, '/* My Group on larger screens (#315 PR B)' ) );
		$this->assertStringContainsString( 'main:has(.jl-group-layout){max-width:42rem}', $tail );
		$this->assertStringContainsString( 'main:has(.jl-group-layout){max-width:72rem}', $tail );
		$this->assertStringContainsString( 'max-width:44rem', $tail );
		$this->assertStringNotContainsString( 'sticky', $tail );
		$this->assertStringNotContainsString( '.jl-screen-group main{', $tail );
		$outer = preg_replace( '#/\*.*?\*/#s', '', $tail );
		$outer = preg_replace( '#@media \(min-width:[0-9.]+rem\)\{.*?\n\}#s', '', (string) $outer );
		$this->assertSame( '', trim( (string) $outer ) );
		preg_match_all( '/^\s*([^@{}]+)\{[^{}]*\}/m', $tail, $rules );
		foreach ( $rules[1] as $selectors ) {
			foreach ( explode( ',', trim( $selectors ) ) as $selector ) {
				$this->assertStringStartsWith( '.jl-screen-group ', $selector );
			}
		}
	}
}
