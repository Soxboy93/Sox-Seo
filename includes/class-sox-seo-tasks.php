<?php
/**
 * The AI jobs the plugin runs over many items, in one place: which items
 * still need each job, how many are left, and how to do one.
 *
 * The bulk screen, the background queue, autopilot and batch mode all go
 * through here, so a job behaves the same whichever way it is started.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Tasks {

	/**
	 * @return string[] Task names.
	 */
	public static function names() {
		return array( 'meta', 'alt', 'product_copy', 'refine', 'lang_meta', 'term_copy', 'category_page', 'semantic', 'cluster_links' );
	}

	/**
	 * Whether a task works on categories rather than posts.
	 *
	 * @param string $task Task.
	 * @return bool
	 */
	public static function is_term_task( $task ) {
		return in_array( $task, array( 'term_copy', 'category_page' ), true );
	}

	/**
	 * Items that still need a task.
	 *
	 * @param string $task    Task.
	 * @param int    $limit   Max IDs.
	 * @param int[]  $exclude IDs to skip.
	 * @param array  $args    post_type, lang.
	 * @return int[]
	 */
	public static function next_ids( $task, $limit, array $exclude = array(), array $args = array() ) {
		$types = self::types( $args );
		switch ( $task ) {
			case 'alt':
				return Sox_SEO_Images::missing_alt( $limit, $exclude );
			case 'product_copy':
				return Sox_SEO_Automation::products_without_copy( $limit, $exclude );
			case 'refine':
				return array_map( 'intval', Sox_SEO_Automation::unrefined_query( $limit, $exclude, $types )->posts );
			case 'lang_meta':
				return array_map( 'intval', Sox_SEO_Lang::missing_query( isset( $args['lang'] ) ? $args['lang'] : '', $limit, $exclude )->posts );
			case 'term_copy':
				return Sox_SEO_Automation::terms_without_copy( $limit, $exclude );
			case 'category_page':
				return Sox_SEO_Automation::terms_without_page_text( $limit, $exclude );
			case 'semantic':
				return array_map( 'intval', Sox_SEO_Semantic::unchecked_query( $limit, $exclude, $types )->posts );
			case 'cluster_links':
				return Sox_SEO_Network::needing_links( $limit, $exclude );
			default:
				return Sox_SEO_Automation::missing_meta( $limit, $exclude, $types );
		}
	}

	/**
	 * @param string $task Task.
	 * @param array  $args post_type, lang.
	 * @return int
	 */
	public static function remaining( $task, array $args = array() ) {
		switch ( $task ) {
			case 'refine':
				return (int) Sox_SEO_Automation::unrefined_query( 1, array(), self::types( $args ) )->found_posts;
			case 'lang_meta':
				return (int) Sox_SEO_Lang::missing_query( isset( $args['lang'] ) ? $args['lang'] : '', 1 )->found_posts;
			case 'term_copy':
				return count( Sox_SEO_Automation::terms_without_copy( 1000 ) );
			case 'category_page':
				return count( Sox_SEO_Automation::terms_without_page_text( 1000 ) );
			case 'semantic':
				return (int) Sox_SEO_Semantic::unchecked_query( 1, array(), self::types( $args ) )->found_posts;
			case 'cluster_links':
				return count( Sox_SEO_Network::needing_links( 1000 ) );
			default:
				return Sox_SEO_Automation::remaining( $task, isset( $args['post_type'] ) ? $args['post_type'] : '' );
		}
	}

	/**
	 * @param array $args post_type.
	 * @return string[]
	 */
	private static function types( array $args ) {
		$type = isset( $args['post_type'] ) ? sanitize_key( (string) $args['post_type'] ) : '';
		return ( $type && in_array( $type, Sox_SEO_Meta::post_types(), true ) ) ? array( $type ) : array();
	}

	/**
	 * Do one item and save the result.
	 *
	 * @param string $task Task.
	 * @param int    $id   Post, attachment or term ID.
	 * @param array  $args lang.
	 * @return array{output:string,error:WP_Error|null}
	 */
	public static function run( $task, $id, array $args = array() ) {
		$id     = (int) $id;
		$output = '';
		switch ( $task ) {
			case 'alt':
				$result = Sox_SEO_Images::generate( $id );
				$output = is_string( $result ) ? $result : '';
				break;

			case 'product_copy':
				$result = Sox_SEO_Automation::generate_product_copy( $id );
				$output = is_string( $result ) ? $result : '';
				break;

			case 'refine':
				$result = Sox_SEO_Automation::refine( $id );
				$output = is_array( $result ) ? '[' . $result['focus_keyword'] . '] ' . $result['title'] : '';
				break;

			case 'lang_meta':
				$lang   = isset( $args['lang'] ) ? sanitize_key( (string) $args['lang'] ) : '';
				$result = Sox_SEO_AI::lang_meta( 'post', $id, $lang );
				if ( ! is_wp_error( $result ) ) {
					if ( '' === $result['description'] || '' === $result['title'] ) {
						$result = new WP_Error( 'sox_seo_empty', __( 'Claude returned no title or description.', 'sox-seo' ) );
					} else {
						Sox_SEO_Lang::set( 'post', $id, 'title', $lang, $result['title'] );
						Sox_SEO_Lang::set( 'post', $id, 'description', $lang, $result['description'] );
						$output = $result['title'] . ' — ' . $result['description'];
					}
				}
				break;

			case 'term_copy':
				$result = Sox_SEO_AI::term_copy( $id );
				if ( ! is_wp_error( $result ) ) {
					$saved  = Sox_SEO_AI::apply_term_copy( $id, $result );
					$output = is_wp_error( $saved ) ? '' : wp_trim_words( wp_strip_all_tags( $result ), 30 );
					$result = is_wp_error( $saved ) ? $saved : $result;
				}
				break;

			case 'category_page':
				$result = Sox_SEO_AI::category_page( $id );
				if ( ! is_wp_error( $result ) ) {
					Sox_SEO_AI::apply_category_page( $id, $result );
					$output = $result['heading'];
				}
				break;

			case 'semantic':
				$result = Sox_SEO_Semantic::audit( $id );
				$output = is_array( $result ) ? sprintf( /* translators: %d: percent */ __( 'Answers %d%% of shopper questions', 'sox-seo' ), $result['score'] ) : '';
				break;

			case 'cluster_links':
				$result = Sox_SEO_Network::link_page( $id );
				$output = is_int( $result ) ? sprintf( /* translators: %d: number of links */ _n( '%d link added', '%d links added', $result, 'sox-seo' ), $result ) : '';
				break;

			default:
				$result = Sox_SEO_Automation::generate_meta( $id );
				$output = is_array( $result ) ? $result['title'] . ' — ' . $result['description'] : '';
				break;
		}

		$error = is_wp_error( $result ) ? $result : null;
		if ( ! $error && '' === trim( $output, " \u{2014}" ) && null !== $result ) {
			// Count it as a failure, or bulk runs would pick it, and pay for
			// it, again and again.
			$error = new WP_Error( 'sox_seo_empty', __( 'Claude returned nothing usable for this item.', 'sox-seo' ) );
		}
		return array(
			'output' => $output,
			'error'  => $error,
		);
	}

	/**
	 * Name and edit link of an item, for progress lists.
	 *
	 * @param string $task Task.
	 * @param int    $id   ID.
	 * @return array{title:string,edit_link:string}
	 */
	public static function label( $task, $id ) {
		if ( self::is_term_task( $task ) ) {
			$term = get_term( (int) $id );
			return array(
				'title'     => $term && ! is_wp_error( $term ) ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : '#' . $id,
				'edit_link' => $term && ! is_wp_error( $term ) ? (string) get_edit_term_link( $term ) : '',
			);
		}
		return array(
			'title'     => wp_strip_all_tags( get_the_title( (int) $id ) ),
			'edit_link' => (string) get_edit_post_link( (int) $id, 'raw' ),
		);
	}

	/**
	 * Errors that will fail for every item, so a run should stop.
	 *
	 * @param WP_Error|null $error Error.
	 * @return bool
	 */
	public static function is_fatal( $error ) {
		return $error instanceof WP_Error && in_array( $error->get_error_code(), array( 'sox_seo_no_key', 'sox_seo_api_401', 'sox_seo_api_403', 'sox_seo_lang', 'sox_seo_unsupported' ), true );
	}
}
