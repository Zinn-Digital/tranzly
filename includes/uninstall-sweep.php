<?php
/**
 * Uninstall: when it may run at all, and the last sweep of what the named deletes leave behind.
 *
 * Its own file so a unit test can load it without the plugin's start-up.
 *
 * @package ZinnDigital\Tranzly
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the free AND the Pro edition are both still on this site, one of them being deleted now.
 *
 * They share the same translations and settings, so only the last edition removed cleans up.
 *
 * @param string $plugins_dir The site's plugin directory.
 * @return bool
 */
function tranzly_other_edition_installed( string $plugins_dir ): bool {
	// Any folder name, read from disk: WordPress caches its list of plugins while it deletes several at once.
	return count( (array) glob( $plugins_dir . '/*/tranzly.php' ) ) > 1;
}

/**
 * Delete every option and every scheduled event whose name starts with `tranzly_`. The prefix is
 * Tranzly's alone; the names shared with our other plugins (`zinn_…`) are not touched here.
 *
 * @return void
 */
function tranzly_uninstall_sweep(): void {
	global $wpdb;
	$like = $wpdb->esc_like( 'tranzly_' ) . '%';
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall reads the names once.
		delete_option( (string) $name );
	}
	$hooks = array();
	foreach ( (array) _get_cron_array() as $events ) {
		foreach ( array_keys( (array) $events ) as $hook ) {
			if ( str_starts_with( (string) $hook, 'tranzly_' ) ) {
				$hooks[ (string) $hook ] = true;
			}
		}
	}
	foreach ( array_keys( $hooks ) as $hook ) {
		wp_unschedule_hook( (string) $hook );
	}
}
