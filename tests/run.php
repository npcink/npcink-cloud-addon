<?php
/**
 * Aggregate test runner for Npcink Cloud Addon.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

// These sandboxes must stay in subprocesses because their process-global
// replacements cannot coexist with the shared-process tests below:
// - the approval test supplies host authorization and Ability execution stubs;
// - the title recovery test supplies a title-only Ability registration fixture;
// - the alt-text handoff test replaces current_user_can/get_post and the two
//   plugin seam functions with signatures the real plugin code and the
//   settings-page and site-knowledge sandboxes cannot share;
// - the site-knowledge admin actions test substitutes the bridge class name,
//   which behavior-site-knowledge-change-bridge.php needs as the real class;
// - the cleanup custom-option test pins NPCINK_CLOUD_ADDON_OPTION_NAME to a
//   custom value, which behavior-performance-guards.php already fixes to the
//   default by loading the plugin file, and constants cannot be redefined;
// - the outbound DNS test substitutes the resolver and cURL functions.
foreach ( array( 'managed-agent-harness.php', 'behavior-visual-evidence.php', 'behavior-native-media.php', 'behavior-media-inventory.php' ) as $media_test ) {
	passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/' . $media_test ), $media_status );
	if ( 0 !== $media_status ) {
		exit( $media_status );
	}
}

passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/behavior-workspace-development.php' ), $workspace_status );
if ( 0 !== $workspace_status ) {
	exit( $workspace_status );
}

passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/managed-agent-harness.php' ) . ' --browser', $managed_status );
if ( 0 !== $managed_status ) {
	exit( $managed_status );
}
passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/managed-agent-harness.php' ) . ' --g2', $managed_status );
if ( 0 !== $managed_status ) {
	exit( $managed_status );
}

$approval_command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/behavior-wordpress-ai-approval.php' );
passthru( $approval_command, $approval_status );
if ( 0 !== $approval_status ) {
	exit( $approval_status );
}

$standard_text_command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/behavior-wordpress-ai-standard-text.php' );
passthru( $standard_text_command, $standard_text_status );
if ( 0 !== $standard_text_status ) {
	exit( $standard_text_status );
}

$alt_text_handoff_command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/behavior-wordpress-ai-alt-text-artifact-handoff.php' );
passthru( $alt_text_handoff_command, $alt_text_handoff_status );
if ( 0 !== $alt_text_handoff_status ) {
	exit( $alt_text_handoff_status );
}

$cleanup_custom_option_command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/behavior-cleanup-custom-option.php' );
passthru( $cleanup_custom_option_command, $cleanup_custom_option_status );
if ( 0 !== $cleanup_custom_option_status ) {
	exit( $cleanup_custom_option_status );
}

$outbound_dns_command = escapeshellarg( PHP_BINARY ) . ' -d disable_functions=dns_get_record,gethostbynamel,curl_version,curl_setopt ' . escapeshellarg( __DIR__ . '/behavior-outbound-dns-refresh.php' );
passthru( $outbound_dns_command, $outbound_dns_status );
if ( 0 !== $outbound_dns_status ) {
	exit( $outbound_dns_status );
}

require __DIR__ . '/behavior-output-harness.php';
require __DIR__ . '/behavior-performance-guards.php';
require __DIR__ . '/behavior-public-api.php';
require __DIR__ . '/behavior-pr-body-contract.php';

require __DIR__ . '/static-contracts.php';
require __DIR__ . '/static-repository-guardrails.php';
require __DIR__ . '/behavior-runtime-endpoint-policy.php';
require __DIR__ . '/behavior-content-format.php';
require __DIR__ . '/behavior-article-review.php';
require __DIR__ . '/behavior-credential-store.php';
require __DIR__ . '/behavior-cleanup.php';
require __DIR__ . '/behavior-disconnect-preserves-base-url.php';
require __DIR__ . '/behavior-outbound-policy.php';
require __DIR__ . '/behavior-cloud-addon-localization.php';
require __DIR__ . '/behavior-wordpress-ai-connector-result.php';
require __DIR__ . '/behavior-wordpress-ai-failure-projection.php';
require __DIR__ . '/behavior-wordpress-ai-connector-registration.php';
require __DIR__ . '/behavior-wordpress-ai-request-log-bridge.php';
require __DIR__ . '/behavior-ai-plugin-localization.php';
require __DIR__ . '/behavior-ai-plugin-localization-audit.php';
require __DIR__ . '/behavior-entitlement-summary.php';
require __DIR__ . '/behavior-settings-page-contract.php';
require __DIR__ . '/behavior-ai-task-contract.php';
require __DIR__ . '/behavior-wordpress-ai-connector-runtime.php';
require __DIR__ . '/behavior-media-derivative.php';
require __DIR__ . '/behavior-media-batch-transport.php';
require __DIR__ . '/behavior-image-context-evidence.php';
require __DIR__ . '/behavior-agent-feedback.php';
require __DIR__ . '/behavior-observability-collector.php';
require __DIR__ . '/behavior-site-knowledge-change-bridge.php';
require __DIR__ . '/behavior-site-knowledge-runtime-bridge.php';

require __DIR__ . '/behavior-wordpress-ai-provider-acceptance.php';

require __DIR__ . '/behavior-feature-pauses.php';
require __DIR__ . '/behavior-media-maintenance.php';
