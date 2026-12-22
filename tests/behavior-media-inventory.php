<?php
declare(strict_types=1);
function wp_convert_hr_to_bytes( $value ) { return $GLOBALS['memory_budget'] ?? 268435456; }
use Npcink_Cloud_Media_Inventory as Inventory;
use Npcink_Cloud_Site_Knowledge_Change_Bridge as Bridge;
define( 'WP_CLI', true );
define( 'NPCINK_TOOLBOX_NATIVE_MEDIA_PILOT', true );
require_once __DIR__ . '/helpers.php';
maca_load_addon_classes();
require_once MACA_TEST_ROOT . '/includes/class-cloud-site-knowledge-change-bridge.php';
require_once MACA_TEST_ROOT . '/includes/class-cloud-native-media-transport.php';
require_once MACA_TEST_ROOT . '/includes/class-cloud-media-inventory.php';
function current_user_can( $cap, $id = 0 ) { return $cap !== ( $GLOBALS['deny'] ?? '' ); }
function get_post( $id ) {
	if ( 8 === $id && isset( $GLOBALS['flip_parent'] ) ) {
		$GLOBALS['images'][9]->post_status = $GLOBALS['flip_parent'];
	}
	return $GLOBALS['images'][ $id ] ?? null;
}
function get_attached_file( $id, $raw ) { return $GLOBALS['files'][ $id ] ?? ''; }
function wp_get_upload_dir() { return array( 'basedir' => realpath( sys_get_temp_dir() ) . ( $GLOBALS['upload_suffix'] ?? '' ) ); }
function wp_is_stream( $file ) { return str_contains( $file, '://' ); }
function maybe_serialize( $value ) { return is_array( $value ) ? serialize( $value ) : $value; }
function wp_get_attachment_metadata( $id, $raw ) { return $GLOBALS['thumbnail_meta'][ $id ] ?? false; }
function get_post_mime_type( $id ) { return 'image/png'; }
function is_post_publicly_viewable( $post ) { return 'publish' === $post->post_status; }
maca_reset_test_state();
maca_seed_settings( true );
$wpdb = new class {
	public string $postmeta = 'postmeta';
	public array $paths = array();
	public bool $fail_meta = false;
	public string $options = 'options';
	public array $stored = array();
	public array $uncached = array();
	public function prepare( $sql, ...$args ) {
		if ( str_contains( $sql, 'SELECT meta_key, meta_value' ) ) { return array( 'attachment' => $args[0] ); }
		if ( str_contains( $sql, 'FROM postmeta' ) ) { return array( 'meta' => $args[0] ); }
		if ( str_contains( $sql, 'ORDER BY ID DESC' ) ) { return vsprintf( $sql, $args ); }
		return is_array( $args[0] ) ? $args[0] : $args;
	}
	public function get_results( $ids ) {
		$rows = array();
		if ( isset( $ids['attachment'] ) ) {
			$id = $ids['attachment'];
			if ( isset( $GLOBALS['thumbnail_meta'][ $id ] ) ) {
				$rows[] = (object) array( 'meta_key' => '_wp_attachment_metadata', 'meta_value' => serialize( $GLOBALS['thumbnail_meta'][ $id ] ) );
			}
			foreach ( $this->paths[ $id ] ?? array( $GLOBALS['files'][ $id ] ) as $path ) {
				$rows[] = (object) array( 'meta_key' => '_wp_attached_file', 'meta_value' => $path );
			}
			return $rows;
		}
		if ( isset( $ids['meta'] ) ) {
			if ( $this->fail_meta ) { $this->last_error = 'offline'; return array(); }
			foreach ( $ids['meta'] as $id ) {
				foreach ( $this->paths[ $id ] ?? array( $GLOBALS['files'][ $id ] ) as $path ) {
					$rows[] = (object) array( 'post_id' => $id, 'meta_value' => $path );
				}
			}
			return $rows;
		}
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) ) {
				$rows[] = (object) array( 'option_name' => $id, 'option_value' => $this->stored[ $id ] ?? serialize( get_option( $id ) ) );
				continue;
			}
			$post = $this->uncached[ $id ] ?? get_post( $id );
			if ( $post ) { $rows[] = (object) ( array( 'ID' => $id ) + (array) $post ); }
		}
		return $rows;
	}
	public string $posts = 'posts';
	public string $last_error = '';
	public array $ids = array();
	public bool $fail_history = false;
	public function get_col( $sql ) {
		$ids = $this->ids;
		if ( preg_match( '/ID < ([0-9]+)/', $sql, $before ) ) {
			if ( $this->fail_history ) { $this->last_error = 'offline'; return array(); }
			$ids = array_filter( $ids, static fn( $id ) => (int) $id < (int) $before[1] );
		}
		if ( ! preg_match( '/ORDER BY ID DESC LIMIT ([0-9]+)/', $sql, $limit ) ) { throw new RuntimeException( 'Unbounded discovery query.' ); }
		return array_slice( $ids, 0, (int) $limit[1] );
	}
};
$key = 'npcink_cloud_native_media_scope';
$grant = array( 'scope' => Bridge::lifecycle_scope(), 'generation' => str_repeat( 'a', 32 ), 'items' => array() );
$images[7] = (object) array( 'post_type' => 'attachment', 'post_parent' => 9, 'post_status' => 'inherit', 'post_password' => '', 'post_mime_type' => 'image/png' );
$images[9] = (object) array( 'ID' => 9, 'post_type' => 'post', 'post_parent' => 0, 'post_mime_type' => '', 'post_status' => 'publish', 'post_password' => '' );
maca_assert( Inventory::eligible( 7 ) && is_wp_error( Inventory::snapshot() ), 'Local eligibility never grants delivery.' );
foreach ( array( 'draft', 'pending', 'future', 'private', 'trash' ) as $status ) {
	$images[9]->post_status = $status;
	maca_assert( ! Inventory::eligible( 7 ), 'Automatic inventory excludes ' . $status );
}
$images[9]->post_status = 'publish';
$images[9]->post_password = '0';
maca_assert( ! Inventory::eligible( 7 ), 'A zero password is still protected.' );
$images[7]->post_parent = 0;
maca_assert( Inventory::eligible( 7 ), 'Unattached is eligible only within the independent grant.' );
update_option( $key, $grant );
if ( ! function_exists( 'imagepng' ) || ! function_exists( 'imagejpeg' ) ) {
	maca_assert( is_wp_error( Inventory::snapshot() ), 'Missing decoder cannot produce a replacement manifest.' );
	exit;
}
$file = tempnam( sys_get_temp_dir(), 'media-inv-' );
register_shutdown_function( static function () use ( $file ) { unlink( $file ); } );
$image = imagecreatetruecolor( 16, 16 );
imagepng( $image, $file );
$files[7] = $file;
$wpdb->ids = array( '7' );
$initial = Inventory::snapshot();
maca_assert( false === $initial['renew_fence'], 'No renewal requested for an unfenced scope.' );
$fence = 'npcink_cloud_native_media_revoked_' . hash( 'sha256', $grant['scope'] . '|' . $grant['generation'] );
update_option( $fence, '1' );
maca_assert( true === Inventory::snapshot()['renew_fence'] && '1' === get_option( $fence ), 'A durable fence is signalled, never cleared by inventory.' );
delete_option( $fence );
update_option( $key, $grant + array( 'upload_blocked_generation' => $grant['generation'] ) );
maca_assert( true === Inventory::snapshot()['renew_fence'], 'The fallback grant fence also requires reconciliation.' );
update_option( $key, $grant );
$pins = (array) $initial['items'];
maca_assert( isset( $pins[7] ) && get_option( $key ) === $grant, 'Upload discovered without adopting or transmitting it.' );
$grant['items'] = $pins;
update_option( $key, $grant );
$wpdb->ids = array();
maca_assert( $pins === (array) Inventory::snapshot()['items'], 'Existing grant outside discovery page is retained.' );
imagefill( $image, 0, 0, 0xffffff );
$replacement = tempnam( sys_get_temp_dir(), 'media-new-' );
register_shutdown_function( static function () use ( $replacement ) { unlink( $replacement ); } );
imagepng( $image, $replacement );
$wpdb->paths[7] = array( basename( $replacement ) );
maca_assert( is_wp_error( Inventory::snapshot() ), 'Stale path A cannot pin the old image after SQL switches to B.' );
$files[7] = $replacement;
$fresh = Inventory::snapshot();
maca_assert( $fresh['items']->{'7'}['source'] === hash_file( 'sha256', $replacement ) && ! str_contains( json_encode( $fresh ), $replacement ), 'Current relative binding returns B without leaking a path.' );
// As in get_attached_file(), a filtered upload base is concatenated verbatim.
$upload_suffix = '/';
$files[7] = wp_get_upload_dir()['basedir'] . '/' . basename( $replacement );
maca_assert( serialize( $fresh ) === serialize( Inventory::snapshot() ), 'A trailing slash on the filtered upload base does not change file identity.' );
unset( $upload_suffix );
$files[7] = $replacement;
foreach ( array( array(), array( $replacement, $replacement ) ) as $bad ) {
	$wpdb->paths[7] = $bad;
	maca_assert( is_wp_error( Inventory::snapshot() ), 'A missing or ambiguous binding cannot authorize a replacement.' );
}
$wpdb->paths = array();
$wpdb->fail_meta = true;
maca_assert( is_wp_error( Inventory::snapshot() ), 'Metadata SQL errors cannot shrink the grant.' );
$wpdb->fail_meta = false;
$wpdb->last_error = '';
$files[7] = $file;
$images[7]->post_parent = 9;
$images[8] = clone $images[7];
$files[8] = $file;
$images[9]->post_password = '';
$wpdb->ids = array( '8' );
foreach ( array( 'publish' => 'private', 'private' => 'publish' ) as $from => $flip_parent ) {
	$images[9]->post_status = $from;
	maca_assert( is_wp_error( Inventory::snapshot() ), 'Reject mixed shared parent visibility from ' . $from );
}
unset( $flip_parent, $images[8], $files[8] );
$images[7]->post_parent = 0;
$images[9]->post_password = '0';
$wpdb->ids = array();
maca_assert( ! $GLOBALS['maca_http_requests'] && get_option( $key ) === $grant, 'Failed observations never transmit or change authorization.' );
imagepng( $image, $file );
maca_assert( $pins[7]['sha256'] !== Inventory::snapshot()['items']->{'7'}['sha256'], 'Different pixels require a new digest.' );
$deny = 'read_post';
maca_assert( is_wp_error( Inventory::snapshot() ), 'Permission errors never imply deletion.' );
$deny = '';
$files[7] = '';
maca_assert( is_wp_error( Inventory::snapshot() ), 'File read failure does not silently shrink scope.' );
$wpdb->last_error = 'offline';
maca_assert( is_wp_error( Inventory::snapshot() ), 'Database failure cannot yield an empty manifest.' );
$wpdb->last_error = '';
$images[7]->post_status = 'trash';
maca_assert( ! (array) Inventory::snapshot()['items'], 'Trash removes the candidate without reading bytes.' );
$images[7]->post_status = 'inherit';
$files[7] = $file;
maca_assert( isset( Inventory::snapshot()['items']->{'7'} ), 'Restored attachment is reconsidered.' );
unset( $images[7] );
maca_assert( ! (array) Inventory::snapshot()['items'] && ! $GLOBALS['maca_http_requests'] && get_option( $key ) === $grant, 'Deletion changes only the proposed set; no grant writes or HTTP.' );

