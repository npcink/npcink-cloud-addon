<?php
/** Deterministic delivery fixtures, NOT WordPress/MySQL or live Cloud acceptance. */
declare(strict_types=1);
require_once __DIR__ . '/helpers.php';
if ( ! function_exists( 'maca_add_public_post_fixture' ) ) {
	require_once __DIR__ . '/behavior-site-knowledge-change-bridge.php';
}

if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( $id ) { return $GLOBALS['typed_media_urls'][ $id ] ?? false; }
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id, $key, $single = false ) {
		if ( ! empty( $GLOBALS['typed_meta_cache_enabled'] ) ) {
			if ( ! isset( $GLOBALS['typed_meta_cache'][ $id ] ) ) { $GLOBALS['typed_meta_cache'][ $id ] = $GLOBALS['typed_media_alt'][ $id ] ?? ''; }
			return $GLOBALS['typed_meta_cache'][ $id ];
		}
		return $GLOBALS['typed_media_alt'][ $id ] ?? '';
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		if ( 'post_meta' === $group ) { unset( $GLOBALS['typed_meta_cache'][ $key ] ); }
		if ( 'options' === $group && isset( $GLOBALS['typed_option_cache_eviction'] ) ) { call_user_func( $GLOBALS['typed_option_cache_eviction'], $key ); }
		return true;
	}
}
/** Executes the REAL serialized-CAS call branch against isolated option storage. */
class TypedOptionCAS {
 public string $posts = 'fixture_posts';
 public string $last_error = '';
 public bool $fail_read = false;
 public function prepare( $sql, ...$args ) { $args = is_array( $args[0] ?? null ) ? $args[0] : $args; return vsprintf( $sql, $args ); }
 public function get_col( $sql ) {
  $this->last_error = $this->fail_read ? 'fixture database failure' : '';
  if ( $this->fail_read ) { return array(); }
  maca_assert( 1 === preg_match('/ID IN \(([0-9,]+)\)/', $sql, $matches), 'Media existence read stays an exact bounded ID query.' );
  return array_values(array_filter(array_map('intval',explode(',',$matches[1])),static function($id){return 'attachment' === ($GLOBALS['maca_posts'][$id]->post_type ?? '');}));
 }
	public string $options = 'fixture_options';
	public int $writes = 0;
	public $before_update = null;
	public $after_update = null;
	public function update( $table, $values, $where, $formats, $where_formats ): int {
		if ( $this->before_update ) { $callback = $this->before_update; $this->before_update = null; $callback(); }
		$current = get_option( $where['option_name'], array() );
		if ( serialize( $current ) !== $where['option_value'] ) { return 0; }
		$GLOBALS['maca_options'][ $where['option_name'] ] = unserialize( $values['option_value'] );
		$this->writes++;
		if ( $this->after_update ) { $callback = $this->after_update; $this->after_update = null; $callback(); }
		return 1;
	}
	public function delete( $table, $where, $formats ): int {
		if ( serialize( get_option( $where['option_name'], array() ) ) !== $where['option_value'] ) { return 0; }
		unset( $GLOBALS['maca_options'][ $where['option_name'] ] );
		$this->writes++;
		return 1;
	}
}

/** A record-only Cloud double: tests addon causality, never substitutes for B02. */
final class TypedCloudFixture {
	public array $runs = array();
	public array $results = array();
	public array $keys = array();
	public array $sources = array();
	public array $mutations = array();
	public array $headers = array();
	public bool $hold_producers = false;
	public bool $lose_next = false;
	public bool $malformed_presence = false;
	public $status_result_filter = null;
	public int $delete_calls = 0;
	public int $replays = 0;
	public $during_send = null;

	public function queue(): void { $GLOBALS['maca_http_response_queue'][] = array( $this, 'request' ); }
	public function request( $url, $args ) {
		$this->queue();
		if ( $this->during_send ) { $callback = $this->during_send; $this->during_send = null; $callback(); }
		if ( 'GET' === $args['method'] ) {
			if ( false !== strpos( $url, '/by-idempotency/' ) ) { return $this->response( $this->runs[ $this->keys[ basename( $url ) ] ?? '' ] ?? array() ); }
			if ( 'result' === basename( $url ) ) { return $this->response( $this->results[ basename( dirname( $url ) ) ] ?? array() ); }
			$id = basename( $url );
			return $this->response( $this->runs[ $id ] ?? array() );
		}
		$payload = json_decode( $args['body'], true );
		$input = $payload['input'];
		if ( 'site_knowledge_status.v1' === $payload['contract_version'] ) {
			if ( isset( $input['media_source_page'] ) ) {
				$after = $input['media_source_page']['after_source_id'];
				$ids = array_map( static function ( $key ) { return (int) substr( $key, 6 ); }, array_keys( array_filter( $this->sources, static function ( $value, $key ) use ( $after ) { return 0 === strpos( $key, 'media:' ) && (int) substr( $key, 6 ) > $after; }, ARRAY_FILTER_USE_BOTH ) ) );
				sort( $ids ); $more = count( $ids ) > 100; $ids = array_slice( $ids, 0, 100 );
				$result = array( 'media_source_page' => array( 'status' => 'complete', 'storage_scope' => 'relational_index', 'observed_at' => gmdate( 'c' ), 'source_ids' => $ids, 'after_source_id' => $after, 'limit' => 100, 'has_more' => $more, 'next_after_source_id' => $more ? end( $ids ) : 0 ) );
				if ( $this->status_result_filter ) { $result = call_user_func( $this->status_result_filter, $result ); }
				return $this->response( array( 'run_id' => 'typed-media-page', 'status' => 'succeeded', 'result' => $result ) );
			}
			$rows = array();
			foreach ( $input['source_items'] as $item ) {
				$present = isset( $this->sources[ $item['source_type'] . ':' . $item['source_id'] ] );
				$associated = 0;
				$rows[] = array_merge( $item, array( 'document_present' => $present, 'stored_chunk_count' => $present ? 1 : 0, 'public_document_present' => $present, 'public_chunk_count' => $present ? 1 : 0, 'associated_comment_document_count' => $associated, 'associated_comment_stored_chunk_count' => $associated ) );
			}
			$result = array( 'contract_version' => 'site_knowledge_status.v1', 'source_presence' => array( 'status' => 'complete', 'storage_scope' => 'relational_index', 'observed_at' => gmdate( 'c' ), 'requested_count' => count( $rows ), 'items' => $this->malformed_presence ? array() : $rows ) );
			if ( $this->status_result_filter ) { $result = call_user_func( $this->status_result_filter, $result ); }
			return $this->response( array( 'run_id' => 'typed-status-run', 'status' => 'succeeded', 'result' => $result ) );
		}
		$key = $args['headers']['Idempotency-Key'] ?? '';
		maca_assert( '' !== $key, 'Typed fixture receives the signed transport idempotency header.' );
		if ( isset( $this->keys[ $key ] ) ) {
			$this->replays++;
			return $this->response( array( 'run_id' => $this->keys[ $key ], 'idempotent_replay' => true ) );
		}
		$id = 'typed-run-' . ( count( $this->runs ) + 1 );
		$this->keys[ $key ] = $id;
		$this->headers[] = $args['headers'];
		$this->mutations[] = $payload;
		$delete = 'delete' === $input['sync_mode'];
		$status = ! $delete && $this->hold_producers ? 'running' : 'succeeded';
		$this->runs[ $id ] = array( 'run_id' => $id, 'site_id' => Npcink_Cloud_Addon_Settings::get_settings()['site_id'], 'ability_name' => 'npcink-cloud/site-knowledge-sync', 'contract_version' => 'site_knowledge_sync.v1', 'idempotency_key' => $key, 'execution_kind' => 'knowledge', 'provider_id' => 'site_knowledge', 'model_id' => 'site-knowledge-managed', 'instance_id' => 'cloud-runtime', 'status' => $status, 'error_code' => null, 'finished_at' => 'succeeded' === $status ? gmdate( 'c' ) : null );
		$count = count( $input['documents'] ?? array() ) + count( $input['media_items'] ?? array() ) + count( $input['comments'] ?? array() );
		$sync = array( 'sync_mode' => $input['sync_mode'], 'accepted_documents' => $count, 'indexed_documents' => $count, 'unchanged_documents' => 0, 'failed_documents' => 0, 'skipped_documents' => 0, 'skipped_due_to_quota' => 0 );
		$this->results[ $id ] = array( 'run_id' => $id, 'status' => $status, 'result' => array( 'run_id' => $id, 'contract_version' => 'site_knowledge_sync.v1', 'status' => 'completed', 'sync' => $sync ) );
		if ( $delete ) {
			$this->delete_calls++;
			foreach ( $input['source_items'] as $item ) { unset( $this->sources[ $item['source_type'] . ':' . $item['source_id'] ] ); }
		} elseif ( 'succeeded' === $status ) {
			foreach ( $input['documents'] ?? array() as $doc ) { $this->sources[ $doc['post_type'] . ':' . $doc['post_id'] ] = true; }
			foreach ( $input['media_items'] ?? array() as $media ) { $this->sources[ 'media:' . $media['attachment_id'] ] = true; }
		}
		if ( $this->lose_next ) { $this->lose_next = false; return new WP_Error( 'fixture_response_lost', 'Fixture response lost' ); }
		return $this->response( array( 'run_id' => $id, 'idempotent_replay' => false ) );
	}
	public function response( $data ): array { return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'status' => 'ok', 'data' => $data ) ) ); }
}

