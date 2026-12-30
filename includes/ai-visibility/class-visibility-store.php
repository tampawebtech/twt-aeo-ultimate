<?php
/**
 * AI Visibility — persistence and the run queue.
 *
 * Settings and the merchant's question set live in options (small, edited
 * rarely). Runs and their checks live in TWO CUSTOM TABLES, and here is why:
 * one run is questions × engines checks — a Standard allocation on a modest
 * catalogue is several hundred rows, each carrying a 300-char excerpt, the
 * cited URLs and the domain list; twelve runs are kept. Options autoload on
 * every admin page load (and `wp_options` rows are compared whole on every
 * update), so that would be megabytes re-read and re-written per step. The
 * plugin already has one custom-table precedent (TWTAEO_Merchant_Sync_Queue),
 * built the same way: `dbDelta()` behind a version-gated `maybe_create_tables()`.
 *
 * Run mechanics (from docs/ai-visibility-plan.md): a run is a persisted queue
 * advanced ONE check per request by the page's client loop — budget first
 * (pause, don't fail), then ask, judge, record. A reload never loses results
 * or re-spends budget. Every timestamp is UTC ISO-8601 in the arrays and a UTC
 * DATETIME in the tables.
 *
 * Run array: [ id, started_at, finished_at|null, allocation, questions[],
 *   queue[ { question_id, engine } ], cursor, checks[], status, message|null, demo ]
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Visibility_Store {

	/** Settings option defaults (the allocation is the Standard preset; engines [] = "every engine with a key"). */
	const DEFAULT_X_HANDLE = '';

	private function __construct() {}

	/* ──────────────────────────── tables ──────────────────────────── */

	public static function runs_table() {
		global $wpdb;
		return $wpdb->prefix . TWTAEO_Visibility_Types::TABLE_RUNS;
	}

	public static function checks_table() {
		global $wpdb;
		return $wpdb->prefix . TWTAEO_Visibility_Types::TABLE_CHECKS;
	}

	/**
	 * Create or upgrade both tables. Idempotent: dbDelta() only issues the
	 * statements needed, and the OPTION_DB_VERSION gate skips it entirely once
	 * this version has run. Safe to call from activation, the page, and AJAX.
	 *
	 * Column names avoid MySQL reserved words on purpose (`cursor_pos`, not
	 * `cursor`; `checked_at`, not `at`) so no query needs back-ticks.
	 *
	 * @param bool $force Re-run dbDelta even when the version matches.
	 */
	public static function maybe_create_tables( $force = false ) {
		global $wpdb;
		$have = (string) get_option( TWTAEO_Visibility_Types::OPTION_DB_VERSION, '' );
		if ( ! $force && $have === (string) TWTAEO_Visibility_Types::DB_VERSION && self::tables_exist() ) {
			return;
		}
		$charset = $wpdb->get_charset_collate();
		$runs    = self::runs_table();
		$checks  = self::checks_table();

		// dbDelta() is the WordPress-sanctioned table builder; it runs its own
		// query, keeping this off the raw $wpdb->query() path.
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$runs} (
			id varchar(64) NOT NULL,
			started_at datetime NOT NULL,
			finished_at datetime NULL,
			status varchar(16) NOT NULL DEFAULT 'running',
			demo tinyint(1) NOT NULL DEFAULT 0,
			allocation longtext NULL,
			questions longtext NULL,
			queue longtext NULL,
			cursor_pos int(11) NOT NULL DEFAULT 0,
			message text NULL,
			summary longtext NULL,
			persona text NULL,
			PRIMARY KEY  (id),
			KEY started_at (started_at)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$checks} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_id varchar(64) NOT NULL,
			question_id varchar(191) NOT NULL,
			engine varchar(16) NOT NULL,
			checked_at datetime NOT NULL,
			verdict varchar(16) NOT NULL DEFAULT 'unavailable',
			accuracy varchar(16) NOT NULL DEFAULT 'n/a',
			cited_urls longtext NULL,
			our_urls longtext NULL,
			domains longtext NULL,
			owned_domains longtext NULL,
			citation_surface varchar(16) NOT NULL DEFAULT '',
			brand_hits longtext NULL,
			mentions longtext NULL,
			excerpt text NULL,
			answer longtext NULL,
			latency_ms int(11) NOT NULL DEFAULT 0,
			error text NULL,
			model varchar(64) NOT NULL DEFAULT '',
			tools varchar(191) NOT NULL DEFAULT '',
			follow_ups longtext NULL,
			follow_ups_error text NULL,
			turn tinyint(3) unsigned NOT NULL DEFAULT 1,
			asked text NULL,
			tier varchar(12) NOT NULL DEFAULT 'free',
			serp longtext NULL,
			PRIMARY KEY  (id),
			KEY run_id (run_id),
			KEY run_engine (run_id, engine)
		) {$charset};" );

		update_option( TWTAEO_Visibility_Types::OPTION_DB_VERSION, (string) TWTAEO_Visibility_Types::DB_VERSION, false );
	}

	/** True when both tables are present (cheap SHOW TABLES). */
	public static function tables_exist() {
		global $wpdb;
		foreach ( array( self::runs_table(), self::checks_table() ) as $t ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) );
			if ( $found !== $t ) {
				return false;
			}
		}
		return true;
	}

	/** Drop both tables and the options (uninstall helper; not called by the plugin itself). */
	public static function drop_tables() {
		global $wpdb;
		foreach ( array( self::checks_table(), self::runs_table() ) as $t ) {
			// A trailing annotation overrides an own-line one, so every sniff for
			// this statement has to travel on the statement's own line.
			$wpdb->query( "DROP TABLE IF EXISTS `{$t}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- uninstall helper; table name from $wpdb->prefix + a class constant.
		}
		delete_option( TWTAEO_Visibility_Types::OPTION_DB_VERSION );
	}

	/* ─────────────────────────── settings ─────────────────────────── */

	public static function default_allocation() {
		$a            = TWTAEO_Visibility_Types::PRESETS['standard'];
		$a['engines'] = array();
		return $a;
	}

	public static function default_settings() {
		return array(
			'allocation'      => self::default_allocation(),
			'daily_cap'       => (int) TWTAEO_Visibility_Types::DEFAULT_DAILY_CAP,
			'x_handle'        => self::DEFAULT_X_HANDLE,
			'alternate_hosts' => array(),
			'company_urls'    => array(),
			'brand_items'     => array(),
			// Service pages the owner ticked, unticked or renamed: [ id => [ on?, label?, place? ] ].
			'service_pages'   => array(),
			// The place service questions name. Null = never answered, so Local Pack's is used; '' = sells everywhere.
			'service_place'   => null,
			'personas'        => array(),
			'personas_on'     => true,
			// Whose AI experience this site is measured as. See
			// TWTAEO_Visibility_Tier: DTC is asked the way a free plan
			// answers, B2B both ways. Asked in Settings, never inferred.
			'market'          => (string) TWTAEO_Visibility_Types::DEFAULT_MARKET,
			// Per-market: which plan tiers to ask, and the share of that
			// audience each one stands for. Empty = use the derived defaults.
			'tier_mix'        => array(),
			// When the owner last saved their own shares. 0 = never, so the
			// shipped estimates and their research date are what is shown.
			'tier_mix_saved'  => 0,
			// Engines asked through DataForSEO instead of their own key (TWTAEO_Visibility_DFS).
			'dfs_route'       => array(),
		);
	}

	/** @return array { allocation, daily_cap, x_handle, alternate_hosts[], company_urls[], brand_items[], personas[], personas_on, market } */
	public static function get_settings() {
		$stored = get_option( TWTAEO_Visibility_Types::OPTION_SETTINGS, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$s = self::default_settings();
		if ( isset( $stored['allocation'] ) && is_array( $stored['allocation'] ) ) {
			// An allocation saved before service pages existed asks none of them:
			// an update must not make the owner's next run bigger by itself.
			$s['allocation'] = self::clamp_allocation( array_merge( self::default_allocation(), array( 'per_service' => 0 ), $stored['allocation'] ) );
		}
		if ( isset( $stored['daily_cap'] ) && (int) $stored['daily_cap'] > 0 ) {
			$s['daily_cap'] = (int) $stored['daily_cap'];
		}
		if ( isset( $stored['service_pages'] ) && is_array( $stored['service_pages'] ) ) {
			$s['service_pages'] = $stored['service_pages'];
		}
		if ( isset( $stored['service_place'] ) ) {
			$s['service_place'] = (string) $stored['service_place'];
		}
		if ( isset( $stored['market'] ) ) {
			$s['market'] = TWTAEO_Visibility_Tier::clean_market( $stored['market'] );
		}
		if ( isset( $stored['tier_mix_saved'] ) ) {
			$s['tier_mix_saved'] = max( 0, (int) $stored['tier_mix_saved'] );
		}
		if ( isset( $stored['tier_mix'] ) && is_array( $stored['tier_mix'] ) ) {
			// Kept raw here: TWTAEO_Visibility_Tier::mix() is what shapes it, and
			// calling that from inside get_settings() would recurse.
			$s['tier_mix'] = $stored['tier_mix'];
		}
		if ( isset( $stored['x_handle'] ) ) {
			$s['x_handle'] = ltrim( sanitize_text_field( (string) $stored['x_handle'] ), '@' );
		}
		if ( isset( $stored['alternate_hosts'] ) ) {
			$s['alternate_hosts'] = self::clean_hosts( $stored['alternate_hosts'] );
		}
		if ( isset( $stored['company_urls'] ) ) {
			$s['company_urls'] = self::clean_property_urls( $stored['company_urls'] );
		}
		if ( isset( $stored['brand_items'] ) ) {
			$s['brand_items'] = self::clean_brand_items( $stored['brand_items'] );
		}
		if ( isset( $stored['personas'] ) && class_exists( 'TWTAEO_Visibility_Personas' ) ) {
			$s['personas'] = TWTAEO_Visibility_Personas::clean( $stored['personas'] );
		}
		if ( isset( $stored['personas_on'] ) ) {
			$s['personas_on'] = (bool) $stored['personas_on'];
		}
		if ( isset( $stored['engines_seen'] ) && is_array( $stored['engines_seen'] ) ) {
			$s['engines_seen'] = self::clean_engine_ids( $stored['engines_seen'] );
		}
		if ( isset( $stored['dfs_route'] ) && is_array( $stored['dfs_route'] ) ) {
			$s['dfs_route'] = self::clean_dfs_route( $stored['dfs_route'] );
		}
		$s['not_me'] = isset( $stored['not_me'] ) ? self::clean_page_keys( $stored['not_me'] ) : array();
		return $s;
	}

	/** Pages the merchant said are not theirs, as full page addresses, newest kept. */
	private static function clean_page_keys( $keys ) {
		$out = array();
		foreach ( (array) $keys as $k ) {
			$k = esc_url_raw( trim( (string) $k ) );
			if ( '' !== $k && ! in_array( $k, $out, true ) ) {
				$out[] = $k;
			}
		}
		return array_slice( $out, -200 );
	}

	/** Known engine ids only, de-duplicated. */
	private static function clean_engine_ids( array $ids ) {
		$out = array();
		foreach ( $ids as $e ) {
			if ( is_string( $e ) && isset( TWTAEO_Visibility_Types::ENGINES[ $e ] ) && ! in_array( $e, $out, true ) ) {
				$out[] = $e;
			}
		}
		return $out;
	}

	/**
	 * The saved engine ticks, plus any engine whose key arrived after the
	 * allocation was last saved. The ticks only list what was tickable then,
	 * so a key added later left that engine silently out of every run. An
	 * engine that had a key at save time and was left unticked stays off.
	 * An empty list already means "every engine with a key" and is kept.
	 *
	 * @param array $settings  From get_settings().
	 * @param array $available Engine ids with a key on file now.
	 * @return array Engine ids.
	 */
	public static function effective_engines( array $settings, array $available ) {
		$saved = isset( $settings['allocation']['engines'] ) && is_array( $settings['allocation']['engines'] ) ? $settings['allocation']['engines'] : array();
		if ( empty( $saved ) ) {
			return array();
		}
		// Saved before engines_seen existed: the ticks are all we know of, so
		// every other keyed engine counts as new.
		$seen = isset( $settings['engines_seen'] ) && is_array( $settings['engines_seen'] ) ? $settings['engines_seen'] : $saved;
		foreach ( $available as $e ) {
			if ( ! in_array( $e, $seen, true ) && ! in_array( $e, $saved, true ) ) {
				$saved[] = $e;
			}
		}
		return array_values( $saved );
	}

	/**
	 * Merge and save. Only known keys are written; the allocation is clamped.
	 *
	 * @param array $settings Any subset of { allocation, daily_cap, x_handle, alternate_hosts, company_urls, brand_items, personas, personas_on }.
	 * @return array The saved settings.
	 */
	public static function save_settings( array $settings ) {
		$current = self::get_settings();
		if ( isset( $settings['allocation'] ) && is_array( $settings['allocation'] ) ) {
			$current['allocation'] = self::clamp_allocation( array_merge( $current['allocation'], $settings['allocation'] ) );
		}
		if ( isset( $settings['engines_seen'] ) && is_array( $settings['engines_seen'] ) ) {
			$current['engines_seen'] = self::clean_engine_ids( $settings['engines_seen'] );
		}
		if ( isset( $settings['not_me'] ) && is_array( $settings['not_me'] ) ) {
			$current['not_me'] = self::clean_page_keys( $settings['not_me'] );
		}
		if ( isset( $settings['daily_cap'] ) ) {
			$cap = (int) $settings['daily_cap'];
			$current['daily_cap'] = $cap > 0 ? min( 100000, $cap ) : (int) TWTAEO_Visibility_Types::DEFAULT_DAILY_CAP;
		}
		if ( array_key_exists( 'market', $settings ) ) {
			$current['market'] = TWTAEO_Visibility_Tier::clean_market( $settings['market'] );
		}
		if ( array_key_exists( 'tier_mix', $settings ) ) {
			$mix = array();
			foreach ( array_keys( TWTAEO_Visibility_Types::MARKETS ) as $mid ) {
				$raw = isset( $settings['tier_mix'][ $mid ] ) ? $settings['tier_mix'][ $mid ] : null;
				if ( is_array( $raw ) ) {
					$mix[ $mid ] = TWTAEO_Visibility_Tier::clean_mix( $raw, $mid );
				}
			}
			$current['tier_mix'] = $mix;
			// Dated on save, so the page can say whose numbers these are and
			// when they were last thought about.
			$current['tier_mix_saved'] = time();
		}
		if ( array_key_exists( 'x_handle', $settings ) ) {
			$current['x_handle'] = ltrim( sanitize_text_field( (string) $settings['x_handle'] ), '@' );
		}
		if ( array_key_exists( 'alternate_hosts', $settings ) ) {
			$current['alternate_hosts'] = self::clean_hosts( $settings['alternate_hosts'] );
		}
		if ( array_key_exists( 'company_urls', $settings ) ) {
			$current['company_urls'] = self::clean_property_urls( $settings['company_urls'] );
		}
		if ( array_key_exists( 'brand_items', $settings ) ) {
			$current['brand_items'] = self::clean_brand_items( $settings['brand_items'] );
		}
		if ( array_key_exists( 'service_pages', $settings ) ) {
			$current['service_pages'] = self::clean_service_pages( $settings['service_pages'] );
		}
		if ( isset( $settings['service_place'] ) ) {
			$current['service_place'] = TWTAEO_Visibility_Inputs::clean_service_text( $settings['service_place'] );
		}
		if ( array_key_exists( 'personas', $settings ) && class_exists( 'TWTAEO_Visibility_Personas' ) ) {
			$current['personas'] = TWTAEO_Visibility_Personas::clean( $settings['personas'] );
		}
		if ( array_key_exists( 'personas_on', $settings ) ) {
			$current['personas_on'] = (bool) $settings['personas_on'];
		}
		if ( array_key_exists( 'dfs_route', $settings ) ) {
			$current['dfs_route'] = self::clean_dfs_route( (array) $settings['dfs_route'] );
		}
		update_option( TWTAEO_Visibility_Types::OPTION_SETTINGS, $current, false );
		return $current;
	}

	/** Engine ids DataForSEO can answer for, deduplicated. */
	private static function clean_dfs_route( array $ids ) {
		$out = array();
		foreach ( $ids as $id ) {
			$id = sanitize_key( (string) $id );
			if ( class_exists( 'TWTAEO_Visibility_DFS' ) && TWTAEO_Visibility_DFS::can_route( $id ) && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/** Stored shape of the owner's service page choices: [ id => [ on?, label?, place? ] ]. */
	private static function clean_service_pages( $pages ) {
		$out = array();
		foreach ( (array) $pages as $id => $row ) {
			if ( (int) $id <= 0 || ! is_array( $row ) ) {
				continue;
			}
			$keep = array();
			if ( isset( $row['on'] ) ) {
				$keep['on'] = (bool) $row['on'];
			}
			if ( isset( $row['label'] ) && '' !== trim( (string) $row['label'] ) ) {
				$keep['label'] = sanitize_text_field( (string) $row['label'] );
			}
			if ( isset( $row['place'] ) ) {
				$keep['place'] = sanitize_text_field( (string) $row['place'] );
			}
			if ( $keep ) {
				$out[ (int) $id ] = $keep;
			}
		}
		return $out;
	}

	/** Clamp through the pure class when it is loaded; a local floor/ceiling otherwise. */
	public static function clamp_allocation( array $alloc ) {
		if ( class_exists( 'TWTAEO_Visibility_Questions' ) && method_exists( 'TWTAEO_Visibility_Questions', 'clamp_allocation' ) ) {
			$out = TWTAEO_Visibility_Questions::clamp_allocation( $alloc );
			if ( is_array( $out ) ) {
				return $out;
			}
		}
		$out = array();
		foreach ( TWTAEO_Visibility_Types::ALLOCATION_MAX as $k => $max ) {
			$v         = isset( $alloc[ $k ] ) ? (int) $alloc[ $k ] : 0;
			$out[ $k ] = max( 0, min( (int) $max, $v ) );
		}
		$engines = array();
		foreach ( (array) ( isset( $alloc['engines'] ) ? $alloc['engines'] : array() ) as $e ) {
			$e = (string) $e;
			if ( isset( TWTAEO_Visibility_Types::ENGINES[ $e ] ) && ! in_array( $e, $engines, true ) ) {
				$engines[] = $e;
			}
		}
		$out['engines'] = $engines;
		return $out;
	}

	private static function clean_hosts( $hosts ) {
		if ( is_string( $hosts ) ) {
			$hosts = preg_split( '/[\s,]+/', $hosts );
		}
		$out = array();
		foreach ( (array) $hosts as $h ) {
			$h = strtolower( trim( (string) $h ) );
			$h = preg_replace( '#^https?://#i', '', $h );
			$h = preg_replace( '#/.*$#', '', (string) $h );
			if ( '' !== $h && preg_match( '/^[a-z0-9.-]+$/', $h ) && ! in_array( $h, $out, true ) ) {
				$out[] = $h;
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/* ─────────────────────────── questions ────────────────────────── */

	/** The merchant's edited set (ticks, added questions). Null when never saved. */
	public static function load_questions() {
		$stored = get_option( TWTAEO_Visibility_Types::OPTION_QUESTIONS, null );
		return is_array( $stored ) ? array_values( $stored ) : null;
	}

	/**
	 * Save the merchant's set. Rows need an id and a non-empty text; `enabled`
	 * defaults to true. Not autoloaded.
	 *
	 * @param array $questions
	 * @return array The cleaned set that was saved.
	 */
	public static function save_questions( array $questions ) {
		$clean = array();
		foreach ( $questions as $q ) {
			if ( ! is_array( $q ) || ! isset( $q['id'], $q['text'] ) || ! is_string( $q['id'] ) || ! is_string( $q['text'] ) ) {
				continue;
			}
			$text = trim( wp_strip_all_tags( $q['text'] ) );
			if ( '' === $text ) {
				continue;
			}
			$q['id']      = sanitize_text_field( $q['id'] );
			$q['text']    = $text;
			$q['enabled'] = ! ( isset( $q['enabled'] ) && ( false === $q['enabled'] || 0 === $q['enabled'] || '0' === $q['enabled'] || 'false' === $q['enabled'] ) );
			$q['level']   = isset( $q['level'] ) && in_array( $q['level'], TWTAEO_Visibility_Types::LEVELS, true ) ? $q['level'] : 'company';
			if ( ! isset( $q['scope_id'] ) ) {
				$q['scope_id'] = '';
			}
			$clean[] = $q;
		}
		update_option( TWTAEO_Visibility_Types::OPTION_QUESTIONS, $clean, false );
		return $clean;
	}

	public static function reset_questions() {
		delete_option( TWTAEO_Visibility_Types::OPTION_QUESTIONS );
	}

	/**
	 * Carry the merchant's saved choices onto a freshly built list, by id: a
	 * question they switched off stays off, and AI-polished or hand-edited text
	 * survives the rebuild. Questions the saved set never saw (a raised count, a
	 * new post) come through enabled, as built.
	 *
	 * @param array      $fresh Questions from build_questions() for the current allocation.
	 * @param array|null $saved The stored set, or null.
	 * @return array
	 */
	public static function merge_saved_questions( array $fresh, $saved ) {
		if ( ! is_array( $saved ) || empty( $saved ) ) {
			return array_values( $fresh );
		}
		$enabled_by_id = array();
		$text_by_id    = array();
		$custom        = array();
		foreach ( $saved as $q ) {
			if ( ! is_array( $q ) || ! isset( $q['id'] ) ) {
				continue;
			}
			// The merchant's own questions are not built from any template, so
			// they ride along as saved — first, so a capped run keeps them.
			if ( 'custom' === ( $q['source'] ?? '' ) && ! empty( $q['text'] ) ) {
				$custom[] = $q;
				continue;
			}
			$enabled_by_id[ (string) $q['id'] ] = ! empty( $q['enabled'] );
			if ( in_array( $q['source'] ?? '', array( 'ai', 'merchant' ), true ) && ! empty( $q['text'] ) ) {
				$text_by_id[ (string) $q['id'] ] = array( 'text' => (string) $q['text'], 'source' => (string) $q['source'] );
			}
		}
		foreach ( $fresh as &$q ) {
			if ( ! is_array( $q ) || ! isset( $q['id'] ) ) {
				continue;
			}
			$id = (string) $q['id'];
			if ( array_key_exists( $id, $enabled_by_id ) ) {
				$q['enabled'] = $enabled_by_id[ $id ];
			}
			if ( isset( $text_by_id[ $id ] ) ) {
				// Keep the template wording beside the edit, so one question can
				// go back to it without resetting the whole list.
				$q['template_text'] = (string) $q['text'];
				$q['text']          = $text_by_id[ $id ]['text'];
				$q['source']        = $text_by_id[ $id ]['source'];
			}
		}
		unset( $q );
		return array_merge( $custom, array_values( $fresh ) );
	}

	/** Stable id for a merchant-written question: the same words keep the same id, so runs compare. */
	public static function custom_question_id( $text ) {
		$norm = strtolower( preg_replace( '/\s+/', ' ', trim( (string) $text ) ) );
		return 'custom-' . substr( md5( $norm ), 0, 12 );
	}

	/** How many of the merchant's own questions a run will ask. */
	public static function count_custom_questions( $saved ) {
		$n = 0;
		foreach ( (array) $saved as $q ) {
			if ( is_array( $q ) && 'custom' === ( $q['source'] ?? '' ) && ! empty( $q['enabled'] ) && ! empty( $q['text'] ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Apply the allocation counts to a saved set: enabled questions only, and
	 * per scope no more than the allocation allows, in the saved order so the
	 * merchant's ordering wins.
	 */
	public static function select_saved_questions( array $saved, array $alloc ) {
		$a     = self::clamp_allocation( $alloc );
		$limit = array(
			'company'    => isset( $a['company'] ) ? (int) $a['company'] : 0,
			'brand'      => isset( $a['per_brand'] ) ? (int) $a['per_brand'] : 0,
			'service'    => isset( $a['per_service'] ) ? (int) $a['per_service'] : 0,
			'collection' => isset( $a['per_collection'] ) ? (int) $a['per_collection'] : 0,
			'type'       => isset( $a['per_type'] ) ? (int) $a['per_type'] : 0,
			'product'    => isset( $a['per_product'] ) ? (int) $a['per_product'] : 0,
			'post'       => isset( $a['per_post'] ) ? (int) $a['per_post'] : 0,
		);
		$used = array();
		$out  = array();
		foreach ( $saved as $q ) {
			if ( ! is_array( $q ) || empty( $q['enabled'] ) ) {
				continue;
			}
			// Questions the merchant wrote are always asked; the counts above
			// size the template questions only.
			if ( 'custom' === ( $q['source'] ?? '' ) ) {
				$out[] = $q;
				continue;
			}
			$level = isset( $q['level'] ) ? (string) $q['level'] : 'company';
			$key   = $level . ':' . ( isset( $q['scope_id'] ) ? (string) $q['scope_id'] : '' );
			$n     = isset( $used[ $key ] ) ? $used[ $key ] : 0;
			if ( $n >= ( isset( $limit[ $level ] ) ? $limit[ $level ] : 0 ) ) {
				continue;
			}
			$used[ $key ] = $n + 1;
			$out[]        = $q;
		}
		return $out;
	}

	/* ───────────────────────────── runs ───────────────────────────── */

	/**
	 * What start_run() would ask, without starting anything or spending a
	 * check: the clamped allocation, the engines that hold a key, and the
	 * questions. Shared with the owner's Claude connector, which previews a
	 * run before the owner confirms it.
	 *
	 * @return array { allocation, engines, questions }
	 */
	public static function plan_run( array $alloc, array $opts = array() ) {
		$a     = self::clamp_allocation( $alloc );
		$scope = self::clean_scope( isset( $opts['scope'] ) ? $opts['scope'] : '' );
		if ( TWTAEO_Visibility_Types::SCOPE_SERVICE === $scope ) {
			foreach ( array_keys( TWTAEO_Visibility_Types::ALLOCATION_MAX ) as $k ) {
				if ( 'per_service' !== $k ) {
					$a[ $k ] = 0;
				}
			}
		}

		$available = array();
		foreach ( TWTAEO_Visibility_Engines::availability() as $row ) {
			if ( ! empty( $row['available'] ) ) {
				$available[] = $row['engine'];
			}
		}
		$wanted  = ! empty( $a['engines'] ) ? $a['engines'] : TWTAEO_Visibility_Types::ENGINES_V1;
		$engines = array_values( array_intersect( $wanted, $available ) );
		if ( ! empty( $opts['sample'] ) ) {
			$engines = array_slice( $engines, 0, 1 );
		}

		// Always build from the allocation being run, then lay the saved ticks
		// and text over it. Selecting from the saved set alone froze a run at
		// whatever counts were in force when the list was last saved — raising
		// "per post" or "per brand" afterwards changed nothing.
		$input     = TWTAEO_Visibility_Inputs::load( $a );
		$questions = self::merge_saved_questions( self::build_questions( is_array( $input ) ? $input : array(), $a ), self::load_questions() );
		$questions = self::select_saved_questions( $questions, $a );
		if ( TWTAEO_Visibility_Types::SCOPE_SERVICE === $scope ) {
			// The owner's own questions ride on top of every count, so they
			// have to be left out by name.
			$questions = array_values(
				array_filter(
					$questions,
					static function ( $q ) {
						return 'service' === ( isset( $q['level'] ) ? $q['level'] : '' );
					}
				)
			);
		}
		if ( isset( $opts['max_questions'] ) && is_numeric( $opts['max_questions'] ) && (int) $opts['max_questions'] >= 0 ) {
			$questions = array_slice( $questions, 0, (int) $opts['max_questions'] );
		}

		return array(
			'allocation' => $a,
			'engines'    => $engines,
			'questions'  => array_values( $questions ),
			'scope'      => $scope,
		);
	}

	/** '' (everything) or SCOPE_SERVICE. */
	public static function clean_scope( $scope ) {
		return (string) TWTAEO_Visibility_Types::SCOPE_SERVICE === (string) $scope ? (string) $scope : '';
	}

	/**
	 * Open a run: snapshot the questions, queue every (question × engine-with-
	 * a-key) pair, persist. Nothing is asked here — the client loop calls
	 * `step_run()` once per check.
	 *
	 * @param array $alloc Allocation; `engines` [] means every engine with a key.
	 * @param array $opts  { scope?: ''|'service', max_questions?: int, sample?: bool (first engine only), persona?: Persona|null, journey?: int follow-up turns 0..JOURNEY_MAX }
	 * @return array Run
	 */
	public static function start_run( array $alloc, array $opts = array() ) {
		self::maybe_create_tables();
		$plan      = self::plan_run( $alloc, $opts );
		$a         = $plan['allocation'];
		$engines   = $plan['engines'];
		$questions = $plan['questions'];

		/*
		 * Tier is the third axis, after question and engine. A DTC site asks
		 * `free` and `throttled`; a B2B site adds `paid` -- but each only of
		 * the engines where that rung genuinely changes the request, so nobody
		 * is billed twice for two identical answers. `free` is left off the
		 * step, exactly as turn 1 is, so a site whose engines have no other
		 * rung queues byte-for-byte what it queued before.
		 */
		/*
		 * Who this run is asked as decides which market it is asked in: a
		 * persona names its own side of the consumer/business line, and the
		 * site setting covers the baseline run, asked as nobody in particular.
		 * Resolved once, here, so the queue and the stored allocation cannot
		 * disagree about what the run measured.
		 */
		$run_persona = self::run_persona( isset( $opts['persona'] ) ? $opts['persona'] : null );
		$run_market  = TWTAEO_Visibility_Tier::market_for_persona( $run_persona );

		$queue = array();
		foreach ( $questions as $q ) {
			foreach ( $engines as $engine ) {
				foreach ( TWTAEO_Visibility_Tier::tiers_for_engine( $engine, $run_market ) as $tier ) {
					$step = array( 'question_id' => (string) $q['id'], 'engine' => (string) $engine );
					if ( (string) TWTAEO_Visibility_Types::DEFAULT_TIER !== $tier ) {
						$step['tier'] = $tier;
					}
					$queue[] = $step;
				}
			}
		}

		$now               = self::now_iso();
		$alloc_with_engine = $a;
		$alloc_with_engine['engines'] = $engines;
		if ( '' !== $plan['scope'] ) {
			$alloc_with_engine['scope'] = $plan['scope'];
			// "in Tampa, FL" and no place at all are different questions under the
			// same ids, so the place is part of what two runs must share.
			$alloc_with_engine['service_place'] = TWTAEO_Visibility_Inputs::service_place();
		}
		$alloc_with_engine['journey'] = isset( $opts['journey'] ) ? max( 0, min( (int) TWTAEO_Visibility_Types::JOURNEY_MAX, (int) $opts['journey'] ) ) : 0;
		// Where this run searches from, copied like the persona: changing the
		// Local Pack address mid-run must not move the rest of the run. Kept in
		// the allocation JSON, so no table change; runs without it had none.
		$location = isset( $opts['location'] ) && class_exists( 'TWTAEO_Visibility_Location' ) ? TWTAEO_Visibility_Location::clean( $opts['location'] ) : null;
		if ( $location ) {
			$alloc_with_engine['location'] = $location;
		}
		// Copied like the persona and the location: switching the site from
		// DTC to B2B mid-run must not change what the rest of the run asks.
		$alloc_with_engine['market'] = $run_market;
		// And the audience mix behind it, so the weighted figure on this run
		// stays reproducible after the owner edits the percentages.
		$alloc_with_engine['tier_mix'] = TWTAEO_Visibility_Tier::mix( $run_market );
		$run = array(
			'id'          => wp_generate_uuid4(),
			'started_at'  => $now,
			'finished_at' => null,
			'allocation'  => $alloc_with_engine,
			'questions'   => $questions,
			'queue'       => $queue,
			'cursor'      => 0,
			'checks'      => array(),
			'journey'     => array(),
			'status'      => ! empty( $queue ) ? 'running' : 'done',
			'message'     => null,
			'demo'        => false,
			// Copied, not referenced: the run is stepped by cron with nobody
			// logged in, and a persona renamed or removed mid-run must not
			// change what the rest of the run is asked as.
			'persona'     => $run_persona,
		);
		if ( empty( $queue ) ) {
			$run['finished_at'] = $now;
			$run['message']     = empty( $engines )
				? __( 'No engine has a key yet — add one in Settings.', 'twt-aeo-ultimate' )
				: __( 'No questions to ask — raise the allocation or enable some questions.', 'twt-aeo-ultimate' );
		}
		self::save_run( $run );
		return $run;
	}

	/**
	 * A run with its checks assembled from the checks table. Null when unknown.
	 *
	 * @param string $id
	 * @return array|null
	 */
	public static function get_run( $id ) {
		global $wpdb;
		$id = (string) $id;
		if ( '' === $id || ! self::tables_exist() ) {
			return null;
		}
		$runs = self::runs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table name built from $wpdb->prefix + a class constant; never user input.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$runs} WHERE id = %s", $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$run = self::row_to_run( $row );
		foreach ( self::load_checks( $id ) as $c ) {
			if ( $c['turn'] > 1 ) {
				$run['journey'][] = $c;
			} else {
				$run['checks'][] = $c;
			}
		}
		return $run;
	}

	/** Summaries newest first, from the `summary` column (computed and stored when missing). */
	public static function list_runs() {
		global $wpdb;
		if ( ! self::tables_exist() ) {
			return array();
		}
		$runs = self::runs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table name built from $wpdb->prefix + a class constant; never user input.
		$rows = $wpdb->get_results( "SELECT id, summary FROM {$runs} ORDER BY started_at DESC, id DESC", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$summary = null;
			if ( isset( $row['summary'] ) && '' !== (string) $row['summary'] ) {
				$summary = json_decode( (string) $row['summary'], true );
			}
			// Summaries saved before follow-up turns were counted are redone once.
			if ( is_array( $summary ) && ! empty( $summary['journey'] ) && ! isset( $summary['turns'] ) ) {
				$summary = null;
			}
			if ( ! is_array( $summary ) || ! isset( $summary['id'] ) ) {
				$run = self::get_run( $row['id'] );
				if ( ! $run ) {
					continue;
				}
				$summary = self::summarize( $run );
				self::store_summary( $run['id'], $summary );
			}
			$out[] = $summary;
		}
		return $out;
	}

	/** Seconds between two polls of the same background answer. */
	const POLL_GAP = 5;

	/** A background answer not back after this long is recorded as no answer. */
	const ASYNC_WAIT_MAX = 600;

	/**
	 * Advance a run by ONE action. Budget first (pause, don't fail), then ask,
	 * judge, record.
	 *
	 * Engines that answer slowly (TWTAEO_Visibility_Engines::ASYNC_ENGINES)
	 * are submitted in background mode and move the cursor on at once; their
	 * answers are collected by later steps, one poll per step, and scored the
	 * same way. The run is done when the queue is through AND nothing is
	 * still out; until then a step with nothing else to do says `waiting`.
	 *
	 * @param string $id
	 * @return array { ok, done?, waiting?, pending?, check?, run?: summary, cursor?, total?, paused?, needs_key?, error? }
	 */
	public static function step_run( $id ) {
		$run = self::get_run( $id );
		if ( ! $run ) {
			return array( 'ok' => false, 'error' => __( 'That run no longer exists.', 'twt-aeo-ultimate' ) );
		}
		$total = count( $run['queue'] );
		if ( 'done' === $run['status'] || 'stopped' === $run['status'] ) {
			return array( 'ok' => true, 'done' => true, 'run' => self::summarize( $run ), 'cursor' => (int) $run['cursor'], 'total' => $total );
		}

		// Collect one background answer that is due a poll.
		$dirty   = false;
		$now     = time();
		$pending = self::pending( $run );
		foreach ( $pending as $i => $p ) {
			if ( $now - (int) $p['polled'] < self::POLL_GAP ) {
				continue;
			}
			$key = TWTAEO_Visibility_Engines::key_for( $p['engine'] );
			if ( $now - (int) $p['submitted'] > self::ASYNC_WAIT_MAX ) {
				$answer          = self::blank_answer( $p );
				$answer['error'] = __( 'No answer within 10 minutes.', 'twt-aeo-ultimate' );
			} elseif ( '' === $key ) {
				$answer          = self::blank_answer( $p );
				$answer['error'] = __( 'No key for this engine.', 'twt-aeo-ultimate' );
			} else {
				$polled = TWTAEO_Visibility_Engines::poll_async( $p['engine'], $key, $p['id'], (array) $p['tools'] );
				if ( 'done' !== $polled['state'] ) {
					$run['allocation']['pending'][ $i ]['polled'] = $now;
					$dirty = true;
					break; // One poll per step; carry on with the queue below.
				}
				$answer = $polled['answer'];
			}
			$answer['latency_ms'] = max( 0, $now - (int) $p['submitted'] ) * 1000;
			unset( $run['allocation']['pending'][ $i ] );
			$run['allocation']['pending'] = array_values( $run['allocation']['pending'] );

			$question = self::find_question( $run, $p['question_id'] );
			$check    = self::new_check( $p['engine'], $p['question_id'], (int) $p['turn'], (int) $p['turn'] > 1 ? (string) $p['asked'] : '', isset( $p['tier'] ) ? $p['tier'] : '' );
			return self::record_answer( $run, $check, $question, (string) $p['asked'], $answer, $key, self::ask_opts( $run ), false );
		}

		$step = self::next_step( $run );
		if ( null === $step ) {
			if ( ! empty( $run['allocation']['pending'] ) ) {
				// Only background answers left: say so, keep the run open.
				if ( $dirty ) {
					self::save_run( $run );
				}
				return array(
					'ok'      => true,
					'done'    => false,
					'waiting' => true,
					'pending' => count( $run['allocation']['pending'] ),
					'run'     => self::summarize( $run ),
					'cursor'  => (int) $run['cursor'],
					'total'   => $total,
				);
			}
			$run['status']      = 'done';
			$run['finished_at'] = $run['finished_at'] ? $run['finished_at'] : self::now_iso();
			self::save_run( $run );
			self::prune_runs( (int) TWTAEO_Visibility_Types::RUNS_KEPT );
			return array( 'ok' => true, 'done' => true, 'run' => self::summarize( $run ), 'cursor' => (int) $run['cursor'], 'total' => $total );
		}

		$state = TWTAEO_Visibility_Budget::check();
		if ( empty( $state['allowed'] ) ) {
			$run['status']  = 'paused';
			$run['message'] = TWTAEO_Visibility_Budget::paused_message( $state );
			self::save_run( $run );
			return array( 'ok' => false, 'paused' => true, 'error' => $run['message'], 'run' => self::summarize( $run ), 'cursor' => (int) $run['cursor'], 'total' => $total );
		}

		$engine = (string) $step['engine'];
		$key    = TWTAEO_Visibility_Engines::key_for( $engine );
		if ( '' === $key ) {
			if ( $dirty ) {
				self::save_run( $run );
			}
			$label = isset( TWTAEO_Visibility_Types::ENGINES[ $engine ]['label'] ) ? TWTAEO_Visibility_Types::ENGINES[ $engine ]['label'] : $engine;
			return array(
				'ok'        => false,
				'needs_key' => true,
				/* translators: %s: engine name */
				'error'     => sprintf( __( 'No key for %s — add it in Settings.', 'twt-aeo-ultimate' ), $label ),
			);
		}

		$question = self::find_question( $run, $step['question_id'] );
		$turn     = isset( $step['turn'] ) ? max( 1, (int) $step['turn'] ) : 1;
		$tier    = TWTAEO_Visibility_Tier::clean_tier( isset( $step['tier'] ) ? $step['tier'] : '' );
		$check    = self::new_check( $engine, (string) $step['question_id'], $turn, '', $tier );
		$ask_opts = self::ask_opts( $run );
		// How hard to ask this engine to work. Reaches the provider as a
		// reasoning dial and a search cap, never as a different model.
		$ask_opts['tier'] = $tier;

		// Journey mode: a later turn asks the engine's own top follow-up from
		// the turn before, with the conversation so far as history.
		$asked = null === $question ? '' : (string) $question['text'];
		if ( null !== $question && $turn > 1 ) {
			$chain = self::conversation( $run, $question, $engine, $turn );
			$last  = end( $chain );
			$asked = $last && ! empty( $last['follow_ups'] ) ? (string) $last['follow_ups'][0] : '';
			$check['asked']      = $asked;
			$ask_opts['history'] = array_map(
				static function ( $t ) {
					return array( 'q' => $t['q'], 'a' => $t['a'] );
				},
				$chain
			);
		}

		$answer = null;
		if ( null === $question ) {
			$check['error'] = __( 'Question missing from the run snapshot.', 'twt-aeo-ultimate' );
		} elseif ( '' === $asked ) {
			$check['error'] = __( 'Nothing to follow up on: the turn before recorded no follow-up question.', 'twt-aeo-ultimate' );
		} elseif ( TWTAEO_Visibility_Engines::is_async( $engine ) ) {
			$sub = TWTAEO_Visibility_Engines::submit_async( $engine, $key, $asked, $ask_opts );
			if ( null === $sub['error'] ) {
				// Out for an answer: note the ticket and move on.
				$run['allocation']['pending'][] = array(
					'question_id' => (string) $step['question_id'],
					'engine'      => $engine,
					'turn'        => $turn,
					'tier'       => $tier,
					'asked'       => $asked,
					'id'          => $sub['id'],
					'tools'       => $sub['tools'],
					'submitted'   => time(),
					'polled'      => time(),
				);
				$run['cursor'] = (int) $run['cursor'] + 1;
				$run['status'] = 'running';
				self::save_run( $run );
				return array(
					'ok'        => true,
					'done'      => false,
					'submitted' => true,
					'pending'   => count( $run['allocation']['pending'] ),
					'followups' => self::followup_count( $run ),
					'run'       => self::summarize( $run ),
					'cursor'    => (int) $run['cursor'],
					'total'     => $total,
				);
			}
			// Refused at submission (bad key, bad request): record it like any failed check.
			$answer          = self::blank_answer( array( 'engine' => $engine, 'tools' => $sub['tools'] ) );
			$answer['error'] = $sub['error'];
		} else {
			$answer = TWTAEO_Visibility_Engines::ask_with_citations( $engine, $key, $asked, $ask_opts );
		}

		return self::record_answer( $run, $check, $question, $asked, $answer, $key, $ask_opts, true );
	}

	/**
	 * Score an answer, store the check, and move the run on: journey turn,
	 * rejected key, budget, finished. Shared by answers that came back at once
	 * and background answers collected later.
	 *
	 * @param array      $run
	 * @param array      $check    From new_check(); may already carry an error.
	 * @param array|null $question
	 * @param string     $asked
	 * @param array|null $answer   ask_with_citations() shape, or null when nothing was asked.
	 * @param string     $key
	 * @param array      $ask_opts Persona and location, for the follow-up call.
	 * @param bool       $advance  Move the cursor (false for a background answer: moved at submission).
	 * @return array step_run() result.
	 */
	private static function record_answer( array $run, array $check, $question, $asked, $answer, $key, array $ask_opts, $advance ) {
		$engine       = (string) $check['engine'];
		$turn         = (int) $check['turn'];
		$key_rejected = false;
		// Google showed no AI answer for this question: a fact about the
		// question, not evidence against the site. Recorded as unavailable
		// (out of every percentage) with the reason, but it was a real,
		// billed search, so it still counts toward the daily cap below.
		$no_ai_answer = is_array( $answer ) && ! empty( $answer['no_ai_answer'] ) && empty( $answer['error'] );
		if ( $no_ai_answer ) {
			$answer['error'] = TWTAEO_Visibility_Google::no_answer_message( $engine );
		}
		unset( $ask_opts['history'] ); // Follow-ups are asked about this answer alone.

		if ( is_array( $answer ) ) {
			$check['latency_ms'] = (int) $answer['latency_ms'];
			$check['cited_urls'] = $answer['cited_urls'];
			$check['excerpt']    = self::excerpt( $answer['text'] );
			$check['answer']     = (string) $answer['text'];
			$check['model']      = (string) $answer['model'];
			$check['tools']      = implode( ',', (array) $answer['tools'] );
			// Kept whether or not Google showed an AI answer: the ranking is a
			// fact about the question either way.
			if ( ! empty( $answer['serp'] ) && is_array( $answer['serp'] ) ) {
				$check['serp'] = self::judge_serp( $answer['serp'] );
			}
			if ( ! empty( $answer['error'] ) ) {
				$check['error'] = (string) $answer['error'];
				// The key itself was refused: every other question for this
				// engine would fail the same way, so skip them this run.
				$key_rejected = TWTAEO_Visibility_Engines::is_key_error( $answer['error'] );
			} else {
				$ctx               = self::verdict_context();
				$judged            = self::judge_verdict( array( 'text' => $answer['text'], 'cited_urls' => $answer['cited_urls'] ), $ctx );
				$check['verdict']          = $judged['verdict'];
				$check['our_urls']         = $judged['our_urls'];
				$check['domains']          = $judged['domains'];
				$check['owned_domains']    = isset( $judged['owned_domains'] ) ? $judged['owned_domains'] : array();
				$check['citation_surface'] = isset( $judged['citation_surface'] ) ? $judged['citation_surface'] : '';
				$check['brand_hits']       = isset( $judged['brand_hits'] ) ? $judged['brand_hits'] : array();
				$check['mentions']         = isset( $judged['mentions'] ) ? $judged['mentions'] : array();
				// The known fact belongs to the original question, not to a follow-up.
				if ( 1 === $turn && ! empty( $question['truth'] ) && is_array( $question['truth'] ) && 'unavailable' !== $check['verdict'] ) {
					$check['accuracy'] = TWTAEO_Visibility_Engines::judge_accuracy( $question['truth'], $answer['text'] );
				}
				// Same engine, same persona, no search. A failure here leaves the
				// verdict alone -- the check stands with its reason beside it.
				if ( '' !== trim( (string) $answer['text'] ) && '' !== $key ) {
					$follow                    = TWTAEO_Visibility_Engines::follow_ups( $engine, $key, (string) $asked, (string) $answer['text'], $ask_opts );
					$check['follow_ups']       = $follow['follow_ups'];
					$check['follow_ups_error'] = $follow['error'];
				}
			}
		}

		self::insert_check( $run['id'], $check );
		if ( $turn > 1 ) {
			$run['journey'][] = $check;
		} else {
			$run['checks'][] = $check;
		}
		if ( $advance ) {
			$run['cursor'] = (int) $run['cursor'] + 1;
		}
		$run['status'] = 'running';

		// Continue the conversation: the next turn goes right after the cursor,
		// so each question's whole conversation finishes before the next
		// question starts. A run stopped halfway (or paused at the daily cap)
		// still holds complete conversations for everything it asked.
		$tier = isset( $run['allocation']['journey'] ) ? (int) $run['allocation']['journey'] : 0;
		if ( $turn <= $tier && null === $check['error'] && ! empty( $check['follow_ups'] ) ) {
			$queue = array_values( (array) $run['queue'] );
			array_splice(
				$queue,
				(int) $run['cursor'],
				0,
				array(
					array(
						'question_id' => (string) $check['question_id'],
						'engine'      => $engine,
						'turn'        => $turn + 1,
					),
				)
			);
			$run['queue'] = $queue;
		}
		if ( $key_rejected ) {
			self::drop_engine( $run, $engine, (int) $run['cursor'] );
		}
		$total          = count( $run['queue'] );
		$run['message'] = self::key_notice( $run );
		if ( 'unavailable' !== $check['verdict'] || $no_ai_answer ) {
			TWTAEO_Visibility_Budget::record( 1 );
		}

		$done = $run['cursor'] >= $total && empty( $run['allocation']['pending'] );
		if ( $done ) {
			$run['status']      = 'done';
			$run['finished_at'] = self::now_iso();
		}
		self::save_run( $run );
		if ( $done ) {
			self::prune_runs( (int) TWTAEO_Visibility_Types::RUNS_KEPT );
			self::announce_finished( $run );
		}

		return array(
			'ok'      => true,
			'done'    => $done,
			'check'   => $check,
			'pending'   => count( (array) ( $run['allocation']['pending'] ?? array() ) ),
			'followups' => self::followup_count( $run ),
			'run'       => self::summarize( $run ),
			'cursor'    => (int) $run['cursor'],
			'total'     => $total,
		);
	}

	/** Queued checks that are follow-up turns (journey mode), not first questions. */
	private static function followup_count( array $run ) {
		$n = 0;
		foreach ( (array) $run['queue'] as $item ) {
			if ( is_array( $item ) && isset( $item['turn'] ) && (int) $item['turn'] > 1 ) {
				++$n;
			}
		}
		return $n;
	}

	/** Background answers still out for a run, oldest first. */
	private static function pending( array $run ) {
		$out = array();
		foreach ( (array) ( $run['allocation']['pending'] ?? array() ) as $p ) {
			if ( is_array( $p ) && ! empty( $p['id'] ) && ! empty( $p['engine'] ) ) {
				$out[] = $p + array( 'turn' => 1, 'tier' => (string) TWTAEO_Visibility_Types::DEFAULT_TIER, 'asked' => '', 'tools' => array(), 'submitted' => 0, 'polled' => 0, 'question_id' => '' );
			}
		}
		return $out;
	}

	/** An answer carrying only an error, for a background ticket that never came back. */
	private static function blank_answer( array $p ) {
		$engine = isset( $p['engine'] ) ? (string) $p['engine'] : '';
		return array(
			'text'          => '',
			'cited_urls'    => array(),
			'searched_urls' => array(),
			'error'         => null,
			'latency_ms'    => 0,
			'model'         => TWTAEO_Visibility_Tier::model_for( $engine, isset( $p['tier'] ) ? $p['tier'] : '' ),
			'tools'         => isset( $p['tools'] ) ? (array) $p['tools'] : array(),
		);
	}

	private static function find_question( array $run, $question_id ) {
		foreach ( (array) $run['questions'] as $q ) {
			if ( is_array( $q ) && isset( $q['id'] ) && (string) $q['id'] === (string) $question_id ) {
				return $q;
			}
		}
		return null;
	}

	/** Persona and location the whole run is asked with. */
	private static function ask_opts( array $run ) {
		$opts = ! empty( $run['persona']['label'] ) ? array( 'persona' => (string) $run['persona']['label'] ) : array();
		if ( ! empty( $run['allocation']['location'] ) && is_array( $run['allocation']['location'] ) ) {
			$opts['location'] = $run['allocation']['location'];
		}
		return $opts;
	}

	/** A check with nothing recorded yet. */
	private static function new_check( $engine, $question_id, $turn, $asked, $tier = null ) {
		$tier = TWTAEO_Visibility_Tier::clean_tier( $tier );
		return array(
			'question_id'      => (string) $question_id,
			'engine'           => (string) $engine,
			'at'               => self::now_iso(),
			'verdict'          => 'unavailable',
			'accuracy'         => 'n/a',
			'cited_urls'       => array(),
			'our_urls'         => array(),
			'domains'          => array(),
			'owned_domains'    => array(),
			'citation_surface' => '',
			'brand_hits'       => array(),
			'mentions'         => array(),
			'excerpt'          => '',
			'answer'           => '',
			'latency_ms'       => 0,
			'error'            => null,
			'model'            => TWTAEO_Visibility_Tier::model_for( $engine, $tier ),
			'tools'            => '',
			'follow_ups'       => array(),
			'follow_ups_error' => null,
			'turn'             => max( 1, (int) $turn ),
			'asked'            => (string) $asked,
			'tier'            => $tier,
			'serp'             => null,
		);
	}

	/**
	 * Mark which parts of Google's results page are the owner's: the first
	 * organic result on one of the site's hosts, the featured snippet, the
	 * local pack. Only the site's own hosts count here: a ranking is about
	 * the site, not about profiles elsewhere.
	 *
	 * @param array $serp From TWTAEO_Visibility_Google::serp_extras().
	 * @return array The same lists plus our_rank, our_url, snippet_ours, local_ours.
	 */
	public static function judge_serp( array $serp ) {
		$identity = TWTAEO_Visibility_Inputs::identity();
		$hosts    = array_values( array_filter( array_map( 'strval', (array) $identity['hosts'] ) ) );
		$ours     = static function ( $url ) use ( $hosts ) {
			$host = TWTAEO_Visibility_Verdict::host_of( (string) $url );
			return '' !== $host && TWTAEO_Visibility_Verdict::is_our_host( $host, $hosts );
		};
		$out = array(
			'organic'      => isset( $serp['organic'] ) && is_array( $serp['organic'] ) ? array_values( $serp['organic'] ) : array(),
			'paa'          => isset( $serp['paa'] ) && is_array( $serp['paa'] ) ? array_values( array_map( 'strval', $serp['paa'] ) ) : array(),
			'snippet'      => isset( $serp['snippet'] ) && is_array( $serp['snippet'] ) ? $serp['snippet'] : null,
			'local'        => isset( $serp['local'] ) && is_array( $serp['local'] ) ? array_values( $serp['local'] ) : array(),
			'our_rank'     => 0,
			'our_url'      => '',
			'snippet_ours' => false,
			'local_ours'   => 0,
		);
		foreach ( $out['organic'] as $row ) {
			if ( is_array( $row ) && $ours( isset( $row['url'] ) ? $row['url'] : '' ) ) {
				$out['our_rank'] = isset( $row['rank'] ) ? (int) $row['rank'] : 0;
				$out['our_url']  = (string) $row['url'];
				break;
			}
		}
		if ( is_array( $out['snippet'] ) ) {
			$out['snippet_ours'] = $ours( isset( $out['snippet']['url'] ) ? $out['snippet']['url'] : '' );
		}
		foreach ( $out['local'] as $row ) {
			if ( is_array( $row ) && '' !== (string) ( $row['url'] ?? '' ) && $ours( $row['url'] ) ) {
				$out['local_ours'] = isset( $row['rank'] ) ? (int) $row['rank'] : 1;
				break;
			}
		}
		return $out;
	}

	/** Stop a running/paused run. Returns the run, or null when unknown. */
	public static function stop_run( $id ) {
		$run = self::get_run( $id );
		if ( ! $run ) {
			return null;
		}
		if ( 'running' === $run['status'] || 'paused' === $run['status'] ) {
			$run['status']      = 'stopped';
			$run['finished_at'] = self::now_iso();
			self::save_run( $run );
			self::announce_finished( $run );
		}
		return $run;
	}

	/**
	 * A run reached a terminal state ('done' or 'stopped').
	 *
	 * Listeners are handed the run whole -- questions, checks, allocation -- so
	 * nothing downstream has to re-read the tables to know what happened. Fired
	 * for a stopped run too: a partial run is still evidence, and a listener that
	 * wants only complete runs can read $run['status'].
	 *
	 * Sample-data runs are announced like any other; a listener that must not act
	 * on invented data checks $run['demo'] (the transmitter does).
	 *
	 * @param array $run The finished run.
	 */
	private static function announce_finished( array $run ) {
		/**
		 * Fires once when an AI Visibility run finishes.
		 *
		 * @param string $run_id Run id.
		 * @param array  $run    The whole run: questions, checks, allocation, status.
		 */
		do_action( 'twtaeo_visibility_run_finished', (string) $run['id'], $run );
	}

	/**
	 * Pause a running run with a message (e.g. the background worker found an
	 * engine's key gone mid-run). Paused runs stay resumable from the board.
	 *
	 * @param string $id
	 * @param string $message
	 * @return array|null The run, or null when it does not exist.
	 */
	public static function pause_run( $id, $message = '' ) {
		$run = self::get_run( $id );
		if ( ! $run ) {
			return null;
		}
		if ( 'running' === $run['status'] ) {
			$run['status']  = 'paused';
			$run['message'] = (string) $message;
			self::save_run( $run );
		}
		return $run;
	}

	/** Keep the newest `$keep` runs; a run still in flight is never pruned. */
	public static function prune_runs( $keep ) {
		global $wpdb;
		if ( ! self::tables_exist() ) {
			return 0;
		}
		$keep = max( 1, (int) $keep );
		$runs = self::runs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table name built from $wpdb->prefix + a class constant; never user input.
		$rows = $wpdb->get_results( "SELECT id, status FROM {$runs} ORDER BY started_at DESC, id DESC", ARRAY_A );
		if ( count( (array) $rows ) <= $keep ) {
			return 0;
		}
		$kept    = 0;
		$removed = 0;
		foreach ( (array) $rows as $row ) {
			if ( $kept < $keep || in_array( $row['status'], array( 'running', 'paused' ), true ) ) {
				$kept++;
				continue;
			}
			self::delete_run( $row['id'] );
			$removed++;
		}
		return $removed;
	}

	/** Delete one run and its checks. */
	public static function delete_run( $id ) {
		global $wpdb;
		$id = (string) $id;
		if ( '' === $id ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables.
		$wpdb->delete( self::checks_table(), array( 'run_id' => $id ), array( '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom tables.
		$wpdb->delete( self::runs_table(), array( 'id' => $id ), array( '%s' ) );
	}

	/* ─────────────────────────── sample data ──────────────────────── */

	/**
	 * "Load sample data": a fabricated, LABELLED run built from the site's real
	 * categories, products and posts so the board looks like their store. All
	 * V1 engines appear regardless of keys — nothing is called. Replaces any
	 * earlier sample; never mixes into a real run.
	 *
	 * @return array Run
	 */
	public static function create_demo_run() {
		self::maybe_create_tables();
		self::delete_demo_runs();

		$alloc            = TWTAEO_Visibility_Types::DEMO_ALLOCATION;
		$alloc['engines'] = TWTAEO_Visibility_Types::ENGINES_V1;
		$input            = TWTAEO_Visibility_Inputs::load( $alloc );
		// Keep the sample readable: a handful of categories/types, a dozen products, a few posts.
		$input['collections'] = array_slice( $input['collections'], 0, 6 );
		$input['types']       = array_slice( $input['types'], 0, 6 );
		$input['products']    = array_slice( $input['products'], 0, 12 );
		$input['posts']       = array_slice( $input['posts'], 0, 8 );
		$input['services']    = array_slice( $input['services'], 0, 6 );

		$questions = self::build_questions( $input, $alloc );
		$hosts     = isset( $input['site']['hosts'] ) ? (array) $input['site']['hosts'] : array();
		$name      = isset( $input['site']['name'] ) ? (string) $input['site']['name'] : '';
		$seed      = preg_replace( '/[^a-z0-9]/i', '', isset( $hosts[0] ) ? (string) $hosts[0] : '' );
		$seed      = '' !== $seed ? substr( $seed, 0, 24 ) : 'sample';

		$run = TWTAEO_Visibility_Sample::build_demo_run(
			$questions,
			TWTAEO_Visibility_Types::ENGINES_V1,
			array( 'hosts' => $hosts, 'site_name' => $name ),
			$seed,
			self::now_iso()
		);
		$run = self::normalize_run( $run );
		$run['demo'] = true;
		if ( '' === (string) $run['id'] ) {
			$run['id'] = 'demo-' . $seed;
		}
		$checks        = $run['checks'];
		$run['checks'] = array();
		self::save_run( $run );
		foreach ( $checks as $c ) {
			self::insert_check( $run['id'], $c );
		}
		$run['checks'] = $checks;
		self::store_summary( $run['id'], self::summarize( $run ) );
		return $run;
	}

	/** Remove every sample run. Real runs are untouched. @return int removed */
	public static function delete_demo_runs() {
		global $wpdb;
		if ( ! self::tables_exist() ) {
			return 0;
		}
		$runs = self::runs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table name built from $wpdb->prefix + a class constant; never user input.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$runs} WHERE demo = 1 OR id LIKE %s", $wpdb->esc_like( 'demo-' ) . '%' ) );
		$n   = 0;
		foreach ( (array) $ids as $id ) {
			self::delete_run( $id );
			$n++;
		}
		return $n;
	}

	/* ─────────────────────────── internals ────────────────────────── */

	/** UTC ISO-8601, second precision. */
	public static function now_iso() {
		return gmdate( 'Y-m-d\TH:i:s\Z' );
	}

	private static function to_sql_datetime( $iso ) {
		$iso = (string) $iso;
		if ( '' === $iso ) {
			return null;
		}
		$ts = strtotime( $iso );
		return false === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
	}

	private static function from_sql_datetime( $sql ) {
		$sql = (string) $sql;
		if ( '' === $sql || '0000-00-00 00:00:00' === $sql ) {
			return null;
		}
		$ts = strtotime( $sql . ' UTC' );
		return false === $ts ? null : gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}

	/** Coerce whatever the pure classes hand back into the canonical run shape. */
	private static function normalize_run( array $run ) {
		$out = array(
			'id'          => isset( $run['id'] ) ? (string) $run['id'] : '',
			'started_at'  => isset( $run['started_at'] ) ? (string) $run['started_at'] : self::now_iso(),
			'finished_at' => ! empty( $run['finished_at'] ) ? (string) $run['finished_at'] : null,
			'allocation'  => isset( $run['allocation'] ) && is_array( $run['allocation'] ) ? $run['allocation'] : array(),
			'questions'   => isset( $run['questions'] ) && is_array( $run['questions'] ) ? array_values( $run['questions'] ) : array(),
			'queue'       => array(),
			'cursor'      => isset( $run['cursor'] ) ? (int) $run['cursor'] : 0,
			'checks'      => array(),
			'journey'     => array(),
			'status'      => isset( $run['status'] ) ? (string) $run['status'] : 'done',
			'message'     => isset( $run['message'] ) && '' !== (string) $run['message'] ? (string) $run['message'] : null,
			'demo'        => ! empty( $run['demo'] ),
			'persona'     => self::run_persona( isset( $run['persona'] ) ? $run['persona'] : null ),
		);
		foreach ( (array) ( isset( $run['queue'] ) ? $run['queue'] : array() ) as $item ) {
			$pair = self::queue_pair( $item );
			if ( $pair ) {
				$out['queue'][] = $pair;
			}
		}
		foreach ( (array) ( isset( $run['checks'] ) ? $run['checks'] : array() ) as $c ) {
			if ( is_array( $c ) ) {
				$out['checks'][] = self::normalize_check( $c );
			}
		}
		foreach ( (array) ( isset( $run['journey'] ) ? $run['journey'] : array() ) as $c ) {
			if ( is_array( $c ) ) {
				$out['journey'][] = self::normalize_check( $c );
			}
		}
		return $out;
	}

	/** Accept { question_id, engine, turn?, tier? } or [ question_id, engine ]. Turn is kept only past 1, tier only when it is not the default. */
	private static function queue_pair( $item ) {
		if ( ! is_array( $item ) ) {
			return null;
		}
		if ( isset( $item['question_id'], $item['engine'] ) ) {
			$pair = array( 'question_id' => (string) $item['question_id'], 'engine' => (string) $item['engine'] );
			if ( isset( $item['turn'] ) && (int) $item['turn'] > 1 ) {
				$pair['turn'] = (int) $item['turn'];
			}
			if ( isset( $item['tier'] ) ) {
				$tier = TWTAEO_Visibility_Tier::clean_tier( $item['tier'] );
				if ( (string) TWTAEO_Visibility_Types::DEFAULT_TIER !== $tier ) {
					$pair['tier'] = $tier;
				}
			}
			return $pair;
		}
		if ( isset( $item[0], $item[1] ) ) {
			return array( 'question_id' => (string) $item[0], 'engine' => (string) $item[1] );
		}
		return null;
	}

	private static function normalize_check( array $c ) {
		$tools = isset( $c['tools'] ) ? $c['tools'] : '';
		if ( is_array( $tools ) ) {
			$tools = implode( ',', $tools );
		}
		return array(
			'question_id' => isset( $c['question_id'] ) ? (string) $c['question_id'] : '',
			'engine'      => isset( $c['engine'] ) ? (string) $c['engine'] : '',
			'at'          => isset( $c['at'] ) ? (string) $c['at'] : self::now_iso(),
			'verdict'     => isset( $c['verdict'] ) && in_array( $c['verdict'], TWTAEO_Visibility_Types::VERDICTS, true ) ? $c['verdict'] : 'unavailable',
			'accuracy'    => isset( $c['accuracy'] ) && in_array( $c['accuracy'], TWTAEO_Visibility_Types::ACCURACIES, true ) ? $c['accuracy'] : 'n/a',
			'cited_urls'  => isset( $c['cited_urls'] ) ? array_values( array_map( 'strval', (array) $c['cited_urls'] ) ) : array(),
			'our_urls'    => isset( $c['our_urls'] ) ? array_values( array_map( 'strval', (array) $c['our_urls'] ) ) : array(),
			'domains'          => isset( $c['domains'] ) ? array_values( array_map( 'strval', (array) $c['domains'] ) ) : array(),
			'owned_domains'    => isset( $c['owned_domains'] ) ? array_values( array_map( 'strval', (array) $c['owned_domains'] ) ) : array(),
			'citation_surface' => isset( $c['citation_surface'] ) && in_array( $c['citation_surface'], TWTAEO_Visibility_Types::CITATION_SURFACES, true ) ? (string) $c['citation_surface'] : '',
			'brand_hits'       => isset( $c['brand_hits'] ) && is_array( $c['brand_hits'] ) ? array_values( array_filter( $c['brand_hits'], 'is_array' ) ) : array(),
			'mentions'         => isset( $c['mentions'] ) && is_array( $c['mentions'] ) ? array_values( array_filter( $c['mentions'], 'is_array' ) ) : array(),
			'excerpt'          => isset( $c['excerpt'] ) ? (string) $c['excerpt'] : '',
			'answer'           => isset( $c['answer'] ) ? self::cap_answer( (string) $c['answer'] ) : '',
			'latency_ms'  => isset( $c['latency_ms'] ) ? (int) $c['latency_ms'] : 0,
			'error'       => isset( $c['error'] ) && '' !== (string) $c['error'] ? (string) $c['error'] : null,
			'model'       => isset( $c['model'] ) ? (string) $c['model'] : '',
			'tools'       => (string) $tools,
			'follow_ups'       => isset( $c['follow_ups'] ) && is_array( $c['follow_ups'] ) ? array_values( array_filter( array_map( 'strval', $c['follow_ups'] ), 'strlen' ) ) : array(),
			'follow_ups_error' => isset( $c['follow_ups_error'] ) && '' !== (string) $c['follow_ups_error'] ? (string) $c['follow_ups_error'] : null,
			'turn'             => isset( $c['turn'] ) ? max( 1, (int) $c['turn'] ) : 1,
			'asked'            => isset( $c['asked'] ) ? (string) $c['asked'] : '',
			'tier'            => TWTAEO_Visibility_Tier::clean_tier( isset( $c['tier'] ) ? $c['tier'] : '' ),
			'serp'            => isset( $c['serp'] ) && is_array( $c['serp'] ) ? $c['serp'] : null,
		);
	}

	/** Upsert the run row (checks are NOT written here) and refresh its summary column. */
	private static function save_run( array $run ) {
		global $wpdb;
		self::maybe_create_tables();
		$data = array(
			'id'          => (string) $run['id'],
			'started_at'  => self::to_sql_datetime( $run['started_at'] ),
			'finished_at' => self::to_sql_datetime( $run['finished_at'] ),
			'status'      => (string) $run['status'],
			'demo'        => ! empty( $run['demo'] ) ? 1 : 0,
			'allocation'  => wp_json_encode( $run['allocation'] ),
			'questions'   => wp_json_encode( $run['questions'] ),
			'queue'       => wp_json_encode( $run['queue'] ),
			'cursor_pos'  => (int) $run['cursor'],
			'message'     => null === $run['message'] ? null : (string) $run['message'],
			'summary'     => wp_json_encode( self::summarize( $run ) ),
			'persona'     => empty( $run['persona'] ) ? null : wp_json_encode( $run['persona'] ),
		);
		$format = array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table; REPLACE = upsert on the PK.
		$wpdb->replace( self::runs_table(), $data, $format );
	}

	private static function store_summary( $id, array $summary ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$wpdb->update( self::runs_table(), array( 'summary' => wp_json_encode( $summary ) ), array( 'id' => (string) $id ), array( '%s' ), array( '%s' ) );
	}

	private static function insert_check( $run_id, array $check ) {
		global $wpdb;
		$c    = self::normalize_check( $check );
		$data = array(
			'run_id'      => (string) $run_id,
			'question_id' => substr( $c['question_id'], 0, 191 ),
			'engine'      => substr( $c['engine'], 0, 16 ),
			'checked_at'  => self::to_sql_datetime( $c['at'] ),
			'verdict'     => $c['verdict'],
			'accuracy'    => $c['accuracy'],
			'cited_urls'  => wp_json_encode( $c['cited_urls'] ),
			'our_urls'    => wp_json_encode( $c['our_urls'] ),
			'domains'          => wp_json_encode( $c['domains'] ),
			'owned_domains'    => wp_json_encode( $c['owned_domains'] ),
			'citation_surface' => $c['citation_surface'],
			'brand_hits'       => wp_json_encode( $c['brand_hits'] ),
			'mentions'         => wp_json_encode( $c['mentions'] ),
			'excerpt'          => $c['excerpt'],
			'answer'           => $c['answer'],
			'latency_ms'       => (int) $c['latency_ms'],
			'error'            => $c['error'],
			'model'            => substr( $c['model'], 0, 64 ),
			'tools'            => substr( $c['tools'], 0, 191 ),
			'follow_ups'       => wp_json_encode( $c['follow_ups'] ),
			'follow_ups_error' => $c['follow_ups_error'],
			'turn'             => (int) $c['turn'],
			'asked'            => $c['asked'],
			'tier'            => $c['tier'],
			'serp'            => null === $c['serp'] ? null : wp_json_encode( $c['serp'] ),
		);
		$format = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		if ( false !== $wpdb->insert( self::checks_table(), $data, $format ) ) {
			return;
		}
		// A table short of a column this code writes (the stored schema version
		// got ahead of the table, e.g. an upgrade interrupted mid-way) rejects
		// every insert, and the check would vanish without a word. Rebuild the
		// schema once and try again; a second failure goes to the error log.
		self::maybe_create_tables( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		if ( false === $wpdb->insert( self::checks_table(), $data, $format ) && class_exists( 'TWTAEO_Logger' ) ) {
			TWTAEO_Logger::error( 'AI Visibility could not record a check.', array( 'db_error' => $wpdb->last_error, 'run_id' => (string) $run_id ) );
		}
	}

	private static function load_checks( $run_id ) {
		global $wpdb;
		$checks = self::checks_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table name built from $wpdb->prefix + a class constant; never user input.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$checks} WHERE run_id = %s ORDER BY id ASC", (string) $run_id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'question_id' => (string) $r['question_id'],
				'engine'      => (string) $r['engine'],
				'at'          => self::from_sql_datetime( $r['checked_at'] ),
				'verdict'     => (string) $r['verdict'],
				'accuracy'    => (string) $r['accuracy'],
				'cited_urls'  => self::json_list( $r['cited_urls'] ),
				'our_urls'    => self::json_list( $r['our_urls'] ),
				'domains'          => self::json_list( $r['domains'] ),
				// Guarded: rows written before DB_VERSION 2 carry no such columns.
				'owned_domains'    => isset( $r['owned_domains'] ) ? self::json_list( $r['owned_domains'] ) : array(),
				'citation_surface' => isset( $r['citation_surface'] ) ? (string) $r['citation_surface'] : '',
				'brand_hits'       => isset( $r['brand_hits'] ) ? self::json_list( $r['brand_hits'] ) : array(),
				// Guarded: rows written before DB_VERSION 3 carry no such column.
				'mentions'         => isset( $r['mentions'] ) ? self::json_list( $r['mentions'] ) : array(),
				'excerpt'          => (string) $r['excerpt'],
				// Guarded: rows written before DB_VERSION 5 kept the excerpt only.
				'answer'           => isset( $r['answer'] ) ? (string) $r['answer'] : '',
				'latency_ms'  => (int) $r['latency_ms'],
				'error'       => ( null === $r['error'] || '' === $r['error'] ) ? null : (string) $r['error'],
				'model'       => (string) $r['model'],
				'tools'       => (string) $r['tools'],
				// Guarded: rows written before DB_VERSION 4 carry no such columns.
				'follow_ups'       => isset( $r['follow_ups'] ) ? self::json_list( $r['follow_ups'] ) : array(),
				'follow_ups_error' => isset( $r['follow_ups_error'] ) && '' !== (string) $r['follow_ups_error'] ? (string) $r['follow_ups_error'] : null,
				// Guarded: rows written before DB_VERSION 6 are all first turns.
				'turn'             => isset( $r['turn'] ) ? max( 1, (int) $r['turn'] ) : 1,
				'asked'            => isset( $r['asked'] ) ? (string) $r['asked'] : '',
				// Guarded: rows written before DB_VERSION 7 were all asked the
				// one way there was, which is what `free` now means.
				'tier'            => isset( $r['tier'] ) ? TWTAEO_Visibility_Tier::clean_tier( $r['tier'] ) : (string) TWTAEO_Visibility_Types::DEFAULT_TIER,
				// Guarded: rows written before DB_VERSION 8 kept no results page.
				'serp'            => isset( $r['serp'] ) && '' !== (string) $r['serp'] ? self::json_assoc( $r['serp'] ) : null,
			);
		}
		return $out;
	}

	private static function row_to_run( array $row ) {
		$queue = array();
		foreach ( (array) self::json_list( $row['queue'] ) as $item ) {
			$pair = self::queue_pair( $item );
			if ( $pair ) {
				$queue[] = $pair;
			}
		}
		$alloc = json_decode( (string) $row['allocation'], true );
		return array(
			'id'          => (string) $row['id'],
			'started_at'  => self::from_sql_datetime( $row['started_at'] ),
			'finished_at' => self::from_sql_datetime( $row['finished_at'] ),
			'allocation'  => is_array( $alloc ) ? $alloc : array(),
			'questions'   => self::json_list( $row['questions'] ),
			'queue'       => $queue,
			'cursor'      => (int) $row['cursor_pos'],
			'checks'      => array(),
			'journey'     => array(),
			'status'      => (string) $row['status'],
			'message'     => ( null === $row['message'] || '' === $row['message'] ) ? null : (string) $row['message'],
			'demo'        => ! empty( $row['demo'] ),
			'persona'     => self::run_persona( isset( $row['persona'] ) ? json_decode( (string) $row['persona'], true ) : null ),
		);
	}

	/**
	 * A run's persona as stored: { id, label }, or null for the baseline.
	 *
	 * @param mixed $p
	 * @return array|null
	 */
	private static function run_persona( $p ) {
		if ( ! is_array( $p ) || empty( $p['label'] ) ) {
			return null;
		}
		$label = sanitize_text_field( (string) $p['label'] );
		if ( '' === $label ) {
			return null;
		}
		return array(
			'id'     => isset( $p['id'] ) && '' !== (string) $p['id'] ? sanitize_title( (string) $p['id'] ) : sanitize_title( $label ),
			'label'  => $label,
			// Which side of the consumer/business line this buyer is on. Kept
			// because it decides the run's plan tiers; '' inherits the site.
			'market' => class_exists( 'TWTAEO_Visibility_Personas' )
				? TWTAEO_Visibility_Personas::clean_market( isset( $p['market'] ) ? $p['market'] : '' )
				: '',
		);
	}

	private static function json_assoc( $json ) {
		$v = json_decode( (string) $json, true );
		return is_array( $v ) ? $v : null;
	}

	private static function json_list( $json ) {
		$v = json_decode( (string) $json, true );
		return is_array( $v ) ? array_values( $v ) : array();
	}

	/* ───────────── seams to the pure classes (with safe fallbacks) ───────── */

	private static function build_questions( array $input, array $alloc ) {
		if ( class_exists( 'TWTAEO_Visibility_Questions' ) ) {
			$q = TWTAEO_Visibility_Questions::build_questions( $input, $alloc );
			return is_array( $q ) ? array_values( $q ) : array();
		}
		return array();
	}

	/**
	 * One question × engine conversation up to (not including) $turn, oldest
	 * first: [ [ turn, q, a, follow_ups ], … ]. Turn 1 is the original question
	 * and its answer; later turns are what journey mode asked.
	 *
	 * @param array  $run
	 * @param array  $question
	 * @param string $engine
	 * @param int    $turn
	 * @return array
	 */
	private static function conversation( array $run, array $question, $engine, $turn ) {
		$chain = array();
		$qid   = (string) $question['id'];
		foreach ( array_merge( (array) $run['checks'], isset( $run['journey'] ) ? (array) $run['journey'] : array() ) as $c ) {
			if ( ! is_array( $c ) || (string) $c['question_id'] !== $qid || (string) $c['engine'] !== (string) $engine ) {
				continue;
			}
			$t = isset( $c['turn'] ) ? max( 1, (int) $c['turn'] ) : 1;
			if ( $t >= $turn || null !== $c['error'] ) {
				continue;
			}
			$chain[ $t ] = array(
				'turn'       => $t,
				'q'          => 1 === $t ? (string) $question['text'] : (string) $c['asked'],
				'a'          => '' !== (string) $c['answer'] ? (string) $c['answer'] : (string) $c['excerpt'],
				'follow_ups' => (array) $c['follow_ups'],
			);
		}
		ksort( $chain );
		return array_values( $chain );
	}

	/**
	 * Take an engine's questions from $from on out of the queue, and note on
	 * the run how many were skipped, for key_notice().
	 *
	 * @param array  $run    Run, changed in place.
	 * @param string $engine
	 * @param int    $from   Queue position to start from (what is before it already ran).
	 */
	private static function drop_engine( array &$run, $engine, $from ) {
		$queue   = array_values( (array) $run['queue'] );
		$kept    = array_slice( $queue, 0, $from );
		$skipped = 0;
		foreach ( array_slice( $queue, $from ) as $item ) {
			if ( is_array( $item ) && isset( $item['engine'] ) && (string) $item['engine'] === (string) $engine ) {
				++$skipped;
				continue;
			}
			$kept[] = $item;
		}
		$run['queue'] = $kept;

		$rejected                        = isset( $run['allocation']['key_rejected'] ) ? (array) $run['allocation']['key_rejected'] : array();
		$rejected[ $engine ]             = ( isset( $rejected[ $engine ] ) ? (int) $rejected[ $engine ] : 0 ) + $skipped;
		$run['allocation']['key_rejected'] = $rejected;
		$run['message']                  = self::key_notice( $run );
	}

	/** "ChatGPT rejected its API key — 24 questions skipped…", or null. */
	private static function key_notice( array $run ) {
		$rejected = isset( $run['allocation']['key_rejected'] ) ? (array) $run['allocation']['key_rejected'] : array();
		if ( ! $rejected ) {
			return null;
		}
		$parts = array();
		foreach ( $rejected as $engine => $skipped ) {
			$label   = isset( TWTAEO_Visibility_Types::ENGINES[ $engine ]['label'] ) ? TWTAEO_Visibility_Types::ENGINES[ $engine ]['label'] : $engine;
			$parts[] = sprintf(
				/* translators: 1: engine name, 2: number of questions. */
				_n( '%1$s rejected its API key, so its remaining %2$d question was skipped.', '%1$s rejected its API key, so its remaining %2$d questions were skipped.', (int) $skipped, 'twt-aeo-ultimate' ),
				$label,
				(int) $skipped
			);
		}

		return implode( ' ', $parts ) . ' ' . __( 'Check the key in Settings; the next run will try it again.', 'twt-aeo-ultimate' );
	}

	private static function next_step( array $run ) {
		if ( class_exists( 'TWTAEO_Visibility_Verdict' ) && method_exists( 'TWTAEO_Visibility_Verdict', 'next_step' ) ) {
			$s = TWTAEO_Visibility_Verdict::next_step( $run );
			return is_array( $s ) ? self::queue_pair( $s ) : null;
		}
		$cursor = max( 0, (int) $run['cursor'] );
		return isset( $run['queue'][ $cursor ] ) ? self::queue_pair( $run['queue'][ $cursor ] ) : null;
	}

	private static function judge_verdict( array $answer, array $ctx ) {
		if ( class_exists( 'TWTAEO_Visibility_Verdict' ) && method_exists( 'TWTAEO_Visibility_Verdict', 'judge_verdict' ) ) {
			$j = TWTAEO_Visibility_Verdict::judge_verdict( $answer, $ctx );
			if ( is_array( $j ) && isset( $j['verdict'] ) ) {
				// Pass every judged field through — this wrapper once returned only
				// verdict/our_urls/domains, which silently emptied owned_domains,
				// citation_surface and brand_hits on every stored check.
				return array(
					'verdict'          => (string) $j['verdict'],
					'our_urls'         => isset( $j['our_urls'] ) ? array_values( (array) $j['our_urls'] ) : array(),
					'domains'          => isset( $j['domains'] ) ? array_values( (array) $j['domains'] ) : array(),
					'owned_domains'    => isset( $j['owned_domains'] ) ? array_values( (array) $j['owned_domains'] ) : array(),
					'citation_surface' => isset( $j['citation_surface'] ) ? (string) $j['citation_surface'] : '',
					'brand_hits'       => isset( $j['brand_hits'] ) && is_array( $j['brand_hits'] ) ? array_values( $j['brand_hits'] ) : array(),
					'mentions'         => isset( $j['mentions'] ) && is_array( $j['mentions'] ) ? array_values( $j['mentions'] ) : array(),
				);
			}
		}
		// Fallback: host match only (no name matching without the pure class).
		$our = array();
		$dom = array();
		foreach ( (array) $answer['cited_urls'] as $u ) {
			$h = TWTAEO_Visibility_Inputs::host_of( $u );
			if ( '' === $h ) {
				continue;
			}
			if ( ! in_array( $h, $dom, true ) ) {
				$dom[] = $h;
			}
			foreach ( (array) $ctx['hosts'] as $ours ) {
				if ( $h === $ours || ( '' !== $ours && substr( $h, -strlen( '.' . $ours ) ) === '.' . $ours ) ) {
					$our[] = $u;
					break;
				}
			}
		}
		return array( 'verdict' => ! empty( $our ) ? 'cited' : 'absent', 'our_urls' => $our, 'domains' => $dom );
	}

	private static function summarize( array $run ) {
		if ( class_exists( 'TWTAEO_Visibility_Verdict' ) && method_exists( 'TWTAEO_Visibility_Verdict', 'summarize_run' ) ) {
			$s = TWTAEO_Visibility_Verdict::summarize_run( $run );
			if ( is_array( $s ) ) {
				$s['persona']  = isset( $run['persona'] ) ? $run['persona'] : null;
				$s['journey']  = isset( $run['allocation']['journey'] ) ? (int) $run['allocation']['journey'] : 0;
				$s['turns']    = count( (array) ( isset( $run['journey'] ) ? $run['journey'] : array() ) );
				$s['location'] = ! empty( $run['allocation']['location'] ) ? $run['allocation']['location'] : null;
				$s['scope']    = self::clean_scope( isset( $run['allocation']['scope'] ) ? $run['allocation']['scope'] : '' );
				$s['service_place'] = isset( $run['allocation']['service_place'] ) ? (string) $run['allocation']['service_place'] : null;
				return $s;
			}
		}
		$all      = (array) $run['checks'];
		$answered = 0;
		$cited    = 0;
		$named    = 0;
		$wrong    = 0;
		foreach ( $all as $c ) {
			if ( 'unavailable' !== $c['verdict'] ) {
				$answered++;
				if ( 'cited' === $c['verdict'] ) {
					$cited++;
				}
				if ( 'cited' === $c['verdict'] || 'named' === $c['verdict'] ) {
					$named++;
				}
			}
			if ( 'wrong' === $c['accuracy'] ) {
				$wrong++;
			}
		}
		return array(
			'id'          => $run['id'],
			'started_at'  => $run['started_at'],
			'finished_at' => $run['finished_at'],
			'status'      => $run['status'],
			'demo'        => ! empty( $run['demo'] ),
			'checks'      => count( $all ),
			'cited_pct'   => $answered ? (int) round( $cited / $answered * 100 ) : 0,
			'named_pct'   => $answered ? (int) round( $named / $answered * 100 ) : 0,
			'wrong'       => $wrong,
			'by_engine'   => array(),
			'persona'     => isset( $run['persona'] ) ? $run['persona'] : null,
			'journey'     => isset( $run['allocation']['journey'] ) ? (int) $run['allocation']['journey'] : 0,
			'turns'       => count( (array) ( isset( $run['journey'] ) ? $run['journey'] : array() ) ),
			'location'    => ! empty( $run['allocation']['location'] ) ? $run['allocation']['location'] : null,
			'scope'       => self::clean_scope( isset( $run['allocation']['scope'] ) ? $run['allocation']['scope'] : '' ),
			'service_place' => isset( $run['allocation']['service_place'] ) ? (string) $run['allocation']['service_place'] : null,
		);
	}

	/** The full answer, capped at ANSWER_MAX characters. */
	private static function cap_answer( $text ) {
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > TWTAEO_Visibility_Types::ANSWER_MAX ) {
			return mb_substr( $text, 0, TWTAEO_Visibility_Types::ANSWER_MAX );
		}
		return strlen( $text ) > TWTAEO_Visibility_Types::ANSWER_MAX ? substr( $text, 0, TWTAEO_Visibility_Types::ANSWER_MAX ) : $text;
	}

	private static function excerpt( $text ) {
		if ( class_exists( 'TWTAEO_Visibility_Verdict' ) && method_exists( 'TWTAEO_Visibility_Verdict', 'excerpt_of' ) ) {
			return (string) TWTAEO_Visibility_Verdict::excerpt_of( $text );
		}
		$t = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $t ) > 300 ) {
			return rtrim( mb_substr( $t, 0, 299 ) ) . '…';
		}
		return strlen( $t ) > 300 ? rtrim( substr( $t, 0, 299 ) ) . '…' : $t;
	}

	/* ─────────────────────── pages that might be us ───────────────────── */

	/**
	 * What share_of_voice() and the "Is this you?" notice judge pages with:
	 * our handles (the names we go by, in web-address form), every property
	 * we own, and the pages the merchant already said are not theirs.
	 *
	 * @return array [ handles[], properties[], not_me[] ]
	 */
	public static function about_context() {
		if ( ! class_exists( 'TWTAEO_Visibility_Brands' ) ) {
			return array( 'handles' => array(), 'properties' => array(), 'not_me' => array() );
		}
		$ctx   = self::verdict_context();
		$names = (array) $ctx['names'];
		foreach ( (array) $ctx['items'] as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$names[] = isset( $item['label'] ) ? (string) $item['label'] : '';
			foreach ( (array) ( isset( $item['phrases'] ) ? $item['phrases'] : array() ) as $ph ) {
				$names[] = is_array( $ph ) && isset( $ph['text'] ) ? (string) $ph['text'] : '';
			}
		}
		$settings = self::get_settings();
		return array(
			'handles'    => TWTAEO_Visibility_Brands::handles( $names ),
			'properties' => (array) $ctx['properties'],
			'not_me'     => isset( $settings['not_me'] ) ? (array) $settings['not_me'] : array(),
		);
	}

	/**
	 * Cited pages in a run, sorted into the two lists the board shows:
	 * `candidates` (listings that look like ours — ask) and `about` (pages
	 * other people wrote about us). Each page counted once per answer.
	 *
	 * @param array      $run Run with checks.
	 * @param array|null $ctx about_context(), or null to build it.
	 * @return array [ candidates => Row[], about => Row[] ], Row = [ url, host, count, engines[] ]
	 */
	public static function pages_about_us( array $run, $ctx = null ) {
		$ctx = is_array( $ctx ) ? $ctx : self::about_context();
		$out = array( 'candidates' => array(), 'about' => array() );
		if ( empty( $ctx['handles'] ) || ! empty( $run['demo'] ) ) {
			return $out;
		}
		$all   = array_merge(
			isset( $run['checks'] ) ? (array) $run['checks'] : array(),
			isset( $run['journey'] ) ? (array) $run['journey'] : array()
		);
		$lists = array( 'candidates' => array(), 'about' => array() );
		foreach ( $all as $c ) {
			if ( ! is_array( $c ) ) {
				continue;
			}
			$engine = isset( $c['engine'] ) ? (string) $c['engine'] : '';
			$seen   = array();
			foreach ( isset( $c['cited_urls'] ) ? (array) $c['cited_urls'] : array() as $u ) {
				$kind = TWTAEO_Visibility_Brands::classify_cited( $u, $ctx['handles'], $ctx['properties'], $ctx['not_me'] );
				if ( 'candidate' === $kind ) {
					$list = 'candidates';
					$key  = TWTAEO_Visibility_Brands::page_key( $u, $ctx['handles'] );
				} elseif ( 'about' === $kind ) {
					$list = 'about';
					$p    = TWTAEO_Visibility_Brands::normalize_property( $u, 'site' );
					$key  = $p ? 'https://' . $p['host'] . $p['path'] : '';
				} else {
					continue;
				}
				if ( '' === $key || isset( $seen[ $list . $key ] ) ) {
					continue;
				}
				$seen[ $list . $key ] = true;
				if ( ! isset( $lists[ $list ][ $key ] ) ) {
					$lists[ $list ][ $key ] = array(
						'url'     => $key,
						'host'    => (string) wp_parse_url( $key, PHP_URL_HOST ),
						'count'   => 0,
						'engines' => array(),
					);
				}
				++$lists[ $list ][ $key ]['count'];
				if ( '' !== $engine && ! in_array( $engine, $lists[ $list ][ $key ]['engines'], true ) ) {
					$lists[ $list ][ $key ]['engines'][] = $engine;
				}
			}
		}
		foreach ( $lists as $name => $rows ) {
			$rows = array_values( $rows );
			usort(
				$rows,
				static function ( $a, $b ) {
					if ( $a['count'] !== $b['count'] ) {
						return $b['count'] - $a['count'];
					}
					return strcmp( $a['url'], $b['url'] );
				}
			);
			$out[ $name ] = $rows;
		}
		return $out;
	}

	/**
	 * Judge every answered check again against what counts as us today.
	 * Nothing is asked: the stored answer and its cited links are re-read,
	 * so registering a page you own corrects past runs for free. The
	 * accuracy mark (a separate judgement) and the answer stay as they were.
	 *
	 * @param string $run_id One run, or '' for every kept run.
	 * @return int Checks whose verdict changed.
	 */
	public static function rescore_runs( $run_id = '' ) {
		global $wpdb;
		if ( ! self::tables_exist() ) {
			return 0;
		}
		$ctx    = self::verdict_context();
		$checks = self::checks_table();
		$runs   = self::runs_table();
		if ( '' !== (string) $run_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table names built from $wpdb->prefix + class constants; never user input.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.id, c.run_id, c.verdict, c.error, c.cited_urls, c.answer, c.excerpt FROM {$checks} c INNER JOIN {$runs} r ON r.id = c.run_id WHERE r.demo = 0 AND c.run_id = %s", (string) $run_id ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table names built from $wpdb->prefix + class constants; never user input.
			$rows = $wpdb->get_results( "SELECT c.id, c.run_id, c.verdict, c.error, c.cited_urls, c.answer, c.excerpt FROM {$checks} c INNER JOIN {$runs} r ON r.id = c.run_id WHERE r.demo = 0", ARRAY_A );
		}
		$changed = 0;
		$touched = array();
		foreach ( (array) $rows as $r ) {
			// An errored or unanswered check has nothing to re-read.
			if ( 'unavailable' === $r['verdict'] || ( null !== $r['error'] && '' !== $r['error'] ) ) {
				continue;
			}
			$text   = '' !== (string) $r['answer'] ? (string) $r['answer'] : (string) $r['excerpt'];
			$judged = self::judge_verdict( array( 'text' => $text, 'cited_urls' => self::json_list( $r['cited_urls'] ) ), $ctx );
			if ( $judged['verdict'] !== $r['verdict'] ) {
				++$changed;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$wpdb->update(
				$checks,
				array(
					'verdict'          => $judged['verdict'],
					'our_urls'         => wp_json_encode( $judged['our_urls'] ),
					'domains'          => wp_json_encode( $judged['domains'] ),
					'owned_domains'    => wp_json_encode( isset( $judged['owned_domains'] ) ? $judged['owned_domains'] : array() ),
					'citation_surface' => isset( $judged['citation_surface'] ) ? (string) $judged['citation_surface'] : '',
					'brand_hits'       => wp_json_encode( isset( $judged['brand_hits'] ) ? $judged['brand_hits'] : array() ),
					'mentions'         => wp_json_encode( isset( $judged['mentions'] ) ? $judged['mentions'] : array() ),
				),
				array( 'id' => (int) $r['id'] ),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			$touched[ (string) $r['run_id'] ] = true;
		}
		foreach ( array_keys( $touched ) as $id ) {
			$run = self::get_run( $id );
			if ( $run ) {
				self::store_summary( $id, self::summarize( $run ) );
			}
		}
		return $changed;
	}

	/**
	 * The merchant confirmed a cited page is theirs: add it to the company's
	 * owned pages, forget any earlier "not me" for it, and re-score every
	 * kept run.
	 *
	 * @param string $url Page address (page_key() form).
	 * @return array|WP_Error [ added: bool, changed: int ]
	 */
	public static function claim_page( $url ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $url || ! class_exists( 'TWTAEO_Visibility_Brands' ) || null === TWTAEO_Visibility_Brands::normalize_property( $url, 'profile' ) ) {
			return new WP_Error( 'twtaeo_vis_page', __( 'That address cannot be registered as a page you own.', 'twt-aeo-ultimate' ) );
		}
		$settings = self::get_settings();
		$urls     = isset( $settings['company_urls'] ) ? (array) $settings['company_urls'] : array();
		$added    = ! in_array( $url, $urls, true );
		if ( $added ) {
			if ( count( $urls ) >= TWTAEO_Visibility_Brands::MAX_URLS ) {
				return new WP_Error( 'twtaeo_vis_full', __( 'Your company already has the most pages it can register. Remove one under “What counts as you” first.', 'twt-aeo-ultimate' ) );
			}
			$urls[] = $url;
		}
		self::save_settings(
			array(
				'company_urls' => $urls,
				'not_me'       => array_values( array_diff( isset( $settings['not_me'] ) ? (array) $settings['not_me'] : array(), array( $url ) ) ),
			)
		);
		return array(
			'added'   => $added,
			'changed' => self::rescore_runs(),
		);
	}

	/** The merchant said a cited page is not theirs: never ask about it again. */
	public static function disown_page( $url ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $url ) {
			return;
		}
		$settings = self::get_settings();
		$not_me   = isset( $settings['not_me'] ) ? (array) $settings['not_me'] : array();
		$not_me[] = $url;
		self::save_settings( array( 'not_me' => $not_me ) );
	}

	/**
	 * The names and hosts a verdict is judged against: the site's hosts, its
	 * name, each host's first label ("example" from example.com) and the
	 * brands it carries.
	 */
	private static function verdict_context() {
		$identity = TWTAEO_Visibility_Inputs::identity();
		$hosts    = (array) $identity['hosts'];
		$names    = array();
		if ( '' !== trim( (string) $identity['name'] ) ) {
			$names[] = trim( (string) $identity['name'] );
		}
		foreach ( $hosts as $h ) {
			$labels = explode( '.', (string) $h );
			if ( isset( $labels[0] ) && 'www' === $labels[0] ) {
				array_shift( $labels );
			}
			$first = isset( $labels[0] ) ? $labels[0] : '';
			if ( '' !== $first && count( $labels ) > 1 ) {
				$names[] = str_replace( '-', ' ', $first );
				$names[] = $first;
			}
		}
		foreach ( (array) $identity['brands'] as $b ) {
			$b = trim( (string) $b );
			if ( '' !== $b ) {
				$names[] = $b;
			}
		}
		$uniq = array();
		foreach ( $names as $n ) {
			if ( '' !== $n && ! in_array( $n, $uniq, true ) ) {
				$uniq[] = $n;
			}
		}
		$company_urls = isset( $identity['company_urls'] ) ? (array) $identity['company_urls'] : array();
		$items        = isset( $identity['brand_items'] ) ? (array) $identity['brand_items'] : array();
		$properties   = class_exists( 'TWTAEO_Visibility_Brands' )
			? TWTAEO_Visibility_Brands::all_properties( $hosts, $company_urls, $items, (string) $identity['name'] )
			: array();

		return array(
			'hosts'      => $hosts,
			'names'      => $uniq,
			'properties' => $properties,
			'items'      => $items,
		);
	}

	/**
	 * Owned-profile URLs, keeping only what can actually be matched later. A URL
	 * with no path is dropped: bare `linkedin.com` would book every LinkedIn
	 * citation on the internet as ours, inflating the score exactly as
	 * dishonestly as the old host-only rule deflated it.
	 *
	 * @param mixed $urls Raw list, or newline/comma separated text.
	 * @return string[]
	 */
	public static function clean_property_urls( $urls ) {
		if ( is_string( $urls ) ) {
			$urls = preg_split( '/[\r\n,]+/', $urls );
		}
		$out = array();
		if ( ! class_exists( 'TWTAEO_Visibility_Brands' ) ) {
			return $out;
		}
		foreach ( (array) $urls as $u ) {
			$u = esc_url_raw( trim( (string) $u ) );
			if ( '' === $u ) {
				continue;
			}
			if ( null === TWTAEO_Visibility_Brands::normalize_property( $u, 'profile' ) ) {
				continue;
			}
			if ( ! in_array( $u, $out, true ) ) {
				$out[] = $u;
			}
			if ( count( $out ) >= TWTAEO_Visibility_Brands::MAX_URLS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Brand items, sanitised field by field before the pure normaliser prunes
	 * whatever could never match.
	 *
	 * @param mixed $items Raw items.
	 * @return array Item[].
	 */
	public static function clean_brand_items( $items ) {
		if ( ! class_exists( 'TWTAEO_Visibility_Brands' ) ) {
			return array();
		}
		$clean = array();
		foreach ( (array) $items as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$phrases = isset( $raw['phrases'] ) ? $raw['phrases'] : array();
			if ( is_string( $phrases ) ) {
				$phrases = preg_split( '/\r\n|\r|\n/', $phrases );
			}
			$urls = isset( $raw['urls'] ) ? $raw['urls'] : array();
			if ( is_string( $urls ) ) {
				$urls = preg_split( '/[\r\n,]+/', $urls );
			}
			$clean[] = array(
				'label'   => sanitize_text_field( (string) ( isset( $raw['label'] ) ? $raw['label'] : '' ) ),
				'phrases' => array_map( 'sanitize_text_field', array_map( 'strval', (array) $phrases ) ),
				'urls'    => self::clean_property_urls( $urls ),
				'enabled' => ! isset( $raw['enabled'] ) || (bool) $raw['enabled'],
			);
		}
		return TWTAEO_Visibility_Brands::normalize_items( $clean );
	}
}
