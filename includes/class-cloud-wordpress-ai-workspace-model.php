<?php
/** Bounded WordPress AI 1.6 read-only Workspace model. */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** Transport boundary for the optional, WordPress-owned public content projection. */
final class Npcink_Cloud_Workspace_Public_Reads {
	public const SEARCH = 'ai/search-content';
	public const BODY   = 'ai/read-content-bodies';

	public static function native( string $name ): bool {
		return self::SEARCH === $name || self::BODY === $name;
	}

	private static function policy(): ?object {
		$policy = apply_filters( 'npcink_workspace_public_read_policy', null );
		return is_object( $policy ) && is_callable( array( $policy, 'allows' ) ) && is_callable( array( $policy, 'project' ) ) ? $policy : null;
	}

	/** Older public-read policies accept only two bodies. */
	private static function limit( string $ability ): int {
		$policy = self::policy();
		if ( is_callable( array( $policy, 'max_posts' ) ) ) {
			return $policy->max_posts( $ability );
		}
		return self::SEARCH === $ability ? 5 : 2;
	}

	/** Narrow the upstream declaration instead of exposing editor-only options. */
	public static function declaration( string $ability, array $schema ): ?array {
		if ( ! self::native( $ability ) || ! self::policy() || ! is_array( $schema['properties'] ?? null ) ) {
			return null;
		}
		$properties = $schema['properties'];
		if ( self::SEARCH === $ability ) {
			$properties = array_intersect_key( $properties, array_flip( array( 'search', 'page', 'per_page', 'orderby', 'post_type' ) ) );
			$types = $properties['post_type']['items']['enum'] ?? null;
			if ( ! is_array( $types ) || ! in_array( 'post', $types, true ) || ! isset( $properties['per_page'] ) ) {
				return null;
			}
			$properties['post_type']['items']['enum'] = array_values( array_intersect( array( 'post', 'page' ), $types ) );
			$properties['post_type']['minItems'] = 1;
			$properties['per_page']['maximum'] = min( $properties['per_page']['maximum'] ?? PHP_INT_MAX, self::limit( $ability ) );
			$properties['per_page']['default'] = min( 5, $properties['per_page']['maximum'] );
			$description = 'Search published public posts and pages by keyword. Returns IDs, titles, links and optional literal matches from anonymous public text. A match is a fragment, not a full read. Use these IDs to read text in this turn.';
		} else {
			if ( ! is_array( $properties['ids'] ?? null ) ) {
				return null;
			}
			$properties = array( 'ids' => $properties['ids'] );
			$properties['ids']['maxItems'] = min( $properties['ids']['maxItems'] ?? PHP_INT_MAX, self::limit( $ability ) );
			unset( $properties['ids']['description'] );
			$description = 'Read public plain text for distinct IDs returned by search-content in this user turn. Check truncated before summarizing.';
		}
		$required = $schema['required'] ?? array();
		if ( ! is_array( $required ) ) {
			return null;
		}
		foreach ( $required as $field ) {
			if ( ! is_string( $field ) || ! isset( $properties[ $field ] ) ) {
				return null;
			}
		}
		$schema['properties'] = $properties;
		return array( $description, $schema );
	}

	/** Fill safe omissions before both batch validation and Core dispatch. */
	public static function prepare( array $calls, array $declared, int $search_default = 5 ): ?array {
		foreach ( $calls as $index => $call ) {
			if ( ! is_array( $call ) || ! is_string( $call['name'] ?? null ) || ! is_array( $call['arguments'] ?? null ) ) {
				return null;
			}
			$ability = $declared[ $call['name'] ] ?? '';
			if ( ! self::native( $ability ) ) {
				continue;
			}
			$args = $call['arguments'];
			if ( self::SEARCH === $ability ) {
				$args += array( 'post_type' => array( 'post', 'page' ), 'per_page' => $search_default );
			}
			if ( true !== self::policy()?->allows( $ability, $args ) ) {
				return null;
			}
			$calls[ $index ]['arguments'] = $args;
		}
		return $calls;
	}

