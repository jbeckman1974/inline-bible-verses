/**
 * Optional reading copy for the line-oriented eBible English USFM profile.
 * The normal codec still verifies every chapter, verse and label after conversion.
 * SPDX-License-Identifier: GPL-3.0-only
 */
/* global module */
( function () {
	'use strict';

	const children = {
		root: [ 'w', 'add', 'nd', 'wj', 'tl', 'qs' ],
		wj: [ '+w', '+nd', '+add' ],
		add: [ '+w', '+nd' ],
		nd: [ '+w' ], qs: [ '+w' ], '+add': [ '+w' ], '+nd': [ '+w' ],
	};

	function check( valid, code = 'unsupported_markup' ) {
		if ( ! valid ) {
			throw Object.assign( new Error( code ), { code } );
		}
	}

	// Notes must close on this line, identify the enclosing verse and contain only known fields.
	function note( line, start, chapter, verse ) {
		const end = line.indexOf( '\\f*', start );
		check( end > start && end - start <= 1024 );
		const fields = /^\+ \\fr (\d{1,3})[.:](\d{1,3}) \\ft (.+)$/.exec( line.slice( start, end ) );
		check( fields && fields[ 1 ] === chapter && fields[ 2 ] === verse );
		const body = fields[ 3 ].replace( /\\\+nd [^\\|\s]{1,128}\\\+nd\*/g, '*' );
		check( /^[^\\|\s][^\\|]*(?:\\fqa [^\\|\s][^\\|]*(?:\\ft [^\\|\s][^\\|]*)?)?$/.test( body ) );
		return end + 3;
	}

	// Consume the complete line. Strip only the paired markers and verified Strong's attributes.
	function inline( line, chapter, verse ) {
		const token = /\\(\+?[a-z]{1,3})([ *])|([^\\|]+)/y;
		const word = /([^\\|]{1,128})\|strong="[HG][0-9]{4}"\\(\+?w)\*/y;
		const stack = [ { name: 'root' } ];
		let text = '';
		while ( token.lastIndex < line.length ) {
			const match = token.exec( line );
			check( match );
			const [ , name, delimiter, literal ] = match;
			const parent = stack[ stack.length - 1 ];
			if ( literal ) {
				text += literal;
			} else if ( delimiter === '*' ) {
				check( name === parent.name && text.slice( parent.start ).trim() );
				stack.pop();
			} else if ( name === 'f' ) {
				check( stack.length === 1 && verse );
				token.lastIndex = note( line, token.lastIndex, chapter, verse );
			} else {
				check( children[ parent.name ]?.includes( name ) );
				if ( name === 'w' || name === '+w' ) {
					word.lastIndex = token.lastIndex;
					const item = word.exec( line );
					check( item && item[ 2 ] === name && item[ 1 ].trim() === item[ 1 ] );
					text += item[ 1 ];
					token.lastIndex = word.lastIndex;
				} else {
					stack.push( { name, start: text.length } );
				}
			}
		}
		check( stack.length === 1 );
		return text.replace( / +/g, ' ' ).trim();
	}

	function convert( source ) {
		check( typeof source === 'string' && source.length, 'invalid_format' );
		const limit = 8 * 1024 * 1024;
		check( source.length <= limit && new TextEncoder().encode( source ).length <= limit, 'file_limit' );
		source = source.replace( /^\uFEFF/, '' ).replace( /\r\n/g, '\n' );
		check( ! /[\p{Cc}\p{Cs}\uFFFD\uFEFF]/u.test( source.replace( /\n/g, '' ) ), 'invalid_text' );

		const lines = [];
		let book = '', chapter = '', verse = '';
		let title = false, label = false;
		for ( const [ line ] of source.matchAll( /[^\n]+/g ) ) {
			check( line.length <= 32768 && lines.length < 220000, 'file_limit' );
			const header = /^\\([a-z][a-z0-9]{0,6})(?: (.*))?$/.exec( line );
			check( header );
			let [ , name, value = '' ] = header;
			value = value.trim();
			if ( ! book ) {
				check( name === 'id' && /^(?!\d{3})[A-Z0-9]{3}(?: [^\\|]+)?$/.test( value ) );
				book = value.slice( 0, 3 );
			} else if ( name === 'c' ) {
				check( /^[1-9]\d{0,2}$/.test( value ), 'invalid_coverage' );
				chapter = value;
				verse = '';
				// A Psalm collection title immediately before a chapter belongs to that chapter.
				if ( book === 'PSA' && lines.at( -1 ).startsWith( '\\ms1 ' ) ) {
					lines.splice( lines.length - 1, 0, '\\c ' + chapter );
					continue;
				}
			} else if ( ! chapter ) {
				check( value && value.length <= 256 && ! /[\\|]/.test( value ) );
				// Discard supplementary display titles only when the book already has a name.
				if ( /^(?:mt2|mt3|is1)$/.test( name ) || ( name === 'mt1' && title ) ) {
					check( label );
					continue;
				}
				check( /^(?:ide|usfm|h|toca?[123]|mt1)$/.test( name ) );
				label ||= name === 'h' || name === 'toc1';
				title ||= name === 'mt1';
			} else if ( name === 'v' ) {
				const reading = /^([1-9]\d{0,2})(?: (.*))?$/.exec( value );
				check( reading, 'invalid_coverage' );
				verse = reading[ 1 ];
				value = ( verse + ' ' + inline( reading[ 2 ] || '', chapter, verse ) ).trimEnd();
			} else {
				check( /^(?:p|m|nb|b|pi1|q[123]|qc|d|ms1|s1)$/.test( name ) );
				value = inline( value );
				// Preserve alphabetic section labels and Sirach's pre-verse prose as headings.
				if ( name === 'qc' ) {
					check( book === 'PSA' && chapter === '119' && /^[א-ת] [A-Z]+\.$/.test( value ) );
					name = 's1';
				} else if ( name === 'p' && book === 'SIR' && ! verse && value && [ '1', '51' ].includes( chapter ) ) {
					name = 's1';
				}
			}
			lines.push( '\\' + name + ( value ? ' ' + value : '' ) );
		}
		check( book && chapter && verse, 'invalid_coverage' );
		return lines.join( '\n' ) + '\n';
	}

	const api = Object.freeze( { convert } );
	if ( typeof window !== 'undefined' ) {
		window.ibVersesReadingCopy = api;
	}
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	}
}() );
