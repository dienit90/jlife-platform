<?php
/**
 * Pages that can carry an invite code in the address (/join?code=) tell the
 * browser not to pass that address on as a referrer (#330, under #323), and
 * load nothing from another site. Test data is fake (.test) only.
 *
 * @package jlife-auth
 */

// phpcs:disable WordPress.Security.NonceVerification -- tests drive the pages with crafted requests.

/**
 * Referrer policy tests.
 */
class Test_Referrer_Policy extends WP_UnitTestCase {

	/**
	 * The headers the page was about to send.
	 *
	 * @var array|null
	 */
	private $seen = null;

	/**
	 * The page that was about to be sent.
	 *
	 * @var string
	 */
	private $html = '';

	/**
	 * Create the engine's tables once.
	 */
	public static function wpSetUpBeforeClass() {
		jlife_challenges_install_tables();
	}

	/**
	 * Record what a page sends, and stop before its exit.
	 */
	public function set_up() {
		parent::set_up();
		$this->seen = null;
		$this->html = '';
		add_filter(
			'jlife_auth_page_headers',
			function ( $headers ) {
				$this->seen = $headers;
				return $headers;
			}
		);
		add_action(
			'jlife_auth_page_will_send',
			function ( $title, $body ) {
				$this->html = jlife_auth_page_html( $title, $body );
				throw new RuntimeException( 'page sent' );
			},
			10,
			2
		);
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
	}

	/**
	 * Clean request state.
	 */
	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Run a page callable until it would send its page.
	 *
	 * @param callable $page Page function.
	 */
	private function run_page( $page ) {
		try {
			$page();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'page sent', $e->getMessage() );
		}
		$this->assertIsArray( $this->seen, 'the page set its headers' );
	}

	/**
	 * /join with a code in the address sends no referrer, is not cached and is not indexed.
	 */
	public function test_join_with_a_code_sends_referrer_policy_no_referrer() {
		$_GET['code'] = 'ABCD2345'; // A made-up code.
		$this->run_page( 'jlife_auth_page_join' );
		$this->assertSame( 'no-referrer', $this->seen['Referrer-Policy'] );
		$this->assertSame( 'noindex, nofollow', $this->seen['X-Robots-Tag'] );
		$this->assertStringContainsString( 'text/html', $this->seen['Content-Type'] );
		$this->assertStringContainsString( '<meta name="referrer" content="no-referrer">', $this->html, 'and the page says so itself' );
	}

	/**
	 * Every join mode and the sign-in page send it, with or without a code.
	 */
	public function test_every_join_and_signin_page_sends_it() {
		foreach ( array( 'solo', 'start', 'invite', 'wait', '' ) as $mode ) {
			$this->seen   = null;
			$_GET['mode'] = $mode;
			$this->run_page( 'jlife_auth_page_join' );
			$this->assertSame( 'no-referrer', $this->seen['Referrer-Policy'], "join mode {$mode}" );
		}
		$this->seen = null;
		$_GET       = array();
		$this->run_page( 'jlife_auth_page_signin' );
		$this->assertSame( 'no-referrer', $this->seen['Referrer-Policy'], 'sign-in' );
	}

	/**
	 * The page with the code echoed into its form loads no asset from another site.
	 */
	public function test_join_page_loads_nothing_from_another_site() {
		$_GET['code'] = 'ABCD2345';
		$this->run_page( 'jlife_auth_page_join' );
		$parts = wp_parse_url( home_url() );
		$own   = $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ); // The site's own host and port.
		preg_match_all( '/(?:src|href|action|data-src)="(https?:)?\/\/([^\/"]+)/i', $this->html, $m );
		foreach ( $m[2] as $host ) {
			$this->assertSame( $own, $host, 'a link or asset on another host: ' . $host );
		}
		$this->assertDoesNotMatchRegularExpression( '/<(script|link|img|iframe)[^>]+(src|href)="https?:\/\/(?!' . preg_quote( $own, '/' ) . ')/i', $this->html );
		$this->assertDoesNotMatchRegularExpression( '/@import|url\(\s*[\'"]?https?:/i', $this->html, 'no remote CSS' );
	}
}
