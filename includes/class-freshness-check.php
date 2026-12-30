<?php
/**
 * Freshness Check: does the "last modified" date match the content?
 *
 * WordPress moves post_modified on every save, including a typo fix, a
 * changed year in a heading, or a re-save to bump the date. That date is
 * what feeds schema dateModified, sitemap lastmod, article:modified_time and
 * any "Updated on" line. A page that says "updated last week" over content
 * that has not meaningfully changed in two years is the case the December
 * 2026 Search Quality Rater Guidelines name in section 9.4 ("pages with fake
 * dates that trick readers into thinking old content is new"): Low or Lowest.
 *
 * So this class keeps a second date per post: when the CONTENT last changed
 * meaningfully. It stores a compact fingerprint of the text as of that
 * change, compares every save against it, and only moves the date when the
 * text has drifted far enough to count. Small edits accumulate against the
 * same baseline, so ten typo fixes in a row still add up to an update if
 * together they change enough.
 *
 * Fingerprint: a bottom-k MinHash sketch over 3-word shingles of the
 * normalized text. 128 integers estimate how much of the text is shared
 * between two versions to within a few percent, with no need to keep old
 * text around. Revisions, when the site keeps them, seed the date the first
 * time a post is seen, so existing pages get a real history on day one.
 *
 * Two uses:
 *  - analyze(): the check. Flags a page whose modified date runs well ahead
 *    of its last meaningful change, when that gap is still published.
 *  - modified_time(): the honest date. This plugin's own date outputs (the
 *    Last Updated badge, Article/News/graph dateModified, sitemap lastmod,
 *    article:modified_time) read it instead of post_modified, so the plugin
 *    never manufactures the signal it warns about. Filter
 *    `twtaeo_honest_modified_dates` returns false to restore WordPress's date.
 *
 * Products are out of scope: price and stock live in meta, not post_content,
 * and a product page is meant to change when they do.
 *
 * An update note (TWTAEO_Update_Notes) is a meaningful change by definition,
 * dated by its author: the published date is the later of the two. Products
 * with a note follow it too.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Freshness_Check {

	/** Fingerprint record: {v, sketch[], words, changed_at, source}. */
	const META = '_twtaeo_content_fp';

	/** Bump when normalization or sketching changes; old records are reseeded. */
	const FP_VERSION = 1;

	/** Sketch size. Standard error on the overlap estimate is about 3-4%. */
	const SKETCH_K = 128;

	/** Words per shingle. */
	const SHINGLE = 3;

	/**
	 * Share of shingles that must differ before a change counts. Swapping one
	 * word touches three shingles, so 12% is roughly 4% of the words
	 * rewritten: a paragraph in a 1,500-word article, not a year in a heading.
	 */
	const MIN_DISTANCE = 0.12;

	/** Or this many words added/removed outright (or 5% of the page, whichever is larger). */
	const MIN_WORD_DELTA = 60;

	/** Gap between the modified date and the last real change before it is flagged. */
	const GAP_DAYS = 30;

	/** Revisions read when seeding a post's history. */
	const REVISION_CAP = 50;

	private function __construct() {}

	/** Bind the save hook. Runs before Scan_Store (20) so the score sees the new record. */
	public static function register_hooks() {
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 15, 2 );
	}

	/**
	 * Post types this applies to: everything scannable except products.
	 *
	 * @param string $post_type
	 * @return bool
	 */
	public static function applies_to( $post_type ) {
		if ( 'product' === $post_type || 'product_variation' === $post_type ) {
			return false;
		}
		$types = class_exists( 'TWTAEO_Scan_Store' ) ? TWTAEO_Scan_Store::get_scannable_post_types() : array( 'post', 'page' );
		return in_array( $post_type, (array) $types, true );
	}

	// ── Recording ─────────────────────────────────────────────────────────────

	/**
	 * Compare the saved text against the stored baseline and move the
	 * meaningful-change date only when the text has drifted far enough.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 */
	public static function on_save_post( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || ! $post instanceof WP_Post ) {
			return;
		}
		if ( 'trash' === $post->post_status || 'auto-draft' === $post->post_status || ! self::applies_to( $post->post_type ) ) {
			return;
		}

		$record = self::get_record( $post_id );
		if ( null === $record ) {
			// First sight. The revision for this save already exists (core
			// writes it on post_updated, before save_post), so seeding covers it.
			self::seed( $post );
			return;
		}

		$sig = self::signature( $post->post_content );
		if ( ! self::is_substantive( $record, $sig, $post ) ) {
			return; // Keep the old baseline: small edits accumulate against it.
		}

		self::put_record( $post_id, $sig, self::post_time( $post, 'post_modified_gmt' ), 'save' );
	}

	/**
	 * Build a post's record from its revisions: the meaningful-change date is
	 * the earliest revision in the unbroken run (newest backwards) whose text
	 * is still essentially today's text.
	 *
	 * @param WP_Post $post
	 * @return array The stored record.
	 */
	public static function seed( $post ) {
		$current   = self::signature( $post->post_content );
		$changed   = null;
		$exhausted = true;
		$checked   = 0;

		if ( wp_revisions_enabled( $post ) ) {
			$revisions = wp_get_post_revisions(
				$post->ID,
				array(
					'order'          => 'DESC',
					'orderby'        => 'date ID',
					'posts_per_page' => self::REVISION_CAP,
					'check_enabled'  => false,
				)
			);
			foreach ( $revisions as $rev ) {
				if ( wp_is_post_autosave( $rev ) ) {
					continue;
				}
				$checked++;
				$rev_sig = self::signature( $rev->post_content );
				if ( self::is_substantive( array( 'sketch' => $rev_sig['sketch'], 'words' => $rev_sig['words'] ), $current, $post ) ) {
					$exhausted = false;
					break;
				}
				$changed = self::post_time( $rev, 'post_modified_gmt' );
			}
			if ( $exhausted && count( $revisions ) >= self::REVISION_CAP ) {
				$exhausted = false; // Older history exists that was not read.
			}
		}

		if ( $checked > 0 && $exhausted ) {
			// Text unchanged since the first revision on record: since publication.
			$changed = self::post_time( $post, 'post_date_gmt' );
			$source  = 'revisions';
		} elseif ( null !== $changed ) {
			$source = 'revisions';
		} else {
			// No usable history. Trust WordPress's date rather than guess.
			$changed = self::post_time( $post, 'post_modified_gmt' );
			$source  = 'baseline';
		}

		return self::put_record( $post->ID, $current, $changed, $source );
	}

	// ── Author override ───────────────────────────────────────────────────────

	/**
	 * The author says the last save was a meaningful update, whatever its size:
	 * a corrected figure, a changed recommendation, a new safety note. Small
	 * edits like these are real updates and deserve a new date.
	 *
	 * Marks the SAVED text, so the date becomes the last save (changed_at is
	 * clamped to post_modified). The record it replaces is kept under 'prev'
	 * so one click can be taken back.
	 *
	 * @param WP_Post $post
	 * @return array The stored record.
	 */
	public static function mark_meaningful( $post ) {
		$old    = self::get_record( $post->ID );
		$record = self::put_record( $post->ID, self::signature( $post->post_content ), self::post_time( $post, 'post_modified_gmt' ), 'manual' );
		if ( $old ) {
			unset( $old['prev'] );
			$record['prev'] = $old;
			update_post_meta( $post->ID, self::META, $record );
		}
		return $record;
	}

	/**
	 * Take back the last mark_meaningful(). False when there is nothing to undo.
	 *
	 * @param WP_Post $post
	 * @return bool
	 */
	public static function undo_mark( $post ) {
		$record = self::get_record( $post->ID );
		if ( ! $record || 'manual' !== ( $record['source'] ?? '' ) || empty( $record['prev'] ) || ! is_array( $record['prev'] ) ) {
			return false;
		}
		update_post_meta( $post->ID, self::META, $record['prev'] );
		return true;
	}

	/**
	 * What the editor panel shows. Null for drafts and types this does not cover.
	 *
	 * @param WP_Post $post
	 * @return array|null {changed, modified, minor_since, can_undo, publishes}
	 */
	public static function panel_state( $post ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || ! self::applies_to( $post->post_type ) ) {
			return null;
		}
		if ( null === self::get_record( $post->ID ) ) {
			self::seed( $post );
		}
		$record   = self::get_record( $post->ID );
		$changed  = self::changed_at( $post );
		$modified = self::post_time( $post, 'post_modified_gmt' );
		if ( null === $changed || ! $record ) {
			return null;
		}
		$fmt = get_option( 'date_format' );

		return array(
			'changed'     => wp_date( $fmt, $changed ),
			'modified'    => wp_date( $fmt, $modified ),
			// Saved since the last meaningful change, with edits too small to count.
			'minor_since' => $modified - $changed >= HOUR_IN_SECONDS,
			'can_undo'    => 'manual' === ( $record['source'] ?? '' ) && ! empty( $record['prev'] ),
			// Whether the date engines see follows this one.
			'publishes'   => self::honest_dates_enabled() && ! ( class_exists( 'TWTAEO_AI_Description' ) && TWTAEO_AI_Description::seo_plugin_active() ),
		);
	}

	// ── Reading ───────────────────────────────────────────────────────────────

	/**
	 * Unix time (GMT) of the last meaningful content change, clamped between
	 * the publish date and post_modified. Null when there is no record.
	 *
	 * @param WP_Post|int $post
	 * @return int|null
	 */
	public static function changed_at( $post ) {
		$post = get_post( $post );
		if ( ! $post || ! self::applies_to( $post->post_type ) ) {
			return null;
		}
		$record = self::get_record( $post->ID );
		if ( null === $record ) {
			return null;
		}
		$published = self::post_time( $post, 'post_date_gmt' );
		$modified  = self::post_time( $post, 'post_modified_gmt' );
		$at        = (int) $record['changed_at'];
		if ( $modified > 0 ) {
			$at = min( $at, $modified );
		}
		if ( $published > 0 ) {
			$at = max( $at, $published );
		}
		return max( $at, self::note_time( $post ) );
	}

	/**
	 * Unix time of the post's newest update note, never before publication.
	 * 0 when it has none.
	 *
	 * @param WP_Post $post
	 * @return int
	 */
	private static function note_time( $post ) {
		$at = class_exists( 'TWTAEO_Update_Notes' ) ? TWTAEO_Update_Notes::newest_timestamp( $post ) : 0;
		return $at ? max( $at, self::post_time( $post, 'post_date_gmt' ) ) : 0;
	}

	/**
	 * Whether this plugin publishes the meaningful-change date in place of
	 * WordPress's. On by default.
	 *
	 * @return bool
	 */
	public static function honest_dates_enabled() {
		/**
		 * Publish the last meaningful content change as this plugin's modified
		 * date (schema dateModified, sitemap lastmod, article:modified_time,
		 * Last Updated badge). Return false to publish WordPress's
		 * post_modified as before.
		 *
		 * @param bool $enabled
		 */
		return (bool) apply_filters( 'twtaeo_honest_modified_dates', true );
	}

	/**
	 * Drop-in for get_post_modified_time() used by this plugin's own outputs.
	 *
	 * @param string           $format PHP date format.
	 * @param bool             $gmt    True for UTC.
	 * @param WP_Post|int|null $post
	 * @return string|int|false
	 */
	public static function modified_time( $format = 'c', $gmt = true, $post = null ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		$at   = self::honest_dates_enabled() ? self::changed_at( $post ) : null;
		$note = self::note_time( $post );
		if ( $note ) {
			// Also for products, and with honest dates switched off.
			$at = max( $note, null === $at ? self::post_time( $post, 'post_modified_gmt' ) : $at );
			if ( 'c' === $format && $at === $note ) {
				// In site time, so the date part is the day printed on the page.
				return wp_date( 'c', $at );
			}
		}
		if ( null === $at ) {
			return get_post_modified_time( $format, $gmt, $post );
		}
		if ( 'U' === $format || 'G' === $format ) {
			return $at;
		}
		return $gmt ? gmdate( $format, $at ) : wp_date( $format, $at );
	}

	/**
	 * The check. Null when it does not apply or there is no record yet.
	 *
	 * @param WP_Post|int $post
	 * @return array|null {modified, changed_at, gap_days, exposed, corrected, source, flag}
	 */
	public static function analyze( $post ) {
		$post = get_post( $post );
		if ( ! $post || 'publish' !== $post->post_status || ! self::applies_to( $post->post_type ) ) {
			return null;
		}
		$record = self::get_record( $post->ID );
		if ( null === $record ) {
			$record = self::seed( $post );
		}
		$changed  = self::changed_at( $post );
		$modified = self::post_time( $post, 'post_modified_gmt' );
		if ( null === $changed || $modified <= 0 ) {
			return null;
		}

		$gap_days = (int) floor( max( 0, $modified - $changed ) / DAY_IN_SECONDS );
		$stale    = $gap_days >= self::GAP_DAYS;

		// Who publishes the date? When no SEO plugin owns the head and schema,
		// this plugin does, and it publishes the honest date. With Yoast, Rank
		// Math and the like, their schema and sitemap carry post_modified.
		$seo_plugin = class_exists( 'TWTAEO_AI_Description' ) && TWTAEO_AI_Description::seo_plugin_active();
		$corrected  = $stale && self::honest_dates_enabled() && ! $seo_plugin;
		$exposed    = $stale && ! $corrected;

		$result = array(
			'modified'   => $modified,
			'changed_at' => $changed,
			'gap_days'   => $gap_days,
			'stale'      => $stale,
			'exposed'    => $exposed,
			'corrected'  => $corrected,
			'source'     => $record['source'] ?? '',
			'flag'       => null,
		);

		if ( $exposed ) {
			$fmt            = get_option( 'date_format' );
			$result['flag'] = array(
				'type'     => 'fake_freshness',
				'label'    => 'Modified Date Ahead of Content',
				'detail'   => sprintf(
					'WordPress reports this page as modified %1$s, but its text last changed meaningfully %2$s (%3$d days earlier). Search engines and AI assistants read that date as "recently updated"; Google\'s December 2026 rater guidelines rate pages whose dates make old content look new as Low or Lowest. Either make a real update to the content, or let the published date reflect the last real change%4$s.',
					wp_date( $fmt, $modified ),
					wp_date( $fmt, $changed ),
					$gap_days,
					$seo_plugin ? ' (your SEO plugin publishes WordPress\'s date in schema and the sitemap)' : ''
				),
				'severity' => 'warning',
			);
		}

		return $result;
	}

	// ── Comparison ────────────────────────────────────────────────────────────

	/**
	 * Has the text moved far enough from the baseline to count as an update?
	 *
	 * @param array   $baseline {sketch, words}
	 * @param array   $current  {sketch, words}
	 * @param WP_Post $post
	 * @return bool
	 */
	public static function is_substantive( $baseline, $current, $post ) {
		$distance   = 1.0 - self::similarity( (array) ( $baseline['sketch'] ?? array() ), (array) $current['sketch'] );
		$delta      = abs( (int) $current['words'] - (int) ( $baseline['words'] ?? 0 ) );
		$word_floor = max( self::MIN_WORD_DELTA, (int) round( 0.05 * max( (int) $current['words'], (int) ( $baseline['words'] ?? 0 ) ) ) );
		$changed    = $distance >= self::MIN_DISTANCE || $delta >= $word_floor;

		/**
		 * Override whether a save counts as a meaningful content change.
		 *
		 * @param bool    $changed
		 * @param float   $distance Estimated share of 3-word shingles that differ (0-1).
		 * @param int     $delta    Words added or removed.
		 * @param WP_Post $post
		 */
		return (bool) apply_filters( 'twtaeo_is_substantive_change', $changed, $distance, $delta, $post );
	}

	/**
	 * Estimated Jaccard similarity of two bottom-k sketches.
	 *
	 * @param int[] $a
	 * @param int[] $b
	 * @return float 0-1
	 */
	public static function similarity( array $a, array $b ) {
		if ( ! $a && ! $b ) {
			return 1.0;
		}
		if ( ! $a || ! $b ) {
			return 0.0;
		}
		$union = array_unique( array_merge( $a, $b ) );
		sort( $union );
		$union = array_slice( $union, 0, self::SKETCH_K );
		$in_a  = array_flip( $a );
		$in_b  = array_flip( $b );
		$both  = 0;
		foreach ( $union as $h ) {
			if ( isset( $in_a[ $h ], $in_b[ $h ] ) ) {
				$both++;
			}
		}
		return $both / count( $union );
	}

	/**
	 * Normalized-text fingerprint: {sketch: int[], words: int}.
	 *
	 * @param string $content Raw post_content.
	 * @return array
	 */
	public static function signature( $content ) {
		$words = self::words( $content );
		$n     = count( $words );
		$set   = array();
		if ( $n > 0 && $n < self::SHINGLE ) {
			$set[ crc32( implode( ' ', $words ) ) ] = true;
		}
		for ( $i = 0; $i + self::SHINGLE <= $n; $i++ ) {
			$set[ crc32( implode( ' ', array_slice( $words, $i, self::SHINGLE ) ) ) ] = true;
		}
		$hashes = array_keys( $set );
		sort( $hashes );
		return array(
			'sketch' => array_slice( $hashes, 0, self::SKETCH_K ),
			'words'  => $n,
		);
	}

	/**
	 * Lowercased word tokens of the visible text: markup, block comments and
	 * shortcodes removed, punctuation dropped, digits kept (a changed figure
	 * is a changed fact).
	 *
	 * @param string $content
	 * @return string[]
	 */
	public static function words( $content ) {
		$text = wp_strip_all_tags( strip_shortcodes( (string) $content ) );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$text = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $text );
		return preg_split( '/\s+/u', (string) $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
	}

	// ── Storage ───────────────────────────────────────────────────────────────

	/**
	 * @param int $post_id
	 * @return array|null
	 */
	private static function get_record( $post_id ) {
		$r = get_post_meta( $post_id, self::META, true );
		if ( ! is_array( $r ) || (int) ( $r['v'] ?? 0 ) !== self::FP_VERSION || ! isset( $r['changed_at'], $r['sketch'] ) ) {
			return null;
		}
		return $r;
	}

	/**
	 * @param int    $post_id
	 * @param array  $sig
	 * @param int    $changed_at
	 * @param string $source revisions|save|baseline
	 * @return array
	 */
	private static function put_record( $post_id, $sig, $changed_at, $source ) {
		$record = array(
			'v'          => self::FP_VERSION,
			'sketch'     => array_map( 'intval', $sig['sketch'] ),
			'words'      => (int) $sig['words'],
			'changed_at' => (int) $changed_at,
			'source'     => $source,
		);
		update_post_meta( $post_id, self::META, $record );
		return $record;
	}

	/**
	 * A post's GMT date field as Unix time, 0 when unset.
	 *
	 * @param WP_Post $post
	 * @param string  $field post_date_gmt|post_modified_gmt
	 * @return int
	 */
	private static function post_time( $post, $field ) {
		$value = (string) ( $post->$field ?? '' );
		if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
			return 0;
		}
		$ts = strtotime( $value . ' UTC' );
		return false === $ts ? 0 : (int) $ts;
	}
}
