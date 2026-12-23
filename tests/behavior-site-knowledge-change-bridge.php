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
		if ( ! isset( $query['include'] ) ) {
			$GLOBALS['maca_article_reads'][] = array( $url, $args );
			$reply = $GLOBALS['maca_article_reply'];
			return is_callable( $reply ) ? $reply() : $reply;
		}
		if ( $args['cookies'] || array( 'Cache-Control' => 'no-cache' ) !== $args['headers'] || $args['redirection'] || ! $args['sslverify'] || 'view' !== $query['context'] ) { throw new RuntimeException( 'Not a visitor request' ); }
		if ( str_contains( $url, '/pages?' ) && ( 'wp:term' !== ( $query['_embed'] ?? '' ) || ! str_contains( $query['_fields'], '_embedded' ) ) ) { throw new RuntimeException( 'Missing public page terms' ); }
		$rows = array();
		foreach ( array_map( 'intval', explode( ',', $query['include'] ) ) as $id ) {
			if ( str_contains( $url, '/comments?' ) ) {
				$c = get_comment( $id );
				foreach ( $GLOBALS['typed_public_comments'] ?? array() as $comments ) {
					foreach ( $comments as $candidate ) { if ( (int) $candidate->comment_ID === $id ) { $c = $candidate; } }
				}
				$row = array( 'id' => $id, 'post' => (int) $c->comment_post_ID, 'status' => 'approved', 'content' => array( 'rendered' => $c->comment_content ), 'link' => 'https://example.test/comment/' . $id );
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

$delivery_text_method = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'bounded_text' );
$delivery_text_method->setAccessible( true );
foreach ( array( str_repeat( 'a', 1800 ), str_repeat( 'a', 1801 ), str_repeat( '汉', 900 ), str_repeat( 'a', 1799 ) . '汉' ) as $delivery_text ) {
	$delivery_counts = array();
	$delivery_arguments = array( $delivery_text, 1800, &$delivery_counts );
	$delivered_text = $delivery_text_method->invokeArgs( null, $delivery_arguments );
	$legacy_text = $delivery_text_method->invoke( null, $delivery_text, 1800 );
	maca_assert(
		$delivered_text === $legacy_text
		&& 1 === preg_match( '//u', $delivered_text )
		&& strlen( $delivered_text ) <= 1800
		&& strlen( $delivery_text ) === $delivery_counts['source_bytes']
		&& preg_match_all( '/./us', $delivery_text ) === $delivery_counts['source_chars']
		&& strlen( $delivered_text ) === $delivery_counts['delivered_bytes']
		&& preg_match_all( '/./us', $delivered_text ) === $delivery_counts['delivered_chars']
		&& ( strlen( $delivery_text ) > 1800 ) === $delivery_counts['truncated'],
		'Behavior: delivery counters preserve the existing byte projection and UTF-8 boundary.'
	);
}
$redacted_delivery_counts = array();
$redacted_delivery_arguments = array( '<p>Public https://example.test/x editor@example.test text</p>', 1800, &$redacted_delivery_counts );
$redacted_delivery_text = $delivery_text_method->invokeArgs( null, $redacted_delivery_arguments );
maca_assert(
	strlen( $redacted_delivery_text ) === $redacted_delivery_counts['source_bytes']
	&& false === $redacted_delivery_counts['truncated']
	&& false === strpos( $redacted_delivery_text, '@' ),
	'Behavior: length evidence measures sanitized public text rather than removed private/contact markup.'
);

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
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_posted(
	101,
	1,
	array( 'comment_post_ID' => 701 )
);
maca_assert(
	array() === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() ),
	'Behavior: Site Knowledge comment bridge is disabled until Cloud settings are configured.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_posted(
	1001,
	1,
	array( 'comment_post_ID' => 7001 )
);
$health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert(
	array() === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() )
	&& false === (bool) ( $health['enabled'] ?? true )
	&& true === (bool) ( $health['configured'] ?? false )
	&& false === (bool) ( $health['verified'] ?? true )
	&& 'unverified' === (string) ( $health['status'] ?? '' ),
	'Behavior: Site Knowledge comment bridge waits for verified Cloud settings before buffering.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_posted(
	102,
	0,
	array( 'comment_post_ID' => 702 )
);
maca_assert(
	array() === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() ),
	'Behavior: Site Knowledge comment bridge ignores unapproved new comments.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_posted(
	103,
	1,
	array( 'comment_post_ID' => 703 )
);
$buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
$status = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array() );
$health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert(
	is_array( $buffer )
	&& array( 703 ) === array_map( 'absint', (array) ( $buffer['post_ids'] ?? array() ) )
	&& 703 === absint( $status['last_post_id'] ?? 0 )
	&& 1 === absint( $status['buffer_count'] ?? 0 )
	&& 1 === absint( $health['buffer_count'] ?? 0 )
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
	&& 'queued' === (string) ( $health['status'] ?? '' )
	&& false === (bool) ( $health['legacy_toolbox_fallback'] ?? true )
	&& false !== wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ),
	'Behavior: approved new comment data buffers the parent post for suggestion-only Site Knowledge refresh.'
);

$buffer_writes = absint( $GLOBALS['maca_option_update_counts'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION ] ?? 0 );
$status_writes = absint( $GLOBALS['maca_option_update_counts'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION ] ?? 0 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_posted(
	103,
	1,
	array( 'comment_post_ID' => 703 )
);
maca_assert(
	$buffer_writes === absint( $GLOBALS['maca_option_update_counts'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION ] ?? 0 )
	&& $status_writes === absint( $GLOBALS['maca_option_update_counts'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION ] ?? 0 ),
	'Behavior: duplicate Site Knowledge changes do not rewrite buffer or status options.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
$GLOBALS['maca_comments'][104] = (object) array(
	'comment_ID'      => 104,
	'comment_post_ID' => 704,
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_posted( 104, 1, null );
$buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
$status = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array() );
maca_assert(
	is_array( $buffer )
	&& array( 704 ) === array_map( 'absint', (array) ( $buffer['post_ids'] ?? array() ) )
	&& 704 === absint( $status['last_post_id'] ?? 0 ),
	'Behavior: approved new comment fallback lookup buffers the parent post.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_status_transition(
	'approved',
	'hold',
	(object) array( 'comment_post_ID' => 705 )
);
$buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert(
	is_array( $buffer )
	&& array( 705 ) === array_map( 'absint', (array) ( $buffer['post_ids'] ?? array() ) ),
	'Behavior: comment approval transition buffers the parent post.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
$GLOBALS['maca_comments'][105] = (object) array(
	'comment_ID'       => 105,
	'comment_post_ID'  => 715,
	'comment_approved' => '0',
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_edited_comment( 105, array( 'comment_post_ID' => 715 ) );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_edited_comment( 999, array( 'comment_post_ID' => 799 ) );
maca_assert(
	array() === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() ),
	'Behavior: unapproved or unavailable comments cannot trigger an edited-comment refresh.'
);

$GLOBALS['maca_comments'][106] = (object) array(
	'comment_ID'       => 106,
	'comment_post_ID'  => 716,
	'comment_approved' => '1',
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_edited_comment( 106, null );
$buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert(
	array( 716 ) === array_map( 'absint', (array) ( $buffer['post_ids'] ?? array() ) ),
	'Behavior: approved comment edits refresh their public parent post.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
$GLOBALS['maca_comments'][107] = (object) array(
	'comment_ID'       => 107,
	'comment_post_ID'  => 717,
	'comment_approved' => '1',
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::capture_comment_removal_context( 107 );
unset( $GLOBALS['maca_comments'][107] );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_removed_comment( 107 );
$buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert(
	array( 717 ) === array_map( 'absint', (array) ( $buffer['post_ids'] ?? array() ) ),
	'Behavior: approved comment deletion uses the captured pre-delete parent and approval state.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
$GLOBALS['maca_comments'][108] = (object) array(
	'comment_ID'       => 108,
	'comment_post_ID'  => 718,
	'comment_approved' => 'spam',
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::capture_comment_removal_context( 108 );
unset( $GLOBALS['maca_comments'][108] );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_removed_comment( 108 );
maca_assert(
	array() === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() ),
	'Behavior: deleting a non-public comment does not refresh Site Knowledge.'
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
	$snapshot = $GLOBALS['maca_posts'][ $id ];
	unset( $GLOBALS['maca_posts'][ $id ] );
	$removed( $id, $snapshot );
}
$buffer = get_option( $bridge::BUFFER_OPTION, array() );
maca_assert( $ids === $buffer['post_ids'], 'Deletion: only previously public posts and pages with matching snapshots enter the buffer.' );
$bridge::flush_buffer( 'native_article_change.v1' );
maca_assert( $buffer === get_option( $bridge::BUFFER_OPTION ) && empty( $GLOBALS['maca_http_requests'] ), 'Deletion: native wake cannot acknowledge ordinary removals.' );
maca_queue_site_knowledge_inline_success();
$bridge::flush_buffer();
$input = json_decode( $GLOBALS['maca_http_requests'][0]['args']['body'], true )['input'];
maca_assert( 1 === count( $GLOBALS['maca_http_requests'] ) && $ids === $input['withdrawn_post_ids'] && empty( $input['documents'] ) && empty( $input['media_items'] ) && empty( $input['comments'] ), 'Deletion: send only the three withdrawals without content.' );
maca_assert( empty( get_option( $bridge::BUFFER_OPTION, array() )['post_ids'] ), 'Deletion: inline success drains the acknowledged batch.' );

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_set_site_knowledge_delivery_enabled( false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_posted(
	106,
	1,
	array( 'comment_post_ID' => 706 )
);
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
		$base = 'SELECT ID, post_modified_gmt FROM wp_posts WHERE post_status IN (%s, %s) AND post_type IN (%s, %s, %s)';
		$tail = ' ORDER BY post_modified_gmt ASC, ID ASC LIMIT %d';
		$cursor = ' AND (post_modified_gmt > %s OR (post_modified_gmt = %s AND ID > %d))';
		if ( ! in_array( $sql, array( $base . $tail, $base . $cursor . $tail ), true )
			|| count( $params ) !== substr_count( $sql, '%s' ) + substr_count( $sql, '%d' )
			|| array( 'publish', 'inherit', 'post', 'page', 'attachment' ) !== array_slice( $params, 0, 5 )
			|| 50 !== end( $params )
			|| ( 9 === count( $params ) && ( $params[5] !== $params[6] || ! is_int( $params[7] ) ) ) ) {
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
		$cursor = 9 === count( $this->params ) ? array( $this->params[5], $this->params[7] ) : array( '', 0 );
		$rows = array_filter( $GLOBALS['maca_posts'], static function ( object $row ) use ( $cursor ): bool {
			return in_array( $row->post_status, array( 'publish', 'inherit' ), true )
				&& in_array( $row->post_type, array( 'post', 'page', 'attachment' ), true )
				&& array( $row->post_modified_gmt, $row->ID ) > $cursor;
		} );
		usort( $rows, static fn ( object $a, object $b ): int => array( $a->post_modified_gmt, $a->ID ) <=> array( $b->post_modified_gmt, $b->ID ) );
		return array_map( static fn ( object $row ): object => (object) array( 'ID' => $row->ID, 'post_modified_gmt' => $row->post_modified_gmt ), array_slice( $rows, 0, 50 ) );
	}
};
$GLOBALS['wpdb'] = $reconcile_wpdb;

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 710 );
maca_add_public_post_fixture( 711 );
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
foreach ( array( 282641 => 'page', 282639 => 'post' ) as $post_id => $type ) {
	maca_add_public_post_fixture( $post_id, $type );
	$GLOBALS['maca_posts'][ $post_id ]->post_modified_gmt = '2026-10-16 12:17:16';
}
Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
maca_assert(
	array( 282639, 282641 ) === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION )['post_ids']
	&& 282641 === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILIATION_OPTION )['post_id'],
	'Behavior: the two missed post/page fixtures are retained after an empty scan despite a newer delivery timestamp.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 710 );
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
	maca_add_public_post_fixture( $post_id );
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
	maca_add_public_post_fixture( $post_id );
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
maca_add_public_post_fixture( 710 );
maca_add_public_post_fixture( 711 );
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
	maca_add_public_post_fixture( $post_id );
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
maca_add_public_post_fixture( 800 );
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
$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array() ) ),
);
$single_refresh = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 706 );
$single_refresh_body = json_decode( (string) ( $GLOBALS['maca_http_requests'][0]['args']['body'] ?? '' ), true );
maca_assert(
	is_array( $single_refresh )
	&& array( 706 ) === ( $single_refresh_body['input']['post_ids'] ?? array() )
	&& 'article_refresh' === (string) ( $single_refresh_body['input']['operation_source'] ?? '' )
	&& 1 === count( (array) ( $single_refresh_body['input']['documents'] ?? array() ) ),
	'Behavior: single-article refresh sends exactly one currently public document through the existing transport.'
);

$GLOBALS['maca_posts'][706]->post_status = 'draft';
$request_count_before_draft = count( $GLOBALS['maca_http_requests'] );
$draft_refresh = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 706 );
maca_assert(
	is_wp_error( $draft_refresh )
	&& 'cloud_site_knowledge_article_not_public' === $draft_refresh->get_error_code()
	&& $request_count_before_draft === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: single-article refresh rejects non-public content without Cloud traffic.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 1708 );
