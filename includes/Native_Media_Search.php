<?php
/** Read-only description search on the Media Library screen. @package Npcink_Cloud_Addon\Search */
namespace Npcink_Cloud_Addon\Search;

use Npcink_Cloud_Native_Media_Transport as Transport;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/Native_Search_List.php';

final class Native_Media_Search {
	use Native_Search_List;

	private const SCREEN = 'upload';

	private const LIMIT  = 10;
	private const ACTION = 'npcink_cloud_native_media_search';

	public function register_hooks(): void {
		add_action( 'pre_get_posts', array( $this, 'filter_list' ), 99 );
		add_filter( 'screen_settings', array( $this, 'screen_settings' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'ajax' ) );
	}

	/** @phpstan-impure Authorization may change during the transport call. */
	private function allowed(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'upload_files' )
			&& is_callable( array( Transport::class, 'available' ) ) && is_callable( array( Transport::class, 'search' ) )
			&& Transport::available();
	}

	/** Use the existing WordPress per-user screen preferences, not a site option. */
	public function screen_settings( string $html, \WP_Screen $screen ): string {
		if ( self::SCREEN !== $screen->id || ! $this->allowed() ) {
			return $html;
		}
		return $html . sprintf(
			'<fieldset><legend>%1$s</legend><label><input type="checkbox" id="npcink-media-default" %2$s /> %3$s</label> <span class="description">%4$s</span></fieldset>',
			esc_html__( 'Search', 'npcink-cloud-addon' ),
			checked( '1', get_user_setting( 'npcinkMediaDesc', '0' ), false ),
			esc_html__( 'Find by description', 'npcink-cloud-addon' ),
			esc_html__( 'Cloud searches indexed images. Do not enter private information.', 'npcink-cloud-addon' )
		);
	}

	public function enqueue( string $hook ): void {
		if ( 'upload.php' !== $hook || self::SCREEN !== ( get_current_screen()->id ?? '' ) || ! $this->allowed() ) {
			return;
		}
		$css = 'assets/native-media-search.css';
		wp_enqueue_style( self::ACTION, plugins_url( $css, NPCINK_CLOUD_ADDON_FILE ), array(), NPCINK_CLOUD_ADDON_VERSION );
		$file = 'assets/native-description-search.js';
		wp_enqueue_script( self::ACTION, plugins_url( $file, NPCINK_CLOUD_ADDON_FILE ), array( 'utils' ), NPCINK_CLOUD_ADDON_VERSION, true );
		wp_localize_script(
			self::ACTION,
			'npcinkMediaSearch',
			array(
				'action'             => self::ACTION,
				'managed'            => $this->managed_search(),
				'defaultDescription' => '1' === get_user_setting( 'npcinkMediaDesc', '0' ) ? '1' : '0',
				'nonce'              => wp_create_nonce( self::ACTION ),
				'label'              => __( 'Search', 'npcink-cloud-addon' ),
				'keywords'           => __( 'Keywords', 'npcink-cloud-addon' ),
				'describe'           => __( 'Find by description', 'npcink-cloud-addon' ),
				'waiting'            => __( 'Still searching…', 'npcink-cloud-addon' ),
				'cancel'             => __( 'Stop waiting', 'npcink-cloud-addon' ),
				'failed'             => __( 'Request failed.', 'npcink-cloud-addon' ),
				'working'            => __( 'Searching', 'npcink-cloud-addon' ),
				'notice'             => __( 'Smart search · Cloud may charge', 'npcink-cloud-addon' ),
				'hint'               => __( 'Cloud searches indexed images. Do not enter private information.', 'npcink-cloud-addon' ),
				'busy'               => __( 'Finding similar images…', 'npcink-cloud-addon' ),
				'error'              => __( 'Description search is unavailable. Try again later or use keyword search.', 'npcink-cloud-addon' ),
				'blocked'            => __( 'Check the description for credentials or excessive length. Nothing was sent to Cloud.', 'npcink-cloud-addon' ),
			)
		);
	}

	public function ajax(): void {
		if ( ! $this->allowed() || ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		// A stale client could mix unverified keyword hits back into the managed result.
		if ( $this->managed_search() !== ( '1' === ( $_POST['managed'] ?? '' ) ) ) {
			wp_send_json_error( null, 503 );
		}
		$raw = isset( $_POST['query'] ) && is_string( $_POST['query'] ) ? wp_unslash( $_POST['query'] ) : '';
		$rows = $this->description_ids( $raw );
		if ( $rows instanceof \WP_Error ) {
			wp_send_json_error( null, $rows->get_error_data()['status'] );
		}
		wp_send_json_success( $rows );
	}

	/** Recheck after a consumer has loaded local metadata or existing visual evidence. */
	public function can_return( array $ids ): bool {
		if ( ! $this->allowed() ) {
			return false;
		}
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || ! $this->visible( $id ) ) {
				return false;
			}
		}
		if ( $this->managed_search() ) {
			$failed  = false;
			$visible = Transport::managed_list_ids( $ids, $failed );
			return ! $failed && $visible === $ids && $this->allowed();
		}
		return true;
	}

	/** Only the description crosses the boundary. Consumers authorize their own entry separately. */
	public function description_ids( string $raw ): array|\WP_Error {
		$env = wp_get_environment_type();
		if ( ( 'production' !== $env && ! ( in_array( $env, array( 'local', 'development' ), true )
			&& defined( 'NPCINK_TOOLBOX_NATIVE_MEDIA_PILOT' ) && true === NPCINK_TOOLBOX_NATIVE_MEDIA_PILOT ) ) || ! $this->allowed() ) {
			return new \WP_Error( 'media_search_denied', '', array( 'status' => 403 ) );
		}
		if ( strlen( $raw ) > 800 || ! preg_match( '/^.{1,200}$/uD', $raw ) ) {
			return new \WP_Error( 'invalid_description', '', array( 'status' => 422 ) );
		}
		$query = sanitize_text_field( $raw );
		foreach ( array_unique( array( $raw, $query ) ) as $text ) {
			if ( '' === $text || self::unsafe_query( $text ) ) {
				return new \WP_Error( 'invalid_description', '', array( 'status' => 422 ) );
			}
		}
		return $this->validated_ids( Transport::search( $query ) );
	}

	/** Check the response shape before filtering inaccessible attachments. */
	private function validated_ids( mixed $ids ): array|\WP_Error {
		if ( ! is_array( $ids ) || array_values( $ids ) !== $ids || count( $ids ) > self::LIMIT || ! $this->allowed() ) {
			return new \WP_Error( 'media_search_unavailable', '', array( 'status' => 503 ) );
		}
		$rows = array();
		$seen = array();
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				return new \WP_Error( 'media_search_unavailable', '', array( 'status' => 503 ) );
			}
			$seen[ $id ] = true;
			if ( $this->visible( $id ) ) {
				$rows[] = $id;
			}
		}
		return $rows;
	}

	private function managed_search(): bool {
		return is_callable( array( Transport::class, 'managed_list_ids' ) )
			&& is_callable( array( Transport::class, 'managed' ) ) && Transport::managed();
	}

	/** The URL is untrusted. Intersect once per list, preserving search order. */
	private function permitted_list_ids( array $ids ): array {
		if ( ! $this->managed_search() ) {
			return $ids;
		}
		$failed  = false;
		$visible = Transport::managed_list_ids( $ids, $failed );
		if ( $failed ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'Description search is unavailable. Try again later or use keyword search.', 'npcink-cloud-addon' ) . '</p></div>';
				}
			);
			return array();
		}
		return array_intersect( $ids, $visible );
	}

	private function visible( int $id ): bool {
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type || 'inherit' !== $post->post_status || '' !== $post->post_password
			|| ! current_user_can( 'read_post', $id ) || ! current_user_can( 'edit_post', $id ) || ! wp_attachment_is_image( $id ) ) {
			return false;
		}
		// Managed search already verified actual public use, not just the upload parent.
		if ( $post->post_parent && ! $this->managed_search() ) {
			$parent = get_post( $post->post_parent );
			if ( ! $parent || '' !== $parent->post_password || ! current_user_can( 'read_post', $parent->ID ) ) {
				return false;
			}
			if ( 'publish' === $parent->post_status ? ! is_post_publicly_viewable( $parent ) :
				( 'post' !== $parent->post_type || ! in_array( $parent->post_status, array( 'draft', 'pending', 'future' ), true ) || ! current_user_can( 'edit_post', $parent->ID ) ) ) {
				return false;
			}
		}
		return true;
	}
}
