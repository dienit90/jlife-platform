<?php
/** CI fixture (wp eval-file): synthetic .test data on a disposable install. GPL-2.0-or-later. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }
if ( ! str_ends_with( (string) wp_parse_url( home_url(), PHP_URL_HOST ), '.test' ) ) { WP_CLI::error( 'Synthetic .test installation required.' ); }
global $wpdb;
$now  = current_time( 'mysql', true );
$user = wp_insert_user( array( 'user_login' => 'ci-tester', 'user_email' => 'ci-tester@example.test', 'user_pass' => wp_generate_password( 24 ) ) );
if ( is_wp_error( $user ) ) { WP_CLI::error( 'Cannot create the synthetic account.' ); }
$wpdb->insert( jlife_challenges_table( 'campaigns' ), array( 'campaign_key' => 'ci-upgrade', 'plan_id' => 'ci', 'title' => 'CI campaign', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'timezone' => 'UTC', 'status' => 'active', 'created' => $now ) );
$campaign = (int) $wpdb->insert_id;
$wpdb->insert( jlife_challenges_table( 'groups' ), array( 'campaign_id' => $campaign, 'name' => 'CI group', 'created' => $now ) );
$wpdb->insert( jlife_challenges_table( 'soap_entries' ), array( 'user_id' => $user, 'campaign_id' => $campaign, 'day_key' => '2026-12-04', 'body' => 'Synthetic reflection', 'status' => 'submitted', 'submitted' => $now, 'created' => $now, 'updated' => $now ) );
// An owner edit the upgrade must keep.
$page = get_posts( array( 'post_type' => 'page', 'post_status' => 'any', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC' ) );
if ( ! $page ) { WP_CLI::error( 'No seeded page to edit.' ); }
wp_update_post( array( 'ID' => $page[0]->ID, 'post_content' => $page[0]->post_content . "\n<!-- wp:paragraph --><p>Owner edit kept across upgrades.</p><!-- /wp:paragraph -->" ) );
// Private photo storage and a public upload.
file_put_contents( JLIFE_PHOTO_DIR . '/site-1/ci-photo.jpg', 'synthetic photo bytes' );
$uploads = wp_upload_dir()['basedir'];
wp_mkdir_p( $uploads );
file_put_contents( $uploads . '/ci-upload.txt', 'synthetic upload' );
WP_CLI::success( 'Synthetic fixture created.' );
