<?php
/**
 * Reporting and organizer moderation of group posts and replies (#298 Slice 2
 * part 2; docs/challenges-engine-design.md §4n): only a current group reader may
 * report someone else's item, a report is bound to the posting and version
 * seen, organizers see one reported item at a time and only while it is still
 * that version, hiding needs a current report, and nothing leaks into the
 * audit log.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tests read the plugin's own tables directly.

/**
 * Report tests.
 */
class Test_Reports extends Jlife_Challenges_TestCase {

	/**
	 * A reason marker that must never reach the audit log.
	 */
	const REASON = 'walrus-teapot-reason';

	/**
	 * Clear posted fields.
	 */
	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Switch Reply on (Report on posts works without it).
	 */
	private function enable() {
		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '1' );
	}

	/**
	 * A fixture user submits today's entry and shares it with Group One.
	 *
	 * @param string $who Fixture user.
	 * @param string $tag Text tag.
	 * @return array { entry: int, share: int }
	 */
	private function post( $who = 'a', $tag = 'zebra-post' ) {
		$r = jlife_challenges_submit( $this->u[ $who ], $this->campaign, null, $this->soap( $tag ) );
		$this->assertIsArray( $r );
		$share = jlife_challenges_share( $this->u[ $who ], (int) $r['entry_id'], $this->g['g1'] );
		$this->assertIsInt( $share );
		return array(
			'entry' => (int) $r['entry_id'],
			'share' => $share,
		);
	}

	/**
	 * Report an item as a fixture user, with what the item shows now unless given.
	 *
	 * @param string      $who     Reporter.
	 * @param string      $kind    share|reply.
	 * @param int         $id      Item.
	 * @param string      $reason  Reason.
	 * @param int|null    $inc     Incarnation seen.
	 * @param string|null $version Version seen.
	 * @return int|WP_Error
	 */
	private function report( $who, $kind, $id, $reason = '', $inc = null, $version = null ) {
		$t = jlife_challenges_report_target( $kind, $id );
		return jlife_challenges_report_item( $this->u[ $who ], $kind, $id, $inc ?? ( $t ? $t['incarnation'] : 1 ), $version ?? ( $t ? $t['version'] : '' ), $reason );
	}

	/**
	 * A reply by a fixture user.
	 *
	 * @param string $who   Writer.
	 * @param int    $share Post.
	 * @param string $body  Text.
	 * @return int
	 */
	private function reply( $who, $share, $body = 'Amen' ) {
		$id = jlife_challenges_post_reply( $this->u[ $who ], $share, (int) jlife_challenges_find_share( $share )['incarnation'], $body, jlife_challenges_new_reply_key() );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * The audit log as one string.
	 *
	 * @return string
	 */
	private function log() {
		global $wpdb;
		return (string) wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ), ARRAY_A ) );
	}

	/**
	 * Report rows.
	 *
	 * @return array[]
	 */
	private function reports() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'content_reports' ) . ' ORDER BY id', ARRAY_A );
	}

	/**
	 * With Reply off (the default) a post can still be reported; replies are
	 * hidden, so none carries Report or can be reported.
	 */
	public function test_off_by_default() {
		$share = $this->post()['share'];
		$this->enable();
		$reply = $this->reply( 'a', $share );
		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '0' );

		$html = jlife_challenges_group_post_html( jlife_challenges_group_view( $this->u['b'], $this->g['g1'] )['posts'][0] );
		$this->assertStringContainsString( 'Report this post', $html );
		$this->assertStringNotContainsString( 'Report this reply', $html );
		$this->assertSame( 'jlife_denied', $this->report( 'b', 'reply', $reply )->get_error_code(), 'a hidden reply' );
		$this->assertSame( 'jlife_denied', $this->report( 'c', 'share', $share )->get_error_code(), 'other group' );
		$this->assertSame( 'jlife_denied', $this->report( 'a', 'share', $share )->get_error_code(), 'own post' );
		$this->assertIsInt( $this->report( 'b', 'share', $share ) );
		$this->assertCount( 1, $this->reports() );
	}

	/**
	 * J-Life → Reports works with Reply off: it is in the menu, lists and opens
	 * reports on posts and on replies filed earlier, and resolves both.
	 */
	public function test_organizer_reviews_with_reply_off() {
		$this->enable();
		$share    = $this->post()['share'];
		$reply    = $this->reply( 'a', $share, 'Unkind words' );
		$on_reply = $this->report( 'b', 'reply', $reply );
		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '0' );
		$on_post = $this->report( 'b', 'share', $share );
		$this->assertIsInt( $on_post );

		wp_set_current_user( $this->u['organizer'] );
		global $submenu;
		jlife_challenges_reports_admin_menu();
		$this->assertContains( JLIFE_CHALLENGES_REPORTS_PAGE, array_column( (array) ( $submenu[ JLIFE_CHALLENGES_REMINDERS_PAGE ] ?? array() ), 2 ) );
		ob_start();
		jlife_challenges_reports_admin_page();
		$screen = (string) ob_get_clean();
		$this->assertStringContainsString( 'report=' . $on_reply, $screen );
		$this->assertStringContainsString( 'report=' . $on_post, $screen );

		$this->assertSame( 'Unkind words', jlife_challenges_review_report( $this->u['organizer'], $on_reply )['body'] );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $on_reply, 'hide', 'Please be kind' ) );
		$this->assertTrue( jlife_challenges_review_report( $this->u['organizer'], $on_post )['current'] );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $on_post, 'hide', 'Off-topic' ) );
		$this->assertSame( 'hidden', jlife_challenges_find_share( $share )['status'] );
	}

	/**
	 * A member reports another member's post; the same report again is a no-op.
	 */
	public function test_member_reports_a_post_once() {
		$this->enable();
		$share = $this->post()['share'];
		$id    = $this->report( 'b', 'share', $share, self::REASON );
		$this->assertIsInt( $id );
		$this->assertSame( $id, $this->report( 'b', 'share', $share, 'again' ) );
		$rows = $this->reports();
		$this->assertCount( 1, $rows );
		$this->assertSame( self::REASON, $rows[0]['reason'] );
		$this->assertSame( 'open', $rows[0]['status'] );
		$this->assertSame( (int) $this->u['a'], (int) $rows[0]['author_id'] );
		$this->assertStringNotContainsString( 'zebra', (string) wp_json_encode( $rows ), 'no copy of the post' );
		$this->assertStringContainsString( 'item_reported', $this->log() );
		$this->assertStringNotContainsString( self::REASON, $this->log(), 'reasons stay out of the audit log' );
	}

	/**
	 * Authors cannot report themselves; outsiders, other groups, former members
	 * and signed-out users get the uniform denial.
	 */
	public function test_who_may_not_report() {
		$this->enable();
		$share = $this->post()['share'];
		$reply = $this->reply( 'b', $share );
		$this->assertSame( 'jlife_denied', $this->report( 'a', 'share', $share )->get_error_code(), 'own post' );
		$this->assertSame( 'jlife_denied', $this->report( 'b', 'reply', $reply )->get_error_code(), 'own reply' );
		$this->assertSame( 'jlife_denied', $this->report( 'c', 'share', $share )->get_error_code(), 'other group' );
		$this->assertSame( 'jlife_denied', $this->report( 'outsider', 'share', $share )->get_error_code(), 'not enrolled' );
		$this->assertSame( 'jlife_denied', jlife_challenges_report_item( 0, 'share', $share, 1, '', '' )->get_error_code(), 'signed out' );
		$this->assertSame( 'jlife_denied', $this->report( 'b', 'other', $share )->get_error_code(), 'unknown kind' );
		$this->assertSame( 'jlife_denied', $this->report( 'b', 'share', 999999 )->get_error_code(), 'no such post' );
		$this->assertSame( 'jlife_denied', jlife_challenges_report_item( $this->u['b'], 'share', $share, 1, 'not-a-date', '' )->get_error_code(), 'bad version' );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assertSame( 'jlife_denied', $this->report( 'b', 'share', $share )->get_error_code(), 'former member' );
		$this->assertSame( array(), $this->reports() );
	}

	/**
	 * A report names the posting and version seen: after an edit or a re-share the
	 * old form is stale and lands nowhere.
	 */
	public function test_stale_postings_and_versions() {
		$this->enable();
		$post = $this->post();
		$seen = jlife_challenges_report_target( 'share', $post['share'] );

		$this->assertIsArray( jlife_challenges_submit( $this->u['a'], $this->campaign, null, $this->soap( 'changed' ) ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertNotSame( '', jlife_challenges_report_target( 'share', $post['share'] )['version'] );
		$this->assertSame( 'jlife_report_stale', $this->report( 'b', 'share', $post['share'], '', $seen['incarnation'], $seen['version'] )->get_error_code(), 'edited since' );

		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		$this->assertSame( 'jlife_report_stale', $this->report( 'b', 'share', $post['share'] )->get_error_code(), 'removed' );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertSame( 'jlife_report_stale', $this->report( 'b', 'share', $post['share'], '', $seen['incarnation'], '' )->get_error_code(), 're-shared since' );
		$this->assertIsInt( $this->report( 'b', 'share', $post['share'] ), 'the new posting can be reported' );
	}

	/**
	 * Reason length is counted as typed, and the hourly limit holds.
	 */
	public function test_reason_length_and_rate() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertSame( 'jlife_report_too_long', $this->report( 'b', 'share', $share, str_repeat( 'x', 201 ) )->get_error_code() );
		$this->assertIsInt( $this->report( 'b', 'share', $share, str_repeat( '<', 200 ) ), '"<" counts as one character' );

		global $wpdb;
		$t = jlife_challenges_table( 'content_reports' );
		for ( $i = 1; $i < JLIFE_CHALLENGES_REPORT_RATE_PER_HOUR; $i++ ) {
			$wpdb->insert(
				$t,
				array(
					'kind'        => 'share',
					'item_id'     => 900000 + $i,
					'share_id'    => 900000 + $i,
					'group_id'    => $this->g['g1'],
					'campaign_id' => $this->campaign,
					'author_id'   => $this->u['a'],
					'reporter_id' => $this->u['b'],
					'created'     => jlife_challenges_now_mysql(),
				)
			);
		}
		$reply = $this->reply( 'a', $share );
		$this->assertSame( 'jlife_report_rate', $this->report( 'b', 'reply', $reply )->get_error_code() );
	}

	/**
	 * Replies can be reported; deleted or hidden ones cannot.
	 */
	public function test_reporting_replies() {
		$this->enable();
		$share = $this->post()['share'];
		$reply = $this->reply( 'a', $share );
		$this->assertIsInt( $this->report( 'b', 'reply', $reply ) );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['a'], $reply ) );
		$other = $this->reply( 'a', $share, 'Second' );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['a'], $other ) );
		$this->assertSame( 'jlife_report_stale', $this->report( 'b', 'reply', $other )->get_error_code() );
	}

	/**
	 * The organizer list: organizers only; names for pastoral follow-up, never the text.
	 */
	public function test_open_list_names_people_but_shows_no_content() {
		$this->enable();
		$share = $this->post()['share'];
		$this->report( 'b', 'share', $share, self::REASON );
		$this->assertSame( 'jlife_denied', jlife_challenges_open_reports( $this->u['b'] )->get_error_code() );
		$rows = jlife_challenges_open_reports( $this->u['organizer'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Group One', $rows[0]['group_name'] );
		$this->assertTrue( $rows[0]['current'] );
		$this->assertSame( jlife_challenges_admin_person_name( $this->u['a'] ), $rows[0]['author'] );
		$this->assertSame( jlife_challenges_admin_person_name( $this->u['b'] ), $rows[0]['reporter'] );
		$html = jlife_challenges_reports_admin_list_html( $rows );
		$this->assertStringContainsString( self::REASON, $html );
		$this->assertStringNotContainsString( 'zebra', $html, 'no content in the list' );
		$this->assertStringContainsString( esc_html( $rows[0]['author'] ), $html, 'author named for follow-up' );
		$this->assertStringContainsString( esc_html( $rows[0]['reporter'] ), $html, 'reporter named for follow-up' );
	}

	/**
	 * Reviewing shows that one item while it is current, is audited, and shows
	 * nothing once the post changed (never a replacement).
	 */
	public function test_review_is_narrow_and_audited() {
		$this->enable();
		$post = $this->post();
		$id   = $this->report( 'b', 'share', $post['share'] );
		$this->assertSame( 'jlife_denied', jlife_challenges_review_report( $this->u['b'], $id )->get_error_code() );

		$review = jlife_challenges_review_report( $this->u['organizer'], $id );
		$this->assertTrue( $review['current'] );
		$this->assertSame( jlife_challenges_find_share( $post['share'] )['body'], $review['body'] );
		$this->assertStringContainsString( 'report_viewed', $this->log() );

		$this->assertIsArray( jlife_challenges_submit( $this->u['a'], $this->campaign, null, $this->soap( 'replacement' ) ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$review = jlife_challenges_review_report( $this->u['organizer'], $id );
		$this->assertFalse( $review['current'] );
		$this->assertSame( '', $review['body'] );
		$html = jlife_challenges_reports_admin_review_html( $review );
		$this->assertStringNotContainsString( 'replacement', $html );
		$this->assertStringNotContainsString( 'value="hide"', $html );
		$this->assertFalse( jlife_challenges_open_reports( $this->u['organizer'] )[0]['current'] );
	}

	/**
	 * Hiding from a current report hides the post, tells the author and closes
	 * every open report on that version; a second resolve is refused.
	 */
	public function test_hide_post_from_report() {
		$this->enable();
		$share = $this->post()['share'];
		$this->add_reader( 'd' );
		$first  = $this->report( 'b', 'share', $share );
		$second = $this->report( 'd', 'share', $share );
		$this->assertSame( 1, jlife_challenges_review_report( $this->u['organizer'], $first )['others'] );
		$this->assertSame( 'jlife_report_reason', jlife_challenges_resolve_report( $this->u['organizer'], $first, 'hide', '' )->get_error_code() );
		$this->assertSame( 'jlife_denied', jlife_challenges_resolve_report( $this->u['b'], $first, 'hide', 'x' )->get_error_code() );

		$this->assertSame( 2, jlife_challenges_resolve_report( $this->u['organizer'], $first, 'hide', 'Off-topic' ) );
		$row = jlife_challenges_find_share( $share );
		$this->assertSame( 'hidden', $row['status'] );
		$this->assertSame( 'Off-topic', $row['hidden_reason'] );
		$this->assertSame( 'hidden', jlife_challenges_get_report( $second )['status'] );
		$this->assertSame( (int) $this->u['organizer'], (int) jlife_challenges_get_report( $second )['resolved_by'] );
		$this->assertSame( 'jlife_report_closed', jlife_challenges_resolve_report( $this->u['organizer'], $second, 'dismiss' )->get_error_code() );
		$this->assertSame( '', jlife_challenges_review_report( $this->u['organizer'], $first )['body'], 'a resolved report shows no text' );
		$this->assertStringNotContainsString( 'Off-topic', $this->log() );
	}

	/**
	 * Hiding a reply: the group no longer sees it; its author does, with the reason.
	 */
	public function test_hide_reply_from_report() {
		$this->enable();
		$share = $this->post()['share'];
		$reply = $this->reply( 'b', $share, 'Unkind words' );
		$id    = $this->report( 'a', 'reply', $reply );
		$this->assertSame( 'Unkind words', jlife_challenges_review_report( $this->u['organizer'], $id )['body'] );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $id, 'hide', 'Please be kind' ) );

		$this->assertSame( array(), jlife_challenges_share_replies( $this->u['a'], array( $share ) )[ $share ], 'the group no longer sees it' );
		$mine = jlife_challenges_share_replies( $this->u['b'], array( $share ) )[ $share ];
		$this->assertCount( 1, $mine );
		$this->assertTrue( $mine[0]['hidden'] );
		$this->assertSame( 'Please be kind', $mine[0]['reason'] );
		$html = jlife_challenges_replies_html(
			array(
				'id'          => $share,
				'incarnation' => 1,
				'replies'     => array(
					'items' => $mine,
					'can'   => true,
				),
			)
		);
		$this->assertStringContainsString( 'Please be kind', $html );
		$this->assertStringContainsString( '>Reply<', $html, 'a hidden reply is not counted' );
		$this->assertStringContainsString( 'reply_hidden', $this->log() );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $reply ), 'the author can still delete it' );
	}

	/**
	 * A stale report can only be dismissed, never hide what replaced the item.
	 */
	public function test_stale_report_cannot_hide() {
		$this->enable();
		$post = $this->post();
		$id   = $this->report( 'b', 'share', $post['share'] );
		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertSame( 'jlife_report_changed', jlife_challenges_resolve_report( $this->u['organizer'], $id, 'hide', 'x' )->get_error_code() );
		$this->assertSame( 'shared', jlife_challenges_find_share( $post['share'] )['status'] );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $id, 'dismiss' ) );
		$this->assertSame( 'dismissed', jlife_challenges_get_report( $id )['status'] );
	}

	/**
	 * Dismissing changes nothing but the report; an already hidden item closes without a reason.
	 */
	public function test_dismiss_and_already_hidden() {
		$this->enable();
		$share = $this->post()['share'];
		$id    = $this->report( 'b', 'share', $share );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $id, 'dismiss' ) );
		$this->assertSame( 'shared', jlife_challenges_find_share( $share )['status'] );

		$reply = $this->reply( 'a', $share );
		$r1    = $this->report( 'b', 'reply', $reply );
		$this->assertTrue( jlife_challenges_hide_reply( $this->u['organizer'], $reply, 'Earlier' ) );
		$review = jlife_challenges_review_report( $this->u['organizer'], $r1 );
		$this->assertSame( 'hidden', $review['state'] );
		$this->assertStringContainsString( 'Close as hidden', jlife_challenges_reports_admin_review_html( $review ) );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $r1, 'hide', '' ) );
	}

	/**
	 * Account deletion removes reports the person sent and reports about their items.
	 */
	public function test_purge() {
		$this->enable();
		$a_share = $this->post()['share'];
		$b_share = $this->post( 'b' )['share'];
		$this->add_reader( 'd' );
		$this->report( 'b', 'share', $a_share );
		$this->report( 'a', 'share', $b_share );
		$keep = $this->report( 'd', 'share', $b_share );
		jlife_challenges_purge_user_data( $this->u['a'] );
		$this->assertSame( array( (string) $keep ), array_column( $this->reports(), 'id' ) );
	}

	/**
	 * Account deletion also removes reports on other people's replies under the person's posts (review item 1).
	 */
	public function test_purge_reports_on_replies_under_their_posts() {
		$this->enable();
		$a_share = $this->post()['share'];
		$b_share = $this->post( 'b' )['share'];
		$this->add_reader( 'd' );
		$under = $this->reply( 'b', $a_share, 'Reply under A' );
		$this->report( 'd', 'reply', $under, self::REASON );
		$elsewhere = $this->reply( 'd', $b_share, 'Reply under B' );
		$keep      = $this->report( 'b', 'reply', $elsewhere );
		jlife_challenges_purge_user_data( $this->u['a'] );
		$this->assertSame( array( (string) $keep ), array_column( $this->reports(), 'id' ), 'no orphan report on a reply that went with the post' );
	}

	/**
	 * Hiding through a report changes only the reported posting and version, in the same UPDATE (review item 2).
	 */
	public function test_hide_is_bound_to_the_reported_version() {
		global $wpdb;
		$this->enable();
		$share = $this->post()['share'];
		$org   = $this->u['organizer'];
		$t     = jlife_challenges_table( 'group_shares' );
		$this->assertSame(
			'jlife_report_changed',
			jlife_challenges_hide_share(
				$org,
				$share,
				'x',
				array(
					'incarnation' => 2,
					'version'     => '',
				)
			)->get_error_code(),
			'an earlier posting'
		);
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET edited = %s WHERE id = %d", '2026-11-30 10:00:00', $share ) );
		$this->assertSame(
			'jlife_report_changed',
			jlife_challenges_hide_share(
				$org,
				$share,
				'x',
				array(
					'incarnation' => 1,
					'version'     => '',
				)
			)->get_error_code(),
			'edited after the report'
		);
		$this->assertSame(
			'jlife_report_changed',
			jlife_challenges_hide_share(
				$org,
				$share,
				'x',
				array(
					'incarnation' => 1,
					'version'     => '2026-11-30 09:00:00',
				)
			)->get_error_code(),
			'another edit'
		);
		$this->assertSame( 'shared', jlife_challenges_find_share( $share )['status'] );
		$this->assertStringNotContainsString( 'share_hidden', $this->log() );
		$this->assertTrue(
			jlife_challenges_hide_share(
				$org,
				$share,
				'Off-topic',
				array(
					'incarnation' => 1,
					'version'     => '2026-11-30 10:00:00',
				)
			)
		);
		$this->assertSame( 'hidden', jlife_challenges_find_share( $share )['status'] );

		$share2 = $this->post( 'b', 'other-post' )['share'];
		$reply  = $this->reply( 'a', $share2 );
		$this->assertTrue( jlife_challenges_hide_reply( $org, $reply, 'Once' ) );
		$this->assertSame( 'jlife_report_changed', jlife_challenges_hide_reply( $org, $reply, 'Twice' )->get_error_code(), 'only a visible reply' );
		$this->assertSame( 'Once', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT hidden_reason FROM ' . jlife_challenges_table( 'share_replies' ) . ' WHERE id = %d', $reply ) ) );
	}

	/**
	 * Account deletion removes the person's kept reply drafts, and nobody else's (review item 3).
	 */
	public function test_purge_removes_reply_drafts() {
		global $wpdb;
		$a = $this->u['a'];
		$b = $this->u['b'];
		set_transient( jlife_challenges_reply_draft_key( $a, 7 ), self::REASON, 900 );
		set_transient( jlife_challenges_reply_draft_key( $a, 8 ), self::REASON, 900 );
		set_transient( jlife_challenges_reply_draft_key( $b, 7 ), 'keep', 900 );
		jlife_challenges_purge_user_data( $a );
		$left = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( 'jlife_reply_draft_' ) . '%' ) );
		sort( $left );
		$this->assertSame( array( '_transient_jlife_reply_draft_' . $b . '_7', '_transient_timeout_jlife_reply_draft_' . $b . '_7' ), $left );
	}

	/**
	 * The Report control: on others' posts and replies only, carrying the posting and version.
	 */
	public function test_report_controls_render() {
		$this->enable();
		$share = $this->post()['share'];
		$this->reply( 'a', $share );
		$this->reply( 'b', $share );
		$view = jlife_challenges_group_view( $this->u['b'], $this->g['g1'] );
		$html = jlife_challenges_group_post_html( $view['posts'][0] );
		$this->assertSame( 1, substr_count( $html, 'Report this post' ) );
		$this->assertSame( 1, substr_count( $html, 'Report this reply' ), 'not on their own reply' );
		$this->assertStringContainsString( 'name="jl_report_inc" value="1"', $html );
		$this->assertStringContainsString( 'name="_jlife_report"', $html );

		$own = jlife_challenges_group_post_html( jlife_challenges_group_view( $this->u['a'], $this->g['g1'] )['posts'][0] );
		$this->assertStringNotContainsString( 'Report this post', $own );

		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '0' );
		$off = jlife_challenges_group_post_html( jlife_challenges_group_view( $this->u['b'], $this->g['g1'] )['posts'][0] );
		$this->assertSame( 1, substr_count( $off, 'Report this post' ), 'posts, whatever the switch' );
		$this->assertStringNotContainsString( 'Report this reply', $off );
	}

	/**
	 * The report handler needs a nonce.
	 */
	public function test_handler_requires_a_nonce() {
		$this->enable();
		$share = $this->post()['share'];
		wp_set_current_user( $this->u['b'] );
		$_POST = array(
			'jl_report_kind' => 'share',
			'jl_report_item' => (string) $share,
			'jl_report_inc'  => '1',
			'jl_report_ver'  => '',
		);
		$this->expectException( WPDieException::class );
		jlife_challenges_handle_report_post( $this->u['b'] );
	}

	/**
	 * A closed campaign takes no new reports of posts or replies; outsiders still
	 * get the uniform denial, and a form sent after the close says it closed.
	 */
	public function test_closed_campaign_takes_no_reports() {
		$this->enable();
		$share = $this->post()['share'];
		$reply = $this->reply( 'a', $share );
		$this->assertIsArray( jlife_challenges_close_campaign( $this->u['organizer'], $this->campaign ) );

		$this->assertSame( 'jlife_campaign_closed', $this->report( 'b', 'share', $share )->get_error_code(), 'a post' );
		$this->assertSame( 'jlife_campaign_closed', $this->report( 'b', 'reply', $reply )->get_error_code(), 'a reply' );
		foreach ( array( 'outsider', 'c', 'a' ) as $who ) {
			$this->assertSame( 'jlife_denied', $this->report( $who, 'share', $share )->get_error_code(), $who . ', post' );
			$this->assertSame( 'jlife_denied', $this->report( $who, 'reply', $reply )->get_error_code(), $who . ', reply' );
		}
		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '0' );
		$this->assertSame( 'jlife_denied', $this->report( 'b', 'reply', $reply )->get_error_code(), 'a hidden reply' );
		$this->assertSame( array(), $this->reports(), 'no row written' );

		wp_set_current_user( $this->u['b'] );
		$_POST                     = array(
			'jl_report_kind' => 'share',
			'jl_report_item' => (string) $share,
			'jl_report_inc'  => '1',
			'jl_report_ver'  => '',
		);
		$_REQUEST['_jlife_report'] = wp_create_nonce( 'jlife_report' );
		$stop                      = static function ( $url ) {
			throw new RuntimeException( esc_url_raw( $url ) );
		};
		add_filter( 'wp_redirect', $stop );
		$to = '';
		try {
			jlife_challenges_handle_report_post( $this->u['b'] );
		} catch ( RuntimeException $e ) {
			$to = $e->getMessage();
		}
		remove_filter( 'wp_redirect', $stop );
		$this->assertStringContainsString( 'rpt=closed', $to );
		$this->assertSame( jlife_challenges_campaign_closed_error()->get_error_message(), jlife_challenges_report_notice( 'closed' ) );
		$this->assertSame( array(), $this->reports() );
	}

	/**
	 * The group feed of a closed campaign offers no Report control.
	 */
	public function test_closed_campaign_has_no_report_controls() {
		$this->enable();
		$share = $this->post()['share'];
		$this->reply( 'a', $share, 'walrus-reply' );
		$open = jlife_challenges_group_body( jlife_challenges_group_view( $this->u['b'], $this->g['g1'] ) );
		$this->assertStringContainsString( 'Report this post', $open );
		$this->assertStringContainsString( 'Report this reply', $open );

		$this->assertIsArray( jlife_challenges_close_campaign( $this->u['organizer'], $this->campaign ) );
		$closed = jlife_challenges_group_body( jlife_challenges_group_view( $this->u['b'], $this->g['g1'] ) );
		$this->assertStringContainsString( 'zebra-post', $closed, 'the feed is still readable' );
		$this->assertStringContainsString( 'walrus-reply', $closed );
		$this->assertStringNotContainsString( 'Report this', $closed );
		$this->assertStringNotContainsString( 'jl_report_', $closed );
	}

	/**
	 * Reports filed before the close can still be reviewed, hidden and dismissed.
	 */
	public function test_reports_resolve_after_close() {
		$this->enable();
		$share    = $this->post()['share'];
		$reply    = $this->reply( 'a', $share, 'Unkind words' );
		$on_post  = $this->report( 'b', 'share', $share );
		$on_reply = $this->report( 'b', 'reply', $reply );
		$other    = $this->report( 'a', 'share', $this->post( 'b', 'other-post' )['share'] );
		$this->assertIsArray( jlife_challenges_close_campaign( $this->u['organizer'], $this->campaign ) );

		$this->assertCount( 3, jlife_challenges_open_reports( $this->u['organizer'] ) );
		$this->assertSame( 'Unkind words', jlife_challenges_review_report( $this->u['organizer'], $on_reply )['body'] );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $on_reply, 'hide', 'Please be kind' ) );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $on_post, 'hide', 'Off-topic' ) );
		$this->assertSame( 'hidden', jlife_challenges_find_share( $share )['status'] );
		$this->assertSame( 1, jlife_challenges_resolve_report( $this->u['organizer'], $other, 'dismiss' ) );
		$this->assertSame( array(), jlife_challenges_open_reports( $this->u['organizer'] ) );
	}

	/**
	 * The review names the author and every open reporter.
	 */
	public function test_review_names_author_and_reporters() {
		$this->enable();
		$share = $this->post()['share'];
		$this->add_reader( 'd' );
		$id = $this->report( 'b', 'share', $share, 'First reason' );
		$this->report( 'd', 'share', $share, 'Second reason' );
		$review = jlife_challenges_review_report( $this->u['organizer'], $id );
		$this->assertSame( jlife_challenges_admin_person_name( $this->u['a'] ), $review['author'] );
		$this->assertSame( array( jlife_challenges_admin_person_name( $this->u['b'] ), jlife_challenges_admin_person_name( $this->u['d'] ) ), array_column( $review['reporters'], 'name' ) );
		$html = jlife_challenges_reports_admin_review_html( $review );
		$this->assertStringContainsString( 'Second reason', $html );
		$this->assertStringContainsString( 'zebra-post', $html, 'the reported text' );
	}

	/**
	 * A reported post's photo: shown to an organizer while the report is open and
	 * current, never to anyone else or after the post changed.
	 */
	public function test_photo_on_a_reported_post() {
		$this->enable();
		$base = trailingslashit( get_temp_dir() ) . 'jlife-rp-' . wp_generate_password( 8, false );
		$dir  = static function () use ( $base ) {
			return $base;
		};
		add_filter( 'jlife_challenges_photo_dir', $dir );
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'campaigns' ), array( 'accepts_photos' => 1 ), array( 'id' => $this->campaign ) );
		$im = imagecreatetruecolor( 400, 300 );
		imagefilledrectangle( $im, 0, 0, 400, 300, imagecolorallocate( $im, 200, 100, 50 ) );
		ob_start();
		imagejpeg( $im, null, 90 );
		$bytes = (string) ob_get_clean();
		imagedestroy( $im );
		$tmp = trailingslashit( get_temp_dir() ) . 'jlife-up-' . wp_generate_password( 8, false );
		file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$upload = array(
			'name'     => 'reflection.jpg',
			'type'     => 'image/jpeg',
			'tmp_name' => $tmp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => strlen( $bytes ),
		);
		$this->assertIsArray( jlife_challenges_photo_attach( $this->u['a'], $this->campaign, null, $upload ) );
		$post = $this->post();
		$this->assertGreaterThan( 0, jlife_challenges_share_photo_ids( array( $post['share'] ) )[ $post['share'] ] ?? 0 );

		$id     = $this->report( 'b', 'share', $post['share'], 'The photo' );
		$review = jlife_challenges_review_report( $this->u['organizer'], $id );
		$this->assertTrue( $review['photo'] );
		$this->assertStringContainsString( 'jlife_report_photo', jlife_challenges_reports_admin_review_html( $review ) );
		$this->assertNotNull( jlife_challenges_report_photo_file( $this->u['organizer'], $id ) );
		$this->assertNotNull( jlife_challenges_report_photo_file( $this->u['organizer'], $id, 'thumb' ) );
		$this->assertNull( jlife_challenges_report_photo_file( $this->u['b'], $id ), 'organizers only' );

		$reply = $this->reply( 'b', $post['share'] );
		$rid   = $this->report( 'a', 'reply', $reply );
		$this->assertFalse( jlife_challenges_review_report( $this->u['organizer'], $rid )['photo'], 'a reply report has no photo' );
		$this->assertNull( jlife_challenges_report_photo_file( $this->u['organizer'], $rid ) );

		$this->assertIsArray( jlife_challenges_submit( $this->u['a'], $this->campaign, null, $this->soap( 'changed' ) ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertNull( jlife_challenges_report_photo_file( $this->u['organizer'], $id ), 'not after the post changed' );
		$this->assertFalse( jlife_challenges_review_report( $this->u['organizer'], $id )['photo'] );

		remove_filter( 'jlife_challenges_photo_dir', $dir );
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.WP.AlternativeFunctions.unlink_unlink -- test cleanup.
		}
		rmdir( $base ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test cleanup.
	}

	/**
	 * One more member of Group One.
	 *
	 * @param string $key Key for $this->u.
	 */
	private function add_reader( $key ) {
		$this->u[ $key ] = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'first_name' => ucfirst( $key ) . 'name',
			)
		);
		$now             = $this->now;
		$this->set_now( '2026-12-01 18:00:00' );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->u[ $key ], $this->g['g1'], 'adult' ) );
		$this->now = $now;
	}
}
