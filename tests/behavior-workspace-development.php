<?php
/** Isolate host permissions and immutable pilot flags from the other connector tests. */
namespace WordPress\AiClient\Common\Exception { class RuntimeException extends \RuntimeException {} }
namespace WordPress\AI\Experiments\AI_Workspace {
	final class AI_Workspace {
		public static function user_can_use(): bool { return $GLOBALS['allowed']; }
	}
}
namespace {
	use WordPress\AiClient\Messages\DTO\Message;
	use WordPress\AiClient\Messages\DTO\MessagePart;
	use WordPress\AiClient\Messages\Enums\MessageRoleEnum as Role;
	use Npcink_Cloud_WordPress_AI_Connector as Connector;
	require_once __DIR__ . '/helpers.php';
	require_once __DIR__ . '/wordpress-ai-client-stubs.php';
	function plugin_basename( $file ) { return basename( $file ); }
	function current_user_can( $cap ) { return 'manage_options' === $cap && $GLOBALS['admin']; }
	class WP_REST_Request {
		public function __construct( private string $route ) {}
		public function get_route() { return $this->route; }
		public function get_method() { return 'POST'; }
	}
	define( 'NPCINK_CLOUD_ADDON_ALLOW_LOCAL_REQUESTS', true );
	define( 'NPCINK_CLOUD_ADDON_FILE', MACA_TEST_ROOT . '/npcink-cloud-addon.php' );
	require_once MACA_TEST_ROOT . '/includes/bootstrap.php';
	maca_seed_settings( true );
	$admin = $allowed = true;
	$maca_wp_environment_type = 'development';
	$available = static fn() => Connector::is_model_available( Connector::WORKSPACE_MODEL_ID );
	maca_assert( ! $available(), 'Development needs explicit pilot consent.' );
	define( 'NPCINK_WORKSPACE_READONLY_PILOT', true );
	foreach ( array( 'production', 'staging', 'local' ) as $maca_wp_environment_type ) {
		maca_assert( null === Npcink_Cloud_WordPress_AI_Workspace_Local_Config::transport(), 'Never inherit site credentials in a different environment.' );
	}
	$maca_wp_environment_type = 'development';
	maca_assert( ! $available(), 'A direct address is never a development gateway.' );
	maca_seed_settings( true, 'http://127.0.0.1:18010' );
	Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( $cap_fixture = array( 'entitlement' => array( 'wordpress_ai_capabilities' => array(
		'contract_version' => 'wordpress-ai-capabilities-v1', 'evidence_kind' => 'configuration_snapshot',
		'runtime_admission_required' => true, 'provider_call_performed' => false,
		'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'max_age_seconds' => 300,
		'capabilities' => array( 'text_generation' => array( 'state' => 'configured', 'reason_code' => 'configured', 'configuration_state' => 'configured', 'entitlement_state' => 'configured' ) ),
	) ) ) );
	maca_assert( $available() && array() === Npcink_Cloud_WordPress_AI_Workspace_Local_Config::transport(), 'Verified connection without credential overrides.' );
	maca_seed_settings( true );
	maca_assert( ! $available(), 'An address change cannot bypass the paired gateway.' );
	maca_seed_settings( true, 'http://127.0.0.1:18010' );
	maca_assert( $available(), 'The configured gateway is still available.' );
	$admin = false;
	maca_assert( ! $available(), 'An editor cannot opt in.' );
	$admin = true;
	$allowed = false;
	maca_assert( ! $available(), 'Respect the host restriction even for administrators.' );
	$allowed = true;
	$turn = new WP_REST_Request( '/ai/v1/workspace/messages' );
	$nested = new WP_REST_Request( '/ai/v1/workspace/messages/cancel' );
	Connector::begin_rest_ability_context( null, array(), $turn );
	maca_assert( Connector::in_workspace_turn(), 'Accept a Workspace message.' );
	maca_assert( ! Connector::using_workspace_model(), 'Availability does not identify the model handling the turn.' );
	// AI 1.6.0 Get_Site_Info and Turn_Runner: exercise the model through the fake HTTP boundary.
	$declaration = new class {
		public string $name = 'wpab__ai__get-site-info';
		public function getName() { return $this->name; }
		public function getDescription() { return str_ends_with( $this->name, 'list-posts' ) ? 'List public posts.' : 'Returns site name, tagline, home URL and theme.'; }
		public function getParameters() {
			$schema = array( 'type' => 'object', 'additionalProperties' => false, 'default' => array() );
			if ( str_ends_with( $this->name, 'check-post' ) ) {
				$schema['properties'] = array_fill_keys( array( 'reference', 'references', 'fields' ), array( 'type' => 'string' ) );
			}
			if ( str_ends_with( $this->name, 'list-posts' ) ) { $schema['properties']['page'] = array( 'type' => 'integer' ); }
			if ( str_ends_with( $this->name, 'search-content' ) ) {
				$schema['properties'] = array( 'post_type' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => array( 'post', 'page' ) ) ), 'per_page' => array( 'type' => 'integer' ) );
			}
			if ( str_ends_with( $this->name, 'read-content-bodies' ) ) { $schema['properties']['ids'] = array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ); }
			return $schema;
		}
	};
	$config = new class( $declaration ) {
		public function __construct( private object $tool ) {}
		public array $extra = array();
		public function getFunctionDeclarations() { return array_merge( array( $this->tool ), $this->extra ); }
		public function getSystemInstruction() { return 'Read only.'; }
		public function getWebSearch() { return null; }
		public function getMaxTokens() { return 512; }
	};
	$model_class = new ReflectionClass( Npcink_Cloud_WordPress_AI_Workspace_Model::class );
	$model = $model_class->newInstanceWithoutConstructor();
	$property = $model_class->getProperty( 'config' );
	if ( PHP_VERSION_ID < 80100 ) { $property->setAccessible( true ); }
	$property->setValue( $model, $config );
	$tool_part = static fn( $result, $args = array(), $id = 'call-1' ) => new class( $result, $declaration->name, $args, $id ) {
		public function __construct( private ?array $result, private string $name, private array $args, private string $id ) {}
		public function getText() { return null; }
		public function getType() { return $this; }
		public function isFunctionCall() { return null === $this->result; }
		public function isFunctionResponse() { return ! $this->isFunctionCall(); }
		public function getFunctionCall() { return $this; }
		public function getFunctionResponse() { return $this; }
		public function getName() { return $this->name; }
		public function getId() { return $this->id; }
		public function getArgs() { return $this->args; }
		public function getResponse() { return $this->result; }
	};
	$follow_up = static function ( $question, $result, $args = array(), $extra = array() ) use ( $model, $tool_part, &$maca_http_requests, &$maca_http_response_queue ) {
		$prompt = array(
			new Message( Role::user(), array( new MessagePart( $question ) ) ),
			new Message( Role::model(), array( $tool_part( null, $args ), ...( $extra[0] ?? array() ) ) ),
			new Message( Role::user(), array( $tool_part( $result ), ...( $extra[1] ?? array() ) ) ),
		);
		$before = count( $maca_http_requests );
		$stop = new LogicException( 'Stop at the simulated HTTP boundary.' );
		$maca_http_response_queue[] = static function () use ( $stop ) { throw $stop; };
		try {
			$model->generateTextResult( $prompt );
		} catch ( LogicException $error ) {
			if ( $stop !== $error ) { throw $error; }
		}
		maca_assert( $before + 1 === count( $maca_http_requests ), 'One simulated request for the tool follow-up.' );
		$body = json_decode( end( $maca_http_requests )['args']['body'], true );
		$scene = $body['input']['operation_contract']['request'];
		maca_assert( 'workspace_readonly' === $body['input']['operation_contract']['task'] && 0 === $body['retention_ttl'] && 0 === $body['retry_max'], 'Workspace uses the no-store, no-retry contract.' );
		return $scene;
	};
	$versions = array( 'wp_version' => '7.2', 'php_version' => '8.4.21' );
	foreach ( array(
		array( 'Helping local libraries digitize archives.', $versions ),
		array( '', $versions ),
		array( 'Helping local libraries digitize archives.', array() ),
	) as [ $tagline, $host_versions ] ) {
		$expected = array( 'timezone' => 'Asia/Shanghai' ) + $host_versions;
		$result = array( 'wp_tool_result' => array(
			'ability' => 'ai/get-site-info', 'round' => 1, 'status' => 'success',
			'provenance' => array( 'site' => 'https://internal.invalid', 'requested_by' => array( 'user_id' => 123 ) ),
			'data' => $expected + array(
				'name' => 'Example Times', 'tagline' => $tagline, 'home_url' => 'https://internal.invalid/',
				'language' => 'zh_CN', 'date_format' => 'Y-m-d', 'time_format' => 'H:i', 'theme' => 'Sample', 'is_block_theme' => true,
			),
		) );
		$scene = $follow_up( 'Who does this site help and what is the evidence?', $result );
		maca_assert( ! preg_match( '/Example Times|Helping local libraries|internal\.invalid|requested_by/', json_encode( $scene ) ), 'Do not copy site facts into other Workspace fields.' );
		maca_assert( 'Returns the site timezone and, when authorized, WordPress and PHP versions only.' === $scene['tools'][0]['description'], 'Declare only the projected site facts.' );
		maca_assert( array( 'wp_tool_result' => array( 'ability' => 'ai/get-site-info', 'status' => 'success', 'data' => $expected ) ) === $scene['messages'][2]['parts'][0]['response'], 'Never forward site identity, tagline or provenance, or invent missing versions.' );
	}
	function get_locale() { return 'zh_CN'; }
	function wp_specialchars_decode( $text, $flags ) { return htmlspecialchars_decode( $text, $flags ); }
	$maca_options += array( 'blogname' => '图书馆 &amp; 档案', 'blogdescription' => '帮助地方图书馆数字化馆藏。', 'date_format' => 'Y年n月j日', 'time_format' => 'H:i' );
	$maca_options['blog_public'] = '1';
	$facts = array( 'name' => '图书馆 & 档案', 'tagline' => $maca_options['blogdescription'], 'language' => 'zh_CN', 'date_format' => 'Y年n月j日', 'time_format' => 'H:i' );
	$base = array( 'timezone' => 'Asia/Shanghai' );
	$site_scene = static function ( $info ) use ( $follow_up, $result, $base ) {
		$result['wp_tool_result']['data'] = $base + $info + array( 'home_url' => home_url( '/' ), 'theme' => 'PRIVATE' );
		$scene = $follow_up( '这个网站帮助谁？', $result );
		maca_assert( ! preg_match( '/PRIVATE|requested_by|internal\.invalid/', json_encode( $scene ) ), 'No theme or provenance in the scene.' );
		return $scene['messages'][2]['parts'][0]['response']['wp_tool_result']['data'];
	};
	maca_assert( $base === $site_scene( $facts ), 'Indexability alone is not public site approval.' );
	$grant = true;
	add_filter( 'npcink_workspace_public_site_info_allowed', static function ( $default, $home, $fields ) use ( &$grant ) {
		return home_url( '/' ) === $home && ! isset( $fields['theme'] ) && $grant;
	}, 10, 3 );
	maca_assert( $base + $facts === $site_scene( $facts ), 'Approved matching site facts reach the model request.' );
	$maca_options['blog_public'] = '0';
	maca_assert( $base === $site_scene( $facts ), 'Nonpublic site overrides approval.' );
	$maca_options['blog_public'] = '1';
	maca_assert( $base === $site_scene( array( 'home_url' => 'https://other.invalid/' ) + $facts ), 'Do not borrow approval across sites.' );
	foreach ( array( '', 'owner@example.com', 'https://intranet.invalid', 'api_key=secret', '<b>test</b>', '13812345678', '10.0.0.1', 'fd00::1' ) as $text ) {
		$maca_options['blogdescription'] = $text;
		$sent = $site_scene( array( 'tagline' => $text ) + $facts );
		maca_assert( isset( $sent['name'] ) && ( '' === $text ? '' === $sent['tagline'] : ! isset( $sent['tagline'] ) ), 'Preserve an empty tagline but omit an unsafe one in full.' );
	}
	maca_assert( ! isset( $site_scene( $facts )['tagline'] ), 'Never replay a stale tagline.' );
	$maca_options['blogdescription'] = $facts['tagline'];
	$unsafe = array( 'name' => 'admin@example.com', 'time_format' => 'secret', 'date_format' => 'Y-m-d <script>', 'language' => 'en_US' );
	maca_assert( $base + array( 'tagline' => $facts['tagline'] ) === $site_scene( $unsafe + $facts ), 'Do not backfill missing or mismatched fields from settings.' );
	maca_assert( $base === $site_scene( array() ), 'No extra fields when the tool omitted them.' );
	$change = static function () use ( &$grant ) { $grant = false; };
	add_filter( 'npcink_workspace_search_status', static function ( $status ) use ( &$change ) { if ( $change ) { $change(); } return $status; } );
	maca_assert( $base === $site_scene( $facts ), 'Revocation during request assembly takes effect before dispatch.' );
	$declaration->name = 'wpab__npcink-workspace__check-post';
	$check_args = array( 'references' => 'post_123456789,post_234567890,post_345678901' );
	$checks = array( 'items' => array() );
	foreach ( explode( ',', $check_args['references'] ) as $index => $reference ) {
		$checks['items'][] = array( 'reference' => $reference, 'excerpt' => array( 'present' => false ), 'featured_media' => array( 'assigned' => true ) )
			+ ( 2 === $index ? array( 'unavailable_fields' => array( 'categories' ) ) : array( 'categories' => array( 'assigned' => 0 === $index ) ) );
	}
	$check_result = static fn( $value ) => array( 'wp_tool_result' => array( 'ability' => 'npcink-workspace/check-post', 'status' => 'success', 'data' => $value ) );
	$check_project = static fn( $value ) => Npcink_Cloud_Workspace_Batch::project( 'npcink-workspace/check-post', $check_result( $value ), $check_args );
	maca_assert( null === $check_project( $checks ), 'No batch without a current receipt.' );
	add_filter( 'npcink_workspace_checks_verified', static fn() => true );
	$bad_checks = $checks;
	$bad_checks['items'][0]['post_id'] = 123;
	maca_assert( null === $check_project( $bad_checks ) && null === $check_project( array( 'items' => array_reverse( $checks['items'] ) ) ), 'No raw IDs or reordered rows even with a positive filter.' );
	$scene = $follow_up( '最近发布的三篇文章有哪些缺少摘要、特色图片或分类？', $check_result( $checks ), $check_args );
	maca_assert( $checks === $scene['messages'][2]['parts'][0]['response']['wp_tool_result']['data'], 'Three article checks in one response, retaining unknown category.' );
	$expect_block = static function ( $run ) use ( &$maca_http_requests, &$maca_http_response_queue ) {
		$before = count( $maca_http_requests );
		try { $run(); } catch ( \WordPress\AiClient\Common\Exception\RuntimeException $error ) { $denied = true; }
		maca_assert( ! empty( $denied ) && count( $maca_http_requests ) === $before, 'Late revocation or connection drift must prevent dispatch.' );
		array_pop( $maca_http_response_queue );
	};
	$change = static function () use ( &$allowed ) { $allowed = false; };
	$expect_block( static fn() => $follow_up( 'Checks', $check_result( $checks ), $check_args ) );
	$allowed = true;
	$change = null;
	$grant = true;
	$declaration->name = 'wpab__ai__get-site-info';
	$info = $result;
	$info['wp_tool_result']['data'] = $base + $facts + array( 'home_url' => home_url( '/' ) );
	$extra = array( array( $tool_part( null, array(), 'site' ) ), array( $tool_part( $info, array(), 'site' ) ) );
	$site_tool = clone $declaration;
	$config->extra = array( $site_tool );
	$declaration->name = 'wpab__npcink-workspace__check-post';
	add_filter( 'npcink_workspace_checks_verified', static function ( $ok ) use ( &$grant ) { $grant = false; return $ok; }, 20 );
	$scene = $follow_up( 'Checks and site', $check_result( $checks ), $check_args, $extra );
	maca_assert( ! $grant && $base === $scene['messages'][2]['parts'][1]['response']['wp_tool_result']['data'], 'Do not send site facts revoked during batch verification.' );
	$config->extra = array();
	$declaration->name = 'wpab__ai__get-site-info';
	$grant = true;
	$approvals = 0;
	add_filter( 'npcink_workspace_public_site_info_allowed', static function ( $ok ) use ( &$approvals, &$grant ) {
		if ( 2 === ++$approvals ) { $grant = false; }
		return $ok && $grant;
	}, 20 );
	$expect_block( static fn() => $follow_up( 'Two site results', $info, array(), $extra ) );
	$grant = true;
	$change = static function () use ( $cap_fixture ) {
		$settings = Npcink_Cloud_Addon_Settings::get_settings();
		$settings['site_id'] = 'site_changed';
		maca_assert( Npcink_Cloud_Addon_Settings::write_settings( $settings ), 'Switch fixture connection.' );
		Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( $cap_fixture );
	};
	$expect_block( static fn() => $site_scene( $facts ) );
	$change = null;
	maca_seed_settings( true, 'http://127.0.0.1:18010' );
	$option = Npcink_Cloud_Addon_Settings::option_name();
	$original = $maca_options[ $option ];
	$change = static function () use ( &$maca_options, $option ) { $maca_options[ $option ]['wordpress_ai_connector_enabled'] = false; };
	$expect_block( static fn() => $site_scene( $facts ) );
	$maca_options[ $option ] = $original;
	$change = null;
	$on_approval = null;
	add_filter( 'npcink_workspace_public_site_info_allowed', static function ( $ok ) use ( &$on_approval ) {
		if ( $on_approval ) { $on_approval(); }
		return $ok;
	}, 30 );
	$declaration->name = 'wpab__npcink-workspace__list-posts';
	$list = static fn( $data ) => array( 'wp_tool_result' => array(
		'ability' => 'npcink-workspace/list-posts', 'status' => 'success', 'data' => $data,
	) );
	$unknown = array( 'unavailable_fields' => array( 'total' ) );
	foreach ( array(
		array( 'page' => 2, 'items' => array() ) + $unknown,
		array( 'page' => 1, 'items' => array() ) + $unknown,
		array( 'page' => 1, 'total' => 0, 'truncated' => false, 'items' => array() ),
		array( 'page' => 1, 'items' => array() ),
	) as $data ) {
		$scene = $follow_up( 'How many public articles are there?', $list( $data + array( 'debug' => 'DO_NOT_SEND' ) ), array( 'page' => $data['page'] ) );
		$sent = $scene['messages'][2]['parts'][0]['response']['wp_tool_result']['data'];
		ksort( $sent );
		ksort( $data );
		maca_assert( $sent === $data, 'Preserve unavailable total, real zero and legacy omission separately.' );
	}
	foreach ( array( $unknown + array( 'total' => 0 ), array( 'unavailable_fields' => array( 'total', 'DO_NOT_SEND' ) ), array( 'unavailable_fields' => 'total' ) ) as $bad ) {
		maca_assert( null === Npcink_Cloud_Workspace_Batch::project( 'npcink-workspace/list-posts', $list( $bad + array( 'items' => array() ) ) ), 'Reject conflicting or unrecognized list metadata.' );
	}
	$relations_args = array( 'membership' => 'categories,tags', 'date_after' => '2026-01-01' );
	$article = array( 'reference' => 'post_123456789', 'title' => 'Plants', 'published' => '2026-01-01', 'modified' => '2026-01-02', 'categories' => array( 'Garden', 'Spring' ), 'tags' => array() );
	$rows = array( 'items' => array( $article ), 'total' => 1, 'truncated' => false );
	$project = static fn( $data, $args ) => Npcink_Cloud_Workspace_Batch::project( 'npcink-workspace/list-posts', $list( $data ), $args );
	maca_assert( null === $project( $rows, $relations_args ) && ! isset( $project( $rows, array() )['wp_tool_result']['data']['items'][0]['categories'] ), 'No implicit membership access or unsolicited fields.' );
	$relation_grant = true;
	add_filter( 'npcink_workspace_post_relations_allowed', static function () use ( &$relation_grant ) { return $relation_grant; } );
	maca_assert( null === $project( $rows, $relations_args ), 'Consent alone cannot replace a Toolkit receipt.' );
	add_filter( 'npcink_workspace_post_relations_verified', static fn() => true );
	$scene = $follow_up( '最近的文章属于哪些分类？', $list( $rows ), $relations_args );
	maca_assert( $article === $scene['messages'][2]['parts'][0]['response']['wp_tool_result']['data']['items'][0], 'Selected membership survives the actual follow-up; no body required.' );
	$config->extra = array( $site_tool );
	$on_approval = static function () use ( &$relation_grant ) { $relation_grant = false; };
	$expect_block( static fn() => $follow_up( 'Membership and site', $list( $rows ), $relations_args, $extra ) );
	maca_assert( ! $relation_grant, 'Membership revoked inside site approval.' );
	$on_approval = null;
	$relation_grant = true;
	$config->extra = array();
	$group_args = array( 'group_by' => 'category' );
	$groups = array( 'total' => 1, 'included' => 1, 'truncated' => false, 'groups' => array( array( 'label' => 'Garden', 'count' => 1, 'n' => 1, 'private' => true ) ) );
	$scene = $follow_up( '各分类有多少篇？', $list( $groups ), $group_args );
	maca_assert( array( 'label' => 'Garden', 'count' => 1 ) === $scene['messages'][2]['parts'][0]['response']['wp_tool_result']['data']['groups'][0], 'Only bounded group labels and counts leave the host.' );
	maca_assert( null === $project( array( 'included' => 0 ) + $groups, $group_args ), 'Reject unaccounted articles.' );
	$rows['items'][0]['tags'] = array( 'hidden@example.org' );
	maca_assert( null === $project( $rows, $relations_args ), 'Sensitive tag blocked.' );
	unset( $rows['items'][0]['tags'] );
	$rows['unavailable_fields'] = array( 'tags' );
	maca_assert( array( 'tags' ) === $project( $rows, $relations_args )['wp_tool_result']['data']['unavailable_fields'], 'Missing tags are not an empty list.' );
	$term_tool = 'npcink-workspace/list-terms';
	$term = array( 'name' => 'Garden', 'count' => 90, 'reference' => 'category_ref_123456789' );
	$term_response = array( 'wp_tool_result' => array( 'ability' => $term_tool, 'status' => 'success', 'data' => array( 'items' => array( $term ) ) ) );
	maca_assert( $term === Npcink_Cloud_Workspace_Batch::project( $term_tool, $term_response, array( 'taxonomy' => 'category' ) )['wp_tool_result']['data']['items'][0] && null === Npcink_Cloud_Workspace_Batch::project( $term_tool, $term_response, array( 'taxonomy' => 'post_tag' ) ), 'References retain taxonomy scope.' );
	add_filter( 'npcink_workspace_search_status', static function ( $status ) use ( &$relation_grant ) { $relation_grant = false; return $status; } );
	$before_revoke = count( $maca_http_requests );
	try {
		$follow_up( '各分类有多少篇？', $list( $groups ), $group_args );
	} catch ( \WordPress\AiClient\Common\Exception\RuntimeException $error ) {
		$blocked = true;
	}
	maca_assert( ! empty( $blocked ) && ! $relation_grant && $before_revoke === count( $maca_http_requests ), 'Late membership revocation prevents dispatch.' );
	array_pop( $maca_http_response_queue );
	$hooks_seen = 0;
	add_filter( 'npcink_workspace_search_candidates', static function ( $rows ) use ( &$hooks_seen ) { ++$hooks_seen; return $rows; } );
	$history = static function () {
		$name = 'ai/search-content';
		Npcink_Cloud_Workspace_Batch::project( $name, array( 'wp_tool_result' => array(
			'ability' => $name, 'status' => 'success', 'data' => array( 'results' => array() ),
		) ), array( 'search' => 'fixture' ) );
	};
	$allowed = false;
	$history();
	maca_assert( 0 === $hooks_seen, 'Revoked Workspace access skips paid candidate hooks.' );
	$allowed = true;
	$history();
	maca_assert( 1 === $hooks_seen, 'The authorized turn projects candidates once.' );
	maca_assert( Connector::using_workspace_model(), 'The activated model is bound to this frame.' );
	// Exercise the real declaration and outgoing request, not just the row helper.
	$public = new class {
		public function max_posts( $ability ) { return 'ai/search-content' === $ability ? 20 : 5; }
		public function allows( $ability, $args ) { return true; }
		public function project( $ability, $data ) {
			return array( 'results' => array_map( static fn( $row ) => array(
				'id' => $row['id'], 'link' => 'https://example.test/?p=' . $row['id'], 'title' => 'Plants',
			), $data['results'] ) );
		}
	};
	add_filter( 'npcink_workspace_public_read_policy', static fn() => $public );
	add_filter( 'npcink_workspace_listed_post_ids', static fn() => array( 42 ) );
	$search = clone $declaration;
	$search->name = 'wpab__ai__search-content';
	$read = clone $declaration;
	$read->name = 'wpab__ai__read-content-bodies';
	$config->extra = array( $search );
	$plain = $list( array( 'items' => array( $article + array( 'id' => 99, 'link' => 'PRIVATE' ) ) ) );
	$scene = $follow_up( 'Compare recent articles', $plain );
	$sent = $scene['messages'][2]['parts'][0]['response']['wp_tool_result']['data']['items'][0];
	maca_assert( ! isset( $sent['id'] ) && ! isset( $sent['link'] ), 'Without body declaration the original list stays narrow.' );
	$config->extra[] = $read;
	$scene = $follow_up( 'Compare recent articles', $plain );
	$sent = $scene['messages'][2]['parts'][0]['response']['wp_tool_result']['data']['items'][0];
	maca_assert( 42 === $sent['id'] && 'https://example.test/?p=42' === $sent['link'] && ! isset( $sent['categories'] ) && 1 === $hooks_seen, 'Only verified IDs and public links, no search or implicit relation access.' );
	maca_assert( str_contains( $scene['tools'][2]['description'], 'list-posts' ), 'Body tool advertises the direct path.' );
	// Exercise the serialized follow-up with an empty result, not just the status hook.
	$declaration->name = $search->name;
	$config->extra = array();
	$search_status = '';
	add_filter( 'npcink_workspace_search_status', static function () use ( &$search_status ) { return $search_status; } );
	$empty_search = array( 'wp_tool_result' => array( 'ability' => 'ai/search-content', 'status' => 'success', 'data' => array( 'results' => array() ) ) );
	foreach ( array( 'available' => 'may have added no candidates', 'degraded' => 'reranking failed', 'unavailable' => 'search was unavailable' ) as $search_status => $note ) {
		$scene = $follow_up( 'Do we have any articles about plants?', $empty_search, array( 'post_type' => array( 'post' ), 'per_page' => 5 ) );
		maca_assert( str_contains( $scene['tools'][0]['description'], 'Empty results do not establish absence' ) && str_contains( $scene['system_instruction'], $note ), 'Bound coverage and distinguish search status: ' . $search_status );
		maca_assert( $empty_search === $scene['messages'][2]['parts'][0]['response'], 'No invented hits or private coverage metadata.' );
	}
	$search_status = '';
	$page = $empty_search;
	$page['wp_tool_result']['data']['results'] = array_map( static fn( $id ) => array( 'id' => $id, 'raw' => 'PRIVATE' ), range( 1, 10 ) );
	$scene = $follow_up( 'Show ten articles', $page, array( 'post_type' => array( 'post' ), 'per_page' => 10 ) );
	$sent = $scene['messages'][2]['parts'][0]['response']['wp_tool_result']['data']['results'];
	maca_assert( range( 1, 10 ) === array_column( $sent, 'id' ) && ! str_contains( json_encode( $scene ), 'PRIVATE' ) && 'Read only.' === $scene['system_instruction'], 'Preserve a full authorized page without claiming a knowledge search.' );
	$before_disabled = $hooks_seen;
	$identifier_name = 'npcink-workspace/public-identifiers';
	$identifier_args = array( 'selection' => 'fixture-list:scope=public' );
	$identifier_data = array( 'names' => array( 'book' ), 'truncated' => false );
	$identifier_result = static fn( $data ) => array( 'wp_tool_result' => array( 'ability' => $identifier_name, 'status' => 'success', 'data' => $data ) );
	$identifier_project = static fn( $args, $data ) => Npcink_Cloud_Workspace_Batch::project( $identifier_name, $identifier_result( $data ), $args );
	maca_assert( null === $identifier_project( $identifier_args, $identifier_data ), 'No identifier data without a trusted wrapper.' );
	$identifier_tool = new class {
		public function get_description() { return 'Public names.'; }
		public function get_input_schema() {
			return array( 'type' => 'object', 'required' => array( 'selection' ), 'additionalProperties' => false,
				'properties' => array( 'selection' => array( 'type' => 'string', 'enum' => array( 'fixture-list:scope=public' ) ) ) );
		}
	};
	$identifier_grant = true;
	add_filter( 'npcink_workspace_identifier_tool', static function () use ( &$identifier_grant, $identifier_tool ) { return $identifier_grant ? $identifier_tool : null; } );
	maca_assert( null === $identifier_project( $identifier_args, $identifier_data ), 'No receipt, no data.' );
	add_filter( 'npcink_workspace_identifiers_verified', static fn() => true );
	foreach ( array( array( 'names' => array( 'private@example.test' ) ), array( 'truncated' => 1 ), array( 'extra' => 'PRIVATE' ), array( 'names' => array_fill( 0, 21, 'book' ) ) ) as $invalid ) {
		maca_assert( null === $identifier_project( $identifier_args, $invalid + $identifier_data ), 'Reject malformed or unbounded identifiers even with a receipt.' );
	}
	maca_assert( null === $identifier_project( array( 'selection' => 'unknown' ), $identifier_data ), 'No unlisted selection.' );
	$declaration->name = 'wpab__npcink-workspace__public-identifiers';
	$config->extra = array();
	$scene = $follow_up( 'List public identifiers', $identifier_result( $identifier_data ), $identifier_args );
	maca_assert( $scene['tools'][0]['parameters'] === $identifier_tool->get_input_schema() && $scene['messages'][2]['parts'][0]['response'] === $identifier_result( $identifier_data ), 'Use the approved declaration and bounded result in the actual request.' );
	$config->extra = array( $site_tool );
	$on_approval = static function () use ( &$identifier_grant ) { $identifier_grant = false; };
	$expect_block( static fn() => $follow_up( 'Identifiers and site', $identifier_result( $identifier_data ), $identifier_args, $extra ) );
	maca_assert( ! $identifier_grant, 'Identifier permission revoked inside site approval.' );
	$on_approval = null;
	$config->extra = array();
	$identifier_grant = false;
	maca_assert( null === $identifier_project( $identifier_args, $identifier_data ), 'Revoked wrapper is not transportable.' );
	$inner = new WP_REST_Request( '/ai/v1/workspace/messages' );
	Connector::begin_rest_ability_context( null, array(), $inner );
	maca_assert( ! Connector::using_workspace_model(), 'Another Workspace frame cannot borrow the active model.' );
	Connector::clear_rest_ability_context( null, array(), $inner );
	Connector::begin_rest_ability_context( null, array(), $nested );
	maca_assert( ! Connector::in_workspace_turn(), 'Nested callbacks cannot borrow turn scope.' );
	Connector::clear_rest_ability_context( null, array(), $nested );
	maca_assert( Connector::in_workspace_turn(), 'Restore the outer turn.' );
	Connector::clear_rest_ability_context( null, array(), $turn );
	maca_assert( ! Connector::in_workspace_turn(), 'No scope after the turn.' );
	maca_set_wordpress_ai_connector_enabled( false );
	Connector::begin_rest_ability_context( null, array(), $turn );
	$history();
	maca_assert( $before_disabled === $hooks_seen, 'Disabled connector skips candidate lookup.' );
	Connector::clear_rest_ability_context( null, array(), $turn );
	maca_assert( null === Npcink_Cloud_WordPress_AI_Workspace_Local_Config::transport(), 'Recheck opt-out before sending.' );
}
