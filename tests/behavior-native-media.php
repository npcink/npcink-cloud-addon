<?php
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
maca_load_addon_classes();
require_once MACA_TEST_ROOT . '/includes/class-cloud-site-knowledge-change-bridge.php';
require_once MACA_TEST_ROOT . '/includes/class-cloud-native-media-transport.php';
use Npcink_Cloud_Native_Media_Transport as Media;
function current_user_can( $cap, $id = 0 ) { return $cap !== ( $GLOBALS['denied'] ?? '' ) && ! ( 15 === $id && $cap === ( $GLOBALS['parent_denied'] ?? '' ) ); }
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
// Independent durable view allows simulation of stale request-local option caches.
$wpdb = new class {
	public $options = 'wp_options';
	public function prepare( $query, ...$names ) { return $names; }
	public function get_results( $names ) {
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
function get_post_mime_type( $id ) { return 'image/png'; }
function is_post_publicly_viewable( $post ) { return 'publish' === $post->post_status; }
function receipt( $action, $rows, $extra = array() ) {
	$result = $extra + array( 'action' => $action, 'site_id' => 'site_test', 'media_surface' => 'wordpress_native_media_v1', 'results' => $rows, 'direct_wordpress_write' => false, 'write_posture' => 'suggestion_only' );
	return response_for( $result );
}
function response_for( $result ) {
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'run_id' => 'run_media', 'status' => 'succeeded', 'result' => $result ) ) ) );
}
maca_reset_test_state();
maca_seed_settings( true );
maca_assert( is_wp_error( Media::search( 'snow' ) ) && ! $GLOBALS['maca_http_requests'], 'No implicit grant.' );
$test_file = tempnam( sys_get_temp_dir(), 'pxt' );
register_shutdown_function( static function () use ( $test_file ) { unlink( $test_file ); } );
$media_posts[7] = (object) array( 'post_status' => 'inherit', 'post_type' => 'attachment', 'post_password' => '', 'post_parent' => 0, 'post_mime_type' => 'image/png' );
$jpeg = 'placeholder';
file_put_contents( $test_file, 'fixture' );
if ( function_exists( 'imagejpeg' ) && function_exists( 'imagepng' ) ) {
	$image = imagecreatetruecolor( 128, 128 );
	imagepng( $image, $test_file );
	ob_start(); imagejpeg( $image, null, 85 ); $jpeg = ob_get_clean();
	$jpeg = preg_replace( '/\xff\xfe..CREATOR: gd-jpeg[^\xff]*/s', '', $jpeg );
}
$hash = hash( 'sha256', $jpeg );
$grant = array( 'generation' => 'g1', 'scope' => Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope(), 'items' => array( 7 => array( 'sha256' => $hash, 'source' => hash_file( 'sha256', $test_file ) ) ) );
update_option( 'npcink_cloud_native_media_scope', $grant );
if ( 'placeholder' !== $jpeg ) {
	$before = count( $maca_http_requests );
	$media_posts[9] = clone $media_posts[7];
	maca_assert( Media::fingerprint( 9 ) === array( 'source' => $grant['items'][7]['source'], 'sha256' => $hash ), 'New unassociated image yields only a local derivative fingerprint.' );
	maca_assert( is_wp_error( Media::deliver( 9, false, 'notgranted' ) ) && $before === count( $maca_http_requests ), 'Inventory cannot grant or upload.' );
	$media_posts[9]->post_password = '0';
	maca_assert( null === Media::fingerprint( 9 ), 'No password-protected fingerprint.' );
}
$row = array( 'attachment_id' => 7, 'sha256' => $hash );
$maca_http_response_queue[] = receipt( 'search', array( $row ) );
maca_assert( array( 7 ) === Media::search( 'snow' ), 'Authorized signed query.' );
$payload = json_decode( $maca_http_requests[0]['args']['body'], true );
maca_assert( 'internal' === $payload['data_classification'] && false === $payload['policy']['allow_fallback'] && 0 === $payload['retry_max'] && 'snow' === $payload['input']['query'], 'Private inline query, no fallback.' );
foreach ( array( receipt( 'search', array( $row, $row ) ), receipt( 'search', array(), array( 'site_id' => 'other' ) ), receipt( 'search', array(), array( 'direct_wordpress_write' => null ) ), receipt( 'index', array() ) ) as $bad ) {
	$maca_http_response_queue[] = $bad;
	maca_assert( is_wp_error( Media::search( 'snow' ) ), 'Invalid media receipt rejected.' );
}
$denied = 'edit_post';
$maca_http_response_queue[] = receipt( 'search', array( $row ) );
maca_assert( array() === Media::search( 'snow' ), 'Object permission rechecked.' );
$denied = '';
$media_posts[7]->post_parent = 15;
$maca_http_response_queue[] = receipt( 'search', array( $row ) );
maca_assert( array() === Media::search( 'snow' ), 'Missing parent excluded.' );
$media_posts[15] = (object) array( 'ID' => 15, 'post_type' => 'post', 'post_password' => '' );
foreach ( array( 'publish', 'draft', 'pending', 'future', 'private', 'trash', 'auto-draft', 'custom' ) as $status ) {
	$media_posts[15]->post_status = $status;
	$allowed = in_array( $status, array( 'publish', 'draft', 'pending', 'future' ), true );
	foreach ( array( '', '0', 'protected' ) as $password ) {
		$media_posts[15]->post_password = $password;
		$expected = $allowed && '' === $password ? array( 7 ) : array();
		$maca_http_response_queue[] = receipt( 'search', array( $row ) );
		maca_assert( $expected === Media::search( 'snow' ), 'Parent visibility and password: ' . $status );
		if ( ! $expected ) {
			maca_assert( null === Media::fingerprint( 7 ), 'No fingerprint for ineligible parent.' );
			$before = count( $maca_http_requests );
			maca_assert( is_wp_error( Media::deliver( 7, false, 'protected123' ) ) && $before === count( $maca_http_requests ), 'Excluded before upload: ' . $status );
		}
	}
}
$media_posts[15]->post_status = 'draft';
$media_posts[15]->post_password = '';
foreach ( array( 'read_post', 'edit_post' ) as $parent_denied ) {
	$maca_http_response_queue[] = receipt( 'search', array( $row ) );
	maca_assert( array() === Media::search( 'snow' ), 'Draft parent requires ' . $parent_denied );
}
$parent_denied = '';
$media_posts[7]->post_password = '0';
$maca_http_response_queue[] = receipt( 'search', array( $row ) );
maca_assert( array() === Media::search( 'snow' ), 'Attachment password excludes even readable drafts.' );
$media_posts[7]->post_password = '';
Media::register();
$grant['items'][8] = $grant['items'][7];
$media_posts[8] = clone $media_posts[7];
update_option( 'npcink_cloud_native_media_scope', $grant );
$before = count( $maca_http_requests );
Media::changed( 15 );
maca_assert( $before === count( $maca_http_requests ), 'Allowed draft does not withdraw.' );
foreach ( array( 'private', 'trash', 'publish' ) as $status ) {
	$media_posts[15]->post_status = $status;
	$media_posts[15]->post_password = 'publish' === $status ? '0' : '';
	$maca_http_response_queue[] = receipt( 'withdraw', array() );
	Media::changed( 15 );
	$d = json_decode( end( $maca_http_requests )['args']['body'], true )['input'];
	maca_assert( ++$before === count( $maca_http_requests ) && 'withdraw' === $d['action'] && 'g1' === $d['generation'] && array( 7 => $hash, 8 => $hash ) === $d['items'] && 6 === count( $d ), 'One bounded metadata-only withdrawal: ' . $status );
}
$media_posts[15]->post_status = 'draft';
$media_posts[15]->post_password = '';
foreach ( array( 7, 8 ) as $id ) {
	maca_assert( is_wp_error( Media::deliver( $id, false, 'restored123' ) ) && $before === count( $maca_http_requests ), 'Restoring visibility cannot undo batch withdrawal: ' . $id );
}
if ( 'placeholder' !== $jpeg ) {
	maca_assert( $grant['items'][7] === Media::fingerprint( 7 ), 'Withdrawn generation still allows local inventory.' );
}
$grant['generation'] = 'fresh';
unset( $grant['items'][8] );
update_option( 'npcink_cloud_native_media_scope', $grant );
$media_posts[7]->post_parent = 0;
if ( 'placeholder' !== $jpeg ) {
	$artifact = array( 'artifact_id' => 'art_' . str_repeat( 'a', 32 ), 'media_kind' => 'image', 'status' => 'available', 'content_type' => 'image/jpeg', 'format' => 'jpeg', 'width' => 128, 'height' => 128, 'filesize_bytes' => strlen( $jpeg ), 'checksum' => 'sha256:' . $hash, 'expires_at' => gmdate( 'c', time() + 1800 ), 'purged_at' => null );
	$upload = response_for( array( 'artifact_type' => 'media_upload_artifact', 'contract_version' => 'media_upload_result.v1', 'artifact' => $artifact ) );
	foreach ( array( 'generation', 'connection', 'durable' ) as $change ) {
		$rotate = static function () use ( $change, $grant ) {
			if ( 'connection' === $change ) {
				maca_seed_settings( true, 'https://other.example.test' );
				$grant['scope'] = Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
			} else {
				$grant['generation'] = 'rotated';
			}
			if ( 'durable' === $change ) {
				$GLOBALS['durable']['npcink_cloud_native_media_scope'] = $grant;
			} else {
				update_option( 'npcink_cloud_native_media_scope', $grant );
			}
		};
		foreach ( array( 0, 1 ) as $requests ) {
			$before = count( $maca_http_requests );
			if ( 0 === $requests ) {
				$on_file = $rotate;
			} else {
				$maca_http_response_queue[] = static function () use ( $rotate, $upload ) { $rotate(); return $upload; };
			}
			maca_assert( is_wp_error( Media::deliver( 7, false, 'race_' . $change . $requests ) ) && $before + $requests === count( $maca_http_requests ), 'Same pin rotation stops next request: ' . $change . '/' . $requests );
			unset( $durable );
			maca_seed_settings( true );
			update_option( 'npcink_cloud_native_media_scope', $grant );
		}
	}
	$before = count( $maca_http_requests );
	$maca_http_response_queue[] = static function () use ( $upload ) {
		maca_assert( true === Media::deliver( 7, true, 'withdrawmid' ), 'Withdrawal during upload succeeds.' );
		return $upload;
	};
	$maca_http_response_queue[] = receipt( 'withdraw', array() );
	maca_assert( is_wp_error( Media::deliver( 7, false, 'midflight' ) ) && $before + 2 === count( $maca_http_requests ), 'Concurrent withdrawal prevents index submission.' );
	$grant['generation'] = 'restored';
	update_option( 'npcink_cloud_native_media_scope', $grant );
	$maca_http_response_queue[] = $upload;
	$maca_http_response_queue[] = receipt( 'index', array( $row ) );
	maca_assert( true === Media::deliver( 7, false, 'operation123' ), 'Thumbnail uploaded, artifact indexed.' );
	$index = json_decode( end( $maca_http_requests )['args']['body'], true );
	maca_assert( $artifact['artifact_id'] === $index['input']['source_artifact_id'] && 'inline' === $index['execution_pattern'], 'Only the artifact reference enters execution.' );
}
$before = count( $maca_http_requests );
foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
	$entry = end( $GLOBALS['maca_actions'][ $hook ][10] );
	maca_assert( 3 === $entry['accepted_args'] && array( Media::class, 'file_meta_changed' ) === $entry['callback'], 'Native file hook: ' . $hook );
	$entry['callback']( 1, 7, '_wp_attachment_metadata' );
}
Media::check_files();
maca_assert( $before === count( $maca_http_requests ), 'Unchanged image metadata does not withdraw or reindex.' );
Media::file_meta_changed( 1, 7, '_wp_attached_file' );
$original = file_get_contents( $test_file );
file_put_contents( $test_file, 'replacement' );
$next = $grant;
$next['generation'] = 'g2';
update_option( 'npcink_cloud_native_media_scope', $next );
Media::check_files();
update_option( 'npcink_cloud_native_media_scope', $grant );
Media::file_meta_changed( 1, 7, '_wp_attachment_image_alt' );
Media::file_meta_changed( 1, 99, '_wp_attached_file' );
Media::check_files();
maca_assert( $before === count( $maca_http_requests ), 'No stale generation, ALT or ungranted file traffic.' );
Media::file_meta_changed( 1, 7, '_wp_attached_file' );
$denied = 'edit_post';
Media::check_files();
$denied = '';
maca_assert( $before === count( $maca_http_requests ), 'Lost edit permission cancels pending file check.' );
Media::file_meta_changed( 1, 7, '_wp_attached_file' );
Media::file_meta_changed( 2, 7, '_wp_attachment_metadata' );
$maca_http_response_queue[] = receipt( 'withdraw', array() );
Media::check_files();
Media::check_files();
$d = json_decode( end( $maca_http_requests )['args']['body'], true )['input'];
maca_assert( $before + 1 === count( $maca_http_requests ) && 'withdraw' === $d['action'] && array( 7 => $hash ) === $d['items'] && 6 === count( $d ), 'Replacement withdraws old digest once, without uploading new bytes.' );
$n = count( $maca_http_requests );
maca_assert( is_wp_error( Media::deliver( 7, false, 'operation456' ) ) && $n === count( $maca_http_requests ), 'Changed files not uploaded.' );
$maca_http_response_queue[] = receipt( 'withdraw', array() );
maca_assert( true === Media::deliver( 7, true, 'operation789' ), 'Withdrawal needs no source.' );
file_put_contents( $test_file, $original );
$n = count( $maca_http_requests );
maca_assert( is_wp_error( Media::deliver( 7, false, 'restored456' ) ) && $n === count( $maca_http_requests ), 'Restored bytes do not revive the replaced generation.' );
update_option( 'npcink_cloud_native_media_scope', $next );
$maca_http_response_queue[] = static function () use ( $grant ) {
	$grant['generation'] = 'latest';
	update_option( 'npcink_cloud_native_media_scope', $grant );
	return receipt( 'withdraw', array() );
};
maca_assert( true === Media::deliver( 7, true, 'explicit123' ) && 'latest' === get_option( 'npcink_cloud_native_media_scope' )['generation'], 'Explicit withdrawal cannot overwrite a concurrent host rotation.' );
update_option( 'npcink_cloud_native_media_scope', $next );
$n = count( $maca_http_requests );
maca_assert( is_wp_error( Media::deliver( 7, false, 'explicit456' ) ) && $n === count( $maca_http_requests ), 'Explicit withdrawal blocks replay of old grant.' );
$maca_wp_environment_type = 'production';
maca_assert( is_wp_error( Media::search( 'snow' ) ), 'No production access.' );
