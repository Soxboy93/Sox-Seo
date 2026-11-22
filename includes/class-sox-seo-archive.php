<?php
/**
 * Category and tag pages: a heading of their own and a text below the list.
 *
 * A category is named for menus ("Pools"), which is rarely what its page
 * should say at the top ("Intex Above Ground Pools in Jordan"). And the
 * buying advice that helps a category page rank belongs under the products,
 * where it does not push them down the screen.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Archive {

	/**
	 * @var bool Whether the text below the list has been printed.
	 */
	private static $printed = false;

	public static function init() {
		add_filter( 'single_term_title', array( __CLASS__, 'heading' ) );
		add_filter( 'woocommerce_page_title', array( __CLASS__, 'heading' ) );
		// After WooCommerce's product list and its page numbers.
		add_action( 'woocommerce_after_shop_loop', array( __CLASS__, 'bottom' ), 50 );
		// Themes and page builders that skip that hook, and post categories.
		add_action( 'get_footer', array( __CLASS__, 'bottom' ), 1 );
	}

	/**
	 * @return WP_Term|null The category, tag or term whose page is shown.
	 */
	private static function term() {
		if ( is_admin() || ! ( is_category() || is_tag() || is_tax() ) ) {
			return null;
		}
		$term = get_queried_object();
		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * @param string $title Term name.
	 * @return string
	 */
	public static function heading( $title ) {
		$term = self::term();
		if ( ! $term ) {
			return $title;
		}
		$heading = Sox_SEO_Meta::get_term( $term->term_id, 'heading' );
		return '' !== $heading ? esc_html( $heading ) : $title;
	}

	/**
	 * Print the text below the list, on the first page only.
	 */
	public static function bottom() {
		if ( self::$printed || is_paged() ) {
			return;
		}
		$term = self::term();
		if ( ! $term ) {
			return;
		}
		$html = Sox_SEO_Meta::get_term( $term->term_id, 'bottom' );
		if ( '' === $html ) {
			return;
		}
		self::$printed = true;
		// Cleaned when it was saved, like the category description.
		echo '<div class="sox-seo-archive-text">' . do_shortcode( $html ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
