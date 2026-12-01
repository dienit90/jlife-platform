<?php
/**
 * Clickable URLs in plain-text reflections (#312). Synthetic .test data only.
 *
 * @package jlife-challenges
 */

/**
 * Linkify tests.
 */
class Test_Linkify extends Jlife_Challenges_TestCase {

	/**
	 * The anchor the helper prints for an already-escaped href and text.
	 *
	 * @param string $href Escaped href.
	 * @param string $text Escaped link text.
	 * @return string
	 */
	private function a( $href, $text = null ) {
		return '<a href="' . $href . '" target="_blank" rel="noopener noreferrer" class="jl-link">' . ( null === $text ? $href : $text ) . '</a>';
	}

	/**
	 * A URL inline and on its own line; text and line breaks stay as they are.
	 */
	public function test_inline_and_own_line() {
		$this->assertSame(
			'See ' . $this->a( 'https://example.test/study' ) . ' today',
			jlife_challenges_linkify_text( 'See https://example.test/study today' )
		);
		$this->assertSame(
			"O — Observation\n" . $this->a( 'http://example.test/v' ) . "\n\nP — Prayer",
			jlife_challenges_linkify_text( "O — Observation\nhttp://example.test/v\n\nP — Prayer" )
		);
		$this->assertSame( 'no links here', jlife_challenges_linkify_text( 'no links here' ) );
		$this->assertSame( '', jlife_challenges_linkify_text( '' ) );
	}

	/**
	 * Several URLs in one text, each its own link.
	 */
	public function test_multiple_urls() {
		$html = jlife_challenges_linkify_text( "https://a.example.test/1 and https://b.example.test/2\nhttps://c.example.test/3" );
		$this->assertSame( 3, substr_count( $html, '<a ' ) );
		$this->assertStringContainsString( $this->a( 'https://a.example.test/1' ) . ' and ' . $this->a( 'https://b.example.test/2' ) . "\n" . $this->a( 'https://c.example.test/3' ), $html );
	}

	/**
	 * Query strings and fragments: & is escaped exactly once in href and text.
	 */
	public function test_query_and_fragment_escaped_once() {
		$html = jlife_challenges_linkify_text( 'Video: https://video.example.test/watch?v=abc&t=42#part-2.' );
		$this->assertSame( 'Video: ' . $this->a( 'https://video.example.test/watch?v=abc&#038;t=42#part-2', 'https://video.example.test/watch?v=abc&amp;t=42#part-2' ) . '.', $html );
		$this->assertStringNotContainsString( '&amp;amp;', $html );
		$this->assertStringNotContainsString( '&amp;#038;', $html );
	}

	/**
	 * Sentence punctuation and unbalanced brackets or quotes stay outside the link.
	 */
	public function test_trailing_punctuation() {
		$cases = array(
			'Read https://example.test/a.'              => array( 'https://example.test/a', '.' ),
			'Read https://example.test/a, then pray'    => array( 'https://example.test/a', ', then pray' ),
			'Read https://example.test/a!?'             => array( 'https://example.test/a', '!?' ),
			'Read https://example.test/a;'              => array( 'https://example.test/a', ';' ),
			'Read https://example.test/a:'              => array( 'https://example.test/a', ':' ),
			'(see https://example.test/a)'              => array( 'https://example.test/a', ')' ),
			'(see https://example.test/a).'             => array( 'https://example.test/a', ').' ),
			'[https://example.test/a]'                  => array( 'https://example.test/a', ']' ),
			'“https://example.test/a”'                  => array( 'https://example.test/a', '”' ),
			"'https://example.test/a'"                  => array( 'https://example.test/a', '&#039;' ),
			'Wiki https://example.test/Bible_(book) ok' => array( 'https://example.test/Bible_(book)', ' ok' ),
			'(Wiki https://example.test/Bible_(book)).' => array( 'https://example.test/Bible_(book)', ').' ),
		);
		foreach ( $cases as $in => $expect ) {
			$html = jlife_challenges_linkify_text( $in );
			$this->assertStringContainsString( '>' . esc_html( $expect[0] ) . '</a>' . $expect[1], $html, $in );
			$this->assertSame( 1, substr_count( $html, '<a ' ), $in );
		}
	}

	/**
	 * Vietnamese text (and an accented path) survives untouched.
	 */
	public function test_vietnamese() {
		$html = jlife_challenges_linkify_text( "Bài học hôm nay: https://example.test/bài-học?x=1 — Chúa ở cùng chúng ta.\nCầu nguyện." );
		$this->assertStringStartsWith( 'Bài học hôm nay: <a href="https://example.test/bài-học?x=1"', $html );
		$this->assertStringContainsString( '>https://example.test/bài-học?x=1</a> — Chúa ở cùng chúng ta.' . "\nCầu nguyện.", $html );
	}

