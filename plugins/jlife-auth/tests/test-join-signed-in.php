<?php
/**
 * The signed-in shortcut on /join/ (#323 D1): a participant who is already
 * signed in confirms their account instead of asking for a second emailed code.
 * The page view changes nothing and is no code oracle; the POST needs a
 * session-bound nonce and goes through the same join work, limits and consent
 * as the signed-out flow. Staff never get it. Synthetic .test data only.
 *
 * @package jlife-auth
 */

// phpcs:disable WordPress.Security.NonceVerification -- tests set request globals.

/**
 * Signed-in shortcut tests.
 */
class Test_Join_Signed_In extends WP_UnitTestCase {

	/**
	 * Organizer user.
	 *
	 * @var int
	 */
	private $organizer = 0;

	/**
	 * Pilot campaign ID (the one new people join on the test clock).
	 *
	 * @var int
	 */
	private $pilot = 0;

	/**
	 * A pilot group: { id, invite_code }.
	 *
	 * @var array
	 */
	private $group = array();

	/**
	 * The engine's clock (UTC).
	 *
	 * @var DateTimeImmutable|null
	 */
	private $now = null;

	/**
	 * Create the engine's tables once.
	 */
	public static function wpSetUpBeforeClass() {
		jlife_challenges_install_tables();
	}

	/**
	 * The pilot and the Marathon, a pilot group, a clean mailbox; Dec 7 (pilot open).
	 */
	public function set_up() {
		parent::set_up();
		reset_phpmailer_instance();
		add_filter( 'wp_mail_from', static fn() => 'jlife@example.test' );
		add_filter( 'jlife_challenges_now', array( $this, 'clock' ) );
		$this->set_now( '2026-12-07 18:00:00' );
		$this->organizer = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$made            = jlife_challenges_create_pilot_campaign( $this->organizer );
		$this->assertIsArray( $made );
		$this->pilot = (int) $made['campaign_id'];
		$this->campaign( 'marathon', '2026-12-20', '2027-04-02' );
		$this->group = jlife_challenges_create_group( $this->organizer, $this->pilot, 'Pilot Group' );
		$this->assertIsArray( $this->group );
	}

	/**
	 * Back to a signed-out request; remove the filters.
	 */
	public function tear_down() {
		remove_filter( 'jlife_challenges_now', array( $this, 'clock' ) );
		wp_set_current_user( 0 );
		$_GET                      = array();
		$_POST                     = array();
		$_REQUEST                  = array();
		$_SERVER['REQUEST_URI']    = '/';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		jlife_auth_refresh_translations();
		parent::tear_down();
	}

	/**
	 * Clock filter callback.
	 *
	 * @return DateTimeImmutable|null
	 */
	public function clock() {
		return $this->now;
	}

