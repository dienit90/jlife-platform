<?php
/** Internal known-build WP-CLI tasks; GPL-2.0-or-later. Not a web endpoint. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }
global $wpdb;
$cfg = json_decode( file_get_contents( $args[0] ), true, 512, JSON_THROW_ON_ERROR );
$task = $args[1];
if ( ! is_multisite() || is_subdomain_install() || (int) get_sites( array( 'count' => true ) ) !== 1 || untrailingslashit( home_url() ) !== $cfg['url'] || $wpdb->prefix !== $cfg['database']['prefix'] ) {
	WP_CLI::error( 'Unexpected target topology, URL or prefix.' );
}
if ( 'bind' === $task ) {
	$old = get_option( 'latoc_installation_id' );
	if ( $old && $old !== $cfg['installation_id'] ) { WP_CLI::error( 'Different database owner.' ); }
	if ( ! $old && ( count_users()['total_users'] !== 1 || ! get_user_by( 'login', $cfg['administrator']['login'] ) ) ) { WP_CLI::error( 'Unexpected administrator/accounts.' ); }
	add_option( 'latoc_installation_id', $cfg['installation_id'], '', false );
} elseif ( 'restore-bind' === $task ) {
	update_option( 'latoc_installation_id', $cfg['installation_id'], false );
} elseif ( 'content' === $task ) {
	$profile = json_decode( file_get_contents( $cfg['bundle'] . '/profile.json' ), true, 512, JSON_THROW_ON_ERROR );
	WP_CLI::runcommand( 'rewrite structure /%postname%/', array( 'exit_error' => true ) );
	foreach ( $profile['seed_scripts'] as $file ) { WP_CLI::runcommand( 'eval-file ' . escapeshellarg( $cfg['bundle'] . '/' . $file ), array( 'exit_error' => true ) ); }
	WP_CLI::runcommand( 'jlife help-pages seed', array( 'exit_error' => true ) );
	if ( $profile['reading_plans'] ) {
		WP_CLI::runcommand( 'jlife reading-plan import ' . implode( ' ', array_map( 'escapeshellarg', array_map( static fn($f) => $cfg['bundle'] . '/' . $f, $profile['reading_plans'] ) ) ), array( 'exit_error' => true ) );
	}
	update_option( 'blog_public', '0' );
	update_option( 'jlife_reminders_mode', 'off' );
} elseif ( 'verify' === $task ) {
	if ( get_option( 'latoc_installation_id' ) !== $cfg['installation_id'] || ! defined( 'JLIFE_PHOTO_DIR' ) || JLIFE_PHOTO_DIR !== $cfg['photos'] || ! DISABLE_WP_CRON || jlife_challenges_reminders_mode() !== 'off' ) { WP_CLI::error( 'Installation safety/ownership mismatch.' ); }
	echo wp_json_encode( array( 'core' => get_bloginfo( 'version' ), 'php' => PHP_VERSION, 'schema' => get_option( 'jlife_challenges_db_version' ), 'sites' => 1, 'reminders' => 'off' ) );
} elseif ( 'schema' === $task ) {
	// Explicit upgrade step (#337). Loading WordPress already ran each plugin's
	// plugins_loaded upgrade; call them again (idempotent) and verify the
	// recorded versions instead of waiting for a first web request.
	if ( get_option( 'latoc_installation_id' ) !== $cfg['installation_id'] ) { WP_CLI::error( 'Installation ownership mismatch.' ); }
	if ( function_exists( 'jlife_challenges_maybe_upgrade' ) ) { jlife_challenges_maybe_upgrade(); }
	if ( function_exists( 'jlife_scripture_maybe_upgrade' ) ) { jlife_scripture_maybe_upgrade(); }
	$versions = array(
		'jlife-challenges' => array( (string) get_option( 'jlife_challenges_db_version' ), defined( 'JLIFE_CHALLENGES_DB_VERSION' ) ? JLIFE_CHALLENGES_DB_VERSION : null ),
		'jlife-scripture'  => array( (string) get_site_option( 'jlife_scripture_db_version' ), defined( 'JLIFE_SCRIPTURE_DB_VERSION' ) ? JLIFE_SCRIPTURE_DB_VERSION : null ),
	);
	foreach ( $versions as $plugin => $pair ) {
		if ( null === $pair[1] || $pair[0] !== $pair[1] ) { WP_CLI::error( 'Schema upgrade incomplete: ' . $plugin ); }
	}
	if ( jlife_challenges_reminders_mode() !== 'off' || ! DISABLE_WP_CRON ) { WP_CLI::error( 'Reminders/cron safety changed.' ); }
	echo wp_json_encode( array_map( static fn( $pair ) => $pair[0], $versions ) );
} else { WP_CLI::error( 'Unknown installer task.' ); }
