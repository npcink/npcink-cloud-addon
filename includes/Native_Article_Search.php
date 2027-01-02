<?php
/** Read-only search for the Posts list. @package Npcink_Cloud_Addon\Search */

namespace Npcink_Cloud_Addon\Search;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Native_Search_List.php';

final class Native_Article_Search {
	use Native_Search_List {
		filter_list as private legacy_list;
	}

	private bool $stale = false;

	private const SCREEN = 'edit-post';

	private const ACTION        = 'npcink_cloud_native_article_search';
	private const SURFACE       = 'wordpress_native_articles_v1';
	private const LIMIT         = 5;
	private const HYBRID_LIMIT  = 50;
	private const KEYWORD_LIMIT = 500;
	private const TIMEOUT       = 20;

	public function register_hooks(): void {
		add_action( 'pre_get_posts', array( $this, 'filter_list' ), 99 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'ajax' ) );
	}

	/** @phpstan-impure Consent or search access may change during dispatch. */
	private function allowed(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'edit_posts' )
			&& function_exists( 'npcink_cloud_addon_dispatch_site_knowledge_runtime' )
			&& is_callable( array( 'Npcink_Cloud_Addon_Settings', 'is_site_knowledge_delivery_enabled' ) )
			&& \Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled()
			&& ( in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
				|| ( 'production' === wp_get_environment_type()
					&& function_exists( 'npcink_cloud_addon_site_knowledge_change_bridge_health' )
					&& true === ( npcink_cloud_addon_site_knowledge_change_bridge_health()['article_search_enabled'] ?? false ) ) );
	}

	public function enqueue( string $hook ): void {
		if ( 'edit.php' !== $hook || self::SCREEN !== ( get_current_screen()->id ?? '' ) || ! $this->allowed() ) {
			return;
		}
		$file = 'assets/native-description-search.js';
		wp_enqueue_script( self::ACTION, plugins_url( $file, NPCINK_CLOUD_ADDON_FILE ), array(), NPCINK_CLOUD_ADDON_VERSION, true );
		wp_localize_script(
			self::ACTION,
			'npcinkArticleSearch',
			array(
				'action'      => self::ACTION,
				'nonce'       => wp_create_nonce( self::ACTION ),
				'stale'       => $this->stale,
				'placeholder' => __( 'Search by keyword or description', 'npcink-cloud-addon' ),
				'local'       => __( 'Keywords only', 'npcink-cloud-addon' ),
				'hint'        => __( 'Smart search sends your query to Cloud and may incur charges. Only published posts are searched. Do not enter private information.', 'npcink-cloud-addon' ),
				'notice'      => __( 'Smart search · Cloud may charge', 'npcink-cloud-addon' ),
				'waiting'     => __( 'Still searching…', 'npcink-cloud-addon' ),
				'cancel'      => __( 'Stop waiting', 'npcink-cloud-addon' ),
				'loading'     => __( 'Loading results…', 'npcink-cloud-addon' ),
				'fallback'    => __( 'Smart search unavailable. Showing keyword matches only.', 'npcink-cloud-addon' ),
				'limited'     => __( 'Showing up to 500 keyword matches. Refine your search or use Keywords only to see all keyword matches.', 'npcink-cloud-addon' ),
				'expired'     => __( 'These results expired. Search again.', 'npcink-cloud-addon' ),
				'reset'       => __( 'All posts', 'npcink-cloud-addon' ),
				'empty'       => __( 'No matching posts. The current list is unchanged.', 'npcink-cloud-addon' ),
				'busy'        => __( 'Looking for relevant posts…', 'npcink-cloud-addon' ),
				'error'       => __( 'Description search is unavailable. Try again later or use keyword search.', 'npcink-cloud-addon' ),
				'blocked'     => __( 'Check the description for credentials or excessive length. Nothing was sent to Cloud.', 'npcink-cloud-addon' ),
				'degraded'    => __( 'Reranking unavailable. Showing related posts in the original search order.', 'npcink-cloud-addon' ),
			)
		);
	}

	public function ajax(): void {
		if ( ! $this->allowed() || ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		$raw   = isset( $_POST['query'] ) && is_string( $_POST['query'] ) ? wp_unslash( $_POST['query'] ) : '';
		$query = self::checked_query( $raw );
		if ( null === $query ) {
			wp_send_json_error( null, 422 );
		}
		// Use the Addon facade before generic normalization can drop evidence or rows.
		$hybrid   = isset( $_POST['hybrid'] ) && '1' === $_POST['hybrid'];
		$limit    = $hybrid ? self::HYBRID_LIMIT : self::LIMIT;
		$verified = $this->lookup( $query, $limit );
		if ( ! $this->allowed() ) {
			wp_send_json_error( null, 403 );
		}
		$ids = $verified['ids'] ?? array();
		if ( $hybrid ) {
			$this->hybrid( $query, $ids, $verified );
		}
		if ( null === $verified ) {
			wp_send_json_error( null, 503 );
		}
		wp_send_json_success(
			array(
				'items'    => $ids,
				'degraded' => $verified['degraded'],
			)
		);
	}

	/** Explicit callers must also authorize the outbound search and its cost. */
	public function public_matches( string $raw, callable $grant ): ?array {
		if ( ! $this->allowed() || ! $grant() ) {
			return null;
		}
		$query = self::checked_query( $raw );
		return null === $query ? null : $this->lookup( $query, self::LIMIT, $grant );
	}

	private static function checked_query( string $raw ): ?string {
		$query = sanitize_text_field( $raw );
		if ( '' === $query || strlen( $raw ) > 800 ) {
			return null;
		}
		// Unlike editor scans, block even advisory assignments in a short outbound query.
		foreach ( array_unique( array( $raw, $query ) ) as $text ) {
			if ( self::unsafe_query( $text ) ) {
				return null;
			}
		}
		return $query;
	}

	private function lookup( string $query, int $limit, ?callable $grant = null ): ?array {
		$response = npcink_cloud_addon_dispatch_site_knowledge_runtime(
			array(
				'ability_name'        => 'npcink-cloud/site-knowledge-search',
				'contract_version'    => 'site_knowledge_search.v1',
				'execution_pattern'   => 'inline',
				'data_classification' => 'public_site_content',
				'storage_mode'        => 'result_only',
				'retention_ttl'       => 86400,
				'timeout_seconds'     => self::TIMEOUT,
				'retry_max'           => 0,
				'policy'              => array( 'allow_fallback' => false ),
				'input'               => array(
					'contract_version'       => 'site_knowledge_search.v1',
					'search_surface'         => self::SURFACE,
					'query'                  => $query,
					'intent'                 => 'site_search',
					'result_granularity'     => 'document',
					'max_results'            => $limit,
					'filters'                => array(
						'post_types'   => array( 'post' ),
						'source_types' => array( 'post' ),
						'status'       => array( 'publish' ),
					),
					'write_posture'          => 'suggestion_only',
					'direct_wordpress_write' => false,
				),
			)
		);
		if ( ! $this->allowed() || ( $grant && ! $grant() ) ) {
			return null;
		}
		$verified = is_array( $response ) ? self::verify( $response, $limit ) : null;
		if ( null === $verified ) {
			return null;
		}
		$ids = array();
		foreach ( $verified['ids'] as $id ) {
			if ( $grant && ( ! $this->allowed() || ! $grant() ) ) {
				return null;
			}
			if ( $this->visible( $id, null !== $grant ) ) {
				$ids[] = $id;
			}
		}
		$verified['ids'] = $ids;
		return $grant && ( ! $this->allowed() || ! $grant() ) ? null : $verified;
	}

	private function result_key( string $token ): string {
		return 'npcink_posts_' . get_current_user_id() . '_' . $token;
	}

	/** Keep only a short-lived ID snapshot. Neither query nor article text is cached. */
	private function hybrid( string $query, array $ids, ?array $verified ): void {
		$matches = get_posts(
			array(
				's'                => $query,
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'has_password'     => false,
				'fields'           => 'ids',
				'posts_per_page'   => self::KEYWORD_LIMIT + 1,
				'orderby'          => 'relevance',
				'suppress_filters' => false,
				'cache_results'    => false,
			)
		);
		$all     = array_merge( array_slice( $ids, 0, 3 ), array_slice( $matches, 0, self::KEYWORD_LIMIT ), array_slice( $ids, 3 ) );
		$token   = wp_generate_password( 32, false );
		if ( $all && ! set_transient( $this->result_key( $token ), wp_parse_id_list( $all ), 600 ) ) {
			wp_send_json_error( null, 503 );
		}
		wp_send_json_success(
			array(
				'token'    => $all ? $token : '',
				'limited'  => count( $matches ) > self::KEYWORD_LIMIT,
				'fallback' => null === $verified,
				'degraded' => $verified['degraded'] ?? false,
			)
		);
	}

	public function filter_list( \WP_Query $query ): void {
		$token = filter_input( INPUT_GET, 'npcink_results', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( null === $token ) {
			$this->legacy_list( $query );
			return;
		}
		if ( ! is_admin() || ! $query->is_main_query() || self::SCREEN !== ( get_current_screen()->id ?? '' ) ) {
			return;
		}
		$stored      = is_string( $token ) && preg_match( '/^[a-zA-Z0-9]{32}$/D', $token ) && $this->allowed()
			? get_transient( $this->result_key( $token ) ) : false;
		$ids         = array();
		$this->stale = ! is_array( $stored );
		if ( is_array( $stored ) && count( $stored ) <= self::KEYWORD_LIMIT + self::HYBRID_LIMIT ) {
			foreach ( array_chunk( $stored, 100 ) as $batch ) {
				_prime_post_caches( $batch, false, false );
				foreach ( $batch as $id ) {
					if ( is_int( $id ) && $id > 0 && $this->visible( $id ) ) {
						$ids[] = $id;
					}
				}
			}
		}
		if ( $query->get( 'post__in' ) ) {
			$ids = array_intersect( $ids, wp_parse_id_list( $query->get( 'post__in' ) ) );
		}
		$ids = array_diff( $ids, wp_parse_id_list( $query->get( 'post__not_in' ) ) );
		$query->set( 'post__in', $ids ? array_values( $ids ) : array( 0 ) );
		$query->set( 'post_status', 'publish' );
		$query->set( 'has_password', false );
	}

	private function visible( int $id, bool $public_only = false ): bool {
		$post = get_post( $id );
		return $post && 'post' === $post->post_type && 'publish' === $post->post_status
			&& '' === $post->post_password && current_user_can( 'edit_post', $id )
			&& ( ! $public_only || ( is_post_publicly_viewable( $post ) && current_user_can( 'read_post', $id ) ) );
	}

	/** Validate the entire raw document list before reading even one local object. */
	private static function verify( array $response, int $limit ): ?array {
		$data   = $response['data'] ?? null;
		$result = $data['result'] ?? null;
		if ( 'ok' !== ( $response['status'] ?? null ) || 'succeeded' !== ( $data['status'] ?? null )
			|| ! is_string( $data['run_id'] ?? null ) || '' === trim( $data['run_id'] )
			|| 'ready' !== ( $result['status'] ?? null ) || self::SURFACE !== ( $result['search_surface'] ?? null )
			|| false !== ( $result['direct_wordpress_write'] ?? null ) || 'suggestion_only' !== ( $result['write_posture'] ?? null )
			|| 'site_search' !== ( $result['intent'] ?? null ) || 'document' !== ( $result['result_granularity'] ?? null ) ) {
			return null;
		}
		foreach ( array( $response, $data, $result ) as $level ) {
			if ( ! empty( $level['error_code'] ) || ! empty( $level['error_message'] ) || ! empty( $level['error'] ) || ! empty( $level['fallback'] ) ) {
				return null;
			}
		}
		$rows = $result['results'] ?? null;
		$rank = $result['rerank'] ?? null;
		if ( ! is_array( $rows ) || count( $rows ) > $limit || array_values( $rows ) !== $rows || ! is_array( $rank )
			|| ( isset( $result['retrieval_readiness'] ) && 'ready' !== ( $result['retrieval_readiness']['status'] ?? null ) )
			|| ( isset( $result['result_grouping']['returned_count'] ) && count( $rows ) !== $result['result_grouping']['returned_count'] )
			|| ( $rows && isset( $result['evidence_gate'] ) && 'passed' !== ( $result['evidence_gate']['status'] ?? null ) ) ) {
			return null;
		}
		$ids = array();
		foreach ( $rows as $row ) {
			$id = $row['post_id'] ?? null;
			if ( ! is_int( $id ) || $id < 1 || isset( $ids[ $id ] ) || 'post' !== ( $row['source_type'] ?? null )
				|| $id !== ( $row['source_id'] ?? null ) || ! empty( $row['error'] ) || ! empty( $row['error_code'] ) || ! empty( $row['error_message'] ) ) {
				return null;
			}
			$ids[ $id ] = $id;
		}
		if ( ! self::valid_rerank( $rank, count( $ids ), $limit ) ) {
			return null;
		}
		return array(
			'ids'      => array_values( $ids ),
			'degraded' => 'failed' === $rank['status'],
		);
	}

	/** Cloud aggregates groups and counts distinct eligible documents before truncation. */
	private static function valid_rerank( array $rank, int $returned, int $limit ): bool {
		$count    = $rank['candidate_count'] ?? null;
		$status   = $rank['status'] ?? null;
		$reason   = $rank['reason'] ?? '';
		$fallback = $rank['fallback'] ?? '';
		if ( ! is_int( $count ) || min( $limit, $count ) !== $returned || ! is_string( $reason ) || ! empty( $rank['abstained'] ) ) {
			return false;
		}
		if ( 'failed' === $status ) {
			return $count > 1 && 'vector_order' === $fallback && in_array( $reason, array( 'timeout', 'busy', 'invalid_response', 'provider_error' ), true );
		}
		if ( '' !== $fallback || ! empty( $rank['error_code'] ) || ! empty( $rank['error'] ) || ! empty( $rank['error_message'] ) ) {
			return false;
		}
		if ( 0 === $returned ) {
			return 0 === $count && 'skipped' === $status && 'no_candidates' === $reason;
		}
		return match ( $status ) {
			'applied' => $count > 1 && '' === $reason && is_string( $rank['provider'] ?? null ) && '' !== trim( $rank['provider'] ),
			'disabled' => '' === $reason,
			'skipped' => 'not_enough_candidates' === $reason,
			default => false,
		};
	}
}
