<?php
/**
 * Duplicate FAQ schema: the same page publishing FAQPage more than once.
 *
 * Search engines expect one FAQPage per page. A second one appears when, say, a
 * schema plugin already prints one and another is added in a Custom HTML block
 * or by this plugin, in either order.
 *
 * Two checks, because neither is enough alone:
 *   - Known places, on every save. Instant, but only sees plugins it knows and
 *     cannot tell whether they really print what they store.
 *   - The public page, fetched in the background shortly after. This is the
 *     truth: it finds any plugin or theme, and clears false alarms.
 *
 * Runs with the FAQ Detector module. Nothing is changed without the owner.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TWTAEO_FAQ_Duplicates {

	/** Pages to warn about: post ID => { sources: key => count, confirmed: bool }. Read on every admin page. */
	const OPTION = 'twtaeo_faq_duplicates';

	/** Background work: { cursor: int|null, queue: int[], swept: int }. */
	const STATE = 'twtaeo_faq_dup_state';

	/** Per page: what the public page showed, and what the owner chose to ignore. */
	const META = '_twtaeo_faq_dup';

	const HOOK = 'twtaeo_faq_dup_check';
	const LOCK = 'twtaeo_faq_dup_lock';

	const SWEEP_BLOCK  = 100;
	const PAGES_A_RUN  = 5;
	const SWEEP_EVERY  = WEEK_IN_SECONDS;
	const FETCH_SECONDS = 10;

	/** @var array<int,bool> Posts changed in this request. */
	private static $touched = array();

	public static function register_hooks() {
		add_action( 'save_post', array( __CLASS__, 'touch' ) );
		add_action( 'deleted_post', array( __CLASS__, 'touch' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_meta' ), 10, 3 );
		}
		// At the end of the request, when every plugin has saved its own fields.
		add_action( 'shutdown', array( __CLASS__, 'check_touched' ) );

		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_sweep' ) );
		add_action( 'activated_plugin', array( __CLASS__, 'sweep' ) );
		add_action( 'deactivated_plugin', array( __CLASS__, 'sweep' ) );

		add_action( 'wp_ajax_twtaeo_faq_dup_check', array( __CLASS__, 'ajax_check' ) );
		add_action( 'wp_ajax_twtaeo_faq_dup_ignore', array( __CLASS__, 'ajax_ignore' ) );
	}

	// ── What the screens read ────────────────────────────────────────────────

	/** @return array<int,array{sources:array<string,int>,confirmed:bool}> */
	public static function open() {
		$modules = isset( $GLOBALS['twtaeo_plugin'] ) ? $GLOBALS['twtaeo_plugin']->get_modules() : null;
		if ( $modules && ! $modules->is_active( 'faq-detector' ) ) {
			return array();
		}
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	public static function count() {
		return count( self::open() );
	}

	/**
	 * The exclamation mark for the admin menu, or ''.
	 *
	 * The explanation is an attribute, not text: WordPress builds screen IDs from
	 * the visible text of the top-level title, and "!" drops out of them.
	 */
	public static function menu_badge() {
		$count = current_user_can( 'manage_options' ) ? self::count() : 0;
		if ( ! $count ) {
			return '';
		}
		/* translators: %d: number of pages. */
		$label = sprintf( _n( '%d page may have duplicate FAQ schema', '%d pages may have duplicate FAQ schema', $count, 'twt-aeo-ultimate' ), $count );
		return ' <span class="awaiting-mod twt-aeo-faq-mark" role="img" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">!</span>';
	}

	/** Who publishes each copy, in words: "AEO Ultimate", "Yoast SEO (2 copies)". */
	public static function describe( array $sources ) {
		$labels = array(
			'aeo'       => __( 'AEO Ultimate', 'twt-aeo-ultimate' ),
			'content'   => __( 'the page content itself, such as a Custom HTML block', 'twt-aeo-ultimate' ),
			'saswp'     => __( 'Schema & Structured Data for WP & AMP', 'twt-aeo-ultimate' ),
			'yoast'     => __( 'Yoast SEO', 'twt-aeo-ultimate' ),
			'rank_math' => __( 'Rank Math', 'twt-aeo-ultimate' ),
			'aioseo'    => __( 'All in One SEO', 'twt-aeo-ultimate' ),
			'other'     => __( 'another plugin or your theme', 'twt-aeo-ultimate' ),
		);
		$out = array();
		foreach ( $sources as $key => $n ) {
			$label = isset( $labels[ $key ] ) ? $labels[ $key ] : $labels['other'];
			/* translators: 1: where the schema comes from, 2: number of copies. */
			$out[] = $n > 1 ? sprintf( __( '%1$s (%2$d copies)', 'twt-aeo-ultimate' ), $label, $n ) : $label;
		}
		return $out;
	}

	// ── Noticing changes ─────────────────────────────────────────────────────

	public static function touch( $post_id ) {
		self::$touched[ (int) $post_id ] = true;
	}

	public static function on_meta( $meta_id, $post_id, $key ) {
		if ( TWTAEO_Custom_Schema_Writer::META_KEY === $key || 0 === strpos( $key, 'saswp_' ) || 0 === strpos( $key, 'rank_math_schema_' ) ) {
			self::touch( $post_id );
		}
	}

	public static function check_touched() {
		$ids           = array_keys( self::$touched );
		self::$touched = array();
		if ( $ids ) {
			self::check_known( $ids );
		}
	}

	/**
	 * Check known places for these posts, update the warnings, and queue a look
	 * at the public page for any that publish FAQ schema.
	 *
	 * @param int[] $ids
	 */
	private static function check_known( array $ids ) {
		$all   = get_option( self::OPTION, array() );
		$all   = is_array( $all ) ? $all : array();
		$was   = $all;
		$queue = array();
		foreach ( $ids as $id ) {
			$post  = get_post( $id );
			$found = self::is_checked( $post ) ? self::known_sources( $post ) : null;
			if ( null === $found ) {
				unset( $all[ $id ] );
				continue;
			}
			$meta = self::meta( $id );
			// Nothing moved since the public page was read: what it showed stands.
			if ( isset( $meta['known'], $meta['seen'] ) && $meta['known'] === $found ) {
				$all = self::judge( $all, $id, $meta['seen'], true, $meta );
			} else {
				$all = self::judge( $all, $id, $found, false, $meta );
			}
			if ( $found || isset( $was[ $id ] ) || TWTAEO_FAQ_Detector::scan( $post, false )['has_faq_content'] ) {
				$queue[] = $id;
			}
		}
		if ( $all !== $was ) {
			update_option( self::OPTION, $all );
		}
		if ( $queue ) {
			$state          = self::state();
			$state['queue'] = array_values( array_unique( array_merge( $state['queue'], $queue ) ) );
			self::save_state( $state );
		}
	}

	/** Add a page to the warnings, or take it off. */
	private static function judge( array $all, $id, array $sources, $confirmed, array $meta ) {
		if ( array_sum( $sources ) < 2 || ( isset( $meta['ignored'] ) && $meta['ignored'] === $sources ) ) {
			unset( $all[ $id ] );
		} else {
			$all[ $id ] = array(
				'sources'   => $sources,
				'confirmed' => (bool) $confirmed,
			);
		}
		return $all;
	}

	private static function is_checked( $post ) {
		return $post && 'publish' === $post->post_status && in_array( $post->post_type, TWTAEO_FAQ_Detector::post_types(), true );
	}

	private static function meta( $id ) {
		$meta = get_post_meta( $id, self::META, true );
		return is_array( $meta ) ? $meta : array();
	}

	// ── Check 1: known places ────────────────────────────────────────────────

	/**
	 * FAQPage copies this post's own data should produce.
	 *
	 * @param WP_Post $post
	 * @return array<string,int> Source key => copies, sorted by key.
	 */
	public static function known_sources( $post ) {
		$out = array();

		$own = TWTAEO_Custom_Schema_Writer::get_by_type( $post->ID, 'FAQPage' );
		if ( $own ) {
			$out['aeo'] = 1;
		}
		$out['content'] = array_sum( self::read_html( (string) $post->post_content, $post ) );

		if ( defined( 'SASWP_VERSION' ) ) {
			$raw = (string) get_post_meta( $post->ID, 'saswp_custom_schema_field', true );
			// The box takes bare JSON or whole script tags.
			$html         = false === stripos( $raw, '<script' ) ? '<script type="application/ld+json">' . $raw . '</script>' : $raw;
			$out['saswp'] = '' === $raw ? 0 : array_sum( self::read_html( $html, $post ) );
		}
		if ( defined( 'WPSEO_VERSION' ) && has_block( 'yoast/faq-block', $post ) ) {
			$out['yoast'] = 1;
		}
		if ( defined( 'RANK_MATH_VERSION' ) ) {
			$n = has_block( 'rank-math/faq-block', $post ) ? 1 : 0;
			foreach ( (array) get_post_meta( $post->ID ) as $key => $values ) {
				if ( 0 === strpos( $key, 'rank_math_schema_' ) ) {
					foreach ( $values as $value ) {
						$n += count( self::faq_nodes( maybe_unserialize( $value ), false ) );
					}
				}
			}
			$out['rank_math'] = $n;
			if ( $n ) {
				unset( $out['aeo'] ); // Beside Rank Math's FAQ, ours is left out of the page.
			}
		}

		$out = array_filter( $out );
		ksort( $out );
		return $out;
	}

	// ── Check 2: the public page ─────────────────────────────────────────────

	/**
	 * Fetch a page as a visitor and count its FAQPage schemas.
	 *
	 * @param int $id
	 * @return bool False when the page could not be read; the first check stands.
	 */
	public static function check_page( $id ) {
		$post = get_post( $id );
		if ( ! self::is_checked( $post ) ) {
			self::check_known( array( $id ) );
			return false;
		}
		$known    = self::known_sources( $post );
		$response = wp_remote_get(
			add_query_arg( 'twtaeo_faq_check', time(), get_permalink( $post ) ), // Past page caches.
			array(
				'timeout'    => self::FETCH_SECONDS,
				'sslverify'  => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
				'user-agent' => 'twt-aeo-ultimate/' . TWTAEO_VERSION,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		$seen = self::read_html( wp_remote_retrieve_body( $response ), $post );
		// None at all, where some is stored: more likely a login wall or a
		// firewall page than the page itself.
		if ( ! $seen && $known ) {
			return false;
		}

		$meta          = self::meta( $id );
		$meta['known'] = $known;
		$meta['seen']  = $seen;
		update_post_meta( $id, self::META, $meta );

		$was = get_option( self::OPTION, array() );
		$was = is_array( $was ) ? $was : array();
		$all = self::judge( $was, $id, $seen, true, $meta );
		if ( $all !== $was ) {
			update_option( self::OPTION, $all );
		}
		return true;
	}

	/**
	 * FAQPage schemas in a piece of HTML, by who printed them.
	 *
	 * @param string  $html
	 * @param WP_Post $post
	 * @return array<string,int>
	 */
	public static function read_html( $html, $post ) {
		$out = array();
		if ( false === strpos( $html, 'FAQPage' ) ) {
			return $out;
		}
		// Schema that is commented out is not published.
		$html = (string) preg_replace( '/<!--(?:(?!-->).)*<(?:script|div)\b(?:(?!-->).)*-->/is', '', $html );
		$own  = TWTAEO_Custom_Schema_Writer::get_by_type( $post->ID, 'FAQPage' );
		$own  = is_array( $own ) && ! empty( $own['@id'] ) ? $own['@id'] : '';

		if ( preg_match_all( '/<script\b([^>]*)>(.*?)<\/script>/is', $html, $scripts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $scripts as $s ) {
				$json = trim( $s[2][0] );
				if ( false === stripos( $s[1][0], 'application/ld+json' ) || false === strpos( $json, 'FAQPage' ) ) {
					continue;
				}
				$before = substr( $html, max( 0, $s[0][1] - 80 ), min( 80, $s[0][1] ) );
				$source = self::source_of( $s[1][0], $before, $json, $post );
				foreach ( self::faq_nodes( json_decode( $json, true ) ) as $node ) {
					// Our FAQ can travel inside an SEO plugin's graph.
					$key         = $own && isset( $node['@id'] ) && $node['@id'] === $own ? 'aeo' : $source;
					$out[ $key ] = ( isset( $out[ $key ] ) ? $out[ $key ] : 0 ) + 1;
				}
			}
		}

		// Microdata and RDFa, marked up on the visible FAQ itself.
		$pattern = '/\b(?:itemtype\s*=\s*["\']https?:\/\/schema\.org\/|typeof\s*=\s*["\'](?:schema:)?)FAQPage\b/i';
		$n       = preg_match_all( $pattern, (string) preg_replace( '/<script\b.*?<\/script>/is', '', $html ) );
		if ( $n ) {
			$key         = preg_match( $pattern, (string) $post->post_content ) ? 'content' : 'other';
			$out[ $key ] = ( isset( $out[ $key ] ) ? $out[ $key ] : 0 ) + $n;
		}
		ksort( $out );
		return $out;
	}

	private static function source_of( $attrs, $before, $json, $post ) {
		foreach ( array(
			'saswp-'      => 'saswp',
			'yoast-'      => 'yoast',
			'rank-math-'  => 'rank_math',
			'aioseo-'     => 'aioseo',
		) as $class => $key ) {
			if ( false !== stripos( $attrs, $class ) ) {
				return $key;
			}
		}
		if ( preg_match( '/<!--[^>]*TWT AEO[^>]*-->\s*$/', $before ) ) {
			return 'aeo';
		}
		return false !== strpos( (string) $post->post_content, $json ) ? 'content' : 'other';
	}

	/**
	 * Every FAQPage in decoded JSON-LD, however deep. A bare reference to one
	 * (a type and an @id, no questions) is not a second copy.
	 */
	private static function faq_nodes( $data, $need_questions = true ) {
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		if ( isset( $data['@type'] ) && in_array( 'FAQPage', (array) $data['@type'], true ) && ( ! $need_questions || ! empty( $data['mainEntity'] ) ) ) {
			$out[] = $data;
		}
		foreach ( $data as $value ) {
			if ( is_array( $value ) ) {
				$out = array_merge( $out, self::faq_nodes( $value, $need_questions ) );
			}
		}
		return $out;
	}

	// ── Background work ──────────────────────────────────────────────────────

	private static function state() {
		return wp_parse_args(
			get_option( self::STATE, array() ),
			array(
				'cursor' => null,
				'queue'  => array(),
				'swept'  => 0,
			)
		);
	}

	private static function save_state( array $state ) {
		update_option( self::STATE, $state, false );
		if ( ( $state['queue'] || null !== $state['cursor'] ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK );
		}
	}

	/** Go through every published page: on first use, weekly, and when the plugins change. */
	public static function sweep() {
		$state           = self::state();
		$state['cursor'] = 0;
		$state['swept']  = time();
		self::save_state( $state );
	}

	public static function maybe_sweep() {
		$state = self::state();
		if ( $state['swept'] < time() - self::SWEEP_EVERY ) {
			self::sweep();
		} elseif ( ( $state['queue'] || null !== $state['cursor'] ) && ! wp_next_scheduled( self::HOOK ) && ! get_transient( self::LOCK ) ) {
			self::save_state( $state ); // Pick up work a deactivation or crash left.
		}
	}

	public static function clear_schedule() {
		wp_clear_scheduled_hook( self::HOOK );
		delete_transient( self::LOCK );
	}

	/** One background step: a block of the sweep, then a few public pages. */
	public static function run() {
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS );

		$state = self::state();
		if ( null !== $state['cursor'] ) {
			$next = self::sweep_block( (int) $state['cursor'] );
			// Read again: the block queued pages of its own.
			$state           = self::state();
			$state['cursor'] = $next;
			update_option( self::STATE, $state, false );
		}

		$done = array_slice( $state['queue'], 0, self::PAGES_A_RUN );
		foreach ( $done as $id ) {
			self::check_page( (int) $id );
		}

		delete_transient( self::LOCK );
		$state          = self::state();
		$state['queue'] = array_values( array_diff( $state['queue'], $done ) );
		self::save_state( $state );
	}

	/** @return int|null Where to go on, or null at the end. */
	private static function sweep_block( $after ) {
		global $wpdb;
		$types = TWTAEO_FAQ_Detector::post_types();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- background sweep by ID, which WP_Query cannot page by.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( " . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) AND ID > %d ORDER BY ID LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders only.
				array_merge( $types, array( $after, self::SWEEP_BLOCK ) )
			)
		);
		$ids = array_map( 'intval', $ids );
		if ( $ids ) {
			_prime_post_caches( $ids, false, true );
			self::check_known( $ids );
		}
		return count( $ids ) < self::SWEEP_BLOCK ? null : (int) end( $ids );
	}

	// ── Buttons on the Schema Detector screen ────────────────────────────────

	private static function ajax_post_id() {
		check_ajax_referer( TWTAEO_FAQ_Detector::NONCE_GENERATE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission.', 'twt-aeo-ultimate' ) ) );
		}
		$id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $id || ! get_post( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'That page was not found.', 'twt-aeo-ultimate' ) ) );
		}
		return $id;
	}

	public static function ajax_check() {
		$id = self::ajax_post_id();
		self::check_known( array( $id ) );
		$read = self::check_page( $id );
		$open = self::open();
		if ( ! isset( $open[ $id ] ) ) {
			wp_send_json_success( array( 'open' => false, 'message' => __( 'No duplicate found.', 'twt-aeo-ultimate' ) ) );
		}
		wp_send_json_success(
			array(
				'open'    => true,
				'message' => $read
					/* translators: %s: list of places the schema comes from. */
					? sprintf( __( 'Still there, from: %s.', 'twt-aeo-ultimate' ), implode( '; ', self::describe( $open[ $id ]['sources'] ) ) )
					: __( 'The page could not be opened from your server, so this could not be confirmed.', 'twt-aeo-ultimate' ),
			)
		);
	}

	/** Hide this warning until the page's FAQ schema changes. */
	public static function ajax_ignore() {
		$id  = self::ajax_post_id();
		$all = get_option( self::OPTION, array() );
		if ( isset( $all[ $id ] ) ) {
			$meta            = self::meta( $id );
			$meta['ignored'] = $all[ $id ]['sources'];
			update_post_meta( $id, self::META, $meta );
			unset( $all[ $id ] );
			update_option( self::OPTION, $all );
		}
		wp_send_json_success();
	}
}
