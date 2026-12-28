/* Preview the form's language, separator and edition choices without a network request. */
( () => {
	'use strict';

	const form = document.querySelector( '.ibverses-settings' );
	const demo = form?.querySelector( '.ibverses-demo' );
	if ( ! demo ) {
		return;
	}
	const examples = JSON.parse( demo.dataset.examples );
	const language = form.elements.namedItem( 'ibverses[language]' );
	const separator = form.elements.namedItem( 'ibverses[separator]' );
	const edition = form.elements.namedItem( 'ibverses[default]' );
	const comma = form.querySelector( 'input[type=checkbox][name="ibverses[comma]"]' );
	const extra = [ ...form.querySelectorAll( 'input[name="ibverses[languages][]"]' ) ];
	const short = demo.querySelector( '#ibverses-short' );
	const explicit = demo.querySelector( '#ibverses-explicit' );
	const citation = demo.querySelector( '#ibverses-citation' );
	const set = ( key, text ) => {
		demo.querySelector( '#ibverses-demo-' + key ).textContent = text;
	};

	function update() {
		const lang = language.value;
		comma.closest( 'label' ).hidden = separator.value === ',';
		const enabled = new Set( [ lang ] );
		for ( const box of extra ) {
			box.disabled = box.value === lang;
			if ( box.checked ) {
				enabled.add( box.value );
			}
		}
		const names = ( examples[ lang ] || [] ).filter( ( item ) => ! item.avoid.some( ( tag ) => enabled.has( tag ) ) );
		short.disabled = names.length < 2;
		const label = names[ short.checked && ! short.disabled ? 1 : 0 ]?.name;
		const sep = separator.value;
		const request = explicit?.checked;
		const input = form.querySelector( '[name="ibverses_example"]' );
		if ( label ) {
			input.placeholder = label + '3' + sep + '16';
		}
		let selected = edition.selectedOptions[ 0 ];
		if ( request ) {
			const assignments = [ ...form.querySelectorAll( '.ibverses-code input' ) ].filter( ( field ) => field.value.toUpperCase() === 'KJV' );
			selected = assignments.length === 1 ? [ ...edition.options ].find( ( option ) => assignments[ 0 ].name === 'ibverses[codes][' + option.value + ']' && option.dataset.code === 'KJV' ) : null;
		}
		citation.lang = lang;
		citation.textContent = label ? label + '3' + sep + '16' + ( request ? ' (KJV)' : '' ) : demo.dataset.plain;
		set( 'book', label ? 'JHN' : '—' );
		set( 'edition', label && selected?.value ? selected.textContent : demo.dataset.plain );
		set( 'language', label && selected?.dataset.language || '—' );
		const other = sep === ',' ? '3:16' : comma.checked ? '3,16' : lang.startsWith( 'zh' ) ? '3：16' : '3:16–18';
		set( 'other', label ? label + other + ( request ? ' (KJV)' : '' ) : '—' );
	}

	form.addEventListener( 'input', update );
	form.addEventListener( 'change', update );
	update();
	demo.hidden = false;
} )();

/* Limit both book controls to the current library until the administrator opts in. */
( () => {
	'use strict';

	const root = document.getElementById( 'ibverses-names' );
	if ( ! root ) {
		return;
	}
	const toggle = root.querySelector( 'input[type=checkbox][name=ibverses_all]' );
	const review = root.querySelector( '#ibverses-review-form' );
	const language = review.querySelector( 'select[name=ibverses_lang]' );
	const picker = review.querySelector( '#ibverses-book-choices' );
	const suggestions = root.querySelector( '#ibverses-book-ids' );
	const details = root.querySelector( '.ibverses-reviewed' );
	const status = root.querySelector( '#ibverses-name-count' );
	const grid = root.querySelector( '.ibverses-alias-grid' );
	const titles = Object.entries( JSON.parse( root.dataset.titles ) );
	const active = new Set( JSON.parse( root.dataset.active ) );

	// Never offer an action for the last book while a different one is selected.
	function matchDetails() {
		if ( details ) {
			details.hidden = picker.value !== details.dataset.book || language.value !== details.dataset.language;
		}
	}

	function filter() {
		const all = toggle.checked;
		const before = picker.value;
		const books = all ? titles : titles.filter( ( [ id ] ) => active.has( id ) );
		const choices = document.createDocumentFragment();
		const hints = document.createDocumentFragment();
		for ( const [ id, title ] of books ) {
			const option = document.createElement( 'option' );
			option.value = id;
			option.textContent = title;
			hints.append( option.cloneNode( true ) );
			option.textContent = title + ' · ' + id;
			choices.append( option );
		}
		picker.replaceChildren( choices );
		suggestions.replaceChildren( hints );
		picker.disabled = ! books.length;
		if ( books.length ) {
			const fallback = all || active.has( 'JHN' ) ? 'JHN' : books[ 0 ][ 0 ];
			picker.value = books.some( ( [ id ] ) => id === before ) ? before : fallback;
		}
		root.querySelector( '.ibverses-book-controls' ).hidden = ! books.length;
		root.querySelector( '.ibverses-no-books' ).hidden = !! books.length;
		for ( const field of root.querySelectorAll( 'input[type=hidden][name=ibverses_all]' ) ) {
			field.disabled = ! all;
		}
		const hint = root.querySelector( '.ibverses-other-meanings' );
		if ( hint ) {
			hint.hidden = all;
		}
		for ( const item of root.querySelectorAll( '[data-other-book]' ) ) {
			item.hidden = ! all;
		}
		const warning = root.querySelector( '.ibverses-name-warning' );
		if ( warning ) {
			warning.hidden = ! warning.querySelector( 'li:not([hidden])' );
		}
		if ( grid ) {
			grid.hidden = ! grid.querySelector( 'tbody tr:not([hidden])' );
		}
		status.textContent = all ? status.dataset.total : status.dataset.current;
		matchDetails();
	}

	toggle.addEventListener( 'change', filter );
	review.addEventListener( 'change', matchDetails );
	window.addEventListener( 'pageshow', filter );
} )();