	public static function project( string $ability, array $data ): ?array {
		$out = self::policy()?->project( $ability, $data );
		$key = self::SEARCH === $ability ? 'results' : 'posts';
		$fields = self::SEARCH === $ability ? array( 'id', 'title', 'link' ) : array( 'id', 'title', 'content', 'truncated' );
		if ( ! is_array( $out ) || ! is_array( $out[ $key ] ?? null ) || count( $out[ $key ] ) > self::limit( $ability ) ) {
			return null;
		}
		$rows = array();
		foreach ( $out[ $key ] as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['id'] ?? null ) || ! is_string( $row['title'] ?? null ) ) {
				return null;
			}
			if ( self::SEARCH === $ability ? ! is_string( $row['link'] ?? null ) : ( ! is_string( $row['content'] ?? null ) || ! is_bool( $row['truncated'] ?? null ) ) ) {
				return null;
			}
			$rows[] = array_intersect_key( $row, array_flip( $fields ) );
		}
		return array( $key => $rows );
	}

	/** Fit only projected bodies into the existing connector envelope, including history. */
	public static function fit_bodies( array $request ): array {
		$encoded = wp_json_encode( $request, JSON_UNESCAPED_UNICODE );
		$limit = Npcink_Cloud_Runtime_Request_Guards::WP_AI_SCENE_MAX_REQUEST_BYTES;
		if ( ! is_string( $encoded ) || strlen( $encoded ) <= $limit ) {
			return $request;
		}
		$messages = $request['operation_contract']['request']['messages'];
		$sizes = array();
		foreach ( $messages as $m => $message ) {
			foreach ( $message['parts'] as $p => $part ) {
				$result = $part['response']['wp_tool_result'] ?? null;
				if ( self::BODY !== ( $result['ability'] ?? null ) ) {
					continue;
				}
				foreach ( $result['data']['posts'] as $i => $post ) {
					$sizes[] = array( strlen( wp_json_encode( $post['content'], JSON_UNESCAPED_UNICODE ) ) - 2, $m, $p, $i );
				}
			}
		}
		// Short posts keep their full text; divide the rest among the remaining posts.
		sort( $sizes );
		$remaining = $limit - strlen( $encoded ) + array_sum( array_column( $sizes, 0 ) );
		foreach ( $sizes as $index => list( $size, $m, $p, $i ) ) {
			$budget = intdiv( max( 0, $remaining ), count( $sizes ) - $index );
			$remaining -= min( $size, $budget );
			if ( $size <= $budget ) {
				continue;
			}
			$post = &$messages[ $m ]['parts'][ $p ]['response']['wp_tool_result']['data']['posts'][ $i ];
			$post['content'] = self::prefix( $post['content'], $budget );
			$post['truncated'] = true;
			unset( $post );
		}
		$request['operation_contract']['request']['messages'] = $messages;
		return $request;
	}

	/** Measure JSON escaping as well as UTF-8 bytes. Never split a code point. */
	private static function prefix( string $text, int $budget ): string {
		$low = 0;
		$high = min( $budget, strlen( $text ) );
		while ( $low < $high ) {
			$mid = intdiv( $low + $high + 1, 2 );
			$end = $mid;
			while ( $end > 0 && isset( $text[ $end ] ) && ( ord( $text[ $end ] ) & 0xc0 ) === 0x80 ) {
				--$end;
			}
			if ( strlen( wp_json_encode( substr( $text, 0, $end ), JSON_UNESCAPED_UNICODE ) ) - 2 <= $budget ) {
				$low = $mid;
			} else {
				$high = $mid - 1;
			}
		}
		while ( $low > 0 && isset( $text[ $low ] ) && ( ord( $text[ $low ] ) & 0xc0 ) === 0x80 ) {
			--$low;
		}
		return substr( $text, 0, $low );
	}

}

/** Validate the entire reply before the WordPress resolver can see any call. */
final class Npcink_Cloud_Workspace_Batch {
	public const TOOLS = array(
		'ai/get-site-info',
		'npcink-workspace/list-posts', 'npcink-workspace/check-post', 'npcink-workspace/list-terms',
	);

