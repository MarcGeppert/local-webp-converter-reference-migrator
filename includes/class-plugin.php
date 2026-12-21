<?php
/**
 * Main controller, WP-Admin dashboard, AJAX worker, on-demand WP-Cron scheduler,
 * HTML output-buffer fallback, and WP-CLI interface for Local WebP Migrator.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgLocalWebpMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_WebP_Plugin {

	/**
	 * Register all WordPress hooks and WP-CLI commands.
	 */
	public static function boot() {
		add_filter(
			'cron_schedules',
			static function ( $schedules ) {
				$schedules['wdg_webp_minute'] = array(
					'interval' => 60,
					'display'  => __( 'Every Minute (Local WebP Queue)', 'local-webp-converter-reference-migrator' ),
				);
				return $schedules;
			}
		);

		add_action( 'init', array( __CLASS__, 'maybe_upgrade_schema' ) );
		add_action( 'wdg_webp_tick', array( __CLASS__, 'cron_tick' ) );
		add_action( 'add_attachment', array( __CLASS__, 'on_upload' ) );
		add_action( 'added_post_meta', array( __CLASS__, 'on_metadata_change' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_metadata_change' ), 10, 4 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
		add_action( 'updated_option', array( __CLASS__, 'on_option_updated' ), 10, 3 );
		add_action( 'added_option', array( __CLASS__, 'on_option_changed' ), 10, 2 );

		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_wdg_webp_control', array( __CLASS__, 'handle_control' ) );
		add_action( 'admin_post_wdg_webp_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'wp_ajax_wdg_webp_tick', array( __CLASS__, 'ajax_tick' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_start_output_buffer' ), 0 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'wdg-webp', array( __CLASS__, 'cli' ) );
		}
	}

	/**
	 * Upgrade DB schema if version changed.
	 */
	public static function maybe_upgrade_schema() {
		if ( get_option( 'wdg_webp_version' ) !== WDG_WEBP_VERSION ) {
			WDG_WebP_Store::install();
		}
	}

	/**
	 * Schedule the 1-minute queue cron ONLY when active work is queued.
	 */
	public static function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( 'wdg_webp_tick' ) ) {
			wp_schedule_event( time() + 60, 'wdg_webp_minute', 'wdg_webp_tick' );
		}
	}

	/**
	 * Cron handler: run one batch and unschedule itself automatically when completely idle.
	 */
	public static function cron_tick() {
		self::tick( 8 );
		if ( ! WDG_WebP_Store::has_pending_work() ) {
			wp_clear_scheduled_hook( 'wdg_webp_tick' );
		}
	}

	/**
	 * Enqueue newly uploaded attachments when auto-convert is active.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function on_upload( $attachment_id ) {
		$settings = wdg_webp_get_settings();
		if ( ! empty( $settings['auto_convert'] ) && get_option( 'wdg_webp_enabled' ) ) {
			self::enqueue_from_hook( (int) $attachment_id );
		}
	}

	/**
	 * Watch attachment metadata & content postmeta for new image candidates.
	 *
	 * @param int    $meta_id Meta ID.
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Meta value.
	 */
	public static function on_metadata_change( $meta_id, $post_id, $key, $value ) {
		$settings = wdg_webp_get_settings();
		if ( empty( $settings['auto_convert'] ) || ! get_option( 'wdg_webp_enabled' ) ) {
			return;
		}
		if ( in_array( $key, array( '_wp_attached_file', '_wp_attachment_metadata' ), true ) ) {
			self::enqueue_from_hook( (int) $post_id, true );
		} elseif ( ! str_starts_with( (string) $key, '_wdg_' ) && WDG_WebP_References::has_candidates( $value ) ) {
			WDG_WebP_Store::dirty_references();
		}
	}

	/** Keep an upload or metadata save intact if the independent conversion queue fails. */
	private static function enqueue_from_hook( $attachment_id, $refresh = false ) {
		try {
			WDG_WebP_Store::enqueue( $attachment_id, '', $refresh );
		} catch ( Throwable $e ) {
			update_option( 'wdg_webp_last_error', $e->getMessage(), false );
		}
	}

	/**
	 * Flag references dirty if edited post content introduces non-WebP local URLs.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Updated post.
	 * @param WP_Post $before  Previous post.
	 */
	public static function on_post_updated( $post_id, $after, $before ) {
		if ( ! get_option( 'wdg_webp_enabled' ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( $after->post_content !== $before->post_content || $after->post_excerpt !== $before->post_excerpt ) {
			if ( WDG_WebP_References::has_candidates( $after->post_content . ' ' . $after->post_excerpt ) ) {
				WDG_WebP_Store::dirty_references();
			}
		}
	}

	/**
	 * Wrapper for updated_option hook.
	 *
	 * @param string $key Option name.
	 * @param mixed  $old Old value.
	 * @param mixed  $new New value.
	 */
	public static function on_option_updated( $key, $old, $new ) {
		self::on_option_changed( $key, $new );
	}

	/**
	 * Flag references dirty if an option change contains local image URLs.
	 *
	 * @param string $key   Option name.
	 * @param mixed  $value Option value.
	 */
	public static function on_option_changed( $key, $value ) {
		if ( str_starts_with( $key, 'wdg_webp_' ) || str_starts_with( $key, '_transient_' ) || str_starts_with( $key, '_site_transient_' ) || 'cron' === $key || 'rewrite_rules' === $key ) {
			return;
		}
		if ( get_option( 'wdg_webp_enabled' ) && WDG_WebP_References::has_candidates( $value ) ) {
			WDG_WebP_Store::dirty_references();
		}
	}

	/**
	 * Optional lightweight HTML output-buffer fallback for theme/inline-CSS URLs.
	 * Automatically skips when disabled, when zero active conversions exist, or on non-HTML responses.
	 */
	public static function maybe_start_output_buffer() {
		$settings = wdg_webp_get_settings();
		if ( empty( $settings['output_buffer'] )
			|| ! get_option( 'wdg_webp_enabled' )
			|| get_option( 'wdg_webp_rollback' )
			|| is_admin()
			|| is_feed()
			|| is_robots()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| wp_doing_ajax()
			|| ! WDG_WebP_Store::has_active_maps() ) {
			return;
		}

		ob_start(
			static function ( $html ) {
				if ( ! is_string( $html ) || '' === $html || strlen( $html ) > 8 * 1024 * 1024 ) {
					return $html;
				}
				// Skip non-HTML responses (XML sitemaps, JSON, plain text).
				if ( false === stripos( substr( $html, 0, 512 ), '<html' ) && false === stripos( substr( $html, 0, 512 ), '<!doctype html' ) ) {
					return $html;
				}
				try {
					return WDG_WebP_References::text( $html );
				} catch ( Throwable $e ) {
					return $html;
				}
			}
		);
	}

	/**
	 * Execute one time-bounded locked worker tick.
	 *
	 * @param int $seconds Max budget in seconds (1-20).
	 * @return array<string,mixed>
	 */
	public static function tick( $seconds = 8 ) {
		return WDG_WebP_Store::locked(
			static function () use ( $seconds ) {
				global $wpdb;
				$end    = microtime( true ) + min( 20, max( 1, (int) $seconds ) );
				$worked = 0;

				try {
					if ( get_option( 'wdg_webp_rollback' ) ) {
						do {
							$n       = WDG_WebP_References::rollback_step( 25 );
							$worked += $n;
						} while ( $n > 0 && microtime( true ) < $end );
						return array( 'rollback_rows' => $worked );
					}

					if ( ! get_option( 'wdg_webp_enabled' ) || get_option( 'wdg_webp_paused' ) ) {
						return array( 'paused' => true );
					}

					$last             = (int) get_option( 'wdg_webp_daily_scan', 0 );
					$scan             = get_option( 'wdg_webp_scan', array( 'done' => true ) );
					$scan_in_progress = is_array( $scan ) && empty( $scan['done'] );
					if ( $last > 0 && ! $scan_in_progress && ( time() - $last ) > DAY_IN_SECONDS ) {
						WDG_WebP_Store::start_scan( false );
						update_option( 'wdg_webp_daily_scan', time(), false );
					}

					$t = WDG_WebP_Store::table( 'jobs' );
					do {
						if ( self::forward_work_stopped() ) {
							break;
						}
						if ( WDG_WebP_Store::scan_step() ) {
							++$worked;
							continue;
						}

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
						$job = $wpdb->get_row(
							$wpdb->prepare(
								// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is strictly whitelisted in WDG_WebP_Store::table().
								"SELECT * FROM {$t} WHERE status IN ('pending','working') AND available_at <= %d ORDER BY id ASC LIMIT 1",
								time()
							),
							ARRAY_A
						);

						if ( $job ) {
							if ( self::forward_work_stopped() ) {
								break;
							}
							try {
								if ( (int) $job['attempts'] >= 3 ) {
									WDG_WebP_Store::save_job(
										(int) $job['id'],
										array(
											'status'  => 'error',
											'message' => __( 'Worker interrupted three times; please check PHP memory and execution limits.', 'local-webp-converter-reference-migrator' ),
										)
									);
									continue;
								}
								WDG_WebP_Store::save_job( (int) $job['id'], array( 'attempts' => (int) $job['attempts'] + 1 ) );
								WDG_WebP_Converter::step( $job );
							} catch ( Throwable $e ) {
								$attempt = (int) $job['attempts'] + 1;
								$status  = ( $e instanceof WDG_WebP_Conflict )
									? 'conflict'
									: ( ( $e instanceof WDG_WebP_Missing_File )
										? 'missing'
										: ( ( $e instanceof DomainException )
											? 'skipped'
											: ( $attempt >= 3 ? 'error' : 'working' ) ) );
								WDG_WebP_Store::save_job(
									(int) $job['id'],
									array(
										'status'   => $status,
										'attempts' => $attempt,
										'message'  => $e->getMessage(),
									)
								);
							}
							++$worked;
							continue;
						}

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
						if ( $wpdb->get_var( "SELECT id FROM {$t} WHERE status IN ('pending','working') LIMIT 1" ) ) {
							break;
						}
						if ( self::forward_work_stopped() ) {
							break;
						}
						if ( WDG_WebP_References::sweep_step( 50 ) ) {
							++$worked;
							continue;
						}
						break;
					} while ( microtime( true ) < $end );
				} catch ( Throwable $e ) {
					update_option( 'wdg_webp_last_error', $e->getMessage(), false );
					return array(
						'error' => $e->getMessage(),
						'steps' => $worked,
					);
				}

				return array( 'steps' => $worked );
			}
		);
	}

	/**
	 * Read control flags directly: get_option() may retain another request's old
	 * values in the worker's object cache. A running atomic step finishes safely.
	 */
	private static function forward_work_stopped() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deliberately bypasses object cache to observe live control flags.
		$rows = $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ('wdg_webp_enabled','wdg_webp_paused','wdg_webp_rollback')", ARRAY_A );
		if ( $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Cannot read worker control state.', 'local-webp-converter-reference-migrator' ) );
		}
		$flags = array_column( (array) $rows, 'option_value', 'option_name' );
		return empty( $flags['wdg_webp_enabled'] ) || ! empty( $flags['wdg_webp_paused'] ) || ! empty( $flags['wdg_webp_rollback'] );
	}

	/**
	 * Execute a control action (`start`, `pause`, `resume`, `retry`, `references`, `rollback`).
	 *
	 * @param string $action Action key.
	 * @throws RuntimeException On unknown action.
	 */
	public static function execute_action( $action ) {
		switch ( $action ) {
			case 'start':
				WDG_WebP_Store::start_scan();
				update_option( 'wdg_webp_daily_scan', time(), false );
				break;
			case 'pause':
				update_option( 'wdg_webp_paused', 1, false );
				wp_clear_scheduled_hook( 'wdg_webp_tick' );
				break;
			case 'resume':
				update_option( 'wdg_webp_paused', 0, false );
				update_option( 'wdg_webp_enabled', 1, false );
				self::ensure_cron_scheduled();
				break;
			case 'retry':
				WDG_WebP_Store::retry();
				break;
			case 'references':
				WDG_WebP_Store::dirty_references();
				break;
			case 'rollback':
				update_option( 'wdg_webp_rollback', 1, false );
				update_option( 'wdg_webp_paused', 1, false );
				update_option( 'wdg_webp_enabled', 0, false );
				self::ensure_cron_scheduled();
				break;
			default:
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'Unknown action.', 'local-webp-converter-reference-migrator' ) );
		}
	}

	/**
	 * Register Tools -> Local WebP admin page.
	 */
	public static function register_menu() {
		add_management_page(
			__( 'Local WebP Migrator', 'local-webp-converter-reference-migrator' ),
			__( 'Local WebP', 'local-webp-converter-reference-migrator' ),
			'manage_options',
			'wdg-local-webp',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue dashboard CSS & JS only on our Tools submenu screen.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue_assets( $hook ) {
		if ( 'tools_page_wdg-local-webp' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wdg-webp-admin', WDG_WEBP_URL . 'assets/admin.css', array(), WDG_WEBP_VERSION );
		wp_enqueue_script( 'wdg-webp-admin', WDG_WEBP_URL . 'assets/admin.js', array(), WDG_WEBP_VERSION, true );
		wp_localize_script(
			'wdg-webp-admin',
			'wdgWebpAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wdg_webp_tick' ),
				'initial' => WDG_WebP_Store::status(),
				'i18n'    => array(
					'stateRollback'    => __( 'Rollback in progress…', 'local-webp-converter-reference-migrator' ),
					'statePaused'      => __( 'Paused', 'local-webp-converter-reference-migrator' ),
					'stateScanning'    => __( 'Scanning Media Library…', 'local-webp-converter-reference-migrator' ),
					'stateProcessing'  => __( 'Converting images…', 'local-webp-converter-reference-migrator' ),
					'stateReferences'  => __( 'Updating database references…', 'local-webp-converter-reference-migrator' ),
					'stateNotStarted'  => __( 'Queue empty — full library scan not started yet', 'local-webp-converter-reference-migrator' ),
					'stateDoneWarn'    => __( 'Completed with notices — please review below', 'local-webp-converter-reference-migrator' ),
					'stateDone'        => __( 'All caught up', 'local-webp-converter-reference-migrator' ),
					'notStartedHint'   => __( 'Click "Scan & Convert All Existing Images" to queue your existing media library. Existing WebP attachments are skipped automatically.', 'local-webp-converter-reference-migrator' ),
					'convertedFiles'   => __( 'Converted Files', 'local-webp-converter-reference-migrator' ),
					'payloadSaved'     => __( 'Image Payload Saved', 'local-webp-converter-reference-migrator' ),
					'pendingQueue'     => __( 'Pending Queue', 'local-webp-converter-reference-migrator' ),
					'noticesCount'     => __( 'Skipped / Notices', 'local-webp-converter-reference-migrator' ),
					'originalsNote'    => __( 'Original files stay on disk as safe fallbacks; savings reflect transfer payload reduction, not reclaimed disk space.', 'local-webp-converter-reference-migrator' ),
					'refsUpdated'      => __( 'Database fields updated in current sweep:', 'local-webp-converter-reference-migrator' ),
					'jobsCompleted'    => __( 'Completed jobs:', 'local-webp-converter-reference-migrator' ),
					/* translators: 1: Missing files, 2: Errors, 3: Skipped files, 4: Conflicts. */
					'breakdown'        => __( 'Missing: %1$d · Errors: %2$d · Skipped: %3$d · Conflicts: %4$d', 'local-webp-converter-reference-migrator' ),
					'lastError'        => __( 'Last error:', 'local-webp-converter-reference-migrator' ),
					'recentNotices'    => __( 'Recent Notices & Skipped Files', 'local-webp-converter-reference-migrator' ),
					/* translators: %d: Media attachment ID. */
					'attachmentLabel'  => __( 'Attachment #%d', 'local-webp-converter-reference-migrator' ),
					'fileLabel'        => __( 'File', 'local-webp-converter-reference-migrator' ),
					'sessionExpired'   => __( 'Session expired — please reload the page.', 'local-webp-converter-reference-migrator' ),
					'connectionLost'   => __( 'Connection interrupted. Progress is saved on the server.', 'local-webp-converter-reference-migrator' ),
					'reloadPage'       => __( 'Reload page', 'local-webp-converter-reference-migrator' ),
					'retryConnection'  => __( 'Retry connection', 'local-webp-converter-reference-migrator' ),
					'rollbackConfirm'  => __( 'Restore recorded WebP database references and attachment metadata? Later manual edits will not be overwritten.', 'local-webp-converter-reference-migrator' ),
					'smallerLabel'     => __( 'smaller', 'local-webp-converter-reference-migrator' ),
					'statuses'         => array(
						'pending'      => __( 'Pending', 'local-webp-converter-reference-migrator' ),
						'working'      => __( 'Processing', 'local-webp-converter-reference-migrator' ),
						'done'         => __( 'Completed', 'local-webp-converter-reference-migrator' ),
						'done_warning' => __( 'Completed with notice', 'local-webp-converter-reference-migrator' ),
						'skipped'      => __( 'Skipped', 'local-webp-converter-reference-migrator' ),
						'missing'      => __( 'Missing file', 'local-webp-converter-reference-migrator' ),
						'error'        => __( 'Error', 'local-webp-converter-reference-migrator' ),
						'conflict'     => __( 'Conflict', 'local-webp-converter-reference-migrator' ),
						'rolled_back'  => __( 'Rolled back', 'local-webp-converter-reference-migrator' ),
					),
				),
			)
		);
	}

	/**
	 * Handle control action POST submissions.
	 */
	public static function handle_control() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'local-webp-converter-reference-migrator' ), 403 );
		}
		check_admin_referer( 'wdg_webp_control' );
		$op = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		try {
			self::execute_action( $op );
		} catch ( Throwable $e ) {
			update_option( 'wdg_webp_last_error', $e->getMessage(), false );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=wdg-local-webp' ) );
		exit;
	}

	/**
	 * Handle Settings form POST submission.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'local-webp-converter-reference-migrator' ), 403 );
		}
		check_admin_referer( 'wdg_webp_settings' );

		$new = array(
			'quality'                  => isset( $_POST['quality'] ) ? max( 50, min( 100, absint( wp_unslash( $_POST['quality'] ) ) ) ) : 82,
			'max_megapixels'           => isset( $_POST['max_megapixels'] ) ? max( 4, min( 64, absint( wp_unslash( $_POST['max_megapixels'] ) ) ) ) : 16,
			'skip_if_larger'           => ! empty( $_POST['skip_if_larger'] ),
			'auto_convert'             => ! empty( $_POST['auto_convert'] ),
			'output_buffer'            => ! empty( $_POST['output_buffer'] ),
			'delete_data_on_uninstall' => ! empty( $_POST['delete_data_on_uninstall'] ),
		);
		update_option( WDG_WEBP_OPTION_SETTINGS, $new, false );
		wp_safe_redirect( add_query_arg( 'wdg_webp_saved', '1', admin_url( 'tools.php?page=wdg-local-webp' ) ) );
		exit;
	}

	/**
	 * AJAX worker heartbeat invoked while the admin dashboard is open.
	 */
	public static function ajax_tick() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Insufficient permissions.', 'local-webp-converter-reference-migrator' ), 403 );
		}
		check_ajax_referer( 'wdg_webp_tick' );
		$work = self::tick( 5 );
		wp_send_json_success(
			array(
				'work'   => $work,
				'status' => WDG_WebP_Store::status(),
			)
		);
	}

	/**
	 * Render Tools -> Local WebP dashboard and settings screen.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$status   = WDG_WebP_Store::status();
		$settings = wdg_webp_get_settings();
		$encoder  = $status['encoder'];
		?>
		<div class="wrap wdg-webp-wrap">
			<h1><?php esc_html_e( 'Local WebP Converter & Reference Migrator', 'local-webp-converter-reference-migrator' ); ?></h1>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect flag.
			if ( ! empty( $_GET['wdg_webp_saved'] ) ) :
				?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'local-webp-converter-reference-migrator' ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'none' === $encoder ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Neither PHP Imagick nor GD with WebP support was detected on this server. Please enable WebP support in PHP before starting conversion.', 'local-webp-converter-reference-migrator' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! empty( $status['cron_disabled'] ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'WP-Cron is disabled on this site. Keep this page open during migration or run the WP-CLI worker (`wp wdg-webp run`) via a server cron job.', 'local-webp-converter-reference-migrator' ); ?></p></div>
			<?php endif; ?>

			<p class="description">
				<?php
				printf(
					/* translators: 1: encoder name, 2: WebP quality */
					esc_html__( 'Active encoder: %1$s · WebP quality: %2$d · Attachment IDs, alt text, and transparency are preserved · Original files stay safely on disk.', 'local-webp-converter-reference-migrator' ),
					esc_html( strtoupper( (string) $encoder ) ),
					(int) $settings['quality']
				);
				?>
			</p>

			<div class="wdg-webp-card">
				<h2><?php esc_html_e( 'Migration Queue & Live Status', 'local-webp-converter-reference-migrator' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wdg-webp-controls">
					<?php wp_nonce_field( 'wdg_webp_control' ); ?>
					<input type="hidden" name="action" value="wdg_webp_control" />
					<button type="submit" name="operation" value="start" class="button button-primary"><?php esc_html_e( 'Scan & Convert All Existing Images', 'local-webp-converter-reference-migrator' ); ?></button>
					<button type="submit" name="operation" value="pause" class="button"><?php esc_html_e( 'Pause', 'local-webp-converter-reference-migrator' ); ?></button>
					<button type="submit" name="operation" value="resume" class="button"><?php esc_html_e( 'Resume', 'local-webp-converter-reference-migrator' ); ?></button>
					<button type="submit" name="operation" value="retry" class="button"><?php esc_html_e( 'Retry Skipped / Errors', 'local-webp-converter-reference-migrator' ); ?></button>
					<button type="submit" name="operation" value="references" class="button"><?php esc_html_e( 'Re-Scan DB References', 'local-webp-converter-reference-migrator' ); ?></button>
					<button type="submit" name="operation" value="rollback" class="button wdg-webp-btn-rollback"><?php esc_html_e( 'Rollback DB Changes', 'local-webp-converter-reference-migrator' ); ?></button>
				</form>

				<div id="wdg-webp-status" class="wdg-webp-status" role="status" aria-live="polite">
					<p><?php esc_html_e( 'Loading status…', 'local-webp-converter-reference-migrator' ); ?></p>
				</div>
			</div>

			<div class="wdg-webp-card">
				<h2><?php esc_html_e( 'Conversion Settings', 'local-webp-converter-reference-migrator' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Quality applies to new files. Existing converted files retain their original quality. The size guard also checks cached files before first activation; already active mappings remain unchanged.', 'local-webp-converter-reference-migrator' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'wdg_webp_settings' ); ?>
					<input type="hidden" name="action" value="wdg_webp_save_settings" />
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="wdg-webp-quality"><?php esc_html_e( 'WebP Quality (50–100)', 'local-webp-converter-reference-migrator' ); ?></label></th>
							<td>
								<input type="number" id="wdg-webp-quality" name="quality" min="50" max="100" value="<?php echo esc_attr( (string) $settings['quality'] ); ?>" class="small-text" />
								<p class="description"><?php esc_html_e( 'Recommended: 80–85 for a strong balance of crisp visual quality and small file size.', 'local-webp-converter-reference-migrator' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="wdg-webp-mp"><?php esc_html_e( 'Max Image Size (Megapixels)', 'local-webp-converter-reference-migrator' ); ?></label></th>
							<td>
								<input type="number" id="wdg-webp-mp" name="max_megapixels" min="4" max="64" value="<?php echo esc_attr( (string) $settings['max_megapixels'] ); ?>" class="small-text" />
								<p class="description"><?php esc_html_e( 'Protects PHP memory by skipping oversized raw files above this megapixel threshold (default: 16 MP).', 'local-webp-converter-reference-migrator' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Optimization Guards', 'local-webp-converter-reference-migrator' ); ?></th>
							<td>
								<label><input type="checkbox" name="skip_if_larger" value="1" <?php checked( $settings['skip_if_larger'] ); ?> /> <?php esc_html_e( 'Skip conversion if the WebP file is not smaller than the original', 'local-webp-converter-reference-migrator' ); ?></label><br />
								<label><input type="checkbox" name="auto_convert" value="1" <?php checked( $settings['auto_convert'] ); ?> /> <?php esc_html_e( 'Automatically queue newly uploaded media', 'local-webp-converter-reference-migrator' ); ?></label><br />
								<label><input type="checkbox" name="output_buffer" value="1" <?php checked( $settings['output_buffer'] ); ?> /> <?php esc_html_e( 'Rewrite remaining old image URLs in rendered frontend HTML/inline CSS as a fallback', 'local-webp-converter-reference-migrator' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Uninstall Cleanup', 'local-webp-converter-reference-migrator' ); ?></th>
							<td>
								<label><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( $settings['delete_data_on_uninstall'] ); ?> /> <?php esc_html_e( 'Remove plugin database tables and options on uninstall (never deletes your image files)', 'local-webp-converter-reference-migrator' ); ?></label>
							</td>
						</tr>
					</table>
					<p class="submit">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save Settings', 'local-webp-converter-reference-migrator' ); ?></button>
					</p>
				</form>
			</div>

			<p class="wdg-webp-footer">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to Webdesign Geppert */
						__( 'Developed by %s · 100%% local WebP conversion without external APIs or credit limits.', 'local-webp-converter-reference-migrator' ),
						'<a href="https://webdesign-geppert.de/" target="_blank" rel="noopener noreferrer">Webdesign Geppert</a>'
					),
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * WP-CLI handler (`wp wdg-webp status|start|run|pause|resume|retry|references|rollback|enqueue`).
	 *
	 * @param string[]            $args  Positional CLI args.
	 * @param array<string,mixed> $assoc Associative CLI flags.
	 */
	public static function cli( $args, $assoc ) {
		$action = $args[0] ?? 'status';
		if ( 'status' === $action ) {
			WP_CLI::line( (string) wp_json_encode( WDG_WebP_Store::status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
			return;
		}
		if ( 'enqueue' === $action ) {
			try {
				foreach ( array_slice( $args, 1 ) as $id ) { WDG_WebP_Store::enqueue( (int) $id ); }
			} catch ( Throwable $e ) { WP_CLI::error( $e->getMessage() ); return; }
			WP_CLI::success( 'Queued.' );
			return;
		}
		if ( 'run' === $action ) {
			$batches = max( 1, min( 10000, (int) ( $assoc['batches'] ?? 1 ) ) );
			$seconds = (int) ( $assoc['seconds'] ?? 8 );
			for ( $i = 0; $i < $batches; $i++ ) {
				$r = self::tick( $seconds );
				WP_CLI::line( (string) wp_json_encode( $r ) );
				if ( ! empty( $r['error'] ) ) {
					WP_CLI::error( (string) $r['error'] );
				}
				if ( ! empty( $r['paused'] ) || ! empty( $r['busy'] ) || ( isset( $r['steps'] ) && 0 === (int) $r['steps'] ) ) {
					break;
				}
			}
			return;
		}
		try {
			self::execute_action( $action );
			WP_CLI::success( $action );
		} catch ( Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
	}
}
