<?php
/**
 * On-page SEO analysis. Runs locally, no API calls.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Analyzer {

	/**
	 * Post meta holding the last result, so lists and the dashboard do not
	 * score every page again on each visit.
	 */
	const CACHE_KEY = '_sox_seo_analysis';

	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'forget' ), 99 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_meta_change' ), 10, 3 );
		}
	}

	/**
	 * @param int $post_id Post ID.
	 */
	public static function forget( $post_id ) {
		delete_post_meta( (int) $post_id, self::CACHE_KEY );
	}

	/**
	 * A saved score is out of date once the page's SEO fields, builder
	 * content or featured image change.
	 *
	 * @param int|int[] $meta_id   Meta ID(s).
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 */
	public static function on_meta_change( $meta_id, $object_id, $meta_key ) {
		if ( self::CACHE_KEY === $meta_key ) {
			return;
		}
		if ( 0 === strpos( (string) $meta_key, '_sox_seo_' ) || in_array( $meta_key, array( '_elementor_data', '_thumbnail_id', 'rank_math_focus_keyword', 'rank_math_title', 'rank_math_description', '_yoast_wpseo_focuskw', '_yoast_wpseo_title', '_yoast_wpseo_metadesc' ), true ) ) {
			self::forget( $object_id );
		}
	}

	/**
	 * Score and open issues of a post, from the saved result when it is
	 * still current.
	 *
	 * @param int $post_id Post ID.
	 * @return array{score:int,issues:string[]}
	 */
	public static function cached( $post_id ) {
		$saved = get_post_meta( (int) $post_id, self::CACHE_KEY, true );
		if ( is_array( $saved ) && isset( $saved['v'], $saved['score'] ) && SOX_SEO_VERSION === $saved['v'] ) {
			return $saved;
		}
		$analysis = self::analyze( $post_id );
		$issues   = array();
		foreach ( $analysis['checks'] as $check ) {
			if ( 'good' !== $check['status'] ) {
				$issues[] = $check['label'];
			}
		}
		$saved = array(
			'v'      => SOX_SEO_VERSION,
			'score'  => (int) $analysis['score'],
			'issues' => $issues,
		);
		update_post_meta( (int) $post_id, self::CACHE_KEY, $saved );
		return $saved;
	}

	/**
	 * Score a post against the standard on-page checks.
	 *
	 * @param int        $post_id   Post ID.
	 * @param array|null $overrides Unsaved values from the editor: title, description, focus_keyword.
	 * @return array {score:int, checks: array<{status:string,label:string}>}
	 */
	public static function analyze( $post_id, $overrides = null ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array(
				'score'  => 0,
				'checks' => array(),
			);
		}

		$get = static function ( $field ) use ( $post_id, $overrides ) {
			if ( is_array( $overrides ) && isset( $overrides[ $field ] ) ) {
				return trim( (string) $overrides[ $field ] );
			}
			return Sox_SEO_Meta::get_post( $post_id, $field );
		};

		$title       = $get( 'title' );
		$description = $get( 'description' );
		$keyword     = $get( 'focus_keyword' );
		// Rank Math stores several comma-separated keywords; the first is primary.
		$keyword = trim( html_entity_decode( (string) strtok( $keyword, ',' ), ENT_QUOTES, 'UTF-8' ) );

		$html  = Sox_SEO_AI::source_html( $post );
		$text  = Sox_SEO_AI::plain_content( $post );
		$words = self::word_count( $text );

		$checks = array();
		$add    = static function ( $status, $label, $weight = 1 ) use ( &$checks ) {
			$checks[] = array(
				'status' => $status,
				'label'  => $label,
				'weight' => $weight,
			);
		};

		// Title.
		$len = mb_strlen( $title );
		if ( 0 === $len ) {
			$add( 'bad', __( 'No SEO title set. The post title is used as-is.', 'sox-seo' ), 2 );
		} elseif ( $len > 60 ) {
			/* translators: %d: character count */
			$add( 'ok', sprintf( __( 'SEO title is %d characters; Google usually cuts titles after about 60.', 'sox-seo' ), $len ), 2 );
		} elseif ( $len < 25 ) {
			/* translators: %d: character count */
			$add( 'ok', sprintf( __( 'SEO title is only %d characters. There is room to say more.', 'sox-seo' ), $len ), 2 );
		} else {
			$add( 'good', __( 'SEO title length is good.', 'sox-seo' ), 2 );
		}

		// Description.
		$len = mb_strlen( $description );
		if ( 0 === $len ) {
			$add( 'bad', __( 'No meta description. Google will pick its own snippet.', 'sox-seo' ), 2 );
		} elseif ( $len > 160 ) {
			/* translators: %d: character count */
			$add( 'ok', sprintf( __( 'Meta description is %d characters and will be cut off after about 160.', 'sox-seo' ), $len ), 2 );
		} elseif ( $len < 100 ) {
			/* translators: %d: character count */
			$add( 'ok', sprintf( __( 'Meta description is only %d characters. Aim for 120 to 155.', 'sox-seo' ), $len ), 2 );
		} else {
			$add( 'good', __( 'Meta description length is good.', 'sox-seo' ), 2 );
		}

		// Focus keyword placement.
		if ( '' === $keyword ) {
			$add( 'bad', __( 'No focus keyword set.', 'sox-seo' ), 2 );
		} else {
			$effective_title = '' !== $title ? $title : $post->post_title;
			$add(
				self::contains( $effective_title, $keyword ) ? 'good' : 'bad',
				self::contains( $effective_title, $keyword ) ? __( 'Focus keyword appears in the SEO title.', 'sox-seo' ) : __( 'Focus keyword is missing from the SEO title.', 'sox-seo' ),
				2
			);
			$add(
				self::contains( $description, $keyword ) ? 'good' : 'ok',
				self::contains( $description, $keyword ) ? __( 'Focus keyword appears in the meta description.', 'sox-seo' ) : __( 'Focus keyword is missing from the meta description.', 'sox-seo' )
			);

			// The address is the domain plus the page's own part, and a brand
			// in the domain (intexjor.com) is as visible there as in the path.
			$slug    = rawurldecode( $post->post_name );
			$host    = self::normalize( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$host    = str_replace( ' ', '', $host );
			$missing = array();
			foreach ( explode( ' ', self::normalize( $keyword ) ) as $word ) {
				if ( '' !== $word && false === mb_strpos( $host, $word ) ) {
					$missing[] = $word;
				}
			}
			$in_url = ! $missing || self::contains( $slug, implode( ' ', $missing ) );
			$add(
				$in_url ? 'good' : 'ok',
				$in_url ? __( 'Focus keyword appears in the URL.', 'sox-seo' ) : __( 'Focus keyword is not in the URL.', 'sox-seo' )
			);


			// The page's own name is its main heading, the first thing on the
			// page, so it counts as the start of the content.
			$body  = wp_strip_all_tags( $post->post_title ) . ' ' . $text;
			$intro = mb_substr( $body, 0, 600 );
			$add(
				self::contains( $intro, $keyword ) ? 'good' : 'ok',
				self::contains( $intro, $keyword ) ? __( 'Focus keyword appears near the start of the content.', 'sox-seo' ) : __( 'Focus keyword does not appear near the start of the content.', 'sox-seo' )
			);

			if ( $words >= 100 ) {
				$count   = self::occurrences( $body, $keyword );
				// Share of the text's words at which the phrase starts.
				$density = $count / $words * 100;
				if ( 0 === $count ) {
					$add( 'bad', __( 'Focus keyword never appears in the content.', 'sox-seo' ) );
				} elseif ( $density > 3 ) {
					/* translators: %s: density percentage */
					$add( 'ok', sprintf( __( 'Keyword density is %s%%, which reads as stuffing. Use it less.', 'sox-seo' ), number_format_i18n( $density, 1 ) ) );
				} else {
					/* translators: %d: number of times */
					$add( 'good', sprintf( _n( 'Focus keyword appears %d time in the content.', 'Focus keyword appears %d times in the content.', $count, 'sox-seo' ), $count ) );
				}
			}

			// Product descriptions use subheadings for specifications and
			// contents, where repeating the keyword would be forced.
			if ( 'product' !== $post->post_type && preg_match_all( '#<h[2-4][^>]*>(.*?)</h[2-4]>#is', $html, $headings ) ) {
				$found = false;
				foreach ( $headings[1] as $heading ) {
					if ( self::contains( wp_strip_all_tags( $heading ), $keyword ) ) {
						$found = true;
						break;
					}
				}
				$add(
					$found ? 'good' : 'ok',
					$found ? __( 'Focus keyword appears in a subheading.', 'sox-seo' ) : __( 'Focus keyword does not appear in any subheading.', 'sox-seo' )
				);
			}
		}

		// The shop page and the blog page show a list of products or posts
		// under whatever introduction they have. The list supplies the
		// pictures, links and length, so those are not asked of the intro.
		$listing = self::is_listing_page( $post_id );

		// Content length. Products are judged more leniently than articles.
		$minimum = 'product' === $post->post_type ? 100 : 300;
		if ( $listing ) {
			if ( $words ) {
				/* translators: %d: word count */
				$add( 'good', sprintf( __( 'The list has a %d-word introduction.', 'sox-seo' ), $words ) );
			} else {
				$add( 'ok', __( 'The list has no introduction. Add a sentence or two saying what is sold here.', 'sox-seo' ) );
			}
		} elseif ( $words >= $minimum ) {
			/* translators: %d: word count */
			$add( 'good', sprintf( __( 'Content is %d words long.', 'sox-seo' ), $words ) );
		} else {
			/* translators: 1: word count, 2: recommended minimum */
			$add( 'ok', sprintf( __( 'Content is %1$d words. Pages under %2$d words rarely rank on their own.', 'sox-seo' ), $words, $minimum ) );
		}

		// Images.
		if ( preg_match_all( '#<img\b[^>]*>#i', $html, $images ) ) {
			$missing = 0;
			foreach ( $images[0] as $img ) {
				if ( ! preg_match( '#\balt=("|\')(.*?)\1#is', $img, $alt ) || '' === trim( $alt[2] ) ) {
					$missing++;
				}
			}
			if ( $missing ) {
				/* translators: %d: number of images */
				$add( 'ok', sprintf( _n( '%d image in the content has no alt text.', '%d images in the content have no alt text.', $missing, 'sox-seo' ), $missing ) );
			} else {
				$add( 'good', __( 'All images in the content have alt text.', 'sox-seo' ) );
			}
		} elseif ( ! $listing && ! has_post_thumbnail( $post ) && ! preg_match( '#<(?:iframe|video)\b#i', $html ) ) {
			$add( 'ok', __( 'No images and no featured image.', 'sox-seo' ) );
		}

		// Links.
		$internal = 0;
		$external = 0;
		$host     = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( preg_match_all( '#<a\b[^>]*\bhref=("|\')(.*?)\1#i', $html, $links ) ) {
			foreach ( $links[2] as $href ) {
				$link_host = wp_parse_url( $href, PHP_URL_HOST );
				if ( ! $link_host || $link_host === $host ) {
					if ( 0 !== strpos( $href, '#' ) ) {
						$internal++;
					}
				} else {
					$external++;
				}
			}
		}
		// A product page links onward through its category, related products
		// and the menu, so links inside the description are not expected.
		if ( ( 'product' !== $post->post_type && ! $listing ) || $internal ) {
			$add(
				$internal ? 'good' : 'ok',
				/* translators: %d: number of links */
				$internal ? sprintf( _n( '%d internal link in the content.', '%d internal links in the content.', $internal, 'sox-seo' ), $internal ) : __( 'No internal links in the content. Link to related pages.', 'sox-seo' )
			);
		}

		// Score.
		$total  = 0;
		$earned = 0;
		foreach ( $checks as $check ) {
			$total += $check['weight'];
			if ( 'good' === $check['status'] ) {
				$earned += $check['weight'];
			} elseif ( 'ok' === $check['status'] ) {
				$earned += $check['weight'] / 2;
			}
		}

		return array(
			'score'  => $total ? (int) round( $earned / $total * 100 ) : 0,
			'checks' => $checks,
		);
	}

	/**
	 * Lower-case words only: entities decoded, punctuation and symbols
	 * (hyphens, ×, ™) turned into spaces. Works for any script.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalize( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', mb_strtolower( $text ) );
		return trim( $text );
	}

	/**
	 * Whether a text covers a keyword: every word of the keyword appears in
	 * it as a whole word, in any order. Search engines match this way, so
	 * "Intex Twin Airbed, 99 cm" covers the keyword "intex twin airbed", and
	 * a URL written with hyphens covers a keyword written with spaces.
	 *
	 * @param string $haystack Text.
	 * @param string $needle   Keyword.
	 * @return bool
	 */
	private static function contains( $haystack, $needle ) {
		$needle = self::normalize( $needle );
		if ( '' === $needle ) {
			return false;
		}
		$words = array_flip( array_map( array( __CLASS__, 'singular' ), explode( ' ', self::normalize( $haystack ) ) ) );
		foreach ( explode( ' ', $needle ) as $word ) {
			if ( ! isset( $words[ self::singular( $word ) ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * English plural reduced to its singular, so "pools" covers the keyword
	 * "pool" as it does for a search engine. Other words are left alone.
	 *
	 * @param string $word Lower-case word.
	 * @return string
	 */
	private static function singular( $word ) {
		if ( strlen( $word ) < 4 || ! preg_match( '/^[a-z]+$/', $word ) ) {
			return $word;
		}
		if ( 'ies' === substr( $word, -3 ) ) {
			return substr( $word, 0, -3 ) . 'y';
		}
		if ( preg_match( '/(?:ss|x|z|ch|sh)es$/', $word ) ) {
			return substr( $word, 0, -2 );
		}
		if ( 's' === substr( $word, -1 ) && ! preg_match( '/(?:ss|us|is)$/', $word ) ) {
			return substr( $word, 0, -1 );
		}
		return $word;
	}

	/**
	 * Whether a page is the WooCommerce shop page or the blog page.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_listing_page( $post_id ) {
		$post_id = (int) $post_id;
		if ( function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'shop' ) === $post_id ) {
			return true;
		}
		return 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $post_id;
	}

	/**
	 * How often the keyword is used in a text: the phrase itself, or, where
	 * the exact phrase never occurs, once if all of its words are present.
	 *
	 * @param string $text   Text.
	 * @param string $phrase Keyword.
	 * @return int
	 */
	private static function occurrences( $text, $phrase ) {
		$phrase = self::normalize( $phrase );
		if ( '' === $phrase ) {
			return 0;
		}
		$count = mb_substr_count( ' ' . self::normalize( $text ) . ' ', ' ' . $phrase . ' ' );
		return $count ? $count : ( self::contains( $text, $phrase ) ? 1 : 0 );
	}

	/**
	 * Word count that works for non-Latin scripts such as Arabic.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function word_count( $text ) {
		return (int) preg_match_all( '/[\p{L}\p{N}]+/u', $text );
	}
}
