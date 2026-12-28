<?php
/**
 * Behavior tests for the Site Knowledge change bridge.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

maca_load_addon_classes();
require_once MACA_TEST_ROOT . '/includes/class-cloud-site-knowledge-change-bridge.php';

function maca_legacy_full_cursor(): array {
	$value = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, array() );
	unset( $value['_lifecycle'] );
	return $value;
}

$GLOBALS['maca_comments'] = array();
$GLOBALS['maca_posts'] = array();
$GLOBALS['maca_scheduled_events'] = array();
$GLOBALS['maca_post_terms'] = array();

// Separate guest REST and signed Cloud transports. Tests can independently redact guest data.
if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( string $url, array $args ) {
		if ( isset( $GLOBALS['guest_transport'] ) ) { return $GLOBALS['guest_transport']( $url, $args ); }
		parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
		if ( isset( $GLOBALS['maca_article_reply'] ) ) {
			$GLOBALS['maca_article_reads'][] = array( $url, $args );
			$reply = $GLOBALS['maca_article_reply'];
			$result = is_callable( $reply ) ? $reply() : $reply;
			if ( is_array( $result ) ) { $result['body'] = '[' . $result['body'] . ']'; }
			return $result;
		}
		if ( $args['cookies'] || array( 'Cache-Control' => 'no-cache' ) !== $args['headers'] || $args['redirection'] || ! $args['sslverify'] || 'view' !== $query['context'] ) { throw new RuntimeException( 'Not a visitor request' ); }
		if ( str_contains( $url, '/pages?' ) && ( 'wp:term' !== ( $query['_embed'] ?? '' ) || ! str_contains( $query['_fields'], '_embedded' ) ) ) { throw new RuntimeException( 'Missing public page terms' ); }
		$rows = array();
		foreach ( array_map( 'intval', explode( ',', $query['include'] ) ) as $id ) {
			if ( str_contains( $url, '/comments?' ) ) {
				throw new RuntimeException( 'Comment collection is retired.' );
			} else {
				$p = get_post( $id );
				$row = array( 'id' => $id, 'type' => $p->post_type, 'status' => $p->post_status, 'title' => array( 'rendered' => $p->post_title ?? '' ), 'content' => array( 'protected' => false, 'rendered' => $p->post_content ?? '' ), 'excerpt' => array( 'rendered' => $p->post_excerpt ?? '' ), 'link' => get_permalink( $id ) );
				foreach ( $GLOBALS['maca_post_terms'][ $id ] ?? array() as $key => $names ) {
					$row['_embedded']['wp:term'][] = array_map( static fn( $name ) => array( 'name' => $name, 'taxonomy' => $key ), $names );
				}
				if ( 'attachment' === $p->post_type ) {
					$row += array( 'post' => $p->post_parent, 'source_url' => wp_get_attachment_url( $id ), 'alt_text' => get_post_meta( $id, '_wp_attachment_image_alt', true ), 'caption' => $row['excerpt'], 'description' => $row['content'] );
				}
			}
			$rows[] = isset( $GLOBALS['guest_filter'] ) ? $GLOBALS['guest_filter']( $row ) : $row;
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $rows ) );
	}
}

if ( ! function_exists( 'wp_get_post_terms' ) ) {
	function wp_get_post_terms( int $post_id, string $taxonomy, array $args = array() ): array {
		unset( $args );
		return $GLOBALS['maca_post_terms'][ $post_id ][ $taxonomy ] ?? array();
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	/**
	 * Minimal get_posts stub for bridge behavior tests.
	 *
	 * @param array<string,mixed> $args Query args.
	 * @return array<int,int>
	 */
	function get_posts( array $args = array() ): array {
		$GLOBALS['maca_post_queries'][] = $args;
		$limit = absint( $args['posts_per_page'] ?? 50 );
		$date_query = is_array( $args['date_query'][0] ?? null ) ? $args['date_query'][0] : array();
		$modified_after = strtotime( (string) ( $date_query['after'] ?? '' ) );
		$ids   = array();
		foreach ( $GLOBALS['maca_posts'] as $post_id => $post ) {
			if ( false === ( $args['cache_results'] ?? true ) && 'ids' === ( $args['fields'] ?? '' ) ) {
				$post = $GLOBALS['uncached_posts'][ $post_id ] ?? $post;
			}
			if ( ! in_array( (string) ( $post->post_status ?? '' ), (array) ( $args['post_status'] ?? array( 'publish' ) ), true ) ) {
				continue;
			}
			if ( ! in_array( $post->post_type ?? '', (array) ( $args['post_type'] ?? array( 'post', 'page' ) ), true ) ) {
				continue;
			}
			if ( in_array( (int) $post_id, $args['post__not_in'] ?? array(), true ) || ( isset( $args['has_password'] ) && false === $args['has_password'] && ! empty( $post->post_password ) ) ) { continue; }
			if ( isset( $args['post__in'] ) && ! in_array( (int) $post_id, $args['post__in'], true ) ) { continue; }
			$search_text = array( 'post_title' ) === ( $args['search_columns'] ?? array() ) ? (string) ( $post->post_title ?? '' ) : (string) ( $post->post_title ?? '' ) . ' ' . (string) ( $post->post_content ?? '' );
			if ( ! empty( $args['s'] ) && false === stripos( $search_text, $args['s'] ) ) { continue; }
			if ( ! empty( $args['cat'] ) && ! in_array( $args['cat'], $post->fixture_categories ?? array(), true ) ) { continue; }
			if ( ! empty( $args['tag_id'] ) && ! in_array( $args['tag_id'], $post->fixture_tags ?? array(), true ) ) { continue; }
			$post_modified = strtotime( (string) ( $post->post_modified_gmt ?? '' ) . ' UTC' );
			if ( false !== $modified_after && false !== $post_modified && ( $post_modified < $modified_after || ( $post_modified === $modified_after && empty( $date_query['inclusive'] ) ) ) ) {
				continue;
			}
			if ( 'id=>parent' === ( $args['fields'] ?? '' ) ) {
				if ( in_array( $post->post_mime_type ?? '', explode( ',', $args['post_mime_type'] ), true ) && ! empty( $post->post_parent ) ) { $ids[ $post_id ] = (int) $post->post_parent; }
			} else { $ids[] = absint( $post_id ); }
		}
		if ( 'id=>parent' === ( $args['fields'] ?? '' ) ) { return array_slice( $ids, 0, $limit, true ); }
		if ( 'modified ID' === ( $args['orderby'] ?? '' ) ) {
			usort( $ids, static function ( int $left, int $right ): int {
				return array( $GLOBALS['maca_posts'][ $left ]->post_modified_gmt, $left )
					<=> array( $GLOBALS['maca_posts'][ $right ]->post_modified_gmt, $right );
			} );
		}
		return array_slice( $ids, (int) ( $args['offset'] ?? 0 ), max( 1, $limit ) );
	}
}

if ( ! function_exists( 'get_post' ) ) {
	/**
	 * Minimal get_post stub for bridge behavior tests.
	 *
	 * @param int $post_id Post id.
	 * @return object|null
	 */
	function get_post( int $post_id ) {
		if ( isset( $GLOBALS['load_probe'] ) ) { ++$GLOBALS['load_probe']; }
		return $GLOBALS['maca_posts'][ $post_id ] ?? null;
	}
}

