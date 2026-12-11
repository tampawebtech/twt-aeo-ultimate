/**
 * Writing check: readability, focus phrase and answer-engine checks for the
 * post being edited. Pure functions, no DOM and no network: the Publish Ready
 * panel calls analyze() with the editor's current HTML and renders the result.
 *
 * Every check returns { id, status: 'good'|'ok'|'fix', text }. Texts are
 * English here and wrapped for translation by the caller's i18n.
 *
 * Exposed as window.twtAeoWriting (browser) and module.exports (tests).
 */
( function ( root ) {
	'use strict';

	var PASSIVE_IRREGULAR = 'been|born|built|bought|brought|caught|chosen|done|drawn|driven|eaten|fallen|felt|found|forgotten|given|gone|grown|heard|held|hidden|kept|known|laid|led|left|lent|lost|made|meant|met|paid|put|read|run|said|seen|sent|set|shown|shut|sold|spent|spoken|stolen|taken|taught|told|thought|thrown|understood|won|worn|written';
	var PASSIVE_RE = new RegExp( '\\b(am|is|are|was|were|be|been|being|get|gets|got|gotten)\\s+(\\w+ly\\s+)?(\\w+ed|' + PASSIVE_IRREGULAR + ')\\b', 'i' );
	var DANGLING_RE = /^(this|that|these|those|it|they|he|she|such|here|there)\b/i;

	function decode( s ) {
		return String( s )
			.replace( /&nbsp;/g, ' ' ).replace( /&amp;/g, '&' ).replace( /&quot;/g, '"' )
			.replace( /&#0?39;|&rsquo;|&lsquo;/g, "'" ).replace( /&ldquo;|&rdquo;/g, '"' )
			.replace( /&ndash;|&mdash;/g, '-' ).replace( /&hellip;/g, '...' ).replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' );
	}

	function stripTags( s ) {
		return decode( String( s ).replace( /<[^>]+>/g, ' ' ) ).replace( /\s+/g, ' ' ).trim();
	}

	/** The page as an ordered list of { kind: 'h'|'p', level, text }. */
	function blocks( html ) {
		html = String( html || '' )
			.replace( /<!--[\s\S]*?-->/g, '' )
			.replace( /<(script|style|figure|pre|code|table)\b[\s\S]*?<\/\1>/gi, ' ' );
		var out = [];
		var re = /<(h[1-6]|p|li)\b[^>]*>([\s\S]*?)<\/\1>/gi;
		var m;
		while ( ( m = re.exec( html ) ) ) {
			var text = stripTags( m[ 2 ] );
			if ( ! text ) {
				continue;
			}
			var tag = m[ 1 ].toLowerCase();
			out.push( tag.charAt( 0 ) === 'h'
				? { kind: 'h', level: +tag.charAt( 1 ), text: text }
				: { kind: 'li' === tag ? 'li' : 'p', level: 0, text: text } );
		}
		// The classic editor stores paragraphs as blank-line separated text.
		if ( ! out.length && stripTags( html ) ) {
			String( html ).split( /\n\s*\n/ ).forEach( function ( chunk ) {
				var t = stripTags( chunk );
				if ( t ) {
					out.push( { kind: 'p', level: 0, text: t } );
				}
			} );
		}
		return out;
	}

	function words( text ) {
		return ( String( text ).match( /[A-Za-z0-9À-ɏ']+/g ) || [] );
	}

	function sentences( text ) {
		return String( text ).split( /(?<=[.!?])\s+(?=[A-Z0-9"'(])/ ).map( function ( s ) {
			return s.trim();
		} ).filter( function ( s ) {
			return words( s ).length > 0;
		} );
	}

	function syllables( word ) {
		var w = word.toLowerCase().replace( /[^a-z]/g, '' );
		if ( ! w ) {
			return 0;
		}
		if ( w.length <= 3 ) {
			return 1;
		}
		w = w.replace( /(?:[^laeiouy]es|ed|[^laeiouy]e)$/, '' ).replace( /^y/, '' );
		var groups = w.match( /[aeiouy]{1,2}/g );
		return Math.max( 1, groups ? groups.length : 1 );
	}

	function norm( s ) {
		return String( s || '' ).toLowerCase().replace( /[^a-z0-9À-ɏ]+/g, ' ' ).trim();
	}

	function contains( haystack, phrase ) {
		var h = ' ' + norm( haystack ) + ' ';
		var p = norm( phrase );
		return !! p && h.indexOf( ' ' + p + ' ' ) !== -1;
	}

	function check( id, status, text ) {
		return { id: id, status: status, text: text };
	}

	/* ── Answer position ────────────────────────────────────────────────
	 * Mirrors TWTAEO_Answer_Position (includes/class-answer-position.php),
	 * which scores the saved page. Keep the thresholds and the answer test in
	 * step with it. */
	var AP = { good: 100, flag: 250, filler: 2, minTotal: 150, minAnswer: 15 };
	var AP_FILLER = [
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
		"if you'?re (like most|wondering|looking)"
	];
	var AP_STOP = ' the and for with from about into your you our are was were what which who when where why how does did can should will this that these those its their best guide complete ultimate top tips need know everything things ways than vs versus is do ';
	var QUESTION_RE = /\?\s*$|^(what|why|how|when|where|which|who|is|are|can|does|do|should)\b/i;

	function apWords( text ) {
		return String( text ).toLowerCase().replace( /[^0-9a-zà-ɏ\s]+/g, ' ' ).split( /\s+/ ).filter( Boolean );
	}

	function apStems( title ) {
		var out = [];
		apWords( decode( title || '' ) ).forEach( function ( w ) {
			if ( w.length < 3 || /^\d+$/.test( w ) || AP_STOP.indexOf( ' ' + w + ' ' ) !== -1 ) {
				return;
			}
			var st = w.slice( 0, 5 );
			if ( out.indexOf( st ) === -1 ) {
				out.push( st );
			}
		} );
		return out;
	}

	/** Blocks in reading order with lists and tables kept whole: { kind: heading|text|list, text, words, items }. */
	function apBlocks( html ) {
		html = String( html || '' ).replace( /<!--[\s\S]*?-->/g, '' ).replace( /<(script|style)\b[\s\S]*?<\/\1>/gi, ' ' );
		var out = [];
		var re = /<(h[1-6]|p|ul|ol|table|dl|blockquote|pre)\b[^>]*>([\s\S]*?)<\/\1>/gi;
		var m;
		while ( ( m = re.exec( html ) ) ) {
			var tag = m[ 1 ].toLowerCase();
			var text = stripTags( m[ 2 ] );
			if ( ! text ) {
				continue;
			}
			var kind = /^h/.test( tag ) ? 'heading' : ( /^(ul|ol|table|dl)$/.test( tag ) ? 'list' : 'text' );
			var itemTag = 'table' === tag ? 'tr' : ( 'dl' === tag ? 'dt' : 'li' );
			out.push( {
				kind: kind,
				text: text,
				words: text.split( /\s+/ ).length,
				items: 'list' === kind ? ( m[ 2 ].match( new RegExp( '<' + itemTag + '\\b', 'gi' ) ) || [] ).length : 0
			} );
		}
		if ( ! out.length && stripTags( html ) ) {
			String( html ).split( /\n\s*\n/ ).forEach( function ( chunk ) {
				var t = stripTags( chunk );
				if ( t ) {
					out.push( { kind: 'text', text: t, words: t.split( /\s+/ ).length, items: 0 } );
				}
			} );
		}
		return out;
	}

	/**
	 * Words before the first passage that answers the title.
	 *
	 * @return {Object|null} { found, before, total, filler, pct, excerpt, flagged } or null under minTotal words.
	 */
	function answerPosition( html, title, patterns ) {
		var bl = apBlocks( html );
		var total = bl.reduce( function ( n, b ) { return n + b.words; }, 0 );
		if ( total < AP.minTotal ) {
			return null;
		}
		var fillerRe = new RegExp( '\\b(?:' + ( patterns && patterns.length ? patterns : AP_FILLER ).join( '|' ) + ')', 'i' );
		var stems = apStems( title );
		var need = Math.min( 2, stems.length );
		var before = 0, filler = 0, afterQ = false, answer = null;

		for ( var i = 0; i < bl.length; i++ ) {
			var b = bl[ i ];
			if ( 'heading' === b.kind ) {
				afterQ = QUESTION_RE.test( b.text.trim() );
				before += b.words;
				continue;
			}
			if ( 'list' === b.kind && b.items >= 3 ) {
				answer = b;
				break;
			}
			if ( 'text' === b.kind ) {
				if ( fillerRe.test( b.text ) ) {
					filler++;
				} else if ( b.words >= AP.minAnswer ) {
					var hit = {};
					apWords( b.text ).forEach( function ( w ) {
						var st = w.slice( 0, 5 );
						if ( stems.indexOf( st ) !== -1 ) {
							hit[ st ] = true;
						}
					} );
					if ( afterQ || ! stems.length || Object.keys( hit ).length >= need ) {
						answer = b;
						break;
					}
				}
			}
			afterQ = false;
			before += b.words;
		}

		var found = !! answer;
		return {
			found: found,
			before: found ? before : total,
			total: total,
			filler: filler,
			pct: found ? Math.round( 100 * before / Math.max( 1, total ) ) : 100,
			excerpt: found ? answer.text.split( /\s+/ ).slice( 0, 12 ).join( ' ' ) + ( answer.words > 12 ? '…' : '' ) : '',
			flagged: ! found || before > AP.flag || filler >= AP.filler
		};
	}

	/**
	 * @param {Object} input { html, title, slug, description, focus, answerCheck, fillerPatterns }
	 * @return {Object} { words, readability: [], focus: [], answers: [] }
	 */
	function analyze( input ) {
		input = input || {};
		var bl = blocks( input.html );
		var paras = bl.filter( function ( b ) { return b.kind === 'p'; } );
		var heads = bl.filter( function ( b ) { return b.kind === 'h' && b.level >= 2; } );
		// List items count as text for reading measures, but only a paragraph
		// can answer a heading or open the page.
		var body = bl.filter( function ( b ) { return b.kind !== 'h'; } ).map( function ( b ) { return b.text; } ).join( ' ' );
		var allWords = words( body );
		var total = allWords.length;
		var result = { words: total, readability: [], focus: [], answers: [] };

		if ( total < 50 ) {
			result.readability.push( check( 'length', 'ok', 'Write at least 50 words to get the full writing check.' ) );
			return result;
		}

		// ── Readability ────────────────────────────────────────────────────
		var sents = [];
		bl.forEach( function ( b ) { if ( b.kind !== 'h' ) { sents = sents.concat( sentences( b.text ) ); } } );
		var syl = allWords.reduce( function ( n, w ) { return n + syllables( w ); }, 0 );
		var ease = Math.round( 206.835 - 1.015 * ( total / Math.max( 1, sents.length ) ) - 84.6 * ( syl / total ) );
		ease = Math.max( 0, Math.min( 100, ease ) );
		result.readability.push( ease >= 60
			? check( 'ease', 'good', 'Reading ease ' + ease + ': easy to read.' )
			: ease >= 45
				? check( 'ease', 'ok', 'Reading ease ' + ease + ': fairly hard. Shorter sentences and simpler words help.' )
				: check( 'ease', 'fix', 'Reading ease ' + ease + ': hard to read. Use shorter sentences and simpler words.' ) );

		var long = sents.filter( function ( s ) { return words( s ).length > 20; } ).length;
		var longPct = Math.round( 100 * long / Math.max( 1, sents.length ) );
		result.readability.push( longPct <= 25
			? check( 'sentences', 'good', 'Sentence length: ' + longPct + '% of sentences are over 20 words.' )
			: check( 'sentences', longPct <= 35 ? 'ok' : 'fix', 'Sentence length: ' + longPct + '% of sentences are over 20 words. Aim for 25% or fewer.' ) );

		var longParas = paras.filter( function ( p ) { return words( p.text ).length > 150; } ).length;
		result.readability.push( longParas
			? check( 'paragraphs', 'fix', longParas + ( longParas === 1 ? ' paragraph is' : ' paragraphs are' ) + ' over 150 words. Split them up.' )
			: check( 'paragraphs', 'good', 'Paragraph length: none over 150 words.' ) );

		// Longest run of text with no subheading.
		var run = 0, longest = 0;
		bl.forEach( function ( b ) {
			if ( b.kind === 'h' ) { run = 0; return; }
			run += words( b.text ).length;
			longest = Math.max( longest, run );
		} );
		if ( total > 300 ) {
			result.readability.push( longest > 300
				? check( 'subheadings', 'fix', 'A stretch of ' + longest + ' words has no subheading. Add one every 300 words or so.' )
				: check( 'subheadings', 'good', 'Subheadings: the text is broken up well.' ) );
		}

		var passive = sents.filter( function ( s ) { return PASSIVE_RE.test( s ); } ).length;
		var passivePct = Math.round( 100 * passive / Math.max( 1, sents.length ) );
		result.readability.push( passivePct <= 10
			? check( 'passive', 'good', 'Passive voice: ' + passivePct + '% of sentences.' )
			: check( 'passive', passivePct <= 15 ? 'ok' : 'fix', 'Passive voice: ' + passivePct + '% of sentences. Aim for 10% or fewer.' ) );

		// ── Focus phrase ───────────────────────────────────────────────────
		var focus = String( input.focus || '' ).trim();
		if ( focus ) {
			var first = paras.length ? paras[ 0 ].text : '';
			var inHeads = heads.some( function ( h ) { return contains( h.text, focus ); } );
			result.focus.push( contains( input.title, focus )
				? check( 'f-title', 'good', 'The title contains the focus phrase.' )
				: check( 'f-title', 'fix', 'Put the focus phrase in the title.' ) );
			result.focus.push( contains( first, focus )
				? check( 'f-intro', 'good', 'The first paragraph contains the focus phrase.' )
				: check( 'f-intro', 'fix', 'Use the focus phrase in the first paragraph.' ) );
			result.focus.push( inHeads
				? check( 'f-heads', 'good', 'A subheading contains the focus phrase.' )
				: check( 'f-heads', 'ok', 'Use the focus phrase in at least one subheading.' ) );
			result.focus.push( contains( input.description, focus )
				? check( 'f-desc', 'good', 'The meta description contains the focus phrase.' )
				: check( 'f-desc', 'ok', 'Use the focus phrase in the meta description.' ) );
			result.focus.push( contains( String( input.slug || '' ).replace( /-/g, ' ' ), focus )
				? check( 'f-slug', 'good', 'The URL contains the focus phrase.' )
				: check( 'f-slug', 'ok', 'Use the focus phrase in the URL.' ) );
			var hits = ( ( ' ' + norm( body ) + ' ' ).split( ' ' + norm( focus ) + ' ' ).length - 1 );
			var density = Math.round( 1000 * hits * words( focus ).length / total ) / 10;
			result.focus.push( density >= 0.5 && density <= 3
				? check( 'f-density', 'good', 'The focus phrase appears ' + hits + ' time' + ( hits === 1 ? '' : 's' ) + ' (' + density + '%).' )
				: density > 3
					? check( 'f-density', 'fix', 'The focus phrase appears ' + hits + ' times (' + density + '%). That reads as stuffing; aim for 3% or less.' )
					: check( 'f-density', 'ok', 'The focus phrase appears ' + hits + ' time' + ( hits === 1 ? '' : 's' ) + ' (' + density + '%). Use it a little more.' ) );
		}

		// ── Answer engines ─────────────────────────────────────────────────
		var firstWords = paras.length ? words( paras[ 0 ].text ).length : 0;
		result.answers.push( firstWords >= 15 && firstWords <= 60
			? check( 'a-first', 'good', 'Opens with a short, direct paragraph that an AI assistant can quote.' )
			: check( 'a-first', 'ok', firstWords > 60
				? 'The first paragraph is ' + firstWords + ' words. Open with a direct 1-2 sentence answer (under 60 words), then the detail.'
				: 'Open with a direct 1-2 sentence answer to the page\'s main question.' ) );

		if ( input.answerCheck ) {
			var ap = answerPosition( input.html, input.title, input.fillerPatterns );
			if ( ap ) {
				if ( ! ap.found ) {
					result.answers.push( check( 'a-position', 'fix', 'No paragraph, list or table reads as a direct answer to the title. Open with one or two sentences that answer it, using the title\'s words.' ) );
				} else if ( ap.flagged ) {
					result.answers.push( check( 'a-position', 'fix', 'The answer ("' + ap.excerpt + '") starts after ' + ap.before + ' words (' + ap.pct + '% of the page)' + ( ap.filler ? ', behind ' + ap.filler + ' stock opener' + ( ap.filler === 1 ? '' : 's' ) : '' ) + '. Move it to the top and put background after it.' ) );
				} else if ( ap.before > AP.good ) {
					result.answers.push( check( 'a-position', 'ok', 'The answer starts after ' + ap.before + ' words. Under ' + AP.good + ' keeps it on the first screen.' ) );
				} else {
					result.answers.push( check( 'a-position', 'good', 'The answer comes first: ' + ap.before + ' words in ("' + ap.excerpt + '").' ) );
				}
			}
		}

		var questions = heads.filter( function ( h ) { return /\?\s*$/.test( h.text ); } );
		result.answers.push( questions.length
			? check( 'a-questions', 'good', questions.length + ' subheading' + ( questions.length === 1 ? ' is' : 's are' ) + ' phrased as questions people ask.' )
			: check( 'a-questions', 'ok', 'Phrase some subheadings as the questions people ask. Assistants match those to their prompts.' ) );

		// Each question heading must be answered by the paragraph straight after it.
		var unanswered = 0;
		bl.forEach( function ( b, i ) {
			if ( b.kind === 'h' && /\?\s*$/.test( b.text ) ) {
				var next = bl[ i + 1 ];
				if ( ! next || next.kind !== 'p' || /:\s*$/.test( next.text ) ) {
					unanswered++;
				}
			}
		} );
		if ( questions.length ) {
			result.answers.push( unanswered
				? check( 'a-answered', 'fix', unanswered + ' question heading' + ( unanswered === 1 ? ' is' : 's are' ) + ' not followed by a paragraph that answers it. Start each answer with a sentence, before any list.' )
				: check( 'a-answered', 'good', 'Every question heading is answered by the paragraph under it.' ) );
		}

		var dangling = paras.filter( function ( p ) { return DANGLING_RE.test( p.text ); } ).length;
		result.answers.push( dangling
			? check( 'a-standalone', dangling > 2 ? 'fix' : 'ok', dangling + ' paragraph' + ( dangling === 1 ? ' starts' : 's start' ) + ' with "this", "it" or "they". Assistants quote passages on their own, so name the subject instead.' )
			: check( 'a-standalone', 'good', 'Paragraphs make sense quoted on their own.' ) );

		return result;
	}

	var api = { analyze: analyze, answerPosition: answerPosition, _syllables: syllables, _blocks: blocks };
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	} else {
		root.twtAeoWriting = api;
	}
} )( typeof window !== 'undefined' ? window : this );
