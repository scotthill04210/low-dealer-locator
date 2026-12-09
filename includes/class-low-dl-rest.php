<?php
/**
 * Public dealers JSON, search, and the transient cache.
 *
 * @package LOW_Dealer_Locator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves published dealers, the public search, and drops the cache when dealer data changes.
 */
class LOW_DL_REST {

	/**
	 * REST namespace.
	 */
	const NAMESPACE = 'low-dealer-locator/v1';

	/**
	 * Prefix for dealer-list transients. The full key adds the cache version and the query args.
	 */
	const CACHE_KEY = 'low_dl_dealers_json';

	/**
	 * Option that invalidates every dealer-list transient when it changes.
	 */
	const CACHE_VERSION_OPTION = 'low_dl_cache_version';

	/**
	 * Option included in every dealer and search cache key.
	 */
	const DATA_VERSION_OPTION = 'low_dl_data_version';

	/**
	 * Unix time of the last data-version bump, for Last-Modified.
	 */
	const DATA_MODIFIED_OPTION = 'low_dl_data_modified';

	/**
	 * Prefix for public dealers JSON transients.
	 */
	const DEALERS_PAYLOAD_KEY = 'low_dl_dealers_payload';

	/**
	 * Prefix for search result transients.
	 */
	const SEARCH_CACHE_KEY = 'low_dl_search';

	/**
	 * Prefix for geocode transients.
	 */
	const GEO_CACHE_KEY = 'low_dl_geo';

	/**
	 * Register the route and the cache-clearing hooks.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'public_rest_headers' ), 10, 3 );
		add_filter( 'rest_send_nocache_headers', array( $this, 'allow_public_rest_cache' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'public_rest_cors' ), 11, 4 );
		add_action( 'save_post', array( $this, 'clear_cache_on_save' ), 99, 2 );
		add_action( 'deleted_post', array( $this, 'clear_cache_on_delete' ), 10, 2 );
		add_action( 'transition_post_status', array( $this, 'clear_cache_on_status' ), 10, 3 );
		add_action( 'low_dl_zips_saved', array( $this, 'clear_cache_on_data_change' ) );
		add_action( 'low_dl_details_saved', array( $this, 'clear_cache_on_data_change' ) );
		add_action( 'update_option_low_dl_settings', array( $this, 'clear_cache_on_data_change' ) );
		add_action( 'add_option_low_dl_settings', array( $this, 'clear_cache_on_data_change' ) );
	}

	/**
	 * Register GET /dealers and GET /search.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/dealers',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_dealers_response' ),
				// Public by design: the front-end locator reads dealer data without login. Only published dealers are ever included.
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_search_response' ),
				// Public by design: the front-end locator searches without login. Input is validated, remote geocoding is rate limited per IP, and only published dealers are returned.
				'permission_callback' => '__return_true',
				'args'                => array(
					'type' => array(
						'required' => true,
						'type'     => 'string',
						'enum'     => array( 'zip', 'address', 'coords' ),
					),
					'q'    => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'default'           => '',
					),
					'lat'  => array(
						'type' => 'number',
					),
					'lng'  => array(
						'type' => 'number',
					),
					'count' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 50,
					),
				),
			)
		);
	}

	/**
	 * Search by zip, address, or coordinates.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_search_response( $request ) {
		$validated = $this->validate_search_request( $request );

		if ( is_wp_error( $validated ) ) {
			return $this->search_http_response( $validated, 'short' );
		}

		$type  = $validated['type'];
		$value = $validated['value'];
		$count = self::result_count( $request );
		$key   = $this->search_location_key_for_request( $type, $value );

		if ( is_wp_error( $key ) ) {
			return $this->search_http_response( $key, 'short' );
		}

		if ( is_string( $key ) ) {
			$cached = self::get_search_cache( $key );

			if ( is_array( $cached ) ) {
				return $this->search_http_response( self::slice_search_payload( $cached, $count, $type, $value ), 'public' );
			}
		}

		$result = self::search( $type, $value, 50 );

		if ( is_wp_error( $result ) ) {
			return $this->search_http_response( $result, 'short' );
		}

		$dealers = ( isset( $result['dealers'] ) && is_array( $result['dealers'] ) ) ? $result['dealers'] : array();
		$mode    = ( isset( $result['mode'] ) && is_string( $result['mode'] ) ) ? $result['mode'] : '';

		if ( empty( $dealers ) || 'not_found' === $mode ) {
			return $this->search_http_response( self::slice_search_payload( $result, $count, $type, $value ), 'short' );
		}

		$result['dealers'] = array_values( array_slice( $dealers, 0, 50 ) );

		if ( is_string( $key ) ) {
			self::set_search_cache( $key, $result );
		}

		return $this->search_http_response( self::slice_search_payload( $result, $count, $type, $value ), 'public' );
	}

	/**
	 * Public CORS and cache headers on locator REST responses.
	 *
	 * @param WP_HTTP_Response $response Response.
	 * @param WP_REST_Server   $server   Server.
	 * @param WP_REST_Request  $request  Request.
	 * @return WP_HTTP_Response
	 */
	public function public_rest_headers( $response, $server, $request ) {
		if ( ! ( $response instanceof WP_REST_Response ) || ! ( $request instanceof WP_REST_Request ) ) {
			return $response;
		}

		if ( ! $this->is_locator_rest_route( $request ) ) {
			return $response;
		}

		$response->header( 'Access-Control-Allow-Origin', '*' );
		$response->header( 'Vary', 'Accept-Encoding' );

		return $response;
	}

	/**
	 * Logged-in visitors still get a cacheable public locator response.
	 *
	 * @param bool $send Whether WordPress would send no-cache headers.
	 * @return bool
	 */
	public function allow_public_rest_cache( $send ) {
		if ( $this->is_locator_rest_request() ) {
			return false;
		}

		return $send;
	}

	/**
	 * One cached copy for every origin: ACAO * and no credentials.
	 *
	 * @param bool             $served  Whether the request was already served.
	 * @param WP_HTTP_Response $result  Result.
	 * @param WP_REST_Request  $request Request.
	 * @param WP_REST_Server   $server  Server.
	 * @return bool
	 */
	public function public_rest_cors( $served, $result, $request, $server ) {
		if ( ! ( $request instanceof WP_REST_Request ) || ! $this->is_locator_rest_route( $request ) ) {
			return $served;
		}

		header( 'Access-Control-Allow-Origin: *' );
		header_remove( 'Access-Control-Allow-Credentials' );
		header_remove( 'Set-Cookie' );
		header( 'Vary: Accept-Encoding' );

		return $served;
	}