if ( ! function_exists( 'get_the_title' ) ) {
	/**
	 * Minimal get_the_title stub for bridge behavior tests.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	function get_the_title( int $post_id ): string {
		$post = get_post( $post_id );
		return is_object( $post ) ? (string) ( $post->post_title ?? '' ) : '';
	}
}

if ( ! function_exists( 'get_permalink' ) ) {
	/**
	 * Minimal get_permalink stub for bridge behavior tests.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	function get_permalink( int $post_id ): string {
		return $GLOBALS['guest_permalink'] ?? home_url( '/?p=' . absint( $post_id ) );
	}
}

if ( ! function_exists( 'get_comment' ) ) {
	/**
	 * Minimal get_comment stub for bridge behavior tests.
	 *
	 * @param int $comment_id Comment id.
	 * @return object|null
	 */
	function get_comment( int $comment_id ) {
		return $GLOBALS['maca_comments'][ $comment_id ] ?? null;
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	/**
	 * Minimal scheduler lookup stub.
	 *
	 * @param string $hook Hook name.
	 * @return int|false
	 */
	function wp_next_scheduled( string $hook ) {
		return $GLOBALS['maca_scheduled_events'][ $hook ] ?? false;
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	/**
	 * Minimal single-event scheduling stub.
	 *
	 * @param int    $timestamp Event timestamp.
	 * @param string $hook Hook name.
	 * @return bool
	 */
	function wp_schedule_single_event( int $timestamp, string $hook ): bool {
		$GLOBALS['maca_scheduled_events'][ $hook ] = $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	/**
	 * Minimal scheduled-hook clearing stub.
	 *
	 * @param string $hook Hook name.
	 * @return void
	 */
	function wp_clear_scheduled_hook( string $hook ): void {
		unset( $GLOBALS['maca_scheduled_events'][ $hook ] );
	}
}

/**
 * Resets Site Knowledge bridge behavior state.
 *
 * @return void
 */
function maca_reset_site_knowledge_bridge_state(): void {
	maca_reset_test_state();
	$GLOBALS['maca_comments'] = array();
	$GLOBALS['maca_posts'] = array();
	$GLOBALS['maca_scheduled_events'] = array();
	$GLOBALS['maca_post_terms'] = array();
}

/**
 * Adds a public post/page fixture.
 *
 * @param int    $post_id Post id.
 * @param string $type Post type.
 * @return void
 */
function maca_add_public_post_fixture( int $post_id, string $type = 'post' ): void {
	$GLOBALS['maca_posts'][ $post_id ] = (object) array(
		'ID'                => $post_id,
		'post_type'         => $type,
		'post_status'       => 'publish',
		'post_password'     => '',
		'post_title'        => 'Public fixture ' . $post_id,
		'post_excerpt'      => 'Excerpt ' . $post_id,
		'post_content'      => 'Public content for Site Knowledge ' . $post_id,
		'post_modified_gmt' => '2026-06-30 00:00:00',
	);
}

/**
 * Queues deterministic inline Cloud successes for Site Knowledge delivery.
 *
 * @param int $count Response count.
 * @return void
 */
function maca_queue_site_knowledge_inline_success( int $count = 1 ): void {
	for ( $index = 0; $index < $count; $index++ ) {
		$GLOBALS['maca_http_response_queue'][] = array(
			'response' => array( 'code' => 200 ),
			'body' => wp_json_encode(
				array(
					'status' => 'ok',
					'data' => array( 'status' => 'succeeded' ),
				)
			),
		);
	}
}

/**
 * Simulates WordPress consuming one scheduled single Cron event before callback.
 *
 * @return array<string,mixed>
 */
function maca_run_site_knowledge_flush(): array {
	unset(
		$GLOBALS['maca_scheduled_events'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ],
		$GLOBALS['maca_scheduled_event_schedules'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ]
	);

	return Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
}

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
Npcink_Cloud_Site_Knowledge_Change_Bridge::register();
foreach ( array( 'transition_comment_status', 'comment_post', 'edit_comment', 'trash_comment', 'delete_comment', 'trashed_comment', 'deleted_comment' ) as $hook ) {
	maca_assert( empty( $GLOBALS['maca_actions'][ $hook ] ), 'Comment changes no longer deliver the parent: ' . $hook );
}
$health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert(
	0 === $health['buffer_count']
	&& 'site_knowledge_change_bridge_status.v1' === (string) ( $health['status_contract'] ?? '' )
	&& 'change_bridge' === (string) ( $health['preferred_status_field'] ?? '' )
	&& 'buffer_count' === (string) ( $health['preferred_count_field'] ?? '' )
	&& 'bounded_delivery_buffer' === (string) ( $health['buffer_semantics'] ?? '' )
	&& 'local_delivery_durability_only' === (string) ( $health['buffer_truth'] ?? '' )
		&& 'cloud_addon' === (string) ( $health['delivery_truth_owner'] ?? '' )
		&& 'cloud_service' === (string) ( $health['index_execution_owner'] ?? '' )
		&& 'local_wordpress_host' === (string) ( $health['ownership']['source_content_owner'] ?? '' )
		&& 'cloud_addon' === (string) ( $health['ownership']['delivery_bridge_owner'] ?? '' )
		&& 'cloud_service' === (string) ( $health['ownership']['vector_storage_owner'] ?? '' )
		&& 'local_wordpress_host' === (string) ( $health['ownership']['final_write_owner'] ?? '' )
		&& true === (bool) ( $health['truth_boundaries']['cloud_is_index_truth'] ?? false )
		&& false === (bool) ( $health['truth_boundaries']['cloud_is_wordpress_control_plane'] ?? true )
		&& false === (bool) ( $health['truth_boundaries']['cloud_creates_wordpress_writes'] ?? true )
		&& 'suggestion_only' === (string) ( $health['write_posture'] ?? '' )
		&& false === (bool) ( $health['wordpress_write_included'] ?? true )
	&& true === (bool) ( $health['enabled'] ?? false )
	&& 'idle' === $health['status']
	&& false === (bool) ( $health['legacy_toolbox_fallback'] ?? true )
	&& false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ),
	'Behavior: the idle delivery bridge reports ownership without scheduling duplicate work.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 719 );
$GLOBALS['maca_posts'][720] = (object) array(
	'ID'            => 720,
	'post_type'     => 'post',
	'post_status'   => 'draft',
	'post_password' => '',
);
maca_add_public_post_fixture( 721 );
$GLOBALS['maca_posts'][721]->post_password = 'protected';
$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
$bridge::register();
$deleted = $GLOBALS['maca_actions']['after_delete_post'][10][0] ?? null;
maca_assert( 2 === ( $deleted['accepted_args'] ?? 0 ), 'Deletion: listen after cache cleanup with the original snapshot.' );
foreach ( array( 'before_delete_post', 'trashed_post' ) as $hook ) {
	$callbacks = array_column( $GLOBALS['maca_actions'][ $hook ][10] ?? array(), 'callback' );
	maca_assert( ! in_array( $bridge, array_column( $callbacks, 0 ), true ), 'Deletion: no duplicate bridge work at ' . $hook );
}
$removed = $deleted['callback'];
maca_add_public_post_fixture( 727, 'page' );
$locked = $GLOBALS['maca_posts'][727];
unset( $GLOBALS['maca_posts'][727] );
$scope = $bridge::lifecycle_scope();
$history = array( '_lifecycle' => array( 'scopes' => array( $scope => array( 'dispatches' => array(), 'operations' => array(), 'sources' => array(
	'page:727' => array( 'source_type' => 'page', 'source_id' => 727, 'state' => 'excluded' ),
) ) ) ) );
$GLOBALS['maca_options'][ $bridge::MAINTENANCE_OPTION ] = $history;
$removed( 727, $locked );
maca_assert( empty( get_option( $bridge::BUFFER_OPTION, array() ) ) && $history === get_option( $bridge::MAINTENANCE_OPTION ), 'Deletion: snapshot type preserves ordinary source protection after cache cleanup.' );
$removed( 722, $GLOBALS['maca_posts'][719] );
$removed( 723 );
maca_add_public_post_fixture( 724, 'attachment' );
maca_add_public_post_fixture( 725, 'page' );
maca_add_public_post_fixture( 726 );
$ids = array( 719, 725, 726 );
foreach ( array( 720, 721, 724, 719, 725, 726 ) as $id ) {
	$snapshots[ $id ] = $snapshot = $GLOBALS['maca_posts'][ $id ];
	unset( $GLOBALS['maca_posts'][ $id ] );
	$removed( $id, $snapshot );
}
maca_assert( ! get_option( $bridge::BUFFER_OPTION ) && ! $GLOBALS['maca_http_requests'], 'Deletion without a scope never enters a fallback writer.' );
$history['_lifecycle']['scopes'][ $scope ]['pages'] = true;
update_option( $bridge::MAINTENANCE_OPTION, $history );
update_option( 'npcink_cloud_native_article_scope', $scope );
foreach ( $snapshots as $id => $snapshot ) { $removed( $id, $snapshot ); }
$markers = get_option( $bridge::MAINTENANCE_OPTION )['_lifecycle']['scopes'][ $scope ]['articles'];
maca_assert( $ids === array_keys( $markers ) && array( true, true, true ) === array_column( $markers, 'withdraw' ) && ! get_option( $bridge::BUFFER_OPTION ), 'Only eligible snapshots enter the scoped withdrawal path once.' );

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_set_site_knowledge_delivery_enabled( false );
maca_add_public_post_fixture( 706 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( 706, get_post( 706 ) );
$health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert(
	array() === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() )
	&& false === (bool) ( $health['enabled'] ?? true )
	&& false === (bool) ( $health['delivery_enabled'] ?? true )
	&& 'disabled' === (string) ( $health['status'] ?? '' ),
	'Behavior: disabled Site Knowledge delivery consent stops automatic public content buffering.'
);

$previous_reconcile_wpdb = $GLOBALS['wpdb'] ?? null;
$reconcile_wpdb = new class() {
	public string $posts = 'wp_posts';
	public string $last_error = '';
	public bool $fail_read = false;
	private array $params = array();

	public function prepare( string $sql, array $params ): string {
		$base = 'SELECT ID, post_modified_gmt FROM wp_posts WHERE post_status IN (%s, %s) AND post_type = %s';
		$tail = ' ORDER BY post_modified_gmt ASC, ID ASC LIMIT %d';
		$cursor = ' AND (post_modified_gmt > %s OR (post_modified_gmt = %s AND ID > %d))';
		if ( ! in_array( $sql, array( $base . $tail, $base . $cursor . $tail ), true )
			|| count( $params ) !== substr_count( $sql, '%s' ) + substr_count( $sql, '%d' )
			|| array( 'publish', 'inherit', 'attachment' ) !== array_slice( $params, 0, 3 )
			|| 50 !== end( $params )
			|| ( 7 === count( $params ) && ( $params[3] !== $params[4] || ! is_int( $params[5] ) ) ) ) {
			throw new RuntimeException( 'Unexpected prepared reconciliation query or parameters.' );
		}
		$this->params = $params;
		return 'prepared_reconciliation';
	}

	public function get_results( string $query ): array {
		if ( 'prepared_reconciliation' !== $query ) {
			throw new RuntimeException( 'Reconciliation must use the prepared query.' );
		}
		$this->last_error = $this->fail_read ? 'Fixture read failure' : '';
		if ( $this->fail_read ) {
			return array();
		}
		$cursor = 7 === count( $this->params ) ? array( $this->params[3], $this->params[5] ) : array( '', 0 );
		$rows = array_filter( $GLOBALS['maca_posts'], static function ( object $row ) use ( $cursor ): bool {
			return in_array( $row->post_status, array( 'publish', 'inherit' ), true )
				&& 'attachment' === $row->post_type
				&& array( $row->post_modified_gmt, $row->ID ) > $cursor;
		} );
		usort( $rows, static fn ( object $a, object $b ): int => array( $a->post_modified_gmt, $a->ID ) <=> array( $b->post_modified_gmt, $b->ID ) );
		return array_map( static fn ( object $row ): object => (object) array( 'ID' => $row->ID, 'post_modified_gmt' => $row->post_modified_gmt ), array_slice( $rows, 0, 50 ) );
	}
};
$GLOBALS['wpdb'] = $reconcile_wpdb;

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 710, 'attachment' );
maca_add_public_post_fixture( 711, 'attachment' );
$GLOBALS['maca_posts'][710]->post_modified_gmt = '2026-06-30 00:00:00';
$GLOBALS['maca_posts'][711]->post_modified_gmt = '2026-07-02 00:00:00';
update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION,
	array(
		'last_delivery_ok' => true,
		'last_delivered_at' => '2026-07-01T00:00:00+00:00',
	),
	false
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
$reconciled_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert(
	array( 710, 711 ) === array_values( $reconciled_buffer['post_ids'] ?? array() ),
	'Behavior: an uninitialized reconciliation scan includes content older than unrelated successful deliveries.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array( 'last_delivered_at' => '2026-10-16T12:26:28+00:00' ), false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	false === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION, false ),
	'Behavior: an empty initial scan does not persist a delivery-clock watermark.'
);
foreach ( array( 282641 => 'attachment', 282639 => 'attachment', 282640 => 'post', 282642 => 'page' ) as $post_id => $type ) {
	maca_add_public_post_fixture( $post_id, $type );
	$GLOBALS['maca_posts'][ $post_id ]->post_modified_gmt = '2026-10-16 12:17:16';
}
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	array( 282639, 282641 ) === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION )['post_ids']
	&& 282641 === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION )['post_id'],
	'Behavior: the automatic cursor retains attachments only, never missed posts or pages.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 710, 'attachment' );
$GLOBALS['maca_option_update_failures'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION ] = true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	false === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION, false ),
	'Behavior: a failed buffer write cannot advance the reconciliation cursor past an unretained candidate.'
);
unset( $GLOBALS['maca_option_update_failures'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION ] );
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	array( 710 ) === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION )['post_ids'],
	'Behavior: a later scan can retain the candidate after buffer storage recovers.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
$existing_cursor = array( 'modified_gmt' => '2026-10-16 12:17:16', 'post_id' => 282639 );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION, $existing_cursor, false );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array( 'last_delivered_at' => '2027-01-01T00:00:00+00:00' ), false );
foreach ( array( 282641, 282638, 282639 ) as $post_id ) {
	maca_add_public_post_fixture( $post_id, 'attachment' );
	$GLOBALS['maca_posts'][ $post_id ]->post_modified_gmt = $existing_cursor['modified_gmt'];
}
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
$advanced_cursor = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION );
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	array( 282641 ) === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION )['post_ids']
	&& array( 'modified_gmt' => $existing_cursor['modified_gmt'], 'post_id' => 282641 ) === $advanced_cursor
	&& $advanced_cursor === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION ),
	'Behavior: a valid cursor stays authoritative across newer deliveries and empty scans, including the same-second ID boundary.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
$existing_cursor = array( 'modified_gmt' => '2026-10-16 12:10:00', 'post_id' => 10 );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION, $existing_cursor, false );
$full_buffer = array( 'post_ids' => range( 10000, 10499 ), 'attempts' => 2 );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, $full_buffer, false );
foreach ( array( 282639, 282641 ) as $post_id ) {
	maca_add_public_post_fixture( $post_id, 'attachment' );
	$GLOBALS['maca_posts'][ $post_id ]->post_modified_gmt = '2026-10-16 12:17:16';
}
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	$full_buffer === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION )
	&& $existing_cursor === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION )
	&& 0 === absint( get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array() )['dropped_count'] ?? 0 ),
	'Behavior: full capacity preserves pending IDs, attempts and the valid cursor without adding dropped facts.'
);
$enqueue = new ReflectionMethod( 'Npcink_Cloud_Site_Knowledge_Change_Bridge', 'buffer_post_ids' );
$enqueue->setAccessible( true );
maca_assert(
	false === $enqueue->invoke( null, array( 282639 ), false )
	&& $full_buffer === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION ),
	'Behavior: the final reconciliation enqueue independently rejects overflow without evicting pending changes.'
);
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array( 'post_ids' => range( 10000, 10498 ), 'attempts' => 2 ), false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
$partial_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION );
maca_assert(
	array_merge( range( 10000, 10498 ), array( 282639 ) ) === $partial_buffer['post_ids']
	&& 2 === $partial_buffer['attempts']
	&& 282639 === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION )['post_id'],
	'Behavior: one free slot accepts only the contiguous first missing candidate and advances exactly to it.'
);
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array( 'post_ids' => array_slice( $partial_buffer['post_ids'], 2 ), 'attempts' => 2 ), false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	in_array( 282641, get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION )['post_ids'], true )
	&& 282641 === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION )['post_id']
	&& 0 === absint( get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array() )['dropped_count'] ?? 0 ),
	'Behavior: freeing capacity resumes the next missing candidate without dropping pending changes.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 710, 'attachment' );
maca_add_public_post_fixture( 711, 'attachment' );
$full_buffer = array_merge( array( 710 ), range( 10000, 10498 ) );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array( 'post_ids' => $full_buffer ), false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	710 === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION )['post_id']
	&& $full_buffer === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION )['post_ids'],
	'Behavior: already buffered candidates consume no extra slot, but a full buffer stops before the next missing ID.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
