<?php
/**
 * Counting and deleting what accumulates in the database.
 *
 * Two families. What WordPress already cleans on its own (expired transients,
 * the trash, auto-drafts), where the plugin only shows the figure and lets the
 * administrator bring the next run forward. And the four cleanups WordPress
 * never does (old revisions, spam, metadata of objects that no longer exist,
 * term relationships of deleted content), which are safe because nothing the
 * site uses goes with them, and each one says what it leaves out on purpose.
 *
 * Every deletion runs against a clock and in batches: an AJAX request that
 * runs out of time answers "more" and the screen calls again, and the
 * scheduled run hands the rest over to a single event a minute later. So a
 * site with half a million orphan rows is cleaned in steps instead of hitting
 * max_execution_time half way through a statement.
 *
 * Bulk deletes follow the rule of the folder for deleting many rows: a
 * DELETE ... LIMIT in a loop that stops when a pass makes no progress, so a
 * failed query (which returns 0 or false) ends the loop instead of asking for
 * the same rows forever.
 *
 * @package DietPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Core_Diet_Db_Cleanup {

	/** Rows per batch. */
	const BATCH = 200;

	/** Days a comment stays in spam before a scheduled run deletes it. */
	const SPAM_GRACE_DAYS = 15;

	/** Revision counts on offer in the card. */
	const KEEP_CHOICES = array( 1, 3, 5, 10 );

	/**
	 * Taxonomies registered for posts that relate terms with each other
	 * rather than with content (languages and translation groups of Polylang
	 * and WPML), plus link_category, whose objects live in wp_links.
	 */
	const SKIP_TAXONOMIES = array( 'link_category', 'language', 'term_language', 'post_translations', 'term_translations', 'translation_priority' );

	/** @var float Microtime at which the current run has to stop. */
	private static $deadline = 0.0;

	/**
	 * Start the clock for a run.
	 *
	 * @param int $seconds Seconds this run may take.
	 */
	public static function start_clock( $seconds ) {
		self::$deadline = microtime( true ) + max( 1, (int) $seconds );
	}

	/**
	 * Whether there is time left.
	 *
	 * @return bool
	 */
	private static function in_time() {
		return self::$deadline <= 0 || microtime( true ) < self::$deadline;
	}

	/**
	 * LIKE pattern of autosave names ("123-autosave-v1").
	 *
	 * @return string
	 */
	private static function autosave_like() {
		global $wpdb;
		return '%' . $wpdb->esc_like( '-autosave-v' ) . '%';
	}

	/**
	 * A revision count from the list, or 3.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	public static function sanitize_keep( $value ) {
		$value = is_numeric( $value ) ? (int) $value : 3;
		return in_array( $value, self::KEEP_CHOICES, true ) ? $value : 3;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Revisions
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Groups of revisions with something to delete.
	 *
	 * Autosaves are left out: they can hold unsaved changes of somebody who is
	 * editing right now. A revision whose entry no longer exists goes entirely.
	 *
	 * @param int $keep Revisions kept per entry.
	 * @return array[] Each: parent, total, orphan, excess.
	 */
	private static function revision_groups( $keep ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the cleanup card; nothing to cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.post_parent AS parent, COUNT(*) AS total, MAX(p.ID) AS present
				FROM {$wpdb->posts} r
				LEFT JOIN {$wpdb->posts} p ON p.ID = r.post_parent
				WHERE r.post_type = 'revision' AND r.post_name NOT LIKE %s
				GROUP BY r.post_parent
				HAVING total > %d OR present IS NULL",
				self::autosave_like(),
				$keep
			)
		);

		$groups = array();
		foreach ( (array) $rows as $row ) {
			if ( ! isset( $row->parent, $row->total ) ) {
				continue;
			}
			$orphan   = null === $row->present;
			$total    = (int) $row->total;
			$groups[] = array(
				'parent' => (int) $row->parent,
				'total'  => $total,
				'orphan' => $orphan,
				'excess' => $orphan ? $total : max( 0, $total - $keep ),
			);
		}

		return $groups;
	}

	/**
	 * What the revisions card shows.
	 *
	 * @param int $keep Revisions kept per entry.
	 * @return array
	 */
	public static function revisions_report( $keep ) {
		global $wpdb;

		$keep   = self::sanitize_keep( $keep );
		$groups = self::revision_groups( $keep );

		$count   = 0;
		$parents = 0;
		$orphans = 0;
		foreach ( $groups as $group ) {
			$count += $group['excess'];
			if ( $group['orphan'] ) {
				$orphans += $group['excess'];
			} elseif ( $group['excess'] > 0 ) {
				++$parents;
			}
		}

		usort(
			$groups,
			static function ( $a, $b ) {
				return $b['excess'] - $a['excess'];
			}
		);

		$top = array();
		foreach ( $groups as $group ) {
			if ( $group['orphan'] || $group['excess'] <= 0 ) {
				continue;
			}
			$top[] = array(
				'title' => get_the_title( $group['parent'] ),
				'total' => $group['total'],
			);
			if ( count( $top ) >= 3 ) {
				break;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the cleanup card.
		$all = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total, COUNT(DISTINCT post_parent) AS parents
				FROM {$wpdb->posts}
				WHERE post_type = 'revision' AND post_name NOT LIKE %s",
				self::autosave_like()
			)
		);

		return array(
			'keep'        => $keep,
			'count'       => $count,
			'parents'     => $parents,
			'orphans'     => $orphans,
			'top'         => $top,
			'all'         => $all ? (int) $all->total : 0,
			'all_parents' => $all ? (int) $all->parents : 0,
		);
	}

	/**
	 * Delete old revisions, keeping the latest ones of each entry.
	 *
	 * @param int $keep Revisions kept per entry.
	 * @return array { @type int $deleted Revisions deleted. @type bool $more Whether something is left. }
	 */
	public static function delete_revisions( $keep ) {
		global $wpdb;

		$keep    = self::sanitize_keep( $keep );
		$deleted = 0;

		foreach ( self::revision_groups( $keep ) as $group ) {
			if ( ! self::in_time() ) {
				return array(
					'deleted' => $deleted,
					'more'    => true,
				);
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IDs of one entry's revisions, newest first; read once per batch.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					WHERE post_type = 'revision' AND post_parent = %d AND post_name NOT LIKE %s
					ORDER BY post_date DESC, ID DESC",
					$group['parent'],
					self::autosave_like()
				)
			);

			$ids = array_map( 'intval', (array) $ids );
			if ( ! $group['orphan'] ) {
				$ids = array_slice( $ids, $keep );
			}

			foreach ( $ids as $id ) {
				if ( ! self::in_time() ) {
					return array(
						'deleted' => $deleted,
						'more'    => true,
					);
				}
				if ( wp_delete_post_revision( $id ) ) {
					++$deleted;
				}
			}
		}

		return array(
			'deleted' => $deleted,
			'more'    => false,
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Spam
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Comments marked as spam.
	 *
	 * @param int $older_than_days Only those older than this, or 0 for all.
	 * @return int
	 */
	public static function spam_count( $older_than_days = 0 ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the cleanup card.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'spam' AND comment_date_gmt < %s",
				self::spam_cutoff( $older_than_days )
			)
		);
	}

	/**
	 * Date before which spam is deleted.
	 *
	 * @param int $older_than_days Days, or 0 for everything.
	 * @return string GMT date.
	 */
	private static function spam_cutoff( $older_than_days ) {
		$days = max( 0, (int) $older_than_days );
		// A day ahead when there is no grace, so a comment stamped a few
		// seconds in the future by a clock out of step still counts.
		$time = $days ? time() - $days * DAY_IN_SECONDS : time() + DAY_IN_SECONDS;
		return gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * Delete spam comments for good.
	 *
	 * Only comment_approved = 'spam': order notes, editor notes and what other
	 * plugins store as comments are never spam, so they never match.
	 *
	 * @param int $older_than_days Only those older than this, or 0 for all.
	 * @return array See delete_revisions().
	 */
	public static function delete_spam( $older_than_days = 0 ) {
		global $wpdb;

		$cutoff  = self::spam_cutoff( $older_than_days );
		$deleted = 0;

		while ( self::in_time() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batch of IDs; each one is deleted through wp_delete_comment().
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'spam' AND comment_date_gmt < %s ORDER BY comment_ID LIMIT %d",
					$cutoff,
					self::BATCH
				)
			);
			if ( ! $ids ) {
				return array(
					'deleted' => $deleted,
					'more'    => false,
				);
			}

			$progress = 0;
			foreach ( $ids as $id ) {
				if ( wp_delete_comment( (int) $id, true ) ) {
					++$progress;
				}
				if ( ! self::in_time() ) {
					break;
				}
			}
			$deleted += $progress;

			if ( ! $progress ) {
				break;
			}
		}

		return array(
			'deleted' => $deleted,
			'more'    => self::spam_count( $older_than_days ) > 0,
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Metadata of objects that no longer exist
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Kinds of metadata, in the order of the card.
	 *
	 * On a network the users table and its metadata belong to the network, so
	 * user metadata is only on offer to whoever can manage the network.
	 *
	 * @param bool $for_schedule Whether it is for a scheduled run.
	 * @return string[]
	 */
	public static function meta_types( $for_schedule = false ) {
		$types = array( 'post', 'comment', 'term' );
		if ( ! is_multisite() || ( ! $for_schedule && current_user_can( 'manage_network_options' ) ) ) {
			$types[] = 'user';
		}
		return $types;
	}

	/**
	 * Orphan rows of one kind of metadata.
	 *
	 * ID 0 is left alone: some plugins store general data with it on purpose.
	 *
	 * @param string $type post, comment, term or user.
	 * @return int
	 */
	private static function meta_count( $type ) {
		global $wpdb;

		switch ( $type ) {
			case 'post':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the cleanup card.
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} o ON o.ID = m.post_id WHERE m.post_id > 0 AND o.ID IS NULL" );
			case 'comment':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the cleanup card.
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->commentmeta} m LEFT JOIN {$wpdb->comments} o ON o.comment_ID = m.comment_id WHERE m.comment_id > 0 AND o.comment_ID IS NULL" );
			case 'term':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the cleanup card.
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->termmeta} m LEFT JOIN {$wpdb->terms} o ON o.term_id = m.term_id WHERE m.term_id > 0 AND o.term_id IS NULL" );
			case 'user':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the cleanup card.
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} m LEFT JOIN {$wpdb->users} o ON o.ID = m.user_id WHERE m.user_id > 0 AND o.ID IS NULL" );
		}
		return 0;
	}

	/**
	 * What the metadata card shows.
	 *
	 * @return array
	 */
	public static function meta_report() {
		global $wpdb;

		$counts = array();
		$total  = 0;
		foreach ( self::meta_types() as $type ) {
			$counts[ $type ] = self::meta_count( $type );
			$total          += $counts[ $type ];
		}

		$keys = array();
		if ( ! empty( $counts['post'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Detail for the card, read once per scan.
			$rows = $wpdb->get_results( "SELECT m.meta_key AS meta_key, COUNT(*) AS n, SUM(LENGTH(m.meta_value)) AS bytes FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} o ON o.ID = m.post_id WHERE m.post_id > 0 AND o.ID IS NULL GROUP BY m.meta_key ORDER BY n DESC LIMIT 6" );
			foreach ( (array) $rows as $row ) {
				$keys[] = array(
					'key'   => (string) $row->meta_key,
					'count' => (int) $row->n,
					'bytes' => (int) $row->bytes,
				);
			}
		}

		$users = 0;
		if ( ! empty( $counts['user'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Detail for the card, read once per scan.
			$users = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT m.user_id) FROM {$wpdb->usermeta} m LEFT JOIN {$wpdb->users} o ON o.ID = m.user_id WHERE m.user_id > 0 AND o.ID IS NULL" );
		}

		return array(
			'counts' => $counts,
			'count'  => $total,
			'keys'   => $keys,
			'users'  => $users,
			'shown'  => self::meta_types(),
		);
	}

	/**
	 * Delete one batch of orphan metadata of one kind.
	 *
	 * @param string $type post, comment, term or user.
	 * @return int|false Rows deleted, or false on error.
	 */
	private static function meta_delete_batch( $type ) {
		global $wpdb;

		switch ( $type ) {
			case 'post':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk delete of rows whose post does not exist, in batches; no object to clean from the cache.
				return $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id > 0 AND post_id NOT IN ( SELECT ID FROM {$wpdb->posts} ) LIMIT %d", self::BATCH ) );
			case 'comment':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above, for comments.
				return $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id > 0 AND comment_id NOT IN ( SELECT comment_ID FROM {$wpdb->comments} ) LIMIT %d", self::BATCH ) );
			case 'term':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above, for terms.
				return $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE term_id > 0 AND term_id NOT IN ( SELECT term_id FROM {$wpdb->terms} ) LIMIT %d", self::BATCH ) );
			case 'user':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above, for users.
				return $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE user_id > 0 AND user_id NOT IN ( SELECT ID FROM {$wpdb->users} ) LIMIT %d", self::BATCH ) );
		}
		return false;
	}

	/**
	 * Delete orphan metadata.
	 *
	 * @param bool $for_schedule Whether it is a scheduled run (no user metadata on a network).
	 * @return array See delete_revisions().
	 */
	public static function delete_meta( $for_schedule = false ) {
		$deleted = 0;

		foreach ( self::meta_types( $for_schedule ) as $type ) {
			while ( true ) {
				if ( ! self::in_time() ) {
					return array(
						'deleted' => $deleted,
						'more'    => true,
					);
				}
				$rows = self::meta_delete_batch( $type );
				if ( ! $rows ) {
					break;
				}
				$deleted += (int) $rows;
				if ( $rows < self::BATCH ) {
					break;
				}
			}
		}

		return array(
			'deleted' => $deleted,
			'more'    => false,
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Term relationships of content that no longer exists
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Taxonomies whose relationships point at content: registered for a post
	 * type, and not one of the skipped ones. Those of deactivated plugins are
	 * not registered, so they never get here: while a plugin is off nobody can
	 * tell what its objects are.
	 *
	 * @return array Name => label.
	 */
	private static function content_taxonomies() {
		$types = get_post_types();
		$out   = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $taxonomy ) {
			if ( in_array( $name, self::SKIP_TAXONOMIES, true ) ) {
				continue;
			}
			if ( array_intersect( (array) $taxonomy->object_type, $types ) ) {
				$out[ $name ] = isset( $taxonomy->labels->name ) ? (string) $taxonomy->labels->name : $name;
			}
		}
		return $out;
	}

	/**
	 * What the relationships card shows.
	 *
	 * @return array { @type int $count To delete. @type array $by Label => count. @type array $kept Taxonomy => count. }
	 */
	public static function relationships_report() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the cleanup card.
		$rows = $wpdb->get_results( "SELECT tt.taxonomy AS taxonomy, COUNT(*) AS n FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id LEFT JOIN {$wpdb->posts} p ON p.ID = tr.object_id WHERE tr.object_id > 0 AND p.ID IS NULL GROUP BY tt.taxonomy ORDER BY n DESC" );

		$allowed = self::content_taxonomies();
		$count   = 0;
		$by      = array();
		$kept    = array();
		foreach ( (array) $rows as $row ) {
			$name = (string) $row->taxonomy;
			$n    = (int) $row->n;
			if ( isset( $allowed[ $name ] ) ) {
				$count            += $n;
				$by[ $allowed[ $name ] ] = $n;
			} else {
				$kept[ $name ] = $n;
			}
		}

		return array(
			'count' => $count,
			'by'    => $by,
			'kept'  => $kept,
		);
	}

	/**
	 * Delete orphan relationships and recount the terms they touched.
	 *
	 * @return array See delete_revisions().
	 */
	public static function delete_relationships() {
		global $wpdb;

		$deleted = 0;
		$more    = false;

		foreach ( array_keys( self::content_taxonomies() ) as $taxonomy ) {
			$touched = array();

			while ( true ) {
				if ( ! self::in_time() ) {
					$more = true;
					break;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batch of orphan pairs of one taxonomy.
				$pairs = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT tr.object_id AS object_id, tr.term_taxonomy_id AS tt_id
						FROM {$wpdb->term_relationships} tr
						INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
						LEFT JOIN {$wpdb->posts} p ON p.ID = tr.object_id
						WHERE tr.object_id > 0 AND p.ID IS NULL AND tt.taxonomy = %s
						LIMIT %d",
						$taxonomy,
						self::BATCH
					)
				);
				if ( ! $pairs ) {
					break;
				}

				$progress = 0;
				foreach ( $pairs as $pair ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The content is gone, so there is no object cache to clean; term counts are recalculated below.
					$done = $wpdb->delete(
						$wpdb->term_relationships,
						array(
							'object_id'        => (int) $pair->object_id,
							'term_taxonomy_id' => (int) $pair->tt_id,
						),
						array( '%d', '%d' )
					);
					if ( $done ) {
						$progress                        += (int) $done;
						$touched[ (int) $pair->tt_id ] = true;
					}
				}
				$deleted += $progress;

				if ( ! $progress || count( $pairs ) < self::BATCH ) {
					break;
				}
			}

			if ( $touched ) {
				wp_update_term_count_now( array_keys( $touched ), $taxonomy );
			}
			if ( $more ) {
				break;
			}
		}

		if ( $deleted ) {
			wp_cache_set_terms_last_changed();
		}

		return array(
			'deleted' => $deleted,
			'more'    => $more,
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * What WordPress already cleans
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Expired transients stored in the database.
	 *
	 * @return array { @type bool $external Kept in an object cache. @type int $expired. @type int $total. @type int|false $next. }
	 */
	public static function transients_report() {
		global $wpdb;

		$next = wp_next_scheduled( 'delete_expired_transients' );

		if ( wp_using_ext_object_cache() ) {
			return array(
				'external' => true,
				'expired'  => 0,
				'total'    => 0,
				'next'     => $next,
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the card, the same comparison delete_expired_transients() makes.
		$expired = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND option_value < %d",
				$wpdb->esc_like( '_transient_timeout_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' ) . '%',
				time()
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the card.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_timeout_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' ) . '%'
			)
		);

		return array(
			'external' => false,
			'expired'  => $expired,
			'total'    => $total,
			'next'     => $next,
		);
	}

	/**
	 * Bring forward the daily deletion of expired transients.
	 *
	 * @return array See delete_revisions().
	 */
	public static function delete_transients() {
		$before = self::transients_report();
		delete_expired_transients( true );
		$after = self::transients_report();

		return array(
			'deleted' => max( 0, $before['expired'] - $after['expired'] ),
			'more'    => false,
		);
	}

	/**
	 * Days WordPress keeps things in the trash.
	 *
	 * @return int 0 when the trash is off.
	 */
	public static function trash_days() {
		return defined( 'EMPTY_TRASH_DAYS' ) ? max( 0, (int) EMPTY_TRASH_DAYS ) : 30;
	}

	/**
	 * What the trash holds.
	 *
	 * The placeholders WooCommerce keeps in wp_posts for its own order tables
	 * are left out: the order lives elsewhere and WooCommerce deletes both.
	 *
	 * @return array { @type int $posts. @type array $types Label => count. @type int $comments. @type int $days. }
	 */
	public static function trash_report() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the card.
		$rows = $wpdb->get_results( "SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_status = 'trash' AND post_type <> 'shop_order_placehold' GROUP BY post_type ORDER BY n DESC" );

		$posts = 0;
		$types = array();
		foreach ( (array) $rows as $row ) {
			$n      = (int) $row->n;
			$posts += $n;
			$object = get_post_type_object( (string) $row->post_type );
			$label  = $object ? (string) $object->labels->name : (string) $row->post_type;

			$types[ $label ] = $n;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the card.
		$comments = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved = 'trash'" );

		return array(
			'posts'    => $posts,
			'types'    => $types,
			'comments' => $comments,
			'days'     => self::trash_days(),
		);
	}

	/**
	 * Empty the trash now: contents and comments, for good.
	 *
	 * @return array See delete_revisions().
	 */
	public static function empty_trash() {
		global $wpdb;

		$deleted = 0;

		while ( self::in_time() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batch of IDs; each goes through wp_delete_post().
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash' AND post_type <> 'shop_order_placehold' ORDER BY ID LIMIT %d", self::BATCH ) );
			if ( ! $ids ) {
				break;
			}
			$progress = 0;
			foreach ( $ids as $id ) {
				if ( wp_delete_post( (int) $id, true ) ) {
					++$progress;
				}
				if ( ! self::in_time() ) {
					break;
				}
			}
			$deleted += $progress;
			if ( ! $progress ) {
				break;
			}
		}

		while ( self::in_time() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batch of IDs; each goes through wp_delete_comment().
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'trash' ORDER BY comment_ID LIMIT %d", self::BATCH ) );
			if ( ! $ids ) {
				break;
			}
			$progress = 0;
			foreach ( $ids as $id ) {
				if ( wp_delete_comment( (int) $id, true ) ) {
					++$progress;
				}
				if ( ! self::in_time() ) {
					break;
				}
			}
			$deleted += $progress;
			if ( ! $progress ) {
				break;
			}
		}

		$left = self::trash_report();

		return array(
			'deleted' => $deleted,
			'more'    => ( $left['posts'] + $left['comments'] ) > 0 && ! self::in_time(),
		);
	}

	/**
	 * Auto-drafts older than a week, which WordPress deletes daily.
	 *
	 * Younger ones are never offered: they can belong to somebody who is
	 * writing right now.
	 *
	 * @return array { @type int $count. @type int|false $next. }
	 */
	public static function auto_drafts_report() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count, the same condition as wp_delete_auto_drafts().
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND DATE_SUB( NOW(), INTERVAL 7 DAY ) > post_date" );

		return array(
			'count' => $count,
			'next'  => wp_next_scheduled( 'wp_scheduled_auto_draft_delete' ),
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Tables
	 * ---------------------------------------------------------------------
	 */

	/**
	 * MyISAM tables of this site with space to give back.
	 *
	 * InnoDB reuses the space of deleted rows by itself, so it is never
	 * offered: rebuilding it locks the table and rarely shrinks it.
	 *
	 * @param array[] $tables Output of Core_Diet_Db_Inventory::site_tables().
	 * @return array { @type array $myisam Names. @type int $free Bytes. @type int $innodb Count. }
	 */
	public static function optimize_report( $tables ) {
		$myisam = array();
		$free   = 0;
		$innodb = 0;
		foreach ( $tables as $table ) {
			if ( 'MyISAM' === $table['engine'] && $table['free'] > 0 ) {
				$myisam[] = $table['name'];
				$free    += $table['free'];
			} elseif ( 'InnoDB' === $table['engine'] ) {
				++$innodb;
			}
		}
		return array(
			'myisam' => $myisam,
			'free'   => $free,
			'innodb' => $innodb,
		);
	}

	/**
	 * Optimize the MyISAM tables with free space.
	 *
	 * The names come from the server's own list of this site's tables, never
	 * from the request.
	 *
	 * @return array { @type int $deleted Tables optimized. @type bool $more. @type int $bytes Freed. }
	 */
	public static function optimize_tables() {
		global $wpdb;

		$report = self::optimize_report( Core_Diet_Db_Inventory::site_tables() );
		$done   = 0;
		foreach ( $report['myisam'] as $name ) {
			if ( ! self::in_time() ) {
				break;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- OPTIMIZE of a MyISAM table of this site, by its name from SHOW TABLE STATUS.
			if ( false !== $wpdb->query( $wpdb->prepare( 'OPTIMIZE TABLE %i', $name ) ) ) {
				++$done;
			}
		}

		return array(
			'deleted' => $done,
			'more'    => $done < count( $report['myisam'] ),
			'bytes'   => $report['free'],
		);
	}
}
