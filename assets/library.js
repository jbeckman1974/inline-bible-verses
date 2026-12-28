/**
 * Filter the server-rendered library. All mutations use signed WordPress forms.
 * SPDX-License-Identifier: GPL-3.0-only
 */
( () => {
	'use strict';
	const root = document.getElementById( 'ibverses-library' );
	if ( ! root || ! root.querySelector( '.ibverses-box' ) || ! window.wp?.i18n ) {
		return;
	}
	const help = root.querySelectorAll( '.ibverses-help' );
	for ( const panel of help ) {
		panel.addEventListener( 'keydown', event => {
			if ( event.key === 'Escape' && panel.open ) {
				panel.open = false;
				panel.querySelector( 'summary' ).focus();
			}
		} );
	}
	document.addEventListener( 'click', event => {
		for ( const panel of help ) {
			if ( panel.open && ! panel.contains( event.target ) ) {
				panel.open = false;
			}
		}
	} );
	const { __, sprintf } = wp.i18n;
	const search = root.querySelector( '#ibverses-search' );
	const language = root.querySelector( '#ibverses-language' );
	const count = root.querySelector( '.ibverses-count' );
	const list = root.querySelector( '.ibverses-list' );
	const empty = root.querySelector( '.ibverses-empty' );
	const noResults = root.querySelector( '.ibverses-noresults' );
	const upload = root.querySelector( '#ibverses-transfers' );
	const imports = Array.from( root.querySelectorAll( '.ibverses-import' ) );
	const rows = Array.from( list.querySelectorAll( '.ibverses-row' ) );
	const pane = row => document.getElementById( row.getAttribute( 'aria-controls' ) );
	const normalize = value => value.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase();
	let selected = null;

	// An uncommon or unsupported language tag stays visible verbatim.
	let names;
	try {
		names = new Intl.DisplayNames( [ document.documentElement.lang || 'en' ], { type: 'language' } );
	} catch {
		names = null;
	}
	for ( const label of root.querySelectorAll( '[data-ibverses-lang]' ) ) {
		const tag = label.dataset.ibversesLang;
		try {
			label.textContent = names?.of( tag ) || tag;
		} catch {
			label.textContent = tag;
		}
	}
	const terms = new Map( rows.map( row => [ row, normalize( row.textContent + ' ' + row.dataset.key + ' ' + row.dataset.language ) ] ) );

	const groups = root.querySelectorAll( '.ibverses-remove-language' );
	let reviewing = null;

	function closeReview( focus = false ) {
		if ( ! reviewing ) {
			return;
		}
		const { panel, button } = reviewing;
		reviewing = null;
		panel.open = false;
		button.setAttribute( 'aria-expanded', 'false' );
		if ( focus ) {
			button.focus();
		}
	}

	function positionReview() {
		if ( ! reviewing ) {
			return;
		}
		const { popover, button } = reviewing;
		const trigger = button.getBoundingClientRect();
		const bounds = root.getBoundingClientRect();
		const width = popover.offsetWidth;
		const center = trigger.left + trigger.width / 2;
		const aligned = getComputedStyle( button ).direction === 'rtl' ? trigger.left : trigger.right - width;
		const left = Math.max( bounds.left, Math.min( aligned, bounds.right - width ) );
		popover.style.left = ( left - trigger.left ) + 'px';
		popover.style.setProperty( '--ibverses-tip', ( center - left ) + 'px' );
	}

	for ( const button of root.querySelectorAll( '.ibverses-delete' ) ) {
		const panel = document.getElementById( button.getAttribute( 'aria-controls' ) );
		const cancel = panel.querySelector( '.ibverses-cancel' );
		const popover = panel.querySelector( '.ibverses-popover' );
		panel.open = false;
		button.hidden = cancel.hidden = false;
		button.addEventListener( 'click', () => {
			if ( panel.open ) {
				closeReview( true );
				return;
			}
			closeReview();
			reviewing = { panel, button, popover };
			panel.open = true;
			button.setAttribute( 'aria-expanded', 'true' );
			positionReview();
			// Focus the question, never the destructive action.
			popover.focus( { preventScroll: true } );
			popover.scrollIntoView( { block: 'nearest', inline: 'nearest' } );
		} );
		cancel.addEventListener( 'click', () => closeReview( true ) );
		panel.querySelector( 'form' ).addEventListener( 'submit', event => {
			if ( reviewing?.panel !== panel || ! panel.open || button.disabled ) {
				event.preventDefault();
			}
		} );
	}
	function dismissOutside( event ) {
		if ( reviewing && ! reviewing.panel.contains( event.target ) && ! reviewing.button.contains( event.target ) ) {
			closeReview();
		}
	}
	document.addEventListener( 'click', dismissOutside );
	document.addEventListener( 'focusin', dismissOutside );
	document.addEventListener( 'keydown', event => {
		if ( reviewing && event.key === 'Escape' ) {
			event.preventDefault();
			closeReview( true );
		}
	} );
	window.addEventListener( 'resize', positionReview );
	window.addEventListener( 'pageshow', () => closeReview() );

	function select( row, reveal = false ) {
		if ( selected !== row ) {
			closeReview();
		}
		selected = row;
		for ( const item of rows ) {
			const current = item === row;
			item.setAttribute( 'aria-pressed', String( current ) );
			pane( item ).hidden = ! current;
		}
		empty.hidden = noResults.hidden = !! row;
		if ( row && reveal ) {
			const top = row.getBoundingClientRect().top - list.getBoundingClientRect().top;
			if ( top < 0 || top + row.offsetHeight > list.clientHeight ) {
				list.scrollTop += top;
			}
		}
	}

	function filter() {
		closeReview();
		const query = normalize( search.value.trim() );
		for ( const group of groups ) {
			group.hidden = !! query || group.dataset.language !== language.value;
		}
		for ( const row of rows ) {
			row.hidden = ( !! language.value && language.value !== row.dataset.language ) || ! terms.get( row ).includes( query );
		}
		const visible = rows.filter( row => ! row.hidden );
		/* translators: 1: matching editions, 2: total editions. */
		count.textContent = visible.length === rows.length ? String( rows.length ) : sprintf( __( '%1$d of %2$d', 'inline-bible-verses' ), visible.length, rows.length );
		select( selected && ! selected.hidden ? selected : visible[ 0 ], true );
	}

	function reset() {
		search.value = language.value = '';
		filter();
	}

	for ( const row of rows ) {
		row.addEventListener( 'click', () => select( row ) );
		row.addEventListener( 'keydown', event => {
			const visible = rows.filter( item => ! item.hidden );
			const current = visible.indexOf( row );
			const index = { ArrowUp: current - 1, ArrowDown: current + 1, Home: 0, End: visible.length - 1 }[ event.key ];
			if ( Number.isInteger( index ) ) {
				event.preventDefault();
				const next = visible[ Math.max( 0, Math.min( visible.length - 1, index ) ) ];
				select( next, true );
				next.focus();
			}
		} );
	}

	for ( const field of root.querySelectorAll( 'input[name="make_default"]' ) ) {
		const submit = field.form.querySelector( '.ibverses-activate' );
		const initial = submit.textContent;
		const update = () => {
			submit.textContent = field.checked ? __( 'Activate and set as default', 'inline-bible-verses' ) : initial;
		};
		field.addEventListener( 'change', update );
		update();
	}
	root.classList.add( 'ibverses-enhanced' );
	search.disabled = language.disabled = ! rows.length;
	search.addEventListener( 'input', filter );
	language.addEventListener( 'change', filter );
	root.querySelector( '.ibverses-clear' )?.addEventListener( 'click', () => {
		reset();
		search.focus();
	} );
	function openTarget() {
		const target = rows.find( row => '#' + pane( row ).id === window.location.hash );
		if ( target ) {
			selected = target;
			reset();
		}
	}
	selected = rows.find( row => row.querySelector( '.ibverses-default' ) ) || rows[ 0 ];
	reset();
	openTarget();
	window.addEventListener( 'hashchange', openTarget );

	if ( imports.length ) {
		upload.hidden = true;
		for ( const button of imports ) {
			button.hidden = false;
			button.addEventListener( 'click', () => {
				upload.hidden = ! upload.hidden && button === imports[ 0 ];
				for ( const trigger of imports ) {
					trigger.setAttribute( 'aria-expanded', String( ! upload.hidden ) );
				}
				if ( ! upload.hidden ) {
					upload.querySelector( '#ibverses-books' )?.focus();
				}
			} );
		}
	}
	// A transfer must keep its progress and stop controls within reach.
	const meters = Array.from( document.querySelectorAll( '#ibverses-library .ibverses-meter, .ibverses-download .ibverses-meter' ) );
	const observer = new MutationObserver( () => {
		const busy = meters.some( meter => ! meter.hidden );
		if ( busy ) {
			closeReview();
		}
		search.disabled = language.disabled = busy || ! rows.length;
		for ( const button of root.querySelectorAll( '.ibverses-row, .ibverses-import, .ibverses-form button, .ibverses-clear, .ibverses-delete' ) ) {
			button.disabled = busy;
		}
		if ( ! rows.length && imports.length && ! busy ) {
			const reload = upload.querySelector( '.ibverses-return' );
			const box = root.querySelector( '.ibverses-box' );
			if ( ! reload.hidden ) {
				box.hidden = true;
			}
			// Keep a way back to the first verified import even after a second file choice.
			if ( box.hidden ) {
				reload.hidden = false;
				imports[ 0 ].disabled = true;
			}
		}
	} );
	for ( const meter of meters ) {
		observer.observe( meter, { attributes: true, attributeFilter: [ 'hidden' ] } );
	}
} )();