for ( $post_id = 850; $post_id >= 800; $post_id-- ) {
	maca_add_public_post_fixture( $post_id, 'attachment' );
	$GLOBALS['maca_posts'][ $post_id ]->post_modified_gmt = '2026-07-10 00:00:00';
}
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
$first_reconcile_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array( 'last_delivered_at' => '2027-01-01T00:00:00+00:00' ), false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
$second_reconcile_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
$reconcile_cursor = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION, array() );
maca_assert(
	range( 800, 849 ) === ( $first_reconcile_buffer['post_ids'] ?? array() )
	&& range( 800, 850 ) === ( $second_reconcile_buffer['post_ids'] ?? array() )
	&& array( 'modified_gmt' => '2026-07-10 00:00:00', 'post_id' => 850 ) === $reconcile_cursor,
	'Behavior: reconciliation advances across 51 same-second rows in ID order using the prepared tuple cursor.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 800, 'attachment' );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION, $reconcile_cursor, false );
$reconcile_wpdb->fail_read = true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
$GLOBALS['wpdb'] = null;
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
$GLOBALS['wpdb'] = $reconcile_wpdb;
$reconcile_wpdb->fail_read = false;
maca_assert(
	$reconcile_cursor === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION )
	&& false === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, false )
	&& empty( get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array() )['last_reconciled_at'] ),
	'Behavior: failed and unavailable DB reads preserve the reconciliation watermark and never claim completion.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION,
	array(
		'post_ids' => array( 707 ),
		'attempts' => 2,
	),
	false
);
update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION,
	array(
		'last_delivery_ok' => false,
		'last_delivery_error' => 'Cloud active run limit reached',
		'last_error_code' => 'delivery_failed_retry_scheduled',
		'last_error_at' => '2026-07-06T00:00:00+00:00',
	),
	false
);
$error_health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert(
	'error' === (string) ( $error_health['status'] ?? '' )
	&& 'site_knowledge_bridge_health.v1' === (string) ( $error_health['health_detail_version'] ?? '' )
	&& 2 === absint( $error_health['delivery_attempts'] ?? 0 )
	&& 3 === absint( $error_health['max_delivery_attempts'] ?? 0 )
	&& 'delivery_failed_retry_scheduled' === (string) ( $error_health['last_error_code'] ?? '' )
	&& '2026-07-06T00:00:00+00:00' === (string) ( $error_health['last_error_at'] ?? '' )
	&& false === (bool) ( $error_health['scheduler_truth'] ?? true )
	&& false === (bool) ( $error_health['workflow_truth'] ?? true )
	&& 'cloud_service' === (string) ( $error_health['freshness_policy_owner'] ?? '' )
	&& 'cloud_service' === (string) ( $error_health['diagnostics_detail_owner'] ?? '' ),
	'Behavior: Site Knowledge bridge health exposes retry and error detail without becoming lifecycle truth.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 706 );
$source = array( 'source_type' => 'post', 'source_id' => 706 );
maca_assert( ! method_exists( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'request_public_post_refresh' ) && 706 === Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( $source )['post_id'], 'Visitor projection remains available without the manual writer.' );
$GLOBALS['maca_posts'][706]->post_status = 'draft';
maca_assert( null === Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( $source ) && ! $GLOBALS['maca_http_requests'], 'Draft is neither projected nor sent.' );

// Deleted comment identities cannot be rediscovered by a published-post scan.
maca_reset_site_knowledge_bridge_state(); maca_seed_settings( true ); maca_add_public_post_fixture( 42 );
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array(
	'post_ids' => array( 42 ), 'delivery_id' => wp_generate_uuid4(),
	'comment_changes' => array( 501 => array( 'post_id' => 42, 'revision' => 'before-retirement', 'withdraw' => true ) ),
) );
$old = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION );
foreach ( array( $old, array( 'post_ids' => array( 42 ) ), array( 'post_ids' => array( 999999 ) ) ) as $prior ) {
	update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, $prior );
	maca_run_site_knowledge_flush();
	maca_assert( ! $GLOBALS['maca_http_requests'] && $prior === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION ), 'Historical comments, article and unknown IDs cannot produce requests or be silently discarded.' );
}
maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
update_option( 'npcink_cloud_native_article_scope', Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() );
for ( $post_id = 9000; $post_id <= 9500; $post_id++ ) {
	maca_add_public_post_fixture( $post_id );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( $post_id, $GLOBALS['maca_posts'][ $post_id ] );
}
$overflow_health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert(
	500 === absint( $overflow_health['buffer_count'] ?? 0 )
	&& 1 === absint( $overflow_health['dropped_count'] ?? 0 ),
	'Behavior: bounded Site Knowledge buffer overflow counts the oldest change notification that can no longer be retained.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_set_site_knowledge_delivery_enabled( false );
maca_add_public_post_fixture( 750 );
$disabled_start = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
maca_assert(
	is_wp_error( $disabled_start )
	&& 'cloud_site_knowledge_index_action_not_allowed' === $disabled_start->get_error_code()
	&& array() === $GLOBALS['maca_http_requests'],
	'Behavior: disabled Site Knowledge delivery consent blocks administrator start indexing transport.'
);
maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
require_once MACA_TEST_ROOT . '/includes/class-cloud-site-knowledge-admin-actions.php';
// Only a signed read of the current partition may authorize an initial plan.
function maca_index_status( int $articles = 0, int $media = 0, int $limit = 10000, array $hits = array(), bool $grant = false, string $run_status = 'succeeded' ): void {
	array_unshift( $GLOBALS['maca_http_response_queue'], static function ( $url, $args ) use ( $articles, $media, $limit, $hits, $grant, $run_status ) {
		$request = json_decode( $args['body'], true );
		maca_assert( 'site_knowledge_status.v1' === $request['contract_version'], 'Initial: status only, no Cloud mutation.' );
		$total = $articles + $media;
		$result = array( 'contract_version' => 'site_knowledge_status.v1', 'status' => $total ? 'ready' : 'empty', 'coverage' => array(
			'indexed_post_ids_requested' => count( $request['input']['post_ids'] ), 'indexed_post_ids' => $hits,
			'indexed_posts' => $total, 'source_type_counts' => $total ? array( 'post' => $articles, 'media' => $media ) : array(),
			'quota' => array( 'indexed_documents' => $total, 'indexed_chunks' => $total, 'max_indexed_documents_per_site' => $limit, 'max_indexed_chunks_per_site' => 60000 ),
		) );
		if ( $grant ) { $result['article_delivery'] = array( 'site_id' => 'site_test', 'environment' => 'production', 'enabled' => true ); }
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'status' => $run_status, 'result' => $result ) ) ) );
	} );
}

// Exercise binding through the real status envelope, not a pre-seeded grant.
( static function (): void {
	require_once MACA_TEST_ROOT . '/includes/class-cloud-native-media-transport.php';
	maca_reset_site_knowledge_bridge_state();
	$GLOBALS['maca_wp_environment_type'] = 'production';
	maca_seed_settings( true, 'https://1.1.1.1' );
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$b::sync_schedule();
	$binding = get_option( 'npcink_cloud_native_media_scope' );
	maca_assert( $binding['capture_scope'] === $b::lifecycle_scope() && ! Npcink_Cloud_Native_Media_Transport::managed(), 'Cold start records only the consent watermark.' );
	$binding['since'] = '2026-06-30 00:00:00';
	update_option( 'npcink_cloud_native_media_scope', $binding );
	$prior = array( 'post_ids' => range( 900, 1399 ), 'delivery_id' => 'prior' );
	update_option( $b::BUFFER_OPTION, $prior );
	$b::handle_attachment_change( 7 );
	$b::flush_buffer();
	maca_assert( ! $GLOBALS['maca_http_requests'] && $prior === get_option( $b::BUFFER_OPTION ), 'Unknown grant does not fall back to legacy uploads.' );
	maca_index_status();
	Npcink_Cloud_Site_Knowledge_Runtime_Bridge::refresh_status_summary();
	$b::flush_buffer();
	maca_assert( 1 === count( $GLOBALS['maca_http_requests'] ) && $prior === get_option( $b::BUFFER_OPTION ), 'Missing media field never authorizes the old writer.' );
	$old_db = $GLOBALS['wpdb'] ?? null;
	$GLOBALS['wpdb'] = new class {
		public $posts = 'wp_posts';
		public $last_error = '';
		public function prepare( $sql, ...$args ) { return str_contains( $sql, 'post_parent = %d' ) ? (string) $args[1] : 'cursor'; }
		public function get_col( $after ) { return '0' === $after ? range( 101, 151 ) : array( 151 ); }
		public function get_results( $query ) { return array( (object) array( 'ID' => 7, 'post_modified_gmt' => '2026-06-30 00:00:01' ) ); }
	};
	maca_index_status();
	$original = array_shift( $GLOBALS['maca_http_response_queue'] );
	$access = array( 'site_id' => 'site_test', 'environment' => 'production', 'enabled' => true, 'generation' => str_repeat( 'b', 32 ), 'native_search' => true );
	$GLOBALS['maca_http_response_queue'][] = static function ( $url, $args ) use ( $original, $access ) {
		$response = $original( $url, $args );
		$data = json_decode( $response['body'], true );
		$data['data']['status'] = 'succeeded';
		$data['data']['result']['media_delivery'] = $access;
		$response['body'] = wp_json_encode( $data );
		return $response;
	};
	$page = array( 'after_source_id' => 0, 'next_after_source_id' => 0, 'has_more' => false );
	$result = array( 'contract_version' => 'site_knowledge_status.v1', 'media_delivery' => $access + $page + array( 'items' => array() ),
		'media_source_page' => $page + array( 'status' => 'complete', 'storage_scope' => 'relational_index', 'observed_at' => gmdate( 'c' ), 'limit' => 100, 'source_ids' => array() ) );
	$GLOBALS['maca_http_response_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'status' => 'succeeded', 'result' => $result ) ) ) );
	$next_page = $GLOBALS['maca_http_response_queue'];
	$b::buffer_recent_public_content();
	maca_assert( Npcink_Cloud_Native_Media_Transport::managed() && $binding['since'] === get_option( 'npcink_cloud_native_media_scope' )['since'], 'Signed status preserves the consent watermark.' );
	$first = get_option( $b::BUFFER_OPTION );
	maca_assert( $prior === $first['prior'] && array( 7 ) === $first['post_ids'], 'Legacy identities remain frozen without blocking managed changes.' );
	$b::handle_attachment_change( 8 );
	$second = get_option( $b::BUFFER_OPTION );
	$b::handle_attachment_change( 7 );
	maca_assert( $first['revisions'][7] === $second['revisions'][7] && $second['revisions'][7] !== get_option( $b::BUFFER_OPTION )['revisions'][7], 'Only an edit of the same ID invalidates its receipt.' );
	maca_add_public_post_fixture( 42 );
	$b::handle_post_status_transition( 'publish', 'draft', get_post( 42 ) );
	$ids = get_option( $b::BUFFER_OPTION )['post_ids'];
	maca_assert( in_array( 150, $ids, true ) && ! in_array( 151, $ids, true ), 'Parent visibility change loads only one bounded page.' );
	$rev = get_option( $b::BUFFER_OPTION )['revisions'][101];
	$b::handle_post_status_transition( 'publish', 'draft', get_post( 42 ) );
	maca_assert( $rev !== get_option( $b::BUFFER_OPTION )['revisions'][101], 'Parent recovery invalidates any in-flight withdrawal.' );
	update_option( 'npcink_cloud_native_article_scope', 'production:' . $b::lifecycle_scope() );
	$GLOBALS['maca_http_response_queue'] = $next_page;
	$b::buffer_recent_public_content();
	maca_assert( in_array( 151, get_option( $b::BUFFER_OPTION )['post_ids'], true ) && ! $GLOBALS['maca_http_response_queue'], 'Hourly reconciliation retains the 51st attachment without another scheduler.' );
	$GLOBALS['wpdb'] = $old_db;
	$GLOBALS['maca_wp_environment_type'] = 'local';
})();

// Production: capture after local consent, never deliver on the strength of that consent.
( static function (): void {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$args = array( 'native_article_change.v1' );
	foreach ( array( 'grant', 'disable', 'private', 'denied', 'switch', 'offline', 'denied_storage', 'missing', 'late', 'storage', 'edit_during_read' ) as $case ) {
		maca_reset_site_knowledge_bridge_state();
		$GLOBALS['maca_wp_environment_type'] = 'production';
		maca_seed_settings( true, 'https://1.1.1.1' );
		$b::register();
		$scope = $b::lifecycle_scope();
		$marks = static fn() => get_option( $b::MAINTENANCE_OPTION, array() )['_lifecycle']['scopes'][ $scope ]['articles'] ?? array();
		maca_add_public_post_fixture( 42 );
		maca_add_public_post_fixture( 43, 'page' );
		$GLOBALS['maca_article_reads'] = array();
		$b::handle_saved_post( 42, get_post( 42 ) );
		$first = $marks()[42] ?? null;
		maca_assert( isset( $first['capture'] ), 'First grant: public edit retained before first status.' );
		$b::handle_saved_post( 42, get_post( 42 ) );
		$b::handle_saved_post( 43, get_post( 43 ) );
		$latest = $marks()[42];
		$b::flush_buffer( $args[0] );
		maca_assert( array( 42 ) === array_keys( $marks() ) && $latest['revision'] > $first['revision'] && ! wp_next_scheduled( $b::FLUSH_HOOK, $args )
			&& ! $GLOBALS['maca_http_requests'] && ! $GLOBALS['maca_article_reads'] && ! str_contains( serialize( $latest ), 'Public content' ), 'First grant: post-only coalescing without dispatch, body or read.' );
		if ( 'private' === $case ) {
			$GLOBALS['maca_posts'][42]->post_status = 'private';
			$b::handle_post_status_transition( 'private', 'publish', get_post( 42 ) );
		} elseif ( 'disable' === $case ) {
			maca_set_site_knowledge_delivery_enabled( false );
			$b::sync_schedule();
			maca_set_site_knowledge_delivery_enabled( true );
			$b::sync_schedule();
		} elseif ( 'switch' === $case ) {
			maca_seed_settings( true, 'https://2.2.2.2' );
			$b::sync_schedule();
			maca_seed_settings( true, 'https://1.1.1.1' );
			$b::sync_schedule();
		} elseif ( 'storage' === $case ) {
			$GLOBALS['maca_option_update_failures']['npcink_cloud_native_article_scope'] = true;
			maca_index_status( 0, 0, 10000, array(), true );
			$b::buffer_recent_public_content();
			unset( $GLOBALS['maca_option_update_failures']['npcink_cloud_native_article_scope'] );
			maca_assert( $latest === $marks()[42] && ! wp_next_scheduled( $b::FLUSH_HOOK, $args ), 'First grant: failed binding cannot promote a marker.' );
		} elseif ( 'edit_during_read' === $case ) {
			maca_index_status( 0, 0, 10000, array(), true );
			$fixture = array_shift( $GLOBALS['maca_http_response_queue'] );
			$GLOBALS['maca_http_response_queue'][] = static function ( $url, $args ) use ( $fixture, $b, $marks, &$latest ) {
				$b::handle_saved_post( 42, get_post( 42 ) );
				maca_assert( $latest['revision'] < $marks()[42]['revision'], 'First grant: edit during status read supersedes the snapshot.' );
				$latest = $marks()[42];
				return $fixture( $url, $args );
			};
			$b::buffer_recent_public_content();
		} elseif ( 'missing' === $case ) {
			maca_index_status();
			$b::buffer_recent_public_content();
			maca_assert( $latest === $marks()[42], 'First grant: missing permission is not explicit denial.' );
		} elseif ( in_array( $case, array( 'denied', 'denied_storage', 'late' ), true ) ) {
			if ( 'denied_storage' === $case ) {
				$GLOBALS['maca_option_update_failures']['npcink_cloud_native_article_scope'] = true;
				$GLOBALS['maca_option_update_failures']['npcink_cloud_native_article_capture'] = true;
			}
			maca_index_status( 0, 0, 10000, array(), true );
			$fixture = array_shift( $GLOBALS['maca_http_response_queue'] );
			$GLOBALS['maca_http_response_queue'][] = static function ( $url, $args ) use ( $fixture, $case, $b ) {
				$response = $fixture( $url, $args );
				if ( 'late' === $case ) {
					maca_set_site_knowledge_delivery_enabled( false );
					$b::sync_schedule();
					maca_set_site_knowledge_delivery_enabled( true );
					$b::sync_schedule();
				} else {
					$data = json_decode( $response['body'], true );
					$data['data']['result']['article_delivery']['enabled'] = false;
					$response['body'] = wp_json_encode( $data );
				}
				return $response;
			};
			$b::buffer_recent_public_content();
			if ( 'denied_storage' === $case ) {
				unset( $GLOBALS['maca_option_update_failures']['npcink_cloud_native_article_scope'], $GLOBALS['maca_option_update_failures']['npcink_cloud_native_article_capture'] );
				maca_assert( ! $marks(), 'First grant: explicit denial cancels the generation even on binding write failure.' );
			}
		} elseif ( 'offline' === $case ) {
			$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'offline' );
			$b::buffer_recent_public_content();
			maca_assert( $latest === $marks()[42], 'First grant: unavailable status is not denial.' );
		}
		maca_index_status( 0, 0, 10000, array(), true );
		$b::buffer_recent_public_content();
		$allowed = in_array( $case, array( 'grant', 'offline', 'missing', 'storage', 'edit_during_read' ), true );
		maca_assert( $allowed === (bool) wp_next_scheduled( $b::FLUSH_HOOK, $args ) && ! $GLOBALS['maca_article_reads']
			&& ( $allowed ? $latest['key'] === $marks()[42]['key'] && ! isset( $marks()[42]['capture'] ) : ! $marks() ), 'First grant: same consent and same site only: ' . $case );
	}
	foreach ( array( 'private', 'password', 'deleted' ) as $case ) {
		maca_reset_site_knowledge_bridge_state();
		$GLOBALS['maca_wp_environment_type'] = 'production';
		maca_seed_settings( true, 'https://1.1.1.1' );
		$b::register();
		maca_add_public_post_fixture( 42 );
		$scope = $b::lifecycle_scope();
		maca_index_status( 0, 0, 10000, array(), true );
		$b::buffer_recent_public_content();
		maca_seed_settings( true, 'https://2.2.2.2' );
		$b::sync_schedule();
		maca_seed_settings( true, 'https://1.1.1.1' );
		$b::sync_schedule();
		$GLOBALS['maca_transients'] = array();
		$old = clone get_post( 42 );
		if ( 'deleted' === $case ) {
			unset( $GLOBALS['maca_posts'][42] );
			$b::handle_deleted_post( 42, $old );
		} elseif ( 'password' === $case ) {
			$GLOBALS['maca_posts'][42]->post_password = 'protected';
			$b::handle_password_added( 42, get_post( 42 ), $old );
		} else {
			$GLOBALS['maca_posts'][42]->post_status = 'private';
			$b::handle_post_status_transition( 'private', 'publish', get_post( 42 ) );
		}
		maca_index_status( 0, 0, 10000, array(), true );
		$b::buffer_recent_public_content();
		$pending = get_option( $b::MAINTENANCE_OPTION, array() )['_lifecycle']['scopes'][ $scope ]['articles'] ?? array();
		maca_assert( array( 42 ) === array_keys( $pending ) && $pending[42]['withdraw'] && wp_next_scheduled( $b::FLUSH_HOOK, $args ), 'Returning to an established site retains one removal: ' . $case );
	}
	unset( $GLOBALS['maca_article_reads'] );
	maca_reset_site_knowledge_bridge_state();
} )();

