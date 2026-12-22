<?php
/**
 * Behavior contracts for the Cloud Addon settings-page facade.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

if ( ! function_exists( 'determine_locale' ) ) {
	function determine_locale(): string {
		return (string) ( $GLOBALS['maca_locale'] ?? 'en_US' );
	}
}

if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $name ) {
		return $GLOBALS['maca_abilities'][ $name ] ?? null;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $capability ): bool {
		return ( 'manage_options' === $capability && ( $GLOBALS['maca_manage_options'] ?? true ) ) || ( 'edit_posts' === $capability && ! empty( $GLOBALS['maca_beginner_edit_posts'] ) );
	}
}

function maca_require_admin_request_nonce( string $action, string $field ): void {
	if ( 'nonce-' . $action !== ( $_REQUEST[ $field ] ?? '' ) ) {
		throw new RuntimeException( 'invalid-nonce', 403 );
	}
}

if ( ! function_exists( 'check_ajax_referer' ) ) {
	function check_ajax_referer( string $action, string $field ): void {
		maca_require_admin_request_nonce( $action, $field );
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	function check_admin_referer( string $action ): void {
		maca_require_admin_request_nonce( $action, '_wpnonce' );
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( array $data, int $status ): void {
		throw new RuntimeException( (string) $data['message'], $status );
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( string $message ): void {
		throw new RuntimeException( $message, 403 );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $value ): string {
		return esc_html( $value );
	}
}

if ( ! function_exists( 'esc_textarea' ) ) {
	function esc_textarea( $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $value ): string {
		return esc_attr( $value );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( string $text, string $domain = '' ): string {
		return esc_html( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( string $text, string $domain = '' ): void {
		echo esc_html__( $text, $domain );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( string $text, string $domain = '' ): string {
		return esc_attr( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( string $text, string $domain = '' ): void {
		echo esc_attr__( $text, $domain );
	}
}

if ( ! function_exists( 'disabled' ) ) {
	function disabled( $disabled, $current = true, bool $display = true ): string {
		$result = $disabled == $current ? ' disabled="disabled"' : '';
		if ( $display ) {
			echo $result;
		}
		return $result;
	}
}

if ( ! function_exists( 'sanitize_html_class' ) ) {
	function sanitize_html_class( string $value ): string {
		return preg_replace( '/[^A-Za-z0-9_-]/', '', $value );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( string $path = '' ): string {
		return 'https://wordpress.example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value = null, $url = null ): string {
		if ( is_array( $key ) ) {
			$args = $key;
			$base = (string) $value;
		} else {
			$args = array( (string) $key => $value );
			$base = (string) $url;
		}

		$query_parts = array();
		foreach ( $args as $arg_key => $arg_value ) {
			$query_parts[] = rawurlencode( (string) $arg_key ) . '=' . (string) $arg_value;
		}
		$query = implode( '&', $query_parts );
		return '' === $query ? $base : $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . $query;
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( string $show = '' ): string {
		return 'name' === $show ? 'Npcink Test Site' : '';
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( int $length = 12, bool $special_chars = true, bool $extra_special_chars = false ): string {
		unset( $special_chars, $extra_special_chars );
		return substr( bin2hex( random_bytes( max( 1, $length ) ) ), 0, $length );
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( string $action = '-1', string $name = '_wpnonce' ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="nonce-' . esc_attr( $action ) . '" />';
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	function submit_button( string $text = 'Save Changes', string $type = 'primary', string $name = 'submit', bool $wrap = true, $other_attributes = null ): void {
		unset( $type, $name, $other_attributes );
		$html = '<button type="submit" class="button button-primary">' . esc_html( $text ) . '</button>';
		echo $wrap ? '<p class="submit">' . $html . '</p>' : $html;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( string $action = '-1' ): string {
		return 'nonce-' . $action;
	}
}

if ( ! function_exists( 'checked' ) ) {
	function checked( $checked, $current = true, bool $display = true ): string {
		$result = $checked == $current ? ' checked="checked"' : '';
		if ( $display ) {
			echo $result;
		}
		return $result;
	}
}

if ( ! function_exists( 'esc_js' ) ) {
	function esc_js( $value ): string {
		return addslashes( (string) $value );
	}
}

maca_load_addon_classes();
require_once MACA_TEST_ROOT . '/includes/class-cloud-site-knowledge-change-bridge.php';
require_once MACA_TEST_ROOT . '/includes/class-cloud-settings-page.php';
require_once MACA_TEST_ROOT . '/includes/class-cloud-settings-actions.php';



maca_reset_test_state();
Npcink_Cloud_Settings_Page::register();

$expected_hooks = array(
	'admin_menu' => array( Npcink_Cloud_Settings_Page::class, 'add_menu_page', 50 ),
	'admin_enqueue_scripts' => array( Npcink_Cloud_Settings_Page::class, 'enqueue_admin_assets', 10 ),
	'admin_post_npcink_cloud_addon_save' => array( Npcink_Cloud_Settings_Actions::class, 'handle_save', 10 ),
	'admin_post_npcink_cloud_addon_complete_auth' => array( Npcink_Cloud_Settings_Actions::class, 'handle_complete_auth', 10 ),
	'admin_post_npcink_cloud_addon_start_auth' => array( Npcink_Cloud_Settings_Actions::class, 'handle_start_auth', 10 ),
	'admin_post_npcink_cloud_addon_start_custom_auth' => array( Npcink_Cloud_Settings_Actions::class, 'handle_start_custom_auth', 10 ),
	'admin_post_npcink_cloud_addon_disconnect' => array( Npcink_Cloud_Settings_Actions::class, 'handle_disconnect', 10 ),
	'admin_post_npcink_cloud_addon_change_account' => array( Npcink_Cloud_Settings_Actions::class, 'handle_change_account', 10 ),
	'admin_post_npcink_cloud_addon_update_local_permission' => array( Npcink_Cloud_Settings_Actions::class, 'handle_update_local_permission', 10 ),
	'wp_ajax_npcink_cloud_addon_refresh_site_knowledge_status' => array( Npcink_Cloud_Settings_Actions::class, 'handle_refresh_site_knowledge_status', 10 ),
	'admin_post_npcink_cloud_addon_manage_site_knowledge_index' => array( Npcink_Cloud_Settings_Actions::class, 'handle_manage_site_knowledge_index', 10 ),
	'wp_ajax_npcink_cloud_addon_refresh_entitlement' => array( Npcink_Cloud_Settings_Actions::class, 'handle_refresh_entitlement', 10 ),
);

$registered_hook_names = array_keys( $GLOBALS['maca_actions'] );
sort( $registered_hook_names );
$expected_hook_names = array_keys( $expected_hooks );
sort( $expected_hook_names );

maca_assert(
	$expected_hook_names === $registered_hook_names,
	'Behavior: settings facade registers the complete, stable admin hook and action-name contract.'
);

$settings_page_source = (string) file_get_contents( MACA_TEST_ROOT . '/includes/class-cloud-settings-page.php' );
maca_assert(
	false === strpos( $settings_page_source, "add_action( 'npcink_cloud_addon_continue_media_recognition'" )
	&& false === strpos( $settings_page_source, "add_action( 'add_attachment'" ),
	'Behavior: Addon settings no longer owns media continuation hooks.'
);

foreach ( $expected_hooks as $hook_name => $hook_contract ) {
	list( $hook_class, $method, $priority ) = $hook_contract;
	$registration = $GLOBALS['maca_actions'][ $hook_name ][ $priority ][0] ?? array();
	$callback = $registration['callback'] ?? null;
	maca_assert(
		is_array( $callback )
		&& $hook_class === ( $callback[0] ?? null )
		&& $method === ( $callback[1] ?? null )
		&& is_callable( $callback )
		&& 1 === (int) ( $registration['accepted_args'] ?? 0 ),
		'Behavior: settings hook remains callable: ' . $hook_name
	);
}

$request_before_guard_checks = $_REQUEST;
maca_seed_settings( true );
foreach (
	array(
		array( 'handle_refresh_entitlement', Npcink_Cloud_Settings_Actions::ACTION_REFRESH_ENTITLEMENT, 'nonce' ),
		array( 'handle_refresh_site_knowledge_status', Npcink_Cloud_Settings_Actions::ACTION_REFRESH_SITE_KNOWLEDGE_STATUS, 'nonce' ),
	) as list( $handler, $action, $field )
) {
	foreach ( array( false, true ) as $has_capability ) {
		$GLOBALS['maca_manage_options'] = $has_capability;
		$_REQUEST = $has_capability ? array() : array( $field => 'nonce-' . $action );
		$http_count = count( $GLOBALS['maca_http_requests'] );
		$denial = null;
		try {
			Npcink_Cloud_Settings_Actions::$handler();
		} catch ( RuntimeException $error ) {
			$denial = $error;
		}
		maca_assert(
			$denial instanceof RuntimeException
			&& 403 === $denial->getCode()
			&& ( $has_capability ? 'invalid-nonce' === $denial->getMessage() : false !== strpos( $denial->getMessage(), 'You do not have permission' ) )
			&& $http_count === count( $GLOBALS['maca_http_requests'] ),
			'Behavior: ' . $handler . ' denies ' . ( $has_capability ? 'a missing nonce' : 'insufficient capability despite a valid nonce' ) . ' before Cloud HTTP.'
		);
	}
}
$_REQUEST = $request_before_guard_checks;
unset( $GLOBALS['maca_manage_options'] );
maca_reset_test_state();

$authorization_url_builder = new ReflectionMethod( Npcink_Cloud_Settings_Actions::class, 'build_authorization_url_for_base_url' );
if ( PHP_VERSION_ID < 80100 ) {
	$authorization_url_builder->setAccessible( true );
}

$authorization_url = (string) $authorization_url_builder->invoke( null, 'https://cloud.example.test/' );
$parse_query_pairs = static function ( string $query ): array {
	$pairs = array();
	foreach ( explode( '&', $query ) as $pair ) {
		list( $raw_key, $raw_value ) = array_pad( explode( '=', $pair, 2 ), 2, '' );
		$key = rawurldecode( $raw_key );
		$pairs[ $key ][] = rawurldecode( $raw_value );
	}

	return $pairs;
};

$authorization_query = $parse_query_pairs( (string) wp_parse_url( $authorization_url, PHP_URL_QUERY ) );
$top_level_states = $authorization_query['state'] ?? array();
$return_urls = $authorization_query['return_url'] ?? array();
$return_url = 1 === count( $return_urls ) ? (string) $return_urls[0] : '';
$callback_query = $parse_query_pairs( (string) wp_parse_url( $return_url, PHP_URL_QUERY ) );
$callback_states = $callback_query['state'] ?? array();

maca_assert(
	1 === count( $top_level_states )
	&& 1 === count( $return_urls ),
	'Behavior: Cloud authorization URL has exactly one top-level state and one encoded return URL.'
);

maca_assert(
	array( 'npcink_cloud_addon_complete_auth' ) === ( $callback_query['action'] ?? array() )
	&& 1 === count( $callback_states )
	&& (string) $top_level_states[0] === (string) $callback_states[0],
	'Behavior: authorization return URL keeps the matching state and the complete-auth callback action.'
);

$issued_state = (string) $top_level_states[0];
$state_key = 'npcink_cloud_auth_' . hash( 'sha256', $issued_state );
$stored_state = get_transient( $state_key );
$GLOBALS['maca_current_user_id'] = 2;
maca_assert(
	array() === Npcink_Cloud_Authorization_State::consume( $issued_state ) && $stored_state === get_transient( $state_key ),
	'Behavior: another administrator cannot consume the initiating user\'s state.'
);
unset( $GLOBALS['maca_current_user_id'] );
maca_assert(
	600 === ( $GLOBALS['maca_transient_expirations'][ $state_key ] ?? null )
	&& $stored_state === Npcink_Cloud_Authorization_State::consume( $issued_state )
	&& array() === Npcink_Cloud_Authorization_State::consume( $issued_state ),
	'Behavior: the initiating administrator can consume the short-lived state only once.'
);

$legacy_state = wp_generate_password( 32, false, false );
set_transient( 'npcink_cloud_auth_' . hash( 'sha256', $legacy_state ), array( 'base_url' => 'https://cloud.example.test/' ), 600 );
maca_assert( array() === Npcink_Cloud_Authorization_State::consume( $legacy_state ), 'Behavior: legacy unbound authorization state is not accepted.' );

$issue_state = static function () use ( $authorization_url_builder, $parse_query_pairs ): string {
	$url = (string) $authorization_url_builder->invoke( null, 'https://cloud.example.test/' );
	return (string) ( $parse_query_pairs( (string) wp_parse_url( $url, PHP_URL_QUERY ) )['state'][0] ?? '' );
};
$pre_disconnect = $issue_state();
Npcink_Cloud_Addon_Cleanup::delete_all( array() );
$after_disconnect = $issue_state();
maca_assert(
	'' !== $pre_disconnect && '' !== $after_disconnect
	&& array() === Npcink_Cloud_Authorization_State::consume( $pre_disconnect )
	&& 'https://cloud.example.test/' === ( Npcink_Cloud_Authorization_State::consume( $after_disconnect )['base_url'] ?? null ),
	'Behavior: disconnect invalidates pending links and a fresh authorization still works.'
);

$earlier_link = $issue_state();
$latest_link = $issue_state();
maca_assert(
	array() === Npcink_Cloud_Authorization_State::consume( $earlier_link )
	&& ! empty( Npcink_Cloud_Authorization_State::consume( $latest_link ) ),
	'Behavior: only the latest issued connection link is accepted.'
);

maca_seed_settings( true );
$before_permission = Npcink_Cloud_Authorization_State::consume( $issue_state() );
$permission_settings = Npcink_Cloud_Addon_Settings::get_settings();
$permission_settings['monitoring_enabled'] = ! $permission_settings['monitoring_enabled'];
maca_assert(
	Npcink_Cloud_Addon_Settings::write_local_permission( $permission_settings, 'monitoring_enabled', $permission_settings['monitoring_enabled'] )
	&& ! Npcink_Cloud_Addon_Settings::write_settings( array_replace( $permission_settings, array( 'site_id' => 'unaccepted_site' ) ), $before_permission['generation'] )
	&& 'site_test' === Npcink_Cloud_Addon_Settings::get_settings()['site_id']
	&& $permission_settings['monitoring_enabled'] === Npcink_Cloud_Addon_Settings::get_settings()['monitoring_enabled'],
	'Behavior: a saved permission change cannot be overwritten by a pending connection.'
);

maca_seed_settings( false );
$state_before_probe = Npcink_Cloud_Authorization_State::consume( $issue_state() );
$settings_before_probe = Npcink_Cloud_Addon_Settings::get_settings();
$exchanged_settings = array_replace( $settings_before_probe, array( 'key_id' => 'new_fixture_key', 'secret' => 'new_fixture_secret' ) );
$GLOBALS['maca_http_response_queue'][] = static function () use ( $settings_before_probe ): WP_Error {
	Npcink_Cloud_Addon_Cleanup::delete_all( $settings_before_probe );
	return new WP_Error( 'fixture_unavailable', 'Fixture probe completed after disconnect.' );
};
$persist_portal = new ReflectionMethod( Npcink_Cloud_Settings_Actions::class, 'persist_and_verify_settings' );
if ( PHP_VERSION_ID < 80100 ) {
	$persist_portal->setAccessible( true );
}
$persist_portal->invoke( null, $exchanged_settings, '', $state_before_probe['generation'] );
maca_assert(
	! empty( $GLOBALS['maca_http_requests'] ) && ! Npcink_Cloud_Addon_Settings::is_configured()
	&& false === get_option( Npcink_Cloud_Addon_Settings::option_name() ),
	'Behavior: a Portal probe that returns after disconnect cannot restore credentials or write verification state.'
);
maca_reset_test_state();

$authorization_exchange = new ReflectionMethod( Npcink_Cloud_Settings_Actions::class, 'exchange_authorization_code' );
if ( PHP_VERSION_ID < 80100 ) {
	$authorization_exchange->setAccessible( true );
}

$request_count = count( $GLOBALS['maca_http_requests'] );
foreach ( array( 'code%20suffix', 'code+suffix', 'code=', "code\n", "code\xc3\xa9", str_repeat( 'a', 513 ) ) as $invalid_code ) {
	$rejected_code = $authorization_exchange->invoke( null, 'https://cloud.example.test', $invalid_code, 'local-state' );
	maca_assert( is_wp_error( $rejected_code ) && 'cloud_authorization_code_invalid' === $rejected_code->get_error_code(), 'Behavior: malformed authorization code is rejected before exchange.' );
}
maca_assert( $request_count === count( $GLOBALS['maca_http_requests'] ), 'Behavior: no HTTP requests are made for malformed authorization codes.' );

foreach ( array( array(), array( 'cloud_api_key' => '' ), array( 'cloud_api_key' => array( 'fixture' ) ) ) as $invalid_exchange_data ) {
	$GLOBALS['maca_http_response_queue'][] = array(
		'response' => array( 'code' => 200 ),
		'body'     => wp_json_encode( array( 'status' => 'ok', 'data' => $invalid_exchange_data ) ),
	);
	$rejected_exchange = $authorization_exchange->invoke( null, 'https://cloud.example.test', 'one-time-code', 'local-state' );
	maca_assert( is_wp_error( $rejected_exchange ) && 'cloud_authorization_exchange_failed' === $rejected_exchange->get_error_code(), 'Behavior: an exchange without a nonempty string key cannot reuse the old connection.' );
}

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 409 ),
	'headers'  => array( 'Content-Type' => 'application/json' ),
	'body'     => wp_json_encode(
		array(
			'status'     => 'error',
			'error_code' => 'service.site_limit_exceeded',
			'message'    => 'site limit exceeded',
			'data'       => array(),
		)
	),
);
$capacity_error = $authorization_exchange->invoke(
	null,
	'https://cloud.example.test',
	'one-time-code',
	'local-state'
);
maca_assert(
	is_wp_error( $capacity_error )
	&& false !== strpos( $capacity_error->get_error_message(), 'Turn off another site' )
	&& false === strpos( $capacity_error->get_error_message(), 'service.site_limit_exceeded' ),
	'Behavior: addon authorization surfaces the actionable Cloud active-site limit instead of hiding it as a missing key.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 200 ),
	'headers'  => array( 'Content-Type' => 'application/json' ),
	'body'     => wp_json_encode(
		array(
			'status' => 'ok',
			'data'   => array(
				'cloud_api_key'       => 'mak1_' . rtrim(
					strtr(
						base64_encode(
							wp_json_encode(
								array(
									'site_id' => 'site_inactive',
									'key_id'  => 'key_inactive',
									'secret'  => 'secret_inactive',
								)
							)
						),
						'+/',
						'-_'
					),
					'='
				),
				'activation_state'    => 'inactive',
				'activation_required' => true,
				'activation_reason'   => 'active_site_limit_reached',
			),
		)
	),
);
$inactive_exchange = $authorization_exchange->invoke(
	null,
	'https://cloud.example.test',
	'inactive-code',
	'local-state'
);
maca_assert(
	is_array( $inactive_exchange )
	&& 'inactive' === (string) ( $inactive_exchange['activation_state'] ?? '' )
	&& true === (bool) ( $inactive_exchange['activation_required'] ?? false )
	&& 'active_site_limit_reached' === (string) ( $inactive_exchange['activation_reason'] ?? '' )
	&& '' !== (string) ( $inactive_exchange['cloud_api_key'] ?? '' ),
	'Behavior: a quota-full Cloud exchange still returns the valid connection key and bounded inactive state.'
);

$GLOBALS['maca_http_response_queue'][] = array(
	'response' => array( 'code' => 403 ),
	'headers'  => array( 'Content-Type' => 'application/json' ),
	'body'     => wp_json_encode(
		array(
			'status'     => 'error',
			'error_code' => 'service.wordpress_addon_connection_code_expired',
			'message'    => 'expired',
			'data'       => array(),
		)
	),
);
$expired_error = $authorization_exchange->invoke(
	null,
	'https://cloud.example.test',
	'expired-code',
	'local-state'
);
maca_assert(
	is_wp_error( $expired_error )
	&& false !== strpos( $expired_error->get_error_message(), 'Click Connect again' )
	&& false === strpos( $expired_error->get_error_message(), 'service.wordpress_addon_connection_code_expired' ),
	'Behavior: addon authorization preserves a non-secret Cloud error code and gives an expired-flow recovery action.'
);

maca_reset_test_state();
$http_before_render = count( $GLOBALS['maca_http_requests'] );
ob_start();
Npcink_Cloud_Settings_Page::render();
$rendered = (string) ob_get_clean();

maca_assert(
	false !== strpos( $rendered, 'Npcink Cloud Addon' )
	&& 1 === substr_count( $rendered, '>Connect this site</button>' )
	&& str_contains( $rendered, 'Free credits belong to the selected account, not this site.' )
	&& str_contains( $rendered, 'Review Cloud privacy and data retention information' )
	&& false !== strpos( $rendered, 'npcink_cloud_addon_start_auth' )
	&& $http_before_render === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: the representative unconfigured admin render explains account-owned Free service and performs zero outbound HTTP requests.'
);

$tab_url_builder = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'tab_url' );
$page_form_action_builder = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'page_form_action_url' );
$tab_url_builder->setAccessible( true );
$page_form_action_builder->setAccessible( true );
maca_assert(
	'https://wordpress.example.test/wp-admin/options-general.php?page=npcink-cloud-addon&tab=checks' === $tab_url_builder->invoke( null, 'checks' )
	&& 'https://wordpress.example.test/wp-admin/options-general.php' === $page_form_action_builder->invoke( null ),
	'Behavior: standalone settings links and GET forms stay on the registered options-general.php page.'
);

$settings_page_source = file_get_contents( MACA_TEST_ROOT . '/includes/class-cloud-settings-page.php' );
$settings_actions_source = file_get_contents( MACA_TEST_ROOT . '/includes/class-cloud-settings-actions.php' );
$permissions_script_source = file_get_contents( MACA_TEST_ROOT . '/assets/admin-permissions.js' );
maca_assert(
	is_string( $settings_page_source )
	&& is_string( $settings_actions_source )
	&& is_string( $permissions_script_source )
	&& false !== strpos( $settings_actions_source, 'set_local_permission_feedback' )
	&& false !== strpos( $settings_actions_source, 'redirect_to_local_permission' )
	&& false !== strpos( $settings_page_source, 'data-npcink-local-permission-feedback' )
	&& false !== strpos( $permissions_script_source, "form.setAttribute( 'aria-busy', 'true' )" )
	&& false !== strpos( $permissions_script_source, 'scrollIntoView' ),
	'Behavior: local permission switches expose a saving state, row-level feedback, and focus restoration after redirect.'
);

$set_admin_notice = new ReflectionMethod( Npcink_Cloud_Settings_Actions::class, 'set_admin_notice' );
$set_local_permission_feedback = new ReflectionMethod( Npcink_Cloud_Settings_Actions::class, 'set_local_permission_feedback' );
if ( PHP_VERSION_ID < 80100 ) {
	$set_admin_notice->setAccessible( true );
	$set_local_permission_feedback->setAccessible( true );
}
maca_reset_test_state();
$set_admin_notice->invoke( null, 'success', 'Settings saved.' );
$notice_key = 'npcink_cloud_notice_' . get_current_user_id();
$notice_expiration = (int) ( $GLOBALS['maca_transient_expirations'][ $notice_key ] ?? 0 );
$notice = Npcink_Cloud_Settings_Actions::get_admin_notice();
$set_local_permission_feedback->invoke( null, 'error', 'Permission failed.', 'wordpress_ai_connector' );
$permission_feedback_key = 'npcink_cloud_permission_feedback_' . get_current_user_id();
$permission_feedback_expiration = (int) ( $GLOBALS['maca_transient_expirations'][ $permission_feedback_key ] ?? 0 );
$permission_feedback = Npcink_Cloud_Settings_Actions::get_local_permission_feedback();
maca_assert(
	60 === $notice_expiration
	&& 'success' === (string) ( $notice['type'] ?? '' )
	&& false === get_transient( $notice_key )
	&& 60 === $permission_feedback_expiration
	&& 'wordpress_ai_connector' === (string) ( $permission_feedback['permission'] ?? '' )
	&& false === get_transient( $permission_feedback_key ),
	'Behavior: admin notices and local permission feedback retain a 60-second TTL and are consumed once.'
);

$set_admin_notice->invoke( null, 'info', 'Recovery scheduled.' );
$render_admin_notice = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_admin_notice' );
if ( PHP_VERSION_ID < 80100 ) {
	$render_admin_notice->setAccessible( true );
}
ob_start();
$render_admin_notice->invoke( null );
$scheduled_notice_html = (string) ob_get_clean();
maca_assert(
	false !== strpos( $scheduled_notice_html, 'notice-info' ) && false === strpos( $scheduled_notice_html, 'notice-error' ),
	'Behavior: scheduled recovery renders an informational notice instead of success or failure styling.'
);

maca_reset_test_state();
maca_seed_settings( false );
( static function (): void {
	$render = static function ( string $tab ): string {
		$_GET['tab'] = $tab;
		ob_start();
		Npcink_Cloud_Settings_Page::render();
		return (string) ob_get_clean();
	};
	foreach ( array( false, true ) as $verified ) {
		maca_reset_test_state();
		if ( $verified ) { maca_seed_settings( true ); }
		$normal = $render( $verified ? 'connection' : 'connect' );
		$dom = new DOMDocument();
		@$dom->loadHTML( $normal );
		$xpath = new DOMXPath( $dom );
		maca_assert( $verified
			? 1 === $xpath->query( '//details[not(@open) and summary="Developer settings"]//input[@type="password"]' )->length
			: ( str_contains( $normal, 'tab=developer' ) && 0 === $xpath->query( '//input[@type="password" or @type="url"]' )->length ),
			'First connection links out; management keeps developer controls folded.' );
		if ( ! $verified ) {
			foreach ( array( 'connection', 'checks' ) as $link ) {
				maca_assert( str_contains( $render( $link ), 'Connect this site first' ) && ! str_contains( $normal, 'Connect this site first' ), 'Explain only unavailable deep links.' );
			}
		}
		@$dom->loadHTML( $render( 'developer' ) );
		$xpath = new DOMXPath( $dom );
		maca_assert( 1 === $xpath->query( '//details[@open and summary="Developer settings"]' )->length
			&& 1 === $xpath->query( '//form[input[@name="_wpnonce" and @value="nonce-npcink_cloud_addon_save"]][.//input[@name="base_url" and @type="hidden" and @value=""]]//input[@name="api_key" and @type="password" and @value="" and @required]' )->length
			&& 1 === $xpath->query( '//form[input[@name="_wpnonce" and @value="nonce-npcink_cloud_addon_start_custom_auth"]][not(.//input[@name="api_key"])]//input[@name="self_hosted_base_url" and @required]' )->length
			&& 1 === $xpath->query( '//input[@type="url"]' )->length
			&& 1 === $xpath->query( '//details[not(@open)]//input[@name="api_key"]' )->length
			&& ! $GLOBALS['maca_http_requests'], 'Developer: independent manual and browser authorization forms, no secret prefill or HTTP.' );
		$_GET['method'] = 'recovery';
		$_GET['tab'] = 'developer';
		ob_start();
		Npcink_Cloud_Settings_Page::render();
		@$dom->loadHTML( (string) ob_get_clean() );
		$xpath = new DOMXPath( $dom );
		maca_assert( 1 === $xpath->query( '//input[@type="url"]' )->length
			&& 1 === $xpath->query( '//form[.//input[@type="url" and @name="base_url" and @required]][.//input[@name="api_key"]]//button[not(@disabled)]' )->length,
			'Developer: no-script recovery keeps a single required address and works without the browser form.' );
		unset( $_GET['method'] );
	}
	$GLOBALS['maca_manage_options'] = false;
	maca_assert( '' === $render( 'developer' ), 'Developer: direct link still requires manage_options.' );
	unset( $_GET['tab'], $GLOBALS['maca_manage_options'] );
	maca_reset_test_state();
	maca_seed_settings( false );
} )();
$failed_settings = Npcink_Cloud_Addon_Settings::get_settings();
$failed_settings['last_verification_error'] = 'Cloud connection failed once.';
Npcink_Cloud_Addon_Settings::write_settings( $failed_settings );
ob_start();
Npcink_Cloud_Settings_Page::render();
$failed_rendered = (string) ob_get_clean();

maca_assert(
	1 === substr_count( $failed_rendered, 'The connection has a problem' )
	&& ! str_contains( $failed_rendered, 'Cloud connection failed once.' )
	&& str_contains( $failed_rendered, 'Send feedback to support' ) && str_contains( $failed_rendered, 'Check again' ),
	'Connection failure: show the problem once with retry and feedback instead of stored diagnostics.'
);
$_GET['tab'] = 'connection';
ob_start();
Npcink_Cloud_Settings_Page::render();
$recovery_html = (string) ob_get_clean();
unset( $_GET['tab'] );
maca_assert(
	str_contains( $recovery_html, 'Check again' ) && str_contains( $recovery_html, 'Developer settings' )
	&& str_contains( $recovery_html, 'npcink-cloud-developer npcink-cloud-fold' ) && ! str_contains( $recovery_html, 'npcink-cloud-timeout' )
	&& ! str_contains( $recovery_html, 'configured_unavailable' ) && ! str_contains( $recovery_html, 'Cloud connection failed once.' ),
	'Connection recovery folds developer settings without technical failure details or timeout tuning.'
);

maca_reset_test_state();
maca_seed_settings( false );
$inactive_render_settings = Npcink_Cloud_Addon_Settings::get_settings();
$inactive_render_settings['activation_state'] = 'inactive';
$inactive_render_settings['activation_reason'] = 'cloud_site_inactive';
Npcink_Cloud_Addon_Settings::write_settings( $inactive_render_settings );
ob_start();
Npcink_Cloud_Settings_Page::render();
$inactive_rendered = (string) ob_get_clean();

maca_assert(
	false !== strpos( $inactive_rendered, 'This site needs to be turned on in Npcink Cloud' )
	&& false !== strpos( $inactive_rendered, 'Open Npcink Cloud' )
	&& false !== strpos( $inactive_rendered, 'Check activation again' )
	&& false === strpos( $inactive_rendered, 'Signed verification failed' ),
	'Behavior: an inactive bound site renders activation recovery actions without calling it a signature failure.'
);
maca_assert(
	1 === substr_count( $inactive_rendered, 'class="npcink-cloud-authorization-form"' )
	&& false !== strpos( $inactive_rendered, Npcink_Cloud_Settings_Actions::ACTION_START_AUTH )
	&& 0 === preg_match( '/<form class="npcink-cloud-authorization-form"[^>]*target=/', $inactive_rendered ),
	'Behavior: inactive-site recovery starts a fresh same-tab authorization handoff so Cloud can return and verify activation.'
);

maca_reset_test_state();
maca_seed_settings( true );
$http_before_overview = count( $GLOBALS['maca_http_requests'] );
ob_start();
Npcink_Cloud_Settings_Page::render();
$overview_rendered = (string) ob_get_clean();

maca_assert(
	false !== strpos( $overview_rendered, 'data-npcink-entitlement-state' )
	&& false !== strpos( $overview_rendered, 'data-npcink-entitlement-summary' )
	&& false !== strpos( $overview_rendered, 'npcink-cloud-site-knowledge-summary' )
	&& false !== strpos( $overview_rendered, 'Account usage this period' )
	&& false !== strpos( $overview_rendered, 'Site Knowledge' )
	&& false === strpos( $overview_rendered, 'Remaining knowledge documents' )
	&& false === strpos( $overview_rendered, 'Privacy settings' )
	&& false === strpos( $overview_rendered, 'Monitoring needs attention' )
	&& ! str_contains( $overview_rendered, 'npcink-cloud-subtitle' )
	&& ! str_contains( $overview_rendered, 'tab=developer' )
	&& str_contains( $overview_rendered, 'Help and feedback' )
	&& strpos( $overview_rendered, 'More settings' ) > strpos( $overview_rendered, 'npcink-cloud-feature-settings' )
	&& $http_before_overview === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: verified Overview keeps only current usage and Site Knowledge enablement/status without monitoring or capacity detail.'
);

$overview_fragments = Npcink_Cloud_Settings_Page::get_admin_status_fragments( true );
maca_assert(
	1 === substr_count( $overview_rendered, 'id="npcink-cloud-local-permission-site-knowledge-delivery-enabled"' )
	&& false === strpos( (string) $overview_fragments['knowledge'], 'data-npcink-local-permission' )
	&& false === strpos( (string) $overview_fragments['knowledge'], 'Manage excluded content' ),
	'Behavior: knowledge refresh replaces status and contextual links without replacing or duplicating the immediate-save switch.'
);

$tab_labels_renderer = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'allowed_tabs' );
if ( PHP_VERSION_ID < 80100 ) {
	$tab_labels_renderer->setAccessible( true );
}
maca_set_site_knowledge_delivery_enabled( false );
$tabs_without_site_knowledge = $tab_labels_renderer->invoke(
	null,
	true,
	Npcink_Cloud_Addon_Settings::get_credential_state()
);
maca_set_site_knowledge_delivery_enabled( true );
$tabs_with_site_knowledge = $tab_labels_renderer->invoke(
	null,
	true,
	Npcink_Cloud_Addon_Settings::get_credential_state()
);
maca_assert(
	$tabs_without_site_knowledge === $tabs_with_site_knowledge && array( 'permissions', 'checks', 'connection' ) === $tabs_with_site_knowledge,
	'Behavior: verified navigation is Overview, Checks, and Connection without a Site Knowledge or Advanced tab.'
);

update_option(
	Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION,
	array(
		'post_ids' => range( 1, 50 ),
		'attempts' => 0,
	),
	false
);
ob_start();
Npcink_Cloud_Settings_Page::render();
$buffered_overview_rendered = (string) ob_get_clean();
maca_assert(
	! str_contains( $buffered_overview_rendered, '/portal/support?' )
	&& false === strpos( $buffered_overview_rendered, 'public changes awaiting delivery' ),
	'Behavior: routine Site Knowledge delivery buffering stays automatic and does not appear as an Overview warning.'
);
delete_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION );

$get_active_tab = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'get_active_tab' );
$checks_renderer = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_diagnostic_checks' );
$connection_renderer = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_connection_page' );
if ( PHP_VERSION_ID < 80100 ) {
	$get_active_tab->setAccessible( true );
	$checks_renderer->setAccessible( true );
	$connection_renderer->setAccessible( true );
}
$_GET = array();
maca_assert(
	'permissions' === $get_active_tab->invoke( null, true, array( 'verified' => true ) ),
	'Behavior: default verified tab is Overview.'
);
$_GET['tab'] = 'advanced';
$_GET['view'] = 'service';
maca_assert(
	'permissions' === $get_active_tab->invoke( null, true, array( 'verified' => true ) ),
	'Behavior: legacy advanced&view=service deep-links to Overview.'
);
$_GET['view'] = 'checks';
maca_assert(
	'checks' === $get_active_tab->invoke( null, true, array( 'verified' => true ) ),
	'Behavior: legacy advanced&view=checks deep-links to Checks.'
);
$_GET['view'] = 'connection';
maca_assert(
	'connection' === $get_active_tab->invoke( null, true, array( 'verified' => true ) ),
	'Behavior: legacy advanced&view=connection deep-links to Connection.'
);
unset( $_GET['view'] );
$_GET['tab'] = 'site_knowledge';
maca_assert(
	'permissions' === $get_active_tab->invoke( null, true, array( 'verified' => true ) ),
	'Behavior: legacy tab=site_knowledge deep-links to Overview.'
);
unset( $_GET['tab'] );

ob_start();
$checks_renderer->invoke(
	null,
	Npcink_Cloud_Addon_Settings::get_settings(),
	Npcink_Cloud_Addon_Settings::get_credential_state(),
	array( 'available' => false ),
	Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()
);
$checks_rendered = (string) ob_get_clean();
maca_assert(
	false !== strpos( $checks_rendered, 'npcink-cloud-checks-simple' )
	&& false !== strpos( $checks_rendered, 'Send feedback to support' )
	&& false === strpos( $checks_rendered, 'Copy troubleshooting information' )
	&& false === strpos( $checks_rendered, 'Technical details' )
	&& false === strpos( $checks_rendered, 'Check connection and account access' )
	&& false === strpos( $checks_rendered, 'Monitoring needs attention' ),
	'Behavior: Checks is a thin feedback-oriented surface without technical instructions, raw diagnostics, or generation tests.'
);

foreach ( array(
	'healthy' => array(),
	'delayed' => array( 'delivery_enabled' => true, 'reconcile_overdue' => true ),
	'other error' => array( 'last_error_code' => 'failed' ),
) as $case => $health ) {
	ob_start();
	$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'available' => true ), $health );
	$html = (string) ob_get_clean();
	maca_assert(
		( 'delayed' === $case ) === str_contains( $html, 'Automatic updates are delayed. AI may not find recent content.' )
		&& ( 'healthy' === $case ) === str_contains( $html, 'Everything looks connected.' )
		&& 1 === substr_count( $html, 'Send feedback to support' ),
		'Checks uses the page snapshot and one support action: ' . $case
	);
}

$_GET['support'] = 'ai-error';
ob_start();
$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'available' => false ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
$support_landing = (string) ob_get_clean();
unset( $_GET['support'] );
maca_assert(
	false === strpos( $support_landing, 'npcink-cloud-checks-more' )
	&& false === strpos( $support_landing, 'npcink-cloud-copy-troubleshooting' )
	&& false === strpos( $checks_rendered, 'npcink-cloud-checks-more' ),
	'Behavior: Checks no longer opens a technical troubleshooting disclosure from editor support links.'
);

$before_localized = count( $GLOBALS['maca_localized_scripts'] );
$before_error = get_option( Npcink_Cloud_WordPress_AI_Connector::LAST_AI_ERROR_OPTION, array() );
Npcink_Cloud_WordPress_AI_Connector::enqueue_editor_error_actions( 'plugins.php' );
maca_assert( $before_localized === count( $GLOBALS['maca_localized_scripts'] ), 'Editor error actions: unrelated admin screens enqueue no notice navigation.' );
Npcink_Cloud_WordPress_AI_Connector::enqueue_editor_error_actions( 'post.php' );
$error_rules = end( $GLOBALS['maca_localized_scripts'] )['data']['rules'];
maca_assert(
	12 === count( $error_rules )
	&& str_contains( $error_rules[1]['url'], 'tab=checks' ) && str_ends_with( $error_rules[1]['url'], '#npcink-cloud-checks-actions' )
	&& 'There are not enough AI credits for this task.' === $error_rules[4]['message']
	&& str_ends_with( $error_rules[4]['url'], '/portal/billing' ) && $error_rules[4]['url'] === $error_rules[5]['url']
	&& str_ends_with( $error_rules[6]['url'], '/portal/support?new=1&topic=ai&site=site_test' )
	&& $before_error === get_option( Npcink_Cloud_WordPress_AI_Connector::LAST_AI_ERROR_OPTION, array() ),
	'Editor error actions: connection, billing and troubleshooting have specific routes; building navigation never records a new AI failure.'
);
$GLOBALS['maca_manage_options'] = false;
Npcink_Cloud_WordPress_AI_Connector::enqueue_editor_error_actions( 'post-new.php' );
$restricted_rules = end( $GLOBALS['maca_localized_scripts'] )['data']['rules'];
unset( $GLOBALS['maca_manage_options'] );
maca_assert(
	array() === array_filter( $restricted_rules, static fn( $rule ) => '' !== $rule['url'] )
	&& $error_rules[4]['messages'] === $restricted_rules[4]['messages']
	&& $error_rules[4]['message'] . ' Ask your site administrator to check the available AI credits.' === $restricted_rules[4]['message']
	&& str_contains( $restricted_rules[1]['message'], 'Ask your site administrator' ),
	'Editor error actions: non-administrators get no inaccessible settings or account link and receive an explicit administrator handoff.'
);
ob_start();
$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'state' => 'unavailable' ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
$failed_checks = (string) ob_get_clean();
$failed_doc = new DOMDocument();
@$failed_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $failed_checks );
$failed_xpath = new DOMXPath( $failed_doc );
$support_href = $failed_xpath->evaluate( 'string(//a[normalize-space(.)="Contact support"]/@href)' );
maca_assert(
	false === strpos( $failed_checks, 'Copy troubleshooting information' )
	&& false === strpos( $failed_checks, 'Technical details' )
	&& false === strpos( $failed_checks, 'cloud_runtime_' ),
	'Checks failure: the page stays feedback-oriented and hides copyable diagnostics and implementation codes.'
);

ob_start();
$connection_renderer->invoke(
	null,
	Npcink_Cloud_Addon_Settings::get_settings(),
	Npcink_Cloud_Addon_Settings::get_credential_state(),
	true
);
$connection_rendered = (string) ob_get_clean();
maca_assert(
	false !== strpos( $connection_rendered, 'Change account' )
	&& false !== strpos( $connection_rendered, 'Connected Cloud identity' )
	&& false === strpos( $connection_rendered, 'npcink-cloud-checks-table' )
	&& false !== strpos( $connection_rendered, 'npcink-cloud-connection-management' )
	&& false !== strpos( $connection_rendered, 'Change account or disconnect' )
	&& false === strpos( $connection_rendered, '<h3>Connection management</h3>' )
	&& ! str_contains( $connection_rendered, 'npcink-cloud-manual-fallback' )
	&& str_contains( $connection_rendered, 'npcink-cloud-developer npcink-cloud-fold' )
	&& false === strpos( $connection_rendered, 'npcink-cloud-secondary-tabs' ),
	'Behavior: Connection tab renders identity plus connection management without secondary tabs or checks.'
);

// Overview includes entitlement details after the merge.
ob_start();
Npcink_Cloud_Settings_Page::render();
$overview_with_entitlement = (string) ob_get_clean();
maca_assert(
	false === strpos( $overview_with_entitlement, 'No additional entitlement parameters were returned by Cloud.' )
	&& false === strpos( $overview_with_entitlement, 'View AI credit details in Cloud' )
	&& false !== strpos( $overview_with_entitlement, 'Account usage this period' )
	&& (
		false === strpos( $overview_with_entitlement, 'npcink-cloud-entitlement-block' )
		|| false !== strpos( $overview_with_entitlement, 'npcink-cloud-overview-entitlements' )
	)
	&& (
		false === strpos( $overview_with_entitlement, 'npcink-cloud-entitlement-more' )
		|| (
			false !== strpos( $overview_with_entitlement, 'Credit and capacity details' )
			&& false === strpos( $overview_with_entitlement, 'npcink-cloud-entitlement-more" open' )
			&& false === strpos( $overview_with_entitlement, 'npcink-cloud-entitlement-more open' )
		)
	),
	'Behavior: Overview skips empty entitlement copy; extra limits fold under Credit and capacity details when present.'
);


$connection_identity_renderer = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_connection_identity' );
if ( PHP_VERSION_ID < 80100 ) {
	$connection_identity_renderer->setAccessible( true );
}
ob_start();
$connection_identity_renderer->invoke(
	null,
	Npcink_Cloud_Addon_Settings::get_settings(),
	Npcink_Cloud_Addon_Settings::get_credential_state(),
	array(
		'package_label' => 'free',
		'available' => true,
	)
);
$connection_identity_rendered = (string) ob_get_clean();
maca_assert(
	false !== strpos( $connection_identity_rendered, 'Connected Cloud identity' )
	&& false === strpos( $connection_identity_rendered, 'Last connection verification' )
	&& false === strpos( $connection_identity_rendered, 'Plan' )
	&& false !== strpos( $connection_identity_rendered, 'View connected account' )
	&& false !== strpos( $connection_identity_rendered, '/portal/sites/site_test' )
	&& false === strpos( $connection_identity_rendered, 'Site ID' )
	&& false === strpos( $connection_identity_rendered, 'Key ID' ),
	'Behavior: Connection identity shows a site-scoped Cloud account entry without a plan or split credential identifiers.'
);

$connection_management_renderer = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_connection_management' );
if ( PHP_VERSION_ID < 80100 ) {
	$connection_management_renderer->setAccessible( true );
}

$http_before_connection_management = count( $GLOBALS['maca_http_requests'] );
ob_start();
$connection_management_renderer->invoke(
	null,
	Npcink_Cloud_Addon_Settings::get_settings()
);
$connection_management_rendered = (string) ob_get_clean();

maca_assert(
	false !== strpos( $connection_management_rendered, 'Change account or disconnect' )
	&& false !== strpos( $connection_management_rendered, 'Change account' )
	&& false !== strpos( $connection_management_rendered, 'npcink_cloud_addon_change_account' )
	&& false !== strpos( $connection_management_rendered, 'button-link' )
	&& false !== strpos( $connection_management_rendered, 'Disconnect this site' )
	&& false !== strpos( $connection_management_rendered, 'Your data stays in Npcink Cloud.' )
		&& false !== strpos( $connection_management_rendered, 'js_confirmation' )
		&& false !== strpos( $connection_management_rendered, 'noscript_confirmation' )
		&& false !== strpos( $connection_management_rendered, 'Confirm local disconnect before submitting.' )
		&& false !== strpos( $connection_management_rendered, 'Please confirm before changing the account.' )
	&& false === strpos( $connection_management_rendered, 'Check connection' )
	&& false === strpos( $connection_management_rendered, 'Re-verify and refresh' )
	&& strpos( $connection_management_rendered, 'Change account' ) < strpos( $connection_management_rendered, 'Disconnect this site' )
	&& $http_before_connection_management === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: Connection Management presents one Cloud account action and separates the local destructive action without Cloud HTTP.'
);

$monitoring_settings = Npcink_Cloud_Addon_Settings::get_settings();
Npcink_Cloud_Addon_Settings::write_local_permission( $monitoring_settings, 'monitoring_enabled', true );
ob_start();
$connection_management_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings() );
$monitoring_management_rendered = (string) ob_get_clean();
Npcink_Cloud_Addon_Settings::write_local_permission( Npcink_Cloud_Addon_Settings::get_settings(), 'monitoring_enabled', false );
maca_assert(
	false !== strpos( $monitoring_management_rendered, 'Stop sending anonymous diagnostics' )
	&& false !== strpos( $monitoring_management_rendered, 'npcink_cloud_addon_update_local_permission' )
	&& false !== strpos( $monitoring_management_rendered, 'name="enabled" value="0"' ),
	'Behavior: an opted-in administrator can revoke anonymous diagnostics from the deep Connection management surface.'
);

ob_start();
$connection_management_renderer->invoke(
	null,
	Npcink_Cloud_Addon_Settings::get_settings(),
	true
);
$connection_management_attention = (string) ob_get_clean();
maca_assert(
	false !== strpos( $connection_management_attention, 'Check connection' )
	&& false !== strpos( $connection_management_attention, 'Change account' ),
	'Behavior: Connection Management reuses Check connection when service needs attention.'
);

$settings_page_source = (string) file_get_contents( MACA_TEST_ROOT . '/includes/class-cloud-settings-page.php' );
maca_assert(
	false === strpos( $settings_page_source, 'render_site_knowledge_article_coverage' )
		&& false === strpos( $settings_page_source, 'data-npcink-site-knowledge-article-coverage' ),
	'Behavior: Site Knowledge settings do not render the retired article coverage anchor.'
);

$privacy_policy_url_method = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'privacy_policy_url' );
if ( PHP_VERSION_ID < 80100 ) {
	$privacy_policy_url_method->setAccessible( true );
}
	$GLOBALS['maca_locale'] = 'zh_CN';
$zh_privacy_policy_url = (string) $privacy_policy_url_method->invoke( null );
$GLOBALS['maca_locale'] = 'en_US';
$en_privacy_policy_url = (string) $privacy_policy_url_method->invoke( null );
maca_assert(
	'https://cloud.npc.ink/terms/zh/privacy.html' === $zh_privacy_policy_url
		&& 'https://cloud.npc.ink/terms/en/privacy.html' === $en_privacy_policy_url,
	'Behavior: the Cloud privacy link follows the fixed Chinese or English administrator locale.'
);
$GLOBALS['maca_locale'] = 'en_US';

$disconnect_confirmation_method = new ReflectionMethod( Npcink_Cloud_Settings_Actions::class, 'has_disconnect_confirmation' );
if ( PHP_VERSION_ID < 80100 ) {
	$disconnect_confirmation_method->setAccessible( true );
}
$_POST = array();
$missing_disconnect_confirmation = (bool) $disconnect_confirmation_method->invoke( null );
$_POST = array( 'js_confirmation' => '1' );
$js_disconnect_confirmation = (bool) $disconnect_confirmation_method->invoke( null );
$_POST = array( 'noscript_confirmation' => '1' );
$noscript_disconnect_confirmation = (bool) $disconnect_confirmation_method->invoke( null );
$_POST = array();
maca_assert(
	! $missing_disconnect_confirmation && $js_disconnect_confirmation && $noscript_disconnect_confirmation,
	'Behavior: disconnect requires an explicit confirmation marker from either the JS or noscript form path.'
);

$site_knowledge_renderer = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_site_knowledge_summary' );
if ( PHP_VERSION_ID < 80100 ) {
	$site_knowledge_renderer->setAccessible( true );
}
Npcink_Cloud_Entitlement_Summary::cache_summary_from_response(
	array(
		'data' => array(
			'package' => 'Pro',
			'quota_summary' => array(
				'resource_limits' => array(
					array(
						'key' => 'media_images',
						'used' => 320,
						'limit' => 5000,
						'remaining' => 4680,
						'status' => 'ok',
						'unit' => 'image',
					),
				),
			),
		),
	),
	Npcink_Cloud_Addon_Settings::get_settings()
);

$normalize_capacity = new ReflectionMethod( Npcink_Cloud_Entitlement_Summary::class, 'normalize_media_image_capacity' );
$format_capacity = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'format_image_capacity' );
$normalize_capacity->setAccessible( true );
$format_capacity->setAccessible( true );
$capacity = $normalize_capacity->invoke( null, array( array( 'key' => 'media_images', 'unit' => 'image', 'used' => 2000, 'remaining' => 0, 'limit' => 0, 'limit_source' => 'per_site' ) ) );
maca_assert( __( 'Limited per site', 'npcink-cloud-addon' ) === $format_capacity->invoke( null, array( 'media_image_capacity' => $capacity ) ), 'Per-site capacity is not unlimited.' );
ob_start();
$site_knowledge_renderer->invoke( null, array( 'delivery_enabled' => true, 'index_pause' => 'index_budget_exhausted' ), Npcink_Cloud_Addon_Settings::get_settings(), true );
$paused_html = (string) ob_get_clean();
maca_assert( str_contains( $paused_html, 'value="continue"' ) && ! str_contains( $paused_html, 'value="start"' ), 'Paused history offers explicit continuation instead of restarting.' );

$http_before_site_knowledge = count( $GLOBALS['maca_http_requests'] );
ob_start();
$site_knowledge_renderer->invoke(
	null,
	Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot(),
	Npcink_Cloud_Addon_Settings::get_settings(),
	true
);
$site_knowledge_rendered = (string) ob_get_clean();

maca_assert(
	false !== strpos( $site_knowledge_rendered, 'id="npcink-cloud-site-knowledge"' )
	&& false === strpos( $site_knowledge_rendered, 'Manage excluded content' )
	&& false === strpos( $site_knowledge_rendered, 'View knowledge base in Cloud' )
	&& false === strpos( $site_knowledge_rendered, 'Technical delivery information' )
	&& false === strpos( $site_knowledge_rendered, 'data-npcink-site-knowledge-usage' )
	&& $http_before_site_knowledge === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: healthy Site Knowledge shows only the compact local status/consent surface without quota, exclusion, or Cloud operator details.'
);

$status_cache_key = 'npcink_cloud_site_knowledge_status_' . md5(
	implode(
		'|',
		array(
			(string) Npcink_Cloud_Addon_Settings::get_settings()['base_url'],
			(string) Npcink_Cloud_Addon_Settings::get_settings()['site_id'],
			(string) Npcink_Cloud_Addon_Settings::get_settings()['key_id'],
		)
	)
);
$GLOBALS['maca_transients'][ $status_cache_key ] = array(
	'available' => true,
	'state' => 'fresh',
	'indexed_documents' => 0,
	'max_documents' => 10000,
	'remaining_documents' => 10000,
	'document_percent' => 0,
	'quota_status' => 'ok',
	'fresh_until' => gmdate( 'Y-m-d H:i:s', time() + 1800 ) . ' UTC',
);
ob_start();
$site_knowledge_renderer->invoke(
	null,
	Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot(),
	Npcink_Cloud_Addon_Settings::get_settings(),
	true
);
$empty_index_rendered = (string) ob_get_clean();
maca_assert(
	false !== strpos( $empty_index_rendered, 'Start indexing' )
	&& false === strpos( $empty_index_rendered, 'Knowledge base maintenance' )
	&& false === strpos( $empty_index_rendered, 'Rebuild index' )
	&& false === strpos( $empty_index_rendered, 'Delete site index' ),
	'Behavior: an unbuilt knowledge base offers the initial indexing bootstrap only, with rebuild and delete lifecycle intents left to Cloud.'
);

$GLOBALS['maca_transients'][ $status_cache_key ]['indexed_documents'] = 500;
$GLOBALS['maca_transients'][ $status_cache_key ]['remaining_documents'] = 9500;
ob_start();
$site_knowledge_renderer->invoke(
	null,
	Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot(),
	Npcink_Cloud_Addon_Settings::get_settings(),
	true
);
$built_index_rendered = (string) ob_get_clean();
maca_assert(
	false === strpos( $built_index_rendered, 'Start indexing' )
	&& false !== strpos( $built_index_rendered, 'data-npcink-site-knowledge-refresh' ) && false === strpos( $built_index_rendered, 'npcink-cloud-knowledge-state' )
	&& false === strpos( $built_index_rendered, 'Ready to index' ),
	'Behavior: the initial indexing bootstrap disappears once the knowledge base has been built.'
);

// A Cloud sample gap is not proof that a job is running; excluded content can be absent.
$GLOBALS['maca_transients'][ $status_cache_key ]['article_coverage'] = array( 'not_indexed_count' => 1, 'has_more' => true );
$idle_delivery = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
$idle_delivery['buffer_count'] = 0;
$idle_delivery['maintenance_status'] = 'completed';
$idle_delivery['maintenance_active'] = false;
$active = array_merge( $idle_delivery, array(
	'manual_delivery' => true, 'maintenance_active' => true, 'maintenance_status' => 'delivering',
	'last_index_action' => 'start', 'last_index_action_status' => 'delivering',
	'last_index_action_sent_count' => 12, 'last_index_action_selected_count' => 60,
) );
ob_start();
$site_knowledge_renderer->invoke( null, $active, Npcink_Cloud_Addon_Settings::get_settings(), true );
$progress_html = (string) ob_get_clean();
maca_assert( str_contains( $progress_html, 'Delivery progress: 12 of 60 items' ) && str_contains( $progress_html, '<progress max="100" value="20"' ) && ! str_contains( $progress_html, '>Start indexing<' ), 'Active progress uses confirmed items, not mutable batch counts or quota.' );
$heartbeat = static function () {
	return Npcink_Cloud_Settings_Page::delivery_heartbeat( array(), array( 'npcink_delivery' => '1' ), 'settings_page_npcink-cloud-addon' );
};
$GLOBALS['maca_manage_options'] = false;
maca_assert( ! $heartbeat(), 'Heartbeat requires administrator capability.' );
$GLOBALS['maca_manage_options'] = true;
$option = Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION;
$original_options = $GLOBALS['maca_options'];
$requests_before = count( $GLOBALS['maca_http_requests'] );
foreach ( array( 'queued', 'delivering', 'retrying', 'blocked', 'completed' ) as $phase ) {
	$active['last_index_action_status'] = $phase;
	$GLOBALS['maca_options'][ $option ] = $active;
	$payload = $heartbeat()['npcink_delivery'];
	maca_assert( 20 === $payload['percent'] && 4 === count( $payload ) && $payload['finished'] === in_array( $phase, array( 'blocked', 'completed' ), true ) && ( 'retrying' !== $phase || str_contains( $payload['note'], 'retry automatically' ) ), 'Local heartbeat projection: ' . $phase );
}
$hook = Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK;
$saved_events = $GLOBALS['maca_scheduled_events'];
$GLOBALS['maca_scheduled_events'][ $hook ] = time() - 180;
$GLOBALS['maca_options'][ $option ]['last_index_action_status'] = 'delivering';
maca_assert( str_contains( $heartbeat()['npcink_delivery']['note'], 'quiet sites' ) && $GLOBALS['maca_scheduled_events'][ $hook ] < time(), 'Heartbeat explains overdue work without running or rescheduling it.' );
$GLOBALS['maca_options'][ $option ]['last_index_action_status'] = 'retrying';
maca_assert( str_contains( $heartbeat()['npcink_delivery']['note'], 'retry automatically' ), 'A scheduled retry retains its own explanation.' );
$GLOBALS['maca_scheduled_events'] = $saved_events;
$GLOBALS['maca_options'] = $original_options;
maca_assert( $requests_before === count( $GLOBALS['maca_http_requests'] ), 'Delivery progress never contacts Cloud.' );
// DISABLE_WP_CRON alone does not describe the external runner's health.
$external_health = array_merge( $idle_delivery, array(
	'delivery_enabled' => true, 'wp_cron_disabled' => true, 'reconcile_overdue' => false,
	'last_reconciled_at' => gmdate( 'c', time() - 600 ), 'next_reconcile_at' => gmdate( 'c', time() + 3000 ),
	'next_flush_at' => '', 'buffer_count' => 0, 'maintenance_active' => false,
) );
foreach ( array(
	'healthy' => array(),
	'healthy media' => array( 'status' => 'queued', 'next_flush_at' => gmdate( 'c', time() + 60 ) ),
	'media only without flush' => array( 'status' => 'queued' ),
	'missing evidence' => array( 'last_reconciled_at' => '' ),
	'future success' => array( 'last_reconciled_at' => gmdate( 'c', time() + 600 ) ),
	'overdue reconciliation' => array( 'reconcile_overdue' => true ),
	'missing schedule' => array( 'next_reconcile_at' => '' ),
	'stalled flush' => array( 'next_flush_at' => gmdate( 'c', time() - 3 * HOUR_IN_SECONDS ) ),
	'pending without flush' => array( 'buffer_count' => 1 ),
	'independent error' => array( 'last_delivery_error' => 'failed' ),
) as $case => $override ) {
	ob_start();
	$site_knowledge_renderer->invoke( null, array_merge( $external_health, $override ), Npcink_Cloud_Addon_Settings::get_settings(), true );
	$external_html = (string) ob_get_clean();
	maca_assert( ( ! str_starts_with( $case, 'healthy' ) ) === str_contains( $external_html, 'Send feedback to support' ), 'External schedule: ' . $case );
}
foreach ( array( 'missing' => '', 'late' => gmdate( 'c', time() - 3 * HOUR_IN_SECONDS ), 'scheduled' => gmdate( 'c', time() + 60 ), 'done' => '' ) as $case => $flush ) {
	$paused = array_merge( $external_health, array(
		'delivery_enabled' => false, 'status' => 'disabled', 'media_cleanup_pending' => 'done' !== $case,
		'next_flush_at' => $flush, 'next_reconcile_at' => '', 'reconcile_overdue' => true,
	) );
	$expected_delay = in_array( $case, array( 'missing', 'late' ), true );
	ob_start();
	$site_knowledge_renderer->invoke( null, $paused, Npcink_Cloud_Addon_Settings::get_settings(), true );
	$paused_html = (string) ob_get_clean();
	ob_start();
	$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'available' => true ), $paused );
	$help_html = (string) ob_get_clean();
	foreach ( array( $paused_html, $help_html ) as $panel ) {
		maca_assert( $expected_delay === str_contains( $panel, 'Removal of deleted images from Cloud is delayed.' ) && ! str_contains( $panel, 'Automatic updates are delayed.' ), 'Paused delivery checks removal independently of reconciliation: ' . $case );
	}
}
$idle_delivery['last_delivery_at'] = '2026-11-16T06:30:56Z';
ob_start();
$site_knowledge_renderer->invoke( null, $idle_delivery, Npcink_Cloud_Addon_Settings::get_settings(), true );
$coverage_gap_html = (string) ob_get_clean();
maca_assert(
	false !== strpos( $coverage_gap_html, 'data-npcink-site-knowledge-refresh' ) && false === strpos( $coverage_gap_html, 'npcink-cloud-knowledge-state' )
	&& false !== strpos( $coverage_gap_html, 'Last sent to Cloud:' )
	&& false === strpos( $coverage_gap_html, 'Sending public content' )
	&& false === strpos( $coverage_gap_html, 'Updating automatically' )
	&& false === strpos( $coverage_gap_html, 'Up to date' ),
	'Behavior: sampled Cloud coverage gaps and a completed cursor never claim active updates or indexing completion; the date identifies content sending.'
);
$idle_delivery['buffer_count'] = 2;
ob_start();
$site_knowledge_renderer->invoke( null, $idle_delivery, Npcink_Cloud_Addon_Settings::get_settings(), true );
$waiting_delivery_html = (string) ob_get_clean();
maca_assert(
	false !== strpos( $waiting_delivery_html, 'Content changes are waiting to be sent automatically.' )
	&& false === strpos( $waiting_delivery_html, 'Sending public content' )
	&& false === strpos( $waiting_delivery_html, '>Update knowledge base<' ),
	'Behavior: buffered content is waiting, not already sending, and does not invite duplicate manual recovery.'
);
unset( $GLOBALS['maca_transients'][ $status_cache_key ]['article_coverage'] );

$delivery_time_formatter = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'format_delivery_time' );
if ( PHP_VERSION_ID < 80100 ) { $delivery_time_formatter->setAccessible( true ); }
$calendar_now = strtotime( '2026-11-16T12:00:00Z' );
foreach ( array(
	'2026-11-16T06:30:56Z' => 'Today 06:30',
	'2026-11-15T06:30:56Z' => 'Yesterday 06:30',
	'2026-11-14T06:30:56Z' => '11-14 06:30',
	'2025-11-16T06:30:56Z' => '2025-11-16 06:30',
) as $at => $expected_label ) {
	$formatted = $delivery_time_formatter->invoke( null, $at, $calendar_now );
	maca_assert( $expected_label === $formatted['label'] && 19 === strlen( $formatted['full'] ) && strtotime( $at ) === strtotime( $formatted['iso'] ), 'Delivery time: compact calendar label retains the full timestamp and instant: ' . $expected_label );
}
$new_year_time = $delivery_time_formatter->invoke( null, '2025-12-31T23:59:59Z', strtotime( '2026-01-01T00:01:00Z' ) );
maca_assert( 'Yesterday 23:59' === $new_year_time['label'], 'Delivery time: yesterday crosses the calendar-year boundary.' );
maca_assert( array() === $delivery_time_formatter->invoke( null, '', $calendar_now ) && array() === $delivery_time_formatter->invoke( null, 'not-a-date', $calendar_now ), 'Delivery time: missing or invalid evidence does not manufacture a date.' );
maca_assert(
	false === strpos( $site_knowledge_rendered, 'Let AI reference your public posts and pages when generating content.' )
	&& false === strpos( $overview_rendered, 'npcink-cloud-knowledge-help' )
	&& false === strpos( $overview_rendered, 'Excluded content is not sent.' )
	&& false !== strpos( $coverage_gap_html, '<details class="npcink-cloud-delivery-time" data-npcink-site-knowledge-last-updated>' ),
	'Behavior: normal Site Knowledge copy is minimal and does not expose manual exclusion guidance; failure timestamps remain expandable.'
);

$dropped_status = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
$dropped_status['dropped_count'] = 3;
$dropped_status['last_dropped_at'] = gmdate( 'c' );
$dropped_status['last_delivery_error'] = '';
$dropped_status['last_error_code'] = '';
ob_start();
$site_knowledge_renderer->invoke(
	null,
	$dropped_status,
	Npcink_Cloud_Addon_Settings::get_settings(),
	true
);
$dropped_rendered = (string) ob_get_clean();
$dropped_disabled_settings = Npcink_Cloud_Addon_Settings::get_settings();
$dropped_disabled_settings['site_knowledge_delivery_enabled'] = false;
$dropped_disabled_status = $dropped_status;
$dropped_disabled_status['delivery_enabled'] = false;
ob_start();
$site_knowledge_renderer->invoke( null, $dropped_disabled_status, $dropped_disabled_settings, true );
$dropped_status['dropped_count'] = 0;
$dropped_status['last_dropped_at'] = '';
ob_start();
$site_knowledge_renderer->invoke(
	null,
	$dropped_status,
	Npcink_Cloud_Addon_Settings::get_settings(),
	true
);
$dropped_cleared_rendered = (string) ob_get_clean();
maca_assert(
	false === strpos( $dropped_cleared_rendered, 'were dropped' )
	&& false === strpos( $dropped_cleared_rendered, 'Update again' )
	&& false !== strpos( $dropped_cleared_rendered, 'data-npcink-site-knowledge-refresh' ) && false === strpos( $dropped_cleared_rendered, 'npcink-cloud-knowledge-state' )
	&& false === strpos( $dropped_cleared_rendered, 'All public content is up to date' ),
	'Behavior: the dropped-change recovery entry hides again once the dropped fact is cleared.'
);

// Dropped-content recovery uses the existing Site Knowledge update action.
maca_reset_test_state();
maca_seed_settings( true );
$render_summary = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_connection_summary' );
$render_overview = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_overview_page' );
if ( PHP_VERSION_ID < 80100 ) {
	$render_summary->setAccessible( true );
	$render_overview->setAccessible( true );
}
foreach ( array( array(), array( 'dropped_count' => 1 ), array( 'last_delivery_error' => 'Failed' ), array( 'last_error_code' => 'fixture_failed' ) ) as $delivery ) {
	$settings = Npcink_Cloud_Addon_Settings::get_settings();
	$state = Npcink_Cloud_Addon_Settings::get_credential_state();
	$entitlement = array( 'available' => true, 'stale' => true, 'state' => 'stale' );
	$http_before = count( $GLOBALS['maca_http_requests'] );
	ob_start();
	$render_summary->invoke( null, $settings, $state, $entitlement, $delivery );
	$summary_html = (string) ob_get_clean();
	ob_start();
	$render_overview->invoke( null, $settings, $state, $entitlement, $delivery, true );
	$overview_html = (string) ob_get_clean();
	$dropped = 0 < absint( $delivery['dropped_count'] ?? 0 );
	$sk_auth = '' !== (string) ( $delivery['last_delivery_error'] ?? '' ) || '' !== (string) ( $delivery['last_error_code'] ?? '' );
	if ( empty( $delivery ) ) {
		maca_assert(
			false !== strpos( $summary_html, 'out of date' )
			&& false !== strpos( $summary_html, 'name="action" value="npcink_cloud_addon_save"' )
			&& ! str_contains( $overview_html, '/portal/support?' )
			&& $http_before === count( $GLOBALS['maca_http_requests'] ),
			'Behavior: stale warning renders without Cloud reads and dropped content exposes the Site Knowledge recovery action.'
		);
	} elseif ( $dropped ) {
		// Product drops: knowledge section only; summary still shows independent stale connection.
		maca_assert(
			false !== strpos( $summary_html, 'out of date' )
			&& false !== strpos( $summary_html, 'name="action" value="npcink_cloud_addon_save"' )
			&& false === strpos( $summary_html, 'name="action" value="npcink_cloud_addon_refresh_site_knowledge"' )
			&& 1 === substr_count( $overview_html, '/portal/support?' ) && ! str_contains( $overview_html, 'npcink-cloud-overview-notice' )
			&& $http_before === count( $GLOBALS['maca_http_requests'] ),
			'Behavior: stale warning renders without Cloud reads and dropped content exposes the Site Knowledge recovery action.'
		);
	} else {
		// Site Knowledge delivery failures stay on Overview/Checks and do not
		// turn a successful connection into a duplicate connection warning.
		maca_assert(
			false !== strpos( $summary_html, 'out of date' )
			&& false !== strpos( $summary_html, 'name="action" value="npcink_cloud_addon_save"' )
			&& 1 === substr_count( $overview_html, '/portal/support?' ) && ! str_contains( $overview_html, 'npcink-cloud-overview-notice' )
			&& false === strpos( $overview_html, 'A recent Site Knowledge delivery could not reach or authenticate with Cloud.' )
			&& $http_before === count( $GLOBALS['maca_http_requests'] ),
			'Behavior: stale connection evidence remains actionable while Site Knowledge delivery failures stay on the product surface.'
		);
	}
}

// A fresh signed Cloud read must not duplicate an independent Site Knowledge
// delivery failure in the page-level connection summary.
$fresh_delivery = array( 'delivery_enabled' => true, 'last_delivery_error' => 'Failed', 'last_error_code' => 'fixture_failed' );
ob_start();
$render_summary->invoke( null, $settings, $state, array( 'available' => true, 'stale' => false, 'state' => 'fresh' ), $fresh_delivery );
$fresh_summary_html = (string) ob_get_clean();
ob_start();
$render_overview->invoke( null, $settings, $state, array( 'available' => true, 'stale' => false, 'state' => 'fresh' ), $fresh_delivery, true );
$fresh_overview_html = (string) ob_get_clean();
maca_assert(
	 ( str_contains( $fresh_overview_html, 'public content updates could not be delivered' ) || str_contains( $fresh_overview_html, 'New content may be missing from AI references.' ) )
	&& str_contains( $fresh_overview_html, 'Send feedback to support' )
	&& ! str_contains( $fresh_overview_html, 'fixture_failed' )
	&& false === strpos( $fresh_overview_html, 'Update knowledge base' )
	&& false === strpos( $fresh_overview_html, 'Click Update knowledge base to resend public content.' )
	&& false === strpos( $fresh_overview_html, '#npcink-cloud-connection-summary' )
	&& false === strpos( $fresh_overview_html, 'View checks' )
	&& false === strpos( $fresh_overview_html, 'View Site Knowledge status' ),
	'Behavior: a successful connection check hides the duplicate connection banner while keeping failure handling feedback-oriented.'
);

foreach ( array( 'cached', 'not_refreshed', 'stale', 'unavailable' ) as $usage_state ) {
	ob_start();
	$render_overview->invoke( null, $settings, $state, array( 'state' => $usage_state, 'stale' => 'stale' === $usage_state, 'available' => in_array( $usage_state, array( 'cached', 'stale' ), true ) ), array(), true );
	$overview_document = new DOMDocument();
	@$overview_document->loadHTML( (string) ob_get_clean() );
	$overview_xpath = new DOMXPath( $overview_document );
	$retry_button = $overview_xpath->query( '//button[@data-npcink-entitlement-retry]' )->item( 0 );
	$stale_banner = $overview_xpath->query( '//section[contains(@class,"npcink-cloud-tab-panel")]//*[@data-npcink-connection-summary]/section' );
	maca_assert(
		$retry_button instanceof DOMElement && 'Retry loading credits' === trim( $retry_button->textContent )
		&& ( 'unavailable' !== $usage_state ) === $retry_button->hasAttribute( 'hidden' )
		&& ( 'stale' === $usage_state ? 1 : 0 ) === $stale_banner->length
		&& ( 'stale' !== $usage_state || (
			str_contains( $stale_banner->item( 0 )->textContent, 'Showing the last available figures.' )
			&& 1 === $overview_xpath->query( '//*[@data-npcink-connection-summary]//button[normalize-space(.)="Check connection"]' )->length
			&& 1 === $overview_xpath->query( '//*[@data-npcink-connection-summary]//a[not(contains(@class,"button")) and normalize-space(.)="Open Npcink Cloud"]' )->length
		) ),
		'Overview: one readable recovery action is visible for each usage state, with a text-only Portal exit during a stale check: ' . $usage_state
	);
}

// Exhausted image removal is not repaired by resending articles. Keep the
// effective support path even when an article failure is also recorded.
$saved_maintenance = $GLOBALS['maca_options'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION ] ?? null;
$support_operations = array();
for ( $i = 0; $i < 100; $i++ ) {
	$support_operations[] = array( 'id' => sprintf( 'operation-fixture-%03d', $i ), 'action' => 'withdraw_media', 'status' => 'blocked', 'reason' => 'withdrawal_unconfirmed', 'polls' => 50, 'secret' => 'must-not-leak', 'items' => array( 'retained-content' ) );
}
$GLOBALS['maca_options'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION ] = array( '_lifecycle' => array( 'scopes' => array( Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() => array( 'operations' => $support_operations ) ) ) );
foreach ( array(
	array( 'last_error_code' => 'media_withdrawal_blocked' ),
	array( 'media_cleanup_error' => 'media_withdrawal_blocked' ),
	array( 'media_cleanup_error' => 'media_withdrawal_blocked', 'dropped_count' => 1, 'maintenance_status' => 'delivering' ),
	array( 'last_error_code' => 'article_failure', 'last_delivery_error' => 'Article failed', 'media_cleanup_error' => 'media_withdrawal_blocked' ),
) as $failure ) {
	$http_before = count( $GLOBALS['maca_http_requests'] );
	$delivery = array_merge( array( 'delivery_enabled' => true ), $failure );
	ob_start();
	$render_overview->invoke( null, $settings, $state, array( 'available' => true, 'stale' => false ), $delivery, true );
	$blocked_media_html = (string) ob_get_clean();
	preg_match( '/href="([^"]*\/portal\/support\?[^"]*)"/', $blocked_media_html, $support_link );
	parse_str( (string) parse_url( html_entity_decode( $support_link[1] ?? '', ENT_QUOTES, 'UTF-8' ), PHP_URL_QUERY ), $prefill );
	maca_assert(
		1 === substr_count( $blocked_media_html, 'removed from the knowledge base' )
		&& str_contains( $blocked_media_html, 'Send feedback to support' )
		&& 1 === substr_count( $blocked_media_html, '/portal/support?' ) && 'site_test' === ( $prefill['site'] ?? '' )
		&& str_contains( $blocked_media_html, 'topic=site' )
		&& ! str_contains( $blocked_media_html, 'Copy fault information' )
		&& ! str_contains( $blocked_media_html, 'media_withdrawal_blocked' )
		&& ! str_contains( $blocked_media_html, 'name="action" value="npcink_cloud_addon_refresh_site_knowledge"' )
		&& $http_before === count( $GLOBALS['maca_http_requests'] ),
		'Behavior: the real Overview path surfaces blocked media removal as one site-scoped feedback action without exposing support packets, error codes, or retry instructions.'
	);
}
$GLOBALS['maca_options'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION ] = $saved_maintenance;

foreach ( array( 'queued', 'delivering', 'blocked' ) as $maintenance_state ) {
	$delivery = array( 'dropped_count' => 11, 'maintenance_status' => $maintenance_state );
	ob_start();
	$render_summary->invoke( null, $settings, $state, array( 'available' => true, 'stale' => false ), $delivery );
	$summary_html = (string) ob_get_clean();
	ob_start();
	$render_overview->invoke( null, $settings, $state, array( 'available' => true, 'stale' => false ), $delivery, true );
	$overview_html = (string) ob_get_clean();
	// Dropped-content attention lives on Overview / Site Knowledge, not the connection summary.
	maca_assert(
		'' === $summary_html
		&& ( 'blocked' === $maintenance_state
			? 1 === substr_count( $overview_html, '/portal/support?' ) && ! str_contains( $overview_html, 'npcink-cloud-overview-notice' )
			: ! str_contains( $overview_html, '/portal/support?' ) ),
		'Behavior: healthy recovery hides the knowledge feedback link, and a blocked recovery restores it: ' . $maintenance_state
	);
}

ob_start();
$render_summary->invoke( null, $settings, $state, array( 'available' => true, 'stale' => true ), array( 'dropped_count' => 11, 'maintenance_status' => 'delivering' ) );
$stale_recovery_summary = (string) ob_get_clean();
maca_assert(
	false !== strpos( $stale_recovery_summary, 'out of date' )
	&& false !== strpos( $stale_recovery_summary, 'Check connection' )
	&& false === strpos( $stale_recovery_summary, 'Update again' ) && false === strpos( $stale_recovery_summary, '>Update knowledge base<' ),
	'Behavior: independent stale-connection evidence keeps its connection action while dropped-content recovery is already running.'
);

// AJAX status refreshes must update whole projections without hiding independent failures.
maca_reset_test_state();
maca_seed_settings( true );
Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( array( 'data' => array( 'package' => 'Pro' ) ), Npcink_Cloud_Addon_Settings::get_settings() );
$GLOBALS['maca_transients'][ $status_cache_key ] = array(
	'available' => true, 'indexed_documents' => 500, 'max_documents' => 10000,
	'article_coverage' => array( 'not_indexed_count' => 0 ),
	'fresh_until' => gmdate( 'Y-m-d H:i:s', time() + 1800 ) . ' UTC',
);
$http_before_fragments = count( $GLOBALS['maca_http_requests'] );
$healthy_fragments = Npcink_Cloud_Settings_Page::get_admin_status_fragments( true );
maca_assert(
	'' === trim( $healthy_fragments['connection'] )
	&& false !== strpos( $healthy_fragments['knowledge'], 'data-npcink-site-knowledge-refresh' ) && false === strpos( $healthy_fragments['knowledge'], 'npcink-cloud-knowledge-state' )
	&& false === strpos( $healthy_fragments['knowledge'], 'All public content is up to date' )
	&& false === strpos( $healthy_fragments['knowledge'], '>Update knowledge base<' )
	&& false === strpos( $healthy_fragments['knowledge'], 'View knowledge base in Cloud' )
	&& false === strpos( $healthy_fragments['knowledge'], 'Update again' )
	&& false === strpos( $healthy_fragments['knowledge'], 'npcink-cloud-info-hint' )
	&& ! str_contains( $healthy_fragments['knowledge'], 'data-npcink-site-knowledge-status-retry' )
	&& ! str_contains( $healthy_fragments['knowledge'], 'data-npcink-site-knowledge-read-status' )
	&& $http_before_fragments === count( $GLOBALS['maca_http_requests'] ),
	'Behavior: refreshed healthy fragments clear historical recovery controls and reuse escaped renderers with zero extra Cloud requests.'
);
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array( 'dropped_count' => 3 ), false );
$failed_fragments = Npcink_Cloud_Settings_Page::get_admin_status_fragments( true );
maca_assert(
	'' === trim( $failed_fragments['connection'] )
	&& false !== strpos( $failed_fragments['knowledge'], 'Send feedback to support' )
	&& ! str_contains( $failed_fragments['knowledge'], 'data-npcink-site-knowledge-read-status' )
	&& ! str_contains( $failed_fragments['knowledge'], 'data-npcink-site-knowledge-status-retry' )
	&& false === strpos( $failed_fragments['knowledge'], 'Update again' )
	&& 'ok' === $failed_fragments['service']['severity']
	&& false !== strpos( $failed_fragments['knowledge'], 'public content updates could not be delivered' ),
	'Behavior: a fresh Cloud read does not erase an independent local dropped-delivery warning.'
);
update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION, array(), false );
$GLOBALS['maca_transients'][ $status_cache_key ]['fresh_until'] = gmdate( 'Y-m-d H:i:s', time() - 10 ) . ' UTC';
$stale_fragments = Npcink_Cloud_Settings_Page::get_admin_status_fragments( true );
maca_assert(
	false === strpos( $stale_fragments['knowledge'], 'All public content is up to date' )
	&& false === strpos( $stale_fragments['knowledge'], 'npcink-cloud-badge--ok' ),
	'Behavior: expired Cloud knowledge evidence cannot claim that all public content is current.'
);

$usage_with_used = Npcink_Cloud_Settings_Page::get_overview_entitlement_metrics( array( 'ai_credit_usage_detail' => array( 'available' => true, 'summary' => array( 'limit' => 20000, 'remaining' => 18170, 'used' => 1830 ) ) ) );
$usage_without_used = Npcink_Cloud_Settings_Page::get_overview_entitlement_metrics( array( 'ai_credit_usage_detail' => array( 'available' => true, 'summary' => array( 'limit' => 20000, 'remaining' => 18170 ) ) ) );
$usage_unavailable = Npcink_Cloud_Settings_Page::get_overview_entitlement_metrics( array() );
maca_assert(
	false !== strpos( (string) $usage_with_used['credits']['usage_line'], '1,830' )
	&& false === strpos( (string) $usage_with_used['credits']['usage_line'], '18,170' )
	&& '' === (string) $usage_without_used['credits']['usage_line']
	&& '' === (string) $usage_unavailable['credits']['usage_line']
	&& false === stripos( (string) $usage_with_used['credits']['usage_line'], 'about' )
	&& false !== strpos( maca_read( dirname( __DIR__ ) . '/includes/class-cloud-settings-page.php' ), 'npcink-cloud-period-usage' ),
	'Behavior: Overview usage line uses only Cloud-reported used/remaining credits, never estimates, and hides when unavailable.'
);
$zero_usage = Npcink_Cloud_Settings_Page::get_overview_entitlement_metrics( array( 'ai_credit_usage_detail' => array( 'available' => true, 'summary' => array( 'used' => 0 ) ) ) );
maca_assert(
	$usage_with_used['usage']['available'] && '1,830' === $usage_with_used['usage']['value_label']
	&& ! $usage_without_used['usage']['available'] && ! $usage_unavailable['usage']['available']
	&& $zero_usage['usage']['available'] && '0' === $zero_usage['usage']['value_label'],
	'Behavior: primary usage accepts Cloud-reported zero without a limit and never estimates missing used credits.'
);
$low_balance_summary = static function ( $remaining ) {
	return array( 'ai_credit_usage_detail' => array( 'available' => true, 'summary' => array( 'remaining' => $remaining, 'limit' => 20000, 'used' => 20000 - $remaining ) ) );
};
$low_metrics = Npcink_Cloud_Settings_Page::get_overview_entitlement_metrics( $low_balance_summary( 1500 ) );
$ok_metrics = Npcink_Cloud_Settings_Page::get_overview_entitlement_metrics( $low_balance_summary( 2000 ) );
$no_limit_metrics = Npcink_Cloud_Settings_Page::get_overview_entitlement_metrics( array( 'ai_credit_usage_detail' => array( 'available' => true, 'summary' => array( 'remaining' => 5 ) ) ) );
$unavailable_metrics = Npcink_Cloud_Settings_Page::get_overview_entitlement_metrics( array() );
$settings_page_source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-cloud-settings-page.php' );
maca_assert(
	true === $low_metrics['credits']['low']
	&& false === $ok_metrics['credits']['low']
	&& false === $no_limit_metrics['credits']['low']
	&& false === $unavailable_metrics['credits']['low']
	&& false !== strpos( $settings_page_source, "'AI credits are running low.'" )
	&& false !== strpos( $settings_page_source, "'Top up on Npcink Cloud'" )
	&& false === strpos( $settings_page_source, 'npcink-cloud-low-balance__action"><a class="button-primary' ),
	'Behavior: low-balance reminder shows only under 10% of a Cloud-reported limit, as a plain text link inside the plugin page.'
);
$portal_billing_url = Npcink_Cloud_Settings_Page::get_portal_billing_url();
maca_assert(
	untrailingslashit( Npcink_Cloud_Addon_Settings::get_effective_base_url() ) . '/portal/billing' === $portal_billing_url
	&& false !== strpos( $settings_page_source, '$topup_url = self::get_portal_billing_url();' )
	&& false === strpos( $settings_page_source, "['links']['billing_url']" ),
	'Behavior: the low-balance top-up link always points at the Cloud portal plans and credits page (/portal/billing), without needing links.billing_url from the entitlement payload.'
);
$onboarding_actions_source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-cloud-settings-actions.php' );
$onboarding_page_source = (string) file_get_contents( dirname( __DIR__ ) . '/includes/class-cloud-settings-page.php' );
maca_assert(
	false !== strpos( $onboarding_actions_source, "self::redirect_to_page( \$first_connection ? '' : 'connection' );" )
	&& false !== strpos( $onboarding_actions_source, "self::\$authorization_flow = 'change_account';" )
	&& false !== strpos( $onboarding_actions_source, "set_transient( self::FIRST_CONNECTION_TRANSIENT" )
	&& false !== strpos( $onboarding_page_source, "delete_transient( Npcink_Cloud_Settings_Actions::FIRST_CONNECTION_TRANSIENT )" )
	&& false !== strpos( $onboarding_page_source, "'Choose AI features'" )
	&& false === strpos( $onboarding_page_source, "admin-post.php' ) ); ?>\" target=\"_blank\">" )
	&& false !== strpos( $onboarding_page_source, "'After you confirm in Npcink Cloud, you will return here automatically.'" ),
	'Behavior: first connection opens Cloud in the same tab and lands on Overview; change-account and reconnect still land on Connection.'
);

// The default overview keeps related controls together and support detail folded.
maca_reset_test_state();
maca_seed_settings( true );
$set_local_permission_feedback->invoke( null, 'success', 'Privacy choice saved.', 'monitoring_enabled' );
$_GET['tab'] = 'connection';
ob_start();
Npcink_Cloud_Settings_Page::render();
$privacy_result = (string) ob_get_clean();
maca_assert( str_contains( $privacy_result, 'Anonymous diagnostics are off.' ), 'Diagnostic revocation is acknowledged on Connection.' );
unset( $_GET['tab'] );
ob_start();
Npcink_Cloud_Settings_Page::render();
$focused_overview = (string) ob_get_clean();
$overview_dom = new DOMDocument();
@$overview_dom->loadHTML( '<?xml encoding="UTF-8">' . $focused_overview );
$overview_xpath = new DOMXPath( $overview_dom );
maca_assert(
	0 === $overview_xpath->query( '//*[@data-npcink-media-image-capacity]' )->length
	&& 0 === $overview_xpath->query( '//details//details' )->length
	&& 0 === $overview_xpath->query( '//input[@name="site_knowledge_sources[]"]' )->length
	&& 0 === $overview_xpath->query( '//a[contains(@href,"view=knowledge_search")]' )->length
	&& 1 === $overview_xpath->query( '//*[@id="npcink-cloud-feature-settings"]//input[@name="permission" and @value="site_knowledge_delivery_enabled"]' )->length
	&& 0 === $overview_xpath->query( '//input[@name="permission" and @value="monitoring_enabled"]' )->length
	&& false === strpos( $focused_overview, 'Privacy choice saved.' )
	&& ! str_contains( $focused_overview, 'Anonymous diagnostics are off.' )
	&& false === strpos( $focused_overview, 'Monitoring upload state' ),
	'Behavior: Overview keeps only core knowledge controls and does not expose capacity, exclusion, monitoring, or privacy-operation details.'
);

ob_start();
$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'available' => true, 'stale' => true, 'state' => 'stale' ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
$expired_checks = (string) ob_get_clean();
maca_assert(
	false !== strpos( $expired_checks, 'npcink-cloud-checks-simple' )
	&& false !== strpos( $expired_checks, 'Send feedback to support' )
	&& false === strpos( $expired_checks, 'Reconnect' )
	&& false === strpos( $expired_checks, 'Technical details' ),
	'Behavior: expired Cloud evidence stays in the thin feedback surface without exposing a reconnect loop or technical details.'
);


// Historical verification stays distinct from current service health; failures stay discoverable.
$_GET['tab'] = 'checks';
ob_start();
$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'available' => true ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
$healthy_checks = (string) ob_get_clean();
$checks_dom = new DOMDocument();
@$checks_dom->loadHTML( $healthy_checks );
$checks_xpath = new DOMXPath( $checks_dom );
maca_assert(
	false !== strpos( $healthy_checks, 'Everything looks connected.' )
	&& false !== strpos( $healthy_checks, 'Send feedback to support' )
	&& false === strpos( $healthy_checks, 'Technical details' ),
	'Behavior: healthy checks stays compact and feedback-oriented without historical diagnostics or return-context actions.'
);
$inactive_state = array_merge( Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'verified' => true, 'activation_state' => 'inactive' ) );
ob_start();
$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), $inactive_state, array( 'available' => true ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
$inactive_checks = (string) ob_get_clean();
maca_assert(
	false !== strpos( $inactive_checks, '>Reconnect</button>' )
	&& str_contains( $inactive_checks, 'npcink_cloud_addon_start_auth' )
	&& str_contains( $inactive_checks, '_wpnonce' )
	&& ! str_contains( $inactive_checks, 'tab=connection' )
	&& false === strpos( $inactive_checks, 'Everything looks connected.' ),
	'Behavior: an inactive Cloud site cannot be reported as healthy even when cached credentials are present.'
);
ob_start();
$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'available' => true, 'stale' => true, 'state' => 'stale' ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
$stale_checks = (string) ob_get_clean();
maca_assert(
	false !== strpos( $stale_checks, 'Account usage may be out of date.' )
	&& false === strpos( $stale_checks, 'Everything looks connected.' ),
	'Behavior: stale Cloud entitlement evidence cannot be reported as healthy.'
);
$previous_monitoring_status = get_option( Npcink_Cloud_Observability_Collector::STATUS_OPTION, array() );
update_option( Npcink_Cloud_Observability_Collector::STATUS_OPTION, array( 'last_upload_error' => 'Temporary upload failure.' ), false );
ob_start();
$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'available' => true ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
$failed_upload_checks = (string) ob_get_clean();
@$checks_dom->loadHTML( $failed_upload_checks );
$checks_xpath = new DOMXPath( $checks_dom );
maca_assert(
	false === strpos( $failed_upload_checks, 'Monitoring needs attention' )
	&& false === strpos( $failed_upload_checks, 'Temporary upload failure.' )
	&& false === strpos( $failed_upload_checks, 'Buffered events' ),
	'Behavior: monitoring failures stay internal and do not become a customer-facing troubleshooting panel.'
);
update_option( Npcink_Cloud_Observability_Collector::STATUS_OPTION, $previous_monitoring_status, false );
unset( $_GET['tab'] );
$management_dom = new DOMDocument();
@$management_dom->loadHTML( $connection_management_rendered );
$management_xpath = new DOMXPath( $management_dom );
maca_assert(
	2 === $management_xpath->query( '//section[@class="npcink-cloud-connection-management"]//form[not(ancestor::details)]' )->length
	&& 1 === $management_xpath->query( '//section//button[contains(@class,"npcink-cloud-button-danger")]' )->length,
	'Behavior: account change and disconnect are directly available, with disconnect explicitly distinguished.'
);


// First successful onboarding gets one clear next step; repeat visits stay quiet.
maca_reset_test_state();
maca_seed_settings( true );
$beginner_registered_pages = $GLOBALS['_registered_pages'] ?? array();
$GLOBALS['_registered_pages']['settings_page_ai-wp-admin'] = true;
$GLOBALS['maca_beginner_edit_posts'] = true;
$beginner_renderer = new ReflectionMethod( Npcink_Cloud_Settings_Page::class, 'render_overview_page' );
$beginner_renderer->setAccessible( true );
$render_beginner_overview = static function ( array $entitlement = array( 'available' => true ) ) use ( $beginner_renderer ): string {
	ob_start();
	$beginner_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), $entitlement, Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot(), true );
	return (string) ob_get_clean();
};
set_transient( Npcink_Cloud_Settings_Actions::FIRST_CONNECTION_TRANSIENT, get_current_user_id(), 60 );
$owner = get_current_user_id();
$GLOBALS['maca_current_user_id'] = $owner + 1;
maca_assert( ! str_contains( $render_beginner_overview(), 'Choose or create a post' ), 'Onboarding: another administrator cannot consume the invitation.' );
$GLOBALS['maca_current_user_id'] = $owner;
$render_beginner_overview( array( 'available' => true, 'stale' => true ) );
maca_assert( $owner === get_transient( Npcink_Cloud_Settings_Actions::FIRST_CONNECTION_TRANSIENT ), 'Onboarding: a hidden card does not consume the invitation.' );
$first_editor_step = $render_beginner_overview();
$repeat_editor_step = $render_beginner_overview();
$beginner_dom = new DOMDocument();
@$beginner_dom->loadHTML( $first_editor_step );
$beginner_xpath = new DOMXPath( $beginner_dom );
maca_assert( 1 === $beginner_xpath->query( '//a[contains(@href,"/options-general.php?page=ai-wp-admin") and contains(@class,"button-primary") and normalize-space(.)="Choose AI features"]' )->length && 1 === $beginner_xpath->query( '//a[contains(@href,"/edit.php") and normalize-space(.)="Choose or create a post"]' )->length, 'Beginner onboarding: first connection lets the user pick a post instead of opening a blank draft.' );
@$beginner_dom->loadHTML( $repeat_editor_step );
$beginner_xpath = new DOMXPath( $beginner_dom );
maca_assert( 0 === $beginner_xpath->query( '//*[@data-npcink-overview-ready]//a' )->length && ! str_contains( $repeat_editor_step, 'post-new.php' ), 'Onboarding: repeat visits do not offer duplicate post creation.' );
@$beginner_dom->loadHTML( $render_beginner_overview( array( 'available' => true, 'stale' => true ) ) );
$beginner_xpath = new DOMXPath( $beginner_dom );
maca_assert( 1 === $beginner_xpath->query( '//*[@data-npcink-overview-ready and @hidden and not(.//a)]' )->length, 'Onboarding: stale reads keep the status hidden and do not offer post creation.' );
unset( $GLOBALS['_registered_pages']['settings_page_ai-wp-admin'] );
set_transient( Npcink_Cloud_Settings_Actions::FIRST_CONNECTION_TRANSIENT, get_current_user_id(), 60 );
$missing_ai = $render_beginner_overview();
maca_assert( false === strpos( $missing_ai, 'npcink-cloud-editor-entry' ) && false === strpos( $missing_ai, 'Choose AI features' ), 'Beginner onboarding: no generation invitation when the official AI settings page is unavailable.' );
$GLOBALS['_registered_pages']['settings_page_ai-wp-admin'] = true;
$GLOBALS['maca_beginner_edit_posts'] = false;
set_transient( Npcink_Cloud_Settings_Actions::FIRST_CONNECTION_TRANSIENT, get_current_user_id(), 60 );
$cannot_edit = $render_beginner_overview();
maca_assert( false === strpos( $cannot_edit, 'npcink-cloud-editor-entry' ) && false === strpos( $cannot_edit, 'Choose AI features' ), 'Beginner onboarding: no editor prompt without edit_posts.' );
$GLOBALS['_registered_pages'] = $beginner_registered_pages;
unset( $GLOBALS['maca_beginner_edit_posts'] );

ob_start();
$connection_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), true );
$beginner_connection = (string) ob_get_clean();
@$beginner_dom->loadHTML( $beginner_connection );
$beginner_xpath = new DOMXPath( $beginner_dom );
maca_assert( 1 === $beginner_xpath->query( '//details[not(@open) and summary="Developer settings"]//input[@name="self_hosted_base_url" and @type="url"]' )->length
	&& 0 === $beginner_xpath->query( '//section[not(ancestor::details)]/p[contains(.,"Last connection verification")]' )->length,
	'Connected: verification time is not displayed, developer inputs are folded.' );

// Configuration evidence must not be presented as a completed generation test.
maca_reset_test_state();
maca_seed_settings( true );
$diagnostic_capabilities = array(
	'contract_version' => 'wordpress-ai-capabilities-v1', 'evidence_kind' => 'configuration_snapshot',
	'runtime_admission_required' => true, 'provider_call_performed' => false,
	'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'max_age_seconds' => 300,
	'capabilities' => array_fill_keys( array( 'text_generation', 'image_generation', 'vision' ), array(
		'state' => 'configured', 'reason_code' => 'configured', 'configuration_state' => 'configured', 'entitlement_state' => 'configured',
	) ),
);
$render_diagnostic_fixture = static function () use ( $checks_renderer ): string {
	ob_start();
	$checks_renderer->invoke( null, Npcink_Cloud_Addon_Settings::get_settings(), Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'available' => true ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
	return (string) ob_get_clean();
};
$inactive_check = Npcink_Cloud_Runtime_Diagnostics::build_readiness_result(
	array( 'live_ok' => true, 'auth_ok' => false, 'auth_error_code' => 'auth.site_inactive' ),
	Npcink_Cloud_Addon_Settings::get_settings(), true
);
set_transient( 'npcink_cloud_readiness_1', $inactive_check, 600 );
$inactive_checks_html = $render_diagnostic_fixture();
maca_assert(
	false !== strpos( $inactive_checks_html, 'Cloud could not confirm this site is active.' )
	&& ! str_contains( $inactive_checks_html, 'Everything looks connected.' )
	&& false !== strpos( $inactive_checks_html, 'Send feedback to support' )
	&& false === strpos( $inactive_checks_html, 'Technical details' )
	&& false === strpos( $inactive_checks_html, 'cloud_runtime_' ),
	'Checks: inactive Cloud evidence stays in the bounded feedback surface without raw activation diagnostics.'
);
foreach ( array( 'expired', 'other_host' ) as $case ) {
	$ignored = $inactive_check;
	if ( 'expired' === $case ) {
		$ignored['tested_at'] = gmdate( 'c', time() - 700 );
	} else {
		$ignored['support_facts']['base_url_host'] = 'other.example.test';
	}
	set_transient( 'npcink_cloud_readiness_1', $ignored, 600 );
	maca_assert( str_contains( $render_diagnostic_fixture(), 'Everything looks connected.' ), 'Checks ignore inactive evidence: ' . $case );
}
delete_transient( 'npcink_cloud_readiness_1' );
foreach ( array( 'inactive', 'stale' ) as $case ) {
	$config = Npcink_Cloud_Addon_Settings::get_settings();
	if ( 'inactive' === $case ) { $config['activation_state'] = 'inactive'; }
	ob_start();
	$checks_renderer->invoke( null, $config, Npcink_Cloud_Addon_Settings::get_credential_state(), array( 'state' => $case ), Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot() );
	maca_assert( ! str_contains( (string) ob_get_clean(), 'Everything looks connected.' ), 'Checks reject settings-only inactive or state-only stale: ' . $case );
}
$status_key = Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION;
foreach ( array( '', 'Article failed' ) as $failure ) {
	update_option( $status_key, array( 'media_reconcile_error' => 'media_withdrawal_blocked', 'last_delivery_error' => $failure ), false );
	$html = $render_diagnostic_fixture();
	maca_assert( 1 === substr_count( $html, '/portal/support?' ) && str_contains( $html, 'removed from the knowledge base' ) && ! str_contains( $html, 'Everything looks connected.' ), 'Checks: one support action for blocked media, alone or with delivery failure.' );
}
delete_option( $status_key );
Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( array( 'entitlement' => array( 'wordpress_ai_capabilities' => $diagnostic_capabilities ) ) );
update_option( Npcink_Cloud_Observability_Collector::STATUS_OPTION, array( 'last_upload_ok' => true, 'last_uploaded_at' => gmdate( 'c' ), 'buffer_count' => 200 ), false );
$diagnostic_requests = count( $GLOBALS['maca_http_requests'] );
$compact_diagnostic = $render_diagnostic_fixture();
@$beginner_dom->loadHTML( $compact_diagnostic );
$diagnostic_xpath = new DOMXPath( $beginner_dom );


$diagnostic_capabilities['capabilities']['vision'] = array( 'state' => 'unavailable', 'reason_code' => 'provider_unavailable', 'configuration_state' => 'unavailable', 'entitlement_state' => 'configured' );
Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( array( 'entitlement' => array( 'wordpress_ai_capabilities' => $diagnostic_capabilities ) ) );
$unavailable_diagnostic = $render_diagnostic_fixture();
@$beginner_dom->loadHTML( $unavailable_diagnostic );
$diagnostic_xpath = new DOMXPath( $beginner_dom );

$diagnostic_capabilities['checked_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 301 );
Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( array( 'entitlement' => array( 'wordpress_ai_capabilities' => $diagnostic_capabilities ) ) );
$expired_diagnostic = $render_diagnostic_fixture();
maca_assert(
	false === strpos( $expired_diagnostic, 'Feature configuration is complete.' )
	&& false === strpos( $expired_diagnostic, 'Check again to refresh' ),
	'Diagnostics hierarchy: capability detail is not presented in the customer-facing Checks surface.'
);

maca_assert( 'Plan not provided' === Npcink_Cloud_Settings_Page::format_overview_entitlement( array( 'available' => true ), true ), 'Overview plan: missing tier data is disclosed instead of claiming a package identity.' );

// Important exceptions must survive simplification in the default rendered state.
maca_reset_test_state();
maca_seed_settings( true );
$diagnostic_capabilities['checked_at'] = gmdate( 'Y-m-d\TH:i:s\Z' );
Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( array( 'entitlement' => array( 'wordpress_ai_capabilities' => $diagnostic_capabilities ) ) );
$capacity_review_cases = array();
foreach ( array( 95 => 'Knowledge base capacity is almost full.', 100 => 'Knowledge base capacity is full.' ) as $indexed => $expected ) {
	$GLOBALS['maca_transients'][ $status_cache_key ] = array( 'available' => true, 'indexed_documents' => $indexed, 'max_documents' => 100, 'remaining_documents' => 100 - $indexed, 'document_percent' => $indexed, 'skipped_due_to_quota' => 0, 'fresh_until' => gmdate( 'c', time() + 300 ) );
	$capacity_review_cases[ $indexed ] = Npcink_Cloud_Settings_Page::get_admin_status_fragments( true )['knowledge'];
	maca_assert( false !== strpos( $capacity_review_cases[ $indexed ], $expected ) && false !== strpos( $capacity_review_cases[ $indexed ], 'Needs attention' ) && false === strpos( $capacity_review_cases[ $indexed ], '>Update knowledge base<' ), 'Information completeness: Cloud capacity warnings appear before content is skipped and direct the owner to Cloud, not a local resend.' );
}

$exhausted_summary = array( 'available' => true, 'state' => 'fresh', 'package_label' => 'Agency', 'ai_credit_usage_detail' => array( 'available' => true, 'summary' => array( 'used' => 100, 'limit' => 100, 'remaining' => 0 ) ) );
$pending_cache = $render_beginner_overview( array_merge( $exhausted_summary, array( 'state' => 'stale', 'stale' => true ) ) );
maca_assert( ! str_contains( $pending_cache, 'Check connection' ) && str_contains( $pending_cache, 'AI credits are used up.' ), 'Cached usage refresh stays quiet without hiding exhausted credit warnings.' );
$exhausted_overview = $render_beginner_overview( $exhausted_summary );
@$beginner_dom->loadHTML( $exhausted_overview );
$information_xpath = new DOMXPath( $beginner_dom );
maca_assert(
	false !== strpos( $exhausted_overview, 'AI credits are used up.' ) && false === strpos( $exhausted_overview, 'AI credits are running low.' )
	&& 0 === $information_xpath->query( '//*[@data-npcink-credit-attention]/ancestor::details[not(@open)]' )->length
	&& 1 === $information_xpath->query( '//details[not(@open)]//div[@data-npcink-account-usage]' )->length
	&& 1 === $information_xpath->query( '//details/summary//*[@data-npcink-entitlement-metric="usage"]//span[text()="credits"]' )->length,
	'Information completeness: zero credits are explicitly exhausted and the main usage figure states its account scope.'
);

$usage_fragment_response = array( 'data' => array( 'entitlement' => array( 'package' => 'Agency' ), 'period' => array( 'end_at' => '2026-12-30T00:00:00Z' ), 'quota_summary' => array(
	'ai_credit_usage_detail' => array( 'summary' => array( 'unit' => 'ai_credits', 'used' => 100, 'remaining' => 0, 'limit' => 100 ), 'period' => array( 'start_at' => '2026-11-30T00:00:00Z', 'end_at' => '2026-12-30T00:00:00Z' ) ),
	'resource_limits' => array( array( 'key' => 'media_images', 'used' => 10, 'remaining' => 90, 'limit' => 100, 'unit' => 'image', 'status' => 'ok' ) ),
) ) );
Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( $usage_fragment_response );
$requests_before_usage = count( $GLOBALS['maca_http_requests'] );
$exhausted_fragments = Npcink_Cloud_Settings_Page::get_admin_status_fragments();
maca_assert( false !== strpos( $exhausted_fragments['credit_attention'], 'AI credits are used up.' ) && false !== strpos( $exhausted_fragments['account_usage'], '2026-12-30' ) && false !== strpos( $exhausted_fragments['account_cycle'], '2026-11-30' ) && '90 / 100' === $exhausted_fragments['image_capacity'] && $requests_before_usage === count( $GLOBALS['maca_http_requests'] ), 'Information completeness: balance warning, cycle, reset date and image capacity share the cached signed read without additional HTTP.' );
foreach ( array( 4, 10, 100 ) as $remaining ) {
	$usage_fragment_response['data']['quota_summary']['ai_credit_usage_detail']['summary']['remaining'] = $remaining;
	$usage_fragment_response['data']['quota_summary']['ai_credit_usage_detail']['summary']['used'] = 100 - $remaining;
	Npcink_Cloud_Entitlement_Summary::cache_summary_from_response( $usage_fragment_response );
	$attention = trim( Npcink_Cloud_Settings_Page::get_admin_status_fragments()['credit_attention'] );
	maca_assert( 4 === $remaining ? str_contains( $attention, 'AI credits are running low.' ) && ! str_contains( $attention, 'AI credits are used up.' ) : '' === $attention, 'Account credit notice follows the sibling quota_summary at ' . $remaining . '%.' );
}

// Real post handlers, with the final WordPress redirect intercepted before exit.
if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( string $url ): void {
		throw new RuntimeException( $url, 302 );
	}
}
$prior_request = array( $_GET, $_POST, $_REQUEST );
$submit_permission = static function ( string $permission, string $value, string $nonce ): RuntimeException {
	$_POST = array( 'permission' => $permission, 'enabled' => $value );
	$_REQUEST = $_POST + array( '_wpnonce' => $nonce );
	try {
		Npcink_Cloud_Settings_Actions::handle_update_local_permission();
	} catch ( RuntimeException $result ) {
		return $result;
	}
	throw new LogicException( 'Missing permission redirect.' );
};
$permission_nonce = static function ( string $permission ): string {
	return wp_create_nonce( Npcink_Cloud_Settings_Actions::permission_nonce_action( $permission, Npcink_Cloud_Addon_Settings::get_settings() ) );
};
maca_reset_test_state();
$GLOBALS['maca_manage_options'] = true;
maca_seed_settings( false );
maca_set_monitoring_enabled( true );
$monitor = 'monitoring_enabled';
$delivery = 'site_knowledge_delivery_enabled';
$nonce = $permission_nonce( $monitor );
$option = Npcink_Cloud_Addon_Settings::option_name();
$envelope = get_option( $option )['credential_envelope'];
foreach ( array( true, false ) as $fail ) {
	$GLOBALS['maca_option_update_failures'][ $option ] = $fail;
	$result = $submit_permission( $monitor, '0', $nonce );
	maca_assert( 302 === $result->getCode() && str_contains( $result->getMessage(), 'tab=connection' ), 'Diagnostic revocation returns to Connection.' );
	$_GET = array( 'tab' => 'connection' );
	ob_start();
	Npcink_Cloud_Settings_Page::render();
	$html = (string) ob_get_clean();
	maca_assert( $fail === Npcink_Cloud_Addon_Settings::get_settings()[ $monitor ] && $fail === str_contains( $html, 'Stop sending anonymous diagnostics' )
		&& str_contains( $html, $fail ? 'The setting could not be saved' : 'Anonymous diagnostics are off.' )
		&& $envelope === get_option( $option )['credential_envelope'] && empty( $GLOBALS['maca_http_requests'] ),
		'Unverified local revocation preserves credentials, makes no requests and reports ' . ( $fail ? 'failure' : 'success' ) );
}
maca_assert( 403 === $submit_permission( $monitor, '1', $nonce )->getCode() && ! Npcink_Cloud_Addon_Settings::get_settings()[ $monitor ], 'A withdrawal form cannot opt back in.' );
maca_seed_settings( true );
$old_nonce = $permission_nonce( $delivery );
maca_seed_settings( true, 'https://other.example.test' );
maca_assert( 403 === $submit_permission( $delivery, '0', $old_nonce )->getCode() && Npcink_Cloud_Addon_Settings::get_settings()[ $delivery ], 'Changing service invalidates the earlier consent form.' );
$current_nonce = $permission_nonce( $delivery );
maca_assert( 302 === $submit_permission( $delivery, '0', $current_nonce )->getCode() && ! Npcink_Cloud_Addon_Settings::get_settings()[ $delivery ], 'A fresh consent form still works.' );
maca_assert( 403 === $submit_permission( $delivery, '1', $old_nonce )->getCode() && ! Npcink_Cloud_Addon_Settings::get_settings()[ $delivery ], 'An old consent form cannot enable a different destination.' );
$payload = array( $monitor => true, $delivery => true, 'wordpress_ai_connector_enabled' => false );
$rechecked = Npcink_Cloud_Addon_Settings::build_settings_from_admin_payload( $payload + array( 'api_key' => '' ) );
maca_assert( ! $rechecked[ $monitor ] && ! $rechecked[ $delivery ] && $rechecked['wordpress_ai_connector_enabled'], 'Stale connection submissions cannot overwrite any permission.' );
maca_seed_settings( true );
maca_set_monitoring_enabled( true );
$old = Npcink_Cloud_Addon_Settings::get_settings();
$old['wordpress_ai_connector_enabled'] = false;
Npcink_Cloud_Addon_Settings::write_settings( $old );
$inactive = array( 'api_key' => $inactive_exchange['cloud_api_key'], 'activation_state' => 'inactive' );
foreach ( array( $inactive, array( 'base_url' => 'https://other.example.test' ) ) as $change ) {
	$new = Npcink_Cloud_Addon_Settings::build_settings_from_admin_payload( $change );
	maca_assert( ! $new[ $monitor ] && ! $new[ $delivery ] && ! $new['wordpress_ai_connector_enabled'], 'A different site or service never inherits external consent or reverses an explicit connector opt-out.' );
}
$persist = new ReflectionMethod( Npcink_Cloud_Settings_Actions::class, 'persist_inactive_exchange' );
$persist->setAccessible( true );
foreach ( array( true, false ) as $connected ) {
	if ( ! $connected ) {
		maca_reset_test_state();
	}
	$generation = Npcink_Cloud_Authorization_State::begin();
	$candidate = Npcink_Cloud_Addon_Settings::build_settings_from_admin_payload( $inactive );
	$persist->invoke( null, $candidate, $generation );
	$after = Npcink_Cloud_Addon_Settings::get_settings();
	maca_assert( $connected ? $old === $after : ( 'site_inactive' === $after['site_id'] && 'inactive' === $after['activation_state'] && ! $after['verified'] ), 'Inactive exchange ' . ( $connected ? 'preserves a working account.' : 'persists a first connection.' ) );
}
maca_reset_test_state();
maca_seed_settings( true );
maca_set_monitoring_enabled( true );
$before_salt_change = get_option( $option );
$GLOBALS['maca_wp_salt'] = 'fixture-changed-salt';
Npcink_Cloud_Addon_Settings::invalidate_settings_cache();
$_GET = array( 'tab' => 'connection' );
ob_start();
Npcink_Cloud_Settings_Page::render();
$locked_html = (string) ob_get_clean();
maca_assert( ! Npcink_Cloud_Addon_Settings::is_configured() && 1 === substr_count( $locked_html, 'Stop sending anonymous diagnostics' ), 'Unreadable credentials retain a single reachable withdrawal action.' );
$redirect = $submit_permission( $monitor, '0', $permission_nonce( $monitor ) );
ob_start();
Npcink_Cloud_Settings_Page::render();
$revoked_html = (string) ob_get_clean();
$before_salt_change[ $monitor ] = false;
maca_assert( 302 === $redirect->getCode() && str_contains( $redirect->getMessage(), 'tab=connection' ) && $before_salt_change === get_option( $option )
	&& empty( $GLOBALS['maca_http_requests'] ) && str_contains( $revoked_html, 'Anonymous diagnostics are off.' ) && ! str_contains( $revoked_html, 'Stop sending anonymous diagnostics' ), 'Salt change: revoke locally without network or credential edits and confirm after redirect.' );
list( $_GET, $_POST, $_REQUEST ) = $prior_request;
maca_reset_test_state();