function typed_reset( bool $fresh = true ): TypedCloudFixture {
	maca_reset_site_knowledge_bridge_state();
	unset( $GLOBALS['wpdb'] );
	if ( $fresh ) { Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule(); }
	maca_seed_settings( true );
	$GLOBALS['wpdb'] = new TypedOptionCAS();
	$GLOBALS['typed_media_urls'] = array();
	$GLOBALS['typed_media_alt'] = array();
	$GLOBALS['typed_meta_cache_enabled'] = false;
	$GLOBALS['typed_meta_cache'] = array();
	$cloud = new TypedCloudFixture(); $cloud->queue(); return $cloud;
}
function typed_state(): array { return get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, array() ); }
function typed_scope(): array { return typed_state()['_lifecycle']['scopes'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() ] ?? array(); }
function typed_selection( string $type = 'post', int $id = 42 ): array { return array( array( 'source_type' => $type, 'source_id' => $id ) ); }
/** A historical choice is data, never a command to reconstruct or resend. */
function typed_frozen( string $type = 'post', int $id = 42, string $state = 'pending_delete' ): void {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$data = typed_state();
	$scope = typed_scope() + array( 'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'legacy_unknown' => false );
	$scope['sources'][ $type . ':' . $id ] = array( 'source_type' => $type, 'source_id' => $id, 'state' => $state, 'operation' => 'historical' );
	$scope['operations']['historical'] = array( 'id' => 'historical', 'status' => 'pending', 'action' => 'restore_pending' === $state ? 'restore' : 'exclude', 'polls' => 0, 'items' => typed_selection( $type, $id ) );
	$data['_lifecycle']['scopes'][ $b::lifecycle_scope() ] = $scope;
	update_option( $b::MAINTENANCE_OPTION, $data );
}
function typed_remove(): void {
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment( 598, (object) array( 'post_type' => 'attachment' ) );
}
function typed_tick( int $count = 1 ): void { for ( $i = 0; $i < $count; $i++ ) { Npcink_Cloud_Site_Knowledge_Change_Bridge::process_source_operations(); } }
/** Exercise receipt recovery through a real, eligible media writer. */
function typed_media_writer() {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	if ( ! isset( $GLOBALS['maca_posts'][599] ) ) { typed_image( 599 ); }
	$doc = $b::public_source( typed_selection( 'media', 599 )[0] );
	if ( ! $doc ) { return new WP_Error( 'not_public' ); }
	return $b::dispatch_mutation( array(
		'ability_name' => 'npcink-cloud/site-knowledge-sync', 'contract_version' => 'site_knowledge_sync.v1',
		'execution_pattern' => 'whole_run_offload', 'data_classification' => 'public_site_content', 'storage_mode' => 'result_only',
		'input' => array( 'contract_version' => 'site_knowledge_sync.v1', 'sync_mode' => 'refresh',
			'media_items' => array( $doc ), 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false ),
	) );
}
function typed_image( int $id = 501, int $parent = 42 ): void {
	maca_add_public_post_fixture( $id, 'attachment' );
	$post = $GLOBALS['maca_posts'][ $id ]; $post->post_status = 'inherit'; $post->post_parent = $parent; $post->post_mime_type = 'image/jpeg';
	$GLOBALS['typed_media_urls'][ $id ] = 'https://example.test/image-' . $id . '.jpg';
	$GLOBALS['typed_media_alt'][ $id ] = 'A public landscape';
}


$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
foreach ( array( array(), 'all', array( array( 'source_type' => 'text', 'source_id' => 42 ) ), array( array( 'source_type' => 'post', 'source_id' => '42' ) ), array( array( 'source_type' => 'post', 'source_id' => true ) ), array( array( 'source_type' => 'post', 'source_id' => -42 ) ), array( array( 'source_type' => 'post', 'source_id' => 42, 'site_id' => 'other' ) ), array_fill( 0, 101, typed_selection()[0] ) ) as $invalid ) {
	$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::normalize_source_selection( $invalid );
	maca_assert( is_wp_error( $result ) && 0 === count( $cloud->mutations ), 'K01-02 strict selectors fail before dispatch, including pre-dedup overflow.' );
}

$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
$media = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] );
maca_assert( is_array( $media ) && isset( $media['attachment_id'], $media['mime_type'], $media['url'], $media['media_fingerprint'] ) && ! isset( $media['visual_summary'] ), 'K01-06 real image metadata and stable fingerprint are produced without fabricated visual content.' );
foreach ( array( 'private', 'password', 'trash', 'unparented', 'mime', 'no_text' ) as $bad ) {
	$saved_parent = clone $GLOBALS['maca_posts'][42]; $saved_image = clone $GLOBALS['maca_posts'][501]; $saved_alt = $GLOBALS['typed_media_alt'][501];
	if ( 'private' === $bad ) { $GLOBALS['maca_posts'][42]->post_status = 'private'; }
	if ( 'password' === $bad ) { $GLOBALS['maca_posts'][42]->post_password = 'fixture'; }
	if ( 'trash' === $bad ) { $GLOBALS['maca_posts'][501]->post_status = 'trash'; }
	if ( 'unparented' === $bad ) { $GLOBALS['maca_posts'][501]->post_parent = 0; }
	if ( 'mime' === $bad ) { $GLOBALS['maca_posts'][501]->post_mime_type = 'video/mp4'; }
	if ( 'no_text' === $bad ) { $GLOBALS['maca_posts'][501]->post_title = ''; $GLOBALS['maca_posts'][501]->post_excerpt = ''; $GLOBALS['maca_posts'][501]->post_content = ''; $GLOBALS['typed_media_alt'][501] = ''; }
	maca_assert( null === Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] ), 'K01-05 rejects image ' . $bad . ' rather than treating inherit/URL as permission.' );
	$GLOBALS['maca_posts'][42] = $saved_parent; $GLOBALS['maca_posts'][501] = $saved_image; $GLOBALS['typed_media_alt'][501] = $saved_alt;
}
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 501 ); maca_run_site_knowledge_flush();
$image_input = $cloud->mutations[0]['input'];
maca_assert( isset( $image_input['media_items'] ) && ! isset( $image_input['post_ids'], $image_input['documents'] ), 'K01-08 actual image event uses media_items-only incremental refresh.' );
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();

update_option( 'npcink_cloud_native_article_scope', Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() );
maca_index_status();
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
maca_assert( array( 42 ) === array_keys( typed_scope()['initial']['ids'] ), 'Only article IDs are planned; images retain their own permission.' );
// Serialized CAS stale-owner path; the test branch models conditional SQL, not real MySQL.
$cas = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'compare_and_swap_delivery_state' ); $cas->setAccessible( true );
$old = typed_state(); $new = $old; $new['_lifecycle']['test_version'] = 1;
maca_assert( $cas->invoke( null, $old, $new ) && ! $cas->invoke( null, $old, $old ), 'K02-01 exact serialized compare rejects a stale option writer.' );
$before_cleanup = typed_state(); Npcink_Cloud_Addon_Cleanup::delete_all( Npcink_Cloud_Addon_Settings::get_settings() );
maca_assert( $before_cleanup === typed_state(), 'K02-06 disconnect cleanup retains old namespace records and unresolved writer identities.' );
unset( $GLOBALS['wpdb'] );



// Only the two real Toolbox media projections remain. Never trust supplied WP fields.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
$builder = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'operation_payload' ); $builder->setAccessible( true );
$media = $builder->invoke( null, array( 'sync_mode' => 'refresh', 'post_ids' => array( 501 ), 'media_items' => array( array( 'attachment_id' => 501, 'title' => 'PRIVATE_TITLE', 'visual_summary' => 'Landscape' ) ) ) );
foreach ( array( 'post_ids' => array( 42 ), 'documents' => array( array( 'post_id' => 42 ) ), 'comments' => array(), 'withdrawn_post_ids' => array( 42 ) ) as $field => $value ) {
	$bad = $media; $bad['input'][ $field ] = $value;
	maca_assert( is_wp_error( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::dispatch_runtime( $bad ) ) && ! $cloud->mutations, 'Toolbox rejects mixed or mismatched media: ' . $field );
}
Npcink_Cloud_Site_Knowledge_Runtime_Bridge::dispatch_runtime( $media );
$item = $cloud->mutations[0]['input']['media_items'][0] ?? array();
maca_assert( 'Landscape' === ( $item['visual_summary'] ?? '' ) && 501 === $item['attachment_id'] && ! str_contains( wp_json_encode( $item ), 'PRIVATE_TITLE' ), 'Toolbox keeps visual evidence with guest-only attachment metadata.' );

