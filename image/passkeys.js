// Talea - passkeys (WebAuthn): registration in "My account", sign-in on the first step and the second sign-in step,
// and local or remote (primary-website) passkey confirmations.
// A form with the data-passkey attribute carries the URL it posts to; the server creates the challenge and verifies it (Core\Passkey).
(function () {
	'use strict';

	// the confirmation partial may sit on a page that already loads this script
	if (window.taleaPasskeys) { return; }
	window.taleaPasskeys = true;

	function toBytes(text) {
		var b64 = text.replace(/-/g, '+').replace(/_/g, '/');
		while (b64.length % 4) { b64 += '='; }
		var chars = atob(b64), field = new Uint8Array(chars.length);
		for (var i = 0; i < chars.length; i++) { field[i] = chars.charCodeAt(i); }
		return field.buffer;
	}

	function toText(bytes) {
		var field = new Uint8Array(bytes), chars = '';
		for (var i = 0; i < field.length; i++) { chars += String.fromCharCode(field[i]); }
		return btoa(chars).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
	}

	// Submits a one-time handoff token strictly in a POST body (never in URLs, logs or Referer headers)
	function submitHandoff(action, token) {
		var f = document.createElement('form');
		f.method = 'POST';
		f.action = action;
		var i = document.createElement('input');
		i.type = 'hidden';
		i.name = 'token';
		i.value = token;
		f.appendChild(i);
		document.body.appendChild(f);
		f.submit();
	}

	// A POST of the form's anti-forgery token, any central/local hidden context fields, and extra fields; answers JSON
	function post(form, url, field) {
		var data = new FormData();
		data.append('_csrf', form.querySelector('input[name="_csrf"]').value);
		['local_login', 'central_target', 'central_host', 'central_flow', 'central_to', 'target', 'host', 'flow', 'user', 'device_name', 'exp', 'sig'].forEach(function (name) {
			var input = form.querySelector('input[name="' + name + '"]');
			if (input) { data.append(name, input.value); }
		});
		Object.keys(field).forEach(function (k) { data.append(k, field[k]); });
		return fetch(url, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
			.then(function (r) { return r.json(); })
			.then(function (j) { if (j && j.error) { throw new Error(j.error); } return j; });
	}

	var supported = !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext);

	function markConfirmed(form, button, done) {
		var flag = document.createElement('input');
		flag.type = 'hidden'; flag.name = 'passkey_confirmed'; flag.value = '1';
		form.appendChild(flag);
		button.hidden = true;
		if (done) { done.hidden = false; }
	}

	// "Confirm with your passkey" next to a password field (local passkey on this origin)
	document.querySelectorAll('button[data-passkey-confirm]').forEach(function (button) {
		var form = button.form || button.closest('form'), box = button.parentNode;
		var done = box.querySelector('[data-passkey-confirmed]'), error = box.querySelector('[data-passkey-confirm-error]');
		if (!form || !supported) { button.hidden = true; return; }
		var address = button.getAttribute('data-passkey-confirm');

		function showError(text) {
			if (error) { error.textContent = text; error.hidden = !text; }
			button.disabled = false;
		}

		button.addEventListener('click', function () {
			button.disabled = true;
			showError('');
			post(form, address, { step: 'options' }).then(function (m) {
				m.challenge = toBytes(m.challenge);
				(m.allowCredentials || []).forEach(function (c) { c.id = toBytes(c.id); });
				return navigator.credentials.get({ publicKey: m });
			}).then(function (k) {
				var o = k.response;
				return post(form, address, { step: 'verify', answer: JSON.stringify({
					id: toText(k.rawId), clientDataJSON: toText(o.clientDataJSON), authenticatorData: toText(o.authenticatorData), signature: toText(o.signature)
				}) });
			}).then(function () {
				markConfirmed(form, button, done);
			}).catch(function (e) {
				showError(e && e.name === 'NotAllowedError' ? '' : (e && e.message) || '');
			});
		});
	});

	// "Confirm with your passkey" on a non-primary multisite host: opens a primary-website popup/tab so the form here stays intact
	document.querySelectorAll('button[data-passkey-confirm-remote]').forEach(function (button) {
		var form = button.form || button.closest('form'), box = button.parentNode;
		var done = box.querySelector('[data-passkey-confirmed]'), error = box.querySelector('[data-passkey-confirm-error]');
		if (!form || !supported) { button.hidden = true; return; }
		var address = button.getAttribute('data-passkey-confirm-remote');

		function showError(text) {
			if (error) { error.textContent = text; error.hidden = !text; }
			button.disabled = false;
		}

		button.addEventListener('click', function () {
			button.disabled = true;
			showError('');
			// open synchronously in the click gesture so popup blockers allow it
			var popup = window.open('', 'talea-passkey-proof', 'width=480,height=600,noopener=no');
			var finished = false;
			var timer = null;

			function cleanup() {
				window.removeEventListener('message', onMessage);
				window.removeEventListener('focus', checkStatus);
				if (timer) { clearInterval(timer); timer = null; }
			}

			function succeed() {
				if (finished) { return; }
				finished = true;
				cleanup();
				markConfirmed(form, button, done);
			}

			function onMessage(e) {
				if (e.origin === window.location.origin && e.data && e.data.type === 'talea-proof-ok') {
					succeed();
				}
			}

			function checkStatus() {
				if (finished) { return; }
				post(form, address, { step: 'remote_status' }).then(function (j) {
					if (j && j.fresh) {
						succeed();
					} else if (popup && popup.closed && !finished) {
						finished = true;
						cleanup();
						button.disabled = false;
					}
				}).catch(function () { /* ignore transient polling errors */ });
			}

			window.addEventListener('message', onMessage);
			window.addEventListener('focus', checkStatus);

			post(form, address, { step: 'remote_start' }).then(function (j) {
				if (!j || !j.url) { throw new Error(''); }
				if (popup && !popup.closed) {
					popup.location.href = j.url;
					timer = setInterval(function () {
						if (popup.closed) { checkStatus(); }
					}, 600);
				} else {
					// popup blocked: open in a new tab or fall back to checking status on return
					window.open(j.url, '_blank');
				}
			}).catch(function (e) {
				cleanup();
				if (popup && !popup.closed) { popup.close(); }
				showError((e && e.message) || '');
			});
		});
	});

	// Primary website: remote passkey proof popup (views/admin/proof_central.php)
	document.querySelectorAll('form[data-passkey-central-proof]').forEach(function (formEl) {
		var address = formEl.getAttribute('data-passkey-central-proof');
		var button = formEl.querySelector('[data-passkey-central-button]');
		var error = formEl.querySelector('[data-passkey-error]');
		if (!button) { return; }
		if (!supported) {
			button.disabled = true;
			var unsupported = formEl.querySelector('[data-passkey-unsupported]');
			if (unsupported) { unsupported.hidden = false; }
			return;
		}
		function showError(text) {
			if (error) { error.textContent = text; error.hidden = !text; }
			button.disabled = false;
		}
		button.addEventListener('click', function () {
			button.disabled = true;
			showError('');
			post(formEl, address, { step: 'options' }).then(function (m) {
				m.challenge = toBytes(m.challenge);
				(m.allowCredentials || []).forEach(function (c) { c.id = toBytes(c.id); });
				return navigator.credentials.get({ publicKey: m });
			}).then(function (k) {
				var o = k.response;
				return post(formEl, address, { step: 'verify', answer: JSON.stringify({
					id: toText(k.rawId), clientDataJSON: toText(o.clientDataJSON), authenticatorData: toText(o.authenticatorData), signature: toText(o.signature)
				}) });
			}).then(function (j) {
				if (j && j.handoff_action && j.handoff_token) {
					submitHandoff(j.handoff_action, j.handoff_token);
				}
			}).catch(function (e) {
				showError(e && e.name === 'NotAllowedError' ? '' : (e && e.message) || '');
			});
		});
	});

	// Primary website: focused passkey registration started from a non-primary site (views/admin/passkey_setup.php)
	document.querySelectorAll('form[data-passkey-central-setup]').forEach(function (formEl) {
		var address = formEl.getAttribute('data-passkey-central-setup');
		var button = formEl.querySelector('[data-passkey-setup-button]');
		var error = formEl.querySelector('[data-passkey-error]');
		var doneBox = formEl.querySelector('[data-passkey-setup-done]');
		var backupBox = formEl.querySelector('[data-passkey-backup-box]');
		var backupCodes = formEl.querySelector('[data-passkey-backup-codes]');
		if (!button) { return; }
		if (!supported) {
			button.disabled = true;
			var unsupported = formEl.querySelector('[data-passkey-unsupported]');
			if (unsupported) { unsupported.hidden = false; }
			return;
		}
		function showError(text) {
			if (error) { error.textContent = text; error.hidden = !text; }
			button.disabled = false;
		}
		button.addEventListener('click', function () {
			button.disabled = true;
			showError('');
			post(formEl, address, { step: 'options' }).then(function (m) {
				m.challenge = toBytes(m.challenge);
				m.user.id = toBytes(m.user.id);
				(m.excludeCredentials || []).forEach(function (c) { c.id = toBytes(c.id); });
				return navigator.credentials.create({ publicKey: m });
			}).then(function (k) {
				var o = k.response;
				if (!o.getPublicKey || !o.getAuthenticatorData) { throw new Error(formEl.querySelector('[data-passkey-unsupported]').textContent); }
				var props = k.getClientExtensionResults ? (k.getClientExtensionResults().credProps || {}) : {};
				return post(formEl, address, {
					step: 'save',
					answer: JSON.stringify({
						id: toText(k.rawId), clientDataJSON: toText(o.clientDataJSON),
						authenticatorData: toText(o.getAuthenticatorData()), publicKey: toText(o.getPublicKey()),
						publicKeyAlgorithm: o.getPublicKeyAlgorithm()
					}),
					name: formEl.querySelector('[name="name"]').value,
					discoverable: props.rk === true ? '1' : (props.rk === false ? '0' : '')
				});
			}).then(function (j) {
				if (j && j.backup_codes && j.backup_codes.length && backupBox && backupCodes) {
					backupCodes.textContent = j.backup_codes.join('   ');
					backupBox.hidden = false;
				}
				if (doneBox) { doneBox.hidden = false; }
				button.hidden = true;
			}).catch(function (e) {
				showError(e && e.name === 'NotAllowedError' ? '' : (e && e.message) || '');
			});
		});
	});

	document.querySelectorAll('form[data-passkey]').forEach(function (formEl) {
		var address = formEl.getAttribute('data-passkey');
		var error = formEl.querySelector('[data-passkey-error]');
		// "Add a passkey" and, per older passkey, "Register again" (data-passkey-replace: the key it replaces); or the sign-in button
		var buttons = formEl.querySelectorAll('[data-passkey-add], [data-passkey-signin]');
		if (!buttons.length) { return; }

		if (!supported) {
			// on the first sign-in step the passkey is only an extra: without support the form is not shown at all
			if (formEl.hasAttribute('data-passkey-optional')) { formEl.hidden = true; return; }
			buttons.forEach(function (b) { b.disabled = true; });
			var unsupported = formEl.querySelector('[data-passkey-unsupported]');
			if (unsupported) { unsupported.hidden = false; }
			return;
		}

		function showError(text) {
			if (error) { error.textContent = text; error.hidden = !text; }
			buttons.forEach(function (b) { b.disabled = false; });
		}

		function deliver(field) { return post(formEl, address, field); }

		buttons.forEach(function (button) { button.addEventListener('click', function () {
			var register = button.hasAttribute('data-passkey-add');
			var replace = button.getAttribute('data-passkey-replace') || '';
			buttons.forEach(function (b) { b.disabled = true; });
			showError('');
			buttons.forEach(function (b) { b.disabled = true; });

			// adding a passkey needs the current password (3.3.3), or for a passkey-only account a backup code: the server issues the challenge only with it
			var password = formEl.querySelector('[data-passkey-password]'), backup = formEl.querySelector('[data-passkey-backup]');
			deliver(register ? { op: 'passkey_options', current_password: password ? password.value : '', backup_code: backup ? backup.value : '', replace: replace } : { step: 'passkey_options' }).then(function (m) {
				m.challenge = toBytes(m.challenge);
				if (register) {
					m.user.id = toBytes(m.user.id);
					(m.excludeCredentials || []).forEach(function (c) { c.id = toBytes(c.id); });
					return navigator.credentials.create({ publicKey: m });
				}
				(m.allowCredentials || []).forEach(function (c) { c.id = toBytes(c.id); });
				return navigator.credentials.get({ publicKey: m });
			}).then(function (k) {
				var o = k.response, response = { id: toText(k.rawId), clientDataJSON: toText(o.clientDataJSON) };
				if (register) {
					if (!o.getPublicKey || !o.getAuthenticatorData) { throw new Error(formEl.querySelector('[data-passkey-unsupported]').textContent); }
					response.authenticatorData = toText(o.getAuthenticatorData());
					response.publicKey = toText(o.getPublicKey());
					response.publicKeyAlgorithm = o.getPublicKeyAlgorithm();
					// credProps: did the device keep the key (a discoverable credential), so that it signs in alone? '' = it does not say
					var props = k.getClientExtensionResults ? (k.getClientExtensionResults().credProps || {}) : {};
					return deliver({ op: 'passkey_save', answer: JSON.stringify(response), name: formEl.querySelector('[name="name"]').value, replace: replace,
						discoverable: props.rk === true ? '1' : (props.rk === false ? '0' : '') });
				}
				response.authenticatorData = toText(o.authenticatorData);
				response.signature = toText(o.signature);
				// the "stay signed in" tick of the password form counts for the passkey too
				var remember = document.querySelector('input[name="remember"]');
				return deliver({ step: 'key', answer: JSON.stringify(response), remember: remember && remember.checked ? '1' : '' });
			}).then(function (j) {
				if (j && j.handoff_action && j.handoff_token) {
					submitHandoff(j.handoff_action, j.handoff_token);
					return;
				}
				window.location.href = (j && j.redirect) || window.location.href.split('#')[0];
			}).catch(function (e) {
				// the user cancelling the dialog is not an error worth reporting
				showError(e && e.name === 'NotAllowedError' ? '' : (e && e.message) || '');
			});
		}); });
	});
})();
