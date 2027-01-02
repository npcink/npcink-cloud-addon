<?php
/** Development bridge, offline by default. Cloud owns the task; never persist results or prompts. */
declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

final class Npcink_Cloud_Managed_Agent {
	private static ?string $browser = null;
	private static ?WP_REST_Request $request = null;

	/** Bind the displayed terms and local continuation to this login. Cloud checks the stable actor. */
	private static function browser_scope(): string {
		if ( 'development' !== wp_get_environment_type() || ! current_user_can( 'manage_options' )
			|| get_current_user_id() < 1 || '' === wp_get_session_token()
			|| ! Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled() ) {
			return '';
		}
		return hash_hmac( 'sha256', 'daily:v4:' . self::identity() . ':' . wp_get_session_token(), wp_salt() );
	}

	public static function browser_page(): void {
		global $plugin_page;
		if ( 'npcink-toolbox' === $plugin_page ) {
			self::activate_browser();
		}
	}

	private static function activate_browser(): void {
		if ( defined( 'NPCINK_MANAGED_AGENT_PILOT' ) || defined( 'NPCINK_MANAGED_AGENT_HTTP_GRANT' )
			|| ! is_callable( array( 'Npcink_Toolbox\\Smart_Ask_Managed_Agent', 'notice_action' ) ) ) {
			return;
		}
		$scope = self::browser_scope();
		if ( '' !== $scope ) {
			self::$browser = $scope;
			define( 'NPCINK_MANAGED_AGENT_PILOT', true );
			define( 'NPCINK_MANAGED_AGENT_HTTP_GRANT', $scope );
		}
	}

	public static function browser_end( $response ) {
		self::$request = null;
		return $response;
	}

	public static function browser_request( $response, $request, $route, $handler ) {
		self::$request = null;
		$callback = $handler['callback'] ?? null;
		if ( null === $response && is_array( $callback ) && is_a( $callback[0] ?? null, 'Npcink_Toolbox\\Rest_Controller' )
			&& 'smart_ask' === ( $callback[1] ?? null ) && 'POST' === $request->get_method() && '/npcink-toolbox/v1/smart-ask' === $request->get_route() ) {
			$input = $request->get_json_params();
			if ( ! is_array( $input ) || ( ! array_key_exists( 'ask_notice', $input ) && ! array_key_exists( 'agent_receipt', $input ) ) ) {
				return $response;
			}
			self::activate_browser();
			if ( null !== self::$browser ) {
				self::$request = $request;
			}
		}
		return $response;
	}

	private static function identity(): string {
		$scope = Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope();
		return hash_hmac( 'sha256', "managed-agent:$scope:" . get_current_blog_id() . ':' . get_current_user_id(), wp_salt() );
	}

	/** @phpstan-impure Recheck identity, connection and consent across each external call. */
	private static function actor(): string {
		if ( ! defined( 'NPCINK_MANAGED_AGENT_PILOT' ) || true !== NPCINK_MANAGED_AGENT_PILOT
			|| ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			|| get_current_user_id() < 1 || ! current_user_can( 'manage_options' )
			|| ! Npcink_Cloud_Addon_Settings::is_site_knowledge_delivery_enabled() ) {
			return '';
		}
		if ( null !== self::$browser ) {
			return null !== self::$request && self::browser_scope() === self::$browser ? hash_hmac( 'sha256', 'daily-actor:v4:' . self::identity(), wp_salt() ) : '';
		}
		return 'cli' === PHP_SAPI ? self::identity() : '';
	}

	/** @phpstan-impure Recheck the active REST request before paid classification or start. */
	public static function can_classify(): bool {
		if ( null === self::$browser || '' === self::actor() ) {
			return false;
		}
		$proof = self::$request?->get_json_params()['ask_notice'] ?? null;
		$fee = array( 'Npcink_Toolbox\\Smart_Ask_Managed_Agent', 'notice_action' );
		$terms = is_callable( $fee ) ? $fee() : '';
		return is_string( $proof ) && '' !== $terms && (bool) wp_verify_nonce( $proof, $terms );
	}

	private static ?array $outgoing = null;

	private static function send_once( callable $send, array $body, ?string $search_key = null ) {
		if ( null !== self::$outgoing ) {
			return new WP_Error( 'managed_agent_busy' );
		}
		self::$outgoing = array(
			'path' => null === $search_key ? '/v1/runtime/managed-agent' : '/v1/runtime/execute',
			'body' => wp_json_encode( $body ),
			'key'  => $search_key,
		);
		try {
			return $send( $body );
		} finally {
			self::$outgoing = null;
		}
	}

