<?php
/**
 * YouTube Data API v3 client: public videos and their public comments, read
 * only, with the site owner's own API key.
 *
 * Every request names the fields it wants, so commenter names, avatars and
 * channel IDs are never sent to this site. The key travels in a header, not in
 * the URL, where proxies and logs would keep it.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_YouTube_API {

	const BASE  = 'https://www.googleapis.com/youtube/v3/';
	const USAGE = 'twtaeo_yt_usage';

	private function __construct() {}

	/**
	 * Video IDs for a search, in YouTube's relevance order.
	 *
	 * @param array $args q or channelId, plus publishedAfter, regionCode, relevanceLanguage.
	 * @return string[]|WP_Error
	 */
	public static function search( array $args ) {
		$body = self::get(
			'search',
			array_filter( $args, 'strlen' ) + array(
				'part'       => 'id',
				'type'       => 'video',
				'order'      => 'relevance',
				'maxResults' => 50,
				'fields'     => 'items(id(videoId))',
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$ids = array();
		foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
			$ids[] = (string) ( $item['id']['videoId'] ?? '' );
		}
		return array_values( array_filter( $ids, array( __CLASS__, 'is_video_id' ) ) );
	}

	/**
	 * Title, description, channel and comment count for up to 50 videos.
	 *
	 * @param string[] $ids
	 * @return array[]|WP_Error [ id, title, about, channel, comments ], in the order asked for.
	 */
	public static function videos( array $ids ) {
		$body = self::get(
			'videos',
			array(
				'part'       => 'snippet,statistics',
				'id'         => implode( ',', array_slice( $ids, 0, 50 ) ),
				'maxResults' => 50,
				'fields'     => 'items(id,snippet(title,description,channelId),statistics(commentCount))',
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$out = array();
		foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
			$out[ (string) ( $item['id'] ?? '' ) ] = array(
				'id'       => (string) ( $item['id'] ?? '' ),
				'title'    => sanitize_text_field( (string) ( $item['snippet']['title'] ?? '' ) ),
				'about'    => self::anonymous( sanitize_text_field( (string) ( $item['snippet']['description'] ?? '' ) ) ),
				'channel'  => (string) ( $item['snippet']['channelId'] ?? '' ),
				'comments' => (int) ( $item['statistics']['commentCount'] ?? 0 ), // Missing when comments are off.
			);
		}
		return array_values( array_filter( array_replace( array_fill_keys( $ids, null ), $out ) ) );
	}

	/**
	 * A company's channel, looked up by the name in its domain. YouTube always
	 * finds something, so only a channel with that very name counts.
	 *
	 * @param string $domain
	 * @return array|WP_Error { id, title }, or empty.
	 */
	public static function company_channel( $domain ) {
		$plain = static fn( $text ) => preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( (string) $text ) );
		$name  = $plain( preg_replace( '/\.(?:(?:com?|org|net|gov|ac)\.)?[a-z]{2,}$/', '', strtolower( $domain ) ) );
		$body  = self::get(
			'search',
			array(
				'part'       => 'snippet',
				'type'       => 'channel',
				'q'          => $domain,
				'maxResults' => 5,
				'fields'     => 'items(id(channelId),snippet(title))',
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
			$title = sanitize_text_field( (string) ( $item['snippet']['title'] ?? '' ) );
			if ( '' !== $name && $plain( $title ) === $name && ! empty( $item['id']['channelId'] ) ) {
				return array(
					'id'    => (string) $item['id']['channelId'],
					'title' => $title,
				);
			}
		}
		return array();
	}

	/**
	 * A video's top comments, in YouTube's own relevance order.
	 *
	 * @param string $video_id
	 * @return array[]|WP_Error [ id, text, likes, published, replies, inline[] ]
	 */
	public static function threads( $video_id ) {
		$comment = 'id,snippet(textDisplay,likeCount,publishedAt)';
		$body    = self::get(
			'commentThreads',
			array(
				'part'       => 'snippet,replies',
				'videoId'    => $video_id,
				'order'      => 'relevance',
				'textFormat' => 'plainText',
				'maxResults' => 100,
				'fields'     => "items(id,snippet(totalReplyCount,topLevelComment({$comment})),replies(comments({$comment})))",
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$out = array();
		foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
			$top = self::comment( $item['snippet']['topLevelComment'] ?? array() );
			if ( '' === $top['id'] || '' === $top['text'] ) {
				continue;
			}
			$top['replies'] = (int) ( $item['snippet']['totalReplyCount'] ?? 0 );
			$top['inline']  = array_map( array( __CLASS__, 'comment' ), (array) ( $item['replies']['comments'] ?? array() ) );
			$out[]          = $top;
		}
		return $out;
	}

	/**
	 * Replies to one comment. The thread itself carries at most five.
	 *
	 * @param string $thread_id
	 * @return array[]|WP_Error
	 */
	public static function replies( $thread_id ) {
		$body = self::get(
			'comments',
			array(
				'part'       => 'snippet',
				'parentId'   => $thread_id,
				'textFormat' => 'plainText',
				'maxResults' => 50,
				'fields'     => 'items(id,snippet(textDisplay,likeCount,publishedAt))',
			)
		);
		return is_wp_error( $body ) ? $body : array_map( array( __CLASS__, 'comment' ), (array) ( $body['items'] ?? array() ) );
	}

	/**
	 * The channel ID behind an @handle.
	 *
	 * @param string $handle
	 * @return string|WP_Error '' when there is no such channel.
	 */
	public static function channel_id( $handle ) {
		$body = self::get(
			'channels',
			array(
				'part'      => 'id',
				'forHandle' => $handle,
				'fields'    => 'items(id)',
			)
		);
		return is_wp_error( $body ) ? $body : (string) ( $body['items'][0]['id'] ?? '' );
	}

	/**
	 * Whether a key works. Costs one unit.
	 *
	 * @param string $key '' for the saved key.
	 * @return true|WP_Error
	 */
	public static function test( $key = '' ) {
		$body = self::get(
			'videos',
			array(
				'part'       => 'id',
				'chart'      => 'mostPopular',
				'maxResults' => 1,
				'fields'     => 'items(id)',
			),
			$key
		);
		return is_wp_error( $body ) ? $body : true;
	}

	public static function is_video_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{11}$/', $id );
	}

	/** Requests made today, by Google's quota day (Pacific time). */
	public static function usage() {
		$day   = ( new DateTimeImmutable( 'now', new DateTimeZone( 'America/Los_Angeles' ) ) )->format( 'Y-m-d' );
		$usage = get_option( self::USAGE, array() );
		return is_array( $usage ) && ( $usage['day'] ?? '' ) === $day ? $usage : array(
			'day'    => $day,
			'search' => 0,
			'other'  => 0,
		);
	}

	/** When the daily quota starts again. */
	public static function quota_reset() {
		return ( new DateTimeImmutable( 'tomorrow', new DateTimeZone( 'America/Los_Angeles' ) ) )->getTimestamp();
	}

	/** One comment without anything that says who wrote it. */
	private static function comment( $raw ) {
		$text = (string) ( $raw['snippet']['textDisplay'] ?? '' );
		return array(
			'id'        => (string) ( $raw['id'] ?? '' ),
			'text'      => self::anonymous( $text ),
			'likes'     => (int) ( $raw['snippet']['likeCount'] ?? 0 ),
			'published' => (string) ( $raw['snippet']['publishedAt'] ?? '' ),
		);
	}

	/** Drop @names, links, email addresses and phone numbers from a comment. */
	public static function anonymous( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = wp_check_invalid_utf8( $text, true );
		$text = preg_replace(
			array(
				'~\bhttps?://\S+|\bwww\.\S+~iu',
				'/[\w.+-]+@[\w-]+\.[\w.-]+/u',
				'/(?<![\w])@[\p{L}\p{N}_.\-]+/u',
				'/(?<!\w)(?:\+?\d{1,3}[\s.-]?)?\(?\d{3}\)?[\s.-]\d{3}[\s.-]\d{4}(?!\w)/',
				'/[\x{10000}-\x{10FFFF}]/u', // Emoji: not needed, and older utf8 tables reject the row.
				'/\s+/u',
			),
			array( ' ', ' ', ' ', ' ', '', ' ' ),
			$text
		);
		return trim( mb_substr( (string) $text, 0, 1000 ) );
	}

	/** @return array|WP_Error Error codes: no_key, quota, skip (this video only), youtube. */
	private static function get( $method, array $args, $key = '' ) {
		$key = '' !== $key ? $key : TWTAEO_Key_Resolver::get( 'youtube' );
		if ( '' === $key ) {
			return new WP_Error( 'no_key', __( 'Add your YouTube Data API key in Settings first.', 'twt-aeo-ultimate' ) );
		}
		$response = wp_remote_get(
			self::BASE . $method . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ),
			array(
				'timeout' => 20,
				'headers' => array( 'X-Goog-Api-Key' => $key ),
			)
		);

		$usage = self::usage();
		++$usage[ 'search' === $method ? 'search' : 'other' ];
		update_option( self::USAGE, $usage, false );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'youtube', $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 === $code && is_array( $body ) ) {
			return $body;
		}
		return self::error( $code, is_array( $body ) ? $body : array() );
	}

	/** Google's error, in words the owner can act on. */
	private static function error( $code, array $body ) {
		$reason  = (string) ( $body['error']['errors'][0]['reason'] ?? '' );
		$details = wp_json_encode( $body['error']['details'] ?? array() );
		$message = sanitize_text_field( wp_strip_all_tags( (string) ( $body['error']['message'] ?? '' ) ) );

		if ( in_array( $reason, array( 'quotaExceeded', 'dailyLimitExceeded' ), true ) ) {
			return new WP_Error( 'quota', __( 'Today\'s YouTube quota is used up. It starts again at midnight Pacific time, and the run continues then.', 'twt-aeo-ultimate' ) );
		}
		if ( 'keyInvalid' === $reason || false !== strpos( (string) $details, 'API_KEY_INVALID' ) ) {
			return new WP_Error( 'youtube', __( 'Google did not accept this API key. Copy it again from Google Cloud, under APIs & Services, Credentials.', 'twt-aeo-ultimate' ) );
		}
		if ( 'accessNotConfigured' === $reason || false !== strpos( (string) $details, 'SERVICE_DISABLED' ) ) {
			return new WP_Error( 'youtube', __( 'YouTube Data API v3 is not enabled in this key\'s Google Cloud project. Enable it under APIs & Services, Library, wait a few minutes and test again.', 'twt-aeo-ultimate' ) );
		}
		if ( false !== strpos( (string) $details, 'API_KEY_SERVICE_BLOCKED' ) ) {
			return new WP_Error( 'youtube', __( 'This key is restricted to another API. Edit the key in Google Cloud and tick YouTube Data API v3 under API restrictions.', 'twt-aeo-ultimate' ) );
		}
		if ( false !== strpos( (string) $details, 'API_KEY_IP_ADDRESS' ) || 'ipRefererBlocked' === $reason ) {
			$text = __( 'Google refused this server\'s IP address. Remove the IP restriction from the key in Google Cloud, but keep its API restriction.', 'twt-aeo-ultimate' );
			if ( preg_match( '/\(([0-9a-f.:]{3,45})\)/i', $message, $m ) && filter_var( $m[1], FILTER_VALIDATE_IP ) ) {
				/* translators: %s: IP address. */
				$text .= ' ' . sprintf( __( 'Or add the address Google saw: %s', 'twt-aeo-ultimate' ), $m[1] );
			}
			return new WP_Error( 'youtube', $text );
		}
		if ( preg_match( '/API_KEY_(HTTP_REFERRER|ANDROID|IOS)/', (string) $details ) || 'refererBlocked' === $reason ) {
			return new WP_Error( 'youtube', __( 'This key only works for certain websites or apps. In Google Cloud, set its application restriction to IP addresses or None, and keep the API restriction.', 'twt-aeo-ultimate' ) );
		}
		// Last: Google answers a blocked key with the same "forbidden" as a private video.
		if ( 404 === $code || in_array( $reason, array( 'commentsDisabled', 'videoNotFound', 'commentNotFound', 'forbidden' ), true ) ) {
			return new WP_Error( 'skip', $message );
		}
		/* translators: 1: HTTP status, 2: message from Google. */
		return new WP_Error( 'youtube', trim( sprintf( __( 'YouTube answered with an error (%1$d). %2$s', 'twt-aeo-ultimate' ), $code, $message ) ) );
	}
}
