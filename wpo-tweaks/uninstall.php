<?php
/**
 * DietPress uninstall script.
 *
 * Runs when the plugin is deleted. Removes all plugin data, unschedules cron
 * events and cleans up the managed .htaccess block.
 *
 * @package DietPress
 */

// Prevent direct access.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Delete plugin options.
delete_option( 'core_diet_settings' );
delete_option( 'core_diet_version' );
delete_option( 'core_diet_html_maxage_migrated' );

// Page cache module: its own option, its bookkeeping and the whole cache tree.
delete_option( 'core_diet_cache_settings' );
delete_option( 'core_diet_cache_last_gc' );
delete_option( 'core_diet_cache_proxy_mismatch' );
delete_option( 'core_diet_cache_mobile_markup' );
delete_option( 'core_diet_cache_clock_key' );
delete_transient( 'core_diet_cache_auto_disabled' );
delete_transient( 'core_diet_cache_diagnose' );
delete_transient( 'core_diet_schedule_moved_core_diet_cache_gc' );
delete_transient( 'core_diet_oneshot_notice_' . get_current_user_id() );
wp_clear_scheduled_hook( 'core_diet_cache_gc' );

require_once plugin_dir_path( __FILE__ ) . 'includes/cache/class-core-diet-cache-store.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/cache/class-core-diet-cache-accelerator.php';

// The accelerator rules go before the files they serve: normally deactivation
// took them out already, and this covers a plugin deleted some other way.
if ( class_exists( 'Core_Diet_Cache_Accelerator' ) ) {
	Core_Diet_Cache_Accelerator::remove();
}

if ( class_exists( 'Core_Diet_Cache_Store' ) ) {
	Core_Diet_Cache_Store::purge_all();

	// purge_all() keeps the root and its hardening files, which have to go too
	// when the plugin is being deleted outright.
	$dietpress_cache_root = Core_Diet_Cache_Store::get_root();
	foreach ( array( '/.htaccess', '/index.php' ) as $dietpress_cache_file ) {
		if ( file_exists( $dietpress_cache_root . $dietpress_cache_file ) ) {
			wp_delete_file( $dietpress_cache_root . $dietpress_cache_file );
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions -- Removing the plugin's own now-empty cache directory during uninstall.
	@rmdir( $dietpress_cache_root );
}

// Remove the legacy wpo-tweaks activation flag, if it somehow remains.
delete_option( 'ayudawp_wpotweaks_show_activation_notice' );

// Delete any transients.
delete_transient( 'core_diet_activation_notice' );
delete_transient( 'core_diet_security_removed_notice' );
delete_transient( 'core_diet_html_maxage_notice' );

// Unschedule the transient-cleanup cron event, retired in 3.9.0.
wp_clear_scheduled_hook( 'core_diet_clean_transients' );

// Data tab. Settings it stopped loading on every visit load again, so deleting
// DietPress leaves them as they were before it touched them.
$dietpress_autoload_off = get_option( 'core_diet_db_autoload_off' );
if ( is_array( $dietpress_autoload_off ) && $dietpress_autoload_off && function_exists( 'wp_set_option_autoload_values' ) ) {
	wp_set_option_autoload_values( array_fill_keys( array_map( 'strval', array_keys( $dietpress_autoload_off ) ), true ) );
}
delete_option( 'core_diet_db_autoload_off' );
delete_option( 'core_diet_db_autoload_owners' );
delete_option( 'core_diet_db_settings' );
delete_option( 'core_diet_db_last_run' );
delete_transient( 'core_diet_db_autoload_notice' );
wp_clear_scheduled_hook( 'core_diet_db_cleanup' );
wp_clear_scheduled_hook( 'core_diet_db_cleanup_more' );
wp_clear_scheduled_hook( 'core_diet_db_purge' );

// What was kept aside to recover goes with the plugin, and so does any copy
// left in its temporary folder.
require_once plugin_dir_path( __FILE__ ) . 'includes/database/class-core-diet-db.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/database/class-core-diet-db-recoverable.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/database/class-core-diet-db-backup.php';
if ( class_exists( 'Core_Diet_Db_Recoverable' ) ) {
	Core_Diet_Db_Recoverable::delete_all();
}
if ( class_exists( 'Core_Diet_Db_Backup' ) ) {
	Core_Diet_Db_Backup::delete_dir();
}

// Each user's folded sections of the Data tab.
global $wpdb;
delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'core_diet_db_sections', '', true );

// And the second rewrite-rules deletion after a change of the random URLs option.
wp_clear_scheduled_hook( 'core_diet_random_rules_resync' );

// Defensive cleanup of the managed .htaccess block. This is normally already
// removed on deactivation (which fires before deletion); reusing the class here
// keeps the WordPress markers + WP_Filesystem handling. WordPress removes the
// whole plugin directory on uninstall, so any obsolete backup/ folder goes with it.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-core-diet-htaccess.php';

if ( class_exists( 'Core_Diet_Htaccess' ) ) {
	$dietpress_htaccess = new Core_Diet_Htaccess( null );
	$dietpress_htaccess->clean_htaccess();
}

// Remove the locally hosted Google Fonts directory from uploads. Also normally
// removed on deactivation; repeated here so deleting the plugin never leaves
// generated files behind. Download-state transients expire on their own.
require_once plugin_dir_path( __FILE__ ) . 'includes/class-core-diet-perf-fonts.php';

if ( class_exists( 'Core_Diet_Perf_Fonts' ) ) {
	$dietpress_fonts = new Core_Diet_Perf_Fonts( null );
	$dietpress_fonts->core_diet_purge_local_fonts();
}
