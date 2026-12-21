<?php
/**
 * Behavior tests for Site Knowledge administrator action results.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

if ( ! class_exists( 'Npcink_Cloud_Site_Knowledge_Change_Bridge' ) ) {
	/** Controlled bridge double; real transport behavior has separate coverage. */
	final class Npcink_Cloud_Site_Knowledge_Change_Bridge {
		public static int $buffer_calls = 0;
		public static array $source_calls = array();
		public static int $flush_calls = 0;
		public static array $index_calls = array();
		public static array $article_calls = array();
		public static array $flush_result = array();
		public static array $health_result = array();
		public static $index_result = array();
		public static $article_result = array();
		public static bool $reschedule_result = false;

		public static function lifecycle_scope(): string { return str_repeat( 'a', 64 ); }
		public static function request_source_operation( string $action, $items ) {
			self::$source_calls[] = array( $action, $items );
			return array( 'selected_count' => count( $items ) );
		}

		public static function buffer_recent_public_content(): void {
			self::$buffer_calls++;
		}

		public static function flush_buffer(): array {
			self::$flush_calls++;
			return self::$flush_result;
		}

		public static function health_snapshot(): array {
			return self::$health_result;
		}

		public static function request_manual_index_operation( string $operation, int $first = 0 ) {
			$GLOBALS['first_choice'] = $first;
			self::$index_calls[] = $operation;
			if ( 'delete' === $operation ) {
				$GLOBALS['maca_http_requests'][] = array( 'operation' => 'delete' );
			}
			return self::$index_result;
		}

		public static function reschedule_active_full_index_delivery(): bool {
			return self::$reschedule_result;
		}

		public static function request_public_post_refresh( int $post_id ) {
			self::$article_calls[] = $post_id;
			return self::$article_result;
		}
	}
}

maca_load_addon_classes();

/** Resets the controlled action boundary. */
function maca_reset_site_knowledge_admin_actions( bool $verified = true ): void {
	maca_reset_test_state();
	maca_seed_settings( $verified );
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$buffer_calls = 0;
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_calls = 0;
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_calls = array();
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$article_calls = array();
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_result = array();
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result = array();
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_result = array();
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$article_result = array();
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$reschedule_result = false;
}

/** Returns whether the result has the fixed public shape. */
function maca_has_site_knowledge_admin_result_shape( array $result ): bool {
	return array( 'ok', 'code', 'message', 'operation', 'sent_count', 'selected_count', 'batch_count', 'source_error_code' ) === array_keys( $result );
}

