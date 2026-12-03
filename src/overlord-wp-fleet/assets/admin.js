/* Overlord WP Fleet wp-admin pages: copy buttons and confirm prompts. No dependencies. GPL-2.0-or-later. */
( function () {
	'use strict';

	function textOf( el ) {
		return 'value' in el && typeof el.value === 'string' ? el.value : el.textContent || '';
	}

	function fallbackCopy( text ) {
		var ta = document.createElement( 'textarea' );
		ta.value = text;
		ta.setAttribute( 'readonly', '' );
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		document.body.appendChild( ta );
		ta.select();
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}
		document.body.removeChild( ta );
		return ok;
	}

	/* Labels come from data attributes on the page wrapper (translated in PHP). */
	function msg( btn, key, fallback ) {
		var wrap = btn.closest( '.ovp-admin' );
		return ( wrap && wrap.getAttribute( key ) ) || fallback;
	}

	function flash( btn, ok ) {
		var label = btn.getAttribute( 'data-ovp-label' ) || btn.textContent;
		btn.setAttribute( 'data-ovp-label', label );
		btn.textContent = ok ? msg( btn, 'data-ovp-copied', 'Copied' ) : msg( btn, 'data-ovp-copy-failed', 'Select and copy manually' );
		window.setTimeout( function () {
			btn.textContent = label;
		}, 2000 );
	}

	document.addEventListener( 'click', function ( ev ) {
		var t = ev.target;
		if ( ! ( t instanceof Element ) ) {
			return;
		}
		var copy = t.closest( '[data-ovp-copy]' );
		if ( copy ) {
			ev.preventDefault();
			var src = document.getElementById( copy.getAttribute( 'data-ovp-copy' ) );
			if ( ! src ) {
				return;
			}
			var text = textOf( src );
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then(
					function () {
						flash( copy, true );
					},
					function () {
						flash( copy, fallbackCopy( text ) );
					}
				);
			} else {
				flash( copy, fallbackCopy( text ) );
			}
			return;
		}
		var confirmBtn = t.closest( '[data-ovp-confirm]' );
		if ( confirmBtn && ! window.confirm( confirmBtn.getAttribute( 'data-ovp-confirm' ) ) ) {
			ev.preventDefault();
		}
	} );
}() );
