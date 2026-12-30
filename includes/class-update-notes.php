<?php
/**
 * Update Notes: a dated, one-sentence record of a fact that changed on a page.
 *
 * The note is public: shown on the page, in the AI-ready Markdown, and as the
 * page's dateModified. The old wording it retires is private: it feeds the
 * stale claim check (TWTAEO_Stale_Claims) and is never printed anywhere,
 * because printing "replaced the $49 plan" puts the old fact back on the page.
 *
 * Two post meta keys:
 *  - META:     list of {id, date, time, note, author, created}, newest first.
 *  - META_OLD: map of entry id to a list of old phrases. Leaves the server
 *              only in REST responses with context=edit, for people who can
 *              edit the post.
 *
 * Dates: the newest note's date and time count as a meaningful change, through
 * TWTAEO_Freshness_Check::changed_at(). It is worked out when read, so editing
 * or deleting a note corrects every date without anything to undo.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Update_Notes {

	const MODULE    = 'update-notes';
	const META      = '_twtaeo_update_notes';
	const META_OLD  = '_twtaeo_superseded';
	const OPTION    = 'twtaeo_update_notes';
	const SHORTCODE = 'aeo_update_notes';
	const BLOCK     = 'twtaeo/update-notes';
	const ANCHOR    = 'twt-aeo-update-note';

	const MAX_ENTRIES = 50;
	const MAX_NOTE    = 280;
	const MAX_PHRASES = 10;
	const MAX_YEARS   = 10;

	/** Posts whose note has been printed on this request. @var array<int,bool> */
	private static $printed = array();

	/** @var array|null */
	private static $settings = null;

	private function __construct() {}

	public static function register_hooks() {
		// Registered with the module off too, so a placed block or shortcode
		// prints nothing instead of its own code.
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'register_block' ), 20 );

		if ( ! self::is_active() ) {
			return;
		}

		add_action( 'init', array( __CLASS__, 'register_meta' ), 99 ); // After other plugins' post types.
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), 20 );
		add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'product_summary' ), 25 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_style' ) );

		// The SEO plugin's own graph and share tags carry WordPress's modified
		// date; a page with a note gets the same date everywhere.
		add_filter( 'wpseo_schema_graph', array( __CLASS__, 'filter_graph_dates' ), 40 );
		add_filter( 'rank_math/schema/validated_data', array( __CLASS__, 'filter_graph_dates' ), 40 );
		add_filter( 'wpseo_frontend_presentation', array( __CLASS__, 'filter_yoast_presentation' ) );
		add_filter( 'rank_math/opengraph/facebook/article_modified_time', array( __CLASS__, 'filter_modified_tag' ) );
		add_filter( 'rank_math/opengraph/facebook/og_updated_time', array( __CLASS__, 'filter_modified_tag' ) );

		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_meta_change' ), 10, 3 );
		}
	}

	// ── Settings ─────────────────────────────────────────────────────────────

	/** Whether the module is switched on. */
	public static function is_active() {
		return in_array( self::MODULE, (array) get_option( TWTAEO_Module_Loader::OPTION_KEY, array() ), true );
	}

	public static function defaults() {
		return array(
			'post_types'    => array( 'page', 'post', 'product' ),
			'position'      => 'top',  // top | bottom | off
			'entries'       => 1,      // 1 | 3 | 5 | 0 (all)
			'label'         => '',     // Empty = "Updated", translated.
			'styles'        => true,
			'markdown'      => true,
			'stale'         => true,
			'weekly'        => true,
			'weekly_day'    => 0,      // 0 = Sunday
			'weekly_hour'   => 3,
			'dated_history' => true,
			'meta_keys'     => '',
		);
	}

	/**
	 * @param string|null $key One setting, or null for all.
	 * @return mixed
	 */
	public static function settings( $key = null ) {
		if ( null === self::$settings ) {
			$saved          = get_option( self::OPTION, array() );
			self::$settings = array_merge( self::defaults(), is_array( $saved ) ? array_intersect_key( $saved, self::defaults() ) : array() );
		}
		return null === $key ? self::$settings : self::$settings[ $key ];
	}

	/**
	 * @param array $raw Unslashed form values; a missing checkbox means off.
	 */
	public static function save_settings( array $raw ) {
		$types = get_post_types( array( 'public' => true ) );
		unset( $types['attachment'] );
		$keys = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) ( $raw['meta_keys'] ?? '' ) ) as $key ) {
			$key = trim( sanitize_text_field( $key ) );
			if ( '' !== $key && strlen( $key ) <= 100 && self::META !== $key && self::META_OLD !== $key ) {
				$keys[ $key ] = $key;
			}
		}
		$position = (string) ( $raw['position'] ?? 'top' );
		$entries  = (int) ( $raw['entries'] ?? 1 );
		$chosen   = array_map( 'sanitize_key', (array) ( $raw['post_types'] ?? array() ) );
		// A type whose plugin is off right now keeps its saved choice.
		$absent = array_diff( (array) self::settings( 'post_types' ), $types );

		$clean = array(
			'post_types'    => array_values( array_unique( array_merge( array_intersect( $chosen, $types ), $absent ) ) ),
			'position'      => in_array( $position, array( 'top', 'bottom', 'off' ), true ) ? $position : 'top',
			'entries'       => in_array( $entries, array( 0, 1, 3, 5 ), true ) ? $entries : 1,
			'label'         => mb_substr( sanitize_text_field( (string) ( $raw['label'] ?? '' ) ), 0, 40 ),
			'styles'        => ! empty( $raw['styles'] ),
			'markdown'      => ! empty( $raw['markdown'] ),
			'stale'         => ! empty( $raw['stale'] ),
			'weekly'        => ! empty( $raw['weekly'] ),
			'weekly_day'    => max( 0, min( 6, (int) ( $raw['weekly_day'] ?? 0 ) ) ),
			'weekly_hour'   => max( 0, min( 23, (int) ( $raw['weekly_hour'] ?? 3 ) ) ),
			'dated_history' => ! empty( $raw['dated_history'] ),
			'meta_keys'     => implode( "\n", array_slice( $keys, 0, 50 ) ),
		);
		update_option( self::OPTION, $clean );
		self::$settings = null;

		/** Fires after the Update Notes settings are saved. */
		do_action( 'twtaeo_update_notes_settings_saved' );
	}

	/** Forget settings read earlier in this request. */
	public static function reset() {
		self::$settings = null;
		self::$printed  = array();
	}

	/** Whether notes are on for a post type. */
	public static function applies_to( $post_type ) {
		return self::is_active() && in_array( $post_type, (array) self::settings( 'post_types' ), true );
	}

	/** Whether the block editor can save a type's notes through the REST meta field. */
	public static function rest_ready( $post_type ) {
		$type = get_post_type_object( $post_type );
		return $type && $type->show_in_rest && post_type_supports( $post_type, 'custom-fields' );
	}

	/** The word before the date. */
	public static function label() {
		$label = (string) self::settings( 'label' );
		return '' !== $label ? $label : __( 'Updated', 'twt-aeo-ultimate' );
	}

	// ── Reading ──────────────────────────────────────────────────────────────

	/**
	 * A post's notes, newest first.
	 *
	 * @param int $post_id
	 * @return array<int,array{id:string,date:string,time:string,note:string,author:int,created:int}>
	 */
	public static function get_notes( $post_id ) {
		return self::shape_notes( get_post_meta( (int) $post_id, self::META, true ) );
	}

	/**
	 * A post's old wording, by entry id. Private: admin and scanner use only.
	 *
	 * @param int $post_id
	 * @return array<string,string[]>
	 */
	public static function get_old_wording( $post_id ) {
		return self::shape_old( get_post_meta( (int) $post_id, self::META_OLD, true ) );
	}

	/** Keep only well-formed entries, in order. Also the meta sanitize callback. */
	public static function shape_notes( $raw ) {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $e ) {
			if ( ! is_array( $e ) || empty( $e['id'] ) || empty( $e['date'] ) || ! isset( $e['note'] ) || ! is_scalar( $e['note'] ) ) {
				continue;
			}
			$id   = (string) $e['id'];
			$date = (string) $e['date'];
			$time = isset( $e['time'] ) ? (string) $e['time'] : '';
			$note = sanitize_text_field( (string) $e['note'] );
			if ( ! preg_match( '/^[A-Za-z0-9]{12}$/', $id ) || ! self::valid_date( $date ) || '' === $note ) {
				continue;
			}
			$out[ $id ] = array(
				'id'      => $id,
				'date'    => $date,
				'time'    => preg_match( '/^([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/', $time ) ? $time : '00:00:00',
				'note'    => mb_substr( $note, 0, self::MAX_NOTE ),
				'author'  => (int) ( $e['author'] ?? 0 ),
				'created' => (int) ( $e['created'] ?? 0 ),
			);
		}
		$out = array_values( $out );
		usort(
			$out,
			static function ( $a, $b ) {
				return strcmp( $b['date'] . $b['time'], $a['date'] . $a['time'] ) ?: $b['created'] <=> $a['created'];
			}
		);
		return array_slice( $out, 0, self::MAX_ENTRIES );
	}

	/** Keep only well-formed phrases. Also the meta sanitize callback. */
	public static function shape_old( $raw ) {
		$out = array();
		foreach ( is_array( $raw ) || is_object( $raw ) ? (array) $raw : array() as $id => $phrases ) {
			if ( ! preg_match( '/^[A-Za-z0-9]{12}$/', (string) $id ) ) {
				continue;
			}
			$list = self::split_phrases( $phrases );
			if ( $list ) {
				$out[ $id ] = array_slice( $list, 0, self::MAX_PHRASES );
			}
		}
		return $out;
	}

	/** One phrase per line, trimmed, without repeats. */
	private static function split_phrases( $phrases ) {
		$text = is_array( $phrases ) ? implode( "\n", array_filter( $phrases, 'is_scalar' ) ) : ( is_scalar( $phrases ) ? (string) $phrases : '' );
		$list = array_map( 'trim', explode( "\n", sanitize_textarea_field( $text ) ) );
		return array_values( array_unique( array_filter( $list, 'strlen' ) ) );
	}

	private static function valid_date( $date ) {
		return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** Unix time of an entry. */
	public static function timestamp( array $entry ) {
		$at = date_create_immutable( $entry['date'] . ' ' . $entry['time'], wp_timezone() );
		return $at ? $at->getTimestamp() : 0;
	}

	/**
	 * When the newest note is dated, for the page's modified date. 0 without one.
	 *
	 * @param WP_Post|int $post
	 * @return int
	 */
	public static function newest_timestamp( $post ) {
		$post = get_post( $post );
		if ( ! $post || ! self::applies_to( $post->post_type ) ) {
			return 0;
		}
		$notes = self::get_notes( $post->ID );
		return $notes ? min( time(), self::timestamp( $notes[0] ) ) : 0;
	}

	/** An entry's date in the site's format. */
	public static function display_date( $date ) {
		$at = date_create_immutable( $date . ' 12:00:00', wp_timezone() );
		return $at ? (string) wp_date( get_option( 'date_format' ), $at->getTimestamp() ) : $date;
	}

	// ── Saving ───────────────────────────────────────────────────────────────

	/**
	 * Check and complete what an editor sent. Entries that did not change are
	 * kept as stored, whatever today's rules say about them.
	 *
	 * @param int   $post_id 0 for a post that is not saved yet.
	 * @param array $raw     Every entry the post should have.
	 * @param array $raw_old Old wording by entry id.
	 * @return array{notes:array,old:array}|WP_Error Nothing is saved on an error.
	 */
	public static function prepare( $post_id, $raw, $raw_old ) {
		$stored = array();
		foreach ( $post_id ? self::get_notes( $post_id ) : array() as $e ) {
			$stored[ $e['id'] ] = $e;
		}
		$stored_old = $post_id ? self::get_old_wording( $post_id ) : array();
		$raw        = array_values( array_filter( (array) $raw, 'is_array' ) );
		$raw_old    = (array) $raw_old;

		if ( count( $raw ) > self::MAX_ENTRIES ) {
			return self::error(
				/* translators: %d: maximum number of notes. */
				sprintf( __( 'A page can have up to %d update notes. Delete an old one first.', 'twt-aeo-ultimate' ), self::MAX_ENTRIES )
			);
		}

		$today = wp_date( 'Y-m-d' );
		$first = ( (int) substr( $today, 0, 4 ) - self::MAX_YEARS ) . substr( $today, 4 );
		$notes = array();
		$old   = array();

		foreach ( $raw as $e ) {
			$sent = isset( $e['id'] ) ? (string) $e['id'] : '';
			$id   = $sent;
			if ( ! preg_match( '/^[A-Za-z0-9]{12}$/', $id ) || isset( $notes[ $id ] ) ) {
				$id = wp_generate_password( 12, false );
			}
			$was  = $stored[ $id ] ?? null;
			$date = isset( $e['date'] ) && '' !== $e['date'] ? (string) $e['date'] : ( $was ? $was['date'] : $today );
			$note = sanitize_text_field( (string) ( $e['note'] ?? '' ) );

			if ( ! $was || $was['date'] !== $date || $was['note'] !== $note ) {
				if ( '' === $note ) {
					return self::error( __( 'Write what changed before saving the update note.', 'twt-aeo-ultimate' ) );
				}
				if ( mb_strlen( $note ) > self::MAX_NOTE ) {
					return self::error(
						/* translators: %d: maximum number of characters. */
						sprintf( __( 'An update note can have up to %d characters.', 'twt-aeo-ultimate' ), self::MAX_NOTE )
					);
				}
				if ( ! self::valid_date( $date ) ) {
					return self::error( __( 'The update note needs a valid date.', 'twt-aeo-ultimate' ) );
				}
				if ( $date > $today ) {
					return self::error( __( 'An update note cannot be dated in the future.', 'twt-aeo-ultimate' ) );
				}
				if ( $date < $first ) {
					return self::error(
						/* translators: %d: number of years. */
						sprintf( __( 'An update note can be dated up to %d years back.', 'twt-aeo-ultimate' ), self::MAX_YEARS )
					);
				}
			}

			$notes[ $id ] = array(
				'id'      => $id,
				'date'    => $date,
				// A new date gets the current time, so today's never lands in the future.
				'time'    => $was && $was['date'] === $date ? $was['time'] : wp_date( 'H:i:s' ),
				'note'    => $note,
				'author'  => $was ? $was['author'] : get_current_user_id(),
				'created' => $was ? $was['created'] : time(),
			);

			$phrases = self::split_phrases( $raw_old[ $sent ] ?? array() );
			if ( $phrases && ( $stored_old[ $id ] ?? array() ) !== $phrases ) {
				$problem = self::phrases_error( $phrases );
				if ( $problem ) {
					return $problem;
				}
			}
			if ( $phrases ) {
				$old[ $id ] = $phrases;
			}
		}

		return array(
			'notes' => self::shape_notes( $notes ),
			'old'   => $old,
		);
	}

	/** @return WP_Error|null */
	private static function phrases_error( array $phrases ) {
		if ( count( $phrases ) > self::MAX_PHRASES ) {
			return self::error(
				/* translators: %d: maximum number of phrases. */
				sprintf( __( 'Old wording can have up to %d phrases, one per line.', 'twt-aeo-ultimate' ), self::MAX_PHRASES )
			);
		}
		foreach ( $phrases as $phrase ) {
			switch ( TWTAEO_Stale_Matcher::problem( $phrase ) ) {
				case '':
					break;
				case 'number':
					/* translators: %s: the phrase. */
					return self::error( sprintf( __( 'Old wording "%s" is a bare number and would match too much. Add its currency or unit, such as $49 or 49 seats.', 'twt-aeo-ultimate' ), $phrase ) );
				case 'long':
					/* translators: %d: maximum number of characters. */
					return self::error( sprintf( __( 'Each old wording phrase can have up to %d characters.', 'twt-aeo-ultimate' ), TWTAEO_Stale_Matcher::MAX_LENGTH ) );
				default:
					/* translators: 1: the phrase, 2: minimum number of characters. */
					return self::error( sprintf( __( 'Old wording "%1$s" is too short to check. Use at least %2$d characters; a short price can be written in full, such as $5.00.', 'twt-aeo-ultimate' ), $phrase, TWTAEO_Stale_Matcher::MIN_LENGTH ) );
			}
		}
		return null;
	}

	private static function error( $message ) {
		return new WP_Error( 'twtaeo_update_note', $message, array( 'status' => 400 ) );
	}

	/**
	 * Replace a post's notes and old wording.
	 *
	 * @return true|WP_Error
	 */
	public static function save( $post_id, $raw, $raw_old ) {
		$clean = self::prepare( $post_id, $raw, $raw_old );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		self::store( $post_id, self::META_OLD, $clean['old'] ); // First, so the index is right when the notes change.
		self::store( $post_id, self::META, $clean['notes'] );
		return true;
	}

	private static function store( $post_id, $key, $value ) {
		if ( $value ) {
			update_post_meta( $post_id, $key, wp_slash( $value ) );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}

	/**
	 * Add one note, keeping the others.
	 *
	 * @param int      $post_id
	 * @param string   $note
	 * @param string   $date    Y-m-d, or '' for today.
	 * @param string[] $phrases Old wording.
	 * @return true|WP_Error
	 */
	public static function add_note( $post_id, $note, $date = '', array $phrases = array() ) {
		$id    = wp_generate_password( 12, false );
		$notes = self::get_notes( $post_id );
		array_unshift(
			$notes,
			array(
				'id'   => $id,
				'date' => $date,
				'note' => $note,
			)
		);
		return self::save( $post_id, $notes, array( $id => $phrases ) + self::get_old_wording( $post_id ) );
	}

	// ── REST ─────────────────────────────────────────────────────────────────

	/** Make both keys part of the block editor's save, for the enabled types. */
	public static function register_meta() {
		$auth = static function ( $allowed, $meta_key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		};
		foreach ( (array) self::settings( 'post_types' ) as $type ) {
			if ( ! post_type_exists( $type ) ) {
				continue;
			}
			// Filters first: a type is never exposed without them.
			add_filter( "rest_prepare_{$type}", array( __CLASS__, 'rest_hide_private' ), 99, 3 );
			add_filter( "rest_pre_insert_{$type}", array( __CLASS__, 'rest_validate' ), 10, 2 );

			register_post_meta(
				$type,
				self::META,
				array(
					'type'              => 'array',
					'single'            => true,
					'auth_callback'     => $auth,
					'sanitize_callback' => array( __CLASS__, 'shape_notes' ),
					'show_in_rest'      => array(
						'schema' => array(
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'      => array( 'type' => 'string' ),
									'date'    => array( 'type' => 'string' ),
									'time'    => array( 'type' => 'string' ),
									'note'    => array( 'type' => 'string' ),
									'author'  => array( 'type' => 'integer' ),
									'created' => array( 'type' => 'integer' ),
								),
							),
						),
					),
				)
			);
			register_post_meta(
				$type,
				self::META_OLD,
				array(
					'type'              => 'object',
					'single'            => true,
					'auth_callback'     => $auth,
					'sanitize_callback' => array( __CLASS__, 'shape_old' ),
					'show_in_rest'      => array(
						'schema' => array(
							'context'              => array( 'edit' ),
							'additionalProperties' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
					),
				)
			);
		}
	}

	/**
	 * Registered meta shows in every REST response. Both keys leave only for
	 * someone editing the post.
	 *
	 * @param WP_REST_Response $response
	 * @param WP_Post          $post
	 * @param WP_REST_Request  $request
	 * @return WP_REST_Response
	 */
	public static function rest_hide_private( $response, $post, $request ) {
		if ( 'edit' === $request['context'] && current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( isset( $data['meta'] ) && is_array( $data['meta'] ) ) {
			unset( $data['meta'][ self::META ], $data['meta'][ self::META_OLD ] );
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Check notes before WordPress saves anything, so a rejected note leaves
	 * the post as it was.
	 *
	 * @param stdClass|WP_Error $prepared
	 * @param WP_REST_Request   $request
	 * @return stdClass|WP_Error
	 */
	public static function rest_validate( $prepared, $request ) {
		$meta = $request['meta'];
		if ( is_wp_error( $prepared ) || ! is_array( $meta ) || ( ! array_key_exists( self::META, $meta ) && ! array_key_exists( self::META_OLD, $meta ) ) ) {
			return $prepared;
		}
		$post_id = (int) $request['id'];
		$clean   = self::prepare(
			$post_id,
			array_key_exists( self::META, $meta ) ? (array) $meta[ self::META ] : self::get_notes( $post_id ),
			array_key_exists( self::META_OLD, $meta ) ? (array) $meta[ self::META_OLD ] : self::get_old_wording( $post_id )
		);
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		// Old wording first, as in save().
		unset( $meta[ self::META ], $meta[ self::META_OLD ] );
		$meta[ self::META_OLD ] = $clean['old'];
		$meta[ self::META ]     = $clean['notes'];
		$request['meta']        = $meta;
		return $prepared;
	}

	// ── The page ─────────────────────────────────────────────────────────────

	/**
	 * The note as HTML. Only the note, its date and the label are printed.
	 *
	 * @param int      $post_id
	 * @param int|null $entries How many notes, 0 for all, null for the setting.
	 * @return string
	 */
	public static function render( $post_id, $entries = null ) {
		$post = get_post( $post_id );
		if ( ! $post || ! self::applies_to( $post->post_type ) || post_password_required( $post ) ) {
			return '';
		}
		$notes = self::shown_notes( $post->ID, $entries );
		if ( ! $notes ) {
			return '';
		}
		$newest = array_shift( $notes );
		$id     = empty( self::$printed[ $post->ID ] ) ? ' id="' . esc_attr( self::ANCHOR ) . '"' : '';

		self::$printed[ $post->ID ] = true;

		$html = '<aside class="twt-aeo-update-note"' . $id . ' aria-label="' . esc_attr__( 'Update note', 'twt-aeo-ultimate' ) . '">'
			. '<p class="twt-aeo-update-note__text"><strong>' . esc_html( self::label() ) . ' ' . self::time_tag( $newest['date'] ) . ':</strong> ' . esc_html( $newest['note'] ) . '</p>';
		if ( $notes ) {
			$html .= '<details class="twt-aeo-update-note__history"><summary>' . esc_html__( 'Update history', 'twt-aeo-ultimate' ) . '</summary><ul>';
			foreach ( $notes as $e ) {
				$html .= '<li>' . self::time_tag( $e['date'] ) . ': ' . esc_html( $e['note'] ) . '</li>';
			}
			$html .= '</ul></details>';
		}
		return $html . '</aside>';
	}

	private static function time_tag( $date ) {
		return '<time datetime="' . esc_attr( $date ) . '">' . esc_html( self::display_date( $date ) ) . '</time>';
	}

	private static function shown_notes( $post_id, $entries = null ) {
		$entries = null === $entries ? (int) self::settings( 'entries' ) : (int) $entries;
		$notes   = self::get_notes( $post_id );
		return $entries > 0 ? array_slice( $notes, 0, $entries ) : $notes;
	}

	/**
	 * Put the note at the top or bottom of the page's own content.
	 *
	 * @param string $content
	 * @return string
	 */
	public static function filter_content( $content ) {
		$position = self::settings( 'position' );
		if ( 'off' === $position || is_admin() || is_feed() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		if ( doing_filter( 'get_the_excerpt' ) || doing_filter( 'wp_trim_excerpt' ) ) {
			return $content;
		}
		$post = get_post();
		if ( ! $post || (int) get_queried_object_id() !== (int) $post->ID || self::is_placed( $post, $content ) ) {
			return $content;
		}
		$note = self::render( $post->ID );
		return 'bottom' === $position ? $content . $note : $note . $content;
	}

	/** Whether the author, a template or the product summary shows the note already. */
	private static function is_placed( $post, $content ) {
		return ( 'product' === $post->post_type && ! empty( self::$printed[ $post->ID ] ) )
			|| false !== strpos( (string) $content, 'class="twt-aeo-update-note"' )
			|| has_block( self::BLOCK, $post )
			|| has_shortcode( (string) $post->post_content, self::SHORTCODE );
	}

	/**
	 * Products: beside the price, because a product without a long description
	 * never runs the_content.
	 */
	public static function product_summary() {
		$post = get_post();
		if ( ! $post || ! is_singular( 'product' ) || (int) get_queried_object_id() !== (int) $post->ID || 'off' === self::settings( 'position' ) || self::is_placed( $post, '' ) ) {
			return;
		}
		echo self::render( $post->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render() escapes each value.
	}

	/** [aeo_update_notes], or [aeo_update_notes entries="5"] (0 for all). */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'entries' => '' ), $atts, self::SHORTCODE );
		return self::render( get_the_ID(), '' === $atts['entries'] ? null : absint( $atts['entries'] ) );
	}

	/** The "Update notes" block; its editor script is registered by TWTAEO_Update_Notes_Editor. */
	public static function register_block() {
		register_block_type(
			self::BLOCK,
			array(
				'api_version'     => 3,
				'title'           => __( 'Update notes', 'twt-aeo-ultimate' ),
				'category'        => 'text',
				'icon'            => 'backup',
				'description'     => __( 'Shows this page\'s update notes here instead of at the top or bottom.', 'twt-aeo-ultimate' ),
				'uses_context'    => array( 'postId' ),
				'supports'        => array(
					'html'     => false,
					'multiple' => false,
				),
				'render_callback' => static function ( $attributes, $content, $block ) {
					return self::render( ! empty( $block->context['postId'] ) ? (int) $block->context['postId'] : get_the_ID() );
				},
			)
		);
	}

	/** A few rules of CSS, only on pages that show a note. */
	public static function enqueue_style() {
		if ( ! self::settings( 'styles' ) || ! is_singular() || ! self::applies_to( (string) get_post_type( get_queried_object_id() ) ) || ! self::get_notes( get_queried_object_id() ) ) {
			return;
		}
		/**
		 * Whether to load the update note's stylesheet.
		 *
		 * @param bool $load
		 */
		if ( apply_filters( 'twtaeo_update_notes_styles', true ) ) {
			wp_enqueue_style( 'twt-aeo-update-notes', TWTAEO_PLUGIN_URL . 'public/css/update-notes.css', array(), TWTAEO_VERSION );
		}
	}

	/**
	 * For the Last Updated badge: the newest note's date, and a link when the
	 * note itself is on the page.
	 *
	 * @param WP_Post $post
	 * @return array{datetime:string,label:string,link:string}|null
	 */
	public static function badge( $post ) {
		if ( ! self::applies_to( $post->post_type ) ) {
			return null;
		}
		$notes = self::get_notes( $post->ID );
		if ( ! $notes ) {
			return null;
		}
		$shown = 'off' !== self::settings( 'position' ) || self::is_placed( $post, '' );
		return array(
			'datetime' => (string) wp_date( 'c', self::timestamp( $notes[0] ) ),
			'label'    => self::display_date( $notes[0]['date'] ),
			'link'     => $shown ? '#' . self::ANCHOR : '',
		);
	}

	// ── Markdown ─────────────────────────────────────────────────────────────

	/**
	 * Add the note under the H1 of a page's Markdown, and the history at the end.
	 *
	 * @param string  $markdown Without front matter.
	 * @param WP_Post $post
	 * @return string
	 */
	public static function add_to_markdown( $markdown, $post ) {
		if ( ! self::applies_to( $post->post_type ) || ! self::settings( 'markdown' ) || post_password_required( $post ) ) {
			return $markdown;
		}
		$notes = self::shown_notes( $post->ID );
		if ( ! $notes ) {
			return $markdown;
		}
		$plain = static function ( $text ) {
			return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		};
		$line  = '**' . $plain( self::label() ) . ' ' . $notes[0]['date'] . ':** ' . $plain( $notes[0]['note'] );

		if ( preg_match( '/^# [^\n]*(?:\n|$)/m', $markdown, $m, PREG_OFFSET_CAPTURE ) ) {
			$end      = $m[0][1] + strlen( $m[0][0] );
			$markdown = rtrim( substr( $markdown, 0, $end ) ) . "\n\n" . $line . "\n\n" . ltrim( substr( $markdown, $end ), "\n" );
		} else {
			$markdown = $line . "\n\n" . $markdown;
		}

		if ( 1 !== (int) self::settings( 'entries' ) ) {
			$markdown = rtrim( $markdown ) . "\n\n## " . __( 'Update history', 'twt-aeo-ultimate' ) . "\n\n";
			foreach ( $notes as $e ) {
				$markdown .= '- ' . $e['date'] . ': ' . $plain( $e['note'] ) . "\n";
			}
		}
		return $markdown;
	}

	// ── SEO plugins' dates ───────────────────────────────────────────────────

	/** The date to publish for the page being viewed, or '' when it has no note. */
	private static function current_date() {
		if ( ! is_singular() ) {
			return '';
		}
		$post = get_post( get_queried_object_id() );
		return $post && self::newest_timestamp( $post ) ? (string) TWTAEO_Freshness_Check::modified_time( 'c', true, $post ) : '';
	}

	/**
	 * @param mixed $graph Yoast's or Rank Math's nodes.
	 * @return mixed
	 */
	public static function filter_graph_dates( $graph ) {
		$date = is_array( $graph ) ? self::current_date() : '';
		if ( '' === $date ) {
			return $graph;
		}
		foreach ( $graph as $i => $node ) {
			// Only nodes about this page; a ProfilePage or Person has its own dates.
			if ( is_array( $node ) && isset( $node['dateModified'] ) && ! array_intersect( (array) ( $node['@type'] ?? array() ), array( 'ProfilePage', 'Person' ) ) ) {
				$graph[ $i ]['dateModified'] = $date;
			}
		}
		return $graph;
	}

	/** Yoast's article:modified_time. */
	public static function filter_yoast_presentation( $presentation ) {
		$date = is_object( $presentation ) ? self::current_date() : '';
		if ( '' !== $date && ! empty( $presentation->open_graph_article_modified_time ) ) {
			$presentation->open_graph_article_modified_time = $date;
		}
		return $presentation;
	}

	/** Rank Math's article:modified_time and og:updated_time. */
	public static function filter_modified_tag( $value ) {
		$date = self::current_date();
		return '' !== $date && $value ? $date : $value;
	}

	// ── Caches ───────────────────────────────────────────────────────────────

	/**
	 * A note can change without the post being saved (REST, another plugin), so
	 * this listens to the meta itself.
	 *
	 * @param int|int[] $meta_id
	 * @param int       $post_id
	 * @param string    $meta_key
	 */
	public static function on_meta_change( $meta_id, $post_id, $meta_key ) {
		if ( self::META === $meta_key ) {
			self::purge( (int) $post_id );
		}
	}

	/** Clear every cached copy of a page: WordPress's, this plugin's and the page cache's. */
	public static function purge( $post_id ) {
		clean_post_cache( $post_id );
		if ( class_exists( 'TWTAEO_Sitemap_Generator' ) ) {
			TWTAEO_Sitemap_Generator::flush_cache(); // Holds lastmod dates.
		}
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return;
		}
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $post_id );
		}
		if ( function_exists( 'wpsc_delete_post_cache' ) ) {
			wpsc_delete_post_cache( $post_id );
		}
		if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
			wpfc_clear_post_cache_by_id( $post_id );
		}
		do_action( 'litespeed_purge_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own hook.

		/**
		 * Fires when a page's update notes change, for caches not covered above.
		 *
		 * @param int $post_id
		 */
		do_action( 'twtaeo_update_notes_changed', $post_id );
	}
}
