<?php
/**
 * Semantic content network and outbound links.
 *
 * Topic map: Claude groups the site's pages into topic clusters, each with a
 * pillar page (usually a category), and lists the pages each cluster is
 * still missing. Pages of a cluster that do not link to their pillar get
 * links added, so search engines see the cluster as one topic.
 *
 * Outbound links: which other sites the pages link to and how, and, with web
 * search, trustworthy sources a page could cite.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Network {

	const MAP     = 'sox_seo_topic_map';
	const DONE    = '_sox_seo_cluster_done';
	const SOURCES = '_sox_seo_sources';
	const OBL     = 'sox_seo_obl';

	/**
	 * @var array<int,int[]>|null Post ID => other pages of its cluster.
	 */
	private static $index = null;

	/**
	 * @return array{built:int,clusters:array}
	 */
	public static function map() {
		$map = get_option( self::MAP, array() );
		return is_array( $map ) && isset( $map['clusters'] ) ? $map : array(
			'built'    => 0,
			'clusters' => array(),
		);
	}

	/**
	 * Pages of the same cluster as a post, pillar first.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	public static function cluster_of( $post_id ) {
		if ( null === self::$index ) {
			self::$index = array();
			foreach ( self::map()['clusters'] as $cluster ) {
				$pillar  = 'p' === substr( $cluster['pillar'], 0, 1 ) ? array( (int) substr( $cluster['pillar'], 1 ) ) : array();
				$members = array_merge( $pillar, $cluster['members'] );
				foreach ( $members as $id ) {
					self::$index[ $id ] = array_values( array_diff( $members, array( $id ) ) );
				}
			}
		}
		return isset( self::$index[ (int) $post_id ] ) ? self::$index[ (int) $post_id ] : array();
	}

	/**
	 * The cluster a post belongs to.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function cluster_for( $post_id ) {
		foreach ( self::map()['clusters'] as $cluster ) {
			if ( in_array( (int) $post_id, $cluster['members'], true ) || 'p' . (int) $post_id === $cluster['pillar'] ) {
				return $cluster;
			}
		}
		return null;
	}

	/**
	 * Address and name of a pillar ("p12" for a post, "t34" for a category).
	 *
	 * @param string $ref Pillar reference.
	 * @return array{url:string,name:string,keyword:string}|null
	 */
	public static function pillar( $ref ) {
		$id = (int) substr( (string) $ref, 1 );
		if ( 't' === substr( (string) $ref, 0, 1 ) ) {
			$term = get_term( $id );
			if ( ! $term || is_wp_error( $term ) ) {
				return null;
			}
			$link = get_term_link( $term );
			return is_wp_error( $link ) ? null : array(
				'url'     => $link,
				'name'    => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				'keyword' => trim( (string) strtok( Sox_SEO_Meta::get_term( $id, 'focus_keyword' ), ',' ) ),
			);
		}
		if ( $id && 'publish' === get_post_status( $id ) ) {
			return array(
				'url'     => get_permalink( $id ),
				'name'    => wp_strip_all_tags( get_the_title( $id ) ),
				'keyword' => trim( (string) strtok( (string) Sox_SEO_Meta::get_post( $id, 'focus_keyword' ), ',' ) ),
			);
		}
		return null;
	}

	/**
	 * Ask Claude to group the site into topic clusters.
	 *
	 * @return array|WP_Error The new map.
	 */
	public static function build() {
		$types = Sox_SEO_Meta::post_types();
		$ids   = get_posts(
			array(
				'post_type'      => $types,
				'post_status'    => 'publish',
				'posts_per_page' => 600,
				'fields'         => 'ids',
				'post__not_in'   => Sox_SEO_Meta::utility_page_ids(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			)
		);
		_prime_post_caches( $ids, true, true );
		$lines = array();
		foreach ( $ids as $id ) {
			if ( Sox_SEO_Meta::get_post( $id, 'noindex' ) ) {
				continue;
			}
			$cats = 'product' === get_post_type( $id ) ? wp_get_post_terms( $id, 'product_cat', array( 'fields' => 'names' ) ) : wp_get_post_terms( $id, 'category', array( 'fields' => 'names' ) );
			$lines[] = 'p' . $id . ' | ' . get_post_type( $id ) . ' | ' . wp_strip_all_tags( get_the_title( $id ) ) . ' | ' . trim( (string) strtok( (string) Sox_SEO_Meta::get_post( $id, 'focus_keyword' ), ',' ) ) . ' | ' . ( is_wp_error( $cats ) ? '' : implode( ', ', $cats ) );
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
				if ( 'uncategorized' !== $term->slug ) {
					$lines[] = 't' . $term->term_id . ' | ' . ( 'product_cat' === $taxonomy ? 'product category' : 'blog category' ) . ' | ' . html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) . ' | ' . (int) $term->count . ' items';
				}
			}
		}
		if ( count( $lines ) < 5 ) {
			return new WP_Error( 'sox_seo_thin', __( 'The site has too few pages for a topic map.', 'sox-seo' ) );
		}

		$ask  = "Group this site's pages into topic clusters: a semantic content network in which each cluster covers one topic a shopper searches for, with one pillar page that covers the topic broadly and supporting pages that cover parts of it. Search engines judge expertise on a topic by how fully a site covers it and how its pages on it link together.\n\n";
		$ask .= "Rules: 4 to 15 clusters. The pillar is the page that best covers the whole topic; for a shop this is usually a product category (t...) or a guide page. Each page (p...) goes in at most one cluster, as a member; leave out pages that fit no topic (legal pages, contact). In `missing`, list up to 4 pages the cluster lacks that shoppers search for (buying guides, comparisons, how-tos, care and setup), with a title in the site's language and one line on why. Use only ids from the list.\n\n";
		$ask .= "<pages format=\"id | type | title | focus keyword | categories\">\n" . implode( "\n", $lines ) . "\n</pages>";

		$data = Sox_SEO_Anthropic::json(
			Sox_SEO_AI::system(),
			$ask,
			array(
				'type'                 => 'object',
				'properties'           => array(
					'clusters' => array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'properties'           => array(
								'topic'   => array( 'type' => 'string' ),
								'pillar'  => array( 'type' => 'string' ),
								'members' => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
								'missing' => array(
									'type'  => 'array',
									'items' => array(
										'type'                 => 'object',
										'properties'           => array(
											'title' => array( 'type' => 'string' ),
											'why'   => array( 'type' => 'string' ),
										),
										'required'             => array( 'title', 'why' ),
										'additionalProperties' => false,
									),
								),
							),
							'required'             => array( 'topic', 'pillar', 'members', 'missing' ),
							'additionalProperties' => false,
						),
					),
				),
				'required'             => array( 'clusters' ),
				'additionalProperties' => false,
			),
			24000
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$known    = array_flip( array_map( static function ( $line ) {
			return strtok( $line, ' ' );
		}, $lines ) );
		$used     = array();
		$clusters = array();
		foreach ( (array) $data['clusters'] as $cluster ) {
			$pillar = (string) $cluster['pillar'];
			if ( ! isset( $known[ $pillar ] ) ) {
				continue;
			}
			$members = array();
			foreach ( (array) $cluster['members'] as $ref ) {
				$ref = (string) $ref;
				if ( 'p' === substr( $ref, 0, 1 ) && isset( $known[ $ref ] ) && $ref !== $pillar && ! isset( $used[ $ref ] ) ) {
					$used[ $ref ] = true;
					$members[]    = (int) substr( $ref, 1 );
				}
			}
			$missing = array();
			foreach ( (array) $cluster['missing'] as $row ) {
				$missing[] = array(
					'title' => sanitize_text_field( $row['title'] ),
					'why'   => sanitize_text_field( $row['why'] ),
				);
			}
			$clusters[] = array(
				'topic'   => sanitize_text_field( $cluster['topic'] ),
				'pillar'  => $pillar,
				'members' => $members,
				'missing' => $missing,
			);
		}
		$map = array(
			'built'    => time(),
			'clusters' => $clusters,
		);
		update_option( self::MAP, $map, false );
		self::$index = null;
		return $map;
	}

	/**
	 * Everything a page links to, as one string to search in.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function link_text( $post_id ) {
		$post = get_post( $post_id );
		$text = $post ? $post->post_content . ' ' . $post->post_excerpt : '';
		$data = get_post_meta( $post_id, '_elementor_data', true );
		if ( is_string( $data ) ) {
			$text .= str_replace( '\\/', '/', $data );
		}
		return $text;
	}

	/**
	 * Whether a page links to an address.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Address.
	 * @return bool
	 */
	public static function links_to( $post_id, $url ) {
		$path = untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$text = self::link_text( $post_id );
		return false !== strpos( $text, untrailingslashit( $url ) ) || ( '' !== $path && preg_match( '#href=\\\\?["\']' . preg_quote( $path, '#' ) . '/?\\\\?["\']#', $text ) );
	}

	/**
	 * Cluster pages that do not link to their pillar and have not been
	 * worked on since the map was made.
	 *
	 * @param int   $limit   Max.
	 * @param int[] $exclude Skip.
	 * @return int[]
	 */
	public static function needing_links( $limit, array $exclude = array() ) {
		$map = self::map();
		$out = array();
		foreach ( $map['clusters'] as $cluster ) {
			$pillar = self::pillar( $cluster['pillar'] );
			if ( ! $pillar ) {
				continue;
			}
			foreach ( $cluster['members'] as $id ) {
				if ( in_array( $id, $exclude, true ) || 'publish' !== get_post_status( $id ) || (int) get_post_meta( $id, self::DONE, true ) === (int) $map['built'] ) {
					continue;
				}
				if ( ! self::links_to( $id, $pillar['url'] ) ) {
					$out[] = $id;
					if ( count( $out ) >= $limit ) {
						return $out;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Add links from a page to its pillar and to pages of its cluster.
	 *
	 * @param int $post_id Post ID.
	 * @return int|WP_Error Links added.
	 */
	public static function link_page( $post_id ) {
		$cluster = self::cluster_for( $post_id );
		if ( ! $cluster ) {
			return new WP_Error( 'sox_seo_not_found', __( 'This page is not in a topic cluster.', 'sox-seo' ) );
		}
		$added  = 0;
		$pillar = self::pillar( $cluster['pillar'] );

		// Claude picks places in the text for links to cluster pages; pages of
		// the cluster are offered to it first.
		$suggestions = Sox_SEO_AI::link_suggestions( $post_id );
		if ( is_wp_error( $suggestions ) && 'sox_seo_thin' !== $suggestions->get_error_code() ) {
			return $suggestions;
		}
		$siblings = self::cluster_of( $post_id );
		$keep     = array();
		foreach ( is_array( $suggestions ) ? $suggestions : array() as $link ) {
			if ( in_array( (int) $link['target_id'], $siblings, true ) ) {
				$keep[] = $link;
			}
		}
		if ( $keep ) {
			$result = Sox_SEO_Links::apply( $post_id, $keep );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$added += $result;
		}

		// A category pillar is not a post Claude can be offered, so link its
		// name or keyword where the text uses it.
		if ( $pillar && ! self::links_to( $post_id, $pillar['url'] ) ) {
			foreach ( array_filter( array( $pillar['keyword'], $pillar['name'] ) ) as $anchor ) {
				$result = Sox_SEO_Links::insert( $post_id, array( array( $anchor, $pillar['url'] ) ) );
				if ( is_int( $result ) && $result ) {
					$added += $result;
					break;
				}
			}
		}
		update_post_meta( $post_id, self::DONE, (int) self::map()['built'] );
		return $added;
	}

	/**
	 * How well each cluster is linked: members that link to the pillar.
	 *
	 * @param array $cluster Cluster.
	 * @return array{linked:int,total:int}
	 */
	public static function coverage( array $cluster ) {
		$pillar = self::pillar( $cluster['pillar'] );
		$linked = 0;
		foreach ( $cluster['members'] as $id ) {
			if ( $pillar && self::links_to( $id, $pillar['url'] ) ) {
				$linked++;
			}
		}
		return array(
			'linked' => $linked,
			'total'  => count( $cluster['members'] ),
		);
	}

	/* ---- Outbound links -------------------------------------------- */

	/**
	 * Every link from the site's pages to other sites, by domain.
	 *
	 * @param bool $fresh Scan again instead of using the saved scan.
	 * @return array{scanned:int,domains:array,pages_without:int[],flags:array}
	 */
	public static function outbound( $fresh = false ) {
		$saved = get_transient( self::OBL );
		if ( ! $fresh && is_array( $saved ) ) {
			return $saved;
		}
		$host  = Sox_SEO_Web::host( home_url() );
		$ids   = get_posts(
			array(
				'post_type'      => Sox_SEO_Meta::post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 1000,
				'fields'         => 'ids',
			)
		);
		$out   = array(
			'scanned'       => count( $ids ),
			'time'          => time(),
			'domains'       => array(),
			'pages_without' => array(),
			'flags'         => array(),
		);
		$ignore = '/(^|\.)(' . preg_quote( $host, '/' ) . '|w\.org|wordpress\.org|gravatar\.com|elementor\.com|google\.com\/maps|wa\.me|whatsapp\.com|schema\.org)$/';
		foreach ( $ids as $id ) {
			$text  = str_replace( '\\"', '"', self::link_text( $id ) );
			$count = 0;
			if ( preg_match_all( '#<a\s[^>]*href=["\'](https?://[^"\']+)["\'][^>]*>#i', $text, $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $match ) {
					$url    = html_entity_decode( $match[1], ENT_QUOTES, 'UTF-8' );
					$domain = Sox_SEO_Web::host( $url );
					if ( '' === $domain || preg_match( $ignore, $domain ) ) {
						continue;
					}
					$count++;
					$rel = preg_match( '#rel=["\']([^"\']*)["\']#i', $match[0], $r ) ? strtolower( $r[1] ) : '';
					if ( ! isset( $out['domains'][ $domain ] ) ) {
						$out['domains'][ $domain ] = array(
							'links'    => 0,
							'pages'    => array(),
							'nofollow' => 0,
							'sponsored' => 0,
						);
					}
					$row          = &$out['domains'][ $domain ];
					$row['links']++;
					$row['pages'][ $id ] = true;
					$row['nofollow']    += false !== strpos( $rel, 'nofollow' ) ? 1 : 0;
					$row['sponsored']   += false !== strpos( $rel, 'sponsored' ) ? 1 : 0;
					unset( $row );
					if ( 0 === stripos( $url, 'http://' ) ) {
						$out['flags'][] = array( $id, $url, __( 'Insecure http:// link; use https:// if the site supports it.', 'sox-seo' ) );
					} elseif ( preg_match( '/[?&](ref|aff|affiliate|tag|partner)=/i', $url ) && false === strpos( $rel, 'sponsored' ) ) {
						$out['flags'][] = array( $id, $url, __( 'Looks like an affiliate or paid link. Google asks for rel="sponsored" on those.', 'sox-seo' ) );
					}
				}
			}
			// Guides and articles that cite no source are less trusted;
			// products and utility pages do not need to.
			if ( ! $count && in_array( get_post_type( $id ), array( 'post', 'page' ), true ) && mb_strlen( wp_strip_all_tags( get_post_field( 'post_content', $id ) ) ) > 1500 ) {
				$out['pages_without'][] = $id;
			}
		}
		foreach ( $out['domains'] as &$row ) {
			$row['pages'] = array_keys( $row['pages'] );
		}
		unset( $row );
		uasort(
			$out['domains'],
			static function ( $a, $b ) {
				return $b['links'] - $a['links'];
			}
		);
		set_transient( self::OBL, $out, DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * Find trustworthy pages this page could cite, with web search.
	 *
	 * @param int $post_id Post ID.
	 * @return array|WP_Error Saved suggestions.
	 */
	public static function find_sources( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'sox_seo_not_found', __( 'Post not found.', 'sox-seo' ) );
		}
		$text = Sox_SEO_AI::plain_content( $post );
		if ( mb_strlen( $text ) < 300 ) {
			return new WP_Error( 'sox_seo_thin', __( 'This page has too little text to cite sources in.', 'sox-seo' ) );
		}
		$host    = Sox_SEO_Web::host( home_url() );
		$system  = "You help a shop's website cite trustworthy sources. Pages that link to authoritative sources for their facts (manufacturers, safety and standards bodies, health organisations, government sites, encyclopaedias) are more trusted by search engines and by AI answer engines. Never suggest competitor shops, marketplaces, affiliate sites, forums or the site itself ({$host}).";
		$question  = "Search the web for 2 or 3 authoritative pages that back up facts on the page below, or give readers useful detail it does not have (for example the manufacturer's page for the product, a pool safety or water care guide from a health body). For each, pick `anchor_text`: a phrase of 2 to 6 words copied exactly from the page text, where the link belongs.\n\n";
		$question .= "Finish your reply with a JSON array in a ```json block: [{\"url\": \"...\", \"title\": \"...\", \"anchor_text\": \"...\", \"why\": \"...\"}]\n\n";
		$question .= '<page url="' . esc_url( get_permalink( $post ) ) . '" title="' . esc_attr( get_the_title( $post ) ) . "\">\n" . mb_substr( $text, 0, 12000 ) . "\n</page>";

		$answer = Sox_SEO_Web::ask( $system, $question, 4 );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$found = array();
		foreach ( Sox_SEO_Web::json_list( $answer['text'] ) as $row ) {
			$url    = isset( $row['url'] ) ? esc_url_raw( (string) $row['url'] ) : '';
			$anchor = isset( $row['anchor_text'] ) ? trim( (string) $row['anchor_text'] ) : '';
			if ( ! $url || Sox_SEO_Web::host( $url ) === $host ) {
				continue;
			}
			// Only addresses that load, not ones remembered wrong.
			$page = Sox_SEO_Web::check_page( $url, array() );
			if ( ! $page['ok'] ) {
				continue;
			}
			$found[] = array(
				'url'      => $url,
				'title'    => sanitize_text_field( isset( $row['title'] ) ? $row['title'] : $page['title'] ),
				'anchor'   => false !== mb_stripos( $text, $anchor ) ? $anchor : '',
				'why'      => sanitize_text_field( isset( $row['why'] ) ? $row['why'] : '' ),
				'added'    => false,
			);
		}
		update_post_meta( $post_id, self::SOURCES, wp_slash( $found ) );
		return $found;
	}

	/**
	 * Link a suggested source on the page.
	 *
	 * @param int $post_id Post ID.
	 * @param int $index   Suggestion.
	 * @return true|WP_Error
	 */
	public static function add_source( $post_id, $index ) {
		$found = get_post_meta( $post_id, self::SOURCES, true );
		if ( ! is_array( $found ) || empty( $found[ $index ]['anchor'] ) ) {
			return new WP_Error( 'sox_seo_not_found', __( 'There is no place in the text for this link. Add it by hand.', 'sox-seo' ) );
		}
		$result = Sox_SEO_Links::insert( $post_id, array( array( $found[ $index ]['anchor'], $found[ $index ]['url'] ) ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new WP_Error( 'sox_seo_not_found', __( 'The words could not be linked where they are (they may be in a heading or already linked). Add it by hand.', 'sox-seo' ) );
		}
		$found[ $index ]['added'] = true;
		update_post_meta( $post_id, self::SOURCES, wp_slash( $found ) );
		delete_transient( self::OBL );
		return true;
	}
}
