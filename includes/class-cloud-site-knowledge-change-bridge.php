<?php
/**
 * Site Knowledge public content change bridge.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Npcink_Cloud_Site_Knowledge_Change_Bridge' ) ) {
	/**
	 * Notifies Cloud Site Knowledge about bounded public content changes.
	 */
	final class Npcink_Cloud_Site_Knowledge_Change_Bridge {
		public const BUFFER_OPTION = 'npcink_cloud_addon_site_knowledge_change_buffer';
		public const STATUS_OPTION = 'npcink_cloud_addon_site_knowledge_change_status';
		public const MAINTENANCE_OPTION = 'npcink_cloud_addon_site_knowledge_maintenance_cursor';
		public const RECONCILIATION_OPTION = 'npcink_cloud_addon_site_knowledge_reconciliation_cursor';
		public const FLUSH_HOOK = 'npcink_cloud_addon_flush_site_knowledge_changes';
		public const RECONCILE_HOOK = 'npcink_cloud_addon_reconcile_site_knowledge_changes';

		private const ARTICLE_CHANGE = 'native_article_change.v1';
		private const STATUS_CONTRACT = 'site_knowledge_change_bridge_status.v1';
		private const HEALTH_DETAIL_CONTRACT = 'site_knowledge_bridge_health.v1';
		private const DEFAULT_POST_TYPES = array( 'post', 'page' );
		private const MAX_BUFFER_ITEMS = 500;
		private const MAX_BATCH_ITEMS = 25;
		private const BACKGROUND_ITEMS = 4;
		private const BATCH_PAUSE = 60;
		private const IMAGE_TYPES = array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif' );
		private const MAX_COMMENT_CHANGES = 200;
		private const DEBOUNCE_SECONDS = 180;
		private const RETRY_SECONDS = 300;
			private const MAX_DELIVERY_ATTEMPTS = 3;
			private const MAX_RUN_POLLS = 120;
			private const RECONCILE_POSTS = 50;
			private const MANUAL_INDEX_POSTS = 200;
			private const MANUAL_MAX_POSTS = 10000;
			private const MAX_DOCUMENT_CHARS = 1800;
		private const MAX_POST_TEXT_BYTES = 48000;
		private const MAX_ARTICLE_BODY_CHARS = 49500;
		private const MAX_TAXONOMY_TERMS = 10;
		private const MAX_DELIVERY_SCOPES = 8;
		/** @var array<int,array{post_id:int,approved:bool}> */
		private static array $removed_comment_context = array();
		/**
		 * Post documents memoized for the duration of one delivery run, so the
		 * pre-send fingerprint and the sent payload share one build. Cleared at
		 * delivery entry points and before post-send freshness verification.
		 *
		 * @var array<int,array<string,mixed>>
		 */
		private static array $post_document_memo = array();
		private static array $guest_media = array();
		private static bool $guest_pressure = false;
		private static bool $single_page_window = false;

		/**
		 * Registers content change hooks and delivery cron hooks.
		 *
		 * @return void
		 */
		public static function register(): void {
			if ( isset( $_SERVER['HTTP_X_NPCINK_GUEST_BODY'] ) ) { add_action( 'template_redirect', array( __CLASS__, 'mark_guest_body' ) ); }
			add_action( 'transition_post_status', array( __CLASS__, 'handle_post_status_transition' ), 10, 3 );
			add_action( 'post_updated', array( __CLASS__, 'handle_password_added' ), 10, 3 );
			add_action( 'save_post', array( __CLASS__, 'handle_saved_post' ), 20, 2 );
			add_action( 'after_delete_post', array( __CLASS__, 'handle_deleted_post' ), 10, 2 );
			add_action( 'deleted_post', array( __CLASS__, 'handle_deleted_attachment' ), 10, 2 );
			add_action( 'transition_comment_status', array( __CLASS__, 'handle_comment_status_transition' ), 10, 3 );
			add_action( 'comment_post', array( __CLASS__, 'handle_comment_posted' ), 20, 3 );
			add_action( 'edit_comment', array( __CLASS__, 'handle_edited_comment' ), 20, 2 );
			add_action( 'trash_comment', array( __CLASS__, 'capture_comment_removal_context' ), 5, 1 );
			add_action( 'delete_comment', array( __CLASS__, 'capture_comment_removal_context' ), 5, 1 );
			add_action( 'trashed_comment', array( __CLASS__, 'handle_removed_comment' ), 10, 1 );
			add_action( 'deleted_comment', array( __CLASS__, 'handle_removed_comment' ), 10, 1 );
			add_action( self::FLUSH_HOOK, array( __CLASS__, 'flush_buffer' ) );
			add_action( self::RECONCILE_HOOK, array( __CLASS__, 'buffer_recent_public_content' ) );
			add_action( 'npcink_cloud_site_knowledge_status_refreshed', array( __CLASS__, 'maybe_schedule_automatic_rebuild' ) );

			add_action( 'add_attachment', array( __CLASS__, 'handle_attachment_change' ) );
			add_action( 'edit_attachment', array( __CLASS__, 'handle_attachment_change' ) );
			add_action( 'updated_post_meta', array( __CLASS__, 'handle_attachment_meta_change' ), 10, 3 );
			add_action( 'added_post_meta', array( __CLASS__, 'handle_attachment_meta_change' ), 10, 3 );
			add_action( 'deleted_post_meta', array( __CLASS__, 'handle_attachment_meta_change' ), 10, 3 );
			self::sync_schedule();
		}

		/**
		 * Returns whether the bridge can deliver through verified Cloud settings.
		 *
		 * @return bool
		 */
		public static function is_enabled(): bool {
			return Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled();
		}

		/**
		 * Returns local bridge status for other plugins.
		 *
		 * @return array<string,mixed>
		 */
		public static function health_snapshot(): array {
			$buffer = self::get_buffer();
			$status = self::get_status();
			$media_pending = false;
			$media_error = (string) ( $status['media_reconcile_error'] ?? '' );
			foreach ( self::source_lifecycle_summary()['operations'] as $op ) {
				if ( 'withdraw_media' !== $op['action'] || 'completed' === $op['status'] ) { continue; }
				$media_pending = true;
				if ( 'blocked' === $op['status'] ) { $media_error = 'media_withdrawal_blocked'; break; }
				if ( str_starts_with( (string) ( $op['reason'] ?? '' ), 'cloud_' ) ) { $media_error = $op['reason']; }
			}
			// Project cleanup failures without rewriting article delivery evidence or counters.
			if ( '' !== $media_error && empty( $status['last_delivery_error'] ) ) {
				$status = array_merge( $status, array( 'last_delivery_ok' => false, 'last_error_code' => $media_error, 'last_delivery_error' => __( 'Site Knowledge delete cleanup is waiting for a local retry.', 'npcink-cloud-addon' ) ) );
			}
			$maintenance = self::get_maintenance_cursor();
			$next_flush = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( self::FLUSH_HOOK ) : false;
			$next_reconcile = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( self::RECONCILE_HOOK ) : false;
			$reconcile_overdue = false !== $next_reconcile && (int) $next_reconcile < ( time() - ( 2 * HOUR_IN_SECONDS ) );
			$configured = Npcink_Cloud_Addon_Settings::is_configured();
			$verified = Npcink_Cloud_Addon_Settings::is_verified();
			$delivery_enabled = self::is_enabled();
			$buffer_count = count( $buffer['post_ids'] );
			$last_success_at = ! empty( $status['last_delivery_ok'] ) ? sanitize_text_field( (string) ( $status['last_delivered_at'] ?? '' ) ) : '';
			$has_error = '' !== $media_error || empty( $status['last_delivery_ok'] ) && ( '' !== (string) ( $status['last_delivery_error'] ?? '' ) || '' !== (string) ( $status['last_error_code'] ?? '' ) );
			$full_index_active = self::is_active_full_index_delivery( $maintenance );
			$bridge_status = ! $configured ? 'not_configured' : ( ! $verified ? 'unverified' : ( ! $delivery_enabled ? 'disabled' : ( $has_error ? 'error' : ( $buffer_count > 0 || $full_index_active || $media_pending ? 'queued' : 'idle' ) ) ) );

			return array(
				'owner' => 'cloud_addon',
				'mode' => 'site_knowledge_change_bridge',
				'status_contract' => self::STATUS_CONTRACT,
				'preferred_status_field' => 'change_bridge',
				'preferred_count_field' => 'buffer_count',
				'health_detail_version' => self::HEALTH_DETAIL_CONTRACT,
				'enabled' => $delivery_enabled,
				'delivery_enabled' => $delivery_enabled,
				'configured' => $configured,
				'verified' => $verified,
				'status' => $bridge_status,
				'buffer_count' => $buffer_count,
				'buffer_semantics' => 'bounded_delivery_buffer',
				'buffer_truth' => 'local_delivery_durability_only',
				'delivery_attempts' => absint( $buffer['attempts'] ?? 0 ),
				'max_buffer_items' => self::MAX_BUFFER_ITEMS,
				'batch_size' => self::BACKGROUND_ITEMS,
				'max_delivery_attempts' => self::MAX_DELIVERY_ATTEMPTS,
				'max_run_polls' => self::MAX_RUN_POLLS,
				'last_delivery_ok' => ! empty( $status['last_delivery_ok'] ),
				'last_delivered_at' => sanitize_text_field( (string) ( $status['last_delivered_at'] ?? '' ) ),
				'last_delivery_at' => sanitize_text_field( (string) ( $status['last_delivered_at'] ?? '' ) ),
				'last_success_at' => $last_success_at,
				'last_delivery_error' => sanitize_text_field( (string) ( $status['last_delivery_error'] ?? '' ) ),
				'last_error_code' => sanitize_key( (string) ( $status['last_error_code'] ?? '' ) ),
				'last_error_at' => sanitize_text_field( (string) ( $status['last_error_at'] ?? '' ) ),
				'last_changed_at' => sanitize_text_field( (string) ( $status['last_changed_at'] ?? '' ) ),
				'last_post_id' => absint( $status['last_post_id'] ?? 0 ),
				'last_sent_count' => absint( $status['last_sent_count'] ?? 0 ),
					'total_sent' => absint( $status['total_sent'] ?? 0 ),
					'dropped_count' => absint( $status['dropped_count'] ?? 0 ),
					'last_dropped_at' => sanitize_text_field( (string) ( $status['last_dropped_at'] ?? '' ) ),
				'last_index_action' => sanitize_key( (string) ( $status['last_index_action'] ?? '' ) ),
				'last_index_action_at' => sanitize_text_field( (string) ( $status['last_index_action_at'] ?? '' ) ),
				'last_index_action_status' => sanitize_key( (string) ( $status['last_index_action_status'] ?? '' ) ),
				'last_index_action_selected_count' => absint( $status['last_index_action_selected_count'] ?? 0 ),
				'last_index_action_sent_count' => absint( $status['last_index_action_sent_count'] ?? 0 ),
				'last_index_action_batch_count' => absint( $status['last_index_action_batch_count'] ?? 0 ),
				'index_pause' => sanitize_key( (string) ( $maintenance['pause_reason'] ?? '' ) ),
				'maintenance_status' => sanitize_key( (string) ( $maintenance['status'] ?? 'idle' ) ),
				'maintenance_operation' => sanitize_key( (string) ( $maintenance['operation'] ?? '' ) ),
				'maintenance_active' => $full_index_active,
				'manual_delivery' => isset( $maintenance['planned_items'] ),
				'maintenance_completed_batches' => absint( $maintenance['next_batch'] ?? 0 ),
				'maintenance_total_batches' => absint( $maintenance['batch_count'] ?? 0 ),
				'next_flush_at' => false === $next_flush ? '' : gmdate( 'c', (int) $next_flush ),
				'next_reconcile_at' => false === $next_reconcile ? '' : gmdate( 'c', (int) $next_reconcile ),
				'reconcile_overdue' => $reconcile_overdue,
				'last_reconciled_at' => sanitize_text_field( (string) ( $status['last_reconciled_at'] ?? '' ) ),
				'media_cleanup_pending' => $media_pending,
				'media_cleanup_error' => sanitize_key( $media_error ),
				'media_reconcile_error' => sanitize_key( (string) ( $status['media_reconcile_error'] ?? '' ) ),
				'last_media_reconciled_at' => sanitize_text_field( (string) ( $status['last_media_reconciled_at'] ?? '' ) ),
				'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'cron_command' => 'wp cron event run ' . self::FLUSH_HOOK,
				'wp_cli_command' => 'wp cron event run ' . self::FLUSH_HOOK,
				'write_posture' => 'suggestion_only',
				'cloud_runtime_contract' => 'site_knowledge_sync.v1',
				'transport_owner' => 'cloud_addon',
				'delivery_truth_owner' => 'cloud_addon',
				'index_execution_owner' => 'cloud_service',
				'index_lifecycle_owner' => 'cloud_service',
				'freshness_policy_owner' => 'cloud_service',
				'diagnostics_detail_owner' => 'cloud_service',
				'ownership' => array(
					'source_content_owner' => 'local_wordpress_host',
					'delivery_bridge_owner' => 'cloud_addon',
					'index_execution_owner' => 'cloud_service',
					'index_lifecycle_owner' => 'cloud_service',
					'freshness_policy_owner' => 'cloud_service',
					'diagnostics_detail_owner' => 'cloud_service',
					'vector_storage_owner' => 'cloud_service',
					'embedding_execution_owner' => 'cloud_service',
					'approval_owner' => 'local_wordpress_host',
					'final_write_owner' => 'local_wordpress_host',
					'wordpress_write_owner' => 'local_wordpress_host',
				),
				'truth_boundaries' => array(
					'cloud_is_index_truth' => true,
					'cloud_is_freshness_truth' => true,
					'cloud_is_diagnostics_truth' => true,
					'cloud_is_wordpress_control_plane' => false,
					'cloud_creates_wordpress_writes' => false,
					'cloud_owns_local_approval' => false,
					'cloud_owns_ability_registry' => false,
					'cloud_owns_workflow_registry' => false,
				),
				'legacy_toolbox_fallback' => false,
				'scheduler_truth' => false,
				'workflow_truth' => false,
				'wordpress_write_included' => false,
			);
		}

		/**
		 * Deletes addon-owned Site Knowledge bridge state.
		 *
		 * @return void
		 */
		public static function delete_data(): void {
			delete_option( self::BUFFER_OPTION );
			delete_option( self::STATUS_OPTION );
			if ( empty( self::delivery_state()['_lifecycle'] ) ) {
				delete_option( self::MAINTENANCE_OPTION );
			}
			delete_option( self::RECONCILIATION_OPTION );
			wp_clear_scheduled_hook( self::FLUSH_HOOK );
			wp_clear_scheduled_hook( self::FLUSH_HOOK, array( self::ARTICLE_CHANGE ) );
			wp_clear_scheduled_hook( self::RECONCILE_HOOK );
		}

		/**
		 * Handles post status changes.
		 *
		 * @param string $new_status New status.
		 * @param string $old_status Old status.
		 * @param mixed  $post Post object.
		 * @return void
		 */
		public static function handle_post_status_transition( string $new_status, string $old_status, $post ): void {
			$post_id = self::post_id_from_value( $post );
			$post_type = is_object( $post ) ? (string) ( $post->post_type ?? '' ) : '';
			$post_password = is_object( $post ) ? (string) ( $post->post_password ?? '' ) : '';
			$was_public = self::is_public_post( (object) array( 'ID' => $post_id, 'post_type' => $post_type, 'post_status' => $old_status, 'post_password' => $post_password ) );
			$is_public = self::is_public_post( (object) array( 'ID' => $post_id, 'post_type' => $post_type, 'post_status' => $new_status, 'post_password' => $post_password ) );
			if ( $was_public && ! $is_public ) {
				self::mark_article( $post_id, $post, true );
			}
			if ( $post_id <= 0 ) {
				return;
			}

			if ( ( $was_public && ! $is_public ) || ( $is_public && in_array( $post_type, self::DEFAULT_POST_TYPES, true ) ) ) {
				self::buffer_post_ids( array( $post_id ) );
			}
		}

		/**
		 * Status transitions only expose the new password. Queue the formerly
		 * public ID; flush rechecks visibility in case the change was reversed.
		 *
		 * @param int     $post_id Post ID.
		 * @param WP_Post $after   Updated post.
		 * @param WP_Post $before  Previous post.
		 */
		public static function handle_password_added( int $post_id, $after, $before ): void {
			if ( $post_id === self::post_id_from_value( $before ) && $post_id === self::post_id_from_value( $after )
				&& self::is_public_post( $before )
				&& ( '' !== $after->post_password || ( 'post' === $before->post_type && 'post' !== $after->post_type ) ) ) {
				self::mark_article( $post_id, $before, true );
				self::buffer_post_ids( array( $post_id ) );
			}
		}

		/**
		 * Handles saved public posts and pages.
		 *
		 * @param int   $post_id Post id.
		 * @param mixed $post Post object.
		 * @return void
		 */
		public static function handle_saved_post( int $post_id, $post ): void {
			if ( self::is_public_post( $post ) && in_array( $post->post_type, self::DEFAULT_POST_TYPES, true ) ) {
				self::mark_article( $post_id, $post, false );
				self::buffer_post_ids( array( $post_id ) );
			}
		}

		/** A separate cron argument never drains the legacy post/comment buffer. */
		private static function articles_enabled(): bool {
			return in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
				&& self::lifecycle_scope() === get_option( 'npcink_cloud_native_article_scope', '' )
				&& self::is_enabled() && in_array( 'post', self::post_types(), true );
		}

		/** Wait for core to clear the post cache before either channel can consume the removal. */
		public static function handle_deleted_post( int $id, $post = null ): void {
			if ( $id !== self::post_id_from_value( $post ) || ! self::is_public_post( $post ) ) {
				return;
			}
			self::mark_article( $id, $post, true );
			// get_post() no longer supplies the type for the ordinary source guard.
			if ( ! isset( self::source_lifecycle_summary()['items'][ $post->post_type . ':' . $id ] ) ) {
				self::buffer_post_ids( array( $id ) );
			}
		}

		private static function article_scope(): array {
			return self::delivery_state()['_lifecycle']['scopes'][ self::lifecycle_scope() ] ?? array();
		}

		private static function schedule_articles( int $delay = 30 ): void {
			if ( self::articles_enabled() && self::ready_articles() ) {
				self::schedule_flush( $delay, array( self::ARTICLE_CHANGE ) );
			}
		}

		private static function mark_article( int $id, $post, bool $withdraw ): void {
			if ( $id < 1 || $id !== self::post_id_from_value( $post ) || 'post' !== ( $post->post_type ?? '' ) || ! self::articles_enabled() ) {
				return;
			}
			$marker = array( 'key' => 'article_' . wp_generate_uuid4(), 'withdraw' => $withdraw, 'polls' => 0 );
			if ( ! self::store_article( $id, null, $marker ) ) {
				self::record_dropped_changes( 1 );
			}
			self::schedule_articles( $withdraw ? 1 : 30 );
		}

		/** Only a new edit may replace another revision. Rotate unfinished IDs. */
		private static function store_article( int $id, ?array $expected, ?array $marker ): bool {
			$namespace = self::lifecycle_scope();
			for ( $i = 0; $i < 4; ++$i ) {
				$before = self::delivery_state();
				$next = self::make_room_for_scope( $before, $namespace );
				if ( null === $next ) { return false; }
				$scope = $before['_lifecycle']['scopes'][ $namespace ] ?? array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $before['_lifecycle']['coverage_started_without_credentials'] ) );
				if ( null !== $expected && $expected !== ( $scope['articles'][ $id ] ?? null ) ) { return false; }
				$old = $scope['articles'][ $id ]['key'] ?? '';
				if ( $old !== ( $marker['key'] ?? '' ) && $old !== ( $before['_lifecycle']['owner']['key'] ?? '' )
					&& 'article' === ( $scope['dispatches'][ $old ]['purpose'] ?? '' ) ) {
					// Article dispatches are never generic source-operation witnesses.
					unset( $scope['dispatches'][ $old ] );
				}
				unset( $scope['articles'][ $id ] );
				if ( null !== $marker ) {
					if ( count( $scope['articles'] ?? array() ) >= self::MAX_BUFFER_ITEMS ) {
						// Reclaim only inactive uploads. Never evict an in-flight writer or removal.
						foreach ( $scope['articles'] as $other => $stale ) {
							if ( $stale['withdraw'] || ( empty( $stale['failed'] ) && $stale['polls'] < self::MAX_RUN_POLLS )
								|| $stale['key'] === ( $before['_lifecycle']['owner']['key'] ?? '' ) ) { continue; }
							unset( $scope['articles'][ $other ], $scope['dispatches'][ $stale['key'] ] );
							$scope['retired_uploads'] = ( $scope['retired_uploads'] ?? 0 ) + 1;
							break;
						}
						if ( count( $scope['articles'] ) >= self::MAX_BUFFER_ITEMS ) { return false; }
					}
					// Allocate with the marker CAS, not at delivery. An HTTP retry keeps its revision.
					if ( $old !== $marker['key'] ) {
						$scope['article_revision'] = max( (int) ( microtime( true ) * 1000000 ), ( $scope['article_revision'] ?? 0 ) + 1 );
						$marker['revision'] = $scope['article_revision'];
					}
					$scope['articles'][ $id ] = $marker;
				}
				if ( empty( $scope['articles'] ) ) { unset( $scope['articles'] ); }
				$next['_lifecycle']['scopes'][ $namespace ] = $scope;
				if ( $next === $before || self::compare_and_swap_delivery_state( $before, $next ) ) { return true; }
			}
			return false;
		}

		private static function ready_articles(): array {
			return array_filter( self::article_scope()['articles'] ?? array(), static fn( $m ) => $m['withdraw'] || ( empty( $m['failed'] ) && $m['polls'] < self::MAX_RUN_POLLS ) );
		}

		private static function flush_articles(): void {
			if ( ! self::articles_enabled() ) { return; }
			$ready = self::ready_articles();
			if ( ! $ready ) { return; }
			self::schedule_articles( self::RETRY_SECONDS );
			if ( is_wp_error( self::recover_dispatch_receipt() ) ) { return; }
			// Pending removals before uploads; no model retries after terminal failure.
			// Prioritize only NEW removals. Previously polled items rotate to the tail.
			$urgent = static fn( $m ) => $m['withdraw'] && 0 === $m['polls'];
			uasort( $ready, static fn( $a, $b ) => $urgent( $b ) <=> $urgent( $a ) );
			foreach ( array_slice( $ready, 0, 3, true ) as $id => $marker ) {
				if ( ! self::articles_enabled() ) { return; }
				$scope = self::article_scope();
				if ( $marker !== ( $scope['articles'][ $id ] ?? null ) ) { continue; }
				$next = self::deliver_article( $id, $marker, $scope );
				self::store_article( $id, $marker, $next );
				if ( ! $marker['withdraw'] ) { break; }
			}
			if ( array_filter( self::ready_articles(), static fn( $m ) => $m['polls'] < self::MAX_DELIVERY_ATTEMPTS ) ) { self::schedule_articles(); }
		}

		private static function deliver_article( int $id, array $marker, array $scope ): ?array {
			$key = $marker['key'];
			$entry = $scope['dispatches'][ $key ] ?? array();
			$post = get_post( $id );
			$withdraw = ! self::is_public_post( $post ) || 'post' !== $post->post_type || isset( $scope['sources'][ 'post:' . $id ] );
			if ( $marker['withdraw'] !== $withdraw ) {
				return array( 'key' => 'article_' . wp_generate_uuid4(), 'withdraw' => $withdraw, 'polls' => 0 );
			}
			$marker['polls'] = min( self::MAX_RUN_POLLS, $marker['polls'] + 1 );
			if ( empty( $entry['run_id'] ) ) {
				$document = $withdraw ? null : self::anonymous_article( $id );
				if ( ! $withdraw && ( ! $document || ! self::is_public_post( get_post( $id ) ) ) ) { return $marker; }
				$payload = self::operation_payload( array(
					'index_surface' => 'wordpress_native_articles_v1', 'source_revision' => $marker['revision'], 'sync_mode' => 'refresh', 'post_ids' => array( $id ),
					'documents' => $withdraw ? array() : array( $document ), 'withdrawn_post_ids' => $withdraw ? array( $id ) : array(),
				) );
				$payload['input']['contract_version'] = self::ARTICLE_CHANGE;
				$payload['policy']['allow_fallback'] = false;
				self::dispatch_owned( $payload, $key, 'article', '' );
				return $marker;
			}
			$witness = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( $entry, true );
			if ( is_wp_error( $witness ) ) { return $marker; }
			if ( ! $witness['succeeded'] ) {
				if ( $withdraw ) {
					$marker['key'] = 'article_' . wp_generate_uuid4();
				} else {
					$marker['failed'] = true;
				}
				return $marker;
			}
			$confirmed = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_article_result( $entry['run_id'], $withdraw );
			if ( true === $confirmed ) { return null; }
			if ( $withdraw && $marker['polls'] >= self::MAX_RUN_POLLS ) {
				// Terminal success but no usable result (e.g. expired): repeat only an ID withdrawal.
				$marker['key'] = 'article_' . wp_generate_uuid4();
			}
			return $marker;
		}

		/** Never fall back to post_content, even when loopback or TLS fails. */
		private static function anonymous_article( int $id ): ?array {
			$row = self::guest_request( rest_url( 'wp/v2/posts/' . $id ), '?context=view&_fields=id,type,status,title,content', $id );
			if ( ! $row || ! isset( self::current_guest_ids( array( $id ), 'post' )[ $id ] ) ) { return null; }
			$text = self::guest_post_text( get_post( $id ), $row, $id, 'post', true );
			if ( null === $text ) { return null; }
			return array( 'post_id' => $id, 'post_type' => 'post', 'post_status' => 'publish', 'title' => $text[0], 'content_excerpt' => $text[1] );
		}

		/** An earlier get_post() can remain cached across the visitor request. Query only IDs, once per group. */
		private static function current_guest_ids( array $ids, string $type ): array {
			if ( ! $ids ) { return array(); }
			return array_fill_keys( get_posts( array(
				'post__in' => $ids, 'posts_per_page' => count( $ids ), 'fields' => 'ids', 'orderby' => 'none',
				'post_type' => $type, 'post_status' => 'publish', 'has_password' => false,
				'cache_results' => false, 'suppress_filters' => true,
			) ), true );
		}

		/** Recheck the requested identity after guest I/O. Keep each wire format's own text limits. */
		private static function guest_post_text( $post, ?array $row, int $id, string $type, bool $native ): ?array {
			if ( ! self::is_public_post( $post ) || $id !== (int) $post->ID || $type !== $post->post_type
				|| $id !== ( $row['id'] ?? null ) || $type !== ( $row['type'] ?? null ) || 'publish' !== ( $row['status'] ?? null )
				|| false !== ( $row['content']['protected'] ?? null ) ) { return null; }
			$title = $row['title']['rendered'] ?? null;
			$body = $row['content']['rendered'] ?? null;
			$title = self::article_text( $title, $native ? 500 : null );
			$body = self::article_text( $body, $native ? self::MAX_ARTICLE_BODY_CHARS : null );
			return null === $title || null === $body || '' === trim( $title . $body ) ? null : array( $title, $body );
		}

		/** Mark only what WordPress prints in the anonymous singular main loop. */
		public static function mark_guest_body(): void {
			$token = $_SERVER['HTTP_X_NPCINK_GUEST_BODY'] ?? '';
			if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/D', $token ) || is_user_logged_in()
				|| ! is_singular( self::DEFAULT_POST_TYPES ) || is_preview() || is_feed() || is_embed() ) { return; }
			$id = get_queried_object_id();
			$post = get_post( $id );
			if ( ! self::is_public_post( $post ) || ! is_post_publicly_viewable( $post ) ) { return; }
			nocache_headers();
			add_filter( 'the_content', static function ( $html ) use ( $id, $token ) {
				if ( 1 !== ( $GLOBALS['numpages'] ?? 0 ) || ! is_main_query() || ! in_the_loop() || get_the_ID() !== $id || is_user_logged_in() ) { return $html; }
				return "<!--npcink-guest:$id:$token-->" . $html . "<!--/npcink-guest:$id:$token-->";
			}, PHP_INT_MAX );
		}

		/** Never infer the article from theme selectors, excerpts or surrounding page text. */
		private static function guest_permalink( int $id ): ?array {
			$post = get_post( $id );
			if ( ! self::is_public_post( $post ) || ! in_array( $post->post_type, self::DEFAULT_POST_TYPES, true ) ) { return null; }
			$url = get_permalink( $id );
			if ( ! is_string( $url ) || ! str_starts_with( $url, home_url( '/' ) ) ) { return null; }
			$token = bin2hex( random_bytes( 16 ) );
			$page = self::guest_http( $url, '', $token );
			$key = "npcink-guest:$id:$token";
			$start = "<!--$key-->";
			$end = "<!--/$key-->";
			if ( null === $page || 1 !== substr_count( $page, $start ) || 1 !== substr_count( $page, $end ) ) { return null; }
			$from = strpos( $page, $start ) + strlen( $start );
			$to = strpos( $page, $end );
			if ( $to <= $from || ! self::is_public_post( get_post( $id ) ) ) { return null; }
			$html = substr( $page, $from, $to - $from );
			if ( '' === trim( (string) self::visible_text( $html ) ) ) { return null; }
			// Only use a title actually included in the anonymous response.
			preg_match( '~<title\b[^>]*>([^<]*)</title>~i', $page, $title );
			return array( 'id' => $id, 'type' => $post->post_type, 'status' => 'publish', 'link' => $url,
				'title' => array( 'rendered' => $title[1] ?? '' ), 'content' => array( 'protected' => false, 'rendered' => $html ) );
		}

		/** Only missing/disabled routes permit one independent page read per post. */
		private static function guest_request( string $url, string $query, int|array $fallback_ids, bool &$oversize = false, int $first_id = 0 ): ?array {
			$status = 0;
			$bytes = self::guest_http( $url, $query, '', $status, $oversize );
			if ( ( $fallback_ids || $first_id ) && in_array( $status, array( 401, 403, 404, 405, 410 ), true ) ) {
				if ( is_int( $fallback_ids ) ) { return self::guest_permalink( $fallback_ids ); }
				// Only unattempted, resizable windows may defer the tail. A page
				// competes with real visitors, so never request a second page here.
				if ( $first_id ) {
					self::$single_page_window = true;
					if ( ! in_array( $first_id, $fallback_ids, true ) ) { return array(); }
					$fallback_ids = array( $first_id );
				}
				// Never fan out a legacy or caller-owned large batch into individual page loads.
				if ( count( $fallback_ids ) > self::BACKGROUND_ITEMS ) { return null; }
				$rows = array();
				foreach ( $fallback_ids as $id ) {
					$row = self::guest_permalink( $id );
					if ( null === $row ) { return null; }
					$rows[] = $row;
				}
				return $rows;
			}
			if ( null === $bytes ) { return null; }
			$row = json_decode( $bytes, true );
			return is_array( $row ) ? $row : null;
		}

		private static function guest_http( string $url, string $query, string $token, int &$status = 0, bool &$oversize = false ): ?string {
			$origin = wp_parse_url( home_url() );
			$target = wp_parse_url( $url );
			if ( ! is_array( $target ) || ! is_array( $origin ) || empty( $target['host'] ) || 'https' !== ( $target['scheme'] ?? '' )
				|| isset( $target['user'] ) || isset( $target['pass'] ) || isset( $target['fragment'] )
				|| ! class_exists( 'DOMDocument' ) ) { return null; }
			foreach ( array( 'scheme', 'host', 'port' ) as $field ) {
				if ( ( $origin[ $field ] ?? null ) !== ( $target[ $field ] ?? null ) ) { return null; }
			}
			$args = array( 'headers' => array( 'Cache-Control' => 'no-cache' ), 'cookies' => array(), 'redirection' => 0, 'timeout' => 3, 'limit_response_size' => 1048576, 'sslverify' => true );
			if ( defined( 'NPCINK_CLOUD_NATIVE_ARTICLE_CA' ) ) {
				$ca = constant( 'NPCINK_CLOUD_NATIVE_ARTICLE_CA' );
				if ( ! is_string( $ca ) || ! str_starts_with( $ca, '/' ) || ! is_file( $ca ) || ! is_readable( $ca ) ) { return null; }
				$args['sslcertificates'] = $ca;
			}
			if ( '' !== $token ) {
				self::$guest_pressure = true;
				$args['headers'] += array( 'X-Npcink-Guest-Body' => $token, 'Accept' => 'text/html' );
			} elseif ( isset( $target['query'] ) ) {
				// Core uses ?rest_route=... when pretty permalinks are disabled.
				if ( ! preg_match( '~^rest_route=/wp/v2/(?:posts|pages|comments|media)(?:/[0-9]+)?/?$~D', rawurldecode( $target['query'] ) ) ) { return null; }
				$query = '&' . substr( $query, 1 );
			}
			$response = wp_safe_remote_get( $url . $query, $args );
			if ( is_wp_error( $response ) ) { return null; }
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 !== $status ) { return null; }
			$bytes = wp_remote_retrieve_body( $response );
			if ( strlen( $bytes ) >= 524288 ) { self::$guest_pressure = true; }
			if ( strlen( $bytes ) >= $args['limit_response_size'] ) { $oversize = true; return null; }
			return $bytes;
		}

		private static function visible_text( $html, bool $article_blocks = false ): ?string {
			if ( ! is_string( $html ) || str_contains( $html, "\0" ) ) { return null; }
			$dom = new DOMDocument();
			if ( ! $dom->loadHTML( '<meta charset="utf-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) { return null; }
			$xpath = new DOMXPath( $dom );
			foreach ( $xpath->query( '//script|//style|//template|//noscript|//iframe|//form|//object|//*[@hidden or @aria-hidden="true" or @style or @class]' ) as $node ) {
				if ( $node instanceof DOMElement && ! $node->hasAttribute( 'hidden' ) && 'true' !== $node->getAttribute( 'aria-hidden' )
					&& ! in_array( $node->tagName, array( 'script', 'style', 'template', 'noscript', 'iframe', 'form', 'object' ), true )
					&& ! preg_match( '/display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0\b/i', $node->getAttribute( 'style' ) )
					&& ! preg_match( '/\b(hidden|hide|content_hide|screen-reader-text|d-none)\b/i', $node->getAttribute( 'class' ) ) ) { continue; }
				$node->parentNode?->removeChild( $node );
			}
			// Only DOM paragraphs can end an assignment, never source newlines or <br>.
			if ( $article_blocks ) {
				foreach ( $xpath->query( '//text()' ) as $node ) {
					// Decode contact obfuscation before redaction, never after it. Only DOM blocks end a field.
					$text = html_entity_decode( (string) $node->nodeValue, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					$node->nodeValue = str_replace( "\n", ' ', $text );
				}
			}
			foreach ( $xpath->query( '//br|//p|//div|//li|//td|//tr|//pre|//h1|//h2|//h3|//h4|//figcaption' ) as $node ) {
				$boundary = $article_blocks && in_array( $node->nodeName, array( 'p', 'pre' ), true );
				$node->appendChild( $dom->createTextNode( $boundary ? "\n" : ' ' ) );
			}
			// Some guest responses still contain unexpanded visibility shortcodes.
			$text = $dom->textContent;
			$pattern = '~\[\s*(/?)\s*(content_hide|ssecret|reply|pwd_protected_post|wppay|wxcaptcha|hide|hidden|pay|vip|member|login|private|restrict|b2_hide|zrz_hide|password|paywall|download_hide|members_only|zrz_file|b2_file|b2_coupon)\b[^\]]*(?:\]|$)~i';
			if ( false === preg_match_all( $pattern, $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) { return null; }
			$paired = array();
			foreach ( $tags as $tag ) {
				if ( '/' === $tag[1][0] ) { $paired[ strtolower( $tag[2][0] ) ] = true; }
			}
			$stack = array();
			$visible = '';
			$start = 0;
			foreach ( $tags as $tag ) {
				if ( ! $stack ) { $visible .= substr( $text, $start, $tag[0][1] - $start ) . ' '; }
				$start = $tag[0][1] + strlen( $tag[0][0] );
				$name = strtolower( $tag[2][0] );
				if ( in_array( $name, array( 'zrz_file', 'b2_file', 'b2_coupon' ), true )
					&& ( ! isset( $paired[ $name ] ) || preg_match( '~/\s*\]$~', $tag[0][0] ) ) ) { continue; }
				if ( '' === $tag[1][0] ) { $stack[] = $name; }
				elseif ( array_pop( $stack ) !== $name ) { return null; }
			}
			if ( ! $stack ) { $visible .= substr( $text, $start ); }
			return $visible;
		}

		private static function article_text( $html, ?int $limit ): ?string {
			$visible = self::visible_text( $html, true );
			if ( null === $visible ) { return null; }
			if ( function_exists( 'strip_shortcodes' ) ) { $visible = strip_shortcodes( $visible ); }
			$plain = preg_replace( '/[^\S\n]+/u', ' ', $visible );
			if ( null === $plain || 0 !== preg_match( '~-----BEGIN\s+[A-Z\s]*PRIVATE\s+KEY~iu', $plain ) ) { return null; }
			// Match a whole literal tag, including quoted '>' characters. A comparison
			// without a tag boundary must not eat the following tutorial text.
			$plain = preg_replace_callback(
				'~</?([a-z][\w:.-]*)(?=[\s/>])(?:[^<>"\x27]|"[^"]*"|\x27[^\x27]*\x27)*>~i',
				static function ( array $tag ): string {
					if ( 'input' === strtolower( $tag[1] ) ) { return '[已省略]'; }
					if ( preg_match( '~password|passwd|authorization|api(?:[_-]|\s+)?key|secret|token|密码|密钥~iu', $tag[0] ) ) { return $tag[0]; }
					return str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $tag[0] );
				},
				$plain
			);
			if ( null === $plain ) { return null; }
			// A stray comparison or template fragment can match the wire HTML guard.
			// Escape the delimiter, but never reinterpret a credential tag as public code.
			$plain = preg_replace( '~(?:<input\b|</?[a-z][\w:.-]*(?=[\s/>])[^>]*>).*\z~isu', '[已省略]', $plain );
			if ( null === $plain ) { return null; }
			$plain = preg_replace( '~<(?=/?[a-z][^>]*>)~i', '&lt;', $plain );
			if ( null === $plain ) { return null; }
			// Resume only after a complete value. Quoted values can span blocks;
			// ambiguous syntax and unterminated quotes retain the conservative tail mask.
			$field = '(?:password|(authorization)|api(?:[_-]|\s+)?key|secret|token|密码|密钥)[\x22\x27\s]*[:=：]';
			$quoted = '(?:"[^"\x5c]*"|\x27[^\x27\x5c]*\x27)[;,]?';
			// Do not consume a second assignment inside a bare value. An unquoted
			// Authorization header requires both a scheme and data in the same block.
			$bare = '(?![^\n]*(?:Bearer[ ]*\n|' . $field . '))[^\s"\x27\x5c“‘`\[{|>:=：][^\n"\x27\x5c“‘`:=：]*';
			$complete = '(?:' . $quoted . '|(?(1)[a-z][a-z0-9._-]*[ ]+)' . $bare . ')[ ]*(?=\n|$)';
			$plain = preg_replace( '~' . $field . '\s*+(?:' . $complete . '|.*$)~isu', '[已省略]', $plain );
			if ( null === $plain ) { return null; }
			$plain = preg_replace( '/\s+/u', ' ', $plain );
			if ( null === $plain ) { return null; }
			// Keep the surrounding public text; never ship credential assignments.
			$plain = preg_replace( '~Bearer\s+\S+|(?:sk-|pk-|AKIA|xox[baprs]-|ghp_|github_pat_|mak1_)[a-z0-9_-]{12,}|' . $field . '.*$~iu', '[已省略]', $plain );
			if ( null === $plain ) { return null; }
			$plain = preg_replace( array( '/[\w.%+-]+@[\w.-]+\.[a-z]{2,}/i', '/(?<!\d)\d{17}[\dXx](?!\d)/', '/(?<!\d)(?:\+?\d{1,3}[ .-]?)?\(?\d{3}\)?[ .-]?\d{3}[ .-]?\d{4}(?!\d)/' ), '[已省略]', trim( $plain ) );
			if ( null === $plain ) { return null; }
			// WordPress supplies the UTF-8 compatibility implementation without mbstring.
			$plain = self::remove_contact_details( $plain, true );
			return null === $limit ? $plain : mb_substr( $plain, 0, $limit, 'UTF-8' );
		}

		/**
		 * Handles comment approval transitions.
		 *
		 * @param string $new_status New status.
		 * @param string $old_status Old status.
		 * @param mixed  $comment Comment object.
		 * @return void
		 */
		public static function handle_comment_status_transition( string $new_status, string $old_status, $comment ): void {
			$post_id = self::post_id_from_comment( $comment );
			if ( $post_id <= 0 ) {
				return;
			}

			if ( 'approved' === $new_status || 'approved' === $old_status || '1' === $new_status || '1' === $old_status ) {
				self::buffer_comment_change( absint( $comment->comment_ID ?? 0 ), $post_id );
			}
		}

		/**
		 * Handles newly posted approved comments.
		 *
		 * @param int        $comment_id Comment id.
		 * @param int|string $comment_approved Approval state.
		 * @param mixed      $commentdata Comment data.
		 * @return void
		 */
		public static function handle_comment_posted( int $comment_id, $comment_approved, $commentdata = null ): void {
			if ( 1 !== (int) $comment_approved ) {
				return;
			}

			$post_id = is_array( $commentdata ) ? absint( $commentdata['comment_post_ID'] ?? 0 ) : 0;
			if ( $post_id <= 0 && function_exists( 'get_comment' ) ) {
				$post_id = self::post_id_from_comment( get_comment( $comment_id ) );
			}

			if ( $post_id > 0 ) {
				self::buffer_comment_change( $comment_id, $post_id );
			}
		}

		/**
		 * Handles approved comment edits.
		 *
		 * @param int   $comment_id Comment id.
		 * @param mixed $data Comment data.
		 * @return void
		 */
		public static function handle_edited_comment( int $comment_id, $data = null ): void {
			$comment = function_exists( 'get_comment' ) ? get_comment( $comment_id ) : null;
			if ( ! is_object( $comment ) || ! in_array( (string) ( $comment->comment_approved ?? '' ), array( '1', 'approved' ), true ) ) {
				return;
			}
			$post_id = is_array( $data ) ? absint( $data['comment_post_ID'] ?? 0 ) : 0;
			if ( $post_id <= 0 ) {
				$post_id = self::post_id_from_comment( $comment );
			}

			if ( $post_id > 0 ) {
				self::buffer_comment_change( $comment_id, $post_id );
			}
		}

		/**
		 * Captures a comment's public state before trash or permanent deletion.
		 *
		 * @param int $comment_id Comment id.
		 * @return void
		 */
		public static function capture_comment_removal_context( int $comment_id ): void {
			$comment = function_exists( 'get_comment' ) ? get_comment( $comment_id ) : null;
			if ( is_object( $comment ) ) {
				self::$removed_comment_context[ $comment_id ] = array(
					'post_id' => self::post_id_from_comment( $comment ),
					'approved' => in_array( (string) ( $comment->comment_approved ?? '' ), array( '1', 'approved' ), true ),
				);
			}
		}

		/**
		 * Handles a removed comment using its pre-removal context.
		 *
		 * @param int $comment_id Comment id.
		 * @return void
		 */
		public static function handle_removed_comment( int $comment_id ): void {
			$context = self::$removed_comment_context[ $comment_id ] ?? array();
			if ( ! empty( $context['approved'] ) && absint( $context['post_id'] ?? 0 ) > 0 ) {
				self::buffer_comment_change( $comment_id, absint( $context['post_id'] ) );
			}
			unset( self::$removed_comment_context[ $comment_id ] );
		}

		/** Captures bounded delivery identity/revision, not comment content. */
		private static function buffer_comment_change( int $comment_id, int $post_id, int $tries = 3 ): void {
			$parent = get_post( $post_id );
			if ( self::is_public_post( $parent ) && ! in_array( $parent->post_type, self::DEFAULT_POST_TYPES, true ) ) { return; }
			if ( ! self::buffer_post_ids( array( $post_id ) ) || $comment_id < 1 ) {
				return;
			}
			$buffer = self::get_buffer();
			if ( ! in_array( $post_id, $buffer['post_ids'], true ) ) {
				return;
			}
			$changes = $buffer['comment_changes'];
			$comment = function_exists( 'get_comment' ) ? get_comment( $comment_id ) : null;
			$revision = hash( 'sha256', (string) wp_json_encode( array(
				$post_id,
				$comment->comment_post_ID ?? 0,
				$comment->comment_approved ?? 'missing',
				$comment->comment_content ?? '',
			) ) );
			$item = array( 'post_id' => $post_id, 'revision' => $revision, 'withdraw' => ! in_array( (string) ( $comment->comment_approved ?? '' ), array( '1', 'approved', 'approve' ), true ) );
			if ( ( $changes[ $comment_id ] ?? null ) === $item ) {
				return;
			}
			$changes[ $comment_id ] = $item;
			if ( count( $changes ) > self::MAX_COMMENT_CHANGES ) {
				self::record_dropped_changes( count( $changes ) - self::MAX_COMMENT_CHANGES );
				uasort( $changes, static fn( $a, $b ) => ! empty( $a['withdraw'] ) <=> ! empty( $b['withdraw'] ) );
				$changes = array_slice( $changes, -self::MAX_COMMENT_CHANGES, null, true );
			}
			if ( ! self::save_buffer( $buffer['post_ids'], $buffer['attempts'], false, null, $buffer, $changes ) ) {
				if ( $tries > 0 ) { self::buffer_comment_change( $comment_id, $post_id, $tries - 1 ); }
				else { self::record_dropped_changes( 1 ); }
			}
		}

		/**
		 * Buffers recent public content for low-frequency reconciliation.
		 *
		 * @return void
		 */
		public static function buffer_recent_public_content(): void {
			if ( ! self::is_enabled() ) {
				return;
			}
			if ( class_exists( 'Npcink_Cloud_Site_Knowledge_Runtime_Bridge' ) ) {
				Npcink_Cloud_Site_Knowledge_Runtime_Bridge::refresh_status_summary();
			}

			self::schedule_articles();
			self::reconcile_media_sources();
			$cursor = self::get_reconciliation_cursor();
			$posts = self::query_reconciliation_posts( $cursor );
			if ( null === $posts ) {
				return; // A failed read is not a completed reconciliation.
			}
			if ( empty( $posts ) ) {
				update_option( self::STATUS_OPTION, array_merge( self::get_status(), array( 'last_reconciled_at' => gmdate( 'c' ) ) ), false );
				return;
			}

			$post_ids = array();
			$last_post = array();
			$buffered_ids = array_fill_keys( self::get_buffer()['post_ids'], true );
			$available = max( 0, self::MAX_BUFFER_ITEMS - count( $buffered_ids ) );
			foreach ( $posts as $post ) {
				$post_id = absint( is_object( $post ) ? ( $post->ID ?? 0 ) : ( $post['ID'] ?? 0 ) );
				$modified_gmt = sanitize_text_field( (string) ( is_object( $post ) ? ( $post->post_modified_gmt ?? '' ) : ( $post['post_modified_gmt'] ?? '' ) ) );
				if ( $post_id < 1 || '' === $modified_gmt ) {
					continue;
				}
				if ( $modified_gmt < (string) ( $cursor['modified_gmt'] ?? '' ) || ( $modified_gmt === (string) ( $cursor['modified_gmt'] ?? '' ) && $post_id <= absint( $cursor['post_id'] ?? 0 ) ) ) {
					continue;
				}
				// Stop at the first unretained row so the cursor cannot skip it.
				if ( ! isset( $buffered_ids[ $post_id ] ) ) {
					if ( $available < 1 ) {
						break;
					}
					$buffered_ids[ $post_id ] = true;
					--$available;
				}
				$post_ids[] = $post_id;
				$last_post = array( 'modified_gmt' => $modified_gmt, 'post_id' => $post_id );
			}

			if ( empty( $post_ids ) ) {
				self::schedule_flush( self::DEBOUNCE_SECONDS );
				return;
			}
			if ( ! self::buffer_post_ids( $post_ids, false ) || empty( $last_post ) ) {
				return;
			}

			update_option( self::RECONCILIATION_OPTION, $last_post, false );
			update_option( self::STATUS_OPTION, array_merge( self::get_status(), array( 'last_reconciled_at' => gmdate( 'c' ) ) ), false );
		}

		/**
		 * Sends one currently public post/page through the existing refresh transport.
		 *
		 * @param int $post_id Public WordPress post id.
		 * @return array<string,mixed>|WP_Error
		 */
		public static function request_public_post_refresh( int $post_id ) {
			self::$post_document_memo = self::$guest_media = array();

			if ( ! self::is_enabled() ) {
				return new WP_Error( 'cloud_site_knowledge_delivery_disabled', __( 'Site Knowledge delivery is disabled locally.', 'npcink-cloud-addon' ) );
			}

			$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
			if ( ! self::is_public_post( $post ) ) {
				return new WP_Error( 'cloud_site_knowledge_article_not_public', __( 'Only published posts and pages can be refreshed in Site Knowledge.', 'npcink-cloud-addon' ) );
			}

			return self::request_site_knowledge_sync( 'refresh', array( $post_id ), 'article_refresh', array( $post_id ) );
		}

		/**
		 * Sends one bounded batch of changed public content to Cloud.
		 *
		 * @return array<string,mixed>
		 */
		public static function flush_buffer( $channel = '' ): array {
			if ( self::ARTICLE_CHANGE === $channel ) {
				self::flush_articles();
				return self::get_status();
			}
			self::$post_document_memo = self::$guest_media = array();

			if ( ! Npcink_Cloud_Addon_Settings::is_verified() ) {
				return self::record_delivery_result( false, 0, __( 'Connect this site first.', 'npcink-cloud-addon' ), 'cloud_addon_unverified' );
			}
			$recovered = self::recover_dispatch_receipt();
			if ( is_wp_error( $recovered ) ) {
				self::schedule_flush( self::RETRY_SECONDS );
				return self::record_delivery_result( false, 0, $recovered->get_error_message(), $recovered->get_error_code() );
			}

			if ( self::process_source_operations() ) {
				return self::get_status();
			}
			if ( ! self::is_enabled() ) {
				return self::record_delivery_result( false, 0, __( 'Site Knowledge delivery is disabled locally.', 'npcink-cloud-addon' ), 'cloud_site_knowledge_delivery_disabled' );
			}

			$maintenance_result = self::flush_full_index_delivery();
			if ( null !== $maintenance_result ) {
				return $maintenance_result;
			}

			$buffer = self::get_buffer();
			if ( empty( $buffer['post_ids'] ) ) {
				return self::record_delivery_result( true, 0, '' );
			}

			if ( $buffer['retry_after'] > time() ) {
				self::schedule_flush( $buffer['retry_after'] - time() );
				return self::get_status();
			}

			$candidates = array_slice( $buffer['post_ids'], 0, self::BACKGROUND_ITEMS );
			// A failing guest endpoint must not block an ID-only post withdrawal.
			$withdrawals = array_filter( $candidates, static function ( $id ) {
				$post = get_post( $id );
				return 'attachment' !== ( $post->post_type ?? '' ) && ! self::is_public_post( $post );
			} );
			$candidates = $withdrawals ?: $candidates;
			// Bound image reads/uploads without changing the order of pending edits.
			foreach ( $candidates as $offset => $id ) {
				if ( 'attachment' === ( get_post( $id )->post_type ?? '' ) ) {
					$candidates = array_slice( $candidates, 0, max( 1, $offset ) );
					break;
				}
			}
			self::$single_page_window = false;
			self::prime_documents( $candidates, $candidates );
			if ( self::$single_page_window ) { $candidates = array_slice( $candidates, 0, 1 ); }
			$post_ids = self::buffered_slice( $candidates );
			$sent_fingerprints = self::delivery_fingerprints( $post_ids );
			$changes = array_filter( $buffer['comment_changes'], static fn( $change ) => in_array( $change['post_id'], $post_ids, true ) );
			uasort( $changes, static fn( $a, $b ) => ! empty( $b['withdraw'] ) <=> ! empty( $a['withdraw'] ) );
			$sent = array_slice( $changes, 0, self::MAX_BATCH_ITEMS, true );
			$result = self::request_site_knowledge_sync( 'refresh', $post_ids, 'change_bridge', null, '', array(), array(), $sent );
			if ( is_wp_error( $result ) ) {
				return self::retry_buffer( $buffer, $post_ids, $result->get_error_message() );
			}

			if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( self::BUFFER_OPTION, 'options' ); }
			$latest_buffer = self::get_buffer();
			$remaining = self::remaining_after_delivery( $latest_buffer['post_ids'], $post_ids, $sent_fingerprints );
			$pending = $latest_buffer['comment_changes'];
			foreach ( $sent as $id => $revision ) {
				if ( $revision === ( $pending[ $id ] ?? null ) ) { unset( $pending[ $id ] ); }
			}
			$remaining = array_unique( array_merge( $remaining, array_column( $pending, 'post_id' ) ) );
			if ( ! self::save_buffer( $remaining, 0, true, null, $latest_buffer, $pending ) ) { self::schedule_flush( self::RETRY_SECONDS ); return self::get_status(); }
			if ( ! empty( $remaining ) ) {
				self::schedule_flush( self::BATCH_PAUSE );
			}

			return self::record_delivery_result( true, count( $post_ids ), '' );
		}

		/**
		 * Queues one administrator-requested index operation for bounded delivery.
		 *
		 * @param string $operation Operation: start, rebuild, or delete.
		 * @return array<string,mixed>|WP_Error
		 */
		public static function request_manual_index_operation( string $operation ) {
			if ( ! Npcink_Cloud_Addon_Settings::is_verified() ) {
				return new WP_Error(
					'cloud_site_knowledge_unverified',
					__( 'Connect this site first.', 'npcink-cloud-addon' ),
					array( 'status' => 400 )
				);
			}

			$operation = sanitize_key( $operation );
			if ( ! in_array( $operation, array( 'start', 'rebuild', 'delete', 'continue' ), true ) ) {
				return new WP_Error(
					'cloud_site_knowledge_index_action_not_allowed',
					__( 'The requested Site Knowledge index action is not supported.', 'npcink-cloud-addon' ),
					array( 'status' => 400 )
				);
			}

			if ( 'delete' !== $operation && ! self::is_enabled() ) {
				return new WP_Error(
					'cloud_site_knowledge_delivery_disabled',
					__( 'Site Knowledge delivery is disabled locally. Enable delivery before starting or rebuilding the index.', 'npcink-cloud-addon' ),
					array( 'status' => 400 )
				);
			}

			$cursor = self::get_maintenance_cursor();
			if ( self::is_active_full_index_delivery( $cursor ) ) {
				return new WP_Error(
					'cloud_site_knowledge_delivery_in_progress',
					__( 'A Site Knowledge full-index delivery is already in progress.', 'npcink-cloud-addon' ),
					array( 'status' => 409 )
				);
			}

			if ( 'continue' === $operation ) {
				$next = $cursor;
				$next['operation_source'] = 'admin_continue';
				$next['request_id'] = sanitize_key( wp_generate_uuid4() );
				$next['status'] = 'queued';
				$next['attempts'] = 0;
				unset( $next['pause_reason'], $next['poll_generation'] );
				if ( 'blocked' !== ( $cursor['status'] ?? '' ) || 'index_budget_exhausted' !== ( $cursor['pause_reason'] ?? '' )
					|| ! self::compare_and_swap_full_index_delivery_cursor( $cursor, $next ) ) {
					return new WP_Error( 'cloud_index_not_paused', __( 'Refresh the page to check indexing status.', 'npcink-cloud-addon' ) );
				}
				self::schedule_flush( 1 );
				return self::record_manual_operation_progress( $next, 'queued', 0, array_merge( self::get_status(), array( 'last_error_code' => '', 'last_delivery_error' => '' ) ) );
			}

			if ( 'delete' === $operation ) {
				$cursor = array(
					'status' => 'delivering',
					'request_id' => sanitize_key( wp_generate_uuid4() ),
					'operation' => 'delete',
					'operation_source' => 'admin_delete',
					'post_ids' => array(),
					'next_batch' => 0,
					'batch_count' => 0,
					'attempts' => 0,
					'created_at' => gmdate( 'c' ),
				);
				if ( ! self::claim_full_index_delivery_cursor( $cursor ) ) {
					return new WP_Error(
						'cloud_site_knowledge_delivery_in_progress',
						__( 'A Site Knowledge full-index delivery is already in progress.', 'npcink-cloud-addon' ),
						array( 'status' => 409 )
					);
				}
				$result = self::request_site_knowledge_sync( 'delete', array(), 'admin_delete' );
				$released = self::compare_and_swap_full_index_delivery_cursor( $cursor, null );
				if ( ! $released && self::get_maintenance_cursor() === $cursor ) {
					self::schedule_flush( 1 );
				}
				if ( is_wp_error( $result ) ) {
					self::record_manual_operation_result( $operation, false, 0, $result->get_error_message(), $result->get_error_code() );
					return $result;
				}

				return self::record_manual_operation_result( $operation, true, 0, '', '', 1 );
			}

			$post_ids = self::all_public_post_ids();
			$typed_batches = self::full_typed_batches( $post_ids );
			if ( empty( $typed_batches ) ) {
				return new WP_Error(
					'cloud_site_knowledge_no_public_content',
					__( 'No public posts or pages were found for Site Knowledge indexing.', 'npcink-cloud-addon' ),
					array( 'status' => 400 )
				);
			}

			$batch_count = max( 1, count( $typed_batches ) );
			$cursor = array(
				'status' => 'queued',
				'request_id' => sanitize_key( wp_generate_uuid4() ),
				'operation' => $operation,
				'operation_source' => 'admin_' . $operation,
				'post_ids' => $post_ids,
				'typed_batches' => $typed_batches,
				'next_batch' => 0,
				'batch_count' => $batch_count,
				'attempts' => 0,
				'created_at' => gmdate( 'c' ),
			);
			// Count the actual plan, including images and excluding opted-out items.
			$cursor['planned_items'] = array_sum( array_map( 'count', $typed_batches ) );
			if ( 'start' === $operation ) { $cursor['read_window'] = 12; }
			if ( ! self::claim_full_index_delivery_cursor( $cursor ) ) {
				return new WP_Error(
					'cloud_site_knowledge_delivery_in_progress',
					__( 'A Site Knowledge full-index delivery is already in progress.', 'npcink-cloud-addon' ),
					array( 'status' => 409 )
				);
			}
			// WordPress 7 checks due events on shutdown, including low-traffic sites.
			self::schedule_flush( 'start' === $operation ? 0 : 1 );

			return self::record_manual_operation_queued( $operation, $cursor['planned_items'], $batch_count );
		}

		/**
		 * Re-schedules an active start/rebuild cursor after a scheduler warning.
		 *
		 * @return bool Whether an active content delivery was rescheduled.
		 */
		public static function reschedule_active_full_index_delivery(): bool {
			$cursor = self::get_maintenance_cursor();
			if ( ! self::is_active_full_index_delivery( $cursor ) || ! in_array( (string) ( $cursor['operation'] ?? '' ), array( 'start', 'rebuild' ), true ) ) {
				return false;
			}

			self::schedule_flush( 1 );

			return true;
		}

		/**
		 * Starts or resumes a Cloud-requested full public-content delivery.
		 *
		 * The cursor is delivery durability only. Cloud remains the index lifecycle
		 * truth and WordPress remains the public content source.
		 *
		 * @param array<string,mixed> $summary Bounded Cloud status summary.
		 * @return void
		 */
		public static function maybe_schedule_automatic_rebuild( array $summary ): void {
			if ( ! self::is_enabled() || ! Npcink_Cloud_Addon_Settings::is_verified() ) {
				return;
			}
			$maintenance = is_array( $summary['maintenance'] ?? null ) ? $summary['maintenance'] : array();
			$request_id = sanitize_key( (string) ( $maintenance['request_id'] ?? '' ) );
			$status = sanitize_key( (string) ( $maintenance['status'] ?? '' ) );
			if (
				'full_sync' !== (string) ( $maintenance['action'] ?? '' )
				|| empty( $maintenance['automatic'] )
				|| '' === $request_id
				|| ! in_array( $status, array( 'awaiting_site', 'delivering', 'blocked' ), true )
			) {
				return;
			}

			$cursor = self::get_maintenance_cursor();
			if ( ! empty( $cursor['pause_reason'] ) ) { return; }
			if ( $request_id === (string) ( $cursor['request_id'] ?? '' ) ) {
				if ( 'blocked' === (string) ( $cursor['status'] ?? '' ) ) {
					return;
				}
				self::schedule_flush( self::BATCH_PAUSE );
				return;
			}
			if ( self::is_active_full_index_delivery( $cursor ) ) {
				return;
			}

			$post_ids = self::all_public_post_ids();
			$typed_batches = self::full_typed_batches( $post_ids );
			if ( ! $typed_batches && ! self::readable_post_types() ) { return; }
			$batch_count = max( 1, count( $typed_batches ) );
			$cursor = array(
				'status' => 'queued',
				'request_id' => $request_id,
				'operation' => 'rebuild',
				'operation_source' => 'automatic_rebuild',
				'target_embedding_space_id' => sanitize_text_field( (string) ( $maintenance['target_embedding_space_id'] ?? '' ) ),
				'post_ids' => $post_ids,
				'typed_batches' => $typed_batches,
				'next_batch' => 0,
				'batch_count' => $batch_count,
				'attempts' => 0,
				'created_at' => gmdate( 'c' ),
			);
			if ( ! self::claim_full_index_delivery_cursor( $cursor ) ) {
				return;
			}
			self::schedule_flush( self::BATCH_PAUSE );
		}

		/**
		 * Sends one bounded full-index batch when a delivery cursor is active.
		 *
		 * @return array<string,mixed>|null
		 */
		private static function flush_full_index_delivery(): ?array {
			$cursor = self::get_maintenance_cursor();
			$request_id = sanitize_key( (string) ( $cursor['request_id'] ?? '' ) );
			if ( '' === $request_id ) {
				return null;
			}
			$raw_operation = sanitize_key( (string) ( $cursor['operation'] ?? '' ) );
			$raw_operation_source = sanitize_key( (string) ( $cursor['operation_source'] ?? '' ) );
			if ( 'delete' === $raw_operation && 'admin_delete' === $raw_operation_source ) {
				if ( self::compare_and_swap_full_index_delivery_cursor( $cursor, null ) ) {
					return null;
				}
				if ( self::get_maintenance_cursor() !== $cursor ) {
					return self::get_status();
				}
				self::schedule_flush( self::RETRY_SECONDS );

				return self::record_delivery_result(
					false,
					0,
					__( 'Site Knowledge delete cleanup is waiting for a local retry.', 'npcink-cloud-addon' ),
					'delete_cursor_cleanup_retry_scheduled'
				);
			}
			if ( ! empty( $cursor['pause_reason'] ) ) { return null; }
			if ( 'blocked' === sanitize_key( (string) ( $cursor['status'] ?? '' ) ) ) {
				return self::record_delivery_result(
					false,
					0,
					__( 'Site Knowledge full-index delivery is blocked after bounded retries.', 'npcink-cloud-addon' ),
					'full_index_delivery_blocked'
				);
			}

			$operation = sanitize_key( (string) ( $cursor['operation'] ?? 'rebuild' ) );
			$operation = in_array( $operation, array( 'start', 'rebuild' ), true ) ? $operation : 'rebuild';
			$operation_source = sanitize_key( (string) ( $cursor['operation_source'] ?? 'automatic_rebuild' ) );
			$operation_source = in_array( $operation_source, array( 'admin_start', 'admin_rebuild', 'admin_continue', 'automatic_rebuild' ), true )
				? $operation_source
				: 'automatic_rebuild';

			$post_ids = is_array( $cursor['post_ids'] ?? null )
				? array_values( array_filter( array_map( 'absint', $cursor['post_ids'] ) ) )
				: array();
			$batch_index = absint( $cursor['next_batch'] ?? 0 );
			$batch_count = max( 1, absint( $cursor['batch_count'] ?? 1 ) );
			if ( $batch_index >= $batch_count ) {
				$expected_cursor = $cursor;
				$cursor['status'] = 'completed';
				if ( ! self::compare_and_swap_full_index_delivery_cursor( $expected_cursor, null ) ) {
					return self::get_status();
				}
				self::schedule_buffer_after_full_index();
				// This recovery branch also finalizes a completed full-index
				// delivery, so it must clear dropped changes like the main path.
				self::clear_dropped_changes();
				$status = self::record_delivery_result( true, 0, '' );

				return self::record_manual_operation_progress( $cursor, 'completed', 0, $status );
			}

			if ( 'admin_start' === $operation_source && ! empty( $cursor['read_window'] ) && empty( $cursor['window_pinned'] )
				&& empty( $cursor['pending_run_id'] ) && ! empty( $cursor['typed_batches'][ $batch_index ] ) ) {
				if ( ! self::prepare_start_window( $cursor ) ) {
					self::schedule_flush( self::RETRY_SECONDS );
					return self::get_status();
				}
				$batch_count = $cursor['batch_count'];
			}
			$typed_batch = $cursor['typed_batches'][ $batch_index ] ?? array();
			$batch = empty( $typed_batch ) ? array_slice( $post_ids, $batch_index * self::MANUAL_INDEX_POSTS, self::MANUAL_INDEX_POSTS ) : array_column( $typed_batch, 'source_id' );
			$raw_pending_run_id = $cursor['pending_run_id'] ?? '';
			$pending_run_id = is_string( $raw_pending_run_id )
				? self::normalize_cloud_run_id( $raw_pending_run_id )
				: '';
			if ( '' !== $raw_pending_run_id && '' === $pending_run_id ) {
				return self::record_full_index_delivery_failure(
					$cursor,
					__( 'Cloud Site Knowledge run identifier is invalid.', 'npcink-cloud-addon' )
				);
			}
			if ( '' !== $pending_run_id ) {
				$client = new Npcink_Cloud_Runtime_Client();
				$run = $client->get_run( $pending_run_id, 'trace_site_knowledge_full_index_status_' . wp_generate_uuid4() );
				if ( is_wp_error( $run ) ) {
					return self::record_full_index_delivery_failure( $cursor, $run->get_error_message() );
				}
				$run_status = self::cloud_run_status( is_array( $run ) ? $run : array() );
				if ( in_array( $run_status, array( 'submitted', 'queued', 'running', 'processing', 'pending' ), true ) ) {
					$poll_generation = absint( $cursor['poll_generation'] ?? 0 ) + 1;
					if ( $poll_generation >= self::MAX_RUN_POLLS ) {
						return self::record_full_index_delivery_failure(
							$cursor,
							__( 'Cloud Site Knowledge run did not finish within the bounded polling window.', 'npcink-cloud-addon' )
						);
					}
					$expected_cursor = $cursor;
					$cursor['status'] = 'delivering';
					$cursor['poll_generation'] = $poll_generation;
					$cursor['last_polled_at'] = gmdate( 'c' );
					if ( ! self::compare_and_swap_full_index_delivery_cursor( $expected_cursor, $cursor ) ) {
						return self::get_status();
					}
					self::schedule_flush( 30 );
					$status = self::record_delivery_result( true, 0, '' );
					return self::record_manual_operation_progress( $cursor, 'delivering', 0, $status );
				}
				if ( ! in_array( $run_status, array( 'succeeded', 'success', 'completed' ), true ) ) {
					$code = $run['data']['run']['error_code'] ?? $run['data']['error_code'] ?? '';
					if ( in_array( $code, array( 'site_knowledge.index_budget_exhausted', 'site_knowledge.capacity_exhausted' ), true ) ) {
						$paused = $cursor;
						$paused['status'] = 'blocked';
						$paused['pause_reason'] = substr( $code, strlen( 'site_knowledge.' ) );
						unset( $paused['pending_run_id'] );
						if ( ! self::compare_and_swap_full_index_delivery_cursor( $cursor, $paused ) ) { return self::get_status(); }
						return self::record_manual_operation_progress( $paused, 'blocked', 0, self::record_delivery_result( false, 0, '', $paused['pause_reason'] ) );
					}
					return self::record_full_index_delivery_failure(
						$cursor,
						__( 'Cloud Site Knowledge maintenance run failed.', 'npcink-cloud-addon' )
					);
				}

				return self::complete_full_index_delivery_batch( $cursor, count( $batch ) );
			}

			$is_first_rebuild_batch = 'rebuild' === $operation && 0 === $batch_index;
			$sync_mode = $is_first_rebuild_batch ? 'rebuild' : 'refresh';
			$is_final = $batch_index === $batch_count - 1;
			$maintenance = array();
			if ( 'automatic_rebuild' === $operation_source ) {
				$maintenance = array(
					'action' => 'full_sync',
					'request_id' => $request_id,
					'batch_index' => $batch_index,
					'batch_count' => $batch_count,
					'is_final' => $is_final,
				);
			}
			$dispatch_started = hrtime( true );
			$result = self::request_site_knowledge_sync(
				$sync_mode,
				$is_first_rebuild_batch ? array() : $batch,
				$operation_source,
				$batch,
				'site_knowledge_' . ( 'automatic_rebuild' === $operation_source ? 'automatic' : $operation_source ) . '_' . $request_id . '_' . $batch_index,
				$maintenance,
				$typed_batch
			);
			if ( is_wp_error( $result ) ) {
				return self::record_full_index_delivery_failure( $cursor, $result->get_error_message() );
			}

			$result = is_array( $result ) ? $result : array();
			$slow_dispatch = hrtime( true ) - $dispatch_started >= 2000000000;
			$run_id = self::cloud_run_id( $result );
			if ( self::has_cloud_run_id( $result ) && '' === $run_id ) {
				return self::record_full_index_delivery_failure(
					$cursor,
					__( 'Cloud Site Knowledge run identifier is invalid.', 'npcink-cloud-addon' )
				);
			}
			if ( '' !== $run_id ) {
				$expected_cursor = $cursor;
				if ( $slow_dispatch && isset( $cursor['read_window'] ) ) {
					$cursor['read_pause'] = self::BATCH_PAUSE;
					$cursor['read_window'] = self::BACKGROUND_ITEMS;
					$cursor['fast_reads'] = 0;
				}
				$cursor['pending_run_id'] = $run_id;
				$cursor['status'] = 'delivering';
				$cursor['poll_generation'] = 0;
				unset( $cursor['last_polled_at'] );
				if ( ! self::compare_and_swap_full_index_delivery_cursor( $expected_cursor, $cursor ) ) {
					return self::get_status();
				}
				self::schedule_flush( ! empty( $cursor['window_pinned'] ) && 10 === $cursor['read_pause'] ? 10 : 30 );
				$status = self::record_delivery_result( true, 0, '' );
				return self::record_manual_operation_progress( $cursor, 'delivering', 0, $status );
			}

			return self::complete_full_index_delivery_batch( $cursor, count( $batch ), $slow_dispatch );
		}

		/**
		 * Advances the local delivery cursor only after Cloud completed one run.
		 *
		 * @param array<string,mixed> $cursor Delivery cursor.
		 * @param int                 $sent Sent public document count.
		 * @param bool $slow_dispatch Whether submission took at least two seconds.
		 * @return array<string,mixed>
		 */
		private static function complete_full_index_delivery_batch( array $cursor, int $sent, bool $slow_dispatch = false ): array {
			$expected_cursor = $cursor;
			$batch_index = absint( $cursor['next_batch'] ?? 0 );
			$batch_count = max( 1, absint( $cursor['batch_count'] ?? 1 ) );
			$is_final = $batch_index === $batch_count - 1;
			$pause = $cursor['read_pause'] ?? self::BATCH_PAUSE;
			if ( isset( $cursor['read_window'] ) && ( $slow_dispatch || ! empty( $cursor['attempts'] ) || ! empty( $cursor['poll_generation'] ) ) ) {
				$cursor['fast_reads'] = 0;
				$cursor['read_window'] = self::BACKGROUND_ITEMS;
				$pause = self::BATCH_PAUSE;
			}
			unset( $cursor['window_pinned'], $cursor['read_pause'], $cursor['poll_generation'] );
			$cursor['next_batch'] = $batch_index + 1;
			$cursor['attempts'] = 0;
			$cursor['status'] = $is_final ? 'completed' : 'delivering';
			unset( $cursor['pending_run_id'] );
			if ( $is_final ) {
				if ( ! self::compare_and_swap_full_index_delivery_cursor( $expected_cursor, null ) ) {
					return self::get_status();
				}
				self::schedule_buffer_after_full_index();
				// A completed full-index delivery has re-sent every public item,
				// so previously dropped changes no longer need an attention row.
				self::clear_dropped_changes();
			} else {
				if ( ! self::compare_and_swap_full_index_delivery_cursor( $expected_cursor, $cursor ) ) {
					return self::get_status();
				}
				self::schedule_flush( $pause );
			}

			$status = self::record_delivery_result( true, $sent, '' );

			return self::record_manual_operation_progress( $cursor, $is_final ? 'completed' : 'delivering', $sent, $status );
		}

		/**
		 * Records a bounded full-index delivery retry without dropping the cursor.
		 *
		 * @param array<string,mixed> $cursor Delivery cursor.
		 * @param string              $error Error message.
		 * @return array<string,mixed>
		 */
		private static function record_full_index_delivery_failure( array $cursor, string $error ): array {
			$expected_cursor = $cursor;
			$attempts = absint( $cursor['attempts'] ?? 0 ) + 1;
			$cursor['attempts'] = $attempts;
			$cursor['status'] = $attempts >= self::MAX_DELIVERY_ATTEMPTS ? 'blocked' : 'retrying';
			unset( $cursor['pending_run_id'] );
			if ( ! self::compare_and_swap_full_index_delivery_cursor( $expected_cursor, $cursor ) ) {
				return self::get_status();
			}
			if ( $attempts < self::MAX_DELIVERY_ATTEMPTS ) {
				self::schedule_flush( self::RETRY_SECONDS );
			}

			$status = self::record_delivery_result(
				false,
				0,
				$error,
				$attempts >= self::MAX_DELIVERY_ATTEMPTS ? 'full_index_delivery_blocked' : 'full_index_delivery_retry_scheduled'
			);

			return self::record_manual_operation_progress( $cursor, (string) $cursor['status'], 0, $status );
		}

			/**
			 * Reads a bounded Cloud run identifier from the standard envelope.
			 *
			 * @param array<string,mixed> $response Cloud response.
			 * @return string
			 */
			private static function cloud_run_id( array $response ): string {
				$data = is_array( $response['data'] ?? null ) ? $response['data'] : array();
				$value = array_key_exists( 'run_id', $data ) ? $data['run_id'] : ( $response['run_id'] ?? '' );

				return is_string( $value ) ? self::normalize_cloud_run_id( $value ) : '';
			}

			/**
			 * Determines whether the Cloud envelope explicitly contains a run id.
			 *
			 * @param array<string,mixed> $response Cloud response.
			 * @return bool
			 */
			private static function has_cloud_run_id( array $response ): bool {
				$data = is_array( $response['data'] ?? null ) ? $response['data'] : array();

				return array_key_exists( 'run_id', $data ) || array_key_exists( 'run_id', $response );
			}

			/**
			 * Normalizes a Cloud run id without changing its case.
			 *
			 * @param string $value Raw Cloud run id.
			 * @return string
			 */
			private static function normalize_cloud_run_id( string $value ): string {
				return 1 === preg_match( '/\A[A-Za-z0-9._:-]+\z/', $value ) ? $value : '';
			}

			/**
			 * Reads a bounded Cloud run status from the standard envelope.
			 *
			 * @param array<string,mixed> $response Cloud response.
			 * @return string
			 */
			private static function cloud_run_status( array $response ): string {
				$data = is_array( $response['data'] ?? null ) ? $response['data'] : array();
				$run = is_array( $data['run'] ?? null ) ? $data['run'] : array();

				return sanitize_key( (string) ( $run['status'] ?? $data['status'] ?? $response['status'] ?? '' ) );
			}

		/**
		 * Keeps reconcile cron aligned with Cloud configuration.
		 *
		 * @return void
		 */
			public static function sync_schedule(): void {
			if ( ! function_exists( 'wp_next_scheduled' ) ) {
				return;
			}

				if ( self::is_enabled() ) {
				$next_reconcile = wp_next_scheduled( self::RECONCILE_HOOK );
				if (
					false !== $next_reconcile
					&& function_exists( 'wp_get_schedule' )
					&& 'hourly' !== wp_get_schedule( self::RECONCILE_HOOK )
					&& function_exists( 'wp_clear_scheduled_hook' )
				) {
					wp_clear_scheduled_hook( self::RECONCILE_HOOK );
					$next_reconcile = false;
				}
					if ( false === $next_reconcile && function_exists( 'wp_schedule_event' ) ) {
						wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::RECONCILE_HOOK );
					}
					return;
			}

			self::initialize_delivery_coverage();
			$pending_cleanup = self::has_pending_source_operations();
			if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( self::RECONCILE_HOOK );
				if ( ! $pending_cleanup ) {
					wp_clear_scheduled_hook( self::FLUSH_HOOK );
					wp_clear_scheduled_hook( self::FLUSH_HOOK, array( self::ARTICLE_CHANGE ) );
				}
			}
			if ( $pending_cleanup ) {
				self::schedule_flush( 30 );
			}
		}

		/**
		 * Resumes paused delivery after an explicit local permission change.
		 *
		 * This is intentionally separate from bootstrap schedule synchronization so
		 * ordinary WordPress requests do not read two usually absent options.
		 *
		 * @return void
		 */
		public static function resume_pending_delivery(): void {
			self::schedule_articles();
			if ( ! self::is_enabled() ) {
				return;
			}

			$cursor = self::get_maintenance_cursor();
			$buffer = self::get_buffer();
			if ( self::is_active_full_index_delivery( $cursor ) || ! empty( $buffer['post_ids'] ) || self::has_pending_source_operations() ) {
				self::schedule_flush( 1 );
			}
		}

		/**
		 * Buffers changed post ids.
		 *
		 * @param array<int,int> $post_ids Post ids.
		 * @param bool $allow_eviction Whether live changes may replace older buffered ids.
		 * @return bool Whether every change was retained in the bounded buffer.
		 */
		private static function buffer_post_ids( array $post_ids, bool $allow_eviction = true, int $tries = 3 ): bool {
			if ( ! self::is_enabled() ) {
				return false;
			}

			$clean = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
			$sources = self::source_lifecycle_summary()['items'];
			$clean = array_values( array_filter( $clean, static function ( $id ) use ( $sources ) {
				if ( ! $sources ) { return true; }
				$post = get_post( $id );
				$type = 'attachment' === ( $post->post_type ?? '' ) ? 'media' : ( $post->post_type ?? '' );
				return ! isset( $sources[ $type . ':' . $id ] );
			} ) );
			if ( empty( $clean ) ) {
				return true;
			}

			$buffer = self::get_buffer();
			$merged = array_values( array_unique( array_merge( $buffer['post_ids'], $clean ) ) );
			$dropped = max( 0, count( $merged ) - self::MAX_BUFFER_ITEMS );
			if ( $dropped ) {
				if ( ! $allow_eviction ) {
					self::schedule_flush( self::DEBOUNCE_SECONDS );
					return false;
				}
				// Overflow can occur on an editor save. Never hydrate 500 post bodies to find an eviction.
				$lookup = array( 'post__in' => $merged, 'fields' => 'ids', 'posts_per_page' => count( $merged ), 'no_found_rows' => true, 'orderby' => 'none' );
				$public = array_fill_keys( get_posts( array( 'post_type' => self::post_types(), 'post_status' => 'publish', 'has_password' => false ) + $lookup ), true );
				$media = array_fill_keys( get_posts( array( 'post_type' => 'attachment', 'post_status' => array( 'inherit', 'publish' ) ) + $lookup ), true );
				$parents = array_fill_keys( array_column( $buffer['comment_changes'], 'post_id' ), true );
				foreach ( $merged as $offset => $candidate ) {
					if ( count( $merged ) <= self::MAX_BUFFER_ITEMS ) { break; }
					if ( ! isset( $parents[ $candidate ] ) && ( isset( $media[ $candidate ] ) || isset( $public[ $candidate ] ) ) ) { unset( $merged[ $offset ] ); }
				}
				if ( count( $merged ) > self::MAX_BUFFER_ITEMS ) {
					// If every public candidate has comments, still prefer a withdrawal over an edit.
					$protected = array_column( array_filter( $buffer['comment_changes'], static fn( $c ) => ! empty( $c['withdraw'] ) ), 'post_id' );
					foreach ( $merged as $offset => $candidate ) {
						if ( count( $merged ) <= self::MAX_BUFFER_ITEMS ) { break; }
						if ( ! in_array( $candidate, $protected, true ) && isset( $public[ $candidate ] ) ) { unset( $merged[ $offset ] ); }
					}
				}
				$merged = array_slice( array_values( $merged ), -self::MAX_BUFFER_ITEMS );
			}
			if ( $merged === array_values( $buffer['post_ids'] ) ) {
				if ( $dropped ) { self::record_dropped_changes( $dropped ); }
				self::schedule_flush( self::DEBOUNCE_SECONDS );
				return ! array_diff( $clean, $merged );
			}

			if ( ! self::save_buffer( $merged, $buffer['attempts'], empty( $buffer['post_ids'] ), null, $buffer ) ) {
				if ( $tries > 0 ) { return self::buffer_post_ids( $post_ids, $allow_eviction, $tries - 1 ); }
				self::record_dropped_changes( count( $clean ) );
				return false;
			}
			if ( $dropped ) { self::record_dropped_changes( $dropped ); }
			if ( ! $allow_eviction && ! empty( array_diff( $merged, self::get_buffer()['post_ids'] ) ) ) {
				return false;
			}
			update_option(
				self::STATUS_OPTION,
				array_merge(
					self::get_status(),
					array(
						'last_changed_at' => gmdate( 'c' ),
						'last_post_id' => (int) end( $clean ),
						'buffer_count' => count( $merged ),
					)
				),
				false
			);
			self::schedule_flush( self::DEBOUNCE_SECONDS );

			return ! array_diff( $clean, $merged );
		}

		/**
		 * Reads the durable reconciliation cursor.
		 *
		 * @return array{modified_gmt:string,post_id:int}
		 */
		private static function get_reconciliation_cursor(): array {
			$cursor = get_option( self::RECONCILIATION_OPTION, array() );
			$cursor = is_array( $cursor ) ? $cursor : array();
			$modified_gmt = sanitize_text_field( (string) ( $cursor['modified_gmt'] ?? '' ) );

			return array(
				'modified_gmt' => $modified_gmt,
				'post_id' => '' === $modified_gmt ? 0 : absint( $cursor['post_id'] ?? 0 ),
			);
		}

		/**
		 * Returns one stable ascending reconciliation page.
		 *
		 * The `(modified_gmt, ID)` watermark is applied before LIMIT so a full
		 * page sharing one modification second cannot stall the next scan.
		 *
		 * @param array{modified_gmt:string,post_id:int} $cursor Cursor.
		 * @return array<int,mixed>|null Null on an unavailable or failed read.
		 */
		private static function query_reconciliation_posts( array $cursor ): ?array {
			global $wpdb;
			$modified_gmt = (string) ( $cursor['modified_gmt'] ?? '' );
			$post_id = absint( $cursor['post_id'] ?? 0 );
			$post_types = array_merge( self::readable_post_types(), array( 'attachment' ) );

			if ( ! is_object( $wpdb ) || empty( $wpdb->posts ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
				return null;
			}
			$type_placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
			$sql = "SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE post_status IN (%s, %s) AND post_type IN ({$type_placeholders})";
			$params = array_merge( array( 'publish', 'inherit' ), $post_types );
			if ( '' !== $modified_gmt ) {
				$sql .= ' AND (post_modified_gmt > %s OR (post_modified_gmt = %s AND ID > %d))';
				$params = array_merge( $params, array( $modified_gmt, $modified_gmt, $post_id ) );
			}
			$sql .= ' ORDER BY post_modified_gmt ASC, ID ASC LIMIT %d';
			$params[] = self::RECONCILE_POSTS;
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders and values are assembled immediately above.
			$prepared = $wpdb->prepare( $sql, $params );
			if ( ! is_string( $prepared ) || '' === $prepared ) {
				return null;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded reconciliation read uses the prepared cursor query above.
			$results = $wpdb->get_results( $prepared );

			return is_array( $results ) && empty( $wpdb->last_error ) ? $results : null;
		}

		/**
		 * Requests a Cloud Site Knowledge refresh for changed posts.
		 *
			 * @param array<int,int>      $post_ids Cloud delete/refresh post ids.
			 * @param string              $operation_source Bounded delivery source.
			 * @param array<int,int>|null $document_post_ids Public documents to include.
			 * @param string              $idempotency_key Stable batch idempotency key.
		 * @return array<string,mixed>|WP_Error
		 */
			private static function request_site_knowledge_sync( string $sync_mode, array $post_ids, string $operation_source = 'change_bridge', ?array $document_post_ids = null, string $idempotency_key = '', array $maintenance = array(), array $typed_batch = array(), array $sent_comments = array() ) {
				$sync_mode = sanitize_key( $sync_mode );
				if ( ! in_array( $sync_mode, array( 'refresh', 'rebuild', 'delete' ), true ) ) {
					return new WP_Error(
						'cloud_site_knowledge_sync_mode_not_allowed',
						__( 'Site Knowledge sync mode must be refresh, rebuild, or delete.', 'npcink-cloud-addon' ),
						array( 'status' => 400 )
					);
				}
				$post_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
				$document_post_ids = is_array( $document_post_ids ) ? $document_post_ids : $post_ids;
				$document_post_ids = array_values( array_unique( array_filter( array_map( 'absint', $document_post_ids ) ) ) );
				$media_ids = array_column( array_filter( $typed_batch, static function ( $item ) { return 'media' === $item['source_type']; } ), 'source_id' );
				$post_ids = array_values( array_filter( $post_ids, static function ( $id ) use ( $media_ids ) {
					return ! in_array( $id, $media_ids, true ) && 'attachment' !== ( get_post( $id )->post_type ?? '' );
				} ) );
				$limit    = 'change_bridge' === $operation_source ? self::MAX_BATCH_ITEMS : self::MANUAL_INDEX_POSTS;
				$documents = 'delete' === $sync_mode ? array() : self::collect_documents( $document_post_ids, $limit );
				if ( null === $documents ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
				$withdrawn_posts = array();
				if ( 'refresh' === $sync_mode ) {
					$delivered = array_column( $documents, 'post_id' );
					foreach ( $post_ids as $id ) {
						$post = get_post( $id );
						if ( ! self::is_public_post( $post ) ) {
							$withdrawn_posts[] = $id;
							continue;
						}
						if ( ! in_array( $id, $delivered, true ) && ! isset( self::source_lifecycle_summary()['items'][ $post->post_type . ':' . $id ] ) ) {
							return new WP_Error( 'cloud_site_knowledge_incomplete_public_delivery', __( 'Public source collection is incomplete; retry without withdrawing existing indexes.', 'npcink-cloud-addon' ) );
						}
					}
				}
				$payload = array(
					'ability_name' => 'npcink-cloud/site-knowledge-sync',
					'contract_version' => 'site_knowledge_sync.v1',
					'execution_pattern' => 'whole_run_offload',
					'input' => array(
						'contract_version' => 'site_knowledge_sync.v1',
						'sync_mode' => $sync_mode,
						'operation_source' => sanitize_key( $operation_source ),
						'post_ids' => $post_ids,
						'max_posts' => $limit,
						'documents' => $documents,
						'write_posture' => 'suggestion_only',
						'direct_wordpress_write' => false,
					),
					'data_classification' => 'public_site_content',
					'storage_mode' => 'result_only',
					'retention_ttl' => DAY_IN_SECONDS,
					'timeout_seconds' => 60,
					'retry_max' => 1,
					'policy' => array(
						'allow_fallback' => true,
					),
				);
				if ( 'refresh' === $sync_mode ) {
					$payload['input']['withdrawn_post_ids'] = $withdrawn_posts;
					$payload['input']['withdrawn_comment_ids'] = array();
					if ( 'change_bridge' === $operation_source ) {
						$approved = array();
						foreach ( $sent_comments as $id => $change ) {
							$parent_id = absint( $change['post_id'] ?? 0 );
							if ( ! in_array( $parent_id, $post_ids, true ) || absint( $id ) < 1 ) {
								continue;
							}
							$comment = function_exists( 'get_comment' ) ? get_comment( absint( $id ) ) : null;
							if ( is_object( $comment ) && $parent_id !== absint( $comment->comment_post_ID ) ) {
								return new WP_Error( 'cloud_site_knowledge_comment_parent_changed', __( 'Comment parent changed during collection; retry delivery.', 'npcink-cloud-addon' ) );
							}
							if ( ! is_object( $comment ) || ! in_array( (string) $comment->comment_approved, array( '1', 'approve', 'approved' ), true ) || ! self::is_public_post( get_post( $parent_id ) ) ) {
								$payload['input']['withdrawn_comment_ids'][] = absint( $id );
								continue;
							}
							$approved[ $id ] = $parent_id;
						}
						$rows = self::guest_rows( 'comments', array_keys( $approved ) );
						foreach ( $approved as $id => $parent_id ) {
							$document = self::guest_comment( $rows[ $id ] ?? array(), $parent_id );
							if ( ! $document ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
							$payload['input']['comments'][] = $document;
						}
					}
				}
				$media = array();
				$sources = self::source_lifecycle_summary()['items'];
				foreach ( $document_post_ids as $id ) {
					if ( isset( $sources['media:' . $id] ) ) { continue; }
					$post = get_post( $id );
					if ( is_object( $post ) && 'attachment' === $post->post_type ) {
						if ( ! self::eligible_source( array( 'source_type' => 'media', 'source_id' => $id ) ) ) { continue; }
						$item = self::media_document( $id );
						if ( ! $item ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
						$media[] = $item;
					}
				}
				if ( $media ) {
					$payload['input']['media_items'] = $media;
					$payload['input']['post_ids'] = array_values( array_filter( $post_ids, static function ( $id ) { return 'attachment' !== ( get_post( $id )->post_type ?? '' ); } ) );
					if ( ! $documents && empty( $payload['input']['comments'] ) && ! $withdrawn_posts && empty( $payload['input']['withdrawn_comment_ids'] ) ) {
						unset( $payload['input']['post_ids'], $payload['input']['documents'] );
					} elseif ( 'refresh' === $sync_mode ) {
						// A normal mixed buffer splits before dispatch, preserving pure-media replacement.
						$image_payload = $payload;
						unset( $image_payload['input']['post_ids'], $image_payload['input']['documents'], $image_payload['input']['comments'], $image_payload['input']['withdrawn_post_ids'], $image_payload['input']['withdrawn_comment_ids'] );
						$image_result = self::dispatch_mutation( $image_payload );
						if ( is_wp_error( $image_result ) ) { return $image_result; }
						unset( $payload['input']['media_items'] );
					}
				}
				if ( ! empty( $maintenance ) ) {
					$payload['input']['maintenance'] = $maintenance;
				}
				if ( '' === $idempotency_key && 'change_bridge' === $operation_source ) {
					$idempotency_key = self::change_batch_idempotency_key( $payload['input'] );
				}

				return self::dispatch_mutation( $payload, $idempotency_key );
			}

			/**
			 * Builds a stable key for one exact payload within a delivery batch.
			 *
			 * Uncertain retries retain the batch identity. A later accepted batch must
			 * not reuse an earlier withdrawal merely because its bytes are identical.
			 *
			 * @param array<string,mixed> $input Bounded Site Knowledge input.
			 * @return string
			 */
			private static function change_batch_idempotency_key( array $input ): string {
				$delivery_id = self::get_buffer()['delivery_id'];
				// Legacy pending buffers retain their pre-upgrade retry key.
				$encoded = wp_json_encode( '' === $delivery_id ? $input : array( 'delivery_id' => $delivery_id, 'input' => $input ) );
				if ( ! is_string( $encoded ) || '' === $encoded ) {
					return 'site_knowledge_change_' . wp_generate_uuid4();
				}

				return 'site_knowledge_change_' . substr( hash( 'sha256', $encoded ), 0, 32 );
			}

		/**
		 * Collects bounded public document manifests.
		 *
		 * @param array<int,int> $post_ids Post ids.
		 * @return array<int,array<string,mixed>>|null
		 */
		private static function collect_documents( array $post_ids, int $limit = self::MAX_BATCH_ITEMS ): ?array {
			$documents = array();
			$sources = self::source_lifecycle_summary()['items'];
			$ids = array_slice( $post_ids, 0, $limit );
			self::prime_documents( $ids );
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				if ( ! self::is_public_post( $post ) || isset( $sources[ $post->post_type . ':' . $id ] ) ) { continue; }
				$document = self::$post_document_memo[ $id ] ?? array();
				if ( ! $document ) { return null; }
				$documents[] = $document;
			}
			return $documents;
		}

			/**
			 * Returns bounded public post/page ids for manual index operations.
			 *
			 * @return array<int,int>
			 */
			private static function all_public_post_ids(): array {
				$types = self::readable_post_types();
				if ( ! $types || ! function_exists( 'get_posts' ) ) {
					return array();
				}

				$posts = get_posts(
					array(
						'post_type' => $types,
						'has_password' => false,
						'post_status' => 'publish',
						'posts_per_page' => self::MANUAL_MAX_POSTS,
						'orderby' => 'modified',
						'order' => 'DESC',
						'fields' => 'ids',
						'no_found_rows' => true,
					)
				);

				return is_array( $posts )
					? array_slice( array_values( array_unique( array_filter( array_map( 'absint', $posts ) ) ) ), 0, self::MANUAL_MAX_POSTS )
					: array();
			}

		/** Read only requested identities, as a separate visitor; context=view alone is not anonymous. */
		private static function guest_rows( string $route, array $ids, array $required = array() ): array {
			$fields = array(
				'posts' => 'id,type,status,title,content,link,_links,_embedded',
				'pages' => 'id,type,status,title,content,link,_links,_embedded',
				'comments' => 'id,post,status,content,link',
				'media' => 'id,post,status,title,caption,description,alt_text,source_url',
			);
			$rows = array();
			foreach ( array_chunk( array_unique( $ids ), self::MAX_BATCH_ITEMS ) as $chunk ) {
				$query = '?context=view&_fields=' . $fields[ $route ] . '&include=' . implode( ',', array_map( 'absint', $chunk ) ) . '&per_page=' . count( $chunk );
				$oversize = false;
				$text_route = in_array( $route, array( 'posts', 'pages' ), true );
				$fallback_ids = $text_route ? $chunk : array();
				if ( $required ) { $fallback_ids = array_values( array_intersect( $fallback_ids, $required ) ); }
				$response = self::guest_request( rest_url( 'wp/v2/' . $route ), $query . ( $text_route ? '&_embed=wp:term' : '' ), $fallback_ids, $oversize, $required[0] ?? 0 );
				if ( $oversize && $required && count( $chunk ) > self::BACKGROUND_ITEMS ) {
					return self::guest_rows( $route, $fallback_ids, $required );
				}
				if ( $oversize && count( $chunk ) > 1 && count( $chunk ) <= self::BACKGROUND_ITEMS ) {
					foreach ( array_chunk( $chunk, (int) ceil( count( $chunk ) / 2 ) ) as $half ) {
						$rows += self::guest_rows( $route, $half, $required );
						if ( $required && self::$single_page_window ) { break; }
					}
					continue;
				}
				if ( ! is_array( $response ) || array_values( $response ) !== $response ) { return array(); }
				foreach ( $response as $row ) {
					$id = $row['id'] ?? null;
					if ( ! is_array( $row ) || ! is_int( $id ) || ! in_array( $id, $chunk, true ) || isset( $rows[ $id ] ) ) { return array(); }
					$rows[ $id ] = $row;
				}
			}
			return $rows;
		}

		/** Only invoked for the current delivery, never while planning a site-wide cursor. */
		private static function prime_documents( array $ids, array $required = array() ): void {
			$groups = array();
			$attachments = array();
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				if ( 'attachment' === ( $post->post_type ?? '' ) && ! isset( self::$guest_media[ $id ] ) && self::eligible_source( array( 'source_id' => $id, 'source_type' => 'media' ) ) ) {
					$attachments[] = $id;
					self::$guest_media[ $id ] = array();
				}
				if ( ! self::is_public_post( $post ) || isset( self::$post_document_memo[ $id ] ) ) { continue; }
				self::$post_document_memo[ $id ] = array();
				if ( in_array( $post->post_type, self::DEFAULT_POST_TYPES, true ) ) { $groups[ $post->post_type ][] = $id; }
			}
			self::$guest_media = self::guest_rows( 'media', $attachments ) + self::$guest_media;
			foreach ( $groups as $type => $group ) {
				if ( $required && self::$single_page_window ) { break; }
				$rows = self::guest_rows( $type . 's', $group, $required );
				$current = self::current_guest_ids( array_keys( $rows ), $type );
				foreach ( array_intersect_key( $rows, $current ) as $id => $row ) {
					$post = get_post( $id );
					$text = self::guest_post_text( $post, $row, $id, $type, false );
					if ( null === $text ) { continue; }
					list( $title, $body ) = $text;
					$delivery_evidence = array();
					$content = self::byte_limit( $body, self::MAX_POST_TEXT_BYTES, $delivery_evidence );
					$terms = array( 'category' => array(), 'post_tag' => array() );
					foreach ( (array) ( $row['_embedded']['wp:term'] ?? array() ) as $taxonomy ) {
						foreach ( (array) $taxonomy as $term ) {
							$key = $term['taxonomy'] ?? null;
							if ( is_string( $key ) && isset( $terms[ $key ] ) && count( $terms[ $key ] ) < self::MAX_TAXONOMY_TERMS && is_string( $term['name'] ?? null ) ) {
								$terms[ $key ][] = self::bounded_text( $term['name'], 50 );
							}
						}
					}
					self::$post_document_memo[ $id ] = array(
						'id' => 'wp_post_' . $id, 'source' => 'wordpress', 'kind' => 'post', 'post_id' => $id,
						'post_type' => $type, 'post_status' => 'publish', 'title' => self::byte_limit( $title, 200 ),
						'url' => self::guest_link( $row ), 'modified_gmt' => sanitize_text_field( (string) ( $post->post_modified_gmt ?? '' ) ),
						'excerpt' => self::byte_limit( $content, 300 ),
						'content_excerpt' => $content, 'delivery_evidence' => $delivery_evidence, 'taxonomies' => $terms,
					);
				}
			}
		}

		private static function post_document( $post ): array {
			self::prime_documents( array( (int) $post->ID ) );
			return self::$post_document_memo[ $post->ID ] ?? array();
		}

		/**
		 * Captures the exact local document versions represented by one batch.
		 *
		 * @param array<int,int> $post_ids Post ids.
		 * @return array<int,string>
		 */
		private static function delivery_fingerprints( array $post_ids ): array {
			$fingerprints = array();
			foreach ( $post_ids as $post_id ) {
				$post_id = absint( $post_id );
				if ( $post_id > 0 ) {
					$fingerprints[ $post_id ] = self::delivery_fingerprint( $post_id );
				}
			}

			return $fingerprints;
		}

		/**
		 * Returns a non-secret fingerprint of the public document sent to Cloud.
		 *
		 * @param int $post_id Post id.
		 * @return string
		 */
		private static function delivery_fingerprint( int $post_id ): string {
			$post = function_exists( 'get_post' ) ? get_post( $post_id ) : null;
			if ( is_object( $post ) && 'attachment' === $post->post_type ) {
				// ALT and other delivered media metadata can change without a post revision.
				$document = self::media_document( $post_id ) ?? array( 'post_id' => $post_id, 'missing' => true );
			} else {
				$document = self::is_public_post( $post ) ? self::post_document( $post ) : array( 'post_id' => $post_id, 'missing' => true );
			}
			// Observational counters do not create a new semantic content revision.
			unset( $document['delivery_evidence'] );
			$changes = array_filter( self::get_buffer()['comment_changes'], static function ( $item ) use ( $post_id ) { return $post_id === absint( $item['post_id'] ?? 0 ); } );
			if ( $changes ) {
				$document['comment_changes'] = $changes;
			}
			$encoded = wp_json_encode( $document );
			if ( ! is_string( $encoded ) || '' === $encoded ) {
				return 'unencodable_' . wp_generate_uuid4();
			}

			return hash( 'sha256', $encoded );
		}

		/**
		 * Removes only post versions that still match the delivered batch.
		 *
		 * @param array<int,int>    $buffered_post_ids Latest buffered post ids.
		 * @param array<int,int>    $attempted_post_ids Attempted batch ids.
		 * @param array<int,string> $sent_fingerprints Sent document fingerprints.
		 * @return array<int,int>
		 */
		private static function remaining_after_delivery( array $buffered_post_ids, array $attempted_post_ids, array $sent_fingerprints ): array {
			// The verification below must observe post state as of after the
			// remote delivery, not the memoized pre-send documents.
			self::$post_document_memo = self::$guest_media = array();

			if ( function_exists( 'wp_cache_delete' ) ) {
				foreach ( $attempted_post_ids as $id ) {
					wp_cache_delete( $id, 'posts' );
					wp_cache_delete( $id, 'post_meta' );
				}
			}
			self::prime_documents( $attempted_post_ids );
			$attempted_lookup = array_fill_keys( array_map( 'absint', $attempted_post_ids ), true );
			$remaining = array();
			foreach ( $buffered_post_ids as $post_id ) {
				$post_id = absint( $post_id );
				if ( $post_id <= 0 ) {
					continue;
				}
				if ( empty( $attempted_lookup[ $post_id ] ) ) {
					$remaining[] = $post_id;
					continue;
				}

				$sent_fingerprint = (string) ( $sent_fingerprints[ $post_id ] ?? '' );
				$current_fingerprint = self::delivery_fingerprint( $post_id );
				if ( '' === $sent_fingerprint || ! hash_equals( $sent_fingerprint, $current_fingerprint ) ) {
					$remaining[] = $post_id;
				}
			}

			return array_values( array_unique( $remaining ) );
		}

		/**
		 * Retains failed work, rotating exhausted batches into hourly recovery.
		 *
		 * @param array<string,mixed> $buffer Buffer payload.
		 * @param array<int,int>      $attempted_post_ids Attempted batch ids.
		 * @param string             $error Error message.
		 * @return array<string,mixed>
		 */
		private static function retry_buffer( array $buffer, array $attempted_post_ids, string $error ): array {
			$latest_buffer = self::get_buffer();
			$attempts = min( self::MAX_DELIVERY_ATTEMPTS, max( $buffer['attempts'], $latest_buffer['attempts'] ) + 1 );
			$post_ids = $latest_buffer['post_ids'];
			$delay = self::RETRY_SECONDS;
			if ( $attempts >= self::MAX_DELIVERY_ATTEMPTS ) {
				// Keep identities/revisions, but let later work reach the next batch.
				$post_ids = array_merge( array_diff( $post_ids, $attempted_post_ids ), array_intersect( $post_ids, $attempted_post_ids ) );
				$delay = HOUR_IN_SECONDS;
			}
			self::save_buffer( $post_ids, $attempts, false, $attempts >= self::MAX_DELIVERY_ATTEMPTS ? time() + $delay : 0, $latest_buffer );
			self::schedule_flush( $delay );

			return self::record_delivery_result( false, 0, $error, 'delivery_failed_retry_scheduled' );
		}

		/**
		 * Schedules one flush, advancing an existing later event when needed.
		 *
		 * @param int $delay Delay in seconds.
		 * @return void
		 */
		private static function schedule_flush( int $delay, array $args = array() ): void {
			if ( ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_single_event' ) ) {
				return;
			}

			$timestamp = time() + max( 0, $delay );
			$next = wp_next_scheduled( self::FLUSH_HOOK, $args );
			if ( false === $next ) {
				wp_schedule_single_event( $timestamp, self::FLUSH_HOOK, $args );
				return;
			}

			if ( (int) $next > $timestamp && function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( self::FLUSH_HOOK, $args );
				$scheduled = wp_schedule_single_event( $timestamp, self::FLUSH_HOOK, $args );
				if ( false === $scheduled || is_wp_error( $scheduled ) ) {
					wp_schedule_single_event( (int) $next, self::FLUSH_HOOK, $args );
				}
			}
		}

		/**
		 * Records latest delivery result.
		 *
		 * @param bool   $ok Whether Cloud accepted the request.
		 * @param int    $sent Sent post count.
		 * @param string $error Error message.
		 * @return array<string,mixed>
		 */
		private static function record_delivery_result( bool $ok, int $sent, string $error, string $error_code = '' ): array {
			$buffer = self::get_buffer();
			$status = array_merge(
				self::get_status(),
				array(
					'last_delivery_ok' => $ok,
					'last_delivered_at' => $ok ? gmdate( 'c' ) : (string) ( self::get_status()['last_delivered_at'] ?? '' ),
					'last_delivery_error' => $ok ? '' : sanitize_text_field( $error ),
					'last_error_code' => $ok ? '' : sanitize_key( $error_code ),
					'last_error_at' => $ok ? '' : gmdate( 'c' ),
					'last_sent_count' => $ok ? max( 0, $sent ) : 0,
					'total_sent' => absint( self::get_status()['total_sent'] ?? 0 ) + ( $ok ? max( 0, $sent ) : 0 ),
					'buffer_count' => count( $buffer['post_ids'] ),
				)
			);
			update_option( self::STATUS_OPTION, $status, false );

			return $status;
		}

		/**
		 * Records bounded delivery changes that could no longer be retained.
		 *
		 * @param int $count Dropped change count.
		 * @return void
		 */
		private static function record_dropped_changes( int $count ): void {
			if ( $count < 1 ) {
				return;
			}

			$status = self::get_status();
			$status['dropped_count'] = absint( $status['dropped_count'] ?? 0 ) + $count;
			$status['last_dropped_at'] = gmdate( 'c' );
			update_option( self::STATUS_OPTION, $status, false );
		}

		/**
		 * Clears the dropped-change attention fact after a successful full-index
		 * delivery has re-sent all public content.
		 *
		 * @return void
		 */
		private static function clear_dropped_changes(): void {
			$status = self::get_status();
			if ( empty( $status['dropped_count'] ) && '' === (string) ( $status['last_dropped_at'] ?? '' ) ) {
				return;
			}

			$status['dropped_count'] = 0;
			$status['last_dropped_at'] = '';
			update_option( self::STATUS_OPTION, $status, false );
		}

		/**
		 * Records the latest administrator index action.
		 *
		 * @param string $operation Operation slug.
		 * @param bool   $ok Whether Cloud accepted the request.
		 * @param int    $sent Public post count sent.
		 * @param string $error Error message.
		 * @param string $error_code Error code.
		 * @param int    $batch_count Number of bounded Cloud delivery batches.
		 * @return array<string,mixed>
		 */
		private static function record_manual_operation_result( string $operation, bool $ok, int $sent, string $error, string $error_code = '', int $batch_count = 1 ): array {
			$status = self::record_delivery_result( $ok, $sent, $error, $error_code );
			$status = array_merge(
				$status,
				array(
					'last_index_action' => sanitize_key( $operation ),
					'last_index_action_at' => gmdate( 'c' ),
					'last_index_action_status' => $ok ? 'completed' : 'failed',
					'last_index_action_selected_count' => max( 0, $sent ),
					'last_index_action_sent_count' => max( 0, $sent ),
					'last_index_action_batch_count' => max( 0, $batch_count ),
				)
			);
			update_option( self::STATUS_OPTION, $status, false );

			return $status;
		}

		/**
		 * Records a manual full-index request without claiming delivery completed.
		 *
		 * @param string $operation Operation slug.
		 * @param int    $selected Public post count selected for delivery.
		 * @param int    $batch_count Number of bounded delivery batches.
		 * @return array<string,mixed>
		 */
		private static function record_manual_operation_queued( string $operation, int $selected, int $batch_count ): array {
			$status = array_merge(
				self::get_status(),
				array(
					'last_index_action' => sanitize_key( $operation ),
					'last_index_action_at' => gmdate( 'c' ),
					'last_index_action_status' => 'queued',
					'last_index_action_selected_count' => max( 0, $selected ),
					'last_index_action_sent_count' => 0,
					'last_index_action_batch_count' => max( 1, $batch_count ),
				)
			);
			update_option( self::STATUS_OPTION, $status, false );

			return $status;
		}

		/**
		 * Updates shallow administrator progress for a manual delivery cursor.
		 *
		 * @param array<string,mixed> $cursor Delivery cursor.
		 * @param string              $state Progress state.
		 * @param int                 $sent_delta Newly completed public documents.
		 * @param array<string,mixed> $status Latest delivery status.
		 * @return array<string,mixed>
		 */
		private static function record_manual_operation_progress( array $cursor, string $state, int $sent_delta, array $status ): array {
			$operation_source = sanitize_key( (string) ( $cursor['operation_source'] ?? '' ) );
			if ( ! in_array( $operation_source, array( 'admin_start', 'admin_rebuild', 'admin_continue' ), true ) ) {
				return $status;
			}

			$operation = sanitize_key( (string) ( $cursor['operation'] ?? '' ) );
			$selected = $cursor['planned_items'] ?? count( (array) ( $cursor['post_ids'] ?? array() ) );
			$status = array_merge(
				$status,
				array(
					'last_index_action' => in_array( $operation, array( 'start', 'rebuild' ), true ) ? $operation : 'rebuild',
					'last_index_action_status' => sanitize_key( $state ),
					'last_index_action_selected_count' => $selected,
					'last_index_action_sent_count' => $sent_delta > 0
						? min(
							$selected,
							absint( $status['last_index_action_sent_count'] ?? 0 ) + $sent_delta
						)
						: absint( $status['last_index_action_sent_count'] ?? 0 ),
					'last_index_action_batch_count' => max( 1, absint( $cursor['batch_count'] ?? 1 ) ),
				)
			);
			update_option( self::STATUS_OPTION, $status, false );

			return $status;
		}

		/**
		 * Resumes ordinary change delivery after a full-index cursor completes.
		 *
		 * @return void
		 */
		private static function schedule_buffer_after_full_index(): void {
			$buffer = self::get_buffer();
			if ( ! empty( $buffer['post_ids'] ) ) {
				self::schedule_flush( 1 );
			}
		}

		/**
		 * Returns buffered post ids and attempts.
		 *
		 * @return array<string,mixed>
		 */
		private static function get_buffer(): array {
			$value = get_option( self::BUFFER_OPTION, array() );
			$value = is_array( $value ) ? $value : array();
			$post_ids = isset( $value['post_ids'] ) && is_array( $value['post_ids'] ) ? $value['post_ids'] : $value;

			return array(
				'_raw' => $value,
				'post_ids' => array_values( array_filter( array_map( 'absint', is_array( $post_ids ) ? $post_ids : array() ) ) ),
				'attempts' => absint( $value['attempts'] ?? 0 ),
				'retry_after' => absint( $value['retry_after'] ?? 0 ),
				'comment_changes' => is_array( $value['comment_changes'] ?? null ) ? $value['comment_changes'] : array(),
				'delivery_id' => is_string( $value['delivery_id'] ?? null ) ? $value['delivery_id'] : '',
			);
		}

		/**
		 * Saves the local delivery buffer.
		 *
		 * @param array<int,int> $post_ids Post ids.
		 * @param int            $attempts Delivery attempts.
		 * @param bool           $new_delivery Start a new accepted-delivery interval.
		 * @param int|null       $retry_after Recovery deadline; null preserves the current deadline.
		 */
		private static function save_buffer( array $post_ids, int $attempts, bool $new_delivery, ?int $retry_after, array $buffer, ?array $changes = null ): bool {
			$post_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
			$changes = array_filter( $changes ?? $buffer['comment_changes'], static fn( $item ) => in_array( absint( $item['post_id'] ?? 0 ), $post_ids, true ) );
			$next = ! $post_ids ? null : array(
				'post_ids' => $post_ids, 'comment_changes' => $changes,
				'delivery_id' => $new_delivery ? wp_generate_uuid4() : $buffer['delivery_id'],
				'attempts' => max( 0, $attempts ),
				'retry_after' => $new_delivery ? 0 : ( $retry_after ?? $buffer['retry_after'] ),
				'updated_at' => gmdate( 'c' ),
			);
			return self::swap_buffer( $buffer['_raw'], $next );
		}

		/** Compare the exact serialized snapshot, including comment revisions. Never upsert a stale first write. */
		private static function swap_buffer( array $before, ?array $next ): bool {
			global $wpdb;
			if ( ! isset( $wpdb->options ) || ! method_exists( $wpdb, 'query' ) ) {
				if ( $before !== get_option( self::BUFFER_OPTION, array() ) ) { return false; }
				return null === $next ? delete_option( self::BUFFER_OPTION ) : update_option( self::BUFFER_OPTION, $next, false );
			}
			if ( null === $next ) {
				$changed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND HEX(option_value) = HEX(%s)', $wpdb->options, self::BUFFER_OPTION, serialize( $before ) ) );
			} elseif ( ! $before ) {
				$changed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, self::BUFFER_OPTION, serialize( $next ) ) );
			} else {
				$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND HEX(option_value) = HEX(%s)', $wpdb->options, serialize( $next ), self::BUFFER_OPTION, serialize( $before ) ) );
			}
			wp_cache_delete( self::BUFFER_OPTION, 'options' );
			if ( ! $before || ! $changed ) { wp_cache_delete( 'notoptions', 'options' ); }
			return 1 === $changed || ( 0 === $changed && $next === get_option( self::BUFFER_OPTION, null ) );
		}

		/**
		 * Returns raw status.
		 *
		 * @return array<string,mixed>
		 */
		private static function get_status(): array {
			$status = get_option( self::STATUS_OPTION, array() );

			return is_array( $status ) ? $status : array();
		}

		/**
		 * Replaces only the matching legacy full cursor, retaining durable typed records.
		 *
		 * @return bool
		 */
		private static function compare_and_swap_full_index_delivery_cursor( array $expected, ?array $replacement ): bool {
			$current = self::delivery_state();
			$full = $current;
			unset( $full['_lifecycle'] );
			if ( $full !== $expected ) {
				return false;
			}
			$next = $replacement ?? array();
			if ( isset( $current['_lifecycle'] ) ) {
				$next['_lifecycle'] = $current['_lifecycle'];
			}
			return self::compare_and_swap_delivery_state( $current, empty( $next ) ? null : $next );
		}

		/** One durable envelope shares the existing maintenance option and SQL CAS. */
		private static function delivery_state(): array {
			$value = get_option( self::MAINTENANCE_OPTION, array() );
			return is_array( $value ) ? $value : array();
		}

		public static function lifecycle_scope(): string {
			$settings = Npcink_Cloud_Addon_Settings::get_settings();
			return hash( 'sha256', implode( '|', array( (string) ( $settings['base_url'] ?? '' ), (string) ( $settings['site_id'] ?? '' ), (string) ( $settings['key_id'] ?? '' ) ) ) );
		}

		private static function can_write_scope( array $state, string $namespace ): bool {
			return null !== self::make_room_for_scope( $state, $namespace );
		}


		/** Strict typed identities, bounded BEFORE deduplication; never absint(). */
		public static function normalize_source_selection( $items ) {
			if ( ! is_array( $items ) || array_values( $items ) !== $items || count( $items ) < 1 || count( $items ) > 100 ) {
				return self::lifecycle_error( 'selection_invalid' );
			}
			$normalized = array();
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || count( $item ) !== 2 || ! isset( $item['source_type'], $item['source_id'] ) || ! in_array( $item['source_type'], array( 'post', 'page', 'media' ), true ) || ! is_int( $item['source_id'] ) || $item['source_id'] < 1 ) {
					return self::lifecycle_error( 'selection_invalid' );
				}
				$normalized[ $item['source_type'] . ':' . $item['source_id'] ] = array( 'source_type' => $item['source_type'], 'source_id' => $item['source_id'] );
			}
			ksort( $normalized );
			return array_values( $normalized );
		}

		private static function lifecycle_error( string $code ): WP_Error {
			if ( 'anonymous_read_failed' === $code ) {
				return new WP_Error( 'cloud_site_knowledge_' . $code, __( 'Public source collection is incomplete; retry without withdrawing existing indexes.', 'npcink-cloud-addon' ) );
			}
			if ( 'payload_invalid' === $code || 'restore_payload_limit' === $code ) {
				return new WP_Error( 'cloud_site_knowledge_' . $code, __( 'This AI input exceeds the size limit, including formatting and instructions. Retry with shorter input or process it in smaller sections; you do not need to delete the original article.', 'npcink-cloud-addon' ), array( 'status' => 413 ) );
			}
			return new WP_Error( 'cloud_site_knowledge_' . $code, __( 'Site Knowledge needs verification before this request can continue.', 'npcink-cloud-addon' ), array( 'status' => 409 ) );
		}

		/** Metadata only; never exposes retained public payloads or credentials. */
		public static function source_lifecycle_summary(): array {
			$state = self::delivery_state();
			$scope = $state['_lifecycle']['scopes'][ self::lifecycle_scope() ] ?? array();
			return array( 'items' => $scope['sources'] ?? array(), 'operations' => array_map( static function ( $op ) { return array_intersect_key( $op, array_flip( array( 'id', 'action', 'status', 'reason', 'polls' ) ) ); }, $scope['operations'] ?? array() ) );
		}

		private static function source_key( array $item ): string {
			return $item['source_type'] . ':' . $item['source_id'];
		}

		/** Pending intent may coexist with an HTTP owner; it never steals that owner. */
		private static function enqueue_source_operation( string $action, $selection ) {
			$items = self::normalize_source_selection( $selection );
			if ( is_wp_error( $items ) || ! in_array( $action, array( 'exclude', 'restore', 'withdraw_media' ), true ) ) {
				return is_wp_error( $items ) ? $items : self::lifecycle_error( 'action_invalid' );
			}
			if ( ! Npcink_Cloud_Addon_Settings::is_verified() || ( 'exclude' !== $action && ! self::is_enabled() ) ) {
				return self::lifecycle_error( 'not_verified' );
			}
			foreach ( $items as $item ) {
				if ( 'withdraw_media' === $action ? 'media' !== $item['source_type'] : ! self::eligible_source( $item ) ) {
					return self::lifecycle_error( 'source_not_public' );
				}
			}
			$before = self::delivery_state();
			$namespace = self::lifecycle_scope();
			$next = self::make_room_for_scope( $before, $namespace );
			$scope = $next['_lifecycle']['scopes'][ $namespace ] ?? array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $before['_lifecycle']['coverage_started_without_credentials'] ) );
			// Completed intents may retire; pending/blocked identities never age out.
			foreach ( $scope['operations'] as $operation_id => $completed ) {
				if ( 'completed' !== $completed['status'] ) { continue; }
				unset( $scope['operations'][ $operation_id ] );
				foreach ( $scope['dispatches'] as $dispatch_key => $entry ) {
					if ( $operation_id === ( $entry['operation'] ?? '' ) && 'producer' !== $entry['purpose'] ) { unset( $scope['dispatches'][ $dispatch_key ] ); }
				}
			}
			$added_sources = count( array_filter( $items, static function ( $item ) use ( $scope ) { return ! isset( $scope['sources'][ self::source_key( $item ) ] ); } ) );
			if ( null === $next || count( $scope['operations'] ) >= 100 || count( $scope['sources'] ) + $added_sources > 500 ) {
				return self::lifecycle_error( 'durability_full' );
			}
			foreach ( $items as $item ) {
				$prior = $scope['sources'][ self::source_key( $item ) ]['state'] ?? '';
				if ( ( 'restore' === $action && 'excluded' !== $prior ) || ( 'restore' !== $action && '' !== $prior ) ) {
					return self::lifecycle_error( 'source_operation_overlap' );
				}
			}
			$id = sanitize_key( wp_generate_uuid4() );
			$set_hash = hash( 'sha256', (string) wp_json_encode( $items ) );
			$legacy = self::get_maintenance_cursor();
			if ( 'restore' === $action && ! empty( $legacy ) ) { return self::lifecycle_error( 'full_delivery_unresolved' ); }
			$old = array_keys( array_filter( $scope['dispatches'], static function ( $entry ) { return 'producer' === ( $entry['purpose'] ?? '' ); } ) );
			$op = array( 'id' => $id, 'action' => $action, 'items' => $items, 'set_hash' => $set_hash, 'status' => 'pending', 'polls' => 0, 'old' => $old, 'legacy_unknown' => ( ! empty( $legacy ) && ! isset( $legacy['typed_batches'] ) ) || ! empty( $scope['legacy_unknown'] ) );
			// Pre-upgrade cursor dispatches cannot be reconstructed from an empty buffer.
			// Preserve the exact old cursor rather than asserting its worker is gone.
			if ( ! empty( $legacy ) ) {
				$op['legacy_cursor'] = $legacy;
			}
			$op['restores'] = 'restore' === $action ? array_values( array_unique( array_column( array_intersect_key( $scope['sources'], array_flip( array_map( array( self::class, 'source_key' ), $items ) ) ), 'operation' ) ) ) : array();
			foreach ( $items as $item ) {
				$scope['sources'][ self::source_key( $item ) ] = array( 'source_type' => $item['source_type'], 'source_id' => $item['source_id'], 'state' => 'restore' === $action ? 'restore_pending' : 'pending_delete', 'operation' => $id );
			}
			$scope['operations'][ $id ] = $op;
			$next['_lifecycle']['scopes'][ $namespace ] = $scope;
			if ( strlen( serialize( $next ) ) > 4194304 ) { return self::lifecycle_error( 'durability_full' ); }
			if ( ! self::compare_and_swap_delivery_state( $before, $next ) ) {
				return self::lifecycle_error( 'owner_changed' );
			}
			self::schedule_flush( 1 );
			return array( 'operation_id' => $id, 'status' => 'pending', 'selected_count' => count( $items ) );
		}

		/** Toolbox supplies the selection, not the public text or its hash. */
		public static function dispatch_toolbox_refresh( array $payload ) {
			if ( ! self::is_enabled() ) { return self::lifecycle_error( 'not_verified' ); }
			$payload = self::suppress_payload( $payload, self::source_lifecycle_summary()['items'] );
			if ( is_wp_error( $payload ) ) { return $payload; }
			$input = $payload['input'];
			$documents = $input['documents'] ?? array();
			$comments = $input['comments'] ?? array();
			if ( ! is_array( $documents ) || ! is_array( $comments ) || count( $documents ) + count( $comments ) > 150 ) {
				return self::lifecycle_error( 'payload_invalid' );
			}
			$posts = $parents = array();
			foreach ( $documents as $document ) {
				if ( isset( $document['comment_id'] ) ) { $comments[] = $document; continue; }
				$id = $document['post_id'] ?? null;
				if ( ! is_int( $id ) || $id < 1 ) { return self::lifecycle_error( 'source_not_public' ); }
				$posts[ $id ] = $id;
			}
			foreach ( $comments as $comment ) {
				$id = $comment['comment_id'] ?? null;
				$parent = $comment['post_id'] ?? null;
				if ( ! is_int( $id ) || $id < 1 || ! is_int( $parent ) || ! isset( $posts[ $parent ] ) ) { return self::lifecycle_error( 'source_not_public' ); }
				$parents[ $id ] = $parent;
			}
			if ( count( $posts ) > 50 || count( $parents ) > 100 ) { return self::lifecycle_error( 'payload_invalid' ); }
			self::$post_document_memo = self::$guest_media = array();
			self::prime_documents( $posts );
			if ( ! empty( $input['media_items'] ) ) {
				if ( ! is_array( $input['media_items'] ) || count( $input['media_items'] ) > self::MANUAL_INDEX_POSTS ) { return self::lifecycle_error( 'payload_invalid' ); }
				$ids = array_column( $input['media_items'], 'attachment_id' );
				if ( count( array_filter( $ids, 'is_int' ) ) !== count( $input['media_items'] ) ) { return self::lifecycle_error( 'source_not_public' ); }
				self::prime_documents( $ids );
				foreach ( $input['media_items'] as $offset => $media ) {
					$current = self::media_document( $media['attachment_id'] );
					if ( ! $current ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
					// Preserve separately authorized visual evidence, never caller-supplied WP text.
					$evidence = array( 'visual_summary', 'visible_text', 'subject_tags', 'alt_text_basis', 'vision_contract_version', 'vision_source', 'vision_model_id', 'vision_run_id', 'confidence', 'uncertainty_flags' );
					$input['media_items'][ $offset ] = $current + array_intersect_key( $media, array_flip( $evidence ) );
				}
				$payload['input'] = $input;
			}
			if ( ! $documents && ! $comments ) { return self::dispatch_mutation( $payload ); }
			$input['documents'] = array();
			unset( $input['comments'] );
			$limits = $input['payload_limits'] ?? array();
			if ( ! is_array( $limits ) || count( $posts ) > (int) ( $input['max_posts'] ?? 50 ) || count( $parents ) > (int) ( $limits['max_comment_documents'] ?? 100 ) ) { return self::lifecycle_error( 'payload_invalid' ); }
			$limit = min( 30000, max( 1, (int) ( $limits['content_excerpt_chars'] ?? 30000 ) ) );
			foreach ( $posts as $id ) {
				$doc = self::$post_document_memo[ $id ] ?? array();
				if ( ! $doc ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
				// Keep the original caller's smaller field set and text ceiling.
				unset( $doc['delivery_evidence'], $doc['taxonomies'], $doc['source'], $doc['kind'], $doc['id'] );
				$doc['content_excerpt'] = function_exists( 'mb_substr' ) ? mb_substr( $doc['content_excerpt'], 0, $limit, 'UTF-8' ) : self::bounded_text( $doc['content_excerpt'], $limit );
				$doc['excerpt'] = self::bounded_text( $doc['content_excerpt'], 300 );
				$input['documents'][] = $doc;
			}
			$rows = self::guest_rows( 'comments', array_keys( $parents ) );
			foreach ( $parents as $id => $parent ) {
				$doc = self::guest_comment( $rows[ $id ] ?? array(), $parent );
				if ( ! $doc ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
				$input['documents'][] = $doc;
			}
			if ( strlen( (string) wp_json_encode( $input['documents'] ) ) > min( 750000, (int) ( $limits['max_payload_bytes'] ?? 750000 ) ) ) {
				return self::lifecycle_error( 'payload_invalid' );
			}
			$payload['input'] = $input;
			return self::dispatch_mutation( $payload );
		}

		/** A durable receipt can outlive guest visibility. A replay must never enlarge it. */
		private static function replay_still_public( array $input ): bool {
			$documents = $input['documents'] ?? array();
			$comments = $input['comments'] ?? array();
			$media = $input['media_items'] ?? array();
			if ( ! $documents && ! $comments && ! $media ) { return true; }
			if ( ! self::is_enabled() ) { return false; }
			self::$post_document_memo = self::$guest_media = array();
			self::prime_documents( array_merge( array_column( $documents, 'post_id' ), array_column( $media, 'attachment_id' ) ) );
			foreach ( $documents as $doc ) {
				if ( $doc !== ( self::$post_document_memo[ $doc['post_id'] ?? 0 ] ?? null ) ) { return false; }
			}
			$rows = self::guest_rows( 'comments', array_column( $comments, 'comment_id' ) );
			foreach ( $comments as $doc ) {
				$current = self::guest_comment( $rows[ $doc['comment_id'] ?? 0 ] ?? array(), (int) ( $doc['post_id'] ?? 0 ) );
				unset( $doc['created_gmt'] );
				if ( $current !== $doc ) { return false; }
			}
			foreach ( $media as $doc ) {
				unset( $doc['source_artifact_id'] );
				if ( $doc !== self::media_document( (int) ( $doc['attachment_id'] ?? 0 ) ) ) { return false; }
			}
			return true;
		}

		/** Every mutation path registers immutable payload/key BEFORE HTTP. */
		public static function dispatch_mutation( array $payload, string $key = '', string $purpose = 'producer', string $operation = '' ) {
			if ( 'article' === $purpose || isset( $payload['input']['index_surface'] ) || self::ARTICLE_CHANGE === ( $payload['input']['contract_version'] ?? '' ) ) { return self::lifecycle_error( 'article_internal_only' ); }
			return self::dispatch_owned( $payload, $key, $purpose, $operation );
		}

		private static function dispatch_owned( array $payload, string $key, string $purpose, string $operation, ?array $host_cleanup = null ) {
			if ( null === $host_cleanup ) {
				$recovered = self::recover_dispatch_receipt();
				if ( is_wp_error( $recovered ) ) { return $recovered; }
				self::retire_terminal_deliveries();
			}
			$before = self::delivery_state();
			$namespace = self::lifecycle_scope();
			$scope = $before['_lifecycle']['scopes'][ $namespace ] ?? array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $before['_lifecycle']['coverage_started_without_credentials'] ) );
			if ( ! empty( $before['_lifecycle']['owner'] ) ) {
				return self::lifecycle_error( 'dispatch_owned' );
			}
			if ( null !== $host_cleanup && ( 'withdraw_media' !== $purpose || ( $scope['operations'][ $operation ] ?? null ) !== $host_cleanup
				|| $payload !== self::operation_payload( array( 'sync_mode' => 'delete', 'source_items' => $host_cleanup['items'] ) ) ) ) {
				return self::lifecycle_error( 'operation_changed' );
			}
			$next = self::make_room_for_scope( $before, $namespace );
			if ( null === $next ) { return self::lifecycle_error( 'durability_full' ); }
			$native = self::ARTICLE_CHANGE === ( $payload['input']['contract_version'] ?? '' );
			if ( $native ) {
				// Check against the same snapshot used for the dispatch-owner CAS.
				$id = $payload['input']['post_ids'][0] ?? 0;
				$marker = $scope['articles'][ $id ] ?? array();
				if ( 'article' !== $purpose || ! self::articles_enabled() || ! $marker || $key !== $marker['key']
					|| $marker['revision'] !== ( $payload['input']['source_revision'] ?? null )
					|| $marker['withdraw'] !== empty( $payload['input']['documents'] )
					|| ( ! $marker['withdraw'] && isset( $scope['sources'][ 'post:' . $id ] ) ) ) {
					return self::lifecycle_error( 'article_changed' );
				}
			} elseif ( 'producer' === $purpose ) {
				$payload = self::suppress_payload( $payload, $scope['sources'] );
				if ( is_wp_error( $payload ) ) {
					return $payload;
				}
			} elseif ( ! isset( $scope['operations'][ $operation ] ) ) {
				return self::lifecycle_error( 'operation_missing' );
			}
			if ( 'producer' === $purpose && ! empty( $payload['input']['media_items'] ) ) {
				$ids = array_column( $payload['input']['media_items'], 'attachment_id' );
				if ( count( $ids ) !== count( $payload['input']['media_items'] ) || count( $ids ) > self::MANUAL_INDEX_POSTS || array_filter( $ids, static function ( $id ) { return ! is_int( $id ) || $id < 1; } ) ) { return self::lifecycle_error( 'media_source_identity_invalid' ); }
				$missing = self::missing_media_ids( $ids );
				if ( is_wp_error( $missing ) || $missing ) { return self::lifecycle_error( 'media_source_read_changed' ); }
			}
			$encoded = wp_json_encode( $payload );
			if ( ! is_string( $encoded ) || '' === $encoded || strlen( $encoded ) > 900000 ) {
				return self::lifecycle_error( 'payload_invalid' );
			}
			$fingerprint = hash( 'sha256', $encoded );
			$key = '' !== $key ? $key : 'site_knowledge_delivery_' . hash( 'sha256', $namespace . '|' . ( $scope['producer_generation'] ?? '' ) . '|' . $fingerprint );
			if ( 'producer' === $purpose && ! empty( $scope['producer_generation'] ) && 0 === strpos( $key, 'site_knowledge_change_' ) ) {
				$key = 'site_knowledge_change_' . hash( 'sha256', $scope['producer_generation'] . '|' . $key );
			}
			if ( ! preg_match( '/\A[A-Za-z0-9._:-]{1,200}\z/', $key ) ) {
				return self::lifecycle_error( 'key_invalid' );
			}
			$entry = $scope['dispatches'][ $key ] ?? array();
			if ( ! empty( $entry ) && ( $entry['source_fingerprint'] ?? $entry['fingerprint'] ) !== $fingerprint && ! ( 'old_replay' === $purpose && $entry['fingerprint'] === $fingerprint ) ) {
				return self::lifecycle_error( 'payload_changed' );
			}
			if ( empty( $entry ) && count( $scope['dispatches'] ) >= 500 ) {
				return self::lifecycle_error( 'durability_full' );
			}
			if ( ! empty( $entry['run_id'] ) ) {
				return array( 'data' => array( 'run_id' => $entry['run_id'], 'status' => 'accepted' ) );
			}
			if ( 'old_replay' === $purpose && ! self::replay_still_public( $payload['input'] ?? array() ) ) {
				return self::lifecycle_error( 'anonymous_read_failed' );
			}
			$source_fingerprint = $entry['source_fingerprint'] ?? $fingerprint;
			// A lost acceptance response must replay the exact durable body, even
			// after its upload expires. Never replace an uncertain writer's source.
			$payload = $entry['payload'] ?? self::prepare_media_sources( $payload, $namespace );
			if ( is_wp_error( $payload ) ) { return $payload; }
			$encoded = wp_json_encode( $payload );
			if ( ! is_string( $encoded ) || strlen( $encoded ) > 900000 ) { return self::lifecycle_error( 'payload_invalid' ); }
			$fingerprint = hash( 'sha256', $encoded );
			$token = wp_generate_uuid4();
			$scope['dispatches'][ $key ] = array_merge( $entry, array( 'source_fingerprint' => $source_fingerprint, 'payload' => $payload, 'fingerprint' => $fingerprint, 'key' => $key, 'purpose' => $entry['purpose'] ?? $purpose, 'operation' => $entry['operation'] ?? $operation, 'send_state' => 'sending' ) );
			$next['_lifecycle']['scopes'][ $namespace ] = $scope;
			$next['_lifecycle']['owner'] = array( 'token' => $token, 'scope' => $namespace, 'key' => $key, 'phase' => 'preparing' );
			if ( strlen( serialize( $next ) ) > 4194304 ) { return self::lifecycle_error( 'durability_full' ); }
			if ( ! self::compare_and_swap_delivery_state( $before, $next ) ) {
				return self::lifecycle_error( 'owner_changed' );
			}
			// A preparing owner is cancellable: the sender MUST still win the
			// exact transition below before it can perform HTTP.
			if ( null === $host_cleanup ) { self::schedule_flush( self::RETRY_SECONDS, $native ? array( self::ARTICLE_CHANGE ) : array() ); }
			if ( self::delivery_state() !== $next ) {
				self::release_unsent_owner( $token, $namespace, $key );
				return self::lifecycle_error( 'owner_changed' );
			}
			// Remote receipt checks and owner acquisition can outlive attachment absence.
			if ( 'withdraw_media' === $purpose && ! self::media_still_missing( $payload['input']['source_items'] ?? array() ) ) {
				$state = 'uncertain' === ( $entry['send_state'] ?? '' ) ? 'uncertain' : 'not_sent';
				self::finish_dispatch_owner( $next['_lifecycle']['owner'], $fingerprint, $state );
				return self::lifecycle_error( 'media_source_read_changed' );
			}
			$sending = $next;
			$sending['_lifecycle']['owner']['phase'] = 'sending';
			if ( ! self::compare_and_swap_delivery_state( $next, $sending ) ) {
				self::release_unsent_owner( $token, $namespace, $key );
				return self::lifecycle_error( 'owner_changed' );
			}
			$client = new Npcink_Cloud_Runtime_Client();
			$result = $client->execute_runtime( $payload, 'trace_site_knowledge_delivery_' . wp_generate_uuid4(), $key );
			$run_id = is_array( $result ) ? self::cloud_run_id( $result ) : '';
			if ( ! self::finish_dispatch_owner( $sending['_lifecycle']['owner'], $fingerprint, '' !== $run_id ? 'accepted' : 'uncertain', $run_id ) ) {
				if ( null === $host_cleanup ) { self::schedule_flush( 30, $native ? array( self::ARTICLE_CHANGE ) : array() ); }
				return self::lifecycle_error( 'receipt_not_saved' );
			}
			return $result;
		}

		/** Cancel fenced preparing senders or recover a terminal receipt, never from time. */
		private static function recover_dispatch_receipt( string $only_purpose = '' ) {
			$state = self::delivery_state();
			$owner = $state['_lifecycle']['owner'] ?? array();
			if ( empty( $owner ) ) { return true; }
			$namespace = self::lifecycle_scope();
			if ( ( $owner['scope'] ?? '' ) !== $namespace ) { return self::lifecycle_error( 'dispatch_owned' ); }
			$key = $owner['key'] ?? '';
			$entry = $state['_lifecycle']['scopes'][ $namespace ]['dispatches'][ $key ] ?? array();
			if ( '' !== $only_purpose && $only_purpose !== ( $entry['purpose'] ?? '' ) ) { return self::lifecycle_error( 'dispatch_owned' ); }
			$encoded = wp_json_encode( $entry['payload'] ?? null );
			if ( empty( $entry['payload'] ) || ! is_string( $entry['fingerprint'] ?? null ) || ! is_string( $encoded ) || $key !== ( $entry['key'] ?? '' ) || ! hash_equals( $entry['fingerprint'], hash( 'sha256', $encoded ) ) ) {
				return self::lifecycle_error( 'dispatch_owned' );
			}
			// Cancelling this exact preparing token fences even a paused PHP sender:
			// its mandatory preparing->sending CAS can no longer succeed.
			if ( 'preparing' === ( $owner['phase'] ?? '' ) ) {
				return self::finish_dispatch_owner( $owner, $entry['fingerprint'], 'not_sent' ) ? true : self::lifecycle_error( 'receipt_not_saved' );
			}
			$run_id = self::terminal_receipt_id( $key, $namespace );
			if ( '' === $run_id ) { return self::lifecycle_error( 'dispatch_owned' ); }
			if ( ! self::finish_dispatch_owner( $owner, $entry['fingerprint'], 'accepted', $run_id ) ) {
				return self::lifecycle_error( 'receipt_not_saved' );
			}
			return true;
		}

		private static function terminal_receipt_id( string $key, string $namespace, bool $allow_unverified_exit = false ): string {
			$client = new Npcink_Cloud_Runtime_Client();
			$response = $client->get_run_by_idempotency( $key, 'trace_site_knowledge_receipt_' . wp_generate_uuid4() );
			$run = is_array( $response ) ? ( $response['data'] ?? array() ) : array();
			$run_id = is_array( $run ) ? self::cloud_run_id( $run ) : '';
			if ( '' === $run_id || is_wp_error( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( array( 'run_id' => $run_id, 'key' => $key ), $allow_unverified_exit ) ) || self::lifecycle_scope() !== $namespace ) {
				return '';
			}
			return $run_id;
		}

		/** A missing producer response is not permission to send its payload again. */
		private static function recover_old_producer( string $key, array $entry ): bool {
			$namespace = self::lifecycle_scope();
			if ( 'producer' !== ( $entry['purpose'] ?? '' ) || 'uncertain' !== ( $entry['send_state'] ?? '' )
				|| $key !== ( $entry['key'] ?? '' ) || empty( $entry['payload'] )
				|| hash( 'sha256', (string) wp_json_encode( $entry['payload'] ) ) !== ( $entry['fingerprint'] ?? '' ) ) {
				return false;
			}
			// Recover identity only. The next step still separates unverified exits and requires C1.
			$run_id = self::terminal_receipt_id( $key, $namespace, true );
			$before = self::delivery_state();
			if ( '' === $run_id || ! empty( $before['_lifecycle']['owner'] ) || self::lifecycle_scope() !== $namespace
				|| ( $before['_lifecycle']['scopes'][ $namespace ]['dispatches'][ $key ] ?? null ) !== $entry ) {
				return false;
			}
			$entry['send_state'] = 'accepted';
			$entry['run_id'] = $run_id;
			unset( $entry['payload'] );
			$after = $before;
			$after['_lifecycle']['scopes'][ $namespace ]['dispatches'][ $key ] = $entry;
			return self::compare_and_swap_delivery_state( $before, $after );
		}

		/** Merge only this dispatch into fresh state; preserve concurrent source intents. */
		private static function finish_dispatch_owner( array $owner, string $fingerprint, string $send_state, string $run_id = '' ): bool {
			for ( $attempt = 0; $attempt < 4; $attempt++ ) {
				$current = self::delivery_state();
				$entry = $current['_lifecycle']['scopes'][ $owner['scope'] ]['dispatches'][ $owner['key'] ] ?? array();
				if ( ( $entry['fingerprint'] ?? '' ) !== $fingerprint ) { return false; }
				if ( ( $current['_lifecycle']['owner'] ?? array() ) !== $owner ) {
					return $send_state === ( $entry['send_state'] ?? '' ) && $run_id === ( $entry['run_id'] ?? '' );
				}
				$after = $current;
				$record = &$after['_lifecycle']['scopes'][ $owner['scope'] ]['dispatches'][ $owner['key'] ];
				$record['send_state'] = $send_state;
				if ( '' !== $run_id ) {
					$record['run_id'] = $run_id;
					unset( $record['payload'] );
				}
				if ( 'article' === ( $record['purpose'] ?? '' ) ) {
					unset( $record['payload'] );
					if ( ! in_array( $owner['key'], array_column( $after['_lifecycle']['scopes'][ $owner['scope'] ]['articles'] ?? array(), 'key' ), true ) ) {
						unset( $after['_lifecycle']['scopes'][ $owner['scope'] ]['dispatches'][ $owner['key'] ] );
					}
				}
				unset( $record, $after['_lifecycle']['owner'] );
				if ( self::compare_and_swap_delivery_state( $current, $after ) ) { return true; }
			}
			return false;
		}

		/** Upload only at dispatch, and only when Cloud cannot fetch the source URL. */
		private static function prepare_media_sources( array $payload, string $namespace ) {
			foreach ( $payload['input']['media_items'] ?? array() as $index => $media ) {
				$url = wp_parse_url( (string) ( $media['url'] ?? '' ) );
				$host = strtolower( rtrim( (string) ( $url['host'] ?? '' ), '.' ) );
				$ip = trim( $host, '[]' );
				$private_ip = false !== filter_var( $ip, FILTER_VALIDATE_IP ) && false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
				if ( 'https' === ( $url['scheme'] ?? '' ) && '' !== $host && 'localhost' !== $host && ! preg_match( '/\.(?:local|localhost|internal)\z/', $host ) && ! $private_ip ) { continue; }
				// Re-resolve eligibility; Cron has no interactive user and must never
				// use an arbitrary caller-supplied attachment path or private source.
				$current = self::public_source( array( 'source_type' => 'media', 'source_id' => (int) ( $media['attachment_id'] ?? 0 ) ) );
				if ( ! is_array( $current ) || $current !== $media ) { return self::lifecycle_error( 'media_source_read_changed' ); }
				$file = self::local_media_file( (int) $media['attachment_id'], (string) $media['mime_type'] );
				if ( is_wp_error( $file ) ) { return $file; }
				$cache_key = 'npcink_sk_source_' . hash( 'sha256', $namespace . '|' . hash( 'sha256', $file['contents'] ) );
				$artifact = get_transient( $cache_key );
				if ( ! is_array( $artifact ) || (int) ( $artifact['expires'] ?? 0 ) <= time() + 120 ) {
					$client = new Npcink_Cloud_Runtime_Client();
					$uploaded = $client->upload_media_artifact( $file, 'trace_site_knowledge_source_' . wp_generate_uuid4() );
					if ( is_wp_error( $uploaded ) ) { return $uploaded; }
					$artifact = array( 'artifact_id' => $uploaded['artifact_id'], 'expires' => (int) strtotime( $uploaded['expires_at'] ) );
					if ( $artifact['expires'] <= time() + 120 ) { return self::lifecycle_error( 'media_source_expiring' ); }
					set_transient( $cache_key, $artifact, $artifact['expires'] - time() - 120 );
				}
				$payload['input']['media_items'][ $index ]['source_artifact_id'] = $artifact['artifact_id'];
			}
			return $payload;
		}

		/** Read one public attachment, bounded to Cloud's 8 MiB / 16 MP source limit. */
		private static function local_media_file( int $id, string $mime ) {
			$path = get_attached_file( $id );
			$uploads = wp_upload_dir();
			$path = is_string( $path ) ? realpath( $path ) : false;
			$base = realpath( (string) ( $uploads['basedir'] ?? '' ) );
			if ( false === $path || false === $base || 0 !== strpos( $path, rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) || ! is_file( $path ) || ! is_readable( $path ) ) { return self::lifecycle_error( 'media_source_file_unavailable' ); }
			clearstatcache( true, $path );
			$stat = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Raced removal fails closed.
			if ( ! is_array( $stat ) || 0100000 !== ( $stat['mode'] & 0170000 ) || $stat['size'] < 1 || $stat['size'] > 8388608 ) { return self::lifecycle_error( 'media_source_size_invalid' ); }
			$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- Bounded attachment read.
			if ( false === $handle ) { return self::lifecycle_error( 'media_source_file_unavailable' ); }
			$opened = fstat( $handle );
			$matches = is_array( $opened );
			foreach ( array( 'dev', 'ino', 'mode', 'size' ) as $field ) {
				if ( ! $matches || $stat[ $field ] !== $opened[ $field ] ) { $matches = false; break; }
			}
			$contents = $matches ? stream_get_contents( $handle, 8388609 ) : false;
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( ! is_string( $contents ) || strlen( $contents ) !== $stat['size'] ) { return self::lifecycle_error( 'media_source_read_changed' ); }
			$info = @getimagesizefromstring( $contents ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid bytes fail closed.
			if ( ! is_array( $info ) || $info['mime'] !== $mime || ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 16000000 ) { return self::lifecycle_error( 'media_source_image_invalid' ); }
			return array( 'contents' => $contents, 'filename' => substr( sanitize_file_name( basename( $path ) ), -160 ), 'mime_type' => $mime );
		}

		/** At pressure only, retire up to eight positively fenced unreferenced producers. */
		private static function retire_terminal_deliveries(): void {
			$before = self::delivery_state();
			$namespace = self::lifecycle_scope();
			$scope = $before['_lifecycle']['scopes'][ $namespace ] ?? array();
			if ( empty( $scope['dispatches'] ) || ! empty( $before['_lifecycle']['owner'] ) || ( count( $scope['dispatches'] ) < 400 && strlen( serialize( $before ) ) < 2097152 ) ) { return; }
			$full_cursor = self::get_maintenance_cursor();
			$full_request = (string) ( $full_cursor['request_id'] ?? '' );
			$protected = array();
			foreach ( $scope['operations'] as $op ) {
				if ( 'completed' !== $op['status'] ) { $protected = array_merge( $protected, $op['old'] ); }
			}
			$keys = array_keys( $scope['dispatches'] );
			$start = (int) ( $scope['retire_cursor'] ?? 0 ) % count( $keys );
			$checked = 0;
			for ( $offset = 0; $offset < count( $keys ) && $checked < 8; $offset++ ) {
				$key = $keys[ ( $start + $offset ) % count( $keys ) ];
				$entry = $scope['dispatches'][ $key ];
				if ( 'producer' !== $entry['purpose'] || in_array( $key, $protected, true ) || ( '' !== $full_request && preg_match( '/_' . preg_quote( $full_request, '/' ) . '_(\d+)\z/', $key, $full_match ) && (int) $full_match[1] >= (int) ( $full_cursor['next_batch'] ?? 0 ) ) ) { continue; }
				$checked++;
				if ( 'not_sent' === ( $entry['send_state'] ?? '' ) || ! is_wp_error( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( $entry ) ) ) { unset( $scope['dispatches'][ $key ] ); }
			}
			$scope['retire_cursor'] = ( $start + $offset ) % count( $keys );
			$next = $before;
			$next['_lifecycle']['scopes'][ $namespace ] = $scope;
			self::compare_and_swap_delivery_state( $before, $next );
		}

		private static function release_unsent_owner( string $token, string $namespace, string $key ): void {
			$state = self::delivery_state();
			if ( ( $state['_lifecycle']['owner']['token'] ?? '' ) !== $token || 'preparing' !== ( $state['_lifecycle']['owner']['phase'] ?? '' ) ) {
				return;
			}
			$entry = $state['_lifecycle']['scopes'][ $namespace ]['dispatches'][ $key ];
			self::finish_dispatch_owner( $state['_lifecycle']['owner'], $entry['fingerprint'], 'not_sent' );
		}

		private static function suppress_payload( array $payload, array $sources ) {
			$input = $payload['input'] ?? array();
			if ( empty( $sources ) ) {
				return $payload;
			}
			if ( 'refresh' !== ( $input['sync_mode'] ?? '' ) ) {
				// A broad delete/rebuild must not race a bounded pending operation.
				foreach ( $sources as $source ) {
					if ( 'excluded' !== $source['state'] ) {
						return self::lifecycle_error( 'pending_sources' );
					}
				}
			}
			foreach ( array( 'documents', 'media_items', 'comments' ) as $field ) {
				if ( ! isset( $input[ $field ] ) || ! is_array( $input[ $field ] ) ) {
					continue;
				}
				$input[ $field ] = array_values( array_filter( $input[ $field ], static function ( $item ) use ( $field, $sources ) {
					if ( ! is_array( $item ) ) {
						return false;
					}
					$media = 'media_items' === $field || isset( $item['attachment_id'] ) || 'media' === strtolower( trim( (string) ( $item['source_type'] ?? '' ) ) ) || 'attachment' === strtolower( trim( (string) ( $item['post_type'] ?? '' ) ) );
					if ( $media ) {
						return ! isset( $sources[ 'media:' . (int) ( $item['attachment_id'] ?? $item['post_id'] ?? 0 ) ] );
					}
					$id = (int) ( $item['post_id'] ?? 0 );
					$comment = 'comments' === $field || isset( $item['comment_id'] ) || isset( $item['comment_status'] );
					if ( $comment ) {
						return ! isset( $sources[ 'post:' . $id ] ) && ! isset( $sources[ 'page:' . $id ] );
					}
					$type = strtolower( trim( (string) ( $item['post_type'] ?? 'post' ) ) );
					return ! isset( $sources[ $type . ':' . $id ] );
				} ) );
			}
			if ( isset( $input['post_ids'] ) && is_array( $input['post_ids'] ) ) {
				$input['post_ids'] = array_values( array_filter( $input['post_ids'], static function ( $id ) use ( $sources ) {
					// Legacy numeric cleanup is broad: don't let it erase protected media.
					foreach ( $sources as $source ) {
						if ( $source['source_id'] === (int) $id ) {
							return false;
						}
					}
					return true;
				} ) );
			}
			if ( 'delete' === ( $input['sync_mode'] ?? '' ) && ! empty( $payload['input']['post_ids'] ) && empty( $input['post_ids'] ) ) { return self::lifecycle_error( 'empty_delete_after_suppression' ); }
			$payload['input'] = $input;
			return $payload;
		}

		/** Cleanup outlives delivery consent; restores wait without consuming polls. */
		private static function can_advance_source_operation( array $operation ): bool {
			return Npcink_Cloud_Addon_Settings::is_verified()
				&& 'pending' === $operation['status']
				&& ( 'restore' !== $operation['action'] || self::is_enabled() );
		}

		private static function has_pending_source_operations(): bool {
			foreach ( self::source_lifecycle_summary()['operations'] as $operation ) {
				if ( self::can_advance_source_operation( $operation ) ) { return true; }
			}
			return false;
		}

		/** Advances at most one operation per existing Cron callback. */
		public static function process_source_operations(): bool {
			$state = self::delivery_state();
			$scope = $state['_lifecycle']['scopes'][ self::lifecycle_scope() ] ?? array();
			foreach ( $scope['operations'] ?? array() as $op ) {
				if ( ! self::can_advance_source_operation( $op ) ) {
					continue;
				}
				self::step_source_operation( $op, $scope, false );

				if ( self::has_pending_source_operations() ) {
					self::schedule_flush( 30 );
				}
				return true;
			}
			return false;
		}

		/** One bounded CLI step under the existing host lock. Never start producers or schedule a general flush. */
		public static function process_media_withdrawal(): bool {
			if ( 'cli' !== PHP_SAPI || ! defined( 'WP_CLI' ) || ! WP_CLI || ! current_user_can( 'manage_options' ) || ! Npcink_Cloud_Addon_Settings::is_verified() ) {
				return false;
			}
			$state = self::delivery_state();
			$namespace = self::lifecycle_scope();
			$scope = $state['_lifecycle']['scopes'][ $namespace ] ?? array();
			$owner = $state['_lifecycle']['owner'] ?? array();
			if ( $owner ) {
				$entry = $scope['dispatches'][ $owner['key'] ?? '' ] ?? array();
				return $namespace === ( $owner['scope'] ?? '' ) && 'withdraw_media' === ( $entry['purpose'] ?? '' )
					&& ! is_wp_error( self::recover_dispatch_receipt( 'withdraw_media' ) );
			}
			$selected = null;
			foreach ( $scope['operations'] ?? array() as $id => $op ) {
				if ( 'withdraw_media' !== $op['action'] || 'pending' !== $op['status'] || $id !== $op['id'] || self::normalize_source_selection( $op['items'] ?? null ) !== ( $op['items'] ?? null )
					|| ( $selected && $selected['polls'] <= $op['polls'] ) || $op['set_hash'] !== hash( 'sha256', (string) wp_json_encode( $op['items'] ) ) ) {
					continue;
				}
				foreach ( $op['items'] as $item ) {
					$source = $scope['sources'][ self::source_key( $item ) ] ?? array();
					if ( 'media' !== $item['source_type'] || 'media' !== ( $source['source_type'] ?? '' ) || $item['source_id'] !== ( $source['source_id'] ?? null )
						|| $id !== ( $source['operation'] ?? '' ) || 'pending_delete' !== ( $source['state'] ?? '' ) ) {
						continue 2;
					}
				}
				$selected = $op;
			}
			return $selected && self::step_source_operation( $selected, $scope, true );
		}

		private static function step_source_operation( array $op, array $scope, bool $cleanup_only ): bool {
			$next = $op;
			$next['polls']++;
			if ( $next['polls'] > self::MAX_RUN_POLLS ) {
				$next['status'] = 'blocked';
				$next['reason'] = 'poll_limit_writer_retained';
			} else {
				$outcome = self::advance_source_operation( $op, $scope, $cleanup_only );
				if ( is_wp_error( $outcome ) ) {
					$next['reason'] = $outcome->get_error_code();
				} else {
					$next = array_merge( $next, $outcome );
				}
			}
			return self::store_source_operation( $op, $next );
		}

		private static function store_source_operation( array $expected, array $next ): bool {
			$before = self::delivery_state();
			$namespace = self::lifecycle_scope();
			if ( ( $before['_lifecycle']['scopes'][ $namespace ]['operations'][ $expected['id'] ] ?? null ) !== $expected ) {
				return false;
			}
			if ( 'completed' === $next['status'] && 'withdraw_media' === $expected['action'] && ! self::media_still_missing( $expected['items'] ) ) {
				$next = array_merge( $expected, array( 'polls' => $next['polls'], 'reason' => 'media_source_read_changed' ) );
			}
			$after = $before;
			if ( 'completed' === $next['status'] ) {
				unset( $next['restore_payloads'], $next['legacy_cursor'] );
				foreach ( $after['_lifecycle']['scopes'][ $namespace ]['dispatches'] as &$entry ) {
					if ( $expected['id'] === ( $entry['operation'] ?? '' ) || isset( $next['old_terminal'][ $entry['key'] ] ) ) { unset( $entry['payload'] ); }
				}
				unset( $entry );
			}
			$after['_lifecycle']['scopes'][ $namespace ]['operations'][ $expected['id'] ] = $next;
			if ( strlen( serialize( $after ) ) > 4194304 ) {
				$next = array_merge( $expected, array( 'status' => 'blocked', 'reason' => 'durability_full_writer_retained' ) );
				$after['_lifecycle']['scopes'][ $namespace ]['operations'][ $expected['id'] ] = $next;
			}
			foreach ( $expected['items'] as $item ) {
				$key = self::source_key( $item );
				$source = &$after['_lifecycle']['scopes'][ $namespace ]['sources'][ $key ];
				if ( ( $source['operation'] ?? '' ) !== $expected['id'] ) {
					return false;
				}
				if ( 'completed' === $next['status'] && in_array( $next['action'], array( 'restore', 'withdraw_media' ), true ) ) {
					unset( $after['_lifecycle']['scopes'][ $namespace ]['sources'][ $key ] );
				} elseif ( 'completed' === $next['status'] ) {
					$source['state'] = 'excluded';
				}
				unset( $source );
			}
			if ( 'completed' === $next['status'] && in_array( $next['action'], array( 'restore', 'withdraw_media' ), true ) ) {
				$after['_lifecycle']['scopes'][ $namespace ]['producer_generation'] = $expected['id'];
			}
			return self::compare_and_swap_delivery_state( $before, $after );
		}

		private static function operation_payload( array $input ): array {
			return array( 'ability_name' => 'npcink-cloud/site-knowledge-sync', 'contract_version' => 'site_knowledge_sync.v1', 'execution_pattern' => 'whole_run_offload', 'input' => array_merge( $input, array( 'contract_version' => 'site_knowledge_sync.v1', 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false ) ), 'data_classification' => 'public_site_content', 'storage_mode' => 'result_only', 'retention_ttl' => DAY_IN_SECONDS, 'timeout_seconds' => 60, 'retry_max' => 0, 'policy' => array( 'allow_fallback' => true ) );
		}

		private static function lifecycle_key( array $op, string $phase ): string {
			return 'site_knowledge_source_' . hash( 'sha256', self::lifecycle_scope() . '|' . $op['id'] . '|' . $op['set_hash'] . '|' . $phase );
		}

		/** Returns a real Cloud writer witness, or durably replays a lost response. */
		private static function operation_run( array $op, array $scope, string $phase, array $payload, bool $cleanup_only = false ) {
			$key = self::lifecycle_key( $op, $phase );
			$entry = $scope['dispatches'][ $key ] ?? array();
			if ( empty( $entry['run_id'] ) ) {
				$result = $cleanup_only
					? self::dispatch_owned( $payload, $key, $op['action'], $op['id'], $op )
					: self::dispatch_mutation( $payload, $key, $op['action'], $op['id'] );
				return is_wp_error( $result ) ? $result : self::lifecycle_error( 'awaiting_run' );
			}
			return Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( $entry );
		}

		private static function advance_source_operation( array $op, array $scope, bool $cleanup_only ) {
			if ( 'restore' === $op['action'] ) {
				return self::advance_source_restore( $op, $scope );
			}
			if ( 'withdraw_media' === $op['action'] && ! self::media_still_missing( $op['items'] ) ) {
				return self::lifecycle_error( 'media_source_read_changed' );
			}
			$payload = self::operation_payload( array( 'sync_mode' => 'delete', 'source_items' => $op['items'] ) );
			$d0 = self::operation_run( $op, $scope, 'd0', $payload, $cleanup_only );
			if ( is_wp_error( $d0 ) || ! $d0['succeeded'] ) {
				return is_wp_error( $d0 ) ? $d0 : self::lifecycle_error( 'delete_failed' );
			}
			// Automatic absence repair is eventual: keep legacy uncertainty recorded,
			// fence known writers and rescan later. Explicit exclusion keeps its stronger gate.
			if ( ! empty( $op['legacy_unknown'] ) && 'withdraw_media' !== $op['action'] ) {
				return self::lifecycle_error( 'legacy_writer_identity_unknown' );
			}
			$automatic = 'withdraw_media' === $op['action'];
			$known = $op['old_terminal'] ?? array();
			$unverified = $op['unverified_writers'] ?? array();
			$progress = static function ( string $reason ) use ( &$known, &$unverified ): array {
				return array( 'old_terminal' => $known, 'unverified_writers' => $unverified, 'reason' => $reason );
			};
			$checked = 0;
			foreach ( $op['old'] as $key ) {
				if ( isset( $known[ $key ] ) || ( $automatic && isset( $unverified[ $key ] ) ) ) { continue; }
				if ( $checked++ >= 4 ) { return $progress( 'checking_old_writers' ); }
				$entry = $scope['dispatches'][ $key ] ?? array();
				if ( 'not_sent' === ( $entry['send_state'] ?? '' ) ) {
					$known[ $key ] = array( 'not_sent' => true );
					continue;
				}
				if ( empty( $entry['run_id'] ) ) {
					if ( $automatic ) { return $progress( self::recover_old_producer( $key, $entry ) ? 'checking_old_writers' : 'old_writer_identity_unknown' ); }
					if ( ! empty( $entry['payload'] ) ) { self::dispatch_mutation( $entry['payload'], $key, 'old_replay', $op['id'] ); }
					return $progress( 'old_writer_identity_unknown' );
				}
				$witness = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( $entry, $automatic );
				if ( is_wp_error( $witness ) ) { return $progress( $witness->get_error_code() ); }
				if ( ! empty( $witness['exit_unverified'] ) ) {
					$unverified[ $key ] = $witness['run_id'];
					continue;
				}
				$known[ $key ] = array( 'run_id' => $witness['run_id'], 'status' => $witness['status'] );
			}
			$terminal = array_values( array_filter( $known, static function ( $witness ) { return isset( $witness['run_id'] ); } ) );
			usort( $terminal, static function ( $a, $b ) { return strcmp( $a['run_id'], $b['run_id'] ); } );
			$recheck = (int) ( $op['c1_recheck'] ?? 0 );
			if ( ! empty( $terminal ) || ! empty( $unverified ) ) {
				$phase = 'c1_' . hash( 'sha256', (string) wp_json_encode( $terminal ) );
				if ( $recheck > 0 ) { $phase .= '_' . $recheck; }
				if ( isset( $op['c1'] ) && $op['c1'] !== $phase ) {
					return self::lifecycle_error( 'terminal_set_changed' );
				}
				if ( ! isset( $op['c1'] ) ) {
					return $progress( '' ) + array( 'c1' => $phase, 'terminal_writers' => $terminal );
				}
				$c1 = self::operation_run( $op, $scope, $phase, $payload, $cleanup_only );
				if ( is_wp_error( $c1 ) || ! $c1['succeeded'] ) {
					return is_wp_error( $c1 ) ? $c1 : self::lifecycle_error( 'compensation_failed' );
				}
			}
			$presence = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_source_presence( $op['items'] );
			if ( is_wp_error( $presence ) ) {
				return $presence;
			}
			foreach ( $presence['items'] as $row ) {
				if ( $row['document_present'] || $row['stored_chunk_count'] || $row['associated_comment_document_count'] || $row['associated_comment_stored_chunk_count'] ) {
					if ( $automatic && ! empty( $unverified ) ) {
						// A late write landed after C1. Advance the delete identity only
						// on positive presence evidence; the existing poll cap still applies.
						// null makes isset(c1) false so the new phase is persisted before dispatch.
						return $progress( 'source_still_present' ) + array( 'c1' => null, 'c1_recheck' => $recheck + 1 );
					}
					return self::lifecycle_error( 'source_still_present' );
				}
			}
			return $progress( '' ) + array( 'status' => 'completed', 'observed_at' => $presence['observed_at'] );
		}

		private static function advance_source_restore( array $op, array $scope ) {
			foreach ( $op['items'] as $item ) {
				if ( ! self::eligible_source( $item ) || ! self::is_enabled() ) {
					return self::lifecycle_error( 'restore_not_indexable' );
				}
			}
			if ( ! isset( $op['restore_payloads'] ) ) {
				$presence = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_source_presence( $op['items'] );
				if ( is_wp_error( $presence ) || ! is_bool( $presence['comments_enabled'] ?? null ) ) {
					return self::lifecycle_error( 'comments_configuration_unknown' );
				}
				$payloads = self::source_restore_payloads( $op['items'], $presence['comments_enabled'] );
				return is_wp_error( $payloads ) ? $payloads : array( 'restore_payloads' => $payloads, 'restore_comments_enabled' => $presence['comments_enabled'] );
			}
			// A local snapshot may predate a membership change or this upgrade. Do not resend stale text.
			foreach ( $op['restore_payloads'] as $index => $payload ) {
				$key = self::lifecycle_key( $op, 'restore_' . $index );
				if ( empty( $scope['dispatches'][ $key ]['run_id'] ) && ! self::replay_still_public( $payload['input'] ) ) {
					return self::lifecycle_error( 'restore_not_indexable' );
				}
				$witness = self::operation_run( $op, $scope, 'restore_' . $index, $payload );
				if ( is_wp_error( $witness ) || ! $witness['succeeded'] ) {
					return is_wp_error( $witness ) ? $witness : self::lifecycle_error( 'restore_failed' );
				}
				$result = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_restore_result( $witness['run_id'], $payload );
				if ( is_wp_error( $result ) ) { return $result; }
			}
			$presence = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_source_presence( $op['items'] );
			if ( is_wp_error( $presence ) ) {
				return $presence;
			}
			if ( $op['restore_comments_enabled'] !== $presence['comments_enabled'] ) { return self::lifecycle_error( 'comments_configuration_changed' ); }
			$comments = array();
			foreach ( $op['restore_payloads'] as $payload ) {
				foreach ( $payload['input']['comments'] ?? array() as $comment ) { $comments[ $comment['post_id'] ] = 1 + ( $comments[ $comment['post_id'] ] ?? 0 ); }
			}
			foreach ( $presence['items'] as $row ) {
				if ( ! $row['public_document_present'] || $row['public_chunk_count'] < 1 ) {
					return self::lifecycle_error( 'restore_public_chunks_missing' );
				}
				$expected_comments = $comments[ $row['source_id'] ] ?? 0;
				if ( 'media' !== $row['source_type'] && ( $row['associated_comment_document_count'] < $expected_comments || $row['associated_comment_stored_chunk_count'] < $expected_comments ) ) { return self::lifecycle_error( 'restore_comments_missing' ); }
			}
			return array( 'status' => 'completed', 'reason' => '', 'observed_at' => $presence['observed_at'] );
		}

		/** Local selection and save hooks must not perform loopback I/O. Not authority to send. */
		public static function eligible_source( array $item ): bool {
			$post = get_post( $item['source_id'] );
			if ( 'media' !== $item['source_type'] ) {
				return self::is_public_post( $post ) && $post->post_type === $item['source_type'];
			}
			return is_object( $post ) && 'attachment' === $post->post_type && in_array( $post->post_status, array( 'inherit', 'publish' ), true )
				&& '' === $post->post_password && (int) $post->post_parent > 0
				&& in_array( $post->post_mime_type, self::IMAGE_TYPES, true )
				&& self::is_public_post( get_post( (int) $post->post_parent ) );
		}

		public static function public_source( array $item ) {
			if ( ! self::eligible_source( $item ) ) { return null; }
			$id = $item['source_id'];
			unset( self::$post_document_memo[ $id ], self::$guest_media[ $id ] );
			return 'media' === $item['source_type'] ? self::media_document( $id ) : ( self::post_document( get_post( $id ) ) ?: null );
		}

		private static function media_document( int $id ): ?array {
			if ( ! self::eligible_source( array( 'source_type' => 'media', 'source_id' => $id ) ) ) { return null; }
			self::prime_documents( array( $id ) );
			$row = self::$guest_media[ $id ] ?? array();
			$post = get_post( $id );
			$url = wp_get_attachment_url( $id );
			if ( (int) $post->post_parent !== ( $row['post'] ?? null ) || $url !== ( $row['source_url'] ?? null )
				|| ! in_array( $row['status'] ?? null, array( 'inherit', 'publish' ), true ) ) { return null; }
			$alt = self::visible_text( $row['alt_text'] ?? '' ) ?? '';
			$title = self::bounded_text( self::visible_text( $row['title']['rendered'] ?? '' ) ?? '', 500 );
			// An auto-excerpt can flatten hidden description markup into apparent plain text.
			$caption = '' === trim( $post->post_excerpt ) ? '' : self::bounded_text( self::visible_text( $row['caption']['rendered'] ?? '' ) ?? '', 1000 );
			$description = self::bounded_text( self::visible_text( $row['description']['rendered'] ?? '' ) ?? '', self::MAX_DOCUMENT_CHARS );
			if ( ! is_string( $url ) || ! preg_match( '#\Ahttps?://#', $url ) || '' === trim( $title . $alt . $caption . $description ) ) {
				return null;
			}
			$media = array( 'attachment_id' => $id, 'mime_type' => $post->post_mime_type, 'url' => $url, 'title' => $title, 'alt' => self::bounded_text( $alt, 1000 ), 'caption' => $caption, 'description' => $description, 'modified_gmt' => $post->post_modified_gmt );
			$encoded = wp_json_encode( $media );
			if ( ! is_string( $encoded ) ) {
				return null;
			}
			$media['media_fingerprint'] = hash( 'sha256', $encoded );
			return $media;
		}

		private static function guest_link( array $row ): string {
			$link = $row['link'] ?? '';
			return is_string( $link ) && strlen( $link ) <= 2048 ? esc_url_raw( $link ) : '';
		}

		private static function guest_comment( array $row, int $parent ): ?array {
			if ( $parent !== ( $row['post'] ?? null ) || 'approved' !== ( $row['status'] ?? null ) ) { return null; }
			$text = self::visible_text( $row['content']['rendered'] ?? null );
			if ( null === $text || '' === trim( $text ) ) { return null; }
			return array( 'comment_id' => $row['id'], 'post_id' => $parent, 'comment_status' => 'approved',
				'content_excerpt' => self::bounded_text( $text, self::MAX_DOCUMENT_CHARS ), 'url' => self::guest_link( $row ) );
		}

		private static function source_restore_payloads( array $items, bool $comments_enabled ) {
			self::$post_document_memo = self::$guest_media = array();
			self::prime_documents( array_column( $items, 'source_id' ) );
			$documents = array();
			$media = array();
			$comments = array();
			foreach ( $items as $item ) {
				$source = 'media' === $item['source_type'] ? self::media_document( $item['source_id'] ) : ( self::$post_document_memo[ $item['source_id'] ] ?? null );
				if ( ! $source || ! self::eligible_source( $item ) ) {
					return self::lifecycle_error( 'restore_not_indexable' );
				}
				if ( 'media' === $item['source_type'] ) {
					$media[] = $source;
					continue;
				}
				$documents[] = $source;
				if ( $comments_enabled ) {
					if ( ! function_exists( 'get_comments' ) ) {
						return self::lifecycle_error( 'comments_unavailable' );
					}
					$local = get_comments( array( 'post_id' => $item['source_id'], 'status' => 'approve', 'type' => 'comment', 'number' => 201 ) );
					if ( count( $local ) + count( $comments ) + count( $documents ) > self::MANUAL_INDEX_POSTS ) { return self::lifecycle_error( 'comments_delivery_limit' ); }
					$rows = self::guest_rows( 'comments', array_map( 'absint', array_column( $local, 'comment_ID' ) ) );
					foreach ( $local as $comment ) {
						if ( (int) $comment->comment_post_ID !== $item['source_id'] || ! in_array( (string) $comment->comment_approved, array( '1', 'approve', 'approved' ), true ) ) {
							return self::lifecycle_error( 'comments_invalid' );
						}
						$guest = self::guest_comment( $rows[ $comment->comment_ID ] ?? array(), $item['source_id'] );
						if ( ! $guest ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
						$comments[] = $guest + array( 'created_gmt' => $comment->comment_date_gmt );
					}
				}
			}
			if ( count( $comments ) + count( $documents ) > self::MANUAL_INDEX_POSTS ) {
				return self::lifecycle_error( 'comments_delivery_limit' );
			}
			$payloads = array();
			if ( $documents ) {
				$payloads[] = self::operation_payload( array( 'sync_mode' => 'refresh', 'documents' => $documents, 'comments' => $comments ) );
			}
			if ( $media ) {
				$payloads[] = self::operation_payload( array( 'sync_mode' => 'refresh', 'media_items' => $media ) );
			}
			foreach ( $payloads as $payload ) {
				$encoded = wp_json_encode( $payload );
				if ( ! is_string( $encoded ) || strlen( $encoded ) > 900000 ) { return self::lifecycle_error( 'restore_payload_limit' ); }
			}
			return $payloads;
		}

		/** Plan with IDs only. Do not populate the object cache with a site's entire corpus. */
		private static function full_typed_batches( array $post_ids ): array {
			$sources = self::source_lifecycle_summary()['items'];
			$base = array( 'posts_per_page' => self::MANUAL_MAX_POSTS, 'fields' => 'ids', 'no_found_rows' => true, 'has_password' => false, 'orderby' => 'ID', 'order' => 'ASC' );
			$types = array();
			if ( $post_ids ) {
				foreach ( self::readable_post_types() as $type ) {
					$selected = get_posts( array( 'post_type' => $type, 'post__in' => $post_ids, 'post_status' => 'publish' ) + $base );
					foreach ( $selected as $id ) { $types[ $id ] = $type; }
				}
			}
			$posts = array();
			foreach ( $post_ids as $id ) {
				if ( isset( $types[ $id ] ) && ! isset( $sources[ $types[ $id ] . ':' . $id ] ) ) {
					$posts[] = array( 'source_type' => $types[ $id ], 'source_id' => $id );
				}
			}
			$batches = array_chunk( $posts, self::BACKGROUND_ITEMS );
			if ( count( $posts ) >= self::MANUAL_MAX_POSTS ) { return $batches; }
			$images = get_posts( array( 'post_type' => 'attachment', 'post_status' => array( 'inherit', 'publish' ),
				'fields' => 'id=>parent', 'post_mime_type' => implode( ',', self::IMAGE_TYPES ), 'post_parent__not_in' => array( 0 ) ) + $base );
			if ( ! $images ) { return $batches; }
			$readable = self::readable_post_types();
			if ( ! $readable ) { return $batches; }
			$parents = get_posts( array( 'post_type' => $readable, 'post_status' => 'publish', 'post__in' => array_values( array_unique( $images ) ) ) + $base );
			$public = array_fill_keys( $parents, true );
			$remaining = self::MANUAL_MAX_POSTS - count( $posts );
			foreach ( $images as $id => $parent ) {
				if ( ! isset( $public[ $parent ] ) || isset( $sources[ 'media:' . $id ] ) ) { continue; }
				// A local image can require a separate 8 MiB upload. Never group these.
				$batches[] = array( array( 'source_type' => 'media', 'source_id' => (int) $id ) );
				if ( 0 === --$remaining ) { break; }
			}
			return $batches;
		}

		/** Combine only unsent refresh slices. Maintenance counts and attempted keys never move. */
		private static function prepare_start_window( array &$cursor ): bool {
			$index = $cursor['next_batch'];
			$first = $cursor['typed_batches'][ $index ];
			if ( 'media' === $first[0]['source_type'] ) { return true; }
			$expected = $cursor;
			$window = $first;
			$slices = 1;
			$type = $first[0]['source_type'];
			$limit = min( 20, (int) $cursor['read_window'] );
			// Only speculate on a single REST collection. Never multiply page requests.
			if ( 1 === count( array_unique( array_column( $first, 'source_type' ) ) ) ) {
				for ( $i = $index + 1; $i < $cursor['batch_count']; ++$i ) {
					$more = $cursor['typed_batches'][ $i ];
					if ( count( $window ) + count( $more ) > $limit || array_diff( array_column( $more, 'source_type' ), array( $type ) ) ) { break; }
					$window = array_merge( $window, $more );
					++$slices;
				}
			}
			self::$single_page_window = self::$guest_pressure = false;
			$started = hrtime( true );
			self::prime_documents( array_column( $window, 'source_id' ), array_column( $first, 'source_id' ) );
			$elapsed = hrtime( true ) - $started;
			$pressure = self::$single_page_window || self::$guest_pressure || $elapsed >= 800000000;
			$accepted = 0;
			$bytes = 0;
			foreach ( $window as $item ) {
				$doc = self::$post_document_memo[ $item['source_id'] ] ?? null;
				if ( ! $doc ) { break; }
				$bytes += strlen( (string) wp_json_encode( $doc ) ) + 32;
				if ( $bytes > 600000 ) { break; }
				++$accepted;
			}
			$pressure = $pressure || $accepted < count( $window );
			if ( self::$single_page_window && count( $first ) > 1 ) {
				array_splice( $cursor['typed_batches'], $index, 1, array( array( $first[0] ), array_slice( $first, 1 ) ) );
				$cursor['batch_count'] = count( $cursor['typed_batches'] );
			} elseif ( ! $pressure && $slices > 1 ) {
				array_splice( $cursor['typed_batches'], $index, $slices, array( $window ) );
				$cursor['batch_count'] = count( $cursor['typed_batches'] );
			}
			$fast = ! $pressure && $elapsed < 350000000 && $bytes < 300000;
			$cursor['fast_reads'] = $fast ? min( 2, ( $cursor['fast_reads'] ?? 0 ) + 1 ) : 0;
			$cursor['read_window'] = $pressure ? self::BACKGROUND_ITEMS : ( 2 === $cursor['fast_reads'] ? 20 : 12 );
			$cursor['read_pause'] = $pressure ? self::BATCH_PAUSE : ( $fast ? 10 : 25 );
			$cursor['window_pinned'] = true;
			return self::compare_and_swap_full_index_delivery_cursor( $expected, $cursor );
		}

		/** Pack only the current edit slice against actual escaped wire bytes. */
		private static function buffered_slice( array $ids ): array {
			$batch = array();
			$bytes = 0;
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				$source = 'attachment' === ( $post->post_type ?? '' ) ? self::media_document( $id )
					: ( self::is_public_post( $post ) ? self::post_document( $post ) : array() );
				$size = strlen( (string) wp_json_encode( $source ) ) + 32;
				if ( $batch && $bytes + $size > 600000 ) { break; }
				$batch[] = $id;
				$bytes += $size;
			}
			return $batch;
		}

		/** Only successful WordPress attachment deletion supplies this event. */
		public static function handle_deleted_attachment( int $id, $post = null ): void {
			if ( is_object( $post ) && 'attachment' === ( $post->post_type ?? '' ) && self::is_enabled() ) {
				$result = self::queue_missing_media( array( $id ) );
				if ( is_wp_error( $result ) ) { self::record_media_reconciliation( $result->get_error_code() ); }
			}
		}

		/** Check one Cloud ID page per hourly callback, never a whole-site absence diff. */
		public static function reconcile_media_sources(): void {
			global $wpdb;
			if ( ! self::is_enabled() || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) { return; }
			$before = self::delivery_state();
			$namespace = self::lifecycle_scope();
			if ( ! self::can_write_scope( $before, $namespace ) ) {
				self::record_media_reconciliation( 'durability_full' );
				return;
			}
			$after = (int) ( $before['_lifecycle']['scopes'][ $namespace ]['media_reconcile_after'] ?? 0 );
			$page = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_media_source_page( $after );
			if ( is_wp_error( $page ) ) { self::record_media_reconciliation( $page->get_error_code() ); return; }
			if ( self::lifecycle_scope() !== $namespace ) { return; }
			$result = self::queue_missing_media( $page['source_ids'] );
			if ( is_wp_error( $result ) ) { self::record_media_reconciliation( $result->get_error_code() ); return; }
			$current = self::delivery_state();
			if ( self::lifecycle_scope() !== $namespace || $after !== (int) ( $current['_lifecycle']['scopes'][ $namespace ]['media_reconcile_after'] ?? 0 ) ) { return; }
			$next = self::make_room_for_scope( $current, $namespace );
			if ( null === $next ) {
				self::record_media_reconciliation( 'durability_full' );
				return;
			}
			$next['_lifecycle']['scopes'][ $namespace ] = array_merge( array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $current['_lifecycle']['coverage_started_without_credentials'] ) ), $current['_lifecycle']['scopes'][ $namespace ] ?? array(), array( 'media_reconcile_after' => $page['next_after_source_id'] ) );
			if ( $next === $current || self::compare_and_swap_delivery_state( $current, $next ) ) { self::record_media_reconciliation( '' ); }
		}

		private static function record_media_reconciliation( string $error ): void {
			update_option( self::STATUS_OPTION, array_merge( self::get_status(), array( 'media_reconcile_error' => sanitize_key( $error ), 'last_media_reconciled_at' => gmdate( 'c' ) ) ), false );
		}

		private static function media_still_missing( array $items ): bool {
			$ids = array_column( $items, 'source_id' );
			return $ids && count( $items ) === count( $ids ) && self::missing_media_ids( $ids ) === $ids;
		}

		/** Direct SQL is required: get_post() cannot distinguish a cache miss from absence. */
		private static function missing_media_ids( array $ids ) {
			global $wpdb;
			if ( empty( $ids ) ) { return array(); }
			if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) || ! method_exists( $wpdb, 'prepare' ) || empty( $wpdb->posts ) ) { return self::lifecycle_error( 'media_source_read_unavailable' ); }
			$slots = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$sql = $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ($slots)", $ids );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- exact bounded source evidence, deliberately bypassing caches.
			$present = $wpdb->get_col( $sql );
			if ( ! is_array( $present ) || ! empty( $wpdb->last_error ) ) { return self::lifecycle_error( 'media_source_read_failed' ); }
			foreach ( $present as $id ) {
				if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || ! in_array( (int) $id, $ids, true ) ) { return self::lifecycle_error( 'media_source_read_failed' ); }
			}
			return array_values( array_diff( $ids, array_map( 'intval', $present ) ) );
		}

		private static function queue_missing_media( array $ids ) {
			$missing = self::missing_media_ids( $ids );
			if ( is_wp_error( $missing ) ) { return $missing; }
			$protected = self::source_lifecycle_summary()['items'];
			$items = array();
			foreach ( $missing as $id ) {
				if ( ! isset( $protected[ 'media:' . $id ] ) ) { $items[] = array( 'source_type' => 'media', 'source_id' => $id ); }
			}
			if ( $items ) {
				$result = self::enqueue_source_operation( 'withdraw_media', $items );
				if ( is_wp_error( $result ) ) { return $result; }
			}
			$buffer = self::get_buffer();
			self::save_buffer( array_values( array_diff( $buffer['post_ids'], $missing ) ), $buffer['attempts'], false, null, $buffer );
			return true;
		}

		public static function handle_attachment_change( int $id ): void {
			$item = array( 'source_type' => 'media', 'source_id' => $id );
			if ( self::is_enabled() && self::eligible_source( $item ) ) {
				self::buffer_post_ids( array( $id ) );
			}
		}

		public static function handle_attachment_meta_change( $meta_id, $id, $key ): void {
			if ( in_array( $key, array( '_wp_attachment_image_alt', '_wp_attached_file' ), true ) ) {
				self::handle_attachment_change( (int) $id );
			}
		}


		private static function initialize_delivery_coverage(): void {
			if ( Npcink_Cloud_Addon_Settings::is_configured() ) { return; }
			$state = self::delivery_state();
			if ( empty( $state ) ) {
				self::compare_and_swap_delivery_state( $state, array( '_lifecycle' => array( 'coverage_started_without_credentials' => true ) ) );
			}
		}

		private static function get_maintenance_cursor(): array {
			$cursor = self::delivery_state();
			unset( $cursor['_lifecycle'] );
			return $cursor;
		}

		/**
		 * Claims the existing cursor option without overwriting active delivery.
		 *
		 * `add_option()` gives the normal empty-cursor path an atomic database claim.
		 * A blocked or otherwise inactive cursor may be replaced by an explicit new
		 * request without adding a second lock option.
		 *
		 * @param array<string,mixed> $cursor New delivery cursor.
		 * @return bool
		 */
		private static function claim_full_index_delivery_cursor( array $cursor ): bool {
			$before = self::delivery_state();
			$sources = $before['_lifecycle']['scopes'][ self::lifecycle_scope() ]['sources'] ?? array();
			foreach ( $sources as $source ) {
				if ( 'excluded' !== $source['state'] ) { return false; }
			}
			$current = $before;
			unset( $current['_lifecycle'] );
			if ( self::is_active_full_index_delivery( $current ) ) { return false; }
			if ( isset( $before['_lifecycle'] ) ) { $cursor['_lifecycle'] = $before['_lifecycle']; }
			return self::compare_and_swap_delivery_state( $before, $cursor );
		}

		/**
		 * Replaces or deletes exactly the cursor version read by the caller.
		 *
		 * The real WordPress path uses one conditional SQL write so a stale Cron
		 * callback cannot overwrite a newer administrator request. The narrow
		 * fallback keeps isolated behavior tests deterministic without `$wpdb`.
		 *
		 * @param array<string,mixed>      $expected Cursor version previously read.
		 * @param array<string,mixed>|null $replacement Replacement cursor, or null to delete.
		 * @return bool
		 */
		private static function compare_and_swap_delivery_state( array $expected, ?array $replacement ): bool {
			global $wpdb;
			if ( null !== $replacement && strlen( serialize( $replacement ) ) > 4194304 && strlen( serialize( $replacement ) ) > strlen( serialize( $expected ) ) ) { return false; }
			if ( array() === $expected && null !== $replacement && add_option( self::MAINTENANCE_OPTION, $replacement, '', false ) ) {
				return true;
			}

			if (
				isset( $wpdb )
				&& is_object( $wpdb )
				&& isset( $wpdb->options )
				&& is_string( $wpdb->options )
				&& method_exists( $wpdb, 'delete' )
				&& method_exists( $wpdb, 'update' )
			) {
				$expected_value = serialize( $expected );
				if ( null === $replacement ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Exact option-value matching provides the atomic compare-and-swap contract.
					$result = $wpdb->delete(
						$wpdb->options,
						array(
							'option_name' => self::MAINTENANCE_OPTION,
							'option_value' => $expected_value,
						),
						array( '%s', '%s' )
					);
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Exact option-value matching provides the atomic compare-and-swap contract.
					$result = $wpdb->update(
						$wpdb->options,
						array( 'option_value' => serialize( $replacement ) ),
						array(
							'option_name' => self::MAINTENANCE_OPTION,
							'option_value' => $expected_value,
						),
						array( '%s' ),
						array( '%s', '%s' )
					);
				}

				$changed = 1 === (int) $result;
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( self::MAINTENANCE_OPTION, 'options' );
					// A losing CAS may have read a request-local stale option value.
					if ( ! $changed ) { wp_cache_delete( 'alloptions', 'options' ); }
				}

				return $changed;
			}

			if ( self::delivery_state() !== $expected ) {
				return false;
			}

			if ( null === $replacement ) {
				return delete_option( self::MAINTENANCE_OPTION );
			}

			return update_option( self::MAINTENANCE_OPTION, $replacement, false );
		}

		/**
		 * Returns whether one bounded full-index delivery currently owns the cursor.
		 *
		 * @param array<string,mixed> $cursor Delivery cursor.
		 * @return bool
		 */
		private static function is_active_full_index_delivery( array $cursor ): bool {
			$request_id = sanitize_key( (string) ( $cursor['request_id'] ?? '' ) );
			$status = sanitize_key( (string) ( $cursor['status'] ?? '' ) );

			return '' !== $request_id && in_array( $status, array( 'queued', 'delivering', 'retrying' ), true );
		}

		/**
		 * Returns allowed public post types.
		 *
		 * @return array<int,string>
		 */
		private static function post_types(): array {
			$post_types = apply_filters( 'npcink_cloud_addon_site_knowledge_post_types', self::DEFAULT_POST_TYPES );
			$post_types = is_array( $post_types ) ? $post_types : self::DEFAULT_POST_TYPES;
			$post_types = array_values( array_unique( array_filter( array_map( 'sanitize_key', $post_types ) ) ) );

			return empty( $post_types ) ? self::DEFAULT_POST_TYPES : $post_types;
		}

		/** Restrict new plans, not visibility: a missing reader is never withdrawal evidence. */
		private static function readable_post_types(): array {
			return array_values( array_intersect( self::post_types(), self::DEFAULT_POST_TYPES ) );
		}

		/**
		 * Returns whether a post object is public and allowed.
		 *
		 * @param mixed $post Post object.
		 * @return bool
		 */
		private static function is_public_post( $post ): bool {
			$post_id = self::post_id_from_value( $post );
			$post_type = sanitize_key( (string) ( $post->post_type ?? '' ) );
			$post_status = sanitize_key( (string) ( $post->post_status ?? '' ) );
			$post_password = (string) ( $post->post_password ?? '' );

			return $post_id > 0
				&& 'publish' === $post_status
				&& '' === $post_password
				&& 'attachment' !== $post_type
				&& in_array( $post_type, self::post_types(), true );
		}

		/**
		 * Extracts post id from a post-like value.
		 *
		 * @param mixed $post Post-like value.
		 * @return int
		 */
		private static function post_id_from_value( $post ): int {
			if ( is_object( $post ) ) {
				return absint( $post->ID ?? 0 );
			}

			return absint( $post );
		}

		/**
		 * Extracts parent post id from a comment-like value.
		 *
		 * @param mixed $comment Comment-like value.
		 * @return int
		 */
		private static function post_id_from_comment( $comment ): int {
			if ( is_object( $comment ) ) {
				return absint( $comment->comment_post_ID ?? 0 );
			}

			return 0;
		}

		/**
		 * Returns a bounded plain text value.
		 *
		 * @param string $value Raw text.
		 * @param int    $limit Character limit.
		 * @return string
		 */
		private static function bounded_text( string $value, int $limit, ?array &$delivery_evidence = null ): string {
			if ( function_exists( 'strip_shortcodes' ) ) {
				$value = strip_shortcodes( $value );
			}
			$value = wp_strip_all_tags( $value );
			$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return self::byte_limit( self::remove_contact_details( $value ), $limit, $delivery_evidence );
		}

		private static function remove_contact_details( string $value, bool $keep_dates = false ): string {
			$value = preg_replace( '~(?:https?://|www\.)\S+~iu', ' ', $value );
			$value = preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu', ' ', is_string( $value ) ? $value : '' );
			$value = preg_replace_callback( '/(?:\+?\d[\s().-]*){7,}(?=(:[0-5][0-9](?!\d))?)/u', static function ( array $match ) use ( $keep_dates ): string {
				// Preserve only an entire calendar date, never a date-shaped substring of a contact number.
				$suffix = isset( $match[1] ) ? '\s+(?:[01]?\d|2[0-3])' : '[.)\s]*';
				if ( $keep_dates && preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})' . $suffix . '$/D', $match[0], $date )
					&& checkdate( (int) $date[2], (int) $date[3], (int) $date[1] ) ) { return $match[0]; }
				return ' ';
			}, is_string( $value ) ? $value : '' );
			$value = preg_replace( '/\s+/u', ' ', is_string( $value ) ? $value : '' );
			return trim( is_string( $value ) ? $value : '' );
		}

		private static function byte_limit( string $value, int $limit, ?array &$delivery_evidence = null ): string {
			$source_bytes = strlen( $value );
			$source_chars = null !== $delivery_evidence ? preg_match_all( '/./us', $value ) : 0;
			if ( $source_bytes > $limit ) {
				$value = substr( $value, 0, $limit );
				while ( '' !== $value && 1 !== preg_match( '//u', $value ) ) {
					$value = substr( $value, 0, -1 );
				}
			}
			if ( null !== $delivery_evidence ) {
				$delivery_evidence = array(
					'contract_version' => 'site_knowledge_delivery_evidence.v1',
					'projection_version' => self::MAX_POST_TEXT_BYTES === $limit ? 'wordpress_public_text_bytes.v3' : 'wordpress_public_text_bytes.v1',
					'length_basis' => 'sanitized_public_text_before_byte_limit',
					'source_bytes' => $source_bytes,
					'source_chars' => (int) $source_chars,
					'delivered_bytes' => strlen( $value ),
					'delivered_chars' => (int) preg_match_all( '/./us', $value ),
					'max_bytes' => $limit,
					'truncated' => $source_bytes > strlen( $value ),
				);
			}

			return $value;
		}

		/**
		 * At the scope cap, select at most one scan-only scope to replace in the
		 * caller's existing CAS. Reconnecting that scope restarts enumeration.
		 *
		 * @param array<string,mixed> $state Original delivery envelope.
		 * @param string              $namespace Scope being written.
		 * @return array<string,mixed>|null Replacement base, or null if capacity cannot be reclaimed.
		 */
		private static function make_room_for_scope( array $state, string $namespace ): ?array {
			$lifecycle = $state['_lifecycle'] ?? array();
			if ( ! is_array( $lifecycle ) ) {
				return null;
			}
			$scopes = $lifecycle['scopes'] ?? array();
			if ( ! is_array( $scopes ) ) { return null; }
			if ( isset( $scopes[ $namespace ] ) || count( $scopes ) < self::MAX_DELIVERY_SCOPES ) {
				return $state;
			}
			// A legacy full cursor or any dispatch owner can still need old state.
			if ( self::MAX_DELIVERY_SCOPES !== count( $scopes ) || 1 !== count( $state )
				|| true !== ( $lifecycle['coverage_started_without_credentials'] ?? null )
				|| array_diff_key( $lifecycle, array( 'coverage_started_without_credentials' => true, 'scopes' => true ) ) ) {
				return null;
			}
			foreach ( $scopes as $key => $scope ) {
				if ( ! is_string( $key ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $key ) || ! is_array( $scope ) || 5 !== count( $scope ) ) {
					continue;
				}
				$cursor = $scope['media_reconcile_after'] ?? null;
				if ( false === ( $scope['legacy_unknown'] ?? null ) && is_int( $cursor ) && $cursor >= 0
					&& array() === ( $scope['sources'] ?? null ) && array() === ( $scope['operations'] ?? null )
					&& array() === ( $scope['dispatches'] ?? null ) ) {
					unset( $state['_lifecycle']['scopes'][ $key ] );
					return $state;
				}
			}
			return null;
		}
	}
}
