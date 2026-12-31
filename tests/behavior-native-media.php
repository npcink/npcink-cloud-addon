<?php
declare(strict_types=1);
use Npcink_Cloud_Native_Media_Transport as Media;
require_once __DIR__ . '/fixtures/media-wordpress.php';
maca_seed_settings( true );
maca_assert( is_wp_error( Media::search( 'snow' ) ) && ! $GLOBALS['maca_http_requests'], 'No implicit grant.' );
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
$media_posts[15] = (object) array( 'ID' => 15, 'post_parent' => 0, 'post_mime_type' => '', 'post_type' => 'post', 'post_password' => '' );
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
$large = $grant;
$large['generation'] = 'large-parent';
$large['items'] = array_fill_keys( range( 100, 200 ), $grant['items'][7] );
foreach ( $large['items'] as $aid => $pin ) {
	$media_posts[ $aid ] = clone $media_posts[7];
}
update_option( 'npcink_cloud_native_media_scope', $large );
Media::removed( 15 );
maca_assert( count( $maca_http_requests ) === $before && array( 'npcink_cloud_native_media_withdraw_failed', array( 15 ) ) === end( $fired ), 'A large parent change fences the generation and asks for host reconciliation, not an oversized withdrawal.' );
maca_assert( is_wp_error( Media::deliver( 100, false, 'fenced123' ) ) && count( $maca_http_requests ) === $before, 'No delivery after an oversized parent withdrawal.' );
maca_assert( Media::needs_rotation( $large['scope'], 'large-parent' ) && ! Media::needs_rotation( $large['scope'], 'fresh' ), 'Host can detect the blocked generation without erasing its fence.' );
$grant['generation'] = 'fresh';
unset( $grant['items'][8] );
update_option( 'npcink_cloud_native_media_scope', $grant );
$media_posts[7]->post_parent = 0;
if ( 'placeholder' !== $jpeg ) {
	$artifact = array( 'artifact_id' => 'art_' . str_repeat( 'a', 32 ), 'media_kind' => 'image', 'status' => 'available', 'content_type' => 'image/jpeg', 'format' => 'jpeg', 'width' => 128, 'height' => 128, 'filesize_bytes' => strlen( $jpeg ), 'checksum' => 'sha256:' . $hash, 'expires_at' => gmdate( 'c', time() + 1800 ), 'purged_at' => null );
	$upload = response_for( array( 'artifact_type' => 'media_upload_artifact', 'contract_version' => 'media_upload_result.v1', 'artifact' => $artifact ) );
	$media_posts[7]->post_parent = 15;
	$media_posts[15]->post_password = '';
	$maca_wp_environment_type = 'production';
	maca_seed_settings( true, 'https://1.1.1.1' );
	$media_posts[15]->post_status = 'publish';
	update_option( 'npcink_cloud_native_media_scope', array( 'production_scope' => Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() ) );
	$status_for = static function ( $digest, $indexed = false, $site = 'site_test', $environment = 'production' ) {
		return response_for( array( 'contract_version' => 'site_knowledge_status.v1', 'media_delivery' => array(
			'site_id' => $site, 'generation' => str_repeat( 'b', 32 ), 'environment' => $environment, 'enabled' => true, 'native_search' => false,
			'items' => array( array( 'attachment_id' => 7, 'sha256' => $digest, 'indexed' => $indexed ) ),
		) ) );
	};
	$check_change = static function ( $queue, $success, $name ) {
		$before = count( $GLOBALS['maca_http_requests'] );
		$GLOBALS['maca_http_response_queue'] = $queue;
		$result = Media::deliver_change( 7 );
		maca_assert( $success === ( true === $result ) && $before + count( $queue ) === count( $GLOBALS['maca_http_requests'] ) && ! $GLOBALS['maca_http_response_queue'], $name );
	};
	$check_change( array( $status_for( null, false, 'other' ) ), false, 'Foreign generation cannot authorize upload.' );
	$media_posts[7]->post_parent = 0;
	$connection = Npcink_Cloud_Addon_Settings::get_settings();
	$cache_key = 'npcink_cloud_site_knowledge_status_' . md5( implode( '|', array( $connection['base_url'], $connection['site_id'], $connection['key_id'] ) ) );
	set_transient( $cache_key, array( 'media_search' => true ) );
	$reference_failure = true;
	$guest_hidden = false;
	$maca_http_response_queue[] = receipt( 'search', array( $row ) );
	maca_assert( is_wp_error( Media::search( 'snow' ) ) && ! $maca_http_response_queue, 'Reference read failure is not an empty search.' );
	$check_change( array( $status_for( $hash, true ) ), false, 'Failed reference read is neither absence nor withdrawal.' );
	$reference_failure = false;
	$guest_hidden = true;
	$check_change( array( $status_for( null ) ), false, 'Missing anonymous proof never uploads or deletes.' );
	$guest_hidden = false;
	$check_change( array( $status_for( null ), $upload, receipt( 'index', array( $row ) ) ), true, 'Unattached, unused media with REST post=null: one upload and one signed index.' );
	$check_change( array( $status_for( $hash, true ) ), true, 'Confirmed pixels need only status.' );
	$check_change( array( $status_for( $hash ) ), false, 'Uncertain pixels never trigger another upload.' );
	$maca_http_response_queue[] = receipt( 'search', array( $row ) );
	maca_assert( array( 7 ) === Media::search( 'snow' ), 'Unused managed pixels are searchable with a matching digest.' );
	$before = count( $maca_http_requests );
	foreach ( array( 'http://wordpress.example.test', 'https://elsewhere.example.test' ) as $guest_origin ) {
		maca_assert( is_wp_error( Media::search( 'snow' ) ) && $before === count( $maca_http_requests ), 'Invalid guest origin blocks paid dispatch.' );
	}
	unset( $guest_origin );
	$guest_failure = true;
	$maca_http_response_queue[] = receipt( 'search', array( $row ) );
	maca_assert( is_wp_error( Media::search( 'snow' ) ), 'Guest failure is not an empty match.' );
	$failed = false;
	maca_assert( array() === Media::managed_list_ids( array( 7 ), $failed ) && $failed, 'Anonymous reload failure is reported.' );
	$guest_failure = false;
	foreach ( array( '{}', '[{"id":7}]', '[{"id":7,"post":false,"status":"inherit","source_url":"https://wordpress.example.test/photo.png"}]' ) as $guest_body ) {
		$maca_http_response_queue[] = receipt( 'search', array( $row ) );
		maca_assert( is_wp_error( Media::search( 'snow' ) ) && array() === Media::managed_list_ids( array( 7 ), $failed ) && $failed, 'Malformed guest reply fails search and reload.' );
	}
	unset( $guest_body );
	$guest_hidden = true;
	$maca_http_response_queue[] = receipt( 'search', array( $row ) );
	maca_assert( array() === Media::search( 'snow' ), 'A successful empty guest response hides the candidate.' );
	maca_assert( array() === Media::managed_list_ids( array( 7 ), $failed ) && ! $failed, 'Valid empty reload is not a failure.' );
	$guest_hidden = false;
	$media_posts[17] = clone $media_posts[7];
	$media_posts[17]->ID = 17;
	$guest_ids = array( 7, 17 );
	$copy = array( 'attachment_id' => 17, 'sha256' => $hash );
	$maca_http_response_queue[] = receipt( 'search', array( $copy, $row ) );
	maca_assert( array( 17 ) === Media::search( 'snow' ), 'Keep first eligible identical pixels in Cloud order.' );
	maca_assert( array( 17 ) === Media::managed_list_ids( array( 17, 7 ) ), 'Reload deduplicates in requested order.' );
	$media_posts[17]->post_password = 'protected';
	$maca_http_response_queue[] = receipt( 'search', array( $copy, $row ) );
	maca_assert( array( 7 ) === Media::search( 'snow' ), 'An ineligible duplicate cannot hide the eligible result.' );
	maca_assert( array( 7 ) === Media::managed_list_ids( $guest_ids ), 'Reload rechecks current eligibility without Cloud.' );
	unset( $guest_ids, $media_posts[17] );
	$media_posts[15]->post_status = 'private';
	$media_posts[7]->post_parent = 15;
	$media_posts[15]->post_content = '<img class="wp-image-70">';
	$check_change( array( $status_for( $hash, true ) ), true, 'A private parent alone and an ID prefix do not prove insertion.' );
	foreach ( array( '<img src="https://wordpress.example.test/photo-300x200.png">', '<!-- wp:gallery {"ids":[17,7]} /-->', '[gallery ids="7,17"]', '<img class="alignleft wp-image-7">' ) as $markup ) {
		$media_posts[15]->post_content = $markup;
		maca_assert( false === Media::managed_eligibility( 7 ), 'Restricted-only insertion: ' . $markup );
	}
	$maca_http_response_queue[] = receipt( 'search', array( $row ) );
	maca_assert( array() === Media::search( 'snow' ), 'Private-only images are filtered before display.' );
	$check_change( array( $status_for( $hash, true ), receipt( 'withdraw', array() ) ), true, 'Previously unused is not proof of public use.' );
	$media_posts[15]->post_status = 'publish';
	$check_change( array( $status_for( null ), static function () use ( $upload ) { $GLOBALS['media_posts'][15]->post_status = 'private'; return $upload; } ), false, 'Restricted-only insertion after upload stops the index request.' );
	$media_posts[16] = (object) array( 'ID' => 16, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'protected', 'featured' => true );
	maca_assert( false === Media::managed_eligibility( 7 ), 'Password page and private article cannot grant exposure.' );
	$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$before_save = count( $maca_http_requests );
	$media_posts[16]->post_content = '<!-- wp:image {"id":7} /-->';
	$media_posts[16]->post_status = 'private';
	$bridge::handle_saved_post( 16, $media_posts[16] );
	maca_assert( array( 7 ) === get_option( $bridge::BUFFER_OPTION )['post_ids'] && $before_save === count( $maca_http_requests ), 'A non-parent save queues the image ID only, without sending anything.' );
	unset( $media_posts[16]->post_content );
	$media_posts[16]->post_status = 'publish';
	$media_posts[16]->post_password = '';
	$check_change( array( $status_for( null ), $upload, receipt( 'index', array( $row ) ) ), true, 'Public page wins over private parent.' );
	maca_assert( array( 7 ) === Media::managed_list_ids( array( 7 ) ), 'Public use survives private parent on list reload.' );
	$media_posts[16]->post_status = 'draft';
	$check_change( array( $status_for( $hash, true ) ), true, 'Previously public pixels retained without uploading.' );
	$maca_http_response_queue[] = receipt( 'search', array( $row ) );
	maca_assert( array( 7 ) === Media::search( 'snow' ), 'Historical public pixels are still searchable.' );
	$original = file_get_contents( $test_file );
	imagefill( $image, 0, 0, 0xffffff );
	imagepng( $image, $test_file );
	maca_assert( false === Media::managed_eligibility( 7 ), 'A replacement does not inherit historical eligibility.' );
	file_put_contents( $test_file, $original );
	$before_withdrawal = get_option( $bridge::MAINTENANCE_OPTION );
	$pending = $before_withdrawal;
	$pending['_lifecycle']['scopes'][ $bridge::lifecycle_scope() ]['sources']['media:7'] = array( 'state' => 'pending' );
	update_option( $bridge::MAINTENANCE_OPTION, $pending );
	$check_change( array( $status_for( $hash, true ) ), false, 'A pending withdrawal owns the item even with proof. No duplicate request.' );
	update_option( $bridge::MAINTENANCE_OPTION, $before_withdrawal );
	$check_change( array( $status_for( null ) ), true, 'History cannot restore withdrawn pixels.' );
	maca_assert( false === Media::managed_eligibility( 7 ), 'No stale proof after confirmed absence.' );
	unset( $media_posts[16] );
	$media_posts[15]->post_status = 'publish';
	$dev = $status_for( null, false, 'site_test', 'development' );
	$check_change( array( $dev ), false, 'Production rejects a development generation.' );
	$maca_wp_environment_type = 'development';
	maca_assert( ! Media::managed(), 'Development never inherits production scope.' );
	$managed = array( 'development_scope' => Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() );
	update_option( 'npcink_cloud_native_media_scope', $managed + $grant );
	maca_assert( ! Media::managed() && ! Media::available(), 'Mixed host and managed grants cannot deliver.' );
	update_option( 'npcink_cloud_native_media_scope', $managed );
	$check_change( array( $status_for( null ) ), false, 'Development rejects a production generation.' );
	$check_change( array( $dev, $upload, receipt( 'index', array( $row ) ) ), true, 'Development uses the managed thumbnail and index path.' );
	$media_posts[7]->post_status = 'trash';
	$check_change( array( $status_for( $hash, true, 'site_test', 'development' ), receipt( 'withdraw', array() ) ), true, 'Development withdraws trashed attachments without uploading.' );
	$media_posts[7]->post_status = 'inherit';
	unset( $media_posts[15]->post_content );
	unset( $maca_wp_environment_type );
	maca_seed_settings( true );
	update_option( 'npcink_cloud_native_media_scope', $grant );
	$before = count( $maca_http_requests );
	foreach ( array( 'draft', 'pending', 'future' ) as $state ) {
		$media_posts[15]->post_status = $state;
		maca_assert( is_wp_error( Media::deliver( 7, false, 'parentstatus' ) ) && $before === count( $maca_http_requests ), 'Editor preview cannot authorize automatic uploads: ' . $state );
	}
	$media_posts[15]->post_status = 'publish';
	$hide = static function () {
		$GLOBALS['db_posts'][15] = clone $GLOBALS['media_posts'][15];
		$GLOBALS['db_posts'][15]->post_status = 'private';
	};
	$hide();
	maca_assert( is_wp_error( Media::deliver( 7, false, 'ownerchanged' ) ) && $before === count( $maca_http_requests ), 'Stale parent cannot authorize upload.' );
	unset( $db_posts );
	$maca_http_response_queue[] = static function () use ( $hide, $upload ) { $hide(); return $upload; };
	maca_assert( is_wp_error( Media::deliver( 7, false, 'ownermidflight' ) ) && $before + 1 === count( $maca_http_requests ), 'Parent changed during upload prevents indexing.' );
	unset( $db_posts );
	$media_posts[7]->post_parent = 0;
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
	maca_assert( ! isset( $index['input']['operation_source'] ), 'Ordinary uploads never request monthly history.' );
	$before = count( $maca_http_requests );
	$GLOBALS['denied'] = 'manage_options';
	maca_assert( is_wp_error( Media::deliver( 7, false, 'continue1', true ) ) && $before === count( $maca_http_requests ), 'Only administrators can continue history.' );
	unset( $GLOBALS['denied'] );
	$maca_http_response_queue[] = $upload;
	$maca_http_response_queue[] = receipt( 'index', array( $row ) );
	maca_assert( true === Media::deliver( 7, false, 'continue2', true ) && 'admin_continue' === json_decode( end( $maca_http_requests )['args']['body'], true )['input']['operation_source'], 'Explicit host continuation keeps thumbnail grant checks.' );
}
if ( 'placeholder' !== $jpeg ) {
	$prior_file = $test_file;
	$folder = sys_get_temp_dir() . '/npcink-size-' . bin2hex( random_bytes( 6 ) );
	mkdir( $folder, 0700 );
	$test_file = $folder . '/shot.png';
	$sub = $folder . '/shot-768x384.png';
	register_shutdown_function( static function () use ( $folder ) {
		foreach ( glob( $folder . '/*' ) as $file ) { unlink( $file ); }
		rmdir( $folder );
	} );
	$full = imagecreatetruecolor( 1600, 800 );
	imagepng( $full, $test_file );
	touch( $test_file, time() - 5 );
	$size_image = imagecreatetruecolor( 768, 384 );
	imagefill( $size_image, 0, 0, 0xffffff );
	imagepng( $size_image, $sub );
	$media_posts[71] = clone $media_posts[7];
	$media_posts[71]->ID = 71;
	$original_pin = Media::fingerprint( 71 );
	$meta = array( 'width' => 1600, 'height' => 800, 'file' => 'shot.png', 'filesize' => filesize( $test_file ), 'sizes' => array(
		'medium_large' => array( 'file' => basename( $sub ), 'width' => 768, 'height' => 384, 'mime-type' => 'image/png', 'filesize' => filesize( $sub ) ),
	) );
	$thumbnail_meta[71] = $meta;
	$small_pin = Media::fingerprint( 71 );
	maca_assert( $original_pin && $small_pin && $original_pin['sha256'] !== $small_pin['sha256'], 'Prefer the available full-frame size; no GD decode of the black master.' );
	$approved = $grant;
	$approved['items'][71] = $original_pin;
	update_option( 'npcink_cloud_native_media_scope', $approved );
	maca_assert( $original_pin === Media::fingerprint( 71 ), 'Existing original pin remains valid after WordPress generates a size.' );
	$approved['items'][71] = $small_pin;
	update_option( 'npcink_cloud_native_media_scope', $approved );
	$before_lost = count( $maca_http_requests );
	rename( $sub, $sub . '.held' );
	Media::file_meta_changed( 1, 71, '_wp_attachment_metadata' );
	Media::check_files();
	maca_assert( null === Media::fingerprint( 71 ) && count( $maca_http_requests ) === $before_lost, 'A missing approved size cannot trigger original fallback or revoke a readable master.' );
	rename( $sub . '.held', $sub );
	$fail_thumbnail_once = true;
	maca_assert( null === Media::fingerprint( 71 ) && ! $fail_thumbnail_once, 'A single failed SQL check aborts this inventory without reselecting.' );
	maca_assert( Media::fingerprint( 71 ) === $small_pin, 'Clean observation restores the same approved size.' );
	$right_file = $test_file;
	$test_file = $folder . '/other.png';
	imagepng( $size_image, $test_file );
	Media::file_meta_changed( 1, 71, '_wp_attached_file' );
	Media::check_files();
	maca_assert( null === Media::fingerprint( 71 ) && count( $maca_http_requests ) === $before_lost, 'A stale cached master path cannot withdraw or replace a durable pin.' );
	$test_file = $right_file;
	$black = file_get_contents( $test_file );
	imagefill( $full, 0, 0, 0xff0000 );
	imagepng( $full, $test_file );
	clearstatcache();
	$thumbnail_meta[71]['filesize'] = filesize( $test_file );
	touch( $sub, filemtime( $test_file ) );
	$red_pin = Media::fingerprint( 71 );
	maca_assert( $red_pin && $red_pin['source'] === hash_file( 'sha256', $test_file ) && $red_pin['sha256'] !== $small_pin['sha256'], 'A same-second primary replacement cannot inherit a stale approved derivative.' );
	file_put_contents( $test_file, $black );
	touch( $test_file, time() - 5 );
	$thumbnail_meta[71] = $meta;
	update_option( 'npcink_cloud_native_media_scope', $grant );
	$scaled = $folder . '/shot-scaled.png';
	rename( $test_file, $scaled );
	$test_file = $scaled;
	$thumbnail_meta[71]['file'] = 'shot-scaled.png';
	$thumbnail_meta[71]['original_image'] = 'other.png';
	maca_assert( $original_pin === Media::fingerprint( 71 ), 'An unrelated original name cannot authorize the unsuffixed size.' );
	$thumbnail_meta[71]['original_image'] = 'shot.png';
	maca_assert( $small_pin === Media::fingerprint( 71 ), 'Core -scaled master accepts the original stem when metadata agrees.' );
	$test_file = $folder . '/shot.png';
	rename( $scaled, $test_file );
	update_option( 'npcink_cloud_native_media_scope', $grant );
	foreach ( array( 'file' => '../shot-768x384.png', 'width' => 360, 'height' => 768, 'mime-type' => 'image/jpeg', 'filesize' => 10 ) as $field => $bad ) {
		$thumbnail_meta[71] = $meta;
		$thumbnail_meta[71]['sizes']['medium_large'][ $field ] = $bad;
		maca_assert( $original_pin === Media::fingerprint( 71 ), 'Unusable derivative falls back safely: ' . $field );
	}
	$thumbnail_meta[71] = $meta;
	$copy = $folder . '/foreign.png';
	rename( $sub, $copy );
	symlink( $copy, $sub );
	maca_assert( $original_pin === Media::fingerprint( 71 ), 'A symlink cannot be a sibling thumbnail.' );
	unlink( $sub );
	rename( $copy, $sub );
	$stored_thumbnail = array();
	maca_assert( null === Media::fingerprint( 71 ), 'A stale metadata cache cannot authorize either source.' );
	unset( $stored_thumbnail );
	unset( $thumbnail_meta[71] );
	$handle = fopen( $test_file, 'ab' );
	ftruncate( $handle, 8388608 );
	fclose( $handle );
	maca_assert( null !== Media::fingerprint( 71 ), 'Exactly 8 MiB remains an allowed direct input.' );
	$handle = fopen( $test_file, 'ab' );
	ftruncate( $handle, 8388609 );
	fclose( $handle );
	maca_assert( null === Media::fingerprint( 71 ), 'One byte above the original-file limit needs a safe size.' );
	$thumbnail_meta[71] = $meta;
	$handle = fopen( $test_file, 'ab' );
	ftruncate( $handle, 12 * 1024 * 1024 );
	fclose( $handle );
	clearstatcache();
	$thumbnail_meta[71]['filesize'] = filesize( $test_file );
	touch( $sub, filemtime( $test_file ) - 2 );
	maca_assert( null === Media::fingerprint( 71 ), 'No stale thumbnail or direct fallback above 8 MiB.' );
	touch( $sub, filemtime( $test_file ) );
	maca_assert( null === Media::fingerprint( 71 ), 'Ambiguous same-second sizes cannot admit oversized originals.' );
	touch( $sub, filemtime( $test_file ) + 1 );
	$large_pin = Media::fingerprint( 71 );
	maca_assert( $large_pin && $large_pin['sha256'] === $small_pin['sha256'] && $large_pin['source'] !== $small_pin['source'], '12 MiB master uses the same bounded JPEG with a new source version.' );
	$approved['items'][71] = $large_pin;
	update_option( 'npcink_cloud_native_media_scope', $approved );
	$denied = 'edit_post';
	maca_assert( null === Media::fingerprint( 71 ), 'Derived pin still requires edit permission.' );
	$denied = '';
	$start = count( $maca_http_requests );
	chmod( $test_file, 0640 );
	Media::file_meta_changed( 1, 71, '_wp_attachment_metadata' );
	Media::check_files();
	maca_assert( $start === count( $maca_http_requests ) && $large_pin === Media::fingerprint( 71 ), 'Permission changes alone do not replace a large master.' );
	$old_time = filemtime( $test_file );
	touch( $test_file, $old_time - 2 );
	Media::file_meta_changed( 1, 71, '_wp_attachment_metadata' );
	Media::check_files();
	maca_assert( $start === count( $maca_http_requests ) && null === Media::fingerprint( 71 ), 'Large-file stat drift holds delivery without automatic withdrawal or a new pin.' );
	touch( $test_file, $old_time );
	$stored_thumbnail = array();
	Media::file_meta_changed( 1, 71, '_wp_attachment_metadata' );
	Media::check_files();
	maca_assert( $start === count( $maca_http_requests ), 'A failed metadata check cannot revoke an older image.' );
	unset( $stored_thumbnail );
	$thumb_artifact = $artifact;
	ob_start(); imagejpeg( $size_image, null, 85 ); $thumb_bytes = ob_get_clean();
	$thumb_bytes = preg_replace( '/\xff\xfe..CREATOR: gd-jpeg[^\xff]*/s', '', $thumb_bytes );
	$thumb_artifact['filesize_bytes'] = strlen( $thumb_bytes );
	$thumb_artifact['width'] = 768;
	$thumb_artifact['height'] = 384;
	$thumb_artifact['checksum'] = 'sha256:' . $large_pin['sha256'];
	$thumb_response = response_for( array( 'artifact_type' => 'media_upload_artifact', 'contract_version' => 'media_upload_result.v1', 'artifact' => $thumb_artifact ) );
	$maca_http_response_queue[] = $thumb_response;
	$maca_http_response_queue[] = receipt( 'index', array( array( 'attachment_id' => 71, 'sha256' => $large_pin['sha256'] ) ) );
	maca_assert( true === Media::deliver( 71, false, 'size_reuse' ) && count( $maca_http_requests ) === $start + 2, 'Oversized master: bounded derivative upload and signed index.' );
	$maca_http_response_queue[] = static function () use ( $sub, $thumb_response ) { unlink( $sub ); return $thumb_response; };
	maca_assert( is_wp_error( Media::deliver( 71, false, 'size_race' ) ) && count( $maca_http_requests ) === $start + 3, 'Lost derivative after upload prevents execution.' );
	maca_assert( null === Media::fingerprint( 71 ), 'Missing derivative does not decode the oversized attachment.' );
	update_option( 'npcink_cloud_native_media_scope', $grant );
	// Use a valid oversized pixel header without allocating a large raster in CI.
	$png = file_get_contents( $test_file, false, null, 0, 64 );
	$png = substr_replace( $png, pack( 'NN', 6000, 4000 ), 16, 8 );
	file_put_contents( $test_file, $png );
	unset( $thumbnail_meta[71] );
	maca_assert( null === Media::fingerprint( 71 ), 'No direct decoding for a 24 MP source.' );
	$test_file = $prior_file;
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
// Simulate a fresh PHP request by dropping only the request-local deny set.
$reset_request = Closure::bind( static function () { Media::$withdrawn = array(); }, null, Media::class );
$fail_fence = true;
$manifest = 'npcink_cloud_native_media_scope';
$grant['generation'] = 'insert_failed';
update_option( $manifest, $grant );
$media_posts[7]->post_status = 'trash';
$n = count( $maca_http_requests );
$maca_http_response_queue[] = receipt( 'withdraw', array() );
Media::changed( 7 );
$media_posts[7]->post_status = 'inherit';
maca_assert( $n + 1 === count( $maca_http_requests ) && ! $maca_http_response_queue && array( 'npcink_cloud_native_media_withdraw_failed', array( 7 ) ) === end( $fired ), 'Failed fence reports failure despite successful automatic remote withdrawal.' );
$blocked = get_option( $manifest );
maca_assert( $blocked === $grant + array( 'upload_blocked_generation' => 'insert_failed' ) && in_array( array( $manifest, 'options' ), $evicted, true ), 'Fallback preserves host inventory and invalidates option cache.' );
$n = count( $maca_http_requests );
foreach ( array( 'current', 'fresh' ) as $request ) {
	if ( 'fresh' === $request ) {
		$reset_request();
	}
	maca_assert( is_wp_error( Media::deliver( 7, false, 'afterfailure' ) ) && $n === count( $maca_http_requests ), 'No replay after failed insert: ' . $request );
}
if ( 'placeholder' !== $jpeg ) {
	maca_assert( $grant['items'][7] === Media::fingerprint( 7 ), 'CAS preserves host fingerprint.' );
	$blocked['generation'] = 'renewed';
	update_option( $manifest, $blocked );
	$maca_http_response_queue[] = $upload;
	$maca_http_response_queue[] = receipt( 'index', array( $row ) );
	maca_assert( true === Media::deliver( 7, false, 'renewed123' ), 'New generation works even if host carries the old block field.' );
}
$grant['generation'] = 'read_only';
update_option( $manifest, $grant );
$read_only = true;
$maca_http_response_queue[] = static function () {
	$n = count( $GLOBALS['maca_http_requests'] );
	maca_assert( is_wp_error( Media::deliver( 7, false, 'reentrant' ) ) && $n === count( $GLOBALS['maca_http_requests'] ), 'Read-only storage: reentrant delivery blocked before remote receipt.' );
	return receipt( 'withdraw', array() );
};
maca_assert( is_wp_error( Media::deliver( 7, true, 'readonly123' ) ) && $grant === get_option( $manifest ) && ! $maca_http_response_queue, 'Read-only storage: successful remote removal cannot mask local failure.' );
$n = count( $maca_http_requests );
maca_assert( is_wp_error( Media::deliver( 7, false, 'readonly456' ) ) && $n === count( $maca_http_requests ), 'Read-only storage: request-local deny survives withdrawal.' );
unset( $read_only );
$concurrent = $grant;
$concurrent['generation'] = 'READ_ONLY';
maca_assert( is_wp_error( Media::deliver( 7, true, 'rotate123' ) ) && $concurrent === get_option( $manifest ) && $n === count( $maca_http_requests ), 'Concurrent case-only generation change survives failed insert and CAS.' );
unset( $concurrent, $fail_fence );
$maca_wp_environment_type = 'production';
maca_assert( is_wp_error( Media::search( 'snow' ) ), 'No production access.' );