// A full grant must never silently evict older attachments to admit newer ones.
$grant['items'] = array_fill_keys( range( 11, 110 ), $pins[7] );
foreach ( range( 11, 111 ) as $id ) {
	$images[ $id ] = (object) array( 'post_type' => 'attachment', 'post_parent' => 0, 'post_status' => 'inherit', 'post_password' => '', 'post_mime_type' => 'image/png' );
	$files[ $id ] = $file;
}
update_option( $key, $grant );
$wpdb->ids = array( '111' );
foreach ( array( 'manage_options', 'upload_files', 'edit_post' ) as $deny ) {
	maca_assert( is_wp_error( Inventory::snapshot() ), 'A missing capability cannot shrink the grant: ' . $deny );
}
$deny = '';
$wpdb->stored[ $key ] = serialize( array_merge( $grant, array( 'generation' => str_repeat( 'b', 32 ) ) ) );
maca_assert( is_wp_error( Inventory::snapshot() ), 'A cached grant cannot supersede a concurrent generation change.' );
$wpdb->stored = array();
maca_set_site_knowledge_delivery_enabled( false );
maca_assert( is_wp_error( Inventory::snapshot() ), 'Disabled consent blocks discovery even with valid prior pins.' );
maca_set_site_knowledge_delivery_enabled( true );
$settings_key = Npcink_Cloud_Addon_Settings::option_name();
$wpdb->stored[ $settings_key ] = serialize( array_merge( get_option( $settings_key ), array( 'site_knowledge_delivery_enabled' => false ) ) );
maca_assert( is_wp_error( Inventory::snapshot() ) && ! $GLOBALS['maca_http_requests'], 'A concurrent consent withdrawal cannot be hidden by a cached connection.' );
$wpdb->stored = array();
$wpdb->uncached[11] = clone $images[11];
unset( $images[11] );
maca_assert( is_wp_error( Inventory::snapshot() ), 'Missing cached attachment must agree with durable storage.' );
$images[11] = $wpdb->uncached[11];
$wpdb->uncached = array();
$full = Inventory::snapshot();
maca_assert( ! $full['limit'] && $full['prior_complete'] && 101 === count( (array) $full['items'] ) && ! array_diff_key( $grant['items'], (array) $full['items'] ), 'The 101st image does not evict old pins.' );
maca_assert( 101 === count( (array) Inventory::snapshot( 0, array( 111 ) )['items'] ), 'Recovery and discovery cannot duplicate the 101st ID.' );
maca_assert( 100 === count( Inventory::snapshot( 0, range( 11, 110 ) )['prior'] ), 'Prior and recovery overlap does not double-count grants.' );
$wpdb->uncached[999] = clone $images[111];
maca_assert( is_wp_error( Inventory::snapshot( 0, array( 999 ) ) ), 'Even at capacity, cached absence must agree with SQL for recovery IDs.' );
$wpdb->uncached = array();
$images[11]->post_parent = 9;
$images[12]->post_status = 'trash';
unset( $images[13] );
$changed = (array) Inventory::snapshot()['items'];
maca_assert( array( 11, 12, 13 ) === array_keys( array_diff_key( $grant['items'], $changed ) ) && isset( $changed[111] ), 'Protected parent, trash and permanent removal are accounted for in one proposal.' );
$wpdb->ids = array_map( 'strval', range( 311, 111 ) );
$bounded = Inventory::snapshot();
maca_assert( $bounded['limit'] && true === $bounded['prior_complete'] && $changed === (array) $bounded['items'], 'Discovery overflow cannot conceal a confirmed withdrawal or imply a partial grant.' );
$grant['items'][111] = $pins[7];
update_option( $key, $grant );
maca_assert( 101 === Inventory::snapshot()['previous'] && Npcink_Cloud_Native_Media_Transport::available(), 'Larger prior grants remain readable.' );
unset( $grant['items'][111] );
$grant['scope'] = 'other-site';
update_option( $key, $grant );
maca_assert( is_wp_error( Inventory::snapshot() ) && ! $GLOBALS['maca_http_requests'], 'No inventory across sites or implicit requests.' );