	/**
	 * Set "now" (UTC).
	 *
	 * @param string $utc Y-m-d H:i:s.
	 */
	private function set_now( $utc ) {
		$this->now = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * Create an active campaign.
	 *
	 * @param string $prefix Key prefix.
	 * @param string $start  Day 1.
	 * @param string $end    Last day.
	 * @return int
	 */
	private function campaign( $prefix, $start, $end ) {
		$id = jlife_challenges_create_campaign(
			$this->organizer,
			array(
				'campaign_key' => $prefix . '-' . strtolower( wp_generate_password( 6, false ) ),
				'plan_id'      => 'rpl-test',
				'title'        => ucfirst( $prefix ),
				'start_date'   => $start,
				'end_date'     => $end,
				'status'       => 'active',
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * A signed-in participant (synthetic), optionally enrolled in the pilot with an age band.
	 *
	 * @param string $band  adult|minor|'' (no enrollment).
	 * @param string $email Address.
	 * @param string $role  Role.
	 * @return int
	 */
	private function sign_in( $band = 'adult', $email = 'linh@example.test', $role = 'subscriber' ) {
		$id = self::factory()->user->create(
			array(
				'role'       => $role,
				'user_email' => $email,
				'first_name' => 'Linh',
				'locale'     => 'en_US',
			)
		);
		if ( '' !== $band ) {
			$this->assertIsInt( jlife_challenges_enroll_solo( $id, $this->pilot, $band ) );
		}
		wp_set_current_user( $id );
		jlife_auth_refresh_translations();
		return $id;
	}

	/**
	 * Run /join/ and return what it sent: { page } or { redirect }.
	 *
	 * @param array $get  Query string.
	 * @param array $post Posted fields (empty = a page view).
	 * @return array
	 */
	private function join_page( $get = array(), $post = array() ) {
		$_GET                      = $get;
		$_POST                     = $post;
		$_REQUEST                  = array_merge( $get, $post );
		$_SERVER['REQUEST_METHOD'] = empty( $post ) ? 'GET' : 'POST';
		$_SERVER['REQUEST_URI']    = '/join/' . ( empty( $get ) ? '' : '?' . http_build_query( $get ) );
		$page                      = static function ( $title, $body ) {
			throw new RuntimeException( 'page:' . $body ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test seam, never output.
		};
		add_action( 'jlife_auth_page_will_send', $page, 10, 2 );
		$redirect = static function ( $location ) {
			throw new RuntimeException( 'redirect:' . $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test seam, never output.
		};
		add_filter( 'wp_redirect', $redirect, 1 );
		try {
			jlife_auth_page_join();
			$this->fail( 'the page should have been sent' );
		} catch ( RuntimeException $e ) {
			$msg = $e->getMessage();
			return 0 === strpos( $msg, 'redirect:' ) ? array( 'redirect' => substr( $msg, 9 ) ) : array( 'page' => substr( $msg, 5 ) );
		} finally {
			remove_action( 'jlife_auth_page_will_send', $page, 10 );
			remove_filter( 'wp_redirect', $redirect, 1 );
		}
		return array();
	}

	/**
	 * A POST of the confirm form, with a nonce made for the user now signed in.
	 *
	 * @param array $fields Fields besides step and nonce.
	 * @return array { page } or { redirect }.
	 */
	private function confirm( $fields ) {
		return $this->join_page(
			array(),
			array_merge(
				array(
					'step'        => 'signed_in',
					'_jlife_auth' => wp_create_nonce( 'jlife_auth_join_signed_in' ),
				),
				$fields
			)
		);
	}

	/**
	 * How many email-code rate buckets exist (sent codes count against them).
	 *
	 * @return int
	 */
	private function rate_buckets() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- test helper: counts the rate-limit transients directly, never cached.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'jlife_auth_rl_' ) . '%' ) );
	}

	/**
	 * Emails sent so far.
	 *
	 * @return array
	 */
	private function sent() {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	/**
	 * Active group IDs of a user in the pilot.
	 *
	 * @param int $user_id User.
	 * @return int[]
	 */
	private function groups_of( $user_id ) {
		return array_map( 'intval', array_column( jlife_challenges_active_memberships( $this->pilot, $user_id ), 'group_id' ) );
	}

	/**
	 * The masked email format the owner approved: first character, •••, @domain.
	 */
	public function test_masked_email_format() {
		$this->assertSame( 'p•••@example.test', jlife_auth_mask_email( 'person@example.test' ) );
		$this->assertSame( 'a•••@example.test', jlife_auth_mask_email( 'a@example.test' ) );
		$this->assertSame( '•••', jlife_auth_mask_email( '' ) );
	}

	/**
	 * A signed-in page view shows the confirm form: no email, name or language
	 * field, no email sent, no rate bucket used, no code looked up or counted.
	 */
	public function test_signed_in_get_renders_the_confirm_form_and_changes_nothing() {
		$me      = $this->sign_in();
		$buckets = $this->rate_buckets();
		$page    = $this->join_page( array( 'code' => $this->group['invite_code'] ) )['page'];

		$this->assertStringContainsString( 'You’re signed in as Linh (l•••@example.test).', $page );
		$this->assertStringContainsString( 'name="step" value="signed_in"', $page );
		$this->assertStringContainsString( 'name="invite_code" value="' . $this->group['invite_code'] . '"', $page );
		$this->assertStringContainsString( 'name="_jlife_auth"', $page );
		$this->assertStringNotContainsString( 'name="email"', $page );
		$this->assertStringNotContainsString( 'name="first_name"', $page );
		$this->assertStringNotContainsString( 'name="locale"', $page );
		$this->assertStringNotContainsString( 'name="age_band"', $page, 'the stored band is used' );
		$this->assertStringNotContainsString( 'linh@example.test', $page, 'the full address is never shown' );
		$this->assertStringNotContainsString( 'Pilot Group', $page, 'no group lookup on a page view' );
		$this->assertCount( 0, $this->sent() );
		$this->assertSame( $buckets, $this->rate_buckets() );
		$this->assertFalse( get_transient( 'jlife_chal_join_tries_' . $me ) );
		$this->assertSame( array(), $this->groups_of( $me ) );

		// A wrong code in the link is not counted or revealed either.
		$page = $this->join_page( array( 'code' => 'NOPE99' ) )['page'];
		$this->assertStringNotContainsString( 'not valid', $page );
		$this->assertFalse( get_transient( 'jlife_chal_join_tries_' . $me ) );
	}

	/**
	 * The age is asked only when the account has no stored band (enrollment, then the wait choice).
	 */
	public function test_age_is_asked_only_without_a_stored_band() {
		$this->sign_in( '' );
		$this->assertStringContainsString( 'name="age_band"', $this->join_page( array( 'code' => 'ABC' ) )['page'] );

		$waiting = $this->sign_in( '', 'wait@example.test' );
		jlife_challenges_set_waiting_for_official( $waiting, 'adult' );
		$this->assertStringNotContainsString( 'name="age_band"', $this->join_page( array( 'mode' => 'start' ) )['page'] );
	}

	/**
	 * A POST without a valid nonce, or with another user's, changes nothing.
	 */
	public function test_a_bad_or_other_users_nonce_fails() {
		$other = $this->sign_in( 'adult', 'other@example.test' );
		$nonce = wp_create_nonce( 'jlife_auth_join_signed_in' );
		$me    = $this->sign_in( 'adult' );
		foreach ( array( 'bad', $nonce ) as $try ) {
			try {
				$this->join_page(
					array(),
					array(
						'step'        => 'signed_in',
						'_jlife_auth' => $try,
						'mode'        => 'invite',
						'invite_code' => $this->group['invite_code'],
					)
				);
				$this->fail( 'the nonce should be refused' );
			} catch ( WPDieException $e ) {
				$this->assertSame( array(), $this->groups_of( $me ) );
			}
		}
		$this->assertSame( array(), $this->groups_of( $other ) );
	}

	/**
	 * Start a session for the user: a session token and the logged-in cookie that carries it,
	 * so nonces are bound to this session (as for a real sign-in).
	 *
	 * @param int $user_id User.
	 * @return string The session token.
	 */
	private function start_session( $user_id ) {
		$expires                     = time() + HOUR_IN_SECONDS;
		$token                       = WP_Session_Tokens::get_instance( $user_id )->create( $expires );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $token );
		wp_set_current_user( $user_id );
		return $token;
	}

	/**
	 * A nonce from an earlier session fails after signing out and in again.
	 */
	public function test_a_nonce_from_a_previous_session_fails() {
		$me    = $this->sign_in();
		$old   = $this->start_session( $me );
		$nonce = wp_create_nonce( 'jlife_auth_join_signed_in' );
		$this->assertSame( 1, wp_verify_nonce( $nonce, 'jlife_auth_join_signed_in' ), 'valid in its own session' );

		// Sign out (the session ends), then sign in again: a new session.
		WP_Session_Tokens::get_instance( $me )->destroy( $old );
		$this->start_session( $me );
		try {
			$this->join_page(
				array(),
				array(
					'step'        => 'signed_in',
					'_jlife_auth' => $nonce,
					'mode'        => 'invite',
					'invite_code' => $this->group['invite_code'],
				)
			);
			$this->fail( 'the nonce from the old session should be refused' );
		} catch ( WPDieException $e ) {
			$this->assertSame( array(), $this->groups_of( $me ) );
		} finally {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}
	}

	/**
	 * A valid code joins in one tap, with no email; then consent as usual.
	 */
	public function test_a_valid_code_joins_without_an_email() {
		$me      = $this->sign_in();
		$buckets = $this->rate_buckets();
		$out     = $this->confirm(
			array(
				'mode'        => 'invite',
				'invite_code' => strtolower( $this->group['invite_code'] ),
			)
		);
		$this->assertSame( array( (int) $this->group['id'] ), $this->groups_of( $me ) );
		$this->assertStringContainsString( '/consent/', $out['redirect'] ?? '', 'consent is still asked' );
		$this->assertCount( 0, $this->sent() );
		$this->assertSame( $buckets, $this->rate_buckets() );

		// Already in it: the result page says so.
		$page = $this->confirm(
			array(
				'mode'        => 'invite',
				'invite_code' => $this->group['invite_code'],
			)
		)['page'];
		$this->assertStringContainsString( 'You are already in this group.', $page );
	}

	/**
	 * A wrong code counts as a wrong guess, exactly as on My Group.
	 */
	public function test_a_wrong_code_counts_as_a_wrong_guess() {
		$me   = $this->sign_in();
		$page = $this->confirm(
			array(
				'mode'        => 'invite',
				'invite_code' => 'WRONG99',
			)
		)['page'];
		$this->assertStringContainsString( 'That group invitation code is not valid.', $page );
		$this->assertStringContainsString( 'name="step" value="signed_in"', $page, 'the form again' );
		$this->assertSame( 1, (int) get_transient( 'jlife_chal_join_tries_' . $me ) );
		$this->assertSame( array(), $this->groups_of( $me ) );
	}

	/**
	 * A code for a group in a campaign that can no longer be joined is refused.
	 */
	public function test_a_code_for_another_campaign_is_refused() {
		$this->set_now( '2026-10-15 18:00:00' );
		$old   = $this->campaign( 'old', '2026-10-01', '2026-10-31' );
		$group = jlife_challenges_create_group( $this->organizer, $old, 'Old Group' );
		$this->assertIsArray( $group );
		$this->set_now( '2026-12-07 18:00:00' );

		$me   = $this->sign_in();
		$page = $this->confirm(
			array(
				'mode'        => 'invite',
				'invite_code' => $group['invite_code'],
			)
		)['page'];
		$this->assertStringContainsString( 'That group invitation code is not valid.', $page );
		$this->assertSame( array(), jlife_challenges_active_memberships( $old, $me ) );
		$this->assertNull( jlife_challenges_get_enrollment( $old, $me ) );
	}

	/**
	 * An adult starts a group with only its name; the invite is shown; no email.
	 */
	public function test_an_adult_starts_a_group() {
		$me   = $this->sign_in();
		$page = $this->confirm(
			array(
				'mode'           => 'start',
				'group_name'     => 'Friday friends',
				'jl_start_token' => 'tokadult1',
			)
		)['page'];
		$this->assertStringContainsString( 'Your group is ready', $page );
		$this->assertStringContainsString( 'Friday friends', $page );
		$this->assertSame( 1, jlife_challenges_started_count( $me, $this->pilot ) );
		$this->assertCount( 0, $this->sent() );
	}

	/**
	 * A stored 13–17 band is refused, even when the form says adult.
	 */
	public function test_a_stored_minor_cannot_start_even_if_the_form_says_adult() {
		$me   = $this->sign_in( 'minor' );
		$page = $this->confirm(
			array(
				'mode'           => 'start',
				'group_name'     => 'Youth',
				'age_band'       => 'adult',
				'jl_start_token' => 'tokminor1',
			)
		)['page'];
		$this->assertStringContainsString( 'Only adults (18 or older) can start a group.', $page );
		$this->assertSame( 0, jlife_challenges_started_count( $me, $this->pilot ) );
		$this->assertSame( 'minor', jlife_challenges_get_enrollment( $this->pilot, $me )['age_band'] );
	}

	/**
	 * The same start form sent twice makes one group.
	 */
	public function test_a_replayed_start_token_makes_no_second_group() {
		$me     = $this->sign_in();
		$fields = array(
			'mode'           => 'start',
			'group_name'     => 'Once only',
			'jl_start_token' => 'tokreplay1',
		);
		$this->assertStringContainsString( 'Your group is ready', $this->confirm( $fields )['page'] );
		$again = $this->confirm( $fields )['page'];
		$this->assertStringContainsString( 'That group was already started.', $again );
		$this->assertSame( 1, jlife_challenges_started_count( $me, $this->pilot ) );

		// No token at all: a neutral message, the form again, and no group.
		unset( $fields['jl_start_token'] );
		$page = $this->confirm( $fields )['page'];
		$this->assertStringContainsString( 'Nothing was changed. Please try again.', $page );
		$this->assertStringNotContainsString( 'already started', $page );
		$this->assertStringContainsString( 'name="step" value="signed_in"', $page );
		$this->assertSame( 1, jlife_challenges_started_count( $me, $this->pilot ) );
	}

	/**
	 * A failed start gives the token back, so the same form can try again.
	 */
	public function test_a_failed_start_keeps_the_form_usable() {
		$me     = $this->sign_in();
		$fields = array(
			'mode'           => 'start',
			'group_name'     => '',
			'jl_start_token' => 'tokretry1',
		);
		$this->assertStringContainsString( 'name="step" value="signed_in"', $this->confirm( $fields )['page'] );
		$fields['group_name'] = 'Second try';
		$this->assertStringContainsString( 'Your group is ready', $this->confirm( $fields )['page'] );
		$this->assertSame( 1, jlife_challenges_started_count( $me, $this->pilot ) );
	}

	/**
	 * A wait account (no enrollment, pilot open) starting a group is enrolled in
	 * the pilot with its stored band, gets the group, then consent.
	 */
	public function test_a_wait_account_starts_in_the_pilot_then_consent() {
		$me = $this->sign_in( '' );
		jlife_challenges_set_waiting_for_official( $me, 'adult' );
		$page = $this->confirm(
			array(
				'mode'           => 'start',
				'group_name'     => 'Waiting room',
				'jl_start_token' => 'tokwait1',
			)
		)['page'];
		$this->assertStringContainsString( 'Your group is ready', $page );
		$this->assertSame( 'adult', jlife_challenges_get_enrollment( $this->pilot, $me )['age_band'] );
		$this->assertSame( 1, jlife_challenges_started_count( $me, $this->pilot ) );
		$this->assertTrue( jlife_auth_needs_consent( $me ) );
		$this->assertMatchesRegularExpression( '#<a class="jl-btn" href="[^"]*/consent/#', $page, 'Continue goes to consent' );
	}

	/**
	 * Staff sessions never get the shortcut: the usual form, with a note.
	 */
	public function test_staff_get_no_shortcut() {
		$staff = $this->sign_in( '', 'staff@example.test', 'editor' );
		$this->assertSame( 0, jlife_auth_shortcut_user() );
		$page = $this->join_page( array( 'code' => $this->group['invite_code'] ) )['page'];
		$this->assertStringContainsString( 'name="email"', $page );
		$this->assertStringNotContainsString( 'value="signed_in"', $page );
		$this->assertStringContainsString( 'You are signed in with a staff account.', $page );

		// Even a crafted POST with the staff user's own nonce joins nothing.
		$page = $this->confirm(
			array(
				'mode'        => 'invite',
				'invite_code' => $this->group['invite_code'],
				'age_band'    => 'adult',
			)
		)['page'];
		$this->assertStringContainsString( 'name="email"', $page );
		$this->assertSame( array(), $this->groups_of( $staff ) );
	}

	/**
	 * "Not you?" signs out (logout nonce) and comes back to the same /join/ link.
	 */
	public function test_not_you_signs_out_and_returns_to_the_same_link() {
		$this->sign_in();
		foreach ( array(
			array( array( 'code' => 'ABC234' ), home_url( '/join/?code=ABC234' ) ),
			array( array( 'mode' => 'start' ), home_url( '/join/?mode=start' ) ),
		) as $case ) {
			$page = $this->join_page( $case[0] )['page'];
			$this->assertMatchesRegularExpression( '#<a href="([^"]+)">Not you\?#', $page );
			preg_match( '#<a href="([^"]+)">Not you\?#', $page, $m );
			parse_str( (string) wp_parse_url( html_entity_decode( $m[1] ), PHP_URL_QUERY ), $q );
			$this->assertSame( 'logout', $q['action'] ?? '' );
			$this->assertSame( 1, wp_verify_nonce( $q['_wpnonce'] ?? '', 'log-out' ) );
			$this->assertSame( $case[1], $q['redirect_to'] ?? '' );
		}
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
	 * Set the status of a user's enrollment in a campaign (left/removed history).
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $user_id     User.
	 * @param string $status      New status.
	 */
	private function set_enrollment_status( $campaign_id, $user_id, $status ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture on the engine's own table.
		$wpdb->update(
			jlife_challenges_table( 'enrollments' ),
			array( 'status' => $status ),
			array(
				'campaign_id' => (int) $campaign_id,
				'user_id'     => (int) $user_id,
			)
		);
	}

	/**
	 * Is a start token claim row stored?
	 *
	 * @param int    $user_id User.
	 * @param string $token   Token.
	 * @return bool
	 */
	private function token_claimed( $user_id, $token ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- test helper: reads the claim row directly, as it is written.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", 'jlife_auth_start_tok_' . (int) $user_id . '_' . md5( $token ) ) );
	}

	/**
	 * B2: solo and wait are not intercepted. A signed-in participant with no
	 * enrollment still gets the usual "Read on my own" form and can join that way.
	 */
	public function test_a_signed_in_unenrolled_participant_can_still_read_on_their_own() {
		$me   = $this->sign_in( '' );
		$page = $this->join_page( array( 'mode' => 'solo' ) )['page'];
		$this->assertStringContainsString( 'name="mode" value="solo"', $page );
		$this->assertStringContainsString( 'name="email"', $page );
		$this->assertStringNotContainsString( 'value="signed_in"', $page );

		// The form's journey: an emailed code, the confirm step, then the enrollment with no group.
		$this->assertTrue(
			jlife_auth_start_join(
				array(
					'mode'       => 'solo',
					'email'      => 'linh@example.test',
					'first_name' => 'Linh',
					'age_band'   => 'adult',
					'locale'     => 'en_US',
				)
			)
		);
		$r = jlife_auth_complete( 'linh@example.test', $this->last_code() );
		$this->assertSame( $me, $r['user_id'] );
		$this->assertSame( '', jlife_auth_test_confirm_join( $me ) );
		$this->assertSame( 'active', jlife_challenges_get_enrollment( $this->pilot, $me )['status'] );
		$this->assertSame( array(), $this->groups_of( $me ) );
	}

	/**
	 * B2: a crafted shortcut POST in solo or wait mode does nothing; the usual form is shown.
	 */
	public function test_the_shortcut_post_ignores_solo_and_wait() {
		$me = $this->sign_in( '' );
		foreach ( array( 'solo', 'wait' ) as $mode ) {
			$page = $this->join_page(
				array( 'mode' => $mode ),
				array(
					'step'        => 'signed_in',
					'_jlife_auth' => wp_create_nonce( 'jlife_auth_join_signed_in' ),
					'mode'        => $mode,
					'age_band'    => 'adult',
				)
			)['page'];
			$this->assertStringContainsString( 'name="email"', $page );
			$this->assertNull( jlife_challenges_get_enrollment( $this->pilot, $me ) );
			$this->assertFalse( jlife_challenges_is_waiting_for_official( $me ) );
		}
	}

	/**
	 * B2: a wait account keeps every way on: the usual wait and solo forms, solo in
	 * the pilot through the emailed code, and a group by invite through the shortcut.
	 */
	public function test_wait_account_transitions() {
		$me = $this->sign_in( '' );
		jlife_challenges_set_waiting_for_official( $me, 'adult' );
		$this->assertStringContainsString( 'name="mode" value="wait"', $this->join_page( array( 'mode' => 'wait' ) )['page'] );
		$this->assertStringContainsString( 'name="mode" value="solo"', $this->join_page( array( 'mode' => 'solo' ) )['page'] );

		// Invite, signed in: joins the pilot group with the band given with the wait choice.
		$out = $this->confirm(
			array(
				'mode'        => 'invite',
				'invite_code' => $this->group['invite_code'],
			)
		);
		$this->assertArrayHasKey( 'redirect', $out );
		$this->assertSame( array( (int) $this->group['id'] ), $this->groups_of( $me ) );
		$this->assertSame( 'adult', jlife_challenges_get_enrollment( $this->pilot, $me )['age_band'] );
		$this->assertTrue( jlife_challenges_is_waiting_for_official( $me ), 'the recorded choice is kept' );
	}

	/**
	 * B2: an already-enrolled participant still gets the usual solo form, and
	 * finishing it keeps the one enrollment and its band.
	 */
	public function test_an_enrolled_participant_keeps_the_solo_form_and_one_enrollment() {
		$me = $this->sign_in( 'minor' );
		$this->assertStringContainsString( 'name="mode" value="solo"', $this->join_page( array( 'mode' => 'solo' ) )['page'] );
		$this->assertTrue(
			jlife_auth_start_join(
				array(
					'mode'       => 'solo',
					'email'      => 'linh@example.test',
					'first_name' => 'Linh',
					'age_band'   => 'adult',
					'locale'     => 'en_US',
				)
			)
		);
		jlife_auth_complete( 'linh@example.test', $this->last_code() );
		$this->assertNull( jlife_auth_pending_join( $me ), 'already enrolled: nothing to confirm' );
		$this->assertCount( 1, jlife_challenges_user_enrollments( $me ) );
		$this->assertSame( 'minor', jlife_challenges_get_enrollment( $this->pilot, $me )['age_band'], 'an active enrollment keeps its band' );
	}

	/**
	 * B3: the claim tells a duplicate from a database failure.
	 */
	public function test_the_start_token_claim_has_three_outcomes() {
		global $wpdb;
		$me = $this->sign_in();
		$this->assertSame( 'claimed', jlife_auth_claim_start_token( $me, 'tokthree1' ) );
		$this->assertSame( 'duplicate', jlife_auth_claim_start_token( $me, 'tokthree1' ) );

		$break = static function ( $sql ) {
			return false !== strpos( $sql, 'INSERT IGNORE' ) && false !== strpos( $sql, 'jlife_auth_start_tok_' ) ? 'INSERT INTO no_such_table_jl (x) VALUES (1)' : $sql;
		};
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$this->assertSame( 'error', jlife_auth_claim_start_token( $me, 'tokthree2' ) );
		} finally {
			$wpdb->suppress_errors( $quiet );
			remove_filter( 'query', $break );
		}
		$this->assertFalse( $this->token_claimed( $me, 'tokthree2' ) );
	}

	/**
	 * B3: a database failure on the claim is never reported as "already started".
	 */
	public function test_a_database_failure_is_not_reported_as_already_started() {
		global $wpdb;
		$me    = $this->sign_in();
		$break = static function ( $sql ) {
			return false !== strpos( $sql, 'INSERT IGNORE' ) && false !== strpos( $sql, 'jlife_auth_start_tok_' ) ? 'INSERT INTO no_such_table_jl (x) VALUES (1)' : $sql;
		};
		add_filter( 'query', $break );
		$quiet = $wpdb->suppress_errors( true );
		try {
			$page = $this->confirm(
				array(
					'mode'           => 'start',
					'group_name'     => 'Broken day',
					'jl_start_token' => 'tokdberr1',
				)
			)['page'];
		} finally {
			$wpdb->suppress_errors( $quiet );
			remove_filter( 'query', $break );
		}
		$this->assertStringContainsString( 'Something went wrong; nothing was changed. Please try again.', $page );
		$this->assertStringNotContainsString( 'already started', $page );
		$this->assertStringContainsString( 'name="step" value="signed_in"', $page, 'the form again' );
		$this->assertSame( 0, jlife_challenges_started_count( $me, $this->pilot ) );

		// The same form works once the database answers again.
		$again = $this->confirm(
			array(
				'mode'           => 'start',
				'group_name'     => 'Broken day',
				'jl_start_token' => 'tokdberr1',
			)
		)['page'];
		$this->assertStringContainsString( 'Your group is ready', $again );
	}

	/**
	 * N3: a start that fails after the token is claimed (the start rate limit)
	 * gives the token back, so the same form can try again.
	 */
	public function test_a_failure_after_the_claim_releases_the_token() {
		$me = $this->sign_in();
		set_transient( 'jlife_chal_start_tries_' . $me, JLIFE_CHALLENGES_START_TRIES, HOUR_IN_SECONDS );
		$fields = array(
			'mode'           => 'start',
			'group_name'     => 'Later today',
			'jl_start_token' => 'tokrate1',
		);
		$page   = $this->confirm( $fields )['page'];
		$this->assertStringContainsString( 'Too many tries.', $page );
		$this->assertSame( 0, jlife_challenges_started_count( $me, $this->pilot ) );
		$this->assertFalse( $this->token_claimed( $me, 'tokrate1' ), 'released after the failure' );

		delete_transient( 'jlife_chal_start_tries_' . $me );
		$this->assertStringContainsString( 'Your group is ready', $this->confirm( $fields )['page'] );
		$this->assertSame( 1, jlife_challenges_started_count( $me, $this->pilot ) );
		$this->assertTrue( $this->token_claimed( $me, 'tokrate1' ), 'kept once a group was made' );
	}

	/**
	 * N4: a returning minor whose only enrollment was removed stays 13-17: no age
	 * question, cannot start a group by saying adult, and rejoins as a minor.
	 */
	public function test_a_returning_minor_keeps_the_stored_band() {
		$me = $this->sign_in( 'minor' );
		$this->set_enrollment_status( $this->pilot, $me, 'removed' );
		$this->assertSame( array(), jlife_challenges_user_enrollments( $me ), 'no active enrollment' );
		$this->assertSame( 'minor', jlife_auth_stored_age_band( $me ) );
		$this->assertStringNotContainsString( 'name="age_band"', $this->join_page( array( 'mode' => 'start' ) )['page'] );

		$page = $this->confirm(
			array(
				'mode'           => 'start',
				'group_name'     => 'Grown up now',
				'age_band'       => 'adult',
				'jl_start_token' => 'tokreturn1',
			)
		)['page'];
		$this->assertStringContainsString( 'Only adults (18 or older) can start a group.', $page );
		$this->assertSame( 0, jlife_challenges_started_count( $me, $this->pilot ) );

		$this->confirm(
			array(
				'mode'        => 'invite',
				'invite_code' => $this->group['invite_code'],
				'age_band'    => 'adult',
			)
		);
		$e = jlife_challenges_get_enrollment( $this->pilot, $me );
		$this->assertSame( 'active', $e['status'] );
		$this->assertSame( 'minor', $e['age_band'], 'the rejoin keeps the stored band' );
	}

	/**
	 * N4: the precedence of stored bands.
	 */
	public function test_stored_band_precedence() {
		// History only: any 13-17 record wins over a later adult claim (here the wait choice).
		$a = $this->sign_in( 'minor', 'a@example.test' );
		$this->set_enrollment_status( $this->pilot, $a, 'removed' );
		jlife_challenges_set_waiting_for_official( $a, 'adult' );
		$this->assertSame( 'minor', jlife_auth_stored_age_band( $a ) );

		// History only, adult: adult, and no age question.
		$b = $this->sign_in( 'adult', 'b@example.test' );
		$this->set_enrollment_status( $this->pilot, $b, 'left' );
		$this->assertSame( 'adult', jlife_auth_stored_age_band( $b ) );
		$this->assertStringNotContainsString( 'name="age_band"', $this->join_page( array( 'code' => 'ABC234' ) )['page'] );

		// An active enrollment is the stored band the start rule reads: it comes first.
		$c   = $this->sign_in( 'adult', 'c@example.test' );
		$old = $this->campaign( 'older', '2026-12-01', '2027-01-31' );
		$this->assertIsInt( jlife_challenges_enroll_solo( $c, $old, 'minor' ) );
		$this->set_enrollment_status( $old, $c, 'removed' );
		$this->assertSame( 'adult', jlife_auth_stored_age_band( $c ) );

		// Nothing stored: the form asks.
		$d = $this->sign_in( '', 'd@example.test' );
		$this->assertSame( '', jlife_auth_stored_age_band( $d ) );
	}

	/**
	 * Signed out, /join/ is today's form (the existing tests cover the rest).
	 */
	public function test_signed_out_flow_is_unchanged() {
		$page = $this->join_page( array( 'code' => 'ABC234' ) )['page'];
		$this->assertStringContainsString( 'name="email"', $page );
		$this->assertStringNotContainsString( 'value="signed_in"', $page );
		$this->assertStringNotContainsString( 'Not you?', $page );
	}

	/**
	 * The confirm form in Vietnamese for a Vietnamese account (#350 terminology).
	 */
	public function test_the_confirm_form_in_vietnamese() {
		add_filter(
			'lang_dir_for_domain',
			static function ( $path, $domain ) {
				return 'jlife-auth' === $domain ? dirname( __DIR__ ) . '/languages/' : $path;
			},
			10,
			2
		);
		$me = $this->sign_in();
		update_user_meta( $me, 'locale', 'vi' );
		jlife_auth_refresh_translations();
		$page = $this->join_page( array( 'code' => 'ABC234' ) )['page'];
		$this->assertStringContainsString( 'Bạn đang đăng nhập với tên Linh (l•••@example.test).', $page );
		$this->assertStringContainsString( 'Mã tự mời nhóm', $page );
		$this->assertStringContainsString( 'Không phải bạn?', $page );
		$this->assertStringContainsString( 'mã số xác nhận', $page );
		$this->assertStringNotContainsString( 'Not you?', $page );
	}
}
