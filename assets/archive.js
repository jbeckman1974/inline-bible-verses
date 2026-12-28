/**
 * Narrow ZIP reader for a single edition. No filesystem paths, network or DOM access.
 * SPDX-License-Identifier: GPL-3.0-only
 */
/* global module */
( () => {
	'use strict';

	const mib = 1024 * 1024;
	const encoder = new TextEncoder();

	function check( valid, code = 'invalid_zip', limit ) {
		if ( ! valid ) {
			throw Object.assign( new Error( code ), { code, limit } );
		}
	}

	function crc32( data ) {
		let crc = 0xffffffff;
		for ( const byte of data ) {
			crc = crcTable[ ( crc ^ byte ) & 255 ] ^ ( crc >>> 8 );
		}
		return ( crc ^ 0xffffffff ) >>> 0;
	}

	// Keep input chunks small too. A single highly compressed stream must not fill memory before the size check.
	async function expand( data, size, signal ) {
		let decoder;
		try {
			decoder = new DecompressionStream( 'deflate-raw' );
		} catch {
			check( false, 'zip_browser' );
		}
		let offset = 0;
		const source = new ReadableStream( {
			pull( controller ) {
				const end = Math.min( offset + 4096, data.length );
				controller.enqueue( data.subarray( offset, end ) );
				offset = end;
				if ( offset === data.length ) {
					controller.close();
				}
			},
		} );
		const result = new Uint8Array( size );
		const reader = source.pipeThrough( decoder, { signal } ).getReader();
		let written = 0;
		try {
			while ( true ) {
				const { done, value } = await reader.read();
				if ( done ) {
					break;
				}
				check( ! signal?.aborted && value.length <= size - written );
				result.set( value, written );
				written += value.length;
			}
			check( written === size );
			return result;
		} catch {
			await reader.cancel().catch( () => {} );
			check( false );
		}
	}

	// No ZIP64, path aliases, encryption or indirect entries. Only ordinary timestamps and Unix owner metadata.
	function directory( bytes, signal ) {
		const view = new DataView( bytes.buffer );
		const u16 = at => view.getUint16( at, true );
		const u32 = at => view.getUint32( at, true );
		const utf8 = new TextDecoder( 'utf-8', { fatal: true, ignoreBOM: true } );
		function extra( at, length ) {
			const end = at + length;
			check( length <= 4096 && end <= bytes.length );
			while ( at < end ) {
				check( at + 4 <= end && [ 0x5455, 0x7875, 0x7855, 0x5855, 0x000a ].includes( u16( at ) ) );
				at += 4 + u16( at + 2 );
			}
			check( at === end );
		}
		const end = bytes.length - 22;
		check( end > 0 && u32( end ) === 0x06054b50 && ! u32( end + 4 ) && ! u16( end + 20 ) );
		const count = u16( end + 10 );
		const start = u32( end + 16 );
		check( count > 0 && count === u16( end + 8 ) && start + u32( end + 12 ) === end );
		// Include room for the directory and recognized publisher companions.
		check( count <= 264, 'invalid_zip', 'book_count' );
		const names = new Set();
		const spans = [];
		const files = [];
		const ignored = [];
		let folder, format, cursor = start, total = 0;
		for ( let entry = 0; entry < count; entry++ ) {
			check( cursor + 46 <= end && u32( cursor ) === 0x02014b50 );
			const flags = u16( cursor + 8 ), method = u16( cursor + 10 );
			const crc = u32( cursor + 16 ), packed = u32( cursor + 20 ), size = u32( cursor + 24 );
			const length = u16( cursor + 28 ), ext = u16( cursor + 30 );
			const local = u32( cursor + 42 ), attributes = u32( cursor + 38 );
			const next = cursor + 46 + length + ext + u16( cursor + 32 );
			check( length && length <= 512 && next <= end && ! u16( cursor + 34 ) && u16( cursor + 6 ) <= 20 );
			check( ( method === 0 || method === 8 ) && ! ( flags & ~( method ? 0x080e : 0x0808 ) ) );
			check( size <= 8 * mib, 'zip_limit', 'book_size' );
			total += size;
			check( total <= 64 * mib, 'zip_limit', 'edition_size' );
			const raw = bytes.subarray( cursor + 46, cursor + 46 + length );
			const path = utf8.decode( raw ).normalize( 'NFC' );
			const dir = path.endsWith( '/' );
			const parts = ( dir ? path.slice( 0, -1 ) : path ).split( '/' );
			const type = attributes >>> 28;
			check( ! ( attributes & 0x408 ) && ( ! type || type === ( dir ? 4 : 8 ) ) && ( dir || ! ( attributes & 16 ) ) );
			check( parts.length <= ( dir ? 1 : 2 ) && parts.every( part => /^[\p{L}\p{N}_][\p{L}\p{M}\p{N} _().+-]*$/u.test( part ) && ! /[. ]$/.test( part ) ) );
			const parent = dir || parts.length === 2 ? parts[ 0 ] : '';
			folder ??= parent;
			check( parent === folder, 'zip_one' );
			const name = parts.at( -1 );
			check( ! names.has( path.toLowerCase() ) );
			names.add( path.toLowerCase() );
			extra( cursor + 46 + length, ext );

			// A local header must describe exactly the same member as the central directory.
			check( local + 30 + length <= start && u32( local ) === 0x04034b50 && u16( local + 4 ) === u16( cursor + 6 ) );
			check( u16( local + 6 ) === flags && u16( local + 8 ) === method && u16( local + 26 ) === length );
			check( raw.every( ( value, i ) => value === bytes[ local + 30 + i ] ) );
			const data = local + 30 + length + u16( local + 28 );
			extra( local + 30 + length, u16( local + 28 ) );
			let tail = data + packed;
			check( tail <= start && ( method || packed === size ) );
			const matches = at => u32( at ) === crc && u32( at + 4 ) === packed && u32( at + 8 ) === size;
			if ( flags & 8 ) {
				check( matches( local + 14 ) || ! bytes.subarray( local + 14, local + 26 ).some( Boolean ) );
				if ( u32( tail ) === 0x08074b50 ) {
					tail += 4;
				}
				check( tail + 12 <= start && matches( tail ) );
				tail += 12;
			} else {
				check( matches( local + 14 ) );
			}
			spans.push( [ local, tail ] );
			cursor = next;
			if ( dir ) {
				check( ! size && ! packed && ! crc && ! method );
				continue;
			}
			check( size > 0 && packed > 0 );
			const suffix = /\.(usfm|usj)$/i.exec( name )?.[ 1 ].toLowerCase();
			if ( ! suffix ) {
				// Known publisher companions stay opaque. Never decode, execute or pass their contents to WordPress.
				check( [ 'copr.htm', 'keys.asc', 'signature.txt.asc', 'latin.css' ].includes( name ), 'zip_files' );
				ignored.push( name );
				continue;
			}
			format ??= suffix;
			check( format === suffix, 'zip_one' );
			check( files.length < 256, 'zip_one', 'book_count' );
			files.push( {
				name, size,
				async arrayBuffer() {
					check( ! signal?.aborted );
					const block = bytes.subarray( data, data + packed );
					const result = method ? await expand( block, size, signal ) : block.slice();
					check( result.length === size && crc32( result ) === crc );
					return result.buffer;
				},
			} );
		}
		check( cursor === end && files.length > 0 );
		spans.sort( ( a, b ) => a[ 0 ] - b[ 0 ] );
		let offset = 0;
		for ( const [ from, to ] of spans ) {
			check( from === offset );
			offset = to;
		}
		check( offset === start );
		return { files, ignored };
	}

	async function read( file, signal ) {
		check( file.size <= 68 * mib, 'zip_limit', 'archive_size' );
		check( file.size > 22 );
		try {
			const bytes = new Uint8Array( await file.arrayBuffer() );
			check( bytes.length === file.size && ! signal?.aborted );
			return directory( bytes, signal );
		} catch ( error ) {
			const code = [ 'zip_files', 'zip_one', 'zip_limit' ].includes( error.code ) ? error.code : 'invalid_zip';
			check( false, code, error.limit );
		}
	}

	// A ZIP of stored entries needs no compressor. Only generated ASCII paths are allowed.
	const crcTable = Uint32Array.from( { length: 256 }, ( _, n ) => {
		for ( let i = 0; i < 8; i++ ) {
			n = ( n >>> 1 ) ^ ( n & 1 ? 0xedb88320 : 0 );
		}
		return n;
	} );

	function zip( files ) {
		const local = [], central = [];
		let offset = 0, size = 0;
		for ( const { name, bytes } of files ) {
			const path = encoder.encode( name );
			const crc = crc32( bytes );
			const entry = new DataView( new ArrayBuffer( 30 ) );
			entry.setUint32( 0, 0x04034b50, true );
			entry.setUint16( 4, 20, true );
			entry.setUint16( 12, 33, true ); // 1980-01-01, earliest DOS date.
			entry.setUint32( 14, crc, true );
			entry.setUint32( 18, bytes.length, true );
			entry.setUint32( 22, bytes.length, true );
			entry.setUint16( 26, path.length, true );
			local.push( entry, path, bytes );
			const index = new DataView( new ArrayBuffer( 46 ) );
			index.setUint32( 0, 0x02014b50, true );
			index.setUint16( 4, 20, true );
			new Uint8Array( index.buffer, 6, 26 ).set( new Uint8Array( entry.buffer, 4 ) );
			index.setUint32( 42, offset, true );
			central.push( index, path );
			size += 46 + path.length;
			offset += 30 + path.length + bytes.length;
		}
		const end = new DataView( new ArrayBuffer( 22 ) );
		end.setUint32( 0, 0x06054b50, true );
		end.setUint16( 8, files.length, true );
		end.setUint16( 10, files.length, true );
		end.setUint32( 12, size, true );
		end.setUint32( 16, offset, true );
		return new Blob( local.concat( central, end ), { type: 'application/zip' } );
	}

	const api = Object.freeze( { read, zip } );
	if ( typeof module !== 'undefined' && module.exports ) {
		module.exports = api;
	} else {
		window.ibVersesArchive = api;
	}
} )();