// Restoration after a confirmed withdrawal: the older ID is no longer in the grant.
$grant['scope'] = Bridge::lifecycle_scope();
$grant['items'] = array( 14 => $pins[7] );
update_option( $key, $grant );
$wpdb->ids = array_map( 'strval', range( 510, 111 ) );
foreach ( range( 112, 510 ) as $id ) {
	$images[ $id ] = clone $images[14];
	$images[ $id ]->post_password = 'protected';
}
$images[111]->post_parent = 9;
$images[9]->post_password = '';
$first = Inventory::snapshot();
maca_assert( ! isset( $first['items']->{'111'} ) && 310 === ( $first['next_before_id'] ?? null ), 'The first window yields an exclusive history cursor, not a permanent cutoff.' );
$recovery = array( 111, 14, 999 );
$recovered = Inventory::snapshot( 0, $recovery );
maca_assert( $recovery === $recovered['recovery_ids'] && array( 14, 111 ) === array_keys( (array) $recovered['items'] ) && 310 === $recovered['next_before_id'], 'Recovery rechecks off-page IDs without moving the historical window.' );
$files[111] = '';
maca_assert( is_wp_error( Inventory::snapshot( 0, $recovery ) ), 'An unreadable recovery image cannot be silently skipped.' );
$files[111] = $file;
foreach ( array( array( 0 ), array( -1 ), array( 2147483648 ), array( true ), array( '111' ), array( 111, 111 ), array( 1 => 111 ), range( 1, 101 ) ) as $invalid ) {
	maca_assert( is_wp_error( Inventory::snapshot( 0, $invalid ) ), 'Only bounded unique integer lists can request recovery.' );
}
$images[511] = clone $images[14];
$files[511] = $file;
array_unshift( $wpdb->ids, '511' );
$second = Inventory::snapshot( $first['next_before_id'] );
maca_assert( 310 === $second['before_id'] && 209 === $second['next_before_id'] && isset( $second['items']->{'511'}, $second['items']->{'14'} ), 'History does not delay new uploads or evict old pins.' );
$last = Inventory::snapshot( $second['next_before_id'] );
maca_assert( 0 === $last['next_before_id'] && isset( $last['items']->{'111'}, $last['items']->{'511'}, $last['items']->{'14'} ), 'A restored older image is rediscovered before wrapping to the newest window.' );
unset( $images[14] );
$pruned = Inventory::snapshot( 310 );
maca_assert( $pruned['prior_complete'] && ! isset( $pruned['items']->{'14'} ) && isset( $pruned['items']->{'511'} ), 'Deletion outside both discovery windows is still checked.' );
$wpdb->fail_history = true;
maca_assert( is_wp_error( Inventory::snapshot( 310 ) ), 'A failed historical query yields neither replacement nor progress.' );
$wpdb->fail_history = false;
$wpdb->last_error = '';
maca_assert( is_wp_error( Inventory::snapshot( -1 ) ) && is_wp_error( Inventory::snapshot( 2147483648 ) ), 'Invalid history positions cannot change discovery.' );
maca_assert( get_option( $key ) === $grant && ! $GLOBALS['maca_http_requests'], 'Walking history never writes grants or sends images.' );

