<?php
/**
 * Behavior tests for the WordPress AI connector runtime seam.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

maca_load_addon_classes();
// Retained implementation coverage; default release policy is tested separately.
$retained_pause_policy = new ReflectionProperty( Npcink_Cloud_Discoverability_Pause::class, 'paused_runtime_features' );
$retained_pause_policy->setAccessible( true );
$retained_pause_snapshot = $retained_pause_policy->getValue();
$retained_pause_policy->setValue( null, array() );


maca_seed_settings( true );
$client = new Npcink_Cloud_Runtime_Client( Npcink_Cloud_Addon_Settings::get_settings() );

$http_count_before_unverified_alt_text_upload = count( $GLOBALS['maca_http_requests'] );
maca_seed_settings( false );
$unverified_alt_text_upload = $client->upload_wordpress_ai_alt_text_source(
	array(
		'contents'  => 'bounded-image-bytes',
		'filename'  => 'source.jpg',
		'mime_type' => 'image/jpeg',
	)
);
maca_assert(
	is_wp_error( $unverified_alt_text_upload )
	&& 'cloud_runtime_unverified' === $unverified_alt_text_upload->get_error_code()
	&& $http_count_before_unverified_alt_text_upload === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: WordPress AI alt-text upload requires current Save-and-Verify state before reading transport input or sending HTTP.'
);
maca_seed_settings( true );

/**
 * Builds the single active WordPress operation request accepted by the addon.
 *
 * @param string              $task WordPress operation task.
 * @param array<string,mixed> $scene_request Task scene request.
 * @param array<string,mixed> $runtime_options Optional bounded runtime options.
 * @return array<string,mixed>
 */
function maca_wordpress_operation_request( string $task, array $scene_request, array $runtime_options = array() ): array {
	return array_merge(
		array(
			'contract_version'  => 'cloud_connector_runtime.v1',
			'operation_contract' => array(
				'contract_version' => 'wordpress_operation.v1',
				'task'             => $task,
				'request'          => $scene_request,
			),
		),
		$runtime_options
	);
}

require_once dirname( __DIR__ ) . '/includes/class-cloud-wordpress-ai-workspace-model.php';
$batch_lookup = static function ( $name ) {
	return new class {
		public function prepare_input( $args ) {
			return isset( $args['bad'] ) ? new WP_Error( 'invalid', 'invalid' ) : $args;
		}
		public function check_permissions( $args ) {
			return ! isset( $args['denied'] );
		}
	};
};
$first_call = array( 'name' => 'wpab__ai__get-site-info', 'id' => 'first', 'arguments' => array() );
$next_call  = array( 'name' => 'wpab__npcink-workspace__list-posts', 'id' => 'second', 'arguments' => array( 'post_type' => 'post' ) );
$batch_valid = static function ( array $batch ) use ( $first_call, $next_call, $batch_lookup ) {
	return Npcink_Cloud_Workspace_Batch::valid(
		$batch,
		array( $first_call['name'] => 'ai/get-site-info', $next_call['name'] => 'npcink-workspace/list-posts' ),
		array( 'earlier' => true ),
		$batch_lookup
	);
};
maca_assert( $batch_valid( array( $first_call ) ) && $batch_valid( array( $first_call, $next_call ) ), 'One or two approved calls pass preflight.' );
maca_assert( ! $batch_valid( array() ) && ! $batch_valid( array( $first_call, $next_call, array( 'id' => 'third' ) + $next_call ) ), 'Reject empty or oversized batches.' );
foreach ( array(
	array( 'id' => 'first' ), array( 'id' => 'earlier' ), array( 'id' => '' ), array( 'id' => 5 ),
	array( 'name' => 'wpab__npcink-abilities-toolkit__list-posts' ), array( 'arguments' => 'bad' ),
	array( 'arguments' => array( 'bad' => true ) ), array( 'arguments' => array( 'denied' => true ) ),
) as $invalid_call ) {
	maca_assert( ! $batch_valid( array( $first_call, $invalid_call + $next_call ) ), 'Invalid second call prevents dispatch of the whole batch.' );
}

$workspace_scene = array(
	'messages' => array( array( 'role' => 'user', 'parts' => array( array( 'type' => 'text', 'text' => 'What is the site name?' ) ) ) ),
	'tools'    => array( array( 'type' => 'function', 'name' => 'wpab__ai__get-site-info', 'parameters' => array( 'type' => 'object' ), 'annotations' => array( 'readonly' => true, 'destructive' => false, 'open_world' => false ) ) ),
);
foreach ( array( 'messages', 'tools' ) as $nested_key ) {
	$nested_scene = $workspace_scene;
	$nested_scene['tools'][0]['parameters'][ $nested_key ] = array();
	$invalid = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request( maca_wordpress_operation_request( 'workspace_readonly', $nested_scene ), 'site_test', 'https://wordpress.example.test', '0.1.3-test' );
	maca_assert( is_wp_error( $invalid ) && 'cloud_wp_ai_connector_chat_shape_not_allowed' === $invalid->get_error_code(), 'Workspace exemptions do not recurse.' );
}
foreach ( array( null, true, false, '512', 1.5, array( 1 ), -1, 0, 1, 16384, 16385 ) as $limit ) {
	$normalized = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request(
		maca_wordpress_operation_request( 'workspace_readonly', $workspace_scene + array( 'max_tokens' => $limit ) ),
		'site_test',
		'https://wordpress.example.test',
		'0.1.3-test'
	);
	maca_assert(
		in_array( $limit, array( 1, 16384 ), true )
			? ! is_wp_error( $normalized ) && $limit === ( $normalized['input']['operation_contract']['request']['max_tokens'] ?? null )
			: is_wp_error( $normalized ) && 'cloud_wp_ai_workspace_contract_invalid' === $normalized->get_error_code(),
		'Workspace accepts only integer token limits in range: ' . json_encode( $limit )
	);
}
foreach ( array(
	'absent'  => array( array(), '' ),
	'padded'  => array( array( 'system_instruction' => '  Use the read-only tool.  ' ), 'Use the read-only tool.' ),
	'array'   => array( array( 'system_instruction' => array() ), null ),
	'null'    => array( array( 'system_instruction' => null ), null ),
) as $case => list( $instruction_request, $expected_instruction ) ) {
	$normalized = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request(
		maca_wordpress_operation_request( 'workspace_readonly', $workspace_scene + $instruction_request ),
		'site_test',
		'https://wordpress.example.test',
		'0.1.3-test'
	);
	maca_assert(
		null === $expected_instruction
			? is_wp_error( $normalized ) && 'cloud_wp_ai_connector_system_instruction_invalid' === $normalized->get_error_code()
			: ! is_wp_error( $normalized ) && $expected_instruction === ( $normalized['input']['operation_contract']['request']['system_instruction'] ?? null ),
		'Workspace normalizes optional system instructions and rejects explicit non-strings: ' . $case
	);
}

foreach ( array(
	'text_generation' => array( 'source_text' => 'Draft' ),
	'editorial_notes' => array( 'prompt' => 'Review this paragraph.' ),
) as $profile_task => $profile_scene ) {
	foreach ( array( null, '', " \t\n", 'text.balanced', 'custom.text' ) as $provided_profile ) {
		$options = null === $provided_profile ? array() : array( 'profile_id' => $provided_profile );
		$normalized = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request(
			maca_wordpress_operation_request( $profile_task, $profile_scene, $options ), 'site_test', 'https://wordpress.example.test', '0.1.3-test'
		);
		$expected = '' === trim( (string) $provided_profile ) ? 'text.ai' : $provided_profile;
		maca_assert( ! is_wp_error( $normalized ) && 'text' === $normalized['execution_kind'] && $expected === $normalized['profile_id'], $profile_task . ' defaults only missing or blank profiles: ' . json_encode( $options ) );
	}
}

$media_scene = array( 'source_artifact_id' => 'art_' . str_repeat( 'a', 32 ), 'prompt' => 'Describe the subject.' );
foreach ( array(
	'alt_text_suggest' => array( 'vision.ai', 'vision' ),
	'image_editing'    => array( 'wp-ai.image-editing', 'image_generation' ),
) as $media_task => $media_contract ) {
	foreach ( array( null, '', " \t\n", $media_contract[0], 'text.balanced', 'text.ai', 'custom.media' ) as $provided_profile ) {
		$options = null === $provided_profile ? array() : array( 'profile_id' => $provided_profile );
		$expected = '' === trim( (string) $provided_profile ) ? $media_contract[0] : $provided_profile;
		$normalized = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request(
			maca_wordpress_operation_request( $media_task, $media_scene, $options ), 'site_test', 'https://wordpress.example.test', '0.1.3-test'
		);
		maca_assert(
			! is_wp_error( $normalized ) && 'vision' === $normalized['ability_family'] && $media_contract[1] === $normalized['execution_kind']
			&& $expected === $normalized['profile_id'],
			$media_task . ' defaults only missing or blank profiles: ' . json_encode( $options )
		);
	}
}

$before_retired_calls = count( $GLOBALS['maca_http_requests'] );
foreach ( array( 'title_generation', 'content_summary', 'content_rewrite', 'content_translation', 'image_prompt_generation', 'slug_generation', 'block_container_label_generation' ) as $task ) {
	foreach ( array( false, true ) as $with_projection ) {
		$request = array( 'source_text' => 'Legacy source' );
		if ( $with_projection ) {
			$request['task_contract'] = array( 'contract_version' => 'ai_task_contract.v1', 'task' => $task );
		}
		$result = $client->execute_wordpress_ai_connector_runtime( maca_wordpress_operation_request( $task, $request ) );
		maca_assert( is_wp_error( $result ) && 'cloud_wp_ai_connector_task_not_allowed' === $result->get_error_code() && $before_retired_calls === count( $GLOBALS['maca_http_requests'] ), 'Retired text task cannot send HTTP or be reopened by a projection: ' . $task );
	}
}

// Over-limit source fails locally; the old 4,200-Chinese-character failure is covered below.
require_once MACA_TEST_ROOT . '/includes/class-cloud-wordpress-ai-connector.php';
$oversize_http_count = count( $GLOBALS['maca_http_requests'] );
$oversize_result = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request( 'text_generation', array( 'source_text' => str_repeat( '文', 50001 ) ) )
);
$oversize_message = is_wp_error( $oversize_result ) ? Npcink_Cloud_WordPress_AI_Connector::user_facing_runtime_failure( $oversize_result->get_error_code(), '', $oversize_result->get_error_message() ) : '';
maca_assert(
	is_wp_error( $oversize_result ) && 'cloud_wp_ai_connector_source_text_too_large' === $oversize_result->get_error_code()
	&& $oversize_http_count === count( $GLOBALS['maca_http_requests'] )
	&& str_contains( $oversize_message, 'shorter input' ) && ! str_contains( $oversize_message, 'Try again later' )
	&& ! str_contains( $oversize_message, 'contact support' )
	&& 'cloud_wp_ai_connector_source_text_too_large' === ( get_option( Npcink_Cloud_WordPress_AI_Connector::LAST_AI_ERROR_OPTION, array() )['code'] ?? '' ),
	'Behavior: oversized Chinese title input fails locally without HTTP and asks for shorter input while retaining the real error code.'
);

