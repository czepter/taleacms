/* Talea - admin forms: the search in a select, the address a short link leads to and the confirmation of a sensitive change in a modal
 * (views/admin/reauth_dialog.php). Loaded after admin.js. No libraries, no build step. */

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

	// An action that needs the current password: the password field waits in <dialog data-reauth="<fields>"> inside the form, which opens
	// when one of those fields (names, separated by spaces) was changed (the e-mail in My account, the code of a page) and the password is
	// still empty; data-reauth="" opens it whenever the password is empty (a new token, turning on two-factor sign-in); [data-reauth-value]
	// shows the new value. data-fresh="<seconds>" is how long the proof of the session still counts (views/admin/reauth_dialog): while it does,
	// nothing is asked. The button that sent the form is kept for the confirmed submit; a dialog that comes open with the page (a refused
	// confirmation) is shown as a modal.
	var reauthChanged = function (field) {
		if (field.type === 'checkbox' || field.type === 'radio') { return field.checked !== field.defaultChecked; }
		if (field.tagName === 'SELECT') { return Array.prototype.some.call(field.options, function (o) { return o.selected !== o.defaultSelected; }); }
		return field.value !== field.defaultValue;
	};
	document.querySelectorAll('dialog[data-reauth][open]').forEach(function (d) {
		d.close();
		d.showModal();
		var input = d.querySelector('[data-reauth-input]');
		if (input) { input.focus(); }
	});
	document.addEventListener('submit', function (e) {
		var dialog = e.target.querySelector('dialog[data-reauth]');
		var names = dialog ? dialog.getAttribute('data-reauth').split(/\s+/).filter(Boolean) : [], password = dialog && dialog.querySelector('[data-reauth-input]');
		if (!password) { return; }
		// the confirmed submit from inside the dialog: the pressed button of the form is sent along
		if (e.submitter && dialog.contains(e.submitter) && dialog.pressed && dialog.pressed.name) {
			var hidden = document.createElement('input');
			hidden.type = 'hidden'; hidden.name = dialog.pressed.name; hidden.value = dialog.pressed.value;
			e.target.appendChild(hidden);
		}
		// confirmed with a passkey already (image/passkeys.js): nothing to type
		if (e.target.elements.passkey_confirmed) { return; }
		var fresh = Number(dialog.getAttribute('data-fresh') || 0);
		if (password.value !== '' || (fresh > 0 && performance.now() / 1000 < fresh)) { return; }
		if (names.length && !names.some(function (n) { return Array.prototype.some.call(e.target.querySelectorAll('[name="' + n + '"]'), reauthChanged); })) { return; }
		e.preventDefault();
		dialog.pressed = e.submitter && !dialog.contains(e.submitter) ? e.submitter : null;
		var value = dialog.querySelector('[data-reauth-value]'), field = names.length ? e.target.elements[names[0]] : null;
		if (value && field) { value.textContent = field.value; }
		if (!dialog.open) { dialog.showModal(); }
		password.focus();
	});
})();
