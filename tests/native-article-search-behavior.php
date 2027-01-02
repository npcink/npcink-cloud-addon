<?php
/** Real native AJAX + in-memory Addon envelope. No credentials, site, or network. */
namespace {
	function wp_get_environment_type() { return $GLOBALS['env'] ?? 'development'; }
	function npcink_cloud_addon_site_knowledge_change_bridge_health() {
		return array( 'article_delivery_enabled' => true, 'article_search_enabled' => $GLOBALS['search_access'] ?? false );
	}
	define( 'ABSPATH', __DIR__ );
	define( 'MINUTE_IN_SECONDS', 60 );
	class WP_Query {
		public array $vars = array();
		public function is_main_query() { return true; }
		public function get( $key ) { return $this->vars[$key] ?? array(); }
		public function set( $key, $value ) { $this->vars[$key] = $value; }
	}
	function check_contract( $valid, $message ) {
		if ( ! $valid ) {
			throw new LogicException( $message );
		}
	}
	$root = dirname( __DIR__ );
$media_search_js = (string) file_get_contents( $root . '/assets/native-description-search.js' );
$media_search_php = (string) file_get_contents( $root . '/includes/Native_Media_Search.php' );
check_contract( str_contains( $media_search_php, "'upload.php'" ) && str_contains( $media_search_php, 'check_ajax_referer' ) && str_contains( $media_search_php, 'Transport::search' ) && ! str_contains( $media_search_php, 'wp_ajax_nopriv' ), 'Media description search requires authenticated AJAX and the Addon transport.' );
check_contract( str_contains( $media_search_js, 'media-search-input' ) && str_contains( $media_search_js, 'post__in' ) && str_contains( $media_search_js, "description.type = 'checkbox'" ) && ! str_contains( $media_search_js, "type = 'search'" ) && ! str_contains( $media_search_js, 'innerHTML' ), 'Native media search reuses the WordPress search field and native result views.' );
check_contract( str_contains( $media_search_js, "nativeOnly() || field.value.trim() !== restored || event.submitter?.id !== 'post-query-submit'" ), 'Native keyword Enter must discard description IDs even when WordPress submits the filter button.' );

check_contract( str_contains( $media_search_js, "action:'query-attachments'" ) && str_contains( $media_search_js, 'completed === query' ) && str_contains( $media_search_php, 'Smart search · Cloud may charge' ) && str_contains( $media_search_js, "nativeOnly() ? '' : labels.notice" ) && str_contains( $media_search_php, 'screen_settings' ) && str_contains( $media_search_js, "labels.defaultDescription === '1'" ), 'Media defaults to native keywords, with opt-in description, repeat protection and tab-scoped query recall.' );

check_contract( str_contains( $media_search_js, 'resultText(data.token, query, {remember: !data.degraded && !data.fallback})' ) && str_contains( $media_search_js, 'resultText(token, null, {recent:true}) === query' ), 'Repeated Posts searches reuse only a recent matching successful snapshot.' );

	$plugin = (string) file_get_contents( $root . '/includes/bootstrap.php' );
	$native_search = (string) file_get_contents( $root . '/includes/Native_Article_Search.php' );
	$native_script = (string) file_get_contents( $root . '/assets/native-description-search.js' );
	check_contract( str_contains( $native_script, '#posts-filter .search-box input[name=s]' ) && ! str_contains( $native_script, "createElement('form')" ) && str_contains( $native_script, 'npcink_matches' ), 'Description search reuses the native posts field and results.' );
	check_contract( str_contains( $plugin, 'NPCINK_TOOLBOX_NATIVE_ARTICLE_PILOT' ) && str_contains( $plugin, "wp_get_environment_type(), array( 'local', 'development' )" ) && str_contains( $native_search, "'edit-post'" ), 'Development retains the opt-in Posts list pilot.' );
	check_contract( str_contains( $native_search, "current_user_can( 'manage_options' )" ) && str_contains( $native_search, 'check_ajax_referer' ) && str_contains( $native_search, 'self::unsafe_query' ) && str_contains( $native_search, 'is_site_knowledge_delivery_enabled' ), 'Native article search requires operator permission, consent, nonce and outbound screening.' );
	check_contract( str_contains( $native_search, 'wordpress_native_articles_v1' ) && str_contains( $native_search, "'vector_order' ===" ) && ! str_contains( $native_search, "'ollama'" ) && str_contains( $native_search, "'succeeded' !==" ) && str_contains( $native_search, "current_user_can( 'edit_post'," ) && str_contains( $native_search, 'post_password' ) && ! str_contains( $native_script, 'innerHTML' ), 'Native article search excludes unverified fallback and projects only locally authorized objects.' );

