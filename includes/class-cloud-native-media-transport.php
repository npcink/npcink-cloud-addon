<?php
/** Signed transport for an explicitly pinned development media set. */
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
		if ( ! is_array( $grant ) || Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() !== ( $grant['scope'] ?? null )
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

	/** Local readiness only; no provider request or disclosure of pins. */
	public static function available(): bool {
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
	private static function source( int $id, ?array $pin, ?string &$observed_file = null ): string {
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
		return self::pinned_file( $id, $pin, $observed_file );
	}

	private static function pinned_file( int $id, ?array $pin, ?string &$observed_file = null ): string {
		$file = get_attached_file( $id, true );
		$base = wp_get_upload_dir()['basedir'] ?? '';
		if ( ! $file || ! $base || wp_is_stream( $file ) || wp_is_stream( $base ) ) {
			return '';
		}
		$observed_file = $file;
		$root = realpath( $base );
		$path = realpath( $file );
		if ( ! $root || ! $path || ! str_starts_with( $path, $root . DIRECTORY_SEPARATOR ) || ! is_file( $path ) || ! is_readable( $path ) ) {
			return '';
		}
		$bytes = file_get_contents( $path, false, null, 0, 8388609 );
		return is_string( $bytes ) && strlen( $bytes ) <= 8388608 && ( null === $pin || hash( 'sha256', $bytes ) === $pin['source'] ) ? $bytes : '';
	}

	/** @return int[]|WP_Error Ordered, currently readable attachments only. */
	public static function search( string $query ) {
		$query = trim( $query );
		if ( ! self::pins() || ! preg_match( '/^.{1,500}$/uD', $query ) ) {
			return new WP_Error( 'cloud_media_search_unavailable' );
		}
		$rows = self::send( 'search', array( 'query' => $query ), wp_generate_uuid4() );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$pins = self::pins();
		$ids = array();
		foreach ( $rows as $row ) {
			$id = $row['attachment_id'];
			if ( isset( $pins[ $id ] ) && $pins[ $id ]['sha256'] === $row['sha256'] && '' !== self::source( $id, $pins[ $id ] ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/** Local host inventory only. A fingerprint is neither an upload nor a grant. */
	public static function fingerprint( int $id, ?string &$observed_file = null ): ?array {
		$observed_file = null;
		$pins = self::pins( $generation );
		if ( null === $generation || $id < 1 || $id > 2147483647 ) {
			return null;
		}
		$bytes = self::source( $id, null, $observed_file );
		if ( '' === $bytes ) {
			return null;
		}
		$source = hash( 'sha256', $bytes );
		$size = @getimagesizefromstring( $bytes );
		if ( $size && ( $pins[ $id ]['source'] ?? null ) === $source && $size['mime'] === get_post_mime_type( $id ) ) {
			return $pins[ $id ];
		}
		$jpeg = self::thumbnail( $id, $bytes );
		return '' === $jpeg ? null : array( 'source' => $source, 'sha256' => hash( 'sha256', $jpeg ) );
	}

	private static function thumbnail( int $id, string $bytes ): string {
		$size = '' !== $bytes ? @getimagesizefromstring( $bytes ) : false;
		if ( ! $size || $size[0] * $size[1] > 16000000 || $size['mime'] !== get_post_mime_type( $id ) || ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) {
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
		$jpeg = self::thumbnail( $id, self::source( $id, $pin ) );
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
