<?php
/**
 * Database storage, job queue, advisory lock, and status telemetry for Local WebP Migrator.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgLocalWebpMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_WebP_Store {

	/**
	 * Allowed internal table suffixes.
	 *
	 * @var string[]
	 */
	private static $allowed_tables = array( 'jobs', 'maps', 'journal' );

	/**
	 * Resolve a whitelisted plugin table name.
	 *
	 * @param string $name Suffix (`jobs`, `maps`, or `journal`).
	 * @return string
	 * @throws RuntimeException On invalid table suffix.
	 */
	public static function table( $name ) {
		if ( ! in_array( $name, self::$allowed_tables, true ) ) {
			throw new RuntimeException( 'Invalid internal table name.' );
		}
		global $wpdb;
		return $wpdb->prefix . 'wdg_webp_' . $name;
	}

	/**
	 * Create/upgrade InnoDB tables for queue checkpoints, URL mappings, and recovery journal.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$cc      = $wpdb->get_charset_collate();
		$jobs    = self::table( 'jobs' );
		$maps    = self::table( 'maps' );
		$journal = self::table( 'journal' );

		dbDelta(
			"CREATE TABLE {$jobs} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				item_key varchar(191) NOT NULL,
				attachment_id bigint unsigned NOT NULL DEFAULT 0,
				source_path text NOT NULL,
				status varchar(24) NOT NULL DEFAULT 'pending',
				attempts int NOT NULL DEFAULT 0,
				available_at bigint unsigned NOT NULL DEFAULT 0,
				plan longtext NULL,
				message text NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY item_key (item_key),
				KEY status_id (status,id)
			) ENGINE=InnoDB {$cc};"
		);

		dbDelta(
			"CREATE TABLE {$maps} (
				source_hash char(64) NOT NULL,
				source_path text NOT NULL,
				target_path text NOT NULL,
				input_hash char(64) NOT NULL,
				output_hash char(64) NOT NULL,
				old_bytes bigint unsigned NOT NULL DEFAULT 0,
				new_bytes bigint unsigned NOT NULL DEFAULT 0,
				active tinyint NOT NULL DEFAULT 0,
				PRIMARY KEY  (source_hash),
				KEY active_idx (active)
			) ENGINE=InnoDB {$cc};"
		);

		dbDelta(
			"CREATE TABLE {$journal} (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				table_name varchar(191) NOT NULL,
				pk_name varchar(64) NOT NULL,
				row_id bigint unsigned NOT NULL,
				column_name varchar(64) NOT NULL,
				old_value longblob NOT NULL,
				new_hash char(64) NOT NULL,
				status varchar(24) NOT NULL DEFAULT 'applied',
				PRIMARY KEY  (id),
				KEY status_id (status,id)
			) ENGINE=InnoDB {$cc};"
		);

		add_option( 'wdg_webp_enabled', 1, '', false );
		add_option( 'wdg_webp_paused', 0, '', false );
		update_option( 'wdg_webp_version', WDG_WEBP_VERSION, false );
	}

	/**
	 * Supported raster MIME types.
	 *
	 * @return string[]
	 */
	public static function supported_mimes() {
		return array(
			'image/jpeg',
			'image/png',
			'image/gif',
			'image/bmp',
			'image/x-ms-bmp',
			'image/avif',
			'image/tiff',
			'image/heic',
			'image/heif',
		);
	}

	/**
	 * Enqueue an attachment ID or unregistered relative upload path for conversion.
	 *
	 * @param int    $id      Attachment ID (0 for unregistered local upload file).
	 * @param string $file    Relative uploads path when $id === 0.
	 * @param bool   $refresh Re-queue previously completed job if metadata updated.
	 */
	public static function enqueue( $id, $file = '', $refresh = false ) {
		global $wpdb;
		$id = absint( $id );
		if ( $id > 0 && ! in_array( get_post_mime_type( $id ), self::supported_mimes(), true ) ) {
			return;
		}
		if ( 0 === $id && ! preg_match( '/\.(?:jpe?g|png|gif|bmp|avif|tiff?|heic|heif)$/i', (string) $file ) ) {
			return;
		}

		$key = $id > 0 ? 'attachment:' . $id : 'file:' . hash( 'sha256', (string) $file );
		$t   = self::table( 'jobs' );
		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$inserted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is strictly whitelisted in self::table().
				"INSERT IGNORE INTO {$t} (item_key, attachment_id, source_path, status, available_at, updated_at)
				 VALUES (%s, %d, %s, 'pending', %d, %s)",
				$key,
				$id,
				(string) $file,
				$id > 0 ? time() + 60 : 0,
				$now
			)
		);
		if ( false === $inserted ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Conversion could not be queued. Retry the media scan.', 'wdg-local-webp-migrator' ) );
		}
		if ( 0 === $inserted ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE item_key = %s", $key ) );
			if ( ! $existing || $wpdb->last_error ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'Conversion queue entry could not be confirmed. Retry the media scan.', 'wdg-local-webp-migrator' ) );
			}
		}

		if ( $refresh ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$refreshed = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is strictly whitelisted in self::table().
					"UPDATE {$t}
					 SET plan = IF(status IN ('done','done_warning','rolled_back'), NULL, plan),
					     attempts = IF(status IN ('done','done_warning','rolled_back'), 0, attempts),
					     available_at = %d,
					     status = IF(status IN ('done','done_warning','rolled_back'), 'pending', status)
					 WHERE item_key = %s",
					time() + 60,
					$key
				)
			);
			if ( false === $refreshed ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'Conversion queue refresh failed. Retry the media scan.', 'wdg-local-webp-migrator' ) );
			}
		}

		WDG_WebP_Plugin::ensure_cron_scheduled();
	}

	/**
	 * Begin a full media library scan and resume conversion queue.
	 *
	 * @param bool $reset_rolled_back Whether to re-queue previously rolled-back jobs.
	 */
	public static function start_scan( $reset_rolled_back = true ) {
		global $wpdb;
		if ( $reset_rolled_back ) {
			$jobs = self::table( 'jobs' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$reset = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is strictly whitelisted in self::table().
					"UPDATE {$jobs} SET status = %s, plan = NULL, attempts = 0, available_at = 0 WHERE status = %s",
					'pending',
					'rolled_back'
				)
			);
			if ( false === $reset ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'The media scan could not reset the conversion queue. Please try again.', 'wdg-local-webp-migrator' ) );
			}
		}
		update_option(
			'wdg_webp_scan',
			array(
				'cursor'     => 0,
				'done'       => false,
				'started_at' => time(),
			),
			false
		);
		update_option( 'wdg_webp_paused', 0, false );
		update_option( 'wdg_webp_enabled', 1, false );
		self::dirty_references();
		WDG_WebP_Plugin::ensure_cron_scheduled();
	}

	/**
	 * Scan one batch of 250 media attachments into the job queue.
	 *
	 * @return bool True if scan work was performed.
	 * @throws RuntimeException On database error.
	 */
	public static function scan_step() {
		global $wpdb;
		$state = get_option( 'wdg_webp_scan', array( 'done' => true ) );
		if ( ! is_array( $state ) || ! empty( $state['done'] ) ) {
			return false;
		}
		$cursor = absint( $state['cursor'] ?? 0 );
		$mimes  = self::supported_mimes();
		$marks  = implode( ',', array_fill( 0, count( $mimes ), '%s' ) );

		$params = array_merge( array( $cursor ), $mimes );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated media library scan.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic placeholder list built from whitelisted MIME array.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- SQL structure uses internal identifiers and generated placeholders only; all data values are supplied to prepare().
				"SELECT ID FROM {$wpdb->posts}
				 WHERE ID > %d AND post_type = 'attachment' AND post_status <> 'trash'
				   AND post_mime_type IN ({$marks})
				 ORDER BY ID ASC
				 LIMIT 250",
				 // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			)
		);

		if ( $wpdb->last_error ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException(
				sprintf(
					/* translators: %s: database error message */
					__( 'Media library scan failed: %s', 'wdg-local-webp-migrator' ),
					$wpdb->last_error
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		foreach ( (array) $rows as $id ) {
			self::enqueue( (int) $id );
			$state['cursor'] = (int) $id;
		}
		$state['done'] = count( (array) $rows ) < 250;
		if ( $state['done'] ) {
			$state['completed_at'] = time();
		}
		update_option( 'wdg_webp_scan', $state, false );
		return true;
	}

	/**
	 * Mark database references dirty so a reference sweep runs after pending conversions finish.
	 */
	public static function dirty_references() {
		update_option( 'wdg_webp_refs_dirty', 1, false );
		WDG_WebP_Plugin::ensure_cron_scheduled();
	}

	/**
	 * Check whether there is any active work (scan, pending jobs, reference sweep, or rollback).
	 *
	 * @return bool
	 */
	public static function has_pending_work() {
		if ( get_option( 'wdg_webp_rollback' ) ) {
			return true;
		}
		if ( ! get_option( 'wdg_webp_enabled' ) || get_option( 'wdg_webp_paused' ) ) {
			return false;
		}
		$scan = get_option( 'wdg_webp_scan', array( 'done' => true ) );
		if ( is_array( $scan ) && empty( $scan['done'] ) ) {
			return true;
		}
		if ( get_option( 'wdg_webp_refs_dirty' ) ) {
			return true;
		}
		$refs = get_option( 'wdg_webp_refs', array( 'done' => true ) );
		if ( is_array( $refs ) && isset( $refs['done'] ) && ! $refs['done'] ) {
			return true;
		}
		global $wpdb;
		$t = self::table( 'jobs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$has_job = (bool) $wpdb->get_var( "SELECT id FROM {$t} WHERE status IN ('pending','working') LIMIT 1" );
		return $has_job;
	}

	/**
	 * Fast cached check whether at least one active WebP mapping exists (avoids ob_start overhead on fresh installs).
	 *
	 * @return bool
	 */
	public static function has_active_maps() {
		$cached = get_transient( 'wdg_webp_has_maps' );
		if ( false !== $cached ) {
			return '1' === (string) $cached;
		}
		global $wpdb;
		$m = self::table( 'maps' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$exists = (bool) $wpdb->get_var( "SELECT 1 FROM {$m} WHERE active = 1 LIMIT 1" );
		set_transient( 'wdg_webp_has_maps', $exists ? '1' : '0', 10 * MINUTE_IN_SECONDS );
		return $exists;
	}

	/**
	 * Clear active-maps existence cache.
	 */
	public static function bust_active_maps_cache() {
		delete_transient( 'wdg_webp_has_maps' );
	}

	/**
	 * Execute a callback under a non-blocking MySQL advisory lock.
	 *
	 * @param callable $callback Worker callback.
	 * @return array<string,mixed>
	 */
	public static function locked( $callback ) {
		global $wpdb;
		$key = 'wdg_webp_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 32 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) ) {
			return array( 'busy' => true );
		}
		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
	}

	/**
	 * Gather dashboard status telemetry.
	 *
	 * @return array<string,mixed>
	 */
	public static function status() {
		global $wpdb;
		$j = self::table( 'jobs' );
		$m = self::table( 'maps' );
		$r = self::table( 'journal' );

		$scan = get_option( 'wdg_webp_scan', array( 'done' => true ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$jobs_rows = $wpdb->get_results( "SELECT status, COUNT(*) AS count FROM {$j} GROUP BY status", ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$files_row = $wpdb->get_row( "SELECT COUNT(*) AS converted, SUM(old_bytes) AS original_bytes, SUM(new_bytes) AS webp_bytes FROM {$m} WHERE active = 1", ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$journal_rows = $wpdb->get_results( "SELECT status, COUNT(*) AS count FROM {$r} GROUP BY status", ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$reports = $wpdb->get_results( "SELECT id, attachment_id, status, message FROM {$j} WHERE message IS NOT NULL AND message <> '' ORDER BY updated_at DESC LIMIT 20", ARRAY_A );

		return array(
			'version'           => WDG_WEBP_VERSION,
			'encoder'           => WDG_WebP_Converter::detect_encoder(),
			'automatic'         => (bool) get_option( 'wdg_webp_enabled' ),
			'paused'            => (bool) get_option( 'wdg_webp_paused' ),
			'cron_disabled'     => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'rollback'          => (bool) get_option( 'wdg_webp_rollback' ),
			'scan'              => is_array( $scan ) ? $scan : array( 'done' => true ),
			'full_scan_started' => (bool) ( ( is_array( $scan ) ? ( $scan['started_at'] ?? 0 ) : 0 ) ?: get_option( 'wdg_webp_daily_scan', 0 ) ),
			'jobs'              => is_array( $jobs_rows ) ? $jobs_rows : array(),
			'files'             => is_array( $files_row ) ? $files_row : array(),
			'references'        => get_option( 'wdg_webp_refs', array() ),
			'references_dirty'  => (bool) get_option( 'wdg_webp_refs_dirty' ),
			'journal'           => is_array( $journal_rows ) ? $journal_rows : array(),
			'last_error'        => (string) get_option( 'wdg_webp_last_error', '' ),
			'recent_reports'    => is_array( $reports ) ? $reports : array(),
		);
	}

	/**
	 * Save updated checkpoint fields on a job row.
	 *
	 * @param int                 $id     Job ID.
	 * @param array<string,mixed> $fields Column updates.
	 * @throws RuntimeException On DB update error.
	 */
	public static function save_job( $id, $fields ) {
		global $wpdb;
		$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( false === $wpdb->update( self::table( 'jobs' ), $fields, array( 'id' => absint( $id ) ) ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException(
				sprintf(
					/* translators: %s: database error message */
					__( 'Queue checkpoint failed: %s', 'wdg-local-webp-migrator' ),
					$wpdb->last_error
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Re-queue missing, errored, conflicted, or skipped jobs for retry.
	 */
	public static function retry() {
		global $wpdb;
		$t = self::table( 'jobs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		if ( false === $wpdb->query( "UPDATE {$t} SET status = 'pending', plan = NULL, attempts = 0, available_at = 0 WHERE status IN ('missing','error','conflict','skipped')" ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'The conversion queue could not be reset for retry. Please try again.', 'wdg-local-webp-migrator' ) );
		}
		update_option( 'wdg_webp_paused', 0, false );
		update_option( 'wdg_webp_enabled', 1, false );
		WDG_WebP_Plugin::ensure_cron_scheduled();
	}
}
