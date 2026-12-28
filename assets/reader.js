/* Native popovers and all verse text remain usable if this enhancement is absent. */
( () => {
	'use strict';
	if ( ! ( 'showPopover' in HTMLElement.prototype ) ) {
		return;
	}

	let active;
	let frame;
	let restoringFocus;

	// Use only opaque computed sRGB pairs. Never copy site markup or arbitrary CSS.
	function inheritPalette( cite, card ) {
		card.style.removeProperty( '--ibverses-text' );
		card.style.removeProperty( '--ibverses-surface' );
		if ( getComputedStyle( card ).getPropertyValue( '--ibverses-surface' ) ) {
			return;
		}
		const luminance = ( color ) => {
			const rgb = /^rgb\((\d+), (\d+), (\d+)\)$/.exec( color );
			if ( ! rgb ) {
				return NaN;
			}
			return rgb.slice( 1 ).reduce( ( sum, byte, i ) => {
				const c = Number( byte ) / 255;
				return sum + [ 0.2126, 0.7152, 0.0722 ][ i ] * ( c <= 0.04045 ? c / 12.92 : ( ( c + 0.055 ) / 1.055 ) ** 2.4 );
			}, 0 );
		};
		const text = getComputedStyle( cite ).color;
		let surface = 'rgb(255, 255, 255)';
		for ( let el = cite.parentElement; el; el = el.parentElement ) {
			const bg = getComputedStyle( el ).backgroundColor;
			if ( bg !== 'rgba(0, 0, 0, 0)' ) {
				surface = bg;
				break;
			}
		}
		const a = luminance( text );
		const b = luminance( surface );
		if ( ( Math.max( a, b ) + 0.05 ) / ( Math.min( a, b ) + 0.05 ) >= 4.5 ) {
			card.style.setProperty( '--ibverses-text', text );
			card.style.setProperty( '--ibverses-surface', surface );
		}
	}

	function position( { cite, card } ) {
		const anchor = cite.getBoundingClientRect();
		const edge = 8;
		// A wide theme or pinch zoom can leave only part of the page visible.
		const viewport = window.visualViewport;
		const width = viewport?.width || document.documentElement.clientWidth;
		const height = viewport?.height || window.innerHeight;
		const left = ( viewport?.offsetLeft || 0 ) + edge;
		const top = ( viewport?.offsetTop || 0 ) + edge;
		const right = left + width - 2 * edge;
		const bottom = top + height - 2 * edge;
		const below = bottom - anchor.bottom;
		const above = anchor.top - top;
		const down = below >= Math.min( height * 0.7, 430 ) || below >= above;
		const room = Math.max( above, below );
		// Limit width before measuring height so wrapping is accounted for.
		card.style.maxWidth = Math.max( 1, right - left ) + 'px';
		// On wider right-to-left pages the fixed origin can be off screen.
		card.style.left = '0px';
		// Keep the trigger visible on hover and focus. Once the reader takes
		// focus, enlarged controls may need more room for the reading.
		card.style.maxHeight = Math.max( 1, Math.min( room, height * 0.8 ) ) + 'px';
		if ( card.contains( document.activeElement ) && card.scrollHeight > card.clientHeight + 1 ) {
			card.style.maxHeight = Math.max( 1, height - 2 * edge ) + 'px';
		}
		const size = card.getBoundingClientRect();
		const y = down ? anchor.bottom : anchor.top - size.height;
		const x = Math.max( left, Math.min( anchor.left, right - size.width ) );
		card.style.left = ( x - size.left ) + 'px';
		card.style.top = Math.max( top, Math.min( y, bottom - size.height ) ) + 'px';
	}

	function schedule() {
		if ( ! active || frame ) {
			return;
		}
		frame = requestAnimationFrame( () => {
			frame = 0;
			if ( active ) {
				position( active );
			}
		} );
	}

	function expansion( card, reading, onChange ) {
		const expand = card.querySelector( '.ibverses-expand' );
		const more = reading.querySelector( '.ibverses-more' );
		if ( expand && more && expand.children.length === 2 ) {
			const setExpanded = ( open ) => {
				more.hidden = ! open;
				expand.firstElementChild.hidden = open;
				expand.lastElementChild.hidden = ! open;
				expand.setAttribute( 'aria-expanded', String( open ) );
			};
			expand.addEventListener( 'click', () => {
				setExpanded( more.hidden );
				card.scrollTop = 0;
				reading.scrollTop = 0;
				onChange();
			} );
			setExpanded( false );
			expand.hidden = false;
		}
	}

	function enhance( ref ) {
		const cite = ref.querySelector( '.ibverses-cite' );
		const card = ref.querySelector( '.ibverses-passage' );
		const close = card?.querySelector( '.ibverses-close' );
		const reading = card?.querySelector( '.ibverses-reading' );
		if ( reading && card.classList.contains( 'ibverses-sample' ) ) {
			expansion( card, reading, () => {} );
			return;
		}
		if ( ! cite || ! close || ! reading || card.popover !== 'auto' || cite.popoverTargetElement !== card ) {
			return;
		}
		const view = { cite, card };
		let pinned = false;
		let timer;

		function show() {
			clearTimeout( timer );
			if ( active !== view ) {
				inheritPalette( cite, card );
				card.classList.add( 'ibverses-positioned' );
				card.showPopover( { source: cite } );
				active = view;
				cite.setAttribute( 'aria-expanded', 'true' );
				card.scrollTop = 0;
				reading.scrollTop = 0;
			}
			position( view );
		}

		function dismiss() {
			if ( active === view ) {
				const restore = card.contains( document.activeElement ) || pinned;
				card.hidePopover();
				if ( restore ) {
					cite.focus( { preventScroll: true } );
				}
			}
		}

		card.addEventListener( 'beforetoggle', ( event ) => {
			if ( event.newState === 'closed' ) {
				// Native light dismissal can synchronously restore focus to the button.
				// The browser may return to a different reference when the pointer
				// opened the current card. Suppress focus activation for this event.
				clearTimeout( restoringFocus );
				restoringFocus = setTimeout( () => { restoringFocus = 0; }, 0 );
				clearTimeout( timer );
				pinned = false;
				cite.setAttribute( 'aria-expanded', 'false' );
				if ( active === view ) {
					active = null;
				}
			}
		} );

		cite.addEventListener( 'pointerenter', ( event ) => {
			if ( event.pointerType === 'mouse' && ! active?.card.contains( document.activeElement ) ) {
				show();
			}
		} );
		card.addEventListener( 'pointerenter', () => clearTimeout( timer ) );
		ref.addEventListener( 'pointerleave', () => {
			clearTimeout( timer );
			timer = setTimeout( () => {
				if ( ! pinned && ! ref.contains( document.activeElement ) ) {
					dismiss();
				}
			}, 300 );
		} );
		cite.addEventListener( 'focus', () => {
			if ( ! restoringFocus && cite.matches( ':focus-visible' ) ) {
				show();
			}
		} );
		card.addEventListener( 'focusin', ( event ) => {
			// A pointer can focus a button before releasing it. Do not move
			// that button out from under the pointer in the middle of a click.
			if ( event.target.matches( ':focus-visible' ) ) {
				position( view );
			}
		} );
		ref.addEventListener( 'focusout', ( event ) => {
			if ( active === view && event.relatedTarget && ! ref.contains( event.relatedTarget ) ) {
				card.hidePopover();
				// This is an intentional move to another control. Synchronous
				// native focus restoration has finished, so let the next cite open.
				clearTimeout( restoringFocus );
				restoringFocus = 0;
			}
		} );
		cite.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			if ( pinned ) {
				dismiss();
				return;
			}
			show();
			pinned = true;
			close.focus( { preventScroll: true } );
			position( view );
		} );
		close.addEventListener( 'click', ( event ) => {
			event.preventDefault();
			dismiss();
		} );

		expansion( card, reading, () => {
			pinned = true;
			position( view );
		} );
		cite.setAttribute( 'aria-expanded', 'false' );
		view.dismiss = dismiss;
	}

	document.querySelectorAll( '.ibverses-ref' ).forEach( enhance );
	document.addEventListener( 'keydown', ( event ) => {
		if ( active && event.key === 'Escape' && ! event.defaultPrevented ) {
			event.preventDefault();
			active.dismiss();
		}
	} );
	window.addEventListener( 'resize', schedule );
	window.visualViewport?.addEventListener( 'resize', schedule );
	window.visualViewport?.addEventListener( 'scroll', schedule );
	document.addEventListener( 'scroll', schedule, { capture: true, passive: true } );
} )();