// Each successful proposal is adopted by the fixture, never by the read-only inventory.
$grant['items'] = array();
$wpdb->ids = array_map( 'strval', range( 3000, 1001 ) );
foreach ( range( 1001, 3000 ) as $id ) {
	$images[ $id ] = clone $images[511];
	$files[ $id ] = $file;
}
$cursor = 0;
for ( $round = 1; $round <= 20; ++$round ) {
	update_option( $key, $grant );
	$page = Inventory::snapshot( $cursor );
	maca_assert( ! is_wp_error( $page ) && $page['prior_complete'] && count( (array) $page['items'] ) === 100 * $round, 'Each page retains earlier images and admits 100 new pins.' );
	$grant['items'] = (array) $page['items'];
	$cursor = $page['next_before_id'];
}
update_option( $key, $grant );
unset( $images[1500] );
$after = Inventory::snapshot();
maca_assert( 1999 === count( (array) $after['items'] ) && ! isset( $after['items']->{'1500'} ) && ! $GLOBALS['maca_http_requests'], 'An off-page deletion is visible across 2000 local pins without HTTP.' );
$grant['items'] = array();
update_option( $key, $grant );
$retry = Inventory::snapshot( 1800, range( 1001, 1100 ) );
maca_assert( 100 === count( (array) $retry['items'] ) && 1800 === $retry['next_before_id'], 'A lost full page cannot create a second oversized recovery set or skip history.' );

