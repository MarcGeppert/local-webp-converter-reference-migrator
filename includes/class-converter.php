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

class WDG_WebP_Missing_File extends DomainException {}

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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Unsafe uploads path.', 'wdg-local-webp-migrator' ) );
		}
		$path  = $base . '/' . $relative;
		$check = realpath( $exists ? $path : dirname( $path ) );
		if ( ! $check || ( $check !== $base && ! str_starts_with( $check, $base . DIRECTORY_SEPARATOR ) && ! str_starts_with( $check, $base . '/' ) ) ) {
			if ( $exists && ! file_exists( $path ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new WDG_WebP_Missing_File(
					sprintf(
						/* translators: %s: relative file path */
						__( 'Missing local file: %s', 'wdg-local-webp-migrator' ),
						$relative
					)
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException(
				$exists
					? __( 'Local file path is outside the uploads directory.', 'wdg-local-webp-migrator' )
					: __( 'Invalid output directory.', 'wdg-local-webp-migrator' )
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $path;
	}

	/**
	 * Detect animated GIF, APNG, or animated AVIF/HEIF using bounded streaming reads
	 * so animations are retained untouched without loading large files into RAM.
	 *
	 * @param string $file Absolute file path.
	 * @param string $mime Detected MIME type.
	 * @return bool
	 */
	public static function is_animated( $file, $mime ) {
		if ( in_array( $mime, array( 'image/jpeg', 'image/bmp', 'image/x-ms-bmp', 'image/tiff' ), true ) ) {
			return false;
		}

		if ( in_array( $mime, array( 'image/avif', 'image/heic', 'image/heif' ), true ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$head = file_get_contents( $file, false, null, 0, 128 );
			if ( ! is_string( $head ) ) {
				return false;
			}
			if ( 'image/avif' === $mime ) {
				return false !== strpos( $head, 'avis' );
			}
			return false !== strpos( $head, 'msf1' ) || false !== strpos( $head, 'hevs' );
		}

		if ( 'image/png' === $mime ) {
			return self::is_animated_png( $file );
		}

		if ( 'image/gif' === $mime ) {
			return self::is_animated_gif( $file );
		}

		return false;
	}

	/**
	 * Stream-parse PNG chunk headers and stop immediately on acTL (animated) or IDAT/IEND (static).
	 *
	 * @param string $file Absolute file path.
	 * @return bool
	 */
	private static function is_animated_png( $file ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$fh = @fopen( $file, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$sig = fread( $fh, 8 );
			if ( "\x89PNG\r\n\x1a\n" !== $sig ) {
				return false;
			}
			while ( ! feof( $fh ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$header = fread( $fh, 8 );
				if ( ! is_string( $header ) || strlen( $header ) < 8 ) {
					return false;
				}
				$unpacked = unpack( 'Nlen', substr( $header, 0, 4 ) );
				$len      = is_array( $unpacked ) ? (int) $unpacked['len'] : -1;
				$type     = substr( $header, 4, 4 );
				if ( 'acTL' === $type ) {
					return true;
				}
				if ( 'IDAT' === $type || 'IEND' === $type ) {
					return false;
				}
				if ( $len < 0 || $len > 0x7FFFFFFB ) {
					return false;
				}
				if ( 0 !== fseek( $fh, $len + 4, SEEK_CUR ) ) {
					return false;
				}
			}
			return false;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fh );
		}
	}

	/**
	 * Stream-parse GIF frames using bounded 64 KB reads to detect multi-frame animations.
	 *
	 * @param string $file Absolute file path.
	 * @return bool
	 */
	private static function is_animated_gif( $file ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		$fh = @fopen( $file, 'rb' );
		if ( ! $fh ) {
			return false;
		}
		try {
			$chunk_size = 65536;
			$buf        = '';
			$pos        = 0;

			$read = static function ( $count ) use ( $fh, $chunk_size, &$buf, &$pos ) {
				while ( ( strlen( $buf ) - $pos ) < $count ) {
					if ( $pos > 0 ) {
						$buf = substr( $buf, $pos );
						$pos = 0;
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
					$chunk = fread( $fh, max( $chunk_size, $count ) );
					if ( ! is_string( $chunk ) || '' === $chunk ) {
						return false;
					}
					$buf .= $chunk;
				}
				$out  = substr( $buf, $pos, $count );
				$pos += $count;
				return $out;
			};

			$skip = static function ( $count ) use ( $fh, &$buf, &$pos ) {
				if ( $count <= 0 ) {
					return true;
				}
				$avail = strlen( $buf ) - $pos;
				if ( $count <= $avail ) {
					$pos += $count;
					return true;
				}
				$remain = $count - $avail;
				$buf    = '';
				$pos    = 0;
				return 0 === fseek( $fh, $remain, SEEK_CUR );
			};

			$header = $read( 13 );
			if ( false === $header ) {
				return true;
			}
			$packed = ord( $header[10] );
			if ( $packed & 128 ) {
				$gct = 3 * ( 2 ** ( ( $packed & 7 ) + 1 ) );
				if ( ! $skip( $gct ) ) {
					return true;
				}
			}

			$frames = 0;
			while ( true ) {
				$intro = $read( 1 );
				if ( false === $intro ) {
					break;
				}
				$b = ord( $intro[0] );
				if ( 0x3b === $b ) {
					break;
				}
				if ( 0x2c === $b ) {
					if ( ++$frames > 1 ) {
						return true;
					}
					$desc = $read( 9 );
					if ( false === $desc ) {
						return true;
					}
					$packed = ord( $desc[8] );
					if ( $packed & 128 ) {
						$lct = 3 * ( 2 ** ( ( $packed & 7 ) + 1 ) );
						if ( ! $skip( $lct ) ) {
							return true;
						}
					}
					if ( ! $skip( 1 ) ) {
						return true;
					}
				} elseif ( 0x21 === $b ) {
					if ( ! $skip( 1 ) ) {
						return true;
					}
				} else {
					return true;
				}

				while ( true ) {
					$len_byte = $read( 1 );
					if ( false === $len_byte ) {
						break;
					}
					$len = ord( $len_byte[0] );
					if ( 0 === $len ) {
						break;
					}
					if ( ! $skip( $len ) ) {
						return true;
					}
				}
			}

			return false;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fh );
		}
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
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException(
				sprintf(
					/* translators: %s: relative image path */
					__( 'Invalid image: %s', 'wdg-local-webp-migrator' ),
					$relative
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		if ( 'image/webp' === $info['mime'] ) {
			return $relative;
		}
		$src_size = (int) filesize( $source );
		if ( $info[0] * $info[1] > $max_px || $src_size > 40 * 1024 * 1024 ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new DomainException(
				sprintf(
					/* translators: %s: relative image path */
					__( 'Image exceeds processing limit: %s', 'wdg-local-webp-migrator' ),
					$relative
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		if ( self::is_animated( $source, $info['mime'] ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new DomainException(
				sprintf(
					/* translators: %s: relative image path */
					__( 'Animated image retained: %s', 'wdg-local-webp-migrator' ),
					$relative
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$input = hash_file( 'sha256', $source );
		$key   = hash( 'sha256', $relative );
		$t     = WDG_WebP_Store::table( 'maps' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE source_hash = %s", $key ), ARRAY_A );
		if ( $existing && $existing['input_hash'] === $input ) {
			$target = self::path( $existing['target_path'], false );
			if ( is_file( $target ) && hash_file( 'sha256', $target ) === $existing['output_hash'] ) {
				// Outputs are immutable, including their original quality. Apply the
				// current size policy to unpublished maps without breaking active URLs.
				if ( empty( $existing['active'] ) && ! empty( $settings['skip_if_larger'] ) && filesize( $target ) >= $src_size ) {
					// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
					throw new DomainException(
						sprintf(
							/* translators: %s: relative image path */
							__( 'Skipped because WebP output was not smaller than original: %s', 'wdg-local-webp-migrator' ),
							$relative
						)
					);
					// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}
				return $existing['target_path'];
			}
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException(
				sprintf(
					/* translators: %s: relative image path */
					__( 'Previously converted output is missing or changed: %s', 'wdg-local-webp-migrator' ),
					$relative
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$encoder = self::detect_encoder();
		if ( 'none' === $encoder ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Neither Imagick nor GD WebP encoding is available on this server.', 'wdg-local-webp-migrator' ) );
		}

		$target_relative = $relative . '.wdg-' . substr( $input, 0, 12 ) . '.webp';
		$target          = self::path( $target_relative, false );
		if ( file_exists( $target ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException(
				sprintf(
					/* translators: %s: relative target path */
					__( 'Output collision without matching conversion record: %s', 'wdg-local-webp-migrator' ),
					$target_relative
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$temp = tempnam( dirname( $target ), '.wdg-webp-' );
		if ( ! $temp ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Cannot create temporary output file.', 'wdg-local-webp-migrator' ) );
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
				throw new RuntimeException( __( 'WebP verification failed.', 'wdg-local-webp-migrator' ) );
			}

			if ( ! empty( $settings['skip_if_larger'] ) && $new_size >= $src_size ) {
				throw new DomainException(
					sprintf(
						/* translators: %s: relative image path */
						__( 'Skipped because WebP output was not smaller than original: %s', 'wdg-local-webp-migrator' ),
						$relative
					)
				);
			}

			if ( hash_file( 'sha256', $source ) !== $input ) {
				throw new RuntimeException( __( 'Source changed during conversion.', 'wdg-local-webp-migrator' ) );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			if ( ! rename( $temp, $target ) ) {
				throw new RuntimeException( __( 'Cannot publish converted file.', 'wdg-local-webp-migrator' ) );
			}
			@chmod( $target, 0644 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod

			$output_hash = (string) hash_file( 'sha256', $target );
			// Atomic upsert preserves any existing active flag instead of deactivating live maps before commit.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$saved = $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is strictly whitelisted in WDG_WebP_Store::table().
					"INSERT INTO {$t} (source_hash, source_path, target_path, input_hash, output_hash, old_bytes, new_bytes, active)
					 VALUES (%s, %s, %s, %s, %s, %d, %d, 0)
					 ON DUPLICATE KEY UPDATE
					   source_path = VALUES(source_path),
					   target_path = VALUES(target_path),
					   input_hash  = VALUES(input_hash),
					   output_hash = VALUES(output_hash),
					   old_bytes   = VALUES(old_bytes),
					   new_bytes   = VALUES(new_bytes)",
					$key,
					$relative,
					$target_relative,
					$input,
					$output_hash,
					$src_size,
					$new_size
				)
			);
			if ( false === $saved ) {
				wp_delete_file( $target );
				throw new RuntimeException( __( 'Cannot save conversion mapping.', 'wdg-local-webp-migrator' ) );
			}
			return $target_relative;
		} finally {
			if ( is_file( $temp ) ) {
				wp_delete_file( $temp );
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
			if ( $im->getNumberImages() > 1 ) {
				$im->setIteratorIndex( 0 );
				$frame = $im->getImage();
				$im->clear();
				$im->destroy();
				$im = $frame;
			}
			if ( method_exists( $im, 'autoOrient' ) ) {
				$im->autoOrient();
			}
			if ( defined( 'Imagick::COLORSPACE_CMYK' ) && $im->getImageColorspace() === Imagick::COLORSPACE_CMYK ) {
				$im->transformImageColorspace( Imagick::COLORSPACE_SRGB );
			}
			$w = $im->getImageWidth();
			$h = $im->getImageHeight();
			$im->stripImage();
			$im->setImageFormat( 'webp' );
			$im->setImageCompressionQuality( $quality );
			$im->setOption( 'webp:method', '4' );
			if ( ! $im->writeImage( 'webp:' . $temp ) ) {
				throw new RuntimeException( __( 'Imagick WebP encoder failed.', 'wdg-local-webp-migrator' ) );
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
	 * @param string                  $source   Source path.
	 * @param string                  $temp     Temp output path.
	 * @param array<int|string,mixed> $info     Image info from getimagesize().
	 * @param int                     $quality  WebP quality (50-100).
	 * @param int                     $src_size Source byte size.
	 * @return array{0:int,1:int} Final width and height.
	 */
	private static function encode_gd( $source, $temp, $info, $quality, $src_size ) {
		$memory = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $memory > 0 && memory_get_usage( true ) + ( $info[0] * $info[1] * 12 ) + ( $src_size * 2 ) + ( 16 * 1024 * 1024 ) > $memory ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new DomainException( __( 'Image exceeds available PHP memory.', 'wdg-local-webp-migrator' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = file_get_contents( $source );
		$src = is_string( $raw ) ? @imagecreatefromstring( $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		unset( $raw );
		if ( ! $src ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new DomainException(
				sprintf(
					/* translators: %s: MIME type */
					__( 'GD cannot decode %s', 'wdg-local-webp-migrator' ),
					(string) $info['mime']
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Normalize JPEG EXIF orientation cleanly before encoding.
		if ( 'image/jpeg' === $info['mime'] && function_exists( 'exif_read_data' ) ) {
			$exif        = @exif_read_data( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$orientation = ! empty( $exif['Orientation'] ) ? (int) $exif['Orientation'] : 1;
			$src         = self::orient_gd( $src, $orientation );
		}

		$w      = imagesx( $src );
		$h      = imagesy( $src );
		$canvas = imagecreatetruecolor( $w, $h );
		if ( false === $canvas ) {
			imagedestroy( $src );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'GD could not allocate image canvas.', 'wdg-local-webp-migrator' ) );
		}
		imagealphablending( $canvas, false );
		imagesavealpha( $canvas, true );
		imagefill( $canvas, 0, 0, imagecolorallocatealpha( $canvas, 0, 0, 0, 127 ) );
		imagecopy( $canvas, $src, 0, 0, 0, 0, $w, $h );
		imagedestroy( $src );

		try {
			if ( ! imagewebp( $canvas, $temp, $quality ) ) {
				throw new RuntimeException( __( 'GD WebP encoder failed.', 'wdg-local-webp-migrator' ) );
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
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'GD EXIF reflection failed.', 'wdg-local-webp-migrator' ) );
			}
		}
		$angles = array( 3 => 180, 5 => 90, 6 => -90, 7 => -90, 8 => 90 );
		if ( isset( $angles[ $orientation ] ) ) {
			$rotated = imagerotate( $src, $angles[ $orientation ], 0 );
			imagedestroy( $src );
			if ( ! $rotated ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'GD EXIF rotation failed.', 'wdg-local-webp-migrator' ) );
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Cannot read attachment metadata.', 'wdg-local-webp-migrator' ) );
		}
		if ( count( (array) $rows ) > 1 ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException(
				sprintf(
					/* translators: %s: meta key name */
					__( 'Duplicate attachment metadata: %s', 'wdg-local-webp-migrator' ),
					$key
				)
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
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
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new DomainException( __( 'Attachment no longer exists.', 'wdg-local-webp-migrator' ) );
			}
			if ( 'image/webp' === get_post_mime_type( $id ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new DomainException( __( 'Already WebP.', 'wdg-local-webp-migrator' ) );
			}
			$file = self::one_meta( $id, '_wp_attached_file' );
			$meta = self::one_meta( $id, '_wp_attachment_metadata' );
			if ( ! $file ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new DomainException( __( 'Attachment has no local file record.', 'wdg-local-webp-migrator' ) );
			}
			$relative = (string) $file['meta_value'];
			self::path( $relative );
			$data = $meta ? maybe_unserialize( $meta['meta_value'] ) : array();
			if ( ! is_array( $data ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new RuntimeException( __( 'Invalid attachment metadata.', 'wdg-local-webp-migrator' ) );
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
			if ( ! is_array( $size ) || empty( $size['file'] ) ) {
				continue;
			}
			$files[] = $dir . (string) $size['file'];
		}

		// Discover extra dimension-suffixed sibling crops created by page builders or sliders.
		$path      = self::path( $relative );
		$parent    = dirname( $path );
		$stem      = pathinfo( $path, PATHINFO_FILENAME );
		$extension = pathinfo( $path, PATHINFO_EXTENSION );
		$pattern   = '/^' . preg_quote( $stem, '/' ) . '-\d+x\d+\.' . preg_quote( $extension, '/' ) . '$/';
		if ( is_dir( $parent ) ) {
			try {
				foreach ( new DirectoryIterator( $parent ) as $entry ) {
					if ( $entry->isDot() || ! $entry->isFile() ) {
						continue;
					}
					$name = $entry->getFilename();
					if ( str_starts_with( $name, $stem . '-' ) && preg_match( $pattern, $name ) ) {
						$files[] = $dir . $name;
					}
				}
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Unreadable directory: proceed with known metadata files.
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Main image has not been converted.', 'wdg-local-webp-migrator' ) );
		}

		$maps_table = WDG_WebP_Store::table( 'maps' );
		$settings   = wdg_webp_get_settings();
		foreach ( $map as $old => $new ) {
			if ( $old === $new ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name uses the trusted WordPress prefix and a fixed internal suffix; variable data values use prepare().
			$record = $wpdb->get_row(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is strictly whitelisted in WDG_WebP_Store::table().
					"SELECT input_hash, output_hash, active FROM {$maps_table} WHERE source_hash = %s",
					hash( 'sha256', $old )
				),
				ARRAY_A
			);
			if ( ! $record || hash_file( 'sha256', self::path( $old ) ) !== $record['input_hash'] || hash_file( 'sha256', self::path( $new ) ) !== $record['output_hash'] ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
				throw new WDG_WebP_Conflict(
					sprintf(
						/* translators: %s: relative image path */
						__( 'Image changed after its conversion checkpoint: %s', 'wdg-local-webp-migrator' ),
						$old
					)
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			if ( empty( $record['active'] ) && ! empty( $settings['skip_if_larger'] ) && filesize( self::path( $new ) ) >= filesize( self::path( $old ) ) ) {
				$skip_msg = sprintf(
					/* translators: %s: relative image path */
					__( 'Skipped because WebP output was not smaller than original: %s', 'wdg-local-webp-migrator' ),
					$old
				);
				if ( $old === $plan['main'] ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
					throw new DomainException( $skip_msg );
				}
				unset( $map[ $old ] );
				$plan['warnings'][] = $skip_msg;
				continue;
			}
		}

		// RR next-key locking protects the complete post_id range, including
		// absent metadata keys, from inserts until this transaction commits.
		WDG_WebP_References::assert_transactional( $wpdb->postmeta );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$iso_ok = $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$tx_ok = ( false !== $iso_ok ) ? $wpdb->query( 'START TRANSACTION' ) : false;
		if ( false === $tx_ok ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal plain-text exception; caught for JSON, textContent, escaped admin output, or WP-CLI. Escape at the output context.
			throw new RuntimeException( __( 'Cannot start attachment transaction.', 'wdg-local-webp-migrator' ) );
		}
		try {
			if ( $aid > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d FOR UPDATE", $aid ), ARRAY_A );
				if ( $wpdb->last_error ) {
					throw new RuntimeException( __( 'Cannot lock attachment metadata.', 'wdg-local-webp-migrator' ) );
				}
				foreach ( array( '_wp_attached_file' => 'file_row', '_wp_attachment_metadata' => 'meta_row' ) as $key => $slot ) {
					$current  = array_values( array_filter( (array) $rows, static function ( $row ) use ( $key ) { return $row['meta_key'] === $key; } ) );
					$expected = $plan[ $slot ];
					if ( count( $current ) !== ( $expected ? 1 : 0 ) || ( $expected && ( (string) $current[0]['meta_id'] !== (string) $expected['meta_id'] || $current[0]['meta_value'] !== $expected['meta_value'] ) ) ) {
						throw new WDG_WebP_Conflict(
							sprintf(
								/* translators: %s: meta key name */
								__( 'Attachment metadata changed after planning: %s', 'wdg-local-webp-migrator' ),
								$key
							)
						);
					}
				}
				WDG_WebP_References::change( $wpdb->postmeta, 'meta_id', $plan['file_row']['meta_id'], 'meta_value', $plan['file_row']['meta_value'], $main, false );
				$metadata = $plan['metadata'];
				$dir      = dirname( $plan['main'] );
				$dir      = ( '.' === $dir ) ? '' : $dir . '/';

				if ( ! empty( $metadata ) && ! empty( $plan['meta_row'] ) ) {
					$metadata['file'] = $map[ $metadata['file'] ?? $plan['main'] ] ?? $main;
					$main_path        = self::path( $main );
					$main_dim         = @getimagesize( $main_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( $main_dim && ! empty( $main_dim[0] ) && ! empty( $main_dim[1] ) ) {
						$metadata['width']  = (int) $main_dim[0];
						$metadata['height'] = (int) $main_dim[1];
					}
					if ( isset( $metadata['original_image'], $map[ $dir . $metadata['original_image'] ] ) ) {
						$metadata['original_image'] = basename( $map[ $dir . $metadata['original_image'] ] );
					}
					foreach ( ( $metadata['sizes'] ?? array() ) as $size_key => $size ) {
						if ( ! is_array( $size ) || empty( $size['file'] ) ) {
							continue;
						}
						$old = $dir . $size['file'];
						if ( isset( $map[ $old ] ) ) {
							$size_path                                   = self::path( $map[ $old ] );
							$metadata['sizes'][ $size_key ]['file']      = basename( $map[ $old ] );
							$metadata['sizes'][ $size_key ]['mime-type'] = 'image/webp';
							$metadata['sizes'][ $size_key ]['filesize']  = (int) filesize( $size_path );
							$size_dim                                    = @getimagesize( $size_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							if ( $size_dim && ! empty( $size_dim[0] ) && ! empty( $size_dim[1] ) ) {
								$metadata['sizes'][ $size_key ]['width']  = (int) $size_dim[0];
								$metadata['sizes'][ $size_key ]['height'] = (int) $size_dim[1];
							}
						}
					}
					$metadata['filesize'] = (int) filesize( $main_path );
					WDG_WebP_References::change( $wpdb->postmeta, 'meta_id', $plan['meta_row']['meta_id'], 'meta_value', $plan['meta_row']['meta_value'], maybe_serialize( $metadata ), false );
				}
				WDG_WebP_References::change( $wpdb->posts, 'ID', $aid, 'post_mime_type', $plan['old_mime'], 'image/webp', false );
			}

			foreach ( $map as $old => $new ) {
				if ( $old !== $new ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					if ( false === $wpdb->update( $maps_table, array( 'active' => 1 ), array( 'source_hash' => hash( 'sha256', $old ) ) ) ) {
						throw new RuntimeException( __( 'Cannot activate URL mapping.', 'wdg-local-webp-migrator' ) );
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
				throw new RuntimeException( __( 'Commit failed.', 'wdg-local-webp-migrator' ) );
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
