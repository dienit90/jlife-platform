<?php
/**
 * Long shared reflections on My Group (#308), server half: a reading-day
 * section is marked for the See more / See less disclosure only when its feed
 * rows come from two or more distinct original authors. The decision is made
 * on the server from rows the gate already let through; the page gets only a
 * per-day flag, never an author identity.
 *
 * @package jlife-challenges
 */

/**
 * See more eligibility and markup tests.
 */
class Test_Group_See_More extends Jlife_Challenges_TestCase {

	/**
	 * Share a day with the given groups at a given clock time.
	 *
	 * @param string $who   Fixture user.
	 * @param string $day   Day key.
	 * @param string $tag   Text marker.
	 * @param int[]  $group Groups (default Group One).
	 * @param string $utc   Clock (UTC).
	 */
	private function share( $who, $day, $tag, array $group = array(), $utc = '2026-12-22 18:00:00' ) {
		$this->set_now( $utc );
		$this->assertIsArray( jlife_challenges_save_and_share( $this->u[ $who ], $this->campaign, $day, $this->soap( $tag ), $group ? $group : array( $this->g['g1'] ) ) );
	}

	/**
	 * The /group body for a viewer.
	 *
	 * @param string $who   Fixture user.
	 * @param int    $group Group (0 = default).
	 * @return string
	 */
	private function body( $who = 'a', $group = 0 ) {
		return jlife_challenges_group_body( jlife_challenges_group_view( $this->u[ $who ], $group ) );
	}

	/**
	 * Each day section's opening tag, keyed by its summary label.
	 *
	 * @param string $html Body.
	 * @return array<string,string> label => opening <details> tag.
	 */
	private function day_tags( $html ) {
		preg_match_all( '#(<details class="jl-day-group"[^>]*>)<summary>(.*?)</summary>#s', $html, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $x ) {
			$out[ preg_replace( '/ ·.*$/u', '', html_entity_decode( $x[2] ) ) ] = $x[1];
		}
		return $out;
	}

	/**
	 * Which day labels are marked for the disclosure.
	 *
	 * @param string $html Body.
	 * @return string[]
	 */
	private function clamped( $html ) {
		return array_keys( array_filter( $this->day_tags( $html ), static fn( $tag ) => false !== strpos( $tag, ' data-jl-clamp="1"' ) ) );
	}

	/**
	 * The share ID of a fixture user's post for a day in a group.
	 *
	 * @param string $who   Author.
	 * @param string $day   Day key.
	 * @param int    $group Group (default Group One).
	 * @return int
	 */
	private function share_id( $who, $day, $group = 0 ) {
		$entry = jlife_challenges_find_entry( $this->u[ $who ], $this->campaign, $day );
		$this->assertNotEmpty( $entry );
		$share = jlife_challenges_current_share( $this->u[ $who ], (int) $entry['id'], $group ? $group : $this->g['g1'] );
		$this->assertNotEmpty( $share );
		return (int) $share['id'];
	}