	/**
	 * A very long URL is one link (the CSS wraps it).
	 */
	public function test_long_url() {
		$url  = 'https://example.test/' . str_repeat( 'abcdefghij', 40 ) . '?q=' . str_repeat( 'z', 100 );
		$html = jlife_challenges_linkify_text( 'Long: ' . $url );
		$this->assertSame( 'Long: ' . $this->a( $url ), $html );
		$css = (string) file_get_contents( dirname( __DIR__ ) . '/assets/screens.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- plugin asset.
		$this->assertMatchesRegularExpression( '/\.jl-link\{[^}]*overflow-wrap:anywhere/', $css );
	}

	/**
	 * Only http(s) is linked: unsafe schemes, www., mailto: and bare hosts stay text.
	 */
	public function test_other_schemes_not_linked() {
		foreach ( array(
			'javascript:alert(1)',
			'JaVaScRiPt:alert(document.cookie)',
			'data:text/html;base64,PHNjcmlwdD4=',
			'vbscript:msgbox(1)',
			'www.example.test',
			'mailto:someone@example.test',
			'ftp://files.example.test/a',
			'example.test/path',
			'https://',
			'https:///path',
			'xhttps://example.test',
			'javascript://https://example.test',
		) as $in ) {
			$html = jlife_challenges_linkify_text( $in );
			$this->assertStringNotContainsString( '<a ', $html, $in );
			$this->assertSame( esc_html( $in ), $html, $in );
		}
	}

	/**
	 * Raw HTML in a reflection stays inert text.
	 */
	public function test_raw_html_is_inert() {
		$html = jlife_challenges_linkify_text( '<script>alert(1)</script> <a href="https://evil.example.test">x</a>' );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringContainsString( '&lt;a href=&quot;', $html );
		// The URL inside the pasted tag is cut at the quote; only it becomes a link, in a fresh, clean anchor.
		$this->assertSame( 1, substr_count( $html, '<a ' ) );
		$this->assertStringContainsString( $this->a( 'https://evil.example.test' ) . '&quot;&gt;x&lt;/a&gt;', $html );
	}

	/**
	 * Attribute-injection attempts never break out of href.
	 */
	public function test_attribute_injection() {
		foreach ( array(
			'https://x.test/"onmouseover=alert(1)',
			"https://x.test/'onmouseover=alert(1)",
			'https://x.test/`onmouseover=alert(1)',
			'https://x.test/<img src=x onerror=alert(1)>',
			'https://x.test/" style="x',
		) as $in ) {
			$html = jlife_challenges_linkify_text( $in );
			$this->assertSame( 1, substr_count( $html, '<a ' ), $in );
			$this->assertSame( 1, preg_match( '~^<a href="([^"]*)" target="_blank" rel="noopener noreferrer" class="jl-link">([^<]*)</a>([^<>]*)$~', $html, $m ), $in . ' => ' . $html );
			$this->assertStringNotContainsString( '"', $m[3], $in );
			$this->assertStringNotContainsString( "'", $m[1], $in );
			$this->assertStringNotContainsString( '<', $m[3], $in );
		}
	}

	/**
	 * A shared post shows its URL as a link in My Group, while the stored body is unchanged.
	 */
	public function test_group_feed_renders_link_and_keeps_stored_text() {
		$text  = "S — Scripture\nJohn 1:14\n\nO — Observation\nStudy notes: https://study.example.test/john-1?v=1&lang=vi.\n\nP — Prayer\nLord, help me.";
		$entry = (int) jlife_challenges_submit( $this->u['a'], $this->campaign, 'd001', $text )['entry_id'];
		$this->assertGreaterThan( 0, (int) jlife_challenges_share( $this->u['a'], $entry, $this->g['g1'] ) );

		$view = jlife_challenges_group_view( $this->u['b'] );
		$this->assertStringContainsString( 'https://study.example.test/john-1?v=1&lang=vi.', $view['posts'][0]['body'], 'the view keeps the raw text' );

		$html = jlife_challenges_group_body( $view );
		$this->assertStringContainsString( '<a href="https://study.example.test/john-1?v=1&#038;lang=vi" target="_blank" rel="noopener noreferrer" class="jl-link">https://study.example.test/john-1?v=1&amp;lang=vi</a>.', $html );

		global $wpdb;
		$stored = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT body FROM ' . jlife_challenges_table( 'soap_entries' ) . ' WHERE id = %d', $entry ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- table name from the plugin helper.
		$this->assertStringNotContainsString( '<a', $stored );
		$this->assertStringContainsString( 'https://study.example.test/john-1?v=1&lang=vi.', $stored, 'stored text unchanged' );
	}

	/**
	 * Today's leader's thoughts render links the same way.
	 */
	public function test_leader_thoughts_render_link() {
		$html = jlife_challenges_render_leader_thoughts(
			array(
				'leader_thoughts' => array(
					array(
						'group_name' => 'Group One',
						'author'     => 'Aname',
						'body'       => "Watch this first:\nhttps://video.example.test/v?id=7",
						'photo_id'   => 0,
					),
				),
			)
		);
		$this->assertStringContainsString( "Watch this first:\n" . $this->a( 'https://video.example.test/v?id=7' ), $html );
	}
}