// Large-to-large replacement is only a proposal. It must not stall unrelated additions.
$folder = realpath( sys_get_temp_dir() ) . '/inventory-size-' . bin2hex( random_bytes( 6 ) );
mkdir( $folder, 0700 );
$upload_suffix = '/' . basename( $folder );
register_shutdown_function( static function () use ( $folder ) {
	foreach ( glob( $folder . '/*' ) as $image_file ) { unlink( $image_file ); }
	rmdir( $folder );
} );
$picture = static function ( $id, $name, $color, $compression ) use ( $folder, $wpdb, &$files, &$thumbnail_meta ) {
	$files[ $id ] = $path = $folder . '/' . $name . '.png';
	$sub = $folder . '/' . $name . '-768x384.png';
	$master = imagecreatetruecolor( 3000, 1500 );
	imagefill( $master, 0, 0, $color );
	imagepng( $master, $path, $compression );
	touch( $path, time() - 10 );
	imagepng( imagescale( $master, 768, 384 ), $sub );
	$wpdb->paths[ $id ] = array( basename( $path ) );
	$thumbnail_meta[ $id ] = array(
		'file' => basename( $path ), 'width' => 3000, 'height' => 1500, 'filesize' => filesize( $path ),
		'sizes' => array( 'medium_large' => array( 'file' => basename( $sub ), 'width' => 768, 'height' => 384, 'mime-type' => 'image/png', 'filesize' => filesize( $sub ) ) ),
	);
};
$images[7] = clone $images[1001];
$images[8] = clone $images[7];
$wpdb->ids = array( '7' );
$picture( 7, 'first', 0xff0000, 0 );
$proposal = Inventory::snapshot();
maca_assert( filesize( $files[7] ) > 8388608 && isset( $proposal['items']->{'7'} ), 'A real uncompressed PNG can use a verified full-frame size.' );
$grant['items'] = (array) $proposal['items'];
update_option( $key, $grant );
$picture( 8, 'other', 0x0000ff, 6 );
$wpdb->ids = array( '8', '7' );
$picture( 7, 'second', 0x00ff00, 0 );
$media_class = Npcink_Cloud_Native_Media_Transport::class;
$media_class::file_meta_changed( 1, 7, '_wp_attached_file' );
$media_class::check_files();
maca_assert( is_wp_error( $media_class::deliver( 7, false, 'old-authorization' ) ) && ! $GLOBALS['maca_http_requests'], 'The old grant cannot send or withdraw the proposed replacement.' );
foreach ( array( 1, 2 ) as $pass ) {
	$proposal = Inventory::snapshot();
	maca_assert( ! is_wp_error( $proposal ) && isset( $proposal['items']->{'8'} ) && $proposal['items']->{'7'}['sha256'] !== $grant['items'][7]['sha256'], 'A verified new large master and another addition are both discoverable: ' . $pass );
}
maca_assert( get_option( $key ) === $grant && ! $GLOBALS['maca_http_requests'], 'Only the paired host may adopt the replacement.' );

