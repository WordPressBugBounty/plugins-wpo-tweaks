<?php
/**
 * Page cache invalidation.
 *
 * Selective where it is cheap and obvious, total where guessing would be worse
 * than rebuilding. "Cache did not clear after I published" is the single most
 * common complaint in every page cache plugin's support forum, so the bias
 * here is deliberate: purge more than strictly necessary rather than leave a
 * stale page behind.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Cache_Purge {

	/** @var Core_Diet_Cache_Settings */
	private $settings;

	/** @var bool Whether the whole cache is already due to be emptied when this request ends. */
	private $purge_all_pending = false;

	/** @var array Post types with a post changed before they were registered, as name => true. */
	private $unregistered = array();

	/**
	 * Constructor.
	 *
	 * @param Core_Diet_Cache_Settings $settings Module settings.
	 */
	public function __construct( Core_Diet_Cache_Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register the invalidation hooks.
	 */
	public function init() {
		// Content.
		add_action( 'transition_post_status', array( $this, 'on_post_transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'on_post_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_post_deleted' ) );

		// Comments.
		add_action( 'comment_post', array( $this, 'on_comment_post' ), 10, 2 );
		add_action( 'transition_comment_status', array( $this, 'on_comment_transition' ), 10, 3 );
		add_action( 'edit_comment', array( $this, 'on_comment_edited' ) );
		add_action( 'deleted_comment', array( $this, 'on_comment_edited' ) );

		// Taxonomies. The archive has to be purged twice, before and after,
		// for the same reason a renamed post purges its old permalink: once
		// the slug has changed or the term is gone, nothing can name the
		// address the old page was cached under, and nothing would ever
		// regenerate it either.
		add_action( 'edit_terms', array( $this, 'on_term_editing' ), 10, 2 );
		add_action( 'pre_delete_term', array( $this, 'on_term_deleting' ), 10, 2 );
		add_action( 'edited_term', array( $this, 'on_term_changed' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'on_term_changed' ), 10, 3 );

		// Widgets. sidebars_widgets only changes when one is added, moved or
		// removed; editing what a widget says rewrites its own widget_* option
		// and used to leave every page that shows it stale. Block based
		// widgets all live in widget_block, so the prefix covers both editors.
		add_action( 'updated_option', array( $this, 'on_option_updated' ) );

		// Anything that changes every page at once. Cheap and safe: refining
		// these into selective purges is a job for a later version, and getting
		// it wrong costs far more than a rebuilt cache.
		foreach ( array(
			'switch_theme',
			'customize_save_after',
			'wp_update_nav_menu',
			// Until 3.7.3 deleting a menu reached the home page only, by way of
			// its term; nav_menu has no archive and those hooks now skip it.
			'wp_delete_nav_menu',
			'update_option_sidebars_widgets',
			'activated_plugin',
			'deactivated_plugin',
			'upgrader_process_complete',
			'permalink_structure_changed',
			'update_option_home',
			'update_option_siteurl',
			'update_option_blogname',
			'update_option_blogdescription',
			'update_option_show_on_front',
			'update_option_page_on_front',
			'update_option_page_for_posts',
		) as $hook ) {
			add_action( $hook, array( $this, 'purge_all' ) );
		}

		/*
		 * A store that leaves "coming soon" mode renders different HTML on every
		 * URL. WooCommerce publishes this change but has no way to tell us, so
		 * the options themselves are the signal. In "store pages only" mode the
		 * rest of the site is cached, so a page that becomes the shop, the cart,
		 * the checkout, the terms or the coming soon page (the list
		 * WCAdminHelper::is_current_page_store_page() checks) would otherwise
		 * keep its public copy until it expired. Both the update and the first
		 * write, which goes through add_option() and fires another hook.
		 */
		foreach ( array( 'coming_soon', 'store_pages_only', 'shop_page_id', 'cart_page_id', 'checkout_page_id', 'terms_page_id', 'coming_soon_page_id' ) as $name ) {
			add_action( 'update_option_woocommerce_' . $name, array( $this, 'purge_all' ) );
			add_action( 'add_option_woocommerce_' . $name, array( $this, 'purge_all' ) );
		}

		// Public API.
		add_action( 'dietpress_cache_purge_all', array( $this, 'purge_all' ) );

		// Scheduled cleanup.
		add_action( Core_Diet_Cache::CRON_HOOK, array( $this, 'collect_garbage' ) );
	}

	/**
	 * Empty the whole cache.
	 *
	 * @return int Files deleted.
	 */
	public function purge_all() {
		return Core_Diet_Cache_Store::purge_all();
	}

	/**
	 * Whether the address of a post or a term can be worked out yet.
	 *
	 * Not before init. $wp_rewrite does not exist until wp-settings.php creates
	 * it, after plugins_loaded, and the link functions call it: get_term_link(),
	 * get_author_posts_url(), get_year_link() and the permalink of a page all end
	 * in a fatal error before that. WPML deleting terms from an upgrade routine on
	 * plugins_loaded took sites down this way. Between the two, the link that
	 * comes out is not the address the copy was stored under either: core
	 * registers its own taxonomies without rewrite rules until init
	 * (create_initial_taxonomies(), wp-includes/taxonomy.php:30 in 7.1.4), and
	 * plugins register theirs on init.
	 *
	 * Not on init itself either until core has registered them again, on
	 * priority 0 (wp-includes/default-filters.php:683 in 7.1.4). Up to 3.7.3 a
	 * category changed from a callback on a negative priority got ?cat=N for a
	 * link, and the archive stored under its pretty address stayed served while
	 * the front page was emptied in its place. Priority 0 counts as too early as
	 * well: a callback there may run before core's, or after it.
	 *
	 * @return bool
	 */
	private function links_ready() {
		if ( ! did_action( 'init' ) ) {
			return false;
		}

		if ( ! doing_action( 'init' ) ) {
			return true;
		}

		global $wp_filter;

		return isset( $wp_filter['init'] ) && $wp_filter['init'] instanceof WP_Hook && $wp_filter['init']->current_priority() > 0;
	}

	/**
	 * Decide at the end of the request on a post type that is not registered yet.
	 *
	 * Plugins register their post types on init, and WooCommerce its products
	 * on priority 5. A product deleted before that was taken for something with
	 * no public pages, and nothing was purged (pending since 3.7.2). Treating
	 * every unknown type as public would be worse: a plugin that writes its
	 * private log entries on plugins_loaded would empty the cache on every
	 * request. So the name is kept, and when the request ends, with every type
	 * registered, a public one empties the whole cache, the same as any other
	 * change made before init (purge_all_at_shutdown()). A request that stops
	 * before init never learns what the type was, and leaves the copies to
	 * expire.
	 *
	 * Terms do not need this: core refuses to edit or delete a term of a
	 * taxonomy that is not registered yet, because term_exists() asks
	 * get_terms(), which returns an error for it (wp-includes/taxonomy.php:1347
	 * in 7.1.4), and wp_update_term() checks the taxonomy itself.
	 *
	 * @param string $type Post type name.
	 */
	private function decide_at_shutdown( $type ) {
		// Once WordPress has loaded, a type nobody registered never will be.
		if ( did_action( 'wp_loaded' ) || '' === $type ) {
			return;
		}

		if ( ! $this->unregistered ) {
			add_action( 'shutdown', array( $this, 'purge_for_unregistered' ), 0 );
		}

		$this->unregistered[ $type ] = true;
	}

	/**
	 * Empty the whole cache if a post type changed before it was registered is public.
	 *
	 * Shutdown priority 0, like purge_all_at_shutdown(), ahead of the flush that
	 * stores the page of this very request.
	 */
	public function purge_for_unregistered() {
		$types              = array_keys( $this->unregistered );
		$this->unregistered = array();

		// The other path is emptying everything at this same priority already.
		if ( $this->purge_all_pending ) {
			return;
		}

		foreach ( $types as $type ) {
			$object = get_post_type_object( $type );
			if ( $object && ( $object->public || $object->publicly_queryable ) ) {
				$this->purge_all_pending = true;
				$this->purge_all();
				return;
			}
		}
	}

	/**
	 * Empty the whole cache when this request ends.
	 *
	 * For a change to public content made before its pages can be named. Leaving
	 * it alone would keep the old copy served until it expires, and a change
	 * nobody can locate is what a full purge is for. Once per request, and at
	 * the end of it, so a routine that changes hundreds of terms empties the
	 * cache once and after its last change, not halfway through. Core hooks
	 * shutdown long before any plugin loads (wp-settings.php:166), so it also
	 * runs for a request that stops before init. Priority 0, ahead of the flush
	 * on priority 1 that stores the page of this very request, which was built
	 * after the change.
	 */
	private function purge_all_at_shutdown() {
		if ( $this->purge_all_pending ) {
			return;
		}

		$this->purge_all_pending = true;
		add_action( 'shutdown', array( $this, 'purge_all' ), 0 );
	}

	/**
	 * Purge one URL, its pagination and its comment pagination.
	 *
	 * @param string $url Absolute URL on this site.
	 * @return int Files deleted.
	 */
	public function purge_url( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return 0;
		}

		$dir = Core_Diet_Cache_Store::dir_for_url( $url );
		if ( ! $dir ) {
			return 0;
		}

		return Core_Diet_Cache_Store::delete_variants( $dir );
	}

	/**
	 * Purge a post and everything that lists it.
	 *
	 * @param int|WP_Post $post Post ID or object.
	 * @return int Files deleted.
	 */
	public function purge_post( $post ) {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return 0;
		}

		// Before init no link can be built (see links_ready()), so the whole cache
		// goes instead. The comment hooks reach this without asking whether the
		// post is public, which is asked here so as not to empty it for nothing.
		if ( ! $this->links_ready() ) {
			if ( $this->is_public_post( $post ) ) {
				$this->purge_all_at_shutdown();
			}
			return 0;
		}

		$deleted = 0;

		foreach ( $this->get_post_urls( $post ) as $url ) {
			$deleted += $this->purge_url( $url );
		}

		/**
		 * Fires after a post's cached pages have been purged.
		 *
		 * @param int $post_id Post ID.
		 */
		do_action( 'dietpress_cache_purged_post', $post->ID );

		return $deleted;
	}

	/**
	 * Every front-end URL that shows a given post.
	 *
	 * @param WP_Post $post Post object.
	 * @return array Absolute URLs.
	 */
	private function get_post_urls( WP_Post $post ) {
		$urls = array();

		$permalink = get_permalink( $post );
		if ( $permalink ) {
			$urls[] = $permalink;
		}

		// The front page and the posts page both list it.
		$urls[] = home_url( '/' );

		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page && 'page' === get_option( 'show_on_front' ) ) {
			$link = get_permalink( $posts_page );
			if ( $link ) {
				$urls[] = $link;
			}
		}

		// Its post type archive.
		$archive = get_post_type_archive_link( $post->post_type );
		if ( $archive ) {
			$urls[] = $archive;
		}

		// Its author archive.
		if ( $post->post_author ) {
			$author = get_author_posts_url( (int) $post->post_author );
			if ( $author ) {
				$urls[] = $author;
			}
		}

		// Every archive of every term it belongs to. What gives a taxonomy an
		// archive is being viewable, not being public, and it is the same test
		// the term hooks make.
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( ! is_taxonomy_viewable( $taxonomy ) ) {
				continue;
			}
			$terms = get_the_terms( $post, $taxonomy->name );
			if ( ! is_array( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) ) {
					$urls[] = $link;
				}
			}
		}

		// Date archives, which only exist for posts.
		if ( 'post' === $post->post_type ) {
			$year  = (int) get_the_time( 'Y', $post );
			$month = (int) get_the_time( 'm', $post );
			if ( $year ) {
				$urls[] = get_year_link( $year );
				if ( $month ) {
					$urls[] = get_month_link( $year, $month );
				}
			}
		}

		/**
		 * Filter the URLs purged along with a post.
		 *
		 * @param array   $urls Absolute URLs.
		 * @param WP_Post $post Post being purged.
		 */
		$urls = apply_filters( 'dietpress_cache_post_urls', $urls, $post );

		return array_values( array_unique( array_filter( $urls ) ) );
	}

	/**
	 * Purge when a post enters or leaves the published state.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Previous status.
	 * @param WP_Post $post       Post object.
	 */
	public function on_post_transition( $new_status, $old_status, $post ) {
		if ( ! $this->is_public_post( $post ) ) {
			return;
		}
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}
		$this->purge_post( $post );
	}

	/**
	 * Purge the previous permalink when a post moves.
	 *
	 * Renaming a slug leaves the old URL cached and still being served, which
	 * reads to the site owner as "the plugin ignored my change". The old
	 * address has to be purged explicitly because nothing else will ever
	 * regenerate it.
	 *
	 * @param int     $post_id     Post ID.
	 * @param WP_Post $post_after  Post after the update.
	 * @param WP_Post $post_before Post before the update.
	 */
	public function on_post_updated( $post_id, $post_after, $post_before ) {
		if ( ! $this->is_public_post( $post_after ) ) {
			return;
		}

		$moved = $post_after->post_name !== $post_before->post_name
			|| $post_after->post_parent !== $post_before->post_parent
			|| $post_after->post_type !== $post_before->post_type;

		if ( ! $moved ) {
			return;
		}

		if ( ! $this->links_ready() ) {
			$this->purge_all_at_shutdown();
			return;
		}

		$old = get_permalink( $post_before );
		if ( $old ) {
			$this->purge_url( $old );
		}
	}

	/**
	 * Purge when a post is deleted for good.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_post_deleted( $post_id ) {
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post && $this->is_public_post( $post ) ) {
			$this->purge_post( $post );
		}
	}

	/**
	 * Purge the commented post when the comment is published straight away.
	 *
	 * A comment held for moderation does not purge anything: an open comment
	 * form is a flood vector, and a spam wave would rebuild the same page
	 * hundreds of times. The commenter still sees their own notice, because
	 * WordPress sends them back with unapproved and moderation-hash in the URL
	 * and those parameters can never be added to the ignore list.
	 *
	 * @param int        $comment_id       Comment ID.
	 * @param int|string $comment_approved 1 when already approved.
	 */
	public function on_comment_post( $comment_id, $comment_approved ) {
		if ( 1 !== (int) $comment_approved ) {
			return;
		}
		$comment = get_comment( $comment_id );
		if ( $comment ) {
			$this->purge_post( (int) $comment->comment_post_ID );
		}
	}

	/**
	 * Purge when a comment is approved, unapproved, spammed or trashed.
	 *
	 * @param string     $new_status New status.
	 * @param string     $old_status Previous status.
	 * @param WP_Comment $comment    Comment object.
	 */
	public function on_comment_transition( $new_status, $old_status, $comment ) {
		if ( $comment instanceof WP_Comment ) {
			$this->purge_post( (int) $comment->comment_post_ID );
		}
	}

	/**
	 * Purge when a comment is edited or deleted.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public function on_comment_edited( $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( $comment ) {
			$this->purge_post( (int) $comment->comment_post_ID );
		}
	}

	/**
	 * Purge a term's current archive before the term is edited.
	 *
	 * Hooked to edit_terms, which fires before the row is written, so the link
	 * still resolves to the address the cached page lives at. edited_term, the
	 * one that fires afterwards, can only ever name the new one.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function on_term_editing( $term_id, $taxonomy ) {
		$this->purge_term_archive( $term_id, $taxonomy );
	}

	/**
	 * Purge a term's archive before the term is deleted.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function on_term_deleting( $term_id, $taxonomy ) {
		$this->purge_term_archive( $term_id, $taxonomy );
	}

	/**
	 * Purge one term archive, when the term still has a resolvable link.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy name.
	 * @return int Files deleted.
	 */
	private function purge_term_archive( $term_id, $taxonomy ) {
		if ( ! $this->may_purge_term( $taxonomy ) ) {
			return 0;
		}

		$link = get_term_link( (int) $term_id, (string) $taxonomy );

		return is_wp_error( $link ) ? 0 : $this->purge_url( $link );
	}

	/**
	 * Whether a term's pages may be purged by their address on this request.
	 *
	 * Not for a taxonomy with no archive of its own: WPML keeps the translation
	 * priority of its posts in a private one, and a page that does not exist was
	 * never cached. Not before init either (see links_ready()), when the whole
	 * cache is emptied at the end of the request instead.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private function may_purge_term( $taxonomy ) {
		if ( ! is_taxonomy_viewable( (string) $taxonomy ) ) {
			return false;
		}

		if ( ! $this->links_ready() ) {
			$this->purge_all_at_shutdown();
			return false;
		}

		return true;
	}

	/**
	 * Purge everything when a widget's own option is rewritten.
	 *
	 * A widget can appear on every page of the site, so there is nothing
	 * cheaper to purge than all of it, which is the same call the rest of the
	 * site-wide changes make.
	 *
	 * @param string $option Option name that was just updated.
	 */
	public function on_option_updated( $option ) {
		if ( 0 === strpos( (string) $option, 'widget_' ) ) {
			$this->purge_all();
		}
	}

	/**
	 * Purge a term archive when the term changes.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy name.
	 */
	public function on_term_changed( $term_id, $tt_id, $taxonomy ) {
		if ( ! $this->may_purge_term( $taxonomy ) ) {
			return;
		}

		$link = get_term_link( (int) $term_id, (string) $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			$this->purge_url( $link );
		}

		// The term may be listed on the front page too (a category widget, a
		// menu with a counter), and there is no cheap way to know.
		$this->purge_url( home_url( '/' ) );
	}

	/**
	 * Whether a post is the kind of thing that has a public URL.
	 *
	 * @param mixed $post Post object.
	 * @return bool
	 */
	private function is_public_post( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return false;
		}
		if ( 'nav_menu_item' === $post->post_type ) {
			return false;
		}

		$type = get_post_type_object( $post->post_type );
		if ( ! $type ) {
			$this->decide_at_shutdown( (string) $post->post_type );
			return false;
		}

		return $type->public || $type->publicly_queryable;
	}

	/**
	 * Scheduled cleanup: expired pages, abandoned temporary files, empty dirs.
	 */
	public function collect_garbage() {
		Core_Diet_Cache_Store::collect_garbage( $this->settings->get_ttl() );
		update_option( 'core_diet_cache_last_gc', time(), false );
	}

}

if ( ! function_exists( 'dietpress_purge_page_cache' ) ) {
	/**
	 * Purge the page cache: one URL, or everything.
	 *
	 * Public helper for other plugins and for site-specific code.
	 *
	 * @param string|null $url Absolute URL, or null for the whole cache.
	 * @return int Files deleted.
	 */
	function dietpress_purge_page_cache( $url = null ) {
		if ( ! class_exists( 'Core_Diet_Cache_Store' ) ) {
			return 0;
		}

		if ( null === $url ) {
			return Core_Diet_Cache_Store::purge_all();
		}

		$dir = Core_Diet_Cache_Store::dir_for_url( $url );

		return $dir ? Core_Diet_Cache_Store::delete_variants( $dir ) : 0;
	}
}
