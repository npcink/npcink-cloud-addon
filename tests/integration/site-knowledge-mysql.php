<?php
/**
 * WP-CLI entry point for the disposable MySQL reconciliation smoke.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'NPCINK_RECONCILIATION_SMOKE' ) || ! NPCINK_RECONCILIATION_SMOKE ) {
	exit( 1 );
}

global $wpdb;
$db_version = (string) $wpdb->get_var( 'SELECT VERSION()' );
if ( ! str_starts_with( $db_version, '8.4.' ) || is_file( WP_CONTENT_DIR . '/db.php' ) ) {
	WP_CLI::error( 'Expected native WordPress wpdb on the disposable MySQL 8.4 database.' );
}

require_once dirname( __DIR__ ) . '/playground/mu-plugins/fixtures/site-knowledge-reconciliation.php';
$result = npcink_cloud_addon_reconciliation_fixture();
if ( is_wp_error( $result ) ) {
	WP_CLI::error( $result->get_error_message() . ' ' . wp_json_encode( $result->get_error_data() ) );
}

WP_CLI::success( sprintf( 'WordPress %s / MySQL %s verified ordered Site Knowledge reconciliation across 51 same-second rows and a newer row.', get_bloginfo( 'version' ), $db_version ) );

// A second PHP process must win over the stale option cache of a finishing Cron worker.
$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
$key = $bridge::BUFFER_OPTION;
$swap = new ReflectionMethod( $bridge, 'swap_buffer' );
if ( PHP_VERSION_ID < 80100 ) { $swap->setAccessible( true ); }
if ( false !== get_option( $key ) || ! $swap->invoke( null, array(), array( 'post_ids' => array( 1 ) ) ) ) {
	WP_CLI::error( 'Expected an empty disposable delivery buffer.' );
}
try {
	$stale = get_option( $key );
	$worker = <<<'WORKER'
$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
$method = new ReflectionMethod( $b, 'swap_buffer' );
if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }
if ( ! $method->invoke( null, get_option( $b::BUFFER_OPTION ), array( 'post_ids' => array( 1, 2 ) ) ) ) {
	WP_CLI::error( 'Independent append failed.' );
}
WORKER;
	$process = proc_open( array( PHP_BINARY, dirname( __DIR__, 2 ) . '/scripts/run-wp-cli.php', '--path=' . ABSPATH, '--skip-packages', 'eval', $worker ), array(), $pipes );
	if ( ! is_resource( $process ) || 0 !== proc_close( $process ) || $swap->invoke( null, $stale, null )
		|| $swap->invoke( null, array(), $stale ) || array( 1, 2 ) !== get_option( $key )['post_ids'] ) {
		WP_CLI::error( 'Stale delivery overwrote a concurrent change.' );
	}
	WP_CLI::success( 'Concurrent append survives a stale acknowledgement and a stale first insert.' );
} finally {
	delete_option( $key );
}
