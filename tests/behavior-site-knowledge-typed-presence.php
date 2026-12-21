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
if ( ! function_exists( 'get_comments' ) ) {
	function get_comments( $args ) { return $GLOBALS['typed_public_comments'][ $args['post_id'] ] ?? array(); }
}
if ( ! function_exists( 'get_comment_link' ) ) {
	function get_comment_link( $comment ) { return 'https://example.test/comment/' . $comment->comment_ID; }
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
	public string $restore_result_fault = '';
	public array $keys = array();
	public array $sources = array();
	public array $comment_parents = array();
	public array $mutations = array();
	public array $headers = array();
	public bool $hold_producers = false;
	public bool $lose_next = false;
	public bool $malformed_presence = false;
	public bool $restore_empty = false;
	public bool $comments_enabled = false;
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
				$associated = 'media' === $item['source_type'] ? 0 : count( array_filter( $this->comment_parents, static function ( $parent ) use ( $item ) { return $parent === $item['source_id']; } ) );
				$rows[] = array_merge( $item, array( 'document_present' => $present, 'stored_chunk_count' => $present ? 1 : 0, 'public_document_present' => $present, 'public_chunk_count' => $present ? 1 : 0, 'associated_comment_document_count' => $associated, 'associated_comment_stored_chunk_count' => $associated ) );
			}
			$result = array( 'contract_version' => 'site_knowledge_status.v1', 'coverage' => array( 'comments_enabled' => $this->comments_enabled ), 'source_presence' => array( 'status' => 'complete', 'storage_scope' => 'relational_index', 'observed_at' => gmdate( 'c' ), 'requested_count' => count( $rows ), 'items' => $this->malformed_presence ? array() : $rows ) );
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
		if ( ! $delete && $this->restore_result_fault ) { $sync[ $this->restore_result_fault ] = 1; }
		$this->results[ $id ] = array( 'run_id' => $id, 'status' => $status, 'result' => array( 'run_id' => $id, 'contract_version' => 'site_knowledge_sync.v1', 'status' => 'completed', 'sync' => $sync ) );
		if ( $delete ) {
			$this->delete_calls++;
			foreach ( $input['source_items'] as $item ) { unset( $this->sources[ $item['source_type'] . ':' . $item['source_id'] ] ); if ( 'media' !== $item['source_type'] ) { $this->comment_parents = array_filter( $this->comment_parents, static function ( $parent ) use ( $item ) { return $parent !== $item['source_id']; } ); } }
		} elseif ( 'succeeded' === $status && ! $this->restore_empty ) {
			foreach ( $input['documents'] ?? array() as $doc ) { $this->sources[ $doc['post_type'] . ':' . $doc['post_id'] ] = true; }
			foreach ( $input['media_items'] ?? array() as $media ) { $this->sources[ 'media:' . $media['attachment_id'] ] = true; }
			foreach ( $input['comments'] ?? array() as $comment ) { $this->comment_parents[ $comment['comment_id'] ] = $comment['post_id']; }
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
	$GLOBALS['typed_public_comments'] = array();
	$cloud = new TypedCloudFixture(); $cloud->queue(); return $cloud;
}
function typed_state(): array { return get_option( Npcink_Cloud_Site_Knowledge_Change_Bridge::MAINTENANCE_OPTION, array() ); }
function typed_scope(): array { return typed_state()['_lifecycle']['scopes'][ Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() ] ?? array(); }
function typed_selection( string $type = 'post', int $id = 42 ): array { return array( array( 'source_type' => $type, 'source_id' => $id ) ); }
function typed_tick( int $count = 1 ): void { for ( $i = 0; $i < $count; $i++ ) { Npcink_Cloud_Site_Knowledge_Change_Bridge::process_source_operations(); } }
function typed_image( int $id = 501, int $parent = 42 ): void {
	maca_add_public_post_fixture( $id, 'attachment' );
	$post = $GLOBALS['maca_posts'][ $id ]; $post->post_status = 'inherit'; $post->post_parent = $parent; $post->post_mime_type = 'image/jpeg';
	$GLOBALS['typed_media_urls'][ $id ] = 'https://example.test/image-' . $id . '.jpg';
	$GLOBALS['typed_media_alt'][ $id ] = 'A public landscape';
}

