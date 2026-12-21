<?php
/**
 * Shared runtime pause guard for capabilities intentionally outside the current Cloud loop.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class Npcink_Cloud_Discoverability_Pause {
	public const ACTIVE = true;
	public const SAVE_AS_NEW_PURPOSE = 'save_as_new.v1';

	/** Narrow preview exception; this marker grants no WordPress write authority. */
	public static function is_save_as_new_media_job( array $payload ): bool {
		$required = array( 'request_contract_version', 'operation', 'source_artifact_id', 'params', 'result_ttl_minutes', 'processing_purpose' );
		$params = $payload['params'] ?? null;
		return array() === array_diff( $required, array_keys( $payload ) )
			&& array() === array_diff( array_keys( $payload ), array_merge( $required, array( 'watermark_artifact_id' ) ) )
			&& self::SAVE_AS_NEW_PURPOSE === ( $payload['processing_purpose'] ?? null )
			&& 'media_job_request.v1' === ( $payload['request_contract_version'] ?? null )
			&& 'image.transform.v1' === ( $payload['operation'] ?? null )
			&& is_string( $payload['source_artifact_id'] ?? null )
			&& 1 === preg_match( '/^art_[0-9a-f]{32}$/', $payload['source_artifact_id'] )
			&& 30 === ( $payload['result_ttl_minutes'] ?? null )
			&& is_array( $params )
			&& array() === array_diff( array_keys( $params ), array( 'mode', 'target_format', 'max_width', 'resize_mode', 'quality', 'source_media_type', 'watermark' ) )
			&& 'manual' === ( $params['mode'] ?? null )
			&& 'preserve' === ( $params['resize_mode'] ?? null )
			&& 'image' === ( $params['source_media_type'] ?? null )
			&& in_array( $params['target_format'] ?? null, array( 'webp', 'avif', 'jpeg', 'png', 'original' ), true )
			&& is_int( $params['quality'] ?? null ) && $params['quality'] >= 1 && $params['quality'] <= 100
			&& is_int( $params['max_width'] ?? null ) && $params['max_width'] >= 1 && $params['max_width'] <= 10000;
	}

	/** Source-controlled availability only; configuration and historical data stay intact. */
	private static array $paused_runtime_features = array(
		'advanced_media' => array( 'npcink-cloud/plan-media-derivative-batch', 'npcink-toolbox/plan-media-derivative-batch', 'media_derivative_batch_plan_request.v1', 'media_derivative_batch_plan', 'media-derivative-batch-plan.managed', 'npcink-cloud/audit-media-governance', 'npcink-toolbox/audit-media-governance', 'media_governance_audit_request.v1', 'media_governance_audit', 'media-governance-audit.managed', 'media_derivative' ),
		'audio_generation' => array( 'npcink-cloud/generate-audio', 'npcink-toolbox/generate-audio', 'audio_generation_request.v1', 'audio_generation', 'audio.narration.default' ),
		'cloud_inspection' => array(
			'npcink-toolbox/analyze-nightly-content-batch', 'npcink-cloud/analyze-nightly-content-batch',
			'nightly_site_inspection', 'cloud-batch-runtime.managed', 'cloud_batch_runtime_request.v1',
			'npcink-toolbox/analyze-site-ops', 'npcink-cloud/analyze-site-ops',
			'site_ops_cloud_analysis', 'site-ops-analysis.managed', 'site_ops_cloud_analysis_request.v1',
		),
	);

	/** Admin surfaces hidden while ACTIVE; implementation and options stay intact. */
	private static array $paused_admin_surfaces = array(
		// wordpress_ai_generation_tests restored 2026-10-20 (P0): Checks entry visible again.
	);

	public static function feature_error( string $feature ) {
		return isset( self::$paused_runtime_features[ $feature ] )
			? new WP_Error( 'cloud_feature_paused', __( 'This Cloud feature is temporarily paused.', 'npcink-cloud-addon' ), array( 'status' => 409, 'feature' => $feature, 'retryable' => false ) )
			: null;
	}

	/** Release policy access point shared by hooks and transport guards. */
	public static function is_active(): bool {
		return self::ACTIVE;
	}

	/** Settings-page entry points only; does not delete classes, actions, or options. */
	public static function is_admin_surface_paused( string $surface ): bool {
		return self::is_active() && ! empty( self::$paused_admin_surfaces[ $surface ] );
	}

	/** Rejects legacy runtime requests before HTTP or signing. */
	public static function runtime_error( array $payload ) {
		$markers = array();
		foreach ( array( 'ability_name', 'execution_kind', 'contract_version', 'profile_id' ) as $key ) {
			$value = $payload[ $key ] ?? '';
			$markers[] = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		}
		foreach ( self::$paused_runtime_features as $feature => $paused_markers ) {
			if ( array_intersect( $markers, $paused_markers ) ) {
				return self::feature_error( $feature );
			}
		}

		return null;
	}
}
