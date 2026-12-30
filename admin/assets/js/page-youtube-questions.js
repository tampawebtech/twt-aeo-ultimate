/**
 * YouTube Questions: Run now with its progress, and the buttons on each
 * question. While the page is open it moves a run along without cron.
 */
( function ( cfg ) {
	'use strict';

	function post( data ) {
		var body = new window.FormData();
		data.nonce = cfg.nonce;
		Object.keys( data ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return window.fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
			return r.json();
		} ).then( function ( r ) {
			if ( ! r || ! r.success ) {
				throw new Error( ( r && r.data && r.data.message ) || cfg.failed );
			}
			return r.data;
		}, function () {
			throw new Error( cfg.failed );
		} );
	}

	document.addEventListener( 'submit', function ( event ) {
		var button = event.submitter;
		if ( button && button.dataset.confirm && ! window.confirm( button.dataset.confirm ) ) {
			event.preventDefault();
		}
	} );

	// Add negative keyword: the field opens under the buttons, and Enter adds it.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-yt-negative]' );
		if ( ! button ) {
			return;
		}
		var box = document.getElementById( button.getAttribute( 'aria-controls' ) );
		box.hidden = ! box.hidden;
		button.setAttribute( 'aria-expanded', box.hidden ? 'false' : 'true' );
		if ( ! box.hidden ) {
			box.querySelector( 'input' ).focus();
		}
	} );
	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Enter' && ! event.isComposing && event.target.matches( 'input[data-negative]' ) ) {
			event.preventDefault();
			event.target.closest( '.twtaeo-yt__negative' ).querySelector( '[data-do]' ).click();
		}
	} );

	// Copy the prompt. execCommand also works on admin screens without HTTPS.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-yt-copy-prompt]' );
		if ( button ) {
			button.closest( '.twtaeo-yt__prompt' ).querySelector( 'textarea' ).select();
			if ( document.execCommand( 'copy' ) ) {
				button.textContent = button.dataset.done;
			}
		}
	} );

	// Buttons on a question.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.twtaeo-yt__card [data-do]' );
		if ( ! button ) {
			return;
		}
		var card = button.closest( '.twtaeo-yt__card' );
		var note = card.querySelector( '[data-note]' );
		var action = button.dataset.do;
		var field = function ( name ) {
			return card.querySelector( '[data-' + name + ']' );
		};
		var data = { action: 'twtaeo_yt_act', do: action, id: card.dataset.id };
		if ( button.dataset.wording ) {
			data.wording = button.dataset.wording;
		}
		if ( action === 'draft' || action === 'prompt' ) {
			data.text = field( 'facts' ).value;
		} else if ( action === 'watch' ) {
			data.text = field( 'transcript' ).value;
		} else if ( action === 'check' || action === 'save' ) {
			data.text = field( 'answer' ).value;
		} else if ( action === 'negative' ) {
			data.text = field( 'negative' ).value;
		}
		if ( ( action === 'check' || action === 'save' ) && field( 'facts' ) ) {
			data.facts = field( 'facts' ).value;
		}
		if ( action === 'save' ) {
			data.approved = field( 'approved' ).checked ? 1 : '';
			data.confirmed = field( 'confirmed' ) && field( 'confirmed' ).checked ? 1 : '';
		}
		var buttons = card.querySelectorAll( 'button:not(:disabled)' );
		buttons.forEach( function ( b ) {
			b.disabled = true;
		} );
		note.classList.remove( 'is-error' );
		note.textContent = cfg.working;

		post( data ).then( function ( r ) {
			if ( r.go ) { // The result is on the questions, further down or in another list.
				window.location.href = r.go;
				return;
			}
			Object.keys( r.counts || {} ).forEach( function ( view ) {
				var number = document.querySelector( '[data-yt-count="' + view + '"]' );
				if ( number ) {
					number.textContent = '(' + r.counts[ view ] + ')';
				}
			} );
			if ( r.removed ) { // A negative keyword: this question goes, and others with the word.
				var done = document.createElement( 'div' );
				done.className = 'notice notice-success inline';
				done.setAttribute( 'role', 'status' );
				done.tabIndex = -1;
				done.appendChild( document.createElement( 'p' ) ).textContent = r.note;
				card.before( done );
				document.querySelectorAll( '.twtaeo-yt__card[data-id]' ).forEach( function ( other ) {
					if ( r.removed.indexOf( other.dataset.id ) > -1 ) {
						other.remove();
					}
				} );
				done.focus();
				return;
			}
			if ( ! r.error && ( action === 'skip' || action === 'dismiss' || action === 'restore' ) ) {
				card.remove();
				return;
			}
			var holder = document.createElement( 'div' );
			holder.innerHTML = r.html; // Built and escaped on the server.
			var fresh = holder.firstElementChild;
			if ( ! fresh ) {
				card.remove();
				return;
			}
			card.replaceWith( fresh );
			var line = fresh.querySelector( '[data-note]' );
			line.textContent = r.note;
			line.classList.toggle( 'is-error', r.error );
		} ).catch( function ( e ) {
			buttons.forEach( function ( b ) {
				b.disabled = false;
			} );
			note.textContent = e.message;
			note.classList.add( 'is-error' );
		} );
	} );

	// Settings: the help panel, Copy, Test key and search ideas.
	function form( name ) {
		return document.querySelector( '[name="twtaeo_yt_settings[' + name + ']"]' );
	}
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.twtaeo-yt__help, [data-yt-copy], [data-yt-test], [data-yt-suggest]' );
		if ( ! button ) {
			return;
		}
		if ( button.classList.contains( 'twtaeo-yt__help' ) ) {
			var box = document.getElementById( 'twtaeo-yt-help' );
			box.hidden = ! box.hidden;
			button.setAttribute( 'aria-expanded', box.hidden ? 'false' : 'true' );
			return;
		}
		if ( button.hasAttribute( 'data-yt-copy' ) ) {
			var ip = document.querySelector( '[data-yt-ip]' );
			var range = document.createRange();
			range.selectNodeContents( ip );
			window.getSelection().removeAllRanges();
			window.getSelection().addRange( range );
			if ( document.execCommand( 'copy' ) ) { // Also works on admin screens without HTTPS.
				button.textContent = button.dataset.done;
			}
			return;
		}
		var test = button.hasAttribute( 'data-yt-test' );
		var line = document.querySelector( test ? '[data-yt-test-note]' : '[data-yt-suggest-note]' );
		var data = { action: test ? 'twtaeo_yt_test' : 'twtaeo_yt_suggest' };
		if ( test ) {
			data.key = form( 'key' ) ? form( 'key' ).value.trim() : '';
			data.accept = form( 'accept' ) && form( 'accept' ).checked ? 1 : '';
		}
		button.disabled = true;
		line.className = '';
		line.textContent = cfg.working;
		post( data ).then( function ( r ) {
			line.className = 'is-ok';
			line.textContent = r.message;
			if ( ! test ) {
				var area = form( 'keywords' );
				var have = area.value.split( '\n' ).map( function ( k ) {
					return k.trim();
				} ).filter( Boolean );
				var lower = have.map( function ( k ) {
					return k.toLowerCase();
				} );
				r.keywords.forEach( function ( k ) {
					if ( have.length < r.max && lower.indexOf( k.toLowerCase() ) < 0 ) {
						have.push( k );
					}
				} );
				area.value = have.join( '\n' );
			}
		} ).catch( function ( e ) {
			line.className = 'is-error';
			line.textContent = e.message;
		} ).then( function () {
			button.disabled = false;
		} );
	} );

	// The run.
	var run = document.getElementById( 'twtaeo-yt-run' );
	if ( ! run ) {
		return;
	}
	var text = run.querySelector( '[data-text]' );
	var bar = run.querySelector( '.twtaeo-yt__bar' );
	var misses = 0;

	function show( data ) {
		misses = 0;
		text.textContent = data.text;
		bar.hidden = ! data.running;
		bar.firstElementChild.style.width = data.percent + '%';
		if ( data.running ) {
			window.setTimeout( step, 1000 );
		} else {
			window.location.reload();
		}
	}

	function step() {
		post( { action: 'twtaeo_yt_run' } ).then( show ).catch( function ( e ) {
			// The run goes on in the background either way.
			if ( ++misses < 5 ) {
				window.setTimeout( step, 8000 );
			} else {
				text.textContent = e.message;
			}
		} );
	}

	run.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-run]' );
		if ( ! button ) {
			return;
		}
		button.disabled = true;
		post( { action: 'twtaeo_yt_run', do: button.dataset.run } ).then( show ).catch( function ( e ) {
			button.disabled = false;
			text.textContent = e.message;
		} );
	} );

	if ( run.dataset.running === '1' ) {
		step();
	}
}( window.twtaeoYouTube ) );
