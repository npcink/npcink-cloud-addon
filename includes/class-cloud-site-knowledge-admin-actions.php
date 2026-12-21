<?php
/**
 * Site Knowledge administrator action results.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Npcink_Cloud_Site_Knowledge_Admin_Actions' ) ) {
	/**
	 * Maps administrator intent to the existing Site Knowledge change bridge.
	 */
	final class Npcink_Cloud_Site_Knowledge_Admin_Actions {
		/**
		 * Requests one bounded public-content refresh.
		 *
		 * @return array<string,mixed>
		 */
		public static function request_public_refresh(): array {
			if ( ! Npcink_Cloud_Addon_Settings::is_verified() ) {
				return self::result( false, 'not_verified', __( 'Connect this site first.', 'npcink-cloud-addon' ), 'refresh' );
			}
			if ( ! Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled() ) {
				return self::result( false, 'delivery_disabled', __( 'Site Knowledge delivery is disabled locally.', 'npcink-cloud-addon' ), 'refresh' );
			}

			$health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
			if ( ! empty( $health['maintenance_active'] ) ) {
				$scheduler_blocked = ! empty( $health['wp_cron_disabled'] ) || ! empty( $health['reconcile_overdue'] );
				$operation = (string) ( $health['maintenance_operation'] ?? '' );
				if ( $scheduler_blocked && in_array( $operation, array( 'start', 'rebuild' ), true ) && Npcink_Cloud_Site_Knowledge_Change_Bridge::reschedule_active_full_index_delivery() ) {
					return self::result( true, 'refresh_scheduled', __( 'Knowledge base recovery has been scheduled. The warning will clear after all public content has been delivered to Cloud.', 'npcink-cloud-addon' ), 'refresh' );
				}
				return self::result( true, 'refresh_in_progress', __( 'A knowledge base update is already in progress. No new request was started.', 'npcink-cloud-addon' ), 'refresh' );
			}
			if ( 0 < absint( $health['dropped_count'] ?? 0 ) || 'blocked' === (string) ( $health['maintenance_status'] ?? '' ) ) {
				// Recent-content refresh cannot recover dropped IDs. Reuse the
				// existing full public-content delivery without deleting the index.
				$result = self::request_index_operation( 'start' );
				$result['operation'] = 'refresh';
				if ( ! empty( $result['ok'] ) ) {
					$result['code'] = 'refresh_scheduled';
					$result['message'] = __( 'Knowledge base recovery has been scheduled. The warning will clear after all public content has been delivered to Cloud.', 'npcink-cloud-addon' );
				}
				return $result;
			}

			Npcink_Cloud_Site_Knowledge_Change_Bridge::buffer_recent_public_content();
			$status = Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
			if ( empty( $status['last_delivery_ok'] ) ) {
				$message = sanitize_text_field( (string) ( $status['last_delivery_error'] ?? '' ) );
				if ( function_exists( 'mb_substr' ) ) {
					$message = mb_substr( $message, 0, 200, 'UTF-8' );
				} else {
					// Multibyte-safe bound without mbstring via a UTF-8 regex slice.
					$matches = array();
					$message = 1 === preg_match( '/\A.{0,200}/us', $message, $matches ) ? (string) $matches[0] : '';
				}
				$error_code = sanitize_key( (string) ( $status['last_error_code'] ?? '' ) );
				if ( '' !== $message ) {
					if ( in_array( $error_code, array( 'delivery_failed_retry_scheduled', 'full_index_delivery_retry_scheduled' ), true ) ) {
						/* translators: %s: bounded delivery error detail from the last retry. */
						$framing = __( 'The knowledge base update could not be delivered and will be retried automatically. Detail: %s', 'npcink-cloud-addon' );
					} elseif ( in_array( $error_code, array( 'delivery_attempts_exhausted', 'full_index_delivery_blocked' ), true ) ) {
						/* translators: %s: bounded delivery error detail from the last retry. */
						$framing = __( 'The knowledge base update could not be delivered and automatic retries have stopped. Update the knowledge base again. Detail: %s', 'npcink-cloud-addon' );
					} else {
						/* translators: %s: bounded delivery error detail from the last retry. */
						$framing = __( 'The knowledge base update could not be delivered. Check Overview for the next step. Detail: %s', 'npcink-cloud-addon' );
					}
					$failure_message = sprintf( $framing, $message );
				} else {
					$failure_message = __( 'Site Knowledge refresh request failed.', 'npcink-cloud-addon' );
				}
				return self::result(
					false,
					'refresh_failed',
					$failure_message,
					'refresh',
					0,
					0,
					0,
					$error_code
				);
			}

			$sent_count = absint( $status['last_sent_count'] ?? 0 );
			if ( 0 === $sent_count ) {
				return self::result( true, 'refresh_no_changes', __( 'No pending public content changes were found. No content was sent to Cloud.', 'npcink-cloud-addon' ), 'refresh' );
			}
			return self::result(
				true,
				'refresh_requested',
				sprintf(
					/* translators: %d: sent public content count. */
					__( 'Site Knowledge refresh requested. Public content items sent: %d.', 'npcink-cloud-addon' ),
					$sent_count
				),
				'refresh',
				$sent_count
			);
		}

		/**
		 * Requests a refresh for one currently public article.
		 *
		 * @param int $post_id Public WordPress post id.
		 * @return array<string,mixed>
		 */
		public static function request_article_refresh( int $post_id ): array {
			if ( ! Npcink_Cloud_Addon_Settings::is_verified() ) {
				return self::result( false, 'not_verified', __( 'Connect this site first.', 'npcink-cloud-addon' ), 'article_refresh' );
			}
			if ( $post_id < 1 ) {
				return self::result( false, 'invalid_article', __( 'Choose a valid published article to refresh.', 'npcink-cloud-addon' ), 'article_refresh' );
			}

			$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( $post_id );
			if ( is_wp_error( $result ) ) {
				return self::result( false, 'article_refresh_failed', $result->get_error_message(), 'article_refresh', 0, 0, 0, sanitize_key( (string) $result->get_error_code() ) );
			}

			return self::result(
				true,
				'article_refresh_requested',
				__( 'Article refresh requested. Check its index status again after Cloud finishes processing.', 'npcink-cloud-addon' ),
				'article_refresh',
				1
			);
		}

		/**
		 * Requests one administrator index operation.
		 *
		 * @param string $operation Sanitized operation slug.
		 * @param string $confirmation Sanitized confirmation value.
		 * @return array<string,mixed>
		 */
		public static function request_index_operation( string $operation, string $confirmation = '' ): array {
			return self::index_operation( $operation, $confirmation, 0 );
		}

		private static function index_operation( string $operation, string $confirmation, int $priority_id ): array {
			if ( ! Npcink_Cloud_Addon_Settings::is_verified() ) {
				return self::result( false, 'not_verified', __( 'Connect this site first.', 'npcink-cloud-addon' ), $operation );
			}
			if ( ! in_array( $operation, array( 'start', 'rebuild', 'delete' ), true ) ) {
				return self::result( false, 'unsupported_operation', __( 'The requested Site Knowledge index action is not supported.', 'npcink-cloud-addon' ), $operation );
			}
			if ( in_array( $operation, array( 'rebuild', 'delete' ), true ) && strtoupper( $confirmation ) !== strtoupper( $operation ) ) {
				return self::result( false, 'confirmation_required', __( 'Type the confirmation word before running this Site Knowledge index action.', 'npcink-cloud-addon' ), $operation );
			}

			$status = $priority_id > 0 && 'start' === $operation
				? Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( $operation, $priority_id )
				: Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( $operation );
			if ( is_wp_error( $status ) ) {
				return self::result( false, 'bridge_error', $status->get_error_message(), $operation, 0, 0, 0, sanitize_key( (string) $status->get_error_code() ) );
			}

			$selected = is_array( $status ) ? absint( $status['last_index_action_selected_count'] ?? 0 ) : 0;
			$batch_count = is_array( $status ) ? absint( $status['last_index_action_batch_count'] ?? 0 ) : 0;
			switch ( $operation ) {
				case 'start':
					$code = 'indexing_scheduled';
					$message = __( 'Content changes are waiting to be sent automatically.', 'npcink-cloud-addon' );
					break;
				case 'rebuild':
					$code = 'rebuild_scheduled';
					$message = sprintf(
						/* translators: 1: public content item count, 2: bounded delivery batch count. */
						__( 'Site Knowledge rebuild delivery scheduled: %1$d public content items in %2$d batches.', 'npcink-cloud-addon' ),
						$selected,
						$batch_count
					);
					break;
				case 'delete':
					$code = 'delete_requested';
					$message = __( 'Site Knowledge index deletion requested. WordPress content was not changed.', 'npcink-cloud-addon' );
					$selected = 0;
					$batch_count = 0;
					break;
				default:
					$code = 'index_action_requested';
					$message = __( 'Site Knowledge index action requested.', 'npcink-cloud-addon' );
			}

			return self::result( true, $code, $message, $operation, 0, $selected, $batch_count );
		}

		/** Existing authorized admin-post handler delegates strict bounded parsing here. */
		public static function handle_index_request( array $request ): array {
			$action = is_string( $request['site_knowledge_index_action'] ?? null ) ? $request['site_knowledge_index_action'] : '';
			$confirmation = is_string( $request['site_knowledge_confirmation'] ?? null ) ? $request['site_knowledge_confirmation'] : '';
			if ( 'start' === $action ) {
				$first = $request['site_knowledge_first'] ?? '';
				$id = is_string( $first ) && (string) (int) $first === $first ? max( 0, (int) $first ) : 0;
				return self::index_operation( 'start', '', $id );
			}
			if ( ! in_array( $action, array( 'exclude', 'restore' ), true ) ) {
				return self::request_index_operation( $action, $confirmation );
			}
			if ( ! hash_equals( Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope(), ( is_string( $request['site_knowledge_scope'] ?? null ) ? $request['site_knowledge_scope'] : '' ) ) || ( 'exclude' === $action && '1' !== ( $request['site_knowledge_confirmed'] ?? null ) ) ) {
				return self::result( false, 'confirmation_required', __( 'Confirm the selected sources and current site before continuing.', 'npcink-cloud-addon' ), $action );
			}
			$values = $request['site_knowledge_sources'] ?? null;
			if ( ! is_array( $values ) || count( $values ) < 1 || count( $values ) > 100 || array_values( $values ) !== $values ) {
				return self::result( false, 'selection_invalid', __( 'Select between 1 and 100 public sources.', 'npcink-cloud-addon' ), $action );
			}
			$items = array();
			foreach ( $values as $value ) {
				if ( ! is_string( $value ) || ! preg_match( '/\A(post|page|media):([1-9][0-9]*)\z/', $value, $parts ) || strlen( $parts[2] ) > strlen( (string) PHP_INT_MAX ) || (string) (int) $parts[2] !== $parts[2] ) {
					return self::result( false, 'selection_invalid', __( 'Select between 1 and 100 public sources.', 'npcink-cloud-addon' ), $action );
				}
				$items[] = array( 'source_type' => $parts[1], 'source_id' => (int) $parts[2] );
			}
			$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( $action, $items );
			if ( is_wp_error( $result ) ) {
				return self::result( false, 'source_operation_blocked', $result->get_error_message(), $action, 0, 0, 0, $result->get_error_code() );
			}
			return self::result( true, 'source_operation_pending', __( 'Request saved. Sources stay excluded from automatic delivery while Cloud evidence is checked.', 'npcink-cloud-addon' ), $action, 0, (int) $result['selected_count'] );
		}

		/**
		 * Returns the fixed administrator action result shape.
		 *
		 * @return array<string,mixed>
		 */
		private static function result( bool $ok, string $code, string $message, string $operation, int $sent_count = 0, int $selected_count = 0, int $batch_count = 0, string $source_error_code = '' ): array {
			return array(
				'ok' => $ok,
				'code' => $code,
				'message' => $message,
				'operation' => $operation,
				'sent_count' => max( 0, $sent_count ),
				'selected_count' => max( 0, $selected_count ),
				'batch_count' => max( 0, $batch_count ),
				'source_error_code' => $source_error_code,
			);
		}
	}
}