// Toolbox/public facade and alternate document spellings share the final suppression guard.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
typed_frozen();
$payload_builder = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'operation_payload' ); $payload_builder->setAccessible( true );
$payload = $payload_builder->invoke( null, array( 'sync_mode' => 'refresh', 'post_ids' => array( '42', '501' ), 'documents' => array( array( 'post_id' => 501, 'source_type' => 'media', 'title' => 'Excluded image' ), array( 'post_id' => 42, 'comment_id' => 3, 'comment_status' => 'approved', 'content_excerpt' => 'Excluded parent comment' ), array( 'post_id' => 42, 'post_type' => 'post', 'content_excerpt' => 'Excluded post' ) ) ) );
$refused = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::handle_toolbox_request( null, $payload, 'npcink-cloud/site-knowledge-sync', 'site_knowledge_sync.v1' );
maca_assert( is_wp_error( $refused ) && ! $cloud->mutations, 'K02-01 public Toolbox facade refuses misplaced image/comment documents and numeric-string selectors before dispatch.' );

// Known writers require multiple bounded checks before compensation.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image( 599 );
for ( $i = 0; $i < 9; $i++ ) { $GLOBALS['typed_media_alt'][599] = 'Old writer ' . $i; typed_media_writer(); }
typed_remove(); typed_tick( 2 );
maca_assert( 1 === $cloud->delete_calls && isset( typed_scope()['sources']['media:598'] ), 'Do not compensate until every producer is accounted for.' );
typed_tick( 9 );
maca_assert( 2 === $cloud->delete_calls && ! isset( typed_scope()['sources']['media:598'] ), 'One compensation after all nine receipts and fresh absence.' );

// Same durable scope: media acceptance is not a terminal witness, and history is not an active writer.
( static function (): void {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	foreach ( array( 'success', 'running', 'lost', 'unknown', 'wrong_key', 'wrong_site', 'failed', 'revoked', 'withdraw', 'race', 'withdrawn' ) as $case ) {
		$cloud = typed_reset();
		maca_add_public_post_fixture( 42 );
		update_option( 'npcink_cloud_native_article_scope', $b::lifecycle_scope() );
		typed_media_writer();
		$entry = reset( typed_scope()['dispatches'] );
		$run = &$cloud->runs[ $entry['run_id'] ];
		maca_assert( 'accepted' === $entry['send_state'] && 'succeeded' === $run['status'] && empty( typed_state()['_lifecycle']['owner'] ) && ! $b::health_snapshot()['buffer_count'], 'Joint: successful media receipt retained without owner or buffer.' );
		if ( 'running' === $case || 'lost' === $case ) {
			$GLOBALS['typed_media_alt'][599] = 'Another version';
			$cloud->hold_producers = 'running' === $case;
			$cloud->lose_next = 'lost' === $case;
			typed_media_writer();
		}
		if ( 'unknown' === $case ) { unset( $cloud->runs[ $entry['run_id'] ] ); }
		if ( 'wrong_key' === $case ) { $run['idempotency_key'] = 'another-key'; }
		if ( 'wrong_site' === $case ) { $run['site_id'] = 'another-site'; }
		if ( 'failed' === $case ) { $run['status'] = 'failed'; $run['error_code'] = 'site_knowledge.embedding_invalid'; }
		unset( $run );
		if ( 'revoked' === $case ) { $cloud->during_send = static function () { maca_set_site_knowledge_delivery_enabled( false ); }; }
		if ( 'race' === $case ) { $cloud->during_send = 'typed_remove'; }
		if ( 'withdraw' === $case || 'withdrawn' === $case ) {
			typed_remove();
			if ( 'withdrawn' === $case ) { typed_tick( 8 ); }
		}
		$before = typed_state();
		$history = typed_scope()['dispatches'];
		$writes = count( $cloud->mutations );
		$reads = count( $GLOBALS['maca_http_requests'] );
		$allowed = in_array( $case, array( 'success', 'withdrawn' ), true );
		if ( $allowed ) {
			maca_index_status( 0, 1 );
			$coverage = array_shift( $GLOBALS['maca_http_response_queue'] );
			$GLOBALS['maca_http_response_queue'] = array_fill( 0, count( $history ), array( $cloud, 'request' ) );
			$GLOBALS['maca_http_response_queue'][] = $coverage;
		}
		$start = $b::request_manual_index_operation( 'start' );
		if ( $allowed ) {
			maca_assert( ! is_wp_error( $start ) && array( 42 ) === array_keys( typed_scope()['initial']['ids'] ) && is_wp_error( $b::request_manual_index_operation( 'start' ) )
				&& $reads + count( $history ) + 1 === count( $GLOBALS['maca_http_requests'] ), 'Joint: exact terminal history permits one start: ' . $case );
		} else {
			maca_assert( is_wp_error( $start ) && empty( typed_scope()['initial'] ) && ( 'race' === $case ? isset( typed_scope()['sources']['media:598'] ) : $before === typed_state() ), 'Joint: no start: ' . $case );
		}
		maca_assert( $history === typed_scope()['dispatches'] && $writes === count( $cloud->mutations ) && ! $cloud->replays, 'Joint: no replay, mutation or receipt removal: ' . $case );
	}
	unset( $GLOBALS['wpdb'] );
} )();

// Pressure retirement: >500 actual distinct producer dispatches, preserving unresolved early writer.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
$cloud->hold_producers = true; typed_media_writer();
$unknown = reset( typed_scope()['dispatches'] ); $cloud->hold_producers = false;
$first_retired = null; $max_bytes = 0;
for ( $i = 0; $i < 520; $i++ ) {
	$GLOBALS['typed_media_alt'][599] = 'Continuous delivery ' . $i;
	$result = typed_media_writer();
	maca_assert( ! is_wp_error( $result ), 'Lifetime: actual producer dispatch succeeds at sequence ' . $i );
	if ( 0 === $i ) { $entries = typed_scope()['dispatches']; $first_retired = end( $entries ); $first_retired_payload = end( $cloud->mutations ); maca_assert( ! isset( $first_retired['payload'] ) && isset( $first_retired['run_id'], $first_retired['fingerprint'] ), 'Lifetime: accepted writers retain identity and fingerprint without duplicating long bodies.' ); }
	$max_bytes = max( $max_bytes, strlen( serialize( typed_state() ) ) );
}
maca_assert( count( $cloud->mutations ) === 521 && count( typed_scope()['dispatches'] ) < 400 && $unknown === typed_scope()['dispatches'][ $unknown['key'] ] && ! isset( typed_scope()['dispatches'][ $first_retired['key'] ] ) && $max_bytes <= 4194304, 'Lifetime: >500 real fixture producers retire only terminal records, retain unknown exact bytes and stay under total envelope budget.' );
fwrite( STDOUT, '[metric] producer_lifetime=' . json_encode( array( 'actual_mutations' => count( $cloud->mutations ), 'retained_dispatches' => count( typed_scope()['dispatches'] ), 'max_serialized_bytes' => $max_bytes, 'final_serialized_bytes' => strlen( serialize( typed_state() ) ) ) ) . PHP_EOL );
$before_replay = count( $cloud->mutations );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $first_retired_payload );
maca_assert( ! is_wp_error( $result ) && $cloud->replays === 1 && count( $cloud->mutations ) === $before_replay && end( typed_scope()['dispatches'] )['key'] === $first_retired['key'], 'Lifetime: retired identical producer reuses exact deterministic key, Cloud replay causes no new execution.' );

// Completed media removals cannot consume all 100 pending-operation slots.
$cloud = typed_reset();
for ( $id = 1; $id <= 105; ++$id ) {
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment( $id, (object) array( 'post_type' => 'attachment' ) );
	typed_tick( 3 );
}
maca_assert( 105 === $cloud->delete_calls && ! typed_scope()['sources'] && 1 === count( typed_scope()['operations'] ), 'Completed withdrawals retire without losing a later removal.' );
// Full and operation references protect terminal writers from pressure collection too.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
for ( $i = 0; $i < 399; $i++ ) { $GLOBALS['typed_media_alt'][599] = 'Protected writer ' . $i; typed_media_writer(); }
typed_remove();
$protected = typed_scope()['dispatches'];
typed_tick( 1 );
maca_assert( count( typed_scope()['dispatches'] ) === 400 && array_intersect_key( typed_scope()['dispatches'], $protected ) === $protected, 'Lifetime: active operation protects all 399 old terminal producer envelopes from pressure retirement.' );

// Byte pressure uses real retained payloads. Unresolved attempts never age out to fit a new write.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); $cloud->hold_producers = true;
$large = str_repeat( 'x', 700000 ); $accepted = 0; $blocked = false;
for ( $i = 0; $i < 8; $i++ ) {
	typed_image( 599 );
	$payload = $payload_builder->invoke( null, array( 'sync_mode' => 'refresh', 'media_items' => array( Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 599 )[0] ) + array( 'visual_summary' => $large . $i ) ) ) );
	$cloud->lose_next = true;
	$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload );
	if ( count( $cloud->mutations ) === $accepted ) { $blocked = true; break; }
	$accepted++;
	$entries = typed_scope()['dispatches']; $entry = end( $entries );
	maca_assert( isset( $entry['payload'] ) && ! isset( $entry['run_id'] ), 'Lifetime: lost responses retain immutable bodies for exact replay.' );
}
maca_assert( $blocked && $accepted >= 4 && count( typed_scope()['dispatches'] ) === $accepted && count( $cloud->mutations ) === $accepted && strlen( serialize( typed_state() ) ) <= 4194304, 'Lifetime: 4 MiB total serialized cap refuses a new send while retaining every unknown 700 KB payload/key.' );
fwrite( STDOUT, '[metric] unresolved_byte_pressure=' . json_encode( array( 'accepted_mutations' => $accepted, 'payload_text_bytes' => 700000, 'serialized_bytes' => strlen( serialize( typed_state() ) ), 'budget' => 4194304 ) ) . PHP_EOL );
unset( $GLOBALS['wpdb'] );