// The WordPress editor is available only in this last group of cases.
if ( ! function_exists( 'wp_get_image_editor' ) ) {
	function wp_constrain_dimensions( $w, $h, $mw, $mh ) { return array( 768, 384 ); }
	function wp_get_image_editor( $path ) {
		++$GLOBALS['loads'];
		if ( ! empty( $GLOBALS['probe_only'] ) ) { return new WP_Error( 'probe' ); }
		return new class( $path ) {
			public function __construct( private string $path ) {}
			public function get_size() { return array( 'width' => 3000, 'height' => 1500 ); }
			public function resize( $w, $h, $crop ) { return 768 === $w && 768 === $h && false === $crop; }
			public function save( $file, $mime ) {
				$GLOBALS['preview'] = $file;
				imagepng( imagescale( imagecreatefrompng( $this->path ), 768, 384 ), $file );
				if ( ! empty( $GLOBALS['change_master'] ) ) { touch( $this->path, time() + 5 ); }
				if ( $GLOBALS['fail_save'] ) { throw new RuntimeException( 'partial output' ); }
				return array( 'path' => $file );
			}
		};
	}
}
$loads = 0;
$memory_budget = 48 * 1048576;
$fail_save = true;
$grant['items'] = array();
update_option( $key, $grant );
$existing = $media_class::fingerprint( 7 );
maca_assert( $existing && ! $loads, 'Trusted size wins without opening the editor.' );
$sub = $folder . '/second-768x384.png';
unlink( $sub );
maca_assert( null === $media_class::fingerprint( 7 ) && ! $loads, 'Low headroom prevents Core loading the original.' );
$memory_budget = 268435456;
$grant['items'][7] = $existing;
update_option( $key, $grant );
maca_assert( null === $media_class::fingerprint( 7 ) && ! $loads, 'Missing approved sibling cannot switch to the editor.' );
$grant['items'] = array();
update_option( $key, $grant );
maca_assert( null === $media_class::fingerprint( 7 ) && 1 === $loads && ! is_dir( dirname( $preview ) ), 'Partial save is cleaned and cannot authorize a new source.' );
$fail_save = false;
$original = hash_file( 'sha256', $files[7] );
$fallback = $media_class::fingerprint( 7 );
maca_assert( $fallback && $fallback['source'] !== $existing['source'] && $fallback['sha256'] === $existing['sha256'] && ! is_dir( dirname( $preview ) ), 'Missing size can recover using Core without leaving a preview.' );
$grant['items'][7] = $fallback;
update_option( $key, $grant );
copy( $folder . '/other-768x384.png', $sub );
maca_assert( $fallback === $media_class::fingerprint( 7 ) && 3 === $loads && hash_file( 'sha256', $files[7] ) === $original && ! $GLOBALS['maca_http_requests'], 'Editor pin remains bound to the unmodified primary, with no HTTP.' );
$change_master = true;
maca_assert( null === $media_class::fingerprint( 7 ) && ! is_dir( dirname( $preview ) ) && get_option( $key ) === $grant, 'Concurrent primary change stops the proposal without withdrawing.' );
$change_master = false;
$grant['items'] = array();
update_option( $key, $grant );
$handle = fopen( $files[7], 'r+' );
ftruncate( $handle, 16777217 );
fclose( $handle );
$before = $loads;
$memory_budget = 80 * 1048576;
maca_assert( null === $media_class::fingerprint( 7 ) && $loads === $before, '32 MiB reserve protects the same file before Core opens it.' );
$memory_budget = -1;
maca_assert( $media_class::fingerprint( 7 ) && $loads === $before + 1, 'An input over 16 MiB can recover under the finite CLI budget.' );
$before = $loads;

