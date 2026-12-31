<?php
/** Signed media transport for site-bound changes and the isolated host pilot. */
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class Npcink_Cloud_Native_Media_Transport {
	private const SURFACE = 'wordpress_native_media_v1';

	/** The host supplies a site-bound manifest, never a request parameter. */
	private static function pins( ?string &$generation = null, ?string &$scope = null ): array {
		if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			|| ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' )
			|| ! Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled() ) {
			return array();
		}
		$grant = get_option( 'npcink_cloud_native_media_scope', array() );
		if ( ! is_array( $grant ) || isset( $grant['development_capture_scope'] ) || isset( $grant['capture_scope'] ) || isset( $grant['development_scope'] ) || isset( $grant['production_scope'] )
			|| Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() !== ( $grant['scope'] ?? null )
			|| ! is_string( $grant['generation'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $grant['generation'] )
			|| ! is_array( $grant['items'] ?? null ) ) {
			return array();
		}
		foreach ( $grant['items'] as $id => $pin ) {
			if ( ! is_int( $id ) || $id < 1 || $id > 2147483647 || ! is_array( $pin ) ) {
				return array();
			}
			foreach ( array( 'source', 'sha256' ) as $key ) {
				if ( ! is_string( $pin[ $key ] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $pin[ $key ] ) ) {
					return array();
				}
			}
		}
		$scope = $grant['scope'];
		$generation = $grant['generation'];
		return $grant['items'];
	}

	/** Local routing only. A Cloud-issued generation is required for each change. */
	public static function managed(): bool {
		$env = wp_get_environment_type();
		$binding = get_option( 'npcink_cloud_native_media_scope', array() );
		return in_array( $env, array( 'production', 'development' ), true ) && is_array( $binding )
			&& ! array_diff( array_keys( $binding ), array( $env . '_scope', 'since' ) )
			&& Npcink_Cloud_Addon_Settings::is_verified()
			&& Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled()
			&& Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() === ( $binding[ $env . '_scope' ] ?? null );
	}

	/** Unknown storage is not withdrawal authority. History can retain only the same pixels. */
	public static function managed_eligibility( int $id, ?string &$usage = null, ?string &$jpeg = null, bool $render = false ): ?bool {
		require_once __DIR__ . '/class-cloud-media-inventory.php';
		$usage = null;
		$jpeg = null;
		if ( ! self::managed() || isset( Npcink_Cloud_Site_Knowledge_Change_Bridge::source_lifecycle_summary()['items'][ 'media:' . $id ] ) ) { return null; }
		$current = Npcink_Cloud_Media_Inventory::public_eligibility( $id, $usage );
		if ( 'restricted' !== $usage && ( ! $current || ! $render ) ) { return $current; }
		$proof = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_pixel_digest( $id );
		if ( ! $current && ! $proof ) { return false; }
		$jpeg = self::verified_thumbnail( $id );
		if ( ! $jpeg ) { return null; }
		return $current || hash( 'sha256', $jpeg ) === $proof;
	}

	private static function customer_thumbnail( int $id, ?string &$usage = null ): string {
		return self::managed_eligibility( $id, $usage, $jpeg, true ) ? $jpeg : '';
	}

	private static function verified_thumbnail( int $id ): string {
		$bytes = self::pinned_file( $id, null, $file, $source, $normalized, true );
		$root = realpath( wp_get_upload_dir()['basedir'] ?? '' );
		$path = $file ? realpath( $file ) : false;
		if ( ! $bytes || ! $root || ! $path || ! self::matches_attachment( $id, $path, $root, wp_get_attachment_metadata( $id, true ) ) ) { return ''; }
		return $normalized ?? self::thumbnail( $id, $bytes );
	}

	/** @phpstan-impure */
	private static function still_connected( array $settings ): bool {
		global $wpdb;
		$name = Npcink_Cloud_Addon_Settings::option_name();
		$connection = get_option( $name );
		$binding = get_option( 'npcink_cloud_native_media_scope' );
		Npcink_Cloud_Addon_Settings::invalidate_settings_cache();
		if ( ! self::managed() || $settings !== Npcink_Cloud_Addon_Settings::get_settings() ) { return false; }
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (%s, %s)", $name, 'npcink_cloud_native_media_scope' ) );
		$stored = array_column( $rows ?? array(), 'option_value', 'option_name' );
		return empty( $wpdb->last_error ) && 2 === count( $stored ) && ( $stored[ $name ] ?? null ) === maybe_serialize( $connection )
			&& ( $stored['npcink_cloud_native_media_scope'] ?? null ) === maybe_serialize( $binding );
	}

	/** Re-read one signed item even after a lost response. No client-provided pins. */
	public static function deliver_change( int $id ) {
		require_once __DIR__ . '/class-cloud-media-inventory.php';
		$error = new WP_Error( 'cloud_media_change_unconfirmed' );
		if ( ! self::managed() || $id < 1 || $id > 2147483647 ) { return $error; }
		$settings = Npcink_Cloud_Addon_Settings::get_settings();
		$state = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_media_change( $id );
		if ( ! $state || ! self::still_connected( $settings ) ) { return $error; }
		$item = $state['items'][0];
		$generation = $state['generation'];
		$eligible = self::managed_eligibility( $id, $usage );
		if ( null === $eligible ) { return $error; }
		if ( ! $eligible ) {
			if ( ! Npcink_Cloud_Site_Knowledge_Change_Bridge::record_public_pixels( $id, null ) ) { return $error; }
			if ( null === $item['sha256'] ) { return true; }
			$rows = self::send( 'withdraw', array( 'items' => array( $id => $item['sha256'] ), 'generation' => $generation ), wp_generate_uuid4(), $settings );
			return is_wp_error( $rows ) ? $rows : true;
		}
		if ( ! $state['enabled'] || ! Npcink_Cloud_Site_Knowledge_Change_Bridge::visible_media_ids( array( $id ) ) ) { return $error; }
		$jpeg = self::customer_thumbnail( $id, $usage );
		if ( ! $jpeg ) { return $error; }
		$digest = hash( 'sha256', $jpeg );
		if ( $digest === $item['sha256'] ) {
			if ( ! $item['indexed'] ) { return $error; }
			return 'public' !== $usage || Npcink_Cloud_Site_Knowledge_Change_Bridge::record_public_pixels( $id, $digest ) ? true : $error;
		}
		// A historical reference can retain confirmed pixels, never resurrect a withdrawn item.
		if ( 'restricted' === $usage ) {
			return null === $item['sha256'] && Npcink_Cloud_Site_Knowledge_Change_Bridge::record_public_pixels( $id, null ) ? true : $error;
		}
		if ( ! self::still_connected( $settings ) || true !== self::managed_eligibility( $id, $usage ) || 'restricted' === $usage ) { return $error; }
		$key = wp_generate_uuid4();
		$client = new Npcink_Cloud_Runtime_Client( $settings );
		$artifact = $client->upload_media_artifact( array( 'contents' => $jpeg, 'filename' => 'thumbnail.jpg', 'mime_type' => 'image/jpeg' ), '', 'pixels_upload_' . $key );
		if ( is_wp_error( $artifact ) || ! Npcink_Cloud_Site_Knowledge_Change_Bridge::visible_media_ids( array( $id ) ) || $jpeg !== self::customer_thumbnail( $id, $usage ) || 'restricted' === $usage || ! self::still_connected( $settings ) ) { return $error; }
		$rows = self::send( 'index', array( 'attachment_id' => $id, 'sha256' => $digest, 'source_artifact_id' => $artifact['artifact_id'], 'generation' => $generation ), $key, $settings );
		if ( is_wp_error( $rows ) ) { return $rows; }
		return 'public' !== $usage || ( self::still_connected( $settings ) && Npcink_Cloud_Site_Knowledge_Change_Bridge::record_public_pixels( $id, $digest ) ) ? true : $error;
	}

	/** @phpstan-impure */
	public static function available(): bool {
		if ( self::managed() ) {
			return current_user_can( 'manage_options' ) && current_user_can( 'upload_files' )
				&& true === ( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::get_cached_status_summary()['media_search'] ?? false );
		}
		return ! empty( self::pins() );
	}

	/** Request-local only: WordPress can emit several meta changes for one replacement. */
	private static array $file_checks = array();

	public static function register(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'file_meta_changed' ), 10, 3 );
		}
		add_action( 'post_updated', array( __CLASS__, 'changed' ) );
		add_action( 'attachment_updated', array( __CLASS__, 'changed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'removed' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'removed' ) );
	}

	public static function file_meta_changed( $meta_id, int $id, string $key ): void {
		if ( ! in_array( $key, array( '_wp_attached_file', '_wp_attachment_metadata' ), true ) ) {
			return;
		}
		$pin = self::pins( $generation, $scope )[ $id ] ?? null;
		if ( $pin && current_user_can( 'edit_post', $id ) ) {
			self::$file_checks[ $id ] = array( $scope, $generation, $pin );
			add_action( 'shutdown', array( __CLASS__, 'check_files' ) );
		}
	}

	/** Inspect final bytes, never submit new files or withdraw a newer grant. */
	public static function check_files(): void {
		$checks = self::$file_checks;
		self::$file_checks = array();
		foreach ( $checks as $id => $expected ) {
			$pin = self::pins( $generation, $scope )[ $id ] ?? null;
			if ( ! $pin || $expected !== array( $scope, $generation, $pin ) || ! get_post( $id )
				|| ! current_user_can( 'edit_post', $id ) || ! current_user_can( 'read_post', $id ) ) {
				continue;
			}
			if ( '' === self::pinned_file( $id, $pin ) && is_wp_error( self::withdraw( $scope, $generation, array( $id => $pin['sha256'] ), wp_generate_uuid4() ) ) ) {
				do_action( 'npcink_cloud_native_media_withdraw_failed', $id );
			}
		}
	}

	private static function allowed_parent( $parent ): bool {
		return $parent && '' === $parent->post_password && ( 'publish' === $parent->post_status
			? is_post_publicly_viewable( $parent )
			: 'post' === $parent->post_type && in_array( $parent->post_status, array( 'draft', 'pending', 'future' ), true ) );
	}

	public static function changed( int $id ): void {
		$post = get_post( $id );
		if ( ! $post || 'revision' === $post->post_type ) {
			return;
		}
		if ( 'attachment' === $post->post_type ) {
			if ( 'inherit' === $post->post_status && '' === $post->post_password
				&& ( ! $post->post_parent || self::allowed_parent( get_post( $post->post_parent ) ) ) ) {
				return;
			}
		} elseif ( self::allowed_parent( $post ) ) {
			return;
		}
		self::removed( $id );
	}

	/** One signed removal per change, no file reads, upload, buffer or retries. */
	public static function removed( int $id ): void {
		$pins = self::pins( $generation, $scope );
		$items = array();
		foreach ( $pins as $aid => $pin ) {
			if ( $aid === $id || (int) ( get_post( $aid )->post_parent ?? 0 ) === $id ) {
				unset( self::$file_checks[ $aid ] );
				$items[ $aid ] = $pin['sha256'];
			}
		}
		if ( $items && null !== $generation && is_wp_error( self::withdraw( $scope, $generation, $items, wp_generate_uuid4() ) ) ) {
			do_action( 'npcink_cloud_native_media_withdraw_failed', $id );
		}
	}

	/** No paths, URLs or user-supplied image bytes accepted. */
	private static function source( int $id, ?array $pin, ?string &$observed_file = null, ?string &$source = null, ?string &$normalized = null, bool $allow_new_editor = false ): string {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status
			|| '' !== $post->post_password || ! current_user_can( 'read_post', $id ) || ! current_user_can( 'edit_post', $id )
			|| ! in_array( $post->post_mime_type, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			return '';
		}
		if ( $post->post_parent ) {
			$parent = get_post( $post->post_parent );
			// A password is an exclusion, not a challenge that a cookie or admin may satisfy.
			if ( ! self::allowed_parent( $parent ) || ! current_user_can( 'read_post', $parent->ID )
				|| ( 'publish' !== $parent->post_status && ! current_user_can( 'edit_post', $parent->ID ) ) ) {
				return '';
			}
		}
		return self::pinned_file( $id, $pin, $observed_file, $source, $normalized, $allow_new_editor ) ?? '';
	}

	/** Null means unavailable, not a proven replacement permitting a withdrawal. */
	private static function pinned_file( int $id, ?array $pin, ?string &$observed_file = null, ?string &$source = null, ?string &$normalized = null, bool $allow_new_editor = false ): ?string {
		$file = get_attached_file( $id, true );
		$base = wp_get_upload_dir()['basedir'] ?? '';
		if ( ! $file || ! $base || wp_is_stream( $file ) || wp_is_stream( $base ) ) {
			return null;
		}
		$observed_file = $file;
		$root = realpath( $base );
		$path = realpath( $file );
		if ( ! $root || ! $path || ! str_starts_with( $path, $root . DIRECTORY_SEPARATOR ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		clearstatcache( true, $path );
		$stat = @stat( $path );
		if ( ! $stat ) {
			return null;
		}
		// Old pins are exact original-file digests. For a large primary, read only a
		// bounded header here. Only Core may open it after separate resource checks.
		$direct = $stat['size'] <= 8388608;
		$bytes = @file_get_contents( $path, false, null, 0, $direct ? 8388609 : 65536 );
		if ( ! $bytes || strlen( $bytes ) !== ( $direct ? $stat['size'] : 65536 ) ) {
			return null;
		}
		$primary = hash( 'sha256', $bytes );
		$editor_primary = $primary;
		if ( ! $direct ) {
			// Core re-renders and checks the exact approved JPEG on every use. A
			// timestamp change alone must not redirect that pin to another size.
			$editor_primary = hash( 'sha256', serialize( array( $path, $stat['dev'], $stat['ino'], $stat['size'], $primary ) ) );
			$primary = hash( 'sha256', serialize( array( $path, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $primary ) ) );
		}
		if ( $pin && $direct && $pin['source'] === $primary ) {
			return $bytes;
		}
		// Reconstruct the approved input kind from the primary alone. A missing
		// sibling cannot masquerade as a replacement of the master.
		$sizes = array( 'medium_large', 'large' );
		$editor = $pin && self::size_pin( $editor_primary, 'core-editor-v1', $pin['sha256'] ) === $pin['source'];
		if ( $pin ) {
			$sizes = array_filter( $sizes, static fn( $name ) => self::size_pin( $primary, $name, $pin['sha256'] ) === $pin['source'] );
			if ( ! $sizes && ! $editor ) {
				// Stat drift is not a content comparison. Require a complete primary
				// read and an unambiguous durable binding before declaring replacement.
				if ( ! $direct ) {
					// Inventory alone may propose a different, durably verified JPEG.
					// Neither delivery nor a metadata hook may use this as authority.
					$source = 'large_version_changed';
					return null;
				}
				if ( ! self::matches_attachment( $id, $path, $root, wp_get_attachment_metadata( $id, true ) ) ) {
					return null;
				}
				$source = 'replaced';
				return '';
			}
		}
		$name = null;
		$input = $editor ? '' : self::intermediate( $id, $path, $root, $stat, $bytes, $sizes, $name );
		if ( '' === $input && ( $allow_new_editor || $editor ) ) {
			$info = @getimagesizefromstring( $bytes );
			if ( $info && ( ! $direct || $info[0] * $info[1] > 16000000 ) ) {
				$name = 'core-editor-v1';
				$primary = $editor_primary;
				$input = self::editor_size( $id, $path, $root, $stat, $info );
			}
		}
		if ( null === $input || ( $pin && '' === $input ) ) {
			return null;
		}
		if ( '' !== $input ) {
			$jpeg = self::thumbnail( $id, $input );
			if ( ! $name || ! $jpeg || ( $pin && hash( 'sha256', $jpeg ) !== $pin['sha256'] ) ) {
				return null;
			}
			$normalized = $jpeg;
			$source = self::size_pin( $primary, $name, hash( 'sha256', $jpeg ) );
			return $input;
		}
		$source = $primary;
		return $direct ? $bytes : null;
	}

	/** Estimate decoder and input buffers before either Core or GD loads the image. */
	private static function has_headroom( array $info, int $bytes ): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			$limit = 256 * 1048576; // Unlimited CLI is not unlimited physical memory.
		}
		$reserve = max( 32 * 1048576, ceil( $limit / 5 ) );
		$needed = 8 * $info[0] * $info[1] + 2 * $bytes;
		return $needed < $limit - memory_get_usage( true ) - $reserve;
	}

	private static function editor_size( int $id, string $path, string $root, array $stat, array $info ): ?string {
		if ( ! function_exists( 'wp_get_image_editor' ) || $stat['nlink'] !== 1 || min( $info[0], $info[1] ) < 1
			|| $info['mime'] !== get_post_mime_type( $id ) || ! self::has_headroom( $info, $stat['size'] ) ) {
			return null;
		}
		$meta = wp_get_attachment_metadata( $id, true );
		if ( ! self::matches_attachment( $id, $path, $root, $meta ) || ! self::unchanged( $path, $stat ) ) {
			return null;
		}
		$dir = sys_get_temp_dir() . '/npcink-' . bin2hex( random_bytes( 12 ) );
		if ( ! @mkdir( $dir, 0700 ) ) {
			return null;
		}
		try {
			$editor = wp_get_image_editor( $path );
			if ( is_wp_error( $editor ) || $editor->get_size() !== array( 'width' => $info[0], 'height' => $info[1] )
				|| ( max( $info[0], $info[1] ) > 768 && true !== $editor->resize( 768, 768, false ) ) ) {
				return null;
			}
			$ext = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' );
			$file = $dir . '/preview.' . $ext[ $info['mime'] ];
			$result = $editor->save( $file, $info['mime'] );
			if ( is_wp_error( $result ) || ( $result['path'] ?? null ) !== $file || is_link( $file ) || ! is_file( $file ) ) {
				return null;
			}
			$bytes = @file_get_contents( $file, false, null, 0, 8388609 );
			$size = $bytes ? @getimagesizefromstring( $bytes ) : false;
			return $size && max( $size[0], $size[1] ) <= 768 && strlen( $bytes ) <= 8388608 && $size['mime'] === $info['mime']
				&& array( $size[0], $size[1] ) === wp_constrain_dimensions( $info[0], $info[1], 768, 768 )
				&& self::unchanged( $path, $stat )
				&& self::matches_attachment( $id, $path, $root, $meta ) ? $bytes : null;
		} catch ( Throwable $error ) {
			return null;
		} finally {
			foreach ( @scandir( $dir ) ?: array() as $temp ) {
				if ( '.' !== $temp && '..' !== $temp ) {
					@unlink( $dir . '/' . $temp );
				}
			}
			@rmdir( $dir );
		}
	}

	/** @phpstan-impure */
	private static function unchanged( string $path, array $before ): bool {
		clearstatcache( true, $path );
		$after = @lstat( $path );
		foreach ( array( 'dev', 'ino', 'size', 'mtime', 'ctime', 'nlink' ) as $field ) {
			if ( ! $after || $before[ $field ] !== $after[ $field ] ) {
				return false;
			}
		}
		return true;
	}

	private static function size_pin( string $primary, string $name, string $jpeg ): string {
		return hash( 'sha256', 'wp-size-v1:' . $primary . ':' . $name . ':' . $jpeg );
	}

	/** Confirm the unfiltered attachment and sizes against unique durable rows.
	 * @phpstan-impure
	 */
	private static function matches_attachment( int $id, string $path, string $root, $meta ): bool {
		global $wpdb;
		if ( ! empty( $wpdb->last_error ) || ( false !== $meta && ! is_array( $meta ) ) ) {
			return false;
		}
		$relative = substr( $path, strlen( $root ) + 1 );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata')", $id
		) );
		$stored = array_column( $rows ?? array(), 'meta_value', 'meta_key' );
		if ( $wpdb->last_error || count( $stored ) !== count( $rows ?? array() )
			|| ! in_array( $stored['_wp_attached_file'] ?? null, array( $path, $relative ), true ) ) {
			return false;
		}
		return false === $meta ? 1 === count( $stored ) : ( ( $meta['file'] ?? null ) === $relative
			&& ( $stored['_wp_attachment_metadata'] ?? null ) === maybe_serialize( $meta ) );
	}

	/** Only standard, uncropped siblings of the current local attachment are candidates. */
	private static function intermediate( int $id, string $path, string $root, array $stat, string $header, array $sizes, ?string &$chosen ): ?string {
		global $wpdb;
		$meta = wp_get_attachment_metadata( $id, true );
		if ( ! empty( $wpdb->last_error ) ) {
			return null;
		}
		$relative = substr( $path, strlen( $root ) + 1 );
		if ( ! is_array( $meta ) || ( $meta['file'] ?? null ) !== $relative || ( $meta['filesize'] ?? null ) !== $stat['size']
			|| ! is_array( $meta['sizes'] ?? null ) || $stat['nlink'] !== 1 ) {
			return '';
		}
		$info = $header ? @getimagesizefromstring( $header ) : false;
		if ( ! $info || $info[0] !== ( $meta['width'] ?? null ) || $info[1] !== ( $meta['height'] ?? null )
			|| $info['mime'] !== get_post_mime_type( $id ) || max( $info[0], $info[1] ) <= 768 ) {
			return '';
		}
		foreach ( $sizes as $name ) {
			$row = $meta['sizes'][ $name ] ?? null;
			if ( ! is_array( $row ) ) {
				continue;
			}
			$w = $row['width'] ?? null;
			$h = $row['height'] ?? null;
			if ( ! is_int( $w ) || ! is_int( $h ) || min( $w, $h ) <= 0 || max( $w, $h ) < 768 || max( $w, $h ) > 1024
				|| $w > $info[0] || $h > $info[1] || abs( $w * $info[1] - $h * $info[0] ) > max( $info[0], $info[1] ) / 2
				|| ( $row['mime-type'] ?? null ) !== $info['mime'] ) {
				continue;
			}
			$stem = pathinfo( $path, PATHINFO_FILENAME );
			$ext = pathinfo( $path, PATHINFO_EXTENSION );
			$suffix = "-{$w}x{$h}." . $ext;
			$filename = $row['file'] ?? null;
			if ( $filename !== $stem . $suffix ) {
				// Core can generate sizes from the original before assigning -scaled.
				$original = substr( $stem, 0, -7 );
				if ( ! str_ends_with( $stem, '-scaled' ) || ! $original || ( $meta['original_image'] ?? null ) !== $original . '.' . $ext
					|| $filename !== $original . $suffix ) {
					continue;
				}
			}
			$sub = dirname( $path ) . DIRECTORY_SEPARATOR . $filename;
			clearstatcache( true, $sub );
			$child = @lstat( $sub );
			if ( ! $child || ! is_file( $sub ) || realpath( $sub ) !== $sub || $child['nlink'] !== 1
				|| $child['mtime'] <= $stat['mtime'] || $child['size'] > 8388608 || ( $row['filesize'] ?? null ) !== $child['size'] ) {
				continue;
			}
			$bytes = @file_get_contents( $sub, false, null, 0, 8388609 );
			$size = $bytes ? @getimagesizefromstring( $bytes ) : false;
			if ( ! $size || $size[0] !== $w || $size[1] !== $h || $size['mime'] !== $info['mime'] || strlen( $bytes ) !== $child['size'] ) {
				continue;
			}
			if ( ! self::matches_attachment( $id, $path, $root, $meta ) ) {
				return null;
			}
			if ( ! self::unchanged( $path, $stat ) || ! self::unchanged( $sub, $child ) ) {
				return null;
			}
			$chosen = $name;
			return $bytes;
		}
		return '';
	}

	/** A bookmarked list is not a signed search. Recheck the bounded batch without a model call. */
	public static function managed_list_ids( array $ids, bool &$failed = false ): array {
		$failed = true;
		if ( ! self::managed() || ! self::available() || count( $ids ) > 10 ) { return array(); }
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || $id > 2147483647 ) { return array(); }
		}
		return self::verified_ids( $ids, null, $failed );
	}

	/** Search also requires the signed pixel revision. Never trust a bookmarked ID as proof. */
	private static function verified_ids( array $ids, ?array $digests, bool &$failed ): array {
		$scope = Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
		$visible = Npcink_Cloud_Site_Knowledge_Change_Bridge::visible_media_ids( $ids, $failed );
		if ( $failed ) { return array(); }
		$confirmed = array();
		foreach ( $ids as $id ) {
			if ( ! in_array( $id, $visible, true ) || ! current_user_can( 'read_post', $id ) || ! current_user_can( 'edit_post', $id ) ) { continue; }
			if ( isset( Npcink_Cloud_Site_Knowledge_Change_Bridge::source_lifecycle_summary()['items'][ 'media:' . $id ] ) ) { continue; }
			$allowed = self::managed_eligibility( $id, $usage, $jpeg, true );
			if ( null === $allowed ) { $failed = true; return array(); }
			if ( ! $allowed ) { continue; }
			$digest = hash( 'sha256', $jpeg );
			if ( null === $digests || $digest === $digests[ $id ] ) { $confirmed[ $digest ] ??= $id; }
		}
		$failed = ! self::managed() || ! self::available() || $scope !== Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
		return $failed ? array() : array_values( $confirmed );
	}

	/** @return int[]|WP_Error Ordered, currently readable attachments only. */
	public static function search( string $query ) {
		$query = trim( $query );
		$managed = self::managed();
		if ( ! self::available() || ( $managed && ! Npcink_Cloud_Site_Knowledge_Change_Bridge::media_guest_ready() ) || ! preg_match( '/^.{1,500}$/uD', $query ) ) {
			return new WP_Error( 'cloud_media_search_unavailable' );
		}
		$scope = Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
		$rows = self::send( 'search', array( 'query' => $query ), wp_generate_uuid4() );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		if ( ! self::available() || $scope !== Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() ) { return new WP_Error( 'cloud_media_search_unavailable' ); }
		if ( $managed !== self::managed() ) { return new WP_Error( 'cloud_media_search_unavailable' ); }
		if ( $managed ) {
			$failed = false;
			$ids = self::verified_ids( array_column( $rows, 'attachment_id' ), array_column( $rows, 'sha256', 'attachment_id' ), $failed );
			return $failed ? new WP_Error( 'cloud_media_search_unavailable' ) : $ids;
		}
		$pins = self::pins();
		$ids = array();
		foreach ( $rows as $row ) {
			$id = $row['attachment_id'];
			if ( isset( $pins[ $id ] ) && $pins[ $id ]['sha256'] === $row['sha256'] && '' !== self::source( $id, $pins[ $id ] ) ) {
				$ids[] = $id;
			}
		}
		if ( ! self::available() || $managed !== self::managed() || $scope !== Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() ) { return new WP_Error( 'cloud_media_search_unavailable' ); }
		return $ids;
	}

	/** Local host inventory only. A fingerprint is neither an upload nor a grant. */
	public static function fingerprint( int $id, ?string &$observed_file = null ): ?array {
		$observed_file = null;
		$pins = self::pins( $generation );
		if ( null === $generation || $id < 1 || $id > 2147483647 ) {
			return null;
		}
		$prior = $pins[ $id ] ?? null;
		if ( $prior ) {
			$known = self::source( $id, $prior, $observed_file, $state );
			if ( '' !== $known ) {
				$size = @getimagesizefromstring( $known );
				return $size && $size['mime'] === get_post_mime_type( $id ) ? $prior : null;
			}
			if ( 'replaced' !== $state && 'large_version_changed' !== $state ) {
				return null;
			}
		}
		// A new resampling path can change the JPEG even when only mtime changed.
		// A large primary with an uncertain prior still needs a verified WP size.
		$allow_new_editor = ! $prior || 'replaced' === $state;
		$bytes = self::source( $id, null, $observed_file, $source, $normalized, $allow_new_editor );
		if ( '' === $bytes ) {
			return null;
		}
		$jpeg = $normalized ?? self::thumbnail( $id, $bytes );
		if ( $prior && 'large_version_changed' === $state && ( ! $normalized || hash( 'sha256', $jpeg ) === $prior['sha256'] ) ) {
			return null; // A changed stat or path alone is not evidence of new image content.
		}
		return '' === $jpeg ? null : array( 'source' => $source, 'sha256' => hash( 'sha256', $jpeg ) );
	}

	private static function thumbnail( int $id, string $bytes ): string {
		$size = '' !== $bytes ? @getimagesizefromstring( $bytes ) : false;
		if ( ! $size || $size[0] * $size[1] > 16000000 || $size['mime'] !== get_post_mime_type( $id )
			|| ! self::has_headroom( $size, strlen( $bytes ) ) || ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) {
			return '';
		}
		$image = @imagecreatefromstring( $bytes );
		if ( ! $image ) {
			return '';
		}
		$scale = min( 1, 768 / max( $size[0], $size[1] ) );
		$w = max( 1, (int) ( $size[0] * $scale ) );
		$h = max( 1, (int) ( $size[1] * $scale ) );
		$thumb = imagecreatetruecolor( $w, $h );
		if ( ! $thumb || ! imagefill( $thumb, 0, 0, 0xffffff ) || ! imagecopyresampled( $thumb, $image, 0, 0, 0, 0, $w, $h, $size[0], $size[1] ) ) {
			return '';
		}
		ob_start();
		imagejpeg( $thumb, null, 85 );
		$jpeg = ob_get_clean();
		// GD may add a COM marker after JFIF. Remove that marker before fingerprinting.
		if ( is_string( $jpeg ) && "\xff\xfe" === substr( $jpeg, 20, 2 ) ) {
			$jpeg = substr( $jpeg, 0, 20 ) . substr( $jpeg, 22 + unpack( 'n', substr( $jpeg, 22, 2 ) )[1] );
		}
		return is_string( $jpeg ) && strlen( $jpeg ) <= 1048576 ? $jpeg : '';
	}

	private static function fence( string $scope, string $generation ): string {
		return 'npcink_cloud_native_media_revoked_' . hash( 'sha256', $scope . '|' . $generation );
	}

	/** Read-only inventory signal. Only a verified host reconciliation can rotate the grant. */
	public static function needs_rotation( string $scope, string $generation ): bool {
		$key = self::fence( $scope, $generation );
		return isset( self::$withdrawn[ $key ] ) || false !== get_option( $key, false );
	}

	/** Block reentrant delivery even when both durable writes fail. */
	private static array $withdrawn = array();

	/** Preserve host inventory. Never replace a concurrently changed manifest. */
	private static function stop_generation( $grant, string $scope, string $generation ): void {
		global $wpdb;
		if ( ! is_array( $grant ) || ( $grant['scope'] ?? null ) !== $scope || ( $grant['generation'] ?? null ) !== $generation ) {
			return;
		}
		$name = 'npcink_cloud_native_media_scope';
		$before = maybe_serialize( $grant );
		$grant['upload_blocked_generation'] = $generation;
		$wpdb->query( $wpdb->prepare(
			'UPDATE %i SET option_value = %s WHERE option_name = %s AND HEX(option_value) = HEX(%s)',
			$wpdb->options, maybe_serialize( $grant ), $name, $before
		) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	private static function withdraw( string $scope, string $generation, array $items, string $operation ) {
		$key = self::fence( $scope, $generation );
		self::$withdrawn[ $key ] = true;
		$grant = get_option( 'npcink_cloud_native_media_scope' );
		$recorded = add_option( $key, '1', '', false ) || '1' === get_option( $key );
		if ( ! $recorded ) {
			self::stop_generation( $grant, $scope, $generation );
		}
		$pins = self::pins( $current_generation, $current_scope );
		if ( $scope !== $current_scope || $generation !== $current_generation ) {
			return new WP_Error( 'cloud_media_authorization_changed' );
		}
		foreach ( $items as $id => $digest ) {
			if ( ( $pins[ $id ]['sha256'] ?? null ) !== $digest ) {
				return new WP_Error( 'cloud_media_authorization_changed' );
			}
		}
		// A successful withdrawal rotates the generation. Never send a second stale batch.
		// Keep the fence and signal that the trusted host must reconcile the complete change.
		if ( count( $items ) > 100 ) {
			return new WP_Error( 'cloud_media_inventory_incomplete' );
		}
		// Still attempt remote removal when local storage fails, but never report success.
		$rows = self::send( 'withdraw', compact( 'generation', 'items' ), $operation );
		return $recorded ? $rows : new WP_Error( 'cloud_media_withdraw_not_recorded' );
	}

	/**
	 * Recheck both the validated WP view and durable state (request caches can be stale).
	 *
	 * @phpstan-impure
	 */
	private static function can_send( int $id, array $pin, string $scope, string $generation, array $settings ): bool {
		global $wpdb;
		$name = Npcink_Cloud_Addon_Settings::option_name();
		$manifest = 'npcink_cloud_native_media_scope';
		require_once __DIR__ . '/class-cloud-media-inventory.php';
		if ( ! Npcink_Cloud_Media_Inventory::eligible_for_upload( $id ) ) {
			return false;
		}
		$connection = get_option( $name );
		$grant = get_option( $manifest );
		Npcink_Cloud_Addon_Settings::invalidate_settings_cache();
		$current = self::pins( $current_generation, $current_scope );
		if ( $scope !== $current_scope || $generation !== $current_generation || ( $current[ $id ] ?? null ) !== $pin
			|| $settings !== Npcink_Cloud_Addon_Settings::get_settings() ) {
			return false;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s)",
			$name, $manifest, self::fence( $scope, $generation )
		) );
		$stored = array_column( $rows ?? array(), 'option_value', 'option_name' );
		return ! isset( self::$withdrawn[ self::fence( $scope, $generation ) ] )
			&& ( $grant['upload_blocked_generation'] ?? null ) !== $generation
			&& 2 === count( $stored ) && ( $stored[ $name ] ?? null ) === maybe_serialize( $connection )
			&& ( $stored[ $manifest ] ?? null ) === maybe_serialize( $grant );
	}

	/** @return true|WP_Error Explicit host delivery only; never grant a changed file. */
	public static function deliver( int $id, bool $withdraw, string $operation, bool $continue_history = false ) {
		if ( $continue_history && ( $withdraw || ! current_user_can( 'manage_options' ) ) ) {
			return new WP_Error( 'cloud_media_delivery_denied' );
		}
		$pin = self::pins( $generation, $scope )[ $id ] ?? null;
		if ( ! $pin || ! preg_match( '/^[a-zA-Z0-9_-]{8,64}$/D', $operation ) ) {
			return new WP_Error( 'cloud_media_delivery_denied' );
		}
		if ( $withdraw ) {
			$rows = self::withdraw( $scope, $generation, array( $id => $pin['sha256'] ), $operation );
			return is_wp_error( $rows ) ? $rows : true;
		}
		$settings = Npcink_Cloud_Addon_Settings::get_settings();
		$bytes = self::source( $id, $pin, $observed, $version, $normalized );
		$jpeg = $normalized ?? self::thumbnail( $id, $bytes );
		if ( ! $jpeg || hash( 'sha256', $jpeg ) !== $pin['sha256'] || ! self::can_send( $id, $pin, $scope, $generation, $settings ) ) {
			return new WP_Error( 'cloud_media_source_changed' );
		}
		$client = new Npcink_Cloud_Runtime_Client( $settings );
		$artifact = $client->upload_media_artifact( array( 'contents' => $jpeg, 'filename' => 'thumbnail.jpg', 'mime_type' => 'image/jpeg' ), '', 'pixels_upload_' . $operation );
		if ( is_wp_error( $artifact ) || '' === self::source( $id, $pin ) || ! self::can_send( $id, $pin, $scope, $generation, $settings ) ) {
			return new WP_Error( 'cloud_media_upload_unavailable' );
		}
		$input = array( 'attachment_id' => $id, 'sha256' => $pin['sha256'], 'source_artifact_id' => $artifact['artifact_id'] );
		if ( $continue_history ) { $input['operation_source'] = 'admin_continue'; }
		$rows = self::send( 'index', $input, $operation, $settings );
		return is_wp_error( $rows ) ? $rows : true;
	}

	/** @return array|WP_Error */
	private static function send( string $action, array $input, string $operation, ?array $settings = null ) {
		$settings ??= Npcink_Cloud_Addon_Settings::get_settings();
		$client = new Npcink_Cloud_Runtime_Client( $settings );
		$kind = 'search' === $action ? 'search' : 'sync';
		$payload = array(
			'ability_name' => 'npcink-cloud/site-knowledge-' . $kind,
			'contract_version' => 'site_knowledge_' . $kind . '.v1',
			'execution_pattern' => 'inline', 'data_classification' => 'internal', 'storage_mode' => 'result_only',
			'timeout_seconds' => 20, 'retention_ttl' => 86400, 'retry_max' => 0, 'policy' => array( 'allow_fallback' => false ),
			'input' => $input + array( 'media_surface' => self::SURFACE, 'action' => $action, 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false ),
		);
		$response = $client->execute_runtime( $payload, '', 'pixels_' . $action . '_' . $operation );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'cloud_media_runtime_unavailable' );
		}
		$data = $response['data'] ?? array();
		$result = $data['result'] ?? array();
		$rows = $result['results'] ?? null;
		if ( 'ok' !== ( $response['status'] ?? null ) || 'succeeded' !== ( $data['status'] ?? null ) || ! is_string( $data['run_id'] ?? null ) || ! preg_match( '/^run_[a-zA-Z0-9_-]{1,100}$/D', $data['run_id'] )
			|| ( $result['site_id'] ?? null ) !== $settings['site_id'] || ( $result['media_surface'] ?? null ) !== self::SURFACE
			|| ( $result['action'] ?? null ) !== $action || ( $result['write_posture'] ?? null ) !== 'suggestion_only'
			|| ( $result['direct_wordpress_write'] ?? null ) !== false || ! is_array( $rows ) || array_values( $rows ) !== $rows || count( $rows ) > 10 ) {
			return new WP_Error( 'cloud_media_receipt_invalid' );
		}
		$seen = array();
		foreach ( $rows as $row ) {
			$id = $row['attachment_id'] ?? null;
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) || count( $row ) !== 2 || ! is_string( $row['sha256'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $row['sha256'] ) ) {
				return new WP_Error( 'cloud_media_receipt_invalid' );
			}
			$seen[ $id ] = true;
		}
		if ( ( 'withdraw' === $action && $rows ) || ( 'index' === $action && ( 1 !== count( $rows ) || $rows[0]['attachment_id'] !== $input['attachment_id'] || $rows[0]['sha256'] !== $input['sha256'] ) ) ) {
			return new WP_Error( 'cloud_media_receipt_invalid' );
		}
		return $rows;
	}
}
