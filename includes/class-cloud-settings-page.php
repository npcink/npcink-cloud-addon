<?php
/**
 * Cloud addon settings page.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Npcink_Cloud_Settings_Page' ) ) {
	/**
	 * Renders Npcink > Cloud Addon and handles save-and-verify.
	 */
	final class Npcink_Cloud_Settings_Page {
		private const PARENT_MENU_SLUG = 'npcink-ai';
		public const PAGE_SLUG = 'npcink-cloud-addon';
		public const MENU_CAPABILITY = 'manage_options';
		private const DATETIME_DISPLAY_FORMAT = 'Y-m-d H:i:s';

		/**
		 * Registers admin hooks.
		 *
		 * @return void
		 */
		public static function register(): void {
			add_filter( 'heartbeat_received', array( __CLASS__, 'delivery_heartbeat' ), 10, 3 );
			add_action( 'admin_menu', array( __CLASS__, 'add_menu_page' ), 50 );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_SAVE, array( Npcink_Cloud_Settings_Actions::class, 'handle_save' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_COMPLETE_AUTH, array( Npcink_Cloud_Settings_Actions::class, 'handle_complete_auth' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_START_AUTH, array( Npcink_Cloud_Settings_Actions::class, 'handle_start_auth' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_START_CUSTOM_AUTH, array( Npcink_Cloud_Settings_Actions::class, 'handle_start_custom_auth' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_DISCONNECT, array( Npcink_Cloud_Settings_Actions::class, 'handle_disconnect' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_CHANGE_ACCOUNT, array( Npcink_Cloud_Settings_Actions::class, 'handle_change_account' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_UPDATE_LOCAL_PERMISSION, array( Npcink_Cloud_Settings_Actions::class, 'handle_update_local_permission' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_DISMISS_MONITORING_PROMPT, array( Npcink_Cloud_Settings_Actions::class, 'handle_dismiss_monitoring_prompt' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE, array( Npcink_Cloud_Settings_Actions::class, 'handle_refresh_site_knowledge' ) );
			add_action( 'wp_ajax_' . Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE_STATUS, array( Npcink_Cloud_Settings_Actions::class, 'handle_refresh_site_knowledge_status' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_MANAGE_SITE_KNOWLEDGE_INDEX, array( Npcink_Cloud_Settings_Actions::class, 'handle_manage_site_knowledge_index' ) );
			add_action( 'admin_post_' . Npcink_Cloud_Settings_Actions::ACTION_RUN_MANUAL_READINESS_TEST, array( Npcink_Cloud_Settings_Actions::class, 'handle_run_manual_readiness_test' ) );
			add_action( 'wp_ajax_' . Npcink_Cloud_Settings_Actions::ACTION_REFRESH_ENTITLEMENT, array( Npcink_Cloud_Settings_Actions::class, 'handle_refresh_entitlement' ) );
		}

		/** Piggyback on authenticated Core Heartbeat; never load the full cursor or call Cloud. */
		public static function delivery_heartbeat( array $response, array $data, string $screen ): array {
			if ( empty( $data['npcink_delivery'] ) || ! str_ends_with( $screen, '_page_' . self::PAGE_SLUG )
				|| ! current_user_can( self::MENU_CAPABILITY ) ) {
				return $response;
			}
			$status = (array) get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array() );
			$response['npcink_delivery'] = Npcink_Cloud_Site_Knowledge_Change_Bridge::is_enabled() ? Npcink_Cloud_Site_Knowledge_Admin_Projection::delivery_progress( $status ) : array();
			return $response;
		}

		/**
		 * Directory name under wp-content/plugins (the Local symlink name).
		 *
		 * Never derive this from realpath() / __FILE__: git worktree folders
		 * (e.g. .worktrees/addon-recommendation-v2) are not under WP_PLUGIN_DIR,
		 * and plugins_url( $path, $file ) will then emit
		 * /wp-content/plugins/Users/.../ (broken asset URL, 404).
		 *
		 * @return string
		 */
		private static function plugins_dir_slug(): string {
			return 'npcink-cloud-addon';
		}

		/**
		 * Absolute admin-asset URL under /wp-content/plugins/{slug}/...
		 *
		 * Uses the single-argument plugins_url() form so the URL never depends
		 * on NPCINK_CLOUD_ADDON_FILE realpath mapping.
		 *
		 * @param string $relative_under_plugin Path relative to the plugin root, e.g. 'assets' + '/admin.css'.
		 * @return string
		 */
		private static function asset_url( string $relative_under_plugin ): string {
			return plugins_url( self::plugins_dir_slug() . '/' . ltrim( $relative_under_plugin, '/' ) );
		}

		/**
		 * Enqueues admin assets for the Cloud Addon pages.
		 *
		 * @param string $hook_suffix Admin hook suffix.
		 * @return void
		 */
		public static function enqueue_admin_assets( string $hook_suffix ): void {
			$page = self::request_query_arg( 'page' );
			// Only this addon's screen — not every Npcink AI submenu (avoids dual admin.css with Core).
			$is_cloud_page = self::PAGE_SLUG === $page || false !== strpos( $hook_suffix, self::PAGE_SLUG );
			if ( ! $is_cloud_page ) {
				return;
			}

			$style_path = NPCINK_CLOUD_ADDON_DIR . '/assets/admin.css';
			if ( is_readable( $style_path ) ) {
				wp_enqueue_style( 'dashicons' );
				wp_enqueue_style(
					'npcink-cloud-addon-admin',
					self::asset_url( 'assets/admin.css' ),
					array( 'dashicons' ),
					NPCINK_CLOUD_ADDON_VERSION . '.' . (string) filemtime( $style_path )
				);
			}

			if ( false === strpos( $hook_suffix, self::PAGE_SLUG ) && self::PAGE_SLUG !== $page ) {
				return;
			}

			if ( in_array( self::request_query_arg( 'view' ), array( 'knowledge_search', 'knowledge_excluded' ), true ) ) {
				wp_enqueue_script( 'npcink-cloud-addon-admin-source-selection', self::asset_url( 'assets/admin-source-selection.js' ), array(), NPCINK_CLOUD_ADDON_VERSION . '.' . (string) filemtime( NPCINK_CLOUD_ADDON_DIR . '/assets/admin-source-selection.js' ), true );
			}

			wp_enqueue_script(
				'npcink-cloud-addon-admin-status-fragments',
				self::asset_url( 'assets/admin-status-fragments.js' ),
				array(),
				NPCINK_CLOUD_ADDON_VERSION . '.' . (string) filemtime( NPCINK_CLOUD_ADDON_DIR . '/assets/admin-status-fragments.js' ),
				true
			);

			wp_enqueue_script(
				'npcink-cloud-addon-admin-entitlement',
				self::asset_url( 'assets/admin-entitlement.js' ),
				array( 'npcink-cloud-addon-admin-status-fragments' ),
				NPCINK_CLOUD_ADDON_VERSION . '.' . (string) filemtime( NPCINK_CLOUD_ADDON_DIR . '/assets/admin-entitlement.js' ),
				true
			);
			wp_localize_script(
				'npcink-cloud-addon-admin-entitlement',
				'npcinkCloudEntitlement',
				array(
					'action' => Npcink_Cloud_Settings_Actions::ACTION_REFRESH_ENTITLEMENT,
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce' => wp_create_nonce( Npcink_Cloud_Settings_Actions::ACTION_REFRESH_ENTITLEMENT ),
					'failedLabel' => __( 'Plan and entitlement are temporarily unavailable.', 'npcink-cloud-addon' ),
					'updateFailedLabel' => __( 'Update failed', 'npcink-cloud-addon' ),
					'usageFailedLabel' => __( 'Usage could not be refreshed. Showing the last available figures.', 'npcink-cloud-addon' ),
				)
			);

			wp_enqueue_script(
				'npcink-cloud-addon-admin-site-knowledge',
				self::asset_url( 'assets/admin-site-knowledge.js' ),
				array( 'npcink-cloud-addon-admin-status-fragments' ),
				NPCINK_CLOUD_ADDON_VERSION . '.' . (string) filemtime( NPCINK_CLOUD_ADDON_DIR . '/assets/admin-site-knowledge.js' ),
				true
			);
			wp_localize_script(
				'npcink-cloud-addon-admin-site-knowledge',
				'npcinkCloudSiteKnowledge',
				array(
					'action' => Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE_STATUS,
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce' => wp_create_nonce( Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE_STATUS ),
					'failedLabel' => __( 'Site Knowledge usage is temporarily unavailable.', 'npcink-cloud-addon' ),
					'usageFailedLabel' => __( 'Usage could not be refreshed. Showing the last available figures.', 'npcink-cloud-addon' ),
				)
			);

			wp_enqueue_script(
				'npcink-cloud-addon-admin-permissions',
				self::asset_url( 'assets/admin-permissions.js' ),
				array(),
				NPCINK_CLOUD_ADDON_VERSION . '.' . (string) filemtime( NPCINK_CLOUD_ADDON_DIR . '/assets/admin-permissions.js' ),
				true
			);
			wp_localize_script(
				'npcink-cloud-addon-admin-permissions',
				'npcinkCloudPermissions',
				array(
					'savingLabel' => __( 'Saving…', 'npcink-cloud-addon' ),
				)
			);

			$gen_js = NPCINK_CLOUD_ADDON_DIR . '/assets/admin-generation-tests.js';
			if ( is_readable( $gen_js ) ) {
				if ( function_exists( 'wp_enqueue_media' ) ) {
					wp_enqueue_media();
				}
				wp_enqueue_script(
					'npcink-cloud-addon-admin-generation-tests',
					self::asset_url( 'assets/admin-generation-tests.js' ),
					array( 'jquery' ),
					NPCINK_CLOUD_ADDON_VERSION . '.' . (string) filemtime( $gen_js ),
					true
				);
				wp_localize_script(
					'npcink-cloud-addon-admin-generation-tests',
					'npcinkCloudGenerationTests',
					array(
						'ajaxUrl' => admin_url( 'admin-ajax.php' ),
						'nonce' => wp_create_nonce( 'ai_ability_explorer_invoke' ),
						'explorerUrl' => admin_url( 'tools.php?page=ai-abilities-explorer' ),
						'strings' => array(
							'generate' => __( 'Generate', 'npcink-cloud-addon' ),
							'generating' => __( 'Generating…', 'npcink-cloud-addon' ),
							'generated' => __( 'Generated', 'npcink-cloud-addon' ),
							'success' => __( 'Generated', 'npcink-cloud-addon' ),
							'viewRaw' => __( 'View raw response', 'npcink-cloud-addon' ),
							'noReadable' => __( 'Generated, but no plain text result was returned.', 'npcink-cloud-addon' ),
							'error' => __( 'Generation failed. Try again, or open Ability Explorer for details.', 'npcink-cloud-addon' ),
							'errorNetwork' => __( 'Could not reach the site. Check your connection and try again.', 'npcink-cloud-addon' ),
							'errorPermission' => __( 'You need administrator access to run this test.', 'npcink-cloud-addon' ),
							'errorMissingAbility' => __( 'This generation ability is not available. Open Ability Explorer or check the WordPress AI plugin.', 'npcink-cloud-addon' ),
							'errorValidation' => __( 'Check the form fields and try again.', 'npcink-cloud-addon' ),
							'errorSession' => __( 'This page expired. Refresh and try again.', 'npcink-cloud-addon' ),
							'testText' => __( 'Test text', 'npcink-cloud-addon' ),
							'testImage' => __( 'Test image', 'npcink-cloud-addon' ),
							'testVision' => __( 'Test vision', 'npcink-cloud-addon' ),
							'content' => __( 'Content', 'npcink-cloud-addon' ),
							'prompt' => __( 'Prompt', 'npcink-cloud-addon' ),
							'imageUrl' => __( 'Image URL', 'npcink-cloud-addon' ),
							'context' => __( 'Context', 'npcink-cloud-addon' ),
							'imageUrlHelp' => __( 'Public image URL or data URI.', 'npcink-cloud-addon' ),
							'chipAltConciseLabel' => __( 'Concise', 'npcink-cloud-addon' ),
							'chipAltConciseValue' => __( 'Keep the alt text concise and specific.', 'npcink-cloud-addon' ),
							'chipAltSubjectLabel' => __( 'Main subject', 'npcink-cloud-addon' ),
							'chipAltSubjectValue' => __( 'Focus on the main subject and skip minor background details.', 'npcink-cloud-addon' ),
							'chipAltScreenReaderLabel' => __( 'Screen reader', 'npcink-cloud-addon' ),
							'chipAltScreenReaderValue' => __( 'Write the alt text for screen reader users.', 'npcink-cloud-addon' ),
							'chipAltNoDecorLabel' => __( 'Not decorative', 'npcink-cloud-addon' ),
							'chipAltNoDecorValue' => __( 'Treat this as informative, not decorative.', 'npcink-cloud-addon' ),
							'chipImageSimpleLabel' => __( 'Simple scene', 'npcink-cloud-addon' ),
							'chipImageSimpleValue' => __( 'A simple, clean illustration with a plain background.', 'npcink-cloud-addon' ),
							'chipImagePhotoLabel' => __( 'Photo style', 'npcink-cloud-addon' ),
							'chipImagePhotoValue' => __( 'A realistic photograph with natural lighting.', 'npcink-cloud-addon' ),
							'chipImageNoTextLabel' => __( 'No text', 'npcink-cloud-addon' ),
							'chipImageNoTextValue' => __( 'Do not include any text or logos in the image.', 'npcink-cloud-addon' ),
							'defaultContent' => __( 'WordPress AI can draft a short title from this sample paragraph about cloud-connected generation.', 'npcink-cloud-addon' ),
							'defaultPrompt' => __( 'A simple watercolor illustration of a notebook and a fountain pen on a wooden desk.', 'npcink-cloud-addon' ),
							'selectMedia' => __( 'Select from media library', 'npcink-cloud-addon' ),
							'mediaFrameTitle' => __( 'Select an image', 'npcink-cloud-addon' ),
							'mediaFrameButton' => __( 'Use this image', 'npcink-cloud-addon' ),
							'mediaUnavailable' => __( 'Media library is unavailable on this screen.', 'npcink-cloud-addon' ),
						),
					)
				);
			}
		}

		/**
		 * Adds the settings page.
		 *
		 * @return void
		 */
		public static function add_menu_page(): void {
			if ( self::has_parent_menu() ) {
				add_submenu_page(
					self::PARENT_MENU_SLUG,
					__( 'Npcink Cloud Addon', 'npcink-cloud-addon' ),
					__( 'Cloud Addon', 'npcink-cloud-addon' ),
					self::MENU_CAPABILITY,
					self::PAGE_SLUG,
					array( __CLASS__, 'render' ),
					50
				);
				return;
			}

			add_options_page(
				__( 'Npcink Cloud Addon', 'npcink-cloud-addon' ),
				__( 'Npcink Cloud Addon', 'npcink-cloud-addon' ),
				self::MENU_CAPABILITY,
				self::PAGE_SLUG,
				array( __CLASS__, 'render' )
			);
		}

		/**
		 * Returns whether another Npcink plugin already created the parent menu.
		 *
		 * @return bool
		 */
		private static function has_parent_menu(): bool {
			global $menu;

			foreach ( (array) $menu as $item ) {
				if ( isset( $item[2] ) && self::PARENT_MENU_SLUG === $item[2] ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Renders the settings page.
		 *
		 * @return void
		 */
		public static function render(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$settings = Npcink_Cloud_Addon_Settings::get_settings();
			$state = Npcink_Cloud_Addon_Settings::get_credential_state();
			$entitlement = Npcink_Cloud_Entitlement_Summary::get_cached_summary();
			$monitoring = Npcink_Cloud_Observability_Collector::get_status();
			$site_knowledge = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
			$is_verified = ! empty( $state['verified'] );
			$active_tab = self::get_active_tab( $is_verified, $state );
			$is_source_selection = $is_verified && 'permissions' === $active_tab && in_array( self::request_query_arg( 'view' ), array( 'knowledge_search', 'knowledge_excluded' ), true );
			?>
			<div class="wrap npcink-cloud-addon">
				<h1><?php esc_html_e( 'Npcink Cloud Addon', 'npcink-cloud-addon' ); ?></h1>
				<p class="description npcink-cloud-subtitle"><?php echo esc_html( $is_verified ? __( 'View AI service status, usage, and Site Knowledge settings.', 'npcink-cloud-addon' ) : __( 'Connect this site to Npcink Cloud to use AI features.', 'npcink-cloud-addon' ) ); ?></p>
				<?php self::render_admin_notice(); ?>

				<?php if ( $is_verified ) : // Before verification the status card is the whole page; no single-tab bar. ?>
					<?php self::render_tab_navigation( $active_tab, $is_verified, $state ); ?>
				<?php elseif ( 'connection' === $active_tab ) : ?>
					<p class="npcink-cloud-back-link"><a href="<?php echo esc_url( self::tab_url( 'connect' ) ); ?>">&larr; <?php esc_html_e( 'Back', 'npcink-cloud-addon' ); ?></a></p>
				<?php endif; ?>

				<?php if ( 'connect' === $active_tab ) : ?>
					<section class="npcink-cloud-section npcink-cloud-tab-panel">
						<h2 class="screen-reader-text"><?php esc_html_e( 'Connect this site', 'npcink-cloud-addon' ); ?></h2>
						<?php self::render_cloud_authorization_panel( $settings, $state ); ?>
					</section>
				<?php elseif ( 'permissions' === $active_tab ) : ?>
					<?php if ( $is_source_selection ) { self::render_source_delivery_utility(); } else { self::render_overview_page( $settings, $state, $entitlement, $monitoring, $site_knowledge, $is_verified ); } ?>
				<?php elseif ( 'checks' === $active_tab ) : ?>
					<section class="npcink-cloud-section npcink-cloud-tab-panel npcink-cloud-utility-panel">
						<h2 class="screen-reader-text"><?php esc_html_e( 'Checks', 'npcink-cloud-addon' ); ?></h2>
						<?php self::render_diagnostic_checks( $settings, $state, $entitlement, $is_verified ); ?>
					</section>
				<?php elseif ( 'connection' === $active_tab ) : ?>
					<section class="npcink-cloud-section npcink-cloud-tab-panel npcink-cloud-utility-panel">
						<h2 class="screen-reader-text"><?php esc_html_e( 'Connection', 'npcink-cloud-addon' ); ?></h2>
						<?php self::render_connection_page( $settings, $state, $is_verified, $entitlement, $site_knowledge ); ?>
					</section>
				<?php endif; ?>
			</div>
			<?php
		}

		/**
		 * Returns escaped status markup for authenticated admin refreshes without Cloud requests.
		 * @return array<string,mixed>
		 */
		public static function get_admin_status_fragments( bool $include_knowledge = false ): array {
			$settings = Npcink_Cloud_Addon_Settings::get_settings();
			$state = Npcink_Cloud_Addon_Settings::get_credential_state();
			$health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
			$entitlement = Npcink_Cloud_Entitlement_Summary::get_cached_summary();
			ob_start();
			self::render_connection_summary( $settings, $state, $entitlement, $health );
			$fragments = array( 'connection' => (string) ob_get_clean() );
			$fragments['service'] = self::get_current_service_health( ! empty( $state['verified'] ), $entitlement, $health );
			if ( ! $include_knowledge ) {
				ob_start();
				self::render_credit_attention( $entitlement );
				$fragments['credit_attention'] = (string) ob_get_clean();
				ob_start();
				self::render_capability_attention();
				$fragments['capability_attention'] = (string) ob_get_clean();
				foreach ( array( 'account_usage' => false, 'account_cycle' => true ) as $key => $more_only ) {
					ob_start();
					self::render_status_account_usage( $entitlement, $more_only );
					$fragments[ $key ] = (string) ob_get_clean();
				}
				$fragments['image_capacity'] = esc_html( self::format_image_capacity( $entitlement ) );
			}
			if ( $include_knowledge ) {
				ob_start();
				self::render_site_knowledge_summary( $health, $settings, ! empty( $state['verified'] ) );
				$fragments['knowledge'] = (string) ob_get_clean();
			}
			return $fragments;
		}

		/**
		 * Reads one sanitized admin query argument.
		 *
		 * Uses the request query bag rather than filter_input() so CLI/behavior
		 * tests that mutate the query array stay consistent with browser deep links.
		 *
		 * @param string $key Query key.
		 * @return string
		 */
		private static function request_query_arg( string $key ): string {
			$query = isset( $GLOBALS['_GET'] ) && is_array( $GLOBALS['_GET'] ) ? $GLOBALS['_GET'] : array();
			if ( ! isset( $query[ $key ] ) || ! is_scalar( $query[ $key ] ) ) {
				return '';
			}

			return sanitize_key( wp_unslash( (string) $query[ $key ] ) );
		}

		/**
		 * Returns the active settings tab.
		 *
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @param array<string,mixed> $state Credential state.
		 * @return string
		 */
		private static function get_active_tab( bool $is_verified, array $state ): string {
			$tabs = self::get_tab_labels( $is_verified, $state );
			$default = $is_verified ? 'permissions' : 'connect';
			$requested = self::request_query_arg( 'tab' );
			$requested = self::normalize_legacy_tab_request( $requested, $is_verified );

			return isset( $tabs[ $requested ] ) ? $requested : $default;
		}

		/**
		 * Maps retired tab / advanced&view= / site_knowledge deep links onto the current top-level tabs.
		 *
		 * @param string $requested Raw tab slug.
		 * @param bool   $is_verified Whether the connector has verified credentials.
		 * @return string
		 */
		private static function normalize_legacy_tab_request( string $requested, bool $is_verified ): string {
			if ( '' === $requested ) {
				return '';
			}
			if ( in_array( $requested, array( 'details', 'status', 'site_knowledge' ), true ) ) {
				return 'permissions';
			}
			if ( in_array( $requested, array( 'runtime_runs', 'diagnostics' ), true ) ) {
				return 'checks';
			}
			if ( 'advanced' !== $requested ) {
				return $requested;
			}
			if ( ! $is_verified ) {
				return 'connection';
			}
			$view = self::diagnostics_view_from_request();
			if ( 'checks' === $view ) {
				return 'checks';
			}
			if ( 'connection' === $view ) {
				return 'connection';
			}

			// Legacy advanced&view=service (and bare advanced) → Overview (entitlement).
			return 'permissions';
		}

		/**
		 * Returns available tab labels.
		 *
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @param array<string,mixed> $state Credential state.
		 * @return array<string,string>
		 */
		private static function get_tab_labels( bool $is_verified, array $state = array() ): array {
			if ( $is_verified ) {
				return array(
					'permissions' => __( 'Overview', 'npcink-cloud-addon' ),
					'checks'      => __( 'Checks', 'npcink-cloud-addon' ),
					'connection'  => __( 'Connection', 'npcink-cloud-addon' ),
				);
			}

			$tabs = array(
				'connect' => __( 'Connect', 'npcink-cloud-addon' ),
			);
			if ( self::should_show_unverified_advanced_tab( $state ) ) {
				// "Connect" and "Connection" both read 连接 in Chinese; label the
				// unverified troubleshooting tab distinctly so only one 连接 shows.
				$tabs['connection'] = __( 'Advanced settings', 'npcink-cloud-addon' );
			}

			return $tabs;
		}

		/**
		 * Determines whether unverified local troubleshooting should be visible.
		 *
		 * @param array<string,mixed> $state Credential state.
		 * @return bool
		 */
		private static function should_show_unverified_advanced_tab( array $state ): bool {
			return ! empty( $state['configured'] )
				|| '' !== (string) ( $state['last_verification_error'] ?? '' )
				|| in_array( (string) ( $state['code'] ?? '' ), array( 'activation_required', 'configured_unverified', 'verification_failed' ), true );
		}

		/**
		 * Renders settings tab navigation.
		 *
		 * @param string $active_tab Active tab slug.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @param array<string,mixed> $state Credential state.
		 * @return void
		 */
		private static function render_tab_navigation( string $active_tab, bool $is_verified, array $state ): void {
			$tabs = self::get_tab_labels( $is_verified, $state );
			?>
			<nav class="npcink-ai-tabs npcink-cloud-tabs" aria-label="<?php esc_attr_e( 'Cloud addon sections', 'npcink-cloud-addon' ); ?>">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<?php
					$url = add_query_arg(
						array(
							'tab'  => $slug,
						),
						Npcink_Cloud_Settings_Actions::page_url()
					);
					$is_active = $active_tab === $slug;
					?>
					<a
						class="npcink-ai-tab<?php echo $is_active ? ' npcink-ai-tab-active' : ''; ?>"
						href="<?php echo esc_url( $url ); ?>"
						<?php echo $is_active ? 'aria-current="page"' : ''; ?>
					>
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<?php
		}

		/**
		 * Builds an admin URL for a settings tab.
		 *
		 * @param string $tab Tab slug.
		 * @return string
		 */
		private static function tab_url( string $tab ): string {
			return add_query_arg(
				array(
					'tab'  => sanitize_key( $tab ),
				),
				Npcink_Cloud_Settings_Actions::page_url()
			);
		}

		/**
		 * Returns the requested diagnostics subview.
		 *
		 * @return string
		 */
		private static function diagnostics_view_from_request(): string {
			$raw = self::request_query_arg( 'view' );

			return in_array( $raw, array( 'service', 'checks', 'connection' ), true ) ? $raw : 'service';
		}

		/**
		 * Legacy advanced&view= labels retained for deep-link documentation/tests.
		 * Service details now live on Overview; checks/connection are top-level tabs.
		 *
		 * @return array<string,string>
		 */
		private static function advanced_section_labels(): array {
			return array(
				'service'    => __( 'Service details', 'npcink-cloud-addon' ),
				'checks'     => __( 'Checks', 'npcink-cloud-addon' ),
				'connection' => __( 'Connection', 'npcink-cloud-addon' ),
			);
		}

		/**
		 * Renders the default connector summary.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param array<string,mixed> $state Credential state.
		 * @param array<string,mixed> $entitlement Entitlement summary.
		 * @param array<string,mixed> $site_knowledge Site Knowledge delivery health.
		 * @return void
		 */
		private static function render_connection_summary( array $settings, array $state, array $entitlement, array $site_knowledge ): void {
			$severity = sanitize_html_class( (string) ( $state['severity'] ?? 'inactive' ) );
			$is_verified = ! empty( $state['verified'] );
			$is_configured = ! empty( $state['configured'] );
			$service_health = self::get_current_service_health( $is_verified, $entitlement, $site_knowledge );
			// On Overview, an unavailable entitlement read has its own retry next to usage.
			$service_needs_attention = $is_verified && ! empty( $entitlement['stale'] );
			if ( $is_verified && ! $service_needs_attention ) {
				return;
			}
			$display_base_url = $is_configured
				? (string) $settings['base_url']
				: Npcink_Cloud_Addon_Settings::get_effective_base_url( $settings );
			$summary_label = $service_needs_attention ? (string) $service_health['label'] : (string) $state['label'];
			$summary_message = $service_needs_attention ? __( 'The cached Cloud read is out of date. Showing the last available figures.', 'npcink-cloud-addon' ) : (string) $state['message'];
			?>
			<section id="npcink-cloud-connection-summary" class="npcink-cloud-summary">
				<div class="npcink-cloud-summary__header">
					<div>
						<p class="npcink-cloud-summary__state">
							<span class="npcink-cloud-badge npcink-cloud-badge--<?php echo esc_attr( $service_needs_attention ? 'warning' : $severity ); ?>"><?php echo esc_html( $summary_label ); ?></span>
						</p>
						<p class="npcink-cloud-summary__message"><?php echo esc_html( $summary_message ); ?></p>
					</div>
					<?php if ( $is_configured ) : ?>
						<?php self::render_connection_actions( $settings, $is_verified, $service_needs_attention ); ?>
					<?php endif; ?>
				</div>
				<?php if ( $is_configured && ! $is_verified ) : ?>
					<details class="npcink-cloud-summary__more">
						<summary><?php esc_html_e( 'More information', 'npcink-cloud-addon' ); ?></summary>
						<p class="description"><?php esc_html_e( 'Service address', 'npcink-cloud-addon' ); ?><?php esc_html_e( ': ', 'npcink-cloud-addon' ); ?><code><?php echo esc_html( self::format_setting_value( $display_base_url, __( 'Not set', 'npcink-cloud-addon' ) ) ); ?></code></p>
						<p class="description"><?php esc_html_e( 'Last checked', 'npcink-cloud-addon' ); ?><?php esc_html_e( ': ', 'npcink-cloud-addon' ); ?><?php echo esc_html( self::format_datetime_value( (string) $settings['verified_at'], __( 'Never', 'npcink-cloud-addon' ) ) ); ?></p>
						<?php self::render_reverify_form( $settings, __( 'Check again', 'npcink-cloud-addon' ) ); ?>
					</details>
				<?php endif; ?>
			</section>
			<?php
		}

		/**
		 * Renders the folded privacy choice.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @param array<string,string> $feedback Saved local permission feedback.
		 * @return void
		 */
		private static function render_local_permissions( array $settings, bool $is_verified, array $feedback = array() ): void {
			if ( ! $is_verified ) {
				return;
			}

			$definitions = Npcink_Cloud_Settings_Actions::get_local_permission_definitions();
			?>
			<details class="npcink-cloud-local-permissions npcink-cloud-fold npcink-cloud-fold--bottom"<?php echo 'monitoring_enabled' === (string) ( $feedback['permission'] ?? '' ) ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Privacy settings', 'npcink-cloud-addon' ); ?> <small><?php echo ! empty( $settings['monitoring_enabled'] ) ? esc_html__( 'Anonymous diagnostics on', 'npcink-cloud-addon' ) : esc_html__( 'Anonymous diagnostics off', 'npcink-cloud-addon' ); ?></small></summary>
				<?php self::render_local_permission_switch( 'monitoring_enabled', $definitions['monitoring_enabled'], ! empty( $settings['monitoring_enabled'] ), $feedback ); ?>
				<p class="description"><?php esc_html_e( 'Only feature outcomes, timing, and error codes are sent. Your content is never included. Turning this off does not affect AI features.', 'npcink-cloud-addon' ); ?></p>
			</details>
			<?php
		}

		/**
		 * Renders one local permission switch.
		 *
		 * @param string                             $permission Permission key.
		 * @param array{label:string,description:string} $definition Permission copy.
		 * @param bool                               $enabled Whether the switch is enabled.
		 * @param array<string,string>               $feedback Latest permission feedback.
		 * @return void
		 */
		private static function render_local_permission_switch( string $permission, array $definition, bool $enabled, array $feedback = array() ): void {
			$input_id = 'npcink-cloud-local-permission-' . sanitize_html_class( str_replace( '_', '-', $permission ) );
			$is_feedback_target = $permission === (string) ( $feedback['permission'] ?? '' );
			?>
			<form id="<?php echo esc_attr( $input_id . '-form' ); ?>" class="npcink-cloud-local-permission" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-npcink-local-permission<?php echo $is_feedback_target ? ' data-npcink-local-permission-focus' : ''; ?>>
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( Npcink_Cloud_Settings_Actions::ACTION_UPDATE_LOCAL_PERMISSION ) ); ?>" />
				<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_UPDATE_LOCAL_PERMISSION ); ?>" />
				<input type="hidden" name="permission" value="<?php echo esc_attr( $permission ); ?>" />
				<input type="hidden" name="enabled" value="0" data-npcink-local-permission-value />
				<label class="npcink-cloud-local-permission__control" for="<?php echo esc_attr( $input_id ); ?>">
					<span class="npcink-ai-switch">
						<input
							type="checkbox"
							class="npcink-ai-switch__input"
							id="<?php echo esc_attr( $input_id ); ?>"
							name="enabled"
							value="1"
							<?php checked( $enabled ); ?>
						/>
						<span class="npcink-ai-switch__track" aria-hidden="true">
							<span class="npcink-ai-switch__thumb"></span>
						</span>
					</span>
					<span class="npcink-cloud-local-permission__copy">
						<span class="npcink-cloud-local-permission__title"><?php echo esc_html( $definition['label'] ); ?></span>
						<?php if ( '' !== trim( (string) ( $definition['description'] ?? '' ) ) ) : ?><span class="description npcink-cloud-local-permission__desc"><?php echo esc_html( (string) $definition['description'] ); ?></span><?php endif; ?>
					</span>
				</label>
				<span class="npcink-cloud-autosave-hint" data-npcink-autosave-hint hidden><?php esc_html_e( 'Changes save automatically', 'npcink-cloud-addon' ); ?></span>
				<span class="npcink-cloud-local-permission__progress" role="status" aria-live="polite" data-npcink-local-permission-progress hidden></span>
				<?php if ( $is_feedback_target && '' !== (string) ( $feedback['message'] ?? '' ) ) : ?>
					<p class="npcink-cloud-local-permission__feedback npcink-cloud-local-permission__feedback--<?php echo esc_attr( sanitize_key( (string) ( $feedback['type'] ?? 'error' ) ) ); ?>" role="status" tabindex="-1" data-npcink-local-permission-feedback><?php echo esc_html( (string) $feedback['message'] ); ?></p>
				<?php endif; ?>
				<noscript>
					<button type="submit" class="button button-secondary"><?php esc_html_e( 'Save', 'npcink-cloud-addon' ); ?></button>
				</noscript>
			</form>
			<?php
		}

		/**
		 * Cloud Portal URL for the connected (or effective) base URL.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @return string
		 */
		private static function portal_url( array $settings ): string {
			return untrailingslashit( Npcink_Cloud_Addon_Settings::get_effective_base_url( $settings ) ) . '/portal';
		}

		/**
		 * Returns the fixed Cloud portal page for plans and credits.
		 *
		 * Matches the Cloud portal route /portal/billing ("Package" in the
		 * portal navigation), so the low-balance top-up link does not depend
		 * on the entitlement payload carrying links.billing_url.
		 *
		 * @return string
		 */
		public static function get_portal_billing_url(): string {
			$base_url = untrailingslashit( esc_url_raw( Npcink_Cloud_Addon_Settings::get_effective_base_url() ) );
			return '' !== $base_url ? $base_url . '/portal/billing' : '';
		}

		/**
		 * Renders the secondary Portal exit alongside the connection check.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @return void
		 */
		private static function render_portal_link( array $settings ): void {
			?>
			<a href="<?php echo esc_url( self::portal_url( $settings ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Npcink Cloud', 'npcink-cloud-addon' ); ?></a>
			<?php
		}

		/**
		 * Renders connection-level actions for the top summary banner.
		 *
		 * Product Site Knowledge recovery stays on Overview;
		 * this surface keeps connection CTAs only.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @param bool                $service_needs_attention Whether cached service state needs attention.
		 * @return void
		 */
		private static function render_connection_actions( array $settings, bool $is_verified, bool $service_needs_attention = false ): void {
			$activation_required = 'inactive' === sanitize_key( (string) ( $settings['activation_state'] ?? '' ) );
			?>
			<div class="npcink-cloud-summary__actions">
				<?php if ( $activation_required ) : ?>
					<?php self::render_authorization_form( __( 'Open Npcink Cloud', 'npcink-cloud-addon' ), 'button button-primary' ); ?>
				<?php elseif ( $is_verified ) : ?>
					<?php if ( $service_needs_attention ) : ?>
						<?php self::render_reverify_form( $settings ); ?>
					<?php endif; ?>
					<?php self::render_portal_link( $settings ); ?>
				<?php elseif ( '' !== (string) ( $settings['last_verification_error'] ?? '' ) ) : ?>
					<?php self::render_reverify_form( $settings, __( 'Check again', 'npcink-cloud-addon' ), 'button button-primary' ); ?>
				<?php else : ?>
					<?php self::render_authorization_form( __( 'Reconnect', 'npcink-cloud-addon' ), 'button button-primary' ); ?>
				<?php endif; ?>
			</div>
			<?php
		}

		/**
		 * Builds a cached, read-only service-health projection.
		 *
		 * @param bool                $is_verified Whether credentials were verified.
		 * @param array<string,mixed> $entitlement Cached entitlement summary.
		 * @param array<string,mixed> $site_knowledge Site Knowledge delivery health.
		 * @return array{severity:string,label:string,message:string}
		 */
		private static function get_current_service_health( bool $is_verified, array $entitlement, array $site_knowledge ): array {
			if ( ! $is_verified ) {
				return array( 'severity' => 'inactive', 'label' => __( 'Not checked', 'npcink-cloud-addon' ), 'message' => '' );
			}

			// Site Knowledge delivery failures are independent local delivery facts.
			// Keep them on the Overview/Checks surfaces so a successful connection
			// check cannot be presented as having repaired a failed delivery.

			$entitlement_state = sanitize_key( (string) ( $entitlement['state'] ?? '' ) );
			if ( ! empty( $entitlement['stale'] ) ) {
				return array(
					'severity' => 'warning',
					'label' => __( 'Not recently checked', 'npcink-cloud-addon' ),
					'message' => __( 'The cached Cloud read is out of date. Re-check the connection to confirm current service status.', 'npcink-cloud-addon' ),
				);
			}
			if ( ! empty( $entitlement['available'] ) ) {
				return array( 'severity' => 'ok', 'label' => __( 'Recently reachable', 'npcink-cloud-addon' ), 'message' => __( 'A cached signed Cloud read is available.', 'npcink-cloud-addon' ) );
			}
			if ( in_array( $entitlement_state, array( 'unavailable', 'refreshing' ), true ) ) {
				return array( 'severity' => 'warning', 'label' => __( 'Temporarily unavailable', 'npcink-cloud-addon' ), 'message' => __( 'The latest signed Cloud read did not complete. Re-check the connection or try again later.', 'npcink-cloud-addon' ) );
			}

			return array( 'severity' => 'pending', 'label' => __( 'Not recently checked', 'npcink-cloud-addon' ), 'message' => __( 'Run a connection check when you need current service confirmation.', 'npcink-cloud-addon' ) );
		}

		/** Keeps historical drops in diagnostics while their recovery is being delivered. */
		private static function is_site_knowledge_recovery_in_progress( array $site_knowledge ): bool {
			$maintenance = (string) ( $site_knowledge['maintenance_status'] ?? '' );
			$operation = (string) ( $site_knowledge['maintenance_operation'] ?? 'rebuild' );
			$maintenance_active = array_key_exists( 'maintenance_active', $site_knowledge )
				? ! empty( $site_knowledge['maintenance_active'] )
				: in_array( $maintenance, array( 'queued', 'delivering', 'retrying' ), true );
			return 0 < absint( $site_knowledge['dropped_count'] ?? 0 )
				&& $maintenance_active
				&& empty( $site_knowledge['wp_cron_disabled'] )
				&& empty( $site_knowledge['reconcile_overdue'] )
				&& in_array( $operation, array( 'start', 'rebuild' ), true );
		}

		/**
		 * Renders low-frequency connection management actions.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @return void
		 */
		private static function render_connection_management( array $settings, bool $service_needs_attention = false, bool $close_card = false ): void {
			if ( empty( $settings['base_url'] ) ) {
				return;
			}
			?>
			<?php if ( Npcink_Cloud_Addon_Settings::is_verified() && $service_needs_attention ) : ?>
				<?php self::render_reverify_form( $settings, __( 'Check connection', 'npcink-cloud-addon' ) ); ?>
			<?php endif; ?>
			<?php if ( $close_card ) : ?></div><?php endif; ?>
			<details class="npcink-cloud-connection-management npcink-cloud-fold npcink-cloud-fold--bottom">
				<summary><?php esc_html_e( 'Connection management', 'npcink-cloud-addon' ); ?></summary>
				<div class="npcink-cloud-connection-change">
					<?php self::render_change_account_form( 'button-link' ); ?>
					<p class="description"><?php esc_html_e( 'Switching accounts disconnects this site first.', 'npcink-cloud-addon' ); ?></p>
				</div>
				<div class="npcink-cloud-connection-danger">
					<?php self::render_disconnect_form(); ?>
					<p class="description"><?php esc_html_e( 'AI features will stop on this site. Your data stays in Npcink Cloud.', 'npcink-cloud-addon' ); ?></p>
				</div>
			</details>
			<?php
		}

		/**
		 * Renders a non-secret projection of the current Cloud connection identity.
		 *
		 * Shows status, last verified time, and a contextual Cloud account entry.
		 * Does not expose site_id, key_id, or secret identifiers.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param array<string,mixed> $state Credential state.
		 * @param array<string,mixed> $entitlement Cached entitlement summary.
		 * @return void
		 */
		private static function render_connection_identity( array $settings, array $state, array $entitlement ): void {
			$configured = ! empty( $state['configured'] );
			if ( ( ! $configured && empty( $settings['base_url'] ) ) || ( $configured && empty( $state['verified'] ) ) ) {
				return; // Top summary already shows the single status line.
			}

			$verified_at = self::format_datetime_value( (string) ( $settings['verified_at'] ?? '' ), __( 'Never', 'npcink-cloud-addon' ) );
			$account_url = self::portal_url( $settings ) . ( ! empty( $settings['site_id'] ) ? '/sites/' . rawurlencode( (string) $settings['site_id'] ) : '' );
			?>
			<section class="npcink-cloud-connection-identity" aria-label="<?php esc_attr_e( 'Connected Cloud identity', 'npcink-cloud-addon' ); ?>">
				<?php self::render_status_line( (string) ( $state['label'] ?? '' ), 'ok' ); ?>
				<p class="npcink-cloud-card__meta"><?php esc_html_e( 'Last connection verification', 'npcink-cloud-addon' ); ?><?php esc_html_e( ': ', 'npcink-cloud-addon' ); ?><?php echo esc_html( $verified_at ); ?></p>
				<p class="npcink-cloud-account-entry"><a href="<?php echo esc_url( $account_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View connected account', 'npcink-cloud-addon' ); ?></a></p>
			</section>
			<?php
		}

		/**
		 * Renders the single status sentence used at the top of each card.
		 *
		 * @param string $text Status text.
		 * @param string $tone ok|warn|bad|muted.
		 * @return void
		 */
		private static function render_status_line( string $text, string $tone ): void {
			?>
			<p class="npcink-cloud-card__status"><span class="npcink-cloud-status-dot npcink-cloud-status-dot--<?php echo esc_attr( $tone ); ?>" aria-hidden="true"></span><strong><?php echo esc_html( $text ); ?></strong></p>
			<?php
		}

		/**
		 * Renders the change-account action that clears local credentials then starts Cloud auth.
		 *
		 * @param string $class_name Button classes.
		 * @return void
		 */
		private static function render_change_account_form( string $class_name ): void {
			?>
			<form class="npcink-cloud-change-account-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( Npcink_Cloud_Settings_Actions::ACTION_CHANGE_ACCOUNT ) ); ?>" />
				<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_CHANGE_ACCOUNT ); ?>" />
				<input type="hidden" name="js_confirmation" value="0" />
				<button
					type="submit"
					class="<?php echo esc_attr( $class_name ); ?>"
					onclick="if (!window.confirm('<?php echo esc_js( __( 'Change account? This site will be disconnected first, then Npcink Cloud opens so you can pick an account. Cancel keeps everything as it is.', 'npcink-cloud-addon' ) ); ?>')) { return false; } this.form.elements.namedItem('js_confirmation').value = '1'; return true;"
				>
					<?php esc_html_e( 'Change account', 'npcink-cloud-addon' ); ?>
				</button>
				<noscript>
					<p class="description"><strong><?php esc_html_e( 'Please confirm before changing the account.', 'npcink-cloud-addon' ); ?></strong></p>
					<label>
						<input type="checkbox" name="noscript_confirmation" value="1" required />
						<?php esc_html_e( 'I understand this site will be disconnected first.', 'npcink-cloud-addon' ); ?>
					</label>
				</noscript>
			</form>
			<?php
		}

		/**
		 * Renders the folded manual recovery form.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @return void
		 */
		private static function render_manual_connection_disclosure( array $settings ): void {
			?>
			<details class="npcink-cloud-advanced-detail npcink-cloud-manual-fallback npcink-cloud-fold npcink-cloud-fold--bottom">
				<summary><?php esc_html_e( 'Advanced connection', 'npcink-cloud-addon' ); ?></summary>
				<div class="npcink-cloud-advanced-detail__body">
					<p class="description"><?php esc_html_e( 'Only use this if support asks you to, or if connecting through Npcink Cloud does not work.', 'npcink-cloud-addon' ); ?></p>
					<p class="description"><?php esc_html_e( 'Free credits belong to the account you chose when connecting, not to this site.', 'npcink-cloud-addon' ); ?></p>
					<?php self::render_settings_form( $settings ); ?>
				</div>
			</details>
			<?php
		}

		/**
		 * Renders a compact re-verification action.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @return void
		 */
		private static function render_reverify_form( array $settings, string $label = '', string $class_name = 'button button-secondary' ): void {
			?>
			<form class="npcink-cloud-verify-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( Npcink_Cloud_Settings_Actions::ACTION_SAVE ) ); ?>" />
				<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_SAVE ); ?>" />
				<input type="hidden" name="return_tab" value="<?php echo esc_attr( in_array( self::request_query_arg( 'tab' ), array( 'checks', 'connection' ), true ) ? self::request_query_arg( 'tab' ) : '' ); ?>" />
				<input type="hidden" name="base_url" value="<?php echo esc_attr( (string) $settings['base_url'] ); ?>" />
				<input type="hidden" name="api_key" value="" />
				<input type="hidden" name="timeout" value="<?php echo esc_attr( (string) $settings['timeout'] ); ?>" />
				<input type="hidden" name="monitoring_enabled" value="<?php echo esc_attr( ! empty( $settings['monitoring_enabled'] ) ? '1' : '0' ); ?>" />
				<input type="hidden" name="site_knowledge_delivery_enabled" value="<?php echo esc_attr( ! empty( $settings['site_knowledge_delivery_enabled'] ) ? '1' : '0' ); ?>" />
				<input type="hidden" name="wordpress_ai_connector_enabled" value="<?php echo esc_attr( ! empty( $settings['wordpress_ai_connector_enabled'] ) ? '1' : '0' ); ?>" />
				<button type="submit" class="<?php echo esc_attr( $class_name ); ?>"><?php echo esc_html( '' !== $label ? $label : __( 'Check connection', 'npcink-cloud-addon' ) ); ?></button>
			</form>
			<?php
		}

		/**
		 * Renders a local disconnect action.
		 *
		 * @return void
		 */
		private static function render_disconnect_form(): void {
			?>
			<form class="npcink-cloud-disconnect-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( Npcink_Cloud_Settings_Actions::ACTION_DISCONNECT ) ); ?>" />
				<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_DISCONNECT ); ?>" />
				<input type="hidden" name="js_confirmation" value="0" />
				<button
					type="submit"
					class="button-link npcink-cloud-button-danger"
					onclick="if (!window.confirm('<?php echo esc_js( __( 'Disconnect this site? AI features will stop here. Your data stays in Npcink Cloud.', 'npcink-cloud-addon' ) ); ?>')) { return false; } this.form.elements.namedItem('js_confirmation').value = '1'; return true;"
				>
					<?php esc_html_e( 'Disconnect this site', 'npcink-cloud-addon' ); ?>
				</button>
				<noscript>
					<p class="description"><strong><?php esc_html_e( 'Confirm local disconnect before submitting.', 'npcink-cloud-addon' ); ?></strong></p>
					<label>
						<input type="checkbox" name="noscript_confirmation" value="1" required />
						<?php esc_html_e( 'I understand that this clears only the WordPress-side connection and addon buffers.', 'npcink-cloud-addon' ); ?>
					</label>
				</noscript>
			</form>
			<?php
		}

		/**
		 * Renders connector settings.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @return void
		 */
		private static function render_settings_form( array $settings ): void {
			$base_url = Npcink_Cloud_Addon_Settings::get_effective_base_url( $settings );
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width: 720px;">
				<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_SAVE ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_SAVE ); ?>" />
				<input type="hidden" name="monitoring_enabled" value="<?php echo esc_attr( ! empty( $settings['monitoring_enabled'] ) ? '1' : '0' ); ?>" />
				<input type="hidden" name="site_knowledge_delivery_enabled" value="<?php echo esc_attr( ! empty( $settings['site_knowledge_delivery_enabled'] ) ? '1' : '0' ); ?>" />
				<input type="hidden" name="wordpress_ai_connector_enabled" value="<?php echo esc_attr( ! empty( $settings['wordpress_ai_connector_enabled'] ) ? '1' : '0' ); ?>" />
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="npcink-cloud-base-url"><?php esc_html_e( 'Service address', 'npcink-cloud-addon' ); ?></label>
							</th>
							<td>
								<input
									type="url"
									class="regular-text code"
									id="npcink-cloud-base-url"
									name="base_url"
									value="<?php echo esc_attr( $base_url ); ?>"
									placeholder="<?php echo esc_attr( Npcink_Cloud_Addon_Settings::get_default_base_url() ); ?>"
									required
								/>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="npcink-cloud-api-key"><?php esc_html_e( 'Recovery code', 'npcink-cloud-addon' ); ?></label>
							</th>
							<td>
								<input
									type="password"
									class="regular-text code"
									id="npcink-cloud-api-key"
									name="api_key"
									value=""
									autocomplete="new-password"
									placeholder="<?php echo esc_attr__( 'Paste the recovery code from Npcink Cloud', 'npcink-cloud-addon' ); ?>"
								/>
								<p class="description"><?php esc_html_e( 'Leave blank to keep it unchanged.', 'npcink-cloud-addon' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="npcink-cloud-timeout"><?php esc_html_e( 'Wait time', 'npcink-cloud-addon' ); ?></label>
							</th>
							<td>
								<input
									type="number"
									id="npcink-cloud-timeout"
									name="timeout"
									min="5"
									max="60"
									step="1"
									value="<?php echo esc_attr( (string) $settings['timeout'] ); ?>"
								/>
								<span><?php esc_html_e( 'seconds', 'npcink-cloud-addon' ); ?></span>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Save', 'npcink-cloud-addon' ), 'secondary' ); ?>
			</form>
			<?php
		}

		/**
		 * Renders the compact verified overview.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param array<string,mixed> $state Credential state.
		 * @param array<string,mixed> $entitlement Entitlement summary.
		 * @param array<string,mixed> $monitoring Monitoring status.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @return void
		 */
		private static function render_overview_page( array $settings, array $state, array $entitlement, array $monitoring, array $site_knowledge, bool $is_verified ): void {
			if ( ! $is_verified ) {
				self::render_cloud_authorization_panel( $settings, $state );
				return;
			}
			$permission_feedback = Npcink_Cloud_Settings_Actions::get_local_permission_feedback();
			$monitoring_needs_attention = '' !== (string) ( $monitoring['last_upload_error'] ?? '' );
			$entitlement_state = sanitize_key( (string) ( $entitlement['state'] ?? '' ) );
			$show_entitlement_retry = in_array( $entitlement_state, array( 'unavailable', 'refreshing' ), true );
			$service_health = self::get_current_service_health( $is_verified, $entitlement, $site_knowledge );
			$site_knowledge_needs_attention = ! self::is_site_knowledge_recovery_in_progress( $site_knowledge )
				&& (
					0 < absint( $site_knowledge['dropped_count'] ?? 0 )
					|| '' !== (string) ( $site_knowledge['last_delivery_error'] ?? '' )
					|| '' !== (string) ( $site_knowledge['last_error_code'] ?? '' )
				);
			$entitlement_metrics = self::get_overview_entitlement_metrics( $entitlement );
			$credit_metric = is_array( $entitlement_metrics['credits'] ?? null ) ? $entitlement_metrics['credits'] : array();
			$runtime_metric = is_array( $entitlement_metrics['runtime'] ?? null ) ? $entitlement_metrics['runtime'] : array();
			$site_knowledge_delivery_enabled = ! empty( $site_knowledge['delivery_enabled'] );
			$site_knowledge_usage = $site_knowledge_delivery_enabled
				? self::get_site_knowledge_usage_projection( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::get_cached_status_summary() )
				: self::get_site_knowledge_usage_projection( array() );
			$capability_attention = self::unavailable_feature_labels();

			?>
			<section class="npcink-cloud-section npcink-cloud-tab-panel npcink-cloud-overview">
				<h2 class="screen-reader-text"><?php esc_html_e( 'Overview', 'npcink-cloud-addon' ); ?></h2>
				<div data-npcink-connection-summary><?php self::render_connection_summary( $settings, $state, $entitlement, $site_knowledge ); ?></div>
				<?php
				$can_open_editor = current_user_can( 'edit_posts' ) && ! empty( $GLOBALS['_registered_pages']['settings_page_ai-wp-admin'] );
				$ready = 'ok' === (string) $service_health['severity'] && empty( $credit_metric['low'] ) && empty( $credit_metric['exhausted'] ) && empty( $capability_attention );
				$first_connection = $ready && $can_open_editor && get_current_user_id() > 0
					&& get_current_user_id() === (int) get_transient( Npcink_Cloud_Settings_Actions::FIRST_CONNECTION_TRANSIENT );
				?>
				<?php if ( $first_connection ) { delete_transient( Npcink_Cloud_Settings_Actions::FIRST_CONNECTION_TRANSIENT ); } ?>
				<div data-npcink-credit-attention aria-live="polite"><?php self::render_credit_attention( $entitlement ); ?></div>
				<div data-npcink-capability-attention aria-live="polite"><?php self::render_capability_attention(); ?></div>
				<div class="npcink-cloud-overview-status" data-npcink-overview-ready<?php echo $ready ? '' : ' hidden'; ?>><?php self::render_status_line( $first_connection && $can_open_editor ? __( 'Connected. Enable the features you want in Settings → AI, then try them on a post with content.', 'npcink-cloud-addon' ) : __( 'Connected to Npcink Cloud.', 'npcink-cloud-addon' ), 'ok' ); ?>
				<?php if ( $can_open_editor ) : ?>
					<p class="npcink-cloud-editor-entry"><a class="<?php echo $first_connection ? 'button button-primary' : 'npcink-cloud-text-action'; ?>" href="<?php echo esc_url( admin_url( $first_connection ? 'edit.php' : 'post-new.php' ) ); ?>"><?php echo $first_connection ? esc_html__( 'Choose or create a post', 'npcink-cloud-addon' ) : esc_html__( 'Use AI in the post editor', 'npcink-cloud-addon' ); ?></a></p>
				<?php endif; ?>
				</div>
				<?php self::render_generation_test_links( true ); ?>
				<div class="npcink-cloud-overview-entitlements" aria-labelledby="npcink-cloud-entitlements-title">
					<div class="npcink-cloud-section-title">
						<h2 id="npcink-cloud-entitlements-title"><?php esc_html_e( 'Usage this period', 'npcink-cloud-addon' ); ?></h2>
						<?php $entitlement_attention = $show_entitlement_retry; ?>
						<div class="npcink-cloud-entitlement<?php echo $entitlement_attention ? ' npcink-cloud-entitlement--attention' : ''; ?>" data-npcink-entitlement-state="<?php echo esc_attr( $entitlement_state ); ?>">
							<span class="npcink-cloud-current-plan-label"><?php esc_html_e( 'Current plan', 'npcink-cloud-addon' ); ?><?php esc_html_e( ': ', 'npcink-cloud-addon' ); ?></span>
							<span data-npcink-entitlement-summary aria-live="polite"><?php echo esc_html( self::format_overview_entitlement( $entitlement, $is_verified ) ); ?></span>
							<span class="spinner npcink-cloud-entitlement__spinner" aria-hidden="true"></span>
							<button type="button" class="button button-secondary npcink-cloud-entitlement__retry" data-npcink-entitlement-retry<?php echo $show_entitlement_retry ? '' : ' hidden'; ?>><?php esc_html_e( 'Retry loading credits', 'npcink-cloud-addon' ); ?></button>
						</div>
					</div>
					<div class="npcink-cloud-overview-panel">
					<div class="npcink-cloud-period-usage" data-npcink-entitlement-metric="usage"<?php echo empty( $entitlement_metrics['usage']['available'] ) ? ' hidden' : ''; ?>>
						<strong class="npcink-cloud-period-usage__value" data-npcink-entitlement-metric-value aria-live="polite"><?php echo esc_html( (string) $entitlement_metrics['usage']['value_label'] ); ?></strong>
						<span class="npcink-cloud-stat__label"><?php esc_html_e( 'Account credits used this period', 'npcink-cloud-addon' ); ?></span>
					</div>
					<div data-npcink-account-usage><?php self::render_status_account_usage( $entitlement ); ?></div>
					<p class="description npcink-cloud-usage-freshness" data-npcink-usage-freshness role="status" hidden><?php esc_html_e( 'Showing the last available figures while usage refreshes.', 'npcink-cloud-addon' ); ?></p>
					<details class="npcink-cloud-entitlement-more npcink-cloud-fold">
						<summary><?php esc_html_e( 'Credit and capacity details', 'npcink-cloud-addon' ); ?></summary>
					<div class="npcink-cloud-overview-panel__metrics">
						<div class="npcink-cloud-stat" data-npcink-entitlement-metric="credits"<?php echo empty( $credit_metric['available'] ) ? ' hidden' : ''; ?>>
							<span class="npcink-cloud-stat__label"><?php esc_html_e( 'Available AI credits', 'npcink-cloud-addon' ); ?></span>
							<span class="npcink-cloud-stat__value npcink-cloud-entitlement-metric npcink-cloud-metric-value" data-npcink-entitlement-metric-value<?php echo ! empty( $credit_metric['tooltip'] ) ? ' title="' . esc_attr( (string) $credit_metric['tooltip'] ) . '"' : ''; ?>><?php echo esc_html( (string) ( $credit_metric['value_label'] ?? $credit_metric['label'] ?? '' ) ); ?></span>
							<span class="npcink-cloud-metric-status" data-npcink-entitlement-metric-status hidden></span>
						</div>
						<?php if ( $site_knowledge_delivery_enabled ) : ?>
						<div class="npcink-cloud-stat" data-npcink-site-knowledge-usage-row>
							<span class="npcink-cloud-stat__label"><?php esc_html_e( 'Remaining knowledge documents', 'npcink-cloud-addon' ); ?></span>
							<div
								class="npcink-cloud-site-knowledge-usage"
								data-npcink-site-knowledge-usage
								data-npcink-site-knowledge-state="<?php echo esc_attr( (string) ( $site_knowledge_usage['state'] ?? 'not_refreshed' ) ); ?>"
								<?php echo ! empty( $site_knowledge_usage['tooltip'] ) ? ' title="' . esc_attr( (string) $site_knowledge_usage['tooltip'] ) . '"' : ''; ?>
							>
								<div class="npcink-cloud-site-knowledge-usage__main">
									<span class="npcink-cloud-stat__value npcink-cloud-metric-value" data-npcink-site-knowledge-usage-value aria-live="polite"><?php echo esc_html( (string) ( $site_knowledge_usage['value_label'] ?? $site_knowledge_usage['label'] ?? __( 'Loading Site Knowledge usage…', 'npcink-cloud-addon' ) ) ); ?></span>
									<span class="npcink-cloud-metric-status" data-npcink-site-knowledge-usage-status<?php echo ! empty( $site_knowledge_usage['available'] ) && 'stale' === $site_knowledge_usage['state'] ? '' : ' hidden'; ?>><?php esc_html_e( 'Showing the last available figures while usage refreshes.', 'npcink-cloud-addon' ); ?></span>
								</div>
							</div>
						</div>
						<?php endif; ?>
						<div class="npcink-cloud-stat" data-npcink-media-image-capacity>
							<span class="npcink-cloud-stat__label"><?php esc_html_e( 'Remaining image capacity', 'npcink-cloud-addon' ); ?></span>
							<span class="npcink-cloud-stat__value npcink-cloud-metric-value" data-npcink-image-capacity-value><?php echo esc_html( self::format_image_capacity( $entitlement ) ); ?></span>
						</div>
						<div class="npcink-cloud-stat" data-npcink-entitlement-metric="runtime"<?php echo empty( $runtime_metric['available'] ) ? ' hidden' : ''; ?>>
							<span class="npcink-cloud-stat__label"><?php esc_html_e( 'Runtime allowance', 'npcink-cloud-addon' ); ?></span>
							<span class="npcink-cloud-stat__value" data-npcink-entitlement-metric-label><?php echo esc_html( (string) ( $runtime_metric['label'] ?? '' ) ); ?></span>
						</div>
					</div>
						<div data-npcink-account-cycle><?php self::render_status_account_usage( $entitlement, true ); ?></div>
					</details>
					<?php if ( $monitoring_needs_attention || $site_knowledge_needs_attention ) : ?>
					<div class="npcink-cloud-overview-panel__notices">
						<?php if ( $monitoring_needs_attention ) : ?>
							<p class="npcink-cloud-overview-notice npcink-cloud-overview-notice--warning"><strong><?php esc_html_e( 'Monitoring needs attention', 'npcink-cloud-addon' ); ?></strong> <?php echo esc_html( self::format_monitoring_overview( $monitoring ) ); ?> <a href="<?php echo esc_url( self::tab_url( 'checks' ) . '#npcink-cloud-monitoring-state' ); ?>"><?php esc_html_e( 'View upload detail', 'npcink-cloud-addon' ); ?></a></p>
						<?php endif; ?>
						<?php if ( $site_knowledge_needs_attention ) : ?>
							<p class="npcink-cloud-overview-notice npcink-cloud-overview-notice--warning"><strong><?php esc_html_e( 'Site Knowledge needs attention', 'npcink-cloud-addon' ); ?></strong> <?php echo esc_html( self::format_site_knowledge_overview( $site_knowledge ) ); ?><br><a href="#npcink-cloud-site-knowledge"><?php esc_html_e( 'View Site Knowledge status', 'npcink-cloud-addon' ); ?></a></p>
						<?php endif; ?>
					</div>
					<?php endif; ?>
					</div>
				</div>
				<div class="npcink-cloud-knowledge-area" id="npcink-cloud-feature-settings">
				<div class="npcink-cloud-knowledge-control">
					<h2 id="npcink-cloud-site-knowledge-status-title"><?php esc_html_e( 'Site Knowledge', 'npcink-cloud-addon' ); ?></h2>
					<?php $definitions = Npcink_Cloud_Settings_Actions::get_local_permission_definitions(); ?>
					<?php self::render_local_permission_switch( 'site_knowledge_delivery_enabled', $definitions['site_knowledge_delivery_enabled'], ! empty( $settings['site_knowledge_delivery_enabled'] ), $permission_feedback ); ?>
				</div>
				<?php self::render_site_knowledge_summary( $site_knowledge, $settings, $is_verified ); ?>
				<details class="npcink-cloud-knowledge-help">
					<summary><?php esc_html_e( 'How Site Knowledge works', 'npcink-cloud-addon' ); ?></summary>
					<p class="description"><?php esc_html_e( 'Let AI reference your public posts and pages when generating content.', 'npcink-cloud-addon' ); ?></p>
					<p class="description"><?php esc_html_e( 'Content changes are sent to Cloud automatically. Excluded content is not sent.', 'npcink-cloud-addon' ); ?></p>
				</details>
				</div>
				<?php self::render_local_permissions( $settings, $is_verified, $permission_feedback ); ?>
			</section>
			<?php self::render_monitoring_consent_prompt( $settings, $is_verified ); ?>
			<?php
		}

		/**
		 * Renders the one-time monitoring consent prompt after first verification.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @return void
		 */
		private static function render_monitoring_consent_prompt( array $settings, bool $is_verified ): void {
			if ( ! $is_verified || ! empty( $settings['monitoring_enabled'] ) || ! Npcink_Cloud_Settings_Actions::has_monitoring_consent_prompt() ) {
				return;
			}
			?>
			<dialog class="npcink-cloud-monitoring-consent" open role="dialog" aria-labelledby="npcink-cloud-monitoring-consent-title">
				<div class="npcink-cloud-monitoring-consent__body">
					<h2 id="npcink-cloud-monitoring-consent-title"><?php esc_html_e( 'Help us improve?', 'npcink-cloud-addon' ); ?></h2>
					<p><?php esc_html_e( 'Share anonymous error reports so we can fix problems faster.', 'npcink-cloud-addon' ); ?></p>
					<details class="npcink-cloud-fold"><summary><?php esc_html_e( 'What is sent', 'npcink-cloud-addon' ); ?></summary><p class="description"><?php esc_html_e( 'We only send which feature ran, whether it worked, how long it took, and an error code. We never send your content, users, links, or passwords.', 'npcink-cloud-addon' ); ?></p></details>
					<div class="npcink-cloud-monitoring-consent__actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_UPDATE_LOCAL_PERMISSION ); ?>" />
							<input type="hidden" name="permission" value="monitoring_enabled" />
							<input type="hidden" name="enabled" value="1" />
							<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_UPDATE_LOCAL_PERMISSION ); ?>
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Yes, share', 'npcink-cloud-addon' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_DISMISS_MONITORING_PROMPT ); ?>" />
							<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_DISMISS_MONITORING_PROMPT ); ?>
							<button type="submit" class="button button-secondary" data-npcink-monitoring-decline autofocus><?php esc_html_e( 'Not now', 'npcink-cloud-addon' ); ?></button>
						</form>
					</div>
				</div>
			</dialog>
			<?php
		}

		/**
		 * Renders the Connection top-level tab (management + optional manual recovery).
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param array<string,mixed> $state Credential state.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @return void
		 */
		private static function render_connection_page( array $settings, array $state, bool $is_verified, array $entitlement = array(), array $site_knowledge = array() ): void {
			self::render_advanced_information( $state );
			$service_health = self::get_current_service_health( $is_verified, $entitlement, $site_knowledge );
			$service_needs_attention = $is_verified && 'warning' === (string) ( $service_health['severity'] ?? '' );
			$in_card = $is_verified && ! empty( $settings['base_url'] );
			if ( $in_card ) {
				echo '<div class="npcink-cloud-connection-surface">';
			}
			self::render_connection_identity( $settings, $state, $entitlement );
			self::render_connection_management( $settings, $service_needs_attention, $in_card );
			self::render_manual_connection_disclosure( $settings );
		}

		/**
		 * Renders bounded Cloud service checks.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param array<string,mixed> $state Credential state.
		 * @param array<string,mixed> $entitlement Entitlement summary.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @return void
		 */
		private static function render_diagnostic_checks( array $settings, array $state, array $entitlement, bool $is_verified ): void {
			$readiness = Npcink_Cloud_Settings_Actions::get_manual_readiness_result();
			$site_knowledge = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
			$site_knowledge_needs_attention = ! empty( $site_knowledge['wp_cron_disabled'] )
				|| ! empty( $site_knowledge['reconcile_overdue'] )
				|| '' !== (string) ( $site_knowledge['last_delivery_error'] ?? '' )
				|| '' !== (string) ( $site_knowledge['last_error_code'] ?? '' )
				|| 0 < absint( $site_knowledge['dropped_count'] ?? 0 );
			$credentials_detail = self::format_setting_value( (string) ( $settings['base_url'] ?? '' ), __( 'Not set', 'npcink-cloud-addon' ) );
			$credentials_ok = ! empty( $state['configured'] );
			$connection_ok = ! empty( $state['verified'] );
			$portal_status_url = untrailingslashit( Npcink_Cloud_Addon_Settings::get_effective_base_url( $settings ) ) . '/portal';
			$portal_support_url = add_query_arg( array( 'new' => '1', 'topic' => 'site', 'site' => (string) ( $settings['site_id'] ?? '' ) ), $portal_status_url . '/support' );
			$readiness_status = sanitize_key( (string) ( $readiness['bounded_status'] ?? $readiness['status'] ?? '' ) );
			$readiness_failed = ! empty( $readiness ) && 'ready' !== $readiness_status;
			$activation_required = 'inactive' === (string) ( $settings['activation_state'] ?? '' )
				|| ( $readiness_failed && 'activate_site' === (string) ( $readiness['next_safe_action'] ?? '' ) );
			$capability_attention = self::unavailable_feature_labels();
			// Plain status projected only from Cloud-reported state already stored locally.
			if ( ! $credentials_ok ) {
				$simple_tone = 'warn';
				$simple_message = __( 'This site is not connected yet.', 'npcink-cloud-addon' );
				$simple_hint = __( 'Connect it to Npcink Cloud to use AI features.', 'npcink-cloud-addon' );
			} elseif ( $activation_required ) {
				$simple_tone = 'warn';
				$simple_message = __( 'This site needs to be turned on in Npcink Cloud', 'npcink-cloud-addon' );
				$simple_hint = __( 'Click the button below and confirm in Npcink Cloud to restore it.', 'npcink-cloud-addon' );
			} elseif ( ! $connection_ok ) {
				$simple_tone = 'warn';
				$simple_message = __( 'The connection needs to be confirmed again.', 'npcink-cloud-addon' );
				$simple_hint = __( 'Click the button below and confirm in Npcink Cloud to restore it.', 'npcink-cloud-addon' );
			} elseif ( $readiness_failed || 'unavailable' === sanitize_key( (string) ( $entitlement['state'] ?? '' ) ) ) {
				$simple_tone = 'bad';
				$simple_message = __( 'The service has a problem we cannot fix automatically.', 'npcink-cloud-addon' );
				$simple_hint = __( 'Copy troubleshooting information below, then open Cloud Support and include it in your ticket.', 'npcink-cloud-addon' );
			} elseif ( ! empty( $entitlement['stale'] ) ) {
				$simple_tone = 'warn';
				$simple_message = __( 'Cloud status needs to be checked again.', 'npcink-cloud-addon' );
				$simple_hint = __( 'Run checks to confirm current service availability.', 'npcink-cloud-addon' );
			} elseif ( $site_knowledge_needs_attention ) {
				$simple_tone = 'warn';
				$simple_message = __( 'Site Knowledge needs attention.', 'npcink-cloud-addon' );
				$simple_hint = self::is_media_removal_blocked( $site_knowledge ) ? __( 'Image removal needs Cloud support. Open the prefilled ticket under Site Knowledge.', 'npcink-cloud-addon' ) : __( 'New site content may be missing from AI references. Check the delivery information below.', 'npcink-cloud-addon' );
			} elseif ( ! empty( $capability_attention ) ) {
				$simple_tone = 'warn';
				$simple_message = __( 'Some AI features are unavailable.', 'npcink-cloud-addon' );
				$simple_hint = implode( ', ', $capability_attention );
			} else {
				$simple_tone = 'ok';
				$simple_message = __( 'The last connection verification passed.', 'npcink-cloud-addon' );
				$simple_hint = sprintf(
					/* translators: %s: last check time. */
					__( 'Connection verified: %s', 'npcink-cloud-addon' ),
					self::format_datetime_value( (string) ( $settings['verified_at'] ?? '' ), __( 'Never', 'npcink-cloud-addon' ) )
				);
			}
			?>
			<div class="card npcink-cloud-card npcink-cloud-checks-simple npcink-cloud-checks-simple--<?php echo esc_attr( $simple_tone ); ?>">
				<?php self::render_status_line( $simple_message, $simple_tone ); ?>
				<p class="description"><?php echo esc_html( $simple_hint ); ?></p>
				<p class="description"><?php esc_html_e( 'Connection checks do not generate AI content or resolve failed editor requests.', 'npcink-cloud-addon' ); ?></p>
				<div class="npcink-cloud-summary__actions npcink-cloud-summary__actions--start" id="npcink-cloud-checks-actions">
					<?php if ( $credentials_ok && $activation_required ) : ?>
						<?php self::render_authorization_form( __( 'Open Npcink Cloud', 'npcink-cloud-addon' ), 'button button-primary' ); ?>
					<?php elseif ( 'warn' === $simple_tone && $connection_ok && $site_knowledge_needs_attention && empty( $entitlement['stale'] ) ) : ?>
						<a class="button button-primary" href="#npcink-cloud-sk-delivery"><?php esc_html_e( 'View delivery detail', 'npcink-cloud-addon' ); ?></a>
					<?php elseif ( 'warn' === $simple_tone && $connection_ok && empty( $entitlement['stale'] ) && ! empty( $capability_attention ) ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( $portal_status_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View details in Cloud', 'npcink-cloud-addon' ); ?></a>
					<?php elseif ( 'warn' === $simple_tone && $connection_ok ) : ?>
						<?php self::render_reverify_form( $settings, __( 'Check connection', 'npcink-cloud-addon' ), 'button button-primary' ); ?>
					<?php elseif ( 'warn' === $simple_tone ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( self::tab_url( 'connection' ) ); ?>"><?php esc_html_e( 'Reconnect', 'npcink-cloud-addon' ); ?></a>
					<?php elseif ( 'bad' === $simple_tone ) : ?>
						<a class="button button-primary" href="<?php echo esc_url( $portal_support_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Contact support', 'npcink-cloud-addon' ); ?></a>
						<a href="#npcink-cloud-copy-troubleshooting"><?php esc_html_e( 'Copy troubleshooting information', 'npcink-cloud-addon' ); ?></a>
					<?php else : ?>
						<?php self::render_reverify_form( $settings, __( 'Check connection', 'npcink-cloud-addon' ), 'button-link' ); ?>
					<?php endif; ?>
				</div>
			</div>
			<?php $monitoring = Npcink_Cloud_Observability_Collector::get_status(); ?>
			<details class="npcink-cloud-advanced-detail npcink-cloud-checks-more npcink-cloud-fold" id="npcink-cloud-checks-more"<?php echo 'ai-error' === self::request_query_arg( 'support' ) || 'bad' === $simple_tone || $site_knowledge_needs_attention || ! empty( $capability_attention ) || ! empty( $monitoring['last_upload_error'] ) ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Troubleshooting details', 'npcink-cloud-addon' ); ?></summary>
				<div class="npcink-cloud-advanced-detail__body">
			<?php if ( $readiness_failed ) : ?>
				<p class="npcink-cloud-overview-notice npcink-cloud-overview-notice--warning"><?php echo wp_kses( self::format_readiness_detail_markup( $readiness, $settings ), self::allowed_inline_action_html() ); ?></p>
			<?php endif; ?>
			<?php self::render_capability_diagnostics( true ); ?>
			<?php if ( $site_knowledge_needs_attention ) { self::render_site_knowledge_bridge_health_detail( $site_knowledge ); } ?>
			<?php self::render_status_monitoring_quality( $monitoring ); ?>
			<div class="npcink-cloud-summary__actions npcink-cloud-summary__actions--start" id="npcink-cloud-run-readiness-test">
				<?php self::render_manual_readiness_test_form(); ?>
			</div>
			<p class="npcink-cloud-checks-cloud-link"><a href="<?php echo esc_url( $portal_status_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View details in Cloud', 'npcink-cloud-addon' ); ?></a></p>
			<details class="npcink-cloud-technical-details npcink-cloud-fold">
				<summary><?php esc_html_e( 'Technical details', 'npcink-cloud-addon' ); ?></summary>
			<dl class="npcink-cloud-kv npcink-cloud-checks-table">
				<?php
				self::render_diagnostic_row( __( 'Connection', 'npcink-cloud-addon' ), $connection_ok ? __( 'Normal', 'npcink-cloud-addon' ) : __( 'Not connected', 'npcink-cloud-addon' ), '' );
				self::render_diagnostic_row( __( 'Service address', 'npcink-cloud-addon' ), $credentials_detail );
				// Historical evidence stays visible in technical details and in copied information.
				?><div class="npcink-cloud-kv__row"><dt><?php esc_html_e( 'Last checked', 'npcink-cloud-addon' ); ?></dt><dd><?php echo esc_html( self::format_datetime_value( (string) ( $settings['verified_at'] ?? '' ), __( 'Never', 'npcink-cloud-addon' ) ) ); ?></dd></div><?php
				$last_ai_error = get_option( Npcink_Cloud_WordPress_AI_Connector::LAST_AI_ERROR_OPTION, array() );
				if ( is_array( $last_ai_error ) && '' !== Npcink_Cloud_WordPress_AI_Connector::sanitize_error_code( (string) ( $last_ai_error['code'] ?? '' ) ) ) :
					// Preserve the dated historical error; it does not imply a current failure.
					?><div class="npcink-cloud-kv__row"><dt><?php esc_html_e( 'Last AI error code', 'npcink-cloud-addon' ); ?></dt><dd><?php echo esc_html( Npcink_Cloud_WordPress_AI_Connector::sanitize_error_code( (string) $last_ai_error['code'] ) . ' (' . self::format_datetime_value( (string) ( $last_ai_error['at'] ?? '' ), __( 'Never', 'npcink-cloud-addon' ) ) . ')' ); ?></dd></div><?php
				endif;
				self::render_diagnostic_row( __( 'Reading credits', 'npcink-cloud-addon' ), self::format_entitlement_availability( $entitlement, $is_verified ), '' );
				self::render_capability_diagnostics();
				if ( ! empty( $readiness ) ) {
					self::render_diagnostic_row( __( 'Last detailed check', 'npcink-cloud-addon' ), self::format_readiness_status( $readiness ), '' );
				}
				?>
			</dl>
				<h3><?php esc_html_e( 'Anonymous diagnostics delivery', 'npcink-cloud-addon' ); ?></h3>
				<?php self::render_monitoring_summary( $monitoring ); ?>
			</details>
				<p class="npcink-cloud-checks-copy"><button id="npcink-cloud-copy-troubleshooting" type="button" class="button-link" data-copied-label="<?php echo esc_attr__( 'Copied', 'npcink-cloud-addon' ); ?>" onclick="var b=this,d=b.closest('.npcink-cloud-advanced-detail__body'),n=d.querySelectorAll('details'),o=[];n.forEach(function(x){o.push(x.open);x.open=true;});var t=d.innerText.replace(b.innerText,'').trim();n.forEach(function(x,i){x.open=o[i];});var done=function(){b.textContent=b.getAttribute('data-copied-label');};if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(done);}else{var a=document.createElement('textarea');a.value=t;document.body.appendChild(a);a.select();document.execCommand('copy');a.remove();done();}"><?php esc_html_e( 'Copy troubleshooting information', 'npcink-cloud-addon' ); ?></button></p>
				</div>
			</details>
			<?php self::render_generation_test_links(); ?>
			<?php
		}

		/** Opens host-owned tests and logs without executing requests on page load. */
		private static function render_generation_test_links( bool $guidance_only = false ): void {
			$pages = $GLOBALS['_registered_pages'] ?? array();
			$explorer_available = ! empty( $pages['tools_page_ai-abilities-explorer'] ) && function_exists( 'wp_get_ability' );
			$logs_available = ! empty( $pages['tools_page_ai-request-logs'] );
			$active = $explorer_available || ! empty( $pages['settings_page_ai-wp-admin'] ) || ( function_exists( 'is_plugin_active' ) && is_plugin_active( 'ai/ai.php' ) );
			if ( ! $guidance_only && Npcink_Cloud_Discoverability_Pause::is_admin_surface_paused( 'wordpress_ai_generation_tests' ) ) {
				return;
			}
			if ( ! $active ) {
				$installed = defined( 'WP_PLUGIN_DIR' ) && is_file( WP_PLUGIN_DIR . '/ai/ai.php' );
				$url = $installed ? admin_url( 'plugins.php?plugin_status=inactive' ) : admin_url( 'plugin-install.php?tab=plugin-information&plugin=ai' );
				?>
				<p class="description npcink-cloud-generation-tests-guidance" data-npcink-ai-plugin-guidance>
					<?php esc_html_e( 'Install the official WordPress AI plugin to use generation tests.', 'npcink-cloud-addon' ); ?>
					<a class="npcink-cloud-text-action" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $installed ? __( 'Activate the WordPress AI plugin', 'npcink-cloud-addon' ) : __( 'Install the WordPress AI plugin', 'npcink-cloud-addon' ) ); ?></a>
				</p>
				<?php
				return;
			}
			if ( $guidance_only ) {
				return;
			}
			$modal_tests = array();
			if ( $explorer_available ) {
				foreach ( array( 'ai/title-generation' => __( 'Test text', 'npcink-cloud-addon' ), 'ai/image-generation' => __( 'Test image', 'npcink-cloud-addon' ), 'ai/alt-text-generation' => __( 'Test vision', 'npcink-cloud-addon' ) ) as $ability => $label ) {
					if ( wp_get_ability( $ability ) ) {
						$modal_tests[ $ability ] = $label;
					}
				}
			}
			$links = array();
			if ( $logs_available ) {
				$links[] = array( 'href' => admin_url( 'tools.php?page=ai-request-logs' ), 'label' => __( 'Request log', 'npcink-cloud-addon' ) );
			}
			if ( ! $modal_tests ) {
				$links[] = array( 'href' => admin_url( 'options-general.php?page=ai-wp-admin' ), 'label' => __( 'AI settings', 'npcink-cloud-addon' ) );
			}
			$explorer_url = $explorer_available ? admin_url( 'tools.php?page=ai-abilities-explorer' ) : '';
			?>
			<details class="npcink-cloud-advanced-detail npcink-cloud-generation-tests npcink-cloud-fold npcink-cloud-fold--bottom">
				<summary><?php esc_html_e( 'Try AI features', 'npcink-cloud-addon' ); ?></summary>
				<div class="npcink-cloud-advanced-detail__body">
					<p class="description"><?php esc_html_e( 'May use credits. Cloud picks the model.', 'npcink-cloud-addon' ); ?></p>
					<p class="npcink-cloud-generation-tests__actions">
						<?php $sep = false; foreach ( $modal_tests as $ability => $label ) : ?>
							<?php if ( $sep ) : ?><span class="npcink-cloud-generation-tests__sep" aria-hidden="true"> · </span><?php endif; $sep = true; ?>
							<button type="button" class="npcink-cloud-text-action" data-npcink-gen-open="<?php echo esc_attr( $ability ); ?>"><?php echo esc_html( $label ); ?></button>
						<?php endforeach; ?>
						<?php foreach ( $links as $link ) : ?>
							<?php if ( $sep ) : ?><span class="npcink-cloud-generation-tests__sep" aria-hidden="true"> · </span><?php endif; $sep = true; ?>
							<a class="npcink-cloud-text-action" href="<?php echo esc_url( (string) $link['href'] ); ?>"><?php echo esc_html( (string) $link['label'] ); ?></a>
						<?php endforeach; ?>
					</p>
				</div>
			</details>
			<?php if ( $modal_tests ) : ?>
			<dialog id="npcink-cloud-gen-test-dialog" class="npcink-cloud-gen-test-dialog" role="dialog" aria-modal="true" aria-labelledby="npcink-cloud-gen-test-title">
				<div class="npcink-cloud-gen-test-dialog__body">
					<div class="npcink-cloud-gen-test-dialog__header"><h2 id="npcink-cloud-gen-test-title" data-npcink-gen-title></h2><button type="button" class="npcink-cloud-gen-test-dialog__close" data-npcink-gen-close aria-label="<?php esc_attr_e( 'Close', 'npcink-cloud-addon' ); ?>">×</button></div>
					<div data-npcink-gen-fields class="npcink-cloud-gen-test-dialog__fields"></div>
					<p class="npcink-cloud-gen-test-dialog__actions"><span class="npcink-cloud-gen-test-dialog__actions-main"><button type="button" class="button button-primary" data-npcink-gen-run><?php esc_html_e( 'Generate', 'npcink-cloud-addon' ); ?></button> <button type="button" class="button" data-npcink-gen-media hidden><?php esc_html_e( 'Select from media library', 'npcink-cloud-addon' ); ?></button></span><?php if ( $explorer_url ) : ?><a class="npcink-cloud-text-action npcink-cloud-gen-test-dialog__advanced" data-npcink-gen-explorer href="<?php echo esc_url( $explorer_url ); ?>"><?php esc_html_e( 'Advanced: Open Ability Explorer', 'npcink-cloud-addon' ); ?></a><?php endif; ?></p>
					<p class="npcink-cloud-gen-test-dialog__status" data-npcink-gen-status hidden></p>
					<div class="npcink-cloud-gen-test-dialog__result" data-npcink-gen-result hidden></div>
				</div>
			</dialog>
			<?php endif; ?>
			<?php
		}

		/**
		 * Shows cached configuration evidence separately from connectivity.
		 *
		 * @param bool $attention_only Omit healthy rows and technical reason codes.
		 * @return void
		 */
		private static function render_capability_diagnostics( bool $attention_only = false ): void {
			$snapshot = Npcink_Cloud_Entitlement_Summary::get_wordpress_ai_capabilities();
			$labels = array(
				'text_generation' => __( 'Write text', 'npcink-cloud-addon' ),
				'image_generation' => __( 'Create images', 'npcink-cloud-addon' ),
				'vision' => __( 'Understand images', 'npcink-cloud-addon' ),
			);
			$words = array(
				'configured' => __( 'Configured', 'npcink-cloud-addon' ),
				'unavailable' => __( 'Not available right now', 'npcink-cloud-addon' ),
			);
			if ( $attention_only ) {
				$all_configured = ! array_filter( $snapshot['capabilities'], static function ( $item ) { return 'configured' !== $item['state']; } );
				if ( $all_configured ) {
					echo '<p class="description">' . esc_html__( 'Feature configuration is complete. Generation has not been tested here.', 'npcink-cloud-addon' ) . '</p>';
					return;
				}
				echo '<dl class="npcink-cloud-kv npcink-cloud-capability-attention">';
			}
			foreach ( $labels as $key => $label ) {
				$item = $snapshot['capabilities'][ $key ];
				if ( $attention_only && 'configured' === $item['state'] ) { continue; }
				$word = $words[ $item['state'] ] ?? __( 'Check again to refresh', 'npcink-cloud-addon' );
				// Keep Cloud's short reason code for support; no prose jargon by default.
				$code = $attention_only || 'configured' === $item['state'] ? '' : sanitize_key( (string) $item['reason_code'] );
				self::render_diagnostic_row( $label, $word, $code );
			}
			if ( $attention_only ) { echo '</dl>'; }
		}

		/**
		 * Renders one diagnostics row.
		 *
		 * @param string $label Row label.
		 * @param string $status Row status.
		 * @param string $detail Optional short code shown after the status.
		 * @return void
		 */
		private static function render_diagnostic_row( string $label, string $status, string $detail = '' ): void {
			?>
			<div class="npcink-cloud-kv__row"><dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( self::format_empty( $status ) ); ?><?php if ( '' !== $detail ) : ?> <code><?php echo esc_html( $detail ); ?></code><?php endif; ?></dd></div>
			<?php
		}

		/**
		 * Renders the explicit manual readiness test action.
		 *
		 * @return void
		 */
		private static function render_manual_readiness_test_form(): void {
			?>
			<form class="npcink-cloud-verify-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_RUN_MANUAL_READINESS_TEST ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_RUN_MANUAL_READINESS_TEST ); ?>" />
				<button type="submit" class="button button-secondary"><?php esc_html_e( 'Check connection and account access', 'npcink-cloud-addon' ); ?></button>
			</form>
			<?php
		}

		/**
		 * Formats the bounded readiness status.
		 *
		 * @param array<string,mixed> $readiness Readiness result.
		 * @return string
		 */
		private static function format_readiness_status( array $readiness ): string {
			if ( empty( $readiness ) ) {
				return __( 'not run', 'npcink-cloud-addon' );
			}

			return self::format_readiness_token( (string) ( $readiness['bounded_status'] ?? $readiness['status'] ?? 'unavailable' ) );
		}

		/**
		 * Formats a bounded readiness token without exposing arbitrary upstream text.
		 *
		 * @param string $token Bounded status, owner, or next-action token.
		 * @return string
		 */
		private static function format_readiness_token( string $token ): string {
			$token = sanitize_key( $token );
			switch ( $token ) {
			case 'ready':
				return __( 'Ready', 'npcink-cloud-addon' );
			case 'failed':
				return __( 'Failed', 'npcink-cloud-addon' );
			case 'not_configured':
				return __( 'Not configured', 'npcink-cloud-addon' );
			case 'partial':
				return __( 'Partial', 'npcink-cloud-addon' );
			case 'not_run':
				return __( 'not run', 'npcink-cloud-addon' );
			case 'cloud_addon':
				return __( 'Cloud Addon', 'npcink-cloud-addon' );
			case 'cloud':
				return __( 'Cloud', 'npcink-cloud-addon' );
			case 'operator':
				return __( 'Operator', 'npcink-cloud-addon' );
			case 'continue':
				return __( 'continue', 'npcink-cloud-addon' );
			case 'retry_test':
				return __( 'Retry', 'npcink-cloud-addon' );
			case 'check_cloud_status':
				return __( 'Check Cloud status', 'npcink-cloud-addon' );
			case 'open_settings':
				return __( 'Open settings', 'npcink-cloud-addon' );
			case 'activate_site':
				return __( 'Open Npcink Cloud', 'npcink-cloud-addon' );
			case 'unavailable':
			default:
				return __( 'unavailable', 'npcink-cloud-addon' );
		}
		}

		/**
		 * Formats the bounded readiness owner and next action.
		 *
		 * @param array<string,mixed> $readiness Readiness result.
		 * @return string
		 */
		public static function format_readiness_detail( array $readiness ): string {
			if ( empty( $readiness ) ) {
				return __( 'Use Run readiness test to execute the liveness and signed-read checks.', 'npcink-cloud-addon' );
			}

			$owner_token = sanitize_key( (string) ( $readiness['owner_label'] ?? 'cloud_addon' ) );
			$next_action_token = sanitize_key( (string) ( $readiness['next_safe_action'] ?? $readiness['next_action'] ?? 'retry_test' ) );
			$owner = self::format_readiness_token( $owner_token );
			$next_action = self::format_readiness_token( $next_action_token );
			$blocked = sanitize_text_field( (string) ( $readiness['blocked_reason'] ?? '' ) );
			$status = sanitize_key( (string) ( $readiness['bounded_status'] ?? $readiness['status'] ?? '' ) );

			if ( 'ready' === $status && 'continue' === $next_action_token && '' === $blocked ) {
				return __( 'All checks passed. No action is needed.', 'npcink-cloud-addon' );
			}

			if ( '' !== $blocked ) {
				return sprintf(
					/* translators: 1: next action label or link, 2: owner label, 3: blocked reason. */
					__( 'The readiness check did not pass. Next step: %1$s (handled by %2$s). Reason: %3$s', 'npcink-cloud-addon' ),
					$next_action,
					$owner,
					$blocked
				);
			}

			return sprintf(
				/* translators: 1: next action label or link, 2: owner label. */
				__( 'Next step: %1$s (handled by %2$s).', 'npcink-cloud-addon' ),
				$next_action,
				$owner
			);
		}
		/**
		 * Allowed tags for inline repair links in checks / readiness copy.
		 *
		 * @return array<string,array<string,bool>>
		 */
		private static function allowed_inline_action_html(): array {
			return array(
				'a' => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
					'class'  => true,
				),
			);
		}

		/**
		 * Formats readiness detail with clickable next-step links.
		 *
		 * @param array<string,mixed> $readiness Readiness result.
		 * @param array<string,mixed> $settings Stored settings for Portal URL.
		 * @return string Escaped HTML (safe for wp_kses with allowed_inline_action_html).
		 */
		public static function format_readiness_detail_markup( array $readiness, array $settings = array() ): string {
			if ( empty( $readiness ) ) {
				return esc_html__( 'Use Run readiness test to execute the liveness and signed-read checks.', 'npcink-cloud-addon' );
			}

			$owner_token = sanitize_key( (string) ( $readiness['owner_label'] ?? 'cloud_addon' ) );
			$next_action_token = sanitize_key( (string) ( $readiness['next_safe_action'] ?? $readiness['next_action'] ?? 'retry_test' ) );
			$owner = self::format_readiness_token( $owner_token );
			$blocked = sanitize_text_field( (string) ( $readiness['blocked_reason'] ?? '' ) );
			$status = sanitize_key( (string) ( $readiness['bounded_status'] ?? $readiness['status'] ?? '' ) );

			if ( 'ready' === $status && 'continue' === $next_action_token && '' === $blocked ) {
				return esc_html__( 'All checks passed. No action is needed.', 'npcink-cloud-addon' );
			}

			$portal_url = untrailingslashit( Npcink_Cloud_Addon_Settings::get_effective_base_url( $settings ) ) . '/portal';
			if ( 'retry_test' === $next_action_token ) {
				$action_markup = '<a href="#npcink-cloud-run-readiness-test">' . esc_html__( 'Retry', 'npcink-cloud-addon' ) . '</a>';
			} elseif ( 'activate_site' === $next_action_token ) {
				$action_markup = '<a href="#npcink-cloud-checks-actions">' . esc_html__( 'Reconnect', 'npcink-cloud-addon' ) . '</a>';
			} elseif ( 'open_settings' === $next_action_token ) {
				$action_markup = '<a href="' . esc_url( self::tab_url( 'connection' ) ) . '">' . esc_html__( 'Open Connection', 'npcink-cloud-addon' ) . '</a>';
			} elseif ( 'check_cloud_status' === $next_action_token ) {
				$action_markup = '<a href="' . esc_url( $portal_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Check Cloud status', 'npcink-cloud-addon' ) . '</a>';
			} else {
				$action_markup = esc_html( self::format_readiness_token( $next_action_token ) );
			}

			if ( '' !== $blocked ) {
				return sprintf(
					/* translators: 1: next action label or link, 2: owner label, 3: blocked reason. */
					__( 'The readiness check did not pass. Next step: %1$s (handled by %2$s). Reason: %3$s', 'npcink-cloud-addon' ),
					$action_markup,
					esc_html( $owner ),
					esc_html( $blocked )
				);
			}

			return sprintf(
				/* translators: 1: next action label or link, 2: owner label. */
				__( 'Next step: %1$s (handled by %2$s).', 'npcink-cloud-addon' ),
				$action_markup,
				esc_html( $owner )
			);
		}

		/**
		 * Renders the default Cloud authorization entry.
		 *
		 * @param array<string,mixed> $settings Stored settings.
		 * @param array<string,mixed> $state Credential state.
		 * @return void
		 */
		private static function render_cloud_authorization_panel( array $settings, array $state ): void {
			$base_url = Npcink_Cloud_Addon_Settings::get_effective_base_url( $settings );
			?>
			<?php $configured = ! empty( $state['configured'] ); ?>
			<div class="card npcink-cloud-card">
				<?php if ( $configured ) : ?>
					<?php self::render_status_line( (string) ( $state['label'] ?? '' ), 'error' === (string) ( $state['severity'] ?? '' ) ? 'bad' : 'warn' ); ?>
					<?php self::render_connection_actions( $settings, false ); ?>
					<p class="description"><?php echo esc_html( (string) ( $state['message'] ?? '' ) ); ?></p>
				<?php else : ?>
					<?php self::render_status_line( __( 'This site is not connected yet.', 'npcink-cloud-addon' ), 'muted' ); ?>
					<div class="npcink-cloud-connect-actions">
						<?php self::render_authorization_form( __( 'Add this site in Npcink Cloud', 'npcink-cloud-addon' ), 'button button-primary button-hero' ); ?>
					</div>
					<p class="description"><?php esc_html_e( 'You will go to Npcink Cloud to confirm, then come back here automatically.', 'npcink-cloud-addon' ); ?></p>
				<?php endif; ?>
			</div>
			<details class="npcink-cloud-connect-more npcink-cloud-fold" aria-label="<?php esc_attr_e( 'Connection context', 'npcink-cloud-addon' ); ?>">
				<summary><?php esc_html_e( 'More information', 'npcink-cloud-addon' ); ?></summary>
				<?php if ( $configured ) : ?>
					<p class="description"><?php esc_html_e( 'Last checked', 'npcink-cloud-addon' ); ?><?php esc_html_e( ': ', 'npcink-cloud-addon' ); ?><?php echo esc_html( self::format_datetime_value( (string) ( $settings['verified_at'] ?? '' ), __( 'Never', 'npcink-cloud-addon' ) ) ); ?></p>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'This site', 'npcink-cloud-addon' ); ?><?php esc_html_e( ': ', 'npcink-cloud-addon' ); ?><?php echo esc_html( home_url( '/' ) ); ?></p>
				<p class="description"><?php esc_html_e( 'Service address', 'npcink-cloud-addon' ); ?><?php esc_html_e( ': ', 'npcink-cloud-addon' ); ?><code><?php echo esc_html( $base_url ); ?></code></p>
				<p class="description"><?php esc_html_e( 'Once connected, AI features turn on automatically. You can change them in Overview at any time.', 'npcink-cloud-addon' ); ?></p>
				<p class="description"><?php esc_html_e( 'Free credits belong to the account you choose when connecting, not to this site. To switch to another account later, follow the steps shown in Npcink Cloud.', 'npcink-cloud-addon' ); ?></p>
				<p class="description"><a href="<?php echo esc_url( self::privacy_policy_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Review Cloud privacy and data retention information', 'npcink-cloud-addon' ); ?></a></p>
				<?php if ( $configured && '' !== (string) ( $state['last_verification_error'] ?? '' ) ) : ?>
					<p class="description"><?php esc_html_e( 'Details for support', 'npcink-cloud-addon' ); ?><?php esc_html_e( ': ', 'npcink-cloud-addon' ); ?><code><?php echo esc_html( Npcink_Cloud_Settings_Actions::bound_admin_error_detail( (string) $state['last_verification_error'] ) ); ?></code></p>
				<?php elseif ( $configured ) : ?>
					<?php self::render_reverify_form( $settings, 'activation_required' === (string) ( $state['code'] ?? '' ) ? __( 'Check activation again', 'npcink-cloud-addon' ) : __( 'Check again', 'npcink-cloud-addon' ) ); ?>
				<?php endif; ?>
			</details>
			<details class="npcink-cloud-endpoint-advanced npcink-cloud-fold npcink-cloud-fold--bottom">
				<summary>
					<span><?php esc_html_e( 'Advanced settings', 'npcink-cloud-addon' ); ?></span>
					<small><?php esc_html_e( 'Usually not needed', 'npcink-cloud-addon' ); ?></small>
				</summary>
				<div class="npcink-cloud-endpoint-advanced__body">
					<?php if ( self::should_show_unverified_advanced_tab( $state ) ) : ?>
						<p><a href="<?php echo esc_url( self::tab_url( 'connection' ) ); ?>"><?php esc_html_e( 'Change account, disconnect, or connect manually', 'npcink-cloud-addon' ); ?></a></p>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_START_CUSTOM_AUTH ); ?>
						<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_START_CUSTOM_AUTH ); ?>" />
						<label for="npcink-cloud-self-hosted-base-url"><?php esc_html_e( 'Service address', 'npcink-cloud-addon' ); ?></label>
						<div class="npcink-cloud-endpoint-advanced__controls">
							<input
								type="url"
								class="regular-text code"
								id="npcink-cloud-self-hosted-base-url"
								name="self_hosted_base_url"
								value="<?php echo esc_attr( $base_url ); ?>"
								placeholder="<?php echo esc_attr( Npcink_Cloud_Addon_Settings::get_default_base_url() ); ?>"
								required
							/>
							<button type="submit" class="button button-secondary" formtarget="_blank"><?php esc_html_e( 'Authorize with this endpoint', 'npcink-cloud-addon' ); ?></button>
						</div>
					</form>
					<p class="description"><?php esc_html_e( 'For compatible Npcink Cloud deployments only. Cloud still owns site activation and key issuance.', 'npcink-cloud-addon' ); ?></p>
					<p class="description"><?php esc_html_e( 'This does not manage Cloud sites, keys, billing, models, router, workflows, or runtime policy.', 'npcink-cloud-addon' ); ?></p>
				</div>
			</details>
			<?php
		}

		/**
		 * Renders a click-time authorization form so the short-lived state is fresh.
		 *
		 * @param string $label Button label.
		 * @param string $class_name Button classes.
		 * @return void
		 */
		private static function render_authorization_form( string $label, string $class_name ): void {
			?>
			<form class="npcink-cloud-authorization-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_START_AUTH ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_START_AUTH ); ?>" />
				<button type="submit" class="<?php echo esc_attr( $class_name ); ?>"><?php echo esc_html( $label ); ?></button>
			</form>
			<?php
		}

		/**
		 * Renders Site Knowledge connector status and manual refresh transport.
		 *
		 * @param array<string,mixed> $site_knowledge Site Knowledge bridge status.
		 * @param array<string,mixed> $settings Stored settings.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @return void
		 */
		private static function render_site_knowledge_summary( array $site_knowledge, array $settings, bool $is_verified ): void {
			if ( ! $is_verified ) {
				?>
				<p class="npcink-cloud-empty"><?php esc_html_e( 'Site Knowledge delivery starts after the connector verifies successfully.', 'npcink-cloud-addon' ); ?></p>
				<?php
				return;
			}

			$base_url = untrailingslashit( Npcink_Cloud_Addon_Settings::get_effective_base_url( $settings ) );
			$site_id = trim( (string) ( $settings['site_id'] ?? '' ) );
			$cloud_site_knowledge_url = $base_url . '/portal';
			if ( '' !== $site_id ) {
				$cloud_site_knowledge_url .= '/sites/' . rawurlencode( $site_id ) . '#site-knowledge';
			}
			$delivery_enabled = ! empty( $site_knowledge['delivery_enabled'] );
			$last_delivery_error = (string) ( $site_knowledge['last_delivery_error'] ?? '' );
			$media_removal_blocked = self::is_media_removal_blocked( $site_knowledge );
			$status_summary = $delivery_enabled ? Npcink_Cloud_Site_Knowledge_Runtime_Bridge::get_cached_status_summary() : array();
			$cloud_status_current = ! empty( $status_summary['available'] ) && empty( $status_summary['stale'] );
			$cloud_usage = $delivery_enabled
				? self::get_site_knowledge_usage_projection( $status_summary )
				: self::get_site_knowledge_usage_projection( array() );
			$quota_skipped_count = absint( $status_summary['skipped_due_to_quota'] ?? 0 );
			$buffer_count = absint( $site_knowledge['buffer_count'] ?? 0 );
			$maintenance_active = ! empty( $site_knowledge['maintenance_active'] );
			$dropped_count = absint( $site_knowledge['dropped_count'] ?? 0 );
			$recovery_in_progress = self::is_site_knowledge_recovery_in_progress( $site_knowledge );
			$local_delivery_needs_attention = ! $recovery_in_progress && ( ! empty( $site_knowledge['wp_cron_disabled'] )
				|| ! empty( $site_knowledge['reconcile_overdue'] )
				|| 0 < $dropped_count
				|| '' !== $last_delivery_error
				|| '' !== (string) ( $site_knowledge['last_error_code'] ?? '' ) );
			$capacity_needs_attention = $quota_skipped_count > 0 || ( $cloud_status_current && in_array( $cloud_usage['severity'], array( 'warning', 'error' ), true ) );
			$progress = $delivery_enabled && $maintenance_active && ! empty( $site_knowledge['manual_delivery'] )
				&& empty( $site_knowledge['wp_cron_disabled'] ) && empty( $site_knowledge['reconcile_overdue'] )
				? Npcink_Cloud_Site_Knowledge_Admin_Projection::delivery_progress( $site_knowledge ) : array();
			if ( $progress && 'retrying' === $site_knowledge['maintenance_status'] && 'full_index_delivery_retry_scheduled' === ( $site_knowledge['last_error_code'] ?? '' ) && ! $media_removal_blocked ) {
				$local_delivery_needs_attention = false;
			}
			// Coverage gaps are not execution evidence (an excluded item can be absent).
			$update_in_progress = $maintenance_active || $buffer_count > 0;
			if ( $local_delivery_needs_attention || $capacity_needs_attention ) {
				$badge_class = 'pending';
				$badge_label = __( 'Needs attention', 'npcink-cloud-addon' );
			} elseif ( $update_in_progress ) {
				$badge_class = 'info';
				$badge_label = $maintenance_active && 'delivering' === (string) ( $site_knowledge['maintenance_status'] ?? '' )
					? __( 'Sending public content to Cloud. No action is needed.', 'npcink-cloud-addon' )
					: __( 'Content changes are waiting to be sent automatically.', 'npcink-cloud-addon' );
			} else {
				$badge_class = 'muted';
				$badge_label = __( 'Automatic content updates are enabled.', 'npcink-cloud-addon' );
			}
			// The initial full-index manifest is the bootstrap for existing
			// content; offer it once, while the index has never been built.
			$show_start_indexing = $delivery_enabled
				&& $cloud_status_current
				&& ! $update_in_progress
				&& ! $local_delivery_needs_attention
				&& ! $capacity_needs_attention
				&& 0 === absint( $status_summary['indexed_documents'] ?? 0 );
			if ( $show_start_indexing ) {
				$badge_class = 'muted';
				$badge_label = __( 'Ready to index', 'npcink-cloud-addon' );
			}
			?>
			<?php
			$scope_hint = __( 'AI can reference your public posts and pages. WordPress content and search engine settings are not changed.', 'npcink-cloud-addon' );
			// Only a recorded failure offers recovery; active delivery uses the status badge.
			$sync_busy = $recovery_in_progress
				|| ( $update_in_progress && ! $local_delivery_needs_attention && ! $capacity_needs_attention );
			$show_sync_action = $delivery_enabled && ! $show_start_indexing && ! $sync_busy && $local_delivery_needs_attention && ! $media_removal_blocked;
			?>
			<section id="npcink-cloud-site-knowledge" class="npcink-cloud-site-knowledge-summary" aria-labelledby="npcink-cloud-site-knowledge-status-title">
						<div class="npcink-cloud-knowledge-status-line">
						<?php if ( $delivery_enabled && ( ! $progress || $local_delivery_needs_attention || $capacity_needs_attention ) ) : ?><p class="npcink-cloud-knowledge-state"><span class="npcink-cloud-badge npcink-cloud-badge--<?php echo esc_attr( $badge_class ); ?>"><?php echo esc_html( $badge_label ); ?></span></p><?php endif; ?>
						<?php $delivery_time = self::format_delivery_time( (string) ( $site_knowledge['last_delivery_at'] ?? '' ) ); ?>
						<div class="npcink-cloud-site-knowledge-summary__meta"<?php echo $delivery_time ? '' : ' hidden'; ?>>
							<span hidden data-npcink-site-knowledge-waiting></span>
							<span hidden data-npcink-site-knowledge-meta-sep aria-hidden="true"> · </span>
							<?php if ( $delivery_time ) : ?>
								<details class="npcink-cloud-delivery-time" data-npcink-site-knowledge-last-updated>
									<summary><span><?php echo esc_html( sprintf(
										/* translators: %s: abbreviated site-local content-send time, not indexing completion; expand for the full time. */
										__( 'Last sent to Cloud: %s', 'npcink-cloud-addon' ),
										$delivery_time['label']
									) ); ?></span></summary>
									<time datetime="<?php echo esc_attr( $delivery_time['iso'] ); ?>"><?php echo esc_html( $delivery_time['full'] ); ?></time>
								</details>
							<?php endif; ?>
						</div>
						</div>
						<?php if ( $local_delivery_needs_attention ) : ?>
							<?php if ( $media_removal_blocked ) : ?>
								<p class="description npcink-cloud-site-knowledge-summary__detail"><?php esc_html_e( 'Image removal could not be confirmed. WordPress has no self-service recovery for this issue; Cloud support needs to investigate.', 'npcink-cloud-addon' ); ?></p>
								<?php self::render_media_removal_support( $settings ); ?>
							<?php elseif ( 0 < $dropped_count ) : ?>
								<p class="description npcink-cloud-site-knowledge-summary__detail"><?php echo esc_html( sprintf(
									/* translators: %d: number of dropped content updates. */
									$delivery_enabled ? __( '%d content updates could not be delivered and were dropped. Click Update knowledge base to resend them.', 'npcink-cloud-addon' ) :
									/* translators: %d: number of dropped content updates while delivery is off. */
									__( '%d content updates could not be delivered and were dropped. Turn on Site Knowledge, then click Update knowledge base to resend them.', 'npcink-cloud-addon' ),
									$dropped_count
								) ); ?></p>
								<p class="npcink-cloud-site-knowledge-summary__support"><a href="<?php echo esc_url( self::tab_url( 'checks' ) . '#npcink-cloud-sk-delivery' ); ?>"><?php esc_html_e( 'View delivery detail', 'npcink-cloud-addon' ); ?></a></p>
							<?php elseif ( ! empty( $site_knowledge['reconcile_overdue'] ) || ! empty( $site_knowledge['wp_cron_disabled'] ) ) : ?>
								<p class="description npcink-cloud-site-knowledge-summary__detail"><?php esc_html_e( 'Automatic updates are delayed, so new content may be missing from AI references. Open Checks for help.', 'npcink-cloud-addon' ); ?></p>
								<p class="npcink-cloud-site-knowledge-summary__support"><a href="<?php echo esc_url( self::tab_url( 'checks' ) . '#npcink-cloud-sk-delivery' ); ?>"><?php esc_html_e( 'View checks', 'npcink-cloud-addon' ); ?></a></p>
							<?php else : ?>
								<p class="description npcink-cloud-site-knowledge-summary__detail"><?php echo esc_html( $delivery_enabled ? __( 'Click Update knowledge base to resend public content. If delivery fails again, open delivery details and send the troubleshooting information to your site administrator.', 'npcink-cloud-addon' ) : __( 'Site Knowledge is off.', 'npcink-cloud-addon' ) ); ?></p>
								<p class="npcink-cloud-site-knowledge-summary__support"><a href="<?php echo esc_url( self::tab_url( 'checks' ) . '#npcink-cloud-sk-delivery' ); ?>"><?php esc_html_e( 'View delivery detail', 'npcink-cloud-addon' ); ?></a></p>
							<?php endif; ?>
						<?php elseif ( $capacity_needs_attention ) : ?>
							<p class="description npcink-cloud-site-knowledge-summary__detail"><?php echo $quota_skipped_count > 0 ? esc_html( sprintf(
								/* translators: %d: content count skipped by Cloud quota. */
								__( '%d public items were not included. Review the plan details in Cloud.', 'npcink-cloud-addon' ),
								$quota_skipped_count
							) ) : esc_html( 'error' === $cloud_usage['severity'] ? __( 'Knowledge base capacity is full. New content may not be included.', 'npcink-cloud-addon' ) : __( 'Knowledge base capacity is almost full. Review capacity in Cloud.', 'npcink-cloud-addon' ) ); ?>
								<a href="<?php echo esc_url( $cloud_site_knowledge_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Npcink Cloud', 'npcink-cloud-addon' ); ?></a>
							</p>
						<?php elseif ( $recovery_in_progress && ! $progress ) : ?>
							<p class="description npcink-cloud-site-knowledge-summary__detail"><?php esc_html_e( 'Public content is being re-sent to Cloud. The warning will clear when delivery finishes.', 'npcink-cloud-addon' ); ?></p>
						<?php endif; ?>
						<?php if ( $progress && ! $local_delivery_needs_attention && ! $capacity_needs_attention ) : ?>
						<div class="npcink-delivery" data-npcink-delivery role="status" aria-atomic="true">
							<div><strong><?php echo esc_html( $progress['label'] ); ?></strong><span aria-hidden="true"><?php echo (int) $progress['percent']; ?>%</span></div>
							<progress max="100" value="<?php echo (int) $progress['percent']; ?>" aria-label="<?php echo esc_attr( $progress['label'] ); ?>"></progress>
							<p class="description"><?php echo esc_html( $progress['note'] ); ?></p>
						</div>
						<?php endif; ?>
						<?php if ( $show_start_indexing ) : ?>
						<div class="npcink-cloud-site-knowledge-summary__action">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_MANAGE_SITE_KNOWLEDGE_INDEX ); ?>
								<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_MANAGE_SITE_KNOWLEDGE_INDEX ); ?>" />
								<input type="hidden" name="site_knowledge_index_action" value="start" />
								<?php
								$copy = Npcink_Cloud_Site_Knowledge_Admin_Projection::start_copy();
								$choices = Npcink_Cloud_Site_Knowledge_Admin_Projection::first_choices();
								if ( $choices ) : ?>
								<label class="npcink-first-source"><?php echo esc_html( $copy['label'] ); ?>
									<select name="site_knowledge_first">
										<option value=""><?php echo esc_html( $copy['default'] ); ?></option>
										<?php foreach ( $choices as $id => $title ) : ?><option value="<?php echo (int) $id; ?>"><?php echo esc_html( $title ); ?></option><?php endforeach; ?>
									</select>
								</label>
								<?php endif; ?>
								<button type="submit" class="button button-primary"><?php esc_html_e( 'Start indexing', 'npcink-cloud-addon' ); ?></button>
							</form>
							<p class="description"><?php echo esc_html( $copy['help'] ); ?></p>
						</div>
						<?php endif; ?>


							<div class="npcink-cloud-summary__actions">
								<?php if ( $show_sync_action ) : ?>

										<form class="npcink-cloud-verify-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
											<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE ); ?>
											<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE ); ?>" />
											<button type="submit" class="button button-secondary npcink-cloud-primary-action"><?php esc_html_e( 'Update knowledge base', 'npcink-cloud-addon' ); ?></button>
										</form>
								<?php endif; ?>
								<?php if ( $delivery_enabled ) : ?>
								<a
									class="npcink-cloud-knowledge-link"
									href="<?php echo esc_url( $cloud_site_knowledge_url ); ?>"
									target="_blank"
									rel="noopener noreferrer"
									title="<?php echo esc_attr( $scope_hint ); ?>"
								><?php esc_html_e( 'View knowledge base in Cloud', 'npcink-cloud-addon' ); ?></a>
								<?php endif; ?>
								<?php $sources = Npcink_Cloud_Site_Knowledge_Change_Bridge::source_lifecycle_summary()['items']; $excluded_count = count( array_filter( $sources, static function ( $item ) { return 'excluded' === $item['state']; } ) ); $pending_count = count( $sources ) - $excluded_count; ?>
								<a class="npcink-cloud-source-entry" href="<?php echo esc_url( self::source_selection_url() ); ?>"><?php esc_html_e( 'Manage excluded content', 'npcink-cloud-addon' ); ?><?php echo esc_html( sprintf( /* translators: %d: confirmed excluded content count. */ __( ' · %d excluded', 'npcink-cloud-addon' ), $excluded_count ) ); ?><?php if ( $pending_count ) { echo esc_html( sprintf( /* translators: %d: content exclusions or restores awaiting confirmation. */ __( ' · %d pending', 'npcink-cloud-addon' ), $pending_count ) ); } ?></a>
							</div>
						<?php if ( $delivery_enabled ) : ?>
							<p hidden data-npcink-site-knowledge-read-status role="status"></p>
							<button hidden type="button" class="button button-secondary" data-npcink-site-knowledge-status-retry><?php esc_html_e( 'Retry reading usage', 'npcink-cloud-addon' ); ?></button>
							<details hidden data-npcink-site-knowledge-read-diagnostics><summary><?php esc_html_e( 'Usage read details', 'npcink-cloud-addon' ); ?></summary><code></code></details>
						<?php endif; ?>
					</section>
				<?php if ( ! $delivery_enabled ) : ?>
					<p class="description npcink-cloud-site-knowledge-disabled-note"><?php esc_html_e( 'Site Knowledge is off.', 'npcink-cloud-addon' ); ?></p>
						<?php if ( $local_delivery_needs_attention ) : ?>
							<p><a href="<?php echo esc_url( self::tab_url( 'checks' ) . '#npcink-cloud-sk-delivery' ); ?>"><?php esc_html_e( 'View checks', 'npcink-cloud-addon' ); ?></a></p>
						<?php endif; ?>
					<?php
					return;
					endif;
					?>
					<span hidden data-npcink-site-knowledge-refresh data-npcink-site-knowledge-state="<?php echo esc_attr( (string) ( $cloud_usage['state'] ?? 'not_refreshed' ) ); ?>"></span>
		<?php
		}

		/** Local content-selection subpage; no additional top-level tab or Cloud reads. */
		private static function source_selection_url( bool $excluded = false, string $search = '', int $page = 1, int $category = 0, int $tag = 0 ): string {
			return add_query_arg( array( 'view' => $excluded ? 'knowledge_excluded' : 'knowledge_search', 'source_search' => rawurlencode( $search ), 'source_page' => $page, 'source_category' => $category, 'source_tag' => $tag ), self::tab_url( 'permissions' ) );
		}

		/** Search is text, unlike the slug-only navigation arguments. */
		private static function source_search_from_request(): string {
			$value = $GLOBALS['_GET']['source_search'] ?? '';
			return is_string( $value ) && strlen( $value ) <= 640 ? sanitize_text_field( wp_unslash( $value ) ) : '';
		}

		/** Native taxonomy choices, shared only by this local search form. */
		private static function render_source_term_filter( string $taxonomy, int $selected ): void {
			$name = 'category' === $taxonomy ? 'source_category' : 'source_tag';
			$terms = function_exists( 'get_terms' ) ? get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'name' ) ) : array();
			?>
			<label><?php echo esc_html( 'category' === $taxonomy ? __( 'Category', 'npcink-cloud-addon' ) : __( 'Tag', 'npcink-cloud-addon' ) ); ?>
			<select name="<?php echo esc_attr( $name ); ?>"><option value="0"><?php echo esc_html( 'category' === $taxonomy ? __( 'All categories', 'npcink-cloud-addon' ) : __( 'All tags', 'npcink-cloud-addon' ) ); ?></option>
			<?php if ( ! is_wp_error( $terms ) ) : foreach ( $terms as $term ) : ?>
				<option value="<?php echo esc_attr( (string) $term->term_id ); ?>"<?php echo $selected === (int) $term->term_id ? ' selected' : ''; ?>><?php echo esc_html( $term->name ); ?></option>
			<?php endforeach; endif; ?>
			</select></label>
			<?php
		}

		/** Bounded search and excluded-content list, with scoped server-side actions. */
		private static function render_source_delivery_utility(): void {
			if ( ! current_user_can( 'manage_options' ) ) { return; }
			$excluded = 'knowledge_excluded' === self::request_query_arg( 'view' );
			$search = self::source_search_from_request();
			$page = max( 1, min( 10000, (int) self::request_query_arg( 'source_page' ) ) );
			$summary = Npcink_Cloud_Site_Knowledge_Change_Bridge::source_lifecycle_summary();
			$excluded_count = count( array_filter( $summary['items'], static function ( $item ) { return 'excluded' === $item['state']; } ) );
			$pending_count = count( $summary['items'] ) - $excluded_count;
			$category = max( 0, (int) self::request_query_arg( 'source_category' ) );
			$tag = max( 0, (int) self::request_query_arg( 'source_tag' ) );
			$result = Npcink_Cloud_Site_Knowledge_Admin_Projection::source_selection_page( $search, $page, $excluded, $category, $tag );
			$action = $excluded ? 'restore' : 'exclude';
			?>
			<section class="npcink-cloud-section npcink-cloud-tab-panel npcink-cloud-source-manager" aria-labelledby="npcink-cloud-source-title">
				<p class="npcink-cloud-back-link"><a href="<?php echo esc_url( self::tab_url( 'permissions' ) . '#npcink-cloud-site-knowledge' ); ?>">&larr; <?php esc_html_e( 'Back to Overview', 'npcink-cloud-addon' ); ?></a></p>
				<h2 id="npcink-cloud-source-title"><?php esc_html_e( 'Manage excluded content', 'npcink-cloud-addon' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Excluded content is removed from the Cloud knowledge base and no longer sent automatically. Your WordPress content stays unchanged.', 'npcink-cloud-addon' ); ?></p>
				<nav class="npcink-cloud-source-tabs" aria-label="<?php esc_attr_e( 'Knowledge content views', 'npcink-cloud-addon' ); ?>">
					<a href="<?php echo esc_url( self::source_selection_url( false, $search, 1, $category, $tag ) ); ?>"<?php echo ! $excluded ? ' aria-current="page"' : ''; ?>><?php esc_html_e( 'Search content', 'npcink-cloud-addon' ); ?></a>
					<a href="<?php echo esc_url( self::source_selection_url( true, $search, 1, $category, $tag ) ); ?>"<?php echo $excluded ? ' aria-current="page"' : ''; ?>><?php echo esc_html( sprintf( /* translators: %d: number of confirmed excluded content items. */ __( 'Excluded (%d)', 'npcink-cloud-addon' ), $excluded_count ) ); ?><?php if ( $pending_count ) { echo esc_html( sprintf( /* translators: %d: content exclusions or restores awaiting confirmation. */ __( ' · %d pending', 'npcink-cloud-addon' ), $pending_count ) ); } ?></a>
				</nav>
				<?php if ( ! $excluded ) : ?>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="npcink-cloud-source-search" role="search">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" /><input type="hidden" name="tab" value="permissions" /><input type="hidden" name="view" value="knowledge_search" />
					<label for="npcink-cloud-source-search"><?php esc_html_e( 'Search public content', 'npcink-cloud-addon' ); ?></label>
					<div><input type="search" id="npcink-cloud-source-search" name="source_search" maxlength="160" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Enter a content name or #ID', 'npcink-cloud-addon' ); ?>" /><button type="submit" class="button button-secondary"><?php esc_html_e( 'Search', 'npcink-cloud-addon' ); ?></button></div>
					<details class="npcink-cloud-source-filters"<?php echo $category || $tag ? ' open' : ''; ?>>
						<summary><?php echo esc_html( $category || $tag ? __( 'Filters active', 'npcink-cloud-addon' ) : __( 'Filters', 'npcink-cloud-addon' ) ); ?></summary>
						<p class="description"><?php esc_html_e( 'Category and tag filters apply to posts only.', 'npcink-cloud-addon' ); ?></p>
						<div class="npcink-cloud-source-filter-fields"><?php self::render_source_term_filter( 'category', $category ); self::render_source_term_filter( 'post_tag', $tag ); ?></div>
						<p><a href="<?php echo esc_url( self::source_selection_url( false, $search ) ); ?>"><?php esc_html_e( 'Clear filters', 'npcink-cloud-addon' ); ?></a></p>
					</details>
				</form>
				<?php else : ?>
				<?php if ( ! Npcink_Cloud_Site_Knowledge_Change_Bridge::is_enabled() ) : ?><p><?php esc_html_e( 'Enable Site Knowledge on Overview before restoring content.', 'npcink-cloud-addon' ); ?></p><?php endif; ?>
				<p class="description"><?php esc_html_e( 'Includes content being excluded or restored. Automatic delivery stays paused until the result is confirmed.', 'npcink-cloud-addon' ); ?></p>
				<?php endif; ?>
				<?php if ( empty( $result['items'] ) ) : ?>
					<p class="npcink-cloud-source-empty"><?php echo esc_html( $excluded ? __( 'No excluded content.', 'npcink-cloud-addon' ) : ( '' === $search && ! $category && ! $tag ? __( 'Search for content you want to exclude.', 'npcink-cloud-addon' ) : __( 'No eligible content on this page. Try another keyword.', 'npcink-cloud-addon' ) ) ); ?></p>
				<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-npcink-source-selection data-confirm-message="<?php /* translators: %d: number of selected content items. */ echo esc_attr__( 'Exclude %d selected items? You can restore them from Excluded.', 'npcink-cloud-addon' ); ?>" data-selection-required="<?php esc_attr_e( 'Select content first.', 'npcink-cloud-addon' ); ?>">
					<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_MANAGE_SITE_KNOWLEDGE_INDEX ); ?>
					<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_MANAGE_SITE_KNOWLEDGE_INDEX ); ?>" />
					<input type="hidden" name="site_knowledge_scope" value="<?php echo esc_attr( Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() ); ?>" />
					<input type="hidden" name="site_knowledge_index_action" value="<?php echo esc_attr( $action ); ?>" />
					<input type="hidden" name="source_search" value="<?php echo esc_attr( $search ); ?>" /><input type="hidden" name="source_page" value="<?php echo esc_attr( (string) $page ); ?>" />
					<input type="hidden" name="source_category" value="<?php echo esc_attr( (string) $category ); ?>" /><input type="hidden" name="source_tag" value="<?php echo esc_attr( (string) $tag ); ?>" />
					<fieldset class="npcink-cloud-source-list"><legend class="screen-reader-text"><?php esc_html_e( 'Select content', 'npcink-cloud-addon' ); ?></legend>
					<?php $actionable = false; foreach ( $result['items'] as $key => $item ) : $actionable = $actionable || $item['selectable']; ?>
						<label class="npcink-cloud-source-row"><input type="checkbox" name="site_knowledge_sources[]" value="<?php echo esc_attr( $key ); ?>" <?php disabled( ! $item['selectable'] ); ?> />
							<span><strong><?php echo esc_html( '' !== $item['title'] ? $item['title'] : __( '(no title)', 'npcink-cloud-addon' ) ); ?></strong><span class="description"><?php echo esc_html( ( array( 'post' => __( 'Post', 'npcink-cloud-addon' ), 'page' => __( 'Page', 'npcink-cloud-addon' ), 'media' => __( 'Image', 'npcink-cloud-addon' ) )[ $item['source_type'] ] ?? '' ) . ' · #' . $item['source_id'] ); ?></span></span>
							<?php if ( $excluded ) : ?><span class="npcink-cloud-source-state"><?php echo esc_html( $item['unavailable'] ? __( 'Content is no longer public; restore is unavailable.', 'npcink-cloud-addon' ) : Npcink_Cloud_Site_Knowledge_Admin_Projection::source_state_label( $item['state'] ) ); ?></span><?php endif; ?>
						</label>
					<?php endforeach; ?>
					</fieldset>
					<?php if ( $actionable ) : ?>
					<div class="npcink-cloud-source-confirm">
						<p class="description"><?php echo esc_html( $excluded ? __( 'Restore resumes automatic delivery. Cloud confirms when the content is available again.', 'npcink-cloud-addon' ) : __( 'Exclude removes selected content from Cloud knowledge and stops future automatic delivery.', 'npcink-cloud-addon' ) ); ?></p>
						<?php if ( ! $excluded ) : ?>
						<input type="hidden" name="site_knowledge_confirmed" value="" data-npcink-source-confirmed />
						<noscript><label><input type="checkbox" name="site_knowledge_confirmed" value="1" required /> <?php esc_html_e( 'I confirm excluding the selected content. It can be restored from Excluded.', 'npcink-cloud-addon' ); ?></label></noscript>
						<?php endif; ?>
						<p role="alert" data-npcink-source-feedback hidden></p>
						<button type="submit" class="button button-secondary"><?php echo esc_html( $excluded ? __( 'Restore selected sources', 'npcink-cloud-addon' ) : __( 'Exclude selected sources', 'npcink-cloud-addon' ) ); ?></button>
					</div>
					<?php endif; ?>
				</form>
				<?php endif; ?>
				<?php if ( $page > 1 || $result['has_next'] ) : ?>
				<nav class="npcink-cloud-source-pagination" aria-label="<?php esc_attr_e( 'Content pages', 'npcink-cloud-addon' ); ?>">
					<?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( self::source_selection_url( $excluded, $search, $page - 1, $category, $tag ) ); ?>"><?php esc_html_e( 'Previous page', 'npcink-cloud-addon' ); ?></a><?php endif; ?>
					<?php if ( $result['has_next'] ) : ?><a href="<?php echo esc_url( self::source_selection_url( $excluded, $search, $page + 1, $category, $tag ) ); ?>"><?php esc_html_e( 'Next page', 'npcink-cloud-addon' ); ?></a><?php endif; ?>
				</nav>
				<?php endif; ?>
				<?php foreach ( $summary['operations'] as $operation ) : ?>
					<?php if ( ! empty( $operation['reason'] ) ) : ?><p role="status"><?php esc_html_e( 'Waiting for complete Cloud evidence. Automatic delivery remains suppressed for these sources.', 'npcink-cloud-addon' ); ?></p><?php endif; ?>
				<?php endforeach; ?>
			</section>
			<?php
		}

		/** Renders the recovery-only full knowledge base update action. */
		private static function render_site_knowledge_refresh_form( string $label, string $button_class = 'button button-secondary' ): void {
			?>
			<div class="npcink-cloud-site-knowledge-summary__action">
				<form class="npcink-cloud-verify-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE ); ?>
					<input type="hidden" name="action" value="<?php echo esc_attr( Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE ); ?>" />
					<button type="submit" class="<?php echo esc_attr( $button_class ); ?>"><?php echo esc_html( $label ); ?></button>
				</form>
			</div>
			<?php
		}

		/**
		 * Renders read-only Site Knowledge bridge health detail.
		 *
		 * @param array<string,mixed> $site_knowledge Site Knowledge bridge status.
		 * @return void
		 */
		private static function render_site_knowledge_bridge_health_detail( array $site_knowledge ): void {
			$wp_cron_disabled = ! empty( $site_knowledge['wp_cron_disabled'] );
			$last_error_code = (string) ( $site_knowledge['last_error_code'] ?? '' );
			$dropped_count = absint( $site_knowledge['dropped_count'] ?? 0 );
			$media_removal_blocked = self::is_media_removal_blocked( $site_knowledge );
			?>
				<h4 id="npcink-cloud-sk-delivery"><?php esc_html_e( 'Knowledge base delivery', 'npcink-cloud-addon' ); ?></h4>
				<?php if ( $media_removal_blocked ) : ?><?php self::render_media_removal_support( Npcink_Cloud_Addon_Settings::get_settings() ); ?>
				<?php elseif ( ! empty( $site_knowledge['delivery_enabled'] ) && ! $wp_cron_disabled && empty( $site_knowledge['reconcile_overdue'] ) ) : ?><p><?php esc_html_e( 'Return to Overview and click Update knowledge base to resend public content. If it fails again, copy the troubleshooting information below and send it to your site administrator.', 'npcink-cloud-addon' ); ?></p><?php endif; ?>
				<?php if ( ! empty( $site_knowledge['reconcile_overdue'] ) ) : ?><p class="npcink-cloud-overview-notice npcink-cloud-overview-notice--warning"><?php esc_html_e( 'Automatic updates are delayed. Ask your site administrator to check scheduled tasks.', 'npcink-cloud-addon' ); ?></p><?php endif; ?>
			<table class="widefat striped npcink-cloud-site-knowledge-status npcink-cloud-site-knowledge-health-detail">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last success', 'npcink-cloud-addon' ); ?></th>
						<td><?php echo esc_html( self::format_datetime_value( (string) ( $site_knowledge['last_success_at'] ?? '' ) ) ); ?></td>
					</tr>
					<?php if ( 0 < $dropped_count ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Dropped updates', 'npcink-cloud-addon' ); ?></th>
						<td><?php echo esc_html( sprintf(
							/* translators: 1: dropped update count, 2: drop time. */
							__( '%1$d (last at %2$s)', 'npcink-cloud-addon' ),
							$dropped_count,
							self::format_datetime_value( (string) ( $site_knowledge['last_dropped_at'] ?? '' ) )
						) ); ?></td>
					</tr>
					<?php endif; ?>
					<?php if ( '' !== $last_error_code ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last error code', 'npcink-cloud-addon' ); ?></th>
						<td><code><?php echo esc_html( $last_error_code ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last error time', 'npcink-cloud-addon' ); ?></th>
						<td><?php echo esc_html( self::format_datetime_value( (string) ( $site_knowledge['last_error_at'] ?? '' ) ) ); ?></td>
					</tr>
					<?php endif; ?>
					<?php if ( $media_removal_blocked && 'media_withdrawal_blocked' !== $last_error_code ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Image removal error', 'npcink-cloud-addon' ); ?></th><td><code>media_withdrawal_blocked</code></td></tr>
					<?php endif; ?>
					<?php if ( $wp_cron_disabled ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'WP-Cron disabled', 'npcink-cloud-addon' ); ?></th>
						<td><?php echo esc_html__( 'yes', 'npcink-cloud-addon' ); ?></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Manual flush command', 'npcink-cloud-addon' ); ?></th>
						<td><code><?php echo esc_html( self::format_empty( (string) ( $site_knowledge['wp_cli_command'] ?? $site_knowledge['cron_command'] ?? '' ) ) ); ?></code></td>
					</tr>
					<?php endif; ?>
				</tbody>
			</table>
			<div class="npcink-cloud-site-knowledge-summary__support npcink-cloud-sk-delivery-actions">
				<?php if ( 0 < $dropped_count && ! $media_removal_blocked ) : ?>
					<?php self::render_site_knowledge_refresh_form( __( 'Sync', 'npcink-cloud-addon' ), 'button button-secondary npcink-cloud-primary-action' ); ?>
				<?php endif; ?>
				<p>
					<a href="<?php echo esc_url( Npcink_Cloud_Settings_Actions::page_url() . '#npcink-cloud-site-knowledge' ); ?>"><?php esc_html_e( 'Open Knowledge base on Overview', 'npcink-cloud-addon' ); ?></a>
				</p>
			</div>
			<?php
		}

		/**
		 * Renders Overview dates or the additional limits inside its disclosure.
		 *
		 * @param array<string,mixed> $entitlement Entitlement summary.
		 * @param bool $more_only Whether to render credit details instead of the reset date.
		 * @return void
		 */
		private static function render_status_account_usage( array $entitlement, bool $more_only = false ): void {
			$ai_credit_usage_detail = is_array( $entitlement['ai_credit_usage_detail'] ?? null ) ? $entitlement['ai_credit_usage_detail'] : array();
			$credit_period = is_array( $ai_credit_usage_detail['period'] ?? null ) ? $ai_credit_usage_detail['period'] : array();
			$core_rows = array();
			$more_rows = array();

			if ( '' !== (string) ( $entitlement['renews_at'] ?? '' ) ) {
				$core_rows[] = array( __( 'Credits reset on', 'npcink-cloud-addon' ), self::format_date_value( (string) $entitlement['renews_at'] ) );
			}

			$period_start = (string) ( $credit_period['start_at'] ?? '' );
			$period_end = (string) ( $credit_period['end_at'] ?? '' );
			if ( '' !== $period_start || '' !== $period_end ) {
				$more_rows[] = array(
					__( 'Current credit cycle', 'npcink-cloud-addon' ),
					sprintf(
						/* translators: 1: credit period start, 2: credit period end. */
						__( '%1$s to %2$s', 'npcink-cloud-addon' ),
						self::format_date_value( $period_start, __( 'unavailable', 'npcink-cloud-addon' ) ),
						self::format_date_value( $period_end, __( 'unavailable', 'npcink-cloud-addon' ) )
					)
				);
			}

			if ( ! $more_only && empty( $core_rows ) ) {
				return;
			}

			$ownership_note = __( 'AI credits belong to your Npcink Cloud account, not this site.', 'npcink-cloud-addon' );
			?>
			<div class="npcink-cloud-entitlement-block">
				<?php if ( ! $more_only && ! empty( $core_rows ) ) : ?>
				<div class="npcink-cloud-entitlement-grid" role="list">
					<?php foreach ( $core_rows as $row ) : ?>
						<div class="npcink-cloud-entitlement-grid__item" role="listitem">
							<span class="npcink-cloud-entitlement-grid__label"><?php echo esc_html( (string) $row[0] ); ?></span>
							<span class="npcink-cloud-entitlement-grid__value"><?php echo esc_html( (string) $row[1] ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
				<?php endif; ?>
				<?php if ( $more_only && ! empty( $more_rows ) ) : ?>
					<div class="npcink-cloud-advanced-detail__body">
						<div class="npcink-cloud-entitlement-grid" role="list">
							<?php foreach ( $more_rows as $row ) : ?>
								<div class="npcink-cloud-entitlement-grid__item" role="listitem">
									<span class="npcink-cloud-entitlement-grid__label"><?php echo esc_html( (string) $row[0] ); ?></span>
									<span class="npcink-cloud-entitlement-grid__value"><?php echo esc_html( (string) $row[1] ); ?></span>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>
				<?php if ( $more_only ) : ?><p class="description npcink-cloud-credit-ownership"><?php echo esc_html( $ownership_note ); ?> <a href="<?php echo esc_url( self::portal_url( Npcink_Cloud_Addon_Settings::get_settings() ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View plan details in Cloud', 'npcink-cloud-addon' ); ?></a></p><?php endif; ?>
			</div>
			<?php
		}

		/**
		 * Renders monitoring support details on Checks.
		 *
		 * @param array<string,mixed> $monitoring Monitoring status.
		 * @return void
		 */
		private static function render_status_monitoring_quality( array $monitoring ): void {
			$last_upload_error = (string) ( $monitoring['last_upload_error'] ?? '' );
			if ( '' === $last_upload_error ) { return; }
			?>
			<section id="npcink-cloud-monitoring-state" class="npcink-cloud-monitoring-detail">
				<h3><?php esc_html_e( 'Monitoring needs attention', 'npcink-cloud-addon' ); ?></h3>
				<p class="description"><?php echo esc_html( self::format_monitoring_overview( $monitoring ) ); ?></p>
				<p><?php echo esc_html( $last_upload_error ); ?></p>
			</section>
			<?php
		}

		/**
		 * Renders monitoring status.
		 *
		 * @param array<string,mixed> $monitoring Monitoring status.
		 * @return void
		 */
		private static function render_monitoring_summary( array $monitoring ): void {
			$last_upload_error = (string) ( $monitoring['last_upload_error'] ?? '' );
			$has_upload_state = '' !== (string) ( $monitoring['last_uploaded_at'] ?? '' ) || '' !== $last_upload_error;
			$upload_status = ! $has_upload_state ? __( 'never', 'npcink-cloud-addon' ) : ( '' === $last_upload_error && ! empty( $monitoring['last_upload_ok'] ) ? __( 'ok', 'npcink-cloud-addon' ) : __( 'failed', 'npcink-cloud-addon' ) );
			?>
			<dl class="npcink-cloud-kv npcink-cloud-monitoring-facts">
				<?php
				self::render_diagnostic_row( __( 'Collection', 'npcink-cloud-addon' ), ! empty( $monitoring['enabled'] ) ? __( 'enabled', 'npcink-cloud-addon' ) : __( 'disabled', 'npcink-cloud-addon' ) );
				self::render_diagnostic_row( __( 'Buffered events', 'npcink-cloud-addon' ), (string) absint( $monitoring['buffer_count'] ?? 0 ) );
				self::render_diagnostic_row( __( 'Last upload status', 'npcink-cloud-addon' ), $upload_status );
				if ( '' !== $last_upload_error ) { self::render_diagnostic_row( __( 'Last upload error', 'npcink-cloud-addon' ), $last_upload_error ); }
				?>
			</dl>
			<?php
		}

		/**
		 * Renders low-frequency connector details.
		 *
		 * @param array<string,mixed> $state Credential state.
		 * @return void
		 */
		private static function render_advanced_information( array $state ): void {
			$last_failure = (string) ( $state['last_verification_error'] ?? '' );
			if ( '' === $last_failure ) {
				return;
			}
			?>
			<h3 class="screen-reader-text"><?php esc_html_e( 'Connection status', 'npcink-cloud-addon' ); ?></h3>
			<table class="widefat striped">
				<tbody>
					<tr>
						<th scope="row"><?php esc_html_e( 'Cloud error classification', 'npcink-cloud-addon' ); ?></th>
						<td><?php echo esc_html( self::format_connection_classification( (string) $state['code'] ) ); ?> <code><?php echo esc_html( (string) $state['code'] ); ?></code></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Last failure', 'npcink-cloud-addon' ); ?></th>
						<td><?php echo esc_html( Npcink_Cloud_Settings_Actions::bound_admin_error_detail( $last_failure ) ); ?></td>
					</tr>
				</tbody>
			</table>
			<?php
		}

		/**
		 * Translates a stable connection classification code into an
		 * administrator-facing sentence.
		 *
		 * @param string $code Stable classification code.
		 * @return string
		 */
		private static function format_connection_classification( string $code ): string {
			switch ( sanitize_key( $code ) ) {
				case 'not_configured':
					return __( 'The Cloud connection is not configured yet.', 'npcink-cloud-addon' );
				case 'configured_valid':
					return __( 'The Cloud connection is healthy.', 'npcink-cloud-addon' );
				case 'activation_required':
					return __( 'This site still needs to be activated in Cloud.', 'npcink-cloud-addon' );
				case 'configured_unavailable':
					return __( 'Cloud could not be reached or refused the connection.', 'npcink-cloud-addon' );
				case 'configured_unverified':
					return __( 'The Cloud credentials have not been verified yet.', 'npcink-cloud-addon' );
			}

			return __( 'The last Cloud verification did not complete.', 'npcink-cloud-addon' );
		}

		/**
		 * Renders and clears the saved admin notice.
		 *
		 * @return void
		 */
		private static function render_admin_notice(): void {
			$notice = Npcink_Cloud_Settings_Actions::get_admin_notice();
			if ( empty( $notice['message'] ) ) {
				return;
			}

			$type = sanitize_key( (string) ( $notice['type'] ?? '' ) );
			if ( ! in_array( $type, array( 'success', 'info', 'warning', 'error' ), true ) ) {
				$type = 'error';
			}
			?>
			<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible">
				<p><?php echo esc_html( (string) $notice['message'] ); ?></p>
			</div>
			<?php
		}

		/**
		 * Returns the base admin endpoint for GET forms targeting this page.
		 *
		 * @return string
		 */
		private static function page_form_action_url(): string {
			return admin_url( defined( 'NPCINK_TOOLBOX_VERSION' ) ? 'admin.php' : 'options-general.php' );
		}

		/**
		 * Formats entitlement availability for default display.
		 *
		 * @param array<string,mixed> $summary Entitlement summary.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @return string
		 */
		private static function format_entitlement_availability( array $summary, bool $is_verified ): string {
			if ( ! $is_verified ) {
				return __( 'Not checked', 'npcink-cloud-addon' );
			}

			if ( ! empty( $summary['available'] ) ) {
				return __( 'available', 'npcink-cloud-addon' );
			}

			$state = sanitize_key( (string) ( $summary['state'] ?? '' ) );
			if ( 'not_refreshed' === $state ) {
				return __( 'not refreshed', 'npcink-cloud-addon' );
			}

			if ( 'not_configured' === $state ) {
				return __( 'not configured', 'npcink-cloud-addon' );
			}

			if ( 'unavailable' === $state ) {
				return __( 'read failed', 'npcink-cloud-addon' );
			}

			return __( 'unavailable', 'npcink-cloud-addon' );
		}

		/** Cloud-reported unavailable features only; unknown evidence is not a failure. */
		private static function unavailable_feature_labels(): array {
			$snapshot = Npcink_Cloud_Entitlement_Summary::get_wordpress_ai_capabilities();
			$labels = array( 'text_generation' => __( 'Write text', 'npcink-cloud-addon' ), 'image_generation' => __( 'Create images', 'npcink-cloud-addon' ), 'vision' => __( 'Understand images', 'npcink-cloud-addon' ) );
			return array_values( array_filter( $labels, static function ( $key ) use ( $snapshot ) { return 'unavailable' === $snapshot['capabilities'][ $key ]['state']; }, ARRAY_FILTER_USE_KEY ) );
		}

		/** Keeps actionable feature failures outside the support disclosure. */
		private static function render_capability_attention(): void {
			$labels = self::unavailable_feature_labels();
			if ( empty( $labels ) ) { return; }
			?>
			<p class="npcink-cloud-overview-notice npcink-cloud-overview-notice--warning"><?php echo esc_html( sprintf( /* translators: %s: unavailable AI feature names. */ __( 'Some AI features are unavailable: %s.', 'npcink-cloud-addon' ), implode( ', ', $labels ) ) ); ?> <a href="<?php echo esc_url( self::portal_url( Npcink_Cloud_Addon_Settings::get_settings() ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View details in Cloud', 'npcink-cloud-addon' ); ?></a></p>
			<?php
		}

		/** Uses the same balance projection on first render and asynchronous reads. */
		private static function render_credit_attention( array $entitlement ): void {
			$credits = self::get_overview_entitlement_metrics( $entitlement )['credits'];
			if ( empty( $credits['low'] ) && empty( $credits['exhausted'] ) ) { return; }
			$topup_url = self::get_portal_billing_url();
			?>
			<div class="npcink-cloud-overview-status npcink-cloud-low-balance">
				<?php self::render_status_line( ! empty( $credits['exhausted'] ) ? __( 'AI credits are used up.', 'npcink-cloud-addon' ) : __( 'AI credits are running low.', 'npcink-cloud-addon' ), 'warn' ); ?>
				<p class="npcink-cloud-low-balance__action"><a href="<?php echo esc_url( $topup_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Top up on Npcink Cloud', 'npcink-cloud-addon' ); ?></a></p>
			</div>
			<?php
		}

		/** Formats Cloud's image capacity without estimating generation counts. */
		private static function format_image_capacity( array $entitlement ): string {
			$capacity = is_array( $entitlement['media_image_capacity'] ?? null ) ? $entitlement['media_image_capacity'] : array();
			if ( empty( $capacity['available'] ) ) { return __( 'Not available yet', 'npcink-cloud-addon' ); }
			if ( (float) ( $capacity['limit'] ?? 0 ) <= 0 ) { return __( 'Unlimited', 'npcink-cloud-addon' ); }
			return sprintf( /* translators: 1: remaining image capacity, 2: image capacity limit. */ __( '%1$s / %2$s', 'npcink-cloud-addon' ), self::format_entitlement_number( max( 0, (float) ( $capacity['remaining'] ?? 0 ) ) ), self::format_entitlement_number( (float) $capacity['limit'] ) );
		}

		/**
		 * Formats one compact entitlement state without duplicate fallback labels.
		 *
		 * @param array<string,mixed> $summary Entitlement summary.
		 * @param bool                $is_verified Whether the connector has verified credentials.
		 * @return string
		 */
		public static function format_overview_entitlement( array $summary, bool $is_verified ): string {
			if ( ! $is_verified ) {
				return __( 'Not checked', 'npcink-cloud-addon' );
			}

			$state = sanitize_key( (string) ( $summary['state'] ?? '' ) );
			if ( 'not_refreshed' === $state ) {
				return __( 'Loading plan and entitlement…', 'npcink-cloud-addon' );
			}

			if ( empty( $summary['available'] ) ) {
				return __( 'Plan and entitlement are temporarily unavailable.', 'npcink-cloud-addon' );
			}

			$package_label = self::format_overview_package_label( $summary );
			if ( '' === $package_label ) {
				return __( 'Plan not provided', 'npcink-cloud-addon' );
			}

			// Compact plan chip — drop trailing "available" (metrics already show capacity).
			return $package_label;
		}

		/**
		 * Maps known package tiers to product copy while preserving unknown Cloud labels.
		 *
		 * @param array<string,mixed> $summary Entitlement summary.
		 * @return string
		 */
		private static function format_overview_package_label( array $summary ): string {
			$labels = array(
				'free' => __( 'Free plan', 'npcink-cloud-addon' ),
				'pro'  => __( 'Pro plan', 'npcink-cloud-addon' ),
			);
			$package_label = trim( (string) ( $summary['package_label'] ?? '' ) );
			$label_key = sanitize_key( $package_label );
			if ( '' !== $package_label ) {
				return $labels[ $label_key ] ?? $package_label;
			}

			$tier = sanitize_key( (string) ( $summary['package_tier'] ?? '' ) );

			return $labels[ $tier ] ?? '';
		}

		/**
		 * Builds the small set of frequently used entitlement metrics for Overview.
		 *
		 * @param array<string,mixed> $summary Entitlement summary.
		 * @return array<string,array<string,mixed>>
		 */
		public static function get_overview_entitlement_metrics( array $summary ): array {
			$credits = array(
				'available' => false,
				'label' => '',
				'value_label' => '',
				'status_label' => '',
				'percent' => null,
				'tooltip' => '',
				'usage_line' => '',
				'low' => false,
				'exhausted' => false,
			);
			$ai_credit_usage_detail = is_array( $summary['ai_credit_usage_detail'] ?? null ) ? $summary['ai_credit_usage_detail'] : array();
			$credit_summary = is_array( $ai_credit_usage_detail['summary'] ?? null ) ? $ai_credit_usage_detail['summary'] : array();
			$usage = array(
				'available' => ! empty( $ai_credit_usage_detail['available'] ) && is_numeric( $credit_summary['used'] ?? null ),
				'value_label' => is_numeric( $credit_summary['used'] ?? null ) ? self::format_credit_amount( $credit_summary['used'] ) : '',
			);
			$remaining = $credit_summary['remaining'] ?? null;
			if ( ! empty( $ai_credit_usage_detail['available'] ) && is_numeric( $remaining ) ) {
				$remaining_label = self::format_credit_amount( $remaining );
				$limit = is_numeric( $credit_summary['limit'] ?? null ) ? (float) $credit_summary['limit'] : 0.0;
				$credits['available'] = true;
				$credits['exhausted'] = (float) $remaining <= 0;
				$credits['value_label'] = $remaining_label;
				if ( $limit > 0 ) {
						$limit_label = self::format_credit_amount( $limit );
						$used_label = self::format_credit_amount( is_numeric( $credit_summary['used'] ?? null ) ? $credit_summary['used'] : max( 0, $limit - (float) $remaining ) );
						$percent = (int) round( max( 0, min( 100, ( (float) $remaining / $limit ) * 100 ) ) );
						$credits['value_label'] = $remaining_label . ' / ' . $limit_label;
						$credits['label'] = sprintf(
						/* translators: 1: remaining credits, 2: credit limit, 3: remaining percentage. */
						__( '%1$s / %2$s · %3$d%% remaining', 'npcink-cloud-addon' ),
						$remaining_label,
						$limit_label,
						$percent
					);
					$credits['percent'] = $percent;
					// Plain usage line: only when Cloud reports "used" itself (no WP-side estimates).
					if ( is_numeric( $credit_summary['used'] ?? null ) ) {
						$credits['usage_line'] = sprintf(
							/* translators: %s: credits used this period. */
							__( 'This period: %s credits used.', 'npcink-cloud-addon' ),
							self::format_credit_amount( $credit_summary['used'] )
						);
					}
					// Low-balance reminder: strictly from Cloud's remaining/limit projection.
					$credits['low'] = ( (float) $remaining / $limit ) < 0.1;
					$credits['tooltip'] = sprintf(
						/* translators: 1: used credits, 2: remaining credits, 3: credit limit. */
						__( 'Used %1$s AI credits; remaining %2$s AI credits; limit %3$s AI credits.', 'npcink-cloud-addon' ),
						$used_label,
						$remaining_label,
						$limit_label
					);
				} else {
					$credits['label'] = sprintf(
						/* translators: %s: remaining credits. */
						__( '%s remaining', 'npcink-cloud-addon' ),
						$remaining_label
					);
				}
			}

			$runtime = array(
				'available' => false,
				'label' => '',
			);
			$runtime_detail = is_array( $summary['pro_cloud_runtime'] ?? null ) ? $summary['pro_cloud_runtime'] : array();
			$runtime_limit = absint( $runtime_detail['max_nightly_inspection_runs_per_period'] ?? 0 );
			// Align with entitlement pause/available: hide Nightly quota on Overview when paused.
			if (
				! empty( $runtime_detail['available'] )
				&& ! empty( $runtime_detail['reported'] )
				&& $runtime_limit > 0
				&& is_numeric( $runtime_detail['remaining_nightly_inspection_runs'] ?? null )
			) {
				$runtime_remaining = min( $runtime_limit, absint( $runtime_detail['remaining_nightly_inspection_runs'] ) );
				$runtime['available'] = true;
				$runtime['label'] = sprintf(
					/* translators: 1: remaining runtime runs, 2: runtime run limit. */
					__( '%1$d of %2$d runs remaining', 'npcink-cloud-addon' ),
					$runtime_remaining,
					$runtime_limit
				);
			}

			return array(
				'usage' => $usage,
				'credits' => $credits,
				'runtime' => $runtime,
			);
		}

		/**
		 * Builds a bounded display projection from Cloud-owned Site Knowledge quota truth.
		 *
		 * @param array<string,mixed> $summary Normalized Cloud status summary.
		 * @return array<string,mixed>
		 */
		public static function get_site_knowledge_usage_projection( array $summary ): array {
			return Npcink_Cloud_Site_Knowledge_Admin_Projection::build( $summary );
		}

		/**
		 * Formats monitoring state for the compact default panel.
		 *
		 * @param array<string,mixed> $monitoring Monitoring status.
		 * @return string
		 */
		private static function format_monitoring_overview( array $monitoring ): string {
			return __( 'Diagnostic reports could not upload. This upload failure does not block AI generation.', 'npcink-cloud-addon' );
		}

		/**
		 * Formats Site Knowledge bridge state for compact status rows.
		 *
		 * @param array<string,mixed> $site_knowledge Site Knowledge bridge status.
		 * @return string
		 */
		private static function format_site_knowledge_overview( array $site_knowledge ): string {
			if ( self::is_media_removal_blocked( $site_knowledge ) ) {
				return __( 'Image removal needs Cloud support. Open the prefilled ticket under Site Knowledge.', 'npcink-cloud-addon' );
			}
			$dropped_count = absint( $site_knowledge['dropped_count'] ?? 0 );
			if ( $dropped_count > 0 ) {
				return sprintf(
					/* translators: %d: dropped content update count. */
					__( '%d content updates were dropped', 'npcink-cloud-addon' ),
					$dropped_count
				);
			}

			$error_code = sanitize_key( (string) ( $site_knowledge['last_error_code'] ?? '' ) );
			$last_delivery_error = sanitize_text_field( (string) ( $site_knowledge['last_delivery_error'] ?? '' ) );
			if ( '' !== $error_code || '' !== $last_delivery_error ) {
				return __( 'New content may be missing from AI references.', 'npcink-cloud-addon' );
			}

			$status = sanitize_key( (string) ( $site_knowledge['status'] ?? '' ) );
			if ( '' === $status ) {
				$status = ! empty( $site_knowledge['verified'] ) ? 'idle' : 'unverified';
			}
			$buffer_count = absint( $site_knowledge['buffer_count'] ?? 0 );

			if ( $buffer_count > 0 && in_array( $status, array( 'pending', 'queued' ), true ) ) {
				return sprintf(
					/* translators: %d: buffered public change count. */
					__( '%d public changes awaiting delivery', 'npcink-cloud-addon' ),
					$buffer_count
				);
			}

			return sprintf(
				/* translators: 1: bridge status, 2: buffered public change count. */
				__( '%1$s, %2$d public changes buffered', 'npcink-cloud-addon' ),
				self::format_site_knowledge_status_label( $status ),
				$buffer_count
			);
		}

		/** A browser-only support handoff, never a reset or a Cloud API request. */
		private static function render_media_removal_support( array $settings ): void {
			$operations = array_filter( Npcink_Cloud_Site_Knowledge_Change_Bridge::source_lifecycle_summary()['operations'], static function ( $op ) { return 'withdraw_media' === $op['action'] && 'blocked' === $op['status']; } );
			$packet = array( 'issue' => 'media_withdrawal_blocked', 'site_id' => (string) ( $settings['site_id'] ?? '' ), 'operations' => array_values( $operations ) );
			$title = __( 'Knowledge base image removal stuck', 'npcink-cloud-addon' );
			// Keep browser links short; full metadata remains available in the copy fallback.
			$summary = array_merge( $packet, array( 'operations' => array_map( static function ( $op ) { return array( 'id' => $op['id'], 'reason' => $op['reason'] ?? '' ); }, array_slice( $packet['operations'], 0, 5 ) ), 'operation_count' => count( $operations ) ) );
			$description = __( 'Image removal could not be confirmed. Please investigate the affected Cloud knowledge base records.', 'npcink-cloud-addon' ) . ' ' . wp_json_encode( $summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$url = add_query_arg( array( 'new' => '1', 'topic' => 'site', 'site' => rawurlencode( $packet['site_id'] ), 'title' => rawurlencode( $title ), 'description' => rawurlencode( $description ) ), self::portal_url( $settings ) . '/support' );
			?>
			<div class="npcink-cloud-media-removal-support">
				<p><?php esc_html_e( 'Open the prefilled Cloud ticket and sign in if asked. Review or add details, then submit. Track the reply in Cloud Support. If the form is blank, copy the fault information below into the description.', 'npcink-cloud-addon' ); ?></p>
				<p class="npcink-cloud-summary__actions npcink-cloud-summary__actions--start">
					<a class="button button-primary npcink-cloud-primary-action" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Cloud support ticket', 'npcink-cloud-addon' ); ?></a>
				</p>
				<details class="npcink-cloud-technical-details npcink-cloud-fold"><summary><?php esc_html_e( 'Fault information', 'npcink-cloud-addon' ); ?></summary>
					<button type="button" class="button button-secondary" data-copied-label="<?php echo esc_attr__( 'Copied', 'npcink-cloud-addon' ); ?>" onclick="var b=this,d=b.closest('.npcink-cloud-media-removal-support'),a=d.querySelector('textarea'),s=d.querySelector('[role=status]'),done=function(){s.textContent=b.getAttribute('data-copied-label');},fallback=function(){d.querySelector('details').open=true;a.focus();a.select();s.textContent=a.getAttribute('data-copy-hint');};if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(a.value).then(done,fallback);}else{fallback();}"><?php esc_html_e( 'Copy fault information', 'npcink-cloud-addon' ); ?></button>
					<span role="status" aria-live="polite"></span>
					<textarea readonly rows="5" class="large-text code" aria-label="<?php echo esc_attr__( 'Fault information', 'npcink-cloud-addon' ); ?>" data-copy-hint="<?php echo esc_attr__( 'Select and copy the fault information manually.', 'npcink-cloud-addon' ); ?>"><?php echo esc_textarea( wp_json_encode( $packet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></textarea>
				</details>
			</div>
			<?php
		}

		/** Article delivery cannot restart an exhausted image-removal operation. */
		private static function is_media_removal_blocked( array $site_knowledge ): bool {
			return 'media_withdrawal_blocked' === (string) ( $site_knowledge['media_cleanup_error'] ?? '' )
				|| 'media_withdrawal_blocked' === (string) ( $site_knowledge['last_error_code'] ?? '' );
		}

		/**
		 * Formats a Site Knowledge bridge status for the local admin surface.
		 *
		 * @param string $status Raw bridge status.
		 * @return string
		 */
		private static function format_site_knowledge_status_label( string $status ): string {
			$labels = array(
				'idle'           => __( 'idle', 'npcink-cloud-addon' ),
				'not_configured' => __( 'not configured', 'npcink-cloud-addon' ),
				'unverified'     => __( 'unverified', 'npcink-cloud-addon' ),
				'disabled'       => __( 'disabled', 'npcink-cloud-addon' ),
				'error'          => __( 'error', 'npcink-cloud-addon' ),
				'pending'        => __( 'pending', 'npcink-cloud-addon' ),
				'queued'         => __( 'queued', 'npcink-cloud-addon' ),
				'ok'             => __( 'ok', 'npcink-cloud-addon' ),
			);

			return $labels[ $status ] ?? self::format_empty( $status );
		}

		/**
		 * Formats a setting value with a field-specific fallback.
		 *
		 * @param string $value Value.
		 * @param string $fallback Fallback text.
		 * @return string
		 */
		private static function format_setting_value( string $value, string $fallback ): string {
			return '' !== $value ? $value : $fallback;
		}

		/**
		 * Formats an empty display value.
		 *
		 * @param string $value Value.
		 * @return string
		 */
		private static function format_empty( string $value ): string {
			return '' !== $value ? $value : __( 'unavailable', 'npcink-cloud-addon' );
		}

		/**
		 * Formats a Cloud credit amount for summary display.
		 *
		 * @param mixed $value Credit amount.
		 * @return string
		 */
		private static function format_credit_amount( $value ): string {
			if ( null === $value || '' === $value ) {
				return __( 'unavailable', 'npcink-cloud-addon' );
			}

			$amount = round( is_numeric( $value ) ? (float) $value : 0.0, 2 );
			$decimals = floor( $amount ) === $amount
				? 0
				: ( floor( $amount * 10 ) === $amount * 10 ? 1 : 2 );
			$formatted = function_exists( 'number_format_i18n' )
				? number_format_i18n( $amount, $decimals )
				: number_format( $amount, $decimals, '.', ',' );

			return $formatted;
		}

		/**
		 * Formats one positive entitlement limit without adding local units or truth.
		 *
		 * @param mixed $value Numeric entitlement projection.
		 * @return string
		 */
		private static function format_entitlement_number( $value ): string {
			$number = is_numeric( $value ) ? (float) $value : 0.0;
			if ( function_exists( 'number_format_i18n' ) ) {
				return number_format_i18n( $number, floor( $number ) === $number ? 0 : 2 );
			}

			return number_format( $number, floor( $number ) === $number ? 0 : 2, '.', ',' );
		}

		/** Calendar labels use the same site timezone as the full, expandable timestamp. */
		private static function format_delivery_time( string $value, int $now = 0 ): array {
			$value = trim( $value );
			if ( '' === $value ) { return array(); }
			$has_timezone = (bool) preg_match( '/(?:Z|UTC|[+-]\d{2}:?\d{2})$/i', $value );
			$timestamp = strtotime( $has_timezone ? $value : $value . ' UTC' );
			if ( false === $timestamp ) { return array(); }
			$full = self::format_datetime_value( $value );
			$today = substr( self::format_datetime_value( gmdate( 'c', $now ?: time() ) ), 0, 10 );
			// Calendar arithmetic, not a 24-hour subtraction across local DST changes.
			$yesterday = ( new DateTimeImmutable( $today . 'T00:00:00+00:00' ) )->modify( '-1 day' )->format( 'Y-m-d' );
			$day = substr( $full, 0, 10 );
			if ( $today === $day ) {
				/* translators: %s: site-local time in hours and minutes. */
				$label = sprintf( __( 'Today %s', 'npcink-cloud-addon' ), substr( $full, 11, 5 ) );
			} elseif ( $yesterday === $day ) {
				/* translators: %s: site-local time in hours and minutes. */
				$label = sprintf( __( 'Yesterday %s', 'npcink-cloud-addon' ), substr( $full, 11, 5 ) );
			} else {
				$label = substr( $full, 0, 4 ) === substr( $today, 0, 4 ) ? substr( $full, 5, 11 ) : substr( $full, 0, 16 );
			}
			return array( 'label' => $label, 'full' => $full, 'iso' => gmdate( 'c', $timestamp ) );
		}

		/**
		 * Formats a stored UTC datetime for the site's WordPress timezone.
		 *
		 * @param string $value    UTC datetime string.
		 * @param string $fallback Fallback text.
		 * @return string
		 */
		private static function format_datetime_value( string $value, string $fallback = '' ): string {
			$value = trim( $value );
			if ( '' === $value ) {
				return '' !== $fallback ? $fallback : __( 'unavailable', 'npcink-cloud-addon' );
			}

			$has_timezone = (bool) preg_match( '/(?:Z|UTC|[+-]\d{2}:?\d{2})$/i', $value );
			$timestamp    = strtotime( $has_timezone ? $value : $value . ' UTC' );
			if ( false === $timestamp ) {
				return $value;
			}

			if ( function_exists( 'wp_date' ) ) {
				return wp_date( self::DATETIME_DISPLAY_FORMAT, $timestamp );
			}

			if ( function_exists( 'date_i18n' ) ) {
				return date_i18n( self::DATETIME_DISPLAY_FORMAT, $timestamp, true );
			}

			return gmdate( self::DATETIME_DISPLAY_FORMAT, $timestamp );
		}

		/**
		 * Formats a stored UTC datetime as a calendar date (no visible midnight time).
		 *
		 * Used for entitlement renew / credit-period rows where Cloud sends day boundaries.
		 *
		 * @param string $value    UTC datetime string.
		 * @param string $fallback Fallback text.
		 * @return string
		 */
		private static function format_date_value( string $value, string $fallback = '' ): string {
			$value = trim( $value );
			if ( '' === $value ) {
				return '' !== $fallback ? $fallback : __( 'unavailable', 'npcink-cloud-addon' );
			}

			$has_timezone = (bool) preg_match( '/(?:Z|UTC|[+-]\d{2}:?\d{2})$/i', $value );
			$timestamp    = strtotime( $has_timezone ? $value : $value . ' UTC' );
			if ( false === $timestamp ) {
				return $value;
			}

			if ( function_exists( 'wp_date' ) ) {
				return wp_date( 'Y-m-d', $timestamp );
			}

			if ( function_exists( 'date_i18n' ) ) {
				return date_i18n( 'Y-m-d', $timestamp, true );
			}

			return gmdate( 'Y-m-d', $timestamp );
		}

		/**
		 * Returns the fixed Cloud privacy URL for the current administrator locale.
		 *
		 * @return string
		 */
		private static function privacy_policy_url(): string {
			$locale = function_exists( 'determine_locale' )
				? (string) determine_locale()
				: ( function_exists( 'get_locale' ) ? (string) get_locale() : '' );
			$locale = strtolower( str_replace( '-', '_', $locale ) );
			$path = ( 'zh' === $locale || 0 === strpos( $locale, 'zh_' ) ) ? 'zh' : 'en';

			return 'https://cloud.npc.ink/terms/' . $path . '/privacy.html';
		}

	}
}
