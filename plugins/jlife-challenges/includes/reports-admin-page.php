<?php
/**
 * J-Life → Reports: the organizer's moderation screen for reported group posts
 * and replies (#298 Slice 2 part 2; see reports.php).
 *
 * The list shows reports only: what kind, which group, when, the author's and
 * reporter's names (pastoral follow-up, owner 2026-11-30), the reason and
 * whether the item is still the reported version; never post or reply text.
 * Opening one report shows that one item's text and photo while it is still
 * current (audited), with Hide (a reason the author sees) and Dismiss.
 * Organizers still cannot browse feeds (D17).
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

const JLIFE_CHALLENGES_REPORTS_PAGE   = 'jlife-reports';
const JLIFE_CHALLENGES_REPORTS_ACTION = 'jlife_report_resolve';

add_action( 'admin_menu', 'jlife_challenges_reports_admin_menu', 23 );
add_action( 'admin_post_' . JLIFE_CHALLENGES_REPORTS_ACTION, 'jlife_challenges_reports_admin_post' );
add_action( 'admin_post_jlife_report_photo', 'jlife_challenges_reports_admin_photo' );

/**
 * The address of a reported post's photo for the review screen (organizer
 * only, nonce per report; never a file URL).
 *
 * @param int  $report_id Report.
 * @param bool $thumb     The small version.
 * @return string
 */
function jlife_challenges_report_photo_url( $report_id, $thumb = false ) {
	$args = array(
		'action' => 'jlife_report_photo',
		'report' => (int) $report_id,
	);
	if ( $thumb ) {
		$args['size'] = 'thumb';
	}
	return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'jlife_report_photo_' . (int) $report_id );
}

/**
 * Send a reported post's photo to an organizer reviewing the report: only for an
 * open report still about that version (see jlife_challenges_report_photo_file()),
 * otherwise the same bare 404.
 */
function jlife_challenges_reports_admin_photo() {
	$report_id = isset( $_GET['report'] ) ? absint( wp_unslash( $_GET['report'] ) ) : 0;
	check_admin_referer( 'jlife_report_photo_' . $report_id );
	$size = isset( $_GET['size'] ) && 'thumb' === sanitize_key( wp_unslash( $_GET['size'] ) ) ? 'thumb' : '';
	jlife_challenges_send_photo( jlife_challenges_report_photo_file( get_current_user_id(), $report_id, $size ) );
}

/**
 * Register J-Life → Reports.
 */
function jlife_challenges_reports_admin_menu() {
	add_submenu_page( JLIFE_CHALLENGES_REMINDERS_PAGE, __( 'Reported posts and replies', 'jlife-challenges' ), __( 'Reports', 'jlife-challenges' ), 'manage_options', JLIFE_CHALLENGES_REPORTS_PAGE, 'jlife_challenges_reports_admin_page' );
}

/**
 * The screen's URL.
 *
 * @param array $args Extra query args.
 * @return string
 */
function jlife_challenges_reports_admin_url( $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => JLIFE_CHALLENGES_REPORTS_PAGE ), $args ), admin_url( 'admin.php' ) );
}

/**
 * Apply a Hide or Dismiss from the review form.
 *
 * @param int   $actor  Organizer.
 * @param array $fields { report_id, op, reason }, already unslashed.
 * @return string Result code for the notice: hidden, dismissed, closed, changed, reason or no.
 */
function jlife_challenges_reports_admin_apply( $actor, array $fields ) {
	$op = (string) ( $fields['op'] ?? '' );
	$r  = jlife_challenges_resolve_report( (int) $actor, (int) ( $fields['report_id'] ?? 0 ), $op, (string) ( $fields['reason'] ?? '' ) );
	if ( ! is_wp_error( $r ) ) {
		return 'hide' === $op ? 'hidden' : 'dismissed';
	}
	$codes = array(
		'jlife_report_closed'  => 'closed',
		'jlife_report_changed' => 'changed',
		'jlife_report_reason'  => 'reason',
	);
	return $codes[ $r->get_error_code() ] ?? 'no';
}