	/** Keep the current tool chain intact. Never replay prior model output or tool results. */
	public static function turn_window( array $prompt, bool $allow_previous ): array {
		$current = null;
		$question = null;
		$previous = null;
		foreach ( array_values( $prompt ) as $index => $entry ) {
			if ( ! is_object( $entry ) || ! is_callable( array( $entry, 'getRole' ) ) || ! is_callable( array( $entry, 'getParts' ) ) ) {
				return array();
			}
			if ( ! $entry->getRole()->isUser() ) {
				continue;
			}
			$parts = $entry->getParts();
			if ( ! is_array( $parts ) || ! $parts ) {
				return array();
			}
			foreach ( $parts as $part ) {
				if ( ! is_object( $part ) || ! is_callable( array( $part, 'getText' ) ) ) {
					return array();
				}
				if ( null === $part->getText() ) {
					// A response with accompanying text still belongs to its call.
					continue 2;
				}
			}
			$current = $index;
			$previous = $question;
			$question = 1 === count( $parts ) && strlen( reset( $parts )->getText() ) <= 1024 ? $entry : null;
		}
		if ( null === $current ) {
			return array();
		}
		$window = array_slice( $prompt, $current );
		if ( $allow_previous && null !== $previous ) {
			array_unshift( $window, $previous );
		}
		return $window;
	}

	/** Each model message is one completed round, even with two parallel calls. */
	public static function bound_round( array $scene, int $limit ): array {
		if ( $limit < 1 ) {
			return $scene;
		}
		$round = 1 + count( array_keys( array_column( $scene['messages'], 'role' ), 'model', true ) );
		if ( $round >= $limit ) {
			$scene['final_answer'] = true;
			$scene['system_instruction'] .= "\nFinal round: answer now from existing evidence only. Cite available sources, distinguish candidates from read content and state any gaps. No further tools.";
		} else {
			$scene['system_instruction'] .= "\nUse at most two declared calls per round with JSON object arguments. Answer as soon as possible. Tool rounds left including this one: " . ( $limit - $round ) . '.';
		}
		return $scene;
	}

