/*!
 * AJSB Builder — front-end behaviour.
 * Accordion, tabs, counters, progress and lightbox. Exposes
 * window.ajsbBuilderFrontend.init(scope) so the editor can re-init after a render.
 */
( function () {
	'use strict';

	function ready( fn ) {
		if ( 'loading' !== document.readyState ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function initAccordion( scope ) {
		scope.querySelectorAll( '[data-accordion]' ).forEach( function ( acc ) {
			if ( acc.__ajsbInit ) {
				return;
			}
			acc.__ajsbInit = true;
			acc.querySelectorAll( '.ajsb-acc__head' ).forEach( function ( head ) {
				head.addEventListener( 'click', function ( e ) {
					if ( document.body.classList.contains( 'ajsb-builder-editing' ) ) {
						e.preventDefault();
						return;
					}
					var item = head.closest( '.ajsb-acc__item' );
					if ( item ) {
						item.classList.toggle( 'is-open' );
					}
				} );
			} );
		} );
	}

	function initTabs( scope ) {
		scope.querySelectorAll( '[data-tabs]' ).forEach( function ( tabs ) {
			if ( tabs.__ajsbInit ) {
				return;
			}
			tabs.__ajsbInit = true;
			var nav = tabs.querySelector( '.ajsb-tabs__nav' );
			var panes = tabs.querySelector( '.ajsb-tabs__panes' );
			if ( ! nav || ! panes ) {
				return;
			}
			nav.querySelectorAll( '.ajsb-tabs__tab' ).forEach( function ( tab ) {
				tab.addEventListener( 'click', function ( e ) {
					if ( document.body.classList.contains( 'ajsb-builder-editing' ) ) {
						e.preventDefault();
						return;
					}
					var i = tab.getAttribute( 'data-tab' );
					nav.querySelectorAll( '.ajsb-tabs__tab' ).forEach( function ( t ) {
						t.classList.toggle( 'is-active', t === tab );
					} );
					panes.querySelectorAll( '.ajsb-tabs__pane' ).forEach( function ( p ) {
						p.classList.toggle( 'is-active', p.getAttribute( 'data-pane' ) === i );
					} );
				} );
			} );
		} );
	}

	// Accordion with photo: one open item at a time, opened on click or hover.
	function initAccordionPhoto( scope ) {
		scope.querySelectorAll( '[data-accph]' ).forEach( function ( box ) {
			if ( box.__ajsbInit ) {
				return;
			}
			box.__ajsbInit = true;
			var hover = box.getAttribute( 'data-trigger' ) === 'hover';
			var tabs = box.querySelectorAll( '.ajsb-accph__tab' );
			var panes = box.querySelectorAll( '.ajsb-accph__pane' );

			function open( i ) {
				tabs.forEach( function ( t ) {
					var on = t.getAttribute( 'data-tab' ) === i;
					t.classList.toggle( 'is-active', on );
					t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				} );
				panes.forEach( function ( p ) {
					p.classList.toggle( 'is-active', p.getAttribute( 'data-pane' ) === i );
				} );
			}

			// Items can be closed again in the simple accordion layout, and on
			// phones (where side tabs also stack as an accordion).
			function canClose() {
				return box.classList.contains( 'ajsb-w-accph--accordion' ) ||
					window.matchMedia( '(max-width: 767px)' ).matches;
			}

			tabs.forEach( function ( tab ) {
				var i = tab.getAttribute( 'data-tab' );
				tab.addEventListener( 'click', function () {
					if ( tab.classList.contains( 'is-active' ) && canClose() ) {
						open( null );
						return;
					}
					open( i );
				} );
				// Hover only makes sense where there is a mouse.
				if ( hover ) {
					tab.addEventListener( 'mouseenter', function () {
						if ( window.matchMedia( '(hover: hover)' ).matches ) {
							open( i );
						}
					} );
				}
			} );
		} );
	}

	// Group slider: native scroll + snap, arrows move one card, loops at the ends.
	function initGroupSlider( scope ) {
		scope.querySelectorAll( '[data-gslider]' ).forEach( function ( el ) {
			if ( el.__ajsbInit ) {
				return;
			}
			el.__ajsbInit = true;
			var track = el.querySelector( '.ajsb-gslider__track' );
			if ( ! track ) {
				return;
			}
			var autoplay = el.getAttribute( 'data-autoplay' ) === '1';
			var speed = parseInt( el.getAttribute( 'data-speed' ), 10 ) || 5000;
			var timer = null;

			function step( dir ) {
				var card = track.querySelector( '.ajsb-gslider__card' );
				var gap = parseFloat( window.getComputedStyle( track ).columnGap ) || 0;
				var width = card ? card.getBoundingClientRect().width + gap : track.clientWidth;
				var max = track.scrollWidth - track.clientWidth - 2;
				if ( dir > 0 && track.scrollLeft >= max ) {
					track.scrollTo( { left: 0, behavior: 'smooth' } );
				} else if ( dir < 0 && track.scrollLeft <= 2 ) {
					track.scrollTo( { left: track.scrollWidth, behavior: 'smooth' } );
				} else {
					track.scrollBy( { left: dir * width, behavior: 'smooth' } );
				}
			}
			function stop() {
				if ( timer ) {
					clearInterval( timer );
					timer = null;
				}
			}
			function start() {
				stop();
				if ( ! autoplay || editing() ) {
					return;
				}
				timer = setInterval( function () {
					if ( ! el.isConnected ) {
						stop();
						return;
					}
					step( 1 );
				}, speed );
			}

			[ [ '.ajsb-gslider__nav--prev', -1 ], [ '.ajsb-gslider__nav--next', 1 ] ].forEach( function ( pair ) {
				var btn = el.querySelector( pair[ 0 ] );
				if ( btn ) {
					btn.addEventListener( 'click', function ( e ) {
						e.preventDefault();
						step( pair[ 1 ] );
						start();
					} );
				}
			} );
			el.addEventListener( 'mouseenter', stop );
			el.addEventListener( 'mouseleave', start );
			el.addEventListener( 'focusin', stop );
			start();
		} );
	}

	function runCounter( el ) {
		if ( el.__ajsbDone ) {
			return;
		}
		el.__ajsbDone = true;
		var start = parseFloat( el.getAttribute( 'data-start' ) ) || 0;
		var end = parseFloat( el.getAttribute( 'data-end' ) ) || 0;
		var pre = el.getAttribute( 'data-prefix' ) || '';
		var suf = el.getAttribute( 'data-suffix' ) || '';
		var dur = parseInt( el.getAttribute( 'data-duration' ), 10 ) || 1100;
		var t0 = null;
		function step( ts ) {
			if ( ! t0 ) {
				t0 = ts;
			}
			var p = Math.min( 1, ( ts - t0 ) / dur );
			var eased = 1 - Math.pow( 1 - p, 3 );
			var v = Math.round( start + ( end - start ) * eased );
			el.textContent = pre + v.toLocaleString() + suf;
			if ( p < 1 ) {
				window.requestAnimationFrame( step );
			}
		}
		window.requestAnimationFrame( step );
	}

	function initCounters( scope ) {
		var els = scope.querySelectorAll( '[data-counter]:not([data-ajsb-observed])' );
		if ( ! els.length ) {
			return;
		}
		if ( 'IntersectionObserver' in window ) {
			var io = new IntersectionObserver( function ( entries ) {
				entries.forEach( function ( entry ) {
					if ( entry.isIntersecting ) {
						runCounter( entry.target );
						io.unobserve( entry.target );
					}
				} );
			}, { threshold: 0.25 } );
			els.forEach( function ( el ) {
				el.setAttribute( 'data-ajsb-observed', '1' );
				io.observe( el );
			} );
		} else {
			els.forEach( runCounter );
		}
	}

	function initLightbox( scope ) {
		if ( ! document.getElementById( 'ajsb-lightbox-style' ) ) {
			var style = document.createElement( 'style' );
			style.id = 'ajsb-lightbox-style';
			style.textContent = '.ajsb-lightbox{position:fixed;inset:0;z-index:100001;background:rgba(8,10,14,.9);display:flex;align-items:center;justify-content:center;padding:4vw;cursor:zoom-out}.ajsb-lightbox img{max-width:100%;max-height:92vh;border-radius:8px;box-shadow:0 30px 60px rgba(0,0,0,.5)}';
			document.head.appendChild( style );
		}
		scope.querySelectorAll( '[data-lightbox]' ).forEach( function ( a ) {
			if ( a.__ajsbInit ) {
				return;
			}
			a.__ajsbInit = true;
			a.addEventListener( 'click', function ( e ) {
				if ( editing() ) {
					e.preventDefault();
					return;
				}
				var src = a.getAttribute( 'href' );
				if ( ! src ) {
					return;
				}
				e.preventDefault();
				var ov = document.createElement( 'div' );
				ov.className = 'ajsb-lightbox';
				ov.innerHTML = '<img alt="">';
				ov.querySelector( 'img' ).src = src;
				ov.addEventListener( 'click', function () {
					ov.remove();
				} );
				document.body.appendChild( ov );
			} );
		} );
	}

	function editing() {
		return document.body.classList.contains( 'ajsb-builder-editing' );
	}

	/**
	 * Mount a carousel/slider. Supports slide + fade transitions, autoplay,
	 * looping, pause-on-hover, arrows and dots, and any number of slides per
	 * view (the step is measured from the DOM so multi-column layouts work).
	 *
	 * @param {Element} root Slider root element.
	 * @param {Object}  sel  Selectors: track, slide, dot, prev, next, dotAttr.
	 */
	function mountCarousel( root, sel ) {
		if ( root.__ajsbInit ) {
			return;
		}
		root.__ajsbInit = true;
		var track  = root.querySelector( sel.track );
		var slides = Array.prototype.slice.call( root.querySelectorAll( sel.slide ) );
		if ( slides.length < 2 ) {
			return;
		}
		var dots  = Array.prototype.slice.call( root.querySelectorAll( sel.dot ) );
		var speed = parseInt( root.getAttribute( 'data-speed' ), 10 ) || 4000;
		var autoplay = root.getAttribute( 'data-autoplay' ) === '1';
		var loop  = root.getAttribute( 'data-loop' ) !== '0';
		var pause = root.getAttribute( 'data-pause' ) !== '0';
		var transition = root.getAttribute( 'data-transition' ) || 'slide';
		var index = 0;
		var timer = null;

		function step() {
			if ( slides.length < 2 ) {
				return slides.length ? slides[ 0 ].offsetWidth : 0;
			}
			return Math.max( 1, slides[ 1 ].offsetLeft - slides[ 0 ].offsetLeft );
		}
		function perView() {
			if ( ! track ) {
				return 1;
			}
			return Math.max( 1, Math.round( track.clientWidth / step() ) );
		}
		function maxIndex() {
			return Math.max( 0, slides.length - perView() );
		}
		function apply() {
			slides.forEach( function ( s, n ) {
				s.classList.toggle( 'is-active', n === index );
			} );
			dots.forEach( function ( d, n ) {
				d.classList.toggle( 'is-active', n === index );
			} );
			if ( track ) {
				if ( transition === 'fade' ) {
					track.style.transform = '';
				} else {
					track.style.transform = 'translateX(' + ( -index * step() ) + 'px)';
				}
			}
		}
		function go( i ) {
			var last = maxIndex();
			if ( loop ) {
				index = ( ( i % slides.length ) + slides.length ) % slides.length;
				if ( index > last ) {
					index = 0;
				}
			} else {
				index = Math.max( 0, Math.min( last, i ) );
			}
			apply();
		}
		function next() {
			if ( ! loop && index >= maxIndex() ) {
				stop();
				return;
			}
			go( index + 1 );
		}
		function prev() {
			go( index - 1 );
		}
		function stop() {
			if ( timer ) {
				clearInterval( timer );
				timer = null;
			}
		}
		function start() {
			stop();
			if ( ! autoplay ) {
				return;
			}
			timer = setInterval( function () {
				if ( ! root.isConnected ) {
					stop();
					return;
				}
				next();
			}, speed );
		}

		var prevBtn = root.querySelector( sel.prev );
		var nextBtn = root.querySelector( sel.next );
		if ( prevBtn ) {
			prevBtn.addEventListener( 'click', function ( e ) {
				if ( editing() ) {
					return;
				}
				e.preventDefault();
				prev();
				start();
			} );
		}
		if ( nextBtn ) {
			nextBtn.addEventListener( 'click', function ( e ) {
				if ( editing() ) {
					return;
				}
				e.preventDefault();
				next();
				start();
			} );
		}
		dots.forEach( function ( d ) {
			d.addEventListener( 'click', function ( e ) {
				if ( editing() ) {
					return;
				}
				e.preventDefault();
				var i = parseInt( d.getAttribute( sel.dotAttr ) || d.getAttribute( 'data-slide' ) || d.getAttribute( 'data-index' ), 10 ) || 0;
				go( i );
				start();
			} );
		} );
		if ( pause ) {
			root.addEventListener( 'mouseenter', stop );
			root.addEventListener( 'mouseleave', start );
		}
		if ( track ) {
			root.__ajsbSliderApply = apply;
		}
		apply();
		start();
	}

	function initSlider( scope ) {
		scope.querySelectorAll( '[data-slider]' ).forEach( function ( slider ) {
			mountCarousel( slider, {
				track: '.ajsb-w-slider__slides',
				slide: '.ajsb-w-slider__slide',
				dot: '.ajsb-w-slider__dot',
				prev: '.ajsb-w-slider__nav--prev',
				next: '.ajsb-w-slider__nav--next',
				dotAttr: 'data-slide'
			} );
		} );
	}

	function initTestimonialSlider( scope ) {
		scope.querySelectorAll( '[data-testimonial-slider]' ).forEach( function ( el ) {
			mountCarousel( el, {
				track: '.ajsb-testimonial__track',
				slide: '.ajsb-testimonial__slide',
				dot: '.ajsb-testimonial__dot',
				prev: '.ajsb-testimonial__nav--prev',
				next: '.ajsb-testimonial__nav--next',
				dotAttr: 'data-index'
			} );
		} );
	}

	function initLogoSlider( scope ) {
		scope.querySelectorAll( '[data-logo-slider]' ).forEach( function ( el ) {
			mountCarousel( el, {
				track: '.ajsb-w-logos__track',
				slide: '.ajsb-w-logos__item',
				dot: '.ajsb-w-logos__dot',
				prev: '.ajsb-w-logos__nav--prev',
				next: '.ajsb-w-logos__nav--next',
				dotAttr: 'data-index'
			} );
		} );
	}

	function initFeaturedCategorySlider( scope ) {
		scope.querySelectorAll( '[data-fcat-slider]' ).forEach( function ( el ) {
			mountCarousel( el, {
				track: '.ajsb-fcat__track',
				slide: '.ajsb-fcat__slide',
				dot: '.ajsb-fcat__dot',
				prev: '.ajsb-fcat__nav--prev',
				next: '.ajsb-fcat__nav--next',
				dotAttr: 'data-index'
			} );
		} );
	}

	function initProductSlider( scope ) {
		scope.querySelectorAll( '[data-pslider]' ).forEach( function ( el ) {
			if ( el.__ajsbInit ) {
				return;
			}
			el.__ajsbInit = true;
			var track = el.querySelector( '.ajsb-w-pslider__track ul.products' );
			if ( ! track ) {
				return;
			}
			var speed = parseInt( el.getAttribute( 'data-speed' ), 10 ) || 4000;
			var autoplay = el.getAttribute( 'data-autoplay' ) === '1';
			var timer = null;

			function step( dir ) {
				var item = track.querySelector( 'li.product' );
				var gap = 20;
				var width = item ? ( item.getBoundingClientRect().width + gap ) : track.clientWidth;
				var maxScroll = track.scrollWidth - track.clientWidth - 2;
				if ( dir > 0 && track.scrollLeft >= maxScroll ) {
					track.scrollTo( { left: 0, behavior: 'smooth' } );
					return;
				}
				if ( dir < 0 && track.scrollLeft <= 2 ) {
					track.scrollTo( { left: track.scrollWidth, behavior: 'smooth' } );
					return;
				}
				track.scrollBy( { left: dir * width, behavior: 'smooth' } );
			}
			function stop() {
				if ( timer ) {
					clearInterval( timer );
					timer = null;
				}
			}
			function start() {
				stop();
				if ( ! autoplay ) {
					return;
				}
				timer = setInterval( function () {
					if ( ! el.isConnected ) {
						stop();
						return;
					}
					step( 1 );
				}, speed );
			}

			var prevBtn = el.querySelector( '.ajsb-pslider__nav--prev' );
			var nextBtn = el.querySelector( '.ajsb-pslider__nav--next' );
			if ( prevBtn ) {
				prevBtn.addEventListener( 'click', function ( e ) {
					if ( editing() ) {
						return;
					}
					e.preventDefault();
					step( -1 );
					start();
				} );
			}
			if ( nextBtn ) {
				nextBtn.addEventListener( 'click', function ( e ) {
					if ( editing() ) {
						return;
					}
					e.preventDefault();
					step( 1 );
					start();
				} );
			}
			el.addEventListener( 'mouseenter', stop );
			el.addEventListener( 'mouseleave', start );
			start();
		} );
	}

	function initLoop( scope ) {
		scope.querySelectorAll( '[data-loop]' ).forEach( function ( el ) {
			if ( el.__ajsbInit ) {
				return;
			}
			el.__ajsbInit = true;
			var track = el.querySelector( '.ajsb-loop__track' );
			if ( ! track ) {
				return;
			}
			var items = Array.prototype.slice.call( track.querySelectorAll( '.ajsb-loop__item' ) );
			if ( items.length < 2 ) {
				return;
			}
			var dots = Array.prototype.slice.call( el.querySelectorAll( '.ajsb-loop__dot' ) );
			var speed = parseInt( el.getAttribute( 'data-speed' ), 10 ) || 4000;
			var autoplay = el.getAttribute( 'data-autoplay' ) === '1';
			var loop = el.getAttribute( 'data-loop-scroll' ) !== '0';
			var pause = el.getAttribute( 'data-pause' ) !== '0';
			var timer = null;

			function gap() {
				var g = parseFloat( window.getComputedStyle( track ).columnGap );
				return isNaN( g ) ? 0 : g;
			}
			function step( dir ) {
				var first = items[ 0 ];
				var width = first ? ( first.getBoundingClientRect().width + gap() ) : track.clientWidth;
				var maxScroll = track.scrollWidth - track.clientWidth - 2;
				if ( dir > 0 && track.scrollLeft >= maxScroll ) {
					track.scrollTo( { left: loop ? 0 : track.scrollLeft, behavior: 'smooth' } );
					return;
				}
				if ( dir < 0 && track.scrollLeft <= 2 ) {
					track.scrollTo( { left: loop ? track.scrollWidth : 0, behavior: 'smooth' } );
					return;
				}
				track.scrollBy( { left: dir * width, behavior: 'smooth' } );
			}
			function goTo( i ) {
				var first = items[ i ];
				if ( ! first ) {
					return;
				}
				var left = track.scrollLeft + first.getBoundingClientRect().left - track.getBoundingClientRect().left;
				track.scrollTo( { left: Math.max( 0, left ), behavior: 'smooth' } );
			}
			function updateDots() {
				if ( ! dots.length ) {
					return;
				}
				var w = items[ 0 ].getBoundingClientRect().width + gap();
				var idx = w ? Math.round( track.scrollLeft / w ) : 0;
				idx = Math.max( 0, Math.min( items.length - 1, idx ) );
				dots.forEach( function ( d, n ) {
					d.classList.toggle( 'is-active', n === idx );
				} );
			}
			function stop() {
				if ( timer ) {
					clearInterval( timer );
					timer = null;
				}
			}
			function start() {
				stop();
				if ( ! autoplay || editing() ) {
					return;
				}
				timer = setInterval( function () {
					if ( ! el.isConnected ) {
						stop();
						return;
					}
					step( 1 );
				}, speed );
			}

			var prevBtn = el.querySelector( '.ajsb-loop__nav--prev' );
			var nextBtn = el.querySelector( '.ajsb-loop__nav--next' );
			if ( prevBtn ) {
				prevBtn.addEventListener( 'click', function ( e ) {
					if ( editing() ) {
						return;
					}
					e.preventDefault();
					step( -1 );
					start();
				} );
			}
			if ( nextBtn ) {
				nextBtn.addEventListener( 'click', function ( e ) {
					if ( editing() ) {
						return;
					}
					e.preventDefault();
					step( 1 );
					start();
				} );
			}
			dots.forEach( function ( d ) {
				d.addEventListener( 'click', function ( e ) {
					if ( editing() ) {
						return;
					}
					e.preventDefault();
					goTo( parseInt( d.getAttribute( 'data-index' ), 10 ) || 0 );
					start();
				} );
			} );
			track.addEventListener( 'scroll', updateDots, { passive: true } );
			el.addEventListener( 'mouseenter', function () {
				if ( pause ) {
					stop();
				}
			} );
			el.addEventListener( 'mouseleave', function () {
				if ( pause ) {
					start();
				}
			} );
			updateDots();
			start();
		} );
	}

	function initStickyHeader( scope ) {
		var header = scope.querySelector ? scope.querySelector( '.ajsb-custom-header[data-ajsb-sticky="1"]' ) : null;
		if ( ! header || header.__ajsbSticky ) {
			return;
		}
		header.__ajsbSticky = true;

		var adminBar = document.getElementById( 'wpadminbar' );
		var offset = adminBar ? adminBar.offsetHeight : 0;

		function update() {
			if ( document.body.classList.contains( 'ajsb-builder-editing' ) ) {
				return;
			}
			var stuck = window.pageYOffset > 0 && header.getBoundingClientRect().top <= offset + 0.5;
			header.classList.toggle( 'is-stuck', stuck );
		}

		window.addEventListener( 'scroll', update, { passive: true } );
		window.addEventListener( 'resize', function () {
			offset = adminBar ? adminBar.offsetHeight : 0;
			update();
		} );
		update();
	}

	function initHeaderActions( scope ) {
		scope.querySelectorAll( '[data-ajsb-search-toggle]' ).forEach( function ( btn ) {
			if ( btn.__ajsbInit ) {
				return;
			}
			btn.__ajsbInit = true;
			btn.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				var panel = btn.parentNode ? btn.parentNode.querySelector( '.ajsb-w-search__panel' ) : null;
				if ( ! panel ) {
					return;
				}
				var open = panel.classList.toggle( 'is-open' );
				btn.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				var input = panel.querySelector( 'input' );
				if ( open && input ) {
					input.focus();
				}
			} );
		} );

	}

	/* ---------------------------------------------------------- Navigation */
	var NAV_CHEVRON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><polyline points="6 9 12 15 18 9"/></svg>';

	function navBreakpoint( nav ) {
		if ( nav.classList.contains( 'ajsb-w-nav--bp-never' ) ) {
			return 0;
		}
		return nav.classList.contains( 'ajsb-w-nav--bp-mobile' ) ? 767 : 1024;
	}
	function navIsCollapsed( nav ) {
		var bp = navBreakpoint( nav );
		return bp > 0 && window.innerWidth <= bp;
	}

	/**
	 * Navigation: menu button + drawer/panel, accordion sub-menus on small
	 * screens, and keeping desktop dropdowns / mega menus inside the window.
	 */
	function initNav( scope ) {
		scope.querySelectorAll( '.ajsb-w-nav' ).forEach( function ( nav ) {
			if ( nav.__ajsbNav ) {
				return;
			}
			nav.__ajsbNav = true;
			var toggle   = nav.querySelector( '.ajsb-w-nav__toggle' );
			var panel    = nav.querySelector( '.ajsb-w-nav__panel' );
			var closeBtn = nav.querySelector( '.ajsb-w-nav__close' );
			var backdrop = nav.querySelector( '.ajsb-w-nav__backdrop' );
			var drawer   = ! nav.classList.contains( 'ajsb-w-nav--m-dropdown' );
			var subLabel = nav.getAttribute( 'data-sub-label' ) || 'Show sub-menu';

			function setSub( li, open ) {
				li.classList.toggle( 'is-sub-open', open );
				var b = li.querySelector( ':scope > .ajsb-w-nav__sub-toggle' );
				if ( b ) {
					b.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				}
				if ( ! open ) {
					li.querySelectorAll( '.is-sub-open' ).forEach( function ( inner ) {
						setSub( inner, false );
					} );
				}
			}
			function toggleSub( li ) {
				var open = ! li.classList.contains( 'is-sub-open' );
				if ( open && li.parentNode ) {
					// One open branch per level keeps long menus readable.
					Array.prototype.forEach.call( li.parentNode.children, function ( sib ) {
						if ( sib !== li && sib.classList.contains( 'is-sub-open' ) ) {
							setSub( sib, false );
						}
					} );
				}
				setSub( li, open );
			}

			// A small button next to every item that has a sub-menu.
			nav.querySelectorAll( '.ajsb-w-nav__list li' ).forEach( function ( li ) {
				var sub = li.querySelector( ':scope > .sub-menu' );
				if ( ! sub || li.querySelector( ':scope > .ajsb-w-nav__sub-toggle' ) ) {
					return;
				}
				var link = li.querySelector( ':scope > a' );
				var b = document.createElement( 'button' );
				b.type = 'button';
				b.className = 'ajsb-w-nav__sub-toggle';
				b.setAttribute( 'aria-expanded', 'false' );
				b.setAttribute( 'aria-label', subLabel + ( link ? ': ' + link.textContent.trim() : '' ) );
				b.innerHTML = NAV_CHEVRON;
				li.insertBefore( b, sub );
				b.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					toggleSub( li );
				} );
				if ( link ) {
					link.addEventListener( 'click', function ( e ) {
						var href = link.getAttribute( 'href' );
						// Parent items without a real page just open their sub-menu.
						if ( navIsCollapsed( nav ) && ( ! href || href === '#' ) ) {
							e.preventDefault();
							toggleSub( li );
						}
					} );
				}
			} );

			function setOpen( open ) {
				nav.classList.toggle( 'is-open', open );
				if ( toggle ) {
					toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
				}
				document.documentElement.classList.toggle( 'ajsb-nav-lock', open && drawer );
				if ( open && drawer && closeBtn ) {
					closeBtn.focus( { preventScroll: true } );
				} else if ( ! open && toggle && panel && panel.contains( document.activeElement ) ) {
					toggle.focus( { preventScroll: true } );
				}
			}
			if ( toggle ) {
				toggle.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					setOpen( ! nav.classList.contains( 'is-open' ) );
				} );
			}
			if ( closeBtn ) {
				closeBtn.addEventListener( 'click', function ( e ) {
					e.preventDefault();
					setOpen( false );
				} );
			}
			if ( backdrop ) {
				backdrop.addEventListener( 'click', function () {
					setOpen( false );
				} );
			}
			nav.addEventListener( 'keydown', function ( e ) {
				if ( 'Escape' === e.key && nav.classList.contains( 'is-open' ) ) {
					setOpen( false );
				}
			} );
			document.addEventListener( 'click', function ( e ) {
				if ( ! drawer && nav.classList.contains( 'is-open' ) && ! nav.contains( e.target ) ) {
					setOpen( false );
				}
			} );
			if ( panel ) {
				// Jumping to a section on the same page closes the menu.
				panel.addEventListener( 'click', function ( e ) {
					var a = e.target.closest ? e.target.closest( 'a' ) : null;
					if ( a && navIsCollapsed( nav ) && a.hash && a.getAttribute( 'href' ) !== '#' && a.pathname === window.location.pathname ) {
						setOpen( false );
					}
				} );
			}

			// Desktop: flip fly-outs and nudge mega menus so they stay on screen.
			function fit( e ) {
				if ( navIsCollapsed( nav ) ) {
					return;
				}
				var li = e.target.closest ? e.target.closest( 'li' ) : null;
				if ( ! li || ! nav.contains( li ) || li.__ajsbFitted ) {
					return;
				}
				var sub = li.querySelector( ':scope > .sub-menu' );
				if ( ! sub ) {
					return;
				}
				li.__ajsbFitted = true;
				var vw = document.documentElement.clientWidth;
				if ( '1' === window.getComputedStyle( sub ).getPropertyValue( '--ajsb-mega' ).trim() ) {
					sub.style.setProperty( '--ajsb-mega-shift', '0px' );
					var r = sub.getBoundingClientRect();
					var shift = 0;
					if ( r.right > vw - 16 ) {
						shift = vw - 16 - r.right;
					}
					if ( r.left + shift < 16 ) {
						shift = 16 - r.left;
					}
					sub.style.setProperty( '--ajsb-mega-shift', Math.round( shift ) + 'px' );
					return;
				}
				li.classList.remove( 'ajsb-flip' );
				// Once a fly-out has turned left, deeper levels keep going left so
				// they never cover the menu they came from.
				var parentLi = li.parentNode && li.parentNode.closest ? li.parentNode.closest( 'li' ) : null;
				var nested   = parentLi && nav.contains( parentLi ) && parentLi.parentNode && parentLi.parentNode.classList.contains( 'sub-menu' );
				if ( ( nested && parentLi.classList.contains( 'ajsb-flip' ) ) || sub.getBoundingClientRect().right > vw - 8 ) {
					li.classList.add( 'ajsb-flip' );
				}
			}
			nav.addEventListener( 'mouseover', fit );
			nav.addEventListener( 'focusin', fit );

			window.addEventListener( 'resize', function () {
				nav.querySelectorAll( 'li' ).forEach( function ( li ) {
					li.__ajsbFitted = false;
				} );
				if ( ! navIsCollapsed( nav ) && nav.classList.contains( 'is-open' ) ) {
					setOpen( false );
				}
			} );
		} );
	}

	var anchorsReady = false;

	function stickyHeader() {
		var selectors = [
			'.ajsb-custom-header[data-ajsb-sticky="1"]',
			'.ajs-canvas-sticky-header .site-header',
			'header.site-header'
		];
		for ( var i = 0; i < selectors.length; i++ ) {
			var el = document.querySelector( selectors[i] );
			if ( ! el ) {
				continue;
			}
			var position = window.getComputedStyle( el ).position;
			if ( 'sticky' === position || 'fixed' === position ) {
				return el;
			}
		}
		return null;
	}

	function updateAnchorOffset() {
		var offset = 24;
		var header = stickyHeader();
		if ( header ) {
			var top = parseFloat( window.getComputedStyle( header ).top );
			if ( isNaN( top ) || top < 0 ) {
				top = 0;
			}
			// The header's computed top already includes the WordPress admin bar.
			offset = top + header.getBoundingClientRect().height + 12;
		}
		document.documentElement.style.setProperty( '--ajsb-anchor-offset', Math.round( offset ) + 'px' );
	}

	function anchorElement( hash ) {
		if ( ! hash || '#' === hash ) {
			return null;
		}
		var id = hash.substring( 1 );
		try {
			id = decodeURIComponent( id );
		} catch ( e ) {}
		if ( ! id ) {
			return null;
		}
		var el = document.getElementById( id );
		if ( el ) {
			return el;
		}
		// Named anchors keep working for older content.
		try {
			return document.querySelector( '[name="' + id.replace( /(["\\])/g, '\\$1' ) + '"]' );
		} catch ( e ) {
			return null;
		}
	}

	function scrollToAnchor( el, pushHash, hash, instant ) {
		if ( ! el ) {
			return;
		}
		if ( pushHash && hash && location.hash !== hash && window.history && history.pushState ) {
			history.pushState( null, '', hash );
		}
		if ( ! el.hasAttribute( 'tabindex' ) ) {
			el.setAttribute( 'tabindex', '-1' );
		}
		try {
			el.focus( { preventScroll: true } );
		} catch ( e ) {
			el.focus();
		}
		var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		try {
			el.scrollIntoView( { behavior: instant || reduce ? 'auto' : 'smooth', block: 'start' } );
		} catch ( e ) {
			el.scrollIntoView();
		}
	}

	function initAnchors() {
		updateAnchorOffset();
		if ( anchorsReady ) {
			return;
		}
		anchorsReady = true;

		window.addEventListener( 'resize', updateAnchorOffset, { passive: true } );
		window.addEventListener( 'load', updateAnchorOffset );

		document.addEventListener( 'click', function ( e ) {
			if ( e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
				return;
			}
			if ( document.body.classList.contains( 'ajsb-builder-editing' ) ) {
				return;
			}
			var a = e.target.closest && e.target.closest( 'a[href]' );
			if ( ! a || ! a.hash || '#' === a.hash || a.hasAttribute( 'download' ) || a.hasAttribute( 'data-ajsb-window' ) ) {
				return;
			}
			if ( a.target && a.target !== '_self' && a.target !== '' ) {
				return;
			}
			var url;
			try {
				url = new URL( a.href, window.location.href );
			} catch ( err ) {
				return;
			}
			// Only same-page links are smooth-scrolled. Other pages keep normal navigation.
			if ( url.origin !== location.origin ) {
				return;
			}
			var currentPath = location.pathname.replace( /\/+$/, '' ) || '/';
			var linkPath    = url.pathname.replace( /\/+$/, '' ) || '/';
			if ( linkPath !== currentPath || url.search !== location.search ) {
				return;
			}
			var target = anchorElement( a.hash );
			if ( ! target ) {
				return;
			}
			e.preventDefault();
			scrollToAnchor( target, true, a.hash, false );
		} );

		window.addEventListener( 'popstate', function () {
			if ( document.body.classList.contains( 'ajsb-builder-editing' ) ) {
				return;
			}
			var target = anchorElement( location.hash );
			if ( target ) {
				scrollToAnchor( target, false, location.hash, false );
			} else {
				var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
				window.scrollTo( { top: 0, behavior: reduce ? 'auto' : 'smooth' } );
			}
		} );

		// Browsers jump to a hash before this footer script runs; re-seat it below a sticky header.
		var initialTarget = anchorElement( location.hash );
		if ( initialTarget ) {
			scrollToAnchor( initialTarget, false, location.hash, true );
		}
	}

	function init( scope ) {
		scope = scope || document;
		initAccordion( scope );
		initTabs( scope );
		initAccordionPhoto( scope );
		initGroupSlider( scope );
		initCounters( scope );
		initLightbox( scope );
		initSlider( scope );
		initTestimonialSlider( scope );
		initLogoSlider( scope );
		initFeaturedCategorySlider( scope );
		initProductSlider( scope );
		initLoop( scope );
		initStickyHeader( scope );
		initHeaderActions( scope );
		initNav( scope );
		initAnchors();
	}

	window.ajsbBuilderFrontend = { init: init };

	function reflowSliders() {
		document.querySelectorAll( '[data-slider], [data-testimonial-slider], [data-fcat-slider], [data-logo-slider]' ).forEach( function ( r ) {
			if ( typeof r.__ajsbSliderApply === 'function' ) {
				r.__ajsbSliderApply();
			}
		} );
	}
	var reflowTimer = null;
	window.addEventListener( 'resize', function () {
		clearTimeout( reflowTimer );
		reflowTimer = setTimeout( reflowSliders, 150 );
	} );

	ready( function () {
		init( document );
	} );
} )();

/*
 * "Open link in: New window" — open the link in a popup window. The link
 * also has target="_blank", so it still opens (in a new tab) without JS or
 * when the popup is blocked.
 */
( function () {
	'use strict';
	document.addEventListener( 'click', function ( e ) {
		if ( e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
			return;
		}
		var a = e.target.closest && e.target.closest( 'a[data-ajsb-window]' );
		if ( ! a || ! a.href || document.body.classList.contains( 'ajsb-builder-editing' ) ) {
			return;
		}
		var w = Math.min( 1100, screen.availWidth - 40 );
		var h = Math.min( 760, screen.availHeight - 80 );
		var left = Math.max( 0, Math.round( ( screen.availWidth - w ) / 2 ) );
		var top = Math.max( 0, Math.round( ( screen.availHeight - h ) / 2 ) );
		var win = window.open( a.href, '_blank', 'popup=yes,width=' + w + ',height=' + h + ',left=' + left + ',top=' + top );
		if ( win ) {
			win.opener = null; // Same protection as rel="noopener".
			e.preventDefault();
		}
		// Popup blocked: let the link open normally in a new tab.
	} );
} )();
