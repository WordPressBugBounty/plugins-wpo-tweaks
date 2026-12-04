<?php
/**
 * DietPress: turn off the random content URLs of WordPress 7.2.
 *
 * WordPress 7.2 redirects the random base (/random/, translated with the site
 * language and editable under Settings > Permalinks) and ?random on any archive
 * to a random post. Those requests can never be cached, so each one runs PHP
 * and several queries, whoever sends it.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Random_Content {

	/** Setting key. */
	const KEY = 'disable_random_content';

	/**
	 * Whether this WordPress has random content URLs at all.
	 *
	 * Detected by the function, not by comparing versions.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return function_exists( 'wp_is_random_content_redirect_enabled' );
	}

	/**
	 * Register the hooks.
	 *
	 * The settings listeners are always on, so turning the option off can
	 * regenerate the rewrite rules even though the feature hooks are not loaded.
	 *
	 * @param Core_Diet_Settings $settings Settings instance.
	 */
	public static function init( $settings ) {
		add_action( 'add_option_' . Core_Diet_Settings::OPTION_NAME, array( __CLASS__, 'on_settings_added' ), 10, 2 );
		add_action( 'update_option_' . Core_Diet_Settings::OPTION_NAME, array( __CLASS__, 'on_settings_updated' ), 10, 2 );

		if ( self::is_available() && $settings->is_enabled( self::KEY ) ) {
			self::add_hooks();
		}
	}

	/**
	 * Turn the feature off for this request.
	 *
	 * - The core filter stops the redirect (WP::handle_random()), the rule
	 *   generation (WP_Rewrite::random_rewrite_rules()), the flush when a page
	 *   at the base is saved and the base field in Settings > Permalinks.
	 * - The rules already stored keep pointing to index.php?random=1, and with
	 *   the filter alone /random/ then served the front page with a 200 and no
	 *   no-cache headers. They are dropped when read, without writing the
	 *   option, so nobody has to save the permalinks.
	 * - The random query var is dropped as well, or ?random would still mark
	 *   any archive as a random request.
	 */
	public static function add_hooks() {
		add_filter( 'wp_enable_random_content_redirect', '__return_false' );
		add_filter( 'option_rewrite_rules', array( __CLASS__, 'strip_rules' ) );
		add_filter( 'rewrite_rules_array', array( __CLASS__, 'strip_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'strip_query_var' ) );
	}

	/**
	 * Undo add_hooks() for the rest of the request.
	 */
	public static function remove_hooks() {
		remove_filter( 'wp_enable_random_content_redirect', '__return_false' );
		remove_filter( 'option_rewrite_rules', array( __CLASS__, 'strip_rules' ) );
		remove_filter( 'rewrite_rules_array', array( __CLASS__, 'strip_rules' ) );
		remove_filter( 'query_vars', array( __CLASS__, 'strip_query_var' ) );
	}

	/**
	 * Drop the rewrite rules whose query sets the random query var.
	 *
	 * Matched by the query var, never by the base, which is translated and
	 * editable. A page or a post type archive at the base (pagename=random,
	 * post_type=random) does not set the var and stays.
	 *
	 * @param mixed $rules Rewrite rules, regex => query.
	 * @return mixed
	 */
	public static function strip_rules( $rules ) {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}

		foreach ( $rules as $regex => $query ) {
			if ( is_string( $query ) && preg_match( '/(?:^|[?&])random(?:=|&|$)/', $query ) ) {
				unset( $rules[ $regex ] );
			}
		}

		return $rules;
	}

	/**
	 * Drop random from the public query vars.
	 *
	 * @param mixed $vars Public query vars.
	 * @return mixed
	 */
	public static function strip_query_var( $vars ) {
		if ( ! is_array( $vars ) ) {
			return $vars;
		}

		return array_values( array_diff( $vars, array( 'random' ) ) );
	}

	/**
	 * Settings saved for the first time.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New value.
	 */
	public static function on_settings_added( $option, $value ) {
		self::on_settings_updated( array(), $value );
	}

	/**
	 * Settings changed: by the form, an import, a profile or a reset.
	 *
	 * When the option changes, the stored rewrite rules are deleted so the next
	 * request regenerates them. Turning it off needs it: rules regenerated while
	 * it was on have no random rules, and /random/ would give a 404 until
	 * someone saved the permalinks. The hooks are switched in this same request
	 * first, so anything that regenerates the rules before it ends uses the new
	 * state.
	 *
	 * @param mixed $old Previous value.
	 * @param mixed $new New value.
	 */
	public static function on_settings_updated( $old, $new ) {
		$was = is_array( $old ) && ! empty( $old[ self::KEY ] );
		$is  = is_array( $new ) && ! empty( $new[ self::KEY ] );

		if ( $was === $is ) {
			return;
		}

		if ( $is && self::is_available() ) {
			self::add_hooks();
		} else {
			self::remove_hooks();
		}

		delete_option( 'rewrite_rules' );
	}

	/**
	 * Plugin deactivation: give the random rules back.
	 *
	 * On a network deactivation every site with the option on gets its rules
	 * regenerated, since each site stores its own.
	 *
	 * @param bool $network_wide Whether the plugin is being deactivated network-wide.
	 */
	public static function deactivate( $network_wide = false ) {
		self::remove_hooks();

		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( $site_id );
				self::reset_rules_if_enabled();
				restore_current_blog();
			}
			return;
		}

		self::reset_rules_if_enabled();
	}

	/**
	 * Delete the stored rewrite rules of the current site if the option is on.
	 */
	private static function reset_rules_if_enabled() {
		$settings = get_option( Core_Diet_Settings::OPTION_NAME );
		if ( is_array( $settings ) && ! empty( $settings[ self::KEY ] ) ) {
			delete_option( 'rewrite_rules' );
		}
	}
}