// Count Unicode code points, preserve markup, and bound auxiliary bytes/instructions.
$formatted_source = '<!-- wp:paragraph --><p>' . str_repeat( '文😀', 24900 ) . '</p><!-- /wp:paragraph -->';
$formatted_source .= str_repeat( '文', 50000 - preg_match_all( '/./us', $formatted_source ) );
foreach ( array( str_repeat( '文', 4200 ), $formatted_source ) as $long_source ) {
    $normalized = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request(
        maca_wordpress_operation_request( 'text_generation', array( 'source_text' => $long_source, 'system_instruction' => str_repeat( '词', 12000 ) ) ), 'site_test', 'https://wordpress.example.test', '0.1.3-test'
    );
    maca_assert( ! is_wp_error( $normalized ) && $long_source === $normalized['input']['operation_contract']['request']['source_text'], 'Behavior: Chinese text up to 50,000 code points including formatting is preserved with 12,000 instruction characters.' );
}
foreach ( array(
    array( array( 'source_text' => 'valid', 'system_instruction' => str_repeat( '词', 12001 ) ), 'cloud_wp_ai_connector_system_instruction_too_large' ),
    array( array( 'source_text' => 'valid', 'extra_context' => 'legacy context' ), 'cloud_wp_ai_connector_text_fields_forbidden' ),
) as $boundary_case ) {
    $rejected = $client->execute_wordpress_ai_connector_runtime( maca_wordpress_operation_request( 'text_generation', $boundary_case[0] ) );
    maca_assert( is_wp_error( $rejected ) && $boundary_case[1] === $rejected->get_error_code() && $oversize_http_count === count( $GLOBALS['maca_http_requests'] ), 'Behavior: standard text rejects oversized instructions and legacy fields without HTTP.' );
}

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'data'   => array(
				'run_id' => 'run_wp_ai_connector_1',
				'status' => 'succeeded',
				'result' => array(
					'contract_version'  => 'cloud_connector_result.v1',
					'suggestion_only'   => true,
					'connector_id'      => 'npcink-cloud-addon',
					'operation_contract' => array(
						'contract_version' => 'wordpress_operation.v1',
						'task'             => 'text_generation',
					),
					'output' => array( 'output_text' => 'Suggested title' ),
				),
			),
		)
	),
);

$result = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request(
		'text_generation',
		array(
			'source_text'       => $formatted_source,
			'system_instruction' => 'Return one concise title.',
		),
		array(
			'timeout_seconds' => 120,
			'retention_ttl'   => 999999,
			'retry_max'       => 9,
		)
	),
	'trace-wp-ai-connector',
	'wp-ai-idempotency'
);

$request      = end( $GLOBALS['maca_http_requests'] );
$request_body = json_decode( (string) ( $request['args']['body'] ?? '' ), true );

maca_assert(
	is_array( $result ) && 'run_wp_ai_connector_1' === (string) ( $result['data']['run_id'] ?? '' ),
	'Behavior: WordPress AI connector runtime returns the Cloud response for a supported scene task.'
);

maca_assert(
	is_array( $request_body )
	&& 'site_test' === (string) ( $request_body['site_id'] ?? '' )
	&& 'npcink-cloud/connector-runtime' === (string) ( $request_body['ability_name'] ?? '' )
	&& 'cloud_connector_runtime.v1' === (string) ( $request_body['contract_version'] ?? '' )
	&& 'editor' === (string) ( $request_body['channel'] ?? '' )
	&& 'text' === (string) ( $request_body['execution_kind'] ?? '' )
	&& 'inline' === (string) ( $request_body['execution_pattern'] ?? '' )
	&& 'internal' === (string) ( $request_body['data_classification'] ?? '' )
	&& 'result_only' === (string) ( $request_body['storage_mode'] ?? '' )
	&& 60 === (int) ( $request_body['timeout_seconds'] ?? 0 )
	&& 86400 === (int) ( $request_body['retention_ttl'] ?? 0 )
	&& 1 === (int) ( $request_body['retry_max'] ?? -1 )
	&& ! isset( $request_body['policy'] )
	&& 'https://wordpress.example.test' === (string) ( $request_body['input']['site_url'] ?? '' )
	&& 'wordpress' === (string) ( $request_body['input']['platform_kind'] ?? '' )
	&& 'npcink-cloud-addon' === (string) ( $request_body['input']['connector_id'] ?? '' )
	&& '0.1.3-test' === (string) ( $request_body['input']['connector_version'] ?? '' )
	&& true === (bool) ( $request_body['input']['suggestion_only'] ?? false )
	&& 'wordpress_operation.v1' === (string) ( $request_body['input']['operation_contract']['contract_version'] ?? '' )
	&& 'text_generation' === (string) ( $request_body['input']['operation_contract']['task'] ?? '' )
	&& $formatted_source === (string) ( $request_body['input']['operation_contract']['request']['source_text'] ?? '' )
	&& 'Return one concise title.' === (string) ( $request_body['input']['operation_contract']['request']['system_instruction'] ?? '' )
	&& ! isset( $request_body['input']['operation_contract']['request']['prompt'] )
	&& ! isset( $request_body['input']['operation_contract']['request']['post_title'] )
	&& ! isset( $request_body['input']['operation_contract']['request']['post_excerpt'] ),
	'Behavior: WordPress AI connector runtime projects a scene-bound no-chat no-write Cloud payload and leaves provider fallback policy to Cloud.'
);

$text_body = (string) $request['args']['body'];
$text_headers = $request['args']['headers'];
$text_canonical = implode( "\n", array( 'POST', '/v1/runtime/execute', 'site_test', 'key_test', $text_headers['X-Npcink-Timestamp'], $text_headers['X-Npcink-Nonce'], 'wp-ai-idempotency', $text_headers['traceparent'], hash( 'sha256', $text_body ) ) );
maca_assert( str_contains( $text_body, '文😀' ) && ! str_contains( $text_body, '\\u6587' ) && hash_hmac( 'sha256', $text_canonical, 'secret_test' ) === $text_headers['X-Npcink-Signature'], 'Behavior: long Unicode text signs the exact UTF-8 bytes sent, without Chinese JSON escape inflation.' );

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'data'   => array(
				'status' => 'error',
				'error_code' => 'provider.output_quality_rejected',
				'error_message' => 'provider returned no usable WordPress AI connector text',
				'error_stage' => 'provider_output',
			),
		)
	),
);
$projected_failure = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request( 'text_generation', array( 'source_text' => '<content>固定内容</content>' ) ),
	'trace-wp-ai-failure',
	'wp-ai-failure-idempotency'
);
$projected_failure_data = is_wp_error( $projected_failure ) ? $projected_failure->get_error_data() : array();
maca_assert(
	is_wp_error( $projected_failure)
	&& 'cloud_provider_output_quality_rejected' === $projected_failure->get_error_code()
	&& 'provider.output_quality_rejected' === (string) ( $projected_failure_data['cloud_error_code'] ?? '' )
	&& 'provider_output' === (string) ( $projected_failure_data['cloud_error_data']['error_stage'] ?? '' ),
	'Behavior: WordPress AI connector projects Cloud runtime failures with a stable local code and diagnostic Cloud evidence.'
);

$personal_data_examples = array(
	'Contact the editor at writer@example.com before publishing.',
	'Call the editor at +1 415-555-2671 before publishing.',
	'The example identity number is 11010519491231002X.',
);
foreach ( $personal_data_examples as $index => $personal_data_example ) {
	$GLOBALS['maca_http_response_queue'][] = array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode(
			array(
				'status' => 'ok',
				'data'   => array(
					'run_id' => 'run_wp_ai_connector_pii_' . $index,
					'status' => 'succeeded',
				),
			)
		),
	);
	$personal_data_result = $client->execute_wordpress_ai_connector_runtime(
		maca_wordpress_operation_request(
			'text_generation',
			array( 'source_text' => $personal_data_example )
		),
		'trace-wp-ai-pii-' . $index,
		'wp-ai-pii-' . $index
	);
	$personal_data_request = end( $GLOBALS['maca_http_requests'] );
	$personal_data_body    = json_decode( (string) ( $personal_data_request['args']['body'] ?? '' ), true );

	maca_assert(
		is_array( $personal_data_result )
		&& 'pii' === (string) ( $personal_data_body['data_classification'] ?? '' )
		&& 'no_store' === (string) ( $personal_data_body['storage_mode'] ?? '' )
		&& 0 === (int) ( $personal_data_body['retention_ttl'] ?? -1 ),
		'Behavior: WordPress AI connector runtime selects pii plus no_store for obvious personal data example ' . $index . '.'
	);
}

$legacy_contract = $client->execute_wordpress_ai_connector_runtime(
	array(
		'contract_version' => 'wp_ai_connector_' . 'runtime.v1',
		'task'             => 'text_generation',
		'prompt'           => 'Legacy connector requests are not accepted.',
	)
);
maca_assert(
	is_wp_error( $legacy_contract ) && 'cloud_wp_ai_connector_contract_invalid' === $legacy_contract->get_error_code(),
	'Behavior: WordPress AI connector runtime rejects the removed legacy transport contract.'
);

$reference = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request( 'text_generation', array( 'source_text' => 'Source', 'site_knowledge_reference' => array( 'enabled' => true, 'mode' => 'site_title_style' ) ) )
);
maca_assert( is_wp_error( $reference ) && 'cloud_wp_ai_connector_text_fields_forbidden' === $reference->get_error_code(), 'Native text rejects old style references.' );

$chat_shape = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request(
		'text_generation',
		array(
			'source_text' => '<content>Summarize this article.</content>',
			'messages'    => array(
				array(
					'role'    => 'user',
					'content' => 'Let us chat.',
				),
			),
		)
	)
);
maca_assert(
	is_wp_error( $chat_shape ) && 'cloud_wp_ai_connector_text_fields_forbidden' === $chat_shape->get_error_code(),
	'Behavior: WordPress AI connector runtime rejects generic chat message shapes.'
);

$unknown_task = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request( 'free_chat', array( 'prompt' => 'Talk about anything.' ) )
);
maca_assert(
	is_wp_error( $unknown_task ) && 'cloud_wp_ai_connector_task_not_allowed' === $unknown_task->get_error_code(),
	'Behavior: WordPress AI connector runtime rejects unsupported task surfaces.'
);

$large_source_text = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request( 'text_generation', array( 'source_text' => str_repeat( 'x', 50001 ) ) )
);
maca_assert(
	is_wp_error( $large_source_text ) && 'cloud_wp_ai_connector_source_text_too_large' === $large_source_text->get_error_code(),
	'Behavior: WordPress AI connector runtime rejects oversized source text for rewrite tasks.'
);

$legacy_text_shape = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request(
		'text_generation',
		array(
			'source_text' => '<content>Current article content.</content>',
			'prompt'      => 'Legacy prompt must not survive the reset.',
		)
	)
);
maca_assert(
	is_wp_error( $legacy_text_shape ) && 'cloud_wp_ai_connector_text_fields_forbidden' === $legacy_text_shape->get_error_code(),
	'Behavior: WordPress AI text tasks reject legacy prompt and post-field compatibility shapes.'
);