	/**
	 * JSON response for the dealers collection.
	 *
	 * @param WP_REST_Request|null $request Request.
	 * @return WP_REST_Response
	 */
	public function get_dealers_response( $request = null ) {
		$payload = self::get_dealers_payload(
			array(
				'post_types' => (array) LOW_DL_Settings::get_dealer_post_types(),
				'request'    => ( $request instanceof WP_REST_Request ) ? $request : null,
				'source'     => 'rest',
			)
		);
		$etag    = $payload['etag'];
		$match   = ( $request instanceof WP_REST_Request ) ? $request->get_header( 'if_none_match' ) : '';

		if ( self::etag_matches( is_string( $match ) ? $match : '', $etag ) ) {
			$response = new WP_REST_Response( null, 304 );
		} else {
			$response = rest_ensure_response( $payload['body'] );
		}

		$max_age = apply_filters( 'low_dl_response_max_age', 300 );

		if ( ! is_numeric( $max_age ) ) {
			$max_age = 300;
		}

		$response->header( 'Cache-Control', 'public, max-age=' . (int) $max_age . ', s-maxage=3600, stale-while-revalidate=86400' );
		$response->header( 'ETag', $etag );
		$response->header( 'Last-Modified', gmdate( 'D, d M Y H:i:s', (int) $payload['modified'] ) . ' GMT' );

		return $response;
	}

	/**
	 * Built dealers JSON, etag, and Last-Modified, from a versioned transient.
	 *
	 * @param array $context Dealer query context.
	 * @return array{body: array, etag: string, modified: int}
	 */
	private static function get_dealers_payload( array $context ) {
		$version = self::data_version();
		$key     = self::DEALERS_PAYLOAD_KEY . '_' . $version;
		$cached  = get_transient( $key );

		if ( is_array( $cached ) && isset( $cached['body'], $cached['etag'], $cached['modified'] ) && is_array( $cached['body'] ) ) {
			return $cached;
		}

		$dealers = self::get_dealers( $context );
		$dealers = array_values( array_filter( $dealers, array( __CLASS__, 'dealer_has_coordinates' ) ) );
		$body    = array(
			'dealers' => $dealers,
		);
		$encoded = wp_json_encode( $body );

		if ( ! is_string( $encoded ) ) {
			$encoded = '{"dealers":[]}';
			$body    = array(
				'dealers' => array(),
			);
		}

		$modified = (int) get_option( self::DATA_MODIFIED_OPTION, time() );

		if ( $modified < 1 ) {
			$modified = time();
		}

		$payload = array(
			'body'     => $body,
			'etag'     => '"' . hash( 'sha256', (string) $version . ':' . $encoded ) . '"',
			'modified' => $modified,
		);

		set_transient( $key, $payload, apply_filters( 'low_dl_cache_ttl', 12 * HOUR_IN_SECONDS ) );

		return $payload;
	}

	/**
	 * Current dealer data version. Falls back to the older cache version option.
	 *
	 * @return int
	 */
	public static function data_version() {
		$version = get_option( self::DATA_VERSION_OPTION, 0 );

		if ( ! is_numeric( $version ) || (int) $version < 1 ) {
			$legacy = get_option( self::CACHE_VERSION_OPTION, 1 );
			$version = is_numeric( $legacy ) ? (int) $legacy : 1;
		}

		$version = (int) $version;

		if ( $version < 1 ) {
			$version = 1;
		}

		return $version;
	}

	/**
	 * Whether this REST request is a locator dealers or search route.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 */
	private function is_locator_rest_route( $request ) {
		$route = $request->get_route();

		return is_string( $route ) && 0 === strpos( $route, '/' . self::NAMESPACE . '/' );
	}

	/**
	 * Whether the current REST request is a public locator route.
	 *
	 * @return bool
	 */
	private function is_locator_rest_request() {
		if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
			return false;
		}

		$route = '';

		if ( isset( $GLOBALS['wp']->query_vars['rest_route'] ) && is_string( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			$route = $GLOBALS['wp']->query_vars['rest_route'];
		}

		return ( 0 === strpos( $route, '/' . self::NAMESPACE . '/' ) );
	}

	/**
	 * Location cache key, or a geocode error for an address lookup.
	 *
	 * @param string $type  zip, address, or coords.
	 * @param string $value Validated value.
	 * @return string|WP_Error|null
	 */
	private function search_location_key_for_request( $type, $value ) {
		if ( 'zip' === $type ) {
			return 'zip:' . $value;
		}

		if ( 'coords' === $type ) {
			$origin = self::origin_for_coords( $value );

			return is_array( $origin ) ? self::rounded_location_key( $origin ) : null;
		}

		$origin = self::origin_for_address( $value );

		if ( is_wp_error( $origin ) ) {
			return $origin;
		}

		return is_array( $origin ) ? self::rounded_location_key( $origin ) : null;
	}

	/**
	 * Location key from rounded coordinates.
	 *
	 * @param array $origin Lat and lng.
	 * @return string
	 */
	private static function rounded_location_key( array $origin ) {
		$lat = isset( $origin['lat'] ) ? (float) $origin['lat'] : 0;
		$lng = isset( $origin['lng'] ) ? (float) $origin['lng'] : 0;

		return 'll:' . number_format( $lat, 3, '.', '' ) . ',' . number_format( $lng, 3, '.', '' );
	}

