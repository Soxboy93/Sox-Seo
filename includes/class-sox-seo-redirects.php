<?php
/**
 * Redirect manager and 404 monitor.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Redirects {

	const DB_VERSION  = '2';
	const AUTO_OPTION = 'sox_seo_auto_redirects';
	const DAILY_HOOK  = 'sox_seo_daily';

	/**
	 * Term links before an edit, to compare after it.
	 *
	 * @var array<int,string>
	 */
	private static $old_term_links = array();

	public static function init() {
		if ( get_option( 'sox_seo_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
		if ( Sox_SEO_Options::get( 'redirects_enabled' ) ) {
			add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 1 );
			if ( Sox_SEO_Options::get( 'auto_redirects' ) ) {
				add_action( 'wp_trash_post', array( __CLASS__, 'on_trash' ) );
				add_action( 'before_delete_post', array( __CLASS__, 'on_trash' ) );
				add_action( 'untrashed_post', array( __CLASS__, 'on_untrash' ) );
				add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
				add_action( 'edit_terms', array( __CLASS__, 'before_term_edit' ), 10, 2 );
				add_action( 'edited_term', array( __CLASS__, 'after_term_edit' ), 10, 3 );
				add_action( 'pre_delete_term', array( __CLASS__, 'on_term_delete' ), 10, 2 );
			}
		}
		if ( Sox_SEO_Options::get( 'log_404' ) ) {
			add_action( 'template_redirect', array( __CLASS__, 'log_404' ), 99 );
		}
		add_action( self::DAILY_HOOK, array( __CLASS__, 'daily' ) );
		if ( ( is_admin() || wp_doing_cron() ) && ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Keep the 404 log small and useful.
	 */
	public static function daily() {
		global $wpdb;
		self::prune_noise();
		$wpdb->query( 'DELETE FROM ' . self::table_404() . ' WHERE last_hit < UTC_TIMESTAMP() - INTERVAL 60 DAY' ); // phpcs:ignore WordPress.DB
	}

	/* ---- Automatic redirects --------------------------------------------- */

	/**
	 * Path of a URL on this site, as redirects are stored.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function path_of( $url ) {
		return $url ? self::normalize( $url ) : '';
	}

	/**
	 * Where visitors to a removed post should go: a product's category, a
	 * post's category, a page's parent, or the home page.
	 *
	 * @param WP_Post $post Post.
	 * @return string URL.
	 */
	private static function fallback_target( $post ) {
		if ( 'product' === $post->post_type && taxonomy_exists( 'product_cat' ) ) {
			$terms = wp_get_post_terms( $post->ID, 'product_cat', array( 'orderby' => 'parent', 'order' => 'DESC' ) );
			foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
				if ( 'uncategorized' !== $term->slug ) {
					$link = get_term_link( $term );
					if ( ! is_wp_error( $link ) ) {
						return $link;
					}
				}
			}
			return function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' );
		}
		if ( 'post' === $post->post_type ) {
			$cats = get_the_category( $post->ID );
			if ( $cats ) {
				return get_category_link( $cats[0] );
			}
		}
		if ( $post->post_parent && 'publish' === get_post_status( $post->post_parent ) ) {
			return get_permalink( $post->post_parent );
		}
		return home_url( '/' );
	}

	/**
	 * @return array<string,int> Source path => post ID (0 for terms).
	 */
	private static function auto_list() {
		$list = get_option( self::AUTO_OPTION, array() );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * @param string $source Old address.
	 * @param string $target New address.
	 * @param int    $post_id Post it belonged to, 0 for a category.
	 */
	private static function add_auto( $source, $target, $post_id = 0 ) {
		$path = self::path_of( $source );
		if ( '' === $path || '/' === $path || self::path_of( $target ) === $path ) {
			return;
		}
		if ( true === self::add( $path, $target ) ) {
			$list          = self::auto_list();
			$list[ $path ] = (int) $post_id;
			update_option( self::AUTO_OPTION, array_slice( $list, -2000, null, true ), false );
		}
	}

	/**
	 * A published page or product is going to the trash, or being deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_trash( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, Sox_SEO_Meta::post_types(), true ) ) {
			return;
		}
		self::add_auto( get_permalink( $post ), self::fallback_target( $post ), $post->ID );
	}

	/**
	 * Restored from the trash: its address works again.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_untrash( $post_id ) {
		global $wpdb;
		$list = self::auto_list();
		foreach ( $list as $path => $owner ) {
			if ( (int) $owner === (int) $post_id ) {
				$wpdb->delete( self::table(), array( 'source' => $path ), array( '%s' ) ); // phpcs:ignore WordPress.DB
				unset( $list[ $path ] );
			}
		}
		update_option( self::AUTO_OPTION, $list, false );
	}

	/**
	 * A published page's address changed (new slug or new parent).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Post after the update.
	 * @param WP_Post $before  Post before the update.
	 */
	public static function on_post_updated( $post_id, $after, $before ) {
		if ( 'publish' !== $before->post_status || 'publish' !== $after->post_status ) {
			return;
		}
		if ( $after->post_name === $before->post_name && (int) $after->post_parent === (int) $before->post_parent ) {
			return;
		}
		if ( ! in_array( $after->post_type, Sox_SEO_Meta::post_types(), true ) ) {
			return;
		}
		$old = get_permalink( $before );
		$new = get_permalink( $after );
		if ( $old && $new && $old !== $new ) {
			self::add_auto( $old, $new, $post_id );
		}
	}

	/**
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function before_term_edit( $term_id, $taxonomy ) {
		if ( is_taxonomy_viewable( $taxonomy ) ) {
			$link = get_term_link( (int) $term_id, $taxonomy );
			if ( ! is_wp_error( $link ) ) {
				self::$old_term_links[ (int) $term_id ] = $link;
			}
		}
	}

	/**
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function after_term_edit( $term_id, $tt_id, $taxonomy ) {
		if ( empty( self::$old_term_links[ (int) $term_id ] ) ) {
			return;
		}
		clean_term_cache( (int) $term_id, $taxonomy );
		$new = get_term_link( (int) $term_id, $taxonomy );
		if ( ! is_wp_error( $new ) && $new !== self::$old_term_links[ (int) $term_id ] ) {
			self::add_auto( self::$old_term_links[ (int) $term_id ], $new );
		}
		unset( self::$old_term_links[ (int) $term_id ] );
	}

	/**
	 * A category is being deleted: send its visitors to its parent, or to
	 * the shop.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function on_term_delete( $term_id, $taxonomy ) {
		if ( ! is_taxonomy_viewable( $taxonomy ) ) {
			return;
		}
		$term = get_term( (int) $term_id, $taxonomy );
		$link = get_term_link( (int) $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) || is_wp_error( $link ) || ! $term->count ) {
			return;
		}
		$target = home_url( '/' );
		if ( $term->parent ) {
			$parent = get_term_link( (int) $term->parent, $taxonomy );
			$target = is_wp_error( $parent ) ? $target : $parent;
		} elseif ( 'product_cat' === $taxonomy && function_exists( 'wc_get_page_permalink' ) ) {
			$target = wc_get_page_permalink( 'shop' );
		}
		self::add_auto( $link, $target );
	}

	/**
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'sox_seo_redirects';
	}

	/**
	 * @return string
	 */
	public static function table_404() {
		global $wpdb;
		return $wpdb->prefix . 'sox_seo_404';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(191) NOT NULL,
			target text NOT NULL,
			code smallint(3) unsigned NOT NULL DEFAULT 301,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source (source)
		) {$charset};"
		);
		dbDelta(
			'CREATE TABLE ' . self::table_404() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url_hash char(32) NOT NULL,
			url text NOT NULL,
			referrer text NULL,
			hits bigint(20) unsigned NOT NULL DEFAULT 1,
			last_hit datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY last_hit (last_hit)
		) {$charset};"
		);
		update_option( 'sox_seo_db_version', self::DB_VERSION );
	}

	/**
	 * Normalise a URL or path to the form redirects are stored and matched in:
	 * a path with a leading slash, no trailing slash, no query string.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	public static function normalize( $url ) {
		$path = (string) wp_parse_url( trim( $url ), PHP_URL_PATH );
		$base = (string) wp_parse_url( home_url(), PHP_URL_PATH );
		if ( $base && '/' !== $base && 0 === strpos( $path, $base ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$path = '/' . trim( rawurldecode( $path ), '/' );
		return mb_substr( $path, 0, 191 );
	}

	public static function maybe_redirect() {
		global $wpdb;
		if ( is_admin() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = self::normalize( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
		if ( '/' === $path ) {
			return;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, target, code FROM ' . self::table() . ' WHERE source = %s', $path ) ); // phpcs:ignore WordPress.DB
		if ( ! $row ) {
			return;
		}
		// An automatic redirect stands in for a page that went away. If a
		// page now lives at that address again, show the page.
		if ( ! is_404() && isset( self::auto_list()[ $path ] ) ) {
			return;
		}
		$target = 0 === strpos( $row->target, '/' ) ? home_url( $row->target ) : $row->target;
		if ( self::normalize( $target ) === $path && wp_parse_url( $target, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return; // Would loop.
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET hits = hits + 1 WHERE id = %d', $row->id ) ); // phpcs:ignore WordPress.DB
		// Targets are entered by administrators and may point off-site.
		wp_redirect( esc_url_raw( $target ), (int) $row->code, 'Sox SEO' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public static function log_404() {
		global $wpdb;
		if ( ! is_404() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$url = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		if ( self::is_noise( $url ) ) {
			return;
		}
		// Most missing addresses are bots guessing at paths. Keep the ones
		// that matter: a link someone followed (it has a referrer), or a
		// search engine crawler asking for an address it knows.
		$agent    = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$referred = ! empty( $_SERVER['HTTP_REFERER'] );
		if ( ! $referred && ! preg_match( '/Googlebot|bingbot|YandexBot|DuckDuckBot|Applebot|Baiduspider|Google-InspectionTool/i', $agent ) ) {
			return;
		}
		$url      = mb_substr( $url, 0, 2000 );
		$referrer = isset( $_SERVER['HTTP_REFERER'] ) ? mb_substr( esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ), 0, 2000 ) : '';

		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				'INSERT INTO ' . self::table_404() . ' (url_hash, url, referrer, hits, last_hit) VALUES (%s, %s, %s, 1, %s)
				ON DUPLICATE KEY UPDATE hits = hits + 1, last_hit = VALUES(last_hit)', // phpcs:ignore WordPress.DB
				md5( $url ),
				$url,
				$referrer,
				current_time( 'mysql', true )
			)
		);

		// Keep the log bounded.
		if ( 1 === wp_rand( 1, 50 ) ) {
			$wpdb->query( 'DELETE FROM ' . self::table_404() . ' WHERE id NOT IN ( SELECT id FROM ( SELECT id FROM ' . self::table_404() . ' ORDER BY last_hit DESC LIMIT 1000 ) keep )' ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Whether a missing URL is a bot probing for weaknesses or a missing
	 * asset, as opposed to a page a visitor or search engine wanted.
	 *
	 * @param string $url Request URI.
	 * @return bool
	 */
	public static function is_noise( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		// Hidden files and folders: /.git/config, /.env.backup, /.aws/credentials.
		if ( preg_match( '#(^|/)\.[^/]#', $path ) ) {
			return true;
		}
		// Files, not pages.
		if ( preg_match( '#\.(?:php\d?|aspx?|jsp|cgi|js|css|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|eot|xml|rss|txt|json|ya?ml|sql|bak|old|zip|gz|tar|rar|log|ini|conf|env)$#i', $path ) ) {
			return true;
		}
		// Admin panels, APIs and folders of software this site does not run,
		// and the usual guesses at backups and old installs.
		return (bool) preg_match( '#^/(?:wp-admin|wp-includes|wp-content|wp-json|cgi-bin|api|admin|administrator|phpmyadmin|pma|vendor|actuator|_profiler|debug|console|server-status|owa|autodiscover|telescope|solr|druid|ipfs|files|uploads|sites|backup|backups|bak|bk|bc|old|new|test|tmp|temp|demo|dev|staging|wordpress|wp|blog/wp|cms|shop/wp|xmlrpc|ckeditor|fckeditor|filemanager|cpanel|webmail|install|setup|config|\.well-known/(?!assetlinks|apple-app))(?:/|$)#i', $path );
	}

	/**
	 * Remove bot probes and missing-asset entries from the 404 log.
	 *
	 * @return int Rows removed.
	 */
	public static function prune_noise() {
		global $wpdb;
		$removed = 0;
		foreach ( $wpdb->get_results( 'SELECT id, url FROM ' . self::table_404() ) as $row ) { // phpcs:ignore WordPress.DB
			if ( self::is_noise( $row->url ) ) {
				$wpdb->delete( self::table_404(), array( 'id' => (int) $row->id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
				$removed++;
			}
		}
		return $removed;
	}

	/**
	 * Add or replace a redirect.
	 *
	 * @param string $source Old URL or path.
	 * @param string $target New URL or path.
	 * @param int    $code   301, 302 or 307.
	 * @return true|WP_Error
	 */
	public static function add( $source, $target, $code = 301 ) {
		global $wpdb;
		$source = self::normalize( $source );
		$target = trim( $target );
		$code   = in_array( (int) $code, array( 301, 302, 307 ), true ) ? (int) $code : 301;

		if ( '/' === $source ) {
			return new WP_Error( 'sox_seo_redirect', __( 'The home page cannot be redirected.', 'sox-seo' ) );
		}
		if ( '' === $target ) {
			return new WP_Error( 'sox_seo_redirect', __( 'Enter a destination URL.', 'sox-seo' ) );
		}
		$target = 0 === strpos( $target, '/' ) ? '/' . ltrim( $target, '/' ) : esc_url_raw( $target );
		if ( '' === $target ) {
			return new WP_Error( 'sox_seo_redirect', __( 'The destination is not a valid URL.', 'sox-seo' ) );
		}
		if ( self::normalize( $target ) === $source && ( 0 === strpos( $target, '/' ) || wp_parse_url( $target, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return new WP_Error( 'sox_seo_redirect', __( 'Source and destination are the same page.', 'sox-seo' ) );
		}

		$wpdb->replace( // phpcs:ignore WordPress.DB
			self::table(),
			array(
				'source'  => $source,
				'target'  => $target,
				'code'    => $code,
				'created' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s' )
		);
		// A page cache may still hold the old "not found" page for this
		// address and would keep serving it instead of the redirect.
		foreach ( array( $source, trailingslashit( $source ) ) as $path ) {
			do_action( 'litespeed_purge_url', home_url( $path ) );
			if ( function_exists( 'rocket_clean_files' ) ) {
				rocket_clean_files( array( home_url( $path ) ) );
			}
		}

		// A URL with a redirect is no longer a 404 to chase.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table_404() . ' WHERE url LIKE %s', $wpdb->esc_like( $source ) . '%' ) ); // phpcs:ignore WordPress.DB
		return true;
	}

	/**
	 * @param int $id Redirect ID.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * @return array
	 */
	public static function all() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT 500' ); // phpcs:ignore WordPress.DB
	}

	/**
	 * @return array
	 */
	public static function top_404() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::table_404() . ' ORDER BY hits DESC, last_hit DESC LIMIT 100' ); // phpcs:ignore WordPress.DB
	}

	public static function clear_404() {
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . self::table_404() ); // phpcs:ignore WordPress.DB
	}
}
