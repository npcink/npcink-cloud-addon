<?php
/** Included by managed-agent-harness.php --g2. Synthetic signed wire only. */
if ( 'cli' !== PHP_SAPI || empty( $g2 ) ) { exit( 1 ); }
foreach ( array( 'start', 'poll', 'no-key', 'bad-key', 'no-run', 'revoke', 'lost', 'hidden', 'empty' ) as $case ) {
	maca_set_site_knowledge_delivery_enabled( true );
	$events = array();
	$id = md5( $case );
	$start['task_id'] = $poll['task_id'] = $id;
	$running = array( 'task_id' => $id, 'status' => 'running' );
	$search = waiting( 'search_articles', array( 'query' => 'topic' ) );
	$expected_key = 'managed-search-' . $id;
	$rows = 'empty' === $case ? array() : array( array( 'post_id' => 1, 'source_id' => 1, 'source_type' => 'post' ) );
	$receipt = array( 'status' => 'succeeded', 'run_id' => 'run_' . $case, 'result' => array(
		'status' => 'ready', 'search_surface' => 'wordpress_native_articles_v1', 'intent' => 'site_search',
		'result_granularity' => 'document', 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false,
		'results' => $rows, 'rerank' => $rows ? array( 'status' => 'disabled', 'candidate_count' => 1 ) : array( 'status' => 'skipped', 'reason' => 'no_candidates', 'candidate_count' => 0 ),
	) );
	$posts[1]->post_password = 'hidden' === $case ? 'private' : '';
	if ( 'no-key' === $case ) { unset( $search['calls'][0]['search_key'] ); }
	if ( 'bad-key' === $case ) { $search['calls'][0]['search_key'] = 'runtime_override'; }
	if ( 'no-run' === $case ) { unset( $receipt['run_id'] ); }
	$first = 'start' === $case;
	if ( ! $first ) { maca_assert( $running === step( $start, $running ), "$case starts" ); }
	$expected = $first ? array( 'start' ) : array( 'start', 'poll' );
	$r = step( $first ? $start : $poll, $search, $receipt, $running );
	if ( in_array( $case, array( 'no-key', 'bad-key' ), true ) ) {
		maca_assert( is_wp_error( $r ) && $expected === $events, "$case rejected before execute" );
		continue;
	}
	$expected[] = 'execute';
	if ( in_array( $case, array( 'revoke', 'no-run', 'hidden' ), true ) ) {
		maca_assert( is_wp_error( $r ) && $events === $expected, "$case no submit" );
		if ( 'revoke' === $case ) { maca_assert( is_wp_error( step( $poll ) ) && $events === $expected, 'No poll after revoke' ); }
		continue;
	}
	$expected[] = 'submit';
	$body = last_body();
	$entry = $body['results'][0] ?? array();
	maca_assert( $expected === $events && $id === $body['task_id'] && 'call1' === $entry['id'] && $receipt['run_id'] === $entry['search_run_id']
		&& ! isset( $entry['data']['search_run_id'] ) && ! str_contains( wp_json_encode( $body ), $expected_key )
		&& array_column( $rows, 'post_id' ) === array_column( $entry['data']['matches'], 'id' ), "$case signed search and receipt" );
	maca_assert( 'lost' === $case ? 'managed_agent_receipt_unknown' === $r->get_error_code() : $r === $running, "$case response" );
	foreach ( array( 'call1', 'changed' ) as $call_id ) {
		$search['calls'][0]['id'] = $call_id;
		$expected[] = 'poll';
		maca_assert( 'managed_agent_call_rejected' === step( $poll, $search )->get_error_code() && $events === $expected, "$case no duplicate search" );
	}
	$expected[] = 'poll';
	maca_assert( $running === step( $poll, $running ) && is_wp_error( step( $start ) ) && $events === $expected, "$case poll only, no restart" );
}
// A normal search after scoped dispatch must not inherit any managed key.
$case = 'ordinary';
$events = array();
$expected_key = null;
$replies = array( $receipt );
$native = ( new \Npcink_Cloud_Addon\Search\Native_Article_Search() )->public_matches( 'topic', static fn() => true );
maca_assert( array( 'execute' ) === $events && array() === ( $native['ids'] ?? null ), 'Normal search remains independent' );
