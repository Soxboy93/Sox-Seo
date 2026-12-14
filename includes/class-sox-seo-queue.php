<?php
/**
 * Queue for AI work triggered by site activity: a page or product being
 * published, an image being uploaded.
 *
 * Each of those used to schedule its own Claude call. An import of a few
 * hundred products with their photos would then fire over a thousand paid
 * calls back to back, outside the daily limit. Now they wait in one list
 * that a single background job works through, a few at a time, inside the
 * same daily limit as autopilot.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Queue {

	const OPTION   = 'sox_seo_queue';
	const HOOK     = 'sox_seo_queue_run';
	const LOCK     = 'sox_seo_queue_lock';
	const PER_RUN  = 5;
	const MAX_SIZE = 5000;

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		// Jobs scheduled by earlier versions join the queue instead of
		// running unchecked.
		add_action( 'sox_seo_generate_meta', array( __CLASS__, 'add_meta' ) );
		add_action( 'sox_seo_generate_alt', array( __CLASS__, 'add_alt' ) );
	}

	/**
	 * @param int $post_id Post ID.
	 */
	public static function add_meta( $post_id ) {
		self::add( 'meta', (int) $post_id );
	}

	/**
	 * @param int $attachment_id Attachment ID.
	 */
	public static function add_alt( $attachment_id ) {
		self::add( 'alt', (int) $attachment_id );
	}

	/**
	 * @return array<int,array{0:string,1:int}>
	 */
	public static function items() {
		$items = get_option( self::OPTION, array() );
		return is_array( $items ) ? array_values( $items ) : array();
	}

	/**
	 * @param string $task meta|alt.
	 * @param int    $id   Post or attachment ID.
	 */
	public static function add( $task, $id ) {
		if ( $id <= 0 || ! in_array( $task, array( 'meta', 'alt' ), true ) ) {
			return;
		}
		$items = self::items();
		foreach ( $items as $item ) {
			if ( $item[0] === $task && (int) $item[1] === $id ) {
				return;
			}
		}
		if ( count( $items ) >= self::MAX_SIZE ) {
			return; // The bulk screen and autopilot pick up anything left out.
		}
		$items[] = array( $task, $id );
		update_option( self::OPTION, $items, false );
		self::schedule( 60 );
	}

	/**
	 * @param int $delay Seconds from now.
	 */
	private static function schedule( $delay ) {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
	}

	/**
	 * Work through a few queued items, within the daily limit.
	 */
	public static function run() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );

		$items = self::items();
		$done  = 0;
		while ( $items && $done < self::PER_RUN ) {
			if ( '' === Sox_SEO_Options::api_key() ) {
				break;
			}
			if ( ! Sox_SEO_Automation::take_budget() ) {
				// Daily limit reached: carry on tomorrow.
				delete_transient( self::LOCK );
				update_option( self::OPTION, $items, false );
				wp_clear_scheduled_hook( self::HOOK );
				wp_schedule_single_event( strtotime( 'tomorrow 01:00 UTC' ), self::HOOK );
				return;
			}
			list( $task, $id ) = array_shift( $items );
			// Save progress first, so a fatal error cannot repeat a paid call.
			update_option( self::OPTION, $items, false );
			Sox_SEO_Tasks::run( 'alt' === $task ? 'alt' : 'meta', (int) $id );
			$done++;
		}

		delete_transient( self::LOCK );
		if ( $items ) {
			self::schedule( 5 * MINUTE_IN_SECONDS );
		}
	}
}
