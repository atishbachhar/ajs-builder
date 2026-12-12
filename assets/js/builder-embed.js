/*!
 * AJS Builder — embedded editor bridge.
 *
 * Lets the visual builder open inside the native post edit screen so the
 * Classic Editor and the builder feel like two modes of the same screen.
 */
( function () {
	'use strict';

	var cfg = window.ajsBuilder;

	if ( ! cfg || ! cfg.embedded ) {
		return;
	}

	function wrap() {
		return document.getElementById( 'ajs-embed' );
	}

	function reflow() {
		window.dispatchEvent( new Event( 'resize' ) );
		var frame = document.getElementById( 'ajs-frame' );
		if ( frame && frame.contentWindow ) {
			try {
				frame.contentWindow.dispatchEvent( new Event( 'resize' ) );
			} catch ( err ) {
				// Cross-document events are best-effort only.
			}
		}
	}

	function open( e ) {
		var box = wrap();
		if ( ! box ) {
			// No embedded app on this screen: fall through to the link target
			// (the full-screen builder) instead of hijacking the click.
			return;
		}
		if ( e ) {
			e.preventDefault();
		}
		box.hidden = false;
		document.body.classList.add( 'ajs-builder-editor' );
		// The app sizes itself from the viewport, so nudge it after revealing.
		window.requestAnimationFrame( reflow );
	}

	function close( e ) {
		if ( e ) {
			e.preventDefault();
		}
		var box = wrap();
		if ( box ) {
			box.hidden = true;
		}
		document.body.classList.remove( 'ajs-builder-editor' );
	}

	function boot() {
		document.querySelectorAll( '[data-ajs-open]' ).forEach( function ( el ) {
			el.addEventListener( 'click', open );
		} );

		var closeBtn = document.getElementById( 'ajs-embed-close' );
		if ( closeBtn ) {
			closeBtn.addEventListener( 'click', close );
		}

		document.addEventListener( 'keydown', function ( e ) {
			var box = wrap();
			if ( 'Escape' === e.key && box && ! box.hidden ) {
				close( e );
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
