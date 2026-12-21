<?php
/**
 * Uninstall routine for Local WebP Converter & Reference Migrator.
 *
 * Original and generated WebP image files are NEVER deleted on uninstall.
 * Custom tables and plugin options are removed only if the administrator opted in.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgLocalWebpMigrator
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'wdg_webp_tick' );
delete_transient( 'wdg_webp_has_maps' );

$settings = get_option( 'wdg_webp_settings', array() );
if ( is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] ) ) {
	$options = array(
		'wdg_webp_settings',
		'wdg_webp_enabled',
		'wdg_webp_paused',
		'wdg_webp_version',
		'wdg_webp_scan',
		'wdg_webp_daily_scan',
		'wdg_webp_refs',
		'wdg_webp_refs_dirty',
		'wdg_webp_rollback',
		'wdg_webp_last_error',
		'wdg_webp_cache_cleared_at',
	);
	foreach ( $options as $opt ) {
		delete_option( $opt );
	}

	global $wpdb;
	foreach ( array( 'jobs', 'maps', 'journal' ) as $suffix ) {
		$table = $wpdb->prefix . 'wdg_webp_' . $suffix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
	}
}