// Customer WP: only Cloud's same-site production response enables the existing writer.
( static function (): void {
	maca_reset_site_knowledge_bridge_state();
	$GLOBALS['maca_wp_environment_type'] = 'production';
	maca_seed_settings( true, 'https://1.1.1.1' ); // Mock transport, no DNS.
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$runtime = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::class;
	$scope = $b::lifecycle_scope();
	$markers = static fn() => get_option( $b::MAINTENANCE_OPTION, array() )['_lifecycle']['scopes'][ $scope ]['articles'] ?? array();
	maca_add_public_post_fixture( 42 );
	maca_add_public_post_fixture( 43, 'page' );
	$grant = array( 'site_id' => 'site_test', 'environment' => 'production', 'enabled' => true );
	$refresh = static function ( $value, $states = null ) use ( $runtime ) {
		maca_index_status();
		$fixture = array_shift( $GLOBALS['maca_http_response_queue'] );
		array_unshift( $GLOBALS['maca_http_response_queue'], static function ( $url, $args ) use ( $fixture, $value, $states ) {
			$response = $fixture( $url, $args );
			$data = json_decode( $response['body'], true );
			$data['data']['result']['article_delivery'] = $value;
			if ( null !== $states ) { $data['data']['result']['delivery_state'] = $states; }
			$response['body'] = wp_json_encode( $data );
			return $response;
		} );
		$runtime::refresh_status_summary();
	};
	foreach ( array( array( 'environment' => 'development' ), array( 'enabled' => 'true' ), array( 'site_id' => 'other' ) ) as $wrong ) {
		$refresh( $wrong + $grant );
		$b::handle_saved_post( 42, get_post( 42 ) );
		maca_assert( ! $markers() && ! $b::health_snapshot()['article_delivery_enabled'], 'Invalid production grant cannot authorize delivery.' );
	}
	$refresh( array( 'native_search' => true, 'enabled' => false ) + $grant );
	maca_assert( $b::health_snapshot()['article_search_enabled'] && ! $b::health_snapshot()['article_delivery_enabled'], 'Search permission does not grant delivery.' );
	$refresh( array( 'native_search' => true ) + $grant );
	foreach ( $GLOBALS['maca_transients'] as $key => $cached ) {
		if ( ! empty( $cached['article_search'] ) ) {
			$GLOBALS['maca_transients'][ $key ]['fresh_until'] = '2000-01-01 00:00:00 UTC';
		}
	}
	$before = count( $GLOBALS['maca_http_requests'] );
	$hint = $b::health_snapshot();
	maca_assert( $hint['article_search_enabled'] && ! $hint['article_delivery_enabled'] && $before === count( $GLOBALS['maca_http_requests'] ), 'The cached search hint does not authorize stale delivery or cause HTTP.' );
	$refresh( $grant );
	maca_assert( ! $b::health_snapshot()['article_search_enabled'], 'Delivery permission does not grant search.' );
	maca_assert( $b::health_snapshot()['article_delivery_enabled'], 'Same-site production grant needs no manual option.' );
	$GLOBALS['maca_transients'] = array();
	$before = count( $GLOBALS['maca_http_requests'] );
	$b::handle_saved_post( 42, get_post( 42 ) );
	$b::handle_saved_post( 43, get_post( 43 ) );
	$pending = $markers();
	maca_assert( array( 42 ) === array_keys( $pending ) && $before === count( $GLOBALS['maca_http_requests'] ), 'Offline capture is post-only without save-time HTTP.' );
	$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'offline' );
	$b::flush_buffer( 'native_article_change.v1' );
	maca_assert( $markers() === $pending && $before + 1 === count( $GLOBALS['maca_http_requests'] ), 'An unavailable grant keeps the original revision without dispatch.' );
	$refresh( array( 'enabled' => false ) + $grant );
	$before = count( $GLOBALS['maca_http_requests'] );
	$b::flush_buffer( 'native_article_change.v1' );
	maca_assert( $markers() === $pending && $before === count( $GLOBALS['maca_http_requests'] ) && ! $b::health_snapshot()['article_delivery_enabled'], 'Revocation cannot send a retained post.' );
	foreach ( array( 'paused', 'unexpected' ) as $state ) {
		$refresh( $grant, array( 'article' => $state, 'media' => 'ready' ) );
		$before = count( $GLOBALS['maca_http_requests'] );
		$GLOBALS['maca_article_reads'] = array();
		$b::flush_buffer( 'native_article_change.v1' );
		maca_assert( ! $GLOBALS['maca_article_reads'] && $markers() === $pending && $before === count( $GLOBALS['maca_http_requests'] ) && ! $b::health_snapshot()['article_delivery_enabled'], 'Paused or unknown: no body read, request or lost revision.' );
	}
	$refresh( $grant, array( 'article' => 'ready', 'media' => 'unbound' ) );
	$GLOBALS['maca_article_reads'] = array();
	$GLOBALS['maca_article_reply'] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array(
		'id' => 42, 'link' => 'https://example.test/post/', 'type' => 'post', 'status' => 'publish', 'title' => array( 'rendered' => 'Title' ),
		'content' => array( 'protected' => false, 'rendered' => '<p>Visible text</p>' ),
	) ) );
	$GLOBALS['maca_http_response_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'data' => array( 'run_id' => 'production_one', 'status' => 'queued' ) ) ) );
	$b::flush_buffer( 'native_article_change.v1' );
	$request = end( $GLOBALS['maca_http_requests'] );
	$body = json_decode( $request['args']['body'], true );
	maca_assert( 'native_article_change.v1' === ( $body['input']['contract_version'] ?? '' ) && $pending[42]['revision'] === $body['input']['source_revision'] && 1 === count( $GLOBALS['maca_article_reads'] ), 'Recovery uses the original article writer and same revision.' );
	$refresh( $grant, array( 'article' => 'paused', 'media' => 'ready' ) );
	$old = clone get_post( 42 );
	unset( $GLOBALS['maca_posts'][42] );
	$b::handle_deleted_post( 42, $old );
	$GLOBALS['maca_http_response_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'data' => array( 'run_id' => 'withdraw_one', 'status' => 'queued' ) ) ) );
	$b::flush_buffer( 'native_article_change.v1' );
	$request = end( $GLOBALS['maca_http_requests'] );
	$body = json_decode( $request['args']['body'], true );
	maca_assert( array( 42 ) === ( $body['input']['withdrawn_post_ids'] ?? null ) && array() === $body['input']['documents'] && 1 === count( $GLOBALS['maca_article_reads'] ), 'Paid pause still allows free withdrawal without reading the body.' );
	maca_set_site_knowledge_delivery_enabled( false );
	maca_assert( ! $b::health_snapshot()['article_delivery_enabled'], 'Local consent still wins over Cloud eligibility.' );
	unset( $GLOBALS['maca_article_reads'], $GLOBALS['maca_article_reply'] );
	$GLOBALS['maca_wp_environment_type'] = 'local';
	maca_reset_site_knowledge_bridge_state();
} )();

// An incremental article may land before the administrator starts historical delivery.
( static function (): void {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$r = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::class;
	maca_reset_site_knowledge_bridge_state();
	$GLOBALS['maca_wp_environment_type'] = 'production';
	maca_seed_settings( true, 'https://1.1.1.1' );
	maca_add_public_post_fixture( 1 );
	maca_add_public_post_fixture( 2 );
	maca_index_status( 1, 0, 10000, array( 1 ), true );
	maca_assert( $r::refresh_status_summary()['initial_available'], 'Initial: one incremental hit leaves the manual action available.' );
	$before = get_option( $b::MAINTENANCE_OPTION );
	foreach ( array( array( '1' ), array( 3 ), array( 1, 1 ), array( 1, 2 ) ) as $bad ) {
		maca_index_status( 1, 0, 10000, $bad, true );
		maca_assert( is_wp_error( $b::request_manual_index_operation( 'start' ) ) && $before === get_option( $b::MAINTENANCE_OPTION ), 'Initial: malformed or contradictory hits never schedule.' );
	}
	maca_add_public_post_fixture( 3, 'page' );
	maca_add_public_post_fixture( 4 );
	$GLOBALS['maca_posts'][4]->post_password = 'secret';
	maca_index_status( 2, 0, 10000, array( 1, 2 ), true );
	maca_assert( is_wp_error( $b::request_manual_index_operation( 'start' ) ) && ! $r::get_cached_status_summary()['initial_available'], 'Initial: all covered, no plan or action.' );
	maca_index_status( 1, 0, 10000, array( 1 ), true );
	$requests = count( $GLOBALS['maca_http_requests'] );
	$start = $b::request_manual_index_operation( 'start' );
	$scope = get_option( $b::MAINTENANCE_OPTION )['_lifecycle']['scopes'][ $b::lifecycle_scope() ];
	maca_assert( ! is_wp_error( $start ) && array( 2 ) === array_keys( $scope['initial']['ids'] ) && array( 2 ) === array_keys( $scope['articles'] )
		&& is_wp_error( $b::request_manual_index_operation( 'start' ) ) && $requests + 1 === count( $GLOBALS['maca_http_requests'] ), 'Initial: one read, only missing article marked, no submission or second start.' );
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true, 'https://1.1.1.1' );
	$GLOBALS['maca_wp_environment_type'] = 'production';
	foreach ( range( 1, 1002 ) as $id ) { maca_add_public_post_fixture( $id ); }
	maca_index_status( 1001, 0, 10000, range( 1, 1000 ), true );
	maca_assert( $r::refresh_status_summary()['initial_available'], 'Initial: a full first sample cannot hide older candidates.' );
	$before = get_option( $b::MAINTENANCE_OPTION );
	foreach ( array( 'error', 'revoked', 'running', 'unknown', 'changed', 'overflow', 'success' ) as $case ) {
		if ( 'error' === $case ) { $GLOBALS['maca_http_response_queue'][] = new WP_Error( 'offline' ); }
		else {
			maca_index_status( 'changed' === $case ? 1 : ( 'overflow' === $case ? 1000 : 1001 ), 0, 10000,
				array( 1001 ), 'revoked' !== $case,
				in_array( $case, array( 'running', 'unknown' ), true ) ? $case : 'succeeded' );
		}
		maca_index_status( 'overflow' === $case ? 1000 : 1001, 0, 10000, range( 1, 1000 ), true );
		$start = $b::request_manual_index_operation( 'start' );
		if ( 'revoked' === $case ) {
			maca_assert( 1000 === $r::get_cached_status_summary()['article_coverage']['compared_count'] && empty( $r::get_cached_status_summary()['article_delivery'] ) && ! $b::health_snapshot()['article_delivery_enabled'], 'Initial: tail denial removes first-page delivery grant.' );
		}
		if ( 'success' !== $case ) { maca_assert( is_wp_error( $start ) && $before === get_option( $b::MAINTENANCE_OPTION ), 'Initial: no partial plan on ' . $case ); }
	}
	$scope = get_option( $b::MAINTENANCE_OPTION )['_lifecycle']['scopes'][ $b::lifecycle_scope() ];
	maca_assert( ! is_wp_error( $start ) && array( 1002 ) === array_keys( $scope['initial']['ids'] ) && 1000 === $r::get_cached_status_summary()['article_coverage']['compared_count'], 'Initial: tail hits skipped without replacing the main coverage sample.' );
	$GLOBALS['maca_wp_environment_type'] = 'local';
	maca_reset_site_knowledge_bridge_state();
} )();

