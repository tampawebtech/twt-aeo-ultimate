<?php
/**
 * Price Reader: finds "this name costs this much" in a page's HTML.
 *
 * Pure text work with no WordPress state beyond the stale matcher's
 * normalize(), and no AI. It would rather miss a price than report one that
 * belongs to something else, so an amount counts only when a name is attached
 * to it: in the same sentence, in the heading above, or in the same table row
 * or column. Savings, old prices, fees, ranges and "worth $500" are skipped.
 *
 * @package TWT_AEO_Ultimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TWTAEO_Price_Reader {

	const NAME_WORDS = 7;

	const CODES = 'USD|EUR|GBP|CAD|AUD|NZD|CHF|SEK|NOK|DKK|PLN|CZK|HUF|RON|JPY|INR|SGD|HKD|ZAR|MXN|BRL|ILS|TRY|AED|SAR|KRW|THB|PHP|MYR|IDR';

	/** Codes with a sign of their own; a dollar that isn't American keeps its letter. */
	const SIGNS = array(
		'USD' => '$',
		'US$' => '$',
		'EUR' => '€',
		'GBP' => '£',
		'JPY' => '¥',
		'INR' => '₹',
		'KRW' => '₩',
		'ILS' => '₪',
		'TRY' => '₺',
		'THB' => '฿',
		'CAD' => 'C$',
		'CA$' => 'C$',
		'AUD' => 'A$',
		'AU$' => 'A$',
		'NZD' => 'NZ$',
		'SGD' => 'S$',
		'HKD' => 'HK$',
		'BRL' => 'R$',
	);

	/** Words a plan's name can end in, or not: "Pro" and "Pro Plan" are one name. */
	const SUFFIX = 'plan|plans|package|packages|tier|membership|subscription|level|option|license|licence|edition';

	/** Labels that are not the name of anything sold. */
	const GENERIC = 'price|prices|pricing|cost|costs|total|subtotal|amount|rate|rates|fee|fees|plan|plans|package|packages|option|options|monthly|yearly|annual|annually|weekly|daily|hourly|per month|per year|one time|regular price|sale price|starting price|starting at|price range|features|feature|benefits|home|homepage|contact|contact us|about|about us|faq|faqs|blog|news|shop|store|cart|checkout|my account|account|services|our services|service|products|product|sample page|privacy policy|terms|terms of service|refund policy|shipping|delivery|tax|deposit|setup|set up|setup fee|from|only|just|now|today|save|sale|free|new|popular|most popular|best value|buy now|order now|get started|sign up|learn more|read more|summary|overview|what you get|what s included|included|details|description|reviews|quantity|size|color|colour|billing|payment|budget|example|examples|note|step|day|week|month|year|hour';

	/** Before an amount: it is not what the thing costs today. */
	const NOT_A_PRICE_BEFORE = '/\b(?:sav(?:e|es|ed|ing|ings)|discount(?:ed)?(?: of| by)?|was|were|used to (?:be|cost)|formerly|originally|previously|normally|usually|regular(?:ly)?|reg\.|instead of|worth|valued? (?:at|of)|value|over|under|above|below|than|up to|at least|minimum|maximum|max|deposit|down payment|shipping|delivery|set-?up|fees?|additional|extra|plus|bonus|coupon|credit|refund|budgets?|spend(?:ing)?|spent|earn(?:ed|ing)?|rais(?:ed|ing)|fine[sd]?|penalty|average|typical(?:ly)?|competitors?|others?|upsell|add-?ons?|between|around|about|approximately|roughly|revenue|sales of|paid|lost|losing|cap(?:ped)?(?: at)?|limit(?: of)?|every)\b(?:\s*:|\s+(?:a|an|the|of|at|by|for|to|only|just|is|was|you|your|price|priced|cost|costs)\b){0,3}[\s:(~]*$/iu';

	/** After an amount: the same. */
	const NOT_A_PRICE_AFTER = '/^\s*(?:off\b|discount|sav(?:e|ings?)\b|credits?\b|deposit|value\b|worth\b|shipping|delivery|set-?up|fees?\b|gift|coupon|bonus|million|billion|thousand|[kmb]\b|less\b|more\b|cheaper|refund|budget|in (?:savings|revenue|sales|value)|(?:for )?(?:each|every) (?:additional|extra)|orders?\b|minimum|or (?:more|less)\b|-\s?(?:\p{Sc}|\d)|(?:to|and)\s*(?:\p{Sc}|\d))/iu';

	/** Between a name and an amount: the amount is for something else. */
	const NOT_ATTACHED = '/\b(?:includ(?:e|es|ed|ing)|with|saves?|gives?|gets? you|worth|bonus|vs|versus|than|upgrade|compared|without|free|if|when|after|before|unlike|except|not|no longer|add(?:s|ed|ing)?|add-?ons?)\b/iu';

	const FROM = '/(?:\bfrom|\bstart(?:s|ing)?(?: at| from)?|\bas low as|\bbegin(?:s|ning)? at|\bpric(?:es|ing) from)\s*(?:only|just)?[\s:]*$/iu';

	private function __construct() {}

	// ── Reading ──────────────────────────────────────────────────────────────

	/** Cheap test: whether raw HTML or stored data can hold a price at all. */
	public static function may_have_price( $raw ) {
		return (bool) preg_match( '/\p{Sc}|&(?:#\d+|#x[0-9a-f]+|euro|pound|yen|dollar|cent);|\\\\u20|\b(?:' . self::CODES . ')\b/iu', (string) $raw );
	}

	/**
	 * Names of things sold, as this HTML presents them: a short heading with a
	 * price under it, "Name: $49", a table row, or "the Pro Plan is $49".
	 *
	 * @param string $html
	 * @return array<string,array{0:string,1:int}> Key => name, and 1 when it needs a word such as "plan" beside it in running text.
	 */
	public static function discover( $html ) {
		$out   = array();
		$lines = self::lines( $html );
		foreach ( $lines as $i => $line ) {
			if ( isset( $line['rows'] ) ) {
				foreach ( self::table_pairs( $line['rows'] ) as $pair ) {
					self::add_name( $out, $pair['name'] );
				}
				continue;
			}
			if ( $line['heading'] ) {
				$under = self::price_line_under( $lines, $i );
				if ( null !== $under && mb_strlen( $lines[ $under ]['text'] ) <= 40 ) {
					self::add_name( $out, $line['text'] );
				}
			}
			$prices = self::prices( $line['text'] );
			if ( ! $prices ) {
				continue;
			}
			if ( preg_match( '/^([^:|]{3,60}?)\s*(?::| - |\()\s*(?:from |only |just |starting at )?$/iu', substr( $line['text'], 0, $prices[0]['at'] ), $m ) ) {
				self::add_name( $out, $m[1] );
			}
			if ( preg_match_all( '/(?<![\p{L}\p{N}])((?:\p{Lu}[\p{L}\p{N}\'&+-]*\s+){1,4}(?:' . self::SUFFIX . '))(?![\p{L}\p{N}])/u', self::upper_suffix( $line['text'] ), $all, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $all[1] as $hit ) {
					$name = substr( $line['text'], $hit[1], strlen( $hit[0] ) ); // As the page writes it.
					self::add_name( $out, preg_replace( '/^(?:The|Our|Your|A|An|This|That|Each|Every|Any|All|With|For|In|On|And|Or|Get|Buy|Choose|Try|Is|How|What|Does|Do|Much)\s+/u', '', $name ) );
				}
			}
		}
		return $out;
	}

	/** "Pro Plan" and "Pro plan" alike, for the pattern above. */
	private static function upper_suffix( $text ) {
		return (string) preg_replace_callback(
			'/(?<![\p{L}\p{N}])(?:' . self::SUFFIX . ')(?![\p{L}\p{N}])/iu',
			static function ( $m ) {
				return strtolower( $m[0] );
			},
			$text
		);
	}

	/**
	 * Every price that is attached to a known name.
	 *
	 * @param string $html
	 * @param array  $names  From discover() and name(), for the whole site.
	 * @param array  $brands Keys that may stand in front of a name ("AEO Ultimate Pro").
	 * @return array<int,array{key:string,name:string,currency:string,amount:float,unit:string,from:int,snippet:string,price:string}>
	 */
	public static function read( $html, array $names, array $brands = array() ) {
		$out   = array();
		$lines = self::lines( $html );
		$used  = array();
		foreach ( $lines as $i => $line ) {
			if ( isset( $line['rows'] ) ) {
				foreach ( self::table_pairs( $line['rows'] ) as $pair ) {
					$known = self::known( $pair['name'], $names );
					if ( $known ) {
						$out[] = self::mention( $known, $pair['price'], $pair['name'] . ': ' . $pair['text'] );
					}
				}
				continue;
			}

			foreach ( self::sentences( $line['text'] ) as $sentence ) {
				foreach ( self::attached( $sentence, $names, $brands ) as $m ) {
					$out[]      = $m;
					$used[ $i ] = true;
				}
			}
		}

		// Headings: the first price under one, when nothing in its own line claims it.
		foreach ( $lines as $i => $line ) {
			if ( isset( $line['rows'] ) || isset( $used[ $i ] ) ) {
				continue;
			}
			$known = self::known( $line['text'], $names );
			if ( ! $known && $line['heading'] && '?' === substr( $line['text'], -1 ) ) {
				$found = self::find_names( $line['text'], $names, $brands );
				$known = 1 === count( $found ) ? $found[0]['known'] : null;
			}
			if ( ! $known || ( ! $line['heading'] && str_word_count( $line['text'] ) > self::NAME_WORDS ) ) {
				continue;
			}
			$under = self::price_line_under( $lines, $i );
			if ( null === $under || isset( $used[ $under ] ) ) {
				continue;
			}
			foreach ( self::sentences( $lines[ $under ]['text'] ) as $sentence ) {
				$prices = self::prices( $sentence );
				if ( ! $prices ) {
					continue;
				}
				$before = substr( $sentence, 0, $prices[0]['at'] );
				if ( ! preg_match( self::NOT_ATTACHED, $before ) && ! self::find_names( $sentence, $names, $brands ) ) {
					$out[]          = self::mention( $known, $prices[0], $line['text'] . ': ' . $sentence );
					$used[ $under ] = true;
				}
				break;
			}
		}
		return $out;
	}

	private static function mention( array $known, array $price, $text ) {
		$at = strpos( $text, $price['raw'] );
		return array(
			'key'      => $known[0],
			'name'     => $known[1],
			'currency' => $price['currency'],
			'amount'   => $price['amount'],
			'unit'     => $price['unit'],
			'from'     => $price['from'],
			'price'    => $price['raw'],
			'snippet'  => TWTAEO_Stale_Matcher::snippet( $text, array( (int) $at, strlen( $price['raw'] ) ) ),
		);
	}

	/** Prices in one sentence that belong to a name in it. */
	private static function attached( $text, array $names, array $brands ) {
		$prices = self::prices( $text, $all );
		$found  = $prices ? self::find_names( $text, $names, $brands ) : array();
		$out    = array();
		if ( ! $found ) {
			return $out;
		}
		foreach ( $prices as $price ) {
			$name = null;
			foreach ( $found as $f ) {
				if ( $f['end'] <= $price['at'] ) {
					$name = $f; // The nearest one before the amount.
				}
			}
			if ( $name ) {
				$between = substr( $text, $name['end'], $price['at'] - $name['end'] );
				$taken   = false;
				foreach ( $all as $other ) {
					$taken = $taken || ( $other['at'] >= $name['end'] && $other['at'] < $price['at'] && ! $other['skip'] );
				}
				if ( $taken || strlen( $between ) > 80 || preg_match( self::NOT_ATTACHED, $between ) ) {
					$name = null;
				}
			}
			if ( ! $name ) {
				// "$49 for the Pro Plan", and "$49 Pro Plan" when nothing comes before.
				$after = substr( $text, $price['end'] );
				foreach ( $found as $f ) {
					if ( $f['at'] < $price['end'] ) {
						continue;
					}
					$gap  = substr( $after, 0, $f['at'] - $price['end'] );
					$word = $found[0]['at'] < $price['at'] ? '(?:for|buys|gets you)\s+' : '(?:(?:for|buys|gets you)\s+)?';
					$name = preg_match( '/^[\s,]*(?:(?:\/|per |a |an |each |every )?(?:mo|month|yr|year|week|day|hour|monthly|yearly|annually)\b\.?)?\s*' . $word . '(?:the |our |a |an )?$/iu', $gap ) ? $f : null;
					break;
				}
			}
			if ( $name ) {
				$out[] = self::mention( $name['known'], $price, $text );
			}
		}
		return $out;
	}

	// ── Lines ────────────────────────────────────────────────────────────────

	/**
	 * HTML as the lines a reader sees.
	 *
	 * @return array<int,array> Each with text and heading, or rows for a table.
	 */
	private static function lines( $html ) {
		$html = (string) $html;
		$html = (string) preg_replace( array( '#<!--.*?-->#s', '#<(script|style|template|svg)\b[^>]*>.*?</\1\s*>#is', '#<(del|s|strike)\b[^>]*>.*?</\1\s*>#is' ), ' ', $html );
		if ( preg_match( '#<(?:p|div|li|h[1-6]|td)\b#i', $html ) ) {
			$html = str_replace( array( "\r", "\n" ), ' ', $html ); // In markup, a line break is only a space.
		}
		$out = array();
		foreach ( (array) preg_split( '#(<table\b.*?</table\s*>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE ) as $part ) {
			if ( 0 === stripos( $part, '<table' ) ) {
				$rows = self::table_rows( $part );
				if ( $rows ) {
					$out[] = array( 'rows' => $rows );
				}
				continue;
			}
			$part = preg_replace( '#<(?:h[1-6]|dt|summary|legend|figcaption)\b[^>]*>#i', "\n\x02", $part );
			$part = preg_replace( '#</?(?:address|article|aside|blockquote|br|button|dd|details|div|dl|dt|fieldset|figcaption|figure|footer|form|h[1-6]|header|hr|legend|li|main|nav|ol|option|p|pre|section|summary|td|th|tr|ul)\b[^>]*>#i', "\n", (string) $part );
			foreach ( preg_split( '/\n| \| /', (string) $part ) as $line ) {
				$heading = false !== strpos( $line, "\x02" );
				$text    = TWTAEO_Stale_Matcher::normalize( str_replace( "\x02", '', $line ) );
				foreach ( explode( ' | ', $text ) as $piece ) { // A shortcode's attributes come apart here.
					if ( '' !== trim( $piece ) ) {
						$out[] = array(
							'text'    => trim( $piece ),
							'heading' => $heading,
						);
					}
				}
			}
		}
		return $out;
	}

	private static function table_rows( $table ) {
		$rows = array();
		preg_match_all( '#<tr\b[^>]*>(.*?)(?=<tr\b|</tr\s*>|</table)#is', $table, $trs );
		foreach ( $trs[1] as $tr ) {
			preg_match_all( '#<t[hd]\b[^>]*>(.*?)(?=<t[hd]\b|</t[hd]\s*>|$)#is', $tr, $cells );
			$row = array();
			foreach ( $cells[1] as $cell ) {
				$row[] = TWTAEO_Stale_Matcher::normalize( preg_replace( '#<br\b[^>]*>|</?(?:p|div|li)\b[^>]*>#i', ' ', $cell ) );
			}
			if ( $row ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/** Name and price pairs of a table: names down the first column, or along the top. */
	private static function table_pairs( array $rows ) {
		$out    = array();
		$header = $rows[0];
		foreach ( $rows as $r => $row ) {
			$priced = array();
			foreach ( $row as $c => $cell ) {
				$prices = $c && mb_strlen( $cell ) <= 60 ? self::prices( $cell ) : array();
				if ( 1 === count( $prices ) ) {
					$priced[ $c ] = $prices[0];
				}
			}
			if ( ! $priced ) {
				continue;
			}
			// "Price", or nothing, in front of several prices: the names are on top.
			$label = self::key( $row[0] );
			$top   = $r && ( '' === $label || self::is_generic( $label ) || preg_match( '/\b(?:price|cost|month|year|billed)/i', $row[0] ) );
			foreach ( $priced as $c => $price ) {
				if ( $top ) {
					$out[] = array(
						'name'  => $header[ $c ] ?? '',
						'price' => $price,
						'text'  => $row[ $c ],
					);
					continue;
				}
				$column = $r ? (string) ( $header[ $c ] ?? '' ) : '';
				if ( preg_match( self::NOT_A_PRICE_AFTER, $column ) || preg_match( '/\b(?:was|old|regular|save|savings?|set-?up|deposit|shipping|value|competitors?|others?|elsewhere)\b/i', $column ) ) {
					continue;
				}
				if ( '' === $price['unit'] ) {
					$price['unit'] = self::unit( ' ' . $column );
				}
				if ( count( $priced ) > 1 && '' === $price['unit'] ) {
					continue; // Two prices and nothing to say which is which.
				}
				$out[] = array(
					'name'  => $row[0],
					'price' => $price,
					'text'  => $row[ $c ],
				);
			}
		}
		return $out;
	}

	/** Index of the first line with a price in the four under a heading, before the next heading. */
	private static function price_line_under( array $lines, $i ) {
		for ( $n = $i + 1; $n <= $i + 4 && isset( $lines[ $n ] ); $n++ ) {
			if ( isset( $lines[ $n ]['rows'] ) || ( $lines[ $n ]['heading'] && ! self::prices( $lines[ $n ]['text'] ) ) ) {
				return null;
			}
			if ( self::prices( $lines[ $n ]['text'] ) ) {
				return $n;
			}
		}
		return null;
	}

	private static function sentences( $text ) {
		return preg_split( '/(?<=[.!?;])\s+(?=[\p{Lu}\p{N}\p{Sc}"\'(])|\s+[•·|]\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
	}

	// ── Prices ───────────────────────────────────────────────────────────────

	/**
	 * The amounts in a text that state a price.
	 *
	 * @param string     $text
	 * @param array|null $all  Set to every amount, with skip on those that don't.
	 * @return array<int,array{at:int,end:int,raw:string,currency:string,amount:float,unit:string,from:int,skip:bool}>
	 */
	public static function prices( $text, &$all = null ) {
		$all = array();
		$num = '\d{1,3}(?:[.,\']\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?';
		$re  = '/(?<![\p{L}\p{N}])((?:US|CA|AU|NZ|HK|C|A|S|R)?\$|[^\P{Sc}$]|(?:' . self::CODES . ')(?=[\s\d]))\s?(' . $num . ')(?![\d])(?:\s?(' . self::CODES . ')\b)?'
			. '|(?<![\p{N}.,\p{Sc}])(?<!\d )(' . $num . ')(?:,-)?\s?([^\P{Sc}$]|(?:' . self::CODES . ')\b)/u';
		// A price can touch the word in front of it once inline tags are gone ("Pro$49").
		$text_for = preg_replace( '/(?<=\p{Ll})(?=\$|[^\P{Sc}$])/u', "\x01", $text );
		if ( ! preg_match_all( $re, (string) $text_for, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		foreach ( $found as $m ) {
			$suffix = isset( $m[4] ) && '' !== $m[4][0] && $m[4][1] >= 0;
			$number = $suffix ? $m[4][0] : $m[2][0];
			$sign   = $suffix ? $m[5][0] : ( ! empty( $m[3][0] ) ? $m[3][0] : $m[1][0] );
			$at     = $m[0][1] - substr_count( substr( $text_for, 0, $m[0][1] ), "\x01" );
			$end    = $at + strlen( $m[0][0] );
			$before = substr( $text, max( 0, $at - 60 ), min( 60, $at ) );
			$before = (string) preg_replace( '/^[\x80-\xBF]+/', '', $before );
			$after  = substr( $text, $end );
			$from   = (bool) preg_match( self::FROM, $before ) || (bool) preg_match( '/^\s*(?:\+|and up\b|& up\b)/i', $after );
			$amount = self::amount( $number );
			$all[]  = array(
				'at'       => $at,
				'end'      => $end,
				'raw'      => $m[0][0],
				'currency' => self::sign( $sign ),
				'amount'   => $amount,
				'unit'     => self::unit( $after ),
				'from'     => $from ? 1 : 0,
				'skip'     => $amount <= 0
					|| preg_match( self::NOT_A_PRICE_BEFORE, $before )
					|| preg_match( self::NOT_A_PRICE_AFTER, $after )
					|| preg_match( '/(?:\p{Sc}\s?[\d.,]*\d|\d\s?\p{Sc})\s*(?:-|to|and|or)\s*$/iu', $before ), // The end of a range.
			);
		}
		return array_values(
			array_filter(
				$all,
				static function ( $p ) {
					return ! $p['skip'];
				}
			)
		);
	}

	/** 49, 49.00, 1,299.00 or 1.299,00 as a number. */
	private static function amount( $raw ) {
		if ( preg_match( '/^(.*)[.,](\d{1,2})$/', $raw, $m ) ) {
			return (float) ( preg_replace( '/\D/', '', $m[1] ) . '.' . $m[2] );
		}
		return (float) preg_replace( '/\D/', '', $raw );
	}

	/** One spelling per currency. */
	public static function sign( $sign ) {
		$sign = strtoupper( $sign );
		return self::SIGNS[ $sign ] ?? $sign;
	}

	/** What the amount is for: month, year, user month… or '' when the text doesn't say. */
	private static function unit( $after ) {
		$after = mb_substr( $after, 0, 40 );
		$out   = array();
		if ( preg_match( '/^[\s,(]*(?:one[- ]time|once|flat|lifetime)\b/iu', $after ) ) {
			return 'once';
		}
		$names = array(
			'mo'       => 'month',
			'mos'      => 'month',
			'mth'      => 'month',
			'monthly'  => 'month',
			'yr'       => 'year',
			'annum'    => 'year',
			'yearly'   => 'year',
			'annually' => 'year',
			'weekly'   => 'week',
			'wk'       => 'week',
			'daily'    => 'day',
			'hourly'   => 'hour',
			'hr'       => 'hour',
			'seat'     => 'user',
			'person'   => 'user',
			'member'   => 'user',
			'website'  => 'site',
		);
		$rest  = $after;
		while ( preg_match( '/^[\s,(]*(?:(?:\/|per\s|an?\s|each\s|every\s)\s*(month|mo|mth|year|yr|annum|week|wk|day|night|hour|hr|user|seat|person|member|site|website|page|visit|session|room|unit|square foot|sq\.? ?ft|mile|item|post|article|video|word)s?\b\.?|(monthly|yearly|annually|weekly|daily|hourly)\b)/iu', $rest, $m ) ) {
			$word         = strtolower( ! empty( $m[2] ) ? $m[2] : $m[1] );
			$word         = $names[ $word ] ?? $word;
			$out[ $word ] = $word;
			$rest         = substr( $rest, strlen( $m[0] ) );
		}
		if ( isset( $out['month'] ) && preg_match( '/\b(?:billed|paid|when paid|with an?|on an?) (?:annual|year)/i', $after ) ) {
			$out[] = 'paid yearly'; // The same plan is often cheaper this way.
		}
		sort( $out );
		return implode( ' ', $out );
	}

	// ── Names ────────────────────────────────────────────────────────────────

	/** Lower case words, without a leading article or a trailing "plan". */
	public static function key( $name ) {
		$key = implode( ' ', array_column( self::words( str_replace( array( '™', '®', '©' ), '', (string) $name ) ), 'low' ) );
		$key = (string) preg_replace( '/^(?:the|our) (?=.)/', '', $key );
		return (string) preg_replace( '/(?<=.) (?:' . self::SUFFIX . ')$/', '', $key );
	}

	private static function is_generic( $key ) {
		return (bool) preg_match( '/^(?:' . self::GENERIC . ')$/', $key );
	}

	/**
	 * A name's entry for the list, or null when it can't be one.
	 *
	 * @param string $name
	 * @param bool   $sold Whether the site is known to sell it, as with a store product.
	 * @return array{0:string,1:string,2:int}|null Key, name, and 1 when running text must say "plan" with it.
	 */
	public static function name( $name, $sold = false ) {
		$name  = trim( preg_replace( '/\s*(?:[(:]|- ).*$|[™®©]/u', '', TWTAEO_Stale_Matcher::normalize( $name ) ), " \t.,-" );
		$key   = self::key( $name );
		$words = $key ? substr_count( $key, ' ' ) + 1 : 0;
		if ( mb_strlen( $key ) < 3 || strlen( $key ) > 100 || $words > self::NAME_WORDS || ! preg_match( '/\p{L}{2}/u', $key ) || self::is_generic( $key ) || preg_match( '/[?!]|\p{Sc}/u', $name ) ) {
			return null;
		}
		return array( $key, mb_substr( $name, 0, 100 ), 1 === $words && ! $sold ? 1 : 0 );
	}

	private static function add_name( array &$out, $text ) {
		$n = self::name( $text );
		if ( $n && ( ! isset( $out[ $n[0] ] ) || strlen( $out[ $n[0] ][0] ) < strlen( $n[1] ) ) ) {
			$out[ $n[0] ] = array( $n[1], $n[2] );
		}
	}

	/** A whole text that is a known name. */
	private static function known( $text, array $names ) {
		$n = self::name( $text, true );
		return $n && isset( $names[ $n[0] ] ) ? array( $n[0], $names[ $n[0] ][0] ) : null;
	}

	/** Words with their place in the text. */
	private static function words( $text ) {
		$out = array();
		preg_match_all( '/[\p{L}\p{N}]+(?:[.\'&+-]+[\p{L}\p{N}]+)*\+?/u', $text, $all, PREG_OFFSET_CAPTURE );
		foreach ( $all[0] as $m ) {
			$out[] = array(
				'text' => $m[0],
				'low'  => function_exists( 'mb_strtolower' ) ? mb_strtolower( $m[0] ) : strtolower( $m[0] ),
				'at'   => $m[1],
				'end'  => $m[1] + strlen( $m[0] ),
			);
		}
		return $out;
	}

	/**
	 * Known names in running text, longest first at each place.
	 *
	 * @return array<int,array{at:int,end:int,known:array}>
	 */
	private static function find_names( $text, array $names, array $brands ) {
		$out   = array();
		$words = self::words( $text );
		$count = count( $words );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $n = min( self::NAME_WORDS, $count - $i ); $n > 0; $n-- ) {
				$key = implode( ' ', array_column( array_slice( $words, $i, $n ), 'low' ) );
				if ( ! isset( $names[ $key ] ) ) {
					continue;
				}
				$last   = $i + $n - 1;
				$suffix = isset( $words[ $last + 1 ] ) && preg_match( '/^(?:' . self::SUFFIX . ')$/', $words[ $last + 1 ]['low'] );
				$upper  = preg_match( '/^[\p{Lu}\p{N}]/u', $words[ $i ]['text'] );
				if ( 1 === $n && ( ! $upper || ( $names[ $key ][1] && ! $suffix ) ) ) {
					break; // "Pro" alone, or "hosting" in lower case, says too little.
				}
				if ( $upper && $i && self::is_other_name( $text, $words, $i, $brands ) ) {
					break; // "Rival Pro Plan" is not our Pro Plan.
				}
				$end   = $words[ $suffix ? $last + 1 : $last ]['end'];
				$out[] = array(
					'at'    => $words[ $i ]['at'],
					'end'   => $end,
					'known' => array( $key, $names[ $key ][0] ),
				);
				$i     = $suffix ? $last + 1 : $last;
				break;
			}
		}
		return $out;
	}

	/** Whether a capitalized word that is not ours stands right in front. */
	private static function is_other_name( $text, array $words, $i, array $brands ) {
		$prev = $words[ $i - 1 ];
		if ( ' ' !== substr( $text, $prev['end'], $words[ $i ]['at'] - $prev['end'] ) || 1 === $i || ! preg_match( '/^\p{Lu}/u', $prev['text'] ) ) {
			return false;
		}
		if ( preg_match( '/^(?:the|our|your|a|an|this|for|with|of|on|in|is|and|or|new|get|buy|try)$/', $prev['low'] ) ) {
			return false;
		}
		foreach ( $brands as $brand ) {
			if ( in_array( $prev['low'], explode( ' ', $brand ), true ) ) {
				return false;
			}
		}
		return true;
	}
}