require_once MACA_TEST_ROOT . '/includes/class-cloud-addon-localization.php';
if ( ! function_exists( 'is_admin' ) ) { function is_admin(): bool { return (bool) ( $GLOBALS['maca_is_admin'] ?? false ); } }
if ( ! function_exists( 'determine_locale' ) ) { function determine_locale(): string { return (string) ( $GLOBALS['maca_locale'] ?? 'en_US' ); } }
$GLOBALS['maca_is_admin'] = true; $GLOBALS['maca_locale'] = 'zh_CN';
foreach ( array(
	'Help and feedback' => '帮助与反馈',
	'Send feedback to support' => '向支持团队反馈',
	'Automatic updates are delayed. AI may not find recent content.' => '自动更新延迟，AI 可能找不到最新内容。',
	'Site Knowledge needs verification before this request can continue.' => '站点知识库需要核对后才能继续此请求。',
 ) as $source => $translated ) {
	maca_assert( $translated === Npcink_Cloud_Addon_Localization::filter_gettext( $source, $source, 'npcink-cloud-addon' ) && 'Existing translation' === Npcink_Cloud_Addon_Localization::filter_gettext( 'Existing translation', $source, 'npcink-cloud-addon' ) && $source === Npcink_Cloud_Addon_Localization::filter_gettext( $source, $source, 'other-domain' ), 'Fixed copy: batch fallback preserves existing translations and other domains: ' . $source );
}


$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 501 );
$GLOBALS['maca_posts'][501]->post_status = 'trash';
maca_run_site_knowledge_flush();
maca_assert( ! $cloud->mutations, 'K01-05 image losing public eligibility before dispatch never falls back to legacy numeric post_ids.' );
unset( $GLOBALS['wpdb'] );


$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
typed_frozen();
update_option( 'npcink_cloud_native_article_scope', Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'start' );
maca_assert( is_wp_error( $result ) && array() === maca_legacy_full_cursor() && ! $cloud->mutations, 'REG-01 pending intent prevents a new full snapshot/clear in the same serialized CAS.' );
unset( $GLOBALS['wpdb'] );

// Metadata deletion and file replacement must reach the registered WP callbacks.
foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $meta_hook ) {
	foreach ( array( '_wp_attachment_image_alt', '_wp_attached_file' ) as $meta_key ) {
		$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
		Npcink_Cloud_Site_Knowledge_Change_Bridge::register();
		$old_media = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] );
		if ( '_wp_attachment_image_alt' === $meta_key ) {
			$GLOBALS['typed_media_alt'][501] = 'deleted_post_meta' === $meta_hook ? '' : 'Updated image ALT';
		} else {
			$GLOBALS['typed_media_urls'][501] = 'https://example.test/replaced-file.jpg';
		}
		foreach ( $GLOBALS['maca_actions'][ $meta_hook ][10] ?? array() as $listener ) {
			call_user_func_array( $listener['callback'], array_slice( array( 'deleted_post_meta' === $meta_hook ? array( 1 ) : 1, 501, $meta_key, '' ), 0, $listener['accepted_args'] ) );
		}
		maca_assert( array( 501 ) === ( get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() )['post_ids'] ?? array() ), 'Media metadata: ' . $meta_hook . ' for ' . $meta_key . ' buffers the attachment through the registered hook.' );
		maca_run_site_knowledge_flush();
		$new_media = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] );
		maca_assert( 1 === count( $cloud->mutations ) && $new_media === $cloud->mutations[0]['input']['media_items'][0] && $old_media['media_fingerprint'] !== $new_media['media_fingerprint'], 'Media metadata: ' . $meta_hook . ' for ' . $meta_key . ' delivers the current media revision.' );
	}
}
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_meta_change( 1, 501, '_edit_lock' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_meta_change( array( 1 ), 501, '_wp_attachment_metadata' );
$GLOBALS['maca_posts'][42]->post_status = 'private';
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_meta_change( array( 1 ), 501, '_wp_attachment_image_alt' );
maca_assert( empty( get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() )['post_ids'] ) && ! $cloud->mutations, 'Media metadata: unrelated metadata and private attachments never create a delivery.' );

// Old HTTP completion must acknowledge only the exact media revision it sent.
foreach ( array( 'alt', 'title', 'caption', 'description', 'url' ) as $changed_field ) {
	$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
	$before_media = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 501 );
	$during_buffer = array();
	$cloud->during_send = static function () use ( $changed_field, &$during_buffer ): void {
		if ( 'alt' === $changed_field ) {
			$GLOBALS['typed_media_alt'][501] = 'New public ALT edited during the old HTTP request';
			Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_meta_change( 1, 501, '_wp_attachment_image_alt' );
		} else {
			if ( 'url' === $changed_field ) { $GLOBALS['typed_media_urls'][501] = 'https://example.test/replaced-image.jpg'; }
			else {
				$post_field = array( 'title' => 'post_title', 'caption' => 'post_excerpt', 'description' => 'post_content' )[ $changed_field ];
				$GLOBALS['maca_posts'][501]->$post_field = 'New public ' . $changed_field . ' edited during the old HTTP request';
			}
			Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 501 );
		}
		$during_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
	};
	maca_run_site_knowledge_flush();
	$new_media = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] );
	$after_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
	maca_assert( $before_media === $cloud->mutations[0]['input']['media_items'][0] && array( 501 ) === $during_buffer['post_ids'], 'Media revision: old immutable payload is sent while the real ' . $changed_field . ' hook buffers the newer revision.' );
	maca_assert( array( 501 ) === ( $after_buffer['post_ids'] ?? array() ), 'Media revision: old HTTP completion preserves the newer ' . $changed_field . ' revision in the bounded buffer.' );
	maca_run_site_knowledge_flush();
	$after_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
	$keys = array_keys( $cloud->keys );
	maca_assert( 2 === count( $cloud->mutations ) && $new_media === $cloud->mutations[1]['input']['media_items'][0] && $before_media['media_fingerprint'] !== $new_media['media_fingerprint'] && $keys[0] !== $keys[1] && empty( $after_buffer['post_ids'] ), 'Media revision: next bounded flush sends the new ' . $changed_field . ' value with its own semantic key and then clears that revision.' );
	maca_run_site_knowledge_flush();
	maca_assert( 2 === count( $cloud->mutations ), 'Media revision: unchanged ' . $changed_field . ' does not create a third dispatch.' );
}

$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 501 );
$cloud->during_send = static function (): void {
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_meta_change( 1, 501, '_wp_attachment_image_alt' );
};
maca_run_site_knowledge_flush();
$after_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_run_site_knowledge_flush();
maca_assert( 1 === count( $cloud->mutations ) && empty( $after_buffer['post_ids'] ), 'Media revision: an in-flight hook with unchanged actual metadata is acknowledged normally without redundant delivery.' );
unset( $GLOBALS['wpdb'] );

// Another PHP request invalidates its own metadata cache, not this request's copy.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
$GLOBALS['typed_meta_cache_enabled'] = true;
$old_alt = get_post_meta( 501, '_wp_attachment_image_alt', true );
$GLOBALS['typed_meta_cache'][777] = 'Unrelated cached metadata';
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 501 );
$cloud->during_send = static function () use ( $old_alt ): void {
	// The backing store changes but the reader retains its old WordPress cache.
	$GLOBALS['typed_media_alt'][501] = 'New ALT committed by an independent PHP writer';
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_meta_change( 1, 501, '_wp_attachment_image_alt' );
	maca_assert( $old_alt === get_post_meta( 501, '_wp_attachment_image_alt', true ), 'Media cache: reader cache remains stale after the independent writer commits and buffers.' );
};
maca_run_site_knowledge_flush();
$after_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert( array( 501 ) === ( $after_buffer['post_ids'] ?? array() ) && $old_alt === $cloud->mutations[0]['input']['media_items'][0]['alt'], 'Media cache: old HTTP completion reloads actual metadata and preserves the independently committed revision.' );
maca_run_site_knowledge_flush();
$after_buffer = get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION, array() );
maca_assert( 2 === count( $cloud->mutations ) && $GLOBALS['typed_media_alt'][501] === $cloud->mutations[1]['input']['media_items'][0]['alt'] && empty( $after_buffer['post_ids'] ) && 'Unrelated cached metadata' === $GLOBALS['typed_meta_cache'][777], 'Media cache: next bounded flush delivers the new ALT, clears that revision, and leaves unrelated cached metadata alone.' );
$GLOBALS['typed_meta_cache_enabled'] = false;
$GLOBALS['typed_meta_cache'] = array();
unset( $GLOBALS['wpdb'] );