// The retired selection UI must not weaken the remaining delivery boundary.
( static function (): void {
	$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$actions = Npcink_Cloud_Site_Knowledge_Admin_Actions::class;
	maca_seed_settings( false );
	maca_assert( 'not_verified' === $actions::request_index_operation( 'start' )['code'], 'Start: unverified connections cannot schedule delivery.' );
	maca_seed_settings( true );
	for ( $id = 1; $id <= 5; ++$id ) { maca_add_public_post_fixture( $id ); }
	$GLOBALS['maca_posts'][2]->post_password = 'protected';
	$GLOBALS['maca_posts'][3]->post_status = 'draft';
	$GLOBALS['maca_posts'][5]->post_status = 'private';
	$excluded = array( 'post:4' => array( 'source_type' => 'post', 'source_id' => 4, 'state' => 'excluded' ) );
	$history = array( '_lifecycle' => array( 'scopes' => array( $bridge::lifecycle_scope() => array( 'sources' => $excluded ) ) ) );
	$GLOBALS['maca_options'][ $bridge::MAINTENANCE_OPTION ] = $history;
	foreach ( array( 'exclude', 'restore', 'rebuild', 'delete' ) as $operation ) {
		update_option( 'npcink_cloud_native_article_scope', $bridge::lifecycle_scope() );
		$result = $actions::request_index_operation( $operation );
		maca_assert( 'unsupported_operation' === $result['code']
			&& $history === get_option( $bridge::MAINTENANCE_OPTION ) && ! $GLOBALS['maca_http_requests'], 'Start: reject retired or unconfirmed ' . $operation . ' without touching history or Cloud.' );
	}
	$hook = 'npcink_cloud_addon_site_knowledge_post_types';
	add_filter( $hook, static fn() => array( 'book' ) );
	maca_add_public_post_fixture( 6, 'book' );
	$bridge::handle_saved_post( 6, get_post( 6 ) );
	maca_assert( is_wp_error( $bridge::request_manual_index_operation( 'start' ) ) && ! maca_legacy_full_cursor() && ! $bridge::health_snapshot()['buffer_count'], 'Start: unsupported-only types cannot widen delivery.' );
	add_filter( $hook, static fn() => array( 'book', 'post' ), 11 );
	maca_index_status( 500, 0, 10000, array( 1 ) );
	maca_assert( ! $actions::request_index_operation( 'start' )['ok'] && $history === get_option( $bridge::MAINTENANCE_OPTION ), 'Initial: a stale form cannot resubmit an already indexed selection.' );
	maca_index_status( 0, 23 );
	$result = $actions::request_index_operation( 'start' );
	$ids = array_keys( get_option( $bridge::MAINTENANCE_OPTION )['_lifecycle']['scopes'][ $bridge::lifecycle_scope() ]['initial']['ids'] );
	maca_assert( $result['ok'] && array( 1 ) === $ids && 2 === count( $GLOBALS['maca_http_requests'] ), 'Start: skip excluded, draft, private, protected and unsupported content.' );
} )();

// A password-only edit leaves both statuses published. No pending save is required.
foreach ( array( 'protected', 'restored', 'already_protected', 'draft', 'disabled' ) as $scenario ) {
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( 'disabled' !== $scenario );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::register();
	$hook = $GLOBALS['maca_actions']['post_updated'][10][0];
	maca_assert( 3 === $hook['accepted_args'], 'Password edit: receive both post snapshots.' );
	maca_add_public_post_fixture( 899 );
	$after  = $GLOBALS['maca_posts'][899];
	$before = clone $after;
	if ( 'already_protected' === $scenario ) { $before->post_password = 'existing'; }
	if ( 'draft' === $scenario ) { $before->post_status = 'draft'; }
	$after->post_password = '0';
	$after->post_content  = 'protected-example-sentinel';
	$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$scope = $bridge::lifecycle_scope();
	update_option( 'npcink_cloud_native_article_scope', $scope );
	$hook['callback']( 899, $after, $before );
	$markers = get_option( $bridge::MAINTENANCE_OPTION )['_lifecycle']['scopes'][ $scope ]['articles'] ?? array();
	if ( ! in_array( $scenario, array( 'protected', 'restored' ), true ) ) {
		maca_assert( ! $markers, 'Password edit: no unrelated withdrawal for ' . $scenario );
		continue;
	}
	maca_assert( ! empty( $markers[899]['withdraw'] ) && ! str_contains( wp_json_encode( $markers ), 'protected-example-sentinel' ) && ! get_option( $bridge::BUFFER_OPTION ), 'Password edit: only scoped identity stored.' );
	if ( 'restored' === $scenario ) {
		$GLOBALS['maca_posts'][899] = $before;
		$bridge::flush_buffer( 'native_article_change.v1' );
		maca_assert( ! $GLOBALS['maca_http_requests'], 'Restoration first rotates the stale withdrawal key.' );
	}
	maca_queue_site_knowledge_inline_success();
	$bridge::flush_buffer( 'native_article_change.v1' );
	$wire = $GLOBALS['maca_http_requests'][0]['args']['body'];
	$input = json_decode( $wire, true )['input'];
	maca_assert( false === strpos( $wire, 'protected-example-sentinel' ), 'Password edit: never send protected content.' );
	maca_assert( 'restored' === $scenario
		? array() === $input['withdrawn_post_ids'] && 899 === $input['documents'][0]['post_id']
		: array( 899 ) === $input['withdrawn_post_ids'] && array() === $input['documents'], 'Password edit: latest visibility wins for ' . $scenario );
}

require_once __DIR__ . '/behavior-site-knowledge-typed-presence.php';

foreach ( array( 'post' => 71002, 'page' => 71003 ) as $kind => $fixture_id ) {
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	maca_add_public_post_fixture( $fixture_id, $kind );
	$GLOBALS['maca_posts'][ $fixture_id ]->post_content = '<p>示例 &lt;div&gt;教程&lt;/div&gt;</p><p>token=PRIVATE</p><p>结束 https://example.org/private 138 0013 8000 editor@example.org</p><textarea form="contact">NOT_BODY</textarea><datalist><option>NOT_BODY</option></datalist>';
	$projected = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => $kind, 'source_id' => $fixture_id ) );
	maca_assert( '示例 &lt;div&gt;教程&lt;/div&gt; token=PRIVATE 结束 https://example.org/private 138 0013 8000 editor@example.org' === $projected['content_excerpt'], 'Projected ' . $kind . ': preserve escaped tutorials including example assignments, links and phone numbers.' );
	maca_assert( strlen( $projected['content_excerpt'] ) === $projected['delivery_evidence']['source_bytes'], 'Projection counts only sanitized UTF-8 text.' );
}

foreach ( array( '2026-12-23', '2026-12-24' ) as $date ) {
	maca_add_public_post_fixture( 71004 );
	$body = '<p>活动日期 ' . $date . ' 联系 138 0013 8000 或 1234567 无效 2026-02-31 编号 2026-12-23-99</p>';
	$GLOBALS['maca_posts'][71004]->post_content = $body;
	$ordinary = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => 'post', 'source_id' => 71004 ) );
	maca_assert( strip_tags( $body ) === $ordinary['content_excerpt'], 'Public documents retain distinct calendar dates and public numbers.' );
}

foreach ( array( 'Date: 2026-12-23.', 'Date (2026-12-23)', '2026-12-23 10:30 开始' ) as $dated_text ) {
	$GLOBALS['maca_posts'][71004]->post_content = $dated_text;
	$ordinary = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => 'post', 'source_id' => 71004 ) );
	maca_assert( $dated_text === $ordinary['content_excerpt'], 'Calendar punctuation and time survive projection.' );
}

// The expanded post projection retains a fact at the end and reports its own cap.
maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 71001 );
$GLOBALS['maca_posts'][71001]->post_content = str_repeat( '正文段落。', 1500 ) . '最后的事实是蓝色。';
$long_source = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => 'post', 'source_id' => 71001 ) );
maca_assert( false !== strpos( $long_source['content_excerpt'], '最后的事实是蓝色。' ) && 'wordpress_public_text_bytes.v3' === $long_source['delivery_evidence']['projection_version'] && false === $long_source['delivery_evidence']['truncated'], 'Full text: tail facts and v3 completeness evidence survive delivery.' );
foreach ( array(
	array( str_repeat( 'a', 48000 ), 48000, 48000 ),
	array( str_repeat( 'a', 48001 ), 48000, 48000 ),
	array( str_repeat( '汉', 18000 ), 48000, 16000 ),
	array( str_repeat( 'a', 47999 ) . '汉', 47999, 47999 ),
	array( 'editor@example.test', 19, 19 ),
) as list( $body, $bytes, $chars ) ) {
	$GLOBALS['maca_posts'][71001]->post_content = $body;
	$source = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => 'post', 'source_id' => 71001 ) );
	$counts = $source['delivery_evidence'];
	maca_assert(
		substr( $body, 0, $bytes ) === $source['content_excerpt'] && 1 === preg_match( '//u', $source['content_excerpt'] )
		&& 'wordpress_public_text_bytes.v3' === $counts['projection_version'] && 48000 === $counts['max_bytes']
		&& strlen( $body ) === $counts['source_bytes'] && mb_strlen( $body, 'UTF-8' ) === $counts['source_chars']
		&& $bytes === $counts['delivered_bytes'] && $chars === $counts['delivered_chars']
		&& ( strlen( $body ) > 48000 ) === $counts['truncated'],
		'Full text: the actual public document preserves visible text and reports UTF-8 byte and character boundaries.'
	);
}

