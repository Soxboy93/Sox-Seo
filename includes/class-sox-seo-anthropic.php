<?php
/**
 * Anthropic Messages API client.
 *
 * Uses the WordPress HTTP API (wp_remote_post) rather than the Anthropic PHP
 * SDK so the plugin installs as a plain zip with no Composer step and honours
 * the site's proxy / SSL configuration.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Anthropic {

	const ENDPOINT      = 'https://api.anthropic.com/v1/messages';
	const API_VERSION   = '2026-10-21';
	const FALLBACK_BETA = 'server-side-fallback-2026-07-01';
	const USAGE_OPTION  = 'sox_seo_usage';

	/**
	 * Models that accept the server-side `fallbacks` parameter. If a safety
	 * classifier declines a request, the API re-runs it on a fallback model
	 * inside the same call instead of returning nothing.
	 *
	 * @var string[]
	 */
	private static $fallback_models = array( 'claude-opus-5-5', 'claude-sonnet-5-5', 'claude-fable-5-2' );

	/**
	 * Standard prices in US dollars per million tokens: input, output,
	 * cache read. Used only to show an estimate of what the plugin spends.
	 *
	 * @var array<string,float[]>
	 */
	private static $prices = array(
		'claude-fable-5-2'  => array( 8.0, 40.0, 0.20 ),
		'claude-opus-5-5'   => array( 4.0, 20.0, 0.20 ),
		'claude-sonnet-5-5' => array( 2.0, 10.0, 0.10 ),
		'claude-haiku-5-5'  => array( 0.10, 0.50, 0.01 ),
	);

	/**
	 * When an array, requests are collected here instead of being sent.
	 * Batch mode uses this to build its list of requests with exactly the
	 * code that would otherwise send them one by one.
	 *
	 * @var array|null
	 */
	private static $capture = null;

	/**
	 * A reply that arrived through a batch, used by the next request in
	 * place of calling the API.
	 *
	 * @var array|null
	 */
	private static $inject = null;

	/**
	 * Start collecting request bodies instead of sending them.
	 */
	public static function capture_start() {
		self::$capture = array();
	}

	/**
	 * @return array[] Request bodies collected since capture_start().
	 */
	public static function capture_end() {
		$bodies        = (array) self::$capture;
		self::$capture = null;
		return $bodies;
	}

	/**
	 * Use this reply for the next request instead of calling the API.
	 *
	 * @param array|null $message Message from a batch result.
	 */
	public static function inject( $message ) {
		self::$inject = is_array( $message ) ? $message : null;
	}

	/**
	 * Ask Claude for a JSON object matching a schema (structured outputs).
	 *
	 * @param string       $system     System prompt.
	 * @param string|array $content    User content: a string, or an array of content blocks.
	 * @param array        $schema     JSON schema for the reply.
	 * @param int          $max_tokens Output cap.
	 * @param array        $options    Optional model and effort for this request.
	 * @return array|WP_Error Decoded JSON object.
	 */
	public static function json( $system, $content, array $schema, $max_tokens = 16000, array $options = array() ) {
		$model  = ! empty( $options['model'] ) ? $options['model'] : Sox_SEO_Options::get( 'model' );
		$effort = ! empty( $options['effort'] ) ? $options['effort'] : Sox_SEO_Options::get( 'effort' );
		$body   = array(
			'model'         => $model,
			'max_tokens'    => $max_tokens,
			// The instructions and site facts are the same on every request,
			// so they are cached: repeat requests read them at a fraction of
			// the normal input price.
			'system'        => array(
				array(
					'type'          => 'text',
					'text'          => $system,
					'cache_control' => array( 'type' => 'ephemeral' ),
				),
			),
			'messages'      => array(
				array(
					'role'    => 'user',
					'content' => $content,
				),
			),
			'output_config' => array(
				'effort' => $effort,
				'format' => array(
					'type'   => 'json_schema',
					'schema' => $schema,
				),
			),
		);

		if ( is_array( self::$capture ) ) {
			self::$capture[] = $body;
			return new WP_Error( 'sox_seo_captured', 'Request collected for a batch.' );
		}

		if ( is_array( self::$inject ) ) {
			$message      = self::check( self::$inject );
			self::$inject = null;
		} else {
			$message = self::send( $body );
		}
		if ( is_wp_error( $message ) ) {
			return $message;
		}

		$text = '';
		foreach ( $message['content'] as $block ) {
			if ( isset( $block['type'] ) && 'text' === $block['type'] ) {
				$text = $block['text'];
				break;
			}
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'sox_seo_bad_json', __( 'Claude returned a reply that could not be read as JSON.', 'sox-seo' ) );
		}
		return $data;
	}

	/**
	 * Send a Messages API request.
	 *
	 * @param array $body Request body.
	 * @return array|WP_Error Decoded message.
	 */
	public static function send( array $body ) {
		$key = Sox_SEO_Options::api_key();
		if ( '' === $key ) {
			return new WP_Error( 'sox_seo_no_key', __( 'No Anthropic API key is set. Add one under Sox SEO → Settings.', 'sox-seo' ) );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$use_fallbacks = in_array( $body['model'], self::$fallback_models, true );
		$result        = self::post( $key, $body, $use_fallbacks );

		// The fallback parameter is a beta. If the API rejects it for this
		// account or model, the request itself is still fine: send it plain.
		if ( $use_fallbacks && is_wp_error( $result ) && 'sox_seo_api_400' === $result->get_error_code()
			&& false !== stripos( $result->get_error_message(), 'fallback' ) ) {
			$result = self::post( $key, $body, false );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::record_usage( $result );
		return self::check( $result );
	}

	/**
	 * Turn a reply that cannot be used into an error.
	 *
	 * @param array $result Message.
	 * @return array|WP_Error
	 */
	private static function check( array $result ) {
		$stop = isset( $result['stop_reason'] ) ? $result['stop_reason'] : '';
		if ( 'refusal' === $stop ) {
			return new WP_Error( 'sox_seo_refusal', __( 'Claude declined this request. Try a different model or review the content.', 'sox-seo' ) );
		}
		if ( 'max_tokens' === $stop ) {
			return new WP_Error( 'sox_seo_truncated', __( 'Claude ran out of output tokens before finishing. Try again.', 'sox-seo' ) );
		}
		if ( empty( $result['content'] ) || ! is_array( $result['content'] ) ) {
			return new WP_Error( 'sox_seo_empty', __( 'Claude returned an empty reply.', 'sox-seo' ) );
		}
		return $result;
	}

	/**
	 * One HTTP round trip, with a single retry on rate limits and overloads.
	 *
	 * @param string $key           API key.
	 * @param array  $body          Request body.
	 * @param bool   $use_fallbacks Whether to opt into server-side fallbacks.
	 * @return array|WP_Error
	 */
	private static function post( $key, array $body, $use_fallbacks ) {
		$headers = array(
			'content-type'      => 'application/json',
			'x-api-key'         => $key,
			'anthropic-version' => self::API_VERSION,
		);
		if ( $use_fallbacks ) {
			$headers['anthropic-beta'] = self::FALLBACK_BETA;
			$body['fallbacks']         = 'default';
		}

		$args = array(
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
			'timeout' => 180,
		);

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$response = wp_remote_post( self::ENDPOINT, $args );
			if ( is_wp_error( $response ) ) {
				if ( 0 === $attempt ) {
					continue;
				}
				return new WP_Error( 'sox_seo_http', $response->get_error_message() );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$data = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( 200 === $code && is_array( $data ) ) {
				return $data;
			}

			$retryable = in_array( $code, array( 429, 500, 502, 503, 529 ), true );
			if ( $retryable && 0 === $attempt ) {
				$wait = (int) wp_remote_retrieve_header( $response, 'retry-after' );
				sleep( max( 1, min( 10, $wait ? $wait : 2 ) ) );
				continue;
			}

			$detail = isset( $data['error']['message'] ) ? $data['error']['message'] : __( 'Unexpected response.', 'sox-seo' );
			if ( 401 === $code ) {
				$detail = __( 'The Anthropic API key was rejected. Check it under Sox SEO → Settings.', 'sox-seo' );
			}
			/* translators: 1: HTTP status code, 2: error detail */
			return new WP_Error( 'sox_seo_api_' . $code, sprintf( __( 'Anthropic API error %1$d: %2$s', 'sox-seo' ), $code, $detail ) );
		}

		return new WP_Error( 'sox_seo_http', __( 'The Anthropic API could not be reached.', 'sox-seo' ) );
	}

	/**
	 * Keep a per-month token tally so the settings page can show spend drivers.
	 *
	 * @param array $message API response.
	 */
	public static function record_usage( array $message, $batch = false ) {
		global $wpdb;
		if ( empty( $message['usage'] ) ) {
			return;
		}
		$usage = $message['usage'];
		$in    = isset( $usage['input_tokens'] ) ? (int) $usage['input_tokens'] : 0;
		$out   = isset( $usage['output_tokens'] ) ? (int) $usage['output_tokens'] : 0;
		$read  = isset( $usage['cache_read_input_tokens'] ) ? (int) $usage['cache_read_input_tokens'] : 0;
		$write = isset( $usage['cache_creation_input_tokens'] ) ? (int) $usage['cache_creation_input_tokens'] : 0;
		$model = isset( $message['model'] ) ? (string) $message['model'] : (string) Sox_SEO_Options::get( 'model' );

		// Estimated cost in millionths of a dollar. Batch requests are
		// billed at half price.
		$cost = 0;
		foreach ( self::$prices as $id => $price ) {
			if ( 0 === strpos( $model, $id ) ) {
				$dollars = ( $in * $price[0] + $write * $price[0] * 1.25 + $read * $price[2] + $out * $price[1] ) / 1000000;
				$cost    = (int) round( $dollars * ( $batch ? 0.5 : 1 ) * 1000000 );
				break;
			}
		}
		// Web searches are billed at $10 per 1,000 on top of tokens.
		$searches = isset( $usage['server_tool_use']['web_search_requests'] ) ? (int) $usage['server_tool_use']['web_search_requests'] : 0;
		$cost    += $searches * 10000;

		// One counter per row, added to in a single statement: several
		// bulk workers can finish at the same moment without losing counts.
		$add = array(
			'r' => 1,
			'i' => $in + $read + $write,
			'o' => $out,
			'k' => $read,
			'c' => $cost,
			'b' => $batch ? 1 : 0,
			's' => $searches,
		);
		foreach ( $add as $suffix => $amount ) {
			if ( ! $amount && 'r' !== $suffix ) {
				continue;
			}
			$name = 'sox_seo_u_' . gmdate( 'Ym' ) . '_' . $suffix;
			$wpdb->query( // phpcs:ignore WordPress.DB
				$wpdb->prepare(
					"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no') ON DUPLICATE KEY UPDATE option_value = option_value + %d", // phpcs:ignore WordPress.DB
					$name,
					$amount,
					$amount
				)
			);
			wp_cache_delete( $name, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	/**
	 * Requests and tokens used per month, newest first.
	 *
	 * @return array<string,array{requests:int,input:int,output:int,cached:int,cost:float,batched:int}> Keyed by YYYY-MM.
	 */
	public static function usage() {
		$out = array();
		// Counts recorded before the per-row counters existed.
		$legacy = get_option( self::USAGE_OPTION, array() );
		foreach ( is_array( $legacy ) ? $legacy : array() as $month => $row ) {
			$out[ $month ] = array(
				'requests' => (int) $row['requests'],
				'input'    => (int) $row['input'],
				'output'   => (int) $row['output'],
				'cached'   => 0,
				'cost'     => 0.0,
				'batched'  => 0,
			);
		}
		for ( $back = 0; $back < 6; $back++ ) {
			$time  = strtotime( gmdate( 'Y-m-01' ) . " -{$back} months" );
			$month = gmdate( 'Y-m', $time );
			$r     = (int) get_option( 'sox_seo_u_' . gmdate( 'Ym', $time ) . '_r', 0 );
			if ( ! $r ) {
				continue;
			}
			$prefix        = 'sox_seo_u_' . gmdate( 'Ym', $time ) . '_';
			$base          = isset( $out[ $month ] ) ? $out[ $month ] : array( 'requests' => 0, 'input' => 0, 'output' => 0, 'cached' => 0, 'cost' => 0.0, 'batched' => 0 );
			$out[ $month ] = array(
				'requests' => $base['requests'] + $r,
				'input'    => $base['input'] + (int) get_option( $prefix . 'i', 0 ),
				'output'   => $base['output'] + (int) get_option( $prefix . 'o', 0 ),
				'cached'   => $base['cached'] + (int) get_option( $prefix . 'k', 0 ),
				'cost'     => $base['cost'] + (int) get_option( $prefix . 'c', 0 ) / 1000000,
				'batched'  => $base['batched'] + (int) get_option( $prefix . 'b', 0 ),
				'searches' => (int) get_option( $prefix . 's', 0 ),
			);
		}
		krsort( $out );
		return $out;
	}

	/**
	 * Cheap round trip used by the "Test connection" button.
	 *
	 * @return true|WP_Error
	 */
	public static function test() {
		$result = self::json(
			'You are a connectivity check.',
			'Reply with ok set to true.',
			array(
				'type'                 => 'object',
				'properties'           => array( 'ok' => array( 'type' => 'boolean' ) ),
				'required'             => array( 'ok' ),
				'additionalProperties' => false,
			),
			1024
		);
		return is_wp_error( $result ) ? $result : true;
	}
}
