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
		private const DEBOUNCE_SECONDS = 180;
		private const RETRY_SECONDS = 300;
			private const MAX_DELIVERY_ATTEMPTS = 3;
			private const MAX_RUN_POLLS = 120;
			private const RECONCILE_POSTS = 50;
			private const MANUAL_INDEX_POSTS = 200;
			private const MANUAL_MAX_POSTS = 10000;
			private const MAX_DOCUMENT_CHARS = 1800;
		private const MAX_POST_TEXT_BYTES = 48000;
		private const MAX_TAXONOMY_TERMS = 10;
		private const MAX_DELIVERY_SCOPES = 8;
		/**
		 * Post documents memoized for the duration of one delivery run, so the
		 * pre-send fingerprint and the sent payload share one build. Cleared at
		 * delivery entry points and before post-send freshness verification.
		 *
		 * @var array<int,array<string,mixed>>
		 */
		private static array $post_document_memo = array();
		private static array $guest_media = array();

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
			add_action( self::FLUSH_HOOK, array( __CLASS__, 'flush_buffer' ) );
			add_action( self::RECONCILE_HOOK, array( __CLASS__, 'buffer_recent_public_content' ) );

			add_action( 'add_attachment', array( __CLASS__, 'handle_attachment_change' ) );
			add_action( 'edit_attachment', array( __CLASS__, 'handle_attachment_change' ) );
			add_action( 'updated_post_meta', array( __CLASS__, 'handle_attachment_meta_change' ), 10, 4 );
			add_action( 'added_post_meta', array( __CLASS__, 'handle_attachment_meta_change' ), 10, 4 );
			add_action( 'deleted_post_meta', array( __CLASS__, 'handle_attachment_meta_change' ), 10, 4 );
			self::sync_schedule();
		}

		/**
		 * Returns whether the bridge can deliver through verified Cloud settings.
		 *
		 * @phpstan-impure Consent may change during a Cloud request.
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
			$initial = self::articles_enabled() ? ( self::article_scope()['initial'] ?? null ) : null;
			$maintenance = array();
			if ( $initial ) {
				$total = count( $initial['ids'] ) + $initial['sent'];
				$state = isset( $initial['pause_reason'] ) ? 'blocked' : ( $initial['sent'] ? 'delivering' : 'queued' );
				$maintenance = array( 'status' => $state, 'operation' => 'start', 'planned_items' => $total,
					'next_batch' => $initial['sent'], 'batch_count' => $total, 'pause_reason' => $initial['pause_reason'] ?? '' );
				$status['last_index_action'] = 'start';
				$status['last_index_action_status'] = $state;
				$status['last_index_action_selected_count'] = $status['last_index_action_batch_count'] = $total;
				$status['last_index_action_sent_count'] = $initial['sent'];
			} elseif ( self::get_maintenance_cursor() ) {
				$status['last_delivery_ok'] = false;
				$status['last_error_code'] = 'full_index_delivery_blocked';
			}
			$next_flush = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( self::FLUSH_HOOK ) : false;
			$next_reconcile = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( self::RECONCILE_HOOK ) : false;
			$reconcile_overdue = false !== $next_reconcile && (int) $next_reconcile < ( time() - ( 2 * HOUR_IN_SECONDS ) );
			$configured = Npcink_Cloud_Addon_Settings::is_configured();
			$verified = Npcink_Cloud_Addon_Settings::is_verified();
			$delivery_enabled = self::is_enabled();
			$access = $delivery_enabled && self::managed_article_environment()
				? Npcink_Cloud_Site_Knowledge_Runtime_Bridge::get_cached_status_summary() : array();
			$markers = self::articles_enabled() ? ( self::article_scope()['articles'] ?? array() ) : array();
			// A generic wakeup cannot deliver article markers, or vice versa.
			if ( $markers && ! $media_pending && ! $buffer['post_ids'] && function_exists( 'wp_next_scheduled' ) ) {
				$next_flush = wp_next_scheduled( self::FLUSH_HOOK, array( self::ARTICLE_CHANGE ) );
			}
			$buffer_count = count( $buffer['post_ids'] ) + count( $markers );
			if ( $markers && empty( $status['last_error_code'] ) && count( self::ready_articles() ) < count( array_filter( $markers, static fn( $m ) => ! isset( $m['capture'] ) ) ) ) {
				$status['last_delivery_ok'] = false;
				$status['last_error_code'] = 'delivery_attempts_exhausted';
			}
			$last_success_at = ! empty( $status['last_delivery_ok'] ) ? sanitize_text_field( (string) ( $status['last_delivered_at'] ?? '' ) ) : '';
			$has_error = '' !== $media_error || empty( $status['last_delivery_ok'] ) && ( '' !== (string) ( $status['last_delivery_error'] ?? '' ) || '' !== (string) ( $status['last_error_code'] ?? '' ) );
			$full_index_active = isset( $initial ) && ! isset( $initial['pause_reason'] );
			$bridge_status = ! $configured ? 'not_configured' : ( ! $verified ? 'unverified' : ( ! $delivery_enabled ? 'disabled' : ( $has_error ? 'error' : ( $buffer_count > 0 || $full_index_active || $media_pending ? 'queued' : 'idle' ) ) ) );

			return array(
				'owner' => 'cloud_addon',
				'mode' => 'site_knowledge_change_bridge',
				'status_contract' => self::STATUS_CONTRACT,
				'preferred_status_field' => 'change_bridge',
				'preferred_count_field' => 'buffer_count',
				'health_detail_version' => self::HEALTH_DETAIL_CONTRACT,
				'enabled' => $delivery_enabled,
				'article_delivery_enabled' => self::article_dispatch_allowed(),
				// Entry hint only. Cloud rechecks the grant before any paid search.
				'article_search_enabled' => true === ( $access['article_search'] ?? false ),
				'delivery_enabled' => $delivery_enabled,
				'configured' => $configured,
				'verified' => $verified,
				'status' => $bridge_status,
				'buffer_count' => $buffer_count,
				'buffer_semantics' => 'bounded_delivery_buffer',
				'buffer_truth' => 'local_delivery_durability_only',
				'delivery_attempts' => absint( $buffer['attempts'] ?? 0 ),
				'max_buffer_items' => self::MAX_BUFFER_ITEMS,
				'batch_size' => 1,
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
				'index_pause_id' => $initial['pause_id'] ?? '',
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
			if ( $new_status !== $old_status && ( 'publish' === $old_status || 'publish' === $new_status ) ) {
				self::mark_child_images( self::post_id_from_value( $post ) );
			}
			// save_post captures publications. This hook only captures loss of visibility.
			if ( 'publish' === $old_status && 'publish' !== $new_status && is_object( $post ) && '' === ( $post->post_password ?? '' ) ) {
				self::mark_article( self::post_id_from_value( $post ), $post, true );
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
			if ( ! empty( $before->post_content ) && $after->post_content !== $before->post_content ) { self::mark_embedded_images( $before ); }
			if ( $after->post_password !== $before->post_password ) { self::mark_child_images( $post_id ); }
			if ( $post_id === self::post_id_from_value( $before ) && $post_id === self::post_id_from_value( $after )
				&& self::is_public_post( $before )
				&& ( '' !== $after->post_password || ( $before->post_type !== $after->post_type && ( ! self::is_public_post( $after ) || ! self::article_type_allowed( $after->post_type ) ) ) ) ) {
				self::mark_article( $post_id, $before, true );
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
			self::mark_embedded_images( $post );
			if ( self::is_public_post( $post ) && in_array( $post->post_type, self::DEFAULT_POST_TYPES, true ) ) {
				self::mark_article( $post_id, $post, false );
			}
		}

		/** Never promote another environment's queue or an existing host grant. */
		public static function managed_article_environment( bool $fresh_status = false ): bool {
			$env = wp_get_environment_type();
			$binding = get_option( 'npcink_cloud_native_article_scope', '' );
			if ( ! is_string( $binding ) ) { return false; }
			$generation = get_option( 'npcink_cloud_native_article_capture', '' );
			if ( ! is_string( $generation ) ) { return false; }
			if ( ! in_array( $env, array( 'development', 'production' ), true ) ) { return false; }
			$development = 'development' === $env;
			if ( '' !== $generation && $development !== ( str_starts_with( $generation, 'capture:development:' ) || str_starts_with( $generation, 'denied:development:' ) ) ) { return false; }
			if ( '' !== $binding ) {
				if ( ! $development ) { return str_starts_with( $binding, 'production:' ); }
				if ( self::environment_scope() === $binding ) { return true; }
				// A new key can receive its own grant, never the old key's cached permission or queue.
				if ( ! $fresh_status || ! preg_match( '/^development:([a-f0-9]{64})$/D', $binding, $match ) ) { return false; }
				$old = self::delivery_state()['_lifecycle']['scopes'][ $match[1] ] ?? array();
				if ( ! is_array( $old ) || ! empty( $old['articles'] ) || ! empty( $old['initial'] ) ) { return false; }
			}
			// Consent can be disabled while a pending marker still belongs to the other environment.
			$prior = self::article_scope();
			if ( ! empty( $prior['dispatches'] ) || ! empty( $prior['initial'] ) ) { return false; }
			$prefix = 'capture:' . self::environment_scope() . ':';
			foreach ( $prior['articles'] ?? array() as $marker ) {
				if ( ! is_string( $marker['capture'] ?? null ) || ! str_starts_with( $marker['capture'], $prefix ) ) { return false; }
			}
			return true;
		}

		/** @phpstan-impure */
		private static function articles_enabled(): bool {
			$environment = wp_get_environment_type();
			$scope = self::lifecycle_scope();
			$binding = get_option( 'npcink_cloud_native_article_scope', '' );
			return ( ( in_array( $environment, array( 'production', 'development' ), true ) && $environment . ':' . $scope === $binding )
				|| ( in_array( $environment, array( 'local', 'development' ), true ) && $scope === $binding ) )
				&& self::is_enabled() && in_array( 'post', self::post_types(), true );
		}

		/** Never perform a network read from a save hook or within the dispatch CAS. */
		private static function article_dispatch_allowed( bool $refresh = false, bool $withdraw = false ): bool {
			if ( ! self::articles_enabled() ) { return false; }
			if ( ! self::managed_article_environment() ) {
				return in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
					&& self::lifecycle_scope() === get_option( 'npcink_cloud_native_article_scope', '' );
			}
			$status = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::get_cached_status_summary();
			if ( $refresh && 'cached' !== $status['state'] ) {
				$status = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::refresh_status_summary();
			}
			return empty( $status['stale'] ) && ( true === ( $status['article_delivery'] ?? false )
				|| ( $withdraw && ! empty( $status['article_bound'] ) && 'paused' === ( $status['delivery_state']['article'] ?? '' ) ) );
		}

		/** A post-only site grant never implies permission to upload pages. */
		private static function article_type_allowed( string $type ): bool {
			return in_array( $type, self::readable_post_types(), true )
				&& ( 'post' === $type || ( ! self::managed_article_environment() && true === ( self::article_scope()['pages'] ?? false ) ) );
		}

		/** Consume the original snapshot after core has cleared the post cache. */
		public static function handle_deleted_post( int $id, $post = null ): void {
			self::mark_embedded_images( $post );
			if ( $id !== self::post_id_from_value( $post ) || ! self::is_public_post( $post ) ) {
				return;
			}
			self::mark_article( $id, $post, true );
		}

		private static function article_scope(): array {
			return self::delivery_state()['_lifecycle']['scopes'][ self::lifecycle_scope() ] ?? array();
		}

		private static function schedule_articles( int $delay = 30 ): void {
			if ( self::articles_enabled() && self::ready_articles() ) {
				self::schedule_flush( $delay, array( self::ARTICLE_CHANGE ) );
			}
		}

		/** Never replace the last established binding merely by visiting another site. */
		private static function sync_article_capture(): void {
			$option = 'npcink_cloud_native_article_capture';
			$generation = (string) get_option( $option, '' );
			if ( ! self::is_enabled() || ! in_array( 'post', self::post_types(), true ) ) {
				if ( '' !== $generation ) { delete_option( $option ); }
				return;
			}
			if ( str_starts_with( $generation, 'capture:' . self::environment_scope() . ':' ) || 'denied:' . self::environment_scope() === $generation ) { return; }
			if ( '' !== $generation ) { delete_option( $option ); }
			if ( ! self::articles_enabled() ) {
				add_option( $option, 'capture:' . self::environment_scope() . ':' . wp_generate_uuid4(), '', false );
			}
		}

		/** Bind before promotion. A missed queue CAS can resume on the next fresh status. */
		public static function resolve_article_capture( string $generation, bool $allowed ): void {
			if ( ! self::managed_article_environment( true ) || ! self::is_enabled() || ! in_array( 'post', self::post_types(), true ) ) { return; }
			$scope = self::lifecycle_scope();
			$option = 'npcink_cloud_native_article_capture';
			if ( $generation !== get_option( $option, '' ) ) { return; }
			if ( $allowed && ! self::articles_enabled() ) {
				if ( ! update_option( 'npcink_cloud_native_article_scope', wp_get_environment_type() . ':' . $scope, false ) ) { return; }
			}
			if ( '' === $generation && self::articles_enabled() && ! array_column( self::article_scope()['articles'] ?? array(), 'capture' ) ) { return; }
			$closing = $generation;
			if ( ! $allowed ) {
				$closing = 'denied:' . self::environment_scope();
				if ( $generation !== $closing && ! update_option( $option, $closing, false ) ) {
					// A failed binding write must not preserve an explicitly refused batch.
					if ( $generation !== get_option( $option, '' ) ) { return; }
					delete_option( $option );
					$closing = (string) get_option( $option, '' );
				}
			}
			$capture = str_starts_with( $generation, 'capture:' . self::environment_scope() . ':' ) ? $generation : '';
			for ( $i = 0; $i < 4; ++$i ) {
				$before = self::delivery_state();
				$after = $before;
				foreach ( $before['_lifecycle']['scopes'][ $scope ]['articles'] ?? array() as $id => $marker ) {
					if ( ! isset( $marker['capture'] ) ) { continue; }
					if ( $allowed && '' !== $capture && $capture === $marker['capture'] ) {
						unset( $after['_lifecycle']['scopes'][ $scope ]['articles'][ $id ]['capture'] );
					} else {
						unset( $after['_lifecycle']['scopes'][ $scope ]['articles'][ $id ] );
					}
				}
				if ( $closing !== get_option( $option, '' ) || ! self::is_enabled() ) { return; }
				if ( $before === $after || self::compare_and_swap_delivery_state( $before, $after ) ) {
					if ( $allowed && $closing === get_option( $option, '' ) && self::articles_enabled() ) {
						if ( '' !== $closing ) { delete_option( $option ); }
						self::schedule_articles();
					}
					return;
				}
			}
		}

		private static function mark_article( int $id, $post, bool $withdraw ): void {
			if ( $id < 1 || $id !== self::post_id_from_value( $post ) || ! in_array( $post->post_type, self::DEFAULT_POST_TYPES, true )
				|| ( ! self::article_type_allowed( $post->post_type ) && ! ( $withdraw && isset( self::article_scope()['articles'][ $id ] ) ) ) ) {
				return;
			}
			$marker = array( 'key' => 'article_' . wp_generate_uuid4(), 'withdraw' => $withdraw, 'polls' => 0 );
			if ( ! self::articles_enabled() ) {
				if ( ! self::managed_article_environment() || 'post' !== $post->post_type || ! self::is_enabled() || ! in_array( 'post', self::post_types(), true ) ) { return; }
				$binding = (string) get_option( 'npcink_cloud_native_article_capture', '' );
				if ( ! str_starts_with( $binding, 'capture:' . self::environment_scope() . ':' ) ) { return; }
				$prior = self::article_scope()['articles'][ $id ] ?? null;
				if ( $withdraw ) {
					if ( isset( $prior['capture'] ) ) { self::store_article( $id, $prior, null ); }
					return;
				}
				if ( ! empty( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::get_cached_status_summary()['article_delivery_denied'] ) ) { return; }
				$marker['capture'] = $binding;
			}
			if ( ! self::store_article( $id, null, $marker ) ) {
				self::record_dropped_changes( 1 );
			}
			self::schedule_articles( $withdraw ? 1 : 30 );
		}

		/** Only a new edit may replace another revision. Rotate unfinished IDs. */
		private static function store_article( int $id, ?array $expected, ?array $outcome ): bool {
			$namespace = self::lifecycle_scope();
			for ( $i = 0; $i < 4; ++$i ) {
				$marker = $outcome; // A lost CAS must not turn a paused result into null (success).
				$before = self::delivery_state();
				$next = self::make_room_for_scope( $before, $namespace );
				if ( null === $next ) { return false; }
				$scope = $before['_lifecycle']['scopes'][ $namespace ] ?? array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $before['_lifecycle']['coverage_started_without_credentials'] ) );
				if ( null !== $expected && $expected !== ( $scope['articles'][ $id ] ?? null ) ) { return false; }
				if ( isset( $marker['capture'] ) && ( self::articles_enabled() || $marker['capture'] !== get_option( 'npcink_cloud_native_article_capture', '' )
					|| isset( $scope['initial'] ) || ( isset( $scope['articles'][ $id ] ) && ! isset( $scope['articles'][ $id ]['capture'] ) ) ) ) { return false; }
				$old = $scope['articles'][ $id ]['key'] ?? '';
				unset( $scope['articles'][ $id ] );
				if ( isset( $scope['initial']['ids'][ $id ] ) ) {
					if ( null === $expected || ! empty( $marker['withdraw'] ) ) {
						// A real edit supersedes this planned snapshot, never its budget intent.
						if ( $id === array_key_first( $scope['initial']['ids'] ) && in_array( $scope['initial']['pause_reason'] ?? '', array( 'delivery_failed', 'receipt_pending' ), true ) ) {
							unset( $scope['initial']['pause_reason'], $scope['initial']['pause_id'] );
						}
						unset( $scope['initial']['ids'][ $id ] );
					} elseif ( null === $marker ) {
						unset( $scope['initial']['ids'][ $id ] );
						++$scope['initial']['sent'];
					} elseif ( ! empty( $marker['failed'] ) || $marker['polls'] >= self::MAX_RUN_POLLS ) {
						$scope['initial']['pause_id'] = wp_generate_uuid4();
						$entry = $scope['dispatches'][ $marker['key'] ] ?? array();
						if ( empty( $marker['failed'] ) && $entry && 'not_sent' !== ( $entry['send_state'] ?? '' ) ) {
							$scope['initial']['pause_reason'] = 'receipt_pending';
						} else {
							$scope['initial']['pause_reason'] = $marker['pause_reason'] ?? 'delivery_failed';
							$marker = null;
						}
					}
				}
				if ( $old !== ( $marker['key'] ?? '' ) && $old !== ( $before['_lifecycle']['owner']['key'] ?? '' )
					&& 'article' === ( $scope['dispatches'][ $old ]['purpose'] ?? '' ) ) {
					// Article dispatches are never generic source-operation witnesses.
					unset( $scope['dispatches'][ $old ] );
				}
				if ( null !== $marker ) {
					if ( count( $scope['articles'] ?? array() ) >= self::MAX_BUFFER_ITEMS ) {
						if ( isset( $marker['capture'] ) ) { return false; }
						// Reclaim only inactive uploads. Never evict an in-flight writer or removal.
						foreach ( $scope['articles'] as $other => $stale ) {
							if ( isset( $stale['operation_source'] ) || $stale['withdraw'] || ( empty( $stale['failed'] ) && $stale['polls'] < self::MAX_RUN_POLLS )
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
				self::advance_initial( $scope );
				if ( empty( $scope['articles'] ) ) { unset( $scope['articles'] ); }
				$next['_lifecycle']['scopes'][ $namespace ] = $scope;
				if ( $next === $before || self::compare_and_swap_delivery_state( $before, $next ) ) { return true; }
			}
			return false;
		}

		private static function ready_articles(): array {
			return array_filter( self::article_scope()['articles'] ?? array(), static fn( $m ) => ! isset( $m['capture'] ) && ( $m['withdraw'] || ( empty( $m['failed'] ) && $m['polls'] < self::MAX_RUN_POLLS ) ) );
		}

		private static function flush_articles(): void {
			if ( ! self::articles_enabled() ) { return; }
			$ready = self::ready_articles();
			if ( ! $ready ) { return; }
			// Without a current grant, leave unsent work for hourly reconciliation.
			// Previously sent requests may still need their receipts, never a resend.
			$scope = self::article_scope();
			$allowed = self::article_dispatch_allowed( true );
			if ( ! $allowed ) {
				$cleanup = self::article_dispatch_allowed( false, true );
				$ready = array_filter( $ready, static fn( $m ) => ( $cleanup && $m['withdraw'] ) || isset( $scope['dispatches'][ $m['key'] ] ) );
				if ( ! $ready ) { return; }
			}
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
			if ( $allowed && array_filter( self::ready_articles(), static fn( $m ) => $m['polls'] < self::MAX_DELIVERY_ATTEMPTS ) ) { self::schedule_articles(); }
		}

		private static function deliver_article( int $id, array $marker, array $scope ): ?array {
			$key = $marker['key'];
			$entry = $scope['dispatches'][ $key ] ?? array();
			$post = get_post( $id );
			$withdraw = ! self::is_public_post( $post ) || ! self::article_type_allowed( $post->post_type ) || isset( $scope['sources'][ $post->post_type . ':' . $id ] );
			if ( $marker['withdraw'] !== $withdraw ) {
				return array( 'key' => 'article_' . wp_generate_uuid4(), 'withdraw' => $withdraw, 'polls' => 0 );
			}
			$marker['polls'] = min( self::MAX_RUN_POLLS, $marker['polls'] + 1 );
			if ( ! $withdraw && 'uncertain' === ( $entry['send_state'] ?? '' ) ) {
				$entry['run_id'] = self::lookup_run_id( $key );
				if ( '' === $entry['run_id'] ) { return $marker; }
			}
			if ( empty( $entry['run_id'] ) ) {
				if ( ! self::article_dispatch_allowed( false, $withdraw ) ) { return $scope['articles'][ $id ]; }
				$document = null;
				if ( ! $withdraw ) {
					$document = self::public_source( array( 'source_type' => $post->post_type, 'source_id' => $id ) );
					if ( ! $document || ! self::articles_enabled() || ! self::article_type_allowed( $document['post_type'] )
						|| ! $document['url'] || strlen( $document['url'] ) > 2000 || ! $document['modified_gmt']
						|| ! self::is_public_post( get_post( $id ) ) || $scope['articles'][ $id ] !== ( self::article_scope()['articles'][ $id ] ?? null ) ) { return $marker; }
					unset( $document['source'], $document['kind'], $document['id'], $document['excerpt'] );
				}
				$payload = self::operation_payload( array(
					'index_surface' => 'wordpress_native_articles_v1', 'source_revision' => $marker['revision'], 'sync_mode' => 'refresh', 'post_ids' => array( $id ),
					'documents' => $withdraw ? array() : array( $document ), 'withdrawn_post_ids' => $withdraw ? array( $id ) : array(),
				) );
				$payload['input']['contract_version'] = self::ARTICLE_CHANGE;
				if ( isset( $marker['operation_source'] ) ) { $payload['input']['operation_source'] = $marker['operation_source']; }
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
					$code = $witness['error_code'] ?? '';
					if ( isset( $marker['operation_source'] ) && ! empty( $witness['exit_unverified'] ) && ! in_array( $code, array( 'site_knowledge.index_budget_exhausted', 'site_knowledge.capacity_exhausted' ), true ) ) {
						$marker['polls'] = self::MAX_RUN_POLLS;
						return $marker;
					}
					$marker['failed'] = true;
					if ( isset( $marker['operation_source'] ) && in_array( $code, array( 'site_knowledge.index_budget_exhausted', 'site_knowledge.capacity_exhausted' ), true ) ) {
						$marker['pause_reason'] = substr( $code, strlen( 'site_knowledge.' ) );
					}
				}
				return $marker;
			}
			$truncated = $entry['truncated'] ?? $marker['truncated'] ?? null;
			if ( ! $withdraw && ! is_bool( $truncated ) ) { return $marker; }
			$confirmed = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_article_result( $entry['run_id'], $withdraw, true === $truncated );
			if ( true === $confirmed ) { return null; }
			if ( $withdraw && $marker['polls'] >= self::MAX_RUN_POLLS ) {
				// Terminal success but no usable result (e.g. expired): repeat only an ID withdrawal.
				$marker['key'] = 'article_' . wp_generate_uuid4();
			}
			return $marker;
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

		/** Recheck the requested identity after guest I/O. Only the public document builder applies byte limits. */
		private static function guest_post_text( $post, ?array $row, int $id, string $type ): ?array {
			if ( ! self::is_public_post( $post ) || $id !== (int) $post->ID || $type !== $post->post_type
				|| $id !== ( $row['id'] ?? null ) || $type !== ( $row['type'] ?? null ) || 'publish' !== ( $row['status'] ?? null )
				|| false !== ( $row['content']['protected'] ?? null ) ) { return null; }
			$title = $row['title']['rendered'] ?? null;
			$body = $row['content']['rendered'] ?? null;
			$title = self::article_text( $title );
			$body = self::article_text( $body );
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
		private static function guest_request( string $url, string $query, array $fallback_ids, bool &$oversize = false ): ?array {
			$status = 0;
			$bytes = self::guest_http( $url, $query, '', $status, $oversize );
			if ( $fallback_ids && in_array( $status, array( 401, 403, 404, 405, 410 ), true ) ) {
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
			if ( null === $bytes || ! str_starts_with( ltrim( $bytes ), '[' ) ) { return null; }
			$row = json_decode( $bytes, true );
			return is_array( $row ) ? $row : null;
		}

		public static function media_guest_ready(): bool {
			return self::guest_origin_allowed( rest_url( 'wp/v2/media' ) );
		}

		private static function guest_origin_allowed( string $url ): bool {
			$origin = wp_parse_url( home_url() );
			$target = wp_parse_url( $url );
			if ( ! is_array( $target ) || ! is_array( $origin ) || empty( $target['host'] ) || 'https' !== ( $target['scheme'] ?? '' )
				|| isset( $target['user'] ) || isset( $target['pass'] ) || isset( $target['fragment'] )
				|| ! class_exists( 'DOMDocument' ) ) { return false; }
			foreach ( array( 'scheme', 'host', 'port' ) as $field ) {
				if ( ( $origin[ $field ] ?? null ) !== ( $target[ $field ] ?? null ) ) { return false; }
			}
			return true;
		}

		private static function guest_http( string $url, string $query, string $token, int &$status = 0, bool &$oversize = false ): ?string {
			if ( ! self::guest_origin_allowed( $url ) ) { return null; }
			$target = wp_parse_url( $url );
			$args = array( 'headers' => array( 'Cache-Control' => 'no-cache' ), 'cookies' => array(), 'redirection' => 0, 'timeout' => 3, 'limit_response_size' => 1048576, 'sslverify' => true );
			if ( defined( 'NPCINK_CLOUD_NATIVE_ARTICLE_CA' ) ) {
				$ca = constant( 'NPCINK_CLOUD_NATIVE_ARTICLE_CA' );
				if ( ! is_string( $ca ) || ! str_starts_with( $ca, '/' ) || ! is_file( $ca ) || ! is_readable( $ca ) ) { return null; }
				$args['sslcertificates'] = $ca;
			}
			if ( '' !== $token ) {
				$args['headers'] += array( 'X-Npcink-Guest-Body' => $token, 'Accept' => 'text/html' );
			} elseif ( isset( $target['query'] ) ) {
				// Core uses ?rest_route=... when pretty permalinks are disabled.
				if ( ! preg_match( '~^rest_route=/wp/v2/(?:posts|pages|media)(?:/[0-9]+)?/?$~D', rawurldecode( $target['query'] ) ) ) { return null; }
				$query = '&' . substr( $query, 1 );
			}
			$response = wp_safe_remote_get( $url . $query, $args );
			if ( is_wp_error( $response ) ) { return null; }
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 !== $status ) { return null; }
			$bytes = wp_remote_retrieve_body( $response );
			if ( strlen( $bytes ) >= $args['limit_response_size'] ) { $oversize = true; return null; }
			return $bytes;
		}

		private static function visible_text( $html ): ?string {
			if ( ! is_string( $html ) || str_contains( $html, "\0" ) ) { return null; }
			$dom = new DOMDocument();
			if ( ! $dom->loadHTML( '<meta charset="utf-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) { return null; }
			$xpath = new DOMXPath( $dom );
			foreach ( $xpath->query( '//script|//style|//template|//noscript|//iframe|//form|//textarea|//select|//datalist|//option|//object|//*[@hidden or @aria-hidden="true" or @style or @class]' ) as $node ) {
				if ( $node instanceof DOMElement && ! $node->hasAttribute( 'hidden' ) && 'true' !== $node->getAttribute( 'aria-hidden' )
					&& ! in_array( $node->tagName, array( 'script', 'style', 'template', 'noscript', 'iframe', 'form', 'textarea', 'select', 'datalist', 'option', 'object' ), true )
					&& ! preg_match( '/display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0\b/i', $node->getAttribute( 'style' ) )
					&& ! preg_match( '/\b(hidden|hide|content_hide|screen-reader-text|d-none)\b/i', $node->getAttribute( 'class' ) ) ) { continue; }
				$node->parentNode?->removeChild( $node );
			}
			foreach ( $xpath->query( '//br|//p|//div|//li|//td|//tr|//pre|//h1|//h2|//h3|//h4|//figcaption' ) as $node ) {
				$node->appendChild( $dom->createTextNode( ' ' ) );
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

		private static function article_text( $html ): ?string {
			$plain = self::visible_text( $html );
			if ( null === $plain ) { return null; }
			// The DOM already decoded entities. Pass text, never live markup, to the optional AI helper.
			if ( function_exists( 'WordPress\\AI\\normalize_content' )
				&& ! has_filter( 'wpai_pre_normalize_content' ) && ! has_filter( 'wpai_normalize_content' ) ) {
				$plain = \WordPress\AI\normalize_content( htmlspecialchars( $plain, ENT_NOQUOTES, 'UTF-8' ) );
			}
			// Literal comparisons/templates must not become HTML on the wire, even without AI.
			$plain = preg_replace_callback( '~</?[a-z!?][^>]*>~i', static function ( array $match ): string {
				return str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $match[0] );
			}, $plain );
			if ( null === $plain ) { return null; }
			$plain = preg_replace( '/\s+/u', ' ', $plain );
			if ( null === $plain ) { return null; }
			return trim( $plain );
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
			$scope = self::lifecycle_scope();
			$summary = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::refresh_status_summary();
			if ( $scope !== self::lifecycle_scope() || ! self::is_enabled() ) { return; }
			$articles = self::articles_enabled();
			self::schedule_articles();
			$managed = self::managed_images();
			$checked = ( $managed || self::legacy_media_allowed() ) ? self::reconcile_media_page() : ! isset( $summary['media_bound'] );
			if ( $scope !== self::lifecycle_scope() || ! self::is_enabled() || $articles !== self::articles_enabled() || $managed !== self::managed_images() ) { return; }
			$article_ready = ! $articles || ( self::article_dispatch_allowed() && 'fresh' === ( $summary['state'] ?? '' )
				&& ( ! self::ready_articles() || wp_next_scheduled( self::FLUSH_HOOK, array( self::ARTICLE_CHANGE ) ) ) );
			if ( $managed && ( ! $checked || empty( $summary['media_bound'] ) || 'fresh' !== ( $summary['state'] ?? '' ) ) ) { return; }
			if ( ! $managed && ( $articles || ! self::legacy_media_allowed() ) ) {
				if ( $articles && $checked && $article_ready ) {
					update_option( self::STATUS_OPTION, array_merge( self::get_status(), array( 'last_reconciled_at' => gmdate( 'c' ) ) ), false );
				}
				return;
			}
			$cursor = self::get_reconciliation_cursor();
			if ( $managed ) {
				$parents = self::article_scope()['media_parents'] ?? array();
				if ( $parents && ! self::scan_children( array_key_first( $parents ), reset( $parents ) ) ) { return; }
				$since = get_option( 'npcink_cloud_native_media_scope' )['since'] ?? '';
				if ( ! $since ) { return; }
				if ( $cursor['modified_gmt'] < $since ) { $cursor = array( 'modified_gmt' => $since, 'post_id' => 0 ); }
			}
			$posts = self::query_reconciliation_posts( $cursor );
			if ( null === $posts ) {
				return; // A failed read is not a completed reconciliation.
			}
			if ( empty( $posts ) ) {
				if ( ! $article_ready ) { return; }
				update_option( self::STATUS_OPTION, array_merge( self::get_status(), array( 'last_reconciled_at' => gmdate( 'c' ) ) ), false );
				return;
			}

			$post_ids = array();
			$last_post = array();
			$buffer = self::get_buffer();
			$active = ! $managed || self::environment_scope() === ( $buffer['_raw']['media_scope'] ?? null );
			$buffered_ids = array_fill_keys( $active ? $buffer['post_ids'] : array(), true );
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
			if ( ! $article_ready ) { return; }
			update_option( self::STATUS_OPTION, array_merge( self::get_status(), array( 'last_reconciled_at' => gmdate( 'c' ) ) ), false );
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

			$buffer = self::get_buffer();
			if ( empty( $buffer['post_ids'] ) ) {
				return self::record_delivery_result( true, 0, '' );
			}

			if ( $buffer['retry_after'] > time() ) {
				self::schedule_flush( $buffer['retry_after'] - time() );
				return self::get_status();
			}

			// Untyped historical IDs are not evidence of a media or article removal.
			$id = $buffer['post_ids'][0];
			$managed = self::managed_images();
			$bound = $buffer['_raw']['media_scope'] ?? '';
			if ( ! $managed && ! self::legacy_media_allowed() ) { return self::get_status(); }
			if ( ( $managed ? self::environment_scope() !== $bound : '' !== $bound )
				|| ! empty( $buffer['_raw']['comment_changes'] ) || ( ! $managed && 'attachment' !== ( get_post( $id )->post_type ?? '' ) ) ) {
				return self::record_delivery_result( false, 0, '', 'historical_delivery_pending' );
			}
			$post_ids = array( $id );
			$sent_fingerprints = $managed ? array() : self::delivery_fingerprints( $post_ids );
			$result = $managed ? Npcink_Cloud_Native_Media_Transport::deliver_change( $id ) : self::send_buffered_attachment( $id );
			if ( $managed && ( ! self::managed_images() || $bound !== self::environment_scope() ) ) {
				self::schedule_flush( self::RETRY_SECONDS );
				return self::get_status();
			}
			if ( is_wp_error( $result ) ) {
				return self::retry_buffer( $buffer, $post_ids, $result->get_error_message() );
			}

			if ( function_exists( 'wp_cache_delete' ) ) { wp_cache_delete( self::BUFFER_OPTION, 'options' ); }
			$latest_buffer = self::get_buffer();
			if ( $managed && ( $bound !== ( $latest_buffer['_raw']['media_scope'] ?? null )
				|| ! isset( $buffer['_raw']['revisions'][ $id ] )
				|| $buffer['_raw']['revisions'][ $id ] !== ( $latest_buffer['_raw']['revisions'][ $id ] ?? null ) ) ) {
				self::schedule_flush( self::DEBOUNCE_SECONDS );
				return self::get_status();
			}
			$remaining = $managed ? array_diff( $latest_buffer['post_ids'], $post_ids ) : self::remaining_after_delivery( $latest_buffer['post_ids'], $post_ids, $sent_fingerprints );
			if ( ! self::save_buffer( $remaining, 0, true, null, $latest_buffer ) ) { self::schedule_flush( self::RETRY_SECONDS ); return self::get_status(); }
			if ( ! empty( $remaining ) ) {
				self::schedule_flush( self::BATCH_PAUSE );
			}

			return self::record_delivery_result( true, count( $post_ids ), '' );
		}

		/** Retained media history is not a lock. Check only on explicit start; never replay or retire a writer here. */
		private static function media_history_settled( array $scope, string $namespace ): bool {
			if ( ! is_array( $scope['operations'] ?? array() ) || ! is_array( $scope['dispatches'] ?? array() ) ) { return false; }
			foreach ( $scope['operations'] ?? array() as $op ) {
				if ( 'withdraw_media' === ( $op['action'] ?? null ) && 'completed' !== ( $op['status'] ?? null ) ) { return false; }
			}
			foreach ( $scope['dispatches'] ?? array() as $key => $entry ) {
				if ( ! is_string( $key ) || ! preg_match( '/\A[A-Za-z0-9._:-]{1,200}\z/', $key ) || $key !== ( $entry['key'] ?? null ) || 'accepted' !== ( $entry['send_state'] ?? null ) ) { return false; }
				if ( 'withdraw_media' === ( $entry['purpose'] ?? null ) ) {
					$id = $entry['operation'] ?? null;
					$op = is_string( $id ) ? ( $scope['operations'][ $id ] ?? array() ) : array();
					if ( $id !== ( $op['id'] ?? null ) || 'withdraw_media' !== ( $op['action'] ?? null ) || 'completed' !== ( $op['status'] ?? null ) ) { return false; }
				} elseif ( 'producer' !== ( $entry['purpose'] ?? null ) || ! empty( $entry['operation'] ) ) { return false; }
				$witness = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( $entry );
				if ( is_wp_error( $witness ) || ! $witness['succeeded'] || $namespace !== self::lifecycle_scope()
					|| ! Npcink_Cloud_Addon_Settings::is_verified() || ! self::articles_enabled() ) { return false; }
			}
			return true;
		}

		/** Explicit initial delivery uses exactly the edit writer and its receipt. */
		public static function request_manual_index_operation( string $operation, string $pause_id = '' ) {
			if ( ! Npcink_Cloud_Addon_Settings::is_verified() ) {
				return new WP_Error( 'cloud_site_knowledge_unverified', __( 'Connect this site first.', 'npcink-cloud-addon' ) );
			}
			if ( ! in_array( $operation, array( 'start', 'resume', 'continue_budget' ), true ) || ! self::articles_enabled() ) {
				return new WP_Error( 'cloud_site_knowledge_index_action_not_allowed', __( 'The requested Site Knowledge index action is not supported.', 'npcink-cloud-addon' ) );
			}
			$namespace = self::lifecycle_scope();
			$before = self::delivery_state();
			$next = self::make_room_for_scope( $before, $namespace );
			$scope = $before['_lifecycle']['scopes'][ $namespace ] ?? array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $before['_lifecycle']['coverage_started_without_credentials'] ) );
			$busy = new WP_Error( 'cloud_site_knowledge_delivery_in_progress', __( 'Refresh the page to check indexing status.', 'npcink-cloud-addon' ) );
			if ( null === $next || self::get_maintenance_cursor() || ! empty( $before['_lifecycle']['owner'] ) || self::get_buffer()['post_ids'] ) { return $busy; }
			if ( 'start' === $operation ) {
				if ( isset( $scope['initial'] ) || ! empty( $scope['articles'] ) ) { return $busy; }
				$ids = self::all_public_post_ids();
				foreach ( $scope['sources'] as $source ) {
					if ( 'excluded' !== $source['state'] ) { return $busy; }
					if ( in_array( $source['source_type'], self::DEFAULT_POST_TYPES, true ) ) { unset( $ids[ $source['source_id'] ] ); }
				}
				if ( ! $ids ) {
					return new WP_Error( 'cloud_site_knowledge_no_public_content', __( 'No public posts or pages were found for Site Knowledge indexing.', 'npcink-cloud-addon' ) );
				}
				if ( ! self::media_history_settled( $scope, $namespace ) || $before !== self::delivery_state() ) { return $busy; }
				$ids = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::missing_articles( $ids );
				if ( null === $ids ) { return $busy; }
				if ( ! $ids ) {
					return new WP_Error( 'cloud_site_knowledge_no_missing_content', __( 'No public posts or pages were found for Site Knowledge indexing.', 'npcink-cloud-addon' ) );
				}
				$scope['initial'] = array( 'ids' => $ids, 'sent' => 0, 'source' => 'admin_start' );
			} else {
				$reason = $scope['initial']['pause_reason'] ?? '';
				if ( '' === $pause_id || $pause_id !== ( $scope['initial']['pause_id'] ?? '' )
					|| ( 'continue_budget' === $operation ) !== ( 'index_budget_exhausted' === $reason ) ) { return $busy; }
				if ( 'index_budget_exhausted' === $reason ) {
					$scope['initial']['source'] = 'admin_continue';
				} elseif ( 'capacity_exhausted' === $reason ) {
					if ( empty( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::refresh_status_summary()['capacity_available'] ) ) { return $busy; }
				} elseif ( 'receipt_pending' === $reason ) {
					$id = array_key_first( $scope['initial']['ids'] );
					$key = $scope['articles'][ $id ]['key'] ?? '';
					if ( ! isset( $scope['dispatches'][ $key ] ) ) { return $busy; }
					$scope['articles'][ $id ]['polls'] = 0;
				} elseif ( 'delivery_failed' !== $reason ) { return $busy; }
				unset( $scope['initial']['pause_reason'], $scope['initial']['pause_id'] );
			}
			self::advance_initial( $scope );
			$next['_lifecycle']['scopes'][ $namespace ] = $scope;
			if ( ! self::article_dispatch_allowed() || $namespace !== self::lifecycle_scope() || ! self::compare_and_swap_delivery_state( $before, $next ) ) { return $busy; }
			self::schedule_articles( 0 );
			return self::health_snapshot();
		}

		/** Called inside the marker CAS. Only one planned ID occupies a queue slot. */
		private static function advance_initial( array &$scope ): void {
			if ( ! isset( $scope['initial'] ) ) { return; }
			$id = array_key_first( $scope['initial']['ids'] );
			if ( null === $id ) {
				unset( $scope['initial'] );
				return;
			}
			if ( isset( $scope['initial']['pause_reason'] ) || isset( $scope['articles'][ $id ] ) || count( $scope['articles'] ?? array() ) >= self::MAX_BUFFER_ITEMS ) { return; }
			$scope['article_revision'] = max( (int) ( microtime( true ) * 1000000 ), ( $scope['article_revision'] ?? 0 ) + 1 );
			$scope['articles'][ $id ] = array( 'key' => 'article_' . wp_generate_uuid4(), 'withdraw' => false, 'polls' => 0,
				'revision' => $scope['article_revision'], 'operation_source' => $scope['initial']['source'] );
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
			 * Normalizes a Cloud run id without changing its case.
			 *
			 * @param string $value Raw Cloud run id.
			 * @return string
			 */
			private static function normalize_cloud_run_id( string $value ): string {
				return 1 === preg_match( '/\A[A-Za-z0-9._:-]+\z/', $value ) ? $value : '';
			}

		/**
		 * Keeps reconcile cron aligned with Cloud configuration.
		 *
		 * @return void
		 */
			public static function sync_schedule(): void {
			// Record consent before the first hourly status succeeds. This does not grant delivery.
			$env = wp_get_environment_type();
			if ( self::managed_article_environment() ) { self::sync_article_capture(); }
			if ( in_array( $env, array( 'production', 'development' ), true ) ) {
				$binding = get_option( 'npcink_cloud_native_media_scope', array() );
				$capture = 'production' === $env ? 'capture_scope' : 'development_capture_scope';
				$key = isset( $binding[ $capture ] ) ? $capture : $env . '_scope';
				if ( is_array( $binding ) && ! array_diff( array_keys( $binding ), array( $key, 'since' ) ) ) {
					if ( self::is_enabled() ) {
						$scope = self::lifecycle_scope();
						if ( ! $binding || ( isset( $binding[ $key ] ) && $binding[ $key ] !== $scope ) ) {
							update_option( 'npcink_cloud_native_media_scope', array( $capture => $scope, 'since' => gmdate( 'Y-m-d H:i:s' ) ), false );
						}
					} elseif ( isset( $binding[ $key ] ) ) {
						delete_option( 'npcink_cloud_native_media_scope' );
					}
				}
			}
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

			$buffer = self::get_buffer();
			if ( ! empty( $buffer['post_ids'] ) || self::has_pending_source_operations() ) {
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
		private static function buffer_post_ids( array $post_ids, bool $allow_eviction = true, int $tries = 3, bool $visibility_change = false ): bool {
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
			$managed = self::managed_images();
			if ( $buffer['_raw'] && ( $managed ? self::environment_scope() : '' ) !== ( $buffer['_raw']['media_scope'] ?? '' ) ) {
				if ( ! $managed || isset( $buffer['_raw']['prior'] ) ) { return false; }
				// Freeze the exact legacy envelope. It cannot authorize the new channel.
				$buffer['prior'] = $buffer['_raw'];
				$buffer['post_ids'] = array();
				$buffer['attempts'] = 0;
			}
			$merged = array_values( array_unique( array_merge( $buffer['post_ids'], $clean ) ) );
			$dropped = max( 0, count( $merged ) - self::MAX_BUFFER_ITEMS );
			if ( $dropped ) {
				if ( ! $allow_eviction ) {
					self::schedule_flush( self::DEBOUNCE_SECONDS );
					return false;
				}
				// Overflow can occur on an editor save. Never hydrate 500 post bodies to find an eviction.
				$lookup = array( 'post__in' => $merged, 'fields' => 'ids', 'posts_per_page' => count( $merged ), 'no_found_rows' => true, 'orderby' => 'none' );
				$media = array_fill_keys( get_posts( array( 'post_type' => 'attachment', 'post_status' => array( 'inherit', 'publish' ) ) + $lookup ), true );
				foreach ( $merged as $offset => $candidate ) {
					if ( count( $merged ) <= self::MAX_BUFFER_ITEMS ) { break; }
					if ( isset( $media[ $candidate ] ) ) { unset( $merged[ $offset ] ); }
				}
				if ( count( $merged ) > self::MAX_BUFFER_ITEMS ) { return false; }
				$merged = array_slice( array_values( $merged ), -self::MAX_BUFFER_ITEMS );
			}
			if ( ( ! $managed || ( ! $allow_eviction && ! $visibility_change ) ) && $merged === array_values( $buffer['post_ids'] ) ) {
				if ( $dropped ) { self::record_dropped_changes( $dropped ); }
				self::schedule_flush( self::DEBOUNCE_SECONDS );
				return ! array_diff( $clean, $merged );
			}

			if ( ! self::save_buffer( $merged, $buffer['attempts'], empty( $buffer['post_ids'] ), null, $buffer, $clean ) ) {
				if ( $tries > 0 ) { return self::buffer_post_ids( $post_ids, $allow_eviction, $tries - 1, $visibility_change ); }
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

			if ( ! is_object( $wpdb ) || empty( $wpdb->posts ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
				return null;
			}
			$sql = "SELECT ID, post_modified_gmt FROM {$wpdb->posts} WHERE post_status IN (%s, %s) AND post_type = %s";
			$params = array( 'publish', 'inherit', 'attachment' );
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

		/** Keep the existing wire order and delivery key for uncertain attachment retries. */
		private static function send_buffered_attachment( int $id ) {
			if ( isset( self::source_lifecycle_summary()['items'][ 'media:' . $id ] )
				|| ! self::eligible_source( array( 'source_type' => 'media', 'source_id' => $id ) ) ) { return array(); }
			$media = self::media_document( $id );
			if ( ! $media ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
			$payload = self::operation_payload( array() );
			$payload['retry_max'] = 1;
			$payload['input'] = array(
				'contract_version' => 'site_knowledge_sync.v1', 'sync_mode' => 'refresh',
				'operation_source' => 'change_bridge', 'max_posts' => self::MAX_BATCH_ITEMS,
				'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false,
				'withdrawn_post_ids' => array(), 'withdrawn_comment_ids' => array(), 'media_items' => array( $media ),
			);
			return self::dispatch_mutation( $payload, self::change_batch_idempotency_key( $payload['input'] ) );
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

		/** The status sample can also include pages, password-protected and excluded posts. */
		public static function has_initial_candidate( array $indexed ): bool {
			foreach ( self::article_scope()['sources'] ?? array() as $source ) {
				if ( in_array( $source['source_type'], self::DEFAULT_POST_TYPES, true ) ) { $indexed[] = $source['source_id']; }
			}
			return (bool) self::all_public_post_ids( $indexed, 1 );
		}

		/**
			 * Returns bounded public post/page ids for manual index operations.
			 *
			 * @return array<int,true>
			 */
			private static function all_public_post_ids( array $skip = array(), int $limit = self::MANUAL_MAX_POSTS ): array {
				$types = array_values( array_filter( self::readable_post_types(), array( self::class, 'article_type_allowed' ) ) );
				if ( ! $types || ! function_exists( 'get_posts' ) ) {
					return array();
				}

				$posts = get_posts(
					array(
						'post_type' => $types,
						'has_password' => false,
						'post_status' => 'publish',
						'posts_per_page' => $limit,
						'post__not_in' => $skip,
						'orderby' => 'modified',
						'order' => 'DESC',
						'fields' => 'ids',
						'no_found_rows' => true,
					)
				);

				return is_array( $posts )
					? array_fill_keys( array_filter( array_map( 'absint', $posts ) ), true )
					: array();
			}

		/** Read only requested identities, as a separate visitor; context=view alone is not anonymous. */
		private static function guest_rows( string $route, array $ids, bool &$failed = false ): array {
			$failed = false;
			$fields = array(
				'posts' => 'id,type,status,title,content,link,_links,_embedded',
				'pages' => 'id,type,status,title,content,link,_links,_embedded',
				'media' => 'id,post,status,title,caption,description,alt_text,source_url',
			);
			$rows = array();
			foreach ( array_chunk( array_unique( $ids ), self::MAX_BATCH_ITEMS ) as $chunk ) {
				$query = '?context=view&_fields=' . $fields[ $route ] . '&include=' . implode( ',', array_map( 'absint', $chunk ) ) . '&per_page=' . count( $chunk );
				$oversize = false;
				$text_route = in_array( $route, array( 'posts', 'pages' ), true );
				$fallback_ids = $text_route ? $chunk : array();
				$response = self::guest_request( rest_url( 'wp/v2/' . $route ), $query . ( $text_route ? '&_embed=wp:term' : '' ), $fallback_ids, $oversize );
				if ( $oversize && count( $chunk ) > 1 && count( $chunk ) <= self::BACKGROUND_ITEMS ) {
					foreach ( array_chunk( $chunk, (int) ceil( count( $chunk ) / 2 ) ) as $half ) {
						$rows += self::guest_rows( $route, $half, $failed );
						if ( $failed ) { return array(); }
					}
					continue;
				}
				if ( ! is_array( $response ) || array_values( $response ) !== $response ) { $failed = true; return array(); }
				foreach ( $response as $row ) {
					$id = $row['id'] ?? null;
					if ( ! is_array( $row ) || ! is_int( $id ) || ! in_array( $id, $chunk, true ) || isset( $rows[ $id ] ) ) { $failed = true; return array(); }
					$rows[ $id ] = $row;
				}
			}
			return $rows;
		}

		/** Only invoked for the current delivery, never while planning a site-wide cursor. */
		private static function prime_documents( array $ids ): void {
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
				$rows = self::guest_rows( $type . 's', $group );
				$current = self::current_guest_ids( array_keys( $rows ), $type );
				foreach ( array_intersect_key( $rows, $current ) as $id => $row ) {
					$post = get_post( $id );
					$text = self::guest_post_text( $post, $row, $id, $type );
					if ( null === $text ) { continue; }
					list( $title, $body ) = $text;
					$content = self::byte_limit( $body, self::MAX_POST_TEXT_BYTES );
					$delivery_evidence = array(
						'contract_version' => 'site_knowledge_delivery_evidence.v1',
						'projection_version' => 'wordpress_public_text_bytes.v3',
						'length_basis' => 'sanitized_public_text_before_byte_limit',
						'source_bytes' => strlen( $body ),
						'source_chars' => (int) preg_match_all( '/./us', $body ),
						'delivered_bytes' => strlen( $content ),
						'delivered_chars' => (int) preg_match_all( '/./us', $content ),
						'max_bytes' => self::MAX_POST_TEXT_BYTES,
						'truncated' => $body !== $content,
					);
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
			$document = self::media_document( $post_id ) ?? array( 'post_id' => $post_id, 'missing' => true );
			unset( $document['delivery_evidence'] );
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
		private static function save_buffer( array $post_ids, int $attempts, bool $new_delivery, ?int $retry_after, array $buffer, array $changed = array() ): bool {
			$post_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
			if ( ! isset( $buffer['prior'] ) && ! empty( $buffer['_raw']['comment_changes'] ) ) { return false; }
			$next = ! $post_ids ? null : array(
				'post_ids' => $post_ids,
				'delivery_id' => $new_delivery ? wp_generate_uuid4() : $buffer['delivery_id'],
				'attempts' => max( 0, $attempts ),
				'retry_after' => $new_delivery ? 0 : ( $retry_after ?? $buffer['retry_after'] ),
				'updated_at' => gmdate( 'c' ),
			);
			if ( $next && self::managed_images() ) {
				$next['media_scope'] = self::environment_scope();
				$prior = $buffer['prior'] ?? $buffer['_raw']['prior'] ?? null;
				if ( $prior ) { $next['prior'] = $prior; }
				$next['revisions'] = array_intersect_key( $buffer['_raw']['revisions'] ?? array(), array_flip( $post_ids ) );
				foreach ( array_intersect( $changed, $post_ids ) as $id ) { $next['revisions'][ $id ] = wp_generate_uuid4(); }
			} elseif ( ! $next && isset( $buffer['_raw']['prior'] ) ) {
				$next = $buffer['_raw']['prior'];
			}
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

		/** One durable envelope shares the existing maintenance option and SQL CAS. */
		private static function delivery_state(): array {
			$value = get_option( self::MAINTENANCE_OPTION, array() );
			return is_array( $value ) ? $value : array();
		}

		/** @phpstan-impure */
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
			if ( 'payload_invalid' === $code ) {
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
		private static function enqueue_media_withdrawal( $selection ) {
			$items = self::normalize_source_selection( $selection );
			if ( is_wp_error( $items ) ) { return $items; }
			if ( ! self::is_enabled() ) {
				return self::lifecycle_error( 'not_verified' );
			}
			foreach ( $items as $item ) {
				if ( 'media' !== $item['source_type'] ) {
					return self::lifecycle_error( 'source_not_public' );
				}
			}
			$before = self::delivery_state();
			$namespace = self::lifecycle_scope();
			$next = self::make_room_for_scope( $before, $namespace );
			$scope = $next['_lifecycle']['scopes'][ $namespace ] ?? array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $before['_lifecycle']['coverage_started_without_credentials'] ) );
			// Completed intents may retire; pending/blocked identities never age out.
			foreach ( $scope['operations'] as $operation_id => $completed ) {
				if ( 'withdraw_media' !== $completed['action'] || 'completed' !== $completed['status'] ) { continue; }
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
				if ( '' !== $prior ) {
					return self::lifecycle_error( 'source_operation_overlap' );
				}
			}
			$id = sanitize_key( wp_generate_uuid4() );
			$set_hash = hash( 'sha256', (string) wp_json_encode( $items ) );
			$legacy = self::get_maintenance_cursor();
			$old = array_keys( array_filter( $scope['dispatches'], static function ( $entry ) { return 'producer' === ( $entry['purpose'] ?? '' ); } ) );
			$op = array( 'id' => $id, 'action' => 'withdraw_media', 'items' => $items, 'set_hash' => $set_hash, 'status' => 'pending', 'polls' => 0, 'old' => $old, 'legacy_unknown' => ( ! empty( $legacy ) && ! isset( $legacy['typed_batches'] ) ) || ! empty( $scope['legacy_unknown'] ) );
			// Pre-upgrade cursor dispatches cannot be reconstructed from an empty buffer.
			// Preserve the exact old cursor rather than asserting its worker is gone.
			if ( ! empty( $legacy ) ) {
				$op['legacy_cursor'] = $legacy;
			}
			foreach ( $items as $item ) {
				$scope['sources'][ self::source_key( $item ) ] = array( 'source_type' => $item['source_type'], 'source_id' => $item['source_id'], 'state' => 'pending_delete', 'operation' => $id );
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

		/** Toolbox owns visual evidence only. Public text comes exclusively from site changes. */
		public static function dispatch_toolbox_refresh( array $payload ) {
			if ( ! self::is_enabled() ) { return self::lifecycle_error( 'not_verified' ); }
			$allowed = array( 'contract_version', 'sync_mode', 'post_ids', 'media_items', 'write_posture', 'direct_wordpress_write' );
			if ( array_diff( array_keys( $payload['input'] ), $allowed ) ) { return self::lifecycle_error( 'payload_invalid' ); }
			$payload = self::suppress_payload( $payload, self::source_lifecycle_summary()['items'] );
			if ( is_wp_error( $payload ) ) { return $payload; }
			$input = $payload['input'];
			$items = $input['media_items'] ?? array();
			if ( ! is_array( $items ) || ! $items || count( $items ) > self::MANUAL_INDEX_POSTS ) { return self::lifecycle_error( 'payload_invalid' ); }
			$ids = array_column( $items, 'attachment_id' );
			if ( count( array_filter( $ids, 'is_int' ) ) !== count( $items ) || $ids !== ( $input['post_ids'] ?? null ) || min( $ids ) < 1 ) {
				return self::lifecycle_error( 'source_not_public' );
			}
			self::$post_document_memo = self::$guest_media = array();
			self::prime_documents( $ids );
			foreach ( $input['media_items'] as $offset => $media ) {
				$current = self::media_document( $media['attachment_id'] );
				if ( ! $current ) { return self::lifecycle_error( 'anonymous_read_failed' ); }
				// Preserve separately authorized visual evidence, never caller-supplied WP text.
				$evidence = array( 'visual_summary', 'visible_text', 'subject_tags', 'alt_text_basis', 'vision_contract_version', 'vision_source', 'vision_model_id', 'vision_run_id', 'confidence', 'uncertainty_flags' );
				$input['media_items'][ $offset ] = $current + array_intersect_key( $media, array_flip( $evidence ) );
			}
			$payload['input'] = $input;
			return self::dispatch_mutation( $payload );
		}

		/** Only the scoped writer may submit text; cleanup is private to persisted withdrawals. */
		public static function dispatch_mutation( array $payload, string $key = '' ) {
			$input = $payload['input'] ?? array();
			if ( ! self::is_enabled() || ! is_array( $input ) || 'refresh' !== ( $input['sync_mode'] ?? '' ) || empty( $input['media_items'] )
				|| 'site_knowledge_sync.v1' !== ( $input['contract_version'] ?? '' ) || 'change_bridge' !== ( $input['operation_source'] ?? 'change_bridge' )
				|| ! is_array( $input['media_items'] ) || array_diff( array_keys( $input ), array( 'media_items', 'post_ids', 'contract_version', 'sync_mode', 'write_posture', 'direct_wordpress_write', 'operation_source', 'max_posts', 'withdrawn_post_ids', 'withdrawn_comment_ids' ) )
				|| ! empty( $input['withdrawn_post_ids'] ) || ! empty( $input['withdrawn_comment_ids'] )
				|| ( isset( $input['post_ids'] ) && $input['post_ids'] !== array_column( $input['media_items'], 'attachment_id' ) ) ) {
				return self::lifecycle_error( 'payload_invalid' );
			}
			return self::dispatch_owned( $payload, $key, 'producer', '' );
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
				$type = $payload['input']['documents'][0]['post_type'] ?? '';
				if ( 'article' !== $purpose || ! self::article_dispatch_allowed( false, ! empty( $marker['withdraw'] ) ) || ! $marker || isset( $marker['capture'] ) || $key !== $marker['key']
					|| ( $marker['operation_source'] ?? null ) !== ( $payload['input']['operation_source'] ?? null )
					|| $marker['revision'] !== ( $payload['input']['source_revision'] ?? null )
					|| $marker['withdraw'] !== empty( $payload['input']['documents'] )
					|| ( ! $marker['withdraw'] && ( ! self::article_type_allowed( $type ) || isset( $scope['sources'][ $type . ':' . $id ] ) ) ) ) {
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
			if ( ! empty( $entry ) && ( $entry['source_fingerprint'] ?? $entry['fingerprint'] ) !== $fingerprint ) {
				return self::lifecycle_error( 'payload_changed' );
			}
			if ( empty( $entry ) && count( $scope['dispatches'] ) >= 500 ) {
				return self::lifecycle_error( 'durability_full' );
			}
			if ( ! empty( $entry['run_id'] ) ) {
				return array( 'data' => array( 'run_id' => $entry['run_id'], 'status' => 'accepted' ) );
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
			if ( $native ) {
				// Persist the expected result in the same CAS that precedes HTTP.
				$scope['dispatches'][ $key ]['truncated'] = ! empty( $payload['input']['documents'][0]['delivery_evidence']['truncated'] );
			}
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
			$article = 'article' === ( $entry['purpose'] ?? '' ) && self::ARTICLE_CHANGE === ( $entry['payload']['input']['contract_version'] ?? '' );
			$run_id = self::terminal_receipt_id( $key, $namespace, false, $article );
			if ( '' === $run_id ) { return self::lifecycle_error( 'dispatch_owned' ); }
			if ( ! self::finish_dispatch_owner( $owner, $entry['fingerprint'], 'accepted', $run_id ) ) {
				return self::lifecycle_error( 'receipt_not_saved' );
			}
			return true;
		}

		private static function lookup_run_id( string $key ): string {
			$client = new Npcink_Cloud_Runtime_Client();
			$response = $client->get_run_by_idempotency( $key, 'trace_site_knowledge_receipt_' . wp_generate_uuid4() );
			$run = is_array( $response ) ? ( $response['data'] ?? array() ) : array();
			return is_array( $run ) ? self::cloud_run_id( $run ) : '';
		}

		private static function terminal_receipt_id( string $key, string $namespace, bool $allow_unverified_exit = false, bool $article = false ): string {
			$run_id = self::lookup_run_id( $key );
			if ( '' === $run_id || is_wp_error( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( array( 'run_id' => $run_id, 'key' => $key ), $allow_unverified_exit, $article ) ) || self::lifecycle_scope() !== $namespace ) {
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
				if ( 'article' === ( $record['purpose'] ?? '' ) && ! isset( $record['truncated'] ) ) {
					$record['truncated'] = $record['payload']['input']['documents'][0]['delivery_evidence']['truncated'] ?? null;
				}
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
			$media = $input['media_items'] ?? array();
			if ( ! is_array( $media ) || ! $media || count( $media ) !== count( array_column( $media, 'attachment_id' ) ) || ( isset( $input['post_ids'] ) && $input['post_ids'] !== array_column( $media, 'attachment_id' ) ) ) {
				return self::lifecycle_error( 'payload_invalid' );
			}
			$input['media_items'] = array_values( array_filter( $media, static fn( $item ) => ! isset( $sources[ 'media:' . (int) ( $item['attachment_id'] ?? 0 ) ] ) ) );
			if ( ! $input['media_items'] ) { return self::lifecycle_error( 'pending_sources' ); }
			if ( isset( $input['post_ids'] ) ) { $input['post_ids'] = array_column( $input['media_items'], 'attachment_id' ); }
			$payload['input'] = $input;
			return $payload;
		}

		/** Only automatic media cleanup outlives delivery consent. Historical intents stay frozen. */
		private static function can_advance_source_operation( array $operation ): bool {
			return Npcink_Cloud_Addon_Settings::is_verified()
				&& 'pending' === $operation['status']
				&& 'withdraw_media' === $operation['action'];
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
				unset( $next['legacy_cursor'] );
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
				if ( 'completed' === $next['status'] ) {
					unset( $after['_lifecycle']['scopes'][ $namespace ]['sources'][ $key ] );
				}
				unset( $source );
			}
			if ( 'completed' === $next['status'] ) {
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
					: self::dispatch_owned( $payload, $key, $op['action'], $op['id'] );
				return is_wp_error( $result ) ? $result : self::lifecycle_error( 'awaiting_run' );
			}
			return Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( $entry );
		}

		private static function advance_source_operation( array $op, array $scope, bool $cleanup_only ) {
			if ( 'withdraw_media' !== $op['action'] || ! self::media_still_missing( $op['items'] ) ) {
				return self::lifecycle_error( 'media_source_read_changed' );
			}
			$payload = self::operation_payload( array( 'sync_mode' => 'delete', 'source_items' => $op['items'] ) );
			$d0 = self::operation_run( $op, $scope, 'd0', $payload, $cleanup_only );
			if ( is_wp_error( $d0 ) || ! $d0['succeeded'] ) {
				return is_wp_error( $d0 ) ? $d0 : self::lifecycle_error( 'delete_failed' );
			}
			$known = $op['old_terminal'] ?? array();
			$unverified = $op['unverified_writers'] ?? array();
			$progress = static function ( string $reason ) use ( &$known, &$unverified ): array {
				return array( 'old_terminal' => $known, 'unverified_writers' => $unverified, 'reason' => $reason );
			};
			$checked = 0;
			foreach ( $op['old'] as $key ) {
				if ( isset( $known[ $key ] ) || isset( $unverified[ $key ] ) ) { continue; }
				if ( $checked++ >= 4 ) { return $progress( 'checking_old_writers' ); }
				$entry = $scope['dispatches'][ $key ] ?? array();
				if ( 'not_sent' === ( $entry['send_state'] ?? '' ) ) {
					$known[ $key ] = array( 'not_sent' => true );
					continue;
				}
				if ( empty( $entry['run_id'] ) ) {
					return $progress( self::recover_old_producer( $key, $entry ) ? 'checking_old_writers' : 'old_writer_identity_unknown' );
				}
				$witness = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( $entry, true );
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
					if ( ! empty( $unverified ) ) {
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

		/** Anonymous REST visibility is additional evidence, never authority to delete.
		 * @phpstan-impure
		 */
		public static function visible_media_ids( array $ids, bool &$failed = false ): array {
			$visible = array();
			foreach ( self::guest_rows( 'media', $ids, $failed ) as $id => $row ) {
				if ( ! array_key_exists( 'post', $row ) || ( null !== $row['post'] && ( ! is_int( $row['post'] ) || $row['post'] < 0 ) )
					|| ! is_string( $row['status'] ?? null ) || '' === $row['status'] || ! is_string( $row['source_url'] ?? null )
					|| ! preg_match( '#^https?://#', $row['source_url'] ) ) { $failed = true; return array(); }
				$post = get_post( $id );
				$url = wp_get_attachment_url( $id );
				if ( $post && (int) $post->post_parent === ( $row['post'] ?? 0 )
					&& is_string( $url ) && preg_match( '#^https?://#', $url ) && $url === ( $row['source_url'] ?? null )
					&& in_array( $row['status'] ?? null, array( 'inherit', 'publish' ), true ) ) { $visible[] = $id; }
			}
			return $visible;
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

		private static function environment_scope(): string {
			// Preserve production receipts. A copied site cannot replay them in development.
			return ( 'development' === wp_get_environment_type() ? 'development:' : '' ) . self::lifecycle_scope();
		}

		private static function legacy_media_allowed(): bool {
			$binding = get_option( 'npcink_cloud_native_media_scope', array() );
			return 'production' !== wp_get_environment_type() && ( 'development' !== wp_get_environment_type() || isset( $binding['scope'], $binding['items'] ) )
				&& ! isset( $binding['development_capture_scope'] ) && ! isset( $binding['development_scope'] ) && ! isset( $binding['production_scope'] ) && ! isset( $binding['capture_scope'] );
		}

		private static function managed_images(): bool {
			return class_exists( 'Npcink_Cloud_Native_Media_Transport' ) && Npcink_Cloud_Native_Media_Transport::managed();
		}

		/** A receipt for these pixels, not permission to re-upload after withdrawal. */
		public static function public_pixel_digest( int $id ): ?string {
			$proof = self::article_scope()['public_pixels'][ wp_get_environment_type() ][ $id ] ?? null;
			return is_string( $proof ) ? $proof : null;
		}

		public static function record_public_pixels( int $id, ?string $digest ): bool {
			$scope = self::lifecycle_scope();
			$env = wp_get_environment_type();
			if ( ! self::managed_images() ) { return false; }
			if ( self::public_pixel_digest( $id ) === $digest ) { return true; }
			$before = self::delivery_state();
			$next = self::make_room_for_scope( $before, $scope );
			if ( null === $next ) { return false; }
			if ( null === $digest ) {
				unset( $next['_lifecycle']['scopes'][ $scope ]['public_pixels'][ $env ][ $id ] );
			} else {
				$next['_lifecycle']['scopes'][ $scope ] ??= array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $before['_lifecycle']['coverage_started_without_credentials'] ) );
				$next['_lifecycle']['scopes'][ $scope ]['public_pixels'][ $env ][ $id ] = $digest;
			}
			return $next === $before || self::compare_and_swap_delivery_state( $before, $next );
		}

		/** Recheck referenced attachments even when uploaded against a different parent. */
		private static function mark_embedded_images( $post ): void {
			if ( ! in_array( $post->post_type ?? '', self::DEFAULT_POST_TYPES, true ) || ! self::managed_images() ) { return; }
			require_once __DIR__ . '/class-cloud-media-inventory.php';
			$ids = Npcink_Cloud_Media_Inventory::embedded_ids( $post->post_content ?? '' );
			if ( null === $ids || count( $ids ) > self::MAX_BUFFER_ITEMS ) { self::record_dropped_changes( 1 ); return; }
			$ids[] = (int) get_post_thumbnail_id( $post->ID );
			$ids = array_filter( array_unique( $ids ), static fn( $id ) => $id > 0 && $id <= 2147483647 && 'attachment' === ( get_post( $id )->post_type ?? '' ) );
			if ( $ids && ! self::buffer_post_ids( $ids, false, 3, true ) ) { self::record_dropped_changes( 1 ); }
		}

		/** A visibility transition doesn't change the children's modified times. */
		private static function mark_child_images( int $parent ): void {
			if ( $parent < 1 || ! self::managed_images() || ! in_array( get_post( $parent )->post_type ?? '', self::DEFAULT_POST_TYPES, true ) ) { return; }
			self::scan_children( $parent, null );
		}

		/** Retain the next ID only after the entire bounded page has been buffered. */
		private static function scan_children( int $parent, ?array $expected ): bool {
			global $wpdb;
			$scope = self::lifecycle_scope();
			$after = $expected['after'] ?? 0;
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND ID > %d AND post_type = 'attachment' AND post_status = 'inherit' AND post_mime_type IN ('image/jpeg','image/png','image/webp') ORDER BY ID LIMIT %d",
				$parent, $after, self::RECONCILE_POSTS + 1
			) );
			$read = is_array( $ids ) && empty( $wpdb->last_error );
			$page = $read ? array_map( 'intval', array_slice( $ids, 0, self::RECONCILE_POSTS ) ) : array();
			$kept = $read && ( ! $page || self::buffer_post_ids( $page, false, 3, true ) );
			$done = $kept && count( $ids ) <= self::RECONCILE_POSTS;
			for ( $n = 0; $n < 3; ++$n ) {
				if ( ! self::managed_images() || $scope !== self::lifecycle_scope() ) { return false; }
				$before = self::delivery_state();
				$parents = $before['_lifecycle']['scopes'][ $scope ]['media_parents'] ?? array();
				if ( $expected && $expected !== ( $parents[ $parent ] ?? null ) ) { return false; }
				if ( $done && ! isset( $parents[ $parent ] ) ) { return true; }
				unset( $parents[ $parent ] );
				if ( ! $done ) {
					if ( count( $parents ) >= self::MAX_BUFFER_ITEMS ) { break; }
					$parents[ $parent ] = array( 'after' => $kept ? end( $page ) : $after, 'revision' => wp_generate_uuid4() );
				}
				$next = self::make_room_for_scope( $before, $scope );
				if ( null === $next ) { break; }
				$next['_lifecycle']['scopes'][ $scope ] ??= array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $before['_lifecycle']['coverage_started_without_credentials'] ) );
				if ( $parents ) { $next['_lifecycle']['scopes'][ $scope ]['media_parents'] = $parents; }
				else { unset( $next['_lifecycle']['scopes'][ $scope ]['media_parents'] ); }
				if ( self::compare_and_swap_delivery_state( $before, $next ) ) { return $kept; }
			}
			self::record_dropped_changes( 1 );
			return false;
		}

		/** Only successful WordPress attachment deletion supplies this event. */
		public static function handle_deleted_attachment( int $id, $post = null ): void {
			if ( is_object( $post ) && 'attachment' === ( $post->post_type ?? '' ) && self::is_enabled() ) {
				if ( self::managed_images() ) { self::buffer_post_ids( array( $id ) ); return; }
				if ( ! self::legacy_media_allowed() ) { return; }
				$result = self::queue_missing_media( array( $id ) );
				if ( is_wp_error( $result ) ) { self::record_media_reconciliation( $result->get_error_code() ); }
			}
		}

		/** Check one Cloud ID page per hourly callback, never a whole-site absence diff. */
		public static function reconcile_media_sources(): void {
			self::reconcile_media_page();
		}

		private static function reconcile_media_page(): bool {
			global $wpdb;
			if ( ! self::is_enabled() || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) { return false; }
			$before = self::delivery_state();
			$namespace = self::lifecycle_scope();
			if ( ! self::can_write_scope( $before, $namespace ) ) {
				self::record_media_reconciliation( 'durability_full' );
				return false;
			}
			$after = (int) ( $before['_lifecycle']['scopes'][ $namespace ]['media_reconcile_after'] ?? 0 );
			$page = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_media_source_page( $after );
			if ( is_wp_error( $page ) ) { self::record_media_reconciliation( $page->get_error_code() ); return false; }
			if ( self::lifecycle_scope() !== $namespace ) { return false; }
			if ( self::managed_images() ) {
				if ( ! isset( $page['managed_ids'] ) ) { return false; }
				if ( $after && ( $before['_lifecycle']['scopes'][ $namespace ]['media_generation'] ?? null ) !== $page['managed_generation'] ) {
					$restart = $before;
					$restart['_lifecycle']['scopes'][ $namespace ]['media_reconcile_after'] = 0;
					self::compare_and_swap_delivery_state( $before, $restart );
					return false;
				}
				require_once __DIR__ . '/class-cloud-media-inventory.php';
				$lost = array();
				$protected = self::source_lifecycle_summary()['items'];
				foreach ( $page['managed_ids'] as $id ) {
					if ( isset( $protected[ 'media:' . $id ] ) ) { continue; }
					$visible = Npcink_Cloud_Native_Media_Transport::managed_eligibility( $id );
					if ( null === $visible ) { return false; }
					if ( ! $visible ) { $lost[] = $id; }
				}
				if ( $lost && ! self::buffer_post_ids( $lost, false ) ) { return false; }
				$result = true;
			} else {
				if ( isset( $page['managed_ids'] ) || ! self::legacy_media_allowed() ) { return false; }
				$result = self::queue_missing_media( $page['source_ids'] );
			}
			if ( is_wp_error( $result ) ) { self::record_media_reconciliation( $result->get_error_code() ); return false; }
			$current = self::delivery_state();
			if ( self::lifecycle_scope() !== $namespace || $after !== (int) ( $current['_lifecycle']['scopes'][ $namespace ]['media_reconcile_after'] ?? 0 ) ) { return false; }
			$next = self::make_room_for_scope( $current, $namespace );
			if ( null === $next ) {
				self::record_media_reconciliation( 'durability_full' );
				return false;
			}
			$next['_lifecycle']['scopes'][ $namespace ] = array_merge( array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => empty( $current['_lifecycle']['coverage_started_without_credentials'] ) ), $current['_lifecycle']['scopes'][ $namespace ] ?? array(), array( 'media_reconcile_after' => $page['next_after_source_id'] ) );
			if ( ! empty( $page['managed_generation'] ) && $page['next_after_source_id'] ) {
				$next['_lifecycle']['scopes'][ $namespace ]['media_generation'] = $page['managed_generation'];
			} else { unset( $next['_lifecycle']['scopes'][ $namespace ]['media_generation'] ); }
			if ( $next !== $current && ! self::compare_and_swap_delivery_state( $current, $next ) ) { return false; }
			self::record_media_reconciliation( '' );
			return true;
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
				$result = self::enqueue_media_withdrawal( $items );
				if ( is_wp_error( $result ) ) { return $result; }
			}
			$buffer = self::get_buffer();
			self::save_buffer( array_values( array_diff( $buffer['post_ids'], $missing ) ), $buffer['attempts'], false, null, $buffer );
			return true;
		}

		public static function handle_attachment_change( int $id ): void {
			$item = array( 'source_type' => 'media', 'source_id' => $id );
			if ( self::is_enabled() && ( self::managed_images() || ( self::legacy_media_allowed() && self::eligible_source( $item ) ) ) ) {
				self::buffer_post_ids( array( $id ) );
			}
		}

		public static function handle_attachment_meta_change( $meta_id, $id, $key, $value = null ): void {
			if ( '_thumbnail_id' === $key && is_numeric( $value ) && (int) $value > 0 && self::managed_images()
				&& in_array( get_post( (int) $id )->post_type ?? '', self::DEFAULT_POST_TYPES, true ) ) {
				self::buffer_post_ids( array( (int) $value ), false, 3, true );
			}
			if ( in_array( $key, array( '_wp_attachment_image_alt', '_wp_attached_file' ), true ) || ( '_wp_attachment_metadata' === $key && self::managed_images() ) ) {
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
		 * Returns a bounded plain text value.
		 *
		 * @param string $value Raw text.
		 * @param int    $limit Byte limit.
		 * @return string
		 */
		private static function bounded_text( string $value, int $limit ): string {
			if ( function_exists( 'strip_shortcodes' ) ) {
				$value = strip_shortcodes( $value );
			}
			$value = wp_strip_all_tags( $value );
			$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$value = preg_replace( '~(?:https?://|www\.)\S+~iu', ' ', $value );
			$value = preg_replace( '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu', ' ', is_string( $value ) ? $value : '' );
			$value = preg_replace( '/(?:\+?\d[\s().-]*){7,}/u', ' ', is_string( $value ) ? $value : '' );
			$value = preg_replace( '/\s+/u', ' ', is_string( $value ) ? $value : '' );
			return self::byte_limit( trim( is_string( $value ) ? $value : '' ), $limit );
		}

		private static function byte_limit( string $value, int $limit ): string {
			if ( strlen( $value ) > $limit ) {
				$value = substr( $value, 0, $limit );
				while ( '' !== $value && 1 !== preg_match( '//u', $value ) ) {
					$value = substr( $value, 0, -1 );
				}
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
