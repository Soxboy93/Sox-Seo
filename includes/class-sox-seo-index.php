<?php
/**
 * Index monitor: asks Google, page by page, whether each page of the site
 * is in its index, and why not when it is not.
 *
 * Google answers through Search Console's URL Inspection, a few seconds per
 * page and up to 2,000 pages a day, so a full check runs in the background
 * in small steps once a week.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Index {

	const OPTION     = 'sox_seo_index';
	const QUEUE      = 'sox_seo_index_queue';
	const WEEK_HOOK  = 'sox_seo_index_scan';
	const STEP_HOOK  = 'sox_seo_index_step';
	const LOCK       = 'sox_seo_index_lock';
	const PER_STEP   = 8;
	const INDEXED    = 'Submitted and indexed';

	public static function init() {
		add_action( self::WEEK_HOOK, array( __CLASS__, 'start' ) );
		add_action( self::STEP_HOOK, array( __CLASS__, 'step' ) );
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		$scheduled = wp_next_scheduled( self::WEEK_HOOK );
		$wanted    = Sox_SEO_Options::get( 'index_monitor' ) && Sox_SEO_GSC::is_connected();
		if ( $wanted && ! $scheduled ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'weekly', self::WEEK_HOOK );
		} elseif ( ! $wanted && $scheduled ) {
			wp_clear_scheduled_hook( self::WEEK_HOOK );
		}
	}

	/**
	 * What each of Google's answers means and what to do about it.
	 *
	 * @return array<string,string>
	 */
	public static function advice() {
		return array(
			'Submitted and indexed'                         => __( 'In Google. Nothing to do.', 'sox-seo' ),
			'Indexed, not submitted in sitemap'             => __( 'In Google, but missing from the sitemap. Check it is not set to noindex.', 'sox-seo' ),
			'URL is unknown to Google'                      => __( 'Google has never seen this address. Link to it from a category, the home page or a related page, so Google finds it.', 'sox-seo' ),
			'Discovered - currently not indexed'            => __( 'Google knows the address but has not visited yet. More internal links tell Google the page matters; it usually follows within weeks.', 'sox-seo' ),
			'Crawled - currently not indexed'               => __( 'Google read the page and chose not to list it, usually because it looks thin or too similar to other pages. Make it unique: its own description, photos and details.', 'sox-seo' ),
			'Duplicate, Google chose different canonical than user' => __( 'Google treats this page as a copy of another one. Make the content clearly different, or point the canonical at the page you prefer.', 'sox-seo' ),
			'Duplicate without user-selected canonical'     => __( 'Google sees this as a copy of another page. Make the content clearly different.', 'sox-seo' ),
			'Alternate page with proper canonical tag'      => __( 'Another version of a page that is indexed. Fine for translated or filtered pages.', 'sox-seo' ),
			'Excluded by ‘noindex’ tag'                     => __( 'The page asks not to be indexed. Untick "noindex" if it should appear in Google.', 'sox-seo' ),
			'Page with redirect'                            => __( 'This address redirects elsewhere. Fine if intended.', 'sox-seo' ),
			'Not found (404)'                               => __( 'Google got "not found". Restore the page or redirect it.', 'sox-seo' ),
			'Soft 404'                                      => __( 'Google thinks the page is empty or an error page. Add real content, or redirect it.', 'sox-seo' ),
			'Blocked by robots.txt'                         => __( 'robots.txt stops Google from reading the page.', 'sox-seo' ),
		);
	}

	/**
	 * @param string $state Google's coverage state.
	 * @return string
	 */
	public static function advice_for( $state ) {
		$advice = self::advice();
		return isset( $advice[ $state ] ) ? $advice[ $state ] : '';
	}

	/**
	 * @return array<string,array> URL => result.
	 */
	public static function results() {
		$results = get_option( self::OPTION, array() );
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Every address that should be in Google: published, indexable pages,
	 * posts and products, and the categories that list them.
	 *
	 * @return array<string,array{kind:string,id:int}> URL => object.
	 */
	public static function urls() {
		$urls = array( home_url( '/' ) => array( 'kind' => 'home', 'id' => 0 ) );
		$ids  = get_posts(
			array(
				'post_type'      => Sox_SEO_Meta::post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 3000,
				'fields'         => 'ids',
				'has_password'   => false,
				'post__not_in'   => Sox_SEO_Meta::utility_page_ids(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Sox_SEO_Meta::key( 'noindex' ),
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
		_prime_post_caches( $ids, false, false );
		$front = (int) get_option( 'page_on_front' );
		foreach ( $ids as $id ) {
			if ( (int) $id === $front ) {
				continue;
			}
			$urls[ get_permalink( $id ) ] = array( 'kind' => 'post', 'id' => (int) $id );
		}
		foreach ( array( 'product_cat', 'category' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
				)
			);
			foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) && 'uncategorized' !== $term->slug && ! Sox_SEO_Meta::get_term( $term->term_id, 'noindex' ) ) {
					$urls[ $link ] = array( 'kind' => 'term', 'id' => (int) $term->term_id );
				}
			}
		}
		return $urls;
	}

	/**
	 * Begin a full check: pages never checked go first, then the oldest.
	 */
	public static function start() {
		if ( ! Sox_SEO_GSC::is_connected() ) {
			return;
		}
		$results = self::results();
		$urls    = array_keys( self::urls() );
		usort(
			$urls,
			static function ( $a, $b ) use ( $results ) {
				$ta = isset( $results[ $a ]['checked'] ) ? (int) $results[ $a ]['checked'] : 0;
				$tb = isset( $results[ $b ]['checked'] ) ? (int) $results[ $b ]['checked'] : 0;
				return $ta - $tb;
			}
		);
		// Pages that no longer exist leave the report.
		$keep = array_flip( $urls );
		update_option( self::OPTION, array_intersect_key( $results, $keep ), false );
		update_option( self::QUEUE, $urls, false );
		update_option( 'sox_seo_index_started', time(), false );
		if ( ! wp_next_scheduled( self::STEP_HOOK ) ) {
			wp_schedule_single_event( time() + 30, self::STEP_HOOK );
		}
	}

	/**
	 * @return int Pages still waiting to be checked in this round.
	 */
	public static function queued() {
		$queue = get_option( self::QUEUE, array() );
		return is_array( $queue ) ? count( $queue ) : 0;
	}

	/**
	 * Check the next few pages.
	 */
	public static function step() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );
		$queue = get_option( self::QUEUE, array() );
		$queue = is_array( $queue ) ? $queue : array();
		$batch = array_splice( $queue, 0, self::PER_STEP );
		update_option( self::QUEUE, $queue, false );

		$stop = false;
		foreach ( $batch as $url ) {
			$result = self::check( $url );
			if ( is_wp_error( $result ) && false !== stripos( $result->get_error_message(), 'quota' ) ) {
				// Daily allowance used up: put the rest back and wait a day.
				array_unshift( $queue, $url );
				update_option( self::QUEUE, $queue, false );
				$stop = true;
				break;
			}
		}
		delete_transient( self::LOCK );
		if ( $queue ) {
			wp_schedule_single_event( time() + ( $stop ? DAY_IN_SECONDS : 5 * MINUTE_IN_SECONDS ), self::STEP_HOOK );
		}
	}

	/**
	 * Ask Google about one page and save the answer.
	 *
	 * @param string $url Page URL.
	 * @return array|WP_Error
	 */
	public static function check( $url ) {
		$answer  = Sox_SEO_GSC::inspect( $url );
		$results = self::results();
		$before  = isset( $results[ $url ] ) ? $results[ $url ] : array();
		if ( is_wp_error( $answer ) ) {
			$results[ $url ] = array_merge(
				$before,
				array(
					'error'   => $answer->get_error_message(),
					'checked' => time(),
				)
			);
		} else {
			$answer['checked'] = time();
			// Remember a page that was indexed and has dropped out.
			$answer['dropped'] = ( ! empty( $before['state'] ) && self::INDEXED === $before['state'] && self::INDEXED !== $answer['state'] ) ? time() : ( isset( $before['dropped'] ) && self::INDEXED !== $answer['state'] ? $before['dropped'] : 0 );
			$results[ $url ]   = $answer;
		}
		update_option( self::OPTION, $results, false );
		return $answer;
	}

	/**
	 * Totals for the report and dashboard.
	 *
	 * @return array{checked:int,indexed:int,states:array<string,int>,dropped:int}
	 */
	public static function summary() {
		$out = array(
			'checked' => 0,
			'indexed' => 0,
			'states'  => array(),
			'dropped' => 0,
		);
		foreach ( self::results() as $row ) {
			if ( empty( $row['state'] ) ) {
				continue;
			}
			$out['checked']++;
			$out['states'][ $row['state'] ] = isset( $out['states'][ $row['state'] ] ) ? $out['states'][ $row['state'] ] + 1 : 1;
			if ( 0 === strpos( $row['state'], 'Submitted and indexed' ) || 0 === strpos( $row['state'], 'Indexed' ) ) {
				$out['indexed']++;
			}
			if ( ! empty( $row['dropped'] ) ) {
				$out['dropped']++;
			}
		}
		arsort( $out['states'] );
		return $out;
	}

	/* ---- Screen ------------------------------------------------------------ */

	public static function page() {
		echo '<div class="wrap sox-seo"><h1>' . esc_html__( 'Index Status', 'sox-seo' ) . '</h1>';
		Sox_SEO_GSC::discover_site_kit();
		if ( ! Sox_SEO_GSC::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect Google Search Console to see which of your pages Google has indexed.', 'sox-seo' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=sox-seo-settings' ) ) . '">' . esc_html__( 'Connect in settings', 'sox-seo' ) . '</a></p></div>';
			return;
		}
		if ( isset( $_POST['sox_seo_index_start'] ) && check_admin_referer( 'sox_seo_index_start' ) ) {
			self::start();
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Check started. It runs in the background, a few pages every five minutes; refresh this screen to see progress.', 'sox-seo' ) . '</p></div>';
		}

		$summary = self::summary();
		$total   = count( self::urls() );
		$queued  = self::queued();
		echo '<p>' . esc_html__( 'Google decides which pages to list. A page that is not indexed cannot appear in search at all, however good it is, so this is the first thing to fix.', 'sox-seo' ) . '</p>';
		echo '<div class="sox-seo-stats">';
		self::tile( __( 'Pages checked', 'sox-seo' ), $summary['checked'] . ' / ' . $total, '' );
		self::tile( __( 'In Google', 'sox-seo' ), (string) $summary['indexed'], 'good' );
		self::tile( __( 'Not in Google', 'sox-seo' ), (string) ( $summary['checked'] - $summary['indexed'] ), $summary['checked'] - $summary['indexed'] ? 'bad' : 'good' );
		self::tile( __( 'Dropped out recently', 'sox-seo' ), (string) $summary['dropped'], $summary['dropped'] ? 'bad' : 'good' );
		echo '</div>';

		echo '<form method="post">';
		wp_nonce_field( 'sox_seo_index_start' );
		if ( $queued ) {
			/* translators: %d: number of pages */
			echo '<p>' . esc_html( sprintf( __( 'A check is running: %d pages still to go. Google answers a few pages every five minutes.', 'sox-seo' ), $queued ) ) . '</p>';
		} else {
			echo '<p><button type="submit" name="sox_seo_index_start" class="button button-primary">' . esc_html__( 'Check all pages now', 'sox-seo' ) . '</button> <span class="description">' . esc_html__( 'Runs by itself once a week.', 'sox-seo' ) . '</span></p>';
		}
		echo '</form>';

		if ( $summary['states'] ) {
			echo '<h2>' . esc_html__( 'What Google says', 'sox-seo' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Status', 'sox-seo' ) . '</th><th>' . esc_html__( 'Pages', 'sox-seo' ) . '</th><th>' . esc_html__( 'What it means', 'sox-seo' ) . '</th></tr></thead><tbody>';
			foreach ( $summary['states'] as $state => $count ) {
				$link = add_query_arg( array( 'page' => 'sox-seo-index', 'state' => rawurlencode( $state ) ), admin_url( 'admin.php' ) );
				echo '<tr><td><a href="' . esc_url( $link ) . '">' . esc_html( $state ) . '</a></td><td>' . esc_html( number_format_i18n( $count ) ) . '</td><td>' . esc_html( self::advice_for( $state ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		$filter  = isset( $_GET['state'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['state'] ) ) ) : '';
		$results = self::results();
		$urls    = self::urls();
		$rows    = array();
		foreach ( $results as $url => $row ) {
			if ( empty( $row['state'] ) ) {
				continue;
			}
			$indexed = 0 === strpos( $row['state'], 'Submitted and indexed' ) || 0 === strpos( $row['state'], 'Indexed' );
			if ( ( $filter && $row['state'] !== $filter ) || ( ! $filter && $indexed && empty( $row['dropped'] ) ) ) {
				continue;
			}
			$rows[ $url ] = $row;
		}
		uasort(
			$rows,
			static function ( $a, $b ) {
				return (int) ! empty( $b['dropped'] ) - (int) ! empty( $a['dropped'] );
			}
		);

		echo '<h2>' . ( $filter ? esc_html( $filter ) : esc_html__( 'Pages not in Google', 'sox-seo' ) ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'None.', 'sox-seo' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Page', 'sox-seo' ) . '</th><th>' . esc_html__( 'Status', 'sox-seo' ) . '</th><th>' . esc_html__( 'Google last visited', 'sox-seo' ) . '</th><th>' . esc_html__( 'Checked', 'sox-seo' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $url => $row ) {
			$edit = '';
			if ( isset( $urls[ $url ] ) && 'post' === $urls[ $url ]['kind'] ) {
				$edit = (string) get_edit_post_link( $urls[ $url ]['id'] );
			} elseif ( isset( $urls[ $url ] ) && 'term' === $urls[ $url ]['kind'] ) {
				$edit = (string) get_edit_term_link( $urls[ $url ]['id'] );
			}
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			echo '<tr><td><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( rawurldecode( $path ? $path : $url ) ) . '</a>';
			if ( $edit ) {
				echo ' <span class="sox-seo-muted">· <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'sox-seo' ) . '</a></span>';
			}
			if ( ! empty( $row['dropped'] ) ) {
				echo ' <span class="sox-seo-chip sox-seo-chip-bad">' . esc_html__( 'Dropped out', 'sox-seo' ) . '</span>';
			}
			echo '</td><td>' . esc_html( $row['state'] ) . '</td><td>' . esc_html( $row['crawled'] ? mysql2date( get_option( 'date_format' ), $row['crawled'] ) : __( 'Never', 'sox-seo' ) ) . '</td><td>' . esc_html( human_time_diff( (int) $row['checked'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $tone  good|bad|''.
	 */
	private static function tile( $label, $value, $tone ) {
		echo '<div class="sox-seo-stat' . ( $tone ? ' sox-seo-stat-' . esc_attr( $tone ) : '' ) . '"><span class="sox-seo-stat-value">' . esc_html( $value ) . '</span><span class="sox-seo-stat-label">' . esc_html( $label ) . '</span></div>';
	}
}
