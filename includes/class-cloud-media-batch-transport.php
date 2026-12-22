<?php
/**
 * Server-side connector for the bounded Cloud pilot. No local run state.
 *
 * @package NpcinkCloudAddon
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Npcink_Cloud_Media_Batch_Transport {
	private const KIND = 'media_preview_batch';
	private const RESULT = 'media_preview_batch_result.v1';
	private const RUN_ID = '/\Arun_[0-9a-f]{32}\z/';

	public static function is_enabled(): bool {
		return defined( 'NPCINK_CLOUD_ADDON_MEDIA_PREVIEW_BATCH_PILOT' )
			&& true === NPCINK_CLOUD_ADDON_MEDIA_PREVIEW_BATCH_PILOT
			&& function_exists( 'wp_get_environment_type' )
			&& in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/**
	 * Upload one already-authorized JPEG/PNG. Finish all uploads before submit().
	 *
	 * @param array<string,mixed> $file Exact contents, filename and mime_type.
	 * @return array{artifact_id:string,sha256:string}|WP_Error
	 */
	public static function upload_source( array $file, string $upload_key, string $trace_id = '' ) {
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		if ( ! self::valid_key( $upload_key ) || ! in_array( $file['mime_type'] ?? null, array( 'image/jpeg', 'image/png' ), true ) ) {
			return self::invalid_request();
		}
		$artifact = $client->upload_media_artifact( $file, $trace_id, $upload_key );
		return is_wp_error( $artifact ) ? $artifact : array(
			'artifact_id' => (string) $artifact['artifact_id'],
			'sha256'      => (string) $artifact['checksum'],
		);
	}

	/**
	 * Explicitly submit one to five ordered source references using the caller's durable key.
	 *
	 * @param array<mixed> $sources Ordered references from upload_source().
	 * @return array<string,mixed>|WP_Error
	 */
	public static function submit( array $sources, string $key, int $quality = 82, string $trace_id = '' ) {
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		if ( ! self::valid_key( $key ) || ! self::valid_list( $sources ) || $quality < 1 || $quality > 100 ) {
			return self::invalid_request();
		}
		$artifact_ids = array();
		foreach ( $sources as $source ) {
			if ( ! is_array( $source ) || 2 !== count( $source ) || ! is_string( $source['artifact_id'] ?? null ) || ! is_string( $source['sha256'] ?? null )
				|| 1 !== preg_match( '/\Aart_[0-9a-f]{32}\z/', $source['artifact_id'] ) || 1 !== preg_match( '/\Asha256:[0-9a-f]{64}\z/', $source['sha256'] ) ) {
				return self::invalid_request();
			}
			$artifact_ids[] = $source['artifact_id'];
		}
		if ( count( array_unique( $artifact_ids ) ) !== count( $sources ) ) {
			return self::invalid_request();
		}
		return self::receipt( $client->request_media_batch_admission( array( 'sources' => $sources, 'quality' => $quality ), $key, $trace_id ), '', count( $sources ) );
	}

	/** @return array<string,mixed>|WP_Error */
	public static function status( string $run_id, string $trace_id = '' ) {
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		if ( 1 !== preg_match( self::RUN_ID, $run_id ) ) {
			return self::invalid_request();
		}
		return self::receipt( $client->request_media_batch_status( $run_id, $trace_id ), $run_id );
	}

	/**
	 * Read only, even on 404 or a lost submit response.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	public static function recover( string $key, string $trace_id = '' ) {
		$client = self::client();
		if ( is_wp_error( $client ) ) {
			return $client;
		}
		if ( ! self::valid_key( $key ) ) {
			return self::invalid_request();
		}
		$response = $client->get_run_by_idempotency( $key, $trace_id );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = $response['data'] ?? null;
		if ( ! is_array( $data ) || self::KIND !== ( $data['execution_kind'] ?? null )
			|| $key !== ( $data['idempotency_key'] ?? null ) || ! self::valid_run_id( $data['run_id'] ?? null ) ) {
			return self::invalid_response();
		}
		$status = $client->request_media_batch_status( $data['run_id'], $trace_id );
		// The key already resolved. A missing status is not a missing submission.
		if ( is_wp_error( $status ) && 404 === ( $status->get_error_data()['cloud_http_status'] ?? null ) ) {
			return new WP_Error( 'cloud_media_batch_status_unavailable', '', array( 'status' => 502 ) );
		}
		return self::receipt( $status, $data['run_id'] );
	}

	/** @return Npcink_Cloud_Runtime_Client|WP_Error */
	private static function client() {
		return self::is_enabled() ? Npcink_Cloud_Media_Derivative_Transport::verified_client()
			: new WP_Error( 'cloud_media_batch_pilot_disabled', '', array( 'status' => 409 ) );
	}

	private static function valid_key( string $key ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9._:-]{1,128}\z/', $key ) && ! in_array( $key, array( '.', '..' ), true );
	}

	/**
	 * @param mixed $run_id Cloud run identifier.
	 * @phpstan-assert-if-true string $run_id
	 */
	private static function valid_run_id( $run_id ): bool {
		return is_string( $run_id ) && 1 === preg_match( self::RUN_ID, $run_id );
	}

	private static function valid_list( $items ): bool {
		return is_array( $items ) && ! empty( $items ) && count( $items ) <= 5 && array_values( $items ) === $items;
	}

	/**
	 * @param array<string,mixed>|WP_Error $response Cloud response.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function receipt( $response, string $expected_run_id = '', ?int $expected_count = null ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = $response['data'] ?? null;
		if ( ! is_array( $data ) || self::RESULT !== ( $data['contract_version'] ?? null ) || ! self::valid_run_id( $data['run_id'] ?? null )
			|| ( '' !== $expected_run_id && $expected_run_id !== $data['run_id'] ) || ! self::valid_list( $data['items'] ?? null )
			|| ( null !== $expected_count && count( $data['items'] ) !== $expected_count )
			|| ! is_array( $data['counts'] ?? null ) || 4 !== count( $data['counts'] )
			|| ! is_bool( $data['idempotent_replay'] ?? null ) ) {
			return self::invalid_response();
		}
		$counts = array( 'queued' => 0, 'running' => 0, 'succeeded' => 0, 'failed' => 0 );
		$items = array();
		foreach ( $data['items'] as $index => $item ) {
			if ( ! is_array( $item ) || $index + 1 !== ( $item['position'] ?? null ) || ! is_string( $item['status'] ?? null ) || ! isset( $counts[ $item['status'] ] ) ) {
				return self::invalid_response();
			}
			$item_status = $item['status'];
			++$counts[ $item_status ];
			$view = array( 'position' => $index + 1, 'status' => $item_status, 'artifact_available' => false );
			if ( 'succeeded' === $item_status ) {
				if ( ! is_bool( $item['artifact_available'] ?? null ) ) {
					return self::invalid_response();
				}
				if ( $item['artifact_available'] ) {
					$artifact = Npcink_Cloud_Media_Artifact_Verification::artifact_from_cloud_result( array( 'data' => array( 'result' => $item['result'] ?? null ) ) );
					if ( ! is_wp_error( $artifact ) && 'webp' === $artifact['format'] ) {
						$view['artifact_available'] = true;
						$view['artifact'] = array_intersect_key( $artifact, array_flip( array( 'artifact_id', 'checksum', 'expires_at', 'mime_type', 'format', 'filesize_bytes', 'width', 'height' ) ) );
						// Server-side handoff only; dialogue REST responses project display facts.
						$view['derivative_artifact'] = Npcink_Cloud_Media_Artifact_Verification::local_proposal_artifact( $artifact );
					} elseif ( ! is_wp_error( $artifact ) || 'cloud_media_derivative_artifact_expired' !== $artifact->get_error_code() ) {
						return self::invalid_response();
					}
				}
			} elseif ( 'failed' === $item_status && is_string( $item['error_code'] ?? null ) && 1 === preg_match( '/\A[a-z0-9_.-]{1,128}\z/', $item['error_code'] ) ) {
				$view['error_code'] = $item['error_code'];
			}
			$items[] = $view;
		}
		foreach ( $counts as $state => $count ) {
			if ( $count !== ( $data['counts'][ $state ] ?? null ) ) {
				return self::invalid_response();
			}
		}
		$pending = $counts['queued'] + $counts['running'] > 0;
		$outcome = $pending ? 'pending' : ( 0 === $counts['succeeded'] ? 'failed' : ( 0 === $counts['failed'] ? 'complete' : 'partial_success' ) );
		$allowed_statuses = $pending ? array( 'queued', 'running' ) : array( 'failed' === $outcome ? 'failed' : 'succeeded' );
		if ( $outcome !== ( $data['outcome'] ?? null ) || ! in_array( $data['status'] ?? null, $allowed_statuses, true ) ) {
			return self::invalid_response();
		}
		return array(
			'contract_version'  => self::RESULT,
			'run_id'            => $data['run_id'],
			'status'            => $data['status'],
			'outcome'           => $outcome,
			'idempotent_replay' => $data['idempotent_replay'],
			'counts'            => $counts,
			'items'             => $items,
		);
	}

	private static function invalid_request(): WP_Error {
		return new WP_Error( 'cloud_media_batch_request_invalid', '', array( 'status' => 400 ) );
	}

	private static function invalid_response(): WP_Error {
		return new WP_Error( 'cloud_media_batch_response_invalid', '', array( 'status' => 502 ) );
	}
}
