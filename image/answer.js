/* Talea - site script for visitors: the answer to a sent form, and the sticky header it has to stay clear of. It is loaded on the same pages
 * as image/web.js (Front\PageFrame); without it the page works, the answer only stays where the browser's jump puts it. */
(function () {
	'use strict';

	/* ---------- what stays at the top of the window: a sticky or fixed site header. Its height goes into --tl-sticky-top, which the page's
	   scroll-padding-top adds (image/template.css), so whatever is jumped to (the answer to a sent form, a link to a heading) lands below it,
	   however tall it is; a page without one keeps the usual distance. ---------- */
	function stuckBottom() {
		var bottom = 0;
		Array.prototype.forEach.call(document.body.children, function (part) {
			if (part.tagName === 'MAIN' || part.tagName === 'SCRIPT') { return; }
			[part].concat(Array.prototype.slice.call(part.children)).forEach(function (el) {
				var style = getComputedStyle(el);
				if (style.position !== 'sticky' && style.position !== 'fixed') { return; }
				var box = el.getBoundingClientRect();
				if (box.top <= 1 && box.bottom > bottom && box.height < innerHeight / 2) { bottom = box.bottom; } // a bar at the top, not a dialog over the page
			});
		});
		return Math.round(bottom);
	}
	function stuck() {
		var bottom = stuckBottom();
		if (bottom > 0) { document.documentElement.style.setProperty('--tl-sticky-top', bottom + 'px'); } else { document.documentElement.style.removeProperty('--tl-sticky-top'); }
		return bottom;
	}
	stuck();
	window.addEventListener('resize', stuck);

	/* ---------- the answer to a sent form (?result= with ?form= or ?booking=, ?subscription= with ?signup=: the page the send returned to,
	   also when it is reloaded) is in full view below the header, and a refusal takes the focus (its message has tabindex="-1"), so a screen
	   reader reads it and the next Tab goes on in that form. An ordinary visit moves nothing. ---------- */
	(function () {
		var query = new URLSearchParams(location.search);
		if (!(query.get('result') || query.get('subscription')) || !location.hash) { return; }
		var target = document.getElementById(decodeURIComponent(location.hash.slice(1)));
		if (!target) { return; }
		var refusal = target.querySelector('.tl-form-error[tabindex], .tl-booking-error[tabindex], .tl-newsletter-notice[tabindex]');
		var answer = refusal || target.querySelector('.tl-newsletter-notice') || target;
		function reveal() {
			var top = stuck(), box = answer.getBoundingClientRect();
			if (box.top < top || box.bottom > innerHeight) { window.scrollBy(0, box.top - top - 16); }
		}
		function settle() {
			// unless the visitor has moved on already
			if (refusal && (document.activeElement === document.body || !document.activeElement)) { refusal.focus({ preventScroll: true }); }
			reveal();
		}
		settle();
		// the browser's own jump to the anchor, or the place it restores on a reload, may come after this script, and the jump moves the focus
		// to the page: until the visitor acts, a focus that falls back to the page goes back to the refusal
		window.addEventListener('load', function () { setTimeout(settle, 0); }, { once: true });
		if (!refusal) { return; }
		function back() { setTimeout(settle, 0); }
		function acted() {
			refusal.removeEventListener('focusout', back);
			['pointerdown', 'keydown'].forEach(function (type) { document.removeEventListener(type, acted, true); });
		}
		refusal.addEventListener('focusout', back);
		['pointerdown', 'keydown'].forEach(function (type) { document.addEventListener(type, acted, true); });
	}());
}());
