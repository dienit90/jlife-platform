<?php
/**
 * Participant screens (M6, #61): view models and the draft autosave endpoint.
 *
 * @package jlife-challenges
 */

/**
 * Screen tests.
 */
class Test_Screens extends Jlife_Challenges_TestCase {

	/**
	 * Someone not in any group sees the welcome state, not data.
	 */
	public function test_outsider_is_not_enrolled() {
		$this->assertSame( array( 'state' => 'not_enrolled' ), jlife_challenges_day_view( $this->u['outsider'] ) );
		$this->assertNull( jlife_challenges_marathon_view( $this->u['outsider'] ) );
	}

	/**
	 * The Welcome screen offers the sign-in recovery prompt (#202): signed out it
	 * links to the code sign-in that returns to Today; signed in without an
	 * enrollment it offers an explained, nonce-protected switch. Rendering never
	 * signs anyone out, and the three join options stay.
	 */
	public function test_welcome_shows_signin_recovery_for_signed_out_and_unenrolled() {
		$today = jlife_challenges_screen_url( 'today' );
		wp_set_current_user( 0 );
		$html = jlife_challenges_render_no_day( array( 'state' => 'not_enrolled' ) );
		$this->assertStringContainsString( 'Already joined the Marathon?', $html );
		$this->assertStringContainsString( 'href="' . esc_url( add_query_arg( 'redirect_to', rawurlencode( $today ), home_url( '/signin/' ) ) ) . '"', $html );
		$this->assertStringNotContainsString( 'action=logout', $html, 'a signed-out visitor is offered a plain sign-in' );
		foreach ( array( '/join/', 'mode=solo', 'mode=start' ) as $join ) {
			$this->assertStringContainsString( $join, $html, 'the three join options stay' );
		}

		// Signed in, not enrolled (an administrator after a wp-admin login).
		wp_set_current_user( $this->u['organizer'] );
		$html = jlife_challenges_render_no_day( array( 'state' => 'not_enrolled' ) );
		$this->assertStringContainsString( 'Already joined the Marathon?', $html );
		$this->assertStringContainsString( 'Sign out and sign in with my Marathon account', $html );
		$this->assertStringContainsString( 'action=logout', $html );
		$this->assertStringContainsString( '_wpnonce=', $html, 'the switch is nonce-protected' );
		$this->assertStringContainsString( 'Nothing is moved or changed on either account.', $html );
		$this->assertSame( $this->u['organizer'], get_current_user_id(), 'rendering the prompt does not sign anyone out' );
		$this->assertSame( array( 'state' => 'not_enrolled' ), jlife_challenges_day_view( $this->u['organizer'] ), 'and enrolls nobody' );
	}

	/**
	 * The switch link signs out only through WordPress's logout and lands on the
	 * sign-in form for Today, with a validated local redirect (no loop, no open redirect).
	 */
	public function test_switch_link_lands_on_signin_with_a_local_return_to_today() {
		wp_set_current_user( $this->u['organizer'] );
		$html = jlife_challenges_signin_recovery_html();
		$this->assertSame( 1, preg_match( '/href="([^"]*action=logout[^"]*)"/', $html, $m ) );
		parse_str( (string) wp_parse_url( html_entity_decode( $m[1] ), PHP_URL_QUERY ), $q );
		$this->assertSame( add_query_arg( 'redirect_to', rawurlencode( home_url( '/today/' ) ), home_url( '/signin/' ) ), $q['redirect_to'] );
		$this->assertSame( $this->u['organizer'], get_current_user_id(), 'building the link does not log out' );
		if ( function_exists( 'jlife_auth_redirect_target' ) ) {
			$_REQUEST['redirect_to'] = home_url( '/today/' );
			$this->assertSame( home_url( '/today/' ), jlife_auth_redirect_target() );
			$_REQUEST['redirect_to'] = 'https://evil.test/steal';
			$this->assertSame( home_url( '/' ), jlife_auth_redirect_target(), 'off-site targets are refused' );
			unset( $_REQUEST['redirect_to'] );
		}
	}

	/**
	 * Before Day 1 and after the last day, Today shows a calm message.
	 */
	public function test_before_and_after_campaign() {
		$this->set_now( '2026-12-19 20:00:00' ); // Dec 19 noon Pacific.
		$v = jlife_challenges_day_view( $this->u['a'] );
		$this->assertSame( 'before', $v['state'] );
		$this->assertSame( '2026-12-20', $v['start_date'] );

		$this->set_now( '2027-04-10 20:00:00' );
		$this->assertSame( 'after', jlife_challenges_day_view( $this->u['a'] )['state'] );
	}

	/**
	 * Today's view follows the participant through not started → draft → earned.
	 */
	public function test_today_status_progression() {
		$v = jlife_challenges_day_view( $this->u['a'] );
		$this->assertSame( 'active', $v['state'] );
		$this->assertSame( 1, $v['index'] );
		$this->assertSame( 'd001', $v['day_key'] );
		$this->assertSame( '2026-12-20', $v['date'] );
		$this->assertTrue( $v['is_today'] );
		$this->assertTrue( $v['on_time'] );
		$this->assertSame( 'not_started', $v['status'] );
		$this->assertSame( 104, $v['day_count'] );

		jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', "S — Scripture\nJohn 1:14" );
		$this->assertSame( 'draft', jlife_challenges_day_view( $this->u['a'] )['status'] );

		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd001', $this->soap() );
		$v = jlife_challenges_day_view( $this->u['a'] );
		$this->assertSame( 'earned', $v['status'] );
		$this->assertSame( 1, $v['points'] );
		$this->assertStringContainsString( "S — Scripture\nJohn 1:14 (x)\n", $v['entry']['body'] );
	}

	/**
	 * A past day written after the grace window is "done" without a point.
	 */
	public function test_late_day_status() {
		$this->set_now( '2026-12-29 20:00:00' ); // Day 10.
		$v = jlife_challenges_day_view( $this->u['a'], 'd003' );
		$this->assertSame( 'active', $v['state'] );
		$this->assertFalse( $v['is_today'] );
		$this->assertFalse( $v['on_time'] );
		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd003', $this->soap() );
		$this->assertSame( 'late_no_point', jlife_challenges_day_view( $this->u['a'], 'd003' )['status'] );
	}

	/**
	 * Future and nonsense days are unavailable.
	 */
	public function test_future_day_unavailable() {
		$this->assertSame( 'unavailable', jlife_challenges_day_view( $this->u['a'], 'd002' )['state'] );
		$this->assertSame( 'unavailable', jlife_challenges_day_view( $this->u['a'], 'nope' )['state'] );
	}

	/**
	 * Each participant only ever sees their own entry.
	 */
	public function test_view_shows_only_own_entry() {
		jlife_challenges_submit( $this->u['b'], $this->campaign, 'd001', $this->soap( 'b-private' ) );
		$v = jlife_challenges_day_view( $this->u['a'] );
		$this->assertNull( $v['entry'] );
		$this->assertSame( 'not_started', $v['status'] );
		$this->assertSame( 0, $v['points'] );
	}

	/**
	 * The participant's language comes first.
	 */
	public function test_language_order_follows_locale() {
		$config = array(
			'en' => array(),
			'vi' => array(),
		);
		$this->assertSame( array( 'en', 'vi' ), jlife_challenges_language_order( $this->u['a'], $config ) );
		update_user_meta( $this->u['a'], 'locale', 'vi' );
		$this->assertSame( array( 'vi', 'en' ), jlife_challenges_language_order( $this->u['a'], $config ) );
	}

	/**
	 * The grid marks earned, late, draft, open, not done, today and future days.
	 */
	public function test_marathon_grid_states() {
		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd001', $this->soap() );        // Day 1 on time.
		$this->set_now( '2026-12-26 20:00:00' );                                                 // Day 7.
		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd002', $this->soap() );        // Late.
		jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd004', 'P: p' );

		$v = jlife_challenges_marathon_view( $this->u['a'] );
		$this->assertSame( 1, $v['points'] );
		$this->assertSame( 7, $v['today'] );
		$this->assertCount( 104, $v['cells'] );
		$states = array_column( $v['cells'], 'state', 'day_key' );
		$this->assertSame( 'earned', $states['d001'] );
		$this->assertSame( 'late', $states['d002'] );
		$this->assertSame( 'not_done', $states['d003'] );
		$this->assertSame( 'draft', $states['d004'] );
		$this->assertSame( 'open', $states['d006'], 'yesterday is still earnable (grace day)' );
		$this->assertSame( 'today', $states['d007'] );
		$this->assertSame( 'future', $states['d008'] );
		$this->assertSame( 'future', $states['d104'] );
	}

