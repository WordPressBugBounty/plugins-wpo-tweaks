<?php
/**
 * The Data tab: what it draws and what its buttons do.
 *
 * The tab sits inside the settings form, because its scheduled cleanups are
 * settings. Everything else on it runs over AJAX, and its inputs carry no
 * name, so a "Save settings" never posts them. The figures are counted when
 * the tab is first opened, one section at a time, and each section comes back
 * as HTML escaped here: the script only places it and keeps the pagination.
 *
 * Every action works out what it touches on the server, from the same report
 * the card was drawn with. The request names groups, roles or entries, never
 * rows; whatever it names that is not on offer right now is skipped.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Db_Admin {

	/** Nonce action of the tab's AJAX calls. */
	const NONCE = 'core_diet_db';

	/** User option with each section's fold state. */
	const FOLD_OPTION = 'core_diet_db_sections';

	/** Sections, in order: the copy first, before any button that deletes. */
	const SECTIONS = array( 'backup', 'weight', 'core', 'safe', 'review', 'schedule' );

	/** Rows per page in the long lists. */
	const PER_PAGE = 15;

	/** Sections open when the user has not chosen and nothing says otherwise. */
	const OPEN_BY_DEFAULT = array( 'backup', 'schedule' );

	/** Seconds an AJAX action may run before it hands back "more". */
	const AJAX_SECONDS = 15;

	/**
	 * Register the settings, the assets and the AJAX handlers.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );

		add_action( 'wp_ajax_core_diet_db_scan', array( __CLASS__, 'ajax_scan' ) );
		add_action( 'wp_ajax_core_diet_db_fold', array( __CLASS__, 'ajax_fold' ) );
		add_action( 'wp_ajax_core_diet_db_run', array( __CLASS__, 'ajax_run' ) );
		add_action( 'wp_ajax_core_diet_db_autoload', array( __CLASS__, 'ajax_autoload' ) );
		add_action( 'wp_ajax_core_diet_db_roles', array( __CLASS__, 'ajax_roles' ) );
		add_action( 'wp_ajax_core_diet_db_options', array( __CLASS__, 'ajax_options' ) );
		add_action( 'wp_ajax_core_diet_db_recover', array( __CLASS__, 'ajax_recover' ) );
	}

	/**
	 * The tab's settings go through the same form as the rest.
	 */
	public static function register_settings() {
		register_setting(
			Core_Diet_Settings::OPTION_GROUP,
			Core_Diet_Db::OPTION,
			array(
				'sanitize_callback' => array( 'Core_Diet_Db', 'sanitize' ),
				'default'           => Core_Diet_Db::defaults(),
			)
		);
	}

	/**
	 * Data for the script, on the plugin's page only.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function enqueue( $hook ) {
		if ( 'toplevel_page_' . Core_Diet_Admin::PAGE_SLUG !== $hook ) {
			return;
		}

		wp_localize_script(
			'core-diet-admin',
			'coreDietDb',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'postUrl'     => admin_url( 'admin-post.php' ),
				'nonce'       => wp_create_nonce( self::NONCE ),
				'backupNonce' => Core_Diet_Db_Backup::can_download() ? wp_create_nonce( Core_Diet_Db_Backup::NONCE ) : '',
				'backupAction' => Core_Diet_Db_Backup::ACTION,
				'copyCookie'  => Core_Diet_Db_Backup::COPY_COOKIE,
				'strings'     => array(
					'counting'     => __( 'Counting…', 'wpo-tweaks' ),
					'working'      => __( 'Working…', 'wpo-tweaks' ),
					'error'        => __( 'Something went wrong. Reload the page and try again.', 'wpo-tweaks' ),
					/* translators: %s: number of items done so far. */
					'progress'     => __( 'Working… %s so far', 'wpo-tweaks' ),
					'noneChecked'  => __( 'None checked', 'wpo-tweaks' ),
					/* translators: 1: number of tables checked, 2: their size, such as "12 MB". */
					'checked'      => __( 'Checked: %1$s, %2$s', 'wpo-tweaks' ),
					'nothingMatch' => __( 'Nothing matches.', 'wpo-tweaks' ),
					'nothingPicked' => __( 'Check at least one first.', 'wpo-tweaks' ),
					/* translators: 1: first item shown, 2: last item shown, 3: total. */
					'range'        => __( '%1$s–%2$s of %3$s', 'wpo-tweaks' ),
					'first'        => __( 'First page', 'wpo-tweaks' ),
					'prev'         => __( 'Previous page', 'wpo-tweaks' ),
					'next'         => __( 'Next page', 'wpo-tweaks' ),
					'last'         => __( 'Last page', 'wpo-tweaks' ),
					'stalled'      => __( 'Stopped: the rest could not be deleted. Reload the page and try again.', 'wpo-tweaks' ),
					'preparing'    => __( 'Preparing the copy. It downloads as soon as it is ready; on a large database that can take a while.', 'wpo-tweaks' ),
					'copyStarted'  => __( 'The copy is downloading. Checking what it unlocks…', 'wpo-tweaks' ),
				),
			)
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Small pieces
	 * ---------------------------------------------------------------------
	 */

	/**
	 * A size, the way the tab writes it: whole KB, one decimal from a MB.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	private static function size( $bytes ) {
		$bytes = max( 0, (int) $bytes );
		if ( $bytes < KB_IN_BYTES ) {
			return size_format( $bytes, 0 );
		}
		return size_format( $bytes, $bytes < MB_IN_BYTES ? 0 : 1 );
	}

	/**
	 * A number with the site's separators.
	 *
	 * @param int $number Number.
	 * @return string
	 */
	private static function num( $number ) {
		return number_format_i18n( (int) $number );
	}

	/**
	 * A short date, such as "December 15".
	 *
	 * @param int $timestamp Time.
	 * @return string
	 */
	private static function short_date( $timestamp ) {
		return (string) wp_date( _x( 'F j', 'short date in the Data tab', 'wpo-tweaks' ), (int) $timestamp );
	}

	/**
	 * A risk badge.
	 *
	 * @param string $kind safe, moderate or recommended.
	 * @return string HTML.
	 */
	private static function badge( $kind ) {
		$labels = array(
			'safe'        => __( 'Safe', 'wpo-tweaks' ),
			'moderate'    => __( 'Evaluate', 'wpo-tweaks' ),
			'recommended' => __( 'Recommended', 'wpo-tweaks' ),
			'required'    => __( 'Required', 'wpo-tweaks' ),
		);
		return '<span class="core-diet-risk-badge core-diet-risk-' . esc_attr( $kind ) . '">' . esc_html( $labels[ $kind ] ) . '</span>';
	}

	/**
	 * A small state tag.
	 *
	 * @param string $kind off, gone, ok or personal.
	 * @return string HTML.
	 */
	private static function tag( $kind ) {
		switch ( $kind ) {
			case 'off':
				return ' <span class="core-diet-db-tag core-diet-db-tag-off">' . esc_html__( 'deactivated', 'wpo-tweaks' ) . '</span>';
			case 'gone':
				return ' <span class="core-diet-db-tag core-diet-db-tag-warn">' . esc_html__( 'gone', 'wpo-tweaks' ) . '</span>';
			case 'ok':
				return ' <span class="core-diet-db-tag core-diet-db-tag-ok">' . esc_html__( 'active', 'wpo-tweaks' ) . '</span>';
			case 'personal':
				return ' <span class="core-diet-db-tag core-diet-db-tag-warn">' . esc_html__( 'personal data', 'wpo-tweaks' ) . '</span>';
		}
		return '';
	}

	/**
	 * Who something seems to belong to, with its state.
	 *
	 * @param array  $owner Output of Core_Diet_Db_Inventory::owner_of().
	 * @param string $name  The option, table or role, for the roles one.
	 * @return string HTML.
	 */
	private static function owner_cell( $owner, $name = '' ) {
		switch ( $owner['kind'] ) {
			case Core_Diet_Db_Inventory::CORE:
				global $wpdb;
				if ( $wpdb->get_blog_prefix() . 'user_roles' === $name ) {
					return esc_html__( 'WordPress (the roles)', 'wpo-tweaks' );
				}
				return esc_html__( 'WordPress', 'wpo-tweaks' );
			case Core_Diet_Db_Inventory::UNKNOWN:
				return '<span class="core-diet-db-muted">' . esc_html__( 'unidentified', 'wpo-tweaks' ) . '</span>';
		}

		$label = '' !== $owner['name'] ? $owner['name'] : $owner['owner'];
		if ( ! empty( $owner['theme'] ) ) {
			/* translators: %s: theme name. */
			$label = sprintf( __( '%s (theme)', 'wpo-tweaks' ), $label );
		}
		$html = esc_html( $label );

		if ( Core_Diet_Db_Inventory::INACTIVE === $owner['kind'] ) {
			$html .= self::tag( 'off' );
		} elseif ( Core_Diet_Db_Inventory::ABSENT === $owner['kind'] ) {
			$html .= self::tag( 'gone' );
		} elseif ( Core_Diet_Db_Inventory::SHARED === $owner['kind'] ) {
			$html .= '<span class="core-diet-db-sub">' . esc_html__( 'shared by several plugins', 'wpo-tweaks' ) . '</span>';
		}
		return $html;
	}

	/**
	 * Where a result message of a card goes.
	 *
	 * @return string HTML.
	 */
	private static function out() {
		return '<p class="core-diet-db-out" role="status" hidden></p>';
	}

	/**
	 * A date and time, short: just the time if it is today.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private static function when( $timestamp ) {
		$time = wp_date( (string) get_option( 'time_format' ), $timestamp );
		if ( wp_date( 'Y-m-d', $timestamp ) === wp_date( 'Y-m-d' ) ) {
			return (string) $time;
		}
		return self::short_date( $timestamp ) . ' ' . $time;
	}

	/**
	 * Attribute that locks a button that deletes until there is a copy.
	 *
	 * @return string ' disabled' or ''.
	 */
	private static function lock() {
		return Core_Diet_Db_Backup::unlocked() ? '' : ' disabled';
	}

	/**
	 * Why the buttons that delete are locked.
	 *
	 * @return string
	 */
	private static function locked_text() {
		if ( ! Core_Diet_Db_Backup::can_download() ) {
			return __( 'On a network, only the network administrator can download a copy, so only they can delete anything here.', 'wpo-tweaks' );
		}
		return __( 'The buttons that delete stay locked until you download a copy, in “Backup before cleaning”, at the top.', 'wpo-tweaks' );
	}

	/**
	 * The notice a section with something to delete shows while locked.
	 *
	 * @return string HTML, or '' when unlocked.
	 */
	private static function locked_note() {
		if ( Core_Diet_Db_Backup::unlocked() ) {
			return '';
		}
		$html = '<p class="core-diet-option-notice core-diet-option-notice-warning core-diet-db-locked-note"><span class="dashicons dashicons-lock" aria-hidden="true"></span><span class="core-diet-option-notice-text">' . esc_html( self::locked_text() );
		if ( Core_Diet_Db_Backup::can_download() ) {
			$html .= ' <button type="button" class="button-link core-diet-db-go-backup">' . esc_html__( 'Go to the copy', 'wpo-tweaks' ) . '</button>';
		}
		return $html . '</span></p>';
	}

	/**
	 * Where the copy stands, under the download buttons.
	 *
	 * @return string HTML.
	 */
	private static function copy_state_html() {
		if ( ! Core_Diet_Db_Backup::can_download() ) {
			return '';
		}
		$state = Core_Diet_Db_Backup::copy_state();

		if ( $state['unlocked'] ) {
			/* translators: 1: time the copy was downloaded, 2: time the buttons lock again. */
			$text = sprintf( __( 'Copy downloaded at %1$s. The buttons that delete are unlocked until %2$s.', 'wpo-tweaks' ), self::when( $state['time'] ), self::when( $state['until'] ) );
			return '<p class="core-diet-db-copy-state core-diet-db-copy-ok"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html( $text ) . '</p>';
		}

		if ( ! $state['time'] ) {
			$text = __( 'No copy yet. The buttons that delete, further down, stay locked until you download one.', 'wpo-tweaks' );
		} elseif ( ! $state['covers'] ) {
			/* translators: %s: time the copy was downloaded. */
			$text = sprintf( __( 'The copy you downloaded at %s does not have every WordPress table, so the buttons that delete stay locked. Download the full copy, or check the WordPress ones in the copy by tables.', 'wpo-tweaks' ), self::when( $state['time'] ) );
		} else {
			/* translators: 1: time the copy was downloaded, 2: how long a copy unlocks, such as "2 hours". */
			$text = sprintf( __( 'Your last copy is from %1$s, more than %2$s ago. The buttons that delete stay locked until you download a new one.', 'wpo-tweaks' ), self::when( $state['time'] ), human_time_diff( 0, Core_Diet_Db_Backup::FRESH_FOR ) );
		}
		return '<p class="core-diet-db-copy-state"><span class="dashicons dashicons-lock" aria-hidden="true"></span> ' . esc_html( $text ) . '</p>';
	}

	/**
	 * Summary of the copy section.
	 *
	 * @return string
	 */
	private static function backup_summary() {
		$state = Core_Diet_Db_Backup::copy_state();
		if ( $state['unlocked'] ) {
			/* translators: %s: time the buttons lock again. */
			return sprintf( __( 'Copy downloaded: deleting is unlocked until %s', 'wpo-tweaks' ), self::when( $state['until'] ) );
		}
		return __( 'Deleting stays locked until you download one', 'wpo-tweaks' );
	}

	/**
	 * What a scan of a section that deletes sends back about the copy.
	 *
	 * @return array
	 */
	private static function copy_fill() {
		return array(
			'copy'        => self::copy_state_html(),
			'copySummary' => self::backup_summary(),
		);
	}

	/**
	 * The navigation and toolbar of a paginated list.
	 *
	 * @param string $search_label Accessible label of the search box, or '' for none.
	 * @param string $placeholder  Placeholder of the search box.
	 * @return string HTML.
	 */
	private static function paged_top( $search_label, $placeholder ) {
		$html = '';
		if ( '' !== $search_label ) {
			$html .= '<div class="core-diet-db-toolbar"><label><span class="screen-reader-text">' . esc_html( $search_label ) . '</span><input type="search" class="core-diet-db-search" placeholder="' . esc_attr( $placeholder ) . '"></label></div>';
		}
		return $html . '<div class="tablenav top"><div class="tablenav-pages"></div></div>';
	}

	/**
	 * The fold state saved by the current user.
	 *
	 * @return array Section => bool.
	 */
	private static function fold_state() {
		$saved = get_user_option( self::FOLD_OPTION );
		$out   = array();
		if ( is_array( $saved ) ) {
			foreach ( self::SECTIONS as $id ) {
				if ( isset( $saved[ $id ] ) ) {
					$out[ $id ] = (bool) $saved[ $id ];
				}
			}
		}
		return $out;
	}

	/**
	 * Open a section.
	 *
	 * @param string $id      Section id.
	 * @param string $title   Title.
	 * @param string $summary Text of the summary next to the title.
	 * @param array  $state   Saved fold state.
	 * @param string $badge   Optional badge next to the title, seen also when closed.
	 */
	private static function section_open( $id, $title, $summary, $state, $badge = '' ) {
		$saved = array_key_exists( $id, $state );
		$open  = $saved ? $state[ $id ] : in_array( $id, self::OPEN_BY_DEFAULT, true );
		$class = 'core-diet-db-sec' . ( $open ? '' : ' core-diet-db-closed' );
		?>
		<section class="<?php echo esc_attr( $class ); ?>" id="core-diet-db-sec-<?php echo esc_attr( $id ); ?>" data-section="<?php echo esc_attr( $id ); ?>" data-saved="<?php echo $saved ? '1' : '0'; ?>">
			<div class="core-diet-section-header core-diet-db-sec-head">
				<h2 class="core-diet-section-title">
					<button type="button" class="core-diet-db-sec-toggle" aria-expanded="<?php echo $open ? 'true' : 'false'; ?>" aria-controls="core-diet-db-body-<?php echo esc_attr( $id ); ?>">
						<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span><?php echo esc_html( $title ); ?>
					</button>
				</h2>
				<?php
				if ( '' !== $badge ) {
					echo wp_kses( self::badge( $badge ), array( 'span' => array( 'class' => true ) ) );
				}
				?>
				<span class="core-diet-db-sec-sum" aria-live="polite"><?php echo esc_html( $summary ); ?></span>
			</div>
			<div class="core-diet-db-sec-body" id="core-diet-db-body-<?php echo esc_attr( $id ); ?>">
		<?php
	}

	/**
	 * Close a section.
	 */
	private static function section_close() {
		echo '</div></section>';
	}

	/**
	 * Placeholder that a scan fills.
	 *
	 * @param string $id Section id.
	 */
	private static function scan_target( $id ) {
		echo '<div class="core-diet-db-scan" data-scan="' . esc_attr( $id ) . '"><p class="core-diet-db-loading"><span class="spinner is-active" aria-hidden="true"></span>' . esc_html__( 'Counting…', 'wpo-tweaks' ) . '</p></div>';
	}

	/*
	 * ---------------------------------------------------------------------
	 * The tab
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Draw the tab.
	 */
	public static function render_tab() {
		$state = self::fold_state();
		?>
		<div class="core-diet-db" id="core-diet-db">
		<p class="core-diet-tab-description"><?php esc_html_e( 'See what builds up in the database and clean only what you choose. Before anything is deleted you see how much there is and, for the delicate parts, exactly what it is. Nothing is deleted on its own, except what you schedule at the end of this tab.', 'wpo-tweaks' ); ?></p>
		<p class="core-diet-db-secs-all">
			<span class="core-diet-db-small"><?php esc_html_e( 'Sections with nothing pending start closed; after that, they stay as you leave them.', 'wpo-tweaks' ); ?></span>
			<button type="button" class="button-link core-diet-db-all" data-open="1"><?php esc_html_e( 'Open all', 'wpo-tweaks' ); ?></button> ·
			<button type="button" class="button-link core-diet-db-all" data-open="0"><?php esc_html_e( 'Close all', 'wpo-tweaks' ); ?></button>
		</p>
		<p class="core-diet-option-notice core-diet-option-notice-inactive core-diet-tab-note">
			<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
			<span class="core-diet-option-notice-text"><strong><?php esc_html_e( 'Note:', 'wpo-tweaks' ); ?></strong> <?php esc_html_e( 'what is deleted here does not go to the trash and WordPress cannot undo it. That is why each cleanup says what is lost, and why nothing can be deleted until you download a copy, in the first section. The roles and settings you delete can also be recovered for 30 days.', 'wpo-tweaks' ); ?></span>
		</p>
		<?php
		self::section_open( 'backup', __( 'Backup before cleaning', 'wpo-tweaks' ), self::backup_summary(), $state, 'required' );
		self::render_backup();
		self::section_close();

		self::section_open( 'weight', __( 'Where the weight is', 'wpo-tweaks' ), __( 'Counting…', 'wpo-tweaks' ), $state );
		echo '<p class="core-diet-option-desc core-diet-db-lead">' . esc_html__( 'What takes up room in your database and what is read on every visit. The only change made in this section deletes nothing and is undone with one click, so it needs no copy.', 'wpo-tweaks' ) . '</p>';
		self::scan_target( 'weight' );
		self::section_close();

		self::section_open( 'core', __( 'What WordPress already cleans on its own', 'wpo-tweaks' ), __( 'Counting…', 'wpo-tweaks' ), $state );
		echo '<p class="core-diet-option-desc core-diet-db-lead">' . esc_html__( 'WordPress takes care of this without any plugin. It is here so you know it is covered and why these figures are usually small. A button is only needed if you want to bring it forward.', 'wpo-tweaks' ) . '</p>';
		self::scan_target( 'core' );
		self::section_close();

		self::section_open( 'safe', __( 'What WordPress never cleans', 'wpo-tweaks' ), __( 'Counting…', 'wpo-tweaks' ), $state );
		echo '<p class="core-diet-option-desc core-diet-db-lead">' . esc_html__( 'This grows without limit if nobody deletes it. The four cleanups are safe: nothing the site uses is lost, and each one says what it leaves out on purpose.', 'wpo-tweaks' ) . '</p>';
		self::scan_target( 'safe' );
		self::section_close();

		self::section_open( 'review', __( 'For you to decide, one by one', 'wpo-tweaks' ), __( 'Counting…', 'wpo-tweaks' ), $state );
		echo '<p class="core-diet-option-desc core-diet-db-lead">' . esc_html__( 'WordPress does not record which plugin created each role or setting. DietPress works it out from the name and the capabilities, and shows you why, but it can be wrong. That is why nothing is checked in advance, there is no “delete all”, and what you delete here can be recovered for 30 days.', 'wpo-tweaks' ) . '</p>';
		self::scan_target( 'review' );
		self::section_close();

		$settings = Core_Diet_Db::get_settings();
		self::section_open( 'schedule', __( 'Scheduled cleanups', 'wpo-tweaks' ), self::schedule_summary( $settings ), $state );
		self::render_schedule( $settings );
		self::section_close();
		?>
		</div>
		<?php
	}

	/*
	 * ---------------------------------------------------------------------
	 * Weight: autoload and tables
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Section "Where the weight is".
	 *
	 * @return array { html, summary, pending, fill }
	 */
	private static function scan_weight() {
		$report = Core_Diet_Db_Autoload::report();
		$list   = Core_Diet_Db_Autoload::get_list();
		$limit  = $report['health']['limit'];
		$warns  = $report['health']['warns'] && $report['total'] > $limit;
		$off    = $report['groups']['off'];
		$tables = Core_Diet_Db_Inventory::site_tables();
		$total  = 0;
		foreach ( $tables as $table ) {
			$total += $table['bytes'];
		}

		$html = '';
		$html .= '<div class="core-diet-cards-grid">';

		// The autoload card.
		$html .= '<div class="core-diet-option-card core-diet-option-card-wide" data-card="autoload">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'What loads on every visit', 'wpo-tweaks' ) . '</span></div>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'On every page WordPress reads the settings marked to load always (autoload), whether it needs them or not. The more there are, the more work on each visit.', 'wpo-tweaks' );
		if ( $report['health']['warns'] ) {
			/* translators: %s: size, such as "800 KB". */
			$html .= ' ' . esc_html( sprintf( __( 'Site Health warns from %s.', 'wpo-tweaks' ), self::size( $limit ) ) );
		}
		$html .= '</p>';

		$scale = max( $limit * 1.5, $report['total'] * 1.05 );
		$width = min( 100, round( $report['total'] / $scale * 100, 1 ) );
		$mark  = round( $limit / $scale * 100, 1 );
		$html .= '<div class="core-diet-db-bar" aria-hidden="true"><span class="' . ( $warns ? 'core-diet-db-bar-over' : '' ) . '" style="width:' . esc_attr( (string) $width ) . '%"></span>';
		if ( $report['health']['warns'] ) {
			$html .= '<i class="core-diet-db-bar-limit" style="left:' . esc_attr( (string) $mark ) . '%"></i><b class="core-diet-db-bar-label" style="left:' . esc_attr( (string) $mark ) . '%">' . esc_html( self::size( $limit ) ) . '</b>';
		}
		$html .= '</div>';
		$html .= '<p class="core-diet-db-count">';
		/* translators: 1: size, 2: number of settings. */
		$html .= sprintf( esc_html__( '%1$s in %2$s settings', 'wpo-tweaks' ), '<strong>' . esc_html( self::size( $report['total'] ) ) . '</strong>', esc_html( self::num( $report['count'] ) ) );
		$html .= '</p>';

		if ( $warns ) {
			$after = $report['total'] - $off['bytes'];
			$html .= '<p class="core-diet-option-notice core-diet-option-notice-warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span class="core-diet-option-notice-text">';
			$html .= esc_html__( 'Site Health is warning you: “Autoloaded options could affect performance”.', 'wpo-tweaks' );
			if ( $off['bytes'] > 0 && $after <= $limit ) {
				$html .= ' ';
				/* translators: %s: size, such as "510 KB". */
				$html .= sprintf( esc_html__( 'With the first button below you would go down to %s and the warning would stop.', 'wpo-tweaks' ), '<strong>' . esc_html( self::size( $after ) ) . '</strong>' );
			} elseif ( $off['bytes'] > 0 ) {
				$html .= ' ';
				/* translators: %s: size, such as "510 KB". */
				$html .= sprintf( esc_html__( 'The first button below takes %s off.', 'wpo-tweaks' ), '<strong>' . esc_html( self::size( $off['bytes'] ) ) . '</strong>' );
			}
			$html .= '</span></p>';
		} elseif ( $report['health']['warns'] ) {
			$html .= '<p class="core-diet-option-notice core-diet-option-notice-inactive"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="core-diet-option-notice-text">';
			$html .= esc_html__( 'Below the limit: Site Health does not warn.', 'wpo-tweaks' );
			if ( $off['bytes'] > 0 ) {
				$html .= ' ';
				/* translators: %s: size, such as "167 KB". */
				$html .= esc_html( sprintf( __( 'Even so, %s of it belongs to plugins that are not in use.', 'wpo-tweaks' ), self::size( $off['bytes'] ) ) );
			}
			$html .= '</span></p>';
		}

		// Whose they are.
		$inactive = array(
			'count' => 0,
			'bytes' => 0,
		);
		$absent   = $inactive;
		foreach ( $report['owners'] as $owner ) {
			$key                = Core_Diet_Db_Inventory::ABSENT === $owner['kind'] ? 'absent' : 'inactive';
			${$key}['count'] += $owner['count'];
			${$key}['bytes'] += $owner['bytes'];
		}
		$html .= '<table class="widefat striped core-diet-db-table core-diet-db-origin"><thead><tr><th>' . esc_html__( 'Whose they are', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Settings', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'What you can do', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
		$safe_action = esc_html__( 'Stop loading them, in 1 below', 'wpo-tweaks' ) . ' ' . self::badge( 'safe' );
		if ( $inactive['count'] ) {
			$html .= '<tr class="core-diet-db-hl"><td>' . esc_html__( 'Deactivated plugins and themes', 'wpo-tweaks' ) . '</td><td class="num">' . esc_html( self::num( $inactive['count'] ) ) . '</td><td class="num">' . esc_html( self::size( $inactive['bytes'] ) ) . '</td><td>' . $safe_action . '</td></tr>';
		}
		if ( $absent['count'] ) {
			$html .= '<tr class="core-diet-db-hl"><td>' . esc_html__( 'Plugins and themes that are gone', 'wpo-tweaks' ) . '</td><td class="num">' . esc_html( self::num( $absent['count'] ) ) . '</td><td class="num">' . esc_html( self::size( $absent['bytes'] ) ) . '</td><td>' . $safe_action . '</td></tr>';
		}
		$groups = $report['groups'];
		$html .= '<tr><td>' . esc_html__( 'Active plugins and theme', 'wpo-tweaks' ) . '</td><td class="num">' . esc_html( self::num( $groups['active']['count'] ) ) . '</td><td class="num">' . esc_html( self::size( $groups['active']['bytes'] ) ) . '</td><td>' . esc_html__( 'Choose one by one, in 2 below', 'wpo-tweaks' ) . ' ' . self::badge( 'moderate' ) . '</td></tr>';
		if ( $groups['shared']['count'] + $groups['unknown']['count'] ) {
			$html .= '<tr><td>' . esc_html__( 'Shared by several plugins, or unidentified', 'wpo-tweaks' ) . '</td><td class="num">' . esc_html( self::num( $groups['shared']['count'] + $groups['unknown']['count'] ) ) . '</td><td class="num">' . esc_html( self::size( $groups['shared']['bytes'] + $groups['unknown']['bytes'] ) ) . '</td><td class="core-diet-db-muted">' . esc_html__( 'Nothing: it is not clear whose they are', 'wpo-tweaks' ) . '</td></tr>';
		}
		$html .= '<tr><td>' . esc_html__( 'WordPress', 'wpo-tweaks' ) . '</td><td class="num">' . esc_html( self::num( $groups['core']['count'] ) ) . '</td><td class="num">' . esc_html( self::size( $groups['core']['bytes'] ) ) . '</td><td class="core-diet-db-muted">' . esc_html__( 'Nothing: it uses them on every page', 'wpo-tweaks' ) . '</td></tr>';
		$html .= '</tbody></table>';

		// 1. Not in use.
		$html .= '<div class="core-diet-db-block" data-card="autoload-off">';
		$html .= '<h3 class="core-diet-db-h">' . esc_html__( '1. From deactivated plugins and those that are gone', 'wpo-tweaks' ) . ' ' . self::badge( 'safe' ) . '</h3>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'While a plugin is deactivated it does not use its settings, so loading them on every visit is wasted work. Nothing is deleted: if you activate it again, it finds them where they were.', 'wpo-tweaks' ) . '</p>';
		if ( $report['owners'] ) {
			$html .= '<p class="core-diet-option-desc core-diet-db-small">' . esc_html__( 'All are checked: uncheck any you want to leave as it is.', 'wpo-tweaks' ) . '</p>';
			$html .= '<div class="core-diet-db-paged" data-per-page="' . esc_attr( (string) self::PER_PAGE ) . '">';
			$html .= '<div class="core-diet-db-toolbar">';
			if ( count( $report['owners'] ) > self::PER_PAGE ) {
				$html .= '<label><span class="screen-reader-text">' . esc_html__( 'Search plugin', 'wpo-tweaks' ) . '</span><input type="search" class="core-diet-db-search" placeholder="' . esc_attr__( 'Search plugin', 'wpo-tweaks' ) . '"></label>';
			}
			$html .= '<button type="button" class="button-link core-diet-db-mark" data-group="all">' . esc_html__( 'Check all', 'wpo-tweaks' ) . '</button> · ';
			$html .= '<button type="button" class="button-link core-diet-db-mark" data-group="none">' . esc_html__( 'Uncheck', 'wpo-tweaks' ) . '</button>';
			$html .= '<span class="core-diet-db-picked" aria-live="polite"></span>';
			$html .= '</div>';
			$html .= '<div class="tablenav top"><div class="tablenav-pages"></div></div>';
			$html .= '<table class="widefat striped core-diet-db-table core-diet-db-paged-table"><thead><tr><td class="check-column"><input type="checkbox" class="core-diet-db-cb-page" aria-label="' . esc_attr__( 'Check the ones on this page', 'wpo-tweaks' ) . '"></td><th>' . esc_html__( 'Plugin', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Status', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Settings', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
			foreach ( $report['owners'] as $slug => $owner ) {
				$label = $owner['theme'] ? sprintf( /* translators: %s: theme name. */ __( '%s (theme)', 'wpo-tweaks' ), $owner['name'] ) : $owner['name'];
				$html .= '<tr data-bytes="' . esc_attr( (string) $owner['bytes'] ) . '" data-search="' . esc_attr( strtolower( $label . ' ' . $slug ) ) . '"><th scope="row" class="check-column"><input type="checkbox" class="core-diet-db-pick" value="' . esc_attr( (string) $slug ) . '" aria-label="' . esc_attr( $label ) . '" checked></th>';
				$html .= '<td>' . esc_html( $label ) . '</td><td>' . ( Core_Diet_Db_Inventory::ABSENT === $owner['kind'] ? self::tag( 'gone' ) : self::tag( 'off' ) ) . '</td><td class="num">' . esc_html( self::num( $owner['count'] ) ) . '</td><td class="num">' . esc_html( self::size( $owner['bytes'] ) ) . '</td></tr>';
			}
			$html .= '</tbody></table><div class="tablenav bottom"><div class="tablenav-pages"></div></div></div>';
			$html .= '<p class="core-diet-db-card-actions"><button type="button" class="button button-primary" data-db-action="autoload" data-op="off_owners" data-picks="1">' . esc_html__( 'Stop loading the checked ones', 'wpo-tweaks' ) . '</button></p>';
		} else {
			$html .= '<p class="core-diet-db-muted">' . esc_html__( 'Nothing to stop loading: no plugin or theme that is not in use loads anything on every visit.', 'wpo-tweaks' ) . '</p>';
		}
		$html .= self::out();
		$html .= '</div>';

		// 2. Active, one by one.
		$html .= '<div class="core-diet-db-block" data-card="autoload-on">';
		$html .= '<h3 class="core-diet-db-h">' . esc_html__( '2. From active plugins and theme, one by one', 'wpo-tweaks' ) . ' ' . self::badge( 'moderate' ) . '</h3>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'Here the plugin does use its settings. If you stop loading them it will still read them, but with one more query on each page where it uses them. It pays off with a large setting used only in the dashboard or now and then; if it is used on every page, you gain next to nothing. That is why nothing is checked, and why only those over 10 KB are listed.', 'wpo-tweaks' ) . '</p>';
		if ( $report['heavy'] ) {
			$html .= '<p class="core-diet-option-desc core-diet-db-small">' . esc_html__( 'What you choose here stays that way even if you deactivate the plugin and activate it again: you undo it in “No longer loaded on every visit”. Very few plugins look straight at the list of loaded settings and would stop seeing theirs; if you notice anything odd, give it back there.', 'wpo-tweaks' ) . '</p>';
			$html .= '<table class="widefat striped core-diet-db-table"><thead><tr><td class="check-column"></td><th>' . esc_html__( 'Setting', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Whose it seems', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
			foreach ( $report['heavy'] as $row ) {
				$html .= '<tr><th scope="row" class="check-column"><input type="checkbox" class="core-diet-db-pick" value="' . esc_attr( $row['option'] ) . '" aria-label="' . esc_attr( $row['option'] ) . '"></th><td><code>' . esc_html( $row['option'] ) . '</code></td><td>' . self::owner_cell( $row['owner'], $row['option'] ) . '</td><td class="num">' . esc_html( self::size( $row['bytes'] ) ) . '</td></tr>';
			}
			$html .= '</tbody></table>';
			$html .= '<p class="core-diet-db-card-actions"><button type="button" class="button" data-db-action="autoload" data-op="off_chosen" data-picks="1">' . esc_html__( 'Stop loading the checked ones', 'wpo-tweaks' ) . '</button></p>';
		} elseif ( $report['large'] ) {
			/* translators: 1: setting name, 2: plugin or theme name, 3: size, such as "7 KB". */
			$html .= '<p class="core-diet-db-muted">' . esc_html( sprintf( __( 'Nothing worth it on this site: no setting of an active plugin or theme reaches 10 KB. The largest is %1$s, of %2$s, with %3$s.', 'wpo-tweaks' ), $report['large']['option'], $report['large']['owner']['name'], self::size( $report['large']['bytes'] ) ) ) . '</p>';
		} else {
			$html .= '<p class="core-diet-db-muted">' . esc_html__( 'Nothing: no active plugin or theme loads settings on every visit.', 'wpo-tweaks' ) . '</p>';
		}
		$html .= self::out();
		$html .= '</div>';

		// 3. WordPress.
		$html .= '<div class="core-diet-db-block"><h3 class="core-diet-db-h">' . esc_html__( '3. From WordPress: never', 'wpo-tweaks' ) . '</h3>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'The site addresses, scheduled tasks, roles, widgets… WordPress uses them on every page: taking their autoload away would only add queries. They are not in any list.', 'wpo-tweaks' ) . '</p></div>';

		// Coming back.
		$html .= '<div class="core-diet-db-block"><h3 class="core-diet-db-h">' . esc_html__( 'If you activate a plugin again', 'wpo-tweaks' ) . '</h3>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'DietPress gives it its autoload back at that very moment, without you having to remember, so the plugin does not make an extra query on every visit. The Plugins screen then says so, with a line like this one:', 'wpo-tweaks' ) . '</p>';
		$html .= '<div class="core-diet-db-preview"><span class="core-diet-db-preview-tag">' . esc_html__( 'Preview, Plugins screen', 'wpo-tweaks' ) . '</span><div class="notice notice-info inline"><p><strong>' . esc_html__( 'DietPress:', 'wpo-tweaks' ) . '</strong> ';
		$example = $report['owners'] ? reset( $report['owners'] ) : null;
		$html .= esc_html(
			sprintf(
				/* translators: 1: plugin or theme name, 2: number of settings, 3: date, such as "December 15". */
				_n(
					'%1$s loads its %2$s setting on every visit again, as it did before you stopped loading it on %3$s.',
					'%1$s loads its %2$s settings on every visit again, as it did before you stopped loading them on %3$s.',
					$example ? $example['count'] : 6,
					'wpo-tweaks'
				),
				$example ? $example['name'] : 'Yoast SEO',
				self::num( $example ? $example['count'] : 6 ),
				self::short_date( time() )
			)
		);
		$html .= '</p></div></div></div>';

		// No longer loaded.
		$html .= '<div class="core-diet-db-block" data-card="autoload-undo"><h3 class="core-diet-db-h">' . esc_html__( 'No longer loaded on every visit', 'wpo-tweaks' ) . '</h3>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'Everything you have stopped loading, by plugin. Give it back whenever you want, with no time limit: nothing was deleted, so nothing expires.', 'wpo-tweaks' ) . '</p>';
		$by_owner = array();
		foreach ( $list as $option => $entry ) {
			$key = isset( $entry['owner'] ) ? (string) $entry['owner'] : '';
			if ( ! isset( $by_owner[ $key ] ) ) {
				$by_owner[ $key ] = array(
					'label' => isset( $entry['label'] ) ? (string) $entry['label'] : $key,
					'names' => array(),
					'bytes' => 0,
					'since' => 0,
				);
			}
			$by_owner[ $key ]['names'][] = (string) $option;
			$by_owner[ $key ]['bytes']  += isset( $entry['bytes'] ) ? (int) $entry['bytes'] : 0;
			$by_owner[ $key ]['since']   = max( $by_owner[ $key ]['since'], isset( $entry['since'] ) ? (int) $entry['since'] : 0 );
		}
		if ( $by_owner ) {
			$html .= '<div class="core-diet-db-paged" data-per-page="' . esc_attr( (string) self::PER_PAGE ) . '">' . self::paged_top( count( $by_owner ) > self::PER_PAGE ? __( 'Search', 'wpo-tweaks' ) : '', __( 'Search plugin or setting', 'wpo-tweaks' ) );
			$html .= '<table class="widefat striped core-diet-db-table core-diet-db-paged-table"><thead><tr><th>' . esc_html__( 'Plugin', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Settings', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Since', 'wpo-tweaks' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $by_owner as $owner => $row ) {
				$in_use = Core_Diet_Db_Inventory::owner_in_use( $owner );
				$state  = $in_use ? self::tag( 'ok' ) : ( Core_Diet_Db_Inventory::owner_installed( $owner ) ? self::tag( 'off' ) : self::tag( 'gone' ) );
				$sub    = 1 === count( $row['names'] ) ? '<span class="core-diet-db-sub"><code>' . esc_html( $row['names'][0] ) . '</code></span>' : '';
				$html .= '<tr data-search="' . esc_attr( strtolower( $row['label'] . ' ' . implode( ' ', $row['names'] ) ) ) . '"><td>' . esc_html( $row['label'] ) . $state . $sub . '</td><td class="num">' . esc_html( self::num( count( $row['names'] ) ) ) . '</td><td class="num">' . esc_html( self::size( $row['bytes'] ) ) . '</td><td>' . esc_html( self::short_date( $row['since'] ) ) . '</td><td class="num"><button type="button" class="button button-small" data-db-action="autoload" data-op="restore_owner" data-key="' . esc_attr( $owner ) . '">' . esc_html__( 'Load again', 'wpo-tweaks' ) . '</button></td></tr>';
			}
			$html .= '</tbody></table><div class="tablenav bottom"><div class="tablenav-pages"></div></div></div>';
			$html .= '<p><button type="button" class="button" data-db-action="autoload" data-op="restore_all">' . esc_html__( 'Load all again', 'wpo-tweaks' ) . '</button></p>';
		} else {
			$html .= '<p class="core-diet-db-muted">' . esc_html__( 'Nothing yet.', 'wpo-tweaks' ) . '</p>';
		}
		$html .= self::out();
		$html .= '</div>';

		// The ten largest.
		$html .= '<details class="core-diet-db-details"><summary>' . esc_html__( 'The ten largest settings that load on every visit, and what can be done with each', 'wpo-tweaks' ) . '</summary>';
		$html .= '<p class="core-diet-option-desc core-diet-db-small">' . esc_html__( 'For reference: what can be done is done in 1 and 2, above, with their rules. Most of the largest belong to WordPress or are shared, and those stay.', 'wpo-tweaks' ) . '</p>';
		$html .= '<table class="widefat striped core-diet-db-table"><thead><tr><th>' . esc_html__( 'Setting', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Whose it seems', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'What can be done', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
		foreach ( $report['top'] as $row ) {
			$html .= '<tr><td><code>' . esc_html( $row['option'] ) . '</code></td><td>' . self::owner_cell( $row['owner'], $row['option'] ) . '</td><td class="num">' . esc_html( self::size( $row['bytes'] ) ) . '</td><td>' . self::top_action( $row ) . '</td></tr>';
		}
		$html .= '</tbody></table></details>';
		$html .= '</div>';

		// The tables card.
		$html .= self::tables_card( $tables, $total );
		$html .= '</div>';

		if ( $warns ) {
			/* translators: %s: size, such as "1,120 KB". */
			$summary = sprintf( __( '%s on every visit: Site Health warns', 'wpo-tweaks' ), self::size( $report['total'] ) );
		} elseif ( $off['bytes'] > 0 ) {
			/* translators: 1: size loaded on every visit, 2: size of it from plugins not in use. */
			$summary = sprintf( __( '%1$s on every visit, %2$s from plugins not in use', 'wpo-tweaks' ), self::size( $report['total'] ), self::size( $off['bytes'] ) );
		} else {
			/* translators: %s: size, such as "336 KB". */
			$summary = sprintf( __( '%s on every visit', 'wpo-tweaks' ), self::size( $report['total'] ) );
		}

		return array(
			'html'    => $html,
			'summary' => $summary,
			'pending' => $warns || $off['bytes'] > 0,
			'fill'    => array(
				'picker' => self::picker_rows( $tables ),
				/* translators: 1: size, 2: number of tables. */
				'hint'   => sprintf( __( '%1$s in %2$s tables', 'wpo-tweaks' ), self::size( $total ), self::num( count( $tables ) ) ),
			),
		);
	}

	/**
	 * What can be done with one of the largest settings, by whose it is.
	 *
	 * @param array $row Row of the report's top list.
	 * @return string HTML.
	 */
	private static function top_action( $row ) {
		switch ( $row['owner']['kind'] ) {
			case Core_Diet_Db_Inventory::CORE:
				return '<span class="core-diet-db-muted">' . esc_html__( 'Nothing: WordPress uses it on every page', 'wpo-tweaks' ) . '</span>';
			case Core_Diet_Db_Inventory::INACTIVE:
			case Core_Diet_Db_Inventory::ABSENT:
				return esc_html__( 'Stop loading it, in 1', 'wpo-tweaks' );
			case Core_Diet_Db_Inventory::ACTIVE:
				return $row['bytes'] >= Core_Diet_Db_Autoload::MIN_ACTIVE_BYTES
					? esc_html__( 'Choose it, in 2', 'wpo-tweaks' )
					: '<span class="core-diet-db-muted">' . esc_html__( 'Nothing: too small to be worth it', 'wpo-tweaks' ) . '</span>';
		}
		return '<span class="core-diet-db-muted">' . esc_html__( 'Nothing: it is not clear whose it is', 'wpo-tweaks' ) . '</span>';
	}

	/**
	 * The largest tables, and what can be optimized.
	 *
	 * @param array[] $tables This site's tables.
	 * @param int     $total  Their size.
	 * @return string HTML.
	 */
	private static function tables_card( $tables, $total ) {
		usort(
			$tables,
			static function ( $a, $b ) {
				return $b['bytes'] - $a['bytes'];
			}
		);
		$optimize = Core_Diet_Db_Cleanup::optimize_report( $tables );

		$html  = '<div class="core-diet-option-card core-diet-option-card-wide" data-card="tables">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'The largest tables', 'wpo-tweaks' ) . '</span></div>';
		/* translators: 1: number of tables, 2: their size. */
		$html .= '<p class="core-diet-db-count">' . sprintf( esc_html__( '%1$s tables · %2$s', 'wpo-tweaks' ), '<strong>' . esc_html( self::num( count( $tables ) ) ) . '</strong>', esc_html( self::size( $total ) ) ) . '</p>';
		$html .= '<table class="widefat striped core-diet-db-table"><thead><tr><th>' . esc_html__( 'Table', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Whose it seems', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $tables, 0, 10 ) as $table ) {
			$owner = Core_Diet_Db_Inventory::owner_of( $table['short'], 'tables' );
			$html .= '<tr><td><code>' . esc_html( $table['name'] ) . '</code></td><td>' . self::owner_cell( $owner ) . '</td><td class="num">' . esc_html( self::size( $table['bytes'] ) ) . '</td></tr>';
		}
		$html .= '</tbody></table>';

		if ( $optimize['myisam'] ) {
			$count = count( $optimize['myisam'] );
			$html .= '<p class="core-diet-option-notice core-diet-option-notice-inactive"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="core-diet-option-notice-text">';
			/* translators: 1: number of tables, 2: size. */
			$html .= esc_html( sprintf( _n( '%1$s table uses MyISAM and has %2$s of unused room.', '%1$s tables use MyISAM and have %2$s of unused room.', $count, 'wpo-tweaks' ), self::num( $count ), self::size( $optimize['free'] ) ) );
			/* translators: %s: number of tables. */
			$html .= ' <button type="button" class="button button-small" data-db-action="run" data-task="optimize">' . esc_html( 1 === $count ? __( 'Optimize that one', 'wpo-tweaks' ) : sprintf( _n( 'Optimize those %s', 'Optimize those %s', $count, 'wpo-tweaks' ), self::num( $count ) ) ) . '</button>';
			if ( $optimize['innodb'] ) {
				/* translators: %s: number of tables. */
				$html .= ' ' . esc_html( sprintf( _n( 'The other %s uses InnoDB, which does not need it.', 'The other %s use InnoDB, which does not need it.', $optimize['innodb'], 'wpo-tweaks' ), self::num( $optimize['innodb'] ) ) );
			}
			$html .= '</span></p>' . self::out();
		} elseif ( $optimize['innodb'] === count( $tables ) ) {
			$html .= '<p class="core-diet-option-notice core-diet-option-notice-inactive"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="core-diet-option-notice-text">' . esc_html__( 'All your tables use InnoDB. InnoDB reuses the room left by deleted rows on its own: “optimizing” them does not make them faster, hardly ever shrinks them and locks each table while it is rebuilt. That is why there is no optimize button here.', 'wpo-tweaks' ) . '</span></p>';
		} else {
			$html .= '<p class="core-diet-option-notice core-diet-option-notice-inactive"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="core-diet-option-notice-text">' . esc_html__( 'No table has room worth giving back. InnoDB reuses the room left by deleted rows on its own, so it is never offered here.', 'wpo-tweaks' ) . '</span></p>';
		}

		if ( Core_Diet_Db_Backup::can_download() ) {
			/* translators: %s: number of tables. */
			$html .= '<p class="core-diet-option-desc core-diet-db-small"><button type="button" class="button-link core-diet-db-open-picker">' . esc_html( sprintf( __( 'See the %s tables', 'wpo-tweaks' ), self::num( count( $tables ) ) ) ) . '</button>, ' . esc_html__( 'in the copy by tables.', 'wpo-tweaks' ) . '</p>';
		}
		$html .= '<p class="core-diet-option-desc core-diet-db-small">' . esc_html__( 'Tables of plugins that are gone are not deleted from here. If you want to remove them, download them first in the copy by tables.', 'wpo-tweaks' ) . '</p>';
		$html .= '</div>';

		return $html;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Backup
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Section "Backup before cleaning", drawn with the page; its list of
	 * tables arrives with the weight scan.
	 */
	private static function render_backup() {
		?>
		<div class="core-diet-cards-grid">
			<div class="core-diet-option-card core-diet-option-card-wide" data-card="backup">
				<div class="core-diet-option-header">
					<span class="core-diet-option-label"><?php esc_html_e( 'Download a copy of the database', 'wpo-tweaks' ); ?></span>
				</div>
				<p class="core-diet-option-desc"><?php esc_html_e( 'Nothing on this tab can be deleted until you download one: it is the only way back if you delete something you needed. A compressed .sql file is downloaded to your computer, and DietPress keeps no copy on the server.', 'wpo-tweaks' ); ?></p>
				<p class="core-diet-option-desc"><?php esc_html_e( 'The full copy has every table, plugin tables included. The copy by tables has only those you check, and it unlocks deleting if you check all the WordPress ones, which are enough to undo any cleanup of this tab. On a large site it is the lighter way.', 'wpo-tweaks' ); ?></p>
				<?php if ( Core_Diet_Db_Backup::can_download() ) : ?>
					<p class="core-diet-db-actions">
						<button type="button" class="button button-primary" data-db-backup="full"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Download full copy', 'wpo-tweaks' ); ?></button>
						<button type="button" class="button core-diet-db-open-picker" aria-expanded="false" aria-controls="core-diet-db-picker"><span class="dashicons dashicons-list-view" aria-hidden="true"></span> <?php esc_html_e( 'Choose tables…', 'wpo-tweaks' ); ?></button>
						<span class="core-diet-db-hint" data-fill="hint"></span>
					</p>
					<div data-fill="copy">
						<?php
						echo wp_kses(
							self::copy_state_html(),
							array(
								'p'    => array( 'class' => true ),
								'span' => array(
									'class'       => true,
									'aria-hidden' => true,
								),
							)
						);
						?>
					</div>
					<p class="core-diet-db-out" role="status" hidden></p>
					<div id="core-diet-db-picker" class="core-diet-db-picker" hidden>
						<p class="core-diet-db-small"><?php esc_html_e( 'Check the ones you want to copy. With all the WordPress ones checked, the copy unlocks deleting.', 'wpo-tweaks' ); ?></p>
						<div data-fill="picker"><p class="core-diet-db-loading"><span class="spinner is-active" aria-hidden="true"></span><?php esc_html_e( 'Counting…', 'wpo-tweaks' ); ?></p></div>
						<p><button type="button" class="button" data-db-backup="tables"><?php esc_html_e( 'Download the checked ones', 'wpo-tweaks' ); ?></button></p>
					</div>
				<?php else : ?>
					<p class="core-diet-option-notice core-diet-option-notice-inactive"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="core-diet-option-notice-text"><?php esc_html_e( 'On a network, only the network administrator can download a copy: it carries the users of every site. That is also why only they can delete anything on this tab.', 'wpo-tweaks' ); ?></span></p>
				<?php endif; ?>
				<p class="core-diet-option-notice core-diet-option-notice-warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span class="core-diet-option-notice-text"><strong><?php esc_html_e( 'DietPress downloads copies, it does not restore them.', 'wpo-tweaks' ); ?></strong> <?php esc_html_e( 'If something goes wrong, restore the copy with your host’s tools: its backups panel, phpMyAdmin or its database manager.', 'wpo-tweaks' ); ?></span></p>
				<p class="core-diet-option-notice core-diet-option-notice-warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span class="core-diet-option-notice-text"><strong><?php esc_html_e( 'Restoring does not undo only the cleanup.', 'wpo-tweaks' ); ?></strong> <?php esc_html_e( 'It puts each table back exactly as it was when you downloaded it, so whatever was published, commented, sold or configured after that is lost too.', 'wpo-tweaks' ); ?> <?php echo esc_html( sprintf( /* translators: %s: how long a copy unlocks, such as "2 hours". */ __( 'That is why a copy unlocks deleting for %s only.', 'wpo-tweaks' ), human_time_diff( 0, Core_Diet_Db_Backup::FRESH_FOR ) ) ); ?></span></p>
				<p class="core-diet-option-notice core-diet-option-notice-warning"><span class="dashicons dashicons-lock" aria-hidden="true"></span><span class="core-diet-option-notice-text"><strong><?php esc_html_e( 'The full copy has personal data:', 'wpo-tweaks' ); ?></strong> <?php esc_html_e( 'the users table, with their encrypted passwords and their emails, and the orders if you have a shop. Keep it out of shared folders and delete it when you no longer need it.', 'wpo-tweaks' ); ?></span></p>
				<p class="core-diet-option-desc core-diet-db-small"><?php esc_html_e( 'If your host makes daily backups, you can also go back to last night’s from its panel.', 'wpo-tweaks' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * The table picker of the copy.
	 *
	 * @param array[] $tables Tables that can go into a copy.
	 * @return string HTML.
	 */
	private static function picker_rows( $tables ) {
		if ( ! Core_Diet_Db_Backup::can_download() ) {
			return '';
		}
		$tables = Core_Diet_Db_Backup::tables();
		usort(
			$tables,
			static function ( $a, $b ) {
				return $b['bytes'] - $a['bytes'];
			}
		);
		$core = 0;
		foreach ( $tables as $table ) {
			$core += $table['core'] ? 1 : 0;
		}

		$html  = '<div class="core-diet-db-paged" data-per-page="' . esc_attr( (string) self::PER_PAGE ) . '">';
		$html .= '<div class="core-diet-db-toolbar">';
		$html .= '<label><span class="screen-reader-text">' . esc_html__( 'Search table', 'wpo-tweaks' ) . '</span><input type="search" class="core-diet-db-search" placeholder="' . esc_attr__( 'Search table or plugin', 'wpo-tweaks' ) . '"></label>';
		$html .= '<label><span class="screen-reader-text">' . esc_html__( 'Show', 'wpo-tweaks' ) . '</span><select class="core-diet-db-filter">';
		/* translators: %s: number of tables. */
		$html .= '<option value="">' . esc_html( sprintf( __( 'All (%s)', 'wpo-tweaks' ), self::num( count( $tables ) ) ) ) . '</option>';
		/* translators: %s: number of tables. */
		$html .= '<option value="core">' . esc_html( sprintf( __( 'WordPress (%s)', 'wpo-tweaks' ), self::num( $core ) ) ) . '</option>';
		/* translators: %s: number of tables. */
		$html .= '<option value="plugin">' . esc_html( sprintf( __( 'From plugins (%s)', 'wpo-tweaks' ), self::num( count( $tables ) - $core ) ) ) . '</option>';
		$html .= '</select></label>';
		$html .= '<button type="button" class="button-link core-diet-db-mark" data-group="core">' . esc_html__( 'Check the WordPress ones', 'wpo-tweaks' ) . '</button> · ';
		$html .= '<button type="button" class="button-link core-diet-db-mark" data-group="all">' . esc_html__( 'Check all', 'wpo-tweaks' ) . '</button> · ';
		$html .= '<button type="button" class="button-link core-diet-db-mark" data-group="none">' . esc_html__( 'Uncheck', 'wpo-tweaks' ) . '</button>';
		$html .= '<span class="core-diet-db-picked" aria-live="polite">' . esc_html__( 'None checked', 'wpo-tweaks' ) . '</span>';
		$html .= '</div>';
		$html .= '<div class="tablenav top"><div class="tablenav-pages"></div></div>';
		$html .= '<table class="widefat striped core-diet-db-table core-diet-db-paged-table"><thead><tr><td class="check-column"><input type="checkbox" class="core-diet-db-cb-page" aria-label="' . esc_attr__( 'Check the ones on this page', 'wpo-tweaks' ) . '"></td><th>' . esc_html__( 'Table', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Whose it seems', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Rows, approx.', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
		foreach ( $tables as $table ) {
			$owner  = Core_Diet_Db_Inventory::owner_of( $table['short'], 'tables' );
			$label  = Core_Diet_Db_Inventory::CORE === $owner['kind'] ? 'WordPress' : $owner['name'];
			$html  .= '<tr data-group="' . ( $table['core'] ? 'core' : 'plugin' ) . '" data-bytes="' . esc_attr( (string) $table['bytes'] ) . '" data-search="' . esc_attr( strtolower( $table['name'] . ' ' . $label ) ) . '">';
			$html  .= '<th scope="row" class="check-column"><input type="checkbox" class="core-diet-db-pick" value="' . esc_attr( $table['name'] ) . '" aria-label="' . esc_attr( $table['name'] ) . '"></th>';
			$html  .= '<td><code>' . esc_html( $table['name'] ) . '</code>' . ( Core_Diet_Db_Backup::is_personal( $table['short'] ) ? self::tag( 'personal' ) : '' ) . '</td>';
			$html  .= '<td>' . self::owner_cell( $owner ) . '</td>';
			$html  .= '<td class="num">' . esc_html( self::num( $table['rows'] ) ) . '</td>';
			$html  .= '<td class="num">' . esc_html( self::size( $table['bytes'] ) ) . '</td></tr>';
		}
		$html .= '</tbody></table><div class="tablenav bottom"><div class="tablenav-pages"></div></div></div>';

		return $html;
	}

	/*
	 * ---------------------------------------------------------------------
	 * What WordPress already cleans
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Section "What WordPress already cleans on its own".
	 *
	 * @return array { html, summary, pending }
	 */
	private static function scan_core() {
		$transients = Core_Diet_Db_Cleanup::transients_report();
		$trash      = Core_Diet_Db_Cleanup::trash_report();
		$drafts     = Core_Diet_Db_Cleanup::auto_drafts_report();

		$html = '';
		$html .= '<table class="widefat striped core-diet-tasks-table core-diet-db-core-table"><thead><tr><th scope="col">' . esc_html__( 'What', 'wpo-tweaks' ) . '</th><th scope="col">' . esc_html__( 'When WordPress deletes it', 'wpo-tweaks' ) . '</th><th scope="col">' . esc_html__( 'Now there are', 'wpo-tweaks' ) . '</th><th scope="col"></th></tr></thead><tbody>';

		// Transients.
		$next = Core_Diet_Schedule::describe( $transients['next'] );
		$html .= '<tr data-card="transients"><th scope="row">' . esc_html__( 'Expired transients', 'wpo-tweaks' ) . '<span class="core-diet-db-sub">' . esc_html__( 'Temporary data plugins store, with an expiry date.', 'wpo-tweaks' ) . '</span></th>';
		/* translators: %s: when, such as "in 6 hours". */
		$html .= '<td>' . esc_html__( 'Daily', 'wpo-tweaks' ) . '<span class="core-diet-db-sub">' . esc_html( sprintf( __( 'Next: %s', 'wpo-tweaks' ), $next['text'] ) ) . '</span></td>';
		if ( $transients['external'] ) {
			$html .= '<td>' . esc_html__( 'In your object cache', 'wpo-tweaks' ) . '<span class="core-diet-db-sub">' . esc_html__( 'Your site keeps transients in Redis or Memcached, not in the database.', 'wpo-tweaks' ) . '</span></td><td><span class="core-diet-db-muted">—</span></td>';
		} else {
			/* translators: %s: number of transients. */
			$html .= '<td>' . esc_html( self::num( $transients['expired'] ) ) . '<span class="core-diet-db-sub">' . esc_html( sprintf( __( 'of %s transients', 'wpo-tweaks' ), self::num( $transients['total'] ) ) ) . '</span></td>';
			$html .= '<td>' . ( $transients['expired'] ? '<button type="button" class="button button-small" data-db-action="run" data-task="transients"' . self::lock() . '>' . esc_html__( 'Bring forward', 'wpo-tweaks' ) . '</button>' : '<span class="core-diet-db-muted">' . esc_html__( 'Nothing to delete', 'wpo-tweaks' ) . '</span>' ) . self::out() . '</td>';
		}
		$html .= '</tr>';

		// Trash.
		$items = $trash['posts'] + $trash['comments'];
		$html .= '<tr data-card="trash"><th scope="row">' . esc_html__( 'Trash', 'wpo-tweaks' ) . '<span class="core-diet-db-sub">' . esc_html__( 'Posts, pages, products and comments you sent to the trash.', 'wpo-tweaks' ) . '</span></th>';
		if ( $trash['days'] ) {
			/* translators: %s: number of days. */
			$html .= '<td>' . esc_html( sprintf( _n( '%s day after you send them', '%s days after you send them', $trash['days'], 'wpo-tweaks' ), self::num( $trash['days'] ) ) );
			$html .= '<span class="core-diet-db-sub">' . ( defined( 'EMPTY_TRASH_DAYS' ) ? esc_html__( 'Set by EMPTY_TRASH_DAYS in wp-config.php.', 'wpo-tweaks' ) : esc_html__( 'Your site uses the default value.', 'wpo-tweaks' ) ) . '</span></td>';
		} else {
			$html .= '<td>' . esc_html__( 'Right away: the trash is off on this site', 'wpo-tweaks' ) . '<span class="core-diet-db-sub">' . esc_html__( 'EMPTY_TRASH_DAYS is 0 in wp-config.php.', 'wpo-tweaks' ) . '</span></td>';
		}
		$html .= '<td>';
		if ( $items ) {
			$pieces = array();
			if ( $trash['posts'] ) {
				/* translators: %s: number of items in the trash. */
				$pieces[] = sprintf( _n( '%s item', '%s items', (int) $trash['posts'], 'wpo-tweaks' ), self::num( $trash['posts'] ) );
			}
			if ( $trash['comments'] ) {
				/* translators: %s: number of comments in the trash. */
				$pieces[] = sprintf( _n( '%s comment', '%s comments', (int) $trash['comments'], 'wpo-tweaks' ), self::num( $trash['comments'] ) );
			}
			$html .= esc_html( wp_sprintf( '%l', $pieces ) );
			if ( $trash['types'] ) {
				$parts = array();
				foreach ( $trash['types'] as $label => $count ) {
					$parts[] = self::num( $count ) . ' ' . $label;
				}
				$html .= '<span class="core-diet-db-sub">' . esc_html( implode( ', ', $parts ) ) . '</span>';
			}
		} else {
			$html .= '0';
		}
		$html .= '</td><td>';
		if ( $items ) {
			$html .= '<button type="button" class="button button-small" data-db-action="run" data-task="trash" data-confirm="' . esc_attr__( 'Empty the trash now? What is in it can no longer be recovered.', 'wpo-tweaks' ) . '"' . self::lock() . '>' . esc_html__( 'Empty now', 'wpo-tweaks' ) . '</button>';
		} else {
			$html .= '<span class="core-diet-db-muted">' . esc_html__( 'Empty', 'wpo-tweaks' ) . '</span>';
		}
		$html .= self::out() . '</td></tr>';

		// Auto-drafts.
		$html .= '<tr><th scope="row">' . esc_html__( 'Auto-drafts', 'wpo-tweaks' ) . '<span class="core-diet-db-sub">' . esc_html__( 'The ones the editor creates when you open “Add New” and nobody ever saves.', 'wpo-tweaks' ) . '</span></th>';
		$html .= '<td>' . esc_html__( 'After 7 days', 'wpo-tweaks' ) . '</td>';
		$html .= '<td>' . esc_html( self::num( $drafts['count'] ) ) . '<span class="core-diet-db-sub">' . esc_html__( 'older than 7 days', 'wpo-tweaks' ) . '</span></td>';
		$html .= '<td><span class="core-diet-db-muted">' . ( $drafts['count'] ? esc_html__( 'In WordPress’s next daily run', 'wpo-tweaks' ) : esc_html__( 'Nothing to delete', 'wpo-tweaks' ) ) . '</span></td></tr>';
		$html .= '</tbody></table>';

		$tools = admin_url( 'admin.php?page=dietpress&tab=tools' );
		$html .= '<p class="core-diet-option-desc core-diet-db-small">' . esc_html__( '“Empty now” means what is in the trash can no longer be recovered. Auto-drafts younger than 7 days are never offered: they can belong to somebody writing right now. If your site keeps transients in an object cache (Redis, Memcached), they are not in the database and the row says so instead of showing a zero. If WordPress does not run its scheduled tasks, these figures grow:', 'wpo-tweaks' ) . ' <a href="' . esc_url( $tools ) . '" class="core-diet-db-tab-link" data-tab="tools">' . esc_html__( 'you will see it in Tools, Scheduled tasks', 'wpo-tweaks' ) . '</a>.</p>';

		$parts = array();
		if ( $transients['expired'] ) {
			/* translators: %s: number of transients. */
			$parts[] = sprintf( _n( '%s expired transient', '%s expired transients', $transients['expired'], 'wpo-tweaks' ), self::num( $transients['expired'] ) );
		}
		if ( $items ) {
			/* translators: %s: number of items. */
			$parts[] = sprintf( _n( '%s in the trash', '%s in the trash', $items, 'wpo-tweaks' ), self::num( $items ) );
		}

		return array(
			'html'    => ( $parts ? self::locked_note() : '' ) . $html,
			'summary' => $parts ? wp_sprintf( '%l', $parts ) : __( 'All up to date', 'wpo-tweaks' ),
			'pending' => (bool) $parts,
			'fill'    => self::copy_fill(),
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * The four safe cleanups
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Section "What WordPress never cleans".
	 *
	 * @param int $keep Revisions to keep, as chosen on the card.
	 * @return array { html, summary, pending }
	 */
	private static function scan_safe( $keep ) {
		$revisions = Core_Diet_Db_Cleanup::revisions_report( $keep );
		$spam      = Core_Diet_Db_Cleanup::spam_count();
		$meta      = Core_Diet_Db_Cleanup::meta_report();
		$rels      = Core_Diet_Db_Cleanup::relationships_report();
		$nothing   = '<span class="core-diet-db-muted">' . esc_html__( 'Nothing to clean', 'wpo-tweaks' ) . '</span>';

		$html = '';
		$html .= '<div class="core-diet-cards-grid core-diet-db-grid2">';

		// Revisions.
		$html .= '<div class="core-diet-option-card" data-card="revisions">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'Old revisions', 'wpo-tweaks' ) . '</span>' . self::badge( 'safe' ) . '</div>';
		$html .= '<p class="core-diet-db-count">';
		if ( $revisions['count'] ) {
			/* translators: 1: number of revisions, 2: number of entries. */
			$html .= sprintf( esc_html__( '%1$s revisions of %2$s entries', 'wpo-tweaks' ), '<strong>' . esc_html( self::num( $revisions['count'] ) ) . '</strong>', esc_html( self::num( $revisions['parents'] ) ) );
		} else {
			/* translators: 1: zero, 2: number of revisions, 3: number of entries, 4: revisions kept per entry. */
			$html .= sprintf( esc_html__( '%1$s · %2$s revisions in %3$s entries, none over %4$s', 'wpo-tweaks' ), '<strong>0</strong>', esc_html( self::num( $revisions['all'] ) ), esc_html( self::num( $revisions['all_parents'] ) ), esc_html( self::num( $revisions['keep'] ) ) );
		}
		$html .= '</p>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'Every time you save, WordPress keeps a copy of the previous version and never deletes any. The most recent ones of each entry are kept:', 'wpo-tweaks' ) . '</p>';
		$html .= '<p class="core-diet-db-inline-sel"><label>' . esc_html__( 'Keep the last', 'wpo-tweaks' ) . ' <select class="core-diet-db-keep">';
		foreach ( Core_Diet_Db_Cleanup::KEEP_CHOICES as $choice ) {
			$html .= '<option value="' . esc_attr( (string) $choice ) . '"' . selected( $choice, $revisions['keep'], false ) . '>' . esc_html( self::num( $choice ) ) . '</option>';
		}
		$html .= '</select> ' . esc_html__( 'of each entry', 'wpo-tweaks' ) . '</label></p>';
		$html .= '<p class="core-diet-option-desc"><strong>' . esc_html__( 'What is lost:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'the old versions in the revision history. What is published does not change. Autosaves are not touched: they can be unsaved changes of somebody who is editing.', 'wpo-tweaks' ) . '</p>';
		if ( $revisions['count'] ) {
			$html .= '<details class="core-diet-db-details"><summary>' . esc_html__( 'See what will be deleted', 'wpo-tweaks' ) . '</summary><ul>';
			foreach ( $revisions['top'] as $top ) {
				/* translators: 1: entry title, 2: number of revisions, 3: number kept. */
				$html .= '<li>' . esc_html( sprintf( _n( '“%1$s”: %2$s revisions, %3$s is kept', '“%1$s”: %2$s revisions, %3$s are kept', $revisions['keep'], 'wpo-tweaks' ), '' !== $top['title'] ? $top['title'] : __( '(no title)', 'wpo-tweaks' ), self::num( $top['total'] ), self::num( $revisions['keep'] ) ) ) . '</li>';
			}
			$more = $revisions['parents'] - count( $revisions['top'] );
			if ( $more > 0 ) {
				/* translators: %s: number of entries. */
				$html .= '<li>' . esc_html( sprintf( _n( '… and %s entry more', '… and %s entries more', $more, 'wpo-tweaks' ), self::num( $more ) ) ) . '</li>';
			}
			if ( $revisions['orphans'] ) {
				/* translators: %s: number of revisions. */
				$html .= '<li>' . esc_html( sprintf( _n( 'Includes %s revision of an entry that no longer exists', 'Includes %s revisions of entries that no longer exist', $revisions['orphans'], 'wpo-tweaks' ), self::num( $revisions['orphans'] ) ) ) . '</li>';
			}
			$html .= '</ul></details>';
			/* translators: %s: number of revisions. */
			$html .= '<p class="core-diet-db-card-actions"><button type="button" class="button" data-db-action="run" data-task="revisions"' . self::lock() . '>' . esc_html( sprintf( __( 'Clean %s revisions', 'wpo-tweaks' ), self::num( $revisions['count'] ) ) ) . '</button></p>';
		} else {
			$html .= '<p class="core-diet-db-card-actions">' . $nothing . '</p>';
		}
		$html .= self::out() . '</div>';

		// Spam.
		$html .= '<div class="core-diet-option-card" data-card="spam">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'Comments marked as spam', 'wpo-tweaks' ) . '</span>' . self::badge( 'safe' ) . '</div>';
		/* translators: %s: number of comments. */
		$html .= '<p class="core-diet-db-count">' . sprintf( esc_html__( '%s comments', 'wpo-tweaks' ), '<strong>' . esc_html( self::num( $spam ) ) . '</strong>' ) . '</p>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'The ones you or your antispam marked as spam. WordPress keeps them forever if you do not delete them.', 'wpo-tweaks' ) . '</p>';
		$html .= '<p class="core-diet-option-desc"><strong>' . esc_html__( 'What is lost:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'if a real comment was marked as spam by mistake, you can no longer rescue it.', 'wpo-tweaks' ) . ' <a href="' . esc_url( admin_url( 'edit-comments.php?comment_status=spam' ) ) . '">' . esc_html__( 'Check the spam folder', 'wpo-tweaks' ) . '</a> ' . esc_html__( 'if you never look at it.', 'wpo-tweaks' ) . '</p>';
		$html .= '<p class="core-diet-option-desc core-diet-db-small">' . esc_html__( 'Only those marked as spam. WooCommerce order notes, editor notes and what other plugins store as comments (course progress, for example) are never touched.', 'wpo-tweaks' ) . '</p>';
		/* translators: %s: number of comments. */
		$html .= '<p class="core-diet-db-card-actions">' . ( $spam ? '<button type="button" class="button" data-db-action="run" data-task="spam"' . self::lock() . '>' . esc_html( sprintf( __( 'Clean %s comments', 'wpo-tweaks' ), self::num( $spam ) ) ) . '</button>' : $nothing ) . '</p>';
		$html .= self::out() . '</div>';

		// Orphan metadata.
		$html .= '<div class="core-diet-option-card" data-card="meta">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'Data of content that no longer exists', 'wpo-tweaks' ) . '</span>' . self::badge( 'safe' ) . '</div>';
		/* translators: %s: number of rows. */
		$html .= '<p class="core-diet-db-count">' . sprintf( esc_html__( '%s rows', 'wpo-tweaks' ), '<strong>' . esc_html( self::num( $meta['count'] ) ) . '</strong>' ) . '</p>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'Every post, comment, category or user carries extra data in a table of its own (the “metadata”). If something is deleted without going through WordPress, its data stays behind.', 'wpo-tweaks' ) . '</p>';
		if ( ! in_array( 'user', $meta['shown'], true ) ) {
			$html .= '<p class="core-diet-option-desc core-diet-db-small">' . esc_html__( 'User data belongs to the whole network: only the network administrator sees it here.', 'wpo-tweaks' ) . '</p>';
		}
		$html .= '<p class="core-diet-option-desc"><strong>' . esc_html__( 'What is lost:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'nothing in use, because what they belonged to is gone. Rows with ID 0 are not touched: some plugins use them on purpose to store general data.', 'wpo-tweaks' ) . '</p>';
		$labels = array(
			'post'    => __( 'From posts', 'wpo-tweaks' ),
			'comment' => __( 'From comments', 'wpo-tweaks' ),
			'term'    => __( 'From categories and tags', 'wpo-tweaks' ),
			'user'    => __( 'From users', 'wpo-tweaks' ),
		);
		$html .= '<ul class="core-diet-db-breakdown">';
		foreach ( $meta['counts'] as $type => $count ) {
			$html .= '<li>' . esc_html( $labels[ $type ] ) . ' <span>' . esc_html( self::num( $count ) ) . '</span></li>';
		}
		$html .= '</ul>';
		if ( $meta['count'] ) {
			$html .= '<details class="core-diet-db-details"><summary>' . esc_html__( 'See what will be deleted', 'wpo-tweaks' ) . '</summary><ul>';
			foreach ( $meta['keys'] as $key ) {
				/* translators: 1: number of rows, 2: size. */
				$html .= '<li><code>' . esc_html( $key['key'] ) . '</code>: ' . esc_html( sprintf( __( '%1$s rows, %2$s', 'wpo-tweaks' ), self::num( $key['count'] ), self::size( $key['bytes'] ) ) ) . '</li>';
			}
			if ( $meta['users'] ) {
				/* translators: 1: number of rows, 2: number of users. */
				$html .= '<li>' . esc_html( sprintf( __( 'From users: %1$s rows of %2$s users that no longer exist', 'wpo-tweaks' ), self::num( $meta['counts']['user'] ), self::num( $meta['users'] ) ) ) . '</li>';
			}
			$html .= '</ul></details>';
			/* translators: %s: number of rows. */
			$html .= '<p class="core-diet-db-card-actions"><button type="button" class="button" data-db-action="run" data-task="meta"' . self::lock() . '>' . esc_html( sprintf( __( 'Clean %s rows', 'wpo-tweaks' ), self::num( $meta['count'] ) ) ) . '</button></p>';
		} else {
			$html .= '<p class="core-diet-db-card-actions">' . $nothing . '</p>';
		}
		$html .= self::out() . '</div>';

		// Orphan relationships.
		$html .= '<div class="core-diet-option-card" data-card="relationships">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'Categories and tags assigned to deleted content', 'wpo-tweaks' ) . '</span>' . self::badge( 'safe' ) . '</div>';
		/* translators: %s: number of assignments. */
		$html .= '<p class="core-diet-db-count">' . sprintf( esc_html__( '%s assignments', 'wpo-tweaks' ), '<strong>' . esc_html( self::num( $rels['count'] ) ) . '</strong>' ) . '</p>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'They are left behind when content is deleted without going through WordPress, and they make the category and tag counts wrong.', 'wpo-tweaks' ) . '</p>';
		$html .= '<p class="core-diet-option-desc"><strong>' . esc_html__( 'Left out on purpose:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'taxonomies that are not about content (the languages and translations of Polylang and WPML relate terms, not posts) and those of deactivated plugins, because while they are off nobody can tell what they point at.', 'wpo-tweaks' ) . '</p>';
		if ( $rels['kept'] ) {
			$kept = array();
			foreach ( $rels['kept'] as $taxonomy => $count ) {
				$kept[] = '<code>' . esc_html( $taxonomy ) . '</code> (' . esc_html( self::num( $count ) ) . ')';
			}
			$html .= '<p class="core-diet-option-desc core-diet-db-small">' . esc_html__( 'Here:', 'wpo-tweaks' ) . ' ' . implode( ', ', $kept ) . '. ' . esc_html__( 'They stay.', 'wpo-tweaks' ) . '</p>';
		}
		$html .= '<p class="core-diet-option-desc"><strong>' . esc_html__( 'What is lost:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'nothing visible. No category or tag is deleted, and their pages keep working. The counts are recalculated, so one left with no content drops out of the sitemap, just as if that content had been deleted from WordPress.', 'wpo-tweaks' ) . '</p>';
		if ( $rels['by'] ) {
			$html .= '<ul class="core-diet-db-breakdown">';
			foreach ( $rels['by'] as $label => $count ) {
				$html .= '<li>' . esc_html( $label ) . ' <span>' . esc_html( self::num( $count ) ) . '</span></li>';
			}
			$html .= '</ul>';
		}
		/* translators: %s: number of assignments. */
		$html .= '<p class="core-diet-db-card-actions">' . ( $rels['count'] ? '<button type="button" class="button" data-db-action="run" data-task="relationships"' . self::lock() . '>' . esc_html( sprintf( __( 'Clean %s assignments', 'wpo-tweaks' ), self::num( $rels['count'] ) ) ) . '</button>' : $nothing ) . '</p>';
		$html .= self::out() . '</div>';

		$html .= '</div>';

		$total = $revisions['count'] + $spam + $meta['count'] + $rels['count'];

		return array(
			'html'    => ( $total ? self::locked_note() : '' ) . $html,
			/* translators: %s: number of rows. */
			'summary' => $total ? sprintf( _n( '%s row in the four', '%s rows in the four', $total, 'wpo-tweaks' ), self::num( $total ) ) : __( 'Nothing to clean', 'wpo-tweaks' ),
			'pending' => $total > 0,
			'fill'    => self::copy_fill(),
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * For you to decide
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Section "For you to decide, one by one".
	 *
	 * @return array { html, summary, pending }
	 */
	private static function scan_review() {
		$roles    = Core_Diet_Db_Recoverable::roles_report();
		$options  = Core_Diet_Db_Recoverable::options_report();
		$entries  = Core_Diet_Db_Recoverable::entries();
		$can_role = Core_Diet_Db_Recoverable::can_manage_roles();
		$default  = (string) get_option( 'default_role' );

		$html = '';
		$html .= '<div class="core-diet-cards-grid">';

		// Roles.
		$offered = 0;
		$html .= '<div class="core-diet-option-card core-diet-option-card-wide" data-card="roles">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'Roles without users', 'wpo-tweaks' ) . '</span>' . self::badge( 'moderate' ) . '</div>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'They are usually left by shop, course, forum or SEO plugins you already uninstalled. Every role no user has is listed here, each with the reason it can or cannot be deleted.', 'wpo-tweaks' ) . '</p>';
		if ( ! $can_role ) {
			$html .= '<p class="core-diet-option-notice core-diet-option-notice-inactive"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="core-diet-option-notice-text">' . esc_html__( 'On a network, only the network administrator can delete roles.', 'wpo-tweaks' ) . '</span></p>';
		}
		$html .= '<div class="core-diet-db-rules"><p><strong>' . esc_html__( 'Never deleted from here, even if nobody has them:', 'wpo-tweaks' ) . '</strong></p><ul>';
		$html .= '<li><strong>' . esc_html__( 'WordPress roles.', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'Administrator, Editor, Author, Contributor and Subscriber.', 'wpo-tweaks' ) . '</li>';
		$html .= '<li><strong>' . esc_html__( 'The role new users receive.', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'Whichever it is: the next person to sign up would be left without a role.', 'wpo-tweaks' ) . '</li>';
		$html .= '<li><strong>' . esc_html__( 'Roles of active plugins.', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'The plugin can give one to the next person who signs up, and many only create their roles when they are installed.', 'wpo-tweaks' ) . '</li>';
		$html .= '</ul></div>';
		$html .= '<p class="core-diet-option-desc"><strong>' . esc_html__( 'What is lost:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'nothing for anybody, because nobody has that role. If you activate the plugin that created it again, it may not create it anew: that is what “Recoverable” is for.', 'wpo-tweaks' ) . '</p>';
		if ( $roles ) {
			$html .= '<table class="widefat striped core-diet-db-table core-diet-db-roles-table"><thead><tr><td class="check-column"></td><th>' . esc_html__( 'Role', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Whose it seems', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Can it be deleted?', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
			foreach ( $roles as $role ) {
				$owner = $role['owner'];
				if ( in_array( $role['role'], Core_Diet_Db_Recoverable::CORE_ROLES, true ) ) {
					$whose = esc_html__( 'WordPress', 'wpo-tweaks' );
				} elseif ( Core_Diet_Db_Inventory::UNKNOWN === $owner['kind'] ) {
					$whose = '<span class="core-diet-db-muted">' . esc_html__( 'unidentified', 'wpo-tweaks' ) . '</span><span class="core-diet-db-sub">' . ( $role['caps'] ? esc_html__( 'Its name does not match any plugin DietPress knows.', 'wpo-tweaks' ) : esc_html__( 'It has no capability that gives its plugin away.', 'wpo-tweaks' ) ) . '</span>';
				} else {
					$whose = self::owner_cell( $owner );
				}

				switch ( $role['reason'] ) {
					case 'core':
						$answer = esc_html__( 'No: it belongs to WordPress', 'wpo-tweaks' );
						break;
					case 'default':
						$answer = esc_html__( 'No: it is the one new users receive', 'wpo-tweaks' ) . '<span class="core-diet-db-sub">' . esc_html__( 'You choose it in Settings, General, “New User Default Role”.', 'wpo-tweaks' ) . '</span>';
						break;
					case 'active':
						/* translators: %s: plugin name. */
						$answer = esc_html__( 'No: it belongs to an active plugin', 'wpo-tweaks' ) . '<span class="core-diet-db-sub">' . esc_html( sprintf( __( '%s can give it to the next person who signs up.', 'wpo-tweaks' ), $owner['name'] ) ) . '</span>';
						break;
					default:
						$answer = '<span class="core-diet-db-yes">' . esc_html__( 'Yes', 'wpo-tweaks' ) . '</span>';
						++$offered;
				}
				$enabled = $role['offer'] && $can_role;
				$html .= '<tr' . ( $role['offer'] ? '' : ' class="core-diet-db-off"' ) . '><th scope="row" class="check-column"><input type="checkbox" class="core-diet-db-pick" value="' . esc_attr( $role['role'] ) . '" aria-label="' . esc_attr( $role['name'] ) . '"' . disabled( $enabled, false, false ) . '></th>';
				$html .= '<td><strong>' . esc_html( $role['name'] ) . '</strong> <code>' . esc_html( $role['role'] ) . '</code></td><td>' . $whose . '</td><td>' . $answer . '</td></tr>';
			}
			$html .= '</tbody></table>';
		} else {
			$html .= '<p class="core-diet-db-muted">' . esc_html__( 'Every role has at least one user.', 'wpo-tweaks' ) . '</p>';
		}
		if ( $offered && $can_role ) {
			$html .= '<p class="core-diet-db-card-actions"><button type="button" class="button" data-db-action="roles" data-picks="1"' . self::lock() . '>' . esc_html__( 'Delete the checked ones', 'wpo-tweaks' ) . '</button></p>';
		}
		$html .= self::out() . '</div>';
		unset( $default );

		// Settings of plugins that are gone.
		$groups = $options['groups'];
		$loaded = 0;
		foreach ( $groups as $group ) {
			$loaded += $group['loaded'];
		}
		$html .= '<div class="core-diet-option-card core-diet-option-card-wide" data-card="options">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'Settings of plugins that are gone', 'wpo-tweaks' ) . '</span>' . self::badge( 'moderate' ) . '</div>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'Settings whose name matches a plugin or theme that is not installed.', 'wpo-tweaks' ) . '</p>';
		$html .= '<p class="core-diet-option-desc"><strong>' . esc_html__( 'Never listed here:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'the settings of WordPress, those of installed plugins and themes even if deactivated (you can activate them again) and those of mu-plugins. Those that look like nothing are listed apart, below, just so you see them.', 'wpo-tweaks' ) . '</p>';
		$html .= '<p class="core-diet-option-desc"><strong>' . esc_html__( 'What is lost:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'if the plugin ever comes back, it will start with its factory settings. If only what loads on every visit bothers you, above you can stop loading them without deleting them.', 'wpo-tweaks' ) . '</p>';
		if ( $groups ) {
			$html .= '<div class="core-diet-db-paged" data-per-page="' . esc_attr( (string) self::PER_PAGE ) . '"><p class="core-diet-db-small">';
			/* translators: 1: number of plugins, 2: number of settings. */
			$html .= sprintf( esc_html__( '%1$s plugins, with %2$s settings in all. Sorted by name, nothing checked.', 'wpo-tweaks' ), '<strong>' . esc_html( self::num( count( $groups ) ) ) . '</strong>', esc_html( self::num( $options['count'] ) ) );
			if ( $loaded ) {
				/* translators: %s: number of settings. */
				$html .= ' ' . esc_html( sprintf( _n( 'The %s that loads on every visit also appears in “What loads on every visit”, where you can stop loading it without deleting it.', 'The %s that load on every visit also appear in “What loads on every visit”, where you can stop loading them without deleting them.', $loaded, 'wpo-tweaks' ), self::num( $loaded ) ) );
			}
			$html .= '</p>' . self::paged_top( __( 'Search', 'wpo-tweaks' ), __( 'Search setting or plugin', 'wpo-tweaks' ) );
			$html .= '<table class="widefat striped core-diet-db-table core-diet-db-paged-table"><thead><tr><td class="check-column"><input type="checkbox" class="core-diet-db-cb-page" aria-label="' . esc_attr__( 'Check the ones on this page', 'wpo-tweaks' ) . '"></td><th>' . esc_html__( 'Settings', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Whose it seems, and why', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
			foreach ( $groups as $prefix => $group ) {
				$why   = $group['theme']
					/* translators: %s: theme folder name. */
					? sprintf( __( 'the theme %s is not installed', 'wpo-tweaks' ), $group['label'] )
					/* translators: %s: prefix of the setting names. */
					: sprintf( __( 'no installed plugin starts with %s', 'wpo-tweaks' ), $prefix );
				$label = $group['theme'] ? sprintf( /* translators: %s: theme name. */ __( '%s (theme)', 'wpo-tweaks' ), $group['label'] ) : $group['label'];
				$names = 1 === count( $group['names'] ) ? '<code>' . esc_html( $group['names'][0] ) . '</code>' : '<code>' . esc_html( $prefix ) . '*</code> (' . esc_html( self::num( count( $group['names'] ) ) ) . ')';
				$load  = '';
				if ( $group['loaded'] ) {
					/* translators: %s: number of settings. */
					$load = ' <span class="core-diet-db-tag core-diet-db-tag-warn">' . esc_html( sprintf( __( '%s on every visit', 'wpo-tweaks' ), self::num( $group['loaded'] ) ) ) . '</span>';
				}
				$html .= '<tr data-search="' . esc_attr( strtolower( $prefix . ' ' . $group['label'] . ' ' . implode( ' ', $group['names'] ) ) ) . '"><th scope="row" class="check-column"><input type="checkbox" class="core-diet-db-pick" value="' . esc_attr( $prefix ) . '" aria-label="' . esc_attr( $prefix ) . '"></th>';
				$html .= '<td>' . $names . '</td><td>' . esc_html( $label ) . '<span class="core-diet-db-sub">' . esc_html( $why ) . '</span></td><td class="num">' . esc_html( self::size( $group['bytes'] ) ) . $load . '</td></tr>';
			}
			$html .= '</tbody></table><div class="tablenav bottom"><div class="tablenav-pages"></div></div></div>';
		} else {
			$html .= '<p class="core-diet-db-muted">' . esc_html__( 'None: every setting matches WordPress or a plugin or theme that is installed.', 'wpo-tweaks' ) . '</p>';
		}
		if ( $groups ) {
			$html .= '<p class="core-diet-db-card-actions"><button type="button" class="button" data-db-action="options" data-picks="1"' . self::lock() . '>' . esc_html__( 'Delete the checked ones', 'wpo-tweaks' ) . '</button></p>';
		}
		$html .= self::out();
		if ( $options['unknown'] ) {
			/* translators: %s: number of settings. */
			$html .= '<details class="core-diet-db-details"><summary>' . esc_html( sprintf( __( 'Settings that look like nothing (%s)', 'wpo-tweaks' ), self::num( count( $options['unknown'] ) ) ) ) . '</summary>';
			$html .= '<div class="core-diet-db-paged" data-per-page="' . esc_attr( (string) self::PER_PAGE ) . '">' . self::paged_top( __( 'Search', 'wpo-tweaks' ), __( 'Search setting', 'wpo-tweaks' ) );
			$html .= '<table class="widefat striped core-diet-db-table core-diet-db-paged-table"><thead><tr><th>' . esc_html__( 'Setting', 'wpo-tweaks' ) . '</th><th class="num">' . esc_html__( 'Size', 'wpo-tweaks' ) . '</th></tr></thead><tbody>';
			foreach ( $options['unknown'] as $name => $bytes ) {
				$html .= '<tr data-search="' . esc_attr( strtolower( (string) $name ) ) . '"><td><code>' . esc_html( (string) $name ) . '</code></td><td class="num">' . esc_html( self::size( $bytes ) ) . '</td></tr>';
			}
			$html .= '</tbody></table><div class="tablenav bottom"><div class="tablenav-pages"></div></div></div></details>';
		}
		$html .= '</div>';

		// Recoverable.
		$html .= '<div class="core-diet-option-card core-diet-option-card-wide" data-card="recoverable">';
		$html .= '<div class="core-diet-option-header"><span class="core-diet-option-label">' . esc_html__( 'Recoverable', 'wpo-tweaks' ) . '</span></div>';
		$html .= '<p class="core-diet-option-desc">' . esc_html__( 'The roles and settings you delete just above are kept aside for 30 days. Meanwhile you give them back with one click, as they were; after that, a daily task deletes them for good.', 'wpo-tweaks' ) . '</p>';
		if ( $entries ) {
			$html .= '<div class="core-diet-db-paged" data-per-page="' . esc_attr( (string) self::PER_PAGE ) . '">' . self::paged_top( count( $entries ) > self::PER_PAGE ? __( 'Search', 'wpo-tweaks' ) : '', __( 'Search', 'wpo-tweaks' ) );
			$html .= '<table class="widefat striped core-diet-db-table core-diet-db-paged-table core-diet-db-recover-table"><thead><tr><th>' . esc_html__( 'What', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Deleted', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Deleted for good', 'wpo-tweaks' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $entries as $entry ) {
				$is_role   = 'role' === $entry['type'];
				$conflicts = count( $entry['conflicts'] );
				$blocked   = $is_role ? $conflicts > 0 : $conflicts >= (int) $entry['count'];
				$days_left = max( 0, (int) ceil( ( (int) $entry['expires'] - time() ) / DAY_IN_SECONDS ) );

				if ( $is_role ) {
					$caps = isset( $entry['caps'] ) ? (int) $entry['caps'] : 0;
					if ( $caps ) {
						/* translators: 1: role name, 2: role slug, 3: number of capabilities. */
						$what = sprintf( esc_html( _n( 'Role %1$s %2$s, with its %3$s capability', 'Role %1$s %2$s, with its %3$s capabilities', $caps, 'wpo-tweaks' ) ), '<strong>' . esc_html( translate_user_role( (string) $entry['label'] ) ) . '</strong>', '<code>' . esc_html( (string) $entry['key'] ) . '</code>', esc_html( self::num( $caps ) ) );
					} else {
						/* translators: 1: role name, 2: role slug. */
						$what = sprintf( esc_html__( 'Role %1$s %2$s, with no capabilities', 'wpo-tweaks' ), '<strong>' . esc_html( translate_user_role( (string) $entry['label'] ) ) . '</strong>', '<code>' . esc_html( (string) $entry['key'] ) . '</code>' );
					}
					if ( $conflicts ) {
						$what .= '<span class="core-diet-db-sub">' . esc_html__( 'A role with that name exists again. DietPress does not overwrite it.', 'wpo-tweaks' ) . '</span>';
					}
				} else {
					/* translators: 1: number of settings, 2: prefix with an asterisk, such as aioseo_*. */
					$what = sprintf( esc_html( _n( '%1$s setting %2$s', '%1$s settings %2$s', (int) $entry['count'], 'wpo-tweaks' ) ), esc_html( self::num( $entry['count'] ) ), '<code>' . esc_html( (string) $entry['key'] ) . '*</code>' );
					if ( $conflicts ) {
						/* translators: 1: plugin name, 2: number of settings. */
						$what .= '<span class="core-diet-db-sub">' . esc_html( sprintf( _n( '%1$s is back and has already created %2$s of them anew. DietPress does not overwrite it.', '%1$s is back and has already created %2$s of them anew. DietPress does not overwrite them.', $conflicts, 'wpo-tweaks' ), (string) $entry['label'], self::num( $conflicts ) ) ) . '</span>';
					} else {
						$what .= '<span class="core-diet-db-sub">' . esc_html( _n( 'With its value and its autoload as before.', 'With their value and their autoload as before.', (int) $entry['count'], 'wpo-tweaks' ) ) . '</span>';
					}
				}

				$html .= '<tr' . ( $conflicts ? ' class="core-diet-db-conflict"' : '' ) . ' data-search="' . esc_attr( strtolower( (string) $entry['key'] . ' ' . (string) $entry['label'] ) ) . '">';
				$html .= '<td>' . $what . '</td>';
				$html .= '<td>' . esc_html( self::short_date( (int) $entry['deleted'] ) ) . '</td>';
				/* translators: %s: number of days. */
				$html .= '<td>' . esc_html( self::short_date( (int) $entry['expires'] ) ) . '<span class="core-diet-db-sub">' . esc_html( sprintf( _n( '%s day left', '%s days left', $days_left, 'wpo-tweaks' ), self::num( $days_left ) ) ) . '</span></td>';
				$html .= '<td class="num">';
				$allowed = ! $is_role || $can_role;
				$html .= '<button type="button" class="button button-small" data-db-action="recover" data-op="restore" data-key="' . esc_attr( (string) $entry['id'] ) . '"' . disabled( $blocked || ! $allowed, true, false ) . '>' . esc_html__( 'Recover', 'wpo-tweaks' ) . '</button>';
				if ( $conflicts && $allowed ) {
					$html .= ' <button type="button" class="button-link" data-db-action="recover" data-op="discard" data-key="' . esc_attr( (string) $entry['id'] ) . '" data-confirm="' . esc_attr__( 'Discard it? It is deleted for good now instead of in 30 days.', 'wpo-tweaks' ) . '"' . self::lock() . '>' . esc_html__( 'Discard', 'wpo-tweaks' ) . '</button>';
				}
				$html .= '</td></tr>';
			}
			$html .= '</tbody></table><div class="tablenav bottom"><div class="tablenav-pages"></div></div></div>';
		} else {
			$html .= '<p class="core-diet-db-muted">' . esc_html__( 'Nothing deleted in the last 30 days.', 'wpo-tweaks' ) . '</p>';
		}
		$html .= '<table class="widefat core-diet-db-table core-diet-db-scope"><thead><tr><th>' . esc_html__( 'Goes into Recoverable', 'wpo-tweaks' ) . '</th><th>' . esc_html__( 'Does not, and why', 'wpo-tweaks' ) . '</th></tr></thead><tbody><tr>';
		$html .= '<td><ul><li>' . esc_html__( 'The roles without users you delete, with their capabilities.', 'wpo-tweaks' ) . '</li><li>' . esc_html__( 'The settings of plugins that are gone, with their value and their autoload.', 'wpo-tweaks' ) . '</li></ul></td>';
		$html .= '<td><ul><li><strong>' . esc_html__( 'The four safe cleanups:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'they are thousands of rows nothing uses, and keeping them would take as much room as what is deleted. That is what the copy is for.', 'wpo-tweaks' ) . '</li>';
		$html .= '<li><strong>' . esc_html__( 'What WordPress already cleans:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'the trash is its own way back.', 'wpo-tweaks' ) . '</li>';
		$html .= '<li><strong>' . esc_html__( 'Stopping settings from loading:', 'wpo-tweaks' ) . '</strong> ' . esc_html__( 'it deletes nothing; it is undone above, with no time limit.', 'wpo-tweaks' ) . '</li></ul></td>';
		$html .= '</tr></tbody></table>';
		$html .= self::out() . '</div>';

		$html .= '</div>';

		$parts = array();
		if ( $offered ) {
			/* translators: %s: number of roles. */
			$parts[] = sprintf( _n( '%s role without users', '%s roles without users', $offered, 'wpo-tweaks' ), self::num( $offered ) );
		}
		if ( $groups ) {
			/* translators: %s: number of plugins. */
			$parts[] = sprintf( _n( '%s plugin with settings left', '%s plugins with settings left', count( $groups ), 'wpo-tweaks' ), self::num( count( $groups ) ) );
		}
		if ( $entries ) {
			/* translators: %s: number of items. */
			$parts[] = sprintf( _n( '%s recoverable', '%s recoverable', count( $entries ), 'wpo-tweaks' ), self::num( count( $entries ) ) );
		}

		return array(
			'html'    => ( $offered || $groups ? self::locked_note() : '' ) . $html,
			'summary' => $parts ? wp_sprintf( '%l', $parts ) : __( 'Nothing to decide', 'wpo-tweaks' ),
			'pending' => (bool) $parts,
			'fill'    => self::copy_fill(),
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Schedule
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Summary of the schedule section.
	 *
	 * @param array $settings Settings.
	 * @return string
	 */
	private static function schedule_summary( $settings ) {
		if ( empty( $settings['enabled'] ) ) {
			return __( 'Off', 'wpo-tweaks' );
		}
		$long      = Core_Diet_Schedule::get_long_frequencies();
		$frequency = isset( $long[ $settings['frequency'] ] ) ? $long[ $settings['frequency'] ] : '';
		if ( Core_Diet_Schedule::AUTO_HOUR === (int) $settings['hour'] ) {
			/* translators: %s: frequency, such as "Once a month". */
			return sprintf( __( 'On: %s', 'wpo-tweaks' ), $frequency );
		}
		/* translators: 1: frequency, such as "Once a month", 2: hour, such as 03:00. */
		return sprintf( __( 'On: %1$s, from %2$s', 'wpo-tweaks' ), $frequency, sprintf( '%02d:00', (int) $settings['hour'] ) );
	}

	/**
	 * Section "Scheduled cleanups": settings, drawn with the page.
	 *
	 * @param array $settings Settings.
	 */
	private static function render_schedule( $settings ) {
		$name   = Core_Diet_Db::OPTION;
		$hour   = (int) $settings['hour'];
		$locked = ! Core_Diet_Db::can_schedule();
		?>
		<div class="core-diet-cards-grid">
			<div class="core-diet-option-card core-diet-option-card-wide">
				<input type="hidden" name="<?php echo esc_attr( $name . '[_form]' ); ?>" value="1">
				<p class="core-diet-option-notice core-diet-option-notice-warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><span class="core-diet-option-notice-text"><strong><?php esc_html_e( 'Scheduled cleanups do not ask for a copy first.', 'wpo-tweaks' ); ?></strong> <?php esc_html_e( 'They run on their own, with nobody there to download it, and what they delete cannot be undone. Switch them on only if your host makes daily backups.', 'wpo-tweaks' ); ?></span></p>
				<?php if ( $locked ) : ?>
					<p class="core-diet-option-notice core-diet-option-notice-inactive"><span class="dashicons dashicons-lock" aria-hidden="true"></span><span class="core-diet-option-notice-text"><?php esc_html_e( 'On a network, only the network administrator can schedule cleanups: they delete without a copy first.', 'wpo-tweaks' ); ?></span></p>
				<?php endif; ?>
				<fieldset class="core-diet-db-sched-fields"<?php disabled( $locked ); ?>>
				<div class="core-diet-option-header">
					<label class="core-diet-option-label" for="core_diet_db_enabled"><?php esc_html_e( 'Repeat the safe cleanups', 'wpo-tweaks' ); ?></label>
					<label class="core-diet-toggle">
						<input type="checkbox" id="core_diet_db_enabled" name="<?php echo esc_attr( $name . '[enabled]' ); ?>" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?>>
						<span class="core-diet-toggle-slider"></span>
					</label>
				</div>
				<p class="core-diet-option-desc"><?php esc_html_e( 'Off by default; when you switch it on, once a month unless you choose otherwise. It repeats on its own the cleanups you check, without you coming here.', 'wpo-tweaks' ); ?></p>
				<p class="core-diet-cache-schedule core-diet-db-sched">
					<label class="screen-reader-text" for="core_diet_db_frequency"><?php esc_html_e( 'How often', 'wpo-tweaks' ); ?></label>
					<select id="core_diet_db_frequency" name="<?php echo esc_attr( $name . '[frequency]' ); ?>">
						<?php foreach ( Core_Diet_Schedule::get_long_frequencies() as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings['frequency'], $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<label class="screen-reader-text" for="core_diet_db_hour"><?php esc_html_e( 'At what time', 'wpo-tweaks' ); ?></label>
					<select id="core_diet_db_hour" name="<?php echo esc_attr( $name . '[hour]' ); ?>">
						<option value="-1" <?php selected( Core_Diet_Schedule::AUTO_HOUR, $hour ); ?>><?php esc_html_e( 'at any time', 'wpo-tweaks' ); ?></option>
						<?php for ( $h = 0; $h < 24; $h++ ) : ?>
							<option value="<?php echo esc_attr( (string) $h ); ?>" <?php selected( $h, $hour ); ?>>
								<?php
								/* translators: %s: hour of the day, such as 04:00. */
								echo esc_html( sprintf( __( 'from %s', 'wpo-tweaks' ), sprintf( '%02d:00', $h ) ) );
								?>
							</option>
						<?php endfor; ?>
					</select>
				</p>
				<ul class="core-diet-db-checks">
					<li>
						<label><input type="checkbox" name="<?php echo esc_attr( $name . '[revisions]' ); ?>" value="1" <?php checked( ! empty( $settings['revisions'] ) ); ?>> <?php esc_html_e( 'Old revisions, keeping the last', 'wpo-tweaks' ); ?></label>
						<label class="screen-reader-text" for="core_diet_db_keep"><?php esc_html_e( 'Revisions kept per entry', 'wpo-tweaks' ); ?></label>
						<select id="core_diet_db_keep" class="core-diet-db-inline" name="<?php echo esc_attr( $name . '[revisions_keep]' ); ?>">
							<?php foreach ( Core_Diet_Db_Cleanup::KEEP_CHOICES as $choice ) : ?>
								<option value="<?php echo esc_attr( (string) $choice ); ?>" <?php selected( (int) $settings['revisions_keep'], $choice ); ?>><?php echo esc_html( self::num( $choice ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</li>
					<li><label><input type="checkbox" name="<?php echo esc_attr( $name . '[spam]' ); ?>" value="1" <?php checked( ! empty( $settings['spam'] ) ); ?>> <?php esc_html_e( 'Spam older than 15 days', 'wpo-tweaks' ); ?> <span class="core-diet-db-small"><?php esc_html_e( '(so there is time to rescue a mistake)', 'wpo-tweaks' ); ?></span></label></li>
					<li><label><input type="checkbox" name="<?php echo esc_attr( $name . '[meta]' ); ?>" value="1" <?php checked( ! empty( $settings['meta'] ) ); ?>> <?php esc_html_e( 'Data of content that no longer exists', 'wpo-tweaks' ); ?></label></li>
					<li><label><input type="checkbox" name="<?php echo esc_attr( $name . '[relationships]' ); ?>" value="1" <?php checked( ! empty( $settings['relationships'] ) ); ?>> <?php esc_html_e( 'Categories and tags assigned to deleted content', 'wpo-tweaks' ); ?></label></li>
				</ul>
				</fieldset>
				<p class="core-diet-option-desc core-diet-db-small">
					<?php
					esc_html_e( 'What WordPress already cleans needs no schedule. Roles and plugin settings are never scheduled: they need somebody to look at them.', 'wpo-tweaks' );
					if ( is_multisite() ) {
						echo ' ' . esc_html__( 'On a network, user data is never cleaned on a schedule: it belongs to every site.', 'wpo-tweaks' );
					}
					?>
				</p>
				<p class="core-diet-option-desc core-diet-db-last"><span class="dashicons dashicons-clock" aria-hidden="true"></span> <?php echo esc_html( self::last_run_text( $settings ) ); ?></p>
				<?php if ( ! $locked ) : ?>
					<p class="core-diet-db-card-actions">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save the schedule', 'wpo-tweaks' ); ?></button>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * What the last scheduled run did, and when the next one is.
	 *
	 * @param array $settings Settings.
	 * @return string
	 */
	private static function last_run_text( $settings ) {
		$run    = get_option( Core_Diet_Db::LAST_RUN_OPTION );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$text   = '';

		if ( is_array( $run ) && ! empty( $run['started'] ) ) {
			$labels = array(
				/* translators: %s: number of revisions. */
				'revisions'     => array( _n_noop( '%s revision', '%s revisions', 'wpo-tweaks' ) ),
				/* translators: %s: number of comments. */
				'spam'          => array( _n_noop( '%s spam comment', '%s spam comments', 'wpo-tweaks' ) ),
				/* translators: %s: number of rows. */
				'meta'          => array( _n_noop( '%s orphan row', '%s orphan rows', 'wpo-tweaks' ) ),
				/* translators: %s: number of assignments. */
				'relationships' => array( _n_noop( '%s assignment', '%s assignments', 'wpo-tweaks' ) ),
			);
			$done   = array();
			foreach ( (array) $run['counts'] as $task => $count ) {
				if ( $count && isset( $labels[ $task ] ) ) {
					$done[] = sprintf( translate_nooped_plural( $labels[ $task ][0], (int) $count, 'wpo-tweaks' ), self::num( $count ) );
				}
			}
			/* translators: %s: date and time. */
			$text = sprintf( __( 'Last: %s.', 'wpo-tweaks' ), wp_date( $format, (int) $run['started'] ) );
			if ( empty( $run['finished'] ) ) {
				$text .= ' ' . __( 'Still running, in steps.', 'wpo-tweaks' );
			} elseif ( $done ) {
				/* translators: %s: list of what was deleted. */
				$text .= ' ' . sprintf( __( 'Deleted %s.', 'wpo-tweaks' ), wp_sprintf( '%l', $done ) );
			} else {
				$text .= ' ' . __( 'There was nothing to delete.', 'wpo-tweaks' );
			}
			if ( ! empty( $run['partial'] ) ) {
				$text .= ' ' . __( 'It did not finish: the rest is left for the next run.', 'wpo-tweaks' );
			}
		} else {
			$text = __( 'None has run yet.', 'wpo-tweaks' );
		}

		$next = wp_next_scheduled( Core_Diet_Db::CRON_HOOK );
		if ( ! empty( $settings['enabled'] ) && $next ) {
			/* translators: %s: date and time. */
			$text .= ' ' . sprintf( __( 'Next: %s.', 'wpo-tweaks' ), wp_date( $format, (int) $next ) );
		}

		return $text;
	}

	/*
	 * ---------------------------------------------------------------------
	 * AJAX
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Check the nonce and the screen's capability.
	 */
	private static function guard() {
		check_ajax_referer( self::NONCE, 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'wpo-tweaks' ) ), 403 );
		}
	}

	/**
	 * Stop a request that deletes when there is no recent copy.
	 */
	private static function require_copy() {
		if ( ! Core_Diet_Db_Backup::unlocked() ) {
			wp_send_json_error( array( 'message' => self::locked_text() ), 403 );
		}
	}

	/**
	 * A list of strings from the request.
	 *
	 * @param string $key Field.
	 * @return string[]
	 */
	private static function posted_list( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller runs guard() first (class-core-diet-db-admin.php:1550), which checks the nonce.
		if ( ! isset( $_POST[ $key ] ) || ! is_array( $_POST[ $key ] ) ) {
			return array();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller runs guard() first (class-core-diet-db-admin.php:1550), which checks the nonce.
		$values = map_deep( wp_unslash( $_POST[ $key ] ), 'wp_strip_all_tags' );
		// map_deep() only reaches the scalars, so a nested array stays an array: drop it here.
		$values = array_filter( $values, 'is_string' );
		return array_values( array_filter( $values, 'strlen' ) );
	}

	/**
	 * A single string from the request.
	 *
	 * @param string $key Field.
	 * @return string
	 */
	private static function posted( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller runs guard() first (class-core-diet-db-admin.php:1550), which checks the nonce.
		if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller runs guard() first (class-core-diet-db-admin.php:1550), which checks the nonce.
		return wp_strip_all_tags( wp_unslash( $_POST[ $key ] ) );
	}

	/**
	 * Count a section.
	 */
	public static function ajax_scan() {
		self::guard();

		$section = sanitize_key( self::posted( 'section' ) );
		switch ( $section ) {
			case 'weight':
				$result = self::scan_weight();
				break;
			case 'core':
				$result = self::scan_core();
				break;
			case 'safe':
				$keep   = self::posted( 'keep' );
				$result = self::scan_safe( '' !== $keep ? $keep : Core_Diet_Db::get_settings()['revisions_keep'] );
				break;
			case 'review':
				$result = self::scan_review();
				break;
			default:
				wp_send_json_error( array( 'message' => __( 'Unknown section.', 'wpo-tweaks' ) ), 400 );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Remember which sections the user leaves open.
	 */
	public static function ajax_fold() {
		self::guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() on the line above checks the nonce (class-core-diet-db-admin.php:1550); only known section ids are read, as booleans.
		$posted = isset( $_POST['sections'] ) && is_array( $_POST['sections'] ) ? map_deep( wp_unslash( $_POST['sections'] ), 'sanitize_key' ) : array();
		$state  = self::fold_state();
		foreach ( self::SECTIONS as $id ) {
			if ( isset( $posted[ $id ] ) && is_string( $posted[ $id ] ) ) {
				$state[ $id ] = '1' === $posted[ $id ];
			}
		}

		update_user_option( get_current_user_id(), self::FOLD_OPTION, $state, false );
		wp_send_json_success();
	}

	/**
	 * Run one cleanup for a while.
	 *
	 * The screen calls again while the answer says "more", passing back what
	 * was done so far, so the last answer can say the total.
	 */
	public static function ajax_run() {
		self::guard();

		$task    = sanitize_key( self::posted( 'task' ) );
		$carried = absint( self::posted( 'carried' ) );
		$keep    = Core_Diet_Db_Cleanup::sanitize_keep( self::posted( 'keep' ) );

		// Optimizing rebuilds tables and deletes nothing; everything else deletes.
		if ( 'optimize' !== $task ) {
			self::require_copy();
		}

		Core_Diet_Db_Cleanup::start_clock( self::AJAX_SECONDS );

		switch ( $task ) {
			case 'transients':
				$result = Core_Diet_Db_Cleanup::delete_transients();
				$rescan = 'core';
				break;
			case 'trash':
				$result = Core_Diet_Db_Cleanup::empty_trash();
				$rescan = 'core';
				break;
			case 'revisions':
				$result = Core_Diet_Db_Cleanup::delete_revisions( $keep );
				$rescan = 'safe';
				break;
			case 'spam':
				$result = Core_Diet_Db_Cleanup::delete_spam();
				$rescan = 'safe';
				break;
			case 'meta':
				$result = Core_Diet_Db_Cleanup::delete_meta();
				$rescan = 'safe';
				break;
			case 'relationships':
				$result = Core_Diet_Db_Cleanup::delete_relationships();
				$rescan = 'safe';
				break;
			case 'optimize':
				$result = Core_Diet_Db_Cleanup::optimize_tables();
				$rescan = 'weight';
				break;
			default:
				wp_send_json_error( array( 'message' => __( 'Unknown cleanup.', 'wpo-tweaks' ) ), 400 );
		}

		$total = $carried + (int) $result['deleted'];
		$data  = array(
			'deleted' => (int) $result['deleted'],
			'more'    => (bool) $result['more'],
		);

		if ( ! $result['more'] ) {
			$data['message'] = self::run_message( $task, $total, $keep );
			$data['rescan']  = array( $rescan );
		}

		wp_send_json_success( $data );
	}

	/**
	 * What a finished cleanup says.
	 *
	 * @param string $task  Cleanup.
	 * @param int    $total Items deleted.
	 * @param int    $keep  Revisions kept.
	 * @return string
	 */
	private static function run_message( $task, $total, $keep ) {
		$n = self::num( $total );
		switch ( $task ) {
			case 'transients':
				/* translators: %s: number of transients. */
				return sprintf( _n( 'Deleted %s expired transient.', 'Deleted %s expired transients.', $total, 'wpo-tweaks' ), $n );
			case 'trash':
				/* translators: %s: number of items. */
				return sprintf( _n( 'Emptied the trash: %s item deleted for good.', 'Emptied the trash: %s items deleted for good.', $total, 'wpo-tweaks' ), $n );
			case 'revisions':
				/* translators: 1: number of revisions, 2: revisions kept per entry. */
				return sprintf( _n( 'Deleted %1$s revision. Each entry keeps its last %2$s.', 'Deleted %1$s revisions. Each entry keeps its last %2$s.', $total, 'wpo-tweaks' ), $n, self::num( $keep ) );
			case 'spam':
				/* translators: %s: number of comments. */
				return sprintf( _n( 'Deleted %s spam comment.', 'Deleted %s spam comments.', $total, 'wpo-tweaks' ), $n );
			case 'meta':
				/* translators: %s: number of rows. */
				return sprintf( _n( 'Deleted %s row of orphan data.', 'Deleted %s rows of orphan data.', $total, 'wpo-tweaks' ), $n );
			case 'relationships':
				/* translators: %s: number of assignments. */
				return sprintf( _n( 'Deleted %s assignment. Counts recalculated.', 'Deleted %s assignments. Counts recalculated.', $total, 'wpo-tweaks' ), $n );
			case 'optimize':
				/* translators: %s: number of tables. */
				return sprintf( _n( 'Optimized %s MyISAM table.', 'Optimized %s MyISAM tables.', $total, 'wpo-tweaks' ), $n );
		}
		return '';
	}

	/**
	 * Stop loading settings on every visit, or load them again.
	 */
	public static function ajax_autoload() {
		self::guard();

		$op = sanitize_key( self::posted( 'op' ) );

		switch ( $op ) {
			case 'off_owners':
				$before  = Core_Diet_Db_Autoload::report();
				$done    = Core_Diet_Db_Autoload::turn_off_owners( self::posted_list( 'picks' ) );
				$report  = Core_Diet_Db_Autoload::report();
				$message = $done['count']
					/* translators: 1: number of settings, 2: size now loaded on every visit. */
					? sprintf( _n( 'Done: %1$s setting no longer loads on every visit. Now %2$s load on each visit. You have it under “No longer loaded”, below.', 'Done: %1$s settings no longer load on every visit. Now %2$s load on each visit. You have them under “No longer loaded”, below.', $done['count'], 'wpo-tweaks' ), self::num( $done['count'] ), self::size( $report['total'] ) )
					: __( 'There was nothing left to stop loading.', 'wpo-tweaks' );
				// Only when it was warning before and no longer is.
				if ( $done['count'] && $report['health']['warns'] && $before['total'] > $report['health']['limit'] && $report['total'] <= $report['health']['limit'] ) {
					$message .= ' ' . __( 'Site Health stops warning.', 'wpo-tweaks' );
				}
				break;
			case 'off_chosen':
				$done    = Core_Diet_Db_Autoload::turn_off_chosen( self::posted_list( 'picks' ) );
				$message = $done['count']
					? __( 'Done: the checked settings no longer load on every visit. You have them under “No longer loaded”, below.', 'wpo-tweaks' )
					: __( 'None of the checked settings could be changed: they no longer load on every visit or are not on offer.', 'wpo-tweaks' );
				break;
			case 'restore_owner':
				// An empty owner would mean "everything" to restore().
				$owner = self::posted( 'key' );
				if ( '' === $owner ) {
					wp_send_json_error( array( 'message' => __( 'Unknown action.', 'wpo-tweaks' ) ), 400 );
				}
				$count   = Core_Diet_Db_Autoload::restore( $owner );
				$message = $count
					? _n( 'Done: it loads on every visit again, as before.', 'Done: they load on every visit again, as before.', $count, 'wpo-tweaks' )
					: __( 'It was no longer in the list.', 'wpo-tweaks' );
				break;
			case 'restore_all':
				$count   = Core_Diet_Db_Autoload::restore();
				$message = $count
					? __( 'Done: everything loads on every visit again, as before.', 'wpo-tweaks' )
					: __( 'The list was already empty.', 'wpo-tweaks' );
				break;
			default:
				wp_send_json_error( array( 'message' => __( 'Unknown action.', 'wpo-tweaks' ) ), 400 );
		}

		wp_send_json_success(
			array(
				'message' => $message,
				'rescan'  => array( 'weight', 'review' ),
			)
		);
	}

	/**
	 * Delete chosen roles without users.
	 */
	public static function ajax_roles() {
		self::guard();
		if ( ! Core_Diet_Db_Recoverable::can_manage_roles() ) {
			wp_send_json_error( array( 'message' => __( 'On a network, only the network administrator can delete roles.', 'wpo-tweaks' ) ), 403 );
		}
		self::require_copy();

		$done = Core_Diet_Db_Recoverable::delete_roles( self::posted_list( 'picks' ) );

		wp_send_json_success(
			array(
				'message' => $done
					? __( 'Deleted the checked roles. You can recover them for 30 days under “Recoverable”, below.', 'wpo-tweaks' )
					: __( 'No role was deleted: none of the checked ones is on offer any more.', 'wpo-tweaks' ),
				'rescan'  => array( 'review' ),
				'card'    => 'recoverable',
			)
		);
	}

	/**
	 * Delete the settings of chosen plugins that are gone.
	 */
	public static function ajax_options() {
		self::guard();
		self::require_copy();

		$done = Core_Diet_Db_Recoverable::delete_options( self::posted_list( 'picks' ) );

		wp_send_json_success(
			array(
				'message' => $done['count']
					/* translators: %s: number of settings. */
					? sprintf( _n( 'Deleted %s setting. You can recover it for 30 days under “Recoverable”, below.', 'Deleted %s settings. You can recover them for 30 days under “Recoverable”, below.', $done['count'], 'wpo-tweaks' ), self::num( $done['count'] ) )
					: __( 'Nothing was deleted: none of the checked groups is on offer any more.', 'wpo-tweaks' ),
				'rescan'  => array( 'review', 'weight' ),
				'card'    => 'recoverable',
			)
		);
	}

	/**
	 * Give back or discard something kept aside.
	 */
	public static function ajax_recover() {
		self::guard();

		$op = sanitize_key( self::posted( 'op' ) );
		$id = self::posted( 'key' );

		if ( 'discard' === $op ) {
			self::require_copy();
			$ok = Core_Diet_Db_Recoverable::discard( $id );
			if ( ! $ok ) {
				wp_send_json_error( array( 'message' => __( 'That item is no longer in Recoverable.', 'wpo-tweaks' ) ) );
			}
			wp_send_json_success(
				array(
					'message' => __( 'Discarded: it is no longer in Recoverable.', 'wpo-tweaks' ),
					'rescan'  => array( 'review' ),
				)
			);
		}

		$done = Core_Diet_Db_Recoverable::restore( $id );
		if ( is_wp_error( $done ) ) {
			wp_send_json_error( array( 'message' => $done->get_error_message() ) );
		}

		if ( 'role' === $done['type'] ) {
			$message = $done['caps']
				/* translators: 1: role name, 2: number of capabilities. */
				? sprintf( _n( 'Recovered the role %1$s, with its %2$s capability.', 'Recovered the role %1$s, with its %2$s capabilities.', $done['caps'], 'wpo-tweaks' ), translate_user_role( $done['label'] ), self::num( $done['caps'] ) )
				/* translators: %s: role name. */
				: sprintf( __( 'Recovered the role %s.', 'wpo-tweaks' ), translate_user_role( $done['label'] ) );
		} else {
			/* translators: 1: number of settings, 2: prefix with an asterisk. */
			$message = sprintf( _n( 'Recovered %1$s setting %2$s, with its autoload as before.', 'Recovered %1$s settings %2$s, with their autoload as before.', $done['restored'], 'wpo-tweaks' ), self::num( $done['restored'] ), $done['prefix'] . '*' );
			if ( $done['skipped'] ) {
				/* translators: %s: number of settings. */
				$message .= ' ' . sprintf( _n( '%s was left out because it exists again.', '%s were left out because they exist again.', $done['skipped'], 'wpo-tweaks' ), self::num( $done['skipped'] ) );
			}
		}

		wp_send_json_success(
			array(
				'message' => $message,
				'rescan'  => array( 'review', 'weight' ),
				'card'    => 'recoverable',
			)
		);
	}
}
