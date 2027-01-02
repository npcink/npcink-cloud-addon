<?php
/** Load just the parser and AI renderer from trusted local sources. No WordPress bootstrap. */
$root = getenv( 'WP_REPLAY_ROOT' );
if ( 'cli' !== PHP_SAPI || empty( $shared ) || ! $root ) { exit( 1 ); }
define( 'WPAI_PLUGIN_DIR', $root . '/wp-content/plugins/ai/' );
spl_autoload_register( static function ( $name ) use ( $root ) {
	if ( str_starts_with( $name, 'WP_HTML_' ) ) {
		$file = $root . '/wp-includes/html-api/class-' . str_replace( '_', '-', strtolower( $name ) ) . '.php';
	} elseif ( str_starts_with( $name, 'WordPress\\AI\\' ) ) {
		$file = WPAI_PLUGIN_DIR . 'includes/' . str_replace( '\\', '/', substr( $name, 13 ) ) . '.php';
	}
	if ( isset( $file ) && is_file( $file ) ) { require_once $file; }
} );
foreach ( array( 'class-wp-token-map', 'compat-utf8', 'utf8', 'html-api/html5-named-character-references' ) as $lib ) {
	require_once $root . '/wp-includes/' . $lib . '.php';
}
