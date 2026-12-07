<?php
/**
 * Persistent, recoverable group invitations (#330 PR 2, owner decision of
 * 2026-12-04, Option A): an encrypted copy of the invite code next to the
 * unchanged HMAC lookup hash, readable by the active members of the selected
 * active group (#372; the starter only until then), replaceable by the starter
 * only. Access tests written before the code (CLAUDE.md: access-matrix row
 * first). Test data is fake (.test) only; the keys below
 * are fixed test bytes, never a real key.
 *
 * @package jlife-challenges
 */

// phpcs:disable WordPress.Security.NonceVerification, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- tests drive the handlers with crafted requests and read the plugin's own tables.

/**
 * Persistent invite tests.
 */
class Test_Persistent_Invites extends Jlife_Challenges_TestCase {

	/**
	 * The base64 key the key filter returns ('' = none).
	 *
	 * @var string
	 */
	private $key = '';

	/**
	 * The query filter that makes invite writes fail, while one is set.
	 *
	 * @var callable|null
	 */
	private $fault = null;

	/**
	 * A fixed test key (not secret, never used outside tests).
	 *
	 * @param string $byte The byte to repeat.
	 * @return string Base64 of 32 bytes.
	 */
	private static function test_key( $byte = "\x01" ) {
		return base64_encode( str_repeat( $byte, 32 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the key format.
	}

	/**
	 * Every test starts with a ready key.
	 */
	public function set_up() {
		$this->key = self::test_key();
		add_filter( 'jlife_challenges_invite_key', array( $this, 'key_filter' ) );
		parent::set_up();
	}

	/**
	 * Clean request state, the key filter and any fault.
	 */
	public function tear_down() {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		remove_filter( 'jlife_challenges_invite_key', array( $this, 'key_filter' ) );
		remove_all_filters( 'jlife_challenges_invite_encrypted' );
		$this->heal();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Key filter callback.
	 *
	 * @return string
	 */
	public function key_filter() {
		return $this->key;
	}

	/**
	 * A fresh adult, solo in the base campaign.
	 *
	 * @return int
	 */
	private function adult() {
		$id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertIsInt( jlife_challenges_enroll_solo( $id, $this->campaign, 'adult' ) );
		return $id;
	}

	/**
	 * A group row.
	 *
	 * @param int $group_id Group.
	 * @return array
	 */
	private function group( $group_id ) {
		return jlife_challenges_get_group( $group_id );
	}

	/**
	 * Set a group column directly.
	 *
	 * @param int   $group_id Group.
	 * @param array $data     Columns.
	 */
	private function set_group( $group_id, $data ) {
		global $wpdb;
		$wpdb->update( jlife_challenges_table( 'groups' ), $data, array( 'id' => (int) $group_id ) );
	}

	/**
	 * Audit rows for an action.
	 *
	 * @param string $action Action.
	 * @return array[]
	 */
	private function audits( $action ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . jlife_challenges_table( 'audit_log' ) . ' WHERE action = %s ORDER BY id', $action ), ARRAY_A );
	}

	/**
	 * Make the next write to the groups table's invite columns fail.
	 */
	private function break_invite_writes() {
		$groups      = jlife_challenges_table( 'groups' );
		$this->fault = static function ( $sql ) use ( $groups ) {
			if ( 0 === strpos( ltrim( $sql ), 'UPDATE `' . $groups . '`' ) && false !== strpos( $sql, 'invite_hash' ) ) {
				return 'UPDATE jlife_no_such_table SET x = 1';
			}
			return $sql;
		};
		add_filter( 'query', $this->fault );
	}

	/**
	 * Let invite writes work again.
	 */
	private function heal() {
		if ( $this->fault ) {
			remove_filter( 'query', $this->fault );
			$this->fault = null;
		}
	}

	/**
	 * A /group manage POST.
	 *
	 * @param int    $user_id Who posts.
	 * @param string $action  Action.
	 * @param array  $extra   More fields.
	 * @return array Handler result.
	 */
	private function manage_post( $user_id, $action, $extra = array() ) {
		wp_set_current_user( $user_id );
		$_POST    = array_merge(
			array(
				'jl_group_action' => $action,
				'_jlife_group'    => wp_create_nonce( 'jlife_group_manage' ),
			),
			$extra
		);
		$_REQUEST = $_POST;
		return jlife_challenges_handle_manage_post( $user_id );
	}

	// -----------------------------------------------------------------
	// Key readiness.
	// -----------------------------------------------------------------

	/**
	 * Missing, malformed and wrong-length keys are reported, never used.
	 */
	public function test_key_status() {
		$this->assertSame( 'ready', jlife_challenges_invite_key_status() );
		$this->assertSame( 32, strlen( (string) jlife_challenges_invite_key() ) );
		$this->key = '';
		$this->assertSame( 'missing', jlife_challenges_invite_key_status() );
		$this->assertNull( jlife_challenges_invite_key() );
		$this->key = 'not base64 at all!';
		$this->assertSame( 'invalid', jlife_challenges_invite_key_status() );
		$this->key = base64_encode( str_repeat( 'x', 31 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertSame( 'invalid', jlife_challenges_invite_key_status(), 'wrong length' );
		$this->assertNull( jlife_challenges_invite_key() );
	}

	/**
	 * The readiness check and the admin notice say what is wrong, and never print a key.
	 */
	public function test_readiness_notice_for_operators_only() {
		$this->key = '';
		wp_set_current_user( $this->u['organizer'] );
		ob_start();
		jlife_challenges_invite_key_notice();
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( 'JLIFE_INVITE_KEY', $notice );
		$this->assertStringContainsString( 'notice-error', $notice );

		wp_set_current_user( $this->u['a'] );
		ob_start();
		jlife_challenges_invite_key_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'participants never see it' );

		$this->key = self::test_key();
		wp_set_current_user( $this->u['organizer'] );
		ob_start();
		jlife_challenges_invite_key_notice();
		$this->assertSame( '', (string) ob_get_clean(), 'silent when ready' );
		$this->assertStringNotContainsString( $this->key, wp_json_encode( jlife_challenges_invite_key_report() ) );
		$this->assertSame( 'ready', jlife_challenges_invite_key_report()['status'] );
	}

	// -----------------------------------------------------------------
	// Encryption.
	// -----------------------------------------------------------------

	/**
	 * Round trip, and every tampering returns null.
	 */
	public function test_encrypt_decrypt_and_tampering() {
		$s = jlife_challenges_encrypt_invite( 'ABCD2345', 10, 3 );
		$this->assertIsString( $s );
		$this->assertStringStartsWith( 'v1:', $s );
		$this->assertStringNotContainsString( 'ABCD2345', $s );
		$this->assertNotSame( $s, jlife_challenges_encrypt_invite( 'ABCD2345', 10, 3 ), 'a fresh nonce every time: no deterministic ciphertext' );
		$this->assertSame( 'ABCD2345', jlife_challenges_decrypt_invite( $s, 10, 3 ) );
		$this->assertNull( jlife_challenges_decrypt_invite( $s, 11, 3 ), 'moved to another group' );
		$this->assertNull( jlife_challenges_decrypt_invite( $s, 10, 4 ), 'moved to another campaign' );
		$raw     = base64_decode( substr( $s, 3 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$raw[30] = chr( ord( $raw[30] ) ^ 1 );
		$this->assertNull( jlife_challenges_decrypt_invite( 'v1:' . base64_encode( $raw ), 10, 3 ), 'tampered' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->assertNull( jlife_challenges_decrypt_invite( 'v2:' . substr( $s, 3 ), 10, 3 ), 'unknown version' );
		$this->assertNull( jlife_challenges_decrypt_invite( 'v1:%%%', 10, 3 ), 'not base64' );
		$this->assertNull( jlife_challenges_decrypt_invite( '', 10, 3 ) );
		$this->key = self::test_key( "\x02" );
		$this->assertNull( jlife_challenges_decrypt_invite( $s, 10, 3 ), 'wrong key' );
		$this->key = '';
		$this->assertNull( jlife_challenges_encrypt_invite( 'ABCD2345', 10, 3 ), 'no key, no secret' );
		$this->assertNull( jlife_challenges_decrypt_invite( $s, 10, 3 ) );
	}

	// -----------------------------------------------------------------
	// Who can read a group's invite.
	// -----------------------------------------------------------------

	/**
	 * The active starter reads their group's current code; it is verified against the stored hash.
	 */
	public function test_starter_reads_own_code() {
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Tuesday friends' );
		$this->assertNotEmpty( $this->group( $r['id'] )['invite_secret'], 'stored encrypted' );
		$this->assertStringNotContainsString( $r['invite_code'], (string) $this->group( $r['id'] )['invite_secret'] );
		$this->assertSame( $r['invite_code'], jlife_challenges_get_invite_for_starter( $u, $r['id'] ) );
		$new = jlife_challenges_reset_invite( $u, $r['id'] );
		$this->assertSame( $new, jlife_challenges_get_invite_for_starter( $u, $r['id'] ), 'the new code after a reset' );
	}

	/**
	 * The columns that make up a group's invitation.
	 *
	 * @param int $group_id Group.
	 * @return array
	 */
	private function invitation( $group_id ) {
		return array_intersect_key( $this->group( $group_id ), array_flip( array( 'invite_hash', 'invite_secret', 'invite_expires' ) ) );
	}

	/**
	 * Neither the member-level nor the starter-level reading gives this person anything.
	 *
	 * @param int    $user_id  Viewer.
	 * @param int    $group_id Group.
	 * @param string $why      Case.
	 */
	private function assert_no_code( $user_id, $group_id, $why ) {
		$denied = array(
			'state' => 'denied',
			'code'  => '',
		);
		$this->assertSame( $denied, jlife_challenges_member_invite( $user_id, $group_id ), $why );
		$this->assertSame( $denied, jlife_challenges_starter_invite( $user_id, $group_id ), $why );
	}

	/**
	 * #372: someone who joined reads the starter's code, can bring another person into the same group with it,
	 * and looking changes nothing.
	 */
	public function test_a_member_shares_the_same_code() {
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Family' );
		$m = $this->adult();
		$this->assertIsInt( jlife_challenges_join_with_code( $m, $r['invite_code'], 'adult' ) );
		$before = $this->group( $r['id'] );

		$got = jlife_challenges_member_invite( $m, $r['id'] );
		$this->assertSame( 'ok', $got['state'] );
		$this->assertSame( $r['invite_code'], $got['code'] );
		$this->assertNull( jlife_challenges_get_invite_for_starter( $m, $r['id'] ), 'a member is still not the starter' );

		$page = jlife_challenges_group_body( jlife_challenges_group_view( $m, $r['id'] ) );
		$this->assertStringContainsString( $r['invite_code'], $page );
		$this->assertStringContainsString( 'id="jl-invite-group-' . $r['id'] . '"', $page );
		$this->assertStringContainsString( 'href="#jl-invite-group-' . $r['id'] . '"', $page );
		$this->assertStringContainsString( 'unless the group starter or an organizer makes a new one', $page );
		$this->assertStringNotContainsString( 'until you make a new one', $page, 'a member cannot make one' );
		$this->assertStringNotContainsString( 'confirm=reset', $page );
		$starter = jlife_challenges_group_body( jlife_challenges_group_view( $u, $r['id'] ) );
		$this->assertStringContainsString( 'until you make a new one', $starter );
		$this->assertSame( $before, $this->group( $r['id'] ), 'viewing changed nothing' );

		$invitation = $this->invitation( $r['id'] );
		$friend     = $this->adult();
		$this->assertIsInt( jlife_challenges_join_with_code( $friend, $got['code'], 'adult' ) );
		$this->assertTrue( jlife_challenges_is_group_member( $friend, $r['id'] ) );
		$this->assertSame( $r['invite_code'], jlife_challenges_member_invite( $friend, $r['id'] )['code'] );
		$this->assertSame( $invitation, $this->invitation( $r['id'] ), 'hash, copy and expiry are unchanged' );
	}

	/**
	 * Non-members, members of another group, organizers, signed-out visitors, an inactive enrollment, a disabled
	 * group and former members read nothing.
	 */
	public function test_nobody_outside_the_group_can_read_it() {
		global $wpdb;
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Mine' );
		$m = $this->adult();
		$this->assertIsInt( jlife_challenges_join_with_code( $m, $r['invite_code'], 'adult' ) );

		$this->assert_no_code( $this->u['a'], $r['id'], 'member of another group' );
		$this->assert_no_code( $this->adult(), $r['id'], 'enrolled, in no group' );
		$this->assert_no_code( $this->u['outsider'], $r['id'], 'not enrolled' );
		$this->assert_no_code( $this->u['organizer'], $r['id'], 'organizer who is not a member' );
		$this->assert_no_code( 0, $r['id'], 'signed out' );
		$this->assert_no_code( $m, $this->g['g1'], 'a group the member is not in' );
		$this->assert_no_code( $m, 999999, 'unknown group' );

		$where = array(
			'campaign_id' => $this->campaign,
			'user_id'     => $m,
		);
		$wpdb->update( jlife_challenges_table( 'enrollments' ), array( 'status' => 'withdrawn' ), $where );
		$this->assert_no_code( $m, $r['id'], 'inactive enrollment' );
		$wpdb->update( jlife_challenges_table( 'enrollments' ), array( 'status' => 'active' ), $where );
		$this->assertSame( 'ok', jlife_challenges_member_invite( $m, $r['id'] )['state'] );

		$this->assertTrue( jlife_challenges_set_group_status( $this->u['organizer'], $r['id'], 'disabled' ) );
		$this->assert_no_code( $m, $r['id'], 'disabled group, member' );
		$this->assert_no_code( $u, $r['id'], 'disabled group, starter' );
		$this->assertTrue( jlife_challenges_set_group_status( $this->u['organizer'], $r['id'], 'active' ) );
		$this->assertSame( $r['invite_code'], jlife_challenges_get_invite_for_starter( $u, $r['id'] ) );

		$this->assertTrue( jlife_challenges_leave_group( $u, $r['id'] ) );
		$this->assert_no_code( $u, $r['id'], 'starter who left' );
		$this->assertSame( $r['invite_code'], jlife_challenges_member_invite( $m, $r['id'] )['code'], 'the remaining member still shares it' );
		$this->assertTrue( jlife_challenges_leave_group( $m, $r['id'] ) );
		$this->assert_no_code( $m, $r['id'], 'former member' );
		$this->assertStringNotContainsString( $r['invite_code'], jlife_challenges_group_body( jlife_challenges_group_view( $m, $r['id'] ) ) );
	}

	/**
	 * Two groups stay apart: each member reads and sees only their own group's code, also when asking for the other.
	 */
	public function test_two_groups_stay_separate() {
		$u     = $this->adult();
		$one   = jlife_challenges_start_group( $u, 'First' );
		$two   = jlife_challenges_start_group( $u, 'Second' );
		$m1    = $this->adult();
		$m2    = $this->adult();
		$both  = $this->adult();
		$joins = array( array( $m1, $one ), array( $m2, $two ), array( $both, $one ), array( $both, $two ) );
		foreach ( $joins as list( $who, $group ) ) {
			$this->assertIsInt( jlife_challenges_join_with_code( $who, $group['invite_code'], 'adult' ) );
		}
		$this->assert_no_code( $m1, $two['id'], 'first group only' );
		$this->assert_no_code( $m2, $one['id'], 'second group only' );
		$page = jlife_challenges_group_body( jlife_challenges_group_view( $m1, $two['id'] ) );
		$this->assertStringNotContainsString( $one['invite_code'], $page );
		$this->assertStringNotContainsString( $two['invite_code'], $page );
		$this->assertStringNotContainsString( 'jl-invite-icon', $page );

		$pairs = array( array( $one, $two ), array( $two, $one ) );
		foreach ( $pairs as list( $shown, $other ) ) {
			$this->assertSame( $shown['invite_code'], jlife_challenges_member_invite( $both, $shown['id'] )['code'] );
			$page = jlife_challenges_group_body( jlife_challenges_group_view( $both, $shown['id'] ) );
			$this->assertStringContainsString( $shown['invite_code'], $page );
			$this->assertStringNotContainsString( $other['invite_code'], $page );
			$this->assertStringContainsString( 'href="#jl-invite-group-' . $shown['id'] . '"', $page );
			$this->assertStringNotContainsString( 'jl-invite-group-' . $other['id'], $page );
		}
	}

	/**
	 * With nothing to share, a member gets one line saying who can help: no code, no replacement link, and
	 * nothing changes. In every such state the starter keeps their own recovery link.
	 */
	public function test_member_sees_who_can_help_when_there_is_no_code() {
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Ours' );
		$m = $this->adult();
		$this->assertIsInt( jlife_challenges_join_with_code( $m, $r['invite_code'], 'adult' ) );
		$good = $this->invitation( $r['id'] );

		$cases = array(
			'legacy'      => array( 'invite_secret' => null ),
			'unreadable'  => array( 'invite_secret' => 'v1:not-readable' ),
			'mismatch'    => array( 'invite_hash' => hash_hmac( 'sha256', 'SALTGONE', 'rotated-test-salt' ) ),
			'unavailable' => array(),
			'expired'     => array( 'invite_expires' => '2026-12-19 00:00:00' ),
			'none'        => array(
				'invite_hash'    => '',
				'invite_secret'  => null,
				'invite_expires' => null,
			),
		);
		foreach ( $cases as $state => $change ) {
			if ( $change ) {
				$this->set_group( $r['id'], $change );
			}
			$this->key = 'unavailable' === $state ? '' : self::test_key();
			$before    = $this->group( $r['id'] );
			$this->assertSame(
				array(
					'state' => $state,
					'code'  => '',
				),
				jlife_challenges_member_invite( $m, $r['id'] ),
				$state
			);
			$page = jlife_challenges_group_body( jlife_challenges_group_view( $m, $r['id'] ) );
			$this->assertStringContainsString( 'The group starter or an organizer can help.', $page, $state );
			$this->assertStringContainsString( 'href="#jl-invite-group-' . $r['id'] . '"', $page, $state );
			$this->assertStringContainsString( 'id="jl-invite-group-' . $r['id'] . '"', $page, $state );
			foreach ( array( $r['invite_code'], 'confirm=reset', 'Make a new', '/join/?code=', 'data-copy=', 'data-share-url=' ) as $absent ) {
				$this->assertStringNotContainsString( $absent, $page, $state . ': ' . $absent );
			}
			$starter = jlife_challenges_group_body( jlife_challenges_group_view( $u, $r['id'] ) );
			$this->assertStringContainsString( 'confirm=reset', $starter, $state );
			$this->assertStringNotContainsString( 'organizer can help', $starter, $state );
			$this->assertSame( $before, $this->group( $r['id'] ), $state . ': viewing changed nothing' );
			$this->set_group( $r['id'], $good );
			$this->key = self::test_key();
		}
	}

	/**
	 * Once the campaign takes no new members there is no section and no icon, for anyone.
	 */
	public function test_finished_campaign_has_no_invite_section_or_icon() {
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Ours' );
		$m = $this->adult();
		$this->assertIsInt( jlife_challenges_join_with_code( $m, $r['invite_code'], 'adult' ) );
		$this->set_now( '2027-05-01 18:00:00' );
		foreach ( array( $u, $m ) as $who ) {
			$this->assertSame( 'closed', jlife_challenges_member_invite( $who, $r['id'] )['state'] );
			$view = jlife_challenges_group_view( $who, $r['id'] );
			$this->assertSame( 'ok', $view['state'] );
			$page = jlife_challenges_group_body( $view );
			$this->assertStringContainsString( 'jl-member-count', $page );
			$this->assertStringNotContainsString( 'jl-invite-icon', $page );
			$this->assertStringNotContainsString( 'jl-invite-group-', $page );
			$this->assertStringNotContainsString( $r['invite_code'], $page );
		}
	}

	/**
	 * A wrong key, a tampered or moved secret, a hash that no longer matches, and an expired or revoked code all read as null.
	 */
	public function test_unreadable_secrets_read_as_null() {
		$u  = $this->adult();
		$r  = jlife_challenges_start_group( $u, 'Mine' );
		$r2 = jlife_challenges_start_group( $u, 'Second' );
		$s  = (string) $this->group( $r['id'] )['invite_secret'];

		$this->key = self::test_key( "\x02" );
		$this->assertNull( jlife_challenges_get_invite_for_starter( $u, $r['id'] ), 'wrong key' );
		$this->assertSame( 'unreadable', jlife_challenges_starter_invite( $u, $r['id'] )['state'] );
		$this->key = self::test_key();

		$this->set_group( $r2['id'], array( 'invite_secret' => $s ) );
		$this->assertNull( jlife_challenges_get_invite_for_starter( $u, $r2['id'] ), 'moved from another group' );

		$this->set_group( $r2['id'], array( 'invite_secret' => jlife_challenges_encrypt_invite( 'ZZZZ2345', $r2['id'], $this->campaign ) ) );
		$this->assertNull( jlife_challenges_get_invite_for_starter( $u, $r2['id'] ), 'a valid secret for a code whose hash is not stored' );
		$this->assertSame( 'mismatch', jlife_challenges_starter_invite( $u, $r2['id'] )['state'] );

		$this->set_group( $r['id'], array( 'invite_expires' => '2026-12-19 00:00:00' ) );
		$this->assertNull( jlife_challenges_get_invite_for_starter( $u, $r['id'] ), 'expired' );
		$this->assertSame( 'expired', jlife_challenges_starter_invite( $u, $r['id'] )['state'] );

		$this->assertTrue( jlife_challenges_revoke_invite( $this->u['organizer'], $r2['id'] ) );
		$this->assertNull( $this->group( $r2['id'] )['invite_secret'], 'revoking removes the encrypted copy too' );
		$this->assertSame( 'none', jlife_challenges_starter_invite( $u, $r2['id'] )['state'] );
	}

	/**
	 * Without a usable key nothing is encrypted, and the starter gets today's one-time reveal.
	 */
	public function test_key_absent_fallback() {
		$this->key = '';
		$u         = $this->adult();
		$r         = jlife_challenges_start_group( $u, 'No key' );
		$this->assertIsArray( $r );
		$this->assertNull( $this->group( $r['id'] )['invite_secret'] );
		$this->assertNotNull( jlife_challenges_group_for_invite( $r['invite_code'] ), 'the code works' );
		$this->assertNull( jlife_challenges_get_invite_for_starter( $u, $r['id'] ) );
		$this->assertSame( 'unavailable', jlife_challenges_starter_invite( $u, $r['id'] )['state'] );
		$reveal = jlife_challenges_invite_reveal_html( 'No key', $r['invite_code'], $r['id'] );
		$this->assertStringContainsString( 'This is the only time we show the invitation code', $reveal );
		$page = jlife_challenges_group_body( jlife_challenges_group_view( $u, $r['id'] ) );
		$this->assertStringNotContainsString( $r['invite_code'], $page );
		$this->assertStringContainsString( 'confirm=reset', $page, 'the starter can still make a new code' );
		$this->assertStringContainsString( 'We cannot show the current one again', $page );
	}

	// -----------------------------------------------------------------
	// Fail closed.
	// -----------------------------------------------------------------

	/**
	 * A failed DB write keeps the old code, hash and encrypted copy.
	 */
	public function test_failed_write_keeps_the_old_code() {
		$u   = $this->adult();
		$r   = jlife_challenges_start_group( $u, 'Mine' );
		$old = $this->group( $r['id'] );
		$this->break_invite_writes();
		global $wpdb;
		$wpdb->suppress_errors( true );
		$e = jlife_challenges_reset_invite( $u, $r['id'] );
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertWPError( $e );
		$this->assertSame( 'jlife_invite_save_failed', $e->get_error_code() );
		$this->assertSame( $old['invite_secret'], $this->group( $r['id'] )['invite_secret'] );
		$this->assertSame( $r['invite_code'], jlife_challenges_get_invite_for_starter( $u, $r['id'] ), 'the starter still sees the working code' );
	}

	/**
	 * A failed encryption with a ready key never revokes the working code and never reports success.
	 */
	public function test_failed_encryption_keeps_the_old_code() {
		$u      = $this->adult();
		$r      = jlife_challenges_start_group( $u, 'Mine' );
		$old    = $this->group( $r['id'] );
		$resets = count( $this->audits( 'invite_reset' ) );
		add_filter( 'jlife_challenges_invite_encrypted', '__return_null' );
		$e = jlife_challenges_reset_invite( $u, $r['id'] );
		$this->assertWPError( $e );
		$this->assertSame( 'jlife_invite_save_failed', $e->get_error_code() );
		add_filter( 'jlife_challenges_invite_encrypted', static fn() => 'v1:AAAA' );
		$this->assertWPError( jlife_challenges_reset_invite( $u, $r['id'] ), 'a secret that does not decrypt back is refused too' );
		remove_all_filters( 'jlife_challenges_invite_encrypted' );
		$this->assertSame( $old['invite_hash'], $this->group( $r['id'] )['invite_hash'] );
		$this->assertSame( $old['invite_secret'], $this->group( $r['id'] )['invite_secret'] );
		$this->assertCount( $resets, $this->audits( 'invite_reset' ) );
		$this->assertNotNull( jlife_challenges_group_for_invite( $r['invite_code'] ) );

		$u2 = $this->adult();
		add_filter( 'jlife_challenges_invite_encrypted', '__return_null' );
		$s = jlife_challenges_start_group( $u2, 'Never half made' );
		remove_all_filters( 'jlife_challenges_invite_encrypted' );
		$this->assertWPError( $s, 'a new group is taken back, as on a failed write' );
		$this->assertSame( array(), jlife_challenges_active_memberships( $this->campaign, $u2 ) );
	}

	/**
	 * A reset touches only its own group.
	 */
	public function test_other_groups_are_unchanged() {
		$u      = $this->adult();
		$r      = jlife_challenges_start_group( $u, 'Mine' );
		$r2     = jlife_challenges_start_group( $u, 'Second' );
		$before = $this->group( $r2['id'] );
		$g2     = $this->group( $this->g['g2'] );
		$this->assertIsString( jlife_challenges_reset_invite( $u, $r['id'] ) );
		$this->assertSame( $before, $this->group( $r2['id'] ) );
		$this->assertSame( $g2, $this->group( $this->g['g2'] ) );
		$this->assertSame( $r2['invite_code'], jlife_challenges_get_invite_for_starter( $u, $r2['id'] ) );
	}

	// -----------------------------------------------------------------
	// Nothing rotates unless the starter confirms.
	// -----------------------------------------------------------------

	/**
	 * Viewing My Group, opening the confirm page and cancelling never change the code.
	 */
	public function test_view_confirm_and_cancel_never_rotate() {
		$u      = $this->adult();
		$r      = jlife_challenges_start_group( $u, 'Mine' );
		$before = $this->group( $r['id'] );
		$view   = jlife_challenges_group_view( $u, $r['id'] );
		$page   = jlife_challenges_group_body( $view );
		$this->assertStringContainsString( $r['invite_code'], $page, 'the starter sees the code on later visits' );
		$this->assertStringContainsString( 'Invite people to Mine', $page );
		$this->assertStringNotContainsString( 'confirm=reset', $page, 'no routine reset on My Group' );
		$this->assertStringNotContainsString( 'This is the only time we show the code', $page );
		$confirm = jlife_challenges_group_confirm( $view, 'reset' );
		$this->assertStringContainsString( 'Make a new invitation code for Mine?', $confirm );
		$this->assertStringContainsString( 'name="jl_reset_token"', $confirm );
		jlife_challenges_group_body( $view );
		$this->assertSame( $before, $this->group( $r['id'] ), 'nothing rotated' );
	}

	/**
	 * The confirmed reset rotates once; posting the same form again (a reload) does not rotate again.
	 */
	public function test_reload_of_the_confirmed_reset_does_not_rotate_again() {
		$u      = $this->adult();
		$r      = jlife_challenges_start_group( $u, 'Mine' );
		$resets = count( $this->audits( 'invite_reset' ) );
		$out    = $this->manage_post(
			$u,
			'reset',
			array(
				'jl_group_id'    => $r['id'],
				'jl_reset_token' => 'tok330a',
			)
		);
		$this->assertSame( '', $out['error'] );
		$this->assertStringContainsString( 'invite=new', $out['redirect'], 'stored: back to My Group, where the code shows' );
		$this->assertSame( '', $out['body'], 'no code in a POST response' );
		$first = jlife_challenges_get_invite_for_starter( $u, $r['id'] );
		$this->assertNotSame( $r['invite_code'], $first );
		$out = $this->manage_post(
			$u,
			'reset',
			array(
				'jl_group_id'    => $r['id'],
				'jl_reset_token' => 'tok330a',
			)
		);
		$this->assertSame( $first, jlife_challenges_get_invite_for_starter( $u, $r['id'] ), 'the reload did not rotate' );
		$this->assertStringContainsString( 'g=' . $r['id'], $out['redirect'] );
		$this->assertCount( $resets + 1, $this->audits( 'invite_reset' ), 'one rotation, audited once' );
	}

	/**
	 * A reset form without a token (an old open tab) is refused and rotates nothing.
	 */
	public function test_reset_without_token_is_refused() {
		$u   = $this->adult();
		$r   = jlife_challenges_start_group( $u, 'Mine' );
		$out = $this->manage_post( $u, 'reset', array( 'jl_group_id' => $r['id'] ) );
		$this->assertNotSame( '', $out['error'] );
		$this->assertSame( $r['invite_code'], jlife_challenges_get_invite_for_starter( $u, $r['id'] ) );
	}

	/**
	 * The confirm token is claimed atomically, once per person: a second claim (another request that arrived at
	 * the same moment) gets nothing and rotates nothing, and a failed reset gives the token back for a retry.
	 */
	public function test_reset_token_is_claimed_once() {
		$u = $this->adult();
		$o = $this->adult();
		$this->assertTrue( jlife_challenges_claim_reset_token( $u, 'tokclaim' ) );
		$this->assertFalse( jlife_challenges_claim_reset_token( $u, 'tokclaim' ), 'the second claim of the same token loses' );
		$this->assertTrue( jlife_challenges_claim_reset_token( $o, 'tokclaim' ), 'tokens are per person' );
		jlife_challenges_release_reset_token( $u, 'tokclaim' );
		$this->assertTrue( jlife_challenges_claim_reset_token( $u, 'tokclaim' ), 'released after a failure' );

		// Another request already holds this token (the race the claim closes): this one rotates nothing.
		$r      = jlife_challenges_start_group( $u, 'Mine' );
		$hash   = $this->group( $r['id'] )['invite_hash'];
		$resets = count( $this->audits( 'invite_reset' ) );
		$this->assertTrue( jlife_challenges_claim_reset_token( $u, 'tokrace' ) );
		$out = $this->manage_post(
			$u,
			'reset',
			array(
				'jl_group_id'    => $r['id'],
				'jl_reset_token' => 'tokrace',
			)
		);
		$this->assertSame( $hash, $this->group( $r['id'] )['invite_hash'], 'the losing request did not rotate' );
		$this->assertStringContainsString( 'g=' . $r['id'], $out['redirect'] );
		$this->assertCount( $resets, $this->audits( 'invite_reset' ) );

		// A failed write changes nothing and releases the token: the same form then works once.
		$this->break_invite_writes();
		global $wpdb;
		$wpdb->suppress_errors( true );
		$out = $this->manage_post(
			$u,
			'reset',
			array(
				'jl_group_id'    => $r['id'],
				'jl_reset_token' => 'tokretry',
			)
		);
		$wpdb->suppress_errors( false );
		$this->heal();
		$this->assertNotSame( '', $out['error'] );
		$this->assertSame( $hash, $this->group( $r['id'] )['invite_hash'] );
		$out = $this->manage_post(
			$u,
			'reset',
			array(
				'jl_group_id'    => $r['id'],
				'jl_reset_token' => 'tokretry',
			)
		);
		$this->assertStringContainsString( 'invite=new', $out['redirect'], 'the retry with the same form worked' );
		$this->assertNotSame( $hash, $this->group( $r['id'] )['invite_hash'] );
		$this->assertCount( $resets + 1, $this->audits( 'invite_reset' ) );
		$this->assertFalse( jlife_challenges_claim_reset_token( $u, 'tokretry' ), 'and is spent now' );
	}

	/**
	 * Claims older than a day are cleared; recent ones stay.
	 */
	public function test_old_reset_token_claims_are_cleared() {
		global $wpdb;
		$u = $this->adult();
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => jlife_challenges_reset_token_option( $u, 'tokold' ),
				'option_value' => (string) ( time() - DAY_IN_SECONDS - 60 ),
				'autoload'     => 'off',
			)
		);
		$this->assertTrue( jlife_challenges_claim_reset_token( $u, 'toknew' ) );
		$this->assertTrue( jlife_challenges_claim_reset_token( $u, 'tokold' ), 'the stale claim was cleared' );
		$this->assertFalse( jlife_challenges_claim_reset_token( $u, 'toknew' ), 'a recent claim stays' );
	}

	/**
	 * Only the group's own starter can reset through /group.
	 */
	public function test_only_the_starter_can_reset_through_the_group_page() {
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Mine' );
		$m = $this->adult();
		jlife_challenges_join_with_code( $m, $r['invite_code'], 'adult' );
		$before = $this->invitation( $r['id'] );
		foreach ( array( $m, $this->u['a'], $this->u['organizer'] ) as $who ) {
			$out = $this->manage_post(
				$who,
				'reset',
				array(
					'jl_group_id'    => $r['id'],
					'jl_reset_token' => 'tok' . $who,
				)
			);
			$this->assertNotSame( '', $out['error'] );
		}
		$this->assertSame( $before, $this->invitation( $r['id'] ), 'the refused posts changed nothing' );
		$this->assertSame( $r['invite_code'], jlife_challenges_get_invite_for_starter( $u, $r['id'] ) );
		$member_page = jlife_challenges_group_body( jlife_challenges_group_view( $m, $r['id'] ) );
		$this->assertStringContainsString( $r['invite_code'], $member_page, 'a member can share it (#372)' );
		$this->assertStringNotContainsString( 'confirm=reset', $member_page, 'but not replace it' );
		$this->assertSame( '', jlife_challenges_started_groups_html( $m, $this->campaign ), 'nothing under Settings' );
	}

	/**
	 * A member opening ?g=ID&confirm=reset gets their ordinary My Group page, not the replacement confirm page,
	 * and the code stays as it was.
	 */
	public function test_a_member_gets_no_reset_confirm_page() {
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Mine' );
		$m = $this->adult();
		$this->assertIsInt( jlife_challenges_join_with_code( $m, $r['invite_code'], 'adult' ) );
		$before = $this->invitation( $r['id'] );

		$view = jlife_challenges_group_view( $m, $r['id'] );
		$this->assertFalse( jlife_challenges_group_wants_confirm( $view, 'reset' ) );
		$this->assertTrue( jlife_challenges_group_wants_confirm( $view, 'leave' ), 'leaving stays open to members' );
		$this->assertStringNotContainsString( 'name="jl_reset_token"', jlife_challenges_group_body( $view ) );
		$this->assertTrue( jlife_challenges_group_wants_confirm( jlife_challenges_group_view( $u, $r['id'] ), 'reset' ), 'the starter does' );
		$this->assertFalse( jlife_challenges_group_wants_confirm( jlife_challenges_group_view( $this->u['a'], $r['id'] ), 'reset' ), 'not their group' );
		$this->assertSame( $before, $this->invitation( $r['id'] ) );
	}

	/**
	 * Key absent: the confirmed reset still shows the code once (no redirect), and a reload does not rotate again.
	 */
	public function test_key_absent_reset_shows_once_and_reload_does_not_rotate() {
		$this->key = '';
		$u         = $this->adult();
		$r         = jlife_challenges_start_group( $u, 'Mine' );
		$out       = $this->manage_post(
			$u,
			'reset',
			array(
				'jl_group_id'    => $r['id'],
				'jl_reset_token' => 'tok330b',
			)
		);
		$this->assertSame( '', $out['redirect'] );
		$this->assertStringContainsString( 'jl-code', $out['body'] );
		$hash = $this->group( $r['id'] )['invite_hash'];
		$out  = $this->manage_post(
			$u,
			'reset',
			array(
				'jl_group_id'    => $r['id'],
				'jl_reset_token' => 'tok330b',
			)
		);
		$this->assertSame( $hash, $this->group( $r['id'] )['invite_hash'] );
		$this->assertNotSame( '', $out['error'] );
	}

	// -----------------------------------------------------------------
	// Legacy (hash-only) groups.
	// -----------------------------------------------------------------

	/**
	 * A hash-only group keeps working; its starter gets the one-time replacement prompt, never an automatic rotation.
	 */
	public function test_legacy_group_prompt() {
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Older' );
		$this->set_group( $r['id'], array( 'invite_secret' => null ) );
		$before = $this->group( $r['id'] );
		$this->assertSame( 'legacy', jlife_challenges_starter_invite( $u, $r['id'] )['state'] );
		$page = jlife_challenges_group_body( jlife_challenges_group_view( $u, $r['id'] ) );
		$this->assertStringContainsString( 'but it still works', $page );
		$this->assertStringContainsString( 'confirm=reset', $page );
		$this->assertSame( $before, $this->group( $r['id'] ), 'the page load rotated nothing' );
		$this->assertNotNull( jlife_challenges_group_for_invite( $r['invite_code'] ) );
	}

	/**
	 * A copy that does not decrypt (wrong or lost key) says the code still works; a copy that decrypts but no
	 * longer matches the stored hash (as after a salt rotation) says it no longer works. Both offer a new code,
	 * neither shows a code or rotates anything, in English and Vietnamese.
	 */
	public function test_decrypt_failure_and_hash_mismatch_are_told_apart() {
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Ours' );

		$this->key = self::test_key( "\x02" );
		$this->assertSame( 'unreadable', jlife_challenges_starter_invite( $u, $r['id'] )['state'] );
		$before = $this->group( $r['id'] );
		$page   = jlife_challenges_group_body( jlife_challenges_group_view( $u, $r['id'] ) );
		$this->assertStringContainsString( 'but it still works', $page );
		$this->assertStringNotContainsString( 'no longer works', $page );
		$this->assertStringContainsString( 'confirm=reset', $page );
		$this->assertStringNotContainsString( $r['invite_code'], $page );
		$this->assertSame( $before, $this->group( $r['id'] ) );
		$this->key = self::test_key();

		// The stored hash no longer matches the code (as a salt rotation leaves it).
		$this->set_group( $r['id'], array( 'invite_hash' => hash_hmac( 'sha256', 'SALTGONE', 'rotated-test-salt' ) ) );
		$this->assertSame( 'mismatch', jlife_challenges_starter_invite( $u, $r['id'] )['state'] );
		$this->assertNull( jlife_challenges_get_invite_for_starter( $u, $r['id'] ) );
		$before = $this->group( $r['id'] );
		$page   = jlife_challenges_group_body( jlife_challenges_group_view( $u, $r['id'] ) );
		$this->assertStringContainsString( 'invitation code no longer works', $page );
		$this->assertStringNotContainsString( 'but it still works', $page );
		$this->assertStringContainsString( 'confirm=reset', $page );
		$this->assertStringNotContainsString( $r['invite_code'], $page, 'a code that does not work is never shown' );
		$this->assertSame( $before, $this->group( $r['id'] ) );

		$force = static fn() => 'vi';
		$dir   = static fn( $path, $domain ) => 'jlife-challenges' === $domain ? dirname( __DIR__ ) . '/languages/' : $path;
		add_filter( 'determine_locale', $force, 99 );
		add_filter( 'lang_dir_for_domain', $dir, 10, 2 );
		unload_textdomain( 'jlife-challenges', true );
		try {
			$vi = jlife_challenges_group_body( jlife_challenges_group_view( $u, $r['id'] ) );
			$this->assertStringContainsString( 'Mã tự mời của nhóm này không còn dùng được nữa', $vi );
			$this->key = self::test_key( "\x02" );
			$this->set_group( $r['id'], array( 'invite_hash' => jlife_challenges_hash_invite( $r['invite_code'] ) ) );
			$vi = jlife_challenges_group_body( jlife_challenges_group_view( $u, $r['id'] ) );
			$this->assertStringContainsString( 'Chúng tôi không thể hiển th', $vi, 'unreadable: the still-works text' );
		} finally {
			remove_filter( 'determine_locale', $force, 99 );
			remove_filter( 'lang_dir_for_domain', $dir, 10 );
			unload_textdomain( 'jlife-challenges', true );
		}
	}

	// -----------------------------------------------------------------
	// My Marathon > Settings.
	// -----------------------------------------------------------------

	/**
	 * Settings lists only groups the person actively started, each linking to the existing confirm page.
	 */
	public function test_settings_lists_started_groups_only() {
		$u  = $this->adult();
		$r  = jlife_challenges_start_group( $u, 'Mine' );
		$r2 = jlife_challenges_start_group( $u, 'Second' );
		jlife_challenges_join_with_code( $u, jlife_challenges_reset_invite( $this->u['organizer'], $this->g['g2'] ), 'adult' );
		$html = jlife_challenges_started_groups_html( $u, $this->campaign );
		$this->assertStringContainsString( '<details', $html );
		$this->assertStringNotContainsString( '<details class="jl-started-groups" open', $html, 'collapsed' );
		$this->assertStringContainsString( 'Groups you started', $html );
		$this->assertStringContainsString( 'g=' . $r['id'] . '&#038;confirm=reset', $html );
		$this->assertStringContainsString( 'g=' . $r2['id'] . '&#038;confirm=reset', $html );
		$this->assertStringNotContainsString( 'g=' . $this->g['g2'] . '&#038;', $html, 'a group they only belong to' );
		$this->assertStringNotContainsString( $r['invite_code'], $html );
		$this->assertSame( '', jlife_challenges_started_groups_html( $this->u['a'], $this->campaign ), 'a member who started nothing' );
		jlife_challenges_set_group_status( $this->u['organizer'], $r2['id'], 'disabled' );
		$this->assertStringNotContainsString( 'g=' . $r2['id'] . '&#038;', jlife_challenges_started_groups_html( $u, $this->campaign ), 'not a disabled group' );
	}

	// -----------------------------------------------------------------
	// Schema v16 and the upgrade.
	// -----------------------------------------------------------------

	/**
	 * From v14 and v15 the upgrade reaches v16 with the nullable column, keeps every code (a pre-v16 row is
	 * legacy: NULL copy, working hash), and is idempotent. The column itself is added by dbDelta from the
	 * CREATE TABLE in schema.php; dropping it here would be DDL, which commits the test transaction and leaks
	 * fixtures into later tests, so the add-column path is checked in the wp-env QA instead (PR body).
	 *
	 * @dataProvider installed_versions
	 *
	 * @param string $installed Stored version before the deploy.
	 */
	public function test_upgrade_adds_the_column( $installed ) {
		global $wpdb;
		$t = jlife_challenges_table( 'groups' );
		$u = $this->adult();
		$r = jlife_challenges_start_group( $u, 'Kept' );
		$this->set_group( $r['id'], array( 'invite_secret' => null ) ); // As a row from before v16.
		$before = $this->group( $r['id'] );
		update_option( 'jlife_challenges_db_version', $installed, false );
		delete_option( 'jlife_challenges_upgrading' );
		jlife_challenges_maybe_upgrade();
		$this->assertContains( 'invite_secret', jlife_challenges_table_columns( $t ) );
		$col = $wpdb->get_row( "SHOW COLUMNS FROM {$t} LIKE 'invite_secret'", ARRAY_A );
		$this->assertSame( 'YES', $col['Null'], 'nullable' );
		$this->assertNull( $col['Default'] );
		$this->assertSame( '16', get_option( 'jlife_challenges_db_version' ) );
		$this->assertSame( $before['invite_hash'], $this->group( $r['id'] )['invite_hash'], 'not rotated' );
		$this->assertNull( $this->group( $r['id'] )['invite_secret'], 'existing groups become legacy, not rotated' );
		$this->assertNotNull( jlife_challenges_group_for_invite( $r['invite_code'] ), 'the sent code still works' );
		$this->assertSame( 'legacy', jlife_challenges_starter_invite( $u, $r['id'] )['state'] );
		// Rerun: nothing changes.
		$row = $this->group( $r['id'] );
		update_option( 'jlife_challenges_db_version', $installed, false );
		jlife_challenges_maybe_upgrade();
		jlife_challenges_install_tables();
		$this->assertSame( $row, $this->group( $r['id'] ) );
	}

	/**
	 * Versions an upgrade starts from.
	 *
	 * @return array<string, array>
	 */
	public function installed_versions() {
		return array(
			'v14' => array( '14' ),
			'v15' => array( '15' ),
		);
	}

	// -----------------------------------------------------------------
	// Backfill from the rollover codes file, and re-encryption.
	// -----------------------------------------------------------------

	/**
	 * Write a codes file as rollover-groups writes it (BOM, header, rows).
	 *
	 * @param array $rows [ key, name, code ] rows.
	 * @return string Path.
	 */
	private function codes_file( $rows ) {
		$file = wp_tempnam( 'jlife-codes' );
		$h    = fopen( $file, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fwrite( $h, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $h, array( 'group_key', 'group_name', 'invite_code', 'join_link' ), ',', '"', '\\' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		foreach ( $rows as $row ) {
			fputcsv( $h, array( $row[0], $row[1], $row[2], 'https://example.test/join/?code=' . $row[2] ), ',', '"', '\\' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $file;
	}

	/**
	 * Backfill encrypts only codes whose hash matches, never rotates, audits counts only, and is rerunnable.
	 */
	public function test_backfill_from_codes_file() {
		$a = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Rolled A' );
		$b = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Rolled B' );
		$c = jlife_challenges_create_group( $this->u['organizer'], $this->campaign, 'Already' );
		$this->set_group( $a['id'], array( 'invite_secret' => null ) );
		$this->set_group( $b['id'], array( 'invite_secret' => null ) );
		$before = array(
			$a['id'] => $this->group( $a['id'] ),
			$b['id'] => $this->group( $b['id'] ),
			$c['id'] => $this->group( $c['id'] ),
		);
		$file   = $this->codes_file(
			array(
				array( 'k1', 'Rolled A', strtolower( $a['invite_code'] ) ),
				array( 'k2', 'Rolled B', 'WRONG234' ),
				array( 'k3', 'Already', $c['invite_code'] ),
			)
		);

		$this->assertWPError( jlife_challenges_backfill_invites( $this->u['a'], $file ), 'organizers only' );
		$dry = jlife_challenges_backfill_invites( $this->u['organizer'], $file, true );
		$this->assertSame( 1, $dry['stored'] );
		$this->assertNull( $this->group( $a['id'] )['invite_secret'], 'a dry run writes nothing' );

		$counts = jlife_challenges_backfill_invites( $this->u['organizer'], $file );
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertSame( 3, $counts['rows'] );
		$this->assertSame( 1, $counts['stored'] );
		$this->assertSame( 1, $counts['no_match'] );
		$this->assertSame( 1, $counts['already'] );
		$this->assertSame( 0, $counts['failed'] );
		$this->assertSame( $a['invite_code'], jlife_challenges_decrypt_invite( (string) $this->group( $a['id'] )['invite_secret'], $a['id'], $this->campaign ) );
		$this->assertNull( $this->group( $b['id'] )['invite_secret'] );
		foreach ( $before as $id => $row ) {
			$this->assertSame( $row['invite_hash'], $this->group( $id )['invite_hash'], 'never rotated' );
			$this->assertSame( $row['invite_expires'], $this->group( $id )['invite_expires'] );
		}
		$this->assertSame( $before[ $c['id'] ]['invite_secret'], $this->group( $c['id'] )['invite_secret'] );
		$audit = $this->audits( 'invite_backfill' );
		$this->assertCount( 1, $audit );
		$this->assertStringNotContainsString( $a['invite_code'], wp_json_encode( $audit ) );
		$this->assertStringNotContainsString( 'Rolled', wp_json_encode( $audit ) );

		$this->key = '';
		$this->assertWPError( jlife_challenges_backfill_invites( $this->u['organizer'], $this->codes_file( array() ) ), 'needs a ready key' );
	}

	/**
	 * Re-encryption under a new key keeps every code and is idempotent; secrets under neither key are counted, not touched.
	 */
	public function test_reencrypt_under_a_new_key() {
		$u   = $this->adult();
		$r   = jlife_challenges_start_group( $u, 'Mine' );
		$r2  = jlife_challenges_start_group( $u, 'Second' );
		$old = self::test_key();
		$this->set_group( $r2['id'], array( 'invite_secret' => 'v1:garbage' ) );
		$this->key = self::test_key( "\x03" );
		$this->assertNull( jlife_challenges_get_invite_for_starter( $u, $r['id'] ), 'unreadable before re-encryption' );
		$this->assertWPError( jlife_challenges_reencrypt_invites( $this->u['a'], $old ) );
		$counts = jlife_challenges_reencrypt_invites( $this->u['organizer'], $old );
		$this->assertSame( 3, $counts['reencrypted'], 'Mine and the two fixture groups' );
		$this->assertSame( 1, $counts['unreadable'] );
		$this->assertSame( $r['invite_code'], jlife_challenges_get_invite_for_starter( $u, $r['id'] ) );
		$this->assertSame( 'v1:garbage', $this->group( $r2['id'] )['invite_secret'] );
		$again = jlife_challenges_reencrypt_invites( $this->u['organizer'], $old );
		$this->assertSame( 0, $again['reencrypted'] );
		$this->assertSame( 3, $again['current'] );
		$this->assertStringNotContainsString( $r['invite_code'], wp_json_encode( $this->audits( 'invite_reencrypted' ) ) );
	}
}
