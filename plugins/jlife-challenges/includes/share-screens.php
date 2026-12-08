<?php
/**
 * Sharing screens (M7, #62): /share?day=dNNN and /group (and /group?g=ID).
 *
 * One share flow, two destinations: "Post to a group" (a stored snapshot of the
 * whole entry, #98, per group: a person in several groups posts to each one
 * separately) and "Send to a chat" (the phone's share sheet or copy; nothing
 * stored). Never automatic, never scored. The SOAP form's one box per group is
 * the quick way to the first destination; this page is where a post is
 * previewed, updated or removed. A solo reader has no group to post to and is
 * offered "Have a code? Join a group" instead.
 *
 * Below the day's groups, "Groups you left" lists the author's old shares in
 * groups they are no longer in, each removable (D18). "Start a group", leaving a
 * group and a new invite code are on /group (#112 part 2).
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Act on one group's post for the shared entry: "post-<group id>" or
 * "remove-<group id>". Only a group the author is in (one of the view's
 * destinations) can be acted on; anything else is denied like "not found".
 *
 * @param int    $user_id Author.
 * @param array  $view    Share view (see jlife_challenges_share_view()).
 * @param string $action  post-<id> or remove-<id>.
 * @return true|WP_Error
 */
function jlife_challenges_share_group_action( $user_id, $view, $action ) {
	if ( 1 !== preg_match( '/^(post|remove)-(\d+)$/', (string) $action, $m ) ) {
		return jlife_challenges_denied();
	}
	$group_id = (int) $m[2];
	foreach ( (array) ( $view['destinations'] ?? array() ) as $dest ) {
		if ( (int) $dest['group_id'] !== $group_id ) {
			continue;
		}
		if ( 'remove' === $m[1] ) {
			return $dest['share'] ? jlife_challenges_unshare( $user_id, (int) $dest['share']['id'] ) : jlife_challenges_denied();
		}
		$r = jlife_challenges_share( $user_id, (int) $view['entry']['id'], $group_id );
		return is_wp_error( $r ) ? $r : true;
	}
	return jlife_challenges_denied();
}

/**
 * Handle a share-page POST (post or remove, for one group). Redirects on success.
 *
 * @param int   $user_id Author.
 * @param array $view    Share view.
 * @return string Error message.
 */
