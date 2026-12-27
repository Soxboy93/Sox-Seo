<?php
/**
 * The shop as an entity: one consistent identity across its own site and its
 * profiles elsewhere, tied together in structured data, plus a check of the
 * structured data the site's pages really print.
 *
 * Search engines and AI engines decide what a business is by matching the
 * same name, address, phone and links across many places. The sameAs links
 * in the Organization markup point at those places; each profile should
 * name the shop and link back. This is the safe form of "entity stacking":
 * real profiles that agree with each other, not throwaway pages made to
 * link to the site, which Google treats as link spam.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Entity {

	const SCHEMA_CHECK = 'sox_seo_schema_check';

	public static function init() {
		add_filter( 'sox_seo_schema_graph', array( __CLASS__, 'organization' ), 5 );
		add_filter( 'sox_seo_product_schema', array( __CLASS__, 'brand' ), 20, 2 );
	}

	/**
	 * Profile sites a shop is usually expected to have.
	 *
	 * @return array<string,string> Host pattern => label.
	 */
	public static function expected_profiles() {
		return array(
			'facebook.com'                      => 'Facebook',
			'instagram.com'                     => 'Instagram',
			'tiktok.com'                        => 'TikTok',
			'youtube.com'                       => 'YouTube',
			'(x|twitter)\.com'                  => 'X (Twitter)',
			'linkedin.com'                      => 'LinkedIn',
			'(g\.page|maps\.app\.goo\.gl|google\.com)' => __( 'Google Business Profile', 'sox-seo' ),
			'wikidata.org'                      => 'Wikidata',
			'pinterest.com'                     => 'Pinterest',
		);
	}

	/**
	 * The shop's profile addresses from the settings.
	 *
	 * @return string[]
	 */
	public static function profiles() {
		return array_values( array_filter( array_map( 'esc_url_raw', preg_split( '/\s+/', (string) Sox_SEO_Options::get( 'org_social' ) ) ) ) );
	}

	/**
	 * Each profile with its last check, and the usual ones still missing.
	 *
	 * @return array{rows:array,missing:string[]}
	 */
	public static function profile_report() {
		$checks = Sox_SEO_Visibility::checks();
		$rows   = array();
		$hosts  = array();
		foreach ( self::profiles() as $url ) {
			$hosts[] = Sox_SEO_Web::host( $url );
			$rows[]  = array(
				'url'   => $url,
				'check' => isset( $checks[ md5( $url ) ] ) ? $checks[ md5( $url ) ] : null,
			);
		}
		$missing = array();
		foreach ( self::expected_profiles() as $pattern => $label ) {
			$found = false;
			foreach ( $hosts as $host ) {
				if ( preg_match( '/(^|\.)' . ( false !== strpos( $pattern, '(' ) ? $pattern : preg_quote( $pattern, '/' ) ) . '$/', $host ) ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				$missing[] = $label;
			}
		}
		return array(
			'rows'    => $rows,
			'missing' => $missing,
		);
	}

	/**
	 * Queue a check of every profile.
	 *
	 * @return int
	 */
	public static function start_profile_checks() {
		$jobs = array();
		foreach ( self::profiles() as $url ) {
			$jobs[] = array( 'url', $url );
		}
		if ( $jobs ) {
			Sox_SEO_Visibility::enqueue( $jobs );
		}
		return count( $jobs );
	}

	/**
	 * Say more about the shop in its Organization node: what it knows
	 * about, where it serves, how to reach it.
	 *
	 * @param array $graph Graph.
	 * @return array
	 */
	public static function organization( $graph ) {
		$org_id = home_url( '/' ) . '#organization';
		foreach ( $graph as &$node ) {
			if ( ! isset( $node['@id'] ) || $org_id !== $node['@id'] ) {
				continue;
			}
			if ( empty( $node['description'] ) ) {
				$description = trim( (string) Sox_SEO_Options::get( 'home_description' ) );
				$description = $description && false === strpos( $description, '%' ) ? $description : trim( get_bloginfo( 'description' ) );
				if ( $description ) {
					$node['description'] = $description;
				}
			}
			if ( empty( $node['knowsAbout'] ) ) {
				$topics = self::topics();
				if ( $topics ) {
					$node['knowsAbout'] = $topics;
				}
			}
			$country = (string) Sox_SEO_Options::get( 'local_country' );
			$country = 2 === strlen( $country ) ? $country : (string) Sox_SEO_Options::get( 'shipping_country' );
			if ( $country && empty( $node['areaServed'] ) ) {
				$node['areaServed'] = array(
					'@type' => 'Country',
					'name'  => strtoupper( $country ),
				);
			}
			$phone = (string) Sox_SEO_Options::get( 'local_phone' );
			if ( $phone && empty( $node['contactPoint'] ) ) {
				$languages = array( get_bloginfo( 'language' ) );
				foreach ( array_keys( Sox_SEO_Lang::languages() ) as $lang ) {
					$languages[] = $lang;
				}
				$node['contactPoint'] = array(
					'@type'             => 'ContactPoint',
					'telephone'         => $phone,
					'contactType'       => 'customer service',
					'availableLanguage' => array_values( array_unique( array_map( static function ( $code ) {
						return strtolower( substr( $code, 0, 2 ) );
					}, $languages ) ) ),
				);
				if ( $country ) {
					$node['contactPoint']['areaServed'] = strtoupper( $country );
				}
			}
		}
		return $graph;
	}

	/**
	 * Main product categories, as topics the shop knows.
	 *
	 * @return string[]
	 */
	private static function topics() {
		$cached = get_transient( 'sox_seo_entity_topics' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$names = array();
		if ( taxonomy_exists( 'product_cat' ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 10,
					'hide_empty' => true,
					'parent'     => 0,
				)
			);
			foreach ( is_wp_error( $terms ) ? array() : $terms as $term ) {
				if ( 'uncategorized' !== $term->slug ) {
					$names[] = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
				}
			}
		}
		set_transient( 'sox_seo_entity_topics', $names, DAY_IN_SECONDS );
		return $names;
	}

	/**
	 * Tie the product's brand to the brand's own site and profiles.
	 *
	 * @param array      $markup  Product JSON-LD.
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function brand( $markup, $product ) {
		$urls = array_values( array_filter( array_map( 'esc_url_raw', preg_split( '/\s+/', (string) Sox_SEO_Visibility::setting( 'brand_urls' ) ) ) ) );
		if ( ! $urls || empty( $markup['brand']['name'] ) ) {
			return $markup;
		}
		$default = trim( (string) Sox_SEO_Options::get( 'default_brand' ) );
		if ( $default && 0 === strcasecmp( $default, trim( (string) $markup['brand']['name'] ) ) && empty( $markup['brand']['sameAs'] ) ) {
			$markup['brand']['sameAs'] = $urls;
		}
		return $markup;
	}

	/* ---- Structured data check -------------------------------------- */

	/**
	 * One page of each kind, to check.
	 *
	 * @return array<string,string> Label => URL.
	 */
	public static function sample_urls() {
		$urls = array( __( 'Home page', 'sox-seo' ) => home_url( '/' ) );
		$pick = static function ( $type ) {
			$ids = get_posts(
				array(
					'post_type'      => $type,
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'orderby'        => 'modified',
					'post__not_in'   => array_merge( Sox_SEO_Meta::utility_page_ids(), array( (int) get_option( 'page_on_front' ) ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
				)
			);
			return $ids ? get_permalink( $ids[0] ) : '';
		};
		$labels = array(
			'product' => __( 'A product', 'sox-seo' ),
			'post'    => __( 'A blog post', 'sox-seo' ),
			'page'    => __( 'A page', 'sox-seo' ),
		);
		foreach ( $labels as $type => $label ) {
			if ( post_type_exists( $type ) ) {
				$url = $pick( $type );
				if ( $url ) {
					$urls[ $label ] = $url;
				}
			}
		}
		if ( taxonomy_exists( 'product_cat' ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'number'     => 1,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'hide_empty' => true,
				)
			);
			if ( ! is_wp_error( $terms ) && $terms ) {
				$urls[ __( 'A product category', 'sox-seo' ) ] = get_term_link( $terms[0] );
			}
		}
		return $urls;
	}

	/**
	 * Properties Google and AI engines use, by type.
	 *
	 * @return array<string,array{required:string[],recommended:string[]}>
	 */
	private static function rules() {
		return array(
			'Product'        => array(
				'required'    => array( 'name', 'image', 'offers' ),
				'recommended' => array( 'description', 'brand', 'sku', 'gtin|gtin8|gtin12|gtin13|gtin14|mpn', 'aggregateRating|review', 'offers.price', 'offers.priceCurrency', 'offers.availability', 'offers.shippingDetails', 'offers.hasMerchantReturnPolicy' ),
			),
			'Organization'   => array(
				'required'    => array( 'name', 'url' ),
				'recommended' => array( 'logo', 'sameAs', 'description', 'contactPoint|telephone' ),
			),
			'WebSite'        => array(
				'required'    => array( 'name', 'url' ),
				'recommended' => array( 'potentialAction' ),
			),
			'BreadcrumbList' => array(
				'required'    => array( 'itemListElement' ),
				'recommended' => array(),
			),
			'BlogPosting'    => array(
				'required'    => array( 'headline' ),
				'recommended' => array( 'image', 'datePublished', 'dateModified', 'author' ),
			),
			'NewsArticle'    => array(
				'required'    => array( 'headline' ),
				'recommended' => array( 'image', 'datePublished', 'dateModified', 'author' ),
			),
			'Article'        => array(
				'required'    => array( 'headline' ),
				'recommended' => array( 'image', 'datePublished', 'author' ),
			),
			'FAQPage'        => array(
				'required'    => array( 'mainEntity' ),
				'recommended' => array(),
			),
			'VideoObject'    => array(
				'required'    => array( 'name', 'thumbnailUrl', 'uploadDate' ),
				'recommended' => array( 'description', 'duration', 'contentUrl|embedUrl' ),
			),
			'WebPage'        => array(
				'required'    => array( 'name', 'url' ),
				'recommended' => array( 'description', 'about|mentions' ),
			),
		);
	}

	/**
	 * Fetch the sample pages and check their structured data.
	 *
	 * @return array Saved result.
	 */
	public static function check_schema() {
		$pages = array();
		$seen  = array();
		foreach ( self::sample_urls() as $label => $url ) {
			$page = self::check_schema_url( $label, $url );
			// The shop and site nodes are the same on every page: report
			// their gaps once.
			$page['issues'] = array_values(
				array_filter(
					$page['issues'],
					static function ( $issue ) use ( &$seen ) {
						if ( ! preg_match( '/^(Organization|WebSite|LocalBusiness|Store|OnlineStore) /', $issue[1] ) ) {
							return true;
						}
						if ( isset( $seen[ $issue[1] ] ) ) {
							return false;
						}
						$seen[ $issue[1] ] = true;
						return true;
					}
				)
			);
			$pages[] = $page;
		}
		$out = array(
			'time'  => time(),
			'pages' => $pages,
		);
		update_option( self::SCHEMA_CHECK, $out, false );
		return $out;
	}

	/**
	 * @param string $label Label.
	 * @param string $url   URL.
	 * @return array
	 */
	private static function check_schema_url( $label, $url ) {
		$row      = array(
			'label'  => $label,
			'url'    => $url,
			'types'  => array(),
			'issues' => array(),
		);
		$response = wp_remote_get(
			add_query_arg( 'sox_seo_nocache', time(), $url ),
			array(
				'timeout'    => 20,
				'user-agent' => 'Mozilla/5.0 (compatible; Sox SEO schema check)',
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$row['issues'][] = array( 'bad', __( 'The page could not be loaded.', 'sox-seo' ) );
			return $row;
		}
		$html  = (string) wp_remote_retrieve_body( $response );
		$nodes = array();
		if ( preg_match_all( '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m ) ) {
			foreach ( $m[1] as $json ) {
				$data = json_decode( trim( $json ), true );
				if ( ! is_array( $data ) ) {
					$row['issues'][] = array( 'bad', __( 'A block of structured data is not valid JSON, so search engines ignore it.', 'sox-seo' ) );
					continue;
				}
				$list = isset( $data['@graph'] ) ? $data['@graph'] : ( isset( $data[0] ) ? $data : array( $data ) );
				foreach ( (array) $list as $node ) {
					if ( is_array( $node ) ) {
						$nodes[] = $node;
					}
				}
			}
		}
		if ( ! $nodes ) {
			$row['issues'][] = array( 'bad', __( 'No structured data found.', 'sox-seo' ) );
			return $row;
		}
		// Nodes with the same @id describe one thing, wherever they are
		// printed; search engines merge them, so check them merged.
		$merged = array();
		foreach ( $nodes as $node ) {
			$id = isset( $node['@id'] ) && is_string( $node['@id'] ) ? $node['@id'] : '';
			if ( '' === $id ) {
				$merged[] = $node;
				continue;
			}
			if ( ! isset( $merged[ $id ] ) ) {
				$merged[ $id ] = $node;
				continue;
			}
			$types                   = array_values( array_unique( array_merge( (array) $merged[ $id ]['@type'], (array) ( isset( $node['@type'] ) ? $node['@type'] : array() ) ) ) );
			$merged[ $id ]           = array_merge( $node, $merged[ $id ] );
			$merged[ $id ]['@type'] = $types;
		}
		$nodes = array_values( $merged );
		$rules = self::rules();
		$count = array();
		foreach ( $nodes as $node ) {
			$types = (array) ( isset( $node['@type'] ) ? $node['@type'] : array() );
			foreach ( $types as $type ) {
				$count[ $type ] = isset( $count[ $type ] ) ? $count[ $type ] + 1 : 1;
				$row['types'][] = $type;
				$rule_type      = isset( $rules[ $type ] ) ? $type : '';
				// A business typed only as a kind of shop is still checked as one.
				if ( ! $rule_type && ! in_array( 'Organization', $types, true ) && in_array( $type, array( 'LocalBusiness', 'Store', 'OnlineStore' ), true ) ) {
					$rule_type = 'Organization';
				}
				if ( ! $rule_type ) {
					continue;
				}
				foreach ( array( 'required', 'recommended' ) as $level ) {
					foreach ( $rules[ $rule_type ][ $level ] as $want ) {
						if ( ! self::has( $node, $want ) ) {
							/* translators: 1: type, 2: property */
							$row['issues'][] = array( 'required' === $level ? 'bad' : 'warn', sprintf( __( '%1$s is missing %2$s.', 'sox-seo' ), $type, str_replace( '|', ' / ', $want ) ) );
						}
					}
				}
			}
		}
		foreach ( array( 'Product', 'Organization', 'WebSite', 'BreadcrumbList', 'FAQPage' ) as $type ) {
			if ( isset( $count[ $type ] ) && $count[ $type ] > 1 ) {
				/* translators: 1: type, 2: number */
				$row['issues'][] = array( 'warn', sprintf( __( '%1$s appears %2$d times. Two plugins may both be printing it; search engines may read the wrong one.', 'sox-seo' ), $type, $count[ $type ] ) );
			}
		}
		$row['types']  = array_values( array_unique( $row['types'] ) );
		$row['issues'] = array_values( array_unique( $row['issues'], SORT_REGULAR ) );
		return $row;
	}

	/**
	 * Whether a node has a property; "a|b" means either, "a.b" a nested one.
	 *
	 * @param array  $node Node.
	 * @param string $want Property.
	 * @return bool
	 */
	private static function has( array $node, $want ) {
		foreach ( explode( '|', $want ) as $option ) {
			$parts = explode( '.', $option );
			$value = $node;
			foreach ( $parts as $part ) {
				if ( isset( $value[0] ) && is_array( $value[0] ) ) {
					$value = $value[0];
				}
				if ( ! is_array( $value ) || ! isset( $value[ $part ] ) || '' === $value[ $part ] || array() === $value[ $part ] ) {
					$value = null;
					break;
				}
				$value = $value[ $part ];
			}
			if ( null !== $value ) {
				return true;
			}
		}
		return false;
	}
}
