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
		$this->assertStringContainsString( 'invite.js?v=2', $html );
		$this->assertStringContainsString( 'The code works while this Marathon is open.', $html );
		$this->assertStringContainsString( 'This is the only time we show the code.', $html );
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
		$this->assertStringContainsString( '<h2>&quot;&gt;&lt;script&gt;', $html );
	}

	/**
	 * Vietnamese gets Vietnamese share text and the lang=vi link.
	 */
	public function test_vietnamese_share_text_and_link() {
		$this->go_vietnamese();
		$html = jlife_challenges_invite_reveal_html( 'Nhóm Bạn', 'ABCDEFGH' );
		$this->assertStringContainsString( 'Mời bạn tham gia nhóm', $html );
		$this->assertStringContainsString( 'Mã mời: ABCDEFGH', $html );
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
}