	public static function step( $request, callable $send ) {
		$actor = self::actor();
		if ( '' === $actor ) {
			return new WP_Error( 'managed_agent_denied', '', array( 'not_started' => true ) );
		}
		$id = $request['task_id'] ?? null;
		$action = $request['action'] ?? null;
		if ( ! is_array( $request ) || ! is_string( $id ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $id )
			|| ! in_array( $action, array( 'start', 'poll' ), true )
			|| ( 'start' === $action ? ( 3 !== count( $request ) || ! is_string( $request['task'] ?? null ) || '' === trim( $request['task'] ) ) : 2 !== count( $request ) ) ) {
			return new WP_Error( 'managed_agent_invalid' );
		}
		if ( null !== self::$browser && 'start' === $action ) {
			$bridge = Npcink_Cloud_Site_Knowledge_Change_Bridge::class;
			$runtime = Npcink_Cloud_Site_Knowledge_Runtime_Bridge::class;
			$denied = new WP_Error( 'managed_agent_denied', '', array( 'not_started' => true ) );
			if ( ! self::can_classify() || ! $bridge::managed_article_environment() ) { return $denied; }
			// Check before creating a remote task. Never reconcile delivery on a question.
			$status = $runtime::get_cached_status_summary();
			if ( in_array( $status['state'], array( 'not_refreshed', 'stale' ), true ) ) {
				$status = $runtime::refresh_status_summary( true );
			}
			if ( 'cached' !== $status['state'] || true !== ( $status['article_search'] ?? false )
				|| $actor !== self::actor() || ! self::can_classify() || ! $bridge::managed_article_environment() ) { return $denied; }
		}
		$key = 'npcink_ma_' . $id;
		$lock = $key . '_lock';
		if ( ! add_option( $lock, 1, '', false ) ) {
			return new WP_Error( 'managed_agent_busy' );
		}
		$grant = defined( 'NPCINK_MANAGED_AGENT_HTTP_GRANT' ) ? NPCINK_MANAGED_AGENT_HTTP_GRANT : null;
		$guard = static function ( $pre, $args = array(), $url = '' ) use ( $actor, $grant ) {
			if ( false !== $pre ) {
				return $pre;
			}
			if ( null !== $grant && self::actor() === $actor && 0 === ( $args['redirection'] ?? null ) ) {
				$base = Npcink_Cloud_Addon_Settings::get_settings()['base_url'];
				// Legacy CLI fixtures may reach only the isolated loopback test server.
				if ( null === self::$browser && ! preg_match( '~^http://127\.0\.0\.1:[0-9]{4,5}$~D', $base ) ) {
					return new WP_Error( 'managed_agent_offline' );
				}
				if ( 'POST' === ( $args['method'] ?? '' ) && ! empty( $args['headers']['X-Npcink-Signature'] )
					&& null !== self::$outgoing && $url === $base . self::$outgoing['path']
					&& is_string( self::$outgoing['body'] ) && self::$outgoing['body'] === ( $args['body'] ?? null )
					&& ( null === self::$outgoing['key'] || self::$outgoing['key'] === ( $args['headers']['Idempotency-Key'] ?? null ) ) ) {
					self::$outgoing = null;
					return false;
				}
				if ( 'GET' === ( $args['method'] ?? '' ) && empty( $args['cookies'] ) && ! empty( $args['reject_unsafe_urls'] )
					&& null !== self::$reading && $url === self::$reading ) {
					return false;
				}
			}
			return new WP_Error( 'managed_agent_offline' );
		};
		add_filter( 'pre_http_request', $guard, PHP_INT_MAX, 3 );
		try {
			$state = get_transient( $key );
			if ( 'start' === $action && false === $state ) {
				if ( null === self::$browser && null !== $grant && hash( 'sha256', $actor . ':' . $request['task'] ) !== $grant ) {
					return new WP_Error( 'managed_agent_denied', '', array( 'not_started' => true ) );
				}
				$state = array( 'grant' => $grant, 'actor' => $actor, 'hits' => array(), 'seen' => array() );
				$supports = array( 'Npcink_Abilities_Toolkit\Packages\Read_Definitions\Smart_Ask_Projection', 'supports_article_markdown' );
				if ( ( null !== self::$browser || self::offline_reader() )
					&& is_callable( $supports ) && $supports() ) {
					$state['reader'] = self::can_query_public_content() ? 'markdown.v4' : ( self::can_list_recent_posts() ? 'markdown.v2' : 'markdown.v1' );
				}
				if ( ! set_transient( $key, $state, 900 ) ) {
					return new WP_Error( 'managed_agent_storage' );
				}
			} elseif ( 'poll' !== $action || ( $state['grant'] ?? null ) !== $grant || ( $state['actor'] ?? null ) !== $actor ) {
				return new WP_Error( 'managed_agent_session' );
			}
			if ( in_array( $state['reader'] ?? null, array( 'markdown.v3', 'markdown.v4' ), true ) && ! self::catalog_available() ) {
				return new WP_Error( 'managed_agent_denied' );
			}
			if ( 'start' === $action && isset( $state['reader'] ) ) { $request['reader'] = $state['reader']; }
			$request['actor'] = $actor;
			$data = self::exchange( $send, $request );
			if ( is_wp_error( $data ) || 'waiting' !== $data['status'] ) {
				return self::with_read_posts( $data, $state, $actor );
			}
			$calls = $data['calls'];
			if ( ! self::reserve( $calls, $state ) || ! set_transient( $key, $state, 900 ) ) {
				return new WP_Error( 'managed_agent_call_rejected' );
			}
			$results = array();
			$check = array();
			foreach ( $calls as $call ) {
				if ( self::actor() !== $actor ) {
					return new WP_Error( 'managed_agent_denied' );
				}
				$result = match ( $call['name'] ) {
					'search_articles' => self::search( $call['input']['query'], $actor, $call['search_key'] ),
					'list_taxonomy_terms' => self::directory( $call['input']['taxonomy'], $actor ),
					'list_posts' => self::recent_posts( $call['input']['limit'], $actor, $call['input'] ),
					'list_recent_posts' => self::recent_posts( $call['input']['limit'], $actor ),
					'get_article' => array_key_exists( 'offset', $call['input'] )
						? self::pages( $call['input'], $actor, $state )
						: self::articles( $call['input']['ids'], $actor ),
					default => null,
				};
				if ( null === $result ) {
					return new WP_Error( 'managed_agent_tool_unavailable' );
				}
				foreach ( $result['matches'] ?? $result['posts'] ?? $result['window'] ?? $result['articles'] ?? array() as $row ) {
					$check[ $row['id'] ] = true;
				}
				$entry = array( 'id' => $call['id'] );
				if ( 'search_articles' === $call['name'] ) {
					$entry['search_run_id'] = $result['search_run_id'];
					unset( $result['search_run_id'] );
				}
				$results[] = $entry + array( 'data' => $result );
			}
			foreach ( $check as $post_id => $_ ) {
				if ( self::actor() !== $actor || ! self::visible( $post_id ) ) {
					return new WP_Error( 'managed_agent_denied' );
				}
			}
			if ( isset( $results[0]['data']['articles'][0]['offset'] ) && ! set_transient( $key, $state, 900 ) ) {
				return new WP_Error( 'managed_agent_storage' );
			}
			if ( in_array( $state['reader'] ?? null, array( 'markdown.v3', 'markdown.v4' ), true ) && ! self::catalog_available() ) {
				return new WP_Error( 'managed_agent_denied' );
			}
			// At most one tool batch per browser step. Poll for the next batch.
			$data = self::exchange( $send, compact( 'actor', 'results' ) + array( 'task_id' => $id, 'action' => 'submit' ) );
			if ( ! is_wp_error( $data ) ) {
				// Candidates are task-local. Reading still requires a fresh public projection.
				$candidates = isset( $results[0]['data']['matches'] )
					|| ( 'markdown.v4' === ( $state['reader'] ?? null ) && isset( $results[0]['data']['window'] ) );
				if ( $candidates && 'running' === $data['status'] && array_diff_key( $check, $state['hits'] ) ) {
					$state['hits'] += $check;
					if ( ! set_transient( $key, $state, 900 ) ) {
						return new WP_Error( 'managed_agent_storage' );
					}
				}
				unset( $data['calls'] );
				if ( null !== self::$browser && isset( $results[0]['data']['articles'] ) && 'failed' !== $data['status'] ) {
					foreach ( $check as $post_id => $_ ) {
						$state['seen'][ 'post:' . $post_id ] = 'read';
					}
					// The reservation is already durable. Missing optional links must not block delivery.
					if ( 'succeeded' !== $data['status'] ) { set_transient( $key, $state, 900 ); }
				}
			}
			return self::with_read_posts( $data, $state, $actor );
		} finally {
			remove_filter( 'pre_http_request', $guard, PHP_INT_MAX );
			delete_option( $lock );
		}
	}

