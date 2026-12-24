<?php
/** Isolate host permissions and immutable pilot flags from the other connector tests. */
namespace WordPress\AI\Experiments\AI_Workspace {
	final class AI_Workspace {
		public static function user_can_use(): bool { return $GLOBALS['allowed']; }
	}
}
namespace {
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
	Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( array( 'entitlement' => array( 'wordpress_ai_capabilities' => array(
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
	Connector::begin_rest_ability_context( null, array(), $nested );
	maca_assert( ! Connector::in_workspace_turn(), 'Nested callbacks cannot borrow turn scope.' );
	Connector::clear_rest_ability_context( null, array(), $nested );
	maca_assert( Connector::in_workspace_turn(), 'Restore the outer turn.' );
	Connector::clear_rest_ability_context( null, array(), $turn );
	maca_assert( ! Connector::in_workspace_turn(), 'No scope after the turn.' );
	maca_set_wordpress_ai_connector_enabled( false );
	Connector::begin_rest_ability_context( null, array(), $turn );
	$history();
	maca_assert( 1 === $hooks_seen, 'Disabled connector skips candidate lookup.' );
	Connector::clear_rest_ability_context( null, array(), $turn );
	maca_assert( null === Npcink_Cloud_WordPress_AI_Workspace_Local_Config::transport(), 'Recheck opt-out before sending.' );
}