( static function () {
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$scope_id = $bridge::lifecycle_scope();
	$article_state = static fn() => get_option( $bridge::MAINTENANCE_OPTION, array() )['_lifecycle']['scopes'][ $scope_id ] ?? array();
	$article_marker = static fn() => $article_state()['articles'][81001] ?? null;
	$bridge::register();
	$channel = array( 'native_article_change.v1' );
	$generic_due = time() - 7200;
	wp_schedule_single_event( $generic_due, $bridge::FLUSH_HOOK );
	$flush_article = static function () use ( $bridge, $channel, $generic_due ) {
		$hook = $bridge::FLUSH_HOOK;
		maca_assert( false !== wp_next_scheduled( $hook, $channel ), 'Native: article wakeup exists independently of overdue generic work.' );
		wp_clear_scheduled_hook( $hook, $channel );
		foreach ( $GLOBALS['maca_actions'][ $hook ][10] as $action ) {
			call_user_func_array( $action['callback'], array_slice( $channel, 0, $action['accepted_args'] ) );
		}
		maca_assert( $generic_due === wp_next_scheduled( $hook ), 'Native: exact article event leaves the generic deadline untouched.' );
	};
	$reply = static fn( $data, $code = 200 ) => array( 'response' => array( 'code' => $code ), 'body' => wp_json_encode( $data ) );
	$queue = static function ( $data, $code = 200 ) use ( $reply ) {
		$GLOBALS['maca_http_response_queue'][] = $reply( array( 'data' => $data ), $code );
	};
	$last_payload = static function () {
		$request = end( $GLOBALS['maca_http_requests'] );
		return json_decode( $request['args']['body'] ?? '{}', true );
	};
	$terminal = static function ( $run, $key, $status = 'succeeded', $error = 'site_knowledge.provider_failed' ) use ( $queue ) {
		$queue( array( 'run_id' => $run, 'site_id' => 'site_test', 'idempotency_key' => $key, 'status' => $status,
			'ability_name' => 'npcink-cloud/site-knowledge-sync', 'contract_version' => 'site_knowledge_sync.v1', 'execution_kind' => 'knowledge',
			'provider_id' => 'site_knowledge', 'model_id' => 'site-knowledge-managed', 'instance_id' => 'cloud-runtime',
			'finished_at' => gmdate( 'c' ), 'error_code' => 'failed' === $status ? $error : '' ) );
	};
	$completion = static function ( $run, $count, $skipped = 0, $cut = 0 ) use ( $queue ) {
		$queue( array( 'run_id' => $run, 'status' => 'succeeded', 'result' => array( 'run_id' => $run, 'contract_version' => 'site_knowledge_sync.v1', 'status' => 'completed',
			'sync' => array( 'sync_mode' => 'refresh', 'accepted_documents' => $count, 'indexed_documents' => 0, 'unchanged_documents' => $count,
				'failed_documents' => 0, 'skipped_documents' => $skipped, 'skipped_due_to_quota' => 0, 'truncated_documents' => $cut, 'deleted_entries' => 0 ) ) ) );
	};
	$GLOBALS['maca_article_reads'] = array();
	maca_add_public_post_fixture( 81001 );
	maca_add_public_post_fixture( 81002, 'page' );
	$article = $GLOBALS['maca_posts'][81001];
	$bridge::handle_saved_post( 81001, $article );
	maca_assert( ! $article_marker() && ! get_option( $bridge::BUFFER_OPTION ), 'No implicit opt-in or fallback writer.' );
	update_option( 'npcink_cloud_native_article_scope', $scope_id );
	$GLOBALS['maca_wp_environment_type'] = 'production';
	$bridge::handle_saved_post( 81001, $article );
	$GLOBALS['maca_wp_environment_type'] = 'local';
	$before_capture = get_option( $bridge::BUFFER_OPTION );
	$bridge::handle_saved_post( 81002, $GLOBALS['maca_posts'][81002] );
	maca_assert( empty( $article_state()['articles'] ), 'Native: production and pages excluded.' );
	$bridge::handle_saved_post( 81001, $article );
	$page = clone $article;
	$page->post_type = 'page';
	$bridge::handle_password_added( 81001, $page, $article );
	maca_assert( true === $article_marker()['withdraw'], 'Native: a published post converted to a page leaves the article index.' );
	$bridge::handle_saved_post( 81001, $article );
	$first = $article_marker();
	$bridge::handle_saved_post( 81001, $article );
	$key = $article_marker()['key'];
	$generic = get_option( $bridge::BUFFER_OPTION );
	maca_assert( $generic === $before_capture, 'A managed publication never registers a second generic delivery.' );
	maca_assert( $first['revision'] < $article_marker()['revision'] && $first['key'] !== $key && 1 === count( $article_state()['articles'] ) && ! $GLOBALS['maca_http_requests'] && ! $GLOBALS['maca_article_reads'], 'Native: repeated saves coalesce with fresh revision, no save-time I/O.' );
	$row = array( 'id' => 81001, 'link' => 'https://example.test/post/', 'type' => 'post', 'status' => 'publish', 'title' => array( 'rendered' => '标题' ),
		'content' => array( 'protected' => false, 'rendered' => '<p>公开</p><div hidden>secret</div><div style="display: none">concealed</div><script>private</script>[hide]X[vip]Y[/vip][/hide] [b2_file id="3"] reader@example.test 13800138000 尾部 api_key=unsafe' ) );
	foreach ( array( new WP_Error( 'tls' ), $reply( $row, 302 ), $reply( array_merge( $row, array( 'id' => 88 ) ) ), $reply( array_replace_recursive( $row, array( 'content' => array( 'protected' => true ) ) ) ) ) as $bad ) {
		$GLOBALS['maca_article_reply'] = $bad;
		$flush_article();
		maca_assert( $article_marker()['key'] === $key && ! $GLOBALS['maca_http_requests'], 'Native: unsafe/unavailable anonymous projection neither discloses nor withdraws.' );
	}
	$GLOBALS['maca_article_reply'] = static function () use ( $article, $reply, $row ) {
		$GLOBALS['uncached_posts'][81001] = clone $article;
		$GLOBALS['uncached_posts'][81001]->post_type = 'page';
		return $reply( $row );
	};
	$flush_article();
	unset( $GLOBALS['uncached_posts'] );
	maca_assert( ! $GLOBALS['maca_http_requests'] && $article_marker()['key'] === $key, 'Native: a post converted to a page during the read cannot send the stale post.' );
	$GLOBALS['maca_article_reply'] = $reply( $row );
	$queue( array( 'run_id' => 'article_one', 'status' => 'queued' ) );
	$flush_article();
	$payload = $last_payload();
	list( $url, $args ) = end( $GLOBALS['maca_article_reads'] );
	maca_assert( rest_url( 'wp/v2/posts' ) . '?context=view&_fields=id,type,status,title,content,link,_links,_embedded&include=81001&per_page=1&_embed=wp:term' === $url && 0 === $args['redirection'] && true === $args['sslverify'] && ! $args['cookies'] && array( 'Cache-Control' => 'no-cache' ) === $args['headers'], 'Native: bounded anonymous HTTPS view without cookies or auth.' );
	$text = '公开 reader@example.test 13800138000 尾部 api_key=unsafe';
	$expected = array( 'index_surface' => 'wordpress_native_articles_v1', 'source_revision' => $article_marker()['revision'], 'sync_mode' => 'refresh', 'post_ids' => array( 81001 ),
		'documents' => array( array( 'post_id' => 81001, 'post_type' => 'post', 'post_status' => 'publish', 'title' => '标题', 'url' => $row['link'],
			'modified_gmt' => $article->post_modified_gmt, 'content_excerpt' => $text, 'delivery_evidence' => array(
				'contract_version' => 'site_knowledge_delivery_evidence.v1', 'projection_version' => 'wordpress_public_text_bytes.v3',
				'length_basis' => 'sanitized_public_text_before_byte_limit', 'source_bytes' => strlen( $text ), 'source_chars' => mb_strlen( $text ),
				'delivered_bytes' => strlen( $text ), 'delivered_chars' => mb_strlen( $text ), 'max_bytes' => 48000, 'truncated' => false,
			), 'taxonomies' => array( 'category' => array(), 'post_tag' => array() ) ) ),
		'withdrawn_post_ids' => array(), 'contract_version' => 'native_article_change.v1', 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false );
	maca_assert( $expected === ( $payload['input'] ?? null ) && 'site_knowledge_sync.v1' === $payload['contract_version'] && 'result_only' === $payload['storage_mode'] && false === $payload['policy']['allow_fallback'] && 0 === $payload['retry_max'], 'Native: exact input includes only anonymous text and bounded v3 metadata; outer contract unchanged.' );
	maca_assert( 'article_one' === $article_state()['dispatches'][ $key ]['run_id'] && $article_marker() && $generic === get_option( $bridge::BUFFER_OPTION ), 'Native: queued is not completion; generic buffer untouched.' );
	$terminal( 'article_one', 'unrelated' );
	$flush_article();
	maca_assert( null !== $article_marker(), 'Native: wrong idempotency key cannot clear a revision.' );
	$terminal( 'article_one', $key );
	$completion( 'article_one', 1, 1 );
	$flush_article();
	maca_assert( null !== $article_marker(), 'Native: incomplete result does not clear a revision.' );
	$terminal( 'article_one', $key );
	$completion( 'article_one', 1 );
	$flush_article();
	maca_assert( ! $article_marker(), 'Native: identity-bound terminal unchanged result confirms completion.' );

	// Initial funding and explicit continuation travel through the same callback as an edit.
	maca_index_status();
	$started = $bridge::request_manual_index_operation( 'start' );
	maca_assert( 1 === $started['last_index_action_selected_count'] && ! maca_legacy_full_cursor() && is_wp_error( $bridge::request_manual_index_operation( 'start' ) ), 'Initial: post only, no separate cursor or overlapping start.' );
	$visitor = $GLOBALS['maca_article_reply'];
	$GLOBALS['maca_article_reply'] = new WP_Error( 'offline' );
	$before_reads = count( $GLOBALS['maca_http_requests'] );
	for ( $attempt = 0; $attempt < 120; ++$attempt ) { $flush_article(); }
	maca_assert( 'delivery_failed' === $bridge::health_snapshot()['index_pause'] && ! $article_marker() && $before_reads === count( $GLOBALS['maca_http_requests'] ), 'Initial: guest read exhaustion visibly pauses without uploading.' );
	$GLOBALS['maca_article_reply'] = $visitor;
	$ordinary_pause = $article_state()['initial']['pause_id'];
	maca_assert( ! is_wp_error( $bridge::request_manual_index_operation( 'resume', $article_state()['initial']['pause_id'] ) ), 'Initial: retry a known unsent item explicitly without switching budget.' );
	$unknown_key = $article_marker()['key'];
	$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'lost' );
	$flush_article();
	$pending = get_option( $bridge::MAINTENANCE_OPTION );
	$pending['_lifecycle']['scopes'][ $scope_id ]['articles'][81001]['polls'] = 119;
	update_option( $bridge::MAINTENANCE_OPTION, $pending );
	$queue( array(), 404 );
	$flush_article();
	$last = end( $GLOBALS['maca_http_requests'] );
	maca_assert( str_ends_with( $last['url'], '/by-idempotency/' . $unknown_key ) && 'receipt_pending' === $bridge::health_snapshot()['index_pause'], 'Initial: lost response only reads original receipt, exhaustion pauses.' );
	maca_assert( ! is_wp_error( $bridge::request_manual_index_operation( 'resume', $article_state()['initial']['pause_id'] ) ) && $unknown_key === $article_marker()['key'], 'Initial: resume receipt lookup without changing identity.' );
	$queue( array( 'run_id' => 'lost_run' ) );
	$terminal( 'lost_run', $unknown_key, 'failed', 'site_knowledge.embedding_invalid' );
	$requests = count( $GLOBALS['maca_http_requests'] );
	$flush_article();
	maca_assert( $requests + 2 === count( $GLOBALS['maca_http_requests'] ) && 'delivery_failed' === $bridge::health_snapshot()['index_pause'] && ! $article_marker(), 'Initial: lookup and verified terminal failure do not resubmit.' );
	maca_assert( ! is_wp_error( $bridge::request_manual_index_operation( 'resume', $article_state()['initial']['pause_id'] ) ) && $unknown_key !== $article_marker()['key'], 'Initial: known terminal failure allows an explicit new attempt.' );
	$capacity_key = $article_marker()['key'];
	$crash = static function () use ( $flush_article, $bridge ) {
		$GLOBALS['maca_http_response_queue'][] = static function () { throw new RuntimeException( 'interrupted' ); };
		try { $flush_article(); } catch ( RuntimeException $e ) {
			maca_assert( 'interrupted' === $e->getMessage() && 'sending' === get_option( $bridge::MAINTENANCE_OPTION )['_lifecycle']['owner']['phase'], 'Initial: interrupted after dispatch, before saving receipt.' );
			return;
		}
		throw new RuntimeException( 'Missing interruption' );
	};
	$crash();
	$queue( array( 'run_id' => 'full_run' ) );
	$terminal( 'full_run', $capacity_key, 'failed', 'site_knowledge.capacity_exhausted' );
	$terminal( 'full_run', $capacity_key, 'failed', 'site_knowledge.capacity_exhausted' );
	$flush_article();
	maca_assert( 'capacity_exhausted' === $bridge::health_snapshot()['index_pause'] && empty( get_option( $bridge::MAINTENANCE_OPTION )['_lifecycle']['owner'] ), 'Initial: confirmed capacity failure releases interrupted owner.' );
	maca_index_status( 10, 0, 10 );
	maca_assert( is_wp_error( $bridge::request_manual_index_operation( 'resume', $article_state()['initial']['pause_id'] ) ) && ! $article_marker(), 'Initial: capacity still full, no restart.' );
	maca_index_status( 9, 0, 10 );
	maca_assert( ! is_wp_error( $bridge::request_manual_index_operation( 'resume', $article_state()['initial']['pause_id'] ) ) && 'admin_start' === $article_marker()['operation_source'], 'Initial: capacity restored, resume original allowance only.' );
	$initial_key = $article_marker()['key'];
	$queue( array( 'run_id' => 'initial_run', 'status' => 'queued' ) );
	$flush_article();
	maca_assert( 'admin_start' === $last_payload()['input']['operation_source'] && 0 === $bridge::health_snapshot()['last_index_action_sent_count'], 'Initial: queued is not completion.' );
	$terminal( 'initial_run', $initial_key, 'failed', 'site_knowledge.index_budget_exhausted' );
	$GLOBALS['wpdb'] = new class {
		public $options = 'options';
		public $calls = 0;
		public function delete() { return 0; }
		public function update( $table, $data, $where ) {
			$name = $where['option_name'];
			if ( 1 === ++$this->calls ) {
				$GLOBALS['maca_options'][ $name ]['_lifecycle']['other_write'] = true;
				return 0;
			}
			if ( serialize( get_option( $name ) ) !== $where['option_value'] ) { return 0; }
			update_option( $name, unserialize( $data['option_value'], array( 'allowed_classes' => false ) ) );
			return 1;
		}
	};
	$flush_article();
	maca_assert( 2 === $GLOBALS['wpdb']->calls && 0 === ( $article_state()['initial']['sent'] ?? -1 ) && isset( $article_state()['initial']['ids'][81001] ), 'Initial: CAS conflict cannot convert budget failure into a confirmed delivery.' );
	unset( $GLOBALS['wpdb'] );
	maca_assert( 'index_budget_exhausted' === $bridge::health_snapshot()['index_pause'] && ! $article_marker() && is_wp_error( $bridge::request_manual_index_operation( 'start' ) ), 'Initial: insufficient budget stops the plan without retrying.' );
	$budget_pause = $bridge::health_snapshot()['index_pause_id'];
	foreach ( array( array( 'continue', '' ), array( 'resume', $ordinary_pause ), array( 'resume', $budget_pause ), array( 'continue_budget', $ordinary_pause ) ) as $old_form ) {
		maca_assert( is_wp_error( $bridge::request_manual_index_operation( ...$old_form ) ) && ! $article_marker(), 'Initial: a stale or ordinary form cannot authorize monthly indexing.' );
	}
	$resumed = $bridge::request_manual_index_operation( 'continue_budget', $budget_pause );
	$new_key = $article_marker()['key'];
	maca_assert( ! is_wp_error( $resumed ) && $new_key !== $initial_key && is_wp_error( $bridge::request_manual_index_operation( 'continue_budget', $budget_pause ) ), 'Initial: one explicit continuation, new revision only after terminal failure.' );
	$long_row = $row;
	$long_row['content']['rendered'] = str_repeat( 'x', 55000 );
	$GLOBALS['maca_article_reply'] = $reply( $long_row );
	$crash();
	maca_assert( 'admin_continue' === $last_payload()['input']['operation_source'] && $article_state()['dispatches'][ $new_key ]['truncated'], 'Initial: signed continuation binds truncation before HTTP.' );
	$queue( array( 'run_id' => 'continued_run' ) );
	$terminal( 'continued_run', $new_key );
	$terminal( 'continued_run', $new_key );
	$completion( 'continued_run', 1 );
	$flush_article();
	maca_assert( $new_key === $article_marker()['key'], 'Initial: incorrect truncation count cannot release the plan.' );
	$terminal( 'continued_run', $new_key );
	$completion( 'continued_run', 1, 0, 1 );
	$flush_article();
	$GLOBALS['maca_article_reply'] = $visitor;
	maca_assert( ! $article_marker() && empty( $article_state()['initial'] ), 'Initial: exact receipt releases the plan.' );

	$reads = count( $GLOBALS['maca_article_reads'] );
	$article->post_status = 'private';
	$bridge::handle_post_status_transition( 'private', 'publish', $article );
	$withdraw_key = $article_marker()['key'];
	$state = get_option( $bridge::MAINTENANCE_OPTION );
	$state['_lifecycle']['scopes'][ $scope_id ]['articles'][81001]['polls'] = 120;
	update_option( $bridge::MAINTENANCE_OPTION, $state );
	$queue( array( 'code' => 'concurrent_limit' ), 429 );
	$flush_article();
	$gone = $expected;
	$gone['source_revision'] = $article_marker()['revision'];
	maca_assert( $gone['source_revision'] > $expected['source_revision'], 'Native: removal supersedes earlier delivery even after acknowledgement.' );
	$gone['documents'] = array();
	$gone['withdrawn_post_ids'] = array( 81001 );
	maca_assert( $gone === $last_payload()['input'] && $withdraw_key === $article_marker()['key'], 'Native: 429 after poll limit retains the exact nine-key ID-only withdrawal.' );
	$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'offline' );
	$flush_article();
	maca_assert( 'uncertain' === $article_state()['dispatches'][ $withdraw_key ]['send_state'] && $withdraw_key === $article_marker()['key'], 'Native: network failure retains withdrawal identity.' );
	$queue( array( 'run_id' => 'article_remove', 'status' => 'queued' ) );
	$flush_article();
	$terminal( 'article_remove', $withdraw_key, 'failed' );
	$flush_article();
	$replacement_key = $article_marker()['key'];
	maca_assert( $gone['source_revision'] < $article_marker()['revision'] && $withdraw_key !== $replacement_key && $article_marker()['withdraw'], 'Native: terminal withdrawal failure rotates the key even at poll limit.' );
	$queue( array( 'run_id' => 'article_remove2', 'status' => 'queued' ) );
	$flush_article();
	$terminal( 'article_remove2', $replacement_key );
	$completion( 'article_remove2', 0 );
	$flush_article();
	maca_assert( ! $article_marker() && empty( $article_state()['sources'] ) && count( $GLOBALS['maca_article_reads'] ) === $reads, 'Native: removal accepts verified zero remaining work, never reads content or sets permanent exclusion.' );
	$article->post_status = 'publish';
	$bridge::handle_post_status_transition( 'publish', 'private', $article );
	$bridge::handle_saved_post( 81001, $article );
	$restored_key = $article_marker()['key'];
	$GLOBALS['maca_article_reply'] = $reply( array_replace_recursive( $row, array( 'title' => array( 'rendered' => str_repeat( '文', 501 ) ), 'content' => array( 'rendered' => str_repeat( '图', 49501 ) ) ) ) );
	$queue( array( 'run_id' => 'article_restore', 'status' => 'queued' ) );
	$flush_article();
	$restored = $last_payload()['input']['documents'][0];
	maca_assert( str_repeat( '文', 66 ) === $restored['title'] && str_repeat( '图', 16000 ) === $restored['content_excerpt'] && $restored['delivery_evidence']['truncated'] && 49501 === $restored['delivery_evidence']['source_chars'], 'A restored document uses the same UTF-8 safe limits and pre-cut evidence.' );
	$terminal( 'article_restore', $restored_key, 'failed' );
	$flush_article();
	$requests = count( $GLOBALS['maca_http_requests'] );
	$flush_article();
	maca_assert( ! empty( $article_marker()['failed'] ) && $requests === count( $GLOBALS['maca_http_requests'] ), 'Native: failed paid refresh is retained, not retried.' );
	$bridge::handle_saved_post( 81001, $article );
	$auto_key = $article_marker()['key'];
	$crash();
	maca_add_public_post_fixture( 81003 );
	get_post( 81003 )->post_status = 'private';
	$bridge::handle_post_status_transition( 'private', 'publish', get_post( 81003 ) );
	$remove_key = $article_state()['articles'][81003]['key'];
	$queue( array( 'run_id' => 'auto_limit' ) );
	$terminal( 'auto_limit', $auto_key, 'failed', 'site_knowledge.index_budget_exhausted' );
	$queue( array( 'run_id' => 'urgent_removal', 'status' => 'queued' ) );
	$terminal( 'auto_limit', $auto_key, 'failed', 'site_knowledge.index_budget_exhausted' );
	$prior_calls = count( $GLOBALS['maca_http_requests'] );
	$flush_article();
	$writes = array_filter( array_slice( $GLOBALS['maca_http_requests'], $prior_calls ), static fn( $request ) => str_ends_with( $request['url'], '/runtime/execute' ) );
	maca_assert( 1 === count( $writes ) && array( 81003 ) === json_decode( reset( $writes )['args']['body'], true )['input']['withdrawn_post_ids']
		&& ! empty( $article_marker()['failed'] ) && empty( get_option( $bridge::MAINTENANCE_OPTION )['_lifecycle']['owner'] ), 'Native: automatic budget failure after crash releases the sender for a withdrawal only.' );
	$terminal( 'urgent_removal', $remove_key );
	$completion( 'urgent_removal', 0 );
	$flush_article();
	maca_assert( ! isset( $article_state()['articles'][81003] ), 'Native: interrupted automatic edit does not strand the withdrawal.' );
	unset( $GLOBALS['maca_posts'][81003] );
	$requests = count( $GLOBALS['maca_http_requests'] );
	$bridge::handle_saved_post( 81001, $article );
	$GLOBALS['maca_article_reply'] = static function () use ( $article, $bridge, $reply, $row ) {
		$before = clone $article;
		$article->post_password = 'protected';
		$bridge::handle_password_added( 81001, $article, $before );
		return $reply( $row );
	};
	$flush_article();
	maca_assert( $article_marker()['withdraw'] && $requests === count( $GLOBALS['maca_http_requests'] ), 'Native: password added during anonymous read fences the old sender.' );
	$queue( array( 'run_id' => 'article_password', 'status' => 'queued' ) );
	$flush_article();
	$gone['source_revision'] = $article_marker()['revision'];
	maca_assert( $gone === $last_payload()['input'], 'Native: password only sends withdrawal ID.' );
	$article->post_password = '';
	$bridge::handle_saved_post( 81001, $article );
	$GLOBALS['maca_article_reply'] = $reply( $row );
	$GLOBALS['maca_http_response_queue'][] = static function () use ( $article, $bridge, $reply ) {
		$article->post_status = 'draft';
		$bridge::handle_post_status_transition( 'draft', 'publish', $article );
		return $reply( array( 'data' => array( 'run_id' => 'old_in_flight', 'status' => 'queued' ) ) );
	};
	$flush_article();
	maca_assert( $article_marker()['withdraw'] && empty( $article_state()['dispatches'] ), 'Native: old acceptance cannot clear a concurrent draft withdrawal.' );
	$article->post_status = 'publish';
	unset( $GLOBALS['maca_posts'][81001] );
	$GLOBALS['maca_actions']['after_delete_post'][10][0]['callback']( 81001, $article );
	$queue( array( 'run_id' => 'article_deleted', 'status' => 'queued' ) );
	$flush_article();
	$gone['source_revision'] = $article_marker()['revision'];
	maca_assert( $gone === $last_payload()['input'] && ! $GLOBALS['maca_http_response_queue'], 'Native: permanent deletion uses the deleted post snapshot, ID only.' );
	$terminal( 'article_deleted', $article_marker()['key'] );
	$completion( 'article_deleted', 0 );
	$flush_article();
	maca_assert( ! $article_marker(), 'Permanent deletion receipt settles before the next update.' );
	// Only the explicitly authorized site can send pages, through the same change hook.
	$state = get_option( $bridge::MAINTENANCE_OPTION );
	$state['_lifecycle']['scopes'][ $scope_id ]['pages'] = true;
	update_option( $bridge::MAINTENANCE_OPTION, $state );
	$bridge::handle_saved_post( 81002, get_post( 81002 ) );
	$page_key = $article_state()['articles'][81002]['key'];
	$GLOBALS['maca_article_reply'] = $reply( array_merge( $row, array( 'id' => 81002, 'type' => 'page', 'link' => 'https://example.test/page/' ) ) );
	$queue( array( 'run_id' => 'page_one', 'status' => 'queued' ) );
	$flush_article();
	$page_input = $last_payload()['input'];
	maca_assert( 'page' === $page_input['documents'][0]['post_type'] && 'https://example.test/page/' === $page_input['documents'][0]['url'] && $generic === get_option( $bridge::BUFFER_OPTION ), 'Page uses the same v3 contract without a second buffer.' );
	$terminal( 'page_one', $page_key );
	$completion( 'page_one', 1 );
	$flush_article();
	maca_assert( empty( $article_state()['articles'][81002] ), 'Verified page receipt clears its marker.' );
	$project = new ReflectionMethod( $bridge, 'article_text' );
	$project->setAccessible( true );
	foreach ( array( 'api_key=EXAMPLE', '密码：示例', 'Authorization: Bearer EXAMPLE', '-----BEGIN PRIVATE KEY-----' ) as $example ) {
		maca_assert( '教程 ' . $example . ' 后文' === $project->invoke( null, '<p>教程</p><p>' . $example . '</p><p hidden>不可见</p><p>后文</p>' ), 'Read the public tutorial, never the hidden paragraph.' );
	}
	maca_assert( 'a b c' === $project->invoke( null, '<p>a</p><pre>b</pre><p>c</p>' ), 'Native: unchanged public text keeps its original spacing.' );
	$sample = '<p>网页上的小人</p><pre><code>&lt;div&gt;示例&lt;/div&gt;</code></pre><script>not text</script><p>安装说明</p>';
	maca_assert( '网页上的小人 &lt;div&gt;示例&lt;/div&gt; 安装说明' === $project->invoke( null, $sample ), 'Native: a literal HTML example is text, not a reason to drop the article.' );
	maca_assert( 'a < b > c' === $project->invoke( null, 'a &lt; b &gt; c' ), 'Native: retain comparison operands.' );
	maca_assert( 'before after' === $project->invoke( null, 'before <input value="not-visible" type="password"><textarea form="other">NO</textarea><select><option>NO</option></select><datalist><option>NO</option></datalist> after' ), 'Do not read actual input values.' );
	maca_assert( 'a&lt;b&&c&gt;d 后文' === $project->invoke( null, '<pre>a&lt;b&amp;&amp;c&gt;d</pre><p>后文</p>' ), 'Native: escape a comparison that would otherwise trip the wire HTML guard.' );
	maca_assert( '模板 &lt;a href="&lt;?php echo 1; ?&gt;"> 后文' === $project->invoke( null, '<pre>模板 &lt;a href="&lt;?php echo 1; ?&gt;"&gt;</pre><p>后文</p>' ), 'Native: a quoted template expression does not suppress later paragraphs.' );
	maca_assert( 'a<b 时，计算 token 数量。后文应当保留。' === $project->invoke( null, 'a&lt;b 时，计算 token 数量。后文应当保留。' ), 'Native: a comparison is not a literal credential tag.' );
	foreach ( array( '&lt;add note="a&gt;b" key="password" value="SYNTHETIC_ONLY"/&gt;', '&lt;password&gt;SYNTHETIC_ONLY&lt;/password&gt;', '&lt;input value="SYNTHETIC_ONLY" type="PASSWORD"&gt;', '&lt;api_key&gt;SYNTHETIC_ONLY&lt;/api_key&gt;' ) as $literal ) {
		maca_assert( str_contains( (string) $project->invoke( null, $sample . $literal ), 'SYNTHETIC_ONLY' ), 'Native: escaped tutorial code is visitor-visible text.' );
	}
	foreach ( array( 'b2_file', 'zrz_file', 'b2_coupon' ) as $tag ) {
		$text = "before [{$tag} id=3 /] visible [{$tag}]not public[/{$tag}] after";
		maca_assert( 'before visible after' === $project->invoke( null, $text ), 'Native: remove the body of paired file and coupon tags.' );
	}
	// Three persistent withdrawal failures cannot monopolize every batch.
	foreach ( array( 81003, 81004, 81005 ) as $id ) {
		maca_add_public_post_fixture( $id );
		$snapshot = $GLOBALS['maca_posts'][ $id ];
		unset( $GLOBALS['maca_posts'][ $id ] );
		$GLOBALS['maca_actions']['after_delete_post'][10][0]['callback']( $id, $snapshot );
		$queue( array(), 429 );
	}
	$flush_article();
	maca_add_public_post_fixture( 81006 );
	$bridge::handle_saved_post( 81006, $GLOBALS['maca_posts'][81006] );
	$GLOBALS['maca_article_reply'] = $reply( array_merge( $row, array( 'id' => 81006 ) ) );
	foreach ( range( 1, 6 ) as $n ) { $queue( array(), 429 ); }
	$flush_article();
	$flush_article();
	maca_assert( $article_state()['articles'][81006]['polls'] > 0, 'Native: a public edit gets a turn despite persistent withdrawals.' );
	unset( $GLOBALS['maca_article_reads'], $GLOBALS['maca_article_reply'] );
} )();