maca_reset_site_knowledge_admin_actions( false );
$unverified = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
$unverified_index = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_index_operation( 'invalid', '' );
maca_assert(
	maca_has_site_knowledge_admin_result_shape( $unverified )
	&& 'not_verified' === $unverified['code']
	&& 'Connect this site first.' === $unverified['message']
	&& 'not_verified' === $unverified_index['code']
	&& 0 === Npcink_Cloud_Site_Knowledge_Change_Bridge::$buffer_calls
	&& array() === Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_calls,
	'Behavior: unverified Site Knowledge administrator actions fail before bridge work with the fixed result shape.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_result = array( 'last_delivery_ok' => true, 'last_sent_count' => 7 );
$refresh = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	! empty( $refresh['ok'] )
	&& 'refresh_requested' === $refresh['code']
	&& 7 === $refresh['sent_count']
	&& 'Site Knowledge refresh requested. Public content items sent: 7.' === $refresh['message']
	&& 1 === Npcink_Cloud_Site_Knowledge_Change_Bridge::$buffer_calls
	&& 1 === Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_calls,
	'Behavior: public refresh preserves the bridge count and administrator success copy.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result = array( 'dropped_count' => 11 );

maca_set_site_knowledge_delivery_enabled( false );
Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result['maintenance_status'] = 'queued';
$disabled = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	empty( $disabled['ok'] ) && 'delivery_disabled' === $disabled['code']
	&& 0 === Npcink_Cloud_Site_Knowledge_Change_Bridge::$buffer_calls
	&& array() === Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_calls,
	'Behavior: a paused permission cannot report an old queued recovery as a running update.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_result = array( 'last_delivery_ok' => true, 'last_sent_count' => 0 );
$no_changes = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	! empty( $no_changes['ok'] ) && 'refresh_no_changes' === $no_changes['code']
	&& 0 === $no_changes['sent_count']
	&& 'No pending public content changes were found. No content was sent to Cloud.' === $no_changes['message'],
	'Behavior: an empty refresh describes a no-op rather than claiming content was sent.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result = array( 'dropped_count' => 11 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_result = array( 'last_index_action_selected_count' => 782, 'last_index_action_batch_count' => 32 );
$recovery = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	maca_has_site_knowledge_admin_result_shape( $recovery )
	&& ! empty( $recovery['ok'] ) && 'refresh_scheduled' === $recovery['code']
	&& 'refresh' === $recovery['operation'] && 0 === $recovery['sent_count']
	&& 782 === $recovery['selected_count'] && 32 === $recovery['batch_count']
	&& array( 'start' ) === Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_calls
	&& 0 === Npcink_Cloud_Site_Knowledge_Change_Bridge::$buffer_calls
	&& 0 === Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_calls,
	'Behavior: dropped-change recovery queues all public content without claiming it was already delivered or deleting the index.'
);

Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result['maintenance_status'] = 'delivering';
Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result['maintenance_active'] = true;
$in_progress = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	'refresh_in_progress' === $in_progress['code']
	&& array( 'start' ) === Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_calls
	&& 0 === Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_calls,
	'Behavior: repeated recovery clicks neither restart delivery nor report zero items as a completed update.'
);

Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result = array(
	'maintenance_active' => true,
	'maintenance_operation' => 'rebuild',
	'wp_cron_disabled' => true,
);
Npcink_Cloud_Site_Knowledge_Change_Bridge::$reschedule_result = true;
$rescheduled = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	! empty( $rescheduled['ok'] ) && 'refresh_scheduled' === $rescheduled['code'],
	'Behavior: a scheduler-blocked active recovery can be explicitly scheduled again.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result = array( 'dropped_count' => 11 );
Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_result = new WP_Error( 'cloud_site_knowledge_delivery_disabled', 'Delivery is disabled.' );
$blocked_recovery = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	empty( $blocked_recovery['ok'] ) && 'Delivery is disabled.' === $blocked_recovery['message']
	&& 'cloud_site_knowledge_delivery_disabled' === $blocked_recovery['source_error_code'],
	'Behavior: recovery scheduling failures preserve the bridge error instead of reporting success.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$health_result = array( 'maintenance_status' => 'blocked' );
Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_result = array( 'last_index_action_selected_count' => 1, 'last_index_action_batch_count' => 1 );
$blocked_only_recovery = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	! empty( $blocked_only_recovery['ok'] ) && 'refresh_scheduled' === $blocked_only_recovery['code']
	&& array( 'start' ) === Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_calls,
	'Behavior: a blocked full-index delivery can be recovered even when no dropped item count remains.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_result = array(
	'last_delivery_ok' => false,
	'last_delivery_error' => ' Delivery failed. ',
	'last_error_code' => 'delivery_failed_retry_scheduled',
);
$refresh_failed = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	empty( $refresh_failed['ok'] )
	&& 'refresh_failed' === $refresh_failed['code']
	&& 'The knowledge base update could not be delivered and will be retried automatically. Detail: Delivery failed.' === $refresh_failed['message']
	&& 'delivery_failed_retry_scheduled' === $refresh_failed['source_error_code'],
	'Behavior: public refresh frames the sanitized bridge failure detail with recovery copy and preserves the source error code.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_result = array(
	'last_delivery_ok' => false,
	'last_delivery_error' => ' Delivery failed. ',
	'last_error_code' => 'delivery_attempts_exhausted',
);
$refresh_exhausted = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	empty( $refresh_exhausted['ok'] )
	&& 'The knowledge base update could not be delivered and automatic retries have stopped. Update the knowledge base again. Detail: Delivery failed.' === $refresh_exhausted['message']
	&& 'delivery_attempts_exhausted' === $refresh_exhausted['source_error_code'],
	'Behavior: exhausted delivery retries stop promising an automatic retry and point at the update-knowledge-base recovery action.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$flush_result = array( 'last_delivery_ok' => false );
