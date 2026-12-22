<?php
/** Shared typed Cloud fixture, no real HTTP or WordPress database. */
declare(strict_types=1);
use Npcink_Cloud_Site_Knowledge_Change_Bridge as Maintenance;
$removed = (object) array( 'post_type' => 'attachment' );
// The same automatic removal can be reached through the original callback without WP-CLI.
foreach ( array( true, false ) as $consent ) {
	$cloud = media_reset();
	maca_add_public_post_fixture( 42 );
	$cloud->lose_next = true;
	Maintenance::request_public_post_refresh( 42 );
	$unknown = reset( typed_scope()['dispatches'] );
	$run = $cloud->keys[ $unknown['key'] ];
	$original_run = $cloud->runs[ $run ];
	$cloud->runs[ $run ] = array(); // Keep the fixture run sequence while its receipt is missing.
	Maintenance::handle_deleted_attachment( 802, $removed );
	maca_set_site_knowledge_delivery_enabled( $consent );
	$before = count( $GLOBALS['maca_http_requests'] );
	typed_tick( 3 );
	$writes = array_filter( array_slice( $GLOBALS['maca_http_requests'], $before ), static function ( $request ) {
		return 'POST' === $request['args']['method'] && 'refresh' === ( json_decode( $request['args']['body'], true )['input']['sync_mode'] ?? '' );
	} );
	maca_assert( ! $writes && ! $cloud->replays && $unknown === typed_scope()['dispatches'][ $unknown['key'] ] && isset( typed_scope()['sources']['media:802'] ), 'Automatic withdrawal never resends a missing producer receipt regardless of delivery consent.' );
	$cloud->runs[ $run ] = $original_run;
	typed_tick( 6 );
	maca_assert( ! $cloud->replays && 2 === $cloud->delete_calls && ! isset( typed_scope()['sources']['media:802'] ), 'The existing callback recovers the producer receipt read-only and compensates without replay.' );
}

$cloud = media_reset();
foreach ( array( 501, 502, 503 ) as $id ) {
	$cloud->sources[ 'media:' . $id ] = true;
	Maintenance::handle_deleted_attachment( $id, $removed );
}
$before = typed_state();
maca_assert( ! Maintenance::process_media_withdrawal(), 'No maintenance entry from web requests.' );

define( 'WP_CLI', true );
$GLOBALS['maca_manage_options'] = false;
maca_assert( ! Maintenance::process_media_withdrawal() && typed_state() === $before, 'No changes without operator authority.' );
$GLOBALS['maca_manage_options'] = true;
typed_image( 501 );
maca_set_site_knowledge_delivery_enabled( false );
for ( $i = 0; $i < 7; ++$i ) { Maintenance::process_media_withdrawal(); }
maca_assert( 2 === $cloud->delete_calls && isset( $cloud->sources['media:501'] ) && ! isset( $cloud->sources['media:502'] ) && ! isset( $cloud->sources['media:503'] ), 'Reappearing media cannot starve later deletes after delivery consent is disabled.' );
maca_assert( array( 'media:501' ) === array_keys( typed_scope()['sources'] ), 'Only confirmed deletions release their locks.' );
$cloud = media_reset();
Maintenance::handle_deleted_attachment( 504, $removed );
$GLOBALS['wpdb']->fail_read = true;
Maintenance::process_media_withdrawal();
maca_assert( ! $cloud->mutations && isset( typed_scope()['sources']['media:504'] ), 'SQL errors cannot authorize cleanup.' );
$GLOBALS['wpdb']->fail_read = false;
$cloud = media_reset();
maca_add_public_post_fixture( 42 );
$cloud->lose_next = true;
Maintenance::request_public_post_refresh( 42 );
$unknown = reset( typed_scope()['dispatches'] );
maca_assert( 'uncertain' === $unknown['send_state'] && ! empty( $unknown['payload'] ), 'Fixture has a real lost response on a public producer.' );
$run = $cloud->keys[ $unknown['key'] ];
$site = $cloud->runs[ $run ]['site_id'];
$cloud->runs[ $run ]['site_id'] = 'different-site';
Maintenance::handle_deleted_attachment( 505, $removed );
$before = count( $cloud->mutations );
for ( $i = 0; $i < 4; ++$i ) { Maintenance::process_media_withdrawal(); }
$op = reset( typed_scope()['operations'] );
maca_assert( 'old_writer_identity_unknown' === $op['reason'] && 'pending' === $op['status'] && 1 === $cloud->delete_calls && $before + 1 === count( $cloud->mutations ) && $unknown === typed_scope()['dispatches'][ $unknown['key'] ], 'Free maintenance never replays a lost producer or clears its fence.' );
$cloud->runs[ $run ]['site_id'] = $site;
$cloud->sources['media:505'] = true;
$replays = $cloud->replays;
for ( $i = 0; $i < 5; ++$i ) { Maintenance::process_media_withdrawal(); }
$recovered = typed_scope()['dispatches'][ $unknown['key'] ];
maca_assert( $run === $recovered['run_id'] && ! isset( $recovered['payload'] ) && $cloud->replays === $replays && 2 === $cloud->delete_calls && $before + 2 === count( $cloud->mutations ) && ! isset( $cloud->sources['media:505'] ) && ! isset( typed_scope()['sources']['media:505'] ), 'Read-only producer receipt recovery verifies the site and compensates a late write without replay.' );
$cloud = media_reset();
maca_add_public_post_fixture( 42 );
typed_legacy_intent( 'exclude', typed_selection( 'post', 42 ) );
$legacy = reset( typed_scope()['operations'] );
Maintenance::handle_deleted_attachment( 506, $removed );
$cloud->lose_next = true;
for ( $i = 0; $i < 5; ++$i ) { Maintenance::process_media_withdrawal(); }
maca_assert( $legacy === typed_scope()['operations'][ $legacy['id'] ] && ! isset( typed_scope()['sources']['media:506'] ) && 1 === count( $cloud->keys ), 'Lost delete response reuses one identity and leaves unrelated exclusions untouched.' );
foreach ( array( 'index_budget_exhausted', 'capacity_exhausted' ) as $pause ) {
	$cloud = media_reset();
	$cursor = array( 'status' => 'blocked', 'pause_reason' => $pause, 'next_batch' => 0 );
	update_option( Maintenance::MAINTENANCE_OPTION, $cursor );
	Maintenance::handle_deleted_attachment( 507, $removed );
	$events = $GLOBALS['maca_scheduled_events'];
	for ( $i = 0; $i < 3; ++$i ) { Maintenance::process_media_withdrawal(); }
	maca_assert( $cursor === maca_legacy_full_cursor() && 1 === $cloud->delete_calls && ! isset( typed_scope()['sources']['media:507'] ) && $events === $GLOBALS['maca_scheduled_events'], 'Cleanup leaves paused history and shared events unchanged: ' . $pause );
}
$cloud = media_reset();
Maintenance::handle_deleted_attachment( 508, $removed );
$GLOBALS['maca_scheduled_events'] = array();
Maintenance::process_media_withdrawal();
maca_assert( 1 === $cloud->delete_calls && ! $GLOBALS['maca_scheduled_events'], 'A host step does not resurrect a general flush when no event exists.' );

