/**
 * "Finish this page" — the Publish Ready panel.
 *
 * One renderer, two homes. In the classic editor it draws into the meta box; in
 * the block editor the meta box is hidden as back-compat and this registers a
 * native sidebar, then draws the very same DOM into it. Two renderers would be
 * two sets of rules about what "missing" looks like.
 *
 * Every node is built with createElement and textContent. Field values come
 * from post meta an author typed and from other plugins' storage, so none of it
 * goes near innerHTML.
 */
( function ( wp, cfg ) {
	'use strict';

	if ( ! cfg || ! wp || ! wp.apiFetch ) {
		return;
	}

	var apiFetch = wp.apiFetch;
	var i18n = cfg.i18n || {};
	var S = cfg.states || {};
	var state = cfg.initial || { fields: [], images: [], summary: { outstanding: 0 } };
	var busy = false;
	var containers = [];
	var openEditor = null; // Field id whose inline editor is open.
	var drafts = {}; // Typed but unsaved SEO title / meta description, by field id.
	var pendingConfirm = null; // { field, calls } awaiting the spend confirmation.

	/* ─────────────────────────── helpers ─────────────────────────── */

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text !== undefined && text !== null && text !== '' ) {
			node.textContent = String( text );
		}
		return node;
	}

	function button( label, variant, onClick ) {
		var b = el( 'button', 'button button-small' + ( variant ? ' ' + variant : '' ), label );
		b.type = 'button';
		b.addEventListener( 'click', onClick );
		if ( busy ) {
			b.disabled = true;
		}
		return b;
	}

	function sprintf1( template, value ) {
		return String( template || '' ).replace( '%d', value ).replace( '%s', value );
	}

	function stateLabel( fieldState ) {
		switch ( fieldState ) {
			case S.filled:
				return i18n.stateFilled;
			case S.templated:
				return i18n.stateTemplated;
			case S.inherited:
				return i18n.stateInherited;
			case S.unknown:
				return i18n.stateUnknown;
			default:
				return i18n.stateMissing;
		}
	}

	function imagesMissingAlt() {
		return ( state.images || [] ).filter( function ( img ) {
			return ! img.alt || ! img.alt.trim();
		} );
	}

	/* ─────────────────────────── requests ─────────────────────────── */

	function request( route, body ) {
		busy = true;
		renderAll();

		return apiFetch( {
			path: cfg.root + '/' + route,
			method: 'POST',
			data: Object.assign( { post_id: cfg.postId }, body || {} )
		} ).then( function ( data ) {
			busy = false;
			state = data;
			// Keep anything typed while the request was running.
			if ( 'generate' === route || ( body && body.value === drafts[ body.field ] ) ) {
				delete drafts[ body.field ];
			}
			openEditor = null;
			pendingConfirm = null;
			if ( data && typeof data.content === 'string' ) {
				adoptContent( data.content );
			}
			renderAll();
			return data;
		} ).catch( function ( err ) {
			busy = false;
			pendingConfirm = null;
			state.notice = ( err && err.message ) ? err.message : i18n.requestFailed;
			renderAll();
		} );
	}

	/** The cost sentence for an action, singular or plural. */
	function costText( calls ) {
		return calls > 1 ? sprintf1( i18n.costMany, calls ) : i18n.costOne;
	}

	/**
	 * Ask before spending, unless this person has said not to.
	 *
	 * This used to be window.confirm(). Two problems with that: a browser modal
	 * is a heavy interruption for an action that costs one call, and there is
	 * nowhere in it to say "stop asking me". It also blocks the whole page,
	 * which makes the panel untestable through automation. The confirm is now
	 * a row inside the panel, so it can carry a checkbox and cannot freeze
	 * anything.
	 */
	/**
	 * Alt text is the one field written back into post_content, so it cannot be
	 * touched while the editor holds unsaved changes. Refusing here, before
	 * anything is sent, gives a better message than the server's and spends
	 * nothing; the server checks again regardless.
	 */
	function writesContent( field ) {
		return 'image_alt' === field;
	}

	function blockedByUnsaved( field ) {
		if ( ! writesContent( field ) || ! isDirty() ) {
			return false;
		}
		pendingConfirm = null;
		openEditor = null;
		state.notice = i18n.saveFirst;
		renderAll();
		return true;
	}

	/** The body claim sent with anything that writes into post_content. */
	function withContent( body, field ) {
		if ( ! writesContent( field ) ) {
			return body;
		}
		var live = currentContent();
		if ( null !== live ) {
			body.content = live;
		}
		return body;
	}

	function generate( field, calls ) {
		if ( blockedByUnsaved( field ) ) {
			return;
		}
		if ( state.ask_before_spending === false ) {
			request( 'generate', withContent( { field: field }, field ) );
			return;
		}
		pendingConfirm = { field: field, calls: calls || 1 };
		renderAll();
	}

	function save( field, value ) {
		request( 'save', { field: field, value: value } );
	}

	/* ───────────────────── block editor plumbing ───────────────────── */

	/**
	 * PluginSidebar moved from @wordpress/edit-post to @wordpress/editor, and
	 * the old home is deprecated rather than gone. Prefer the new one and fall
	 * back, so this keeps working either side of that move.
	 */
	function editorPackage() {
		if ( wp.editor && wp.editor.PluginSidebar ) {
			return wp.editor;
		}
		if ( wp.editPost && wp.editPost.PluginSidebar ) {
			return wp.editPost;
		}
		return null;
	}

	function isBlockEditor() {
		return !! ( wp.data && wp.data.select( 'core/block-editor' ) && wp.plugins && editorPackage() );
	}

	/** Whether the editor holds changes that are not in the database yet. */
	function isDirty() {
		if ( ! isBlockEditor() ) {
			return false;
		}
		try {
			return !! wp.data.select( 'core/editor' ).isEditedPostDirty();
		} catch ( e ) {
			// Cannot tell, so assume the worst and protect the content.
			return true;
		}
	}

	/**
	 * Take on a body the server rewrote. Writing alt text edits post_content,
	 * and if the editor kept its old copy the author's next save would quietly
	 * undo the change. Blocks are re-parsed rather than the content string
	 * being assigned, so the block list and the content stay in step.
	 *
	 * This refuses to run while the editor is dirty, and that guard is the
	 * whole point of it. Resetting blocks replaces everything the author has
	 * in front of them with the server's copy, so doing it over unsaved work
	 * destroys that work: an image inserted but not yet saved simply vanished,
	 * along with every other unsaved change. The write paths that reach here
	 * are already gated on a matching body, so this is the second lock on the
	 * same door rather than the first.
	 */
	function adoptContent( content ) {
		if ( ! isBlockEditor() || ! wp.blocks || ! wp.blocks.parse ) {
			return;
		}
		if ( isDirty() ) {
			return;
		}
		try {
			wp.data.dispatch( 'core/block-editor' ).resetBlocks( wp.blocks.parse( content ) );
		} catch ( e ) {
			// Nothing to do but leave the editor as it is: the value is stored,
			// and a reload will show it.
		}
	}

	function currentContent() {
		if ( ! isBlockEditor() ) {
			return null;
		}
		try {
			return wp.data.select( 'core/editor' ).getEditedPostContent();
		} catch ( e ) {
			return null;
		}
	}

	/* ─────────────────────────── writing check ─────────────────────────── */

	var FOCUS_META = '_twtaeo_focus_phrase';
	var focusPhrase = cfg.focus || '';
	var resultBoxes = [];

	/** The body, title and URL slug as the author has them right now. */
	function editorSnapshot() {
		var out = { html: '', title: '', slug: '' };
		if ( isBlockEditor() ) {
			try {
				var ed = wp.data.select( 'core/editor' );
				out.html = ed.getEditedPostContent() || '';
				out.title = ed.getEditedPostAttribute( 'title' ) || '';
				out.slug = ed.getEditedPostAttribute( 'slug' ) || '';
				var meta = ed.getEditedPostAttribute( 'meta' ) || {};
				if ( typeof meta[ FOCUS_META ] === 'string' && ! focusTyping ) {
					focusPhrase = meta[ FOCUS_META ];
				}
			} catch ( e ) {}
			return out;
		}
		var content = document.getElementById( 'content' );
		var title = document.getElementById( 'title' );
		var slug = document.getElementById( 'editable-post-name-full' ) || document.getElementById( 'post_name' );
		out.html = content ? content.value : '';
		out.title = title ? title.value : '';
		out.slug = slug ? ( slug.value || slug.textContent || '' ) : '';
		return out;
	}

	function fieldValue( id ) {
		if ( typeof drafts[ id ] === 'string' ) {
			return drafts[ id ];
		}
		var f = ( state.fields || [] ).filter( function ( x ) { return x.id === id; } )[ 0 ];
		return f && f.value ? String( f.value ) : '';
	}

	var focusTyping = false;

	function fillResults( box ) {
		box.textContent = '';
		if ( ! window.twtAeoWriting ) {
			return;
		}
		var snap = editorSnapshot();
		var result = window.twtAeoWriting.analyze( {
			html: snap.html,
			title: fieldValue( 'seo_title' ) || snap.title,
			slug: snap.slug,
			description: fieldValue( 'meta_description' ),
			focus: focusPhrase,
			answerCheck: !! ( cfg.answer && cfg.answer.applies ),
			fillerPatterns: cfg.answer ? cfg.answer.filler : null
		} );
		var groups = [
			[ i18n.writingReadability || 'Readability', result.readability ],
			[ i18n.writingFocus || 'Focus phrase', result.focus ],
			[ i18n.writingAnswers || 'AI answers', result.answers ]
		];
		groups.forEach( function ( g ) {
			if ( ! g[ 1 ].length ) {
				return;
			}
			box.appendChild( el( 'p', 'twtaeo-pr__wgroup', g[ 0 ] ) );
			var list = el( 'ul', 'twtaeo-pr__wlist' );
			g[ 1 ].forEach( function ( c ) {
				var li = el( 'li', 'twtaeo-pr__wcheck is-' + c.status );
				li.appendChild( el( 'span', 'twtaeo-pr__wdot' ) );
				li.appendChild( el( 'span', 'twtaeo-pr__wtext', c.text ) );
				list.appendChild( li );
			} );
			box.appendChild( list );
		} );
	}

	function refreshWriting() {
		resultBoxes = resultBoxes.filter( function ( b ) { return b.isConnected !== false; } );
		resultBoxes.forEach( fillResults );
	}

	function renderWriting() {
		var wrap = el( 'div', 'twtaeo-pr__writing' );
		wrap.appendChild( el( 'p', 'twtaeo-pr__wtitle', i18n.writingTitle || 'Writing' ) );

		var label = el( 'label', 'twtaeo-pr__wlabel', i18n.focusLabel || 'Focus phrase' );
		var input = document.createElement( 'input' );
		input.type = 'text';
		input.className = 'twtaeo-pr__winput';
		input.name = 'twtaeo_focus_phrase'; // Saved with the form in the classic editor.
		input.placeholder = i18n.focusPlaceholder || 'The phrase people search for';
		input.value = focusPhrase;
		label.appendChild( input );
		wrap.appendChild( label );

		var box = el( 'div', 'twtaeo-pr__wresults' );
		resultBoxes.push( box );
		wrap.appendChild( box );

		var timer = null;
		input.addEventListener( 'focus', function () { focusTyping = true; } );
		input.addEventListener( 'blur', function () { focusTyping = false; } );
		input.addEventListener( 'input', function () {
			focusPhrase = input.value;
			if ( isBlockEditor() ) {
				try {
					var meta = {};
					meta[ FOCUS_META ] = focusPhrase;
					wp.data.dispatch( 'core/editor' ).editPost( { meta: meta } );
				} catch ( e ) {}
			}
			window.clearTimeout( timer );
			timer = window.setTimeout( refreshWriting, 250 );
		} );

		if ( ! isBlockEditor() ) {
			wrap.appendChild( button( i18n.recheck || 'Check again', '', refreshWriting ) );
		}
		fillResults( box );
		return wrap;
	}

	/* ───────────────────────── update date ───────────────────────── */

	/**
	 * When the content last changed meaningfully, and the button that lets the
	 * author say a small save was a real update. Shown for published pages
	 * only; a draft has no update date yet.
	 */
	function renderFreshness() {
		var f = state.freshness;
		if ( ! f ) {
			return null;
		}
		var wrap = el( 'div', 'twtaeo-pr__fresh' );
		wrap.appendChild( el( 'p', 'twtaeo-pr__wtitle', i18n.freshTitle || 'Update date' ) );
		wrap.appendChild( el( 'p', 'twtaeo-pr__fresh-line', sprintf1( i18n.freshChanged, f.changed ) ) );

		if ( f.minor_since ) {
			wrap.appendChild( el(
				'p',
				'twtaeo-pr__fresh-line' + ( f.publishes ? '' : ' is-warn' ),
				sprintf1( f.publishes ? i18n.freshMinorShown : i18n.freshMinorLeak, f.modified )
			) );
			wrap.appendChild( el( 'p', 'twtaeo-pr__hint', i18n.freshHelp ) );
			var note = null;
			if ( cfg.updateNotes ) {
				var label = el( 'label', 'twtaeo-pr__hint', i18n.freshNote );
				note = el( 'input', 'widefat' );
				note.type = 'text';
				note.maxLength = 280;
				label.appendChild( note );
				wrap.appendChild( label );
			}
			wrap.appendChild( button( i18n.freshMark, '', function () {
				if ( isDirty() ) {
					state.notice = i18n.freshSaveFirst;
					renderAll();
					return;
				}
				var body = { field: 'meaningful_update', value: 'mark' };
				var live = currentContent();
				if ( null !== live ) {
					body.content = live;
				}
				var text = note ? note.value.trim() : '';
				if ( text && isBlockEditor() && window.twtaeoUpdateNotes ) {
					// The editor holds the notes: add it there, so its next save keeps it.
					window.twtaeoUpdateNotes.add( text ).then( function () {
						request( 'save', body );
					} ).catch( function ( error ) {
						state.notice = error.message;
						renderAll();
					} );
					return;
				}
				if ( text ) {
					body.note = text;
				}
				request( 'save', body );
			} ) );
		}

		if ( f.can_undo ) {
			wrap.appendChild( button( i18n.freshUndo, '', function () {
				save( 'meaningful_update', 'undo' );
			} ) );
		}

		return wrap;
	}

	/* ─────────────────────────── rendering ─────────────────────────── */

	function renderHeader() {
		var outstanding = ( state.summary && state.summary.outstanding ) || 0;
		var wrap = el( 'div', 'twtaeo-pr__head' );

		wrap.appendChild(
			el(
				'span',
				'twtaeo-pr__count' + ( outstanding ? '' : ' is-clear' ),
				outstanding ? sprintf1( i18n.outstanding, outstanding ) : i18n.allDone
			)
		);

		return wrap;
	}

	function renderNotice() {
		if ( ! state.notice ) {
			return null;
		}
		return el( 'p', 'twtaeo-pr__notice', state.notice );
	}

	function isSearchField( id ) {
		return id === 'seo_title' || id === 'meta_description';
	}

	/** Save every typed field, one after the other. Used when the page is saved. */
	function saveDrafts() {
		return Object.keys( drafts ).reduce( function ( chain, id ) {
			return chain.then( function () {
				return typeof drafts[ id ] === 'string' ? request( 'save', { field: id, value: drafts[ id ] } ) : null;
			} );
		}, Promise.resolve() );
	}

	/**
	 * The SEO title or meta description: always open, so it reads as a field to
	 * fill in. An inherited value is only a placeholder, because it is not saved
	 * for this page and saving it by accident would freeze it.
	 */
	function renderTextEditor( field ) {
		var box = el( 'div', 'twtaeo-pr__editor' );

		if ( field.state === S.templated ) {
			box.appendChild( el( 'p', 'twtaeo-pr__warn', i18n.templatedWarning ) );
		} else if ( field.state === S.unknown ) {
			box.appendChild( el( 'p', 'twtaeo-pr__warn', i18n.unknownWarning ) );
		}
		if ( cfg.unreachable ) {
			box.appendChild( el( 'p', 'twtaeo-pr__warn', sprintf1( i18n.unreachable, cfg.unreachable ) ) );
		}

		var stored = field.state === S.inherited ? '' : ( field.value || '' );
		var input = document.createElement( field.id === 'seo_title' ? 'input' : 'textarea' );
		if ( field.id === 'seo_title' ) {
			input.type = 'text';
		} else {
			input.rows = 3;
		}
		input.className = 'twtaeo-pr__input';
		input.setAttribute( 'aria-label', field.label );
		input.setAttribute( 'data-field', field.id );
		input.placeholder = ( field.state === S.inherited ? field.value : field.fallback ) || '';
		input.value = typeof drafts[ field.id ] === 'string' ? drafts[ field.id ] : stored;
		box.appendChild( input );

		var counter = el( 'p', 'twtaeo-pr__note' );
		var unsaved = el( 'p', 'twtaeo-pr__note twtaeo-pr__unsaved', i18n.notSaved );
		box.appendChild( counter );
		box.appendChild( unsaved );

		var row = el( 'div', 'twtaeo-pr__actions' );
		var saveBtn = button( i18n.save, 'button-primary', function () {
			save( field.id, input.value );
		} );
		var cancelBtn = button( i18n.cancel, '', function () {
			delete drafts[ field.id ];
			renderAll();
		} );
		row.appendChild( saveBtn );
		row.appendChild( cancelBtn );
		if ( field.can_generate ) {
			row.appendChild(
				button( field.state === S.filled ? i18n.regenerate : i18n.generate, '', function () {
					generate( field.id, field.generate_cost );
				} )
			);
		} else {
			row.appendChild( el( 'span', 'twtaeo-pr__hint', i18n.noProvider ) );
		}
		box.appendChild( row );

		function sync() {
			var changed = typeof drafts[ field.id ] === 'string';
			counter.textContent = String( i18n.countOf || '%1$d / %2$d' )
				.replace( '%1$d', Array.from( input.value ).length )
				.replace( '%2$d', field.target );
			unsaved.hidden = ! changed;
			cancelBtn.hidden = ! changed;
			saveBtn.disabled = busy || ! changed;
			// Named only once changed: the classic editor posts it with the page.
			input.name = changed ? 'twtaeo_' + field.id : '';
		}
		input.addEventListener( 'input', function () {
			if ( input.value === stored ) {
				delete drafts[ field.id ];
			} else {
				drafts[ field.id ] = input.value;
			}
			sync();
		} );
		if ( field.id === 'seo_title' ) {
			input.addEventListener( 'keydown', function ( e ) {
				if ( 'Enter' !== e.key || e.isComposing ) {
					return;
				}
				e.preventDefault(); // In the classic editor Enter would submit the page.
				if ( ! saveBtn.disabled ) {
					save( field.id, input.value );
				}
			} );
		}
		sync();

		return box;
	}

	/**
	 * The spend confirmation, shown in the row whose button was pressed.
	 * States the cost, offers to remember the answer, and never blocks the page.
	 */
	function renderCostConfirm() {
		var box = el( 'div', 'twtaeo-pr__confirm' );

		box.appendChild( el( 'p', 'twtaeo-pr__confirm-text', costText( pendingConfirm.calls ) ) );

		var label = el( 'label', 'twtaeo-pr__remember' );
		var check = document.createElement( 'input' );
		check.type = 'checkbox';
		label.appendChild( check );
		label.appendChild( el( 'span', '', i18n.dontAsk ) );
		box.appendChild( label );

		var actions = el( 'div', 'twtaeo-pr__actions' );
		actions.appendChild(
			button( i18n.confirmRun, 'button-primary', function () {
				var field = pendingConfirm.field;
				var body = withContent( { field: field }, field );
				if ( check.checked ) {
					body.remember = true;
				}
				request( 'generate', body );
			} )
		);
		actions.appendChild(
			button( i18n.cancel, '', function () {
				pendingConfirm = null;
				renderAll();
			} )
		);
		box.appendChild( actions );

		return box;
	}

	/**
	 * A way back. Someone who ticked "do not ask again" and then regretted it
	 * must not have to hunt through Settings for the switch; it belongs where
	 * they turned it off.
	 */
	function renderAskingFooter() {
		if ( state.ask_before_spending !== false ) {
			return null;
		}

		var foot = el( 'div', 'twtaeo-pr__foot' );
		foot.appendChild( el( 'span', '', i18n.askingOff + ' ' ) );

		var link = el( 'button', 'twtaeo-pr__linkbtn', i18n.askingOn );
		link.type = 'button';
		link.addEventListener( 'click', function () {
			save( 'cost_confirm', true );
		} );
		foot.appendChild( link );

		return foot;
	}

	function renderAltEditor() {
		var box = el( 'div', 'twtaeo-pr__editor' );
		var map = {};

		( state.images || [] ).forEach( function ( img ) {
			if ( img.alt && img.alt.trim() ) {
				return;
			}
			var row = el( 'div', 'twtaeo-pr__alt-row' );

			if ( img.src ) {
				var thumb = document.createElement( 'img' );
				thumb.className = 'twtaeo-pr__thumb';
				thumb.src = img.src;
				thumb.alt = '';
				row.appendChild( thumb );
			}

			var input = document.createElement( 'input' );
			input.type = 'text';
			input.className = 'twtaeo-pr__input';
			input.placeholder = i18n.altPlaceholder;
			input.addEventListener( 'input', function () {
				map[ img.key ] = input.value;
			} );
			row.appendChild( input );

			box.appendChild( row );
		} );

		var actions = el( 'div', 'twtaeo-pr__actions' );
		actions.appendChild(
			button( i18n.save, 'button-primary', function () {
				var filled = {};
				Object.keys( map ).forEach( function ( key ) {
					if ( map[ key ] && map[ key ].trim() ) {
						filled[ key ] = map[ key ].trim();
					}
				} );
				if ( ! Object.keys( filled ).length ) {
					openEditor = null;
					renderAll();
					return;
				}
				if ( blockedByUnsaved( 'image_alt' ) ) {
					return;
				}
				request( 'save', withContent( { field: 'image_alt', value: filled }, 'image_alt' ) );
			} )
		);
		actions.appendChild(
			button( i18n.cancel, '', function () {
				openEditor = null;
				renderAll();
			} )
		);
		box.appendChild( actions );

		return box;
	}

	function pickImage( onPick ) {
		if ( ! wp.media ) {
			return;
		}
		var frame = wp.media( {
			title: i18n.mediaTitle,
			button: { text: i18n.mediaButton },
			library: { type: 'image' },
			multiple: false
		} );
		frame.on( 'select', function () {
			var attachment = frame.state().get( 'selection' ).first();
			if ( attachment ) {
				onPick( attachment.id );
			}
		} );
		frame.open();
	}

	function renderFieldActions( field ) {
		var actions = el( 'div', 'twtaeo-pr__actions' );

		if ( field.id === 'share_image' ) {
			actions.appendChild(
				button( field.value ? i18n.change : i18n.choose, '', function () {
					pickImage( function ( id ) {
						save( 'share_image', id );
					} );
				} )
			);
			// Drawing a share image is an OpenAI-only capability, so this
			// button appears only where it can actually work.
			if ( field.can_generate ) {
				actions.appendChild(
					button( i18n.generate, '', function () {
						generate( 'share_image', field.generate_cost );
					} )
				);
			}
			if ( field.state === S.filled ) {
				actions.appendChild(
					button( i18n.remove, '', function () {
						save( 'share_image', '' );
					} )
				);
			}
		}

		if ( field.id === 'featured_image' ) {
			actions.appendChild(
				button( field.value ? i18n.change : i18n.choose, '', function () {
					pickImage( function ( id ) {
						save( 'featured_image', id );
					} );
				} )
			);
			if ( field.detail ) {
				actions.appendChild(
					button( i18n.useFirstInBody, '', function () {
						save( 'featured_image', 'first-content-image' );
					} )
				);
			}
		}

		if ( field.id === 'image_alt' && field.state !== S.filled ) {
			// Both of these write into post_content, so while the editor is
			// dirty they would be refused. Say so instead of offering them.
			if ( isDirty() ) {
				actions.appendChild( el( 'span', 'twtaeo-pr__hint', i18n.saveFirst ) );
				return actions;
			}

			actions.appendChild(
				button( i18n.fixAlt, '', function () {
					openEditor = field.id;
					renderAll();
				} )
			);
			if ( field.can_generate ) {
				actions.appendChild(
					button( i18n.generate, '', function () {
						generate( 'image_alt', imagesMissingAlt().length || 1 );
					} )
				);
			}
		}

		return actions;
	}

	function renderField( field ) {
		var row = el( 'div', 'twtaeo-pr__row is-' + field.state );

		var head = el( 'div', 'twtaeo-pr__row-head' );
		head.appendChild( el( 'span', 'twtaeo-pr__label', field.label ) );
		head.appendChild( el( 'span', 'twtaeo-pr__state', stateLabel( field.state ) ) );
		row.appendChild( head );

		// The two text fields count characters live, under the box.
		var detail = isSearchField( field.id ) ? '' : field.detail;
		var note = field.source || detail;
		if ( field.source && detail ) {
			note = field.source + ' · ' + detail;
		}
		if ( note ) {
			row.appendChild( el( 'p', 'twtaeo-pr__note', note ) );
		}

		if ( field.value && ( field.id === 'share_image' || field.id === 'featured_image' ) ) {
			var preview = document.createElement( 'img' );
			preview.className = 'twtaeo-pr__preview';
			preview.src = field.value;
			preview.alt = '';
			row.appendChild( preview );
		}

		if ( isSearchField( field.id ) ) {
			row.appendChild( renderTextEditor( field ) );
		}
		if ( pendingConfirm && pendingConfirm.field === field.id ) {
			row.appendChild( renderCostConfirm() );
		} else if ( isSearchField( field.id ) ) {
			return row;
		} else if ( openEditor === field.id ) {
			row.appendChild( renderAltEditor() );
		} else {
			row.appendChild( renderFieldActions( field ) );
		}

		return row;
	}

	function renderInto( container ) {
		container.textContent = '';
		container.appendChild( renderHeader() );

		var notice = renderNotice();
		if ( notice ) {
			container.appendChild( notice );
		}

		( state.fields || [] ).forEach( function ( field ) {
			container.appendChild( renderField( field ) );
		} );

		var fresh = renderFreshness();
		if ( fresh ) {
			container.appendChild( fresh );
		}

		container.appendChild( renderWriting() );

		if ( busy ) {
			container.appendChild( el( 'p', 'twtaeo-pr__hint', i18n.working ) );
		}

		var foot = renderAskingFooter();
		if ( foot ) {
			container.appendChild( foot );
		}
	}

	function renderAll() {
		containers.forEach( function ( container ) {
			if ( ! container || container.isConnected === false ) {
				return;
			}
			// A redraw must not take the cursor from someone typing a title.
			var active = document.activeElement;
			var id = active && container.contains( active ) ? active.getAttribute( 'data-field' ) : null;
			var from = id ? active.selectionStart : 0;
			var to = id ? active.selectionEnd : 0;
			renderInto( container );
			var again = id ? container.querySelector( '[data-field="' + id + '"]' ) : null;
			if ( again ) {
				again.focus();
				again.setSelectionRange( from, to );
			}
		} );
	}

	/* ─────────────────────────── start up ─────────────────────────── */

	function mountMetaBox() {
		var root = document.querySelector( '[data-twtaeo-pr-root]' );
		if ( root ) {
			containers.push( root );
		}
	}

	/**
	 * Hide the classic meta box, but only once the sidebar is really mounted.
	 * The box is the fallback: if anything stops the sidebar registering, it
	 * stays on screen rather than leaving the author with no panel at all.
	 */
	function hideMetaBox() {
		var box = document.getElementById( 'twt-aeo-publish-ready' );
		if ( box && box.style ) {
			box.style.display = 'none';
		}
	}

	function mountSidebar() {
		var pkg = editorPackage();
		if ( ! pkg ) {
			return false;
		}

		var registerPlugin = wp.plugins.registerPlugin;
		var PluginSidebar = pkg.PluginSidebar;
		var PluginSidebarMoreMenuItem = pkg.PluginSidebarMoreMenuItem;
		var createElement = wp.element.createElement;
		var useRef = wp.element.useRef;
		var useEffect = wp.element.useEffect;
		var Fragment = wp.element.Fragment;

		if ( ! registerPlugin || ! PluginSidebar || ! useRef ) {
			return false;
		}

		// A single div the DOM renderer owns, so the sidebar shows exactly what
		// the meta box shows without the markup existing twice.
		function Panel() {
			var ref = useRef( null );

			useEffect( function () {
				if ( ! ref.current ) {
					return;
				}
				containers.push( ref.current );
				renderInto( ref.current );

				return function () {
					containers = containers.filter( function ( c ) {
						return c !== ref.current;
					} );
				};
			}, [] );

			// The meta box sits inside .inside, which WordPress pads for us.
			// A plugin sidebar pads nothing, so the panel brings its own there.
			return createElement( 'div', { className: 'twtaeo-pr twtaeo-pr--sidebar', ref: ref } );
		}

		function render() {
			var sidebar = createElement(
				PluginSidebar,
				{ name: 'twt-aeo-publish-ready-sidebar', title: i18n.sidebarName },
				createElement( Panel )
			);

			// The menu item is how the sidebar is reachable from the three-dot
			// menu. If this WordPress does not export it, the sidebar is still
			// registered and still opens from the toolbar.
			if ( ! PluginSidebarMoreMenuItem ) {
				return sidebar;
			}

			return createElement(
				Fragment,
				null,
				createElement(
					PluginSidebarMoreMenuItem,
					{ target: 'twt-aeo-publish-ready-sidebar' },
					i18n.sidebarName
				),
				sidebar
			);
		}

		// A throw here, from a duplicate plugin name or a package mismatch,
		// must not take the meta-box fallback down with it.
		try {
			registerPlugin( 'twt-aeo-publish-ready', { render: render } );
		} catch ( e ) {
			return false;
		}

		return true;
	}

	/**
	 * Re-read state as the author types, so the alt-text count and the share
	 * image follow a body that has just been pasted in rather than waiting for
	 * a save. Debounced, and skipped while a request is in flight.
	 */
	function watchContent() {
		if ( ! isBlockEditor() || ! wp.data.subscribe ) {
			return;
		}

		var last = currentContent();
		var timer = null;

		// getEditedPostContent() serializes every block, so it is far too
		// expensive to call on each store tick: a subscribe handler fires many
		// times per keystroke. The tick only arms a timer, and the content is
		// serialized once when the author pauses.
		function check() {
			timer = null;
			if ( busy || openEditor ) {
				return; // Never redraw underneath someone who is typing.
			}

			var now = currentContent();
			if ( now === null || now === last ) {
				return;
			}
			last = now;
			refreshWriting(); // Local and cheap: follow the text as it is typed.
			if ( focusTyping ) {
				return; // Never redraw the panel under the focus-phrase box.
			}

			apiFetch( {
				path: cfg.root + '/state',
				method: 'POST',
				data: { post_id: cfg.postId, content: now }
			} ).then( function ( data ) {
				if ( busy || openEditor ) {
					return;
				}
				state = data;
				renderAll();
			} ).catch( function () {
				// A failed refresh leaves the last good state on screen.
			} );
		}

		// The update date is read from the SAVED page, so re-read state once a
		// real (non-auto) save finishes; typing alone never changes it.
		var wasSaving = false;
		function afterSave() {
			var ed = wp.data.select( 'core/editor' );
			if ( ! ed || ! ed.isSavingPost ) {
				return;
			}
			var saving = ed.isSavingPost() && ! ( ed.isAutosavingPost && ed.isAutosavingPost() );
			if ( wasSaving && ! saving && ! busy && Object.keys( drafts ).length ) {
				// Typed here and saved with the page. A failed page save keeps
				// the text in the box rather than half-saving.
				if ( ! ed.didPostSaveRequestSucceed || ed.didPostSaveRequestSucceed() ) {
					wasSaving = false;
					saveDrafts();
				}
			} else if ( wasSaving && ! saving && ! busy ) {
				apiFetch( {
					path: cfg.root + '/state',
					method: 'POST',
					data: { post_id: cfg.postId }
				} ).then( function ( data ) {
					if ( busy || openEditor ) {
						return;
					}
					state = data;
					renderAll();
				} ).catch( function () {} );
			}
			wasSaving = saving;
		}

		wp.data.subscribe( function () {
			afterSave();
			if ( busy || timer ) {
				return;
			}
			timer = window.setTimeout( check, 900 );
		} );
	}

	function start() {
		mountMetaBox();

		if ( isBlockEditor() && mountSidebar() ) {
			// Only now is it safe to drop the fallback.
			hideMetaBox();
			watchContent();
		}

		renderAll();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
} )( window.wp, window.twtAeoPublishReady );
