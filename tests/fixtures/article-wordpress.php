<?php
/**
 * Behavior tests for the Site Knowledge change bridge.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/helpers.php';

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
