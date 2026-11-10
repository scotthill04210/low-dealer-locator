<?php
/**
 * Front-end service area form.
 *
 * @package LOW_Dealer_Locator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * [low_dealer_service_area] edits the dealer post that contains the shortcode.
 */
class LOW_DL_Service_Area {

	/**
	 * How many forms this request has rendered.
	 *
	 * @var int
	 */
	private static $count = 0;

	/**
	 * Whether this request already printed the assets directly.
	 *
	 * @var bool
	 */
	private static $assets_printed = false;

	/**
	 * Register the shortcode, assets, and save handler.
	 *
	 * The shortcode is registered immediately so another plugin can call
	 * do_shortcode() after this plugin has loaded.
	 */
	public function __construct() {
		self::register_shortcode();
		add_action( 'init', array( __CLASS__, 'register_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'admin_post_low_dl_save_service_area', array( $this, 'handle_save' ) );
	}

	/**
	 * Shortcode tag.
	 *
	 * @return void
	 */
	public static function register_shortcode() {
		add_shortcode( 'low_dealer_service_area', array( __CLASS__, 'shortcode' ) );
	}

	/**
	 * Register assets. Does not enqueue them.
	 *
	 * @return void
	 */
	public static function register_assets() {
		wp_register_style(
			'low-dl-service-area',
			LOW_DL_URL . 'assets/css/service-area.css',
			array(),
			LOW_DL_VERSION
		);

		wp_register_script(
			'low-dl-service-area',
			LOW_DL_URL . 'assets/js/service-area.js',
			array(),
			LOW_DL_VERSION,
			true
		);
	}

	/**
	 * Shortcode callback.
	 *
	 * id or post_id selects the dealer when another plugin renders the shortcode
	 * away from that dealer's page. With neither, the current dealer post is used.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$post = self::dealer_from_atts( $atts );

		if ( ! ( $post instanceof WP_Post ) ) {
			return '';
		}

		if ( ! in_array( $post->post_type, LOW_DL_Settings::get_dealer_post_types(), true ) ) {
			if ( LOW_DL_Settings::user_can_use_service_area() ) {
				return '<p class="low-dl-area-note">' . esc_html__( 'Dealer Service Area belongs on a dealer. Pass that dealer’s id when another plugin shows this shortcode.', 'low-dealer-locator' ) . '</p>';
			}

			return '';
		}

		if ( ! LOW_DL_Settings::user_can_use_service_area() ) {
			return '';
		}

		$assets = self::asset_tags();
		$return = self::form_return_url( $post->ID );

		++self::$count;

		$index   = self::$count;
		$unit    = LOW_DL_Zip_Manager::distance_unit();
		$radius  = LOW_DL_Zip_Manager::radius_input_value( $post->ID, $unit );
		$states  = LOW_DL_Zip_Manager::get_states( $post->ID );
		$zips    = LOW_DL_Zip_Manager::get_zips( $post->ID );
		$maximum = ( 'km' === $unit ) ? (int) floor( LOW_DL_Zip_Manager::MAX_RADIUS_MILES * LOW_DL_Zip_Manager::KM_PER_MILE ) : LOW_DL_Zip_Manager::MAX_RADIUS_MILES;
		$dialog  = 'low-dl-area-dialog-' . $index;
		$radius_id = 'low-dl-area-radius-' . $index;
		$zip_id    = 'low-dl-area-zips-' . $index;
		$lat_id    = 'low-dl-area-lat-' . $index;
		$lng_id    = 'low-dl-area-lng-' . $index;
		$title     = self::plain_title( $post );
		$status    = self::status_for( $post->ID );
		$coords    = self::coordinate_fields( $post->ID );

		ob_start();
		?>
		<div class="low-dl-area">
			<?php if ( '' !== $status['message'] ) : ?>
				<p class="low-dl-area-status" role="status"><?php echo esc_html( $status['message'] ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $status['invalid'] ) ) : ?>
				<p class="low-dl-area-warning" role="status">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: comma-separated values that were skipped. */
							__( 'These values are not zip codes and were not saved: %s', 'low-dealer-locator' ),
							implode( ', ', $status['invalid'] )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( '' !== $status['coords'] ) : ?>
				<p class="low-dl-area-warning" role="status"><?php echo esc_html( $status['coords'] ); ?></p>
			<?php endif; ?>
			<button type="button" class="low-dl-area-open" aria-haspopup="dialog" aria-controls="<?php echo esc_attr( $dialog ); ?>">
				<i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
				<?php echo esc_html__( 'Dealer Service Area', 'low-dealer-locator' ); ?>
			</button>
			<dialog id="<?php echo esc_attr( $dialog ); ?>" class="low-dl-area-dialog" aria-labelledby="<?php echo esc_attr( $dialog ); ?>-title">
				<form class="low-dl-area-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="low_dl_save_service_area" />
					<input type="hidden" name="low_dl_service_post" value="<?php echo esc_attr( (string) $post->ID ); ?>" />
					<input type="hidden" name="low_dl_service_return" value="<?php echo esc_attr( $return ); ?>" />
					<?php wp_nonce_field( 'low_dl_save_service_area_' . $post->ID, 'low_dl_service_area_nonce' ); ?>
					<div class="low-dl-area-fields">
						<h2 id="<?php echo esc_attr( $dialog ); ?>-title">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: dealer name. */
									__( 'Service area for %s', 'low-dealer-locator' ),
									$title
								)
							);
							?>
						</h2>
						<p class="low-dl-area-help">
							<?php echo esc_html__( 'A visitor matches this dealer when any of these apply: the zip is listed, the search point is inside the radius, or the zip is in a checked state.', 'low-dealer-locator' ); ?>
						</p>
						<div class="low-dl-area-radius">
							<label for="<?php echo esc_attr( $radius_id ); ?>">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: distance unit name, miles or kilometers. */
										__( 'Radius (%s)', 'low-dealer-locator' ),
										'km' === $unit ? __( 'kilometers', 'low-dealer-locator' ) : __( 'miles', 'low-dealer-locator' )
									)
								);
								?>
							</label>
							<input
								type="number"
								id="<?php echo esc_attr( $radius_id ); ?>"
								name="low_dl_service_radius"
								value="<?php echo esc_attr( $radius ); ?>"
								min="0"
								max="<?php echo esc_attr( (string) $maximum ); ?>"
								step="0.1"
								inputmode="decimal"
							/>
							<p class="low-dl-area-help">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: maximum radius, including the unit. */
										__( 'Distance from this dealer\'s address. Leave blank for no radius. %s maximum. The dealer needs map coordinates for a radius to match.', 'low-dealer-locator' ),
										sprintf(
											'km' === $unit ? __( '%s kilometers', 'low-dealer-locator' ) : __( '%s miles', 'low-dealer-locator' ),
											(string) $maximum
										)
									)
								);
								?>
							</p>
						</div>
						<fieldset class="low-dl-area-states">
							<legend><?php echo esc_html__( 'States', 'low-dealer-locator' ); ?></legend>
							<p class="low-dl-area-help">
								<?php echo esc_html__( 'Check each US state this dealer serves. A visitor zip in a checked state matches. Canadian provinces are not available.', 'low-dealer-locator' ); ?>
							</p>
							<div class="low-dl-area-state-list">
								<?php foreach ( LOW_DL_Zip_Manager::state_choices() as $code => $label ) : ?>
									<label>
										<input
											type="checkbox"
											name="low_dl_service_states[]"
											value="<?php echo esc_attr( $code ); ?>"
											<?php checked( in_array( $code, $states, true ) ); ?>
										/>
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: state name, 2: USPS abbreviation. */
												__( '%1$s (%2$s)', 'low-dealer-locator' ),
												$label,
												$code
											)
										);
										?>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>
						<div class="low-dl-area-zips">
							<label for="<?php echo esc_attr( $zip_id ); ?>"><?php echo esc_html__( 'Zip codes', 'low-dealer-locator' ); ?></label>
							<textarea id="<?php echo esc_attr( $zip_id ); ?>" name="low_dl_zip_input" rows="8"><?php echo esc_textarea( implode( "\n", $zips ) ); ?></textarea>
							<p class="low-dl-area-help">
								<?php echo esc_html__( 'Enter zip codes separated by commas, spaces, or new lines. Duplicates are removed.', 'low-dealer-locator' ); ?>
							</p>
							<p class="low-dl-area-count">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %d: number of saved zip codes. */
										_n( '%d zip code saved', '%d zip codes saved', count( $zips ), 'low-dealer-locator' ),
										count( $zips )
									)
								);
								?>
							</p>
						</div>
						<?php if ( $coords['show'] ) : ?>
							<div class="low-dl-area-coords">
								<div>
									<label for="<?php echo esc_attr( $lat_id ); ?>"><?php echo esc_html__( 'Latitude', 'low-dealer-locator' ); ?></label>
									<input type="text" id="<?php echo esc_attr( $lat_id ); ?>" name="low_dl_service_lat" value="<?php echo esc_attr( $coords['lat'] ); ?>" inputmode="decimal" />
								</div>
								<div>
									<label for="<?php echo esc_attr( $lng_id ); ?>"><?php echo esc_html__( 'Longitude', 'low-dealer-locator' ); ?></label>
									<input type="text" id="<?php echo esc_attr( $lng_id ); ?>" name="low_dl_service_lng" value="<?php echo esc_attr( $coords['lng'] ); ?>" inputmode="decimal" />
								</div>
								<p class="low-dl-area-help">
									<?php
									echo wp_kses(
										sprintf(
											/* translators: %s: URL of a free latitude and longitude lookup. */
											__( 'Optional. Enter both to place this dealer on the map yourself. The address lookup will not replace them. Leave both blank to remove your values. <a href="%s" target="_blank" rel="noopener noreferrer">Find coordinates</a> free on OpenStreetMap.', 'low-dealer-locator' ),
											esc_url( 'https://nominatim.openstreetmap.org/ui/search.html' )
										),
										array(
											'a' => array(
												'href'   => array(),
												'target' => array(),
												'rel'    => array(),
											),
										)
									);
									?>
								</p>
							</div>
						<?php endif; ?>
					</div>
					<div class="low-dl-area-actions">
						<button type="submit"><?php echo esc_html__( 'Save service area', 'low-dealer-locator' ); ?></button>
						<button type="button" class="low-dl-area-close"><?php echo esc_html__( 'Close', 'low-dealer-locator' ); ?></button>
					</div>
				</form>
			</dialog>
		</div>
		<?php echo $assets; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- asset_tags() escapes the URLs. ?>
		<?php

		$html = ob_get_clean();

		return is_string( $html ) ? $html : '';
	}

	/**
	 * Save the posted service area and return to the page that showed the form.
	 *
	 * @return void
	 */
	public function handle_save() {
		$post_id = isset( $_POST['low_dl_service_post'] ) ? absint( wp_unslash( $_POST['low_dl_service_post'] ) ) : 0;
		$nonce   = isset( $_POST['low_dl_service_area_nonce'] ) ? wp_unslash( $_POST['low_dl_service_area_nonce'] ) : '';

		if ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'low_dl_save_service_area_' . $post_id ) ) {
			wp_die( esc_html__( 'The service area form expired. Reload the dealer and try again.', 'low-dealer-locator' ), '', array( 'response' => 403 ) );
		}

		$post = get_post( $post_id );

		if ( ! ( $post instanceof WP_Post ) || ! in_array( $post->post_type, LOW_DL_Settings::get_dealer_post_types(), true ) || ! LOW_DL_Settings::user_can_use_service_area() ) {
			wp_die( esc_html__( 'You are not allowed to edit this dealer.', 'low-dealer-locator' ), '', array( 'response' => 403 ) );
		}

		$radius = isset( $_POST['low_dl_service_radius'] ) ? wp_unslash( $_POST['low_dl_service_radius'] ) : '';
		$states = isset( $_POST['low_dl_service_states'] ) ? wp_unslash( $_POST['low_dl_service_states'] ) : array();
		$zips   = isset( $_POST['low_dl_zip_input'] ) ? wp_unslash( $_POST['low_dl_zip_input'] ) : '';

		if ( ! is_string( $zips ) ) {
			$zips = '';
		}

		$invalid = LOW_DL_Zip_Manager::save_service_area( $post_id, $radius, $states, sanitize_textarea_field( $zips ) );

		if ( ! empty( $invalid ) ) {
			set_transient( self::invalid_key( $post_id ), $invalid, 60 );
		} else {
			delete_transient( self::invalid_key( $post_id ) );
		}

		$lat = isset( $_POST['low_dl_service_lat'] ) ? wp_unslash( $_POST['low_dl_service_lat'] ) : null;
		$lng = isset( $_POST['low_dl_service_lng'] ) ? wp_unslash( $_POST['low_dl_service_lng'] ) : null;

		if ( null !== $lat || null !== $lng ) {
			$saved = self::save_coordinates( $post_id, $lat, $lng );

			if ( 'invalid' === $saved ) {
				set_transient( self::coord_key( $post_id ), '1', 60 );
			} else {
				delete_transient( self::coord_key( $post_id ) );
			}
		}

		$fallback = get_permalink( $post_id );

		if ( ! is_string( $fallback ) || '' === $fallback ) {
			$fallback = home_url( '/' );
		}

		$posted = isset( $_POST['low_dl_service_return'] ) ? wp_unslash( $_POST['low_dl_service_return'] ) : '';
		$return = is_string( $posted ) ? $posted : '';
		$url    = wp_validate_redirect( $return, $fallback );

		wp_safe_redirect( add_query_arg( 'low_dl_area', 'saved', $url ) );
		exit;
	}

	/**
	 * Dealer selected by the shortcode, a filter, or the post being viewed.
	 *
	 * @param mixed $atts Shortcode attributes.
	 * @return WP_Post|null
	 */
	private static function dealer_from_atts( $atts ) {
		if ( ! is_array( $atts ) ) {
			$atts = array();
		}

		$atts = shortcode_atts(
			array(
				'id'      => '',
				'post_id' => '',
			),
			$atts,
			'low_dealer_service_area'
		);

		$requested = absint( $atts['id'] );

		if ( $requested < 1 ) {
			$requested = absint( $atts['post_id'] );
		}

		/**
		 * Filters the dealer edited by [low_dealer_service_area].
		 *
		 * Another plugin can return a dealer ID when it renders the shortcode
		 * away from that dealer's page. Return 0 to keep the attribute or the
		 * current post.
		 *
		 * @param int   $post_id Dealer ID from the shortcode, or 0.
		 * @param array $atts    Shortcode attributes.
		 */
		$filtered = apply_filters( 'low_dl_service_area_post_id', $requested, $atts );
		$post_id  = is_scalar( $filtered ) ? absint( $filtered ) : 0;

		if ( $post_id < 1 ) {
			$post_id = $requested;
		}

		if ( $post_id > 0 ) {
			$post = get_post( $post_id );

			return ( $post instanceof WP_Post ) ? $post : null;
		}

		$post = get_post();

		if ( $post instanceof WP_Post && self::is_dealer( $post ) ) {
			return $post;
		}

		$queried = get_queried_object();

		if ( $queried instanceof WP_Post && self::is_dealer( $queried ) ) {
			return $queried;
		}

		return ( $post instanceof WP_Post ) ? $post : null;
	}

	/**
	 * Whether this post is one of the selected dealer post types.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	private static function is_dealer( WP_Post $post ) {
		return in_array( $post->post_type, LOW_DL_Settings::get_dealer_post_types(), true );
	}

	/**
	 * Page that should receive the editor after a save.
	 *
	 * The current request is used, except WordPress process URLs such as
	 * admin-ajax.php. Another plugin can replace it with the filter.
	 *
	 * @param int $post_id Dealer ID.
	 * @return string
	 */
	private static function form_return_url( $post_id ) {
		$fallback = get_permalink( $post_id );

		if ( ! is_string( $fallback ) || '' === $fallback ) {
			$fallback = home_url( '/' );
		}

		$candidate = self::request_url();

		if ( self::is_process_url( $candidate ) ) {
			$candidate = $fallback;
		}

		/**
		 * Filters the URL the service area form returns to after saving.
		 *
		 * @param string $url     Return URL.
		 * @param int    $post_id Dealer ID.
		 */
		$filtered = apply_filters( 'low_dl_service_area_return_url', $candidate, (int) $post_id );

		if ( ! is_string( $filtered ) || '' === $filtered ) {
			$filtered = $fallback;
		}

		return wp_validate_redirect( $filtered, $fallback );
	}

	/**
	 * URL of this request, without a previous saved flag.
	 *
	 * @return string
	 */
	private static function request_url() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? wp_unslash( $_SERVER['HTTP_HOST'] ) : '';
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';

		if ( ! is_string( $host ) || '' === $host || ! is_string( $uri ) || '' === $uri ) {
			return '';
		}

		$url = ( is_ssl() ? 'https://' : 'http://' ) . $host . $uri;

		return remove_query_arg( 'low_dl_area', $url );
	}

	/**
	 * Whether this URL is a WordPress endpoint rather than a page.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_process_url( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return true;
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );

		if ( ! is_string( $path ) ) {
			return true;
		}

		return 1 === preg_match( '#/(admin-ajax|admin-post|wp-cron)\.php$#', $path );
	}

	/**
	 * Enqueue the form assets, or print them when the footer has already run.
	 *
	 * @return string Markup to print with the form. Empty when assets were queued.
	 */
	private static function asset_tags() {
		self::register_assets();

		$late = wp_doing_ajax() || did_action( 'wp_footer' ) || did_action( 'admin_print_footer_scripts' );

		if ( ! $late ) {
			wp_enqueue_style( 'low-dl-service-area' );
			wp_enqueue_script( 'low-dl-service-area' );

			return '';
		}

		if ( self::$assets_printed ) {
			return '';
		}

		self::$assets_printed = true;

		$style  = add_query_arg( 'ver', LOW_DL_VERSION, LOW_DL_URL . 'assets/css/service-area.css' );
		$script = add_query_arg( 'ver', LOW_DL_VERSION, LOW_DL_URL . 'assets/js/service-area.js' );

		return '<link rel="stylesheet" href="' . esc_url( $style ) . '" />' . '<script src="' . esc_url( $script ) . '"></script>';
	}

	/**
	 * Dealer name without HTML tags or entities.
	 *
	 * @param WP_Post $post Dealer post.
	 * @return string
	 */
	private static function plain_title( WP_Post $post ) {
		$title = html_entity_decode( (string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( wp_strip_all_tags( $title ) );
	}

	/**
	 * Saved notice and skipped zip codes for this editor.
	 *
	 * @param int $post_id Post ID.
	 * @return array{message: string, invalid: string[], coords: string}
	 */
	private static function status_for( $post_id ) {
		$status = array(
			'message' => '',
			'invalid' => array(),
			'coords'  => '',
		);

		$flag = isset( $_GET['low_dl_area'] ) ? wp_unslash( $_GET['low_dl_area'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag after a verified save redirect.

		if ( is_scalar( $flag ) && 'saved' === (string) $flag ) {
			$status['message'] = __( 'Service area saved.', 'low-dealer-locator' );
		}

		$invalid = get_transient( self::invalid_key( $post_id ) );

		if ( is_array( $invalid ) ) {
			delete_transient( self::invalid_key( $post_id ) );

			foreach ( $invalid as $token ) {
				if ( is_scalar( $token ) && '' !== trim( (string) $token ) ) {
					$status['invalid'][] = (string) $token;
				}
			}
		}

		$coords = get_transient( self::coord_key( $post_id ) );

		if ( is_string( $coords ) && '1' === $coords ) {
			delete_transient( self::coord_key( $post_id ) );
			$status['coords'] = __( 'Enter both a latitude and a longitude, or leave both blank. Those values were not saved.', 'low-dealer-locator' );
		}

		return $status;
	}

	/**
	 * Transient key for skipped zip codes.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function invalid_key( $post_id ) {
		return 'low_dl_front_zips_' . get_current_user_id() . '_' . (int) $post_id;
	}

	/**
	 * Transient key for a rejected coordinate pair.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function coord_key( $post_id ) {
		return 'low_dl_front_coords_' . get_current_user_id() . '_' . (int) $post_id;
	}

	/**
	 * Current latitude and longitude when this form can edit them.
	 *
	 * @param int $post_id Post ID.
	 * @return array{show: bool, lat: string, lng: string}
	 */
	private static function coordinate_fields( $post_id ) {
		$empty = array(
			'show' => false,
			'lat'  => '',
			'lng'  => '',
		);
		$post  = get_post( (int) $post_id );

		if ( ! ( $post instanceof WP_Post ) || ! self::coordinates_are_editable( $post->post_type ) ) {
			return $empty;
		}

		$lat = get_post_meta( $post->ID, LOW_DL_Field_Mapper::own_key( 'lat' ), true );
		$lng = get_post_meta( $post->ID, LOW_DL_Field_Mapper::own_key( 'lng' ), true );

		return array(
			'show' => true,
			'lat'  => is_scalar( $lat ) ? trim( (string) $lat ) : '',
			'lng'  => is_scalar( $lng ) ? trim( (string) $lng ) : '',
		);
	}

	/**
	 * Save a dealer-entered coordinate pair, or clear one when both fields are blank.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $lat_raw Posted latitude.
	 * @param mixed $lng_raw Posted longitude.
	 * @return string saved, cleared, invalid, or skipped.
	 */
	private static function save_coordinates( $post_id, $lat_raw, $lng_raw ) {
		$post = get_post( (int) $post_id );

		if ( ! ( $post instanceof WP_Post ) || ! self::coordinates_are_editable( $post->post_type ) ) {
			return 'skipped';
		}

		$lat_text = is_scalar( $lat_raw ) ? trim( (string) $lat_raw ) : '';
		$lng_text = is_scalar( $lng_raw ) ? trim( (string) $lng_raw ) : '';
		$lat_key  = LOW_DL_Field_Mapper::own_key( 'lat' );
		$lng_key  = LOW_DL_Field_Mapper::own_key( 'lng' );

		if ( '' === $lat_text && '' === $lng_text ) {
			$had_lat = get_post_meta( $post->ID, $lat_key, true );
			$had_lng = get_post_meta( $post->ID, $lng_key, true );
			$empty   = static function ( $value ) {
				return ! is_scalar( $value ) || '' === trim( (string) $value );
			};

			if ( $empty( $had_lat ) && $empty( $had_lng ) ) {
				return 'cleared';
			}

			delete_post_meta( $post->ID, $lat_key );
			delete_post_meta( $post->ID, $lng_key );
			delete_post_meta( $post->ID, LOW_DL_Field_Mapper::GEO_MANUAL_KEY );
			delete_post_meta( $post->ID, LOW_DL_Geo_Queue::META_HASH );
			delete_post_meta( $post->ID, LOW_DL_Geo_Queue::META_STATUS );
			LOW_DL_Geo_Queue::enqueue( $post->ID );
			LOW_DL_REST::clear_cache();

			return 'cleared';
		}

		$lat = LOW_DL_Field_Mapper::clean_value( $lat_text, 'lat' );
		$lng = LOW_DL_Field_Mapper::clean_value( $lng_text, 'lng' );

		if ( ( ! is_float( $lat ) && ! is_int( $lat ) ) || ( ! is_float( $lng ) && ! is_int( $lng ) ) ) {
			return 'invalid';
		}

		update_post_meta( $post->ID, $lat_key, self::format_coordinate( (float) $lat ) );
		update_post_meta( $post->ID, $lng_key, self::format_coordinate( (float) $lng ) );
		update_post_meta( $post->ID, LOW_DL_Field_Mapper::GEO_MANUAL_KEY, '1' );

		$hash = LOW_DL_Geo_Queue::address_hash( LOW_DL_Geo_Queue::get_address( $post->ID ) );

		if ( '' !== $hash ) {
			update_post_meta( $post->ID, LOW_DL_Geo_Queue::META_HASH, $hash );
		}

		update_post_meta( $post->ID, LOW_DL_Geo_Queue::META_STATUS, 'ok' );
		LOW_DL_REST::clear_cache();

		return 'saved';
	}

	/**
	 * Latitude and longitude can be edited when both use this plugin's fields.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private static function coordinates_are_editable( $post_type ) {
		return LOW_DL_Field_Mapper::is_own( $post_type, 'lat' ) && LOW_DL_Field_Mapper::is_own( $post_type, 'lng' );
	}

	/**
	 * Plain decimal text for a latitude or longitude.
	 *
	 * @param float $number Coordinate.
	 * @return string
	 */
	private static function format_coordinate( $number ) {
		$formatted = rtrim( rtrim( sprintf( '%.8F', (float) $number ), '0' ), '.' );

		if ( '' === $formatted || '-' === $formatted || '-0' === $formatted ) {
			return '0';
		}

		return $formatted;
	}
}
