/* Talea – table reservation (Builder\Elements\Reservation): the free times follow the party and the day while the guest changes them
 * (/_reservation/days and /_reservation/times), the form is sent without leaving the page (POST /_reservation, JSON) and its answers – a table
 * that was taken a moment ago, a field that is wrong, a connection that is gone – are shown where the guest is looking, in a live region and tied to
 * the field. Front\Seo::head() adds this file; Front\PageFrame keeps it only on a page with the form (data-reservation). Without the script the
 * server-rendered form works on its own (the button "Show free times" asks the server again). Every sentence about the day and the table comes from
 * the server in the language of the page; the few texts here are in the data-texts attribute of this <script> tag (Front\Seo::RESERVATION_SCRIPT_TEXTS). */
(function () {
	'use strict';

	var forms = document.querySelectorAll('form[data-reservation]');
	if (!forms.length) { return; }
	var texts = {};
	try { texts = JSON.parse((document.currentScript && document.currentScript.getAttribute('data-texts')) || '{}') || {}; } catch (e) { texts = {}; }
	function T(text) { return typeof texts[text] === 'string' && texts[text] !== '' ? texts[text] : text; }
	var lang = document.documentElement.lang ? document.documentElement.lang + (document.documentElement.dir === 'rtl' ? '-u-nu-latn' : '') : undefined;
	var uid = 0;

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) { node.className = className; }
		if (text) { node.textContent = text; }
		return node;
	}
	function getJson(url, params) {
		var query = Object.keys(params).map(function (k) { return k + '=' + encodeURIComponent(params[k]); }).join('&');
		return fetch(url + '?' + query, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); });
	}

	forms.forEach(function (form) {
		var party = form.querySelector('input[name="party_size"]'), minus = form.querySelector('.tl-reservation-minus'), plus = form.querySelector('.tl-reservation-plus');
		var timesBox = form.querySelector('.tl-reservation-times'), summary = form.querySelector('.tl-reservation-summary'), live = form.querySelector('.tl-reservation-live');
		var submit = form.querySelector('button[type="submit"][data-book]'), requestHint = form.querySelector('.tl-reservation-request'), refresh = form.querySelector('.tl-reservation-refresh');
		var dateInput = form.querySelector('input[name="day_other"]'), otherDay = form.querySelector('input[name="day"][value="other"]');
		if (!party || !timesBox || !summary || !live || !submit) { return; }
		var requestFrom = parseInt(form.getAttribute('data-request-from') || '', 10) || 0;
		var requests = 0, timer = 0, busy = false, offline = null, suggested = [];
		form.noValidate = true; // the messages below take the place of the browser's bubbles (they are announced and tied to the field)
		if (refresh) { refresh.hidden = true; }
		if (minus) { minus.hidden = false; }
		if (plus) { plus.hidden = false; }

		function area() { return form.getAttribute('data-area') || ''; }
		function partySize() { return Math.max(parseInt(party.min, 10) || 1, Math.min(parseInt(party.max, 10) || 99, parseInt(party.value, 10) || 1)); }
		function day() {
			var checked = form.querySelector('input[name="day"]:checked');
			return !checked ? '' : checked.value === 'other' ? (dateInput ? dateInput.value : '') : checked.value;
		}
		function chosenTime() { var t = form.querySelector('input[name="time"]:checked'); return t ? t.value : ''; }
		function say(text) { live.textContent = ''; window.setTimeout(function () { live.textContent = text; }, 30); }
		function dayText(value) {
			var chip = form.querySelector('input[name="day"][value="' + value + '"]');
			if (chip && chip.nextElementSibling) { return chip.nextElementSibling.textContent; }
			var d = new Date(value + 'T12:00:00');
			return new Intl.DateTimeFormat(lang, { weekday: 'short' }).format(d) + ', ' + d.getDate() + '.' + (d.getMonth() + 1) + '.';
		}
		function people(n) { return n === 1 ? T('1 person') : T('%d people').replace('%d', String(n)); }
		function updateSummary() {
			var parts = [], d = day(), t = chosenTime();
			if (d) { parts.push(dayText(d)); }
			if (t) { parts.push(t); }
			parts.push(people(partySize()));
			summary.textContent = parts.join(' · ');
		}
		function updateRequest() {
			var needs = requestFrom > 0 && partySize() >= requestFrom;
			if (requestHint) { requestHint.hidden = !needs; }
			submit.textContent = submit.getAttribute(needs ? 'data-request' : 'data-book') || submit.textContent;
		}

		/* ---------- errors: in a live region and tied to the field ---------- */
		function errorSpan(field) { return form.querySelector('[id$="-' + field + '-error"]'); }
		function clearErrors() {
			form.querySelectorAll('.tl-reservation-error').forEach(function (n) { if (n.tagName === 'SPAN') { n.hidden = true; n.textContent = ''; n.removeAttribute('role'); } else { n.remove(); } });
			form.querySelectorAll('[aria-invalid]').forEach(function (n) { n.removeAttribute('aria-invalid'); });
		}
		function fieldError(field, text) {
			var span = errorSpan(field), input = form.elements[field === 'party_size' ? 'party_size' : field];
			if (!span) { return formError(text); }
			span.textContent = text; span.hidden = false; span.setAttribute('role', 'alert');
			if (input && input.setAttribute) { input.setAttribute('aria-invalid', 'true'); input.focus(); }
		}
		function formError(text) {
			var box = form.querySelector(':scope > .tl-reservation-error');
			if (!box) { box = el('p', 'tl-reservation-error'); box.setAttribute('role', 'alert'); box.tabIndex = -1; form.insertBefore(box, form.firstChild); }
			box.textContent = text;
			// it stands above the button that was pressed: it takes the focus and comes into view, clear of a sticky header at the top
			box.focus({ preventScroll: true });
			box.scrollIntoView({ block: 'center' });
		}

		function saveError() { // the send failed (network, 500): the entries stay, the button sends them again
			formError(T('That did not work. Your entries are still there. Please try again.'));
			var box = form.querySelector(':scope > .tl-reservation-error');
			var retry = el('button', 'tl-button', T('Try again'));
			retry.type = 'button';
			retry.addEventListener('click', function () { form.requestSubmit(); });
			box.appendChild(document.createTextNode(' '));
			box.appendChild(retry);
		}

		/* ---------- the days: closed ones are disabled and say so ---------- */
		function loadDays() {
			getJson(form.getAttribute('data-days-url'), { area: area(), party: partySize() }).then(function (data) {
				var labels = data.labels || {};
				form.querySelectorAll('input[name="day"]').forEach(function (radio) {
					var state = data.days && data.days[radio.value];
					if (!state) { return; }
					var chip = radio.parentNode, small = chip.querySelector('small');
					if (small) { small.remove(); }
					radio.disabled = state === 'closed';
					if (state === 'closed' || state === 'full') { chip.appendChild(el('small', '', labels[state] || state)); }
				});
			}).catch(function () { /* the chips stay as the server wrote them */ });
		}

		/* ---------- the times ---------- */
		function skeleton() {
			timesBox.setAttribute('aria-busy', 'true');
			timesBox.textContent = '';
			var row = el('div', 'tl-reservation-chips'), label = el('span', '', T('Loading the free times…'));
			label.style.cssText = 'position:absolute;inline-size:1px;block-size:1px;overflow:hidden;clip-path:inset(50%)';
			for (var i = 0; i < 4; i++) { row.appendChild(el('span', 'tl-reservation-skeleton')); }
			timesBox.appendChild(label); timesBox.appendChild(row);
		}
		function chip(t, data) {
			var label = el('label', 'tl-reservation-chip'), input = el('input'), full = t.state === 'full';
			input.type = 'radio'; input.name = 'time'; input.value = t.time;
			if (full) { input.disabled = true; input.setAttribute('aria-label', t.name); label.title = t.title || ''; }
			if (suggested.indexOf(t.time) !== -1) { label.classList.add('tl-reservation-suggested'); }
			label.appendChild(input); label.appendChild(el('span', '', t.time));
			if (full) { label.appendChild(el('small', '', data.full_label || T('full'))); }
			return label;
		}
		function renderTimes(data, previous) {
			timesBox.removeAttribute('aria-busy');
			timesBox.textContent = '';
			var groups = {}, order = ['morning', 'lunch', 'evening'], used = 0;
			(data.times || []).forEach(function (t) { (groups[t.group] = groups[t.group] || []).push(t); });
			order.forEach(function (g) { if (groups[g]) { used++; } });
			order.forEach(function (g) {
				if (!groups[g]) { return; }
				var box = el('div', 'tl-reservation-group'), row = el('div', 'tl-reservation-chips');
				if (used > 1) {
					var id = 'tl-reservation-group-' + (++uid), title = el('p', 'tl-reservation-group-title', (data.groups || {})[g] || g);
					title.id = id; row.setAttribute('role', 'group'); row.setAttribute('aria-labelledby', id); box.appendChild(title);
				}
				groups[g].forEach(function (t) { row.appendChild(chip(t, data)); });
				box.appendChild(row); timesBox.appendChild(box);
			});
			if (data.message) {
				timesBox.appendChild(el('p', 'tl-reservation-message', data.message));
				if (data.next_day) {
					var next = el('button', 'tl-button', T('Show next free day'));
					next.type = 'button';
					next.addEventListener('click', function () { selectDay(data.next_day); });
					var wrap = el('p'); wrap.appendChild(next); timesBox.appendChild(wrap);
				}
			}
			if (previous) { say(T('Please choose the time again.')); } // the party or the day changed after a time was chosen: choose it again
			updateSummary();
		}
		function failed() {
			timesBox.removeAttribute('aria-busy');
			timesBox.textContent = '';
			var retry = el('button', 'tl-button', T('Try again'));
			retry.type = 'button';
			retry.addEventListener('click', function () { loadTimes(''); });
			var p = el('p', 'tl-reservation-message', T('The free times could not be loaded.') + ' '); p.appendChild(retry);
			timesBox.appendChild(p);
		}
		function loadTimes(previous) {
			var d = day();
			if (!d) { timesBox.textContent = ''; updateSummary(); return; }
			var ticket = ++requests;
			skeleton();
			getJson(form.getAttribute('data-slots'), { area: area(), party: partySize(), day: d }).then(function (data) {
				if (ticket === requests) { renderTimes(data, previous); }
			}).catch(function () {
				if (ticket === requests) { failed(); }
			});
		}
		function changed() { // the party or the day changed: ask again, and say so when a chosen time has to be chosen again
			clearErrors();
			suggested = [];
			updateRequest();
			updateSummary();
			loadTimes(chosenTime());
		}
		function selectDay(value) {
			var radio = form.querySelector('input[name="day"][value="' + value + '"]');
			if (radio && !radio.disabled) { radio.checked = true; } else if (otherDay && dateInput) { otherDay.checked = true; dateInput.value = value; }
			changed();
		}

		/* ---------- the controls ---------- */
		function setParty(n) {
			party.value = String(Math.max(parseInt(party.min, 10) || 1, Math.min(parseInt(party.max, 10) || 99, n)));
			window.clearTimeout(timer);
			loadDays();
			changed();
		}
		if (minus) { minus.addEventListener('click', function () { setParty(partySize() - 1); }); }
		if (plus) { plus.addEventListener('click', function () { setParty(partySize() + 1); }); }
		party.addEventListener('input', function () { window.clearTimeout(timer); timer = window.setTimeout(function () { setParty(partySize()); }, 500); });
		party.addEventListener('change', function () { setParty(partySize()); });
		form.querySelectorAll('input[name="day"]').forEach(function (radio) { radio.addEventListener('change', changed); });
		form.querySelectorAll('input[name="area"]').forEach(function (radio) {
			radio.addEventListener('change', function () { form.setAttribute('data-area', radio.value); loadDays(); changed(); });
		});
		if (dateInput) {
			dateInput.addEventListener('change', function () { if (dateInput.value && otherDay) { otherDay.checked = true; changed(); } });
			form.querySelectorAll('input[name="day"]:not([value="other"])').forEach(function (radio) { radio.addEventListener('change', function () { dateInput.value = ''; }); });
		}
		timesBox.addEventListener('change', function (e) { if (e.target && e.target.name === 'time') { clearErrors(); updateSummary(); } });
		timesBox.addEventListener('click', function (e) { // the server's own "Show next free day" button
			var button = e.target && e.target.closest ? e.target.closest('button[name="next_day"]') : null;
			if (button) { e.preventDefault(); selectDay(button.value); }
		});

		/* ---------- offline ---------- */
		function connection() {
			var off = !navigator.onLine;
			if (off === offline) { return; }
			offline = off;
			var note = form.querySelector('.tl-reservation-offline');
			if (off && !note) {
				note = el('p', 'tl-reservation-offline', T('You are offline. As soon as you are connected again, you can reserve.'));
				note.setAttribute('role', 'status');
				submit.parentNode.parentNode.insertBefore(note, submit.parentNode);
			} else if (!off && note) { note.remove(); }
			submit.disabled = off || busy;
		}
		window.addEventListener('online', connection);
		window.addEventListener('offline', connection);

		/* ---------- sending ---------- */
		function validate() {
			var name = form.elements.name, email = form.elements.email, phone = form.elements.phone;
			if (!chosenTime()) { fieldError('slot', T('Please choose a time.')); var first = form.querySelector('input[name="time"]:not(:disabled)'); if (first) { first.focus(); } return false; }
			if (!name.value.trim()) { fieldError('name', T('Please enter your name.')); return false; }
			if (!email.value.trim() || !email.checkValidity()) { fieldError('email', T('That does not look like an e-mail address. Please check it again.')); return false; }
			if (phone.required && !phone.value.trim()) { fieldError('phone', T('Please enter a phone number.')); return false; }
			if (phone.value.trim() && !phone.checkValidity()) { fieldError('phone', T('Phone number, for example +44 20 7946 0958.')); return false; }
			return true;
		}
		function done(data) {
			var box = el('div', 'tl-reservation-done');
			box.setAttribute('role', 'status'); box.tabIndex = -1; box.id = form.id;
			box.appendChild(el('h2', '', data.title));
			box.appendChild(el('p', '', data.text));
			var actions = el('p', 'tl-reservation-actions');
			(data.actions || []).forEach(function (a) { var link = el('a', 'tl-button', a.label); link.href = a.url; actions.appendChild(link); });
			if (actions.childNodes.length) { box.appendChild(actions); }
			form.replaceWith(box);
			box.focus();
		}
		function problem(data, status) {
			if (!data || status >= 500) { saveError(); return; }
			var field = data.field, text = data.message || T('That did not work. Your entries are still there. Please try again.');
			if (status === 409) {
				suggested = (data.times || []).map(function (t) { return String(t).slice(11, 16); });
				fieldError('slot', text);
				loadTimes('');
				return;
			}
			if (['name', 'email', 'phone', 'party_size', 'slot'].indexOf(field) !== -1) { fieldError(field, text); } else { formError(text); }
		}
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (busy) { return; }
			clearErrors();
			if (!navigator.onLine) { offline = null; connection(); return; }
			if (!validate()) { return; }
			// a CAPTCHA widget (image/captcha.js): the send waits for its token, which goes once – a refused send gets a new one
			var captcha = window.taleaCaptcha;
			(captcha ? captcha.ready(form) : Promise.resolve(true)).then(function (ok) {
				if (!ok || busy) { return; }
				busy = true; submit.disabled = true;
				var body = new FormData(form);
				fetch(form.action, { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) {
					return r.json().then(function (data) { return { status: r.status, data: data }; }, function () { return { status: r.status, data: null }; });
				}).then(function (answer) {
					busy = false; submit.disabled = !navigator.onLine;
					if (answer.status === 201 && answer.data && answer.data.result === 'ok' && answer.data.title) { done(answer.data); } else { if (captcha) { captcha.used(form); } problem(answer.data, answer.status); }
				}).catch(function () {
					busy = false; submit.disabled = !navigator.onLine;
					if (captcha) { captcha.used(form); }
					saveError();
				});
			});
		});

		connection();
		updateRequest();
		updateSummary();
	});
})();