function jlife_challenges_handle_share_post( $user_id, $view ) {
	$action = isset( $_POST['jl_share_action'] ) ? sanitize_key( wp_unslash( $_POST['jl_share_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
	$back   = add_query_arg( 'day', $view['day_key'], home_url( '/share/' ) );
	$r      = jlife_challenges_share_group_action( $user_id, $view, $action );
	if ( true === $r ) {
		$flag = 0 === strpos( $action, 'remove-' ) ? 'removed' : 'posted';
		wp_safe_redirect( add_query_arg( $flag, (int) substr( $action, strpos( $action, '-' ) + 1 ), $back ) );
		exit;
	}
	return $r->get_error_message();
}

/**
 * "Have a code? Join a group": a signed-in person enters another group's code
 * (up to the limit). Posts to /group.
 *
 * @param string $error Error from the last try.
 * @return string
 */
function jlife_challenges_join_prompt( $error = '' ) {
	return '<section id="jl-join-group" class="jl-join"><h2>' . esc_html__( 'Have an invitation code? Join a group', 'jlife-challenges' ) . '</h2>'
		. '<p>' . esc_html__( 'Groups are optional. Entries you wrote before joining stay private unless you choose to share them.', 'jlife-challenges' ) . '</p>'
		. ( '' !== $error ? '<p class="jl-err" role="alert">' . esc_html( $error ) . '</p>' : '' )
		. '<form method="post" action="' . esc_url( home_url( '/group/' ) ) . '">' . wp_nonce_field( 'jlife_join_group', '_jlife_join', true, false )
		. '<label for="jl-invite">' . esc_html__( 'Group invitation code (letters and numbers)', 'jlife-challenges' ) . '</label>'
		. '<input id="jl-invite" type="text" name="jl_invite_code" autocapitalize="characters" autocomplete="off" required>'
		. '<button type="submit" class="jl-button">' . esc_html__( 'Join a group', 'jlife-challenges' ) . '</button></form></section>';
}

/**
 * The /share page body for a shareable day: preview, one section per group
 * (post, update, remove), the chat destination; for a solo reader, the join
 * prompt in place of the groups.
 *
 * @param array  $view  Share view (active, shareable).
 * @param string $error Error message from the last action.
 * @return string Escaped HTML.
 */
function jlife_challenges_share_body( $view, $error = '' ) {
	/* translators: %d: day number. */
	$body = '<h1>' . esc_html( sprintf( __( 'Share Day %d', 'jlife-challenges' ), $view['index'] ) ) . '</h1>'
		. '<p>' . esc_html( ! empty( $view['ahead'] ) ? __( 'Scheduling is optional and never changes your points. Your group cannot see anything until the reading day opens. It shares your whole entry, including your prayer.', 'jlife-challenges' ) : __( 'Sharing is optional and never changes your points. It shares your whole entry, including your prayer.', 'jlife-challenges' ) ) . '</p>';

	$ahead = ! empty( $view['ahead'] );

	$dests = (array) ( $view['destinations'] ?? array() );
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags after a redirect; names come only from the viewer's own groups.
	$names = array_column( $dests, 'group_name', 'group_id' );
	if ( '' === $error && isset( $_GET['posted'] ) && isset( $names[ (int) $_GET['posted'] ] ) ) {
		/* translators: %s: group name. */
		$body .= '<p class="jl-ok" role="status">' . esc_html( sprintf( $ahead ? __( 'Scheduled for %s.', 'jlife-challenges' ) : __( 'Posted to %s.', 'jlife-challenges' ), $names[ (int) $_GET['posted'] ] ) ) . ' <a href="' . esc_url( add_query_arg( 'g', (int) $_GET['posted'], home_url( '/group/' ) ) ) . '">' . esc_html__( 'See My Group', 'jlife-challenges' ) . '</a></p>';
	} elseif ( '' === $error && isset( $_GET['removed'] ) && isset( $names[ (int) $_GET['removed'] ] ) ) {
		/* translators: %s: group name. */
		$body .= '<p class="jl-ok" role="status">' . esc_html( sprintf( __( 'Removed from %s. Your SOAP and points are unchanged.', 'jlife-challenges' ), $names[ (int) $_GET['removed'] ] ) ) . '</p>';
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( '' !== $error ) {
		$body .= '<p class="jl-err" role="alert">' . esc_html( $error ) . '</p>';
	}

	// The exact text, then the destinations.
	$chat = jlife_challenges_chat_text( $view );
	$form = '<form method="post" class="jl-share" id="jl-share-form">' . wp_nonce_field( 'jlife_share_' . $view['day_key'], '_jlife_share', true, false )
		. '<h2>' . esc_html__( '1. Preview', 'jlife-challenges' ) . '</h2>'
		. '<pre class="jl-preview" id="jl-preview" aria-live="polite">' . esc_html( $chat ) . '</pre>'
		. '<h2>' . esc_html__( '2. Share it', 'jlife-challenges' ) . '</h2>';

	// Destination 1: each group, on its own.
	foreach ( $dests as $d ) {
		$gid   = (int) $d['group_id'];
		$name  = (string) $d['group_name'];
		$form .= '<section class="jl-dest"><h3>' . esc_html( $name ) . '</h3>';
		if ( 'guardian' === $d['post_block'] ) {
			$form .= '<p>' . esc_html__( 'Posting to this group starts once a parent or guardian has agreed.', 'jlife-challenges' ) . '</p>';
		} elseif ( 'hidden' === $d['post_block'] ) {
			/* translators: %s: reason given by the organizer. */
			$form .= '<p>' . esc_html( sprintf( __( 'An organizer hid this post from this group: %s', 'jlife-challenges' ), (string) $d['share']['hidden_reason'] ) ) . '</p>';
		} else {
			$form .= '<p>' . esc_html(
				jlife_challenges_share_dest_text( $d, $view )
			) . '</p>'
				. '<button type="submit" name="jl_share_action" value="post-' . esc_attr( (string) $gid ) . '" class="jl-button jl-primary">'
				. esc_html( sprintf( jlife_challenges_share_button_text( $d, $ahead ), $name ) ) . '</button>';
		}
		if ( $d['share'] ) {
			/* translators: %s: group name. */
			$form .= '<button type="submit" name="jl_share_action" value="remove-' . esc_attr( (string) $gid ) . '" class="jl-button" formnovalidate>' . esc_html( sprintf( $ahead ? __( 'Withdraw from %s', 'jlife-challenges' ) : __( 'Remove from %s', 'jlife-challenges' ), $name ) ) . '</button>';
		}
		$form .= '</section>';
	}

	// Destination 2: an existing chat (nothing is stored). Not offered before the day opens (#209).
	$form .= $ahead ? '</form>' : '<section class="jl-dest"><h3>' . esc_html__( 'Send to a chat', 'jlife-challenges' ) . '</h3>'
		. '<p>' . esc_html__( 'Opens your phone\'s share menu (Messages, Messenger, Zalo…). The link only opens the day\'s reading.', 'jlife-challenges' ) . '</p>'
		. '<button type="button" class="jl-button" id="jl-chat" hidden>' . esc_html__( 'Send to a chat…', 'jlife-challenges' ) . '</button>'
		. '<button type="button" class="jl-button" id="jl-copy" hidden>' . esc_html__( 'Copy text', 'jlife-challenges' ) . '</button>'
		. '<p class="jl-saved" id="jl-copied" aria-live="polite"></p>'
		. '<noscript><p>' . esc_html__( 'Select and copy the preview text above.', 'jlife-challenges' ) . '</p></noscript></section></form>';

	$data  = array(
		'text'   => $chat,
		'copied' => __( 'Copied. Paste it into your chat.', 'jlife-challenges' ),
	);
	$body .= '<div id="jl-share-data" data-share="' . esc_attr( (string) wp_json_encode( $data ) ) . '"></div>' . $form;
	if ( ! $dests ) {
		$body .= jlife_challenges_join_prompt();
	}
	return $body;
}

/**
 * "Groups you left" on /share (D18): the author's own old shares in groups they
 * are no longer in, each with a Remove button. What they shared stays visible to
 * that group until they remove it. Empty (no section) when there is nothing.
 *
 * @param int $user_id Author.
 * @return string Escaped HTML.
 */
function jlife_challenges_left_groups_section( $user_id ) {
	$pc = jlife_challenges_participant_campaign( $user_id );
	if ( ! $pc ) {
		return '';
	}
	$rows = jlife_challenges_left_group_shares( $user_id, (int) $pc['campaign']['id'] );
	$flag = isset( $_GET['removed_old'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag after a redirect.
		? '<p class="jl-ok" role="status">' . esc_html__( 'Removed. Your SOAP and points are unchanged.', 'jlife-challenges' ) . '</p>'
		: '';
	if ( ! $rows ) {
		return '' === $flag ? '' : '<section class="jl-left">' . $flag . '</section>';
	}
	$out = '<section class="jl-left"><h2>' . esc_html__( 'Groups you left', 'jlife-challenges' ) . '</h2>' . $flag
		. '<p>' . esc_html__( 'You can no longer see these groups. What you shared there is still visible to their members until you remove it. Removing a post does not change your SOAP or points.', 'jlife-challenges' ) . '</p>'
		. '<form method="post">' . wp_nonce_field( 'jlife_unshare_old', '_jlife_unshare', true, false ) . '<ul class="jl-passages">';
	foreach ( $rows as $r ) {
		/* translators: 1: group name, 2: day number. */
		$label = sprintf( __( '%1$s · Day %2$d', 'jlife-challenges' ), '' !== $r['group_name'] ? $r['group_name'] : __( 'A group', 'jlife-challenges' ), (int) $r['index'] );
		$out  .= '<li><strong>' . esc_html( $label ) . '</strong>'
			. ( 'hidden' === $r['status'] ? ' · ' . esc_html__( 'hidden by an organizer', 'jlife-challenges' ) : '' )
			. '<button type="submit" name="jl_unshare_old" value="' . esc_attr( (string) $r['id'] ) . '" class="jl-button" formnovalidate>' . esc_html__( 'Remove my post', 'jlife-challenges' ) . '</button></li>';
	}
	return $out . '</ul></form></section>';
}

/**
 * Handle a "Remove my post" POST from "Groups you left". Only the author's own
 * shares in groups they are no longer in can be removed this way. Redirects.
 *
 * @param int $user_id Author.
 * @return string Error message ('' when there was no attempt).
 */
function jlife_challenges_handle_old_share_post( $user_id ) {
	if ( ! isset( $_POST['jl_unshare_old'] ) ) {
		return '';
	}
	check_admin_referer( 'jlife_unshare_old', '_jlife_unshare' );
	$share_id = absint( wp_unslash( $_POST['jl_unshare_old'] ) );
	$pc       = jlife_challenges_participant_campaign( $user_id );
	$allowed  = $pc ? array_map( 'intval', array_column( jlife_challenges_left_group_shares( $user_id, (int) $pc['campaign']['id'] ), 'id' ) ) : array();
	$r        = in_array( $share_id, $allowed, true ) ? jlife_challenges_unshare( $user_id, $share_id ) : jlife_challenges_denied();
	if ( is_wp_error( $r ) ) {
		return $r->get_error_message();
	}
	$day = isset( $_GET['day'] ) ? sanitize_key( wp_unslash( $_GET['day'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only day selector; the nonce was checked above.
	wp_safe_redirect(
		add_query_arg(
			array_filter(
				array(
					'day'         => $day,
					'removed_old' => 1,
				)
			),
			home_url( '/share/' )
		)
	);
	exit;
}

/**
 * /share?day=d###
 */
function jlife_challenges_screen_share() {
	$user_id = jlife_challenges_require_participant();
	$old_err = jlife_challenges_handle_old_share_post( $user_id );
	jlife_challenges_handle_left_encourage_post( $user_id ); // Redirects when it acts (#298).
	jlife_challenges_handle_left_reply_post( $user_id ); // Likewise (#298 Slice 2).
	$left = ( '' !== $old_err ? '<p class="jl-err" role="alert">' . esc_html( $old_err ) . '</p>' : '' ) . jlife_challenges_left_groups_section( $user_id ) . jlife_challenges_left_encourage_section( $user_id ) . jlife_challenges_left_reply_section( $user_id );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only day selector.
	$day_key = isset( $_GET['day'] ) ? sanitize_key( wp_unslash( $_GET['day'] ) ) : null;
	$view    = jlife_challenges_share_view( $user_id, $day_key );
	$none    = jlife_challenges_render_no_day( $view );
	if ( null !== $none ) {
		jlife_challenges_send_page( __( 'Share', 'jlife-challenges' ), $none . $left, 'group' );
	}
	if ( ! $view['shareable'] ) {
		/* translators: %d: day number. */
		$body = '<h1>' . esc_html( sprintf( __( 'Share Day %d', 'jlife-challenges' ), $view['index'] ) ) . '</h1>'
			. '<p>' . esc_html__( 'Write your SOAP for this day first, then you can share it.', 'jlife-challenges' ) . '</p>'
			. '<a class="jl-button jl-primary" href="' . esc_url( jlife_challenges_screen_url( 'soap', $view['day_key'] ) ) . '">' . esc_html__( 'Go to my SOAP', 'jlife-challenges' ) . '</a>';
		jlife_challenges_send_page( __( 'Share', 'jlife-challenges' ), $body . $left, 'group' );
	}

	$error = '';
	if ( isset( $_POST['jl_share_action'] ) ) {
		check_admin_referer( 'jlife_share_' . $view['day_key'], '_jlife_share' );
		$error = jlife_challenges_handle_share_post( $user_id, $view );
	}
	jlife_challenges_send_page( __( 'Share', 'jlife-challenges' ), jlife_challenges_share_body( $view, $error ) . $left, 'group', 'share' );
}

/**
 * How long a group's invite code works, from what is actually stored (#330):
 * "while this Marathon is open" only when the code really lasts to the end of
 * the campaign's last day (campaign timezone), otherwise the exact last day.
 * Nothing when the group, its expiry or its campaign is unknown, so the page
 * never promises more than the stored expiry.
 *
 * @param int $group_id Group.
 * @return string Escaped HTML paragraph, or ''.
 */
function jlife_challenges_invite_validity_html( $group_id ) {
	$group    = $group_id > 0 ? jlife_challenges_get_group( $group_id ) : null;
	$campaign = $group ? jlife_challenges_get_campaign( (int) $group['campaign_id'] ) : null;
	if ( ! $group || ! $campaign || empty( $group['invite_expires'] ) ) {
		return '';
	}
	try {
		$tz    = new DateTimeZone( (string) ( $campaign['timezone'] ?? 'UTC' ) );
		$until = ( new DateTimeImmutable( (string) $group['invite_expires'], new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
	} catch ( Exception $e ) {
		return '';
	}
	$last = $until->format( 'Y-m-d' );
	// A code that ends at the last second of a day works through that day; one that ends earlier, only through the day before.
	if ( '23:59:59' !== $until->format( 'H:i:s' ) ) {
		$last = $until->modify( '-1 day' )->format( 'Y-m-d' );
	}
	$date = jlife_challenges_format_date( $last );
	if ( (string) ( $campaign['end_date'] ?? '' ) === $last ) {
		/* translators: %s: the campaign's last day. */
		return '<p>' . esc_html( sprintf( __( 'The invitation code works while this Marathon is open, through %s.', 'jlife-challenges' ), $date ) ) . '</p>';
	}
	/* translators: %s: the last day the code works. */
	return '<p>' . esc_html( sprintf( __( 'The invitation code works through %s.', 'jlife-challenges' ), $date ) ) . '</p>';
}

/**
 * The invite code and link with the share button (#330 PR 1a: Web Share where
 * the browser has it, otherwise Copy buttons; plain text without JavaScript).
 * Used after "Start a group" (on /group and on /join), after a new code, and
 * on later visits to My Group by the group's starter (#330 PR 2) and other
 * active members (#372). How long the code works comes only from its stored
 * expiry (jlife_challenges_invite_validity_html()). When the code is stored
 * retrievably (an encrypted copy that opens to this very code) the text says
 * it stays the same until a new one is made (a member is told who can make
 * one, since they cannot); otherwise this is the only time it can be shown.
 *
 * @param string $group_name Group name (the person's own group).
 * @param string $code       The plain code.
 * @param int    $group_id   The group (its stored expiry and copy). 0: no expiry line, treated as shown once.
 * @param bool   $member     The viewer is a member who is not the group's starter.
 * @return string Escaped HTML, including the copy script.
 */
function jlife_challenges_invite_reveal_html( $group_name, $code, $group_id = 0, $member = false ) {
	$link = add_query_arg( 'code', $code, home_url( '/join/' ) );
	if ( 0 === strpos( determine_locale(), 'vi' ) ) {
		// A group started in Vietnamese shares a Vietnamese link: the join form opens in Vietnamese (#222).
		$link = add_query_arg( 'lang', 'vi', $link );
	}
	$base = plugins_url( 'assets/', dirname( __DIR__ ) . '/jlife-challenges.php' );
	$kept = jlife_challenges_invite_is_retrievable( (int) $group_id, $code );
	/* translators: 1: group name, 2: invite code. The invite link is sent separately as the share URL. */
	$share_text = sprintf( __( 'Join my group "%1$s" in the Bible Marathon. Group invitation code (letters and numbers): %2$s', 'jlife-challenges' ), $group_name, $code );
	$kept_text  = $member
		? __( 'Send this link or invitation code only to people you want in this group. It stays the same unless the group starter or an organizer makes a new one. You can find it again on My Group.', 'jlife-challenges' )
		: __( 'Send this link or invitation code only to people you want in this group. It stays the same until you make a new one. You can find it again on My Group.', 'jlife-challenges' );
	/* translators: %s: group name. */
	return '<section class="jl-invite"><h2>' . esc_html( sprintf( __( 'Invite people to %s', 'jlife-challenges' ), $group_name ) ) . '</h2>'
		. '<p>' . esc_html__( 'Group invitation code', 'jlife-challenges' ) . '</p>'
		. '<p class="jl-code" style="font-size:1.6rem;font-weight:700;letter-spacing:.15em;margin:.25rem 0">' . esc_html( $code ) . '</p>'
		. '<button type="button" class="jl-button" data-copy="' . esc_attr( $code ) . '" data-done="' . esc_attr__( 'Copied.', 'jlife-challenges' ) . '" hidden>' . esc_html__( 'Copy the code', 'jlife-challenges' ) . '</button>'
		. '<p>' . esc_html__( 'Invite link', 'jlife-challenges' ) . '</p>'
		. '<p class="jl-link" style="word-break:break-all">' . esc_html( $link ) . '</p>'
		. '<button type="button" class="jl-button" data-copy="' . esc_attr( $link ) . '" data-done="' . esc_attr__( 'Copied.', 'jlife-challenges' ) . '" hidden>' . esc_html__( 'Copy the link', 'jlife-challenges' ) . '</button>'
		. '<button type="button" class="jl-button" data-share-text="' . esc_attr( $share_text ) . '" data-share-url="' . esc_attr( $link ) . '" hidden>' . esc_html__( 'Invite someone', 'jlife-challenges' ) . '</button>'
		. '<p class="jl-saved" id="jl-copied" aria-live="polite"></p>'
		. jlife_challenges_invite_validity_html( (int) $group_id )
		. '<p>' . ( $kept
			? esc_html( $kept_text )
			: esc_html__( 'This is the only time we show the invitation code. Send it only to people you want in your group. If you lose it, you can reset it from My Group: the old code then stops working.', 'jlife-challenges' ) ) . '</p></section>'
		. '<script src="' . esc_url( $base . 'invite.js?v=4' ) . '"></script>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- standalone page without wp_footer.
}

/**
 * "Start a group" (adults only): a name, then the code and link are shown once.
 * Posts to /group. A fresh token makes a reload or a double tap harmless.
 *
 * @param string $error Error from the last try.
 * @param string $name  Name to keep in the field.
 * @return string
 */
function jlife_challenges_start_form( $error = '', $name = '' ) {
	return '<section id="jl-start-group" class="jl-join jl-start"><h2>' . esc_html__( 'Start a group', 'jlife-challenges' ) . '</h2>'
		. '<p>' . esc_html__( 'Name a group, then share its invitation code (letters and numbers) with friends or the people you mentor. Only its members and the organizers can see the name. Starting a group gives you no extra view of anyone\'s SOAP or progress.', 'jlife-challenges' ) . '</p>'
		. ( '' !== $error ? '<p class="jl-err" role="alert">' . esc_html( $error ) . '</p>' : '' )
		. '<form method="post" action="' . esc_url( home_url( '/group/' ) ) . '">' . wp_nonce_field( 'jlife_group_manage', '_jlife_group', true, false )
		. '<input type="hidden" name="jl_group_action" value="start"><input type="hidden" name="jl_start_token" value="' . esc_attr( wp_generate_password( 16, false ) ) . '">'
		. '<label for="jl-group-name">' . esc_html__( 'Group name', 'jlife-challenges' ) . '</label>'
		. '<input id="jl-group-name" type="text" name="jl_group_name" value="' . esc_attr( $name ) . '" maxlength="' . (int) JLIFE_CHALLENGES_GROUP_NAME_MAX . '" autocomplete="off" required>'
		. '<button type="submit" class="jl-button">' . esc_html__( 'Start a group', 'jlife-challenges' ) . '</button></form></section>';
}

/**
 * The invite section for the selected group on My Group (#330 PR 2; every
 * active member since #372). Routine inviting lives here: the group's current
 * code and link, to share or copy (jlife_challenges_member_invite()). Making a
 * new code is not offered here when the code can be shown: that lives in My
 * Marathon > Settings. When the current code cannot be shown (made before
 * PR 2, unreadable, no longer matching after a salt rotation, no key, revoked
 * or expired) only the starter gets a link to the confirm page; other members
 * are told who can help. Viewing never changes anything.
 *
 * The section's ID is the target of the invite icon beside the group name.
 *
 * @param array $view Group view (state ok).
 * @return string Escaped HTML ('' when the viewer gets no section: denied, or the campaign takes no new members).
 */
function jlife_challenges_group_invite_html( $view ) {
	$gid     = (int) $view['group_id'];
	$user_id = (int) ( $view['user_id'] ?? get_current_user_id() );
	$r       = jlife_challenges_member_invite( $user_id, $gid );
	if ( 'denied' === $r['state'] || 'closed' === $r['state'] ) {
		return '';
	}
	$open    = '<div class="jl-invite-target" id="' . esc_attr( jlife_challenges_invite_anchor( $gid ) ) . '" tabindex="-1">';
	$starter = jlife_challenges_is_group_starter( $user_id, $gid );
	if ( 'ok' === $r['state'] ) {
		return $open . jlife_challenges_invite_reveal_html( (string) $view['group_name'], $r['code'], $gid, ! $starter ) . '</div>';
	}
	/* translators: %s: group name. */
	$heading = '<h2>' . esc_html( sprintf( __( 'Invite people to %s', 'jlife-challenges' ), (string) $view['group_name'] ) ) . '</h2>';
	if ( ! $starter ) {
		return $open . $heading . '<p>' . esc_html__( 'We can\'t share an invitation for this group right now. The group starter or an organizer can help.', 'jlife-challenges' ) . '</p></div>';
	}
	$texts = array(
		'legacy'      => __( 'We can\'t show this group\'s current invitation code again, but it still works. To get a link you can share any time, make a new one; the old code then stops working.', 'jlife-challenges' ),
		'unreadable'  => __( 'We can\'t show this group\'s current invitation code again, but it still works. To get a link you can share any time, make a new one; the old code then stops working.', 'jlife-challenges' ),
		'mismatch'    => __( 'This group\'s invitation code no longer works, so links and codes you sent before won\'t let anyone join. Make a new one to invite people.', 'jlife-challenges' ),
		'unavailable' => __( 'You started this group, so you can make a new invitation code. We cannot show the current one again. Making a new one stops the old one working.', 'jlife-challenges' ),
		'none'        => __( 'This group has no working invitation code right now. Make a new one to invite people.', 'jlife-challenges' ),
		'expired'     => __( 'This group has no working invitation code right now. Make a new one to invite people.', 'jlife-challenges' ),
	);
	$base  = add_query_arg( 'g', $gid, home_url( '/group/' ) );
	return $open . $heading . '<p>' . esc_html( $texts[ $r['state'] ] ) . '</p>'
		. '<a class="jl-button" href="' . esc_url( add_query_arg( 'confirm', 'reset', $base ) ) . '">' . esc_html__( 'Make a new invitation code', 'jlife-challenges' ) . '</a></div>';
}

/**
 * The element ID of one group's invite section.
 *
 * @param int $group_id Group.
 * @return string
 */
function jlife_challenges_invite_anchor( $group_id ) {
	return 'jl-invite-group-' . (int) $group_id;
}

/**
 * The selected group's name line: name, member count (#360) and, when the page
 * has an invite section, a person-plus link to it (#372). The name truncates;
 * tapping it (a native disclosure, so no script is needed) shows it in full.
 * assets/invite.js turns the icon's tap into the phone's share sheet where
 * there is one; without it the icon is a plain link to the section.
 *
 * @param array $view       Group view (state ok).
 * @param bool  $has_invite The page renders this group's invite section.
 * @return string Escaped HTML ('' without a group name).
 */
function jlife_challenges_group_head_html( $view, $has_invite ) {
	if ( '' === (string) $view['group_name'] ) {
		return '';
	}
	$icon = '';
	if ( $has_invite ) {
		$label = __( 'Invite someone', 'jlife-challenges' );
		$icon  = '<a class="jl-invite-icon" href="#' . esc_attr( jlife_challenges_invite_anchor( (int) $view['group_id'] ) ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">'
			. '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0M19 8v6M16 11h6"/></svg></a>';
	}
	return '<div class="jl-group-head"><details class="jl-group-name"><summary>' . esc_html( (string) $view['group_name'] ) . '</summary></details>'
		. jlife_challenges_member_count_html( (int) $view['member_count'] ) . $icon . '</div>';
}

/**
 * The controls for one group: its invite section and Leave.
 *
 * @param array  $view   Group view (state ok).
 * @param string $invite The invite section (jlife_challenges_group_invite_html()).
 * @return string
 */
function jlife_challenges_group_controls( $view, $invite ) {
	$base = add_query_arg( 'g', (int) $view['group_id'], home_url( '/group/' ) );
	return '<section class="jl-manage">' . $invite
		. '<a class="jl-button" href="' . esc_url( add_query_arg( 'confirm', 'leave', $base ) ) . '">' . esc_html__( 'Leave this group', 'jlife-challenges' ) . '</a></section>';
}

/**
 * My Marathon > Settings: the groups the person started, each linking to the
 * existing confirm page for a new invite code (#330 PR 2, owner decision:
 * exceptional replacement lives here, collapsed, with an explicit group). No
 * new handler: the link opens /group?g=ID&confirm=reset, which checks the
 * starter again. Only active groups the person is the active starter of.
 *
 * @param int $user_id     Participant.
 * @param int $campaign_id Campaign.
 * @return string Escaped HTML ('' when they started none).
 */
function jlife_challenges_started_groups_html( $user_id, $campaign_id ) {
	$items = '';
	foreach ( jlife_challenges_active_memberships( (int) $campaign_id, (int) $user_id ) as $m ) {
		if ( 'starter' !== $m['role'] || ! jlife_challenges_is_group_starter( (int) $user_id, (int) $m['group_id'] ) ) {
			continue;
		}
		$url = add_query_arg(
			array(
				'g'       => (int) $m['group_id'],
				'confirm' => 'reset',
			),
			home_url( '/group/' )
		);
		/* translators: %s: group name. */
		$items .= '<li><a href="' . esc_url( $url ) . '">' . esc_html( sprintf( __( 'Make a new invitation code for %s', 'jlife-challenges' ), (string) $m['name'] ) ) . '</a></li>';
	}
	if ( '' === $items ) {
		return '';
	}
	return '<details class="jl-started-groups"><summary>' . esc_html__( 'Groups you started', 'jlife-challenges' ) . '</summary>'
		. '<p>' . esc_html__( 'To invite people, share the group\'s link from My Group. Make a new invitation code only if an invitation reached the wrong people: links and codes you already sent for that group will stop working.', 'jlife-challenges' ) . '</p>'
		. '<ul>' . $items . '</ul></details>';
}

/**
 * The "are you sure" page for leaving a group or making a new code. Works
 * without JavaScript: the buttons are an ordinary form.
 *
 * @param array  $view Group view (state ok).
 * @param string $what leave|reset.
 * @return string
 */
function jlife_challenges_group_confirm( $view, $what ) {
	$gid   = (int) $view['group_id'];
	$back  = add_query_arg( 'g', $gid, home_url( '/group/' ) );
	$token = '';
	if ( 'reset' === $what ) {
		/* translators: %s: group name. */
		$title = sprintf( __( 'Make a new invitation code for %s?', 'jlife-challenges' ), $view['group_name'] );
		$text  = 'ready' === jlife_challenges_invite_key_status()
			? __( 'Links and invitation codes you already sent for this group will stop working. People already in the group stay in it.', 'jlife-challenges' )
			: __( 'The old invitation code and link will stop working. People already in the group stay in it. We will show the new code once.', 'jlife-challenges' );
		$go    = __( 'Make a new code', 'jlife-challenges' );
		// One token per form (#330 PR 2): posting the same form again, e.g. a reload, never makes a second code.
		$token = '<input type="hidden" name="jl_reset_token" value="' . esc_attr( wp_generate_password( 16, false ) ) . '">';
	} else {
		/* translators: %s: group name. */
		$title = sprintf( __( 'Leave %s?', 'jlife-challenges' ), $view['group_name'] );
		$text  = __( 'You will no longer see what this group shares, and you will not be able to post to it. What you already shared stays visible to the group unless you remove it; you can do that from the Share page. Your SOAP entries and points do not change. You can join again with an invitation code.', 'jlife-challenges' );
		$go    = __( 'Leave this group', 'jlife-challenges' );
	}
	return '<section class="jl-confirm"><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $text ) . '</p>'
		. '<form method="post" action="' . esc_url( home_url( '/group/' ) ) . '">' . wp_nonce_field( 'jlife_group_manage', '_jlife_group', true, false )
		. '<input type="hidden" name="jl_group_action" value="' . esc_attr( $what ) . '"><input type="hidden" name="jl_group_id" value="' . esc_attr( (string) $gid ) . '">' . $token
		. '<div class="jl-actions"><a class="jl-button" href="' . esc_url( $back ) . '">' . esc_html__( 'Cancel', 'jlife-challenges' ) . '</a>'
		. '<button type="submit" class="jl-button jl-primary">' . esc_html( $go ) . '</button></div></form></section>';
}

/**
 * The group feed as one collapsible section per Marathon reading day (#203).
 * Posts are grouped by their reading-day key (never the posting date), in the
 * order the feed already has: newest day first, then newest message first. Only
 * the first (newest) day is open. Native details/summary, so it works without
 * JavaScript and for screen readers. The sections sit in one div.jl-group-feed
 * carrying the See more / See less labels; a day whose rows have two or more
 * distinct authors (day_clamp, computed in jlife_challenges_group_view()) gets
 * data-jl-clamp="1" so assets/see-more.js may collapse its long posts (#308).
 *
 * @param array $posts Feed rows from jlife_challenges_group_view() (day_key, index, refs, author, body, mine, day_clamp).
 * @return string Escaped HTML ('' for an empty feed).
 */
function jlife_challenges_group_days_html( $posts ) {
	$days = array();
	foreach ( $posts as $p ) {
		$days[ (string) $p['day_key'] ][] = $p;
	}
	$out  = '';
	$open = true;
	foreach ( $days as $day_posts ) {
		$first = $day_posts[0];
		if ( '' !== (string) $first['refs'] ) {
			/* translators: 1: day number, 2: Bible references. */
			$label = sprintf( __( 'Day %1$d · %2$s', 'jlife-challenges' ), (int) $first['index'], $first['refs'] );
		} else {
			/* translators: %d: day number. */
			$label = sprintf( __( 'Day %d', 'jlife-challenges' ), (int) $first['index'] );
		}
		// A day is also open when it holds the post someone just replied under, so the page lands on it (#298).
		$asked = (bool) array_filter( $day_posts, static fn( $p ) => ! empty( $p['replies']['open'] ) );
		// Long posts in a day with two or more distinct original authors collapse behind See more (#308); only this flag reaches the markup.
		$clamp = ! empty( $first['day_clamp'] );
		$out  .= '<details class="jl-day-group"' . ( $open || $asked ? ' open' : '' ) . ( $clamp ? ' data-jl-clamp="1"' : '' ) . '><summary>' . esc_html( $label ) . '</summary>';
		foreach ( $day_posts as $p ) {
			$out .= jlife_challenges_group_post_html( $p );
		}
		$out .= '</details>';
		$open = false;
	}
	if ( '' === $out ) {
		return '';
	}
	// One wrapper carries the localized disclosure labels for assets/see-more.js (#308).
	return '<div class="jl-group-feed" data-more="' . esc_attr__( 'See more', 'jlife-challenges' ) . '" data-less="' . esc_attr__( 'See less', 'jlife-challenges' ) . '">' . $out . '</div>';
}

/**
 * The frozen photo copy of a share (#244): a small thumbnail that opens full size.
 * Both addresses are the access-checked /photo/ route, so only current members of
 * the group (and the author) can open them; the thumbnail loads lazily so a long
 * feed does not fetch every photo at once.
 *
 * @param int $photo_id Photo copy ID (0 = none).
 * @return string Escaped HTML.
 */
function jlife_challenges_shared_photo_html( $photo_id ) {
	if ( $photo_id < 1 ) {
		return '';
	}
	return '<p class="jl-post-photo"><a href="' . esc_url( jlife_challenges_photo_url( $photo_id ) ) . '" target="_blank" rel="noopener"><img class="jl-photo-img" loading="lazy" src="' . esc_url( jlife_challenges_photo_url( $photo_id, true ) ) . '" alt="' . esc_attr__( 'Shared handwritten reflection (opens full size)', 'jlife-challenges' ) . '"></a></p>';
}

/**
 * One shared message card.
 *
 * @param array $p Feed row.
 * @return string Escaped HTML.
 */
function jlife_challenges_group_post_html( $p ) {
	/* translators: 1: first name, 2: day number. */
	$meta   = sprintf( __( '%1$s · Day %2$d', 'jlife-challenges' ), $p['author'], (int) $p['index'] );
	$leader = ! empty( $p['leader'] );
	// With Reply on, a post whose content changed after it was shared says so and when: replies stay under it (#298, owner decision 2).
	$edited = isset( $p['replies'] ) && '' !== (string) ( $p['edited'] ?? '' ) ? jlife_challenges_feed_time_html( (string) $p['edited'], (string) ( $p['timezone'] ?? '' ) ) : '';
	$out    = '<article id="jl-post-' . (int) ( $p['id'] ?? 0 ) . '" class="jl-post' . ( $p['mine'] ? ' jl-mine' : '' ) . ( $leader ? ' jl-leader-post' : '' ) . '">'
		. ( $leader ? '<p class="jl-leader-label">' . esc_html__( 'Group starter', 'jlife-challenges' ) . '</p>' : '' )
		. '<p class="jl-post-meta"><strong>' . esc_html( $meta ) . '</strong>'
		. ( '' !== $p['refs'] ? ' · ' . esc_html( $p['refs'] ) : '' )
		/* translators: %s: date and time the post was last edited. */
		. ( '' !== $edited ? ' · <span class="jl-edited">' . sprintf( esc_html__( 'Edited %s', 'jlife-challenges' ), $edited ) . '</span>' : '' ) . '</p>'
		. ( '' !== trim( (string) $p['body'] ) ? '<p id="jl-body-' . (int) ( $p['id'] ?? 0 ) . '" class="jl-excerpt">' . jlife_challenges_linkify_text( (string) $p['body'] ) . '</p>' : '' )
		. jlife_challenges_shared_photo_html( (int) ( $p['photo_id'] ?? 0 ) )
		. jlife_challenges_encourage_html( $p )
		. jlife_challenges_replies_html( $p );
	if ( ! $p['mine'] && empty( $p['closed'] ) ) {
		// Offered whatever the Reply and Encourage switches, until the campaign closes (#298, owner 2026-11-30). It carries the posting and version seen, so a report never lands on a replacement.
		$out .= jlife_challenges_report_html( 'share', (int) ( $p['id'] ?? 0 ), (int) ( $p['incarnation'] ?? 0 ), (string) ( $p['edited'] ?? '' ) );
	}
	if ( $p['mine'] ) {
		$out .= '<p><a href="' . esc_url( add_query_arg( 'day', $p['day_key'], home_url( '/share/' ) ) ) . '">' . esc_html__( 'Yours — change or remove', 'jlife-challenges' ) . '</a></p>';
	}
	return $out . '</article>';
}

/**
 * The /group page body: the group picker when the person is in more than one
 * group, one group's feed at a time, "Have a code? Join a group" for a solo
 * reader (and for a member with a free slot), and for an adult with a free slot
 * "Start a group".
 *
 * @param array  $view   Group view (see jlife_challenges_group_view()).
 * @param string $error  Join error.
 * @param string $joined Name of the group just joined ('' = none).
 * @param array  $more   Optional: left (bool), notice (string), done (string, a success line), start_error (string), start_name (string).
 * @return string Escaped HTML.
 */
function jlife_challenges_group_body( $view, $error = '', $joined = '', $more = array() ) {
	if ( 'not_enrolled' === $view['state'] ) {
		return (string) jlife_challenges_render_no_day( array( 'state' => 'not_enrolled' ) );
	}
	$start = ! empty( $view['can_start'] ) ? jlife_challenges_start_form( (string) ( $more['start_error'] ?? '' ), (string) ( $more['start_name'] ?? '' ) ) : '';
	if ( '' === $start && '' !== (string) ( $view['start_note'] ?? '' ) ) {
		$start = '<p class="jl-start-note" role="status">' . esc_html( (string) $view['start_note'] ) . '</p>';
	}
	$groups = (array) ( $view['groups'] ?? array() );
	$body   = '<h1>' . esc_html__( 'My Group', 'jlife-challenges' ) . '</h1>';
	// Jump links to the forms further down, only for the forms this page will render (#323 item 2).
	$can_join = 'solo' === $view['state'] || ( 'ok' === $view['state'] && count( $groups ) < jlife_challenges_max_groups() );
	$jumps    = array();
	if ( $can_join && ! empty( $view['can_start'] ) ) {
		$jumps[] = '<a href="#jl-start-group">' . esc_html__( 'Start a group', 'jlife-challenges' ) . '</a>';
	}
	if ( $can_join ) {
		$jumps[] = '<a href="#jl-join-group">' . esc_html__( 'Join with an invitation code', 'jlife-challenges' ) . '</a>';
	}
	if ( $jumps ) {
		$body .= '<p class="jl-group-jumps">' . implode( ' · ', $jumps ) . '</p>';
	}
	if ( '' !== $joined ) {
		/* translators: %s: group name. */
		$body .= '<p class="jl-ok" role="status">' . esc_html( sprintf( __( 'You joined %s. Entries you saved before joining stay private unless you share them.', 'jlife-challenges' ), $joined ) ) . '</p>';
	}
	if ( ! empty( $more['notice'] ) ) {
		$body .= '<p class="jl-err" role="alert">' . esc_html( (string) $more['notice'] ) . '</p>';
	}
	if ( ! empty( $more['done'] ) ) {
		$body .= '<p class="jl-ok" role="status">' . esc_html( (string) $more['done'] ) . '</p>';
	}
	if ( ! empty( $more['left'] ) ) {
		$body .= '<p class="jl-ok" role="status">' . esc_html__( 'You left the group. Your SOAP entries and points are unchanged. What you shared there stays visible to its members until you remove it.', 'jlife-challenges' )
			. ' <a href="' . esc_url( home_url( '/share/' ) ) . '">' . esc_html__( 'Remove my old shares', 'jlife-challenges' ) . '</a></p>';
	}
	if ( 'solo' === $view['state'] ) {
		return $body . '<p>' . esc_html__( 'You are reading on your own. When you join a group, what its members choose to share shows here.', 'jlife-challenges' ) . '</p>'
			. jlife_challenges_join_prompt( $error ) . $start;
	}

	$picker = '';
	if ( count( $groups ) > 1 ) {
		$picker = '<nav class="jl-chips" aria-label="' . esc_attr__( 'Your groups', 'jlife-challenges' ) . '">';
		foreach ( $groups as $g ) {
			$picker .= '<a class="jl-chip" href="' . esc_url( add_query_arg( 'g', (int) $g['id'], home_url( '/group/' ) ) ) . '"' . ( $g['selected'] && 'ok' === $view['state'] ? ' aria-current="page"' : '' ) . '>' . esc_html( (string) $g['name'] ) . '</a>';
		}
		$picker .= '</nav>';
	}

	if ( 'denied' === $view['state'] ) {
		return $body . $picker . '<p class="jl-err" role="alert">' . esc_html( jlife_challenges_denied()->get_error_message() ) . '</p>';
	}

	// Plain blocks on phones; keep the feed and all its descendants together (#315).
	$invite = jlife_challenges_group_invite_html( $view );
	$body  .= '<div class="jl-group-layout"><div class="jl-group-main">' . $picker
		. jlife_challenges_group_head_html( $view, '' !== $invite )
		. '<p>' . esc_html__( 'What members chose to share from their daily reading. Only this group can see this. Points are personal and never shown here.', 'jlife-challenges' ) . '</p>';
	if ( ! $view['posts'] ) {
		$body .= '<p class="jl-empty">' . esc_html__( 'Nothing shared with this group yet. When you save your SOAP, tick this group\'s box to post it here.', 'jlife-challenges' ) . '</p>';
	}
	$body .= jlife_challenges_group_days_html( (array) $view['posts'] );
	$body .= '</div><div class="jl-group-side">' . jlife_challenges_group_controls( $view, $invite );
	if ( count( $groups ) < jlife_challenges_max_groups() ) {
		$body .= jlife_challenges_join_prompt( $error ) . $start;
	}
	return $body . '</div></div>';
}

/**
 * The member count shown inline after the selected group's name (#360).
 *
 * @param int $count Active members, the viewer included.
 * @return string Escaped HTML, with its leading space.
 */
function jlife_challenges_member_count_html( $count ) {
	/* translators: %d: number of people in the group. */
	$label = sprintf( _n( '(%d member)', '(%d members)', $count, 'jlife-challenges' ), $count );
	return ' <span class="jl-member-count">' . esc_html( $label ) . '</span>';
}

/**
 * Handle the "Join a group" POST on /group. Redirects to the new group on success.
 *
 * @param int $user_id Participant.
 * @return string Error message ('' when there was no attempt).
 */
function jlife_challenges_handle_join_post( $user_id ) {
	if ( ! isset( $_POST['jl_invite_code'] ) ) {
		return '';
	}
	check_admin_referer( 'jlife_join_group', '_jlife_join' );
	$code = sanitize_text_field( wp_unslash( $_POST['jl_invite_code'] ) );
	$pc   = jlife_challenges_participant_campaign( $user_id );
	if ( ! $pc ) {
		return __( 'Please join the Marathon first.', 'jlife-challenges' );
	}
	// Only a group in the campaign the person is in; their enrollment's age band is kept.
	$group = jlife_challenges_group_for_invite( $code );
	if ( $group && (int) $group['campaign_id'] !== (int) $pc['campaign']['id'] ) {
		$group = null;
		$code  = ''; // Counts as a wrong guess, like any other code that opens nothing here.
	}
	$r = jlife_challenges_join_with_code( $user_id, $code, (string) $pc['enrollment']['age_band'] );
	if ( is_wp_error( $r ) || ! $group ) {
		return is_wp_error( $r ) ? $r->get_error_message() : jlife_challenges_denied()->get_error_message();
	}
	wp_safe_redirect(
		add_query_arg(
			array(
				'g'      => (int) $group['id'],
				'joined' => 1,
			),
			home_url( '/group/' )
		)
	);
	exit;
}

/**
 * The option name that records one person's used new-code token.
 *
 * @param int    $user_id Participant.
 * @param string $token   The confirm form's token (sanitize_key()d).
 * @return string
 */
function jlife_challenges_reset_token_option( $user_id, $token ) {
	return 'jlife_chal_reset_tok_' . (int) $user_id . '_' . $token;
}

/**
 * Claim a new-code confirm token, once (#330 PR 2). One INSERT IGNORE on the
 * options table's unique option_name: of two requests with the same token,
 * exactly one gets the row, even at the same moment. (add_option() is an
 * upsert and a transient is read-then-write, so neither refuses the second
 * request; wp_cache_add() is atomic only with a persistent object cache.)
 * Claims older than a day are cleared for this person on the way in.
 *
 * @param int    $user_id Participant.
 * @param string $token   The confirm form's token, not empty.
 * @return bool True for the one request that claimed it.
 */
function jlife_challenges_claim_reset_token( $user_id, $token ) {
	global $wpdb;
	$prefix = 'jlife_chal_reset_tok_' . (int) $user_id . '_';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- housekeeping of this feature's own claim rows.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( $prefix ) . '%', time() - DAY_IN_SECONDS ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the atomic claim; never read through the options cache.
	$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", jlife_challenges_reset_token_option( $user_id, $token ), (string) time() ) );
	return 1 === $claimed;
}

/**
 * Give a claimed token back after a new code failed (nothing changed), so the
 * same confirm form can try again.
 *
 * @param int    $user_id Participant.
 * @param string $token   The confirm form's token.
 */
function jlife_challenges_release_reset_token( $user_id, $token ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the claim row written above.
	$wpdb->delete( $wpdb->options, array( 'option_name' => jlife_challenges_reset_token_option( $user_id, $token ) ), array( '%s' ) );
}

/**
 * Handle a start / new-code / leave POST on /group (one nonce, one field says
 * which). Starting and a new code answer with the code, shown once; leaving
 * redirects.
 *
 * A new code (#330 PR 2) needs the confirm form's one-time token, claimed
 * atomically before anything changes (jlife_challenges_claim_reset_token()):
 * the same form posted again (a reload, a second tap, or two requests at once)
 * never rotates a second time. When the new code is
 * stored retrievably the answer is a redirect to My Group, where the starter
 * sees it, so the code is never in a POST response; otherwise (no key) it is
 * shown once, as before.
 *
 * @param int $user_id Participant.
 * @return array { error: string, body: string (a page to show instead of /group), start_name: string, redirect: string (a URL to go to) }
 */
function jlife_challenges_handle_manage_post( $user_id ) {
	$out = array(
		'error'      => '',
		'body'       => '',
		'start_name' => '',
		'redirect'   => '',
	);
	if ( ! isset( $_POST['jl_group_action'] ) ) {
		return $out;
	}
	check_admin_referer( 'jlife_group_manage', '_jlife_group' );
	$action   = sanitize_key( wp_unslash( $_POST['jl_group_action'] ) );
	$group_id = isset( $_POST['jl_group_id'] ) ? absint( wp_unslash( $_POST['jl_group_id'] ) ) : 0;

	if ( 'start' === $action ) {
		$token = isset( $_POST['jl_start_token'] ) ? sanitize_key( wp_unslash( $_POST['jl_start_token'] ) ) : '';
		$name  = isset( $_POST['jl_group_name'] ) ? sanitize_text_field( wp_unslash( $_POST['jl_group_name'] ) ) : '';
		if ( '' === $token || get_transient( 'jlife_chal_start_tok_' . $token ) ) {
			// A reload or a second tap of a form that already worked: never a second group.
			$out['error'] = __( 'That group was already started. Open My Group to see it.', 'jlife-challenges' );
			return $out;
		}
		$r = jlife_challenges_start_group( $user_id, $name );
		if ( is_wp_error( $r ) ) {
			$out['error']      = $r->get_error_message();
			$out['start_name'] = $name;
			return $out;
		}
		set_transient( 'jlife_chal_start_tok_' . $token, 1, DAY_IN_SECONDS );
		$out['body'] = '<h1>' . esc_html__( 'Your group is ready', 'jlife-challenges' ) . '</h1>'
			. '<p>' . esc_html__( 'Share the invitation code or the link with the people you want to invite.', 'jlife-challenges' ) . '</p>'
			. jlife_challenges_invite_reveal_html( $r['name'], $r['invite_code'], (int) $r['id'] )
			. '<p><a class="jl-button jl-primary" href="' . esc_url( add_query_arg( 'g', (int) $r['id'], home_url( '/group/' ) ) ) . '">' . esc_html__( 'Go to My Group', 'jlife-challenges' ) . '</a></p>';
	} elseif ( 'reset' === $action ) {
		// Through /group only the group's own starter; organizers use WP-CLI.
		$group   = jlife_challenges_get_group( $group_id );
		$starter = $group && jlife_challenges_is_group_starter( $user_id, $group_id );
		$token   = isset( $_POST['jl_reset_token'] ) ? sanitize_key( wp_unslash( $_POST['jl_reset_token'] ) ) : '';
		$back    = add_query_arg( 'g', $group_id, home_url( '/group/' ) );
		if ( ! $starter ) {
			$out['error'] = jlife_challenges_denied()->get_error_message();
			return $out;
		}
		if ( '' === $token ) {
			$out['error'] = __( 'Nothing was changed. Please open Make a new invitation code again and confirm there.', 'jlife-challenges' );
			return $out;
		}
		if ( ! jlife_challenges_claim_reset_token( $user_id, $token ) ) {
			// The same confirm form again (a reload, a second tap, or two at once): nothing rotates.
			if ( jlife_challenges_get_invite_for_starter( $user_id, $group_id ) ) {
				$out['redirect'] = $back;
			} else {
				$out['error'] = __( 'That new invitation code was already made. To make another one, open Make a new invitation code again.', 'jlife-challenges' );
			}
			return $out;
		}
		$code = jlife_challenges_reset_invite( $user_id, $group_id );
		if ( is_wp_error( $code ) ) {
			jlife_challenges_release_reset_token( $user_id, $token ); // Nothing changed: the same form may try again.
			$out['error'] = $code->get_error_message();
			return $out;
		}
		if ( jlife_challenges_invite_is_retrievable( $group_id, $code ) ) {
			// Stored: show it on My Group (a GET), never in this POST's answer.
			$out['redirect'] = add_query_arg( 'invite', 'new', $back );
			return $out;
		}
		$out['body'] = '<h1>' . esc_html__( 'New invitation code', 'jlife-challenges' ) . '</h1>'
			. '<p>' . esc_html__( 'The old invitation code and link no longer work.', 'jlife-challenges' ) . '</p>'
			. jlife_challenges_invite_reveal_html( (string) $group['name'], $code, $group_id )
			. '<p><a class="jl-button jl-primary" href="' . esc_url( add_query_arg( 'g', $group_id, home_url( '/group/' ) ) ) . '">' . esc_html__( 'Back to My Group', 'jlife-challenges' ) . '</a></p>';
	} elseif ( 'leave' === $action ) {
		$r = jlife_challenges_leave_group( $user_id, $group_id );
		if ( is_wp_error( $r ) ) {
			$out['error'] = $r->get_error_message();
			return $out;
		}
		wp_safe_redirect( add_query_arg( 'left', 1, home_url( '/group/' ) ) );
		exit;
	}
	return $out;
}

/**
 * Does /group?confirm=... get an "are you sure" page? Leaving: any member.
 * A new invitation code: the group's starter only (#372 changed who can share
 * a code, not who can replace it).
 *
 * @param array  $view    Group view.
 * @param string $confirm The requested confirmation.
 * @return bool
 */
function jlife_challenges_group_wants_confirm( $view, $confirm ) {
	return 'ok' === $view['state'] && ( 'leave' === $confirm || ( 'reset' === $confirm && 'starter' === $view['role'] ) );
}

/**
 * /group, or /group?g=ID for one of several groups.
 */
function jlife_challenges_screen_group() {
	$user_id = jlife_challenges_require_participant();
	jlife_challenges_handle_encourage_post( $user_id ); // Redirects when it acts (#298).
	jlife_challenges_handle_reply_post( $user_id ); // Likewise (#298 Slice 2).
	jlife_challenges_handle_report_post( $user_id ); // Likewise (#298 Slice 2 part 2).
	$error   = jlife_challenges_handle_join_post( $user_id );
	$managed = jlife_challenges_handle_manage_post( $user_id );
	if ( '' !== $managed['redirect'] ) {
		wp_safe_redirect( $managed['redirect'] );
		exit;
	}
	if ( '' !== $managed['body'] ) {
		jlife_challenges_send_page( __( 'My Group', 'jlife-challenges' ), $managed['body'], 'group' );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only group selector; the gate decides what the person may read.
	$group_id = isset( $_GET['g'] ) ? absint( wp_unslash( $_GET['g'] ) ) : 0;
	$view     = jlife_challenges_group_view( $user_id, $group_id );
	$joined   = '';
	if ( isset( $_GET['joined'] ) && 'ok' === $view['state'] ) {
		$joined = (string) $view['group_name'];
	}
	$confirm = isset( $_GET['confirm'] ) ? sanitize_key( wp_unslash( $_GET['confirm'] ) ) : '';
	$left    = isset( $_GET['left'] );
	$enc     = isset( $_GET['enc'] ) ? sanitize_key( wp_unslash( $_GET['enc'] ) ) : '';
	$rep     = isset( $_GET['rep'] ) ? sanitize_key( wp_unslash( $_GET['rep'] ) ) : '';
	$rpt     = isset( $_GET['rpt'] ) ? sanitize_key( wp_unslash( $_GET['rpt'] ) ) : '';
	$opened  = isset( $_GET['reply'] ) ? absint( wp_unslash( $_GET['reply'] ) ) : 0;
	$fresh   = isset( $_GET['invite'] ) && 'new' === sanitize_key( wp_unslash( $_GET['invite'] ) ) && 'ok' === $view['state'] && 'starter' === $view['role'];
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	if ( $opened > 0 && 'ok' === $view['state'] ) {
		// Back from a reply: that post's replies open (only on a card the gate already let through).
		foreach ( $view['posts'] as &$post ) {
			if ( (int) $post['id'] === $opened && isset( $post['replies'] ) ) {
				$post['replies']['open']  = true;
				$post['replies']['draft'] = '' !== $rep ? jlife_challenges_take_reply_draft( $user_id, $opened ) : '';
			}
		}
		unset( $post );
	}
	if ( jlife_challenges_group_wants_confirm( $view, $confirm ) ) {
		jlife_challenges_send_page( __( 'My Group', 'jlife-challenges' ), jlife_challenges_group_confirm( $view, $confirm ), 'group' );
	}
	$starting = isset( $_POST['jl_group_action'] ) && 'start' === sanitize_key( wp_unslash( $_POST['jl_group_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce was checked in the handler above.
	$more     = array(
		'left'        => $left,
		'start_error' => $starting ? $managed['error'] : '',
		'notice'      => $starting ? '' : $managed['error'] . jlife_challenges_encourage_notice( $enc ) . jlife_challenges_reply_notice( $rep ) . ( 'ok' !== $rpt ? jlife_challenges_report_notice( $rpt ) : '' ),
		'done'        => ( 'ok' === $rpt ? jlife_challenges_report_notice( $rpt ) : '' ) . ( $fresh ? __( 'New invitation code made. Links and codes you sent before no longer work.', 'jlife-challenges' ) : '' ),
		'start_name'  => $managed['start_name'],
	);
	jlife_challenges_send_page( __( 'My Group', 'jlife-challenges' ), jlife_challenges_group_body( $view, $error, $joined, $more ), 'group' );
}

/**
 * The sentence above a group's button on /share: what that group will see, and
 * for a day that has not opened (#209) when, and that nothing shows before then.
 *
 * @param array $dest Destination row (see jlife_challenges_share_view()).
 * @param array $view Share view.
 * @return string Plain text (escape on output).
 */
function jlife_challenges_share_dest_text( $dest, $view ) {
	if ( ! empty( $view['ahead'] ) ) {
		if ( $dest['share'] && 'scheduled' === $dest['share']['status'] ) {
			/* translators: %s: date and time the day opens. */
			return sprintf( __( 'Scheduled for %s. Only you can see it until then. Scheduling again updates it with your latest saved text.', 'jlife-challenges' ), (string) $view['release_label'] );
		}
		/* translators: %s: date and time the day opens. */
		return sprintf( __( 'Nothing shows in this group until %s. Then the whole entry above, from your latest saved text, appears first in that day.', 'jlife-challenges' ), (string) $view['release_label'] );
	}
	return $dest['share']
		? __( 'This group can see this entry for this day. Posting again updates it with your latest text.', 'jlife-challenges' )
		: __( 'This group will see the whole entry above, from your latest saved text.', 'jlife-challenges' );
}

/**
 * The /share button label for a group: post, update, schedule or update the schedule.
 *
 * @param array $dest  Destination row.
 * @param bool  $ahead The day has not opened.
 * @return string A sprintf format with the group name.
 */
function jlife_challenges_share_button_text( $dest, $ahead ) {
	if ( $ahead ) {
		if ( $dest['share'] ) {
			/* translators: %s: group name. */
			return __( 'Update scheduled post in %s', 'jlife-challenges' );
		}
		/* translators: %s: group name. */
		return __( 'Schedule for %s', 'jlife-challenges' );
	}
	if ( $dest['share'] ) {
		/* translators: %s: group name. */
		return __( 'Update my post in %s', 'jlife-challenges' );
	}
	/* translators: %s: group name. */
	return __( 'Post to %s', 'jlife-challenges' );
}

/**
 * Today and /soap: the group starters' released thoughts (#209, #333), one
 * collapsed disclosure per group, in the writing column immediately before the
 * "My reflection" / "My SOAP" form. It shows the same post My Group shows.
 * Native details/summary: it opens with the keyboard (Tab, Enter or Space) and
 * screen readers announce the state. Nothing is printed when no group has a
 * released starter post, so the page is unchanged.
 *
 * @param array $view Day view (needs leader_thoughts).
 * @return string Escaped HTML, or ''.
 */
function jlife_challenges_render_leader_thoughts( $view ) {
	$by_group = array();
	foreach ( (array) ( $view['leader_thoughts'] ?? array() ) as $t ) {
		$by_group[ (int) ( $t['group_id'] ?? 0 ) ][] = $t;
	}
	$out = '';
	foreach ( $by_group as $rows ) {
		/* translators: %s: group name, e.g. "RP's Starter's thoughts". */
		$label = sprintf( __( '%s’s Starter’s thoughts', 'jlife-challenges' ), (string) $rows[0]['group_name'] );
		$out  .= '<details class="jl-leader-thoughts"><summary>' . esc_html( $label ) . '</summary>';
		foreach ( $rows as $t ) {
			$out .= '<div class="jl-leader-body"><p class="jl-post-meta">' . esc_html( (string) $t['author'] ) . '</p>'
				. ( '' !== trim( (string) $t['body'] ) ? '<p class="jl-excerpt">' . jlife_challenges_linkify_text( (string) $t['body'] ) . '</p>' : '' )
				. jlife_challenges_shared_photo_html( (int) ( $t['photo_id'] ?? 0 ) )
				// The same post in My Group, where the group encourages and replies to it (#298); one conversation, never a copy here.
				. ( ( jlife_challenges_encourage_enabled() || jlife_challenges_replies_enabled() ) && ! empty( $t['share_id'] ) ? '<p><a href="' . esc_url( add_query_arg( 'g', (int) $t['group_id'], home_url( '/group/' ) ) . '#jl-post-' . (int) $t['share_id'] ) . '">' . esc_html__( 'See it in My Group', 'jlife-challenges' ) . '</a></p>' : '' )
				. '</div>';
		}
		$out .= '</details>';
	}
	return $out;
}
