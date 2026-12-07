<?php
/**
 * WP-CLI: `wp jlife group list|rename|disable|enable` (#112 part 2).
 *
 * The organizer's oversight of every group, including ones participants
 * started. It never prints invite codes or member names.
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

/**
 * Oversee groups: list, rename, disable, enable.
 */
class Jlife_Group_Command {

	/**
	 * List groups with their status, who started them (user ID) and how many
	 * active members they have.
	 *
	 * ## OPTIONS
	 *
	 * [--campaign=<id>]
	 * : Only this campaign's groups.
	 *
	 * [--format=<format>]
	 * : table (default), csv, json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jlife group list --campaign=1
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ) {
		$rows = jlife_challenges_list_groups( jlife_challenges_cli_organizer(), (int) ( $assoc_args['campaign'] ?? 0 ) );
		if ( is_wp_error( $rows ) ) {
			WP_CLI::error( $rows->get_error_message() );
		}
		WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'id', 'campaign_id', 'name', 'status', 'started_by', 'members', 'created' ) );
	}

	/**
	 * Rename a group (1 to 60 characters).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Group ID.
	 *
	 * <name>
	 * : New name.
	 *
	 * @param array $args Positional args.
	 */
	public function rename( $args ) {
		$r = jlife_challenges_rename_group( jlife_challenges_cli_organizer(), (int) $args[0], (string) $args[1] );
		is_wp_error( $r ) ? WP_CLI::error( $r->get_error_message() ) : WP_CLI::success( 'Renamed.' );
	}

	/**
	 * Disable a group: its code stops working and its members lose its feed.
	 * Nothing is deleted; `enable` restores it.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Group ID.
	 *
	 * @param array $args Positional args.
	 */
	public function disable( $args ) {
		$r = jlife_challenges_disable_group( jlife_challenges_cli_organizer(), (int) $args[0] );
		is_wp_error( $r ) ? WP_CLI::error( $r->get_error_message() ) : WP_CLI::success( 'Disabled.' );
	}

	/**
	 * Enable a disabled group (refused if its campaign is closed, or a member would exceed the group limit).
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Group ID.
	 *
	 * @param array $args Positional args.
	 */
	public function enable( $args ) {
		$r = jlife_challenges_enable_group( jlife_challenges_cli_organizer(), (int) $args[0] );
		is_wp_error( $r ) ? WP_CLI::error( $r->get_error_message() ) : WP_CLI::success( 'Enabled.' );
	}

	/**
	 * Store encrypted copies of rollover invite codes (#330 PR 2), so those
	 * groups' starters can share their code from My Group. Reads the 0600
	 * `<plan>.codes.csv` that `wp jlife campaign rollover-groups --execute`
	 * wrote. A code is stored only when its hash matches an active group's
	 * current code; nothing rotates, no expiry changes. Prints and audits
	 * counts only, never a code or a name. Safe to run again. Needs
	 * JLIFE_INVITE_KEY (`wp jlife invite-key status`). Delete the codes file
	 * afterwards, as the rollover runbook says.
	 *
	 * ## OPTIONS
	 *
	 * --codes=<file>
	 * : The codes file.
	 *
	 * [--dry-run]
	 * : Count what would be stored; write nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp jlife group backfill-invites --codes=/secure/path/plan.csv.codes.csv --dry-run
	 *
	 * @subcommand backfill-invites
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Options.
	 */
	public function backfill_invites( $args, $assoc_args ) {
		$r = jlife_challenges_backfill_invites( jlife_challenges_cli_organizer(), (string) ( $assoc_args['codes'] ?? '' ), ! empty( $assoc_args['dry-run'] ) );
		if ( is_wp_error( $r ) ) {
			WP_CLI::error( $r->get_error_message() );
		}
		foreach ( $r as $k => $n ) {
			WP_CLI::log( sprintf( '%s: %d', $k, $n ) );
		}
		$r['failed'] > 0 ? WP_CLI::warning( 'Some codes could not be stored; run again.' ) : WP_CLI::success( ! empty( $assoc_args['dry-run'] ) ? 'Dry run: nothing written.' : 'Done.' );
	}
}
