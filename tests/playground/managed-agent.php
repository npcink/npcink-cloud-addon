<?php
/** Disposable Playground only. Exercise Core WP_Http with synthetic Cloud replies. */
declare(strict_types=1);

if ( ! defined( 'NPCINK_G1_FIXTURE' ) || true !== NPCINK_G1_FIXTURE || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'G1: isolated fixture required' );
}
$check = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( 'G1: ' . $label ); }
};
$check( class_exists( \Npcink_Cloud_Addon\Search\Native_Article_Search::class ), 'Addon search reader' );
$admin = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admin[0] );
$base = 'http://127.0.0.1:1';
$settings = array(
	'base_url' => $base, 'site_id' => 'site_test', 'key_id' => 'key_test',
	'secret' => str_repeat( 'T', 32 ), 'verified' => true, 'site_knowledge_delivery_enabled' => true,
);
$check( Npcink_Cloud_Addon_Settings::write_settings( $settings ), 'fixture settings' );
$actions = array();
$mode = 'ok';
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$actions, &$mode, $settings, $base, $check ) {
	$path = wp_parse_url( $url, PHP_URL_PATH );
	$check( false === $pre && $base . $path === $url && in_array( $path, array( '/v1/runtime/managed-agent', '/v1/runtime/execute' ), true ), 'unexpected target' );
	$check( 'POST' === $args['method'] && 0 === $args['redirection'] && empty( $args['cookies'] ), 'unsafe request' );
	$h = $args['headers'];
	$canonical = implode( "\n", array( 'POST', $path, 'site_test', 'key_test', $h['X-Npcink-Timestamp'], $h['X-Npcink-Nonce'], $h['Idempotency-Key'], $h['traceparent'], hash( 'sha256', $args['body'] ) ) );
	$check( hash_equals( hash_hmac( 'sha256', $canonical, $settings['secret'] ), $h['X-Npcink-Signature'] ), 'signature' );
	$body = json_decode( $args['body'], true, 16, JSON_THROW_ON_ERROR );
	$action = '/v1/runtime/execute' === $path ? 'execute' : $body['action'];
	$actions[] = $action;
	$search_key = 'managed-search-' . md5( 'normal' );
	if ( 'execute' === $action ) {
		$check( 'search' === $mode && $h['Idempotency-Key'] === $search_key && 'topic' === $body['input']['query'], 'signed search key' );
		$data = array( 'run_id' => 'run_playground', 'status' => 'succeeded', 'result' => array(
			'status' => 'ready', 'search_surface' => 'wordpress_native_articles_v1', 'intent' => 'site_search',
			'result_granularity' => 'document', 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false,
			'results' => array(), 'rerank' => array( 'status' => 'skipped', 'candidate_count' => 0, 'reason' => 'no_candidates' ),
		) );
	} else {
		$data = array( 'task_id' => $body['task_id'], 'status' => 'running' );
		if ( 'poll' === $action && in_array( $mode, array( 'search', 'missing-key' ), true ) ) {
			$call = array( 'name' => 'search_articles', 'id' => 'call1', 'input' => array( 'query' => 'topic' ) );
			if ( 'search' === $mode ) { $call['search_key'] = $search_key; }
			$data['status'] = 'waiting';
			$data['calls'] = array( $call );
		} elseif ( 'submit' === $action ) {
			$result = $body['results'][0];
			$check( 'call1' === $result['id'] && 'run_playground' === $result['search_run_id'] && array() === $result['data']['matches']
				&& ! isset( $result['data']['search_run_id'] ) && ! str_contains( $args['body'], $search_key ), 'search receipt' );
		}
	}
	if ( 'lost' === $mode ) { return new WP_Error( 'http_request_failed', 'lost receipt' ); }
	if ( 'revoke' === $mode ) {
		$settings['site_knowledge_delivery_enabled'] = false;
		Npcink_Cloud_Addon_Settings::write_settings( $settings );
	}
	$denied = 'denied' === $mode;
	return array(
		'headers' => array( 'content-type' => 'application/json' ),
		'response' => array( 'code' => $denied ? 403 : 200 ),
		'body' => wp_json_encode( $denied ? array( 'status' => 'error', 'error_code' => 'managed_agent.disabled' ) : array(
			'status' => 'ok', 'data' => $data,
		) ),
	);
}, 10, 3 );
$send = static function ( string $id, string $action = 'start' ) {
	$input = array( 'task_id' => md5( $id ), 'action' => $action );
	if ( 'start' === $action ) { $input['task'] = 'Review the fixture articles'; }
	return apply_filters( 'npcink_managed_agent_step', null, $input );
};
$check( is_wp_error( $send( 'default' ) ) && ! $actions, 'disabled by default' );
define( 'NPCINK_MANAGED_AGENT_PILOT', true );
$check( 'running' === ( $send( 'normal' )['status'] ?? '' ), 'start' );
$mode = 'denied';
$check( 'cloud_managed_agent_disabled' === $send( 'blocked' )->get_error_code(), '403' );
$mode = 'lost';
$check( 'managed_agent_receipt_unknown' === $send( 'lost' )->get_error_code(), 'unknown' );
$check( is_wp_error( $send( 'lost' ) ) && 3 === count( $actions ), 'no duplicate start' );
$mode = 'ok';
$check( 'running' === ( $send( 'lost', 'poll' )['status'] ?? '' ), 'poll only' );
$mode = 'missing-key';
$check( 'managed_agent_call_rejected' === $send( 'normal', 'poll' )->get_error_code(), 'reject unkeyed search' );
$mode = 'search';
$check( 'running' === ( $send( 'normal', 'poll' )['status'] ?? '' ), 'keyed search and submit' );
$check( 'managed_agent_call_rejected' === $send( 'normal', 'poll' )->get_error_code(), 'reject replay' );
$mode = 'revoke';
$check( 'managed_agent_denied' === $send( 'normal', 'poll' )->get_error_code(), 'discard after revocation' );
$check( is_wp_error( $send( 'normal', 'poll' ) ) && array( 'start', 'start', 'start', 'poll', 'poll', 'poll', 'execute', 'submit', 'poll', 'poll' ) === $actions, 'no dispatch after revocation' );
$check( ! has_filter( 'pre_http_request', 'wire' ), 'no harness relay' );
file_put_contents( '/g1-evidence/result.json', wp_json_encode( array( 'wp' => get_bloginfo( 'version' ), 'actions' => $actions, 'passed' => true ) ) );
