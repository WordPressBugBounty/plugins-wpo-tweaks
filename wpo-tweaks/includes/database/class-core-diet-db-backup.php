<?php
/**
 * Downloadable copy of the database, whole or by tables.
 *
 * Adapted from Vigilante_Database_Backup (vigilante/trunk/includes/
 * class-database-backup.php, 3.x), with three changes:
 *
 * - It writes to the file batch by batch instead of building the whole dump
 *   in memory, gzip-compressed when zlib is there, so a large database does
 *   not exhaust memory_limit.
 * - Values go through $wpdb->remove_placeholder_escape( esc_sql() ). esc_sql()
 *   replaces every "%" with a placeholder hash meant for prepare()
 *   (wpdb::_real_escape(), add_placeholder_escape()), and a dump written
 *   without removing it restores "{1e19...}" wherever the data had a "%".
 * - Rows are read in primary key order when the key is a single integer,
 *   which keeps every batch an index range instead of an ever-growing OFFSET.
 *   The last key travels as the digits the server sent (a BIGINT UNSIGNED
 *   above PHP_INT_MAX does not fit in a PHP integer), a key that does not
 *   move stops the copy, and each table is read in its own snapshot.
 *
 * The file only exists during the request that downloads it: it is written
 * under uploads/dietpress-temp/ with a random name, protected by a deny rule
 * and an empty index, sent, and deleted, also from a shutdown function in case
 * the request dies half way. The daily purge and every new copy delete
 * anything older than an hour that was left behind.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Db_Backup {

	/** admin-post action. */
	const ACTION = 'core_diet_db_backup';

	/** Nonce action. */
	const NONCE = 'core_diet_db_backup';

	/** Folder under uploads. */
	const DIR = 'dietpress-temp';

	/** Rows per batch. */
	const BATCH = 300;

	/**
	 * Bytes handed to the file in this copy, before compression.
	 *
	 * @var int
	 */
	private static $written = 0;

	/**
	 * Whether a write of this copy fell short.
	 *
	 * @var bool
	 */
	private static $failed = false;

	/** User option recording the last copy this user downloaded here. */
	const COPY_OPTION = 'core_diet_db_copy';

	/** Cookie that tells the screen the download has started. */
	const COPY_COOKIE = 'core_diet_db_copy';

	/**
	 * How long a copy unlocks the buttons that delete. Restoring a copy also
	 * takes back whatever changed after it, so an old one is a poor way back.
	 */
	const FRESH_FOR = 2 * HOUR_IN_SECONDS;

	/** Short names of tables with personal data. */
	const PERSONAL = array( 'users', 'usermeta', 'wc_orders', 'wc_order_addresses', 'wc_customer_lookup' );

	/**
	 * Register the download handler.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Who can download a copy: on a network it carries the users of every
	 * site, so only the network administrator.
	 *
	 * @return bool
	 */
	public static function can_download() {
		return is_multisite() ? current_user_can( 'manage_network_options' ) : current_user_can( 'manage_options' );
	}

	/**
	 * Tables that can go into a copy: this site's, plus the network tables on
	 * a network, since restoring user metadata needs them.
	 *
	 * @return array[] See Core_Diet_Db_Inventory::site_tables().
	 */
	public static function tables() {
		return Core_Diet_Db_Inventory::site_tables( is_multisite() );
	}

	/**
	 * Whether a table holds personal data, for its tag in the list.
	 *
	 * @param string $short Name without prefix.
	 * @return bool
	 */
	public static function is_personal( $short ) {
		return in_array( (string) $short, self::PERSONAL, true );
	}

	/**
	 * The last copy the current user downloaded here, and whether it unlocks
	 * the buttons that delete: it has to be recent and hold every WordPress
	 * table of this site (a full copy, or one by tables with all of them).
	 *
	 * @return array { @type bool $unlocked, @type int $time 0 if none, @type bool $covers, @type int $until }
	 */
	public static function copy_state() {
		$state = array(
			'unlocked' => false,
			'time'     => 0,
			'covers'   => false,
			'until'    => 0,
		);
		if ( ! self::can_download() ) {
			return $state;
		}

		$copy = get_user_option( self::COPY_OPTION );
		if ( ! is_array( $copy ) || empty( $copy['time'] ) ) {
			return $state;
		}

		$state['time']     = (int) $copy['time'];
		$state['covers']   = ! empty( $copy['covers'] );
		$state['until']    = $state['time'] + self::FRESH_FOR;
		$state['unlocked'] = $state['covers'] && time() < $state['until'];

		return $state;
	}

	/**
	 * Whether the current user may delete anything on the Data tab now.
	 *
	 * @return bool
	 */
	public static function unlocked() {
		$state = self::copy_state();
		return $state['unlocked'];
	}

	/**
	 * Remember the copy that is about to be sent, and tell the screen.
	 *
	 * @param string[] $tables Tables in the copy.
	 * @param string   $token  Random token the screen sent, or ''.
	 */
	private static function record( $tables, $token ) {
		$core = array();
		foreach ( self::tables() as $table ) {
			if ( ! empty( $table['core'] ) ) {
				$core[] = $table['name'];
			}
		}

		update_user_option(
			get_current_user_id(),
			self::COPY_OPTION,
			array(
				'time'   => time(),
				'covers' => ! array_diff( $core, $tables ),
			),
			false
		);

		// A download that is cut off is not a copy.
		register_shutdown_function( array( __CLASS__, 'forget_if_aborted' ), get_current_user_id() );

		// The screen polls for this to know the download has begun. The value
		// is the random token it sent; it means nothing on its own.
		if ( preg_match( '/^[a-z0-9]{12,40}$/', $token ) && ! headers_sent() ) {
			setcookie(
				self::COPY_COOKIE,
				$token,
				array(
					'expires'  => time() + 15 * MINUTE_IN_SECONDS,
					'path'     => ADMIN_COOKIE_PATH,
					'domain'   => COOKIE_DOMAIN,
					'secure'   => is_ssl(),
					'httponly' => false,
					'samesite' => 'Strict',
				)
			);
		}
	}

	/**
	 * Drop the record of a copy whose download did not finish.
	 *
	 * @param int $user_id User who asked for it.
	 */
	public static function forget_if_aborted( $user_id ) {
		if ( connection_aborted() ) {
			delete_user_option( (int) $user_id, self::COPY_OPTION, false );
		}
	}

	/**
	 * Build the copy and send it.
	 */
	public static function handle() {
		if ( ! self::can_download() ) {
			wp_die( esc_html__( 'You do not have permission to download a copy of the database.', 'wpo-tweaks' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );

		$valid = wp_list_pluck( self::tables(), 'name' );
		$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$mode  = isset( $_POST['mode'] ) && 'tables' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ? 'tables' : 'full';

		if ( 'tables' === $mode ) {
			$requested = isset( $_POST['tables'] ) && is_array( $_POST['tables'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['tables'] ) ) : array();
			$tables    = array_values( array_intersect( $valid, $requested ) );
		} else {
			$tables = $valid;
		}

		if ( ! $tables ) {
			wp_die(
				esc_html__( 'No table was chosen, so there is nothing to copy.', 'wpo-tweaks' ),
				'',
				array(
					'response'  => 400,
					'back_link' => true,
				)
			);
		}

		self::delete_stale();
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A large copy takes longer than max_execution_time; guarded because hosts can disable it.
			set_time_limit( 0 );
		}
		wp_raise_memory_limit( 'admin' );

		$file = self::write( $tables );
		if ( is_wp_error( $file ) ) {
			wp_die(
				esc_html( $file->get_error_message() ),
				'',
				array(
					'response'  => 500,
					'back_link' => true,
				)
			);
		}

		// write() already registered the deletion of the file for the end of this request.
		self::record( $tables, $token );
		self::stream( $file['path'], $file['name'], $file['gzip'] );
	}

	/**
	 * The temporary folder, created and protected.
	 *
	 * @return string|WP_Error Path with a trailing slash.
	 */
	private static function dir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'uploads', (string) $uploads['error'] );
		}
		$dir = trailingslashit( $uploads['basedir'] ) . self::DIR . '/';

		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'dir', __( 'The temporary folder for the copy could not be created in uploads.', 'wpo-tweaks' ) );
		}

		// A deny rule for Apache and LiteSpeed, and an empty index so the folder
		// cannot be listed. The random file name is the real guard on servers
		// that ignore .htaccess, and the file lives only during the request.
		if ( ! file_exists( $dir . '.htaccess' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A fixed deny rule in the plugin's own temporary folder.
			file_put_contents( $dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		if ( ! file_exists( $dir . 'index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A fixed empty index in the plugin's own temporary folder.
			file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}

		return $dir;
	}

	/**
	 * Write the dump.
	 *
	 * @param string[] $tables Full table names, already checked.
	 * @return array|WP_Error { @type string $path. @type string $name Download name. @type bool $gzip. }
	 */
	private static function write( $tables ) {
		$dir = self::dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$gzip  = function_exists( 'gzopen' );
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$base  = sanitize_file_name( 'dietpress-db-' . ( '' !== $host ? $host : 'site' ) . '-' . gmdate( 'Y-m-d-His' ) );
		$ext   = $gzip ? '.sql.gz' : '.sql';
		$token = wp_generate_password( 24, false, false );
		$path  = $dir . $base . '-' . $token . $ext;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming write of a large file, batch by batch; WP_Filesystem has no append.
		$handle = $gzip ? gzopen( $path, 'wb6' ) : fopen( $path, 'wb' );
		if ( ! $handle ) {
			return new WP_Error( 'open', __( 'The copy could not be written to the temporary folder.', 'wpo-tweaks' ) );
		}
		// Registered as soon as the file exists, so a request that dies while
		// writing (a fatal error, a time limit) does not leave the copy behind.
		register_shutdown_function( array( __CLASS__, 'delete_file' ), $path );

		$out           = array(
			'handle' => $handle,
			'gzip'   => $gzip,
		);
		self::$written = 0;
		self::$failed  = false;

		self::put(
			$out,
			"-- ----------------------------------------------------------\n" .
			"-- DietPress database copy\n" .
			'-- Generated: ' . gmdate( 'Y-m-d H:i:s' ) . " UTC\n" .
			'-- WordPress: ' . get_bloginfo( 'version' ) . "\n" .
			'-- Site: ' . esc_url_raw( home_url() ) . "\n" .
			'-- Tables: ' . count( $tables ) . "\n" .
			"-- ----------------------------------------------------------\n\n" .
			"SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n" .
			"SET time_zone = \"+00:00\";\n" .
			"SET NAMES utf8mb4;\n" .
			"SET FOREIGN_KEY_CHECKS = 0;\n\n"
		);

		foreach ( $tables as $table ) {
			$done = self::failed() ? self::write_error() : self::dump_table( $out, $table );
			if ( is_wp_error( $done ) ) {
				self::close( $out );
				self::delete_file( $path );
				return $done;
			}
		}

		self::put( $out, "SET FOREIGN_KEY_CHECKS = 1;\n-- End of DietPress copy\n" );
		self::close( $out );

		// A copy cut short by a full disk or quota must not unlock deleting.
		// The write results say so when the server reports it; the size of the
		// file is checked too, because the last compressed block is only written
		// on close, and gzclose() reports nothing.
		if ( self::failed() || ! self::complete( $path, $gzip ) ) {
			self::delete_file( $path );
			return self::write_error();
		}

		return array(
			'path' => $path,
			'name' => $base . $ext,
			'gzip' => $gzip,
		);
	}

	/**
	 * Append to the file. Once a write falls short, nothing more is written.
	 *
	 * @param array  $out    Handle and mode.
	 * @param string $string Text.
	 * @return bool Whether all of it was written.
	 */
	private static function put( $out, $string ) {
		if ( self::$failed ) {
			return false;
		}
		$length = strlen( $string );
		if ( $out['gzip'] ) {
			$done = gzwrite( $out['handle'], $string );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- See write().
			$done = fwrite( $out['handle'], $string );
		}
		if ( $length !== $done ) {
			self::$failed = true;
			return false;
		}
		self::$written += $length;
		return true;
	}

	/**
	 * Whether a write of this copy fell short.
	 *
	 * @return bool
	 */
	private static function failed() {
		return self::$failed;
	}

	/**
	 * Whether the file on disk holds everything that was handed to it.
	 *
	 * A plain copy must weigh exactly what was written. A gzip file ends with
	 * the size of what it holds, modulo 2^32 (RFC 1952, ISIZE): a file cut
	 * short by a full disk lacks that ending, or it does not match.
	 *
	 * @param string $path File.
	 * @param bool   $gzip Whether it is compressed.
	 * @return bool
	 */
	private static function complete( $path, $gzip ) {
		clearstatcache( true, $path );
		if ( ! file_exists( $path ) ) {
			return false;
		}
		$size = filesize( $path );
		if ( false === $size ) {
			return false;
		}
		if ( ! $gzip ) {
			return self::$written === $size;
		}
		if ( $size < 18 ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reads the last four bytes of the plugin's own temporary file.
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) {
			return false;
		}
		$tail = '';
		if ( 0 === fseek( $handle, -4, SEEK_END ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See above.
			$tail = (string) fread( $handle, 4 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		fclose( $handle );
		if ( 4 !== strlen( $tail ) ) {
			return false;
		}
		$isize = unpack( 'V', $tail );

		return is_array( $isize ) && (int) $isize[1] === self::$written % 4294967296;
	}

	/**
	 * Error for a copy that could not be written whole.
	 *
	 * @return WP_Error
	 */
	private static function write_error() {
		return new WP_Error( 'write', __( 'The copy could not be written whole to the temporary folder, perhaps because the server is out of disk space or quota. Nothing was unlocked: make some room and try again.', 'wpo-tweaks' ) );
	}

	/**
	 * Close the file.
	 *
	 * @param array $out Handle and mode.
	 */
	private static function close( $out ) {
		if ( $out['gzip'] ) {
			gzclose( $out['handle'] );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See write().
			fclose( $out['handle'] );
		}
	}

	/**
	 * One value as SQL.
	 *
	 * @param mixed $value Value from the database.
	 * @return string
	 */
	private static function sql_value( $value ) {
		global $wpdb;

		if ( null === $value ) {
			return 'NULL';
		}
		return "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $value ) ) . "'";
	}

	/**
	 * Write one table: structure, then rows in batches.
	 *
	 * @param array  $out   Handle and mode.
	 * @param string $table Full table name, from the server's own list.
	 * @return true|WP_Error
	 */
	private static function dump_table( $out, $table ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Reads the structure of a table of this site for the copy (SHOW CREATE TABLE); it changes nothing.
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
		if ( ! $create || empty( $create[1] ) ) {
			return new WP_Error(
				'table',
				sprintf(
					/* translators: %s: table name. */
					__( 'The structure of %s could not be read, so the copy was stopped.', 'wpo-tweaks' ),
					$table
				)
			);
		}

		self::put( $out, "-- Table: {$table}\n\nDROP TABLE IF EXISTS `{$table}`;\n{$create[1]};\n\n" );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Columns of a table of this site, for the copy.
		$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		if ( ! $columns ) {
			// Every table has a column: no answer means the read failed, and
			// going on would leave this table without its rows in the copy.
			return self::rows_error( $table );
		}

		$names = array();
		$keys  = array();
		foreach ( $columns as $column ) {
			$names[] = '`' . str_replace( '`', '``', (string) $column['Field'] ) . '`';
			if ( 'PRI' === $column['Key'] ) {
				$keys[] = $column;
			}
		}
		// Only an integer type: "point" or "interval" contain "int" too.
		$key      = ( 1 === count( $keys ) && preg_match( '/^(?:tiny|small|medium|big)?int\b/i', (string) $keys[0]['Type'] ) ) ? (string) $keys[0]['Field'] : '';
		$unsigned = '' !== $key && false !== stripos( (string) $keys[0]['Type'], 'unsigned' );
		$position = 0;
		if ( '' !== $key ) {
			$position = array_search( '`' . str_replace( '`', '``', $key ) . '`', $names, true );
		}

		$insert = 'INSERT INTO `' . $table . '` (' . implode( ', ', $names ) . ") VALUES\n";
		$locked = false;
		$offset = 0;
		$last   = null;

		// Tables without a single integer key (term_relationships, a text key)
		// are read by LIMIT/OFFSET, which only holds if no batch sees a change
		// made after the first one. So each table is read inside its own
		// consistent snapshot, as mysqldump --single-transaction does (InnoDB;
		// MyISAM has none, and there the key order is what keeps batches
		// right). One per table, so the metadata lock it holds lasts as long
		// as one table takes. Recipe shared with Vigilante (B171).
		$snapshot = self::begin_snapshot();

		while ( true ) {
			if ( '' === $key ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Next batch of rows of a table without a single integer key.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i LIMIT %d OFFSET %d', $table, self::BATCH, $offset ), ARRAY_N );
			} elseif ( null === $last ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- First batch of rows, by primary key.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i LIMIT %d', $table, $key, self::BATCH ), ARRAY_N );
			} elseif ( $unsigned ) {
				// The last key travels as the digits the server sent and MySQL
				// casts it back: a BIGINT UNSIGNED above PHP_INT_MAX does not fit
				// in a PHP integer, and %d would cap it and read the same rows.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Next batch of rows, by unsigned primary key.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > CAST(%s AS UNSIGNED) ORDER BY %i LIMIT %d', $table, $key, $last, $key, self::BATCH ), ARRAY_N );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Next batch of rows, by signed primary key.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > CAST(%s AS SIGNED) ORDER BY %i LIMIT %d', $table, $key, $last, $key, self::BATCH ), ARRAY_N );
			}

			if ( '' !== $wpdb->last_error ) {
				self::end_snapshot( $snapshot );
				return self::rows_error( $table );
			}
			if ( ! $rows ) {
				break;
			}

			if ( ! $locked ) {
				self::put( $out, "LOCK TABLES `{$table}` WRITE;\n" );
				$locked = true;
			}

			$values = array();
			foreach ( $rows as $row ) {
				$values[] = '(' . implode( ', ', array_map( array( __CLASS__, 'sql_value' ), $row ) ) . ')';
			}
			if ( ! self::put( $out, $insert . implode( ",\n", $values ) . ";\n" ) ) {
				self::end_snapshot( $snapshot );
				return self::write_error();
			}

			if ( count( $rows ) < self::BATCH ) {
				break;
			}
			if ( '' === $key ) {
				$offset += self::BATCH;
				continue;
			}

			// The next batch starts after the last key read, kept as the digits
			// the server sent. A key that is not an integer, or that does not
			// move (the same batch again), would read the table wrongly or for
			// ever, so it stops the copy instead.
			$end  = end( $rows );
			$next = (string) $end[ $position ];
			if ( ! preg_match( '/^-?\d+$/', $next ) || $next === $last ) {
				self::end_snapshot( $snapshot );
				return self::rows_error( $table );
			}
			$last = $next;
		}

		self::end_snapshot( $snapshot );

		if ( $locked ) {
			self::put( $out, "UNLOCK TABLES;\n" );
		}
		self::put( $out, "\n" );

		return true;
	}

	/**
	 * Start a consistent snapshot for the rows of one table.
	 *
	 * The isolation level is set for this transaction only: on a server set to
	 * READ COMMITTED each batch would otherwise see the table as it is at that
	 * moment. SET TRANSACTION fails (1568) while another transaction is open on
	 * this connection, and then nothing is started, because START TRANSACTION
	 * would commit someone else's work.
	 *
	 * @return bool Whether the snapshot was started.
	 */
	private static function begin_snapshot() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Isolation level of the next transaction only, the copy's.
		$wpdb->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
		if ( '' !== $wpdb->last_error ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read-only snapshot for the copy of one table.
		$wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' );
		return '' === $wpdb->last_error;
	}

	/**
	 * End the snapshot begin_snapshot() started.
	 *
	 * COMMIT and not ROLLBACK: the copy writes nothing, and whatever another
	 * hook writes on this connection meanwhile is kept, as without it.
	 *
	 * @param bool $started Whether begin_snapshot() started one.
	 */
	private static function end_snapshot( $started ) {
		global $wpdb;

		if ( $started ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ends the copy's snapshot.
			$wpdb->query( 'COMMIT' );
		}
	}

	/**
	 * Error for a table whose rows could not be read.
	 *
	 * @param string $table Full table name.
	 * @return WP_Error
	 */
	private static function rows_error( $table ) {
		return new WP_Error(
			'rows',
			sprintf(
				/* translators: %s: table name. */
				__( 'The rows of %s could not be read, so the copy was stopped.', 'wpo-tweaks' ),
				$table
			)
		);
	}

	/**
	 * Send the file and delete it.
	 *
	 * @param string $path File.
	 * @param string $name Download name.
	 * @param bool   $gzip Whether it is compressed.
	 */
	private static function stream( $path, $name, $gzip ) {
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		nocache_headers();
		header( 'Content-Type: ' . ( $gzip ? 'application/gzip' : 'application/sql' ) );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Sending a file that may be larger than memory_limit.
		readfile( $path );

		self::delete_file( $path );
		exit;
	}

	/**
	 * Delete a copy, if it is one of ours.
	 *
	 * @param string $path File.
	 */
	public static function delete_file( $path ) {
		$path = (string) $path;
		if ( '' === $path || ! preg_match( '/dietpress-db-[^\/]*\.sql(\.gz)?$/', $path ) || ! is_file( $path ) ) {
			return;
		}
		wp_delete_file( $path );
	}

	/**
	 * Delete copies older than an hour left behind by a request that died.
	 */
	public static function delete_stale() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . self::DIR . '/';
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . 'dietpress-db-*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) && filemtime( $file ) < time() - HOUR_IN_SECONDS ) {
				self::delete_file( $file );
			}
		}
	}

	/**
	 * Remove the temporary folder, for uninstall.
	 */
	public static function delete_dir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . self::DIR . '/';
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$files = array_merge( (array) glob( $dir . '*' ), array( $dir . '.htaccess' ) );
		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removing the plugin's own empty temporary folder on uninstall.
		rmdir( $dir );
	}
}
