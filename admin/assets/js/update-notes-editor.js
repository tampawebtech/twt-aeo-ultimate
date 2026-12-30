/**
 * Update notes in the block editor: the document panel and the block.
 *
 * Notes live in the editor's own meta and are saved with the post. The live
 * warnings run here, in the browser, against what is being typed; matches on
 * other pages come from the server after each save.
 */
( function ( wp, cfg, matcher ) {
	'use strict';

	if ( ! wp || ! cfg || ! matcher || ! wp.element || ! wp.data ) {
		return;
	}

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useSelect = wp.data.useSelect;
	var C = wp.components;
	var t = cfg.i18n;
	var PANEL = 'twt-aeo-update-notes';
	var texts = new WeakMap(); // Block object => its normalized text.

	function fill( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return text.replace( /%(?:(\d)\$)?s/g, function ( all, n ) {
			return args[ n ? n - 1 : 0 ];
		} );
	}

	function lines( text ) {
		return String( text || '' ).split( '\n' ).map( function ( s ) {
			return s.trim();
		} ).filter( Boolean );
	}

	function formatDate( date ) {
		return wp.date.gmdateI18n( cfg.dateFormat, date + 'T12:00:00Z' );
	}

	function newId() {
		var chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
		var bytes = window.crypto.getRandomValues( new Uint8Array( 12 ) );
		return Array.from( bytes, function ( b ) {
			return chars.charAt( b % chars.length );
		} ).join( '' );
	}

	function editor() {
		return wp.data.select( 'core/editor' );
	}

	function getMeta() {
		var meta = editor().getEditedPostAttribute( 'meta' ) || {};
		var old = meta[ cfg.metaOld ];
		return {
			notes: Array.isArray( meta[ cfg.meta ] ) ? meta[ cfg.meta ] : [],
			// PHP sends an empty map as [].
			old: old && ! Array.isArray( old ) ? old : {}
		};
	}

	function setMeta( notes, old ) {
		var meta = {};
		meta[ cfg.meta ] = notes.slice().sort( function ( a, b ) {
			return ( b.date + ( b.time || '99' ) ).localeCompare( a.date + ( a.time || '99' ) );
		} );
		meta[ cfg.metaOld ] = old;
		wp.data.dispatch( 'core/editor' ).editPost( { meta: meta } );
	}

	/** Why an entry cannot be added, or ''. */
	function problem( entry, phrases, isNew ) {
		if ( ! entry.note.trim() ) {
			return t.needNote;
		}
		if ( ! /^\d{4}-\d\d-\d\d$/.test( entry.date ) || entry.date > cfg.today ) {
			return t.needDate;
		}
		if ( isNew && getMeta().notes.length >= cfg.maxEntries ) {
			return t.full;
		}
		if ( phrases.length > cfg.maxPhrases ) {
			return t.tooMany;
		}
		for ( var i = 0; i < phrases.length; i++ ) {
			var p = matcher.problem( phrases[ i ] );
			if ( p ) {
				return fill( p === 'number' ? t.number : t.badPhrase, phrases[ i ] );
			}
		}
		return '';
	}

	function saveEntry( entry, phrases, id ) {
		var meta = getMeta();
		var old = Object.assign( {}, meta.old );
		var notes;
		if ( id ) {
			notes = meta.notes.map( function ( e ) {
				return e.id === id ? Object.assign( {}, e, { date: entry.date, note: entry.note.trim() } ) : e;
			} );
		} else {
			id = newId();
			notes = [ { id: id, date: entry.date, note: entry.note.trim() } ].concat( meta.notes );
		}
		delete old[ id ];
		if ( phrases.length ) {
			old[ id ] = phrases;
		}
		setMeta( notes, old );
	}

	/* ─────────────────────────── live check ─────────────────────────── */

	function blockText( block ) {
		if ( ! texts.has( block ) ) {
			var html = '';
			try {
				html = wp.blocks.getBlockContent( block );
			} catch ( e ) {}
			texts.set( block, matcher.normalize( html ) );
		}
		return texts.get( block );
	}

	function blockName( block ) {
		var type = wp.blocks.getBlockType( block.name );
		return type ? type.title : t.whereText;
	}

	/** Names of the places on this page that hold a phrase. */
	function whereIs( phrase, page ) {
		var found = [];
		if ( matcher.inText( phrase, page.title ) ) {
			found.push( t.whereTitle );
		}
		if ( matcher.inText( phrase, page.excerpt ) ) {
			found.push( t.whereExcerpt );
		}
		( function walk( blocks ) {
			blocks.forEach( function ( block ) {
				if ( ! matcher.inText( phrase, blockText( block ) ) ) {
					return;
				}
				var before = found.length;
				walk( block.innerBlocks || [] );
				if ( found.length === before ) {
					found.push( blockName( block ) ); // In this block itself.
				}
			} );
		}( page.blocks ) );
		return found.filter( function ( name, i ) {
			return found.indexOf( name ) === i;
		} );
	}

	function warningsFor( note, phrases, page ) {
		var out = [];
		phrases.forEach( function ( phrase ) {
			if ( matcher.problem( phrase ) ) {
				return; // Said when the note is added.
			}
			var shown = phrase.replace( /^"|"$/g, '' );
			if ( matcher.isShort( phrase ) ) {
				out.push( fill( t.short, shown ) );
			}
			if ( matcher.contains( phrase, note ) ) {
				out.push( fill( t.inNote, shown ) );
			}
			var where = page ? whereIs( phrase, page ) : [];
			if ( where.length ) {
				out.push( fill( t.stillHere, shown, where.join( ', ' ) ) );
			}
		} );
		return out;
	}

	/** The page as text, refreshed when the author pauses. */
	function usePage( active ) {
		var state = useState( null );
		var live = useSelect( function ( select ) {
			var ed = select( 'core/editor' );
			return {
				title: ed.getEditedPostAttribute( 'title' ),
				excerpt: ed.getEditedPostAttribute( 'excerpt' ),
				blocks: select( 'core/block-editor' ).getBlocks()
			};
		}, [] );
		useEffect( function () {
			if ( ! active ) {
				return;
			}
			var timer = window.setTimeout( function () {
				state[ 1 ]( {
					title: matcher.normalize( live.title ),
					excerpt: matcher.normalize( live.excerpt ),
					blocks: live.blocks
				} );
			}, 500 );
			return function () {
				window.clearTimeout( timer );
			};
		}, [ active, live.title, live.excerpt, live.blocks ] );
		return state[ 0 ];
	}

	/* ───────────────────────────── server ───────────────────────────── */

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
				throw new Error( t.failed );
			}
			return r.data;
		} );
	}

	/** Matches on this page and counts per note, re-read after each real save. */
	function useServer() {
		var state = useState( cfg.panel );
		var was = useRef( false );
		var saving = useSelect( function ( select ) {
			var ed = select( 'core/editor' );
			return ed.isSavingPost() && ! ed.isAutosavingPost();
		}, [] );
		useEffect( function () {
			if ( was.current && ! saving && cfg.stale ) {
				post( { action: 'twtaeo_notes_panel', post_id: cfg.postId } ).then( state[ 1 ] ).catch( function () {} );
			}
			was.current = saving;
		}, [ saving ] );
		return state;
	}

	/* ───────────────────────────── panel ────────────────────────────── */

	function Warnings( props ) {
		return props.items.length ? el( 'ul', { className: 'twtaeo-un__warnings', role: 'status' }, props.items.map( function ( text, i ) {
			return el( 'li', { key: i }, text );
		} ) ) : null;
	}

	function Panel() {
		var blank = { date: cfg.today, note: '', old: '' };
		var form = useState( blank );
		var editing = useState( '' );
		var error = useState( '' );
		var server = useServer();
		var draft = form[ 0 ];

		// Only the meta: this must not redraw on every keystroke in the page.
		var stored = useSelect( function ( select ) {
			var meta = select( 'core/editor' ).getEditedPostAttribute( 'meta' );
			return meta ? { a: meta[ cfg.meta ], b: meta[ cfg.metaOld ] } : {};
		}, [] );
		var notes = Array.isArray( stored.a ) ? stored.a : [];
		var old = stored.b && ! Array.isArray( stored.b ) ? stored.b : {};
		var phrases = lines( draft.old );
		var page = usePage( !! phrases.length || Object.keys( old ).length > 0 );

		function set( key ) {
			return function ( value ) {
				var next = Object.assign( {}, draft );
				next[ key ] = value;
				form[ 1 ]( next );
				error[ 1 ]( '' );
			};
		}

		function reset() {
			form[ 1 ]( blank );
			editing[ 1 ]( '' );
			error[ 1 ]( '' );
		}

		function submit() {
			var why = problem( draft, phrases, ! editing[ 0 ] );
			if ( why ) {
				error[ 1 ]( why );
				return;
			}
			saveEntry( draft, phrases, editing[ 0 ] );
			reset();
		}

		function ignore( id ) {
			post( { action: 'twtaeo_stale_ignore', id: id } ).then( function () {
				server[ 1 ]( Object.assign( {}, server[ 0 ], {
					matches: server[ 0 ].matches.filter( function ( m ) {
						return m.id !== id;
					} )
				} ) );
			} ).catch( function ( e ) {
				error[ 1 ]( e.message );
			} );
		}

		return el( 'div', { className: 'twtaeo-un' },
			( server[ 0 ].matches || [] ).map( function ( m ) {
				return el( 'div', { key: m.id, className: 'twtaeo-un__match' },
					el( 'p', null, m.text ),
					el( 'p', { className: 'twtaeo-un__where' }, m.where, ' ',
						el( C.Button, { variant: 'link', onClick: function () {
							ignore( m.id );
						} }, t.ignore )
					)
				);
			} ),
			el( 'p', { className: 'twtaeo-un__intro' }, t.intro ),
			el( C.TextControl, { label: t.date, type: 'date', max: cfg.today, value: draft.date, onChange: set( 'date' ), __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
			el( C.TextControl, { label: t.note, value: draft.note, maxLength: cfg.maxNote, onChange: set( 'note' ), help: Array.from( draft.note ).length + ' / ' + cfg.maxNote, __nextHasNoMarginBottom: true, __next40pxDefaultSize: true } ),
			el( 'details', { className: 'twtaeo-un__old', key: 'old' + editing[ 0 ], open: !! editing[ 0 ] && !! draft.old || undefined },
				el( 'summary', null, t.old ),
				el( C.TextareaControl, { label: t.old, hideLabelFromVision: true, rows: 3, value: draft.old, onChange: set( 'old' ), help: t.oldHelp + ' ' + t.oldFormat, __nextHasNoMarginBottom: true } )
			),
			el( Warnings, { items: warningsFor( draft.note, phrases, page ) } ),
			error[ 0 ] ? el( 'p', { className: 'twtaeo-un__error', role: 'alert' }, error[ 0 ] ) : null,
			el( 'div', { className: 'twtaeo-un__actions' },
				el( C.Button, { variant: 'secondary', onClick: submit }, editing[ 0 ] ? t.save : t.add ),
				editing[ 0 ] ? el( C.Button, { variant: 'tertiary', onClick: reset }, t.cancel ) : null
			),
			draft.note.trim() && ! editing[ 0 ] ? el( 'p', { className: 'twtaeo-un__where' }, t.notAdded ) : null,
			notes.length ? el( 'ul', { className: 'twtaeo-un__list' }, notes.map( function ( e ) {
				var mine = Array.isArray( old[ e.id ] ) ? old[ e.id ] : [];
				return el( 'li', { key: e.id },
					el( 'strong', null, formatDate( e.date ) ), ' ', e.note,
					server[ 0 ].counts && server[ 0 ].counts[ e.id ] ? el( 'span', { className: 'twtaeo-un__count' }, server[ 0 ].counts[ e.id ] ) : null,
					e.created ? null : el( 'span', { className: 'twtaeo-un__where' }, ' ' + t.pending ),
					el( Warnings, { items: editing[ 0 ] === e.id ? [] : warningsFor( e.note, mine, page ).filter( function ( w ) {
						return ! mine.some( function ( p ) {
							return w === fill( t.short, p ); // Said once, while typing.
						} );
					} ) } ),
					el( 'div', { className: 'twtaeo-un__actions' },
						el( C.Button, { variant: 'link', onClick: function () {
							form[ 1 ]( { date: e.date, note: e.note, old: mine.join( '\n' ) } );
							editing[ 1 ]( e.id );
							error[ 1 ]( '' );
						} }, t.edit ),
						el( C.Button, { variant: 'link', isDestructive: true, onClick: function () {
							var rest = Object.assign( {}, old );
							delete rest[ e.id ];
							setMeta( notes.filter( function ( n ) {
								return n.id !== e.id;
							} ), rest );
							if ( editing[ 0 ] === e.id ) {
								reset();
							}
						} }, t.delete )
					)
				);
			} ) ) : null
		);
	}

	var DocumentPanel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	if ( DocumentPanel ) {
		wp.plugins.registerPlugin( PANEL, {
			icon: null,
			render: function () {
				return el( DocumentPanel, { name: 'panel', title: t.title, className: 'twtaeo-un-panel' }, el( Panel ) );
			}
		} );
	}

	/* The report's "Add update note" link: show the panel already open. */
	if ( cfg.open && DocumentPanel ) {
		window.setTimeout( function () {
			var name = PANEL + '/panel';
			var store = editor().isEditorPanelOpened ? 'core/editor' : 'core/edit-post';
			try {
				wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar( 'edit-post/document' );
				if ( ! wp.data.select( store ).isEditorPanelOpened( name ) ) {
					wp.data.dispatch( store ).toggleEditorPanelOpened( name );
				}
				window.setTimeout( function () {
					var node = document.querySelector( '.twtaeo-un-panel' );
					if ( node ) {
						node.scrollIntoView( { block: 'start' } );
					}
				}, 500 );
			} catch ( e ) {}
		}, 1000 );
	}

	/* For the Finish this page panel: a note beside "Count my last save". */
	window.twtaeoUpdateNotes = {
		add: function ( note ) {
			var entry = { date: cfg.today, note: note };
			var why = problem( entry, [], true );
			if ( why ) {
				return Promise.reject( new Error( why ) );
			}
			saveEntry( entry, [], '' );
			return wp.data.dispatch( 'core/editor' ).savePost();
		}
	};

	/* ───────────────────────────── block ────────────────────────────── */

	if ( wp.blocks && ! wp.blocks.getBlockType( cfg.block ) ) {
		wp.blocks.registerBlockType( cfg.block, {
			apiVersion: 3,
			title: t.title,
			category: 'text',
			icon: 'backup',
			supports: { html: false, multiple: false },
			edit: function () {
				var meta = useSelect( function ( select ) {
					return select( 'core/editor' ).getEditedPostAttribute( 'meta' );
				}, [] );
				var note = meta && Array.isArray( meta[ cfg.meta ] ) ? meta[ cfg.meta ][ 0 ] : null;
				return el( 'div', wp.blockEditor.useBlockProps( { className: 'twt-aeo-update-note' } ),
					note ? el( 'p', null, el( 'strong', null, t.blockLabel + ' ' + formatDate( note.date ) + ':' ), ' ', note.note ) : el( 'p', null, t.blockEmpty )
				);
			},
			save: function () {
				return null;
			}
		} );
	}
}( window.wp, window.twtaeoUpdateNotesData, window.twtaeoStaleMatcher ) );
