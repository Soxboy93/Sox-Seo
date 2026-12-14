<?php
/**
 * Site knowledge sent with every AI request: the shop's own facts (delivery,
 * payment, warranty, exchanges) and its list of categories.
 *
 * With these, Claude states the same terms on every page and can point to
 * the right category, instead of leaving facts out or guessing them. The
 * block is identical on every request, so it is cached by the API and read
 * back at a fraction of the normal price.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Knowledge {

	const CACHE = 'sox_seo_knowledge';

	public static function init() {
		foreach ( array( 'created_term', 'edited_term', 'delete_term', 'update_option_sox_seo_options' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush' ) );
		}
	}

	public static function flush() {
		delete_transient( self::CACHE );
	}

	/**
	 * @return string The block, or '' when there is nothing to say.
	 */
	public static function block() {
		$cached = get_transient( self::CACHE );
		if ( is_string( $cached ) ) {
			return $cached;
		}
		$block = self::build();
		set_transient( self::CACHE, $block, DAY_IN_SECONDS );
		return $block;
	}

	/**
	 * @return string
	 */
	private static function build() {
		$parts = array();

		$facts = self::facts();
		if ( $facts ) {
			$parts[] = "<shop_facts note=\"Terms set by the site owner. They apply to every page; state them only when relevant and never contradict them.\">\n" . implode( "\n", $facts ) . "\n</shop_facts>";
		}

		$categories = self::categories();
		if ( $categories ) {
			$parts[] = "<site_categories note=\"The site's own categories, for naming and linking to the right section.\">\n" . implode( "\n", $categories ) . "\n</site_categories>";
		}

		return implode( "\n\n", $parts );
	}

	/**
	 * @return string[]
	 */
	private static function facts() {
		$o     = Sox_SEO_Options::all();
		$lines = array();

		$brand = trim( (string) $o['default_brand'] );
		if ( '' !== $brand ) {
			$lines[] = 'Brand sold: ' . $brand;
		}

		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
		if ( ! empty( $o['shipping_enabled'] ) && '' !== (string) $o['shipping_rate'] ) {
			$line = 'Delivery: ' . (int) $o['shipping_days_min'] . ' to ' . (int) $o['shipping_days_max'] . ' days, ' . ( (float) $o['shipping_rate'] > 0 ? $o['shipping_rate'] . ' ' . $currency : 'free' );
			if ( '' !== (string) $o['shipping_free_over'] ) {
				$line .= ', free on orders above ' . $o['shipping_free_over'] . ' ' . $currency;
			}
			$lines[] = $line . '.';
		}
		if ( ! empty( $o['returns_enabled'] ) ) {
			if ( (int) $o['return_days'] > 0 ) {
				$kind    = 'exchange' === $o['return_refund'] ? 'exchanged (no refunds)' : 'returned';
				$lines[] = 'Returns: products can be ' . $kind . ' within ' . (int) $o['return_days'] . ' days.';
			} else {
				$lines[] = 'Returns: not accepted.';
			}
		}

		$own = trim( (string) $o['site_facts'] );
		if ( '' !== $own ) {
			foreach ( preg_split( '/\r\n|\r|\n/', $own ) as $line ) {
				$line = trim( wp_strip_all_tags( $line ) );
				if ( '' !== $line ) {
					$lines[] = $line;
				}
			}
		}
		return $lines;
	}

	/**
	 * @return string[] "Name: URL" lines, sorted, children under parents. No
	 * counts: they change with every sale and would break the cache.
	 */
	private static function categories() {
		if ( ! taxonomy_exists( 'product_cat' ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) || ! $terms ) {
			return array();
		}
		$by_parent = array();
		foreach ( $terms as $term ) {
			if ( 'uncategorized' === $term->slug ) {
				continue;
			}
			$by_parent[ (int) $term->parent ][] = $term;
		}
		$lines = array();
		$walk  = static function ( $parent, $depth ) use ( &$walk, &$lines, $by_parent ) {
			if ( empty( $by_parent[ $parent ] ) || $depth > 3 || count( $lines ) >= 80 ) {
				return;
			}
			foreach ( $by_parent[ $parent ] as $term ) {
				$link = get_term_link( $term );
				if ( is_wp_error( $link ) ) {
					continue;
				}
				$lines[] = str_repeat( '  ', $depth ) . '- ' . html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) . ': ' . $link;
				$walk( (int) $term->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		return $lines;
	}
}