	/**
	 * Autosave: signed-out callers are refused; outsiders get the uniform
	 * denial; a member's draft is saved for themselves only.
	 */
	public function test_rest_draft_autosave() {
		$server = rest_get_server();
		$make   = function ( $user_campaign ) {
			$req = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
			$req->set_body_params(
				array(
					'campaign_id' => $user_campaign,
					'day_key'     => 'd001',
					'text'        => 'autosaved',
				)
			);
			return $req;
		};

		wp_set_current_user( 0 );
		$this->assertSame( 401, $server->dispatch( $make( $this->campaign ) )->get_status() );

		wp_set_current_user( $this->u['outsider'] );
		$r = $server->dispatch( $make( $this->campaign ) );
		$this->assertSame( 403, $r->get_status() );
		$this->assertSame( 'jlife_denied', $r->get_data()['code'] );

		wp_set_current_user( $this->u['a'] );
		$r = $server->dispatch( $make( $this->campaign ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( 'autosaved', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
		$this->assertNull( jlife_challenges_find_entry( $this->u['b'], $this->campaign, 'd001' ) );
		$this->assertSame( 0, $this->ledger_rows( $this->u['a'] ), 'a draft never scores' );
		$this->assertSame( 0, $this->share_rows(), 'and never shares' );

		// A page left open from before the single textbox still sends the four parts: they are joined, not lost.
		$legacy = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$legacy->set_body_params(
			array(
				'campaign_id' => $this->campaign,
				'day_key'     => 'd001',
				'fields'      => array(
					'scripture'   => 'John 1:14',
					'observation' => "Line one\nLine two",
					'prayer'      => 'Lord',
				),
			)
		);
		$this->assertSame( 200, $server->dispatch( $legacy )->get_status() );
		$this->assertSame( "S — Scripture\nJohn 1:14\n\nO — Observation\nLine one\nLine two\n\nA — Application\n\nP — Prayer\nLord", jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );

		$none = new WP_REST_Request( 'POST', '/jlife/v1/soap/draft' );
		$none->set_body_params(
			array(
				'campaign_id' => $this->campaign,
				'day_key'     => 'd001',
			)
		);
		$this->assertSame( 400, $server->dispatch( $none )->get_status(), 'neither text nor parts' );
	}

	/**
	 * How many share rows exist for the campaign (any status).
	 *
	 * @return int
	 */
	private function share_rows() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'group_shares' ) . ' WHERE campaign_id = %d', $this->campaign ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Every user-facing status line exists for every state.
	 */
	public function test_status_text_covers_states() {
		foreach ( array( 'earned', 'late_no_point', 'draft', 'not_started', 'submitted' ) as $s ) {
			$this->assertNotSame(
				'',
				jlife_challenges_status_text(
					array(
						'status'  => $s,
						'on_time' => true,
					)
				)
			);
		}
	}

	/**
	 * Today / SOAP reading block (#103): the day's title and reference list, and
	 * the optional parallel readings with their note and Harmony sections, but no
	 * Bible translation buttons. The Bible text is read only in the reader (#92).
	 */
	public function test_reading_block_has_no_bible_gateway_buttons() {
		$links = static function ( $search ) {
			$out      = array();
			$versions = array(
				'en' => 'ERV',
				'vi' => 'BPT',
			);
			foreach ( $versions as $lang => $version ) {
				$url          = 'https://www.biblegateway.com/passage/?search=' . $search . '&version=' . $version;
				$out[ $lang ] = array(
					'provider' => 'bible_gateway',
					'version'  => $version,
					'combined' => array(
						'label' => $search,
						'url'   => $url,
					),
					'passages' => array(),
				);
			}
			return $out;
		};

		$config = array(
			'en' => array( 'label' => 'English' ),
			'vi' => array( 'label' => 'Tiếng Việt' ),
		);
		$view   = array(
			'languages' => array( 'vi', 'en' ),
			'reading'   => array(
				'plan'         => array( 'links_config' => $config ),
				'day'          => array(
					'title'    => 'John the Baptizer Prepares the Way',
					'passages' => array( array( 'display' => 'Luke 3:1-6' ) ),
					'links'    => $links( 'Luke+3:1-6;Matthew+3:4-10;Luke+3:10-18' ),
				),
				'supplemental' => array(
					'plan' => array( 'links_config' => $config ),
					'day'  => array(
						'passages'         => array( array( 'display' => 'Mark 1:1' ) ),
						'links'            => $links( 'Mark+1:1;Luke+3:1-2' ),
						'harmony_sections' => array(
							array(
								'number' => '20',
								'title'  => 'The Time of the Beginning',
								'url'    => 'https://harmony-bible.com/sections/20/',
							),
						),
					),
				),
			),
		);

		$html  = jlife_challenges_render_reading( $view );
		$parts = explode( '<details class="jl-optional">', $html );
		$this->assertCount( 2, $parts );
		list( $main, $optional ) = $parts;

		$this->assertStringContainsString( 'John the Baptizer Prepares the Way', $main );
		$this->assertStringContainsString( '<ul class="jl-passages"><li>Luke 3:1-6</li></ul>', $main, 'the reference list stays: plain text, not a link' );
		foreach ( array( $main, $optional ) as $block ) {
			$this->assertSame( 0, substr_count( $block, 'jl-button' ), 'no buttons' );
			$this->assertStringNotContainsString( 'biblegateway.com', $block, 'the reader is the only way to read the Bible text' );
			$this->assertStringNotContainsString( 'Read in ', $block );
			$this->assertStringNotContainsString( "Open all of today's passages", $block );
		}
		$this->assertStringNotContainsString( '<li>Mark 1:1</li>', $optional, 'no bulleted passage list in the optional readings (#90)' );
		$this->assertStringContainsString( 'Optional. Reading these does not change your points.', $optional );
		$this->assertStringContainsString( '<a href="https://harmony-bible.com/sections/20/" target="_blank" rel="noopener">', $optional, 'Harmony sections unchanged' );
	}

	/**
	 * The optional readings list their Harmony Bible sections (#90): number and
	 * title, once each, linking to the matching page in a new tab.
	 */
	public function test_optional_readings_list_harmony_sections() {
		$section = static function ( $n, $title ) {
			return array(
				'number' => (string) $n,
				'title'  => $title,
				'url'    => 'https://harmony-bible.com/sections/' . $n . '/',
			);
		};
		$view    = array(
			'languages' => array( 'en' ),
			'reading'   => array(
				'plan'         => array( 'links_config' => array() ),
				'day'          => array(
					'title'    => 'John the Baptizer Prepares the Way',
					'passages' => array( array( 'display' => 'Luke 3:1-6' ) ),
				),
				'supplemental' => array(
					'plan' => array( 'links_config' => array() ),
					'day'  => array(
						'passages'         => array( array( 'display' => 'Mark 1:1' ) ),
						'harmony_sections' => array(
							$section( 20, 'The Time of the Beginning' ),
							$section( 21, 'The Message and the Messenger' ),
							$section( 22, "A Specimen of John's Preaching" ),
							$section( 23, '<b>Forerunner</b>' ),
							array(
								'number' => '99',
								'title'  => 'Elsewhere',
								'url'    => 'https://example.com/sections/99/',
							),
						),
					),
				),
			),
		);

		$html  = jlife_challenges_render_reading( $view );
		$parts = explode( '<details class="jl-optional">', $html );
		$this->assertCount( 2, $parts );
		$this->assertStringNotContainsString( 'harmony-bible.com', $parts[0], 'sections belong to the optional readings only' );

		$this->assertSame( 4, substr_count( $parts[1], 'href="https://harmony-bible.com/sections/' ), 'one link per section; foreign hosts are dropped' );
		$this->assertStringContainsString( '<a href="https://harmony-bible.com/sections/20/" target="_blank" rel="noopener">Harmony&#039;s section 20: The Time of the Beginning</a>', $parts[1] );
		$this->assertStringContainsString( 'sections/23/', $parts[1] );
		$this->assertLessThan( strpos( $parts[1], 'sections/21/' ), strpos( $parts[1], 'sections/20/' ), 'reading order' );
		$this->assertStringNotContainsString( '<b>Forerunner', $parts[1], 'titles are escaped' );
		$this->assertStringNotContainsString( 'example.com', $parts[1] );
	}

	/**
	 * Sign out asks first (#89): Cancel stays put, Sign out uses WordPress's
	 * nonce-protected logout and lands on the sign-in screen.
	 */
	public function test_signout_prompt() {
		wp_update_user(
			array(
				'ID'           => $this->u['a'],
				'first_name'   => 'Pat"Q&Co',
				'display_name' => 'Pat Example',
			)
		);
		wp_set_current_user( 0 );
		wp_set_current_user( $this->u['a'] );
		$name = jlife_challenges_feed_name( $this->u['a'] );
		$this->assertStringStartsWith( 'Pat', $name );
		$back   = jlife_challenges_screen_url( 'soap', 'd009' );
		$dialog = jlife_challenges_signout_prompt( $back, true );
		$this->assertStringContainsString( 'Sign out of J-Life?</h2>', $dialog );
		$this->assertStringContainsString( '<p>' . esc_html( $name . ', you will need a new emailed verification code to sign back in.' ) . '</p>', $dialog, 'the first name, escaped' );
		$this->assertStringNotContainsString( '"Q', $dialog );
		$this->assertStringNotContainsString( 'Pat Example', $dialog );
		$this->assertStringContainsString( '<form method="dialog">', $dialog, 'Cancel closes the dialog without leaving the page' );
		$this->assertStringContainsString( esc_url( wp_logout_url( home_url( '/signin/' ) ) ), $dialog );
		$this->assertStringContainsString( '_wpnonce=', $dialog );

		$page = jlife_challenges_signout_prompt( $back, false );
		$this->assertStringContainsString( 'href="' . esc_url( $back ) . '"', $page, 'Cancel on the no-JS page returns to the same screen and day' );
		$this->assertSame( add_query_arg( 'day', 'd009', home_url( '/soap/' ) ), $back );
		$this->assertSame( home_url( '/today/' ), jlife_challenges_screen_url( 'https://evil.test/' ), 'only known screens' );
		$this->assertSame( home_url( '/group/' ), jlife_challenges_screen_url( 'group' ), 'My Group (#62) is a known screen' );
	}

	/**
	 * A day view with Bible Gateway links in English and Vietnamese.
	 *
	 * @param bool   $embed  Value of the per-language "embed" flag.
	 * @param string $vi_url Vietnamese combined link.
	 * @return array
	 */
	private function reader_view( $embed = true, $vi_url = 'https://www.biblegateway.com/passage/?search=Luke+3:1-6;Matthew+3:4-10;Luke+3:10-18&version=BPT' ) {
		$config = array(
			'en' => array(
				'label'  => 'English',
				'notice' => 'Easy-to-Read Version (ERV) Copyright © 2006 by Bible League International',
				'embed'  => $embed,
			),
			'vi' => array(
				'label'  => 'Tiếng Việt',
				'notice' => 'Vietnamese Bible: Easy-to-Read Version (BPT) © 2010 Bible League International',
				'embed'  => $embed,
			),
		);
		$links  = array(
			'en' => array(
				'version'  => 'ERV',
				'combined' => array( 'url' => 'https://www.biblegateway.com/passage/?search=Luke+3:1-6;Matthew+3:4-10;Luke+3:10-18&version=ERV' ),
			),
			'vi' => array(
				'version'  => 'BPT',
				'combined' => array( 'url' => $vi_url ),
			),
		);
		return array(
			'languages' => array( 'vi', 'en' ),
			'reading'   => array(
				'plan' => array( 'links_config' => $config ),
				'day'  => array(
					'passages' => array(),
					'links'    => $links,
				),
			),
		);
	}

	/**
	 * The reader (#92): collapsed, participant's language first, nothing loaded
	 * from Bible Gateway until opened, sandboxed without top navigation, with the
	 * publisher notice and a Bible Gateway link always present.
	 */
	public function test_reader_embeds_bible_gateway_lazily_with_link_fallback() {
		$html = jlife_challenges_render_reader( $this->reader_view() );

		$this->assertStringStartsWith( '<details class="jl-reader">', $html, 'collapsed by default' );
		$this->assertStringNotContainsString( ' src=', $html, 'no request to Bible Gateway before the participant opens the reader' );
		$this->assertSame( 2, substr_count( $html, '<iframe' ) );
		$this->assertLessThan( strpos( $html, 'version=ERV' ), strpos( $html, 'version=BPT' ), 'Vietnamese pane first for a Vietnamese participant' );
		$this->assertStringContainsString( 'data-src="' . esc_url( 'https://www.biblegateway.com/passage/?search=Luke+3:1-6;Matthew+3:4-10;Luke+3:10-18&version=BPT' ) . '"', $html );
		$this->assertStringNotContainsString( 'allow-top-navigation', $html, 'the frame can never navigate away from a half-written SOAP' );
		$this->assertSame( 2, substr_count( $html, 'Open in Bible Gateway' ) );
		$this->assertStringContainsString( '© 2010 Bible League International', $html );
		$this->assertStringContainsString( 'Copyright © 2006 by Bible League International', $html );
		$this->assertMatchesRegularExpression( '/data-reader-pane="en"[^>]*hidden/', $html, 'only the first language is shown' );
	}

	/**
	 * Only Bible Gateway passage pages are framed, and only when "embed" is on.
	 * A language that is not framed still gets a plain link (#103), never a frame.
	 */
	public function test_reader_frames_only_embeddable_links() {
		$html = jlife_challenges_render_reader( $this->reader_view( true, 'https://evil.test/passage/?search=Luke+3' ) );
		$this->assertStringNotContainsString( 'data-src="https://evil.test', $html, 'never framed' );
		$this->assertSame( 1, substr_count( $html, '<iframe' ) );
		$this->assertSame( 1, preg_match( '#data-reader-pane="vi"[^>]*>(.*?)</div>#s', $html, $m ) );
		$this->assertStringNotContainsString( '<iframe', $m[1] );
		$this->assertStringContainsString( '<a href="https://evil.test/passage/?search=Luke+3" target="_blank" rel="noopener">', $m[1], 'that language gets a plain link instead' );
		$this->assertStringNotContainsString( 'Open in Bible Gateway', $m[1], 'not mislabelled as Bible Gateway' );

		$no_reading = array(
			'languages' => array( 'en' ),
			'reading'   => null,
		);
		$this->assertSame( '', jlife_challenges_render_reader( $no_reading ) );
		$no_links = $this->reader_view();
		unset( $no_links['reading']['day']['links'] );
		$this->assertSame( '', jlife_challenges_render_reader( $no_links ), 'nothing to link to' );
	}

	/**
	 * Edge case 1 (#103): "embed": false for every language leaves no frame, but
	 * the reader still gives each language, participant's first, a working link.
	 */
	public function test_reader_without_embedding_still_links_every_language() {
		$html = jlife_challenges_render_reader( $this->reader_view( false ) );

		$this->assertStringStartsWith( '<details class="jl-reader">', $html );
		$this->assertStringNotContainsString( '<iframe', $html );
		$this->assertStringNotContainsString( 'data-src', $html );
		foreach ( array( 'BPT', 'ERV' ) as $version ) {
			$this->assertStringContainsString( 'href="' . esc_url( 'https://www.biblegateway.com/passage/?search=Luke+3:1-6;Matthew+3:4-10;Luke+3:10-18&version=' . $version ) . '" target="_blank" rel="noopener">Open in Bible Gateway</a>', $html );
		}
		$this->assertLessThan( strpos( $html, 'version=ERV' ), strpos( $html, 'version=BPT' ), 'Vietnamese first for a Vietnamese participant' );
		$this->assertMatchesRegularExpression( '/data-reader-pane="en"[^>]*hidden/', $html );
		$this->assertStringContainsString( 'data-reader-lang="en"', $html, 'the version switch still reaches the second language' );
	}

	/**
	 * Edge case 1 (#103), mixed: one language framed, the other link-only, in the
	 * participant's order (here the link-only language comes first).
	 */
	public function test_reader_mixes_framed_and_link_only_languages_in_order() {
		$view = $this->reader_view();
		$view['reading']['plan']['links_config']['vi']['embed'] = false;
		$html = jlife_challenges_render_reader( $view );

		$this->assertSame( 1, substr_count( $html, '<iframe' ), 'only English is framed' );
		$this->assertDoesNotMatchRegularExpression( '/data-reader-pane="vi"[^>]*hidden/', $html, 'the participant\'s language is the one shown' );
		$this->assertMatchesRegularExpression( '/data-reader-pane="en"[^>]*hidden/', $html );
		$this->assertLessThan( strpos( $html, 'data-reader-pane="en"' ), strpos( $html, 'data-reader-pane="vi"' ) );
		$this->assertSame( 1, preg_match( '#data-reader-pane="vi"[^>]*>(.*?)</div>#s', $html, $m ) );
		$this->assertStringContainsString( 'version=BPT', $m[1] );
	}

	/**
	 * A provider without a one-page link gets one chip per passage (#103).
	 */
	public function test_reader_link_only_language_without_combined_link_lists_passages() {
		$view                                  = $this->reader_view( false );
		$view['reading']['day']['links']['vi'] = array(
			'version'  => 'BPT',
			'passages' => array(
				array(
					'label' => 'Luke 3:1-6',
					'url'   => 'https://www.biblegateway.com/passage/?search=Luke+3:1-6&version=BPT',
				),
				array(
					'label' => 'Matthew 3:4-10',
					'url'   => 'https://www.biblegateway.com/passage/?search=Matthew+3:4-10&version=BPT',
				),
			),
		);

		$html = jlife_challenges_render_reader( $view );
		$this->assertSame( 1, preg_match( '#data-reader-pane="vi"[^>]*>(.*?)</div></div>#s', $html, $m ) );
		$this->assertSame( 2, substr_count( $m[1], 'class="jl-chip"' ) );
		$this->assertStringContainsString( '>Matthew 3:4-10</a>', $m[1] );
	}

	/**
	 * Edge case 2 (#103): without JavaScript the frames never load and the second
	 * language's pane stays hidden, so the <noscript> block lists a Bible
	 * Gateway link for every language, participant's first, and nothing in the
	 * reader points at a link "above" that is not there.
	 */
	public function test_reader_without_javascript_links_every_language() {
		foreach ( array( true, false ) as $embed ) {
			$html = jlife_challenges_render_reader( $this->reader_view( $embed ) );
			$this->assertSame( 1, preg_match( '#<noscript>(.*?)</noscript>#s', $html, $m ), 'a no-JavaScript block' );
			$noscript = $m[1];

			$this->assertStringNotContainsString( 'link above', $html );
			$this->assertStringContainsString( 'The reader needs JavaScript.', $noscript );
			$this->assertSame( 2, substr_count( $noscript, '<a href=' ), 'one link per language' );
			$this->assertSame( 2, substr_count( $noscript, 'target="_blank" rel="noopener"' ) );
			$this->assertStringContainsString( 'version=BPT', $noscript );
			$this->assertStringContainsString( 'version=ERV', $noscript );
			$this->assertLessThan( strpos( $noscript, 'version=ERV' ), strpos( $noscript, 'version=BPT' ), 'participant\'s language first' );
			$this->assertStringContainsString( 'Tiếng Việt (BPT)', $noscript );
			$this->assertStringContainsString( 'English (ERV)', $noscript );
		}
	}

	/**
	 * Edge case 3 (#103): the "could not load" note points at a link that is in
	 * the same pane, after it.
	 */
	public function test_reader_load_failure_note_points_at_the_link_below_it() {
		$html = jlife_challenges_render_reader( $this->reader_view() );
		$this->assertSame( 2, preg_match_all( '#<div class="jl-reader-pane".*?</p></div>#s', $html, $panes ) );
		foreach ( $panes[0] as $pane ) {
			$this->assertStringContainsString( 'Use the Bible Gateway link below', $pane );
			$this->assertLessThan( strpos( $pane, 'Open in Bible Gateway' ), strpos( $pane, 'Use the Bible Gateway link below' ), 'the link really is below' );
		}
	}

	/**
	 * Today and the SOAP page (#103): the reading section no longer has its own
	 * Bible translation buttons; the reader is the one way in.
	 */
	public function test_today_body_reads_the_bible_text_only_in_the_reader() {
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) );
		$this->assertStringNotContainsString( 'class="jl-links"', $body );
		$this->assertStringNotContainsString( "Open all of today's passages", $body );
		$this->assertStringNotContainsString( 'Read in ', $body );
		$this->assertStringContainsString( '<ul class="jl-passages"><li>Luke 3:1-6</li></ul>', $body );
		$reading = substr( $body, 0, (int) strpos( $body, '<details class="jl-reader">' ) );
		$this->assertStringNotContainsString( 'biblegateway.com', $reading, 'above the reader there is no Bible Gateway link' );
		$this->assertSame( 2, substr_count( $body, 'data-src=' ), 'the reader frames both languages' );
	}


