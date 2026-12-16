<?php
/**
 * Who a setting, a table or a role seems to belong to.
 *
 * WordPress does not record which plugin created an option, a table or a role,
 * so the Data tab deduces it from the name, the way every cleanup plugin does.
 * The forums of those plugins show where that goes wrong: a prefix taken for
 * an orphan while its plugin was only deactivated, a prefix shared by several
 * plugins, and in one case core tables removed. So the answer here is
 * deliberately conservative:
 *
 * - Nothing that belongs to WordPress is ever offered.
 * - A name that matches anything installed and active counts as active, even
 *   when a longer match points to something switched off.
 * - "No longer installed" needs a plugin this file knows by name. A prefix
 *   that matches nothing known is "unidentified", and an unidentified name is
 *   shown, never offered.
 * - Prefixes that several plugins share (Freemius, Action Scheduler, the
 *   Elegant Themes family) are never attributed to any of them.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Db_Inventory {

	/** Belongs to WordPress itself. */
	const CORE = 'core';

	/** Belongs to an active plugin, a must-use plugin or the active theme. */
	const ACTIVE = 'active';

	/** Belongs to a plugin or theme that is installed but not in use. */
	const INACTIVE = 'inactive';

	/** Belongs to a known plugin or theme that is not installed any more. */
	const ABSENT = 'absent';

	/** Prefix shared by several plugins: never attributed. */
	const SHARED = 'shared';

	/** Matches nothing known. */
	const UNKNOWN = 'unknown';

	/** @var array|null Candidates, built once per request. */
	private static $candidates = null;

	/** @var array|null Installed plugins by directory slug. */
	private static $installed = null;

	/**
	 * Option names that WordPress creates itself.
	 *
	 * The first block is what populate_options() writes on install
	 * (wp-admin/includes/schema.php in 7.2); the rest are written later by core
	 * code. Exact names, not prefixes: a prefix such as "wp_" is also used by
	 * plugins (wp_rocket_settings, wp_installer_settings).
	 *
	 * @return string[]
	 */
	private static function core_option_names() {
		return array(
			'active_plugins', 'admin_email', 'admin_email_lifespan', 'auto_plugin_theme_update_emails', 'auto_update_core_dev',
			'auto_update_core_major', 'auto_update_core_minor', 'avatar_default', 'avatar_rating', 'blog_charset', 'blog_public',
			'blogdescription', 'blogname', 'category_base', 'close_comments_days_old', 'close_comments_for_old_posts',
			'comment_max_links', 'comment_moderation', 'comment_order', 'comment_previously_approved', 'comment_registration',
			'comments_notify', 'comments_per_page', 'date_format', 'db_version', 'default_category', 'default_comment_status',
			'default_comments_page', 'default_email_category', 'default_link_category', 'default_ping_status',
			'default_pingback_flag', 'default_post_format', 'default_role', 'disallowed_keys', 'finished_splitting_shared_terms',
			'gmt_offset', 'hack_file', 'home', 'html_type', 'image_default_align', 'image_default_link_type',
			'image_default_size', 'large_size_h', 'large_size_w', 'link_manager_enabled', 'links_updated_date_format',
			'mailserver_login', 'mailserver_pass', 'mailserver_port', 'mailserver_url', 'medium_large_size_h',
			'medium_large_size_w', 'medium_size_h', 'medium_size_w', 'moderation_keys', 'moderation_notify', 'page_comments',
			'page_for_posts', 'page_on_front', 'permalink_structure', 'ping_sites', 'posts_per_page', 'posts_per_rss',
			'recently_edited', 'require_name_email', 'rewrite_rules', 'rss_use_excerpt', 'show_avatars',
			'show_comments_cookies_opt_in', 'show_on_front', 'site_icon', 'siteurl', 'start_of_week', 'sticky_posts',
			'stylesheet', 'tag_base', 'template', 'thread_comments', 'thread_comments_depth', 'thumbnail_crop',
			'thumbnail_size_h', 'thumbnail_size_w', 'time_format', 'timezone_string', 'uninstall_plugins', 'upload_path',
			'upload_url_path', 'uploads_use_yearmonth_folders', 'use_balanceTags', 'use_smilies', 'use_trackback',
			'users_can_register', 'widget_categories', 'widget_rss', 'widget_text', 'wp_attachment_pages_enabled',
			'wp_force_deactivated_plugins', 'wp_notes_notify', 'wp_page_for_privacy_policy', 'wp_random_base',
			// Written by core after install.
			'cron', 'sidebars_widgets', 'recently_activated', 'can_compress_scripts', 'fresh_site', 'recovery_keys',
			'recovery_mode_email_last_sent', 'https_detection_errors', 'auto_core_update_notified', 'auto_core_update_failed',
			'auto_update_plugins', 'auto_update_themes', 'db_upgraded', 'initial_db_version', 'nav_menu_options',
			'theme_switched', 'theme_switched_via_customizer', 'customize_stashed_theme_mods', 'current_theme', 'WPLANG',
			'new_admin_email', 'adminhash', 'site_logo', 'user_count', 'dashboard_widget_options', 'secret_key', 'auth_key',
			'auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'finished_updating_comment_type',
			'wp_calendar_block_has_published_posts', 'upload_space_check_disabled', 'active_sitewide_plugins',
			'embed_autourls', 'embed_size_h', 'embed_size_w', 'blacklist_keys', 'comment_whitelist', 'widget_block',
		);
	}

	/**
	 * Whether an option belongs to WordPress.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public static function is_core_option( $name ) {
		global $wpdb;

		static $exact = null;
		if ( null === $exact ) {
			$exact = array_flip( self::core_option_names() );
		}

		if ( isset( $exact[ $name ] ) ) {
			return true;
		}

		if ( $wpdb->get_blog_prefix() . 'user_roles' === $name ) {
			return true;
		}

		// Transients are WordPress's to expire and to delete; widget instances
		// and the term hierarchy caches ({taxonomy}_children, with a language
		// suffix under WPML) are written and read by core for every plugin.
		// The connector settings are core since 7.0.
		foreach ( array( '_transient_', '_site_transient_', 'widget_', 'connectors_' ) as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}

		return (bool) preg_match( '/_children(_[a-z_]*)?$/', $name );
	}

	/**
	 * Tables WordPress creates, without the prefix.
	 *
	 * @return string[]
	 */
	public static function core_tables() {
		return array(
			'commentmeta', 'comments', 'links', 'options', 'postmeta', 'posts', 'term_relationships',
			'term_taxonomy', 'termmeta', 'terms', 'usermeta', 'users',
			// Network tables, shared by every site of a multisite.
			'blogs', 'blogmeta', 'blog_versions', 'registration_log', 'signups', 'site', 'sitemeta',
		);
	}

	/**
	 * Plugins and themes known by name.
	 *
	 * Directory slugs (several when a plugin ships under more than one), the
	 * display name, and the prefixes of its options, tables and roles. All
	 * prefixes in lower case. A prefix without a separator at the end
	 * ("wpseo") matches any name that starts with it.
	 *
	 * @return array[]
	 */
	private static function known() {
		return array(
			array( 'slugs' => array( 'wpo-tweaks' ), 'name' => 'DietPress', 'options' => array( 'core_diet_', 'dietpress_' ) ),
			array( 'slugs' => array( 'woocommerce' ), 'name' => 'WooCommerce', 'options' => array( 'woocommerce_', 'wc_', '_wc_', 'default_product_cat' ), 'tables' => array( 'wc_', 'woocommerce_' ), 'roles' => array( 'customer', 'shop_manager' ) ),
			array( 'slugs' => array( 'wordpress-seo', 'wordpress-seo-premium' ), 'name' => 'Yoast SEO', 'options' => array( 'wpseo', 'yoast_', '_yoast_' ), 'tables' => array( 'yoast_' ), 'roles' => array( 'wpseo_manager', 'wpseo_editor' ) ),
			array( 'slugs' => array( 'seo-by-rank-math', 'seo-by-rank-math-pro' ), 'name' => 'Rank Math', 'options' => array( 'rank_math', 'rank-math' ), 'tables' => array( 'rank_math_' ) ),
			array( 'slugs' => array( 'all-in-one-seo-pack', 'all-in-one-seo-pack-pro' ), 'name' => 'All in One SEO', 'options' => array( 'aioseo' ), 'tables' => array( 'aioseo_' ) ),
			array( 'slugs' => array( 'wp-seopress', 'wp-seopress-pro' ), 'name' => 'SEOPress', 'options' => array( 'seopress' ), 'tables' => array( 'seopress_' ) ),
			array( 'slugs' => array( 'autodescription' ), 'name' => 'The SEO Framework', 'options' => array( 'autodescription', 'the_seo_framework' ) ),
			array( 'slugs' => array( 'slim-seo' ), 'name' => 'Slim SEO', 'options' => array( 'slim_seo' ) ),
			array( 'slugs' => array( 'surerank' ), 'name' => 'SureRank', 'options' => array( 'surerank' ) ),
			array( 'slugs' => array( 'sitepress-multilingual-cms' ), 'name' => 'WPML', 'options' => array( 'icl_', '_icl_', 'wpml', '_wpml_' ), 'tables' => array( 'icl_', 'wpml_' ) ),
			array( 'slugs' => array( 'woocommerce-multilingual' ), 'name' => 'WooCommerce Multilingual', 'options' => array( 'wcml', '_wcml_' ) ),
			array( 'slugs' => array( 'otgs-installer-plugin' ), 'name' => 'OTGS Installer', 'options' => array( 'otgs', 'wp_installer_' ) ),
			array( 'slugs' => array( 'polylang', 'polylang-pro' ), 'name' => 'Polylang', 'options' => array( 'polylang', 'pll_' ) ),
			array( 'slugs' => array( 'revslider' ), 'name' => 'Slider Revolution', 'options' => array( 'revslider', 'rs-', 'rs_' ), 'tables' => array( 'revslider_' ) ),
			array( 'slugs' => array( 'elementor' ), 'name' => 'Elementor', 'options' => array( 'elementor', '_elementor_' ), 'tables' => array( 'e_events', 'e_submissions', 'e_notes' ) ),
			array( 'slugs' => array( 'js_composer' ), 'name' => 'WPBakery Page Builder', 'options' => array( 'wpb_js_' ) ),
			array( 'slugs' => array( 'beaver-builder-lite-version', 'bb-plugin' ), 'name' => 'Beaver Builder', 'options' => array( '_fl_builder', 'fl_builder' ) ),
			array( 'slugs' => array( 'jetpack' ), 'name' => 'Jetpack', 'options' => array( 'jetpack_', 'jpsq_' ) ),
			array( 'slugs' => array( 'wordfence' ), 'name' => 'Wordfence', 'options' => array( 'wordfence' ), 'tables' => array( 'wf' ) ),
			array( 'slugs' => array( 'better-wp-security', 'ithemes-security-pro' ), 'name' => 'Solid Security', 'options' => array( 'itsec' ), 'tables' => array( 'itsec_' ) ),
			array( 'slugs' => array( 'all-in-one-wp-security-and-firewall' ), 'name' => 'All In One WP Security', 'options' => array( 'aiowps_' ), 'tables' => array( 'aiowps_' ) ),
			array( 'slugs' => array( 'sucuri-scanner' ), 'name' => 'Sucuri Security', 'options' => array( 'sucuriscan' ) ),
			array( 'slugs' => array( 'really-simple-ssl' ), 'name' => 'Really Simple Security', 'options' => array( 'rsssl', 'rlrsssl' ), 'tables' => array( 'rsssl_' ) ),
			array( 'slugs' => array( 'limit-login-attempts-reloaded' ), 'name' => 'Limit Login Attempts Reloaded', 'options' => array( 'limit_login_' ) ),
			array( 'slugs' => array( 'loginizer' ), 'name' => 'Loginizer', 'options' => array( 'loginizer' ), 'tables' => array( 'loginizer_' ) ),
			array( 'slugs' => array( 'wps-hide-login' ), 'name' => 'WPS Hide Login', 'options' => array( 'whl_' ) ),
			array( 'slugs' => array( 'temporary-login-without-password' ), 'name' => 'Temporary Login Without Password', 'options' => array( 'tlwp_', 'wtlwp_', 'temporary_logins_' ) ),
			array( 'slugs' => array( 'autoptimize' ), 'name' => 'Autoptimize', 'options' => array( 'autoptimize' ) ),
			array( 'slugs' => array( 'litespeed-cache' ), 'name' => 'LiteSpeed Cache', 'options' => array( 'litespeed' ), 'tables' => array( 'litespeed_' ) ),
			array( 'slugs' => array( 'w3-total-cache' ), 'name' => 'W3 Total Cache', 'options' => array( 'w3tc' ) ),
			array( 'slugs' => array( 'wp-super-cache' ), 'name' => 'WP Super Cache', 'options' => array( 'wpsupercache_', 'ossdl_' ) ),
			array( 'slugs' => array( 'wp-rocket' ), 'name' => 'WP Rocket', 'options' => array( 'wp_rocket_', 'rocket_', 'wpr_' ), 'tables' => array( 'wpr_' ) ),
			array( 'slugs' => array( 'sg-cachepress' ), 'name' => 'Speed Optimizer (SiteGround)', 'options' => array( 'siteground_optimizer' ) ),
			array( 'slugs' => array( 'wp-fastest-cache' ), 'name' => 'WP Fastest Cache', 'options' => array( 'wpfastestcache', 'wpfc' ) ),
			array( 'slugs' => array( 'hummingbird-performance' ), 'name' => 'Hummingbird', 'options' => array( 'wphb' ) ),
			array( 'slugs' => array( 'perfmatters' ), 'name' => 'Perfmatters', 'options' => array( 'perfmatters' ) ),
			array( 'slugs' => array( 'wp-optimize' ), 'name' => 'WP-Optimize', 'options' => array( 'wp-optimize-' ) ),
			array( 'slugs' => array( 'breeze' ), 'name' => 'Breeze', 'options' => array( 'breeze_' ) ),
			array( 'slugs' => array( 'cache-enabler' ), 'name' => 'Cache Enabler', 'options' => array( 'cache_enabler' ) ),
			array( 'slugs' => array( 'comet-cache' ), 'name' => 'Comet Cache', 'options' => array( 'comet_cache' ) ),
			array( 'slugs' => array( 'wp-smushit', 'wp-smush-pro' ), 'name' => 'Smush', 'options' => array( 'wp-smush-', 'wp_smush', 'smush_' ), 'tables' => array( 'smush_' ) ),
			array( 'slugs' => array( 'ewww-image-optimizer' ), 'name' => 'EWWW Image Optimizer', 'options' => array( 'ewww_image_optimizer' ), 'tables' => array( 'ewwwio_' ) ),
			array( 'slugs' => array( 'shortpixel-image-optimiser' ), 'name' => 'ShortPixel', 'options' => array( 'wp-short-pixel', 'shortpixel' ), 'tables' => array( 'shortpixel_' ) ),
			array( 'slugs' => array( 'imagify' ), 'name' => 'Imagify', 'options' => array( 'imagify' ), 'tables' => array( 'imagify_' ) ),
			array( 'slugs' => array( 'updraftplus' ), 'name' => 'UpdraftPlus', 'options' => array( 'updraft_', 'updraftplus' ) ),
			array( 'slugs' => array( 'duplicator' ), 'name' => 'Duplicator', 'options' => array( 'duplicator_' ), 'tables' => array( 'duplicator_' ) ),
			array( 'slugs' => array( 'contact-form-7' ), 'name' => 'Contact Form 7', 'options' => array( 'wpcf7' ) ),
			array( 'slugs' => array( 'wpforms-lite', 'wpforms' ), 'name' => 'WPForms', 'options' => array( 'wpforms' ), 'tables' => array( 'wpforms_' ) ),
			array( 'slugs' => array( 'ninja-forms' ), 'name' => 'Ninja Forms', 'options' => array( 'ninja_forms' ), 'tables' => array( 'nf3_' ) ),
			array( 'slugs' => array( 'gravityforms' ), 'name' => 'Gravity Forms', 'options' => array( 'gform_', 'gf_', 'rg_gforms', 'rg_form', 'gravityformsaddon' ), 'tables' => array( 'gf_', 'rg_' ) ),
			array( 'slugs' => array( 'formidable', 'formidable-pro' ), 'name' => 'Formidable Forms', 'options' => array( 'frm_', 'frmpro_' ), 'tables' => array( 'frm_' ) ),
			array( 'slugs' => array( 'fluentform' ), 'name' => 'Fluent Forms', 'options' => array( 'fluentform', '_fluentform_' ), 'tables' => array( 'fluentform_' ) ),
			array( 'slugs' => array( 'everest-forms' ), 'name' => 'Everest Forms', 'options' => array( 'everest_forms', 'everest-forms', 'evf_' ), 'tables' => array( 'evf_' ) ),
			array( 'slugs' => array( 'mailpoet' ), 'name' => 'MailPoet', 'options' => array( 'mailpoet' ), 'tables' => array( 'mailpoet_' ) ),
			array( 'slugs' => array( 'mailchimp-for-wp' ), 'name' => 'MC4WP', 'options' => array( 'mc4wp' ) ),
			array( 'slugs' => array( 'instagram-feed' ), 'name' => 'Smash Balloon Instagram Feed', 'options' => array( 'sbi_' ), 'tables' => array( 'sbi_' ) ),
			array( 'slugs' => array( 'custom-facebook-feed' ), 'name' => 'Smash Balloon Facebook Feed', 'options' => array( 'cff_' ), 'tables' => array( 'cff_' ) ),
			array( 'slugs' => array( 'custom-twitter-feeds' ), 'name' => 'Smash Balloon Twitter Feeds', 'options' => array( 'ctf_' ), 'tables' => array( 'ctf_' ) ),
			array( 'slugs' => array( 'feeds-for-youtube' ), 'name' => 'Smash Balloon YouTube Feeds', 'options' => array( 'sby_' ), 'tables' => array( 'sby_' ) ),
			array( 'slugs' => array( 'photo-gallery' ), 'name' => 'Photo Gallery', 'options' => array( 'bwg_' ), 'tables' => array( 'bwg_' ) ),
			array( 'slugs' => array( 'envira-gallery-lite', 'envira-gallery' ), 'name' => 'Envira Gallery', 'options' => array( 'envira_' ) ),
			array( 'slugs' => array( 'nextgen-gallery' ), 'name' => 'NextGEN Gallery', 'options' => array( 'ngg_', 'photocrati' ), 'tables' => array( 'ngg_' ) ),
			array( 'slugs' => array( 'custom-post-type-ui' ), 'name' => 'Custom Post Type UI', 'options' => array( 'cptui_' ) ),
			array( 'slugs' => array( 'advanced-custom-fields', 'advanced-custom-fields-pro' ), 'name' => 'Advanced Custom Fields', 'options' => array( 'acf_' ) ),
			array( 'slugs' => array( 'the-events-calendar' ), 'name' => 'The Events Calendar', 'options' => array( 'tribe_events' ), 'tables' => array( 'tec_' ) ),
			array( 'slugs' => array( 'redirection' ), 'name' => 'Redirection', 'options' => array( 'redirection_' ), 'tables' => array( 'redirection_' ) ),
			array( 'slugs' => array( 'tablepress' ), 'name' => 'TablePress', 'options' => array( 'tablepress' ) ),
			array( 'slugs' => array( 'wp-mail-smtp' ), 'name' => 'WP Mail SMTP', 'options' => array( 'wp_mail_smtp' ), 'tables' => array( 'wpmailsmtp_' ) ),
			array( 'slugs' => array( 'wpdiscuz' ), 'name' => 'wpDiscuz', 'options' => array( 'wpdiscuz' ) ),
			array( 'slugs' => array( 'wp-statistics' ), 'name' => 'WP Statistics', 'options' => array( 'wp_statistics' ), 'tables' => array( 'statistics_' ) ),
			array( 'slugs' => array( 'google-analytics-for-wordpress' ), 'name' => 'MonsterInsights', 'options' => array( 'monsterinsights' ) ),
			array( 'slugs' => array( 'google-site-kit' ), 'name' => 'Site Kit by Google', 'options' => array( 'googlesitekit' ) ),
			array( 'slugs' => array( 'akismet' ), 'name' => 'Akismet', 'options' => array( 'akismet' ) ),
			array( 'slugs' => array( 'classic-editor' ), 'name' => 'Classic Editor', 'options' => array( 'classic-editor-' ) ),
			array( 'slugs' => array( 'cookie-notice' ), 'name' => 'Cookie Notice', 'options' => array( 'cookie_notice' ) ),
			array( 'slugs' => array( 'complianz-gdpr', 'complianz-gdpr-premium' ), 'name' => 'Complianz', 'options' => array( 'cmplz' ), 'tables' => array( 'cmplz_' ) ),
			array( 'slugs' => array( 'cookie-law-info' ), 'name' => 'CookieYes', 'options' => array( 'cookielawinfo', 'cky_' ), 'tables' => array( 'cky_' ) ),
			array( 'slugs' => array( 'bbpress' ), 'name' => 'bbPress', 'options' => array( '_bbp_' ) ),
			array( 'slugs' => array( 'sfwd-lms' ), 'name' => 'LearnDash', 'options' => array( 'learndash', 'sfwd' ), 'tables' => array( 'learndash_' ), 'roles' => array( 'group_leader' ) ),
			array( 'slugs' => array( 'sensei-lms', 'woothemes-sensei' ), 'name' => 'Sensei LMS', 'options' => array( 'sensei', 'woothemes-sensei' ), 'tables' => array( 'sensei_lms_' ), 'roles' => array( 'teacher', 'guest_student', 'preview_student' ) ),
			array( 'slugs' => array( 'lifterlms' ), 'name' => 'LifterLMS', 'options' => array( 'lifterlms', 'llms_' ), 'tables' => array( 'lifterlms_' ), 'roles' => array( 'student', 'instructor', 'instructors_assistant', 'lms_manager' ) ),
			array( 'slugs' => array( 'tutor' ), 'name' => 'Tutor LMS', 'options' => array( 'tutor_' ), 'tables' => array( 'tutor_' ), 'roles' => array( 'tutor_instructor' ) ),
			array( 'slugs' => array( 'loco-translate' ), 'name' => 'Loco Translate', 'options' => array( 'loco_' ), 'roles' => array( 'translator' ) ),
			array( 'slugs' => array( 'learnpress' ), 'name' => 'LearnPress', 'options' => array( 'learn_press', 'learnpress' ), 'tables' => array( 'learnpress_' ), 'roles' => array( 'lp_teacher' ) ),
			array( 'slugs' => array( 'memberpress' ), 'name' => 'MemberPress', 'options' => array( 'mepr' ), 'tables' => array( 'mepr_' ) ),
			array( 'slugs' => array( 'easy-digital-downloads', 'easy-digital-downloads-pro' ), 'name' => 'Easy Digital Downloads', 'options' => array( 'edd_' ), 'tables' => array( 'edd_' ), 'roles' => array( 'shop_manager', 'shop_accountant', 'shop_worker', 'shop_vendor' ) ),
			array( 'slugs' => array( 'give' ), 'name' => 'GiveWP', 'options' => array( 'give_' ), 'tables' => array( 'give_' ), 'roles' => array( 'give_manager', 'give_accountant', 'give_worker', 'give_donor' ) ),
			array( 'slugs' => array( 'wp-job-manager' ), 'name' => 'WP Job Manager', 'options' => array( 'job_manager' ), 'roles' => array( 'employer' ) ),
			array( 'slugs' => array( 'dokan-lite' ), 'name' => 'Dokan', 'options' => array( 'dokan' ), 'tables' => array( 'dokan_' ), 'roles' => array( 'seller' ) ),
			array( 'slugs' => array( 'asgaros-forum' ), 'name' => 'Asgaros Forum', 'options' => array( 'asgarosforum' ), 'tables' => array( 'forum_' ) ),
			array( 'slugs' => array( 'contextual-related-posts' ), 'name' => 'Contextual Related Posts', 'options' => array( 'crp_' ), 'tables' => array( 'crp_' ) ),
			array( 'slugs' => array( 'independent-analytics' ), 'name' => 'Independent Analytics', 'options' => array( 'iawp_' ), 'tables' => array( 'independent_analytics_' ) ),
			array( 'slugs' => array( 'wordpress-beta-tester' ), 'name' => 'WordPress Beta Tester', 'options' => array( 'wp_beta_tester' ) ),
			array( 'slugs' => array( 'members' ), 'name' => 'Members', 'options' => array( 'members_' ) ),
			array( 'slugs' => array( 'user-role-editor' ), 'name' => 'User Role Editor', 'options' => array( 'ure_', 'user_role_editor' ) ),
			array( 'slugs' => array( 'ad-inserter' ), 'name' => 'Ad Inserter', 'options' => array( 'ad_inserter' ) ),
			array( 'slugs' => array( 'broken-link-checker' ), 'name' => 'Broken Link Checker', 'options' => array( 'wsblc_', 'blc_' ), 'tables' => array( 'blc_' ) ),
			array( 'slugs' => array( 'simple-history' ), 'name' => 'Simple History', 'options' => array( 'simple_history' ), 'tables' => array( 'simple_history' ) ),
			array( 'slugs' => array( 'megamenu' ), 'name' => 'Max Mega Menu', 'options' => array( 'megamenu' ) ),
			array( 'slugs' => array( 'code-snippets' ), 'name' => 'Code Snippets', 'options' => array( 'code_snippets' ), 'tables' => array( 'snippets' ) ),
			array( 'slugs' => array( 'insert-headers-and-footers' ), 'name' => 'WPCode', 'options' => array( 'wpcode', 'ihaf_' ) ),
			// Fernando Tellado's own plugins, whose prefixes are not their slugs.
			array( 'slugs' => array( 'vigilante' ), 'name' => 'Vigilant', 'options' => array( 'vigilante_' ), 'tables' => array( 'vigilante_' ) ),
			array( 'slugs' => array( 'vigia' ), 'name' => 'VigIA', 'options' => array( 'vigia_' ), 'tables' => array( 'vigia_' ) ),
			array( 'slugs' => array( 'ai-share-summarize' ), 'name' => 'SummarIA', 'options' => array( 'aiss_' ), 'tables' => array( 'aiss_' ) ),
			array( 'slugs' => array( 'terms-conditions-consent-log' ), 'name' => 'Terms & Conditions Consent Log', 'options' => array( 'tccl_' ), 'tables' => array( 'tccl_' ) ),
			array( 'slugs' => array( 'contributor-resume' ), 'name' => 'Contributor Résumé', 'options' => array( 'cresume_' ), 'tables' => array( 'cresume_' ) ),
			array( 'slugs' => array( 'scheduled-posts-showcase' ), 'name' => 'Scheduled Posts Showcase', 'options' => array( 'spscase_' ) ),
			array( 'slugs' => array( 'easy-actions-scheduler-cleaner-ayudawp' ), 'name' => 'Easy Actions Scheduler Cleaner', 'options' => array( 'easc_' ) ),
			array( 'slugs' => array( 'consent-overlay-for-divi-forms' ), 'name' => 'Consent Overlay for Divi Forms', 'options' => array( 'codf_' ) ),
			array( 'slugs' => array( 'autoresponse-sender-email-divi-form' ), 'name' => 'Autoresponse Sender Email for Divi Forms', 'options' => array( 'asedf_' ) ),
			array( 'slugs' => array( 'eu-withdrawal-compliance' ), 'name' => 'EU Withdrawal Compliance', 'options' => array( 'ayudawp_euw_' ) ),
			array( 'slugs' => array( 'post-visibility-control' ), 'name' => 'Post Visibility Control', 'options' => array( 'ayudawp_pvc_' ) ),
			array( 'slugs' => array( 'vindastore-order-preparation' ), 'name' => 'Vindastore Order Preparation', 'options' => array( 'vop_' ), 'roles' => array( 'vindastore_order_picker' ) ),
		);
	}

	/**
	 * Prefixes several plugins share, which are never attributed to any one.
	 *
	 * @return array Prefix => what shares it.
	 */
	private static function shared_prefixes() {
		return array(
			'fs_'                     => 'Freemius',
			'action_scheduler'        => 'Action Scheduler',
			'schema-actionscheduler_' => 'Action Scheduler',
			'as_has_'                 => 'Action Scheduler',
			'actionscheduler_'        => 'Action Scheduler',
			'et_'                     => 'Elegant Themes',
			'divi_'                   => 'Elegant Themes',
			'bsf_'                    => 'Brainstorm Force',
			'yith_'                   => 'YITH',
			'ayudawp_'                => 'AyudaWP',
			// LifterLMS uses "llms_", and so do the llms.txt plugins (Website
			// LLMs.txt, Advanced LLMs.txt Generator). Measured on a real site,
			// 15 Dec 2026: their settings were offered as LifterLMS leftovers.
			'llms_'                   => 'LifterLMS / llms.txt',
			// The task manager library Team Updraft bundles in UpdraftPlus and
			// WP-Optimize alike.
			'updraft_task_manager'    => 'UpdraftPlus / WP-Optimize',
			// The update cache of the EDD licensing SDK, which many commercial
			// plugins bundle; it is not Easy Digital Downloads itself.
			'edd_sl_'                 => 'EDD Software Licensing',
		);
	}

	/**
	 * Prefixes too generic to derive from a plugin directory name.
	 *
	 * @return string[]
	 */
	private static function stop_prefixes() {
		return array( 'wordpress', 'woo', 'plugin', 'plugins', 'theme', 'admin', 'core', 'site', 'user', 'post', 'page', 'cache', 'seo', 'forms', 'form', 'blocks', 'block', 'login' );
	}

	/**
	 * Installed plugins, by directory slug, with whether each is active.
	 *
	 * @return array Slug => array( 'name' => string, 'active' => bool, 'file' => string ).
	 */
	public static function installed_plugins() {
		if ( null !== self::$installed ) {
			return self::$installed;
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		self::$installed = array();

		foreach ( get_plugins() as $file => $data ) {
			$slug = self::slug_of( $file );

			self::$installed[ $slug ] = array(
				'name'   => isset( $data['Name'] ) && '' !== $data['Name'] ? $data['Name'] : $slug,
				'active' => is_plugin_active( $file ),
				'file'   => $file,
				'domain' => isset( $data['TextDomain'] ) ? (string) $data['TextDomain'] : '',
			);
		}

		return self::$installed;
	}

	/**
	 * The directory slug of a plugin file, or its file name for a single file.
	 *
	 * @param string $plugin_file Plugin basename, such as "dir/file.php".
	 * @return string
	 */
	public static function slug_of( $plugin_file ) {
		$plugin_file = (string) $plugin_file;
		$dir         = dirname( $plugin_file );

		return ( '.' === $dir || '' === $dir ) ? basename( $plugin_file, '.php' ) : $dir;
	}

	/**
	 * Forget what was computed, after a plugin is activated in this request.
	 */
	public static function reset() {
		self::$candidates = null;
		self::$installed  = null;
	}

	/**
	 * Every prefix this request can attribute, with its owner.
	 *
	 * @return array[] Each: prefix, kind, owner (slug or "theme:stylesheet"), name, derived, for (options|tables|roles).
	 */
	private static function candidates() {
		if ( null !== self::$candidates ) {
			return self::$candidates;
		}

		$installed = self::installed_plugins();
		$list      = array();

		// Known plugins first: installed or not, they say whose a name is.
		foreach ( self::known() as $entry ) {
			$kind  = self::ABSENT;
			$owner = $entry['slugs'][0];
			$name  = $entry['name'];

			foreach ( $entry['slugs'] as $slug ) {
				if ( isset( $installed[ $slug ] ) ) {
					$owner = $slug;
					$kind  = $installed[ $slug ]['active'] ? self::ACTIVE : self::INACTIVE;
					if ( self::ACTIVE === $kind ) {
						break;
					}
				}
			}

			foreach ( array( 'options', 'tables', 'roles' ) as $for ) {
				if ( empty( $entry[ $for ] ) ) {
					continue;
				}
				foreach ( $entry[ $for ] as $prefix ) {
					$list[] = array(
						'prefix'  => strtolower( $prefix ),
						'kind'    => $kind,
						'owner'   => $owner,
						'name'    => $name,
						'derived' => false,
						'for'     => $for,
						'exact'   => 'roles' === $for,
					);
				}
			}
		}

		// Then every installed plugin by its own directory and text domain.
		$stop = array_flip( self::stop_prefixes() );
		foreach ( $installed as $slug => $info ) {
			$kind  = $info['active'] ? self::ACTIVE : self::INACTIVE;
			$names = array_unique(
				array_filter(
					array(
						strtolower( $slug ),
						strtolower( str_replace( '-', '_', $slug ) ),
						strtolower( $info['domain'] ),
						strtolower( str_replace( '-', '_', $info['domain'] ) ),
					)
				)
			);
			foreach ( $names as $prefix ) {
				if ( strlen( $prefix ) < 4 || isset( $stop[ $prefix ] ) ) {
					continue;
				}
				foreach ( array( 'options', 'tables', 'roles' ) as $for ) {
					$list[] = array(
						'prefix'  => $prefix,
						'kind'    => $kind,
						'owner'   => $slug,
						'name'    => $info['name'],
						'derived' => true,
						'for'     => $for,
						'exact'   => false,
					);
				}
			}
		}

		// Must-use plugins are always active.
		if ( function_exists( 'get_mu_plugins' ) ) {
			foreach ( get_mu_plugins() as $file => $data ) {
				$base   = strtolower( basename( $file, '.php' ) );
				$prefix = str_replace( '-', '_', $base );
				if ( strlen( $prefix ) < 4 || isset( $stop[ $prefix ] ) ) {
					continue;
				}
				foreach ( array( 'options', 'tables' ) as $for ) {
					$list[] = array(
						'prefix'  => $prefix,
						'kind'    => self::ACTIVE,
						'owner'   => 'mu:' . $base,
						'name'    => isset( $data['Name'] ) && '' !== $data['Name'] ? $data['Name'] : $base,
						'derived' => true,
						'for'     => $for,
						'exact'   => false,
					);
				}
			}
		}

		// Themes: the active one and its parent are in use, the others are not.
		$in_use = array_unique( array( get_stylesheet(), get_template() ) );
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$kind   = in_array( $stylesheet, $in_use, true ) ? self::ACTIVE : self::INACTIVE;
			$prefix = strtolower( str_replace( '-', '_', $stylesheet ) );
			$label  = $theme->get( 'Name' ) ? $theme->get( 'Name' ) : $stylesheet;
			$found  = array( 'theme_mods_' . strtolower( $stylesheet ) );
			if ( strlen( $prefix ) >= 4 && ! isset( $stop[ $prefix ] ) ) {
				$found[] = $prefix;
				$found[] = strtolower( $stylesheet );
			}
			if ( 'generatepress' === $stylesheet ) {
				$found[] = 'generate_';
			}
			foreach ( array_unique( $found ) as $p ) {
				$list[] = array(
					'prefix'  => $p,
					'kind'    => $kind,
					'owner'   => 'theme:' . $stylesheet,
					'name'    => $label,
					'derived' => true,
					'for'     => 'options',
					'exact'   => false,
					'theme'   => true,
				);
			}
		}

		self::$candidates = $list;

		return $list;
	}

	/**
	 * Whether a name starts with a prefix at a word boundary.
	 *
	 * Known prefixes carry their own separator, so they only need to start the
	 * name. Derived ones ("vigia", from the directory) must be followed by a
	 * separator or the end, or "vigia" would claim "vigiant_options".
	 *
	 * @param string $name      Lowercased name.
	 * @param array  $candidate Candidate.
	 * @return bool
	 */
	private static function prefix_matches( $name, $candidate ) {
		$prefix = $candidate['prefix'];

		if ( $candidate['exact'] ) {
			return $name === $prefix;
		}

		if ( 0 !== strpos( $name, $prefix ) ) {
			return false;
		}

		if ( ! $candidate['derived'] ) {
			return true;
		}

		$next = substr( $name, strlen( $prefix ), 1 );

		return '' === $next || '_' === $next || '-' === $next;
	}

	/**
	 * Whose a name seems to be.
	 *
	 * @param string $name Option name, table name without prefix, or role.
	 * @param string $for  options, tables or roles.
	 * @return array {
	 *     @type string $kind   One of the class constants.
	 *     @type string $owner  Plugin slug, "theme:stylesheet", "mu:file" or ''.
	 *     @type string $name   Display name, or ''.
	 *     @type string $prefix The prefix that decided it, or ''.
	 *     @type bool   $theme  Whether the owner is a theme.
	 * }
	 */
	public static function owner_of( $name, $for = 'options' ) {
		$lower = strtolower( (string) $name );
		$none  = array(
			'kind'   => self::UNKNOWN,
			'owner'  => '',
			'name'   => '',
			'prefix' => '',
			'theme'  => false,
		);

		if ( 'options' === $for && self::is_core_option( (string) $name ) ) {
			$none['kind'] = self::CORE;
			return $none;
		}
		if ( 'tables' === $for && in_array( $lower, self::core_tables(), true ) ) {
			$none['kind'] = self::CORE;
			return $none;
		}

		$best_active = null;
		$best        = null;

		foreach ( self::candidates() as $candidate ) {
			if ( $candidate['for'] !== $for || ! self::prefix_matches( $lower, $candidate ) ) {
				continue;
			}
			if ( self::ACTIVE === $candidate['kind'] && ( ! $best_active || strlen( $candidate['prefix'] ) > strlen( $best_active['prefix'] ) ) ) {
				$best_active = $candidate;
			}
			if ( ! $best || strlen( $candidate['prefix'] ) > strlen( $best['prefix'] ) ) {
				$best = $candidate;
			}
		}

		// A shared prefix only loses to something more specific.
		if ( 'roles' !== $for ) {
			foreach ( self::shared_prefixes() as $prefix => $label ) {
				if ( 0 === strpos( $lower, $prefix ) && ( ! $best || strlen( $prefix ) >= strlen( $best['prefix'] ) ) && ! $best_active ) {
					return array(
						'kind'   => self::SHARED,
						'owner'  => '',
						'name'   => $label,
						'prefix' => $prefix,
						'theme'  => false,
					);
				}
			}
		}

		// Anything in use claims the name, even against a longer match.
		$pick = $best_active ? $best_active : $best;

		// The customizer settings of a theme that is no longer installed.
		if ( ! $pick && 'options' === $for && 0 === strpos( $lower, 'theme_mods_' ) && strlen( $lower ) > 11 ) {
			$stylesheet = substr( (string) $name, 11 );
			return array(
				'kind'   => self::ABSENT,
				'owner'  => 'theme:' . $stylesheet,
				'name'   => $stylesheet,
				'prefix' => 'theme_mods_' . strtolower( $stylesheet ),
				'theme'  => true,
			);
		}

		if ( ! $pick ) {
			return $none;
		}

		return array(
			'kind'   => $pick['kind'],
			'owner'  => $pick['owner'],
			'name'   => $pick['name'],
			'prefix' => $pick['prefix'],
			'theme'  => ! empty( $pick['theme'] ),
		);
	}

	/**
	 * Whether an owner, as stored by the autoload list, is in use right now.
	 *
	 * @param string $owner Plugin slug or "theme:stylesheet".
	 * @return bool
	 */
	public static function owner_in_use( $owner ) {
		$owner = (string) $owner;

		if ( 0 === strpos( $owner, 'theme:' ) ) {
			$stylesheet = substr( $owner, 6 );
			return in_array( $stylesheet, array( get_stylesheet(), get_template() ), true );
		}

		if ( 0 === strpos( $owner, 'mu:' ) ) {
			return true;
		}

		$installed = self::installed_plugins();

		return isset( $installed[ $owner ] ) && $installed[ $owner ]['active'];
	}

	/**
	 * Whether an owner, as stored by the autoload list, is installed at all.
	 *
	 * @param string $owner Plugin slug or "theme:stylesheet".
	 * @return bool
	 */
	public static function owner_installed( $owner ) {
		$owner = (string) $owner;

		if ( 0 === strpos( $owner, 'theme:' ) ) {
			return wp_get_theme( substr( $owner, 6 ) )->exists();
		}
		if ( 0 === strpos( $owner, 'mu:' ) ) {
			return true;
		}

		$installed = self::installed_plugins();

		return isset( $installed[ $owner ] );
	}

	/**
	 * Display name for an owner slug, even when it is not installed.
	 *
	 * @param string $owner Plugin slug or "theme:stylesheet".
	 * @return string
	 */
	public static function owner_label( $owner ) {
		$owner = (string) $owner;

		if ( 0 === strpos( $owner, 'theme:' ) ) {
			$theme = wp_get_theme( substr( $owner, 6 ) );
			return $theme->exists() ? $theme->get( 'Name' ) : substr( $owner, 6 );
		}

		$installed = self::installed_plugins();
		if ( isset( $installed[ $owner ] ) ) {
			return $installed[ $owner ]['name'];
		}

		foreach ( self::known() as $entry ) {
			if ( in_array( $owner, $entry['slugs'], true ) ) {
				return $entry['name'];
			}
		}

		return $owner;
	}

	/**
	 * Tables of this site, as SHOW TABLE STATUS reports them.
	 *
	 * Only this site's: on the main site of a network the prefix also matches
	 * the tables of every other site ("wp_" matches "wp_2_posts"), and those
	 * are not this site's to copy or to optimize. The network tables (users,
	 * sites) are added only when asked, for the network administrator's copy.
	 *
	 * @param bool $with_network Whether to include the network tables.
	 * @return array[] Each: name, short, rows, bytes, engine, free, core.
	 */
	public static function site_tables( $with_network = false ) {
		global $wpdb;

		$prefix = $wpdb->get_blog_prefix();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table status is live by nature; read once per scan.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );

		$network = array();
		if ( is_multisite() && $with_network ) {
			foreach ( array( 'users', 'usermeta', 'blogs', 'blogmeta', 'blog_versions', 'registration_log', 'signups', 'site', 'sitemeta' ) as $short ) {
				$network[ $wpdb->base_prefix . $short ] = $short;
			}
			foreach ( array_keys( $network ) as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
				$more = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ) );
				if ( $more ) {
					$rows = array_merge( (array) $rows, $more );
				}
			}
		}

		$out  = array();
		$seen = array();
		foreach ( (array) $rows as $row ) {
			if ( ! isset( $row->Name ) || isset( $seen[ $row->Name ] ) ) {
				continue;
			}
			$name = (string) $row->Name;

			if ( isset( $network[ $name ] ) ) {
				$short = $network[ $name ];
			} else {
				if ( 0 !== strpos( $name, $prefix ) ) {
					continue;
				}
				$short = substr( $name, strlen( $prefix ) );
				// Another site's table, or a network table read through the
				// main site's prefix.
				if ( is_multisite() && $prefix === $wpdb->base_prefix ) {
					if ( preg_match( '/^\d+_/', $short ) ) {
						continue;
					}
					if ( in_array( $short, array( 'users', 'usermeta', 'blogs', 'blogmeta', 'blog_versions', 'registration_log', 'signups', 'site', 'sitemeta' ), true ) ) {
						continue;
					}
				}
			}

			$seen[ $name ] = true;
			$out[]         = array(
				'name'   => $name,
				'short'  => $short,
				'rows'   => isset( $row->Rows ) ? (int) $row->Rows : 0,
				'bytes'  => (int) ( ( isset( $row->Data_length ) ? $row->Data_length : 0 ) + ( isset( $row->Index_length ) ? $row->Index_length : 0 ) ),
				'engine' => isset( $row->Engine ) ? (string) $row->Engine : '',
				'free'   => isset( $row->Data_free ) ? (int) $row->Data_free : 0,
				'core'   => in_array( $short, self::core_tables(), true ),
			);
		}

		return $out;
	}
}
