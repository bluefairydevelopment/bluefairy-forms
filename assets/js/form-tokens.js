/**
 * BlueFairy Forms: fresh tokens for a form served from a cache (WPMAP-152).
 *
 * A page cache hands every visitor the nonce and time token the page was
 * cached with; after a day they are refused. On load, each form asks the site
 * for tokens from now (GET bffrm/v1/tokens/{id}, never cached) and puts them
 * in the form. Logged-in pages are left alone: their nonce belongs to the
 * user, and they are not page-cached. Without this script the server still
 * never drops an expired submission silently: it asks the visitor to send
 * again.
 *
 * WPMAP-453: most anonymous views are not a stale cache hit — no caching
 * plugin, a cache miss, or a page this plugin itself marks uncacheable
 * (PageCache) that only some third-party cache or CDN still served from a
 * copy. The server stamps data-bffrm-rendered with the time the HTML was
 * generated; a page whose stamp is recent was just generated for this
 * visitor and already carries fresh tokens, so the fetch below — one GET to
 * a rate-limited endpoint, which exists only to recover from a genuinely
 * stale copy — is skipped for it.
 */
( function () {
	'use strict';

	// A real page render-to-paint gap is a few seconds at most; a page
	// fetched from a cache can be anywhere from minutes to days old. 60
	// seconds comfortably separates the two without risking a false
	// "stale" read from ordinary network/render latency.
	var STALE_AFTER_SECONDS = 60;

	function isStale( form ) {
		var rendered = parseInt( form.getAttribute( 'data-bffrm-rendered' ), 10 );
		if ( ! rendered ) {
			return true; // no timestamp: refresh, to be safe.
		}
		return ( Date.now() / 1000 - rendered ) > STALE_AFTER_SECONDS;
	}

	function refresh( form ) {
		var url = form.getAttribute( 'data-bffrm-tokens' );
		if ( ! url || ! window.fetch ) {
			return;
		}
		window.fetch( url, { credentials: 'omit', cache: 'no-store', headers: { Accept: 'application/json' } } )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( data ) {
				if ( ! data || 'string' !== typeof data.nonce ) {
					return;
				}
				var nonce = form.querySelector( 'input[name="bffrm_nonce"]' );
				if ( nonce ) {
					nonce.value = data.nonce;
				}
				Object.keys( data.fields || {} ).forEach( function ( name ) {
					var input = form.querySelector( 'input[name="' + name.replace( /[^A-Za-z0-9_\-]/g, '' ) + '"]' );
					if ( input ) {
						input.value = String( data.fields[ name ] );
					}
				} );
				form.setAttribute( 'data-bffrm-fresh', '1' );
			} )
			[ 'catch' ]( function () {} );
	}

	function init() {
		if ( document.body && document.body.classList.contains( 'logged-in' ) ) {
			return;
		}
		Array.prototype.forEach.call( document.querySelectorAll( 'form.bffrm-form[data-bffrm-tokens]' ), function ( form ) {
			if ( isStale( form ) ) {
				refresh( form );
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
