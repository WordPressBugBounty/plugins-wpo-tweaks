<?php
/**
 * What WordPress loads on every visit, and taking settings out of it.
 *
 * Nothing here deletes anything: an option that stops autoloading keeps its
 * value and is read with one query of its own the first time a request asks
 * for it. Every change is written down, so it can be given back from the same
 * card with no time limit, and a plugin that is activated again gets its
 * settings back on its own (activated_plugin, plus a sweep on admin_init for
 * activations that skip that hook, such as a network activation reaching other
 * sites).
 *
 * The figure is computed the way Site Health computes it
 * (WP_Site_Health::get_autoloaded_options_size(), class-wp-site-health.php:2655
 * in 7.2), so the number on the card and the one in its warning agree.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Db_Autoload {

	/** Option with what DietPress stopped autoloading. Not autoloaded. */
	const LIST_OPTION = 'core_diet_db_autoload_off';

	/**
	 * Owners with something in the list waiting for them to come back into use
	 * (not what was chosen one by one). Autoloaded, and always present (an
	 * empty array when there is nothing), because the sweep reads it on every
	 * admin page and a missing option costs a query each time.
	 */
	const OWNERS_OPTION = 'core_diet_db_autoload_owners';

	/** Transient with the notice for the Plugins screen. */
	const NOTICE_TRANSIENT = 'core_diet_db_autoload_notice';

	/** Smallest setting of an active plugin worth offering, in bytes. */
	const MIN_ACTIVE_BYTES = 10240;

	/**
	 * Register the hooks. Outside the admin guard on purpose: a plugin can be
	 * activated from WP-CLI, and its settings should come back all the same.
	 */
	public static function init() {
		add_action( 'activated_plugin', array( __CLASS__, 'on_activated_plugin' ), 10, 2 );
		add_action( 'after_switch_theme', array( __CLASS__, 'sweep' ) );
		add_action( 'admin_init', array( __CLASS__, 'sweep' ) );
		add_action( 'admin_notices', array( __CLASS__, 'plugins_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'plugins_notice' ) );
	}

	/**
	 * Autoload values WordPress treats as "load on every visit".
	 *
	 * wp_autoload_values_to_autoload() is 6.6; before it, only "yes" loaded.
	 *
	 * @return string[]
	 */
	public static function autoload_values() {
		if ( function_exists( 'wp_autoload_values_to_autoload' ) ) {
			return wp_autoload_values_to_autoload();
		}
		return array( 'yes' );
	}

	/**
	 * Size limit at which Site Health warns, and whether it warns at all.
	 *
	 * The warning exists from 6.6 (class-wp-site-health.php:2677). The limit
	 * is read from its own filter so a site that moved it sees the same line.
	 *
	 * @return array { @type int $limit Bytes. @type bool $warns Whether Site Health has the test. }
	 */
	public static function health_limit() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Reads core's own filter, so the limit is the one Site Health applies.
		$limit = (int) apply_filters( 'site_status_autoloaded_options_size_limit', 800000 );

		return array(
			'limit' => $limit > 0 ? $limit : 800000,
			'warns' => function_exists( 'wp_autoload_values_to_autoload' ),
		);
	}

	/**
	 * Size of an option value as Site Health counts it.
	 *
	 * @param mixed $value Value from wp_load_alloptions().
	 * @return int
	 */
	private static function size_of( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			$value = maybe_serialize( $value );
		}
		return strlen( (string) $value );
	}

	/**
	 * Everything the autoload card shows.
	 *
	 * @return array
	 */
	public static function report() {
		$all    = wp_load_alloptions();
		$groups = array();
		foreach ( array( 'core', 'off', 'active', 'shared', 'unknown' ) as $group ) {
			$groups[ $group ] = array(
				'count' => 0,
				'bytes' => 0,
			);
		}

		$owners  = array();
		$heavy   = array();
		$sizes   = array();
		$total   = 0;
		$safe    = array();
		$largest = null;

		foreach ( $all as $name => $value ) {
			$name  = (string) $name;
			$bytes = self::size_of( $value );
			$owner = Core_Diet_Db_Inventory::owner_of( $name, 'options' );
			$total += $bytes;

			switch ( $owner['kind'] ) {
				case Core_Diet_Db_Inventory::CORE:
					$group = 'core';
					break;
				case Core_Diet_Db_Inventory::INACTIVE:
				case Core_Diet_Db_Inventory::ABSENT:
					$group = 'off';
					break;
				case Core_Diet_Db_Inventory::ACTIVE:
					$group = 'active';
					break;
				case Core_Diet_Db_Inventory::SHARED:
					$group = 'shared';
					break;
				default:
					$group = 'unknown';
			}

			++$groups[ $group ]['count'];
			$groups[ $group ]['bytes'] += $bytes;

			if ( 'off' === $group ) {
				$safe[] = $name;
				$key    = $owner['owner'];
				if ( ! isset( $owners[ $key ] ) ) {
					$owners[ $key ] = array(
						'name'  => $owner['name'],
						'kind'  => $owner['kind'],
						'theme' => $owner['theme'],
						'count' => 0,
						'bytes' => 0,
					);
				}
				++$owners[ $key ]['count'];
				$owners[ $key ]['bytes'] += $bytes;
			}

			if ( 'active' === $group && ( null === $largest || $bytes > $largest['bytes'] ) ) {
				$largest = array(
					'option' => $name,
					'owner'  => $owner,
					'bytes'  => $bytes,
				);
			}

			if ( 'active' === $group && $bytes >= self::MIN_ACTIVE_BYTES ) {
				$heavy[] = array(
					'option' => $name,
					'owner'  => $owner,
					'bytes'  => $bytes,
				);
			}

			$sizes[] = array(
				'option' => $name,
				'owner'  => $owner,
				'bytes'  => $bytes,
			);
		}

		uasort(
			$owners,
			static function ( $a, $b ) {
				return $b['bytes'] - $a['bytes'];
			}
		);
		usort(
			$heavy,
			static function ( $a, $b ) {
				return $b['bytes'] - $a['bytes'];
			}
		);
		usort(
			$sizes,
			static function ( $a, $b ) {
				return $b['bytes'] - $a['bytes'];
			}
		);

		return array(
			'total'  => $total,
			'count'  => count( $all ),
			'groups' => $groups,
			'owners' => $owners,
			'safe'   => $safe,
			'heavy'  => $heavy,
			// The largest setting of an active plugin or theme, whatever its size.
			'large'  => $largest,
			'top'    => array_slice( $sizes, 0, 10 ),
			'health' => self::health_limit(),
		);
	}

	/**
	 * What DietPress has stopped autoloading.
	 *
	 * @return array Option name => array( owner, label, since, bytes ).
	 */
	public static function get_list() {
		$list = get_option( self::LIST_OPTION, array() );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Store the list and the owners index that goes with it.
	 *
	 * @param array $list The list.
	 */
	private static function save_list( $list ) {
		if ( $list ) {
			update_option( self::LIST_OPTION, $list, false );
		} else {
			delete_option( self::LIST_OPTION );
		}

		// Only settings turned off because their owner was not in use wait for
		// it to come back. Those chosen one by one stay off until undone by hand.
		$owners = array();
		foreach ( $list as $entry ) {
			if ( ! empty( $entry['owner'] ) && empty( $entry['chosen'] ) ) {
				$owners[ (string) $entry['owner'] ] = true;
			}
		}

		// Kept present and autoloaded even when empty: see OWNERS_OPTION.
		update_option( self::OWNERS_OPTION, array_keys( $owners ), true );
	}

	/**
	 * Stop autoloading every setting of plugins and themes not in use.
	 *
	 * The names are worked out here from the same report the card shows,
	 * never taken from the request.
	 *
	 * @return array { @type int $count Options changed. @type int $bytes Their size. }
	 */
	public static function turn_off_unused() {
		$report = self::report();
		return self::turn_off( $report['safe'], array( Core_Diet_Db_Inventory::INACTIVE, Core_Diet_Db_Inventory::ABSENT ) );
	}

	/**
	 * Stop autoloading every setting of the chosen plugins and themes not in use.
	 *
	 * Only owners the card lists count; the names are worked out here, never
	 * taken from the request.
	 *
	 * @param string[] $owners Owner slugs.
	 * @return array See turn_off().
	 */
	public static function turn_off_owners( $owners ) {
		$report = self::report();
		$owners = array_intersect( array_map( 'strval', (array) $owners ), array_map( 'strval', array_keys( $report['owners'] ) ) );
		if ( ! $owners ) {
			return array(
				'count' => 0,
				'bytes' => 0,
			);
		}

		$names = array();
		foreach ( $report['safe'] as $name ) {
			$owner = Core_Diet_Db_Inventory::owner_of( $name, 'options' );
			if ( in_array( (string) $owner['owner'], $owners, true ) ) {
				$names[] = $name;
			}
		}

		return self::turn_off( $names, array( Core_Diet_Db_Inventory::INACTIVE, Core_Diet_Db_Inventory::ABSENT ) );
	}

	/**
	 * Stop autoloading chosen settings of active plugins and themes.
	 *
	 * @param string[] $names Requested option names.
	 * @return array See turn_off().
	 */
	public static function turn_off_chosen( $names ) {
		return self::turn_off( $names, array( Core_Diet_Db_Inventory::ACTIVE ), self::MIN_ACTIVE_BYTES );
	}

	/**
	 * Stop autoloading options that pass the checks.
	 *
	 * Each name has to be autoloaded right now, belong to one of the allowed
	 * kinds of owner and, for active plugins, be big enough to be worth it.
	 * Anything else is skipped in silence: it is either already done or was
	 * never on offer.
	 *
	 * @param string[] $names     Option names.
	 * @param string[] $kinds     Owner kinds allowed.
	 * @param int      $min_bytes Smallest size accepted.
	 * @return array { @type int $count Options changed. @type int $bytes Their size. }
	 */
	private static function turn_off( $names, $kinds, $min_bytes = 0 ) {
		$all     = wp_load_alloptions();
		$list    = self::get_list();
		$changes = array();
		$bytes   = 0;

		foreach ( array_unique( (array) $names ) as $name ) {
			if ( ! is_string( $name ) || ! array_key_exists( $name, $all ) ) {
				continue;
			}
			$owner = Core_Diet_Db_Inventory::owner_of( $name, 'options' );
			if ( ! in_array( $owner['kind'], $kinds, true ) || '' === $owner['owner'] ) {
				continue;
			}
			$size = self::size_of( $all[ $name ] );
			if ( $size < $min_bytes ) {
				continue;
			}

			$changes[ $name ] = false;
			$bytes           += $size;
			$list[ $name ]    = array(
				'owner'  => $owner['owner'],
				'label'  => $owner['name'],
				'since'  => time(),
				'bytes'  => $size,
				// Chosen while its plugin or theme was in use: coming back into
				// use is no reason to load it again.
				'chosen' => in_array( Core_Diet_Db_Inventory::ACTIVE, $kinds, true ),
			);
		}

		if ( ! $changes ) {
			return array(
				'count' => 0,
				'bytes' => 0,
			);
		}

		wp_set_option_autoload_values( $changes );
		self::save_list( $list );

		return array(
			'count' => count( $changes ),
			'bytes' => $bytes,
		);
	}

	/**
	 * Autoload again what is in the list.
	 *
	 * @param string $owner       Owner to give back, or '' for everything.
	 * @param string $name        A single option, or ''.
	 * @param bool   $only_unused Leave alone what was chosen one by one while
	 *                            its owner was in use (for the automatic give-back).
	 * @return int How many entries were given back.
	 */
	public static function restore( $owner = '', $name = '', $only_unused = false ) {
		$list  = self::get_list();
		$names = array();

		foreach ( $list as $option => $entry ) {
			$option = (string) $option;
			if ( '' !== $name && $option !== $name ) {
				continue;
			}
			if ( '' !== $owner && ( ! isset( $entry['owner'] ) || (string) $entry['owner'] !== $owner ) ) {
				continue;
			}
			if ( $only_unused && ! empty( $entry['chosen'] ) ) {
				continue;
			}
			$names[ $option ] = true;
			unset( $list[ $option ] );
		}

		if ( ! $names ) {
			return 0;
		}

		wp_set_option_autoload_values( $names );
		self::save_list( $list );

		return count( $names );
	}

	/**
	 * Take deleted settings off the list, so it does not offer to load again
	 * something that no longer exists.
	 *
	 * @param string[] $names Option names.
	 */
	public static function forget( $names ) {
		$list = self::get_list();
		$gone = 0;
		foreach ( (array) $names as $name ) {
			if ( isset( $list[ (string) $name ] ) ) {
				unset( $list[ (string) $name ] );
				++$gone;
			}
		}
		if ( $gone ) {
			self::save_list( $list );
		}
	}

	/**
	 * Slugs of the plugins active right now, without reading plugin headers.
	 *
	 * @return string[]
	 */
	private static function active_slugs() {
		$files = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$files = array_merge( $files, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_map( array( 'Core_Diet_Db_Inventory', 'slug_of' ), $files );
	}

	/**
	 * Whether an owner is in use, cheaply.
	 *
	 * @param string $owner Owner slug.
	 * @param array  $slugs Active plugin slugs.
	 * @return bool
	 */
	private static function in_use( $owner, $slugs ) {
		if ( 0 === strpos( $owner, 'theme:' ) ) {
			return in_array( substr( $owner, 6 ), array( get_stylesheet(), get_template() ), true );
		}
		return in_array( $owner, $slugs, true );
	}

	/**
	 * A plugin was just activated: give its settings back.
	 *
	 * @param string $plugin       Plugin basename.
	 * @param bool   $network_wide Network activation.
	 */
	public static function on_activated_plugin( $plugin, $network_wide = false ) {
		unset( $network_wide );

		$slug  = Core_Diet_Db_Inventory::slug_of( $plugin );
		$list  = self::get_list();
		$count = 0;
		$since = 0;
		$label = '';

		foreach ( $list as $entry ) {
			if ( isset( $entry['owner'] ) && (string) $entry['owner'] === $slug && empty( $entry['chosen'] ) ) {
				++$count;
				$since = max( $since, isset( $entry['since'] ) ? (int) $entry['since'] : 0 );
				$label = isset( $entry['label'] ) ? (string) $entry['label'] : $slug;
			}
		}

		if ( ! $count ) {
			return;
		}

		self::restore( $slug, '', true );
		self::queue_notice( $label, $count, $since );
	}

	/**
	 * Give back the settings of anything that came back into use.
	 *
	 * Catches activations that do not fire activated_plugin on this site (a
	 * network activation reaching every other site, a plugin switched on by
	 * editing the option) and theme switches.
	 */
	public static function sweep() {
		$owners = get_option( self::OWNERS_OPTION, array() );
		if ( ! is_array( $owners ) || ! $owners ) {
			return;
		}

		$slugs = self::active_slugs();
		foreach ( $owners as $owner ) {
			$owner = (string) $owner;
			if ( ! self::in_use( $owner, $slugs ) ) {
				continue;
			}

			$list  = self::get_list();
			$count = 0;
			$since = 0;
			$label = $owner;
			foreach ( $list as $entry ) {
				if ( isset( $entry['owner'] ) && (string) $entry['owner'] === $owner && empty( $entry['chosen'] ) ) {
					++$count;
					$since = max( $since, isset( $entry['since'] ) ? (int) $entry['since'] : 0 );
					$label = isset( $entry['label'] ) ? (string) $entry['label'] : $owner;
				}
			}

			if ( self::restore( $owner, '', true ) ) {
				self::queue_notice( $label, $count, $since );
			}
		}
	}

	/**
	 * Leave a line for the Plugins screen.
	 *
	 * @param string $label Plugin or theme name.
	 * @param int    $count Settings given back.
	 * @param int    $since When they stopped autoloading.
	 */
	private static function queue_notice( $label, $count, $since ) {
		$notices   = get_transient( self::NOTICE_TRANSIENT );
		$notices   = is_array( $notices ) ? $notices : array();
		$notices[] = array(
			'label' => (string) $label,
			'count' => (int) $count,
			'since' => (int) $since,
		);
		set_transient( self::NOTICE_TRANSIENT, array_slice( $notices, -10 ), DAY_IN_SECONDS );
	}

	/**
	 * Say on the Plugins screen what was given back.
	 */
	public static function plugins_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network', 'themes', 'themes-network' ), true ) ) {
			return;
		}
		if ( ! current_user_can( 'activate_plugins' ) && ! current_user_can( 'switch_themes' ) ) {
			return;
		}

		$notices = get_transient( self::NOTICE_TRANSIENT );
		if ( ! is_array( $notices ) || ! $notices ) {
			return;
		}
		delete_transient( self::NOTICE_TRANSIENT );

		echo '<div class="notice notice-info is-dismissible">';
		foreach ( $notices as $notice ) {
			$label = isset( $notice['label'] ) ? (string) $notice['label'] : '';
			$count = isset( $notice['count'] ) ? (int) $notice['count'] : 0;
			$since = isset( $notice['since'] ) ? (int) $notice['since'] : 0;
			echo '<p><strong>' . esc_html__( 'DietPress:', 'wpo-tweaks' ) . '</strong> ';
			echo esc_html(
				sprintf(
					/* translators: 1: plugin or theme name, 2: number of settings, 3: date, such as "December 15". */
					_n(
						'%1$s loads its %2$s setting on every visit again, as it did before you stopped loading it on %3$s.',
						'%1$s loads its %2$s settings on every visit again, as it did before you stopped loading them on %3$s.',
						$count,
						'wpo-tweaks'
					),
					$label,
					number_format_i18n( $count ),
					$since ? wp_date( _x( 'F j', 'short date in the Data tab', 'wpo-tweaks' ), $since ) : '—'
				)
			);
			echo '</p>';
		}
		echo '</div>';
	}
}
