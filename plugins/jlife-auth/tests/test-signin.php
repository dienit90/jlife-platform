<?php
/**
 * Sign-in and join (#58): codes, enumeration, rate limits, accounts,
 * age band, language, consent, session rules.
 *
 * @package jlife-auth
 */

/**
 * Sign-in tests.
 */
class Test_Signin extends WP_UnitTestCase {

	/**
	 * Organizer user.
	 *
	 * @var int
	 */
	private $organizer = 0;

	/**
	 * Invite code for the test group.
	 *
	 * @var string
	 */
	private $invite = '';

	/**
	 * Campaign ID.
	 *
	 * @var int
	 */
	private $campaign = 0;

	/**
	 * Create the engine's tables once.
	 */
	public static function wpSetUpBeforeClass() {
		jlife_challenges_install_tables();
	}

	/**
	 * A campaign with one group, and a clean mailbox.
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
		// The test site's domain is "localhost", which makes WordPress's default
		// sender (wordpress@localhost) an invalid address.
		add_filter( 'wp_mail_from', static fn() => 'jlife@example.test' );
		$this->organizer = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->campaign  = jlife_challenges_create_campaign(
			$this->organizer,
			array(
				'campaign_key' => 'auth-' . wp_generate_password( 6, false ),
				'plan_id'      => 'rpl-test',
				'title'        => 'Test',
				'start_date'   => '2026-12-20',
				'end_date'     => '2027-04-02',
				'status'       => 'active',
			)
		);
		$this->invite    = jlife_challenges_create_group( $this->organizer, $this->campaign, 'Group One' )['invite_code'];
	}

	/**
	 * Emails sent so far.
	 *
	 * @return array
	 */
	private function sent() {
		$mailer = tests_retrieve_phpmailer_instance();
		return $mailer->mock_sent;
	}

	/**
	 * The code in the most recent email.
	 *
	 * @return string
	 */
	private function last_code() {
		$sent = $this->sent();
		$this->assertNotEmpty( $sent, 'an email was sent' );
		preg_match( '/\b(\d{6})\b/', end( $sent )['body'], $m );
		return $m[1] ?? '';
	}

	/**
	 * Join details.
	 *
	 * @param array $over Overrides.
	 * @return array
	 */
	private function join_input( $over = array() ) {
		return array_merge(
			array(
				'email'       => 'newcomer@example.test',
				'first_name'  => 'Linh',
				'invite_code' => $this->invite,
				'age_band'    => 'adult',
				'locale'      => 'vi',
			),
			$over
		);
	}

	/**
	 * Unknown and known addresses get the same answer; only real accounts get mail.
	 */
	public function test_no_account_enumeration() {
		$this->assertTrue( jlife_auth_request_code( 'nobody@example.test', 'signin' ) );
		$this->assertCount( 0, $this->sent(), 'no email for an unknown address' );
		self::factory()->user->create( array( 'user_email' => 'member@example.test' ) );
		$this->assertTrue( jlife_auth_request_code( 'member@example.test', 'signin' ) );
		$this->assertCount( 1, $this->sent() );
	}

	/**
	 * The email carries a 6-digit code; storage holds only a hash.
	 */
	public function test_code_email_and_storage() {
		self::factory()->user->create( array( 'user_email' => 'member@example.test' ) );
		jlife_auth_request_code( 'Member@Example.test ', 'signin' );
		$code = $this->last_code();
		$this->assertMatchesRegularExpression( '/^\d{6}$/', $code );
		$sent = $this->sent();
		$body = end( $sent )['body'];
		$this->assertStringContainsString( 'Your 6-digit verification code: ' . $code, $body, 'the email names the verification code' );
		$this->assertStringEndsWith( ' verification code', end( $sent )['subject'] );
		$stored = get_transient( jlife_auth_code_key( 'member@example.test' ) );
		$this->assertStringNotContainsString( $code, wp_json_encode( $stored ), 'only a hash is stored' );
	}