// Backlog size is a fixture only. Neither dispatch selection nor the host carries a site ID list.
$cloud = typed_reset( false );
$GLOBALS['wpdb'] = new MediaSourceSQL();
$cloud->sources['post:601'] = true;
foreach ( range( 601, 633 ) as $id ) {
	Maintenance::handle_deleted_attachment( $id, $removed );
}
maca_assert( 33 === count( array_filter( typed_scope()['operations'], static fn( $op ) => $op['legacy_unknown'] && ! $op['old'] && 0 === $op['polls'] ) ), 'Legacy cleanup starts without assuming writer coverage or a current Cloud document.' );
$queued = typed_state();
$foreign = $queued;
$foreign['_lifecycle']['owner'] = array( 'scope' => 'another-scope', 'key' => 'busy', 'phase' => 'sending' );
update_option( Maintenance::MAINTENANCE_OPTION, $foreign );
maca_assert( ! Maintenance::process_media_withdrawal() && typed_state() === $foreign && ! $cloud->mutations, 'An unrelated dispatch owner is neither cancelled nor polled.' );
update_option( Maintenance::MAINTENANCE_OPTION, $queued );
$GLOBALS['maca_scheduled_events'] = array();
$steps = 0;
while ( $steps < 70 && Maintenance::process_media_withdrawal() ) { ++$steps; }
maca_assert( 66 === $steps && 33 === $cloud->delete_calls && 33 === count( $cloud->mutations ) && 33 === count( array_filter( typed_scope()['operations'], static fn( $op ) => 'completed' === $op['status'] && ! empty( $op['observed_at'] ) ) ) && ! typed_scope()['sources'] && array( 'post:601' => true ) === $cloud->sources && ! $GLOBALS['maca_scheduled_events'], 'A synthetic backlog drains via separate delete and receipt steps, preserves same-ID posts and stops when idle.' );