$alt_text_contents    = "bounded-jpeg-bytes\0for-signing";
$alt_text_artifact_id = 'art_0123456789abcdef0123456789abcdef';
$alt_text_checksum    = 'sha256:' . hash( 'sha256', $alt_text_contents );
$alt_text_artifact    = array(
	'artifact_id'    => $alt_text_artifact_id,
	'media_kind'     => 'image',
	'status'         => 'available',
	'content_type'   => 'image/jpeg',
	'format'         => 'jpeg',
	'width'          => 640,
	'height'         => 480,
	'filesize_bytes' => strlen( $alt_text_contents ),
	'checksum'       => $alt_text_checksum,
	'expires_at'     => gmdate( 'c', time() + 1800 ),
);
$alt_text_upload_response = static function ( array $artifact, array $result_overrides = array() ) {
	$result = array(
		'artifact_type'    => 'media_upload_artifact',
		'contract_version' => 'media_upload_result.v1',
		'artifact'         => $artifact,
	);
	foreach ( $result_overrides as $field => $value ) {
		if ( null === $value ) {
			unset( $result[ $field ] );
			continue;
		}
		$result[ $field ] = $value;
	}

	return array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode(
			array(
				'status' => 'ok',
				'data'   => array(
					'result' => $result,
				),
			)
		),
	);
};

$GLOBALS['maca_http_response_queue'][] = $alt_text_upload_response( $alt_text_artifact );
$alt_text_uploaded_artifact = $client->upload_wordpress_ai_alt_text_source(
	array(
		'contents'  => $alt_text_contents,
		'filename'  => 'blue-mug.jpg',
		'mime_type' => 'image/jpeg',
	),
	'trace-wp-ai-alt-text-upload',
	'wp-ai-alt-text-upload-idempotency'
);
$alt_text_upload_request = end( $GLOBALS['maca_http_requests'] );
$alt_text_upload_headers = is_array( $alt_text_upload_request['args']['headers'] ?? null ) ? $alt_text_upload_request['args']['headers'] : array();
$alt_text_upload_body    = (string) ( $alt_text_upload_request['args']['body'] ?? '' );
$alt_text_content_type   = (string) ( $alt_text_upload_headers['Content-Type'] ?? '' );
$alt_text_boundary       = str_starts_with( $alt_text_content_type, 'multipart/form-data; boundary=' )
	? substr( $alt_text_content_type, strlen( 'multipart/form-data; boundary=' ) )
	: '';
$alt_text_request_part = array();
preg_match(
	'/Content-Disposition: form-data; name="request"\r\nContent-Type: application\/json\r\n\r\n(\{[^\r]+\})\r\n--/',
	$alt_text_upload_body,
	$alt_text_request_part
);
$alt_text_upload_json = json_decode( (string) ( $alt_text_request_part[1] ?? '' ), true );
$alt_text_upload_canonical = implode(
	"\n",
	array(
		'POST',
		'/v1/runtime/media/uploads',
		'site_test',
		'key_test',
		(string) ( $alt_text_upload_headers['X-Npcink-Timestamp'] ?? '' ),
		(string) ( $alt_text_upload_headers['X-Npcink-Nonce'] ?? '' ),
		'wp-ai-alt-text-upload-idempotency',
		(string) ( $alt_text_upload_headers['traceparent'] ?? '' ),
		hash( 'sha256', $alt_text_upload_body ),
	)
);

maca_assert(
	is_array( $alt_text_uploaded_artifact )
	&& array_keys( $alt_text_artifact ) === array_keys( $alt_text_uploaded_artifact )
	&& $alt_text_artifact === $alt_text_uploaded_artifact,
	'Behavior: WordPress AI alt-text upload returns only the validated bounded artifact descriptor.'
);

maca_assert(
	'https://cloud.example.test/v1/runtime/media/uploads' === (string) ( $alt_text_upload_request['url'] ?? '' )
	&& 'POST' === (string) ( $alt_text_upload_request['args']['method'] ?? '' )
	&& '' !== $alt_text_boundary
	&& 1 === substr_count( $alt_text_upload_body, 'name="request"' )
	&& 1 === substr_count( $alt_text_upload_body, 'name="file"' )
	&& false === strpos( $alt_text_upload_body, 'name="source_file"' )
	&& false === strpos( $alt_text_upload_body, 'name="watermark_file"' )
	&& false !== strpos( $alt_text_upload_body, 'name="file"; filename="blue-mug.jpg"' )
	&& false !== strpos( $alt_text_upload_body, "Content-Type: image/jpeg\r\n\r\n" . $alt_text_contents . "\r\n--" . $alt_text_boundary . '--' )
	&& is_array( $alt_text_upload_json )
	&& array( 'request_contract_version', 'media_kind', 'ttl_minutes' ) === array_keys( $alt_text_upload_json )
	&& 'media_upload_request.v1' === (string) $alt_text_upload_json['request_contract_version']
	&& 'image' === (string) $alt_text_upload_json['media_kind']
	&& 30 === $alt_text_upload_json['ttl_minutes'],
	'Behavior: WordPress AI alt-text upload sends exact request and file multipart parts with the fixed short-TTL contract.'
);

maca_assert(
	hash_equals(
		hash_hmac( 'sha256', $alt_text_upload_canonical, 'secret_test' ),
		(string) ( $alt_text_upload_headers['X-Npcink-Signature'] ?? '' )
	),
	'Behavior: WordPress AI alt-text upload signature covers the exact multipart body sent over HTTP.'
);

foreach ( array( 'image/png' => 'png', 'image/webp' => 'webp' ) as $mapped_mime_type => $mapped_format ) {
	$mapped_contents = 'bounded-' . $mapped_format . '-bytes';
	$mapped_artifact = array_merge(
		$alt_text_artifact,
		array(
			'content_type'   => $mapped_mime_type,
			'format'         => $mapped_format,
			'filesize_bytes' => strlen( $mapped_contents ),
			'checksum'       => 'sha256:' . hash( 'sha256', $mapped_contents ),
		)
	);
	$GLOBALS['maca_http_response_queue'][] = $alt_text_upload_response( $mapped_artifact );
	$mapped_upload_result = $client->upload_wordpress_ai_alt_text_source(
		array(
			'contents'  => $mapped_contents,
			'filename'  => 'source.' . $mapped_format,
			'mime_type' => $mapped_mime_type,
		)
	);
	maca_assert(
		is_array( $mapped_upload_result )
		&& $mapped_mime_type === (string) $mapped_upload_result['content_type']
		&& $mapped_format === (string) $mapped_upload_result['format'],
		'Behavior: WordPress AI alt-text upload preserves the strict ' . $mapped_format . ' MIME-to-format mapping.'
	);
}

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode( array( 'status' => 'ok', 'data' => array( 'result' => array() ) ) ),
);
$missing_upload_artifact = $client->upload_wordpress_ai_alt_text_source(
	array(
		'contents'  => $alt_text_contents,
		'filename'  => 'blue-mug.jpg',
		'mime_type' => 'image/jpeg',
	)
);
maca_assert(
	is_wp_error( $missing_upload_artifact )
	&& 'cloud_wp_ai_alt_text_upload_artifact_invalid' === $missing_upload_artifact->get_error_code()
	&& false === strpos( $missing_upload_artifact->get_error_message(), $alt_text_contents ),
	'Behavior: WordPress AI alt-text upload rejects a missing data.result.artifact without exposing source bytes.'
);

$invalid_upload_result_markers = array(
	'missing artifact type'      => array( 'artifact_type' => null ),
	'incorrect artifact type'    => array( 'artifact_type' => 'generic_artifact' ),
	'missing contract version'   => array( 'contract_version' => null ),
	'incorrect contract version' => array( 'contract_version' => 'media_upload_result.v2' ),
);
foreach ( $invalid_upload_result_markers as $case => $result_overrides ) {
	$GLOBALS['maca_http_response_queue'][] = $alt_text_upload_response( $alt_text_artifact, $result_overrides );
	$invalid_marker_result = $client->upload_wordpress_ai_alt_text_source(
		array(
			'contents'  => $alt_text_contents,
			'filename'  => 'blue-mug.jpg',
			'mime_type' => 'image/jpeg',
		)
	);
	maca_assert(
		is_wp_error( $invalid_marker_result )
		&& 'cloud_wp_ai_alt_text_upload_artifact_invalid' === $invalid_marker_result->get_error_code()
		&& false === strpos( $invalid_marker_result->get_error_message(), $alt_text_contents ),
		'Behavior: WordPress AI alt-text upload rejects ' . $case . ' without exposing source bytes.'
	);
}

$invalid_alt_text_uploads = array(
	'missing field'       => array( 'contents' => 'x', 'filename' => 'x.jpg' ),
	'unknown field'       => array( 'contents' => 'x', 'filename' => 'x.jpg', 'mime_type' => 'image/jpeg', 'path' => '/tmp/x.jpg' ),
	'empty contents'      => array( 'contents' => '', 'filename' => 'x.jpg', 'mime_type' => 'image/jpeg' ),
	'non-string contents' => array( 'contents' => array(), 'filename' => 'x.jpg', 'mime_type' => 'image/jpeg' ),
	'oversized contents'  => array( 'contents' => str_repeat( 'x', 8388609 ), 'filename' => 'x.jpg', 'mime_type' => 'image/jpeg' ),
	'unsafe filename'     => array( 'contents' => 'x', 'filename' => '///', 'mime_type' => 'image/jpeg' ),
	'filename type'       => array( 'contents' => 'x', 'filename' => 123, 'mime_type' => 'image/jpeg' ),
	'filename limit'      => array( 'contents' => 'x', 'filename' => str_repeat( 'x', 157 ) . '.jpg', 'mime_type' => 'image/jpeg' ),
	'mime type'           => array( 'contents' => 'x', 'filename' => 'x.gif', 'mime_type' => 'image/gif' ),
);
$http_count_before_invalid_uploads = count( $GLOBALS['maca_http_requests'] );
foreach ( $invalid_alt_text_uploads as $case => $invalid_upload ) {
	$invalid_upload_result = $client->upload_wordpress_ai_alt_text_source( $invalid_upload );
	maca_assert(
		is_wp_error( $invalid_upload_result ),
		'Behavior: WordPress AI alt-text upload rejects ' . $case . ' without exposing source bytes.'
	);
}
maca_assert(
	$http_count_before_invalid_uploads === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: invalid WordPress AI alt-text uploads never reach outbound HTTP.'
);

