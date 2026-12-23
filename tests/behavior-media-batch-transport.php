<?php
/**
 * Cloud media batch connector: signed HTTP and response verification fixtures.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
maca_load_addon_classes();
require_once MACA_TEST_ROOT . '/includes/class-cloud-media-batch-transport.php';

/** Enqueue a decoded-as-JSON Cloud envelope without any network egress. */
function maca_batch_cloud_reply( array $data, int $status = 200 ): void {
	$GLOBALS['maca_http_response_queue'][] = array(
		'response' => array( 'code' => $status ),
		'body'     => wp_json_encode( array( 'status' => 200 === $status ? 'ok' : 'error', 'data' => $data ) ),
	);
}

maca_reset_test_state();
maca_seed_settings( true );
$batch_key = 'smart_ask_media_batch_1';
$batch_run = 'run_' . str_repeat( '1', 32 );
$batch_sources = array(
	array( 'artifact_id' => 'art_' . str_repeat( '1', 32 ), 'sha256' => 'sha256:' . str_repeat( 'a', 64 ) ),
	array( 'artifact_id' => 'art_' . str_repeat( '2', 32 ), 'sha256' => 'sha256:' . str_repeat( 'b', 64 ) ),
);
$batch_pending = array(
	'contract_version'  => 'media_preview_batch_result.v1',
	'run_id'            => $batch_run,
	'status'            => 'queued',
	'outcome'           => 'pending',
	'idempotent_replay' => false,
	'counts'            => array( 'queued' => 2, 'running' => 0, 'succeeded' => 0, 'failed' => 0 ),
	'items'             => array( array( 'position' => 1, 'status' => 'queued' ), array( 'position' => 2, 'status' => 'queued' ) ),
);
$batch_lookup = array( 'execution_kind' => 'media_preview_batch', 'idempotency_key' => $batch_key, 'run_id' => $batch_run );
$batch_upload = array( 'contents' => 'fixture bytes', 'filename' => 'neutral.png', 'mime_type' => 'image/png' );

maca_assert( ! Npcink_Cloud_Media_Batch_Transport::is_enabled(), 'Batch connector is off by default.' );
foreach ( array(
	Npcink_Cloud_Media_Batch_Transport::upload_source( $batch_upload, 'fixture_upload_1' ),
	Npcink_Cloud_Media_Batch_Transport::submit( $batch_sources, $batch_key ),
	Npcink_Cloud_Media_Batch_Transport::status( $batch_run ),
	Npcink_Cloud_Media_Batch_Transport::recover( $batch_key ),
) as $batch_error ) {
	maca_assert( is_wp_error( $batch_error ) && 'cloud_media_batch_pilot_disabled' === $batch_error->get_error_code(), 'Default-off connector rejects the operation.' );
}
maca_assert( ! $GLOBALS['maca_http_requests'], 'Default-off attempts send zero HTTP requests.' );
define( 'NPCINK_CLOUD_ADDON_MEDIA_PREVIEW_BATCH_PILOT', true );
$GLOBALS['maca_wp_environment_type'] = 'production';
$batch_error = Npcink_Cloud_Media_Batch_Transport::submit( $batch_sources, $batch_key );
maca_assert( is_wp_error( $batch_error ) && 'cloud_media_batch_pilot_disabled' === $batch_error->get_error_code() && ! $GLOBALS['maca_http_requests'], 'The flag cannot enable the batch on production WordPress.' );
$GLOBALS['maca_wp_environment_type'] = 'local';
maca_seed_settings( false );
$batch_error = Npcink_Cloud_Media_Batch_Transport::recover( $batch_key );
maca_assert( is_wp_error( $batch_error ) && 'cloud_runtime_unverified' === $batch_error->get_error_code() && ! $GLOBALS['maca_http_requests'], 'Recovery requires a verified connection.' );
maca_seed_settings( true );

