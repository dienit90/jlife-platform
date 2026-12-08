<?php
/**
 * The email's "Continue signing in" button and the confirmed join (#323).
 *
 * @package jlife-auth
 */

/**
 * Resume link and confirm step tests.
 */
class Test_Resume extends WP_UnitTestCase {

	/**
	 * Organizer.
	 *
	 * @var int
	 */
	private $organizer = 0;

	/**
	 * Campaign ID.
	 *
	 * @var int
	 */
	private $campaign = 0;

	/**
	 * Test groups by name: { id, invite_code }.
	 *
	 * @var array
	 */
	private $groups = array();

	/**
	 * Create the engine's tables once.
	 */
	public static function wpSetUpBeforeClass() {
		jlife_challenges_install_tables();
	}

	/**
	 * A campaign with two groups, a clean mailbox and a signed-out visitor.
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', static fn() => 'jlife@example.test' );
		add_filter( 'send_auth_cookies', '__return_false' );
		$this->organizer = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->campaign  = jlife_challenges_create_campaign(
			$this->organizer,
			array(
				'campaign_key' => 'rs-' . wp_generate_password( 6, false ),
				'plan_id'      => 'rpl-test',
				'title'        => 'Test',
				'start_date'   => '2026-12-20',
				'end_date'     => '2027-04-02',
				'status'       => 'active',
			)
		);
		foreach ( array( 'Grace Alpha', 'Grace Beta' ) as $name ) {
			$this->groups[ $name ] = jlife_challenges_create_group( $this->organizer, $this->campaign, $name );
		}
		wp_set_current_user( 0 );
	}

	/**
	 * Restore the request.
	 */
	public function tear_down() {
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = '/';
		parent::tear_down();
	}

	/**
	 * Request a page; a POST when there are fields.
	 *
	 * @param string $path   signin|join|consent.
	 * @param array  $get    Query arguments.
	 * @param array  $post   Form fields.
	 * @param string $method Method when there are no fields.
	 * @return string The page body, or "-> URL" for a redirect.
	 */
	private function request( $path, $get = array(), $post = array(), $method = 'GET' ) {
		$_GET                      = $get;
		$_POST                     = $post;
		$_REQUEST                  = $post + $get;
		$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : $method;
		$_SERVER['REQUEST_URI']    = add_query_arg( $get, "/{$path}/" );
		jlife_auth_refresh_translations();
		$page     = static function ( $title, $body ) {
			throw new RuntimeException( $body ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test seam, never output.
		};
		$redirect = static function ( $url ) {
			throw new RuntimeException( '-> ' . $url ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test seam, never output.
		};
		add_action( 'jlife_auth_page_will_send', $page, 10, 2 );
		add_filter( 'wp_redirect', $redirect, 1 );
		try {
			call_user_func( 'jlife_auth_page_' . $path );
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_action( 'jlife_auth_page_will_send', $page, 10 );
			remove_filter( 'wp_redirect', $redirect, 1 );
		}
		$this->fail( 'a page or a redirect was expected' );
	}

	/**
	 * Send a form found on a page, with its own fields as they stand.
	 *
	 * @param string $path  signin|join|consent.
	 * @param string $html  Page holding the form.
	 * @param array  $typed What the person adds or presses.
	 * @param string $step  The form's step.
	 * @return string As request().
	 */
	private function send_form( $path, $html, $typed, $step ) {
		foreach ( explode( '<form', $html ) as $form ) {
			if ( false !== strpos( $form, 'name="step" value="' . $step . '"' ) ) {
				preg_match_all( '/<input(?: id="[^"]*")? type="(?:hidden|text)"(?: id="[^"]*")? name="([^"]+)" value="([^"]*)"/', $form, $m );
				preg_match_all( '/<input type="radio" name="([^"]+)" value="([^"]*)" checked/', $form, $radio );
				return $this->request( $path, array(), $typed + array_map( 'html_entity_decode', array_combine( $m[1], $m[2] ) + array_combine( $radio[1], $radio[2] ) ) );
			}
		}
		$this->fail( "no {$step} form on the page" );
	}

	/**
	 * The last email: its whole body, code and resume token.
	 *
	 * @return array { body, code, token }
	 */
	private function mail() {
		$sent = tests_retrieve_phpmailer_instance()->mock_sent;
		$body = end( $sent )['body'];
		preg_match( '/\b(\d{6})\b/', $body, $code );
		preg_match( '/resume=([a-f0-9]{64})/', $body, $token );
		return array(
			'body'  => $body,
			'code'  => $code[1],
			'token' => $token[1],
		);
	}

	/**
	 * Ask to join, as the join form does, and return the email.
	 *
	 * @param string $group Group name.
	 * @param array  $over  Overrides.
	 * @return array As mail().
	 */
	private function ask( $group = 'Grace Alpha', $over = array() ) {
		$sent = jlife_auth_start_join(
			$over + array(
				'email'       => 'linh@example.test',
				'first_name'  => 'Linh',
				'invite_code' => $this->groups[ $group ]['invite_code'],
				'age_band'    => 'adult',
				'locale'      => 'en_US',
			)
		);
		$this->assertTrue( $sent );
		return $this->mail();
	}

	/**
	 * Ask to read on one's own, or to start "New Group", and return the email.
	 *
	 * @param string $mode solo|start.
	 * @param array  $over Overrides.
	 * @return array As mail().
	 */
	private function ask_mode( $mode, $over = array() ) {
		$mine = array(
			'mode'       => $mode,
			'group_name' => 'New Group',
		);
		return $this->ask( 'Grace Alpha', $over + $mine );
	}

	/**
	 * Enter an email's code from its button, with no cookies (another browser).
	 *
	 * @param array $mail As mail().
	 * @return string As request().
	 */
	private function enter( $mail ) {
		wp_set_current_user( 0 );
		return $this->send_form( 'signin', $this->request( 'signin', array( 'resume' => $mail['token'] ) ), array( 'code' => $mail['code'] ), 'verify' );
	}

	/**
	 * A participant who accepted the consent.
	 *
	 * @param string $email Address.
	 * @return int
	 */
	private function returning( $email = 'linh@example.test' ) {
		$id = self::factory()->user->create(
			array(
				'user_email' => $email,
				'first_name' => 'Linh',
			)
		);
		jlife_auth_record_consent( $id );
		return $id;
	}

	/**
	 * The names of a person's groups.
	 *
	 * @param int $user_id Participant.
	 * @return string[]
	 */
	private function groups_of( $user_id ) {
		return array_column( jlife_challenges_active_memberships( $this->campaign, $user_id ), 'name' );
	}

	/**
	 * My Group for a test group, as a redirect.
	 *
	 * @param string $group Group name.
	 * @return string
	 */
	private function my_group( $group ) {
		return '-> ' . home_url( '/group/?g=' . (int) $this->groups[ $group ]['id'] );
	}

	/**
	 * Opening the link, however often, changes nothing and gives nothing away.
	 */
	public function test_opening_the_link_only_reads() {
		$mail  = $this->ask();
		$users = count_users()['total_users'];
		$state = get_transient( jlife_auth_code_key( 'linh@example.test' ) );
		for ( $i = 0; $i < 8; $i++ ) {
			$page = $this->request( 'signin', array( 'resume' => $mail['token'] ), array(), $i % 2 ? 'HEAD' : 'GET' );
			$this->assertStringContainsString( 'Enter your 6-digit code', $page );
			foreach ( array( 'linh', 'example.test', 'Grace', $mail['code'], $this->groups['Grace Alpha']['invite_code'], 'jl_join' ) as $secret ) {
				$this->assertStringNotContainsStringIgnoringCase( $secret, str_replace( $mail['token'], '', $page ) );
			}
		}
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( $users, count_users()['total_users'] );
		$this->assertSame( $state, get_transient( jlife_auth_code_key( 'linh@example.test' ) ) );
		$this->assertFalse( get_transient( jlife_auth_tries_key( $state ) ), 'no attempt counted' );
		$this->assertStringStartsWith( '-> ' . home_url( '/consent/' ), $this->enter( $mail ), 'the code still works' );
	}

	/**
	 * Each way in says what the code is for, in both languages and both parts,
	 * with nothing the requester typed; the link holds only the token and language.
	 */
	public function test_email_says_the_journey_and_nothing_typed() {
		$lines = array(
			'invite' => array( 'joining a group on', 'tham gia một nhóm trên' ),
			'solo'   => array( 'to read on your own', 'để tự đọc một mình' ),
			'start'  => array( 'starting a group on', 'lập một nhóm trên' ),
		);
		foreach ( $lines as $mode => $want ) {
			foreach ( array( 'en_US', 'vi' ) as $i => $locale ) {
				$body = $this->ask(
					'Grace Alpha',
					array(
						'email'      => "{$mode}{$i}@example.test",
						'first_name' => 'Typedname',
						'mode'       => $mode,
						'group_name' => 'Typedgroup',
						'locale'     => $locale,
					)
				)['body'];
				$this->assertSame( 2, substr_count( $body, $want[ $i ] ), "{$mode} {$locale}: text and HTML" );
				$this->assertSame( 2, preg_match_all( '~/signin/\?resume=[a-f0-9]{64}&(?:#038;)?lang=' . ( $i ? 'vi' : 'en' ) . '["\s]~', $body ) );
				$this->assertSame( 2, substr_count( $body, $i ? 'Tiếp tục đăng nhập' : 'Continue signing in to' ) );
				$this->assertDoesNotMatchRegularExpression( '/Typed|Grace|@example/', $body );
				$this->assertStringNotContainsString( $this->groups['Grace Alpha']['invite_code'], $body );
			}
		}
		$kinds = array(
			'signin' => "You're signing in to",
			'wait'   => 'to start Dec 20.',
		);
		foreach ( $kinds as $kind => $line ) {
			$this->assertStringContainsString( $line, jlife_auth_code_message( '123456', str_repeat( 'a', 64 ), $kind )['text'] );
		}
	}

	/**
	 * A new person, in another browser: consent names the group, and accepting joins it and opens it.
	 */
	public function test_new_person_confirms_on_the_consent_page() {
		$this->assertStringStartsWith( '-> ' . home_url( '/consent/' ), $this->enter( $this->ask( 'Grace Beta', array( 'age_band' => 'minor' ) ) ) );
		$me = get_current_user_id();
		$this->assertGreaterThan( 0, $me );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ), 'not enrolled before consent' );
		$this->assertSame( '-> ' . home_url( '/consent/' ), $this->request( 'join' ), 'the confirm page cannot skip consent' );

		$page = $this->request( 'consent' );
		$this->assertStringContainsString( '<strong>Grace Beta</strong>', $page );
		$this->assertStringContainsString( 'Please tick the box', $this->send_form( 'consent', $page, array(), 'agree' ) );
		$this->assertSame( array(), $this->groups_of( $me ) );
		$this->assertSame( $this->my_group( 'Grace Beta' ), $this->send_form( 'consent', $page, array( 'agree' => '1' ), 'agree' ) );
		$this->assertSame( array( 'Grace Beta' ), $this->groups_of( $me ) );
		$e = jlife_challenges_get_enrollment( $this->campaign, $me );
		$this->assertSame( 'minor', $e['age_band'] );
		$this->assertSame( JLIFE_AUTH_CONSENT_VERSION, $e['consent_version'] );
		$this->assertSame( $this->my_group( 'Grace Beta' ), $this->send_form( 'consent', $page, array( 'agree' => '1' ), 'agree' ), 'a double tap' );
		$this->assertSame( array( 'Grace Beta' ), $this->groups_of( $me ) );
	}