	function npcink_cloud_addon_dispatch_site_knowledge_runtime( $payload ) {
		++$GLOBALS['calls'];
		if ( str_starts_with( $GLOBALS['case'], 'during-' ) ) { $GLOBALS['search_access'] = false; }
		$input = $payload['input'];
		if ( 'npcink-cloud/site-knowledge-search' !== $payload['ability_name'] || 'site_knowledge_search.v1' !== $payload['contract_version']
			|| 'inline' !== $payload['execution_pattern']
			|| false !== $payload['policy']['allow_fallback'] || 0 !== $payload['retry_max'] || $payload['contract_version'] !== $input['contract_version']
			|| 'wordpress_native_articles_v1' !== $input['search_surface'] || 'document' !== $input['result_granularity']
			|| 'site_search' !== $input['intent'] || ( isset( $_POST['hybrid'] ) ? 50 : 5 ) !== $input['max_results'] || 'suggestion_only' !== $input['write_posture']
			|| false !== $input['direct_wordpress_write'] || $GLOBALS['expected_query'] !== $input['query']
			|| array( 'post_types' => array( 'post' ), 'source_types' => array( 'post' ), 'status' => array( 'publish' ) ) !== $input['filters'] ) {
			throw new LogicException( 'Scope changed' );
		}
		return $GLOBALS['envelope'];
	}
}
namespace Npcink_Cloud_Addon\Search {
	require_once dirname( __DIR__ ) . '/includes/class-cloud-site-knowledge-runtime-bridge.php';
	require_once dirname( __DIR__ ) . '/includes/Native_Article_Search.php';

	final class Permission {
		public static function is_site_knowledge_delivery_enabled(): bool { return 'consent' !== $GLOBALS['case']; }
	}
	class_alias( Permission::class, 'Npcink_Cloud_Addon_Settings' );
	function current_user_can( $cap, $id = 0 ) { return $cap !== $GLOBALS['case'] && 6 !== $id; }
	function check_ajax_referer() { return 'nonce' !== $GLOBALS['case']; }
	function wp_unslash( $s ) { return $s; }
	function sanitize_text_field( $s ) { return trim( strip_tags( $s ) ); }
	function get_post( $id ) {
		$GLOBALS['reads'][] = $id;
		return 2 === $id ? null : (object) array(
			'post_title' => 'Local title', 'post_type' => 3 === $id ? 'page' : 'post',
			'post_status' => 4 === $id ? 'draft' : 'publish', 'post_password' => 5 === $id ? 'private' : '',
		);
	}
	function wp_send_json_error( $data, $status ) { throw new \RuntimeException( json_encode( $data ), $status ); }
	function wp_send_json_success( $items ) { throw new \RuntimeException( json_encode( $items ), 200 ); }
	function __( $text ) { return $text; }

	function check_ajax( $case, $envelope, $status, $read_ids = array(), $visible = array(), $degraded = false, $query = 'Find a post' ) {
		$GLOBALS['case'] = $case;
		$GLOBALS['envelope'] = $envelope;
		$GLOBALS['reads'] = array();
		$GLOBALS['calls'] = 0;
		$GLOBALS['expected_query'] = $query;
		$_POST = array( 'query' => $query, 'max_results' => 100, 'search_surface' => 'media' );
		$during = str_starts_with( $case, 'during-' );
		if ( 'during-hybrid' === $case ) { $_POST['hybrid'] = '1'; }
		try {
			( new Native_Article_Search() )->ajax();
			throw new \LogicException( 'Expected termination' );
		} catch ( \RuntimeException $e ) {
			$expected = 200 === $status ? array( 'items' => $visible, 'degraded' => $degraded ) : null;
			if ( $status !== $e->getCode() || $expected !== json_decode( $e->getMessage(), true ) || $GLOBALS['reads'] !== $read_ids
				|| $GLOBALS['calls'] !== ( ! $during && in_array( $status, array( 403, 422 ), true ) ? 0 : 1 ) ) {
				throw new \LogicException( 'Failed: ' . $case );
			}
		}
		++$GLOBALS['checked'];
	}
	$GLOBALS['checked'] = 0;
	foreach ( array( 'manage_options' => 403, 'edit_posts' => 403, 'consent' => 403, 'nonce' => 403 ) as $case => $expected ) {
		check_ajax( $case, null, $expected );
	}