// G1: media suppression applies to the full snapshot and final producer dispatch.
foreach ( array( 'pending_delete', 'excluded', 'restore_pending' ) as $state ) {
	$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); maca_add_public_post_fixture( 43, 'page' ); typed_image(); typed_image( 502 );
	$cloud->sources = array( 'post:42' => true, 'page:43' => true, 'media:501' => true, 'media:502' => true );
	typed_frozen( 'media', 501, $state );
	$before = typed_state(); typed_tick( 3 );
	maca_assert( typed_state() === $before && ! $cloud->mutations, 'Never advance a historical selection: ' . $state );
	$builder = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'operation_payload' ); $builder->setAccessible( true );
	$payload = $builder->invoke( null, array( 'sync_mode' => 'refresh', 'media_items' => array( Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] ), Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 502 )[0] ) ) ) );
	$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload );
	maca_assert( ! is_wp_error( $result ) && array( 502 ) === array_column( end( $cloud->mutations )['input']['media_items'], 'attachment_id' ) && $state === typed_scope()['sources']['media:501']['state'], 'G1 final guarded producer omits ' . $state . ' media even when the caller supplies a stale mixed payload.' );
}

// A cached summary cannot confirm the removal of a selected attachment.
foreach ( array( 'present', 'incomplete' ) as $fault ) {
	$cloud = typed_reset(); typed_remove(); typed_tick();
	$reads = 0;
	$cloud->status_result_filter = static function ( $result ) use ( $fault, &$reads ) {
		++$reads;
		if ( 'present' === $fault ) { $result['source_presence']['items'][0]['document_present'] = true; }
		else { $result['source_presence']['items'] = array(); }
		return $result;
	};
	typed_tick( 3 );
	maca_assert( 3 === $reads && isset( typed_scope()['sources']['media:598'] ), 'Only a complete fresh absence releases the attachment.' );
}
// Media deletion and missed-notification recovery use real connector/CAS code with isolated SQL/Cloud doubles.
final class MediaSourceSQL extends TypedOptionCAS {
	public function update( $table, $values, $where, $formats, $where_formats ): int {
		// MySQL reports changed rows, not matched rows, for an identical value.
		if ( $values['option_value'] === $where['option_value'] ) { return 0; }
		return parent::update( $table, $values, $where, $formats, $where_formats );
	}
}
function media_reset(): TypedCloudFixture { $cloud=typed_reset(); $GLOBALS['wpdb']=new MediaSourceSQL(); return $cloud; }

$cloud=media_reset(); maca_add_public_post_fixture(42); typed_image();
$removed=clone $GLOBALS['maca_posts'][501];
$cloud->sources=array('media:501'=>true,'post:501'=>true);
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment(501,$removed);
maca_assert(empty(typed_scope()['operations']),'A deletion event before real DB removal never withdraws an existing attachment.');
unset($GLOBALS['maca_posts'][501]);
update_option(Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION,array('post_ids'=>array(501),'attempts'=>0));
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment(501,$removed);
maca_assert(1===count(typed_scope()['operations'])&&!$cloud->mutations&&!get_option(Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION,array()),'Permanent deletion durably queues exact media withdrawal and removes the obsolete untyped buffer ID before HTTP.');
typed_tick(5);
maca_assert(!isset($cloud->sources['media:501'])&&isset($cloud->sources['post:501'])&&!isset(typed_scope()['sources']['media:501']),'Media deletion confirms absence, preserves same-ID text and does not create a permanent user exclusion.');
typed_image(); Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change(501);
maca_assert(in_array(501,get_option(Npcink_Cloud_Site_Knowledge_Change_Bridge::BUFFER_OPTION)['post_ids'],true),'A later real attachment can be delivered again after withdrawal.');
maca_assert(
	! method_exists( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'request_source_operation' )
	&& ! is_callable( array( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'enqueue_source_operation' ) ),
	'No public manual exclusion, restore or arbitrary media withdrawal entry point remains.'
);

// Bootstrap must preserve withdrawal progress after consent is switched off.
foreach ( array( 'existing', 'missing', 'due' ) as $wakeup ) {
	$cloud = media_reset(); maca_add_public_post_fixture( 42 ); typed_image(); typed_image( 502 );
	$removed = clone $GLOBALS['maca_posts'][501];
	$cloud->sources = array( 'media:501' => true, 'media:502' => true, 'post:501' => true );
	unset( $GLOBALS['maca_posts'][501] );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment( 501, $removed );
	maca_set_site_knowledge_delivery_enabled( false );
	$hook = Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK;
	if ( 'missing' === $wakeup ) { wp_clear_scheduled_hook( $hook ); }
	$paused_health = Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
	maca_assert( 'disabled' === $paused_health['status'] && $paused_health['media_cleanup_pending'], 'Disabled delivery retains separate cleanup evidence.' );
	if ( 'due' === $wakeup ) { $GLOBALS['maca_scheduled_events'][$hook] = time() - 1; }
	$before = wp_next_scheduled( $hook ); $http = count( $GLOBALS['maca_http_requests'] );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule();
	maca_assert( false !== wp_next_scheduled( $hook ) && ( 'due' !== $wakeup || $before === wp_next_scheduled( $hook ) ) && $http === count( $GLOBALS['maca_http_requests'] ), 'Disabled bootstrap retains or recovers the withdrawal wakeup without HTTP or postponing due work: ' . $wakeup );
	for ( $i = 0; $i < 8 && false !== wp_next_scheduled( $hook ); $i++ ) {
		Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule();
		maca_run_site_knowledge_flush();
	}
	Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule();
	$op = reset( typed_scope()['operations'] );
	maca_assert( ! Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['media_cleanup_pending'], 'Completed removal clears the cleanup signal.' );
	maca_assert( 'completed' === $op['status'] && array( 'media:502', 'post:501' ) === array_keys( $cloud->sources ) && false === wp_next_scheduled( $hook ) && false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::RECONCILE_HOOK ) && ! Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled(), 'Consumed Cron callbacks finish only the queued withdrawal, preserve valid sources, stop scheduling and keep consent off.' );
	foreach ( $cloud->mutations as $mutation ) { maca_assert( 'delete' === $mutation['input']['sync_mode'], 'Paused delivery never dispatches uploads during withdrawal cleanup.' ); }
}

foreach ( array( 'unverified', 'other_site', 'blocked' ) as $inactive ) {
	$cloud = media_reset(); $cloud->sources = array( 'media:501' => true );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
	maca_set_site_knowledge_delivery_enabled( false );
	$original = typed_scope()['operations'];
	if ( 'unverified' === $inactive ) {
		$settings = Npcink_Cloud_Addon_Settings::get_settings(); $settings['verified'] = false; Npcink_Cloud_Addon_Settings::write_settings( $settings );
	} elseif ( 'other_site' === $inactive ) {
		$settings = Npcink_Cloud_Addon_Settings::get_settings(); $settings['site_id'] = 'other-site'; Npcink_Cloud_Addon_Settings::write_settings( $settings );
	} else {
		$state = typed_state(); $ns = Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
		foreach ( $state['_lifecycle']['scopes'][$ns]['operations'] as &$op ) { $op['status'] = 'blocked'; } unset( $op );
		update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, $state );
	}
	$before = typed_state(); $http = count( $GLOBALS['maca_http_requests'] );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule();
	maca_run_site_knowledge_flush();
	maca_assert( false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ) && $http === count( $GLOBALS['maca_http_requests'] ) && $before === typed_state(), 'Inactive cleanup retains its durable state without waking Cron or HTTP: ' . $inactive );
	if ( 'unverified' === $inactive || 'other_site' === $inactive ) {
		$settings = Npcink_Cloud_Addon_Settings::get_settings(); $settings['verified'] = true; $settings['site_id'] = 'site_test'; Npcink_Cloud_Addon_Settings::write_settings( $settings );
		Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule();
		maca_assert( $original === typed_scope()['operations'] && false !== wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ), 'Returning verified credentials recover only their original pending cleanup: ' . $inactive );
	}
}

// Paused restores must not spend polls or starve a later cleanup operation.
$cloud = media_reset(); maca_add_public_post_fixture( 42 ); typed_image();
typed_frozen( 'post', 42, 'restore_pending' );
$restore = reset( typed_scope()['operations'] );
$removed = clone $GLOBALS['maca_posts'][501]; $cloud->sources['media:501'] = true;
unset( $GLOBALS['maca_posts'][501] );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment( 501, $removed );
maca_set_site_knowledge_delivery_enabled( false );
for ( $i = 0; $i < 8; $i++ ) { Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule(); maca_run_site_knowledge_flush(); }
$paused = typed_scope()['operations'][$restore['id']];
maca_assert( 'pending' === $paused['status'] && $restore['polls'] === $paused['polls'] && ! isset( $cloud->sources['media:501'] ) && false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ), 'Paused restore retains its retry budget, allows later withdrawal and does not keep Cron awake alone.' );
maca_set_site_knowledge_delivery_enabled( true ); typed_tick( 8 );
maca_assert( $restore === typed_scope()['operations']['historical'] && 1 === $cloud->delete_calls, 'Renewed consent never replays a retired restore.' );