	/**
	 * A returning person gets one tap, no second consent; a member goes straight to the group.
	 */
	public function test_returning_person_confirms_with_one_tap() {
		$me = $this->returning();
		$this->assertSame( '-> ' . home_url( '/join/' ), $this->enter( $this->ask() ) );
		$page = $this->request( 'join' );
		$this->assertStringContainsString( '<strong>Grace Alpha</strong>', $page );
		$this->assertStringNotContainsString( 'name="agree"', $page );
		$this->assertSame( array(), $this->groups_of( $me ) );
		$this->assertSame( $this->my_group( 'Grace Alpha' ), $this->send_form( 'join', $page, array(), 'confirm' ) );
		$this->assertSame( array( 'Grace Alpha' ), $this->groups_of( $me ) );
		$this->assertSame( $this->my_group( 'Grace Alpha' ), $this->send_form( 'join', $page, array(), 'confirm' ), 'a double tap' );
		$this->assertSame( $this->my_group( 'Grace Alpha' ), $this->enter( $this->ask() ), 'already a member' );
	}

	/**
	 * Someone else submits a join with this person's address: the newest email
	 * wins, but its group is never joined without the confirm step.
	 */
	public function test_an_unwanted_group_is_never_joined_without_confirming() {
		$me = $this->returning();
		$this->ask( 'Grace Alpha' );
		$unwanted = $this->ask( 'Grace Beta', array( 'first_name' => 'Stranger' ) );
		// The person types the newest code on their own, original page.
		$result = jlife_auth_complete( 'linh@example.test', $unwanted['code'] );
		$this->assertSame( $me, $result['user_id'] );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ) );
		wp_set_current_user( $me );
		$page = $this->request( 'join' );
		$this->assertStringContainsString( '<strong>Grace Beta</strong>', $page, 'they see which group it is' );
		$this->assertSame( '-> ' . home_url( '/' ), $this->send_form( 'join', $page, array( 'jl_skip' => '1' ), 'confirm' ) );
		$this->assertNull( jlife_auth_pending_join( $me ) );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ) );

		// A new person can accept the consent without the group.
		$this->enter( $this->ask( 'Grace Beta', array( 'email' => 'new@example.test' ) ) );
		$new  = get_current_user_id();
		$page = $this->send_form( 'consent', $this->request( 'consent' ), array( 'jl_skip' => '1' ), 'agree' );
		$this->assertStringNotContainsString( 'Grace Beta', $page );
		$this->assertTrue( jlife_auth_needs_consent( $new ), 'skipping the group is not consent' );
		$this->assertSame( '-> ' . home_url( '/' ), $this->send_form( 'consent', $page, array( 'agree' => '1' ), 'agree' ) );
		$this->assertFalse( jlife_auth_needs_consent( $new ) );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $new ) );
	}

	/**
	 * What can happen to the saved join between showing the form and sending it.
	 *
	 * @return array[]
	 */
	public function data_changed_joins() {
		$out = array();
		foreach ( array( 'replaced', 'same group again', 'expired', 'used', 'invitation reset' ) as $change ) {
			$out[ "{$change}, returning" ] = array( $change, true );
			$out[ "{$change}, new" ]       = array( $change, false );
		}
		return $out;
	}

	/**
	 * A form confirms only the exact join it showed. Otherwise nothing is joined
	 * and the page shows how things stand now.
	 *
	 * @dataProvider data_changed_joins
	 *
	 * @param string $change    What happened.
	 * @param bool   $returning Has the person already consented (the /join/ form) or not (the consent form).
	 */
	public function test_a_form_confirms_only_the_join_it_showed( $change, $returning ) {
		if ( $returning ) {
			$this->returning();
		}
		$this->enter( $this->ask( 'Grace Alpha' ) );
		$me    = get_current_user_id();
		$path  = $returning ? 'join' : 'consent';
		$shown = $this->request( $path );
		$this->assertStringContainsString( '<strong>Grace Alpha</strong>', $shown );
		if ( 'replaced' === $change ) {
			jlife_auth_complete( 'linh@example.test', $this->ask( 'Grace Beta' )['code'] );
		} elseif ( 'same group again' === $change ) {
			jlife_auth_complete( 'linh@example.test', $this->ask( 'Grace Alpha' )['code'] );
		} elseif ( 'expired' === $change ) {
			delete_transient( jlife_auth_pending_join_key( $me ) );
		} elseif ( 'used' === $change ) {
			$this->assertNotNull( jlife_auth_claim_pending_join( $me, jlife_auth_pending_join( $me )['id'] ) );
		} else {
			jlife_challenges_reset_invite( $this->organizer, (int) $this->groups['Grace Alpha']['id'] );
		}
		$page = $this->send_form( $path, $shown, array( 'agree' => '1' ), $returning ? 'confirm' : 'agree' );
		$this->assertStringContainsString( 'You were not added to a group', $page );
		$this->assertSame( array(), $this->groups_of( $me ) );
		$this->assertSame( ! $returning, jlife_auth_needs_consent( $me ) );
		$now = array(
			'replaced'         => 'Grace Beta',
			'same group again' => 'Grace Alpha',
		);
		if ( isset( $now[ $change ] ) ) {
			$this->assertStringContainsString( "<strong>{$now[ $change ]}</strong>", $page );
			$this->assertSame( $this->my_group( $now[ $change ] ), $this->send_form( $path, $page, array( 'agree' => '1' ), $returning ? 'confirm' : 'agree' ) );
			$this->assertSame( array( $now[ $change ] ), $this->groups_of( $me ) );
		} else {
			$this->assertStringNotContainsString( 'Grace', $page );
		}
	}

	/**
	 * The consent form (new person) and the /join/ form (returning person).
	 *
	 * @return array[]
	 */
	public function data_confirm_forms() {
		return array(
			'new'       => array( 'consent', 'agree' ),
			'returning' => array( 'join', 'confirm' ),
		);
	}

	/**
	 * Two taps at once: the one that loses the claim also ends in My Group.
	 *
	 * @dataProvider data_confirm_forms
	 *
	 * @param string $path Page.
	 * @param string $step The form's step.
	 */
	public function test_overlapping_taps_both_open_the_group( $path, $step ) {
		if ( 'join' === $path ) {
			$this->returning();
		}
		$this->enter( $this->ask( 'Grace Alpha' ) );
		$me   = get_current_user_id();
		$key  = jlife_auth_pending_join_key( $me );
		$page = $this->request( $path );
		$this->assertStringContainsString( 'data-jl-busy-auth', $page, 'the form uses shared busy feedback' );
		$first = static function () use ( &$first, $key, $me ) {
			remove_action( "delete_transient_{$key}", $first );
			jlife_auth_test_confirm_join( $me );
		};
		add_action( "delete_transient_{$key}", $first );
		$this->assertSame( $this->my_group( 'Grace Alpha' ), $this->send_form( $path, $page, array( 'agree' => '1' ), $step ), 'lost the claim' );
		$this->assertSame( array( 'Grace Alpha' ), $this->groups_of( $me ) );
	}

	/**
	 * Rules are checked when the join is made: the group limit, and the stored age band over the form's.
	 */
	public function test_rules_are_checked_at_the_join() {
		$me = $this->returning();
		jlife_challenges_enroll_solo( $me, $this->campaign, 'minor' );
		$this->enter( $this->ask( 'Grace Alpha', array( 'age_band' => 'adult' ) ) );
		$page = $this->request( 'join' );
		update_option( 'jlife_challenges_max_groups', 1 );
		jlife_challenges_join_with_code( $me, $this->groups['Grace Beta']['invite_code'], 'minor' );
		$html = $this->send_form( 'join', $page, array(), 'confirm' );
		$this->assertStringContainsString( esc_html( jlife_challenges_group_limit_error()->get_error_message() ), $html );
		$this->assertSame( array( 'Grace Beta' ), $this->groups_of( $me ) );
		$this->assertSame( 'minor', jlife_challenges_get_enrollment( $this->campaign, $me )['age_band'] );
	}

	/**
	 * A minor who left keeps that band when an invitation form says adult.
	 */
	public function test_a_returning_minor_stays_a_minor() {
		global $wpdb;
		$me = $this->returning();
		jlife_challenges_enroll_solo( $me, $this->campaign, 'minor' );
		$wpdb->update( jlife_challenges_table( 'enrollments' ), array( 'status' => 'removed' ), array( 'user_id' => $me ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$this->enter( $this->ask( 'Grace Alpha', array( 'age_band' => 'adult' ) ) );
		$this->assertSame( '', jlife_auth_test_confirm_join( $me ) );
		$this->assertSame( 'minor', jlife_challenges_get_enrollment( $this->campaign, $me )['age_band'] );
	}

	/**
	 * An invitation reset after the email was sent is refused, before any account is made.
	 */
	public function test_a_reset_invitation_is_refused_at_the_code() {
		$mail = $this->ask();
		jlife_challenges_reset_invite( $this->organizer, (int) $this->groups['Grace Alpha']['id'] );
		$this->assertStringContainsString( 'That group invitation code is not valid.', $this->enter( $mail ) );
		$this->assertFalse( get_user_by( 'email', 'linh@example.test' ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * "Read on my own": nothing is made before the tap, which then opens Today, also when sent twice.
	 *
	 * @dataProvider data_confirm_forms
	 *
	 * @param string $path Page.
	 * @param string $step The form's step.
	 */
	public function test_solo_is_made_by_the_tap( $path, $step ) {
		if ( 'join' === $path ) {
			$this->returning();
		}
		$this->assertStringStartsWith( '-> ' . home_url( "/{$path}/" ), $this->enter( $this->ask_mode( 'solo' ) ) );
		$me   = get_current_user_id();
		$page = $this->request( $path );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ) );
		$this->assertStringContainsString( 'You’re joining the Bible Marathon to read on your own.', $page );
		$this->assertStringContainsString( '>Start the Marathon</button>', $page );
		$this->assertSame( 'join' === $path, str_contains( $page, '>Not now</button>' ) );
		for ( $i = 0; $i < 2; $i++ ) {
			$this->assertSame( '-> ' . home_url( '/today/' ), $this->send_form( $path, $page, array( 'agree' => '1' ), $step ) );
			$this->assertCount( 1, jlife_challenges_user_enrollments( $me ) );
		}
		$this->assertSame( JLIFE_AUTH_CONSENT_VERSION, jlife_challenges_get_enrollment( $this->campaign, $me )['consent_version'] );
		$this->assertSame( array(), $this->groups_of( $me ) );
		$this->assertSame( '-> ' . home_url( '/' ), $this->enter( $this->ask_mode( 'solo' ) ), 'already enrolled: nothing to confirm' );
	}

	/**
	 * "Start a group": nothing is made before the tap. The tap shows the invitation; a second tap or a reload opens that group.
	 *
	 * @dataProvider data_confirm_forms
	 *
	 * @param string $path Page.
	 * @param string $step The form's step.
	 */
	public function test_a_group_is_started_by_the_tap_and_only_once( $path, $step ) {
		if ( 'join' === $path ) {
			$this->returning();
		}
		$this->assertStringStartsWith( '-> ' . home_url( "/{$path}/" ), $this->enter( $this->ask_mode( 'start', array( 'group_name' => 'Tom & Mai' ) ) ) );
		$me   = get_current_user_id();
		$page = $this->request( $path );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ) );
		$this->assertStringContainsString( 'You’re starting the group <strong>Tom &amp; Mai</strong>.', $page );
		$this->assertStringContainsString( '>Start the group</button>', $page );
		$ready = $this->send_form( $path, $page, array( 'agree' => '1' ), $step );
		$this->assertStringContainsString( 'Your group is ready', $ready );
		$this->assertStringContainsString( 'href="' . home_url( '/today/' ) . '"', $ready );
		$mine = jlife_challenges_active_memberships( $this->campaign, $me );
		$this->assertCount( 1, $mine );
		$this->assertSame( '-> ' . home_url( '/group/?g=' . $mine[0]['group_id'] ), $this->send_form( $path, $page, array( 'agree' => '1' ), $step ) );
		$this->assertCount( 1, $this->groups_of( $me ) );
	}

	/**
	 * The way out of a saved start or solo join makes nothing, and does not need the name or age.
	 */
	public function test_starting_or_solo_can_be_declined() {
		$this->enter( $this->ask_mode( 'start', array( 'email' => 'new@example.test' ) ) );
		$page = $this->request( 'consent' );
		$this->assertStringContainsString( '>Continue without starting a group</button>', $page );
		$page = $this->send_form( 'consent', $page, array( 'jl_skip' => '1', 'first_name' => '' ), 'agree' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- test data.
		$this->assertStringNotContainsString( 'New Group', $page );
		$this->assertStringNotContainsString( 'name="first_name"', $page );
		$this->assertSame( array(), jlife_challenges_user_enrollments( get_current_user_id() ) );

		$me = $this->returning();
		$this->enter( $this->ask_mode( 'solo' ) );
		$this->assertSame( '-> ' . home_url( '/' ), $this->send_form( 'join', $this->request( 'join' ), array( 'jl_skip' => '1' ), 'confirm' ) );
		$this->assertNull( jlife_auth_pending_join( $me ) );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ) );
	}

	/**
	 * If the choice cannot be saved, nothing is joined without the tap; the person is only signed in.
	 */
	public function test_a_failed_save_joins_nothing() {
		add_filter(
			'query',
			static fn( $sql ) => preg_match( '/^\s*(INSERT|UPDATE)\b.*_transient_(timeout_)?jlife_auth_pending_join_/s', $sql ) ? 'SELECT 0' : $sql
		);
		foreach ( array( 'invite', 'solo', 'start' ) as $mode ) {
			$email = "{$mode}@example.test";
			$r     = jlife_auth_complete( $email, $this->ask_mode( $mode, array( 'email' => $email ) )['code'] );
			$this->assertTrue( $r['pending'], $mode );
			wp_cache_flush();
			$this->assertNull( jlife_auth_pending_join( $r['user_id'] ), "{$mode}: the save failed" );
			$this->assertSame( array(), jlife_challenges_user_enrollments( $r['user_id'] ), $mode );
			$this->assertSame( array(), $this->groups_of( $r['user_id'] ), $mode );
		}
	}

	/**
	 * With no saved join, the consent button promises the Marathon only to someone enrolled or waiting for Dec 20.
	 */
	public function test_the_consent_button_without_a_saved_join() {
		$this->enter( $this->ask_mode( 'solo' ) );
		$me = get_current_user_id();
		delete_transient( jlife_auth_pending_join_key( $me ) ); // An hour later.
		$page = $this->request( 'consent' );
		$this->assertStringContainsString( '>Continue</button>', $page );
		$this->assertStringNotContainsString( 'Start the Marathon', $page );

		jlife_challenges_set_waiting_for_official( $me, 'adult' );
		$this->assertStringContainsString( '>Start the Marathon</button>', $this->request( 'consent' ), 'waiting' );
		$other = self::factory()->user->create();
		jlife_challenges_enroll_solo( $other, $this->campaign, 'adult' );
		wp_set_current_user( $other );
		$this->assertStringContainsString( '>Start the Marathon</button>', $this->request( 'consent' ), 'enrolled' );
	}

	/**
	 * If the per-person lock cannot be had, a form sent again still makes nothing twice.
	 */
	public function test_without_the_lock_nothing_is_made_twice() {
		$this->enter( $this->ask_mode( 'start' ) );
		$me    = get_current_user_id();
		$page  = $this->request( 'consent' );
		$tries = 0;
		$deny  = static function ( $sql ) use ( &$tries ) {
			if ( false === strpos( $sql, 'GET_LOCK' ) ) {
				return $sql;
			}
			++$tries;
			return 'SELECT 0';
		};
		add_filter( 'query', $deny );
		$taken = jlife_auth_claim_pending_join( $me, jlife_auth_pending_join( $me )['id'] );
		$this->assertStringContainsString( 'This page is out of date.', $this->send_form( 'consent', $page, array( 'agree' => '1' ), 'agree' ), 'the first tap is still working' );
		$this->assertSame( 1, $tries );
		$this->assertTrue( jlife_auth_needs_consent( $me ) );
		$this->assertSame( array(), $this->groups_of( $me ) );
		jlife_auth_make_pending_join( $me, $taken );
		$this->send_form( 'consent', $page, array( 'agree' => '1' ), 'agree' );
		$this->assertSame( array( 'New Group' ), $this->groups_of( $me ) );
	}

	/**
	 * With no stored age band the person can correct the name and age someone typed for them.
	 * A mistake loses nothing, and what they typed is kept.
	 *
	 * @dataProvider data_confirm_forms
	 *
	 * @param string $path Page.
	 * @param string $step The form's step.
	 */
	public function test_name_and_age_can_be_corrected( $path, $step ) {
		if ( 'join' === $path ) {
			$this->returning();
		}
		$this->enter( $this->ask( 'Grace Alpha', array( 'first_name' => 'join' === $path ? 'Stranger' : 'Linh' ) ) );
		$me   = get_current_user_id();
		$page = $this->request( $path );
		$this->assertStringContainsString( 'name="first_name" value="Linh"', $page, 'the account\'s own name' );
		$this->assertMatchesRegularExpression( '/value="adult" checked/', $page );

		$typed = array(
			'agree'      => '1',
			'first_name' => ' ',
			'age_band'   => 'minor',
		);
		$page  = $this->send_form( $path, $page, $typed, $step );
		$this->assertStringContainsString( 'Please enter your first name.', $page );
		$this->assertMatchesRegularExpression( '/value="minor" checked/', $page, 'kept' );
		$page = $this->send_form( $path, $page, array( 'age_band' => 'child', 'first_name' => 'Lan' ) + $typed, $step ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- test data.
		$this->assertStringContainsString( 'Please choose your age group.', $page );
		$this->assertStringContainsString( 'name="first_name" value="Lan"', $page, 'kept' );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ) );
		$this->assertSame( 'Linh', get_userdata( $me )->first_name );

		$this->assertSame( $this->my_group( 'Grace Alpha' ), $this->send_form( $path, $page, array( 'first_name' => "L'An " . str_repeat( 'x', 70 ) ) + $typed, $step ) );
		$user = get_userdata( $me );
		$name = "L'An " . str_repeat( 'x', 55 );
		$this->assertSame( array( $name, $name, $name ), array( $user->first_name, $user->nickname, $user->display_name ) );
		$this->assertSame( 'minor', jlife_challenges_get_enrollment( $this->campaign, $me )['age_band'] );
	}

	/**
	 * Someone who corrects the age to 13-17 cannot start a group; nothing is made, and the rest of the page still works.
	 */
	public function test_correcting_to_minor_stops_a_start() {
		$this->enter( $this->ask_mode( 'start' ) );
		$me    = get_current_user_id();
		$minor = array(
			'agree'    => '1',
			'age_band' => 'minor',
		);
		$page  = $this->send_form( 'consent', $this->request( 'consent' ), $minor, 'agree' );
		$this->assertStringContainsString( 'Only adults (18 or older) can start a group.', $page );
		$this->assertMatchesRegularExpression( '/name="agree" value="1" checked/', $page );
		$this->assertTrue( jlife_auth_needs_consent( $me ) );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ) );
		$this->assertNotNull( jlife_auth_pending_join( $me ) );
		$this->assertStringContainsString( 'Your group is ready', $this->send_form( 'consent', $page, array( 'age_band' => 'adult' ) + $minor, 'agree' ) );
	}

	/**
	 * With a stored age band the form asks for neither, and posted values change nothing.
	 */
	public function test_a_stored_age_band_hides_the_fields_and_wins() {
		$me = $this->returning();
		jlife_challenges_set_waiting_for_official( $me, 'minor' );
		$this->enter( $this->ask() );
		$page = $this->request( 'join' );
		$this->assertDoesNotMatchRegularExpression( '/name="(first_name|age_band)"/', $page );
		$crafted = array(
			'first_name' => 'Other',
			'age_band'   => 'adult',
		);
		$this->assertSame( $this->my_group( 'Grace Alpha' ), $this->send_form( 'join', $page, $crafted, 'confirm' ) );
		$this->assertSame( 'minor', jlife_challenges_get_enrollment( $this->campaign, $me )['age_band'] );
		$this->assertSame( 'Linh', get_userdata( $me )->first_name );
	}

	/**
	 * Ask for a sign-in code as the /signin/ form does, and return the email.
	 *
	 * @param string $back Page to return to.
	 * @return array As mail().
	 */
	private function ask_signin( $back ) {
		wp_set_current_user( 0 );
		$page = $this->request( 'signin', array( 'redirect_to' => $back ) );
		$this->send_form( 'signin', $page, array( 'email' => 'linh@example.test' ), 'request' );
		return $this->mail();
	}

	/**
	 * Signing in from the button opens the page the person was going to, in any browser, also
	 * after a new code. The address is never in the email or on the code screen.
	 */
	public function test_sign_in_returns_to_the_page_asked_for() {
		$me   = $this->returning();
		$back = home_url( '/share/?day=3' );
		$mail = $this->ask_signin( $back );
		$page = $this->request( 'signin', array( 'resume' => $mail['token'] ) );
		$this->send_form( 'signin', $page, array(), 'resend' );
		$new   = $this->mail();
		$page .= $this->request( 'signin', array( 'resume' => $new['token'] ) );
		$this->assertStringNotContainsString( '/share', $page . $mail['body'] . $new['body'] );
		$this->assertSame( '-> ' . $back, $this->enter( $new ) );
		$this->assertSame( $me, get_current_user_id() );

		// A saved join comes first; declining it goes on to the page.
		jlife_auth_complete( 'linh@example.test', $this->ask( 'Grace Alpha', array( 'email' => 'linh@example.test' ) )['code'] );
		$this->assertSame( '-> ' . home_url( '/join/?redirect_to=' . rawurlencode( $back ) ), '-> ' . jlife_auth_next_url( $me, $back ) );
		$skip = array(
			'step'        => 'confirm',
			'jl_skip'     => '1',
			'jl_pending'  => jlife_auth_pending_join( $me )['id'],
			'_jlife_auth' => wp_create_nonce( 'jlife_auth_join_confirm' ),
		);
		$this->assertSame( '-> ' . $back, $this->request( 'join', array( 'redirect_to' => $back ), $skip ) );
	}

	/**
	 * An address on another site is never followed, not even one that got into the stored record. A very long one is not kept.
	 */
	public function test_sign_in_never_returns_to_another_site() {
		$this->returning();
		$this->assertSame( '-> ' . home_url( '/' ), $this->enter( $this->ask_signin( 'https://evil.test/x' ) ) );
		$this->ask_signin( home_url( '/share/?x=' . str_repeat( 'a', 2000 ) ) );
		$this->assertSame( home_url( '/' ), get_transient( jlife_auth_code_key( 'linh@example.test' ) )['payload']['redirect_to'], 'too long to keep' );
		delete_transient( 'jlife_auth_rl_' . substr( jlife_auth_hash( 'rl|email|linh@example.test' ), 0, 40 ) );
		foreach ( array( array( 'redirect_to' => 'https://evil.test/x' ), array( 'redirect_to' => '//evil.test' ), array() ) as $i => $payload ) {
			jlife_auth_request_code( 'linh@example.test', 'signin', $payload );
			$this->assertSame( '-> ' . home_url( '/' ), $this->enter( $this->mail() ), "case {$i}" );
			delete_transient( 'jlife_auth_rl_' . substr( jlife_auth_hash( 'rl|email|linh@example.test' ), 0, 40 ) );
		}
	}

	/**
	 * Older, used, unknown and malformed links recover, and a token never works with another email's code.
	 */
	public function test_older_used_and_invalid_links() {
		$old  = $this->ask( 'Grace Alpha' );
		$old += array( 'page' => $this->request( 'signin', array( 'resume' => $old['token'] ) ) );
		$new  = $this->ask( 'Grace Beta' );
		$this->assertStringContainsString( 'We sent you a newer email.', $this->request( 'signin', array( 'resume' => $old['token'] ) ) );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->assertStringContainsString( 'We sent you a newer email.', $this->send_form( 'signin', $old['page'], array( 'code' => $i ? '000000' : $new['code'] ), 'verify' ) );
		}
		$this->assertSame( 0, get_current_user_id() );
		$this->assertStringStartsWith( '-> ', $this->enter( $new ), 'the newer code was not used up or guessed at' );

		$again = $this->request( 'signin', array( 'resume' => $new['token'] ) );
		$this->assertStringStartsWith( '-> ' . home_url( '/consent/' ), $again, 'tapped again on the same phone: carry on' );
		wp_set_current_user( 0 );
		foreach ( array( $new['token'], str_repeat( 'a', 64 ), 'x', '' ) as $token ) {
			$this->assertStringContainsString( 'This link no longer works.', $this->request( 'signin', array( 'resume' => $token ) ) );
		}
		$this->assertWPError( jlife_auth_complete( 'linh@example.test', $new['code'] ), 'no replay' );
	}

	/**
	 * An expired or guessed-out code with a live link can be sent again without
	 * the form, within the same limits and only while the invitation works.
	 */
	public function test_send_a_new_code_from_the_link() {
		$mail = $this->ask();
		$page = $this->request( 'signin', array( 'resume' => $mail['token'] ) );
		for ( $i = 0; $i < JLIFE_AUTH_MAX_ATTEMPTS; $i++ ) {
			$last = $this->send_form( 'signin', $page, array( 'code' => '1' ), 'verify' );
		}
		$this->assertStringContainsString( 'That code has expired.', $last );
		$this->assertStringNotContainsString( 'name="code"', $last );
		$this->assertStringContainsString( 'That code has expired.', $this->send_form( 'signin', $page, array( 'code' => $mail['code'] ), 'verify' ), 'the right code is void too' );
		$this->assertSame( '-> ' . home_url( '/signin/?resume=' . $mail['token'] . '&lang=en' ), $this->send_form( 'signin', $last, array(), 'resend' ) );
		$new = $this->mail();
		$this->assertNotSame( $mail['token'], $new['token'] );

		$key              = jlife_auth_code_key( 'linh@example.test' );
		$state            = get_transient( $key );
		$state['expires'] = time() - 1;
		set_transient( $key, $state, 60 );
		$page = $this->request( 'signin', array( 'resume' => $new['token'] ) );
		$this->assertStringContainsString( 'That code has expired.', $page );
		$this->assertStringStartsWith( '-> ', $this->send_form( 'signin', $page, array(), 'resend' ) );
		$third = $this->mail();
		$page  = $this->request( 'signin', array( 'resume' => $third['token'] ) );
		$this->assertStringContainsString( 'Too many verification code requests', $this->send_form( 'signin', $page, array(), 'resend' ) );
		$this->assertStringStartsWith( '-> ' . home_url( '/consent/' ), $this->enter( $third ) );
		$this->assertSame( 'Linh', wp_get_current_user()->first_name );
		$this->assertStringContainsString( '<strong>Grace Alpha</strong>', $this->request( 'consent' ) );
	}

	/**
	 * The sign-in form and each way in on the join form.
	 *
	 * @return array[]
	 */
	public function data_first_forms() {
		return array(
			'sign in' => array( 'signin', '' ),
			'invite'  => array( 'join', 'invite' ),
			'solo'    => array( 'join', 'solo' ),
			'start'   => array( 'join', 'start' ),
			'wait'    => array( 'join', 'wait' ),
		);
	}

	/**
	 * Send the sign-in or join form.
	 *
	 * @param string $path signin|join.
	 * @param string $mode Way in, for a join.
	 * @param array  $over Fields to change.
	 * @return string As request().
	 */
	private function first_form( $path, $mode = '', $over = array() ) {
		wp_set_current_user( 0 );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
		$post                   = $over + array(
			'step'        => 'request',
			'email'       => 'linh@example.test',
			'_jlife_auth' => wp_create_nonce( 'jlife_auth_' . $path ),
		);
		if ( 'wait' === $mode ) {
			global $wpdb;
			$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'campaign_key' => JLIFE_CHALLENGES_PILOT_PREFIX . 'x' ), array( 'id' => $this->campaign ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture: "I'll start Dec 20" is offered in the pilot only.
		}
		if ( 'join' === $path ) {
			$post += array(
				'mode'        => $mode,
				'first_name'  => 'Linh',
				'age_band'    => 'adult',
				'locale'      => 'en_US',
				'invite_code' => 'invite' === $mode ? $this->groups['Grace Alpha']['invite_code'] : '',
				'group_name'  => 'start' === $mode ? 'New Group' : '',
			);
		}
		return $this->request( $path, array(), $post );
	}

	/**
	 * How many emails were sent.
	 *
	 * @return int
	 */
	private function mails() {
		return count( tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Requests counted against a limit.
	 *
	 * @param string $bucket Bucket.
	 * @return int
	 */
	private function counted( $bucket ) {
		$state = get_transient( 'jlife_auth_rl_' . substr( jlife_auth_hash( 'rl|' . $bucket ), 0, 40 ) );
		return $state ? $state['count'] : 0;
	}

	/**
	 * A double tap: one email, counted once, the same page, and the first code and link work.
	 * The same form sends again after 30 seconds, and right after the code was used.
	 *
	 * @dataProvider data_first_forms
	 *
	 * @param string $path signin|join.
	 * @param string $mode Way in, for a join.
	 */
	public function test_a_form_sent_twice_sends_one_code( $path, $mode ) {
		$this->returning();
		$page = $this->first_form( $path, $mode );
		$mail = $this->mail();
		$this->assertSame( $page, $this->first_form( $path, $mode ) );
		$this->assertSame( $page, $this->first_form( $path, $mode, array( 'email' => 'Linh@Example.test' ) ) );
		$this->assertSame( 1, $this->mails() );
		$this->assertSame( 1, $this->counted( 'email|linh@example.test' ) );
		$this->assertSame( 1, $this->counted( 'ip|203.0.113.50' ) );
		$this->assertSame( 'live', jlife_auth_resume_lookup( $mail['token'] )['status'] );

		$key = jlife_auth_asked_key( 'linh@example.test' );
		$this->assertEqualsWithDelta( time() + 30, get_option( "_transient_timeout_{$key}" ), 2, 'a repeat does not make it longer' );
		update_option( "_transient_timeout_{$key}", time() - 1 );
		$this->first_form( $path, $mode );
		$this->assertSame( 2, $this->mails(), '30 seconds later' );

		$this->enter( $this->mail() );
		$this->assertGreaterThan( 0, get_current_user_id() );
		$this->first_form( $path, $mode );
		$this->assertSame( 3, $this->mails(), 'right after the code was used' );
	}

	/**
	 * Anything different sends: another name, way in, language or page to return to; also going back to the first details.
	 */
	public function test_changed_details_send_again() {
		$this->returning();
		$forms = array(
			array( 'join', 'invite' ),
			array( 'join', 'invite', array( 'first_name' => 'Mai' ) ),
			array( 'join', 'invite', array( 'locale' => 'vi' ) ),
			array( 'join', 'solo' ),
			array( 'signin' ),
			array( 'signin', '', array( 'redirect_to' => home_url( '/group/' ) ) ),
			array( 'signin', '', array( 'jl_lang' => 'vi' ) ),
			array( 'join', 'invite' ),
		);
		foreach ( $forms as $i => $form ) {
			$this->first_form( ...$form );
			$this->assertSame( $i + 1, $this->mails(), "form {$i}" );
			delete_transient( 'jlife_auth_rl_' . substr( jlife_auth_hash( 'rl|email|linh@example.test' ), 0, 40 ) );
		}
		$this->assertStringStartsWith( '-> ', $this->enter( $this->mail() ) );
	}

	/**
	 * "Send a new code" always sends, from the code page and from the link, also when the first email failed. The newest code wins.
	 *
	 * @dataProvider data_first_forms
	 *
	 * @param string $path signin|join.
	 * @param string $mode Way in, for a join.
	 */
	public function test_send_a_new_code_is_never_a_repeat( $path, $mode ) {
		$this->returning();
		$fail = static fn() => false;
		$log  = ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- the failed send is logged; keep it out of the test output.
		add_filter( 'pre_wp_mail', $fail );
		$page = $this->first_form( $path, $mode );
		remove_filter( 'pre_wp_mail', $fail );
		ini_set( 'error_log', $log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restored.
		$this->first_form( $path, $mode );
		$this->assertSame( 0, $this->mails(), 'the form itself does not retry at once' );

		$this->assertStringContainsString( 'We sent a new verification code.', $this->send_form( $path, $page, array(), 'resend' ) );
		$old = $this->mail();
		$this->first_form( $path, $mode );
		$this->assertSame( 1, $this->mails(), 'the form again right after a new code' );
		$this->send_form( 'signin', $this->request( 'signin', array( 'resume' => $old['token'] ) ), array(), 'resend' );
		$this->assertSame( 2, $this->mails() );
		$this->assertSame( 3, $this->counted( 'email|linh@example.test' ) );
		$this->assertSame( 'older', jlife_auth_resume_lookup( $old['token'] )['status'] );
		$this->assertStringNotContainsString( 'This link no longer works.', $this->enter( $this->mail() ) );
		$this->assertGreaterThan( 0, get_current_user_id() );
	}

	/**
	 * Repeats and the limit answer the same with an account, without one and for staff; staff get one notice.
	 * A refused request does not count as the last one.
	 */
	public function test_repeats_do_not_show_who_has_an_account() {
		$this->returning();
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'staff@example.test',
			)
		);
		$seen = array();
		foreach ( array( 'linh@example.test', 'staff@example.test', 'nobody@example.test' ) as $email ) {
			$before = $this->mails();
			$pages  = array();
			foreach ( array( '/a/', '/a/', '/b/', '/c/', '/c/', '/d/', '/d/', '/c/' ) as $i => $back ) {
				$form    = array(
					'email'       => $email,
					'redirect_to' => home_url( $back ),
				);
				$pages[] = str_replace( $email, 'EMAIL', $this->first_form( 'signin', '', $form ) );
				if ( 1 === $i ) {
					$this->assertSame( 'nobody@example.test' === $email ? 0 : 1, $this->mails() - $before, $email );
				}
			}
			$this->assertSame( 'nobody@example.test' === $email ? 0 : 3, $this->mails() - $before, $email );
			foreach ( $pages as $i => $page ) {
				$refused = in_array( $i, array( 5, 6 ), true ); // The second /d/ too: the first was refused, so it is no repeat.
				$this->assertSame( $refused ? 1 : 0, substr_count( $page, 'Too many verification code requests' ), "{$email} {$i}" );
			}
			$seen[] = $pages;
		}
		$this->assertSame( $seen[0], $seen[1] );
		$this->assertSame( $seen[0], $seen[2] );
	}

	/**
	 * Without the database lock a code is still sent, and the lock is free again before the email goes out.
	 */
	public function test_the_request_lock() {
		$this->returning();
		$log   = array();
		$watch = static function ( $sql ) use ( &$log ) {
			if ( preg_match( '/(GET|RELEASE)_LOCK/', $sql, $m ) ) {
				$log[] = $m[1];
				return 'SELECT 0';
			}
			return $sql;
		};
		$mail  = static function ( $args ) use ( &$log ) {
			$log[] = 'mail';
			return $args;
		};
		add_filter( 'query', $watch );
		add_filter( 'wp_mail', $mail );
		$this->first_form( 'signin' );
		$this->first_form( 'signin' );
		$this->assertSame( array( 'GET', 'RELEASE', 'mail', 'GET', 'RELEASE' ), $log );
	}

	/**
	 * The sign-in, join and verification forms share language-independent feedback.
	 */
	public function test_first_forms_use_busy_feedback() {
		$this->assertStringContainsString( 'data-jl-busy-auth', $this->request( 'signin' ) );
		$lang = 'vi';
		foreach ( array( 'invite', 'solo', 'start', 'wait' ) as $mode ) {
			$page = $this->request( 'join', compact( 'mode', 'lang' ) );
			$this->assertStringContainsString( 'data-jl-busy-auth', $page, $mode );
			$this->assertStringNotContainsString( 'Đang gửi…', $page, $mode );
		}
		$this->assertStringContainsString( 'data-jl-busy-auth', $this->first_form( 'signin' ) );
	}

	/**
	 * Two submissions of the right code at once: one wins. A wrong guess that lands late does not bring the code back.
	 */
	public function test_a_code_is_claimed_once() {
		$this->returning();
		jlife_auth_request_code( 'linh@example.test', 'signin' );
		$mail  = $this->mail();
		$key   = jlife_auth_code_key( 'linh@example.test' );
		$inner = null;
		$hook  = 'pre_transient_' . jlife_auth_tries_key( get_transient( $key ) );
		$race  = static function ( $pre ) use ( &$race, &$inner, $hook, $mail ) {
			// Runs after the outer check has read the record.
			remove_filter( $hook, $race );
			$inner = jlife_auth_check_code( 'linh@example.test', $mail['code'] );
			return $pre;
		};
		add_filter( $hook, $race );
		$outer = jlife_auth_check_code( 'linh@example.test', $mail['code'] );
		$this->assertIsArray( $inner );
		$this->assertWPError( $outer );

		jlife_auth_request_code( 'linh@example.test', 'signin' );
		$mail  = $this->mail();
		$tries = jlife_auth_tries_key( get_transient( $key ) );
		$late  = static function ( $value ) use ( $mail ) {
			jlife_auth_check_code( 'linh@example.test', $mail['code'] );
			return $value;
		};
		add_filter( "pre_set_transient_{$tries}", $late );
		jlife_auth_check_code( 'linh@example.test', '1' );
		$this->assertWPError( jlife_auth_check_code( 'linh@example.test', $mail['code'] ) );
	}

	/**
	 * Staff get no code and no link; someone who became staff cannot use one or a saved join.
	 */
	public function test_staff_are_excluded() {
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_email' => 'staff@example.test',
			)
		);
		jlife_auth_request_code( 'staff@example.test', 'signin' );
		$sent = tests_retrieve_phpmailer_instance()->mock_sent;
		$this->assertStringNotContainsString( 'resume=', end( $sent )['body'] );

		$me = $this->returning();
		$this->enter( $this->ask() );
		$this->assertNotNull( jlife_auth_pending_join( $me ) );
		$mail = $this->ask();
		get_userdata( $me )->set_role( 'editor' );
		$this->assertNull( jlife_auth_pending_join( $me ) );
		$this->assertStringContainsString( 'This link no longer works.', $this->enter( $mail ) );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * A code page left open in another tab sends its now signed-in person on; anyone else gets the usual refusal.
	 */
	public function test_an_old_tab_after_signing_in() {
		$me   = $this->returning();
		$post = array(
			'step'        => 'verify',
			'email'       => 'linh@example.test',
			'code'        => '123456',
			'_jlife_auth' => wp_create_nonce( 'jlife_auth_verify' ),
		);
		wp_set_current_user( $me );
		$this->assertSame( '-> ' . home_url( '/' ), $this->request( 'signin', array(), $post ) );
		wp_set_current_user( $this->returning( 'other@example.test' ) );
		$this->expectException( WPDieException::class );
		$this->request( 'signin', array(), $post );
	}

	/**
	 * The consent page is long: what went wrong is said at the top, where the page reopens.
	 */
	public function test_a_consent_error_is_shown_at_the_top() {
		wp_set_current_user( $this->returning() );
		$html = jlife_auth_consent_body( 'Something to correct.' );
		$this->assertLessThan( strpos( $html, '<ul>' ), strpos( $html, 'Something to correct.' ) );
	}

	/**
	 * A new code is sent while the older one is being checked: the older one is refused and
	 * the newest works.
	 */
	public function test_a_code_replaced_while_it_is_checked_is_refused() {
		$old  = $this->ask();
		$hook = 'pre_transient_' . jlife_auth_tries_key( get_transient( jlife_auth_code_key( 'linh@example.test' ) ) );
		$new  = null;
		$send = function ( $pre ) use ( &$send, &$new, $old, $hook ) {
			// Runs after the check has read the older record.
			remove_filter( $hook, $send );
			$new = $this->ask( 'Grace Beta' );
			// The hardest case: both emails happen to carry the same six digits.
			$key           = jlife_auth_code_key( 'linh@example.test' );
			$state         = get_transient( $key );
			$state['hash'] = jlife_auth_hash( 'otp|linh@example.test|' . $old['code'] );
			set_transient( $key, $state, 60 );
			$new['code'] = $old['code'];
			return $pre;
		};
		add_filter( $hook, $send );
		$this->assertWPError( jlife_auth_complete( 'linh@example.test', $old['code'] ) );
		$this->assertFalse( get_user_by( 'email', 'linh@example.test' ) );
		$this->assertSame( 'live', jlife_auth_resume_lookup( $new['token'] )['status'] );
		$done = jlife_auth_complete( 'linh@example.test', $new['code'], $new['token'] );
		$this->assertSame( 'Grace Beta', jlife_auth_pending_join( $done['user_id'] )['group']['name'] );
	}

	/**
	 * The older code is used just before a new one is saved, by a request that had already
	 * read the older record: the new code still works.
	 */
	public function test_a_new_code_is_kept_when_the_older_one_was_just_used() {
		$old = $this->ask();
		$key = jlife_auth_code_key( 'linh@example.test' );
		$use = function ( $value ) use ( &$use, $old, $key ) {
			remove_filter( "pre_set_transient_{$key}", $use );
			$read = get_option( "_transient_{$key}" );
			$this->assertIsArray( jlife_auth_complete( 'linh@example.test', $old['code'] ) );
			wp_cache_set( "_transient_{$key}", $read, 'options' ); // What the new-code request had read.
			return $value;
		};
		add_filter( "pre_set_transient_{$key}", $use );
		$new = $this->ask( 'Grace Beta' );
		wp_cache_delete( "_transient_{$key}", 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$this->assertSame( 'live', jlife_auth_resume_lookup( $new['token'] )['status'] );
		$this->assertIsArray( jlife_auth_complete( 'linh@example.test', $new['code'], $new['token'] ) );
	}
}