$GLOBALS['maca_posts'][1708]->post_status = 'trash';
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_post_status_transition( 'trash', 'publish', $GLOBALS['maca_posts'][1708] );
$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'Uncertain first withdrawal.' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
foreach ( array( 'trash', 'publish', 'trash' ) as $revision => $status ) {
	$old_status = $GLOBALS['maca_posts'][1708]->post_status;
	$GLOBALS['maca_posts'][1708]->post_status = $status;
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_post_status_transition( $status, $old_status, $GLOBALS['maca_posts'][1708] );
	$GLOBALS['maca_http_response_queue'][] = array(
		'response' => array( 'code' => 200 ),
		'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'run_id' => 'run_repeat_' . $revision ) ) ),
	);
	Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
}
$repeat_posts = array_values( array_filter( $GLOBALS['maca_http_requests'], static fn( array $request ): bool => 'POST' === ( $request['args']['method'] ?? '' ) ) );
$repeat_keys = array_map( static fn( array $request ): string => $request['args']['headers']['Idempotency-Key'] ?? '', $repeat_posts );
maca_assert(
	4 === count( $repeat_posts ) && $repeat_keys[0] === $repeat_keys[1] && $repeat_keys[1] !== $repeat_keys[3],
	'Behavior: uncertain withdrawal retries retain their key, but restore then withdraw creates a new delivery even with identical bytes.'
);
$first_withdrawal = json_decode( $repeat_posts[1]['args']['body'], true );
$last_withdrawal = json_decode( $repeat_posts[3]['args']['body'], true );
maca_assert( $first_withdrawal === $last_withdrawal, 'Behavior: repeat-withdrawal identity does not modify the Cloud content contract.' );

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 708 );
update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION,
	array(
		'post_ids' => array( 708 ),
		'attempts' => 0,
	),
	false
);
$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'Connection outcome was uncertain.' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$first_change_key = (string) ( $GLOBALS['maca_http_requests'][0]['args']['headers']['Idempotency-Key'] ?? '' );
maca_add_public_post_fixture( 709 );
$GLOBALS['maca_http_response_queue'][] = static function ( string $url, array $args ): array {
	unset( $url, $args );
	$GLOBALS['maca_posts'][708]->post_content = 'Changed while the original Site Knowledge payload was in flight.';
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( 708, $GLOBALS['maca_posts'][708] );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( 709, $GLOBALS['maca_posts'][709] );

	return array(
		'response' => array( 'code' => 200 ),
		'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array() ) ),
	);
};
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$retry_change_key = (string) ( $GLOBALS['maca_http_requests'][1]['args']['headers']['Idempotency-Key'] ?? '' );
$change_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert(
	'' !== $first_change_key
	&& $first_change_key === $retry_change_key
	&& array( 708, 709 ) === (array) ( $change_buffer['post_ids'] ?? array() ),
	'Behavior: an uncertain Site Knowledge retry preserves same-id content changes and new ids buffered during HTTP.'
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$changed_payload_key = (string) ( $GLOBALS['maca_http_requests'][2]['args']['headers']['Idempotency-Key'] ?? '' );
$change_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert(
	$changed_payload_key !== $retry_change_key
	&& array() === (array) ( $change_buffer['post_ids'] ?? array() ),
	'Behavior: changed Site Knowledge content receives a new key and clears only after that version is delivered.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
for ( $post_id = 8000; $post_id <= 8025; $post_id++ ) {
	maca_add_public_post_fixture( $post_id );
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
	&& array_merge( range( 8004, 8025 ), range( 8000, 8003 ) ) === (array) ( $exhausted_buffer['post_ids'] ?? array() )
	&& 3 === absint( $exhausted_buffer['attempts'] ?? 0 )
	&& $exhausted_buffer['retry_after'] >= time() + HOUR_IN_SECONDS - 1
	&& 0 === absint( $exhausted_health['dropped_count'] ?? 0 ),
	'Behavior: three failed attempts retain all work, rotate the failed batch and schedule hourly recovery without counting drops.'
);

// Fast retries exhausted: no request may bypass the persisted cooldown.
$sync_requests = static function () { return array_values( array_filter( $GLOBALS['maca_http_requests'], static function ( $r ) { return 'npcink-cloud/site-knowledge-sync' === ( json_decode( $r['args']['body'] ?? '{}', true )['ability_name'] ?? '' ); } ) ); };
$http_before = count( $sync_requests() );
for ( $i = 0; $i < 3; $i++ ) { maca_run_site_knowledge_flush(); }
maca_add_public_post_fixture( 8026 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( 8026, $GLOBALS['maca_posts'][8026] );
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
maca_queue_site_knowledge_inline_success( 7 );
maca_run_site_knowledge_flush();
$recovered = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert( 0 === $recovered['attempts'] && 0 === $recovered['retry_after'] && 23 === count( $recovered['post_ids'] ), 'Behavior: successful recovery clears the cooldown and retry counter while preserving the remainder for normal delivery.' );
for ( $i = 0; $i < 6; $i++ ) { maca_run_site_knowledge_flush(); }
maca_assert( ! get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() ), 'Behavior: all retained work is automatically drained after connectivity returns.' );

// Deleted comment identities cannot be rediscovered by a published-post scan.
maca_reset_site_knowledge_bridge_state(); maca_seed_settings( true ); maca_add_public_post_fixture( 42 );
$GLOBALS['maca_comments'][501] = (object) array( 'comment_ID' => 501, 'comment_post_ID' => 42, 'comment_approved' => '1', 'comment_content' => 'A public comment' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::capture_comment_removal_context( 501 );
unset( $GLOBALS['maca_comments'][501] );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_removed_comment( 501 );
$notification = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION );
for ( $i = 0; $i < 3; $i++ ) { $GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'Lost acceptance response.' ); maca_run_site_knowledge_flush(); }
$pending_comment = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION );
maca_assert( $notification['comment_changes'] === $pending_comment['comment_changes'] && $notification['delivery_id'] === $pending_comment['delivery_id'], 'Behavior: retry exhaustion retains deleted-comment identity, revision and delivery identity.' );
$http_before = count( $GLOBALS['maca_http_requests'] );
maca_set_site_knowledge_delivery_enabled( false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule();
$pending_comment['retry_after'] = time() - 1;
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, $pending_comment );
maca_run_site_knowledge_flush();
maca_assert( $http_before === count( $GLOBALS['maca_http_requests'] ) && $pending_comment === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION ) && false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ), 'Behavior: consent-off keeps exhausted work durable without delivering or waking ordinary retries.' );
maca_set_site_knowledge_delivery_enabled( true ); Npcink_Cloud_Site_Knowledge_Change_Bridge::resume_pending_delivery();
maca_queue_site_knowledge_inline_success(); maca_run_site_knowledge_flush();
$sent = array_values( array_filter( $GLOBALS['maca_http_requests'], static function ( $request ) { return 'POST' === $request['args']['method']; } ) );
$first = reset( $sent ); $last = end( $sent ); $last_payload = json_decode( $last['args']['body'], true );
maca_assert( $first['args']['headers']['Idempotency-Key'] === $last['args']['headers']['Idempotency-Key'] && array( 501 ) === $last_payload['input']['withdrawn_comment_ids'] && ! get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() ), 'Behavior: recovery replays the exact uncertain key, withdraws the deleted comment and clears only after acceptance.' );

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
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
	&& 'cloud_site_knowledge_delivery_disabled' === $disabled_start->get_error_code()
	&& array() === $GLOBALS['maca_http_requests'],
	'Behavior: disabled Site Knowledge delivery consent blocks administrator start indexing transport.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_set_site_knowledge_delivery_enabled( false );
