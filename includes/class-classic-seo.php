<?php
/**
 * Classic SEO basics, automatic.
 *
 * The head tags and housekeeping a dedicated SEO plugin does on install, done
 * here too so a site running only AEO Ultimate is not missing them:
 *
 *   - robots meta: index, follow, max-snippet:-1, max-video-preview:-1
 *     (core already adds max-image-preview:large and noindexes search results)
 *   - attachment pages 301 to the post they belong to, or the file itself
 *   - a meta description and og:description for every page, built from the
 *     excerpt or first paragraph when nothing was written (no AI key needed)
 *   - og:locale, og:image size and type, article published/modified time
 *   - Twitter "Written by" and "Est. reading time" labels on posts
 *   - lastmod in WordPress's own XML sitemap (core leaves it out)
 *
 * All of it steps aside whenever a general SEO plugin is active (Yoast, Rank
 * Math, AIOSEO, SEOPress, The SEO Framework): those do this themselves, and
 * two copies of a tag is worse than one. Turn it off with the
 * `twtaeo_classic_seo_enabled` filter.
 *
 * @package TWTAEO_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TWTAEO_Classic_SEO {

	/** Longest automatic description, in characters. */
	const DESC_MAX = 155;

	/** Words per minute for the reading-time label. */
	const WPM = 230;

	public static function register_hooks() {
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ), 20 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_attachment' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'output_extras' ), 3 );
		add_filter( 'wp_sitemaps_posts_entry', array( __CLASS__, 'sitemap_lastmod' ), 10, 2 );
	}

	/** Whether this plugin should write the classic tags on this request. */
	public static function active() {
		$no_seo_plugin = ! ( class_exists( 'TWTAEO_AI_Description' ) && TWTAEO_AI_Description::seo_plugin_active() );
		return (bool) apply_filters( 'twtaeo_classic_seo_enabled', $no_seo_plugin );
	}

	// ── robots meta ──────────────────────────────────────────────────────────

	/**
	 * @param array $robots Core's directives, keyed by name.
	 * @return array
	 */
	public static function robots( $robots ) {
		if ( ! self::active() || ! is_array( $robots ) ) {
			return $robots;
		}
		// Leave a noindex (search results, a private site, another plugin) alone.
		if ( ! empty( $robots['noindex'] ) || ! empty( $robots['none'] ) || '0' === (string) get_option( 'blog_public' ) ) {
			return $robots;
		}
		$robots['index']             = true;
		$robots['follow']            = true;
		$robots['max-snippet']       = '-1';
		$robots['max-image-preview'] = 'large';
		$robots['max-video-preview'] = '-1';
		return $robots;
	}

	// ── attachment pages ─────────────────────────────────────────────────────

	/**
	 * An attachment page is a thin page with one image on it. Send visitors and
	 * search engines to the post the file belongs to, or to the file itself.
	 */
	public static function redirect_attachment() {
		if ( ! self::active() || ! is_attachment() ) {
			return;
		}
		$attachment = get_queried_object();
		if ( ! $attachment || empty( $attachment->ID ) ) {
			return;
		}
		$target = '';
		if ( ! empty( $attachment->post_parent ) && 'publish' === get_post_status( $attachment->post_parent ) ) {
			$target = get_permalink( $attachment->post_parent );
		}
		if ( ! $target ) {
			$target = wp_get_attachment_url( $attachment->ID );
		}
		if ( $target ) {
			wp_safe_redirect( $target, 301 );
			exit;
		}
	}

	// ── automatic description ────────────────────────────────────────────────

	/**
	 * A plain description built from the page itself: the excerpt when there
	 * is one, else the opening text, cut at a sentence or word near 155 chars.
	 *
	 * @param int $post_id
	 * @return string '' when the page has no text to use.
	 */
	public static function auto_description( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || post_password_required( $post ) ) {
			return '';
		}
		$text = has_excerpt( $post ) ? $post->post_excerpt : $post->post_content;
		$text = self::plain_text( $text );
		if ( '' === $text ) {
			return '';
		}
		return self::trim_to( $text, self::DESC_MAX );
	}

	/** Content to one line of plain text: no blocks, shortcodes, tags or scripts. */
	public static function plain_text( $html ) {
		$html = (string) $html;
		$html = preg_replace( '#<(script|style|figure|figcaption|pre|code|noscript)\b[^>]*>.*?</\1>#is', ' ', $html );
		$html = preg_replace( '#<h[1-6]\b[^>]*>.*?</h[1-6]>#is', ' ', $html ); // a heading is not a description
		$html = strip_shortcodes( $html );
		$html = preg_replace( '/<!--.*?-->/s', ' ', $html );
		$text = wp_strip_all_tags( $html );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $text ) );
	}

	/** Cut at the last sentence end inside the limit, else the last word. */
	public static function trim_to( $text, $max ) {
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max );
		if ( preg_match( '/^(.{110,}[.!?])\s/u', $cut . ' ', $m ) ) {
			return $m[1];
		}
		// Back to the last whole word (mb_strrpos has no WordPress fallback).
		if ( preg_match( '/^(.{60,})\s/u', $cut, $m ) ) {
			$cut = $m[1];
		}
		return preg_replace( '/[\s,;:\-–—]+$/u', '', $cut ) . '…';
	}

	// ── extra head tags ──────────────────────────────────────────────────────

	/** og:locale, image size/type, article times and Twitter labels. */
	public static function output_extras() {
		if ( ! self::active() ) {
			return;
		}
		echo "\n<!-- TWT AEO classic SEO -->\n";
		echo '<meta property="og:locale" content="' . esc_attr( str_replace( '-', '_', get_locale() ) ) . '">' . "\n";

		if ( ! is_singular() ) {
			self::output_home();
			return;
		}
		$post_id = get_queried_object_id();
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		// Size and type of the image the page shares, when it is in the Media Library.
		if ( class_exists( 'TWTAEO_OG_Writer' ) ) {
			$image = TWTAEO_OG_Writer::effective_image( $post_id );
			$att   = $image ? (int) $image['id'] : 0;
			if ( ! $att && $image ) {
				$att = (int) attachment_url_to_postid( $image['url'] );
			}
			if ( $att ) {
				$meta = wp_get_attachment_metadata( $att );
				$mime = get_post_mime_type( $att );
				$size = self::shared_size( $meta, $image['url'] );
				if ( $size ) {
					echo '<meta property="og:image:width" content="' . (int) $size[0] . '">' . "\n";
					echo '<meta property="og:image:height" content="' . (int) $size[1] . '">' . "\n";
				}
				if ( $mime ) {
					echo '<meta property="og:image:type" content="' . esc_attr( $mime ) . '">' . "\n";
				}
			}
		}

		// When the page last changed: a freshness signal for posts and pages alike.
		echo '<meta property="article:modified_time" content="' . esc_attr( TWTAEO_Freshness_Check::modified_time( 'c', true, $post ) ) . '">' . "\n";
		if ( 'post' === $post->post_type ) {
			echo '<meta property="article:published_time" content="' . esc_attr( get_post_time( 'c', true, $post ) ) . '">' . "\n";
			$author = get_the_author_meta( 'display_name', $post->post_author );
			if ( $author ) {
				echo '<meta name="author" content="' . esc_attr( $author ) . '">' . "\n";
			}
		}

		// Twitter labels: who wrote it (posts) and how long it takes to read.
		$labels = array();
		if ( 'post' === $post->post_type && ! empty( $author ) ) {
			$labels[] = array( __( 'Written by', 'twt-aeo-ultimate' ), $author );
		}
		$minutes = self::reading_minutes( $post->post_content );
		if ( $minutes > 0 ) {
			/* translators: %d: minutes */
			$labels[] = array( __( 'Est. reading time', 'twt-aeo-ultimate' ), sprintf( _n( '%d minute', '%d minutes', $minutes, 'twt-aeo-ultimate' ), $minutes ) );
		}
		foreach ( $labels as $i => $label ) {
			$n = $i + 1;
			echo '<meta name="twitter:label' . (int) $n . '" content="' . esc_attr( $label[0] ) . '">' . "\n";
			echo '<meta name="twitter:data' . (int) $n . '" content="' . esc_attr( $label[1] ) . '">' . "\n";
		}
	}

	/**
	 * A home page that lists the latest posts is not singular, so nothing else
	 * describes it: give it a description and share tags from the site's name
	 * and tagline.
	 */
	private static function output_home() {
		if ( ! is_front_page() || is_paged() ) {
			return;
		}
		$name    = get_bloginfo( 'name' );
		$tagline = trim( (string) get_bloginfo( 'description' ) );
		$desc    = '' !== $tagline ? $tagline : $name;
		echo '<meta name="description" content="' . esc_attr( $desc ) . '">' . "\n";
		echo '<meta property="og:type" content="website">' . "\n";
		echo '<meta property="og:site_name" content="' . esc_attr( $name ) . '">' . "\n";
		echo '<meta property="og:title" content="' . esc_attr( '' !== $tagline ? $name . ' – ' . $tagline : $name ) . '">' . "\n";
		echo '<meta property="og:description" content="' . esc_attr( $desc ) . '">' . "\n";
		echo '<meta property="og:url" content="' . esc_url( home_url( '/' ) ) . '">' . "\n";
		$logo = (int) get_theme_mod( 'custom_logo' );
		$img  = $logo ? wp_get_attachment_image_url( $logo, 'full' ) : get_site_icon_url( 512 );
		if ( $img ) {
			echo '<meta property="og:image" content="' . esc_url( $img ) . '">' . "\n";
		}
		echo '<meta name="twitter:card" content="' . ( $img ? 'summary_large_image' : 'summary' ) . '">' . "\n";
	}

	/** Width and height of the file at $url: the original or one of its sizes. */
	private static function shared_size( $meta, $url ) {
		if ( ! is_array( $meta ) || empty( $meta['width'] ) ) {
			return null;
		}
		$file = wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( ! empty( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) && $size['file'] === $file ) {
					return array( $size['width'], $size['height'] );
				}
			}
		}
		return array( $meta['width'], $meta['height'] );
	}

	/** Whole minutes to read, at least 1 for any text at all. */
	public static function reading_minutes( $content ) {
		$words = str_word_count( self::plain_text( $content ) );
		return $words > 0 ? max( 1, (int) round( $words / self::WPM ) ) : 0;
	}

	// ── sitemap ──────────────────────────────────────────────────────────────

	/**
	 * Core's sitemap has no lastmod, so search engines can't tell which pages
	 * changed. Add it.
	 *
	 * @param array   $entry
	 * @param WP_Post $post
	 * @return array
	 */
	public static function sitemap_lastmod( $entry, $post ) {
		if ( self::active() && $post instanceof WP_Post ) {
			$entry['lastmod'] = TWTAEO_Freshness_Check::modified_time( 'c', true, $post );
		}
		return $entry;
	}
}
