<?php
/**
 * Site Knowledge admin display projection.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Npcink_Cloud_Site_Knowledge_Admin_Projection' ) ) {
	/**
	 * Builds the bounded Site Knowledge quota projection used by wp-admin.
	 */
	final class Npcink_Cloud_Site_Knowledge_Admin_Projection {
		private const DATETIME_DISPLAY_FORMAT = 'Y-m-d H:i:s';

		/** A short, local-only list for the initial start form. */
		public static function first_choices(): array {
			if ( ! function_exists( 'get_posts' ) ) { return array(); }
			$excluded = Npcink_Cloud_Site_Knowledge_Change_Bridge::source_lifecycle_summary()['items'];
			$choices = array();
			$ids = get_posts( array(
				'post_type' => array( 'post', 'page' ), 'post_status' => 'publish', 'has_password' => false,
				'fields' => 'ids', 'posts_per_page' => 8, 'orderby' => 'modified', 'order' => 'DESC', 'no_found_rows' => true,
			) );
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				if ( ! $post || isset( $excluded[ $post->post_type . ':' . $id ] ) ) { continue; }
				if ( Npcink_Cloud_Site_Knowledge_Change_Bridge::eligible_source( array( 'source_type' => $post->post_type, 'source_id' => $id ) ) ) {
					$choices[ $id ] = '#' . $id . ' ' . $post->post_title;
				}
			}
			return $choices;
		}

		/** @return array{label:string,default:string,help:string} */
		public static function start_copy(): array {
			return array(
				'label' => __( 'Send first (optional)', 'npcink-cloud-addon' ),
				'default' => __( 'Most recently updated first', 'npcink-cloud-addon' ),
				'help' => __( 'WordPress sends public content to Cloud in batches. Your choice changes only the order.', 'npcink-cloud-addon' ),
			);
		}

		/** Only confirmed slices count. Delivery is not retrieval readiness. */
		public static function delivery_progress( array $status ): array {
			$total = absint( $status['last_index_action_selected_count'] ?? 0 );
			$done = min( $total, absint( $status['last_index_action_sent_count'] ?? 0 ) );
			$state = $status['last_index_action_status'] ?? '';
			if ( ! $total || ! in_array( $status['last_index_action'] ?? '', array( 'start', 'rebuild' ), true ) ) { return array(); }
			switch ( $state ) {
				case 'queued':
					$note = __( 'Waiting for WordPress to start the first batch. You can close this page.', 'npcink-cloud-addon' );
					break;
				case 'delivering':
					$note = __( 'Cloud confirms each batch before the count changes. You can close this page.', 'npcink-cloud-addon' );
					break;
				case 'retrying':
					$note = __( 'Delivery paused. WordPress will retry automatically. No need to restart.', 'npcink-cloud-addon' );
					break;
				case 'completed':
					$note = __( 'Delivery finished. Cloud may still be indexing your content.', 'npcink-cloud-addon' );
					break;
				case 'blocked':
					$note = __( 'Delivery stopped after several attempts. Reload this page for recovery options.', 'npcink-cloud-addon' );
					break;
				default: return array();
			}
			if ( in_array( $state, array( 'queued', 'delivering' ), true ) ) {
				$due = wp_next_scheduled( Npcink_Cloud_Site_Knowledge_Change_Bridge::FLUSH_HOOK );
				if ( $due && $due < time() - 120 ) {
					$note = __( 'Waiting for a WordPress background task. On quiet sites this can take longer. No need to restart.', 'npcink-cloud-addon' );
				}
			}
			return array(
				'label' => sprintf(
					/* translators: 1: items in confirmed batches, 2: items planned. */
					__( 'Delivery progress: %1$d of %2$d items', 'npcink-cloud-addon' ), $done, $total
				),
				'percent' => (int) floor( 100 * $done / $total ),
				'note' => $note,
				'finished' => in_array( $state, array( 'completed', 'blocked' ), true ),
			);
		}

		/** Shallow local delivery intent only; usage remains a separate projection. */
		public static function source_state_label( string $state ): string {
			$labels = array(
				'pending_delete' => __( 'Checking removal', 'npcink-cloud-addon' ),
				'excluded' => __( 'Excluded', 'npcink-cloud-addon' ),
				'restore_pending' => __( 'Checking restore', 'npcink-cloud-addon' ),
			);
			return $labels[ $state ] ?? __( 'Automatic delivery', 'npcink-cloud-addon' );
		}

		/**
		 * Reads one local content-selection page without contacting Cloud.
		 *
		 * @param string $search WordPress search text.
		 * @param int $page One-based page number.
		 * @param bool $excluded Whether to list suppressed sources instead of searching.
		 * @return array{items: array<string,array<string,mixed>>, has_next: bool}
		 */
		public static function source_selection_page( string $search, int $page, bool $excluded, int $category = 0, int $tag = 0 ): array {
			$sources = Npcink_Cloud_Site_Knowledge_Change_Bridge::source_lifecycle_summary()['items'];
			$items = array();
			$offset = ( max( 1, $page ) - 1 ) * 20;
			if ( $excluded ) {
				$selection = array_slice( $sources, $offset, 20, true );
				$has_next = count( $sources ) > $offset + 20;
			} else {
				if ( '' === trim( $search ) && ! $category && ! $tag ) { return array( 'items' => array(), 'has_next' => false ); }
				$exact_id = null;
				if ( '#' === substr( $search, 0, 1 ) ) {
					$id_text = substr( $search, 1 );
					if ( ! preg_match( '/\A[1-9][0-9]*\z/', $id_text ) || strlen( $id_text ) > strlen( (string) PHP_INT_MAX ) || (string) (int) $id_text !== $id_text ) { return array( 'items' => array(), 'has_next' => false ); }
					$exact_id = (int) $id_text;
				}
				// Read one extra identity to offer a next page without a full count query.
				$query = array(
					's' => null === $exact_id ? $search : '',
					'search_columns' => array( 'post_title' ),
					'post_type' => $category || $tag ? array( 'post' ) : array( 'post', 'page', 'attachment' ),
					'cat' => max( 0, $category ),
					'tag_id' => max( 0, $tag ),
					'post_status' => array( 'publish', 'inherit' ),
					'has_password' => false,
					'post__not_in' => array_column( $sources, 'source_id' ),
					'posts_per_page' => 21,
					'offset' => $offset,
					'fields' => 'ids',
					'orderby' => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
					'no_found_rows' => true,
				);
				if ( null !== $exact_id ) { $query['post__in'] = array( $exact_id ); }
				$ids = get_posts( $query );
				$has_next = count( $ids ) > 20;
				$selection = array();
				foreach ( array_slice( $ids, 0, 20 ) as $id ) {
					$post = get_post( $id );
					$type = 'attachment' === ( $post->post_type ?? '' ) ? 'media' : ( $post->post_type ?? '' );
					$selection[ $type . ':' . $id ] = array( 'source_type' => $type, 'source_id' => (int) $id, 'state' => '' );
				}
			}
			foreach ( $selection as $key => $item ) {
				$public = (bool) Npcink_Cloud_Site_Knowledge_Change_Bridge::eligible_source( $item );
				if ( ! $excluded && ( ! $public || isset( $sources[ $key ] ) ) ) { continue; }
				$post = get_post( $item['source_id'] );
				$items[ $key ] = array_merge( $item, array(
					'title' => is_object( $post ) ? (string) $post->post_title : $key,
					'unavailable' => ! $public,
					'selectable' => $public && ( ! $excluded || ( 'excluded' === $item['state'] && Npcink_Cloud_Site_Knowledge_Change_Bridge::is_enabled() ) ),
				) );
			}
			return array( 'items' => $items, 'has_next' => $has_next );
		}

		/**
		 * Builds a bounded display projection from Cloud-owned Site Knowledge quota truth.
		 *
		 * @param array<string,mixed> $summary Normalized Cloud status summary.
		 * @return array<string,mixed>
		 */
		public static function build( array $summary ): array {
			$state = sanitize_key( (string) ( $summary['state'] ?? 'not_refreshed' ) );
			$labels = array(
				'not_refreshed' => __( 'Loading Site Knowledge usage…', 'npcink-cloud-addon' ),
				'unverified' => __( 'Verify the Cloud connection before reading Site Knowledge usage.', 'npcink-cloud-addon' ),
				'disabled' => __( 'Enable Site Knowledge delivery before reading Cloud index usage.', 'npcink-cloud-addon' ),
				'refreshing' => __( 'A Site Knowledge usage refresh is already running. Wait briefly, then retry.', 'npcink-cloud-addon' ),
				'not_returned' => __( 'Cloud did not return complete Site Knowledge usage. Check this site in Cloud and report the validation time.', 'npcink-cloud-addon' ),
			);
			$initial_label = $labels[ $state ] ?? __( 'Site Knowledge usage could not be read. Check the Cloud connection and this site in Cloud before retrying.', 'npcink-cloud-addon' );
			$code = (string) ( $summary['error_code'] ?? '' );
			$projection = array(
				'available' => false,
				'state' => $state,
				'label' => $initial_label,
				'value_label' => $initial_label,
				'error_code' => preg_match( '/^[a-z][a-z0-9_.-]{0,95}$/D', $code ) ? $code : '',
				'status_label' => '',
				'tooltip' => '',
				'percent' => null,
				'severity' => 'ok',
				'retrieval_acceptance' => self::build_retrieval_acceptance( array() ),
				'details' => array(
					'chunks' => array( 'available' => false, 'label' => __( 'Indexed chunks', 'npcink-cloud-addon' ), 'value' => '' ),
					'sync' => array( 'available' => false, 'label' => __( 'Per-sync limit', 'npcink-cloud-addon' ), 'value' => '' ),
					'truncated' => array( 'available' => false, 'label' => __( 'Truncated documents', 'npcink-cloud-addon' ), 'value' => '' ),
					'skipped' => array( 'available' => false, 'label' => __( 'Skipped documents', 'npcink-cloud-addon' ), 'value' => '' ),
					'lastSync' => array( 'available' => false, 'label' => __( 'Last Cloud sync', 'npcink-cloud-addon' ), 'value' => '' ),
				),
			);

			if ( empty( $summary['available'] ) || absint( $summary['max_documents'] ?? 0 ) < 1 ) {
				return $projection;
			}

			$indexed = absint( $summary['indexed_documents'] ?? 0 );
			$limit = absint( $summary['max_documents'] ?? 0 );
			$remaining = min( $limit, absint( $summary['remaining_documents'] ?? max( 0, $limit - $indexed ) ) );
			$used_percent = min( 100, absint( $summary['document_percent'] ?? 0 ) );
			$remaining_percent = (int) round( max( 0, min( 100, ( $remaining / $limit ) * 100 ) ) );
			$warning_ratio = is_numeric( $summary['warning_ratio'] ?? null ) ? (float) $summary['warning_ratio'] : 0.85;
			$quota_status = sanitize_key( (string) ( $summary['quota_status'] ?? '' ) );
			$severity = 'limited' === $quota_status || $indexed >= $limit
				? 'error'
				: ( 'near_limit' === $quota_status || ( $used_percent / 100 ) >= $warning_ratio ? 'warning' : 'ok' );

			$projection['available'] = true;
			$projection['value_label'] = self::format_number( $remaining ) . ' / ' . self::format_number( $limit );
			$projection['status_label'] = '';
			$projection['label'] = $projection['value_label'];
			$projection['tooltip'] = sprintf(
				/* translators: 1: indexed documents, 2: remaining documents, 3: document limit. */
				__( 'Indexed %1$s documents; remaining %2$s documents; limit %3$s documents.', 'npcink-cloud-addon' ),
				self::format_number( $indexed ),
				self::format_number( $remaining ),
				self::format_number( $limit )
			);
			$projection['percent'] = $remaining_percent;
			$projection['severity'] = $severity;
			$projection['retrieval_acceptance'] = self::build_retrieval_acceptance(
				is_array( $summary['retrieval_acceptance'] ?? null ) ? $summary['retrieval_acceptance'] : array()
			);

			$indexed_chunks = absint( $summary['indexed_chunks'] ?? 0 );
			$max_chunks = absint( $summary['max_chunks'] ?? 0 );
			if ( $max_chunks > 0 ) {
				$projection['details']['chunks']['available'] = true;
				$projection['details']['chunks']['value'] = sprintf(
					/* translators: 1: indexed chunks, 2: chunk limit. */
					__( '%1$s / %2$s', 'npcink-cloud-addon' ),
					self::format_number( $indexed_chunks ),
					self::format_number( $max_chunks )
				);
			}

			$max_sync_documents = absint( $summary['max_sync_documents'] ?? 0 );
			$max_sync_chunks = absint( $summary['max_sync_chunks'] ?? 0 );
			if ( $max_sync_documents > 0 || $max_sync_chunks > 0 ) {
				$projection['details']['sync']['available'] = true;
				$projection['details']['sync']['value'] = sprintf(
					/* translators: 1: per-sync document limit, 2: per-sync chunk limit. */
					__( '%1$s documents / %2$s chunks', 'npcink-cloud-addon' ),
					self::format_number( $max_sync_documents ),
					self::format_number( $max_sync_chunks )
				);
			}

			$projection['details']['truncated']['available'] = true;
			$projection['details']['truncated']['value'] = self::format_number( absint( $summary['truncated_documents'] ?? 0 ) );
			$projection['details']['skipped']['available'] = true;
			$projection['details']['skipped']['value'] = sprintf(
				/* translators: 1: skipped documents, 2: documents skipped due to quota. */
				__( '%1$s skipped / %2$s due to quota', 'npcink-cloud-addon' ),
				self::format_number( absint( $summary['skipped_documents'] ?? 0 ) ),
				self::format_number( absint( $summary['skipped_due_to_quota'] ?? 0 ) )
			);

			$last_sync_at = trim( (string) ( $summary['last_sync_at'] ?? '' ) );
			if ( '' !== $last_sync_at ) {
				$projection['details']['lastSync']['available'] = true;
				$projection['details']['lastSync']['value'] = self::format_datetime( $last_sync_at );
			}

			return $projection;
		}

		/**
		 * Builds a bounded automatic retrieval-validation projection.
		 *
		 * @param array<string,mixed> $acceptance Cloud acceptance status.
		 * @return array<string,mixed>
		 */
		private static function build_retrieval_acceptance( array $acceptance ): array {
			$status = sanitize_key( (string) ( $acceptance['status'] ?? 'pending' ) );
			$labels = array(
				'passed' => __( 'Passed automatically', 'npcink-cloud-addon' ),
				'no_hit' => __( 'Expected document was not matched', 'npcink-cloud-addon' ),
				'failed' => __( 'Automatic retrieval failed', 'npcink-cloud-addon' ),
				'not_applicable' => __( 'No public document is available for validation', 'npcink-cloud-addon' ),
				'pending' => __( 'Waiting for automatic validation', 'npcink-cloud-addon' ),
			);
			if ( ! isset( $labels[ $status ] ) ) {
				$status = 'pending';
			}
			$verified_at = trim( (string) ( $acceptance['verified_at'] ?? '' ) );

			return array(
				'status' => $status,
				'label' => $labels[ $status ],
				'verified_at' => $verified_at,
				'verified_label' => '' !== $verified_at
					/* translators: %s: formatted date and time of the last Site Knowledge verification. */
					? sprintf( __( 'Last verified: %s', 'npcink-cloud-addon' ), self::format_datetime( $verified_at ) )
					: '',
			);
		}

		/**
		 * Formats a bounded quota number.
		 *
		 * @param mixed $value Numeric projection value.
		 * @return string
		 */
		private static function format_number( $value ): string {
			$number = is_numeric( $value ) ? (float) $value : 0.0;
			return function_exists( 'number_format_i18n' )
				? number_format_i18n( $number, floor( $number ) === $number ? 0 : 2 )
				: number_format( $number, floor( $number ) === $number ? 0 : 2, '.', ',' );
		}

		/**
		 * Formats a Cloud UTC timestamp in the WordPress site timezone.
		 *
		 * @param string $value Cloud timestamp.
		 * @return string
		 */
		private static function format_datetime( string $value ): string {
			$has_timezone = (bool) preg_match( '/(?:Z|UTC|[+-]\d{2}:?\d{2})$/i', $value );
			$timestamp = strtotime( $has_timezone ? $value : $value . ' UTC' );
			if ( false === $timestamp ) {
				return $value;
			}
			if ( function_exists( 'wp_date' ) ) {
				return wp_date( self::DATETIME_DISPLAY_FORMAT, $timestamp );
			}
			if ( function_exists( 'date_i18n' ) ) {
				return date_i18n( self::DATETIME_DISPLAY_FORMAT, $timestamp, true );
			}

			return gmdate( self::DATETIME_DISPLAY_FORMAT, $timestamp );
		}
	}
}