	/**
	 * Clear any simulated form POST.
	 */
	public function tear_down() {
		$this->clear_request();
		set_query_var( 'jlife_screen', '' );
		parent::tear_down();
	}

	/**
	 * Remove the simulated form POST.
	 */
	private function clear_request() {
		foreach ( array_keys( $_POST ) as $key ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test helper clearing a simulated POST.
			unset( $_POST[ $key ], $_REQUEST[ $key ] );
		}
	}

	/**
	 * Simulate a signed-in participant posting the SOAP form for a day.
	 *
	 * @param int    $user_id Participant.
	 * @param string $day_key Day the form belongs to.
	 * @param string $action  'submit' or 'draft'.
	 * @param string $text    The text in the textbox.
	 * @param int[]  $share   Group IDs whose box is ticked (true = the first group's box).
	 */
	private function post_soap( $user_id, $day_key, $action, $text, $share = array() ) {
		$this->clear_request();
		wp_set_current_user( $user_id );
		$data = array(
			'jl_text'     => $text,
			'jl_action'   => $action,
			'jl_day'      => $day_key,
			'_jlife_soap' => wp_create_nonce( 'jlife_soap_' . $day_key ),
		);
		if ( true === $share ) {
			$groups = jlife_challenges_active_memberships( $this->campaign, $user_id );
			$share  = $groups ? array( (int) $groups[0]['group_id'] ) : array();
		}
		if ( $share ) {
			$data['jl_share_groups'] = array_map( 'strval', $share );
		}
		foreach ( $data as $key => $value ) {
			$_POST[ $key ]    = $value;
			$_REQUEST[ $key ] = $value;
		}
	}

