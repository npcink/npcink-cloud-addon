<?php
/** Synthetic WordPress registry; use the actual Toolkit projections, not stubbed results. */
if ( 'cli' !== PHP_SAPI || empty( $shared ) ) { exit( 1 ); }
define( "NPCINK_CLOUD_ADDON_ALLOW_LOCAL_REQUESTS", true );
$maca_wp_environment_type = 'development';
$scenario = $argv[4];
function rest_validate_value_from_schema( $value, $rule, $key ) { return true; }
function wp_has_ability( $name ) { return isset( $GLOBALS['recent_registry'][ $name ] ); }
function wp_get_ability( $name ) { return $GLOBALS['recent_registry'][ $name ] ?? null; }
function get_taxonomy( $taxonomy ) {
	return (object) array( 'public' => empty( $GLOBALS['term_revoked'] ), 'cap' => (object) array( 'manage_terms' => 'manage_categories' ) );
}
final class RecentFixture {
	public static function instance() { return ! empty( $GLOBALS['old_owner'] ) ? new stdClass() : new self( 'owner' ); }
	public function owns_read( $name, $ability ) { return wp_get_ability( $name ) === $ability; }
	public function __construct( private string $name ) {}
	public function get_name() { return $this->name; }
	public function get_meta_item( $key ) { return array( 'readonly' => true, 'destructive' => false ); }
	public function validate_input( $args ) { return true; }
	public function check_permissions( $args ) { return current_user_can( 'manage_options' ); }
	public function execute( $args ) {
		global $reads, $scenario, $posts;
		if ( str_ends_with( $this->name, '/list-taxonomy-terms' ) ) {
			$reads[] = $args['taxonomy'];
			recent_assert( $args['by_count_desc'] && 10 === $args['per_page'] && 1 === $args['page'] && ! $args['hide_empty'] && empty( $args['include_sample_posts'] ), 'First ranked directory page only' );
			if ( str_ends_with( $scenario, '-error' ) ) { return new WP_Error( 'offline' ); }
			if ( str_ends_with( $scenario, '-revoke' ) ) { $GLOBALS['term_revoked'] = true; }
			$meta = array( 'taxonomy' => $args['taxonomy'], 'page' => 1, 'per_page' => 10 );
			if ( str_ends_with( $scenario, '-empty' ) ) { return $meta + array( 'total' => 0, 'items' => array() ); }
			return $meta + array( 'total' => 1, 'items' => array( array( 'id' => 17, 'name' => 'Garden', 'count' => 'category' === $args['taxonomy'] ? 3 : 0, 'description' => 'PRIVATE' ) ) );
		}
		if ( str_ends_with( $this->name, '/list-posts' ) ) {
			$reads[] = 'list';
			recent_assert( 'date' === $args['orderby'] && 'DESC' === $args['order'] && 3 === $args['per_page'] && 'publish' === $args['status'] && $args['public_titles_only'], 'Latest public titles only' );
			if ( str_ends_with( $scenario, '-error' ) ) { return new WP_Error( 'offline' ); }
			$ids = str_ends_with( $scenario, '-empty' ) ? array() : array( 3, 1, 2 );
			return array( 'total' => count( $ids ), 'items' => array_map( static fn( $id ) => compact( 'id' ), $ids ) );
		}
		recent_assert( array( 3, 1, 2 ) === $args['post_ids'], 'Batch only listed IDs, in order' );
		$reads[] = 'batch';
		if ( str_ends_with( $scenario, '-revoke' ) ) { $posts[1]->post_password = 'protected'; }
		$items = array();
		foreach ( $args['post_ids'] as $id ) {
			$items[] = array( 'post_id' => $id, 'summary' => 'PRIVATE', 'check_statuses' => array(
				'excerpt' => 3 === $id ? 'pass' : 'warning', 'featured_media' => 1 === $id ? 'warning' : 'pass',
				'categories' => array( 3 => 'pass', 1 => 'fail', 2 => 'recent-daily' === $scenario ? 'pass' : 'warning' )[ $id ],
			) );
		}
		return array( 'success' => true, 'data' => array( 'total' => 3, 'items' => $items ) );
	}
}
class_alias( RecentFixture::class, 'Npcink_Abilities_Toolkit\Plugin' );
foreach ( array( 'list-taxonomy-terms', 'list-posts', 'get-article-publish-preflight-context', 'get-bulk-publishing-checklist' ) as $suffix ) {
	$name = 'npcink-abilities-toolkit/' . $suffix;
	$recent_registry[ $name ] = new RecentFixture( $name );
}
function recent_assert( $ok, $label ) { if ( ! $ok ) { throw new RuntimeException( $label ); } }

if ( str_starts_with( $scenario, 'recent-daily' ) ) {
	require __DIR__ . '/managed-markdown-fixture.php';
	final class RecentRequest {
		public function get_method() { return 'POST'; }
		public function get_route() { return '/npcink-toolbox/v1/smart-ask'; }
		public function get_json_params() { return array( 'ask_notice' => wp_create_nonce( \Npcink_Toolbox\Smart_Ask_Managed_Agent::notice_action() ) ); }
	}
	class_alias( RecentRequest::class, 'WP_REST_Request' );
	class_alias( RecentRequest::class, 'Npcink_Toolbox\Rest_Controller' );
	maca_set_site_knowledge_delivery_enabled( true );
	recent_assert( ! Npcink_Cloud_Managed_Agent::can_list_recent_posts(), 'No discovery outside the active request' );
	$request = new RecentRequest();
	Npcink_Cloud_Managed_Agent::browser_request( null, $request, '', array( 'callback' => array( $request, 'smart_ask' ) ) );
	recent_assert( Npcink_Cloud_Managed_Agent::can_list_recent_posts(), 'Available for the current notice' );
	$old_owner = true;
	recent_assert( ! Npcink_Cloud_Managed_Agent::can_list_recent_posts(), 'Older Toolkit has registrations but cannot prove ownership' );
	$old_owner = false;
	$bulk = 'npcink-abilities-toolkit/get-bulk-publishing-checklist';
	$held = $recent_registry[ $bulk ];
	unset( $recent_registry[ $bulk ] );
	recent_assert( ! Npcink_Cloud_Managed_Agent::can_list_recent_posts(), 'Missing batch means no offer' );
	$recent_registry[ $bulk ] = $held;
}