$refresh_fallback = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_public_refresh();
maca_assert(
	'Site Knowledge refresh request failed.' === $refresh_fallback['message'],
	'Behavior: public refresh preserves the administrator fallback failure copy.'
);

maca_reset_site_knowledge_admin_actions();
$invalid_article = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_article_refresh( 0 );
maca_assert(
	'invalid_article' === $invalid_article['code']
	&& array() === Npcink_Cloud_Site_Knowledge_Change_Bridge::$article_calls,
	'Behavior: invalid single-article refresh stops before transport.'
);

maca_reset_site_knowledge_admin_actions();
$article_refresh = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_article_refresh( 88 );
maca_assert(
	! empty( $article_refresh['ok'] )
	&& 'article_refresh_requested' === $article_refresh['code']
	&& 1 === $article_refresh['sent_count']
	&& array( 88 ) === Npcink_Cloud_Site_Knowledge_Change_Bridge::$article_calls,
	'Behavior: one published article refresh maps to one bounded bridge call.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$article_result = new WP_Error( 'not_public', 'Only public content is allowed.' );
$article_failure = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_article_refresh( 89 );
maca_assert(
	'article_refresh_failed' === $article_failure['code']
	&& 'not_public' === $article_failure['source_error_code']
	&& 'Only public content is allowed.' === $article_failure['message'],
	'Behavior: single-article refresh preserves a bounded bridge failure.'
);

maca_reset_site_knowledge_admin_actions();
$unsupported = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_index_operation( 'unknown', '' );
$confirmation = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_index_operation( 'rebuild', 'wrong' );
maca_assert(
	'unsupported_operation' === $unsupported['code']
	&& 'The requested Site Knowledge index action is not supported.' === $unsupported['message']
	&& 'confirmation_required' === $confirmation['code']
	&& 'Type the confirmation word before running this Site Knowledge index action.' === $confirmation['message']
	&& array() === Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_calls,
	'Behavior: unsupported and unconfirmed index actions stop before bridge work.'
);

foreach (
	array(
		'start' => array( 'indexing_scheduled', 'Content changes are waiting to be sent automatically.' ),
		'rebuild' => array( 'rebuild_scheduled', 'Site Knowledge rebuild delivery scheduled: 401 public content items in 3 batches.' ),
	) as $operation => $expectation
) {
	maca_reset_site_knowledge_admin_actions();
	Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_result = array( 'last_index_action_selected_count' => 401, 'last_index_action_batch_count' => 3 );
	$result = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_index_operation( $operation, $operation );
	maca_assert(
		! empty( $result['ok'] )
		&& $expectation[0] === $result['code']
		&& $expectation[1] === $result['message']
		&& 401 === $result['selected_count']
		&& 3 === $result['batch_count']
		&& array() === $GLOBALS['maca_http_requests'],
		'Behavior: administrator ' . $operation . ' keeps zero synchronous HTTP and returns queued counts.'
	);
}

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_result = array( 'last_index_action_selected_count' => 99, 'last_index_action_batch_count' => 1 );
foreach ( array( '42', '-1', '42oops', array( '42' ), '999999999999999999999999' ) as $choice ) {
	Npcink_Cloud_Site_Knowledge_Admin_Actions::handle_index_request( array( 'site_knowledge_index_action' => 'start', 'site_knowledge_first' => $choice ) );
	maca_assert( ( '42' === $choice ? 42 : 0 ) === $GLOBALS['first_choice'], 'Only a positive decimal ID changes start order.' );
}
$delete = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_index_operation( 'delete', 'DELETE' );
maca_assert(
	'delete_requested' === $delete['code']
	&& 'Site Knowledge index deletion requested. WordPress content was not changed.' === $delete['message']
	&& 0 === $delete['selected_count']
	&& 0 === $delete['batch_count']
	&& 1 === count( $GLOBALS['maca_http_requests'] )
	&& 'delete' === $GLOBALS['maca_http_requests'][0]['operation'],
	'Behavior: administrator delete preserves the existing bridge-owned transport and reports no WordPress counts.'
);

maca_reset_site_knowledge_admin_actions();
Npcink_Cloud_Site_Knowledge_Change_Bridge::$index_result = new WP_Error( 'cloud_site_knowledge_delivery_in_progress', 'A delivery is already in progress.' );
$bridge_error = Npcink_Cloud_Site_Knowledge_Admin_Actions::request_index_operation( 'start', '' );
maca_assert(
	'bridge_error' === $bridge_error['code']
	&& 'cloud_site_knowledge_delivery_in_progress' === $bridge_error['source_error_code']
	&& 'A delivery is already in progress.' === $bridge_error['message'],
	'Behavior: index action WP_Error preserves the bridge message and source error code.'
);


maca_reset_site_knowledge_admin_actions();
$strict_request = array( 'site_knowledge_index_action' => 'exclude', 'site_knowledge_confirmed' => '1', 'site_knowledge_scope' => Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope(), 'site_knowledge_sources' => array( 'post:42', 'page:43', 'media:501' ) );
foreach ( array(
	array( 'site_knowledge_scope' => 'wrong' ),
	array( 'site_knowledge_scope' => array() ),
	array( 'site_knowledge_confirmed' => '' ),
	array( 'site_knowledge_confirmed' => array( '1' ) ),
	array( 'site_knowledge_sources' => array() ),
	array( 'site_knowledge_sources' => array( 'post:-42' ) ),
	array( 'site_knowledge_sources' => array( 'media:0' ) ),
	array( 'site_knowledge_sources' => array( 'post:042' ) ),
	array( 'site_knowledge_sources' => array( 'post:42:site_other' ) ),
	array( 'site_knowledge_sources' => array( 'text:42' ) ),
	array( 'site_knowledge_sources' => array_fill( 0, 101, 'post:42' ) ),
) as $bad ) {
	$result = Npcink_Cloud_Site_Knowledge_Admin_Actions::handle_index_request( array_replace( $strict_request, $bad ) );
	maca_assert( maca_has_site_knowledge_admin_result_shape( $result ) && ! $result['ok'] && ! Npcink_Cloud_Site_Knowledge_Change_Bridge::$source_calls && ! $GLOBALS['maca_http_requests'], 'Typed administrator request rejects malformed scope/selection/confirmation before bridge or HTTP.' );
}
$result = Npcink_Cloud_Site_Knowledge_Admin_Actions::handle_index_request( $strict_request );
maca_assert( $result['ok'] && 3 === $result['selected_count'] && array( array( 'source_type' => 'post', 'source_id' => 42 ), array( 'source_type' => 'page', 'source_id' => 43 ), array( 'source_type' => 'media', 'source_id' => 501 ) ) === Npcink_Cloud_Site_Knowledge_Change_Bridge::$source_calls[0][1] && ! $GLOBALS['maca_http_requests'], 'Typed administrator parser preserves true post/page/media identities in the bounded saved intent, without dispatch.' );

$restore_request = $strict_request; $restore_request['site_knowledge_index_action'] = 'restore'; unset( $restore_request['site_knowledge_confirmed'] );
$result = Npcink_Cloud_Site_Knowledge_Admin_Actions::handle_index_request( $restore_request );
maca_assert( $result['ok'] && 'restore' === Npcink_Cloud_Site_Knowledge_Change_Bridge::$source_calls[1][0], 'Restore uses the same scoped authorized parser without a typed or duplicate confirmation.' );
