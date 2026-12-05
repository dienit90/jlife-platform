<?php
/** CI helper (wp eval-file): the synthetic invite-code rows as JSON, for the v15/v16 upgrade assertions. GPL-2.0-or-later. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }
global $wpdb;
$groups   = jlife_challenges_table( 'groups' );
$has_secret = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $groups . ' LIKE %s', 'invite_secret' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$secret   = $has_secret ? 'invite_secret IS NOT NULL' : '0';
$rows     = $wpdb->get_results( "SELECT name, status, invite_hash, invite_expires, {$secret} AS has_secret FROM {$groups} WHERE name LIKE 'CI invite %' ORDER BY name", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$end      = $wpdb->get_var( "SELECT end_date FROM " . jlife_challenges_table( 'campaigns' ) . " WHERE campaign_key = 'ci-upgrade'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
echo wp_json_encode( array( 'column' => $has_secret, 'campaign_end' => $end, 'rows' => $rows ) ) . "\n";