	/**
	 * #350: the two kinds of code are named apart, in both languages.
	 */
	public function test_code_terminology_catalog() {
		$vi = require dirname( __DIR__ ) . '/languages/jlife-auth-vi.l10n.php';
		$m  = $vi['messages'];
		$this->assertSame( 'Mã số xác nhận %s của bạn', $m['Your %s verification code'] );
		$this->assertSame( 'Gửi mã số xác nhận', $m['Send verification code'] );
		$this->assertSame( 'Mã tự mời nhóm (gồm chữ cái và chữ số)', $m['Group invitation code (letters and numbers)'] );
		$this->assertStringContainsString( '6-digit verification code', jlife_auth_join_form( 'invite', array( 'invited' => true ), '' ) );
		$this->assertStringContainsString( 'Group invitation code (letters and numbers)', jlife_auth_join_form( 'invite', array(), '' ) );
	}

	/**
	 * A correct code signs in once; it cannot be reused.
	 */
	public function test_code_is_single_use() {
		$uid = self::factory()->user->create( array( 'user_email' => 'member@example.test' ) );
		jlife_auth_request_code( 'member@example.test', 'signin' );
		$code = $this->last_code();
		$r    = jlife_auth_complete( 'member@example.test', $code );
		$this->assertSame( $uid, $r['user_id'] );
		$this->assertWPError( jlife_auth_complete( 'member@example.test', $code ) );
	}

