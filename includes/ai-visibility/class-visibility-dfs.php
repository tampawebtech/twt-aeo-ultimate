<?php
/**
 * AI Visibility — the rest of DataForSEO, on the owner's own account.
 *
 * TWTAEO_Visibility_Google reads Google's AI answers. This class adds three
 * things on the same login and API password:
 *
 *   1. Ask ChatGPT, Claude, Gemini or Perplexity THROUGH DataForSEO instead of
 *      on the owner's own key (LLM Responses API). The owner picks this per
 *      engine. DataForSEO lets the caller name the model, but it only offers
 *      the models on its own list, which can lag the consumer apps. So the
 *      model the plugin wants is asked for when DataForSEO has it, the closest
 *      it has otherwise, and the check records the model that ACTUALLY
 *      answered. The Setup tab says which, before anything is spent.
 *   2. Monthly Google searches for each tracked question (Keywords Data, one
 *      request for the whole list).
 *   3. Where DataForSEO's own collection of AI answers already cites the site
 *      (LLM Mentions): a second view beside the tracked questions.
 *
 * Never throws out of a public method; credentials are scrubbed from errors.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Visibility_DFS {

	const API = 'https://api.dataforseo.com/v3/';

	/** Engines DataForSEO can answer for, and its name for each platform. */
	const LLM_ENGINES = array(
		'chatgpt'    => 'chat_gpt',
		'claude'     => 'claude',
		'gemini'     => 'gemini',
		'perplexity' => 'perplexity',
	);

	/**
	 * When DataForSEO does not offer the model the plugin asks on its own key,
	 * the first of these it does offer. Ordered closest-to-the-consumer-app
	 * first. A model DataForSEO adds later that matches exactly wins anyway.
	 */
	const FALLBACK_MODELS = array(
		'chatgpt'    => array( 'gpt-6-luna', 'gpt-6-sol', 'gpt-5', 'gpt-5-mini' ),
		'claude'     => array( 'claude-sonnet-5', 'claude-sonnet-5-5', 'claude-sonnet-4-6' ),
		'gemini'     => array( 'gemini-4-hydrogen', 'gemini-3.8-flash', 'gemini-2.5-flash' ),
		'perplexity' => array( 'sonar', 'sonar-pro' ),
	);

	/** DataForSEO's limits on prompt and system message. */
	const PROMPT_MAX = 500;

	/** How long the free model lists are kept. */
	const MODELS_TTL = 12 * HOUR_IN_SECONDS;

	/** Google Ads keyword limits. */
	const KEYWORD_MAX_CHARS = 80;
	const KEYWORD_MAX_WORDS = 10;

	/** Stored results. */
	const OPTION_VOLUME   = 'twtaeo_vis_dfs_volume';
	const OPTION_MENTIONS = 'twtaeo_vis_dfs_mentions';

	/** AJAX actions (nonce and capability as the rest of AI Visibility). */
	const AJAX_ROUTE    = 'twtaeo_visibility_dfs_route';
	const AJAX_VOLUME   = 'twtaeo_visibility_dfs_volume';
	const AJAX_MENTIONS = 'twtaeo_visibility_dfs_mentions';

	/** Rows asked for per LLM Mentions platform (each row is billed). */
	const MENTIONS_LIMIT = 20;

	private function __construct() {}

	public static function register_hooks() {
		add_action( 'wp_ajax_' . self::AJAX_ROUTE, array( __CLASS__, 'ajax_route' ) );
		add_action( 'wp_ajax_' . self::AJAX_VOLUME, array( __CLASS__, 'ajax_volume' ) );
		add_action( 'wp_ajax_' . self::AJAX_MENTIONS, array( __CLASS__, 'ajax_mentions' ) );
	}

	/** Whether a DataForSEO login and API password are on file. */
	public static function has_credentials() {
		return '' !== TWTAEO_Visibility_Google::credentials();
	}

	/* ─────────────────────────── routing ─────────────────────────── */

	/** Whether DataForSEO can answer for this engine at all. */
	public static function can_route( $engine ) {
		return isset( self::LLM_ENGINES[ (string) $engine ] );
	}

	/** Engines the owner chose to ask through DataForSEO. */
	public static function routes() {
		$s   = TWTAEO_Visibility_Store::get_settings();
		$raw = isset( $s['dfs_route'] ) && is_array( $s['dfs_route'] ) ? $s['dfs_route'] : array();
		return array_values( array_filter( array_map( 'strval', $raw ), array( __CLASS__, 'can_route' ) ) );
	}

	/** Whether this engine is asked through DataForSEO right now (chosen, and the login is on file). */
	public static function is_routed( $engine ) {
		return self::can_route( $engine ) && in_array( (string) $engine, self::routes(), true ) && self::has_credentials();
	}

	/* ─────────────────────────── models ─────────────────────────── */

	/**
	 * DataForSEO's model list for an engine (a free call, cached). Null when it
	 * could not be read, so callers can tell "unknown" from "empty".
	 *
	 * @param string $engine
	 * @return array|null [ model_name => { reasoning: bool, web_search: bool } ]
	 */
	public static function models( $engine ) {
		$engine = (string) $engine;
		if ( ! self::can_route( $engine ) ) {
			return null;
		}
		$cache_key = 'twtaeo_dfs_models_' . $engine;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return isset( $cached['models'] ) && is_array( $cached['models'] ) ? $cached['models'] : null;
		}
		$key = TWTAEO_Visibility_Google::credentials();
		if ( '' === $key ) {
			return null;
		}
		$res    = TWTAEO_Visibility_Google::request( self::API . 'ai_optimization/' . self::LLM_ENGINES[ $engine ] . '/llm_responses/models', array(), $key, 20, 'GET' );
		$models = null;
		if ( null === $res['error'] && isset( $res['results'] ) && is_array( $res['results'] ) ) {
			$models = array();
			foreach ( $res['results'] as $row ) {
				if ( is_array( $row ) && ! empty( $row['model_name'] ) ) {
					$models[ (string) $row['model_name'] ] = array(
						'reasoning'  => ! empty( $row['reasoning'] ),
						'web_search' => ! isset( $row['web_search_supported'] ) || ! empty( $row['web_search_supported'] ),
					);
				}
			}
		}
		// A failure is remembered briefly, so a page view does not retry it every time.
		set_transient( $cache_key, array( 'models' => $models ), null === $models ? 10 * MINUTE_IN_SECONDS : self::MODELS_TTL );
		return $models;
	}

	/**
	 * The model to ask DataForSEO for. Public for tests.
	 *
	 * @param string     $engine
	 * @param string     $wanted The model the plugin asks on its own key.
	 * @param array|null $models From models(); null = unknown.
	 * @return array { model: string, exact: bool, known: bool }
	 */
	public static function pick_model( $engine, $wanted, $models ) {
		$wanted   = (string) $wanted;
		$fallback = isset( self::FALLBACK_MODELS[ $engine ] ) ? self::FALLBACK_MODELS[ $engine ] : array();
		if ( ! is_array( $models ) ) {
			// List unknown: ask for the plugin's model, and ask() falls back if refused.
			return array( 'model' => $wanted, 'exact' => true, 'known' => false );
		}
		if ( '' !== $wanted && isset( $models[ $wanted ] ) ) {
			return array( 'model' => $wanted, 'exact' => true, 'known' => true );
		}
		foreach ( $fallback as $m ) {
			if ( isset( $models[ $m ] ) ) {
				return array( 'model' => $m, 'exact' => false, 'known' => true );
			}
		}
		foreach ( $models as $name => $meta ) {
			if ( ! empty( $meta['web_search'] ) ) {
				return array( 'model' => (string) $name, 'exact' => false, 'known' => true );
			}
		}
		return array( 'model' => $fallback ? $fallback[0] : $wanted, 'exact' => false, 'known' => true );
	}

	/**
	 * The plain-words line the Setup tab shows under a routed engine.
	 *
	 * @param string $engine
	 * @return string
	 */
	public static function model_note( $engine ) {
		$wanted = isset( TWTAEO_Visibility_Types::MODELS[ $engine ] ) ? (string) TWTAEO_Visibility_Types::MODELS[ $engine ] : '';
		$pick   = self::pick_model( $engine, $wanted, self::models( $engine ) );
		if ( ! $pick['known'] ) {
			return sprintf(
				/* translators: %s: model id */
				__( 'AEO Ultimate asks DataForSEO for %s. DataForSEO’s model list could not be read just now, so if it does not offer that model, it answers with the closest one it has. Each result shows the model that actually answered.', 'twt-aeo-ultimate' ),
				$wanted
			);
		}
		if ( $pick['exact'] ) {
			return sprintf(
				/* translators: %s: model id */
				__( 'DataForSEO offers %s, the same model AEO Ultimate asks on your own key, so the answers are comparable.', 'twt-aeo-ultimate' ),
				$wanted
			);
		}
		return sprintf(
			/* translators: 1: model the plugin uses, 2: model DataForSEO will use */
			__( 'Different model: on your own key AEO Ultimate asks %1$s, the model the consumer app uses today. DataForSEO does not offer it yet, so these answers come from %2$s. They can differ from what people see in the app, and from your own-key results. Each result shows the model that answered.', 'twt-aeo-ultimate' ),
			$wanted,
			$pick['model']
		);
	}

	/* ─────────────────────────── asking ─────────────────────────── */

	/**
	 * Ask ONE question through DataForSEO's LLM Responses API. Never throws.
	 *
	 * @param string     $engine chatgpt | claude | gemini | perplexity
	 * @param string     $key    login:password.
	 * @param string     $question
	 * @param string     $wanted Model the plugin would ask on its own key.
	 * @param string     $system System instructions (persona, location).
	 * @param array|null $loc    TWTAEO_Visibility_Location::clean() shape.
	 * @return array ask_with_citations() shape.
	 */
	public static function ask( $engine, $key, $question, $wanted, $system, $loc = null ) {
		$engine = (string) $engine;
		$out    = array(
			'text'          => '',
			'cited_urls'    => array(),
			'searched_urls' => array(),
			'error'         => null,
			'latency_ms'    => 0,
			'model'         => (string) $wanted,
			'tools'         => array( 'web_search', 'dataforseo' ),
		);
		if ( ! self::can_route( $engine ) ) {
			/* translators: %s: engine id */
			$out['error'] = sprintf( __( 'DataForSEO cannot answer for %s.', 'twt-aeo-ultimate' ), $engine );
			return $out;
		}
		$models = self::models( $engine );
		$pick   = self::pick_model( $engine, $wanted, $models );
		$meta   = is_array( $models ) && isset( $models[ $pick['model'] ] ) ? $models[ $pick['model'] ] : array( 'reasoning' => true );
		$url    = self::API . 'ai_optimization/' . self::LLM_ENGINES[ $engine ] . '/llm_responses/live';

		$task = array(
			'user_prompt'       => self::cut( $question, self::PROMPT_MAX ),
			'model_name'        => $pick['model'],
			'max_output_tokens' => 2048,
		);
		if ( '' !== trim( (string) $system ) ) {
			$task['system_message'] = self::cut( $system, self::PROMPT_MAX );
		}
		if ( 'perplexity' !== $engine ) {
			// Perplexity's Sonar models search on their own; the others only when told.
			$task['web_search'] = true;
			if ( 'chatgpt' === $engine && empty( $meta['reasoning'] ) ) {
				$task['force_web_search'] = true;
			}
		}
		$country = is_array( $loc ) && ! empty( $loc['country'] ) ? strtoupper( (string) $loc['country'] ) : '';
		if ( '' !== $country && 'gemini' !== $engine ) {
			$task['web_search_country_iso_code'] = $country;
			if ( in_array( $engine, array( 'chatgpt', 'claude' ), true ) && ! empty( $loc['city'] ) ) {
				$task['web_search_city'] = (string) $loc['city'];
			}
		}

		$res = TWTAEO_Visibility_Google::request( $url, $task, $key, 110 );
		if ( TWTAEO_Visibility_Google::INVALID_FIELD === $res['code'] && isset( $task['web_search_country_iso_code'] ) ) {
			// A country or city DataForSEO does not take for this model: ask without it.
			unset( $task['web_search_country_iso_code'], $task['web_search_city'] );
			$res = TWTAEO_Visibility_Google::request( $url, $task, $key, 110 );
		}
		if ( TWTAEO_Visibility_Google::INVALID_FIELD === $res['code'] && ! $pick['known'] ) {
			// The list could not be read and the plugin's model was refused.
			$fallback = isset( self::FALLBACK_MODELS[ $engine ][0] ) ? self::FALLBACK_MODELS[ $engine ][0] : '';
			if ( '' !== $fallback && $fallback !== $task['model_name'] ) {
				$task['model_name'] = $fallback;
				unset( $task['force_web_search'] );
				$res = TWTAEO_Visibility_Google::request( $url, $task, $key, 110 );
			}
		}
		$out['model'] = (string) $task['model_name'];
		if ( isset( $task['web_search_country_iso_code'] ) ) {
			$out['tools'][] = 'user_location';
		}
		if ( null !== $res['error'] ) {
			$out['error'] = $res['error'];
			return $out;
		}
		return array_merge( $out, self::read_llm_result( isset( $res['result'] ) && is_array( $res['result'] ) ? $res['result'] : array(), $out['model'] ) );
	}

	/**
	 * Answer text, cited sources and the model that answered, from one LLM
	 * Responses result. Public for tests.
	 *
	 * @param array  $result tasks[0].result[0].
	 * @param string $asked  The model asked for, used when none is echoed.
	 * @return array { text, cited_urls, searched_urls, model }
	 */
	public static function read_llm_result( array $result, $asked = '' ) {
		$text  = array();
		$cited = array();
		foreach ( isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array() as $item ) {
			if ( ! is_array( $item ) || ( isset( $item['type'] ) && 'message' !== $item['type'] ) ) {
				continue;
			}
			foreach ( isset( $item['sections'] ) && is_array( $item['sections'] ) ? $item['sections'] : array() as $sec ) {
				if ( ! is_array( $sec ) || ( isset( $sec['type'] ) && 'text' !== $sec['type'] ) ) {
					continue;
				}
				if ( isset( $sec['text'] ) && is_string( $sec['text'] ) && '' !== trim( $sec['text'] ) ) {
					$text[] = trim( $sec['text'] );
				}
				foreach ( isset( $sec['annotations'] ) && is_array( $sec['annotations'] ) ? $sec['annotations'] : array() as $a ) {
					if ( ! is_array( $a ) ) {
						continue;
					}
					// Gemini's `url` is a Google redirect; `direct_url` is the source.
					$u = ! empty( $a['direct_url'] ) ? (string) $a['direct_url'] : ( isset( $a['url'] ) ? (string) $a['url'] : '' );
					if ( preg_match( '#^https?://#i', $u ) ) {
						$cited[] = $u;
					}
				}
			}
		}
		$searched = array();
		foreach ( isset( $result['search_results'] ) && is_array( $result['search_results'] ) ? $result['search_results'] : array() as $r ) {
			if ( is_array( $r ) && isset( $r['url'] ) && preg_match( '#^https?://#i', (string) $r['url'] ) ) {
				$searched[] = (string) $r['url'];
			}
		}
		return array(
			'text'          => implode( "\n\n", $text ),
			'cited_urls'    => array_values( array_unique( $cited ) ),
			'searched_urls' => array_values( array_unique( $searched ) ),
			'model'         => ! empty( $result['model_name'] ) ? substr( (string) $result['model_name'], 0, 64 ) : (string) $asked,
		);
	}

	/* ─────────────────────────── search volume ─────────────────────────── */

	/**
	 * A question as a Google Ads keyword, or '' when it is too long for
	 * Google's keyword data (80 characters, 10 words). Public for tests.
	 */
	public static function keyword_of( $text ) {
		$k = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text ) : strtolower( (string) $text );
		$k = preg_replace( '/[^\p{L}\p{N}\s\'-]+/u', ' ', $k );
		$k = trim( (string) preg_replace( '/\s+/u', ' ', (string) $k ) );
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $k ) : strlen( $k );
		if ( '' === $k || $len > self::KEYWORD_MAX_CHARS || count( explode( ' ', $k ) ) > self::KEYWORD_MAX_WORDS ) {
			return '';
		}
		return $k;
	}

	/** Stored volumes: [ keyword => { volume: int|null, cpc: float|null, competition: string } ] plus meta. */
	public static function volumes() {
		$v = get_option( self::OPTION_VOLUME, array() );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * What to show beside a question in the list: '' when nothing was looked up.
	 *
	 * @param string $text
	 * @return string
	 */
	public static function volume_label( $text ) {
		$store = self::volumes();
		if ( empty( $store['rows'] ) ) {
			return '';
		}
		$k = self::keyword_of( $text );
		if ( '' === $k ) {
			return __( 'too long for Google’s keyword data', 'twt-aeo-ultimate' );
		}
		if ( ! array_key_exists( $k, $store['rows'] ) ) {
			return '';
		}
		$vol = $store['rows'][ $k ]['volume'];
		if ( null === $vol ) {
			return __( 'no Google search data', 'twt-aeo-ultimate' );
		}
		/* translators: %s: monthly searches, formatted */
		return sprintf( __( '%s Google searches a month', 'twt-aeo-ultimate' ), number_format_i18n( (int) $vol ) );
	}

	/**
	 * Look up monthly Google searches for every saved question. One request
	 * covers up to 1,000 keywords at one price.
	 *
	 * @return array { ok: bool, message: string, looked_up: int, skipped: int }
	 */
	public static function fetch_volumes() {
		$key = TWTAEO_Visibility_Google::credentials();
		if ( '' === $key ) {
			return array( 'ok' => false, 'message' => __( 'Add your DataForSEO login and API password in Settings first.', 'twt-aeo-ultimate' ) );
		}
		$keywords = array();
		$skipped  = 0;
		foreach ( (array) TWTAEO_Visibility_Store::load_questions() as $q ) {
			if ( ! is_array( $q ) || empty( $q['text'] ) ) {
				continue;
			}
			$k = self::keyword_of( $q['text'] );
			if ( '' === $k ) {
				$skipped++;
			} else {
				$keywords[ $k ] = true;
			}
		}
		$keywords = array_slice( array_keys( $keywords ), 0, 1000 );
		if ( empty( $keywords ) ) {
			return array( 'ok' => false, 'message' => __( 'None of the saved questions is short enough for Google’s keyword data (80 characters and 10 words at most). Save a question set with some shorter questions first.', 'twt-aeo-ultimate' ) );
		}
		$loc   = class_exists( 'TWTAEO_Visibility_Location' ) ? TWTAEO_Visibility_Location::site_default() : null;
		$names = TWTAEO_Visibility_Google::location_names( is_array( $loc ) ? $loc : null );
		$task  = array(
			'keywords'      => $keywords,
			'location_name' => (string) end( $names ),
			'language_code' => TWTAEO_Visibility_Google::language_code(),
		);
		$res = TWTAEO_Visibility_Google::request( self::API . 'keywords_data/google_ads/search_volume/live', $task, $key, 60 );
		if ( TWTAEO_Visibility_Google::INVALID_FIELD === $res['code'] ) {
			$task['location_name'] = TWTAEO_Visibility_Google::DEFAULT_COUNTRY;
			$task['language_code'] = 'en';
			$res = TWTAEO_Visibility_Google::request( self::API . 'keywords_data/google_ads/search_volume/live', $task, $key, 60 );
		}
		if ( null !== $res['error'] ) {
			return array( 'ok' => false, 'message' => $res['error'] );
		}
		$rows = array();
		foreach ( $keywords as $k ) {
			$rows[ $k ] = array( 'volume' => null, 'cpc' => null, 'competition' => '' );
		}
		foreach ( isset( $res['results'] ) && is_array( $res['results'] ) ? $res['results'] : array() as $r ) {
			if ( ! is_array( $r ) || empty( $r['keyword'] ) ) {
				continue;
			}
			$rows[ (string) $r['keyword'] ] = array(
				'volume'      => isset( $r['search_volume'] ) && is_numeric( $r['search_volume'] ) ? (int) $r['search_volume'] : null,
				'cpc'         => isset( $r['cpc'] ) && is_numeric( $r['cpc'] ) ? (float) $r['cpc'] : null,
				'competition' => isset( $r['competition'] ) && is_string( $r['competition'] ) ? $r['competition'] : '',
			);
		}
		update_option(
			self::OPTION_VOLUME,
			array(
				'rows'     => $rows,
				'at'       => time(),
				'location' => (string) $task['location_name'],
				'cost'     => isset( $res['cost'] ) ? (float) $res['cost'] : 0.0,
			),
			false
		);
		$with = count( array_filter( $rows, static function ( $r ) {
			return null !== $r['volume'] && $r['volume'] > 0;
		} ) );
		return array(
			'ok'      => true,
			'message' => sprintf(
				/* translators: 1: questions with search data, 2: questions looked up, 3: questions too long, 4: place */
				__( 'Google search data for %1$d of %2$d questions looked up in %4$s. Skipped as too long for Google’s keyword data: %3$d. Long, conversational questions often have no keyword data, even when people ask them of AI.', 'twt-aeo-ultimate' ),
				$with,
				count( $keywords ),
				$skipped,
				(string) $task['location_name']
			),
		);
	}

	/* ─────────────────────────── LLM Mentions ─────────────────────────── */

	/** Stored mentions: { at, platforms: { google|chat_gpt: { total, items[], error } } }. */
	public static function mentions() {
		$v = get_option( self::OPTION_MENTIONS, array() );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * Ask DataForSEO's collection of AI answers where the site is cited, on
	 * Google's AI Overviews and on ChatGPT. Billed per request plus per row.
	 *
	 * @return array { ok: bool, message: string }
	 */
	public static function fetch_mentions() {
		$key = TWTAEO_Visibility_Google::credentials();
		if ( '' === $key ) {
			return array( 'ok' => false, 'message' => __( 'Add your DataForSEO login and API password in Settings first.', 'twt-aeo-ultimate' ) );
		}
		$identity = TWTAEO_Visibility_Inputs::identity();
		$hosts    = isset( $identity['hosts'] ) ? array_values( array_filter( (array) $identity['hosts'] ) ) : array();
		$domain   = $hosts ? preg_replace( '/^www\./', '', strtolower( (string) $hosts[0] ) ) : '';
		if ( '' === $domain ) {
			return array( 'ok' => false, 'message' => __( 'Could not tell this site’s domain.', 'twt-aeo-ultimate' ) );
		}
		$loc   = class_exists( 'TWTAEO_Visibility_Location' ) ? TWTAEO_Visibility_Location::site_default() : null;
		$names = TWTAEO_Visibility_Google::location_names( is_array( $loc ) ? $loc : null );
		$out   = array( 'at' => time(), 'domain' => $domain, 'platforms' => array() );
		$any   = false;
		foreach ( array( 'google', 'chat_gpt' ) as $platform ) {
			$task = array(
				'target'   => array(
					array(
						'domain'             => $domain,
						'search_scope'       => array( 'sources' ),
						'include_subdomains' => true,
					),
				),
				'platform' => $platform,
				'limit'    => self::MENTIONS_LIMIT,
				'order_by' => array( 'ai_search_volume,desc' ),
			);
			if ( 'google' === $platform ) {
				// ChatGPT's collection is US and English only.
				$task['location_name'] = (string) end( $names );
				$task['language_code'] = TWTAEO_Visibility_Google::language_code();
			}
			$url = self::API . 'ai_optimization/llm_mentions/search/live';
			$res = TWTAEO_Visibility_Google::request( $url, $task, $key, 110 );
			if ( TWTAEO_Visibility_Google::INVALID_FIELD === $res['code'] ) {
				unset( $task['location_name'], $task['language_code'], $task['order_by'] );
				$task['target'][0]['search_scope'] = array( 'any' );
				$res = TWTAEO_Visibility_Google::request( $url, $task, $key, 110 );
			}
			$row = array( 'total' => 0, 'items' => array(), 'error' => $res['error'] );
			if ( null === $res['error'] ) {
				$any          = true;
				$result       = isset( $res['result'] ) && is_array( $res['result'] ) ? $res['result'] : array();
				$row['total'] = isset( $result['total_count'] ) ? (int) $result['total_count'] : 0;
				foreach ( isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array() as $it ) {
					if ( is_array( $it ) ) {
						$row['items'][] = self::mention_row( $it, $hosts );
					}
				}
			} elseif ( in_array( $res['code'], array_merge( TWTAEO_Visibility_Google::AUTH_CODES, TWTAEO_Visibility_Google::BALANCE_CODES, array( TWTAEO_Visibility_Google::IP_BLOCKED ) ), true ) ) {
				// The second platform would fail the same way.
				$out['platforms'][ $platform ] = $row;
				break;
			}
			$out['platforms'][ $platform ] = $row;
		}
		update_option( self::OPTION_MENTIONS, $out, false );
		if ( ! $any ) {
			$first = reset( $out['platforms'] );
			return array( 'ok' => false, 'message' => is_array( $first ) && ! empty( $first['error'] ) ? (string) $first['error'] : __( 'DataForSEO returned nothing.', 'twt-aeo-ultimate' ) );
		}
		return array( 'ok' => true, 'message' => __( 'Updated from DataForSEO.', 'twt-aeo-ultimate' ) );
	}

	/** One answer from the collection, reduced to what the page shows. Public for tests. */
	public static function mention_row( array $it, array $hosts ) {
		$ours = '';
		foreach ( isset( $it['sources'] ) && is_array( $it['sources'] ) ? $it['sources'] : array() as $s ) {
			$u = is_array( $s ) && isset( $s['url'] ) ? (string) $s['url'] : '';
			$h = '' !== $u ? TWTAEO_Visibility_Verdict::host_of( $u ) : '';
			if ( '' !== $h && TWTAEO_Visibility_Verdict::is_our_host( $h, $hosts ) ) {
				$ours = $u;
				break;
			}
		}
		return array(
			'question' => isset( $it['question'] ) ? sanitize_text_field( (string) $it['question'] ) : '',
			'volume'   => isset( $it['ai_search_volume'] ) && is_numeric( $it['ai_search_volume'] ) ? (int) $it['ai_search_volume'] : null,
			'url'      => esc_url_raw( $ours ),
			'last'     => isset( $it['last_response_at'] ) ? sanitize_text_field( (string) $it['last_response_at'] ) : '',
		);
	}

	/* ─────────────────────────── AJAX ─────────────────────────── */

	private static function guard() {
		check_ajax_referer( TWTAEO_Visibility_Types::NONCE, 'nonce' );
		if ( ! current_user_can( TWTAEO_Visibility::cap() ) ) {
			wp_send_json_error( array( 'error' => __( 'You do not have permission to do that.', 'twt-aeo-ultimate' ) ), 403 );
		}
	}

	/** Save which engines are asked through DataForSEO. */
	public static function ajax_route() {
		self::guard();
		$engine = isset( $_POST['engine'] ) ? sanitize_key( wp_unslash( $_POST['engine'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() ran check_ajax_referer.
		$on     = ! empty( $_POST['on'] ) && '0' !== $_POST['on']; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- guard() ran check_ajax_referer; read as a boolean only.
		if ( ! self::can_route( $engine ) ) {
			wp_send_json_error( array( 'error' => __( 'DataForSEO cannot answer for that engine.', 'twt-aeo-ultimate' ) ) );
		}
		$routes = array_values( array_diff( self::routes(), array( $engine ) ) );
		if ( $on ) {
			$routes[] = $engine;
		}
		TWTAEO_Visibility_Store::save_settings( array( 'dfs_route' => $routes ) );
		wp_send_json_success( array(
			'note'    => $on ? self::model_note( $engine ) : '',
			'message' => $on ? __( 'Saved. The next run asks this engine through DataForSEO.', 'twt-aeo-ultimate' ) : __( 'Saved. The next run asks this engine on your own key.', 'twt-aeo-ultimate' ),
		) );
	}

	public static function ajax_volume() {
		self::guard();
		$r = self::fetch_volumes();
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'error' => $r['message'] ) );
		}
		wp_send_json_success( array(
			'message' => $r['message'],
			'html'    => TWTAEO_Page_AI_Visibility::render_question_list( TWTAEO_Visibility_Store::load_questions() ),
		) );
	}

	public static function ajax_mentions() {
		self::guard();
		$r = self::fetch_mentions();
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'error' => $r['message'] ) );
		}
		wp_send_json_success( array( 'message' => $r['message'], 'html' => self::render_mentions_body() ) );
	}

	/* ─────────────────────────── rendering ─────────────────────────── */

	/** The engine row's "ask with" choice and model note, for a routable engine. */
	public static function render_route_control( $engine, $has_own_key ) {
		if ( ! self::can_route( $engine ) || ! self::has_credentials() ) {
			return;
		}
		$on = in_array( $engine, self::routes(), true );
		?>
		<span class="twt-aeo-vis__route">
			<label>
				<span class="screen-reader-text"><?php esc_html_e( 'Ask with', 'twt-aeo-ultimate' ); ?></span>
				<select class="twt-aeo-vis__route-pick" data-engine="<?php echo esc_attr( $engine ); ?>">
					<option value="0" <?php selected( ! $on ); ?>><?php echo $has_own_key ? esc_html__( 'Ask on your own key', 'twt-aeo-ultimate' ) : esc_html__( 'Ask on your own key (none yet)', 'twt-aeo-ultimate' ); ?></option>
					<option value="1" <?php selected( $on ); ?>><?php esc_html_e( 'Ask through DataForSEO', 'twt-aeo-ultimate' ); ?></option>
				</select>
			</label>
		</span>
		<span class="twt-aeo-vis__route-note twt-aeo-vis__notice twt-aeo-vis__notice--info"<?php echo $on ? '' : ' hidden'; ?>>
			<?php echo $on ? esc_html( self::model_note( $engine ) ) : ''; ?>
		</span>
		<?php
	}

	/** Footnote under the engine list when DataForSEO can stand in for engines. */
	public static function render_route_footnote() {
		if ( ! self::has_credentials() ) {
			return;
		}
		?>
		<p class="twt-aeo-vis__muted">
			<?php esc_html_e( 'ChatGPT, Claude, Gemini and Perplexity can also be asked through DataForSEO, on your DataForSEO balance, instead of on their own keys. DataForSEO charges the model’s own price plus a small fee per question. Claude through DataForSEO can cost far more per question than the Google checks. Through DataForSEO, follow-up questions are not asked.', 'twt-aeo-ultimate' ); ?>
		</p>
		<?php
	}

	/** The button beside the question list. */
	public static function render_volume_button() {
		if ( ! self::has_credentials() ) {
			return;
		}
		$store = self::volumes();
		?>
		<button type="button" class="button" id="twt-aeo-vis-dfs-volume" title="<?php esc_attr_e( 'One DataForSEO request for the whole list (about $0.09). Questions longer than 80 characters or 10 words are skipped: Google keeps no keyword data for them.', 'twt-aeo-ultimate' ); ?>"><?php echo empty( $store['rows'] ) ? esc_html__( 'Get monthly Google searches', 'twt-aeo-ultimate' ) : esc_html__( 'Update monthly Google searches', 'twt-aeo-ultimate' ); ?></button>
		<?php
	}

	/**
	 * Google's results page for the run's AI Overviews checks: your ranking,
	 * the featured snippet, the local pack, and the People Also Ask questions
	 * you do not track yet.
	 *
	 * @param array|null $run The selected run.
	 */
	public static function render_serp_section( $run ) {
		if ( ! is_array( $run ) ) {
			return;
		}
		$texts = array();
		foreach ( isset( $run['questions'] ) ? (array) $run['questions'] : array() as $q ) {
			if ( is_array( $q ) && isset( $q['id'], $q['text'] ) ) {
				$texts[ (string) $q['id'] ] = (string) $q['text'];
			}
		}
		$rows = array();
		foreach ( isset( $run['checks'] ) ? (array) $run['checks'] : array() as $c ) {
			if ( is_array( $c ) && 'google_aio' === ( $c['engine'] ?? '' ) && ! empty( $c['serp'] ) && is_array( $c['serp'] ) ) {
				$rows[] = $c;
			}
		}
		if ( empty( $rows ) ) {
			return;
		}
		$tracked = array();
		foreach ( (array) TWTAEO_Visibility_Store::load_questions() as $q ) {
			if ( is_array( $q ) && ! empty( $q['text'] ) ) {
				$tracked[ self::norm( $q['text'] ) ] = true;
			}
		}
		$paa = array();
		foreach ( $rows as $c ) {
			foreach ( (array) $c['serp']['paa'] as $p ) {
				$n = self::norm( $p );
				if ( '' !== $n && ! isset( $tracked[ $n ] ) && ! isset( $paa[ $n ] ) ) {
					$paa[ $n ] = (string) $p;
				}
			}
		}
		$ranked = count( array_filter( $rows, static function ( $c ) {
			return ! empty( $c['serp']['our_rank'] );
		} ) );
		?>
		<section class="twt-aeo-vis__section" id="twt-aeo-vis-serp">
			<div class="twt-aeo-vis__section-head">
				<h2><?php esc_html_e( 'Google results page', 'twt-aeo-ultimate' ); ?></h2>
				<span class="twt-aeo-vis__muted">
					<?php
					/* translators: 1: questions where the site ranks, 2: questions checked */
					echo esc_html( sprintf( __( 'You rank in the top %3$d for %1$d of %2$d questions', 'twt-aeo-ultimate' ), $ranked, count( $rows ), (int) TWTAEO_Visibility_Google::SERP_ORGANIC_MAX ) );
					?>
				</span>
			</div>
			<div class="twt-aeo-card">
				<p class="twt-aeo-card__note"><?php esc_html_e( 'From the same Google search as each AI Overviews check, so it costs nothing extra: where your site ranks in the ordinary results, who holds the featured snippet, and whether you are in the map results. An AI Overview often cites pages that already rank, so a question where you rank but are not cited is the closest win.', 'twt-aeo-ultimate' ); ?></p>
				<table class="widefat striped twt-aeo-vis__serp-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Question', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Your ranking', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'AI Overview', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Featured snippet', 'twt-aeo-ultimate' ); ?></th>
							<th><?php esc_html_e( 'Map results', 'twt-aeo-ultimate' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $c ) :
							$s    = $c['serp'];
							$text = isset( $texts[ $c['question_id'] ] ) ? $texts[ $c['question_id'] ] : (string) $c['asked'];
							$aio  = null !== $c['error'] ? __( 'none shown', 'twt-aeo-ultimate' ) : ( 'cited' === $c['verdict'] ? __( 'cites you', 'twt-aeo-ultimate' ) : ( 'named' === $c['verdict'] ? __( 'names you', 'twt-aeo-ultimate' ) : __( 'does not cite you', 'twt-aeo-ultimate' ) ) );
							?>
							<tr>
								<td><?php echo esc_html( $text ); ?></td>
								<td>
									<?php if ( ! empty( $s['our_rank'] ) ) : ?>
										<a href="<?php echo esc_url( (string) $s['our_url'] ); ?>" target="_blank" rel="noopener noreferrer">#<?php echo esc_html( (string) (int) $s['our_rank'] ); ?></a>
									<?php else : ?>
										<span class="twt-aeo-vis__muted">
											<?php
											/* translators: %d: how many results were read */
											echo esc_html( sprintf( __( 'not in top %d', 'twt-aeo-ultimate' ), (int) TWTAEO_Visibility_Google::SERP_ORGANIC_MAX ) );
											?>
										</span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $aio ); ?></td>
								<td>
									<?php if ( is_array( $s['snippet'] ) ) : ?>
										<?php echo ! empty( $s['snippet_ours'] ) ? '<strong>' . esc_html__( 'You', 'twt-aeo-ultimate' ) . '</strong>' : esc_html( (string) $s['snippet']['domain'] ); ?>
									<?php else : ?>
										<span class="twt-aeo-vis__muted"><?php esc_html_e( 'none', 'twt-aeo-ultimate' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( empty( $s['local'] ) ) : ?>
										<span class="twt-aeo-vis__muted"><?php esc_html_e( 'none', 'twt-aeo-ultimate' ); ?></span>
									<?php elseif ( ! empty( $s['local_ours'] ) ) : ?>
										<?php /* translators: %d: position in the map results */ ?>
										<strong><?php echo esc_html( sprintf( __( 'You, #%d', 'twt-aeo-ultimate' ), (int) $s['local_ours'] ) ); ?></strong>
									<?php else : ?>
										<?php esc_html_e( 'shown, not you', 'twt-aeo-ultimate' ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php if ( $paa ) : ?>
					<h3><?php esc_html_e( 'People also ask', 'twt-aeo-ultimate' ); ?></h3>
					<p class="twt-aeo-vis__muted"><?php esc_html_e( 'Questions Google showed beside yours that you do not track yet. Add one to your own questions on the Setup tab, then save the question set.', 'twt-aeo-ultimate' ); ?></p>
					<ul class="twt-aeo-vis__paa">
						<?php foreach ( array_slice( $paa, 0, 30 ) as $p ) : ?>
							<li>
								<span><?php echo esc_html( $p ); ?></span>
								<button type="button" class="button-link twt-aeo-vis__paa-add" data-question="<?php echo esc_attr( $p ); ?>"><?php esc_html_e( 'Add to my questions', 'twt-aeo-ultimate' ); ?></button>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/** The LLM Mentions section (Results tab), only with a DataForSEO login. */
	public static function render_mentions_section() {
		if ( ! self::has_credentials() ) {
			return;
		}
		?>
		<section class="twt-aeo-vis__section" id="twt-aeo-vis-mentions">
			<div class="twt-aeo-vis__section-head">
				<h2><?php esc_html_e( 'AI answers that already cite you', 'twt-aeo-ultimate' ); ?></h2>
				<span class="twt-aeo-vis__muted"><?php esc_html_e( 'From DataForSEO’s collection, not your tracked questions', 'twt-aeo-ultimate' ); ?></span>
			</div>
			<div class="twt-aeo-card">
				<p class="twt-aeo-card__note"><?php esc_html_e( 'DataForSEO keeps a large collection of real Google AI Overview and ChatGPT answers. This looks up the ones that list your site as a source, with the AI search volume DataForSEO estimates for each question. It finds questions you may not have thought to track. ChatGPT’s collection covers the United States in English only.', 'twt-aeo-ultimate' ); ?></p>
				<div class="twt-aeo-vis__actions">
					<button type="button" class="button" id="twt-aeo-vis-dfs-mentions" title="<?php esc_attr_e( 'Two DataForSEO requests, Google and ChatGPT: about $0.10 each plus $0.001 per answer returned (up to 20 each).', 'twt-aeo-ultimate' ); ?>"><?php esc_html_e( 'Look up (about $0.25)', 'twt-aeo-ultimate' ); ?></button>
					<span class="twt-aeo-vis__status" id="twt-aeo-vis-dfs-mentions-status" aria-live="polite"></span>
				</div>
				<div id="twt-aeo-vis-dfs-mentions-body"><?php echo self::render_mentions_body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in render_mentions_body(). ?></div>
			</div>
		</section>
		<?php
	}

	/** The stored mentions as HTML (escaped). */
	public static function render_mentions_body() {
		$m = self::mentions();
		if ( empty( $m['platforms'] ) ) {
			return '<p class="twt-aeo-vis__muted">' . esc_html__( 'Not looked up yet.', 'twt-aeo-ultimate' ) . '</p>';
		}
		$labels = array( 'google' => __( 'Google AI Overviews', 'twt-aeo-ultimate' ), 'chat_gpt' => __( 'ChatGPT', 'twt-aeo-ultimate' ) );
		$html   = '<p class="twt-aeo-vis__muted">' . esc_html(
			sprintf(
				/* translators: 1: date, 2: domain */
				__( 'Looked up %1$s for %2$s.', 'twt-aeo-ultimate' ),
				wp_date( get_option( 'date_format' ), (int) $m['at'] ),
				(string) $m['domain']
			)
		) . '</p>';
		foreach ( $m['platforms'] as $platform => $row ) {
			$label = isset( $labels[ $platform ] ) ? $labels[ $platform ] : $platform;
			$html .= '<h3>' . esc_html( $label ) . '</h3>';
			if ( ! empty( $row['error'] ) ) {
				$html .= '<p class="twt-aeo-vis__notice twt-aeo-vis__notice--warn">' . esc_html( (string) $row['error'] ) . '</p>';
				continue;
			}
			if ( empty( $row['items'] ) ) {
				$html .= '<p class="twt-aeo-vis__muted">' . esc_html__( 'No answers in DataForSEO’s collection list your site as a source yet.', 'twt-aeo-ultimate' ) . '</p>';
				continue;
			}
			$html .= '<p class="twt-aeo-vis__muted">' . esc_html(
				sprintf(
					/* translators: 1: answers shown, 2: answers in total */
					__( 'Showing %1$d of %2$d answers, most searched first.', 'twt-aeo-ultimate' ),
					count( $row['items'] ),
					max( (int) $row['total'], count( $row['items'] ) )
				)
			) . '</p>';
			$html .= '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Question', 'twt-aeo-ultimate' ) . '</th><th>' . esc_html__( 'AI search volume', 'twt-aeo-ultimate' ) . '</th><th>' . esc_html__( 'Your page cited', 'twt-aeo-ultimate' ) . '</th></tr></thead><tbody>';
			foreach ( $row['items'] as $it ) {
				$html .= '<tr><td>' . esc_html( (string) $it['question'] ) . '</td><td>' . ( null === $it['volume'] ? '—' : esc_html( number_format_i18n( (int) $it['volume'] ) ) ) . '</td><td>';
				$html .= '' !== (string) $it['url'] ? '<a href="' . esc_url( (string) $it['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) wp_parse_url( (string) $it['url'], PHP_URL_PATH ) ?: '/' ) . '</a>' : '—';
				$html .= '</td></tr>';
			}
			$html .= '</tbody></table>';
		}
		return $html;
	}

	/* ─────────────────────────── helpers ─────────────────────────── */

	private static function cut( $text, $max ) {
		$t = trim( (string) $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $t, 0, $max ) : substr( $t, 0, $max );
	}

	private static function norm( $text ) {
		$t = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text ) : strtolower( (string) $text );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $t ) );
	}
}