$mismatched_alt_text_artifacts = array(
	'artifact id'  => array( 'artifact_id' => 'artifact_bad' ),
	'media kind'   => array( 'media_kind' => 'audio' ),
	'status'       => array( 'status' => 'pending' ),
	'content type' => array( 'content_type' => 'image/png' ),
	'format'       => array( 'format' => 'png' ),
	'width'        => array( 'width' => 0 ),
	'height'       => array( 'height' => '480' ),
	'file size'    => array( 'filesize_bytes' => strlen( $alt_text_contents ) + 1 ),
	'checksum'     => array( 'checksum' => hash( 'sha256', $alt_text_contents ) ),
	'expiry'       => array( 'expires_at' => gmdate( 'c', time() - 1 ) ),
	'expiry window' => array( 'expires_at' => gmdate( 'c', time() + 30 ) ),
	'expiry shape' => array( 'expires_at' => 'tomorrow' ),
);
foreach ( $mismatched_alt_text_artifacts as $case => $artifact_override ) {
	$GLOBALS['maca_http_response_queue'][] = $alt_text_upload_response( array_merge( $alt_text_artifact, $artifact_override ) );
	$mismatched_upload_result = $client->upload_wordpress_ai_alt_text_source(
		array(
			'contents'  => $alt_text_contents,
			'filename'  => 'blue-mug.jpg',
			'mime_type' => 'image/jpeg',
		)
	);
	maca_assert(
		is_wp_error( $mismatched_upload_result )
		&& 'cloud_wp_ai_alt_text_upload_artifact_invalid' === $mismatched_upload_result->get_error_code()
		&& false === strpos( $mismatched_upload_result->get_error_message(), $alt_text_contents ),
		'Behavior: WordPress AI alt-text upload rejects artifact ' . $case . ' mismatch without exposing source bytes.'
	);
}

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'data'   => array( 'run_id' => 'run_wp_ai_alt_text_1' ),
		)
	),
);
$alt_text_result = $client->execute_wordpress_ai_connector_runtime(
	maca_wordpress_operation_request(
		'alt_text_suggest',
		array(
			'source_artifact_id' => $alt_text_uploaded_artifact['artifact_id'],
			'prompt'              => 'Generate accessible alt text for this media item.',
			'filename'            => 'blue-mug.jpg',
			'title'               => 'Blue mug',
			'existing_alt'        => '',
			'existing_caption'    => '',
			'locale'              => 'en_US',
			'max_tokens'          => 96,
		),
		array( 'timeout_seconds' => 90 )
	),
	'trace-wp-ai-alt-text',
	'wp-ai-alt-text-idempotency'
);
$alt_text_request      = end( $GLOBALS['maca_http_requests'] );
$alt_text_request_body = json_decode( (string) ( $alt_text_request['args']['body'] ?? '' ), true );
$alt_text_scene_request = $alt_text_request_body['input']['operation_contract']['request'] ?? null;

maca_assert(
	is_array( $alt_text_result )
	&& 'run_wp_ai_alt_text_1' === (string) ( $alt_text_result['data']['run_id'] ?? '' )
	&& is_array( $alt_text_scene_request )
	&& array( 'source_artifact_id', 'prompt', 'filename', 'title', 'existing_alt', 'existing_caption', 'locale', 'max_tokens' ) === array_keys( $alt_text_scene_request )
	&& $alt_text_artifact_id === (string) $alt_text_scene_request['source_artifact_id']
	&& 'internal' === (string) ( $alt_text_request_body['data_classification'] ?? '' )
	&& 'vision' === (string) ( $alt_text_request_body['execution_kind'] ?? '' )
	&& true === (bool) ( $alt_text_request_body['input']['suggestion_only'] ?? false ),
	'Behavior: WordPress AI alt-text execution forwards only the Artifact id and bounded allowed fields as internal suggestion-only vision input.'
);

$invalid_alt_text_scenes = array(
	'unknown field'       => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'unknown' => 'x' ),
	'legacy url'          => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'url' => 'https://example.test/x.jpg' ),
	'image url'           => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'image_url' => 'https://example.test/x.jpg' ),
	'thumbnail url'       => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'thumbnail_url' => 'https://example.test/x.jpg' ),
	'mime type'           => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'mime_type' => 'image/jpeg' ),
	'data'                => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'data' => 'bytes' ),
	'base64'              => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'base64' => 'eA==' ),
	'scene gate'          => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'scene_gate' => true ),
	'artifact type'       => array( 'source_artifact_id' => 123, 'prompt' => 'Alt text.' ),
	'artifact format'     => array( 'source_artifact_id' => 'artifact_bad', 'prompt' => 'Alt text.' ),
	'prompt type'         => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => array() ),
	'empty prompt'        => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => '  ' ),
	'prompt limit'        => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => str_repeat( 'x', 501 ) ),
	'filename type'       => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'filename' => 1 ),
	'filename limit'      => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'filename' => str_repeat( 'x', 161 ) ),
	'title limit'         => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'title' => str_repeat( 'x', 161 ) ),
	'existing alt limit'  => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'existing_alt' => str_repeat( 'x', 241 ) ),
	'caption limit'       => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'existing_caption' => str_repeat( 'x', 241 ) ),
	'locale limit'        => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'locale' => str_repeat( 'x', 33 ) ),
	'max tokens bool'     => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'max_tokens' => true ),
	'max tokens string'   => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'max_tokens' => '32' ),
	'max tokens low'      => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'max_tokens' => 0 ),
	'max tokens high'     => array( 'source_artifact_id' => $alt_text_artifact_id, 'prompt' => 'Alt text.', 'max_tokens' => 97 ),
);
$http_count_before_invalid_scenes = count( $GLOBALS['maca_http_requests'] );
foreach ( $invalid_alt_text_scenes as $case => $invalid_scene ) {
	$invalid_scene_result = $client->execute_wordpress_ai_connector_runtime(
		maca_wordpress_operation_request( 'alt_text_suggest', $invalid_scene )
	);
	maca_assert( is_wp_error( $invalid_scene_result ), 'Behavior: WordPress AI alt-text execution rejects ' . $case . '.' );
}
maca_assert(
	$http_count_before_invalid_scenes === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: invalid WordPress AI alt-text execution requests never reach outbound HTTP.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'run_id' => 'run_wp_ai_image_1',
			'data'   => array(
				'result' => array(
					'artifact_type'          => 'image_generation_artifacts',
					'contract_version'       => 'image_generation_result.v1',
					'suggestion_only'        => true,
					'requires_local_review'  => true,
					'artifacts'              => array(
						array(
							'artifact_id'        => 'art_wp_ai_image_1',
							'artifact_reference' => array( 'artifact_id' => 'art_wp_ai_image_1' ),
							'status'             => 'available',
							'content_type'       => 'image/png',
						),
					),
				),
			),
		)
	),
);

$image_result = $client->execute_wordpress_ai_image_generation_runtime(
	array(
		'contract_version' => 'image_generation_request.v1',
		'task'             => 'image_generation',
		'prompt'           => str_repeat( '中文😀', 1000 ),
		'n'                => 2,
		'aspect_ratio'     => '16:9',
		'resolution'       => 'medium',
		'timeout_seconds'  => 120,
	),
	'trace-wp-ai-image',
	'wp-ai-image-idempotency'
);
$image_request      = end( $GLOBALS['maca_http_requests'] );
$image_request_body = json_decode( (string) ( $image_request['args']['body'] ?? '' ), true );
$image_body = (string) $image_request['args']['body'];
$image_headers = $image_request['args']['headers'];
$image_canonical = implode( "\n", array( 'POST', '/v1/runtime/execute', 'site_test', 'key_test', $image_headers['X-Npcink-Timestamp'], $image_headers['X-Npcink-Nonce'], 'wp-ai-image-idempotency', $image_headers['traceparent'], hash( 'sha256', $image_body ) ) );
maca_assert( str_contains( $image_body, '中文😀' ) && hash_hmac( 'sha256', $image_canonical, 'secret_test' ) === $image_headers['X-Npcink-Signature'], 'Image transport preserves and signs exact UTF-8 bytes for a long localized prompt.' );


maca_assert(
	is_array( $image_result ) && 'run_wp_ai_image_1' === (string) ( $image_result['run_id'] ?? '' ),
	'Behavior: WordPress AI image generation runtime returns the Cloud response for a supported image scene task.'
);

maca_assert(
	is_array( $image_request_body )
	&& 'npcink-cloud/generate-image' === (string) ( $image_request_body['ability_name'] ?? '' )
	&& 'image_generation_request.v1' === (string) ( $image_request_body['contract_version'] ?? '' )
	&& 'wordpress_ai_connector' === (string) ( $image_request_body['channel'] ?? '' )
	&& 'image_generation' === (string) ( $image_request_body['execution_kind'] ?? '' )
	&& 'inline' === (string) ( $image_request_body['execution_pattern'] ?? '' )
	&& 'result_only' === (string) ( $image_request_body['storage_mode'] ?? '' )
	&& 90 === (int) ( $image_request_body['timeout_seconds'] ?? 0 )
	&& 90 === (int) ( $image_request['args']['timeout'] ?? 0 )
	&& false === (bool) ( $image_request_body['policy']['allow_fallback'] ?? true )
	&& 'wordpress_ai_connector' === (string) ( $image_request_body['input']['source_surface'] ?? '' )
	&& 'npcink-cloud' === (string) ( $image_request_body['input']['connector_id'] ?? '' )
	&& 'image_generation' === (string) ( $image_request_body['input']['task'] ?? '' )
	&& ! isset( $image_request_body['input']['response_format'] )
	&& '16:9' === (string) ( $image_request_body['input']['aspect_ratio'] ?? '' )
	&& 2 === (int) ( $image_request_body['input']['n'] ?? 0 ),
	'Behavior: WordPress AI image generation runtime projects a bounded Cloud image-generation payload.'
);

$image_provider_media_field = $client->execute_wordpress_ai_image_generation_runtime(
	array(
		'contract_version' => 'image_generation_request.v1',
		'task'             => 'image_generation',
		'prompt'           => 'A clean product image.',
		'response_format'  => 'url',
	)
);
maca_assert(
	is_wp_error( $image_provider_media_field )
	&& 'cloud_wp_ai_image_generation_provider_media_field_forbidden' === $image_provider_media_field->get_error_code(),
	'Behavior: WordPress AI image generation rejects caller-selected provider media response formats.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'run_id' => 'run_toolbox_image_1',
			'data'   => array(
				'result' => array(
					'artifact_type'          => 'image_generation_artifacts',
					'contract_version'       => 'image_generation_result.v1',
					'suggestion_only'        => true,
					'requires_local_review'  => true,
					'artifacts'              => array(
						array(
							'artifact_id'        => 'art_toolbox_image_1',
							'artifact_reference' => array( 'artifact_id' => 'art_toolbox_image_1' ),
							'status'             => 'available',
							'content_type'       => 'image/png',
						),
					),
				),
			),
		)
	),
);

$toolbox_image_result = $client->execute_toolbox_image_generation_runtime(
	array(
		'contract_version' => 'image_generation_request.v1',
		'task'             => 'image_generation',
		'prompt'           => 'A cinematic featured image for a WordPress article.',
		'n'                => 3,
		'aspect_ratio'     => '16:9',
		'resolution'       => 'high',
		'source_surface'   => 'toolbox_featured_image',
		'review'           => array(
			'source_prompt_reviewed_by_operator'   => true,
			'source_prompt_locale'                 => 'zh_CN',
			'prompt_translation_mode'              => 'required',
			'provider_prompt_reviewed_by_operator' => false,
		),
		'timeout_seconds'  => 120,
	),
	'trace-toolbox-image',
	'toolbox-image-idempotency'
);
$toolbox_image_request      = end( $GLOBALS['maca_http_requests'] );
$toolbox_image_request_body = json_decode( (string) ( $toolbox_image_request['args']['body'] ?? '' ), true );

maca_assert(
	is_array( $toolbox_image_result ) && 'run_toolbox_image_1' === (string) ( $toolbox_image_result['run_id'] ?? '' ),
	'Behavior: Toolbox image generation runtime returns the Cloud response for a supported candidate request.'
);