foreach ( array(
	Npcink_Cloud_Media_Batch_Transport::upload_source( array_replace( $batch_upload, array( 'mime_type' => 'image/webp' ) ), 'fixture_upload_1' ),
	Npcink_Cloud_Media_Batch_Transport::submit( $batch_sources, '' ),
	Npcink_Cloud_Media_Batch_Transport::submit( $batch_sources, ' spaces ' ),
	Npcink_Cloud_Media_Batch_Transport::submit( $batch_sources, $batch_key, 101 ),
	Npcink_Cloud_Media_Batch_Transport::submit( array( $batch_sources[0], $batch_sources[0] ), $batch_key ),
	Npcink_Cloud_Media_Batch_Transport::submit( array( $batch_sources[0], array( 'artifact_id' => $batch_sources[1]['artifact_id'], 'sha256' => array() ) ), $batch_key ),
	Npcink_Cloud_Media_Batch_Transport::status( $batch_run . '?x=1' ),
	Npcink_Cloud_Media_Batch_Transport::recover( '..' ),
	Npcink_Cloud_Media_Batch_Transport::submit( $batch_sources, 'preview:001' ),
	Npcink_Cloud_Media_Batch_Transport::recover( 'preview:001' ),
) as $batch_error ) {
	maca_assert( is_wp_error( $batch_error ) && 'cloud_media_batch_request_invalid' === $batch_error->get_error_code(), 'Invalid bounded batch input fails closed.' );
}
maca_assert( ! $GLOBALS['maca_http_requests'], 'Invalid inputs are rejected before a request is sent.' );

$batch_upload_artifact = array(
	'artifact_id'    => $batch_sources[0]['artifact_id'],
	'media_kind'     => 'image',
	'status'         => 'available',
	'content_type'   => 'image/png',
	'format'         => 'png',
	'width'          => 1,
	'height'         => 1,
	'filesize_bytes' => strlen( $batch_upload['contents'] ),
	'checksum'       => 'sha256:' . hash( 'sha256', $batch_upload['contents'] ),
	'expires_at'     => gmdate( 'c', time() + 1500 ),
	'purged_at'      => null,
);
$batch_upload_result = array( 'artifact_type' => 'media_upload_artifact', 'contract_version' => 'media_upload_result.v1', 'artifact' => $batch_upload_artifact );
maca_batch_cloud_reply( array( 'result' => $batch_upload_result ) );
$batch_uploaded = Npcink_Cloud_Media_Batch_Transport::upload_source( $batch_upload, 'fixture_upload_1' );
$batch_requests = $GLOBALS['maca_http_requests'];
maca_assert(
	array( 'artifact_id' => $batch_upload_artifact['artifact_id'], 'sha256' => $batch_upload_artifact['checksum'] ) === $batch_uploaded
	&& str_ends_with( $batch_requests[0]['url'], '/v1/runtime/media/uploads' )
	&& 'fixture_upload_1' === $batch_requests[0]['args']['headers']['Idempotency-Key']
	&& ! empty( $batch_requests[0]['args']['headers']['X-Npcink-Signature'] ),
	'Upload signs the existing media endpoint and returns only a locally checksum-verified reference.'
);
$batch_upload_result['artifact']['checksum'] = 'sha256:' . str_repeat( 'a', 64 );
maca_batch_cloud_reply( array( 'result' => $batch_upload_result ) );
maca_assert( is_wp_error( Npcink_Cloud_Media_Batch_Transport::upload_source( $batch_upload, 'fixture_upload_2' ) ), 'A wrong upload checksum cannot produce a batch reference.' );

$GLOBALS['maca_http_requests'] = array();
$GLOBALS['maca_http_response_queue'][] = new WP_Error( 'http_request_failed', 'fixture lost response' );
$batch_lost = Npcink_Cloud_Media_Batch_Transport::submit( $batch_sources, $batch_key );
maca_batch_cloud_reply( $batch_lookup );
maca_batch_cloud_reply( $batch_pending );
$batch_found = Npcink_Cloud_Media_Batch_Transport::recover( $batch_key );
$batch_requests = $GLOBALS['maca_http_requests'];
maca_assert(
	is_wp_error( $batch_lost ) && $batch_run === $batch_found['run_id'] && 'pending' === $batch_found['outcome']
	&& array( 'POST', 'GET', 'GET' ) === array_map( static fn( $request ) => $request['args']['method'], $batch_requests )
	&& str_ends_with( $batch_requests[0]['url'], '/v1/runtime/media/preview-batches' )
	&& $batch_key === $batch_requests[0]['args']['headers']['Idempotency-Key']
	&& array( 'sources' => $batch_sources, 'quality' => 82 ) === json_decode( $batch_requests[0]['args']['body'], true )
	&& str_ends_with( $batch_requests[1]['url'], '/v1/runs/by-idempotency/' . $batch_key )
	&& str_ends_with( $batch_requests[2]['url'], '/v1/runtime/media/preview-batches/' . $batch_run )
	&& ! isset( $batch_requests[1]['args']['headers']['Idempotency-Key'] )
	&& ! isset( $batch_requests[2]['args']['headers']['Idempotency-Key'] )
	&& 3 === count( array_filter( $batch_requests, static fn( $request ) => ! empty( $request['args']['headers']['X-Npcink-Signature'] ) ) ),
	'A lost acceptance response recovers the original signed batch via two GETs using the same key; no replay.'
);