// Crash after Cloud accepted a delete but before its local receipt CAS. No side channel to reset the owner.
$cloud = media_reset();
$cloud->sources['media:701'] = true;
Maintenance::handle_deleted_attachment( 701, $removed );
$GLOBALS['maca_scheduled_events'] = array();
$cloud->during_send = static function () {
	$GLOBALS['wpdb']->before_update = static function () { throw new RuntimeException( 'interrupted-receipt' ); };
};
try {
	Maintenance::process_media_withdrawal();
	maca_assert( false, 'Expected receipt interruption.' );
} catch ( RuntimeException $failure ) {
	maca_assert( 'interrupted-receipt' === $failure->getMessage() && 1 === $cloud->delete_calls && 'sending' === typed_state()['_lifecycle']['owner']['phase'], 'The interruption leaves the real sending owner intact.' );
}
$run = array_key_first( $cloud->runs );
$site = $cloud->runs[ $run ]['site_id'];
$cloud->runs[ $run ]['site_id'] = 'foreign-site';
$held = typed_state();
maca_assert( ! Maintenance::process_media_withdrawal() && $held === typed_state(), 'A mismatched receipt cannot release the sending owner.' );
$cloud->runs[ $run ]['site_id'] = $site;
maca_assert( Maintenance::process_media_withdrawal() && empty( typed_state()['_lifecycle']['owner'] ) && isset( typed_scope()['sources']['media:701'] ), 'Recovering a receipt is not confirmation of absence.' );
$cloud->malformed_presence = true;
Maintenance::process_media_withdrawal();
maca_assert( isset( typed_scope()['sources']['media:701'] ), 'An incomplete presence response keeps the source locked.' );
$cloud->malformed_presence = false;
Maintenance::process_media_withdrawal();
maca_assert( ! typed_scope()['sources'] && 0 === $cloud->replays && 1 === count( $cloud->mutations ) && ! $GLOBALS['maca_scheduled_events'], 'A fresh absence receipt finishes the interrupted delete without replay or general wakeup.' );

// Cloud applied D0 but WordPress did not receive the response. A restored attachment wins.
$cloud = media_reset();
$cloud->sources['media:801'] = true;
Maintenance::handle_deleted_attachment( 801, $removed );
$cloud->lose_next = true;
Maintenance::process_media_withdrawal();
maca_assert( 1 === $cloud->delete_calls && ! isset( $cloud->sources['media:801'] ) && isset( typed_scope()['sources']['media:801'] ), 'Lost D0 response retains the local source fence after remote deletion.' );
typed_image( 801 );
$cloud->sources['media:801'] = true;
$replays = $cloud->replays;
for ( $i = 0; $i < 3; ++$i ) { Maintenance::process_media_withdrawal(); }
maca_assert( 1 === $cloud->delete_calls && $cloud->replays === $replays && isset( $cloud->sources['media:801'], typed_scope()['sources']['media:801'] ), 'Reappearance after lost D0 prevents deletion replay and false cleanup.' );

foreach ( array( 'process_media_withdrawal', 'process_source_operations' ) as $step ) {
	$cloud = media_reset();
	maca_add_public_post_fixture( 42 );
	$cloud->lose_next = true;
	Maintenance::request_public_post_refresh( 42 );
	$writer = reset( typed_scope()['dispatches'] );
	$key = $writer['key'];
	$run = $cloud->keys[ $key ];
	$record = &$cloud->runs[ $run ];
	$record['status'] = 'running';
	Maintenance::handle_deleted_attachment( 803, $removed );
	Maintenance::$step();
	$cloud->sources['media:803'] = true; // Late write after D0.
	Maintenance::$step();
	$record['status'] = 'failed';
	$record['error_code'] = 'runtime.operator_stale_running_failed';
	$record['idempotency_key'] = 'wrong-key';
	Maintenance::$step();
	maca_assert( $writer === typed_scope()['dispatches'][ $key ] && 1 === $cloud->delete_calls, 'Running or mismatched receipts keep the producer fence: ' . $step );
	$record['idempotency_key'] = $key;
	unset( $record );
	for ( $i = 0; $i < 6; ++$i ) { Maintenance::$step(); }
	$op = reset( typed_scope()['operations'] );
	maca_assert( 'completed' === $op['status'] && array( $key => $run ) === $op['unverified_writers'] && empty( $op['old_terminal'] ) && ! $cloud->replays && 2 === $cloud->delete_calls && ! isset( $cloud->sources['media:803'] ) && ! isset( typed_scope()['sources']['media:803'] ), 'A recovered failed producer needs compensation, not replay or verified exit: ' . $step );

	$cloud = media_reset();
	maca_add_public_post_fixture( 42 );
	Maintenance::request_public_post_refresh( 42 );
	Maintenance::handle_deleted_attachment( 804, $removed );
	Maintenance::$step();
	Maintenance::$step();
	maca_assert( isset( reset( typed_scope()['operations'] )['c1'] ), 'Fixture has reached compensation.' );
	$cloud->during_send = static function () use ( $cloud ) {
		typed_image( 804 );
		$cloud->sources['media:804'] = $cloud->sources['post:804'] = true;
	};
	Maintenance::$step();
	maca_assert( 1 === $cloud->delete_calls && isset( $cloud->sources['media:804'], $cloud->sources['post:804'], typed_scope()['sources']['media:804'] ) && empty( typed_state()['_lifecycle']['owner'] ), 'Restoration during D0 lookup prevents C1: ' . $step );

	$cloud = media_reset();
	$cloud->sources['post:805'] = true;
	Maintenance::handle_deleted_attachment( 805, $removed );
	Maintenance::$step();
	$cloud->status_result_filter = static function ( $result ) { typed_image( 805 ); return $result; };
	Maintenance::$step();
	maca_assert( isset( $cloud->sources['post:805'], typed_scope()['sources']['media:805'] ) && 'pending' === reset( typed_scope()['operations'] )['status'], 'Restoration during final presence keeps the source locked: ' . $step );
}