maca_assert(
	is_array( $toolbox_image_request_body )
	&& 'npcink-cloud/generate-image' === (string) ( $toolbox_image_request_body['ability_name'] ?? '' )
	&& 'image_generation_request.v1' === (string) ( $toolbox_image_request_body['contract_version'] ?? '' )
	&& 'toolbox_image_generation' === (string) ( $toolbox_image_request_body['channel'] ?? '' )
	&& 'image_generation' === (string) ( $toolbox_image_request_body['execution_kind'] ?? '' )
	&& 'wp-ai.image-generation' === (string) ( $toolbox_image_request_body['profile_id'] ?? '' )
	&& 'inline' === (string) ( $toolbox_image_request_body['execution_pattern'] ?? '' )
	&& 'result_only' === (string) ( $toolbox_image_request_body['storage_mode'] ?? '' )
	&& 90 === (int) ( $toolbox_image_request_body['timeout_seconds'] ?? 0 )
	&& false === (bool) ( $toolbox_image_request_body['policy']['allow_fallback'] ?? true )
	&& 'toolbox_featured_image' === (string) ( $toolbox_image_request_body['input']['source_surface'] ?? '' )
	&& 'npcink-cloud-addon' === (string) ( $toolbox_image_request_body['input']['connector_id'] ?? '' )
	&& 'image_generation' === (string) ( $toolbox_image_request_body['input']['task'] ?? '' )
	&& ! isset( $toolbox_image_request_body['input']['response_format'] )
	&& '16:9' === (string) ( $toolbox_image_request_body['input']['aspect_ratio'] ?? '' )
	&& true === (bool) ( $toolbox_image_request_body['input']['review']['source_prompt_reviewed_by_operator'] ?? false )
	&& 'zh_cn' === (string) ( $toolbox_image_request_body['input']['review']['source_prompt_locale'] ?? '' )
	&& 'required' === (string) ( $toolbox_image_request_body['input']['review']['prompt_translation_mode'] ?? '' )
	&& false === (bool) ( $toolbox_image_request_body['input']['review']['provider_prompt_reviewed_by_operator'] ?? true )
	&& 3 === (int) ( $toolbox_image_request_body['input']['n'] ?? 0 ),
	'Behavior: Toolbox image generation runtime projects a transport-only Cloud image-generation payload.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'data'   => array(
				'run_id'       => 'run_toolbox_image_denied',
				'status'       => 'failed',
				'error_code'   => 'provider.access_denied',
				'error_message' => 'image generation provider request failed',
			)
		)
	),
);
$toolbox_image_access_denied = $client->execute_toolbox_image_generation_runtime(
	array(
		'contract_version' => 'image_generation_request.v1',
		'task'             => 'image_generation',
		'prompt'           => 'A reviewed editorial image description.',
	)
);
$toolbox_image_access_denied_data = is_wp_error( $toolbox_image_access_denied )
	? $toolbox_image_access_denied->get_error_data()
	: array();
maca_assert(
	is_wp_error( $toolbox_image_access_denied )
	&& 'cloud_provider_access_denied' === $toolbox_image_access_denied->get_error_code()
	&& 'provider.access_denied' === (string) ( $toolbox_image_access_denied_data['cloud_error_code'] ?? '' )
	&& 502 === (int) ( $toolbox_image_access_denied_data['status'] ?? 0 ),
	'Behavior: Toolbox image generation projects a Cloud HTTP-200 business failure as a structured WP error.'
);

$toolbox_image_provider_media_field = $client->execute_toolbox_image_generation_runtime(
	array(
		'contract_version' => 'image_generation_request.v1',
		'task'             => 'image_generation',
		'prompt'           => 'A clean featured-image candidate.',
		'response_format'  => 'b64_json',
	)
);
maca_assert(
	is_wp_error( $toolbox_image_provider_media_field )
	&& 'cloud_toolbox_image_generation_provider_media_field_forbidden' === $toolbox_image_provider_media_field->get_error_code(),
	'Behavior: Toolbox image generation rejects caller-selected provider media response formats.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'run_id' => 'run_toolbox_audio_1',
			'data'   => array(
				'result' => array(
					'artifact_type'            => 'audio_generation_candidates',
					'contract_version'         => 'audio_generation_result.v1',
					'provider_response_format' => 'url',
					'direct_wordpress_write'   => false,
					'audios'                   => array(
						array(
							'url'    => 'https://cdn.example.test/toolbox-audio.mp3',
							'format' => 'mp3',
						),
					),
				),
			),
		)
	),
);

$toolbox_audio_result = $client->execute_toolbox_audio_generation_runtime(
	array(
		'contract_version'  => 'audio_generation_request.v1',
		'intent'            => 'article_audio_summary',
		'text'              => 'A reviewed spoken summary script for the current WordPress article.',
		'summary_text'      => 'A reviewed spoken summary script for the current WordPress article.',
		'script'            => 'A reviewed spoken summary script for the current WordPress article.',
		'voice_id'          => 'voice_editorial',
		'format'            => 'mp3',
		'source_surface'    => 'toolbox_article_audio_candidates',
		'user_instruction'  => 'Use a calm editorial tone.',
		'audio_preferences' => array( 'tone' => 'calm' ),
		'timeout_seconds'   => 120,
	),
	'trace-toolbox-audio',
	'toolbox-audio-idempotency'
);
$toolbox_audio_request      = end( $GLOBALS['maca_http_requests'] );
$toolbox_audio_request_body = json_decode( (string) ( $toolbox_audio_request['args']['body'] ?? '' ), true );

maca_assert(
	is_array( $toolbox_audio_result ) && 'run_toolbox_audio_1' === (string) ( $toolbox_audio_result['run_id'] ?? '' ),
	'Behavior: Toolbox audio generation runtime returns the Cloud response for a supported candidate request.'
);

maca_assert(
	is_array( $toolbox_audio_request_body )
	&& 'npcink-toolbox/generate-audio' === (string) ( $toolbox_audio_request_body['ability_name'] ?? '' )
	&& 'audio_generation_request.v1' === (string) ( $toolbox_audio_request_body['contract_version'] ?? '' )
	&& 'toolbox_audio_generation' === (string) ( $toolbox_audio_request_body['channel'] ?? '' )
	&& 'audio_generation' === (string) ( $toolbox_audio_request_body['execution_kind'] ?? '' )
	&& 'inline' === (string) ( $toolbox_audio_request_body['execution_pattern'] ?? '' )
	&& 'result_only' === (string) ( $toolbox_audio_request_body['storage_mode'] ?? '' )
	&& 90 === (int) ( $toolbox_audio_request_body['timeout_seconds'] ?? 0 )
	&& false === (bool) ( $toolbox_audio_request_body['policy']['allow_fallback'] ?? true )
	&& 'toolbox_article_audio_candidates' === (string) ( $toolbox_audio_request_body['input']['source_surface'] ?? '' )
	&& 'npcink-cloud-addon' === (string) ( $toolbox_audio_request_body['input']['connector_id'] ?? '' )
	&& 'article_audio_summary' === (string) ( $toolbox_audio_request_body['input']['intent'] ?? '' )
	&& 'mp3' === (string) ( $toolbox_audio_request_body['input']['format'] ?? '' )
	&& 'url' === (string) ( $toolbox_audio_request_body['input']['response_format'] ?? '' )
	&& false === (bool) ( $toolbox_audio_request_body['input']['review']['direct_wordpress_write'] ?? true ),
	'Behavior: Toolbox audio generation runtime projects a transport-only Cloud audio-generation payload.'
);

$audio_chat_shape = $client->execute_toolbox_audio_generation_runtime(
	array(
		'contract_version' => 'audio_generation_request.v1',
		'intent'           => 'article_narration',
		'text'             => 'Narrate this article.',
		'messages'         => array(
			array(
				'role'    => 'user',
				'content' => 'Chat with me.',
			),
		),
	)
);
maca_assert(
	is_wp_error( $audio_chat_shape ) && 'cloud_toolbox_audio_generation_shape_not_allowed' === $audio_chat_shape->get_error_code(),
	'Behavior: Toolbox audio generation runtime rejects generic chat message shapes.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'run_id' => 'run_toolbox_site_ops_1',
			'data'   => array(
				'status' => 'succeeded',
				'result' => array(
					'contract_version'       => 'site_ops_cloud_analysis_result.v1',
					'direct_wordpress_write' => false,
					'priority_queue'         => array(
						array( 'finding_id' => 'finding_media_alt_gap' ),
					),
				),
			),
		)
	),
);

$toolbox_site_ops_result = $client->execute_toolbox_site_ops_cloud_analysis_runtime(
	array(
		'artifact_type'              => 'site_ops_cloud_analysis_request',
		'contract_version'           => 'site_ops_cloud_analysis_request.v1',
		'expected_result_contract'   => 'site_ops_cloud_analysis_result.v1',
		'cloud_role'                => 'runtime_detail',
		'execution_pattern'          => 'whole_run_offload',
		'write_posture'              => 'suggestion_only',
		'direct_wordpress_write'     => false,
		'core_proposal_created'      => false,
		'profile_id'                 => 'site-ops-analysis.managed',
		'timeout_seconds'            => 120,
		'input'                      => array(
			'local_summary'  => array( 'finding_count' => 3 ),
			'local_findings' => array(
				array(
					'id'             => 'finding_media_alt_gap',
					'issue_type'     => 'media',
					'write_boundary' => 'core_handoff_candidate',
				),
			),
		),
		'safety'                     => array(
			'cloud_is_runtime_detail_only' => true,
			'direct_wordpress_write'       => false,
		),
	),
	'trace-toolbox-site-ops',
	'toolbox-site-ops-idempotency'
);
$toolbox_site_ops_request      = end( $GLOBALS['maca_http_requests'] );
$toolbox_site_ops_request_body = json_decode( (string) ( $toolbox_site_ops_request['args']['body'] ?? '' ), true );

maca_assert(
	is_array( $toolbox_site_ops_result ) && 'run_toolbox_site_ops_1' === (string) ( $toolbox_site_ops_result['run_id'] ?? '' ),
	'Behavior: Toolbox Site Ops Cloud analysis runtime returns the Cloud response for a supported detail request.'
);

maca_assert(
	is_array( $toolbox_site_ops_request_body )
	&& 'npcink-toolbox/analyze-site-ops' === (string) ( $toolbox_site_ops_request_body['ability_name'] ?? '' )
	&& 'site_ops_cloud_analysis_request.v1' === (string) ( $toolbox_site_ops_request_body['contract_version'] ?? '' )
	&& 'toolbox_site_ops_cloud_analysis' === (string) ( $toolbox_site_ops_request_body['channel'] ?? '' )
	&& 'site_ops_cloud_analysis' === (string) ( $toolbox_site_ops_request_body['execution_kind'] ?? '' )
	&& 'whole_run_offload' === (string) ( $toolbox_site_ops_request_body['execution_pattern'] ?? '' )
	&& 'result_only' === (string) ( $toolbox_site_ops_request_body['storage_mode'] ?? '' )
	&& 90 === (int) ( $toolbox_site_ops_request_body['timeout_seconds'] ?? 0 )
	&& 0 === (int) ( $toolbox_site_ops_request_body['retry_max'] ?? -1 )
	&& false === (bool) ( $toolbox_site_ops_request_body['policy']['allow_fallback'] ?? true )
	&& 'site_ops_cloud_analysis_request.v1' === (string) ( $toolbox_site_ops_request_body['input']['contract_version'] ?? '' )
	&& 'site_ops_cloud_analysis_result.v1' === (string) ( $toolbox_site_ops_request_body['input']['expected_result_contract'] ?? '' )
	&& 'runtime_detail' === (string) ( $toolbox_site_ops_request_body['input']['cloud_role'] ?? '' )
	&& 'suggestion_only' === (string) ( $toolbox_site_ops_request_body['input']['write_posture'] ?? '' )
	&& false === (bool) ( $toolbox_site_ops_request_body['input']['direct_wordpress_write'] ?? true )
	&& false === (bool) ( $toolbox_site_ops_request_body['input']['core_proposal_created'] ?? true ),
	'Behavior: Toolbox Site Ops Cloud analysis runtime projects transport-only runtime detail without local writes.'
);

