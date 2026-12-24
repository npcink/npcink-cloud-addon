<?php
/**
 * Select the opt-in Workspace transport without changing site settings.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Npcink_Cloud_WordPress_AI_Workspace_Local_Config' ) ) {
	/**
	 * Keep local probe credentials isolated from the installed development connection.
	 */
	final class Npcink_Cloud_WordPress_AI_Workspace_Local_Config {
		/** Null denies access; an empty override uses the existing signed site client. */
		public static function transport(): ?array {
			if ( 'development' !== wp_get_environment_type() ) {
				return self::get();
			}
			if ( ! defined( 'NPCINK_WORKSPACE_READONLY_PILOT' ) || true !== NPCINK_WORKSPACE_READONLY_PILOT
				|| 'http://127.0.0.1:18010' !== Npcink_Cloud_Addon_Settings::get_effective_base_url()
				|| ! current_user_can( 'manage_options' )
				|| ! class_exists( \WordPress\AI\Experiments\AI_Workspace\AI_Workspace::class )
				|| ! is_callable( array( \WordPress\AI\Experiments\AI_Workspace\AI_Workspace::class, 'user_can_use' ) )
				|| ! \WordPress\AI\Experiments\AI_Workspace\AI_Workspace::user_can_use()
				|| ! Npcink_Cloud_WordPress_AI_Connector::is_model_available( Npcink_Cloud_WordPress_AI_Connector::MODEL_ID ) ) {
				return null;
			}
			return array();
		}

		/**
		 * Returns validated local credentials, or null when the opt-in is absent.
		 *
		 * @return array<string,string>|null
		 */
		public static function get(): ?array {
			if ( ! defined( 'NPCINK_CLOUD_ADDON_WORKSPACE_LOCAL_ENABLED' ) || true !== NPCINK_CLOUD_ADDON_WORKSPACE_LOCAL_ENABLED ) {
				return null;
			}
			if ( ! function_exists( 'wp_get_environment_type' ) || 'local' !== wp_get_environment_type() ) {
				return null;
			}

			$config = apply_filters( 'npcink_cloud_addon_workspace_local_config', null );
			if ( ! is_array( $config ) ) {
				return null;
			}

			$base_url = untrailingslashit( trim( (string) ( $config['base_url'] ?? '' ) ) );
			$parts    = wp_parse_url( $base_url );
			if ( ! is_array( $parts ) ) {
				return null;
			}
			$port = absint( $parts['port'] ?? 0 );
			if (
				'http' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
				|| '127.0.0.1' !== (string) ( $parts['host'] ?? '' )
				|| $port < 1 || $port > 65535
				|| count( $parts ) !== 3
				|| '' !== (string) ( $parts['path'] ?? '' )
				|| isset( $parts['query'], $parts['fragment'], $parts['user'], $parts['pass'] )
			) {
				return null;
			}

			$site_id = sanitize_text_field( (string) ( $config['site_id'] ?? '' ) );
			$key_id  = sanitize_text_field( (string) ( $config['key_id'] ?? '' ) );
			$secret  = (string) ( $config['secret'] ?? '' );
			if ( '' === $site_id || '' === $key_id || '' === $secret ) {
				return null;
			}

			return array(
				'base_url' => $base_url,
				'site_id'  => $site_id,
				'key_id'   => $key_id,
				'secret'   => $secret,
				'timeout'  => '30',
			);
		}
	}
}
