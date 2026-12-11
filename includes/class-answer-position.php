<?php
/**
 * Answer Position: how far down the page does the answer start?
 *
 * Google's December 2026 rater guidelines (5.2.2, "Filler as a Poor User
 * Experience") rate a page Low when a large amount of prominent, low-value
 * content sits ahead of the helpful content. Answer engines behave the same
 * way for a different reason: the passage they lift is the one that answers,
 * and a page that warms up for three paragraphs first hands them the warm-up.
 *
 * This measures the gap without any AI call. The content is split into its
 * blocks in reading order (paragraphs, headings, lists, tables), and the
 * first block that reads like an answer is found:
 *  - a list, table or definition list with three or more entries, or
 *  - a paragraph of 15+ words that is not a stock opener ("In today's
 *    fast-paced world…", "In this article we will…") and either uses two
 *    of the page title's key words (one, if the title has only one) or
 *    directly follows a question heading.
 * Everything before it counts as the distance, in words. The picked passage
 * is returned with the result so the author can see what was treated as the
 * answer and disagree.
 *
 * The editor's writing check (admin/assets/js/writing-check.js,
 * answerPosition()) runs the same rules live as the author types; keep the
 * two in step when changing the thresholds or the answer test.
 *
 * Applies to informational pages: posts, FAQ pages, general pages, and
 * service pages. Homepages, contact, about, location and product pages lead
 * with other things on purpose.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Answer_Position {

	/** Up to this many words before the answer is full marks (about a mobile screen). */
	const GOOD_WORDS = 100;

	/** Past this many words, or with no answer found, the page is flagged. */
	const FLAG_WORDS = 250;

	/** Stock openers before the answer that also trigger the flag. */
	const FLAG_FILLER = 2;

	/** Pages shorter than this are left to the thin-content check. */
	const MIN_TOTAL_WORDS = 150;

	/** Minimum words for a paragraph to count as an answer. */
	const ANSWER_MIN_WORDS = 15;

	/** Intents this check applies to. */
	const INTENTS = array( 'blog_post', 'faq', 'general', 'service', 'product_service' );

	/** Block-level elements read as one unit each. */
	const BLOCKS = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'table', 'dl', 'blockquote', 'pre' );

	private function __construct() {}

	/**
	 * Stock opening lines that delay an answer without adding to it. English;
	 * extend for other languages with the filter.
	 *
	 * @return string[] Regex fragments, matched case-insensitively.
	 */
	public static function filler_patterns() {
		$patterns = array(
			"in today'?s (fast[- ]paced|digital|modern|ever[- ]changing|competitive)",
			'have you ever (wondered|asked yourself|thought about)',
			'welcome to (our|my|the|this)',
			'in this (article|post|blog|guide|piece)',
			"(we'?ll|we will|let'?s|i'?ll|i will) (explore|discuss|cover|dive|take a (closer )?look|walk you through|break down)",
			"let'?s (dive|get started|jump) (in|right in)",
			'before we (begin|dive|get started|start)',
			"whether you'?re a",
			'look no further',
			"you'?ve come to the right place",
			"it'?s no secret",
			'when it comes to',
			'without further ado',
			'(read|keep reading) on to',
			'buckle up',
			'are you looking for',
			"if you'?re (like most|wondering|looking)",
		);

		/**
		 * Stock openers that count as filler ahead of the answer.
		 *
		 * @param string[] $patterns Regex fragments, no delimiters.
		 */
		return (array) apply_filters( 'twtaeo_answer_filler_patterns', $patterns );
	}

	/**
	 * Measure a post. Null when the check does not apply.
	 *
	 * @param WP_Post|int $post
	 * @param array|null  $intent Stored intent classification, if the caller has it.
	 * @return array|null {found, words_before, total_words, filler_before, position_pct, answer_excerpt, answer_kind, flag}
	 */
	public static function analyze( $post, $intent = null ) {
		$post = get_post( $post );
		if ( ! self::applies( $post, $intent ) ) {
			return null;
		}

		$blocks = self::blocks( $post->post_content );
		$total  = 0;
		foreach ( $blocks as $b ) {
			$total += $b['words'];
		}
		if ( $total < self::MIN_TOTAL_WORDS ) {
			return null;
		}

		$terms         = self::title_terms( get_the_title( $post ) );
		$filler_re     = '/\b(?:' . implode( '|', self::filler_patterns() ) . ')/iu';
		$before        = 0;
		$filler_before = 0;
		$after_q       = false;
		$answer        = null;

		foreach ( $blocks as $b ) {
			if ( 'heading' === $b['kind'] ) {
				$after_q = self::is_question( $b['text'] );
				$before += $b['words'];
				continue;
			}

			if ( 'list' === $b['kind'] && $b['items'] >= 3 ) {
				$answer = $b;
				break;
			}

			if ( 'text' === $b['kind'] ) {
				$is_filler = (bool) preg_match( $filler_re, $b['text'] );
				if ( $is_filler ) {
					$filler_before++;
				} elseif ( $b['words'] >= self::ANSWER_MIN_WORDS
					&& ( $after_q || ! $terms || self::mentions( $b['text'], $terms ) ) ) {
					$answer = $b;
					break;
				}
			}

			$after_q = false;
			$before += $b['words'];
		}

		$found = null !== $answer;
		$res   = array(
			'found'          => $found,
			'words_before'   => $found ? $before : $total,
			'total_words'    => $total,
			'filler_before'  => $filler_before,
			'position_pct'   => $found ? (int) round( 100 * $before / max( 1, $total ) ) : 100,
			'answer_excerpt' => $found ? wp_trim_words( $answer['text'], 20 ) : '',
			'answer_kind'    => $found ? $answer['kind'] : '',
			'flag'           => null,
		);

		if ( ! $found ) {
			$res['flag'] = array(
				'type'     => 'buried_answer',
				'label'    => 'No Clear Answer Found',
				'detail'   => 'No paragraph, list or table on this page reads as a direct answer to its title. Answer engines quote the passage that answers; open with one or two sentences that state the answer plainly, using the words of the title.',
				'severity' => 'warning',
			);
		} elseif ( $before > self::FLAG_WORDS || $filler_before >= self::FLAG_FILLER ) {
			$res['flag'] = array(
				'type'     => 'buried_answer',
				'label'    => 'Answer Buried Below Filler',
				'detail'   => sprintf(
					'The first passage that answers the page ("%1$s") starts after %2$d words (%3$d%% of the page)%4$s. Google\'s December 2026 rater guidelines rate pages Low when prominent filler pushes the helpful content down. Move the answer to the top and put background after it.',
					$res['answer_excerpt'],
					$before,
					$res['position_pct'],
					$filler_before ? sprintf( ', behind %d stock opening paragraph(s)', $filler_before ) : ''
				),
				'severity' => 'warning',
			);
		}

		return $res;
	}

	/**
	 * Whether the check applies: posts always, other types by intent.
	 * Products never.
	 *
	 * @param WP_Post|null $post
	 * @param array|null   $intent Stored classification, if the caller has it.
	 * @return bool
	 */
	public static function applies( $post, $intent = null ) {
		if ( ! $post instanceof WP_Post || 'product' === $post->post_type ) {
			return false;
		}
		if ( 'post' === $post->post_type ) {
			return true;
		}
		if ( null === $intent ) {
			$stored = get_post_meta( $post->ID, '_twtaeo_intent', true );
			$intent = is_array( $stored ) && $stored ? $stored : ( class_exists( 'TWTAEO_Page_Intent' ) ? TWTAEO_Page_Intent::classify( $post ) : null );
		}
		$slug = is_array( $intent ) ? (string) ( $intent['intent'] ?? '' ) : '';
		return in_array( $slug, self::INTENTS, true );
	}

	/**
	 * Points out of $max for the score: full up to GOOD_WORDS, half up to
	 * FLAG_WORDS, none past it or when flagged.
	 *
	 * @param array $res
	 * @param float $max
	 * @return float
	 */
	public static function points( $res, $max ) {
		if ( ! empty( $res['flag'] ) ) {
			return 0.0;
		}
		return $res['words_before'] <= self::GOOD_WORDS ? (float) $max : round( $max / 2, 1 );
	}

	// ── Parsing ───────────────────────────────────────────────────────────────

	/**
	 * The content's blocks in reading order.
	 *
	 * @param string $content Raw post_content.
	 * @return array[] {kind: heading|text|list, text, words, items}
	 */
	public static function blocks( $content ) {
		$html = strip_shortcodes( (string) $content );
		if ( ! has_blocks( $html ) ) {
			$html = wpautop( $html );
		}
		if ( '' === trim( wp_strip_all_tags( $html ) ) || ! class_exists( 'DOMDocument' ) ) {
			return array();
		}

		$dom  = new DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="UTF-8"?><div id="twtaeo-root">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$root = $dom->getElementById( 'twtaeo-root' );
		$out  = array();
		if ( $root ) {
			self::walk( $root, $out );
		}
		return $out;
	}

	/**
	 * Depth-first walk that records block elements and does not descend into
	 * them, so a list inside a column inside a group is still one block.
	 *
	 * @param DOMNode $node
	 * @param array   $out
	 */
	private static function walk( $node, array &$out ) {
		foreach ( $node->childNodes as $child ) {
			if ( XML_ELEMENT_NODE !== $child->nodeType ) {
				continue;
			}
			$tag = strtolower( $child->nodeName );
			if ( in_array( $tag, array( 'script', 'style', 'noscript', 'nav', 'aside', 'form' ), true ) ) {
				continue;
			}
			if ( ! in_array( $tag, self::BLOCKS, true ) ) {
				self::walk( $child, $out );
				continue;
			}

			$text = self::text_of( $child );
			if ( '' === $text ) {
				continue;
			}
			$words = count( preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) );

			if ( preg_match( '/^h[1-6]$/', $tag ) ) {
				$kind  = 'heading';
				$items = 0;
			} elseif ( in_array( $tag, array( 'ul', 'ol', 'table', 'dl' ), true ) ) {
				$kind  = 'list';
				$items = self::count_items( $child, $tag );
			} else {
				$kind  = 'text';
				$items = 0;
			}

			$out[] = array(
				'kind'  => $kind,
				'text'  => $text,
				'words' => $words,
				'items' => $items,
			);
		}
	}

	/**
	 * Visible text of an element, with a space between text nodes so list
	 * items and table cells do not run together.
	 *
	 * @param DOMNode $el
	 * @return string
	 */
	private static function text_of( $el ) {
		$parts = array();
		$xpath = new DOMXPath( $el->ownerDocument );
		foreach ( $xpath->query( './/text()', $el ) as $t ) {
			$parts[] = $t->nodeValue;
		}
		return trim( preg_replace( '/\s+/u', ' ', implode( ' ', $parts ) ) );
	}

	/**
	 * Entries in a list (li), table (tr) or definition list (dt).
	 *
	 * @param DOMElement $el
	 * @param string     $tag
	 * @return int
	 */
	private static function count_items( $el, $tag ) {
		$child = 'table' === $tag ? 'tr' : ( 'dl' === $tag ? 'dt' : 'li' );
		return $el->getElementsByTagName( $child )->length;
	}

	/**
	 * Significant words of the title, cut to a 5-letter stem so "spindles",
	 * "spindle" and "spindle's" match.
	 *
	 * @param string $title
	 * @return string[]
	 */
	public static function title_terms( $title ) {
		static $stop = array(
			'the', 'and', 'for', 'with', 'from', 'about', 'into', 'your', 'you', 'our', 'are', 'was', 'were',
			'what', 'which', 'who', 'when', 'where', 'why', 'how', 'does', 'did', 'can', 'should', 'will',
			'this', 'that', 'these', 'those', 'its', 'their', 'best', 'guide', 'complete', 'ultimate', 'top',
			'tips', 'need', 'know', 'everything', 'things', 'ways', 'than', 'vs', 'versus', 'is', 'do',
		);
		$words = TWTAEO_Freshness_Check::words( html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES, 'UTF-8' ) );
		$terms = array();
		foreach ( $words as $w ) {
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $w ) : strlen( $w ) ) < 3 || in_array( $w, $stop, true ) || ctype_digit( $w ) ) {
				continue;
			}
			$terms[] = function_exists( 'mb_substr' ) ? mb_substr( $w, 0, 5 ) : substr( $w, 0, 5 );
		}
		return array_values( array_unique( $terms ) );
	}

	/**
	 * Does the text use enough of the title's stems (two, or one for a one-word title)?
	 *
	 * @param string   $text
	 * @param string[] $terms
	 * @return bool
	 */
	private static function mentions( $text, $terms ) {
		$need = min( 2, count( $terms ) );
		$hit  = array();
		foreach ( TWTAEO_Freshness_Check::words( $text ) as $w ) {
			$stem = function_exists( 'mb_substr' ) ? mb_substr( $w, 0, 5 ) : substr( $w, 0, 5 );
			if ( in_array( $stem, $terms, true ) ) {
				$hit[ $stem ] = true;
				if ( count( $hit ) >= $need ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * A heading phrased as a question.
	 *
	 * @param string $text
	 * @return bool
	 */
	private static function is_question( $text ) {
		return (bool) preg_match( '/\?\s*$|^(what|why|how|when|where|which|who|is|are|can|does|do|should)\b/iu', trim( $text ) );
	}
}
