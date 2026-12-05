<?php
/**
 * Plugin Name:       J-Life Challenges
 * Plugin URI:        https://github.com/i12know/jlife-platform
 * Description:       Bible Marathon engine: campaigns, groups and enrollment, private SOAP entries, one point per person per day, and deliberate group shares. Design: docs/challenges-engine-design.md (#60).
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            J-Life Platform contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       jlife-challenges
 * Domain Path:       /languages
 *
 * @package jlife-challenges
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/scoring-engine.php';
require_once __DIR__ . '/includes/upgrade.php';
require_once __DIR__ . '/includes/calendar.php';
require_once __DIR__ . '/includes/audit.php';
require_once __DIR__ . '/includes/questions.php';
require_once __DIR__ . '/includes/gate.php';
require_once __DIR__ . '/includes/groups.php';
require_once __DIR__ . '/includes/invite-secret.php';
require_once __DIR__ . '/includes/current-campaign.php';
require_once __DIR__ . '/includes/pilot-campaign.php';
require_once __DIR__ . '/includes/campaign-close.php';
require_once __DIR__ . '/includes/official-campaign.php';
require_once __DIR__ . '/includes/rollover.php';
require_once __DIR__ . '/includes/rollover-groups.php';
require_once __DIR__ . '/includes/past-campaigns.php';
require_once __DIR__ . '/includes/group-admin.php';
require_once __DIR__ . '/includes/soap.php';
require_once __DIR__ . '/includes/scores.php';
require_once __DIR__ . '/includes/photos.php';
require_once __DIR__ . '/includes/carry-forward.php';
require_once __DIR__ . '/includes/shares.php';
require_once __DIR__ . '/includes/encouragements.php';
require_once __DIR__ . '/includes/replies.php';
require_once __DIR__ . '/includes/reports.php';
require_once __DIR__ . '/includes/reports-admin-page.php';
require_once __DIR__ . '/includes/reminders.php';
require_once __DIR__ . '/includes/bible-choice.php';
require_once __DIR__ . '/includes/language.php';
require_once __DIR__ . '/includes/reminder-sends.php';
require_once __DIR__ . '/includes/reminders-admin.php';
require_once __DIR__ . '/includes/groups-admin-page.php';
require_once __DIR__ . '/includes/daily-view.php';
require_once __DIR__ . '/includes/daily-admin-page.php';
require_once __DIR__ . '/includes/engagement-admin-page.php';
require_once __DIR__ . '/includes/questions-admin-page.php';
require_once __DIR__ . '/includes/questions-screens.php';
require_once __DIR__ . '/includes/lifecycle.php';
require_once __DIR__ . '/includes/views.php';
require_once __DIR__ . '/includes/linkify.php';
require_once __DIR__ . '/includes/help-pages.php';
require_once __DIR__ . '/includes/pilot-feedback.php';
require_once __DIR__ . '/includes/launcher.php';
require_once __DIR__ . '/includes/screens.php';
require_once __DIR__ . '/includes/reading-page.php';
require_once __DIR__ . '/includes/share-views.php';
require_once __DIR__ . '/includes/share-screens.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/test-campaign.php';
require_once __DIR__ . '/includes/bible-apibible.php';
require_once __DIR__ . '/includes/bible-admin.php';
require_once __DIR__ . '/includes/devotional.php';
require_once __DIR__ . '/includes/devotional-import.php';
require_once __DIR__ . '/includes/devotional-admin-page.php';
require_once __DIR__ . '/includes/devotional.php';
require_once __DIR__ . '/includes/devotional-import.php';
require_once __DIR__ . '/includes/devotional-admin-page.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/class-jlife-group-command.php';
	require_once __DIR__ . '/includes/class-jlife-test-campaign-command.php';
	require_once __DIR__ . '/includes/class-jlife-pilot-command.php';
	require_once __DIR__ . '/includes/class-jlife-reminders-command.php';
	WP_CLI::add_command( 'jlife test-campaign', 'Jlife_Test_Campaign_Command' );
	WP_CLI::add_command( 'jlife pilot', 'Jlife_Pilot_Command' );
	WP_CLI::add_command( 'jlife group', 'Jlife_Group_Command' );
	require_once __DIR__ . '/includes/class-jlife-invite-key-command.php';
	WP_CLI::add_command( 'jlife invite-key', 'Jlife_Invite_Key_Command' );
	require_once __DIR__ . '/includes/class-jlife-campaign-command.php';
	WP_CLI::add_command( 'jlife campaign', 'Jlife_Campaign_Command' );
	require_once __DIR__ . '/includes/class-jlife-official-command.php';
	WP_CLI::add_command( 'jlife official', 'Jlife_Official_Command' );
	require_once __DIR__ . '/includes/class-jlife-bible-command.php';
	require_once __DIR__ . '/includes/class-jlife-help-pages-command.php';
	WP_CLI::add_command( 'jlife help-pages', 'Jlife_Help_Pages_Command' );
	WP_CLI::add_command( 'jlife reminders', 'Jlife_Reminders_Command' );
	WP_CLI::add_command( 'jlife bible', 'Jlife_Bible_Command' );
	require_once __DIR__ . '/includes/class-jlife-photos-command.php';
	WP_CLI::add_command( 'jlife photos', 'Jlife_Photos_Command' );
}

register_activation_hook( __FILE__, 'jlife_challenges_activate' );
register_deactivation_hook( __FILE__, 'jlife_challenges_reminders_unschedule' );

/**
 * Create the tables, register the screen routes and flush rewrite rules once.
 */
function jlife_challenges_activate() {
	jlife_challenges_install_tables();
	jlife_challenges_reminders_schedule();
	jlife_challenges_add_rewrites();
	flush_rewrite_rules();
}

add_action( 'init', 'jlife_challenges_load_textdomain' );

/**
 * Load the plugin text domain for translation.
 */
function jlife_challenges_load_textdomain() {
	load_plugin_textdomain( 'jlife-challenges', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