// K03-02: aggregate quota usage is independent of the exact selected source's fresh presence.
foreach ( array( 'usage_down_target_present', 'usage_flat_target_absent' ) as $case ) {
	$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
	$cloud->sources = array( 'post:42' => true, 'page:43' => true );
	$usage = 10; $observations = array();
	$cloud->status_result_filter = static function ( array $result ) use ( &$usage, &$observations ): array {
		$result['coverage']['quota'] = array( 'indexed_documents' => $usage, 'indexed_chunks' => 2 * $usage, 'max_indexed_documents_per_site' => 100 );
		$observations[] = array( 'usage' => $result['coverage']['quota']['indexed_documents'], 'presence' => $result['source_presence'] );
		return $result;
	};
	$before = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_source_presence( typed_selection() );
	maca_assert( ! is_wp_error( $before ) && true === $before['items']['post:42']['document_present'] && 10 === end( $observations )['usage'], 'K03-02 baseline: selected target is present with aggregate indexed usage 10.' );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick();
	if ( 'usage_down_target_present' === $case ) { $usage = 5; $cloud->sources['post:42'] = true; }
	typed_tick( 4 );
	$operation = end( typed_scope()['operations'] ); $run = end( $cloud->runs ); $observed = end( $observations );
	maca_assert( 1 === $cloud->delete_calls && 'succeeded' === $run['status'] && 'knowledge' === $run['execution_kind'] && 'site_knowledge' === $run['provider_id'] && 'site-knowledge-managed' === $run['model_id'] && 'cloud-runtime' === $run['instance_id'] && isset( $cloud->sources['page:43'] ), 'K03-02 both directions retain one successful known executor and an untouched neighbor.' );
	if ( 'usage_down_target_present' === $case ) {
		maca_assert( 5 === $observed['usage'] && true === $observed['presence']['items'][0]['document_present'] && 'complete' === $observed['presence']['status'] && 'relational_index' === $observed['presence']['storage_scope'], 'K03-02 falling usage fixture still reports complete fresh target presence.' );
		maca_assert( 'pending_delete' === typed_scope()['sources']['post:42']['state'] && 'pending' === $operation['status'] && 'cloud_site_knowledge_source_still_present' === $operation['reason'], 'K03-02 usage decrease cannot complete exclusion while fresh target presence remains.' );
	} else {
		maca_assert( 10 === $observed['usage'] && false === $observed['presence']['items'][0]['document_present'] && 0 === $observed['presence']['items'][0]['stored_chunk_count'] && 'complete' === $observed['presence']['status'], 'K03-02 unchanged usage fixture reports complete fresh target absence.' );
		maca_assert( 'excluded' === typed_scope()['sources']['post:42']['state'] && 'completed' === $operation['status'], 'K03-02 unchanged usage cannot block exclusion after a successful known executor and fresh target absence.' );
	}
}

// Cloud821 and the real restore-comments-contract receipt place this bool in data.result.coverage.
foreach ( array( false, true ) as $comments_enabled ) {
	$cloud = typed_reset(); $cloud->comments_enabled = $comments_enabled;
	$cloud->status_result_filter = static function ( array $result ) use ( $comments_enabled ): array {
		$result['comments_enabled'] = ! $comments_enabled; // A misplaced legacy field must not override coverage.
		return $result;
	};
	$presence = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_source_presence( typed_selection() );
	maca_assert( ! is_wp_error( $presence ) && $comments_enabled === $presence['comments_enabled'], 'Coverage contract: fresh presence reads the exact bool from data.result.coverage, ignoring a conflicting top-level field.' );
}
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image(); $cloud->comments_enabled = true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection( 'media', 501 ) ); typed_tick( 5 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection( 'media', 501 ) ); typed_tick( 7 );
$input = end( $cloud->mutations )['input'];
maca_assert( ! isset( typed_scope()['sources']['media:501'] ) && isset( $cloud->sources['media:501'] ) && 501 === $input['media_items'][0]['attachment_id'] && empty( $input['documents'] ) && empty( $input['comments'] ), 'Coverage contract: comments-enabled Cloud envelope allows explicit media restore to finish using media_items only.' );

foreach ( array( 'missing_coverage', 'missing_flag', 'root_only', 'scalar_coverage', 'null', 'zero', 'one', 'string_true', 'string_false', 'array' ) as $fault ) {
	$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 5 );
	$cloud->status_result_filter = static function ( array $result ) use ( $fault ): array {
		if ( 'missing_coverage' === $fault || 'root_only' === $fault ) { unset( $result['coverage'] ); }
		elseif ( 'missing_flag' === $fault ) { $result['coverage'] = array(); }
		elseif ( 'scalar_coverage' === $fault ) { $result['coverage'] = 'invalid'; }
		else { $values = array( 'null' => null, 'zero' => 0, 'one' => 1, 'string_true' => 'true', 'string_false' => 'false', 'array' => array() ); $result['coverage']['comments_enabled'] = $values[ $fault ]; }
		if ( 'root_only' === $fault ) { $result['comments_enabled'] = true; }
		return $result;
	};
	$mutations = count( $cloud->mutations );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection() ); typed_tick( 3 );
	$operation = end( typed_scope()['operations'] );
	maca_assert( 'restore_pending' === typed_scope()['sources']['post:42']['state'] && 'cloud_site_knowledge_comments_configuration_unknown' === $operation['reason'] && count( $cloud->mutations ) === $mutations, 'Coverage contract: ' . $fault . ' remains unknown and blocks restore without defaulting false or dispatching.' );
}

