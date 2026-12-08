<?php
/**
 * Replies on group shares (#298 Slice 2; docs/challenges-engine-design.md §4n):
 * only current members of that group, only released posts, bound to the post's
 * incarnation, one reply per form, removed with the post or the account, the
 * "Edited" mark on a changed post, and off by default.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tests read the plugin's own tables directly.

/**
 * Reply tests.
 */
class Test_Replies extends Jlife_Challenges_TestCase {

	/**
	 * A marker that must never reach the audit log or a former member's list.
	 */
	const SECRET = 'zebra-lantern-reply-text';

	/**
	 * Clear any posted fields a handler test left behind.
	 */
	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		parent::tear_down();
	}

	/**
	 * Switch the feature on (it is off by default).
	 */
	private function enable() {
		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '1' );
	}

	/**
	 * A fixture user submits today's entry and shares it with a group.
	 *
	 * @param string   $who   Fixture user.
	 * @param int|null $group Group ID (default Group One).
	 * @return array { entry: int, share: int }
	 */
	private function post( $who = 'a', $group = null ) {
		$r = jlife_challenges_submit( $this->u[ $who ], $this->campaign, null, $this->soap( $who ) );
		$this->assertIsArray( $r );
		$share = jlife_challenges_share( $this->u[ $who ], (int) $r['entry_id'], $group ?? $this->g['g1'] );
		$this->assertIsInt( $share );
		return array(
			'entry' => (int) $r['entry_id'],
			'share' => $share,
		);
	}

	/**
	 * Enroll one more fixture user into a group, as of the sign-up period.
	 *
	 * @param string $key      Key for $this->u.
	 * @param int    $group    Group ID.
	 * @param string $age_band adult|minor.
	 * @return int User ID.
	 */
	private function add_member( $key, $group, $age_band = 'adult' ) {
		$this->u[ $key ] = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'first_name' => ucfirst( $key ) . 'name',
				'last_name'  => 'Private',
			)
		);
		$now             = $this->now;
		$this->set_now( '2026-12-01 18:00:00' );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->u[ $key ], $group, $age_band ) );
		$this->now = $now;
		return $this->u[ $key ];
	}

	/**
	 * A starter of a new group, one member, and the starter's share for Day 2 (not open yet).
	 *
	 * @return array { group: int, entry: int, share: int }
	 */
	private function scheduled_post() {
		$starter = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'first_name' => 'Sam',
			)
		);
		$this->assertIsInt( jlife_challenges_enroll_solo( $starter, $this->campaign, 'adult' ) );
		$made = jlife_challenges_start_group( $starter, 'Alpha' );
		$this->assertIsArray( $made );
		$this->u['starter'] = $starter;
		$group              = (int) $made['id'];
		$this->add_member( 'mia', $group );

		$r = jlife_challenges_submit( $starter, $this->campaign, 'd002', $this->soap( 'early' ) );
		$this->assertIsArray( $r );
		$share = jlife_challenges_share( $starter, (int) $r['entry_id'], $group );
		$this->assertIsInt( $share );
		$this->assertSame( 'scheduled', jlife_challenges_find_share( $share )['status'] );
		return array(
			'group' => $group,
			'entry' => (int) $r['entry_id'],
			'share' => $share,
		);
	}

	/**
	 * Post a reply as a fixture user, with the current incarnation and a fresh key.
	 *
	 * @param string      $who         Fixture user.
	 * @param int         $share       Share ID.
	 * @param string      $body        Text.
	 * @param string|null $key         Form key (default: a new one).
	 * @param int|null    $incarnation Incarnation shown to the writer (default: the current one).
	 * @return int|WP_Error
	 */
	private function reply( $who, $share, $body = 'Amen', $key = null, $incarnation = null ) {
		if ( null === $incarnation ) {
			$row         = jlife_challenges_find_share( $share );
			$incarnation = $row ? (int) $row['incarnation'] : 1;
		}
		return jlife_challenges_post_reply( $this->u[ $who ], $share, $incarnation, $body, $key ?? jlife_challenges_new_reply_key() );
	}

	/**
	 * Replies under one post as a fixture user would be given them.
	 *
	 * @param string $who   Viewer.
	 * @param int    $share Share ID.
	 * @return array[]
	 */
	private function seen( $who, $share ) {
		return jlife_challenges_share_replies( $this->u[ $who ], array( $share ) )[ $share ];
	}

	/**
	 * Stored reply rows.
	 *
	 * @param int $share Share ID (0 = all).
	 * @param int $user  User ID (0 = all).
	 * @return int
	 */
	private function rows( $share = 0, $user = 0 ) {
		global $wpdb;
		$where  = '1=1';
		$where .= $share ? $wpdb->prepare( ' AND share_id = %d', $share ) : '';
		$where .= $user ? $wpdb->prepare( ' AND user_id = %d', $user ) : '';
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'share_replies' ) . " WHERE {$where}" );
	}

	/**
	 * Reply rows that still hold a reply (not a tombstone).
	 *
	 * @param int $share Share ID (0 = all).
	 * @param int $user  User ID (0 = all).
	 * @return int
	 */
	private function live( $share = 0, $user = 0 ) {
		global $wpdb;
		$where  = "status <> 'deleted'";
		$where .= $share ? $wpdb->prepare( ' AND share_id = %d', $share ) : '';
		$where .= $user ? $wpdb->prepare( ' AND user_id = %d', $user ) : '';
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'share_replies' ) . " WHERE {$where}" );
	}

	/**
	 * Assert a row is a tombstone: kept, with no text.
	 *
	 * @param int $id Reply ID.
	 */
	private function assert_tombstone( $id ) {
		$row = $this->reply_row( $id );
		$this->assertNotNull( $row, 'the row stays' );
		$this->assertSame( 'deleted', $row['status'] );
		$this->assertSame( '', $row['body'], 'the text is gone' );
		$this->assertSame( '', $row['hidden_reason'] );
	}

	/**
	 * One stored reply.
	 *
	 * @param int $id Reply ID.
	 * @return array|null
	 */
	private function reply_row( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'share_replies' ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/**
	 * Move a reply's creation time into the past, on the plugin clock.
	 *
	 * @param int $id      Reply ID.
	 * @param int $seconds How long ago.
	 */
	private function backdate( $id, $seconds ) {
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'share_replies' ), array( 'created' => jlife_challenges_now()->modify( "-{$seconds} seconds" )->format( 'Y-m-d H:i:s' ) ), array( 'id' => $id ) );
	}

	/**
	 * Change columns of a share row directly (test fixture).
	 *
	 * @param int   $share Share ID.
	 * @param array $data  Columns.
	 */
	private function set_share( $share, array $data ) {
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'group_shares' ), $data, array( 'id' => $share ) );
	}

	/**
	 * Submit new text for a's entry and share it again with Group One.
	 *
	 * @param array  $post Result of post().
	 * @param string $tag  Text marker.
	 */
	private function reshare( $post, $tag ) {
		$this->assertIsArray( jlife_challenges_submit( $this->u['a'], $this->campaign, null, $this->soap( $tag ) ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
	}

	/**
	 * One post of a group view.
	 *
	 * @param string   $who   Viewer.
	 * @param int      $share Share ID.
	 * @param int|null $group Group ID (default Group One).
	 * @return array
	 */
	private function view_post( $who, $share, $group = null ) {
		$view = jlife_challenges_group_view( $this->u[ $who ], $group ?? $this->g['g1'] );
		$this->assertSame( 'ok', $view['state'] );
		foreach ( $view['posts'] as $p ) {
			if ( (int) $p['id'] === (int) $share ) {
				return $p;
			}
		}
		$this->fail( 'the post is not in the feed' );
	}

	/**
	 * Assert the one uniform refusal.
	 *
	 * @param mixed  $r   Result.
	 * @param string $msg Message.
	 */
	private function assert_denied( $r, $msg = '' ) {
		$this->assertWPError( $r, $msg );
		$this->assertSame( 'jlife_denied', $r->get_error_code(), $msg );
		$this->assertSame( jlife_challenges_denied()->get_error_message(), $r->get_error_message(), $msg );
	}

	/**
	 * Assert a specific error code.
	 *
	 * @param string $code Expected code.
	 * @param mixed  $r    Result.
	 * @param string $msg  Message.
	 */
	private function assert_code( $code, $r, $msg = '' ) {
		$this->assertWPError( $r, $msg );
		$this->assertSame( $code, $r->get_error_code(), $msg );
	}

	/**
	 * Audit rows for one action.
	 *
	 * @param string $action Action.
	 * @return array[]
	 */
	private function audits( $action ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ) . ' WHERE action = %s ORDER BY id', $action ), ARRAY_A );
	}

	/**
	 * Off by default: no write, empty lists, and the feed carries nothing about replies.
	 */
	public function test_off_by_default() {
		$post = $this->post();
		$this->assertFalse( jlife_challenges_replies_enabled() );
		$this->assert_denied( $this->reply( 'b', $post['share'] ) );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( array( $post['share'] => array() ), jlife_challenges_share_replies( $this->u['b'], array( $post['share'] ) ) );

		$p = $this->view_post( 'b', $post['share'] );
		$this->assertArrayNotHasKey( 'replies', $p );
		$this->assertSame( '', jlife_challenges_replies_html( $p ) );
		$this->assertStringNotContainsString( 'jl-repl', jlife_challenges_group_post_html( $p ) );
	}

	/**
	 * Switching off hides replies without deleting; switching on shows them again.
	 */
	public function test_switching_off_hides_without_deleting() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertIsInt( $this->reply( 'b', $share ) );

		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '0' );
		$this->assertSame( array(), $this->seen( 'b', $share ) );
		$this->assertArrayNotHasKey( 'replies', $this->view_post( 'b', $share ) );
		$this->assert_denied( $this->reply( 'b', $share ) );
		$this->assertSame( 1, $this->rows( $share ) );

		$this->enable();
		$this->assertCount( 1, $this->seen( 'b', $share ) );
	}

	/**
	 * Only an organizer can switch it, and each switch is audited.
	 */
	public function test_only_an_organizer_switches_it_and_it_is_audited() {
		foreach ( array( 'a', 'outsider' ) as $who ) {
			$this->assert_denied( jlife_challenges_set_replies_enabled( $this->u[ $who ], true ), $who );
		}
		$this->assert_denied( jlife_challenges_set_replies_enabled( 0, true ) );
		$this->assertFalse( jlife_challenges_replies_enabled() );
		$this->assertCount( 0, $this->audits( 'replies_toggled' ) );

		$this->assertTrue( jlife_challenges_set_replies_enabled( $this->u['organizer'], true ) );
		$this->assertTrue( jlife_challenges_replies_enabled() );
		$audit = $this->audits( 'replies_toggled' );
		$this->assertCount( 1, $audit );
		$this->assertSame( $this->u['organizer'], (int) $audit[0]['actor_user_id'] );
		$this->assertSame( array( false, true ), json_decode( $audit[0]['detail'], true )['enabled'] );

		$this->assertTrue( jlife_challenges_set_replies_enabled( $this->u['organizer'], false ) );
		$this->assertFalse( jlife_challenges_replies_enabled() );
		$this->assertCount( 2, $this->audits( 'replies_toggled' ) );
	}

	/**
	 * The J-Life → Groups form: organizers with a valid nonce only.
	 */
	public function test_groups_admin_switch() {
		$fields = array(
			'op'       => 'replies',
			'group_id' => 0,
			'replies'  => true,
		);
		wp_set_current_user( $this->u['a'] );
		$fields['nonce'] = wp_create_nonce( jlife_challenges_groups_admin_nonce_action( 'replies', 0 ) );
		$this->assertSame( 'forbidden', jlife_challenges_groups_admin_apply( 'POST', $fields )['code'] );

		wp_set_current_user( $this->u['organizer'] );
		$this->assertSame( 'bad_nonce', jlife_challenges_groups_admin_apply( 'POST', array( 'nonce' => 'wrong' ) + $fields )['code'] );
		$fields['nonce'] = wp_create_nonce( jlife_challenges_groups_admin_nonce_action( 'replies', 0 ) );
		$this->assertSame( 'bad_method', jlife_challenges_groups_admin_apply( 'GET', $fields )['code'] );
		$this->assertFalse( jlife_challenges_replies_enabled() );

		$this->assertSame( 'replies_on', jlife_challenges_groups_admin_apply( 'POST', $fields )['code'] );
		$this->assertTrue( jlife_challenges_replies_enabled() );
		$this->assertFalse( jlife_challenges_encourage_enabled(), 'its own switch' );
		$fields['replies'] = false;
		$this->assertSame( 'replies_off', jlife_challenges_groups_admin_apply( 'POST', $fields )['code'] );
		$this->assertFalse( jlife_challenges_replies_enabled() );
		$this->assertCount( 2, $this->audits( 'replies_toggled' ) );
	}

	/**
	 * Two members reply; the group, the author included, reads them oldest first.
	 */
	public function test_members_reply_and_read_oldest_first() {
		$this->enable();
		$share = $this->post()['share'];
		$this->add_member( 'dee', $this->g['g1'] );
		$one = $this->reply( 'b', $share, 'First thought' );
		$two = $this->reply( 'dee', $share, 'Second thought' );
		$this->assertIsInt( $one );
		$this->assertIsInt( $two );

		$seen = $this->seen( 'a', $share );
		$this->assertSame( array( $one, $two ), array_column( $seen, 'id' ) );
		$this->assertSame( array( 'Bname', 'Deename' ), array_column( $seen, 'author' ), 'first names only' );
		$this->assertSame( array( 'First thought', 'Second thought' ), array_column( $seen, 'body' ) );
		$this->assertSame( array( false, false ), array_column( $seen, 'mine' ) );
		$this->assertSame( array( true, false ), array_column( $this->seen( 'b', $share ), 'mine' ) );

		$p = $this->view_post( 'a', $share );
		$this->assertTrue( $p['replies']['can'], 'the author may answer under their own post' );
		$this->assertSame( array( $one, $two ), array_column( $p['replies']['items'], 'id' ) );

		$this->backdate( $two, 600 );
		$this->assertSame( array( $two, $one ), array_column( $this->seen( 'a', $share ), 'id' ), 'ordered by time, not by ID' );
	}

	/**
	 * Anyone who is not a current member of that group, and every guessed ID, gets the same refusal.
	 */
	public function test_who_cannot_reply() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assert_denied( $this->reply( 'c', $share ), 'another group' );
		$this->assert_denied( $this->reply( 'outsider', $share ), 'not enrolled' );
		$this->assert_denied( $this->reply( 'organizer', $share ), 'organizer, not a member' );
		$this->assert_denied( jlife_challenges_post_reply( 0, $share, 1, 'x', jlife_challenges_new_reply_key() ), 'signed out' );
		$this->assert_denied( $this->reply( 'b', 999999 ), 'unknown share' );
		$this->assert_denied( $this->reply( 'c', 999999 ), 'unknown share, other group' );

		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assert_denied( $this->reply( 'b', $share ), 'former member' );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * A disabled group takes no replies.
	 */
	public function test_disabled_group_denies() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertTrue( jlife_challenges_disable_group( $this->u['organizer'], $this->g['g1'] ) );
		$this->assert_denied( $this->reply( 'b', $share ) );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * A scheduled post takes nothing until released; withdrawing it clears any reply rows.
	 */
	public function test_scheduled_post() {
		$this->enable();
		$post = $this->scheduled_post();
		$this->assert_denied( $this->reply( 'mia', $post['share'] ) );
		$this->assertSame( 0, $this->rows() );

		global $wpdb;
		$wpdb->insert(
			jlife_challenges_table( 'share_replies' ),
			array(
				'share_id'    => $post['share'],
				'incarnation' => 1,
				'user_id'     => $this->u['mia'],
				'group_id'    => $post['group'],
				'campaign_id' => $this->campaign,
				'body'        => 'left behind',
				'client_key'  => jlife_challenges_new_reply_key(),
				'created'     => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->assertSame( array(), $this->seen( 'mia', $post['share'] ), 'never shown on a scheduled post' );
		$this->assertTrue( jlife_challenges_withdraw_share_row( $post['share'] ) );
		$this->assertSame( 0, $this->rows( $post['share'] ) );
		$this->assert_denied( $this->reply( 'mia', $post['share'] ), 'withdrawn' );
	}

	/**
	 * Once its day opens and it is released, a scheduled post takes replies.
	 */
	public function test_released_post_takes_replies() {
		$this->enable();
		$post = $this->scheduled_post();
		$this->set_now( '2026-12-21 09:00:00' ); // Day 2 is open in Pacific time.
		$this->assertCount( 1, jlife_challenges_group_feed( $this->u['mia'], $post['group'] ), 'released on read' );
		$this->assertIsInt( $this->reply( 'mia', $post['share'] ) );
	}

	/**
	 * A hidden post takes no reply and shows none; if it is shown again, so are they.
	 */
	public function test_hidden_post() {
		$this->enable();
		$share = $this->post()['share'];
		$id    = $this->reply( 'b', $share );
		$this->assertIsInt( $id );
		$this->assertTrue( jlife_challenges_hide_share( $this->u['organizer'], $share, 'Reported' ) );

		$this->assert_denied( $this->reply( 'b', $share ) );
		$this->assertSame( array(), $this->seen( 'b', $share ) );
		$this->assertSame( 1, $this->rows( $share ), 'kept while hidden' );

		$this->set_share( $share, array( 'status' => 'shared' ) );
		$this->assertSame( array( $id ), array_column( $this->seen( 'b', $share ), 'id' ) );
	}

	/**
	 * A removed post takes nothing, and its replies go with it.
	 */
	public function test_removed_post() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertIsInt( $this->reply( 'b', $share ) );
		$gone = $this->reply( 'b', $share );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $gone ) );
		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $share ) );
		$this->assertSame( 0, $this->rows( $share ), 'deleted with the post, tombstones too' );
		$this->assert_denied( $this->reply( 'b', $share ) );
		$this->assertSame( 0, $this->rows( $share ) );
	}

	/**
	 * The same entry posted to two groups keeps two separate conversations.
	 */
	public function test_groups_never_mix() {
		$this->enable();
		$post = $this->post();
		$this->set_now( '2026-12-01 18:00:00' );
		$this->assertIsInt( jlife_challenges_enroll( $this->u['organizer'], $this->u['a'], $this->g['g2'] ) );
		$this->set_now( '2026-12-20 18:00:00' );
		$two = jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g2'] );
		$this->assertIsInt( $two );
		$this->assertNotSame( $post['share'], $two );

		$this->assertIsInt( $this->reply( 'b', $post['share'], 'from group one' ) );
		$this->assertIsInt( $this->reply( 'c', $two, 'from group two' ) );
		$this->assert_denied( $this->reply( 'b', $two ) );
		$this->assert_denied( $this->reply( 'c', $post['share'] ) );

		$this->assertSame( array( 'from group one' ), array_column( $this->view_post( 'a', $post['share'] )['replies']['items'], 'body' ) );
		$this->assertSame( array( 'from group two' ), array_column( $this->view_post( 'a', $two, $this->g['g2'] )['replies']['items'], 'body' ) );
		$this->assertStringNotContainsString( 'from group two', jlife_challenges_group_post_html( $this->view_post( 'b', $post['share'] ) ) );

		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		$this->assertSame( 1, $this->rows( $two ), 'removing one post leaves the other alone' );
	}

	/**
	 * One form posts one reply, however often it is sent.
	 */
	public function test_form_key_makes_posting_idempotent() {
		$this->enable();
		$first = $this->post()['share'];
		$this->add_member( 'dee', $this->g['g1'] );
		$second = $this->post( 'dee' )['share'];
		$key    = jlife_challenges_new_reply_key();

		$id = $this->reply( 'b', $first, 'Once', $key );
		$this->assertIsInt( $id );
		$this->assertSame( $id, $this->reply( 'b', $first, 'Once', $key ) );
		$this->assertSame( $id, $this->reply( 'b', $first, 'Changed text, same form', strtoupper( $key ) ) );
		$this->assertSame( 1, $this->rows() );
		$this->assertSame( 'Once', $this->reply_row( $id )['body'] );

		$this->assert_denied( $this->reply( 'b', $second, 'Elsewhere', $key ), 'a key belongs to one post' );
		$this->assertSame( 1, $this->rows() );
		$this->assertIsInt( $this->reply( 'a', $first, 'Same key, another person', $key ) );
		$this->assertSame( 2, $this->rows() );
	}

	/**
	 * A malformed key posts nothing.
	 */
	public function test_malformed_key_is_denied() {
		$this->enable();
		$share = $this->post()['share'];
		foreach ( array( '', 'abc', str_repeat( 'a', 31 ), str_repeat( 'a', 33 ), str_repeat( 'g', 32 ), str_repeat( 'a', 32 ) . "\n", null, array( str_repeat( 'a', 32 ) ), 12345 ) as $i => $key ) {
			$this->assert_denied( jlife_challenges_post_reply( $this->u['b'], $share, 1, 'x', $key ), "key {$i}" );
		}
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * Empty and over-long replies are refused; 500 multibyte characters fit.
	 */
	public function test_length_rules() {
		$this->enable();
		$share = $this->post()['share'];
		foreach ( array( '', '   ', " \r\n\t \n ", null ) as $body ) {
			$this->assert_code( 'jlife_reply_empty', $this->reply( 'b', $share, $body ) );
		}
		$this->assert_code( 'jlife_reply_too_long', $this->reply( 'b', $share, str_repeat( 'a', 501 ) ) );
		$this->assert_code( 'jlife_reply_too_long', $this->reply( 'b', $share, str_repeat( 'ữ', 501 ) ) );
		$this->assertSame( 0, $this->rows() );

		$vietnamese = str_repeat( 'ữ', 500 );
		$id         = $this->reply( 'b', $share, $vietnamese );
		$this->assertIsInt( $id );
		$this->assertSame( $vietnamese, $this->reply_row( $id )['body'] );

		$id = $this->reply( 'b', $share, str_repeat( 'a', 250 ) . "\r\n" . str_repeat( 'b', 249 ) );
		$this->assertIsInt( $id, 'a CRLF line break counts as one character' );
		$this->assertSame( str_repeat( 'a', 250 ) . "\n" . str_repeat( 'b', 249 ), $this->reply_row( $id )['body'] );
	}

	/**
	 * What the form lets someone type (500 characters) is accepted when it has a "<" in it.
	 */
	public function test_a_less_than_sign_counts_as_one_character() {
		$this->enable();
		$share = $this->post()['share'];
		$id    = $this->reply( 'b', $share, '<3 ' . str_repeat( 'a', 497 ) );
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_code() : '' );
		$this->assert_code( 'jlife_reply_too_long', $this->reply( 'b', $share, '<3 ' . str_repeat( 'a', 498 ) ) );
	}

	/**
	 * Markup is never stored as markup.
	 */
	public function test_markup_is_not_stored() {
		$this->enable();
		$share = $this->post()['share'];
		$id    = $this->reply( 'b', $share, 'Hello <script>alert(1)</script><b>there</b>' );
		$this->assertIsInt( $id );
		$body = $this->reply_row( $id )['body'];
		$this->assertStringNotContainsString( '<script', $body );
		$this->assertStringNotContainsString( '<b>', $body );
		$this->assertStringContainsString( 'Hello', $body );
	}

	/**
	 * Twenty replies an hour per person; older ones do not count.
	 */
	public function test_rate_limit() {
		$this->enable();
		$share = $this->post()['share'];
		$key   = jlife_challenges_new_reply_key();
		$first = $this->reply( 'b', $share, 'reply 1', $key );
		$this->assertIsInt( $first );
		for ( $i = 2; $i <= JLIFE_CHALLENGES_REPLY_RATE_PER_HOUR; $i++ ) {
			$this->assertIsInt( $this->reply( 'b', $share, "reply {$i}" ) );
		}
		$this->assertSame( 20, $this->rows( 0, $this->u['b'] ) );
		$this->assert_code( 'jlife_reply_rate', $this->reply( 'b', $share, 'one too many' ) );
		$this->assertSame( $first, $this->reply( 'b', $share, 'reply 1', $key ), 'a resent form is not a new reply' );
		$this->assertIsInt( $this->reply( 'a', $share ), 'the limit is per person' );
		$this->assertSame( 20, $this->rows( 0, $this->u['b'] ) );

		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $first ) );
		$this->assert_code( 'jlife_reply_rate', $this->reply( 'b', $share, 'deleting frees no slot' ) );
		$this->assertSame( $first, $this->reply( 'b', $share, 'reply 1', $key ), 'the deleted reply\'s form posts nothing' );
		$this->assertSame( 19, $this->live( 0, $this->u['b'] ) );

		$this->backdate( $first, HOUR_IN_SECONDS + 60 );
		$this->assertIsInt( $this->reply( 'b', $share, 'room again' ) );
		$this->assert_code( 'jlife_reply_rate', $this->reply( 'b', $share, 'full again' ) );
	}

	/**
	 * The hour is measured, and replies are stamped, on the plugin clock.
	 */
	public function test_rate_window_follows_the_plugin_clock() {
		$this->enable();
		$share = $this->post()['share'];
		for ( $i = 1; $i <= JLIFE_CHALLENGES_REPLY_RATE_PER_HOUR; $i++ ) {
			$id = $this->reply( 'b', $share, "reply {$i}" );
			$this->assertIsInt( $id );
		}
		$this->assertSame( '2026-12-20 18:00:00', $this->reply_row( $id )['created'] );

		$this->set_now( '2026-12-20 18:59:59' );
		$this->assert_code( 'jlife_reply_rate', $this->reply( 'b', $share ) );
		$this->set_now( '2026-12-20 19:00:01' );
		$this->assertIsInt( $this->reply( 'b', $share ) );
	}

	/**
	 * A re-share removes anything still attached to an earlier posting.
	 */
	public function test_reshare_clears_rows_left_from_an_earlier_posting() {
		global $wpdb;
		$this->enable();
		update_option( JLIFE_CHALLENGES_ENCOURAGE_OPTION, '1' );
		$post = $this->post();
		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$current = $this->reply( 'b', $post['share'] );
		$this->assertIsInt( $current );
		$this->assertTrue( jlife_challenges_set_encouragement( $this->u['b'], $post['share'], 2, true ) );

		// What a reply and a tap that raced the removal would have left behind.
		$left = array(
			'share_id'    => $post['share'],
			'incarnation' => 1,
			'user_id'     => $this->u['a'],
			'group_id'    => $this->g['g1'],
			'campaign_id' => $this->campaign,
			'created'     => '2026-12-20 17:00:00',
		);
		$wpdb->insert(
			jlife_challenges_table( 'share_replies' ),
			$left + array(
				'body'       => 'raced',
				'client_key' => jlife_challenges_new_reply_key(),
			)
		);
		$wpdb->insert( jlife_challenges_table( 'share_encouragements' ), $left );
		$cheers = $wpdb->prepare( 'SELECT incarnation FROM ' . jlife_challenges_table( 'share_encouragements' ) . ' WHERE share_id = %d', $post['share'] );
		$this->assertSame( 2, $this->rows( $post['share'] ) );
		$this->assertCount( 2, $wpdb->get_col( $cheers ) );

		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertSame( 1, $this->rows( $post['share'] ) );
		$this->assertNotNull( $this->reply_row( $current ), 'the current posting keeps its reply' );
		$this->assertSame( array( '2' ), $wpdb->get_col( $cheers ) );
	}

	/**
	 * Share IDs are reused: a re-share starts fresh, and a reply typed for the
	 * earlier posting never lands under the new one.
	 */
	public function test_reshare_starts_fresh_and_refuses_a_stale_reply() {
		$this->enable();
		$post = $this->post();
		$this->assertIsInt( $this->reply( 'b', $post['share'] ) );
		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		$this->assertSame( 0, $this->rows( $post['share'] ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertSame( 2, (int) jlife_challenges_find_share( $post['share'] )['incarnation'] );
		$this->assertSame( array(), $this->seen( 'b', $post['share'] ) );

		$this->assert_code( 'jlife_reply_stale', $this->reply( 'b', $post['share'], 'typed before', null, 1 ) );
		$this->assertSame( 0, $this->rows( $post['share'] ) );

		$id = $this->reply( 'b', $post['share'] );
		$this->assertIsInt( $id );
		$this->assertSame( 2, (int) $this->reply_row( $id )['incarnation'] );

		$this->assertSame( 0, jlife_challenges_delete_share_replies( $post['share'], 1 ), 'a late cleanup spares the new posting' );
		$this->assertSame( 1, $this->rows( $post['share'] ) );
		$this->set_share( $post['share'], array( 'incarnation' => 3 ) );
		$this->assertSame( array(), $this->seen( 'b', $post['share'] ), 'an earlier posting\'s rows are never shown' );
		$this->assertSame( 1, jlife_challenges_delete_share_replies( $post['share'], 2 ) );
	}

	/**
	 * The first share is not an edit, and neither is posting the same text again.
	 */
	public function test_edited_only_when_the_content_changes() {
		$this->enable();
		$post = $this->post();
		$row  = jlife_challenges_find_share( $post['share'] );
		$this->assertNull( $row['edited'] );
		$this->assertSame( 40, strlen( $row['content_hash'] ) );
		$this->assertSame( '', $this->view_post( 'b', $post['share'] )['edited'] );
		$reply = $this->reply( 'b', $post['share'] );

		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertNull( jlife_challenges_find_share( $post['share'] )['edited'], 'unchanged' );

		$this->assertIsArray( jlife_challenges_submit( $this->u['a'], $this->campaign, null, $this->soap( 'changed' ) ) );
		$this->assertNull( jlife_challenges_find_share( $post['share'] )['edited'], 'the private entry alone changes nothing' );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertNotEmpty( jlife_challenges_find_share( $post['share'] )['edited'] );
		$this->assertNotSame( '', $this->view_post( 'b', $post['share'] )['edited'] );
		$this->assertSame( array( $reply ), array_column( $this->seen( 'b', $post['share'] ), 'id' ), 'replies stay' );

		$this->set_share( $post['share'], array( 'edited' => '2026-01-02 03:04:05' ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$this->assertSame( '2026-01-02 03:04:05', jlife_challenges_find_share( $post['share'] )['edited'], 'the time of the real change is kept' );
	}

	/**
	 * A post made before content hashes existed is not marked edited unless its text changes.
	 */
	public function test_edited_on_rows_without_a_hash() {
		$this->enable();
		$post = $this->post();
		$this->set_share( $post['share'], array( 'content_hash' => '' ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['a'], $post['entry'], $this->g['g1'] ) );
		$row = jlife_challenges_find_share( $post['share'] );
		$this->assertNull( $row['edited'] );
		$this->assertSame( 40, strlen( $row['content_hash'] ) );

		$this->set_share( $post['share'], array( 'content_hash' => '' ) );
		$this->reshare( $post, 'legacy-changed' );
		$this->assertNotEmpty( jlife_challenges_find_share( $post['share'] )['edited'] );
	}

	/**
	 * Removing and sharing again is a new posting, not an edit.
	 */
	public function test_edited_resets_on_a_new_posting() {
		$this->enable();
		$post = $this->post();
		$this->reshare( $post, 'v2' );
		$this->assertNotEmpty( jlife_challenges_find_share( $post['share'] )['edited'] );
		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		$this->reshare( $post, 'v3' );
		$this->assertNull( jlife_challenges_find_share( $post['share'] )['edited'] );
	}

	/**
	 * Changing a scheduled post before anyone has seen it is not an edit.
	 */
	public function test_editing_before_release_is_not_an_edit() {
		$this->enable();
		$post = $this->scheduled_post();
		$this->assertIsArray( jlife_challenges_submit( $this->u['starter'], $this->campaign, 'd002', $this->soap( 'second draft' ) ) );
		$this->assertSame( $post['share'], jlife_challenges_share( $this->u['starter'], $post['entry'], $post['group'] ) );
		$row = jlife_challenges_find_share( $post['share'] );
		$this->assertSame( 'scheduled', $row['status'] );
		$this->assertStringContainsString( '(second draft)', $row['body'] );
		$this->assertNull( $row['edited'] );

		$this->set_now( '2026-12-21 09:00:00' );
		$this->assertSame( '', $this->view_post( 'mia', $post['share'], $post['group'] )['edited'] );
	}

	/**
	 * Only the author deletes a reply; the audit names no text.
	 */
	public function test_delete_reply() {
		$this->enable();
		$share = $this->post()['share'];
		$id    = $this->reply( 'b', $share, self::SECRET );
		$other = $this->reply( 'b', $share, 'stays' );

		foreach ( array( 'a', 'c', 'outsider', 'organizer' ) as $who ) {
			$this->assert_denied( jlife_challenges_delete_reply( $this->u[ $who ], $id ), $who );
		}
		$this->assert_denied( jlife_challenges_delete_reply( 0, $id ) );
		$this->assert_denied( jlife_challenges_delete_reply( $this->u['b'], 999999 ) );
		$this->assertSame( 2, $this->rows() );
		$this->assertCount( 0, $this->audits( 'reply_deleted' ) );

		$key = $this->reply_row( $id )['client_key'];
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $id ) );
		$this->assert_tombstone( $id );
		$this->assertSame( array( $other ), array_column( $this->seen( 'a', $share ), 'id' ) );
		$this->assertSame( array( $other ), array_column( $this->view_post( 'b', $share )['replies']['items'], 'id' ) );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $id ), 'deleting twice is fine' );
		$this->assert_denied( jlife_challenges_delete_reply( $this->u['a'], $id ), 'still only the author' );

		$this->assertSame( $id, $this->reply( 'b', $share, self::SECRET, $key ), 'a replayed form returns the tombstone' );
		$this->assert_tombstone( $id );
		$this->assertSame( 2, $this->rows(), 'and posts nothing' );
		$this->assertSame( array( $other ), array_column( $this->seen( 'a', $share ), 'id' ) );

		$audit = $this->audits( 'reply_deleted' );
		$this->assertCount( 1, $audit );
		$this->assertSame( $this->u['b'], (int) $audit[0]['actor_user_id'] );
		$this->assertSame( $id, (int) $audit[0]['object_id'] );
		$this->assertStringNotContainsString( self::SECRET, implode( '|', $audit[0] ) );
	}

	/**
	 * Deleting one's own reply works after leaving the group and after the campaign closes.
	 */
	public function test_delete_after_leaving_and_after_close() {
		$this->enable();
		$share = $this->post()['share'];
		$one   = $this->reply( 'b', $share );
		$two   = $this->reply( 'a', $share );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $one ) );
		$this->assertIsArray( jlife_challenges_close_campaign( $this->u['organizer'], $this->campaign ) );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['a'], $two ) );
		$this->assertSame( 0, $this->live() );
		$this->assert_tombstone( $one );
		$this->assert_tombstone( $two );
	}

	/**
	 * After leaving, a person sees only group names and can delete their own replies there.
	 */
	public function test_former_member_withdraws() {
		$this->enable();
		$first = $this->post()['share'];
		$this->add_member( 'dee', $this->g['g1'] );
		$second = $this->post( 'dee' )['share'];
		$this->assertIsInt( $this->reply( 'b', $first, self::SECRET ) );
		$this->assertIsInt( $this->reply( 'b', $second ) );
		$this->assertIsInt( $this->reply( 'dee', $first ) );

		$this->assertSame( array(), jlife_challenges_left_group_replies( $this->u['b'], $this->campaign ), 'still a member' );
		$this->assert_denied( jlife_challenges_withdraw_left_group_replies( $this->u['b'], $this->campaign, $this->g['g1'] ), 'still a member' );
		$this->assertSame( 3, $this->rows() );

		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assertSame(
			array(
				array(
					'group_id'   => (int) $this->g['g1'],
					'group_name' => 'Group One',
				),
			),
			jlife_challenges_left_group_replies( $this->u['b'], $this->campaign )
		);
		$html = jlife_challenges_left_reply_section( $this->u['b'] );
		$this->assertStringContainsString( 'Group One', $html );
		$this->assertStringContainsString( 'name="jl_unreply_group"', $html );
		foreach ( array( 'Aname', 'Deename', 'John 1:14', self::SECRET ) as $private ) {
			$this->assertStringNotContainsString( $private, $html );
		}

		$this->assert_denied( jlife_challenges_withdraw_left_group_replies( $this->u['b'], $this->campaign, $this->g['g2'] ), 'never had any there' );
		$this->assert_denied( jlife_challenges_withdraw_left_group_replies( $this->u['c'], $this->campaign, $this->g['g1'] ), 'never in it' );
		$this->assertSame( 3, $this->rows() );

		$this->assertSame( 2, jlife_challenges_withdraw_left_group_replies( $this->u['b'], $this->campaign, $this->g['g1'] ) );
		global $wpdb;
		$this->assertSame( 0, $this->live( 0, $this->u['b'] ) );
		$this->assertSame( '2', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . jlife_challenges_table( 'share_replies' ) . " WHERE user_id = %d AND status = 'deleted' AND body = ''", $this->u['b'] ) ), 'two tombstones without text' );
		$this->assertSame( 1, $this->live( 0, $this->u['dee'] ), 'others keep theirs' );
		$this->assertSame( array(), jlife_challenges_left_group_replies( $this->u['b'], $this->campaign ) );
		$this->assertSame( '', jlife_challenges_left_reply_section( $this->u['b'] ) );
		$this->assert_denied( jlife_challenges_withdraw_left_group_replies( $this->u['b'], $this->campaign, $this->g['g1'] ), 'nothing left' );

		$audit = $this->audits( 'replies_withdrawn' );
		$this->assertCount( 1, $audit );
		$this->assertSame( 2, json_decode( $audit[0]['detail'], true )['count'] );
		$this->assertStringNotContainsString( self::SECRET, implode( '|', $audit[0] ) );
	}

	/**
	 * A deleted reply does not put its group on the former member's list.
	 */
	public function test_left_group_list_ignores_deleted_replies() {
		$this->enable();
		$share = $this->post()['share'];
		$id    = $this->reply( 'b', $share );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $id ) );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assertSame( array(), jlife_challenges_left_group_replies( $this->u['b'], $this->campaign ) );
		$this->assertSame( '', jlife_challenges_left_reply_section( $this->u['b'] ) );
		$this->assert_denied( jlife_challenges_withdraw_left_group_replies( $this->u['b'], $this->campaign, $this->g['g1'] ) );
	}

	/**
	 * A closed campaign takes no replies; outsiders learn nothing; what was there stays readable.
	 */
	public function test_closed_campaign() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertIsInt( $this->reply( 'b', $share ) );
		$this->assertIsArray( jlife_challenges_close_campaign( $this->u['organizer'], $this->campaign ) );

		$this->assert_code( 'jlife_campaign_closed', $this->reply( 'b', $share ) );
		$this->assert_denied( $this->reply( 'outsider', $share ) );
		$this->assert_denied( $this->reply( 'c', $share ) );
		$this->assertSame( 1, $this->rows() );

		$p = $this->view_post( 'b', $share );
		$this->assertCount( 1, $p['replies']['items'] );
		$this->assertFalse( $p['replies']['can'] );
		$this->assertStringNotContainsString( '<textarea', jlife_challenges_replies_html( $p ) );
	}

	/**
	 * Former members can still delete their replies after the campaign closes.
	 */
	public function test_former_member_can_withdraw_after_close() {
		$this->enable();
		$share = $this->post()['share'];
		$this->assertIsInt( $this->reply( 'b', $share ) );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assertIsArray( jlife_challenges_close_campaign( $this->u['organizer'], $this->campaign ) );
		$this->assertSame( 1, jlife_challenges_withdraw_left_group_replies( $this->u['b'], $this->campaign, $this->g['g1'] ) );
		$this->assertSame( 0, $this->live() );
	}

	/**
	 * Deleting an account removes their replies and everyone's replies under their posts.
	 */
	public function test_account_deletion_removes_written_and_received() {
		$this->enable();
		$a_post = $this->post()['share'];
		$this->add_member( 'dee', $this->g['g1'] );
		$d_post = $this->post( 'dee' )['share'];
		$this->assertIsInt( $this->reply( 'b', $a_post ) );
		$this->assertIsInt( $this->reply( 'dee', $a_post ) );
		$this->assertIsInt( $this->reply( 'a', $d_post ) );
		$this->assertIsInt( $this->reply( 'b', $d_post ) );
		$mine = $this->reply( 'a', $d_post );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['a'], $mine ) );
		$under = $this->reply( 'b', $a_post );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $under ) );

		jlife_challenges_purge_user_data( $this->u['a'] );

		$this->assertSame( 0, $this->rows( $a_post ), 'everyone\'s under their post' );
		$this->assertSame( 0, $this->rows( 0, $this->u['a'] ), 'theirs under other posts' );
		$this->assertSame( 1, $this->rows( $d_post ), 'unrelated rows stay' );
		$this->assertSame( 1, $this->rows() );
	}

	/**
	 * Removing the test campaign clears its replies and no others.
	 */
	public function test_test_campaign_removal_clears_replies() {
		$this->enable();
		$real = $this->post()['share'];
		$this->assertIsInt( $this->reply( 'b', $real ) );

		$this->set_now( '2026-11-05 20:00:00' );
		$r = jlife_challenges_create_test_campaign( $this->u['organizer'] );
		$this->assertIsArray( $r );
		$writer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$other  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertIsInt( jlife_challenges_join_with_code( $writer, $r['invite_code'], 'adult' ) );
		$this->assertIsInt( jlife_challenges_join_with_code( $other, $r['invite_code'], 'adult' ) );
		$entry = jlife_challenges_submit( $writer, $r['campaign_id'], null, $this->soap( 'test' ) );
		$this->assertIsArray( $entry );
		$share = jlife_challenges_share( $writer, (int) $entry['entry_id'], $r['group_id'] );
		$this->assertIsInt( $share );
		$this->assertIsInt( jlife_challenges_post_reply( $other, $share, 1, 'test reply', jlife_challenges_new_reply_key() ) );
		$gone = jlife_challenges_post_reply( $other, $share, 1, 'deleted test reply', jlife_challenges_new_reply_key() );
		$this->assertTrue( jlife_challenges_delete_reply( $other, $gone ) );
		$this->assertSame( 3, $this->rows() );

		$this->assertIsArray( jlife_challenges_remove_test_campaigns( $this->u['organizer'] ) );
		$this->assertSame( 0, $this->rows( $share ) );
		$this->assertSame( 1, $this->rows( $real ) );
		$this->assertSame( 1, $this->rows() );
	}

	/**
	 * Where guardian consent is required (D19), a minor waits for it.
	 */
	public function test_minor_waits_for_guardian_consent_when_required() {
		$this->enable();
		update_option( 'jlife_challenges_require_guardian_consent', '1' );
		$share = $this->post()['share'];
		$teen  = $this->add_member( 'teen', $this->g['g1'], 'minor' );
		$group = jlife_challenges_get_group( $this->g['g1'] );

		$this->assertFalse( jlife_challenges_can_reply_in_group( $teen, $group ) );
		$this->assert_denied( $this->reply( 'teen', $share ) );
		$this->assertFalse( $this->view_post( 'teen', $share )['replies']['can'] );
		$this->assertSame( 0, $this->rows() );

		$this->assertTrue( jlife_challenges_record_guardian_consent( $this->u['organizer'], $this->campaign, $teen ) );
		$this->assertTrue( jlife_challenges_can_reply_in_group( $teen, $group ) );
		$this->assertIsInt( $this->reply( 'teen', $share ) );
	}

	/**
	 * Replying and deleting a reply never change points.
	 */
	public function test_replies_do_not_score() {
		global $wpdb;
		$this->enable();
		$share  = $this->post()['share'];
		$ledger = 'SELECT * FROM ' . jlife_challenges_table( 'score_ledger' ) . ' ORDER BY id';
		$before = $wpdb->get_results( $ledger, ARRAY_A );
		$id     = $this->reply( 'b', $share );
		$this->assertIsInt( $id );
		$this->assertSame( $before, $wpdb->get_results( $ledger, ARRAY_A ) );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $id ) );
		$this->assertSame( $before, $wpdb->get_results( $ledger, ARRAY_A ) );
	}

	/**
	 * Reply text never reaches the audit log, whatever happens to the post.
	 */
	public function test_audit_log_never_holds_reply_text() {
		global $wpdb;
		$this->assertTrue( jlife_challenges_set_replies_enabled( $this->u['organizer'], true ) );
		$post = $this->post();
		$id   = $this->reply( 'b', $post['share'], self::SECRET . ' one' );
		$this->assertIsInt( $this->reply( 'b', $post['share'], self::SECRET . ' two' ) );
		$this->assertTrue( jlife_challenges_delete_reply( $this->u['b'], $id ) );
		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$this->assertSame( 1, jlife_challenges_withdraw_left_group_replies( $this->u['b'], $this->campaign, $this->g['g1'] ) );
		$this->assertIsInt( $this->reply( 'a', $post['share'], self::SECRET . ' three' ) );
		$this->assertTrue( jlife_challenges_unshare( $this->u['a'], $post['share'] ) );
		jlife_challenges_purge_user_data( $this->u['a'] );

		$log = (string) wp_json_encode( $wpdb->get_results( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ), ARRAY_A ) );
		$this->assertStringContainsString( 'reply_deleted', $log );
		$this->assertStringNotContainsString( self::SECRET, $log );
	}

	/**
	 * A card with replies, as given to the renderer.
	 *
	 * @param array[] $items Replies.
	 * @param bool    $can   Whether the viewer may write.
	 * @return array
	 */
	private function card( array $items, $can = true ) {
		return array(
			'id'          => 5,
			'incarnation' => 3,
			'replies'     => array(
				'items' => $items,
				'can'   => $can,
			),
		);
	}

	/**
	 * Text is escaped, the form is bounded and keyed, and only one's own reply has Delete.
	 */
	public function test_rendering() {
		$theirs = array(
			'id'      => 11,
			'author'  => '<i>Eve</i>',
			'body'    => '<script>alert(1)</script>',
			'created' => '2026-12-20 18:00:00',
			'mine'    => false,
		);
		$mine   = array(
			'id'      => 12,
			'author'  => 'Bname',
			'body'    => 'Thank you',
			'created' => '2026-12-20 18:05:00',
			'mine'    => true,
		);

		$html = jlife_challenges_replies_html( $this->card( array( $theirs ) ) );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<i>', $html );
		$this->assertStringContainsString( '<summary>1 reply</summary>', $html );
		$this->assertStringContainsString( 'maxlength="500"', $html );
		$this->assertStringContainsString( 'name="_jlife_reply"', $html );
		$this->assertStringContainsString( 'value="5-3"', $html );
		$this->assertStringNotContainsString( 'jl_reply_delete', $html, 'no Delete on another\'s reply' );
		$this->assertSame( 1, preg_match( '/name="jl_reply_key" value="([a-f0-9]{32})"/', $html, $one ) );
		preg_match( '/name="jl_reply_key" value="([a-f0-9]{32})"/', jlife_challenges_replies_html( $this->card( array( $theirs ) ) ), $two );
		$this->assertNotSame( $one[1], $two[1], 'each form gets its own key' );

		$html = jlife_challenges_replies_html( $this->card( array( $theirs, $mine ) ) );
		$this->assertStringContainsString( '<summary>2 replies</summary>', $html );
		$this->assertSame( 1, substr_count( $html, 'name="jl_reply_delete"' ) );
		$this->assertStringContainsString( 'name="jl_reply_delete" value="12"', $html );

		$html = jlife_challenges_replies_html( $this->card( array( $theirs ), false ) );
		$this->assertStringNotContainsString( '<textarea', $html );
		$this->assertStringNotContainsString( 'jl_reply_key', $html );

		$this->assertStringContainsString( '<summary>Reply</summary>', jlife_challenges_replies_html( $this->card( array() ) ) );
		$this->assertSame( '', jlife_challenges_replies_html( $this->card( array(), false ) ) );
		$this->assertSame( '', jlife_challenges_replies_html( array( 'id' => 5 ) ) );
	}

	/**
	 * The Edited mark shows only on an edited card while Reply is on.
	 */
	public function test_edited_mark() {
		$this->enable();
		$post = $this->post();
		$this->assertStringNotContainsString( 'jl-edited', jlife_challenges_group_post_html( $this->view_post( 'b', $post['share'] ) ) );

		$this->reshare( $post, 'changed' );
		$p = $this->view_post( 'b', $post['share'] );
		$this->assertArrayHasKey( 'replies', $p );
		$html = jlife_challenges_group_post_html( $p );
		$this->assertStringContainsString( '<span class="jl-edited">Edited ', $html );
		$this->assertStringContainsString( 'id="jl-post-' . $post['share'] . '"', $html );

		unset( $p['replies'] );
		$this->assertStringNotContainsString( 'jl-edited', jlife_challenges_group_post_html( $p ) );

		update_option( JLIFE_CHALLENGES_REPLIES_OPTION, '0' );
		$this->assertStringNotContainsString( 'jl-edited', jlife_challenges_group_post_html( $this->view_post( 'b', $post['share'] ) ) );
	}

	/**
	 * An older day opens when it holds the post just replied under.
	 */
	public function test_day_of_an_asked_post_is_open() {
		$base  = array(
			'author' => 'Aname',
			'refs'   => '',
			'body'   => 'x',
			'mine'   => false,
		);
		$newer = array(
			'id'      => 2,
			'day_key' => 'd002',
			'index'   => 2,
		) + $base;
		$older = array(
			'id'      => 1,
			'day_key' => 'd001',
			'index'   => 1,
		) + $base;
		$this->assertSame( 1, substr_count( jlife_challenges_group_days_html( array( $newer, $older ) ), '<details class="jl-day-group" open>' ) );

		$older['incarnation'] = 1;
		$older['replies']     = array(
			'items' => array(),
			'can'   => true,
			'open'  => true,
		);
		$html                 = jlife_challenges_group_days_html( array( $newer, $older ) );
		$this->assertSame( 2, substr_count( $html, '<details class="jl-day-group" open>' ) );
		$this->assertStringContainsString( '<details class="jl-replies" open>', $html );
	}

	/**
	 * Both POST handlers refuse a request without their nonce and write nothing.
	 */
	public function test_post_handlers_require_a_nonce() {
		$this->enable();
		$share = $this->post()['share'];
		$id    = $this->reply( 'b', $share );
		wp_set_current_user( $this->u['b'] );

		$requests = array(
			array(
				'jl_reply_share' => $share . '-1',
				'jl_reply_key'   => jlife_challenges_new_reply_key(),
				'jl_reply_body'  => 'no nonce',
			),
			array(
				'jl_reply_delete' => (string) $id,
				'jl_reply_post'   => (string) $share,
			),
		);
		foreach ( $requests as $request ) {
			$_POST    = $request;
			$_REQUEST = $request;
			try {
				jlife_challenges_handle_reply_post( $this->u['b'] );
				$this->fail( 'accepted without a nonce' );
			} catch ( WPDieException $e ) {
				$this->assertSame( 1, $this->live() );
			}
		}

		$this->assertTrue( jlife_challenges_leave_group( $this->u['b'], $this->g['g1'] ) );
		$_POST    = array( 'jl_unreply_group' => (string) $this->g['g1'] );
		$_REQUEST = array( 'jl_unreply_group' => (string) $this->g['g1'] );
		try {
			jlife_challenges_handle_left_reply_post( $this->u['b'] );
			$this->fail( 'accepted without a nonce' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 1, $this->live() );
		}
	}

	/**
	 * Run the reply POST handler with a valid nonce and return where it redirects.
	 *
	 * @param string $who         Fixture user.
	 * @param int    $share       Share ID.
	 * @param int    $incarnation Incarnation the form carried.
	 * @param string $body        Text as typed.
	 * @return string
	 */
	private function submit_form( $who, $share, $incarnation, $body ) {
		wp_set_current_user( $this->u[ $who ] );
		$fields   = array(
			'_jlife_reply'   => wp_create_nonce( 'jlife_reply' ),
			'jl_reply_share' => $share . '-' . $incarnation,
			'jl_reply_key'   => jlife_challenges_new_reply_key(),
			'jl_reply_body'  => wp_slash( $body ),
		);
		$_POST    = $fields; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the fields carry a real nonce.
		$_REQUEST = $fields;
		// Stop at the redirect, before the handler's exit.
		$stop = static function ( $location ) {
			throw new RuntimeException( esc_url_raw( $location ) );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			jlife_challenges_handle_reply_post( $this->u[ $who ] );
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop );
		}
		$this->fail( 'the handler did not redirect' );
	}

	/**
	 * Text that was stale, too long or over the limit is kept once, for its writer only.
	 */
	public function test_failed_reply_keeps_a_draft() {
		$this->enable();
		$share = $this->post()['share'];
		$text  = 'It\'s a "draft" \\ here';

		$this->assertStringContainsString( 'rep=stale', $this->submit_form( 'b', $share, 9, $text ) );
		$this->assertSame( '', jlife_challenges_take_reply_draft( $this->u['a'], $share ), 'only the writer\'s' );
		$this->assertSame( $text, jlife_challenges_take_reply_draft( $this->u['b'], $share ) );
		$this->assertSame( '', jlife_challenges_take_reply_draft( $this->u['b'], $share ), 'once' );

		$long = str_repeat( 'a', 501 );
		$this->assertStringContainsString( 'rep=long', $this->submit_form( 'b', $share, 1, $long ) );
		$this->assertSame( $long, get_transient( jlife_challenges_reply_draft_key( $this->u['b'], $share ) ) );
		$this->assertSame( $long, jlife_challenges_take_reply_draft( $this->u['b'], $share ) );
		$this->assertSame( 0, $this->rows() );

		for ( $i = 0; $i < JLIFE_CHALLENGES_REPLY_RATE_PER_HOUR; $i++ ) {
			$this->assertIsInt( $this->reply( 'b', $share ) );
		}
		$this->assertStringContainsString( 'rep=rate', $this->submit_form( 'b', $share, 1, 'over the limit' ) );
		$this->assertSame( 'over the limit', jlife_challenges_take_reply_draft( $this->u['b'], $share ) );
	}

	/**
	 * A posted, empty or refused reply leaves no draft behind.
	 */
	public function test_no_draft_otherwise() {
		$this->enable();
		$share = $this->post()['share'];

		$this->assertStringContainsString( '#jl-post-' . $share, $this->submit_form( 'b', $share, 1, 'lands' ) );
		$this->assertSame( 1, $this->rows() );
		$this->assertSame( '', jlife_challenges_take_reply_draft( $this->u['b'], $share ) );

		$this->assertStringContainsString( 'rep=empty', $this->submit_form( 'b', $share, 1, '   ' ) );
		$this->assertSame( '', jlife_challenges_take_reply_draft( $this->u['b'], $share ) );

		$this->assertStringContainsString( 'rep=no', $this->submit_form( 'c', $share, 1, 'not my group' ) );
		$this->assertSame( '', jlife_challenges_take_reply_draft( $this->u['c'], $share ) );
		$this->assertSame( 1, $this->rows() );
	}

	/**
	 * A kept draft goes back into the reply box, escaped.
	 */
	public function test_draft_is_shown_escaped() {
		$card = $this->card( array() );
		$this->assertStringContainsString( 'required></textarea>', jlife_challenges_replies_html( $card ) );
		$card['replies']['draft'] = 'kept </textarea><script>alert(1)</script>';
		$html                     = jlife_challenges_replies_html( $card );
		$this->assertStringContainsString( 'required>kept &lt;/textarea&gt;&lt;script&gt;', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertSame( 1, substr_count( $html, '</textarea>' ) );
	}

	/**
	 * Feed times name the campaign's timezone, whatever the WordPress site timezone
	 * is, and follow daylight saving; unreadable values show nothing (#340).
	 */
	public function test_feed_time_is_labeled_campaign_time() {
		foreach ( array( 'UTC', 'Asia/Ho_Chi_Minh' ) as $site ) {
			update_option( 'timezone_string', $site );
			foreach ( array(
				array( '2026-12-06 00:56:00', 'America/Los_Angeles', 'December 5, 2026 at 4:56 PM PST' ),
				array( '2026-12-06 07:59:59', 'America/Los_Angeles', 'December 5, 2026 at 11:59 PM PST' ),
				array( '2026-12-06 08:00:00', 'America/Los_Angeles', 'December 6, 2026 at 12:00 AM PST' ),
				array( '2027-03-14 09:59:00', 'America/Los_Angeles', 'March 14, 2027 at 1:59 AM PST' ),
				array( '2027-03-14 10:00:00', 'America/Los_Angeles', 'March 14, 2027 at 3:00 AM PDT' ),
				array( '2027-11-07 08:30:00', 'America/Los_Angeles', 'November 7, 2027 at 1:30 AM PDT' ),
				array( '2027-11-07 09:30:00', 'America/Los_Angeles', 'November 7, 2027 at 1:30 AM PST' ),
				array( '2026-12-06 00:56:00', 'Asia/Ho_Chi_Minh', 'December 6, 2026 at 7:56 AM +07' ),
				array( '2026-12-06 00:56:00', 'Asia/Kathmandu', 'December 6, 2026 at 6:41 AM +0545' ),
				array( '2026-12-06 12:00:00', 'Pacific/Kiritimati', 'December 7, 2026 at 2:00 AM +14' ),
				array( '1970-01-01 00:00:00', '', 'January 1, 1970 at 12:00 AM UTC' ),
				array( '1970-01-01 00:00:00', 'invalid-zone', 'January 1, 1970 at 12:00 AM UTC' ),
			) as $case ) {
				$this->assertSame( $case[2], jlife_challenges_feed_time( $case[0], $case[1] ), $site );
			}
		}
	}

	/**
	 * Malformed stored values are refused before they can throw or normalize.
	 */
	public function test_feed_time_rejects_malformed_stored_values() {
		foreach ( array( "2026-12-06 00:56:00\0", null, 0, array(), '', '0000-00-00 00:00:00', '2026-02-30 00:00:00', '2026-12-06 24:00:00', '2026-12-06T00:56:00Z', 'nope' ) as $bad ) {
			$this->assertSame( '', jlife_challenges_feed_time( $bad, 'America/Los_Angeles' ) );
			$this->assertSame( '', jlife_challenges_feed_time_html( $bad, 'America/Los_Angeles' ) );
		}
	}

	/**
	 * A reply and an edited post print the exact UTC moment for the script, with the
	 * campaign time as text, and the page loads the script only when it has a time (#340).
	 */
	public function test_feed_cards_carry_the_utc_moment() {
		$html = jlife_challenges_group_post_html(
			array(
				'id'          => 5,
				'incarnation' => 1,
				'author'      => 'Ann',
				'index'       => 1,
				'day_key'     => 'd001',
				'refs'        => '',
				'body'        => 'text',
				'mine'        => false,
				'timezone'    => 'America/Los_Angeles',
				'edited'      => '2026-12-21 18:30:00',
				'replies'     => array(
					'can'   => false,
					'items' => array(
						array(
							'id'      => 9,
							'author'  => 'Ben',
							'body'    => 'hello',
							'created' => '2026-12-22 00:56:00',
							'mine'    => false,
						),
					),
				),
			)
		);
		$this->assertStringContainsString( 'Edited <time class="jl-time" datetime="2026-12-21T18:30:00Z">December 21, 2026 at 10:30 AM PST</time>', $html );
		$this->assertStringContainsString( '<strong>Ben</strong> · <time class="jl-time" datetime="2026-12-22T00:56:00Z">December 21, 2026 at 4:56 PM PST</time>', $html );
		$this->assertStringContainsString( 'assets/local-time.js?v=2', jlife_challenges_page_html( 'My Group', $html, 'group' ) );
		$this->assertStringNotContainsString( 'local-time.js', jlife_challenges_page_html( 'My Group', '<p>&lt;time class="jl-time"</p>', 'group' ) );

		$this->enable();
		$post = $this->post();
		$this->assertSame( 'America/Los_Angeles', $this->view_post( 'b', $post['share'] )['timezone'] );
	}
}