$cloud=media_reset(); typed_image(2); maca_add_public_post_fixture(1);
for($id=1;$id<=205;$id++){$cloud->sources['media:'.$id]=true;}
$cloud->sources['post:1']=true;
for($page=1;$page<=3;$page++){
 Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
 maca_assert(($page<3?$page*100:0)===typed_scope()['media_reconcile_after'],'Media reconciliation advances a stable bounded keyset and restarts after its last page.');
}
maca_assert(3===count(typed_scope()['operations'])&&!$cloud->mutations,'Three read-only pages retain missing identities before any cleanup request.');
typed_tick(15);
maca_assert(array('media:2','post:1')===array_keys($cloud->sources),'Missed notifications are repaired without deleting current attachments or same-ID text.');

foreach ( array( false, true ) as $fills_during_read ) {
	$cloud = media_reset();
	$scope_state = typed_state();
	$scope_state['_lifecycle']['scopes'] = array();
	for ( $scope_id = 1; $scope_id <= 8; $scope_id++ ) {
		$scope_state['_lifecycle']['scopes'][ hash( 'sha256', 'fixture-scope-' . $scope_id ) ] = array(
			'sources' => array(), 'operations' => array(), 'dispatches' => array(), 'media_reconcile_after' => $scope_id,
		);
	}
	$initial_scope_state = $scope_state;
	if ( $fills_during_read ) {
		array_pop( $initial_scope_state['_lifecycle']['scopes'] );
		$cloud->during_send = static function () use ( $scope_state ): void {
			update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, $scope_state );
		};
	}
	update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, $initial_scope_state );
	$http_before_scope_cap = count( $GLOBALS['maca_http_requests'] );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
	maca_assert(
		$scope_state === typed_state()
		&& $http_before_scope_cap + ( $fills_during_read ? 1 : 0 ) === count( $GLOBALS['maca_http_requests'] )
		&& 'durability_full' === Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['media_reconcile_error'],
		'Media reconciliation preserves the entire envelope when the eighth scope is taken ' . ( $fills_during_read ? 'during' : 'before' ) . ' the Cloud read.'
	);
}

// Only a known scan-only scope is reusable; replacement is part of the original envelope CAS.
foreach ( array( 'media', 'operation', 'dispatch', 'multiple', 'oversized', 'during_read', 'during_cas', 'owner', 'legacy_cursor' ) as $case ) {
	$cloud = media_reset();
	maca_add_public_post_fixture( 42 );
	$state = typed_state();
	$scopes = array();
	for ( $i = 1; $i <= 8; $i++ ) {
		$scopes[ hash( 'sha256', 'retained-scope-' . $i ) ] = array(
			'sources' => array(), 'operations' => array(), 'dispatches' => array(),
			'legacy_unknown' => false, 'media_reconcile_after' => $i,
		);
	}
	$keys = array_keys( $scopes );
	$prunable = $keys[7];
	$scopes[ $keys[0] ]['sources'] = array( 'post:42' => array( 'state' => 'excluded' ) );
	$scopes[ $keys[1] ]['operations'] = array( 'pending_intent' => array( 'status' => 'pending' ) );
	$scopes[ $keys[2] ]['dispatches'] = array( 'uncertain_writer' => array( 'send_state' => 'uncertain' ) );
	$scopes[ $keys[3] ]['legacy_unknown'] = true;
	$scopes[ $keys[4] ]['producer_generation'] = 'restore_fixture';
	$scopes[ $keys[5] ]['retire_cursor'] = 0;
	unset( $scopes[ $keys[6] ]['legacy_unknown'] );
	if ( 'multiple' === $case ) {
		$scopes[ $keys[6] ]['legacy_unknown'] = false;
		$prunable = $keys[6];
	} elseif ( 'oversized' === $case ) {
		$scopes[ hash( 'sha256', 'scope-from-a-legacy-over-budget-envelope' ) ] = $scopes[ $prunable ];
	}
	$state['_lifecycle']['scopes'] = $scopes;
	if ( 'owner' === $case ) {
		$state['_lifecycle']['owner'] = array( 'scope' => $prunable, 'key' => 'legacy_receipt', 'phase' => 'sending' );
	} elseif ( 'legacy_cursor' === $case ) {
		$state['request_id'] = 'legacy_full_delivery';
	}
	update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, $state );
	$save_receipt = static function () use ( $state, $prunable ): void {
		$state['_lifecycle']['scopes'][ $prunable ]['dispatches']['new_receipt'] = array( 'send_state' => 'uncertain' );
		update_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, $state );
	};
	if ( 'during_read' === $case ) {
		$cloud->during_send = $save_receipt;
	} elseif ( 'during_cas' === $case ) {
		$GLOBALS['wpdb']->before_update = $save_receipt;
	}
	if ( 'operation' === $case ) {
		typed_remove();
	} elseif ( 'dispatch' === $case ) {
		typed_media_writer();
	} else {
		Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
	}
	$after = typed_state()['_lifecycle']['scopes'];
	if ( in_array( $case, array( 'media', 'operation', 'dispatch', 'multiple' ), true ) ) {
		unset( $scopes[ $prunable ] );
		maca_assert( 8 === count( $after ) && ! isset( $after[ $prunable ] ) && array_intersect_key( $after, $scopes ) === $scopes && ! empty( typed_scope() ), 'A ' . $case . ' allocation replaces only the known scan-only scope.' );
	} else {
		if ( in_array( $case, array( 'during_read', 'during_cas' ), true ) ) {
			$state['_lifecycle']['scopes'][ $prunable ]['dispatches']['new_receipt'] = array( 'send_state' => 'uncertain' );
		}
		maca_assert( $state === typed_state() && empty( typed_scope() ) && ! $cloud->mutations, 'Scope retirement retains the whole envelope for ' . $case . '.' );
	}
}

// Exercise the actual hourly callback; a standalone media check is not a cron receipt.
( static function (): void {
	$b = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
	$args = array( 'native_article_change.v1' );
	foreach ( array( 'healthy', 'page_error', 'coverage_error', 'schedule_error', 'scope_changed' ) as $case ) {
		$cloud = media_reset();
		update_option( 'npcink_cloud_native_article_scope', $b::lifecycle_scope() );
		maca_add_public_post_fixture( 42 );
		$b::handle_saved_post( 42, get_post( 42 ) );
		wp_clear_scheduled_hook( $b::FLUSH_HOOK, $args );
		$old = '2000-01-01T00:00:00+00:00';
		update_option( $b::STATUS_OPTION, array( 'last_reconciled_at' => $old ) );
		if ( 'coverage_error' === $case ) {
			array_unshift( $GLOBALS['maca_http_response_queue'], new WP_Error( 'unavailable' ) );
		} else {
			maca_index_status();
		}
		if ( 'page_error' === $case ) { $cloud->status_result_filter = static fn() => array(); }
		if ( 'scope_changed' === $case ) {
			$cloud->during_send = static function () { update_option( 'npcink_cloud_native_article_scope', 'other' ); };
		}
		wp_schedule_single_event( time() + 600, $b::FLUSH_HOOK );
		if ( 'schedule_error' === $case ) { $GLOBALS['maca_schedule_single_failures_remaining'] = 1; }
		$b::buffer_recent_public_content();
		if ( 'scope_changed' === $case ) { update_option( 'npcink_cloud_native_article_scope', $b::lifecycle_scope() ); }
		$health = $b::health_snapshot();
		maca_assert( ( 'healthy' === $case ) === ( $old !== $health['last_reconciled_at'] ), 'Only completed hourly work advances the receipt: ' . $case );
		maca_assert( ! $cloud->mutations && 1 === $health['buffer_count'], 'Reconciliation never sends or discards an article: ' . $case );
		if ( 'schedule_error' === $case ) {
			maca_assert( '' === $health['next_flush_at'], 'Generic wakeup is not evidence of article delivery.' );
		} else {
			maca_assert( wp_next_scheduled( $b::FLUSH_HOOK, $args ) === strtotime( $health['next_flush_at'] ), 'Article-only health reads the argument-specific event.' );
		}
	}
} )();

$cloud=media_reset(); maca_add_public_post_fixture(42); typed_image(); $cloud->sources=array('media:501'=>true);
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
$unchanged_state=typed_state(); $writes_before=$GLOBALS['wpdb']->writes;
update_option(Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION,array('last_media_reconciled_at'=>'2000-01-01T00:00:00+00:00','media_reconcile_error'=>'previous_failure'));
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
$receipt=get_option(Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION,array());
maca_assert('2000-01-01T00:00:00+00:00'!==$receipt['last_media_reconciled_at']&&''===$receipt['media_reconcile_error'],'Successful unchanged media pages refresh their receipt and clear the prior error with real MySQL no-op update semantics.');
maca_assert($unchanged_state===typed_state()&&$writes_before===$GLOBALS['wpdb']->writes&&!$cloud->mutations,'A healthy unchanged media page needs no lifecycle write or Cloud mutation.');

$cloud=media_reset(); $cloud->sources=array('media:501'=>true); $GLOBALS['wpdb']->fail_read=true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
maca_assert(empty(typed_scope()['operations'])&&empty(typed_scope()['media_reconcile_after'])&&!$cloud->mutations&&!empty(Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['media_reconcile_error']),'DB failure is visible and never becomes absence or cursor progress.');
$GLOBALS['wpdb']->fail_read=false;
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
maca_assert(1===count(typed_scope()['operations']),'The next healthy reconciliation recovers the missed deletion.');

