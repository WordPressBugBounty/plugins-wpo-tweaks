<?php
/**
 * The Data tab: its settings, its scheduled cleanup and its wiring.
 *
 * The tab itself (Core_Diet_Db_Admin) only exists in the admin. What has to
 * run everywhere lives here: the monthly interval WP-Cron needs to move the
 * event, the scheduled cleanup, the purge of what is kept aside, and the
 * autoload hooks that give a plugin its settings back when it is activated
 * from WP-CLI.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Db {

	/** Settings of the tab. Autoloaded: small, read on every admin page. */
	const OPTION = 'core_diet_db_settings';

	/** Last scheduled run. Not autoloaded. */
	const LAST_RUN_OPTION = 'core_diet_db_last_run';

	/** Scheduled cleanup. */
	const CRON_HOOK = 'core_diet_db_cleanup';

	/** Continuation of a scheduled cleanup that ran out of time. */
	const MORE_HOOK = 'core_diet_db_cleanup_more';

	/** Daily purge of what is kept aside (Core_Diet_Db_Recoverable). */
	const PURGE_HOOK = 'core_diet_db_purge';

	/** Passes a scheduled cleanup may take before it gives up until next time. */
	const MAX_PASSES = 30;

	/** Cleanups that can be scheduled, in the order they run. */
	const TASKS = array( 'revisions', 'spam', 'meta', 'relationships' );

	/**
	 * Wire the module.
	 *
	 * On a visitor's request only the light part is registered: the monthly
	 * interval (WP-Cron needs it to move the event), the cron callbacks and the
	 * hooks that give settings back when a plugin or theme comes back. The
	 * classes behind them are loaded when one of those fires, so a page view
	 * never parses the inventory or the cleanups.
	 */
	public static function init() {
		Core_Diet_Schedule::init();

		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::MORE_HOOK, array( __CLASS__, 'run_continuation' ) );
		add_action( self::PURGE_HOOK, array( __CLASS__, 'purge' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'settings_changed' ), 10, 2 );

		if ( is_admin() ) {
			self::load();
			Core_Diet_Db_Autoload::init();
			Core_Diet_Db_Backup::init();
			add_action( 'admin_init', array( __CLASS__, 'sync_schedule' ) );
		} else {
			// Activations from WP-CLI and theme switches from the customizer.
			add_action( 'activated_plugin', array( __CLASS__, 'activated_plugin' ), 10, 2 );
			add_action( 'after_switch_theme', array( __CLASS__, 'sweep' ) );
		}
	}

	/**
	 * Load the classes of the module.
	 */
	public static function load() {
		require_once __DIR__ . '/class-core-diet-db-inventory.php';
		require_once __DIR__ . '/class-core-diet-db-autoload.php';
		require_once __DIR__ . '/class-core-diet-db-cleanup.php';
		require_once __DIR__ . '/class-core-diet-db-recoverable.php';
		require_once __DIR__ . '/class-core-diet-db-backup.php';
	}

	/**
	 * A plugin was activated outside the admin.
	 *
	 * @param string $plugin       Plugin basename.
	 * @param bool   $network_wide Network activation.
	 */
	public static function activated_plugin( $plugin, $network_wide = false ) {
		self::load();
		Core_Diet_Db_Autoload::on_activated_plugin( $plugin, $network_wide );
	}

	/**
	 * Give back settings of whatever came back into use.
	 */
	public static function sweep() {
		self::load();
		Core_Diet_Db_Autoload::sweep();
	}

	/**
	 * Daily purge of what is kept aside.
	 */
	public static function purge() {
		self::load();
		Core_Diet_Db_Recoverable::purge();
	}

	/**
	 * Settings as they ship: off, monthly, at 3:00 of the site, and only the
	 * two cleanups that cannot surprise anybody.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'enabled'        => false,
			'frequency'      => Core_Diet_Schedule::MONTHLY,
			'hour'           => 3,
			'revisions'      => true,
			'revisions_keep' => 3,
			'spam'           => true,
			'meta'           => false,
			'relationships'  => false,
		);
	}

	/**
	 * Current settings over the defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Sanitize the settings.
	 *
	 * The form sends a marker field; with it, an unchecked box means false.
	 * Without it (a write from code, such as "Restore defaults"), what is not
	 * sent keeps its current value, so a partial array never switches things
	 * off by accident.
	 *
	 * @param mixed $input Submitted value.
	 * @return array
	 */
	public static function sanitize( $input ) {
		self::load();

		// A scheduled cleanup deletes without a copy, and on a network deleting
		// is for the network administrator only: whatever a subsite
		// administrator sends keeps what was saved.
		if ( ! self::can_schedule() ) {
			return self::get_settings();
		}

		$input   = is_array( $input ) ? $input : array();
		$form    = ! empty( $input['_form'] );
		$current = $form ? self::defaults() : self::get_settings();
		$out     = array();

		foreach ( array( 'enabled', 'revisions', 'spam', 'meta', 'relationships' ) as $key ) {
			if ( $form ) {
				$out[ $key ] = ! empty( $input[ $key ] );
			} else {
				$out[ $key ] = array_key_exists( $key, $input ) ? (bool) $input[ $key ] : (bool) $current[ $key ];
			}
		}

		$frequency        = array_key_exists( 'frequency', $input ) ? $input['frequency'] : $current['frequency'];
		$out['frequency'] = array_key_exists( (string) $frequency, Core_Diet_Schedule::get_long_frequencies() ) ? (string) $frequency : Core_Diet_Schedule::MONTHLY;

		$hour        = array_key_exists( 'hour', $input ) ? $input['hour'] : $current['hour'];
		$out['hour'] = Core_Diet_Schedule::sanitize_hour( $hour );

		$keep                  = array_key_exists( 'revisions_keep', $input ) ? $input['revisions_keep'] : $current['revisions_keep'];
		$out['revisions_keep'] = Core_Diet_Db_Cleanup::sanitize_keep( $keep );

		return $out;
	}

	/**
	 * Whether the current user may change the schedule. It deletes without a
	 * copy, so on a network only the network administrator may.
	 *
	 * @return bool
	 */
	public static function can_schedule() {
		return is_multisite() ? current_user_can( 'manage_network_options' ) : current_user_can( 'manage_options' );
	}

	/**
	 * Whether anything is set to run.
	 *
	 * @param array $settings Settings.
	 * @return bool
	 */
	private static function has_work( $settings ) {
		if ( empty( $settings['enabled'] ) ) {
			return false;
		}
		foreach ( self::TASKS as $task ) {
			if ( ! empty( $settings[ $task ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Keep the event in step with the settings.
	 */
	public static function sync_schedule() {
		$settings = self::get_settings();
		if ( self::has_work( $settings ) ) {
			Core_Diet_Schedule::ensure( self::CRON_HOOK, $settings['frequency'], $settings['hour'] );
		} elseif ( wp_next_scheduled( self::CRON_HOOK ) || wp_next_scheduled( self::MORE_HOOK ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_clear_scheduled_hook( self::MORE_HOOK );
		}
	}

	/**
	 * The settings were saved: move the event if its timing changed.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 */
	public static function settings_changed( $old_value, $value ) {
		$old = array_merge( self::defaults(), is_array( $old_value ) ? $old_value : array() );
		$new = array_merge( self::defaults(), is_array( $value ) ? $value : array() );

		if ( ! self::has_work( $new ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_clear_scheduled_hook( self::MORE_HOOK );
			return;
		}
		if ( ! self::has_work( $old ) || $old['frequency'] !== $new['frequency'] || (int) $old['hour'] !== (int) $new['hour'] ) {
			Core_Diet_Schedule::reschedule( self::CRON_HOOK, $new['frequency'], $new['hour'] );
		}
	}

	/**
	 * Scheduled cleanup.
	 */
	public static function run_scheduled() {
		self::run( false );
	}

	/**
	 * Continuation of a scheduled cleanup.
	 */
	public static function run_continuation() {
		self::run( true );
	}

	/**
	 * Run the chosen cleanups for a while, and leave the rest for a single
	 * event a minute later.
	 *
	 * Never anything that needs a person to look at it (roles, settings of
	 * plugins), never a backup (there is nobody to hand it to), and never user
	 * metadata on a network: that table belongs to every site.
	 *
	 * @param bool $continuation Whether this picks up an earlier run.
	 */
	private static function run( $continuation ) {
		self::load();
		$settings = self::get_settings();
		if ( ! self::has_work( $settings ) ) {
			return;
		}

		$fresh = array(
			'started'  => time(),
			'finished' => 0,
			'counts'   => array(),
			'passes'   => 0,
		);
		$run   = $continuation ? get_option( self::LAST_RUN_OPTION ) : $fresh;
		if ( ! is_array( $run ) || ! empty( $run['finished'] ) ) {
			$run = $fresh;
		}
		++$run['passes'];

		Core_Diet_Db_Cleanup::start_clock( 20 );
		$more = false;

		foreach ( self::TASKS as $task ) {
			if ( empty( $settings[ $task ] ) ) {
				continue;
			}
			switch ( $task ) {
				case 'revisions':
					$result = Core_Diet_Db_Cleanup::delete_revisions( $settings['revisions_keep'] );
					break;
				case 'spam':
					$result = Core_Diet_Db_Cleanup::delete_spam( Core_Diet_Db_Cleanup::SPAM_GRACE_DAYS );
					break;
				case 'meta':
					$result = Core_Diet_Db_Cleanup::delete_meta( true );
					break;
				default:
					$result = Core_Diet_Db_Cleanup::delete_relationships();
			}
			$run['counts'][ $task ] = ( isset( $run['counts'][ $task ] ) ? (int) $run['counts'][ $task ] : 0 ) + (int) $result['deleted'];
			if ( ! empty( $result['more'] ) ) {
				$more = true;
				break;
			}
		}

		if ( $more && $run['passes'] < self::MAX_PASSES ) {
			if ( ! wp_next_scheduled( self::MORE_HOOK ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::MORE_HOOK );
			}
		} else {
			$run['finished'] = time();
			$run['partial']  = $more;
		}

		update_option( self::LAST_RUN_OPTION, $run, false );
	}

	/**
	 * Create what has to exist from the start, on install and update.
	 *
	 * The settings and the owners index are read on every admin page, so they
	 * are created present and autoloaded. INSERT IGNORE, not add_option(): if
	 * the request already knows the option is missing, add_option() skips its
	 * own check and overwrites what another request created in between
	 * (wp-includes/option.php, ON DUPLICATE KEY UPDATE).
	 */
	public static function install() {
		global $wpdb;

		$rows = array(
			self::OPTION                         => maybe_serialize( self::defaults() ),
			Core_Diet_Db_Autoload::OWNERS_OPTION => maybe_serialize( array() ),
		);
		foreach ( $rows as $name => $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Create if missing without overwriting; the caches are cleared below.
			$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'on')", $name, $value ) );
			wp_cache_delete( $name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Unschedule everything, for deactivation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::MORE_HOOK );
		wp_clear_scheduled_hook( self::PURGE_HOOK );
	}
}
