<?php
/**
 * Uninstall: remove settings, the API key, the Search Console key, usage
 * counters, link audit results and the redirect tables. SEO titles and descriptions stored on posts are left in place so
 * the site's search listings do not change if the plugin is removed.
 *
 * @package Sox_SEO
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'sox_seo_options', 'sox_seo_api_key', 'sox_seo_usage', 'sox_seo_db_version', 'sox_seo_autopilot_count', 'sox_seo_gsc_key', 'sox_seo_link_audit', 'sox_seo_indexnow_key', 'sox_seo_gsc_history', 'sox_seo_speed', 'sox_seo_queue', 'sox_seo_batches', 'sox_seo_index', 'sox_seo_index_queue', 'sox_seo_index_started', 'sox_seo_rank', 'sox_seo_video_info', 'sox_seo_auto_redirects', 'sox_seo_sitekit_user', 'sox_seo_geo', 'sox_seo_ai_answers', 'sox_seo_seed_checks', 'sox_seo_listicles', 'sox_seo_press_outlets', 'sox_seo_geo_queue', 'sox_seo_geo_errors', 'sox_seo_topic_map', 'sox_seo_schema_check', 'sox_seo_wiki_ok', 'sox_seo_web_noloc' ) as $sox_seo_option ) {
	delete_option( $sox_seo_option );
}
// Monthly usage counters.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'sox\\_seo\\_u\\_%'" ); // phpcs:ignore WordPress.DB
foreach ( array( 'sox_seo_llms_txt', 'sox_seo_knowledge', 'sox_seo_gsc_page_queries', 'sox_seo_dashboard', 'sox_seo_obl', 'sox_seo_entity_topics', 'sox_seo_geo_lock' ) as $sox_seo_transient ) {
	delete_transient( $sox_seo_transient );
}
foreach ( array( 'sox_seo_queue_run', 'sox_seo_batch_poll', 'sox_seo_index_scan', 'sox_seo_index_step', 'sox_seo_rank_update', 'sox_seo_video_fetch', 'sox_seo_daily', 'sox_seo_geo_weekly', 'sox_seo_geo_step' ) as $sox_seo_hook ) {
	wp_clear_scheduled_hook( $sox_seo_hook );
}
delete_transient( 'sox_seo_autopilot_failed' );
delete_transient( 'sox_seo_gsc_token' );
wp_clear_scheduled_hook( 'sox_seo_autopilot' );
wp_clear_scheduled_hook( 'sox_seo_weekly_report' );
wp_clear_scheduled_hook( 'sox_seo_gsc_snapshot' );
wp_clear_scheduled_hook( 'sox_seo_link_audit_cron' );

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sox_seo_redirects" ); // phpcs:ignore WordPress.DB
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}sox_seo_404" ); // phpcs:ignore WordPress.DB
