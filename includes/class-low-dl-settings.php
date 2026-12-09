<?php
/**
 * Settings page and option access.
 *
 * @package LOW_Dealer_Locator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings > Dealer Locator.
 */
class LOW_DL_Settings {

	/**
	 * Option group and option name.
	 */
	const OPTION_KEY = 'low_dl_settings';

	/**
	 * Settings screen slug.
	 */
	const MENU_SLUG = 'low-dealer-locator';

	/**
	 * Keys written when the Locator tab is saved.
	 */
	const LOCATOR_KEYS = array(
		'nearest_count',
		'max_distance',
		'distance_unit',
		'location_service_area',
		'heading_covered',
		'heading_fallback',
		'heading_nearest',
		'empty_text',
		'map_height',
		'marker_style',
		'marker_color',
		'marker_image_id',
		'marker_image_size',
		'searched_marker_color',
		'default_zoom',
		'tile_url',
		'tile_attribution',
	);

	/**
	 * Clear dealer cache form action.
	 */
	const CLEAR_CACHE_ACTION = 'low_dl_clear_cache';

	/**
	 * Clear dealer cache nonce action.
	 */
	const CLEAR_CACHE_NONCE = 'low_dl_clear_cache';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_' . self::CLEAR_CACHE_ACTION, array( $this, 'handle_clear_cache' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LOW_DL_FILE ), array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Default option values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'post_types'               => array(),
			'create_dealer_cpt'        => 0,
			'delete_data_on_uninstall' => 0,
			'field_mappings'           => array(),
			'geocoder_url'             => 'https://nominatim.openstreetmap.org/search',
			'geocoder_key'             => '',
			'geocoder_key_param'       => 'key',
			'geocoder_email'           => '',
			'geocoder_countries'       => 'us',
			'geocoder_interval'        => 1,
			'nearest_count'            => 5,
			'max_distance'             => 0,
			'distance_unit'            => 'mi',
			'location_service_area'    => 1,
			'heading_covered'          => '',
			'heading_fallback'         => '',
			'heading_nearest'          => '',
			'empty_text'               => '',
			'map_height'               => 450,
			'marker_style'             => 'circle',
			'marker_color'             => '#d9480f',
			'marker_image_id'          => 0,
			'marker_image_size'        => 48,
			'searched_marker_color'    => '#1c7ed6',
			'default_zoom'             => 4,
			'tile_url'                 => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
			'tile_attribution'         => '',
			'service_area_roles'       => self::default_service_area_roles(),
		);
	}

	/**
	 * Roles that can use the service area form before an administrator chooses.
	 *
	 * Administrator and Editor are included, plus any role that can edit other
	 * people's posts.
	 *
	 * @return string[]
	 */
	public static function default_service_area_roles() {
		$chosen = array();
		$roles  = function_exists( 'wp_roles' ) ? wp_roles() : null;

		if ( $roles instanceof WP_Roles ) {
			foreach ( $roles->roles as $slug => $data ) {
				$caps = ( isset( $data['capabilities'] ) && is_array( $data['capabilities'] ) ) ? $data['capabilities'] : array();

				if ( ! empty( $caps['manage_options'] ) || ! empty( $caps['edit_others_posts'] ) ) {
					$chosen[] = sanitize_key( (string) $slug );
				}
			}
		}

		if ( empty( $chosen ) ) {
			$chosen = array( 'administrator', 'editor' );
		}

		return array_values( array_unique( $chosen ) );
	}

	/**
	 * Whether the current user has a role allowed to use the service area form.
	 *
	 * @return bool
	 */
	public static function user_can_use_service_area() {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$user = wp_get_current_user();

		if ( ! ( $user instanceof WP_User ) ) {
			return false;
		}

		$allowed = self::get( 'service_area_roles' );

		if ( ! is_array( $allowed ) || empty( $user->roles ) ) {
			return false;
		}

		foreach ( (array) $user->roles as $role ) {
			if ( is_string( $role ) && in_array( $role, $allowed, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Locator copy: the saved string, or the translated default when it is blank.
	 *
	 * Defaults are translated here, not stored in the option.
	 *
	 * @param string $key heading_covered, heading_fallback, heading_nearest, or empty_text.
	 * @return string
	 */
	public static function get_text( $key ) {
		$defaults = self::default_texts();

		if ( ! isset( $defaults[ $key ] ) ) {
			return '';
		}

		$saved = self::get( $key );

		if ( is_string( $saved ) && '' !== $saved ) {
			return $saved;
		}

		return $defaults[ $key ];
	}

	/**
	 * Translated fallbacks for blank locator messages.
	 *
	 * @return array<string, string>
	 */
	private static function default_texts() {
		return array(
			'heading_covered'  => __( 'Dealers serving your area', 'low-dealer-locator' ),
			'heading_fallback' => __( 'No dealers list your zip code. Here are the nearest.', 'low-dealer-locator' ),
			'heading_nearest'  => __( 'Nearest dealers', 'low-dealer-locator' ),
			'empty_text'       => __( 'No dealers found nearby. Please contact us for help.', 'low-dealer-locator' ),
		);
	}

	/**
	 * Saved settings merged over defaults.
	 *
	 * @return array
	 */
	public static function get_all() {
		$saved = get_option( self::OPTION_KEY, array() );

		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$settings = wp_parse_args( $saved, self::defaults() );

		if ( ! is_array( $settings['post_types'] ) ) {
			$settings['post_types'] = array();
		}

		$settings['create_dealer_cpt']        = empty( $settings['create_dealer_cpt'] ) ? 0 : 1;
		$settings['delete_data_on_uninstall'] = empty( $settings['delete_data_on_uninstall'] ) ? 0 : 1;

		if ( ! is_array( $settings['field_mappings'] ) ) {
			$settings['field_mappings'] = array();
		}

		if ( ! is_array( $settings['service_area_roles'] ) ) {
			$settings['service_area_roles'] = self::default_service_area_roles();
		}

		return $settings;
	}

	/**
	 * One saved setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed|null
	 */
	public static function get( $key ) {
		$settings = self::get_all();

		return array_key_exists( $key, $settings ) ? $settings[ $key ] : null;
	}

	/**
	 * A saved hex color expanded for a color input, or the fallback.
	 *
	 * @param string $key      Setting key.
	 * @param string $fallback Six-digit hex color.
	 * @return string
	 */
	private static function color_for_input( $key, $fallback ) {
		$color = self::get( $key );

		if ( ! is_string( $color ) || 1 !== preg_match( '/^#([a-fA-F0-9]{3}|[a-fA-F0-9]{6})$/', $color ) ) {
			return $fallback;
		}

		$color = strtolower( $color );

		if ( 4 === strlen( $color ) ) {
			$color = sprintf( '#%1$s%1$s%2$s%2$s%3$s%3$s', $color[1], $color[2], $color[3] );
		}

		return $color;
	}

	/**
	 * Post types that hold dealers.
	 *
	 * Saved slugs, plus dealer_locator when that post type is enabled.
	 * Drops anything that is not registered.
	 *
	 * @return string[]
	 */
	public static function get_dealer_post_types() {
		$settings = self::get_all();
		$slugs    = array();

		if ( is_array( $settings['post_types'] ) ) {
			foreach ( $settings['post_types'] as $slug ) {
				if ( is_scalar( $slug ) ) {
					$slugs[] = (string) $slug;
				}
			}
		}

		if ( ! empty( $settings['create_dealer_cpt'] ) ) {
			$slugs[] = 'dealer_locator';
		}

		$active = array();

		foreach ( $slugs as $slug ) {
			if ( post_type_exists( $slug ) ) {
				$active[] = $slug;
			}
		}

		return array_values( array_unique( $active ) );
	}

	/**
	 * Tabs that can be requested with ?tab=.
	 *
	 * @return array<string, string> Slug => label.
	 */
	private function get_tabs() {
		return array(
			'general'       => __( 'General', 'low-dealer-locator' ),
			'import'        => __( 'Import', 'low-dealer-locator' ),
			'mapping'       => __( 'Field Mapping', 'low-dealer-locator' ),
			'geocoding'     => __( 'Geocoding', 'low-dealer-locator' ),
			'locator'       => __( 'Locator', 'low-dealer-locator' ),
			'embed'         => __( 'Embed', 'low-dealer-locator' ),
			'instructions'  => __( 'Instructions', 'low-dealer-locator' ),
		);
	}

	/**
	 * Settings API page id for a tab. Later tabs register their own page id.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	private function get_tab_page( $tab ) {
		return self::MENU_SLUG . '-' . $tab;
	}

	/**
	 * Whitelisted current tab.
	 *
	 * @return string
	 */
	private function get_current_tab() {
		$tabs = $this->get_tabs();
		$tab  = 'general';

		// Read-only navigation. The Settings API nonce covers the form POST.
		if ( isset( $_GET['tab'] ) && is_scalar( $_GET['tab'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$requested = sanitize_key( wp_unslash( (string) $_GET['tab'] ) );

			if ( isset( $tabs[ $requested ] ) ) {
				$tab = $requested;
			}
		}

		return $tab;
	}

	/**
	 * Admin URL for a settings tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	private function get_tab_url( $tab ) {
		return add_query_arg(
			array(
				'page' => self::MENU_SLUG,
				'tab'  => $tab,
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Add Settings > Dealer Locator.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_options_page(
			__( 'Dealer Locator', 'low-dealer-locator' ),
			__( 'Dealer Locator', 'low-dealer-locator' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the option, then each tab's Settings API sections.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_KEY,
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);

		foreach ( array_keys( $this->get_tabs() ) as $tab_slug ) {
			$method = 'register_' . $tab_slug . '_tab';

			if ( method_exists( $this, $method ) ) {
				$this->$method();
			}
		}
	}

	/**
	 * General tab fields.
	 *
	 * @return void
	 */
	private function register_general_tab() {
		$page = $this->get_tab_page( 'general' );

		add_settings_section(
			'low_dl_general_section',
			'',
			'__return_null',
			$page
		);

		add_settings_field(
			'low_dl_post_types',
			__( 'Dealer post types', 'low-dealer-locator' ),
			array( $this, 'render_post_types_field' ),
			$page,
			'low_dl_general_section'
		);

		add_settings_field(
			'low_dl_service_area_roles',
			__( 'Dealer Service Area', 'low-dealer-locator' ),
			array( $this, 'render_service_area_roles_field' ),
			$page,
			'low_dl_general_section',
			array(
				'label_for' => 'low-dl-service-area-roles',
			)
		);

		add_settings_field(
			'low_dl_create_dealer_cpt',
			__( 'Create a Dealer Locator post type', 'low-dealer-locator' ),
			array( $this, 'render_create_cpt_field' ),
			$page,
			'low_dl_general_section',
			array(
				'label_for' => 'low-dl-create-dealer-cpt',
			)
		);

		add_settings_field(
			'low_dl_delete_data_on_uninstall',
			__( 'Delete all plugin data when the plugin is deleted', 'low-dealer-locator' ),
			array( $this, 'render_delete_data_field' ),
			$page,
			'low_dl_general_section',
			array(
				'label_for' => 'low-dl-delete-data-on-uninstall',
			)
		);
	}

	/**
	 * Merge one tab's posted values over the saved option.
	 *
	 * An unknown tab changes nothing. The _tab flag is never stored.
	 *
	 * @param mixed $input Posted settings.
	 * @return array
	 */
	public function sanitize( $input ) {
		$clean = self::get_all();
		unset( $clean['_tab'] );

		if ( ! is_array( $input ) ) {
			return $clean;
		}

		$tab = '';

		if ( isset( $input['_tab'] ) && is_scalar( $input['_tab'] ) ) {
			$tab = sanitize_key( wp_unslash( (string) $input['_tab'] ) );
		}

		if ( 'general' === $tab ) {
			$clean['post_types']               = $this->sanitize_post_types( isset( $input['post_types'] ) ? $input['post_types'] : array() );
			$clean['create_dealer_cpt']        = ( isset( $input['create_dealer_cpt'] ) && is_scalar( $input['create_dealer_cpt'] ) && absint( $input['create_dealer_cpt'] ) > 0 ) ? 1 : 0;
			$clean['delete_data_on_uninstall'] = ( isset( $input['delete_data_on_uninstall'] ) && is_scalar( $input['delete_data_on_uninstall'] ) && absint( $input['delete_data_on_uninstall'] ) > 0 ) ? 1 : 0;
			$clean['service_area_roles']       = $this->sanitize_service_area_roles( isset( $input['service_area_roles'] ) ? $input['service_area_roles'] : array() );
		} elseif ( 'mapping' === $tab ) {
			$posted                  = ( isset( $input['field_mappings'] ) && is_array( $input['field_mappings'] ) ) ? $input['field_mappings'] : array();
			$clean['field_mappings'] = LOW_DL_Field_Mapper::sanitize_mappings( $posted );
		} elseif ( 'geocoding' === $tab ) {
			$updated = LOW_DL_Geocoder::sanitize_settings( $input, $clean );

			foreach ( array( 'geocoder_url', 'geocoder_key', 'geocoder_key_param', 'geocoder_email', 'geocoder_countries', 'geocoder_interval' ) as $key ) {
				if ( is_array( $updated ) && array_key_exists( $key, $updated ) ) {
					$clean[ $key ] = $updated[ $key ];
				}
			}
		} elseif ( 'locator' === $tab ) {
			$updated = $this->sanitize_locator( $input );

			foreach ( self::LOCATOR_KEYS as $key ) {
				$clean[ $key ] = $updated[ $key ];
			}
		}

		unset( $clean['_tab'] );

		return $clean;
	}

	/**
	 * Locator tab values. Other setting keys are left to the caller.
	 *
	 * @param array $input Posted settings.
	 * @return array
	 */
	private function sanitize_locator( $input ) {
		$count = 5;

		if ( isset( $input['nearest_count'] ) && is_scalar( $input['nearest_count'] ) && is_numeric( wp_unslash( (string) $input['nearest_count'] ) ) ) {
			$count = absint( $input['nearest_count'] );

			if ( $count < 1 ) {
				$count = 1;
			} elseif ( $count > 50 ) {
				$count = 50;
			}
		}

		$distance = 0.0;

		if ( isset( $input['max_distance'] ) && is_scalar( $input['max_distance'] ) && is_numeric( wp_unslash( (string) $input['max_distance'] ) ) ) {
			$distance = (float) wp_unslash( (string) $input['max_distance'] );

			if ( $distance < 0 ) {
				$distance = 0.0;
			} elseif ( $distance > 20000 ) {
				$distance = 20000.0;
			}
		}

		$unit = 'mi';

		if ( isset( $input['distance_unit'] ) && is_scalar( $input['distance_unit'] ) ) {
			$posted = sanitize_key( wp_unslash( (string) $input['distance_unit'] ) );

			if ( 'km' === $posted ) {
				$unit = 'km';
			}
		}

		$service_area = ( isset( $input['location_service_area'] ) && is_scalar( $input['location_service_area'] ) && '1' === (string) wp_unslash( $input['location_service_area'] ) ) ? 1 : 0;

		$clean = array(
			'nearest_count'          => $count,
			'max_distance'           => $distance,
			'distance_unit'          => $unit,
			'location_service_area'  => $service_area,
		);

		foreach ( array( 'heading_covered', 'heading_fallback', 'heading_nearest', 'empty_text' ) as $key ) {
			$clean[ $key ] = $this->limit_locator_text( isset( $input[ $key ] ) ? $input[ $key ] : '' );
		}

		$defaults = self::defaults();
		$height   = (int) $defaults['map_height'];

		if ( isset( $input['map_height'] ) && is_scalar( $input['map_height'] ) && is_numeric( wp_unslash( (string) $input['map_height'] ) ) ) {
			$height = absint( $input['map_height'] );

			if ( $height < 200 ) {
				$height = 200;
			} elseif ( $height > 1200 ) {
				$height = 1200;
			}
		}

		$zoom = (int) $defaults['default_zoom'];

		if ( isset( $input['default_zoom'] ) && is_scalar( $input['default_zoom'] ) && is_numeric( wp_unslash( (string) $input['default_zoom'] ) ) ) {
			$zoom = absint( $input['default_zoom'] );

			if ( $zoom < 1 ) {
				$zoom = 1;
			} elseif ( $zoom > 18 ) {
				$zoom = 18;
			}
		}

		$clean['map_height']            = $height;
		$clean['marker_style']          = $this->sanitize_marker_style( isset( $input['marker_style'] ) ? $input['marker_style'] : '' );
		$clean['marker_color']          = $this->sanitize_hex_color( isset( $input['marker_color'] ) ? $input['marker_color'] : '', '#d9480f' );
		$clean['marker_image_id']       = $this->sanitize_marker_image_id( isset( $input['marker_image_id'] ) ? $input['marker_image_id'] : 0 );
		$clean['marker_image_size']     = $this->sanitize_marker_image_size( isset( $input['marker_image_size'] ) ? $input['marker_image_size'] : 48 );
		$clean['searched_marker_color'] = $this->sanitize_hex_color( isset( $input['searched_marker_color'] ) ? $input['searched_marker_color'] : '', '#1c7ed6' );
		$clean['default_zoom']          = $zoom;
		$clean['tile_url']         = $this->sanitize_tile_url( isset( $input['tile_url'] ) ? $input['tile_url'] : '' );
		$clean['tile_attribution'] = $this->limit_locator_text( isset( $input['tile_attribution'] ) ? $input['tile_attribution'] : '' );

		return $clean;
	}

	/**
	 * Dealer marker choice: circle, the bundled map pin, or an uploaded image.
	 *
	 * @param mixed $value Posted style.
	 * @return string
	 */
	private function sanitize_marker_style( $value ) {
		$style = 'circle';

		if ( is_scalar( $value ) ) {
			$style = sanitize_key( wp_unslash( (string) $value ) );
		}

		if ( ! in_array( $style, array( 'circle', 'pin', 'image' ), true ) ) {
			return 'circle';
		}

		return $style;
	}

	/**
	 * Attachment ID for an uploaded dealer marker, or 0.
	 *
	 * @param mixed $value Posted attachment ID.
	 * @return int
	 */
	private function sanitize_marker_image_id( $value ) {
		$id = 0;

		if ( is_scalar( $value ) && is_numeric( wp_unslash( (string) $value ) ) ) {
			$id = absint( $value );
		}

		if ( $id < 1 || ! wp_attachment_is_image( $id ) ) {
			return 0;
		}

		return $id;
	}

	/**
	 * Longest side of an uploaded dealer marker, from 16 to 128 pixels.
	 *
	 * @param mixed $value Posted size.
	 * @return int
	 */
	private function sanitize_marker_image_size( $value ) {
		$size = 48;

		if ( is_scalar( $value ) && is_numeric( wp_unslash( (string) $value ) ) ) {
			$size = absint( $value );
		}

		if ( $size < 16 ) {
			return 16;
		}

		if ( $size > 128 ) {
			return 128;
		}

		return $size;
	}

	/**
	 * Hex color, or the given default.
	 *
	 * @param mixed  $value   Posted color.
	 * @param string $default Fallback hex color.
	 * @return string
	 */
	private function sanitize_hex_color( $value, $default ) {

		if ( ! is_scalar( $value ) ) {
			return $default;
		}

		$color = sanitize_hex_color( trim( wp_unslash( (string) $value ) ) );

		if ( ! is_string( $color ) || '' === $color ) {
			return $default;
		}

		$color = strtolower( $color );

		if ( 4 === strlen( $color ) ) {
			$color = sprintf(
				'#%1$s%1$s%2$s%2$s%3$s%3$s',
				$color[1],
				$color[2],
				$color[3]
			);
		}

		return $color;
	}

	/**
	 * Https tile template with {z}, {x}, and {y}. Anything else restores the default.
	 *
	 * esc_url_raw strips braces, so the placeholders are protected first and put back after.
	 *
	 * @param mixed $value Posted URL.
	 * @return string
	 */
	private function sanitize_tile_url( $value ) {
		$default = (string) self::defaults()['tile_url'];
		$raw     = '';

		if ( is_scalar( $value ) ) {
			$raw = trim( (string) wp_unslash( $value ) );
		}

		if ( ! $this->is_tile_template( $raw ) ) {
			$this->tile_url_error();
			return $default;
		}

		$protected = str_replace(
			array( '{z}', '{x}', '{y}' ),
			array( '__lowdlz__', '__lowdlx__', '__lowdly__' ),
			$raw
		);
		$clean     = esc_url_raw( $protected );

		if ( ! is_string( $clean ) || '' === $clean ) {
			$this->tile_url_error();
			return $default;
		}

		$clean = str_replace(
			array( '__lowdlz__', '__lowdlx__', '__lowdly__' ),
			array( '{z}', '{x}', '{y}' ),
			$clean
		);

		if ( ! $this->is_tile_template( $clean ) ) {
			$this->tile_url_error();
			return $default;
		}

		return $clean;
	}

	/**
	 * Whether a tile URL is https and still has its placeholders.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function is_tile_template( $url ) {
		if ( '' === $url ) {
			return false;
		}

		if ( false === strpos( $url, '{z}' ) || false === strpos( $url, '{x}' ) || false === strpos( $url, '{y}' ) ) {
			return false;
		}

		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );

		if ( ! is_string( $scheme ) || 'https' !== strtolower( $scheme ) ) {
			return false;
		}

		return is_string( $host ) && '' !== $host;
	}

	/**
	 * Restore-the-default notice for a rejected tile URL.
	 *
	 * The rejected address is not included.
	 *
	 * @return void
	 */
	private function tile_url_error() {
		add_settings_error(
			self::OPTION_KEY,
			'low_dl_tile_url',
			__( 'The map tile URL must be an https address that includes {z}, {x}, and {y}. The default was restored.', 'low-dealer-locator' ),
			'error'
		);
	}

	/**
	 * Plain text, at most 200 characters.
	 *
	 * @param mixed $value Posted value.
	 * @return string
	 */
	private function limit_locator_text( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$text = sanitize_text_field( wp_unslash( (string) $value ) );

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) && mb_strlen( $text ) > 200 ) {
			return mb_substr( $text, 0, 200 );
		}

		if ( strlen( $text ) > 200 ) {
			return substr( $text, 0, 200 );
		}

		return $text;
	}

	/**
	 * Keep only real, UI-visible post type slugs.
	 *
	 * @param mixed $posted Posted post type list.
	 * @return string[]
	 */
	private function sanitize_post_types( $posted ) {
		$post_types = array();

		if ( ! is_array( $posted ) ) {
			return $post_types;
		}

		foreach ( $posted as $slug ) {
			if ( ! is_scalar( $slug ) ) {
				continue;
			}

			$slug = sanitize_key( wp_unslash( (string) $slug ) );

			if ( '' === $slug || 'attachment' === $slug || ! post_type_exists( $slug ) ) {
				continue;
			}

			$post_type_object = get_post_type_object( $slug );

			if ( ! $post_type_object || empty( $post_type_object->show_ui ) ) {
				continue;
			}

			$post_types[] = $slug;
		}

		return array_values( array_unique( $post_types ) );
	}

	/**
	 * Post types an admin is allowed to select.
	 *
	 * @return WP_Post_Type[]
	 */
	private function get_selectable_post_types() {
		$objects = get_post_types(
			array(
				'show_ui' => true,
			),
			'objects'
		);

		unset( $objects['attachment'] );

		uasort(
			$objects,
			static function ( $a, $b ) {
				return strcasecmp( (string) $a->labels->name, (string) $b->labels->name );
			}
		);

		return $objects;
	}

	/**
	 * Checklist of dealer post types plus a live filter.
	 *
	 * @return void
	 */
	public function render_post_types_field() {
		$selected   = self::get( 'post_types' );
		$post_types = $this->get_selectable_post_types();

		if ( ! is_array( $selected ) ) {
			$selected = array();
		}
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php echo esc_html__( 'Dealer post types', 'low-dealer-locator' ); ?></legend>
			<p>
				<label for="low-dl-post-type-filter">
					<?php echo esc_html__( 'Filter', 'low-dealer-locator' ); ?>
				</label>
				<input
					type="search"
					id="low-dl-post-type-filter"
					class="regular-text low-dl-post-type-filter"
					placeholder="<?php echo esc_attr__( 'Filter post types', 'low-dealer-locator' ); ?>"
					aria-controls="low-dl-post-type-list"
				/>
			</p>
			<?php if ( empty( $post_types ) ) : ?>
				<p><?php echo esc_html__( 'No post types are available.', 'low-dealer-locator' ); ?></p>
			<?php else : ?>
				<ul id="low-dl-post-type-list" class="low-dl-post-type-list">
					<?php foreach ( $post_types as $slug => $post_type ) : ?>
						<?php
						$label = isset( $post_type->labels->name ) ? $post_type->labels->name : $slug;
						?>
						<li class="low-dl-post-type" data-search="<?php echo esc_attr( $label . ' ' . $slug ); ?>">
							<label>
								<input
									type="checkbox"
									name="<?php echo esc_attr( self::OPTION_KEY ); ?>[post_types][]"
									value="<?php echo esc_attr( $slug ); ?>"
									<?php checked( in_array( $slug, $selected, true ) ); ?>
								/>
								<?php echo esc_html( $label ); ?>
								<code><?php echo esc_html( $slug ); ?></code>
							</label>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</fieldset>
		<?php
	}

	/**
	 * Roles that can see and save the front-end Dealer Service Area form.
	 *
	 * @return void
	 */
	public function render_service_area_roles_field() {
		$selected = self::get( 'service_area_roles' );
		$roles    = function_exists( 'wp_roles' ) ? wp_roles() : null;
		$names    = ( $roles instanceof WP_Roles ) ? $roles->get_names() : array();

		if ( ! is_array( $selected ) ) {
			$selected = array();
		}

		if ( is_array( $names ) ) {
			asort( $names, SORT_NATURAL | SORT_FLAG_CASE );
		} else {
			$names = array();
		}

		$size = count( $names );
		if ( $size < 4 ) {
			$size = 4;
		} elseif ( $size > 10 ) {
			$size = 10;
		}
		?>
		<select
			id="low-dl-service-area-roles"
			name="<?php echo esc_attr( self::OPTION_KEY ); ?>[service_area_roles][]"
			multiple="multiple"
			size="<?php echo esc_attr( (string) $size ); ?>"
			aria-describedby="low-dl-service-area-roles-help"
		>
			<?php foreach ( $names as $slug => $label ) : ?>
				<option value="<?php echo esc_attr( (string) $slug ); ?>" <?php selected( in_array( (string) $slug, $selected, true ) ); ?>>
					<?php echo esc_html( translate_user_role( (string) $label ) ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<p class="description" id="low-dl-service-area-roles-help">
			<?php echo esc_html__( 'Logged-in people with a selected role can see the Dealer Service Area button and save the form. Hold Ctrl, or Command on Mac, to select more than one role. Administrator and Editor start selected.', 'low-dealer-locator' ); ?>
		</p>
		<?php
	}

	/**
	 * Keep posted role slugs that exist on this site.
	 *
	 * @param mixed $input Posted role slugs.
	 * @return string[]
	 */
	private function sanitize_service_area_roles( $input ) {
		$roles = function_exists( 'wp_roles' ) ? wp_roles() : null;
		$known = ( $roles instanceof WP_Roles ) ? array_keys( $roles->roles ) : array();

		if ( empty( $known ) ) {
			$existing = self::get( 'service_area_roles' );

			return is_array( $existing ) ? array_values( $existing ) : array();
		}

		$clean = array();

		if ( is_array( $input ) ) {
			foreach ( $input as $role ) {
				if ( ! is_scalar( $role ) ) {
					continue;
				}

				$slug = sanitize_key( wp_unslash( (string) $role ) );

				if ( '' !== $slug && in_array( $slug, $known, true ) ) {
					$clean[] = $slug;
				}
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Flag stored for a later stage that registers the dealer post type.
	 *
	 * @return void
	 */
	public function render_create_cpt_field() {
		$value = (int) self::get( 'create_dealer_cpt' );
		?>
		<input
			type="checkbox"
			id="low-dl-create-dealer-cpt"
			name="<?php echo esc_attr( self::OPTION_KEY ); ?>[create_dealer_cpt]"
			value="1"
			<?php checked( 1, $value ); ?>
		/>
		<p class="description">
			<?php echo esc_html__( 'Use this if none of your existing post types hold dealers. The post type is registered in a later stage.', 'low-dealer-locator' ); ?>
		</p>
		<?php
	}

	/**
	 * Opt in to removing plugin data when the plugin is deleted.
	 *
	 * @return void
	 */
	public function render_delete_data_field() {
		$value = (int) self::get( 'delete_data_on_uninstall' );
		?>
		<input
			type="checkbox"
			id="low-dl-delete-data-on-uninstall"
			name="<?php echo esc_attr( self::OPTION_KEY ); ?>[delete_data_on_uninstall]"
			value="1"
			<?php checked( 1, $value ); ?>
		/>
		<p class="description">
			<?php echo esc_html__( 'Removes the zip code and coordinate lookup tables, saved settings, and dealer zip, contact, and coordinate fields. Dealer posts themselves are never deleted. This cannot be undone.', 'low-dealer-locator' ); ?>
		</p>
		<?php
	}

	/**
	 * Settings screen.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'low-dealer-locator' ) );
		}

		$tabs = $this->get_tabs();
		$tab  = $this->get_current_tab();
		?>
		<div class="wrap low-dl-settings">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php settings_errors(); ?>
			<?php $this->render_clear_cache_notice(); ?>
			<nav class="nav-tab-wrapper" aria-label="<?php echo esc_attr__( 'Dealer Locator settings sections', 'low-dealer-locator' ); ?>">
				<?php foreach ( $tabs as $tab_slug => $tab_label ) : ?>
					<a
						href="<?php echo esc_url( $this->get_tab_url( $tab_slug ) ); ?>"
						class="nav-tab<?php echo $tab === $tab_slug ? ' nav-tab-active' : ''; ?>"
					>
						<?php echo esc_html( $tab_label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<?php if ( 'import' === $tab ) : ?>
				<?php LOW_DL_Zip_Manager::render_import_tab(); ?>
			<?php elseif ( 'embed' === $tab ) : ?>
				<?php $this->render_embed(); ?>
			<?php elseif ( 'instructions' === $tab ) : ?>
				<?php $this->render_instructions(); ?>
			<?php elseif ( 'mapping' === $tab && empty( self::get_dealer_post_types() ) ) : ?>
				<?php LOW_DL_Field_Mapper::render_fields(); ?>
			<?php else : ?>
				<form action="options.php" method="post">
					<?php settings_fields( self::OPTION_KEY ); ?>
					<input type="hidden" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[_tab]" value="<?php echo esc_attr( $tab ); ?>" />
					<?php if ( 'mapping' === $tab ) : ?>
						<?php LOW_DL_Field_Mapper::render_fields(); ?>
					<?php elseif ( 'geocoding' === $tab ) : ?>
						<?php LOW_DL_Geocoder::render_fields(); ?>
					<?php elseif ( 'locator' === $tab ) : ?>
						<?php $this->render_locator_fields(); ?>
					<?php else : ?>
						<?php do_settings_sections( $this->get_tab_page( $tab ) ); ?>
					<?php endif; ?>
					<?php submit_button(); ?>
				</form>
				<?php if ( 'general' === $tab ) : ?>
					<?php $this->render_clear_cache_form(); ?>
				<?php endif; ?>
				<?php if ( 'geocoding' === $tab ) : ?>
					<?php LOW_DL_Geo_Queue::render_queue_status(); ?>
					<?php LOW_DL_Geo_Queue::render_physical_copy_form(); ?>
					<?php LOW_DL_Geo_Queue::render_missing_locations_list(); ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Locator tab fields.
	 *
	 * @return void
	 */
	public function render_locator_fields() {
		$name     = self::OPTION_KEY;
		$count    = self::get( 'nearest_count' );
		$distance = self::get( 'max_distance' );
		$unit     = self::get( 'distance_unit' );
		$texts    = self::default_texts();

		if ( ! is_numeric( $count ) ) {
			$count = 5;
		}

		if ( ! is_numeric( $distance ) ) {
			$distance = 0;
		}

		if ( 'km' !== $unit ) {
			$unit = 'mi';
		}

		$map_height = self::get( 'map_height' );
		$zoom       = self::get( 'default_zoom' );
		$color        = self::color_for_input( 'marker_color', '#d9480f' );
		$searched     = self::color_for_input( 'searched_marker_color', '#1c7ed6' );
		$marker_style = self::get( 'marker_style' );
		$image_id     = absint( self::get( 'marker_image_id' ) );
		$image_size   = absint( self::get( 'marker_image_size' ) );

		if ( $image_size < 16 || $image_size > 128 ) {
			$image_size = 48;
		}
		$preview      = '';

		if ( ! is_string( $marker_style ) || ! in_array( $marker_style, array( 'circle', 'pin', 'image' ), true ) ) {
			$marker_style = 'circle';
		}

		if ( $image_id > 0 && wp_attachment_is_image( $image_id ) ) {
			$preview_url = wp_get_attachment_image_url( $image_id, 'thumbnail' );

			if ( is_string( $preview_url ) ) {
				$preview = $preview_url;
			}
		}
		$tile_url   = self::get( 'tile_url' );
		$credit     = self::get( 'tile_attribution' );
		$tile_default = (string) self::defaults()['tile_url'];

		if ( ! is_numeric( $map_height ) ) {
			$map_height = 450;
		}

		if ( ! is_numeric( $zoom ) ) {
			$zoom = 4;
		}

		if ( ! is_string( $tile_url ) || '' === $tile_url ) {
			$tile_url = $tile_default;
		}

		if ( ! is_string( $credit ) ) {
			$credit = '';
		}

		$labels = array(
			'heading_covered'  => __( 'Heading when dealers serve the zip', 'low-dealer-locator' ),
			'heading_fallback' => __( 'Heading when no dealer lists the zip', 'low-dealer-locator' ),
			'heading_nearest'  => __( 'Heading for nearest dealers', 'low-dealer-locator' ),
			'empty_text'       => __( 'Empty-state message', 'low-dealer-locator' ),
		);
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="low-dl-nearest-count"><?php echo esc_html__( 'Number of nearest dealers', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input
						type="number"
						class="small-text"
						id="low-dl-nearest-count"
						name="<?php echo esc_attr( $name ); ?>[nearest_count]"
						value="<?php echo esc_attr( (string) (int) $count ); ?>"
						min="1"
						max="50"
						step="1"
					/>
					<p class="description"><?php echo esc_html__( 'Default number of nearest dealers a search shows. The locator also offers 5, 10, 25, and 50.', 'low-dealer-locator' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="low-dl-max-distance"><?php echo esc_html__( 'Maximum distance', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input
						type="number"
						class="small-text"
						id="low-dl-max-distance"
						name="<?php echo esc_attr( $name ); ?>[max_distance]"
						value="<?php echo esc_attr( (string) (float) $distance ); ?>"
						min="0"
						max="20000"
						step="any"
					/>
					<p class="description"><?php echo esc_html__( 'Leave 0 for no limit', 'low-dealer-locator' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="low-dl-distance-unit"><?php echo esc_html__( 'Distance unit', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<select id="low-dl-distance-unit" name="<?php echo esc_attr( $name ); ?>[distance_unit]">
						<option value="mi" <?php selected( $unit, 'mi' ); ?>><?php echo esc_html__( 'Miles', 'low-dealer-locator' ); ?></option>
						<option value="km" <?php selected( $unit, 'km' ); ?>><?php echo esc_html__( 'Kilometers', 'low-dealer-locator' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php echo esc_html__( 'Use my location', 'low-dealer-locator' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>[location_service_area]" value="0" />
					<label for="low-dl-location-service-area">
						<input
							type="checkbox"
							id="low-dl-location-service-area"
							name="<?php echo esc_attr( $name ); ?>[location_service_area]"
							value="1"
							<?php checked( (int) self::get( 'location_service_area' ), 1 ); ?>
						/>
						<?php echo esc_html__( 'Match zip codes and states', 'low-dealer-locator' ); ?>
					</label>
					<p class="description"><?php echo esc_html__( 'On, the button looks up the visitor’s zip and state. A dealer matches a listed zip, a checked state, or a radius from the visitor’s exact location. Off, the button matches only a radius, then the closest dealers. Turn this off to restore the previous Use my location behavior.', 'low-dealer-locator' ); ?></p>
				</td>
			</tr>
			<?php foreach ( $labels as $key => $label ) : ?>
				<?php
				$saved = self::get( $key );
				if ( ! is_string( $saved ) ) {
					$saved = '';
				}
				?>
				<tr>
					<th scope="row">
						<label for="low-dl-<?php echo esc_attr( str_replace( '_', '-', $key ) ); ?>"><?php echo esc_html( $label ); ?></label>
					</th>
					<td>
						<input
							type="text"
							class="regular-text"
							id="low-dl-<?php echo esc_attr( str_replace( '_', '-', $key ) ); ?>"
							name="<?php echo esc_attr( $name ); ?>[<?php echo esc_attr( $key ); ?>]"
							value="<?php echo esc_attr( $saved ); ?>"
							maxlength="200"
							placeholder="<?php echo esc_attr( $texts[ $key ] ); ?>"
						/>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
		<h2><?php echo esc_html__( 'Map appearance', 'low-dealer-locator' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="low-dl-map-height"><?php echo esc_html__( 'Map height in pixels', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input
						type="number"
						class="small-text"
						id="low-dl-map-height"
						name="<?php echo esc_attr( $name ); ?>[map_height]"
						value="<?php echo esc_attr( (string) (int) $map_height ); ?>"
						min="200"
						max="1200"
						step="1"
					/>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="low-dl-marker-style"><?php echo esc_html__( 'Dealer marker', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<select id="low-dl-marker-style" name="<?php echo esc_attr( $name ); ?>[marker_style]">
						<option value="circle" <?php selected( $marker_style, 'circle' ); ?>><?php echo esc_html__( 'Circle', 'low-dealer-locator' ); ?></option>
						<option value="pin" <?php selected( $marker_style, 'pin' ); ?>><?php echo esc_html__( 'Map pin', 'low-dealer-locator' ); ?></option>
						<option value="image" <?php selected( $marker_style, 'image' ); ?>><?php echo esc_html__( 'Uploaded image', 'low-dealer-locator' ); ?></option>
					</select>
					<p class="description"><?php echo esc_html__( 'Circle uses Marker color. Map pin is the standard pin included with the map. OpenStreetMap does not publish other marker icons. Uploaded image uses one image for every dealer pin.', 'low-dealer-locator' ); ?></p>
				</td>
			</tr>
			<tr id="low-dl-marker-color-row"<?php echo ( 'circle' === $marker_style ) ? '' : ' hidden="hidden"'; ?>>
				<th scope="row">
					<label for="low-dl-marker-color"><?php echo esc_html__( 'Marker color', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input
						type="color"
						id="low-dl-marker-color"
						name="<?php echo esc_attr( $name ); ?>[marker_color]"
						value="<?php echo esc_attr( $color ); ?>"
					/>
					<p class="description"><?php echo esc_html__( 'Used when the dealer marker is a circle.', 'low-dealer-locator' ); ?></p>
				</td>
			</tr>
			<tr id="low-dl-marker-image-row"<?php echo ( 'image' === $marker_style ) ? '' : ' hidden="hidden"'; ?>>
				<th scope="row">
					<label for="low-dl-marker-image-select"><?php echo esc_html__( 'Dealer marker image', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input type="hidden" id="low-dl-marker-image-id" name="<?php echo esc_attr( $name ); ?>[marker_image_id]" value="<?php echo esc_attr( (string) $image_id ); ?>" />
					<img
						id="low-dl-marker-image-preview"
						alt="<?php echo esc_attr__( 'Dealer marker preview', 'low-dealer-locator' ); ?>"
						<?php if ( '' !== $preview ) : ?>
							src="<?php echo esc_url( $preview ); ?>"
						<?php else : ?>
							hidden="hidden"
						<?php endif; ?>
					/>
					<button
						type="button"
						class="button"
						id="low-dl-marker-image-select"
						data-title="<?php echo esc_attr__( 'Dealer marker', 'low-dealer-locator' ); ?>"
						data-button="<?php echo esc_attr__( 'Use this image', 'low-dealer-locator' ); ?>"
					><?php echo esc_html__( 'Select image', 'low-dealer-locator' ); ?></button>
					<button type="button" class="button" id="low-dl-marker-image-remove"<?php echo ( '' === $preview ) ? ' hidden="hidden"' : ''; ?>><?php echo esc_html__( 'Remove image', 'low-dealer-locator' ); ?></button>
					<p>
						<label for="low-dl-marker-image-size"><?php echo esc_html__( 'Image size', 'low-dealer-locator' ); ?></label>
						<input
							type="number"
							class="small-text"
							id="low-dl-marker-image-size"
							name="<?php echo esc_attr( $name ); ?>[marker_image_size]"
							value="<?php echo esc_attr( (string) $image_size ); ?>"
							min="16"
							max="128"
							step="1"
						/>
					</p>
					<p class="description"><?php echo esc_html__( 'Longest side in pixels, from 16 to 128. The default is 48. The image keeps its shape, and the bottom center sits on the dealer. A PNG with a transparent background works best. Until an image is chosen, dealer pins stay circles.', 'low-dealer-locator' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="low-dl-searched-marker-color"><?php echo esc_html__( 'Searched marker color', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input
						type="color"
						id="low-dl-searched-marker-color"
						name="<?php echo esc_attr( $name ); ?>[searched_marker_color]"
						value="<?php echo esc_attr( $searched ); ?>"
					/>
					<p class="description"><?php echo esc_html__( 'The zip, address, or location that was searched. Hover or click that marker to see the search text.', 'low-dealer-locator' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="low-dl-default-zoom"><?php echo esc_html__( 'Default zoom', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input
						type="number"
						class="small-text"
						id="low-dl-default-zoom"
						name="<?php echo esc_attr( $name ); ?>[default_zoom]"
						value="<?php echo esc_attr( (string) (int) $zoom ); ?>"
						min="1"
						max="18"
						step="1"
					/>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="low-dl-tile-url"><?php echo esc_html__( 'Map tile URL', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input
						type="url"
						class="large-text code"
						id="low-dl-tile-url"
						name="<?php echo esc_attr( $name ); ?>[tile_url]"
						value="<?php echo esc_attr( $tile_url ); ?>"
					/>
					<p class="description">
						<?php echo esc_html__( 'Uses OpenStreetMap by default. Must include {z}, {x} and {y}. The public OpenStreetMap tile servers are for light use; use a tile provider that allows your traffic for busy sites.', 'low-dealer-locator' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="low-dl-tile-attribution"><?php echo esc_html__( 'Extra map attribution', 'low-dealer-locator' ); ?></label>
				</th>
				<td>
					<input
						type="text"
						class="large-text"
						id="low-dl-tile-attribution"
						name="<?php echo esc_attr( $name ); ?>[tile_attribution]"
						value="<?php echo esc_attr( $credit ); ?>"
						maxlength="200"
					/>
					<p class="description">
						<?php echo esc_html__( 'Optional. Added after \'© OpenStreetMap contributors\', for example to credit another tile provider.', 'low-dealer-locator' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Read-only embed code. This tab does not save settings.
	 *
	 * @return void
	 */
	private function render_embed() {
		$code = LOW_DL_Shortcode::embed_code();
		?>
		<div class="low-dl-embed-panel">
			<p><?php echo esc_html__( 'Copy this code to show the dealer locator on another website. It uses the same map, search, and colors as the Locator tab.', 'low-dealer-locator' ); ?></p>
			<p>
				<label for="low-dl-embed-code"><?php echo esc_html__( 'Embed code', 'low-dealer-locator' ); ?></label>
			</p>
			<textarea id="low-dl-embed-code" class="large-text code" rows="4" readonly><?php echo esc_textarea( $code ); ?></textarea>
			<p>
				<button type="button" class="button" id="low-dl-embed-copy" data-copied="<?php echo esc_attr__( 'Copied', 'low-dealer-locator' ); ?>"><?php echo esc_html__( 'Copy embed code', 'low-dealer-locator' ); ?></button>
			</p>
			<p class="description"><?php echo esc_html__( 'Paste this on the other website. WordPress serves /embed.js with a one-hour cache so third-party sites pick up updates. The frame starts at a height based on the page width, then matches the locator after it loads. Use my location works when the other site is https and the browser allows location. Cloudflare must rewrite /embed.js to /index.php?low_dl_embed_js=1, not to the file under wp-content/plugins. After a plugin release, purge Cloudflare for /embed.js.', 'low-dealer-locator' ); ?></p>
			<p>
				<a href="<?php echo esc_url( LOW_DL_Shortcode::embed_script_url() ); ?>"><?php echo esc_html__( 'Open the embed script', 'low-dealer-locator' ); ?></a>
				<span aria-hidden="true"> · </span>
				<a href="<?php echo esc_url( LOW_DL_Shortcode::embed_url() ); ?>"><?php echo esc_html__( 'Open the embed page', 'low-dealer-locator' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Read-only instructions. This tab does not save settings.
	 *
	 * @return void
	 */
	private function render_instructions() {
		$tabs = array(
			'general'   => $this->get_tab_url( 'general' ),
			'import'    => $this->get_tab_url( 'import' ),
			'mapping'   => $this->get_tab_url( 'mapping' ),
			'geocoding' => $this->get_tab_url( 'geocoding' ),
			'locator'   => $this->get_tab_url( 'locator' ),
		);
		?>
		<div class="low-dl-docs">
			<p><?php echo esc_html__( 'LOW Dealer Locator attaches a service area to dealer records and shows those dealers on a map. A service area can be a radius, US states, zip codes, or any combination. Visitors can search by zip code, street address, or their current location.', 'low-dealer-locator' ); ?></p>
			<ul class="low-dl-docs-contents">
				<li><a href="#low-dl-docs-start"><?php echo esc_html__( 'Start here', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-dealer"><?php echo esc_html__( 'Add a dealer', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-import"><?php echo esc_html__( 'Import zip codes', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-mapping"><?php echo esc_html__( 'Read fields you already store', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-geo"><?php echo esc_html__( 'Look up coordinates', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-locator"><?php echo esc_html__( 'Set how the locator behaves', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-place"><?php echo esc_html__( 'Place the locator on a page', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-service-area"><?php echo esc_html__( 'Edit a service area on the front end', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-visitor"><?php echo esc_html__( 'What a visitor sees', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-json"><?php echo esc_html__( 'Dealer list address', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-cache"><?php echo esc_html__( 'Cache the JSON addresses', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-update"><?php echo esc_html__( 'Install an update', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-remove"><?php echo esc_html__( 'Remove the plugin', 'low-dealer-locator' ); ?></a></li>
				<li><a href="#low-dl-docs-privacy"><?php echo esc_html__( 'Map and address privacy', 'low-dealer-locator' ); ?></a></li>
			</ul>

			<h2 id="low-dl-docs-start"><?php echo esc_html__( 'Start here', 'low-dealer-locator' ); ?></h2>
			<ol>
				<li>
					<?php
					echo wp_kses(
						sprintf(
							/* translators: %s: URL of the General settings tab. */
							__( 'Open the <a href="%s">General</a> tab.', 'low-dealer-locator' ),
							esc_url( $tabs['general'] )
						),
						array(
							'a' => array(
								'href' => array(),
							),
						)
					);
					?>
				</li>
				<li><?php echo esc_html__( 'Check the post types that already hold dealers, or check “Create a Dealer Locator post type”. That adds a Dealers menu for editing. Those screens do not create public dealer pages.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Save. Only published dealers from the selected post types appear in the locator. Password-protected dealers are left out.', 'low-dealer-locator' ); ?></li>
			</ol>

			<h2 id="low-dl-docs-dealer"><?php echo esc_html__( 'Add a dealer', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'Open the dealer and set the title. The title is the name visitors see.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'In Service area, use any combination of a radius, checked states, and zip codes. A visitor matches when their search point is inside the radius, their zip is in a checked state, or their zip is listed. The radius uses the distance unit from the Locator tab and needs map coordinates on the dealer. Leave the radius blank for none. Zip codes can be separated by commas, spaces, or new lines. A ZIP+4 such as 30301-1234 is stored as 30301. A 3-digit or 4-digit number is padded with leading zeros. Duplicates are removed. A value that is not a zip is skipped, and a notice lists the skipped values after you save.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'In Dealer Details, fill in email, website, phone, street, city, state, ZIP code, full address, latitude, and longitude. A field appears there only when Field Mapping leaves it set to Plugin field. The plugin fills latitude and longitude from the address when you save, unless you check “Don\'t auto-geocode this dealer (use the coordinates entered here)”. When Full address is set to override, a value there is the physical location.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-import"><?php echo esc_html__( 'Import zip codes', 'low-dealer-locator' ); ?></h2>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: URL of the Import settings tab. */
						__( 'On the <a href="%s">Import</a> tab, upload a .csv file of 2 MB or less, with at most 5,000 data rows.', 'low-dealer-locator' ),
						esc_url( $tabs['import'] )
					),
					array(
						'a' => array(
							'href' => array(),
						),
					)
				);
				?>
			</p>
			<p><?php echo esc_html__( 'The first row must name the columns dealer and zip. The dealer column is a post ID or an exact title. Put one zip in each row, or several zips in one cell separated by commas, spaces, or semicolons.', 'low-dealer-locator' ); ?></p>
			<pre><?php echo esc_html( "dealer,zip\n42,30301\nAcme Propane,\"30302, 30303\"" ); ?></pre>
			<p><?php echo esc_html__( 'Add to existing zips keeps the zips already stored and adds the ones in the file.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'Replace existing zips for dealers in this file overwrites the stored zips of dealers who appear in the file. Check “I understand this overwrites those dealers\' current zips” before importing. Dealers who are not in the file stay as they are.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-mapping"><?php echo esc_html__( 'Read fields you already store', 'low-dealer-locator' ); ?></h2>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: URL of the Field Mapping settings tab. */
						__( 'Use the <a href="%s">Field Mapping</a> tab when contact details, the address, or coordinates already live in custom fields, ACF fields, or the post title, excerpt, or content.', 'low-dealer-locator' ),
						esc_url( $tabs['mapping'] )
					),
					array(
						'a' => array(
							'href' => array(),
						),
					)
				);
				?>
			</p>
			<p><?php echo esc_html__( 'For each dealer post type, set Email, Website, Phone, Street, City, State, ZIP code, Full address, Latitude, and Longitude. The dealer name is always the post title.', 'low-dealer-locator' ); ?></p>
			<ul>
				<li><?php echo esc_html__( 'Plugin field stores the value in Dealer Details.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Custom field (post meta) reads a meta key you name.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'ACF field reads an ACF field name. ACF must be active.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Core field reads the title, excerpt, or content.', 'low-dealer-locator' ); ?></li>
			</ul>
			<p><?php echo esc_html__( 'Mapping reads those other sources. Dealer Details and the geocoder write the plugin\'s own fields. A custom field or ACF field left blank is read from the plugin field instead. Select at least one dealer post type on the General tab before this tab has anything to map.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'Full address reads one line, such as 7617 Duncan Bridge Rd. Cleveland, GA 30528. Check “Use this address instead of Street, City, State, and ZIP when it has a value” when that line is the physical location. The map, the popup, and coordinate lookup then use it. An empty full address leaves the separate address fields in place. Save each dealer again so existing coordinates are looked up from the full address.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-geo"><?php echo esc_html__( 'Look up coordinates', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'Distance search needs a numeric latitude and longitude. Dealers without coordinates can still match a zip search. They are left out of distance results.', 'low-dealer-locator' ); ?></p>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: URL of the Geocoding settings tab. */
						__( 'On the <a href="%s">Geocoding</a> tab, the default service is the public Nominatim service. It is for light use. Enter a contact email so requests identify this site. Leave the email blank to use the site admin email. Country codes default to us. Leave them blank to search worldwide.', 'low-dealer-locator' ),
						esc_url( $tabs['geocoding'] )
					),
					array(
						'a' => array(
							'href' => array(),
						),
					)
				);
				?>
			</p>
			<p><?php echo esc_html__( 'A paid or self-hosted service that accepts the same search URL can be entered in Geocoder URL. The public Nominatim service does not need an API key. Leave API key blank. A later blank key keeps a key that is already saved. Check “Remove the saved key” to clear it.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'Saving a dealer queues a lookup from the street, city, state, and ZIP code. When Full address is set to override and has a value, that line is used instead. The queue runs on WP-Cron. If WP-Cron is turned off, a server cron job must request wp-cron.php. The Geocoding tab shows how many dealers are waiting, when the next run is scheduled, and what the last run found. The public dealers JSON includes only dealers with map coordinates. The Geocoding tab lists published dealers that are missing latitude and longitude. On the Dealer Locator settings screen and on dealer list screens, administrators see a notice naming those dealers. The notice has a close button. It stays closed until that list of dealers changes.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'The Geocoding tab can copy coordinates Toolset stores for Physical Location, including the latitude and longitude the editor shows. It fills empty plugin latitude and longitude only. A Physical Location with no coordinates is skipped. Coordinates that are already saved are left as they are.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-locator"><?php echo esc_html__( 'Set how the locator behaves', 'low-dealer-locator' ); ?></h2>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: URL of the Locator settings tab. */
						__( 'On the <a href="%s">Locator</a> tab:', 'low-dealer-locator' ),
						esc_url( $tabs['locator'] )
					),
					array(
						'a' => array(
							'href' => array(),
						),
					)
				);
				?>
			</p>
			<ul>
				<li><?php echo esc_html__( 'Number of nearest dealers, from 1 to 50. The default is 5. The locator also lets a visitor choose 5, 10, 25, or 50. Changing Show updates the current search.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Maximum distance. 0 means no limit.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Distance unit: miles or kilometers.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Use my location matches zip codes and states. Leave it checked to try that behavior. Uncheck it to match only a radius, then the closest dealers.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Headings and the empty-state message. A blank field uses the placeholder text.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Map height in pixels, from 200 to 1200. The default is 450.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Dealer marker: a colored circle, the standard map pin, or one uploaded image. OpenStreetMap does not publish other marker icons. Marker color applies to the circle. Image size is the longest side in pixels, from 16 to 128. The default is 48. Until an image is chosen, dealer pins stay circles.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Searched marker color. The default is blue. Hover or click that marker to see the zip, address, or coordinates that were searched.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Default zoom, from 1 to 18. The default is 4.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Map tile URL. The default is OpenStreetMap and must include {z}, {x}, and {y}. Public OpenStreetMap tiles are for light use.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Extra map attribution is added after © OpenStreetMap contributors.', 'low-dealer-locator' ); ?></li>
			</ul>

			<h2 id="low-dl-docs-place"><?php echo esc_html__( 'Place the locator on a page', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'Any of these shows the same locator.', 'low-dealer-locator' ); ?></p>
			<ul>
				<li><code>[low_dealer_locator]</code></li>
				<li><code>[low_dealer_locator height="600" zoom="10"]</code></li>
				<li><code>[low_dealer_locator sticky_offset="80"]</code></li>
				<li><code>[low_dealer_locator sticky="0"]</code></li>
			</ul>
			<p><?php echo esc_html__( 'Height is 200 to 1200 pixels. Zoom is 1 to 18. A missing or out-of-range value uses the Locator tab. The Dealer Locator block and the Dealer Locator widget accept the same height and zoom. Leave them blank to use the Locator tab. On a wide screen the results list can grow with the page, and the map stays in view while that list scrolls. sticky_offset is extra space in pixels under a fixed header (0 to 400). sticky="0" keeps the map in place.', 'low-dealer-locator' ); ?></p>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: URL of the Embed settings tab. */
						__( 'To place the same map on another website, copy the embed code from the <a href="%s">Embed</a> tab.', 'low-dealer-locator' ),
						esc_url( $this->get_tab_url( 'embed' ) )
					),
					array(
						'a' => array(
							'href' => array(),
						),
					)
				);
				?>
			</p>

			<h2 id="low-dl-docs-service-area"><?php echo esc_html__( 'Edit a service area on the front end', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'Put this shortcode in the content of a dealer:', 'low-dealer-locator' ); ?></p>
			<ul>
				<li><code>[low_dealer_service_area]</code></li>
				<li><code>[low_dealer_service_area id="123"]</code></li>
			</ul>
			<p><?php echo esc_html__( 'A logged-in person with a role selected under Dealer Service Area on the General tab sees a Dealer Service Area button. The button opens the radius, states, zip codes, and, when this plugin stores them, latitude and longitude. Save service area stores them with the same rules as the dealer editor. Other visitors do not see the button.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'Another plugin can show the same shortcode. Pass id (or post_id) when the page being viewed is not the dealer. do_shortcode() works after this plugin has loaded. After saving, the editor returns to the page that showed the form. The low_dl_service_area_post_id filter can supply the dealer id, and low_dl_service_area_return_url can supply the return page.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-visitor"><?php echo esc_html__( 'What a visitor sees', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'The visitor can search by a 5-digit zip, a street address, or Use my location. Use my location is the button on the left of the search field. The button puts the place it found in the search field: the zip when that lookup succeeds, otherwise the coordinates. A search marks that place and shows a pin for each matching dealer. Hover or click the searched marker to see the same place.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'A dealer who lists the zip, checks that state, or covers the search point with a radius is shown first, under the heading for dealers who serve the area. If none do, the locator shows the nearest dealers that have coordinates. A state matches a zip search, and an address search when the lookup includes a state. With Use my location matching zip codes and states, that button matches the same way from the visitor’s coordinates. The radius still uses the exact location.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'Use my location is available on an https page when the browser allows location. While that Locator option is checked, the coordinates are sent from this server to the geocoder to find the zip and state. They are not stored. If the lookup fails, the button matches the radius and then the closest dealers. Uncheck the option to skip that lookup and restore the previous behavior.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'Hovering a dealer pin shows the dealer name. Clicking a dealer pin opens a popup with the dealer\'s name, address, phone, email, and website. After a search, the popup also shows the distance. A phone, email, or website line appears only when that dealer has one.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'An empty search or a value that is not a 5-digit zip shows a message on the page and does not look anything up. If nothing is within the maximum distance, the empty-state message is shown. The map does not zoom with the mouse wheel until the visitor clicks or focuses the map.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-json"><?php echo esc_html__( 'Dealer list address', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'This address lists published dealers that have a service location: coordinates, an address ZIP, zip codes, a radius, or at least one state. A dealer with only a name is left out. Drafts and password-protected dealers are left out too. Search is at the same namespace under /search. Both responses are cached. Saving a dealer, or Clear dealer cache on the General tab, refreshes them.', 'low-dealer-locator' ); ?></p>
			<p>
				<a href="<?php echo esc_url( 'https://alliance360.southeastpropane.org/wp-json/low-dealer-locator/v1/dealers' ); ?>">
					<?php echo esc_html( 'https://alliance360.southeastpropane.org/wp-json/low-dealer-locator/v1/dealers' ); ?>
				</a>
			</p>

			<h2 id="low-dl-docs-cache"><?php echo esc_html__( 'Cache the JSON addresses', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'The dealers list and search responses send public Cache-Control headers. Cloudflare often skips JSON unless a Cache Rule makes those URLs eligible and tells the edge to respect the origin headers. Do not vary on Origin; these responses use Access-Control-Allow-Origin: * so one cached copy works for every embed host.', 'low-dealer-locator' ); ?></p>
			<ol>
				<li><?php echo esc_html__( 'In Cloudflare, open Caching, Cache Rules, and create a rule.', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'When incoming requests match: URI Path starts with /wp-json/low-dealer-locator/', 'low-dealer-locator' ); ?></li>
				<li><?php echo esc_html__( 'Then: Eligible for cache. Origin Cache Control: On. Browser TTL: Respect origin.', 'low-dealer-locator' ); ?></li>
			</ol>
			<p><?php echo esc_html__( 'After an import or Clear dealer cache, purge that path prefix if the edge still shows old results past the shared max-age.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-update"><?php echo esc_html__( 'Install an update', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'On the Plugins screen, choose Check for updates. WordPress installs a GitHub release when its version is newer than the copy on this site. Install from that screen. Uploading the GitHub zip through Plugins, Add New creates a second plugin folder instead of replacing this one.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-remove"><?php echo esc_html__( 'Remove the plugin', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'On the General tab, leave “Delete all plugin data when the plugin is deleted” unchecked. Deleting the plugin then leaves the zip tables, settings, and dealer fields in place. Checking it removes that plugin data when the plugin is deleted. Dealer posts are kept either way.', 'low-dealer-locator' ); ?></p>

			<h2 id="low-dl-docs-privacy"><?php echo esc_html__( 'Map and address privacy', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'Each visitor\'s browser requests map tiles from the tile server on the Locator tab. The default server is tile.openstreetmap.org. The visitor\'s IP address and the map area are sent there.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'Dealer addresses are sent to the geocoder when a dealer is saved. A visitor\'s typed address, a zip that is not in the bundled US zip table, and Use my location coordinates when that Locator option is checked, are sent from this server during a search. The default geocoder is nominatim.openstreetmap.org. Each request includes the site name, the site URL, and the contact email from the Geocoding tab. Successful lookups are remembered on this server for 30 days so the same query is not sent again. They are not tied to a visitor.', 'low-dealer-locator' ); ?></p>
			<p><?php echo esc_html__( 'The plugin does not set cookies. The public OpenStreetMap tile and Nominatim services are for light use. If you change the tile URL or geocoder URL, follow that provider\'s terms.', 'low-dealer-locator' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function plugin_action_links( $links ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}

		$url = admin_url( 'options-general.php?page=' . self::MENU_SLUG );

		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'low-dealer-locator' ) . '</a>'
		);

		return $links;
	}

	/**
	 * Notice after the dealer cache is cleared.
	 *
	 * @return void
	 */
	private function render_clear_cache_notice() {
		$key = 'low_dl_cache_cleared_' . get_current_user_id();

		if ( ! get_transient( $key ) ) {
			return;
		}

		delete_transient( $key );
		?>
		<div class="notice notice-success is-dismissible">
			<p><?php echo esc_html__( 'Dealer cache cleared. The next search and dealers request will rebuild the lists.', 'low-dealer-locator' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Separate form that bumps low_dl_data_version.
	 *
	 * @return void
	 */
	private function render_clear_cache_form() {
		?>
		<div class="low-dl-clear-cache">
			<h2><?php echo esc_html__( 'Dealer cache', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html__( 'The public dealers list and search results are cached. Saving a dealer already refreshes that cache. Use this if a visitor still sees old results.', 'low-dealer-locator' ); ?></p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::CLEAR_CACHE_ACTION ); ?>" />
				<?php wp_nonce_field( self::CLEAR_CACHE_NONCE ); ?>
				<?php submit_button( __( 'Clear dealer cache', 'low-dealer-locator' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Bump the dealer data version.
	 *
	 * @return void
	 */
	public function handle_clear_cache() {
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::CLEAR_CACHE_NONCE ) ) {
			wp_die( esc_html__( 'The cache request could not be verified.', 'low-dealer-locator' ), '', array( 'response' => 403 ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to clear the dealer cache.', 'low-dealer-locator' ), '', array( 'response' => 403 ) );
		}

		LOW_DL_REST::clear_cache();
		set_transient( 'low_dl_cache_cleared_' . get_current_user_id(), 1, 60 );

		wp_safe_redirect( $this->get_tab_url( 'general' ) );
		exit;
	}

	/**
	 * Assets for this settings screen only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( 'settings_page_' . self::MENU_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'low-dl-admin',
			LOW_DL_URL . 'assets/css/admin.css',
			array(),
			LOW_DL_VERSION
		);

		$script_deps = array();

		if ( 'locator' === $this->get_current_tab() ) {
			wp_enqueue_media();
			$script_deps[] = 'media-editor';
		}

		wp_enqueue_script(
			'low-dl-admin',
			LOW_DL_URL . 'assets/js/admin.js',
			$script_deps,
			LOW_DL_VERSION,
			true
		);
	}
}
