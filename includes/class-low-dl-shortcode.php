<?php
/**
 * Front-end locator shortcode and shared markup.
 *
 * @package LOW_Dealer_Locator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * [low_dealer_locator] and the markup the block and widget will reuse.
 */
class LOW_DL_Shortcode {

	/**
	 * How many locators this request has rendered.
	 *
	 * @var int
	 */
	private static $count = 0;

	/**
	 * Register the shortcode and the assets. Assets stay unqueued until render().
	 */
	public function __construct() {
		add_action( 'init', array( __CLASS__, 'register_shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_embed_script_rewrite' ) );
		add_filter( 'query_vars', array( __CLASS__, 'embed_script_query_vars' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'template_redirect', array( __CLASS__, 'render_embed_script' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'render_embed_request' ) );
	}

	/**
	 * Shortcode tag.
	 *
	 * @return void
	 */
	public static function register_shortcode() {
		add_shortcode( 'low_dealer_locator', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * Pretty URL for the public embed loader.
	 *
	 * @return void
	 */
	public static function register_embed_script_rewrite() {
		global $wp_rewrite;

		if ( ! $wp_rewrite instanceof WP_Rewrite ) {
			return;
		}

		add_rewrite_rule( '^embed\.js$', 'index.php?low_dl_embed_js=1', 'top' );
	}

	/**
	 * Query var for the embed loader rewrite.
	 *
	 * @param array $vars Public query vars.
	 * @return array
	 */
	public static function embed_script_query_vars( $vars ) {
		if ( ! is_array( $vars ) ) {
			$vars = array();
		}

		$vars[] = 'low_dl_embed_js';

		return $vars;
	}

	/**
	 * Register Leaflet and the locator assets. Does not enqueue them.
	 *
	 * @return void
	 */
	public static function register_assets() {
		wp_register_style(
			'low-dl-leaflet',
			LOW_DL_URL . 'assets/vendor/leaflet/leaflet.css',
			array(),
			self::asset_ver( 'assets/vendor/leaflet/leaflet.css' )
		);

		wp_register_script(
			'low-dl-leaflet',
			LOW_DL_URL . 'assets/vendor/leaflet/leaflet.js',
			array(),
			self::asset_ver( 'assets/vendor/leaflet/leaflet.js' ),
			true
		);

		wp_register_style(
			'low-dl-locator',
			LOW_DL_URL . 'assets/css/locator.css',
			array( 'low-dl-leaflet' ),
			self::asset_ver( 'assets/css/locator.css' )
		);

		wp_register_script(
			'low-dl-locator',
			LOW_DL_URL . 'assets/js/locator.js',
			array( 'low-dl-leaflet' ),
			self::asset_ver( 'assets/js/locator.js' ),
			true
		);
	}

	/**
	 * Cache-busting version for a plugin file. filemtime when the file is readable.
	 *
	 * @param string $relative Path under the plugin directory.
	 * @return string
	 */
	public static function asset_ver( $relative ) {
		$path = LOW_DL_PATH . ltrim( str_replace( '\\', '/', (string) $relative ), '/' );

		if ( is_readable( $path ) ) {
			$mtime = filemtime( $path );

			if ( $mtime ) {
				return (string) $mtime;
			}
		}

		return LOW_DL_VERSION;
	}

	/**
	 * Shortcode callback.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		if ( ! is_array( $atts ) ) {
			$atts = array();
		}

		return self::render( $atts );
	}

	/**
	 * Locator shell. Used by the shortcode now and by the block and widget later.
	 *
	 * @param array $atts height and zoom, both optional.
	 * @return string
	 */
	public static function render( $atts = array() ) {
		if ( ! is_array( $atts ) ) {
			$atts = array();
		}

		$atts = shortcode_atts(
			array(
				'height'        => '',
				'zoom'          => '',
				'sticky'        => '',
				'sticky_offset' => '',
			),
			$atts,
			'low_dealer_locator'
		);

		$settings = LOW_DL_Settings::get_all();
		$height   = self::map_height( $settings );
		$zoom     = self::map_zoom( $settings );
		$override_height = self::height_override( $atts['height'] );
		$override_zoom   = self::zoom_override( $atts['zoom'] );

		if ( null !== $override_height ) {
			$height = $override_height;
		}

		if ( null !== $override_zoom ) {
			$zoom = $override_zoom;
		}

		self::register_assets();
		wp_enqueue_style( 'low-dl-leaflet' );
		wp_enqueue_style( 'low-dl-locator' );
		wp_enqueue_script( 'low-dl-leaflet' );
		wp_enqueue_script( 'low-dl-locator' );

		++self::$count;

		$id           = 'low-dl-locator-' . self::$count;
		$input        = 'low-dl-q-' . self::$count;
		$color        = self::hex_color( $settings, 'marker_color', '#d9480f' );
		$searched     = self::hex_color( $settings, 'searched_marker_color', '#1c7ed6' );
		$marker_style = self::marker_style( $settings );
		$marker_image = self::marker_image( $settings );
		$pin_base     = trailingslashit( LOW_DL_URL . 'assets/vendor/leaflet/images' );
		$unit         = ( isset( $settings['distance_unit'] ) && 'km' === $settings['distance_unit'] ) ? 'km' : 'mi';
		$tile         = self::tile_url( $settings );
		$i18n         = self::i18n_strings();
		$json         = wp_json_encode( $i18n );

		if ( ! is_string( $json ) ) {
			$json = '{}';
		}

		$style = '--low-dl-map-height:' . (int) $height . 'px;--low-dl-marker:' . $color . ';--low-dl-searched:' . $searched;

		$html  = '<div id="' . esc_attr( $id ) . '" class="low-dl-locator"';
		$html .= ' style="' . esc_attr( $style ) . '"';

		if ( '0' === (string) $atts['sticky'] ) {
			$html .= ' data-sticky="0"';
		}

		$sticky_offset = self::sticky_offset_attr( $atts['sticky_offset'] );

		if ( null !== $sticky_offset ) {
			$html .= ' data-sticky-offset="' . esc_attr( (string) $sticky_offset ) . '"';
		}
		$html .= ' data-search-url="' . esc_url( rest_url( LOW_DL_REST::NAMESPACE . '/search' ) ) . '"';
		$html .= ' data-dealers-url="' . esc_url( rest_url( LOW_DL_REST::NAMESPACE . '/dealers' ) ) . '"';
		$html .= ' data-zoom="' . esc_attr( (string) (int) $zoom ) . '"';
		$html .= ' data-unit="' . esc_attr( $unit ) . '"';
		// esc_attr keeps {z} {x} {y}. esc_url would strip the braces.
		$html .= ' data-tile-url="' . esc_attr( $tile ) . '"';
		$html .= ' data-attribution="' . esc_attr( self::attribution( $settings ) ) . '"';
		$html .= ' data-marker-style="' . esc_attr( $marker_style ) . '"';
		$html .= ' data-marker-image="' . esc_url( $marker_image['url'] ) . '"';
		$html .= ' data-marker-image-width="' . esc_attr( (string) $marker_image['width'] ) . '"';
		$html .= ' data-marker-image-height="' . esc_attr( (string) $marker_image['height'] ) . '"';
		$html .= ' data-pin-icon="' . esc_url( $pin_base . 'marker-icon.png' ) . '"';
		$html .= ' data-pin-icon-2x="' . esc_url( $pin_base . 'marker-icon-2x.png' ) . '"';
		$html .= ' data-pin-shadow="' . esc_url( $pin_base . 'marker-shadow.png' ) . '"';
		$html .= ' data-i18n="' . esc_attr( $json ) . '">';

		$html .= '<form class="low-dl-form" role="search">';
		$html .= '<button type="button" class="low-dl-geo" hidden>' . esc_html( $i18n['use_location'] ) . '</button>';
		$html .= '<label class="low-dl-sr-only" for="' . esc_attr( $input ) . '">' . esc_html__( 'Zip code or address', 'low-dealer-locator' ) . '</label>';
		$html .= '<input type="text" id="' . esc_attr( $input ) . '" name="q" autocomplete="off" maxlength="200"';
		$html .= ' placeholder="' . esc_attr( $i18n['search_placeholder'] ) . '" />';
		$html .= '<button type="submit">' . esc_html( $i18n['search_button'] ) . '</button>';
		$html .= self::result_count_control( $settings );
		$html .= '</form>';

		$html .= '<div class="low-dl-message" role="status" aria-live="polite"></div>';

		$html .= '<div class="low-dl-body">';
		$html .= '<div class="low-dl-results">';
		$html .= '<p class="low-dl-start">' . esc_html( $i18n['start_hint'] ) . '</p>';
		$html .= '<h2 aria-live="off"></h2>';
		$html .= '<ul></ul>';
		$html .= '</div>';
		$html .= '<div class="low-dl-map" role="region" aria-label="' . esc_attr( $i18n['map_label'] ) . '"></div>';
		$html .= '<div class="low-dl-loading" hidden>';
		$html .= '<div class="low-dl-spinner" role="status" aria-live="polite">';
		$html .= '<span class="low-dl-sr-only">' . esc_html( $i18n['searching'] ) . '</span>';
		$html .= '</div>';
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<noscript>' . esc_html__( 'The dealer locator needs JavaScript. Please enable it to search for dealers.', 'low-dealer-locator' ) . '</noscript>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Public address that shows only the locator, for use in an iframe.
	 *
	 * @return string
	 */
	public static function embed_url() {
		return add_query_arg( 'low_dl_embed', '1', home_url( '/' ) );
	}

	/**
	 * Public address of the embed loader WordPress serves at /embed.js.
	 *
	 * @return string
	 */
	public static function embed_script_url() {
		return home_url( '/embed.js' );
	}

	/**
	 * Whether this request is for the public embed loader.
	 *
	 * @return bool
	 */
	public static function is_embed_script_request() {
		$flag = get_query_var( 'low_dl_embed_js' );

		if ( is_scalar( $flag ) && '1' === (string) $flag ) {
			return true;
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- public path check, not a form action.
		$path = is_string( $uri ) ? wp_parse_url( $uri, PHP_URL_PATH ) : '';

		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}

		return (bool) preg_match( '#/embed\.js$#', untrailingslashit( $path ) );
	}

	/**
	 * Output assets/embed.js at /embed.js with a short public cache.
	 *
	 * @return void
	 */
	public static function render_embed_script() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( ! self::is_embed_script_request() ) {
			return;
		}

		$file = LOW_DL_PATH . 'assets/embed.js';

		if ( ! is_readable( $file ) ) {
			status_header( 404 );
			exit;
		}

		$mtime = filemtime( $file );
		$size  = filesize( $file );
		$hash  = hash_file( 'sha256', $file );

		if ( false === $mtime || false === $size || ! is_string( $hash ) || '' === $hash ) {
			status_header( 500 );
			exit;
		}

		$etag     = '"' . hash( 'sha256', (string) $mtime . ':' . (string) $size . ':' . $hash ) . '"';
		$incoming = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ETag compare, not a form action.

		header_remove( 'X-Frame-Options' );
		header( 'Content-Type: application/javascript; charset=utf-8' );
		header( 'Cache-Control: public, max-age=3600, stale-while-revalidate=86400' );
		header( 'ETag: ' . $etag );
		header( 'X-Robots-Tag: noindex' );

		if ( self::etag_matches( $incoming, $etag ) ) {
			status_header( 304 );
			exit;
		}

		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- public plugin file, not user-uploaded.
		exit;
	}

	/**
	 * Whether If-None-Match includes this ETag.
	 *
	 * @param string $incoming If-None-Match header.
	 * @param string $etag     Quoted ETag.
	 * @return bool
	 */
	private static function etag_matches( $incoming, $etag ) {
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
	 * Snippet another site pastes to show the locator.
	 *
	 * @return string
	 */
	public static function embed_code() {
		return '<div class="low-dl-embed" style="width:100%;min-height:560px"></div>' . "\n" . '<script async src="' . esc_url( self::embed_script_url() ) . '"></script>';
	}

	/**
	 * Print a page that is only the locator when ?low_dl_embed=1 is requested.
	 *
	 * @return void
	 */
	public static function render_embed_request() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		$flag = isset( $_GET['low_dl_embed'] ) ? wp_unslash( $_GET['low_dl_embed'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public display flag, not a form action.

		if ( ! is_scalar( $flag ) || '1' !== (string) $flag ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		header_remove( 'X-Frame-Options' );

		header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ) );
		header( 'Content-Security-Policy: frame-ancestors *' );
		header( 'X-Robots-Tag: noindex' );
		header( 'Cache-Control: no-store' );

		self::register_assets();
		$markup = self::render( array() );
		$language = get_bloginfo( 'language' );

		if ( ! is_string( $language ) || '' === $language ) {
			$language = 'en';
		}

		echo '<!DOCTYPE html>';
		echo '<html class="low-dl-embedded" lang="' . esc_attr( $language ) . '">';
		echo '<head>';
		echo '<meta charset="' . esc_attr( get_bloginfo( 'charset' ) ) . '" />';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1" />';
		echo '<meta name="robots" content="noindex" />';
		echo '<title>' . esc_html__( 'Dealer locator', 'low-dealer-locator' ) . '</title>';
		wp_print_styles( array( 'low-dl-leaflet', 'low-dl-locator' ) );
		echo '<style>html,body{margin:0;height:auto;min-height:0}body{padding:0;font:16px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;color:#1d2327}.low-dl-locator{height:auto;min-height:0;padding:12px}</style>';
		echo '</head><body>';
		echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes its own markup.
		wp_print_scripts( array( 'low-dl-leaflet', 'low-dl-locator' ) );
		echo '</body></html>';
		exit;
	}

	/**
	 * Results menu. The Locator setting is selected, and 5, 10, 25, and 50 are always offered.
	 *
	 * @param array $settings Saved settings.
	 * @return string
	 */
	private static function result_count_control( $settings ) {
		$selected = isset( $settings['nearest_count'] ) ? absint( $settings['nearest_count'] ) : 5;

		if ( $selected < 1 || $selected > 50 ) {
			$selected = 5;
		}

		$choices = array( 5, 10, 25, 50 );

		if ( ! in_array( $selected, $choices, true ) ) {
			$choices[] = $selected;
			sort( $choices, SORT_NUMERIC );
		}

		$html  = '<label class="low-dl-count">';
		$html .= '<span>' . esc_html__( 'Show', 'low-dealer-locator' ) . '</span>';
		$html .= '<select name="count">';

		foreach ( $choices as $choice ) {
			$html .= '<option value="' . esc_attr( (string) $choice ) . '"' . selected( $selected, $choice, false ) . '>';
			$html .= esc_html( (string) $choice );
			$html .= '</option>';
		}

		$html .= '</select></label>';

		return $html;
	}

	/**
	 * Map height from settings, limited to the allowed range.
	 *
	 * @param array $settings Saved settings.
	 * @return int
	 */
	private static function map_height( $settings ) {
		$height = isset( $settings['map_height'] ) ? absint( $settings['map_height'] ) : 450;

		if ( $height < 200 || $height > 1200 ) {
			return 450;
		}

		return $height;
	}

	/**
	 * Default zoom from settings, limited to the allowed range.
	 *
	 * @param array $settings Saved settings.
	 * @return int
	 */
	private static function map_zoom( $settings ) {
		$zoom = isset( $settings['default_zoom'] ) ? absint( $settings['default_zoom'] ) : 4;

		if ( $zoom < 1 || $zoom > 18 ) {
			return 4;
		}

		return $zoom;
	}

	/**
	 * Shortcode sticky_offset when it is 0 to 400 pixels.
	 *
	 * @param mixed $value Attribute value.
	 * @return int|null
	 */
	private static function sticky_offset_attr( $value ) {
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( ! preg_match( '/^\d+$/', $value ) ) {
			return null;
		}

		$offset = (int) $value;

		if ( $offset < 0 || $offset > 400 ) {
			return null;
		}

		return $offset;
	}

	/**
	 * Shortcode height when it is all digits and inside 200 to 1200.
	 *
	 * @param mixed $value Attribute value.
	 * @return int|null
	 */
	private static function height_override( $value ) {
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( ! preg_match( '/^\d+$/', $value ) ) {
			return null;
		}

		$height = (int) $value;

		if ( $height < 200 || $height > 1200 ) {
			return null;
		}

		return $height;
	}

	/**
	 * Shortcode zoom when it is between 1 and 18.
	 *
	 * @param mixed $value Attribute value.
	 * @return int|null
	 */
	private static function zoom_override( $value ) {
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( '' === $value || ! is_numeric( $value ) ) {
			return null;
		}

		$zoom = (int) $value;

		if ( (float) $zoom !== (float) $value || $zoom < 1 || $zoom > 18 ) {
			return null;
		}

		return $zoom;
	}

	/**
	 * Dealer marker style.
	 *
	 * @param array $settings Saved settings.
	 * @return string
	 */
	private static function marker_style( $settings ) {
		$style = isset( $settings['marker_style'] ) ? $settings['marker_style'] : 'circle';

		if ( ! is_string( $style ) || ! in_array( $style, array( 'circle', 'pin', 'image' ), true ) ) {
			return 'circle';
		}

		return $style;
	}

	/**
	 * Uploaded dealer marker, scaled so the long side matches the saved size.
	 *
	 * @param array $settings Saved settings.
	 * @return array{url: string, width: int, height: int}
	 */
	private static function marker_image( $settings ) {
		$empty = array(
			'url'    => '',
			'width'  => 0,
			'height' => 0,
		);
		$id    = isset( $settings['marker_image_id'] ) ? absint( $settings['marker_image_id'] ) : 0;

		if ( $id < 1 || ! wp_attachment_is_image( $id ) ) {
			return $empty;
		}

		$src = wp_get_attachment_image_src( $id, 'full' );

		if ( ! is_array( $src ) || empty( $src[0] ) || ! is_string( $src[0] ) ) {
			return $empty;
		}

		$width  = isset( $src[1] ) ? (int) $src[1] : 0;
		$height = isset( $src[2] ) ? (int) $src[2] : 0;

		if ( $width < 1 || $height < 1 ) {
			$width  = 32;
			$height = 32;
		}

		$size = isset( $settings['marker_image_size'] ) ? absint( $settings['marker_image_size'] ) : 48;

		if ( $size < 16 || $size > 128 ) {
			$size = 48;
		}

		$longest = max( $width, $height );
		$scale   = $size / $longest;
		$width   = max( 1, (int) round( $width * $scale ) );
		$height  = max( 1, (int) round( $height * $scale ) );

		return array(
			'url'    => $src[0],
			'width'  => $width,
			'height' => $height,
		);
	}

	/**
	 * A saved hex color, or the fallback.
	 *
	 * @param array  $settings Saved settings.
	 * @param string $key      Setting key.
	 * @param string $fallback Six-digit hex color.
	 * @return string
	 */
	private static function hex_color( $settings, $key, $fallback ) {
		$color = isset( $settings[ $key ] ) ? $settings[ $key ] : '';

		if ( ! is_string( $color ) || 1 !== preg_match( '/^#([a-fA-F0-9]{3}){1,2}$/', $color ) ) {
			return $fallback;
		}

		return strtolower( $color );
	}

	/**
	 * Tile template. Braces are left intact.
	 *
	 * @param array $settings Saved settings.
	 * @return string
	 */
	private static function tile_url( $settings ) {
		$default = (string) LOW_DL_Settings::defaults()['tile_url'];
		$url     = isset( $settings['tile_url'] ) ? $settings['tile_url'] : '';

		if ( ! is_string( $url ) || '' === $url ) {
			return $default;
		}

		if ( false === strpos( $url, '{z}' ) || false === strpos( $url, '{x}' ) || false === strpos( $url, '{y}' ) ) {
			return $default;
		}

		return $url;
	}

	/**
	 * OpenStreetMap credit, plus any extra attribution the site added.
	 *
	 * The OpenStreetMap credit is always present.
	 *
	 * @param array $settings Saved settings.
	 * @return string
	 */
	private static function attribution( $settings ) {
		$credit = '© OpenStreetMap contributors';
		$extra  = isset( $settings['tile_attribution'] ) ? $settings['tile_attribution'] : '';

		if ( ! is_string( $extra ) ) {
			return $credit;
		}

		$extra = trim( $extra );

		if ( '' === $extra ) {
			return $credit;
		}

		return $credit . ' | ' . $extra;
	}

	/**
	 * Strings the front-end script will read from data-i18n.
	 *
	 * @return array<string, string>
	 */
	private static function i18n_strings() {
		return array(
			'search_placeholder'  => __( 'Zip code or address', 'low-dealer-locator' ),
			'search_button'       => __( 'Search', 'low-dealer-locator' ),
			'use_location'        => __( 'Use my location', 'low-dealer-locator' ),
			'locating'            => __( 'Finding your location...', 'low-dealer-locator' ),
			'location_error'      => __( 'Your location could not be read. Please try again or search by zip code or address.', 'low-dealer-locator' ),
			'location_insecure'   => __( 'Location is only available on a secure page.', 'low-dealer-locator' ),
			'searching'           => __( 'Searching...', 'low-dealer-locator' ),
			'network_error'       => __( 'We could not complete that search. Please try again.', 'low-dealer-locator' ),
			'invalid_zip'         => __( 'Please enter a valid 5-digit zip code.', 'low-dealer-locator' ),
			'empty_input'         => __( 'Please enter a zip code or an address.', 'low-dealer-locator' ),
			'start_hint'          => __( 'Use the search field to enter a location or the Use my location button to see results from your current location.', 'low-dealer-locator' ),
			'results_count_one'   => __( '1 dealer', 'low-dealer-locator' ),
			'results_count_many'  => __( '%d dealers', 'low-dealer-locator' ),
			'distance_away'       => __( '%s away', 'low-dealer-locator' ),
			'unit_mi'             => __( 'mi', 'low-dealer-locator' ),
			'unit_km'             => __( 'km', 'low-dealer-locator' ),
			'phone'               => __( 'Phone', 'low-dealer-locator' ),
			'website'             => __( 'Website', 'low-dealer-locator' ),
			'email'               => __( 'Email', 'low-dealer-locator' ),
			'view_on_map'         => __( 'View on map', 'low-dealer-locator' ),
			'map_label'           => __( 'Dealer map', 'low-dealer-locator' ),
			'searched_location'   => __( 'Searched location', 'low-dealer-locator' ),
		);
	}
}
