<?php
/** Synthetic WordPress registry; use the actual Toolkit projections, not stubbed results. */
if ( 'cli' !== PHP_SAPI || empty( $shared ) ) { exit( 1 ); }
define( "NPCINK_CLOUD_ADDON_ALLOW_LOCAL_REQUESTS", true );
$maca_wp_environment_type = 'development';
$scenario = $argv[4];
function rest_validate_value_from_schema( $value, $rule, $key ) { return true; }
function wp_has_ability( $name ) { return isset( $GLOBALS['recent_registry'][ $name ] ); }
function wp_get_ability( $name ) { return $GLOBALS['recent_registry'][ $name ] ?? null; }
final class RecentFixture {
	public static function instance() { return new self( 'owner' ); }
	public function owns_read( $name, $ability ) { return wp_get_ability( $name ) === $ability; }
	public function __construct( private string $name ) {}
	public function get_name() { return $this->name; }
	public function get_meta_item( $key ) { return array( 'readonly' => true, 'destructive' => false ); }
	public function validate_input( $args ) { return true; }
	public function check_permissions( $args ) { return current_user_can( 'manage_options' ); }
	public function execute( $args ) {
		global $reads, $scenario, $posts;
		if ( str_ends_with( $this->name, '/list-posts' ) ) {
			$reads[] = 'list';
			recent_assert( 'date' === $args['orderby'] && 'DESC' === $args['order'] && 3 === $args['per_page'] && 'publish' === $args['status'] && $args['public_titles_only'], 'Latest public titles only' );
			if ( 'recent-error' === $scenario ) { return new WP_Error( 'offline' ); }
			$ids = 'recent-empty' === $scenario ? array() : array( 3, 1, 2 );
			return array( 'total' => count( $ids ), 'items' => array_map( static fn( $id ) => compact( 'id' ), $ids ) );
		}
		recent_assert( array( 3, 1, 2 ) === $args['post_ids'], 'Batch only listed IDs, in order' );
		$reads[] = 'batch';
		if ( 'recent-revoke' === $scenario ) { $posts[1]->post_password = 'protected'; }
		$items = array();
		foreach ( $args['post_ids'] as $id ) {
			$items[] = array( 'post_id' => $id, 'summary' => 'PRIVATE', 'check_statuses' => array(
				'excerpt' => 3 === $id ? 'pass' : 'warning', 'featured_media' => 1 === $id ? 'warning' : 'pass',
				'categories' => array( 3 => 'pass', 1 => 'fail', 2 => 'warning' )[ $id ],
			) );
		}
		return array( 'success' => true, 'data' => array( 'total' => 3, 'items' => $items ) );
	}
}
class_alias( RecentFixture::class, 'Npcink_Abilities_Toolkit\Plugin' );
foreach ( array( 'list-posts', 'get-article-publish-preflight-context', 'get-bulk-publishing-checklist' ) as $suffix ) {
	$name = 'npcink-abilities-toolkit/' . $suffix;
	$recent_registry[ $name ] = new RecentFixture( $name );
}
function recent_assert( $ok, $label ) { if ( ! $ok ) { throw new RuntimeException( $label ); } }
