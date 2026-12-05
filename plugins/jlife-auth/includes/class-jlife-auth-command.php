<?php
/**
 * Operator settings for sign-in codes.
 *
 * @package jlife-auth
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage the event-day per-IP code limit.
 */
class Jlife_Auth_Command {
	/**
	 * Show, set or clear this site's event-day per-IP code limit.
	 *
	 * ## OPTIONS
	 *
	 * [<limit>]
	 * : Codes per IP per hour (1 or more, capped at 200), or "clear". Omit to show the current limit.
	 *
	 * [--hours=<hours>]
	 * : Hours until the override lapses by itself, 1 to 72.
	 * ---
	 * default: 24
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp jlife auth ip-limit 60 --hours=12 --url=https://latoc.example.test
	 *     wp jlife auth ip-limit clear --url=https://latoc.example.test
	 *
	 * @subcommand ip-limit
	 *
	 * @param string[] $args       Positional arguments.
	 * @param array    $assoc_args Options.
	 * @return void
	 */
	public function ip_limit( $args, $assoc_args ) {
		$value = $args[0] ?? '';
		if ( 'clear' === $value ) {
			jlife_auth_clear_ip_limit_override();
		} elseif ( '' !== $value && ! jlife_auth_set_ip_limit_override( $value, $assoc_args['hours'] ?? 24 ) ) {
			WP_CLI::error( 'Nothing changed. The limit must be a whole number from 1 up, and --hours a whole number from 1 to 72.' );
		}
		$override = jlife_auth_ip_limit_override();
		WP_CLI::success(
			sprintf(
				'Per-IP code limit: %d per hour (%s).',
				jlife_auth_ip_limit(),
				$override ? 'override until ' . gmdate( 'Y-m-d H:i', $override['expires'] ) . ' UTC' : 'default'
			)
		);
	}
}