$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
foreach ( array( array(), 'all', array( array( 'source_type' => 'text', 'source_id' => 42 ) ), array( array( 'source_type' => 'post', 'source_id' => '42' ) ), array( array( 'source_type' => 'post', 'source_id' => true ) ), array( array( 'source_type' => 'post', 'source_id' => -42 ) ), array( array( 'source_type' => 'post', 'source_id' => 42, 'site_id' => 'other' ) ), array_fill( 0, 101, typed_selection()[0] ) ) as $invalid ) {
	$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', $invalid );
	maca_assert( is_wp_error( $result ) && 0 === count( $cloud->mutations ), 'K01-02 strict selectors fail before dispatch, including pre-dedup overflow.' );
}
$cloud->sources = array( 'post:42' => true, 'media:42' => true, 'page:43' => true );
$request = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() );
maca_assert( ! is_wp_error( $request ) && 'pending_delete' === typed_scope()['sources']['post:42']['state'] && ! $cloud->mutations, 'K02-01 pending is CAS-durable before any HTTP.' );
typed_tick( 4 );
maca_assert( 'excluded' === typed_scope()['sources']['post:42']['state'] && ! isset( $cloud->sources['post:42'] ) && isset( $cloud->sources['media:42'], $cloud->sources['page:43'] ), 'ST-01 typed fresh absence plus successful known run transitions to excluded; mock sentinels survive.' );
$delete_input = $cloud->mutations[0]['input'];
maca_assert( array( 'source_items', 'contract_version', 'write_posture', 'direct_wordpress_write', 'sync_mode' ) === array_values( array_intersect( array( 'source_items', 'contract_version', 'write_posture', 'direct_wordpress_write', 'sync_mode' ), array_keys( $delete_input ) ) ) && ! isset( $delete_input['post_ids'], $delete_input['documents'] ), 'K01-04 typed deletion sends no broad legacy selectors.' );
$overlap = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() );
maca_assert( is_wp_error( $overlap ), 'K02-06 overlap cannot create another approval or widen scope.' );
$restore = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection() );
maca_assert( ! is_wp_error( $restore ) && 'restore_pending' === typed_scope()['sources']['post:42']['state'], 'ST-03 explicit restore retains suppression until fresh public chunks.' );
typed_tick( 7 );
maca_assert( ! isset( typed_scope()['sources']['post:42'] ) && isset( $cloud->sources['post:42'] ), 'ST-03 restore completes only after successful refresh and fresh public document/chunks.' );

$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
$cloud->hold_producers = true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
$old_id = array_key_first( $cloud->runs );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() );
typed_tick( 3 );
maca_assert( 1 === $cloud->delete_calls && 'pending_delete' === typed_scope()['sources']['post:42']['state'], 'K02-02 old running writer stays pending after D0.' );
$cloud->sources['post:42'] = true;
$cloud->runs[ $old_id ]['status'] = 'succeeded'; $cloud->runs[ $old_id ]['finished_at'] = gmdate( 'c' );
typed_tick( 1 );
$cloud->lose_next = true; typed_tick( 1 ); typed_tick( 7 );
maca_assert( 2 === $cloud->delete_calls && $cloud->replays >= 1 && 'excluded' === typed_scope()['sources']['post:42']['state'] && ! isset( $cloud->sources['post:42'] ), 'K02-03/04 old writer reinserts, one distinct C1 really deletes; lost C1 response replays same run without C2.' );
$delete_keys = array();
foreach ( typed_scope()['dispatches'] as $key => $entry ) { if ( 'exclude' === $entry['purpose'] ) { $delete_keys[] = $key; } }
maca_assert( count( $delete_keys ) === 2 && $delete_keys[0] !== $delete_keys[1], 'K02-03 D0 and C1 use stable distinct keys over the same approved selection.' );

foreach ( array( 'runtime.operator_stale_running_failed', 'runtime.repair.auto_fail_stale_running', 'runtime.cancelled', 'unknown.failure', 'site_knowledge.looks_plausible_but_unknown' ) as $error ) {
	$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); $cloud->hold_producers = true;
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
	$old_id = array_key_first( $cloud->runs ); $cloud->runs[ $old_id ]['status'] = 'failed'; $cloud->runs[ $old_id ]['error_code'] = $error; $cloud->runs[ $old_id ]['finished_at'] = gmdate( 'c' );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 5 );
	maca_assert( 'pending_delete' === typed_scope()['sources']['post:42']['state'] && 1 === $cloud->delete_calls, 'K02-05 ' . $error . ' is not a product writer fence, despite generic executor fields.' );
}
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); $cloud->hold_producers = true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
$old_id = array_key_first( $cloud->runs ); $cloud->runs[ $old_id ]['status'] = 'failed'; $cloud->runs[ $old_id ]['error_code'] = 'site_knowledge.zilliz_upsert_failed'; $cloud->runs[ $old_id ]['finished_at'] = gmdate( 'c' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 8 );
maca_assert( 'excluded' === typed_scope()['sources']['post:42']['state'] && 2 === $cloud->delete_calls, 'K02-05 whitelisted normal executor failure can leave partial writes; still requires C1.' );

foreach ( array( 'malformed', 'restore_empty', 'legacy' ) as $condition ) {
	$cloud = typed_reset( 'legacy' !== $condition ); maca_add_public_post_fixture( 42 );
	$cloud->malformed_presence = 'malformed' === $condition;
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 5 );
	if ( 'restore_empty' === $condition ) {
		$cloud->restore_empty = true;
		Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection() ); typed_tick( 7 );
	}
	maca_assert( 'excluded' !== typed_scope()['sources']['post:42']['state'] && isset( typed_scope()['sources']['post:42'] ), 'K03-03/ST-04 ' . $condition . ' does not clear suppression from cache, terminal status or an empty buffer.' );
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
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
$full = maca_legacy_full_cursor();
maca_assert( 2 === $full['planned_items'] && 2 === count( $full['typed_batches'] ) && 'media' === $full['typed_batches'][1][0]['source_type'] && array( 42 ) === $full['post_ids'], 'K01-07 full typed cursor retains images after the first clear without putting them in post_ids.' );

// Serialized CAS stale-owner path; the test branch models conditional SQL, not real MySQL.
$cas = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'compare_and_swap_delivery_state' ); $cas->setAccessible( true );
$old = typed_state(); $new = $old; $new['_lifecycle']['test_version'] = 1;
maca_assert( $cas->invoke( null, $old, $new ) && ! $cas->invoke( null, $old, $old ), 'K02-01 exact serialized compare rejects a stale option writer.' );
$before_cleanup = typed_state(); Npcink_Cloud_Addon_Cleanup::delete_all( Npcink_Cloud_Addon_Settings::get_settings() );
maca_assert( $before_cleanup === typed_state(), 'K02-06 disconnect cleanup retains old namespace records and unresolved writer identities.' );
unset( $GLOBALS['wpdb'] );


