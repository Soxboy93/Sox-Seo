<?php
/**
 * AI search visibility, off the site.
 *
 * - AI answers: shopper questions that do not name the shop ("where to buy
 *   an above ground pool in Amman") are put to Claude with web search, the
 *   way an AI assistant answers them. It records whether the shop is named
 *   (a non-branded mention), whether the site is cited, and which sites the
 *   answer leans on: the citation seed sites worth being listed on.
 * - Roundups: "best shops for ..." lists and directories that AI answers
 *   draw on, and whether each names the shop; a pitch to be included.
 * - Press: press releases written from the owner's facts, kept as a news
 *   post with NewsArticle markup, and outlets that take them.
 *
 * Claude answering with web search is a stand-in for ChatGPT, Google AI
 * Overviews and Perplexity, not a copy of them: it shows which sources the
 * web offers on a question, which is what those engines draw on too.
 *
 * Web searches cost about a cent each, so every job caps its searches and
 * nothing here runs unless switched on or started by hand.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Visibility {

	const SETTINGS  = 'sox_seo_geo';
	const ANSWERS   = 'sox_seo_ai_answers';
	const CHECKS    = 'sox_seo_seed_checks';
	const LISTICLES = 'sox_seo_listicles';
	const OUTLETS   = 'sox_seo_press_outlets';
	const QUEUE     = 'sox_seo_geo_queue';
	const WEEK_HOOK = 'sox_seo_geo_weekly';
	const STEP_HOOK = 'sox_seo_geo_step';
	const LOCK      = 'sox_seo_geo_lock';
	const MAX_PROMPTS = 15;

	public static function init() {
		add_action( self::WEEK_HOOK, array( __CLASS__, 'weekly' ) );
		add_action( self::STEP_HOOK, array( __CLASS__, 'step' ) );
		add_filter( 'sox_seo_schema_graph', array( __CLASS__, 'news_schema' ) );
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		$scheduled = wp_next_scheduled( self::WEEK_HOOK );
		$wanted    = self::setting( 'weekly' ) && self::prompts();
		if ( $wanted && ! $scheduled ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::WEEK_HOOK );
		} elseif ( ! $wanted && $scheduled ) {
			wp_clear_scheduled_hook( self::WEEK_HOOK );
		}
	}

	/* ---- Settings --------------------------------------------------- */

	/**
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::SETTINGS, array() );
		return array_merge(
			array(
				'prompts' => '',
				'aliases' => '',
				'topics'  => '',
				'weekly'  => 0,
				'schema'  => 1,
				'contact' => '',
				'model'   => 'claude-sonnet-5-5',
				'brand_urls' => '',
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/**
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function setting( $key ) {
		$all = self::settings();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * @param array $input Form input.
	 */
	public static function save_settings( array $input ) {
		$out = self::settings();
		foreach ( array( 'prompts', 'aliases', 'topics', 'contact', 'brand_urls' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$out[ $key ] = sanitize_textarea_field( wp_unslash( $input[ $key ] ) );
			}
		}
		foreach ( array( 'weekly', 'schema' ) as $key ) {
			$out[ $key ] = empty( $input[ $key ] ) ? 0 : 1;
		}
		if ( isset( $input['model'] ) && array_key_exists( $input['model'], Sox_SEO_Options::models() ) ) {
			$out['model'] = $input['model'];
		}
		update_option( self::SETTINGS, $out, false );
	}

	/**
	 * @return string[] Shopper questions, at most MAX_PROMPTS.
	 */
	public static function prompts() {
		$lines = array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/\R/u', (string) self::setting( 'prompts' ) ) ) ) ) );
		return array_slice( $lines, 0, self::MAX_PROMPTS );
	}

	/**
	 * Names the shop goes by, to spot it in answers and pages.
	 *
	 * @return string[]
	 */
	public static function brands() {
		$names = array( (string) Sox_SEO_Options::get( 'org_name' ), html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ), Sox_SEO_Web::host( home_url() ) );
		$names = array_merge( $names, preg_split( '/\R/u', (string) self::setting( 'aliases' ) ) );
		$names = array_filter( array_map( 'trim', $names ), static function ( $name ) {
			return mb_strlen( $name ) >= 3;
		} );
		return array_values( array_unique( $names ) );
	}

	/**
	 * @param string $text Text.
	 * @return bool
	 */
	private static function names_brand( $text ) {
		$text = mb_strtolower( (string) $text );
		foreach ( self::brands() as $brand ) {
			if ( false !== mb_strpos( $text, mb_strtolower( $brand ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Country name for prompts.
	 *
	 * @return string
	 */
	private static function country() {
		$code = (string) Sox_SEO_Options::get( 'local_country' );
		$code = 2 === strlen( $code ) ? $code : (string) Sox_SEO_Options::get( 'shipping_country' );
		if ( $code && function_exists( 'WC' ) && WC()->countries ) {
			$list = WC()->countries->get_countries();
			if ( isset( $list[ strtoupper( $code ) ] ) ) {
				return $list[ strtoupper( $code ) ];
			}
		}
		return $code;
	}

	/* ---- Background queue ------------------------------------------ */

	/**
	 * Add jobs and start working on them now.
	 *
	 * @param array $jobs List of [type, argument].
	 */
	public static function enqueue( array $jobs ) {
		$queue = get_option( self::QUEUE, array() );
		$queue = is_array( $queue ) ? $queue : array();
		foreach ( $jobs as $job ) {
			if ( ! in_array( $job, $queue, true ) ) {
				$queue[] = $job;
			}
		}
		update_option( self::QUEUE, $queue, false );
		if ( ! wp_next_scheduled( self::STEP_HOOK ) ) {
			wp_schedule_single_event( time(), self::STEP_HOOK );
		}
		// Run it now rather than at the next cron visit.
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * @return array Jobs waiting.
	 */
	public static function queued() {
		$queue = get_option( self::QUEUE, array() );
		return is_array( $queue ) ? $queue : array();
	}

	/**
	 * @param string $type Job type.
	 * @return bool
	 */
	public static function is_queued( $type ) {
		foreach ( self::queued() as $job ) {
			if ( $job[0] === $type ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Work through the queue for up to about a minute.
	 */
	public static function step() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 5 * MINUTE_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$start = time();
		while ( time() - $start < 60 ) {
			$queue = self::queued();
			if ( ! $queue ) {
				break;
			}
			$job = array_shift( $queue );
			update_option( self::QUEUE, $queue, false );
			self::run_job( $job );
		}
		delete_transient( self::LOCK );
		if ( self::queued() ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::STEP_HOOK );
		}
	}

	/**
	 * @param array $job [type, argument].
	 */
	private static function run_job( array $job ) {
		switch ( $job[0] ) {
			case 'prompt':
				$result = self::run_prompt( (string) $job[1] );
				break;
			case 'url':
				$result = self::check_url( (string) $job[1] );
				break;
			case 'listicles':
				$result = self::find_listicles();
				break;
			case 'outlets':
				$result = self::find_outlets();
				break;
			case 'sources':
				$result = Sox_SEO_Network::find_sources( (int) $job[1] );
				break;
			case 'topic_map':
				$result = Sox_SEO_Network::build();
				break;
			case 'semantic':
				$result = Sox_SEO_Semantic::audit( (int) $job[1] );
				break;
			case 'cluster_links':
				$ids    = Sox_SEO_Network::needing_links( 1 );
				$result = $ids ? Sox_SEO_Network::link_page( $ids[0] ) : null;
				if ( $ids ) {
					// Never pick the same page twice, even when it failed.
					update_post_meta( $ids[0], Sox_SEO_Network::DONE, (int) Sox_SEO_Network::map()['built'] );
				}
				if ( $ids && (int) $job[1] > 1 ) {
					$queue   = self::queued();
					$queue[] = array( 'cluster_links', (int) $job[1] - 1 );
					update_option( self::QUEUE, $queue, false );
				}
				break;
			default:
				$result = null;
		}
		if ( is_wp_error( $result ) ) {
			$errors                 = get_option( 'sox_seo_geo_errors', array() );
			$errors                 = is_array( $errors ) ? $errors : array();
			$errors[ $job[0] . ':' . ( isset( $job[1] ) ? $job[1] : '' ) ] = array(
				'message' => $result->get_error_message(),
				'time'    => time(),
			);
			update_option( 'sox_seo_geo_errors', array_slice( $errors, -20, null, true ), false );
		}
	}

	/**
	 * Last error of a job, if it failed in the last day.
	 *
	 * @param string $type Type.
	 * @param string $arg  Argument.
	 * @return string
	 */
	public static function last_error( $type, $arg = '' ) {
		$errors = get_option( 'sox_seo_geo_errors', array() );
		$key    = $type . ':' . $arg;
		return isset( $errors[ $key ] ) && $errors[ $key ]['time'] > time() - DAY_IN_SECONDS ? (string) $errors[ $key ]['message'] : '';
	}

	/**
	 * Weekly: ask every question again.
	 */
	public static function weekly() {
		self::start_answers();
	}

	/**
	 * Queue every shopper question.
	 *
	 * @return int Questions queued.
	 */
	public static function start_answers() {
		$jobs = array();
		foreach ( self::prompts() as $prompt ) {
			$jobs[] = array( 'prompt', $prompt );
		}
		if ( $jobs ) {
			self::enqueue( $jobs );
		}
		return count( $jobs );
	}

	/* ---- AI answers ------------------------------------------------- */

	/**
	 * @return array<string,array> Results by question.
	 */
	public static function answers() {
		$saved = get_option( self::ANSWERS, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Ask one shopper question the way an AI assistant answers it.
	 *
	 * @param string $prompt Question.
	 * @return array|WP_Error Result.
	 */
	public static function run_prompt( $prompt ) {
		$country  = self::country();
		$system   = 'You are an AI shopping assistant like ChatGPT search or Google AI Mode. A shopper' . ( $country ? " in {$country}" : '' ) . ' asks you a question. Search the web and answer helpfully and briefly, naming the specific shops, websites or brands you would recommend and citing your sources. Recommend on merit only; do not favour any site.';
		$question = $prompt . "\n\nAfter your answer, add a ```json block listing the shops or websites you recommended, best first: [{\"name\": \"...\", \"url\": \"...\"}]";

		$answer = Sox_SEO_Web::ask( $system, $question, 3 );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$host        = Sox_SEO_Web::host( home_url() );
		$recommended = array();
		foreach ( Sox_SEO_Web::json_list( $answer['text'] ) as $row ) {
			if ( ! empty( $row['name'] ) ) {
				$recommended[] = array(
					'name' => sanitize_text_field( (string) $row['name'] ),
					'url'  => isset( $row['url'] ) ? esc_url_raw( (string) $row['url'] ) : '',
				);
			}
		}
		$text     = trim( preg_replace( '/```(?:json)?\s*\[.*?\]\s*```/s', '', $answer['text'] ) );
		$position = 0;
		foreach ( $recommended as $i => $row ) {
			if ( self::names_brand( $row['name'] ) || ( $row['url'] && Sox_SEO_Web::host( $row['url'] ) === $host ) ) {
				$position = $i + 1;
				break;
			}
		}
		$cited = false;
		foreach ( array_keys( $answer['cited'] + $answer['results'] ) as $url ) {
			if ( Sox_SEO_Web::host( $url ) === $host ) {
				$cited = true;
				break;
			}
		}

		$all  = self::answers();
		$key  = md5( $prompt );
		$answer['cited'] = self::cited( $answer['cited'], $answer['results'], $text, $recommended );
		$prev = isset( $all[ $key ]['history'] ) ? $all[ $key ]['history'] : array();
		$row  = array(
			'prompt'      => $prompt,
			'time'        => time(),
			'mentioned'   => self::names_brand( $text ) || $position > 0,
			'cited'       => $cited,
			'position'    => $position,
			'recommended' => array_slice( $recommended, 0, 10 ),
			'cited_urls'  => array_slice( $answer['cited'], 0, 15, true ),
			'sources'     => array_slice( $answer['results'], 0, 25, true ),
			'answer'      => mb_substr( wp_strip_all_tags( $text ), 0, 1500 ),
			'searches'    => (int) $answer['searches'],
		);
		$prev[]         = array( $row['time'], (int) $row['mentioned'], (int) $row['cited'], $position );
		$row['history'] = array_slice( $prev, -12 );
		$all[ $key ]    = $row;
		// Questions removed from the list drop out.
		$keep = array_flip( array_map( 'md5', self::prompts() ) );
		update_option( self::ANSWERS, array_intersect_key( $all, $keep ), false );
		return $row;
	}

	/**
	 * Sources the answer relied on. Web search with result filtering often
	 * returns no inline citations, so a source also counts when the answer
	 * names its site or recommends it.
	 *
	 * @param array  $cited       Inline citations, url => title.
	 * @param array  $results     Every search result, url => title.
	 * @param string $text        Answer.
	 * @param array  $recommended Recommended shops.
	 * @return array url => title
	 */
	private static function cited( array $cited, array $results, $text, array $recommended ) {
		$text  = mb_strtolower( $text );
		$hosts = array();
		foreach ( $recommended as $row ) {
			if ( $row['url'] ) {
				$hosts[ Sox_SEO_Web::host( $row['url'] ) ] = true;
			}
		}
		foreach ( $results as $url => $title ) {
			$host = Sox_SEO_Web::host( $url );
			$name = preg_replace( '/^(jo|ar|en|m)\./', '', $host );
			$base = strtok( $name, '.' );
			if ( isset( $hosts[ $host ] ) || false !== mb_strpos( $text, $name ) || ( mb_strlen( $base ) >= 5 && false !== mb_strpos( $text, $base ) ) ) {
				$cited[ $url ] = $title;
			}
		}
		return $cited;
	}

	/**
	 * Work out citations again for saved answers (after an update).
	 */
	public static function recount() {
		$all = self::answers();
		foreach ( $all as &$row ) {
			$row['cited_urls'] = self::cited( $row['cited_urls'], isset( $row['sources'] ) ? $row['sources'] : array(), $row['answer'], $row['recommended'] );
		}
		unset( $row );
		update_option( self::ANSWERS, $all, false );
	}

	/**
	 * The sites AI answers cite for the shop's questions, most cited first.
	 *
	 * @return array<string,array{prompts:int,urls:array,checked:array}>
	 */
	public static function seeds() {
		$host   = Sox_SEO_Web::host( home_url() );
		$checks = self::checks();
		$out    = array();
		foreach ( self::answers() as $row ) {
			$urls = $row['cited_urls'] + ( isset( $row['sources'] ) ? $row['sources'] : array() );
			$seen = array();
			foreach ( $urls as $url => $title ) {
				$domain = Sox_SEO_Web::host( $url );
				if ( '' === $domain || $domain === $host ) {
					continue;
				}
				if ( ! isset( $out[ $domain ] ) ) {
					$out[ $domain ] = array(
						'prompts' => 0,
						'cited'   => 0,
						'urls'    => array(),
					);
				}
				if ( ! isset( $seen[ $domain ] ) ) {
					$out[ $domain ]['prompts']++;
					$seen[ $domain ] = true;
				}
				if ( isset( $row['cited_urls'][ $url ] ) ) {
					$out[ $domain ]['cited']++;
				}
				$out[ $domain ]['urls'][ $url ] = array(
					'title' => $title,
					'check' => isset( $checks[ md5( $url ) ] ) ? $checks[ md5( $url ) ] : null,
				);
			}
		}
		uasort(
			$out,
			static function ( $a, $b ) {
				return ( $b['cited'] * 3 + $b['prompts'] ) - ( $a['cited'] * 3 + $a['prompts'] );
			}
		);
		return $out;
	}

	/**
	 * Queue a check of the most cited pages: do they name the shop, and
	 * link to it?
	 *
	 * @param int $limit Pages.
	 * @return int Queued.
	 */
	public static function start_seed_checks( $limit = 20 ) {
		$jobs = array();
		foreach ( self::seeds() as $seed ) {
			foreach ( $seed['urls'] as $url => $info ) {
				if ( null === $info['check'] ) {
					$jobs[] = array( 'url', $url );
					break;
				}
			}
			if ( count( $jobs ) >= $limit ) {
				break;
			}
		}
		foreach ( self::listicles()['rows'] as $row ) {
			if ( empty( $row['checked'] ) && count( $jobs ) < $limit * 2 ) {
				$jobs[] = array( 'url', $row['url'] );
			}
		}
		if ( $jobs ) {
			self::enqueue( $jobs );
		}
		return count( $jobs );
	}

	/**
	 * @return array<string,array{named:bool,linked:bool,ok:bool,time:int}> By md5 of URL.
	 */
	public static function checks() {
		$saved = get_option( self::CHECKS, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Fetch a page and record whether it names and links the shop.
	 *
	 * @param string $url URL.
	 * @return array
	 */
	public static function check_url( $url ) {
		$page         = Sox_SEO_Web::check_page( $url, self::brands() );
		$page['time'] = time();
		$checks       = self::checks();
		$checks[ md5( $url ) ] = $page;
		update_option( self::CHECKS, array_slice( $checks, -400, null, true ), false );

		$list = self::listicles();
		foreach ( $list['rows'] as &$row ) {
			if ( $row['url'] === $url ) {
				$row['checked'] = time();
				$row['ok']      = $page['ok'];
				$row['named']   = $page['named'];
				$row['linked']  = $page['linked'];
			}
		}
		unset( $row );
		update_option( self::LISTICLES, $list, false );
		return $page;
	}

	/* ---- Roundups --------------------------------------------------- */

	/**
	 * @return array{time:int,rows:array}
	 */
	public static function listicles() {
		$saved = get_option( self::LISTICLES, array() );
		return is_array( $saved ) && isset( $saved['rows'] ) ? $saved : array(
			'time' => 0,
			'rows' => array(),
		);
	}

	/**
	 * What the shop sells, for searches.
	 *
	 * @return string
	 */
	private static function topics() {
		$topics = trim( (string) self::setting( 'topics' ) );
		if ( '' !== $topics ) {
			return $topics;
		}
		$names = array();
		if ( taxonomy_exists( 'product_cat' ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 6,
					'hide_empty' => true,
				)
			);
			foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
				if ( 'uncategorized' !== $term->slug ) {
					$names[] = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
				}
			}
		}
		return implode( ', ', $names );
	}

	/**
	 * Search for roundup lists and directories of shops like this one.
	 *
	 * @return array|WP_Error
	 */
	public static function find_listicles() {
		$country = self::country();
		$system  = 'You research where an online shop should be listed. Third-party roundups ("best places to buy ...", "top 10 shops for ..."), local directories and comparison pages are what AI answer engines quote when shoppers ask where to buy, so being listed on them matters.';
		$ask     = 'Search the web, in English and in the local language, for roundup articles, "best of" lists, directories and comparison pages that list shops or websites selling: ' . self::topics() . ( $country ? " in {$country}" : '' ) . ". Prefer pages that list several shops and that rank in search. Leave out shops' own product pages and marketplaces' search results.\n\nFinish with a ```json block: [{\"url\": \"...\", \"title\": \"...\", \"type\": \"listicle|directory|comparison|forum|news\", \"about\": \"one line\"}]";

		$answer = Sox_SEO_Web::ask( $system, $ask, 6 );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$host = Sox_SEO_Web::host( home_url() );
		$old  = array();
		foreach ( self::listicles()['rows'] as $row ) {
			$old[ $row['url'] ] = $row;
		}
		$rows = array();
		foreach ( Sox_SEO_Web::json_list( $answer['text'] ) as $row ) {
			$url = isset( $row['url'] ) ? esc_url_raw( (string) $row['url'] ) : '';
			if ( ! $url || Sox_SEO_Web::host( $url ) === $host || isset( $rows[ $url ] ) ) {
				continue;
			}
			$rows[ $url ] = isset( $old[ $url ] ) ? $old[ $url ] : array(
				'url'     => $url,
				'title'   => sanitize_text_field( isset( $row['title'] ) ? $row['title'] : '' ),
				'site'    => Sox_SEO_Web::host( $url ),
				'type'    => sanitize_key( isset( $row['type'] ) ? $row['type'] : '' ),
				'about'   => sanitize_text_field( isset( $row['about'] ) ? $row['about'] : '' ),
				'checked' => 0,
				'ok'      => false,
				'named'   => false,
				'linked'  => false,
				'found'   => time(),
			);
		}
		// Keep earlier finds that this search did not return.
		$rows = array_slice( array_values( $rows + $old ), 0, 60 );
		update_option(
			self::LISTICLES,
			array(
				'time' => time(),
				'rows' => $rows,
			),
			false
		);
		$jobs = array();
		foreach ( $rows as $row ) {
			if ( empty( $row['checked'] ) ) {
				$jobs[] = array( 'url', $row['url'] );
			}
		}
		if ( $jobs ) {
			self::enqueue( $jobs );
		}
		return $rows;
	}

	/**
	 * Draft an email asking a site to list or mention the shop.
	 *
	 * @param string $url   Page.
	 * @param string $title Its title.
	 * @param string $kind  listicle|unlinked.
	 * @return array|WP_Error {subject, body}
	 */
	public static function pitch( $url, $title, $kind = 'listicle' ) {
		$ask  = 'unlinked' === $kind
			? "This page already mentions our shop by name but does not link to it. Write a short, friendly email to its editor thanking them for the mention and asking whether they would add a link to our site where we are mentioned.\n\n"
			: "Write a short, friendly email to the editor of this roundup asking them to consider adding our shop. Say in two or three sentences what we sell and what makes us useful to their readers, using only the shop facts given. No flattery, no promises of payment or link swaps.\n\n";
		$ask .= '<page url="' . esc_url( $url ) . '" title="' . esc_attr( $title ) . "\" />\n";
		$ask .= '<our_site>' . home_url( '/' ) . '</our_site>';

		return Sox_SEO_Anthropic::json(
			Sox_SEO_AI::system(),
			$ask,
			array(
				'type'                 => 'object',
				'properties'           => array(
					'subject' => array( 'type' => 'string' ),
					'body'    => array( 'type' => 'string' ),
				),
				'required'             => array( 'subject', 'body' ),
				'additionalProperties' => false,
			),
			4000,
			array( 'effort' => 'low' )
		);
	}

	/* ---- Press ------------------------------------------------------ */

	/**
	 * Write a press release from the owner's facts and save it as a draft
	 * news post.
	 *
	 * @param string $facts What happened, in the owner's words.
	 * @return array|WP_Error {post_id, edit_link, headline, text}
	 */
	public static function press_release( $facts ) {
		$facts = trim( (string) $facts );
		if ( mb_strlen( $facts ) < 30 ) {
			return new WP_Error( 'sox_seo_thin', __( 'Describe the news in a few sentences first: what is new, when, and why it matters to customers.', 'sox-seo' ) );
		}
		$ask  = "Write a press release from the news below, in the style news sites publish: a headline under 90 characters, a one-sentence subheadline, a dateline with the city, then the story in short paragraphs with the most important facts first, then a short 'About' paragraph about the shop from the shop facts.\n\n";
		$ask .= "Use only facts given here or in the shop facts. Do not invent quotes, figures, dates or partners. Where a quote from the owner would fit, write [Quote from the owner] for them to fill in.\n\n";
		$ask .= '<news>' . $facts . "</news>\n<site>" . home_url( '/' ) . '</site>';

		$data = Sox_SEO_Anthropic::json(
			Sox_SEO_AI::system(),
			$ask,
			array(
				'type'                 => 'object',
				'properties'           => array(
					'headline'    => array( 'type' => 'string' ),
					'subheadline' => array( 'type' => 'string' ),
					'dateline'    => array( 'type' => 'string' ),
					'paragraphs'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'about'       => array( 'type' => 'string' ),
				),
				'required'             => array( 'headline', 'subheadline', 'dateline', 'paragraphs', 'about' ),
				'additionalProperties' => false,
			),
			8000
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$paragraphs = array_values( array_filter( array_map( 'sanitize_textarea_field', (array) $data['paragraphs'] ) ) );
		if ( $paragraphs ) {
			$paragraphs[0] = sanitize_text_field( $data['dateline'] ) . ' — ' . $paragraphs[0];
		}
		$html  = '<p><strong>' . esc_html( $data['subheadline'] ) . '</strong></p>';
		foreach ( $paragraphs as $paragraph ) {
			$html .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		$html .= '<h2>' . esc_html( sprintf( /* translators: %s: shop name */ __( 'About %s', 'sox-seo' ), self::brands()[0] ) ) . '</h2><p>' . esc_html( $data['about'] ) . '</p>';
		$contact = trim( (string) self::setting( 'contact' ) );
		if ( '' !== $contact ) {
			$html .= '<h2>' . esc_html__( 'Media contact', 'sox-seo' ) . '</h2><p>' . nl2br( esc_html( $contact ) ) . '</p>';
		}

		$category = term_exists( 'news', 'category' );
		if ( ! $category ) {
			$category = wp_insert_term( __( 'News', 'sox-seo' ), 'category', array( 'slug' => 'news' ) );
		}
		$post_id = wp_insert_post(
			array(
				'post_type'     => 'post',
				'post_status'   => 'draft',
				'post_title'    => sanitize_text_field( $data['headline'] ),
				'post_content'  => $html,
				'post_excerpt'  => sanitize_text_field( $data['subheadline'] ),
				'post_category' => is_wp_error( $category ) ? array() : array( (int) $category['term_id'] ),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		update_post_meta( $post_id, '_sox_seo_press', 1 );

		$text = sanitize_text_field( $data['headline'] ) . "\n" . sanitize_text_field( $data['subheadline'] ) . "\n\n" . implode( "\n\n", $paragraphs ) . "\n\n" . sanitize_textarea_field( $data['about'] ) . ( $contact ? "\n\n" . $contact : '' );
		return array(
			'post_id'   => $post_id,
			'edit_link' => get_edit_post_link( $post_id, 'raw' ),
			'headline'  => sanitize_text_field( $data['headline'] ),
			'text'      => $text,
		);
	}

	/**
	 * Mark press releases as news articles.
	 *
	 * @param array $graph Graph.
	 * @return array
	 */
	public static function news_schema( $graph ) {
		if ( ! is_singular( 'post' ) || ! get_post_meta( get_queried_object_id(), '_sox_seo_press', true ) ) {
			return $graph;
		}
		foreach ( $graph as &$node ) {
			if ( isset( $node['@type'] ) && 'BlogPosting' === $node['@type'] ) {
				$node['@type'] = 'NewsArticle';
			}
		}
		return $graph;
	}

	/**
	 * @return array{time:int,rows:array}
	 */
	public static function outlets() {
		$saved = get_option( self::OUTLETS, array() );
		return is_array( $saved ) && isset( $saved['rows'] ) ? $saved : array(
			'time' => 0,
			'rows' => array(),
		);
	}

	/**
	 * Search for news sites and services that take press releases.
	 *
	 * @return array|WP_Error
	 */
	public static function find_outlets() {
		$country = self::country();
		$system  = 'You help a small online shop get press coverage.';
		$ask     = 'Search the web for news sites, business and lifestyle magazines, and press release services' . ( $country ? " in {$country} or serving it" : '' ) . ' that accept news from local businesses about: ' . self::topics() . '. For each, give the page where submissions or the newsroom contact are described, if you find it.' . "\n\nFinish with a ```json block: [{\"name\": \"...\", \"url\": \"...\", \"kind\": \"news site|magazine|press release service|blog\", \"how\": \"one line on how to submit\"}]";
		$answer  = Sox_SEO_Web::ask( $system, $ask, 5 );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$rows = array();
		foreach ( Sox_SEO_Web::json_list( $answer['text'] ) as $row ) {
			$url = isset( $row['url'] ) ? esc_url_raw( (string) $row['url'] ) : '';
			if ( $url ) {
				$rows[] = array(
					'name' => sanitize_text_field( isset( $row['name'] ) ? $row['name'] : Sox_SEO_Web::host( $url ) ),
					'url'  => $url,
					'kind' => sanitize_text_field( isset( $row['kind'] ) ? $row['kind'] : '' ),
					'how'  => sanitize_text_field( isset( $row['how'] ) ? $row['how'] : '' ),
				);
			}
		}
		$out = array(
			'time' => time(),
			'rows' => array_slice( $rows, 0, 30 ),
		);
		update_option( self::OUTLETS, $out, false );
		return $out;
	}
}
