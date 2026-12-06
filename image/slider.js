/* Talea - sliders on the site: the carousel (Builder\Elements\Carousel) and the gallery slideshow (Builder\Elements\Gallery). Front\Seo::head() adds this
 * file; Front\PageFrame keeps it only on a page with a slider (data-carousel, data-slideshow). Without the script the strip scrolls by hand. */
(function () {
	'use strict';

	/* texts: English in the code, the translation in the data-texts attribute of this <script> tag (Front\Seo::SLIDER_SCRIPT_TEXTS) */
	var texts = {};
	try {
		var tag = document.currentScript;
		texts = JSON.parse((tag && tag.getAttribute('data-texts')) || '{}') || {};
	} catch (e) { texts = {}; }
	function T(text) { return typeof texts[text] === 'string' && texts[text] !== '' ? texts[text] : text; }
	/* a right-to-left page (<html dir="rtl">, Arabic): the arrow keys and swipes follow the reading direction */
	var rtl = document.documentElement.dir === 'rtl';

	/* ---------- carousel: arrows scroll the strip by the width of the visible slides, a dot stands for one such page ----------
	   Optional automatic change (data-autoplay = seconds per slide, Builder\Elements\Carousel): it holds while the mouse is over the carousel, a keyboard focus
	   is inside, the tab is hidden or a finger is on the strip; prefers-reduced-motion never starts it; the pause button stops it for good (WCAG 2.2.2).
	   The status line announces the slide only after manual use. data-loop / autoplay: arrows and dots wrap around. Fade: one slide at a time (.tl-active). */

	document.querySelectorAll('[data-carousel], [data-slideshow]').forEach(function (k) {
		var strip = k.querySelector('.tl-carousel-strip, .tl-gallery-strip');
		var arrows = k.querySelectorAll('[data-step]');
		var dots = k.querySelector('.tl-slider-dots');
		var fade = k.classList.contains('tl-carousel--fade');
		var slides = fade ? Array.prototype.slice.call(strip.children) : [];
		var active = 0;
		var seconds = parseInt(k.getAttribute('data-autoplay'), 10) || 0;
		var loop = seconds > 0 || k.hasAttribute('data-loop');
		var pauseButton = k.querySelector(':scope > .tl-slider-controls > .tl-slider-pause');
		var status = k.querySelector(':scope > .tl-slider-controls > .tl-slider-status');
		// the editor's canvas never rotates (elements carry data-tl-id there)
		var armed = seconds > 0 && !k.hasAttribute('data-tl-id');
		var motion = window.matchMedia('(prefers-reduced-motion: reduce)');
		var timer = 0, hovering = false, touching = false, userPaused = false, manualScroll = false;
		// one page = the visible width plus the gap to the next slide; the last page may be shorter (it ends at the end of the strip)
		function page() { return strip.clientWidth + (parseFloat(getComputedStyle(strip).columnGap) || 0); }
		function pages() { return fade ? slides.length : Math.max(1, Math.ceil((strip.scrollWidth - strip.clientWidth) / page() - 0.05) + 1); }
		function atEnd() { return Math.abs(strip.scrollLeft) + strip.clientWidth >= strip.scrollWidth - 2; }
		function current() { return fade ? active : atEnd() ? pages() - 1 : Math.round(Math.abs(strip.scrollLeft) / page()); }
		// in a right-to-left strip scrollLeft runs from 0 to negative values and "next" scrolls to the left
		function state() {
			var x = Math.abs(strip.scrollLeft), end = fade ? active === slides.length - 1 : atEnd();
			if (arrows.length) {
				arrows[0].disabled = !loop && (fade ? active === 0 : x <= 2);
				arrows[1].disabled = !loop && end;
			}
			if (dots) {
				var now = fade ? active : end ? dots.children.length - 1 : Math.round(x / page());
				Array.prototype.forEach.call(dots.children, function (b, i) { b.setAttribute('aria-current', i === now ? 'true' : 'false'); });
			}
		}
		// the page to move to from here by one step (-1 = nowhere: the end of a strip that does not loop)
		function target(d) {
			var n = pages(), t = current() + d;
			if (t >= 0 && t < n) { return t; }
			return loop ? (t + n) % n : -1;
		}
		function goTo(i, instant) {
			if (fade) {
				active = i;
				slides.forEach(function (s, j) { s.classList.toggle('tl-active', j === i); });
				state();
				return;
			}
			strip.scrollTo({ left: Math.min(i * page(), strip.scrollWidth - strip.clientWidth) * (rtl ? -1 : 1), behavior: instant ? 'instant' : 'smooth' });
		}
		function say(i) { if (status && i >= 0) { status.textContent = T('Slide %s of %s').replace('%s', i + 1).replace('%s', pages()); } }
		// the timer: only one runs, and only when the slides rotate and nothing holds them
		function running() { return armed && !motion.matches && pages() > 1; }
		function holding() { return hovering || touching || userPaused || document.hidden || !!k.querySelector(':focus-visible'); }
		function sync() {
			clearTimeout(timer);
			if (pauseButton) { pauseButton.hidden = !running(); }
			if (running() && !holding()) { timer = setTimeout(rotate, seconds * 1000); }
		}
		function rotate() {
			manualScroll = false;
			var t = target(1);
			if (t >= 0) { goTo(t, t < current()); }
			sync();
		}
		// a visitor's own move restarts the timer and is announced politely
		function manual(d) {
			var t = target(d);
			if (t >= 0) { say(t); }
			if (!fade && !loop) { strip.scrollBy({ left: d * strip.clientWidth * (rtl ? -1 : 1), behavior: 'smooth' }); } else if (t >= 0) { goTo(t, false); }
			sync();
		}
		// the number of pages follows the width (several slides side by side on a desktop, one on a phone)
		function build() {
			if (!dots || dots.children.length === pages()) { return; }
			dots.textContent = '';
			for (var i = 0, n = pages(); i < n; i++) {
				var b = document.createElement('button');
				b.type = 'button';
				b.setAttribute('aria-label', T('Slide %s of %s').replace('%s', i + 1).replace('%s', n));
				b.addEventListener('click', function (to) { return function () { say(to); goTo(to, false); sync(); }; }(i));
				dots.appendChild(b);
			}
		}
		arrows.forEach(function (b) {
			b.addEventListener('click', function () { manual(parseInt(b.getAttribute('data-step'), 10)); });
		});
		strip.addEventListener('scroll', state, { passive: true });
		// a swipe or the wheel moves the slides without a click: the timer starts over and the new slide is announced once the strip rests
		strip.addEventListener('scrollend', function () { if (manualScroll) { manualScroll = false; say(current()); } });
		strip.addEventListener('wheel', function () { manualScroll = true; sync(); }, { passive: true });
		strip.addEventListener('keydown', function () { manualScroll = true; });
		strip.addEventListener('touchstart', function () { touching = true; manualScroll = true; sync(); }, { passive: true });
		['touchend', 'touchcancel'].forEach(function (name) { strip.addEventListener(name, function () { touching = false; sync(); }, { passive: true }); });
		if (fade) {
			// no native scrolling here: a horizontal swipe of a finger or pen changes the slide
			var from = null;
			strip.addEventListener('pointerdown', function (e) { from = e.pointerType === 'mouse' ? null : e.clientX; });
			strip.addEventListener('pointerup', function (e) {
				if (from !== null && Math.abs(e.clientX - from) > 40) { manual((e.clientX < from ? 1 : -1) * (rtl ? -1 : 1)); }
				from = null;
			});
			strip.addEventListener('pointercancel', function () { from = null; });
			goTo(0, false);
		}
		if (armed) {
			k.addEventListener('pointerenter', function (e) { if (e.pointerType === 'mouse') { hovering = true; sync(); } });
			k.addEventListener('pointerleave', function (e) { if (e.pointerType === 'mouse') { hovering = false; sync(); } });
			// the focus has moved when these fire: look again on the next turn
			['focusin', 'focusout'].forEach(function (name) { k.addEventListener(name, function () { setTimeout(sync, 0); }); });
			document.addEventListener('visibilitychange', sync);
			motion.addEventListener('change', sync);
			if (pauseButton) {
				pauseButton.addEventListener('click', function () {
					userPaused = !userPaused;
					pauseButton.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
					pauseButton.setAttribute('aria-label', T(userPaused ? 'Resume slideshow' : 'Pause slideshow'));
					sync();
				});
			}
		}
		k.setAttribute('data-enabled', '');
		build();
		state();
		sync();
		new ResizeObserver(function () { build(); state(); sync(); }).observe(strip);
	});
})();