	/** Rebuild the transport DTO; never forward WP provenance, raw errors or extra fields. */
	public static function project( string $ability, $response, array $arguments = array() ): ?array {
		if ( ! is_array( $response ) || ! is_array( $response['wp_tool_result'] ?? null ) ) {
			return null;
		}
		$result = $response['wp_tool_result'];
		$data   = $result['data'] ?? null;
		if ( ! is_array( $data ) || ( $result['ability'] ?? null ) !== $ability || 'success' !== ( $result['status'] ?? null ) ) {
			return null;
		}
		$out = array();
		if ( Npcink_Cloud_Workspace_Public_Reads::native( $ability ) ) {
			// Bind each result to its own call ID, including parallel reads in the same turn.
			if ( Npcink_Cloud_Workspace_Public_Reads::BODY === $ability ) {
				if ( ! is_array( $arguments['ids'] ?? null ) || ! is_array( $data['posts'] ?? null ) ) {
					return null;
				}
				foreach ( $data['posts'] as $post ) {
					if ( ! is_array( $post ) || ! in_array( $post['id'] ?? null, $arguments['ids'], true ) ) {
						return null;
					}
				}
			}
			// A development host may add public candidates before the same turn-local policy rechecks every ID.
			if ( Npcink_Cloud_Workspace_Public_Reads::SEARCH === $ability && 'development' === wp_get_environment_type()
				&& is_array( $data['results'] ?? null ) && current_user_can( 'manage_options' )
				&& Npcink_Cloud_WordPress_AI_Connector::in_workspace_turn()
				&& array() === Npcink_Cloud_WordPress_AI_Workspace_Local_Config::transport() ) {
				$data['results'] = apply_filters( 'npcink_workspace_search_candidates', $data['results'], $arguments );
			}
			$out = Npcink_Cloud_Workspace_Public_Reads::project( $ability, $data );
			if ( Npcink_Cloud_Workspace_Public_Reads::SEARCH === $ability && 'development' === wp_get_environment_type()
				&& Npcink_Cloud_WordPress_AI_Connector::in_workspace_turn() && array() === Npcink_Cloud_WordPress_AI_Workspace_Local_Config::transport() && is_array( $out ) && is_string( $arguments['search'] ?? null ) ) {
				foreach ( $out['results'] as $i => $item ) {
					if ( $i >= 5 ) { break; }
					$match = apply_filters( 'npcink_workspace_public_match', null, $item['id'], $arguments['search'] );
					if ( is_string( $match ) && '' !== $match && strlen( $match ) <= 1152 ) {
						$out['results'][ $i ]['match'] = $match;
					}
				}
			}
		} elseif ( 'ai/get-site-info' === $ability ) {
			$zone = $data['timezone'] ?? null;
			if ( is_string( $zone ) && ( in_array( $zone, DateTimeZone::listIdentifiers(), true ) || preg_match( '/^[+-](?:(?:0[0-9]|1[0-3]):[0-5][0-9]|14:00)$/D', $zone ) ) ) {
				$out['timezone'] = $zone;
			}
			foreach ( array( 'wp_version', 'php_version' ) as $field ) {
				if ( is_string( $data[ $field ] ?? null ) && preg_match( '/^\d+(?:\.\d+){1,3}$/D', $data[ $field ] ) ) {
					$out[ $field ] = $data[ $field ];
				}
			}
		} elseif ( 'npcink-workspace/check-post' === $ability ) {
			foreach ( array( 'excerpt' => 'present', 'featured_media' => 'assigned', 'categories' => 'assigned' ) as $key => $field ) {
				if ( is_array( $data[ $key ] ?? null ) && is_bool( $data[ $key ][ $field ] ?? null ) ) {
					$out[ $key ] = array( $field => $data[ $key ][ $field ] );
				}
			}
		} elseif ( in_array( $ability, array( 'npcink-workspace/list-posts', 'npcink-workspace/list-terms' ), true ) && is_array( $data['items'] ?? null ) ) {
			if ( count( $data['items'] ) > 20 ) {
				return null;
			}
			$out['items'] = array();
			foreach ( array( 'page', 'total', 'truncated' ) as $field ) {
				$value = $data[ $field ] ?? null;
				if ( 'truncated' === $field ? is_bool( $value ) : is_int( $value ) ) {
					$out[ $field ] = $value;
				}
			}
			$fields = 'npcink-workspace/list-posts' === $ability ? array( 'reference', 'title', 'published', 'modified' ) : array( 'name', 'count' );
			foreach ( $data['items'] as $row ) {
				if ( ! is_array( $row ) ) {
					return null;
				}
				$item = array();
				foreach ( $fields as $field ) {
					$value = $row[ $field ] ?? null;
					if ( 'count' === $field ? ! is_int( $value ) : ( ! is_string( $value ) || strlen( $value ) > 2048 ) ) {
						return null;
					}
					$item[ $field ] = $value;
				}
				$out['items'][] = $item;
			}
		}
		return $out ? array( 'wp_tool_result' => array( 'ability' => $ability, 'status' => 'success', 'data' => $out ) ) : null;
	}

	public static function valid( array $calls, array $declared, array $seen, callable $lookup ): bool {
		if ( ! $calls || count( $calls ) > 2 || array_values( $calls ) !== $calls ) {
			return false;
		}
		foreach ( $calls as $call ) {
			if ( ! is_array( $call ) ) {
				return false;
			}
			$id   = $call['id'] ?? null;
			$name = $call['name'] ?? null;
			$args = $call['arguments'] ?? null;
			if ( ! is_string( $id ) || ! preg_match( '/^[a-zA-Z0-9_.:-]{1,128}$/D', $id ) || isset( $seen[ $id ] )
				|| ! is_string( $name ) || ! isset( $declared[ $name ] ) || ! is_array( $args )
				|| ( $args && array_values( $args ) === $args ) ) {
				return false;
			}
			$seen[ $id ] = true;
			$ability = $lookup( $declared[ $name ] );
			if ( ! is_callable( array( $ability, 'prepare_input' ) ) || ! is_callable( array( $ability, 'check_permissions' ) ) ) {
				return false;
			}
			// Match Core's empty-argument convention. Core rechecks on execution.
			$input = $ability->prepare_input( $args ?: null );
			if ( is_wp_error( $input ) || true !== $ability->check_permissions( $input ) ) {
				return false;
			}
		}
		return true;
	}
}

