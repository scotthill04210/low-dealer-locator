<?php
/**
 * Background geocoding queue for dealer addresses.
 *
 * @package LOW_Dealer_Locator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queues published dealers and geocodes them on a cron hook.
 */
class LOW_DL_Geo_Queue {

	/**
	 * Option storing post ID => attempt count.
	 */
	const QUEUE_OPTION = 'low_dl_geo_queue';

	/**
	 * Option storing the last queue run.
	 */
	const STATS_OPTION = 'low_dl_geo_queue_stats';

	/**
	 * Cron hook that drains the queue.
	 */
	const CRON_HOOK = 'low_dl_process_geo_queue';

	/**
	 * Hash of the address that was last geocoded.
	 */
	const META_HASH = '_low_dl_geo_hash';

	/**
	 * Last lookup result: ok, not_found, or error.
	 */
	const META_STATUS = '_low_dl_geo_status';

	/**
	 * Maximum queued dealers.
	 */
	const QUEUE_CAP = 5000;

	/**
	 * Transient that keeps two processors from running at once.
	 */
	const LOCK_KEY = 'low_dl_geo_queue_lock';

	/**
	 * How many failures remove a dealer from the queue.
	 */
	const MAX_ATTEMPTS = 3;

	/**
	 * User meta that remembers a closed missing-coordinates notice.
	 */
	const DISMISS_META = 'low_dl_missing_notice_dismissed';

	/**
	 * Toolset address field on location records.
	 */
	const PHYSICAL_META = 'wpcf-physical-location';

	/**
	 * Types slug for Physical Location, without the wpcf- prefix.
	 */
	const PHYSICAL_FIELD_SLUG = 'physical-location';

	/**
	 * Register save, delete, cron, and admin hooks.
	 */
	public function __construct() {
		add_action( 'save_post', array( $this, 'maybe_enqueue' ), 30, 2 );
		add_action( 'deleted_post', array( $this, 'remove_deleted' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'process' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_notice_script' ) );
		add_action( 'admin_post_low_dl_geocode_missing', array( $this, 'handle_backfill' ) );
		add_action( 'admin_post_low_dl_copy_physical', array( $this, 'handle_physical_copy' ) );
		add_action( 'wp_ajax_low_dl_dismiss_missing_notice', array( $this, 'dismiss_missing_notice' ) );
	}

	/**
	 * Street, city, state, and zip used for geocoding and the locator.
	 *
	 * @param int $post_id Post ID.
	 * @return array{street: string, city: string, state: string, zip: string}
	 */
	public static function get_address( $post_id ) {
		return LOW_DL_Field_Mapper::get_address( $post_id );
	}

	/**
	 * Hash of a non-empty address, or an empty string.
	 *
	 * @param array $address Address parts.
	 * @return string
	 */
	public static function address_hash( $address ) {
		if ( ! is_array( $address ) ) {
			return '';
		}

		$parts = array();

		foreach ( array( 'street', 'city', 'state', 'zip' ) as $key ) {
			if ( ! isset( $address[ $key ] ) || ! is_scalar( $address[ $key ] ) ) {
				continue;
			}

			$part = strtolower( trim( (string) $address[ $key ] ) );

			if ( '' !== $part ) {
				$parts[] = $part;
			}
		}

		if ( empty( $parts ) ) {
			return '';
		}

		return md5( implode( '|', $parts ) );
	}

	/**
	 * Whether this published dealer may be geocoded into plugin coordinates.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function can_geocode( $post_id ) {
		$post = get_post( (int) $post_id );

		if ( ! ( $post instanceof WP_Post ) ) {
			return false;
		}

		if ( 'publish' !== $post->post_status ) {
			return false;
		}

		if ( ! in_array( $post->post_type, LOW_DL_Settings::get_dealer_post_types(), true ) ) {
			return false;
		}

		if ( ! LOW_DL_Field_Mapper::is_own( $post->post_type, 'lat' ) || ! LOW_DL_Field_Mapper::is_own( $post->post_type, 'lng' ) ) {
			return false;
		}

		$manual = get_post_meta( $post->ID, LOW_DL_Field_Mapper::GEO_MANUAL_KEY, true );

		if ( is_scalar( $manual ) && '1' === (string) $manual ) {
			return false;
		}

		return true;
	}

	/**
	 * Queue a dealer whose address changed.
	 *
	 * No nonce or capability check: this only schedules a background lookup of already-saved data.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post    Saved post.
	 * @return void
	 */
	public function maybe_enqueue( $post_id, $post = null ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Quick Edit and bulk edit do not submit the address.
		if ( self::is_quick_or_bulk_edit() ) {
			return;
		}

		if ( ! ( $post instanceof WP_Post ) ) {
			$post = get_post( $post_id );
		}

		if ( ! ( $post instanceof WP_Post ) || 'revision' === $post->post_type ) {
			return;
		}

		if ( ! in_array( $post->post_type, LOW_DL_Settings::get_dealer_post_types(), true ) ) {
			return;
		}

		if ( ! self::can_geocode( $post_id ) ) {
			return;
		}

		$hash = self::address_hash( self::get_address( $post_id ) );

		if ( '' === $hash ) {
			return;
		}

		$stored = get_post_meta( $post_id, self::META_HASH, true );

		if ( ! is_string( $stored ) ) {
			$stored = '';
		}

		if ( $hash === $stored ) {
			return;
		}

		if ( '' === $stored && self::has_valid_coordinates( $post_id ) ) {
			update_post_meta( $post_id, self::META_HASH, $hash );
			update_post_meta( $post_id, self::META_STATUS, 'ok' );
			return;
		}

		self::enqueue( $post_id );
	}

	/**
	 * Add a dealer to the queue and schedule a run.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function enqueue( $post_id ) {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 ) {
			return false;
		}

		$queue = self::get_queue();

		if ( ! isset( $queue[ $post_id ] ) && count( $queue ) >= self::QUEUE_CAP ) {
			self::schedule( 5 );
			return false;
		}

		$queue[ $post_id ] = 0;
		self::save_queue( $queue );
		self::schedule( 5 );

		return true;
	}

	/**
	 * Drop a deleted post from the queue.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function remove_deleted( $post_id ) {
		$post_id = (int) $post_id;
		$queue   = self::get_queue();

		if ( ! isset( $queue[ $post_id ] ) ) {
			return;
		}

		unset( $queue[ $post_id ] );
		self::save_queue( $queue );
	}

	/**
	 * Geocode queued dealers until the time budget or a rate limit.
	 *
	 * @return void
	 */
	public static function process() {
		if ( get_transient( self::LOCK_KEY ) ) {
			return;
		}

		set_transient( self::LOCK_KEY, 1, 60 );

		try {
			self::run_queue();
		} finally {
			delete_transient( self::LOCK_KEY );
		}
	}

	/**
	 * Missing-coordinate warning and the one-time queued notice.
	 *
	 * @return void
	 */
	public function render_notices() {
		if ( ! self::is_notice_screen() ) {
			return;
		}

		if ( current_user_can( 'manage_options' ) ) {
			$this->render_queued_notice();
			$this->render_physical_copy_notice();
		}

		if ( self::current_user_is_administrator() ) {
			$this->render_missing_notice();
		}
	}

	/**
	 * Script that remembers when an administrator closes the missing-coordinates notice.
	 *
	 * @return void
	 */
	public function enqueue_notice_script() {
		if ( ! self::current_user_is_administrator() || ! self::is_notice_screen() ) {
			return;
		}

		wp_enqueue_script(
			'low-dl-admin',
			LOW_DL_URL . 'assets/js/admin.js',
			array(),
			LOW_DL_VERSION,
			true
		);
	}

	/**
	 * Store the closed notice so it stays hidden for this administrator.
	 *
	 * @return void
	 */
	public function dismiss_missing_notice() {
		if ( ! self::current_user_is_administrator() ) {
			wp_send_json_error( null, 403 );
		}

		check_ajax_referer( 'low_dl_dismiss_missing_notice', 'nonce' );

		$signature = '';

		if ( isset( $_POST['signature'] ) && is_scalar( $_POST['signature'] ) ) {
			$signature = sanitize_text_field( wp_unslash( (string) $_POST['signature'] ) );
		}

		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $signature ) ) {
			wp_send_json_error( null, 400 );
		}

		update_user_meta( get_current_user_id(), self::DISMISS_META, $signature );
		wp_send_json_success();
	}