$site_ops_chat_shape = $client->execute_toolbox_site_ops_cloud_analysis_runtime(
	array(
		'contract_version'         => 'site_ops_cloud_analysis_request.v1',
		'expected_result_contract' => 'site_ops_cloud_analysis_result.v1',
		'cloud_role'              => 'runtime_detail',
		'execution_pattern'        => 'whole_run_offload',
		'write_posture'            => 'suggestion_only',
		'direct_wordpress_write'   => false,
		'core_proposal_created'    => false,
		'input'                    => array( 'local_summary' => array() ),
		'messages'                 => array(
			array(
				'role'    => 'user',
				'content' => 'Chat with me.',
			),
		),
	)
);
maca_assert(
	is_wp_error( $site_ops_chat_shape ) && 'cloud_toolbox_site_ops_cloud_analysis_shape_not_allowed' === $site_ops_chat_shape->get_error_code(),
	'Behavior: Toolbox Site Ops Cloud analysis runtime rejects generic chat message shapes.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'run_id' => 'run_toolbox_web_search_1',
			'data'   => array(
				'result' => array(
					'artifact_type'          => 'web_search_results',
					'contract_version'       => 'web_search_result.v1',
					'direct_wordpress_write' => false,
					'results'                => array(
						array(
							'title'   => 'Example result',
							'url'     => 'https://example.test/research',
							'snippet' => 'A bounded search result.',
						),
					),
				),
			),
		)
	),
);

$toolbox_web_search_result = $client->execute_toolbox_web_search_runtime(
	array(
		'contract_version' => 'web_search.v1',
		'query'            => 'WordPress editorial workflow research',
		'allow_fallback'   => true,
		'intent'           => 'writing_context',
		'max_results'      => 4,
		'recency_days'     => 14,
		'timeout_seconds'  => 90,
	),
	'trace-toolbox-web-search',
	'toolbox-web-search-idempotency'
);
$toolbox_web_search_request      = end( $GLOBALS['maca_http_requests'] );
$toolbox_web_search_request_body = json_decode( (string) ( $toolbox_web_search_request['args']['body'] ?? '' ), true );

maca_assert(
	is_array( $toolbox_web_search_result ) && 'run_toolbox_web_search_1' === (string) ( $toolbox_web_search_result['run_id'] ?? '' ),
	'Behavior: Toolbox web search runtime returns the Cloud response for a supported query request.'
);

maca_assert(
	is_array( $toolbox_web_search_request_body )
	&& 'npcink-cloud/web-search' === (string) ( $toolbox_web_search_request_body['ability_name'] ?? '' )
	&& 'web_search.v1' === (string) ( $toolbox_web_search_request_body['contract_version'] ?? '' )
	&& 'toolbox_web_search' === (string) ( $toolbox_web_search_request_body['channel'] ?? '' )
	&& 'web_search' === (string) ( $toolbox_web_search_request_body['execution_kind'] ?? '' )
	&& 'inline' === (string) ( $toolbox_web_search_request_body['execution_pattern'] ?? '' )
	&& 'result_only' === (string) ( $toolbox_web_search_request_body['storage_mode'] ?? '' )
	&& 60 === (int) ( $toolbox_web_search_request_body['timeout_seconds'] ?? 0 )
	&& false === ( $toolbox_web_search_request_body['policy']['allow_fallback'] ?? null )
	&& false === ( $toolbox_web_search_request_body['input']['allow_fallback'] ?? null )
	&& 0 === $toolbox_web_search_request_body['retry_max']
	&& 'web_search.v1' === (string) ( $toolbox_web_search_request_body['input']['contract_version'] ?? '' )
	&& 'writing_context' === (string) ( $toolbox_web_search_request_body['input']['intent'] ?? '' )
	&& 4 === (int) ( $toolbox_web_search_request_body['input']['max_results'] ?? 0 )
	&& 'suggestion_only' === (string) ( $toolbox_web_search_request_body['input']['write_posture'] ?? '' )
	&& false === (bool) ( $toolbox_web_search_request_body['input']['direct_wordpress_write'] ?? true ),
	'Behavior: Toolbox web search runtime projects transport-only search evidence without WordPress writes.'
);

$source_url = 'https://developer.wordpress.org/news/2026/04/whats-new-for-developers-april-2026/';
$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'run_id' => 'run_toolbox_source_extraction_1',
			'data'   => array(
				'result' => array(
					'artifact_type'          => 'source_extraction_preview',
					'contract_version'       => 'source_extraction_preview.v1',
					'requested_url'          => $source_url,
					'resolved_url'           => $source_url,
					'url_match'              => 'matched',
					'direct_wordpress_write' => false,
				),
			),
		)
	),
);

$toolbox_source_extraction_result = $client->execute_toolbox_web_search_runtime(
	array(
		'contract_version' => 'web_search.v1',
		'query'            => $source_url,
		'source_url'       => $source_url,
		'intent'           => 'source_extraction_preview',
		'max_results'      => 1,
		'recency_days'     => 0,
	),
	'trace-toolbox-source-extraction',
	'toolbox-source-extraction-idempotency'
);
$toolbox_source_extraction_request      = end( $GLOBALS['maca_http_requests'] );
$toolbox_source_extraction_request_body = json_decode( (string) ( $toolbox_source_extraction_request['args']['body'] ?? '' ), true );

maca_assert(
	is_array( $toolbox_source_extraction_result )
	&& 'run_toolbox_source_extraction_1' === (string) ( $toolbox_source_extraction_result['run_id'] ?? '' )
	&& 'source_extraction_preview' === (string) ( $toolbox_source_extraction_request_body['input']['intent'] ?? '' )
	&& $source_url === (string) ( $toolbox_source_extraction_request_body['input']['query'] ?? '' )
	&& $source_url === (string) ( $toolbox_source_extraction_request_body['input']['source_url'] ?? '' )
	&& 1 === (int) ( $toolbox_source_extraction_request_body['input']['max_results'] ?? 0 )
	&& 0 === (int) ( $toolbox_source_extraction_request_body['input']['recency_days'] ?? -1 )
	&& false === (bool) ( $toolbox_source_extraction_request_body['input']['direct_wordpress_write'] ?? true ),
	'Behavior: Toolbox exact source extraction intent and source URL survive Addon normalization without WordPress writes.'
);

$search_request_count = count( $GLOBALS['maca_http_requests'] );
foreach ( array( 'zhihu_global_search', 'zhida_simple', 'zhida_deep', 'zhida_deepsearch' ) as $retired_source ) {
	foreach ( array( 'intent', 'source_type', 'managed_source' ) as $field ) {
		$rejected = $client->execute_toolbox_web_search_runtime( array( 'query' => 'test', $field => $retired_source ) );
		maca_assert( is_wp_error( $rejected ) && 'cloud_toolbox_web_search_source_invalid' === $rejected->get_error_code(), 'Reject retired selector: ' . $field . '/' . $retired_source );
	}
}
maca_assert( $search_request_count === count( $GLOBALS['maca_http_requests'] ), 'Invalid search selectors never dispatch.' );

$web_search_chat_shape = $client->execute_toolbox_web_search_runtime(
	array(
		'contract_version' => 'web_search.v1',
		'query'            => 'Research this.',
		'messages'         => array(
			array(
				'role'    => 'user',
				'content' => 'Chat with me.',
			),
		),
	)
);
maca_assert(
	is_wp_error( $web_search_chat_shape ) && 'cloud_toolbox_web_search_shape_not_allowed' === $web_search_chat_shape->get_error_code(),
	'Behavior: Toolbox web search runtime rejects generic chat message shapes.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'run_id' => 'run_toolbox_image_source_1',
			'data'   => array(
				'result' => array(
					'artifact_type'          => 'image_source_candidates',
					'contract_version'       => 'image_source_candidates.v1',
					'direct_wordpress_write' => false,
					'images'                 => array(
						array(
							'id'  => 'image-source-1',
							'url' => 'https://images.example.test/photo.jpg',
						),
					),
				),
			),
		)
	),
);

$toolbox_image_source_result = $client->execute_toolbox_image_source_runtime(
	array(
		'contract_version'    => 'image_source_cloud_request.v1',
		'query'               => 'Editorial office desk',
		'provider'            => 'unsplash',
		'allow_fallback'      => true,
		'per_page'            => 12,
		'latency_mode'        => 'fast_first',
		'candidate_contract'  => 'image_candidate.v1',
		'timeout_seconds'     => 90,
		'data_classification' => 'public_reference_media',
	),
	'trace-toolbox-image-source',
	'toolbox-image-source-idempotency'
);
$toolbox_image_source_request      = end( $GLOBALS['maca_http_requests'] );
$toolbox_image_source_request_body = json_decode( (string) ( $toolbox_image_source_request['args']['body'] ?? '' ), true );

maca_assert(
	is_array( $toolbox_image_source_result ) && 'run_toolbox_image_source_1' === (string) ( $toolbox_image_source_result['run_id'] ?? '' ),
	'Behavior: Toolbox image-source runtime returns the Cloud response for a supported candidate request.'
);

maca_assert(
	is_array( $toolbox_image_source_request_body )
	&& 'npcink-toolbox/search-image-source' === (string) ( $toolbox_image_source_request_body['ability_name'] ?? '' )
	&& 'image_source_cloud_request.v1' === (string) ( $toolbox_image_source_request_body['contract_version'] ?? '' )
	&& 'toolbox_image_source' === (string) ( $toolbox_image_source_request_body['channel'] ?? '' )
	&& 'image_source' === (string) ( $toolbox_image_source_request_body['execution_kind'] ?? '' )
	&& 'inline' === (string) ( $toolbox_image_source_request_body['execution_pattern'] ?? '' )
	&& 'result_only' === (string) ( $toolbox_image_source_request_body['storage_mode'] ?? '' )
	&& 60 === (int) ( $toolbox_image_source_request_body['timeout_seconds'] ?? 0 )
	&& false === ( $toolbox_image_source_request_body['policy']['allow_fallback'] ?? null )
	&& false === ( $toolbox_image_source_request_body['input']['allow_fallback'] ?? null )
	&& 0 === ( $toolbox_image_source_request_body['retry_max'] ?? null )
	&& 'image_source_cloud_request.v1' === (string) ( $toolbox_image_source_request_body['input']['contract_version'] ?? '' )
	&& 'unsplash' === (string) ( $toolbox_image_source_request_body['input']['provider'] ?? '' )
	&& 'cloud' === (string) ( $toolbox_image_source_request_body['input']['provider_origin'] ?? '' )
	&& 'fast_first' === (string) ( $toolbox_image_source_request_body['input']['latency_mode'] ?? '' )
	&& 'image_candidate.v1' === (string) ( $toolbox_image_source_request_body['input']['candidate_contract'] ?? '' )
	&& 'suggestion_only' === (string) ( $toolbox_image_source_request_body['input']['write_posture'] ?? '' )
	&& false === (bool) ( $toolbox_image_source_request_body['input']['direct_wordpress_write'] ?? true ),
	'Behavior: Toolbox image-source runtime disables fallback and retries even when requested, without media writes.'
);

