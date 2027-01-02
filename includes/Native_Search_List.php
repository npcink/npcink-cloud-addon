<?php
/** Limit a native admin list to locally permitted IDs, never a new content query. */
namespace Npcink_Cloud_Addon\Search;

defined( 'ABSPATH' ) || exit;

trait Native_Search_List {
	/** Block credentials before sending either raw or sanitized search text. */
	private static function unsafe_query( string $text ): bool {
		$decoded = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		foreach ( array(
			'~(?<![A-Za-z0-9_-])(?:sk-(?:proj-|svcacct-)[A-Za-z0-9_-]{30,256}|sk_live_[A-Za-z0-9]{24,256})(?![A-Za-z0-9_-])~',
			'~(?<![A-Za-z0-9_-])(?:gh[pousr]_[A-Za-z0-9]{36}|github_pat_[A-Za-z0-9_]{60,128}|xox[baprs]-[0-9]{8,}-[A-Za-z0-9-]{12,200})(?![A-Za-z0-9_-])~',
			'~(-----BEGIN (?:[A-Z0-9]+ )?PRIVATE KEY-----)~',
			'~(?:^|[^A-Za-z0-9+.-])(?:postgres(?:ql)?|mysql|mongodb(?:\+srv)?|redis(?:s)?|amqps?|mssql)://[^\s:@<>"\']{0,128}:([^\s@<>"\'/]{1,256})@[^\s/<>"\']+~i',
			'~(?<![A-Za-z0-9_.-])(?:password|passwd|api[_-]?key|(?:access[_-]?)?token|(?:client[_-]?)?secret)["\']?[ \t]*[:=][ \t]*["\']?(?!your[_-]|replace[_-]|placeholder|example["\'\s,;]|changeme(?:[^A-Za-z0-9_-]|$))([A-Za-z0-9_!%+./@\~-]{6,128})(?![A-Za-z0-9_!%+./@\~-])~i',
			'#\b(?:[sp]k-[a-z0-9_.-]{10,}|bearer\s+[a-z0-9._~+/-]{10,}=*)#i',
		) as $pattern ) {
			if ( 0 !== preg_match( $pattern, $text ) || 0 !== preg_match( $pattern, $decoded ) ) {
				return true;
			}
		}
		return false;
	}

	private function permitted_list_ids( array $ids ): array {
		return $ids;
	}

	/** A bookmarked result is not proof of permission, even on a development site. */
	public function filter_list( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query()
			|| ! function_exists( 'get_current_screen' ) || self::SCREEN !== ( get_current_screen()->id ?? '' ) ) {
			return;
		}
		$raw = filter_input( INPUT_GET, 'npcink_matches', FILTER_SANITIZE_FULL_SPECIAL_CHARS );
		if ( null === $raw ) {
			return;
		}
		$ids = array();
		if ( is_string( $raw ) && strlen( $raw ) <= 210 && preg_match( '/^[1-9][0-9]{0,18}(?:,[1-9][0-9]{0,18})*$/D', $raw ) && $this->allowed() ) {
			$parts = explode( ',', $raw );
			if ( count( $parts ) <= self::LIMIT ) {
				foreach ( $parts as $part ) {
					$id = (int) $part;
					if ( (string) $id === $part && $this->visible( $id ) ) {
						$ids[ $id ] = $id;
					}
				}
			}
		}
		$include = $query->get( 'post__in' );
		if ( $include ) {
			$ids = array_intersect( $ids, wp_parse_id_list( $include ) );
		}
		$ids = array_diff( $ids, wp_parse_id_list( $query->get( 'post__not_in' ) ) );
		if ( $ids ) {
			$ids = $this->permitted_list_ids( array_values( $ids ) );
		}
		// An empty post__in would display the entire library.
		$query->set( 'post__in', $ids ? array_values( $ids ) : array( 0 ) );
	}
}
