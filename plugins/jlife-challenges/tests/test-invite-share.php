<?php
/**
 * Invite reveal share button (#330 PR 1a).
 *
 * @package jlife-challenges
 */

/**
 * Invite share tests.
 */
class Test_Invite_Share extends Jlife_Challenges_TestCase {

	/**
	 * Locale filter callback.
	 *
	 * @var callable|null
	 */
	private $force = null;

	/**
	 * Tear down: back to English.
	 */
	public function tear_down() {
		if ( $this->force ) {
			remove_filter( 'determine_locale', $this->force, 99 );
		}
		unload_textdomain( 'jlife-challenges', true );
		parent::tear_down();
	}

	/**
	 * Render in Vietnamese.
	 */
	private function go_vietnamese() {
		$this->force = static fn() => 'vi';
		add_filter( 'determine_locale', $this->force, 99 );
		add_filter(
			'lang_dir_for_domain',
			static fn( $path, $domain ) => 'jlife-challenges' === $domain ? dirname( __DIR__ ) . '/languages/' : $path,
			10,
			2
		);
		unload_textdomain( 'jlife-challenges', true );
	}

	/**
	 * The share button is hidden until JS and carries the text and link.
	 */
	public function test_share_button_and_data_attributes() {
		$html = jlife_challenges_invite_reveal_html( 'Friends', 'ABCDEFGH' );
		$this->assertMatchesRegularExpression( '#<button[^>]*data-share-text="[^"]*Friends[^"]*ABCDEFGH"[^>]*data-share-url="[^"]*/join/\?code=ABCDEFGH"[^>]*hidden>Invite someone</button>#', $html );
		$this->assertStringContainsString( 'invite.js?v=4', $html );
		$this->assertStringNotContainsString( 'The invitation code works', $html, 'no promise without a stored expiry' );
		$this->assertStringContainsString( 'This is the only time we show the invitation code.', $html );
	}

	/**
	 * Quotes and tags in a group name cannot break out of attributes or text.
	 */
	public function test_group_name_is_escaped() {
		$name = '"><script>alert(1)</script> O\'Neil';
		$html = jlife_challenges_invite_reveal_html( $name, 'ABCDEFGH' );
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringNotContainsString( 'data-share-text=""><', $html );
		$this->assertSame( 1, preg_match( '#data-share-text="([^"]*)"#', $html, $m ) );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $m[1] );
		$this->assertStringContainsString( '<h2>Invite people to &quot;&gt;&lt;script&gt;', $html );
	}

	/**
	 * Vietnamese gets Vietnamese share text and the lang=vi link.
	 */
	public function test_vietnamese_share_text_and_link() {
		$this->go_vietnamese();
		$html = jlife_challenges_invite_reveal_html( 'Nhóm Bạn', 'ABCDEFGH' );
		$this->assertStringContainsString( 'Mời bạn tham gia nhóm', $html );
		$this->assertStringContainsString( 'Mã tự mời nhóm (gồm chữ cái và chữ số): ABCDEFGH', $html );
		$this->assertStringContainsString( 'Mời thêm người', $html );
		$this->assertMatchesRegularExpression( '#data-share-url="[^"]*lang=vi#', $html );
	}

	/**
	 * Without JavaScript the code and link are still plain text.
	 */
	public function test_markup_works_without_js() {
		$html = jlife_challenges_invite_reveal_html( 'Friends', 'ABCDEFGH' );
		$this->assertStringContainsString( '<p class="jl-code"', $html );
		$this->assertStringContainsString( '>ABCDEFGH</p>', $html );
		$this->assertMatchesRegularExpression( '#<p class="jl-link"[^>]*>[^<]*/join/\?code=ABCDEFGH</p>#', $html );
		$this->assertSame( 3, substr_count( $html, ' hidden>' ), 'share and two copy buttons, all hidden' );
	}

	/**
	 * The validity line says what is stored: "while this Marathon is open" only for a code that
	 * lasts through the campaign's last day (campaign timezone), otherwise the code's own last day.
	 */
	public function test_validity_line_follows_the_stored_expiry() {
		global $wpdb;
		$t        = jlife_challenges_table( 'groups' );
		$campaign = $this->campaign_row();
		$g        = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Valid line', 30 );
		$end      = ( new DateTimeImmutable( $campaign['end_date'] . ' 23:59:59', new DateTimeZone( $campaign['timezone'] ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		$wpdb->update( $t, array( 'invite_expires' => $end ), array( 'id' => $g['id'] ) ); // phpcs:ignore WordPress.DB
		$html = jlife_challenges_invite_reveal_html( 'Friends', $g['invite_code'], $g['id'] );
		$this->assertStringContainsString( 'The invitation code works while this Marathon is open, through ' . jlife_challenges_format_date( $campaign['end_date'] ) . '.', $html );

		// A shorter code (e.g. the old 60-day default, or an organizer's explicit days): its own last full day, no Marathon promise.
		$short = ( new DateTimeImmutable( '2027-01-10 17:23:00', new DateTimeZone( $campaign['timezone'] ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$wpdb->update( $t, array( 'invite_expires' => $short ), array( 'id' => $g['id'] ) ); // phpcs:ignore WordPress.DB
		$html = jlife_challenges_invite_reveal_html( 'Friends', $g['invite_code'], $g['id'] );
		$this->assertStringNotContainsString( 'while this Marathon is open', $html );
		$this->assertStringContainsString( 'The invitation code works through ' . jlife_challenges_format_date( '2027-01-09' ) . '.', $html, 'a code ending mid-day works through the day before' );

		// No expiry stored: no line at all.
		$wpdb->update( $t, array( 'invite_expires' => null ), array( 'id' => $g['id'] ) ); // phpcs:ignore WordPress.DB
		$this->assertStringNotContainsString( 'The invitation code works', jlife_challenges_invite_reveal_html( 'Friends', $g['invite_code'], $g['id'] ) );
	}

	/**
	 * Vietnamese validity line.
	 */
	public function test_vietnamese_validity_line() {
		global $wpdb;
		$campaign = $this->campaign_row();
		$g        = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Nhóm', 30 );
		$end      = ( new DateTimeImmutable( $campaign['end_date'] . ' 23:59:59', new DateTimeZone( $campaign['timezone'] ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$wpdb->update( jlife_challenges_table( 'groups' ), array( 'invite_expires' => $end ), array( 'id' => $g['id'] ) ); // phpcs:ignore WordPress.DB
		$this->go_vietnamese();
		$this->assertStringContainsString( 'Mã tự mời này dùng được trong suốt Marathon này, đến hết ngày', jlife_challenges_invite_reveal_html( 'Nhóm', $g['invite_code'], $g['id'] ) );
	}
}
