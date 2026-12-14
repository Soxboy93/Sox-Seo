<?php
/**
 * Batch mode: send a whole bulk job to Anthropic's Message Batches API in
 * one go, at half the normal price, and save the results in the background
 * when they are ready (usually within the hour, at most a day).
 *
 * The requests are built by the same code as one-at-a-time runs, and the
 * replies go back through it to be checked and saved, so a batch writes
 * exactly what a normal run would.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Batch {

	const ENDPOINT  = 'https://api.anthropic.com/v1/messages/batches';
	const OPTION    = 'sox_seo_batches';
	const POLL_HOOK = 'sox_seo_batch_poll';
	const LOCK      = 'sox_seo_batch_lock';

	/**
	 * Most items per batch, per task. Photos are sent as images, so their
	 * batches are kept smaller.
	 *
	 * @var array<string,int>
	 */
	private static $max = array(
		'alt'     => 150,
		'default' => 500,
	);

	public static function init() {
		add_action( self::POLL_HOOK, array( __CLASS__, 'poll' ) );
	}

	/**
	 * @return array[] Batch jobs, newest first.
	 */
	public static function jobs() {
		$jobs = get_option( self::OPTION, array() );
		return is_array( $jobs ) ? $jobs : array();
	}

	/**
	 * @param array[] $jobs Jobs.
	 */
	private static function save( array $jobs ) {
		update_option( self::OPTION, array_slice( $jobs, 0, 20 ), false );
	}

	/**
	 * The running batch for a task, if any.
	 *
	 * @param string $task Task.
	 * @param string $lang Language, for lang_meta.
	 * @return array|null
	 */
	public static function active( $task, $lang = '' ) {
		foreach ( self::jobs() as $job ) {
			if ( $job['task'] === $task && (string) $job['args']['lang'] === (string) $lang && 'running' === $job['status'] ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Build and send a batch for everything a task still has to do.
	 *
	 * @param string $task Task.
	 * @param array  $args post_type, lang.
	 * @return array|WP_Error The new job.
	 */
	public static function start( $task, array $args = array() ) {
		if ( ! in_array( $task, Sox_SEO_Tasks::names(), true ) ) {
			return new WP_Error( 'sox_seo_batch', __( 'Unknown task.', 'sox-seo' ) );
		}
		$args = array(
			'post_type' => isset( $args['post_type'] ) ? sanitize_key( (string) $args['post_type'] ) : '',
			'lang'      => isset( $args['lang'] ) ? sanitize_key( (string) $args['lang'] ) : '',
		);
		if ( self::active( $task, $args['lang'] ) ) {
			return new WP_Error( 'sox_seo_batch', __( 'A batch for this task is already running. Its results will be saved when it finishes.', 'sox-seo' ) );
		}
		$key = Sox_SEO_Options::api_key();
		if ( '' === $key ) {
			return new WP_Error( 'sox_seo_no_key', __( 'No Anthropic API key is set. Add one under Sox SEO → Settings.', 'sox-seo' ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$limit    = isset( self::$max[ $task ] ) ? self::$max[ $task ] : self::$max['default'];
		$ids      = Sox_SEO_Tasks::next_ids( $task, $limit, array(), $args );
		$requests = array();
		foreach ( $ids as $id ) {
			Sox_SEO_Anthropic::capture_start();
			Sox_SEO_Tasks::run( $task, $id, $args );
			$bodies = Sox_SEO_Anthropic::capture_end();
			if ( $bodies ) {
				$requests[] = array(
					'custom_id' => self::custom_id( $task, (int) $id ),
					'params'    => $bodies[0],
				);
			}
		}
		if ( ! $requests ) {
			return new WP_Error( 'sox_seo_batch', __( 'There is nothing left for this task to do.', 'sox-seo' ) );
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 120,
				'headers' => self::headers( $key ),
				'body'    => wp_json_encode( array( 'requests' => $requests ) ),
			)
		);
		$data = self::decode( $response );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$job = array(
			'id'      => (string) $data['id'],
			'task'    => $task,
			'args'    => $args,
			'count'   => count( $requests ),
			'created' => time(),
			'status'  => 'running',
			'saved'   => 0,
			'failed'  => 0,
			'note'    => '',
		);
		$jobs = self::jobs();
		array_unshift( $jobs, $job );
		self::save( $jobs );
		if ( ! wp_next_scheduled( self::POLL_HOOK ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::POLL_HOOK );
		}
		return $job;
	}

	/**
	 * Request IDs may hold letters, digits, - and _ only.
	 *
	 * @param string $task Task.
	 * @param int    $id   Item ID.
	 * @return string
	 */
	private static function custom_id( $task, $id ) {
		return str_replace( '_', '-', $task ) . '_' . $id;
	}

	/**
	 * @param string $key API key.
	 * @return array
	 */
	private static function headers( $key ) {
		return array(
			'content-type'      => 'application/json',
			'x-api-key'         => $key,
			'anthropic-version' => Sox_SEO_Anthropic::API_VERSION,
		);
	}

	/**
	 * @param array|WP_Error $response HTTP response.
	 * @return array|WP_Error
	 */
	private static function decode( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'sox_seo_http', $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $data ) ) {
			$detail = isset( $data['error']['message'] ) ? $data['error']['message'] : __( 'Unexpected response.', 'sox-seo' );
			/* translators: 1: HTTP status code, 2: error detail */
			return new WP_Error( 'sox_seo_api_' . $code, sprintf( __( 'Anthropic API error %1$d: %2$s', 'sox-seo' ), $code, $detail ) );
		}
		return $data;
	}

	/**
	 * Check running batches and save the results of finished ones.
	 */
	public static function poll() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$key     = Sox_SEO_Options::api_key();
		$jobs    = self::jobs();
		$waiting = false;
		foreach ( $jobs as $i => $job ) {
			if ( 'running' !== $job['status'] ) {
				continue;
			}
			if ( '' === $key ) {
				$waiting = true;
				continue;
			}
			$data = self::decode(
				wp_remote_get(
					self::ENDPOINT . '/' . rawurlencode( $job['id'] ),
					array(
						'timeout' => 30,
						'headers' => self::headers( $key ),
					)
				)
			);
			if ( is_wp_error( $data ) ) {
				$waiting = true;
				continue;
			}
			if ( 'ended' !== $data['processing_status'] || empty( $data['results_url'] ) ) {
				$waiting = true;
				continue;
			}
			$jobs[ $i ] = self::apply( $job, $data['results_url'], $key );
			if ( 'running' === $jobs[ $i ]['status'] ) {
				$waiting = true;
			}
			// Save after each batch, so a time-out cannot apply one twice.
			self::save( $jobs );
		}
		self::save( $jobs );
		delete_transient( self::LOCK );

		if ( $waiting && ! wp_next_scheduled( self::POLL_HOOK ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::POLL_HOOK );
		}
	}

	/**
	 * Download a finished batch's results and save each one.
	 *
	 * @param array  $job         Job.
	 * @param string $results_url Results file.
	 * @param string $key         API key.
	 * @return array Updated job.
	 */
	private static function apply( array $job, $results_url, $key ) {
		$response = wp_remote_get(
			$results_url,
			array(
				'timeout' => 120,
				'headers' => self::headers( $key ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $job; // Try again on the next check.
		}

		$prefix = str_replace( '_', '-', $job['task'] ) . '_';
		foreach ( preg_split( '/\r\n|\n/', (string) wp_remote_retrieve_body( $response ) ) as $line ) {
			$entry = json_decode( $line, true );
			if ( ! is_array( $entry ) || empty( $entry['custom_id'] ) || 0 !== strpos( $entry['custom_id'], $prefix ) ) {
				continue;
			}
			$id = (int) substr( $entry['custom_id'], strlen( $prefix ) );
			if ( isset( $entry['result']['type'] ) && 'succeeded' === $entry['result']['type'] && ! empty( $entry['result']['message'] ) ) {
				$message = $entry['result']['message'];
				Sox_SEO_Anthropic::record_usage( $message, true );
				Sox_SEO_Anthropic::inject( $message );
				$result = Sox_SEO_Tasks::run( $job['task'], $id, $job['args'] );
				Sox_SEO_Anthropic::inject( null );
				if ( $result['error'] ) {
					$job['failed']++;
				} else {
					$job['saved']++;
				}
			} else {
				$job['failed']++;
			}
		}
		$job['status']   = 'done';
		$job['finished'] = time();
		return $job;
	}
}