// Header-only probes exercise admission, never decode a huge fixture.
$probe_only = true;
$header = file_get_contents( $files[7], false, null, 0, 32 );
file_put_contents( $files[7], substr_replace( $header, pack( 'NN', 12000, 2300 ), 16, 8 ) );
maca_assert( null === $media_class::fingerprint( 7 ) && $loads === $before, 'Unlimited CLI still reserves 20 percent of the 256 MiB budget.' );
$memory_budget = 256 * 1048576;
maca_assert( null === $media_class::fingerprint( 7 ) && $loads === $before, '20 percent reserve prevents a large decode even with over 32 MiB left.' );
$memory_budget = 512 * 1048576;
maca_assert( null === $media_class::fingerprint( 7 ) && $loads === $before + 1, 'Over 10000 px and 24 MP reaches Core when affordable; editor failure stays unavailable.' );
$probe_only = false;
$memory_budget = 32 * 1048576;
maca_assert( null === $media_class::fingerprint( 8 ), 'Ordinary GD decode respects the same reserve.' );

// A changed timestamp alone must not switch a pinned 1024px sibling to Core.
$memory_budget = 268435456;
$picture( 7, 'drift', 0x70ab40, 0 );
$master = imagecreatefrompng( $files[7] );
for ( $x = 0; $x < 3000; $x += 17 ) {
	imageline( $master, $x, 0, $x, 1499, 0x220033 );
}
imagepng( $master, $files[7], 0 );
touch( $files[7], time() - 10 );
$sub = $folder . '/drift-1024x512.png';
imagepng( imagescale( $master, 1024, 512 ), $sub );
unset( $master );
clearstatcache();
$thumbnail_meta[7]['filesize'] = filesize( $files[7] );
$thumbnail_meta[7]['sizes'] = array( 'large' => array( 'file' => basename( $sub ), 'width' => 1024, 'height' => 512, 'mime-type' => 'image/png', 'filesize' => filesize( $sub ) ) );
$grant['items'][7] = $media_class::fingerprint( 7 );
maca_assert( ! empty( $grant['items'][7] ), 'Pin the full-frame 1024px intermediate before timestamp drift.' );
update_option( $key, $grant );
$before = $loads;
touch( $files[7], time() + 5 );
maca_assert( null === $media_class::fingerprint( 7 ) && $loads === $before && get_option( $key ) === $grant && ! $GLOBALS['maca_http_requests'], 'Timestamp drift cannot propose a replacement through another resampling path.' );
$grant['items'] = array();
update_option( $key, $grant );
touch( $files[7], filemtime( $sub ) );
$grant['items'][7] = $media_class::fingerprint( 7 );
maca_assert( ! empty( $grant['items'][7] ) && $loads === $before + 1, 'Same-second sibling is not used for the new Core pin.' );
update_option( $key, $grant );
touch( $files[7], filemtime( $sub ) - 1 );
maca_assert( $media_class::fingerprint( 7 ) === $grant['items'][7] && $loads === $before + 2 && ! $GLOBALS['maca_http_requests'], 'Restoring mtime cannot switch a Core pin to the now newer 1024px sibling.' );