/**
 * Handle the review form via admin-post (POST, nonce per report, then back).
 */
function jlife_challenges_reports_admin_post() {
	$actor     = get_current_user_id();
	$report_id = isset( $_POST['jl_report_id'] ) ? absint( wp_unslash( $_POST['jl_report_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked on the next line, per report.
	check_admin_referer( 'jlife_report_resolve_' . $report_id, '_jlife_resolve' );
	if ( ! jlife_challenges_is_organizer( $actor ) ) {
		wp_die( esc_html__( 'Not found or not allowed.', 'jlife-challenges' ), '', array( 'response' => 403 ) );
	}
	$code = jlife_challenges_reports_admin_apply(
		$actor,
		array(
			'report_id' => $report_id,
			'op'        => isset( $_POST['jl_op'] ) ? sanitize_key( wp_unslash( $_POST['jl_op'] ) ) : '',
			'reason'    => isset( $_POST['jl_hide_reason'] ) ? sanitize_text_field( wp_unslash( $_POST['jl_hide_reason'] ) ) : '',
		)
	);
	$args = array( 'done' => $code );
	if ( in_array( $code, array( 'changed', 'reason' ), true ) ) {
		$args['report'] = $report_id; // Stay on the report: there is still something to do.
	}
	wp_safe_redirect( jlife_challenges_reports_admin_url( $args ) );
	exit;
}

/**
 * The notice after a Hide or Dismiss.
 *
 * @param string $code Result code.
 * @return array|null { text, ok }
 */
function jlife_challenges_reports_admin_notice( $code ) {
	$texts = array(
		'hidden'    => array( __( 'Hidden. The author was told, with your reason. The report is closed.', 'jlife-challenges' ), true ),
		'dismissed' => array( __( 'Report dismissed. Nothing was changed.', 'jlife-challenges' ), true ),
		'closed'    => array( __( 'This report was already resolved.', 'jlife-challenges' ), false ),
		'changed'   => array( __( 'This item has changed or been removed since it was reported, so it cannot be hidden through this report.', 'jlife-challenges' ), false ),
		'reason'    => array( __( 'Give a short reason. The author sees it.', 'jlife-challenges' ), false ),
		'no'        => array( __( 'Not found or not allowed.', 'jlife-challenges' ), false ),
	);
	return isset( $texts[ $code ] ) ? array(
		'text' => $texts[ $code ][0],
		'ok'   => $texts[ $code ][1],
	) : null;
}

/**
 * "Post" or "Reply".
 *
 * @param string $kind `share` or `reply`.
 * @return string
 */
function jlife_challenges_reports_kind_label( $kind ) {
	return 'reply' === $kind ? __( 'Reply', 'jlife-challenges' ) : __( 'Post', 'jlife-challenges' );
}

/**
 * The list of open reports.
 *
 * @param array[] $rows jlife_challenges_open_reports().
 * @return string Escaped HTML.
 */
function jlife_challenges_reports_admin_list_html( array $rows ) {
	$out = '<p>' . esc_html__( 'Members reported these posts and replies. Open one report to see that item, with its photo if it has one; each opening is recorded.', 'jlife-challenges' ) . '</p>';
	if ( ! $rows ) {
		return $out . '<p>' . esc_html__( 'No open reports.', 'jlife-challenges' ) . '</p>';
	}
	$out .= '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Reported', 'jlife-challenges' ) . '</th><th scope="col">' . esc_html__( 'What', 'jlife-challenges' ) . '</th><th scope="col">' . esc_html__( 'Group', 'jlife-challenges' ) . '</th><th scope="col">' . esc_html__( 'Author', 'jlife-challenges' ) . '</th><th scope="col">' . esc_html__( 'Reported by', 'jlife-challenges' ) . '</th><th scope="col">' . esc_html__( 'Reason', 'jlife-challenges' ) . '</th><th scope="col">' . esc_html__( 'Item now', 'jlife-challenges' ) . '</th><th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'jlife-challenges' ) . '</span></th></tr></thead><tbody>';
	foreach ( $rows as $r ) {
		$out .= '<tr><td>' . esc_html( jlife_challenges_feed_time( (string) $r['created'], jlife_challenges_reports_timezone( (int) $r['campaign_id'] ) ) ) . '</td>'
			. '<td>' . esc_html( jlife_challenges_reports_kind_label( (string) $r['kind'] ) ) . '</td>'
			. '<td>' . esc_html( '' !== $r['group_name'] ? $r['group_name'] : __( 'A group', 'jlife-challenges' ) ) . '</td>'
			. '<td>' . esc_html( (string) $r['author'] ) . '</td>'
			. '<td>' . esc_html( (string) $r['reporter'] ) . '</td>'
			. '<td>' . ( '' !== $r['reason'] ? esc_html( $r['reason'] ) : '<em>' . esc_html__( 'No reason given', 'jlife-challenges' ) . '</em>' ) . '</td>'
			. '<td>' . esc_html( $r['current'] ? __( 'As reported', 'jlife-challenges' ) : __( 'Changed or removed', 'jlife-challenges' ) ) . '</td>'
			. '<td><a href="' . esc_url( jlife_challenges_reports_admin_url( array( 'report' => (int) $r['id'] ) ) ) . '">' . esc_html__( 'Review', 'jlife-challenges' ) . '</a></td></tr>';
	}
	return $out . '</tbody></table>';
}

/**
 * The timezone a report's times are shown in: its campaign's.
 *
 * @param int $campaign_id Campaign.
 * @return string IANA timezone ('' when the campaign is gone).
 */
function jlife_challenges_reports_timezone( $campaign_id ) {
	$campaign = jlife_challenges_get_campaign( $campaign_id );
	return $campaign ? (string) $campaign['timezone'] : '';
}

/**
 * One report under review: the item's text while current, then Hide / Dismiss.
 *
 * @param array $review jlife_challenges_review_report().
 * @return string Escaped HTML.
 */
function jlife_challenges_reports_admin_review_html( array $review ) {
	$report = $review['report'];
	$id     = (int) $report['id'];
	$out    = '<p><a href="' . esc_url( jlife_challenges_reports_admin_url() ) . '">' . esc_html__( '← All open reports', 'jlife-challenges' ) . '</a></p>'
		. '<table class="form-table" role="presentation"><tbody>'
		. '<tr><th scope="row">' . esc_html__( 'What', 'jlife-challenges' ) . '</th><td>' . esc_html( jlife_challenges_reports_kind_label( (string) $report['kind'] ) ) . '</td></tr>'
		. '<tr><th scope="row">' . esc_html__( 'Group', 'jlife-challenges' ) . '</th><td>' . esc_html( '' !== $review['group_name'] ? $review['group_name'] : __( 'A group', 'jlife-challenges' ) ) . '</td></tr>'
		. '<tr><th scope="row">' . esc_html__( 'Author', 'jlife-challenges' ) . '</th><td>' . esc_html( (string) $review['author'] ) . '</td></tr>'
		. '<tr><th scope="row">' . esc_html__( 'Reported by', 'jlife-challenges' ) . '</th><td><ul class="jl-reporters">';
	foreach ( (array) $review['reporters'] as $by ) {
		$out .= '<li><strong>' . esc_html( (string) $by['name'] ) . '</strong> · ' . esc_html( jlife_challenges_feed_time( (string) $by['created'], jlife_challenges_reports_timezone( (int) $report['campaign_id'] ) ) ) . ' · '
			. ( '' !== (string) $by['reason'] ? esc_html( (string) $by['reason'] ) : '<em>' . esc_html__( 'No reason given', 'jlife-challenges' ) . '</em>' ) . '</li>';
	}
	$out .= '</ul></td></tr></tbody></table>';
	if ( 'open' !== $report['status'] ) {
		return $out . '<p>' . esc_html__( 'This report was already resolved.', 'jlife-challenges' ) . '</p>';
	}
	$nonce = wp_nonce_field( 'jlife_report_resolve_' . $id, '_jlife_resolve', true, false )
		. '<input type="hidden" name="action" value="' . esc_attr( JLIFE_CHALLENGES_REPORTS_ACTION ) . '">'
		. '<input type="hidden" name="jl_report_id" value="' . $id . '">';
	$post  = esc_url( admin_url( 'admin-post.php' ) );
	if ( $review['current'] ) {
		$out .= '<h2>' . esc_html__( 'The reported item', 'jlife-challenges' ) . '</h2>'
			. '<blockquote class="jl-reported-text" style="white-space:pre-wrap">' . esc_html( (string) $review['body'] ) . '</blockquote>';
		if ( ! empty( $review['photo'] ) ) {
			$full = jlife_challenges_report_photo_url( $id );
			$out .= '<p><a href="' . esc_url( $full ) . '" target="_blank" rel="noopener"><img src="' . esc_url( jlife_challenges_report_photo_url( $id, true ) ) . '" alt="' . esc_attr__( 'Photo shared with this post (opens full size)', 'jlife-challenges' ) . '" style="max-width:320px;height:auto"></a></p>';
		}
		$out .= '<p class="description">' . esc_html__( 'Only this item is shown, as it is now. Opening it was recorded.', 'jlife-challenges' ) . '</p>';
		if ( 'hidden' === $review['state'] ) {
			$out .= '<p>' . esc_html__( 'It is already hidden. Closing the report changes nothing else.', 'jlife-challenges' ) . '</p>';
		}
		$out .= '<form method="post" action="' . $post . '">' . $nonce
			. ( 'hidden' === $review['state'] ? '' : '<p><label for="jl-hide-reason">' . esc_html__( 'Reason the author sees', 'jlife-challenges' ) . '</label><br>'
			. '<input type="text" id="jl-hide-reason" name="jl_hide_reason" class="regular-text" maxlength="200"></p>' )
			. '<p><button type="submit" name="jl_op" value="hide" class="button button-primary">' . esc_html( 'hidden' === $review['state'] ? __( 'Close as hidden', 'jlife-challenges' ) : __( 'Hide it from the group', 'jlife-challenges' ) ) . '</button> '
			. '<button type="submit" name="jl_op" value="dismiss" class="button">' . esc_html__( 'Dismiss report', 'jlife-challenges' ) . '</button></p></form>';
		return $out;
	}
	return $out . '<p>' . esc_html__( 'This item has changed or been removed since it was reported, so it is not shown and cannot be hidden through this report. Dismiss the report; if the new version is a problem, a member can report it again.', 'jlife-challenges' ) . '</p>'
		. '<form method="post" action="' . $post . '">' . $nonce . '<p><button type="submit" name="jl_op" value="dismiss" class="button">' . esc_html__( 'Dismiss report', 'jlife-challenges' ) . '</button></p></form>';
}

/**
 * Render J-Life → Reports.
 */
function jlife_challenges_reports_admin_page() {
	$actor = get_current_user_id();
	if ( ! jlife_challenges_is_organizer( $actor ) ) {
		wp_die( esc_html__( 'Not found or not allowed.', 'jlife-challenges' ), '', array( 'response' => 403 ) );
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen; the actions post with their own nonce.
	$report_id = isset( $_GET['report'] ) ? absint( wp_unslash( $_GET['report'] ) ) : 0;
	$done      = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : '';
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$out    = '<div class="wrap"><h1>' . esc_html__( 'Reported posts and replies', 'jlife-challenges' ) . '</h1>';
	$notice = jlife_challenges_reports_admin_notice( $done );
	if ( $notice ) {
		$out .= '<div class="notice ' . ( $notice['ok'] ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $notice['text'] ) . '</p></div>';
	}
	if ( $report_id > 0 ) {
		$review = jlife_challenges_review_report( $actor, $report_id );
		$out   .= is_wp_error( $review ) ? '<p>' . esc_html( $review->get_error_message() ) . '</p>' : jlife_challenges_reports_admin_review_html( $review );
	} else {
		$rows = jlife_challenges_open_reports( $actor );
		$out .= jlife_challenges_reports_admin_list_html( is_wp_error( $rows ) ? array() : $rows );
	}
	echo $out . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
}
