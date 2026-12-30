<?php
/**
 * Stale Matcher: finds a retired phrase in text.
 *
 * Pure text work with no WordPress state, shared by the on-save check, the
 * site scan and the tests. admin/assets/js/stale-matcher.js is the same logic
 * for the live warnings in the editor: change one, change the other
 * (tests/update-notes/matcher-cases.json runs against both).
 *
 * Rules, for a phrase as typed:
 *  - Case, whitespace, curly quotes, dash styles and HTML entities don't matter.
 *  - It matches as a whole: "Pro" does not match "Process".
 *  - Money: $49, $ 49 and $49.00 are the same; $149, $490 and $49.99 are not.
 *  - 1299 and 1,299 are the same number.
 *  - In double quotes ("Starter plan"), only that exact text matches, capital
 *    letters and number format included.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Stale_Matcher {

	const MIN_LENGTH   = 3;
	const MAX_LENGTH   = 200;
	const SHORT_LENGTH = 6;

	/** Characters shown around a match. */
	const SNIPPET = 120;

	/** Scripts written without spaces between words, where a word boundary means nothing. */
	const NO_BOUNDARY = '\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';

	/** Tags that sit inside a word or sentence, so removing them must not add a space. */
	const INLINE_TAGS = 'a|abbr|b|bdi|bdo|cite|code|data|del|dfn|em|font|i|ins|kbd|label|mark|q|rp|rt|ruby|s|samp|small|span|strike|strong|sub|sup|time|tt|u|var|wbr';

	/** @var array<string,array|null> Compiled phrases, per request. */
	private static $compiled = array();

	private function __construct() {}

	// ── Text ─────────────────────────────────────────────────────────────────

	/**
	 * HTML, shortcodes and entities down to the plain text a reader sees, on
	 * one line. Case is kept so snippets read naturally.
	 *
	 * @param string $html
	 * @return string
	 */
	public static function normalize( $html ) {
		$text = (string) $html;
		if ( '' === $text ) {
			return '';
		}
		if ( ! preg_match( '//u', $text ) ) {
			$text = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $text, 'UTF-8', 'UTF-8' ) : (string) wp_check_invalid_utf8( $text, true );
		}

		if ( false !== strpos( $text, '<' ) ) {
			$text = self::replace( '#<!--.*?-->#s', '', $text );
			$text = self::replace( '#<(script|style|template)\b[^>]*>.*?</\1\s*>#is', ' ', $text );
		}
		if ( false !== strpos( $text, '[' ) ) {
			// The tag goes; text in its attributes ([price amount="$49"]) stays,
			// because that is text the shortcode prints.
			$text = (string) preg_replace_callback(
				'#\[/?[a-zA-Z][\w-]*((?:\s+[^\[\]]*)?)/?\]#',
				static function ( $m ) {
					return preg_match_all( '/=\s*(?:"([^"]*)"|\'([^\']*)\')/', $m[1], $v ) ? ' ' . implode( ' | ', array_map( 'strval', array_filter( array_merge( $v[1], $v[2] ), 'strlen' ) ) ) . ' ' : ' ';
				},
				$text
			);
		}
		if ( false !== strpos( $text, '<' ) ) {
			$text = self::replace( '#</?(?:' . self::INLINE_TAGS . ')(?:\s[^>]*)?/?>#i', '', $text );
			$text = self::replace( '#<[a-zA-Z/!][^>]*>#', ' ', $text );
		}

		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return self::straighten( $text );
	}

	/** Quotes, dashes, odd spaces and invisible characters to their plain forms. */
	private static function straighten( $text ) {
		$text = self::replace( '/[\x{00AD}\x{200B}-\x{200F}\x{2060}\x{FEFF}]/u', '', $text );
		$text = self::replace( '/[\x{2018}\x{2019}\x{201A}\x{201B}\x{2032}\x{02BC}]/u', "'", $text );
		$text = self::replace( '/[\x{201C}-\x{201F}\x{2033}]/u', '"', $text );
		$text = self::replace( '/[\x{2010}-\x{2015}\x{2212}]/u', '-', $text );
		$text = str_replace( "\u{FF04}", '$', $text );
		return trim( self::replace( '/[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u', ' ', $text ) );
	}

	/** preg_replace that keeps the text when PCRE gives up on it. */
	private static function replace( $pattern, $with, $text ) {
		$out = preg_replace( $pattern, $with, $text );
		return null === $out ? $text : $out;
	}

	// ── Phrases ──────────────────────────────────────────────────────────────

	/**
	 * Why a phrase cannot be used, or '' when it can.
	 *
	 * @param string $phrase
	 * @return string '', 'short', 'long', 'number' or 'empty'
	 */
	public static function problem( $phrase ) {
		$parts = self::parts( $phrase );
		$text  = $parts['text'];
		$len   = mb_strlen( $text );
		if ( '' === $text ) {
			return 'empty';
		}
		if ( preg_match( '/^[\d\s.,]+$/', $text ) ) {
			return 'number';
		}
		if ( $len < self::MIN_LENGTH ) {
			return 'short';
		}
		if ( $len > self::MAX_LENGTH ) {
			return 'long';
		}
		return preg_match( '/[\p{L}\p{N}]/u', $text ) ? '' : 'empty';
	}

	/** Whether a phrase is short enough to match unrelated text. */
	public static function is_short( $phrase ) {
		$parts = self::parts( $phrase );
		return mb_strlen( $parts['text'] ) < self::SHORT_LENGTH;
	}

	/** Split a typed phrase into its text and whether it was quoted for an exact match. */
	private static function parts( $phrase ) {
		$text  = self::straighten( html_entity_decode( (string) $phrase, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$exact = false;
		if ( strlen( $text ) > 2 && '"' === $text[0] && '"' === substr( $text, -1 ) ) {
			$exact = true;
			$text  = trim( substr( $text, 1, -1 ) );
		} else {
			// A copied sentence keeps its full stop; the claim is the same without it.
			$text = rtrim( $text, " .,;:" );
		}
		return array(
			'text'  => $text,
			'exact' => $exact,
		);
	}

	/**
	 * Identity of a phrase: two spellings that match the same text share it.
	 *
	 * @param string $phrase
	 * @return string 32 characters, or '' for an unusable phrase.
	 */
	public static function hash( $phrase ) {
		$c = self::compile( $phrase );
		return $c ? md5( $c['regex'] ) : '';
	}

	/**
	 * Turn a phrase into its pattern and the tokens a page must contain for
	 * the pattern to have any chance.
	 *
	 * @param string $phrase
	 * @return array{regex:string,tokens:string[],raw:string}|null
	 */
	public static function compile( $phrase ) {
		$key = (string) $phrase;
		if ( array_key_exists( $key, self::$compiled ) ) {
			return self::$compiled[ $key ];
		}
		$out = null;
		if ( '' === self::problem( $phrase ) ) {
			$parts = self::parts( $phrase );
			$body  = $parts['exact'] ? self::exact_body( $parts['text'] ) : self::loose_body( function_exists( 'mb_strtolower' ) ? mb_strtolower( $parts['text'] ) : strtolower( $parts['text'] ) );
			$out   = array(
				'regex'  => '/' . $body . '/' . ( $parts['exact'] ? 'u' : 'iu' ),
				'tokens' => self::tokens( $parts['text'] ),
				'raw'    => $parts['text'],
			);
		}
		self::$compiled[ $key ] = $out;
		return $out;
	}

	/** Pattern for a quoted phrase: the text itself, as a whole. */
	private static function exact_body( $text ) {
		return self::edge_before( $text ) . preg_quote( $text, '/' ) . self::edge_after( $text );
	}

	/** Pattern for a normal phrase: money and numbers in any usual format. */
	private static function loose_body( $text ) {
		$num    = '\d[\d.,]*\d|\d';
		$sym    = '\p{Sc}';
		$body   = '';
		$offset = 0;
		// Symbol then number, number then symbol, or a number alone.
		preg_match_all( '/(' . $sym . ') ?(' . $num . ')|(' . $num . ') ?(' . $sym . ')|(' . $num . ')/u', $text, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		foreach ( $all as $m ) {
			$body  .= preg_quote( substr( $text, $offset, $m[0][1] - $offset ), '/' );
			$offset = $m[0][1] + strlen( $m[0][0] );
			if ( isset( $m[5] ) && '' !== $m[5][0] ) {
				$body .= self::number( $m[5][0], false );
				continue;
			}
			$prefix = '' !== $m[1][0];
			$symbol = preg_quote( $prefix ? $m[1][0] : $m[4][0], '/' );
			$amount = self::number( $prefix ? $m[2][0] : $m[3][0], true );
			// Dollars are written $49; most other currencies both ways.
			$body .= '\$' === $symbol && $prefix
				? '\$ ?' . $amount
				: '(?:' . $symbol . ' ?' . $amount . '|' . $amount . ' ?' . $symbol . ')';
		}
		$body .= preg_quote( substr( $text, $offset ), '/' );
		return self::edge_before( $text ) . $body . self::edge_after( $text );
	}

	/**
	 * Pattern for one number, with or without thousands separators, that never
	 * matches inside a longer one.
	 *
	 * @param string $raw   As typed: 49, 49.00, 1,299, 1.299,50.
	 * @param bool   $money Whether .00 may be added or dropped.
	 */
	private static function number( $raw, $money ) {
		$start = '(?<!\d)(?<!\d[.,])';
		$end   = '(?![.,]?\d)';
		if ( preg_match( '/^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?$/', $raw, $m ) || preg_match( '/^(\d{1,3}(?:\.\d{3})+|\d+)(?:,(\d{1,2}))?$/', $raw, $m ) ) {
			$int  = preg_replace( '/\D/', '', $m[1] );
			$frac = isset( $m[2] ) ? $m[2] : '';
			$int  = implode( '[., ]?', str_split( str_pad( $int, (int) ( ceil( strlen( $int ) / 3 ) * 3 ), '_', STR_PAD_LEFT ), 3 ) );
			$int  = str_replace( '_', '', $int );
			if ( $money ) {
				$frac = '' === trim( $frac, '0' ) ? '(?:[.,]0{1,2})?' : '[.,]' . rtrim( $frac, '0' ) . '0?';
			} else {
				$frac = '' === $frac ? '' : '[.,]' . $frac;
			}
			return $start . $int . $frac . $end;
		}
		return $start . preg_quote( $raw, '/' ) . $end; // 3.2.1, 555.123.4567: as typed.
	}

	private static function edge_before( $text ) {
		return preg_match( '/^(?![' . self::NO_BOUNDARY . '])[\p{L}\p{N}]/u', $text ) ? '(?<![\p{L}\p{N}])' : '';
	}

	private static function edge_after( $text ) {
		// A currency phrase can match with its symbol at the other end, so the
		// check covers what follows either way.
		return preg_match( '/(?![' . self::NO_BOUNDARY . '])[\p{L}\p{N}\p{Sc}]$/u', $text ) ? '(?![\p{L}\p{N}])' : '';
	}

	/**
	 * Up to three distinctive pieces of the phrase that survive in raw HTML,
	 * JSON or serialized data, for the SQL prefilter. Lower case.
	 *
	 * @param string $text
	 * @return string[] Empty when the phrase has none (non-Latin text): use 'raw'.
	 */
	private static function tokens( $text ) {
		$text = strtolower( $text );
		preg_match_all( '/(?<![\x80-\xff])[a-z]{3,}(?![\x80-\xff])/', $text, $words );
		$words = array_values( array_unique( $words[0] ) );
		usort(
			$words,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$tokens = array_slice( $words, 0, 2 );

		preg_match_all( '/\d[\d.,]*/', $text, $numbers );
		$best = '';
		foreach ( $numbers[0] as $n ) {
			// The last group before any decimals: 1,299.00 may be stored as 1299.
			$n     = preg_replace( '/[.,]\d{1,2}$|[.,]+$/', '', $n );
			$group = preg_split( '/[.,]/', $n );
			$n     = substr( (string) end( $group ), -3 );
			if ( strlen( $n ) > strlen( $best ) ) {
				$best = $n;
			}
		}
		if ( '' !== $best ) {
			$tokens[] = $best;
		}
		return $tokens;
	}

	// ── Matching ─────────────────────────────────────────────────────────────

	/**
	 * First place a phrase appears in normalized text.
	 *
	 * @param array  $compiled From compile().
	 * @param string $text     From normalize().
	 * @param string $lower    strtolower( $text ), when the caller checks many phrases.
	 * @return array{0:int,1:int}|null Byte offset and length.
	 */
	public static function find( $compiled, $text, $lower = null ) {
		if ( ! $compiled || '' === $text ) {
			return null;
		}
		if ( null === $lower ) {
			$lower = strtolower( $text );
		}
		foreach ( $compiled['tokens'] as $token ) {
			if ( false === strpos( $lower, $token ) ) {
				return null; // Most phrases stop here, without running a pattern.
			}
		}
		if ( ! preg_match( $compiled['regex'], $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		return array( (int) $m[0][1], strlen( $m[0][0] ) );
	}

	/** Whether a phrase appears in raw HTML or text. */
	public static function contains( $phrase, $html ) {
		return null !== self::find( self::compile( $phrase ), self::normalize( $html ) );
	}

	/**
	 * About 120 characters around a match, cut at spaces.
	 *
	 * @param string $text
	 * @param int[]  $hit From find().
	 * @return string
	 */
	public static function snippet( $text, $hit ) {
		$match  = substr( $text, $hit[0], $hit[1] );
		$before = substr( $text, 0, $hit[0] );
		$after  = substr( $text, $hit[0] + $hit[1] );
		$room   = max( 20, (int) ( ( self::SNIPPET - mb_strlen( $match ) ) / 2 ) );

		if ( mb_strlen( $before ) > $room ) {
			$before = mb_substr( $before, -$room );
			$cut    = strpos( $before, ' ' );
			$before = '…' . ( false !== $cut && $cut < strlen( $before ) - 1 ? substr( $before, $cut + 1 ) : $before );
		}
		if ( mb_strlen( $after ) > $room ) {
			$after = mb_substr( $after, 0, $room );
			$cut   = strrpos( $after, ' ' );
			$after = ( $cut ? substr( $after, 0, $cut ) : $after ) . '…';
		}
		return mb_substr( $before . $match . $after, 0, 300 );
	}

	/**
	 * A snippet as HTML with the phrase in <mark>.
	 *
	 * @param string $snippet Plain text.
	 * @param string $phrase
	 * @return string Escaped.
	 */
	public static function highlight( $snippet, $phrase ) {
		$hit = self::find( self::compile( $phrase ), $snippet );
		if ( ! $hit ) {
			return esc_html( $snippet );
		}
		return esc_html( substr( $snippet, 0, $hit[0] ) )
			. '<mark>' . esc_html( substr( $snippet, $hit[0], $hit[1] ) ) . '</mark>'
			. esc_html( substr( $snippet, $hit[0] + $hit[1] ) );
	}
}
