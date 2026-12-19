<?php
/**
 * Cloud addon bootstrap and public seams.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-cloud-credential-store.php';
require_once __DIR__ . '/class-cloud-outbound-policy.php';
require_once __DIR__ . '/class-cloud-runtime-endpoint-policy.php';
require_once __DIR__ . '/class-cloud-addon-settings.php';
require_once __DIR__ . '/class-cloud-authorization-state.php';
require_once __DIR__ . '/class-cloud-addon-cleanup.php';
require_once __DIR__ . '/class-cloud-ai-task-contract.php';
require_once __DIR__ . '/class-cloud-discoverability-pause.php';
require_once __DIR__ . '/class-cloud-runtime-request-guards.php';
require_once __DIR__ . '/class-cloud-runtime-diagnostics.php';
require_once __DIR__ . '/class-cloud-runtime-media-payloads.php';
require_once __DIR__ . '/class-cloud-runtime-client.php';
require_once __DIR__ . '/class-cloud-runtime-client-factory.php';
require_once __DIR__ . '/class-cloud-media-artifact-verification.php';
require_once __DIR__ . '/class-cloud-media-derivative-transport.php';
require_once __DIR__ . '/class-cloud-media-governance-validation.php';
require_once __DIR__ . '/class-cloud-media-plan-projection.php';
require_once __DIR__ . '/class-cloud-media-source-validation.php';
require_once __DIR__ . '/class-cloud-entitlement-summary.php';
require_once __DIR__ . '/class-cloud-observability-collector.php';
require_once __DIR__ . '/class-cloud-customer-journey.php';
require_once __DIR__ . '/class-cloud-editor-assist-quality.php';
require_once __DIR__ . '/class-cloud-site-knowledge-change-bridge.php';
require_once __DIR__ . '/class-cloud-site-knowledge-runtime-bridge.php';
require_once __DIR__ . '/class-cloud-native-media-transport.php';
require_once __DIR__ . '/class-cloud-site-knowledge-admin-projection.php';
require_once __DIR__ . '/class-cloud-site-knowledge-admin-actions.php';
require_once __DIR__ . '/class-cloud-addon-localization.php';
require_once __DIR__ . '/class-ai-plugin-localization.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-alt-text-handoff.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-availability.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-workspace-local-config.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-approval.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-connector.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-scene-model.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-image-model.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-workspace-model.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-model-metadata-directory.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-provider.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-text-model.php';
require_once __DIR__ . '/class-cloud-wordpress-ai-vision-text-model.php';
require_once __DIR__ . '/class-cloud-settings-actions.php';
require_once __DIR__ . '/class-cloud-settings-page.php';

if ( ! function_exists( 'npcink_cloud_addon_is_configured' ) ) {
	/**
	 * Returns whether Cloud addon credentials are complete.
	 *
	 * @return bool
	 */
	function npcink_cloud_addon_is_configured(): bool {
		return Npcink_Cloud_Addon_Settings::is_configured();
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_settings' ) ) {
	/**
	 * Returns normalized Cloud addon settings without signing credentials.
	 *
	 * Signing callers must use the scenario-specific facades; they read
	 * credentials through the internal runtime client factory only.
	 *
	 * @deprecated 0.1.7 Use npcink_cloud_addon_get_connection_state() for non-signing integrations.
	 * @return array<string,mixed>
	 */
	function npcink_cloud_addon_get_settings(): array {
		$settings = Npcink_Cloud_Addon_Settings::get_settings();
		unset( $settings['secret'], $settings['credential_envelope'] );

		return $settings;
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_connection_state' ) ) {
	/**
	 * Returns a non-secret connection and local-permission projection.
	 *
	 * @return array<string,mixed>
	 */
	function npcink_cloud_addon_get_connection_state(): array {
		$settings = Npcink_Cloud_Addon_Settings::get_settings();
		$state = Npcink_Cloud_Addon_Settings::get_credential_state();

		return array_merge(
			$state,
			array(
				'monitoring_enabled' => ! empty( $settings['monitoring_enabled'] ),
				'site_knowledge_delivery_enabled' => ! empty( $settings['site_knowledge_delivery_enabled'] ),
				'wordpress_ai_connector_enabled' => ! empty( $settings['wordpress_ai_connector_enabled'] ),
			)
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_pull_media_artifact' ) ) {
	/** Pulls one verified media artifact through the bounded artifact facade. */
	function npcink_cloud_addon_pull_media_artifact( string $artifact_id, string $trace_id = '' ) {
		$client = Npcink_Cloud_Media_Derivative_Transport::verified_client();
		return is_wp_error( $client ) ? $client : $client->pull_media_artifact( $artifact_id, $trace_id );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_acknowledge_media_artifact_delivery' ) ) {
	/** Acknowledges one independently verified media artifact transfer. */
	function npcink_cloud_addon_acknowledge_media_artifact_delivery( string $artifact_id, array $payload, string $trace_id = '' ) {
		$client = Npcink_Cloud_Media_Derivative_Transport::verified_client();
		return is_wp_error( $client ) ? $client : $client->acknowledge_media_artifact_delivery( $artifact_id, $payload, $trace_id );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_manual_readiness_result' ) ) {
	/**
	 * Runs the bounded manual connector readiness test.
	 *
	 * The result is non-secret, read-only, and suitable for local status
	 * projection. It does not create runtime work, queues, registries,
	 * approvals, provider logs, or WordPress writes.
	 *
	 * @return array<string,mixed>
	 */
	function npcink_cloud_addon_get_manual_readiness_result(): array {
		$client = new Npcink_Cloud_Runtime_Client( Npcink_Cloud_Addon_Settings::get_settings() );

		return $client->manual_readiness_test();
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_customer_journey_summary' ) ) {
	/**
	 * Reads the current site's metadata-only customer journey summary.
	 *
	 * This is a manual diagnostic read. It does not expose content, identity,
	 * WordPress write controls, or an analytics dashboard.
	 *
	 * @param int    $window_hours Summary window from 1 to 168 hours.
	 * @param string $cohort_id Optional bounded cohort id.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_get_customer_journey_summary( int $window_hours = 24, string $cohort_id = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->get_customer_journey_summary(
			$window_hours,
			$cohort_id,
			'trace_customer_journey_summary_' . wp_generate_uuid4()
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_dispatch_media_derivative_cloud_request' ) ) {
	/**
	 * Dispatches a media derivative Cloud job from a local ability response.
	 *
	 * The source artifact must be created by the local host or an approved
	 * upload seam. This addon only signs and dispatches the runtime request.
	 *
	 * @param array<string,mixed> $ability_response Ability response envelope.
	 * @param array<string,mixed> $source_artifact Short TTL source artifact descriptor.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @param array<string,mixed> $watermark_artifact Optional short TTL watermark artifact or upload descriptor.
	 * @param string $processing_purpose Optional bounded save_as_new.v1 preview purpose.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_dispatch_media_derivative_cloud_request( array $ability_response, array $source_artifact, string $trace_id = '', string $idempotency_key = '', array $watermark_artifact = array(), string $processing_purpose = '' ) {
		return Npcink_Cloud_Media_Derivative_Transport::dispatch_from_ability_response(
			$ability_response,
			$source_artifact,
			$trace_id,
			$idempotency_key,
			$watermark_artifact,
			$processing_purpose
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_request_image_context_evidence' ) ) {
	/**
	 * Requests Cloud-owned image context evidence for weak media metadata.
	 *
	 * This only signs and transports a bounded request artifact. It does not
	 * run a local vision model, create a proposal, or write media metadata.
	 *
	 * @param array<string,mixed> $image_context_evidence_request Toolbox image_context_evidence_request.v1 artifact.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_request_image_context_evidence( array $image_context_evidence_request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->request_image_context_evidence(
			$image_context_evidence_request,
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_wordpress_ai_connector_runtime' ) ) {
	/**
	 * Executes a bounded WordPress AI connector scene request.
	 *
	 * This helper is for a future Npcink Cloud connector/provider seam. It is
	 * intentionally scenario-bound and does not expose generic chat sessions.
	 *
	 * @param array<string,mixed> $request WordPress AI connector request.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_wordpress_ai_connector_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->execute_wordpress_ai_connector_runtime(
			$request,
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_project_ai_task_contract' ) ) {
	/**
	 * Returns the bounded runtime projection for one registered Ability.
	 *
	 * @param string $ability_name Registered WordPress Ability name.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_project_ai_task_contract( string $ability_name ) {
		return Npcink_Cloud_AI_Task_Contract::project_registered_ability( $ability_name );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_registered_ai_task_runtime' ) ) {
	/**
	 * Executes a suggestion-only runtime request for one registered Ability.
	 *
	 * This transports an Ability-owned task contract. It does not execute the
	 * Ability, bypass its permission callback, or perform a WordPress write.
	 *
	 * @param string              $ability_name Registered WordPress Ability name.
	 * @param array<string,mixed> $request Bounded scene request.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_registered_ai_task_runtime( string $ability_name, array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$task_contract = npcink_cloud_addon_project_ai_task_contract( $ability_name );
		if ( is_wp_error( $task_contract ) ) {
			return $task_contract;
		}

		$request['task_contract'] = $task_contract;
		if ( in_array( 'site_knowledge_evidence', $task_contract['context_requirements'] ?? array(), true ) && ! isset( $request['site_knowledge_reference'] ) ) {
			$request['site_knowledge_reference'] = array( 'enabled' => true, 'mode' => 'site_factual_evidence' );
		}
		return npcink_cloud_addon_execute_wordpress_ai_connector_runtime(
			array(
				'contract_version'   => 'cloud_connector_runtime.v1',
				'operation_contract' => array(
					'contract_version' => 'wordpress_operation.v1',
					'task'             => $task_contract['task'],
					'request'          => $request,
				),
				'timeout_seconds'    => 60,
				'retention_ttl'      => 86400,
				'retry_max'          => 0,
			),
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_wordpress_ai_image_generation_runtime' ) ) {
	/**
	 * Executes a bounded WordPress AI image generation scene request.
	 *
	 * This helper is scenario-bound and does not expose a generic image
	 * provider proxy or model-control surface in the addon.
	 *
	 * @param array<string,mixed> $request WordPress AI image generation request.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_wordpress_ai_image_generation_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->execute_wordpress_ai_image_generation_runtime(
			$request,
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_image_generation_runtime' ) ) {
	/**
	 * Executes a bounded Toolbox AI image generation runtime request.
	 *
	 * This helper is transport-only for Toolbox candidate generation. It does
	 * not expose provider routing, store candidates, import media, or write
	 * featured images.
	 *
	 * @param array<string,mixed> $request Toolbox image generation request.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_image_generation_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->execute_toolbox_image_generation_runtime(
			$request,
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_audio_generation_runtime' ) ) {
	/**
	 * Executes a bounded Toolbox article audio generation runtime request.
	 *
	 * This helper is transport-only for Toolbox audio candidates. It does not
	 * import media, write playback metadata, create adoption plans, or manage
	 * audio regeneration jobs.
	 *
	 * @param array<string,mixed> $request Toolbox audio generation request.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_audio_generation_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->execute_toolbox_audio_generation_runtime(
			$request,
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_site_ops_cloud_analysis_runtime' ) ) {
	/**
	 * Executes a bounded Toolbox Site Check Cloud analysis runtime request.
	 *
	 * This helper is transport-only for optional Site Check Cloud detail. It
	 * does not create local run state, Core proposals, scheduled jobs, or
	 * WordPress writes.
	 *
	 * @param array<string,mixed> $request Toolbox site_ops_cloud_analysis_request.v1 artifact.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_site_ops_cloud_analysis_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->execute_toolbox_site_ops_cloud_analysis_runtime(
			$request,
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_media_governance_audit_runtime' ) ) {
	/**
	 * Executes a bounded metadata-only media governance audit.
	 *
	 * @param array<string,mixed> $request Exact audit request.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_media_governance_audit_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->execute_toolbox_media_governance_audit_runtime( $request, $trace_id, $idempotency_key );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_web_search_runtime' ) ) {
	/**
	 * Executes a bounded Toolbox managed web search runtime request.
	 *
	 * This helper is transport-only for Toolbox search evidence. It does not
	 * create local provider configuration, provider keys, proposals, or
	 * WordPress writes.
	 *
	 * @param array<string,mixed> $request Toolbox web_search.v1 request.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_web_search_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->execute_toolbox_web_search_runtime(
			$request,
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_content_format_runtime' ) ) {
	/**
	 * Transports content, format=html and source_sha256 only; never applies or stores the result.
	 *
	 * @return array<string,mixed>|WP_Error Cloud runtime envelope or transport error.
	 */
	function npcink_cloud_addon_execute_toolbox_content_format_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client
			? $client->execute_toolbox_content_format_runtime( $request, $trace_id, $idempotency_key )
			: new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_article_review_runtime' ) ) {
	/**
	 * Executes the fixed read-only Toolbox article-language review runtime.
	 * The addon transports the bounded snapshot only; it never edits or saves it.
	 *
	 * @param array<string,mixed> $request article_review_cloud_request.v1 request.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_article_review_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client
			? $client->execute_toolbox_article_review_runtime( $request, $trace_id, $idempotency_key )
			: new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_image_source_runtime' ) ) {
	/**
	 * Executes a bounded Toolbox image-source candidate runtime request.
	 *
	 * This helper is transport-only for source candidates. It does not import
	 * media, set featured images, write attribution, create proposals, or own
	 * image-source provider configuration.
	 *
	 * @param array<string,mixed> $request Toolbox image_source_cloud_request.v1 request.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_image_source_runtime( array $request, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		if ( ! $client ) {
			return new WP_Error(
				'cloud_runtime_unconfigured',
				__( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ),
				array( 'status' => 400 )
			);
		}

		return $client->execute_toolbox_image_source_runtime(
			$request,
			$trace_id,
			$idempotency_key
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_dispatch_site_knowledge_runtime' ) ) {
	/**
	 * Dispatches a bounded Toolbox Site Knowledge runtime request.
	 *
	 * This helper validates the known Site Knowledge ability contracts and
	 * sends them through the existing signed runtime execute endpoint. It does
	 * not own indexing, stale-index policy, approval, or WordPress writes.
	 *
	 * @param array<string,mixed> $runtime_payload Runtime execute payload.
	 * @param string              $ability_name Optional ability name.
	 * @param string              $contract_version Optional contract version.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_dispatch_site_knowledge_runtime( array $runtime_payload, string $ability_name = '', string $contract_version = '' ) {
		return Npcink_Cloud_Site_Knowledge_Runtime_Bridge::dispatch_runtime(
			$runtime_payload,
			$ability_name,
			$contract_version
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_validate_toolbox_runtime_payload' ) ) {
	function npcink_cloud_addon_validate_toolbox_runtime_payload( array $payload, array $allowed_keys, int $max_bytes = 32768 ) {
		$encoded = wp_json_encode( $payload );
		if ( false === $encoded || strlen( $encoded ) > $max_bytes ) {
			return new WP_Error( 'cloud_toolbox_payload_too_large', __( 'Toolbox runtime payload exceeds the bounded size limit.', 'npcink-cloud-addon' ), array( 'status' => 413 ) );
		}
		$walk = static function ( $value ) use ( &$walk ) {
			if ( is_array( $value ) ) {
				foreach ( $value as $key => $child ) {
					if ( in_array( sanitize_key( (string) $key ), array( 'api_key', 'authorization', 'callback_secret', 'cookie', 'credentials', 'database', 'file_path', 'nonce', 'password', 'private_content', 'raw_sql', 'secret', 'signature', 'token', 'x_magick_signature', 'x_npcink_signature' ), true ) ) {
						return false;
					}
					if ( ! $walk( $child ) ) { return false; }
				}
			}
			return true;
		};
		if ( ! $walk( $payload ) || array_diff( array_keys( $payload ), $allowed_keys ) ) {
			return new WP_Error( 'cloud_toolbox_payload_invalid', __( 'Toolbox runtime payload contains fields outside its fixed contract.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
		}
		if (
			absint( $payload['timeout_seconds'] ?? 0 ) > 60
			|| absint( $payload['http_timeout_seconds'] ?? 0 ) > 60
			|| absint( $payload['connect_timeout_seconds'] ?? 0 ) > 5
			|| absint( $payload['retry_max'] ?? 0 ) > 0
		) {
			return new WP_Error( 'cloud_toolbox_runtime_limits_invalid', __( 'Toolbox runtime limits exceed the fixed connector policy.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
		}
		return $payload;
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_content_support_runtime' ) ) {
	/**
	 * Executes the fixed Toolbox content-support runtime contract.
	 *
	 * @param array<string,mixed> $runtime_payload Exact Toolbox runtime payload.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_content_support_runtime( array $runtime_payload, string $trace_id = '', string $idempotency_key = '' ) {
		$validated = npcink_cloud_addon_validate_toolbox_runtime_payload( $runtime_payload, array( 'ability_name', 'contract_version', 'profile_id', 'execution_kind', 'execution_pattern', 'summary_prompt_mode', 'input', 'data_classification', 'storage_mode', 'retention_ttl', 'timeout_seconds', 'http_timeout_seconds', 'connect_timeout_seconds', 'retry_max', 'policy' ) );
		if ( is_wp_error( $validated ) ) { return $validated; }
		if (
			'npcink-toolbox/ai-content-support' !== (string) ( $runtime_payload['ability_name'] ?? '' )
			|| 'hosted_ai_content_support.v1' !== (string) ( $runtime_payload['contract_version'] ?? '' )
		) {
			return new WP_Error( 'cloud_toolbox_content_support_contract_invalid', __( 'Toolbox content support requires its fixed runtime contract.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
		}

		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->execute_runtime( $runtime_payload, $trace_id, $idempotency_key ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_execute_toolbox_site_helper_runtime' ) ) {
	/**
	 * Executes the fixed Toolbox site-helper runtime contract.
	 *
	 * @param array<string,mixed> $runtime_payload Exact Toolbox runtime payload.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_execute_toolbox_site_helper_runtime( array $runtime_payload, string $trace_id = '', string $idempotency_key = '' ) {
		$validated = npcink_cloud_addon_validate_toolbox_runtime_payload( $runtime_payload, array( 'ability_name', 'contract_version', 'profile_id', 'execution_kind', 'execution_pattern', 'input', 'data_classification', 'storage_mode', 'retention_ttl', 'timeout_seconds', 'http_timeout_seconds', 'connect_timeout_seconds', 'retry_max', 'policy' ) );
		if ( is_wp_error( $validated ) ) { return $validated; }
		if (
			'npcink-toolbox/ai-site-helper' !== (string) ( $runtime_payload['ability_name'] ?? '' )
			|| 'hosted_ai_site_helper.v1' !== (string) ( $runtime_payload['contract_version'] ?? '' )
		) {
			return new WP_Error( 'cloud_toolbox_site_helper_contract_invalid', __( 'Toolbox site helpers require their fixed runtime contract.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
		}

		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->execute_runtime( $runtime_payload, $trace_id, $idempotency_key ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_submit_toolbox_nightly_inspection' ) ) {
	/**
	 * Submits the fixed Toolbox Nightly Inspection runtime contract.
	 *
	 * @param array<string,mixed> $runtime_payload Exact Nightly Inspection payload.
	 * @param string              $trace_id Optional trace id.
	 * @param string              $idempotency_key Optional idempotency key.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_submit_toolbox_nightly_inspection( array $runtime_payload, string $trace_id = '', string $idempotency_key = '' ) {
		$validated = npcink_cloud_addon_validate_toolbox_runtime_payload( $runtime_payload, array( 'ability_name', 'contract_version', 'profile_id', 'execution_kind', 'execution_pattern', 'input', 'data_classification', 'storage_mode', 'retention_ttl', 'timeout_seconds', 'http_timeout_seconds', 'connect_timeout_seconds', 'retry_max', 'policy' ), 262144 );
		if ( is_wp_error( $validated ) ) { return $validated; }
		if (
			'npcink-toolbox/analyze-nightly-content-batch' !== (string) ( $runtime_payload['ability_name'] ?? '' )
			|| 'cloud_batch_runtime_request.v1' !== (string) ( $runtime_payload['contract_version'] ?? '' )
		) {
			return new WP_Error( 'cloud_toolbox_nightly_inspection_contract_invalid', __( 'Nightly Inspection requires its fixed runtime contract.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
		}

		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->execute_runtime( $runtime_payload, $trace_id, $idempotency_key ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_toolbox_nightly_inspection_recent_runs' ) ) {
	/** @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_get_toolbox_nightly_inspection_recent_runs( int $limit = 10, string $trace_id = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->get_recent_nightly_inspection_runs( $limit, $trace_id ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_toolbox_runtime_run' ) ) {
	/** @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_get_toolbox_runtime_run( string $run_id, string $trace_id = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->get_run( $run_id, $trace_id ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_toolbox_runtime_run_result' ) ) {
	/** @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_get_toolbox_runtime_run_result( string $run_id, string $trace_id = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->get_run_result( $run_id, $trace_id ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_retry_toolbox_nightly_inspection' ) ) {
	/** @param array<string,mixed> $input @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_retry_toolbox_nightly_inspection( string $run_id, array $input, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->retry_run( $run_id, $input, $trace_id, $idempotency_key ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_toolbox_runtime_entitlement' ) ) {
	/** @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_get_toolbox_runtime_entitlement( string $trace_id = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->get_current_entitlement( $trace_id ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_upload_toolbox_site_media_visual_source' ) ) {
	/** @param array<string,mixed> $file @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_upload_toolbox_site_media_visual_source( array $file, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->upload_media_artifact( $file, $trace_id, $idempotency_key ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_upload_wordpress_ai_alt_text_source' ) ) {
	/** @param array<string,mixed> $file @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_upload_wordpress_ai_alt_text_source( array $file, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Media_Derivative_Transport::verified_client();
		return is_wp_error( $client ) ? $client : $client->upload_wordpress_ai_alt_text_source( $file, $trace_id, $idempotency_key );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_send_agent_feedback_event' ) ) {
	/** @param array<string,mixed> $payload @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_send_agent_feedback_event( array $payload, string $trace_id = '', string $idempotency_key = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->send_agent_feedback_event( $payload, $trace_id, $idempotency_key ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_agent_feedback_summary' ) ) {
	/** @return array<string,mixed>|WP_Error */
	function npcink_cloud_addon_get_agent_feedback_summary( int $window_hours = 24, string $trace_id = '' ) {
		$client = Npcink_Cloud_Runtime_Client_Factory::configured();
		return $client ? $client->get_agent_feedback_summary( $window_hours, $trace_id ) : new WP_Error( 'cloud_runtime_unconfigured', __( 'Npcink Cloud is not configured.', 'npcink-cloud-addon' ), array( 'status' => 400 ) );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_build_media_derivative_proposal_payload' ) ) {
	/**
	 * Builds a Core-ready local proposal payload for a Cloud derivative artifact.
	 *
	 * This does not store a proposal, approve anything, or write WordPress media.
	 *
	 * @param array<string,mixed> $ability_response Ability response envelope.
	 * @param array<string,mixed> $cloud_result Cloud run result envelope.
	 * @param array<string,mixed> $derivative_artifact Cloud derivative artifact descriptor.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_build_media_derivative_proposal_payload( array $ability_response, array $cloud_result, array $derivative_artifact ) {
		return Npcink_Cloud_Media_Plan_Projection::build_local_proposal_payload(
			$ability_response,
			$cloud_result,
			$derivative_artifact
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_media_derivative_run' ) ) {
	/**
	 * Reads one Cloud media derivative run projection.
	 *
	 * @param string $run_id Cloud run id.
	 * @param string $trace_id Optional trace id.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_get_media_derivative_run( string $run_id, string $trace_id = '' ) {
		return Npcink_Cloud_Media_Derivative_Transport::get_run_projection( $run_id, $trace_id );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_media_derivative_dispatch_receipt' ) ) {
	/** Reads an existing media dispatch status; the local caller owns authorization. */
	function npcink_cloud_addon_get_media_derivative_dispatch_receipt( string $dispatch_key, string $trace_id = '' ) {
		return Npcink_Cloud_Media_Derivative_Transport::get_dispatch_receipt( $dispatch_key, $trace_id );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_get_media_derivative_run_result' ) ) {
	/**
	 * Reads one Cloud media derivative run result projection.
	 *
	 * @param string $run_id Cloud run id.
	 * @param string $trace_id Optional trace id.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_get_media_derivative_run_result( string $run_id, string $trace_id = '' ) {
		return Npcink_Cloud_Media_Derivative_Transport::get_run_result_projection( $run_id, $trace_id );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_media_derivative_run_id' ) ) {
	/**
	 * Extracts a media derivative run id from the exact local public projection.
	 *
	 * @param array<string,mixed> $cloud_response Cloud response.
	 * @return string
	 */
	function npcink_cloud_addon_media_derivative_run_id( array $cloud_response ): string {
		return Npcink_Cloud_Media_Derivative_Transport::run_id( $cloud_response );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_public_media_derivative_cloud_projection' ) ) {
	/**
	 * Returns a bounded media derivative Cloud status projection.
	 *
	 * @param array<string,mixed> $cloud_response Cloud response.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_public_media_derivative_cloud_projection( array $cloud_response ) {
		return Npcink_Cloud_Media_Derivative_Transport::public_cloud_projection( $cloud_response );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_media_derivative_artifact_from_cloud_result' ) ) {
	/**
	 * Extracts a derivative artifact descriptor from a Cloud result payload.
	 *
	 * @param array<string,mixed> $cloud_result Cloud result.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_media_derivative_artifact_from_cloud_result( array $cloud_result ) {
		return Npcink_Cloud_Media_Artifact_Verification::artifact_from_cloud_result( $cloud_result );
	}
}

if ( ! function_exists( 'npcink_cloud_addon_build_media_derivative_optimization_payload' ) ) {
	/**
	 * Builds a Core from-plan media optimization payload from a Cloud derivative artifact.
	 *
	 * This does not store a proposal, approve anything, or write WordPress media.
	 *
	 * @param array<string,mixed> $ability_response Ability response envelope.
	 * @param array<string,mixed> $cloud_result Cloud run result envelope.
	 * @param array<string,mixed> $derivative_artifact Cloud derivative artifact descriptor.
	 * @param array<string,mixed> $media_details_input Reviewed media metadata input.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_build_media_derivative_optimization_payload( array $ability_response, array $cloud_result, array $derivative_artifact, array $media_details_input ) {
		return Npcink_Cloud_Media_Plan_Projection::build_media_optimization_payload(
			$ability_response,
			$cloud_result,
			$derivative_artifact,
			$media_details_input
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_receive_media_derivative_artifact' ) ) {
	/**
	 * Receives and verifies one short-TTL derivative artifact, then ACKs transfer.
	 *
	 * This does not store, register, approve, adopt, or write the artifact.
	 *
	 * @param array<string,mixed> $artifact Cloud derivative artifact descriptor.
	 * @param string              $trace_id Optional trace id.
	 * @return array<string,mixed>|WP_Error
	 */
	function npcink_cloud_addon_receive_media_derivative_artifact( array $artifact, string $trace_id = '' ) {
		return Npcink_Cloud_Media_Artifact_Verification::receive_artifact(
			$artifact,
			$trace_id
		);
	}
}

if ( ! function_exists( 'npcink_cloud_addon_site_knowledge_change_bridge_health' ) ) {
	/**
	 * Returns local Site Knowledge change bridge health for host plugins.
	 *
	 * The bridge only reports and transports public content change hints to
	 * Cloud Site Knowledge. Consumers should treat the returned
	 * `site_knowledge_change_bridge_status.v1` payload as the
	 * `change_bridge` status projection and prefer `buffer_count` for bounded
	 * delivery-buffer depth. It is not queue truth or local index lifecycle
	 * ownership.
	 *
	 * @return array<string,mixed>
	 */
	function npcink_cloud_addon_site_knowledge_change_bridge_health(): array {
		return Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
	}
}

if ( ! function_exists( 'npcink_cloud_addon_bootstrap' ) ) {
	/**
	 * Boots the standalone Cloud addon.
	 *
	 * @return void
	 */
	function npcink_cloud_addon_bootstrap(): void {
		// Media recognition continuation state is owned by Workflow Toolbox as of 0.2.0.
		Npcink_Cloud_Addon_Cleanup::delete_inactive_legacy_media_continuation();
		Npcink_Cloud_Addon_Settings::register();
		Npcink_Cloud_Observability_Collector::register();
		Npcink_Cloud_Customer_Journey::register();
		Npcink_Cloud_Editor_Assist_Quality::register();
		Npcink_Cloud_Site_Knowledge_Change_Bridge::register();
		Npcink_Cloud_Native_Media_Transport::register();
		Npcink_Cloud_Site_Knowledge_Runtime_Bridge::register();
		Npcink_Cloud_Addon_Localization::register();
		Npcink_Cloud_AI_Plugin_Localization::register();
		Npcink_Cloud_Discoverability_Pause::register_hooks();
		Npcink_Cloud_WordPress_AI_Connector::register();
		Npcink_Cloud_Settings_Page::register();
	}
}

if ( ! function_exists( 'npcink_cloud_addon_maybe_dismiss_activation_notice' ) ) {
	/**
	 * Persists the per-administrator dismissal of the activation guidance.
	 *
	 * @return void
	 */
	function npcink_cloud_addon_maybe_dismiss_activation_notice(): void {
		$dismissed = filter_input( INPUT_GET, 'npcink_cloud_addon_hide_activation_notice', FILTER_UNSAFE_RAW );
		if ( null === $dismissed || '' === (string) $dismissed ) {
			return;
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! function_exists( 'check_admin_referer' ) ) {
			return;
		}
		check_admin_referer( 'npcink_cloud_addon_hide_activation_notice' );

		if ( function_exists( 'update_user_meta' ) && function_exists( 'get_current_user_id' ) ) {
			update_user_meta( get_current_user_id(), 'npcink_cloud_addon_activation_notice_dismissed', '1' );
		}

		// Post-action redirect keeps the nonce URL out of reloads and bookmarks.
		if ( function_exists( 'wp_safe_redirect' ) && function_exists( 'remove_query_arg' ) ) {
			wp_safe_redirect( remove_query_arg( array( 'npcink_cloud_addon_hide_activation_notice', '_wpnonce' ) ) );
			exit;
		}
	}
}

if ( ! function_exists( 'npcink_cloud_addon_render_activation_notice' ) ) {
	/**
	 * Shows one quiet connection pointer until the site is connected, verified,
	 * or the administrator dismisses it. No new page or permanent banner.
	 *
	 * @return void
	 */
	function npcink_cloud_addon_render_activation_notice(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id = is_object( $screen ) && isset( $screen->id ) ? (string) $screen->id : '';
		if ( ! in_array( $screen_id, array( 'plugins', 'dashboard' ), true ) ) {
			return;
		}
		if ( ! class_exists( 'Npcink_Cloud_Addon_Settings' ) || Npcink_Cloud_Addon_Settings::is_verified() ) {
			return;
		}
		if ( ! function_exists( 'get_user_meta' ) || ! function_exists( 'get_current_user_id' ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), 'npcink_cloud_addon_activation_notice_dismissed', true ) ) {
			return;
		}

		// menu_page_url() resolves the registered page whether it lives under
		// the npcink-ai parent menu or Settings; admin.php?page= resolves both
		// shapes if the menu registration is somehow unavailable.
		$settings_url = function_exists( 'menu_page_url' ) && '' !== menu_page_url( 'npcink-cloud-addon', false )
			? menu_page_url( 'npcink-cloud-addon', false )
			: admin_url( 'admin.php?page=npcink-cloud-addon' );
		$dismiss_url = function_exists( 'wp_nonce_url' ) && function_exists( 'add_query_arg' )
			? wp_nonce_url( add_query_arg( 'npcink_cloud_addon_hide_activation_notice', '1' ), 'npcink_cloud_addon_hide_activation_notice' )
			: '';
		?>
		<div class="notice notice-info npcink-cloud-addon-activation-notice">
			<p><strong><?php esc_html_e( 'Npcink Cloud Addon', 'npcink-cloud-addon' ); ?></strong></p>
			<p><?php esc_html_e( 'Connect this site to Npcink Cloud to use AI features.', 'npcink-cloud-addon' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Connect this site', 'npcink-cloud-addon' ); ?></a>
				<?php if ( '' !== $dismiss_url ) : ?>
					<a class="npcink-cloud-addon-activation-notice__dismiss" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Do not show again', 'npcink-cloud-addon' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}

if ( ! function_exists( 'npcink_cloud_addon_filter_plugin_action_links' ) ) {
	/**
	 * Adds a settings shortcut on the WordPress plugins screen.
	 *
	 * @param array<int|string,string> $links Existing plugin action links.
	 * @return array<int|string,string>
	 */
	function npcink_cloud_addon_filter_plugin_action_links( array $links ): array {
		$settings_url = menu_page_url( 'npcink-cloud-addon', false );
		if ( '' === $settings_url ) {
			$settings_url = admin_url( 'options-general.php?page=npcink-cloud-addon' );
		}

		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $settings_url ),
				esc_html__( 'Settings', 'npcink-cloud-addon' )
			)
		);

		return $links;
	}
}

require_once __DIR__ . '/class-cloud-media-batch-transport.php';

add_action( 'plugins_loaded', 'npcink_cloud_addon_bootstrap', 20 );
add_action( 'admin_init', 'npcink_cloud_addon_maybe_dismiss_activation_notice' );
add_action( 'admin_notices', 'npcink_cloud_addon_render_activation_notice' );
add_filter( 'plugin_action_links_' . plugin_basename( NPCINK_CLOUD_ADDON_FILE ), 'npcink_cloud_addon_filter_plugin_action_links' );
