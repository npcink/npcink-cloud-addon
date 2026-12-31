<?php
/** Offline Toolbox stand-in. Exercise the Addon bridge, not a fabricated tool receipt. */
namespace Npcink_Toolbox;

defined( 'ABSPATH' ) || exit;

final class Native_Article_Search {
	public function public_matches( string $query, callable $grant ): ?array {
		if ( ! $grant() ) {
			return null;
		}
		$response = \Npcink_Cloud_Site_Knowledge_Runtime_Bridge::dispatch_runtime( array(
			'ability_name' => 'npcink-cloud/site-knowledge-search',
			'contract_version' => 'site_knowledge_search.v1',
			'execution_pattern' => 'inline',
			'input' => array(
				'contract_version' => 'site_knowledge_search.v1', 'query' => $query,
				'search_surface' => 'wordpress_native_articles_v1', 'intent' => 'site_search',
				'result_granularity' => 'document', 'max_results' => 5,
				'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false,
			),
		) );
		if ( ! $grant() || ! is_array( $response ) || 'succeeded' !== ( $response['data']['status'] ?? null ) ) {
			return null;
		}
		$result = $response['data']['result'];
		return array( 'ids' => array_column( $result['results'], 'post_id' ), 'degraded' => 'failed' === $result['rerank']['status'] );
	}
}
