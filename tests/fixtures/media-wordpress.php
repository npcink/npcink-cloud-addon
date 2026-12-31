<?php
declare(strict_types=1);
function wp_convert_hr_to_bytes( $value ) { return 268435456; }
require_once dirname( __DIR__ ) . '/helpers.php';
maca_load_addon_classes();
require_once MACA_TEST_ROOT . '/includes/class-cloud-site-knowledge-change-bridge.php';
require_once MACA_TEST_ROOT . '/includes/class-cloud-native-media-transport.php';
use Npcink_Cloud_Native_Media_Transport as Media;
function current_user_can( $cap, $id = 0 ) { return $cap !== ( $GLOBALS['denied'] ?? '' ) && ! ( 15 === $id && $cap === ( $GLOBALS['parent_denied'] ?? '' ) ); }
function get_post_thumbnail_id( $id ) { return 0; }
function wp_get_attachment_url( $id ) { return 'https://wordpress.example.test/photo.png'; }
function rest_url( string $path = '' ): string { return ( $GLOBALS['guest_origin'] ?? 'https://wordpress.example.test' ) . '/wp-json/' . $path; }
function wp_safe_remote_get( $url, $args ) {
	if ( ! empty( $GLOBALS['guest_failure'] ) ) { return new WP_Error( 'offline' ); }
	$rows = array();
	foreach ( $GLOBALS['guest_ids'] ?? array( 7 ) as $id ) {
		$rows[] = array( 'id' => $id, 'post' => $GLOBALS['media_posts'][ $id ]->post_parent ?: null, 'status' => 'inherit', 'source_url' => wp_get_attachment_url( $id ) );
	}
	return array( 'response' => array( 'code' => 200 ), 'body' => $GLOBALS['guest_body'] ?? wp_json_encode( $GLOBALS['guest_hidden'] ? array() : $rows ) );
}
function get_post( $id ) { return $GLOBALS['media_posts'][ $id ] ?? null; }
function get_attached_file( $id, $raw ) {
	if ( isset( $GLOBALS['on_file'] ) ) {
		$callback = $GLOBALS['on_file'];
		unset( $GLOBALS['on_file'] );
		$callback();
	}
	return $GLOBALS['test_file'];
}
function maybe_serialize( $value ) { return is_array( $value ) ? serialize( $value ) : $value; }
function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
	if ( ! empty( $GLOBALS['fail_fence'] ) && str_starts_with( $name, 'npcink_cloud_native_media_revoked_' ) ) {
		return false;
	}
	return false === get_option( $name ) && update_option( $name, $value, (bool) $autoload );
}
function wp_cache_delete( $key, $group ) { $GLOBALS['evicted'][] = array( $key, $group ); }
function do_action( $hook, ...$args ) { $GLOBALS['fired'][] = array( $hook, $args ); }
// Independent durable view allows simulation of stale request-local option caches.
$wpdb = new class {
	public $options = 'wp_options';
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $last_error = '';
	public function prepare( $query, ...$names ) {
		if ( str_contains( $query, 'AS featured' ) ) { return array( 'after' => $names[1] ); }
		if ( str_contains( $query, 'FROM wp_posts ' ) ) { return array( 'ids' => $names[0] ); }
		if ( str_contains( $query, 'FROM wp_postmeta' ) ) { return array( 'attachment' => $names[0] ); }
		if ( str_starts_with( $query, 'UPDATE' ) ) {
			maca_assert( str_contains( $query, 'HEX(option_value) = HEX(%s)' ), 'Fallback requires a byte-exact manifest match.' );
		}
		return $names;
	}
	public function query( $args ) {
		if ( 3 === count( $args ) && Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION === $args[1] ) {
			return (int) add_option( $args[1], unserialize( $args[2], array( 'allowed_classes' => false ) ) );
		}
		[ $table, $after, $name, $before ] = $args;
		if ( ! empty( $GLOBALS['read_only'] ) ) {
			return false;
		}
		if ( isset( $GLOBALS['concurrent'] ) ) {
			update_option( $name, $GLOBALS['concurrent'] );
		}
		if ( maybe_serialize( get_option( $name ) ) !== $before ) {
			return 0;
		}
		update_option( $name, unserialize( $after, array( 'allowed_classes' => false ) ) );
		return 1;
	}
	public function get_results( $names ) {
		if ( isset( $names['after'] ) ) {
			if ( ! empty( $GLOBALS['reference_failure'] ) ) { return null; }
			$rows = array();
			foreach ( $GLOBALS['media_posts'] as $post ) {
				if ( $post->ID > $names['after'] && in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
					$rows[] = (object) ( (array) $post + array( 'body' => $post->post_content ?? '', 'featured' => false ) );
				}
			}
			return array_slice( $rows, 0, 16 );
		}
		if ( isset( $names['ids'] ) ) {
			return array_map( static function ( $id ) {
				return $GLOBALS['db_posts'][ $id ] ?? $GLOBALS['media_posts'][ $id ];
			}, $names['ids'] );
		}
		if ( isset( $names['attachment'] ) ) {
			if ( ! empty( $GLOBALS['fail_thumbnail_once'] ) ) { $GLOBALS['fail_thumbnail_once'] = false; return array(); }
			$meta = $GLOBALS['stored_thumbnail'] ?? $GLOBALS['thumbnail_meta'][ $names['attachment'] ] ?? false;
			if ( false === $meta ) {
				return array( (object) array( 'meta_key' => '_wp_attached_file', 'meta_value' => basename( $GLOBALS['test_file'] ) ) );
			}
			return array( (object) array( 'meta_key' => '_wp_attached_file', 'meta_value' => $meta['file'] ?? '' ),
				(object) array( 'meta_key' => '_wp_attachment_metadata', 'meta_value' => serialize( $meta ) ) );
		}
		$rows = array();
		foreach ( $names as $name ) {
			$value = $GLOBALS['durable'][ $name ] ?? get_option( $name );
			if ( false !== $value ) {
				$rows[] = (object) array( 'option_name' => $name, 'option_value' => maybe_serialize( $value ) );
			}
		}
		return $rows;
	}
};
function wp_get_upload_dir() { return array( 'basedir' => dirname( $GLOBALS['test_file'] ) ); }
function wp_is_stream( $file ) { return str_contains( $file, '://' ); }
function wp_get_attachment_metadata( $id, $raw ) { return $GLOBALS['thumbnail_meta'][ $id ] ?? false; }
function get_post_mime_type( $id ) { return 'image/png'; }
function is_post_publicly_viewable( $post ) { if ( is_int( $post ) ) { $post = get_post( $post ); } return 'publish' === $post->post_status; }
function receipt( $action, $rows, $extra = array() ) {
	$result = $extra + array( 'action' => $action, 'site_id' => 'site_test', 'media_surface' => 'wordpress_native_media_v1', 'results' => $rows, 'direct_wordpress_write' => false, 'write_posture' => 'suggestion_only' );
	return response_for( $result );
}
function response_for( $result ) {
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'run_id' => 'run_media', 'status' => 'succeeded', 'result' => $result ) ) ) );
}
maca_reset_test_state();
$test_file = tempnam( sys_get_temp_dir(), 'pxt' );
register_shutdown_function( static function () use ( $test_file ) { unlink( $test_file ); } );
$media_posts[7] = (object) array( 'ID' => 7, 'post_status' => 'inherit', 'post_type' => 'attachment', 'post_password' => '', 'post_parent' => 0, 'post_mime_type' => 'image/png' );
$jpeg = 'placeholder';
file_put_contents( $test_file, 'fixture' );
if ( function_exists( 'imagejpeg' ) && function_exists( 'imagepng' ) ) {
	$image = imagecreatetruecolor( 128, 128 );
	imagepng( $image, $test_file );
	ob_start(); imagejpeg( $image, null, 85 ); $jpeg = ob_get_clean();
	$jpeg = preg_replace( '/\xff\xfe..CREATOR: gd-jpeg[^\xff]*/s', '', $jpeg );
}