$GLOBALS['wpdb'] = new TypedOptionCAS();
maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 42 );
for ( $post_id = 8000; $post_id <= 8025; $post_id++ ) {
	typed_image( $post_id );
}
update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION,
	array(
		'post_ids' => range( 8000, 8025 ),
		'attempts' => 2,
	),
	false
);
$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'Final bounded attempt failed.' );
$exhausted = Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$exhausted_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
$exhausted_health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert(
	'delivery_failed_retry_scheduled' === (string) ( $exhausted['last_error_code'] ?? '' )
	&& array_merge( range( 8001, 8025 ), array( 8000 ) ) === (array) ( $exhausted_buffer['post_ids'] ?? array() )
	&& 3 === absint( $exhausted_buffer['attempts'] ?? 0 )
	&& $exhausted_buffer['retry_after'] >= time() + HOUR_IN_SECONDS - 1
	&& 0 === absint( $exhausted_health['dropped_count'] ?? 0 ),
	'Behavior: three failed attempts retain all work, rotate the failed batch and schedule hourly recovery without counting drops.'
);

// Fast retries exhausted: no request may bypass the persisted cooldown.
$sync_requests = static function () { return array_values( array_filter( $GLOBALS['maca_http_requests'], static function ( $r ) { return 'npcink-cloud/site-knowledge-sync' === ( json_decode( $r['args']['body'] ?? '{}', true )['ability_name'] ?? '' ); } ) ); };
$http_before = count( $sync_requests() );
for ( $i = 0; $i < 3; $i++ ) { maca_run_site_knowledge_flush(); }
typed_image( 8026 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 8026 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_run_site_knowledge_flush();
$cooling = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert( $http_before === count( $sync_requests() ) && $cooling['retry_after'] === $exhausted_buffer['retry_after'] && in_array( 8026, $cooling['post_ids'], true ), 'Behavior: new edits, reconciliation and extra callbacks retain the cooldown and cannot trigger early delivery HTTP.' );
$cooling['retry_after'] = time() - 1;
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, $cooling );
$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'The site is still offline.' );
maca_run_site_knowledge_flush();
$still_offline = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert( 3 === $still_offline['attempts'] && 27 === count( $still_offline['post_ids'] ) && $still_offline['retry_after'] >= time() + HOUR_IN_SECONDS - 1, 'Behavior: prolonged failure keeps the bounded buffer and resets a single hourly recovery deadline without growing the fast-attempt counter.' );
$still_offline['retry_after'] = time() - 1;
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, $still_offline );
maca_queue_site_knowledge_inline_success( 27 );
maca_run_site_knowledge_flush();
$recovered = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert( 0 === $recovered['attempts'] && 0 === $recovered['retry_after'] && 26 === count( $recovered['post_ids'] ), 'Behavior: successful recovery clears the cooldown and retry counter while preserving the remainder for normal delivery.' );
for ( $i = 0; $i < 26; $i++ ) { maca_run_site_knowledge_flush(); }
maca_assert( ! get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() ), 'Behavior: all retained work is automatically drained after connectivity returns.' );

