/**
 * Stale Matcher, browser side: the same rules as
 * includes/class-stale-matcher.php, for the live warnings in the editor.
 * Change one, change the other (tests/update-notes/matcher-cases.json runs
 * against both).
 */
( function ( root ) {
	'use strict';

	var SHORT_LENGTH = 6;
	var INLINE_TAGS = 'a|abbr|b|bdi|bdo|cite|code|data|del|dfn|em|font|i|ins|kbd|label|mark|q|rp|rt|ruby|s|samp|small|span|strike|strong|sub|sup|time|tt|u|var|wbr';
	var NO_BOUNDARY = '\\p{Script=Han}\\p{Script=Hiragana}\\p{Script=Katakana}\\p{Script=Hangul}\\p{Script=Thai}\\p{Script=Lao}\\p{Script=Khmer}\\p{Script=Myanmar}';
	var compiled = {};

	/** Entities to characters. Replaced in tests, where there is no document. */
	var api = {
		decode: function ( text ) {
			if ( text.indexOf( '&' ) === -1 || typeof document === 'undefined' ) {
				return text;
			}
			var box = document.createElement( 'textarea' );
			box.innerHTML = text.replace( /</g, '&lt;' );
			return box.value;
		}
	};

	function quote( text ) {
		return text.replace( /[.*+?^${}()|[\]\\\/]/g, '\\$&' );
	}

	function straighten( text ) {
		return text
			.replace( /[\u00AD\u200B-\u200F\u2060\uFEFF]/g, '' )
			.replace( /[\u2018\u2019\u201A\u201B\u2032\u02BC]/g, "'" )
			.replace( /[\u201C-\u201F\u2033]/g, '"' )
			.replace( /[\u2010-\u2015\u2212]/g, '-' )
			.replace( /\uFF04/g, '$' )
			.replace( /[\s\u00A0\u1680\u2000-\u200A\u2028\u2029\u202F\u205F\u3000]+/g, ' ' )
			.trim();
	}

	api.normalize = function ( html ) {
		var text = String( html === null || html === undefined ? '' : html );
		text = text
			.replace( /<!--[\s\S]*?-->/g, '' )
			.replace( /<(script|style|template)\b[^>]*>[\s\S]*?<\/\1\s*>/gi, ' ' )
			.replace( /\[\/?[a-zA-Z][\w-]*((?:\s+[^\[\]]*)?)\/?\]/g, function ( all, attrs ) {
				var values = [];
				( attrs || '' ).replace( /=\s*(?:"([^"]*)"|'([^']*)')/g, function ( m, a, b ) {
					if ( a || b ) {
						values.push( a || b );
					}
				} );
				return values.length ? ' ' + values.join( ' | ' ) + ' ' : ' ';
			} )
			.replace( new RegExp( '<\\/?(?:' + INLINE_TAGS + ')(?:\\s[^>]*)?\\/?>', 'gi' ), '' )
			.replace( /<[a-zA-Z\/!][^>]*>/g, ' ' );
		return straighten( api.decode( text ) );
	};

	function parts( phrase ) {
		var text = straighten( api.decode( String( phrase ) ) );
		if ( text.length > 2 && text.charAt( 0 ) === '"' && text.slice( -1 ) === '"' ) {
			return { text: text.slice( 1, -1 ).trim(), exact: true };
		}
		return { text: text.replace( /[ .,;:]+$/, '' ), exact: false };
	}

	function length( text ) {
		return Array.from( text ).length;
	}

	/** '', 'empty', 'number', 'short' or 'long'. */
	api.problem = function ( phrase ) {
		var text = parts( phrase ).text;
		if ( ! text ) {
			return 'empty';
		}
		if ( /^[\d\s.,]+$/.test( text ) ) {
			return 'number';
		}
		if ( length( text ) < 3 ) {
			return 'short';
		}
		if ( length( text ) > 200 ) {
			return 'long';
		}
		return /[\p{L}\p{N}]/u.test( text ) ? '' : 'empty';
	};

	api.isShort = function ( phrase ) {
		return length( parts( phrase ).text ) < SHORT_LENGTH;
	};

	function number( raw, money ) {
		var start = '(?<!\\d)(?<!\\d[.,])';
		var end = '(?![.,]?\\d)';
		var m = raw.match( /^(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?$/ ) || raw.match( /^(\d{1,3}(?:\.\d{3})+|\d+)(?:,(\d{1,2}))?$/ );
		if ( ! m ) {
			return start + quote( raw ) + end;
		}
		var int = m[ 1 ].replace( /\D/g, '' ).replace( /\B(?=(\d{3})+$)/g, '[., ]?' );
		var frac = m[ 2 ] || '';
		if ( money ) {
			frac = /^0*$/.test( frac ) ? '(?:[.,]0{1,2})?' : '[.,]' + frac.replace( /0+$/, '' ) + '0?';
		} else {
			frac = frac ? '[.,]' + frac : '';
		}
		return start + int + frac + end;
	}

	function looseBody( text ) {
		var num = '\\d[\\d.,]*\\d|\\d';
		var find = new RegExp( '(\\p{Sc}) ?(' + num + ')|(' + num + ') ?(\\p{Sc})|(' + num + ')', 'gu' );
		var body = '';
		var offset = 0;
		var m;
		while ( ( m = find.exec( text ) ) ) {
			body += quote( text.slice( offset, m.index ) );
			offset = m.index + m[ 0 ].length;
			if ( m[ 5 ] ) {
				body += number( m[ 5 ], false );
				continue;
			}
			var symbol = quote( m[ 1 ] || m[ 4 ] );
			var amount = number( m[ 2 ] || m[ 3 ], true );
			body += symbol === '\\$' && m[ 1 ]
				? '\\$ ?' + amount
				: '(?:' + symbol + ' ?' + amount + '|' + amount + ' ?' + symbol + ')';
		}
		return body + quote( text.slice( offset ) );
	}

	api.compile = function ( phrase ) {
		var key = 'p' + phrase;
		if ( ! ( key in compiled ) ) {
			compiled[ key ] = null;
			if ( ! api.problem( phrase ) ) {
				var p = parts( phrase );
				var text = p.exact ? p.text : p.text.toLowerCase();
				var before = new RegExp( '^(?![' + NO_BOUNDARY + '])[\\p{L}\\p{N}]', 'u' ).test( text ) ? '(?<![\\p{L}\\p{N}])' : '';
				var after = new RegExp( '(?![' + NO_BOUNDARY + '])[\\p{L}\\p{N}\\p{Sc}]$', 'u' ).test( text ) ? '(?![\\p{L}\\p{N}])' : '';
				try {
					compiled[ key ] = new RegExp( before + ( p.exact ? quote( text ) : looseBody( text ) ) + after, p.exact ? 'u' : 'iu' );
				} catch ( e ) {} // A browser without lookbehind: no live warnings, the server still checks.
			}
		}
		return compiled[ key ];
	};

	/** Whether a phrase appears in text already passed through normalize(). */
	api.inText = function ( phrase, text ) {
		var regex = api.compile( phrase );
		return !! regex && regex.test( text );
	};

	api.contains = function ( phrase, html ) {
		return api.inText( phrase, api.normalize( html ) );
	};

	root.twtaeoStaleMatcher = api;
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	}
}( typeof window !== 'undefined' ? window : globalThis ) );
