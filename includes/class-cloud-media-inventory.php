<?php
/** Local discovery for the trusted, independently authorized media host. */
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class Npcink_Cloud_Media_Inventory {
	private const PAGE_SIZE = 100;
	private const OPTION = 'npcink_cloud_native_media_scope';

	/**
	 * Each WP call may issue a fresh query and replace last_error.
	 *
	 * @phpstan-impure
	 */
	private static function database_failed(): bool {
		global $wpdb;
		return '' !== $wpdb->last_error;
	}

	/** Automatic delivery is narrower than a manually approved editor preview. */
	public static function eligible( int $id ): bool {
		$seen = array();
		return self::inspect( $id, $seen );
	}

	private static function observe( int $id, array &$seen ) {
		// A second attachment cannot overwrite the first observation of its parent.
		if ( ! array_key_exists( $id, $seen ) ) {
			$post = get_post( $id );
			$seen[ $id ] = $post ? clone $post : null;
		}
		return $seen[ $id ];
	}

	private static function inspect( int $id, array &$seen ): bool {
		if ( $id < 1 || $id > 2147483647 ) {
			return false;
		}
		$post = self::observe( $id, $seen );
		if ( ! $post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status
			|| '' !== $post->post_password || ! in_array( $post->post_mime_type, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			return false;
		}
		if ( ! $post->post_parent ) {
			return true;
		}
		$parent = self::observe( (int) $post->post_parent, $seen );
		return $parent && 'publish' === $parent->post_status && '' === $parent->post_password && is_post_publicly_viewable( $parent );
	}

	/** Compare the paths actually read, not a second lookup from the same metadata cache. */
	private static function matches_files( array $files, string $base ): bool {
		global $wpdb;
		if ( ! $files ) {
			return true;
		}
		$slots = implode( ',', array_fill( 0, count( $files ), '%d' ) );
		$sql = $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND post_id IN ($slots)", array_keys( $files ) );
		$rows = $wpdb->get_results( $sql );
		if ( self::database_failed() || ! is_array( $rows ) || count( $rows ) !== count( $files ) ) {
			return false;
		}
		foreach ( $rows as $row ) {
			$value = $row->meta_value;
			if ( ! is_string( $value ) || '' === $value || ! isset( $files[ $row->post_id ] ) ) {
				return false;
			}
			// Mirror get_attached_file(): upload_dir filters can leave a trailing slash.
			$absolute = str_starts_with( $value, '/' ) || ( ':\\' === substr( $value, 1, 2 ) );
			$path = $absolute ? $value : $base . '/' . $value;
			if ( $files[ $row->post_id ] !== $path ) {
				return false;
			}
			unset( $files[ $row->post_id ] );
		}
		return ! $files;
	}

	/** Automatic uploads require current storage evidence; failure is not removal authority. */
	public static function eligible_for_upload( int $id ): bool {
		$seen = array();
		return self::inspect( $id, $seen ) && self::matches_posts( $seen );
	}

	/** Attachment IDs explicitly embedded by core. Never treat arbitrary numbers as references. */
	public static function embedded_ids( string $content ): ?array {
		if ( false === preg_match_all( '~<img\b[^>]*\bclass\s*=\s*(["\'])[^"\']*\bwp-image-(\d+)\b[^"\']*\1~i', $content, $matches ) ) { return null; }
		$ids = $matches[2];
		if ( false === preg_match_all( '~\[gallery\b[^\]]*\b(?:ids|include)\s*=\s*(["\'])([\d,\s]+)\1~i', $content, $matches ) ) { return null; }
		foreach ( $matches[2] as $list ) { $ids = array_merge( $ids, explode( ',', $list ) ); }
		if ( false === preg_match_all( '~<!--\s+wp:(image|gallery|cover|media-text)\s+(\{.*?\})\s*/?-->~s', $content, $matches, PREG_SET_ORDER ) ) { return null; }
		foreach ( $matches as $block ) {
			$attrs = json_decode( $block[2], true );
			if ( ! is_array( $attrs ) ) { return null; }
			$values = 'gallery' === $block[1] ? ( $attrs['ids'] ?? array() ) : array( $attrs[ 'media-text' === $block[1] ? 'mediaId' : 'id' ] ?? 0 );
			if ( ! is_array( $values ) ) { return null; }
			foreach ( $values as $value ) {
				if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) { return null; }
				$ids[] = $value;
			}
		}
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/** Only managed pixels use insertion evidence. Host pins and metadata retain their own gates. */
	public static function public_eligibility( int $id, ?string &$usage = null ): ?bool {
		global $wpdb;
		$usage = null;
		if ( $id < 1 || $id > 2147483647 ) { return null; }
		$seen = array();
		$post = self::observe( $id, $seen );
		if ( ! self::matches_posts( $seen ) ) { return null; }
		if ( ! $post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status || '' !== $post->post_password
			|| ! in_array( $post->post_mime_type, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) { return false; }
		$url = wp_get_attachment_url( $id );
		$path = $url ? wp_parse_url( $url, PHP_URL_PATH ) : null;
		if ( ! is_string( $path ) || ! str_ends_with( $url, $path ) || ! pathinfo( $path, PATHINFO_EXTENSION ) ) { return null; }
		$stem = preg_replace( '/-scaled$/', '', pathinfo( $path, PATHINFO_FILENAME ) );
		$base = substr( $path, 0, -strlen( basename( $path ) ) ) . $stem;
		$image = '~(?:^|[\s"\'(])(?:' . preg_quote( substr( $url, 0, -strlen( $path ) ), '~' ) . ')?' . preg_quote( $base, '~' )
			. '(?:-scaled)?(?:-\d+x\d+)?\.' . preg_quote( pathinfo( $path, PATHINFO_EXTENSION ), '~' ) . '(?=[\s"\'?#),]|$)~';
		// Bound each read. A truncated page, malformed block or failed SQL cannot prove absence.
		$after = 0;
		$used = false;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT p.ID,p.post_type,p.post_status,p.post_password,IF(OCTET_LENGTH(p.post_content)<=524288,p.post_content,NULL) AS body,
				 m.post_id AS featured FROM {$wpdb->posts} p
				 LEFT JOIN (SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key='_thumbnail_id' AND meta_value=%s) m ON m.post_id=p.ID
				 WHERE p.post_type IN ('post','page') AND p.ID>%d AND (m.post_id IS NOT NULL
				 OR INSTR(CAST(p.post_content AS BINARY), %s) OR (INSTR(CAST(p.post_content AS BINARY), %s)
				 AND (p.post_content LIKE %s OR p.post_content LIKE %s OR p.post_content LIKE %s)))
				 ORDER BY p.ID LIMIT 16",
				(string) $id, $after, $stem, (string) $id, '%wp-image-' . $id . '%', '%wp:%', '%[gallery%'
			) );
			if ( self::database_failed() || ! is_array( $rows ) ) { return null; }
			foreach ( $rows as $row ) {
				if ( (int) $row->ID <= $after || ! is_string( $row->body ) || ! property_exists( $row, 'featured' ) ) { return null; }
				$after = (int) $row->ID;
				$ids = self::embedded_ids( $row->body );
				$by_url = preg_match( $image, $row->body );
				if ( null === $ids || false === $by_url ) { return null; }
				if ( ! $row->featured && ! $by_url && ! in_array( $id, $ids, true ) ) { continue; }
				$used = true;
				if ( 'publish' === $row->post_status && '' === $row->post_password && is_post_publicly_viewable( (int) $row->ID ) ) {
					$usage = 'public';
					return true;
				}
			}
		} while ( 16 === count( $rows ) );
		$usage = $used ? 'restricted' : 'unused';
		return ! $used;
	}

	private static function matches_posts( array $seen ): bool {
		global $wpdb;
		foreach ( array_chunk( $seen, self::PAGE_SIZE, true ) as $batch ) {
			$slots = implode( ',', array_fill( 0, count( $batch ), '%d' ) );
			$sql = $wpdb->prepare( "SELECT ID,post_type,post_status,post_password,post_parent,post_mime_type FROM {$wpdb->posts} WHERE ID IN ($slots)", array_keys( $batch ) );
			$rows = $wpdb->get_results( $sql );
			if ( ! is_array( $rows ) || self::database_failed() ) {
				return false;
			}
			foreach ( $rows as $row ) {
				$post = $batch[ $row->ID ] ?? null;
				if ( ! $post || $post->post_type !== $row->post_type || $post->post_status !== $row->post_status
					|| $post->post_password !== $row->post_password || (int) $post->post_parent !== (int) $row->post_parent
					|| $post->post_mime_type !== $row->post_mime_type ) {
					return false;
				}
				unset( $batch[ $row->ID ] );
			}
			if ( array_filter( $batch ) ) {
				return false;
			}
		}
		return true;
	}

	private static function matches_storage( array $seen, array $grant, array $connection ): bool {
		global $wpdb;
		if ( ! self::matches_posts( $seen ) ) {
			return false;
		}
		// Read both records in the same statement: consent can change without rotating the grant.
		$name = Npcink_Cloud_Addon_Settings::option_name();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (%s, %s)",
			$name, self::OPTION
		) );
		if ( self::database_failed() || ! is_array( $rows ) || 2 !== count( $rows ) ) {
			return false;
		}
		$stored = array_column( $rows, 'option_value', 'option_name' );
		return serialize( $grant ) === ( $stored[ self::OPTION ] ?? null ) && serialize( $connection ) === ( $stored[ $name ] ?? null );
	}

	/**
	 * Compute a complete replacement for the grant, NOT a page of it.
	 * Local only: the caller must still obtain Cloud approval before adoption.
	 *
	 * @return array|WP_Error
	 */
	public static function snapshot( int $before_id = 0, array $recovery_ids = array() ) {
		global $wpdb;
		if ( 'cli' !== PHP_SAPI || ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'NPCINK_TOOLBOX_NATIVE_MEDIA_PILOT' ) || ! NPCINK_TOOLBOX_NATIVE_MEDIA_PILOT
			|| ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'cloud_media_inventory_denied' );
		}
		if ( $before_id < 0 || $before_id > 2147483647 ) {
			return new WP_Error( 'cloud_media_inventory_invalid_id' );
		}
		// A lost host response can leave a newly approved ID outside both discovery windows.
		if ( count( $recovery_ids ) > self::PAGE_SIZE ) {
			return new WP_Error( 'cloud_media_inventory_invalid_id' );
		}
		$recheck = array();
		foreach ( $recovery_ids as $offset => $id ) {
			if ( $offset !== count( $recheck ) || ! is_int( $id ) || $id < 1 || $id > 2147483647 || isset( $recheck[ $id ] ) ) {
				return new WP_Error( 'cloud_media_inventory_invalid_id' );
			}
			$recheck[ $id ] = true;
		}
		Npcink_Cloud_Addon_Settings::invalidate_settings_cache();
		$connection = get_option( Npcink_Cloud_Addon_Settings::option_name() );
		$grant = get_option( self::OPTION );
		$scope = Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
		if ( ! is_array( $connection ) || ! Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled()
			|| ( $grant['scope'] ?? null ) !== $scope || ! is_string( $grant['generation'] ?? null ) || ! preg_match( '/^[a-f0-9]{32}$/D', $grant['generation'] )
			|| ! is_array( $grant['items'] ?? null )
			|| ( $grant['items'] && ! Npcink_Cloud_Native_Media_Transport::available() ) ) {
			return new WP_Error( 'cloud_media_inventory_denied' );
		}
		$base = wp_get_upload_dir()['basedir'] ?? '';
		if ( ! $base || ! is_readable( $base ) || ! function_exists( 'imagejpeg' ) || ! function_exists( 'imagecreatefromstring' ) ) {
			return new WP_Error( 'cloud_media_inventory_unavailable' );
		}
		// Only additions are paged. Always revisit the newest uploads as well as every prior pin.
		$query = "SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_status='inherit' AND post_mime_type IN ('image/jpeg','image/png','image/webp') AND ID <= 2147483647";
		$ids = $wpdb->get_col( $query . ' ORDER BY ID DESC LIMIT 100' );
		if ( self::database_failed() || ! is_array( $ids ) ) {
			return new WP_Error( 'cloud_media_inventory_unavailable' );
		}
		$next = 0;
		if ( 100 === count( $ids ) ) {
			$boundary = (int) end( $ids );
			$boundary = $before_id ? min( $before_id, $boundary ) : $boundary;
			$older = $wpdb->get_col( $wpdb->prepare( $query . ' AND ID < %d ORDER BY ID DESC LIMIT 101', $boundary ) );
			if ( self::database_failed() || ! is_array( $older ) ) {
				return new WP_Error( 'cloud_media_inventory_unavailable' );
			}
			if ( 101 === count( $older ) ) {
				$next = (int) end( $older );
				if ( $next < 1 || $next >= $boundary ) {
					return new WP_Error( 'cloud_media_inventory_invalid_id' );
				}
			}
			$ids = array_merge( $ids, $older );
		}
		$seen = array();
		$items = array();
		$files = array();
		$skip = 0;
		$added = 0;
		$last_added = 0;
		$prior = array_keys( $grant['items'] );
		foreach ( array_unique( array_merge( $prior, $recovery_ids, $ids ) ) as $candidate ) {
			if ( $added >= self::PAGE_SIZE && ! isset( $recheck[ $candidate ] ) ) {
				// Resume after the last accepted ID, never skip the unexamined tail.
				$next = $before_id ? min( $last_added, $before_id ) : $last_added;
				break;
			}
			$id = (int) $candidate;
			if ( $id <= 0 || (string) $id !== (string) $candidate ) {
				return new WP_Error( 'cloud_media_inventory_invalid_id' );
			}
			$eligible = self::inspect( $id, $seen );
			if ( self::database_failed() ) {
				return new WP_Error( 'cloud_media_inventory_unavailable' );
			}
			$pin = $eligible ? Npcink_Cloud_Native_Media_Transport::fingerprint( $id, $observed_file ) : null;
			if ( self::database_failed() || ( $eligible && ! $pin && ( isset( $grant['items'][ $id ] ) || isset( $recheck[ $id ] ) ) ) ) {
				// Transient read/decoder or current-user failure is not deletion authority.
				return new WP_Error( 'cloud_media_inventory_incomplete' );
			}
			if ( $pin ) {
				if ( ! isset( $grant['items'][ $id ] ) ) {
					++$added;
					// Recovered IDs are not ordered discovery positions. A lost reply must
					// never grow the next recovery set beyond a single page.
					$last_added = isset( $recheck[ $id ] ) ? $before_id : $id;
				}
				$files[ $id ] = $observed_file;
				$items[ $id ] = $pin;
			} else {
				++$skip;
			}
		}
		foreach ( array_chunk( $files, self::PAGE_SIZE, true ) as $batch ) {
			if ( ! self::matches_files( $batch, $base ) ) {
				return new WP_Error( 'cloud_media_inventory_changed' );
			}
		}
		if ( ! self::matches_storage( $seen, $grant, $connection ) || $grant !== get_option( self::OPTION ) || $scope !== Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() ) {
			return new WP_Error( 'cloud_media_inventory_changed' );
		}
		return array(
			'scope' => $scope, 'generation' => $grant['generation'], 'hash' => hash( 'sha256', serialize( $grant ) ),
			'renew_fence' => ( $grant['upload_blocked_generation'] ?? null ) === $grant['generation']
				|| Npcink_Cloud_Native_Media_Transport::needs_rotation( $scope, $grant['generation'] ),
			'items' => (object) $items, 'skip' => $skip, 'limit' => $next > 0,
			'before_id' => $before_id, 'next_before_id' => $next, 'recovery_ids' => $recovery_ids,
			// limit describes discovery only. A partial grant never returns a snapshot.
			'previous' => count( $prior ), 'prior' => $prior, 'prior_complete' => true,
		);
	}
}
