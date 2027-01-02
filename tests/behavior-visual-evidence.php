<?php
/** Existing knowledge evidence never authorizes a new request. */
require_once __DIR__ . '/helpers.php';
maca_load_addon_classes();
function get_post_meta( $id, $key, $single ) {
	maca_assert( 7 === $id && '_npcink_ai_media_file_replacement_history' === $key && $single, 'Only read the authorized replacement history.' );
	return $GLOBALS['history'];
}
$history = array();
$a = str_repeat( 'a', 64 );
$b = 'sha256:' . str_repeat( 'b', 64 );
$row = array( 'attachment_id' => 7, 'media_fingerprint' => strtoupper( $a ), 'visual_evidence' => array( 'status' => 'ready', 'visual_summary' => 'Cat', 'direct_wordpress_write' => true ) );
$read = static function ( $items, $current ) {
	return Npcink_Cloud_Site_Knowledge_Runtime_Bridge::existing_visual_evidence( array( 'status' => 'ready', 'media_evidence_items' => $items ), array( 7 => $current ) );
};
$hit = $read( array( $row ), 'sha256:' . $a );
maca_assert( 'reuse' === $hit[7]['visual_reuse_policy'] && false === $hit[7]['direct_wordpress_write'], 'Exact normalized fingerprint, suggestion only.' );
maca_assert( array() === $read( array(), $b ), 'Explicit empty result.' );
foreach ( array( null, array( $row, $row ), array( array( 'attachment_id' => 8 ) + $row ), array( array( 'media_fingerprint' => 'invalid' ) + $row ), array( array( 'visual_evidence' => array() ) + $row ) ) as $invalid ) {
	maca_assert( null === $read( $invalid, $b ), 'Unknown receipt is not a miss.' );
}
$history = array( array( 'new_media_fingerprint' => $b, 'derived_from_media_fingerprint' => $a, 'visual_reuse_policy' => 'reuse_with_human_check', 'transform_facts' => array( 'resize' ) ) );
maca_assert( 'reuse_with_human_check' === $read( array( $row ), $b )[7]['visual_reuse_policy'], 'Current replacement needs review.' );
$history[] = array( 'derived_from_media_fingerprint' => $b ) + $history[0];
maca_assert( array() === $read( array( $row ), $b ), 'Older matching history cannot override latest source.' );
$history[] = array( 'transform_facts' => array() ) + $history[0];
maca_assert( array() === $read( array( $row ), $b ), 'No transform facts, no reuse.' );
$history[] = array( 'visual_reuse_policy' => 'reuse' ) + $history[0];
$row['visual_evidence']['visual_reuse_policy'] = 'reuse_with_human_check';
maca_assert( 'reuse_with_human_check' === $read( array( $row ), $b )[7]['visual_reuse_policy'], 'Retain the stricter evidence policy.' );
$row['visual_evidence']['visual_reuse_policy'] = 'requires_reidentification';
maca_assert( array() === $read( array( $row ), $a ), 'Explicit reidentification blocks exact reuse.' );
$row['visual_evidence'] = array( 'status' => 'metadata_only' );
maca_assert( array() === $read( array( $row ), $a ), 'Valid metadata only is a miss.' );
maca_assert( null === $read( array( array( 'media_fingerprint' => 'bad' ) + $row ), $a ), 'Bad metadata fingerprint blocks recognition.' );
foreach ( array( array(), array( 'visual_summary' => '  ' ), array( 'subject_tags' => array( false ) ), array( 'visible_text' => 'bad' ), array( 'alt_text_basis' => array() ) ) as $empty ) {
	$row['visual_evidence'] = array( 'status' => 'ready' ) + $empty;
	maca_assert( null === $read( array( $row ), $a ), 'Empty or malformed ready evidence is unknown.' );
}
$row['visual_evidence'] = array( 'status' => 'ready', 'subject_tags' => array( 'Cat' ) );
maca_assert( isset( $read( array( $row ), $a )[7] ), 'A valid subject tag can establish visual content.' );

maca_seed_settings( true );
$grant = array( 'site_id' => 'site_test', 'enabled' => true, 'native_search' => false, 'generation' => str_repeat( 'a', 32 ) );
$matches = static function ( array $grant, string $version = 'site_knowledge_status.v1' ): bool {
	return Npcink_Cloud_Site_Knowledge_Runtime_Bridge::matches_media_delivery( array( 'contract_version' => $version, 'media_delivery' => $grant ) );
};
foreach ( array( 'production', 'development' ) as $env ) {
	$GLOBALS['maca_wp_environment_type'] = $env;
	$valid = array( 'environment' => $env ) + $grant;
	maca_assert( $matches( $valid ) && ! $matches( $valid, 'other' ), 'Only the matching status contract binds.' );
	foreach ( array( 'site_id' => 'other', 'environment' => 'production' === $env ? 'development' : 'production', 'enabled' => 1, 'native_search' => null, 'generation' => 'g1' ) as $key => $bad ) {
		maca_assert( ! $matches( array( $key => $bad ) + $valid ), 'Reject mismatched media delivery: ' . $key );
	}
}
$GLOBALS['maca_wp_environment_type'] = 'local';
maca_assert( ! $matches( array( 'environment' => 'local' ) + $grant ), 'A matching local label is not a managed binding.' );