foreach ( array( array( 'execution_kind' => 'media_derivative_batch' ), array( 'execution_kind' => 'media_derivative' ), array( 'idempotency_key' => 'other' ), array( 'run_id' => '../bad' ) ) as $batch_change ) {
	$GLOBALS['maca_http_requests'] = array();
	maca_batch_cloud_reply( array_replace( $batch_lookup, $batch_change ) );
	$batch_error = Npcink_Cloud_Media_Batch_Transport::recover( $batch_key );
	maca_assert( is_wp_error( $batch_error ) && 1 === count( $GLOBALS['maca_http_requests'] ), 'Wrong kind, key or malformed ID cannot proceed past the signed lookup.' );
}
$GLOBALS['maca_http_requests'] = array();
maca_batch_cloud_reply( array(), 404 );
maca_assert( is_wp_error( Npcink_Cloud_Media_Batch_Transport::recover( $batch_key ) ) && 1 === count( $GLOBALS['maca_http_requests'] ), 'Missing receipt is never authorization to submit.' );

$missing_run = array(
	'response' => array( 'code' => 404 ),
	'body'     => wp_json_encode( array( 'status' => 'error', 'error_code' => 'runtime.run_not_found', 'message' => 'Missing run' ) ),
);
$GLOBALS['maca_http_response_queue'][] = $missing_run;
$first_miss = Npcink_Cloud_Media_Batch_Transport::recover( $batch_key );
maca_assert( is_wp_error( $first_miss ) && 'runtime.run_not_found' === ( $first_miss->get_error_data()['cloud_error_code'] ?? null ), 'Only initial key lookup can report a missing run.' );
$GLOBALS['maca_http_requests'] = array();
maca_batch_cloud_reply( $batch_lookup );
$GLOBALS['maca_http_response_queue'][] = $missing_run;
$status_miss = Npcink_Cloud_Media_Batch_Transport::recover( $batch_key );
maca_assert(
	is_wp_error( $status_miss ) && 'cloud_media_batch_status_unavailable' === $status_miss->get_error_code()
	&& ! isset( $status_miss->get_error_data()['cloud_error_code'] )
	&& array( 'GET', 'GET' ) === array_column( array_column( $GLOBALS['maca_http_requests'], 'args' ), 'method' ),
	'An admitted batch with missing status never signals permission to dispatch again.'
);

foreach ( array(
	array( 'run_id' => 'run_' . str_repeat( '2', 32 ) ),
	array( 'items' => array( $batch_pending['items'][0], $batch_pending['items'][0] ) ),
	array( 'outcome' => 'complete' ),
	array( 'counts' => array_replace( $batch_pending['counts'], array( 'running' => 1 ) ) ),
) as $batch_change ) {
	maca_batch_cloud_reply( array_replace( $batch_pending, $batch_change ) );
	$batch_error = Npcink_Cloud_Media_Batch_Transport::status( $batch_run );
	maca_assert( is_wp_error( $batch_error ) && 'cloud_media_batch_response_invalid' === $batch_error->get_error_code(), 'Inconsistent ID, item identity, outcome or progress fails closed.' );
}
$batch_partial = array_replace( $batch_pending, array(
	'status'  => 'succeeded',
	'outcome' => 'partial_success',
	'counts'  => array( 'queued' => 0, 'running' => 0, 'succeeded' => 1, 'failed' => 1 ),
	'items'   => array(
		array( 'position' => 1, 'status' => 'succeeded', 'artifact_available' => false ),
		array( 'position' => 2, 'status' => 'failed', 'error_code' => 'media_batch.source_expired' ),
	),
) );
maca_batch_cloud_reply( $batch_partial );
$batch_result = Npcink_Cloud_Media_Batch_Transport::status( $batch_run );
maca_assert( 'partial_success' === $batch_result['outcome'] && false === $batch_result['items'][0]['artifact_available'] && ! isset( $batch_result['items'][0]['artifact'] ), 'Succeeded parent does not hide failed siblings or make expired results deliverable.' );

