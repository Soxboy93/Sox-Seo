<?php
/**
 * The AI Search screen: page checks, AI answers, citation sources, roundups,
 * entity, topic map, outbound links and press.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Geo {

	const SLUG = 'sox-seo-ai-search';

	/**
	 * @return array<string,string>
	 */
	private static function tabs() {
		return array(
			'overview' => __( 'Overview', 'sox-seo' ),
			'pages'    => __( 'Page check', 'sox-seo' ),
			'answers'  => __( 'AI answers', 'sox-seo' ),
			'seeds'    => __( 'Citation sources', 'sox-seo' ),
			'roundups' => __( 'Roundups', 'sox-seo' ),
			'entity'   => __( 'Entity & schema', 'sox-seo' ),
			'topics'   => __( 'Topic map', 'sox-seo' ),
			'links'    => __( 'Outbound links', 'sox-seo' ),
			'press'    => __( 'Press', 'sox-seo' ),
		);
	}

	/**
	 * @param string $tab  Tab.
	 * @param array  $args More query args.
	 * @return string
	 */
	private static function url( $tab, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	private static function tile( $label, $value, $tone = '' ) {
		echo '<div class="sox-seo-stat' . ( $tone ? ' sox-seo-stat-' . esc_attr( $tone ) : '' ) . '"><span class="sox-seo-stat-value">' . esc_html( $value ) . '</span><span class="sox-seo-stat-label">' . esc_html( $label ) . '</span></div>';
	}

	private static function notice( $text, $type = 'success' ) {
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $text ) . '</p></div>';
	}

	private static function button( $action, $label, $primary = false, array $fields = array() ) {
		echo '<form method="post" style="display:inline">';
		wp_nonce_field( 'sox_seo_geo' );
		echo '<input type="hidden" name="sox_geo_action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<button type="submit" class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	private static function running( $type ) {
		if ( Sox_SEO_Visibility::is_queued( $type ) || get_transient( Sox_SEO_Visibility::LOCK ) ) {
			echo '<p class="sox-seo-muted"><span class="spinner is-active" style="float:none;margin:0 6px 0 0"></span>' . esc_html__( 'Working in the background. This screen refreshes by itself.', 'sox-seo' ) . '</p>';
			echo '<meta http-equiv="refresh" content="20">';
			return true;
		}
		return false;
	}

	private static function error_line( $type, $arg = '' ) {
		$error = Sox_SEO_Visibility::last_error( $type, (string) $arg );
		if ( $error ) {
			self::notice( $error, 'error' );
		}
	}

	private static function yes( $value ) {
		return $value ? '<span class="sox-seo-chip sox-seo-chip-good">' . esc_html__( 'Yes', 'sox-seo' ) . '</span>' : '<span class="sox-seo-chip sox-seo-chip-bad">' . esc_html__( 'No', 'sox-seo' ) . '</span>';
	}

	/* ---- Actions ---------------------------------------------------- */

	/**
	 * Handle a form post; returns a message to show.
	 *
	 * @return array{0:string,1:string}|null [text, type], or a pitch.
	 */
	private static function handle() {
		if ( empty( $_POST['sox_geo_action'] ) || ! check_admin_referer( 'sox_seo_geo' ) ) {
			return null;
		}
		$action  = sanitize_key( wp_unslash( $_POST['sox_geo_action'] ) );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		switch ( $action ) {
			case 'settings':
				Sox_SEO_Visibility::save_settings( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
				return array( __( 'Saved.', 'sox-seo' ), 'success' );

			case 'check_page':
				if ( $post_id ) {
					Sox_SEO_Visibility::enqueue( array( array( 'semantic', $post_id ) ) );
				}
				return array( __( 'Checking the page. It takes about a minute.', 'sox-seo' ), 'success' );

			case 'rewrite':
				$result = Sox_SEO_Semantic::apply_rewrite( $post_id, absint( $_POST['index'] ) );
				return is_wp_error( $result ) ? array( $result->get_error_message(), 'error' ) : array( __( 'The passage on the page now uses the new wording.', 'sox-seo' ), 'success' );

			case 'answers_add':
				$indexes = isset( $_POST['answers'] ) ? array_map( 'absint', (array) $_POST['answers'] ) : array();
				$result  = Sox_SEO_Semantic::add_answers( $post_id, $indexes );
				if ( is_wp_error( $result ) ) {
					return array( $result->get_error_message(), 'error' );
				}
				/* translators: %d: number of answers */
				return array( sprintf( _n( '%d answer added to the end of the page and to its FAQ markup.', '%d answers added to the end of the page and to its FAQ markup.', $result, 'sox-seo' ), $result ), 'success' );

			case 'sources':
				Sox_SEO_Visibility::enqueue( array( array( 'sources', $post_id ) ) );
				return array( __( 'Searching the web for sources. It takes about a minute.', 'sox-seo' ), 'success' );

			case 'source_add':
				$result = Sox_SEO_Network::add_source( $post_id, absint( $_POST['index'] ) );
				return is_wp_error( $result ) ? array( $result->get_error_message(), 'error' ) : array( __( 'Link added.', 'sox-seo' ), 'success' );

			case 'answers_run':
				$count = Sox_SEO_Visibility::start_answers();
				/* translators: %d: number of questions */
				return $count ? array( sprintf( __( 'Asking %d questions in the background, about a minute each.', 'sox-seo' ), $count ), 'success' ) : array( __( 'Add some shopper questions first.', 'sox-seo' ), 'error' );

			case 'seed_checks':
				$count = Sox_SEO_Visibility::start_seed_checks();
				/* translators: %d: number of pages */
				return array( sprintf( __( 'Checking %d pages in the background.', 'sox-seo' ), $count ), 'success' );

			case 'listicles':
				Sox_SEO_Visibility::enqueue( array( array( 'listicles', '' ) ) );
				return array( __( 'Searching for roundups in the background. It takes a minute or two.', 'sox-seo' ), 'success' );

			case 'pitch':
				$url    = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
				$title  = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
				$kind   = isset( $_POST['kind'] ) && 'unlinked' === $_POST['kind'] ? 'unlinked' : 'listicle';
				$result = Sox_SEO_Visibility::pitch( $url, $title, $kind );
				if ( is_wp_error( $result ) ) {
					return array( $result->get_error_message(), 'error' );
				}
				return array( 'pitch', $url, $result );

			case 'profiles':
				Sox_SEO_Entity::start_profile_checks();
				return array( __( 'Checking your profiles in the background.', 'sox-seo' ), 'success' );

			case 'schema':
				Sox_SEO_Entity::check_schema();
				return array( __( 'Structured data checked.', 'sox-seo' ), 'success' );

			case 'topic_map':
				Sox_SEO_Visibility::enqueue( array( array( 'topic_map', '' ) ) );
				return array( __( 'Claude is grouping your pages into topics. It takes a minute or two.', 'sox-seo' ), 'success' );

			case 'cluster_links':
				Sox_SEO_Visibility::enqueue( array( array( 'cluster_links', 100 ) ) );
				return array( __( 'Adding links in the background, about one page a minute. Each change is saved as a revision.', 'sox-seo' ), 'success' );

			case 'obl_scan':
				Sox_SEO_Network::outbound( true );
				return array( __( 'Links scanned.', 'sox-seo' ), 'success' );

			case 'press':
				$facts  = isset( $_POST['facts'] ) ? sanitize_textarea_field( wp_unslash( $_POST['facts'] ) ) : '';
				$result = Sox_SEO_Visibility::press_release( $facts );
				if ( is_wp_error( $result ) ) {
					return array( $result->get_error_message(), 'error' );
				}
				return array( 'press', '', $result );

			case 'outlets':
				Sox_SEO_Visibility::enqueue( array( array( 'outlets', '' ) ) );
				return array( __( 'Searching for outlets in the background.', 'sox-seo' ), 'success' );
		}
		return null;
	}

	/* ---- Screen ----------------------------------------------------- */

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) && isset( $tabs[ $_GET['tab'] ] ) ? sanitize_key( $_GET['tab'] ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="wrap sox-seo"><h1>' . esc_html__( 'AI Search', 'sox-seo' ) . '</h1>';
		$message = self::handle();
		if ( $message && in_array( $message[0], array( 'pitch', 'press' ), true ) ) {
			self::show_result( $message );
		} elseif ( $message ) {
			self::notice( $message[0], $message[1] );
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			echo '<a href="' . esc_url( self::url( $key ) ) . '" class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav><div class="sox-seo-geo">';
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		echo '</div></div>';
	}

	private static function show_result( array $message ) {
		$data = $message[2];
		echo '<div class="notice notice-success"><div style="padding:8px 0">';
		if ( 'pitch' === $message[0] ) {
			/* translators: %s: page address */
			echo '<p><strong>' . esc_html( sprintf( __( 'Email draft for %s', 'sox-seo' ), $message[1] ) ) . '</strong> ' . esc_html__( 'Find the editor\'s address on their contact page, check the wording, and send it from your own email.', 'sox-seo' ) . '</p>';
			echo '<p><input type="text" class="large-text" readonly value="' . esc_attr( $data['subject'] ) . '"></p>';
			echo '<textarea class="large-text" rows="10" readonly>' . esc_textarea( $data['body'] ) . '</textarea>';
		} else {
			/* translators: %s: headline */
			echo '<p><strong>' . esc_html( sprintf( __( 'Press release saved as a draft post: %s', 'sox-seo' ), $data['headline'] ) ) . '</strong> <a class="button" href="' . esc_url( $data['edit_link'] ) . '">' . esc_html__( 'Review and publish', 'sox-seo' ) . '</a></p>';
			echo '<p>' . esc_html__( 'Fill in any [Quote from the owner], publish it on your site first, then send this text to outlets with a link to the published post.', 'sox-seo' ) . '</p>';
			echo '<textarea class="large-text" rows="12" readonly>' . esc_textarea( $data['text'] ) . '</textarea>';
		}
		echo '</div></div>';
	}

	/* ---- Tabs ------------------------------------------------------- */

	private static function tab_overview() {
		$answers   = Sox_SEO_Visibility::answers();
		$mentioned = count( array_filter( wp_list_pluck( $answers, 'mentioned' ) ) );
		$cited     = count( array_filter( wp_list_pluck( $answers, 'cited' ) ) );
		$summary   = Sox_SEO_Semantic::summary( 0 );
		$map       = Sox_SEO_Network::map();
		$listed    = count( array_filter( wp_list_pluck( Sox_SEO_Visibility::listicles()['rows'], 'named' ) ) );

		echo '<p>' . esc_html__( 'AI answer engines (Google AI Overviews and AI Mode, ChatGPT, Perplexity, Copilot) answer a shopper\'s question by searching, reading several pages and quoting the passages that answer it best, often with links. To be in those answers a shop needs pages that answer each part of the question plainly, facts machines can read, a clear identity, and mentions on the sites the engines trust.', 'sox-seo' ) . '</p>';
		echo '<div class="sox-seo-stats">';
		/* translators: 1: answers naming the shop, 2: questions asked */
		self::tile( __( 'AI answers that name you', 'sox-seo' ), $answers ? sprintf( '%1$d / %2$d', $mentioned, count( $answers ) ) : '—', $answers ? ( $mentioned ? 'good' : 'bad' ) : '' );
		self::tile( __( 'AI answers that cite your site', 'sox-seo' ), $answers ? sprintf( '%1$d / %2$d', $cited, count( $answers ) ) : '—', $answers ? ( $cited ? 'good' : 'bad' ) : '' );
		self::tile( __( 'Pages checked', 'sox-seo' ), (string) $summary['checked'] );
		self::tile( __( 'Shopper questions answered', 'sox-seo' ), $summary['checked'] ? $summary['average'] . '%' : '—', $summary['checked'] ? ( $summary['average'] >= 70 ? 'good' : 'bad' ) : '' );
		self::tile( __( 'Topic clusters', 'sox-seo' ), (string) count( $map['clusters'] ) );
		self::tile( __( 'Roundups that list you', 'sox-seo' ), (string) $listed );
		echo '</div>';

		$rows = array(
			array( 'pages', __( 'Query fan-out and passages', 'sox-seo' ), __( 'For each page: the questions an AI search splits the topic into, which ones the page answers, passages it could not quote, and answers to add.', 'sox-seo' ) ),
			array( 'pages', __( 'Semantic triples', 'sox-seo' ), __( 'The facts each page states, as subject - property - value. Product facts go into the product markup so engines read them as data.', 'sox-seo' ) ),
			array( 'answers', __( 'Non-branded mentions', 'sox-seo' ), __( 'Shopper questions that do not name you, put to an AI assistant with web search: does the answer name you, and cite your site?', 'sox-seo' ) ),
			array( 'seeds', __( 'Citation seed sites', 'sox-seo' ), __( 'The sites those answers lean on. Being mentioned there is how you get into the answers.', 'sox-seo' ) ),
			array( 'roundups', __( 'Third-party listicles', 'sox-seo' ), __( '"Best places to buy" roundups and directories, whether they list you, and an email to ask to be added.', 'sox-seo' ) ),
			array( 'entity', __( 'Entity and schema', 'sox-seo' ), __( 'Your profiles elsewhere, linked from your markup and checked to name you and link back; and a check of the structured data your pages really print.', 'sox-seo' ) ),
			array( 'topics', __( 'Semantic content network', 'sox-seo' ), __( 'Your pages grouped into topics with a pillar page each, the pages each topic is missing, and links between them.', 'sox-seo' ) ),
			array( 'links', __( 'Outbound links', 'sox-seo' ), __( 'Who your pages link to and how, and trustworthy sources a page could cite.', 'sox-seo' ) ),
			array( 'press', __( 'Press syndication', 'sox-seo' ), __( 'Press releases written from your news, kept on your site as news articles, and outlets that publish them.', 'sox-seo' ) ),
		);
		echo '<table class="widefat striped"><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td style="width:220px"><a href="' . esc_url( self::url( $row[0] ) ) . '"><strong>' . esc_html( $row[1] ) . '</strong></a></td><td>' . esc_html( $row[2] ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="sox-seo-muted">' . esc_html__( 'Web searches cost about $0.01 each on your Anthropic bill, on top of tokens. Searches run only when you start them here, or weekly for AI answers if you switch that on.', 'sox-seo' ) . '</p>';
	}

	private static function tab_pages() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $post_id && ! empty( $_GET['find'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$find    = sanitize_text_field( wp_unslash( $_GET['find'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			$post_id = is_numeric( $find ) ? (int) $find : url_to_postid( $find );
		}
		if ( $post_id && get_post( $post_id ) ) {
			self::page_detail( $post_id );
			return;
		}

		echo '<form method="get" style="margin:12px 0"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="pages">';
		echo '<input type="text" name="find" class="regular-text" placeholder="' . esc_attr__( 'Page address or ID', 'sox-seo' ) . '"> <button class="button">' . esc_html__( 'Open', 'sox-seo' ) . '</button></form>';

		$summary = Sox_SEO_Semantic::summary( 60 );
		$left    = Sox_SEO_Tasks::remaining( 'semantic' );
		/* translators: 1: checked pages, 2: unchecked pages */
		echo '<p>' . esc_html( sprintf( __( '%1$d pages checked, %2$d not yet.', 'sox-seo' ), $summary['checked'], $left ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=sox-seo-bulk' ) ) . '">' . esc_html__( 'Check them all from the Bulk AI Optimizer (half price in the background).', 'sox-seo' ) . '</a></p>';
		if ( ! $summary['weakest'] ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Pages that answer the fewest shopper questions', 'sox-seo' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Page', 'sox-seo' ) . '</th><th>' . esc_html__( 'Questions answered', 'sox-seo' ) . '</th><th>' . esc_html__( 'Passages to rewrite', 'sox-seo' ) . '</th><th>' . esc_html__( 'Answers ready to add', 'sox-seo' ) . '</th><th>' . esc_html__( 'Facts missing', 'sox-seo' ) . '</th></tr></thead><tbody>';
		foreach ( $summary['weakest'] as $id => $row ) {
			echo '<tr><td><a href="' . esc_url( self::url( 'pages', array( 'post' => $id ) ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a></td><td>' . esc_html( $row['score'] . '%' ) . '</td><td>' . esc_html( (string) $row['weak'] ) . '</td><td>' . esc_html( (string) $row['new'] ) . '</td><td>' . esc_html( (string) $row['gaps'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function page_detail( $post_id ) {
		$check = Sox_SEO_Semantic::get( $post_id );
		echo '<p><a href="' . esc_url( self::url( 'pages' ) ) . '">&larr; ' . esc_html__( 'All pages', 'sox-seo' ) . '</a></p>';
		echo '<h2>' . esc_html( get_the_title( $post_id ) ) . ' <a class="sox-seo-muted" style="font-size:13px" href="' . esc_url( get_permalink( $post_id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View', 'sox-seo' ) . '</a></h2>';
		self::error_line( 'semantic', $post_id );
		if ( ! self::running( 'semantic' ) ) {
			self::button( 'check_page', $check ? __( 'Check again', 'sox-seo' ) : __( 'Check this page', 'sox-seo' ), ! $check, array( 'post_id' => $post_id ) );
		}
		if ( ! $check ) {
			return;
		}
		/* translators: %s: time since */
		echo '<span class="sox-seo-muted">' . esc_html( sprintf( __( 'Checked %s ago.', 'sox-seo' ), human_time_diff( $check['checked'] ) ) ) . '</span>';

		echo '<h3>' . esc_html( sprintf( /* translators: %d: percent */ __( 'Shopper questions (query fan-out): %d%% answered', 'sox-seo' ), $check['score'] ) ) . '</h3>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Question', 'sox-seo' ) . '</th><th>' . esc_html__( 'Kind', 'sox-seo' ) . '</th><th>' . esc_html__( 'On the page', 'sox-seo' ) . '</th><th>' . esc_html__( 'Passage that answers it', 'sox-seo' ) . '</th></tr></thead><tbody>';
		$tones = array(
			'covered' => array( 'good', __( 'Answered', 'sox-seo' ) ),
			'partial' => array( 'warn', __( 'Partly', 'sox-seo' ) ),
			'missing' => array( 'bad', __( 'Missing', 'sox-seo' ) ),
		);
		foreach ( $check['fanout'] as $row ) {
			$tone = $tones[ $row['coverage'] ];
			echo '<tr><td>' . esc_html( $row['question'] ) . '</td><td>' . esc_html( $row['intent'] ) . '</td><td><span class="sox-seo-chip sox-seo-chip-' . esc_attr( $tone[0] ) . '">' . esc_html( $tone[1] ) . '</span></td><td class="sox-seo-muted">' . esc_html( $row['passage'] ) . '</td></tr>';
		}
		echo '</tbody></table>';

		if ( $check['new_passages'] ) {
			echo '<h3>' . esc_html__( 'Answers to add', 'sox-seo' ) . '</h3><p>' . esc_html__( 'Short answers written from this page and your shop facts. Added at the end of the page under their question, and to the page\'s FAQ markup.', 'sox-seo' ) . '</p>';
			echo '<form method="post">';
			wp_nonce_field( 'sox_seo_geo' );
			echo '<input type="hidden" name="sox_geo_action" value="answers_add"><input type="hidden" name="post_id" value="' . esc_attr( $post_id ) . '">';
			foreach ( $check['new_passages'] as $i => $row ) {
				$done = in_array( 'n' . $i, $check['done'], true );
				echo '<p><label><input type="checkbox" name="answers[]" value="' . esc_attr( $i ) . '" ' . ( $done ? 'disabled' : 'checked' ) . '> <strong>' . esc_html( $row['question'] ) . '</strong>' . ( $done ? ' <span class="sox-seo-chip sox-seo-chip-good">' . esc_html__( 'Added', 'sox-seo' ) . '</span>' : '' ) . '<br>' . esc_html( $row['answer'] ) . '</label></p>';
			}
			echo '<p><button class="button button-primary">' . esc_html__( 'Add the ticked answers to the page', 'sox-seo' ) . '</button></p></form>';
		}

		if ( $check['weak_passages'] ) {
			echo '<h3>' . esc_html__( 'Passages AI answers could not quote', 'sox-seo' ) . '</h3><p>' . esc_html__( 'Each one leans on the text around it. The rewrite names its subject and states the fact, so it can stand alone in an answer.', 'sox-seo' ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Now', 'sox-seo' ) . '</th><th>' . esc_html__( 'Suggested', 'sox-seo' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $check['weak_passages'] as $i => $row ) {
				echo '<tr><td>' . esc_html( $row['original'] ) . '<br><span class="sox-seo-muted">' . esc_html( $row['problem'] ) . '</span></td><td>' . esc_html( $row['rewrite'] ) . '</td><td>';
				if ( in_array( 'w' . $i, $check['done'], true ) ) {
					echo '<span class="sox-seo-chip sox-seo-chip-good">' . esc_html__( 'Done', 'sox-seo' ) . '</span>';
				} else {
					self::button( 'rewrite', __( 'Use this wording', 'sox-seo' ), false, array( 'post_id' => $post_id, 'index' => $i ) );
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		if ( $check['gaps'] ) {
			echo '<h3>' . esc_html__( 'Facts shoppers look for that the page does not give', 'sox-seo' ) . '</h3><p>' . esc_html__( 'Only you can add these. Each one you add answers another question.', 'sox-seo' ) . '</p><ul class="ul-disc">';
			foreach ( $check['gaps'] as $gap ) {
				echo '<li>' . esc_html( $gap ) . '</li>';
			}
			echo '</ul>';
		}

		if ( $check['triples'] ) {
			echo '<h3>' . esc_html__( 'Facts on the page (semantic triples)', 'sox-seo' ) . '</h3>';
			echo '<p>' . esc_html( 'product' === get_post_type( $post_id ) ? __( 'Facts about the product are added to its product markup as named properties.', 'sox-seo' ) : __( 'The facts the page states, in the form search engines store them.', 'sox-seo' ) ) . '</p>';
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Subject', 'sox-seo' ) . '</th><th>' . esc_html__( 'Property', 'sox-seo' ) . '</th><th>' . esc_html__( 'Value', 'sox-seo' ) . '</th></tr></thead><tbody>';
			foreach ( $check['triples'] as $row ) {
				echo '<tr><td>' . esc_html( $row['subject'] ) . '</td><td>' . esc_html( $row['predicate'] ) . '</td><td>' . esc_html( $row['object'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		$entities = array_merge( array( $check['main_entity'] ), $check['entities'] );
		echo '<h3>' . esc_html__( 'What the page is about', 'sox-seo' ) . '</h3><p>' . esc_html__( 'Things with a Wikipedia article are named in the page markup as what it is about and mentions, so engines link the page to known topics.', 'sox-seo' ) . '</p><p>';
		$shown = array();
		foreach ( $entities as $i => $row ) {
			if ( '' === $row['name'] || isset( $shown[ mb_strtolower( $row['name'] ) ] ) ) {
				continue;
			}
			$shown[ mb_strtolower( $row['name'] ) ] = true;
			$label = esc_html( $row['name'] . ( $row['type'] ? ' (' . $row['type'] . ')' : '' ) );
			echo '<span class="sox-seo-chip' . ( 0 === $i ? ' sox-seo-chip-good' : '' ) . '">' . ( $row['wikipedia'] ? '<a href="' . esc_url( $row['wikipedia'] ) . '" target="_blank" rel="noopener">' . $label . '</a>' : $label ) . '</span> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</p>';

		self::sources_box( $post_id );
	}

	private static function sources_box( $post_id ) {
		echo '<h3>' . esc_html__( 'Sources to cite', 'sox-seo' ) . '</h3><p>' . esc_html__( 'Trustworthy pages (the manufacturer, safety and health bodies) that back up this page. Linking to them makes the page more credible to search and AI engines. Uses up to 4 web searches.', 'sox-seo' ) . '</p>';
		self::error_line( 'sources', $post_id );
		if ( ! self::running( 'sources' ) ) {
			self::button( 'sources', __( 'Find sources', 'sox-seo' ), false, array( 'post_id' => $post_id ) );
		}
		$found = get_post_meta( $post_id, Sox_SEO_Network::SOURCES, true );
		if ( ! is_array( $found ) || ! $found ) {
			return;
		}
		echo '<table class="widefat striped" style="margin-top:8px"><thead><tr><th>' . esc_html__( 'Source', 'sox-seo' ) . '</th><th>' . esc_html__( 'Why', 'sox-seo' ) . '</th><th>' . esc_html__( 'Link from', 'sox-seo' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $found as $i => $row ) {
			echo '<tr><td><a href="' . esc_url( $row['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $row['title'] ? $row['title'] : $row['url'] ) . '</a><br><span class="sox-seo-muted">' . esc_html( Sox_SEO_Web::host( $row['url'] ) ) . '</span></td><td>' . esc_html( $row['why'] ) . '</td><td>' . esc_html( $row['anchor'] ? '"' . $row['anchor'] . '"' : __( 'No matching words; add by hand', 'sox-seo' ) ) . '</td><td>';
			if ( ! empty( $row['added'] ) ) {
				echo '<span class="sox-seo-chip sox-seo-chip-good">' . esc_html__( 'Linked', 'sox-seo' ) . '</span>';
			} elseif ( $row['anchor'] ) {
				self::button( 'source_add', __( 'Add link', 'sox-seo' ), false, array( 'post_id' => $post_id, 'index' => $i ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function settings_form( array $fields, $tab ) {
		$s = Sox_SEO_Visibility::settings();
		echo '<form method="post" action="' . esc_url( self::url( $tab ) ) . '"><table class="form-table">';
		wp_nonce_field( 'sox_seo_geo' );
		echo '<input type="hidden" name="sox_geo_action" value="settings">';
		// Keep the switches that are not on this form as they are.
		foreach ( array( 'weekly', 'schema' ) as $key ) {
			if ( ! isset( $fields[ $key ] ) && $s[ $key ] ) {
				echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="1">';
			}
		}
		foreach ( $fields as $key => $field ) {
			echo '<tr><th scope="row"><label for="sox-geo-' . esc_attr( $key ) . '">' . esc_html( $field[0] ) . '</label></th><td>';
			if ( 'checkbox' === $field[1] ) {
				echo '<label><input type="checkbox" id="sox-geo-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="1" ' . checked( ! empty( $s[ $key ] ), true, false ) . '> ' . esc_html( $field[2] ) . '</label>';
			} elseif ( 'model' === $field[1] ) {
				echo '<select id="sox-geo-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '">';
				foreach ( Sox_SEO_Options::models() as $id => $label ) {
					echo '<option value="' . esc_attr( $id ) . '" ' . selected( $s[ $key ], $id, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select><p class="description">' . esc_html( $field[2] ) . '</p>';
			} else {
				echo '<textarea id="sox-geo-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" rows="' . ( 'prompts' === $key ? 8 : 3 ) . '" class="large-text">' . esc_textarea( $s[ $key ] ) . '</textarea><p class="description">' . esc_html( $field[2] ) . '</p>';
			}
			echo '</td></tr>';
		}
		echo '</table><p><button class="button">' . esc_html__( 'Save', 'sox-seo' ) . '</button></p></form>';
	}

	private static function tab_answers() {
		echo '<p>' . esc_html__( 'Questions shoppers ask without naming you. Each one is put to Claude with web search, answering the way an AI assistant does, to see whether the answer names you and cites your site. It shows what the web offers on each question, which is what ChatGPT, Google and Perplexity draw on too; their exact answers will differ.', 'sox-seo' ) . '</p>';
		self::settings_form(
			array(
				'prompts' => array( __( 'Shopper questions', 'sox-seo' ), 'textarea', sprintf( /* translators: %d: max */ __( 'One per line, up to %d, in the words shoppers use, in each language. Do not include your shop name.', 'sox-seo' ), Sox_SEO_Visibility::MAX_PROMPTS ) ),
				'aliases' => array( __( 'Other names you go by', 'sox-seo' ), 'textarea', __( 'One per line, for example your name in Arabic. Your site name and address are always looked for.', 'sox-seo' ) ),
				'weekly'  => array( __( 'Weekly', 'sox-seo' ), 'checkbox', __( 'Ask every question again once a week (3 web searches each, about $0.05–0.10 per question).', 'sox-seo' ) ),
				'model'   => array( __( 'Model for web research', 'sox-seo' ), 'model', __( 'Sonnet reads search results well at about half the cost of Opus.', 'sox-seo' ) ),
			),
			'answers'
		);
		if ( ! self::running( 'prompt' ) ) {
			self::button( 'answers_run', __( 'Ask all questions now', 'sox-seo' ), true );
		}
		$answers = Sox_SEO_Visibility::answers();
		if ( ! $answers ) {
			return;
		}
		echo '<table class="widefat striped" style="margin-top:12px"><thead><tr><th>' . esc_html__( 'Question', 'sox-seo' ) . '</th><th>' . esc_html__( 'Names you', 'sox-seo' ) . '</th><th>' . esc_html__( 'Cites your site', 'sox-seo' ) . '</th><th>' . esc_html__( 'Your place', 'sox-seo' ) . '</th><th>' . esc_html__( 'Recommended instead', 'sox-seo' ) . '</th><th>' . esc_html__( 'History', 'sox-seo' ) . '</th></tr></thead><tbody>';
		foreach ( $answers as $row ) {
			$others = array();
			foreach ( array_slice( $row['recommended'], 0, 4 ) as $rec ) {
				$others[] = $rec['name'];
			}
			$history = '';
			foreach ( $row['history'] as $h ) {
				$history .= '<span title="' . esc_attr( wp_date( get_option( 'date_format' ), $h[0] ) ) . '" class="sox-seo-dot sox-seo-dot-' . ( $h[1] ? 'good' : 'bad' ) . '">●</span>';
			}
			echo '<tr><td><details><summary>' . esc_html( $row['prompt'] ) . '</summary><p class="sox-seo-muted">' . esc_html( $row['answer'] ) . '</p></details></td><td>' . self::yes( $row['mentioned'] ) . '</td><td>' . self::yes( $row['cited'] ) . '</td><td>' . esc_html( $row['position'] ? '#' . $row['position'] : '—' ) . '</td><td>' . esc_html( implode( ', ', $others ) ) . '</td><td>' . $history . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</tbody></table>';
	}

	private static function tab_seeds() {
		echo '<p>' . esc_html__( 'The sites the AI answers to your shopper questions cite and read. These are the citation seed sites for your topics: a mention or listing on them is what puts a shop into the answers. Check whether each page already names you; ask the ones that do not.', 'sox-seo' ) . '</p>';
		$seeds = Sox_SEO_Visibility::seeds();
		if ( ! $seeds ) {
			echo '<p><a class="button" href="' . esc_url( self::url( 'answers' ) ) . '">' . esc_html__( 'Ask the shopper questions first', 'sox-seo' ) . '</a></p>';
			return;
		}
		if ( ! self::running( 'url' ) ) {
			self::button( 'seed_checks', __( 'Check whether these pages name you', 'sox-seo' ), true );
		}
		echo '<table class="widefat striped" style="margin-top:12px"><thead><tr><th>' . esc_html__( 'Site', 'sox-seo' ) . '</th><th>' . esc_html__( 'Questions it shows up for', 'sox-seo' ) . '</th><th>' . esc_html__( 'Times cited', 'sox-seo' ) . '</th><th>' . esc_html__( 'Page', 'sox-seo' ) . '</th><th>' . esc_html__( 'Names you', 'sox-seo' ) . '</th><th>' . esc_html__( 'Links to you', 'sox-seo' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( array_slice( $seeds, 0, 40, true ) as $domain => $seed ) {
			$url   = (string) key( $seed['urls'] );
			$info  = current( $seed['urls'] );
			$check = $info['check'];
			echo '<tr><td><strong>' . esc_html( $domain ) . '</strong></td><td>' . esc_html( (string) $seed['prompts'] ) . '</td><td>' . esc_html( (string) $seed['cited'] ) . '</td><td><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( wp_html_excerpt( $info['title'] ? $info['title'] : $url, 60, '…' ) ) . '</a></td>';
			if ( null === $check ) {
				echo '<td colspan="2" class="sox-seo-muted">' . esc_html__( 'Not checked', 'sox-seo' ) . '</td><td></td>';
			} elseif ( empty( $check['ok'] ) ) {
				echo '<td colspan="2" class="sox-seo-muted">' . esc_html__( 'Could not be read', 'sox-seo' ) . '</td><td></td>';
			} else {
				echo '<td>' . self::yes( $check['named'] ) . '</td><td>' . self::yes( $check['linked'] ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( ! $check['linked'] ) {
					self::button( 'pitch', $check['named'] ? __( 'Ask for a link', 'sox-seo' ) : __( 'Ask to be added', 'sox-seo' ), false, array( 'url' => $url, 'title' => $info['title'], 'kind' => $check['named'] ? 'unlinked' : 'listicle' ) );
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	private static function tab_roundups() {
		echo '<p>' . esc_html__( '"Best places to buy …" lists, directories and comparison pages are among the pages AI answers quote most when shoppers ask where to buy. This finds the ones for what you sell and checks whether they list you.', 'sox-seo' ) . '</p>';
		self::settings_form(
			array(
				'topics' => array( __( 'What you sell', 'sox-seo' ), 'textarea', __( 'A few words, for example "Intex pools, air mattresses, pool accessories". Empty: your largest product categories.', 'sox-seo' ) ),
			),
			'roundups'
		);
		self::error_line( 'listicles' );
		if ( ! self::running( 'listicles' ) ) {
			self::button( 'listicles', __( 'Find roundups', 'sox-seo' ), true );
			echo '<span class="sox-seo-muted">' . esc_html__( 'Up to 6 web searches.', 'sox-seo' ) . '</span>';
		}
		$list = Sox_SEO_Visibility::listicles();
		if ( ! $list['rows'] ) {
			return;
		}
		echo '<table class="widefat striped" style="margin-top:12px"><thead><tr><th>' . esc_html__( 'Page', 'sox-seo' ) . '</th><th>' . esc_html__( 'Kind', 'sox-seo' ) . '</th><th>' . esc_html__( 'Lists you', 'sox-seo' ) . '</th><th>' . esc_html__( 'Links to you', 'sox-seo' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $list['rows'] as $row ) {
			echo '<tr><td><a href="' . esc_url( $row['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $row['title'] ? $row['title'] : $row['url'] ) . '</a><br><span class="sox-seo-muted">' . esc_html( $row['site'] . ( $row['about'] ? ' — ' . $row['about'] : '' ) ) . '</span></td><td>' . esc_html( $row['type'] ) . '</td>';
			if ( empty( $row['checked'] ) ) {
				echo '<td colspan="3" class="sox-seo-muted">' . esc_html__( 'Checking…', 'sox-seo' ) . '</td>';
			} elseif ( empty( $row['ok'] ) ) {
				echo '<td colspan="2" class="sox-seo-muted">' . esc_html__( 'Could not be read (open it to check)', 'sox-seo' ) . '</td><td>';
				self::button( 'pitch', __( 'Ask to be added', 'sox-seo' ), false, array( 'url' => $row['url'], 'title' => $row['title'] ) );
				echo '</td>';
			} else {
				echo '<td>' . self::yes( $row['named'] ) . '</td><td>' . self::yes( $row['linked'] ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( ! $row['linked'] ) {
					self::button( 'pitch', $row['named'] ? __( 'Ask for a link', 'sox-seo' ) : __( 'Ask to be added', 'sox-seo' ), false, array( 'url' => $row['url'], 'title' => $row['title'], 'kind' => $row['named'] ? 'unlinked' : 'listicle' ) );
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table><p class="sox-seo-muted">' . esc_html__( 'Do not pay for links in these lists: Google treats paid links without rel="sponsored" as spam.', 'sox-seo' ) . '</p>';
	}

	private static function tab_entity() {
		echo '<p>' . esc_html__( 'Search and AI engines decide who a business is by matching its name, address, phone and links across the web. Your profiles are listed in your Organization markup (sameAs); each one should name you and link back to your site. Real profiles that agree with each other are what works. Thin pages made only to link to you (Google Sites, Docs or blog "stacks") are treated as link spam.', 'sox-seo' ) . '</p>';
		$report = Sox_SEO_Entity::profile_report();
		echo '<h2>' . esc_html__( 'Your profiles', 'sox-seo' ) . '</h2>';
		if ( $report['rows'] ) {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Profile', 'sox-seo' ) . '</th><th>' . esc_html__( 'Loads', 'sox-seo' ) . '</th><th>' . esc_html__( 'Names you', 'sox-seo' ) . '</th><th>' . esc_html__( 'Links to your site', 'sox-seo' ) . '</th></tr></thead><tbody>';
			foreach ( $report['rows'] as $row ) {
				$c = $row['check'];
				echo '<tr><td><a href="' . esc_url( $row['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $row['url'] ) . '</a></td>';
				if ( null === $c ) {
					echo '<td colspan="3" class="sox-seo-muted">' . esc_html__( 'Not checked', 'sox-seo' ) . '</td>';
				} elseif ( empty( $c['ok'] ) ) {
					echo '<td>' . self::yes( false ) . '</td><td colspan="2" class="sox-seo-muted">' . esc_html__( 'Social sites often block automatic visits; open it to check.', 'sox-seo' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				} else {
					echo '<td>' . self::yes( true ) . '</td><td>' . self::yes( $c['named'] ) . '</td><td>' . self::yes( $c['linked'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</tr>';
			}
			echo '</tbody></table><p>';
			if ( ! self::running( 'url' ) ) {
				self::button( 'profiles', __( 'Check profiles', 'sox-seo' ) );
			}
			echo '</p>';
		} else {
			echo '<p>' . esc_html__( 'No profiles yet.', 'sox-seo' ) . '</p>';
		}
		if ( $report['missing'] ) {
			echo '<p>' . esc_html__( 'Not in your list:', 'sox-seo' ) . ' <strong>' . esc_html( implode( ', ', $report['missing'] ) ) . '</strong>. ' . esc_html__( 'Add the ones you have under Settings → Schema → Social profiles, one address per line. A Google Business Profile matters most for a local shop.', 'sox-seo' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=sox-seo-settings' ) ) . '">' . esc_html__( 'Settings', 'sox-seo' ) . '</a></p>';
		}

		self::settings_form(
			array(
				'brand_urls' => array( __( 'The brand you sell', 'sox-seo' ), 'textarea', __( 'Official site and Wikipedia page of your default brand, one per line. Product markup links the brand to them.', 'sox-seo' ) ),
				'schema'     => array( __( 'Page facts in markup', 'sox-seo' ), 'checkbox', __( 'Add the facts and topics found by the page check to the structured data.', 'sox-seo' ) ),
			),
			'entity'
		);

		echo '<h2>' . esc_html__( 'Structured data check', 'sox-seo' ) . '</h2><p>' . esc_html__( 'Loads one page of each kind as a visitor would and checks the structured data it really prints, from every plugin and the theme.', 'sox-seo' ) . '</p>';
		self::button( 'schema', __( 'Check structured data', 'sox-seo' ), true );
		$saved = get_option( Sox_SEO_Entity::SCHEMA_CHECK );
		if ( ! is_array( $saved ) ) {
			return;
		}
		/* translators: %s: time since */
		echo ' <span class="sox-seo-muted">' . esc_html( sprintf( __( 'Last checked %s ago.', 'sox-seo' ), human_time_diff( $saved['time'] ) ) ) . '</span>';
		echo '<table class="widefat striped" style="margin-top:8px"><thead><tr><th>' . esc_html__( 'Page', 'sox-seo' ) . '</th><th>' . esc_html__( 'Types found', 'sox-seo' ) . '</th><th>' . esc_html__( 'To improve', 'sox-seo' ) . '</th></tr></thead><tbody>';
		foreach ( $saved['pages'] as $page ) {
			echo '<tr><td><a href="' . esc_url( $page['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $page['label'] ) . '</a></td><td>' . esc_html( implode( ', ', $page['types'] ) ) . '</td><td>';
			if ( ! $page['issues'] ) {
				echo '<span class="sox-seo-chip sox-seo-chip-good">' . esc_html__( 'Complete', 'sox-seo' ) . '</span>';
			}
			foreach ( $page['issues'] as $issue ) {
				echo '<div><span class="sox-seo-chip sox-seo-chip-' . esc_attr( $issue[0] ) . '">' . esc_html( 'bad' === $issue[0] ? __( 'Fix', 'sox-seo' ) : __( 'Add', 'sox-seo' ) ) . '</span> ' . esc_html( $issue[1] ) . '</div>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function tab_topics() {
		echo '<p>' . esc_html__( 'A semantic content network: your pages grouped by topic, each topic with a pillar page that covers it broadly and supporting pages that link to it. Search engines judge how much a site knows about a topic by how fully it covers it and how its pages on it link together.', 'sox-seo' ) . '</p>';
		self::error_line( 'topic_map' );
		$map = Sox_SEO_Network::map();
		if ( ! self::running( 'topic_map' ) && ! self::running( 'cluster_links' ) ) {
			self::button( 'topic_map', $map['built'] ? __( 'Rebuild the topic map', 'sox-seo' ) : __( 'Build the topic map', 'sox-seo' ), ! $map['built'] );
			$need = count( Sox_SEO_Network::needing_links( 1000 ) );
			if ( $need ) {
				/* translators: %d: number of pages */
				self::button( 'cluster_links', sprintf( _n( 'Link %d page to its pillar', 'Link %d pages to their pillars', $need, 'sox-seo' ), $need ), true );
			}
		}
		if ( ! $map['clusters'] ) {
			return;
		}
		/* translators: %s: time since */
		echo ' <span class="sox-seo-muted">' . esc_html( sprintf( __( 'Built %s ago.', 'sox-seo' ), human_time_diff( $map['built'] ) ) ) . '</span>';
		echo '<table class="widefat striped" style="margin-top:8px"><thead><tr><th>' . esc_html__( 'Topic', 'sox-seo' ) . '</th><th>' . esc_html__( 'Pillar', 'sox-seo' ) . '</th><th>' . esc_html__( 'Pages linking to the pillar', 'sox-seo' ) . '</th><th>' . esc_html__( 'Pages the topic is missing', 'sox-seo' ) . '</th></tr></thead><tbody>';
		foreach ( $map['clusters'] as $cluster ) {
			$pillar = Sox_SEO_Network::pillar( $cluster['pillar'] );
			$cover  = Sox_SEO_Network::coverage( $cluster );
			$tone   = $cover['total'] && $cover['linked'] === $cover['total'] ? 'good' : ( $cover['linked'] ? 'warn' : 'bad' );
			echo '<tr><td><details><summary><strong>' . esc_html( $cluster['topic'] ) . '</strong></summary><ul class="ul-disc">';
			foreach ( $cluster['members'] as $id ) {
				echo '<li><a href="' . esc_url( self::url( 'pages', array( 'post' => $id ) ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a></li>';
			}
			echo '</ul></details></td><td>' . ( $pillar ? '<a href="' . esc_url( $pillar['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $pillar['name'] ) . '</a>' : '—' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<td><span class="sox-seo-chip sox-seo-chip-' . esc_attr( $tone ) . '">' . esc_html( $cover['linked'] . ' / ' . $cover['total'] ) . '</span></td><td>';
			foreach ( $cluster['missing'] as $row ) {
				echo '<div><strong>' . esc_html( $row['title'] ) . '</strong> <span class="sox-seo-muted">' . esc_html( $row['why'] ) . '</span></div>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function tab_links() {
		echo '<p>' . esc_html__( 'Links from your pages to other sites (OBLs). Citing trustworthy sources makes a page more credible; paid or affiliate links need rel="sponsored". Broken links are on the Link Audit screen.', 'sox-seo' ) . '</p>';
		$obl = Sox_SEO_Network::outbound();
		self::button( 'obl_scan', __( 'Scan again', 'sox-seo' ) );
		/* translators: 1: pages, 2: time since */
		echo ' <span class="sox-seo-muted">' . esc_html( sprintf( __( '%1$d pages scanned %2$s ago.', 'sox-seo' ), $obl['scanned'], human_time_diff( $obl['time'] ) ) ) . '</span>';

		if ( $obl['flags'] ) {
			echo '<h2>' . esc_html__( 'To fix', 'sox-seo' ) . '</h2><table class="widefat striped"><tbody>';
			foreach ( array_slice( $obl['flags'], 0, 50 ) as $flag ) {
				echo '<tr><td><a href="' . esc_url( get_edit_post_link( $flag[0] ) ) . '">' . esc_html( get_the_title( $flag[0] ) ) . '</a></td><td>' . esc_html( $flag[1] ) . '</td><td>' . esc_html( $flag[2] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Sites you link to', 'sox-seo' ) . '</h2>';
		if ( ! $obl['domains'] ) {
			echo '<p>' . esc_html__( 'Your pages do not link to other sites yet.', 'sox-seo' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Site', 'sox-seo' ) . '</th><th>' . esc_html__( 'Links', 'sox-seo' ) . '</th><th>' . esc_html__( 'Pages', 'sox-seo' ) . '</th><th>nofollow</th><th>sponsored</th></tr></thead><tbody>';
			foreach ( array_slice( $obl['domains'], 0, 60, true ) as $domain => $row ) {
				echo '<tr><td>' . esc_html( $domain ) . '</td><td>' . esc_html( (string) $row['links'] ) . '</td><td>' . esc_html( (string) count( $row['pages'] ) ) . '</td><td>' . esc_html( (string) $row['nofollow'] ) . '</td><td>' . esc_html( (string) $row['sponsored'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		if ( $obl['pages_without'] ) {
			echo '<h2>' . esc_html__( 'Long pages that cite no source', 'sox-seo' ) . '</h2><p>' . esc_html__( 'Open one to find trustworthy sources to link to.', 'sox-seo' ) . '</p><ul class="ul-disc">';
			foreach ( array_slice( $obl['pages_without'], 0, 30 ) as $id ) {
				echo '<li><a href="' . esc_url( self::url( 'pages', array( 'post' => $id ) ) ) . '">' . esc_html( get_the_title( $id ) ) . '</a></li>';
			}
			echo '</ul>';
		}
	}

	private static function tab_press() {
		echo '<p>' . esc_html__( 'Press syndication: news about your shop published on your own site first, then sent to news sites that may republish it. Coverage earns mentions on sites AI engines trust. Links in press releases count for nothing in Google (it asks for them to be nofollow); the value is the mention and the readers.', 'sox-seo' ) . '</p>';
		self::settings_form(
			array(
				'contact' => array( __( 'Media contact', 'sox-seo' ), 'textarea', __( 'Name, phone and email printed at the end of each release.', 'sox-seo' ) ),
			),
			'press'
		);
		echo '<h2>' . esc_html__( 'Write a press release', 'sox-seo' ) . '</h2>';
		echo '<form method="post">';
		wp_nonce_field( 'sox_seo_geo' );
		echo '<input type="hidden" name="sox_geo_action" value="press"><textarea name="facts" rows="6" class="large-text" placeholder="' . esc_attr__( 'What is new, when, and why it matters to customers. For example: the new 2027 Intex pool range is in stock, delivery across Jordan in 1–2 days, free delivery over 25 JOD.', 'sox-seo' ) . '"></textarea>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Write it and save as a draft post', 'sox-seo' ) . '</button> <span class="sox-seo-muted">' . esc_html__( 'Saved in the News category, marked up as a news article.', 'sox-seo' ) . '</span></p></form>';

		echo '<h2>' . esc_html__( 'Where to send it', 'sox-seo' ) . '</h2>';
		self::error_line( 'outlets' );
		if ( ! self::running( 'outlets' ) ) {
			self::button( 'outlets', __( 'Find outlets', 'sox-seo' ) );
			echo '<span class="sox-seo-muted">' . esc_html__( 'Up to 5 web searches.', 'sox-seo' ) . '</span>';
		}
		$outlets = Sox_SEO_Visibility::outlets();
		if ( $outlets['rows'] ) {
			echo '<table class="widefat striped" style="margin-top:8px"><thead><tr><th>' . esc_html__( 'Outlet', 'sox-seo' ) . '</th><th>' . esc_html__( 'Kind', 'sox-seo' ) . '</th><th>' . esc_html__( 'How to submit', 'sox-seo' ) . '</th></tr></thead><tbody>';
			foreach ( $outlets['rows'] as $row ) {
				echo '<tr><td><a href="' . esc_url( $row['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $row['name'] ) . '</a></td><td>' . esc_html( $row['kind'] ) . '</td><td>' . esc_html( $row['how'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p class="sox-seo-muted">' . esc_html__( 'Ask outlets that republish a release word for word to link to the original on your site, or to mark their copy rel="canonical" to it, so search engines credit your page.', 'sox-seo' ) . '</p>';
	}
}