// Restoration cannot be inferred from pre-existing rows plus a successful but partial run.
foreach ( array( 'failed_documents', 'skipped_documents', 'skipped_due_to_quota' ) as $fault ) {
	$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 4 );
	$cloud->sources['post:42'] = true;
	$cloud->restore_result_fault = $fault;
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection() ); typed_tick( 7 );
	maca_assert( 'restore_pending' === typed_scope()['sources']['post:42']['state'], 'ST-04 ' . $fault . ' keeps suppression even with fresh public rows and succeeded run.' );
}

// Every executor identity field matters, independently of a terminal label.
foreach ( array( 'run_id', 'site_id', 'ability_name', 'contract_version', 'idempotency_key', 'execution_kind', 'provider_id', 'model_id', 'instance_id', 'finished_at' ) as $field ) {
	$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
	$entry = reset( typed_scope()['dispatches'] );
	$cloud->runs[ $entry['run_id'] ][ $field ] = 'wrong';
	maca_assert( is_wp_error( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::read_writer_witness( $entry ) ), 'K02-05 mismatched writer ' . $field . ' cannot certify quiescence.' );
}

// Claim->intent->send interleave: pending wins before the HTTP linearization point.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
$GLOBALS['wpdb']->after_update = static function () { Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); };
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
maca_assert( is_wp_error( $result ) && ! $cloud->mutations && 'pending_delete' === typed_scope()['sources']['post:42']['state'] && empty( typed_state()['_lifecycle']['owner'] ), 'K02-01 concurrent intent after claim suppresses HTTP and releases only a proven unsent owner.' );
typed_tick( 5 );
maca_assert( 'excluded' === typed_scope()['sources']['post:42']['state'], 'ST-02 positively unsent producer is not replayed as a new writer.' );

// Toolbox/public facade and alternate document spellings share the final suppression guard.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', array_merge( typed_selection(), typed_selection( 'media', 501 ) ) );
$payload_builder = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'operation_payload' ); $payload_builder->setAccessible( true );
$payload = $payload_builder->invoke( null, array( 'sync_mode' => 'refresh', 'post_ids' => array( '42', '501' ), 'documents' => array( array( 'post_id' => 501, 'source_type' => 'media', 'title' => 'Excluded image' ), array( 'post_id' => 42, 'comment_id' => 3, 'comment_status' => 'approved', 'content_excerpt' => 'Excluded parent comment' ), array( 'post_id' => 42, 'post_type' => 'post', 'content_excerpt' => 'Excluded post' ) ) ) );
Npcink_Cloud_Site_Knowledge_Runtime_Bridge::handle_toolbox_request( null, $payload, 'npcink-cloud/site-knowledge-sync', 'site_knowledge_sync.v1' );
$guarded = $cloud->mutations[0]['input'];
maca_assert( empty( $guarded['documents'] ) && empty( $guarded['post_ids'] ), 'K02-01 public Toolbox facade suppresses misplaced image/comment documents and numeric-string selectors before dispatch.' );

// Credential namespace switch neither transfers suppression nor erases old writer records.
$old_scope = Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
$old_records = typed_scope();
$settings = Npcink_Cloud_Addon_Settings::get_settings();
$settings['site_id'] = 'site_other'; Npcink_Cloud_Addon_Settings::write_settings( $settings );
maca_assert( $old_scope !== Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope() && ! Npcink_Cloud_Site_Knowledge_Change_Bridge::source_lifecycle_summary()['items'] && $old_records === typed_state()['_lifecycle']['scopes'][ $old_scope ], 'K02-06 switched site gets no old tombstone and retains the entire old credential namespace.' );

// Many known old runs are checked in bounded groups before one compensation.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); $cloud->hold_producers = true;
for ( $i = 0; $i < 9; $i++ ) { $GLOBALS['maca_posts'][42]->post_content = 'Old writer ' . $i; Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 ); }
foreach ( $cloud->runs as &$run ) { $run['status'] = 'succeeded'; $run['finished_at'] = gmdate( 'c' ); } unset( $run );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() );
typed_tick( 2 );
$op = reset( typed_scope()['operations'] );
maca_assert( 4 === count( $op['old_terminal'] ) && 1 === $cloud->delete_calls, 'K02-05 first observation persists at most four old terminal witnesses without premature C1.' );
typed_tick( 8 );
maca_assert( 2 === $cloud->delete_calls && 'excluded' === typed_scope()['sources']['post:42']['state'], 'K02-05 all nine old writers finish before one distinct compensation.' );

// Poll budget is a stopping bound, never authority to discard an unknown writer.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); $cloud->hold_producers = true;
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
$old_entry = reset( typed_scope()['dispatches'] );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 125 );
$op = reset( typed_scope()['operations'] );
maca_assert( 'blocked' === $op['status'] && $old_entry === typed_scope()['dispatches'][ $old_entry['key'] ] && 'pending_delete' === typed_scope()['sources']['post:42']['state'] && 1 === $cloud->delete_calls, 'K02-02 exhaustion preserves run ID, exact payload/key and suppression without C2.' );

