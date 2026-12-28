/**
 * USFM 3.1 and USJ 3.1 reading-text profile. One book per file.
 * No network, DOM or file APIs. WordPress revalidates every submitted record.
 * SPDX-License-Identifier: GPL-3.0-only
 */
/* global module */
( function () {
	'use strict';

	const maxBytes = 8 * 1024 * 1024;
	const maxGapBytes = 65536;
	const encoder = new TextEncoder();
	const bookCode = /^(?![0-9]{3}$)[A-Z0-9]{3}$/;
	const markers = [ 'h', 'toc1', 'toc2', 'toc3', 'toca1', 'toca2', 'toca3', 'mt', 'mt1' ];
	const headers = new Set( [ 'usfm', 'ide', ...markers ] );
	const paragraphs = /^(?:p|m|po|pr|cls|pmo|pm|pmc|pmr|pi[1-3]?|mi|nb|pc|ph[1-3]?|q[1-4]?|qr|qc|qm[1-3]?|li[1-4]?|b)$/;
	const headings = /^(?:s[1-4]?|d|ms[1-3]?|r|mr|sp|qa)$/;
	const fields = {
		translation_id: /^[a-z][a-z0-9-]{0,31}$/,
		language: /^[a-z]{2,3}(?:-[a-z]{4})?(?:-[a-z]{2}|-[0-9]{3})?$/,
		edition_id: /^[a-z0-9][a-z0-9-]{0,31}$/,
		revision: /^[1-9]\d{0,9}$/,
		code: /^[A-Z][A-Z0-9-]{1,15}$/,
		title: /^.{1,256}$/u,
		versification: /^.{1,128}$/u,
		coverage: /^(?:complete|partial)$/,
		ordinal: /^[1-9]\d{0,2}$/,
		books: /^[1-9]\d{0,2}$/,
		pronunciation: /^(?:literal|marked)$/,
	};
	const numeric = new Set( [ 'revision', 'ordinal', 'books' ] );
	const own = ( object, key ) => Object.prototype.hasOwnProperty.call( object, key );

	function check( condition, code = 'invalid_format' ) {
		if ( ! condition ) {
			// Error codes are safe to translate. Do not echo user content or native parser messages.
			const error = new Error( code );
			error.code = code;
			throw error;
		}
	}

	function limit( source ) {
		check( typeof source === 'string' && source.length );
		check( source.length <= maxBytes && encoder.encode( source ).length <= maxBytes, 'file_limit' );
		check( ! /[\p{Cs}\uFFFD]/u.test( source ), 'invalid_text' );
	}

	function content( value, max ) {
		check( typeof value === 'string' && value.trim() && value.trim() === value &&
			! /[\p{Cc}\p{Cs}\\|\uFFFD]/u.test( value ) && value.length <= 2 * max &&
			Array.from( value ).length <= max, 'invalid_text' );
		return value;
	}

	function metadata( key, value ) {
		check( own( fields, key ) && fields[ key ].test( value ), 'invalid_metadata' );
		if ( numeric.has( key ) ) {
			check( Number( value ) <= ( key === 'revision' ? 2147483647 : 256 ), 'invalid_metadata' );
			return Number( value );
		}
		return content( value, 256 );
	}

	function version( value ) {
		check( typeof value === 'string' && /^3\.[01](?:\.\d{1,2})?$/.test( value ), 'unsupported_markup' );
	}

	// Reject duplicate keys before JSON.parse silently discards one, including escaped aliases.
	// The prepass also bounds depth and token counts before constructing the object graph.
	function usjObject( source ) {
		const stack = [];
		let tokens = 0;
		try {
			for ( let i = 0; i < source.length; ++i ) {
				const char = source[ i ];
				if ( char === '{' || char === '[' ) {
					stack.push( char === '{' ? new Set() : null );
					check( stack.length <= 8 && ++tokens <= 300000, 'file_limit' );
				} else if ( char === '}' || char === ']' ) {
					check( stack.length );
					stack.pop();
				} else if ( char === '"' ) {
					const start = i;
					while ( ++i < source.length && source[ i ] !== '"' ) {
						if ( source[ i ] === '\\' ) {
							i++;
						}
					}
					check( i < source.length );
					check( ++tokens <= 1000000, 'file_limit' );
					const keys = stack[ stack.length - 1 ];
					if ( keys ) {
						let next = i + 1;
						while ( next < source.length && /\s/.test( source[ next ] ) ) {
							next++;
						}
						if ( source[ next ] === ':' ) {
							check( i - start <= 128 && keys.size < 12, 'file_limit' );
							const key = JSON.parse( source.slice( start, i + 1 ) );
							check( ! keys.has( key ) );
							keys.add( key );
						}
					}
				} else if ( char === ',' ) {
					check( ++tokens <= 1000000, 'file_limit' );
				}
			}
			return JSON.parse( source );
		} catch ( error ) {
			check( false, error.code === 'file_limit' ? 'file_limit' : 'invalid_format' );
		}
	}

	function shape( node, allowed ) {
		check( node && typeof node === 'object' && ! Array.isArray( node ) );
		check( Object.keys( node ).every( key => allowed.includes( key ) ), 'unsupported_markup' );
	}

	function strings( items ) {
		check( Array.isArray( items ) && items.every( part => typeof part === 'string' ), 'unsupported_markup' );
		return items.join( '' );
	}

	// Each event is a marker and its text. Verse markers within USJ paragraphs are milestones.
	function* usjEvents( source ) {
		const root = usjObject( source );
		shape( root, [ 'type', 'version', 'content' ] );
		check( root.type === 'USJ' && Array.isArray( root.content ) && root.content.length );
		version( root.version );
		const id = root.content[ 0 ];
		shape( id, [ 'type', 'marker', 'code', 'content' ] );
		check( id.type === 'book' && id.marker === 'id' && typeof id.code === 'string' && bookCode.test( id.code ) );
		if ( own( id, 'content' ) ) {
			check( ! /[\p{Cs}\uFFFD]/u.test( strings( id.content ) ), 'invalid_text' );
		}
		yield [ 'id', id.code ];
		let chapter = '';
		let verse = '';
		for ( const node of root.content.slice( 1 ) ) {
			if ( node?.type === 'chapter' ) {
				shape( node, [ 'type', 'marker', 'number', 'sid' ] );
				check( node.marker === 'c' && typeof node.number === 'string' );
				check( /^[1-9]\d{0,2}$/.test( node.number ), 'invalid_coverage' );
				chapter = id.code + ' ' + node.number;
				verse = '';
				check( node.sid === chapter, 'invalid_coverage' );
				yield [ 'c', node.number ];
				continue;
			}
			check( node?.type === 'para', 'unsupported_markup' );
			shape( node, [ 'type', 'marker', 'content', 'vid' ] );
			const marker = node.marker;
			check( typeof marker === 'string' && Array.isArray( node.content ) );
			if ( own( node, 'vid' ) ) {
				check( verse && node.vid === verse && paragraphs.test( marker ), 'invalid_coverage' );
			}
			if ( ! paragraphs.test( marker ) ) {
				check( headers.has( marker ) || headings.test( marker ) || marker === 'rem', 'unsupported_markup' );
				yield [ marker, strings( node.content ) ];
				continue;
			}
			let current = marker;
			let parts = [];
			for ( const item of node.content ) {
				if ( typeof item === 'string' ) {
					parts.push( item );
					continue;
				}
				check( item?.type === 'verse', 'unsupported_markup' );
				shape( item, [ 'type', 'marker', 'number', 'sid' ] );
				check( item.marker === 'v' && typeof item.number === 'string' );
				check( chapter && ! /\s/.test( item.number ) && item.sid === chapter + ':' + item.number, 'invalid_coverage' );
				verse = item.sid;
				yield [ current, parts.join( '' ) ];
				current = 'v';
				parts = [ item.number, ' ' ];
			}
			yield [ current, parts.join( '' ) ];
		}
	}

	// No regular expression is allowed to skip unrecognized markup or notes.
	function* usfmEvents( source ) {
		check( ! /\p{Cc}/u.test( source.replace( /[\r\n\t]/g, '' ) ), 'invalid_text' );
		let offset = 0;
		while ( offset < source.length ) {
			check( source[ offset ] === '\\' );
			const end = source.indexOf( '\\', offset + 1 );
			const token = source.slice( offset + 1, end === -1 ? source.length : end );
			const match = /^([a-z][a-z0-9]{0,15})(?:[ \r\n\t]|$)/.exec( token );
			check( match, 'unsupported_markup' );
			const value = token.slice( match[ 0 ].length ).trim();
			if ( match[ 1 ] === 'id' ) {
				yield [ 'id', value.split( /\s/, 1 )[ 0 ] ];
			} else {
				yield [ match[ 1 ], value.replace( /[\r\n\t]+/g, ' ' ) ];
			}
			offset = end === -1 ? source.length : end;
		}
	}

	// Record gaps inside present chapters. Empty verse markers and bridges cover their positions.
	function gaps( rows ) {
		const ranges = [];
		let current = 0;
		let end = 0;
		let size = 0;
		for ( const [ , chapter, first, last, part, kind ] of rows ) {
			if ( kind === 'heading' || part > 1 ) {
				continue;
			}
			if ( chapter !== current ) {
				current = chapter;
				end = 0;
			}
			if ( first > end + 1 ) {
				const range = chapter + ':' + ( end + 1 ) + ( first > end + 2 ? '-' + ( first - 1 ) : '' );
				size += range.length + ( ranges.length ? 1 : 0 );
				check( size <= maxGapBytes, 'file_limit' );
				ranges.push( range );
			}
			end = last;
		}
		return ranges.join( ',' );
	}

	function parse( source, format, pronunciation = 'literal' ) {
		check( format === 'usj' || format === 'usfm' );
		limit( source );
		check( pronunciation === 'marked' || pronunciation === 'literal', 'invalid_metadata' );
		const labels = new Map();
		const meta = {};
		const chapters = [];
		const verses = [];
		const titles = [];
		const pending = [];
		let book = '';
		let chapter = 0;
		let positions = 0;
		let last = 0;
		let part = 0;
		let reading = null;
		let expected = '';
		let expectedGaps = '';

		function finishVerse() {
			if ( ! reading ) {
				return;
			}
			const text = reading.parts.join( ' ' );
			const plain = meta.pronunciation === 'marked' ? text.replace( /[·ʹ]/g, '' ) : text;
			if ( text ) {
				content( plain, 16384 );
				if ( text !== plain ) {
					content( text, 32768 );
				}
			} else {
				// Only an explicit empty verse marker represents an omitted position.
				check( part === 0, 'invalid_coverage' );
			}
			check( verses.length < 200000, 'file_limit' );
			verses.push( [ book, chapter, reading.first, last, part, text ? 'text' : 'omitted', plain, text !== plain ? text : '' ] );
			reading = null;
		}

		function finishTitles( before ) {
			for ( const [ index, title ] of pending.entries() ) {
				check( titles.length < 20000, 'file_limit' );
				titles.push( [ book, chapter, before, before, index + 1, 'heading', title, '' ] );
			}
			pending.length = 0;
		}

		function finishChapter() {
			if ( chapter ) {
				finishVerse();
				check( last && part !== 1, 'invalid_coverage' );
				positions += last;
				check( positions <= 200000, 'file_limit' );
				finishTitles( last + 1 );
				chapters.push( last );
				last = part = 0;
			}
		}

		function startVerse( value ) {
			finishVerse();
			const split = value.search( /\s/ );
			const number = split === -1 ? value : value.slice( 0, split );
			const match = /^([1-9]\d{0,2})(?:-([1-9]\d{0,2})|([a-z]))?$/.exec( number );
			check( match, 'invalid_coverage' );
			const first = Number( match[ 1 ] );
			const end = Number( match[ 2 ] || first );
			const next = match[ 3 ] ? match[ 3 ].charCodeAt( 0 ) - 96 : 0;
			check( ! match[ 2 ] || end > first, 'invalid_coverage' );
			if ( next > 1 ) {
				check( first === last && next === part + 1 && ! pending.length, 'invalid_coverage' );
			} else {
				check( first > last && part !== 1, 'invalid_coverage' );
			}
			finishTitles( first );
			last = end;
			part = next;
			const text = split === -1 ? '' : value.slice( split ).trim();
			reading = { first, parts: text ? [ text ] : [] };
		}

		const input = source.replace( /^\uFEFF/, '' );
		for ( const [ marker, raw ] of format === 'usj' ? usjEvents( input ) : usfmEvents( input ) ) {
			const value = raw.trim();
			if ( ! book ) {
				check( marker === 'id' && bookCode.test( value ) );
				book = value;
			} else if ( marker === 'rem' ) {
				// Standard comments have no reading text. Only the IBV namespace carries metadata.
				if ( /^IBV(?:\s|$)/.test( value ) ) {
					const match = /^IBV +([a-z_]+) +(\S.*)$/u.exec( value );
					check( ! chapter && match && ! own( meta, match[ 1 ] ), 'invalid_metadata' );
					if ( match[ 1 ] === 'chapters' ) {
						check( ! expected && /^(?:(?:0|[1-9]\d{0,2}),){0,998}[1-9]\d{0,2}$/.test( match[ 2 ] ), 'invalid_metadata' );
						expected = match[ 2 ];
					} else if ( match[ 1 ] === 'gaps' ) {
						check( match[ 2 ].length <= maxGapBytes, 'file_limit' );
						check( ! expectedGaps && /^[0-9,:-]+$/.test( match[ 2 ] ), 'invalid_metadata' );
						expectedGaps = match[ 2 ];
					} else {
						meta[ match[ 1 ] ] = metadata( match[ 1 ], match[ 2 ] );
					}
				}
			} else if ( headers.has( marker ) ) {
				check( ! chapter && ! labels.has( marker ), 'invalid_metadata' );
				if ( marker === 'usfm' ) {
					version( value );
				} else if ( marker === 'ide' ) {
					check( /^utf-?8$/i.test( value ), 'invalid_text' );
				}
				if ( markers.includes( marker ) ) {
					// A missing optional name is harmless. Never accept directional overrides.
					check( ! /[\u202A-\u202E\u2066-\u2069\uFEFF\p{Zl}\p{Zp}]/u.test( value ), 'invalid_text' );
					if ( ! value ) {
						labels.set( marker, '' );
						continue;
					}
				}
				labels.set( marker, content( value, 256 ) );
			} else if ( marker === 'c' ) {
				finishChapter();
				meta.pronunciation ??= pronunciation;
				check( /^[1-9]\d{0,2}$/.test( value ) && Number( value ) > chapter, 'invalid_coverage' );
				chapter = Number( value );
				while ( chapters.length < chapter - 1 ) {
					chapters.push( 0 );
				}
			} else if ( marker === 'v' ) {
				check( chapter, 'invalid_coverage' );
				startVerse( value );
			} else if ( headings.test( marker ) ) {
				check( chapter, 'invalid_coverage' );
				finishVerse();
				check( pending.length < 99, 'file_limit' );
				pending.push( content( value, 4096 ) );
			} else if ( paragraphs.test( marker ) ) {
				check( chapter && ( ! value || ( reading && marker !== 'b' ) ), 'invalid_coverage' );
				if ( value ) {
					reading.parts.push( value );
				}
			} else {
				check( false, 'unsupported_markup' );
			}
		}
		finishChapter();
		check( book && chapters.length, 'invalid_coverage' );
		check( ! expectedGaps || expected, 'invalid_metadata' );
		// Check the export limit even for external books that don't yet carry an IBV declaration.
		const missing = gaps( verses );
		check( ! expected || ( expected === chapters.join( ',' ) && expectedGaps === missing ), 'invalid_coverage' );
		const ordinal = meta.ordinal || 0;
		delete meta.ordinal;
		check( ! meta.books || ordinal <= meta.books, 'invalid_metadata' );
		const full = labels.get( 'toc1' ) || labels.get( 'h' ) || labels.get( 'mt1' ) || labels.get( 'mt' ) || book;
		const short = labels.get( 'toc2' ) || labels.get( 'toc3' ) || book;
		// Keep the original two identity fields independent of any additional source labels.
		const names = Object.fromEntries( markers.filter( marker => labels.get( marker ) ).map( marker => [ marker, labels.get( marker ) ] ) );
		return {
			book, ordinal, full_name: Array.from( full ).length <= 128 ? full : book,
			short_name: Array.from( short ).length <= 32 ? short : book,
			source_names: names, meta, chapters, rows: verses.concat( titles ),
		};
	}


	// Merge the separate heading and verse lists in reading order for both syntaxes.
	function order( a, b ) {
		return a[ 1 ] - b[ 1 ] || a[ 2 ] - b[ 2 ] ||
			Number( b[ 5 ] === 'heading' ) - Number( a[ 5 ] === 'heading' ) || a[ 4 ] - b[ 4 ];
	}

	function serialize( input, format ) {
		check( format === 'usfm' || format === 'usj' );
		shape( input, [ 'book', 'ordinal', 'full_name', 'short_name', 'source_names', 'meta', 'chapters', 'rows' ] );
		const { book, ordinal, full_name: full, short_name: short, chapters, rows } = input;
		check( typeof book === 'string' && bookCode.test( book ) );
		check( Number.isInteger( ordinal ) && ordinal >= 0, 'invalid_metadata' );
		check( Array.isArray( rows ) && Array.isArray( chapters ) && rows.length && chapters.length, 'invalid_coverage' );
		check( rows.length <= 220000 && chapters.length <= 999, 'file_limit' );
		check( chapters[ chapters.length - 1 ] > 0 && chapters.every( n => Number.isInteger( n ) && n >= 0 && n <= 999 ), 'invalid_coverage' );
		content( full, 128 );
		content( short, 32 );
		shape( input.meta, Object.keys( fields ).filter( field => field !== 'ordinal' ) );
		const meta = { ...input.meta };
		let size = 0;
		for ( const row of rows ) {
			check( Array.isArray( row ) && row.length === 8 && row[ 0 ] === book, 'invalid_coverage' );
			const [ , chapter, first, last, part, kind, plain, marked ] = row;
			check( [ chapter, first, last, part ].every( Number.isInteger ) &&
				chapter >= 1 && chapter <= chapters.length && first >= 1 && last >= first &&
				chapters[ chapter - 1 ] > 0 && last <= chapters[ chapter - 1 ] + ( kind === 'heading' ? 1 : 0 ) &&
				part >= 0 && part <= ( kind === 'heading' ? 99 : 26 ), 'invalid_coverage' );
			check( [ 'heading', 'text', 'omitted' ].includes( kind ) );
			if ( kind !== 'omitted' ) {
				content( plain, kind === 'heading' ? 4096 : 16384 );
			} else {
				check( plain === '' && part === 0, 'invalid_coverage' );
			}
			if ( marked !== '' ) {
				check( kind === 'text', 'invalid_text' );
				content( marked, 32768 );
				meta.pronunciation ??= 'marked';
			}
			size += ( marked || plain ).length;
			check( size <= maxBytes, 'file_limit' );
		}
		meta.pronunciation ??= 'literal';
		if ( ordinal ) {
			meta.ordinal = ordinal;
		}
		const lines = [ '\\id ' + book, '\\usfm 3.1', '\\ide UTF-8' ];
		const nodes = [ { type: 'book', marker: 'id', code: book, content: [] } ];
		function paragraph( marker, value ) {
			if ( format === 'usfm' ) {
				lines.push( '\\' + marker + ( value ? ' ' + value : '' ) );
			} else {
				nodes.push( { type: 'para', marker, content: value ? [ value ] : [] } );
			}
		}
		for ( const [ key, value ] of Object.entries( meta ) ) {
			check( typeof value === ( numeric.has( key ) ? 'number' : 'string' ), 'invalid_metadata' );
			metadata( key, String( value ) );
			paragraph( 'rem', 'IBV ' + key + ' ' + value );
		}
		const ordered = rows.slice().sort( order );
		const missing = gaps( ordered );
		paragraph( 'rem', 'IBV chapters ' + chapters.join( ',' ) );
		if ( missing ) {
			paragraph( 'rem', 'IBV gaps ' + missing );
		}
		// Older imports only retained two names. Otherwise reproduce just the source markers.
		const names = input.source_names ?? { h: full, toc1: full, toc2: short };
		shape( names, markers );
		for ( const marker of markers ) {
			if ( own( names, marker ) ) {
				paragraph( marker, content( names[ marker ], 256 ) );
			}
		}

		let current = 0;
		let inParagraph = false;
		for ( const [ , chapter, first, last, part, kind, plain, marked ] of ordered ) {
			if ( current !== chapter ) {
				current = chapter;
				if ( format === 'usfm' ) {
					lines.push( '\\c ' + chapter );
				} else {
					nodes.push( { type: 'chapter', marker: 'c', number: String( chapter ), sid: book + ' ' + chapter } );
				}
				inParagraph = false;
			}
			if ( kind === 'heading' ) {
				paragraph( first === 1 && part === 1 ? 'd' : 's1', plain );
				inParagraph = false;
				continue;
			}
			if ( ! inParagraph ) {
				paragraph( 'p' );
				inParagraph = true;
			}
			const number = String( first ) + ( part ? String.fromCharCode( 96 + part ) : last > first ? '-' + last : '' );
			const text = marked || plain;
			if ( format === 'usfm' ) {
				lines.push( '\\v ' + number + ( text ? ' ' + text : '' ) );
			} else {
				const reading = nodes[ nodes.length - 1 ].content;
				reading.push( { type: 'verse', marker: 'v', number, sid: book + ' ' + chapter + ':' + number } );
				if ( text ) {
					reading.push( text );
				}
			}
		}
		const result = ( format === 'usfm' ? lines.join( '\n' ) : JSON.stringify( { type: 'USJ', version: '3.1', content: nodes } ) ) + '\n';
		// Refuse to export a lossy book, e.g. incompatible pronunciation data or a heading inside a bridge.
		const parsed = parse( result, format );
		check( parsed.full_name === full && parsed.short_name === short &&
			markers.every( marker => parsed.source_names[ marker ] === names[ marker ] ), 'invalid_metadata' );
		check( parsed.chapters.length === chapters.length && parsed.chapters.every( ( n, i ) => n === chapters[ i ] ), 'invalid_coverage' );
		check( parsed.rows.length === rows.length && parsed.rows.sort( order ).every(
			( row, i ) => row.every( ( value, j ) => value === ordered[ i ][ j ] )
		), 'invalid_coverage' );
		return result;
	}

	function gapCount( rows ) {
		const value = gaps( rows );
		return value ? value.split( ',' ).length : 0;
	}

	const api = Object.freeze( { parse, serialize, gapCount } );
	if ( typeof window !== 'undefined' ) {
		window.ibVersesScripture = api;
	}
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	}
}() );
