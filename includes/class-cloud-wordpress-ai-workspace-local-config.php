<?php
/**
 * Explicit local-only configuration for the WordPress AI Workspace probe.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Npcink_Cloud_WordPress_AI_Workspace_Local_Config' ) ) {
	/**
	 * Reads a trusted, development-only transport override without touching the
	 * installed Addon connection or global Cloud settings.
	 */
	final class Npcink_Cloud_WordPress_AI_Workspace_Local_Config {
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
