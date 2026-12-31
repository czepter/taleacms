// Talea - centralized sign-in handoff: auto-submits the POST handoff form and notifies the opener after remote passkey proof.
(function () {
	'use strict';

	var form = document.querySelector('form[data-auto-submit]');
	if (form) {
		form.submit();
		return;
	}

	var done = document.querySelector('[data-proof-done]');
	if (done && window.opener && !window.opener.closed) {
		try {
			window.opener.postMessage({ type: 'talea-proof-ok' }, window.location.origin);
			window.close();
		} catch (e) {
			// fallback message stays visible so the user can close the window manually
		}
	}
})();
