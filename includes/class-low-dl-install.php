<?php
/**
 * Activation and stored defaults.
 *
 * @package LOW_Dealer_Locator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activation and database upgrades.
 */
class LOW_DL_Install {

	/**
	 * Database table layout. Bump only when create_tables() changes.
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * Option storing SCHEMA_VERSION.
	 */
	const SCHEMA_OPTION = 'low_dl_schema_version';

	/**
	 * Add default settings, create tables, and record the schema version.
	 *
	 * @return void
	 */
	public static function activate() {
		require_once LOW_DL_PATH . 'includes/class-low-dl-settings.php';

		if ( false === get_option( 'low_dl_settings' ) ) {
			add_option( 'low_dl_settings', LOW_DL_Settings::defaults() );
		}

		self::create_tables();
		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, true );

		require_once LOW_DL_PATH . 'includes/class-low-dl-centroid-table.php';
		LOW_DL_Centroid_Table::load();

		self::ensure_embed_script_rewrite( true );

		update_option( 'low_dl_db_version', LOW_DL_VERSION );
	}

	/**
	 * Create or update the dealer zip and centroid tables.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table_name      = $wpdb->prefix . 'low_dl_dealer_zips';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
post_id BIGINT UNSIGNED NOT NULL,
zip CHAR(5) NOT NULL,
PRIMARY KEY  (post_id, zip),
KEY zip (zip)
) {$charset_collate};";

		dbDelta( $sql );

		$centroids     = $wpdb->prefix . 'low_dl_zip_centroids';
		$centroids_sql = "CREATE TABLE {$centroids} (
zip CHAR(5) NOT NULL,
lat DECIMAL(9,6) NOT NULL,
lng DECIMAL(9,6) NOT NULL,
PRIMARY KEY  (zip)
) {$charset_collate};";

		dbDelta( $centroids_sql );
	}

	/**
	 * Bring an existing install up to the current schema.
	 *
	 * One option read when the version already matches.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'low_dl_db_version' ) === LOW_DL_VERSION ) {
			return;
		}

		$schema = get_option( self::SCHEMA_OPTION, 0 );

		if ( (int) $schema !== self::SCHEMA_VERSION ) {
			self::create_tables();
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, true );
		}

		if ( empty( get_option( 'low_dl_centroids_loaded' ) ) && ! wp_next_scheduled( 'low_dl_load_centroids' ) ) {
			wp_schedule_single_event( time() + 10, 'low_dl_load_centroids' );
		}

		self::ensure_embed_script_rewrite( false );
		update_option( 'low_dl_db_version', LOW_DL_VERSION );
	}

	/**
	 * Register /embed.js. Flush permalinks only when that rule is missing, or on activate.
	 *
	 * @param bool $force_flush Always rewrite the stored rules.
	 * @return void
	 */
	private static function ensure_embed_script_rewrite( $force_flush ) {
		global $wp_rewrite;

		if ( ! $wp_rewrite instanceof WP_Rewrite ) {
			return;
		}

		require_once LOW_DL_PATH . 'includes/class-low-dl-shortcode.php';

		LOW_DL_Shortcode::register_embed_script_rewrite();

		if ( ! $force_flush ) {
			$rules = get_option( 'rewrite_rules' );

			if ( is_array( $rules ) && ( isset( $rules['^embed\.js$'] ) || isset( $rules['embed\.js$'] ) ) ) {
				return;
			}
		}

		flush_rewrite_rules( false );
	}
}
