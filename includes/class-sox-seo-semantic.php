<?php
/**
 * Page check for AI search: the questions a search breaks a topic into
 * (query fan-out) and whether the page answers each, passages that do not
 * stand on their own, the facts the page states as subject-predicate-object
 * triples, and the things it is about.
 *
 * AI answer engines quote passages, not pages. A passage that names its
 * subject and gives a fact in one or two sentences can be lifted into an
 * answer; one that says "it" and relies on the paragraph above cannot.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Semantic {

	const META     = '_sox_seo_semantic';
	const VERSION  = 1;
	const WIKI_OK  = 'sox_seo_wiki_ok';

	public static function init() {
		if ( Sox_SEO_Visibility::setting( 'schema' ) ) {
			add_filter( 'sox_seo_schema_graph', array( __CLASS__, 'schema' ) );
			add_filter( 'sox_seo_product_schema', array( __CLASS__, 'product_schema' ), 10, 2 );
		}
	}

	/**
	 * JSON schema of the check.
	 *
	 * @return array
	 */
	private static function json_schema() {
		$string = array( 'type' => 'string' );
		$object = static function ( array $props ) {
			return array(
				'type'                 => 'object',
				'properties'           => $props,
				'required'             => array_keys( $props ),
				'additionalProperties' => false,
			);
		};
		return $object(
			array(
				'main_entity'   => $object(
					array(
						'name'      => $string,
						'type'      => $string,
						'wikipedia' => $string,
					)
				),
				'fanout'        => array(
					'type'  => 'array',
					'items' => $object(
						array(
							'question' => $string,
							'intent'   => array(
								'type' => 'string',
								'enum' => array( 'informational', 'comparison', 'transactional', 'local', 'support' ),
							),
							'coverage' => array(
								'type' => 'string',
								'enum' => array( 'covered', 'partial', 'missing' ),
							),
							'passage'  => $string,
						)
					),
				),
				'weak_passages' => array(
					'type'  => 'array',
					'items' => $object(
						array(
							'original' => $string,
							'problem'  => $string,
							'rewrite'  => $string,
						)
					),
				),
				'new_passages'  => array(
					'type'  => 'array',
					'items' => $object(
						array(
							'question' => $string,
							'answer'   => $string,
						)
					),
				),
				'gaps'          => array(
					'type'  => 'array',
					'items' => $string,
				),
				'triples'       => array(
					'type'  => 'array',
					'items' => $object(
						array(
							'subject'       => $string,
							'predicate'     => $string,
							'object'        => $string,
							'about_product' => array( 'type' => 'boolean' ),
						)
					),
				),
				'entities'      => array(
					'type'  => 'array',
					'items' => $object(
						array(
							'name'      => $string,
							'type'      => $string,
							'wikipedia' => $string,
						)
					),
				),
			)
		);
	}

	/**
	 * Check a page with Claude and save the result.
	 *
	 * @param int $post_id Post ID.
	 * @return array|WP_Error Saved check.
	 */
	public static function audit( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'sox_seo_not_found', __( 'Post not found.', 'sox-seo' ) );
		}
		$keyword = trim( (string) strtok( (string) Sox_SEO_Meta::get_post( $post_id, 'focus_keyword' ), ',' ) );

		$ask  = "Check this page for AI search: Google AI Overviews, ChatGPT, Perplexity and similar engines that answer a question by quoting passages from several pages.\n\n";
		$ask .= "1. fanout: an AI engine expands a search for this page's topic" . ( $keyword ? " (focus keyword: \"{$keyword}\")" : '' ) . " into the related sub-questions a shopper would ask: what it is, sizes and specifications, how it compares, price and where to buy, delivery and returns, setup, care, safety. List 6 to 12 such questions, in the page's language. For each, say whether the page answers it (covered, partial, missing) and copy the page's own sentence that answers it into `passage` (empty when missing).\n";
		$ask .= "2. weak_passages: up to 5 passages that a search engine could not quote on their own, because they say \"it\" or \"this\" without naming the subject, bury the fact in marketing words, or need the paragraph before them. `original` must be copied character for character from the page text. `rewrite` says the same thing in one to three self-contained sentences that name the subject and state the fact plainly. Do not add facts that are not in the page or the shop facts.\n";
		$ask .= "3. new_passages: for questions marked missing or partial that the page text or the shop facts DO answer (delivery, payment, returns, warranty), write a self-contained answer of 30 to 70 words. Never answer from general knowledge or guesses.\n";
		$ask .= "4. gaps: facts shoppers need that neither the page nor the shop facts give, for the owner to add (for example: exact dimensions, capacity, what is in the box). Short phrases.\n";
		$ask .= "5. triples: up to 20 facts the page states, as subject - predicate - object (\"Intex 26700 Prism Frame pool\" - \"water capacity\" - \"6,503 litres\"). Only facts stated on the page. Set about_product true when the subject is the product this page sells.\n";
		$ask .= "6. main_entity and entities: what the page is about and the brands, product types, places and organisations it mentions, with a schema.org type (Product, Brand, Organization, Place, Thing). For general topics and places, give the English or Arabic Wikipedia URL only when you are sure that exact article is about this thing; otherwise an empty string. Leave it empty for brands, companies and products.\n\n";
		$ask .= Sox_SEO_AI::post_context( $post, 24000 );

		$data = Sox_SEO_Anthropic::json(
			Sox_SEO_AI::system( Sox_SEO_Meta::post_language( $post_id ) ),
			$ask,
			self::json_schema(),
			16000
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return self::save( $post_id, $data );
	}

	/**
	 * Clean and store a check.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    Claude's reply.
	 * @return array
	 */
	private static function save( $post_id, array $data ) {
		$text  = self::normalize( Sox_SEO_AI::plain_content( get_post( $post_id ) ) );
		$clean = static function ( $value ) {
			return trim( wp_strip_all_tags( (string) $value ) );
		};

		$fanout = array();
		foreach ( (array) $data['fanout'] as $row ) {
			$question = $clean( $row['question'] );
			if ( '' !== $question ) {
				$fanout[] = array(
					'question' => $question,
					'intent'   => sanitize_key( $row['intent'] ),
					'coverage' => in_array( $row['coverage'], array( 'covered', 'partial', 'missing' ), true ) ? $row['coverage'] : 'missing',
					'passage'  => $clean( $row['passage'] ),
				);
			}
		}

		// A passage to rewrite has to be on the page, or it cannot be replaced.
		$weak = array();
		foreach ( (array) $data['weak_passages'] as $row ) {
			$original = $clean( $row['original'] );
			$rewrite  = $clean( $row['rewrite'] );
			if ( '' === $original || '' === $rewrite || false === mb_strpos( $text, self::normalize( $original ) ) ) {
				continue;
			}
			$weak[] = array(
				'original' => $original,
				'problem'  => $clean( $row['problem'] ),
				'rewrite'  => $rewrite,
			);
		}

		$new = array();
		foreach ( (array) $data['new_passages'] as $row ) {
			if ( '' !== $clean( $row['question'] ) && '' !== $clean( $row['answer'] ) ) {
				$new[] = array(
					'question' => $clean( $row['question'] ),
					'answer'   => $clean( $row['answer'] ),
				);
			}
		}

		$triples = array();
		foreach ( (array) $data['triples'] as $row ) {
			if ( '' !== $clean( $row['subject'] ) && '' !== $clean( $row['predicate'] ) && '' !== $clean( $row['object'] ) ) {
				$triples[] = array(
					'subject'       => $clean( $row['subject'] ),
					'predicate'     => $clean( $row['predicate'] ),
					'object'        => $clean( $row['object'] ),
					'about_product' => ! empty( $row['about_product'] ),
				);
			}
		}

		$entity   = static function ( $row ) use ( $clean ) {
			$type = preg_replace( '/[^A-Za-z]/', '', (string) $row['type'] );
			// Company and brand names collide often ("Intex" on Wikipedia is
			// an unrelated electronics maker), so only general topics and
			// places get a Wikipedia link. The shop's own brand is linked from
			// the official pages set on the AI Search screen.
			$generic = ! in_array( $type, array( 'Brand', 'Organization', 'Corporation', 'Person', 'Product' ), true );
			return array(
				'name'      => $clean( $row['name'] ),
				'type'      => $type,
				'wikipedia' => $generic ? self::wikipedia( (string) $row['wikipedia'] ) : '',
			);
		};
		$entities = array();
		foreach ( (array) $data['entities'] as $row ) {
			$row = $entity( $row );
			if ( '' !== $row['name'] ) {
				$entities[] = $row;
			}
		}

		$check = array(
			'version'       => self::VERSION,
			'checked'       => time(),
			'main_entity'   => $entity( (array) $data['main_entity'] ),
			'fanout'        => $fanout,
			'weak_passages' => $weak,
			'new_passages'  => $new,
			'gaps'          => array_values( array_filter( array_map( $clean, (array) $data['gaps'] ) ) ),
			'triples'       => array_slice( $triples, 0, 20 ),
			'entities'      => array_slice( $entities, 0, 15 ),
			'done'          => array(),
		);
		$check['score'] = self::score( $check );
		update_post_meta( $post_id, self::META, wp_slash( $check ) );
		return $check;
	}

	/**
	 * Share of the fan-out questions the page answers, 0-100.
	 *
	 * @param array $check Check.
	 * @return int
	 */
	public static function score( array $check ) {
		if ( empty( $check['fanout'] ) ) {
			return 0;
		}
		$points = 0;
		foreach ( $check['fanout'] as $row ) {
			$points += 'covered' === $row['coverage'] ? 1 : ( 'partial' === $row['coverage'] ? 0.5 : 0 );
		}
		return (int) round( 100 * $points / count( $check['fanout'] ) );
	}

	/**
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function get( $post_id ) {
		$check = get_post_meta( $post_id, self::META, true );
		return is_array( $check ) && ! empty( $check['checked'] ) ? $check : null;
	}

	/**
	 * Lowercase, single-spaced text without punctuation, for matching.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function normalize( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		return mb_strtolower( trim( preg_replace( '/[\s\p{P}]+/u', ' ', $text ) ) );
	}

	/**
	 * A Wikipedia address, kept only when the article really exists.
	 * Remembered for a month so pages do not ask Wikipedia again.
	 *
	 * @param string $url Address Claude gave.
	 * @return string
	 */
	private static function wikipedia( $url ) {
		$url = esc_url_raw( trim( $url ) );
		if ( ! preg_match( '~^https://(en|ar)\.wikipedia\.org/wiki/[^\s?#]+$~', $url ) ) {
			return '';
		}
		$known = get_option( self::WIKI_OK, array() );
		$known = is_array( $known ) ? $known : array();
		$key   = md5( $url );
		if ( isset( $known[ $key ] ) && $known[ $key ]['t'] > time() - MONTH_IN_SECONDS ) {
			return $known[ $key ]['ok'] ? $url : '';
		}
		$response = wp_safe_remote_head(
			$url,
			array(
				'timeout'     => 6,
				'redirection' => 2,
				'user-agent'  => 'Sox SEO (WordPress plugin; ' . home_url( '/' ) . ')',
			)
		);
		$ok = ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response );
		if ( ! is_wp_error( $response ) ) {
			$known[ $key ] = array(
				'ok' => $ok,
				't'  => time(),
			);
			update_option( self::WIKI_OK, array_slice( $known, -500, null, true ), false );
		}
		return $ok ? $url : '';
	}

	/* ---- Applying ---------------------------------------------------- */

	/**
	 * Put one rewritten passage on the page in place of the original.
	 *
	 * @param int $post_id Post ID.
	 * @param int $index   Index in weak_passages.
	 * @return true|WP_Error
	 */
	public static function apply_rewrite( $post_id, $index ) {
		$check = self::get( $post_id );
		if ( ! $check || ! isset( $check['weak_passages'][ $index ] ) ) {
			return new WP_Error( 'sox_seo_not_found', __( 'Run the check again; this suggestion is no longer there.', 'sox-seo' ) );
		}
		$row  = $check['weak_passages'][ $index ];
		$done = self::replace_text( $post_id, $row['original'], esc_html( $row['rewrite'] ) );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$check['done'][] = 'w' . $index;
		update_post_meta( $post_id, self::META, wp_slash( $check ) );
		return true;
	}

	/**
	 * Add the written answers to the end of the page as questions and
	 * answers, and to its FAQ markup, since they are now on the page.
	 *
	 * @param int   $post_id Post ID.
	 * @param int[] $indexes Indexes in new_passages.
	 * @return int|WP_Error Number added.
	 */
	public static function add_answers( $post_id, array $indexes ) {
		$check = self::get( $post_id );
		if ( ! $check ) {
			return new WP_Error( 'sox_seo_not_found', __( 'Check the page first.', 'sox-seo' ) );
		}
		$rows = array();
		foreach ( $indexes as $index ) {
			if ( isset( $check['new_passages'][ $index ] ) && ! in_array( 'n' . $index, $check['done'], true ) ) {
				$rows[ $index ] = $check['new_passages'][ $index ];
			}
		}
		if ( ! $rows ) {
			return 0;
		}
		$html = '';
		foreach ( $rows as $row ) {
			$html .= '<h3>' . esc_html( $row['question'] ) . '</h3><p>' . esc_html( $row['answer'] ) . '</p>';
		}
		$html = '<div class="sox-seo-answers">' . $html . '</div>';

		$added = self::append_html( $post_id, $html );
		if ( is_wp_error( $added ) ) {
			return $added;
		}

		$faqs = get_post_meta( $post_id, '_sox_seo_faq', true );
		$faqs = is_array( $faqs ) ? $faqs : array();
		foreach ( $rows as $index => $row ) {
			$faqs[]          = $row;
			$check['done'][] = 'n' . $index;
		}
		update_post_meta( $post_id, '_sox_seo_faq', wp_slash( $faqs ) );
		update_post_meta( $post_id, self::META, wp_slash( $check ) );
		return count( $rows );
	}

	/**
	 * Replace a passage, wherever the page keeps its text.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $old     Text as shown on the page.
	 * @param string $new     Replacement HTML.
	 * @return true|WP_Error
	 */
	public static function replace_text( $post_id, $old, $new ) {
		$post = get_post( $post_id );
		// The text can be stored as typed or with HTML entities.
		$variants = array_unique( array( $old, esc_html( $old ), str_replace( '&', '&amp;', $old ), htmlspecialchars( $old, ENT_NOQUOTES ) ) );

		if ( Sox_SEO_Links::can_edit_content( $post_id ) ) {
			foreach ( array( 'post_content', 'post_excerpt' ) as $field ) {
				foreach ( $variants as $variant ) {
					if ( false !== strpos( $post->$field, $variant ) ) {
						$result = wp_update_post(
							array(
								'ID'   => $post_id,
								$field => wp_slash( self::replace_once( $post->$field, $variant, $new ) ),
							),
							true
						);
						return is_wp_error( $result ) ? $result : true;
					}
				}
			}
			return new WP_Error( 'sox_seo_not_found', __( 'The passage could not be found as written (it may contain formatting). Copy the new wording in by hand.', 'sox-seo' ) );
		}

		if ( ! current_user_can( 'unfiltered_html' ) ) {
			return new WP_Error( 'sox_seo_builder', __( 'Only an administrator or editor can change an Elementor page from here.', 'sox-seo' ) );
		}
		$raw  = get_post_meta( $post_id, '_elementor_data', true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( is_array( $data ) && self::replace_in_elementor( $data, $variants, $new ) ) {
			Sox_SEO_Links::save_elementor( $post_id, $raw, $data );
			return true;
		}
		// Product short descriptions stay in post_excerpt on Elementor pages.
		foreach ( $variants as $variant ) {
			if ( false !== strpos( $post->post_excerpt, $variant ) ) {
				wp_update_post(
					array(
						'ID'           => $post_id,
						'post_excerpt' => wp_slash( self::replace_once( $post->post_excerpt, $variant, $new ) ),
					)
				);
				return true;
			}
		}
		return new WP_Error( 'sox_seo_not_found', __( 'The passage could not be found as written (it may contain formatting). Copy the new wording in with the Elementor editor.', 'sox-seo' ) );
	}

	/**
	 * @param string $haystack Text.
	 * @param string $old      Find.
	 * @param string $new      Replace.
	 * @return string
	 */
	private static function replace_once( $haystack, $old, $new ) {
		$at = strpos( $haystack, $old );
		return false === $at ? $haystack : substr_replace( $haystack, $new, $at, strlen( $old ) );
	}

	/**
	 * Replace text in the first Elementor text setting that holds it.
	 *
	 * @param array    $elements Elements, edited in place.
	 * @param string[] $variants Ways the text may be stored.
	 * @param string   $new      Replacement.
	 * @return bool
	 */
	private static function replace_in_elementor( array &$elements, array $variants, $new ) {
		foreach ( $elements as &$element ) {
			if ( isset( $element['elType'] ) && 'widget' === $element['elType'] && ! empty( $element['settings'] ) && is_array( $element['settings'] ) ) {
				foreach ( $element['settings'] as $key => $value ) {
					if ( ! is_string( $value ) || 0 === strpos( $key, '_' ) ) {
						continue;
					}
					foreach ( $variants as $variant ) {
						if ( false !== strpos( $value, $variant ) ) {
							// Headings and titles take plain text.
							$element['settings'][ $key ] = self::replace_once( $value, $variant, in_array( $key, array( 'editor', 'description', 'text', 'tab_content', 'description_text' ), true ) ? $new : wp_strip_all_tags( $new ) );
							return true;
						}
					}
				}
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) && self::replace_in_elementor( $element['elements'], $variants, $new ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Add HTML to the end of a page's text.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $html    HTML.
	 * @return true|WP_Error
	 */
	private static function append_html( $post_id, $html ) {
		$post = get_post( $post_id );
		if ( Sox_SEO_Links::can_edit_content( $post_id ) ) {
			$result = wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => wp_slash( rtrim( $post->post_content ) . "\n\n" . $html ),
				),
				true
			);
			return is_wp_error( $result ) ? $result : true;
		}
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			return new WP_Error( 'sox_seo_builder', __( 'Only an administrator or editor can change an Elementor page from here.', 'sox-seo' ) );
		}
		$raw  = get_post_meta( $post_id, '_elementor_data', true );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ! $data ) {
			return new WP_Error( 'sox_seo_builder', __( 'This Elementor page could not be read. Add the answers in the Elementor editor.', 'sox-seo' ) );
		}
		$widget = array(
			'id'         => substr( md5( uniqid( '', true ) ), 0, 7 ),
			'elType'     => 'widget',
			'widgetType' => 'text-editor',
			'settings'   => array( 'editor' => $html ),
			'elements'   => array(),
		);
		// Into the last container, or the last column of the last section.
		$last = count( $data ) - 1;
		if ( isset( $data[ $last ]['elType'] ) && 'container' === $data[ $last ]['elType'] ) {
			$data[ $last ]['elements'][] = $widget;
		} elseif ( isset( $data[ $last ]['elType'] ) && 'section' === $data[ $last ]['elType'] && ! empty( $data[ $last ]['elements'] ) ) {
			$column                                         = count( $data[ $last ]['elements'] ) - 1;
			$data[ $last ]['elements'][ $column ]['elements'][] = $widget;
		} else {
			return new WP_Error( 'sox_seo_builder', __( 'This page layout is not one Sox SEO can add to safely. Copy the answers in with the Elementor editor.', 'sox-seo' ) );
		}
		Sox_SEO_Links::save_elementor( $post_id, $raw, $data );
		return true;
	}

	/* ---- Structured data -------------------------------------------- */

	/**
	 * Say what the page is about and what it mentions, with links to the
	 * Wikipedia article of each, so search engines tie the page to known
	 * entities.
	 *
	 * @param array $graph Graph.
	 * @return array
	 */
	public static function schema( $graph ) {
		if ( ! is_singular() ) {
			return $graph;
		}
		$check = self::get( get_queried_object_id() );
		if ( ! $check ) {
			return $graph;
		}
		$thing = static function ( $row ) {
			$type = in_array( $row['type'], array( 'Product', 'Brand', 'Organization', 'Place', 'Thing', 'Person', 'Event', 'CreativeWork' ), true ) ? $row['type'] : 'Thing';
			return array_filter(
				array(
					'@type'  => 'Product' === $type ? 'Thing' : $type,
					'name'   => $row['name'],
					'sameAs' => $row['wikipedia'],
				)
			);
		};
		$mentions = array();
		foreach ( $check['entities'] as $row ) {
			if ( $row['wikipedia'] && $row['wikipedia'] !== $check['main_entity']['wikipedia'] ) {
				$mentions[] = $thing( $row );
			}
		}
		foreach ( $graph as &$node ) {
			$types = (array) ( isset( $node['@type'] ) ? $node['@type'] : array() );
			if ( in_array( 'WebPage', $types, true ) || in_array( 'CollectionPage', $types, true ) ) {
				if ( ! empty( $check['main_entity']['wikipedia'] ) && empty( $node['about'] ) ) {
					$node['about'] = $thing( $check['main_entity'] );
				}
				if ( $mentions && empty( $node['mentions'] ) ) {
					$node['mentions'] = $mentions;
				}
			}
		}
		return $graph;
	}

	/**
	 * Add the product facts found on the page as named properties, so
	 * search and shopping engines can read "capacity: 6,503 litres" as a
	 * fact rather than as prose.
	 *
	 * @param array      $markup  Product JSON-LD.
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function product_schema( $markup, $product ) {
		$check = self::get( $product->get_id() );
		if ( ! $check || ! empty( $markup['additionalProperty'] ) ) {
			return $markup;
		}
		$props = array();
		$seen  = array();
		foreach ( $check['triples'] as $row ) {
			$name = mb_strtolower( $row['predicate'] );
			if ( empty( $row['about_product'] ) || isset( $seen[ $name ] ) || mb_strlen( $row['object'] ) > 120 ) {
				continue;
			}
			$seen[ $name ] = true;
			$props[]       = array(
				'@type' => 'PropertyValue',
				'name'  => $row['predicate'],
				'value' => $row['object'],
			);
		}
		if ( $props ) {
			$markup['additionalProperty'] = array_slice( $props, 0, 15 );
		}
		return $markup;
	}

	/* ---- Bulk ------------------------------------------------------- */

	/**
	 * Published pages not checked yet, products and landing pages first.
	 *
	 * @param int   $limit   Max.
	 * @param int[] $exclude Skip.
	 * @param array $types   Post types.
	 * @return WP_Query
	 */
	public static function unchecked_query( $limit, array $exclude = array(), array $types = array() ) {
		return new WP_Query(
			array(
				'post_type'      => $types ? $types : Sox_SEO_Meta::post_types(),
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'post__not_in'   => array_merge( $exclude, Sox_SEO_Meta::utility_page_ids() ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
				'orderby'        => array(
					'type'     => 'ASC',
					'modified' => 'DESC',
				),
				'no_found_rows'  => 1 === $limit ? false : true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => self::META,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}

	/**
	 * Average fan-out coverage of checked pages, and the weakest ones.
	 *
	 * @param int $limit Pages to list.
	 * @return array{checked:int,average:int,weakest:array}
	 */
	public static function summary( $limit = 25 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE meta_key = %s AND p.post_status = 'publish'", self::META ) ); // phpcs:ignore WordPress.DB
		$list = array();
		foreach ( $rows as $row ) {
			$check = maybe_unserialize( $row->meta_value );
			if ( is_array( $check ) && isset( $check['score'] ) ) {
				$list[ (int) $row->post_id ] = array(
					'score' => (int) $check['score'],
					'weak'  => count( $check['weak_passages'] ) - count( preg_grep( '/^w/', $check['done'] ) ),
					'new'   => count( $check['new_passages'] ) - count( preg_grep( '/^n/', $check['done'] ) ),
					'gaps'  => count( $check['gaps'] ),
				);
			}
		}
		$average = $list ? (int) round( array_sum( wp_list_pluck( $list, 'score' ) ) / count( $list ) ) : 0;
		uasort(
			$list,
			static function ( $a, $b ) {
				return $a['score'] - $b['score'];
			}
		);
		return array(
			'checked' => count( $list ),
			'average' => $average,
			'weakest' => array_slice( $list, 0, $limit, true ),
		);
	}
}