maca_add_public_post_fixture( 751 );
$disabled_rebuild = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
maca_assert(
	is_wp_error( $disabled_rebuild )
	&& 'cloud_site_knowledge_delivery_disabled' === $disabled_rebuild->get_error_code()
	&& array() === $GLOBALS['maca_http_requests'],
	'Behavior: disabled Site Knowledge delivery consent blocks administrator rebuild transport.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_set_site_knowledge_delivery_enabled( false );
$disabled_delete_status = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'delete' );
$disabled_delete_request = $GLOBALS['maca_http_requests'][0] ?? array();
$disabled_delete_body = json_decode( (string) ( $disabled_delete_request['args']['body'] ?? '' ), true );
$disabled_delete_body = is_array( $disabled_delete_body ) ? $disabled_delete_body : array();
maca_assert(
	is_array( $disabled_delete_status )
	&& 'delete' === (string) ( $disabled_delete_body['input']['sync_mode'] ?? '' )
	&& 'admin_delete' === (string) ( $disabled_delete_body['input']['operation_source'] ?? '' ),
	'Behavior: disabled Site Knowledge delivery consent still allows explicit delete index cleanup.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 801 );
maca_add_public_post_fixture( 802, 'page' );
$GLOBALS['maca_post_terms'][801] = array(
	'category' => array( 'Cloud Runtime', 'WordPress AI' ),
	'post_tag' => array( 'Site Knowledge', 'Writing' ),
);
update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION,
	array_merge(
		get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array() ),
		array( 'dropped_count' => 7, 'last_dropped_at' => gmdate( 'c' ) )
	),
	false
);
$drop_clearing_status = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
maca_queue_site_knowledge_inline_success();
$drop_clearing_final_status = maca_run_site_knowledge_flush();
maca_assert(
	is_array( $drop_clearing_status )
	&& 'completed' === (string) ( $drop_clearing_final_status['last_index_action_status'] ?? '' )
	&& 0 === absint( $drop_clearing_final_status['dropped_count'] ?? 0 )
	&& '' === (string) ( $drop_clearing_final_status['last_dropped_at'] ?? 'kept' ),
	'Behavior: a completed full-index delivery clears the dropped-change attention fact because all public content was re-sent.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
require_once MACA_TEST_ROOT . '/includes/class-cloud-site-knowledge-admin-actions.php';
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
		$retired = in_array( $operation, array( 'exclude', 'restore' ), true );
		$result = $actions::request_index_operation( $operation, $retired ? $operation : 'wrong' );
		maca_assert( ( $retired ? 'unsupported_operation' : 'confirmation_required' ) === $result['code']
			&& $history === get_option( $bridge::MAINTENANCE_OPTION ) && ! $GLOBALS['maca_http_requests'], 'Start: reject retired or unconfirmed ' . $operation . ' without touching history or Cloud.' );
	}
	$hook = 'npcink_cloud_addon_site_knowledge_post_types';
	add_filter( $hook, static fn() => array( 'book' ) );
	maca_add_public_post_fixture( 6, 'book' );
	$bridge::handle_saved_post( 6, get_post( 6 ) );
	$bridge::handle_comment_posted( 91, 1, array( 'comment_post_ID' => 6 ) );
	maca_assert( is_wp_error( $bridge::request_manual_index_operation( 'start' ) ) && ! maca_legacy_full_cursor() && ! $bridge::health_snapshot()['buffer_count'], 'Start: unsupported-only types cannot widen delivery.' );
	add_filter( $hook, static fn() => array( 'book', 'post' ), 11 );
	$result = $actions::request_index_operation( 'start' );
	$ids = array_column( array_merge( ...maca_legacy_full_cursor()['typed_batches'] ), 'source_id' );
	maca_assert( $result['ok'] && array( 1 ) === $ids && ! $GLOBALS['maca_http_requests'], 'Start: skip excluded, draft, private, protected and unsupported content.' );
} )();

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
for ( $post_id = 9001; $post_id <= 9201; $post_id++ ) {
	maca_add_public_post_fixture( $post_id );
	$GLOBALS['maca_posts'][ $post_id ]->post_modified_gmt = '2020-01-01 00:00:00';
}
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array( 'dropped_count' => 11, 'last_dropped_at' => gmdate( 'c' ) ), false );
$recovery = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
$repeated_recovery = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	'refresh_scheduled' === $recovery['code'] && 201 === $recovery['selected_count']
	&& 'refresh_in_progress' === $repeated_recovery['code']
	&& array() === $GLOBALS['maca_http_requests']
	&& 11 === Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['dropped_count'],
	'Behavior: the recovery button selects old public content across batches, retains dropped facts, and avoids duplicate requests.'
);
maca_queue_site_knowledge_inline_success( 51 );
$first_recovery_batch = maca_run_site_knowledge_flush();
maca_assert( 12 === $first_recovery_batch['last_index_action_sent_count'] && wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ) <= time() + 10, 'Start: progress follows the merged first slice and a fast read shortens the next delay.' );
for ( $i = 1; $i < 51 && maca_legacy_full_cursor(); $i++ ) { $final_recovery_batch = maca_run_site_knowledge_flush(); }
$recovery_body = json_decode( (string) $GLOBALS['maca_http_requests'][0]['args']['body'], true );
maca_assert(
	11 === $first_recovery_batch['dropped_count']
	&& 0 === $final_recovery_batch['dropped_count']
	&& 'completed' === $final_recovery_batch['last_index_action_status']
	&& 'refresh' === $recovery_body['input']['sync_mode']
	&& 11 === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: recovery re-sends existing public content without rebuilding or deleting, clearing historical warnings only after the final batch.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 803 );
update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION,
	array_merge(
		get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array() ),
		array( 'dropped_count' => 5, 'last_dropped_at' => gmdate( 'c' ) )
	),
	false
);
$preserving_health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert(
	5 === absint( $preserving_health['dropped_count'] ?? 0 )
	&& '' !== (string) ( $preserving_health['last_dropped_at'] ?? '' ),
	'Behavior: the dropped-change attention fact survives reads until a full-index delivery completes.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 801 );
maca_add_public_post_fixture( 802, 'page' );
$GLOBALS['maca_post_terms'][801] = array(
	'category' => array( 'Cloud Runtime', 'WordPress AI' ),
	'post_tag' => array( 'Site Knowledge', 'Writing' ),
);
$start_status = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$start_http_after_queue = count( $GLOBALS['maca_http_requests'] );
$start_cursor = maca_legacy_full_cursor();
$start_health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_queue_site_knowledge_inline_success();
maca_run_site_knowledge_flush();
$start_request = $GLOBALS['maca_http_requests'][0] ?? array();
$start_body = json_decode( (string) ( $start_request['args']['body'] ?? '' ), true );
$start_body = is_array( $start_body ) ? $start_body : array();
$start_documents = (array) ( $start_body['input']['documents'] ?? array() );
$first_start_document = is_array( $start_documents[0] ?? null ) ? $start_documents[0] : array();
maca_assert(
	is_array( $start_status )
	&& 0 === $start_http_after_queue
	&& 'queued' === (string) ( $start_cursor['status'] ?? '' )
	&& 'start' === (string) ( $start_cursor['operation'] ?? '' )
	&& 'admin_start' === (string) ( $start_cursor['operation_source'] ?? '' )
	&& 1 === absint( $start_cursor['batch_count'] ?? 0 )
	&& 'queued' === (string) ( $start_health['status'] ?? '' )
	&& 'queued' === (string) ( $start_health['maintenance_status'] ?? '' )
	&& false !== strpos( (string) ( $start_request['url'] ?? '' ), '/v1/runtime/execute' )
	&& 'refresh' === (string) ( $start_body['input']['sync_mode'] ?? '' )
	&& 'admin_start' === (string) ( $start_body['input']['operation_source'] ?? '' )
	&& 2 === count( $start_documents )
	&& 'publish' === (string) ( $first_start_document['post_status'] ?? '' )
	&& 'Public content for Site Knowledge 801' === (string) ( $first_start_document['content_excerpt'] ?? '' )
	&& array( 'Cloud Runtime', 'WordPress AI' ) === (array) ( $first_start_document['taxonomies']['category'] ?? array() )
	&& array( 'Site Knowledge', 'Writing' ) === (array) ( $first_start_document['taxonomies']['post_tag'] ?? array() )
	&& ! array_key_exists( 'status', $first_start_document )
	&& ! array_key_exists( 'body', $first_start_document )
	&& ! array_key_exists( 'comments', $first_start_document )
	&& 'start' === (string) ( $start_status['last_index_action'] ?? '' )
	&& 'queued' === (string) ( $start_status['last_index_action_status'] ?? '' )
	&& 2 === absint( $start_status['last_index_action_selected_count'] ?? 0 )
	&& 0 === absint( $start_status['last_index_action_sent_count'] ?? 99 )
	&& array() === maca_legacy_full_cursor(),
	'Behavior: administrator start queues zero-HTTP bounded delivery, then sends the canonical public document contract through Cron.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 901 );
$rebuild_status = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
$rebuild_http_after_queue = count( $GLOBALS['maca_http_requests'] );
maca_queue_site_knowledge_inline_success();
maca_run_site_knowledge_flush();
$rebuild_request = $GLOBALS['maca_http_requests'][0] ?? array();
$rebuild_body = json_decode( (string) ( $rebuild_request['args']['body'] ?? '' ), true );
$rebuild_body = is_array( $rebuild_body ) ? $rebuild_body : array();
maca_assert(
	is_array( $rebuild_status )
	&& 0 === $rebuild_http_after_queue
	&& 'rebuild' === (string) ( $rebuild_body['input']['sync_mode'] ?? '' )
	&& 'admin_rebuild' === (string) ( $rebuild_body['input']['operation_source'] ?? '' )
	&& 'suggestion_only' === (string) ( $rebuild_body['input']['write_posture'] ?? '' )
	&& false === (bool) ( $rebuild_body['input']['direct_wordpress_write'] ?? true )
	&& 'rebuild' === (string) ( $rebuild_status['last_index_action'] ?? '' )
	&& 0 === absint( $rebuild_status['last_index_action_sent_count'] ?? 99 ),
	'Behavior: administrator rebuild queues first, then forwards only public manifests and no-write posture to Cloud.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
for ( $post_id = 10000; $post_id < 10605; $post_id++ ) {
	maca_add_public_post_fixture( $post_id );
	$GLOBALS['maca_posts'][ $post_id ]->post_content = str_repeat( '中', 2000 );
}
$full_rebuild_status = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
$full_rebuild_cursor = maca_legacy_full_cursor();
$full_batch_count = absint( $full_rebuild_cursor['batch_count'] ?? 0 );
$full_rebuild_http_increments = array();
for ( $batch_index = 0; $batch_index < $full_batch_count; $batch_index++ ) {
	$GLOBALS['maca_http_response_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'data' => array( 'run_id' => 'long_body_' . $batch_index, 'status' => 'queued' ) ) ) );
	$GLOBALS['maca_http_response_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'data' => array( 'run_id' => 'long_body_' . $batch_index, 'status' => 'succeeded' ) ) ) );
}
for ( $batch_index = 0; $batch_index < $full_batch_count * 2; $batch_index++ ) {
	$request_count = count( $GLOBALS['maca_http_requests'] );
	$full_rebuild_final_status = maca_run_site_knowledge_flush();
	$full_rebuild_http_increments[] = count( $GLOBALS['maca_http_requests'] ) - $request_count;
}
$full_rebuild_bodies = array_map(
	static function ( array $request ): array {
		return json_decode( (string) ( $request['args']['body'] ?? '' ), true );
	},
	array_values( array_filter( $GLOBALS['maca_http_requests'], static function ( $request ) { return 'POST' === $request['args']['method']; } ) )
);
$full_rebuild_document_ids = array();
foreach ( $full_rebuild_bodies as $index => $body ) {
	maca_assert( strlen( (string) wp_json_encode( $body ) ) < 900000, 'Full text: wire batch stays below the runtime byte limit.' );
	maca_assert( ( 0 === $index ? 'rebuild' : 'refresh' ) === $body['input']['sync_mode'], 'Full text: bounded batches retain rebuild/refresh ordering.' );
	foreach ( $body['input']['documents'] as $document ) {
		maca_assert( str_repeat( '中', 2000 ) === $document['content_excerpt'] && false === $document['delivery_evidence']['truncated'], 'Full text: Chinese body beyond the old excerpt reaches Cloud.' );
		$full_rebuild_document_ids[] = $document['post_id'];
	}
}
maca_assert(
	is_array( $full_rebuild_status )
	&& array() === $GLOBALS['maca_http_response_queue']
	&& $full_batch_count > 4
	&& array_fill( 0, $full_batch_count * 2, 1 ) === $full_rebuild_http_increments
	&& 605 === count( $full_rebuild_document_ids )
	&& 605 === count( array_unique( $full_rebuild_document_ids ) )
	&& 'completed' === $full_rebuild_final_status['last_index_action_status']
	&& 605 === $full_rebuild_final_status['last_index_action_sent_count'],
	'Behavior: byte-bounded full delivery covers every selected source once, one dispatch per Cron invocation.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 10999 );
wp_schedule_single_event( time() + 180, Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK );
$expedite_started_at = time();
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$expedited_flush = wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK );
maca_assert(
	false !== $expedited_flush
	&& (int) $expedited_flush <= $expedite_started_at + 2
	&& 2 === absint( $GLOBALS['maca_schedule_call_counts'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ] ?? 0 )
	&& array() === $GLOBALS['maca_http_requests'],
	'Behavior: an administrator full-index request advances a later debounce event without synchronous Cloud HTTP.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 11000 );
$preserved_flush = time() + 180;
wp_schedule_single_event( $preserved_flush, Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK );
$GLOBALS['maca_schedule_single_failures_remaining'] = 1;
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
maca_assert(
	$preserved_flush === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK )
	&& array() === $GLOBALS['maca_http_requests'],
	'Behavior: a failed attempt to advance the flush restores the existing scheduled event.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 11001 );
$active_status = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$active_cursor = maca_legacy_full_cursor();
$overlap_rebuild = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
$overlap_delete = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'delete' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::maybe_schedule_automatic_rebuild(
	array(
		'maintenance' => array(
			'action' => 'full_sync',
			'automatic' => true,
			'status' => 'awaiting_site',
			'request_id' => 'skm_overlap_automatic',
		),
	)
);
maca_assert(
	is_array( $active_status )
	&& is_wp_error( $overlap_rebuild )
	&& 'cloud_site_knowledge_delivery_in_progress' === $overlap_rebuild->get_error_code()
	&& is_wp_error( $overlap_delete )
	&& 'cloud_site_knowledge_delivery_in_progress' === $overlap_delete->get_error_code()
	&& $active_cursor === maca_legacy_full_cursor()
	&& array() === $GLOBALS['maca_http_requests'],
	'Behavior: active full-index delivery cannot be overwritten by manual or automatic operations.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
for ( $post_id = 11010; $post_id <= 11210; $post_id++ ) {
	maca_add_public_post_fixture( $post_id );
}
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$stale_cursor = maca_legacy_full_cursor();
$replacement_cursor = array(
	'status' => 'queued',
	'request_id' => 'newer_admin_request',
	'operation' => 'rebuild',
	'operation_source' => 'admin_rebuild',
	'post_ids' => array( 11010 ),
	'next_batch' => 0,
	'batch_count' => 1,
	'attempts' => 0,
	'created_at' => gmdate( 'c' ),
);
$GLOBALS['maca_http_response_queue'][] = static function () use ( $replacement_cursor ): array {
	delete_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION );
	add_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, $replacement_cursor, '', false );
	wp_schedule_single_event( time() + 1, Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK );

	return array(
		'response' => array( 'code' => 200 ),
		'body' => wp_json_encode(
			array(
				'status' => 'ok',
				'data' => array( 'status' => 'succeeded' ),
			)
		),
	);
};
$stale_flush_status = maca_run_site_knowledge_flush();
maca_assert(
	51 === absint( $stale_cursor['batch_count'] ?? 0 )
	&& $replacement_cursor === maca_legacy_full_cursor()
	&& false !== wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK )
	&& 0 === absint( $stale_flush_status['last_index_action_sent_count'] ?? 0 ),
	'Behavior: a stale Cron callback cannot overwrite a newer full-index cursor after Cloud returns.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 11101 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'Retry this exact batch.' );
maca_run_site_knowledge_flush();
$first_manual_key = (string) ( $GLOBALS['maca_http_requests'][0]['args']['headers']['Idempotency-Key'] ?? '' );
maca_queue_site_knowledge_inline_success();
$manual_retry_status = maca_run_site_knowledge_flush();
$second_manual_key = (string) ( $GLOBALS['maca_http_requests'][1]['args']['headers']['Idempotency-Key'] ?? '' );
maca_assert(
	'' !== $first_manual_key
	&& $first_manual_key === $second_manual_key
	&& 'completed' === (string) ( $manual_retry_status['last_index_action_status'] ?? '' )
	&& array() === maca_legacy_full_cursor(),
	'Behavior: uncertain manual full-index retries reuse the exact batch idempotency key.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 111015 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode(
		array(
			'status' => 'ok',
			'data' => array( 'run_id' => 'Run.Manual_Mixed-Case.1' ),
		)
	),
);
maca_run_site_knowledge_flush();
$accepted_run_cursor = maca_legacy_full_cursor();
$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode(
		array(
			'status' => 'ok',
			'data' => array(
				'run' => array( 'status' => 'submitted' ),
			),
		)
	),
);
$submitted_poll_status = maca_run_site_knowledge_flush();
$submitted_poll_cursor = maca_legacy_full_cursor();
$submitted_poll_request = $GLOBALS['maca_http_requests'][1] ?? array();
$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode(
		array(
			'status' => 'ok',
			'data' => array(
				'run' => array( 'status' => 'running' ),
			),
		)
	),
);
$running_poll_status = maca_run_site_knowledge_flush();
$running_poll_cursor = maca_legacy_full_cursor();
$running_poll_scheduled = wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK );
$running_poll_request = $GLOBALS['maca_http_requests'][2] ?? array();
$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode(
		array(
			'status' => 'ok',
			'data' => array(
				'run' => array( 'status' => 'completed' ),
			),
		)
	),
);
$running_poll_final_status = maca_run_site_knowledge_flush();
maca_assert(
	'Run.Manual_Mixed-Case.1' === (string) ( $accepted_run_cursor['pending_run_id'] ?? '' )
	&& 'Run.Manual_Mixed-Case.1' === (string) ( $submitted_poll_cursor['pending_run_id'] ?? '' )
	&& 1 === absint( $submitted_poll_cursor['poll_generation'] ?? 0 )
	&& 'delivering' === (string) ( $submitted_poll_status['last_index_action_status'] ?? '' )
	&& 'https://cloud.example.test/v1/runs/Run.Manual_Mixed-Case.1' === (string) ( $submitted_poll_request['url'] ?? '' )
	&& 'Run.Manual_Mixed-Case.1' === (string) ( $running_poll_cursor['pending_run_id'] ?? '' )
	&& 2 === absint( $running_poll_cursor['poll_generation'] ?? 0 )
	&& '' !== (string) ( $running_poll_cursor['last_polled_at'] ?? '' )
	&& false !== $running_poll_scheduled
	&& 'delivering' === (string) ( $running_poll_status['last_index_action_status'] ?? '' )
	&& 'https://cloud.example.test/v1/runs/Run.Manual_Mixed-Case.1' === (string) ( $running_poll_request['url'] ?? '' )
	&& 'completed' === (string) ( $running_poll_final_status['last_index_action_status'] ?? '' )
	&& array() === maca_legacy_full_cursor()
	&& 4 === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: submitted and running Cloud states preserve a mixed-case run id until the bounded poll completes.'
);

