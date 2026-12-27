<?php
/**
 * Claude with web search, for the AI search tools: what an AI assistant
 * answers to a shopper's question and which sites it cites, roundup pages
 * that list shops, and sources worth linking to.
 *
 * Searches are billed by Anthropic per search (about $0.01 each) on top of
 * tokens, so every call caps how many it may run.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Web {

	const TOOL = 'web_search_20260318';

	/**
	 * Ask a question that Claude answers with web search.
	 *
	 * @param string $system   System prompt.
	 * @param string $question User message.
	 * @param int    $searches Most searches Claude may run.
	 * @return array|WP_Error {text, cited: url => title, results: url => title, searches}
	 */
	public static function ask( $system, $question, $searches = 4 ) {
		$tool = array(
			'type'     => self::TOOL,
			'name'     => 'web_search',
			'max_uses' => max( 1, min( 10, (int) $searches ) ),
		);
		$location = get_option( 'sox_seo_web_noloc' ) ? null : self::location();
		if ( $location ) {
			$tool['user_location'] = $location;
		}
		$body = array(
			// Research, not text published on the site: the mid-priced model
			// reads search results well at half the cost.
			'model'         => self::model(),
			'max_tokens'    => 16000,
			'system'        => $system,
			'tools'         => array( $tool ),
			'messages'      => array(
				array(
					'role'    => 'user',
					'content' => $question,
				),
			),
			'output_config' => array( 'effort' => 'low' ),
		);

		$content = array();
		for ( $round = 0; $round < 4; $round++ ) {
			$message = Sox_SEO_Anthropic::send( $body );
			// Web search does not take every country as a location. The
			// question names the country anyway, so search without it.
			if ( is_wp_error( $message ) && isset( $body['tools'][0]['user_location'] ) && 'sox_seo_api_400' === $message->get_error_code() && preg_match( '/country|location/i', $message->get_error_message() ) ) {
				update_option( 'sox_seo_web_noloc', 1, false );
				unset( $body['tools'][0]['user_location'] );
				$message = Sox_SEO_Anthropic::send( $body );
			}
			if ( is_wp_error( $message ) ) {
				return $message;
			}
			$content = array_merge( $content, (array) $message['content'] );
			// A long search can pause; sending the reply back resumes it.
			if ( 'pause_turn' !== $message['stop_reason'] ) {
				break;
			}
			$body['messages'][] = array(
				'role'    => 'assistant',
				'content' => $message['content'],
			);
		}
		return self::read( $content );
	}

	/**
	 * @return string Model for web research.
	 */
	public static function model() {
		$model = (string) Sox_SEO_Visibility::setting( 'model' );
		return array_key_exists( $model, Sox_SEO_Options::models() ) ? $model : 'claude-sonnet-5-5';
	}

	/**
	 * Pull the answer, its citations and every search result out of a reply.
	 *
	 * @param array $content Content blocks.
	 * @return array
	 */
	private static function read( array $content ) {
		$text     = '';
		$cited    = array();
		$results  = array();
		$searches = 0;
		foreach ( $content as $block ) {
			$type = isset( $block['type'] ) ? $block['type'] : '';
			if ( 'server_tool_use' === $type && isset( $block['name'] ) && 'web_search' === $block['name'] ) {
				$searches++;
			} elseif ( 'web_search_tool_result' === $type && isset( $block['content'] ) && is_array( $block['content'] ) && isset( $block['content'][0] ) ) {
				foreach ( $block['content'] as $result ) {
					if ( ! empty( $result['url'] ) ) {
						$results[ (string) $result['url'] ] = isset( $result['title'] ) ? (string) $result['title'] : '';
					}
				}
			} elseif ( 'text' === $type ) {
				$text .= (string) $block['text'];
				foreach ( isset( $block['citations'] ) ? (array) $block['citations'] : array() as $citation ) {
					if ( ! empty( $citation['url'] ) ) {
						$cited[ (string) $citation['url'] ] = isset( $citation['title'] ) ? (string) $citation['title'] : '';
					}
				}
			}
		}
		return array(
			'text'     => trim( $text ),
			'cited'    => $cited,
			'results'  => $results,
			'searches' => $searches,
		);
	}

	/**
	 * Where searches are made from, so results are local: the shop's
	 * country, and its city when set.
	 *
	 * @return array|null
	 */
	private static function location() {
		$country = (string) Sox_SEO_Options::get( 'local_country' );
		if ( 2 !== strlen( $country ) ) {
			$country = (string) Sox_SEO_Options::get( 'shipping_country' );
		}
		if ( '' === $country && function_exists( 'WC' ) && WC()->countries ) {
			$country = WC()->countries->get_base_country();
		}
		$city = trim( (string) Sox_SEO_Options::get( 'local_city' ) );
		if ( '' === $country && '' === $city ) {
			return null;
		}
		return array_filter(
			array(
				'type'    => 'approximate',
				'country' => strtoupper( substr( $country, 0, 2 ) ),
				'city'    => $city,
			)
		);
	}

	/**
	 * A JSON list Claude was asked to put at the end of its answer.
	 *
	 * @param string $text Answer text.
	 * @return array
	 */
	public static function json_list( $text ) {
		if ( preg_match( '/```(?:json)?\s*(\[.*?\])\s*```/s', $text, $m ) || preg_match( '/(\[\s*\{.*\}\s*\])/s', $text, $m ) ) {
			$data = json_decode( $m[1], true );
			if ( is_array( $data ) ) {
				return $data;
			}
		}
		return array();
	}

	/**
	 * Host of a URL without "www.".
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host( $url ) {
		return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	}

	/**
	 * Fetch another site's page and check whether it names the brand and
	 * links to this site.
	 *
	 * @param string   $url    Page URL.
	 * @param string[] $brands Names to look for.
	 * @return array{ok:bool,named:bool,linked:bool,title:string}
	 */
	public static function check_page( $url, array $brands ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 12,
				'redirection'         => 3,
				'limit_response_size' => 600 * KB_IN_BYTES,
				'user-agent'          => 'Mozilla/5.0 (compatible; Sox SEO; +' . home_url( '/' ) . ')',
			)
		);
		$out = array(
			'ok'     => false,
			'named'  => false,
			'linked' => false,
			'title'  => '',
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $out;
		}
		$html          = (string) wp_remote_retrieve_body( $response );
		$out['ok']     = true;
		$text          = mb_strtolower( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
		$host          = self::host( home_url() );
		$out['linked'] = (bool) preg_match( '#href=["\']https?://(?:www\.)?' . preg_quote( $host, '#' ) . '#i', $html );
		foreach ( $brands as $brand ) {
			if ( '' !== $brand && false !== mb_strpos( $text, mb_strtolower( $brand ) ) ) {
				$out['named'] = true;
				break;
			}
		}
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $html, $m ) ) {
			$out['title'] = trim( html_entity_decode( wp_strip_all_tags( $m[1] ), ENT_QUOTES, 'UTF-8' ) );
		}
		return $out;
	}
}