	$token = str_repeat( 'abcd', 12 );
	foreach ( array(
		'bare' => '查找 pk-' . $token, 'upper' => 'SK-' . $token,
		'entity' => 'pk&#45;' . $token, 'joined' => 's<b>k</b>-' . $token,
		'raw' => '<b title="pk-' . $token . '">Find a post</b>',
		'password' => 'password=' . $token, 'bearer' => 'Bearer ' . $token,
		'dot_sk' => 'sk-abcd.' . $token, 'dot_pk' => 'pk-abcd.' . $token,
		'bearer_symbols' => 'Bearer abcd+/~efghijklmnop==', 'entity_prefix' => '&#65;sk-' . $token,
		'private' => '-----BEGIN PRIVATE KEY-----',
	) as $case => $query ) {
		check_ajax( $case, null, 422, array(), array(), false, $query );
	}

	$fixture = static function ( array $ids, array $rank ): array {
		$rows = array_map( static fn( $id ) => array( 'post_id' => $id, 'source_id' => $id, 'source_type' => 'post', 'title' => 'Remote', 'url' => 'https://remote.test/' ), $ids );
		$result = array(
			'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false,
			'status' => 'ready', 'intent' => 'site_search', 'search_surface' => 'wordpress_native_articles_v1',
			'result_granularity' => 'document', 'results' => $rows, 'rerank' => $rank,
		);
		return array( 'status' => 'ok', 'data' => array( 'status' => 'succeeded', 'run_id' => 'run_mock', 'result' => $result ) );
	};
	$applied = array( 'status' => 'applied', 'provider' => 'siliconflow', 'candidate_count' => 2 );
	$failed = array( 'status' => 'failed', 'fallback' => 'vector_order', 'candidate_count' => 2, 'reason' => 'timeout' );
	$skip = array( 'status' => 'skipped', 'reason' => 'not_enough_candidates', 'candidate_count' => 1 );
	$zero = array( 'status' => 'skipped', 'reason' => 'no_candidates', 'candidate_count' => 0 );
	$ids = array( 9, 1 );
	$base = $fixture( $ids, $applied );
	check_ajax( 'valid', $base, 200, $ids, $ids );
	function is_post_publicly_viewable( $post ) { return 'hidden' !== $GLOBALS['case']; }
	$search = new Native_Article_Search();
	check_contract( $search->public_matches( 'Find a post', fn() => true ) === array( 'ids' => $ids, 'degraded' => false ), 'public IDs only' );
	$GLOBALS['case'] = 'hidden';
	check_contract( array() === $search->public_matches( 'Find a post', fn() => true )['ids'], 'hidden article excluded' );
	$before_calls = $GLOBALS['calls'];
	check_contract( null === $search->public_matches( 'sk-' . $token, fn() => true ), 'sensitive query denied' );
	$GLOBALS['case'] = 'consent';
	check_contract( null === $search->public_matches( 'Find a post', fn() => true ) && $before_calls === $GLOBALS['calls'], 'consent required before dispatch' );
	foreach ( array( 'mcp', 'workspace' ) as $entry ) {
		$GLOBALS['case'] = 'valid';
		$GLOBALS['reads'] = array();
		$GLOBALS['calls'] = 0;
		check_contract( null === $search->public_matches( 'Find a post', fn() => 0 === $GLOBALS['calls'] ) && ! $GLOBALS['reads'] && 1 === $GLOBALS['calls'], $entry . ' revoked during dispatch' );
	}
	$GLOBALS['env'] = 'production';
	check_ajax( 'delivery-only', null, 403 );
	$GLOBALS['search_access'] = 'true';
	check_ajax( 'wrong-type', null, 403 );
	$GLOBALS['search_access'] = true;
	check_ajax( 'authorized', $base, 200, $ids, $ids );
	$GLOBALS['case'] = 'during-public';
	$GLOBALS['reads'] = array();
	check_contract( null === $search->public_matches( 'Find a post', fn() => true ) && ! $GLOBALS['reads'] && 2 === $GLOBALS['calls'], 'Revoked before any local object read' );
	$GLOBALS['search_access'] = true;
	foreach ( array( 'manage_options', 'edit_posts', 'consent', 'nonce' ) as $case ) {
		check_ajax( $case, null, 403 );
	}
	foreach ( array( 'during-direct', 'during-hybrid' ) as $case ) {
		$GLOBALS['search_access'] = true;
		check_ajax( $case, $base, 403 );
		check_contract( empty( $GLOBALS['snap'] ), 'No snapshot after revocation.' );
	}
	$GLOBALS['search_access'] = false;
	check_ajax( 'revoked', null, 403 );
	unset( $GLOBALS['env'], $GLOBALS['search_access'] );
	check_ajax( 'other_provider', $fixture( $ids, array_replace( $applied, array( 'provider' => 'mock' ) ) ), 200, $ids, $ids );
	check_ajax( 'short', $fixture( array(), $zero ), 200, array(), array(), false, '查找 PK-123 教程' );
	check_ajax( 'zero', $fixture( array(), $zero ), 200 );
	check_ajax( 'singleton', $fixture( array( 9 ), $skip ), 200, array( 9 ), array( 9 ) );
	check_ajax( 'groups', $fixture( $ids, array_replace( $skip, array( 'candidate_count' => 2 ) ) ), 200, $ids, $ids );
	check_ajax( 'disabled', $fixture( $ids, array( 'status' => 'disabled', 'candidate_count' => 2 ) ), 200, $ids, $ids );
	check_ajax( 'degraded', $fixture( $ids, $failed ), 200, $ids, $ids, true );
	check_ajax( 'filtered_order', $fixture( array( 9, 4, 1 ), array_replace( $failed, array( 'candidate_count' => 3 ) ) ), 200, array( 9, 4, 1 ), $ids, true );
	check_ajax( 'stale', $fixture( range( 2, 6 ), array_replace( $applied, array( 'candidate_count' => 5 ) ) ), 200, range( 2, 6 ) );
	$five = array( 10, 9, 8, 7, 1 );
	check_ajax( 'truncated', $fixture( $five, array_replace( $applied, array( 'candidate_count' => 55 ) ) ), 200, $five, $five );
	foreach ( array_keys( $base['data']['result'] ) as $key ) {
		$bad = $base;
		unset( $bad['data']['result'][ $key ] );
		check_ajax( 'missing_' . $key, $bad, 503 );
	}
	foreach ( array( 'status' => 'not_ready', 'search_surface' => 'other', 'result_granularity' => 'chunk', 'intent' => 'internal_links',
		'direct_wordpress_write' => true, 'write_posture' => 'write', 'error' => 'failed', 'results' => 'bad', 'retrieval_readiness' => array( 'status' => 'empty_index' ),
		'evidence_gate' => array( 'status' => 'insufficient_evidence' ), 'result_grouping' => array( 'returned_count' => 1 ) ) as $key => $value ) {
		$bad = $base;
		$bad['data']['result'][ $key ] = $value;
		check_ajax( 'wrong_' . $key, $bad, 503 );
	}
	foreach ( array( 'status' => 'failed', 'run_id' => ' ', 'error_code' => 'failure', 'result' => null ) as $key => $value ) {
		$bad = $base;
		$bad['data'][ $key ] = $value;
		check_ajax( 'run_' . $key, $bad, 503 );
	}
	foreach ( array( 'source_type' => 'media', 'source_id' => 9, 'post_id' => '1', 'error' => 'bad', 'error_message' => 'bad' ) as $key => $value ) {
		$bad = $base;
		$bad['data']['result']['results'][1][ $key ] = $value;
		check_ajax( 'bad_second_' . $key, $bad, 503 );
	}
	foreach ( array( 'provider' => ' ', 'candidate_count' => '2', 'reason' => 'abstained', 'abstained' => true, 'fallback' => 'vector_order', 'error_code' => 'timeout', 'error_message' => 'bad' ) as $key => $value ) {
		check_ajax( 'bad_applied_' . $key, $fixture( $ids, array_replace( $applied, array( $key => $value ) ) ), 503 );
	}
	foreach ( array( 'fallback', 'timeout', 'failed', 'succeeded', 'skipped', 'unknown' ) as $status ) {
		check_ajax( 'status_' . $status, $fixture( $ids, array_replace( $applied, array( 'status' => $status ) ) ), 503 );
	}
	foreach ( array( 'transport' => null, 'outer' => array_replace( $base, array( 'status' => 'error' ) ),
		'duplicate' => $fixture( array( 9, 9 ), $applied ), 'too_many' => $fixture( range( 1, 6 ), array_replace( $applied, array( 'candidate_count' => 6 ) ) ),
		'zero_with_rows' => $fixture( $ids, $zero ), 'failed_empty' => $fixture( array(), $failed ), 'disabled_empty' => $fixture( array(), array( 'status' => 'disabled', 'candidate_count' => 0 ) ),
		'abstained' => $fixture( array(), array_replace( $applied, array( 'reason' => 'abstained' ) ) ), 'old' => $base['data']['result'],
		'other_provider_fallback' => $fixture( $ids, array_replace( $failed, array( 'fallback' => 'other_provider' ) ) ),
		'wrong_count' => $fixture( $ids, array_replace( $applied, array( 'candidate_count' => 3 ) ) ) ) as $name => $bad ) {
		check_ajax( $name, $bad, 503 );
	}

