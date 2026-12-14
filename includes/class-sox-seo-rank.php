<?php
/**
 * Rank tracker: the Google position of searches the site owner chooses,
 * recorded every day from Search Console.
 *
 * Search Console reports an average position for each search and day, for
 * the times the site appeared. Days without an appearance have no position.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Rank {

	const OPTION = 'sox_seo_rank';
	const HOOK   = 'sox_seo_rank_update';
	const DAYS   = 120;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'update' ) );
		add_action( 'update_option_' . Sox_SEO_Options::OPTION, array( __CLASS__, 'on_settings_saved' ), 10, 2 );
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		$scheduled = wp_next_scheduled( self::HOOK );
		$wanted    = (bool) self::keywords() && Sox_SEO_GSC::is_connected();
		if ( $wanted && ! $scheduled ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'daily', self::HOOK );
		} elseif ( ! $wanted && $scheduled ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * New searches get their history straight away.
	 *
	 * @param mixed $old Old settings.
	 * @param mixed $new New settings.
	 */
	public static function on_settings_saved( $old, $new ) {
		$before = is_array( $old ) && isset( $old['rank_keywords'] ) ? $old['rank_keywords'] : '';
		$after  = is_array( $new ) && isset( $new['rank_keywords'] ) ? $new['rank_keywords'] : '';
		if ( $before !== $after && '' !== trim( (string) $after ) ) {
			wp_schedule_single_event( time() + 10, self::HOOK );
		}
	}

	/**
	 * @return string[] Tracked searches, lower case, as typed.
	 */
	public static function keywords() {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) Sox_SEO_Options::get( 'rank_keywords' ) ) as $line ) {
			$line = trim( mb_strtolower( preg_replace( '/\s+/u', ' ', $line ) ) );
			if ( '' !== $line ) {
				$out[ $line ] = true;
			}
		}
		return array_slice( array_keys( $out ), 0, 100 );
	}

	/**
	 * @return array<string,array> search => {days: {date: [position, impressions, clicks]}, page, updated}
	 */
	public static function history() {
		$history = get_option( self::OPTION, array() );
		return is_array( $history ) ? $history : array();
	}

	/**
	 * Fetch the last 30 days for every tracked search.
	 */
	public static function update() {
		if ( ! Sox_SEO_GSC::is_connected() ) {
			return;
		}
		$history = self::history();
		$start   = gmdate( 'Y-m-d', time() - 33 * DAY_IN_SECONDS );
		$end     = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$tracked = self::keywords();

		foreach ( $tracked as $keyword ) {
			$filter = array(
				array(
					'filters' => array(
						array(
							'dimension'  => 'query',
							'operator'   => 'equals',
							'expression' => $keyword,
						),
					),
				),
			);
			$rows = Sox_SEO_GSC::query(
				array(
					'startDate'             => $start,
					'endDate'               => $end,
					'dimensions'            => array( 'date' ),
					'dimensionFilterGroups' => $filter,
					'rowLimit'              => 60,
					'dataState'             => 'all',
				),
				true
			);
			if ( is_wp_error( $rows ) ) {
				continue;
			}
			$entry = isset( $history[ $keyword ] ) ? $history[ $keyword ] : array( 'days' => array() );
			foreach ( $rows as $row ) {
				$date = isset( $row['keys'][0] ) ? (string) $row['keys'][0] : '';
				if ( ! $date ) {
					continue;
				}
				// Some clients return every day of the range, with zeros on
				// days the site was not shown: those days have no position.
				if ( (int) $row['impressions'] < 1 || (float) $row['position'] < 1 ) {
					unset( $entry['days'][ $date ] );
					continue;
				}
				$entry['days'][ $date ] = array( round( (float) $row['position'], 1 ), (int) $row['impressions'], (int) $row['clicks'] );
			}
			ksort( $entry['days'] );
			$entry['days'] = array_slice( $entry['days'], -self::DAYS, null, true );

			// The page Google shows for it most.
			$pages = Sox_SEO_GSC::query(
				array(
					'startDate'             => gmdate( 'Y-m-d', time() - 10 * DAY_IN_SECONDS ),
					'endDate'               => $end,
					'dimensions'            => array( 'page' ),
					'dimensionFilterGroups' => $filter,
					'rowLimit'              => 1,
					'dataState'             => 'all',
				),
				true
			);
			if ( ! is_wp_error( $pages ) && ! empty( $pages[0]['keys'][0] ) ) {
				$entry['page'] = (string) $pages[0]['keys'][0];
			}
			$entry['updated']    = time();
			$history[ $keyword ] = $entry;
		}

		// Searches no longer tracked are dropped.
		update_option( self::OPTION, array_intersect_key( $history, array_flip( $tracked ) ), false );
	}

	/**
	 * Average position over a span of days, weighted by impressions.
	 *
	 * @param array $days date => [position, impressions, clicks].
	 * @param int   $from Days ago, start.
	 * @param int   $to   Days ago, end.
	 * @return array{position:float|null,impressions:int,clicks:int}
	 */
	public static function span( array $days, $from, $to ) {
		$first    = gmdate( 'Y-m-d', time() - $from * DAY_IN_SECONDS );
		$last     = gmdate( 'Y-m-d', time() - $to * DAY_IN_SECONDS );
		$weighted = 0.0;
		$impr     = 0;
		$clicks   = 0;
		foreach ( $days as $date => $row ) {
			if ( $date >= $first && $date <= $last && $row[1] > 0 && $row[0] >= 1 ) {
				$weighted += $row[0] * $row[1];
				$impr     += $row[1];
				$clicks   += $row[2];
			}
		}
		return array(
			'position'    => $impr ? round( $weighted / $impr, 1 ) : null,
			'impressions' => $impr,
			'clicks'      => $clicks,
		);
	}

	/**
	 * Searches whose position fell by three places or more this week.
	 *
	 * @return array<string,array{now:float,before:float}>
	 */
	public static function drops() {
		$out = array();
		foreach ( self::history() as $keyword => $entry ) {
			$now    = self::span( $entry['days'], 9, 2 );
			$before = self::span( $entry['days'], 16, 10 );
			if ( null !== $now['position'] && null !== $before['position'] && $now['position'] - $before['position'] >= 3 ) {
				$out[ $keyword ] = array(
					'now'    => $now['position'],
					'before' => $before['position'],
				);
			}
		}
		return $out;
	}

	/**
	 * A small line of the daily positions; higher on the chart is better.
	 *
	 * @param array $days date => [position, ...].
	 * @return string SVG.
	 */
	private static function sparkline( array $days ) {
		$days = array_filter(
			array_slice( $days, -30, null, true ),
			static function ( $row ) {
				return $row[1] > 0 && $row[0] >= 1;
			}
		);
		if ( count( $days ) < 2 ) {
			return '';
		}
		$values = wp_list_pluck( $days, 0 );
		$max    = max( $values );
		$min    = min( $values );
		$range  = max( 1, $max - $min );
		$width  = 120;
		$height = 28;
		$step   = $width / ( count( $values ) - 1 );
		$points = array();
		$i      = 0;
		foreach ( $values as $value ) {
			$points[] = round( $i * $step, 1 ) . ',' . round( 3 + ( $value - $min ) / $range * ( $height - 6 ), 1 );
			$i++;
		}
		return '<svg class="sox-seo-spark" width="' . $width . '" height="' . $height . '" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="' . esc_attr__( 'Position over the last 30 days', 'sox-seo' ) . '"><polyline fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" points="' . esc_attr( implode( ' ', $points ) ) . '"/></svg>';
	}

	/* ---- Screen ------------------------------------------------------------ */

	public static function page() {
		echo '<div class="wrap sox-seo"><h1>' . esc_html__( 'Rank Tracker', 'sox-seo' ) . '</h1>';
		Sox_SEO_GSC::discover_site_kit();
		if ( ! Sox_SEO_GSC::is_connected() ) {
			echo '<p>' . esc_html__( 'Connect Google Search Console to track your positions.', 'sox-seo' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=sox-seo-settings' ) ) . '">' . esc_html__( 'Connect in settings', 'sox-seo' ) . '</a></p></div>';
			return;
		}

		if ( isset( $_POST['sox_seo_rank_keywords'] ) && check_admin_referer( 'sox_seo_rank' ) ) {
			$options                  = get_option( Sox_SEO_Options::OPTION, array() );
			$options                  = is_array( $options ) ? $options : array();
			$options['rank_keywords'] = sanitize_textarea_field( wp_unslash( $_POST['sox_seo_rank_keywords'] ) );
			update_option( Sox_SEO_Options::OPTION, $options );
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			self::update();
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Saved. Positions are fetched from Search Console now and then every day.', 'sox-seo' ) . '</p></div>';
		}

		echo '<p>' . esc_html__( 'Your average Google position for each search, day by day, from Search Console. Lower is better: 1 is the top result. A day with no number means you did not appear for that search that day.', 'sox-seo' ) . '</p>';

		$history = self::history();
		$rows    = array();
		foreach ( self::keywords() as $keyword ) {
			$entry  = isset( $history[ $keyword ] ) ? $history[ $keyword ] : array( 'days' => array() );
			$now    = self::span( $entry['days'], 9, 2 );
			$before = self::span( $entry['days'], 16, 10 );
			$rows[] = array( $keyword, $entry, $now, $before );
		}

		if ( $rows ) {
			echo '<table class="widefat striped sox-seo-rank"><thead><tr><th>' . esc_html__( 'Search', 'sox-seo' ) . '</th><th>' . esc_html__( 'Position, last 7 days', 'sox-seo' ) . '</th><th>' . esc_html__( 'Change', 'sox-seo' ) . '</th><th>' . esc_html__( 'Last 30 days', 'sox-seo' ) . '</th><th>' . esc_html__( 'Impressions', 'sox-seo' ) . '</th><th>' . esc_html__( 'Clicks', 'sox-seo' ) . '</th><th>' . esc_html__( 'Page shown', 'sox-seo' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				list( $keyword, $entry, $now, $before ) = $row;
				$change = '—';
				$tone   = '';
				if ( null !== $now['position'] && null !== $before['position'] ) {
					$delta  = round( $before['position'] - $now['position'], 1 );
					$change = ( $delta > 0 ? '▲ ' : ( $delta < 0 ? '▼ ' : '' ) ) . number_format_i18n( abs( $delta ), 1 );
					$tone   = $delta >= 1 ? 'good' : ( $delta <= -1 ? 'bad' : '' );
				}
				$page = isset( $entry['page'] ) ? $entry['page'] : '';
				echo '<tr><td><strong>' . esc_html( $keyword ) . '</strong></td>';
				echo '<td>' . ( null !== $now['position'] ? '<span class="sox-seo-rank-pos">' . esc_html( number_format_i18n( $now['position'], 1 ) ) . '</span>' : '<span class="sox-seo-muted">' . esc_html__( 'Not shown', 'sox-seo' ) . '</span>' ) . '</td>';
				echo '<td' . ( $tone ? ' class="sox-seo-' . esc_attr( $tone ) . '"' : '' ) . '>' . esc_html( $change ) . '</td>';
				echo '<td>' . self::sparkline( $entry['days'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td>' . esc_html( number_format_i18n( $now['impressions'] ) ) . '</td><td>' . esc_html( number_format_i18n( $now['clicks'] ) ) . '</td>';
				echo '<td>' . ( $page ? '<a href="' . esc_url( $page ) . '" target="_blank" rel="noopener">' . esc_html( rawurldecode( (string) wp_parse_url( $page, PHP_URL_PATH ) ) ) . '</a>' : '—' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Searches to track', 'sox-seo' ) . '</h2><form method="post">';
		wp_nonce_field( 'sox_seo_rank' );
		echo '<p><textarea name="sox_seo_rank_keywords" rows="8" class="large-text" dir="auto" placeholder="' . esc_attr__( "one search per line\nfor example: intex pools jordan", 'sox-seo' ) . '">' . esc_textarea( (string) Sox_SEO_Options::get( 'rank_keywords' ) ) . '</textarea></p>';
		echo '<p class="description">' . esc_html__( 'One search per line, exactly as people type it, in any language. Search Console only reports searches with enough people behind them, so a very rare search may never show a position.', 'sox-seo' ) . '</p>';
		submit_button( __( 'Save and fetch positions', 'sox-seo' ) );
		echo '</form></div>';
	}
}
