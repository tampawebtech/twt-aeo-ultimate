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

	/**
	 * @param {Object} input { html, title, slug, description, focus }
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

	var api = { analyze: analyze, _syllables: syllables, _blocks: blocks };
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	} else {
		root.twtAeoWriting = api;
	}
} )( typeof window !== 'undefined' ? window : this );