// Actual full cursor execution clears once, then sends image-only incremental batches.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
for ( $i = 0; $i < 6; $i++ ) { maca_run_site_knowledge_flush(); }
$inputs = array_column( $cloud->mutations, 'input' );
maca_assert( count( $inputs ) === 2 && 'rebuild' === $inputs[0]['sync_mode'] && 'refresh' === $inputs[1]['sync_mode'] && isset( $inputs[1]['media_items'] ) && ! isset( $inputs[1]['post_ids'], $inputs[1]['documents'] ) && array() === maca_legacy_full_cursor(), 'K01-07 actual full cursor finishes text clear then pure-image refresh on stable guarded transport.' );

// Pressure retirement: >500 actual distinct producer dispatches, preserving unresolved early writer.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
$cloud->hold_producers = true; Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
$unknown = reset( typed_scope()['dispatches'] ); $cloud->hold_producers = false;
$first_retired = null; $max_bytes = 0;
for ( $i = 0; $i < 520; $i++ ) {
	$GLOBALS['maca_posts'][42]->post_content = 'Continuous delivery ' . $i;
	$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
	maca_assert( ! is_wp_error( $result ), 'Lifetime: actual producer dispatch succeeds at sequence ' . $i );
	if ( 0 === $i ) { $entries = typed_scope()['dispatches']; $first_retired = end( $entries ); $first_retired_payload = end( $cloud->mutations ); maca_assert( ! isset( $first_retired['payload'] ) && isset( $first_retired['run_id'], $first_retired['fingerprint'] ), 'Lifetime: accepted writers retain identity and fingerprint without duplicating long bodies.' ); }
	$max_bytes = max( $max_bytes, strlen( serialize( typed_state() ) ) );
}
maca_assert( count( $cloud->mutations ) === 521 && count( typed_scope()['dispatches'] ) < 400 && $unknown === typed_scope()['dispatches'][ $unknown['key'] ] && ! isset( typed_scope()['dispatches'][ $first_retired['key'] ] ) && $max_bytes <= 4194304, 'Lifetime: >500 real fixture producers retire only terminal records, retain unknown exact bytes and stay under total envelope budget.' );
fwrite( STDOUT, '[metric] producer_lifetime=' . json_encode( array( 'actual_mutations' => count( $cloud->mutations ), 'retained_dispatches' => count( typed_scope()['dispatches'] ), 'max_serialized_bytes' => $max_bytes, 'final_serialized_bytes' => strlen( serialize( typed_state() ) ) ) ) . PHP_EOL );
$before_replay = count( $cloud->mutations );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $first_retired_payload );
maca_assert( ! is_wp_error( $result ) && $cloud->replays === 1 && count( $cloud->mutations ) === $before_replay && end( typed_scope()['dispatches'] )['key'] === $first_retired['key'], 'Lifetime: retired identical producer reuses exact deterministic key, Cloud replay causes no new execution.' );

// >100 actual completed delete/restore cycles: no permanent operation cap, no old-run reuse after restore.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
for ( $i = 0; $i < 105; $i++ ) {
	$delete = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 5 );
	$restore = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection() ); typed_tick( 6 );
	maca_assert( ! is_wp_error( $delete ) && ! is_wp_error( $restore ) && ! isset( typed_scope()['sources']['post:42'] ), 'Lifetime: completed exclude/restore cycle succeeds at sequence ' . $i );
}
maca_assert( count( typed_scope()['operations'] ) === 1 && count( typed_scope()['dispatches'] ) <= 1 && 105 === $cloud->delete_calls, 'Lifetime: >100 operations retire completed intent/payload history while tombstones govern the next approval.' );
fwrite( STDOUT, '[metric] operation_lifetime=' . json_encode( array( 'cycles' => 105, 'actual_mutations' => count( $cloud->mutations ), 'retained_operations' => count( typed_scope()['operations'] ), 'retained_dispatches' => count( typed_scope()['dispatches'] ), 'serialized_bytes' => strlen( serialize( typed_state() ) ) ) ) . PHP_EOL );
$before_producer = count( $cloud->mutations ); Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
$key_after_restore = end( typed_scope()['dispatches'] )['key'];
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 7 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection() ); typed_tick( 7 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
maca_assert( $key_after_restore !== end( typed_scope()['dispatches'] )['key'] && count( $cloud->mutations ) > $before_producer + 3, 'Lifetime: completed restore explicitly advances producer generation, preventing reuse of a pre-delete success.' );
unset( $GLOBALS['wpdb'] );


$cloud = typed_reset(); maca_add_public_post_fixture( 42, 'page' ); $cloud->comments_enabled = true;
$GLOBALS['typed_public_comments'][42] = array( (object) array( 'comment_ID' => 9, 'comment_post_ID' => 42, 'comment_approved' => '1', 'comment_content' => 'Approved public comment', 'comment_date_gmt' => '2026-10-25 00:00:00', 'comment_author_email' => 'private@example.test' ) );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection( 'page' ) ); typed_tick( 5 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection( 'page' ) ); typed_tick( 7 );
$input = end( $cloud->mutations )['input'];
maca_assert( ! isset( typed_scope()['sources']['page:42'] ) && 'page' === $input['documents'][0]['post_type'] && 42 === $input['comments'][0]['post_id'] && ! isset( $input['comments'][0]['comment_author_email'] ) && 42 === $cloud->comment_parents[9], 'K01-08 restore retains real page type and approved comment association without private author fields.' );
$completed = end( typed_scope()['operations'] ); $completed_entry = end( typed_scope()['dispatches'] );
maca_assert( ! isset( $completed['restore_payloads'], $completed_entry['payload'] ) && isset( $completed_entry['fingerprint'], $completed_entry['key'], $completed_entry['run_id'] ), 'Lifetime: completed restore immediately drops body snapshots and preserves minimal replay evidence.' );