	/** Local only: never use identifiers, titles or URLs supplied by the model. */
	private static function with_read_posts( $data, array $state, string $actor ) {
		if ( null === self::$browser || is_wp_error( $data ) || 'succeeded' !== $data['status'] ) {
			return $data;
		}
		foreach ( $state['hits'] as $id => $_ ) {
			if ( 'read' !== ( $state['seen'][ 'post:' . $id ] ?? null ) ) { continue; }
			$post = self::visible( $id );
			if ( $post && self::actor() === $actor ) {
				$data['read_posts'][] = array( 'id' => $id, 'title' => wp_strip_all_tags( $post->post_title ) );
			}
		}
		return $data;
	}

	private static function exchange( callable $send, array $body ) {
		if ( self::actor() !== $body['actor'] ) {
			return new WP_Error( 'managed_agent_denied' );
		}
		$reply = self::send_once( $send, $body );
		if ( self::actor() !== $body['actor'] ) {
			return new WP_Error( 'managed_agent_denied' );
		}
		if ( is_wp_error( $reply ) ) {
			$error = $reply->get_error_data();
			if ( ! empty( $error['dispatch_unconfirmed'] ) ) {
				return new WP_Error( 'managed_agent_receipt_unknown' );
			}
			$status = $error['cloud_http_status'] ?? null;
			$code = $error['cloud_error_code'] ?? null;
			if ( null !== self::$browser && 'start' === $body['action'] ) {
				if ( 403 === $status && 'managed_agent.budget_exceeded' === $code ) {
					return new WP_Error( 'managed_agent_budget', '', array( 'not_started' => true ) );
				}
				if ( 429 === $status && 'commercial.concurrency_exceeded' === $code ) {
					return new WP_Error( 'managed_agent_concurrency', '', array( 'not_started' => true ) );
				}
				if ( 429 === $status && 'commercial.quota_exceeded' === $code ) {
					return new WP_Error( 'managed_agent_quota', '', array( 'not_started' => true ) );
				}
			}
			if ( null !== self::$browser && is_int( $status ) && $status >= 400 ) {
				return new WP_Error( 'managed_agent_service_unavailable' );
			}
			return new WP_Error( $reply->get_error_code() );
		}
		$data = $reply['data'] ?? null;
		if ( 'ok' !== ( $reply['status'] ?? null ) || ! is_array( $data ) || $body['task_id'] !== ( $data['task_id'] ?? null )
			|| ! in_array( $data['status'] ?? null, array( 'running', 'waiting', 'succeeded', 'failed' ), true )
			|| ( 'waiting' === $data['status'] ? ! is_array( $data['calls'] ?? null ) || ! $data['calls'] : array_key_exists( 'calls', $data ) )
			|| ! is_string( $data['answer'] ?? '' ) || ! is_string( $data['code'] ?? '' ) ) {
			return new WP_Error( 'managed_agent_response' );
		}
		if ( array_key_exists( 'receipt_required', $data ) ) {
			if ( true !== $data['receipt_required'] || 'succeeded' !== $data['status'] || 'delivered' === $body['action'] || '' === trim( $data['answer'] ?? '' ) ) {
				return new WP_Error( 'managed_agent_response' );
			}
			$ack = self::exchange( $send, array(
				'action'        => 'delivered',
				'task_id'       => $body['task_id'],
				'actor'         => $body['actor'],
				'answer_sha256' => hash( 'sha256', $data['answer'] ),
			) );
			if ( is_wp_error( $ack ) ) {
				return $ack;
			}
			if ( 'succeeded' !== $ack['status'] || 2 !== count( $ack ) ) {
				return new WP_Error( 'managed_agent_receipt_unknown' );
			}
		}
		return array_intersect_key( $data, array_flip( array( 'task_id', 'status', 'calls', 'answer', 'code' ) ) );
	}

