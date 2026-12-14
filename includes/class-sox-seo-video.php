<?php
/**
 * Video markup: VideoObject schema for YouTube videos embedded on a page,
 * so the page can appear in Google's video results.
 *
 * Google asks for the video's name, thumbnail and upload date. Those come
 * from YouTube itself, fetched once in the background when a page is saved
 * and kept, so page views never wait on YouTube. Plain links to YouTube are
 * not counted: only players on the page.
 *
 * @package Sox_SEO
 */

defined( 'ABSPATH' ) || exit;

class Sox_SEO_Video {

	const META   = '_sox_seo_videos';
	const CACHE  = 'sox_seo_video_info';
	const FETCH  = 'sox_seo_video_fetch';

	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( self::FETCH, array( __CLASS__, 'fetch_missing' ) );
		if ( Sox_SEO_Meta::is_native() ) {
			add_filter( 'sox_seo_schema_graph', array( __CLASS__, 'schema' ) );
		}
	}

	/**
	 * YouTube video IDs of the players in some HTML.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	public static function find( $html ) {
		$ids = array();
		if ( preg_match_all( '#<iframe\b[^>]*\bsrc=["\']([^"\']+)#i', $html, $frames ) ) {
			foreach ( $frames[1] as $src ) {
				$id = self::id_from_url( html_entity_decode( $src ) );
				if ( $id ) {
					$ids[ $id ] = true;
				}
			}
		}
		// Click-to-play players, which load the video when pressed.
		if ( preg_match_all( '#\bdata-(?:yt|youtube-id|video-id)=["\']([A-Za-z0-9_-]{11})["\']#', $html, $lazy ) ) {
			foreach ( $lazy[1] as $id ) {
				$ids[ $id ] = true;
			}
		}
		return array_slice( array_keys( $ids ), 0, 20 );
	}

	/**
	 * @param string $url YouTube URL.
	 * @return string Video ID, or ''.
	 */
	private static function id_from_url( $url ) {
		if ( preg_match( '#(?:youtube(?:-nocookie)?\.com/(?:embed/|watch\?(?:.*&)?v=|shorts/|v/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $url, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Note a page's videos when it is saved, and fetch their details.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || 'publish' !== $post->post_status || ! in_array( $post->post_type, Sox_SEO_Meta::post_types(), true ) ) {
			return;
		}
		self::refresh( $post );
	}

	/**
	 * @param WP_Post $post Post.
	 * @return string[] Video IDs.
	 */
	public static function refresh( $post ) {
		$ids = self::find( Sox_SEO_AI::source_html( $post ) );
		if ( $ids ) {
			update_post_meta( $post->ID, self::META, $ids );
			$info = self::info();
			foreach ( $ids as $id ) {
				if ( ! isset( $info[ $id ] ) && ! wp_next_scheduled( self::FETCH ) ) {
					wp_schedule_single_event( time() + 30, self::FETCH );
					break;
				}
			}
		} else {
			update_post_meta( $post->ID, self::META, array() );
		}
		return $ids;
	}

	/**
	 * @return array<string,array> Video ID => {name, description, thumbnail, uploaded, duration}.
	 */
	public static function info() {
		$info = get_option( self::CACHE, array() );
		return is_array( $info ) ? $info : array();
	}

	/**
	 * Fetch details for videos noted on pages but not looked up yet.
	 */
	public static function fetch_missing() {
		global $wpdb;
		$info   = self::info();
		$key    = trim( (string) Sox_SEO_Options::get( 'youtube_key' ) );
		$wanted = array();
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::META ) ) as $raw ) { // phpcs:ignore WordPress.DB
			foreach ( (array) maybe_unserialize( $raw ) as $id ) {
				// Look again at videos whose upload date is still unknown
				// once a YouTube key is set, or after a week.
				$stale = isset( $info[ $id ] ) && '' === $info[ $id ]['uploaded'] && ( $key ? empty( $info[ $id ]['by_api'] ) : $info[ $id ]['checked'] < time() - WEEK_IN_SECONDS );
				if ( is_string( $id ) && ( ! isset( $info[ $id ] ) || $stale ) ) {
					$wanted[ $id ] = true;
				}
			}
		}
		$ids = array_slice( array_keys( $wanted ), 0, 50 );
		if ( count( $wanted ) > 50 ) {
			wp_schedule_single_event( time() + 60, self::FETCH );
		}
		$found = $key ? self::lookup_api( $ids, $key ) : array();
		foreach ( $ids as $id ) {
			$info[ $id ] = isset( $found[ $id ] ) ? $found[ $id ] : self::lookup( $id );
		}
		update_option( self::CACHE, $info, false );
	}

	/**
	 * Details of up to 50 videos from the YouTube Data API, in one request.
	 *
	 * @param string[] $ids Video IDs.
	 * @param string   $key Google API key with the YouTube Data API enabled.
	 * @return array<string,array>
	 */
	private static function lookup_api( array $ids, $key ) {
		if ( ! $ids ) {
			return array();
		}
		$response = wp_remote_get(
			add_query_arg(
				array(
					'part' => 'snippet,contentDetails',
					'id'   => implode( ',', $ids ),
					'key'  => $key,
				),
				'https://www.googleapis.com/youtube/v3/videos'
			),
			array( 'timeout' => 15 )
		);
		$data = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		$out  = array();
		foreach ( isset( $data['items'] ) ? (array) $data['items'] : array() as $item ) {
			$snippet = isset( $item['snippet'] ) ? $item['snippet'] : array();
			$thumbs  = isset( $snippet['thumbnails'] ) ? $snippet['thumbnails'] : array();
			$thumb   = isset( $thumbs['high']['url'] ) ? $thumbs['high']['url'] : 'https://i.ytimg.com/vi/' . $item['id'] . '/hqdefault.jpg';
			$out[ $item['id'] ] = array(
				'name'        => self::text( isset( $snippet['title'] ) ? $snippet['title'] : '' ),
				'description' => self::text( isset( $snippet['description'] ) ? mb_substr( $snippet['description'], 0, 500 ) : '' ),
				'thumbnail'   => $thumb,
				'uploaded'    => isset( $snippet['publishedAt'] ) ? (string) $snippet['publishedAt'] : '',
				'duration'    => isset( $item['contentDetails']['duration'] ) ? (string) $item['contentDetails']['duration'] : '',
				'checked'     => time(),
				'by_api'      => 1,
			);
		}
		return $out;
	}

	/**
	 * Text safe to store in any database: emoji, which older MySQL tables
	 * cannot hold, are written as HTML entities.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function text( $text ) {
		return wp_encode_emoji( trim( (string) $text ) );
	}

	/**
	 * Name, description, thumbnail and dates of one YouTube video.
	 *
	 * @param string $id Video ID.
	 * @return array Empty 'uploaded' when YouTube did not say.
	 */
	private static function lookup( $id ) {
		$out   = array(
			'name'        => '',
			'description' => '',
			'thumbnail'   => 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg',
			'uploaded'    => '',
			'duration'    => '',
			'checked'     => time(),
		);
		$embed = wp_remote_get( 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode( 'https://www.youtube.com/watch?v=' . $id ), array( 'timeout' => 10 ) );
		$data  = is_wp_error( $embed ) ? null : json_decode( wp_remote_retrieve_body( $embed ), true );
		if ( is_array( $data ) && ! empty( $data['title'] ) ) {
			$out['name'] = self::text( $data['title'] );
			if ( ! empty( $data['thumbnail_url'] ) ) {
				$out['thumbnail'] = (string) $data['thumbnail_url'];
			}
		}
		$page = wp_remote_get(
			'https://www.youtube.com/watch?v=' . $id,
			array(
				'timeout' => 15,
				'headers' => array( 'accept-language' => 'en' ),
				'cookies' => array( new WP_Http_Cookie( array( 'name' => 'CONSENT', 'value' => 'YES+1' ) ) ),
			)
		);
		$html = is_wp_error( $page ) ? '' : (string) wp_remote_retrieve_body( $page );
		if ( preg_match( '#itemprop="(?:uploadDate|datePublished)" content="([^"]+)"#', $html, $m ) ) {
			$out['uploaded'] = $m[1];
		} elseif ( preg_match( '#"(?:uploadDate|publishDate)":"([^"]+)"#', $html, $m ) ) {
			$out['uploaded'] = $m[1];
		}
		if ( preg_match( '#itemprop="duration" content="(PT[0-9HMS]+)"#', $html, $m ) ) {
			$out['duration'] = $m[1];
		}
		if ( preg_match( '#<meta name="description" content="([^"]*)"#', $html, $m ) ) {
			$out['description'] = self::text( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
		}
		if ( '' === $out['name'] && preg_match( '#<meta name="title" content="([^"]*)"#', $html, $m ) ) {
			$out['name'] = self::text( html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) );
		}
		return $out;
	}

	/**
	 * Add the page's videos to its schema graph.
	 *
	 * @param array $graph Graph nodes.
	 * @return array
	 */
	public static function schema( $graph ) {
		if ( ! is_singular() ) {
			return $graph;
		}
		$post = get_queried_object();
		$ids  = get_post_meta( $post->ID, self::META, true );
		if ( '' === $ids ) {
			// Pages saved before this feature: note their videos once.
			$ids = self::refresh( $post );
		}
		if ( ! is_array( $ids ) || ! $ids ) {
			return $graph;
		}
		$info  = self::info();
		$nodes = array();
		foreach ( $ids as $id ) {
			// Google needs a name, a thumbnail and an upload date.
			if ( empty( $info[ $id ]['name'] ) || empty( $info[ $id ]['uploaded'] ) ) {
				continue;
			}
			$video = $info[ $id ];
			$node  = array(
				'@type'        => 'VideoObject',
				'@id'          => get_permalink( $post ) . '#video-' . $id,
				'name'         => html_entity_decode( $video['name'], ENT_QUOTES, 'UTF-8' ),
				'description'  => html_entity_decode( '' !== $video['description'] ? mb_substr( $video['description'], 0, 300 ) : $video['name'], ENT_QUOTES, 'UTF-8' ),
				'thumbnailUrl' => $video['thumbnail'],
				'uploadDate'   => $video['uploaded'],
				'embedUrl'     => 'https://www.youtube.com/embed/' . $id,
			);
			if ( '' !== $video['duration'] ) {
				$node['duration'] = $video['duration'];
			}
			$nodes[] = $node;
		}
		if ( ! $nodes ) {
			return $graph;
		}
		foreach ( $graph as &$item ) {
			if ( isset( $item['@type'] ) && in_array( $item['@type'], array( 'WebPage', 'CollectionPage' ), true ) ) {
				$item['video'] = array_map(
					static function ( $node ) {
						return array( '@id' => $node['@id'] );
					},
					$nodes
				);
			}
		}
		unset( $item );
		return array_merge( $graph, $nodes );
	}
}