if ( interface_exists( 'WordPress\AiClient\Providers\Models\Contracts\ModelInterface' ) && interface_exists( 'WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface' ) && ! class_exists( 'Npcink_Cloud_WordPress_AI_Workspace_Model' ) ) {
	final class Npcink_Cloud_WordPress_AI_Workspace_Model extends Npcink_Cloud_WordPress_AI_Scene_Model implements \WordPress\AiClient\Providers\Models\Contracts\ModelInterface, \WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface {

		/**
		 * Returns metadata for the opt-in read-only Workspace connector.
		 *
		 * @return \WordPress\AiClient\Providers\Models\DTO\ModelMetadata
		 */
		public static function build_metadata(): \WordPress\AiClient\Providers\Models\DTO\ModelMetadata {
			return new \WordPress\AiClient\Providers\Models\DTO\ModelMetadata(
				Npcink_Cloud_WordPress_AI_Connector::WORKSPACE_MODEL_ID,
				'Npcink Cloud Workspace Read-only',
				array( \WordPress\AiClient\Providers\Models\Enums\CapabilityEnum::textGeneration(), \WordPress\AiClient\Providers\Models\Enums\CapabilityEnum::chatHistory() ),
				array(
					new \WordPress\AiClient\Providers\Models\DTO\SupportedOption( \WordPress\AiClient\Providers\Models\Enums\OptionEnum::inputModalities(), array( array( \WordPress\AiClient\Messages\Enums\ModalityEnum::text() ) ) ),
					new \WordPress\AiClient\Providers\Models\DTO\SupportedOption( \WordPress\AiClient\Providers\Models\Enums\OptionEnum::outputModalities(), array( array( \WordPress\AiClient\Messages\Enums\ModalityEnum::text() ) ) ),
					new \WordPress\AiClient\Providers\Models\DTO\SupportedOption( \WordPress\AiClient\Providers\Models\Enums\OptionEnum::functionDeclarations() ),
					new \WordPress\AiClient\Providers\Models\DTO\SupportedOption( \WordPress\AiClient\Providers\Models\Enums\OptionEnum::systemInstruction() ),
					new \WordPress\AiClient\Providers\Models\DTO\SupportedOption( \WordPress\AiClient\Providers\Models\Enums\OptionEnum::maxTokens() ),
				)
			);
		}
		public function generateTextResult( array $prompt ): \WordPress\AiClient\Results\DTO\GenerativeAiResult {
			Npcink_Cloud_WordPress_AI_Connector::record_cloud_run_id( '' );
			Npcink_Cloud_WordPress_AI_Connector::reset_runtime_failure_evidence();
			self::assert_connector_approved();
			$config = Npcink_Cloud_WordPress_AI_Workspace_Local_Config::transport();
			if ( null === $config || ( array() === $config && ! Npcink_Cloud_WordPress_AI_Connector::in_workspace_turn() ) ) { self::throw_user_facing( __( 'Workspace read-only request is not supported.', 'npcink-cloud-addon' ) ); }
			if ( null !== $this->config->getWebSearch() || count( $prompt ) < 1 || count( $prompt ) > 24 ) { self::throw_user_facing( __( 'Workspace read-only request is not supported.', 'npcink-cloud-addon' ) ); }
			$declared = array(); $tools = array(); $search_default = 5;
			foreach ( (array) $this->config->getFunctionDeclarations() as $declaration ) {
				$name = (string) $declaration->getName();
				if ( 0 !== strpos( $name, 'wpab__' ) ) { continue; }
				$ability = str_replace( '__', '/', substr( $name, 6 ) );
				if ( isset( $declared[ $name ] ) ) { continue; }
				$parameters = $declaration->getParameters();
				$description = (string) $declaration->getDescription();
				if ( 'ai/get-site-info' === $ability ) {
					$description = 'Returns the site timezone and, when authorized, WordPress and PHP versions only.';
				}
				if ( ! in_array( $ability, Npcink_Cloud_Workspace_Batch::TOOLS, true ) ) {
					$projected = is_array( $parameters ) ? Npcink_Cloud_Workspace_Public_Reads::declaration( $ability, $parameters ) : null;
					if ( ! $projected ) { continue; }
					list( $description, $parameters ) = $projected;
					if ( Npcink_Cloud_Workspace_Public_Reads::SEARCH === $ability ) { $search_default = $parameters['properties']['per_page']['default']; }
				}
				$declared[ $name ] = $ability;
				$tools[] = array( 'type' => 'function', 'name' => $name, 'description' => $description, 'parameters' => $parameters, 'annotations' => array( 'readonly' => true, 'destructive' => false, 'open_world' => false ) );
			}
			$messages = array(); $ids = array(); $call_names = array();
			$context = defined( 'NPCINK_WORKSPACE_PREVIOUS_QUESTION' ) && true === NPCINK_WORKSPACE_PREVIOUS_QUESTION;
			foreach ( Npcink_Cloud_Workspace_Batch::turn_window( $prompt, $context ) as $message ) {
				if ( ! method_exists( $message, 'getRole' ) ) { self::throw_user_facing( __( 'Workspace history is invalid.', 'npcink-cloud-addon' ) ); }
				$is_user = $message->getRole()->isUser();
				$parts = array();
				foreach ( $message->getParts() as $part ) {
					if ( ! is_object( $part ) ) { self::throw_user_facing( __( 'Workspace history is invalid.', 'npcink-cloud-addon' ) ); }
					$type = method_exists( $part, 'getType' ) ? $part->getType() : null;
					if ( null !== $part->getText() ) { $parts[] = array( 'type' => 'text', 'text' => $part->getText() ); continue; }
					if ( is_object( $part ) && null !== $type && $type->isFunctionCall() ) { $call = $part->getFunctionCall(); $id = (string) $call->getId(); $name = (string) $call->getName(); if ( '' === $id || ! isset( $declared[ $name ] ) || $is_user || isset( $call_names[ $id ] ) || count( $ids ) >= 2 ) { self::throw_user_facing( __( 'Workspace function call is invalid.', 'npcink-cloud-addon' ) ); } $args = is_array( $call->getArgs() ) ? $call->getArgs() : array(); if ( array() === $args ) { $args = (object) array(); } $ids[ $id ] = (array) $args; $call_names[ $id ] = $name; $parts[] = array( 'type' => 'function_call', 'id' => $id, 'name' => $name, 'arguments' => $args ); continue; }
					if ( is_object( $part ) && null !== $type && $type->isFunctionResponse() ) { $response = $part->getFunctionResponse(); $id = (string) $response->getId(); $name = (string) $response->getName(); if ( '' === $id || ! $is_user || ! isset( $ids[ $id ] ) || ! isset( $call_names[ $id ] ) || $name !== $call_names[ $id ] ) { self::throw_user_facing( __( 'Workspace function response is invalid.', 'npcink-cloud-addon' ) ); }
						$projected = Npcink_Cloud_Workspace_Batch::project( $declared[ $name ], $response->getResponse(), $ids[ $id ] );
						if ( null === $projected ) {
							self::throw_user_facing( __( 'Workspace function response is invalid.', 'npcink-cloud-addon' ) );
						}
						unset( $ids[ $id ] );
						$parts[] = array( 'type' => 'function_response', 'id' => $id, 'name' => $name, 'response' => $projected );
						continue;
					}
					self::throw_user_facing( __( 'Workspace history contains unsupported output.', 'npcink-cloud-addon' ) );
				}
				if ( array() === $parts ) { self::throw_user_facing( __( 'Workspace history contains an empty message.', 'npcink-cloud-addon' ) ); }
				$messages[] = array( 'role' => $is_user ? 'user' : 'model', 'parts' => $parts );
			}
			if ( ! $messages || $ids || ! $tools ) {
				self::throw_user_facing( __( 'Workspace history is invalid.', 'npcink-cloud-addon' ) );
			}
			$config = Npcink_Cloud_WordPress_AI_Workspace_Local_Config::transport();
			if ( null === $config || ( array() === $config && ! Npcink_Cloud_WordPress_AI_Connector::in_workspace_turn() ) ) { self::throw_user_facing( __( 'Workspace read-only request is not supported.', 'npcink-cloud-addon' ) ); }
			$client = new Npcink_Cloud_Runtime_Client( $config );
			$request = array( 'contract_version' => 'cloud_connector_runtime.v1', 'operation_contract' => array( 'contract_version' => 'wordpress_operation.v1', 'task' => 'workspace_readonly', 'request' => array( 'messages' => $messages, 'tools' => $tools, 'system_instruction' => (string) $this->config->getSystemInstruction(), 'max_tokens' => $this->config->getMaxTokens() ?? 16384 ) ), 'profile_id' => 'wp-ai.short-text', 'timeout_seconds' => 60, 'retention_ttl' => 0, 'retry_max' => 0 );
			if ( array() === $config && function_exists( 'apply_filters' ) ) {
				$request['operation_contract']['request'] = Npcink_Cloud_Workspace_Batch::bound_round(
					$request['operation_contract']['request'], (int) apply_filters( 'npcink_workspace_round_limit', 0 )
				);
				$status = apply_filters( 'npcink_workspace_search_status', '' );
				$notes = array(
					'unavailable' => 'At least one knowledge search was unavailable. Mention the limitation; keyword results alone cannot establish absence.',
					'degraded'    => 'Knowledge reranking failed. Mention that the original search order was used.',
					'available'   => 'Search includes public knowledge candidates. Verify factual claims against original articles.',
				);
				if ( is_string( $status ) && isset( $notes[ $status ] ) ) {
					$request['operation_contract']['request']['system_instruction'] .= "\n" . $notes[ $status ];
				}
			}
			$response = $client->execute_wordpress_ai_connector_runtime( Npcink_Cloud_Workspace_Public_Reads::fit_bodies( $request ), 'trace_wp_ai_workspace_' . wp_generate_uuid4(), 'wp_ai_workspace_' . wp_generate_uuid4() );
			if ( is_wp_error( $response ) ) { self::throw_user_facing( $response->get_error_message() ); }
			if ( ! is_array( $response['data'] ?? null ) || ! is_array( $response['data']['result'] ?? null ) || ! is_array( $response['data']['result']['output'] ?? null ) ) {
				self::throw_user_facing( __( 'Workspace function call response is invalid.', 'npcink-cloud-addon' ) );
			}
			$output = $response['data']['result']['output'];
			$parts  = array();
			$calls  = $output['function_calls'] ?? array();
			$text   = $output['output_text'] ?? null;
			if ( array_key_exists( 'function_calls', $output ) ) {
				if ( ! empty( $request['operation_contract']['request']['final_answer'] ) ) {
					self::throw_user_facing( __( 'Workspace function call response is invalid.', 'npcink-cloud-addon' ) );
				}
				$calls = is_array( $calls ) ? Npcink_Cloud_Workspace_Public_Reads::prepare( $calls, $declared, $search_default ) : null;
				if ( null !== $text || ! is_array( $calls ) || ! Npcink_Cloud_Workspace_Batch::valid( $calls, $declared, $call_names, 'wp_get_ability' ) ) {
					self::throw_user_facing( __( 'Workspace function call response is invalid.', 'npcink-cloud-addon' ) );
				}
				foreach ( $calls as $call ) {
					$parts[] = new \WordPress\AiClient\Messages\DTO\MessagePart(
						new \WordPress\AiClient\Tools\DTO\FunctionCall( $call['id'], $call['name'], $call['arguments'] )
					);
				}
			} elseif ( is_string( $text ) && '' !== trim( $text ) ) {
				$parts[] = new \WordPress\AiClient\Messages\DTO\MessagePart( trim( $text ) );
			} else {
				self::throw_user_facing( __( 'Workspace response must contain text or one or two read-only tool calls.', 'npcink-cloud-addon' ) );
			}
			Npcink_Cloud_WordPress_AI_Connector::record_cloud_run_id( (string) ( $response['data']['run_id'] ?? $response['run_id'] ?? '' ) );
			$reason = $calls ? \WordPress\AiClient\Results\Enums\FinishReasonEnum::toolCalls() : \WordPress\AiClient\Results\Enums\FinishReasonEnum::stop();
			return new \WordPress\AiClient\Results\DTO\GenerativeAiResult( wp_generate_uuid4(), array( new \WordPress\AiClient\Results\DTO\Candidate( new \WordPress\AiClient\Messages\DTO\ModelMessage( $parts ), $reason ) ), new \WordPress\AiClient\Results\DTO\TokenUsage( 0, 0, 0 ), $this->provider_metadata, $this->metadata );
		}
	}
}
