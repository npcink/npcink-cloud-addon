<?php
/**
 * Unified, read-only WP-CLI acceptance report for the official WordPress AI
 * Ability surface and the Npcink Cloud provider projection.
 *
 * Run with:
 *   WP_AI_ACCEPTANCE_MAX_CALLS=1 WP_AI_ACCEPTANCE_ABILITIES=ai/excerpt-generation \
 *   composer run acceptance:wp-ai-provider
 *
 * Optional real media/comment/image-generation coverage:
 *   WP_AI_ACCEPTANCE_MAX_CALLS=3 \
 *   WP_AI_ACCEPTANCE_ABILITIES=ai/suggest-reply,ai/alt-text-generation,ai/image-generation \
 *   WP_AI_ACCEPTANCE_COMMENT_ID=123 WP_AI_ACCEPTANCE_ALT_TEXT_ATTACHMENT_ID=456 \
 *   WP_AI_ACCEPTANCE_IMAGE_GENERATION=1 \
 *   composer run acceptance:wp-ai-provider
 *
 * A bounded subset can be run while diagnosing one ability:
 *   WP_AI_ACCEPTANCE_MAX_CALLS=1 WP_AI_ACCEPTANCE_ABILITIES=ai/editorial-updates \
 *   composer run acceptance:wp-ai-provider
 *
 * Comment analysis is skipped by default because the official Ability stores
 * its result in comment metadata. Set WP_AI_ACCEPTANCE_ALLOW_COMMENT_METADATA_WRITE=1
 * only in an isolated fixture when that host-owned write is intentional.
 * Without the other variables, comment-reply and vision cases are reported as skipped;
 * they are never represented as passing coverage.
 *
 * The script uses fixed inputs, never saves or publishes content, and emits a
 * machine-readable wordpress_ai_provider_acceptance.v1 report to stdout.
 *
 * @package NpcinkCloudAddon
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Run this file through WP-CLI eval-file inside a WordPress install.\n" );
	exit( 1 );
}

if ( ! function_exists( 'wp_get_ability' ) || ! class_exists( 'Npcink_Cloud_AI_Task_Contract' ) ) {
	fwrite( STDERR, "The WordPress Abilities API and Npcink Cloud task contract are required.\n" );
	exit( 1 );
}

function npcink_cloud_acceptance_set_user() {
	$user_spec = (string) ( getenv( 'WP_AI_ACCEPTANCE_USER' ) ?: '1' );
	$user      = is_numeric( $user_spec ) ? get_user_by( 'id', absint( $user_spec ) ) : get_user_by( 'login', $user_spec );
	if ( ! $user || empty( $user->ID ) ) {
		fwrite( STDERR, "Acceptance user not found. Set WP_AI_ACCEPTANCE_USER.\n" );
		exit( 1 );
	}
	wp_set_current_user( (int) $user->ID );
}

function npcink_cloud_acceptance_request( $ability, array $input ) {
	$request = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/' . str_replace( '/', '/', $ability ) . '/run' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( wp_json_encode( array( 'input' => $input ) ) );
	return rest_do_request( $request );
}

require_once __DIR__ . '/wordpress-ai-provider-acceptance-functions.php';

function npcink_cloud_acceptance_wordpress_state( $comment_id = 0 ) {
	global $wpdb;
	if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) ) {
		return null;
	}
	$row = $wpdb->get_row( "SELECT COUNT(*) AS posts, MAX(ID) AS max_post_id, MAX(post_modified_gmt) AS max_modified FROM {$wpdb->posts}", ARRAY_A );
	$meta = $wpdb->get_row( "SELECT COUNT(*) AS postmeta, MAX(meta_id) AS max_meta_id FROM {$wpdb->postmeta}", ARRAY_A );
	$comments = $wpdb->get_row( "SELECT COUNT(*) AS comments, MAX(comment_ID) AS max_comment_id, MAX(comment_date_gmt) AS max_comment_date FROM {$wpdb->comments}", ARRAY_A );
	$commentmeta = $wpdb->get_row( "SELECT COUNT(*) AS commentmeta, MAX(meta_id) AS max_commentmeta_id FROM {$wpdb->commentmeta}", ARRAY_A );
	$commentmeta_fingerprint = '';
	if ( 0 < $comment_id ) {
		$commentmeta_rows = $wpdb->get_results( "SELECT meta_key, meta_value FROM {$wpdb->commentmeta} WHERE comment_id = " . absint( $comment_id ) . ' ORDER BY meta_id', ARRAY_A );
		$commentmeta_fingerprint = hash( 'sha256', serialize( is_array( $commentmeta_rows ) ? $commentmeta_rows : array() ) );
	}
	return array(
		'posts' => (int) ( $row['posts'] ?? 0 ),
		'max_post_id' => (int) ( $row['max_post_id'] ?? 0 ),
		'max_modified' => (string) ( $row['max_modified'] ?? '' ),
		'postmeta' => (int) ( $meta['postmeta'] ?? 0 ),
		'max_meta_id' => (int) ( $meta['max_meta_id'] ?? 0 ),
		'comments' => (int) ( $comments['comments'] ?? 0 ),
		'max_comment_id' => (int) ( $comments['max_comment_id'] ?? 0 ),
		'max_comment_date' => (string) ( $comments['max_comment_date'] ?? '' ),
		'commentmeta' => (int) ( $commentmeta['commentmeta'] ?? 0 ),
		'max_commentmeta_id' => (int) ( $commentmeta['max_commentmeta_id'] ?? 0 ),
		'commentmeta_fingerprint' => $commentmeta_fingerprint,
	);
}

npcink_cloud_acceptance_set_user();
$comment_id = absint( getenv( 'WP_AI_ACCEPTANCE_COMMENT_ID' ) ?: 0 );
$wordpress_state_before = npcink_cloud_acceptance_wordpress_state( $comment_id );

$cases = array(
	array( 'scenario_id' => 'excerpt-default', 'ability' => 'ai/excerpt-generation', 'input' => array( 'content' => 'Npcink Cloud sends WordPress AI Ability requests through a signed connector. The Addon preserves the local schema, and Cloud records a suggestion-only run without writing the post.', 'context' => 'Keep it concise and factual.' ) ),
	array( 'scenario_id' => 'meta-description-default', 'ability' => 'ai/meta-description', 'input' => array( 'content' => 'Npcink Cloud sends WordPress AI Ability requests through a signed connector. The Addon preserves the local schema, and Cloud records a suggestion-only run without writing the post.', 'title' => 'WordPress AI connector' ) ),
	array( 'scenario_id' => 'content-translation-en-us', 'ability' => 'ai/content-translation', 'input' => array( 'content' => '这是一个用于验证翻译能力的固定测试段落。', 'target_language' => 'en-us' ) ),
	array( 'scenario_id' => 'content-translation-blocks-en-us', 'ability' => 'ai/content-translation', 'input' => array( 'content' => '<!-- wp:paragraph --><p>这是第一个需要保留结构的段落。</p><!-- /wp:paragraph --><!-- wp:list --><ul><li>第一项</li><li>第二项</li></ul><!-- /wp:list -->', 'target_language' => 'en-us' ) ),
	array( 'scenario_id' => 'summarization-short', 'ability' => 'ai/summarization', 'input' => array( 'content' => 'This fixed article explains how a WordPress Ability reaches a hosted provider through a bounded connector contract.', 'context' => 'Keep the summary factual.', 'length' => 'short' ) ),
	array( 'scenario_id' => 'slug-generation-default', 'ability' => 'ai/slug-generation', 'input' => array( 'title' => 'WordPress AI provider compatibility guide', 'content' => 'A guide to stable provider contracts.', 'number_of_suggestions' => 3 ) ),
	array( 'scenario_id' => 'slug-generation-mixed-language', 'ability' => 'ai/slug-generation', 'input' => array( 'title' => 'TheBiz：双平台微信小程序与百度智能小程序解决方案', 'content' => '企业小程序双平台解决方案与部署说明。', 'number_of_suggestions' => 3 ) ),
	array( 'scenario_id' => 'content-resizing-short', 'ability' => 'ai/content-resizing', 'input' => array( 'content' => 'Npcink Cloud signs WordPress AI Ability requests through the Addon. Cloud records each run as suggestion-only evidence, and WordPress remains the final write owner.', 'action' => 'shorten' ) ),
	array( 'scenario_id' => 'editorial-notes-readability-grammar', 'ability' => 'ai/editorial-notes', 'input' => array( 'block_type' => 'core/paragraph', 'block_content' => 'These sentence are hard to reads. It repeats the same point again and repeats the same point again.', 'review_types' => array( 'readability', 'grammar' ) ) ),
	array( 'scenario_id' => 'editorial-updates-with-notes', 'ability' => 'ai/editorial-updates', 'input' => array( 'block_type' => 'core/paragraph', 'block_content' => 'The Addon sends WordPress AI Ability requests through a signed connector. Cloud records suggestion-only runs, while WordPress remains the final write owner.', 'notes' => array( 'Make the paragraph clearer.' ) ) ),
	array( 'scenario_id' => 'classification-post-tag-existing-only', 'ability' => 'ai/content-classification', 'input' => array( 'content' => 'A practical guide to connecting WordPress AI abilities to a hosted provider.', 'taxonomy' => 'post_tag', 'strategy' => 'existing_only', 'max_suggestions' => 3 ) ),
	array( 'scenario_id' => 'classification-category-existing-only', 'ability' => 'ai/content-classification', 'input' => array( 'content' => 'A practical guide to connecting WordPress AI abilities to a hosted provider.', 'taxonomy' => 'category', 'strategy' => 'existing_only', 'max_suggestions' => 3 ) ),
	array( 'scenario_id' => 'image-prompt-generation-default', 'ability' => 'ai/image-prompt-generation', 'input' => array( 'content' => 'A calm editorial workspace showing a WordPress article moving through a reliable AI provider pipeline.', 'context' => 'Use a clean product illustration style.', 'style' => 'minimal, editorial, accessible contrast' ) ),
	array( 'scenario_id' => 'title-generation-default', 'ability' => 'ai/title-generation', 'input' => array( 'content' => 'A guide explaining how WordPress AI abilities connect to a cloud provider.' ) ),
);
// Explicit existing fixtures only: this acceptance runner never creates or saves posts.
$editor_post_id = absint( getenv( 'WP_AI_ACCEPTANCE_EDITOR_POST_ID' ) ?: 0 );
$revision_id = absint( getenv( 'WP_AI_ACCEPTANCE_REVISION_ID' ) ?: 0 );
$from_revision_id = absint( getenv( 'WP_AI_ACCEPTANCE_FROM_REVISION_ID' ) ?: 0 );
if ( $editor_post_id > 0 ) {
	$cases[] = array( 'scenario_id' => 'block-container-label-fixed', 'ability' => 'ai/block-container-label-generation', 'input' => array( 'post_id' => $editor_post_id, 'content' => '<h2>Connector Approval</h2><p>A site administrator approves the connector before the Addon sends signed requests to Cloud.</p>' ) );
	if ( $revision_id > 0 && $from_revision_id > 0 ) {
		$cases[] = array( 'scenario_id' => 'revision-change-summary-fixed', 'ability' => 'ai/revision-change-summary', 'input' => array( 'post_id' => $editor_post_id, 'revision_id' => $revision_id, 'from_revision_id' => $from_revision_id ) );
	}
}
$allow_comment_metadata_write = '1' === (string) ( getenv( 'WP_AI_ACCEPTANCE_ALLOW_COMMENT_METADATA_WRITE' ) ?: '' );
if ( 0 < $comment_id ) {
	if ( $allow_comment_metadata_write ) {
		$cases[] = array( 'scenario_id' => 'comment-analysis-fixed', 'ability' => 'ai/comment-analysis', 'input' => array( 'comment_id' => $comment_id ) );
	}
	$cases[] = array( 'scenario_id' => 'comment-reply-fixed', 'ability' => 'ai/suggest-reply', 'input' => array( 'comment_id' => $comment_id, 'tone' => 'friendly' ) );
}
$alt_text_attachment_id = absint( getenv( 'WP_AI_ACCEPTANCE_ALT_TEXT_ATTACHMENT_ID' ) ?: 0 );
if ( 0 < $alt_text_attachment_id ) {
	$cases[] = array(
		'scenario_id' => 'alt-text-generation-fixed',
		'ability'     => 'ai/alt-text-generation',
		'input'       => array(
			'attachment_id' => $alt_text_attachment_id,
			'context'       => 'Describe the main subject for an accessible media-library alt text suggestion.',
		),
	);
}
$image_generation_enabled = '1' === (string) ( getenv( 'WP_AI_ACCEPTANCE_IMAGE_GENERATION' ) ?: '' );
if ( $image_generation_enabled ) {
	$cases[] = array(
		'scenario_id' => 'image-generation-artifact-fixed',
		'ability'     => 'ai/image-generation',
		'input'       => array(
			'prompt'        => 'A simple editorial illustration of a WordPress article moving through a reliable AI provider pipeline.',
		),
	);
}
$requested_abilities = array_values(
	array_filter(
		array_map( 'trim', explode( ',', (string) ( getenv( 'WP_AI_ACCEPTANCE_ABILITIES' ) ?: '' ) ) ),
		static function ( $ability ) {
			return '' !== $ability;
		}
	)
);
if ( ! empty( $requested_abilities ) ) {
	$cases = array_values(
		array_filter(
			$cases,
			static function ( $case ) use ( $requested_abilities ) {
				return is_array( $case ) && in_array( (string) ( $case['ability'] ?? '' ), $requested_abilities, true );
			}
		)
	);
}
$requested_scenarios = array_filter( array_map( 'trim', explode( ',', (string) getenv( 'WP_AI_ACCEPTANCE_SCENARIOS' ) ) ) );
if ( $requested_scenarios ) {
	$cases = array_values( array_filter( $cases, static fn( $case ) => in_array( $case['scenario_id'], $requested_scenarios, true ) ) );
	if ( array_diff( $requested_scenarios, array_column( $cases, 'scenario_id' ) ) ) {
		$cases = array();
	}
}
$budget = new Npcink_Cloud_Acceptance_Budget(
	(string) getenv( 'WP_AI_ACCEPTANCE_MAX_CALLS' ), $requested_abilities, $cases,
	Npcink_Cloud_Addon_Settings::get_effective_base_url()
);
// These filters exist only for this CLI process and never modify site settings.
add_filter( 'pre_http_request', array( $budget, 'guard' ), PHP_INT_MAX, 3 );
add_action( 'http_api_debug', array( $budget, 'observe' ), PHP_INT_MAX, 2 );

$report = array(
	'contract_version' => 'wordpress_ai_provider_acceptance.v1',
	'evidence_state'   => 'local_executed',
	'write_detected'   => null,
	'write_evidence_state' => 'not_measured',
	'generated_at'     => gmdate( 'c' ),
	'fixture_id'       => 'wordpress-ai-acceptance-fixed-v1',
	'preflight'        => '' === $budget->stop_reason ? npcink_cloud_acceptance_quota_preflight() : array( 'state' => 'not_requested' ),
	'optional_capabilities_skipped' => array(),
	'cases'            => array(),
);
$skip_provider_calls = 'quota_exhausted' === ( $report['preflight']['state'] ?? '' );
if ( 'unavailable' === ( $report['preflight']['state'] ?? '' ) ) {
	$budget->stop_reason = $budget->stop_reason ?: 'quota_preflight_unavailable';
}

// If this WP-CLI bootstrap has not fired init, let the AI plugin initialize
// only after opt-in, quota preflight, and installation of the HTTP guards.
if ( ! $skip_provider_calls && '' === $budget->stop_reason && function_exists( 'did_action' ) && ! did_action( 'init' ) ) {
	do_action( 'init' );
}

foreach ( $cases as $case_definition ) {
	$ability = (string) ( $case_definition['ability'] ?? '' );
	$input = is_array( $case_definition['input'] ?? null ) ? $case_definition['input'] : array();
	$scenario_id = sanitize_key( (string) ( $case_definition['scenario_id'] ?? $ability ) );
	$registered_ability = wp_get_ability( $ability );
	$contract = 'ai/image-generation' === $ability
		? array(
			'contract_version'   => 'image_generation_request.v1',
			'ability_id'         => $ability,
			'contract_source'    => 'wordpress_ai_client_model',
			'ability_name'       => $ability,
			'task'               => 'image_generation',
			'verification_state' => 'native_model_contract',
			'input_schema'       => $registered_ability && method_exists( $registered_ability, 'get_input_schema' ) ? $registered_ability->get_input_schema() : array(),
			'output_schema'      => $registered_ability && method_exists( $registered_ability, 'get_output_schema' ) ? $registered_ability->get_output_schema() : array(),
		)
		: Npcink_Cloud_AI_Task_Contract::project_registered_ability( $ability );
	$input_json = wp_json_encode( $input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );
	$input_fields = array_keys( $input );
	sort( $input_fields );
	$case     = array(
		'scenario_id'        => $scenario_id,
		'ability'            => $ability,
		'input_fingerprint'  => false === $input_json ? null : 'sha256:' . hash( 'sha256', $input_json ),
		'input_fields'       => $input_fields,
		'ability_registered' => (bool) $registered_ability,
		'cloud_task'         => is_array( $contract ) ? (string) ( $contract['task'] ?? '' ) : null,
		'contract_version'   => is_array( $contract ) ? (string) ( $contract['contract_version'] ?? '' ) : null,
		'contract_source'    => is_array( $contract ) ? (string) ( $contract['contract_source'] ?? '' ) : null,
		'contract_status'    => npcink_cloud_acceptance_contract_status( $contract ),
		'verification_state' => is_array( $contract ) ? (string) ( $contract['verification_state'] ?? '' ) : null,
		'schema_hash'        => is_array( $contract ) ? (string) ( $contract['schema_hash'] ?? '' ) : null,
		'evidence_state'     => 'local_executed',
		'http_status'        => null,
		'output_shape_valid' => false,
		'execution_state'    => 'not_executed',
		'provider_run_id'    => null,
		'write_detected'     => null,
		'write_evidence_state' => 'not_measured',
		'quality_status'     => 'failed',
		'non_empty_result'   => null,
		'failure_code'       => null,
		'failure_stage'      => null,
		'quality_reason'     => null,
		'cloud_error_code'   => null,
		'output'             => null,
	);

	if ( is_wp_error( $contract ) ) {
		$case['failure_code'] = 'ability_contract_invalid';
		$report['cases'][]    = $case;
		$budget->stop_reason = $budget->stop_reason ?: 'case_failed';
		continue;
	}

	if ( $skip_provider_calls || '' !== $budget->stop_reason ) {
		$case['execution_state'] = 'not_executed';
		$case['failure_code'] = $skip_provider_calls ? 'quota_exhausted' : $budget->stop_reason;
		$case['failure_stage'] = 'acceptance_preflight';
		$case['quality_status'] = 'not_evaluated';
		$case['non_empty_result'] = false;
		$report['cases'][] = $case;
		continue;
	}

	if ( class_exists( 'Npcink_Cloud_WordPress_AI_Connector' ) ) {
		Npcink_Cloud_WordPress_AI_Connector::record_cloud_run_id( '' );
		if ( method_exists( 'Npcink_Cloud_WordPress_AI_Connector', 'reset_runtime_failure_evidence' ) ) {
			Npcink_Cloud_WordPress_AI_Connector::reset_runtime_failure_evidence();
		}
	}
	$case['execution_state'] = 'executed';
	$response            = npcink_cloud_acceptance_request( $ability, $input );
	$status              = (int) $response->get_status();
	$data                = $response->get_data();
	$registered = wp_get_ability( $ability );
	$schema = $registered ? $registered->get_output_schema() : array();
	$shape_valid = 200 === $status && npcink_cloud_acceptance_shape_valid( $schema, $data );
	$has_result          = $shape_valid && npcink_cloud_acceptance_has_result( $ability, $data );
	$case['http_status']  = $status;
	$case['output_shape_valid'] = $shape_valid;
	$case['non_empty_result'] = $has_result;
	$case['output']       = npcink_cloud_acceptance_sanitize_output( $ability, $data );
	$case['quality_context'] = npcink_cloud_acceptance_quality_context( $ability, $input, $data );
	$case['failure_code']  = $has_result ? null : ( $shape_valid ? 'empty_result' : npcink_cloud_acceptance_failure_code( $status, $data, $shape_valid ) );
	if ( npcink_cloud_acceptance_is_empty_taxonomy_error( $ability, $data ) ) {
		$case['failure_code'] = 'taxonomy_empty';
	}
	if ( $shape_valid ) {
		$case['failure_code'] = npcink_cloud_acceptance_quality_failure( $ability, $data, $input );
	}
	$case['quality_status'] = null === $case['failure_code'] ? 'passed' : 'failed';
	if ( class_exists( 'Npcink_Cloud_WordPress_AI_Connector' ) && method_exists( 'Npcink_Cloud_WordPress_AI_Connector', 'cloud_run_id_from_response' ) ) {
		$case['provider_run_id'] = Npcink_Cloud_WordPress_AI_Connector::cloud_run_id_from_response( $data ) ?: null;
	}
	if ( empty( $case['provider_run_id'] ) && class_exists( 'Npcink_Cloud_WordPress_AI_Connector' ) ) {
		$case['provider_run_id'] = Npcink_Cloud_WordPress_AI_Connector::current_cloud_run_id() ?: null;
	}
	if ( null !== $case['failure_code'] && class_exists( 'Npcink_Cloud_WordPress_AI_Connector' ) && method_exists( 'Npcink_Cloud_WordPress_AI_Connector', 'current_runtime_failure_evidence' ) ) {
		$failure_evidence = Npcink_Cloud_WordPress_AI_Connector::current_runtime_failure_evidence();
		if ( is_array( $failure_evidence ) ) {
			$case = npcink_cloud_acceptance_attach_failure_evidence( $case, $failure_evidence );
		}
	}
	$report['cases'][] = $case;
	if ( null !== $case['failure_code'] ) {
		$budget->stop_reason = $budget->stop_reason ?: 'case_failed';
	}
}
if ( 0 === $comment_id ) {
	$report['optional_capabilities_skipped'][] = array( 'ability' => 'ai/comment-analysis', 'reason' => 'set WP_AI_ACCEPTANCE_COMMENT_ID' );
	$report['optional_capabilities_skipped'][] = array( 'ability' => 'ai/suggest-reply', 'reason' => 'set WP_AI_ACCEPTANCE_COMMENT_ID' );
} elseif ( ! $allow_comment_metadata_write ) {
	$report['optional_capabilities_skipped'][] = array( 'ability' => 'ai/comment-analysis', 'reason' => 'official Ability stores analysis in comment metadata; set WP_AI_ACCEPTANCE_ALLOW_COMMENT_METADATA_WRITE=1 in an isolated fixture' );
}
if ( 0 === $alt_text_attachment_id ) {
	$report['optional_capabilities_skipped'][] = array( 'ability' => 'ai/alt-text-generation', 'reason' => 'set WP_AI_ACCEPTANCE_ALT_TEXT_ATTACHMENT_ID' );
}
if ( ! $image_generation_enabled ) {
	$report['optional_capabilities_skipped'][] = array( 'ability' => 'ai/image-generation', 'reason' => 'set WP_AI_ACCEPTANCE_IMAGE_GENERATION=1' );
}

$wordpress_state_after = npcink_cloud_acceptance_wordpress_state( $comment_id );
if ( is_array( $wordpress_state_before ) && is_array( $wordpress_state_after ) ) {
	$report['write_detected'] = $wordpress_state_before !== $wordpress_state_after;
	$report['write_evidence_state'] = $report['write_detected'] ? 'content_state_changed' : 'content_state_unchanged';
	foreach ( $report['cases'] as &$case ) {
		$case['write_detected'] = $report['write_detected'];
		$case['write_evidence_state'] = $report['write_evidence_state'];
	}
	unset( $case );
}

$report['call_budget'] = $budget->receipt();
$report = npcink_cloud_acceptance_finalize_report( $report );
fwrite( STDOUT, wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
// Unknown write evidence cannot close acceptance even when fixed quality checks pass.
exit( 'local_verified' === $report['evidence_state'] ? 0 : 2 );
