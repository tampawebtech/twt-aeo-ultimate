/**
 * SEO titles and descriptions on the AEO Dashboard: counts characters and saves
 * each row through the same REST route the page editor's panel uses. Also the
 * bulk AI writer: ticked pages get drafts to check, and "all missing on the
 * site" fills and saves empty fields only.
 */
( function ( wp, cfg ) {
	'use strict';

	if ( ! wp || ! wp.apiFetch || ! cfg ) {
		return;
	}

	var i18n = cfg.i18n;
	var bulk = null;
	var rows = Array.from( document.querySelectorAll( '.twtaeo-seof__row' ) ).map( setup );

	function setup( row ) {
		var inputs = Array.from( row.querySelectorAll( '[data-field]' ) );
		var saveBtn = row.querySelector( '[data-save]' );
		var status = row.querySelector( '[data-status]' );
		var saved = {};
		var busy = false;

		function changed() {
			return inputs.filter( function ( input ) {
				return input.value !== saved[ input.dataset.field ];
			} );
		}

		function say( text, error ) {
			status.textContent = text;
			status.classList.toggle( 'is-error', !! error );
		}

		function sync() {
			inputs.forEach( function ( input ) {
				input.parentNode.querySelector( '[data-count]' ).textContent = i18n.count
					.replace( '%1$d', Array.from( input.value ).length )
					.replace( '%2$d', input.dataset.target );
			} );
			saveBtn.disabled = busy || ! changed().length;
			onChange();
		}

		function saveOne( input ) {
			var sent = input.value;
			return wp.apiFetch( {
				path: cfg.path,
				method: 'POST',
				data: { post_id: Number( row.dataset.postId ), field: input.dataset.field, value: sent }
			} ).then( function ( data ) {
				var field = ( data.fields || [] ).filter( function ( f ) { return f.id === input.dataset.field; } )[ 0 ];
				var stored = field && 'inherited' !== field.state ? field.value : '';
				// Show it as stored, unless more was typed while it was saving.
				if ( input.value === sent ) {
					input.value = stored;
				}
				saved[ input.dataset.field ] = stored;
				input.classList.remove( 'is-draft' );
				var warn = input.parentNode.querySelector( '[data-warn]' );
				if ( warn ) {
					warn.remove();
				}
			} );
		}

		function save() {
			if ( busy || ! changed().length ) {
				return Promise.resolve( ! busy );
			}
			busy = true;
			say( i18n.saving );
			sync();
			return changed().reduce( function ( chain, input ) {
				return chain.then( function () { return saveOne( input ); } );
			}, Promise.resolve() ).then( function () {
				busy = false;
				say( changed().length ? i18n.unsaved : i18n.saved );
				sync();
				return true;
			} ).catch( function ( err ) {
				busy = false;
				say( ( err && err.message ) || i18n.failed, true );
				sync();
				return false;
			} );
		}

		function find( field ) {
			return inputs.filter( function ( input ) { return input.dataset.field === field; } )[ 0 ];
		}

		inputs.forEach( function ( input ) {
			// The markup's value, not one the browser restored on reload.
			saved[ input.dataset.field ] = input.defaultValue;
			input.addEventListener( 'input', function () {
				if ( ! busy ) {
					say( changed().length ? i18n.unsaved : '' );
				}
				sync();
			} );
			input.addEventListener( 'keydown', function ( e ) {
				if ( 'Enter' === e.key && 'INPUT' === input.tagName && ! e.isComposing ) {
					save();
				}
			} );
		} );
		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', save );
			sync();
		}
		return {
			id: Number( row.dataset.postId ),
			pick: row.querySelector( '[data-pick]' ),
			changed: changed,
			save: save,
			value: function ( field ) {
				var input = find( field );
				return input ? input.value : null;
			},
			// Put AI text in a box unless someone typed there while it was written.
			draft: function ( field, was, text ) {
				var input = find( field );
				if ( ! input || input.value !== was ) {
					return false;
				}
				input.value = text;
				input.classList.toggle( 'is-draft', text !== saved[ field ] );
				say( changed().length ? i18n.draft : i18n.saved );
				sync();
				return true;
			},
			// The site run stored this: show it, keeping anything being typed.
			stored: function ( field, text ) {
				var input = find( field );
				if ( ! input ) {
					return;
				}
				if ( input.value === saved[ field ] ) {
					input.value = text;
				}
				saved[ field ] = text;
				say( changed().length ? i18n.unsaved : i18n.saved );
				sync();
			}
		};
	}

	function onChange() {
		if ( bulk ) {
			bulk.refresh();
		}
	}

	function setupBulk( box ) {
		// Problems with one page: carry on with the next. Anything else (bad
		// key, no credits, unknown model) would fail on every page, so stop.
		var SKIP = [ 'no_post', 'twtaeo_no_post', 'twtaeo_unsaved', 'twtaeo_forbidden', 'empty', 'empty_result', 'thin_content' ];
		var NETWORK = [ 'http_request_failed', 'fetch_error', 'offline_error' ];
		var get = function ( name ) { return box.querySelector( '[data-bulk-' + name + ']' ); };
		var status = get( 'status' );
		var confirmBox = get( 'confirm' );
		var running = false;
		var saving = false;
		var stop = false;
		var pending = null;

		function say( text, error ) {
			status.textContent = text;
			status.classList.toggle( 'is-error', !! error );
		}

		function refresh() {
			var locked = running || saving;
			get( 'ticked' ).disabled = locked;
			get( 'site' ).disabled = locked;
			get( 'save' ).disabled = locked || ! rows.some( function ( r ) { return r.changed().length; } );
			get( 'stop' ).hidden = ! running;
		}

		function fill( text, a, b ) {
			return text.replace( '%1$d', a ).replace( '%2$d', b ).replace( '%d', a );
		}

		function fields() {
			return Array.from( box.querySelectorAll( '[data-bulk-field]' ) )
				.filter( function ( c ) { return c.checked; } )
				.map( function ( c ) { return c.dataset.bulkField; } );
		}

		function ask( jobs, draft ) {
			var pages = {};
			jobs.forEach( function ( job ) { pages[ job.id ] = 1; } );
			pending = { jobs: jobs, draft: draft };
			say( '' );
			get( 'ask' ).textContent = fill( draft ? i18n.askDraft : i18n.askSite, jobs.length, Object.keys( pages ).length );
			confirmBox.hidden = false;
			get( 'go' ).focus();
		}

		function closeAsk() {
			pending = null;
			confirmBox.hidden = true;
		}

		function rowFor( id ) {
			return rows.filter( function ( r ) { return r.id === id; } )[ 0 ];
		}

		function run( jobs, draft ) {
			var next = 0, done = 0, written = 0, skipped = 0, netFails = 0, fatal = '';
			running = true;
			stop = false;
			refresh();

			function one( job ) {
				var row = rowFor( job.id );
				var was = row ? row.value( job.field ) : '';
				return wp.apiFetch( {
					path: cfg.generate,
					method: 'POST',
					data: draft
						? { post_id: job.id, field: job.field, draft: true }
						: { post_id: job.id, field: job.field, only_missing: true }
				} ).then( function ( data ) {
					netFails = 0;
					if ( data.skipped ) {
						skipped++;
					} else if ( draft ) {
						if ( row && row.draft( job.field, was, data.draft ) ) {
							written++;
						} else {
							skipped++;
						}
					} else {
						written++;
						var field = ( data.fields || [] ).filter( function ( f ) { return f.id === job.field; } )[ 0 ];
						if ( row && field ) {
							row.stored( job.field, field.value );
						}
					}
				} ).catch( function ( err ) {
					var code = err && err.code;
					if ( SKIP.indexOf( code ) !== -1 ) {
						skipped++;
					} else if ( NETWORK.indexOf( code ) !== -1 && ++netFails < 4 ) {
						skipped++;
					} else {
						fatal = fatal || ( err && err.message ) || i18n.failed;
					}
				} ).then( function () {
					done++;
					if ( ! stop && ! fatal ) {
						say( fill( i18n.writing, done, jobs.length ) );
					}
				} );
			}

			function worker() {
				if ( stop || fatal || next >= jobs.length ) {
					return Promise.resolve();
				}
				return one( jobs[ next++ ] ).then( worker );
			}

			say( fill( i18n.writing, 0, jobs.length ) );
			// Two at a time: quicker than one, and gentle on rate limits.
			Promise.all( [ worker(), worker() ] ).then( function () {
				running = false;
				refresh();
				var parts = [];
				if ( fatal ) {
					parts.push( i18n.halted.replace( '%s', function () { return fatal.replace( /[.\s]+$/, '' ) + '.'; } ) );
				} else if ( stop ) {
					parts.push( i18n.stopped );
				}
				if ( written || ! parts.length ) {
					parts.push( fill( draft && written ? i18n.doneDraft : i18n.doneSite, written ) );
				}
				if ( skipped ) {
					parts.push( fill( i18n.skipped, skipped ) );
				}
				say( parts.join( ' ' ), !! fatal );
			} );
		}

		get( 'all' ).addEventListener( 'change', function ( e ) {
			rows.forEach( function ( r ) {
				if ( r.pick ) {
					r.pick.checked = e.target.checked;
				}
			} );
		} );

		get( 'ticked' ).addEventListener( 'click', function () {
			closeAsk();
			var picked = rows.filter( function ( r ) { return r.pick && r.pick.checked; } );
			var chosen = fields();
			var jobs = [];
			if ( ! picked.length || ! chosen.length ) {
				say( picked.length ? i18n.pickFields : i18n.pickPages, true );
				return;
			}
			picked.forEach( function ( r ) {
				chosen.forEach( function ( field ) {
					var value = r.value( field );
					if ( null !== value && ( '' === value.trim() || get( 'rewrite' ).checked ) ) {
						jobs.push( { id: r.id, field: field } );
					}
				} );
			} );
			if ( ! jobs.length ) {
				say( i18n.allFilled );
				return;
			}
			ask( jobs, true );
		} );

		get( 'site' ).addEventListener( 'click', function () {
			closeAsk();
			var chosen = fields();
			if ( ! chosen.length ) {
				say( i18n.pickFields, true );
				return;
			}
			say( i18n.looking );
			saving = true;
			refresh();
			wp.apiFetch( { path: cfg.missing, method: 'POST' } ).then( function ( data ) {
				var jobs = [];
				data.pages.forEach( function ( page ) {
					page.fields.forEach( function ( field ) {
						if ( chosen.indexOf( field ) !== -1 ) {
							jobs.push( { id: page.id, field: field } );
						}
					} );
				} );
				if ( jobs.length ) {
					ask( jobs, false );
				} else {
					say( i18n.noneLeft );
				}
			} ).catch( function ( err ) {
				say( ( err && err.message ) || i18n.failed, true );
			} ).then( function () {
				saving = false;
				refresh();
			} );
		} );

		get( 'go' ).addEventListener( 'click', function () {
			var job = pending;
			closeAsk();
			if ( job && ! running ) {
				run( job.jobs, job.draft );
			}
		} );
		get( 'cancel' ).addEventListener( 'click', closeAsk );
		get( 'stop' ).addEventListener( 'click', function () {
			stop = true;
			say( i18n.stopping );
		} );

		get( 'save' ).addEventListener( 'click', function () {
			var ok = true;
			saving = true;
			refresh();
			say( i18n.saving );
			rows.reduce( function ( chain, r ) {
				return chain.then( function () { return r.save(); } ).then( function ( saved ) { ok = ok && saved; } );
			}, Promise.resolve() ).then( function () {
				saving = false;
				refresh();
				say( ok ? i18n.savedAll : i18n.someFailed, ! ok );
			} );
		} );

		return { refresh: refresh, running: function () { return running; } };
	}

	var bulkBox = document.querySelector( '[data-bulk]' );
	if ( bulkBox ) {
		bulk = setupBulk( bulkBox );
		bulk.refresh();
	}

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( ( bulk && bulk.running() ) || rows.some( function ( r ) { return r.changed().length; } ) ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );
} )( window.wp, window.twtAeoSeoFields );
