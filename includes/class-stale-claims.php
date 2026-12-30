<?php
/**
 * Stale Claims: finds retired wording wherever the site still says it.
 *
 * Update notes (TWTAEO_Update_Notes) can carry the old wording they replace.
 * This class looks for that wording in page content, FAQ blocks, saved FAQ
 * schema, SEO titles and descriptions, share text, page builder data, term
 * descriptions and the company profile, and lists each hit with a link to fix
 * it. Everything runs in PHP on the site; nothing is sent anywhere.
 *
 * Three triggers:
 *  - A note with old wording is saved: the whole site is scanned for that
 *    wording, in the background.
 *  - Any post is saved: that post is checked against every phrase, during the
 *    save, so a fixed page leaves the list at once.
 *  - Once a week, and on "Scan now": every phrase against everything.
 *
 * A scan goes phrase by phrase. SQL LIKE picks the few rows that could match;
 * TWTAEO_Stale_Matcher decides in PHP. Batches stop at the host's time and
 * memory budget and continue through Action Scheduler or WP-Cron.
 *
 * TWTAEO_Price_Conflicts adds to the index the prices an owner ruled out. Those
 * are found by name and amount instead of by wording.
 *
 * Results are for wp-admin only and are never printed on the site.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Stale_Claims {

	const TABLE      = 'twtaeo_stale_matches';
	const DB_VERSION = '1';
	const OPTION_DB  = 'twtaeo_stale_db';
	const INDEX      = 'twtaeo_stale_phrases';
	const STATE      = 'twtaeo_stale_scan';
	const LOCK       = 'twtaeo_stale_lock';

	const HOOK_BATCH  = 'twtaeo_stale_batch';
	const HOOK_WEEKLY = 'twtaeo_stale_weekly';
	const AS_GROUP    = 'twt-aeo-stale-claims';

	const BATCH        = 100;
	const MAX_SECONDS  = 20;
	const LARGE_SITE   = 50000;
	const SLICE        = 900;  // Seconds a large site's weekly scan runs per night.
	const KEEP_DAYS    = 90;
	const LOCK_SECONDS = 180;

	const STAGES = array( 'posts', 'meta', 'aioseo', 'terms', 'options', 'recheck' );

	/** Set when notes changed and the phrase index has to be rebuilt. */
	private static $dirty = false;

	/** Posts whose scanned meta changed during this request. @var array<int,int> */
	private static $queued = array();

	/** Whether a scanned option changed during this request. */
	private static $options_changed = false;

	private function __construct() {}

	public static function register_hooks() {
		if ( ! self::is_active() ) {
			// Settings can switch the check back on in the same request.
			add_action( 'twtaeo_update_notes_settings_saved', array( __CLASS__, 'on_settings_saved' ) );
			return;
		}

		add_action( 'wp_after_insert_post', array( __CLASS__, 'on_post_saved' ), 20, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status_change' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'on_post_deleted' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_meta_change' ), 20, 3 );
		}
		add_action( 'edited_term', array( __CLASS__, 'on_term_saved' ) );
		add_action( 'created_term', array( __CLASS__, 'on_term_saved' ) );
		add_action( 'delete_term', array( __CLASS__, 'on_term_deleted' ) );
		foreach ( array_keys( self::option_fields() ) as $option ) {
			add_action( "add_option_{$option}", array( __CLASS__, 'on_option_change' ) );
			add_action( "update_option_{$option}", array( __CLASS__, 'on_option_change' ) );
		}
		add_action( 'shutdown', array( __CLASS__, 'settle' ), 5 );

		add_action( self::HOOK_BATCH, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::HOOK_WEEKLY, array( __CLASS__, 'run_weekly' ) );
		add_action( 'admin_init', array( __CLASS__, 'keep_scheduled' ) );
		add_action( 'twtaeo_update_notes_settings_saved', array( __CLASS__, 'on_settings_saved' ) );
	}

	/** On when both the Update Notes module and its stale claim check are. */
	public static function is_active() {
		return TWTAEO_Update_Notes::is_active() && TWTAEO_Update_Notes::settings( 'stale' );
	}

	/** Whether the current user may see the report, scan and change settings. */
	public static function can_manage() {
		return current_user_can( class_exists( 'TWTAEO_Roles' ) ? TWTAEO_Roles::CAP : 'manage_options' );
	}

	// ── Table ────────────────────────────────────────────────────────────────

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function maybe_create_table() {
		global $wpdb;
		if ( get_option( self::OPTION_DB ) === self::DB_VERSION ) {
			return;
		}
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			match_key char(32) NOT NULL,
			phrase_hash char(32) NOT NULL,
			source_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			entry_id varchar(12) NOT NULL DEFAULT '',
			object_type varchar(20) NOT NULL DEFAULT 'post',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			location varchar(30) NOT NULL DEFAULT '',
			field_key varchar(100) NOT NULL DEFAULT '',
			snippet varchar(300) NOT NULL DEFAULT '',
			severity tinyint(1) NOT NULL DEFAULT 2,
			status varchar(10) NOT NULL DEFAULT 'open',
			first_seen datetime NOT NULL,
			last_seen datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY match_key (match_key),
			KEY status_severity (status,severity),
			KEY object (object_type,object_id),
			KEY phrase_hash (phrase_hash)
		) {$charset};" );
		update_option( self::OPTION_DB, self::DB_VERSION, false );
	}

	// ── What is scanned ──────────────────────────────────────────────────────

	/**
	 * Post meta that states facts to visitors, search engines or AI: key => location.
	 *
	 * @return array<string,string>
	 */
	public static function meta_keys() {
		$keys = array(
			'_twtaeo_custom_schemas'           => 'faq_schema',
			'_twtaeo_product_faqs'             => 'faq_schema',
			'_twtaeo_service_schema'           => 'schema',
			'_twtaeo_contact_schema'           => 'schema',
			'_twtaeo_meta_description'         => 'meta_description',
			'_yoast_wpseo_metadesc'            => 'meta_description',
			'rank_math_description'            => 'meta_description',
			'_seopress_titles_desc'            => 'meta_description',
			'_aioseop_description'             => 'meta_description',
			'_twtaeo_seo_title'                => 'seo_title',
			'_yoast_wpseo_title'               => 'seo_title',
			'rank_math_title'                  => 'seo_title',
			'_seopress_titles_title'           => 'seo_title',
			'_twtaeo_og_title'                 => 'og_title',
			'_yoast_wpseo_opengraph-title'     => 'og_title',
			'_yoast_wpseo_twitter-title'       => 'og_title',
			'rank_math_facebook_title'         => 'og_title',
			'rank_math_twitter_title'          => 'og_title',
			'_seopress_social_fb_title'        => 'og_title',
			'_seopress_social_twitter_title'   => 'og_title',
			'_twtaeo_og_description'           => 'og_description',
			'_yoast_wpseo_opengraph-description' => 'og_description',
			'_yoast_wpseo_twitter-description' => 'og_description',
			'rank_math_facebook_description'   => 'og_description',
			'rank_math_twitter_description'    => 'og_description',
			'_seopress_social_fb_desc'         => 'og_description',
			'_seopress_social_twitter_desc'    => 'og_description',
			'_elementor_data'                  => 'page_builder',
		);
		foreach ( preg_split( '/\n/', (string) TWTAEO_Update_Notes::settings( 'meta_keys' ), -1, PREG_SPLIT_NO_EMPTY ) as $key ) {
			$keys += array( $key => 'custom_field' );
		}

		/**
		 * Post meta keys the stale claim check reads, as key => location. Add a
		 * page builder's key as 'page_builder' or a field of your own as
		 * 'custom_field'.
		 *
		 * @param array<string,string> $keys
		 */
		$keys = (array) apply_filters( 'twtaeo_stale_scan_meta_keys', $keys );
		unset( $keys[ TWTAEO_Update_Notes::META ], $keys[ TWTAEO_Update_Notes::META_OLD ] );
		return $keys;
	}

	/** Options that describe the business: option => fields, or true for the whole value. */
	private static function option_fields() {
		return array(
			'twtaeo_company'    => array( 'name', 'legal_name', 'description' ),
			'twtaeo_local_pack' => array( 'business_name', 'description', 'price_range', 'area_served' ),
			'blogdescription'   => true,
		);
	}

	/** Post types that are searched: the module's, plus synced patterns, which print on many pages. */
	public static function scan_types() {
		return array_values( array_unique( array_merge( (array) TWTAEO_Update_Notes::settings( 'post_types' ), array( 'wp_block' ) ) ) );
	}

	/** Names for the report. */
	public static function location_label( $location ) {
		$labels = array(
			'content'           => __( 'Page text', 'twt-aeo-ultimate' ),
			'store'             => __( 'Price in your store', 'twt-aeo-ultimate' ),
			'title'             => __( 'Title', 'twt-aeo-ultimate' ),
			'excerpt'           => __( 'Excerpt', 'twt-aeo-ultimate' ),
			'short_description' => __( 'Product short description', 'twt-aeo-ultimate' ),
			'faq_block'         => __( 'FAQ on the page', 'twt-aeo-ultimate' ),
			'faq_schema'        => __( 'Saved FAQ schema', 'twt-aeo-ultimate' ),
			'schema'            => __( 'Saved schema', 'twt-aeo-ultimate' ),
			'seo_title'         => __( 'SEO title', 'twt-aeo-ultimate' ),
			'meta_description'  => __( 'Meta description', 'twt-aeo-ultimate' ),
			'og_title'          => __( 'Share title', 'twt-aeo-ultimate' ),
			'og_description'    => __( 'Share description', 'twt-aeo-ultimate' ),
			'page_builder'      => __( 'Page builder text', 'twt-aeo-ultimate' ),
			'custom_field'      => __( 'Custom field', 'twt-aeo-ultimate' ),
			'term_description'  => __( 'Category or tag description', 'twt-aeo-ultimate' ),
			'company_profile'   => __( 'Business details', 'twt-aeo-ultimate' ),
		);
		return $labels[ $location ] ?? $location;
	}

	/**
	 * Every place a post states facts, as normalized text.
	 *
	 * @param WP_Post $post
	 * @return array<int,array{0:string,1:string,2:string}> Location, field key, text.
	 */
	public static function post_fields( $post ) {
		$out = array();
		foreach ( self::raw_fields( $post ) as $field ) {
			$field[2] = TWTAEO_Stale_Matcher::normalize( $field[2] );
			if ( '' !== $field[2] ) {
				$out[] = $field;
			}
		}
		return $out;
	}

	/** The same places, with the HTML still in. */
	public static function raw_fields( $post ) {
		$fields = array(
			array( 'title', '', $post->post_title ),
			array( 'product' === $post->post_type ? 'short_description' : 'excerpt', '', $post->post_excerpt ),
		);

		// With Elementor, the page is _elementor_data; post_content is a copy
		// that can lag behind and is not what visitors see.
		$elementor = 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) && get_post_meta( $post->ID, '_elementor_data', true );
		if ( ! $elementor ) {
			$text = self::split_content( (string) $post->post_content );
			$fields[] = array( 'content', '', $text['content'] );
			$fields[] = array( 'faq_block', '', $text['faq'] );
		}

		foreach ( self::meta_keys() as $key => $location ) {
			if ( '_elementor_data' === $key && ! $elementor ) {
				continue;
			}
			$value = get_post_meta( $post->ID, $key, true );
			if ( '' === $value || array() === $value || null === $value ) {
				continue;
			}
			if ( '_twtaeo_custom_schemas' === $key ) {
				$schemas = is_string( $value ) ? json_decode( $value, true ) : $value;
				$schemas = is_array( $schemas ) ? $schemas : array();
				$fields[] = array( 'faq_schema', $key, self::flatten( $schemas['FAQPage'] ?? array() ) );
				unset( $schemas['FAQPage'] );
				$fields[] = array( 'schema', $key, self::flatten( $schemas ) );
				continue;
			}
			$fields[] = array( $location, (string) $key, self::flatten( $value ) );
		}

		foreach ( self::aioseo_fields( $post->ID ) as $field ) {
			$fields[] = $field;
		}
		return $fields;
	}

	/** Post content as HTML, with FAQ and accordion blocks apart from the rest. */
	private static function split_content( $content ) {
		$out = array(
			'content' => '',
			'faq'     => '',
		);
		if ( ! has_blocks( $content ) ) {
			$out['content'] = $content;
			return $out;
		}
		self::walk_blocks( parse_blocks( $content ), 'content', $out );
		return $out;
	}

	private static function walk_blocks( array $blocks, $bucket, array &$out ) {
		foreach ( $blocks as $block ) {
			$name  = (string) $block['blockName'];
			$into  = preg_match( '/faq|accordion|toggle|\bdetails\b/i', $name ) ? 'faq' : $bucket;
			$inner = 0;
			$html  = '';
			foreach ( (array) $block['innerContent'] as $piece ) {
				if ( is_string( $piece ) ) {
					$html         .= $piece;
					$out[ $into ] .= $piece;
				} elseif ( isset( $block['innerBlocks'][ $inner ] ) ) {
					self::walk_blocks( array( $block['innerBlocks'][ $inner++ ] ), $into, $out );
				}
			}
			// A block drawn by PHP keeps its text in its attributes.
			if ( '' !== $name && 0 !== strpos( $name, 'core/' ) && ! empty( $block['attrs'] ) && '' === trim( wp_strip_all_tags( $html ) ) ) {
				$out[ $into ] .= ' ' . self::flatten( $block['attrs'] ) . ' ';
			}
			$out[ $into ] .= "\n";
		}
	}

	/**
	 * The text inside stored data: JSON, arrays or a plain string. Pieces are
	 * joined by a bar so a phrase never matches across two fields.
	 *
	 * @param mixed $value
	 * @return string HTML or text, not normalized yet.
	 */
	private static function flatten( $value ) {
		if ( is_string( $value ) ) {
			$first = substr( ltrim( $value ), 0, 1 );
			if ( '{' !== $first && '[' !== $first ) {
				return $value;
			}
			$json = json_decode( $value, true );
			if ( ! is_array( $json ) ) {
				return $value;
			}
			$value = $json;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}
		$out = array();
		self::collect_strings( $value, $out );
		return implode( ' | ', $out );
	}

	/** The currency sign of an Elementor price widget. */
	public static function elementor_symbol( array $value ) {
		$symbols = array( 'dollar' => '$', 'euro' => '€', 'pound' => '£', 'yen' => '¥', 'rupee' => '₨', 'indian_rupee' => '₹', 'won' => '₩', 'real' => 'R$', 'shekel' => '₪', 'ruble' => '₽', 'lira' => '₺', 'franc' => '₣' );
		return 'custom' === $value['currency_symbol'] ? (string) ( $value['currency_symbol_custom'] ?? '' ) : ( $symbols[ $value['currency_symbol'] ] ?? '' );
	}

	private static function collect_strings( array $value, array &$out ) {
		// Elementor's price widgets keep the symbol and the amount apart.
		if ( isset( $value['price'] ) && is_scalar( $value['price'] ) && isset( $value['currency_symbol'] ) && is_string( $value['currency_symbol'] ) ) {
			$out[] = trim( self::elementor_symbol( $value ) . $value['price'] . ' ' . ( is_scalar( $value['period'] ?? null ) ? $value['period'] : '' ) );
		}
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && ( '@' === substr( $key, 0, 1 ) || in_array( $key, array( 'id', 'url', 'image', 'elType', 'widgetType' ), true ) ) ) {
				continue;
			}
			if ( is_object( $item ) ) {
				$item = get_object_vars( $item );
			}
			if ( is_array( $item ) ) {
				self::collect_strings( $item, $out );
			} elseif ( is_string( $item ) && '' !== $item ) {
				$out[] = $item;
			} elseif ( is_int( $item ) || is_float( $item ) ) {
				$out[] = (string) $item;
			}
		}
	}

	/** AIOSEO keeps its texts in its own table. */
	private static function aioseo_table() {
		static $table = null;
		if ( null === $table ) {
			global $wpdb;
			$name  = $wpdb->prefix . 'aioseo_posts';
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- another plugin's table, checked once per request.
			$table = $found === $name ? $name : '';
		}
		return $table;
	}

	const AIOSEO_COLUMNS = array(
		'title'               => 'seo_title',
		'description'         => 'meta_description',
		'og_title'            => 'og_title',
		'og_description'      => 'og_description',
		'twitter_title'       => 'og_title',
		'twitter_description' => 'og_description',
	);

	private static function aioseo_fields( $post_id ) {
		global $wpdb;
		$table = self::aioseo_table();
		if ( '' === $table ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a fixed name.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id = %d", $post_id ), ARRAY_A );
		$out = array();
		foreach ( self::AIOSEO_COLUMNS as $column => $location ) {
			if ( ! empty( $row[ $column ] ) ) {
				$out[] = array( $location, 'aioseo_posts.' . $column, (string) $row[ $column ] );
			}
		}
		return $out;
	}

	// ── Phrase index ─────────────────────────────────────────────────────────

	/**
	 * Every phrase in force: hash => {phrase, post_id, entry_id, entry_date}.
	 *
	 * @return array<string,array{phrase:string,post_id:int,entry_id:string,entry_date:string}>
	 */
	public static function index() {
		$index = get_option( self::INDEX, array() );
		return is_array( $index ) ? $index : array();
	}

	/**
	 * Rebuild the index from the notes and bring the results in line.
	 *
	 * @return string[] Hashes that are new or changed, and so need a scan.
	 */
	public static function sync_index() {
		global $wpdb;
		self::$dirty = false;
		self::maybe_create_table();

		$types = (array) TWTAEO_Update_Notes::settings( 'post_types' );
		$new   = array();
		if ( $types ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders are generated to match the values.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE pm.meta_key = %s AND p.post_status IN ( 'publish', 'private' ) AND p.post_type IN ( " . self::marks( $types, '%s' ) . ' )',
					array_merge( array( TWTAEO_Update_Notes::META_OLD ), $types )
				)
			);
			// phpcs:enable
			update_meta_cache( 'post', $ids );
			foreach ( $ids as $id ) {
				$old = TWTAEO_Update_Notes::get_old_wording( $id );
				foreach ( TWTAEO_Update_Notes::get_notes( $id ) as $entry ) {
					foreach ( $old[ $entry['id'] ] ?? array() as $phrase ) {
						$hash = TWTAEO_Stale_Matcher::hash( $phrase );
						// Two notes can retire the same wording: the newer one speaks.
						if ( '' !== $hash && ( ! isset( $new[ $hash ] ) || $new[ $hash ]['entry_date'] < $entry['date'] ) ) {
							$new[ $hash ] = array(
								'phrase'     => $phrase,
								'post_id'    => (int) $id,
								'entry_id'   => $entry['id'],
								'entry_date' => $entry['date'],
							);
						}
					}
				}
			}
		}

		$new    += TWTAEO_Price_Conflicts::phrases();
		$was     = self::index();
		$changed = array();
		foreach ( $new as $hash => $p ) {
			if ( ! isset( $was[ $hash ] ) || $was[ $hash ] !== $p ) {
				$changed[] = $hash;
			}
		}
		$gone = array_keys( array_diff_key( $was, $new ) );
		if ( $changed || $gone ) {
			update_option( self::INDEX, $new, false );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name; placeholders match the values.
		foreach ( array_chunk( $gone, 100 ) as $chunk ) {
			// Ignored ones stay, in case the same wording comes back.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . " WHERE status <> 'ignored' AND phrase_hash IN ( " . self::marks( $chunk, '%s' ) . ' )', $chunk ) );
		}
		// phpcs:enable
		foreach ( array_intersect( $changed, array_keys( $was ) ) as $hash ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$wpdb->update(
				self::table(),
				array(
					'source_post_id' => $new[ $hash ]['post_id'],
					'entry_id'       => $new[ $hash ]['entry_id'],
				),
				array( 'phrase_hash' => $hash )
			);
		}
		return $changed;
	}

	/** The owner picked a price, or took an answer back. */
	public static function answers_changed() {
		self::$dirty = true;
		self::refresh_index();
	}

	private static function marks( array $values, $mark ) {
		return implode( ', ', array_fill( 0, count( $values ), $mark ) );
	}

	/** Rebuild the index if notes changed, and scan the site for what is new. */
	private static function refresh_index() {
		if ( self::$dirty ) {
			$changed = self::sync_index();
			if ( $changed ) {
				self::start_scan( 'note', $changed );
			}
		}
	}

	// ── Checking one object ──────────────────────────────────────────────────

	/**
	 * Check one post and update its results.
	 *
	 * @param int        $post_id
	 * @param array|null $phrases Part of the index; null for all of it.
	 * @return int Matches found, ignored ones included.
	 */
	public static function check_post( $post_id, $phrases = null ) {
		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::scan_types(), true ) || ! in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
			self::forget( 'post', $post_id );
			return 0;
		}
		$phrases = null === $phrases ? self::index() : $phrases;
		if ( ! $phrases ) {
			return 0;
		}
		$dated = 'post' === $post->post_type && TWTAEO_Update_Notes::settings( 'dated_history' ) ? substr( $post->post_date, 0, 10 ) : '';
		return self::sync_object( 'post', $post->ID, self::post_fields( $post ), $phrases, $dated );
	}

	public static function check_term( $term_id, $phrases = null ) {
		$term = get_term( (int) $term_id );
		if ( ! $term instanceof WP_Term || ! is_taxonomy_viewable( $term->taxonomy ) ) {
			self::forget( 'term', $term_id );
			return 0;
		}
		$fields = array( array( 'term_description', '', TWTAEO_Stale_Matcher::normalize( $term->description ) ) );
		return self::sync_object( 'term', $term->term_id, $fields, null === $phrases ? self::index() : $phrases );
	}

	public static function check_options( $phrases = null ) {
		$fields = array();
		foreach ( self::option_fields() as $option => $keys ) {
			$value = get_option( $option );
			if ( is_array( $keys ) ) {
				$value = is_array( $value ) ? implode( ' | ', array_filter( array_intersect_key( $value, array_flip( $keys ) ), 'is_scalar' ) ) : '';
			}
			$fields[] = array( 'company_profile', $option, TWTAEO_Stale_Matcher::normalize( is_scalar( $value ) ? $value : '' ) );
		}
		return self::sync_object( 'option', 0, $fields, null === $phrases ? self::index() : $phrases );
	}

	/**
	 * Match phrases against an object's fields and store the difference: new
	 * hits open, hits that are gone become fixed, ignored ones stay ignored.
	 *
	 * @param string $type
	 * @param int    $id
	 * @param array  $fields  From post_fields().
	 * @param array  $phrases Part of the index.
	 * @param string $dated   Publish date (Y-m-d) of a post that may be history.
	 * @return int
	 */
	private static function sync_object( $type, $id, array $fields, array $phrases, $dated = '' ) {
		global $wpdb;
		if ( ! $phrases ) {
			return 0;
		}
		self::maybe_create_table();
		$table = self::table();
		$now   = current_time( 'mysql', true );
		$found = array();
		$rules = array_filter( $phrases, static fn( $p ) => isset( $p['price'] ) );
		$words = array_diff_key( $phrases, $rules );

		foreach ( $rules && 'post' === $type ? TWTAEO_Price_Conflicts::mentions( $id ) : array() as $row ) {
			foreach ( $rules as $hash => $p ) {
				if ( TWTAEO_Price_Conflicts::matches( $row, $p['price'] ) ) {
					$history = self::is_history( $dated, $p, $row->location, $id );
					$found[ md5( implode( '|', array( $hash, $type, $id, $row->location, $row->field_key ) ) ) ] = array( $hash, $p, $row->location, $row->field_key, $row->snippet, $history ? 1 : 2 );
				}
			}
		}

		foreach ( $fields as $field ) {
			list( $location, $key, $text ) = $field;
			$lower = strtolower( $text );
			foreach ( $words as $hash => $p ) {
				$hit = TWTAEO_Stale_Matcher::find( TWTAEO_Stale_Matcher::compile( $p['phrase'] ), $text, $lower );
				if ( ! $hit ) {
					continue;
				}
				$history = self::is_history( $dated, $p, $location, $id );
				$found[ md5( implode( '|', array( $hash, $type, $id, $location, $key ) ) ) ] = array( $hash, $p, $location, $key, TWTAEO_Stale_Matcher::snippet( $text, $hit ), $history ? 1 : 2 );
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table is $wpdb->prefix plus a fixed name.
		foreach ( $found as $match_key => $f ) {
			// first_seen before status: MySQL applies these left to right.
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} ( match_key, phrase_hash, source_post_id, entry_id, object_type, object_id, location, field_key, snippet, severity, status, first_seen, last_seen )
					 VALUES ( %s, %s, %d, %s, %s, %d, %s, %s, %s, %d, 'open', %s, %s )
					 ON DUPLICATE KEY UPDATE first_seen = IF( status = 'fixed', VALUES( first_seen ), first_seen ), status = IF( status = 'ignored', 'ignored', 'open' ),
					 source_post_id = VALUES( source_post_id ), entry_id = VALUES( entry_id ), snippet = VALUES( snippet ), severity = VALUES( severity ), last_seen = VALUES( last_seen )",
					$match_key,
					$f[0],
					$f[1]['post_id'],
					$f[1]['entry_id'],
					$type,
					$id,
					$f[2],
					substr( $f[3], 0, 100 ),
					$f[4],
					$f[5],
					$now,
					$now
				)
			);
		}

		$open = $wpdb->get_results( $wpdb->prepare( "SELECT id, match_key, phrase_hash FROM {$table} WHERE object_type = %s AND object_id = %d AND status = 'open'", $type, $id ) );
		foreach ( (array) $open as $row ) {
			if ( isset( $phrases[ $row->phrase_hash ] ) && ! isset( $found[ $row->match_key ] ) ) {
				$wpdb->update(
					$table,
					array(
						'status'    => 'fixed',
						'last_seen' => $now,
					),
					array( 'id' => $row->id )
				);
			}
		}
		// phpcs:enable
		return count( $found );
	}

	/**
	 * A blog post's own words from before the change are history. Its FAQ,
	 * schema and descriptions still speak for today.
	 */
	private static function is_history( $dated, array $p, $location, $id ) {
		return '' !== $dated && $dated < $p['entry_date'] && in_array( $location, array( 'title', 'content', 'excerpt', 'page_builder' ), true ) && (int) $id !== (int) $p['post_id'];
	}

	/** Drop an object's results: it is gone, or no longer public. */
	private static function forget( $type, $id, $ignored_too = false ) {
		global $wpdb;
		if ( get_option( self::OPTION_DB ) !== self::DB_VERSION ) {
			return;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name and condition.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE object_type = %s AND object_id = %d" . ( $ignored_too ? '' : " AND status <> 'ignored'" ), $type, $id ) );
	}

	// ── Hooks on edits ───────────────────────────────────────────────────────

	/** After the post, its meta and its terms are saved. */
	public static function on_post_saved( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post instanceof WP_Post || ! in_array( $post->post_type, self::scan_types(), true ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		self::refresh_index();
		unset( self::$queued[ $post_id ] );
		TWTAEO_Price_Conflicts::check_post( $post_id );
		self::check_post( $post_id );
	}

	public static function on_status_change( $new_status, $old_status, $post ) {
		if ( $new_status !== $old_status && get_post_meta( $post->ID, TWTAEO_Update_Notes::META_OLD, true ) ) {
			self::$dirty = true; // Its note starts or stops counting.
		}
	}

	public static function on_post_deleted( $post_id ) {
		unset( self::$queued[ $post_id ] );
		self::forget( 'post', $post_id, true );
		TWTAEO_Price_Conflicts::forget( $post_id );
	}

	/**
	 * @param int|int[] $meta_id
	 * @param int       $post_id
	 * @param string    $meta_key
	 */
	public static function on_meta_change( $meta_id, $post_id, $meta_key ) {
		if ( TWTAEO_Update_Notes::META === $meta_key || TWTAEO_Update_Notes::META_OLD === $meta_key ) {
			self::$dirty = true;
			return;
		}
		static $keys = null;
		if ( null === $keys ) {
			$keys = self::meta_keys();
		}
		// A bulk run can touch thousands of posts; the weekly scan has the rest.
		if ( ( isset( $keys[ $meta_key ] ) || in_array( $meta_key, array( '_price', 'edd_price', 'edd_variable_prices' ), true ) ) && count( self::$queued ) < 50 ) {
			self::$queued[ (int) $post_id ] = (int) $post_id;
		}
	}

	public static function on_term_saved( $term_id ) {
		self::check_term( $term_id );
	}

	public static function on_term_deleted( $term_id ) {
		self::forget( 'term', $term_id, true );
	}

	public static function on_option_change() {
		self::$options_changed = true;
	}

	/** At the end of the request: everything that changed outside a post save. */
	public static function settle() {
		self::refresh_index();
		if ( ! self::$queued && ! self::$options_changed ) {
			return;
		}
		$queued       = self::$queued;
		self::$queued = array();
		foreach ( $queued as $post_id ) {
			TWTAEO_Price_Conflicts::check_post( $post_id );
			self::check_post( $post_id );
		}
		if ( self::$options_changed ) {
			self::$options_changed = false;
			self::check_options();
		}
	}

	public static function on_settings_saved() {
		wp_clear_scheduled_hook( self::HOOK_WEEKLY );
		if ( ! self::is_active() ) {
			self::stop();
			return;
		}
		self::schedule_weekly();
		self::sync_index();
		self::start_scan( 'full' );
	}

	// ── Scanning the site ────────────────────────────────────────────────────

	/**
	 * Progress of the current or last scan.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );
		return array_merge(
			array(
				'status'    => '',      // '' | running | paused | done
				'kind'      => '',      // note | full | weekly
				'queue'     => array(), // Phrase hashes.
				'pos'       => 0,
				'stage'     => 0,
				'cursor'    => 0,
				'began'     => '',      // When the current phrase started, GMT.
				'objects'   => 0,
				'started'   => 0,
				'finished'  => 0,
				'slice_end' => 0,       // Large sites: when tonight's part ends.
			),
			is_array( $state ) ? $state : array()
		);
	}

	private static function save_state( array $state ) {
		update_option( self::STATE, $state, false );
	}

	/**
	 * Start a scan, or add phrases to the one that is running.
	 *
	 * @param string        $kind   note, full or weekly.
	 * @param string[]|null $hashes Phrases to look for; null for all.
	 * @return array State.
	 */
	public static function start_scan( $kind, $hashes = null ) {
		$state = self::state();
		$busy  = in_array( $state['status'], array( 'running', 'paused' ), true );

		if ( $busy && null !== $hashes ) {
			// New wording goes ahead of what is left, so its results come first.
			$done           = array_slice( $state['queue'], 0, $state['pos'] + 1 );
			$left           = array_slice( $state['queue'], $state['pos'] + 1 );
			$state['queue'] = array_merge( $done, array_values( array_unique( array_merge( $hashes, $left ) ) ) );
			$state['status']    = 'running';
			$state['slice_end'] = $state['slice_end'] ? time() + self::SLICE : 0;
			self::save_state( $state );
			self::schedule_batch();
			return $state;
		}
		if ( 'running' === $state['status'] && self::batch_scheduled() ) {
			return $state;
		}

		$queue = null === $hashes ? array_merge( array( TWTAEO_Price_Conflicts::JOB ), array_keys( self::index() ) ) : array_values( $hashes );
		$state = array_merge(
			self::state(),
			array(
				'status'    => $queue ? 'running' : 'done',
				'kind'      => $kind,
				'queue'     => $queue,
				'pos'       => 0,
				'stage'     => 0,
				'cursor'    => 0,
				'began'     => '',
				'objects'   => 0,
				'started'   => time(),
				'finished'  => $queue ? 0 : time(),
				'slice_end' => 'weekly' === $kind && self::is_large_site() ? time() + self::SLICE : 0,
			)
		);
		self::save_state( $state );
		if ( $queue ) {
			self::schedule_batch();
		}
		return $state;
	}

	/** Sites this big run the weekly scan a part per night. */
	public static function is_large_site() {
		global $wpdb;
		$count = get_transient( 'twtaeo_stale_posts' );
		if ( false === $count ) {
			$types = self::scan_types();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- placeholders match the values; cached below.
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ( " . self::marks( $types, '%s' ) . " ) AND post_status IN ( 'publish', 'future' )", $types ) );
			set_transient( 'twtaeo_stale_posts', $count, DAY_IN_SECONDS );
		}
		return (int) $count > self::LARGE_SITE;
	}

	/**
	 * Work through the scan until the time or memory budget is spent.
	 *
	 * @param int $seconds
	 * @return array State.
	 */
	public static function run_batch( $seconds = self::MAX_SECONDS ) {
		if ( 'running' !== self::state()['status'] || ! self::lock() ) {
			return self::state();
		}
		$host = class_exists( 'TWTAEO_Host_Profile' );
		if ( $host ) {
			TWTAEO_Host_Profile::budget_start();
		}
		$until = microtime( true ) + min( $seconds, self::MAX_SECONDS );
		$stop  = static function () use ( $until, $host ) {
			return microtime( true ) >= $until || ( $host && TWTAEO_Host_Profile::should_stop() );
		};

		try {
			if ( self::$dirty ) {
				self::sync_index();
			}
			$index = self::index();
			$state = self::state();
			do {
				$state = self::step( $state, $index, $stop );
				// A note saved meanwhile may have added phrases to the queue.
				wp_cache_delete( self::STATE, 'options' );
				$now = self::state();
				if ( count( $now['queue'] ) > count( $state['queue'] ) ) {
					$state['queue'] = $now['queue'];
					$index          = self::index();
				}
				if ( $state['pos'] >= count( $state['queue'] ) ) {
					$state['status']   = 'done';
					$state['finished'] = time();
				} elseif ( $state['slice_end'] && time() >= $state['slice_end'] ) {
					$state['status'] = 'paused'; // keep_scheduled() and the nightly event carry on.
				}
				self::save_state( $state );
				if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) && ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
					wp_cache_flush_runtime(); // Thousands of posts would fill the memory.
				}
			} while ( 'running' === $state['status'] && ! $stop() );
		} finally {
			self::unlock();
		}

		if ( 'running' === $state['status'] ) {
			self::schedule_batch();
		} elseif ( 'paused' === $state['status'] ) {
			self::schedule_weekly( true );
		} else {
			self::cleanup();
		}
		return $state;
	}

	/** One page of up to 100 objects, for one phrase in one place. */
	private static function step( array $state, array $index, $stop ) {
		$hash = $state['queue'][ $state['pos'] ] ?? '';
		if ( TWTAEO_Price_Conflicts::JOB === $hash ) {
			return TWTAEO_Price_Conflicts::step( $state, $stop );
		}
		if ( ! isset( $index[ $hash ] ) ) {
			++$state['pos']; // Its note was deleted while the scan ran.
			$state['stage']  = 0;
			$state['cursor'] = 0;
			return $state;
		}
		if ( 0 === $state['stage'] && 0 === $state['cursor'] ) {
			$state['began'] = current_time( 'mysql', true );
		}
		$phrases = array( $hash => $index[ $hash ] );
		$stage   = self::STAGES[ $state['stage'] ];

		if ( 'options' === $stage ) {
			self::check_options( $phrases );
			$rows = array();
		} else {
			$rows = self::candidates( $stage, $phrases, $state );
			if ( in_array( $stage, array( 'posts', 'meta', 'aioseo' ), true ) && $rows ) {
				_prime_post_caches( array_map( 'intval', wp_list_pluck( $rows, 'object_id' ) ), false, true );
			}
			foreach ( $rows as $row ) {
				if ( 'terms' === $stage || 'term' === ( $row->object_type ?? '' ) ) {
					self::check_term( $row->object_id, $phrases );
				} elseif ( 'option' === ( $row->object_type ?? '' ) ) {
					self::check_options( $phrases );
				} else {
					self::check_post( $row->object_id, $phrases );
				}
				$state['cursor'] = (int) $row->cursor_id;
				++$state['objects'];
				if ( $stop() ) {
					return $state; // Same stage, from the next object.
				}
			}
		}

		if ( count( $rows ) < self::BATCH ) {
			$state['cursor'] = 0;
			if ( ++$state['stage'] >= count( self::STAGES ) ) {
				$state['stage'] = 0;
				++$state['pos'];
			}
		}
		return $state;
	}

	/**
	 * The next objects that could hold a phrase, by SQL.
	 *
	 * @return array<object{object_id:string,cursor_id:string}>
	 */
	private static function candidates( $stage, array $phrases, array $state ) {
		global $wpdb;
		$cursor = (int) $state['cursor'];
		$phrase = reset( $phrases );
		$types  = self::scan_types();
		if ( isset( $phrase['price'] ) && 'recheck' !== $stage ) {
			return 'posts' === $stage ? TWTAEO_Price_Conflicts::posts_with( $phrase['price'], $cursor, self::BATCH ) : array();
		}
		$public = "p.post_status IN ( 'publish', 'future' ) AND p.post_type IN ( " . self::marks( $types, '%s' ) . ' )';

		switch ( $stage ) {
			case 'posts':
				list( $where, $values ) = self::like( $phrase['phrase'], array( 'p.post_content', 'p.post_title', 'p.post_excerpt' ) );
				$sql    = "SELECT p.ID AS object_id, p.ID AS cursor_id FROM {$wpdb->posts} p WHERE p.ID > %d AND {$public} AND {$where} ORDER BY p.ID LIMIT %d";
				$values = array_merge( array( $cursor ), $types, $values );
				break;

			case 'meta':
				$keys = array_map( 'strval', array_keys( self::meta_keys() ) );
				list( $where, $values ) = self::like( $phrase['phrase'], array( 'pm.meta_value' ) );
				$sql    = "SELECT DISTINCT pm.post_id AS object_id, pm.post_id AS cursor_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					WHERE pm.post_id > %d AND {$public} AND pm.meta_key IN ( " . self::marks( $keys, '%s' ) . " ) AND {$where} ORDER BY pm.post_id LIMIT %d";
				$values = array_merge( array( $cursor ), $types, $keys, $values );
				break;

			case 'aioseo':
				$table = self::aioseo_table();
				if ( '' === $table ) {
					return array();
				}
				$columns = array();
				foreach ( array_keys( self::AIOSEO_COLUMNS ) as $column ) {
					$columns[] = 'a.' . $column;
				}
				list( $where, $values ) = self::like( $phrase['phrase'], $columns );
				$sql    = "SELECT DISTINCT a.post_id AS object_id, a.post_id AS cursor_id FROM {$table} a INNER JOIN {$wpdb->posts} p ON p.ID = a.post_id WHERE a.post_id > %d AND {$public} AND {$where} ORDER BY a.post_id LIMIT %d";
				$values = array_merge( array( $cursor ), $types, $values );
				break;

			case 'terms':
				$taxonomies = array_values( array_filter( get_taxonomies(), 'is_taxonomy_viewable' ) );
				list( $where, $values ) = self::like( $phrase['phrase'], array( 'tt.description' ) );
				$sql    = "SELECT DISTINCT tt.term_id AS object_id, tt.term_id AS cursor_id FROM {$wpdb->term_taxonomy} tt WHERE tt.term_id > %d AND tt.taxonomy IN ( " . self::marks( $taxonomies, '%s' ) . " ) AND {$where} ORDER BY tt.term_id LIMIT %d";
				$values = array_merge( array( $cursor ), $taxonomies, $values );
				break;

			default: // recheck: listed before, not seen by this scan. Fixed or gone.
				$sql    = 'SELECT id AS cursor_id, object_type, object_id FROM ' . self::table() . " WHERE id > %d AND phrase_hash = %s AND status = 'open' AND last_seen < %s ORDER BY id LIMIT %d";
				$values = array( $cursor, key( $phrases ), $state['began'] );
		}
		$values[] = self::BATCH;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- built above from fixed names and placeholders; every value is prepared here.
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $values ) );
	}

	/**
	 * A condition every row holding the phrase meets: each distinctive word or
	 * number of it, in any of the columns.
	 *
	 * @return array{0:string,1:string[]} SQL with placeholders, and their values.
	 */
	private static function like( $phrase, array $columns ) {
		global $wpdb;
		$compiled = TWTAEO_Stale_Matcher::compile( $phrase );
		$groups   = array();
		foreach ( $compiled['tokens'] as $token ) {
			$groups[] = array( $token );
		}
		if ( ! $groups ) {
			// No Latin word or number: the longest word as typed, and as JSON stores it.
			preg_match_all( '/[\p{L}\p{N}]+/u', $compiled['raw'], $words );
			$word = '';
			foreach ( $words[0] as $w ) {
				$word = strlen( $w ) > strlen( $word ) ? $w : $word;
			}
			$groups[] = array( $word, trim( (string) wp_json_encode( $word ), '"' ) );
		}
		$sql    = array();
		$values = array();
		foreach ( $groups as $needles ) {
			$any = array();
			foreach ( array_unique( $needles ) as $needle ) {
				foreach ( $columns as $column ) {
					$any[]    = $column . ' LIKE %s';
					$values[] = '%' . $wpdb->esc_like( $needle ) . '%';
				}
			}
			$sql[] = '( ' . implode( ' OR ', $any ) . ' )';
		}
		return array( implode( ' AND ', $sql ), $values );
	}

	// ── Scheduling ───────────────────────────────────────────────────────────

	private static function use_action_scheduler() {
		return function_exists( 'as_schedule_single_action' ) && class_exists( 'ActionScheduler' ) && ActionScheduler::is_initialized();
	}

	private static function batch_scheduled() {
		return ( self::use_action_scheduler() && false !== as_next_scheduled_action( self::HOOK_BATCH, array(), self::AS_GROUP ) ) || wp_next_scheduled( self::HOOK_BATCH );
	}

	private static function schedule_batch() {
		if ( self::use_action_scheduler() ) {
			// Counts pending actions only: the one running now is not the next.
			$pending = as_get_scheduled_actions(
				array(
					'hook'     => self::HOOK_BATCH,
					'group'    => self::AS_GROUP,
					'status'   => 'pending',
					'per_page' => 1,
				),
				'ids'
			);
			if ( ! $pending ) {
				as_schedule_single_action( time() + 5, self::HOOK_BATCH, array(), self::AS_GROUP );
			}
		} elseif ( ! wp_next_scheduled( self::HOOK_BATCH ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK_BATCH );
		}
	}

	/** Background handler for one batch. */
	public static function run_scheduled() {
		self::run_batch();
		if ( 'running' === self::state()['status'] ) {
			self::schedule_batch(); // Also when another process held the lock.
		}
	}

	/** The weekly event, or the next night of a large site's scan. */
	public static function run_weekly() {
		$state = self::state();
		if ( 'paused' === $state['status'] ) {
			$state['status']    = 'running';
			$state['slice_end'] = time() + self::SLICE;
			self::save_state( $state );
			self::schedule_batch();
		} else {
			self::cleanup();
			if ( TWTAEO_Update_Notes::settings( 'weekly' ) ) {
				self::sync_index();
				self::start_scan( 'weekly' );
			}
		}
		self::schedule_weekly();
	}

	/** When the next weekly scan (or tomorrow's part of it) runs, in site time. */
	private static function next_run( $tomorrow = false ) {
		$hour = (int) TWTAEO_Update_Notes::settings( 'weekly_hour' );
		$day  = (int) TWTAEO_Update_Notes::settings( 'weekly_day' );
		$at   = ( new DateTimeImmutable( 'now', wp_timezone() ) )->setTime( $hour, 0 );
		while ( $at->getTimestamp() <= time() + MINUTE_IN_SECONDS || ( ! $tomorrow && (int) $at->format( 'w' ) !== $day ) ) {
			$at = $at->modify( '+1 day' );
		}
		return $at->getTimestamp();
	}

	private static function schedule_weekly( $tomorrow = false ) {
		wp_clear_scheduled_hook( self::HOOK_WEEKLY );
		wp_schedule_single_event( self::next_run( $tomorrow ), self::HOOK_WEEKLY );
	}

	/** Admin requests put back what is missing: after an upgrade, a reactivation or a killed batch. */
	public static function keep_scheduled() {
		if ( wp_doing_ajax() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_WEEKLY ) ) {
			self::schedule_weekly( 'paused' === self::state()['status'] );
		}
		if ( 'running' === self::state()['status'] && ! self::batch_scheduled() ) {
			self::schedule_batch();
		}
		if ( get_option( self::OPTION_DB ) !== self::DB_VERSION ) {
			// First run, or notes from before the check was switched on.
			self::maybe_create_table();
			self::$dirty = true;
		}
		if ( ! TWTAEO_Price_Conflicts::is_ready() ) {
			TWTAEO_Price_Conflicts::maybe_create_table();
			self::start_scan( 'full' );
		}
	}

	/** Cancel everything that is scheduled; results stay. */
	public static function stop() {
		wp_clear_scheduled_hook( self::HOOK_WEEKLY );
		wp_clear_scheduled_hook( self::HOOK_BATCH );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::AS_GROUP );
		}
		delete_option( self::LOCK );
		$state = self::state();
		if ( in_array( $state['status'], array( 'running', 'paused' ), true ) ) {
			$state['status'] = '';
			self::save_state( $state );
		}
	}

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

	/** Forget matches fixed (or ignored for a retired phrase) long ago. */
	public static function cleanup() {
		global $wpdb;
		if ( get_option( self::OPTION_DB ) !== self::DB_VERSION ) {
			return;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status = 'fixed' AND last_seen < %s", gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}

	// ── Reading results ──────────────────────────────────────────────────────

	/**
	 * @param string $status open, ignored or fixed.
	 * @param int    $limit
	 * @return object[] Each with its phrase and entry_date; rows whose phrase is gone are left out.
	 */
	public static function matches( $status = 'open', $limit = 500 ) {
		global $wpdb;
		self::maybe_create_table();
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name; admin report, must be current.
		return self::with_phrases( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY source_post_id, entry_id, severity DESC, object_type, object_id, location LIMIT %d", $status, $limit ) ) );
	}

	/** Open matches on one post. */
	public static function matches_on( $post_id ) {
		global $wpdb;
		if ( get_option( self::OPTION_DB ) !== self::DB_VERSION ) {
			return array();
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name; must be current.
		return self::with_phrases( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE object_type = 'post' AND object_id = %d AND status = 'open' ORDER BY severity DESC, id", $post_id ) ) );
	}

	private static function with_phrases( $rows ) {
		$index = self::index();
		$out   = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $index[ $row->phrase_hash ] ) ) {
				$row->phrase     = $index[ $row->phrase_hash ]['phrase'];
				$row->entry_date = $index[ $row->phrase_hash ]['entry_date'];
				$row->price      = $index[ $row->phrase_hash ]['price'] ?? null;
				$out[]           = $row;
			}
		}
		return $out;
	}

	/**
	 * How many matches have a status.
	 *
	 * @param string $status
	 * @return int
	 */
	public static function count( $status = 'open' ) {
		global $wpdb;
		if ( get_option( self::OPTION_DB ) !== self::DB_VERSION ) {
			return 0;
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name; must be current.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) );
	}

	/** Open matches for each of a page's notes: entry id => count. */
	public static function counts_by_entry( $post_id ) {
		global $wpdb;
		if ( get_option( self::OPTION_DB ) !== self::DB_VERSION ) {
			return array();
		}
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name; must be current.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT entry_id, COUNT(*) AS n FROM {$table} WHERE source_post_id = %d AND status = 'open' GROUP BY entry_id", $post_id ) );
		return array_map( 'intval', wp_list_pluck( (array) $rows, 'n', 'entry_id' ) );
	}

	/** @return object|null */
	public static function get_match( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed table name.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
	}

	/** The report's users, or anyone who can edit the post the match is on. */
	public static function can_ignore( $row ) {
		return self::can_manage() || ( 'post' === $row->object_type && current_user_can( 'edit_post', (int) $row->object_id ) );
	}

	/** Ignore a match, or list it again. */
	public static function set_ignored( $id, $ignored ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		return (bool) $wpdb->update( self::table(), array( 'status' => $ignored ? 'ignored' : 'open' ), array( 'id' => (int) $id ) );
	}

	/**
	 * One sentence about a match on a page: "This page still says '$49 a
	 * month', retired on December 25, 2026 by Pricing."
	 */
	public static function sentence( $row ) {
		$phrase = trim( $row->phrase, '"' );
		$date   = TWTAEO_Update_Notes::display_date( $row->entry_date );
		if ( ! empty( $row->price ) ) {
			$answer = TWTAEO_Price_Conflicts::answers()[ $row->entry_id ] ?? null;
			$right  = $answer ? TWTAEO_Price_Conflicts::money( $answer['currency'], $answer['right'], $answer['unit'], $answer['from'] ) : '';
			/* translators: 1: name and old price, 2: the right price, 3: date. */
			return sprintf( __( 'This page still says "%1$s". The price you picked on %3$s is %2$s.', 'twt-aeo-ultimate' ), $phrase, $right, $date );
		}
		if ( (int) $row->object_id === (int) $row->source_post_id && 'post' === $row->object_type ) {
			/* translators: 1: old wording, 2: date. */
			return sprintf( __( 'This page still says "%1$s", retired by its own note of %2$s.', 'twt-aeo-ultimate' ), $phrase, $date );
		}
		/* translators: 1: old wording, 2: date, 3: page title. */
		return sprintf( __( 'This page still says "%1$s", retired on %2$s by the page "%3$s".', 'twt-aeo-ultimate' ), $phrase, $date, wp_strip_all_tags( get_the_title( (int) $row->source_post_id ) ) );
	}
}
