/* Talea – the bot protection of visitors' forms in the browser (Core\Antispam, Core\Captcha): the CAPTCHA widget of a form (Turnstile,
 * hCaptcha) and what comes back after a refused send. Front\Seo::head() adds this file; Front\PageFrame keeps it only on a page with a signed
 * form or a widget. Without the script a form still sends, and the server decides as before. */
(function () {
	'use strict';

	/* texts: English in the code, the translation in the data-texts attribute of this <script> tag (Front\Seo::CAPTCHA_SCRIPT_TEXTS) */
	var texts = {};
	var tag = document.currentScript;
	try {
		texts = JSON.parse((tag && tag.getAttribute('data-texts')) || '{}') || {};
	} catch (e) { texts = {}; }
	/* the providers' script addresses are named here. A local test site
	   puts a stand-in on this very <script> tag (Front\Seo, TALEA_CAPTCHA_SCRIPT); a real site never has it. */
	var SCRIPTS = { turnstile: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit', hcaptcha: 'https://js.hcaptcha.com/1/api.js?render=explicit' };
	var standIn = (tag && tag.getAttribute('data-captcha-script')) || '';
	function T(text) { return typeof texts[text] === 'string' && texts[text] !== '' ? texts[text] : text; }

	/* ---------- CAPTCHA widgets (Turnstile, hCaptcha; Core\Captcha::widget): the provider's script loads once, when a form with a widget
	   comes near the screen or gets focus (a form in a closed popup or tab waits until it is shown); each form renders its own widget and
	   keeps its own token and status. A send before the token is there is held: the button says it is busy (aria-disabled, so the focus
	   stays), the status says the check runs, further presses send nothing, and the token sends the form once by itself. No token in
	   CHECK_TIMEOUT, or the script cannot load: a message with the next step, the button works again and nothing typed is touched. A token
	   that ran out is renewed before the send. When the widget asks the visitor (a box to tick, a puzzle), the status says so and the
	   time limit waits. The server checks the token either way: this only spares the visitor a refused send.
	   image/reservation.js, which sends by fetch, asks window.taleaCaptcha.ready(form) first and .used(form) after its request. ---------- */
	(function () {
		var boxes = Array.prototype.slice.call(document.querySelectorAll('[data-captcha]'));
		if (!boxes.length) { return; }
		var CHECK_TIMEOUT = 20000;
		// a token holds 300 s at Turnstile and 120 s at hCaptcha; one older than this is renewed before it is sent
		var TOKEN_LIFETIME = { turnstile: 280000, hcaptcha: 100000 };
		var scripts = {}; // provider => 'loading' | 'ready' | 'failed'
		var queue = {}; // provider => forms waiting for the script
		var forms = [];

		function api(c) { return window[c.provider]; }
		// the live region is in the form from the start, empty (it takes no room then, image/web.css): a screen reader announces the text put into it later
		function addStatus(c) {
			c.status = document.createElement('p');
			c.status.className = 'tl-captcha-status';
			c.status.setAttribute('aria-live', 'polite');
			var anchor = c.button ? c.button.parentElement : c.box;
			(anchor && anchor !== c.form ? anchor : c.box).after(c.status);
		}
		function setStatus(c, text, error) {
			c.status.textContent = text;
			c.status.classList.toggle('tl-captcha-status--error', !!error);
			if (error) { c.status.setAttribute('role', 'alert'); } else { c.status.removeAttribute('role'); }
		}
		function busy(c, on) {
			if (!c.button) { return; }
			if (on) { c.button.setAttribute('aria-disabled', 'true'); c.button.setAttribute('aria-busy', 'true'); } else { c.button.removeAttribute('aria-disabled'); c.button.removeAttribute('aria-busy'); }
		}
		// the provider's field (or our own when it made none) carries the current token, never an older one
		function sync(c) {
			var fields = c.form.querySelectorAll('[name="' + CSS.escape(c.field) + '"]');
			if (!fields.length && c.token) {
				var own = document.createElement('input');
				own.type = 'hidden'; own.name = c.field;
				c.box.appendChild(own);
				fields = [own];
			}
			Array.prototype.forEach.call(fields, function (f) { f.value = c.token; });
		}
		function fresh(c) {
			var a = api(c);
			return c.token !== '' && Date.now() - c.issued < TOKEN_LIFETIME[c.provider] && !(c.widget !== null && a && typeof a.isExpired === 'function' && a.isExpired(c.widget));
		}
		function renew(c) {
			c.token = '';
			sync(c);
			var a = api(c);
			if (c.widget !== null && a && a.reset) { try { a.reset(c.widget); } catch (e) { /* the widget is gone: it is rendered again below */ c.widget = null; } }
			if (c.widget === null) { load(c); }
		}
		function startTimer(c) {
			clearTimeout(c.timer);
			c.timer = setTimeout(function () { fail(c, 'timeout'); }, CHECK_TIMEOUT);
		}
		function waitText(c) {
			return c.asking ? T('Please complete the spam check above. The form is sent as soon as it is done.') : T('Checking… The form is sent as soon as the spam check is done.');
		}
		function fail(c, why) {
			clearTimeout(c.timer);
			if (c.state !== 'pending') { return; }
			c.state = 'idle';
			busy(c, false);
			setStatus(c, why === 'script'
				? T('The spam check could not be loaded – perhaps a browser extension or a network filter blocks it. Allow it or try another connection, then press the button again. Your entries are kept.')
				: T('The spam check did not answer. Please check your connection and press the button again. Your entries are kept.'), true);
			if (c.resolve) { c.resolve(false); c.resolve = null; }
			if (why !== 'script') { renew(c); } // the next press starts a new check
		}
		function proceed(c) {
			clearTimeout(c.timer);
			c.state = 'idle';
			busy(c, false);
			setStatus(c, '');
			sync(c);
			if (c.resolve) { var resolve = c.resolve; c.resolve = null; resolve(true); return; }
			var submitter = c.submitter && c.submitter.form === c.form ? c.submitter : null;
			if (c.form.requestSubmit) { c.form.requestSubmit(submitter); } else { c.form.submit(); }
		}
		function hold(c, submitter, resolve) {
			c.submitter = submitter || null;
			if (submitter) { c.button = submitter; }
			c.resolve = resolve || null;
			c.state = 'pending';
			busy(c, true);
			// "Checking…" until the widget really asks the visitor (Turnstile before-interactive, hCaptcha open-callback), which also stops the time
			// limit: a puzzle the visitor solves has none. The limit starts first, so a widget that asks at once stops it.
			setStatus(c, waitText(c));
			// the status stands below the button: when that was at the bottom edge of the window it comes into view (the focus stays)
			c.status.scrollIntoView({ block: 'nearest' });
			if (!c.asking) { startTimer(c); }
			if (c.token !== '') { renew(c); } else { load(c); }
			if (c.provider === 'hcaptcha' && c.widget !== null && api(c) && api(c).execute) { try { api(c).execute(c.widget); } catch (e) { /* the widget shows its own box */ } }
		}

		function render(c) {
			var a = api(c);
			if (c.widget !== null || !a || !a.render) { return; }
			var params = {
				sitekey: c.box.getAttribute('data-sitekey'),
				callback: function (token) {
					c.token = String(token || ''); c.issued = Date.now(); c.asking = false;
					sync(c);
					if (c.state === 'pending' && c.token !== '') { proceed(c); }
				},
				'expired-callback': function () { renew(c); }, // a new token at once (Turnstile) or with the next tick (hCaptcha); the old one is never sent
				'timeout-callback': function () { renew(c); },
				'error-callback': function () { c.token = ''; sync(c); if (c.state === 'pending') { fail(c, 'timeout'); } return true; } // true: handled, no error in the console
			};
			if (c.provider === 'turnstile') {
				params['before-interactive-callback'] = function () { c.asking = true; if (c.state === 'pending') { clearTimeout(c.timer); setStatus(c, waitText(c)); c.box.scrollIntoView({ block: 'nearest' }); } };
				params['after-interactive-callback'] = function () { c.asking = false; if (c.state === 'pending' && c.token === '') { setStatus(c, waitText(c)); startTimer(c); } };
			} else {
				params['open-callback'] = function () { c.asking = true; if (c.state === 'pending') { clearTimeout(c.timer); setStatus(c, waitText(c)); } }; // the visitor solves it: no time limit
				params['close-callback'] = params['chalexpired-callback'] = function () { c.asking = false; if (c.state === 'pending' && c.token === '') { fail(c, 'timeout'); } };
			}
			try { c.widget = a.render(c.box, params); } catch (e) { c.widget = null; }
			if (c.widget === undefined) { c.widget = null; }
		}
		function settle(provider) {
			var waiting = queue[provider] || [];
			queue[provider] = [];
			waiting.forEach(function (c) {
				if (scripts[provider] !== 'ready') { fail(c, 'script'); return; }
				render(c);
				if (c.state === 'pending' && c.provider === 'hcaptcha' && c.widget !== null && api(c).execute) {
					try { api(c).execute(c.widget); } catch (e) { /* the widget shows its own box (its open-callback says so) */ }
				}
			});
		}
		// the provider's script, once for the page; a failed one is tried again with the next press
		function load(c) {
			var provider = c.provider;
			if (scripts[provider] === 'ready') { render(c); return; }
			queue[provider] = queue[provider] || [];
			if (queue[provider].indexOf(c) === -1) { queue[provider].push(c); }
			if (scripts[provider] === 'loading') { return; }
			scripts[provider] = 'loading';
			var ready = 'taleaCaptchaReady_' + provider;
			window[ready] = function () { scripts[provider] = 'ready'; settle(provider); };
			var tag = document.createElement('script');
			var src = standIn || SCRIPTS[provider];
			tag.src = src + (src.indexOf('?') === -1 ? '?' : '&') + 'onload=' + ready;
			tag.async = true;
			tag.onload = function () { if (scripts[provider] === 'loading' && window[provider]) { window[ready](); } };
			tag.onerror = function () { scripts[provider] = 'failed'; tag.remove(); settle(provider); };
			document.head.appendChild(tag);
		}

		boxes.forEach(function (box) {
			var form = box.closest('form');
			if (!form) { return; }
			var c = { form: form, box: box, provider: box.getAttribute('data-captcha'), field: box.getAttribute('data-field') || '', widget: null, token: '', issued: 0, state: 'idle',
				submitter: null, resolve: null, timer: 0, asking: false, status: null, // the button that sends, not one that only asks for free times again (formnovalidate, GET)
				button: form.querySelector('button[type=submit]:not([formnovalidate]):not([formmethod="get"]), input[type=submit], button:not([type])') };
			if (!TOKEN_LIFETIME[c.provider] || !SCRIPTS[c.provider]) { return; } // another value loads nothing
			addStatus(c);
			forms.push(c);
			form.addEventListener('focusin', function () { load(c); });
			if ('IntersectionObserver' in window) {
				var seen = new IntersectionObserver(function (records) {
					if (records.some(function (r) { return r.isIntersecting; })) { seen.disconnect(); load(c); }
				}, { rootMargin: '400px 0px' });
				seen.observe(box);
			} else { load(c); }
		});
		function controller(form) { return forms.filter(function (c) { return c.form === form; })[0] || null; }

		// the last word on a send: listeners of the form itself ran before (the bot protection's wait in image/forms.js, a missing time of
		// a booking, a send by fetch) and a send they held is theirs; "Save draft" needs no token (Front\Forms keeps it unchecked)
		document.addEventListener('submit', function (e) {
			var c = controller(e.target);
			if (!c || e.defaultPrevented || (e.submitter && e.submitter.name === 'save_draft')) { return; }
			if (c.state === 'pending' || c.state === 'sending') {
				e.preventDefault(); // a press while it waits or sends sends nothing more
				if (c.state === 'pending' && e.submitter) { c.submitter = e.submitter; }
				return;
			}
			if (fresh(c)) {
				sync(c);
				c.state = 'sending';
				// a token goes once: if the page stays (the send was stopped later, or the browser could not reach the site), a new one
				setTimeout(function () { if (e.defaultPrevented && c.state === 'sending') { c.state = 'idle'; } }, 0);
				clearTimeout(c.sent);
				c.sent = setTimeout(function () { if (c.state === 'sending') { c.state = 'idle'; renew(c); } }, 15000);
				return;
			}
			e.preventDefault();
			hold(c, e.submitter);
		});
		// back to the page from the browser's history: the token there was used
		window.addEventListener('pageshow', function (e) {
			if (!e.persisted) { return; }
			forms.forEach(function (c) { clearTimeout(c.sent); c.state = 'idle'; busy(c, false); setStatus(c, ''); if (c.token !== '') { renew(c); } });
		});

		window.taleaCaptcha = {
			// resolves true once the form has a fresh token (at once when it has one or no widget), false when the check failed or a send already waits
			ready: function (form) {
				var c = controller(form);
				if (!c) { return Promise.resolve(true); }
				if (c.state === 'pending') { return Promise.resolve(false); }
				if (fresh(c)) { sync(c); return Promise.resolve(true); }
				return new Promise(function (resolve) { hold(c, null, resolve); });
			},
			// after a send by fetch: the token was used, the next send needs a new one
			used: function (form) { var c = controller(form); if (c) { renew(c); } }
		};
	}());

	/* ---------- a sign-up sent within the shortest time the bot protection allows (Core\Antispam, data-wait) would be refused as too fast:
	   it waits for the rest of that time and then goes once by itself, as the builder forms do in image/forms.js (which is not on a page
	   with only a sign-up). The button says it is busy (aria-disabled, so the focus stays); further presses meanwhile send nothing. ---------- */
	Array.prototype.forEach.call(document.querySelectorAll('form.tl-newsletter'), function (form) {
		var wait = form.querySelector('input[data-wait]'), held = false;
		if (!wait) { return; }
		form.addEventListener('submit', function (e) {
			if (held) { e.preventDefault(); return; }
			// counted from the server's first response (the page was drawn before it), as in image/forms.js
			var navigation = performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null;
			var remaining = parseInt(wait.getAttribute('data-wait'), 10) * 1000 + 250 - (performance.now() - (navigation ? navigation.responseStart : 0));
			if (!(remaining > 0)) { return; }
			e.preventDefault();
			held = true;
			var submitter = e.submitter && e.submitter.form === form ? e.submitter : null, button = submitter || form.querySelector('[type=submit]');
			if (button) { button.setAttribute('aria-disabled', 'true'); button.setAttribute('aria-busy', 'true'); }
			setTimeout(function () {
				held = false;
				if (button) { button.removeAttribute('aria-disabled'); button.removeAttribute('aria-busy'); }
				// requestSubmit: the send passes the submit listeners again (the CAPTCHA's token above, the copy below)
				if (form.requestSubmit) { form.requestSubmit(submitter); } else { form.submit(); }
			}, remaining);
		});
	});

	/* ---------- a send the server refused for its bot protection (a check that failed, a form that ran out, too fast, too many) comes back
	   as a new page: what the visitor typed, ticked and chose is put back once into that very form – typed text into fields that are still
	   empty, the consent too (it was given for this send, which never arrived); a booking chooses its service and person again and asks
	   image/web.js for its day and time, which says so when the time was taken meanwhile. A browser cannot put a file back: the file field
	   says to choose it again. The copy is written on every send into this tab's sessionStorage (tl-refused-<form>) with its time, a new send
	   replaces it. It stays only while the address still shows the refusal of its own form and for at most KEPT, so a reload (which the
	   message asks for) puts the same back again: this script removes every other copy when it starts (any other page, another form's
	   refusal, an older one), image/web.js every copy on a page that reports a successful send (data-sent, ?sent=). Two forms of one page with the same key (the same form twice, two sign-ups with one
	   anchor) keep no copy, so nothing ever lands in the other one. image/forms.js keeps the answers of a builder form as before. ---------- */
	(function () {
		var REFUSED = ['captcha', 'verification', 'too_fast', 'limit', 'expired'], PREFIX = 'tl-refused-', KEPT = 10 * 60 * 1000;
		var query = new URLSearchParams(location.search);
		function baseKey(form) {
			if (form.hasAttribute('data-form')) { return 'form:' + form.getAttribute('data-form'); }
			if (form.hasAttribute('data-booking')) { return 'booking:' + form.getAttribute('data-booking'); }
			var anchor = form.classList.contains('tl-newsletter') ? form.querySelector('input[name="anchor"]') : null;
			return anchor && anchor.value ? 'newsletter:' + anchor.value : '';
		}
		var keys = new Map(), count = {};
		Array.prototype.forEach.call(document.querySelectorAll('form'), function (f) { var k = baseKey(f); if (k) { keys.set(f, k); count[k] = (count[k] || 0) + 1; } });
		function keyOf(form) { var k = keys.get(form) || ''; return k && count[k] === 1 ? k : ''; }
		function refused(key) {
			var kind = key.split(':')[0], id = key.slice(kind.length + 1);
			// a sign-up comes back naming its own anchor (Front\Endpoints, signup): only that one form was sent; a wrong address comes back to be corrected
			if (kind === 'newsletter') { return REFUSED.concat('error').indexOf(query.get('subscription') || '') !== -1 && query.get('signup') === id; }
			return query.get(kind) === id && REFUSED.indexOf(query.get('result') || '') !== -1;
		}
		function typed(el) { return el.name && !el.disabled && /^(text|email|tel|number|date|url|textarea|select-one)$/.test(el.type); }
		var stored = {};
		try {
			Object.keys(sessionStorage).forEach(function (k) {
				if (k.indexOf(PREFIX) !== 0) { return; }
				var key = k.slice(PREFIX.length);
				try { stored[key] = JSON.parse(sessionStorage.getItem(k) || 'null'); } catch (e) { /* a broken copy is dropped */ }
				// kept for a reload of this very refusal, of one form here only
				var age = stored[key] ? Date.now() - (+stored[key].at || 0) : KEPT;
				if (!(age >= 0 && age < KEPT)) { stored[key] = null; }
				if (!stored[key] || count[key] !== 1 || !refused(key)) { sessionStorage.removeItem(k); }
			});
		} catch (e) { stored = {}; }
		keys.forEach(function (base, form) {
			var key = keyOf(form), copy = key ? stored[key] : null;
			if (!copy || !refused(key)) { return; }
			var chosen = [];
			Array.prototype.forEach.call(form.elements, function (el) {
				var i = copy.order.indexOf(el.name), picked = (copy.ticked || []).indexOf(el.name + '=' + el.value) !== -1;
				if (el.type === 'checkbox' && picked) { el.checked = true; }
				if (el.type === 'radio' && picked && !el.disabled) { el.checked = true; chosen.push(el); }
				if (el.type === 'file' && (copy.files || []).indexOf(el.name) !== -1 && !el.parentNode.querySelector('.tl-file-again')) {
					var note = document.createElement('small');
					note.className = 'tl-file-again';
					note.id = (el.id || el.name) + '-again';
					note.textContent = T('Please choose the file again.');
					el.after(note);
					el.setAttribute('aria-describedby', ((el.getAttribute('aria-describedby') || '') + ' ' + note.id).trim());
				}
				if (i !== -1 && typed(el) && el.type !== 'select-one' && el.value === '') { el.value = copy.values[i]; }
			});
			// the scripts of the form follow a choice made here as if the visitor had made it (the booking's people and calendar, the rules of a form)
			chosen.forEach(function (el) { el.dispatchEvent(new Event('change', { bubbles: true })); });
			var slot = copy.order.indexOf('slot');
			if (base.indexOf('booking:') === 0 && slot !== -1) { form.dispatchEvent(new CustomEvent('talea:booking-slot', { detail: copy.values[slot] })); }
		});
		document.addEventListener('submit', function (e) {
			var form = e.target, key = keyOf(form);
			if (!key) { return; }
			var copy = { at: Date.now(), order: [], values: [], ticked: [], files: [] };
			Array.prototype.forEach.call(form.elements, function (el) {
				if ((el.type === 'checkbox' || el.type === 'radio') && el.checked && el.name) { copy.ticked.push(el.name + '=' + el.value); }
				if (el.type === 'file' && el.files && el.files.length) { copy.files.push(el.name); }
				if (typed(el) && el.value !== '' && copy.order.indexOf(el.name) === -1) { copy.order.push(el.name); copy.values.push(el.value); }
			});
			try { sessionStorage.setItem(PREFIX + key, JSON.stringify(copy)); } catch (error) { /* private mode: nothing to put back */ }
		});
	}());
})();