// Full and operation references protect terminal writers from pressure collection too.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
for ( $i = 0; $i < 399; $i++ ) { $GLOBALS['maca_posts'][42]->post_content = 'Protected writer ' . $i; Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 ); }
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() );
$protected = typed_scope()['dispatches'];
typed_tick( 1 );
maca_assert( count( typed_scope()['dispatches'] ) === 400 && array_intersect_key( typed_scope()['dispatches'], $protected ) === $protected, 'Lifetime: active operation protects all 399 old terminal producer envelopes from pressure retirement.' );

// Byte pressure uses real retained payloads. Unresolved attempts never age out to fit a new write.
$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); $cloud->hold_producers = true;
$large = str_repeat( 'x', 700000 ); $accepted = 0; $blocked = false;
for ( $i = 0; $i < 8; $i++ ) {
	$payload = $payload_builder->invoke( null, array( 'sync_mode' => 'refresh', 'documents' => array( array( 'post_id' => 42, 'post_type' => 'post', 'post_status' => 'publish', 'content_excerpt' => $large . $i ) ) ) );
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
	'Choose knowledge sources' => '选择知识库内容',
	'Exclude selected sources from Cloud and automatic delivery, or explicitly restore excluded sources. WordPress content and files stay unchanged.' => '从 Cloud 移除所选内容并停止自动投递，或明确恢复已排除内容。WordPress 内容和文件不会改变。',
	'Select up to 100 sources' => '最多选择 100 项内容',
	'Action' => '操作',
	'Exclude selected sources' => '排除所选内容',
	'Restore selected sources' => '恢复所选内容',
	'Type EXCLUDE or RESTORE to confirm the selected action' => '输入 EXCLUDE 或 RESTORE 确认所选操作',
	'Confirm selected sources' => '确认所选内容',
	'Waiting for complete Cloud evidence. Automatic delivery remains suppressed for these sources.' => '正在等待完整的 Cloud 核对结果。这些内容仍暂停自动投递。',
	'Confirm the selected sources and current site before continuing.' => '请确认所选内容和当前站点后继续。',
	'Select between 1 and 100 public sources.' => '请选择 1 至 100 项公开内容。',
	'Request saved. Sources stay excluded from automatic delivery while Cloud evidence is checked.' => '请求已保存。核对 Cloud 结果期间，这些内容仍暂停自动投递。',
	'Site Knowledge needs verification before this request can continue.' => '站点知识库需要核对后才能继续此请求。',
	'Checking removal' => '正在核对移除结果',
	'Excluded' => '已排除',
	'Checking restore' => '正在核对恢复结果',
	'Automatic delivery' => '自动投递',
 ) as $source => $translated ) {
	maca_assert( $translated === Npcink_Cloud_Addon_Localization::filter_gettext( $source, $source, 'npcink-cloud-addon' ) && 'Existing translation' === Npcink_Cloud_Addon_Localization::filter_gettext( 'Existing translation', $source, 'npcink-cloud-addon' ) && $source === Npcink_Cloud_Addon_Localization::filter_gettext( $source, $source, 'other-domain' ), 'Fixed copy: batch fallback preserves existing translations and other domains: ' . $source );
}


$cloud = typed_reset(); maca_add_public_post_fixture( 42 ); typed_image();
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_attachment_change( 501 );
$GLOBALS['maca_posts'][501]->post_status = 'trash';
maca_run_site_knowledge_flush();
$input = end( $cloud->mutations )['input'];
maca_assert( empty( $input['media_items'] ) && ! in_array( 501, $input['post_ids'] ?? array(), true ), 'K01-05 image losing public eligibility before dispatch never falls back to legacy numeric post_ids.' );
unset( $GLOBALS['wpdb'] );


