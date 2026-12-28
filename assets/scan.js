/**
 * Local editor advice. Only the server can decide whether to render a passage.
 * Use the same fixed grammar and literal dictionary as the PHP reader.
 */
( function ( config ) {
	'use strict';
	if ( ! config?.labels || ! config.profiles || ! config.codes ) {
		return;
	}
	const names = new Map();
	const shortcodes = new Set( ( config.shortcodes || [] ).map( String ) );
	const literal = new Set();
	const common = new Set( 'am job mark acts song is de la es le se re mr mal'.split( ' ' ) );
	const bytes = new TextEncoder();
	function normalize( name ) {
		const lower = config.unicodeCase === false ? name.replace( /[A-Z]/g, c => c.toLowerCase() ) : name.toLowerCase();
		return lower.replace( /[\p{Zs}\t\u180e]+/gu, ' ' ).trim().replace( /[‘’]/g, "'" ).replace( /ς/g, 'σ' ).replace( /\.$/, '' )
			.replace( /^(i{1,3}) /, ( all, roman ) => String( roman.length ) ).replace( /^([1-5])\.? *(?=\p{L})/u, '$1' );
	}
	for ( const [ id, labels ] of Object.entries( config.labels ) ) {
		if ( labels.includes( id ) && /^[A-Z0-9]{3}$/.test( id ) ) {
			literal.add( id );
		}
		for ( const alias of new Set( labels ) ) {
			if ( alias ) {
				const key = normalize( alias );
				names.set( key, names.has( key ) && names.get( key ) !== id ? '' : id );
			}
		}
	}
	for ( const blocked of config.blocked || [] ) {
		names.set( normalize( blocked ), '' );
	}

	let width = 1;
	for ( const key of names.keys() ) {
		width = Math.max( width, 1 + ( key.match( /[\p{L}\p{N}]+/gu ) || [] ).length );
	}

	const pairs = config.comma
		? /(?<!\d)(\d{1,3})[^\S\r\n]{0,4}([:：,])[^\S\r\n]{0,4}(\d{1,3})/gu
		: /(?<!\d)(\d{1,3})[^\S\r\n]{0,4}([:：])[^\S\r\n]{0,4}(\d{1,3})/gu;
	const range = /[^\S\r\n]{0,16}[-‐‑–][^\S\r\n]{0,16}(?:(\d{1,3})[^\S\r\n]{0,4}[:：][^\S\r\n]{0,4})?(\d{1,3})/uy;
	const commaRange = /[^\S\r\n]{0,16}[-‐‑–][^\S\r\n]{0,16}(?:(\d{1,3})[^\S\r\n]{0,4}[:：,][^\S\r\n]{0,4})?(\d{1,3})/uy;
	const comma = /[^\S\r\n]{0,16},[^\S\r\n]{0,16}/uy;
	const item = /(?:(\d{1,3})[^\S\r\n]{0,4}[:：][^\S\r\n]{0,4})?(\d{1,3})/uy;
	const suffix = /[^\S\r\n]{0,16}\([^\S\r\n]{0,4}([a-zA-Z][a-zA-Z0-9-]{1,15})[^\S\r\n]{0,4}\)/uy;
	const prior = /(?:^|[^\p{L}\p{N}:：])(?:[0-9]+|(?:[1-5]|[0-9]+(?:st|nd|rd|th)|[ivx]{1,6}|first|second|third|fourth)\.?)\s+$|(?:\d\s*[\p{Pd}−]\s*|[/:：@?&=.#%]\S*|\b(?:call|meet|text|email|meeting with|lunch with|the job)[^\S\r\n]+)$/iu;
	const interrupted = /(?:\s*\[[^[\]]*\])+\s*[(,:：;\p{Pd}−]/uy;
	const unfinished = /(?:[\p{L}\p{M}\p{N}_/@#]|\.\p{N}|\s*(?:[:：](?!\s*$|\s+\p{L}|\s*[\p{Pi}"'„‚「『])|[/\p{Pd}−]|;\s*\p{N}{1,3}\s*[:：,]|,\s*[\p{N},\p{Pd}−]|(?:[ap]\.?m\.?|utc|gmt)\b))/iuy;
	const paren = /\s*\(/uy;
	const prose = /[^\S\r\n]*\((?:see|compare|read|note|véase|ver)[^\S\r\n]{1,8}\p{L}[^()\r\n]{0,96}\)/iuy;

	function at( re, text, pos ) {
		re.lastIndex = pos;
		return re.exec( text );
	}

	// Work backwards from the chapter. Keep offsets in the original UTF-16 string.
	function before( text, pair, end = pair.index ) {
		const from = Math.max( 0, end - 512 );
		const priorText = text.slice( from, end );
		const label = priorText.replace( /[\p{Zs}\t\u180e]{1,16}$/u, '' );
		if ( ! label || /[\p{Zs}\t\u180e]$/u.test( label ) || ( label === priorText && ! /\p{Script=Han}$/u.test( label ) ) ) {
			return null;
		}
		const starts = /(?<![\p{L}\p{N}\p{M}_@#:/\\])(?=[\p{L}\p{N}])/gu;
		for ( const token of Array.from( label.matchAll( starts ) ).slice( -width ) ) {
			const name = label.slice( token.index );
			if ( name.length > 384 || /[\p{Zs}\t\u180e]{9}/u.test( name ) ) {
				continue;
			}
			const key = normalize( name );
			const book = names.get( key );
			if ( book === undefined ) {
				continue;
			}
			if ( ( literal.has( book ) && key === book.toLowerCase() && name.replace( /\.$/, '' ) !== book ) || bytes.encode( name ).length > 384 ) {
				return null;
			}
			return { name, book, start: from + token.index, pair };
		}
		return null;
	}

	function parse( text, match, books ) {
		const { start, pair } = match;
		let end = pair.index + pair[ 0 ].length;
		let chapter = Number( pair[ 1 ] );
		let verse = Number( pair[ 3 ] );
		const commaStyle = pair[ 2 ] === ',';
		const ranges = [];
		let nextBook = false, issue = '';
		while ( ranges.length < 16 ) {
			const endpoint = commaStyle ? commaRange : range;
			const to = at( endpoint, text, end );
			const last = to?.[ 1 ] ? Number( to[ 1 ] ) : chapter;
			const final = to ? Number( to[ 2 ] ) : verse;
			if ( to ) {
				if ( ! to[ 1 ] && books.has( endpoint.lastIndex - to[ 2 ].length ) ) {
					return null;
				}
				if ( ! to[ 1 ] && final <= 5 && /^[^\S\r\n]*\p{L}+\.?[^\S\r\n]+\d{1,3}\s*[:：,]/u.test( text.slice( endpoint.lastIndex, endpoint.lastIndex + 100 ) ) ) {
					return null;
				}
				end = endpoint.lastIndex;
			}
			ranges.push( [ chapter, verse, last, final ] );
			if ( ! at( comma, text, end ) ) {
				break;
			}
			if ( books.has( comma.lastIndex ) ) {
				nextBook = true;
				break;
			}
			const next = at( item, text, comma.lastIndex );
			if ( ! next ) {
				break;
			}
			if ( ranges.length === 16 || /^[^\S\r\n]+\p{L}+\.?[^\S\r\n]+\d{1,3}\s*[:：,]/u.test( text.slice( item.lastIndex, item.lastIndex + 100 ) ) ) {
				return null;
			}
			if ( commaStyle ) {
				issue = 'ambiguous_comma';
			}
			end = item.lastIndex;
			chapter = next[ 1 ] ? Number( next[ 1 ] ) : last;
			verse = Number( next[ 2 ] );
		}
		const explicit = at( suffix, text, end );
		if ( explicit ) {
			end = suffix.lastIndex;
			nextBook = !! at( comma, text, end ) && books.has( comma.lastIndex );
		}
		if ( at( interrupted, text, end ) || ( ! nextBook && at( unfinished, text, end ) ) ||
			( at( paren, text, end ) && ! at( prose, text, end ) ) ||
			bytes.encode( text.slice( start, end ) ).length > 512 ) {
			return null;
		}
		return { start, end, ranges, name: match.name, code: explicit ? explicit[ 1 ].toUpperCase() : '', status: issue };
	}

	// Search the sorted list once per requested chapter, even for very sparse editions.
	function hasGap( gaps, book, chapter, from, to ) {
		let low = 0, high = gaps.length;
		while ( low < high ) {
			const mid = Math.floor( ( low + high ) / 2 );
			const [ id, ch, start ] = gaps[ mid ];
			if ( id < book || ( id === book && ( ch < chapter || ( ch === chapter && start <= to ) ) ) ) {
				low = mid + 1;
			} else {
				high = mid;
			}
		}
		const gap = gaps[ low - 1 ];
		return gap && gap[ 0 ] === book && gap[ 1 ] === chapter && gap[ 3 ] >= from;
	}

	function validate( book, hit ) {
		const profile = config.profiles[ config.codes[ hit.code ] ];
		if ( ! profile ) {
			return hit.code ? 'unavailable' : 'no_default';
		}
		const limits = profile.books[ book ];
		if ( ! limits ) {
			return 'missing';
		}
		let count = 0, omitted = 0;
		const chapters = new Set();
		for ( const [ chapter, verse, last, end ] of hit.ranges ) {
			if ( limits[ chapter - 1 ] === undefined || limits[ last - 1 ] === undefined ) {
				return 'invalid_chapter';
			}
			if ( ! limits[ chapter - 1 ] || ! limits[ last - 1 ] ) {
				return 'missing';
			}
			if ( ! verse || ! end || verse > limits[ chapter - 1 ] || end > limits[ last - 1 ] ) {
				return 'invalid_verse';
			}
			if ( chapter > last || ( chapter === last && verse > end ) ) {
				return 'reversed';
			}
			for ( let ch = chapter; ch <= last; ch++ ) {
				chapters.add( ch );
				const from = ch === chapter ? verse : 1;
				const to = ch === last ? end : limits[ ch - 1 ];
				if ( ! to || ( profile.gaps && hasGap( profile.gaps, book, ch, from, to ) ) ) {
					return 'missing';
				}
				count += to - from + 1;
				if ( count > 200 || chapters.size > 10 ) {
					return 'too_large';
				}
				for ( const [ id, c, a, b ] of profile.omissions ) {
					if ( id === book && c === ch && a <= to && b >= from ) {
						omitted += Math.min( b, to ) - Math.max( a, from ) + 1;
					}
				}
			}
		}
		hit.hasOmissions = omitted > 0;
		return omitted === count ? 'omitted' : 'present';
	}

	// Mirror TextNodes::safe_brackets without changing the offsets used for edits.
	function safeBrackets( text ) {
		if ( ! /[[\]]/.test( text ) ) {
			return true;
		}
		let count = 0;
		const rest = text.replace( /\[([0-9]{1,6}|[\p{L}\p{M}]{1,48}(?= ))(?: [\p{L}\p{M}]{1,48}){0,15}\]/gu,
			( note, tag ) => ++count > 64 || shortcodes.has( tag ) ? note : '' );
		return ! /[[\]]/.test( rest );
	}

	window.ibVersesScan = function ( text ) {
		if ( typeof text !== 'string' || text.length > 65536 || text.includes( '\0' ) ||
			bytes.encode( text ).length > 65536 || ! safeBrackets( text ) || ! /[:：]/u.test( text ) && ! ( config.comma && text.includes( ',' ) ) ) {
			return [];
		}
		const hits = [];
		const books = new Map();
		pairs.lastIndex = 0;
		let boundary = 0, tries = 0, pair;
		while ( ( pair = pairs.exec( text ) ) ) {
			if ( ++tries > 128 ) {
				return [];
			}
			let match = before( text, pair );
			if ( ! match ) {
				const word = /(?<=[\p{Zs}\t\u180e])chapter[\p{Zs}\t\u180e]{1,16}$/iu.exec( text.slice( Math.max( 0, pair.index - 24 ), pair.index ) );
				if ( word ) {
					match = before( text, pair, pair.index - word[ 0 ].length );
				}
			}
			if ( match ) {
				books.set( match.start, match );
			}
		}
		for ( const [ start, match ] of books ) {
			const { book, name } = match;
			if ( start < boundary || text[ start - 1 ] === '-' || common.has( name.replace( /\.$/, '' ) ) || prior.test( text.slice( Math.max( boundary, start - 160 ), start ) ) ) {
				continue;
			}
			const hit = parse( text, match, books );
			if ( ! hit ) {
				continue;
			}
			if ( hits.length >= 64 ) {
				return [];
			}
			hit.book = book;
			hit.status = ! book ? 'ambiguous_book' : hit.status || validate( book, hit );
			[ hit.chapter, hit.verse ] = hit.ranges[ 0 ];
			hits.push( hit );
			if ( hit.status !== 'ambiguous_book' && hit.status !== 'ambiguous_comma' ) {
				boundary = hit.end;
			}
		}
		return hits;
	};
}( window.ibVersesEditor ) );