$image_source_chat_shape = $client->execute_toolbox_image_source_runtime(
	array(
		'contract_version' => 'image_source_cloud_request.v1',
		'query'            => 'Find source images.',
		'messages'         => array(
			array(
				'role'    => 'user',
				'content' => 'Chat with me.',
			),
		),
	)
);
maca_assert(
	is_wp_error( $image_source_chat_shape ) && 'cloud_toolbox_image_source_shape_not_allowed' === $image_source_chat_shape->get_error_code(),
	'Behavior: Toolbox image-source runtime rejects generic chat message shapes.'
);

$pause_http_count = count( $GLOBALS['maca_http_requests'] );
foreach ( array( false, true ) as $with_contract ) {
    $pause_request = maca_wordpress_operation_request( 'meta_description', array( 'source_text' => 'Source content' ) );
    if ( $with_contract ) {
        $pause_request['operation_contract']['request']['task_contract'] = array( 'task' => 'meta_description' );
    }
    $pause_result = $client->execute_wordpress_ai_connector_runtime( $pause_request );
    maca_assert( is_wp_error( $pause_result ) && 'cloud_feature_paused' === $pause_result->get_error_code(), 'Paused metadata task is refused before transport, with or without a local contract.' );
}
$pause_result = $client->execute_runtime( array( 'input' => array( 'operation_contract' => array( 'task' => 'meta_description' ) ) ) );
maca_assert( is_wp_error( $pause_result ) && 'cloud_feature_paused' === $pause_result->get_error_code() && $pause_http_count === count( $GLOBALS['maca_http_requests'] ), 'Legacy runtime callers cannot bypass the pause or send HTTP.' );

foreach ( array( 'seo', 'aeo', 'geo', ' SEO ' ) as $pause_review_type ) {
    $pause_result = $client->execute_wordpress_ai_connector_runtime( maca_wordpress_operation_request( 'editorial_notes', array( 'prompt' => 'Review one paragraph', 'review_types' => array( $pause_review_type ) ) ) );
    maca_assert( is_wp_error( $pause_result ) && 'cloud_feature_paused' === $pause_result->get_error_code() && $pause_http_count === count( $GLOBALS['maca_http_requests'] ), 'Specialist-only editorial review is rejected without HTTP: ' . $pause_review_type );
}

foreach ( array( array( 'readability', 'seo' ), array( 'SEO' ), array( 'grammar', ' GEO ' ) ) as $legacy_review_types ) {
    $legacy_result = $client->execute_runtime( array( 'input' => array( 'operation_contract' => array( 'task' => 'editorial_notes', 'request' => array( 'review_types' => $legacy_review_types ) ) ) ) );
    maca_assert( is_wp_error( $legacy_result ) && 'cloud_feature_paused' === $legacy_result->get_error_code() && $pause_http_count === count( $GLOBALS['maca_http_requests'] ), 'Legacy mixed or uppercase specialist review is rejected before HTTP.' );
}
maca_assert( array( 'readability', 'grammar' ) === Npcink_Cloud_Discoverability_Pause::without_specialist_reviews( array( 'readability', ' SEO ', 'aeo', 'grammar', 'GEO' ) ), 'Mixed connector reviews preserve generic types and remove normalized specialist types.' );

$alias_http_count = count( $GLOBALS['maca_http_requests'] );
foreach ( array( false, true ) as $alias_with_contract ) {
    $alias_request = maca_wordpress_operation_request( 'seo_headline', array( 'prompt' => 'One headline' ) );
    if ( $alias_with_contract ) {
        $alias_request['operation_contract']['request']['task_contract'] = array( 'contract_version' => 'ai_task_contract.v1', 'task' => 'seo_headline' );
    }
    $alias_result = $client->execute_wordpress_ai_connector_runtime( $alias_request );
    maca_assert( is_wp_error( $alias_result ) && 'cloud_feature_paused' === $alias_result->get_error_code() && $alias_http_count === count( $GLOBALS['maca_http_requests'] ), 'Registered SEO headline alias cannot bypass the pause with a task projection.' );
}

$retained_pause_policy->setValue( null, $retained_pause_snapshot );

// Chinese and supplementary Unicode must reach the advertised image prompt cap.
foreach ( array( 'normalize_wordpress_ai_image_generation_request', 'normalize_toolbox_image_generation_request' ) as $image_guard ) {
    foreach ( array( '文', '😀' ) as $character ) {
        $prompt = str_repeat( $character, 4000 );
        $accepted = Npcink_Cloud_Runtime_Request_Guards::$image_guard( array( 'prompt' => $prompt ) );
        maca_assert( ! is_wp_error( $accepted ) && $prompt === $accepted['input']['prompt'], 'Image prompt accepts and preserves exactly 4,000 Unicode characters in both surfaces.' );
        $rejected = Npcink_Cloud_Runtime_Request_Guards::$image_guard( array( 'prompt' => $prompt . $character ) );
        maca_assert( is_wp_error( $rejected ) && str_ends_with( $rejected->get_error_code(), 'prompt_too_large' ), 'Image prompt still rejects 4,001 characters at its character guard.' );
    }
    $rejected = Npcink_Cloud_Runtime_Request_Guards::$image_guard( array( 'prompt' => 'one image', 'extra' => str_repeat( 'x', 65536 ) ) );
    maca_assert( is_wp_error( $rejected ) && str_ends_with( $rejected->get_error_code(), 'request_too_large' ), 'Image envelopes retain a finite auxiliary byte cap.' );
}
$bound_method = new ReflectionMethod( Npcink_Cloud_Runtime_Request_Guards::class, 'bounded_text' );
$bound_method->setAccessible( true );
foreach ( array( '文', '😀' ) as $character ) {
    $source = str_repeat( $character, 800 );
    maca_assert( $source === $bound_method->invoke( null, $source, 1200 ), 'Text below its character cap is not recut by its UTF-8 byte count.' );
    $cut = $bound_method->invoke( null, str_repeat( $character, 1201 ), 1200 );
    maca_assert( 1200 === preg_match_all( '/./us', $cut ) && 1 === preg_match( '//u', $cut ), 'Text over its cap is cut on Unicode boundaries with or without mbstring.' );
}

foreach ( array( '文', '😀' ) as $character ) {
    $request = maca_wordpress_operation_request( 'editorial_notes', array( 'prompt' => str_repeat( $character, 12000 ) ) );
    $accepted = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request( $request, 'site_test', 'https://wordpress.example.test', '0.1.3-test' );
    maca_assert( ! is_wp_error( $accepted ) && $request['operation_contract']['request']['prompt'] === $accepted['input']['operation_contract']['request']['prompt'], 'Other text tasks can reach their 12,000-character prompt cap with Chinese or emoji.' );
    $request['operation_contract']['request']['prompt'] .= $character;
    $rejected = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request( $request, 'site_test', 'https://wordpress.example.test', '0.1.3-test' );
    maca_assert( is_wp_error( $rejected ) && 'cloud_wp_ai_connector_prompt_too_large' === $rejected->get_error_code(), 'Other text tasks retain their character cap after the envelope correction.' );
}

// The native resolver includes site/user provenance even on otherwise public results.
foreach ( array(
	'ai/get-site-info' => array( 'timezone' => 'Asia/Shanghai', 'wp_version' => '7.2', 'php_version' => '8.5.13' ),
	'npcink-workspace/check-post' => array( 'excerpt' => array( 'present' => false ) ),
	'npcink-workspace/list-terms' => array( 'items' => array( array( 'name' => 'News', 'count' => 0 ) ) ),
	'npcink-workspace/list-posts' => array( 'items' => array( array( 'reference' => 'post_123456789', 'title' => 'Public', 'published' => '2026-01-01', 'modified' => '2026-01-02' ) ) ),
) as $ability => $expected ) {
	$dirty = $expected + array( 'home_url' => 'PRIVATE', 'body' => 'PRIVATE', 'user' => 'PRIVATE' );
	if ( isset( $dirty['items'] ) ) {
		$dirty['items'][0]['author'] = 'PRIVATE';
	}
	$wrapper = array( 'wp_tool_result' => array( 'ability' => $ability, 'status' => 'success', 'provenance' => array( 'requested_by' => 'PRIVATE' ), 'data' => $dirty ) );
	$clean = Npcink_Cloud_Workspace_Batch::project( $ability, $wrapper );
	maca_assert( $expected === $clean['wp_tool_result']['data'] && false === strpos( json_encode( $clean ), 'PRIVATE' ), 'Only projected response fields leave WordPress.' );
	$wrapper['wp_tool_result']['status'] = 'error';
	maca_assert( null === Npcink_Cloud_Workspace_Batch::project( $ability, $wrapper ), 'Never forward raw tool errors.' );
}
foreach ( array( 'ai/search-content', 'ai/read-content-bodies', 'ai/find-admin-screens' ) as $blocked ) {
	maca_assert( ! in_array( $blocked, Npcink_Cloud_Workspace_Batch::TOOLS, true ), 'No unprojected native reads.' );
}
foreach ( array( null, 'bad', 42, new stdClass() ) as $malformed ) {
	maca_assert( ! $batch_valid( array( $first_call, $malformed ) ), 'Malformed call cannot pass batch validation.' );
	$ability = 'npcink-workspace/list-posts';
	$invalid_row = array( 'ability' => $ability, 'status' => 'success', 'data' => array( 'items' => array( $malformed ) ) );
	foreach ( array( $malformed, array( 'wp_tool_result' => $malformed ), array( 'wp_tool_result' => $invalid_row ) ) as $bad_result ) {
		maca_assert( null === Npcink_Cloud_Workspace_Batch::project( $ability, $bad_result ), 'Malformed Workspace history fails closed.' );
	}
}

