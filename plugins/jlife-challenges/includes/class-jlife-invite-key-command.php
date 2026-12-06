<?php
/**
 * WP-CLI: `wp jlife invite-key status|reencrypt` (#330 PR 2).
 *
 * The readiness check and the rotation step for JLIFE_INVITE_KEY, the key
 * that encrypts group invite codes so their starters can share them again
 * (docs/invite-key.md). Never prints a key or a code.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Check and rotate the invitation key.
 */
class Jlife_Invite_Key_Command {

	/**
	 * Is the invitation key ready? Prints the state, a short key id (to compare
	 * hosts after a restore; not the key) and how many active groups have a
	 * shareable code. Exits with an error unless the key is ready, so a deploy
	 * or install script can stop on it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jlife invite-key status
	 *
	 * @param array $args Positional args.
	 */
	public function status( $args ) {
		unset( $args ); // WP-CLI always passes it; status takes no positional arguments.
		$r = jlife_challenges_invite_key_report();
		WP_CLI::log( 'status: ' . $r['status'] );
		WP_CLI::log( 'key id: ' . ( '' !== $r['key_id'] ? $r['key_id'] : '-' ) );
		WP_CLI::log( 'active groups with a shareable code: ' . $r['stored'] );
		WP_CLI::log( 'active groups with a code made before the key (one-time only): ' . $r['legacy'] );
		'ready' === $r['status'] ? WP_CLI::success( $r['message'] ) : WP_CLI::error( $r['message'] );
	}

	/**
	 * Re-encrypt every stored invite code under the current JLIFE_INVITE_KEY
	 * after the key was replaced. Codes do not change; sent links keep working.
	 * Values that neither key opens are counted and left alone. Safe to run
	 * again. Prints and audits counts only.
	 *
	 * ## OPTIONS
	 *
	 * --old-key-file=<file>
	 * : A file holding only the previous key (base64). A file, not an argument,
	 *   so the key stays out of shell history and process lists. Delete it after.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jlife invite-key reencrypt --old-key-file=/secure/path/old-invite-key
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function reencrypt( $args, $assoc_args ) {
		$file = (string) ( $assoc_args['old-key-file'] ?? '' );
		$old  = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI-only owner file.
		if ( '' === trim( $old ) ) {
			WP_CLI::error( 'Cannot read the old key file.' );
		}
		$r = jlife_challenges_reencrypt_invites( jlife_challenges_cli_organizer(), $old );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		foreach ( $r as $k => $n ) {
			WP_CLI::log( sprintf( '%s: %d', $k, $n ) );
		}
		$r['failed'] > 0 ? WP_CLI::warning( 'Some codes could not be re-encrypted; run again.' ) : WP_CLI::success( 'Done.' );
	}
}
