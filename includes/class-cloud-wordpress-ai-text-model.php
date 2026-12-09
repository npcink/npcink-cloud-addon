<?php
/**
 * Bounded text generation model for the WordPress AI PHP client.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if (
	interface_exists( 'WordPress\\AiClient\\Providers\\Models\\Contracts\\ModelInterface' )
	&& interface_exists( 'WordPress\\AiClient\\Providers\\Models\\TextGeneration\\Contracts\\TextGenerationModelInterface' )
	&& ! class_exists( 'Npcink_Cloud_WordPress_AI_Text_Model' )
) {
	/**
	 * Text model that forwards validated AI plugin ability calls to Cloud.
	 */
	final class Npcink_Cloud_WordPress_AI_Text_Model extends Npcink_Cloud_WordPress_AI_Scene_Model implements
		\WordPress\AiClient\Providers\Models\Contracts\ModelInterface,
		\WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface {

		private const RECEIPT_RECOVERY_TTL = 900;
		private const TEXT_RECOVERY_PENDING = 'cloud_wp_ai_text_recovery_pending';
		private const TEXT_RECOVERY_UNAVAILABLE = 'cloud_wp_ai_text_recovery_unavailable';

		/**
		 * Generates a text result through the bounded Cloud runtime seam.
		 *
		 * @param list<\WordPress\AiClient\Messages\DTO\Message> $prompt Prompt messages.
		 * @return \WordPress\AiClient\Results\DTO\GenerativeAiResult
		 */
		public function generateTextResult( array $prompt ): \WordPress\AiClient\Results\DTO\GenerativeAiResult {
			// Clear a prior ability's evidence before any validation or runtime call.
			// A failed request must never inherit the previous Cloud run ID.
			Npcink_Cloud_WordPress_AI_Connector::record_cloud_run_id( '' );
			Npcink_Cloud_WordPress_AI_Connector::reset_runtime_failure_evidence();
			$ability_context = Npcink_Cloud_WordPress_AI_Connector::consume_text_ability_context();
			self::assert_connector_approved();
			$ability_name = (string) ( $ability_context['ability_id'] ?? '' );
			if ( '' === $ability_name || 'ai/alt-text-generation' === $ability_name ) {
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'scene_not_supported', 'cloud_wp_ai_scene_not_supported' ) );
			}
			$context_input = is_array( $ability_context['input'] ?? null ) ? $ability_context['input'] : array();
			$standard = 'ai/editorial-notes' !== $ability_name;
			if ( $standard ) {
				self::assert_standard_text_ability_allowed( $ability_name );
			}
			$task = $standard ? 'text_generation' : 'editorial_notes';

			if ( 1 !== count( $prompt ) ) {
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'chat_history_not_supported', 'cloud_wp_ai_chat_history_not_supported' ) );
			}

			if ( null !== $this->config->getFunctionDeclarations() || null !== $this->config->getWebSearch() ) {
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'tools_not_supported', 'cloud_wp_ai_tools_not_supported' ) );
			}

			if ( $standard ) {
				foreach ( $prompt[0]->getParts() as $part ) {
					if ( null === $part->getText() || null !== $part->getFile() ) {
						self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'scene_not_supported', 'cloud_wp_ai_scene_not_supported' ) );
					}
				}
			}

			$text = $this->prompt_text( $prompt );
			if ( '' === $text ) {
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'scene_input_required', 'cloud_wp_ai_scene_input_required' ) );
			}
			$scene_input = $standard
				? $this->standard_text_request( $text )
				: $this->editorial_notes_request( $text, $context_input );

			$journey_input = $ability_name === (string) ( $ability_context['ability_id'] ?? '' )
				&& is_array( $ability_context['input'] ?? null )
				? $ability_context['input']
				: array();
			$journey_session_id = Npcink_Cloud_Customer_Journey::build_session_id( $task, $journey_input );
			Npcink_Cloud_Customer_Journey::capture_generation(
				$task,
				'started',
				$journey_session_id
			);

			$started = Npcink_Cloud_WordPress_AI_Connector::runtime_timer_start();
			$trace_id = 'trace_wp_ai_connector_' . wp_generate_uuid4();
			if ( $standard ) {
				$cache_key = $this->recovery_cache_key( 'text', array( $ability_name, $context_input, $scene_input ) );
				$response = $this->execute_with_receipt_recovery(
					$cache_key,
					$trace_id,
					static fn ( string $key ) => npcink_cloud_addon_execute_wordpress_ai_connector_runtime(
						array(
							'contract_version'   => 'cloud_connector_runtime.v1',
							'operation_contract' => array(
								'contract_version' => 'wordpress_operation.v1',
								'task'             => $task,
								'request'          => $scene_input,
							),
							'timeout_seconds'    => 60,
						),
						$trace_id,
						$key
					)
				);
			} else {
				$response = npcink_cloud_addon_execute_registered_ai_task_runtime( $ability_name, $scene_input, $trace_id, 'wp_ai_connector_' . wp_generate_uuid4() );
			}
			$duration_ms = Npcink_Cloud_WordPress_AI_Connector::runtime_timer_elapsed_ms( $started );
			$log_event = array(
					'type'                       => 'text',
					'operation'                  => 'npcink-cloud/connector-runtime',
					'task'                       => $task,
					'contract_version'           => 'cloud_connector_runtime.v1',
					'operation_contract_version' => 'wordpress_operation.v1',
					'response'                   => $response,
					'duration_ms'                => $duration_ms,
					'fallback_model_id'          => Npcink_Cloud_WordPress_AI_Connector::MODEL_ID,
				);

			if ( is_wp_error( $response ) ) {
				$error_code = sanitize_key( (string) $response->get_error_code() );
				$evidence = Npcink_Cloud_WordPress_AI_Connector::record_runtime_failure_from_wp_error( $response );
				$log_event['cloud_run_id'] = (string) ( $evidence['run_id'] ?? '' );
				Npcink_Cloud_WordPress_AI_Connector::maybe_log_wordpress_ai_request_evidence( $log_event );
				if ( self::TEXT_RECOVERY_PENDING === $error_code ) {
					self::throw_user_facing( $response->get_error_message() );
				}
				Npcink_Cloud_Customer_Journey::capture_generation_failure(
					$task,
					$journey_session_id,
					$duration_ms,
					$response->get_error_code()
				);
				if ( self::TEXT_RECOVERY_UNAVAILABLE === $error_code ) {
					self::throw_user_facing( $response->get_error_message() );
				}
				$cloud_code = $evidence['cloud_error_code'];
				$error_stage = $evidence['error_stage'];
				$diagnostic = '' !== $cloud_code ? $cloud_code : $error_code;
				if ( '' !== $error_stage && empty( $evidence['synthetic_error_stage'] ) ) {
					$diagnostic .= ':' . $error_stage;
				}
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_runtime_failure( $error_code, $diagnostic, (string) $response->get_error_message() ) );
			}

			$output_text = $this->extract_text( is_array( $response ) ? $response : array(), $task );
			if ( '' === $output_text ) {
				$cloud_run_id = Npcink_Cloud_WordPress_AI_Connector::cloud_run_id_from_response( $response );
				Npcink_Cloud_WordPress_AI_Connector::record_cloud_run_id( $cloud_run_id );
				$run_in_progress = Npcink_Cloud_WordPress_AI_Connector::response_indicates_in_progress_run( $response );
				Npcink_Cloud_WordPress_AI_Connector::record_runtime_failure_evidence( array(
					'run_id'         => $cloud_run_id,
					'error_stage'    => 'output_validation',
					'quality_reason' => $run_in_progress ? 'run_in_progress' : 'output_missing',
				) );
				$log_event['validation_error'] = new WP_Error(
					$run_in_progress ? 'cloud_wp_ai_run_in_progress' : 'cloud_wp_ai_output_missing',
					$run_in_progress ? 'Cloud run was still in progress.' : 'Cloud response did not include valid text output.'
				);
				Npcink_Cloud_WordPress_AI_Connector::maybe_log_wordpress_ai_request_evidence( $log_event );
				Npcink_Cloud_Customer_Journey::capture_generation_failure(
					$task,
					$journey_session_id,
					$duration_ms,
					$run_in_progress ? 'cloud_wp_ai_run_in_progress' : 'cloud_wp_ai_output_missing'
				);
				if ( $run_in_progress ) {
					self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'runtime_run_in_progress', 'cloud_wp_ai_run_in_progress' ) );
				}
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'output_missing', 'cloud_wp_ai_output_missing' ) );
			}

			Npcink_Cloud_WordPress_AI_Connector::maybe_log_wordpress_ai_request_evidence( $log_event );
			$cloud_run_id = Npcink_Cloud_WordPress_AI_Connector::cloud_run_id_from_response( $response );
			Npcink_Cloud_WordPress_AI_Connector::record_cloud_run_id( $cloud_run_id );
			$run_id = '' !== $cloud_run_id ? $cloud_run_id : wp_generate_uuid4();
			Npcink_Cloud_Customer_Journey::capture_generation(
				$task,
				'succeeded',
				$journey_session_id,
				$duration_ms,
				$run_id
			);
			if (
				class_exists( 'Npcink_Cloud_Editor_Assist_Quality' )
				&& $ability_name === (string) ( $ability_context['ability_id'] ?? '' )
				&& is_array( $ability_context['input'] ?? null )
			) {
				Npcink_Cloud_Editor_Assist_Quality::record_generation(
					$ability_name,
					$task,
					$ability_context['input'],
					$run_id,
					$output_text,
					$duration_ms,
					$journey_session_id
				);
			}

			return new \WordPress\AiClient\Results\DTO\GenerativeAiResult(
				$run_id,
				array(
					new \WordPress\AiClient\Results\DTO\Candidate(
						new \WordPress\AiClient\Messages\DTO\ModelMessage(
							array( new \WordPress\AiClient\Messages\DTO\MessagePart( $output_text ) )
						),
						\WordPress\AiClient\Results\Enums\FinishReasonEnum::stop()
					),
				),
				new \WordPress\AiClient\Results\DTO\TokenUsage( 0, 0, 0 ),
				$this->provider_metadata,
				$this->metadata,
				array(
					'contract_version' => 'cloud_connector_result.v1',
					'task'             => $task,
					'suggestion_only'  => true,
				)
			);
		}

		/**
		 * Enforce the pause before an opaque upstream prompt leaves WordPress.
		 */
		private static function assert_standard_text_ability_allowed( string $name ): void {
			if ( ! str_starts_with( $name, 'ai/' ) ) {
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'scene_not_supported', 'cloud_wp_ai_scene_not_supported' ) );
			}
			// Editorial notes still uses the legacy path: that path owns both review
			// type filtering and the result filter during the specialist pause.
			if ( Npcink_Cloud_Discoverability_Pause::is_task_paused( str_replace( '-', '_', substr( $name, 3 ) ) ) ) {
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'task_contract_rejected', 'cloud_feature_paused' ) );
			}
		}

		/** @return array<string,mixed> */
		private function standard_text_request( string $text ): array {
			if ( 1 < ( $this->config->getCandidateCount() ?? 1 ) ) {
				self::throw_user_facing( Npcink_Cloud_WordPress_AI_Connector::user_facing_connector_error( 'scene_not_supported', 'cloud_wp_ai_scene_not_supported' ) );
			}
			return array_filter(
				array(
					'source_text'        => $text,
					'system_instruction' => $this->config->getSystemInstruction(),
					'output_schema'      => $this->config->getOutputSchema(),
					'output_mime_type'   => $this->config->getOutputMimeType(),
					'max_tokens'         => $this->config->getMaxTokens(),
					'temperature'        => $this->config->getTemperature(),
				),
				static fn ( $value ) => null !== $value
			);
		}

		/**
		 * @param array<string,mixed> $context_input Validated local Ability input.
		 * @return array<string,mixed>
		 */
		private function editorial_notes_request( string $text, array $context_input ): array {
			$block_content = trim( (string) ( $context_input['block_content'] ?? '' ) );
			$review_types = is_array( $context_input['review_types'] ?? null ) ? $context_input['review_types'] : array();
			$instruction = trim( (string) ( $this->config->getSystemInstruction() ?? '' ) );
			return array(
				'prompt'             => trim( $text . ( '' !== $block_content ? "\n\nBlock content:\n" . $block_content : '' ) . ( ! empty( $review_types ) ? "\nReview types: " . implode( ', ', array_map( 'sanitize_key', $review_types ) ) : '' ) ),
				'review_types'       => $review_types,
				'response_format'   => 'json',
				'candidate_count'   => $this->config->getCandidateCount(),
				'max_tokens'        => $this->config->getMaxTokens(),
				'temperature'       => $this->config->getTemperature(),
				'scene_gate'        => array( 'source' => 'wordpress_ai_plugin_ability', 'task' => 'editorial_notes' ),
			) + ( '' !== $instruction ? array( 'system_instruction' => $instruction ) : array() );
		}

		/** @param list<mixed> $input_scope In-memory fingerprint inputs only; never stored as content. */
		private function recovery_cache_key( string $kind, array $input_scope ): string {
			$user_id = get_current_user_id();
			$settings = Npcink_Cloud_Addon_Settings::get_settings();
			$scope = wp_json_encode( array_merge( array( $settings['base_url'] ?? '', $settings['site_id'] ?? '', $settings['key_id'] ?? '', $user_id ), $input_scope ) );
			return $user_id > 0 && is_string( $scope ) ? 'npcink_cloud_' . $kind . '_recovery_' . hash_hmac( 'sha256', $scope, wp_salt( 'auth' ) ) : '';
		}

		/**
		 * Stores only the original idempotency key and never replays during recovery.
		 *
		 * @param callable(string): (array<string,mixed>|\WP_Error) $dispatch Dispatch for a fresh request.
		 * @return array<string,mixed>|\WP_Error
		 */
		private function execute_with_receipt_recovery( string $cache_key, string $trace_id, callable $dispatch ) {
			$pending_key = '' !== $cache_key ? get_transient( $cache_key ) : false;
			if ( is_string( $pending_key ) && '' !== $pending_key ) {
				return $this->recover_text_result( $cache_key, $pending_key, $trace_id );
			}

			$key = 'wp_ai_connector_' . wp_generate_uuid4();
			$response = $dispatch( $key );
			if ( '' !== $cache_key ) {
				$data = is_wp_error( $response ) ? $response->get_error_data() : null;
				$unconfirmed = ( is_array( $data ) && ! empty( $data['dispatch_unconfirmed'] ) )
					|| ( is_wp_error( $response )
						? in_array( $response->get_error_code(), array( 'cloud_runtime_response_invalid', 'cloud_runtime_response_too_large' ), true )
						: in_array( $response['data']['status'] ?? $response['status'] ?? '', array( 'submitted', 'queued', 'running' ), true ) );
				if ( $unconfirmed && set_transient( $cache_key, $key, self::RECEIPT_RECOVERY_TTL ) ) {
					return $this->text_recovery_pending( Npcink_Cloud_WordPress_AI_Connector::cloud_run_id_from_response( $response ) );
				}
			}
			return $response;
		}

		/**
		 * Reads only the original receipt/result; missing is not permission to replay.
		 *
		 * @param string $cache_key Local transient key.
		 * @param string $key Original idempotency key.
		 * @param string $trace_id Request trace.
		 * @return array<string,mixed>|\WP_Error
		 */
		private function recover_text_result( string $cache_key, string $key, string $trace_id ) {
			$client = Npcink_Cloud_Runtime_Client_Factory::configured();
			$receipt = $client ? $client->get_run_by_idempotency( $key, $trace_id ) : null;
			$data = is_array( $receipt ) && is_array( $receipt['data'] ?? null ) ? $receipt['data'] : array();
			$run_id = is_string( $data['run_id'] ?? null ) ? $data['run_id'] : '';
			if ( '' === $run_id || $key !== ( $data['idempotency_key'] ?? null ) ) {
				return $this->text_recovery_pending();
			}

			if ( in_array( $data['status'] ?? null, array( 'failed', 'canceled' ), true ) ) {
				delete_transient( $cache_key );
				return new \WP_Error( 'cloud_runtime_request_failed', '', array(
					'cloud_error_code' => $data['error_code'] ?? '',
					'cloud_error_data' => array( 'run_id' => $run_id, 'error_stage' => $data['error_stage'] ?? '' ),
				) );
			}
			if ( $client && 'succeeded' === ( $data['status'] ?? null ) ) {
				$result = $client->get_run_result( $run_id, $trace_id );
				$error_data = is_wp_error( $result ) ? $result->get_error_data() : null;
				if ( ( is_array( $error_data ) && in_array( $error_data['cloud_error_code'] ?? null, array( 'runtime.result_not_ready', 'runtime.result_expired' ), true ) )
					|| ( is_array( $result ) && $run_id === ( $result['data']['run_id'] ?? null )
						&& 'succeeded' === ( $result['data']['status'] ?? null ) && 'omitted' === ( $result['data']['result']['output']['status'] ?? null ) ) ) {
					// The successful run is already terminal: no retained result will arrive.
					delete_transient( $cache_key );
					return new \WP_Error(
						self::TEXT_RECOVERY_UNAVAILABLE,
						__( 'The earlier AI result is no longer available. Start a new request to continue.', 'npcink-cloud-addon' ),
						array( 'cloud_error_data' => array( 'run_id' => $run_id ) )
					);
				}
				if ( is_array( $result ) && $run_id === ( $result['data']['run_id'] ?? null )
					&& 'succeeded' === ( $result['data']['status'] ?? null ) && '' !== $this->extract_text( $result, 'text_generation' ) ) {
					delete_transient( $cache_key );
					return $result;
				}
			}
			return $this->text_recovery_pending( $run_id );
		}

		/** Returns a nonterminal notice without exposing the idempotency key. */
		private function text_recovery_pending( string $run_id = '' ): \WP_Error {
			return new \WP_Error(
				self::TEXT_RECOVERY_PENDING,
				__( 'The AI result is not available yet. Wait a moment, then try again with the same input to check the original request.', 'npcink-cloud-addon' ),
				array( 'cloud_error_data' => array( 'run_id' => $run_id ) )
			);
		}

	}
}
