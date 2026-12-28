/**
 * Local USFM / USJ conversion. Only normalized records cross the authenticated site boundary.
 * SPDX-License-Identifier: GPL-3.0-only
 */
( function ( codec ) {
	'use strict';

	const panel = document.getElementById( 'ibverses-transfers' );
	if ( ! panel || ! codec || ! window.wp?.i18n || ! window.isSecureContext || ! window.crypto?.subtle ||
		! window.TextEncoder || ! window.TextDecoder || ! window.AbortController || ! window.fetch || ! Blob.prototype.arrayBuffer ) {
		return;
	}
	const endpoint = new URL( panel.dataset.url, window.location.href );
	if ( endpoint.origin !== window.location.origin || ! panel.dataset.nonce ) {
		return;
	}
	const { __, sprintf } = wp.i18n;
	const encoder = new TextEncoder();
	const mib = 1024 * 1024;
	const hash = value => typeof value === 'string' && /^[0-9a-f]{64}$/.test( value );
	const fields = [ 'translation_id', 'language', 'edition_id', 'revision', 'code', 'title', 'versification', 'coverage', 'pronunciation', 'books' ];
	const canonical = ( 'GEN EXO LEV NUM DEU JOS JDG RUT 1SA 2SA 1KI 2KI 1CH 2CH EZR NEH EST JOB PSA PRO ECC SNG ' +
		'ISA JER LAM EZK DAN HOS JOL AMO OBA JON MIC NAM HAB ZEP HAG ZEC MAL MAT MRK LUK JHN ACT ROM 1CO 2CO ' +
		'GAL EPH PHP COL 1TH 2TH 1TI 2TI TIT PHM HEB JAS 1PE 2PE 1JN 2JN 3JN JUD REV' ).split( ' ' );
	const picker = panel.querySelector( '#ibverses-books' );
	const options = panel.querySelector( '.ibverses-reading-options' );
	const reading = panel.querySelector( '#ibverses-reading-copy' );
	const subset = panel.querySelector( '#ibverses-subset' );
	const subsetOptions = panel.querySelector( '.ibverses-subset' );
	const stage = panel.querySelector( '.ibverses-stage' );
	const refresh = panel.querySelector( '#ibverses-refresh-names' );
	const details = panel.querySelector( 'fieldset:not(.ibverses-reading-options)' );
	const buttons = document.querySelectorAll( '.ibverses-download [data-format]' );
	let active, selection, token;

	function check( valid, code = 'invalid_format' ) {
		if ( ! valid ) {
			throw Object.assign( new Error( code ), { code } );
		}
	}

	// Do not echo parser exceptions, server responses, file paths or passage text.
	function message( code ) {
		switch ( code ) {
			case 'invalid_format':
				return __( 'Choose a single translation ZIP or all USFM or USJ books in the same format.', 'inline-bible-verses' );
			case 'zip_one':
				return __( 'Choose one ZIP in one format for a single edition. Extract multi-edition backups first and restore one folder at a time.', 'inline-bible-verses' );
			case 'invalid_zip':
				return __( 'This ZIP is damaged or unsupported. Use a standard, unencrypted Stored or Deflate ZIP with books at the top level or inside one folder.', 'inline-bible-verses' );
			case 'zip_files':
				return __( 'This ZIP includes unsupported files. Choose an edition containing only USFM or USJ books.', 'inline-bible-verses' );
			case 'archive_size':
				return __( 'The ZIP exceeds 68 MiB. Select a smaller ZIP or choose the individual books together.', 'inline-bible-verses' );
			case 'book_count':
				return __( 'Imports are limited to 256 books. Select fewer books for a partial edition.', 'inline-bible-verses' );
			case 'book_size':
				return __( 'Each book must be 8 MiB or smaller. Choose a smaller reading copy.', 'inline-bible-verses' );
			case 'edition_size':
				return __( 'The files exceed 64 MiB after opening. Select fewer books for a partial edition.', 'inline-bible-verses' );
			case 'encoding':
				return __( 'Save each book as UTF-8 text and try again.', 'inline-bible-verses' );
			case 'zip_browser':
				return __( 'This browser cannot open Deflate ZIPs. Update the browser or select uncompressed reading books.', 'inline-bible-verses' );
			case 'zip_reading':
				return __( 'Review the annotated USFM options above. Choose whether to create a plain reading copy before staging.', 'inline-bible-verses' );
			case 'invalid_metadata':
				return __( 'Check the edition details. Select every file from just one translation, language and revision.', 'inline-bible-verses' );
			case 'invalid_text':
				return __( 'Check that each file contains valid UTF-8 text and supported pronunciation marks.', 'inline-bible-verses' );
			case 'missing_books':
				return __( 'This export declares more books. Select all its files together to restore it, or choose a separate partial edition.', 'inline-bible-verses' );
			case 'subset_id':
				return __( 'Choose a different edition ID for this selection.', 'inline-bible-verses' );
			case 'invalid_coverage':
				return __( 'Check the declared coverage, duplicate books and the order of chapters and verses. Gaps are allowed.', 'inline-bible-verses' );
			case 'unsupported_markup':
				return __( 'Unsupported markup. Use the reading-text version of the book and keep your original.', 'inline-bible-verses' );
			case 'file_limit':
				return active.host === panel
					? __( 'The reading data exceeds an import limit. Try a simpler reading copy or a partial edition.', 'inline-bible-verses' )
					: __( 'Check the file and edition limits. For ZIPs over 128 MiB, download one revision at a time.', 'inline-bible-verses' );
			case 'names_conflict':
				return __( 'The original files, edition details or saved book names differ. Check them and retry. No names were changed.', 'inline-bible-verses' );
			case 'revision_conflict':
				return __( 'This revision has different content. Check the original or assign a new revision.', 'inline-bible-verses' );
			case 'missing_labels':
			case 'copy_mismatch':
			case 'incomplete':
				return __( 'Verification failed. Restore the original edition, labels or catalog and reload the library.', 'inline-bible-verses' );
			case 'pending':
				return __( 'Another import is unfinished. Resume with its original files or confirm that it can be discarded.', 'inline-bible-verses' );
			case 'denied':
			case 'rest_cookie_invalid_nonce':
				return __( 'Check permissions and sign in again. Reload the library before retrying.', 'inline-bible-verses' );
			case 'busy':
				return __( 'Another operation is in progress. Wait for it to finish and retry.', 'inline-bible-verses' );
			case 'storage_failed':
				return __( 'Check database permissions and available space, then retry.', 'inline-bible-verses' );
			default:
				if ( active.operation ) {
					const step = {
						names: __( 'Checking book names', 'inline-bible-verses' ),
						start: __( 'Sending the book list', 'inline-bible-verses' ),
						append: __( 'Sending verses', 'inline-bible-verses' ),
						finish: __( 'Checking the stored copy', 'inline-bible-verses' ),
					}[ active.operation ] || __( 'Transfer', 'inline-bible-verses' );
					if ( Number.isInteger( active.http ) && active.http >= 100 && active.http <= 599 ) {
						/* translators: 1: transfer step, 2: HTTP response status. */
						return sprintf( __( '%1$s failed (HTTP %2$d). Check the site’s REST API and security logs before retrying.', 'inline-bible-verses' ), step, active.http );
					}
					/* translators: %s: transfer step. */
					return sprintf( __( '%s stopped before a response arrived. Check the connection and retry.', 'inline-bible-verses' ), step );
				}
				return __( 'Transfer stopped. Check the connection and REST API, then retry.', 'inline-bible-verses' );
		}
	}

	function status( host, text, error = false ) {
		const output = host.querySelector( '.ibverses-status' );
		output.classList.toggle( 'ibverses-error', error );
		if ( output.textContent !== text ) {
			output.textContent = text;
		}
	}

	function progress( text, value, total ) {
		const bar = active.host.querySelector( 'progress' );
		if ( total ) {
			bar.max = total;
			bar.value = value;
			/* translators: 1: transfer stage, 2: percentage complete. */
			text = sprintf( __( '%1$s %2$d%%', 'inline-bible-verses' ), text, 5 * Math.floor( 20 * value / total ) );
		} else {
			bar.removeAttribute( 'value' );
		}
		status( active.host, text );
	}

	// Only one transfer at a time. An abort leaves the last confirmed server offset available.
	async function run( host, task, canStop = true ) {
		if ( active ) {
			return;
		}
		const controller = new AbortController();
		const meter = host.querySelector( '.ibverses-meter' );
		const stop = host.querySelector( '.ibverses-stop' );
		const discard = panel.querySelector( '.ibverses-discard' );
		const trigger = document.activeElement;
		active = { host, signal: controller.signal };
		for ( const button of buttons ) {
			button.disabled = true;
		}
		if ( picker ) {
			reading.disabled = subset.disabled = picker.disabled = stage.disabled = details.disabled = discard.disabled = true;
		}
		if ( refresh ) {
			refresh.disabled = true;
		}
		stop.onclick = () => controller.abort();
		stop.hidden = ! canStop;
		meter.hidden = false;
		try {
			status( host, await task() );
		} catch ( error ) {
			status( host, controller.signal.aborted
				? __( 'Stopped. Retry the transfer to continue.', 'inline-bible-verses' )
				: message( error.limit || error.code ), error.code !== 'zip_reading' );
			if ( picker && host === panel && selection && ! refresh?.checked ) {
				stage.textContent = __( 'Retry import', 'inline-bible-verses' );
			}
		} finally {
			stop.onclick = null;
			meter.hidden = true;
			active = null;
			for ( const button of buttons ) {
				button.disabled = false;
			}
			if ( picker ) {
				reading.disabled = subset.disabled = picker.disabled = discard.disabled = false;
				stage.disabled = ! selection;
				details.disabled = details.hidden;
			}
			if ( refresh ) {
				refresh.disabled = Boolean( token );
			}
			if ( trigger && ( document.activeElement === document.body || document.activeElement === stop ) ) {
				const next = trigger.disabled && host === panel ? panel.querySelector( '.ibverses-return' ) : trigger;
				next.focus();
			}
		}
	}

	async function request( data ) {
		const body = JSON.stringify( data );
		check( encoder.encode( body ).length <= 512 * 1024, 'file_limit' );
		active.operation = data.op;
		active.http = 0;
		const response = await fetch( endpoint, {
			method: 'POST', credentials: 'same-origin', mode: 'same-origin', redirect: 'error', cache: 'no-store',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': panel.dataset.nonce },
			body, signal: active.signal,
		} );
		active.http = response.status;
		const payload = await response.json();
		check( response.ok && payload && typeof payload === 'object' && ! Array.isArray( payload ),
			payload?.code || 'connection' );
		active.operation = null;
		return payload;
	}

	// Match PHP JSON_UNESCAPED_UNICODE, including slash escaping and one LF after every tuple.
	async function digest( rows ) {
		const chunks = [];
		let bytes = 0;
		for ( let start = 0; start < rows.length; start += 500 ) {
			const chunk = rows.slice( start, start + 500 ).map( row => JSON.stringify( row ) + '\n' ).join( '' )
				.replaceAll( '/', '\\/' ).replaceAll( '\u2028', '\\u2028' ).replaceAll( '\u2029', '\\u2029' );
			const encoded = encoder.encode( chunk );
			bytes += encoded.length;
			check( bytes <= 64 * mib, 'file_limit' );
			chunks.push( encoded );
		}
		const result = await crypto.subtle.digest( 'SHA-256', await new Blob( chunks ).arrayBuffer() );
		return Array.from( new Uint8Array( result ), byte => byte.toString( 16 ).padStart( 2, '0' ) ).join( '' );
	}

	function compareRows( a, b ) {
		return Number( a[ 5 ] === 'heading' ) - Number( b[ 5 ] === 'heading' ) ||
			( a[ 0 ] < b[ 0 ] ? -1 : a[ 0 ] > b[ 0 ] ? 1 : 0 ) ||
			a[ 1 ] - b[ 1 ] || a[ 2 ] - b[ 2 ] || a[ 4 ] - b[ 4 ];
	}

	function compareBooks( a, b ) {
		const order = book => canonical.includes( book ) ? canonical.indexOf( book ) : canonical.length;
		return a.ordinal - b.ordinal || order( a.book ) - order( b.book ) || ( a.book < b.book ? -1 : 1 );
	}

	// Only numbered, single-edition USFM packages can offer the optional reading-copy profile.
	// Never infer permission, provenance or publication metadata from the name.
	function publisher( files, ignored ) {
		const matches = files.map( file => /^(\d{2,3})-([A-Z0-9]{3})([a-z][a-z0-9-]{1,48})\.usfm$/.exec( file.name ) );
		if ( ! ignored.includes( 'copr.htm' ) || ! matches.some( Boolean ) ) {
			check( ! ignored.length, 'zip_files' );
			return null;
		}
		check( matches.every( item => item && item[ 3 ] === matches[ 0 ][ 3 ] ), 'zip_one' );
		check( new Set( matches.map( item => Number( item[ 1 ] ) ) ).size === matches.length, 'invalid_coverage' );
		const codes = matches.map( item => item[ 2 ] );
		check( new Set( codes ).size === codes.length, 'invalid_coverage' );
		const front = codes.filter( code => [ 'FRT', 'INT' ].includes( code ) );
		options.hidden = false;
		const notices = [
			/* translators: %d: number of Scripture books found. */
			sprintf( __( 'Scripture books in this ZIP — %d.', 'inline-bible-verses' ), codes.length - front.length ),
		];
		if ( ignored.length || front.length ) {
			/* translators: %s: publisher files and introductory book identifiers. */
			notices.push( sprintf( __( 'Outside the reading copy — %s.', 'inline-bible-verses' ), front.concat( ignored ).join( ', ' ) ) );
		}
		options.querySelector( '.ibverses-inventory' ).textContent = notices.join( ' ' );
		check( reading.checked, 'zip_reading' );
		return { codes, front };
	}

	async function openSelection() {
		const selected = Array.from( picker.files );
		if ( ! selected.some( file => /\.zip$/i.test( file.name ) ) ) {
			return { files: selected };
		}
		check( selected.length === 1, 'zip_one' );
		progress( __( 'Checking ZIP in this browser…', 'inline-bible-verses' ) );
		const { files, ignored } = await window.ibVersesArchive.read( selected[ 0 ], active.signal );
		return { files, source: publisher( files, ignored ) };
	}

	async function parseFiles( pronunciation ) {
		const { files, source: publication } = await openSelection();
		const books = [];
		let format, count = 0, bytes = 0, chapters = 0, positions = 0, gaps = 0;
		check( files.length );
		check( files.length <= 256, 'book_count' );
		for ( const file of files ) {
			const ext = /\.(usfm|usj)$/i.exec( file.name )?.[ 1 ].toLowerCase();
			check( ext && ( ! format || format === ext ) );
			format = ext;
			check( file.size > 0 );
			check( file.size <= 8 * mib, 'book_size' );
			bytes += file.size;
			check( bytes <= 64 * mib, 'edition_size' );
		}
		for ( const [ index, file ] of files.entries() ) {
			const bytesRead = await file.arrayBuffer();
			check( ! active.signal.aborted && bytesRead.byteLength === file.size );
			let source;
			try {
				source = new TextDecoder( 'utf-8', { fatal: true } ).decode( bytesRead );
			} catch {
				check( false, 'encoding' );
			}
			progress( __( 'Checking books', 'inline-bible-verses' ), index + 1, files.length );
			const code = publication?.codes[ index ];
			if ( publication ) {
				check( /^\\id\s+([A-Z0-9]{3})(?:\s|$)/.exec( source )?.[ 1 ] === code && ! /\\id\s/.test( source.slice( 1 ) ), 'invalid_metadata' );
				if ( publication.front.includes( code ) ) {
					check( ! /\\[cv]\s/.test( source ), 'invalid_coverage' );
					continue;
				}
			}
			const input = publication ? window.ibVersesReadingCopy.convert( source ) : source;
			const book = codec.parse( input, format, pronunciation );
			check( ! /^\d{3}$/.test( book.book ) && ( ! publication || code === book.book ), 'invalid_metadata' );
			if ( publication ) {
				book.order = parseInt( file.name, 10 );
			}
			count += book.rows.length;
			chapters += book.chapters.length;
			positions += book.chapters.reduce( ( sum, limit ) => sum + limit, 0 );
			gaps += codec.gapCount( book.rows );
			check( count <= 220000 && chapters <= 5000 && positions <= 200000 && gaps <= 5000, 'file_limit' );
			books.push( book );
		}
		check( books.length, 'invalid_coverage' );
		books.sort( publication ? ( a, b ) => a.order - b.order : compareBooks );
		const meta = books[ 0 ].meta;
		check( new Set( books.map( book => book.book ) ).size === books.length, 'invalid_coverage' );
		const partial = meta.books !== undefined && books.length < meta.books;
		check( meta.books === undefined || books.length <= meta.books, 'invalid_coverage' );
		const ordered = books.some( book => book.ordinal ) || meta.books !== undefined;
		books.forEach( ( book, index ) => {
			check( fields.every( key => book.meta[ key ] === meta[ key ] ), 'invalid_metadata' );
			check( ! ordered || ( book.ordinal > ( books[ index - 1 ]?.ordinal || 0 ) &&
				( meta.books === undefined || book.ordinal <= meta.books ) ), 'invalid_coverage' );
		} );
		if ( partial ) {
			subsetOptions.hidden = false;
			check( subset.checked, 'missing_books' );
		}
		return { books, meta, partial };
	}

	function stageLabel() {
		stage.textContent = refresh?.checked
			? __( 'Refresh book names', 'inline-bible-verses' )
			: __( 'Stage translation', 'inline-bible-verses' );
	}

	async function choose( fresh = false ) {
		selection = null;
		if ( fresh ) {
			options.hidden = subsetOptions.hidden = true;
			reading.checked = subset.checked = false;
		}
		panel.querySelector( '.ibverses-return' ).hidden = true;
		stageLabel();
		details.hidden = true;
		const summary = panel.querySelector( '.ibverses-summary' );
		summary.textContent = '';
		if ( ! picker.files.length ) {
			return '';
		}
		selection = await parseFiles( 'literal' );
		const { books, meta, partial } = selection;
		const embedded = ! partial && fields.every( key => meta[ key ] !== undefined );
		details.hidden = embedded;
		if ( ! embedded ) {
			for ( const input of details.elements ) {
				if ( partial && [ 'edition_id', 'title' ].includes( input.name ) ) {
					input.value = '';
					input.disabled = false;
					continue;
				}
				const value = partial && input.name === 'coverage' ? 'partial' : meta[ input.name ];
				input.disabled = value !== undefined && ( input.name !== 'pronunciation' || value === 'marked' || partial );
				input.value = value ?? input.defaultValue ?? input.options[ 0 ].value;
			}
		}
		// Include each last position so the author can review outside files with no coverage declaration.
		const ends = books.map( book => book.book + ' ' + book.chapters.length + ':' + book.chapters.at( -1 ) );
		const identity = embedded ? [ meta.title, meta.code, meta.language, meta.edition_id, 'r' + meta.revision ].join( ' · ' ) + '\n' : '';
		/* translators: %s: selected books and their final chapter and verse. */
		summary.textContent = identity + sprintf( __( 'Last positions in reading order — %s', 'inline-bible-verses' ), ends.join( ', ' ) );
		/* translators: %d: number of books checked. */
		return sprintf( __( 'Books checked — %d. Review the details before staging.', 'inline-bible-verses' ), books.length );
	}

	// A marker column has one line per book. The codec rejects embedded control characters.
	// Send these fields only when finishing a verified upload or explicitly refreshing names.
	function sourceColumns( books ) {
		const markers = new Set( books.flatMap( book => Object.keys( book.source_names ) ) );
		const columns = {};
		let bytes = 0;
		for ( const marker of markers ) {
			columns[ marker ] = books.map( book => book.source_names[ marker ] || '' ).join( '\n' );
			bytes += encoder.encode( columns[ marker ] ).length;
			check( bytes <= 256 * 1024, 'file_limit' );
		}
		return columns;
	}

	async function upload() {
		progress( __( 'Verifying the edition…', 'inline-bible-verses' ) );
		const meta = { ...selection.meta, books: selection.books.length };
		if ( ! details.hidden ) {
			for ( const input of details.elements ) {
				meta[ input.name ] = input.name === 'revision' ? Number( input.value ) : input.value;
			}
		}
		check( ! selection.partial || meta.edition_id !== selection.meta.edition_id, 'subset_id' );
		const parsed = meta.pronunciation === selection.meta.pronunciation ? selection : await parseFiles( meta.pronunciation );
		check( parsed.meta.pronunciation === meta.pronunciation, 'invalid_metadata' );
		// Preserve reading order explicitly. Send the same comma-separated chapter limits as the book files.
		const books = Object.create( null );
		const order = [];
		for ( const { book, full_name, short_name, chapters } of parsed.books ) {
			order.push( book );
			books[ book ] = { full_name, short_name, chapters: chapters.join( ',' ) };
		}
		const rows = parsed.books.flatMap( book => book.rows ).sort( compareRows );
		const columns = sourceColumns( parsed.books );
		const identity = { meta, book_order: order.join( ' ' ), books, rows: rows.length, digest: await digest( rows ) };
		const start = await request( refresh?.checked
			? { op: 'names', ...identity, source_names: columns }
			: { op: 'start', ...identity } );
		let { result, id } = start;
		if ( refresh?.checked ) {
			check( hash( id ) && [ 'refreshed', 'unchanged' ].includes( result ), 'connection' );
			refresh.checked = false;
			stageLabel();
		} else if ( result !== 'already_staged' ) {
			check( hash( start.token ) && Number.isInteger( start.offset ) && start.offset >= 0 && start.offset <= rows.length, 'connection' );
			token = start.token;
			panel.querySelector( '.ibverses-discard' ).hidden = false;
			let offset = start.offset;
			while ( offset < rows.length ) {
				progress( __( 'Staging rows', 'inline-bible-verses' ), offset, rows.length );
				// Bound both size and field count for inspecting proxies (96 × 8 values + 3 envelope fields).
				let end = offset, bytes = 256;
				while ( end < Math.min( offset + 96, rows.length ) ) {
					bytes += encoder.encode( JSON.stringify( rows[ end ] ) ).length + 1;
					if ( bytes > 512 * 1024 ) {
						break;
					}
					end++;
				}
				check( end > offset, 'file_limit' );
				const reply = await request( { op: 'append', token, offset, rows: rows.slice( offset, end ) } );
				check( reply.offset === end, 'connection' );
				offset = end;
			}
			progress( __( 'Checking the stored copy…', 'inline-bible-verses' ) );
			active.host.querySelector( '.ibverses-stop' ).hidden = true;
			( { result, id } = await request( { op: 'finish', token, source_names: columns } ) );
			check( [ 'repaired', 'staged', 'already_staged' ].includes( result ), 'connection' );
		}
		token = undefined;
		panel.querySelector( '.ibverses-discard' ).hidden = true;
		panel.querySelector( '.ibverses-discard' ).dataset.discard = '';
		const pending = document.getElementById( 'ibverses-pending' );
		if ( pending ) {
			pending.hidden = true;
		}
		const starter = document.getElementById( 'ibverses-starter' );
		if ( starter ) {
			starter.hidden = true;
		}
		selection = null;
		picker.value = '';
		options.hidden = subsetOptions.hidden = true;
		details.hidden = true;
		panel.querySelector( '.ibverses-summary' ).textContent = meta.title;
		const empty = document.getElementById( 'ibverses-no-editions' );
		if ( empty ) {
			empty.hidden = true;
		}
		// A fragment alone only scrolls. Make a fresh GET even after a settings POST or a previous import.
		const reload = panel.querySelector( '.ibverses-return' );
		const destination = new URL( reload.href );
		destination.searchParams.set( 'ibverses_refresh', String( Date.now() ) );
		destination.hash = hash( id ) ? 'ibverses-edition-' + id : 'ibverses-library';
		reload.href = destination.href;
		reload.hidden = false;
		if ( result === 'unchanged' ) {
			return __( 'The saved book names already match these files.', 'inline-bible-verses' );
		}
		if ( result === 'refreshed' ) {
			return __( 'Book names restored. Reload the library to review them.', 'inline-bible-verses' );
		}
		if ( result === 'repaired' ) {
			return __( 'Edition details restored. Reload the library to verify your selection.', 'inline-bible-verses' );
		}
		return result === 'already_staged'
			? __( 'A verified copy already exists. Reload the library to review it.', 'inline-bible-verses' )
			: __( 'WordPress copy staged. Choose Reload library to review the edition, then activate it when ready.', 'inline-bible-verses' );
	}

	async function discard() {
		progress( __( 'Discarding unfinished import…', 'inline-bible-verses' ) );
		const discardNonce = panel.querySelector( '.ibverses-discard' ).dataset.discard;
		check( token || discardNonce, 'denied' );
		const reply = await request( token ? { op: 'cancel', token } : { op: 'cancel', discard: discardNonce } );
		check( reply.result === 'cancelled', 'connection' );
		token = undefined;
		panel.querySelector( '.ibverses-discard' ).hidden = true;
		panel.querySelector( '.ibverses-discard' ).dataset.discard = '';
		const pending = document.getElementById( 'ibverses-pending' );
		if ( pending ) {
			pending.hidden = true;
		}
		stageLabel();
		return __( 'Unfinished import discarded. Existing editions remain available.', 'inline-bible-verses' );
	}

	function save( file, name ) {
		check( ! active.signal.aborted );
		const link = document.createElement( 'a' );
		const url = URL.createObjectURL( file );
		link.href = url;
		link.download = name;
		document.body.appendChild( link );
		try {
			link.click();
		} finally {
			link.remove();
			setTimeout( () => URL.revokeObjectURL( url ), 60000 );
		}
	}

	async function download( target, format ) {
		check( [ 'usfm', 'usj' ].includes( format ) && ( target === 'all' || hash( target ) ) );
		progress( __( 'Checking the library…', 'inline-bible-verses' ) );
		const { stamp, items } = await request( { op: 'list', target } );
		check( hash( stamp ) && Array.isArray( items ) && items.length && items.length <= 500, 'incomplete' );
		check( target === 'all' || ( items.length === 1 && items[ 0 ].id === target ), 'copy_mismatch' );
		const files = [], names = new Set();
		let total = 0, done = 0, bytes = 22;
		for ( const item of items ) {
			check( hash( item.id ) && hash( item.digest ) && Number.isInteger( item.rows ) &&
				item.rows > 0 && item.rows <= 220000 && Array.isArray( item.books ) &&
				item.books.length > 0 && item.books.length <= 256 && item.books.length === item.meta.books, 'incomplete' );
			total += item.rows;
		}
		for ( const { id, meta, books, rows, digest: expected } of items ) {
			const key = 'ibv-' + [ meta.translation_id, meta.language, meta.edition_id, 'r' + meta.revision ].join( '.' );
			check( /^ibv-[a-z][a-z0-9-]{0,31}\.[a-z0-9-]{2,14}\.[a-z0-9][a-z0-9-]{0,31}\.r[1-9]\d{0,9}$/.test( key ), 'invalid_metadata' );
			const groups = new Map( books.map( book => [ book.book, [] ] ) );
			check( groups.size === books.length, 'copy_mismatch' );
			const readings = [];
			while ( readings.length < rows ) {
				progress( __( 'Downloading rows', 'inline-bible-verses' ), done, total );
				const reply = await request( { op: 'read', id, stamp, offset: readings.length } );
				check( Array.isArray( reply.rows ) && reply.rows.length && reply.rows.length <= 500 &&
					readings.length + reply.rows.length <= rows, 'incomplete' );
				for ( const row of reply.rows ) {
					check( Array.isArray( row ) && row.length === 8 && groups.has( row[ 0 ] ), 'copy_mismatch' );
					groups.get( row[ 0 ] ).push( row );
					readings.push( row );
					done++;
				}
			}
			progress( __( 'Verifying the download…', 'inline-bible-verses' ) );
			check( await digest( readings ) === expected, 'copy_mismatch' );
			let edition = 0;
			for ( const [ index, book ] of books.entries() ) {
				check( ! active.signal.aborted && /^[A-Z0-9]{3}$/.test( book.book ), 'invalid_metadata' );
				const ordinal = index + 1;
				const name = key + '/' + String( ordinal ).padStart( 3, '0' ) + '-' + book.book + '.' + format;
				check( ! names.has( name ), 'copy_mismatch' );
				names.add( name );
				const text = codec.serialize( { ...book, meta, ordinal, rows: groups.get( book.book ) }, format );
				const data = encoder.encode( text );
				edition += data.length;
				bytes += data.length + 76 + 2 * name.length;
				check( data.length && data.length <= 8 * mib && edition <= 64 * mib && bytes <= 128 * mib && files.length < 65534, 'file_limit' );
				files.push( { name, bytes: data } );
				if ( index % 8 === 0 ) {
					await new Promise( resolve => setTimeout( resolve, 0 ) );
				}
			}
		}
		if ( target !== 'all' && files.length === 1 ) {
			save( new Blob( [ files[ 0 ].bytes ], { type: 'application/octet-stream' } ), files[ 0 ].name.replace( '/', '.' ) );
		} else {
			const prefix = target === 'all' ? 'ibv-library' : files[ 0 ].name.split( '/' )[ 0 ];
			save( window.ibVersesArchive.zip( files ), prefix + '-' + format + '.zip' );
		}
		return __( 'Download prepared. Check your downloads and keep the files private.', 'inline-bible-verses' );
	}

	const checks = panel.querySelector( '.ibverses-checks' );
	panel.querySelector( '.ibverses-unavailable' ).hidden = true;
	if ( checks && ! checks.querySelector( '.ibverses-error' ) ) {
		checks.hidden = true;
	}
	if ( picker ) {
		panel.querySelector( '.ibverses-chooser' ).hidden = false;
		refresh?.addEventListener( 'change', stageLabel );
		picker.addEventListener( 'change', () => run( panel, () => choose( true ), false ) );
		reading.addEventListener( 'change', () => run( panel, choose, false ) );
		subset.addEventListener( 'change', () => run( panel, choose, false ) );
		stage.addEventListener( 'click', () => {
			if ( selection && ( details.hidden || Array.from( details.elements ).every( field => field.reportValidity() ) ) ) {
				return run( panel, upload, ! refresh?.checked );
			}
		} );
		panel.querySelector( '.ibverses-discard' ).addEventListener( 'click', () => {
			if ( window.confirm( __( 'Permanently discard the unfinished import on this site? Other administrators may be working on it.', 'inline-bible-verses' ) ) ) {
				return run( panel, discard, false );
			}
		} );
	}
	for ( const button of buttons ) {
		const host = button.closest( '.ibverses-download' );
		host.hidden = false;
		host.querySelector( '.ibverses-stop' ).textContent = __( 'Stop download', 'inline-bible-verses' );
		button.addEventListener( 'click', () => run( host, () => download( host.dataset.target, button.dataset.format ) ) );
	}
}( window.ibVersesScripture ) );
