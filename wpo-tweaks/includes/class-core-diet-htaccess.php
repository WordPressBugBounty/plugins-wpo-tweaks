<?php
/**
 * DietPress .htaccess rules.
 *
 * Writes server-level performance directives (browser caching, GZIP/Brotli
 * compression, cache headers, CORS for fonts) into the site
 * .htaccess via the WordPress markers API with idempotent writes.
 * insert_with_markers() only ever touches the plugin's own marked block, so the
 * rest of the site .htaccess is left untouched and no backup is needed.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Htaccess {

	/** @var Core_Diet_Settings */
	private $settings;

	/**
	 * Marker name for .htaccess rules.
	 *
	 * @var string
	 */
	private $htaccess_marker = 'DietPress';

	/**
	 * Value of htaccess_html_maxage that means "write and send nothing".
	 *
	 * Not a period, so it never reaches period_to_seconds(): every caller has
	 * to recognise it first. Default since 3.7.0.
	 *
	 * @var string
	 */
	const HTML_SEND_NOTHING = 'none';

	/**
	 * The public lifetime this response was given for its HTML, in seconds, or
	 * null when set_html_cache_control() gave it none.
	 *
	 * @var int|null
	 */
	private $public_lifetime = null;

	/**
	 * Legacy marker names, cleaned up on every rewrite: the block written by
	 * wpo-tweaks 2.x ("Zero Config Performance") and the pre-2.x one. Sites
	 * updating get their old block replaced by the DietPress one the first
	 * time the rules are (re)written.
	 *
	 * @var array
	 */
	private $legacy_markers = array( 'Zero Config Performance', 'WPO Tweaks by Fernando Tellado' );

	/**
	 * @param Core_Diet_Settings $settings Settings instance.
	 */
	public function __construct( $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Initialize hooks.
	 *
	 * The .htaccess is never written on activation. Instead we react to the
	 * settings option being saved. These listeners are registered
	 * unconditionally because they only fire on save; the master toggle is
	 * evaluated inside the callback.
	 */
	public function init() {
		add_action( 'update_option_' . Core_Diet_Settings::OPTION_NAME, array( $this, 'on_settings_saved' ), 10, 2 );
		add_action( 'add_option_' . Core_Diet_Settings::OPTION_NAME, array( $this, 'on_settings_added' ), 10, 2 );

		if ( ! is_admin() ) {
			add_filter( 'wp_headers', array( $this, 'set_html_cache_control' ), 20 );
		}
	}

	/**
	 * Tell browsers how long they may keep the page itself.
	 *
	 * Sent from PHP rather than written to .htaccess, and that is a correction,
	 * not a preference. The rule used to live in a `<FilesMatch "\.html?$">`
	 * block, and FilesMatch tests the name of the file Apache is serving: for a
	 * WordPress permalink that file is index.php, so the directive matched
	 * nothing and the setting was very nearly inert. From here it applies to
	 * every page WordPress renders, and it works on nginx too.
	 *
	 * Since 3.7.0 the default is to send nothing at all, and the reason is what
	 * the old default cost. "max-age=0, must-revalidate" is a correct answer
	 * for a browser and a fatal one for everything else: a cache between the
	 * site and the visitor, which on managed hosting means the hosting's own
	 * page cache, will not store a response that arrives already stale. On a
	 * SiteGround store the result was 2 hits in 480.000 requests, with every
	 * visit costing a full PHP render. The setting is still there for a site
	 * that wants it, but nobody gets it without choosing it.
	 *
	 * What sending nothing gives up is the guard against heuristic caching: a
	 * browser with no freshness information of any kind may guess a lifetime of
	 * its own (RFC 9111, section 4.2.2), normally from Last-Modified, which
	 * WordPress does not send on an ordinary page. The copies this plugin's own
	 * page cache serves do send it, and they keep sending an explicit
	 * Cache-Control for exactly that reason; see
	 * Core_Diet_Cache_Accelerator::hit_cache_control().
	 *
	 * @param array $headers Headers WordPress is about to send.
	 * @return array
	 */
	public function set_html_cache_control( $headers ) {
		if ( ! $this->settings || ! $this->settings->is_enabled( 'htaccess_browser_cache' ) ) {
			return $headers;
		}

		$period = (string) $this->settings->get( 'htaccess_html_maxage' );

		// Nothing to say about this response, which is the default.
		if ( self::HTML_SEND_NOTHING === $period ) {
			return $headers;
		}

		// A logged in visitor gets personalised pages, and anything that has
		// declared itself uncacheable stays that way.
		if ( is_user_logged_in() || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
			return $headers;
		}

		// Pages that are personal by definition, whatever their headers say.
		// WooCommerce fixes the cart, the checkout and the account from this
		// very filter on priority 5, so the check below already covered them;
		// this states it, so a store stays right if that code ever moves to a
		// hook this one does not see.
		if ( $this->is_personal_page() ) {
			return $headers;
		}

		// Something already spoke for this response. Do not argue with it.
		if ( isset( $headers['Cache-Control'] ) ) {
			return $headers;
		}

		// And the same for whatever did not come through this filter.
		// nocache_headers() prints with header() and never reaches the array,
		// so a plugin that called it before send_headers(), or a PHP session,
		// used to be overwritten here without leaving a trace.
		if ( self::cache_control_already_sent() ) {
			return $headers;
		}

		$seconds = Core_Diet_Settings::period_to_seconds( $period );

		if ( $seconds <= 0 ) {
			$headers['Cache-Control'] = 'max-age=0, must-revalidate';

			return $headers;
		}

		// A cookie set this early, on init for instance, is already known. And
		// so is one the visitor arrived with, from the list that keeps visitors
		// out of the page cache: a commenter gets the form filled in with their
		// name and email, and somebody who unlocked a post with its password
		// gets its content on the archives that list it. WordPress only sends
		// no-cache when somebody is logged in (WP::send_headers(),
		// wp-includes/class-wp.php:443 in 7.1.4), and up to 3.7.3 those pages
		// went out public for the time chosen here.
		if ( self::sets_cookie( self::sent_headers() ) || self::request_has_bypass_cookie() ) {
			$headers['Cache-Control'] = 'max-age=' . $seconds . ', private';

			return $headers;
		}

		$headers['Cache-Control'] = 'max-age=' . $seconds . ', public';

		// One set later, while the page is built, is not. See the callback. The
		// buffer opens here and no longer on template_redirect: a callback on
		// send_headers or on wp that sets a cookie and redirects with exit ends
		// the request before that hook, and its response left with the public
		// lifetime on (pending since 3.7.2).
		if ( null === $this->public_lifetime ) {
			$this->public_lifetime = $seconds;
			$this->watch_public_response();
		}

		return $headers;
	}

	/**
	 * Open the buffer that lets a public lifetime be taken back.
	 *
	 * The lifetime is decided on wp_headers, before the page is built, and
	 * anything can still set a cookie while it is built: WooCommerce does on a
	 * product page with its "recently viewed" widget, on template_redirect. That
	 * response would leave saying both "any cache may keep this" and "this is
	 * this visitor's cookie", and a cache in front that took the first at its
	 * word would hand the cookie to everybody after. Most of them refuse to
	 * store a response that sets a cookie, but that is their rule, not
	 * something to count on (cross review of 3.7.1).
	 *
	 * Nothing tells PHP that the headers are about to leave except an output
	 * buffer, so the page goes through one and its callback looks again.
	 */
	public function watch_public_response() {
		if ( null === $this->public_lifetime ) {
			return;
		}

		ob_start( array( $this, 'keep_cookie_response_private' ) );
	}

	/**
	 * Output buffer callback: take `public` back if a cookie has appeared.
	 *
	 * Called at the end of the page, and before that whenever something flushes
	 * it, which is the last moment the headers can still change. It only reads
	 * and writes headers: nothing in an output buffer handler may fire a hook
	 * or open a buffer of its own.
	 *
	 * @param string $buffer The page, or the part of it being flushed.
	 * @return string The same, untouched.
	 */
	public function keep_cookie_response_private( $buffer ) {
		if ( null === $this->public_lifetime || headers_sent() ) {
			return $buffer;
		}

		$private = self::private_twin( self::sent_headers(), $this->public_lifetime );

		if ( '' !== $private ) {
			header( 'Cache-Control: ' . $private );
			$this->public_lifetime = null;
		}

		return $buffer;
	}

	/**
	 * The Cache-Control a response that sets a cookie must carry instead.
	 *
	 * Only when the header going out is still the one this class wrote. A
	 * response something else has spoken for since is left alone, as it would
	 * have been on wp_headers.
	 *
	 * The lifetime is kept and only `public` goes: how long a browser may keep
	 * the page is the site's choice and a cookie does not change it. What a
	 * cookie changes is who else may keep it, which is nobody.
	 *
	 * @param array $sent    Header lines, as headers_list() returns them.
	 * @param int   $seconds The lifetime that was sent as public.
	 * @return string The value to send, or '' to leave the response as it is.
	 */
	private static function private_twin( array $sent, $seconds ) {
		if ( ! self::sets_cookie( $sent ) ) {
			return '';
		}

		$ours  = 'max-age=' . (int) $seconds . ', public';
		$found = array();

		foreach ( $sent as $header ) {
			if ( 0 === stripos( $header, 'cache-control:' ) ) {
				$found[] = trim( substr( $header, strlen( 'cache-control:' ) ) );
			}
		}

		if ( array( $ours ) !== $found ) {
			return '';
		}

		return 'max-age=' . (int) $seconds . ', private';
	}

	/**
	 * Whether any of these header lines sets a cookie.
	 *
	 * @param array $sent Header lines, as headers_list() returns them.
	 * @return bool
	 */
	private static function sets_cookie( array $sent ) {
		foreach ( $sent as $header ) {
			if ( 0 === stripos( $header, 'set-cookie:' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the visitor arrived with a cookie that keeps them out of the cache.
	 *
	 * @return bool
	 */
	private static function request_has_bypass_cookie() {
		if ( empty( $_COOKIE ) ) {
			return false;
		}

		// The page cache may be off, and its engine not loaded. The file only
		// declares the class.
		if ( ! class_exists( 'Core_Diet_Cache_Engine', false ) ) {
			require_once CORE_DIET_DIR . 'includes/cache/class-core-diet-cache-engine.php';
		}

		return Core_Diet_Cache_Engine::request_has_bypass_cookie();
	}

	/**
	 * The headers PHP holds for this response.
	 *
	 * @return array
	 */
	private static function sent_headers() {
		return function_exists( 'headers_list' ) ? headers_list() : array();
	}

	/**
	 * Whether this response belongs to one visitor and nobody else.
	 *
	 * WooCommerce is the case that matters and the only one detected here; a
	 * site with another kind of personal page says so through the filter.
	 *
	 * @return bool
	 */
	private function is_personal_page() {
		$personal = function_exists( 'is_cart' )
			&& function_exists( 'is_checkout' )
			&& function_exists( 'is_account_page' )
			&& ( is_cart() || is_checkout() || is_account_page() );

		/**
		 * Filters whether DietPress leaves this page's Cache-Control alone.
		 *
		 * @since 3.7.0
		 *
		 * @param bool $personal Whether the page is personal to one visitor.
		 */
		return (bool) apply_filters( 'dietpress_html_cache_control_skip', $personal );
	}

	/**
	 * Whether a Cache-Control header has already gone out for this response.
	 *
	 * @return bool
	 */
	private static function cache_control_already_sent() {
		if ( ! function_exists( 'headers_list' ) ) {
			return false;
		}

		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'cache-control:' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Handle the option being created for the first time.
	 *
	 * add_option passes ( $option, $value ); normalize to the ( $old, $new )
	 * shape used by on_settings_saved.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New option value.
	 */
	public function on_settings_added( $option, $value ) {
		$this->on_settings_saved( array(), $value );
	}

	/**
	 * Whether anything still wants the managed .htaccess block written.
	 *
	 * Two independent masters govern it now, one per tab: compression and
	 * connections in Strict, browser caching in Cache. Either one is enough to
	 * keep the block, and only with both off is it removed.
	 *
	 * @return bool
	 */
	private function should_write_block() {
		return $this->settings->is_enabled( 'htaccess_rules' )
			|| $this->settings->is_enabled( 'htaccess_browser_cache' );
	}

	/**
	 * Whether the current user may write the files this class touches.
	 *
	 * Every path here (the site .htaccess, wp-config.php, the obsolete backup/
	 * directory) hangs off the root of the install, and in a network that root
	 * is a single directory shared by every site: get_home_path() returns
	 * ABSPATH whenever home and siteurl match, which in a subsite they always
	 * do. The settings that drive the block, though, are stored per site, so
	 * manage_options alone would let the administrator of any subsite rewrite
	 * or delete the file the whole network is served from, and manage_options
	 * is precisely the capability every subsite administrator has. In a network
	 * the bar is therefore the network capability.
	 *
	 * @return bool
	 */
	private function can_write_shared_files() {
		return is_multisite()
			? current_user_can( 'manage_network_options' )
			: current_user_can( 'manage_options' );
	}

	/**
	 * Tell a subsite administrator why the server rules did not change.
	 *
	 * Only worth saying when they actually moved one of the toggles that feed
	 * the block: the plugin has plenty of other settings, and a notice on every
	 * save would be noise. Every key read by core_diet_get_htaccess_rules() is
	 * prefixed htaccess_, so this keeps working as toggles are added.
	 *
	 * @param mixed $old Previous option value.
	 * @param mixed $new New option value.
	 */
	private function notify_network_only( $old, $new ) {
		$old = is_array( $old ) ? $old : array();
		$new = is_array( $new ) ? $new : array();

		$touched = false;
		foreach ( array_keys( $old + $new ) as $key ) {
			if ( 0 !== strpos( (string) $key, 'htaccess_' ) ) {
				continue;
			}

			$before = isset( $old[ $key ] ) ? $old[ $key ] : null;
			$after  = isset( $new[ $key ] ) ? $new[ $key ] : null;

			if ( $before !== $after ) {
				$touched = true;
				break;
			}
		}

		if ( ! $touched ) {
			return;
		}

		add_settings_error(
			Core_Diet_Settings::OPTION_NAME,
			'core_diet_htaccess_network_only',
			esc_html__( 'Your settings were saved, but the server rules were not: the .htaccess file sits at the root of the network and is shared by every site on it, so only a network administrator can write it.', 'wpo-tweaks' ),
			'warning'
		);
	}

	/**
	 * Handle the settings being saved.
	 *
	 * Rewrites or cleans the plugin .htaccess block depending on the two master
	 * toggles. Idempotent: if the block already matches, nothing is written.
	 *
	 * @param mixed $old Previous option value.
	 * @param mixed $new New option value.
	 */
	public function on_settings_saved( $old, $new ) {
		// Disk writes are privileged, and in a network the file is shared by
		// every site, so the bar is the network capability. Say so instead of
		// failing silently: the settings themselves were saved.
		if ( ! $this->can_write_shared_files() ) {
			$this->notify_network_only( $old, $new );
			return;
		}

		// Both masters off: nothing writes to the file, so remove our block.
		if ( ! $this->should_write_block() ) {
			$this->clean_htaccess();
			return;
		}

		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// insert_with_markers() lives in wp-admin/includes/misc.php.
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		// extract_from_markers() also lives in misc.php (loaded above).
		if ( ! function_exists( 'extract_from_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		global $wp_filesystem;

		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$htaccess_file = get_home_path() . '.htaccess';

		// Fail gracefully: do not write if the file is not writable.
		if ( $wp_filesystem->exists( $htaccess_file ) && ! $wp_filesystem->is_writable( $htaccess_file ) ) {
			add_settings_error(
				Core_Diet_Settings::OPTION_NAME,
				'core_diet_htaccess_not_writable',
				esc_html__( 'The .htaccess file is not writable, so the performance rules could not be saved.', 'wpo-tweaks' ),
				'error'
			);
			return;
		}

		// Build the new block as a normalized string for comparison.
		$lines      = $this->core_diet_get_htaccess_rules();
		$new_block  = is_array( $lines ) ? implode( "\n", $lines ) : (string) $lines;

		// Compare against what is currently written under our marker.
		// extract_from_markers() returns the lines between BEGIN/END.
		$current_block = '';
		if ( $wp_filesystem->exists( $htaccess_file ) && function_exists( 'extract_from_markers' ) ) {
			$current_block = implode( "\n", extract_from_markers( $htaccess_file, $this->htaccess_marker ) );
		}

		// Idempotent: if our block already matches, do nothing.
		if ( $current_block === $new_block ) {
			return;
		}

		$this->core_diet_modify_htaccess();
	}

	/**
	 * Remove legacy on-disk artifacts left by previous versions.
	 *
	 * Two cleanups run here on upgrade:
	 *
	 * 1. Versions <= 2.2.0 added an EMPTY_TRASH_DAYS define to wp-config.php.
	 *    Trash retention is now handled via cron in the Database Optimization
	 *    module, so that block is removed.
	 * 2. Versions up to 3.1.0 copied the site .htaccess into a backup/ folder
	 *    inside the plugin directory, under the web root. Nothing ever restored
	 *    from it and a misconfigured server could disclose it, so the whole
	 *    backup/ directory is deleted.
	 *
	 * Public so the orchestrator can call it once from the upgrade routine.
	 * It is NOT called automatically.
	 */
	public function core_diet_cleanup_legacy_files() {
		// Writing to wp-config.php and the plugin directory is privileged, and
		// in a network both are shared by every site: the upgrade routine that
		// calls this runs off a per-site version option, so without the network
		// bar the first subsite administrator to open their dashboard after an
		// update would rewrite the root wp-config.php.
		if ( ! $this->can_write_shared_files() ) {
			return;
		}

		global $wp_filesystem;

		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}

		// Remove the obsolete backup/ directory entirely. Earlier versions copied
		// the site .htaccess (and, long before that, a wp-config.php fragment)
		// into wp-content/plugins/<slug>/backup/, under the web root. Done first
		// and unconditionally so a non-writable wp-config.php below cannot skip it.
		$backup_dir = CORE_DIET_DIR . 'backup/';
		if ( $wp_filesystem->exists( $backup_dir ) ) {
			$wp_filesystem->delete( $backup_dir, true );
		}

		$wp_config_path = ABSPATH . 'wp-config.php';

		if ( ! $wp_filesystem->exists( $wp_config_path ) || ! $wp_filesystem->is_writable( $wp_config_path ) ) {
			return;
		}

		$content          = $wp_filesystem->get_contents( $wp_config_path );
		$original_content = $content;

		// Only remove our complete block: comment + define together as a unit.
		// This avoids accidentally deleting EMPTY_TRASH_DAYS set by the user or another plugin.
		$content = preg_replace(
			'/\n?\/\/\s*Zero Config Performance Configuration\s*\n\s*define\s*\(\s*[\'"]EMPTY_TRASH_DAYS[\'"]\s*,\s*\d+\s*\)\s*;\s*\n?/',
			"\n",
			$content
		);

		// Clean up multiple consecutive blank lines left behind.
		$content = preg_replace( '/\n{3,}/', "\n\n", $content );

		// Only write if we actually changed something.
		if ( $content !== $original_content ) {
			$wp_filesystem->put_contents( $wp_config_path, $content );
		}
	}

	/**
	 * Modify .htaccess with optimized rules.
	 */
	private function core_diet_modify_htaccess() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// insert_with_markers() lives in wp-admin/includes/misc.php.
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		global $wp_filesystem;

		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$htaccess_file = get_home_path() . '.htaccess';

		if ( ! $wp_filesystem->exists( $htaccess_file ) || ! $wp_filesystem->is_writable( $htaccess_file ) ) {
			return false;
		}

		// Clean any existing rules (both legacy and current).
		$this->core_diet_clean_existing_rules( $htaccess_file );

		// Build optimized .htaccess rules.
		$lines = $this->core_diet_get_htaccess_rules();

		return insert_with_markers( $htaccess_file, $this->htaccess_marker, $lines );
	}

	/**
	 * Get optimized .htaccess rules.
	 *
	 * Each <IfModule>/block is included only when its sub-toggle is enabled.
	 * The directives within each block are kept exactly as the original.
	 *
	 * @return array Array of .htaccess rules.
	 */
	private function core_diet_get_htaccess_rules() {
		$lines = array();

		$compression   = $this->settings->is_enabled( 'htaccess_rules' );
		$browser_cache = $this->settings->is_enabled( 'htaccess_browser_cache' );

		// MIME types and charset. Always emitted with the master toggle on:
		// without an explicit AddType, older Apache builds serve AVIF as
		// application/octet-stream (so the ExpiresByType rule below never
		// applies). The charset is taken from the site option, defaulting to
		// UTF-8, and restricted to a safe token.
		// The comment tracks what actually follows: with browser caching off the
		// AVIF types are pointless and only the charset is written.
		$lines[] = $browser_cache ? '# MIME types and charset' : '# Charset';
		if ( $browser_cache ) {
			$lines[] = '<IfModule mod_mime.c>';
			$lines[] = 'AddType image/avif .avif';
			$lines[] = 'AddType image/avif-sequence .avifs';
			$lines[] = '</IfModule>';
		}
		$charset = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) get_bloginfo( 'charset' ) );
		if ( '' === $charset ) {
			$charset = 'UTF-8';
		}
		$lines[] = 'AddDefaultCharset ' . $charset;
		$lines[] = '';

		/*
		 * The three lifetimes are chosen in the Cache tab and are used by two
		 * sections, the Expires rules and the Cache-Control ones, so they are
		 * resolved before either. Their values come from an allowlist in the
		 * sanitizer, which is what makes it safe to interpolate them into an
		 * Apache directive; the fallbacks below cover a settings array that
		 * predates these keys.
		 */
		$expires_choices = Core_Diet_Settings::get_expires_choices();
		$media           = (string) $this->settings->get( 'htaccess_expires_media' );
		$assets          = (string) $this->settings->get( 'htaccess_expires_assets' );
		$fonts           = (string) $this->settings->get( 'htaccess_expires_fonts' );

		$media  = isset( $expires_choices[ $media ] ) ? $media : '1 month';
		$assets = isset( $expires_choices[ $assets ] ) ? $assets : '1 year';
		$fonts  = isset( $expires_choices[ $fonts ] ) ? $fonts : '1 year';

		// Expires Headers.
		if ( $browser_cache && $this->settings->is_enabled( 'htaccess_expires' ) ) {
			/*
			 * There is no ExpiresDefault any more, and its absence is the fix.
			 * It applied to every content type without a rule of its own, which
			 * on a default install meant a month of browser caching for feeds
			 * (application/rss+xml is not a type anyone lists), robots.txt,
			 * ads.txt, llms.txt and every other text/plain file, none of which
			 * anybody chose. What is meant to be cached is named below, one
			 * type at a time, and what is not named is left alone.
			 *
			 * text/html is not here at all, whatever the site chose. How long
			 * a page may be kept is decided in set_html_cache_control(), which
			 * knows what this file cannot: whether the visitor is logged in,
			 * whether the page is a cart or a checkout, whether something
			 * already declared the response uncacheable. mod_expires knows
			 * none of that and adds a Cache-Control of its own on top of the
			 * one PHP sent, so on a page another plugin had marked no-store the
			 * response left with "private, max-age=0, no-store" and a second
			 * Cache-Control saying max-age=3600 (measured on Testing, 22 sep
			 * 2026). One lifetime, decided in one place.
			 */
			$lines[] = '# Browser Caching with Expires Headers';
			$lines[] = '<IfModule mod_expires.c>';
			$lines[] = 'ExpiresActive On';
			$lines[] = '';
			$lines[] = '# Images';
			$lines[] = 'ExpiresByType image/x-icon "access plus 1 year"';
			$lines[] = 'ExpiresByType image/gif "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType image/png "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType image/jpg "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType image/jpeg "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType image/webp "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType image/avif "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType image/svg+xml "access plus ' . $media . '"';
			$lines[] = '';
			$lines[] = '# Video and Audio';
			$lines[] = 'ExpiresByType video/mp4 "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType video/ogg "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType video/webm "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType video/quicktime "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType audio/ogg "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType audio/mpeg "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType audio/wav "access plus ' . $media . '"';
			$lines[] = '';
			$lines[] = '# CSS and JavaScript';
			$lines[] = 'ExpiresByType text/css "access plus ' . $assets . '"';
			$lines[] = 'ExpiresByType application/javascript "access plus ' . $assets . '"';
			$lines[] = 'ExpiresByType application/x-javascript "access plus ' . $assets . '"';
			$lines[] = 'ExpiresByType text/javascript "access plus ' . $assets . '"';
			$lines[] = '';
			$lines[] = '# Fonts';
			$lines[] = 'ExpiresByType font/woff "access plus ' . $fonts . '"';
			$lines[] = 'ExpiresByType font/woff2 "access plus ' . $fonts . '"';
			$lines[] = 'ExpiresByType application/font-woff "access plus ' . $fonts . '"';
			$lines[] = 'ExpiresByType application/font-woff2 "access plus ' . $fonts . '"';
			$lines[] = 'ExpiresByType font/otf "access plus ' . $fonts . '"';
			$lines[] = 'ExpiresByType font/ttf "access plus ' . $fonts . '"';
			$lines[] = 'ExpiresByType application/font-otf "access plus ' . $fonts . '"';
			$lines[] = 'ExpiresByType application/font-ttf "access plus ' . $fonts . '"';
			$lines[] = 'ExpiresByType application/vnd.ms-fontobject "access plus ' . $fonts . '"';
			$lines[] = '';
			$lines[] = '# Other files';
			$lines[] = 'ExpiresByType application/pdf "access plus ' . $media . '"';
			$lines[] = 'ExpiresByType application/manifest+json "access plus 1 year"';
			// Nothing is listed at "0 seconds" on purpose. Those lines were
			// only ever fencing XML, JSON and the manifests off from
			// ExpiresDefault, and with it gone they would do the one thing
			// worth avoiding: hand a sitemap or a REST response an Expires in
			// the past, which is what stops a CDN from storing it.
			$lines[] = '</IfModule>';
			$lines[] = '';
		}

		// GZIP Compression.
		if ( $compression && $this->settings->is_enabled( 'htaccess_gzip' ) ) {
			// No global SetOutputFilter DEFLATE. It compressed every response,
			// including the types excluded right below and the ones the list
			// further down already covers, and on some Apache builds having
			// both means the filter runs twice on the same body. Behind nginx
			// or Cloudflare the proxy compresses anyway, so the only thing the
			// global filter reliably added was CPU per dynamic response.
			$lines[] = '# GZIP Compression';
			$lines[] = '<IfModule mod_deflate.c>';
			$lines[] = '# Exclude already compressed files';
			$lines[] = 'SetEnvIfNoCase Request_URI \\.(?:gif|jpe?g|png|webp|avif)$ no-gzip dont-vary';
			$lines[] = 'SetEnvIfNoCase Request_URI \\.(?:exe|t?gz|zip|bz2|sit|rar)$ no-gzip dont-vary';
			$lines[] = 'SetEnvIfNoCase Request_URI \\.pdf$ no-gzip dont-vary';
			$lines[] = 'SetEnvIfNoCase Request_URI \\.(?:avi|mov|mp4|webm|mp3|ogg)$ no-gzip dont-vary';
			$lines[] = '';
			$lines[] = '# Compress text-based files';
			$lines[] = 'AddOutputFilterByType DEFLATE text/plain text/html';
			$lines[] = 'AddOutputFilterByType DEFLATE text/xml application/xml application/xhtml+xml';
			$lines[] = 'AddOutputFilterByType DEFLATE application/rdf+xml application/rss+xml application/atom+xml';
			$lines[] = 'AddOutputFilterByType DEFLATE image/svg+xml';
			$lines[] = 'AddOutputFilterByType DEFLATE text/css';
			$lines[] = 'AddOutputFilterByType DEFLATE text/javascript application/javascript application/x-javascript';
			$lines[] = 'AddOutputFilterByType DEFLATE application/json application/ld+json';
			$lines[] = 'AddOutputFilterByType DEFLATE application/manifest+json';
			$lines[] = '';
			$lines[] = '# Compress fonts';
			$lines[] = 'AddOutputFilterByType DEFLATE font/otf font/opentype';
			$lines[] = 'AddOutputFilterByType DEFLATE font/ttf font/truetype';
			$lines[] = 'AddOutputFilterByType DEFLATE application/font-otf application/x-font-otf';
			$lines[] = 'AddOutputFilterByType DEFLATE application/font-ttf application/x-font-ttf';
			$lines[] = 'AddOutputFilterByType DEFLATE application/vnd.ms-fontobject';
			$lines[] = '</IfModule>';
			$lines[] = '';
		}

		// Brotli Compression (modern servers).
		if ( $compression && $this->settings->is_enabled( 'htaccess_brotli' ) ) {
			$lines[] = '# Brotli Compression (if available)';
			$lines[] = '<IfModule mod_brotli.c>';
			$lines[] = 'AddOutputFilterByType BROTLI_COMPRESS text/html text/plain text/xml';
			$lines[] = 'AddOutputFilterByType BROTLI_COMPRESS text/css';
			$lines[] = 'AddOutputFilterByType BROTLI_COMPRESS text/javascript application/javascript application/x-javascript';
			$lines[] = 'AddOutputFilterByType BROTLI_COMPRESS application/json application/ld+json';
			$lines[] = 'AddOutputFilterByType BROTLI_COMPRESS application/xml application/xhtml+xml';
			$lines[] = 'AddOutputFilterByType BROTLI_COMPRESS application/rss+xml application/atom+xml';
			$lines[] = 'AddOutputFilterByType BROTLI_COMPRESS image/svg+xml';
			$lines[] = 'AddOutputFilterByType BROTLI_COMPRESS application/manifest+json';
			$lines[] = '</IfModule>';
			$lines[] = '';
		}

		// Cache-Control Headers (mod_headers).
		//
		// This <IfModule> wraps several distinct concerns: immutable Cache-Control,
		// Vary, ETag removal and CORS for fonts. The block is opened when ANY of
		// those sub-toggles is on, and each inner section is included only when
		// its own toggle is enabled, so unrelated directives never leak in.
		$open_headers = (
			( $browser_cache && $this->settings->is_enabled( 'htaccess_cache_headers' ) ) ||
			( $compression && $this->settings->is_enabled( 'htaccess_cors_fonts' ) )
		);

		if ( $open_headers ) {
			// Named for what the block will hold: with browser caching off the
			// only headers here are the CORS ones for fonts.
			$lines[] = ( $browser_cache && $this->settings->is_enabled( 'htaccess_cache_headers' ) )
				? '# Cache-Control Headers'
				: '# Response headers';
			$lines[] = '<IfModule mod_headers.c>';
			$lines[] = '';

			if ( $browser_cache && $this->settings->is_enabled( 'htaccess_cache_headers' ) ) {
				/*
				 * max-age is derived from the very periods the Expires rules
				 * use, not written by hand. Browsers obey Cache-Control when
				 * the two disagree, so a hardcoded year here (which is what
				 * this block used to carry) silently overrode whatever the site
				 * had chosen for its images.
				 *
				 * immutable only goes on styles, scripts and fonts: those carry
				 * a version in their URL and really never change. An image
				 * keeps its URL when it is replaced, so promising a browser it
				 * will never change is how a new logo takes months to appear.
				 */
				$media_age  = Core_Diet_Settings::period_to_seconds( $media );
				$assets_age = Core_Diet_Settings::period_to_seconds( $assets );
				$fonts_age  = Core_Diet_Settings::period_to_seconds( $fonts );

				$lines[] = '# Cache-Control for styles, scripts and fonts (versioned, so immutable)';
				$lines[] = '<FilesMatch "\\.(?:css|js)$">';
				$lines[] = 'Header set Cache-Control "public, max-age=' . $assets_age . ', immutable"';
				$lines[] = '</FilesMatch>';
				$lines[] = '<FilesMatch "\\.(?:woff2?|ttf|otf|eot)$">';
				$lines[] = 'Header set Cache-Control "public, max-age=' . $fonts_age . ', immutable"';
				$lines[] = '</FilesMatch>';
				$lines[] = '';
				$lines[] = '# Cache-Control for media (replaceable, so not immutable)';
				$lines[] = '<FilesMatch "\\.(?:png|jpe?g|gif|webp|avif|svg|ico|mp4|webm|ogg|pdf)$">';
				$lines[] = 'Header set Cache-Control "public, max-age=' . $media_age . '"';
				$lines[] = '</FilesMatch>';
				$lines[] = '';

				if ( $this->settings->is_enabled( 'htaccess_etag' ) ) {
					$lines[] = '# Remove ETags for static files';
					$lines[] = '<FilesMatch "\\.(?:css|js|png|jpe?g|gif|webp|avif|woff2?|ttf|otf|eot|svg|ico)$">';
					$lines[] = 'Header unset ETag';
					$lines[] = 'FileETag None';
					$lines[] = '</FilesMatch>';
					$lines[] = '';
				}
				// merge, not append, and no colon after the name. mod_deflate
				// already adds Vary: Accept-Encoding to everything it
				// compresses, and append would then send the field twice; merge
				// is the directive that exists for exactly this and leaves one.
				// The colon was accepted, but only Apache promises that.
				$lines[] = '# Vary Accept-Encoding for better CDN caching';
				$lines[] = '<FilesMatch "\\.(?:js|css|xml|gz|html|svg)$">';
				$lines[] = 'Header merge Vary Accept-Encoding';
				$lines[] = '</FilesMatch>';
				$lines[] = '';
			}

			if ( $compression && $this->settings->is_enabled( 'htaccess_cors_fonts' ) ) {
				$lines[] = '# CORS headers for fonts (CDN compatibility)';
				$lines[] = '<FilesMatch "\\.(?:ttf|ttc|otf|eot|woff2?|font\\.css|css)$">';
				$lines[] = 'Header set Access-Control-Allow-Origin "*"';
				$lines[] = '</FilesMatch>';
				$lines[] = '';
			}

			// No "Header set Connection keep-alive". HTTP/2 forbids connection
			// specific header fields outright (RFC 9113, section 8.2.2), on
			// HTTP/1.1 the connection is kept alive by Apache's own KeepAlive
			// directive and not by a header the application sets, and behind a
			// proxy the connection the visitor uses is not this one at all.
			$lines[] = '</IfModule>';
		}

		return $lines;
	}

	/**
	 * Clean existing rules from .htaccess (both legacy and current markers).
	 *
	 * @param string $htaccess_file Path to .htaccess file.
	 */
	private function core_diet_clean_existing_rules( $htaccess_file ) {
		global $wp_filesystem;

		if ( ! $wp_filesystem->exists( $htaccess_file ) ) {
			return;
		}

		$content          = $wp_filesystem->get_contents( $htaccess_file );
		$original_content = $content;

		// Remove current marker rules.
		$pattern_current = '/# BEGIN ' . preg_quote( $this->htaccess_marker, '/' ) . '.*?# END ' . preg_quote( $this->htaccess_marker, '/' ) . '\s*/s';
		$content         = preg_replace( $pattern_current, '', $content );

		// Remove legacy marker rules (2.x and pre-2.x block names).
		foreach ( $this->legacy_markers as $legacy_marker ) {
			$pattern_legacy = '/# BEGIN ' . preg_quote( $legacy_marker, '/' ) . '.*?# END ' . preg_quote( $legacy_marker, '/' ) . '\s*/s';
			$content        = preg_replace( $pattern_legacy, '', $content );
		}

		// Remove any orphaned empty lines that might accumulate.
		$content = preg_replace( '/\n{3,}/', "\n\n", $content );

		// Only write if content changed.
		if ( $content !== $original_content ) {
			$wp_filesystem->put_contents( $htaccess_file, $content );
		}
	}

	/**
	 * Clean .htaccess rules completely.
	 *
	 * Removes both the current marker block and the legacy marker block.
	 * Public so the orchestrator can call it from plugin deactivation and
	 * uninstall.
	 */
	public function clean_htaccess() {
		// Disk writes are privileged, and in a network the file is shared. This
		// also runs on deactivation, which a subsite administrator can trigger
		// for their own site when the plugin is not network activated; removing
		// the block there would strip the rules from every other site.
		if ( ! $this->can_write_shared_files() ) {
			return;
		}

		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;

		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . '/wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$htaccess_file = get_home_path() . '.htaccess';

		if ( ! $wp_filesystem->exists( $htaccess_file ) ) {
			return;
		}

		// Use direct regex cleanup instead of insert_with_markers
		// This ensures complete removal including markers.
		$this->core_diet_clean_existing_rules( $htaccess_file );
	}
}