	/**
	 * Cached top-50 search payload for this location and data version.
	 *
	 * @param string $location_key Location key.
	 * @return array|null
	 */
	private static function get_search_cache( $location_key ) {
		$cached = get_transient( self::search_cache_key( $location_key ) );

		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * Store a successful search payload.
	 *
	 * @param string $location_key Location key.
	 * @param array  $payload      Search JSON body.
	 * @return void
	 */
	private static function set_search_cache( $location_key, array $payload ) {
		set_transient(
			self::search_cache_key( $location_key ),
			$payload,
			apply_filters( 'low_dl_cache_ttl', 12 * HOUR_IN_SECONDS )
		);
	}

	/**
	 * Transient name for one search location.
	 *
	 * @param string $location_key Location key.
	 * @return string
	 */
	private static function search_cache_key( $location_key ) {
		return self::SEARCH_CACHE_KEY . '_' . self::data_version() . '_' . md5( $location_key );
	}

	/**
	 * Trim cached dealers to the requested count and stamp this query.
	 *
	 * @param array  $payload Cached or fresh payload.
	 * @param int    $count   Requested count, or 0 for the setting.
	 * @param string $type    Query type.
	 * @param string $value   Query value.
	 * @return array
	 */
	private static function slice_search_payload( array $payload, $count, $type, $value ) {
		$count = self::limit_result_count( $count );

		if ( $count < 1 ) {
			$settings = LOW_DL_Settings::get_all();
			$count    = isset( $settings['nearest_count'] ) ? absint( $settings['nearest_count'] ) : 5;
			$count    = self::limit_result_count( $count );
		}

		if ( $count < 1 ) {
			$count = 5;
		}

		$dealers = ( isset( $payload['dealers'] ) && is_array( $payload['dealers'] ) ) ? $payload['dealers'] : array();
		$payload['dealers'] = array_values( array_slice( $dealers, 0, $count ) );

		if ( ! isset( $payload['query'] ) || ! is_array( $payload['query'] ) ) {
			$payload['query'] = array();
		}

		$payload['query']['type']  = $type;
		$payload['query']['value'] = $value;

		return $payload;
	}

	/**
	 * Cached origin for a geocode query, if any.
	 *
	 * @param string $kind  addr, zip, or rev.
	 * @param string $value Normalized query.
	 * @return array|null
	 */
	private static function get_geocode_cache( $kind, $value ) {
		$cached = get_transient( self::GEO_CACHE_KEY . '_' . md5( $kind . ':' . $value ) );

		if ( ! is_array( $cached ) || ! isset( $cached['lat'], $cached['lng'] ) || ! is_numeric( $cached['lat'] ) || ! is_numeric( $cached['lng'] ) ) {
			return null;
		}

		$origin = array(
			'lat' => (float) $cached['lat'],
			'lng' => (float) $cached['lng'],
		);

		if ( isset( $cached['state'] ) && is_string( $cached['state'] ) && LOW_DL_Zip_Manager::is_state_code( $cached['state'] ) ) {
			$origin['state'] = $cached['state'];
		}

		if ( isset( $cached['zip'] ) && is_string( $cached['zip'] ) && preg_match( '/^\d{5}$/', $cached['zip'] ) ) {
			$origin['zip'] = $cached['zip'];
		}

		return $origin;
	}

	/**
	 * Remember a successful geocode for 30 days.
	 *
	 * @param string $kind  addr, zip, or rev.
	 * @param string $value Normalized query.
	 * @param array  $origin Origin.
	 * @return void
	 */
	private static function set_geocode_cache( $kind, $value, array $origin ) {
		$stored = array(
			'lat' => (float) $origin['lat'],
			'lng' => (float) $origin['lng'],
		);

		if ( isset( $origin['state'] ) && is_string( $origin['state'] ) ) {
			$stored['state'] = $origin['state'];
		}

		if ( isset( $origin['zip'] ) && is_string( $origin['zip'] ) ) {
			$stored['zip'] = $origin['zip'];
		}

		set_transient( self::GEO_CACHE_KEY . '_' . md5( $kind . ':' . $value ), $stored, 30 * DAY_IN_SECONDS );
	}

	/**
	 * Whether If-None-Match includes this ETag.
	 *
	 * @param string $incoming If-None-Match header.
	 * @param string $etag     Quoted ETag.
	 * @return bool
	 */
	private static function etag_matches( $incoming, $etag ) {
		$incoming = trim( $incoming );

		if ( '' === $incoming ) {
			return false;
		}

		if ( '*' === $incoming ) {
			return true;
		}

		$parts = array_map( 'trim', explode( ',', $incoming ) );

		foreach ( $parts as $part ) {
			if ( 0 === strpos( $part, 'W/' ) ) {
				$part = trim( substr( $part, 2 ) );
			}

			if ( $part === $etag ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Published dealers that have a service location.
	 *
	 * Search, nearest results, and the dealers route all use this method.
	 * The returned list is cached per final query, so a filtered query does not
	 * reuse the unfiltered list.
	 *
	 * @param array|null $context {
	 *     Optional. Caller details passed to the dealer filters. Null or any
	 *     non-array is replaced with the default context before the filters run.
	 *
	 *     @type string[]             $post_types Selected dealer post types.
	 *     @type WP_REST_Request|null $request    REST request, or null.
	 *     @type string               $source     rest, zip_search, or nearest.
	 * }
	 * @return array
	 */
	public static function get_dealers( $context = array() ) {
		if ( ! is_array( $context ) ) {
			$context = array();
		}

		$context    = self::dealer_context( $context );
		$post_types = $context['post_types'];
		$args       = array(
			'post_type'           => $post_types,
			'post_status'         => 'publish',
			'has_password'        => false,
			'posts_per_page'      => -1,
			'fields'              => 'ids',
			'orderby'             => array(
				'title' => 'ASC',
				'ID'    => 'ASC',
			),
			'order'               => 'ASC',
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'suppress_filters'    => false,
		);

		/**
		 * Filters the WP_Query arguments used to load dealers.
		 *
		 * Runs immediately before the query. Return an array. Any other
		 * return value is ignored and the original arguments are used.
		 *
		 * Example: limit the locator to one dealer.
		 *
		 *     add_filter(
		 *         'low_dl_query_args',
		 *         static function ( $args ) {
		 *             $args['post__in'] = array( 123 );
		 *             return $args;
		 *         }
		 *     );
		 *
		 * @param array $args    WP_Query arguments.
		 * @param array $context Caller details. Keys: post_types, request, source.
		 */
		$filtered_args = apply_filters( 'low_dl_query_args', $args, $context );

		if ( ! is_array( $filtered_args ) ) {
			$filtered_args = $args;
		}

		if ( empty( $post_types ) && self::query_args_unchanged( $args, $filtered_args ) ) {
			return array();
		}

		$key = self::dealer_cache_key( $filtered_args );

		/**
		 * Filters the transient name for this dealer query.
		 *
		 * The default key already changes when the filtered query arguments
		 * change, and when a dealer is saved, trashed, or deleted. Change it
		 * when the dealer list depends on something other than those arguments.
		 *
		 * Example: keep a separate cache for one post__in list.
		 *
		 *     add_filter(
		 *         'low_dl_cache_key',
		 *         static function ( $key, $context, $args ) {
		 *             $ids = isset( $args['post__in'] ) ? (array) $args['post__in'] : array();
		 *             return $key . '_' . md5( implode( ',', $ids ) );
		 *         },
		 *         10,
		 *         3
		 *     );
		 *
		 * @param string $key     Transient name.
		 * @param array  $context Caller details. Keys: post_types, request, source.
		 * @param array  $args    Final WP_Query arguments.
		 */
		$filtered_key = apply_filters( 'low_dl_cache_key', $key, $context, $filtered_args );
		$cache_key    = self::usable_cache_key( $filtered_key, $key );
		$cached       = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$query = new WP_Query( $filtered_args );
		$ids   = is_array( $query->posts ) ? $query->posts : array();

		update_meta_cache( 'post', $ids );
		_prime_post_caches( $ids, false, false );

		$dealers = array();

		foreach ( $ids as $id ) {
			$id  = (int) $id;
			$row = LOW_DL_Field_Mapper::get_dealer_data( $id );

			if ( null === $row ) {
				continue;
			}

			$dealer = array(
				'id'              => (int) $row['id'],
				'name'            => $row['name'],
				'email'           => $row['email'],
				'website'         => $row['website'],
				'phone'           => $row['phone'],
				'address'         => $row['address'],
				'lat'             => $row['lat'],
				'lng'             => $row['lng'],
				'zip_codes'       => array_values( LOW_DL_Zip_Manager::get_zips( $id ) ),
				'service_radius' => LOW_DL_Zip_Manager::get_radius_miles( $id ),
				'service_states' => LOW_DL_Zip_Manager::get_states( $id ),
			);

			if ( ! self::dealer_has_service_location( $dealer ) ) {
				continue;
			}

			$dealers[] = $dealer;
		}

		$dealers = apply_filters( 'low_dl_dealers_data', $dealers );

		if ( ! is_array( $dealers ) ) {
			$dealers = array();
		}

		$dealers     = array_values( $dealers );
		$unfiltered  = $dealers;

		/**
		 * Filters the dealer rows after they are mapped and before they are cached.
		 *
		 * Return an array. Any other return value is ignored and the unfiltered
		 * rows are cached instead.
		 *
		 * Example: keep only the dealers whose IDs were requested with post__in.
		 *
		 *     add_filter(
		 *         'low_dl_dealers',
		 *         static function ( $dealers, $context, $args ) {
		 *             $ids = isset( $args['post__in'] ) ? array_map( 'intval', (array) $args['post__in'] ) : array();
		 *             if ( empty( $ids ) ) {
		 *                 return $dealers;
		 *             }
		 *             return array_values(
		 *                 array_filter(
		 *                     $dealers,
		 *                     static function ( $dealer ) use ( $ids ) {
		 *                         return isset( $dealer['id'] ) && in_array( (int) $dealer['id'], $ids, true );
		 *                     }
		 *                 )
		 *             );
		 *         },
		 *         10,
		 *         3
		 *     );
		 *
		 * @param array $dealers Mapped dealer rows.
		 * @param array $context Caller details. Keys: post_types, request, source.
		 * @param array $args    Final WP_Query arguments.
		 */
		$filtered_dealers = apply_filters( 'low_dl_dealers', $dealers, $context, $filtered_args );

		if ( ! is_array( $filtered_dealers ) ) {
			$filtered_dealers = $unfiltered;
		}

		$dealers = array_values( $filtered_dealers );

		set_transient(
			$cache_key,
			$dealers,
			apply_filters( 'low_dl_cache_ttl', 12 * HOUR_IN_SECONDS )
		);

		return $dealers;
	}

	/**
	 * Whether this dealer has a numeric latitude and longitude.
	 *
	 * @param mixed $dealer Dealer row.
	 * @return bool
	 */
	private static function dealer_has_coordinates( $dealer ) {
		if ( ! is_array( $dealer ) ) {
			return false;
		}

		$lat = self::coord_or_null( isset( $dealer['lat'] ) ? $dealer['lat'] : null );
		$lng = self::coord_or_null( isset( $dealer['lng'] ) ? $dealer['lng'] : null );

		return null !== $lat && null !== $lng;
	}

	/**
	 * Whether this dealer can be pinned or matched.
	 *
	 * A name alone is not enough. The dealer needs coordinates, an address ZIP,
	 * a zip list, a radius, or at least one state.
	 *
	 * @param array $dealer Dealer row.
	 * @return bool
	 */
	private static function dealer_has_service_location( array $dealer ) {
		$lat = self::coord_or_null( isset( $dealer['lat'] ) ? $dealer['lat'] : null );
		$lng = self::coord_or_null( isset( $dealer['lng'] ) ? $dealer['lng'] : null );

		if ( null !== $lat && null !== $lng ) {
			return true;
		}

		if ( ! empty( $dealer['zip_codes'] ) || ! empty( $dealer['service_states'] ) ) {
			return true;
		}

		if ( isset( $dealer['service_radius'] ) && is_numeric( $dealer['service_radius'] ) && (float) $dealer['service_radius'] > 0 ) {
			return true;
		}

		$zip = '';

		if ( isset( $dealer['address'] ) && is_array( $dealer['address'] ) && isset( $dealer['address']['zip'] ) && is_scalar( $dealer['address']['zip'] ) ) {
			$zip = (string) $dealer['address']['zip'];
		}

		return 1 === preg_match( '/^\d{5}/', $zip );
	}

	/**
	 * Invalidate every cached dealer list.
	 *
	 * The version is part of each transient name, so old lists are left to expire.
	 *
	 * @return void
	 */
	public static function clear_cache() {
		$version = self::data_version();

		update_option( self::DATA_VERSION_OPTION, $version + 1, true );
		update_option( self::CACHE_VERSION_OPTION, $version + 1, true );
		update_option( self::DATA_MODIFIED_OPTION, time(), true );
	}

	/**
	 * Context passed to the dealer filters.
	 *
	 * @param array $context Partial context.
	 * @return array{post_types: string[], request: WP_REST_Request|null, source: string}
	 */
	private static function dealer_context( array $context ) {
		$post_types = array();

		if ( isset( $context['post_types'] ) && is_array( $context['post_types'] ) ) {
			$selected = $context['post_types'];
		} else {
			$selected = LOW_DL_Settings::get_dealer_post_types();
		}

		if ( is_array( $selected ) ) {
			foreach ( $selected as $post_type ) {
				if ( is_string( $post_type ) && '' !== $post_type ) {
					$post_types[] = $post_type;
				}
			}
		}

		$source = 'rest';

		if ( isset( $context['source'] ) && is_string( $context['source'] ) && in_array( $context['source'], array( 'rest', 'zip_search', 'nearest' ), true ) ) {
			$source = $context['source'];
		}

		return array(
			'post_types' => array_values( $post_types ),
			'request'    => ( isset( $context['request'] ) && $context['request'] instanceof WP_REST_Request ) ? $context['request'] : null,
			'source'     => $source,
		);
	}

	/**
	 * Whether a filter returned the original query arguments.
	 *
	 * @param array $original Original arguments.
	 * @param array $filtered Filtered arguments.
	 * @return bool
	 */
	private static function query_args_unchanged( array $original, array $filtered ) {
		return wp_json_encode( $original ) === wp_json_encode( $filtered );
	}

	/**
	 * Transient name for one set of query arguments.
	 *
	 * @param array $args Final WP_Query arguments.
	 * @return string
	 */
	private static function dealer_cache_key( array $args ) {
		$encoded = wp_json_encode( $args );

		if ( ! is_string( $encoded ) ) {
			$encoded = '';
		}

		return self::CACHE_KEY . '_' . self::data_version() . '_' . md5( $encoded );
	}

	/**
	 * A transient name WordPress can store, or the fallback.
	 *
	 * @param mixed  $key      Proposed name.
	 * @param string $fallback Name built from the query arguments.
	 * @return string
	 */
	private static function usable_cache_key( $key, $fallback ) {
		if ( ! is_string( $key ) || '' === $key || strlen( $key ) > 172 ) {
			return $fallback;
		}

		return $key;
	}

	/**
	 * Clear the cache after a dealer is saved. Revisions and autosaves are ignored.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Saved post.
	 * @return void
	 */
	public function clear_cache_on_save( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! $this->is_dealer_post( $post ) ) {
			return;
		}

		self::clear_cache();
	}

	/**
	 * Clear the cache after a dealer is permanently deleted.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Deleted post.
	 * @return void
	 */
	public function clear_cache_on_delete( $post_id, $post ) {
		if ( ! ( $post instanceof WP_Post ) ) {
			$post = get_post( $post_id );
		}

		if ( wp_is_post_autosave( $post ) || wp_is_post_revision( $post ) ) {
			return;
		}

		if ( ! $this->is_dealer_post( $post ) ) {
			return;
		}

		self::clear_cache();
	}

	/**
	 * Clear the cache when a dealer is published, unpublished, trashed, or restored.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 * @return void
	 */
	public function clear_cache_on_status( $new_status, $old_status, $post ) {
		if ( ! $this->is_dealer_post( $post ) ) {
			return;
		}

		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}

		self::clear_cache();
	}

	/**
	 * Clear the cache after zips, details, or settings change.
	 *
	 * @return void
	 */
	public function clear_cache_on_data_change() {
		self::clear_cache();
	}

	/**
	 * Whether the post is an active dealer type.
	 *
	 * @param mixed $post Post object.
	 * @return bool
	 */
	private function is_dealer_post( $post ) {
		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}

		return in_array( $post->post_type, LOW_DL_Settings::get_dealer_post_types(), true );
	}

	/**
	 * Dealers for a validated zip, address, or "lat,lng" pair.
	 *
	 * @param string $type  zip, address, or coords.
	 * @param string $value Validated query value.
	 * @param int    $count Requested number of nearest dealers, or 0 to use the setting.
	 * @return array|WP_Error
	 */
	public static function search( $type, $value, $count = 0 ) {
		$type    = (string) $type;
		$dealers = self::get_dealers(
			array(
				'source' => ( 'zip' === $type ) ? 'zip_search' : 'nearest',
			)
		);
		$value   = (string) $value;
		$zip     = '';
		$state   = '';
		$origin  = null;
		$label   = '';

		if ( 'zip' === $type ) {
			$zip    = $value;
			$state  = LOW_DL_Zip_Manager::state_for_zip( $value );
			$origin = self::centroid_origin( $value );
		} elseif ( 'address' === $type ) {
			$origin = self::origin_for_address( $value );

			if ( is_wp_error( $origin ) ) {
				return $origin;
			}

			if ( is_array( $origin ) && isset( $origin['state'] ) && is_string( $origin['state'] ) ) {
				$state = $origin['state'];
			}
		} else {
			$origin = self::origin_for_coords( $value );

			if ( is_array( $origin ) && self::location_matches_service_area() ) {
				$place = self::place_for_coords( $origin );
				$zip   = $place['zip'];
				$state = $place['state'];

				if ( '' !== $zip ) {
					$label = $zip;
				}
			}
		}

		$covered = self::covered_dealers( $dealers, $zip, $state, is_array( $origin ) ? $origin : null );

		if ( ! empty( $covered ) ) {
			return self::search_payload(
				'zip_match',
				$type,
				$value,
				is_array( $origin ) ? $origin : null,
				LOW_DL_Settings::get_text( 'heading_covered' ),
				'',
				$covered,
				$label
			);
		}

		if ( 'zip' === $type && ! is_array( $origin ) ) {
			$origin = self::origin_for_unmatched_zip( $value );
		}

		if ( is_wp_error( $origin ) ) {
			return $origin;
		}

		if ( null === $origin ) {
			return self::search_payload(
				'not_found',
				$type,
				$value,
				null,
				'',
				__( 'We couldn\'t find that location. Check the spelling or try a zip code.', 'low-dealer-locator' ),
				array(),
				$label
			);
		}

		$nearest = self::nearest_dealers( $dealers, $origin, $count );

		if ( empty( $nearest ) ) {
			$heading = '';
			$message = LOW_DL_Settings::get_text( 'empty_text' );
		} elseif ( 'zip' === $type ) {
			$heading = LOW_DL_Settings::get_text( 'heading_fallback' );
			$message = '';
		} else {
			$heading = LOW_DL_Settings::get_text( 'heading_nearest' );
			$message = '';
		}

		return self::search_payload( 'nearest', $type, $value, $origin, $heading, $message, $nearest, $label );
	}

	/**
	 * Reject a search before any lookup or rate-limit check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error Type and value, or an error.
	 */
	private function validate_search_request( $request ) {
		$type = $request->get_param( 'type' );
		$type = is_string( $type ) ? $type : '';

		if ( 'zip' === $type ) {
			$zip = $this->search_query_text( $request );

			if ( ! preg_match( '/^\d{5}$/', $zip ) ) {
				return new WP_Error(
					'invalid_zip',
					__( 'Please enter a valid 5-digit zip code.', 'low-dealer-locator' ),
					array( 'status' => 400 )
				);
			}

			return array(
				'type'  => 'zip',
				'value' => $zip,
			);
		}

		if ( 'address' === $type ) {
			$query  = $this->search_query_text( $request );
			$length = function_exists( 'mb_strlen' ) ? (int) mb_strlen( $query ) : strlen( $query );

			if ( '' === $query || $length > 200 ) {
				return new WP_Error(
					'empty_address',
					__( 'Please enter an address, city, or zip code.', 'low-dealer-locator' ),
					array( 'status' => 400 )
				);
			}

			return array(
				'type'  => 'address',
				'value' => $query,
			);
		}

		if ( 'coords' === $type ) {
			$lat = $request->get_param( 'lat' );
			$lng = $request->get_param( 'lng' );

			if ( is_bool( $lat ) || is_bool( $lng ) || ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
				return $this->invalid_coords_error();
			}

			$lat = (float) $lat;
			$lng = (float) $lng;

			if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
				return $this->invalid_coords_error();
			}

			return array(
				'type'  => 'coords',
				'value' => self::format_coord( $lat ) . ',' . self::format_coord( $lng ),
			);
		}

		return new WP_Error(
			'rest_invalid_param',
			__( 'That search could not be understood.', 'low-dealer-locator' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Trimmed q parameter.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return string
	 */
	private function search_query_text( $request ) {
		$query = $request->get_param( 'q' );

		if ( ! is_scalar( $query ) ) {
			return '';
		}

		return trim( (string) $query );
	}

	/**
	 * Shared invalid-coordinates error.
	 *
	 * @return WP_Error
	 */
	private function invalid_coords_error() {
		return new WP_Error(
			'invalid_coords',
			__( 'Your location could not be read. Please try again or search by zip code or address.', 'low-dealer-locator' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Wrap a search result with public or short-lived cache headers.
	 *
	 * @param array|WP_Error $result Search payload or error.
	 * @param string         $cache  public, short, or none.
	 * @return WP_REST_Response
	 */
	private function search_http_response( $result, $cache = 'short' ) {
		if ( is_wp_error( $result ) ) {
			$response = rest_convert_error_to_response( $result );
			$data     = $result->get_error_data();

			if ( is_array( $data ) && isset( $data['retry_after'] ) && is_numeric( $data['retry_after'] ) ) {
				$response->header( 'Retry-After', (string) (int) $data['retry_after'] );
			}

			$cache = 'short';
		} else {
			$response = rest_ensure_response( $result );
		}

		if ( 'public' === $cache ) {
			$response->header( 'Cache-Control', 'public, max-age=60, s-maxage=3600' );
		} elseif ( 'short' === $cache ) {
			$response->header( 'Cache-Control', 'public, max-age=60' );
		} else {
			$response->header( 'Cache-Control', 'no-store' );
		}

		return $response;
	}

	/**
	 * Dealers who cover this search by zip list, state, or radius.
	 *
	 * @param array      $dealers Cached dealers.
	 * @param string     $zip     Visitor zip, or an empty string.
	 * @param string     $state   Visitor state abbreviation, or an empty string.
	 * @param array|null $origin  Origin lat and lng when known.
	 * @return array
	 */
	private static function covered_dealers( $dealers, $zip, $state, $origin ) {
		$matches = array();
		$state   = LOW_DL_Zip_Manager::is_state_code( $state ) ? $state : '';

		foreach ( $dealers as $dealer ) {
			if ( ! is_array( $dealer ) || ! self::dealer_covers( $dealer, $zip, $state, $origin ) ) {
				continue;
			}

			$matches[] = self::public_dealer( $dealer, null );
		}

		return $matches;
	}

	/**
	 * Whether one dealer serves this zip, state, or point.
	 *
	 * @param array      $dealer Cached dealer.
	 * @param string     $zip    Visitor zip, or an empty string.
	 * @param string     $state  Visitor state abbreviation, or an empty string.
	 * @param array|null $origin Origin lat and lng when known.
	 * @return bool
	 */
	private static function dealer_covers( $dealer, $zip, $state, $origin ) {
		$codes = ( isset( $dealer['zip_codes'] ) && is_array( $dealer['zip_codes'] ) ) ? $dealer['zip_codes'] : array();

		if ( '' !== $zip && in_array( $zip, $codes, true ) ) {
			return true;
		}

		$states = ( isset( $dealer['service_states'] ) && is_array( $dealer['service_states'] ) ) ? $dealer['service_states'] : array();

		if ( '' !== $state && in_array( $state, $states, true ) ) {
			return true;
		}

		$radius = isset( $dealer['service_radius'] ) ? $dealer['service_radius'] : null;

		if ( ! is_numeric( $radius ) || (float) $radius <= 0 || ! is_array( $origin ) ) {
			return false;
		}

		$olat = isset( $origin['lat'] ) ? $origin['lat'] : null;
		$olng = isset( $origin['lng'] ) ? $origin['lng'] : null;
		$dlat = isset( $dealer['lat'] ) ? $dealer['lat'] : null;
		$dlng = isset( $dealer['lng'] ) ? $dealer['lng'] : null;

		if ( ! is_numeric( $olat ) || ! is_numeric( $olng ) || ! is_numeric( $dlat ) || ! is_numeric( $dlng ) ) {
			return false;
		}

		$distance = self::haversine( (float) $olat, (float) $olng, (float) $dlat, (float) $dlng, 'mi' );

		return $distance <= (float) $radius;
	}

	/**
	 * Local centroid only. A miss stays null and does not call the geocoder.
	 *
	 * @param string $zip Five-digit zip.
	 * @return array|null
	 */
	private static function centroid_origin( $zip ) {
		$found = LOW_DL_Centroid_Table::lookup( $zip );

		if ( ! is_array( $found ) || ! isset( $found['lat'], $found['lng'] ) || ! is_numeric( $found['lat'] ) || ! is_numeric( $found['lng'] ) ) {
			return null;
		}

		return array(
			'lat' => (float) $found['lat'],
			'lng' => (float) $found['lng'],
		);
	}

	/**
	 * Origin for a zip no dealer lists. Remote lookup only after the local table misses.
	 *
	 * @param string $zip Five-digit zip.
	 * @return array|WP_Error|null
	 */
	private static function origin_for_unmatched_zip( $zip ) {
		$cached = self::get_geocode_cache( 'zip', $zip );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$origin = self::interpret_geocode(
			LOW_DL_Geocoder::zip_to_coords(
				$zip,
				true,
				3.0,
				static function () {
					return self::enforce_rate_limit();
				}
			)
		);

		if ( is_array( $origin ) ) {
			self::set_geocode_cache( 'zip', $zip, $origin );
		}

		return $origin;
	}

	/**
	 * Origin for an address query.
	 *
	 * @param string $query Address text.
	 * @return array|WP_Error|null
	 */
	private static function origin_for_address( $query ) {
		$normalized = preg_replace( '/\s+/', ' ', (string) $query );
		$normalized = is_string( $normalized ) ? strtolower( trim( $normalized ) ) : strtolower( trim( (string) $query ) );
		$cached     = self::get_geocode_cache( 'addr', $normalized );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$origin = self::interpret_geocode(
			LOW_DL_Geocoder::geocode(
				$query,
				3.0,
				static function () {
					return self::enforce_rate_limit();
				}
			)
		);

		if ( is_array( $origin ) ) {
			self::set_geocode_cache( 'addr', $normalized, $origin );
		}

		return $origin;
	}

	/**
	 * Whether Use my location should match a zip list and a checked state.
	 *
	 * @return bool
	 */
	private static function location_matches_service_area() {
		return 1 === (int) LOW_DL_Settings::get( 'location_service_area' );
	}

	/**
	 * Zip and state for a visitor's coordinates.
	 *
	 * A lookup failure leaves both empty so the search still uses the radius.
	 *
	 * @param array $origin Lat and lng.
	 * @return array{zip: string, state: string}
	 */
	private static function place_for_coords( array $origin ) {
		$empty = array(
			'zip'   => '',
			'state' => '',
		);
		$key   = self::rounded_location_key( $origin );
		$cached = self::get_geocode_cache( 'rev', $key );

		if ( is_array( $cached ) ) {
			return array(
				'zip'   => ( isset( $cached['zip'] ) && is_string( $cached['zip'] ) ) ? $cached['zip'] : '',
				'state' => ( isset( $cached['state'] ) && is_string( $cached['state'] ) ) ? $cached['state'] : '',
			);
		}

		$place = LOW_DL_Geocoder::reverse_place(
			(float) $origin['lat'],
			(float) $origin['lng'],
			2.0,
			static function () {
				return self::enforce_rate_limit();
			}
		);

		if ( ! is_array( $place ) ) {
			return $empty;
		}

		$zip   = ( isset( $place['zip'] ) && is_string( $place['zip'] ) && preg_match( '/^\d{5}$/', $place['zip'] ) ) ? $place['zip'] : '';
		$state = ( isset( $place['state'] ) && is_string( $place['state'] ) && LOW_DL_Zip_Manager::is_state_code( $place['state'] ) ) ? $place['state'] : '';
		$found = array(
			'zip'   => $zip,
			'state' => $state,
		);

		if ( '' !== $zip || '' !== $state ) {
			self::set_geocode_cache(
				'rev',
				$key,
				array(
					'lat'   => (float) $origin['lat'],
					'lng'   => (float) $origin['lng'],
					'zip'   => $zip,
					'state' => $state,
				)
			);
		}

		return $found;
	}

	/**
	 * Origin from a validated "lat,lng" value.
	 *
	 * @param string $value Coordinate pair.
	 * @return array|null
	 */
	private static function origin_for_coords( $value ) {
		$parts = explode( ',', $value, 2 );

		if ( 2 !== count( $parts ) || ! is_numeric( $parts[0] ) || ! is_numeric( $parts[1] ) ) {
			return null;
		}

		return array(
			'lat' => (float) $parts[0],
			'lng' => (float) $parts[1],
		);
	}

	/**
	 * Turn a geocoder result into an origin, a not-found null, or a public error.
	 *
	 * @param mixed $result Geocoder return value.
	 * @return array|WP_Error|null
	 */
	private static function interpret_geocode( $result ) {
		if ( is_wp_error( $result ) ) {
			if ( 'rate_limited' === $result->get_error_code() ) {
				return new WP_Error(
					'geocoder_busy',
					__( 'The address lookup service is busy. Please try again in a moment.', 'low-dealer-locator' ),
					array( 'status' => 429 )
				);
			}

			return new WP_Error(
				'geocode_failed',
				__( 'We couldn\'t complete that lookup. Please try again later.', 'low-dealer-locator' ),
				array( 'status' => 502 )
			);
		}

		if ( ! is_array( $result ) || ! isset( $result['lat'], $result['lng'] ) || ! is_numeric( $result['lat'] ) || ! is_numeric( $result['lng'] ) ) {
			return null;
		}

		$origin = array(
			'lat' => (float) $result['lat'],
			'lng' => (float) $result['lng'],
		);

		if ( isset( $result['state'] ) && is_string( $result['state'] ) && LOW_DL_Zip_Manager::is_state_code( $result['state'] ) ) {
			$origin['state'] = $result['state'];
		}

		return $origin;
	}

	/**
	 * Requested result count from 1 to 50, or 0 when the request does not choose one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int
	 */
	private static function result_count( $request ) {
		$count = 0;

		if ( $request instanceof WP_REST_Request ) {
			$count = absint( $request->get_param( 'count' ) );
		}

		return self::limit_result_count( $count );
	}

	/**
	 * Keep a result count inside 1 to 50. Anything else returns 0.
	 *
	 * @param int $count Requested count.
	 * @return int
	 */
	private static function limit_result_count( $count ) {
		$count = absint( $count );

		if ( $count < 1 || $count > 50 ) {
			return 0;
		}

		return $count;
	}

	/**
	 * Nearest dealers that have coordinates.
	 *
	 * @param array $dealers Cached dealers.
	 * @param array $origin  Origin lat and lng.
	 * @param int   $count   Requested number of dealers, or 0 to use the setting.
	 * @return array
	 */
	private static function nearest_dealers( $dealers, $origin, $count = 0 ) {
		$settings = LOW_DL_Settings::get_all();
		$unit     = ( isset( $settings['distance_unit'] ) && 'km' === $settings['distance_unit'] ) ? 'km' : 'mi';
		$count    = self::limit_result_count( $count );

		if ( $count < 1 ) {
			$count = isset( $settings['nearest_count'] ) ? absint( $settings['nearest_count'] ) : 5;
			$count = self::limit_result_count( $count );
		}

		if ( $count < 1 ) {
			$count = 5;
		}

		$max = ( isset( $settings['max_distance'] ) && is_numeric( $settings['max_distance'] ) ) ? (float) $settings['max_distance'] : 0.0;

		if ( $max < 0 ) {
			$max = 0.0;
		}

		$rows = array();

		foreach ( $dealers as $dealer ) {
			if ( ! is_array( $dealer ) ) {
				continue;
			}

			$lat = isset( $dealer['lat'] ) ? $dealer['lat'] : null;
			$lng = isset( $dealer['lng'] ) ? $dealer['lng'] : null;

			if ( null === $lat || null === $lng || ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
				continue;
			}

			$distance = self::haversine( (float) $origin['lat'], (float) $origin['lng'], (float) $lat, (float) $lng, $unit );

			if ( $max > 0 && $distance > $max ) {
				continue;
			}

			$rows[] = array(
				'dealer'   => $dealer,
				'distance' => $distance,
				'id'       => isset( $dealer['id'] ) ? (int) $dealer['id'] : 0,
			);
		}

		usort(
			$rows,
			static function ( $a, $b ) {
				$by_distance = $a['distance'] <=> $b['distance'];

				if ( 0 !== $by_distance ) {
					return $by_distance;
				}

				return $a['id'] <=> $b['id'];
			}
		);

		$rows = array_slice( $rows, 0, $count );
		$out  = array();

		foreach ( $rows as $row ) {
			$out[] = self::public_dealer( $row['dealer'], round( $row['distance'], 1 ) );
		}

		return $out;
	}

	/**
	 * Great-circle distance. Radius is miles or kilometers from the unit setting.
	 *
	 * @param float  $lat1 Origin latitude.
	 * @param float  $lng1 Origin longitude.
	 * @param float  $lat2 Dealer latitude.
	 * @param float  $lng2 Dealer longitude.
	 * @param string $unit mi or km.
	 * @return float
	 */
	private static function haversine( $lat1, $lng1, $lat2, $lng2, $unit ) {
		$radius = ( 'km' === $unit ) ? 6371.0088 : 3958.8;
		$lat1   = deg2rad( $lat1 );
		$lat2   = deg2rad( $lat2 );
		$dlat   = $lat2 - $lat1;
		$dlng   = deg2rad( $lng2 - $lng1 );
		$h      = sin( $dlat / 2 ) * sin( $dlat / 2 ) + cos( $lat1 ) * cos( $lat2 ) * sin( $dlng / 2 ) * sin( $dlng / 2 );

		if ( $h > 1 ) {
			$h = 1;
		} elseif ( $h < 0 ) {
			$h = 0;
		}

		return 2 * $radius * asin( sqrt( $h ) );
	}

	/**
	 * Dealer row for search results: no zip list, plus distance.
	 *
	 * @param array      $dealer   Cached dealer.
	 * @param float|null $distance Miles or kilometers, or null for a zip match.
	 * @return array
	 */
	private static function public_dealer( $dealer, $distance ) {
		unset( $dealer['zip_codes'], $dealer['service_radius'], $dealer['service_states'] );

		$dealer['id']       = isset( $dealer['id'] ) ? (int) $dealer['id'] : 0;
		$point              = self::map_point_for_dealer( $dealer );
		$dealer['lat']      = is_array( $point ) ? $point[0] : null;
		$dealer['lng']      = is_array( $point ) ? $point[1] : null;
		$dealer['distance'] = ( null === $distance ) ? null : (float) $distance;

		return $dealer;
	}

	/**
	 * Pin location: saved coordinates, or the centroid of the dealer's own ZIP.
	 *
	 * @param array $dealer Cached dealer.
	 * @return array{0: float, 1: float}|null
	 */
	private static function map_point_for_dealer( array $dealer ) {
		$lat = self::coord_or_null( isset( $dealer['lat'] ) ? $dealer['lat'] : null );
		$lng = self::coord_or_null( isset( $dealer['lng'] ) ? $dealer['lng'] : null );

		if ( null !== $lat && null !== $lng ) {
			return array( $lat, $lng );
		}

		$zip = '';

		if ( isset( $dealer['address'] ) && is_array( $dealer['address'] ) && isset( $dealer['address']['zip'] ) && is_scalar( $dealer['address']['zip'] ) ) {
			$zip = (string) $dealer['address']['zip'];
		}

		if ( 1 !== preg_match( '/^(\d{5})/', $zip, $matches ) ) {
			return null;
		}

		$origin = self::centroid_origin( $matches[1] );

		if ( ! is_array( $origin ) ) {
			return null;
		}

		return array( (float) $origin['lat'], (float) $origin['lng'] );
	}

	/**
	 * Latitude or longitude as a float, or null when it is missing.
	 *
	 * @param mixed $value Stored coordinate.
	 * @return float|null
	 */
	private static function coord_or_null( $value ) {
		if ( null === $value || false === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}

		return (float) $value;
	}

	/**
	 * Search JSON body. An empty dealer list stays a JSON array.
	 *
	 * @param string     $mode     zip_match, nearest, or not_found.
	 * @param string     $type     Query type.
	 * @param string     $value    Query value.
	 * @param array|null $origin   Origin coordinates.
	 * @param string     $heading  Heading text.
	 * @param string     $message  Message text.
	 * @param array      $dealers  Public dealer rows.
	 * @param string     $label    Place to show for a coordinate search, such as a zip.
	 * @return array
	 */
	private static function search_payload( $mode, $type, $value, $origin, $heading, $message, $dealers, $label = '' ) {
		if ( is_array( $origin ) && isset( $origin['lat'], $origin['lng'] ) ) {
			$origin = array(
				'lat' => (float) $origin['lat'],
				'lng' => (float) $origin['lng'],
			);
		} else {
			$origin = null;
		}

		$unit = LOW_DL_Settings::get( 'distance_unit' );

		if ( 'km' !== $unit ) {
			$unit = 'mi';
		}

		$query = array(
			'type'  => $type,
			'value' => $value,
		);
		$label = trim( (string) $label );

		if ( '' !== $label ) {
			$query['label'] = $label;
		}

		return array(
			'mode'    => $mode,
			'query'   => $query,
			'origin'  => $origin,
			'unit'    => $unit,
			'heading' => (string) $heading,
			'message' => (string) $message,
			'dealers' => array_values( $dealers ),
		);
	}

	/**
	 * Ten remote lookups per minute per IP, unless a filter changes the limit.
	 *
	 * The window is set on the first hit and is not extended when the counter increments.
	 *
	 * @return true|WP_Error
	 */
	private static function enforce_rate_limit() {
		$limits = apply_filters(
			'low_dl_search_rate_limit',
			array(
				'max'    => 10,
				'window' => 60,
			)
		);
		$max    = 10;
		$window = 60;

		if ( is_array( $limits ) ) {
			if ( isset( $limits['max'] ) && is_numeric( $limits['max'] ) ) {
				$max = (int) $limits['max'];

				if ( $max < 1 ) {
					$max = 1;
				}
			}

			if ( isset( $limits['window'] ) && is_numeric( $limits['window'] ) ) {
				$window = (int) $limits['window'];

				if ( $window < 1 ) {
					$window = 1;
				}
			}
		}

		$key   = 'low_dl_rl_' . md5( self::client_ip() );
		$count = get_transient( $key );

		if ( false === $count || ! is_numeric( $count ) ) {
			set_transient( $key, 1, $window );
			return true;
		}

		$count     = (int) $count;
		$remaining = self::rate_limit_remaining( $key, $window );

		if ( $count >= $max ) {
			return new WP_Error(
				'rate_limited',
				__( 'Too many searches right now. Please wait a minute and try again.', 'low-dealer-locator' ),
				array(
					'status'      => 429,
					'retry_after' => $remaining,
				)
			);
		}

		set_transient( $key, $count + 1, $remaining );

		return true;
	}

	/**
	 * Seconds left on a rate-limit transient.
	 *
	 * @param string $key    Transient key.
	 * @param int    $window Fallback window.
	 * @return int
	 */
	private static function rate_limit_remaining( $key, $window ) {
		$timeout = get_option( '_transient_timeout_' . $key );

		if ( ! is_numeric( $timeout ) ) {
			return (int) $window;
		}

		$remaining = (int) $timeout - time();

		if ( $remaining < 1 ) {
			return 1;
		}

		return $remaining;
	}

	/**
	 * Client IP from REMOTE_ADDR, then the low_dl_client_ip filter.
	 *
	 * @return string
	 */
	private static function client_ip() {
		$ip = 'unknown';

		if ( isset( $_SERVER['REMOTE_ADDR'] ) && is_scalar( $_SERVER['REMOTE_ADDR'] ) ) {
			$raw   = sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) );
			$valid = rest_is_ip_address( $raw );

			if ( is_string( $valid ) && '' !== $valid ) {
				$ip = $valid;
			}
		}

		$filtered = apply_filters( 'low_dl_client_ip', $ip );

		if ( is_string( $filtered ) && '' !== $filtered ) {
			return $filtered;
		}

		return $ip;
	}

	/**
	 * Compact coordinate text for the query value.
	 *
	 * @param float $number Latitude or longitude.
	 * @return string
	 */
	private static function format_coord( $number ) {
		$formatted = rtrim( rtrim( sprintf( '%.8F', (float) $number ), '0' ), '.' );

		if ( '' === $formatted || '-' === $formatted || '-0' === $formatted ) {
			return '0';
		}

		return $formatted;
	}
}
