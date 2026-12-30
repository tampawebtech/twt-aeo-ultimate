<?php
/**
 * Last Updated Badge
 *
 * Prepends a visible "Last Updated: [date]" line to single posts so AI models
 * and readers have an explicit freshness signal at the top of the content.
 *
 * Only shown when the post's CONTENT changed meaningfully after it was
 * published (TWTAEO_Freshness_Check), and dated to that change. A typo fix or
 * a re-save does not move it: a visible "Last Updated" over unchanged text is
 * the fake-freshness signal Google's rater guidelines rate Low or Lowest.
 *
 * @package TWTAEO_Connector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TWTAEO_Last_Updated_Badge {

	public static function register_hooks() {
		add_filter( 'the_content', array( __CLASS__, 'prepend_badge' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_style' ) );
	}

	/**
	 * Enqueue the badge stylesheet on single posts, where the badge appears.
	 */
	public static function enqueue_style() {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		wp_enqueue_style(
			'twt-aeo-last-updated-badge',
			plugin_dir_url( dirname( __FILE__ ) ) . 'public/css/last-updated-badge.css',
			array(),
			TWTAEO_VERSION
		);
	}

	/**
	 * Prepend "Last Updated" badge to single post content.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function prepend_badge( $content ) {
		if ( ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$post = get_post();

		// With an update note, the badge is that note's date and leads to it, so
		// the page never shows two different update dates.
		$note = class_exists( 'TWTAEO_Update_Notes' ) ? TWTAEO_Update_Notes::badge( $post ) : null;
		if ( $note ) {
			$text = '<time datetime="' . esc_attr( $note['datetime'] ) . '">Last Updated: ' . esc_html( $note['label'] ) . '</time>';
			if ( '' !== $note['link'] ) {
				$text = '<a href="' . esc_attr( $note['link'] ) . '">' . $text . '</a>';
			}
			return '<p class="twt-aeo-last-updated">' . $text . '</p>' . $content;
		}

		$published = (int) get_post_time( 'U', true, $post );
		$modified  = (int) TWTAEO_Freshness_Check::modified_time( 'U', true, $post );

		// Same-day edits are part of publishing, not an update.
		if ( ! $modified || $modified - $published < DAY_IN_SECONDS ) {
			return $content;
		}

		$date_label = TWTAEO_Freshness_Check::modified_time( get_option( 'date_format' ), false, $post );
		$datetime   = TWTAEO_Freshness_Check::modified_time( 'c', true, $post );

		$badge = sprintf(
			'<p class="twt-aeo-last-updated"><time datetime="%s">Last Updated: %s</time></p>',
			esc_attr( $datetime ),
			esc_html( $date_label )
		);

		return $badge . $content;
	}

}