	/**
	 * Five wrong guesses void the code, even if the right one follows.
	 */
	public function test_wrong_guesses_void_the_code() {
		self::factory()->user->create( array( 'user_email' => 'member@example.test' ) );
		jlife_auth_request_code( 'member@example.test', 'signin' );
		$code  = $this->last_code();
		$wrong = '000000' === $code ? '111111' : '000000';
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertWPError( jlife_auth_complete( 'member@example.test', $wrong ) );
		}
		$this->assertWPError( jlife_auth_complete( 'member@example.test', $code ), 'locked after 5 wrong guesses' );
	}

	/**
	 * Expired codes do not work.
	 */
	public function test_expired_code() {
		self::factory()->user->create( array( 'user_email' => 'member@example.test' ) );
		jlife_auth_request_code( 'member@example.test', 'signin' );
		$code             = $this->last_code();
		$key              = jlife_auth_code_key( 'member@example.test' );
		$state            = get_transient( $key );
		$state['expires'] = time() - 1;
		set_transient( $key, $state, 60 );
		$this->assertWPError( jlife_auth_complete( 'member@example.test', $code ) );
	}

	/**
	 * Rate limits apply the same way to known and unknown addresses.
	 */
	public function test_rate_limits() {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( jlife_auth_request_code( 'nobody@example.test', 'signin' ) );
		}
		$this->assertSame( 'jlife_auth_slow_down', jlife_auth_request_code( 'nobody@example.test', 'signin' )->get_error_code() );
	}

	/**
	 * Assert one IP gets exactly this many codes, each for a different address.
	 *
	 * @param string $ip    Requester IP.
	 * @param int    $count How many requests should be accepted.
	 */
	private function assert_ip_allows( $ip, $count ) {
		for ( $i = 1; $i <= $count; $i++ ) {
			$this->assertTrue( jlife_auth_request_code( "p{$i}.{$count}@example.test", 'signin', array(), $ip ), "request {$i} accepted" );
		}
		$refused = jlife_auth_request_code( "over.{$count}@example.test", 'signin', array(), $ip );
		$this->assertWPError( $refused, 'the next one is refused' );
		$this->assertSame( 'jlife_auth_slow_down', $refused->get_error_code() );
	}

	/**
	 * One IP gets 30 codes an hour; the 31st is refused with the message (#323 D2).
	 */
	public function test_ip_limit_is_30_per_hour() {
		$this->assertSame( 30, jlife_auth_ip_limit() );
		$this->assert_ip_allows( '203.0.113.9', 30 );
		$this->assertSame(
			'Too many verification code requests from this network or for this email. Please wait up to an hour, or try again on mobile data.',
			jlife_auth_request_code( 'again@example.test', 'signin', array(), '203.0.113.9' )->get_error_message()
		);
		$this->assertTrue( jlife_auth_request_code( 'elsewhere@example.test', 'signin', array(), '203.0.113.10' ), 'another network is unaffected' );
	}

	/**
	 * Mail is intercepted: 30 code emails leave for one IP, and the 31st sends none.
	 */
	public function test_ip_limit_bounds_the_emails_sent() {
		$to = array();
		add_filter(
			'pre_wp_mail',
			static function ( $pre, $atts ) use ( &$to ) {
				$to[] = $atts['to'];
				return true;
			},
			20,
			2
		);
		for ( $i = 1; $i <= 30; $i++ ) {
			$this->assertTrue( jlife_auth_request_code( "join{$i}@example.test", 'join', array(), '203.0.113.30' ) );
		}
		$this->assertCount( 30, $to );
		$this->assertCount( 30, array_unique( $to ) );
		$this->assertWPError( jlife_auth_request_code( 'join31@example.test', 'join', array(), '203.0.113.30' ) );
		$this->assertCount( 30, $to, 'the refused request sends nothing' );
	}

	/**
	 * The event-day override raises or lowers the per-IP limit, not the per-email one,
	 * and clearing it restores the default.
	 */
	public function test_ip_limit_override() {
		$this->assertSame( 'saved', jlife_auth_set_ip_limit_override( 40 ) );
		$this->assert_ip_allows( '203.0.113.20', 40 );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( jlife_auth_request_code( 'same@example.test', 'signin', array(), '203.0.113.21' ) );
		}
		$this->assertWPError( jlife_auth_request_code( 'same@example.test', 'signin', array(), '203.0.113.21' ), 'per-email limit unchanged' );
		$this->assertSame( 'saved', jlife_auth_set_ip_limit_override( '2', '1' ) );
		$this->assert_ip_allows( '203.0.113.22', 2 );
		jlife_auth_clear_ip_limit_override();
		$this->assertSame( 30, jlife_auth_ip_limit() );
		$this->assertNull( jlife_auth_ip_limit_override() );
	}

	/**
	 * Invalid values are refused, large ones capped, and the override lapses.
	 */
	public function test_ip_limit_override_is_checked() {
		foreach ( array( null, 0, -5, '', 'lots', '60.5', 60.5, true, array( 60 ) ) as $n => $bad ) {
			$this->assertWPError( jlife_auth_set_ip_limit_override( $bad ), "limit case {$n}" );
		}
		foreach ( array( 0, 73, 'day', 1.5 ) as $n => $bad ) {
			$this->assertWPError( jlife_auth_set_ip_limit_override( 60, $bad ), "hours case {$n}" );
		}
		$this->assertSame( 30, jlife_auth_ip_limit() );

		$this->assertSame( 'saved', jlife_auth_set_ip_limit_override( 5000, 72 ) );
		$this->assertSame( 200, jlife_auth_ip_limit() );
		$this->assertEqualsWithDelta( time() + 72 * HOUR_IN_SECONDS, jlife_auth_ip_limit_override()['expires'], 5 );

		// Hand-written or damaged stored values.
		$later = time() + HOUR_IN_SECONDS;
		$cases = array(
			array( 60, 30 ),
			array( array( 'limit' => 60 ), 30 ),
			array(
				array(
					'limit'   => 'lots',
					'expires' => $later,
				),
				30,
			),
			array(
				array(
					'limit'   => 60,
					'expires' => time() - 1,
				),
				30,
			),
			array(
				array(
					'limit'   => 5000,
					'expires' => $later,
				),
				200,
			),
		);
		foreach ( $cases as $n => list( $stored, $expected ) ) {
			update_option( JLIFE_AUTH_IP_LIMIT_OPTION, $stored );
			$this->assertSame( $expected, jlife_auth_ip_limit(), "stored case {$n}" );
		}
	}

	/**
	 * Repeating a set or a clear changes nothing and still succeeds.
	 */
	public function test_ip_limit_override_repeats_are_successful_no_ops() {
		$now = time();
		$this->assertSame( 'saved', jlife_auth_set_ip_limit_override( 60, 12, $now ) );
		$this->assertSame( 'unchanged', jlife_auth_set_ip_limit_override( 60, 12, $now ) );
		$this->assertSame( 60, jlife_auth_ip_limit() );
		$this->assertSame( 'removed', jlife_auth_clear_ip_limit_override() );
		$this->assertSame( 'absent', jlife_auth_clear_ip_limit_override() );
		$this->assertSame( 30, jlife_auth_ip_limit() );
	}

	/**
	 * A write that does not reach storage is an error, for a new and an existing override.
	 */
	public function test_ip_limit_override_failed_save_is_an_error() {
		$block = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_' . JLIFE_AUTH_IP_LIMIT_OPTION, $block, 10, 2 );
		$this->assertWPError( jlife_auth_set_ip_limit_override( 60 ) );
		$this->assertSame( 30, jlife_auth_ip_limit() );
		remove_filter( 'pre_update_option_' . JLIFE_AUTH_IP_LIMIT_OPTION, $block, 10 );

		$this->assertSame( 'saved', jlife_auth_set_ip_limit_override( 60 ) );
		add_filter( 'pre_update_option_' . JLIFE_AUTH_IP_LIMIT_OPTION, $block, 10, 2 );
		$this->assertWPError( jlife_auth_set_ip_limit_override( 90 ) );
		$this->assertSame( 60, jlife_auth_ip_limit() );
	}

	/**
	 * A delete that removes no row is an error, and the override stays.
	 */
	public function test_ip_limit_override_failed_clear_is_an_error() {
		$this->assertSame( 'saved', jlife_auth_set_ip_limit_override( 60 ) );
		$block = static function ( $query ) {
			$is_delete = 0 === strpos( $query, 'DELETE' ) && false !== strpos( $query, JLIFE_AUTH_IP_LIMIT_OPTION );
			return $is_delete ? $query . ' AND 1 = 0' : $query;
		};
		add_filter( 'query', $block );
		$result = jlife_auth_clear_ip_limit_override();
		remove_filter( 'query', $block );
		$this->assertWPError( $result );
		$this->assertSame( 60, jlife_auth_ip_limit() );
	}

	/**
	 * The Vietnamese file has the rate-limit message, in the #350 wording.
	 */
	public function test_rate_limit_message_has_vietnamese() {
		$vi = require dirname( __DIR__ ) . '/languages/jlife-auth-vi.l10n.php';
		$this->assertArrayHasKey( 'Too many verification code requests from this network or for this email. Please wait up to an hour, or try again on mobile data.', $vi['messages'] );
		$this->assertStringContainsString( 'mã số xác nhận', $vi['messages']['Too many verification code requests from this network or for this email. Please wait up to an hour, or try again on mobile data.'] );
	}

	/**
	 * Joining creates the account with first name and language, enrolls with the age band,
	 * and requires consent before anything else.
	 */
	public function test_join_creates_participant_and_enrollment() {
		$this->assertTrue( jlife_auth_start_join( $this->join_input( array( 'age_band' => 'minor' ) ) ) );
		$r = jlife_auth_complete( 'newcomer@example.test', $this->last_code() );
		$this->assertSame( 'join', $r['purpose'] );
		$user = get_userdata( $r['user_id'] );
		$this->assertSame( 'Linh', $user->first_name );
		$this->assertSame( array( 'subscriber' ), $user->roles );
		$this->assertSame( 'vi', get_user_meta( $r['user_id'], 'locale', true ) );
		$this->assertTrue( jlife_auth_needs_consent( $r['user_id'] ) );
		$this->assertNull( jlife_challenges_get_enrollment( $this->campaign, $r['user_id'] ), 'not enrolled before consent' );

		jlife_auth_record_consent( $r['user_id'] );
		$this->assertFalse( jlife_auth_needs_consent( $r['user_id'] ) );
		$this->assertSame( '', jlife_auth_test_confirm_join( $r['user_id'] ) );
		$this->assertSame( 'minor', jlife_challenges_get_enrollment( $this->campaign, $r['user_id'] )['age_band'] );
		$this->assertSame( JLIFE_AUTH_CONSENT_VERSION, jlife_challenges_get_enrollment( $this->campaign, $r['user_id'] )['consent_version'] );
	}

	/**
	 * Join input is checked before any code is sent.
	 */
	public function test_join_validation() {
		$this->assertSame( 'jlife_invite_invalid', jlife_auth_start_join( $this->join_input( array( 'invite_code' => 'WRONG123' ) ) )->get_error_code() );
		$this->assertSame( 'jlife_auth_age', jlife_auth_start_join( $this->join_input( array( 'age_band' => 'child' ) ) )->get_error_code(), 'under-13s cannot join' );
		$this->assertSame( 'jlife_auth_name', jlife_auth_start_join( $this->join_input( array( 'first_name' => '' ) ) )->get_error_code() );
		$this->assertCount( 0, $this->sent() );
	}

	/**
	 * An existing account joining reuses the account; joining twice keeps one group.
	 */
	public function test_existing_account_join() {
		$uid = self::factory()->user->create( array( 'user_email' => 'newcomer@example.test' ) );
		jlife_auth_start_join( $this->join_input() );
		$r = jlife_auth_complete( 'newcomer@example.test', $this->last_code() );
		$this->assertSame( $uid, $r['user_id'] );
		$this->assertSame( '', jlife_auth_test_confirm_join( $uid ) );
		jlife_auth_start_join( $this->join_input() );
		$again = jlife_auth_complete( 'newcomer@example.test', $this->last_code() );
		$this->assertSame( $uid, $again['user_id'] );
		$this->assertNotSame( '', $again['notice'], 'tells them they are already in a group' );
	}

	/**
	 * Participants stay signed in through the campaign, never reach wp-admin, never see the admin bar.
	 */
	public function test_session_rules() {
		$participant = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertSame( 180 * DAY_IN_SECONDS, jlife_auth_cookie_expiration( 14 * DAY_IN_SECONDS, $participant, true ) );
		$this->assertSame( 14 * DAY_IN_SECONDS, jlife_auth_cookie_expiration( 14 * DAY_IN_SECONDS, $this->organizer, true ), 'staff keep the default' );
		$this->assertTrue( jlife_auth_should_block_admin( $participant, 'index.php' ) );
		$this->assertFalse( jlife_auth_should_block_admin( $participant, 'admin-ajax.php' ) );
		$this->assertFalse( jlife_auth_should_block_admin( $this->organizer, 'index.php' ) );
		wp_set_current_user( $participant );
		$this->assertFalse( jlife_auth_show_admin_bar( true ) );
		$this->assertFalse( jlife_auth_needs_consent( $this->organizer ), 'staff are not asked for participant consent' );
	}

	/**
	 * Where sign-in continues: empty or off-site targets go home; on-site targets are kept.
	 */
	public function test_redirect_target() {
		unset( $_REQUEST['redirect_to'] );
		$this->assertSame( home_url( '/' ), jlife_auth_redirect_target(), 'empty target goes home (regression: redirect went nowhere)' );
		$_REQUEST['redirect_to'] = 'https://evil.example/steal';
		$this->assertSame( home_url( '/' ), jlife_auth_redirect_target(), 'off-site target refused' );
		$_REQUEST['redirect_to'] = home_url( '/reading/x/' );
		$this->assertSame( home_url( '/reading/x/' ), jlife_auth_redirect_target() );
		unset( $_REQUEST['redirect_to'] );
	}
}