	$bad = $base;
	$bad['data']['result']['results'] = array_combine( $ids, $bad['data']['result']['results'] );
	check_ajax( 'non_list', $bad, 503 );
	check_ajax( 'contradictory_failure', $fixture( $ids, array_replace( $failed, array( 'reason' => 'no_candidates' ) ) ), 503 );
	check_ajax( 'disabled_single', $fixture( array( 9 ), array( 'status' => 'disabled', 'candidate_count' => 1 ) ), 200, array( 9 ), array( 9 ) );
	check_ajax( 'unknown_failure', $fixture( $ids, array_replace( $failed, array( 'reason' => 'unknown' ) ) ), 503 );
	foreach ( array( 'write_posture', 'direct_wordpress_write' ) as $key ) {
		$bad = $base;
		$bad['data']['result'][ $key ] = null;
		check_ajax( 'null_' . $key, $bad, 503 );
	}
	function wp_generate_password() { return str_repeat('X',32); }
	function get_current_user_id() { return $GLOBALS['uid']; }
	function get_transient($key) { return $GLOBALS['snap'][$key] ?? false; }
	function set_transient($key,$ids,$ttl) { check_contract($ttl === 600, 'expiry'); $GLOBALS['snap'][$key]=$ids; return true; }
	function get_posts($args) { check_contract($args['has_password'] === false && $args['post_status'] === 'publish', 'keyword scope'); check_contract($args['posts_per_page']===501, 'bounded local query'); return $GLOBALS['wide'] ?? array(9, 4, 12, 5, 6); }
	function wp_parse_id_list($ids) { return array_values(array_unique($ids)); }
	function _prime_post_caches() {}
	function is_admin() { return true; }
	function get_current_screen() { return (object)array('id'=>'edit-post'); }
	function filter_input($type,$key,$filter) { return $_GET[$key] ?? null; }
	$GLOBALS['uid']=1;
	$GLOBALS['case']='hybrid';
	$GLOBALS['envelope']=$fixture(array(9,8,7,1),array_replace($applied,array('candidate_count'=>4)));
	$_POST=array('query'=>'Find a post','hybrid'=>'1');
	$GLOBALS['expected_query']=$_POST['query'];
	$search=new Native_Article_Search();
	foreach (array(false,true) as $fallback) {
		if ($fallback) $GLOBALS['envelope']=null;
		try { $search->ajax(); throw new \LogicException('Missing response'); }
		catch (\RuntimeException $e) {
			$data=json_decode($e->getMessage(),true);
			check_contract($e->getCode()===200 && $data['fallback']===$fallback && !isset($data['items']), 'hybrid response');
			$_GET=array('npcink_results'=>$data['token']);
		}
		$before=$GLOBALS['calls'];
		foreach (array(1,2) as $user) {
			$GLOBALS['uid']=$user;
			$q=new \WP_Query(); $q->set('post__not_in',array(8)); $search->filter_list($q);
			check_contract($q->get('post__in')===($user===2 ? array(0) : ($fallback ? array(9,12) : array(9,7,12,1))), 'scope, stale IDs and local keyword fallback');
		}
		$GLOBALS['uid']=1; $GLOBALS['snap']=array(); $q=new \WP_Query(); $search->filter_list($q);
		check_contract($q->get('post__in')===array(0) && $GLOBALS['calls']===$before, 'expired fail closed, no replay');
	}
	$GLOBALS['wide'] = range(1, 501);
	try { $search->ajax(); throw new \LogicException('Missing broad result'); }
	catch (\RuntimeException $e) {
		$data = json_decode($e->getMessage(), true);
		check_contract($e->getCode() === 200 && $data['limited'] && count(current($GLOBALS['snap'])) === 500, 'bounded keyword snapshot with notice');
	}
	echo $GLOBALS['checked'] . " native AJAX cases passed: raw contract, permissions, local projection and ordering.\n";
}
