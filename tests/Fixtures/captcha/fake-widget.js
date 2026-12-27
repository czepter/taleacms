/* A stand-in for the Turnstile and hCaptcha scripts in the browser tests and the local test site: the same small API (render, reset,
 * getResponse, isExpired, execute, remove; implicit rendering of .cf-turnstile / .h-captcha; the onload and render=explicit parameters),
 * and a token whose timing the test chooses. Whoever serves the file puts its settings in front of it:
 *   window.TL_FAKE_CAPTCHA = { provider: 'turnstile'|'hcaptcha', mode: 'instant'|'late'|'never'|'expire'|'interactive'|'error', delay: ms, expireAfter: ms, forged: bool }
 * Tokens are 'tok-<ms>' (the fake verification accepts them), in 'expire' mode 'short-<ms>-<expireAfter>' (accepted until it expired, plus a second),
 * with forged: true 'forged-<ms>' (always refused). */
(function () {
	'use strict';
	var config = window.TL_FAKE_CAPTCHA || {};
	var provider = config.provider === 'hcaptcha' ? 'hcaptcha' : 'turnstile';
	var mode = config.mode || 'instant';
	var field = provider === 'hcaptcha' ? 'h-captcha-response' : 'cf-turnstile-response';
	var src = (document.currentScript && document.currentScript.src) || '';
	var query = new URLSearchParams(src.indexOf('?') === -1 ? '' : src.slice(src.indexOf('?') + 1));
	var widgets = {}, next = 0;
	window.tlFakeCaptchaLog = window.tlFakeCaptchaLog || [];

	function call(fn, arg) {
		if (typeof fn === 'string') { fn = window[fn]; }
		if (typeof fn === 'function') { fn(arg); }
	}
	function issue(w) {
		if (w.removed) { return; }
		w.token = config.forged ? 'forged-' + Date.now() : mode === 'expire' ? 'short-' + Date.now() + '-' + (config.expireAfter || 3000) : 'tok-' + Date.now();
		w.expired = false;
		w.input.value = w.token;
		w.box.firstChild.textContent = 'Fake check: passed';
		window.tlFakeCaptchaLog.push('token ' + w.id);
		call(w.params.callback, w.token);
		if (mode === 'expire') {
			w.timer2 = setTimeout(function () {
				// the token stays in the field, as a real widget whose refresh is manual leaves it: only isExpired() and the callback tell
				w.expired = true;
				w.box.firstChild.textContent = 'Fake check: expired';
				window.tlFakeCaptchaLog.push('expired ' + w.id);
				call(w.params['expired-callback']);
			}, config.expireAfter || 3000);
		}
	}
	function start(w) {
		clearTimeout(w.timer); clearTimeout(w.timer2);
		if (mode === 'never') { return; }
		if (mode === 'error') { w.timer = setTimeout(function () { call(w.params['error-callback'], '300030'); }, 300); return; }
		if (mode === 'interactive') {
			// the widget asks the visitor: Turnstile says so before it shows its box, hCaptcha when its challenge opens
			call(w.params[provider === 'hcaptcha' ? 'open-callback' : 'before-interactive-callback']);
			w.box.lastChild.hidden = false;
			return;
		}
		w.timer = setTimeout(function () { issue(w); }, mode === 'late' ? (config.delay || 6000) : 200);
	}
	function render(container, params) {
		var el = typeof container === 'string' ? document.querySelector(container) : container;
		params = params || {};
		var id = 'fake-' + (next++);
		var box = document.createElement('div');
		box.className = 'tl-fake-captcha';
		box.style.cssText = 'display:inline-flex;gap:.5em;align-items:center;padding:.5em .75em;border:1px solid #999;border-radius:4px;font:14px sans-serif;background:#f6f6f6;color:#222';
		box.innerHTML = '<span>Fake check: waiting</span><button type="button" hidden>I am human</button>';
		var input = document.createElement('input');
		input.type = 'hidden';
		input.name = field;
		el.appendChild(box);
		el.appendChild(input);
		var w = { id: id, el: el, box: box, input: input, params: params, token: '', expired: false };
		widgets[id] = w;
		box.lastChild.addEventListener('click', function () {
			box.lastChild.hidden = true;
			if (provider === 'turnstile') { call(params['after-interactive-callback']); }
			issue(w);
		});
		window.tlFakeCaptchaLog.push('render ' + id);
		if (provider === 'turnstile' || params.size !== 'invisible') { start(w); }
		return id;
	}
	function find(id) { return widgets[id === undefined ? Object.keys(widgets)[0] : id]; }
	var api = {
		render: render,
		reset: function (id) {
			var w = find(id);
			if (!w) { return; }
			w.token = ''; w.expired = false; w.input.value = '';
			w.box.firstChild.textContent = 'Fake check: waiting';
			window.tlFakeCaptchaLog.push('reset ' + w.id);
			start(w);
		},
		getResponse: function (id) { var w = find(id); return w ? w.token : ''; },
		isExpired: function (id) { var w = find(id); return !!(w && w.expired); },
		execute: function (id) { var w = find(id); if (w && !w.token) { start(w); } },
		remove: function (id) { var w = find(id); if (w) { w.removed = true; w.box.remove(); w.input.remove(); delete widgets[w.id]; } },
		ready: function (fn) { fn(); }
	};
	window[provider] = api;
	if (query.get('render') !== 'explicit') {
		document.querySelectorAll(provider === 'hcaptcha' ? '.h-captcha' : '.cf-turnstile').forEach(function (el) {
			render(el, { sitekey: el.getAttribute('data-sitekey'), callback: el.getAttribute('data-callback') || undefined });
		});
	}
	if (query.get('onload')) { call(query.get('onload')); }
})();