foreach ( array( 'index_budget_exhausted', 'capacity_exhausted', 'refresh_incomplete' ) as $pause ) {
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	maca_add_public_post_fixture( 111015 );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
	$GLOBALS['maca_http_response_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'run_id' => 'Run.Pause.1' ) ) ) );
	maca_run_site_knowledge_flush();
	$failed_run = array( 'status' => 'failed', 'error_code' => 'site_knowledge.' . $pause );
	$poll_data  = 'index_budget_exhausted' === $pause ? array( 'run' => $failed_run ) : $failed_run;
	$GLOBALS['maca_http_response_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => $poll_data ) ) );
	maca_run_site_knowledge_flush();
	$paused = maca_legacy_full_cursor();
	if ( 'refresh_incomplete' === $pause ) {
		maca_assert( 'retrying' === $paused['status'] && 1 === $paused['attempts'] && empty( $paused['pause_reason'] ), 'An incomplete refresh is not evidence of exhausted storage.' );
		continue;
	}
	maca_run_site_knowledge_flush();
	maca_assert( $pause === ( $paused['pause_reason'] ?? '' ) && 0 === $paused['next_batch'] && 2 === count( $GLOBALS['maca_http_requests'] ) && $paused === maca_legacy_full_cursor(), 'Paused history does not retry: ' . $pause );
	$resumed = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'continue' );
	if ( 'capacity_exhausted' === $pause ) {
		maca_assert( is_wp_error( $resumed ), 'Monthly allowance cannot bypass storage capacity.' );
		continue;
	}
	maca_queue_site_knowledge_inline_success();
	maca_run_site_knowledge_flush();
	$body = json_decode( $GLOBALS['maca_http_requests'][2]['args']['body'], true );
	maca_assert( ! is_wp_error( $resumed ) && 'admin_continue' === $body['input']['operation_source'] && array() === maca_legacy_full_cursor(), 'Explicit continuation resumes the same batch.' );
}

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 1110151 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$invalid_pending_cursor = maca_legacy_full_cursor();
$invalid_pending_cursor['pending_run_id'] = 'Run/ABC';
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, $invalid_pending_cursor, false );
$invalid_pending_status = maca_run_site_knowledge_flush();
$invalid_pending_cursor = maca_legacy_full_cursor();
maca_assert(
	array() === $GLOBALS['maca_http_requests']
	&& 'retrying' === (string) ( $invalid_pending_cursor['status'] ?? '' )
	&& 1 === absint( $invalid_pending_cursor['attempts'] ?? 0 )
	&& ! isset( $invalid_pending_cursor['pending_run_id'] )
	&& 'full_index_delivery_retry_scheduled' === (string) ( $invalid_pending_status['last_error_code'] ?? '' ),
	'Behavior: an invalid pending run id fails closed instead of being rewritten and queried.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 1110152 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode(
		array(
			'status' => 'ok',
			'data' => array( 'run_id' => 'Run/ABC' ),
		)
	),
);
$invalid_response_status = maca_run_site_knowledge_flush();
$invalid_response_cursor = maca_legacy_full_cursor();
maca_assert(
	1 === count( $GLOBALS['maca_http_requests'] )
	&& 'retrying' === (string) ( $invalid_response_cursor['status'] ?? '' )
	&& 1 === absint( $invalid_response_cursor['attempts'] ?? 0 )
	&& ! isset( $invalid_response_cursor['pending_run_id'] )
	&& 'full_index_delivery_retry_scheduled' === (string) ( $invalid_response_status['last_error_code'] ?? '' ),
	'Behavior: an explicit invalid Cloud run id cannot complete or advance a full-index batch.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 111016 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
$bounded_run_acceptance = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode(
		array(
			'status' => 'ok',
			'data' => array( 'run_id' => 'run_manual_never_finishes' ),
		)
	),
);
$bounded_running_response = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode(
		array(
			'status' => 'ok',
			'data' => array(
				'run' => array( 'status' => 'running' ),
			),
		)
	),
);
$GLOBALS['maca_http_response_queue'][] = $bounded_run_acceptance;
maca_run_site_knowledge_flush();
$max_run_polls = absint( Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['max_run_polls'] ?? 0 );
for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
	$never_finishes_cursor = maca_legacy_full_cursor();
	$never_finishes_cursor['poll_generation'] = max( 0, $max_run_polls - 1 );
	update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, $never_finishes_cursor, false );
	$GLOBALS['maca_http_response_queue'][] = $bounded_running_response;
	$never_finishes_status = maca_run_site_knowledge_flush();
	if ( $attempt < 3 ) {
		$GLOBALS['maca_http_response_queue'][] = $bounded_run_acceptance;
		maca_run_site_knowledge_flush();
	}
}
$never_finishes_cursor = maca_legacy_full_cursor();
maca_assert(
	$max_run_polls > 0
	&& 'blocked' === (string) ( $never_finishes_cursor['status'] ?? '' )
	&& 3 === absint( $never_finishes_cursor['attempts'] ?? 0 )
	&& 'full_index_delivery_blocked' === (string) ( $never_finishes_status['last_error_code'] ?? '' )
	&& false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK )
	&& 6 === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: a Cloud run that never finishes consumes bounded polling attempts and stops without another scheduled request.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 11102 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
	$GLOBALS['maca_http_response_queue'][] = array(
		'response' => array( 'code' => 200 ),
		'body' => wp_json_encode(
			array(
				'status' => 'ok',
				'data' => array( 'run_id' => 'run_manual_poll_failure' ),
			)
		),
	);
	$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'Cloud run status is temporarily unavailable.' );
	maca_run_site_knowledge_flush();
	$poll_failure_status = maca_run_site_knowledge_flush();
}
$poll_failure_cursor = maca_legacy_full_cursor();
$poll_failure_post_keys = array_map(
	static fn( array $request ): string => (string) ( $request['args']['headers']['Idempotency-Key'] ?? '' ),
	array_values(
		array_filter(
			$GLOBALS['maca_http_requests'],
			static fn( array $request ): bool => 'POST' === (string) ( $request['args']['method'] ?? '' )
		)
	)
);
maca_assert(
	'blocked' === (string) ( $poll_failure_cursor['status'] ?? '' )
	&& 3 === absint( $poll_failure_cursor['attempts'] ?? 0 )
	&& 'full_index_delivery_blocked' === (string) ( $poll_failure_status['last_error_code'] ?? '' )
	&& 1 === count( array_unique( $poll_failure_post_keys ) )
	&& false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ),
	'Behavior: alternating accepted runs and failed status polls stop after the bounded full-index retry limit.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 11201 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