$GLOBALS['wpdb'] = $previous_reconcile_wpdb;
// Public transport regression: the anonymous response, never the stored body, is authoritative.
( static function () {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	foreach ( array( 601 => 'post', 602 => 'page' ) as $id => $type ) {
		maca_add_public_post_fixture( $id, $type );
		$p = $GLOBALS['maca_posts'][ $id ];
		$p->post_content = $p->post_title = $p->post_excerpt = 'MEMBER_ONLY';
	}
	$GLOBALS['guest_filter'] = static function ( $row ) {
		$row['title']['rendered'] = 'Guest';
		$row['excerpt']['rendered'] = 'HIDDEN';
		$row['content']['rendered'] = '<p>Visible</p><div hidden><span hidden>HIDDEN</span></div><span style="display:none">HIDDEN</span>[hide]HIDDEN[vip]HIDDEN[/vip][/hide]';
		return $row;
	};
	foreach ( array( 601 => 'post', 602 => 'page' ) as $id => $type ) {
		$guest = $b::public_source( array( 'source_type' => $type, 'source_id' => $id ) );
		maca_assert( 'Visible' === $guest['content_excerpt'] && ! str_contains( wp_json_encode( $guest ), 'MEMBER_ONLY' ) && ! str_contains( wp_json_encode( $guest ), 'HIDDEN' ), 'Guest view: only visible rendered fields.' );
	}
	update_option( 'npcink_cloud_native_article_scope', $b::lifecycle_scope() );
	$GLOBALS['guest_filter'] = static function ( $row ) {
		$GLOBALS['uncached_posts'][601] = clone $GLOBALS['maca_posts'][601];
		$GLOBALS['uncached_posts'][601]->post_type = 'page';
		return $row;
	};
	$b::handle_saved_post( 601, get_post( 601 ) );
	$b::flush_buffer( 'native_article_change.v1' );
	unset( $GLOBALS['uncached_posts'] );
	maca_assert( ! $GLOBALS['maca_http_requests'] && 1 === $b::health_snapshot()['buffer_count'], 'Guest view: a post converted to a page during the read keeps its pending change.' );
	foreach ( array( 'id' => 700, 'status' => 'private', 'content' => array( 'protected' => true, 'rendered' => 'private' ) ) as $field => $value ) {
		$GLOBALS['guest_filter'] = static fn( $row ) => array_replace( $row, array( $field => $value ) );
		$b::handle_saved_post( 601, get_post( 601 ) );
		$b::flush_buffer( 'native_article_change.v1' );
		maca_assert( ! $GLOBALS['maca_http_requests'] && 1 === $b::health_snapshot()['buffer_count'], 'Guest view: invalid ' . $field . ' is neither a withdrawal nor a raw fallback.' );
	}
	$GLOBALS['guest_filter'] = static function ( $row ) {
		$row['title']['rendered'] = 'Guest';
		$row['content']['rendered'] = 'Visitor projection';
		return $row;
	};
	$payload = array( 'ability_name' => 'npcink-cloud/site-knowledge-sync', 'contract_version' => 'site_knowledge_sync.v1', 'execution_pattern' => 'whole_run_offload',
		'input' => array( 'contract_version' => 'site_knowledge_sync.v1', 'sync_mode' => 'refresh', 'write_posture' => 'suggestion_only', 'post_ids' => array( 601 ),
			'documents' => array( array( 'post_id' => 601, 'content_excerpt' => 'MEMBER_ONLY', 'content_hash' => 'STORED_HASH' ) ) ) );
	$result = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::dispatch_runtime( $payload );
	maca_assert( is_wp_error( $result ) && ! $GLOBALS['maca_http_requests'], 'Toolbox: reject the retired text writer before reading or transmitting supplied content.' );
	$stale = $b::public_source( array( 'source_type' => 'post', 'source_id' => 601 ) );
	$GLOBALS['guest_filter'] = static fn( $row ) => array_replace( $row, array( 'content' => array( 'protected' => false, 'rendered' => 'Now restricted' ) ) );
	$payload['input']['documents'] = array( $stale );
	maca_assert( is_wp_error( $b::dispatch_mutation( $payload ) ) && ! $GLOBALS['maca_http_requests'], 'Guest view: direct replay of an old snapshot is forbidden.' );
	unset( $GLOBALS['guest_filter'] );
	// A REST denial may use only the target's actual anonymous main-loop output.
	$GLOBALS['guest_permalink'] = home_url( '/?p=601' );
	$GLOBALS['guest_transport'] = static function ( $url, $args ) {
		if ( ! isset( $args['headers']['X-Npcink-Guest-Body'] ) ) {
			return array( 'response' => array( 'code' => $GLOBALS['guest_status'] ), 'body' => '{}' );
		}
		++$GLOBALS['page_reads'];
		$token = $args['headers']['X-Npcink-Guest-Body'];
		if ( $url !== $GLOBALS['guest_permalink'] || $args['cookies'] || $args['redirection'] || ! $args['sslverify'] || isset( $args['headers']['Authorization'] ) || ! preg_match( '/^[a-f0-9]{32}$/D', $token ) ) { throw new RuntimeException( 'Unsafe guest permalink' ); }
		$key = 'npcink-guest:' . $GLOBALS['guest_id'] . ':' . $token;
		$html = "<!--$key--><p>Visitor only</p><div hidden>HIDDEN</div><!--/$key-->";
		return array( 'response' => array( 'code' => 200 ), 'body' => '<title>Guest title</title>Sidebar' . str_repeat( $html, $GLOBALS['copies'] ) . 'Footer' );
	};
	$GLOBALS['copies'] = 1;
	$GLOBALS['page_reads'] = 0;
	$GLOBALS['guest_id'] = 601;
	$read = static fn() => $b::public_source( array( 'source_type' => 'post', 'source_id' => 601 ) );
	foreach ( array( 401, 403, 404, 405, 410 ) as $status ) {
		$GLOBALS['guest_status'] = $status;
		$doc = $read();
		maca_assert( 'Visitor only' === ( $doc['content_excerpt'] ?? null ) && 'Guest title' === $doc['title'] && ! str_contains( wp_json_encode( $doc ), 'MEMBER_ONLY' ), 'Guest fallback: exact anonymous main loop on REST ' . $status );
	}
	$GLOBALS['guest_permalink'] = home_url( '/example-page/' );
	$GLOBALS['guest_id'] = 602;
	maca_assert( null === $read(), 'Guest fallback: wrong object is not proof.' );
	maca_assert( 'Visitor only' === ( $b::public_source( array( 'source_type' => 'page', 'source_id' => 602 ) )['content_excerpt'] ?? null ), 'Guest fallback: pages support pretty permalinks.' );
	$GLOBALS['guest_id'] = 601;
	foreach ( array( 0, 2 ) as $copies ) {
		$GLOBALS['copies'] = $copies;
		maca_assert( null === $read(), 'Guest fallback: missing or ambiguous markers fail closed.' );
	}
	$count = $GLOBALS['page_reads'];
	$GLOBALS['guest_permalink'] = 'https://elsewhere.example.test/';
	maca_assert( null === $read() && $count === $GLOBALS['page_reads'], 'Guest fallback: never follow external permalinks.' );
	$GLOBALS['guest_permalink'] = home_url( '/?p=601' );
	foreach ( array( 200, 302, 429, 500, 503 ) as $status ) {
		$GLOBALS['guest_status'] = $status;
		maca_assert( null === $read() && $count === $GLOBALS['page_reads'], 'Guest fallback: no second read on malformed success, redirect, overload or server failure.' );
	}
	unset( $GLOBALS['guest_transport'], $GLOBALS['guest_permalink'] );
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	update_option( 'npcink_cloud_native_article_scope', $b::lifecycle_scope() );
	maca_add_public_post_fixture( 604 );
	get_post( 604 )->post_status = 'private';
	$b::handle_post_status_transition( 'private', 'publish', get_post( 604 ) );
	for ( $i = 1001; $i <= 1500; $i++ ) {
		maca_add_public_post_fixture( $i );
		$b::handle_saved_post( $i, get_post( $i ) );
	}
	maca_assert( ! empty( get_option( $b::MAINTENANCE_OPTION )['_lifecycle']['scopes'][ $b::lifecycle_scope() ]['articles'][604]['withdraw'] ), 'Overflow: protect a private withdrawal ahead of ordinary edits.' );
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	$scope = $b::lifecycle_scope();
	update_option( 'npcink_cloud_native_article_scope', $scope );
	for ( $i = 1; $i <= 605; ++$i ) { maca_add_public_post_fixture( $i ); }
	maca_index_status();
	$plan = $b::request_manual_index_operation( 'start' );
	maca_assert( 605 === $plan['last_index_action_selected_count'] && 1 === $plan['buffer_count'] && 1 === count( $GLOBALS['maca_http_requests'] ), 'Initial: large plans occupy one marker without visitor reads or Cloud writes.' );
	$state = static fn() => get_option( $b::MAINTENANCE_OPTION )['_lifecycle']['scopes'][ $scope ];
	$head = array_key_first( $state()['articles'] );
	get_post( $head )->post_status = 'private';
	$b::handle_post_status_transition( 'private', 'publish', get_post( $head ) );
	maca_assert( ! isset( $state()['initial']['ids'][ $head ] ) && $state()['articles'][ $head ]['withdraw'] && 2 === count( $state()['articles'] ) && ! isset( $state()['articles'][ $head ]['operation_source'] ), 'Initial: priority withdrawal supersedes a snapshot, no budget intent on removal.' );
	$queued = array_key_last( $state()['initial']['ids'] );
	$b::handle_saved_post( $queued, get_post( $queued ) );
	maca_assert( ! isset( $state()['initial']['ids'][ $queued ] ) && ! isset( $state()['articles'][ $queued ]['operation_source'] ), 'Initial: later edits are not sent again by the plan.' );
	$before = $state();
	$previous_requests = $GLOBALS['maca_http_requests'];
	update_option( 'npcink_cloud_native_article_scope', 'different' );
	$b::flush_buffer( 'native_article_change.v1' );
	maca_assert( $before === $state() && $previous_requests === $GLOBALS['maca_http_requests'], 'Initial: a changed grant cannot dispatch or advance a plan.' );
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	$scope = $b::lifecycle_scope();
	update_option( 'npcink_cloud_native_article_scope', $scope );
	$GLOBALS['maca_wp_environment_type'] = 'local';
	$markers = array();
	for ( $i = 1; $i <= 500; ++$i ) { $markers[ $i ] = array( 'key' => 'article_' . $i, 'revision' => $i, 'withdraw' => false, 'polls' => 120 ); }
	update_option( $b::MAINTENANCE_OPTION, array( '_lifecycle' => array( 'scopes' => array( $scope => array( 'articles' => $markers, 'dispatches' => array(), 'sources' => array(), 'operations' => array() ) ) ) ) );
	maca_add_public_post_fixture( 602 );
	get_post( 602 )->post_status = 'private';
	$b::handle_post_status_transition( 'private', 'publish', get_post( 602 ) );
	$markers = get_option( $b::MAINTENANCE_OPTION )['_lifecycle']['scopes'][ $scope ]['articles'];
	maca_assert( count( $markers ) <= 500 && ! empty( $markers[602]['withdraw'] ), 'Native: exhausted uploads cannot block a new withdrawal.' );
	maca_reset_site_knowledge_bridge_state();
} )();
maca_seed_settings( true );
