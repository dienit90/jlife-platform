<?php
/**
 * /join/ opened from an invite link says so (#323 item 2).
 *
 * @package jlife-auth
 */

// phpcs:disable WordPress.Security.NonceVerification -- tests set request globals.

/**
 * Invite-mode heading tests.
 */
class Test_Invite_Heading extends WP_UnitTestCase {

	/**
	 * Create the engine's tables once.
	 */
	public static function wpSetUpBeforeClass() {
		jlife_challenges_install_tables();
	}

	/**
	 * Back to a plain request.
	 */
	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Render /join/ and return its body.
	 *
	 * @param array $get Query arguments.
	 * @return string
	 */
	private function join_page( $get ) {
		$_GET = $get;
		$stop = static function ( $title, $body ) {
			throw new RuntimeException( $body ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test seam, never output.
		};
		add_action( 'jlife_auth_page_will_send', $stop, 10, 2 );
		try {
			jlife_auth_page_join();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_action( 'jlife_auth_page_will_send', $stop, 10 );
		}
		$this->fail( 'the page should have been sent' );
	}

	/**
	 * Only a prefilled code in invite mode changes the heading.
	 */
	public function test_the_invited_heading_needs_a_code_in_the_address() {
		$invited = 'been invited to a group</h1>';
		$line    = 'to join the group.';
		$page    = $this->join_page( array( 'code' => 'ABCD2345' ) ); // A made-up code.
		$this->assertStringContainsString( $invited, $page );
		$this->assertStringContainsString( $line, $page );
		$this->assertStringNotContainsString( 'Join the Bible Marathon</h1>', $page );
		$this->assertStringContainsString( 'value="ABCD2345"', $page );

		foreach ( array(
			array(),
			array( 'code' => '' ),
			array(
				'code' => 'ABCD2345',
				'mode' => 'solo',
			),
			array(
				'code' => 'ABCD2345',
				'mode' => 'start',
			),
		) as $get ) {
			$page = $this->join_page( $get );
			$this->assertStringNotContainsString( $invited, $page );
			$this->assertStringNotContainsString( $line, $page );
		}
		$this->assertStringContainsString( 'Join the Bible Marathon</h1>', $this->join_page( array() ) );
	}
}