maca_add_public_post_fixture( 11202 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( 11202, $GLOBALS['maca_posts'][11202] );
maca_queue_site_knowledge_inline_success();
maca_run_site_knowledge_flush();
$buffer_after_full_index = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert(
	array( 11202 ) === (array) ( $buffer_after_full_index['post_ids'] ?? array() )
	&& false !== wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ),
	'Behavior: completing a full-index cursor wakes ordinary public changes buffered while Cloud delivery was in flight.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 11301 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
maca_set_site_knowledge_delivery_enabled( false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule();
$paused_flush = wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK );
maca_set_site_knowledge_delivery_enabled( true );
Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule();
Npcink_Cloud_Site_Knowledge_Change_Bridge::resume_pending_delivery();
maca_assert(
	false === $paused_flush
	&& false !== wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK )
	&& array() === $GLOBALS['maca_http_requests'],
	'Behavior: disabling delivery pauses a full-index cursor and enabling delivery schedules it to resume without HTTP in settings save.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
for ( $post_id = 12000; $post_id < 12405; $post_id++ ) {
	maca_add_public_post_fixture( $post_id );
}
for ( $run_number = 1; $run_number <= 102; $run_number++ ) {
	$GLOBALS['maca_http_response_queue'][] = array(
		'response' => array( 'code' => 200 ),
		'body' => wp_json_encode(
			array(
				'status' => 'ok',
				'data' => array( 'run_id' => 'run_automatic_' . $run_number ),
			)
		),
	);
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
Npcink_Cloud_Site_Knowledge_Change_Bridge::maybe_schedule_automatic_rebuild(
	array(
		'maintenance' => array(
			'contract_version' => 'site_knowledge_maintenance.v1',
			'status' => 'awaiting_site',
			'action' => 'full_sync',
			'automatic' => true,
			'request_id' => 'skm_automatic_123',
			'target_embedding_space_id' => 'siliconflow:BAAI/bge-m3',
		),
	)
);
$automatic_cursor = maca_legacy_full_cursor();
for ( $tick = 0; $tick < 204; $tick++ ) { maca_run_site_knowledge_flush(); }
$automatic_bodies = array_map(
	static function ( array $request ): array {
		$body = json_decode( (string) ( $request['args']['body'] ?? '' ), true );
		return is_array( $body ) ? $body : array();
	},
	array_values(
		array_filter(
			$GLOBALS['maca_http_requests'],
			static fn( array $request ): bool => 'POST' === (string) ( $request['args']['method'] ?? '' )
		)
	)
);
$automatic_status_requests = array_values(
	array_filter(
		$GLOBALS['maca_http_requests'],
		static fn( array $request ): bool => 'GET' === (string) ( $request['args']['method'] ?? '' )
	)
);
$automatic_idempotency_keys = array_map(
	static fn( array $request ): string => (string) ( $request['args']['headers']['Idempotency-Key'] ?? '' ),
	array_values(
		array_filter(
			$GLOBALS['maca_http_requests'],
			static fn( array $request ): bool => 'POST' === (string) ( $request['args']['method'] ?? '' )
		)
	)
);
maca_assert(
	102 === absint( $automatic_cursor['batch_count'] ?? 0 )
	&& 102 === count( $automatic_bodies )
	&& 102 === count( $automatic_status_requests )
	&& array_map( static fn( $index ) => 'site_knowledge_automatic_skm_automatic_123_' . $index, range( 0, 101 ) ) === $automatic_idempotency_keys
	&& range( 12000, 12404 ) === array_merge( ...array_map( static fn( $body ) => array_column( $body['input']['documents'], 'post_id' ), $automatic_bodies ) )
	&& 'automatic_rebuild' === (string) ( $automatic_bodies[0]['input']['operation_source'] ?? '' )
	&& 'rebuild' === (string) ( $automatic_bodies[0]['input']['sync_mode'] ?? '' )
	&& 'full_sync' === (string) ( $automatic_bodies[0]['input']['maintenance']['action'] ?? '' )
	&& 'skm_automatic_123' === (string) ( $automatic_bodies[0]['input']['maintenance']['request_id'] ?? '' )
	&& 0 === absint( $automatic_bodies[0]['input']['maintenance']['batch_index'] ?? 99 )
	&& false === (bool) ( $automatic_bodies[0]['input']['maintenance']['is_final'] ?? true )
	&& 'refresh' === (string) ( $automatic_bodies[101]['input']['sync_mode'] ?? '' )
	&& 101 === absint( $automatic_bodies[101]['input']['maintenance']['batch_index'] ?? 0 )
	&& true === (bool) ( $automatic_bodies[101]['input']['maintenance']['is_final'] ?? false )
	&& array() === maca_legacy_full_cursor(),
	'Behavior: Cloud maintenance intent becomes an automatic bounded full-sync cursor and completes without a site-admin action.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION,
	array(
		'status' => 'blocked',
		'request_id' => 'skm_blocked_123',
		'post_ids' => array( 12001 ),
		'next_batch' => 0,
		'batch_count' => 1,
		'attempts' => 3,
	),
	false
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::maybe_schedule_automatic_rebuild(
	array(
		'maintenance' => array(
			'contract_version' => 'site_knowledge_maintenance.v1',
			'status' => 'blocked',
			'action' => 'full_sync',
			'automatic' => true,
			'request_id' => 'skm_blocked_123',
			'target_embedding_space_id' => 'siliconflow:BAAI/bge-m3',
		),
	)
);
$blocked_cursor = maca_legacy_full_cursor();
maca_assert(
	'blocked' === (string) ( $blocked_cursor['status'] ?? '' )
	&& 3 === absint( $blocked_cursor['attempts'] ?? 0 )
	&& false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ),
	'Behavior: refreshing the same blocked maintenance request preserves the bounded retry stop.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 10901 );
$GLOBALS['maca_posts'][10901]->post_title = 'Contact editor@example.test or 138 0013 8000';
$GLOBALS['maca_posts'][10901]->post_content = 'Public guide https://example.test/private-path email editor@example.test phone 138 0013 8000 useful ending.';
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
maca_queue_site_knowledge_inline_success();
maca_run_site_knowledge_flush();
$redacted_request = $GLOBALS['maca_http_requests'][0] ?? array();
$redacted_body = json_decode( (string) ( $redacted_request['args']['body'] ?? '' ), true );
$redacted_document = (array) ( $redacted_body['input']['documents'][0] ?? array() );
$legacy_fingerprint_document = $redacted_document;
unset( $legacy_fingerprint_document['delivery_evidence'] );
$delivery_fingerprint_method = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'delivery_fingerprint' );
$delivery_fingerprint_method->setAccessible( true );
maca_assert(
	hash( 'sha256', wp_json_encode( $legacy_fingerprint_document ) ) === $delivery_fingerprint_method->invoke( null, 10901 ),
	'Behavior: observational delivery counters preserve the existing semantic delivery fingerprint.'
);
maca_assert(
	false === strpos( (string) ( $redacted_document['title'] ?? '' ), '@' )
	&& false === strpos( (string) ( $redacted_document['content_excerpt'] ?? '' ), 'https://' )
	&& false === strpos( (string) ( $redacted_document['content_excerpt'] ?? '' ), '@' )
	&& false === strpos( (string) ( $redacted_document['content_excerpt'] ?? '' ), '138 0013 8000' )
	&& home_url( '/?p=10901' ) === (string) ( $redacted_document['url'] ?? '' ),
	'Behavior: public Site Knowledge manifests remove incidental contact data while preserving the canonical public post URL.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
$delete_status = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'delete' );
$delete_request = $GLOBALS['maca_http_requests'][0] ?? array();
$delete_body = json_decode( (string) ( $delete_request['args']['body'] ?? '' ), true );
$delete_body = is_array( $delete_body ) ? $delete_body : array();
maca_assert(
	is_array( $delete_status )
	&& 'delete' === (string) ( $delete_body['input']['sync_mode'] ?? '' )
	&& 'admin_delete' === (string) ( $delete_body['input']['operation_source'] ?? '' )
	&& array() === (array) ( $delete_body['input']['documents'] ?? array() )
	&& false === (bool) ( $delete_body['input']['direct_wordpress_write'] ?? true )
	&& 'delete' === (string) ( $delete_status['last_index_action'] ?? '' ),
	'Behavior: administrator delete request asks Cloud to remove the site index without WordPress writes.'
);

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
$GLOBALS['wpdb'] = new class() {
	public string $options = 'wp_options';

	public function delete(): int {
		return 0;
	}

	public function update(): int {
		return 0;
	}
};
maca_queue_site_knowledge_inline_success();
$delete_with_failed_release = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'delete' );
$orphaned_delete_cursor = maca_legacy_full_cursor();
$delete_cleanup_scheduled = wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK );
unset( $GLOBALS['wpdb'] );
$delete_cleanup_status = maca_run_site_knowledge_flush();
maca_assert(
	is_wp_error( $delete_with_failed_release )
	&& 'delete' === (string) ( $orphaned_delete_cursor['operation'] ?? '' )
	&& 'admin_delete' === (string) ( $orphaned_delete_cursor['operation_source'] ?? '' )
	&& false !== $delete_cleanup_scheduled
	&& 0 === count( $GLOBALS['maca_http_requests'] )
	&& array() === maca_legacy_full_cursor()
	&& true === (bool) ( $delete_cleanup_status['last_delivery_ok'] ?? false ),
	'Behavior: a failed manual-delete cursor release retries local cleanup without starting a rebuild or another Cloud request.'
);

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
	$hook['callback']( 899, $after, $before );
	$buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
	if ( ! in_array( $scenario, array( 'protected', 'restored' ), true ) ) {
		maca_assert( empty( $buffer['post_ids'] ), 'Password edit: no unrelated withdrawal for ' . $scenario );
		continue;
	}
	maca_assert( array( 899 ) === $buffer['post_ids'] && false === strpos( wp_json_encode( $buffer ), 'protected-example-sentinel' ), 'Password edit: only public source identity buffered.' );
	if ( 'restored' === $scenario ) { $GLOBALS['maca_posts'][899] = $before; }
	maca_queue_site_knowledge_inline_success();
	Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
	$wire = $GLOBALS['maca_http_requests'][0]['args']['body'];
	$input = json_decode( $wire, true )['input'];
	maca_assert( false === strpos( $wire, 'protected-example-sentinel' ), 'Password edit: never send protected content.' );
	maca_assert( 'restored' === $scenario
		? array() === $input['withdrawn_post_ids'] && 899 === $input['documents'][0]['post_id']
		: array( 899 ) === $input['withdrawn_post_ids'] && array() === $input['documents'], 'Password edit: latest visibility wins for ' . $scenario );
}

