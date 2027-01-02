<?php
/**
 * CLI only, no sockets except explicit --shared loopback on a test port. php tests/managed-agent-harness.php [--stdio]
 * --g2 checks keyed receipts with the Addon reader.
 * --shared TOOLBOX TOOLKIT [case] uses trusted local checkouts instead of tool stubs.
 * JSONL: input Toolbox start/poll; for each output {http:{method,path,headers,body}}
 * input one {status:"ok",data:...}; {result:...} or {error:...} ends the step.
 * Keep the process alive between steps. Only helpers.php synthetic settings are used.
 */
declare(strict_types=1);

namespace Npcink_Abilities_Toolkit\Packages\Read_Definitions {
	if ( '--shared' !== ( $argv[1] ?? '' ) ) {
		final class Smart_Ask_Projection {
			public static function supports_article_markdown(): bool { return ! empty( $GLOBALS['supports_reader'] ); }
			public static function public_article_markdown( int $id, int $offset, ?string $version ): ?array {
				$GLOBALS['reads'][] = $id;
				return array( 'body' => '## Heading', 'body_offset' => $offset, 'version' => 'local-only', 'truncated' => false, 'links' => 1, 'images' => 0 );
			}
			public static function public_article_text( int $id ): ?string {
				$GLOBALS['reads'][] = $id;
				if ( ! empty( $GLOBALS['revoke'] ) ) { $GLOBALS['admin'] = false; }
				return 1 === $id ? str_repeat( '文', 2001 ) : ( $GLOBALS['missing'] ? null : 'Second article' );
			}
		}
	}
}
namespace {
	if ( 'cli' !== PHP_SAPI ) { exit; }
	if ( ! is_file( dirname( __DIR__ ) . '/includes/class-cloud-managed-agent.php' ) ) {
		fwrite( STDERR, "Requires the managed-agent Addon runtime candidate.\n" );
		exit( 1 );
	}
	require_once __DIR__ . '/helpers.php';
	maca_load_addon_classes();
	require_once MACA_TEST_ROOT . '/includes/class-cloud-site-knowledge-change-bridge.php';
	require_once MACA_TEST_ROOT . '/includes/class-cloud-managed-agent.php';
	// A successful empty manifest still permits a status request.
	function get_posts( array $args ): array { return array(); }
	$shared = '--shared' === ( $argv[1] ?? '' );
	$g2 = '--g2' === ( $argv[1] ?? '' );
	require_once MACA_TEST_ROOT . '/includes/Native_Article_Search.php';
	if ( ! $shared ) {
		function npcink_cloud_addon_dispatch_site_knowledge_runtime( $payload ) {
			return Npcink_Cloud_Site_Knowledge_Runtime_Bridge::dispatch_runtime( $payload );
		}
	}
	if ( $shared ) {
		$includes = $argv[2] . '/includes/';
		require_once $includes . 'Smart_Ask_Managed_Agent.php';
		function wp_get_session_token() { return 'synthetic-session'; }
		function wp_create_nonce( $action ) { return 'ticket:' . $action; }
		function wp_verify_nonce( $nonce, $action ) { return 'ticket:' . $action === $nonce; }
		require_once $argv[3] . '/includes/Packages/Read_Definitions/Public_Static_Text.php';
		require_once $argv[3] . '/includes/Packages/Read_Definitions/Smart_Ask_Projection.php';
		function npcink_cloud_addon_dispatch_site_knowledge_runtime( $payload ) {
			return Npcink_Cloud_Site_Knowledge_Runtime_Bridge::dispatch_runtime( $payload );
		}
		function get_post_type( $id ) { return get_post( $id )->post_type; }
		function wp_safe_remote_get( $url, $options ) {
			if ( ! empty( $options['cookies'] ) || 0 !== $options['redirection'] ) { throw new RuntimeException( 'Expected anonymous read' ); }
			if ( $GLOBALS['direct'] ) {
				$args = $options + array( 'method' => 'GET', 'reject_unsafe_urls' => true );
				if ( false !== apply_filters( 'pre_http_request', false, $args, $url ) || ! is_wp_error( apply_filters( 'pre_http_request', false, $args, $url . '&other=1' ) ) ) {
					throw new RuntimeException( 'Wrong public read scope' );
				}
			}
			foreach ( $GLOBALS['articles'] as $id => $article ) {
				if ( rest_url( 'wp/v2/posts/' . $id ) !== strtok( $url, '?' ) ) { continue; }
				$GLOBALS['reads'][] = $id;
				return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array(
					'id' => $id, 'content' => array( 'protected' => false, 'rendered' => ( $article['html'] ?? '<p>' . $article['text'] . '</p>' ) . ( 'markdown-change' === $GLOBALS['argv'][4] && count( $GLOBALS['reads'] ) > 1 ? 'changed' : '' ) ),
				) ) );
			}
			throw new RuntimeException( 'Unexpected read' );
		}
	}
	final class WP_Post {
		public string $post_type = 'post';
		public string $post_date = "2027-01-01 00:00:00", $post_modified = "2027-01-01 00:00:00";
		public string $post_status = 'publish';
		public string $post_password = '';
		public function __construct( public string $post_title ) {}
	}
	function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function is_post_publicly_viewable( $post ) { return true; }
	function get_current_blog_id() { return $GLOBALS['blog']; }
	function current_user_can( $cap, ...$args ) { return $GLOBALS['admin']; }
	function remove_filter( $hook, $callback, $priority ) {
		foreach ( $GLOBALS['maca_filters'][ $hook ][ $priority ] as $i => $entry ) {
			if ( $entry['callback'] === $callback ) { unset( $GLOBALS['maca_filters'][ $hook ][ $priority ][ $i ] ); }
		}
	}
	function wp_remote_request( string $url, array $args = array() ) {
		$GLOBALS['maca_http_requests'][] = compact( 'url', 'args' );
		if ( $GLOBALS['direct'] ) {
			$other = $args;
			$other['body'] = wp_json_encode( array( 'task_id' => str_repeat( 'f', 32 ), 'action' => 'poll' ) );
			foreach ( $GLOBALS['routes'] as $route ) {
				if ( ! is_wp_error( apply_filters( 'pre_http_request', false, $other, $route ) ) ) { throw new RuntimeException( 'Other task and unrelated execute denied' ); }
			}
			if ( str_ends_with( $url, '/execute' ) ) {
				$other = $args;
				$other['headers']['Idempotency-Key'] = 'another-search';
				if ( ! is_wp_error( apply_filters( 'pre_http_request', false, $other, $url ) ) ) { throw new RuntimeException( 'Other search key denied' ); }
			}
		}
		$pre = apply_filters( 'pre_http_request', false, $args, $url );
		if ( $GLOBALS['direct'] ) {
			if ( ! is_wp_error( apply_filters( 'pre_http_request', false, $args, $url ) ) ) { throw new RuntimeException( 'Single-use POST' ); }
		}
		return $GLOBALS['direct'] && false === $pre ? wire( false, $args, $url ) : $pre;
	}
	function wire( $pre, $args = array(), $url = '' ) {
		if ( false !== $pre || ! in_array( $url, $GLOBALS['routes'], true ) ) { return $pre; }
		$path = parse_url( $url, PHP_URL_PATH );
		$method = $args['method'];
		$headers = $args['headers'];
		$body = $args['body'];
		static $nonces = array();
		static $polls = array();
		$nonce = $headers['X-Npcink-Nonce'];
		$key = $headers['Idempotency-Key'];
		if ( ! $nonce || isset( $nonces[ $nonce ] ) || ! $key || isset( $polls[ $key ] ) ) {
			throw new RuntimeException( 'Missing key or nonce, repeated nonce or cached poll' );
		}
		$nonces[ $nonce ] = true;
		if ( 'poll' === ( json_decode( $body, true )['action'] ?? null ) ) { $polls[ $key ] = true; }
		$canonical = implode( "\n", array( $method, $path, 'site_test', 'key_test', $headers['X-Npcink-Timestamp'], $headers['X-Npcink-Nonce'], $headers['Idempotency-Key'], $headers['traceparent'], hash( 'sha256', $body ) ) );
		if ( 'POST' !== $method || hash_hmac( 'sha256', $canonical, str_repeat( 'T', 32 ) ) !== $headers['X-Npcink-Signature'] ) {
			throw new RuntimeException( 'Invalid signature or route' );
		}
		if ( isset( $GLOBALS['refusal'] ) ) {
			[ $http, $code ] = $GLOBALS['refusal'];
			return array( 'response' => array( 'code' => $http ), 'headers' => array( 'Content-Type' => 'application/json' ), 'body' => wp_json_encode( array( 'status' => 'error', 'error_code' => $code, 'message' => 'PRIVATE' ) ) );
		}
		if ( '/v1/runtime/execute' === $path && ! $GLOBALS['g2'] && ! $GLOBALS['stdio'] ) {
			if ( 'site_knowledge_status.v1' === ( json_decode( $body, true )['contract_version'] ?? '' ) ) {
				if ( ! empty( $GLOBALS['revoke_status'] ) ) { maca_set_site_knowledge_delivery_enabled( false ); }
				return array( 'headers' => array( 'Content-Type' => 'application/json' ), 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array_shift( $GLOBALS['replies'] ) ) ) );
			}
			++$GLOBALS['searches'];
			if ( 'managed-search-' . $GLOBALS['id'] !== $key || ! is_wp_error( apply_filters( 'pre_http_request', false ) ) ) {
				throw new RuntimeException( 'Wrong search key or missing offline guard' );
			}
			$query = json_decode( $body, true )['input']['query'];
			if ( 'error' === $query ) { return new WP_Error( 'http_request_failed' ); }
			$ids = match ( $query ) { 'empty' => array(), 'batch' => array( 1, 2, 3, 4 ), default => array( 1, 2 ) };
			array_unshift( $GLOBALS['replies'], array(
				'status' => 'succeeded', 'run_id' => 'run_' . $GLOBALS['id'],
				'result' => array(
					'status' => 'ready', 'search_surface' => 'wordpress_native_articles_v1', 'intent' => 'site_search',
					'result_granularity' => 'document', 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false,
					'results' => array_map( static fn( $id ) => array( 'post_id' => $id, 'source_id' => $id, 'source_type' => 'post' ), $ids ),
					'rerank' => match ( $query ) {
						'topic' => array( 'status' => 'failed', 'reason' => 'timeout', 'fallback' => 'vector_order', 'candidate_count' => 2 ),
						'empty' => array( 'status' => 'skipped', 'reason' => 'no_candidates', 'candidate_count' => 0 ),
						default => array( 'status' => 'disabled', 'candidate_count' => count( $ids ) ),
					},
				),
			) );
		}
		if ( $GLOBALS['g2'] ) {
			$frame = json_decode( $body, true );
			$action = $frame['action'] ?? 'execute';
			$GLOBALS['events'][] = $action;
			if ( 'execute' === $action ) {
				if ( '/v1/runtime/execute' !== $path || ( null === $GLOBALS['expected_key'] ? ! str_starts_with( $key, 'site_knowledge_site_knowledge_search_v1_' ) : $GLOBALS['expected_key'] !== $key ) || str_contains( $body, 'managed-search-' ) || 'topic' !== $frame['input']['query'] ) {
					throw new RuntimeException( 'Wrong signed execute' );
				}
				if ( 'revoke' === $GLOBALS['case'] ) { maca_set_site_knowledge_delivery_enabled( false ); }
			} elseif ( 'submit' === $action && 'lost' === $GLOBALS['case'] ) {
				return new WP_Error( 'http_request_failed' );
			}
		}
		if ( $GLOBALS['loopback'] ) {
			// Use the exact Addon URL and signed bytes. No redirects, proxies or external hosts.
			$http = curl_init( $url );
			curl_setopt_array( $http, array(
				CURLOPT_POSTFIELDS => $body,
				CURLOPT_HTTPHEADER => array_map( static fn( $name ) => $name . ': ' . $headers[ $name ], array_keys( $headers ) ),
				CURLOPT_PROXY => '',
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_TIMEOUT => 5,
				CURLOPT_RETURNTRANSFER => true,
			) );
			$raw = curl_exec( $http );
			$status = curl_getinfo( $http, CURLINFO_RESPONSE_CODE );
			if ( ! in_array( $status, array( 200, 403 ), true ) || ! is_string( $raw ) ) { throw new RuntimeException( 'Loopback HTTP status ' . $status ); }
			$reply = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
			echo json_encode( array( 'receipt' => array(
				'status' => $status, 'error' => $reply['error_code'] ?? '',
				'task' => json_decode( $body, true )['task_id'] ?? null, 'path' => $path, 'key' => $key, 'trace' => explode( '-', $headers['traceparent'] )[1],
				'run_id' => $reply['data']['run_id'] ?? null,
			) ) ) . "\n";
			return array( 'headers' => array( 'Content-Type' => 'application/json' ), 'response' => array( 'code' => $status ), 'body' => $raw );
		}
		if ( $GLOBALS['stdio'] ) {
			echo json_encode( array( 'http' => compact( 'method', 'path', 'headers', 'body' ) ) ) . "\n";
			$reply = json_decode( trim( fgets( STDIN ) ?: '' ), true, 32, JSON_THROW_ON_ERROR );
			if ( '/v1/runtime/execute' === $path ) {
				if ( 'revoke' === ( $GLOBALS['argv'][4] ?? '' ) ) { maca_set_site_knowledge_delivery_enabled( false ); }
				if ( 'lost' === ( $GLOBALS['argv'][4] ?? '' ) ) { return new WP_Error( 'timeout' ); }
			}
		} else {
			$reply = array( 'status' => 'ok', 'data' => array_shift( $GLOBALS['replies'] ) );
		}
		return array( 'headers' => array( 'Content-Type' => 'application/json' ), 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $reply ) );
	}
	function step( $request, ...$responses ) {
		$GLOBALS['replies'] = $responses;
		if ( $GLOBALS['shared'] ) {
			$ticket = 'ticket:npcink_managed_agent:' . get_current_blog_id() . ':' . $GLOBALS['id'];
			return \Npcink_Toolbox\Smart_Ask_Managed_Agent::step( $request, $ticket );
		}
		return apply_filters( 'npcink_managed_agent_step', null, $request );
	}
	function last_body() { return json_decode( end( $GLOBALS['maca_http_requests'] )['args']['body'], true ); }
	function waiting( $name, $input, $call = 'call1' ) {
		$tool = array( 'name' => $name, 'id' => $call, 'input' => $input );
		if ( 'search_articles' === $name ) { $tool['search_key'] = 'managed-search-' . $GLOBALS['id']; }
		return array( 'task_id' => $GLOBALS['id'], 'status' => 'waiting', 'calls' => array( $tool ) );
	}
	maca_reset_test_state();
	$direct = $shared && 'direct' === ( $argv[4] ?? '' );
	$loopback = $direct || $shared && 'loopback' === ( $argv[4] ?? '' );
	$base = 'https://cloud.example.test';
	if ( $loopback ) {
		$port = filter_var( $argv[6] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1024, 'max_range' => 65535 ) ) );
		if ( false === $port ) { throw new RuntimeException( 'Expected a local test port' ); }
		$base = 'http://127.0.0.1:' . $port;
	}
	maca_seed_settings( true, $base );
	$fixture = Npcink_Cloud_Addon_Settings::get_settings();
	$fixture['secret'] = str_repeat( 'T', 32 );
	Npcink_Cloud_Addon_Settings::write_settings( $fixture );
	if ( $direct ) {
		$actor = hash_hmac( 'sha256', 'managed-agent:' . Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() . ':1:1', wp_salt() );
		define( 'NPCINK_MANAGED_AGENT_HTTP_GRANT', hash( 'sha256', $actor . ':图片优化建议' ) );
	} else {
		add_filter( 'pre_http_request', 'wire', 10, 3 );
	}
	add_filter( 'npcink_managed_agent_step', array( Npcink_Cloud_Runtime_Client::class, 'managed_agent_step' ), 10, 2 );
	$posts = array( 1 => new WP_Post( '<b>First</b>' ), 2 => new WP_Post( 'Second' ) );
	$admin = true;
	$missing = false;
	$blog = 1;
	$searches = 0;
	$reads = array();
	$routes = array( $base . '/v1/runtime/managed-agent', $base . '/v1/runtime/execute' );
	if ( $shared ) {
		$articles = isset( $argv[5] ) ? json_decode( $argv[5], true, 8, JSON_THROW_ON_ERROR ) : array(
			1 => array( 'title' => '图片优化：首屏横幅', 'text' => '首屏横幅不要开启懒加载。' ),
		);
		$posts = array_map( static fn( $article ) => new WP_Post( $article['title'] ), $articles );
	}
	if ( $shared && ( str_starts_with( $argv[4] ?? '', 'recent' ) || 'markdown-catalog' === ( $argv[4] ?? '' ) ) ) { require __DIR__ . '/managed-recent-fixture.php'; }
	if ( $shared && str_starts_with( $argv[4] ?? '', 'markdown' ) ) { require __DIR__ . '/managed-markdown-fixture.php'; }
	$stdio = $shared || '--stdio' === ( $argv[1] ?? '' );
	$id = str_repeat( 'a', 32 );
	$poll = array( 'task_id' => $id, 'action' => 'poll' );
	$start = array( 'action' => 'start', 'task' => 'Find articles' ) + $poll;
	if ( ! $stdio ) { maca_assert( is_wp_error( step( $start ) ), 'Pilot disabled by default' ); }
	if ( '--browser' === ( $argv[1] ?? '' ) ) {
		define( 'NPCINK_CLOUD_ADDON_ALLOW_LOCAL_REQUESTS', true );
		function wp_get_session_token() { return 'synthetic'; }
		function wp_verify_nonce( $nonce, $action ) { return 'proof' === $nonce && 'terms' === $action; }
		final class BrowserFixture {
			public ?string $proof = null;
			public static function notice_action() { return 'terms'; }
			public function get_method() { return 'POST'; }
			public function get_route() { return '/npcink-toolbox/v1/smart-ask'; }
			public function get_json_params() { return null === $this->proof ? array( 'question' => 'plain' ) : array( 'ask_notice' => $this->proof ); }
		}
		class_alias( BrowserFixture::class, 'WP_REST_Request' );
		class_alias( BrowserFixture::class, 'Npcink_Toolbox\Smart_Ask_Managed_Agent' );
		class_alias( BrowserFixture::class, 'Npcink_Toolbox\Rest_Controller' );
		$request = new BrowserFixture();
		$activate = static function ( $method = 'smart_ask' ) use ( $request ) {
			Npcink_Cloud_Managed_Agent::browser_request( null, $request, '', array( 'callback' => array( $request, $method ) ) );
		};
		maca_set_site_knowledge_delivery_enabled( true );
		$actor = hash_hmac( 'sha256', 'managed-agent:' . Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() . ':1:1', wp_salt() );
		$maca_wp_environment_type = 'development';
		$activate();
		maca_assert( ! defined( 'NPCINK_MANAGED_AGENT_PILOT' ), 'Ordinary question does not opt in' );
		$request->proof = '';
		$maca_wp_environment_type = 'production';
		$activate();
		$maca_wp_environment_type = 'development';
		$activate( 'other' );
		maca_assert( ! defined( 'NPCINK_MANAGED_AGENT_PILOT' ), 'Only development and Smart Ask' );
		$plugin_page = 'npcink-toolbox';
		Npcink_Cloud_Managed_Agent::browser_page();
		maca_assert( defined( 'NPCINK_MANAGED_AGENT_PILOT' ) && is_wp_error( step( $start ) ), 'Page cannot send' );
		$activate();
		maca_assert( is_wp_error( step( $start ) ) && ! $maca_http_requests, 'No proof' );
		maca_assert( ! Npcink_Cloud_Managed_Agent::can_classify(), 'No classification without displayed terms' );
		$request->proof = 'proof';
		maca_assert( Npcink_Cloud_Managed_Agent::can_classify(), 'Current request may classify' );
		maca_set_site_knowledge_delivery_enabled( false );
		maca_assert( ! Npcink_Cloud_Managed_Agent::can_classify() && ! $maca_http_requests, 'Sharing revoked before classification' );
		maca_set_site_knowledge_delivery_enabled( true );
		$running = array( 'task_id' => $id, 'status' => 'running' );
		$status = array( 'status' => 'succeeded', 'run_id' => 'run_' . $id, 'result' => array(
			'contract_version' => 'site_knowledge_status.v1', 'coverage' => array( 'quota' => array( 'max_indexed_documents_per_site' => 50 ) ),
			'article_delivery' => array( 'site_id' => 'site_test', 'environment' => 'development', 'enabled' => true, 'native_search' => true ),
			'delivery_state' => array( 'article' => 'ready' ),
		) );
		$revoke_status = true;
		maca_assert( is_wp_error( step( $start, $status ) ) && 1 === count( $maca_http_requests ), 'Sharing revoked during status read' );
		$revoke_status = false;
		maca_set_site_knowledge_delivery_enabled( true );
		maca_assert( is_wp_error( step( $start, array() ) ) && 2 === count( $maca_http_requests ), 'No start on failed status' );
		$refused = $status;
		$refused['result']['article_delivery']['native_search'] = false;
		maca_assert( is_wp_error( step( $start, $refused ) ) && is_wp_error( step( $start ) ) && 3 === count( $maca_http_requests ), 'Respect warm denial' );
		$GLOBALS['maca_transients'] = array();
		$maca_http_requests = array();
		maca_assert( $running === step( $start, $status, $running ) && ! get_option( 'npcink_cloud_native_article_scope' ) && hash_hmac( 'sha256', 'daily-actor:v4:' . $actor, wp_salt() ) === last_body()['actor'] && $actor !== last_body()['actor'], 'Bound start' );
		Npcink_Cloud_Managed_Agent::browser_end( null );
		maca_assert( is_wp_error( step( $poll ) ), 'No stale request' );
		$activate();
		$blog = 2;
		maca_assert( is_wp_error( step( $poll ) ), 'No other blog' );
		$blog = 1;
		maca_assert( $running === step( $poll, $running ), 'Same actor poll' );
		$done = array( 'task_id' => $id, 'status' => 'succeeded', 'answer' => '#99', 'read_posts' => array( array( 'id' => 99 ) ) );
		maca_assert( $running === step( $poll, waiting( 'search_articles', array( 'query' => 'topic' ) ), $running ), 'Browser search' );
		maca_assert( ! isset( step( $poll, $done )['read_posts'] ), 'Neither Cloud fields nor search hits create links' );
		maca_assert( $running === step( $poll, waiting( 'get_article', array( 'ids' => array( 1, 2 ) ), 'read' ), $running ), 'Browser reads' );
		$posts[2]->post_status = 'draft';
		maca_assert( array( array( 'id' => 1, 'title' => 'First' ) ) === step( $poll, $done )['read_posts'] && array( 1, 2 ) === $reads, 'Only still public reads, no reread' );
		foreach ( array(
			array( 403, 'managed_agent.budget_exceeded', 'budget' ),
			array( 429, 'commercial.quota_exceeded', 'quota' ),
			array( 429, 'commercial.concurrency_exceeded', 'concurrency' ),
			array( 429, 'unknown', 'service_unavailable' ),
			array( 403, 'managed_agent.disabled', 'service_unavailable' ),
			array( 503, 'managed_agent.budget_exceeded', 'service_unavailable' ),
		) as $refusal ) {
			$error = step( array( 'task_id' => bin2hex( random_bytes( 16 ) ) ) + $start );
			maca_assert( 'managed_agent_' . $refusal[2] === $error->get_error_code() && ( 'service_unavailable' !== $refusal[2] ) === ( $error->get_error_data()['not_started'] ?? false ), 'Signed start: ' . $refusal[2] );
		}
		$refusal = array( 403, 'managed_agent.budget_exceeded' );
		maca_assert( 'managed_agent_service_unavailable' === step( $poll )->get_error_code(), 'Never release on poll' );
		unset( $refusal );
		$supports_reader = true;
		$posts[2]->post_status = 'publish';
		$refusal = null;
		$id = bin2hex( random_bytes( 16 ) );
		$running['task_id'] = $poll['task_id'] = $start['task_id'] = $id;
		maca_assert( $running === step( $start, $running ) && 'markdown.v1' === last_body()['reader'], 'Signed browser reader capability' );
		maca_assert( $running === step( $poll, waiting( 'search_articles', array( 'query' => 'topic' ) ), $running ), 'Browser reader search' );
		maca_assert( is_wp_error( step( $poll, waiting( 'get_article', array( 'ids' => array( 1 ) ), 'plain' ) ) ), 'No downgrade' );
		maca_assert( $running === step( $poll, waiting( 'get_article', array( 'ids' => array( 1 ), 'offset' => 0 ), 'reader' ), $running ), 'Browser reader' );
		maca_assert( '## Heading' === last_body()['results'][0]['data']['articles'][0]['text'] && ! str_contains( wp_json_encode( last_body() ), 'local-only' ), 'Local version stays private' );
		$before = count( $maca_http_requests );
		maca_set_site_knowledge_delivery_enabled( false );
		maca_assert( is_wp_error( step( $poll ) ) && $before === count( $maca_http_requests ), 'Revoke before send' );
		exit;
	}
	if ( ! defined( 'NPCINK_MANAGED_AGENT_PILOT' ) ) { define( 'NPCINK_MANAGED_AGENT_PILOT', true ); }
	if ( $stdio ) {
		while ( false !== ( $line = fgets( STDIN ) ) ) {
			$packet = json_decode( $line, true, 32, JSON_THROW_ON_ERROR );
			$result = $shared && is_string( $packet )
				? \Npcink_Toolbox\Smart_Ask_Managed_Agent::answer( $packet, $packet )
				: step( $packet );
			if ( isset( $request ) && $request instanceof RecentRequest && ! $request->poll ) {
				Npcink_Cloud_Managed_Agent::browser_end( null );
				$request->poll = true;
				Npcink_Cloud_Managed_Agent::browser_request( null, $request, '', array( 'callback' => array( $request, 'smart_ask' ) ) );
				recent_assert( ! Npcink_Cloud_Managed_Agent::can_query_public_content(), 'Receipt alone cannot authorize a new catalog task' );
			}
			$message = is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : array( 'result' => $result );
			if ( $shared ) { $message['reads'] = $reads; }
			if ( $reads && 'markdown-revoke' === ( $argv[4] ?? '' ) ) { $posts[1]->post_status = 'draft'; }
			echo json_encode( $message ) . "\n";
		}
		exit;
	}
	$maca_wp_environment_type = 'production';
	maca_assert( is_wp_error( step( $start ) ), 'No production' );
	$maca_wp_environment_type = 'development';
	maca_set_site_knowledge_delivery_enabled( false );
	maca_assert( is_wp_error( step( $start ) ) && ! $maca_http_requests, 'Consent required even in development' );
	maca_set_site_knowledge_delivery_enabled( true );
	$maca_wp_environment_type = 'local';
	$admin = false;
	maca_assert( is_wp_error( step( $start ) ), 'No non-admin' );
	$admin = true;
	foreach ( array( $poll, $start + array( 'actor' => 'x' ), $poll + array( 'task' => 'x' ), array( 'action' => 'submit', 'results' => array() ) + $poll, array( 'task_id' => strtoupper( $id ) ) + $start ) as $bad ) {
		maca_assert( is_wp_error( step( $bad ) ) && ! $maca_http_requests, 'Invalid client input or no local session before signing' );
	}
	if ( '--delivery' === ( $argv[1] ?? '' ) || $g2 ) {
		$delivery_id = md5( 'delivery' );
		$delivery_poll = array( 'action' => 'poll', 'task_id' => $delivery_id );
		$received = array( 'task_id' => $delivery_id, 'status' => 'succeeded' );
		$answer = $received + array( 'answer' => '合成回答' );
		$pending = $answer + array( 'receipt_required' => true );
		$first = array( 'action' => 'start', 'task_id' => $delivery_id, 'task' => 'Read' );
		maca_assert( is_wp_error( step( array( 'action' => 'delivered' ) + $delivery_poll ) ), 'No browser delivery input' );
		maca_assert( is_wp_error( step( $first, $pending ) ), 'Missing acknowledgement is not confirmed' );
		$ack = last_body();
		maca_assert( 'delivered' === $ack['action'] && hash( 'sha256', $answer['answer'] ) === $ack['answer_sha256'] && 4 === count( $ack ), 'Only digest and task identity' );
		maca_assert( $answer === step( $delivery_poll, $answer ) && 'poll' === last_body()['action'], 'Lost ACK: poll committed task without repeating delivery' );
		maca_assert( is_wp_error( step( $delivery_poll, $pending, $pending ) ), 'Reject recursive acknowledgement' );
		maca_assert( $answer === step( $delivery_poll, $pending, $received ) && last_body() === $ack, 'Stable acknowledgement, internal fields hidden' );
		if ( ! $g2 ) { exit; }
	}
	if ( $g2 ) {
		require __DIR__ . '/managed-agent-g2.php';
		exit;
	}
	$running = array( 'task_id' => $id, 'status' => 'running' );
	$search = waiting( 'search_articles', array( 'query' => 'topic' ) );
	$read = waiting( 'get_article', array( 'ids' => array( 2, 1 ) ), 'call2' );
	$done = array( 'task_id' => $id, 'status' => 'succeeded', 'answer' => 'ok' );
	$r = step( $start, $search, $running );
	$submit = last_body();
	$first = json_decode( $maca_http_requests[0]['args']['body'], true );
	maca_assert( $running === $r && 3 === count( $maca_http_requests ) && 1 === $searches && preg_match( '/^[a-f0-9]{64}$/', $first['actor'] ) && $first['actor'] === $submit['actor'] && 'submit' === $submit['action'] && 'run_' . $id === $submit['results'][0]['search_run_id'] && ! isset( $submit['task'] ) && 'First' === $submit['results'][0]['data']['matches'][0]['title'] && $submit['results'][0]['data']['degraded'], 'Signed start + one semantic search + signed submit' );
	maca_set_site_knowledge_delivery_enabled( false );
	maca_assert( is_wp_error( step( $poll ) ) && 3 === count( $maca_http_requests ), 'Revoked consent prevents polling' );
	maca_set_site_knowledge_delivery_enabled( true );
	add_option( 'npcink_ma_' . $id . '_lock', 1 );
	maca_assert( 'managed_agent_busy' === step( $poll )->get_error_code(), 'Parallel request cannot read' );
	delete_option( 'npcink_ma_' . $id . '_lock' );
	$blog = 2;
	maca_assert( is_wp_error( step( $poll ) ), 'Different blog rejected' );
	$blog = 1;
	$maca_current_user_id = 2;
	maca_assert( is_wp_error( step( $poll ) ) && 3 === count( $maca_http_requests ), 'Different admin rejected before signing' );
	$maca_current_user_id = 1;
	foreach ( array( $search, waiting( 'search_articles', array( 'query' => 'another' ), 'new' ), waiting( 'get_article', array( 'ids' => array( 3 ) ), 'other' ), waiting( 'get_article', array( 'ids' => array( 1, 1 ) ), 'other' ), waiting( 'write', array( 'query' => 'a' ) ), array( 'task_id' => 'wrong' ) + $read ) as $bad ) {
		maca_assert( is_wp_error( step( $poll, $bad ) ) && 1 === $searches && ! $reads && 'poll' === last_body()['action'], 'Reject replay, miss, duplicate, unsupported or mismatched call' );
	}
	$r = step( $poll, $read, $done );
	$rows = last_body()['results'][0]['data']['articles'];
	maca_assert( $done === $r && ! array_key_exists( 'search_run_id', last_body()['results'][0] ) && array( 2, 1 ) === $reads && $reads === array_column( $rows, 'id' ) && 2000 === mb_strlen( $rows[1]['text'] ) && $rows[1]['truncated'] && ! $rows[0]['truncated'], 'All requested IDs in order, bounded Unicode text' );
	maca_assert( is_wp_error( step( $poll, waiting( 'get_article', array( 'ids' => array( 1 ) ), 'again' ) ) ) && 2 === count( $reads ), 'Changed call ID cannot cause a repeated read' );
	$id = md5( 'batch' );
	$start['task_id'] = $poll['task_id'] = $running['task_id'] = $id;
	$posts[3] = new WP_Post( 'Third' );
	$posts[4] = new WP_Post( 'Fourth' );
	$reads = array();
	maca_assert( $running === step( $start, waiting( 'search_articles', array( 'query' => 'batch' ) ), $running ), 'Four hits are not four read grants' );
	maca_assert( is_wp_error( step( $poll, waiting( 'get_article', array( 'ids' => array( 1, 2, 3, 4 ) ), 'large' ) ) ) && ! $reads, 'Reject oversized read before first article' );
	maca_assert( $running === step( $poll, waiting( 'get_article', array( 'ids' => array( 1, 2, 3 ) ), 'batch' ), $running ) && array( 1, 2, 3 ) === $reads, 'Allow three articles together' );
	maca_assert( is_wp_error( step( $poll, waiting( 'get_article', array( 'ids' => array( 4 ) ), 'more' ) ) ) && 3 === count( $reads ), 'No split reads across polls' );
	foreach ( array( 'empty', 'error', 'password', 'missing', 'revoke' ) as $case ) {
		$posts[1]->post_password = '';
		$id = md5( $case );
		$start['task_id'] = $poll['task_id'] = $running['task_id'] = $id;
		$r = step( $start, waiting( 'search_articles', array( 'query' => $case ) ), $running );
		if ( 'empty' === $case ) {
			maca_assert( $running === $r && array() === last_body()['results'][0]['data']['matches'], 'Empty result submitted' );
		} elseif ( 'error' === $case ) {
			maca_assert( is_wp_error( $r ) && 'npcink-cloud/site-knowledge-search' === last_body()['ability_name'], 'Unavailable search is not a miss' );
		} else {
			$reads = array();
			$posts[1]->post_password = 'password' === $case ? 'locked' : '';
			$missing = 'missing' === $case;
			$revoke = 'revoke' === $case;
			$r = step( $poll, waiting( 'get_article', array( 'ids' => array( 1, 2 ) ), 'read' ) );
			maca_assert( is_wp_error( $r ) && 'poll' === last_body()['action'] && count( $reads ) === array( 'password' => 0, 'missing' => 2, 'revoke' => 1 )[ $case ], "No partial submit: $case" );
		}
	}
	$admin = true;
	remove_filter( 'pre_http_request', 'wire', 10 );
	maca_assert( is_wp_error( step( $poll ) ), 'Missing offline response never reaches a live transport' );
	maca_assert( false === apply_filters( 'pre_http_request', false ), 'Offline guard removed after step' );
}