$native_search = 'ai/search-content';
$native_body = 'ai/read-content-bodies';
$schema = array( 'properties' => array(
	'status' => array(), 'per_page' => array( 'maximum' => 20 ),
	'post_type' => array( 'items' => array( 'enum' => array( 'post', 'page', 'attachment' ) ) ),
) );
$search_call = array( 'name' => 'wpab__ai__search-content', 'arguments' => array(), 'id' => 's1' );
$declared_native = array( $search_call['name'] => $native_search );
maca_assert( null === Npcink_Cloud_Workspace_Public_Reads::declaration( $native_search, $schema ), 'No policy means no native declarations.' );
maca_assert( null === Npcink_Cloud_Workspace_Public_Reads::prepare( array( $search_call ), $declared_native ), 'No native call without policy.' );
$policy = new class {
	public function max_posts( $ability ): int { return 'ai/search-content' === $ability ? 20 : 5; }
	public function allows( $ability, $args ) {
		return 'ai/search-content' === $ability && ! isset( $args['status'] ) && in_array( $args['per_page'], array( 3, 5 ), true ) && array( 'post', 'page' ) === $args['post_type'];
	}
	public function project( $ability, $data ) {
		return $data;
	}
};
$provide_policy = static fn() => $policy;
add_filter( 'npcink_workspace_public_read_policy', $provide_policy );
maca_assert( null === Npcink_Cloud_Workspace_Public_Reads::declaration( $native_search, $schema + array( 'required' => array( 'status' ) ) ), 'Never declare an impossible editor-only requirement.' );
foreach ( array( array_fill( 0, 21, array( 'name' => 'tag', 'count' => 1 ) ), array( array( 'name' => str_repeat( 'x', 2049 ), 'count' => 1 ) ) ) as $oversized ) {
	$terms = 'npcink-workspace/list-terms';
	$payload = array( 'wp_tool_result' => array( 'ability' => $terms, 'status' => 'success', 'data' => array( 'items' => $oversized ) ) );
	maca_assert( null === Npcink_Cloud_Workspace_Batch::project( $terms, $payload ), 'Reject oversized Workspace lists and labels.' );
}
$public_schema = Npcink_Cloud_Workspace_Public_Reads::declaration( $native_search, $schema )[1]['properties'];
maca_assert( ! isset( $public_schema['status'] ) && 20 === $public_schema['per_page']['maximum'] && 5 === $public_schema['per_page']['default'] && array( 'post', 'page' ) === $public_schema['post_type']['items']['enum'], 'Narrow native search schema.' );
$tight_search = $schema;
$tight_search['properties']['per_page']['maximum'] = 3;
$tight_page = Npcink_Cloud_Workspace_Public_Reads::declaration( $native_search, $tight_search )[1]['properties']['per_page'];
maca_assert( 3 === $tight_page['maximum'] && 3 === $tight_page['default'], 'Search never advertises more than upstream permits.' );
$tight_call = Npcink_Cloud_Workspace_Public_Reads::prepare( array( $search_call ), $declared_native, $tight_page['default'] );
maca_assert( 3 === $tight_call[0]['arguments']['per_page'], 'Omitted page size uses the final declaration default.' );
$search_rows = array_fill( 0, 20, array( 'id' => 3, 'title' => 'public', 'link' => 'https://example.test/' ) );
maca_assert( 20 === count( Npcink_Cloud_Workspace_Public_Reads::project( $native_search, array( 'results' => $search_rows ) )['results'] ), 'Transport supports twenty search hits independently of bodies.' );
$body_schema = Npcink_Cloud_Workspace_Public_Reads::declaration( $native_body, array( 'properties' => array( 'raw' => array(), 'ids' => array() ) ) )[1]['properties'];
maca_assert( ! isset( $body_schema['raw'] ) && 5 === $body_schema['ids']['maxItems'], 'Never advertise raw post markup.' );
$smaller = Npcink_Cloud_Workspace_Public_Reads::declaration( $native_body, array( 'properties' => array( 'ids' => array( 'maxItems' => 3 ) ) ) );
maca_assert( 3 === $smaller[1]['properties']['ids']['maxItems'], 'Never expand a tighter upstream schema.' );
$normalized = Npcink_Cloud_Workspace_Public_Reads::prepare( array( $search_call ), $declared_native );
maca_assert( 5 === $normalized[0]['arguments']['per_page'], 'Safe defaults reach Core.' );
$bad_call = $search_call;
$bad_call['arguments']['status'] = array( 'draft' );
maca_assert( null === Npcink_Cloud_Workspace_Public_Reads::prepare( array( $search_call, $bad_call ), $declared_native ), 'A denied search blocks both calls.' );
foreach ( array( 'results' => $native_search, 'posts' => $native_body ) as $key => $ability ) {
	$row = array( 'id' => 3, 'title' => 'Public', 'edit_link' => 'PRIVATE', 'content_raw' => 'PRIVATE' );
	$row += 'results' === $key ? array( 'link' => '/post', 'excerpt' => 'PRIVATE' ) : array( 'content' => 'text', 'truncated' => false );
	$wrapper = array( 'wp_tool_result' => array( 'ability' => $ability, 'status' => 'success', 'provenance' => 'PRIVATE', 'data' => array( $key => array( $row ), 'total' => 'PRIVATE' ) ) );
	if ( $native_body === $ability ) {
		maca_assert( null === Npcink_Cloud_Workspace_Batch::project( $ability, $wrapper, array( 'ids' => array( 4 ) ) ), 'Reject a different public post returned for the same call.' );
		maca_assert( null === Npcink_Cloud_Workspace_Batch::project( $ability, $wrapper ), 'Body result requires its matching request.' );
	}
	$clean = Npcink_Cloud_Workspace_Batch::project( $ability, $wrapper, array( 'ids' => array( 3 ) ) );
	maca_assert( 3 === $clean['wp_tool_result']['data'][ $key ][0]['id'] && false === strpos( json_encode( $clean ), 'PRIVATE' ), 'Native results contain only approved transport fields.' );
}
$posts = array();
foreach ( range( 1, 6 ) as $id ) {
	$posts[] = array( 'id' => $id, 'title' => 'public', 'content' => str_repeat( '好', 4000 ) . '尾', 'truncated' => false );
}
maca_assert( null === Npcink_Cloud_Workspace_Public_Reads::project( $native_body, array( 'posts' => $posts ) ), 'Oversized projection rejected.' );
array_pop( $posts );
$projected_posts = Npcink_Cloud_Workspace_Public_Reads::project( $native_body, array( 'posts' => $posts ) );
maca_assert( $posts === $projected_posts['posts'], 'Five complete long public posts pass projection.' );
$body_request = static function ( $rows ) use ( $native_body, $workspace_scene ) {
	$scene = $workspace_scene;
	$result = array( 'ability' => $native_body, 'status' => 'success', 'data' => array( 'posts' => $rows ) );
	$part = array( 'type' => 'function_response', 'response' => array( 'wp_tool_result' => $result ) );
	$scene['messages'][] = array( 'role' => 'user', 'parts' => array( $part ) );
	return maca_wordpress_operation_request( 'workspace_readonly', $scene );
};
$fits = $body_request( $posts );
maca_assert( $fits === Npcink_Cloud_Workspace_Public_Reads::fit_bodies( $fits ), 'Fitting bodies remain byte-for-byte unchanged.' );
$posts[1]['content'] = str_repeat( '中😀"/', 11000 );
$posts[2]['content'] = str_repeat( 'a', 100000 );
$posts[4]['truncated'] = true;
$large = $body_request( $posts );
$trimmed = Npcink_Cloud_Workspace_Public_Reads::fit_bodies( $large );
$bounded = $trimmed['operation_contract']['request']['messages'][1]['parts'][0]['response']['wp_tool_result']['data']['posts'];
foreach ( array( 1, 2 ) as $index ) {
	maca_assert( $bounded[ $index ]['truncated'] && '' !== $bounded[ $index ]['content'] && 0 === strpos( $posts[ $index ]['content'], $bounded[ $index ]['content'] ), 'Fair UTF-8 prefix for each oversized body.' );
}
maca_assert( $bounded[0] === $posts[0] && $bounded[4] === $posts[4], 'Short text and existing partial markers preserved.' );
$wire = json_encode( $trimmed, JSON_UNESCAPED_UNICODE );
maca_assert( is_string( $wire ) && strlen( $wire ) <= 131072 && strlen( $wire ) > 131050, 'Actual encoded size includes escaped characters and overhead.' );
$history = $large;
$history['operation_contract']['request']['messages'][] = $large['operation_contract']['request']['messages'][1];
$history = Npcink_Cloud_Workspace_Public_Reads::fit_bodies( $history );
maca_assert( strlen( json_encode( $history, JSON_UNESCAPED_UNICODE ) ) <= 131072, 'All body responses share one request budget.' );
foreach ( array( 1, 2 ) as $index ) {
	$row = $history['operation_contract']['request']['messages'][ $index ]['parts'][0]['response']['wp_tool_result']['data']['posts'][1];
	maca_assert( true === $row['truncated'] && '' !== $row['content'], 'Both history and current results retain marked prefixes.' );
}
$large['operation_contract']['request']['messages'][0]['parts'][0]['text'] = str_repeat( 'q', 131073 );
$overflow = Npcink_Cloud_Workspace_Public_Reads::fit_bodies( $large );
$failure = Npcink_Cloud_Runtime_Request_Guards::normalize_wordpress_ai_connector_request( $overflow, 'site_test', 'https://wordpress.example.test', '1.0' );
maca_assert( is_wp_error( $failure ) && 'cloud_wp_ai_connector_request_too_large' === $failure->get_error_code(), 'Never truncate user input or bypass the final guard.' );
unset( $GLOBALS['maca_filters']['npcink_workspace_public_read_policy'] );

foreach ( array( 'UTC' => true, '+05:30' => true, '-03:00' => true, '+14:01' => false, 'private/path' => false, "UTC\n" => false ) as $zone => $valid_zone ) {
	$info = array( 'ability' => 'ai/get-site-info', 'status' => 'success', 'data' => array( 'timezone' => $zone ) );
	maca_assert( $valid_zone === ( null !== Npcink_Cloud_Workspace_Batch::project( 'ai/get-site-info', array( 'wp_tool_result' => $info ) ) ), 'Only canonical zones or bounded offsets.' );
}
$entry = static function ( $user, $text ) {
	return new class( $user, $text ) {
		public function __construct( private bool $user, private ?string $text ) {}
		public function getRole() { return $this; }
		public function isUser() { return $this->user; }
		public function getParts() { return array( $this ); }
		public function getText() { return $this->text; }
	};
};
$mixed = new class {
	public function getRole() { return $this; }
	public function isUser() { return true; }
	public function getParts() { return array( new class { public function getText() { return 'tool result plus note'; } }, new class { public function getText() { return null; } public function getType() { return new class { public function isFunctionResponse() { return true; } }; } } ); }
};
$two_part_question = new class {
	public function getRole() { return $this; }
	public function isUser() { return true; }
	public function getParts() { return array( new class { public function getText() { return 'two '; } }, new class { public function getText() { return 'part question'; } } ); }
};
$previous = $entry( true, 'Search public posts' );
$current = array( $entry( true, 'Which has a thumbnail?' ), $entry( false, null ), $entry( true, null ) );
$history = array_merge( array( $entry( true, 'older' ), $previous, $entry( false, null ), $mixed, $entry( false, 'old answer' ) ), $current );
maca_assert( $current === Npcink_Cloud_Workspace_Batch::turn_window( $history, false ), 'No previous question by default.' );
$chain = array( $previous, $entry( false, null ), $mixed );
maca_assert( $chain === Npcink_Cloud_Workspace_Batch::turn_window( $chain, false ), 'Mixed response preserves its call.' );
$multi = array_merge( $chain, array( $two_part_question ) );
maca_assert( array( $two_part_question ) === Npcink_Cloud_Workspace_Batch::turn_window( $multi, false ), 'Multi-part question starts a fresh turn.' );
maca_assert( $current === Npcink_Cloud_Workspace_Batch::turn_window( array_merge( $multi, $current ), true ), 'Multi-part question is not replayed or replaced by an older question.' );
maca_assert( array_merge( array( $previous ), $current ) === Npcink_Cloud_Workspace_Batch::turn_window( $history, true ), 'Only previous question and intact current calls.' );
$history[1] = $entry( true, str_repeat( 'x', 1025 ) );
maca_assert( $current === Npcink_Cloud_Workspace_Batch::turn_window( $history, true ), 'Do not fall back to an older question.' );
foreach ( array( false, true ) as $allow_previous ) {
	$tail = array( $entry( false, 'old answer' ), $entry( false, null ), $entry( true, null ) );
	maca_assert( array() === Npcink_Cloud_Workspace_Batch::turn_window( $tail, $allow_previous ), 'Reject a truncated history without a user question.' );
}
