/* Talea - admin: what a person typed survives an ended sign-in and a reload by another form. Loaded last (after the confirmation,
 * the re-authentication and the editors), so that a form is checked only once everything else let it through. No libraries. */

(function () {
	'use strict';

	var T = window.T || function (s) { return s; };
	var root = document.documentElement;
	var account = root.getAttribute('data-account'); // the public id of who the page was made for; absent when signed out
	var ADMIN = root.getAttribute('data-admin-url');
	var SILENCE = 15 * 60 * 1000; // after this long without an answer the server may have forgotten the sign-in
	var heard = Date.now();
	var out = false; // the sign-in was found ended (or somebody else's) and has not come back

	var tokenInput = function () { return document.querySelector('input[name="_csrf"]'); };

	/** Asks the server: 'ok' (same account, the forms carry its current token), 'signed-out', 'other' or 'unknown' (offline, error). */
	function check() {
		var options = { credentials: 'same-origin', cache: 'no-store' };
		if (window.AbortSignal && AbortSignal.timeout) { options.signal = AbortSignal.timeout(8000); }
		return fetch(ADMIN + '/token', options).then(function (r) {
			if (r.headers.get('X-Talea-Refused') === 'signed-out') { return 'signed-out'; }
			if (!r.ok) { return 'unknown'; }
			return r.json().then(function (j) {
				if (!j.csrf) { return 'unknown'; }
				if (j.user !== account) { return 'other'; } // never take another account's token
				document.querySelectorAll('input[name="_csrf"]').forEach(function (input) { input.value = j.csrf; });
				heard = Date.now();
				stopped = false;
				return 'ok';
			});
		}).catch(function () { return 'unknown'; }).then(function (state) {
			if (state === 'signed-out' || state === 'other') { out = true; heard = 0; }
			return state;
		});
	}

	if (!account) { return; }

	// the sign-in is kept alive while the admin is open
	if (document.querySelector('form[method="post"]')) {
		setInterval(function () {
			if (document.visibilityState === 'visible') { check(); }
		}, 10 * 60 * 1000);
	}

	/* ---------- typed text kept for this tab: form[data-keep-text="<record>"][data-keep-fields="<names>"] ---------- */

	var PREFIX = 'talea-text:';
	var MAX_AGE = 12 * 60 * 60 * 1000;
	var stopped = false; // signed out on purpose: nothing is kept any more
	var store = null;
	try { store = window.sessionStorage; } catch (e) { /* storage blocked: nothing is kept */ }

	var norm = function (s) { return String(s).replace(/\r\n?/g, '\n').trim(); };
	var keyOf = function (record, name) { return PREFIX + account + '|' + record + '|' + name; };
	var read = function (key) { try { return JSON.parse(store.getItem(key)); } catch (e) { return null; } };
	var write = function (key, value) { try { store.setItem(key, JSON.stringify(value)); } catch (e) { /* full or blocked */ } };
	var drop = function (key) { try { store.removeItem(key); } catch (e) { /* blocked */ } };
	var keys = function () {
		try { return Object.keys(store).filter(function (k) { return k.indexOf(PREFIX) === 0; }); } catch (e) { return []; }
	};
	var fieldsOf = function (form) {
		return (form.getAttribute('data-keep-fields') || '').split(/\s+/).map(function (name) { return form.elements.namedItem(name); })
			.filter(function (field) { return field && field.tagName === 'TEXTAREA'; });
	};

	// first of all: another account's text and old text go
	keys().forEach(function (key) {
		var entry = read(key);
		if (key.indexOf(PREFIX + account + '|') !== 0 || !entry || Date.now() - entry.t > MAX_AGE) { drop(key); }
	});
	// what the last request saved, or replaced on purpose
	(root.getAttribute('data-kept-saved') || '').split(/\s+/).filter(Boolean).forEach(function (record) {
		keys().forEach(function (key) {
			var entry = read(key);
			if (key.indexOf(keyOf(record, '')) === 0 && entry && entry.sent) { drop(key); }
		});
	});
	(root.getAttribute('data-kept-replaced') || '').split(/\s+/).filter(Boolean).forEach(function (item) {
		var cut = item.lastIndexOf(':');
		var key = keyOf(item.slice(0, cut), item.slice(cut + 1));
		drop(key);
		drop(key + '|held');
	});

	// "what did the person change", taken before any kept text is put back
	var serialize = function (form) {
		var parts = [];
		new FormData(form).forEach(function (value, name) {
			if (name !== '_csrf') { parts.push(name + '=' + (typeof value === 'string' ? value : value.name + ':' + value.size)); }
		});
		return parts.join('\u0000');
	};
	var snapshots = new WeakMap();
	Array.prototype.forEach.call(document.forms, function (form) { snapshots.set(form, serialize(form)); });

	function notice(field, className, text) {
		var box = document.createElement('p');
		box.className = 'notice ' + className;
		box.setAttribute('role', 'status');
		box.textContent = text;
		field.parentNode.insertBefore(box, field);
		return box;
	}

	var clock = function (time) { return window.taleaTime ? window.taleaTime(time, true) : new Date(time).toLocaleTimeString(); };

	function offer(field, key, entry) {
		var box = notice(field, 'kept-text', T('This text was changed in the meantime. Your unsaved version from %s is kept.').replace('%s', clock(entry.t)) + ' ');
		[[T('Restore it'), true], [T('Discard'), false]].forEach(function (choice) {
			var button = document.createElement('button');
			button.type = 'button';
			button.className = 'navigation';
			button.textContent = choice[0];
			button.addEventListener('click', function () {
				drop(key);
				box.remove();
				if (choice[1]) {
					field.value = entry.v;
					field.dispatchEvent(new Event('input', { bubbles: true }));
				}
				field.focus();
			});
			box.append(button, ' ');
		});
	}

	if (store) {
		document.querySelectorAll('form[data-keep-text]').forEach(function (form) {
			var record = form.getAttribute('data-keep-text');
			fieldsOf(form).forEach(function (field) {
				var key = keyOf(record, field.name), heldKey = key + '|held';
				var entry = read(key), server = norm(field.defaultValue);
				if (entry && norm(entry.v) === server) { drop(key); entry = null; }
				if (entry && norm(entry.from) !== server) { // somebody else wrote meanwhile: their text stays, mine is set aside
					write(heldKey, entry);
					drop(key);
					entry = null;
				}
				var held = read(heldKey);
				if (held && norm(held.v) === server) { drop(heldKey); held = null; }
				if (held) { offer(field, heldKey, held); }
				if (entry) {
					field.value = entry.v;
					notice(field, 'kept-back', T('Your unsaved text from %s is back.').replace('%s', clock(entry.t)));
					field.dispatchEvent(new Event('input', { bubbles: true })); // a form that saves itself takes it up
				}
			});
		});

		document.addEventListener('input', function (e) {
			var field = e.target, form = field.form;
			if (stopped || !form || !form.hasAttribute('data-keep-text') || fieldsOf(form).indexOf(field) === -1) { return; }
			var key = keyOf(form.getAttribute('data-keep-text'), field.name);
			if (norm(field.value) === norm(field.defaultValue)) { drop(key); return; }
			write(key, { v: field.value, from: field.defaultValue, t: Date.now() });
		});

		// a form that saved itself (image/admin.js): what went out is now the server's text
		document.addEventListener('talea:saved', function (e) {
			var form = e.target;
			if (!form.hasAttribute('data-keep-text')) { return; }
			fieldsOf(form).forEach(function (field) {
				var key = keyOf(form.getAttribute('data-keep-text'), field.name), entry = read(key), sent = e.detail.get(field.name);
				if (typeof sent !== 'string') { return; }
				field.defaultValue = sent;
				if (!entry) { return; }
				if (norm(entry.v) === norm(sent)) { drop(key); } else { entry.from = sent; write(key, entry); }
			});
		});
	}

	/* ---------- the browser copy of an unsaved news item or page: localStorage "talea-draft:<account>|<record>" (image/editor.js) ---------- */

	var DRAFTS = 'talea-draft:';
	var DRAFT_AGE = 14 * 86400000; // as long as the editor offers a copy
	var ownDrafts = DRAFTS + account + '|';
	var draftKeys = function () {
		try { return Object.keys(localStorage).filter(function (k) { return k.indexOf(DRAFTS) === 0; }); } catch (e) { return []; }
	};
	var readDraft = function (key) { try { return JSON.parse(localStorage.getItem(key)); } catch (e) { return null; } };
	var dropDraft = function (key) { try { localStorage.removeItem(key); } catch (e) { /* blocked */ } };

	// first of all: a copy that belongs to no account (written before they did) is offered to nobody, and goes; so does an old one, whoever wrote it.
	// Another account's younger copy stays: two people who take turns at one browser keep their own, and a sign-in that only ended gets its copy back
	draftKeys().forEach(function (key) {
		var entry = readDraft(key);
		if (key.indexOf('|') === -1 || !entry || !(Date.now() - entry.time <= DRAFT_AGE)) { dropDraft(key); }
	});
	// a success message confirmed the save: this account's copies of forms that were sent are no longer needed (another account's are not ours to judge)
	if (document.querySelector('.notice-ok')) {
		draftKeys().forEach(function (key) {
			var entry = readDraft(key);
			if (key.indexOf(ownDrafts) === 0 && entry && entry.submitted && Date.now() - entry.submitted < 15 * 60 * 1000) { dropDraft(key); }
		});
	}

	// signing out on purpose removes the text in every open tab of this account; a sign-in that only ended does not
	var forget = function () {
		stopped = true;
		keys().forEach(drop);
		draftKeys().forEach(function (key) { if (key.indexOf(ownDrafts) === 0) { dropDraft(key); } });
		document.dispatchEvent(new Event('talea:signed-out')); // the editor of this tab writes no copy any more
	};
	var channel = window.BroadcastChannel ? new BroadcastChannel('talea-signout') : null;
	if (channel) { channel.addEventListener('message', function (e) { if (e.data === account) { forget(); } }); }

	var markSent = function (form) {
		if (!store || !form.hasAttribute('data-keep-text')) { return; }
		fieldsOf(form).forEach(function (field) {
			var key = keyOf(form.getAttribute('data-keep-text'), field.name), entry = read(key);
			if (entry) { entry.sent = true; write(key, entry); }
		});
	};

	/* ---------- a form is sent only under the sign-in it was written in ---------- */

	var dialog = null, waiting = null; // the form that was not sent

	function say(state) {
		dialog.querySelector('p').textContent = state === 'other'
			? T('Another account is signed in now, so nothing was sent. What you wrote is still here. Sign out in the other tab, sign in with your own account and come back.')
			: T('You are signed out, so nothing was sent. What you wrote is still here. Sign in again in a new tab, then come back and save.');
	}

	function ask(state, form) {
		if (!dialog) {
			dialog = document.createElement('dialog');
			dialog.className = 'confirmation account-check';
			dialog.setAttribute('role', 'alertdialog');
			dialog.setAttribute('aria-labelledby', 'account-check-text');
			dialog.innerHTML = '<p id="account-check-text"></p><div><a class="btn" target="_blank" rel="noopener"></a> <button type="button" class="navigation" data-back></button></div>';
			dialog.querySelector('a').href = ADMIN;
			dialog.querySelector('a').textContent = T('Sign in in a new tab');
			dialog.querySelector('[data-back]').textContent = T('Back to the form');
			dialog.querySelector('[data-back]').addEventListener('click', function () { dialog.close(); });
			document.body.appendChild(dialog);
		}
		waiting = form;
		say(state);
		if (!dialog.open) { dialog.showModal(); }
	}

	// the person returns to the tab: signed in again? Nothing is sent by itself.
	var looking = false;
	function comeBack() {
		if (!out || looking || document.visibilityState !== 'visible') { return; }
		looking = true;
		check().then(function (state) {
			looking = false;
			if (state === 'other' && dialog && dialog.open) { say(state); }
			if (state !== 'ok') { return; }
			out = false;
			if (dialog && dialog.open) {
				dialog.close();
				var box = document.createElement('p');
				box.className = 'notice account-back';
				box.setAttribute('role', 'status');
				box.textContent = T('You are signed in again. Nothing has been sent yet – save when you are ready.');
				var place = waiting && waiting.offsetParent ? waiting : document.querySelector('main').firstElementChild;
				place.parentNode.insertBefore(box, place);
				box.scrollIntoView({ block: 'center' }); // not under the sticky page heading
			}
			document.dispatchEvent(new Event('talea:signed-in'));
		});
	}
	window.addEventListener('focus', comeBack);
	document.addEventListener('visibilitychange', comeBack);

	document.addEventListener('submit', function (e) {
		var form = e.target, button = e.submitter;
		if (e.defaultPrevented) { return; } // a confirmation or another script has the form first
		var method = (button && button.getAttribute('formmethod')) || form.getAttribute('method') || '';
		if (method.toLowerCase() !== 'post' || !form.elements.namedItem('_csrf')) { return; }
		var action = (button && button.getAttribute('formaction')) || form.getAttribute('action') || '';
		if (/\/logout(\?|$)|action=logout/.test(action)) {
			forget();
			if (channel) { channel.postMessage(account); }
			return;
		}
		if (form.taleaPassed) { markSent(form); return; }
		if (form.taleaChecking) { e.preventDefault(); return; }
		var changed = form.hasAttribute('data-unsaved-changed') || !snapshots.has(form) || snapshots.get(form) !== serialize(form);
		if (!changed && Date.now() - heard < SILENCE) { markSent(form); return; }
		e.preventDefault();
		form.taleaChecking = true;
		check().then(function (state) {
			form.taleaChecking = false;
			if (state === 'signed-out' || state === 'other') { ask(state, form); return; }
			// submitted for real, with the pressed button; the confirmation has been answered already
			var confirmed = form.confirmed;
			form.taleaPassed = form.confirmed = true;
			try { form.requestSubmit(button || undefined); } finally {
				form.taleaPassed = false;
				form.confirmed = confirmed;
			}
		});
	});

	/** A script's POST: refused for the token or the sign-in, it goes once more with the current token of the same account. */
	window.taleaPost = function (url, data) {
		var send = function () { return fetch(url, { method: 'POST', body: data, credentials: 'same-origin' }); };
		return send().then(function (r) {
			if (!r.headers.get('X-Talea-Refused')) { return r; }
			return check().then(function (state) {
				if (state !== 'ok') { throw { account: state }; }
				data.set('_csrf', tokenInput().value);
				return send();
			});
		});
	};
})();