// Refresh never uses omitted content as implicit withdrawal.
maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 900 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( 900, $GLOBALS['maca_posts'][900] );
$GLOBALS['maca_posts'][900]->post_status = 'private';
maca_queue_site_knowledge_inline_success();
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$withdrawal = json_decode( $GLOBALS['maca_http_requests'][0]['args']['body'], true )['input'];
maca_assert( array( 900 ) === $withdrawal['withdrawn_post_ids'] && array() === $withdrawal['documents'] && array( 900 ) === $withdrawal['post_ids'], 'Refresh: freshly private parent sends explicit withdrawal with legacy selector.' );

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
for ( $id = 1; $id <= 26; $id++ ) { maca_add_public_post_fixture( $id ); }
$refresh_method = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'request_site_knowledge_sync' );
$refresh_method->setAccessible( true );
$incomplete = $refresh_method->invoke( null, 'refresh', range( 1, 26 ), 'change_bridge' );
maca_assert( is_wp_error( $incomplete ) && 'cloud_site_knowledge_incomplete_public_delivery' === $incomplete->get_error_code() && array() === $GLOBALS['maca_http_requests'], 'Refresh: incomplete public collection fails before transport instead of deleting the omitted public source.' );

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 901 );
$GLOBALS['maca_comments'][901] = (object) array( 'comment_ID' => 901, 'comment_post_ID' => 901, 'comment_approved' => '1', 'comment_content' => '<p>Approved advice editor@example.test ' . str_repeat( 'text ', 600 ) . '</p>' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_edited_comment( 901 );
$comment_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION );
maca_assert( isset( $comment_buffer['comment_changes'][901]['revision'] ) && false === strpos( wp_json_encode( $comment_buffer ), 'editor@example.test' ), 'Refresh: durable comment buffer contains identity/revision without comment plaintext.' );
$GLOBALS['maca_http_response_queue'][] = static function (): array {
	$GLOBALS['maca_comments'][901]->comment_content = 'Changed during delivery';
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_edited_comment( 901 );
	return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'status' => 'succeeded' ) ) ) );
};
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$comment_input = json_decode( $GLOBALS['maca_http_requests'][0]['args']['body'], true )['input'];
$comment_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION );
maca_assert( 901 === $comment_input['comments'][0]['comment_id'] && strlen( $comment_input['comments'][0]['content_excerpt'] ) <= 1800 && false === strpos( $comment_input['comments'][0]['content_excerpt'], '@' ) && array() === $comment_input['withdrawn_comment_ids'], 'Refresh: approved edited comment sends bounded redacted content and no withdrawal.' );
maca_assert( array( 901 ) === $comment_buffer['post_ids'] && isset( $comment_buffer['comment_changes'][901] ), 'Refresh: comment revision changed during HTTP retains its parent and identity for the next delivery.' );
maca_queue_site_knowledge_inline_success();
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$comment_input = json_decode( $GLOBALS['maca_http_requests'][1]['args']['body'], true )['input'];
maca_assert( 'Changed during delivery' === $comment_input['comments'][0]['content_excerpt'] && array() === get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() ), 'Refresh: next delivery sends the current comment and drains the acknowledged revision.' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::capture_comment_removal_context( 901 );
unset( $GLOBALS['maca_comments'][901] );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_removed_comment( 901 );
maca_queue_site_knowledge_inline_success();
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$comment_input = json_decode( $GLOBALS['maca_http_requests'][2]['args']['body'], true )['input'];
maca_assert( array( 901 ) === $comment_input['withdrawn_comment_ids'] && array() === $comment_input['withdrawn_post_ids'] && 901 === $comment_input['documents'][0]['post_id'], 'Refresh: removed approved comment withdraws exactly its type while preserving same-number parent.' );

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 902 );
$GLOBALS['maca_comments'][902] = (object) array( 'comment_ID' => 902, 'comment_post_ID' => 902, 'comment_approved' => '0', 'comment_content' => 'Visible again' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_comment_status_transition( 'hold', 'approved', $GLOBALS['maca_comments'][902] );
$GLOBALS['maca_comments'][902]->comment_approved = '1';
maca_queue_site_knowledge_inline_success();
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
$comment_input = json_decode( $GLOBALS['maca_http_requests'][0]['args']['body'], true )['input'];
maca_assert( array() === $comment_input['withdrawn_comment_ids'] && 902 === $comment_input['comments'][0]['comment_id'], 'Refresh: reapproved comment is re-read as public instead of sending a stale withdrawal.' );

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 903 );
for ( $id = 1; $id <= 201; $id++ ) {
	$GLOBALS['maca_comments'][$id] = (object) array( 'comment_ID' => $id, 'comment_post_ID' => 903, 'comment_approved' => '1', 'comment_content' => 'Public comment' );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_edited_comment( $id );
}
$comment_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION );
$comment_health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert( 200 === count( $comment_buffer['comment_changes'] ) && 1 === $comment_health['dropped_count'], 'Refresh: comment identity cap is bounded and overflow is exposed through existing loss diagnostics.' );

require_once __DIR__ . '/behavior-site-knowledge-typed-presence.php';

foreach ( array( 'post' => 71002, 'page' => 71003 ) as $kind => $fixture_id ) {
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	maca_add_public_post_fixture( $fixture_id, $kind );
	$GLOBALS['maca_posts'][ $fixture_id ]->post_content = '<p>示例 &lt;div&gt;教程&lt;/div&gt;</p><p>token=PRIVATE</p><p>结束 https://example.org/private 138 0013 8000 editor&amp;#64;example.org</p>';
	$projected = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => $kind, 'source_id' => $fixture_id ) );
	maca_assert( '示例 &lt;div&gt;教程&lt;/div&gt; [已省略] 结束 [已省略]' === $projected['content_excerpt'], 'Projected ' . $kind . ': preserve escaped tutorials and remove credentials, links and phone numbers.' );
	maca_assert( strlen( $projected['content_excerpt'] ) === $projected['delivery_evidence']['source_bytes'], 'Projection counts only sanitized UTF-8 text.' );
}

$date_projection = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'article_text' );
$date_projection->setAccessible( true );
foreach ( array( '2026-12-23', '2026-12-24' ) as $date ) {
	maca_add_public_post_fixture( 71004 );
	$body = '<p>活动日期 ' . $date . ' 联系 138 0013 8000 或 1234567 无效 2026-02-31 编号 2026-12-23-99</p>';
	$GLOBALS['maca_posts'][71004]->post_content = $body;
	$ordinary = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => 'post', 'source_id' => 71004 ) );
	$native_text = $date_projection->invoke( null, $body, 49500 );
	maca_assert( '活动日期 ' . $date . ' 联系 或 无效 编号' === $ordinary['content_excerpt'] && $native_text === $ordinary['content_excerpt'], 'Both projections retain distinct calendar dates without exposing numbers.' );
}

foreach ( array( 'Date: 2026-12-23.', 'Date (2026-12-23)', '2026-12-23 10:30 开始' ) as $dated_text ) {
	$GLOBALS['maca_posts'][71004]->post_content = $dated_text;
	$ordinary = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => 'post', 'source_id' => 71004 ) );
	maca_assert( $dated_text === $ordinary['content_excerpt'] && $dated_text === $date_projection->invoke( null, $dated_text, 49500 ), 'Calendar punctuation and time survive both projections.' );
}