$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
maca_assert( is_wp_error( $result ) && array() === maca_legacy_full_cursor() && ! $cloud->mutations, 'REG-01 pending intent prevents a new full snapshot/clear in the same serialized CAS.' );
typed_tick( 5 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
// A fully excluded corpus may have no rebuild candidates; add a second public source.
maca_add_public_post_fixture( 43 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection() );
maca_assert( is_wp_error( $result ) && 'excluded' === typed_scope()['sources']['post:42']['state'], 'REG-01 unresolved full delivery prevents restore from racing a later site clear.' );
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
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection( 'media', 501 ) );
	if ( 'pending_delete' !== $state ) { typed_tick( 4 ); }
	if ( 'restore_pending' === $state ) { Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection( 'media', 501 ) ); }
	maca_assert( $state === typed_scope()['sources']['media:501']['state'], 'G1 public intent establishes media ' . $state . ' without fabricating lifecycle state.' );
	$snapshot = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'full_typed_batches' ); $snapshot->setAccessible( true );
	$selected = array_merge( ...$snapshot->invoke( null, array( 42, 43 ) ) );
	maca_assert( ! in_array( typed_selection( 'media', 501 )[0], $selected, true ) && in_array( typed_selection( 'media', 502 )[0], $selected, true ), 'G1 full snapshot omits ' . $state . ' media and retains the unselected media neighbor.' );
	$before = count( $cloud->mutations );
	$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_manual_index_operation( 'rebuild' );
	if ( 'excluded' === $state ) {
		maca_assert( ! is_wp_error( $result ), 'G1 an excluded media tombstone permits a real full cursor.' );
		for ( $i = 0; $i < 8; $i++ ) { maca_run_site_knowledge_flush(); }
		$inputs = array_column( array_slice( $cloud->mutations, $before ), 'input' );
		maca_assert( 2 === count( $inputs ) && 'rebuild' === $inputs[0]['sync_mode'] && 'refresh' === $inputs[1]['sync_mode'] && array( 502 ) === array_column( $inputs[1]['media_items'], 'attachment_id' ) && array() === maca_legacy_full_cursor(), 'G1 completed full cursor clears text once then sends only unselected media; excluded media never enters either payload.' );
		maca_assert( ! isset( $cloud->sources['media:501'] ) && isset( $cloud->sources['media:502'], $cloud->sources['post:42'], $cloud->sources['page:43'] ) && 'excluded' === typed_scope()['sources']['media:501']['state'], 'G1 full completion does not reintroduce excluded media, erase the tombstone or lose unselected sources in the recording Cloud double.' );
	} else {
		maca_assert( is_wp_error( $result ) && array() === maca_legacy_full_cursor() && $before === count( $cloud->mutations ), 'G1 ' . $state . ' blocks full clear before HTTP; completing a competing full is not a new requirement.' );
	}
	$builder = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Change_Bridge::class, 'operation_payload' ); $builder->setAccessible( true );
	$payload = $builder->invoke( null, array( 'sync_mode' => 'refresh', 'media_items' => array( Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 501 )[0] ), Npcink_Cloud_Site_Knowledge_Change_Bridge::public_source( typed_selection( 'media', 502 )[0] ) ) ) );
	$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $payload );
	maca_assert( ! is_wp_error( $result ) && array( 502 ) === array_column( end( $cloud->mutations )['input']['media_items'], 'attachment_id' ) && $state === typed_scope()['sources']['media:501']['state'], 'G1 final guarded producer omits ' . $state . ' media even when the caller supplies a stale mixed payload.' );
}

// G2: errors after a possible send are not evidence of not_sent or a new replay identity.
foreach ( array( 'http4xx', 'timeout', 'parse' ) as $fault ) {
	foreach ( array( false, true ) as $known_run ) {
		$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
		$cloud->hold_producers = true; $cloud->lose_next = ! $known_run;
		Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
		$entry = reset( typed_scope()['dispatches'] ); $run_id = $cloud->keys[ $entry['key'] ];
		maca_assert( ( $known_run ? 'accepted' : 'uncertain' ) === $entry['send_state'] && $known_run === isset( $entry['run_id'] ), 'G2 ' . $fault . ' starts with the actual ' . ( $known_run ? 'known' : 'unknown' ) . ' run identity, never a fabricated ID.' );
		$error = 'timeout' === $fault ? new WP_Error( 'http_request_failed', 'cURL error 28: fixture timeout' ) : array( 'response' => array( 'code' => 'http4xx' === $fault ? 400 : 200 ), 'body' => 'http4xx' === $fault ? wp_json_encode( array( 'status' => 'error', 'error_code' => 'runtime.fixture_rejected' ) ) : '{malformed' );
		$failed_calls = array(); $reply = null;
		$reply = static function ( $url, $args ) use ( $cloud, $entry, $run_id, $known_run, $error, &$failed_calls, &$reply ) {
			$matches = $known_run ? ( 'GET' === $args['method'] && basename( $url ) === $run_id ) : ( 'POST' === $args['method'] && ( $args['headers']['Idempotency-Key'] ?? '' ) === $entry['key'] );
			if ( $matches ) { $failed_calls[] = array( 'url' => $url, 'args' => $args ); $result = $error; }
			else { $result = $cloud->request( $url, $args ); }
			$GLOBALS['maca_http_response_queue'] = array( $reply );
			return $result;
		};
		$GLOBALS['maca_http_response_queue'] = array( $reply );
		Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 5 );
		$scope = typed_scope(); $op = end( $scope['operations'] );
		maca_assert( count( $failed_calls ) >= 2 && 'pending' === $op['status'] && 'pending_delete' === $scope['sources']['post:42']['state'] && $entry === $scope['dispatches'][ $entry['key'] ], 'G2 repeated ' . $fault . ' retains pending plus exact original run/key/payload/send_state for ' . ( $known_run ? 'known-run reads' : 'uncertain execute replay' ) . '.' );
		maca_assert( array( $entry['key'] ) === $op['old'] && ! isset( $op['c1'] ) && 2 === count( $scope['dispatches'] ) && 1 === $cloud->delete_calls && 2 === count( $cloud->mutations ) && $run_id === $cloud->keys[ $entry['key'] ], 'G2 ' . $fault . ' creates only D0, no replacement producer key, C1 or C2 while the old writer is unresolved.' );
		foreach ( $failed_calls as $call ) {
			maca_assert( $known_run ? 'GET' === $call['args']['method'] : ( $entry['key'] === $call['args']['headers']['Idempotency-Key'] && $entry['payload'] === json_decode( $call['args']['body'], true ) ), 'G2 ' . $fault . ' uses the original known-run read or byte-equivalent immutable execute payload/key.' );
		}
	}
}

