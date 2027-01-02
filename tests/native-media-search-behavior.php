<?php
/** Real AJAX handler with isolated WordPress and signed transport doubles. */
namespace Npcink_Cloud_Addon\Search {
	function filter_input( $type, $key, $filter ) {
		return isset( $_GET[ $key ] ) ? filter_var( $_GET[ $key ], $filter ) : null;
	}
}
namespace {
function __( $s, $domain ) { return $s; }
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( public $code, $message, private $data ) {}
	public function get_error_data() { return $this->data; }
}
function wp_get_environment_type() { return $GLOBALS['env'] ?? 'production'; }
require_once __DIR__ . '/../includes/Native_Media_Search.php';
class Npcink_Cloud_Native_Media_Transport {
	public static function managed() { return ! empty( $GLOBALS['managed'] ); }
	public static function managed_list_ids( $ids, &$failed ) { $failed = ! empty( $GLOBALS['failed'] ); return $GLOBALS['eligible']; }
	public static function available() { return $GLOBALS['ready']; }
	public static function search( $query ) {
		++$GLOBALS['calls'];
		if ( 'snow' !== $query ) { throw new LogicException( 'Unexpected outbound query' ); }
		if ( $GLOBALS['revoke'] ) { $GLOBALS['ready'] = false; }
		return $GLOBALS['ids'];
	}
}
function add_action( $hook, $callback ) { $GLOBALS['notices'][] = $hook; }
function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
function current_user_can( $cap, $id = 0 ) { return array( $cap, $id ) !== $GLOBALS['deny']; }
function wp_unslash( $s ) { return $s; }
function sanitize_text_field( $s ) { return trim( strip_tags( $s ) ); }
function check_ajax_referer( $action, $field, $die ) { return $GLOBALS['nonce'] && 'npcink_cloud_native_media_search' === $action && 'nonce' === $field && ! $die; }
function wp_attachment_is_image( $id ) { return 7 === $id; }
function is_post_publicly_viewable( $post ) { return $GLOBALS['public']; }
function wp_send_json_success( $rows ) { throw new RuntimeException( json_encode( $rows ), 200 ); }
function wp_send_json_error( $data, $code ) { throw new RuntimeException( 'null', $code ); }
function verify_media( $status, $rows = null, $sent = 1 ) {
	$before = $GLOBALS['calls'];
	try {
		( new Npcink_Cloud_Addon\Search\Native_Media_Search() )->ajax();
	} catch ( RuntimeException $e ) {
		if ( $e->getCode() === $status && json_decode( $e->getMessage(), true ) === $rows && $GLOBALS['calls'] === $before + $sent ) {
			++$GLOBALS['checks'];
			return;
		}
	}
	throw new LogicException( 'Unexpected response or call count at case ' . ( $GLOBALS['checks'] + 1 ) );
}
$checks = $calls = 0;
$ready = $public = $nonce = true;
$revoke = false;
$deny = array();
$ids = array( 7 );
$posts[7] = (object) array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 0, 'post_password' => '', 'post_title' => '<b>snow</b>' );
$rows = array( 7 );
$reader = new Npcink_Cloud_Addon\Search\Native_Media_Search();
$env = 'development';
if ( ! ( $reader->description_ids( 'snow' ) instanceof WP_Error ) || $calls ) { throw new LogicException( 'Unpaired pilot' ); }
$env = 'production';
if ( $rows !== $reader->description_ids( 'snow' ) || 1 !== $calls || ! $reader->can_return( $rows ) ) { throw new LogicException( 'Shared reader' ); }
$managed = true;
$eligible = array();
if ( $reader->can_return( $rows ) ) { throw new LogicException( 'Withdrawn managed use' ); }
$eligible = $rows;
$failed = true;
if ( $reader->can_return( $rows ) ) { throw new LogicException( 'Unknown managed use' ); }
$failed = false;
if ( ! $reader->can_return( $rows ) || 1 !== $calls ) { throw new LogicException( 'Managed use check must stay local' ); }
$managed = false;
$deny = array( 'edit_post', 7 );
if ( $reader->can_return( $rows ) ) { throw new LogicException( 'Stale permission' ); }
$deny = array();
foreach ( array( '', array(), '  ', 'pk-abcdefghijklmno', 'bearer abcdefghijklmnop', str_repeat( 'q', 201 ) ) as $bad ) {
	$_POST['query'] = $bad;
	verify_media( 422, null, 0 );
}
$_POST['query'] = 'snow';
$nonce = false;
verify_media( 403, null, 0 );
$nonce = true;
$ready = false;
verify_media( 403, null, 0 );
$ready = true;
foreach ( array( 'manage_options', 'upload_files' ) as $cap ) {
	$deny = array( $cap, 0 );
	verify_media( 403, null, 0 );
}
foreach ( array( 'read_post', 'edit_post' ) as $cap ) {
	$deny = array( $cap, 7 );
	verify_media( 200, array() );
}
$deny = array();
verify_media( 200, $rows );
$posts[7]->post_password = '0';
verify_media( 200, array() );
$posts[7]->post_password = '';
$posts[7]->post_parent = 15;
verify_media( 200, array() );
$posts[15] = (object) array( 'ID' => 15, 'post_type' => 'post' );
foreach ( array( 'publish', 'draft', 'pending', 'future', 'private', 'trash', 'custom' ) as $state ) {
	$posts[15]->post_status = $state;
	foreach ( array( '', '0', 'protected' ) as $password ) {
		$posts[15]->post_password = $password;
		verify_media( 200, '' === $password && in_array( $state, array( 'publish', 'draft', 'pending', 'future' ), true ) ? $rows : array() );
	}
}
$posts[15]->post_password = '';
$posts[15]->post_status = 'draft';
$deny = array( 'edit_post', 15 );
verify_media( 200, array() );
$deny = array();
$posts[15]->post_status = 'publish';
$public = false;
verify_media( 200, array() );
$managed = true;
verify_media( 503, null, 0 );
$_POST['managed'] = '1';
$posts[15]->post_status = 'private';
verify_media( 200, array( 7 ) );
$deny = array( 'edit_post', 7 );
verify_media( 200, array() );
$deny = array();
$managed = false;
unset( $_POST['managed'] );
$posts[15]->post_status = 'publish';
foreach ( array( new stdClass(), array( 7, 7 ), array( '7' ), range( 1, 11 ), array( -1 ) ) as $ids ) {
	verify_media( 503 );
}
$ids = array();
verify_media( 200, array() );
$revoke = true;
verify_media( 503 );
echo "$checks media AJAX cases passed.\n";

