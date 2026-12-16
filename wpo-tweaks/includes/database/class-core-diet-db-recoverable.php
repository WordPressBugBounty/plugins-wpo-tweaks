<?php
/**
 * Roles without users and settings of plugins that are gone, with a way back.
 *
 * WordPress does not record which plugin created a role or a setting, so the
 * owner is a deduction (Core_Diet_Db_Inventory) and can be wrong. That is why
 * nothing is preselected, there is no "delete all", and what is deleted here
 * is kept aside for 30 days: a role with its name and capabilities, a setting
 * with its raw value and its autoload. A daily event deletes what expired, and
 * it is only scheduled while something is waiting.
 *
 * Giving a setting back never overwrites one the plugin has created again in
 * the meantime: it is written with INSERT IGNORE, and the card shows the
 * conflict instead of a button.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Db_Recoverable {

	/** Index of what is kept aside. Not autoloaded. */
	const INDEX_OPTION = 'core_diet_db_recoverable_index';

	/** Prefix of each entry's own option. Not autoloaded. */
	const ENTRY_PREFIX = 'core_diet_db_recoverable_';

	/** Days an entry is kept. */
	const DAYS = 30;

	/** Daily event that deletes expired entries (registered by Core_Diet_Db). */
	const PURGE_HOOK = Core_Diet_Db::PURGE_HOOK;

	/** Roles of WordPress itself. */
	const CORE_ROLES = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );

	/**
	 * Who can delete and give back roles: on a network, roles are part of what
	 * only the network administrator decides.
	 *
	 * @return bool
	 */
	public static function can_manage_roles() {
		return is_multisite() ? current_user_can( 'manage_network_options' ) : current_user_can( 'manage_options' );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Roles
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Every role nobody has, each with whether it can go and why not.
	 *
	 * @return array[] Each: role, name, caps, owner, offer, reason.
	 */
	public static function roles_report() {
		$roles   = wp_roles()->roles;
		$users   = count_users();
		$held    = isset( $users['avail_roles'] ) && is_array( $users['avail_roles'] ) ? $users['avail_roles'] : array();
		$default = (string) get_option( 'default_role' );
		$out     = array();

		foreach ( $roles as $slug => $role ) {
			$slug = (string) $slug;
			if ( ! empty( $held[ $slug ] ) ) {
				continue;
			}

			$owner  = Core_Diet_Db_Inventory::owner_of( $slug, 'roles' );
			$caps   = isset( $role['capabilities'] ) && is_array( $role['capabilities'] ) ? $role['capabilities'] : array();
			$reason = '';

			if ( in_array( $slug, self::CORE_ROLES, true ) ) {
				$reason = 'core';
			} elseif ( $slug === $default ) {
				$reason = 'default';
			} elseif ( Core_Diet_Db_Inventory::ACTIVE === $owner['kind'] ) {
				$reason = 'active';
			}

			$out[] = array(
				'role'   => $slug,
				'name'   => isset( $role['name'] ) ? translate_user_role( (string) $role['name'] ) : $slug,
				'caps'   => count( array_filter( $caps ) ),
				'owner'  => $owner,
				'offer'  => '' === $reason,
				'reason' => $reason,
			);
		}

		usort(
			$out,
			static function ( $a, $b ) {
				if ( $a['offer'] !== $b['offer'] ) {
					return $a['offer'] ? -1 : 1;
				}
				return strcmp( $a['role'], $b['role'] );
			}
		);

		return $out;
	}

	/**
	 * Delete chosen roles, keeping each one aside.
	 *
	 * Each role is checked again here: it has to be on offer right now and
	 * still have no user, whatever the screen sent.
	 *
	 * @param string[] $slugs Requested roles.
	 * @return string[] Display names of the roles deleted.
	 */
	public static function delete_roles( $slugs ) {
		$offer = array();
		foreach ( self::roles_report() as $row ) {
			if ( $row['offer'] ) {
				$offer[ $row['role'] ] = $row;
			}
		}

		$done = array();
		foreach ( array_unique( (array) $slugs ) as $slug ) {
			if ( ! is_string( $slug ) || ! isset( $offer[ $slug ] ) ) {
				continue;
			}
			$role = get_role( $slug );
			if ( ! $role ) {
				continue;
			}
			$holders = get_users(
				array(
					'role'        => $slug,
					'number'      => 1,
					'fields'      => 'ID',
					'count_total' => false,
				)
			);
			if ( $holders ) {
				continue;
			}

			$name = isset( wp_roles()->role_names[ $slug ] ) ? (string) wp_roles()->role_names[ $slug ] : $slug;
			self::add_entry(
				'role',
				$slug,
				array(
					'role' => $slug,
					'name' => $name,
					'caps' => is_array( $role->capabilities ) ? $role->capabilities : array(),
				),
				1,
				count( array_filter( is_array( $role->capabilities ) ? $role->capabilities : array() ) )
			);
			remove_role( $slug );
			$done[] = translate_user_role( $name );
		}

		return $done;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Settings of plugins that are gone
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Settings whose owner is a known plugin that is not installed, grouped by
	 * the prefix that gave it away, plus those nobody can be matched to.
	 *
	 * Transients are left out: they expire on their own. Settings of WordPress,
	 * of installed plugins and themes (even inactive ones: they can come back)
	 * and of mu-plugins are never here.
	 *
	 * @return array { @type array $groups Prefix => group. @type array $unknown Name => bytes. @type int $count. }
	 */
	public static function options_report() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Names and sizes of every setting, read once per scan; the values are not loaded.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_name",
				$wpdb->esc_like( '_transient_' ) . '%',
				$wpdb->esc_like( '_site_transient_' ) . '%'
			)
		);

		$loads   = array_flip( Core_Diet_Db_Autoload::autoload_values() );
		$groups  = array();
		$unknown = array();
		$count   = 0;

		foreach ( (array) $rows as $row ) {
			$name  = (string) $row->option_name;
			$owner = Core_Diet_Db_Inventory::owner_of( $name, 'options' );

			if ( Core_Diet_Db_Inventory::UNKNOWN === $owner['kind'] ) {
				$unknown[ $name ] = (int) $row->bytes;
				continue;
			}
			if ( Core_Diet_Db_Inventory::ABSENT !== $owner['kind'] || '' === $owner['prefix'] ) {
				continue;
			}

			$key = $owner['prefix'];
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'prefix' => $key,
					'owner'  => $owner['owner'],
					'label'  => $owner['name'],
					'theme'  => $owner['theme'],
					'names'  => array(),
					'bytes'  => 0,
					'loaded' => 0,
				);
			}
			$groups[ $key ]['names'][] = $name;
			$groups[ $key ]['bytes']  += (int) $row->bytes;
			if ( isset( $loads[ (string) $row->autoload ] ) ) {
				++$groups[ $key ]['loaded'];
			}
			++$count;
		}

		ksort( $groups );

		return array(
			'groups'  => $groups,
			'unknown' => $unknown,
			'count'   => $count,
		);
	}

	/**
	 * Delete the settings of chosen groups, keeping each group aside.
	 *
	 * The names are worked out here from the report, never taken from the
	 * request: the request only names groups.
	 *
	 * @param string[] $prefixes Requested groups.
	 * @return array { @type int $count Settings deleted. @type int $groups Groups deleted. }
	 */
	public static function delete_options( $prefixes ) {
		global $wpdb;

		$report  = self::options_report();
		$count   = 0;
		$groups  = 0;
		$deleted = array();

		foreach ( array_unique( (array) $prefixes ) as $prefix ) {
			if ( ! is_string( $prefix ) || ! isset( $report['groups'][ $prefix ] ) ) {
				continue;
			}
			$group = $report['groups'][ $prefix ];
			$saved = array();

			foreach ( $group['names'] as $name ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The raw stored value, so it can be written back byte for byte; get_option() would unserialize it.
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ) );
				if ( ! $row ) {
					continue;
				}
				$saved[ $name ] = array(
					'value'    => (string) $row->option_value,
					'autoload' => (string) $row->autoload,
				);
			}

			if ( ! $saved ) {
				continue;
			}

			self::add_entry(
				'options',
				$prefix,
				array(
					'prefix'  => $prefix,
					'label'   => $group['label'],
					'options' => $saved,
				),
				count( $saved )
			);

			foreach ( array_keys( $saved ) as $name ) {
				if ( delete_option( $name ) ) {
					++$count;
					$deleted[] = $name;
				}
			}
			++$groups;
		}

		if ( $deleted ) {
			Core_Diet_Db_Autoload::forget( $deleted );
		}

		return array(
			'count'  => $count,
			'groups' => $groups,
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * The entries
	 * ---------------------------------------------------------------------
	 */

	/**
	 * The index.
	 *
	 * @return array Id => array( type, key, label, count, deleted, expires ).
	 */
	public static function get_index() {
		$index = get_option( self::INDEX_OPTION, array() );
		return is_array( $index ) ? $index : array();
	}

	/**
	 * Store the index, and the purge event with it.
	 *
	 * @param array $index Index.
	 */
	private static function save_index( $index ) {
		if ( $index ) {
			update_option( self::INDEX_OPTION, $index, false );
			if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
				wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::PURGE_HOOK );
			}
		} else {
			delete_option( self::INDEX_OPTION );
			wp_clear_scheduled_hook( self::PURGE_HOOK );
		}
	}

	/**
	 * Keep something aside.
	 *
	 * @param string $type    role or options.
	 * @param string $key     Role slug or settings prefix.
	 * @param array  $payload What is needed to give it back.
	 * @param int    $count   Items in it.
	 * @param int    $caps    Capabilities of a role, for the card.
	 */
	private static function add_entry( $type, $key, $payload, $count, $caps = 0 ) {
		$index = self::get_index();
		$id    = strtolower( wp_generate_password( 12, false, false ) );
		while ( isset( $index[ $id ] ) ) {
			$id = strtolower( wp_generate_password( 12, false, false ) );
		}

		add_option( self::ENTRY_PREFIX . $id, $payload, '', false );

		$index[ $id ] = array(
			'type'    => $type,
			'key'     => $key,
			'label'   => 'role' === $type ? (string) $payload['name'] : (string) $payload['label'],
			'count'   => (int) $count,
			'caps'    => (int) $caps,
			'deleted' => time(),
			'expires' => time() + self::DAYS * DAY_IN_SECONDS,
		);
		self::save_index( $index );
	}

	/**
	 * Whether an id has the shape of one of ours.
	 *
	 * @param mixed $id Value.
	 * @return bool
	 */
	public static function valid_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[a-z0-9]{12}$/', $id );
	}

	/**
	 * Which items of an entry already exist again.
	 *
	 * @param array $entry   Index row.
	 * @param array $payload Stored payload.
	 * @return string[] Names (or the role slug) in the way.
	 */
	private static function conflicts( $entry, $payload ) {
		global $wpdb;

		if ( 'role' === $entry['type'] ) {
			return get_role( (string) $entry['key'] ) ? array( (string) $entry['key'] ) : array();
		}

		$names = isset( $payload['options'] ) && is_array( $payload['options'] ) ? array_keys( $payload['options'] ) : array();
		if ( ! $names ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Which settings with this prefix exist right now; read live so a recreated one is never overwritten.
		$present = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( (string) $entry['key'] ) . '%' ) );

		return array_values( array_intersect( array_map( 'strval', $names ), array_map( 'strval', (array) $present ) ) );
	}

	/**
	 * Entries for the card, newest first.
	 *
	 * @return array[] Each: id, type, key, label, count, deleted, expires, conflicts.
	 */
	public static function entries() {
		$out = array();
		foreach ( self::get_index() as $id => $entry ) {
			$payload = get_option( self::ENTRY_PREFIX . $id );
			if ( ! is_array( $payload ) ) {
				continue;
			}
			$entry['id']        = (string) $id;
			$entry['conflicts'] = self::conflicts( $entry, $payload );
			$out[]              = $entry;
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return (int) $b['deleted'] - (int) $a['deleted'];
			}
		);

		return $out;
	}

	/**
	 * Give an entry back.
	 *
	 * Whatever exists again is left as it is. If anything was in the way, the
	 * entry stays with only those items, so the card can show the conflict.
	 *
	 * @param string $id Entry id.
	 * @return array|WP_Error { @type int $restored. @type int $skipped. @type string $label. @type string $type. }
	 */
	public static function restore( $id ) {
		global $wpdb;

		$index = self::get_index();
		if ( ! self::valid_id( $id ) || ! isset( $index[ $id ] ) ) {
			return new WP_Error( 'missing', __( 'That item is no longer in Recoverable.', 'wpo-tweaks' ) );
		}
		$entry   = $index[ $id ];
		$payload = get_option( self::ENTRY_PREFIX . $id );
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'missing', __( 'That item is no longer in Recoverable.', 'wpo-tweaks' ) );
		}

		if ( 'role' === $entry['type'] ) {
			if ( ! self::can_manage_roles() ) {
				return new WP_Error( 'forbidden', __( 'You do not have permission to do this.', 'wpo-tweaks' ) );
			}
			if ( get_role( (string) $payload['role'] ) ) {
				return new WP_Error( 'conflict', __( 'A role with that name exists again. DietPress does not overwrite it.', 'wpo-tweaks' ) );
			}
			add_role( (string) $payload['role'], (string) $payload['name'], is_array( $payload['caps'] ) ? $payload['caps'] : array() );
			self::drop( $id );

			return array(
				'restored' => 1,
				'skipped'  => 0,
				'label'    => (string) $entry['label'],
				'type'     => 'role',
				'caps'     => is_array( $payload['caps'] ) ? count( array_filter( $payload['caps'] ) ) : 0,
			);
		}

		$options  = isset( $payload['options'] ) && is_array( $payload['options'] ) ? $payload['options'] : array();
		$restored = 0;
		$left     = array();

		foreach ( $options as $name => $saved ) {
			$name = (string) $name;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE, so a setting the plugin created again is never overwritten; the caches are cleared right after.
			$done = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
					$name,
					isset( $saved['value'] ) ? (string) $saved['value'] : '',
					isset( $saved['autoload'] ) ? (string) $saved['autoload'] : 'off'
				)
			);
			if ( $done ) {
				++$restored;
			} else {
				$left[ $name ] = $saved;
			}
			wp_cache_delete( $name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( $left ) {
			$payload['options'] = $left;
			update_option( self::ENTRY_PREFIX . $id, $payload, false );
			$index[ $id ]['count'] = count( $left );
			self::save_index( $index );
		} else {
			self::drop( $id );
		}

		return array(
			'restored' => $restored,
			'skipped'  => count( $left ),
			'label'    => (string) $entry['label'],
			'type'     => 'options',
			'prefix'   => (string) $entry['key'],
		);
	}

	/**
	 * Delete an entry for good, before its time.
	 *
	 * @param string $id Entry id.
	 * @return bool
	 */
	public static function discard( $id ) {
		$index = self::get_index();
		if ( ! self::valid_id( $id ) || ! isset( $index[ $id ] ) ) {
			return false;
		}
		if ( 'role' === $index[ $id ]['type'] && ! self::can_manage_roles() ) {
			return false;
		}
		self::drop( $id );
		return true;
	}

	/**
	 * Remove an entry and its option.
	 *
	 * @param string $id Entry id.
	 */
	private static function drop( $id ) {
		$index = self::get_index();
		unset( $index[ $id ] );
		delete_option( self::ENTRY_PREFIX . $id );
		self::save_index( $index );
	}

	/**
	 * Delete what has been kept long enough, and any backup file left behind.
	 */
	public static function purge() {
		$now = time();
		foreach ( self::get_index() as $id => $entry ) {
			if ( isset( $entry['expires'] ) && (int) $entry['expires'] <= $now ) {
				self::drop( (string) $id );
			}
		}
		Core_Diet_Db_Backup::delete_stale();
	}

	/**
	 * Schedule the purge again if something is waiting, for activation:
	 * deactivating unschedules it.
	 */
	public static function ensure_purge() {
		if ( self::get_index() && ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	/**
	 * Remove every entry, for uninstall.
	 */
	public static function delete_all() {
		foreach ( array_keys( self::get_index() ) as $id ) {
			delete_option( self::ENTRY_PREFIX . $id );
		}
		delete_option( self::INDEX_OPTION );
		wp_clear_scheduled_hook( self::PURGE_HOOK );
	}
}
