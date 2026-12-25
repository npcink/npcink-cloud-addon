<?php
/**
 * Addon-owned local lifecycle cleanup.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Npcink_Cloud_Addon_Cleanup' ) ) {
	/**
	 * Removes only local state owned by the Cloud Addon connector.
	 */
	final class Npcink_Cloud_Addon_Cleanup {
		/**
		 * Removes retired media continuation state only when no plan is active.
		 */
		public static function delete_inactive_legacy_media_continuation(): void {
			$cleanup_marker = 'npcink_cloud_addon_media_continuation_cleanup_0_2_0';
			$marker_complete = (bool) get_option( $cleanup_marker, false );
			if ( $marker_complete && function_exists( 'wp_load_alloptions' )
				&& ! array_key_exists( $cleanup_marker, wp_load_alloptions() ) ) {
				// Markers written by earlier releases were stored non-autoloaded;
				// re-add once so the completed marker rides the alloptions fetch.
				delete_option( $cleanup_marker );
				$marker_complete = false;
			}
			if ( $marker_complete ) {
				return;
			}

			$legacy_plan = get_option( 'npcink_cloud_addon_media_recognition_plan', array() );
			$legacy_state = is_array( $legacy_plan ) ? sanitize_key( (string) ( $legacy_plan['state'] ?? '' ) ) : '';
			$legacy_active = is_array( $legacy_plan ) && ! empty( $legacy_plan['active'] );
			if ( $legacy_active || in_array( $legacy_state, array( 'active', 'processing', 'retrying', 'queued' ), true ) ) {
				return;
			}

			delete_option( 'npcink_cloud_addon_media_recognition_plan' );
			delete_option( 'npcink_cloud_addon_media_recognition_plan_lock' );
			delete_transient( 'npcink_cloud_addon_media_index_status' );
			wp_clear_scheduled_hook( 'npcink_cloud_addon_continue_media_recognition' );
			// The marker is final after the first completed run, so it rides
			// the autoloaded options fetch instead of costing a per-request
			// SELECT on every bootstrap.
			update_option( $cleanup_marker, 'complete', true );
		}

		/**
		 * Deletes settings, credential-scoped caches, buffers, and cron hooks.
		 *
		 * Settings must be read before this method so dynamic keys remain known.
		 * Disconnect retains the delivery envelope for receipt recovery.
		 *
		 * @param array<string,mixed> $settings Decrypted settings snapshot.
		 * @param bool                $purge_delivery_state Whether to delete the envelope on uninstall.
		 * @return void
		 */
		public static function delete_all( array $settings, bool $purge_delivery_state = false ): void {
			// The settings deletion also fences in-flight credential commits.
			delete_option( Npcink_Cloud_Addon_Settings::option_name() );
			delete_transient( 'npcink_cloud_addon_first_connection' );
			if ( $purge_delivery_state ) {
				delete_option( 'npcink_cloud_addon_monitoring_prompt_answered' );
			}

			$credential_seed = implode(
				'|',
				array(
					(string) ( $settings['base_url'] ?? '' ),
					(string) ( $settings['site_id'] ?? '' ),
					(string) ( $settings['key_id'] ?? '' ),
				)
			);
			// Entitlement keys must stay in lockstep with the entitlement
			// summary cache key derivation, schema marker included;
			// behavior-cleanup.php fails when they drift. Legacy keys
			// predate the marker and are removed best-effort until they expire.
			$entitlement_key = 'npcink_cloud_entitlement_' . md5( 'portal-links-v2|' . $credential_seed );
			$legacy_entitlement_key = 'npcink_cloud_entitlement_' . md5( $credential_seed );
			$site_knowledge_status_key = 'npcink_cloud_site_knowledge_status_' . md5( $credential_seed );

			delete_transient( $entitlement_key );
			delete_transient( $entitlement_key . '_refresh_failure' );
			delete_option( $entitlement_key . '_refresh_lock' );
			delete_transient( $legacy_entitlement_key );
			delete_transient( $legacy_entitlement_key . '_refresh_failure' );
			delete_option( $legacy_entitlement_key . '_refresh_lock' );
			delete_transient( $site_knowledge_status_key );
			delete_transient( $site_knowledge_status_key . '_media_evidence_ids' );
			delete_option( $site_knowledge_status_key . '_lock' );

			foreach (
				array(
					'npcink_cloud_addon_auth_generation', // Legacy separate generation option.
					'npcink_cloud_addon_last_ai_error',
					'npcink_cloud_addon_wp_ai_connector_connected',
					'npcink_cloud_addon_observability_buffer',
					'npcink_cloud_addon_observability_status',
					'npcink_cloud_addon_observability_summary',
					'npcink_cloud_addon_agent_feedback_summary',
					'npcink_cloud_addon_editor_feedback_buffer',
					'npcink_cloud_addon_customer_journey_buffer',
					'npcink_cloud_addon_customer_journey_status',
					'npcink_cloud_addon_editor_assist_pending',
					'npcink_cloud_native_article_scope',
					'npcink_cloud_native_article_capture',
					'npcink_cloud_native_media_scope',
					'npcink_cloud_addon_site_knowledge_change_buffer',
					'npcink_cloud_addon_site_knowledge_change_status',
					'npcink_cloud_addon_site_knowledge_maintenance_cursor',
					'npcink_cloud_addon_site_knowledge_reconciliation_cursor',
					'npcink_cloud_addon_media_recognition_plan',
					'npcink_cloud_addon_media_recognition_plan_lock',
					'npcink_cloud_addon_media_continuation_cleanup_0_2_0',
					'npcink_cloud_addon_runtime_callback_registration',
				) as $owned_option
			) {
				if ( ! $purge_delivery_state && 'npcink_cloud_addon_site_knowledge_maintenance_cursor' === $owned_option ) {
					$delivery_state = get_option( $owned_option, array() );
					if ( is_array( $delivery_state ) && ! empty( $delivery_state['_lifecycle'] ) ) {
						continue;
					}
				}
				delete_option( $owned_option );
			}

			// The caller read settings before this wipe; drop the decrypted
			// per-request snapshot so later reads see the removed state.
			Npcink_Cloud_Addon_Settings::invalidate_settings_cache();

			foreach (
				array(
					'npcink_cloud_addon_flush_observability',
					'npcink_cloud_addon_flush_site_knowledge_changes',
					'npcink_cloud_addon_reconcile_site_knowledge_changes',
					'npcink_cloud_addon_continue_media_recognition',
				) as $cron_hook
			) {
				wp_clear_scheduled_hook( $cron_hook );
			}

			wp_clear_scheduled_hook( 'npcink_cloud_addon_flush_site_knowledge_changes', array( 'native_article_change.v1' ) );

			if ( function_exists( 'delete_metadata' ) ) {
				delete_metadata( 'user', 0, 'npcink_cloud_addon_activation_notice_dismissed', '', true );
			}
		}
	}
}