	/** Reserve the entire batch before any reads. Unknown submit outcomes never trigger rereads. */
	private static function reserve( array $calls, array &$state ): bool {
		if ( 1 !== count( $calls ) || array_values( $calls ) !== $calls ) {
			return false;
		}
		foreach ( $calls as $call ) {
			$id = $call['id'] ?? null;
			$input = $call['input'] ?? null;
			if ( ! is_string( $id ) || '' === trim( $id ) || ! is_array( $input ) || ( 'list_posts' !== ( $call['name'] ?? null ) && ( 'get_article' === ( $call['name'] ?? null ) && array_key_exists( 'offset', $input ) ? 2 : 1 ) !== count( $input ) )
				|| ( 'search_articles' === ( $call['name'] ?? null ) ? 4 : 3 ) !== count( $call ) ) {
				return false;
			}
			$keys = array( 'call:' . hash( 'sha256', $id ) );
			if ( in_array( $call['name'] ?? null, array( 'list_posts', 'list_taxonomy_terms' ), true ) ) {
				$daily = null !== self::$browser && in_array( $state['reader'] ?? null, array( 'markdown.v3', 'markdown.v4' ), true ) && self::catalog_available();
				if ( ( ! $daily && ! self::offline_reader() )
					|| 'development' !== wp_get_environment_type() || isset( $state['seen']['recent'] ) ) { return false; }
				if ( 'list_taxonomy_terms' === $call['name'] ) {
					$taxonomy = $input['taxonomy'] ?? null;
					if ( ! in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) { return false; }
					$keys[] = 'taxonomy:' . $taxonomy;
				} else {
					$limit = $input['limit'] ?? null;
					if ( ! is_int( $limit ) || $limit < 1 || $limit > 5 || ! is_bool( $input['membership'] ?? null )
						|| ! in_array( $input['order'] ?? null, array( 'ASC', 'DESC' ), true )
						|| array_diff( array_keys( $input ), array( 'limit', 'order', 'membership', 'date_after', 'date_before' ) )
						|| ( $state['windows'] ?? 0 ) >= 2 ) { return false; }
					ksort( $input );
					$keys[] = 'window:' . hash( 'sha256', wp_json_encode( $input ) );
					$state['windows'] = ( $state['windows'] ?? 0 ) + 1;
				}
				$state['catalog'] = true;
			} elseif ( 'search_articles' === ( $call['name'] ?? null ) ) {
				$keys[] = 'search';
				$query = $input['query'] ?? null;
				if ( ! is_string( $query ) || '' === trim( $query ) || strlen( $query ) > 800 ) {
					return false;
				}
				if ( ( $state['seen'] && empty( $state['catalog'] ) ) || ! is_string( $call['search_key'] ?? null )
					|| ! preg_match( '/\Amanaged-search-[a-f0-9]{32}\z/', $call['search_key'] ) ) {
					return false;
				}
			} elseif ( 'list_recent_posts' === ( $call['name'] ?? null ) ) {
				$keys[] = 'recent';
				$daily = null !== self::$browser && 'markdown.v2' === ( $state['reader'] ?? null );
				$offline = 'cli' === PHP_SAPI && null === self::$browser && ! defined( 'NPCINK_MANAGED_AGENT_HTTP_GRANT' );
				$limit = $input['limit'] ?? null;
				if ( ( ! $daily && ! $offline )
					|| 'development' !== wp_get_environment_type() || $state['seen'] || ! is_int( $limit ) || $limit < 1 || $limit > 5 ) {
					return false;
				}
			} elseif ( 'get_article' === ( $call['name'] ?? null ) ) {
				$ids = $input['ids'] ?? null;
				if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 3 || array_values( $ids ) !== $ids ) {
					return false;
				}
				$offset = 0;
				if ( isset( $state['reader'] ) !== array_key_exists( 'offset', $input ) ) { return false; }
				if ( array_key_exists( 'offset', $input ) ) {
					$offset = $input['offset'];
					if ( ( null === self::$browser && ! self::offline_reader() )
						|| ! is_int( $offset ) || $offset < 0 ) {
						return false;
					}
					if ( $offset ) {
						if ( 1 !== count( $ids ) || ! is_int( $ids[0] ) || ( $state['pages'][ $ids[0] ]['next'] ?? null ) !== $offset
							|| ( $state['continuations'] ?? 0 ) >= 2 ) { return false; }
						$state['continuations'] = ( $state['continuations'] ?? 0 ) + 1;
						unset( $state['pages'][ $ids[0] ]['next'] );
					}
				}
				// A previous batch reserves the whole read, including unconfirmed results.
				foreach ( array_keys( $state['seen'] ) as $marker ) {
					if ( ! $offset && str_starts_with( $marker, 'post:' ) ) {
						return false;
					}
				}
				foreach ( $ids as $post_id ) {
					if ( ! is_int( $post_id ) || ! isset( $state['hits'][ $post_id ] ) ) {
						return false;
					}
					$keys[] = $offset ? 'page:' . $post_id . ':' . $offset : 'post:' . $post_id;
				}
			} else {
				return false;
			}
			foreach ( $keys as $key ) {
				if ( isset( $state['seen'][ $key ] ) ) {
					return false;
				}
				$state['seen'][ $key ] = true;
			}
		}
		return true;
	}

	private static function offline_reader(): bool {
		return null === self::$browser && 'cli' === PHP_SAPI && ! defined( 'NPCINK_MANAGED_AGENT_HTTP_GRANT' )
			&& in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	private static function term_access( string $taxonomy ): bool {
		$tax = get_taxonomy( $taxonomy );
		return $tax && $tax->public && ! empty( $tax->cap->manage_terms ) && current_user_can( 'manage_categories' ) && current_user_can( $tax->cap->manage_terms );
	}

	/** Only the projected directory fields, never term IDs, handles, descriptions or example posts. */
	private static function directory( string $taxonomy, string $actor ): ?array {
		$name = 'npcink-abilities-toolkit/list-taxonomy-terms';
		$plugin = 'Npcink_Abilities_Toolkit\Plugin';
		$projection = 'Npcink_Abilities_Toolkit\Packages\Read_Definitions\Smart_Ask_Projection';
		if ( ! is_callable( array( $plugin, 'instance' ) ) || ! is_callable( array( $plugin::instance(), 'owns_read' ) )
			|| ! is_callable( array( $projection, 'with_public_text' ) ) || ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) { return null; }
		$list = wp_get_ability( $name );
		$guard = static fn() => self::term_access( $taxonomy ) && self::actor() === $actor && 'development' === wp_get_environment_type();
		$view = $projection::with_public_text( $guard );
		$args = compact( 'taxonomy' );
		$input = $view->prepare( $name, $args );
		$allowed = static fn() => $list && $input && $list === wp_get_ability( $name ) && $plugin::instance()->owns_read( $name, $list )
			&& true === $list->validate_input( $input ) && true === $list->check_permissions( $input ) && $guard();
		if ( ! $allowed() ) { return null; }
		$raw = $list->execute( $input );
		if ( ! is_array( $raw ) || ( $raw['taxonomy'] ?? null ) !== $taxonomy || 1 !== ( $raw['page'] ?? null )
			|| 10 !== ( $raw['per_page'] ?? null ) || ! $allowed() ) { return null; }
		$page = $view->project( $name, $args, $raw );
		if ( ! isset( $page['items'], $page['total'] ) || count( $page['items'] ) !== min( 10, $page['total'] )
			|| count( $page['items'] ) !== count( $raw['items'] ) || ! $guard() ) { return null; }
		$terms = array();
		foreach ( $page['items'] as $row ) {
			$label = trim( wp_strip_all_tags( $row['name'] ) );
			if ( ! preg_match( '/^.{1,200}$/usD', $label ) || $row['count'] < 0 ) { return null; }
			$terms[] = array( 'name' => $label, 'count' => $row['count'] );
		}
		return compact( 'taxonomy', 'terms' ) + array( 'total' => $page['total'] );
	}

	/** The expanded sharing notice is verified only at start. Polls inherit the signed task, never a new selection. */
	public static function can_query_public_content(): bool {
		$notice = array( 'Npcink_Toolbox\Smart_Ask_Managed_Agent', 'content_notice_action' );
		if ( ! self::can_list_recent_posts() || ! is_callable( $notice ) ) { return false; }
		$action = $notice();
		$proof = self::$request?->get_json_params()['ask_notice'] ?? null;
		return is_string( $action ) && str_starts_with( $action, 'npcink_ask:direct:delivery5:usage-v7:' ) && is_string( $proof ) && wp_verify_nonce( $proof, $action ) && self::catalog_available();
	}

	private static function catalog_available(): bool {
		$plugin = 'Npcink_Abilities_Toolkit\Plugin';
		if ( ! self::recent_available() || ! is_callable( array( 'Npcink_Abilities_Toolkit\Packages\Read_Definitions\Smart_Ask_Projection', 'for_workspace' ) )
			|| ! wp_has_ability( 'npcink-abilities-toolkit/list-taxonomy-terms' ) || ! self::term_access( 'category' ) || ! self::term_access( 'post_tag' ) ) { return false; }
		foreach ( array( 'list-taxonomy-terms', 'list-posts', 'get-article-publish-preflight-context', 'get-bulk-publishing-checklist' ) as $suffix ) {
			$name = 'npcink-abilities-toolkit/' . $suffix;
			$ability = wp_get_ability( $name );
			if ( ! $ability || ! $plugin::instance()->owns_read( $name, $ability ) ) { return false; }
		}
		return true;
	}

	/** Discovery only. The list and batch recheck ownership and permissions at execution. */
	public static function can_list_recent_posts(): bool {
		$supports = array( 'Npcink_Abilities_Toolkit\Packages\Read_Definitions\Smart_Ask_Projection', 'supports_article_markdown' );
		return self::can_classify() && self::recent_available() && is_callable( $supports ) && $supports();
	}

	/** Same-request list and preflight: references never leave Toolkit or become body grants. */
	private static function recent_available(): bool {
		$instance = array( 'Npcink_Abilities_Toolkit\Plugin', 'instance' );
		return is_callable( $instance )
			&& is_callable( array( $instance(), 'owns_read' ) )
			&& function_exists( 'wp_has_ability' ) && wp_has_ability( 'npcink-abilities-toolkit/list-posts' )
			&& wp_has_ability( 'npcink-abilities-toolkit/get-article-publish-preflight-context' )
			&& wp_has_ability( 'npcink-abilities-toolkit/get-bulk-publishing-checklist' )
			&& is_callable( array( 'Npcink_Abilities_Toolkit\Packages\Read_Definitions\Smart_Ask_Projection', 'project_batch' ) );
	}

	private static function recent_posts( int $limit, string $actor, ?array $window = null ): ?array {
		$projection = 'Npcink_Abilities_Toolkit\Packages\Read_Definitions\Smart_Ask_Projection';
		$plugin = 'Npcink_Abilities_Toolkit\Plugin';
		$name = 'npcink-abilities-toolkit/list-posts';
		$single = 'npcink-abilities-toolkit/get-article-publish-preflight-context';
		if ( ! self::recent_available() ) {
			return null;
		}
		$list = wp_get_ability( $name );
		$check = wp_get_ability( $single );
		$membership = $window['membership'] ?? false;
		$guard = static fn() => self::actor() === $actor && 'development' === wp_get_environment_type()
			&& ( ! $membership || ( self::term_access( 'category' ) && self::term_access( 'post_tag' ) ) );
		if ( null !== $window && ! is_callable( array( $projection, 'for_workspace' ) ) ) { return null; }
		$view = null === $window ? $projection::with_public_text( $guard ) : $projection::for_workspace( $membership );
		$args = array( 'post_type' => 'post', 'per_page' => $limit, 'orderby' => 'date', 'order' => $window['order'] ?? 'DESC' );
		if ( null !== $window ) {
			$args += array_intersect_key( $window, array( 'date_after' => true, 'date_before' => true ) );
			$args['fields'] = $membership ? 'title,published,categories,tags' : 'title,published';
		}
		$input = $view->prepare( $name, $args );
		$allowed = static fn() => $list && $check && $input && $list === wp_get_ability( $name )
			&& $plugin::instance()->owns_read( $name, $list ) && $list->validate_input( $input ) === true
			&& $list->check_permissions( $input ) === true && $guard();
		if ( ! $allowed() ) { return null; }
		$raw = $list->execute( $input );
		if ( ! is_array( $raw ) || ! $allowed() ) { return null; }
		$page = $view->project( $name, $args, $raw );
		$items = $page['items'] ?? null;
		if ( ! is_array( $items ) || count( $items ) !== min( $limit, $page['total'] ) || count( $items ) !== count( $raw['items'] ) ) { return null; }
		if ( ! empty( $page['unavailable_fields'] ) || ! $guard() ) { return null; }
		if ( ! $items ) { return null === $window ? array( 'posts' => array() ) : array( 'window' => array(), 'total' => 0 ); }
		$refs = array( 'references' => implode( ',', array_column( $items, 'reference' ) ) );
		$batch = $view->prepare_batch( $check, $refs );
		if ( ! $batch || ! $guard() ) { return null; }
		$result = $batch['bulk']->execute( $batch['input'] );
		if ( ! is_array( $result ) || ! $allowed() || $view->prepare_batch( $check, $refs ) !== $batch || ! $guard() ) { return null; }
		$rows = $projection::project_batch( $batch, $result )['items'] ?? null;
		if ( ! is_array( $rows ) || count( $rows ) !== count( $items ) ) { return null; }
		$posts = array();
		foreach ( $rows as $i => $row ) {
			$title = trim( wp_strip_all_tags( $items[ $i ]['title'] ) );
			if ( '' === $title || preg_match( '/^.{1,300}$/usD', $title ) !== 1 ) { return null; }
			$posts[] = array(
				'id' => $batch['input']['post_ids'][ $i ],
				'title' => $title,
				'manual_excerpt' => $row['excerpt']['present'] ?? 'unknown',
				'featured_media' => $row['featured_media']['assigned'] ?? 'unknown',
				'categories' => $row['categories']['assigned'] ?? 'unknown',
			);
			if ( null !== $window ) {
				$posts[ $i ]['published'] = $items[ $i ]['published'];
				if ( $membership ) {
					$posts[ $i ]['category_names'] = $items[ $i ]['categories'];
					$posts[ $i ]['tags'] = $items[ $i ]['tags'];
				}
			}
		}
		if ( ! $guard() ) { return null; }
		return null === $window ? compact( 'posts' ) : array( 'window' => $posts, 'total' => $page['total'] );
	}

	private static function visible( int $id ): ?WP_Post {
		$post = get_post( $id );
		return $post instanceof WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status
			&& '' === $post->post_password && is_post_publicly_viewable( $post ) && current_user_can( 'read_post', $id ) ? $post : null;
	}

	/** Request-local only: The native reader dispatches synchronously via the existing Addon facade. */
	private static ?array $pending = null;

	public static function has_pending_search(): bool {
		return null !== self::$pending;
	}

	/** Never accept a key from the public runtime payload. Consume the pending slot once. */
	public static function dispatch_search( Npcink_Cloud_Runtime_Client $client, array $payload, string $trace ) {
		if ( null === self::$pending || 'npcink-cloud/site-knowledge-search' !== ( $payload['ability_name'] ?? null )
			|| 'site_knowledge_search.v1' !== ( $payload['contract_version'] ?? null ) ) {
			return new WP_Error( 'managed_agent_search_denied' );
		}
		$slot = self::$pending;
		self::$pending['used'] = true;
		$input = $payload['input'] ?? null;
		if ( $slot['used'] || $slot['actor'] !== self::actor()
			|| $slot['query'] !== ( $input['query'] ?? null )
			|| 'wordpress_native_articles_v1' !== ( $input['search_surface'] ?? null )
			|| 'document' !== ( $input['result_granularity'] ?? null )
			|| 'site_search' !== ( $input['intent'] ?? null ) || 5 !== ( $input['max_results'] ?? null ) ) {
			return new WP_Error( 'managed_agent_search_denied' );
		}
		$result = self::send_once(
			static fn( $body ) => $client->execute_runtime( $body, $trace, $slot['key'] ),
			$payload,
			$slot['key']
		);
		if ( is_array( $result ) && 'ok' === ( $result['status'] ?? null )
			&& 'succeeded' === ( $result['data']['status'] ?? null ) && $slot['actor'] === self::actor() ) {
			self::$pending['run'] = $result['data']['run_id'] ?? null;
			self::$pending['rows'] = $result['data']['result']['results'] ?? null;
		}
		return $result;
	}

	/** @phpstan-impure Read the receipt populated by the synchronous Addon search. */
	private static function search_receipt(): array {
		return array( self::$pending['run'] ?? null, self::$pending['rows'] ?? null );
	}

	private static function search( string $query, string $actor, string $key ): ?array {
		$grant = static fn() => self::actor() === $actor;
		if ( null !== self::$pending || sanitize_text_field( $query ) !== $query ) {
			return null;
		}
		self::$pending = compact( 'query', 'actor', 'key' ) + array( 'used' => false );
		try {
			$found = ( new \Npcink_Cloud_Addon\Search\Native_Article_Search() )->public_matches( $query, $grant );
			list( $run, $rows ) = self::search_receipt();
		} finally {
			self::$pending = null;
		}
		$ids = $found['ids'] ?? null;
		if ( ! $grant() || ! is_array( $ids ) || count( $ids ) > 5 || ! is_bool( $found['degraded'] ?? null )
			|| ! is_string( $run ) || '' === trim( $run ) || strlen( $run ) > 191 || ! is_array( $rows )
			|| array_column( $rows, 'post_id' ) !== $ids ) {
			return null;
		}
		$matches = array();
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || ! $grant() ) {
				return null;
			}
			$post = self::visible( $id );
			if ( $post ) {
				$matches[] = array( 'id' => $id, 'title' => wp_strip_all_tags( $post->post_title ) );
			}
		}
		if ( count( $matches ) !== count( $rows ) ) {
			return null;
		}
		return array( 'search_run_id' => $run, 'matches' => $matches, 'degraded' => $found['degraded'] );
	}

	private static ?string $reading = null;

	private static function pages( array $input, string $actor, array &$state ): ?array {
		$read = array( 'Npcink_Abilities_Toolkit\Packages\Read_Definitions\Smart_Ask_Projection', 'public_article_markdown' );
		if ( ! is_callable( $read ) ) { return null; }
		$articles = array();
		foreach ( $input['ids'] as $id ) {
			if ( self::actor() !== $actor || ! self::visible( $id ) ) { return null; }
			if ( null !== self::$browser ) {
				self::$reading = add_query_arg( array( 'context' => 'view', '_fields' => 'id,content.rendered,content.protected' ), rest_url( 'wp/v2/posts/' . $id ) );
			}
			try {
				$page = $read( $id, $input['offset'], $state['pages'][ $id ]['version'] ?? null );
			} finally {
				self::$reading = null;
			}
			if ( ! $page || self::actor() !== $actor ) { return null; }
			$next = $page['next_offset'] ?? null;
			$state['pages'][ $id ] = array( 'version' => $page['version'], 'next' => $next );
			$articles[] = array(
				'id' => $id, 'text' => $page['body'], 'truncated' => $page['truncated'],
				'offset' => $page['body_offset'], 'next_offset' => $next ?? 0,
				'links' => $page['links'], 'images' => $page['images'],
			);
		}
		return array( 'articles' => $articles );
	}

	private static function articles( array $ids, string $actor ): ?array {
		$read = array( 'Npcink_Abilities_Toolkit\Packages\Read_Definitions\Smart_Ask_Projection', 'public_article_text' );
		if ( ! is_callable( $read ) || ! function_exists( 'mb_substr' ) ) {
			return null;
		}
		$articles = array();
		foreach ( $ids as $id ) {
			if ( self::actor() !== $actor || ! self::visible( $id ) ) {
				return null;
			}
			if ( defined( 'NPCINK_MANAGED_AGENT_HTTP_GRANT' ) ) {
				self::$reading = add_query_arg( array( 'context' => 'view', '_fields' => 'id,content.rendered,content.protected' ), rest_url( 'wp/v2/posts/' . $id ) );
			}
			try {
				$text = $read( $id );
			} finally {
				self::$reading = null;
			}
			if ( ! is_string( $text ) || '' === trim( $text ) || self::actor() !== $actor ) {
				return null;
			}
			$articles[] = array( 'id' => $id, 'text' => mb_substr( $text, 0, 2000, 'UTF-8' ), 'truncated' => mb_strlen( $text, 'UTF-8' ) > 2000 );
		}
		return array( 'articles' => $articles );
	}
}
