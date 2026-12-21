<?php
/**
 * Transactional reference rewriter, serialized-safe value walker,
 * multi-cache invalidator, and guarded rollback engine.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgLocalWebpMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WDG_WebP_Conflict extends RuntimeException {}

final class WDG_WebP_References {

	/**
	 * Per-batch mapping cache: relative_source_path => relative_target_path|null.
	 *
	 * @var array<string,string|null>
	 */
	private static $cache = array();

	/**
	 * Reset in-memory mapping lookup cache.
	 */
	public static function reset_cache() {
		self::$cache = array();
	}

	/**
	 * Tables and columns scanned during reference migration.
	 * Order records, customer data, transient options, and GUIDs are intentionally excluded.
	 *
	 * @return array<int,array{0:string,1:string,2:string[],3:string}>
	 */
	public static function tables() {
		global $wpdb;
		return array(
			array( $wpdb->posts, 'ID', array( 'post_content', 'post_excerpt' ), "post_type NOT IN ('shop_order','shop_order_refund')" ),
			array( $wpdb->postmeta, 'meta_id', array( 'meta_value' ), "meta_key NOT IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes') AND post_id NOT IN (SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('shop_order','shop_order_refund'))" ),
			array( $wpdb->options, 'option_id', array( 'option_value' ), "option_name NOT LIKE 'wdg\\_webp\\_%' AND option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' AND option_name NOT IN ('cron','rewrite_rules')" ),
			array( $wpdb->termmeta, 'meta_id', array( 'meta_value' ), '1=1' ),
			array( $wpdb->term_taxonomy, 'term_taxonomy_id', array( 'description' ), '1=1' ),
		);
	}

	/**
	 * Ensure target table uses transactional InnoDB engine before writing.
	 *
	 * @param string $table Table name.
	 * @throws RuntimeException If table is not InnoDB.
	 */
	public static function assert_transactional( $table ) {
		global $wpdb;
		static $checked = array();
		if ( isset( $checked[ $table ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$engine = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			)
		);
		if ( 'innodb' !== strtolower( (string) $engine ) ) {
			throw new RuntimeException( 'Transactional InnoDB table required: ' . $table );
		}
		$checked[ $table ] = true;
	}

	/**
	 * Compare-and-swap column update with recovery journal entry.
	 *
	 * @param string $table       Table name.
	 * @param string $pk          Primary key column name.
	 * @param int    $id          Row ID.
	 * @param string $column      Column name.
	 * @param string $old         Expected current value.
	 * @param string $new         Replacement value.
	 * @param bool   $transaction Whether to wrap in its own transaction.
	 * @return bool
	 * @throws WDG_WebP_Conflict|RuntimeException On concurrent edit or DB error.
	 */
	public static function change( $table, $pk, $id, $column, $old, $new, $transaction = true ) {
		global $wpdb;
		if ( $old === $new ) {
			return false;
		}
		foreach ( array( $table, $pk, $column ) as $identifier ) {
			if ( ! preg_match( '/^[a-zA-Z0-9_]+$/', (string) $identifier ) ) {
				throw new RuntimeException( 'Invalid SQL identifier.' );
			}
		}

		self::assert_transactional( $table );
		self::assert_transactional( WDG_WebP_Store::table( 'journal' ) );

		if ( $transaction ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new RuntimeException( __( 'Reference transaction could not start. Retry the reference sweep.', 'wdg-local-webp-migrator' ) );
			}
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifiers strictly validated by regex above.
			$n = $wpdb->query(
				$wpdb->prepare(
					"UPDATE `{$table}` SET `{$column}` = %s WHERE `{$pk}` = %d AND BINARY `{$column}` = BINARY %s",
					$new,
					$id,
					$old
				)
			);
			if ( 1 !== $n ) {
				throw new WDG_WebP_Conflict( 'Record changed during processing: ' . $table . ' #' . $id . ' ' . $column );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->insert(
				WDG_WebP_Store::table( 'journal' ),
				array(
					'table_name'  => $table,
					'pk_name'     => $pk,
					'row_id'      => (int) $id,
					'column_name' => $column,
					'old_value'   => $old,
					'new_hash'    => hash( 'sha256', $new ),
					'status'      => 'applied',
				)
			);
			if ( ! $ok ) {
				throw new RuntimeException( 'Reference recovery journal could not be saved.' );
			}
			if ( $transaction ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					throw new RuntimeException( __( 'Reference commit could not be confirmed. Retry the reference sweep.', 'wdg-local-webp-migrator' ) );
				}
			}
		} catch ( Throwable $e ) {
			if ( $transaction ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( 'ROLLBACK' );
			}
			throw $e;
		}
		return true;
	}

	/**
	 * Extract relative local uploads path from a candidate URL (rejecting foreign hosts and traversals).
	 *
	 * @param string $url Candidate URL.
	 * @return string|null
	 */
	private static function relative_url( $url ) {
		$uploads = wp_get_upload_dir();
		$base    = wp_parse_url( (string) $uploads['baseurl'] );
		$parsed  = wp_parse_url( str_starts_with( $url, '//' ) ? 'https:' . $url : $url );
		if ( ! $parsed ) {
			return null;
		}
		if ( ! empty( $parsed['host'] ) && strcasecmp( (string) $parsed['host'], (string) ( $base['host'] ?? '' ) ) !== 0 ) {
			return null;
		}
		if ( ! empty( $parsed['host'] ) ) {
			// Default HTTP/HTTPS ports remain compatible with historical local URLs.
			// A non-default port identifies a different uploads service.
			$port = static function ( $parts ) {
				$value = (int) ( $parts['port'] ?? 0 );
				$default = 'http' === strtolower( (string) ( $parts['scheme'] ?? 'https' ) ) ? 80 : 443;
				return $value === $default ? 0 : $value;
			};
			if ( $port( $parsed ) !== $port( $base ) ) { return null; }
		}
		$path   = rawurldecode( (string) ( $parsed['path'] ?? '' ) );
		$prefix = rtrim( rawurldecode( (string) ( $base['path'] ?? '' ) ), '/' ) . '/';
		if ( ! str_starts_with( $path, $prefix ) ) {
			return null;
		}
		$relative = substr( $path, strlen( $prefix ) );
		if ( ! $relative || preg_match( '~(^|/)\.\.?(/|$)~', $relative ) ) {
			return null;
		}
		return $relative;
	}

	/**
	 * Find all local non-WebP uploads image URLs inside a text blob (including JSON-escaped slashes).
	 *
	 * @param string $text Input text.
	 * @return array<string,string> Map of matched_url => relative_path.
	 */
	private static function candidates( $text ) {
		$normalized = str_replace( array( '\\/', '\\u002F', '\\u002f' ), '/', $text );
		$base       = (string) wp_parse_url( (string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		$pattern    = '~(?:(?:https?:)?//[^\s<>"\x27\\\\/]+)?' . preg_quote( rtrim( $base, '/' ) . '/', '~' ) . '[^\s<>"\x27\\\\()\[\]{}?#&]+?\.(?:jpe?g|png|gif|bmp|avif|tiff?|heic|heif)(?=$|[\s<>"\x27\\\\()\[\]{}?#&,])~i';

		preg_match_all( $pattern, $normalized, $matches );
		$found = array();
		foreach ( $matches[0] as $url ) {
			$relative = self::relative_url( $url );
			if ( null !== $relative ) {
				$found[ $url ] = $relative;
			}
		}
		return $found;
	}

	/**
	 * Quick check whether a value contains any local image URL candidates.
	 *
	 * @param mixed $value String or array/scalar.
	 * @return bool
	 */
	public static function has_candidates( $value ) {
		return (bool) self::candidates( is_string( $value ) ? $value : maybe_serialize( $value ) );
	}

	/**
	 * Batch-lookup active WebP mappings for a list of relative paths.
	 *
	 * @param string[] $paths    Relative paths.
	 * @param bool     $discover Whether to enqueue unregistered local files found on disk.
	 */
	private static function lookup( $paths, $discover ) {
		global $wpdb;
		$missing = array();
		foreach ( array_unique( $paths ) as $path ) {
			if ( ! array_key_exists( $path, self::$cache ) ) {
				$missing[ $path ] = hash( 'sha256', $path );
			}
		}
		if ( ! empty( $missing ) ) {
			$t = WDG_WebP_Store::table( 'maps' );
			foreach ( array_chunk( $missing, 200, true ) as $chunk ) {
				$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT source_path, target_path FROM {$t} WHERE active = 1 AND source_hash IN ({$marks})",
						array_values( $chunk )
					),
					ARRAY_A
				);
				if ( ! is_array( $rows ) || $wpdb->last_error ) { throw new RuntimeException( 'Image reference mappings could not be read. Retry the reference sweep.' ); }
				foreach ( $chunk as $path => $hash ) {
					self::$cache[ $path ] = null;
				}
				foreach ( (array) $rows as $row ) {
					self::$cache[ $row['source_path'] ] = $row['target_path'];
				}
			}
		}
		if ( $discover ) {
			foreach ( array_unique( $paths ) as $path ) {
				if ( empty( self::$cache[ $path ] ) ) {
					try {
						WDG_WebP_Converter::path( $path );
					} catch ( Throwable $e ) {
						// Missing local files remain untouched.
						continue;
					}
					// A queue failure must stop the sweep before its checkpoint advances.
					WDG_WebP_Store::enqueue( 0, $path );
				}
			}
		}
	}

	/**
	 * Rewrite converted image URLs in a text string (preserving JSON escape forms and query strings).
	 *
	 * @param string $text     Input text/HTML/JSON.
	 * @param bool   $discover Enqueue newly discovered local uploads files.
	 * @return string
	 */
	public static function text( $text, $discover = false ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return $text;
		}
		$found = self::candidates( $text );
		if ( empty( $found ) ) {
			return $text;
		}
		self::lookup( array_values( $found ), $discover );

		$replace = array();
		foreach ( $found as $url => $relative ) {
			$target = self::$cache[ $relative ] ?? null;
			if ( ! $target || ! str_starts_with( $target, $relative . '.wdg-' ) ) {
				continue;
			}
			// Store only the suffix: preserve every original slash escape byte.
			$replace[ $url ] = substr( $target, strlen( $relative ) );
		}
		if ( empty( $replace ) ) {
			return $text;
		}

		uksort(
			$replace,
			static function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		$slash_forms = array( '/', '\\/', '\\u002F', '\\u002f' );
		$slash_pattern = '(?:' . implode( '|', array_map( static function ( $s ) { return preg_quote( $s, '~' ); }, $slash_forms ) ) . ')';
		$escaped_keys = array_map(
			static function ( $s ) use ( $slash_pattern ) {
				return str_replace( '/', $slash_pattern, preg_quote( $s, '~' ) );
			},
			array_keys( $replace )
		);
		// Keep compiled patterns bounded independently of the gallery size. Only
		// return the replacement after every chunk succeeds; null is never content.
		$chunks = array(); $chunk = array(); $length = 0;
		foreach ( $escaped_keys as $key ) {
			$size = strlen( $key ) + 1;
			if ( $size > 8192 ) { throw new RuntimeException( 'Image reference exceeds the replacement limit.' ); }
			if ( $chunk && $length + $size > 8192 ) { $chunks[] = $chunk; $chunk = array(); $length = 0; }
			$chunk[] = $key; $length += $size;
		}
		if ( $chunk ) { $chunks[] = $chunk; }
		foreach ( $chunks as $keys ) {
			// A relative replacement must not match the path suffix of a foreign URL.
			$pattern = '~(?<![^\s<>"\x27()\[{}=,:])(?:' . implode( '|', $keys ) . ')(?=$|[\s<>"\x27\\\\()\[\]{}?#&,])~';
			$rewritten = preg_replace_callback(
				$pattern,
				static function ( $m ) use ( $replace ) {
					$url = str_replace( array( '\\/', '\\u002F', '\\u002f' ), '/', $m[0] );
					return $m[0] . $replace[ $url ];
				},
				$text
			);
			if ( null === $rewritten ) { throw new RuntimeException( 'Image reference replacement failed.' ); }
			$text = $rewritten;
		}
		return $text;
	}

	/**
	 * Safely walk strings, arrays, and PHP-serialized arrays (skipping serialized objects).
	 *
	 * @param mixed $raw      Raw DB value.
	 * @param bool  $discover Enqueue unregistered files.
	 * @param int   $depth    Recursion depth.
	 * @return mixed
	 * @throws RuntimeException On excessive nesting depth.
	 */
	public static function value( $raw, $discover = false, $depth = 0 ) {
		if ( $depth > 30 ) {
			throw new RuntimeException( 'Nested reference data exceeds depth limit.' );
		}
		if ( is_string( $raw ) && is_serialized( $raw ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- Safe unserialize with allowed_classes => false.
			$decoded = @unserialize( $raw, array( 'allowed_classes' => false, 'max_depth' => 32 ) );
			if ( false === $decoded && 'b:0;' !== $raw ) {
				throw new RuntimeException( 'Invalid or excessively nested serialized reference data.' );
			}
			$remaining = 10000;
			if ( self::has_object( $decoded, $depth, $remaining ) ) {
				return $raw;
			}
			$changed = self::value( $decoded, $discover, $depth + 1 );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			return ( $changed === $decoded ) ? $raw : serialize( $changed );
		}
		if ( is_array( $raw ) ) {
			$result = array();
			foreach ( $raw as $key => $val ) {
				$result[ $key ] = self::value( $val, $discover, $depth + 1 );
			}
			return $result;
		}
		return is_string( $raw ) ? self::text( $raw, $discover ) : $raw;
	}

	/**
	 * Check whether a decoded structure contains any PHP object.
	 *
	 * @param mixed $v Value to inspect.
	 * @return bool
	 */
	private static function has_object( $v, $depth, &$remaining ) {
		// Bound this preflight too: serialized arrays can contain cycles or shared
		// branches. Reject before rewriting; never partially save rejected values.
		if ( $depth > 30 || --$remaining < 0 ) {
			throw new RuntimeException( 'Nested reference data exceeds inspection limit.' );
		}
		if ( is_object( $v ) ) {
			return true;
		}
		if ( is_array( $v ) ) {
			foreach ( $v as $child ) {
				if ( self::has_object( $child, $depth + 1, $remaining ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Keyset-paginated reference sweep across supported WordPress tables.
	 *
	 * @param int $limit Max rows per step.
	 * @return bool True if sweep work ran.
	 * @throws RuntimeException On DB error.
	 */
	public static function sweep_step( $limit = 75 ) {
		global $wpdb;
		$state = get_option( 'wdg_webp_refs', array() );
		if ( ! is_array( $state ) || empty( $state ) || ! empty( $state['done'] ) ) {
			if ( ! get_option( 'wdg_webp_refs_dirty' ) ) {
				return false;
			}
			$state = array(
				'table'     => 0,
				'cursor'    => 0,
				'rows'      => 0,
				'changes'   => 0,
				'conflicts' => 0,
				'done'      => false,
			);
			update_option( 'wdg_webp_refs_dirty', 0, false );
		}

		$tables = self::tables();
		if ( $state['table'] >= count( $tables ) ) {
			$state['done'] = true;
			update_option( 'wdg_webp_refs', $state, false );
			if ( ! empty( $state['changes'] ) ) {
				self::purge_caches();
			}
			return true;
		}

		list( $table, $pk, $columns, $where ) = $tables[ $state['table'] ];
		$cursor = absint( $state['cursor'] );
		$select = '`' . $pk . '`,' . implode(
			',',
			array_map(
				static function ( $c ) {
					return '`' . $c . '`';
				},
				$columns
			)
		);

		$base    = rtrim( (string) wp_parse_url( (string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH ), '/' ) . '/';
		$clauses = array();
		foreach ( $columns as $column ) {
			// Normalize only the selection expression. Never decode/re-encode stored
			// JSON: a URL may mix all valid slash escape forms in the same path.
			$clauses[] = $wpdb->prepare(
				"REPLACE(REPLACE(REPLACE(`{$column}`, %s, %s), %s, %s), %s, %s) LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'\\/', '/', '\\u002F', '/', '\\u002f', '/', '%' . $wpdb->esc_like( $base ) . '%'
			);
		}

		$limit_int = max( 1, min( 500, (int) $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$select} FROM `{$table}` WHERE `{$pk}` > %d AND ({$where}) AND (" . implode( ' OR ', $clauses ) . ") ORDER BY `{$pk}` ASC LIMIT %d",
				$cursor,
				$limit_int
			),
			ARRAY_A
		);

		if ( $wpdb->last_error ) {
			throw new RuntimeException( $wpdb->last_error );
		}

		self::reset_cache();
		$paths = array();
		foreach ( (array) $rows as $row ) {
			foreach ( $columns as $column ) {
				$paths = array_merge( $paths, array_values( self::candidates( (string) $row[ $column ] ) ) );
			}
		}
		self::lookup( $paths, false );

		foreach ( (array) $rows as $row ) {
			foreach ( $columns as $column ) {
				$old = $row[ $column ];
				$new = self::value( $old, true );
				if ( $new !== $old ) {
					try {
						self::change( $table, $pk, (int) $row[ $pk ], $column, $old, $new );
						self::invalidate_row_cache( $table, (int) $row[ $pk ] );
						++$state['changes'];
					} catch ( WDG_WebP_Conflict $e ) {
						++$state['conflicts'];
						WDG_WebP_Store::dirty_references();
					}
				}
			}
			++$state['rows'];
			$state['cursor'] = (int) $row[ $pk ];
		}

		if ( count( (array) $rows ) < $limit_int ) {
			++$state['table'];
			$state['cursor'] = 0;
		}
		update_option( 'wdg_webp_refs', $state, false );
		return true;
	}

	/**
	 * Invalidate WordPress object cache entries for an updated DB row.
	 *
	 * @param string $table Table name.
	 * @param int    $id    Primary key value.
	 */
	public static function invalidate_row_cache( $table, $id ) {
		global $wpdb;
		if ( $table === $wpdb->posts ) {
			clean_post_cache( $id );
		} elseif ( $table === $wpdb->postmeta ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$pid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_id = %d", $id ) );
			if ( $pid > 0 ) {
				wp_cache_delete( $pid, 'post_meta' );
				clean_post_cache( $pid );
			}
		} elseif ( $table === $wpdb->termmeta ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$tid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_id = %d", $id ) );
			if ( $tid > 0 ) {
				wp_cache_delete( $tid, 'term_meta' );
				clean_term_cache( $tid );
			}
		} elseif ( $table === $wpdb->term_taxonomy ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$tid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $id ) );
			if ( $tid > 0 ) {
				clean_term_cache( $tid );
			}
		} elseif ( $table === $wpdb->options ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$name = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_id = %d", $id ) );
			if ( '' !== $name ) {
				wp_cache_delete( $name, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
			}
		}
	}

	/**
	 * Safely purge popular WordPress page caches & page-builder static CSS caches.
	 */
	public static function purge_caches() {
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			do_action( 'litespeed_purge_all' );
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache( true );
		}
		if ( is_callable( array( 'ET_Core_PageResource', 'remove_static_resources' ) ) ) {
			ET_Core_PageResource::remove_static_resources( 'all', 'all' );
		}
		if ( class_exists( 'Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
		do_action( 'wdg_webp_references_updated' );
		update_option( 'wdg_webp_cache_cleared_at', gmdate( 'c' ), false );
	}

	/**
	 * Roll back journaled DB updates in reverse order, skipping rows edited since conversion.
	 *
	 * @param int $limit Rows to restore per step.
	 * @return int Number of journal rows processed.
	 * @throws RuntimeException On invalid identifier or concurrent write.
	 */
	public static function rollback_step( $limit = 50 ) {
		global $wpdb;
		update_option( 'wdg_webp_paused', 1, false );
		update_option( 'wdg_webp_enabled', 0, false );

		$t         = WDG_WebP_Store::table( 'journal' );
		$limit_int = max( 1, min( 200, (int) $limit ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'applied' ORDER BY id DESC LIMIT %d", $limit_int ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || $wpdb->last_error ) { throw new RuntimeException( 'Rollback journal could not be read. Retry rollback.' ); }

		foreach ( (array) $rows as $row ) {
			$table  = (string) $row['table_name'];
			$pk     = (string) $row['pk_name'];
			$column = (string) $row['column_name'];
			foreach ( array( $table, $pk, $column ) as $s ) {
				if ( ! preg_match( '/^[a-zA-Z0-9_]+$/', $s ) ) {
					throw new RuntimeException( 'Invalid journal identifier.' );
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$current_row = $wpdb->get_row( $wpdb->prepare( "SELECT `{$column}` FROM `{$table}` WHERE `{$pk}` = %d", (int) $row['row_id'] ), ARRAY_A );
			if ( $wpdb->last_error ) { throw new RuntimeException( 'Rollback target could not be read. Retry rollback.' ); }
			$current = is_array( $current_row ) && array_key_exists( $column, $current_row ) ? $current_row[ $column ] : null;
			if ( null === $current || hash( 'sha256', (string) $current ) !== $row['new_hash'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				if ( false === $wpdb->update( $t, array( 'status' => 'conflict' ), array( 'id' => (int) $row['id'] ) ) ) { throw new RuntimeException( 'Rollback conflict could not be recorded. Retry rollback.' ); }
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			self::assert_transactional( $table ); self::assert_transactional( $t );
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) { throw new RuntimeException( 'Rollback transaction could not start.' ); }
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$n = $wpdb->query(
				$wpdb->prepare(
					"UPDATE `{$table}` SET `{$column}` = %s WHERE `{$pk}` = %d AND BINARY `{$column}` = BINARY %s",
					$row['old_value'],
					(int) $row['row_id'],
					$current
				)
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( 1 !== $n || false === $wpdb->update( $t, array( 'status' => 'restored' ), array( 'id' => (int) $row['id'] ) ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( 'ROLLBACK' );
				throw new RuntimeException( 'Rollback changed concurrently.' );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $wpdb->query( 'COMMIT' ) ) { $wpdb->query( 'ROLLBACK' ); throw new RuntimeException( 'Rollback commit could not be confirmed. Retry rollback.' ); }
			self::invalidate_row_cache( $table, (int) $row['row_id'] );
		}

		if ( empty( $rows ) ) {
			$maps = WDG_WebP_Store::table( 'maps' );
			$jobs = WDG_WebP_Store::table( 'jobs' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::assert_transactional( $maps ); self::assert_transactional( $jobs );
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) { throw new RuntimeException( 'Rollback completion transaction could not start.' ); }
			try {
				if ( false === $wpdb->query( "UPDATE {$maps} SET active = 0" ) || false === $wpdb->query( "UPDATE {$jobs} SET status = 'rolled_back' WHERE status IN ('done','done_warning','working','pending')" ) || false === $wpdb->query( 'COMMIT' ) ) {
					throw new RuntimeException( 'Rollback completion could not be saved. Retry rollback.' );
				}
			} catch ( Throwable $e ) { $wpdb->query( 'ROLLBACK' ); throw $e; }
			update_option( 'wdg_webp_rollback', 0, false );
			if ( get_option( 'wdg_webp_rollback' ) ) { throw new RuntimeException( 'Rollback completion flag could not be saved. Retry rollback.' ); }
			WDG_WebP_Store::bust_active_maps_cache();
			self::purge_caches();
		}

		return count( (array) $rows );
	}
}