	/**
	 * A participant's day view with a Bible Gateway reading, as the screens get it
	 * when the reading plan is loaded.
	 *
	 * @param int         $user_id Participant.
	 * @param string|null $day_key Day (null = today).
	 * @return array
	 */
	private function view_with_reading( $user_id, $day_key = null ) {
		$reading                    = $this->reader_view()['reading'];
		$reading['day']['title']    = 'John the Baptizer Prepares the Way';
		$reading['day']['passages'] = array( array( 'display' => 'Luke 3:1-6' ) );
		return array_merge(
			jlife_challenges_day_view( $user_id, $day_key ),
			array(
				'reading'   => $reading,
				'languages' => array( 'vi', 'en' ),
			)
		);
	}

	/**
	 * The SOAP <form> element out of a page body.
	 *
	 * @param string $html Page body.
	 * @return string
	 */
	private function form_of( $html ) {
		$this->assertSame( 1, preg_match( '#<form method="post" class="jl-soap".*?</form>#s', $html, $m ), 'exactly one SOAP form' );
		return $m[0];
	}

	/**
	 * Today (#96, #98), new day: the reading, then the collapsed reader directly
	 * above ONE textbox holding the heading template, one unchecked share box per
	 * group (here one) between the textbox and "Submit SOAP", and "Save draft". No Write /
	 * View-edit button, no separate Share button.
	 */
	public function test_today_new_day_shows_reader_textbox_template_and_submit_button() {
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) );

		$this->assertStringContainsString( 'John the Baptizer Prepares the Way', $body );
		$this->assertLessThan( strpos( $body, '<details class="jl-reader">' ), strpos( $body, 'John the Baptizer Prepares the Way' ), 'the reading comes first' );
		$this->assertLessThan( strpos( $body, '<form method="post" class="jl-soap"' ), strpos( $body, '</details>' ), 'the reader sits above the form (#314: the columns now sit between them)' );
		$this->assertStringContainsString( esc_html( "Read today's passages" ), $body );
		$this->assertStringNotContainsString( '<details class="jl-reader" open', $body, 'collapsed by default' );

		$form = $this->form_of( $body );
		$this->assertSame( 1, substr_count( $form, '<textarea' ), 'one textbox' );
		$this->assertStringContainsString( 'name="jl_text"', $form );
		foreach ( array( 'scripture', 'observation', 'application', 'prayer' ) as $field ) {
			$this->assertStringNotContainsString( 'name="' . $field . '"', $form, 'no separate boxes' );
		}
		$this->assertStringContainsString( '>' . "S — Scripture\n\nO — Observation\n\nA — Application\n\nP — Prayer" . '</textarea>', $form, 'prefilled with the template' );
		$this->assertStringContainsString( 'data-day="d001"', $form );
		$this->assertStringContainsString( 'data-status="draft"', $form, 'autosave stays on for an unsubmitted day' );
		$this->assertStringContainsString( 'name="jl_day" value="d001"', $form );
		$this->assertStringNotContainsString( 'data-insert', $form, 'no reference chips (#188)' );

		// The share box: one per group (a is in Group One only), unchecked, after the textbox and before the submit button.
		$this->assertSame( 1, substr_count( $form, 'type="checkbox"' ) );
		$this->assertStringContainsString( 'type="checkbox" name="jl_share_groups[]" value="' . $this->g['g1'] . '"> <span>Group One</span>', $form, 'starts unchecked, labelled with the group' );
		$this->assertStringNotContainsString( 'checked', $form );
		$this->assertStringContainsString( 'Share this with', $form );
		$this->assertStringContainsString( 'the whole entry, including your Prayer', $form );
		$this->assertLessThan( strpos( $form, 'name="jl_share_groups[]"' ), strpos( $form, '</textarea>' ) );
		$this->assertLessThan( strpos( $form, 'Submit SOAP' ), strpos( $form, 'name="jl_share_groups[]"' ) );

		$this->assertStringContainsString( 'Submit SOAP', $form );
		$this->assertStringContainsString( 'Save draft', $form );
		$this->assertStringNotContainsString( 'Save changes', $form );
		foreach ( array( 'Write my SOAP', 'View or edit my SOAP', 'Continue my SOAP', 'Share with my group or a chat' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $body );
		}
		$this->assertStringContainsString( 'Not started yet.', $body );
		$this->assertStringNotContainsString( '0 of 104', $body, 'the running score is on My Marathon only (#137)' );
	}

	/**
	 * Today (#136, #188, #266): the SOAP block reads My SOAP, the definition,
	 * the instruction, then the textbox (no reference chips and no heading help
	 * box or "More" link), in English and in Vietnamese.
	 */
	public function test_today_soap_block_has_no_help_box_between_the_instruction_and_the_textbox() {
		$force = static fn() => 'vi';
		$dir   = static fn( $path, $domain ) => 'jlife-challenges' === $domain ? dirname( __DIR__ ) . '/languages/' : $path;
		$form  = '';
		foreach ( array( 'en', 'vi' ) as $lang ) {
			if ( 'vi' === $lang ) {
				add_filter( 'determine_locale', $force, 99 );
				add_filter( 'lang_dir_for_domain', $dir, 10, 2 );
				unload_textdomain( 'jlife-challenges', true );
			}
			try {
				$form  = $this->form_of( jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) ) );
				$order = array(
					'<label for="jl-text">' . esc_html__( 'My SOAP', 'jlife-challenges' ),
					esc_html__( 'SOAP = Scripture, Observation, Application, Prayer.', 'jlife-challenges' ),
					esc_html__( 'Write under each heading. Keep the headings: they help you and your group read it.', 'jlife-challenges' ),
					'<textarea id="jl-text"',
				);
				$last  = -1;
				foreach ( $order as $needle ) {
					$at = strpos( $form, $needle );
					$this->assertNotFalse( $at, $lang . ': missing ' . $needle );
					$this->assertGreaterThan( $last, $at, $lang . ': out of order at ' . $needle );
					$last = $at;
				}
				$this->assertStringNotContainsString( 'jlife-soap-help', $form, $lang . ': no help box or link to it' );
				$this->assertStringNotContainsString( 'jl-soap-more', $form, $lang . ': no More link (no Help page is set here)' );
				$this->assertStringNotContainsString( 'jl-guidance', $form, $lang . ': nothing expandable between the instruction and the box' );
				$this->assertStringNotContainsString( 'jl-chip', $form, $lang . ': no reference chips' );
			} finally {
				remove_filter( 'determine_locale', $force, 99 );
				remove_filter( 'lang_dir_for_domain', $dir, 10 );
				unload_textdomain( 'jlife-challenges', true );
			}
		}
		$this->assertStringContainsString( 'Hãy viết dưới mỗi tiêu đề.', $form, 'the Vietnamese render is translated' );
		$this->assertStringNotContainsString( 'Viết gì dưới mỗi tiêu đề?', $form, 'the removed box title is gone' );
	}

	/**
	 * Today shows a saved draft as saved (not the template), still with Submit and Save draft.
	 */
	public function test_today_prefills_a_draft() {
		jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', "S — Scripture\nhalf-written\n\nO — Observation" );
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) );
		$form = $this->form_of( $body );
		$this->assertStringContainsString( ">S — Scripture\nhalf-written\n\nO — Observation</textarea>", $form );
		$this->assertStringContainsString( 'Submit SOAP', $form );
		$this->assertStringContainsString( 'Save draft', $form );
		$this->assertStringContainsString( 'Draft saved.', $body );
	}

	/**
	 * A new day says nothing about a saved draft (#142), and neither does a draft
	 * row that holds only the headings (an empty save of the template).
	 */
	public function test_no_draft_saved_until_something_is_written() {
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) );
		$this->assertStringNotContainsString( 'Draft saved.', $body, 'nothing typed yet' );
		$this->assertStringContainsString( '<p class="jl-saved" aria-live="polite"></p>', $body, 'the live status starts empty' );

		jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', jlife_challenges_soap_template() );
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) );
		$this->assertStringNotContainsString( 'Draft saved.', $body, 'the untouched template is not a draft' );
		$this->assertStringContainsString( 'Not started yet.', $body );

		jlife_challenges_save_draft( $this->u['a'], $this->campaign, 'd001', "S — Scripture\nLuke 3:4" );
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) );
		$this->assertStringContainsString( 'Draft saved.', $body, 'real writing is a saved draft' );
	}

	/**
	 * What counts as writing: anything beyond bare headings, in either language.
	 */
	public function test_has_writing() {
		$this->assertFalse( jlife_challenges_has_writing( '' ) );
		$this->assertFalse( jlife_challenges_has_writing( " \n\n " ) );
		$this->assertFalse( jlife_challenges_has_writing( jlife_challenges_soap_template() ) );
		$this->assertFalse( jlife_challenges_has_writing( "S — Kinh Thánh\n\nO — Quan sát\n\nA — Áp dụng\n\nP — Cầu nguyện" ) );
		$this->assertFalse( jlife_challenges_has_writing( "S:\nO:\nA:\nP:" ) );
		$this->assertTrue( jlife_challenges_has_writing( "S — Scripture\nLuke 3:4" ) );
		$this->assertTrue( jlife_challenges_has_writing( 'S: Luke 3:4' ) );
		$this->assertTrue( jlife_challenges_has_writing( 'A-rôn' ), 'a hyphenated name is text, not a heading' );
	}

	/**
	 * With the Help page published, the SOAP one-liner links to the SOAP section of
	 * the Help page (#65); there is no "More" link and no leading separator (#266).
	 */
	public function test_soap_one_liner_links_to_the_help_page_when_it_is_published() {
		$help = (int) self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_title' => 'Help',
			)
		);
		update_option( 'jlife_challenges_help_page_id', $help );
		$form = $this->form_of( jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) ) );

		$this->assertStringNotContainsString( '>More<', $form, 'no More link (#266)' );
		$this->assertStringNotContainsString( 'jlife-soap-help', $form );
		$this->assertStringContainsString( '<p class="jl-soap-def">SOAP = Scripture, Observation, Application, Prayer. <a href="' . esc_url( get_permalink( $help ) ) . '#what-is-soap" class="jl-soap-more">How SOAP works</a></p>', $form );
		$this->assertStringNotContainsString( 'Prayer. ·', $form, 'one link, so no separator' );

		wp_update_post(
			array(
				'ID'          => $help,
				'post_status' => 'draft',
			)
		);
		$form = $this->form_of( jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) ) );
		$this->assertStringNotContainsString( 'How SOAP works', $form, 'no link to a page that is not published' );
		$this->assertStringContainsString( '<p class="jl-soap-def">SOAP = Scripture, Observation, Application, Prayer.</p>', $form, 'no dangling separator or space' );
	}

	/**
	 * The SOAP block explains itself (#142): a one-liner (#266: no "More" link and
	 * no heading help box). The reference chips and their "Tap a reference" prompt are
	 * gone (#188, replacing #142 section 2): the reference is typed under S.
	 */
	public function test_soap_one_liner_and_no_reference_chips() {
		$form = $this->form_of( jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) ) );

		$this->assertStringContainsString( '<p class="jl-soap-def">SOAP = Scripture, Observation, Application, Prayer.</p>', $form );
		$this->assertStringNotContainsString( 'jlife-soap-help', $form, 'no heading help box' );
		$this->assertStringNotContainsString( 'jl-soap-more', $form );
		$this->assertStringNotContainsString( 'What goes under each heading?', $form );

		foreach ( array( 'Tap a reference', 'jl-chips-label', 'jl-chip', 'data-insert', 'to my SOAP' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $form, $gone );
		}
		$this->assertStringContainsString( 'S — Scripture', $form, 'the S heading is where the reference goes' );
		$js = (string) file_get_contents( dirname( __DIR__ ) . '/assets/soap.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin asset.
		$this->assertStringNotContainsString( 'data-insert', $js, 'the chip script is gone' );
		$this->assertStringContainsString( 'jlife-soap-help', $js, 'the guided "Use SOAP" box keeps its More link handler' );
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin asset.
		$this->assertStringNotContainsString( 'jl-chips-label', $css );

		// Order: heading, one-liner, textbox.
		$order = array( '>My SOAP</label>', 'class="jl-soap-def"', '<textarea' );
		$last  = -1;
		foreach ( $order as $needle ) {
			$at = strpos( $form, $needle );
			$this->assertIsInt( $at, $needle );
			$this->assertGreaterThan( $last, $at, $needle . ' in order' );
			$last = $at;
		}
	}

	/**
	 * Today (#96, #98), completed day: the saved entry fills the one textbox, the
	 * button is "Save changes" (no draft button, no autosave over a submitted
	 * entry), and the share box is there, unchecked, with a note if the day is
	 * already shared.
	 */
	public function test_today_completed_day_prefills_and_offers_save_changes() {
		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd001', $this->soap() );
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) );
		$form = $this->form_of( $body );

		$this->assertLessThan( strpos( $body, '<form method="post" class="jl-soap"' ), strpos( $body, '</details>' ), 'the reader is above the form' );
		$this->assertStringContainsString( 'Save changes', $form );
		$this->assertStringNotContainsString( 'Submit SOAP', $form );
		$this->assertStringNotContainsString( 'Save draft', $form );
		$this->assertStringContainsString( 'data-status="submitted"', $form );
		$this->assertStringContainsString( '>' . $this->soap() . '</textarea>', $form, 'the saved entry, as one text' );
		$this->assertStringContainsString( 'type="checkbox" name="jl_share_groups[]" value="' . $this->g['g1'] . '">', $form, 'still unchecked' );
		$this->assertStringNotContainsString( 'Already shared with', $form );
		$this->assertStringNotContainsString( 'Share with my group or a chat', $body, 'no separate Share button' );
		$this->assertStringContainsString( 'Done — 1 point earned.', $body );
		$this->assertStringNotContainsString( '1 of 104', $body, 'the running score is on My Marathon only (#137)' );

		jlife_challenges_share( $this->u['a'], jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['id'], $this->g['g1'] );
		$this->assertStringContainsString( 'Already shared with Group One — tick and save to update', jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) ) );
	}

	/**
	 * What the page says after a save: the green confirmation (no separate
	 * Share button), the share result, the reasons when there is no point yet.
	 */
	public function test_today_feedback_after_a_save() {
		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd001', $this->soap() );
		$view = $this->view_with_reading( $this->u['a'] );

		$done = jlife_challenges_today_body( $view, array( 'flags' => array( 'done' => true ) ) );
		$this->assertStringContainsString( '<p class="jl-ok" role="status">Done — 1 point earned. Well done! You have 1 of 104.</p>', $done );
		$this->assertStringNotContainsString( 'Share with my group or a chat', $done );
		$this->assertStringNotContainsString( 'class="jl-status"', $done, 'the confirmation says where things stand' );
		$this->assertStringContainsString( 'Save changes', $done );
		$this->assertStringNotContainsString( 'Shared with', $done );

		$shared = jlife_challenges_today_body(
			$view,
			array(
				'flags' => array(
					'done'   => true,
					'shared' => array( (int) $this->g['g1'] ),
				),
			)
		);
		$this->assertStringContainsString( 'Shared with Group One.', $shared );
		$this->assertStringContainsString( esc_url( home_url( '/group/' ) ), $shared );
		$other = jlife_challenges_today_body( $view, array( 'flags' => array( 'shared' => array( (int) $this->g['g2'] ) ) ) );
		$this->assertStringNotContainsString( 'Shared with', $other, 'a group that is not the viewer\'s is never named, whatever the URL says' );
		$this->assertStringNotContainsString( 'Group Two', $other );

		$failed = jlife_challenges_today_body(
			$view,
			array(
				'flags' => array(
					'done'         => true,
					'share_failed' => array( (int) $this->g['g1'] => 'jlife_guardian_consent_required' ),
				),
			)
		);
		$this->assertStringContainsString( 'Done — 1 point earned.', $failed, 'the point stands' );
		$this->assertStringContainsString( 'It was not shared with Group One: sharing with a group starts once a parent or guardian has agreed.', $failed );
		$this->assertStringContainsString( 'could not be shared with Group One this time', jlife_challenges_today_body( $view, array( 'flags' => array( 'share_failed' => array( (int) $this->g['g1'] => 'jlife_db' ) ) ) ) );

		$not_done = jlife_challenges_today_body( $this->view_with_reading( $this->u['b'] ), array( 'flags' => array( 'done' => true ) ) );
		$this->assertStringNotContainsString( 'jl-ok', $not_done, 'a hand-typed ?done=1 on an unsubmitted day confirms nothing' );
	}

	/**
	 * The running score ("N of 104") is shown on My Marathon, not on Today (#137).
	 */
	public function test_today_has_no_running_score_and_my_marathon_keeps_it() {
		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd001', $this->soap() );
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) );
		$this->assertStringContainsString( 'class="jl-status"', $body, 'the daily status message stays' );
		$this->assertStringNotContainsString( 'jl-score', $body );
		$this->assertStringNotContainsString( '1 of 104', $body );

		$marathon = jlife_challenges_marathon_body( jlife_challenges_marathon_view( $this->u['a'] ), $this->u['a'], $this->campaign );
		$this->assertStringContainsString( '<p class="jl-score">1 of 104</p>', $marathon );
	}

	/**
	 * An incomplete submit from Today saves everything typed, earns nothing, and
	 * the page then says kindly what to add; the form still offers Submit SOAP.
	 */
	public function test_today_incomplete_submit_keeps_text_and_shows_reasons() {
		$typed = $this->soap_without_prayer( 'typed' );
		$this->post_soap( $this->u['a'], 'd001', 'submit', $typed );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'] ), 'today' );

		$this->assertSame( '', $state['error'] );
		$this->assertSame( add_query_arg( 'incomplete', 1, home_url( '/today/' ) ), $state['redirect'], 'back to Today' );
		$this->assertSame( 0, $this->ledger_rows( $this->u['a'] ) );
		$this->assertSame( trim( $typed ), jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'], 'saved before scoring' );

		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ), array( 'flags' => array( 'incomplete' => true ) ) );
		$this->assertStringContainsString( '<div class="jl-note" role="status">', $body );
		$this->assertStringContainsString( 'Saved. Everything you typed is kept.', $body );
		$this->assertStringContainsString( '<li>Add something under P — Prayer</li>', $body );
		$this->assertStringNotContainsString( 'jl-ok', $body );
		$this->assertStringContainsString( 'John 1:14 (typed)', $body, 'the typed text is still in the box' );
		$this->assertStringContainsString( 'Submit SOAP', $body );

		// Fix it and submit again: the point is earned.
		$this->post_soap( $this->u['a'], 'd001', 'submit', $this->soap( 'typed' ) );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'] ), 'today' );
		$this->assertSame( add_query_arg( 'done', 1, home_url( '/today/' ) ), $state['redirect'] );
		$this->assertSame( 1, jlife_challenges_day_view( $this->u['a'] )['points'] );
	}

	/**
	 * A day already completed whose edit no longer passes: the page says the point stays.
	 */
	public function test_today_failing_edit_of_a_completed_day_keeps_the_point() {
		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd001', $this->soap( 'v1' ) );
		jlife_challenges_submit( $this->u['a'], $this->campaign, 'd001', $this->soap_without_prayer( 'v2' ) );
		$body = jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ), array( 'flags' => array( 'incomplete' => true ) ) );
		$this->assertStringContainsString( 'Your changes are saved, and your point for this day stays.', $body );
		$this->assertStringContainsString( 'Add something under P — Prayer', $body );
		$this->assertStringContainsString( 'Save changes', $body );
		$this->assertSame( 1, jlife_challenges_day_view( $this->u['a'] )['points'] );
	}

	/**
	 * Save draft from Today stores a draft (no point), returns to Today, and never
	 * shares, even with the box ticked.
	 */
	public function test_today_save_draft_returns_to_today_and_never_shares() {
		$this->post_soap( $this->u['a'], 'd001', 'draft', "S — Scripture\nLuke 3:1-6\n\nO — Observation\ndraft only", array( $this->g['g1'] ) );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'] ), 'today' );

		$this->assertSame( '', $state['error'] );
		$this->assertSame( home_url( '/today/' ), $state['redirect'] );
		$this->assertSame( 'draft', jlife_challenges_day_view( $this->u['a'] )['status'] );
		$this->assertStringContainsString( 'draft only', jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
		$this->assertSame( 0, $this->ledger_rows( $this->u['a'] ) );
		$this->assertSame( 0, $this->share_rows() );
	}

	/**
	 * Submit from Today earns one point and returns to Today (not /soap); editing
	 * the day from Today and from /soap keeps the day at exactly one point. The
	 * ledger's one row per person per day is what enforces it.
	 */
	public function test_submit_then_edit_from_today_leaves_one_point() {
		$this->post_soap( $this->u['a'], 'd001', 'submit', $this->soap( 'first' ) );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'] ), 'today' );

		$this->assertSame( '', $state['error'] );
		$this->assertSame( add_query_arg( 'done', 1, home_url( '/today/' ) ), $state['redirect'], 'back to Today with the confirmation, not /soap' );
		$view = jlife_challenges_day_view( $this->u['a'] );
		$this->assertSame( 'earned', $view['status'] );
		$this->assertSame( 1, $view['points'] );
		$this->assertSame( 1, $this->ledger_rows( $this->u['a'] ) );
		$this->assertSame( 0, $this->share_rows(), 'the box was not ticked' );

		// Edit from Today: the form is now "Save changes" with the saved text.
		$this->assertStringContainsString( 'Save changes', $this->form_of( jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) ) ) );
		$edited = $this->soap( 'edited' );
		$this->post_soap( $this->u['a'], 'd001', 'submit', $edited );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'] ), 'today' );

		$this->assertSame( '', $state['error'] );
		$this->assertSame( add_query_arg( 'done', 1, home_url( '/today/' ) ), $state['redirect'] );
		$entry = jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' );
		$this->assertSame( $edited, $entry['body'], 'the edit is saved' );
		$this->assertSame( 2, (int) $entry['revision'], 'as a revision of the same entry' );
		$this->assertSame( 1, $this->ledger_rows( $this->u['a'] ), 'still one ledger row for the day' );
		$this->assertSame( 1, jlife_challenges_progress( $this->u['a'], $this->u['a'], $this->campaign )['points'], 'the total stays at one point' );
		$this->assertSame( 1, jlife_challenges_day_view( $this->u['a'] )['points'] );
		$this->assertSame( 'earned', jlife_challenges_day_view( $this->u['a'] )['status'] );

		// Edit again on a later day, from /soap?day=d001 (My Marathon / share links).
		$this->set_now( '2026-12-24 20:00:00' ); // Day 5, past the grace window.
		$later = $this->soap( 'later' );
		$this->post_soap( $this->u['a'], 'd001', 'submit', $later );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'], 'd001' ), 'soap' );

		$this->assertSame( '', $state['error'] );
		$this->assertSame( add_query_arg( 'done', 1, add_query_arg( 'day', 'd001', home_url( '/soap/' ) ) ), $state['redirect'] );
		$this->assertSame( $later, jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
		$this->assertSame( 1, $this->ledger_rows( $this->u['a'] ) );
		$this->assertSame( 1, jlife_challenges_progress( $this->u['a'], $this->u['a'], $this->campaign )['points'] );
	}

	/**
	 * The share box on Today: ticked = one post for that group, and a
	 * later ticked edit updates that same post; unticked leaves it alone. The
	 * point stays at one throughout.
	 */
	public function test_share_box_creates_then_updates_one_post() {
		$this->post_soap( $this->u['a'], 'd001', 'submit', $this->soap( 'v1' ), array( $this->g['g1'] ) );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'] ), 'today' );
		$this->assertSame(
			add_query_arg(
				array(
					'done'   => 1,
					'shared' => (string) $this->g['g1'],
				),
				home_url( '/today/' )
			),
			$state['redirect']
		);
		$this->assertSame( 1, $this->share_rows() );
		$this->assertStringContainsString( '(v1)', jlife_challenges_group_feed( $this->u['b'], $this->g['g1'] )[0]['body'], 'a group member reads it' );
		$this->assertSame( array(), jlife_challenges_group_feed( $this->u['c'], $this->g['g2'] ), 'the other group does not' );

		$this->post_soap( $this->u['a'], 'd001', 'submit', $this->soap( 'v2' ), array( $this->g['g1'] ) );
		jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'] ), 'today' );
		$this->assertSame( 1, $this->share_rows(), 'still one post' );
		$this->assertStringContainsString( '(v2)', jlife_challenges_group_feed( $this->u['b'], $this->g['g1'] )[0]['body'], 'updated' );

		$this->post_soap( $this->u['a'], 'd001', 'submit', $this->soap( 'v3' ), false );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'] ), 'today' );
		$this->assertSame( add_query_arg( 'done', 1, home_url( '/today/' ) ), $state['redirect'], 'no share flag when the box is not ticked' );
		$this->assertStringContainsString( '(v2)', jlife_challenges_group_feed( $this->u['b'], $this->g['g1'] )[0]['body'], 'an unticked save leaves the post as it was' );
		$this->assertSame( 1, $this->ledger_rows( $this->u['a'] ) );
		$this->assertSame( 1, jlife_challenges_day_view( $this->u['a'] )['points'] );
	}

	/**
	 * A save that can't be shared still saves: the redirect says so. An
	 * incomplete entry ticked to share is saved, shared and flagged incomplete.
	 */
	public function test_share_failure_and_incomplete_flags_in_the_redirect() {
		// A minor only fails to share where a deployment turns the guardian requirement on (D19).
		update_option( 'jlife_challenges_require_guardian_consent', '1' );
		$teen = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		jlife_challenges_enroll( $this->u['organizer'], $teen, $this->g['g1'], 'minor' );
		$this->post_soap( $teen, 'd001', 'submit', $this->soap( 'teen' ), array( $this->g['g1'] ) );
		$state = jlife_challenges_process_soap_request( $teen, jlife_challenges_day_view( $teen ), 'today' );
		$this->assertSame(
			add_query_arg(
				array(
					'done'         => 1,
					'share_failed' => array( (int) $this->g['g1'] => 'jlife_guardian_consent_required' ),
				),
				home_url( '/today/' )
			),
			$state['redirect']
		);
		$this->assertSame( 0, $this->share_rows() );
		$this->assertSame( 1, jlife_challenges_day_view( $teen )['points'] );

		$this->post_soap( $this->u['b'], 'd001', 'submit', $this->soap_without_prayer( 'b' ), array( $this->g['g1'] ) );
		$state = jlife_challenges_process_soap_request( $this->u['b'], jlife_challenges_day_view( $this->u['b'] ), 'today' );
		$this->assertSame(
			add_query_arg(
				array(
					'incomplete' => 1,
					'shared'     => (string) $this->g['g1'],
				),
				home_url( '/today/' )
			),
			$state['redirect']
		);
		$this->assertSame( 1, $this->share_rows() );
		$this->assertSame( 0, jlife_challenges_day_view( $this->u['b'] )['points'] );
	}

	/**
	 * A form opened before midnight and sent after it still saves to the day it
	 * was written for (its nonce and day travel with the form), and returns to
	 * that day's /soap page since Today has moved on.
	 */
	public function test_today_form_sent_after_midnight_saves_to_its_own_day() {
		$typed = $this->soap( 'late-night' );
		$this->post_soap( $this->u['a'], 'd001', 'submit', $typed );
		$this->set_now( '2026-12-21 18:00:00' ); // Day 2, 10:00 AM Pacific.
		$this->assertSame( 'd001', jlife_challenges_posted_day_key() );

		$view  = jlife_challenges_day_view( $this->u['a'], jlife_challenges_posted_day_key() );
		$state = jlife_challenges_process_soap_request( $this->u['a'], $view, 'today' );

		$this->assertSame( '', $state['error'] );
		$this->assertSame( add_query_arg( 'done', 1, add_query_arg( 'day', 'd001', home_url( '/soap/' ) ) ), $state['redirect'] );
		$this->assertSame( $typed, jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' )['body'] );
		$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd002' ) );
		$this->assertSame( 1, $this->ledger_rows( $this->u['a'] ) );

		$this->clear_request();
		$this->assertNull( jlife_challenges_posted_day_key(), 'a plain visit means today' );
	}

	/**
	 * The form names its campaign and day, and the browser may not refill it with
	 * another day's text and group ticks when someone comes back to Today (#340).
	 */
	public function test_form_carries_its_identity_and_is_not_refilled_by_the_browser() {
		wp_set_current_user( $this->u['a'] );
		$html = jlife_challenges_soap_body( jlife_challenges_day_view( $this->u['a'] ), array() );
		$this->assertStringContainsString( '<form method="post" class="jl-soap" autocomplete="off"', $html );
		$this->assertStringContainsString( '<input type="hidden" name="jl_day" value="d001">', $html );
		$this->assertStringContainsString( '<input type="hidden" name="jl_campaign" value="' . $this->campaign . '">', $html );
	}

	/**
	 * A form opened in another campaign saves, scores and shares nothing here and
	 * keeps the typed text on the page. The right campaign works, and repeating it
	 * adds no second point or share (#340).
	 */
	public function test_form_from_another_campaign_is_refused() {
		$typed = $this->soap( 'practice-form' );
		foreach ( array( 'submit', 'draft' ) as $action ) {
			$this->post_soap( $this->u['a'], 'd001', $action, $typed, true );
			$_POST['jl_campaign'] = (string) ( $this->campaign + 1000 );
			$state                = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'], 'd001' ), 'today' );
			$this->assertStringContainsString( 'nothing was saved', $state['error'] );
			$this->assertSame( '', $state['redirect'] );
			$this->assertSame( $typed, $state['text'] );
			$this->assertSame( array(), $state['share_groups'], 'no box comes back ticked' );
			$this->assertNull( jlife_challenges_find_entry( $this->u['a'], $this->campaign, 'd001' ) );
			$this->assertSame( 0, $this->ledger_rows( $this->u['a'] ) );
			$this->assertSame( 0, $this->share_rows() );
		}
		$this->post_soap( $this->u['a'], 'd001', 'submit', $typed, true );
		$_POST['jl_campaign'] = (string) $this->campaign;
		for ( $i = 0; $i < 2; $i++ ) {
			$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'], 'd001' ), 'today' );
			$this->assertSame( '', $state['error'] );
			$this->assertSame( 1, $this->ledger_rows( $this->u['a'] ) );
			$this->assertSame( 1, $this->share_rows() );
		}
		unset( $_POST['jl_campaign'] );
	}

	/**
	 * /soap?day=dNNN (My Marathon and share links) still renders the reading, the
	 * reader and the same textbox for that day, with the same markup Today uses.
	 */
	public function test_soap_day_link_still_renders_the_same_form() {
		$this->set_now( '2026-12-29 20:00:00' ); // Day 10.
		$view = $this->view_with_reading( $this->u['a'], 'd003' );
		$this->assertSame( 'active', $view['state'] );
		$this->assertFalse( $view['is_today'] );

		$body = jlife_challenges_soap_body( $view );
		$this->assertStringContainsString( 'Day 3: ', $body );
		$this->assertStringContainsString( 'John the Baptizer Prepares the Way', $body );
		$this->assertLessThan( strpos( $body, '<form method="post" class="jl-soap"' ), strpos( $body, '</details>' ), 'the reader is above the form' );
		$this->assertStringContainsString( 'data-day="d003"', $body );
		$this->assertStringContainsString( 'Submit SOAP', $body );
		$this->assertStringContainsString( 'name="jl_text"', $body );
		$this->assertStringContainsString( 'name="jl_share_groups[]"', $body );
		$this->assertStringContainsString( 'You can still write this one', jlife_challenges_status_text( $view ) );

		$today = $this->view_with_reading( $this->u['a'], 'd010' );
		$this->assertSame( $this->form_of( jlife_challenges_soap_body( $today ) ), $this->form_of( jlife_challenges_today_body( $today ) ), 'Today and /soap share one form renderer' );
	}

	/**
	 * Submitting from /soap?day= returns to /soap with the confirmation; a
	 * completed day there is "Save changes" with the saved text.
	 */
	public function test_soap_day_submit_returns_to_soap_with_confirmation() {
		$this->post_soap( $this->u['a'], 'd001', 'submit', $this->soap() );
		$state = jlife_challenges_process_soap_request( $this->u['a'], jlife_challenges_day_view( $this->u['a'], 'd001' ), 'soap' );
		$this->assertSame( add_query_arg( 'done', 1, add_query_arg( 'day', 'd001', home_url( '/soap/' ) ) ), $state['redirect'] );

		$body = jlife_challenges_soap_body( $this->view_with_reading( $this->u['a'], 'd001' ), array( 'flags' => array( 'done' => true ) ) );
		$this->assertStringContainsString( 'Done — 1 point earned. Well done! You have 1 of 104.', $body );
		$this->assertStringContainsString( 'Save changes', $body );
		$this->assertStringContainsString( '>' . $this->soap() . '</textarea>', $body );
	}

	/**
	 * The SOAP page script (autosave, chips, reader loading) is loaded for Today
	 * too, and Sign out on Today returns to Today, not /soap.
	 */
	public function test_page_loads_soap_script_and_signout_returns_to_today() {
		set_query_var( 'jlife_screen', 'today' );
		$html = jlife_challenges_page_html( 'Today', jlife_challenges_today_body( $this->view_with_reading( $this->u['a'] ) ), 'today', 'soap' );
		$this->assertStringContainsString( 'assets/soap.js', $html );
		$this->assertStringContainsString( 'back=today', $html );
		$this->assertStringNotContainsString( 'back=soap', $html );

		set_query_var( 'jlife_screen', 'soap' );
		$html = jlife_challenges_page_html( 'SOAP', '', 'today', 'soap' );
		$this->assertStringContainsString( 'back=soap', $html );
	}

	/**
	 * Today (#135): no reminder card above the reading; the daily reading email
	 * checkbox comes right after Save draft, outside the SOAP form, and saves on
	 * its own script. The /soap page has no checkbox.
	 */
	public function test_today_has_the_reminder_checkbox_after_save_draft() {
		update_option( 'jlife_reminders_mode', 'live' ); // Shown only in saved Live mode (#189).
		$view = $this->view_with_reading( $this->u['a'] );
		$body = jlife_challenges_today_page_body( $view, array(), $this->u['a'] );
		$this->assertStringNotContainsString( 'Get each morning', $body );
		$this->assertStringNotContainsString( 'jl-reminder-prompt', $body );
		$draft = strpos( $body, '>Save draft</button>' );
		$soap  = strpos( $body, '</form>', (int) $draft );
		$box   = strpos( $body, '<form method="post" class="jl-reminder-toggle"' );
		$this->assertNotFalse( $draft );
		$this->assertNotFalse( $box );
		$this->assertSame( $soap + strlen( '</form>' ), $box, 'directly after the SOAP form, not inside it' );
		$this->assertStringContainsString( 'Email me each morning&#039;s reading.', substr( $body, $box ) );
		$this->assertSame( 1, substr_count( $body, 'name="jl_reminder" value="on"' ), 'one checkbox' );
		$this->assertStringNotContainsString( 'jl-reminder-toggle', jlife_challenges_soap_body( $view ) );

		$html = jlife_challenges_page_html( 'Today', $body, 'today', array( 'soap', 'reminder' ) );
		$this->assertStringContainsString( 'assets/soap.js?v=11', $html );
		$this->assertStringContainsString( 'assets/reminder.js?v=2', $html );
		$this->assertStringContainsString( 'assets/screens.css?v=39', $html );
		$this->assertStringNotContainsString( 'reminder.js', jlife_challenges_page_html( 'SOAP', '', 'today', 'soap' ) );
	}

	/**
	 * Today and /soap are two columns, reading then writing (#314), with the day
	 * navigation above both and exactly one SOAP form, in the writing column.
	 */
	public function test_today_and_soap_put_the_reading_and_the_form_in_two_columns() {
		$view   = $this->view_with_reading( $this->u['a'] );
		$bodies = array(
			'today' => jlife_challenges_today_body( $view ),
			'soap'  => jlife_challenges_soap_body( $view ),
		);
		foreach ( $bodies as $screen => $body ) {
			$this->assertSame( 1, substr_count( $body, '<form method="post" class="jl-soap"' ), "{$screen}: one SOAP form" );
			$this->assertSame( 1, substr_count( $body, 'id="jl-text"' ), "{$screen}: one textarea id" );
			$this->assertSame( 1, substr_count( $body, 'class="jl-cols"' ), "{$screen}: one column wrapper" );
			$cols  = strpos( $body, 'class="jl-cols"' );
			$read  = strpos( $body, 'class="jl-col-read"' );
			$write = strpos( $body, 'class="jl-col-write"' );
			$this->assertLessThan( $cols, strpos( $body, 'class="jl-daynav"' ), "{$screen}: the day navigation spans both columns" );
			$this->assertLessThan( $read, $cols );
			$this->assertLessThan( $write, $read, "{$screen}: reading before writing in source order" );
			$this->assertGreaterThan( $read, strpos( $body, 'John the Baptizer Prepares the Way' ) );
			$this->assertLessThan( $write, strpos( $body, 'John the Baptizer Prepares the Way' ), "{$screen}: the title is in the reading column" );
			$this->assertLessThan( $write, strpos( $body, '<details class="jl-reader"' ), "{$screen}: the reader is in the reading column" );
			$this->assertGreaterThan( $write, strpos( $body, '<form method="post" class="jl-soap"' ), "{$screen}: the form is in the writing column" );
		}
		$today  = jlife_challenges_today_body( $view );
		$status = strpos( $today, 'class="jl-status"' );
		$this->assertNotFalse( $status );
		$this->assertGreaterThan( strpos( $today, 'John the Baptizer Prepares the Way' ), $status, 'Today: the status line comes after the day title' );
		$this->assertLessThan( strpos( $today, '<details class="jl-reader"' ), $status, 'Today: the status line comes before the reader, as on a phone before #314' );
		$this->assertLessThan( strpos( $today, 'class="jl-col-write"' ), $status, 'Today: the status line is in the reading column' );
	}

	/**
	 * The form's controls and their label and aria links survive the wrappers (#314).
	 */
	public function test_the_form_controls_and_labels_are_intact_inside_the_columns() {
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'accepts_photos' => 1 ), array( 'id' => $this->campaign ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$view = $this->view_with_reading( $this->u['a'] );
		$body = jlife_challenges_today_page_body( $view, array(), $this->u['a'] );
		$form = $this->form_of( $body );
		$this->assertStringContainsString( '<label for="jl-text">', $form );
		$this->assertStringContainsString( '<textarea id="jl-text" name="jl_text"', $form );
		$this->assertStringContainsString( '<input type="file" id="jl-photo" name="jl_photo"', $form, 'the photo field' );
		$this->assertStringContainsString( '<label for="jl-photo"', $form );
		$this->assertStringContainsString( 'class="jl-photo-status" role="status" aria-live="polite"', $form );
		$this->assertStringContainsString( 'class="jl-saved" aria-live="polite"', $form );
		$this->assertStringContainsString( 'name="jl_share_groups[]"', $form, 'the share boxes' );
		$this->assertStringContainsString( 'name="jl_action" value="submit"', $form );
		$this->assertStringContainsString( 'name="jl_action" value="draft"', $form );
		$this->assertStringContainsString( 'data-campaign="' . $this->campaign . '"', $form );
		$this->assertStringNotContainsString( ' form="', $body, 'no control is tied to the form from outside' );
	}

	/**
	 * The reminder toggle sits in the writing column, after the SOAP form, outside it (#314).
	 */
	public function test_the_reminder_toggle_sits_in_the_writing_column_outside_the_form() {
		update_option( 'jlife_reminders_mode', 'live' );
		$body   = jlife_challenges_today_page_body( $this->view_with_reading( $this->u['a'] ), array(), $this->u['a'] );
		$toggle = strpos( $body, '<form method="post" class="jl-reminder-toggle"' );
		$this->assertNotFalse( $toggle );
		$this->assertGreaterThan( strpos( $body, 'class="jl-col-write"' ), $toggle );
		$this->assertGreaterThan( strpos( $body, '</form>' ), $toggle, 'after the SOAP form' );
		$this->assertSame( 1, preg_match( '#<label class="jl-check" for="(jl-[a-z-]+)"><input type="checkbox" id="\1" name="jl_reminder"#', $body ), 'the checkbox label still points at the checkbox' );
		$this->assertSame( 1, substr_count( $body, '<form method="post" class="jl-soap"' ) );
	}

	/**
	 * The page gets a per-screen body class for Today and /soap only; other screens keep none of the new hooks (#314).
	 */
	public function test_only_today_and_soap_get_the_layout_wrappers_and_class() {
		$view = $this->view_with_reading( $this->u['a'] );
		foreach ( array( jlife_challenges_today_body( $view ), jlife_challenges_soap_body( $view ) ) as $body ) {
			$this->assertStringContainsString( '<body class="jl-screen-today">', jlife_challenges_page_html( 'Today', $body, 'today' ) );
		}
		$marathon = jlife_challenges_render_grid( jlife_challenges_marathon_view( $this->u['a'] ) );
		$page     = jlife_challenges_page_html( 'My Marathon', $marathon, 'marathon' );
		$this->assertStringNotContainsString( 'jl-cols', $page );
		$this->assertStringNotContainsString( 'jl-col-read', $page );
		$this->assertStringNotContainsString( 'jl-screen-today', $page );
		$this->assertStringContainsString( '<body class="jl-screen-marathon">', $page );
		$this->assertStringContainsString( '<body>', jlife_challenges_page_html( 'Join', '', '' ), 'a screen with no nav item has no class' );
		$public = jlife_challenges_page_html( 'Reading', '', 'public' );
		$this->assertStringContainsString( '<body>', $public );
		$this->assertStringNotContainsString( 'jl-screen-', $public );
	}

	/**
	 * Every new layout rule is inside a min-width query, so a phone is unchanged, and none is sticky (#314).
	 */
	public function test_the_layout_css_is_only_inside_min_width_queries() {
		$css  = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the plugin's own stylesheet.
		$tail = substr( $css, (int) strpos( $css, '/* Today and My Reflection on larger screens (#314)' ) );
		$this->assertNotSame( '', $tail );
		$outer = preg_replace( '#/\*.*?\*/#s', '', $tail );
		$outer = preg_replace( '#@media \(min-width:[0-9.]+rem\)\{.*?\n\}#s', '', (string) $outer );
		$this->assertSame( '', trim( (string) $outer ), 'every #314 rule is inside a min-width query' );
		$this->assertStringNotContainsString( 'position:sticky', $tail );
		// Today with no reading day has no columns, so it keeps the narrow column (#316 review).
		$this->assertStringNotContainsString( '.jl-screen-today main{', $tail, 'only a page with the columns widens' );
		$this->assertStringContainsString( '.jl-screen-today main:has(.jl-cols){max-width:72rem}', $tail );
	}
}
