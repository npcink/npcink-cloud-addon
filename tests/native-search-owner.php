<?php
/** Isolated WordPress hook table: no site, credentials or external requests. */
require_once __DIR__ . '/helpers.php';
function is_admin(): bool { return true; }
function plugin_basename( $file ) { return basename( $file ); }

if ( ! defined( 'NPCINK_CLOUD_ADDON_FILE' ) ) { define( 'NPCINK_CLOUD_ADDON_FILE', MACA_TEST_ROOT . '/npcink-cloud-addon.php' ); }
$mode = $argv[1] ?? 'standalone';
$GLOBALS['maca_wp_environment_type'] = 'off' === $mode ? 'development' : 'production';
if ( 'legacy' === $mode ) {
	// Older Toolbox registered these at plugins_loaded priority 10.
	foreach ( array( 'Article', 'Media' ) as $type ) {
		class_alias( WP_Error::class, 'Npcink_Toolbox\\Native_' . $type . '_Search' );
	}
}
if ( 'paired' === $mode ) {
	require_once $argv[2] . '/includes/Smart_Ask_Managed_Agent.php';
	require_once $argv[2] . '/includes/Daily_Article_Access.php';
}
require_once MACA_TEST_ROOT . '/includes/bootstrap.php';
npcink_cloud_addon_bootstrap();
foreach ( array( 'article', 'media' ) as $type ) {
	$hook = 'wp_ajax_npcink_cloud_native_' . $type . '_search';
	maca_assert( ( in_array( $mode, array( 'legacy', 'off' ), true ) ? 0 : 1 ) === count( $maca_actions[ $hook ][10] ?? array() ), "$mode $type owner" );
}