	/**
	 * Whether the current user has the Administrator role.
	 *
	 * @return bool
	 */
	private static function current_user_is_administrator() {
		$user = wp_get_current_user();

		if ( ! ( $user instanceof WP_User ) ) {
			return false;
		}

		return in_array( 'administrator', (array) $user->roles, true );
	}

	/**
	 * Queue published dealers that still need coordinates.
	 *
	 * @return void
	 */
	public function handle_backfill() {
		$nonce = '';

		if ( isset( $_POST['low_dl_geo_nonce'] ) && is_scalar( $_POST['low_dl_geo_nonce'] ) ) {
			$nonce = (string) wp_unslash( $_POST['low_dl_geo_nonce'] );
		}

		if ( ! wp_verify_nonce( $nonce, 'low_dl_geocode_missing' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to geocode dealers.', 'low-dealer-locator' ), '', array( 'response' => 403 ) );
		}

		$queued = 0;

		foreach ( LOW_DL_REST::get_dealers() as $dealer ) {
			if ( ! is_array( $dealer ) || empty( $dealer['id'] ) ) {
				continue;
			}

			$post_id = (int) $dealer['id'];

			if ( ! self::can_geocode( $post_id ) || self::has_valid_coordinates( $post_id ) ) {
				continue;
			}

			$address = self::get_address( $post_id );
			$hash    = self::address_hash( $address );

			if ( '' === $hash ) {
				continue;
			}

			$stored = get_post_meta( $post_id, self::META_HASH, true );
			$status = get_post_meta( $post_id, self::META_STATUS, true );

			if ( is_string( $stored ) && $hash === $stored && 'not_found' === $status ) {
				continue;
			}

			if ( ! self::enqueue( $post_id ) ) {
				continue;
			}

			delete_post_meta( $post_id, self::META_STATUS );
			$queued++;
		}

		$redirect = wp_get_referer();

		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = admin_url( 'options-general.php?page=' . LOW_DL_Settings::MENU_SLUG );
		}

		wp_safe_redirect( add_query_arg( 'low_dl_queued', $queued, $redirect ) );
		exit;
	}

	/**
	 * Whether both plugin coordinates are in range.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function has_valid_coordinates( $post_id ) {
		$lat = get_post_meta( $post_id, LOW_DL_Field_Mapper::own_key( 'lat' ), true );
		$lng = get_post_meta( $post_id, LOW_DL_Field_Mapper::own_key( 'lng' ), true );

		return self::is_valid_coordinate( $lat, 90 ) && self::is_valid_coordinate( $lng, 180 );
	}

	/**
	 * Whether a meta value is a number inside the coordinate range.
	 *
	 * @param mixed $value Stored value.
	 * @param int   $max   Absolute maximum.
	 * @return bool
	 */
	private static function is_valid_coordinate( $value, $max ) {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}

