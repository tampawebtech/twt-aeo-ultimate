<?php
/**
 * Company OG Writer
 *
 * Outputs the three OG/meta tags that other SEO plugins routinely miss:
 *
 *   fb:app_id          — sitewide, unlocks Meta Domain Insights & AI Ad Attribution
 *   article:publisher  — links the post to the company's Facebook Page
 *   article:author     — links the post to the individual author's Facebook profile
 *
 * Runs at priority 1 so it fires before Yoast / Rank Math (priority 10).
 * fb:app_id is output regardless of which SEO plugin is active. Yoast writes
 * article:publisher and article:author itself, so with Yoast active ours are
 * handed to it through its filters instead (what is set in Yoast wins, ours
 * fills an empty one); writing both gave pages two of each.
 *
 * Rank Math writes them too, but only on some page types (article:author only
 * where its og:type is article and not on the front page, article:publisher
 * only when its own Facebook page setting is filled). So with Rank Math active
 * we keep printing exactly one of each, with Rank Math's own setting winning
 * over ours, and blank Rank Math's copy through its tag filters.
 *
 * @package TWTAEO_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TWTAEO_Company_OG_Writer {

	public static function register_hooks() {
		add_action( 'wp_head', array( __CLASS__, 'output_meta' ), 1 );
		add_filter( 'wpseo_og_article_publisher', array( __CLASS__, 'fill_yoast_publisher' ) );
		add_filter( 'wpseo_opengraph_author_facebook', array( __CLASS__, 'fill_yoast_author' ) );
		add_filter( 'rank_math/opengraph/facebook/article_author', array( __CLASS__, 'blank_rank_math_duplicate' ) );
		add_filter( 'rank_math/opengraph/facebook/article_publisher', array( __CLASS__, 'blank_rank_math_duplicate' ) );
	}

	/** Whether Rank Math is writing the head on this request. */
	private static function rank_math_writes() {
		return class_exists( 'TWTAEO_SEO_Compatibility' ) && TWTAEO_SEO_Compatibility::rank_math_writes_head();
	}

	/**
	 * Rank Math's article:author / article:publisher: we print the one copy
	 * (with Rank Math's own value preferred), so its duplicate is blanked. Its
	 * tag() skips an empty value. Untouched when we printed nothing.
	 *
	 * @param string $value Rank Math's value.
	 * @return string
	 */
	public static function blank_rank_math_duplicate( $value ) {
		$which = 'rank_math/opengraph/facebook/article_author' === current_filter() ? 'author' : 'publisher';
		return isset( self::$printed[ $which ] ) ? '' : $value;
	}

	/** What output_meta printed on this request. @var array<string,string> */
	private static $printed = array();

	/** Rank Math's own author Facebook URL for this post (its user field, then its default), or ''. */
	private static function rank_math_author( $post_id ) {
		$author_id = (int) get_post_field( 'post_author', $post_id );
		$own       = $author_id ? (string) get_user_meta( $author_id, 'rank_math_facebook_author', true ) : '';
		if ( '' !== trim( $own ) ) {
			return esc_url_raw( $own );
		}
		$titles = (array) get_option( 'rank_math_titles', array() );
		return ! empty( $titles['facebook_author_urls'] ) ? esc_url_raw( $titles['facebook_author_urls'] ) : '';
	}

	/** Rank Math's own Facebook page setting, or ''. */
	private static function rank_math_publisher() {
		$titles = (array) get_option( 'rank_math_titles', array() );
		return ! empty( $titles['social_url_facebook'] ) ? esc_url_raw( $titles['social_url_facebook'] ) : '';
	}

	public static function output_meta() {
		$company = TWTAEO_Company_Profile::get();

		// ── fb:app_id — sitewide ─────────────────────────────────────────────
		if ( ! empty( $company['output_fb_app_id'] ) && ! empty( $company['fb_app_id'] ) ) {
			echo '<meta property="fb:app_id" content="' . esc_attr( $company['fb_app_id'] ) . '">' . "\n";
		}

		// article:publisher and article:author are only meaningful on singular
		// posts, and Yoast writes them itself (ours reach it through the filters).
		if ( ! is_singular() || defined( 'WPSEO_VERSION' ) ) {
			return;
		}

		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return;
		}

		echo "\n<!-- TWT AEO Publisher / Author OG -->\n";

		// ── article:publisher ─────────────────────────────────────────────────
		// Points to the company's Facebook Page — establishes the publisher entity
		// that Meta / Facebook uses for Domain Insights and structured attribution.
		$publisher = self::company_facebook( $company );
		if ( self::rank_math_writes() && '' !== self::rank_math_publisher() ) {
			$publisher = self::rank_math_publisher(); // Rank Math's setting wins.
		}
		if ( '' !== $publisher ) {
			echo '<meta property="article:publisher" content="' . esc_url( $publisher ) . '">' . "\n";
			self::$printed['publisher'] = $publisher;
		}

		// ── article:author ────────────────────────────────────────────────────
		// Points to the individual author's Facebook profile URL (not their name),
		// creating the Person ↔ Article relationship that powers E-E-A-T attribution
		// in Meta's AI Ad systems and structured search surfaces.
		$author = self::author_facebook( $post_id );
		if ( self::rank_math_writes() && '' !== self::rank_math_author( $post_id ) ) {
			$author = self::rank_math_author( $post_id ); // Rank Math's setting wins.
		}
		if ( '' !== $author ) {
			echo '<meta property="article:author" content="' . esc_url( $author ) . '">' . "\n";
			self::$printed['author'] = $author;
		}
	}

	/** @param string $publisher Yoast's article:publisher. */
	public static function fill_yoast_publisher( $publisher ) {
		if ( '' !== trim( (string) $publisher ) ) {
			return $publisher;
		}
		$ours = self::company_facebook( TWTAEO_Company_Profile::get() );
		return '' !== $ours ? $ours : $publisher;
	}

	/** @param string $author Yoast's article:author. */
	public static function fill_yoast_author( $author ) {
		if ( '' !== trim( (string) $author ) || ! is_singular() ) {
			return $author;
		}
		$ours = self::author_facebook( get_queried_object_id() );
		return '' !== $ours ? $ours : $author;
	}

	/** The company's Facebook Page when publisher output is on, or ''. */
	private static function company_facebook( $company ) {
		if ( ! empty( $company['output_article_publisher'] ) && ! empty( $company['social_facebook'] ) ) {
			return esc_url_raw( $company['social_facebook'] );
		}
		return '';
	}

	/** The post author's Facebook profile URL, or ''. */
	private static function author_facebook( $post_id ) {
		$author_id = (int) get_post_field( 'post_author', $post_id );
		if ( $author_id && class_exists( 'TWTAEO_Author_Meta' ) ) {
			$social = TWTAEO_Author_Meta::get_social( $author_id );
			if ( ! empty( $social['facebook'] ) ) {
				return esc_url_raw( $social['facebook'] );
			}
		}
		return '';
	}
}
