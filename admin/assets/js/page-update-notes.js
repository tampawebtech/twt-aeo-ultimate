/**
 * Stale claims report: Ignore buttons, Scan now and its progress. While the
 * page is open it moves the scan along itself, without waiting for cron.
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
				throw new Error( cfg.failed );
			}
			return r.data;
		} );
	}

	// "Which price is correct?", and taking the answer back.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-price-pick], [data-price-undo]' );
		if ( ! button ) {
			return;
		}
		var data = { action: 'twtaeo_stale_price' };
		if ( button.hasAttribute( 'data-price-undo' ) ) {
			data.id = button.dataset.priceUndo;
			data.undo = 1;
		} else {
			data.id = button.closest( '[data-price]' ).dataset.price;
			data.pick = button.dataset.pricePick;
		}
		button.disabled = true;
		post( data ).then( function () {
			window.location.reload();
		} ).catch( function ( e ) {
			button.disabled = false;
			window.alert( e.message );
		} );
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-ignore]' );
		if ( ! button ) {
			return;
		}
		var row = button.closest( 'tr' );
		button.disabled = true;
		post( { action: 'twtaeo_stale_ignore', id: row.dataset.id, undo: button.dataset.ignore === '1' ? '' : 1 } ).then( function () {
			window.location.reload(); // Rows of one page share a title cell, and the counts change.
		} ).catch( function ( e ) {
			button.disabled = false;
			window.alert( e.message );
		} );
	} );

	var scan = document.getElementById( 'twtaeo-stale-scan' );
	if ( ! scan ) {
		return;
	}
	var button = scan.querySelector( 'button' );
	var text = scan.querySelector( '[data-text]' );
	var bar = scan.querySelector( '.twtaeo-stale__bar' );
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
		post( { action: 'twtaeo_stale_scan' } ).then( show ).catch( function ( e ) {
			// The scan goes on in the background either way.
			if ( ++misses < 3 ) {
				window.setTimeout( step, 5000 );
			} else {
				text.textContent = e.message;
			}
		} );
	}

	button.addEventListener( 'click', function () {
		button.disabled = true;
		post( { action: 'twtaeo_stale_scan', start: 1 } ).then( show ).catch( function ( e ) {
			button.disabled = false;
			text.textContent = e.message;
		} );
	} );

	if ( scan.dataset.running === '1' ) {
		step();
	}
}( window.twtaeoStalePage ) );