foreach(array('missing','duplicate','partial','wrong_cursor','stale','string_id','next')as$fault){
 $cloud=media_reset();$cloud->sources=array('media:501'=>true);
 $cloud->status_result_filter=static function($result)use($fault){$p=&$result['media_source_page'];switch($fault){case'missing':unset($result['media_source_page']);break;case'duplicate':$p['source_ids']=array(501,501);break;case'partial':$p['has_more']=true;$p['next_after_source_id']=501;break;case'wrong_cursor':$p['after_source_id']=7;break;case'stale':$p['observed_at']='2000-01-01T00:00:00Z';break;case'string_id':$p['source_ids']=array('501');break;case'next':$p['next_after_source_id']=501;break;}return$result;};
 Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
 maca_assert(empty(typed_scope()['operations'])&&!$cloud->mutations,'Malformed/unsupported Cloud page '.$fault.' fails closed without deletion.');
}

$cloud=media_reset();$cloud->sources=array('media:501'=>true);
$cloud->during_send=static function(){$settings=Npcink_Cloud_Addon_Settings::get_settings();$settings['site_id']='changed-site';Npcink_Cloud_Addon_Settings::write_settings($settings);};
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
maca_assert(empty(typed_scope()['operations'])&&!$cloud->mutations,'Credential changes during enumeration cannot schedule deletes in a different site scope.');

$cloud=media_reset();$cloud->sources=array('media:501'=>true);maca_set_site_knowledge_delivery_enabled(false);$http=count($GLOBALS['maca_http_requests']);
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment(501,(object)array('post_type'=>'attachment'));
maca_assert($http===count($GLOBALS['maca_http_requests'])&&empty(typed_scope()['operations']),'Disabled delivery schedules no automatic media reads or withdrawals.');

$cloud=media_reset();maca_add_public_post_fixture(42);typed_image();$removed=clone$GLOBALS['maca_posts'][501];$cloud->hold_producers=true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation(array('ability_name'=>'npcink-cloud/site-knowledge-sync','contract_version'=>'site_knowledge_sync.v1','execution_pattern'=>'whole_run_offload','input'=>array('contract_version'=>'site_knowledge_sync.v1','sync_mode'=>'refresh','media_items'=>array(Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source(typed_selection('media',501)[0])),'write_posture'=>'suggestion_only','direct_wordpress_write'=>false),'data_classification'=>'public_site_content','storage_mode'=>'result_only','timeout_seconds'=>60,'retry_max'=>0));
$old_id=array_key_first($cloud->runs);unset($GLOBALS['maca_posts'][501]);
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment(501,$removed);typed_tick(3);
maca_assert(isset(typed_scope()['sources']['media:501']),'An old running media producer keeps withdrawal pending.');
$cloud->runs[$old_id]['status']='succeeded';$cloud->runs[$old_id]['finished_at']=gmdate('c');$cloud->sources['media:501']=true;typed_tick(8);
maca_assert(!isset($cloud->sources['media:501'])&&!isset(typed_scope()['sources']['media:501'])&&$cloud->delete_calls>=2,'Late media writer is fenced and compensated before withdrawal is acknowledged.');

// A failed record may be closed for automatic absence repair without proving exit.
foreach ( array( 'matching', 'wrong_site', 'late_before_presence', 'persistent_late_writes' ) as $receipt ) {
	$cloud = media_reset();
	maca_add_public_post_fixture( 42 );
	typed_image();
	$removed = clone $GLOBALS['maca_posts'][501];
	$cloud->hold_producers = true;
	typed_media_writer();
	$old_id = array_key_first( $cloud->runs );
	$cloud->runs[$old_id]['status'] = 'failed';
	$cloud->runs[$old_id]['error_code'] = 'runtime.operator_stale_running_failed';
	$cloud->runs[$old_id]['finished_at'] = gmdate( 'c' );
	if ( 'wrong_site' === $receipt ) { $cloud->runs[$old_id]['site_id'] = 'wrong-site'; }
	$cloud->sources = array( 'media:501' => true, 'post:42' => true );
	unset( $GLOBALS['maca_posts'][501] );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment( 501, $removed );
	if ( 'persistent_late_writes' === $receipt ) {
		$cloud->status_result_filter = static function ( $result ) use ( $cloud ) {
			if ( isset( $result['source_presence'] ) ) {
				$cloud->sources['media:501'] = true;
				$result['source_presence']['items'][0] = array_merge( $result['source_presence']['items'][0], array( 'document_present' => true, 'public_document_present' => true, 'stored_chunk_count' => 1, 'public_chunk_count' => 1 ) );
			}
			return $result;
		};
		typed_tick( 150 );
		$operation = reset( typed_scope()['operations'] );
		$deletes = $cloud->delete_calls;
		typed_tick( 10 );
		maca_assert( 'blocked' === $operation['status'] && 121 === $operation['polls'] && $deletes > 2 && $deletes === $cloud->delete_calls, 'Persistent late writes hit the outer poll cap and cannot dispatch further compensation.' );
		continue;
	}
	typed_tick( 3 );
	if ( 'late_before_presence' === $receipt ) {
		maca_assert( 2 === $cloud->delete_calls, 'The first compensation has executed before the simulated late write.' );
		$cloud->sources['media:501'] = true;
	}
	typed_tick( 8 );
	$scope = typed_scope();
	$operation = reset( $scope['operations'] );
	if ( 'wrong_site' === $receipt ) {
		maca_assert( 'pending' === $operation['status'] && 1 === $cloud->delete_calls, 'Media repair does not accept a failed receipt with the wrong site identity.' );
		continue;
	}
	$dispatch = reset( $scope['dispatches'] );
	$expected_deletes = 'late_before_presence' === $receipt ? 3 : 2;
	maca_assert( 'completed' === $operation['status'] && array( $dispatch['key'] => $old_id ) === $operation['unverified_writers'] && empty( $operation['old_terminal'] ) && $old_id === $dispatch['run_id'] && $expected_deletes === $cloud->delete_calls && ! isset( $scope['sources']['media:501'] ) && ! isset( $cloud->sources['media:501'] ) && isset( $cloud->sources['post:42'] ), 'Automatic absence is confirmed after C1 while the old producer and its unverified exit remain recorded.' );
	$cloud->sources['media:501'] = true;
	Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
	typed_tick( 8 );
	maca_assert( ! isset( $cloud->sources['media:501'] ) && isset( $cloud->sources['post:42'] ) && $expected_deletes + 2 === $cloud->delete_calls, 'Hourly reconciliation compensates a later write from a failed run whose exit is unverified.' );
}

$cloud=media_reset();$cloud->sources=array('media:501'=>true);
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();typed_image();typed_tick();
maca_assert(!$cloud->mutations&&isset($cloud->sources['media:501']),'Attachment reappearing before dispatch prevents deletion and retains a visible unresolved operation.');


$cloud=media_reset();$state=typed_state();$ns=Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
$state['_lifecycle']['scopes'][$ns]=array('sources'=>array(),'operations'=>array(),'dispatches'=>array(),'legacy_unknown'=>true);update_option(Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION,$state);
$cloud->sources=array('media:501'=>true);Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();typed_tick(5);
maca_assert(!isset($cloud->sources['media:501'])&&typed_scope()['legacy_unknown']&&!isset(typed_scope()['sources']['media:501']),'Legacy automatic cleanup confirms current absence without pretending historical writer coverage is known or weakening explicit exclusion.');
$cloud->sources['media:501']=true;Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();typed_tick(5);
maca_assert(!isset($cloud->sources['media:501'])&&$cloud->delete_calls>=2,'A later untracked legacy write is found and removed by the next automatic pass.');

$cloud=media_reset();maca_add_public_post_fixture(42);typed_image();$source=Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source(typed_selection('media',501)[0]);unset($GLOBALS['maca_posts'][501]);
$payload=array('ability_name'=>'npcink-cloud/site-knowledge-sync','contract_version'=>'site_knowledge_sync.v1','input'=>array('sync_mode'=>'refresh','media_items'=>array($source),'contract_version'=>'site_knowledge_sync.v1','write_posture'=>'suggestion_only','direct_wordpress_write'=>false),'storage_mode'=>'result_only');
$result=Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation($payload);
maca_assert(is_wp_error($result)&&!$cloud->mutations,'A late producer cannot newly register a payload for an attachment already missing from SQL.');