// Reloading a result URL never invokes Cloud or widens native restrictions.
class WP_Query {
	public array $vars = array();
	public function is_main_query() { return true; }
	public function get( $key ) { return $this->vars[ $key ] ?? array(); }
	public function set( $key, $value ) { $this->vars[ $key ] = $value; }
}
function is_admin() { return true; }
function get_current_screen() { return (object) array( 'id' => 'upload' ); }
function wp_parse_id_list( $ids ) { return $ids; }
function verify_filter( $matches, $expected, $filters = array() ) {
	$_GET = null === $matches ? array() : array( 'npcink_matches' => $matches );
	$query = new WP_Query();
	$query->vars = $filters;
	( new Npcink_Cloud_Addon\Search\Native_Media_Search() )->filter_list( $query );
	if ( $expected !== $query->get( 'post__in' ) ) {
		throw new LogicException( 'Unexpected scope on reload.' );
	}
}
$before = $calls;
$ready = $public = true;
verify_filter( null, array( 7 ), array( 'post__in' => array( 7 ) ) );
verify_filter( '', array( 0 ) );
verify_filter( '7', array( 7 ) );
verify_filter( '7', array( 0 ), array( 'post__not_in' => array( 7 ) ) );
verify_filter( '7', array( 0 ), array( 'post__in' => array( 8 ) ) );
verify_filter( '0', array( 0 ) );
verify_filter( array( 7 ), array( 0 ) );
$posts[15]->post_password = '0';
verify_filter( '7', array( 0 ) );
$managed = true;
$eligible = array( 7, 8 );
verify_filter( '7', array( 7 ) );
$notices = $eligible = array();
verify_filter( '7', array( 0 ) );
if ( $notices ) { throw new LogicException( 'Empty is not failure.' ); }
$failed = true;
$eligible = array( 7 );
verify_filter( '7', array( 0 ) );
if ( array( 'admin_notices' ) !== $notices ) { throw new LogicException( 'Missing reload failure notice.' ); }
$managed = false;
$posts[15]->post_password = '';
$ready = false;
verify_filter( '7', array( 0 ) );
if ( $before !== $calls ) { throw new LogicException( 'Unexpected model request on reload.' ); }
echo "12 native list cases passed.\n";
}
