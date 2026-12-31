<?php
/** CLI-only peer for the Cloud integration test. No network or persistent WordPress. */
declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || ! in_array( $argv[1] ?? '', array( 'article', 'media' ), true ) ) { exit( 2 ); }
$article = 'article' === $argv[1];
if ( $article ) {
	require __DIR__ . '/article-wordpress.php';
	require_once MACA_TEST_ROOT . '/includes/class-cloud-native-media-transport.php';
	maca_reset_site_knowledge_bridge_state();
	maca_add_public_post_fixture( 42 );
} else {
	require __DIR__ . '/media-wordpress.php';
	function get_posts( $args ) { return array(); }
	$guest_hidden = false;
	$media_posts[7]->post_parent = 15;
	$media_posts[15] = (object) array( 'ID' => 15, 'post_parent' => 0, 'post_mime_type' => '', 'post_type' => 'post', 'post_password' => '', 'post_status' => 'publish' );
}
$GLOBALS['maca_wp_environment_type'] = $argv[2] ?? 'production';
if ( ! in_array( $GLOBALS['maca_wp_environment_type'], array( 'development', 'production' ), true ) ) { exit( 9 ); }
$settings = Npcink_Cloud_Addon_Settings::build_settings_from_admin_payload(
	array( 'base_url' => 'https://1.1.1.1', 'api_key' => trim( fgets( STDIN ) ) )
);
if ( is_wp_error( $settings ) ) { exit( 3 ); }
$settings['verified'] = true;
$settings['site_knowledge_delivery_enabled'] = true;
Npcink_Cloud_Addon_Settings::write_settings( $settings );
// Preserve the original signed bytes, including multipart boundaries. No HTTP listener.
$GLOBALS['maca_http_response_queue'] = array_fill( 0, 20, static function ( $url, $args ) {
	echo json_encode( array(
		'path' => parse_url( $url, PHP_URL_PATH ), 'method' => $args['method'],
		'headers' => $args['headers'], 'body' => base64_encode( $args['body'] ?? '' ),
	), JSON_THROW_ON_ERROR ) . "\n";
	return json_decode( fgets( STDIN ), true, 512, JSON_THROW_ON_ERROR ) ?? new WP_Error( 'http_request_failed' );
} );
$cold = $article && 'development' === wp_get_environment_type();
if ( $cold ) {
	$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$bridge::sync_schedule();
	$bridge::handle_saved_post( 42, get_post( 42 ) );
	$pending = get_option( $bridge::MAINTENANCE_OPTION, array() )['_lifecycle']['scopes'][ $bridge::lifecycle_scope() ]['articles'][42] ?? array();
	if ( empty( $pending['capture'] ) || 20 !== count( $GLOBALS['maca_http_response_queue'] ) ) { exit( 10 ); }
}
$summary = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::refresh_status_summary();
if ( $article || 'production' === wp_get_environment_type() ) {
	if ( 'ready' !== ( $summary['delivery_state'][ $argv[1] ] ?? '' ) ) { exit( 4 ); }
} elseif ( empty( $summary['media_bound'] ) || ! Npcink_Cloud_Native_Media_Transport::managed() ) { exit( 7 ); }
if ( $article ) {
	$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	if ( ! $cold ) { $bridge::handle_saved_post( 42, get_post( 42 ) ); }
	foreach ( array( 'send', 'recover', 'duplicate', 'withdraw', 'receipt' ) as $step ) {
		if ( 'withdraw' === $step ) {
			$old = get_post( 42 );
			unset( $GLOBALS['maca_posts'][42] );
			$bridge::handle_deleted_post( 42, $old );
		}
		$bridge::flush_buffer( 'native_article_change.v1' );
		$scope = get_option( $bridge::MAINTENANCE_OPTION, array() )['_lifecycle']['scopes'][ $bridge::lifecycle_scope() ] ?? array();
		if ( ! empty( $scope['articles'] ) !== in_array( $step, array( 'send', 'withdraw' ), true ) ) { exit( 5 ); }
	}
} else {
	foreach ( array( 'send', 'recover', 'withdraw', 'duplicate' ) as $step ) {
		if ( 'withdraw' === $step ) { $media_posts[15]->post_status = 'private'; }
		$result = Npcink_Cloud_Native_Media_Transport::deliver_change( 7 );
		if ( 'send' === $step ? ! is_wp_error( $result ) : true !== $result ) { exit( 6 ); }
	}
}
