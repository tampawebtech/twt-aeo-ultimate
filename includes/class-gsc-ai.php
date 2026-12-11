<?php
/**
 * Google AI Overviews and AI Mode performance, from the Search Console API.
 *
 * On December 9, 2026 Google added an optional `scope` field to the Search
 * Analytics API. `scope: generativeAi` returns clicks, impressions and CTR for
 * the site's appearances inside Google's generative AI features on Search
 * (AI Overviews and AI Mode), for `type` web, webMultimodal or discover, with
 * data from May 18, 2026. The default, `overall`, is the classic report, which
 * has always counted those AI appearances in with everything else.
 *
 * What Google gives, and what it does not:
 *  - By date, page, country and device. NOT by query: grouping or filtering by
 *    query with this scope is rejected, so this data says which pages appear
 *    in AI answers, never which questions put them there.
 *  - AI Overviews and AI Mode come as one figure; there is no way to split them.
 *  - No average position.
 *
 * So each figure here is paired with its `overall` counterpart for the same
 * window, which is what turns two numbers into answers: what share of the
 * site's Google impressions are now AI impressions, whether an AI appearance
 * earns a click as often as a classic result, and which pages get plenty of
 * search impressions but never show up in an AI answer.
 *
 * Four requests per refresh (AI and overall, each by date and by page), cached
 * for six hours per property.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_GSC_AI {

	/** Transient prefix; the property is hashed into the key. */
	const TRANSIENT = 'twtaeo_gsc_ai_';

	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/** First day Google has generative AI data for. */
	const DATA_START = '2026-05-18';

	/** Search Console's usual reporting delay, in days. */
	const LAG_DAYS = 2;

	/** Rows asked for per page request. */
	const PAGE_ROWS = 1000;

	/** Pages returned in each list. */
	const LIST_SIZE = 15;

	/** Overall impressions a page needs before its absence from AI answers is worth listing. */
	const MISSING_MIN_IMPRESSIONS = 50;

	private function __construct() {}

	/** The configured Search Console property, or '' when Google is not connected. */
	public static function site_url() {
		if ( ! class_exists( 'TWTAEO_Google_OAuth' ) || ! TWTAEO_Google_OAuth::is_connected() ) {
			return '';
		}
		$config = TWTAEO_Google_OAuth::get_config();
		return isset( $config['gsc_site_url'] ) ? trim( (string) $config['gsc_site_url'] ) : '';
	}

	/** Drop the cached report (after a reconnect or property change). */
	public static function flush_cache() {
		$site = self::site_url();
		foreach ( array( 28, 90 ) as $days ) {
			delete_transient( self::cache_key( $site, $days ) );
		}
	}

	/**
	 * The report.
	 *
	 * @param int  $days  Window length, ending LAG_DAYS ago. 1-480.
	 * @param bool $fresh Skip the cache.
	 * @return array {
	 *   connected: bool, message?: string, error?: string,
	 *   start?: string, end?: string, days?: int, clipped?: bool,
	 *   ai?: {clicks,impressions,ctr}, overall?: {clicks,impressions,ctr},
	 *   ai_share?: float|null,   AI impressions / all impressions (0-1)
	 *   ctr_ratio?: float|null,  AI CTR / overall CTR
	 *   daily?: [ {date, ai_impressions, ai_clicks, impressions} ],
	 *   pages?: [ {url, path, post_id, title, ai_impressions, ai_clicks, ai_ctr, impressions, clicks, ai_share, aeo_score} ],
	 *   missing?: [ same shape, pages with search impressions and no AI impressions ],
	 *   missing_complete?: bool  false when the AI page list was cut at PAGE_ROWS
	 * }
	 */
	public static function report( $days = 28, $fresh = false ) {
		$site = self::site_url();
		if ( '' === $site ) {
			return array(
				'connected' => false,
				'message'   => __( 'Connect Google and choose a Search Console property in the Command Center to see AI Overviews data.', 'twt-aeo-ultimate' ),
			);
		}

		$days = max( 1, min( 480, (int) $days ) );
		$key  = self::cache_key( $site, $days );
		if ( ! $fresh ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$end     = gmdate( 'Y-m-d', time() - self::LAG_DAYS * DAY_IN_SECONDS );
		$start   = gmdate( 'Y-m-d', strtotime( $end . ' UTC' ) - ( $days - 1 ) * DAY_IN_SECONDS );
		$clipped = $start < self::DATA_START;
		if ( $clipped ) {
			$start = self::DATA_START;
		}
		if ( $start > $end ) {
			return array(
				'connected' => true,
				'error'     => __( 'Google has generative AI data from May 18, 2026; this window ends before that.', 'twt-aeo-ultimate' ),
			);
		}

		$base = array(
			'startDate' => $start,
			'endDate'   => $end,
			'type'      => 'web',
		);

		$ai_daily = self::query( $site, $base + array( 'scope' => 'generativeAi', 'dimensions' => array( 'date' ), 'rowLimit' => 500 ) );
		if ( is_wp_error( $ai_daily ) ) {
			return array( 'connected' => true, 'error' => self::explain( $ai_daily ) );
		}
		$all_daily = self::query( $site, $base + array( 'dimensions' => array( 'date' ), 'rowLimit' => 500 ) );
		$ai_pages  = self::query( $site, $base + array( 'scope' => 'generativeAi', 'dimensions' => array( 'page' ), 'rowLimit' => self::PAGE_ROWS ) );
		$all_pages = self::query( $site, $base + array( 'dimensions' => array( 'page' ), 'rowLimit' => self::PAGE_ROWS ) );

		// Totals and the daily series.
		$ai      = array( 'clicks' => 0, 'impressions' => 0 );
		$overall = array( 'clicks' => 0, 'impressions' => 0 );
		$daily   = array();
		foreach ( $ai_daily as $row ) {
			$date = (string) ( $row['keys'][0] ?? '' );
			if ( '' === $date ) {
				continue;
			}
			$daily[ $date ]   = array(
				'date'           => $date,
				'ai_impressions' => (int) round( (float) ( $row['impressions'] ?? 0 ) ),
				'ai_clicks'      => (int) round( (float) ( $row['clicks'] ?? 0 ) ),
				'impressions'    => 0,
			);
			$ai['clicks']      += $daily[ $date ]['ai_clicks'];
			$ai['impressions'] += $daily[ $date ]['ai_impressions'];
		}
		if ( ! is_wp_error( $all_daily ) ) {
			foreach ( $all_daily as $row ) {
				$date = (string) ( $row['keys'][0] ?? '' );
				if ( '' === $date ) {
					continue;
				}
				$imp = (int) round( (float) ( $row['impressions'] ?? 0 ) );
				if ( ! isset( $daily[ $date ] ) ) {
					$daily[ $date ] = array( 'date' => $date, 'ai_impressions' => 0, 'ai_clicks' => 0, 'impressions' => 0 );
				}
				$daily[ $date ]['impressions'] = $imp;
				$overall['clicks']            += (int) round( (float) ( $row['clicks'] ?? 0 ) );
				$overall['impressions']       += $imp;
			}
		}
		ksort( $daily );

		$ai['ctr']      = self::ratio( $ai['clicks'], $ai['impressions'] );
		$overall['ctr'] = self::ratio( $overall['clicks'], $overall['impressions'] );

		// Pages: AI rows joined to their overall rows.
		$by_url = array();
		foreach ( is_wp_error( $all_pages ) ? array() : $all_pages as $row ) {
			$url = (string) ( $row['keys'][0] ?? '' );
			if ( '' !== $url ) {
				$by_url[ $url ] = $row;
			}
		}
		$pages   = array();
		$ai_urls = array();
		foreach ( is_wp_error( $ai_pages ) ? array() : $ai_pages as $row ) {
			$url = (string) ( $row['keys'][0] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			$ai_urls[ $url ] = true;
			$pages[]         = self::page_row( $url, $row, $by_url[ $url ] ?? null );
		}
		usort(
			$pages,
			static function ( $a, $b ) {
				return ( $b['ai_impressions'] <=> $a['ai_impressions'] ) ?: ( $b['ai_clicks'] <=> $a['ai_clicks'] );
			}
		);

		// Pages Google shows in search often but never in an AI answer. Only
		// meaningful when the AI page list was complete: past PAGE_ROWS a page
		// may be missing from the list without being missing from AI answers.
		$missing_complete = ! is_wp_error( $ai_pages ) && count( $ai_pages ) < self::PAGE_ROWS;
		$missing          = array();
		if ( $missing_complete ) {
			foreach ( $by_url as $url => $row ) {
				if ( isset( $ai_urls[ $url ] ) || (float) ( $row['impressions'] ?? 0 ) < self::MISSING_MIN_IMPRESSIONS ) {
					continue;
				}
				$missing[] = self::page_row( $url, null, $row );
			}
			usort(
				$missing,
				static function ( $a, $b ) {
					return $b['impressions'] <=> $a['impressions'];
				}
			);
		}

		$result = array(
			'connected'        => true,
			'property'         => $site,
			'start'            => $start,
			'end'              => $end,
			'days'             => (int) round( ( strtotime( $end . ' UTC' ) - strtotime( $start . ' UTC' ) ) / DAY_IN_SECONDS ) + 1,
			'clipped'          => $clipped,
			'ai'               => $ai,
			'overall'          => $overall,
			'ai_share'         => $overall['impressions'] > 0 ? round( $ai['impressions'] / $overall['impressions'], 4 ) : null,
			'ctr_ratio'        => ( $overall['ctr'] > 0 && $ai['impressions'] > 0 ) ? round( $ai['ctr'] / $overall['ctr'], 2 ) : null,
			'daily'            => array_values( $daily ),
			'pages'            => self::enrich( array_slice( $pages, 0, self::LIST_SIZE ) ),
			'pages_total'      => count( $pages ),
			'missing'          => self::enrich( array_slice( $missing, 0, self::LIST_SIZE ) ),
			'missing_total'    => count( $missing ),
			'missing_complete' => $missing_complete,
			'fetched'          => time(),
		);
		if ( is_wp_error( $all_daily ) || is_wp_error( $ai_pages ) || is_wp_error( $all_pages ) ) {
			$result['partial'] = true;
		}

		set_transient( $key, $result, self::CACHE_TTL );
		return $result;
	}

	/**
	 * One page row.
	 *
	 * @param string     $url
	 * @param array|null $ai      The page's generativeAi row.
	 * @param array|null $overall The page's overall row.
	 * @return array
	 */
	private static function page_row( $url, $ai, $overall ) {
		$ai_imp  = (int) round( (float) ( $ai['impressions'] ?? 0 ) );
		$ai_clk  = (int) round( (float) ( $ai['clicks'] ?? 0 ) );
		$all_imp = (int) round( (float) ( $overall['impressions'] ?? 0 ) );
		$all_clk = (int) round( (float) ( $overall['clicks'] ?? 0 ) );
		$path    = (string) wp_parse_url( $url, PHP_URL_PATH );

		return array(
			'url'            => $url,
			'path'           => '' === $path ? '/' : $path,
			'post_id'        => 0,
			'title'          => '',
			'ai_impressions' => $ai_imp,
			'ai_clicks'      => $ai_clk,
			'ai_ctr'         => self::ratio( $ai_clk, $ai_imp ),
			'impressions'    => $all_imp,
			'clicks'         => $all_clk,
			// The AI count can exceed overall on a thin row (rounding,
			// privacy filtering); never report a share above 100%.
			'ai_share'       => $all_imp > 0 ? min( 1, round( $ai_imp / $all_imp, 4 ) ) : null,
			'aeo_score'      => null,
		);
	}

	/**
	 * Add the WordPress post, its title and its AEO Score to rows that will be
	 * shown. Done after slicing: url_to_postid() is a query per row.
	 *
	 * @param array[] $rows
	 * @return array[]
	 */
	private static function enrich( array $rows ) {
		$front = (int) get_option( 'page_on_front' );
		$home  = untrailingslashit( home_url() );
		foreach ( $rows as &$row ) {
			$post_id = function_exists( 'url_to_postid' ) ? (int) url_to_postid( $row['url'] ) : 0;
			if ( ! $post_id && $front && untrailingslashit( $row['url'] ) === $home ) {
				$post_id = $front;
			}
			if ( ! $post_id ) {
				continue;
			}
			$row['post_id'] = $post_id;
			$row['title']   = html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' );
			if ( class_exists( 'TWTAEO_Aeo_Score' ) ) {
				$raw              = get_post_meta( $post_id, TWTAEO_Aeo_Score::META_SCORE, true );
				$row['aeo_score'] = '' === $raw ? null : (int) round( (float) $raw );
			}
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Run one Search Analytics query and return its rows.
	 *
	 * @param string $site
	 * @param array  $body
	 * @return array[]|WP_Error
	 */
	private static function query( $site, array $body ) {
		$data = TWTAEO_Google_OAuth::gsc_search_analytics( $site, $body );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return isset( $data['rows'] ) && is_array( $data['rows'] ) ? $data['rows'] : array();
	}

	/** A Search Console error, with the likely cause when it is a known one. */
	private static function explain( WP_Error $error ) {
		$msg = $error->get_error_message();
		if ( false !== stripos( $msg, 'scope' ) ) {
			$msg .= ' ' . __( 'Google may not have enabled generative AI data for this property yet.', 'twt-aeo-ultimate' );
		}
		return $msg;
	}

	/** @return float 0-1, four decimals. */
	private static function ratio( $part, $whole ) {
		return $whole > 0 ? round( $part / $whole, 4 ) : 0.0;
	}

	private static function cache_key( $site, $days ) {
		return self::TRANSIENT . substr( md5( $site ), 0, 12 ) . '_' . (int) $days;
	}
}
