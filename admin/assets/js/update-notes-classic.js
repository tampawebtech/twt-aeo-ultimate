/**
 * Update notes meta box: extra rows, a character counter and warnings. The
 * box works without this file; the server checks everything again.
 */
( function ( cfg, matcher ) {
	'use strict';

	var box = document.getElementById( 'twtaeo-un-box' );
	if ( ! box || ! cfg ) {
		return;
	}
	var t = cfg.i18n;

	function fill( text, value ) {
		return text.replace( '%s', value );
	}

	function update( row ) {
		var note = row.querySelector( '[data-twtaeo-un-note]' );
		var old = row.querySelector( '[data-twtaeo-un-old]' );
		var out = row.querySelector( '[data-twtaeo-un-warn]' );
		var items = [];
		out.textContent = '';
		if ( note.value ) {
			items.push( Array.from( note.value ).length + ' / ' + cfg.maxNote );
		}
		old.value.split( '\n' ).map( function ( s ) {
			return s.trim();
		} ).filter( Boolean ).forEach( function ( phrase ) {
			var why = matcher.problem( phrase );
			if ( why ) {
				items.push( fill( why === 'number' ? t.number : t.badPhrase, phrase ) );
				return;
			}
			if ( matcher.isShort( phrase ) ) {
				items.push( fill( t.short, phrase ) );
			}
			if ( matcher.contains( phrase, note.value ) ) {
				items.push( fill( t.inNote, phrase ) );
			}
		} );
		items.forEach( function ( text ) {
			var p = document.createElement( 'p' );
			p.className = 'description';
			p.textContent = text;
			out.appendChild( p );
		} );
	}

	box.addEventListener( 'input', function ( event ) {
		var row = event.target.closest( '[data-twtaeo-un-row]' );
		if ( row ) {
			update( row );
		}
	} );

	/* Another empty form, copied from the first. */
	var more = box.querySelector( '.twtaeo-un__more' );
	var area = box.querySelector( '.twtaeo-un__new' );
	var blank = area.firstElementChild.cloneNode( true );
	var count = 1;
	more.hidden = false;
	more.querySelector( 'button' ).addEventListener( 'click', function () {
		var row = blank.cloneNode( true );
		var key = 'new' + count++;
		row.setAttribute( 'data-twtaeo-un-row', key );
		row.querySelectorAll( '[name],[id],[for]' ).forEach( function ( node ) {
			[ 'name', 'id', 'for' ].forEach( function ( attr ) {
				if ( node.hasAttribute( attr ) ) {
					node.setAttribute( attr, node.getAttribute( attr ).replace( 'new0', key ) );
				}
			} );
		} );
		area.appendChild( row );
		row.querySelector( '[data-twtaeo-un-note]' ).focus();
	} );

	box.addEventListener( 'click', function ( event ) {
		var id = event.target.getAttribute( 'data-twtaeo-un-ignore' );
		if ( ! id ) {
			return;
		}
		var body = new window.FormData();
		body.append( 'action', 'twtaeo_stale_ignore' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'id', id );
		window.fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} ).then( function ( r ) {
			if ( r && r.success ) {
				box.querySelector( '[data-twtaeo-un-match="' + id + '"]' ).remove();
			}
		} ).catch( function () {} );
	} );

	if ( cfg.open ) {
		var wrap = document.getElementById( 'twt-aeo-update-notes' );
		if ( wrap ) {
			wrap.classList.remove( 'closed' );
			wrap.scrollIntoView( { block: 'start' } );
		}
	}
}( window.twtaeoUpdateNotesData, window.twtaeoStaleMatcher ) );
