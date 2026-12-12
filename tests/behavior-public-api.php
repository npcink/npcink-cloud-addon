<?php
/**
 * Behavior tests for public API compatibility and non-secret state projection.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

maca_reset_test_state();
require MACA_TEST_ROOT . '/scripts/update-php-api-reference.php';
maca_seed_settings( true );

$state = npcink_cloud_addon_get_connection_state();
maca_assert(
	true === ( $state['configured'] ?? null )
	&& true === ( $state['verified'] ?? null )
	&& true === ( $state['site_knowledge_delivery_enabled'] ?? null )
	&& true === ( $state['wordpress_ai_connector_enabled'] ?? null )
	&& ! array_key_exists( 'secret', $state )
	&& ! array_key_exists( 'site_id', $state )
	&& ! array_key_exists( 'key_id', $state ),
	'Behavior: public connection state exposes local status and permissions without credentials or identifiers.'
);

$deprecated_settings = npcink_cloud_addon_get_settings();
maca_assert(
	is_array( $deprecated_settings )
	&& ! array_key_exists( 'secret', $deprecated_settings )
	&& ! array_key_exists( 'credential_envelope', $deprecated_settings )
	&& ! function_exists( 'npcink_cloud_addon_runtime_client' )
	&& Npcink_Cloud_Runtime_Client_Factory::configured() instanceof Npcink_Cloud_Runtime_Client,
	'Behavior: the deprecated raw settings seam stays callable without exposing the signing secret, and the concrete runtime client seam is removed from the public API.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'data'   => array( 'contract_version' => 'customer_journey_summary.v1' ),
		)
	),
);
$summary = npcink_cloud_addon_get_customer_journey_summary( 48, 'pilot_1' );
$summary_request = $GLOBALS['maca_http_requests'][0] ?? array();
maca_assert(
	! is_wp_error( $summary )
	&& false !== strpos( (string) ( $summary_request['url'] ?? '' ), '/v1/customer-journey/summary?window_hours=48&cohort_id=pilot_1' )
	&& 'GET' === (string) ( $summary_request['args']['method'] ?? '' ),
	'Behavior: the manual customer-journey helper performs one bounded signed read without adding an analytics UI.'
);

$request_count = count( $GLOBALS['maca_http_requests'] );
$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body' => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'events_total' => 4 ) ) ),
);
$feedback_summary = npcink_cloud_addon_get_agent_feedback_summary( 48, 'feedback_summary_trace' );
$feedback_request = $GLOBALS['maca_http_requests'][ $request_count ] ?? array();
maca_assert(
	is_array( $feedback_summary )
	&& 4 === ( $feedback_summary['data']['events_total'] ?? null )
	&& false !== strpos( (string) ( $feedback_request['url'] ?? '' ), '/v1/agent-feedback/summary?window_hours=48' )
	&& 'GET' === ( $feedback_request['args']['method'] ?? '' )
	&& ! empty( $feedback_request['args']['headers']['X-Npcink-Signature'] )
	&& false === Npcink_Cloud_Addon_Settings::is_monitoring_enabled()
	&& ! isset( $GLOBALS['maca_options']['npcink_cloud_addon_agent_feedback_summary'] ),
	'Behavior: the Toolbox feedback summary facade keeps its signed read with monitoring off and creates no local summary mirror.'
);

$request_count = count( $GLOBALS['maca_http_requests'] );
$unexpected_field = npcink_cloud_addon_execute_toolbox_content_support_runtime(
	array(
		'ability_name' => 'npcink-toolbox/ai-content-support',
		'contract_version' => 'hosted_ai_content_support.v1',
		'input' => array(),
		'unexpected' => true,
	)
);
$nested_secret = npcink_cloud_addon_execute_toolbox_site_helper_runtime(
	array(
		'ability_name' => 'npcink-toolbox/ai-site-helper',
		'contract_version' => 'hosted_ai_site_helper.v1',
		'input' => array( 'api_key' => 'must-not-pass' ),
	)
);
$excessive_timeout = npcink_cloud_addon_submit_toolbox_nightly_inspection(
	array(
		'ability_name' => 'npcink-toolbox/analyze-nightly-content-batch',
		'contract_version' => 'cloud_batch_runtime_request.v1',
		'input' => array(),
		'timeout_seconds' => 61,
	)
);
maca_assert(
	is_wp_error( $unexpected_field )
	&& 'cloud_toolbox_payload_invalid' === $unexpected_field->get_error_code()
	&& is_wp_error( $nested_secret )
	&& 'cloud_toolbox_payload_invalid' === $nested_secret->get_error_code()
	&& is_wp_error( $excessive_timeout )
	&& 'cloud_toolbox_runtime_limits_invalid' === $excessive_timeout->get_error_code()
	&& $request_count === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: Toolbox facades reject unknown top-level fields, recursive credential fields, and excessive runtime limits before Cloud transport.'
);

$faq_runtime = array(
	'ability_name'     => 'npcink-toolbox/ai-content-support',
	'contract_version' => 'hosted_ai_content_support.v1',
	'input'            => array( 'messages' => array() ),
	'timeout_seconds'  => 30,
	'retry_max'        => 0,
);
foreach ( array( 'editor_body_faq_fixture' => 40, 'editor_other_fixture' => 30 ) as $key => $expected_timeout ) {
	$request_count = count( $GLOBALS['maca_http_requests'] );
	$GLOBALS['maca_http_response_queue'][] = array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'status' => 'succeeded' ) ) ),
	);
	// A FAQ-like trace alone must not widen another caller's transport budget.
	$result = npcink_cloud_addon_execute_toolbox_content_support_runtime( $faq_runtime, 'editor_body_faq_trace_fixture', $key );
	$outbound = $GLOBALS['maca_http_requests'][ $request_count ]['args'] ?? array();
	maca_assert(
		'succeeded' === ( $result['data']['status'] ?? null )
		&& $request_count + 1 === count( $GLOBALS['maca_http_requests'] )
		&& $expected_timeout === ( $outbound['timeout'] ?? null )
		&& $faq_runtime === json_decode( (string) ( $outbound['body'] ?? '' ), true )
		&& ! empty( $outbound['headers']['X-Npcink-Signature'] ),
		'Behavior: FAQ gets transport-only headroom; other content-support requests and the signed Cloud payload stay unchanged (' . $key . ').'
	);
}

$ask_runtime = array_merge( $faq_runtime, array(
	'profile_id'          => 'text.ai',
	'execution_kind'      => 'text',
	'execution_pattern'   => 'inline',
	'data_classification' => 'pii',
	'storage_mode'        => 'no_store',
	'retention_ttl'       => 0,
	'timeout_seconds'     => 15,
	'policy'              => array( 'allow_fallback' => false ),
) );
$ask_uuid = '00000000-0000-4000-8000-0123456789ab';
$ask_key = 'smart_ask_' . $ask_uuid;
$ask_run = 'run_0123456789abcdef0123456789abcdef';
$request_count = count( $GLOBALS['maca_http_requests'] );
// Reproduce a Cloud timeout receipt arriving after the provider's 15-second deadline, without sleeping or calling Cloud.
$GLOBALS['maca_http_response_queue'][] = static function ( string $url, array $args ) use ( $ask_run ) {
	if ( $args['timeout'] <= 16 ) {
		return new WP_Error( 'http_request_failed', 'Fixture: WordPress stopped waiting before the Cloud response arrived.' );
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode( array(
			'status'     => 'error',
			'error_code' => 'provider.timeout',
			'data'       => array( 'run_id' => $ask_run, 'status' => 'failed', 'error_stage' => 'provider' ),
		) ),
	);
};
$result = Npcink_Cloud_Runtime_Client_Factory::configured()->execute_runtime( $ask_runtime, $ask_key, $ask_key );
$outbound = $GLOBALS['maca_http_requests'][ $request_count ]['args'] ?? array();
$error_data = is_wp_error( $result ) ? $result->get_error_data() : array();
maca_assert(
	is_wp_error( $result ) && 'cloud_provider_timeout' === $result->get_error_code()
	&& 'provider.timeout' === ( $error_data['cloud_error_code'] ?? null )
	&& $ask_run === ( $error_data['cloud_error_data']['run_id'] ?? null )
	&& 'provider' === ( $error_data['cloud_error_data']['error_stage'] ?? null )
	&& $request_count + 1 === count( $GLOBALS['maca_http_requests'] )
	&& 'POST' === ( $outbound['method'] ?? null ) && 25 === ( $outbound['timeout'] ?? null )
	&& $ask_runtime === json_decode( (string) ( $outbound['body'] ?? '' ), true )
	&& ! empty( $outbound['headers']['X-Npcink-Signature'] ),
	'Behavior: Smart Ask receives the delayed Cloud timeout and its real run receipt with one signed POST and an unchanged execution budget.'
);

$request_count = count( $GLOBALS['maca_http_requests'] );
$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'Fixture: No response from Cloud.' );
$result = Npcink_Cloud_Runtime_Client_Factory::configured()->execute_runtime( $ask_runtime, $ask_key, $ask_key );
$error_data = is_wp_error( $result ) ? $result->get_error_data() : array();
maca_assert(
	is_wp_error( $result ) && 'cloud_runtime_request_failed' === $result->get_error_code()
	&& true === ( $error_data['dispatch_unconfirmed'] ?? null )
	&& ! isset( $error_data['run_id'] ) && ! isset( $error_data['cloud_error_data']['run_id'] )
	&& $request_count + 1 === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: Smart Ask with no Cloud response does not manufacture a receipt or resend execution.'
);

foreach ( array( $ask_key => 25, 'editor_other_fixture' => 15, 'smart_ask_attachment_answer_' . $ask_uuid => 15, 'smart_ask_read_followup_' . $ask_uuid => 15 ) as $key => $expected_timeout ) {
	$request_count = count( $GLOBALS['maca_http_requests'] );
	$GLOBALS['maca_http_response_queue'][] = array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'status' => 'succeeded', 'run_id' => $ask_run ) ) ),
	);
	$result = Npcink_Cloud_Runtime_Client_Factory::configured()->execute_runtime( $ask_runtime, $ask_key, $key );
	$outbound = $GLOBALS['maca_http_requests'][ $request_count ]['args'] ?? array();
	maca_assert(
		'succeeded' === ( $result['data']['status'] ?? null ) && $ask_run === ( $result['data']['run_id'] ?? null )
		&& $request_count + 1 === count( $GLOBALS['maca_http_requests'] )
		&& $expected_timeout === ( $outbound['timeout'] ?? null ),
		'Behavior: The Smart Ask selector margin is scoped by the signed idempotency key and does not change successful responses (' . $key . ').'
	);
}