$cloud=media_reset();maca_add_public_post_fixture(42);$cloud->sources=array('media:501'=>true);
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();typed_image();typed_tick(121);
update_option( 'npcink_cloud_native_article_scope', Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post( 42, get_post( 42 ) );
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer( 'native_article_change.v1' );
maca_assert(isset($cloud->sources['post:42'])&&isset($cloud->sources['media:501']),'Blocked media withdrawal leaves unrelated article delivery operational.');
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();$health=Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert('error'===$health['status']&&'media_withdrawal_blocked'===$health['last_error_code'],'Article success and an empty flush cannot hide blocked media withdrawal.');


$cloud=media_reset();$status_key=Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION;
$article_status=array('last_delivery_ok'=>false,'last_delivery_error'=>'Article delivery failed','last_error_code'=>'article_failure','total_sent'=>12,'last_sent_count'=>3);
update_option($status_key,$article_status);$GLOBALS['wpdb']->fail_read=true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();$GLOBALS['wpdb']->fail_read=false;
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
maca_assert('article_failure'===Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['last_error_code'],'Recovered media scan preserves an unrelated article delivery failure.');
$cloud->sources=array('media:501'=>true);Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();typed_tick(5);$status=get_option($status_key);
maca_assert($article_status===array_intersect_key($status,$article_status),'Successful media withdrawal neither clears article failure nor inflates delivery timestamps or counters.');
$cloud=media_reset();$GLOBALS['wpdb']->fail_read=true;Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();$GLOBALS['wpdb']->fail_read=false;
Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();
maca_assert('error'!==Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot()['status'],'A healthy later media scan clears its own read failure without needing an unrelated buffer flush.');
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment(501);
maca_assert(empty(typed_scope()['operations']),'A third-party one-argument deleted_post notification is harmless and is not absence evidence.');


$cloud=media_reset();$cloud->sources=array('media:501'=>true);Npcink_Cloud_Site_Knowledge_Change_Bridge::reconcile_media_sources();typed_image();typed_tick(121);
update_option(Npcink_Cloud_Site_Knowledge_Change_Bridge::STATUS_OPTION,array('last_delivery_ok'=>false,'last_delivery_error'=>'Article delivery failed','last_error_code'=>'article_failure'));
$health=Npcink_Cloud_Site_Knowledge_Change_Bridge::health_snapshot();
maca_assert('article_failure'===$health['last_error_code']&&'media_withdrawal_blocked'===$health['media_cleanup_error'],'Concurrent article and media failures remain independently observable.');

// Local/HTTP media must deliver actual pixels without asking Cloud to fetch private URLs.
function get_attached_file( $id ) { return $GLOBALS['typed_local_files'][$id] ?? false; }
function wp_upload_dir() { return array( 'basedir' => $GLOBALS['typed_upload_base'] ); }
$upload_base = sys_get_temp_dir() . '/npcink-knowledge-source-' . bin2hex( random_bytes( 6 ) );
mkdir( $upload_base );
$GLOBALS['typed_upload_base'] = $upload_base;
$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAADAAAAAgCAIAAADbtmxLAAAAPklEQVR4nO3OMQHAIADAMEDSJKITMfv39GRHoiDz2Wf8ybod+BIqQkWoCBWhIlSEilARKkJFqAgVoSJUhMoLphgB0BzDDDQAAAAASUVORK5CYII=' );
$local_file = $upload_base . '/source.png'; file_put_contents( $local_file, $png );
$GLOBALS['typed_local_files'][501] = $local_file;
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
$GLOBALS['maca_posts'][501]->post_mime_type = 'image/png';
$GLOBALS['typed_media_urls'][501] = 'https://magick-ai.local/source.png';
$upload_calls = 0; $upload_failure = false;
$base_request = array( $cloud, 'request' );
$GLOBALS['maca_http_response_queue'] = array();
$upload_request = static function ( $url, $args ) use ( &$upload_request, &$upload_calls, $base_request, $cloud, $png, &$upload_failure ) {
 $GLOBALS['maca_http_response_queue'][] = $upload_request;
 if ( false === strpos( $url, '/media/uploads' ) ) { $r = $base_request( $url, $args ); array_pop( $GLOBALS['maca_http_response_queue'] ); return $r; }
 $upload_calls++;
 if ( $upload_failure ) { return new WP_Error( 'upload_unavailable', 'Unavailable' ); }
 maca_assert( false !== strpos( $args['body'], $png ), 'Local source upload transports real attachment bytes.' );
 return $cloud->response( array( 'result' => array( 'artifact_type' => 'media_upload_artifact', 'contract_version' => 'media_upload_result.v1', 'artifact' => array( 'artifact_id' => 'art_' . str_repeat( 'a', 32 ), 'media_kind' => 'image', 'status' => 'available', 'content_type' => 'image/png', 'format' => 'png', 'width' => 48, 'height' => 32, 'filesize_bytes' => strlen( $png ), 'checksum' => 'sha256:' . hash( 'sha256', $png ), 'expires_at' => gmdate( 'c', time() + 1800 ), 'purged_at' => null ) ) ) );
};
$GLOBALS['maca_http_response_queue'][] = $upload_request;
$source = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] );
maca_assert( 0 === $upload_calls, 'Reading metadata never uploads a local attachment.' );
$payload = array( 'ability_name' => 'npcink-cloud/site-knowledge-sync', 'contract_version' => 'site_knowledge_sync.v1', 'input' => array( 'sync_mode' => 'refresh', 'media_items' => array( $source ), 'contract_version' => 'site_knowledge_sync.v1', 'write_posture' => 'suggestion_only', 'direct_wordpress_write' => false ), 'storage_mode' => 'result_only' );
$cloud->lose_next = true;
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'local-source-test' );
maca_assert( 1 === $upload_calls && is_wp_error( $result ) && isset( $cloud->mutations[0]['input']['media_items'][0]['source_artifact_id'] ), 'Local .local source uploads pixels before sync, with immutable artifact reference even when acceptance response is lost.' );
$GLOBALS['maca_transients'] = array();
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'local-source-test' );
maca_assert( ! is_wp_error( $result ) && 1 === $upload_calls && 1 === count( $cloud->mutations ) && 1 === $cloud->replays, 'A retry reuses the durable artifact payload/key after transient cache loss instead of creating a second writer.' );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'local-source-test' );
maca_assert( ! is_wp_error( $result ) && 1 === $upload_calls && 1 === count( $cloud->mutations ), 'Accepted delivery remains deduplicated without re-uploading an expired artifact.' );
$payload['input']['media_items'][0]['title'] = 'Changed';
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'local-source-test' );
maca_assert( is_wp_error( $result ) && 'cloud_site_knowledge_payload_changed' === $result->get_error_code(), 'Changed source cannot reuse an immutable key.' );
$payload['input']['media_items'][0] = Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'new-source-test' );
maca_assert( ! is_wp_error( $result ) && 2 === $upload_calls, 'A distinct source delivery uploads again after cache loss.' );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'cached-source-test' );
maca_assert( ! is_wp_error( $result ) && 2 === $upload_calls, 'Distinct deliveries of identical pixels reuse only the fresh site-scoped upload.' );
foreach ( $GLOBALS['maca_transients'] as $cache_key => $cache_value ) {
 if ( 0 === strpos( $cache_key, 'npcink_sk_source_' ) ) { $GLOBALS['maca_transients'][$cache_key]['expires'] = time() + 30; }
}
$upload_failure = true;
$mutations_before = count( $cloud->mutations );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'expired-source-test' );
maca_assert( is_wp_error( $result ) && 3 === $upload_calls && count( $cloud->mutations ) === $mutations_before, 'An expiring artifact is not reused, and upload failure prevents the sync request.' );
$upload_failure = false;
$GLOBALS['typed_local_files'][501] = __FILE__;
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'outside-source-test' );
maca_assert( is_wp_error( $result ) && 'cloud_site_knowledge_media_source_file_unavailable' === $result->get_error_code() && count( $cloud->mutations ) === $mutations_before, 'An attachment outside uploads fails closed before upload or sync.' );
$GLOBALS['typed_local_files'][501] = $local_file;
file_put_contents( $local_file, 'not an image' );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'invalid-source-test' );
maca_assert( is_wp_error( $result ) && 'cloud_site_knowledge_media_source_image_invalid' === $result->get_error_code() && count( $cloud->mutations ) === $mutations_before, 'Invalid image bytes never fall back to metadata-only indexing.' );
file_put_contents( $local_file, $png );
$cloud->lose_next = true;
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'uncertain-source-test' );
$uncertain = typed_scope()['dispatches']['uncertain-source-test'];
$uploads_before_replay = $upload_calls;
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload, 'uncertain-source-test' );
maca_assert( ! is_wp_error( $result ) && $uploads_before_replay === $upload_calls, 'An uncertain media retry uses its existing artifact without a new upload.' );
$stored = typed_scope()['dispatches']['uncertain-source-test'];
maca_assert( $stored['source_fingerprint'] === $uncertain['source_fingerprint'], 'Durable replay preserves the original semantic fingerprint.' );
unlink( $local_file ); rmdir( $upload_base );

require_once __DIR__ . '/behavior-site-knowledge-receipt-recovery.php';

// Guest metadata can differ from the values available to the local administrator.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
$GLOBALS['maca_posts'][501]->post_excerpt = '';
$GLOBALS['guest_filter'] = static function ( $row ) {
	$row['caption']['rendered'] = 'AUTO_EXCERPT_LEAK';
	$row['description']['rendered'] = 'Guest description<div hidden>MEMBER_ONLY</div>';
	$row['alt_text'] = 'Guest alternative';
	return $row;
};
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 501 );
maca_run_site_knowledge_flush();
$guest_image = $cloud->mutations[0]['input']['media_items'][0];
maca_assert( '' === $guest_image['caption'] && 'Guest description' === $guest_image['description'] && 'Guest alternative' === $guest_image['alt'], 'Guest view: omit auto-caption and use only rendered attachment metadata.' );
unset( $GLOBALS['guest_filter'], $GLOBALS['wpdb'] );