		if ( ! is_numeric( $value ) ) {
			return false;
		}

		$number = (float) $value;

		return $number >= ( 0 - $max ) && $number <= $max;
	}

	/**
	 * Plain decimal string with six digits after the decimal point.
	 *
	 * @param float $number Coordinate.
	 * @return string
	 */
	private static function format_coordinate( $number ) {
		$formatted = sprintf( '%.6F', (float) $number );

		if ( '-0.000000' === $formatted ) {
			return '0.000000';
		}

		return $formatted;
	}

	/**
	 * Queue as post ID => attempts.
	 *
	 * @return array<int, int>
	 */
	private static function get_queue() {
		$stored = get_option( self::QUEUE_OPTION, array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$queue = array();

		foreach ( $stored as $post_id => $attempts ) {
			$post_id = (int) $post_id;

			if ( $post_id <= 0 ) {
				continue;
			}

			$queue[ $post_id ] = max( 0, (int) $attempts );
		}

		return $queue;
	}

	/**
	 * Persist the queue without autoloading it.
	 *
	 * @param array $queue Post ID => attempts.
	 * @return void
	 */
	private static function save_queue( array $queue ) {
		update_option( self::QUEUE_OPTION, $queue, false );
	}

	/**
	 * Persist the last queue run without autoloading it.
	 *
	 * @param array $stats Run counts and timestamps.
	 * @return void
	 */
	private static function save_stats( array $stats ) {
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Last queue run, or an empty array.
	 *
	 * @return array
	 */
	private static function get_stats() {
		$stored = get_option( self::STATS_OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Schedule one processor run when none is waiting.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private static function schedule( $delay ) {
		if ( wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( time() + (int) $delay, self::CRON_HOOK );
	}

	/**
	 * Drain the queue for up to 20 seconds.
	 *
	 * @return void
	 */
	private static function run_queue() {
		$queue        = self::get_queue();
		$started      = microtime( true );
		$started_at   = time();
		$rate_limited = false;
		$ok           = 0;
		$not_found    = 0;
		$failed       = 0;
		$skipped      = 0;
		$lookups      = 0;

		foreach ( array_keys( $queue ) as $post_id ) {
			if ( ( microtime( true ) - $started ) >= 20 ) {
				break;
			}

			if ( ! isset( $queue[ $post_id ] ) ) {
				continue;
			}

			$post = get_post( $post_id );

			if ( ! ( $post instanceof WP_Post ) || ! self::can_geocode( $post_id ) ) {
				unset( $queue[ $post_id ] );
				$skipped++;
				continue;
			}

			$address = self::get_address( $post_id );
			$hash    = self::address_hash( $address );
			$stored  = get_post_meta( $post_id, self::META_HASH, true );

			if ( is_string( $stored ) && $hash === $stored && '' !== $hash && self::has_valid_coordinates( $post_id ) ) {
				unset( $queue[ $post_id ] );
				$skipped++;
				continue;
			}

			$lookups++;
			$result = LOW_DL_Geocoder::geocode_address( $address, 2.0 );

			if ( is_array( $result ) && isset( $result['lat'], $result['lng'] ) && is_numeric( $result['lat'] ) && is_numeric( $result['lng'] ) ) {
				if ( ! self::can_geocode( $post_id ) ) {
					unset( $queue[ $post_id ] );
					$skipped++;
					continue;
				}

				update_post_meta( $post_id, LOW_DL_Field_Mapper::own_key( 'lat' ), self::format_coordinate( $result['lat'] ) );
				update_post_meta( $post_id, LOW_DL_Field_Mapper::own_key( 'lng' ), self::format_coordinate( $result['lng'] ) );
				update_post_meta( $post_id, self::META_HASH, $hash );
				update_post_meta( $post_id, self::META_STATUS, 'ok' );
				LOW_DL_REST::clear_cache();
				unset( $queue[ $post_id ] );
				$ok++;
				continue;
			}

			if ( null === $result ) {
				update_post_meta( $post_id, self::META_HASH, $hash );
				update_post_meta( $post_id, self::META_STATUS, 'not_found' );
				LOW_DL_REST::clear_cache();
				unset( $queue[ $post_id ] );
				$not_found++;
				continue;
			}

			if ( is_wp_error( $result ) && 'rate_limited' === $result->get_error_code() ) {
				$rate_limited = true;
				break;
			}

			$attempts = (int) $queue[ $post_id ] + 1;

			if ( $attempts >= self::MAX_ATTEMPTS ) {
				update_post_meta( $post_id, self::META_STATUS, 'error' );
				unset( $queue[ $post_id ] );
				$failed++;
				continue;
			}

			$queue[ $post_id ] = $attempts;
		}

		self::save_queue( $queue );
		self::save_stats(
			array(
				'started'      => $started_at,
				'finished'     => time(),
				'ok'           => $ok,
				'not_found'    => $not_found,
				'error'        => $failed,
				'skipped'      => $skipped,
				'lookups'      => $lookups,
				'rate_limited' => $rate_limited,
				'remaining'    => count( $queue ),
			)
		);

		if ( empty( $queue ) ) {
			return;
		}

		$delay = 5;

		if ( $rate_limited || get_transient( 'low_dl_geo_backoff' ) ) {
			$delay = 60;
		}

		self::schedule( $delay );
	}

	/**
	 * Quick Edit and bulk edit requests.
	 *
	 * @return bool
	 */
	private static function is_quick_or_bulk_edit() {
		if ( isset( $_REQUEST['bulk_edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}

		if ( ! isset( $_REQUEST['action'] ) || ! is_scalar( $_REQUEST['action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return false;
		}

		$action = sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) );

		return 'inline-save' === $action;
	}

	/**
	 * Settings screen or a dealer list table.
	 *
	 * @return bool
	 */
	private static function is_notice_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();

		if ( ! $screen ) {
			return false;
		}

		if ( 'settings_page_' . LOW_DL_Settings::MENU_SLUG === $screen->id ) {
			return true;
		}

		return 'edit' === $screen->base && in_array( $screen->post_type, LOW_DL_Settings::get_dealer_post_types(), true );
	}

	/**
	 * Success notice after the backfill redirect.
	 *
	 * @return void
	 */
	private function render_queued_notice() {
		if ( ! isset( $_GET['low_dl_queued'] ) || ! is_scalar( $_GET['low_dl_queued'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$count = absint( wp_unslash( (string) $_GET['low_dl_queued'] ) );
		$text  = sprintf(
			/* translators: %d: number of dealers queued for geocoding. */
			_n(
				'%d dealer queued for geocoding.',
				'%d dealers queued for geocoding.',
				$count,
				'low-dealer-locator'
			),
			$count
		);
		?>
		<div class="notice notice-success">
			<p><?php echo esc_html( $text ); ?></p>
		</div>
		<?php
	}

	/**
	 * Warning listing published dealers with no coordinates.
	 *
	 * @return void
	 */
	private function render_missing_notice() {
		$missing  = array();
		$show_button = false;
		$queue    = self::get_queue();

		foreach ( LOW_DL_REST::get_dealers() as $dealer ) {
			if ( ! is_array( $dealer ) || empty( $dealer['id'] ) ) {
				continue;
			}

			$lat = array_key_exists( 'lat', $dealer ) ? $dealer['lat'] : null;
			$lng = array_key_exists( 'lng', $dealer ) ? $dealer['lng'] : null;

			if ( null !== $lat && null !== $lng ) {
				continue;
			}

			$post_id = (int) $dealer['id'];
			$post    = get_post( $post_id );

			if ( ! ( $post instanceof WP_Post ) ) {
				continue;
			}

			$address = self::get_address( $post_id );

			if ( self::can_geocode( $post_id ) && '' !== self::address_hash( $address ) ) {
				$show_button = true;
			}

			$missing[] = array(
				'id'     => $post_id,
				'name'   => isset( $dealer['name'] ) && is_scalar( $dealer['name'] ) ? (string) $dealer['name'] : '',
				'reason' => self::missing_reason( $post, $queue ),
			);
		}

		$count = count( $missing );

		if ( 0 === $count ) {
			return;
		}

		$ids = array();

		foreach ( $missing as $item ) {
			$ids[] = (int) $item['id'];
		}

		$signature = self::missing_notice_signature( $ids );
		$dismissed = get_user_meta( get_current_user_id(), self::DISMISS_META, true );

		if ( is_string( $dismissed ) && hash_equals( $signature, $dismissed ) ) {
			return;
		}

		$summary = sprintf(
			/* translators: %d: number of dealers without coordinates. */
			_n(
				'%d dealer has no map coordinates and is left out of distance results.',
				'%d dealers have no map coordinates and are left out of distance results.',
				$count,
				'low-dealer-locator'
			),
			$count
		);
		$list_url = admin_url( 'options-general.php?page=' . LOW_DL_Settings::MENU_SLUG . '&tab=geocoding' );
		?>
		<div
			class="notice notice-warning is-dismissible"
			id="low-dl-missing-coords"
			data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'low_dl_dismiss_missing_notice' ) ); ?>"
			data-signature="<?php echo esc_attr( $signature ); ?>"
		>
			<p><?php echo esc_html( $summary ); ?></p>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: URL of the Geocoding settings tab. */
						__( 'The public dealers JSON leaves them out. The <a href="%s">Geocoding</a> tab has the full list.', 'low-dealer-locator' ),
						esc_url( $list_url )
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
				<?php foreach ( array_slice( $missing, 0, 20 ) as $item ) : ?>
					<li>
						<?php
						$link = get_edit_post_link( $item['id'] );

						if ( is_string( $link ) && '' !== $link ) {
							echo '<a href="' . esc_url( $link ) . '">' . esc_html( $item['name'] ) . '</a>';
						} else {
							echo esc_html( $item['name'] );
						}
						?>
						<?php echo esc_html( ' — ' . $item['reason'] ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( $count > 20 ) : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of additional dealers not listed. */
							__( 'and %d more', 'low-dealer-locator' ),
							$count - 20
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( $show_button ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="low_dl_geocode_missing" />
					<?php wp_nonce_field( 'low_dl_geocode_missing', 'low_dl_geo_nonce' ); ?>
					<?php submit_button( __( 'Geocode missing dealers', 'low-dealer-locator' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Fingerprint of the dealers currently missing coordinates.
	 *
	 * @param int[] $ids Dealer post IDs.
	 * @return string
	 */
	private static function missing_notice_signature( array $ids ) {
		$ids = array_map( 'intval', $ids );
		sort( $ids, SORT_NUMERIC );

		return md5( implode( ',', $ids ) );
	}

	/**
	 * Short reason a dealer has no coordinates.
	 *
	 * @param WP_Post $post  Dealer.
	 * @param array   $queue Current queue.
	 * @return string
	 */
	private static function missing_reason( $post, array $queue ) {
		$manual = get_post_meta( $post->ID, LOW_DL_Field_Mapper::GEO_MANUAL_KEY, true );

		if ( is_scalar( $manual ) && '1' === (string) $manual ) {
			return __( 'locked', 'low-dealer-locator' );
		}

		if ( ! LOW_DL_Field_Mapper::is_own( $post->post_type, 'lat' ) || ! LOW_DL_Field_Mapper::is_own( $post->post_type, 'lng' ) ) {
			return __( 'coordinates mapped to a field with no value', 'low-dealer-locator' );
		}

		if ( '' === self::address_hash( self::get_address( $post->ID ) ) ) {
			return __( 'no address', 'low-dealer-locator' );
		}

		if ( isset( $queue[ (int) $post->ID ] ) ) {
			return __( 'waiting in the queue', 'low-dealer-locator' );
		}

		$status = get_post_meta( $post->ID, self::META_STATUS, true );

		if ( 'not_found' === $status ) {
			return __( 'address not found', 'low-dealer-locator' );
		}

		if ( 'error' === $status ) {
			return __( 'lookup failed', 'low-dealer-locator' );
		}

		return __( 'not yet geocoded', 'low-dealer-locator' );
	}

	/**
	 * Whether mapped latitude and longitude are both numeric and in range.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_mapped_coordinates( $post_id ) {
		$lat = LOW_DL_Field_Mapper::get_value( (int) $post_id, 'lat' );
		$lng = LOW_DL_Field_Mapper::get_value( (int) $post_id, 'lng' );

		return self::is_valid_coordinate( $lat, 90 ) && self::is_valid_coordinate( $lng, 180 );
	}

	/**
	 * Running list of published dealers with no map coordinates.
	 *
	 * @return void
	 */
	public static function render_missing_locations_list() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$rows  = self::missing_location_rows();
		$count = count( $rows );

		if ( 0 === $count ) {
			$summary = __( 'No published dealers are missing map coordinates.', 'low-dealer-locator' );
		} else {
			$summary = sprintf(
				/* translators: %d: number of dealers without coordinates. */
				_n(
					'%d published dealer has no map coordinates and is left out of the public dealers JSON.',
					'%d published dealers have no map coordinates and are left out of the public dealers JSON.',
					$count,
					'low-dealer-locator'
				),
				$count
			);
		}
		?>
		<div class="low-dl-missing-locations">
			<h2><?php echo esc_html__( 'Dealers missing coordinates', 'low-dealer-locator' ); ?></h2>
			<p class="description"><?php echo esc_html( $summary ); ?></p>
			<?php if ( $count > 0 ) : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Dealer', 'low-dealer-locator' ); ?></th>
							<th><?php echo esc_html__( 'Address', 'low-dealer-locator' ); ?></th>
							<th><?php echo esc_html__( 'Reason', 'low-dealer-locator' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $item ) : ?>
							<tr>
								<td>
									<?php
									$link = get_edit_post_link( $item['id'] );

									if ( is_string( $link ) && '' !== $link ) {
										echo '<a href="' . esc_url( $link ) . '">' . esc_html( $item['name'] ) . '</a>';
									} else {
										echo esc_html( $item['name'] );
									}
									?>
								</td>
								<td><?php echo esc_html( $item['address'] ); ?></td>
								<td><?php echo esc_html( $item['reason'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Published dealers whose mapped latitude or longitude is missing.
	 *
	 * @return array<int, array{id: int, name: string, address: string, reason: string}>
	 */
	private static function missing_location_rows() {
		$post_types = LOW_DL_Settings::get_dealer_post_types();

		if ( empty( $post_types ) ) {
			return array();
		}

		$ids = get_posts(
			array(
				'post_type'              => $post_types,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => false,
				'orderby'                => 'title',
				'order'                  => 'ASC',
			)
		);

		if ( ! is_array( $ids ) ) {
			return array();
		}

		$queue = self::get_queue();
		$rows  = array();

		foreach ( $ids as $post_id ) {
			$post_id = (int) $post_id;
			$post    = get_post( $post_id );

			if ( ! ( $post instanceof WP_Post ) || self::has_mapped_coordinates( $post_id ) ) {
				continue;
			}

			$data = LOW_DL_Field_Mapper::get_dealer_data( $post_id );
			$name = '';

			if ( is_array( $data ) && isset( $data['name'] ) && is_scalar( $data['name'] ) ) {
				$name = (string) $data['name'];
			}

			if ( '' === $name ) {
				$name = '#' . $post_id;
			}

			$address = self::format_address_line( self::get_address( $post_id ) );

			if ( '' === $address ) {
				$address = __( 'No address', 'low-dealer-locator' );
			}

			$rows[] = array(
				'id'      => $post_id,
				'name'    => $name,
				'address' => $address,
				'reason'  => self::missing_reason( $post, $queue ),
			);
		}

		return $rows;
	}

	/**
	 * One line from street, city, state, and ZIP.
	 *
	 * @param array $address Address parts.
	 * @return string
	 */
	private static function format_address_line( $address ) {
		if ( ! is_array( $address ) ) {
			return '';
		}

		$street = '';
		$city   = '';
		$state  = '';
		$zip    = '';

		if ( isset( $address['street'] ) && is_scalar( $address['street'] ) ) {
			$street = trim( (string) $address['street'] );
		}

		if ( isset( $address['city'] ) && is_scalar( $address['city'] ) ) {
			$city = trim( (string) $address['city'] );
		}

		if ( isset( $address['state'] ) && is_scalar( $address['state'] ) ) {
			$state = trim( (string) $address['state'] );
		}

		if ( isset( $address['zip'] ) && is_scalar( $address['zip'] ) ) {
			$zip = trim( (string) $address['zip'] );
		}

		$region = trim( $state . ( '' !== $state && '' !== $zip ? ' ' : '' ) . $zip );
		$tail   = $city;

		if ( '' !== $city && '' !== $region ) {
			$tail = $city . ', ' . $region;
		} elseif ( '' === $city ) {
			$tail = $region;
		}

		if ( '' !== $street && '' !== $tail ) {
			return $street . ', ' . $tail;
		}

		if ( '' !== $street ) {
			return $street;
		}

		return $tail;
	}

	/**
	 * Copy saved Physical Location coordinates into empty plugin coordinates.
	 *
	 * @return void
	 */
	public function handle_physical_copy() {
		$nonce = '';

		if ( isset( $_POST['low_dl_physical_nonce'] ) && is_scalar( $_POST['low_dl_physical_nonce'] ) ) {
			$nonce = (string) wp_unslash( $_POST['low_dl_physical_nonce'] );
		}

		if ( ! wp_verify_nonce( $nonce, 'low_dl_copy_physical' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to copy coordinates.', 'low-dealer-locator' ), '', array( 'response' => 403 ) );
		}

		$copied   = self::copy_physical_coordinates();
		$redirect = wp_get_referer();

		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = admin_url( 'options-general.php?page=' . LOW_DL_Settings::MENU_SLUG . '&tab=geocoding' );
		}

		wp_safe_redirect( add_query_arg( 'low_dl_coords_copied', $copied, $redirect ) );
		exit;
	}

	/**
	 * Queue size, next run, and last run on the Geocoding tab.
	 *
	 * @return void
	 */
	public static function render_queue_status() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$waiting = count( self::get_queue() );
		$next    = wp_next_scheduled( self::CRON_HOOK );
		$stats   = self::get_stats();
		$now     = time();
		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$interval = LOW_DL_Settings::get( 'geocoder_interval' );
		$interval = is_numeric( $interval ) ? (float) $interval : 1.0;

		$waiting_text = sprintf(
			/* translators: %d: number of dealers waiting to be geocoded. */
			_n(
				'%d dealer waiting in the queue.',
				'%d dealers waiting in the queue.',
				$waiting,
				'low-dealer-locator'
			),
			$waiting
		);

		if ( ! $next ) {
			$next_text = __( 'No run is scheduled.', 'low-dealer-locator' );
		} elseif ( (int) $next <= $now ) {
			$next_text = sprintf(
				/* translators: %s: local date and time. */
				__( 'Due at %s, waiting for a page load to start WP-Cron.', 'low-dealer-locator' ),
				self::format_datetime( (int) $next )
			);
		} else {
			$next_text = sprintf(
				/* translators: 1: local date and time, 2: relative time. */
				__( 'Scheduled for %1$s (%2$s).', 'low-dealer-locator' ),
				self::format_datetime( (int) $next ),
				human_time_diff( $now, (int) $next )
			);
		}

		$last_text = __( 'No queue run has been recorded yet.', 'low-dealer-locator' );

		if ( isset( $stats['finished'] ) && is_numeric( $stats['finished'] ) && (int) $stats['finished'] > 0 ) {
			$ok        = isset( $stats['ok'] ) ? absint( $stats['ok'] ) : 0;
			$not_found = isset( $stats['not_found'] ) ? absint( $stats['not_found'] ) : 0;
			$failed    = isset( $stats['error'] ) ? absint( $stats['error'] ) : 0;
			$lookups   = isset( $stats['lookups'] ) ? absint( $stats['lookups'] ) : 0;
			$limited   = ! empty( $stats['rate_limited'] );

			$last_text = sprintf(
				/* translators: 1: local date and time, 2: lookups, 3: found, 4: not found, 5: failed. */
				__( 'Last run %1$s: %2$d lookups, %3$d found, %4$d not found, %5$d failed.', 'low-dealer-locator' ),
				self::format_datetime( (int) $stats['finished'] ),
				$lookups,
				$ok,
				$not_found,
				$failed
			);

			if ( $limited ) {
				$last_text .= ' ' . __( 'Nominatim asked the queue to slow down.', 'low-dealer-locator' );
			}
		}
		?>
		<div class="low-dl-geo-queue-status">
			<h2><?php echo esc_html__( 'Geocoding queue', 'low-dealer-locator' ); ?></h2>
			<p><?php echo esc_html( $waiting_text ); ?></p>
			<p><?php echo esc_html( $next_text ); ?></p>
			<p><?php echo esc_html( $last_text ); ?></p>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: seconds between geocoder requests. */
						__( 'Each run lasts up to 20 seconds. Public Nominatim waits at least %s second between requests. A new run is scheduled 5 seconds after a dealer is queued, or 60 seconds after a rate limit.', 'low-dealer-locator' ),
						(string) max( 1, (int) round( $interval ) )
					)
				);
				?>
			</p>
			<?php if ( $cron_off ) : ?>
				<p class="description"><?php echo esc_html__( 'WP-Cron is disabled on this site. The queue only runs if a server cron job requests wp-cron.php.', 'low-dealer-locator' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Local date and time for a unix timestamp.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	private static function format_datetime( $timestamp ) {
		$timestamp = (int) $timestamp;

		if ( $timestamp <= 0 ) {
			return '';
		}

		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		if ( ! is_string( $format ) || '' === trim( $format ) ) {
			$format = 'Y-m-d H:i';
		}

		$formatted = wp_date( $format, $timestamp );

		return is_string( $formatted ) ? $formatted : '';
	}

	/**
	 * Button for the Physical Location coordinate copy.
	 *
	 * @return void
	 */
	public static function render_physical_copy_form() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="low-dl-physical-copy">
			<h2><?php echo esc_html__( 'Physical Location coordinates', 'low-dealer-locator' ); ?></h2>
			<p class="description">
				<?php echo esc_html__( 'For a published dealer whose latitude and longitude are empty, copy coordinates Toolset stores for Physical Location. That includes a dragged pin, Toolset\'s maps cache, and the latitude and longitude the editor shows. A Physical Location with no coordinates is skipped. Coordinates that are already saved are not changed, and Nominatim is not called.', 'low-dealer-locator' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="low_dl_copy_physical" />
				<?php wp_nonce_field( 'low_dl_copy_physical', 'low_dl_physical_nonce' ); ?>
				<?php submit_button( __( 'Copy coordinates from Physical Location', 'low-dealer-locator' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Result of the Physical Location copy.
	 *
	 * @return void
	 */
	private function render_physical_copy_notice() {
		if ( ! isset( $_GET['low_dl_coords_copied'] ) || ! is_scalar( $_GET['low_dl_coords_copied'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$count = absint( wp_unslash( (string) $_GET['low_dl_coords_copied'] ) );
		$text  = sprintf(
			/* translators: %d: number of dealers whose empty coordinates were filled. */
			_n(
				'Copied coordinates for %d dealer. Existing coordinates were left unchanged.',
				'Copied coordinates for %d dealers. Existing coordinates were left unchanged.',
				$count,
				'low-dealer-locator'
			),
			$count
		);
		?>
		<div class="notice notice-success">
			<p><?php echo esc_html( $text ); ?></p>
		</div>
		<?php
	}

	/**
	 * Fill empty plugin coordinates from Physical Location, when coordinates are stored.
	 *
	 * @return int Number of dealers updated.
	 */
	private static function copy_physical_coordinates() {
		$post_types = LOW_DL_Settings::get_dealer_post_types();

		if ( empty( $post_types ) ) {
			return 0;
		}

		$ids = get_posts(
			array(
				'post_type'              => $post_types,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
			)
		);

		if ( ! is_array( $ids ) ) {
			return 0;
		}

		$queue   = self::get_queue();
		$changed = false;
		$copied  = 0;
		$own     = array();

		foreach ( $ids as $post_id ) {
			$post_id = (int) $post_id;
			$post    = get_post( $post_id );

			if ( ! ( $post instanceof WP_Post ) ) {
				continue;
			}

			if ( ! isset( $own[ $post->post_type ] ) ) {
				$own[ $post->post_type ] = LOW_DL_Field_Mapper::is_own( $post->post_type, 'lat' ) && LOW_DL_Field_Mapper::is_own( $post->post_type, 'lng' );
			}

			if ( ! $own[ $post->post_type ] || ! self::coordinates_are_empty( $post_id ) ) {
				continue;
			}

			$pair = self::physical_coordinates( $post_id );

			if ( null === $pair ) {
				continue;
			}

			update_post_meta( $post_id, LOW_DL_Field_Mapper::own_key( 'lat' ), self::format_coordinate( $pair['lat'] ) );
			update_post_meta( $post_id, LOW_DL_Field_Mapper::own_key( 'lng' ), self::format_coordinate( $pair['lng'] ) );

			$hash = self::address_hash( self::get_address( $post_id ) );

			if ( '' !== $hash ) {
				update_post_meta( $post_id, self::META_HASH, $hash );
			}

			update_post_meta( $post_id, self::META_STATUS, 'ok' );

			if ( isset( $queue[ $post_id ] ) ) {
				unset( $queue[ $post_id ] );
				$changed = true;
			}

			$copied++;
		}

		if ( $changed ) {
			self::save_queue( $queue );
		}

		if ( $copied > 0 ) {
			LOW_DL_REST::clear_cache();
		}

		return $copied;
	}

	/**
	 * True when neither plugin coordinate is a stored number.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function coordinates_are_empty( $post_id ) {
		$lat = get_post_meta( $post_id, LOW_DL_Field_Mapper::own_key( 'lat' ), true );
		$lng = get_post_meta( $post_id, LOW_DL_Field_Mapper::own_key( 'lng' ), true );

		return ! self::is_valid_coordinate( $lat, 90 ) && ! self::is_valid_coordinate( $lng, 180 );
	}

	/**
	 * Coordinates stored for Physical Location, or null when none are stored.
	 *
	 * @param int $post_id Post ID.
	 * @return array{lat: float, lng: float}|null
	 */
	private static function physical_coordinates( $post_id ) {
		$raw  = get_post_meta( $post_id, self::PHYSICAL_META, true );
		$pair = self::coordinates_in_value( $raw );

		if ( null !== $pair ) {
			return $pair;
		}

		$pair = self::types_coordinates( $post_id );

		if ( null !== $pair ) {
			return $pair;
		}

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$raw = trim( $raw );

		if ( '' === $raw ) {
			return null;
		}

		return self::coordinates_in_toolset_cache( $raw );
	}

	/**
	 * Coordinates Toolset reports for Physical Location on this post.
	 *
	 * Uses the Types API so the values match the editor's latitude and longitude.
	 *
	 * @param int $post_id Post ID.
	 * @return array{lat: float, lng: float}|null
	 */
	private static function types_coordinates( $post_id ) {
		if ( ! function_exists( 'types_render_field' ) ) {
			return null;
		}

		$post_id = (int) $post_id;

		if ( $post_id <= 0 ) {
			return null;
		}

		$value = types_render_field(
			self::PHYSICAL_FIELD_SLUG,
			array(
				'item'   => $post_id,
				'format' => 'FIELD_LATITUDE,FIELD_LONGITUDE',
			)
		);

		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( '' === $value ) {
			return null;
		}

		$parts = preg_split( '/\s*,\s*/', $value );

		if ( ! is_array( $parts ) || count( $parts ) < 2 ) {
			return null;
		}

		return self::validated_pair( $parts[0], $parts[1] );
	}

	/**
	 * Latitude and longitude found inside a field value.
	 *
	 * @param mixed $raw Field value.
	 * @return array{lat: float, lng: float}|null
	 */
	private static function coordinates_in_value( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = trim( $raw );

			if ( '' === $raw ) {
				return null;
			}

			if ( function_exists( 'is_serialized' ) && is_serialized( $raw ) ) {
				$raw = maybe_unserialize( $raw );
			} elseif ( isset( $raw[0] ) && '{' === $raw[0] && false !== strpos( $raw, '"' ) ) {
				$decoded = json_decode( $raw, true );

				if ( is_array( $decoded ) ) {
					$raw = $decoded;
				}
			}
		}

		if ( is_array( $raw ) ) {
			return self::coordinates_in_array( $raw );
		}

		if ( ! is_string( $raw ) ) {
			return null;
		}

		if ( 1 !== preg_match( '/^\{\s*([+-]?\d+(?:\.\d+)?)\s*,\s*([+-]?\d+(?:\.\d+)?)\s*\}$/', $raw, $matches )
			&& 1 !== preg_match( '/^([+-]?\d+(?:\.\d+)?)\s*,\s*([+-]?\d+(?:\.\d+)?)$/', $raw, $matches ) ) {
			return null;
		}

		return self::validated_pair( $matches[1], $matches[2] );
	}

	/**
	 * Latitude and longitude from the keys an address field may use.
	 *
	 * @param array $raw Field value.
	 * @return array{lat: float, lng: float}|null
	 */
	private static function coordinates_in_array( array $raw ) {
		$lat = null;
		$lng = null;

		foreach ( array( 'lat', 'latitude' ) as $key ) {
			if ( isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ) {
				$lat = $raw[ $key ];
				break;
			}
		}

		foreach ( array( 'lng', 'lon', 'long', 'longitude' ) as $key ) {
			if ( isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ) {
				$lng = $raw[ $key ];
				break;
			}
		}

		if ( null === $lat || null === $lng ) {
			return null;
		}

		return self::validated_pair( $lat, $lng );
	}

	/**
	 * Coordinates Toolset stored for this exact address, when that cache table exists.
	 *
	 * @param string $address Address stored in Physical Location.
	 * @return array{lat: float, lng: float}|null
	 */
	private static function coordinates_in_toolset_cache( $address ) {
		global $wpdb;

		if ( '' === $address || strlen( $address ) > 255 || ! self::toolset_cache_ready() ) {
			return null;
		}

		$table = $wpdb->prefix . 'toolset_maps_address_cache';
		$wpdb->last_error = '';
		$row              = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT ST_Y(`point`) AS lat, ST_X(`point`) AS lng FROM `' . $table . '` WHERE address_passed = %s LIMIT 1',
				$address
			),
			ARRAY_A
		);

		if ( ! empty( $wpdb->last_error ) ) {
			self::toolset_cache_ready( false );

			return null;
		}

		$pair = self::pair_from_cache_row( $row );

		if ( null !== $pair || ! self::toolset_cache_has_address_column() ) {
			return $pair;
		}

		$wpdb->last_error = '';
		$row              = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT ST_Y(`point`) AS lat, ST_X(`point`) AS lng FROM `' . $table . '` WHERE address = %s LIMIT 1',
				$address
			),
			ARRAY_A
		);

		if ( ! empty( $wpdb->last_error ) ) {
			self::toolset_cache_ready( false );

			return null;
		}

		return self::pair_from_cache_row( $row );
	}

	/**
	 * Whether the Toolset address cache has the expected columns.
	 *
	 * @param bool|null $force False disables the cache for the rest of this request.
	 * @return bool
	 */
	private static function toolset_cache_ready( $force = null ) {
		static $ready = null;

		if ( false === $force ) {
			$ready = false;

			return false;
		}

		if ( null !== $ready ) {
			return $ready;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'toolset_maps_address_cache';
		$ready = false;

		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			return false;
		}

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		if ( $found !== $table ) {
			return false;
		}

		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `' . $table . '`', 0 );

		if ( ! is_array( $columns ) || ! in_array( 'address_passed', $columns, true ) || ! in_array( 'point', $columns, true ) ) {
			return false;
		}

		$ready = true;

		return true;
	}

	/**
	 * Whether the cache table also has the formatted address column.
	 *
	 * @return bool
	 */
	private static function toolset_cache_has_address_column() {
		static $has = null;

		if ( null !== $has ) {
			return $has;
		}

		global $wpdb;

		$table   = $wpdb->prefix . 'toolset_maps_address_cache';
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM `' . $table . '`', 0 );
		$has     = is_array( $columns ) && in_array( 'address', $columns, true );

		return $has;
	}

	/**
	 * A cache row using Toolset's axis order: X is longitude and Y is latitude.
	 *
	 * @param mixed $row Database row.
	 * @return array{lat: float, lng: float}|null
	 */
	private static function pair_from_cache_row( $row ) {
		if ( ! is_array( $row ) || ! isset( $row['lat'], $row['lng'] ) ) {
			return null;
		}

		return self::validated_pair( $row['lat'], $row['lng'] );
	}

	/**
	 * A latitude and longitude inside the valid ranges.
	 *
	 * @param mixed $lat Latitude.
	 * @param mixed $lng Longitude.
	 * @return array{lat: float, lng: float}|null
	 */
	private static function validated_pair( $lat, $lng ) {
		if ( ! self::is_valid_coordinate( $lat, 90 ) || ! self::is_valid_coordinate( $lng, 180 ) ) {
			return null;
		}

		return array(
			'lat' => (float) $lat,
			'lng' => (float) $lng,
		);
	}
}
