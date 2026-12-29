/* Talea - admin forms: the search in a select, the address a short link leads to, the confirmation of a sensitive change in a modal
 * (views/admin/reauth_dialog.php) and the preview link of a collection item. Loaded after admin.js. No libraries, no build step. */

(function () {
	'use strict';

	// Search in a select (short link targets): input[data-filter-options="#select"] keeps the options whose label contains every word
	// typed, with their optgroups; the "url" option and the chosen one stay. Options are rebuilt from a copy taken on first use (hiding
	// <option> is not reliable); while a filter is typed the select shows up to 10 matches as a list. Rendered hidden, shown here.
	document.querySelectorAll('[data-filter-options]').forEach(function (i) { i.parentNode.hidden = false; });
	var optionCopies = new WeakMap();
	document.addEventListener('input', function (e) {
		var input = e.target;
		if (!input.hasAttribute || !input.hasAttribute('data-filter-options')) { return; }
		var select = document.querySelector(input.getAttribute('data-filter-options'));
		if (!select) { return; }
		if (!optionCopies.has(select)) {
			optionCopies.set(select, Array.prototype.map.call(select.children, function (n) {
				return n.tagName === 'OPTGROUP' ? { group: n, options: Array.prototype.slice.call(n.children) } : { option: n };
			}));
		}
		var words = input.value.toLocaleLowerCase().split(/\s+/).filter(Boolean), chosen = select.value;
		var keep = function (o) {
			return o.value === 'url' || o.value === chosen || words.every(function (w) { return o.textContent.toLocaleLowerCase().indexOf(w) !== -1; });
		};
		select.textContent = '';
		optionCopies.get(select).forEach(function (entry) {
			if (entry.option) { if (keep(entry.option)) { select.appendChild(entry.option); } return; }
			var options = entry.options.filter(keep);
			if (!options.length) { return; }
			entry.group.textContent = '';
			options.forEach(function (o) { entry.group.appendChild(o); });
			select.appendChild(entry.group);
		});
		select.value = chosen;
		if (words.length) { select.size = Math.min(10, Math.max(2, select.querySelectorAll('option, optgroup').length)); } else { select.removeAttribute('size'); }
	});

	// Target address of a short link: select[data-address-field="#input"] shows the address of the chosen page, news item or item
	// (option[data-address]) in that input, read-only; with "Another address" the input is the person's own again, with what they typed.
	document.querySelectorAll('select[data-address-field]').forEach(function (select) {
		var input = document.querySelector(select.getAttribute('data-address-field'));
		if (!input) { return; }
		var typed = input.value;
		var show = function () {
			var option = select.selectedOptions[0], address = option ? option.getAttribute('data-address') : null;
			if (address === null) {
				if (input.readOnly) { input.value = typed; }
				input.readOnly = false;
				return;
			}
			if (!input.readOnly) { typed = input.value; }
			input.readOnly = true;
			input.value = address;
		};
		select.addEventListener('change', show);
		show();
	});

	// An action that needs the current password: the confirmation waits in <dialog class="reauth"> inside the form (views/admin/reauth_dialog)
	// and opens when the form is sent – never before – while the proof of the session has run out (data-fresh="<seconds>" is how long it
	// still counts; while it does, nothing is asked). The server decides alone; the dialog only gives it the proof, so what it watches is
	// the same rule as the server's:
	//   data-reauth="a b"      the form asks when one of these fields differs from the page as it was loaded; data-reauth="" asks on every send
	//   data-reauth-unsaved    fields whose values the server refused: they stand in the form unsaved, so every further save asks again
	//   data-reauth-submitter  a selector: only the buttons that match it ask (a form with a download button next to the restore button)
	//   data-reauth-when="f=v"  the form asks only while the chosen option of the field f is v (a new site from a file)
	//   data-reauth-every="n" data-reauth-had="1"   a role form: asks when every box of that name is ticked, unless it was so before
	//   data-reauth-grants="admin|every|"           a user form: asks when the person becomes an administrator or gets every section
	//   data-reauth-adds="sites[]" data-reauth-allowed="a b"  asks when any ticked box of that name is not in the allowed list (expanding sites)
	//   data-reauth-raises="access" data-reauth-access-level="0|1|2"  asks when the chosen access level is higher than the current weakest level
	//   data-reauth-download   the form downloads a file: the page stays, so the dialog closes after the confirmed send
	// The button that sent the form is kept for the confirmed send. A dialog that comes open with the page (a refused confirmation, or
	// the page of a browser without scripts) is shown as a modal, with the focus in the field.
	var reauthChanged = function (field) {
		if (field.type === 'checkbox' || field.type === 'radio') { return field.checked !== field.defaultChecked; }
		if (field.tagName === 'SELECT' && !field.multiple) {
			// a list that names no default option shows its first one: that is what the page was printed with
			var was = Array.prototype.findIndex.call(field.options, function (o) { return o.defaultSelected; });
			return field.selectedIndex !== (was < 0 ? 0 : was);
		}
		if (field.tagName === 'SELECT') { return Array.prototype.some.call(field.options, function (o) { return o.selected !== o.defaultSelected; }); }
		return field.value !== field.defaultValue;
	};
	var reauthWords = function (dialog, name) { return (dialog.getAttribute(name) || '').split(/\s+/).filter(Boolean); };
	var reauthAll = function (form, name) {
		var boxes = form.querySelectorAll('[name="' + name + '"]');
		return boxes.length > 0 && Array.prototype.every.call(boxes, function (box) { return box.checked; });
	};
	var reauthAdds = function (form, dialog) {
		var name = dialog.getAttribute('data-reauth-adds'), allowed = reauthWords(dialog, 'data-reauth-allowed');
		return Array.prototype.some.call(form.querySelectorAll('[name="' + name + '"]:checked'), function (box) { return allowed.indexOf(box.value) === -1; });
	};
	var reauthRaises = function (form, dialog) {
		var name = dialog.getAttribute('data-reauth-raises'), max = Number(dialog.getAttribute('data-reauth-access-level'));
		var chosen = form.querySelector('[name="' + name + '"]:checked');
		var ranks = { read: 0, drafts: 1, full: 2 };
		return !!(chosen && (ranks[chosen.value] || 0) > max);
	};
	// the same rule as Users::sensitiveChanges for a new administrator or every section (the other reasons are fields: data-reauth)
	var reauthGrants = function (form, dialog) {
		var had = dialog.getAttribute('data-reauth-grants'), role = form.querySelector('[name="admin"]:checked');
		if (!role) { return false; }
		if (role.value === '2') { return had !== 'admin'; }
		var manual = form.querySelector('[name="manual"]');
		var every = role.value.charAt(0) !== 'r' && manual && manual.checked ? reauthAll(form, 'modules[]') : role.getAttribute('data-every') === '1';
		return every && had !== 'every';
	};
	var reauthAsks = function (form, dialog) {
		var attr = dialog.getAttribute('data-reauth');
		if (attr === '') { return true; }
		var names = attr === null ? [] : reauthWords(dialog, 'data-reauth'), unsaved = reauthWords(dialog, 'data-reauth-unsaved');
		if (names.some(function (n) { return unsaved.indexOf(n) !== -1 || Array.prototype.some.call(form.querySelectorAll('[name="' + n + '"]'), reauthChanged); })) { return true; }
		var when = (dialog.getAttribute('data-reauth-when') || '').split('=');
		var chosen = when.length === 2 ? form.querySelector('[name="' + when[0] + '"]:checked') : null;
		if (chosen && chosen.value === when[1]) { return true; }
		if (dialog.hasAttribute('data-reauth-every') && !dialog.hasAttribute('data-reauth-had') && reauthAll(form, dialog.getAttribute('data-reauth-every'))) { return true; }
		if (dialog.hasAttribute('data-reauth-adds') && reauthAdds(form, dialog)) { return true; }
		if (dialog.hasAttribute('data-reauth-raises') && reauthRaises(form, dialog)) { return true; }
		return dialog.hasAttribute('data-reauth-grants') && reauthGrants(form, dialog);
	};
	document.querySelectorAll('dialog.reauth[open]').forEach(function (d) {
		d.close();
		d.showModal();
		var input = d.querySelector('[data-reauth-input]');
		if (input) { input.focus(); }
	});
	// Enter in the password field confirms with the button of the dialog – never with the default button of the form, which is the
	// first submit button in the document (a "Save settings" button, or the Restore button of the first backup)
	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Enter' || !e.target.matches || !e.target.matches('dialog.reauth [data-reauth-input]')) { return; }
		var proceed = e.target.closest('dialog').querySelector('button[type="submit"]');
		if (proceed) { e.preventDefault(); proceed.click(); }
	});
	document.addEventListener('submit', function (e) {
		if (e.defaultPrevented) { return; } // another question (data-confirm) comes first and sends the form again when it is answered
		var dialog = e.target.querySelector('dialog.reauth');
		var password = dialog && dialog.querySelector('[data-reauth-input]');
		if (!password) { return; }
		// confirmed with a passkey already (image/passkeys.js): nothing to type
		if (e.target.elements.passkey_confirmed) { return; }
		var fresh = Number(dialog.getAttribute('data-fresh') || 0);
		if (password.value !== '' || (fresh > 0 && performance.now() / 1000 < fresh)) {
			// the answer to a download is the file and the page stays: the dialog closes and forgets the password once the form is sent –
			// another script may hold the send back and send it again (image/admin-account.js checks the sign-in), and then needs what was typed
			if (dialog.hasAttribute('data-reauth-download') && dialog.open) { setTimeout(function () { if (!e.defaultPrevented) { dialog.close(); password.value = ''; } }, 0); }
			return;
		}
		var only = dialog.getAttribute('data-reauth-submitter');
		if (only && !(e.submitter && e.submitter.matches(only))) { return; }
		if (!reauthAsks(e.target, dialog)) { return; }
		e.preventDefault();
		// confirmed with nothing typed: the browser says so at the field instead of sending an empty password (and stops saying it once typed)
		if (dialog.open) {
			// the field is required only while the dialog is open: a field that is required and hidden would stop every later send of the form
			// Esc is answered by 'cancel' in the same step, the Cancel button by the queued 'close'
			var release = function () { password.required = false; ['input', 'cancel', 'close'].forEach(function (n) { (n === 'input' ? password : dialog).removeEventListener(n, release); }); };
			password.required = true;
			password.reportValidity();
			password.addEventListener('input', release);
			dialog.addEventListener('cancel', release);
			dialog.addEventListener('close', release);
		}
		// the button of the dialog sends what the pressed button would have sent: its own action and its name and value (the file to restore)
		if (!e.submitter || !dialog.contains(e.submitter)) {
			var proceed = dialog.querySelector('button[type="submit"]'), pressed = e.submitter || null;
			['formaction', 'name', 'value'].forEach(function (a) {
				var has = pressed && pressed.hasAttribute(a) && (a !== 'value' || pressed.hasAttribute('name')); // a value alone is sent by nobody
				if (proceed && has) { proceed.setAttribute(a, pressed.getAttribute(a)); } else if (proceed) { proceed.removeAttribute(a); }
			});
		}
		var value = dialog.querySelector('[data-reauth-value]'), names = reauthWords(dialog, 'data-reauth'), field = names.length ? e.target.elements[names[0]] : null;
		if (value && field) { value.textContent = field.value; }
		if (!dialog.open) { dialog.showModal(); }
		password.focus();
	});

	// the preview link of a collection item that is not on the site (views/admin/collections/item.php): the form in the pop-over asks for the
	// link and shows it with a Copy button; without the script the page reloads with the link in its message
	var T = window.T; // image/admin.js, loaded first
	document.querySelectorAll('form[data-preview-link]').forEach(function (form) {
		var result = form.querySelector('[data-preview-result]');
		form.addEventListener('submit', function (e) {
			if (e.defaultPrevented || !result) { return; }
			e.preventDefault();
			var button = e.submitter;
			if (button) { button.disabled = true; }
			var problem = function (text) {
				var p = document.createElement('p');
				p.className = 'item-preview-error';
				p.textContent = text || T('The link could not be created.');
				result.replaceChildren(p);
			};
			fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { Accept: 'application/json' } })
				.then(function (r) { return r.json(); })
				.then(function (j) {
					if (!j.ok) { problem(j.error); return; }
					var field = document.createElement('input');
					field.type = 'text'; field.readOnly = true; field.className = 'textfield'; field.value = j.link;
					field.setAttribute('aria-label', T('Preview link'));
					field.addEventListener('focus', function () { field.select(); });
					var copy = document.createElement('button');
					copy.type = 'button'; copy.className = 'navigation'; copy.textContent = T('Copy');
					copy.addEventListener('click', function () {
						field.select();
						var done = function () { copy.textContent = T('Copied'); };
						if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(j.link).then(done, function () {}); }
					});
					var row = document.createElement('div');
					row.className = 'item-preview-row';
					row.append(field, copy);
					var until = document.createElement('p');
					until.className = 'help';
					until.textContent = T('Valid until %s.').replace('%s', new Date(j.valid_until * 1000).toLocaleString(document.documentElement.lang === 'en' ? 'en-GB' : document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' }));
					result.replaceChildren(row, until);
					field.focus();
				})
				.catch(function () { problem(''); })
				.then(function () { if (button) { button.disabled = false; } });
		});
	});
})();