// The expanded post projection retains a fact at the end and reports its own cap.
maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
maca_add_public_post_fixture( 71001 );
$GLOBALS['maca_posts'][71001]->post_content = str_repeat( '正文段落。', 1500 ) . '最后的事实是蓝色。';
$long_source = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => 'post', 'source_id' => 71001 ) );
maca_assert( false !== strpos( $long_source['content_excerpt'], '最后的事实是蓝色。' ) && 'wordpress_public_text_bytes.v3' === $long_source['delivery_evidence']['projection_version'] && false === $long_source['delivery_evidence']['truncated'], 'Full text: tail facts and v3 completeness evidence survive delivery.' );
$GLOBALS['maca_posts'][71001]->post_content = str_repeat( '汉', 18000 );
$long_source = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( array( 'source_type' => 'post', 'source_id' => 71001 ) );
maca_assert( 48000 === strlen( $long_source['content_excerpt'] ) && true === $long_source['delivery_evidence']['truncated'] && 1 === preg_match( '//u', $long_source['content_excerpt'] ), 'Full text: over-limit bodies stay valid UTF-8 and explicitly report partial delivery.' );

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
	$terminal = static function ( $run, $key, $status = 'succeeded' ) use ( $queue ) {
		$queue( array( 'run_id' => $run, 'site_id' => 'site_test', 'idempotency_key' => $key, 'status' => $status,
			'ability_name' => 'npcink-cloud/site-knowledge-sync', 'contract_version' => 'site_knowledge_sync.v1', 'execution_kind' => 'knowledge',
			'provider_id' => 'site_knowledge', 'model_id' => 'site-knowledge-managed', 'instance_id' => 'cloud-runtime',
			'finished_at' => gmdate( 'c' ), 'error_code' => 'failed' === $status ? 'site_knowledge.provider_failed' : '' ) );
	};
	$completion = static function ( $run, $count, $skipped = 0 ) use ( $queue ) {
		$queue( array( 'run_id' => $run, 'status' => 'succeeded', 'result' => array( 'run_id' => $run, 'contract_version' => 'site_knowledge_sync.v1', 'status' => 'completed',
			'sync' => array( 'sync_mode' => 'refresh', 'accepted_documents' => $count, 'indexed_documents' => 0, 'unchanged_documents' => $count,
				'failed_documents' => 0, 'skipped_documents' => $skipped, 'skipped_due_to_quota' => 0, 'truncated_documents' => 0, 'deleted_entries' => 0 ) ) ) );
	};
	$GLOBALS['maca_article_reads'] = array();
	maca_add_public_post_fixture( 81001 );
	maca_add_public_post_fixture( 81002, 'page' );
	$article = $GLOBALS['maca_posts'][81001];
	$bridge::handle_saved_post( 81001, $article );
	maca_assert( ! $article_marker(), 'Native: no implicit opt-in from generic delivery.' );
	update_option( 'npcink_cloud_native_article_scope', $scope_id );
	$GLOBALS['maca_wp_environment_type'] = 'production';
	$bridge::handle_saved_post( 81001, $article );
	$GLOBALS['maca_wp_environment_type'] = 'local';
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
	maca_assert( $first['revision'] < $article_marker()['revision'] && $first['key'] !== $key && 1 === count( $article_state()['articles'] ) && ! $GLOBALS['maca_http_requests'] && ! $GLOBALS['maca_article_reads'], 'Native: repeated saves coalesce with fresh revision, no save-time I/O.' );
	$row = array( 'id' => 81001, 'type' => 'post', 'status' => 'publish', 'title' => array( 'rendered' => '标题' ),
		'content' => array( 'protected' => false, 'rendered' => '<p>公开</p><div hidden>secret</div><div style="display: none">concealed</div><script>private</script>[hide]X[vip]Y[/vip][/hide] [b2_file id="3"] reader@example.test 13800138000 尾部 api_key=unsafe' ) );
	foreach ( array( new WP_Error( 'tls' ), $reply( $row, 302 ), $reply( array_merge( $row, array( 'id' => 88 ) ) ), $reply( array_replace_recursive( $row, array( 'content' => array( 'protected' => true ) ) ) ), $reply( array_replace_recursive( $row, array( 'content' => array( 'rendered' => '-----BEGIN PRIVATE KEY-----' ) ) ) ) ) as $bad ) {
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
	maca_assert( rest_url( 'wp/v2/posts/81001' ) . '?context=view&_fields=id,type,status,title,content' === $url && 0 === $args['redirection'] && true === $args['sslverify'] && ! $args['cookies'] && array( 'Cache-Control' => 'no-cache' ) === $args['headers'], 'Native: bounded anonymous HTTPS view without cookies or auth.' );
	$expected = array( 'index_surface' => 'wordpress_native_articles_v1', 'source_revision' => $article_marker()['revision'], 'sync_mode' => 'refresh', 'post_ids' => array( 81001 ),
		'documents' => array( array( 'post_id' => 81001, 'post_type' => 'post', 'post_status' => 'publish', 'title' => '标题', 'content_excerpt' => '公开 [已省略] [已省略] 尾部 [已省略]' ) ),
		'withdrawn_post_ids' => array(), 'contract_version' => 'native_article_change.v1', 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false );
	maca_assert( $expected === ( $payload['input'] ?? null ) && 'site_knowledge_sync.v1' === $payload['contract_version'] && 'result_only' === $payload['storage_mode'] && false === $payload['policy']['allow_fallback'] && 0 === $payload['retry_max'], 'Native: exact nine-key input with cleaned title/body only; outer contract unchanged.' );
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
	maca_assert( str_repeat( '文', 500 ) === $restored['title'] && str_repeat( '图', 49500 ) === $restored['content_excerpt'], 'Native: republish restores a document bounded to 500 + 49500 Unicode characters.' );
	$terminal( 'article_restore', $restored_key, 'failed' );
	$flush_article();
	$requests = count( $GLOBALS['maca_http_requests'] );
	$flush_article();
	maca_assert( ! empty( $article_marker()['failed'] ) && $requests === count( $GLOBALS['maca_http_requests'] ), 'Native: failed paid refresh is retained, not retried.' );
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
	$project = new ReflectionMethod( $bridge, 'article_text' );
	$project->setAccessible( true );
	foreach ( array(
		'<p>公开教程</p><p>api_key=FAKE_VALUE</p><p>接下来配置网页。</p>',
		'<p>公开教程</p><pre>password="synthetic multi word"</pre><p>接下来配置网页。</p>',
		'<p>公开教程</p><p>密码：第一行<br>第二行</p><p>接下来配置网页。</p>',
		'<p>公开教程</p><pre>authorization: Bearer FAKE_VALUE' . "\n" . 'second line</pre><p>接下来配置网页。</p>',
		'<p>公开教程</p><p>secret="first</p><p>second"</p><p>接下来配置网页。</p>',
		'<p>公开教程</p><p>api_key:</p><p>FAKE_VALUE</p><p>接下来配置网页。</p>',
	) as $tutorial ) {
		maca_assert( '公开教程 [已省略] 接下来配置网页。' === $project->invoke( null, $tutorial, 49500 ), 'Native: keep the next public paragraph, not a quoted or multiline credential.' );
	}
	maca_assert( ! str_contains( (string) $project->invoke( null, '<p>password="unfinished</p><p>SYNTHETIC_ONLY</p>', 49500 ), 'SYNTHETIC_ONLY' ), 'Native: no resumption inside an unclosed quoted value.' );
	maca_assert( '开头 [已省略] 中间 [已省略] 结尾' === $project->invoke( null, '<p>开头 token=FIRST</p><p>中间</p><p hidden>隐藏</p><p>密码：SECOND</p><p>结尾</p>', 49500 ), 'Native: recheck subsequent paragraphs and retain visibility exclusions.' );
	maca_assert( null === $project->invoke( null, '<p>-----BEGIN RSA</p><p>PRIVATE KEY-----</p>', 49500 ), 'Native: paragraph breaks cannot bypass a private key header.' );
	foreach ( array(
		'<p>token=one<br>Bearer</p><p>SYNTHETIC_ONLY</p>',
		"<p>token=one<br>api</p>\n  <p>key=SYNTHETIC_ONLY</p>",
		'<p>token=one<br>api </p><p> key=SYNTHETIC_ONLY</p>',
		'<p>token=one<br>api</p><p>key=SYNTHETIC_ONLY</p>',
		'<p>token=one<br>password</p><p>: SYNTHETIC_ONLY</p>',
		'<p>token=one<br>Authorization: Bearer</p><p>SYNTHETIC_ONLY</p>',
		'<p>Authorization: ApiKey</p><p>SYNTHETIC_ONLY</p>',
		'<p>Authorization: UnknownScheme</p><p>SYNTHETIC_ONLY</p>',
		'<p>authorization: Basic</p><p>SYNTHETIC_ONLY</p>',
		'<p>token=“first</p><p>SYNTHETIC_ONLY”</p>',
		'<p>authorization: Bearer</p><p>SYNTHETIC_ONLY</p>',
		'<p>token=one password:</p><p>SYNTHETIC_ONLY</p>',
		'<p>password="escaped\\"</p><p>SYNTHETIC_ONLY</p>',
		'<p>api_key=one&#10;SYNTHETIC_ONLY</p>',
		'<p>api</p><p>key=SYNTHETIC_ONLY</p>',
		'<p>token=one\\</p><p>SYNTHETIC_ONLY</p>',
	) as $ambiguous ) {
		foreach ( array( 500, 49500 ) as $limit ) {
			maca_assert( ! str_contains( (string) $project->invoke( null, $ambiguous, $limit ), 'SYNTHETIC_ONLY' ), 'Native: do not resume inside an incomplete assignment.' );
		}
	}
	maca_assert( 'a b c' === $project->invoke( null, '<p>a</p><pre>b</pre><p>c</p>', 49500 ), 'Native: unchanged public text keeps its original spacing.' );
	foreach ( array( 500, 49500 ) as $limit ) {
		$prefix = str_repeat( '字', $limit - 1 ) . '🌱';
		maca_assert( $prefix === $project->invoke( null, '<p>' . $prefix . '尾</p>', $limit ), 'Native: limit projected text by Unicode code point, not byte.' );
	}
	$sample = '<p>网页上的小人</p><pre><code>&lt;div&gt;示例&lt;/div&gt;</code></pre><script>not text</script><p>安装说明</p>';
	maca_assert( '网页上的小人 &lt;div&gt;示例&lt;/div&gt; 安装说明' === $project->invoke( null, $sample, 500 ), 'Native: a literal HTML example is text, not a reason to drop the article.' );
	maca_assert( 'a < b > c' === $project->invoke( null, 'a &lt; b &gt; c', 500 ), 'Native: retain comparison operands.' );
	maca_assert( null === $project->invoke( null, $sample . ' -----BEGIN PRIVATE KEY-----', 500 ), 'Native: code does not disable private key rejection.' );
	maca_assert( ! str_contains( $project->invoke( null, $sample . ' api_key=unsafe', 500 ), 'unsafe' ), 'Native: redact assignments even next to code.' );
	maca_assert( 'before [已省略] after' === $project->invoke( null, 'before &lt;input value="a&gt;b" type="password"&gt; after', 500 ), 'Native: quoted angle brackets do not disclose attribute values or discard the tutorial.' );
	maca_assert( 'before [已省略]' === $project->invoke( null, 'before &lt;input value="unfinished', 500 ), 'Native: drop an incomplete input without losing the public prefix.' );
	maca_assert( 'a&lt;b&&c>d 后文' === $project->invoke( null, '<pre>a&lt;b&amp;&amp;c&gt;d</pre><p>后文</p>', 49500 ), 'Native: escape a comparison that would otherwise trip the wire HTML guard.' );
	maca_assert( '模板 &lt;a href="&lt;?php echo 1; ?&gt;"&gt; 后文' === $project->invoke( null, '<pre>模板 &lt;a href="&lt;?php echo 1; ?&gt;"&gt;</pre><p>后文</p>', 49500 ), 'Native: a quoted template expression does not suppress later paragraphs.' );
	maca_assert( 'a<b 时，计算 token 数量。后文应当保留。' === $project->invoke( null, 'a&lt;b 时，计算 token 数量。后文应当保留。', 500 ), 'Native: a comparison is not a literal credential tag.' );
	foreach ( array( '&lt;add note="a&gt;b" key="password" value="SYNTHETIC_ONLY"/&gt;', '&lt;password&gt;SYNTHETIC_ONLY&lt;/password&gt;', '&lt;input value="SYNTHETIC_ONLY" type="PASSWORD"&gt;', '&lt;api_key&gt;SYNTHETIC_ONLY&lt;/api_key&gt;' ) as $literal ) {
		foreach ( array( 500, 49500 ) as $limit ) {
			maca_assert( ! str_contains( (string) $project->invoke( null, $sample . $literal, $limit ), 'SYNTHETIC_ONLY' ), 'Native: protect literal credential markup before title or body delivery.' );
		}
	}
	foreach ( array( 'b2_file', 'zrz_file', 'b2_coupon' ) as $tag ) {
		$text = "before [{$tag} id=3 /] visible [{$tag}]not public[/{$tag}] after";
		maca_assert( 'before visible after' === $project->invoke( null, $text, 500 ), 'Native: remove the body of paired file and coupon tags.' );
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

maca_reset_site_knowledge_bridge_state();
maca_seed_settings( true );
for ( $id = 72001; $id <= 72025; $id++ ) {
	maca_add_public_post_fixture( $id );
	$GLOBALS['maca_posts'][$id]->post_content = str_repeat( '汉😀"', 5000 );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( $id, $GLOBALS['maca_posts'][$id] );
}
$long_buffer_delivered = array();
for ( $batch = 0; $batch < 25 && Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['buffer_count'] > 0; $batch++ ) {
	$GLOBALS['maca_http_response_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'data' => array( 'run_id' => 'buffer_long_' . $batch, 'status' => 'queued' ) ) ) );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
}
foreach ( $GLOBALS['maca_http_requests'] as $request ) {
	maca_assert( strlen( $request['args']['body'] ) < 900000, 'Full text: normal buffer uses escaped emoji/quote wire bytes when packing batches.' );
	$body = json_decode( $request['args']['body'], true );
	$long_buffer_delivered = array_merge( $long_buffer_delivered, array_column( $body['input']['documents'], 'post_id' ) );
}
maca_assert( 25 === count( $long_buffer_delivered ) && 25 === count( array_unique( $long_buffer_delivered ) ) && 0 === Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['buffer_count'], 'Full text: splitting normal changes acknowledges exactly the selected documents and retains later batches.' );
$GLOBALS['wpdb'] = $previous_reconcile_wpdb;

// A start may combine unsent text slices, but never change an attempted writer.
( static function () {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	foreach ( array( 'fast', 'slow', 'oversize', 'retry', 'busy' ) as $mode ) {
		maca_reset_site_knowledge_bridge_state(); maca_seed_settings( true );
		for ( $id = 1; $id <= 48; ++$id ) { maca_add_public_post_fixture( $id ); }
		$reads = array();
		$GLOBALS['guest_transport'] = static function ( $url, $args ) use ( &$reads, $mode ) {
			parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
			$ids = array_map( 'intval', explode( ',', $query['include'] ) );
			$reads[] = $ids;
			if ( 'slow' === $mode && 1 === count( $reads ) ) { usleep( 850000 ); }
			if ( 'oversize' === $mode && count( $ids ) > 4 ) { return array( 'response' => array( 'code' => 200 ), 'body' => str_repeat( 'x', 1048576 ) ); }
			if ( 'busy' === $mode ) { return array( 'response' => array( 'code' => 429 ) ); }
			$rows = array();
			foreach ( $ids as $id ) { $rows[] = array( 'id' => $id, 'type' => 'post', 'status' => 'publish', 'title' => array( 'rendered' => 'Title' ), 'content' => array( 'protected' => false, 'rendered' => 'Visitor ' . $id ) ); }
			return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $rows ) );
		};
		$b::request_manual_index_operation( 'start' );
		maca_assert( ! $reads && wp_next_scheduled( $b::FLUSH_HOOK ) <= time(), 'Start: immediately due for Core shutdown Cron without inline guest traffic.' );
		if ( 'retry' === $mode ) { $GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'Lost response' ); }
		maca_queue_site_knowledge_inline_success( 15 );
		maca_run_site_knowledge_flush();
		if ( 'busy' === $mode ) {
			maca_assert( 1 === count( $reads ) && ! $GLOBALS['maca_http_requests'] && wp_next_scheduled( $b::FLUSH_HOOK ) >= time() + 299, 'Start: overloaded REST backs off without fan-out or Cloud request.' );
			continue;
		}
		$first = json_decode( $GLOBALS['maca_http_requests'][0]['args']['body'], true )['input'];
		$fast = 'fast' === $mode || 'retry' === $mode;
		maca_assert( range( 1, $fast ? 12 : 4 ) === array_column( $first['documents'], 'post_id' ), 'Start: bounded first slice on ' . $mode );
		if ( 'retry' === $mode ) {
			maca_run_site_knowledge_flush();
			list( $a, $z ) = $GLOBALS['maca_http_requests'];
			maca_assert( $a['args']['headers']['Idempotency-Key'] === $z['args']['headers']['Idempotency-Key'] && json_decode( $z['args']['body'], true )['input'] === $first, 'Start: a lost acknowledgement pins the original merged IDs and key.' );
			continue;
		}
		$delay = wp_next_scheduled( $b::FLUSH_HOOK ) - time();
		maca_assert( $fast ? $delay <= 10 : $delay >= 59, 'Start: pace follows actual guest pressure on ' . $mode );
		for ( $tick = 1; $tick < 15 && maca_legacy_full_cursor(); ++$tick ) { maca_run_site_knowledge_flush(); }
		$sent = array();
		foreach ( $GLOBALS['maca_http_requests'] as $request ) { $sent[] = array_column( json_decode( $request['args']['body'], true )['input']['documents'], 'post_id' ); }
		maca_assert( range( 1, 48 ) === array_merge( ...$sent ) && ( ! $fast || ( 20 === count( $sent[2] ) && count( $reads ) === count( $sent ) ) ), 'Start: ordered complete coverage, no synthetic probes on ' . $mode );
	}
	unset( $GLOBALS['guest_transport'] );
} )();

