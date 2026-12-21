<?php
/**
 * Local WebP image converter supporting Imagick (primary) and GD (fallback),
 * with EXIF auto-orientation, transparency preservation, skip-if-larger guard,
 * and transactional attachment metadata updates.
 *
 * Copyright (C) 2026 Marc Geppert (Webdesign Geppert)
 *
 * @package WdgLocalWebpMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WDG_WebP_Converter {

	/**
	 * Detect the best available local WebP encoder on this PHP server.
	 *
	 * @return string `'imagick'`, `'gd'`, or `'none'`.
	 */
	public static function detect_encoder() {
		if ( class_exists( 'Imagick' ) ) {
			try {
				$formats = Imagick::queryFormats( 'WEBP' );
				if ( ! empty( $formats ) ) {
					return 'imagick';
				}
			} catch ( Throwable $e ) {
				// Fall through to GD check.
			}
		}
		if ( function_exists( 'imagewebp' ) && function_exists( 'gd_info' ) ) {
			$info = gd_info();
			if ( ! empty( $info['WebP Support'] ) ) {
				return 'gd';
			}
		}
		return 'none';
	}

	/**
	 * Resolve and sandbox a relative path inside wp-content/uploads.
	 *
	 * @param string $relative Relative path inside uploads.
	 * @param bool   $exists   Whether the file itself must already exist.
	 * @return string Absolute normalized path.
	 * @throws RuntimeException On traversal or missing file.
	 */
	public static function path( $relative, $exists = true ) {
		$u    = wp_get_upload_dir();
		$base = realpath( (string) $u['basedir'] );
		if ( ! $base || ! $relative || str_contains( $relative, "\0" ) || str_contains( $relative, '\\' ) || preg_match( '~(^|/)\.\.?(/|$)~', $relative ) || '/' === $relative[0] ) {
			throw new RuntimeException( 'Unsafe uploads path.' );
		}
		$path  = $base . '/' . $relative;
		$check = realpath( $exists ? $path : dirname( $path ) );
		if ( ! $check || ( $check !== $base && ! str_starts_with( $check, $base . DIRECTORY_SEPARATOR ) && ! str_starts_with( $check, $base . '/' ) ) ) {
			throw new RuntimeException( $exists ? 'Missing local file or path outside uploads.' : 'Invalid output directory.' );
		}
		return $path;
	}

	/**
	 * Detect animated GIF, APNG, or animated AVIF so animations are retained untouched.
	 *
	 * @param string $file Absolute file path.
	 * @param string $mime Detected MIME type.
	 * @return bool
	 */
	public static function is_animated( $file, $mime ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$bytes = file_get_contents( $file );
		if ( ! is_string( $bytes ) ) {
			return false;
		}
		if ( 'image/png' === $mime ) {
			return false !== strpos( $bytes, 'acTL' );
		}
		if ( 'image/avif' === $mime ) {
			return false !== strpos( substr( $bytes, 0, 80 ), 'avis' );
		}
		if ( 'image/gif' !== $mime ) {
			return false;
		}

		$n = strlen( $bytes );
		if ( $n < 13 ) {
			return true;
		}
		$packed = ord( $bytes[10] );
		$i      = 13 + ( ( $packed & 128 ) ? 3 * ( 2 ** ( ( $packed & 7 ) + 1 ) ) : 0 );
		$frames = 0;

		while ( $i < $n ) {
			$b = ord( $bytes[ $i++ ] );
			if ( 0x3b === $b ) {
				break;
			}
			if ( 0x2c === $b ) {
				if ( ++$frames > 1 || $i + 9 > $n ) {
					return true;
				}
				$packed = ord( $bytes[ $i + 8 ] );
				$i     += 9;
				if ( $packed & 128 ) {
					$i += 3 * ( 2 ** ( ( $packed & 7 ) + 1 ) );
				}
				++$i;
			} elseif ( 0x21 === $b ) {
				++$i;
			} else {
				return true;
			}
			while ( $i < $n ) {
				$len = ord( $bytes[ $i++ ] );
				if ( 0 === $len ) {
					break;
				}
				$i += $len;
			}
		}
		return false;
	}

	/**
	 * Convert a single local uploads image to WebP using Imagick or GD.
	 *
	 * @param string $relative Relative path inside wp-content/uploads.
	 * @return string Relative target WebP path (or original path if already WebP).
	 * @throws DomainException  For skippable cases (animated, too large, larger WebP output, memory limit).
	 * @throws RuntimeException For hard I/O or encoder failures.
	 */
	public static function convert_file( $relative ) {
		global $wpdb;

		$settings = wdg_webp_get_settings();
		$quality  = (int) $settings['quality'];
		$max_px   = (int) $settings['max_megapixels'] * 1000000;

		$source = self::path( $relative );
		$info   = @getimagesize( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $info || empty( $info[0] ) || empty( $info[1] ) ) {
			throw new RuntimeException( 'Invalid image: ' . $relative );
		}
		if ( 'image/webp' === $info['mime'] ) {
			return $relative;
		}
		$src_size = (int) filesize( $source );
		if ( $info[0] * $info[1] > $max_px || $src_size > 40 * 1024 * 1024 ) {
			throw new DomainException( 'Image exceeds processing limit: ' . $relative );
		}
		if ( self::is_animated( $source, $info['mime'] ) ) {
			throw new DomainException( 'Animated image retained: ' . $relative );
		}

		$input = hash_file( 'sha256', $source );
		$key   = hash( 'sha256', $relative );
		$t     = WDG_WebP_Store::table( 'maps' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE source_hash = %s", $key ), ARRAY_A );
		if ( $existing && $existing['input_hash'] === $input ) {
			$target = self::path( $existing['target_path'], false );
			if ( is_file( $target ) && hash_file( 'sha256', $target ) === $existing['output_hash'] ) {
				// Outputs are immutable, including their original quality. Apply the
				// current size policy to unpublished maps without breaking active URLs.
				if ( empty( $existing['active'] ) && ! empty( $settings['skip_if_larger'] ) && filesize( $target ) >= $src_size ) {
					throw new DomainException( 'Skipped because WebP output was not smaller than original: ' . $relative );
				}
				return $existing['target_path'];
			}
			throw new RuntimeException( 'Previously converted output is missing or changed: ' . $relative );
		}

		$encoder = self::detect_encoder();
		if ( 'none' === $encoder ) {
			throw new RuntimeException( 'Neither Imagick nor GD WebP encoding is available on this server.' );
		}

		$target_relative = $relative . '.wdg-' . substr( $input, 0, 12 ) . '.webp';
		$target          = self::path( $target_relative, false );
		if ( file_exists( $target ) ) {
			throw new RuntimeException( 'Output collision without matching conversion record: ' . $target_relative );
		}

		$temp = tempnam( dirname( $target ), '.wdg-webp-' );
		if ( ! $temp ) {
			throw new RuntimeException( 'Cannot create temporary output file.' );
		}

		try {
			$expected_w = (int) $info[0];
			$expected_h = (int) $info[1];

			if ( 'imagick' === $encoder ) {
				list( $expected_w, $expected_h ) = self::encode_imagick( $source, $temp, $quality );
			} else {
				list( $expected_w, $expected_h ) = self::encode_gd( $source, $temp, $info, $quality, $src_size );
			}

			$check    = @getimagesize( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$new_size = (int) filesize( $temp );
			if ( ! $check || 'image/webp' !== $check['mime'] || $check[0] !== $expected_w || $check[1] !== $expected_h || $new_size <= 0 ) {
				throw new RuntimeException( 'WebP verification failed.' );
			}

			if ( ! empty( $settings['skip_if_larger'] ) && $new_size >= $src_size ) {
				throw new DomainException( 'Skipped because WebP output was not smaller than original: ' . $relative );
			}

			if ( hash_file( 'sha256', $source ) !== $input ) {
				throw new RuntimeException( 'Source changed during conversion.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! rename( $temp, $target ) ) {
				throw new RuntimeException( 'Cannot publish converted file.' );
			}
			@chmod( $target, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod

			$record = array(
				'source_hash' => $key,
				'source_path' => $relative,
				'target_path' => $target_relative,
				'input_hash'  => $input,
				'output_hash' => hash_file( 'sha256', $target ),
				'old_bytes'   => $src_size,
				'new_bytes'   => $new_size,
				'active'      => 0,
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $wpdb->replace( $t, $record ) ) {
				@unlink( $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				throw new RuntimeException( 'Cannot save conversion mapping.' );
			}
			return $target_relative;
		} finally {
			if ( is_file( $temp ) ) {
				@unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	/**
	 * Encode WebP via Imagick with automatic EXIF orientation and alpha preservation.
	 *
	 * @param string $source  Source path.
	 * @param string $temp    Temp output path.
	 * @param int    $quality WebP quality (50-100).
	 * @return array{0:int,1:int} Final width and height.
	 */
	private static function encode_imagick( $source, $temp, $quality ) {
		$im = new Imagick();
		try {
			$im->readImage( $source );
			if ( method_exists( $im, 'autoOrient' ) ) {
				$im->autoOrient();
			}
			$w = $im->getImageWidth();
			$h = $im->getImageHeight();
			$im->stripImage();
			$im->setImageFormat( 'webp' );
			$im->setImageCompressionQuality( $quality );
			$im->setOption( 'webp:method', '4' );
			if ( ! $im->writeImage( 'webp:' . $temp ) ) {
				throw new RuntimeException( 'Imagick WebP encoder failed.' );
			}
			return array( $w, $h );
		} finally {
			$im->clear();
			$im->destroy();
		}
	}

	/**
	 * Encode WebP via GD with EXIF orientation normalization and alpha preservation.
	 *
	 * @param string             $source   Source path.
	 * @param string             $temp     Temp output path.
	 * @param array<int|string,mixed> $info Image info from getimagesize().
	 * @param int                $quality  WebP quality (50-100).
	 * @param int                $src_size Source byte size.
	 * @return array{0:int,1:int} Final width and height.
	 */
	private static function encode_gd( $source, $temp, $info, $quality, $src_size ) {
		$memory = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $memory > 0 && memory_get_usage( true ) + ( $info[0] * $info[1] * 12 ) + ( $src_size * 2 ) + ( 16 * 1024 * 1024 ) > $memory ) {
			throw new DomainException( 'Image exceeds available PHP memory.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = file_get_contents( $source );
		$src = is_string( $raw ) ? @imagecreatefromstring( $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $src ) {
			throw new DomainException( 'GD cannot decode ' . (string) $info['mime'] );
		}

		// Normalize JPEG EXIF orientation cleanly before encoding.
		if ( 'image/jpeg' === $info['mime'] && function_exists( 'exif_read_data' ) ) {
			$exif        = @exif_read_data( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$orientation = ! empty( $exif['Orientation'] ) ? (int) $exif['Orientation'] : 1;
			$src = self::orient_gd( $src, $orientation );
		}

		$w      = imagesx( $src );
		$h      = imagesy( $src );
		$canvas = imagecreatetruecolor( $w, $h );
		imagealphablending( $canvas, false );
		imagesavealpha( $canvas, true );
		imagefill( $canvas, 0, 0, imagecolorallocatealpha( $canvas, 0, 0, 0, 127 ) );
		imagecopy( $canvas, $src, 0, 0, 0, 0, $w, $h );
		imagedestroy( $src );

		try {
			if ( ! imagewebp( $canvas, $temp, $quality ) ) {
				throw new RuntimeException( 'GD WebP encoder failed.' );
			}
			return array( $w, $h );
		} finally {
			imagedestroy( $canvas );
		}
	}

	/** Normalize all eight EXIF orientations; GD angles are counterclockwise. */
	private static function orient_gd( $src, $orientation ) {
		if ( in_array( $orientation, array( 2, 4, 5, 7 ), true ) ) {
			if ( ! imageflip( $src, 4 === $orientation ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL ) ) {
				imagedestroy( $src );
				throw new RuntimeException( 'GD EXIF reflection failed.' );
			}
		}
		$angles = array( 3 => 180, 5 => 90, 6 => -90, 7 => -90, 8 => 90 );
		if ( isset( $angles[ $orientation ] ) ) {
			$rotated = imagerotate( $src, $angles[ $orientation ], 0 );
			imagedestroy( $src );
			if ( ! $rotated ) {
				throw new RuntimeException( 'GD EXIF rotation failed.' );
			}
			$src = $rotated;
		}
		return $src;
	}

	/**
	 * Fetch a single unique postmeta row (guards against duplicate metadata rows).
	 *
	 * @param int    $id  Attachment ID.
	 * @param string $key Meta key.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException On duplicate metadata rows.
	 */
	public static function one_meta( $id, $key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
				$id,
				$key
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Cannot read attachment metadata.' );
		}
		if ( count( (array) $rows ) > 1 ) {
			throw new RuntimeException( 'Duplicate attachment metadata: ' . $key );
		}
		return $rows[0] ?? null;
	}

	/**
	 * Build a checkpointed file conversion plan for an attachment or standalone file job.
	 *
	 * @param array<string,mixed> $job Job row.
	 * @return array<string,mixed>
	 * @throws DomainException|RuntimeException When attachment/file is invalid.
	 */
	public static function plan( $job ) {
		$id   = (int) $job['attachment_id'];
		$plan = array(
			'files'         => array(),
			'converted'     => array(),
			'warnings'      => array(),
			'cursor'        => 0,
			'attachment_id' => $id,
		);

		if ( $id > 0 ) {
			if ( 'attachment' !== get_post_type( $id ) ) {
				throw new DomainException( 'Attachment no longer exists.' );
			}
			if ( 'image/webp' === get_post_mime_type( $id ) ) {
				throw new DomainException( 'Already WebP.' );
			}
			$file = self::one_meta( $id, '_wp_attached_file' );
			$meta = self::one_meta( $id, '_wp_attachment_metadata' );
			if ( ! $file ) {
				throw new DomainException( 'Attachment has no local file record.' );
			}
			$relative = (string) $file['meta_value'];
			self::path( $relative );
			$data = $meta ? maybe_unserialize( $meta['meta_value'] ) : array();
			if ( ! is_array( $data ) ) {
				throw new RuntimeException( 'Invalid attachment metadata.' );
			}
			$plan['file_row'] = $file;
			$plan['meta_row'] = $meta;
			$plan['old_mime'] = (string) get_post_mime_type( $id );
			$plan['metadata'] = $data;
		} else {
			$relative = (string) $job['source_path'];
			self::path( $relative );
			$data = array();
		}

		$plan['main'] = $relative;
		$files        = array( $relative );
		$dir          = dirname( $relative );
		$dir          = ( '.' === $dir ) ? '' : $dir . '/';

		if ( ! empty( $data['file'] ) ) {
			$files[] = (string) $data['file'];
		}
		if ( ! empty( $data['original_image'] ) ) {
			$files[] = $dir . (string) $data['original_image'];
		}
		foreach ( ( $data['sizes'] ?? array() ) as $size ) {
			if ( ! empty( $size['file'] ) ) {
				$files[] = $dir . (string) $size['file'];
			}
		}

		// Discover extra dimension-suffixed sibling crops created by page builders or sliders.
		$path      = self::path( $relative );
		$stem      = pathinfo( $path, PATHINFO_FILENAME );
		$extension = pathinfo( $path, PATHINFO_EXTENSION );
		foreach ( ( glob( dirname( $path ) . '/' . $stem . '-*.' . $extension ) ?: array() ) as $sibling ) {
			if ( preg_match( '/^' . preg_quote( $stem, '/' ) . '-\d+x\d+\.' . preg_quote( $extension, '/' ) . '$/', basename( $sibling ) ) ) {
				$files[] = $dir . basename( $sibling );
			}
		}

		$plan['files'] = array_values( array_unique( $files ) );
		return $plan;
	}

	/**
	 * Execute one resumable step of a conversion job (converts one image size per tick,
	 * then commits all metadata + active maps inside one InnoDB transaction).
	 *
	 * @param array<string,mixed> $job Job row.
	 * @throws Throwable On fatal error or concurrent conflict.
	 */
	public static function step( $job ) {
		global $wpdb;
		$id   = (int) $job['id'];
		$plan = ! empty( $job['plan'] ) ? json_decode( (string) $job['plan'], true ) : null;

		if ( ! is_array( $plan ) ) {
			$plan = self::plan( $job );
			WDG_WebP_Store::save_job(
				$id,
				array(
					'plan'   => wp_json_encode( $plan ),
					'status' => 'working',
				)
			);
		}

		if ( $plan['cursor'] < count( $plan['files'] ) ) {
			$relative = $plan['files'][ $plan['cursor'] ];
			try {
				$plan['converted'][ $relative ] = self::convert_file( $relative );
			} catch ( Throwable $e ) {
				if ( $relative === $plan['main'] ) {
					throw $e;
				}
				$plan['warnings'][] = $e->getMessage();
			}
			++$plan['cursor'];
			WDG_WebP_Store::save_job(
				$id,
				array(
					'plan'     => wp_json_encode( $plan ),
					'status'   => 'working',
					'attempts' => 0,
				)
			);
			return;
		}

		$aid  = (int) $plan['attachment_id'];
		$map  = $plan['converted'];
		$main = $map[ $plan['main'] ] ?? null;
		if ( ! $main ) {
			throw new RuntimeException( 'Main image has not been converted.' );
		}

		$maps_table = WDG_WebP_Store::table( 'maps' );
		$settings = wdg_webp_get_settings();
		foreach ( $map as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$record = $wpdb->get_row(
				$wpdb->prepare( "SELECT input_hash, output_hash, active FROM {$maps_table} WHERE source_hash = %s", hash( 'sha256', $old ) ),
				ARRAY_A
			);
			if ( ! $record || hash_file( 'sha256', self::path( $old ) ) !== $record['input_hash'] || hash_file( 'sha256', self::path( $new ) ) !== $record['output_hash'] ) {
				throw new WDG_WebP_Conflict( 'Image changed after its conversion checkpoint: ' . $old );
			}
			if ( empty( $record['active'] ) && ! empty( $settings['skip_if_larger'] ) && filesize( self::path( $new ) ) >= filesize( self::path( $old ) ) ) {
				throw new DomainException( 'Skipped because WebP output was not smaller than original: ' . $old );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// RR next-key locking protects the complete post_id range, including
		// absent metadata keys, from inserts until this transaction commits.
		WDG_WebP_References::assert_transactional( $wpdb->postmeta );
		if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) || false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Cannot start attachment transaction.' );
		}
		try {
			if ( $aid > 0 ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $aid ), ARRAY_A );
				if ( $wpdb->last_error ) {
					throw new RuntimeException( 'Cannot lock attachment metadata.' );
				}
				foreach ( array( '_wp_attached_file' => 'file_row', '_wp_attachment_metadata' => 'meta_row' ) as $key => $slot ) {
					$current = array_values( array_filter( (array) $rows, static function ( $row ) use ( $key ) { return $row['meta_key'] === $key; } ) );
					$expected = $plan[ $slot ];
					if ( count( $current ) !== ( $expected ? 1 : 0 ) || ( $expected && ( (string) $current[0]['meta_id'] !== (string) $expected['meta_id'] || $current[0]['meta_value'] !== $expected['meta_value'] ) ) ) {
						throw new WDG_WebP_Conflict( 'Attachment metadata changed after planning: ' . $key );
					}
				}
				WDG_WebP_References::change( $wpdb->postmeta, 'meta_id', $plan['file_row']['meta_id'], 'meta_value', $plan['file_row']['meta_value'], $main, false );
				$metadata = $plan['metadata'];
				$dir      = dirname( $plan['main'] );
				$dir      = ( '.' === $dir ) ? '' : $dir . '/';

				if ( ! empty( $metadata ) && ! empty( $plan['meta_row'] ) ) {
					$metadata['file'] = $map[ $metadata['file'] ?? $plan['main'] ] ?? $main;
					if ( isset( $metadata['original_image'], $map[ $dir . $metadata['original_image'] ] ) ) {
						$metadata['original_image'] = basename( $map[ $dir . $metadata['original_image'] ] );
					}
					foreach ( ( $metadata['sizes'] ?? array() ) as $size_key => $size ) {
						$old = $dir . $size['file'];
						if ( isset( $map[ $old ] ) ) {
							$metadata['sizes'][ $size_key ]['file']      = basename( $map[ $old ] );
							$metadata['sizes'][ $size_key ]['mime-type'] = 'image/webp';
							$metadata['sizes'][ $size_key ]['filesize']  = (int) filesize( self::path( $map[ $old ] ) );
						}
					}
					$metadata['filesize'] = (int) filesize( self::path( $main ) );
					WDG_WebP_References::change( $wpdb->postmeta, 'meta_id', $plan['meta_row']['meta_id'], 'meta_value', $plan['meta_row']['meta_value'], maybe_serialize( $metadata ), false );
				}
				WDG_WebP_References::change( $wpdb->posts, 'ID', $aid, 'post_mime_type', $plan['old_mime'], 'image/webp', false );
			}

			foreach ( $map as $old => $new ) {
				if ( $old !== $new ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					if ( false === $wpdb->update( $maps_table, array( 'active' => 1 ), array( 'source_hash' => hash( 'sha256', $old ) ) ) ) {
						throw new RuntimeException( 'Cannot activate URL mapping.' );
					}
				}
			}

			WDG_WebP_Store::save_job(
				$id,
				array(
					'status'   => ! empty( $plan['warnings'] ) ? 'done_warning' : 'done',
					'attempts' => 0,
					'message'  => implode( "\n", $plan['warnings'] ),
				)
			);

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new RuntimeException( 'Commit failed.' );
			}
		} catch ( Throwable $e ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}

		if ( $aid > 0 ) {
			clean_post_cache( $aid );
			wp_cache_delete( $aid, 'post_meta' );
		}
		WDG_WebP_Store::bust_active_maps_cache();
		WDG_WebP_References::reset_cache();
		WDG_WebP_Store::dirty_references();
	}
}
