<?php
/**
 * AI Visibility — Google AI Overviews and Google AI Mode, through DataForSEO.
 *
 * Google offers no API for its AI answers. Search Console reports which
 * PAGES appear in them (TWTAEO_GSC_AI) but refuses to say which questions put
 * them there. DataForSEO's SERP API runs the search and returns the AI answer
 * with the sources it lists, so each tracked question can be checked the same
 * way as the assistants: was there an AI answer, and did it cite you.
 *
 * Two engines, one credential (login + API password, on the owner's own
 * DataForSEO account, billed by DataForSEO):
 *
 *   google_aio      Google Organic SERP, Live Advanced, with
 *                   `load_async_ai_overview` so an overview Google renders
 *                   after the page loads is waited for instead of missed.
 *   google_ai_mode  Google AI Mode SERP, Live Advanced.
 *
 * Live, not the cheaper task queue: the queue's turnaround runs from minutes
 * to most of an hour, past what a run waits for a background answer.
 *
 * Honesty rules, the same as the assistants:
 *  - Google not showing an AI answer for a question is a FACT about that
 *    question, not a miss: it comes back as `no_ai_answer` and the run records
 *    it as unavailable with the reason, never as absent.
 *  - Only the answer's listed sources count as citations. Links inside the
 *    answer text are not sources (DataForSEO's own guidance).
 *  - Never throws; errors travel in `error` with the credential scrubbed.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Visibility_Google {

	/** Engine ids served by this class. */
	const ENGINES = array( 'google_aio', 'google_ai_mode' );

	const ORGANIC_URL = 'https://api.dataforseo.com/v3/serp/google/organic/live/advanced';
	const AI_MODE_URL = 'https://api.dataforseo.com/v3/serp/google/ai_mode/live/advanced';

	/** DataForSEO's success code, at the top level and on each task. */
	const OK = 20000;

	/** Codes that mean the credential itself was refused. */
	const AUTH_CODES = array( 40100, 40101 );

	/** Codes that mean the account has no money left. */
	const BALANCE_CODES = array( 40200, 40210 );

	/** The account only accepts listed IP addresses, and this server's is not one. */
	const IP_BLOCKED = 40207;

	/** An invalid request field: here, a location or language DataForSEO does not know. */
	const INVALID_FIELD = 40501;

	/** The search ran and found nothing at all. */
	const NO_RESULTS = 40102;

	/** DataForSEO's limit on the keyword. */
	const KEYWORD_MAX = 700;

	/**
	 * Countries DataForSEO names differently from ISO's English short name.
	 * Everything else uses TWTAEO_Visibility_Location::COUNTRIES as-is. A name
	 * it does not know only costs a fallback, never a wrong answer.
	 */
	const COUNTRY_NAMES = array(
		'TR' => 'Turkey',
		'CZ' => 'Czech Republic',
		'KR' => 'South Korea',
	);

	/** Where a check searches from when the run has no location. */
	const DEFAULT_COUNTRY = 'United States';

	private function __construct() {}

	/** Whether an engine is served here. */
	public static function is_google( $engine ) {
		return in_array( (string) $engine, self::ENGINES, true );
	}

	/**
	 * The owner's DataForSEO credential as `login:password`, or '' when either
	 * half is missing. Kept in one string so it travels through the run like
	 * any other engine's key, and is scrubbed from errors the same way.
	 *
	 * @return string
	 */
	public static function credentials() {
		if ( ! class_exists( 'TWTAEO_Key_Resolver' ) ) {
			return '';
		}
		$login    = trim( (string) TWTAEO_Key_Resolver::get( 'dataforseo_login' ) );
		$password = trim( (string) TWTAEO_Key_Resolver::get( 'dataforseo' ) );
		if ( '' === $login || '' === $password ) {
			return '';
		}
		return $login . ':' . $password;
	}

	/**
	 * Ask Google ONE question and read back its AI answer. Never throws.
	 *
	 * @param string     $engine   google_aio | google_ai_mode
	 * @param string     $key      From credentials().
	 * @param string     $question
	 * @param array|null $loc      The run's location (TWTAEO_Visibility_Location::clean()).
	 * @return array ask_with_citations() shape plus `no_ai_answer` (bool).
	 */
	public static function ask( $engine, $key, $question, $loc = null ) {
		$engine = (string) $engine;
		$out    = self::blank( $engine, array( 'google_search' ) );
		$url    = 'google_ai_mode' === $engine ? self::AI_MODE_URL : self::ORGANIC_URL;

		$task = array(
			'keyword' => self::keyword( $question ),
			'device'  => 'desktop',
		);
		if ( 'google_aio' === $engine ) {
			$task['load_async_ai_overview'] = true;
		}

		$language = self::language_code();
		$tries    = array();
		foreach ( self::location_names( $loc ) as $name ) {
			$tries[] = array( $name, $language );
		}
		if ( 'en' !== $language ) {
			// A language AI Mode does not offer fails the whole request; English
			// in the same place is the closest answer that can still be had.
			$last    = end( $tries );
			$tries[] = array( $last[0], 'en' );
		}

		$res = null;
		foreach ( $tries as $try ) {
			$task['location_name'] = $try[0];
			$task['language_code'] = $try[1];
			$res = self::request( $url, $task, $key );
			if ( self::INVALID_FIELD !== $res['code'] ) {
				break;
			}
		}

		// Searched from the run's place, as the other engines mark it. With no
		// run location the search ran from DEFAULT_COUNTRY.
		if ( is_array( $loc ) && self::DEFAULT_COUNTRY !== $task['location_name'] ) {
			$out['tools'][] = 'user_location';
		}
		if ( null !== $res['error'] ) {
			$out['error'] = $res['error'];
			return $out;
		}
		if ( self::NO_RESULTS === $res['code'] ) {
			$out['no_ai_answer'] = true;
			return $out;
		}
		if ( 'google_aio' === $engine ) {
			// The same results page carries the ranking, People Also Ask and
			// the featured snippet. Already paid for, so kept, AI answer or not.
			$out['serp'] = self::serp_extras( $res['items'] );
		}

		$item = self::ai_item( $res['items'] );
		if ( null === $item ) {
			$out['no_ai_answer'] = true;
			return $out;
		}
		$out['text']       = self::answer_text( $item );
		$out['cited_urls'] = self::references( $item );
		if ( '' === trim( $out['text'] ) && empty( $out['cited_urls'] ) ) {
			$out['no_ai_answer'] = true;
		}
		return $out;
	}

	/**
	 * What a run says about a check that had no AI answer.
	 *
	 * @param string $engine
	 * @return string
	 */
	public static function no_answer_message( $engine ) {
		return 'google_ai_mode' === (string) $engine
			? __( 'Google AI Mode gave no answer for this question.', 'twt-aeo-ultimate' )
			: __( 'Google showed no AI Overview for this question.', 'twt-aeo-ultimate' );
	}

	/* ─────────────────────────── request ─────────────────────────── */

	/**
	 * One Live task. DataForSEO answers HTTP 200 for nearly everything and puts
	 * the real outcome in `status_code`, at the top and again on the task.
	 *
	 * @return array { code: int, items: array, error: string|null }
	 */
	public static function request( $url, array $task, $key, $timeout = 60, $method = 'POST' ) {
		$res = TWTAEO_Visibility_Http::post(
			$url,
			array(
				'method'  => $method,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $key ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth, which DataForSEO requires.
					'content-type'  => 'application/json',
				),
				'body'    => array( $task ),
				// Waiting on an AI Overview Google renders late takes longer
				// than a plain search. A refused location comes back at once,
				// so the fallbacks in ask() stay within the step's 120 s.
				'timeout' => (int) $timeout,
			),
			$key
		);
		if ( ! $res['ok'] ) {
			if ( 401 === (int) $res['status'] ) {
				return array( 'code' => 40100, 'items' => array(), 'error' => self::auth_message() );
			}
			if ( 402 === (int) $res['status'] ) {
				return array( 'code' => 40200, 'items' => array(), 'error' => self::balance_message() );
			}
			return array( 'code' => 0, 'items' => array(), 'error' => $res['error'] );
		}
		return self::parse( is_array( $res['body'] ) ? $res['body'] : array(), $key );
	}

	/**
	 * Read DataForSEO's envelope. Public for tests.
	 *
	 * @param array  $body Decoded response.
	 * @param string $key  To scrub from any message.
	 * @return array { code: int, items: array, error: string|null }
	 */
	public static function parse( array $body, $key = '' ) {
		$code = isset( $body['status_code'] ) ? (int) $body['status_code'] : 0;
		$msg  = isset( $body['status_message'] ) ? (string) $body['status_message'] : '';
		if ( self::OK === $code ) {
			$task = isset( $body['tasks'][0] ) && is_array( $body['tasks'][0] ) ? $body['tasks'][0] : array();
			$code = isset( $task['status_code'] ) ? (int) $task['status_code'] : 0;
			$msg  = isset( $task['status_message'] ) ? (string) $task['status_message'] : '';
			if ( self::OK === $code ) {
				$result = isset( $task['result'][0] ) && is_array( $task['result'][0] ) ? $task['result'][0] : array();
				$items  = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
				return array(
					'code'    => $code,
					'items'   => $items,
					'error'   => null,
					'result'  => $result,
					// Keyword data and model lists put one row per result.
					'results' => isset( $task['result'] ) && is_array( $task['result'] ) ? $task['result'] : array(),
					'cost'    => isset( $body['cost'] ) ? (float) $body['cost'] : 0.0,
				);
			}
		}
		if ( self::NO_RESULTS === $code ) {
			return array( 'code' => $code, 'items' => array(), 'error' => null );
		}
		if ( in_array( $code, self::AUTH_CODES, true ) ) {
			return array( 'code' => $code, 'items' => array(), 'error' => self::auth_message() );
		}
		if ( in_array( $code, self::BALANCE_CODES, true ) ) {
			return array( 'code' => $code, 'items' => array(), 'error' => self::balance_message() );
		}
		if ( self::IP_BLOCKED === $code ) {
			return array( 'code' => $code, 'items' => array(), 'error' => self::ip_message() );
		}
		$detail = TWTAEO_Visibility_Http::redact( trim( $msg ), $key );
		return array(
			'code'  => $code,
			'items' => array(),
			/* translators: 1: DataForSEO's message, 2: its status code */
			'error' => sprintf( __( 'DataForSEO: %1$s (%2$d)', 'twt-aeo-ultimate' ), '' !== $detail ? $detail : __( 'no answer', 'twt-aeo-ultimate' ), $code ),
		);
	}

	/** Worded so TWTAEO_Visibility_Engines::is_key_error() recognises it and the run stops asking. */
	private static function auth_message() {
		return __( 'DataForSEO rejected the API key: check the login and API password in Settings.', 'twt-aeo-ultimate' );
	}

	/**
	 * Every request from this server will be refused the same way, so it is
	 * worded to match is_key_error() ("rejected the API key") and the run stops
	 * asking DataForSEO instead of failing each question in turn.
	 */
	private static function ip_message() {
		return __( 'DataForSEO rejected the API key from this server’s IP address: add your web server’s IP address to the IP whitelist on your DataForSEO API access page, or turn the whitelist off.', 'twt-aeo-ultimate' );
	}

	private static function balance_message() {
		return __( 'Your DataForSEO balance is too low. Add funds in your DataForSEO account, then run again.', 'twt-aeo-ultimate' );
	}

	/* ─────────────────────────── answer ─────────────────────────── */

	/**
	 * The AI answer among the SERP items, or null. DataForSEO's docs and its
	 * own examples disagree on the type name (`ai_overview` vs
	 * `knowledge_graph_ai_overview_item`), so both are taken.
	 *
	 * @param array $items
	 * @return array|null
	 */
	public static function ai_item( array $items ) {
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['type'] ) ) {
				continue;
			}
			$type = (string) $item['type'];
			if ( 'ai_overview' === $type || 'knowledge_graph_ai_overview_item' === $type ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Plain text of the answer: each element's text in order, else the
	 * markdown with its links reduced to their words. Plain text, because the
	 * verdict looks for the business's name in it and a URL in a markdown link
	 * is not the answer saying the name.
	 *
	 * @param array $item
	 * @return string
	 */
	public static function answer_text( array $item ) {
		$parts = array();
		self::collect_text( isset( $item['items'] ) && is_array( $item['items'] ) ? $item['items'] : array(), $parts );
		$text = trim( implode( "\n\n", $parts ) );
		if ( '' === $text && isset( $item['markdown'] ) && is_string( $item['markdown'] ) ) {
			$text = self::strip_markdown( $item['markdown'] );
		}
		if ( '' === $text && isset( $item['text'] ) && is_string( $item['text'] ) ) {
			$text = trim( $item['text'] );
		}
		return self::clean_text( $text );
	}

	/**
	 * DataForSEO marks the words Google bolded with "[Highlight start]" and
	 * "[Highlight end]", and keeps invisible joiners from the page. Neither is
	 * part of what the reader sees.
	 */
	private static function clean_text( $text ) {
		$text = str_replace( array( '[Highlight start]', '[Highlight end]' ), '', (string) $text );
		$text = preg_replace( '/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text );
		$text = preg_replace( '/[ \t]+([,.;:!?])/u', '$1', (string) $text );
		$text = preg_replace( '/[ \t]{2,}/u', ' ', (string) $text );
		return trim( (string) $text );
	}

	private static function collect_text( array $elements, array &$parts ) {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$type = isset( $el['type'] ) ? (string) $el['type'] : '';
			if ( 'ai_overview_reference' === $type ) {
				continue;
			}
			$title = isset( $el['title'] ) && is_string( $el['title'] ) ? trim( $el['title'] ) : '';
			$body  = '';
			if ( isset( $el['text'] ) && is_string( $el['text'] ) && '' !== trim( $el['text'] ) ) {
				$body = trim( $el['text'] );
			} elseif ( isset( $el['markdown'] ) && is_string( $el['markdown'] ) ) {
				$body = self::strip_markdown( $el['markdown'] );
			}
			$line = trim( ( '' !== $title && false === strpos( $body, $title ) ? $title . "\n" : '' ) . $body );
			if ( '' !== $line ) {
				$parts[] = $line;
			}
			// Expanded and nested sections carry their own elements.
			foreach ( array( 'items', 'components' ) as $child ) {
				if ( isset( $el[ $child ] ) && is_array( $el[ $child ] ) ) {
					self::collect_text( $el[ $child ], $parts );
				}
			}
		}
	}

	private static function strip_markdown( $md ) {
		$md = (string) $md;
		$md = preg_replace( '/!\[[^\]]*\]\([^)]*\)/u', '', $md );        // images
		$md = preg_replace( '/\[([^\]]*)\]\([^)]*\)/u', '$1', (string) $md ); // links → their words
		$md = preg_replace( '/[*_`#>]+/u', '', (string) $md );
		return trim( (string) preg_replace( '/[ \t]+/u', ' ', (string) $md ) );
	}

	/**
	 * Every source the answer lists: the answer-wide references and each
	 * section's own, in order, deduplicated. Links inside the text are NOT
	 * sources and are left out.
	 *
	 * @param array $item
	 * @return string[]
	 */
	public static function references( array $item ) {
		$urls = array();
		self::collect_references( $item, $urls );
		return array_values( array_unique( $urls ) );
	}

	private static function collect_references( array $node, array &$urls ) {
		if ( isset( $node['references'] ) && is_array( $node['references'] ) ) {
			foreach ( $node['references'] as $ref ) {
				if ( is_array( $ref ) && isset( $ref['url'] ) && is_string( $ref['url'] ) && preg_match( '#^https?://#i', $ref['url'] ) ) {
					$urls[] = $ref['url'];
				}
			}
		}
		foreach ( array( 'items', 'components' ) as $child ) {
			if ( isset( $node[ $child ] ) && is_array( $node[ $child ] ) ) {
				foreach ( $node[ $child ] as $el ) {
					if ( is_array( $el ) ) {
						self::collect_references( $el, $urls );
					}
				}
			}
		}
	}

	/* ─────────────────────────── results page ─────────────────────────── */

	/** How much of the results page is kept per check. */
	const SERP_ORGANIC_MAX = 20;
	const SERP_PAA_MAX     = 8;
	const SERP_LOCAL_MAX   = 5;

	/**
	 * The parts of Google's results page worth keeping beside the AI answer:
	 * the organic ranking, People Also Ask, the featured snippet and the local
	 * pack. Plain lists only; which entries are the owner's is decided by the
	 * store, which knows the site's hosts. Public for tests.
	 *
	 * @param array $items SERP items.
	 * @return array { organic: [ {rank, domain, url, title} ], paa: string[], snippet: {domain, url, title}|null, local: [ {rank, title, domain, url} ] }
	 */
	public static function serp_extras( array $items ) {
		$out = array( 'organic' => array(), 'paa' => array(), 'snippet' => null, 'local' => array() );
		$str = static function ( $a, $k ) {
			return isset( $a[ $k ] ) && is_scalar( $a[ $k ] ) ? trim( (string) $a[ $k ] ) : '';
		};
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['type'] ) ) {
				continue;
			}
			switch ( (string) $item['type'] ) {
				case 'organic':
					if ( count( $out['organic'] ) < self::SERP_ORGANIC_MAX && '' !== $str( $item, 'url' ) ) {
						$out['organic'][] = array(
							'rank'   => isset( $item['rank_group'] ) ? (int) $item['rank_group'] : count( $out['organic'] ) + 1,
							'domain' => $str( $item, 'domain' ),
							'url'    => $str( $item, 'url' ),
							'title'  => $str( $item, 'title' ),
						);
					}
					break;
				case 'people_also_ask':
					foreach ( isset( $item['items'] ) && is_array( $item['items'] ) ? $item['items'] : array() as $el ) {
						$q = is_array( $el ) ? self::clean_text( $str( $el, 'title' ) ) : '';
						if ( '' !== $q && count( $out['paa'] ) < self::SERP_PAA_MAX && ! in_array( $q, $out['paa'], true ) ) {
							$out['paa'][] = $q;
						}
					}
					break;
				case 'featured_snippet':
					if ( null === $out['snippet'] && '' !== $str( $item, 'url' ) ) {
						$out['snippet'] = array(
							'domain' => $str( $item, 'domain' ),
							'url'    => $str( $item, 'url' ),
							'title'  => $str( $item, 'title' ),
						);
					}
					break;
				case 'local_pack':
					if ( count( $out['local'] ) < self::SERP_LOCAL_MAX ) {
						$out['local'][] = array(
							'rank'   => isset( $item['rank_group'] ) ? (int) $item['rank_group'] : count( $out['local'] ) + 1,
							'title'  => $str( $item, 'title' ),
							'domain' => $str( $item, 'domain' ),
							'url'    => $str( $item, 'url' ),
						);
					}
					break;
			}
		}
		return $out;
	}

	/* ─────────────────────────── inputs ─────────────────────────── */

	/**
	 * The question as DataForSEO reads it: it decodes `%xx` and turns `+` into
	 * a space, so both are escaped, and it stops at 700 characters.
	 */
	public static function keyword( $question ) {
		$q = trim( (string) preg_replace( '/\s+/u', ' ', (string) $question ) );
		$q = function_exists( 'mb_substr' ) ? mb_substr( $q, 0, self::KEYWORD_MAX ) : substr( $q, 0, self::KEYWORD_MAX );
		return str_replace( array( '%', '+' ), array( '%25', '%2B' ), $q );
	}

	/**
	 * Places to search from, most precise first: "Tampa,Florida,United
	 * States", then the region, then the country. DataForSEO only knows places
	 * on its own list, so a city it does not know falls back a step instead of
	 * failing the check.
	 *
	 * @param array|null $loc
	 * @return string[]
	 */
	public static function location_names( $loc ) {
		if ( ! is_array( $loc ) || empty( $loc['country'] ) ) {
			return array( self::DEFAULT_COUNTRY );
		}
		$code    = strtoupper( (string) $loc['country'] );
		$country = isset( self::COUNTRY_NAMES[ $code ] ) ? self::COUNTRY_NAMES[ $code ]
			: ( isset( TWTAEO_Visibility_Location::COUNTRIES[ $code ] ) ? TWTAEO_Visibility_Location::COUNTRIES[ $code ] : '' );
		if ( '' === $country ) {
			return array( self::DEFAULT_COUNTRY );
		}
		$clean  = static function ( $v ) {
			return trim( str_replace( ',', ' ', (string) $v ) );
		};
		$region = $clean( isset( $loc['region'] ) ? $loc['region'] : '' );
		$city   = $clean( isset( $loc['city'] ) ? $loc['city'] : '' );

		$names = array();
		if ( '' !== $city && '' !== $region ) {
			$names[] = $city . ',' . $region . ',' . $country;
		}
		if ( '' !== $region ) {
			$names[] = $region . ',' . $country;
		}
		$names[] = $country;
		return $names;
	}

	/** The site's language as a two-letter code, "en" when it cannot tell. */
	public static function language_code() {
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : '';
		return preg_match( '/^([a-z]{2})(?:_|$)/', $locale, $m ) ? $m[1] : 'en';
	}

	private static function blank( $engine, array $tools ) {
		return array(
			'text'          => '',
			'cited_urls'    => array(),
			'searched_urls' => array(),
			'error'         => null,
			'latency_ms'    => 0,
			'model'         => isset( TWTAEO_Visibility_Types::MODELS[ $engine ] ) ? (string) TWTAEO_Visibility_Types::MODELS[ $engine ] : '',
			'tools'         => $tools,
			'no_ai_answer'  => false,
			'serp'          => null,
		);
	}
}
