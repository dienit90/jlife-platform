<?php
/**
 * Responsive My Marathon regression checks (#315 PR A).
 *
 * @package jlife-challenges
 */

/**
 * Layout preserves the existing phone document and forms.
 */
class Test_Marathon_Layout extends Jlife_Challenges_TestCase {

	/**
	 * Removing the one wrapper recovers the entire previous document verbatim.
	 */
	public function test_phone_source_order_and_forms_are_unchanged() {
		update_option( 'jlife_reminders_mode', 'live' );
		$user_id = $this->u['a'];
		wp_set_current_user( $user_id );
		$view = jlife_challenges_marathon_view( $user_id );
		foreach ( array( false, true ) as $saved ) {
			$settings = jlife_challenges_render_reminder_settings( $user_id, $this->campaign, $saved, $saved, $saved );
			$expected = '<h1>My Marathon</h1>' . $settings
				. '<p class="jl-score">' . esc_html( sprintf( '%1$d of %2$d', $view['points'], $view['day_count'] ) ) . '</p>'
				. '<p>Every day is a fresh start. Tap any day to read it or write your SOAP.</p>'
				. jlife_questions_marathon_link_html()
				. jlife_challenges_render_grid( $view )
				. jlife_challenges_render_past_section( $user_id );
			$body     = jlife_challenges_marathon_body( $view, $user_id, $this->campaign, $saved, $saved, $saved );
			$this->assertSame( 1, substr_count( $body, '<div class="jl-marathon-layout">' ) );
			$this->assertSame( $expected, str_replace( '<div class="jl-marathon-layout">', '', substr( $body, 0, -6 ) ), 'all content, labels, aria links, fields and source order stay byte-for-byte identical' );
			foreach ( array( 'jl-language-form', 'jl-bible-picker', 'jl-reminder-toggle', 'jl-grid', 'jl-score' ) as $hook ) {
				$this->assertSame( 1, substr_count( $body, 'class="' . $hook . '"' ), $hook );
			}
		}
	}

	/**
	 * Only My Marathon with the wrapper can widen; other shells stay compact.
	 */
	public function test_other_screens_have_no_marathon_wrapper() {
		foreach ( array( 'today', 'group', 'marathon', 'public', '' ) as $active ) {
			$this->assertStringNotContainsString( 'jl-marathon-layout', jlife_challenges_page_html( 'Screen', '', $active ) );
		}
		foreach ( array( 'screens.php', 'past-campaigns.php', 'questions-screens.php', 'share-screens.php', 'reading-page.php' ) as $file ) {
			$source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own source.
			$this->assertSame( 'screens.php' === $file ? 1 : 0, substr_count( $source, '<div class="jl-marathon-layout">' ), $file );
		}
		$auth = (string) file_get_contents( dirname( __DIR__, 2 ) . '/jlife-auth/includes/pages.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own source.
		$this->assertStringNotContainsString( 'jl-marathon-layout', $auth, 'sign-in and join have no wrapper' );
	}

	/**
	 * All new rules are screen-scoped, gated by minimum width and never sticky.
	 */
	public function test_marathon_css_guards_and_width_caps() {
		$css  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own stylesheet.
		$tail = substr( $css, (int) strpos( $css, '/* My Marathon on larger screens (#315)' ) );
		$tail = explode( '/* My Group on larger screens', $tail )[0];
		$this->assertStringContainsString( 'main:has(.jl-marathon-layout){max-width:42rem}', $tail );
		$this->assertStringContainsString( 'main:has(.jl-marathon-layout){max-width:48rem}', $tail );
		$this->assertStringContainsString( '.jl-grid,', $tail );
		$this->assertStringContainsString( 'max-width:28rem', $tail );
		$this->assertStringContainsString( '.jl-settings{max-width:36rem}', $tail );
		$this->assertStringNotContainsString( 'sticky', $tail );
		$this->assertStringNotContainsString( '.jl-screen-marathon main{', $tail );
		$outer = preg_replace( '#/\*.*?\*/#s', '', $tail );
		$outer = preg_replace( '#@media \(min-width:[0-9.]+rem\)\{.*?\n\}#s', '', (string) $outer );
		$this->assertSame( '', trim( (string) $outer ) );
		preg_match_all( '/^\s*([^@{}]+)\{[^{}]*\}/m', $tail, $rules );
		foreach ( $rules[1] as $selectors ) {
			foreach ( explode( ',', trim( $selectors ) ) as $selector ) {
				$this->assertStringStartsWith( '.jl-screen-marathon ', $selector );
			}
		}
	}
}