	/**
	 * A third member of Group One whose first name is the same as b's.
	 *
	 * @return int User ID.
	 */
	private function add_twin() {
		$this->u['twin'] = self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'first_name'   => 'Bname',
				'last_name'    => 'Other',
				'display_name' => 'Bname Other',
			)
		);
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->u['twin'], $this->g['g1'] ) );
		return $this->u['twin'];
	}

	/**
	 * A day with one poster, once or several times (a re-share replaces the
	 * same row), never qualifies; and an empty feed has no wrapper.
	 */
	public function test_one_author_on_a_day_never_qualifies() {
		$this->assertStringNotContainsString( 'jl-group-feed', $this->body(), 'empty feed: no wrapper' );
		$this->share( 'b', 'd001', 'ONLY-B' );
		$this->assertSame( array(), $this->clamped( $this->body() ) );
		$this->share( 'b', 'd001', 'ONLY-B-AGAIN', array(), '2026-12-22 19:00:00' );
		$html = $this->body();
		$this->assertSame( array(), $this->clamped( $html ) );
		$this->assertStringNotContainsString( 'data-jl-clamp', $html );
	}

	/**
	 * Several feed rows by one author on the same day still count as one poster.
	 * (The schema allows one row per entry and group, so the second row is a
	 * copy under another entry ID: eligibility must count people, not rows.)
	 */
	public function test_several_rows_by_one_author_count_once() {
		global $wpdb;
		$this->share( 'b', 'd001', 'B-FIRST' );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'group_shares' ) . ' WHERE id = %d', $this->share_id( 'b', 'd001' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		unset( $row['id'] );
		$row['entry_id'] = (int) $row['entry_id'] + 100000;
		$row['body']     = 'B-SECOND';
		$this->assertSame( 1, $wpdb->insert( jlife_challenges_table( 'group_shares' ), $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$view = jlife_challenges_group_view( $this->u['a'], $this->g['g1'] );
		$this->assertCount( 2, $view['posts'] );
		$this->assertSame( array( false, false ), array_column( $view['posts'], 'day_clamp' ) );
		$html = jlife_challenges_group_body( $view );
		$this->assertStringContainsString( 'B-SECOND', $html );
		$this->assertSame( array(), $this->clamped( $html ) );
	}

	/**
	 * Two distinct authors on a day qualify it, even when their names are the same.
	 */
	public function test_two_distinct_authors_with_the_same_name_qualify() {
		$this->add_twin();
		$this->share( 'b', 'd001', 'REAL-B' );
		$this->share( 'twin', 'd001', 'TWIN-B', array(), '2026-12-22 19:00:00' );
		$html = $this->body();
		$this->assertSame( 2, substr_count( $html, 'Bname · Day 1' ), 'both cards show the same first name' );
		$this->assertSame( array( 'Day 1' ), $this->clamped( $html ) );
	}

	/**
	 * Eligibility is per day: Day 2 with two posters qualifies, Day 1 with one does not.
	 */
	public function test_eligibility_is_per_day() {
		$this->share( 'a', 'd001', 'D1-A' );
		$this->share( 'a', 'd002', 'D2-A' );
		$this->share( 'b', 'd002', 'D2-B', array(), '2026-12-22 19:00:00' );
		$html = $this->body( 'b' );
		$this->assertCount( 2, $this->day_tags( $html ) );
		$this->assertSame( array( 'Day 2' ), $this->clamped( $html ) );
	}

	/**
	 * One author across many days never qualifies (no pooling across days).
	 */
	public function test_one_author_across_many_days_never_qualifies() {
		foreach ( array( 'd001', 'd002', 'd003' ) as $day ) {
			$this->share( 'a', $day, 'A-' . $day );
		}
		$html = $this->body( 'b' );
		$this->assertCount( 3, $this->day_tags( $html ) );
		$this->assertSame( array(), $this->clamped( $html ) );
	}

	/**
	 * A photo-only original (no text) from a second author counts as a poster,
	 * and its card has no text paragraph to collapse.
	 */
	public function test_photo_only_original_counts_as_a_poster() {
		global $wpdb;
		$this->share( 'a', 'd001', 'TEXT-A' );
		$this->share( 'b', 'd001', 'PHOTO-B', array(), '2026-12-22 19:00:00' );
		$id = $this->share_id( 'b', 'd001' );
		// The share snapshot of a photo-only reflection: no text, only the photo copy (#244).
		$wpdb->update( jlife_challenges_table( 'group_shares' ), array( 'body' => '' ), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$html = $this->body();
		$this->assertSame( array( 'Day 1' ), $this->clamped( $html ) );
		$this->assertStringNotContainsString( 'id="jl-body-' . $id . '"', $html, 'no text paragraph on the photo-only card' );
		$this->assertStringContainsString( 'id="jl-body-' . $this->share_id( 'a', 'd001' ) . '" class="jl-excerpt"', $html );
	}

	/**
	 * Replies are not original posts: another member replying under a single
	 * author's post does not qualify the day.
	 */
	public function test_replies_do_not_count() {
		$this->assertTrue( jlife_challenges_set_replies_enabled( $this->u['organizer'], true ) );
		$this->share( 'a', 'd001', 'ONLY-A' );
		$id = $this->share_id( 'a', 'd001' );
		$this->assertIsInt( jlife_challenges_post_reply( $this->u['b'], $id, (int) jlife_challenges_find_share( $id )['incarnation'], 'A reply from b', jlife_challenges_new_reply_key() ) );
		$view = jlife_challenges_group_view( $this->u['a'], $this->g['g1'] );
		$this->assertCount( 1, $view['posts'][0]['replies']['items'], 'the reply is there' );
		$this->assertSame( array(), $this->clamped( jlife_challenges_group_body( $view ) ) );
	}

	/**
	 * When the second author's post leaves the feed (withdrawn by its author, or
	 * hidden by an organizer), the day goes back to full text.
	 */
	public function test_withdrawn_or_hidden_second_author_reverts_the_day() {
		$this->add_twin();
		$this->share( 'a', 'd001', 'STAYS-A' );
		$this->share( 'b', 'd001', 'GOES-B', array(), '2026-12-22 19:00:00' );
		$this->assertSame( array( 'Day 1' ), $this->clamped( $this->body() ) );
		$this->assertTrue( jlife_challenges_unshare( $this->u['b'], $this->share_id( 'b', 'd001' ) ) );
		$this->assertSame( array(), $this->clamped( $this->body() ), 'withdrawn: one poster left' );

		$this->share( 'twin', 'd001', 'HIDDEN-TWIN', array(), '2026-12-22 20:00:00' );
		$this->assertSame( array( 'Day 1' ), $this->clamped( $this->body() ) );
		$this->assertTrue( jlife_challenges_hide_share( $this->u['organizer'], $this->share_id( 'twin', 'd001' ), 'test' ) );
		$this->assertSame( array(), $this->clamped( $this->body() ), 'hidden: one poster left' );
	}

	/**
	 * A share still scheduled (read ahead, not yet released) is not a feed row
	 * and does not qualify a day.
	 */
	public function test_unreleased_share_does_not_count() {
		global $wpdb;
		$this->share( 'a', 'd001', 'RELEASED-A' );
		$this->share( 'b', 'd001', 'SCHEDULED-B', array(), '2026-12-22 19:00:00' );
		$wpdb->update( jlife_challenges_table( 'group_shares' ), array( 'status' => 'scheduled' ), array( 'id' => $this->share_id( 'b', 'd001' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
		$html = $this->body();
		$this->assertStringNotContainsString( 'SCHEDULED-B', $html );
		$this->assertSame( array(), $this->clamped( $html ) );
	}

	/**
	 * Another group's posters never qualify this group's day, and the other way round.
	 */
	public function test_other_groups_do_not_affect_a_day() {
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->u['a'], $this->g['g2'] ) );
		// Group Two, Day 1: a and c. Group One, Day 1: only b.
		$this->share( 'a', 'd001', 'G2-A', array( $this->g['g2'] ) );
		$this->share( 'c', 'd001', 'G2-C', array( $this->g['g2'] ), '2026-12-22 19:00:00' );
		$this->share( 'b', 'd001', 'G1-B', array( $this->g['g1'] ), '2026-12-22 20:00:00' );
		$this->assertSame( array( 'Day 1' ), $this->clamped( $this->body( 'a', $this->g['g2'] ) ) );
		$this->assertSame( array(), $this->clamped( $this->body( 'a', $this->g['g1'] ) ) );
	}

	/**
	 * A member who left keeps their shares visible (D18), and they still count
	 * as a poster for that day (the issue's default).
	 */
	public function test_left_member_visible_share_still_counts() {
		$this->share( 'a', 'd001', 'STAYING-A' );
		$this->share( 'b', 'd001', 'LEAVING-B', array(), '2026-12-22 19:00:00' );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$html = $this->body( 'a' );
		$this->assertStringContainsString( 'LEAVING-B', $html, 'D18: still visible' );
		$this->assertSame( array( 'Day 1' ), $this->clamped( $html ) );
	}

	/**
	 * No author identity reaches the page: the view rows carry only the flag,
	 * every day tag is exactly the class, optional open and optional flag, and
	 * the wrapper carries only the two labels.
	 */
	public function test_no_author_identity_in_view_or_markup() {
		$this->share( 'a', 'd001', 'ID-A' );
		$this->share( 'b', 'd001', 'ID-B', array(), '2026-12-22 19:00:00' );
		$view = jlife_challenges_group_view( $this->u['a'], $this->g['g1'] );
		foreach ( $view['posts'] as $p ) {
			$this->assertArrayNotHasKey( 'author_id', $p );
			$this->assertArrayNotHasKey( 'user_id', $p );
			$this->assertIsBool( $p['day_clamp'] );
		}
		$html = jlife_challenges_group_body( $view );
		$this->assertStringNotContainsString( 'author_id', $html );
		$this->assertStringNotContainsString( 'user_id', $html );
		foreach ( $this->day_tags( $html ) as $tag ) {
			$this->assertMatchesRegularExpression( '#^<details class="jl-day-group"( open)?( data-jl-clamp="1")?>$#', $tag );
		}
		$this->assertSame( 1, preg_match_all( '#<div class="jl-group-feed"[^>]*>#', $html, $m ) );
		$this->assertMatchesRegularExpression( '#^<div class="jl-group-feed" data-more="[^"]+" data-less="[^"]+">$#', $m[0][0] );
		// Every data- attribute the feature adds is one of these three; none holds a user ID.
		preg_match_all( '#\sdata-(jl-clamp|more|less)="([^"]*)"#', $html, $attrs, PREG_SET_ORDER );
		foreach ( $attrs as $a ) {
			foreach ( array( 'a', 'b' ) as $who ) {
				$this->assertNotSame( (string) $this->u[ $who ], $a[2] );
			}
		}
	}

	/**
	 * The original post body has an id for aria-controls; it stays the card's direct child.
	 */
	public function test_post_body_has_an_id_under_its_card() {
		$this->share( 'b', 'd001', 'BODY-B' );
		$id   = $this->share_id( 'b', 'd001' );
		$html = $this->body();
		$this->assertMatchesRegularExpression( '#<article id="jl-post-' . $id . '" class="jl-post"><p class="jl-post-meta">.*?</p><p id="jl-body-' . $id . '" class="jl-excerpt">[^<]*BODY-B#s', $html );
	}

	/**
	 * Labels: English, and the Vietnamese draft.
	 */
	public function test_labels_on_the_wrapper() {
		$this->share( 'b', 'd001', 'LABEL-B' );
		$this->assertStringContainsString( '<div class="jl-group-feed" data-more="See more" data-less="See less">', $this->body() );
		$catalog = include dirname( __DIR__ ) . '/languages/jlife-challenges-vi.l10n.php';
		$this->assertSame( 'Xem thêm', $catalog['messages']['See more'] );
		$this->assertSame( 'Thu gọn', $catalog['messages']['See less'] );
	}

	/**
	 * The script loads only on My Group and only when some day qualifies. A
	 * participant's text spelling the attribute cannot turn it on (it is escaped).
	 */
	public function test_script_only_when_a_day_qualifies() {
		$this->share( 'a', 'd001', ' data-jl-clamp="1" ' );
		$single = $this->body();
		$this->assertSame( array(), $this->clamped( $single ) );
		$this->assertStringNotContainsString( 'see-more.js', jlife_challenges_page_html( 'My Group', $single, 'group' ) );

		$this->share( 'b', 'd001', 'SECOND', array(), '2026-12-22 19:00:00' );
		$double = $this->body();
		$this->assertSame( array( 'Day 1' ), $this->clamped( $double ) );
		$page = jlife_challenges_page_html( 'My Group', $double, 'group' );
		$this->assertSame( 1, substr_count( $page, 'see-more.js?v=2' ) );
		$this->assertStringNotContainsString( 'see-more.js', jlife_challenges_page_html( 'Today', $double, 'today' ), 'never on another page' );
	}

	/**
	 * Today's leader thoughts render exactly as before: no id, no flag, no wrapper.
	 */
	public function test_leader_thoughts_unchanged() {
		$view = array(
			'leader_thoughts' => array(
				array(
					'group_id'   => 7,
					'group_name' => 'Group One',
					'author'     => 'Aname',
					'body'       => "Line one\nLine two",
					'photo_id'   => 0,
					'share_id'   => 0,
				),
			),
		);
		$this->assertSame(
			'<details class="jl-leader-thoughts"><summary>Group One’s Starter’s thoughts</summary><div class="jl-leader-body"><p class="jl-post-meta">Aname</p><p class="jl-excerpt">Line one' . "\n" . 'Line two</p></div></details>',
			jlife_challenges_render_leader_thoughts( $view )
		);
	}
}