$batch_checksum = hash( 'sha256', 'fixture result' );
$batch_partial['items'][0]['artifact_available'] = true;
$batch_partial['items'][0]['result'] = array(
	'artifact_type' => 'media_derivative_artifact',
	'contract_version' => 'media_derivative_result.v3',
	'status' => 'qualified',
	'workflow_metadata' => array( 'operation' => 'image.transform.v1' ),
	'artifact' => array(
		'artifact_id' => 'art_' . str_repeat( 'c', 32 ),
		'artifact_reference' => array( 'artifact_id' => 'art_' . str_repeat( 'c', 32 ) ),
		'expires_at' => gmdate( 'c', time() + 1500 ),
		'suggested_filename' => 'media-derivative-webp-' . substr( $batch_checksum, 0, 8 ) . '.webp',
		'filename_basis' => array( 'owner' => 'wordpress_write_ability_final', 'strategy' => 'format_checksum', 'final_sanitize_unique_required' => true ),
		'mime_type' => 'image/webp',
		'format' => 'webp',
		'width' => 1,
		'height' => 1,
		'filesize_bytes' => strlen( 'fixture result' ),
		'checksum' => 'sha256:' . $batch_checksum,
		'processing_warnings' => array(),
		'transform_facts' => array(),
	),
);
maca_batch_cloud_reply( $batch_partial );
$batch_result = Npcink_Cloud_Media_Batch_Transport::status( $batch_run );
maca_assert( true === $batch_result['items'][0]['artifact_available'] && 'art_' . str_repeat( 'c', 32 ) === $batch_result['items'][0]['artifact']['artifact_id'], 'Verified available WebP metadata survives the bounded projection.' );
maca_assert( $batch_checksum === $batch_result['items'][0]['derivative_artifact']['sha256'] && ! isset( $batch_result['items'][1]['derivative_artifact'] ), 'Only an available validated result has the server-side Toolkit descriptor.' );
maca_assert( ! $GLOBALS['maca_http_response_queue'], 'Batch connector consumes only the expected HTTP responses.' );

$ordered = array();
$pending = $batch_pending;
$pending['items'] = array();
foreach ( range( 1, 6 ) as $n ) {
	$ordered[] = array( 'artifact_id' => 'art_' . str_repeat( (string) $n, 32 ), 'sha256' => 'sha256:' . str_repeat( 'a', 64 ) );
	$pending['items'][] = array( 'position' => $n, 'status' => 'queued' );
	$pending['counts']['queued'] = $n;
	if ( $n <= 5 ) {
		maca_batch_cloud_reply( $pending );
		$result = Npcink_Cloud_Media_Batch_Transport::submit( $ordered, $batch_key );
		maca_assert( ! is_wp_error( $result ) && count( $result['items'] ) === $n, 'All ordered batch sizes accepted.' );
	}
}
maca_batch_cloud_reply( $pending );
maca_assert( is_wp_error( Npcink_Cloud_Media_Batch_Transport::status( $batch_run ) ), 'Six-item status rejected.' );
maca_batch_cloud_reply( $batch_pending );
maca_assert( is_wp_error( Npcink_Cloud_Media_Batch_Transport::submit( array_slice( $ordered, 0, 3 ), $batch_key ) ), 'Wrong receipt size rejected.' );
$GLOBALS['maca_http_requests'] = array();
foreach ( array( array(), $ordered, array( $ordered[0], $ordered[1], $ordered[0] ), array( 1 => $ordered[0] ) ) as $invalid ) {
	maca_assert( is_wp_error( Npcink_Cloud_Media_Batch_Transport::submit( $invalid, $batch_key ) ), 'Reject invalid source list.' );
}
maca_assert( ! $GLOBALS['maca_http_requests'], 'Invalid source lists send nothing.' );
maca_reset_test_state();