// G3: a usable summary transient is not a substitute for a fresh typed status read.
foreach ( array( 'present', 'missing', 'unknown' ) as $fresh_state ) {
	$cloud = typed_reset(); maca_add_public_post_fixture( 42 );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick();
	if ( 'present' === $fresh_state ) { $cloud->sources['post:42'] = true; }
	$cache_method = new ReflectionMethod( Npcink_Cloud_Site_Knowledge_Runtime_Bridge::class, 'status_cache_key' ); $cache_method->setAccessible( true ); $cache_key = $cache_method->invoke( null );
	$absent = array( 'source_type' => 'post', 'source_id' => 42, 'document_present' => false, 'public_document_present' => false, 'stored_chunk_count' => 0, 'public_chunk_count' => 0, 'associated_comment_document_count' => 0, 'associated_comment_stored_chunk_count' => 0 );
	$cached = array( 'available' => true, 'fresh_until' => gmdate( 'c', time() + 600 ), 'indexed_documents' => 0, 'indexed_post_ids' => array(), 'items' => array( 'post:42' => $absent ), 'observed_at' => gmdate( 'c' ), 'comments_enabled' => false, 'source_presence' => array( 'status' => 'complete', 'storage_scope' => 'relational_index', 'requested_count' => 1, 'observed_at' => gmdate( 'c' ), 'items' => array( $absent ) ) );
	set_transient( $cache_key, $cached, 600 );
	maca_assert( ! Npcink_Cloud_Site_Knowledge_Runtime_Bridge::get_cached_status_summary()['stale'], 'G3 misleading absence/usage-zero summary is actually available, not ignored merely because it expired.' );
	$reads = 0;
	$cloud->status_result_filter = static function ( array $result ) use ( $fresh_state, &$reads ): array {
		$reads++;
		if ( 'missing' === $fresh_state ) { $result['source_presence']['items'] = array(); }
		if ( 'unknown' === $fresh_state ) { $result['source_presence']['status'] = 'unknown'; }
		return $result;
	};
	$before = count( $GLOBALS['maca_http_requests'] ); typed_tick( 3 );
	$fresh_requests = array_values( array_filter( array_slice( $GLOBALS['maca_http_requests'], $before ), static function ( $request ) { $payload = json_decode( $request['args']['body'] ?? '', true ); return 'site_knowledge_status.v1' === ( $payload['contract_version'] ?? '' ) && typed_selection() === ( $payload['input']['source_items'] ?? null ); } ) );
	$op = end( typed_scope()['operations'] );
	maca_assert( 3 === $reads && 3 === count( $fresh_requests ) && $cached === get_transient( $cache_key ), 'G3 each reconciliation performs a real typed status transport call with the exact selector despite the unchanged summary transient: ' . $fresh_state . '.' );
	maca_assert( 'pending_delete' === typed_scope()['sources']['post:42']['state'] && 'pending' === $op['status'] && ( 'present' === $fresh_state ? 'cloud_site_knowledge_source_still_present' : 'cloud_site_knowledge_presence_incomplete' ) === $op['reason'], 'G3 fresh ' . $fresh_state . ' evidence wins over cached absence and usage-zero; summary cannot release suppression.' );
}
unset( $GLOBALS['wpdb'] );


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
maca_assert(is_wp_error(Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation('withdraw_media',typed_selection('media',501))),'Automatic withdrawal is not an administrator selection action or arbitrary public bypass.');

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
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection() ); typed_tick( 7 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'restore', typed_selection() );
$restore = reset( typed_scope()['operations'] );
$removed = clone $GLOBALS['maca_posts'][501]; $cloud->sources['media:501'] = true;
unset( $GLOBALS['maca_posts'][501] );
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_deleted_attachment( 501, $removed );
maca_set_site_knowledge_delivery_enabled( false );
for ( $i = 0; $i < 8; $i++ ) { Npcink_Cloud_Site_Knowledge_Change_Bridge::sync_schedule(); maca_run_site_knowledge_flush(); }
$paused = typed_scope()['operations'][$restore['id']];
maca_assert( 'pending' === $paused['status'] && $restore['polls'] === $paused['polls'] && ! isset( $cloud->sources['media:501'] ) && false === wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ), 'Paused restore retains its retry budget, allows later withdrawal and does not keep Cron awake alone.' );
maca_set_site_knowledge_delivery_enabled( true );
Npcink_Cloud_Site_Knowledge_Change_Bridge::resume_pending_delivery();
maca_assert( false !== wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK ), 'Explicit permission restoration wakes an otherwise idle pending restore.' );
for ( $i = 0; $i < 8; $i++ ) { maca_run_site_knowledge_flush(); }
maca_assert( 'completed' === typed_scope()['operations'][$restore['id']]['status'] && isset( $cloud->sources['post:42'] ), 'A paused restore completes after consent returns.' );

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
		Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection( 'post' ) );
	} elseif ( 'dispatch' === $case ) {
		Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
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
	Npcink_Cloud_Site_Knowledge_Change_Bridge::request_public_post_refresh( 42 );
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
Npcink_Cloud_Site_Knowledge_Change_Bridge::handle_saved_post(42,$GLOBALS['maca_posts'][42]);
Npcink_Cloud_Site_Knowledge_Change_Bridge::flush_buffer();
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
$op = Npcink_Cloud_Site_Knowledge_Change_Bridge::request_source_operation( 'exclude', typed_selection( 'media', 501 ) );
$uploads_before_replay = $upload_calls;
$result = Npcink_Cloud_Site_Knowledge_Change_Bridge::dispatch_mutation( $uncertain['payload'], 'uncertain-source-test', 'old_replay', $op['operation_id'] );
maca_assert( ! is_wp_error( $result ) && $uploads_before_replay === $upload_calls, 'Withdrawal fences can replay the exact artifact-bearing writer after a lost acceptance response.' );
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
