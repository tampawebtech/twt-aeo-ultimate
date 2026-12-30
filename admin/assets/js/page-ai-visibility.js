/**
 * AI Visibility board — the client half.
 *
 * Everything here drives markup rendered by class-page-ai-visibility.php and
 * talks to the AJAX handlers in class-visibility.php. The run loop advances
 * ONE check per request: the server records each check as it lands, so a
 * closed tab loses nothing and Resume picks up at the cursor.
 *
 * No libraries beyond jQuery. Guarded on the localized object.
 */
( function ( $ ) {
	'use strict';

	if ( typeof window.twtAeoVisibility === 'undefined' ) {
		return;
	}

	var cfg     = window.twtAeoVisibility;
	var strings = cfg.strings || {};
	var actions = cfg.actions || {};
	var engines = cfg.engines || {};

	var $wrap = $( '#twt-aeo-vis' );
	if ( ! $wrap.length ) {
		return;
	}

	function post( action, data ) {
		data = data || {};
		data.action = action;
		data.nonce  = cfg.nonce;
		return $.post( cfg.ajaxUrl, data );
	}

	function setStatus( $el, text, tone ) {
		$el.removeClass( 'is-ok is-err' ).text( text || '' );
		if ( 'ok' === tone ) {
			$el.addClass( 'is-ok' );
		} else if ( 'err' === tone ) {
			$el.addClass( 'is-err' );
		}
	}

	function errorOf( resp ) {
		if ( resp && resp.data && resp.data.error ) {
			return resp.data.error;
		}
		if ( resp && resp.error ) {
			return resp.error;
		}
		return strings.error || 'Something went wrong.';
	}

	/* ─────────────────────────── allocation totals ─────────────────────────── */

	var $allocForm = $( '#twt-aeo-vis-alloc-form' );
	var LEVELS     = [ 'company', 'brand', 'service', 'collection', 'type', 'product', 'post' ];
	var FIELD_OF   = {
		company:    'company',
		brand:      'per_brand',
		service:    'per_service',
		collection: 'per_collection',
		type:       'per_type',
		product:    'per_product',
		post:       'per_post'
	};
	// Colour per level, read off the legend the PHP rendered, so the palette
	// lives in exactly one place.
	var levelColors = {};
	$( '#twt-aeo-vis-bar .twt-aeo-vis__bar-legend > span' ).each( function () {
		var level  = $( this ).attr( 'data-level' );
		var swatch = $( this ).find( '.twt-aeo-vis__swatch' );
		if ( level && swatch.length ) {
			levelColors[ level ] = swatch.css( 'background-color' );
		}
	} );

	function allocValue( field ) {
		var v = parseInt( $allocForm.find( '[name="' + field + '"]' ).val(), 10 );
		return isNaN( v ) || v < 0 ? 0 : v;
	}

	function checkedEngines() {
		return $allocForm.find( 'input[name="engine[]"]:checked:not(:disabled)' )
			.map( function () { return this.value; } ).get();
	}

	/**
	 * Which plan tiers genuinely change each engine's request, printed by PHP.
	 * Shape: { chatgpt: ['paid','free'], claude: ['paid','free','throttled'], … }.
	 * Market-independent, so the tickboxes alone decide the total.
	 */
	function tierDiffers() {
		try {
			return JSON.parse( $( '.twt-aeo-vis__market' ).attr( 'data-tier-differs' ) || '{}' );
		} catch ( e ) {
			return {};
		}
	}

	function baselineTier() {
		return $( '.twt-aeo-vis__market' ).attr( 'data-baseline-tier' ) || 'free';
	}

	/** The site's own market: the radio, ignoring any persona override. */
	function siteMarket() {
		return $( 'input[name="market"]:checked' ).val() || '';
	}

	/** Tiers ticked for a market, in the order they appear. */
	function checkedTiers( market ) {
		var out = [];
		$( '[data-tier-mix][data-market="' + market + '"]' ).each( function () {
			if ( $( this ).find( '[data-tier-on]' ).prop( 'checked' ) ) {
				out.push( $( this ).attr( 'data-tier' ) );
			}
		} );

		return out;
	}

	/** The whole mix, as the save action posts it. */
	function tierMixData() {
		var out = {};
		$( '[data-tier-mix]' ).each( function () {
			var $row = $( this );
			var m = $row.attr( 'data-market' );
			var t = $row.attr( 'data-tier' );
			if ( ! m || ! t ) {
				return;
			}
			out[ m ] = out[ m ] || {};
			out[ m ][ t ] = {
				on: $row.find( '[data-tier-on]' ).prop( 'checked' ) ? 1 : 0,
				weight: parseInt( $row.find( '[data-tier-weight]' ).val(), 10 ) || 0
			};
		} );

		return out;
	}

	/** Say what the ticked shares add up to; 100 is not enforced, only shown. */
	function refreshMixTotals() {
		$( '[data-tier-mix-market]' ).each( function () {
			var $wrap = $( this );
			var total = 0;
			$wrap.find( '[data-tier-mix]' ).each( function () {
				if ( $( this ).find( '[data-tier-on]' ).prop( 'checked' ) ) {
					total += parseInt( $( this ).find( '[data-tier-weight]' ).val(), 10 ) || 0;
				}
			} );
			var tpl = 100 === total
				? ( strings.mixOk || 'Ticked shares total %d%.' )
				: ( strings.mixOff || 'Ticked shares total %d% — scaled to 100% when used.' );
			$wrap.find( '[data-tier-mix-total]' ).text( tpl.replace( '%d', total ) );
		} );
	}

	/**
	 * The market this run will be asked in. A run is asked AS one persona,
	 * and a persona can sit on the other side of the consumer/business line
	 * from the site's own setting, so the persona wins. The baseline run --
	 * nobody in particular -- falls back to the site setting.
	 */
	function selectedMarket() {
		var $opt = $( '#twt-aeo-vis-persona option:selected' );
		var fromPersona = $opt.length ? ( $opt.attr( 'data-market' ) || '' ) : '';

		return fromPersona || $( 'input[name="market"]:checked' ).val() || '';
	}

	/**
	 * Mirror of TWTAEO_Visibility_Questions::allocation_totals — questions per
	 * level from the counts printed as data-attributes, times the checks each
	 * engine costs at this market's plan tiers.
	 */
	function computeTotals() {
		var counts = {
			brand:      parseInt( $allocForm.attr( 'data-brands' ), 10 ) || 0,
			service:    parseInt( $allocForm.attr( 'data-services' ), 10 ) || 0,
			collection: parseInt( $allocForm.attr( 'data-collections' ), 10 ) || 0,
			type:       parseInt( $allocForm.attr( 'data-types' ), 10 ) || 0,
			product:    parseInt( $allocForm.attr( 'data-products' ), 10 ) || 0,
			post:       parseInt( $allocForm.attr( 'data-posts' ), 10 ) || 0
		};
		var byLevel = {
			// The merchant's own questions ride on top of the company count.
			company:    allocValue( 'company' ) + ( parseInt( $allocForm.attr( 'data-custom' ), 10 ) || 0 ),
			brand:      allocValue( 'per_brand' ) * counts.brand,
			service:    allocValue( 'per_service' ) * counts.service,
			collection: allocValue( 'per_collection' ) * counts.collection,
			type:       allocValue( 'per_type' ) * counts.type,
			product:    allocValue( 'per_product' ) * counts.product,
			post:       allocValue( 'per_post' ) * counts.post
		};
		var questions = 0;
		$.each( byLevel, function ( k, v ) { questions += v; } );
		var engines = checkedEngines();
		/*
		 * An engine costs one check per DISTINCT row the ticked tiers resolve
		 * to, so this is a sum, not a multiplication. A tier that changes
		 * nothing for an engine folds onto that engine's baseline row, which
		 * mirrors TWTAEO_Visibility_Tier::tiers_for_engine() exactly.
		 */
		var differs  = tierDiffers();
		var baseline = baselineTier();
		var ticked   = checkedTiers( selectedMarket() );
		var perQuestion = 0;
		$.each( engines, function ( i, e ) {
			var list = differs[ e ] || [ baseline ];
			var rows = {};
			rows[ baseline ] = true;
			$.each( ticked, function ( j, t ) {
				rows[ -1 !== $.inArray( t, list ) ? t : baseline ] = true;
			} );
			perQuestion += Object.keys( rows ).length;
		} );
		return {
			byLevel:   byLevel,
			questions: questions,
			engines:   engines.length,
			checks:    questions * perQuestion,
			perQuestion: perQuestion
		};
	}

	function redrawBar( byLevel ) {
		var svg = document.querySelector( '#twt-aeo-vis-bar svg' );
		if ( ! svg ) {
			return;
		}
		var W = 600, H = svg.viewBox && svg.viewBox.baseVal ? svg.viewBox.baseVal.height : 18;
		var total = 0;
		$.each( byLevel, function ( k, v ) { total += v; } );
		$( svg ).find( 'rect' ).remove();
		var ns = 'http://www.w3.org/2000/svg';
		function rect( x, w, fill, level ) {
			var r = document.createElementNS( ns, 'rect' );
			r.setAttribute( 'x', String( x ) );
			r.setAttribute( 'y', '0' );
			r.setAttribute( 'width', String( w ) );
			r.setAttribute( 'height', String( H ) );
			r.setAttribute( 'fill', fill );
			if ( level ) {
				r.setAttribute( 'data-level', level );
			}
			svg.appendChild( r );
		}
		if ( 0 === total ) {
			rect( 0, W, '#e3e5e7', '' );
		} else {
			var x = 0;
			$.each( LEVELS, function ( i, level ) {
				var v = byLevel[ level ] || 0;
				if ( v <= 0 ) {
					return;
				}
				var w = ( v / total ) * W;
				rect( x, Math.max( w, 1 ), levelColors[ level ] || '#8c9196', level );
				x += w;
			} );
		}
		$.each( LEVELS, function ( i, level ) {
			$( '#twt-aeo-vis-bar [data-level-n="' + level + '"]' ).text( byLevel[ level ] || 0 );
		} );
	}

	function fmt( n ) {
		try {
			return n.toLocaleString();
		} catch ( e ) {
			return String( n );
		}
	}

	function servicesOnly() {
		return 'service' === $( '#twt-aeo-vis-scope' ).val();
	}

	// "Service pages only" with a count of 0 would ask nothing.
	$( '#twt-aeo-vis-scope' ).on( 'change', function () {
		if ( servicesOnly() && 0 === allocValue( 'per_service' ) ) {
			$allocForm.find( '[name="per_service"]' ).val( $allocForm.attr( 'data-service-default' ) || 5 );
		}
		refreshTotals();
	} );

	function refreshTotals() {
		var t = computeTotals();
		var $arith = $( '#twt-aeo-vis-arith' );
		$arith.find( '[data-q]' ).text( fmt( t.questions ) );
		$arith.find( '[data-e]' ).text( t.engines );
		$arith.find( '[data-c]' ).text( fmt( t.checks ) );
		var cap = parseInt( $allocForm.attr( 'data-cap' ), 10 ) || 0;
		var $days = $arith.find( '[data-days]' );
		if ( cap > 0 ) {
			var days = Math.max( 1, Math.ceil( t.checks / cap ) );
			$days.text( days + ' ' + ( 1 === days ? ( strings.day || 'day' ) : ( strings.days || 'days' ) ) );
		} else {
			$days.text( strings.capZero || '—' );
		}
		// The Run card repeats the arithmetic — keep it honest too.
		// It counts the run about to start, which may be the service pages alone.
		var runQ = servicesOnly() ? t.byLevel.service : t.questions;
		$( '#twt-aeo-vis-run [data-run-c]' ).text( fmt( runQ * t.perQuestion ) );
		$( '#twt-aeo-vis-run [data-run-q]' ).text( fmt( runQ ) );
		$( '#twt-aeo-vis-run [data-run-e]' ).text( t.engines );
		redrawBar( t.byLevel );
	}

	$allocForm.on( 'input change', '.twt-aeo-vis__alloc-input, input[name="engine[]"], input[name="market"]', refreshTotals );
	// The persona picker sits outside the allocation form but changes the
	// market, and so the number of checks a run costs.
	$( document ).on( 'change', '#twt-aeo-vis-persona', refreshTotals );
	// Ticking a tier changes what a run costs; changing a share changes only
	// the combined figure, but both totals are shown together.
	$( document ).on( 'input change', '[data-tier-on], [data-tier-weight]', function () {
		refreshMixTotals();
		refreshTotals();
	} );
	$( document ).on( 'change', 'input[name="market"]', refreshMixTotals );
	refreshMixTotals();

	$allocForm.on( 'click', '.twt-aeo-vis__preset', function () {
		var preset;
		try {
			preset = JSON.parse( $( this ).attr( 'data-preset' ) || '{}' );
		} catch ( e ) {
			preset = {};
		}
		$.each( FIELD_OF, function ( level, field ) {
			if ( typeof preset[ field ] !== 'undefined' ) {
				$allocForm.find( '[name="' + field + '"]' ).val( preset[ field ] );
			}
		} );
		refreshTotals();
	} );

	/* ─────────────────────────── save allocation ──────────────────────────── */

	function allocData() {
		var data = {};
		$.each( FIELD_OF, function ( level, field ) {
			data[ field ] = allocValue( field );
		} );
		data.engine = checkedEngines();
		return data;
	}

	$allocForm.on( 'submit', function ( e ) {
		e.preventDefault();
		var $status = $( '#twt-aeo-vis-save-status' );
		var data    = allocData();
		data.daily_cap       = $allocForm.find( '[name="daily_cap"]' ).val();
		data.x_handle        = $allocForm.find( '[name="x_handle"]' ).val();
		data.alternate_hosts = $allocForm.find( '[name="alternate_hosts"]' ).val();
		// The site's own market, not any persona override: a persona is a
		// property of the run, the market radio is a property of the site.
		data.market   = siteMarket();
		data.tier_mix = tierMixData();
		setStatus( $status, strings.saving || 'Saving…' );
		post( actions.save, data ).done( function ( resp ) {
			if ( resp && resp.success ) {
				setStatus( $status, ( resp.data && resp.data.message ) || 'Saved.', 'ok' );
			} else {
				setStatus( $status, errorOf( resp ), 'err' );
			}
		} ).fail( function () {
			setStatus( $status, strings.error || 'Something went wrong.', 'err' );
		} );
	} );

	/* ──────────────────────── brand & company tracking ─────────────────────── */

	var $brandForm = $( '#twt-aeo-vis-brands-form' );
	var $brandRows = $( '#twt-aeo-vis-brand-rows' );

	/* Row names carry their index. Rewrite them after any add or remove so the
	   posted array has no holes — PHP would otherwise read brand_items[2] with
	   no [0] and [1] as a sparse map, and the row order the merchant sees would
	   stop matching the order that is stored. */
	function reindexBrands() {
		$brandRows.find( '[data-brand-row]' ).each( function ( i ) {
			$( this ).find( '[data-name]' ).each( function () {
				var field = $( this ).attr( 'data-name' );
				$( this ).attr( 'name', 'brand_items[' + i + '][' + field + ']' );
			} );
		} );
	}

	$( '#twt-aeo-vis-brand-add' ).on( 'click', function () {
		var tpl = $( '#twt-aeo-vis-brand-tpl' ).html() || '';
		if ( ! tpl ) {
			return;
		}
		$brandRows.append( tpl.replace( /__i__/g, String( $brandRows.find( '[data-brand-row]' ).length ) ) );
		reindexBrands();
		$brandRows.find( '[data-brand-row]' ).last().find( 'input[data-name="label"]' ).trigger( 'focus' );
	} );

	$brandRows.on( 'click', '[data-brand-remove]', function () {
		$( this ).closest( '[data-brand-row]' ).remove();
		reindexBrands();
	} );

	function showRejects( rows ) {
		var $box = $( '#twt-aeo-vis-brand-rejects' );
		$box.empty();
		if ( ! rows || ! rows.length ) {
			$box.prop( 'hidden', true );
			return;
		}
		$( '<p>' ).text( strings.notSaved || 'Not saved — these would not match anything:' ).appendTo( $box );
		var $ul = $( '<ul>' ).appendTo( $box );
		$.each( rows, function ( _i, r ) {
			$( '<li>' )
				.append( $( '<code>' ).text( ( r.owner ? r.owner + ': ' : '' ) + r.url ) )
				.append( document.createTextNode( ' — ' + r.reason ) )
				.appendTo( $ul );
		} );
		$box.prop( 'hidden', false );
	}

	$brandForm.on( 'submit', function ( e ) {
		e.preventDefault();
		reindexBrands();
		var $status = $( '#twt-aeo-vis-brands-status' );
		setStatus( $status, strings.saving || 'Saving…' );
		var data = $( this ).serialize()
			+ '&action=' + encodeURIComponent( actions.saveBrands )
			+ '&nonce=' + encodeURIComponent( cfg.nonce );
		$.post( cfg.ajaxUrl, data ).done( function ( resp ) {
			if ( resp && resp.success ) {
				setStatus( $status, ( resp.data && resp.data.message ) || 'Saved.', 'ok' );
				showRejects( resp.data && resp.data.rejected );
			} else {
				setStatus( $status, errorOf( resp ), 'err' );
			}
		} ).fail( function () {
			setStatus( $status, strings.error || 'Something went wrong.', 'err' );
		} );
	} );

	/* ────────────────────────────── questions ─────────────────────────────── */

	var $qStatus = $( '#twt-aeo-vis-q-status' );
	var $qList   = $( '#twt-aeo-vis-q-list' );

	$( '#twt-aeo-vis-preview' ).on( 'click', function () {
		var $btn = $( this ).prop( 'disabled', true );
		setStatus( $qStatus, strings.building || 'Building…' );
		post( actions.preview, allocData() ).done( function ( resp ) {
			if ( resp && resp.success && resp.data && typeof resp.data.html === 'string' ) {
				$qList.html( resp.data.html );
				var msg = ( strings.enabledOf || '%1$s of %2$s questions enabled.' )
					.replace( '%1$s', fmt( resp.data.enabled || 0 ) )
					.replace( '%2$s', fmt( resp.data.total || 0 ) );
				setStatus( $qStatus, msg, 'ok' );
			} else {
				setStatus( $qStatus, errorOf( resp ), 'err' );
			}
		} ).fail( function () {
			setStatus( $qStatus, strings.error || 'Something went wrong.', 'err' );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	/* ───────────────────────────── service pages ───────────────────────────── */

	var $services = $( '#twt-aeo-vis-services' );

	$( '#twt-aeo-vis-services-open' ).on( 'click', function () {
		var open = $services.prop( 'hidden' );
		$services.prop( 'hidden', ! open );
		$( this ).attr( 'aria-expanded', open ? 'true' : 'false' );
	} );

	$services.on( 'click', '[data-services-tick]', function () {
		$services.find( '[data-services-found] [data-service-on]' ).prop( 'checked', '1' === $( this ).attr( 'data-services-tick' ) );
	} );

	// A page with no place of its own shows the one it will use.
	$( '#twt-aeo-vis-services-place' ).on( 'input', function () {
		$services.find( '[data-service-place]' ).attr( 'placeholder', $.trim( this.value ) || strings.everywhere || 'Everywhere' );
	} );

	$( '#twt-aeo-vis-services-build' ).on( 'click', function () {
		var $status  = $( '#twt-aeo-vis-services-status' );
		var rows     = [];
		var nameless = null;
		$services.find( '[data-service-id]' ).each( function () {
			var $label = $( this ).find( '[data-service-label]' );
			var on     = $( this ).find( '[data-service-on]' ).prop( 'checked' );
			var label  = $.trim( $label.val() );
			if ( on && ! label && ! nameless ) {
				nameless = $label;
			}
			rows.push( { id: parseInt( $( this ).attr( 'data-service-id' ), 10 ), on: on, label: label, place: $.trim( $( this ).find( '[data-service-place]' ).val() ) } );
		} );
		if ( nameless ) {
			nameless.closest( 'details' ).prop( 'open', true );
			nameless.trigger( 'focus' );
			setStatus( $status, strings.serviceName || 'Give every ticked page a service name.', 'err' );
			return;
		}
		var $btn = $( this ).prop( 'disabled', true );
		setStatus( $status, strings.building || 'Building…' );
		var data = allocData();
		data.per_service = $( '#twt-aeo-vis-services-n' ).val();
		data.services    = JSON.stringify( rows );
		data.service_place = $.trim( $( '#twt-aeo-vis-services-place' ).val() );
		post( actions.saveServices, data ).done( function ( resp ) {
			if ( ! resp || ! resp.success || ! resp.data || typeof resp.data.html !== 'string' ) {
				setStatus( $status, errorOf( resp ), 'err' );
				return;
			}
			$qList.html( resp.data.html );
			$allocForm.attr( 'data-services', resp.data.services );
			$allocForm.find( '[name="per_service"]' ).val( resp.data.per_service );
			$( '#twt-aeo-vis-services-n' ).val( resp.data.per_service );
			$( '#twt-aeo-vis-scope' ).val( resp.data.services ? 'service' : '' );
			refreshTotals();
			// Open the list on the new questions: that is what was asked for.
			if ( resp.data.services ) {
				$qList.find( '.twt-aeo-vis__q-toggle' ).trigger( 'click' );
				$qList.find( '.twt-aeo-vis__qlevel[data-level="service"] .twt-aeo-vis__qlevel-toggle' ).trigger( 'click' );
			}
			setStatus( $status, resp.data.message, 'ok' );
		} ).fail( function () {
			setStatus( $status, strings.error || 'Something went wrong.', 'err' );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	$( '#twt-aeo-vis-polish' ).on( 'click', function () {
		var $btn    = $( this ).prop( 'disabled', true );
		var offset  = 0;
		var changed = 0;
		function polishStep() {
			setStatus( $qStatus, strings.polishing || 'Asking your AI provider to rephrase the post questions…' );
			post( actions.polish, { offset: offset } ).done( function ( resp ) {
				if ( resp && resp.success && resp.data ) {
					changed += resp.data.changed || 0;
					if ( typeof resp.data.html === 'string' ) {
						$qList.html( resp.data.html );
					}
					if ( resp.data.remaining > 0 && resp.data.processed > 0 ) {
						offset = resp.data.next_offset || ( offset + resp.data.processed );
						polishStep();
						return;
					}
					var msg = ( strings.polished || '%1$s questions rephrased — saved with source “ai”.' ).replace( '%1$s', fmt( changed ) );
					setStatus( $qStatus, msg, 'ok' );
				} else {
					setStatus( $qStatus, errorOf( resp ), 'err' );
				}
				$btn.prop( 'disabled', false );
			} ).fail( function () {
				setStatus( $qStatus, strings.error || 'Something went wrong.', 'err' );
				$btn.prop( 'disabled', false );
			} );
		}
		polishStep();
	} );

	$( '#twt-aeo-vis-reset-q' ).on( 'click', function () {
		var $btn = $( this ).prop( 'disabled', true );
		setStatus( $qStatus, strings.loading || 'Loading…' );
		post( actions.resetQ, {} ).done( function () {
			window.location.reload();
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			setStatus( $qStatus, strings.error || 'Something went wrong.', 'err' );
		} );
	} );

	// Summary line ↔ the per-level boxes.
	$qList.on( 'click', '.twt-aeo-vis__q-toggle', function () {
		var $btn    = $( this );
		var $levels = $qList.find( '.twt-aeo-vis__qlevels' );
		var open    = $levels.prop( 'hidden' );
		$levels.prop( 'hidden', ! open );
		$btn.text( open ? $btn.attr( 'data-close' ) : $btn.attr( 'data-open' ) );
	} );

	// Per-level Show/Hide. While a level is collapsed its ticks travel as the
	// hidden inputs PHP rendered; showing it hands control to the checkboxes,
	// hiding it writes the current ticks back into hidden inputs. Either way a
	// save sees every level's state.
	$qList.on( 'click', '.twt-aeo-vis__qlevel-toggle', function () {
		var $btn    = $( this );
		var $level  = $btn.closest( '.twt-aeo-vis__qlevel' );
		var $list   = $level.find( '.twt-aeo-vis__qlist' );
		var $hidden = $level.find( '.twt-aeo-vis__qlevel-hidden' );
		var show    = $list.prop( 'hidden' );
		if ( show ) {
			$hidden.empty();
			$list.find( 'input[type="checkbox"]' ).prop( 'disabled', false );
			$list.prop( 'hidden', false );
			$btn.text( $btn.attr( 'data-hide' ) );
		} else {
			$list.find( 'input[type="checkbox"]:checked' ).each( function () {
				$( '<input>', { type: 'hidden', name: this.name, value: 'on' } ).appendTo( $hidden );
			} );
			$list.find( 'input[type="checkbox"]' ).prop( 'disabled', true );
			$list.prop( 'hidden', true );
			$btn.text( $btn.attr( 'data-show' ) );
		}
	} );

	/*
	 * Rewording a question. The list travels as the hidden `questions` JSON,
	 * so an edit rewrites that row: new text, source `merchant`, and the
	 * template wording kept beside it so "Use the original wording" can put
	 * it back. The id never changes, so the question's results still compare
	 * run to run.
	 */
	function questionRows() {
		var $input = $qList.find( 'input[name="questions"]' );
		var rows;
		try {
			rows = JSON.parse( $input.val() || '[]' );
		} catch ( err ) {
			rows = [];
		}
		return {
			rows: rows,
			find: function ( id ) {
				for ( var i = 0; i < rows.length; i++ ) {
					if ( rows[ i ] && String( rows[ i ].id ) === String( id ) ) {
						return rows[ i ];
					}
				}
				return null;
			},
			save: function () {
				$input.val( JSON.stringify( rows ) );
			}
		};
	}

	function finishQuestionEdit( $li ) {
		var $field = $li.find( '.twt-aeo-vis__qinput' );
		if ( ! $field.length ) {
			return;
		}
		var text = $.trim( String( $field.val() || '' ).replace( /\s+/g, ' ' ) );
		var $text = $li.find( '.twt-aeo-vis__qtext' );
		$field.remove();
		$text.prop( 'hidden', false );
		$li.find( '.twt-aeo-vis__qedit' ).text( strings.qEdit || 'Edit' );

		var list = questionRows();
		var row  = list.find( $li.attr( 'data-qid' ) );
		if ( ! row || '' === text || text === row.text ) {
			return;
		}
		if ( ! row.template_text && ( ! row.source || 'template' === row.source ) ) {
			row.template_text = row.text;
		}
		row.text   = text;
		row.source = 'merchant';
		list.save();
		$text.text( text );
		$li.find( '.twt-aeo-vis__qrestore' ).attr( 'title', row.template_text || '' ).prop( 'hidden', ! row.template_text );
		setStatus( $qStatus, strings.qUnsaved || 'Changed — click “Save question set” to keep it.' );
	}

	$qList.on( 'click', '.twt-aeo-vis__qedit', function () {
		var $li = $( this ).closest( 'li' );
		if ( $li.find( '.twt-aeo-vis__qinput' ).length ) {
			finishQuestionEdit( $li );
			return;
		}
		var $text = $li.find( '.twt-aeo-vis__qtext' );
		var $field = $( '<input>', { type: 'text', 'class': 'twt-aeo-vis__qinput large-text', maxlength: 300 } ).val( $text.text() );
		$text.prop( 'hidden', true ).after( $field );
		$( this ).text( strings.qDone || 'Done' );
		$field.trigger( 'focus' );
	} );

	// Enter finishes the edit instead of submitting the whole form; Escape abandons it.
	$qList.on( 'keydown', '.twt-aeo-vis__qinput', function ( e ) {
		var $li = $( this ).closest( 'li' );
		if ( 13 === e.which ) {
			e.preventDefault();
			finishQuestionEdit( $li );
		} else if ( 27 === e.which ) {
			e.preventDefault();
			$( this ).val( $li.find( '.twt-aeo-vis__qtext' ).text() );
			finishQuestionEdit( $li );
		}
	} );

	$qList.on( 'click', '.twt-aeo-vis__qrestore', function () {
		var $li  = $( this ).closest( 'li' );
		var list = questionRows();
		var row  = list.find( $li.attr( 'data-qid' ) );
		if ( ! row || ! row.template_text ) {
			return;
		}
		row.text   = row.template_text;
		row.source = 'template';
		delete row.template_text;
		list.save();
		$li.find( '.twt-aeo-vis__qinput' ).remove();
		$li.find( '.twt-aeo-vis__qtext' ).text( row.text ).prop( 'hidden', false );
		$li.find( '.twt-aeo-vis__qedit' ).text( strings.qEdit || 'Edit' );
		$( this ).prop( 'hidden', true );
		setStatus( $qStatus, strings.qUnsaved || 'Changed — click “Save question set” to keep it.' );
	} );

	$( '#twt-aeo-vis-q-form' ).on( 'submit', function ( e ) {
		e.preventDefault();
		// An edit still open counts — finish it so its text is in the JSON.
		$qList.find( '.twt-aeo-vis__qinput' ).each( function () {
			finishQuestionEdit( $( this ).closest( 'li' ) );
		} );
		setStatus( $qStatus, strings.saving || 'Saving…' );
		var data = $( this ).serialize()
			+ '&action=' + encodeURIComponent( actions.saveQuestions )
			+ '&nonce=' + encodeURIComponent( cfg.nonce );
		$.post( cfg.ajaxUrl, data ).done( function ( resp ) {
			if ( resp && resp.success ) {
				// Your own questions change the size of a run.
				if ( resp.data && 'number' === typeof resp.data.custom ) {
					$allocForm.attr( 'data-custom', resp.data.custom );
					refreshTotals();
				}
				setStatus( $qStatus, ( resp.data && resp.data.message ) || 'Saved.', 'ok' );
			} else {
				setStatus( $qStatus, errorOf( resp ), 'err' );
			}
		} ).fail( function () {
			setStatus( $qStatus, strings.error || 'Something went wrong.', 'err' );
		} );
	} );

	/* ─────────────────────────────── the run ──────────────────────────────── */

	var running   = false;
	var stopping  = false;
	var runId     = '';
	var netFails  = 0;
	var NET_LIMIT = 10;
	var $progress = $( '#twt-aeo-vis-progress' );
	var $runMsg   = $( '#twt-aeo-vis-run-msg' );
	var $start    = $( '#twt-aeo-vis-start' );
	var $stop     = $( '#twt-aeo-vis-stop' );
	var $resume   = $( '#twt-aeo-vis-resume' );
	var $persona  = $( '#twt-aeo-vis-persona' );

	// "Use buyer personas": saved at once, then the page reloads so the editor,
	// the picker and the Local Pack field all appear or go away together.
	$( '#twt-aeo-vis-personas-on' ).on( 'change', function () {
		var $box    = $( this );
		var $status = $( '#twt-aeo-vis-personas-on-status' );
		$box.prop( 'disabled', true );
		setStatus( $status, strings.saving || 'Saving…' );
		post( actions.personasToggle, { on: $box.is( ':checked' ) ? '1' : '0' } ).done( function ( resp ) {
			if ( resp && resp.success ) {
				window.location.reload();
			} else {
				setStatus( $status, errorOf( resp ), 'err' );
				$box.prop( 'disabled', false ).prop( 'checked', ! $box.is( ':checked' ) );
			}
		} ).fail( function () {
			setStatus( $status, strings.error || 'Something went wrong.', 'err' );
			$box.prop( 'disabled', false ).prop( 'checked', ! $box.is( ':checked' ) );
		} );
	} );

	// Keep the "Ask as" picker in step with the persona editor (persona-tags.js).
	$( document ).on( 'twtaeo:personas', function ( _e, list ) {
		var current = $persona.val();
		$persona.find( 'option' ).not( ':first' ).remove();
		( list || [] ).forEach( function ( p ) {
			if ( p && p.id && p.label ) {
				$( '<option></option>' ).val( p.id ).text( p.label ).appendTo( $persona );
			}
		} );
		$persona.val( $persona.find( 'option[value="' + current + '"]' ).length ? current : '' );
	} );

	function engineLabel( id ) {
		return engines[ id ] || id;
	}

	function showRunMsg( text ) {
		if ( text ) {
			$runMsg.text( text ).prop( 'hidden', false );
		} else {
			$runMsg.text( '' ).prop( 'hidden', true );
		}
	}

	function runUi( on ) {
		running = on;
		$start.prop( 'disabled', on );
		$resume.prop( 'disabled', on );
		$stop.prop( 'hidden', ! on ).prop( 'disabled', false );
	}

	function progressLine( cursor, total, check, followups ) {
		var line = cursor + '/' + total;
		// Follow-up turns are added as answers arrive, so the total grows:
		// say how much of it is first questions and how much follow-ups.
		if ( followups > 0 ) {
			line += ' (' + ( total - followups ) + ' ' + ( strings.firstChecks || 'first questions' ) + ' + '
				+ followups + ' ' + ( strings.followupsSoFar || 'follow-up turns so far' ) + ')';
		}
		if ( check ) {
			line += ' · ' + ( strings.last || 'last:' ) + ' ' + engineLabel( check.engine )
				+ ' · ' + ( check.verdict || 'unavailable' );
			if ( check.error ) {
				line += ' — ' + check.error;
			}
		}
		$progress.text( line );
	}

	function finishRun( reloadPage, message ) {
		runUi( false );
		stopping = false;
		if ( message ) {
			showRunMsg( message );
		}
		if ( reloadPage ) {
			var url = new URL( window.location.href );
			url.searchParams.set( 'run', runId );
			window.location.href = url.toString();
		}
	}

	function stepLoop() {
		if ( ! running ) {
			return;
		}
		if ( stopping ) {
			post( actions.stop, { run_id: runId } ).always( function () {
				finishRun( true, null );
			} );
			return;
		}
		post( actions.step, { run_id: runId } ).done( function ( resp ) {
			netFails = 0;
			resp = resp || {};
			if ( resp.busy ) {
				// The background worker holds the lock — wait, don't double-step.
				$progress.text( strings.background || 'The background worker is on it — waiting…' );
				window.setTimeout( stepLoop, 5000 );
				return;
			}
			if ( resp.done ) {
				if ( typeof resp.cursor !== 'undefined' ) {
					progressLine( resp.cursor, resp.total, resp.check, resp.followups || 0 );
				}
				$progress.text( strings.done || 'Run complete.' );
				finishRun( true, null );
				return;
			}
			if ( false === resp.ok ) {
				// Paused at the cap, or an engine lost its key: the run is saved —
				// stop the loop and say why. Anything else unexpected also ends here.
				finishRun( false, resp.error || ( strings.error || 'Something went wrong.' ) );
				return;
			}
			if ( resp.waiting ) {
				// Every other check is done; slow engines answer in the background.
				$progress.text( ( strings.waitingFor || 'Waiting for background answers:' ) + ' ' + ( resp.pending || 0 ) + ' ' + ( strings.pendingLeft || 'still out. Safe to close this page — the run finishes on its own.' ) );
				window.setTimeout( stepLoop, 5000 );
				return;
			}
			progressLine( resp.cursor, resp.total, resp.check, resp.followups || 0 );
			if ( resp.submitted ) {
				$progress.text( $progress.text() + ' · ' + ( resp.pending || 0 ) + ' ' + ( strings.inBackground || 'answering in the background' ) );
			}
			stepLoop();
		} ).fail( function () {
			netFails++;
			if ( netFails >= NET_LIMIT ) {
				finishRun( false, strings.gaveUp || 'Too many network failures — the run is saved; resume it any time.' );
				return;
			}
			$progress.text( strings.retrying || 'Retrying…' );
			window.setTimeout( stepLoop, 2000 );
		} );
	}

	// "Search from": Automatic / No location need nothing more; a country
	// shows its region list (English-first markets) or a typed region, and a city.
	var $locPick    = $( '.twt-aeo-vis__location-pick' );
	var $locCountry = $( '#twt-aeo-vis-loc-country' );
	var $locDetail  = $locPick.find( '.twt-aeo-vis__location-detail' );
	var $locRegionS = $( '#twt-aeo-vis-loc-region-select' );
	var $locRegionT = $( '#twt-aeo-vis-loc-region-text' );
	var $locCity    = $( '#twt-aeo-vis-loc-city' );
	var locRegions  = $locPick.data( 'regions' ) || {};

	function syncLocation() {
		var cc = $locCountry.val() || '';
		if ( ! cc || 'auto' === cc || 'none' === cc ) {
			$locDetail.prop( 'hidden', true );
			return;
		}
		$locDetail.prop( 'hidden', false );
		var list = locRegions[ cc ];
		if ( list && list.length ) {
			$locRegionS.empty().append( $( '<option></option>' ).val( '' ).text( strings.anyRegion || 'Any state or region' ) );
			$.each( list, function ( _i, name ) {
				$( '<option></option>' ).val( name ).text( name ).appendTo( $locRegionS );
			} );
			$locRegionS.prop( 'hidden', false );
			$locRegionT.prop( 'hidden', true ).val( '' );
		} else {
			$locRegionS.prop( 'hidden', true ).empty();
			$locRegionT.prop( 'hidden', false );
		}
	}
	$locCountry.on( 'change', syncLocation );
	syncLocation();

	$start.on( 'click', function () {
		if ( running ) {
			return;
		}
		showRunMsg( null );
		var data = allocData();
		data.scope   = $( '#twt-aeo-vis-scope' ).val() || '';
		data.persona = $persona.val() || '';
		data.journey = $( '#twt-aeo-vis-journey' ).val() || '0';
		if ( $locCountry.length ) {
			data.loc_country = $locCountry.val() || 'auto';
			data.loc_region  = $locRegionS.prop( 'hidden' ) ? ( $locRegionT.val() || '' ) : ( $locRegionS.val() || '' );
			data.loc_city    = $locCity.val() || '';
		}
		runUi( true );
		$progress.text( strings.starting || 'Starting…' );
		post( actions.start, data ).done( function ( resp ) {
			if ( resp && resp.success && resp.data && resp.data.run_id ) {
				runId    = resp.data.run_id;
				netFails = 0;
				if ( resp.data.personas_suggested ) {
					showRunMsg( strings.personasSuggested || 'Buyer personas were suggested from your site — pick one under “Ask as” for your next run.' );
				}
				progressLine( resp.data.cursor || 0, resp.data.total || 0, null );
				stepLoop();
			} else {
				finishRun( false, errorOf( resp ) );
				$progress.text( '' );
			}
		} ).fail( function () {
			finishRun( false, strings.error || 'Something went wrong.' );
			$progress.text( '' );
		} );
	} );

	$resume.on( 'click', function () {
		if ( running ) {
			return;
		}
		showRunMsg( null );
		runId    = $( this ).attr( 'data-run-id' ) || '';
		netFails = 0;
		if ( ! runId ) {
			return;
		}
		runUi( true );
		progressLine( $( this ).attr( 'data-cursor' ) || 0, $( this ).attr( 'data-total' ) || 0, null );
		stepLoop();
	} );

	$stop.on( 'click', function () {
		if ( ! running ) {
			return;
		}
		stopping = true;
		$( this ).prop( 'disabled', true );
		$progress.text( strings.stopping || 'Stopping…' );
	} );

	// Leaving mid-run: the server has every recorded check; nothing to flush.

	/* ─────────────────────────── sample data ──────────────────────────────── */

	$wrap.on( 'click', '#twt-aeo-vis-demo', function () {
		var $btn = $( this ).prop( 'disabled', true ).text( strings.loading || 'Loading…' );
		post( actions.demo, {} ).done( function ( resp ) {
			if ( resp && resp.success ) {
				var url = new URL( window.location.href );
				if ( resp.data && resp.data.run_id ) {
					url.searchParams.set( 'run', resp.data.run_id );
				}
				window.location.href = url.toString();
			} else {
				$btn.prop( 'disabled', false );
				window.alert( errorOf( resp ) );
			}
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			window.alert( strings.error || 'Something went wrong.' );
		} );
	} );

	$wrap.on( 'click', '#twt-aeo-vis-undemo', function () {
		var $btn = $( this ).prop( 'disabled', true ).text( strings.removing || 'Removing…' );
		post( actions.undemo, {} ).done( function () {
			var url = new URL( window.location.href );
			url.searchParams.delete( 'run' );
			window.location.href = url.toString();
		} ).fail( function () {
			$btn.prop( 'disabled', false );
			window.alert( strings.error || 'Something went wrong.' );
		} );
	} );

	/* ──────────────────────── run / scope navigation ──────────────────────── */

	$wrap.on( 'change', '.twt-aeo-vis__navselect', function () {
		var param = $( this ).attr( 'data-param' );
		if ( ! param ) {
			return;
		}
		var url = new URL( window.location.href );
		if ( '' === this.value ) {
			url.searchParams.delete( param );
		} else {
			url.searchParams.set( param, this.value );
		}
		window.location.href = url.toString();
	} );

	/* ─────────────────────────── answer drawers ───────────────────────────── */

	$wrap.on( 'click', '.twt-aeo-vis__cell', function () {
		var key     = $( this ).attr( 'data-drawer' );
		var $drawer = $wrap.find( '.twt-aeo-vis__drawer[data-drawer-for="' + key + '"]' );
		if ( ! $drawer.length ) {
			return;
		}
		var open = $drawer.prop( 'hidden' );
		$drawer.prop( 'hidden', ! open );
		$( this ).attr( 'aria-expanded', open ? 'true' : 'false' );
	} );

	/*
	 * "Is this you?" — one answer per cited listing. Yes registers the page
	 * and re-scores every kept run on the server; once the last question is
	 * answered and at least one was a yes, the page reloads so the numbers
	 * shown are the re-scored ones.
	 */
	var claimedAny = false;
	$( '#twt-aeo-vis-claim' ).on( 'click', '.twt-aeo-vis__claim-btn', function () {
		var $btn    = $( this );
		var $li     = $btn.closest( 'li' );
		var $box    = $( '#twt-aeo-vis-claim' );
		var $status = $( '#twt-aeo-vis-claim-status' );
		var mine    = '1' === String( $btn.attr( 'data-mine' ) );
		$li.find( '.twt-aeo-vis__claim-btn' ).prop( 'disabled', true );
		setStatus( $status, mine ? ( strings.claiming || 'Adding it and re-scoring your runs…' ) : ( strings.saving || 'Saving…' ) );
		post( actions.claimPage, { url: $li.attr( 'data-url' ), mine: mine ? 1 : 0 } ).done( function ( resp ) {
			if ( ! resp || ! resp.success ) {
				$li.find( '.twt-aeo-vis__claim-btn' ).prop( 'disabled', false );
				setStatus( $status, errorOf( resp ), 'err' );
				return;
			}
			claimedAny = claimedAny || mine;
			$li.addClass( mine ? 'is-mine' : 'is-not-mine' ).find( '.twt-aeo-vis__claim-actions' )
				.text( mine ? ( strings.claimedYes || 'Counted as you.' ) : ( strings.claimedNo || 'Not you — will not ask again.' ) );
			setStatus( $status, ( resp.data && resp.data.message ) || '', 'ok' );
			if ( ! $box.find( '.twt-aeo-vis__claim-btn:enabled' ).length && claimedAny ) {
				window.location.reload();
			}
		} ).fail( function () {
			$li.find( '.twt-aeo-vis__claim-btn' ).prop( 'disabled', false );
			setStatus( $status, strings.error || 'Something went wrong.', 'err' );
		} );
	} );

	/* ─────────────────────────────── DataForSEO ─────────────────────────────── */

	// Ask an engine on its own key or through DataForSEO. Saved at once; the
	// note under it names the model DataForSEO will actually answer with.
	$wrap.on( 'change', '.twt-aeo-vis__route-pick', function () {
		var $sel  = $( this ).prop( 'disabled', true );
		var $note = $sel.closest( 'li' ).find( '.twt-aeo-vis__route-note' );
		post( 'twtaeo_visibility_dfs_route', { engine: $sel.attr( 'data-engine' ), on: $sel.val() } ).done( function ( resp ) {
			if ( resp && resp.success ) {
				$note.text( resp.data.note || '' ).prop( 'hidden', ! resp.data.note );
			} else {
				window.alert( errorOf( resp ) );
			}
		} ).fail( function () {
			window.alert( strings.error || 'Something went wrong.' );
		} ).always( function () {
			$sel.prop( 'disabled', false );
		} );
	} );

	$wrap.on( 'click', '#twt-aeo-vis-dfs-volume', function () {
		var $btn = $( this ).prop( 'disabled', true );
		setStatus( $qStatus, strings.working || 'Working…' );
		post( 'twtaeo_visibility_dfs_volume' ).done( function ( resp ) {
			if ( resp && resp.success ) {
				if ( typeof resp.data.html === 'string' ) {
					$qList.html( resp.data.html );
				}
				setStatus( $qStatus, resp.data.message || '', 'ok' );
			} else {
				setStatus( $qStatus, errorOf( resp ), 'err' );
			}
		} ).fail( function () {
			setStatus( $qStatus, strings.error || 'Something went wrong.', 'err' );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	$wrap.on( 'click', '#twt-aeo-vis-dfs-mentions', function () {
		var $btn    = $( this ).prop( 'disabled', true );
		var $status = $( '#twt-aeo-vis-dfs-mentions-status' );
		setStatus( $status, strings.working || 'Working…' );
		post( 'twtaeo_visibility_dfs_mentions' ).done( function ( resp ) {
			if ( resp && resp.success ) {
				$( '#twt-aeo-vis-dfs-mentions-body' ).html( resp.data.html || '' );
				setStatus( $status, resp.data.message || '', 'ok' );
			} else {
				setStatus( $status, errorOf( resp ), 'err' );
			}
		} ).fail( function () {
			setStatus( $status, strings.error || 'Something went wrong.', 'err' );
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	// A People Also Ask question goes into the owner's own questions box;
	// nothing is saved until they save the question set.
	$wrap.on( 'click', '.twt-aeo-vis__paa-add', function () {
		var q   = $( this ).attr( 'data-question' ) || '';
		var box = document.getElementById( 'twt-aeo-vis-custom-q' );
		if ( ! box ) {
			window.alert( strings.paaNoList || 'Build and save a question list on the Setup tab first.' );
			return;
		}
		var lines = box.value.split( /\r?\n/ ).map( function ( l ) { return l.trim(); } ).filter( Boolean );
		if ( lines.indexOf( q ) === -1 ) {
			lines.push( q );
		}
		box.value = lines.join( '\n' );
		$( this ).replaceWith( $( '<span class="twt-aeo-vis__muted"></span>' ).text( strings.paaAdded || 'Added. Save the question set on the Setup tab to keep it.' ) );
		setStatus( $qStatus, strings.paaAdded || 'Added. Save the question set to keep it.', 'ok' );
	} );

	/* ─────────────────────────────── tabs ─────────────────────────────── */

	// Results / Setup / Traffic & Google. The tab lives in the URL hash, so a
	// reload (saving questions, a finished run) comes back to the same tab, and
	// a link to a section inside a tab (#twt-aeo-vis-brands) opens that tab.
	var $tabs  = $( '[data-vis-tab]' );
	var $panes = $( '[data-vis-pane]' );

	function showTab( id, scrollTo ) {
		if ( ! $panes.filter( '[data-vis-pane="' + id + '"]' ).length ) {
			id = 'results';
		}
		$panes.each( function () {
			this.hidden = $( this ).attr( 'data-vis-pane' ) !== id;
		} );
		$tabs.each( function () {
			var on = $( this ).attr( 'data-vis-tab' ) === id;
			$( this ).toggleClass( 'twt-aeo-tab--active', on ).attr( 'aria-selected', on ? 'true' : 'false' );
		} );
		if ( scrollTo && scrollTo.scrollIntoView ) {
			scrollTo.scrollIntoView( { block: 'start' } );
		}
	}

	function tabFromHash() {
		var hash = ( window.location.hash || '' ).replace( /^#/, '' );
		if ( ! hash ) {
			showTab( 'results' );
			return;
		}
		if ( $panes.filter( '[data-vis-pane="' + hash + '"]' ).length ) {
			showTab( hash );
			return;
		}
		var target = document.getElementById( hash );
		var $pane  = target ? $( target ).closest( '[data-vis-pane]' ) : $();
		showTab( $pane.length ? $pane.attr( 'data-vis-pane' ) : 'results', target );
	}

	$tabs.on( 'click', function ( e ) {
		e.preventDefault();
		var id = $( this ).attr( 'data-vis-tab' );
		showTab( id );
		if ( window.history && window.history.replaceState ) {
			window.history.replaceState( null, '', '#' + id );
		} else {
			window.location.hash = id;
		}
	} );
	$( window ).on( 'hashchange', tabFromHash );
	tabFromHash();

	refreshTotals();
} )( jQuery );
