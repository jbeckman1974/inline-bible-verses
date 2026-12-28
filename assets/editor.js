/**
 * Advisory checks only. The content filter validates reader output independently.
 * Ranges are UTF-16 positions in the current editor, never offsets into saved PHP data.
 */
( function ( config, scan ) {
	'use strict';

	if ( ! config || typeof scan !== 'function' || ! window.wp?.i18n ) {
		return;
	}
	const { __, sprintf } = wp.i18n;
	const name = 'inline-bible-verses/no-preview';
	const marker = 'ibverses-no-preview';
	const keep = __( 'Keep as plain text', 'inline-bible-verses' );
	const restore = __( 'Restore scripture preview', 'inline-bible-verses' );
	const title = __( 'Scripture check', 'inline-bible-verses' );
	const blocked = 'a,code,pre,kbd,samp,button,textarea,script,style,svg,math,template,[hidden],[inert],[aria-hidden="true"],[role="button"],[role="link"],.ibverses-ref';
	const saveTag = '<span class="ibverses-no-preview">';
	const store = 'core/block-editor';
	const source = () => document.getElementById( 'content' );
	const classic = () => window.tinymce?.get( 'content' );
	const editions = Object.keys( config.editions || {} ).filter( code => /^[A-Z][A-Z0-9-]{1,15}$/.test( code ) );
	const attached = new WeakSet();
	const panels = new Set();
	const popup = document.createElement( 'div' );
	let hits = [], active, timer, composing = false, limited = false;
	let sourceUndo, sourceRedo;

	function label( hit ) {
		if ( hit.excluded ) {
			return __( 'Plain text', 'inline-bible-verses' );
		}
		switch ( hit.status ) {
			case 'present':
				return hit.hasOmissions
					? __( 'Includes a verse omitted in this edition.', 'inline-bible-verses' )
					: __( 'Scripture preview', 'inline-bible-verses' );
			case 'omitted':
				return __( 'Omitted in this edition.', 'inline-bible-verses' );
			case 'invalid_chapter':
				return __( 'Check the chapter number.', 'inline-bible-verses' );
			case 'invalid_verse':
				return __( 'Check the verse number.', 'inline-bible-verses' );
			case 'reversed':
				return __( 'The end of the range comes before its start.', 'inline-bible-verses' );
			case 'too_large':
				return __( 'Shorten this reference.', 'inline-bible-verses' );
			case 'missing':
			case 'invalid_book':
				return __( 'This edition does not include the entire reference.', 'inline-bible-verses' );
			case 'ambiguous_book':
				return __( 'This name is disabled or could mean more than one book. Use a different book name.', 'inline-bible-verses' );
			case 'ambiguous_comma':
				if ( hit.ranges.length === 2 && hit.ranges.every( ( [ c, v, last, end ] ) => c === last && v === end ) ) {
					const examples = hit.ranges.map( ( [ c, v ] ) => hit.name + ' ' + c + ',' + v + ( hit.code ? ' (' + hit.code + ')' : '' ) );
					/* translators: 1: first separate reference 2: second separate reference. */
					return sprintf( __( 'To cite two verses, write “%1$s” and “%2$s”.', 'inline-bible-verses' ), ...examples );
				}
				return __( 'Repeat the book and chapter for each verse, or use a colon before a list of verses.', 'inline-bible-verses' );
			case 'ambiguous':
				return __( 'The translation code is ambiguous.', 'inline-bible-verses' );
			default:
				if ( hit.code ) {
					/* translators: %s: translation code typed by the author. */
					return sprintf( __( '%s is unavailable. This reference will appear as plain text.', 'inline-bible-verses' ), hit.code );
				}
				return __( 'The site default is unavailable.', 'inline-bible-verses' );
		}
	}

	function append( parent, tag, text ) {
		const item = document.createElement( tag );
		item.textContent = text;
		parent.appendChild( item );
		return item;
	}

	function button( parent, text, action ) {
		const control = append( parent, 'button', text );
		control.type = 'button';
		control.className = 'button button-small';
		control.addEventListener( 'click', action );
		return control;
	}

	// Never feed source HTML to the scanner or parse drafts into a new document.
	// Accept only balanced, simple markup in Classic Text. Other source can be
	// checked after switching to Visual. Map each plain run back to its exact span.
	function textRuns( raw ) {
		const stack = [], runs = [];
		let cursor = 0, plain = '';
		while ( cursor < raw.length && runs.length < 2048 ) {
			if ( raw[ cursor ] !== '<' ) {
				const index = raw.indexOf( '<', cursor );
				const end = index === -1 ? raw.length : index;
				const part = raw.slice( cursor, end );
				if ( ! stack.some( item => item.skip ) ) {
					runs.push( { offset: plain.length, length: part.length, at: cursor, excluded: stack.some( item => item.excluded ) } );
				}
				plain += part;
				cursor = end;
				continue;
			}
			const end = raw.indexOf( '>', cursor + 1 );
			if ( end === -1 || end - cursor > 1024 ) {
				return null;
			}
			const tag = raw.slice( cursor, end + 1 );
			const inside = tag.slice( 1, -1 ).trim().toLowerCase();
			const closing = inside.startsWith( '/' );
			const key = inside.replace( /^\//, '' ).split( /[\s/]/, 1 )[ 0 ];
			const prose = [ 'p', 'li', 'ol', 'ul', 'br' ].includes( key );
			if ( ! prose && ! [ 'strong', 'em', 'b', 'i', 'a', 'code', 'pre', 'span', 's', 'u' ].includes( key ) ) {
				return null;
			}
			if ( /[<"']/.test( inside ) && tag !== saveTag ) {
				// Avoid crossing quoted attributes, including quoted angle brackets.
				if ( ! /^(a|p|ol|ul|li|span)\s+(?:[\w-]+=(?:"[^"<>]*"|'[^'<>]*')\s*)+$/.test( inside ) ) {
					return null;
				}
			}
			if ( closing ) {
				if ( stack.pop()?.key !== key ) {
					return null;
				}
			} else if ( key !== 'br' ) {
				if ( stack.length > 32 ) {
					return null;
				}
				stack.push( { key, excluded: tag === saveTag, skip: [ 'a', 'code', 'pre' ].includes( key ) || ( inside !== key && tag !== saveTag ) } );
			}
			if ( prose ) {
				plain += '\n';
			}
			cursor = end + 1;
		}
		return stack.length || cursor !== raw.length ? null : { plain, runs };
	}

	function collectText( field ) {
		const raw = field.value;
		const parts = raw.length <= 65536 && textRuns( raw );
		// Entities can hide spaces, digits, suffixes and punctuation across tags.
		// Leave these drafts to Visual, where the browser supplies decoded text.
		if ( ! parts || /&(?:#|[A-Za-z])/.test( parts.plain ) ) {
			limited = true;
			return;
		}
		for ( const hit of scan( parts.plain ) ) {
			const run = parts.runs.find( r => r.offset <= hit.start && hit.end <= r.offset + r.length );
			if ( ! run ) {
				continue;
			}
			const start = hit.start - run.offset + run.at;
			const end = start + hit.end - hit.start;
			const text = raw.slice( start, end );
			if ( run.excluded && raw.slice( start - saveTag.length, end + 7 ) !== saveTag + text + '</span>' ) {
				continue;
			}
			hits.push( { ...hit, raw, field, start, end, text, excluded: run.excluded } );
		}
	}

	const inline = new Set( 'SPAN EM STRONG I B U SMALL MARK Q CITE S SUB SUP ABBR BDI BDO'.split( ' ' ) );

	function eligible( parent, root ) {
		if ( ! parent?.isContentEditable || ! root.contains( parent ) || parent.closest( blocked ) ||
			root.closest( '.' + marker ) || parent.closest( 'p,li' ) !== root.closest( 'p,li' ) ) {
			return false;
		}
		// The editor supplies the editable root and may set role=textbox on it.
		for ( let el = parent; el !== root; el = el.parentElement ) {
			if ( ! inline.has( el.tagName ) || el.hasAttribute( 'role' ) || el.hasAttribute( 'contenteditable' ) ) {
				return false;
			}
		}
		return true;
	}

	// Scan a paragraph as one unit to avoid falsely accepting a prefix whose
	// suffix is inside another tag. Edit only complete matches in one text run.
	function collectVisual( root, blockId ) {
		const doc = root.ownerDocument;
		const walker = doc.createTreeWalker( root, 4 );
		const runs = [];
		let plain = '', node;
		while ( ( node = walker.nextNode() ) ) {
			const parent = node.parentElement;
			if ( eligible( parent, root ) ) {
				runs.push( { node, offset: plain.length } );
			}
			plain += node.data;
			if ( plain.length > 65536 || runs.length > 2048 ) {
				limited = true;
				return;
			}
		}
		for ( const hit of scan( plain ) ) {
			const run = runs.find( r => r.offset <= hit.start && hit.end <= r.offset + r.node.length );
			if ( ! run ) {
				continue;
			}
			const range = doc.createRange();
			range.setStart( run.node, hit.start - run.offset );
			range.setEnd( run.node, hit.end - run.offset );
			const span = run.node.parentElement.closest( '.' + marker );
			if ( span && ( span.tagName !== 'SPAN' || span.className !== marker || span.textContent !== range.toString() ||
				span.parentElement.closest( '.' + marker ) || span.getAttributeNames().some( attr => ! [ 'class', 'data-rich-text-format-boundary' ].includes( attr ) ) ) ) {
				continue;
			}
			hits.push( { ...hit, range, root, node: run.node, plain, blockId, text: range.toString(), span, excluded: !! span } );
		}
	}

	function current( hit ) {
		if ( composing || ! hits.includes( hit ) ) {
			return false;
		}
		if ( hit.field ) {
			return hit.field.value === hit.raw && hit.field.offsetWidth > 0 && ! hit.field.readOnly && ! hit.field.disabled;
		}
		return hit.root.isConnected && hit.root.isContentEditable && hit.root.textContent === hit.plain &&
			hit.node.isConnected && hit.range.toString() === hit.text && hit.range.startContainer === hit.node &&
			eligible( hit.node.parentElement, hit.root ) && hit.node.parentElement.closest( '.' + marker ) === hit.span;
	}

	function changeBlock( hit, change, start, replacement ) {
		const editor = wp.data.select( store );
		const block = editor.getBlock( hit.blockId );
		if ( ! block || editor.getBlockEditingMode?.( hit.blockId ) === 'disabled' ) {
			return;
		}
		const rt = wp.richText;
		const value = rt.create( { html: block.attributes.content } );
		if ( value.text !== hit.plain ) {
			return;
		}
		let next;
		if ( change === 'toggle' ) {
			next = hit.excluded ? rt.removeFormat( value, name, hit.start, hit.end ) : rt.applyFormat( value, { type: name }, hit.start, hit.end );
		} else {
			// Copy only the formatting of the affected text run. A bare string
			// would strip emphasis from a replacement or an appended suffix.
			const insert = rt.create( { text: replacement } );
			insert.formats.fill( value.formats[ start === hit.end ? start - 1 : start ] );
			next = rt.insert( value, insert, start, hit.end );
		}
		wp.data.dispatch( store ).updateBlockAttributes( hit.blockId, { content: rt.toHTMLString( { value: next } ) } );
	}

	function changeVisual( hit, change, start, replacement ) {
		const editor = classic();
		if ( ! editor || editor.isHidden() || editor.getDoc() !== hit.node.ownerDocument ) {
			return;
		}
		editor.undoManager.transact( () => {
			const range = hit.range.cloneRange();
			if ( change !== 'toggle' ) {
				range.setStart( hit.node, range.startOffset + start - hit.start );
				range.deleteContents();
				if ( replacement ) {
					range.insertNode( editor.getDoc().createTextNode( replacement ) );
				}
			} else if ( hit.excluded ) {
				hit.span.replaceWith( ...hit.span.childNodes );
			} else {
				const element = editor.getDoc().createElement( 'span' );
				element.className = marker;
				range.surroundContents( element );
			}
		} );
		editor.nodeChanged();
		editor.fire( 'change' );
	}

	function replaceText( field, start, end, replacement ) {
		field.focus();
		field.setSelectionRange( start, end );
		// Browsers that support insertText record this as one native undo operation.
		const before = field.value;
		if ( document.execCommand?.( 'insertText', false, replacement ) || field.value !== before ) {
			sourceUndo = sourceRedo = null;
			return;
		}
		field.setRangeText( replacement, start, end, 'end' );
		sourceUndo = { before, after: field.value };
		sourceRedo = null;
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	}

	function changeOccurrence( hit, change, code = '' ) {
		if ( ! current( hit ) || ( code && ! editions.includes( code ) ) ) {
			schedule();
			return;
		}
		let start = hit.start, end = hit.end, replacement;
		if ( change === 'toggle' ) {
			replacement = hit.text;
			if ( hit.excluded ) {
				start -= saveTag.length;
				end += 7;
			} else {
				replacement = saveTag + hit.text + '</span>';
			}
		} else {
			const suffix = hit.code ? /\s*\([^()]+\)$/.exec( hit.text ) : null;
			if ( ( hit.code && ! suffix ) || ( ! code && ! config.hasDefault ) ) {
				return;
			}
			start = hit.end - ( suffix ? suffix[ 0 ].length : 0 );
			replacement = code ? ' (' + code + ')' : '';
		}
		close();
		if ( hit.field ) {
			replaceText( hit.field, start, end, replacement );
		} else if ( hit.blockId ) {
			changeBlock( hit, change, start, replacement );
		} else {
			changeVisual( hit, change, start, replacement );
		}
		schedule();
	}

	function close() {
		active = null;
		popup.hidden = true;
		popup.replaceChildren();
	}

	function select( hit ) {
		if ( hit.field ) {
			hit.field.focus();
			hit.field.setSelectionRange( hit.start, hit.end );
		} else if ( hit.blockId ) {
			hit.root.focus();
			wp.data.dispatch( store ).selectionChange( hit.blockId, 'content', hit.start, hit.end );
		} else {
			// A paragraph in the Classic Visual iframe is not itself focusable.
			const editor = classic();
			if ( editor && ! editor.isHidden() && editor.getDoc() === hit.node.ownerDocument ) {
				editor.focus();
				editor.selection.setRng( hit.range );
			}
		}
	}

	function open( hit, focus = false ) {
		if ( ! current( hit ) || ( active === hit && ! focus ) ) {
			return;
		}
		close();
		active = hit;
		append( popup, 'strong', hit.text );
		append( popup, 'span', label( hit ) );
		button( popup, hit.excluded ? restore : keep, () => changeOccurrence( hit, 'toggle' ) );
		if ( ! hit.excluded && ! [ 'ambiguous_book', 'ambiguous_comma' ].includes( hit.status ) ) {
			if ( hit.code && config.hasDefault ) {
				button( popup, __( 'Use site default', 'inline-bible-verses' ), () => changeOccurrence( hit, 'edition' ) );
			}
			if ( editions.length ) {
				const choose = __( 'Choose translation', 'inline-bible-verses' );
				const list = append( popup, 'select', '' );
				list.setAttribute( 'aria-label', choose );
				append( list, 'option', choose ).value = '';
				for ( const code of editions ) {
					append( list, 'option', config.editions[ code ] ).value = code;
				}
				list.addEventListener( 'change', () => {
					if ( list.value ) {
						changeOccurrence( hit, 'edition', list.value );
					}
				} );
			}
		}
		button( popup, __( 'Close', 'inline-bible-verses' ), () => {
			close();
			if ( current( hit ) ) {
				select( hit );
			}
		} );
		popup.hidden = false;
		const anchor = hit.field || hit.range;
		const rect = anchor.getBoundingClientRect();
		const frame = hit.node?.ownerDocument.defaultView.frameElement?.getBoundingClientRect();
		const left = rect.left + ( frame?.left || 0 );
		const top = rect.top + ( frame?.top || 0 );
		const below = top + rect.height + 2;
		popup.style.left = Math.max( 6, Math.min( innerWidth - popup.offsetWidth - 6, left ) ) + 'px';
		popup.style.top = Math.max( 6, Math.min( innerHeight - popup.offsetHeight - 6,
			below + popup.offsetHeight > innerHeight ? top - popup.offsetHeight - 2 : below ) ) + 'px';
		if ( focus ) {
			popup.querySelector( 'button' ).focus();
		}
	}

	function renderPanel( panel ) {
		panel.replaceChildren();
		const count = hits.filter( hit => ! hit.excluded && hit.status !== 'present' ).length;
		/* translators: 1: number of references 2: number of issues. */
		const summary = sprintf( __( 'References: %1$d. Issues: %2$d.', 'inline-bible-verses' ), hits.length, count );
		const status = append( panel, 'p', limited ? __( 'Some text was skipped. Check complex formatting in Visual mode.', 'inline-bible-verses' ) : summary );
		status.setAttribute( 'role', 'status' );
		append( panel, 'p', __( 'Dotted lines mark scriptures. Open options with Alt+Shift+V at a reference, or select an entry below.', 'inline-bible-verses' ) );
		for ( const [ index, hit ] of hits.entries() ) {
			const row = append( panel, 'div', '' );
			row.className = 'ibverses-entry';
			const go = button( row, hit.text, () => {
				if ( ! current( hit ) ) {
					schedule();
					return;
				}
				select( hit );
				open( hit, true );
			} );
			/* translators: 1: occurrence number 2: the reference as written. */
			go.setAttribute( 'aria-label', sprintf( __( 'Go to reference %1$d, %2$s', 'inline-bible-verses' ), index + 1, hit.text ) );
			append( row, 'span', label( hit ) );
		}
	}

	function onKey( event ) {
		if ( active && event.key === 'Escape' ) {
			event.preventDefault();
			const hit = active;
			const returnFocus = popup.contains( event.target );
			close();
			if ( returnFocus && current( hit ) ) {
				select( hit );
			}
		}
		if ( composing || event.isComposing ) {
			return;
		}
		const field = event.target;
		if ( field === source() && ( event.metaKey || event.ctrlKey ) && event.key.toLowerCase() === 'z' ) {
			const state = event.shiftKey ? sourceRedo : sourceUndo;
			if ( state && field.value === ( event.shiftKey ? state.before : state.after ) ) {
				event.preventDefault();
				field.value = event.shiftKey ? state.after : state.before;
				sourceUndo = event.shiftKey ? state : null;
				sourceRedo = event.shiftKey ? null : state;
				field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			}
		}
		if ( event.altKey && event.shiftKey && event.code === 'KeyV' ) {
			const point = field.ownerDocument.getSelection();
			const hit = hits.find( item => item.field
				? item.field === field && item.start <= field.selectionStart && field.selectionStart <= item.end
				: item.node === point?.anchorNode && item.range.isPointInRange( point.anchorNode, point.anchorOffset ) );
			if ( hit ) {
				event.preventDefault();
				open( hit, true );
			}
		}
	}

	function pointAt( event ) {
		if ( composing || ( event.type === 'pointermove' && ( event.buttons || event.pointerType !== 'mouse' || popup.contains( document.activeElement ) ) ) ) {
			return;
		}
		for ( const hit of hits ) {
			if ( ! hit.range || ! hit.root.contains( event.target ) || ( hit.excluded && event.type === 'pointermove' ) ) {
				continue;
			}
			for ( const rect of hit.range.getClientRects() ) {
				if ( event.clientX >= rect.left && event.clientX <= rect.right && event.clientY >= rect.top && event.clientY <= rect.bottom ) {
					open( hit );
					return;
				}
			}
		}
	}

	function attach( doc ) {
		if ( attached.has( doc ) ) {
			return;
		}
		attached.add( doc );
		if ( doc !== document ) {
			const style = append( doc.head, 'style', '::highlight(ibverses-match){text-decoration:underline dotted currentColor 2px}::highlight(ibverses-warning){text-decoration:underline wavy currentColor}' );
			style.className = 'ibverses-highlights';
		}
		doc.addEventListener( 'pointermove', pointAt );
		doc.addEventListener( 'click', pointAt );
		doc.addEventListener( 'pointerdown', event => {
			if ( ! popup.contains( event.target ) ) {
				close();
			}
		} );
		doc.addEventListener( 'keydown', onKey );
		doc.addEventListener( 'compositionstart', () => {
			composing = true;
			close();
		} );
		doc.addEventListener( 'compositionend', () => {
			composing = false;
			schedule();
		} );
		doc.addEventListener( 'input', event => {
			if ( event.target === source() || event.target.isContentEditable ) {
				schedule();
			}
		} );
	}

	function refresh() {
		if ( composing ) {
			return;
		}
		close();
		hits = [];
		limited = false;
		const frame = document.querySelector( 'iframe[name="editor-canvas"]' );
		const editor = classic();
		const doc = config.block ? frame?.contentDocument || document : editor?.getDoc() || document;
		attach( doc );
		if ( ! config.block && ( ! editor || editor.isHidden() ) ) {
			if ( source()?.offsetWidth ) {
				collectText( source() );
			}
		} else {
			const targets = config.block ? '[data-type="core/paragraph"],[data-type="core/list-item"]' : 'p,li';
			let bytes = 0, items = 0;
			for ( const container of doc.querySelectorAll( targets ) ) {
				const id = config.block && container.dataset.block;
				const root = ! config.block || container.isContentEditable ? container : container.querySelector( '[data-wp-block-attribute-key="content"]' );
				if ( ! root?.isContentEditable || root.closest( blocked + ',.ibverses-no-preview' ) || ( config.block && ! id ) ) {
					continue;
				}
				bytes += root.textContent.length;
				if ( ++items > 512 || bytes > 131072 || hits.length >= 64 ) {
					limited = true;
					break;
				}
				collectVisual( root, id );
			}
			hits = hits.slice( 0, 64 );
		}
		const view = doc.defaultView;
		if ( view?.CSS?.highlights && view.Highlight ) {
			for ( const type of [ 'ibverses-match', 'ibverses-warning' ] ) {
				const ranges = hits.filter( hit => hit.range && ! hit.excluded && ( hit.status === 'present' ) === ( type === 'ibverses-match' ) );
				view.CSS.highlights.set( type, new view.Highlight( ...ranges.map( hit => hit.range ) ) );
			}
		}
		panels.forEach( renderPanel );
	}

	function schedule() {
		close();
		clearTimeout( timer );
		timer = setTimeout( refresh, 320 );
	}

	function blockPanel() {
		const { createElement: el, useEffect, useRef } = wp.element;
		const Panel = wp.editor.PluginDocumentSettingPanel || wp.editPost?.PluginDocumentSettingPanel;
		if ( ! Panel ) {
			return;
		}
		function List() {
			const ref = useRef();
			useEffect( () => {
				const panel = ref.current;
				panels.add( panel );
				renderPanel( panel );
				return () => panels.delete( panel );
			}, [] );
			return el( 'div', { className: 'ibverses-check', ref } );
		}
		wp.plugins.registerPlugin( 'inline-bible-verses', {
			render: () => el( Panel, { name: 'check', title }, el( List ) ),
		} );
		let last;
		wp.data.subscribe( () => {
			const blocks = wp.data.select( store ).getBlocks();
			if ( blocks !== last ) {
				last = blocks;
				schedule();
			}
		}, store );
	}

	if ( config.block ) {
		wp.richText.registerFormatType( name, {
			title: keep,
			tagName: 'span',
			className: marker,
			edit: () => null,
		} );
		blockPanel();
	}

	wp.domReady( () => {
		popup.className = 'ibverses-options';
		popup.setAttribute( 'role', 'group' );
		popup.setAttribute( 'aria-label', title );
		popup.hidden = true;
		document.body.appendChild( popup );
		attach( document );
		document.addEventListener( 'load', event => {
			if ( event.target.matches?.( '#content_ifr, iframe[name="editor-canvas"]' ) ) {
				schedule();
			}
		}, true );
		if ( ! config.block ) {
			const wrap = document.getElementById( 'postdivrich' );
			if ( ! wrap || ! source() ) {
				return;
			}
			const section = document.createElement( 'section' );
			section.className = 'ibverses-classic';
			wrap.after( section );
			append( section, 'h3', title );
			const panel = append( section, 'div', '' );
			panel.className = 'ibverses-check';
			panels.add( panel );
			document.getElementById( 'wp-content-wrap' )?.addEventListener( 'click', event => {
				if ( event.target.closest( '.wp-switch-editor' ) ) {
					schedule();
				}
			} );
			const listen = editor => {
				if ( editor?.id === 'content' ) {
					editor.on( 'init SetContent Undo Redo change show hide', schedule );
				}
			};
			listen( classic() );
			window.tinymce?.on( 'AddEditor', event => listen( event.editor ) );
		}
		schedule();
	} );
} )( window.ibVersesEditor, window.ibVersesScan );