// Measure per-callback loopback pressure, not just signed Cloud requests.
( static function () {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	foreach ( array( 'full', 'edits' ) as $mode ) {
		maca_reset_site_knowledge_bridge_state();
		maca_seed_settings( true );
		$reads = 0;
		$GLOBALS['guest_transport'] = static function ( $url, $args ) use ( &$reads ) {
			++$reads;
			if ( $args['timeout'] > 3 ) { throw new RuntimeException( 'Excessive loopback timeout' ); }
			if ( ! isset( $args['headers']['X-Npcink-Guest-Body'] ) ) { return array( 'response' => array( 'code' => 403 ) ); }
			parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
			$key = 'npcink-guest:' . $query['p'] . ':' . $args['headers']['X-Npcink-Guest-Body'];
			return array( 'response' => array( 'code' => 200 ), 'body' => "<!--$key-->Guest text<!--/$key-->" );
		};
		for ( $id = 1; $id <= 200; ++$id ) {
			maca_add_public_post_fixture( $id );
			if ( 'edits' === $mode ) { $b::handle_saved_post( $id, get_post( $id ) ); }
		}
		$GLOBALS['load_probe'] = 0;
		if ( 'full' === $mode ) { $b::request_manual_index_operation( 'start' ); }
		maca_assert( 0 === $reads && 0 === $GLOBALS['load_probe'], 'Low load: no guest traffic on save or planning, no full post hydration while planning.' );
		unset( $GLOBALS['load_probe'] );
		maca_queue_site_knowledge_inline_success( 2 );
		for ( $tick = 0; $tick < 2; ++$tick ) {
			$reads = 0;
			maca_run_site_knowledge_flush();
			$input = json_decode( $GLOBALS['maca_http_requests'][ $tick ]['args']['body'], true )['input'];
			maca_assert( ( 'full' === $mode ? 2 : 4 ) === $reads && array( $tick + 1 ) === array_column( $input['documents'], 'post_id' ), 'Low load: bounded visitor requests and ordered continuation on ' . $mode . ' tick ' . $tick );
		}
		unset( $GLOBALS['guest_transport'] );
		if ( 'full' === $mode ) {
			maca_queue_site_knowledge_inline_success( 30 );
			for ( $tick = 0; $tick < 30 && maca_legacy_full_cursor(); ++$tick ) { maca_run_site_knowledge_flush(); }
			$ids = array();
			foreach ( $GLOBALS['maca_http_requests'] as $request ) {
				$ids = array_merge( $ids, array_column( json_decode( $request['args']['body'], true )['input']['documents'], 'post_id' ) );
			}
			maca_assert( range( 1, 200 ) === $ids && ! maca_legacy_full_cursor(), 'REST recovery after splitting a slice: no duplicates, no gaps, original order.' );
		}
	}
} )();

// Public transport regression: the anonymous response, never the stored body, is authoritative.
( static function () {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	foreach ( array( 601 => 'post', 602 => 'page' ) as $id => $type ) {
		maca_add_public_post_fixture( $id, $type );
		$p = $GLOBALS['maca_posts'][ $id ];
		$p->post_content = $p->post_title = $p->post_excerpt = 'MEMBER_ONLY';
		$b::handle_saved_post( $id, $p );
	}
	$GLOBALS['guest_filter'] = static function ( $row ) {
		$row['title']['rendered'] = 'Guest';
		$row['excerpt']['rendered'] = 'HIDDEN';
		$row['content']['rendered'] = '<p>Visible</p><div hidden><span hidden>HIDDEN</span></div><span style="display:none">HIDDEN</span>[hide]HIDDEN[vip]HIDDEN[/vip][/hide]';
		return $row;
	};
	maca_queue_site_knowledge_inline_success();
	$b::flush_buffer();
	$wire = $GLOBALS['maca_http_requests'][0]['args']['body'] ?? '';
	maca_assert( array( 'Visible', 'Visible' ) === array_column( json_decode( $wire, true )['input']['documents'] ?? array(), 'content_excerpt' ) && ! str_contains( $wire, 'MEMBER_ONLY' ) && ! str_contains( $wire, 'HIDDEN' ), 'Guest view: posts and pages use only visible rendered fields.' );
	$GLOBALS['guest_filter'] = static function ( $row ) {
		$GLOBALS['uncached_posts'][601] = clone $GLOBALS['maca_posts'][601];
		$GLOBALS['uncached_posts'][601]->post_type = 'page';
		return $row;
	};
	$b::handle_saved_post( 601, get_post( 601 ) );
	$b::flush_buffer();
	unset( $GLOBALS['uncached_posts'] );
	maca_assert( 1 === count( $GLOBALS['maca_http_requests'] ) && 1 === $b::health_snapshot()['buffer_count'], 'Guest view: a post converted to a page during the read keeps its pending change.' );
	foreach ( array( 'id' => 700, 'status' => 'private', 'content' => array( 'protected' => true, 'rendered' => 'private' ) ) as $field => $value ) {
		$GLOBALS['guest_filter'] = static fn( $row ) => array_replace( $row, array( $field => $value ) );
		$b::handle_saved_post( 601, get_post( 601 ) );
		$b::flush_buffer();
		maca_assert( 1 === count( $GLOBALS['maca_http_requests'] ) && 1 === $b::health_snapshot()['buffer_count'], 'Guest view: invalid ' . $field . ' is neither a withdrawal nor a raw fallback.' );
	}
	$GLOBALS['guest_filter'] = static function ( $row ) {
		$row['title']['rendered'] = 'Guest';
		$row['content']['rendered'] = 'Visitor projection';
		return $row;
	};
	maca_queue_site_knowledge_inline_success();
	$payload = array( 'ability_name' => 'npcink-cloud/site-knowledge-sync', 'contract_version' => 'site_knowledge_sync.v1', 'execution_pattern' => 'whole_run_offload',
		'input' => array( 'contract_version' => 'site_knowledge_sync.v1', 'sync_mode' => 'refresh', 'write_posture' => 'suggestion_only', 'post_ids' => array( 601 ),
			'documents' => array( array( 'post_id' => 601, 'content_excerpt' => 'MEMBER_ONLY', 'content_hash' => 'STORED_HASH' ) ) ) );
	Npcink_Cloud_Site_Knowledge_Runtime_Bridge::dispatch_runtime( $payload );
	$wire = $GLOBALS['maca_http_requests'][1]['args']['body'] ?? '';
	maca_assert( str_contains( $wire, 'Visitor projection' ) && ! str_contains( $wire, 'MEMBER_ONLY' ) && ! str_contains( $wire, 'STORED_HASH' ), 'Toolbox: ignore supplied raw body and stored hash.' );
	$stale = $b::public_source( array( 'source_type' => 'post', 'source_id' => 601 ) );
	$GLOBALS['guest_filter'] = static fn( $row ) => array_replace( $row, array( 'content' => array( 'protected' => false, 'rendered' => 'Now restricted' ) ) );
	$check = new ReflectionMethod( $b, 'replay_still_public' );
	$check->setAccessible( true );
	maca_assert( ! $check->invoke( null, array( 'documents' => array( $stale ) ) ), 'Guest view: an old snapshot cannot be replayed once visibility changes.' );
	$GLOBALS['guest_filter'] = static fn( $row ) => array_replace( $row, array( 'id' => 999 ) );
	$b::request_manual_index_operation( 'rebuild' );
	$b::flush_buffer();
	maca_assert( 2 === count( $GLOBALS['maca_http_requests'] ), 'Guest view: never dispatch the destructive first batch after an incomplete anonymous read.' );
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
	$single = new ReflectionMethod( $b, 'anonymous_article' );
	$single->setAccessible( true );
	maca_assert( 'Visitor only' === ( $single->invoke( null, 601 )['content_excerpt'] ?? null ), 'Guest fallback: native article uses the same visitor reader.' );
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
	maca_add_public_post_fixture( 604 );
	get_post( 604 )->post_status = 'private';
	$b::handle_post_status_transition( 'private', 'publish', get_post( 604 ) );
	for ( $i = 1001; $i <= 1500; $i++ ) {
		maca_add_public_post_fixture( $i );
		$b::handle_saved_post( $i, get_post( $i ) );
	}
	maca_assert( in_array( 604, get_option( $b::BUFFER_OPTION )['post_ids'], true ), 'Overflow: preserve private withdrawal ahead of ordinary edits.' );
	maca_reset_site_knowledge_bridge_state();
	maca_seed_settings( true );
	maca_add_public_post_fixture( 603 );
	for ( $i = 1; $i <= 201; $i++ ) {
		$c = (object) array( 'comment_ID' => $i, 'comment_post_ID' => 603, 'comment_approved' => 1 === $i ? '0' : '1', 'comment_content' => str_repeat( '😀', 450 ) );
		$GLOBALS['maca_comments'][ $i ] = $c;
		$b::handle_comment_status_transition( 1 === $i ? 'unapproved' : 'approved', 1 === $i ? 'approved' : 'unapproved', $c );
	}
	maca_queue_site_knowledge_inline_success( 10 );
	for ( $i = 0; $i < 10 && $b::health_snapshot()['buffer_count']; ++$i ) { $b::flush_buffer(); }
	$ids = $withdrawals = array();
	foreach ( $GLOBALS['maca_http_requests'] as $request ) {
		$wire = $request['args']['body'];
		$input = json_decode( $wire, true )['input'];
		maca_assert( strlen( $wire ) < 900000, 'Comments: escaped request fits wire budget.' );
		$ids = array_merge( $ids, array_column( $input['comments'] ?? array(), 'comment_id' ) );
		$withdrawals = array_merge( $withdrawals, $input['withdrawn_comment_ids'] );
	}
	maca_assert( array( 1 ) === $withdrawals && 199 === count( array_unique( $ids ) ) && 199 === count( $ids ) && ! $b::health_snapshot()['buffer_count'], 'Comments: preserve withdrawal and acknowledge only the sent revisions.' );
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
