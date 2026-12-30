<?php
/**
 * Audience Questions from YouTube: what people ask under the videos of an
 * industry, grouped into plain questions this site could answer.
 *
 * A run searches YouTube for the owner's keywords, reads the top comments of
 * the best matches (YouTube's own relevance order), keeps the ones that ask
 * something, and has the owner's AI provider group them into questions in new
 * words. The owner decides what happens with each: track it in AI Visibility,
 * make a content brief, draft an answer from the site's own pages, or dismiss.
 *
 * Rules from YouTube's API policies that shape this class:
 *  - Comment text is never published, and commenter names are never fetched.
 *  - No score is computed from likes. Lists are ordered by how many comments
 *    and videos raise a question; like and reply counts are shown as reported.
 *  - Comments are working material, not a collection: once the AI has summed
 *    them up they are deleted, with the video titles. What stays is the summary
 *    in new words and how many comments and videos stood behind it.
 *  - The exception is a short list of videos the owner may check against their
 *    transcript: ID and title, for four weeks at most. The owner copies the
 *    transcript; this site never fetches one, and does not save it.
 *  - Without an AI provider the comments themselves are the result, so they stay
 *    readable for a week. YouTube allows 30 days.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_YouTube_Questions {

	const MODULE     = 'youtube-questions';
	const SETTINGS   = 'twtaeo_yt_settings';
	const STATE      = 'twtaeo_yt_run';
	const TOPICS     = 'twtaeo_yt_topics';
	const LOCK       = 'twtaeo_yt_lock';
	const WATCH      = 'twtaeo_yt_watch';
	const OPTION_DB  = 'twtaeo_yt_db';
	const DB_VERSION = '3';
	const HOOK_BATCH = 'twtaeo_yt_batch';
	const HOOK_DAILY = 'twtaeo_yt_daily';

	const MAX_KEYWORDS = 10;
	const MAX_CHANNELS = 10;
	const MAX_NEGATIVE = 50;
	const MAX_VIDEOS   = 25;
	const MAX_CHOICE   = 75;   // Videos the AI picks those from, by title.
	const BUSY_THREADS = 10;   // Per video: threads whose full replies are read.
	const MAX_RIVALS   = 5;
	const MAX_CITED    = 10;   // Videos AI answers link to.
	const MAX_OWN      = 5;    // Tracked questions a run searches YouTube for.
	const MAX_ANALYZED = 150;  // Comments per run that go to the AI.
	const MAX_WATCH    = 5;    // Videos the owner is asked to check at a time.
	const MAX_SCRIPT   = 60000; // Characters of a transcript that go to the AI: well over an hour of talking.
	const AI_BATCH     = 150;  // With picking the videos and the merge, three AI requests per run at most.
	const MAX_TOPICS   = 150;
	const KEEP_DAYS    = 7;    // Comments no AI has summed up yet.
	const COUNT_DAYS   = 28;   // How often a question came up. YouTube allows 30; two days are left for a late cron.
	const LOCK_SECONDS = 300;
	const COPY_WORDS   = 8;    // A run of this many words in common counts as copied.

	/** Directories and marketplaces: AI cites them, but their channels are not a competitor's. */
	const DIRECTORIES = array( 'bbb.org', 'directindustry.com', 'thomasnet.com', 'yelp.com', 'yellowpages.com', 'angi.com', 'homeadvisor.com', 'thumbtack.com', 'houzz.com', 'mapquest.com', 'manta.com', 'indiamart.com', 'alibaba.com', 'europages.com', 'kompass.com', 'machinio.com', 'clutch.co', 'g2.com', 'capterra.com', 'trustpilot.com', 'tripadvisor.com', 'glassdoor.com', 'indeed.com', 'amazon.com', 'ebay.com', 'expertise.com', 'upcity.com', 'goodfirms.co' );

	private function __construct() {}

	public static function register_hooks() {
		// The purge has to run even with the module off, as long as data is held.
		add_action( self::HOOK_DAILY, array( __CLASS__, 'run_daily' ) );
		add_action( 'admin_init', array( __CLASS__, 'keep_scheduled' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		if ( self::is_active() ) {
			add_action( self::HOOK_BATCH, array( __CLASS__, 'run_scheduled' ) );
		}
	}

	public static function is_active() {
		static $loader = null;
		$loader = $loader ?? new TWTAEO_Module_Loader();
		return $loader->is_active( self::MODULE );
	}

	public static function can_manage() {
		return current_user_can( class_exists( 'TWTAEO_Roles' ) ? TWTAEO_Roles::CAP : 'manage_options' );
	}

	// ── Settings ─────────────────────────────────────────────────────────────

	/** @return mixed All settings, or one of them. */
	public static function settings( $key = null ) {
		$saved = get_option( self::SETTINGS, array() );
		$all   = array_merge(
			array(
				'accepted' => 0,        // When the owner accepted YouTube's terms.
				'keywords' => array(),
				'negative' => array(),  // Words and phrases that keep a video, comment or question out.
				'channels' => array(),  // Channel ID => what the owner typed.
				'exclude'  => array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a setting of ours, not a query argument.
				'rivals'   => array(),  // Competitor's domain => [ on, id (null until looked up, '' when it has none), name ].
				'country'  => '',
				'language' => strtolower( substr( get_locale(), 0, 2 ) ),
				'months'   => 24,
				'min'      => 3,
				'schedule' => 'monthly', // weekly | monthly | off. Each run costs the owner AI requests.
				'ai'       => 1,
				'blocked'  => array(),  // Videos the owner had removed; never read again.
			),
			is_array( $saved ) ? $saved : array()
		);
		return null === $key ? $all : $all[ $key ];
	}

	/**
	 * Save the settings form. Channels typed as @handles are looked up once and
	 * kept by ID.
	 *
	 * @param array $raw Unslashed form fields.
	 * @return string[] Problems to show; everything else was saved.
	 */
	public static function save_settings( array $raw ) {
		$old      = self::settings();
		$problems = array();
		$lines    = static function ( $text, $max ) {
			$rows = preg_split( '/\r\n|\r|\n/', sanitize_textarea_field( is_string( $text ) ? $text : '' ) );
			$rows = array_map( static fn( $r ) => mb_substr( trim( preg_replace( '/\s+/', ' ', $r ) ), 0, 100 ), $rows );
			return array_slice( array_values( array_unique( array_filter( $rows, 'strlen' ) ) ), 0, $max );
		};

		$new             = $old;
		$new['keywords'] = $lines( $raw['keywords'] ?? '', self::MAX_KEYWORDS );
		$new['negative'] = array();
		foreach ( $lines( $raw['negative'] ?? '', self::MAX_NEGATIVE ) as $word ) {
			$bad = self::negative_problem( $word, $new['keywords'] );
			if ( '' !== $bad ) {
				$problems[] = $bad;
			} else {
				$new['negative'][] = $word;
			}
		}
		$new['country']  = preg_match( '/^[A-Za-z]{2}$/', (string) ( $raw['country'] ?? '' ) ) ? strtoupper( $raw['country'] ) : '';
		$new['language'] = preg_match( '/^[A-Za-z]{2}$/', (string) ( $raw['language'] ?? '' ) ) ? strtolower( $raw['language'] ) : '';
		$new['months']   = 12 === (int) ( $raw['months'] ?? 24 ) ? 12 : 24;
		$new['min']      = max( 1, min( 10000, (int) ( $raw['min'] ?? 3 ) ) );
		$new['schedule'] = in_array( $raw['schedule'] ?? '', array( 'weekly', 'monthly', 'off' ), true ) ? $raw['schedule'] : 'monthly';
		$new['ai']       = empty( $raw['ai'] ) ? 0 : 1;
		if ( ! $new['accepted'] && ! empty( $raw['accept'] ) ) {
			$new['accepted'] = time();
		}

		$ticked = array_map( 'strval', (array) ( $raw['rivals'] ?? array() ) );
		foreach ( array_intersect( self::rival_sites(), array_map( 'strval', (array) ( $raw['rivals_shown'] ?? array() ) ) ) as $domain ) {
			$new['rivals'][ $domain ] = array( 'on' => in_array( $domain, $ticked, true ) ? 1 : 0 ) + self::rival( $domain, $new['rivals'] );
		}

		$wiped = false;
		if ( ! TWTAEO_Key_Resolver::is_protected( 'youtube' ) ) {
			$key = is_string( $raw['key'] ?? null ) ? sanitize_text_field( $raw['key'] ) : '';
			$all = (array) get_option( 'twtaeo_settings', array() );
			if ( '' !== $key && ! $new['accepted'] ) {
				$problems[] = __( 'The API key was not saved. Accept YouTube\'s terms first, then enter it again.', 'twt-aeo-ultimate' );
			} elseif ( '' !== $key ) {
				$all['api_youtube'] = TWTAEO_Crypt::encrypt( $key );
				update_option( 'twtaeo_settings', $all );
				$ok = TWTAEO_YouTube_API::test();
				if ( is_wp_error( $ok ) ) {
					$problems[] = $ok->get_error_message();
				}
			} elseif ( ! empty( $raw['remove_key'] ) ) {
				unset( $all['api_youtube'] );
				update_option( 'twtaeo_settings', $all );
				$wiped = true;
			}
		}

		foreach ( array( 'channels', 'exclude' ) as $field ) {
			$new[ $field ] = array();
			foreach ( $lines( $raw[ $field ] ?? '', self::MAX_CHANNELS ) as $typed ) {
				$id = self::resolve_channel( $typed, $old );
				if ( is_wp_error( $id ) ) {
					$problems[] = $typed . ': ' . $id->get_error_message();
				} else {
					$new[ $field ][ $id ] = $typed;
				}
			}
		}

		update_option( self::SETTINGS, $new, false );
		if ( $wiped ) {
			self::purge_all();
		}
		return $problems;
	}

	/** @return string|WP_Error Channel ID for an ID, an @handle or a channel link. */
	private static function resolve_channel( $typed, array $old ) {
		$known = array_search( $typed, $old['channels'] + $old['exclude'], true );
		if ( false !== $known ) {
			return (string) $known;
		}
		if ( preg_match( '~(?:^|/channel/)(UC[A-Za-z0-9_-]{22})(?:$|[/?#])~', $typed, $m ) ) {
			return $m[1];
		}
		if ( ! preg_match( '~(?:^|youtube\.com/)@([\p{L}\p{N}_.\-]{3,30})~u', $typed, $m ) ) {
			return new WP_Error( 'channel', __( 'enter a channel as @name, or its youtube.com link.', 'twt-aeo-ultimate' ) );
		}
		$id = TWTAEO_YouTube_API::channel_id( '@' . $m[1] );
		return '' === $id ? new WP_Error( 'channel', __( 'YouTube has no channel with that name.', 'twt-aeo-ultimate' ) ) : $id;
	}

	/**
	 * Competitors: the sites AI answers cite instead of this one, and the ones
	 * the owner already decided about. Shared platforms are nobody's own site.
	 * Directories only fill the places no other site needs, and start unticked.
	 *
	 * @return string[] Domains.
	 */
	public static function rival_sites() {
		$found = TWTAEO_Abilities::competitor_citations( array() );
		$sites = array_map( 'strval', array_keys( self::settings( 'rivals' ) ) );
		$cited = array_map( 'strval', wp_list_pluck( $found['most_cited_other_sites'] ?? array(), 'domain' ) );
		foreach ( array_merge( array_filter( $cited, static fn( $d ) => ! self::is_directory( $d ) ), array_filter( $cited, array( __CLASS__, 'is_directory' ) ) ) as $domain ) {
			if ( count( $sites ) >= self::MAX_RIVALS ) {
				break;
			}
			if ( ! TWTAEO_Visibility_Brands::is_shared_host( $domain ) && ! preg_match( '/(?:^|\.)(?:wikipedia\.org|google\.[a-z.]+|[a-z]+\.gov|gov|edu)$/', $domain ) ) {
				$sites[] = $domain;
			}
		}
		return array_values( array_unique( $sites ) );
	}

	public static function is_directory( $domain ) {
		return 1 === preg_match( '/(?:^|\.)(?:' . implode( '|', array_map( 'preg_quote', self::DIRECTORIES ) ) . ')$/i', (string) $domain );
	}

	/** What is known about a competitor's channel: [ on, id, name ]. */
	public static function rival( $domain, array $saved ) {
		return $saved[ $domain ] ?? array(
			'on'   => self::is_directory( $domain ) ? 0 : 1,
			'id'   => null,
			'name' => '',
		);
	}

	// ── Negative keywords ────────────────────────────────────────────────────

	/** Whether a text holds one of the words or phrases, as whole words in any case. */
	public static function has_negative( $text, $words = null ) {
		$text = str_replace( '’', "'", (string) $text );
		foreach ( $words ?? self::settings( 'negative' ) as $word ) {
			$find = preg_replace( '/\s+/u', '\s+', preg_quote( str_replace( '’', "'", $word ), '/' ) );
			// These scripts do not put spaces between words.
			$find = preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u', $word ) ? $find : '(?<![\p{L}\p{N}])' . $find . '(?![\p{L}\p{N}])';
			if ( preg_match( '/' . $find . '/iu', $text ) ) {
				return true;
			}
		}
		return false;
	}

	/** Why a word cannot be a negative keyword, or ''. */
	private static function negative_problem( $word, array $keywords ) {
		if ( mb_strlen( $word ) < 2 || ! preg_match( '/[\p{L}\p{N}]/u', $word ) ) {
			return __( 'Enter a negative keyword of at least two characters.', 'twt-aeo-ultimate' );
		}
		foreach ( $keywords as $keyword ) {
			if ( self::has_negative( $keyword, array( $word ) ) ) {
				/* translators: 1: the negative keyword, 2: one of the owner's search keywords. */
				return sprintf( __( '"%1$s" was not added as a negative keyword: it is part of your keyword "%2$s", so it would leave out what you search for.', 'twt-aeo-ultimate' ), $word, $keyword );
			}
		}
		return '';
	}

	/**
	 * Add a negative keyword from a question. That question is dismissed, and so
	 * is every other new one that holds the word, unless the owner worked on it.
	 *
	 * @return array|WP_Error { word, ids: dismissed questions, videos: IDs taken off the list to check }
	 */
	public static function add_negative( $row, $word ) {
		$settings = self::settings();
		$word     = mb_substr( trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( $word ) ) ), 0, 100 );
		$problem  = self::negative_problem( $word, $settings['keywords'] );
		if ( '' !== $problem ) {
			return new WP_Error( 'twtaeo_yt_negative', $problem );
		}
		if ( ! in_array( self::lower( $word ), array_map( array( __CLASS__, 'lower' ), $settings['negative'] ), true ) ) {
			if ( count( $settings['negative'] ) >= self::MAX_NEGATIVE ) {
				/* translators: %d: maximum number of negative keywords. */
				return new WP_Error( 'twtaeo_yt_negative', sprintf( __( 'You already have %d negative keywords, the most allowed. Remove some in Settings first.', 'twt-aeo-ultimate' ), self::MAX_NEGATIVE ) );
			}
			$settings['negative'][] = $word;
			update_option( self::SETTINGS, $settings, false );
		}
		$ids = array( (int) $row->id );
		foreach ( self::questions( 'open', 1000 ) as $other ) {
			if ( ! $other->briefed && ! $other->draft && ! $other->draft_id && self::has_negative( $other->question, array( $word ) ) ) {
				$ids[] = (int) $other->id;
			}
		}
		$ids = array_values( array_unique( $ids ) );
		foreach ( $ids as $id ) {
			self::set_status( $id, 'dismissed' );
		}
		$videos = array();
		foreach ( self::watch() as $id => $item ) {
			if ( self::has_negative( $item['title'], array( $word ) ) ) {
				self::close_watch( $id );
				$videos[] = (string) $id;
			}
		}
		return array(
			'word'   => $word,
			'ids'    => $ids,
			'videos' => $videos,
		);
	}

	/** The YouTube channel a site links to from its home page: an ID or an @handle, or ''. */
	public static function channel_link( $html ) {
		return preg_match( '~youtube\.com\\\\?/(?:channel\\\\?/(UC[A-Za-z0-9_-]{22})|(@[\p{L}\p{N}_.\-]{3,30}))~u', (string) $html, $m ) ? ( $m[2] ?? $m[1] ) : '';
	}

	/** Up to five keywords from what the plugin already knows about the business. */
	public static function suggest_keywords() {
		$out  = array();
		$lp   = class_exists( 'TWTAEO_Local_Pack' ) ? (array) TWTAEO_Local_Pack::get_settings() : array();
		$type = preg_replace( '/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', (string) ( $lp['business_type'] ?? '' ) );
		$type = trim( preg_replace( '/\b(?:Local|Business|Organization|Store)\b/', '', $type ) );
		foreach ( TWTAEO_Visibility_Inputs::services() as $service ) {
			$out[] = $service['label'];
			if ( count( $out ) >= 4 ) {
				break;
			}
		}
		if ( '' !== $type ) {
			/* translators: %s: a trade, such as "Plumber". A YouTube search. */
			array_unshift( $out, sprintf( __( '%s problems', 'twt-aeo-ultimate' ), $type ) );
		}
		foreach ( (array) TWTAEO_Visibility_Store::load_questions() as $q ) {
			if ( 'custom' === ( $q['source'] ?? '' ) && ! empty( $q['enabled'] ) ) {
				$out[] = $q['text'];
			}
		}
		$out = array_map( static fn( $k ) => mb_substr( sanitize_text_field( $k ), 0, 100 ), $out );
		return array_slice( array_values( array_unique( array_filter( $out, 'strlen' ) ) ), 0, 5 );
	}

	/** Whether the AI step can run: switched on, and a provider to run it. */
	public static function ai_ready() {
		return self::settings( 'ai' ) && self::has_provider();
	}

	public static function has_provider() {
		$provider = TWTAEO_AI_Client::enrich_provider();
		return '' !== TWTAEO_Key_Resolver::get( $provider )
			|| ( in_array( $provider, array( 'claude', 'openai' ), true ) && TWTAEO_Key_Resolver::ai_client_available() );
	}

	/** What is missing before a run can start, or ''. */
	public static function missing() {
		if ( ! self::settings( 'accepted' ) ) {
			return __( 'Accept YouTube\'s terms in Settings first.', 'twt-aeo-ultimate' );
		}
		if ( '' === TWTAEO_Key_Resolver::get( 'youtube' ) ) {
			return __( 'Add your YouTube Data API key in Settings first.', 'twt-aeo-ultimate' );
		}
		if ( ! self::settings( 'keywords' ) && ! self::settings( 'channels' ) ) {
			return __( 'Add at least one keyword or channel in Settings first.', 'twt-aeo-ultimate' );
		}
		return '';
	}

	public static function privacy_text() {
		if ( ! self::is_active() || ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'AEO Ultimate: ' . __( 'YouTube questions', 'twt-aeo-ultimate' ),
			wp_kses_post(
				'<p>' . sprintf(
					/* translators: 1: YouTube Terms of Service link, 2: Google Privacy Policy link. */
					__( 'We use YouTube API Services to read public comments under public videos, so we can learn which questions people ask. We do not collect the names or profiles of the people who wrote them and we do not publish their comments. We delete the comments once we have summed them up, and within 30 days at the latest. YouTube\'s terms are at %1$s and Google\'s privacy policy is at %2$s.', 'twt-aeo-ultimate' ),
					'<a href="https://www.youtube.com/t/terms">https://www.youtube.com/t/terms</a>',
					'<a href="https://policies.google.com/privacy">https://policies.google.com/privacy</a>'
				) . '</p>'
			)
		);
	}

	// ── Tables ───────────────────────────────────────────────────────────────

	/** @param string $name comments, videos or questions. */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'twtaeo_yt_' . $name;
	}

	public static function installed() {
		return get_option( self::OPTION_DB ) === self::DB_VERSION;
	}

	public static function maybe_create_tables() {
		if ( self::installed() ) {
			return;
		}
		global $wpdb;
		if ( '1' === get_option( self::OPTION_DB ) ) { // A 2.42.0 test version, which kept the comments and their IDs.
			self::wipe_comments();
			$wpdb->query( 'ALTER TABLE ' . self::table( 'questions' ) . ' DROP COLUMN evidence' ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own table.
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset   = $wpdb->get_charset_collate();
		$comments  = self::table( 'comments' );
		$videos    = self::table( 'videos' );
		$questions = self::table( 'questions' );
		dbDelta(
			"CREATE TABLE {$comments} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  comment_id varchar(120) NOT NULL DEFAULT '',
  thread_id varchar(120) NOT NULL DEFAULT '',
  video_id varchar(20) NOT NULL DEFAULT '',
  run_id int(10) unsigned NOT NULL DEFAULT 0,
  pos int(10) unsigned NOT NULL DEFAULT 0,
  body text NOT NULL,
  likes int(10) unsigned NOT NULL DEFAULT 0,
  replies int(10) unsigned NOT NULL DEFAULT 0,
  published datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  fetched datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY comment_id (comment_id),
  KEY thread_id (thread_id),
  KEY video_id (video_id),
  KEY fetched (fetched)
) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$videos} (
  video_id varchar(20) NOT NULL DEFAULT '',
  title varchar(255) NOT NULL DEFAULT '',
  about varchar(500) NOT NULL DEFAULT '',
  comments int(10) unsigned NOT NULL DEFAULT 0,
  fetched datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (video_id),
  KEY fetched (fetched)
) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$questions} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id int(10) unsigned NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'open',
  question varchar(300) NOT NULL DEFAULT '',
  kind varchar(10) NOT NULL DEFAULT 'question',
  details longtext NOT NULL,
  comments int(10) unsigned NOT NULL DEFAULT 0,
  videos int(10) unsigned NOT NULL DEFAULT 0,
  seen datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  coverage varchar(10) NOT NULL DEFAULT '',
  page_id bigint(20) unsigned NOT NULL DEFAULT 0,
  briefed tinyint(1) unsigned NOT NULL DEFAULT 0,
  draft longtext NOT NULL,
  draft_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY status (status)
) {$charset};"
		);
		update_option( self::OPTION_DB, self::DB_VERSION );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- our own tables, named from $wpdb->prefix and fixed strings; every value goes through prepare(), insert(), update() or an int cast.

	// ── Reading ──────────────────────────────────────────────────────────────

	/** Views of the question list and the rows each one holds. */
	private static function where( $view ) {
		$views = array(
			'open'      => "status = 'open'",
			'tracked'   => "status = 'tracked'",
			'briefs'    => "briefed = 1 AND status <> 'dismissed'",
			'dismissed' => "status = 'dismissed'",
		);
		return $views[ $view ] ?? $views['open'];
	}

	/** Questions, the ones most comments and videos raise first. */
	public static function questions( $view = 'open', $limit = 100 ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return array();
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table( 'questions' ) . ' WHERE ' . self::where( $view ) . ' ORDER BY comments DESC, videos DESC, id ASC LIMIT ' . (int) $limit );
		return array_map( array( __CLASS__, 'unpack' ), (array) $rows );
	}

	public static function count( $view = 'open' ) {
		global $wpdb;
		return self::installed() ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table( 'questions' ) . ' WHERE ' . self::where( $view ) ) : 0;
	}

	public static function get( $id ) {
		global $wpdb;
		$row = self::installed() ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'questions' ) . ' WHERE id = %d', $id ) ) : null;
		return $row ? self::unpack( $row ) : null;
	}

	private static function unpack( $row ) {
		$details      = json_decode( $row->details, true );
		$row->details = array_merge( array_fill_keys( array( 'variants', 'symptoms', 'causes', 'gaps', 'disputes', 'cited', 'checked' ), array() ) + array( 'idea' => '' ), is_array( $details ) ? $details : array() );
		$row->draft   = json_decode( $row->draft, true ) ?: array();
		return $row;
	}

	private static function update( $id, array $fields ) {
		global $wpdb;
		self::$tracked = null;
		$wpdb->update( self::table( 'questions' ), $fields, array( 'id' => (int) $id ) );
	}

	/** Nothing older than this may be shown or kept. */
	private static function cutoff( $days = self::KEEP_DAYS ) {
		return gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
	}

	/** Comments (with their video's title) by comment ID, in YouTube's order. */
	public static function comments_by_id( array $ids, $limit = 200 ) {
		global $wpdb;
		$ids = array_slice( array_map( 'strval', $ids ), 0, 1000 );
		if ( ! $ids || ! self::installed() ) {
			return array();
		}
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.*, v.title FROM ' . self::table( 'comments' ) . ' c LEFT JOIN ' . self::table( 'videos' ) . ' v ON v.video_id = c.video_id
				WHERE c.fetched > %s AND c.comment_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%s' ) ) . ' ) ORDER BY c.pos ASC, c.id ASC LIMIT %d',
				array_merge( array( self::cutoff() ), $ids, array( $limit ) )
			)
		);
	}

	/** The raw list: comments that ask something, by video, in YouTube's order. */
	public static function raw_comments( $limit = 200, $offset = 0 ) {
		global $wpdb;
		return self::installed() ? (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.*, v.title FROM ' . self::table( 'comments' ) . ' c LEFT JOIN ' . self::table( 'videos' ) . ' v ON v.video_id = c.video_id
				WHERE c.fetched > %s AND c.thread_id = c.comment_id ORDER BY v.title ASC, c.video_id ASC, c.pos ASC LIMIT %d OFFSET %d',
				self::cutoff(),
				$limit,
				$offset
			)
		) : array();
	}

	public static function count_raw() {
		global $wpdb;
		return self::installed() ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table( 'comments' ) . ' WHERE fetched > %s AND thread_id = comment_id', self::cutoff() ) ) : 0;
	}

	/** Reply texts of one thread, longest first: an answer is rarely the short one. */
	private static function reply_texts( $thread_id, $limit ) {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( 'SELECT body FROM ' . self::table( 'comments' ) . ' WHERE thread_id = %s AND comment_id <> thread_id ORDER BY CHAR_LENGTH(body) DESC LIMIT %d', $thread_id, $limit ) );
	}

	/** Every stored text behind a question, replies included, for the copy check. */
	public static function evidence_texts( array $comment_ids ) {
		global $wpdb;
		$comment_ids = array_slice( array_map( 'strval', $comment_ids ), 0, 1000 );
		return $comment_ids ? $wpdb->get_col( $wpdb->prepare( 'SELECT body FROM ' . self::table( 'comments' ) . ' WHERE thread_id IN ( ' . implode( ', ', array_fill( 0, count( $comment_ids ), '%s' ) ) . ' )', $comment_ids ) ) : array();
	}

	// ── Videos worth checking ────────────────────────────────────────────────

	/**
	 * Videos whose transcript the owner is asked to paste, best first. This is
	 * the one place a video's ID and title outlive a run: four weeks at most.
	 *
	 * @return array[] [ title, cited, questions (IDs), status, added ] by video ID.
	 */
	public static function watch() {
		$out = array();
		foreach ( (array) get_option( self::WATCH, array() ) as $id => $item ) {
			if ( 'open' !== $item['status'] || $item['added'] <= time() - self::COUNT_DAYS * DAY_IN_SECONDS ) {
				continue;
			}
			$item['questions'] = array_values( array_filter( $item['questions'], array( __CLASS__, 'get' ) ) );
			if ( $item['questions'] ) {
				$out[ $id ] = $item;
			}
		}
		return $out;
	}

	/** This run's best videos to check replace the last run's: cited by AI first, then most disputed. */
	private static function add_watch( array $found ) {
		$list = array_filter( (array) get_option( self::WATCH, array() ), static fn( $item ) => 'open' !== $item['status'] ); // Checked or not wanted: not listed again.
		uasort( $found, static fn( $a, $b ) => array( (bool) $b['cited'], $b['points'] ) <=> array( (bool) $a['cited'], $a['points'] ) );
		foreach ( $found as $id => $item ) {
			if ( ! isset( $list[ $id ] ) && count( wp_list_filter( $list, array( 'status' => 'open' ) ) ) < self::MAX_WATCH ) {
				unset( $item['points'] );
				$list[ $id ] = $item + array(
					'status' => 'open',
					'added'  => time(),
				);
			}
		}
		update_option( self::WATCH, $list, false );
	}

	/** Checked or not wanted: only the ID stays, so the next run does not list it again. */
	public static function close_watch( $video_id ) {
		$list = (array) get_option( self::WATCH, array() );
		if ( isset( $list[ $video_id ] ) ) {
			$list[ $video_id ] = array(
				'title'     => '',
				'cited'     => array(),
				'questions' => array(),
				'status'    => 'done',
				'added'     => $list[ $video_id ]['added'],
			);
			update_option( self::WATCH, $list, false );
		}
	}

	/** Questions a new run must not replace: the owner checked a video for them. */
	private static function kept_ids() {
		global $wpdb;
		$ids = $wpdb->get_col( 'SELECT id FROM ' . self::table( 'questions' ) . " WHERE details LIKE '%\"checked\":[{%'" );
		return implode( ',', array_unique( array_map( 'intval', array_merge( array( 0 ), $ids ) ) ) );
	}

	/** A pasted transcript or caption file as plain text, without times and numbering. */
	public static function clean_transcript( $text ) {
		$out = array();
		foreach ( preg_split( '/\R/u', wp_strip_all_tags( $text ) ) as $line ) {
			$line = trim( $line );
			$line = trim( preg_replace( '/^[\[(]?\d{1,2}(?::\d{2}){1,2}(?:[.,]\d+)?[\])]?(?=\s|$)/', '', $line ) );
			if ( '' === $line || false !== strpos( $line, '-->' ) || preg_match( '/^(?:\d+|WEBVTT.*|(?:Kind|Language): .*|https?:\S+|(?:\d+ (?:hours?|minutes?|seconds?)(?:, )?)+)$/', $line ) ) {
				continue;
			}
			$out[] = $line;
		}
		return implode( ' ', $out );
	}

	/**
	 * Check what commenters said about a video against its transcript, which
	 * the owner copied from YouTube. The transcript is not saved.
	 *
	 * @return array|WP_Error { question: ID to show, cut: whether only its first part was read }
	 */
	public static function check_video( $video_id, $text ) {
		$item = self::watch()[ $video_id ] ?? null;
		if ( ! $item ) {
			return new WP_Error( 'twtaeo_yt_gone', __( 'This video is no longer in the list. Reload the page.', 'twt-aeo-ultimate' ) );
		}
		if ( ! self::has_provider() ) {
			return new WP_Error( 'no_ai', __( 'Needs an AI provider key, which you add under AEO Ultimate, Settings.', 'twt-aeo-ultimate' ) );
		}
		// The Chrome extension puts the video's address on top.
		if ( preg_match( '~https?://\S*youtu\S+~', substr( $text, 0, 500 ), $m ) ) {
			$from = self::video_id( $m[0] );
			if ( '' !== $from && $from !== $video_id ) {
				return new WP_Error( 'twtaeo_yt_other', __( 'This transcript is from another video. Open the video on this card and copy that one.', 'twt-aeo-ultimate' ) );
			}
		}
		$text = self::clean_transcript( $text );
		if ( mb_strlen( $text ) < 200 ) {
			return new WP_Error( 'twtaeo_yt_short', __( 'That is too short for a transcript. On YouTube, open the description, click "Show transcript" and copy all of it.', 'twt-aeo-ultimate' ) );
		}
		$cut    = mb_strlen( $text ) > self::MAX_SCRIPT;
		$text   = mb_substr( $text, 0, self::MAX_SCRIPT );
		$points = array();
		foreach ( array_slice( $item['questions'], 0, 8 ) as $id ) {
			$row    = self::get( $id );
			$claims = array();
			foreach ( array(
				'gaps'     => 'gap',
				'disputes' => 'dispute',
			) as $field => $type ) {
				foreach ( $row->details[ $field ] as $line ) {
					$claims[] = array(
						'type' => $type,
						'text' => $line,
					);
				}
			}
			$points[ $id ] = array(
				'question' => $row->question,
				'claims'   => $claims,
			);
		}
		$found = TWTAEO_YouTube_AI::transcript( $item['title'], $text, $points );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$own = static fn( $line ) => '' === $line || '' === self::copied( $line, array( $text ) );
		foreach ( $found as $id => $check ) {
			$check['says']    = $own( $check['says'] ) ? $check['says'] : '';
			$check['missing'] = array_values( array_filter( $check['missing'], $own ) );
			foreach ( $check['claims'] as $n => $claim ) {
				$check['claims'][ $n ]['note'] = $own( $claim['note'] ) ? $claim['note'] : '';
			}
			$row = self::get( $id );
			if ( $row ) {
				$row->details['checked'] = array_slice( array_merge( array( $check ), $row->details['checked'] ), 0, 3 );
				self::update( $id, array( 'details' => wp_json_encode( $row->details ) ) );
			}
		}
		self::close_watch( $video_id );
		return array(
			'question' => (int) key( $found ),
			'cut'      => $cut,
		);
	}

	// ── Deleting ─────────────────────────────────────────────────────────────

	/** Delete the comments and what identifies their videos. */
	private static function wipe_comments() {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . self::table( 'comments' ) );
		$wpdb->query( 'DELETE FROM ' . self::table( 'videos' ) );
		delete_option( self::TOPICS );
	}

	/** Delete everything from YouTube whose time is up. */
	public static function purge_old() {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		$cutoff = self::cutoff();
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'comments' ) . ' WHERE fetched <= %s', $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'videos' ) . ' WHERE fetched <= %s', $cutoff ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'questions' ) . ' SET comments = 0, videos = 0 WHERE seen <= %s', self::cutoff( self::COUNT_DAYS ) ) );
		$watch = (array) get_option( self::WATCH, array() );
		$fresh = array_filter( $watch, static fn( $item ) => $item['added'] > time() - self::COUNT_DAYS * DAY_IN_SECONDS );
		if ( count( $fresh ) < count( $watch ) ) {
			update_option( self::WATCH, $fresh, false );
		}
		if ( ! self::count_raw() ) {
			delete_option( self::TOPICS ); // From a run that stopped halfway.
		}
	}

	/** Delete everything that came from YouTube, and stop the run. */
	public static function purge_all() {
		global $wpdb;
		wp_clear_scheduled_hook( self::HOOK_BATCH );
		delete_option( self::STATE );
		delete_option( self::TOPICS );
		delete_option( self::LOCK );
		delete_option( self::WATCH );
		if ( self::installed() ) {
			self::wipe_comments();
			$table = self::table( 'questions' );
			$wpdb->query( "DELETE FROM {$table} WHERE status = 'open' AND briefed = 0 AND draft = '' AND draft_id = 0 AND id NOT IN ( " . self::kept_ids() . ' )' );
			$wpdb->query( "UPDATE {$table} SET comments = 0, videos = 0" );
		}
	}

	/** Delete one video's comments and never read it again. */
	public static function purge_video( $video_id ) {
		global $wpdb;
		if ( ! TWTAEO_YouTube_API::is_video_id( $video_id ) || ! self::installed() ) {
			return;
		}
		$settings            = self::settings();
		$settings['blocked'] = array_slice( array_values( array_unique( array_merge( array( $video_id ), $settings['blocked'] ) ) ), 0, 500 );
		update_option( self::SETTINGS, $settings, false );

		$wpdb->delete( self::table( 'comments' ), array( 'video_id' => $video_id ) );
		$wpdb->delete( self::table( 'videos' ), array( 'video_id' => $video_id ) );
		self::close_watch( $video_id );
	}

	// ── Schedule ─────────────────────────────────────────────────────────────

	/** Put back what is missing: after an upgrade, a reactivation or a killed batch. */
	public static function keep_scheduled() {
		if ( wp_doing_ajax() || ( ! self::is_active() && ! self::installed() ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK_DAILY );
		}
		if ( self::is_active() ) {
			self::maybe_create_tables();
			$state = self::state();
			if ( in_array( $state['status'], array( 'running', 'waiting' ), true ) && ! wp_next_scheduled( self::HOOK_BATCH ) ) {
				self::schedule_batch( $state );
			}
		}
	}

	public static function run_daily() {
		self::purge_old();
		if ( ! self::is_active() || self::missing() ) {
			return;
		}
		$days  = array(
			'weekly'  => 7,
			'monthly' => 27, // Before the last run's counts are due for deletion.
		)[ self::settings( 'schedule' ) ] ?? 0;
		$state = self::state();
		// The first run is the owner's: nothing is spent before they press the button.
		if ( $days && $state['started'] && ! in_array( $state['status'], array( 'running', 'waiting' ), true ) && time() - $state['started'] > $days * DAY_IN_SECONDS - HOUR_IN_SECONDS ) {
			self::start();
		}
	}

	private static function schedule_batch( array $state ) {
		if ( ! wp_next_scheduled( self::HOOK_BATCH ) ) {
			wp_schedule_single_event( 'waiting' === $state['status'] ? max( time() + 60, (int) $state['resume'] ) : time() + 5, self::HOOK_BATCH );
		}
	}

	public static function run_scheduled() {
		self::run_batch( 40 );
	}

	/** Deactivation: nothing would purge the comments any more, so they go now. */
	public static function stop() {
		wp_clear_scheduled_hook( self::HOOK_DAILY );
		self::purge_all();
	}

	// ── The run ──────────────────────────────────────────────────────────────

	public static function state() {
		$state = get_option( self::STATE, array() );
		return array_merge(
			array(
				'run'      => 0,
				'status'   => '',       // '' | running | waiting (quota) | done | error
				'stage'    => 'rivals', // rivals, search, videos, pick, comments, analyze, merge
				'pos'      => 0,        // Within the stage.
				'jobs'     => array(),  // Searches to make.
				'found'    => array(),  // Video IDs per search.
				'cited'    => array(),  // Videos AI answers link to: ID => engines.
				'videos'   => array(),  // The videos that are read.
				'threads'  => array(),  // Busy threads still to read in full.
				'read'     => 0,
				'asking'   => 0,
				'analyzed' => 0,
				'dropped'  => 0,
				'offtopic' => 0,        // Videos left out because they do not fit the business.
				'negative' => 0,        // Videos and comments left out by a negative keyword.
				'fails'    => 0,
				'message'  => '',
				'resume'   => 0,
				'started'  => 0,
				'finished' => 0,
			),
			is_array( $state ) ? $state : array()
		);
	}

	private static function save_state( array $state ) {
		update_option( self::STATE, $state, false );
	}

	/** @return true|WP_Error */
	public static function start() {
		$missing = self::missing();
		if ( '' !== $missing ) {
			return new WP_Error( 'twtaeo_yt_setup', $missing );
		}
		self::maybe_create_tables();
		$state = self::state();
		if ( in_array( $state['status'], array( 'running', 'waiting' ), true ) ) {
			return true;
		}
		$s      = self::settings();
		$common = self::filters();
		$jobs   = array();
		foreach ( $s['keywords'] as $keyword ) {
			$jobs[] = array( 'q' => $keyword ) + $common;
		}
		foreach ( array_keys( $s['channels'] ) as $channel ) {
			$jobs[] = array( 'channelId' => $channel ) + $common;
		}
		$cited = self::cited_videos();
		foreach ( self::own_questions( $cited['questions'] ) as $question ) {
			$jobs[] = array( 'q' => $question ) + $common;
		}
		delete_option( self::STATE );
		delete_option( self::TOPICS );
		$state = array_merge(
			self::state(),
			array(
				'run'     => $state['run'] + 1,
				'status'  => 'running',
				'jobs'    => $jobs,
				'cited'   => $cited['videos'],
				'started' => time(),
			)
		);
		self::save_state( $state );
		self::schedule_batch( $state );
		return true;
	}

	/**
	 * Videos that AI answers linked to in the last three months, newest first.
	 * Some answers only name youtube.com as the source (Gemini puts the video
	 * behind a Google link, which Google's terms do not let software collect).
	 * For those a run searches YouTube for the question instead.
	 *
	 * @return array { videos: ID => engine names, questions: IDs of the questions without an exact video }
	 */
	public static function cited_videos() {
		global $wpdb;
		$none = array(
			'videos'    => array(),
			'questions' => array(),
		);
		if ( ! TWTAEO_Visibility_Store::tables_exist() ) {
			return $none;
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.question_id, c.engine, c.cited_urls FROM ' . TWTAEO_Visibility_Store::checks_table() . ' c INNER JOIN ' . TWTAEO_Visibility_Store::runs_table() . ' r ON r.id = c.run_id
				WHERE r.demo = 0 AND c.checked_at > %s AND c.cited_urls LIKE %s ORDER BY c.checked_at DESC LIMIT 200',
				gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ),
				'%youtu%'
			)
		);
		$out  = array();
		$open = array();
		foreach ( (array) $rows as $row ) {
			foreach ( (array) json_decode( $row->cited_urls, true ) as $url ) {
				$id = self::video_id( (string) $url );
				if ( '' === $id && preg_match( '~^https?://(?:(?:www\.|m\.)?youtube\.com|youtu\.be)/?$~', (string) $url ) ) {
					$open[ $row->question_id ] = true;
				}
				if ( '' !== $id && ( isset( $out[ $id ] ) || count( $out ) < self::MAX_CITED ) ) {
					$out[ $id ][ $row->engine ] = TWTAEO_Visibility_Types::ENGINES[ $row->engine ]['label'] ?? $row->engine;
				}
			}
		}
		return array(
			'videos'    => array_map( 'array_values', $out ),
			'questions' => array_map( 'strval', array_keys( $open ) ),
		);
	}

	/** The video a YouTube address points to, or ''. */
	public static function video_id( $url ) {
		return preg_match( '~^https?://(?:(?:www\.|m\.)?youtube\.com/(?:watch\?(?:[^#]*&)?v=|shorts/|live/|embed/)|youtu\.be/)([A-Za-z0-9_-]{11})(?![A-Za-z0-9_-])~', $url, $m ) ? $m[1] : '';
	}

	/**
	 * Questions to search YouTube for: first those where an answer named YouTube
	 * without saying which video, then the owner's own. Not the ones that came
	 * from here, or a run would feed itself.
	 *
	 * @param string[] $first Question IDs.
	 */
	private static function own_questions( array $first ) {
		$top = array();
		$out = array();
		foreach ( (array) TWTAEO_Visibility_Store::load_questions() as $q ) {
			if ( empty( $q['enabled'] ) || self::is_tracked( $q['text'] ) ) {
				continue;
			}
			if ( in_array( (string) $q['id'], $first, true ) ) {
				$top[] = mb_substr( (string) $q['text'], 0, 100 );
			} elseif ( 'custom' === ( $q['source'] ?? '' ) ) {
				$out[] = mb_substr( (string) $q['text'], 0, 100 );
			}
		}
		return array_slice( array_udiff( array_merge( $top, $out ), self::settings( 'keywords' ), 'strcasecmp' ), 0, self::MAX_OWN );
	}

	/** Go on after an error, from where the run stopped. */
	public static function resume() {
		$state = self::state();
		if ( 'error' === $state['status'] && in_array( $state['stage'], array( 'analyze', 'merge' ), true ) && ! self::count_raw() ) {
			self::start(); // Its comments are gone by now, so it reads them again.
			return;
		}
		if ( 'error' === $state['status'] ) {
			$state['status']  = 'running';
			$state['message'] = '';
			$state['fails']   = 0;
			self::save_state( $state );
			self::schedule_batch( $state );
		}
	}

	/** Work on the run until the time is spent. Each step makes one request at most. */
	public static function run_batch( $seconds ) {
		$state = self::state();
		if ( 'waiting' === $state['status'] && time() >= $state['resume'] ) {
			$state['status'] = 'running';
			self::save_state( $state );
		}
		if ( 'running' !== $state['status'] || ! self::lock() ) {
			if ( in_array( $state['status'], array( 'running', 'waiting' ), true ) && wp_doing_cron() ) {
				self::schedule_batch( $state );
			}
			return $state;
		}
		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			set_time_limit( 180 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- one AI answer can take over 30 seconds.
		}
		$until = microtime( true ) + $seconds;
		$run   = $state['run'];
		try {
			do {
				$ai    = in_array( $state['stage'], array( 'pick', 'analyze', 'merge' ), true );
				$state = self::step( $state );
				wp_cache_delete( self::STATE, 'options' );
				if ( self::state()['run'] !== $run ) {
					self::purge_all(); // Everything was deleted meanwhile, so this step's rows go too.
					return self::state();
				}
				self::save_state( $state );
			} while ( 'running' === $state['status'] && ! $ai && microtime( true ) < $until );
		} finally {
			self::unlock();
		}
		if ( in_array( $state['status'], array( 'running', 'waiting' ), true ) ) {
			self::schedule_batch( $state );
		}
		return $state;
	}

	private static function step( array $state ) {
		$result = call_user_func( array( __CLASS__, 'step_' . $state['stage'] ), $state );
		if ( ! is_wp_error( $result ) ) {
			$result['fails'] = 0;
			return $result;
		}
		if ( 'quota' === $result->get_error_code() ) {
			$state['status']  = 'waiting';
			$state['resume']  = TWTAEO_YouTube_API::quota_reset() + 5 * MINUTE_IN_SECONDS;
			$state['message'] = $result->get_error_message();
			return $state;
		}
		// Once more for a hiccup; after that the owner has to see it.
		if ( ++$state['fails'] > 1 ) {
			$state['status']  = 'error';
			$state['message'] = $result->get_error_message();
		}
		return $state;
	}

	private static function next_stage( array $state, $stage ) {
		$state['stage'] = $stage;
		$state['pos']   = 0;
		return $state;
	}

	private static function finish( array $state, $message = '' ) {
		global $wpdb;
		if ( $state['analyzed'] ) {
			self::wipe_comments(); // The AI's summary is what this site keeps.
		} else {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'comments' ) . ' WHERE run_id <> %d', $state['run'] ) );
		}
		$state['status']   = 'done';
		$state['finished'] = time();
		$state['message']  = $message;
		$state['jobs']     = array();
		$state['found']    = array();
		$state['cited']    = array();
		$state['videos']   = array_fill( 0, count( $state['videos'] ), '' ); // Only the number is shown.
		delete_option( self::TOPICS );
		return $state;
	}

	/** Find one competitor's YouTube channel: through the link on its home page, or by its name. */
	private static function step_rivals( array $state ) {
		$settings = self::settings();
		foreach ( self::rival_sites() as $domain ) {
			$rival = self::rival( $domain, $settings['rivals'] );
			if ( ! $rival['on'] || null !== $rival['id'] ) {
				continue;
			}
			$page          = wp_safe_remote_get(
				'https://' . $domain . '/',
				array(
					'timeout'             => 10,
					'redirection'         => 3,
					'limit_response_size' => 2 * MB_IN_BYTES,
				)
			);
			$link          = is_wp_error( $page ) ? '' : self::channel_link( wp_remote_retrieve_body( $page ) );
			$id            = '@' === substr( $link, 0, 1 ) ? TWTAEO_YouTube_API::channel_id( $link ) : $link;
			if ( is_wp_error( $id ) && 'skip' !== $id->get_error_code() ) {
				return $id;
			}
			$rival['id']   = is_wp_error( $id ) ? '' : $id;
			$rival['name'] = '' === $rival['id'] ? '' : $link;
			if ( '' === $rival['id'] ) {
				$found = TWTAEO_YouTube_API::company_channel( $domain );
				if ( is_wp_error( $found ) && 'skip' !== $found->get_error_code() ) {
					return $found;
				}
				if ( ! is_wp_error( $found ) && $found ) {
					$rival['id']   = $found['id'];
					$rival['name'] = $found['title'];
				}
			}

			$settings['rivals'][ $domain ] = $rival;
			update_option( self::SETTINGS, $settings, false );
			return $state; // One site per step.
		}
		$common = self::filters();
		$have   = array_merge( array_keys( $settings['channels'] ), array_keys( $settings['exclude'] ) );
		foreach ( $settings['rivals'] as $rival ) {
			if ( $rival['on'] && $rival['id'] && ! in_array( $rival['id'], $have, true ) ) {
				$state['jobs'][] = array( 'channelId' => $rival['id'] ) + $common;
				$have[]          = $rival['id'];
			}
		}
		return self::next_stage( $state, 'search' );
	}

	/** What every search has in common. */
	private static function filters() {
		$s = self::settings();
		return array(
			'publishedAfter'    => gmdate( 'Y-m-d\T00:00:00\Z', strtotime( '-' . (int) $s['months'] . ' months' ) ),
			'regionCode'        => $s['country'],
			'relevanceLanguage' => $s['language'],
		);
	}

	private static function step_search( array $state ) {
		if ( $state['pos'] >= count( $state['jobs'] ) ) {
			// What AI cites first, then the best of each search, so no keyword fills the list alone.
			$ids = array();
			for ( $rank = 0; $rank < 50; $rank++ ) {
				foreach ( $state['found'] as $list ) {
					if ( isset( $list[ $rank ] ) ) {
						$ids[ $list[ $rank ] ] = true;
					}
				}
			}
			$ids            = array_map( 'strval', array_keys( $state['cited'] + $ids ) ); // An all-digit ID would come back as a number.
			$state['found'] = array_slice( array_values( array_diff( $ids, self::settings( 'blocked' ) ) ), 0, 250 );
			return self::next_stage( $state, 'videos' );
		}
		$ids = TWTAEO_YouTube_API::search( $state['jobs'][ $state['pos'] ] );
		if ( is_wp_error( $ids ) && 'skip' !== $ids->get_error_code() ) {
			return $ids;
		}
		$state['found'][] = is_wp_error( $ids ) ? array() : $ids;
		++$state['pos'];
		return $state;
	}

	/** Keep the videos with enough comments, up to the limit. With AI, more of them, to pick from. */
	private static function step_videos( array $state ) {
		global $wpdb;
		$max = self::ai_ready() ? self::MAX_CHOICE : self::MAX_VIDEOS;
		$ids = array_slice( $state['found'], $state['pos'], 50 );
		if ( ! $ids || count( $state['videos'] ) >= $max ) {
			$state['found'] = array();
			if ( ! $state['videos'] ) {
				return self::finish( $state, __( 'No videos matched. Try broader keywords, a longer period or a lower minimum number of comments.', 'twt-aeo-ultimate' ) );
			}
			return self::next_stage( $state, 'pick' );
		}
		$videos = TWTAEO_YouTube_API::videos( $ids );
		if ( is_wp_error( $videos ) ) {
			return $videos;
		}
		foreach ( $videos as $video ) {
			if ( count( $state['videos'] ) >= $max ) {
				break;
			}
			$min = isset( $state['cited'][ $video['id'] ] ) ? 1 : self::settings( 'min' );
			if ( $video['comments'] < $min || isset( self::settings( 'exclude' )[ $video['channel'] ] ) ) {
				continue;
			}
			if ( self::has_negative( $video['title'] ) ) {
				++$state['negative'];
				continue;
			}
			$state['videos'][] = $video['id'];
			$wpdb->replace(
				self::table( 'videos' ),
				array(
					'video_id' => $video['id'],
					'title'    => mb_substr( $video['title'], 0, 200 ),
					'about'    => mb_substr( $video['about'], 0, 400 ),
					'comments' => $video['comments'],
					'fetched'  => current_time( 'mysql', true ),
				)
			);
		}
		$state['pos'] += 50;
		return $state;
	}

	/**
	 * Leave out videos that have nothing to do with the business, before any
	 * comment is read. YouTube matches words: "AEO" is also a school official
	 * in Pakistan. Videos that AI answers cite stay in.
	 */
	private static function step_pick( array $state ) {
		global $wpdb;
		$keep = $state['videos'];
		if ( self::ai_ready() ) {
			$rows   = $wpdb->get_results( 'SELECT video_id, title, about FROM ' . self::table( 'videos' ), OBJECT_K );
			$choice = array_intersect_key( $rows, array_flip( array_diff( $state['videos'], array_map( 'strval', array_keys( $state['cited'] ) ) ) ) );
			$fits   = $choice ? TWTAEO_YouTube_AI::pick( array_values( $choice ) ) : array();
			if ( is_wp_error( $fits ) ) {
				return $fits;
			}
			$off               = array_diff( array_map( 'strval', array_keys( $choice ) ), $fits );
			$keep              = array_values( array_diff( $keep, $off ) );
			$state['offtopic'] = count( $off );
		}
		$keep = array_slice( $keep, 0, self::MAX_VIDEOS );
		foreach ( array_diff( $state['videos'], $keep ) as $id ) {
			$wpdb->delete( self::table( 'videos' ), array( 'video_id' => $id ) );
		}
		$state['videos'] = $keep;
		if ( ! $keep ) {
			return self::finish( $state, __( 'None of the videos fit your business. Make the keywords more exact, and write abbreviations out.', 'twt-aeo-ultimate' ) );
		}
		return self::next_stage( $state, 'comments' );
	}

	/** Read one video's top comments, or the full replies of one busy thread. */
	private static function step_comments( array $state ) {
		if ( $state['threads'] ) {
			$thread  = $state['threads'][0];
			$replies = TWTAEO_YouTube_API::replies( $thread['id'] );
			if ( is_wp_error( $replies ) && 'skip' !== $replies->get_error_code() ) {
				return $replies;
			}
			array_shift( $state['threads'] );
			foreach ( is_wp_error( $replies ) ? array() : $replies as $reply ) {
				self::store_comment( $reply, $thread['id'], $thread['video'], $state['run'], $thread['pos'] );
			}
			return $state;
		}
		if ( $state['pos'] >= count( $state['videos'] ) ) {
			if ( ! $state['asking'] ) {
				return self::finish( $state, __( 'None of the comments that were read ask a question. Try other keywords.', 'twt-aeo-ultimate' ) );
			}
			return self::ai_ready() ? self::next_stage( $state, 'analyze' ) : self::finish( $state );
		}
		$video   = $state['videos'][ $state['pos'] ];
		$threads = in_array( $video, self::settings( 'blocked' ), true ) ? array() : TWTAEO_YouTube_API::threads( $video );
		if ( is_wp_error( $threads ) && 'skip' !== $threads->get_error_code() ) {
			return $threads;
		}
		foreach ( is_wp_error( $threads ) ? array() : $threads as $pos => $thread ) {
			++$state['read'];
			if ( ! self::asks_something( $thread['text'] ) ) {
				continue; // Not stored at all.
			}
			if ( self::has_negative( $thread['text'] ) ) {
				++$state['negative'];
				continue;
			}
			++$state['asking'];
			self::store_comment( $thread, $thread['id'], $video, $state['run'], $pos );
			if ( $thread['replies'] > 5 && count( $state['threads'] ) < self::BUSY_THREADS ) {
				$state['threads'][] = array(
					'id'    => $thread['id'],
					'video' => $video,
					'pos'   => $pos,
				);
				continue;
			}
			foreach ( $thread['inline'] as $reply ) {
				self::store_comment( $reply, $thread['id'], $video, $state['run'], $pos );
			}
		}
		++$state['pos'];
		return $state;
	}

	private static function store_comment( array $comment, $thread_id, $video_id, $run, $pos ) {
		global $wpdb;
		if ( '' === $comment['id'] || '' === $comment['text'] ) {
			return;
		}
		$published = strtotime( $comment['published'] );
		$wpdb->replace(
			self::table( 'comments' ),
			array(
				'comment_id' => $comment['id'],
				'thread_id'  => $thread_id,
				'video_id'   => $video_id,
				'run_id'     => $run,
				'pos'        => $pos,
				'body'       => $comment['text'],
				'likes'      => $comment['likes'],
				'replies'    => $comment['replies'] ?? 0,
				'published'  => $published ? gmdate( 'Y-m-d H:i:s', $published ) : '1970-01-01 00:00:00',
				'fetched'    => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * The free first pass: does a comment ask something, describe a
	 * problem or say that the video is wrong or incomplete?
	 * It only has to drop the "great video" crowd; the AI sorts out the rest.
	 */
	public static function asks_something( $text ) {
		$words = preg_match_all( '/[\p{L}\p{N}]+/u', $text );
		if ( preg_match( '/[?？؟]/u', $text ) ) {
			return $words >= 3 || preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}]{5}/u', $text );
		}
		if ( $words < 5 ) {
			return false;
		}
		if ( 'en' !== self::settings( 'language' ) && '' !== self::settings( 'language' ) ) {
			return $words >= 12; // No word list for this language: longer comments may describe a problem.
		}
		return 1 === preg_match(
			'/^(?:so |but |and |ok |hi |hey |hello )?(?:how|why|what|when|where|which|who|can|could|should|is|are|does|do|did|will|would|any(?:one|body)?)\b'
			. '|\b(?:(?:not|isn\'?t|wasn\'?t|in)\s?(?:correct|accurate|right|true)|wrong|misleading|bad advice|disagree|contrary to|you (?:forgot|missed|skipped)|left out|leaves out|did(?:n\'?t| not) (?:mention|cover|explain|say)|should(?:\'?ve| have) (?:mentioned|covered|said)|never do (?:this|that)|don\'?t do (?:this|that)|(?:the )?(?:correct|right|proper) way)\b'
			. '|\b(?:any ?(?:one|body) (?:know|else|have|had|tried)|any (?:idea|ideas|advice|suggestions?|tips|help|thoughts)|how (?:do|does|can|would|should|much|long|often|many) |why (?:do|does|is|are|would|did) |what (?:if|about|do|does|is|are|causes?|would|should) |i wonder|wondering|not sure (?:if|how|what|why)|can\'?t (?:figure|find|get)|help me|please help|need help|having (?:trouble|issues?|problems?)|(?:my|mine|ours?)\b.{0,60}\b(?:won\'?t|doesn\'?t|don\'?t|isn\'?t|stopped|keeps?|fail(?:s|ed|ing)?|broke|broken|leak(?:s|ed|ing)?|stuck|noise|smell|error)|(?:problem|issue|trouble) (?:is|with)|same (?:problem|issue))\b/iu',
			str_replace( '’', "'", $text )
		);
	}

	private static function step_analyze( array $state ) {
		global $wpdb;
		$limit = min( self::AI_BATCH, self::MAX_ANALYZED - $state['pos'] );
		// By position in each video's list, so every video's top comments come first.
		$rows = $limit > 0 ? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'comments' ) . ' WHERE run_id = %d AND thread_id = comment_id ORDER BY pos ASC, video_id ASC LIMIT %d OFFSET %d', $state['run'], $limit, $state['pos'] ) ) : array();
		if ( ! $rows ) {
			return self::next_stage( $state, 'merge' );
		}
		foreach ( $rows as $row ) {
			$row->answers = self::reply_texts( $row->comment_id, 2 );
		}
		$topics = TWTAEO_YouTube_AI::topics( $rows, $wpdb->get_results( 'SELECT video_id, title, about FROM ' . self::table( 'videos' ), OBJECT_K ) );
		if ( is_wp_error( $topics ) ) {
			return $topics;
		}
		update_option( self::TOPICS, array_merge( (array) get_option( self::TOPICS, array() ), $topics ), false );
		$state['pos']      += count( $rows );
		$state['analyzed'] += count( $rows );
		return $state;
	}

	/** Merge the topics of all batches, match them to questions the owner already handled, and save. */
	private static function step_merge( array $state ) {
		global $wpdb;
		$topics = (array) get_option( self::TOPICS, array() );
		usort( $topics, static fn( $a, $b ) => count( $b['comments'] ) <=> count( $a['comments'] ) );
		$topics = array_slice( $topics, 0, self::MAX_TOPICS );
		$table  = self::table( 'questions' );
		$known  = $wpdb->get_results( "SELECT id, question FROM {$table} WHERE status <> 'open' OR briefed = 1 OR draft <> '' OR draft_id > 0 OR id IN ( " . self::kept_ids() . ' ) ORDER BY id DESC LIMIT 100', OBJECT_K );
		$titles = $wpdb->get_results( 'SELECT video_id, title FROM ' . self::table( 'videos' ), OBJECT_K );
		$watch  = array();
		$note   = static function ( $id, array $rows, array $said ) use ( &$watch, $titles, $state ) {
			$points = count( $said['gaps'] ) + 2 * count( $said['disputes'] );
			foreach ( array_unique( wp_list_pluck( $rows, 'video_id' ) ) as $video ) {
				$cited = $state['cited'][ $video ] ?? array();
				if ( ( $points || $cited ) && isset( $titles[ $video ] ) ) {
					$watch[ $video ]['title']       = $titles[ $video ]->title;
					$watch[ $video ]['cited']       = $cited;
					$watch[ $video ]['points']      = $points + ( $watch[ $video ]['points'] ?? 0 );
					$watch[ $video ]['questions'][] = (int) $id;
				}
			}
		};

		// Shared words only suggest pages. Which one is about the question, if any, is for the AI to say.
		$pages = array();
		foreach ( $topics as $i => $topic ) {
			$pages[ $i ] = self::page_choice( $topic['question'] );
		}
		$groups = $topics ? TWTAEO_YouTube_AI::merge( $topics, wp_list_pluck( $known, 'question' ), $pages ) : array();
		if ( is_wp_error( $groups ) ) {
			return $groups;
		}

		$now = current_time( 'mysql', true );
		foreach ( $groups as $group ) {
			$members = array_intersect_key( $topics, array_flip( $group['members'] ) );
			$ids     = array_values( array_unique( array_merge( ...array_values( wp_list_pluck( $members, 'comments' ) ) ) ) );
			$rows    = self::comments_by_id( $ids, 1000 );
			if ( ! $rows ) {
				continue; // Its video was deleted while the run went on.
			}
			$fresh = array(
				'run_id'   => $state['run'],
				'comments' => count( $rows ),
				'videos'   => count( array_unique( wp_list_pluck( $rows, 'video_id' ) ) ),
				'seen'     => $now,
			);
			// The AI is told to use its own words. This makes sure of it.
			$texts = array_merge( self::evidence_texts( $ids ), $wpdb->get_col( 'SELECT about FROM ' . self::table( 'videos' ) ) );
			$own   = static fn( $text ) => '' !== $text && '' === self::copied( $text, $texts );
			$pick  = static function ( $field ) use ( $members, $own ) {
				$all = array_merge( ...array_values( wp_list_pluck( $members, $field ) ) );
				return array_slice( array_values( array_filter( array_unique( $all ), $own ) ), 0, 6 );
			};
			$cited = array_merge( array(), ...array_values( array_intersect_key( $state['cited'], array_flip( wp_list_pluck( $rows, 'video_id' ) ) ) ) );
			$said  = array(
				'gaps'     => $pick( 'gaps' ),
				'disputes' => $pick( 'disputes' ),
				'cited'    => array_values( array_unique( $cited ) ),
			);
			$page  = array(
				'coverage' => 'none',
				'page_id'  => $group['page'],
			);
			foreach ( $group['page'] ? $group['members'] : array() as $i ) {
				$share = $pages[ $i ][ $group['page'] ]['matched'] ?? 0;
				if ( 'covered' !== $page['coverage'] ) {
					$page['coverage'] = $share >= 0.8 ? 'covered' : 'partly';
				}
			}
			if ( isset( $known[ $group['known'] ] ) ) {
				$details = self::get( $group['known'] )->details;
				foreach ( $said as $field => $list ) {
					$details[ $field ] = array_slice( array_values( array_unique( array_merge( $list, $details[ $field ] ) ) ), 0, 6 );
				}
				self::update( $group['known'], $fresh + $page + array( 'details' => wp_json_encode( $details ) ) );
				$note( $group['known'], $rows, $said );
				continue;
			}
			if ( self::has_negative( $group['question'] ) ) {
				continue;
			}
			if ( ! $own( $group['question'] ) ) {
				++$state['dropped'];
				continue;
			}
			$kinds = array_count_values( wp_list_pluck( $members, 'kind' ) );
			arsort( $kinds );
			$wpdb->insert(
				$table,
				$fresh + $page + array(
					'status'   => 'open',
					'question' => $group['question'],
					'kind'     => (string) key( $kinds ),
					'details'  => wp_json_encode(
						$said + array(
							'variants' => array_values( array_filter( $group['variants'], $own ) ),
							'symptoms' => $pick( 'symptoms' ),
							'causes'   => $pick( 'causes' ),
							'idea'     => (string) ( array_values( array_filter( wp_list_pluck( $members, 'idea' ), $own ) )[0] ?? '' ),
						)
					),
					'draft'    => '',
					'created'  => $now,
				)
			);
			$note( $wpdb->insert_id, $rows, $said );
		}
		self::add_watch( $watch );
		// This run replaces the last one, except what the owner worked on.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE run_id <> %d AND status = 'open' AND briefed = 0 AND draft = '' AND draft_id = 0 AND id NOT IN ( " . self::kept_ids() . ' )', $state['run'] ) );
		return self::finish( $state, $groups ? '' : __( 'The comments held no question that fits your business. Try other keywords.', 'twt-aeo-ultimate' ) );
	}

	// phpcs:enable

	/** One batch at a time. add_option() fails when the row exists, so two requests can't both win. */
	private static function lock() {
		$held = (int) get_option( self::LOCK, 0 );
		if ( $held && time() - $held > self::LOCK_SECONDS ) {
			delete_option( self::LOCK ); // Left by a batch the host killed.
		}
		return add_option( self::LOCK, time(), '', false );
	}

	private static function unlock() {
		delete_option( self::LOCK );
	}

	// ── What the owner does with a question ──────────────────────────────────

	/** @return true|WP_Error */
	public static function set_status( $id, $status ) {
		if ( ! in_array( $status, array( 'open', 'dismissed' ), true ) || ! self::get( $id ) ) {
			return new WP_Error( 'twtaeo_yt_gone', __( 'This question is no longer in the list. Reload the page.', 'twt-aeo-ultimate' ) );
		}
		self::update( $id, array( 'status' => $status ) );
		return true;
	}

	/**
	 * Add the question, or one of its other wordings, to AI Visibility's
	 * tracked questions, as if the owner had typed it there.
	 *
	 * @param object $row
	 * @param int    $wording 0 for the question itself, 1 and up for its variants.
	 * @return true|WP_Error
	 */
	public static function track( $row, $wording = 0 ) {
		$text = $wording ? (string) ( $row->details['variants'][ $wording - 1 ] ?? '' ) : $row->question;
		if ( '' === $text ) {
			return new WP_Error( 'twtaeo_yt_gone', __( 'This question is no longer in the list. Reload the page.', 'twt-aeo-ultimate' ) );
		}
		$list  = TWTAEO_Owner_Actions::effective_questions();
		$id    = TWTAEO_Visibility_Store::custom_question_id( $text );
		$index = array_search( $id, array_map( 'strval', wp_list_pluck( $list, 'id' ) ), true );
		if ( false !== $index ) {
			$list[ $index ]['enabled'] = true;
		} elseif ( TWTAEO_Visibility_Store::count_custom_questions( $list ) >= TWTAEO_Visibility::CUSTOM_MAX ) {
			/* translators: %d: maximum number of the owner's own questions. */
			return new WP_Error( 'twtaeo_yt_full', sprintf( __( 'AI Visibility already has %d questions of your own, the most allowed. Remove or switch off some there first.', 'twt-aeo-ultimate' ), TWTAEO_Visibility::CUSTOM_MAX ) );
		} else {
			array_unshift(
				$list,
				array(
					'id'          => $id,
					'level'       => 'company',
					'scope_id'    => '',
					'scope_label' => __( 'Your question', 'twt-aeo-ultimate' ),
					'family'      => 'custom',
					'text'        => $text,
					'source'      => 'custom',
					'truth'       => null,
					'enabled'     => true,
				)
			);
		}
		TWTAEO_Visibility_Store::save_questions( $list );
		self::update( $row->id, array( 'status' => 'tracked' ) );
		return true;
	}

	/** @var array|null Question IDs, for is_tracked(). */
	private static $tracked = null;

	/** Whether a tracked question came from here, whichever wording was tracked. */
	public static function is_tracked( $text ) {
		if ( null === self::$tracked ) {
			$texts = array();
			foreach ( self::questions( 'tracked', 1000 ) as $row ) {
				$texts += array_flip( array_map( array( 'TWTAEO_Visibility_Store', 'custom_question_id' ), array_merge( array( $row->question ), $row->details['variants'] ) ) );
			}
			self::$tracked = $texts;
		}
		return isset( self::$tracked[ TWTAEO_Visibility_Store::custom_question_id( (string) $text ) ] );
	}

	/** Make the brief: everything in it is already known, so this costs nothing. */
	public static function brief( $row ) {
		self::update( $row->id, array( 'briefed' => 1 ) );
	}

	// ── The site's own content ───────────────────────────────────────────────

	/**
	 * Passages of the site's published pages that could answer a question. Uses
	 * the RAG Engine's index when there is one, WordPress's search otherwise.
	 *
	 * @return array[] [ source_id, heading_path, content, matched ], best first.
	 */
	public static function page_passages( $question, $limit = 6 ) {
		$terms = TWTAEO_Content_Index::query_terms( $question );
		if ( ! $terms ) {
			return array();
		}
		$rows = 'done' === TWTAEO_Doc_Library::site_state()['status'] ? TWTAEO_Content_Index::search( $question, TWTAEO_Content_Index::SOURCE_POST, 20 ) : null;
		if ( null === $rows ) {
			$hits = array();
			foreach ( array_slice( $terms, 0, 6 ) as $term ) {
				$found = get_posts(
					array(
						'post_type'      => TWTAEO_Doc_Library::indexable_types(),
						'post_status'    => 'publish',
						'has_password'   => false,
						's'              => $term,
						'posts_per_page' => 20,
						'fields'         => 'ids',
					)
				);
				foreach ( $found as $id ) {
					$hits[ $id ] = ( $hits[ $id ] ?? 0 ) + 1;
				}
			}
			arsort( $hits );
			$rows = array();
			foreach ( array_slice( array_keys( $hits ), 0, 5 ) as $id ) {
				$html = strip_shortcodes( (string) get_post_field( 'post_content', $id, 'raw' ) );
				foreach ( TWTAEO_Chunker::chunk( '# ' . wp_strip_all_tags( get_the_title( $id ) ) . "\n\n" . TWTAEO_HTML_To_Markdown::convert( $html ) ) as $chunk ) {
					$row            = array(
						'source_id'    => $id,
						'heading_path' => (string) ( $chunk['heading_path'] ?? '' ),
						'content'      => (string) ( $chunk['content'] ?? '' ),
					);
					$row['matched'] = TWTAEO_Content_Index::terms_share( $row, $terms );
					$rows[]         = $row;
				}
			}
		}
		$rows = array_filter( $rows, static fn( $r ) => $r['matched'] >= 0.3 && 'publish' === get_post_status( (int) $r['source_id'] ) );
		usort( $rows, static fn( $a, $b ) => $b['matched'] <=> $a['matched'] );
		return array_slice( $rows, 0, $limit );
	}

	/** Up to three pages that share words with a question. @return array[] [ title, text, matched ] by page ID. */
	private static function page_choice( $question ) {
		$out = array();
		foreach ( self::page_passages( $question, 20 ) as $row ) {
			$id = (int) $row['source_id'];
			if ( ! isset( $out[ $id ] ) && count( $out ) < 3 ) {
				$out[ $id ] = array(
					'title'   => wp_strip_all_tags( get_the_title( $id ) ),
					'text'    => mb_substr( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $row['content'] ) ) ), 0, 200 ),
					'matched' => $row['matched'],
				);
			}
		}
		return $out;
	}

	/** Open questions no page answers, for the content gap report. */
	public static function gaps( $limit = 20 ) {
		if ( ! self::is_active() ) {
			return array();
		}
		$rows = array_merge( self::questions( 'open' ), self::questions( 'tracked' ) );
		return array_slice( array_values( array_filter( $rows, static fn( $r ) => 'none' === $r->coverage ) ), 0, $limit );
	}

	// ── Draft answers and their checks ───────────────────────────────────────

	/** What a draft may be built from: pages, documents, the company profile, and facts the owner typed. */
	public static function sources( $question, $facts ) {
		$out = array();
		if ( '' !== $facts ) {
			$out[] = array(
				'title' => __( 'Facts you entered', 'twt-aeo-ultimate' ),
				'text'  => $facts,
			);
		}
		foreach ( self::page_passages( $question ) as $row ) {
			$out[] = array(
				'title' => wp_strip_all_tags( get_the_title( (int) $row['source_id'] ) ),
				'text'  => mb_substr( trim( $row['heading_path'] . "\n" . $row['content'] ), 0, 2000 ),
				'post'  => (int) $row['source_id'],
			);
		}
		if ( get_option( TWTAEO_Content_Index::OPTION_DB_VERSION ) ) {
			$docs   = array_filter( TWTAEO_Content_Index::search( $question, TWTAEO_Content_Index::SOURCE_DOC, 4 ), static fn( $r ) => $r['matched'] >= 0.5 );
			$titles = $docs ? TWTAEO_Doc_Library::titles( array_map( 'intval', wp_list_pluck( $docs, 'source_id' ) ) ) : array();
			foreach ( $docs as $row ) {
				$out[] = array(
					'title' => (string) ( $titles[ (int) $row['source_id'] ] ?? __( 'Document', 'twt-aeo-ultimate' ) ),
					'text'  => mb_substr( trim( $row['heading_path'] . "\n" . $row['content'] ), 0, 2000 ),
				);
			}
		}
		if ( $out ) {
			// Never a source by itself: it says who the business is, not how anything works.
			$company = TWTAEO_Company_Profile::get();
			$lines   = array_filter( array( $company['name'], $company['description'], $company['founding_year'] ) );
			$out[]   = array(
				'title' => __( 'Company Profile', 'twt-aeo-ultimate' ),
				'text'  => sanitize_textarea_field( implode( "\n", $lines ) ),
			);
		}
		return $out;
	}

	/** @return true|WP_Error */
	public static function make_draft( $row, $facts = '' ) {
		$facts   = mb_substr( trim( sanitize_textarea_field( $facts ) ), 0, 4000 );
		$sources = self::sources( $row->question, $facts );
		$text    = '';
		$needs   = '';
		if ( $sources ) {
			$answer = TWTAEO_YouTube_AI::draft( $row->question, $sources );
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}
			$text  = $answer['answer'];
			$needs = $answer['missing'];
		}
		self::save_draft_data(
			$row->id,
			array(
				'text'    => $text,
				'needs'   => $needs,
				'facts'   => $facts,
				'sources' => $sources,
			)
		);
		return true;
	}

	/**
	 * Get a question ready to answer in the owner's own AI program: collect what
	 * the site says about it. The prompt itself is built when it is shown. Free.
	 */
	public static function make_prompt( $row, $facts = '' ) {
		$facts = mb_substr( trim( sanitize_textarea_field( $facts ) ), 0, 4000 );
		self::save_draft_data(
			$row->id,
			array(
				'prompt'  => 1,
				'facts'   => $facts,
				'sources' => self::sources( $row->question, $facts ),
			) + $row->draft + array( 'text' => '' )
		);
	}

	/** Save the owner's edit of the answer and of the facts. The other sources stay the same. */
	public static function edit_draft( $row, $text, $facts = null ) {
		$draft = $row->draft;
		if ( null !== $facts ) {
			$title            = __( 'Facts you entered', 'twt-aeo-ultimate' );
			$draft['facts']   = mb_substr( trim( sanitize_textarea_field( $facts ) ), 0, 4000 );
			$draft['sources'] = array_values( array_filter( $draft['sources'] ?? array(), static fn( $s ) => $s['title'] !== $title || isset( $s['post'] ) ) );
			if ( '' !== $draft['facts'] ) {
				array_unshift(
					$draft['sources'],
					array(
						'title' => $title,
						'text'  => $draft['facts'],
					)
				);
			}
		}
		$draft['text'] = mb_substr( trim( sanitize_textarea_field( $text ) ), 0, 4000 );
		self::save_draft_data( $row->id, $draft );
	}

	private static function save_draft_data( $id, array $draft ) {
		self::update( $id, array( 'draft' => wp_json_encode( $draft ) ) );
	}

	/**
	 * Check every sentence of a draft.
	 *
	 * @param string   $text
	 * @param array[]  $sources [ title, text ]
	 * @return array[] [ text, source (title or ''), claims[] ]
	 */
	public static function check( $text, array $sources ) {
		$out = array();
		foreach ( self::sentences( $text ) as $sentence ) {
			preg_match_all( '/[$€£]\s?\d[\d.,]*|\d[\d.,]*\s?(?:%|percent\b)|\d+(?:[.,]\d+)*/u', $sentence, $numbers );
			preg_match_all( '/\b(?:warrant(?:y|ies)|guarantee[ds]?|free|safe(?:ly|ty)?|unsafe|danger(?:ous)?|hazard(?:ous)?|fire|shock|explo(?:de|sion)|toxic|carbon monoxide|gas leak|never|always|must|certified|licensed|insured|legal(?:ly)?|required by law)\b/iu', $sentence, $words );
			$out[] = array(
				'text'   => $sentence,
				'source' => self::find_source( $sentence, $sources ),
				'claims' => array_values( array_unique( array_merge( array_map( 'trim', $numbers[0] ), $words[0] ) ) ),
			);
		}
		return $out;
	}

	public static function sentences( $text ) {
		$text = trim( preg_replace( '/[ \t]+/', ' ', (string) $text ) );
		return array_values( array_filter( array_map( 'trim', (array) preg_split( '/(?<=[.!?])\s+(?=["“(]?[\p{Lu}\p{N}])|(?<=[。！？])|\s*\n+\s*/u', $text ) ), 'strlen' ) );
	}

	/**
	 * The source a sentence comes from: it holds every number in the sentence
	 * and at least half of its longer words. '' when none does.
	 */
	private static function find_source( $sentence, array $sources ) {
		$numbers = self::numbers( $sentence );
		$words   = self::stems( $sentence );
		$best    = 0;
		$title   = '';
		foreach ( $sources as $source ) {
			if ( array_diff( $numbers, self::numbers( $source['text'] ) ) ) {
				continue;
			}
			$share = $words ? count( array_intersect( $words, self::stems( $source['text'] ) ) ) / count( $words ) : 0;
			if ( $share >= 0.5 && $share > $best ) {
				$best  = $share;
				$title = $source['title'];
			}
		}
		return $title;
	}

	private static function numbers( $text ) {
		preg_match_all( '/\d+(?:[.,]\d+)*/', $text, $m );
		return array_unique( array_map( static fn( $n ) => str_replace( ',', '', $n ), $m[0] ) );
	}

	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
	}

	/** Words of four letters or more, cut to six, so "replaced" meets "replacing". */
	private static function stems( $text ) {
		preg_match_all( '/\p{L}{4,}/u', self::lower( $text ), $m );
		return array_values( array_unique( array_map( static fn( $w ) => mb_substr( $w, 0, 6 ), $m[0] ) ) );
	}

	/** The first run of eight or more words that a text shares with a comment, or ''. */
	public static function copied( $text, array $comments ) {
		$split = static function ( $value ) {
			preg_match_all( '/[\p{L}\p{N}]+/u', str_replace( array( "'", '’' ), '', self::lower( $value ) ), $m );
			return $m[0];
		};
		$words = $split( $text );
		$last  = count( $words ) - self::COPY_WORDS;
		if ( $last < 0 ) {
			return '';
		}
		$haystack = '';
		foreach ( $comments as $comment ) {
			$haystack .= '| ' . implode( ' ', $split( $comment ) ) . ' ';
		}
		for ( $i = 0; $i <= $last; $i++ ) {
			$run = implode( ' ', array_slice( $words, $i, self::COPY_WORDS ) );
			if ( false !== strpos( $haystack, ' ' . $run . ' ' ) ) {
				return $run;
			}
		}
		return '';
	}

	/**
	 * Save an approved answer as a WordPress draft. Never publishes.
	 *
	 * @param object $row
	 * @param bool   $approved  The owner read and approved the text.
	 * @param bool   $confirmed The owner confirmed the numbers and claims in it.
	 * @return int|WP_Error Post ID.
	 */
	public static function save_as_post( $row, $approved, $confirmed ) {
		$text   = (string) ( $row->draft['text'] ?? '' );
		$checks = self::check( $text, $row->draft['sources'] ?? array() );
		if ( ! $checks ) {
			return new WP_Error( 'twtaeo_yt_empty', __( 'There is no answer to save yet.', 'twt-aeo-ultimate' ) );
		}
		foreach ( $checks as $c ) {
			if ( '' === $c['source'] ) {
				return new WP_Error( 'twtaeo_yt_blocked', __( 'Fix the sentences marked in red first.', 'twt-aeo-ultimate' ) );
			}
		}
		if ( ! $approved || ( array_filter( wp_list_pluck( $checks, 'claims' ) ) && ! $confirmed ) ) {
			return new WP_Error( 'twtaeo_yt_approve', __( 'Tick the boxes to confirm you checked the answer.', 'twt-aeo-ultimate' ) );
		}
		$content = '';
		foreach ( preg_split( '/\s*\n+\s*/', $text ) as $paragraph ) {
			$content .= "<!-- wp:paragraph -->\n<p>" . esc_html( $paragraph ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => 'post',
					'post_status'  => 'draft',
					'post_title'   => $row->question,
					'post_content' => trim( $content ),
				)
			),
			true
		);
		if ( ! is_wp_error( $id ) ) {
			self::update( $row->id, array( 'draft_id' => $id ) );
		}
		return $id;
	}
}
