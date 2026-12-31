/* Talea – shared right-hand side panel (Pages, Enquiries, TALEA-205). No libraries, no build step. */

(function () {
	'use strict';

	var T = function (s) { return typeof window.T === 'function' ? window.T(s) : s; };
	var MOBILE_QUERY = '(max-width: 760px)';
	var FOCUSABLE = 'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';

	var panels = [];
	var confirmDialog = null;

	function isMobile() {
		return window.matchMedia && window.matchMedia(MOBILE_QUERY).matches;
	}

	function visibleFocusables(container) {
		return Array.prototype.filter.call(container.querySelectorAll(FOCUSABLE), function (el) {
			return !el.hidden && el.offsetParent !== null && !el.closest('[hidden]');
		});
	}

	function hasOpenModalDialog() {
		return !!document.querySelector('dialog[open]');
	}

	function snapshotForm(form) {
		var data = [];
		Array.prototype.forEach.call(form.elements, function (el) {
			if (!el.name || el.disabled || el.type === 'hidden' || el.type === 'submit' || el.type === 'button' || el.readOnly) {
				return;
			}
			if (el.type === 'checkbox' || el.type === 'radio') {
				data.push(el.name + '=' + (el.checked ? '1' : '0'));
			} else {
				data.push(el.name + '=' + el.value);
			}
		});
		return data.join('\x1f');
	}

	function openDiscardDialog(opts, onConfirm, onCancel) {
		if (!confirmDialog) {
			confirmDialog = document.createElement('dialog');
			confirmDialog.className = 'confirmation side-panel-confirm';
			confirmDialog.innerHTML = '<p></p><div><button type="button" class="btn" data-discard-yes></button> <button type="button" class="navigation" data-discard-no></button></div>';
			document.body.appendChild(confirmDialog);
		}
		var message = (opts && opts.message) || T('You have unsaved changes. Discard them?');
		var yesLabel = (opts && opts.confirmLabel) || T('Discard changes');
		var noLabel = (opts && opts.cancelLabel) || T('Keep editing');
		var yes = confirmDialog.querySelector('[data-discard-yes]');
		var no = confirmDialog.querySelector('[data-discard-no]');
		confirmDialog.querySelector('p').textContent = message;
		yes.textContent = yesLabel;
		no.textContent = noLabel;

		var settled = false;
		var finish = function (confirmed) {
			if (settled) { return; }
			settled = true;
			if (confirmDialog.open) { confirmDialog.close(); }
			if (confirmed) {
				if (typeof onConfirm === 'function') { onConfirm(); }
			} else if (typeof onCancel === 'function') {
				onCancel();
			}
		};
		yes.onclick = function () { finish(true); };
		no.onclick = function () { finish(false); };
		confirmDialog.oncancel = function (e) {
			e.preventDefault();
			finish(false);
		};
		confirmDialog.showModal();
		no.focus();
	}

	function updateBodyState() {
		var anyOpen = panels.some(function (c) { return c.isOpen(); });
		document.body.classList.toggle('side-panel-open', anyOpen);
		document.body.classList.toggle('side-panel-modal', anyOpen && isMobile());
		panels.forEach(function (c) {
			if (c.isOpen()) {
				c.el.setAttribute('aria-modal', isMobile() ? 'true' : 'false');
			}
		});
	}

	function attach(panelEl, options) {
		if (!panelEl) { return null; }
		if (panelEl._taleaSidePanel) {
			panelEl._taleaSidePanel.configure(options || {});
			return panelEl._taleaSidePanel;
		}

		var opts = options || {};
		var titleEl = panelEl.querySelector('[data-side-panel-title]');
		var subEl = panelEl.querySelector('[data-side-panel-sub]');
		var liveEl = panelEl.querySelector('[data-side-panel-live]');
		var offlineEl = panelEl.querySelector('[data-side-panel-offline]');
		var alertEl = panelEl.querySelector('[data-side-panel-alert]');
		var bodyEl = panelEl.querySelector('[data-side-panel-body]');
		var footEl = panelEl.querySelector('[data-side-panel-foot]');
		var footStartEl = panelEl.querySelector('[data-side-panel-foot-start]');
		var footEndEl = panelEl.querySelector('[data-side-panel-foot-end]');
		var scrimEl = panelEl.id ? document.querySelector('[data-side-panel-scrim="' + panelEl.id + '"]') : null;

		var opener = null;
		var selectedRow = null;
		var dirty = false;
		var trackedForm = null;
		var initialSnapshot = '';
		var formListener = null;

		function isOpen() {
			return !panelEl.hidden && panelEl.getAttribute('data-open') === 'true';
		}

		function isOffline() {
			return navigator.onLine === false;
		}

		function announce(text) {
			if (!liveEl) { return; }
			liveEl.textContent = '';
			if (!text) { return; }
			window.setTimeout(function () {
				if (liveEl) { liveEl.textContent = text; }
			}, 20);
		}

		function syncOffline() {
			var offline = isOffline();
			if (offlineEl) { offlineEl.hidden = !offline; }
			panelEl.querySelectorAll('[data-requires-online]').forEach(function (btn) {
				if (offline) {
					if (!btn.disabled) {
						btn.disabled = true;
						btn.setAttribute('data-offline-disabled', 'true');
					}
					btn.setAttribute('aria-disabled', 'true');
				} else if (btn.getAttribute('data-offline-disabled') === 'true') {
					btn.disabled = false;
					btn.removeAttribute('data-offline-disabled');
					btn.removeAttribute('aria-disabled');
				}
			});
			if (typeof opts.onOfflineChange === 'function') {
				opts.onOfflineChange(offline);
			}
		}

		function untrackForm() {
			if (trackedForm && formListener) {
				trackedForm.removeEventListener('input', formListener);
				trackedForm.removeEventListener('change', formListener);
			}
			trackedForm = null;
			formListener = null;
			initialSnapshot = '';
		}

		function trackForm(form) {
			untrackForm();
			if (!form) { return; }
			trackedForm = form;
			initialSnapshot = snapshotForm(form);
			dirty = false;
			formListener = function () {
				dirty = snapshotForm(form) !== initialSnapshot;
			};
			form.addEventListener('input', formListener);
			form.addEventListener('change', formListener);
		}

		function resetDirty() {
			dirty = false;
			if (trackedForm) {
				initialSnapshot = snapshotForm(trackedForm);
			}
		}

		function setDirty(value) {
			dirty = !!value;
		}

		function isDirty() {
			if (trackedForm) {
				return dirty || snapshotForm(trackedForm) !== initialSnapshot;
			}
			return dirty;
		}

		function setSelectedRow(row) {
			if (selectedRow && selectedRow !== row) {
				selectedRow.classList.remove('is-selected');
				selectedRow.removeAttribute('aria-current');
			}
			selectedRow = row || null;
			if (selectedRow) {
				selectedRow.classList.add('is-selected');
				selectedRow.setAttribute('aria-current', 'true');
			}
		}

		function setTitle(title, subtitle, subtitleClass) {
			if (titleEl && typeof title === 'string') {
				titleEl.textContent = title;
			}
			if (subEl && subtitle !== undefined) {
				subEl.textContent = subtitle || '';
				subEl.className = 'side-panel-sub' + (subtitleClass ? ' ' + subtitleClass : '');
				subEl.hidden = !subtitle;
			}
		}

		function setFooter(startHtml, endHtml) {
			if (footStartEl && startHtml !== undefined) {
				footStartEl.innerHTML = startHtml || '';
			}
			if (footEndEl && endHtml !== undefined) {
				footEndEl.innerHTML = endHtml || '';
			}
			if (footEl) {
				var hasStart = footStartEl && footStartEl.innerHTML.trim() !== '';
				var hasEnd = footEndEl && footEndEl.innerHTML.trim() !== '';
				footEl.hidden = !hasStart && !hasEnd;
			}
			syncOffline();
		}

		function setBody(html) {
			untrackForm();
			panelEl.removeAttribute('aria-busy');
			if (bodyEl) {
				bodyEl.innerHTML = html || '';
			}
			syncOffline();
		}

		function clearError() {
			if (!alertEl) { return; }
			alertEl.innerHTML = '';
			alertEl.hidden = true;
		}

		function setInlineError(message, errorOpts) {
			if (!alertEl) { return; }
			alertEl.innerHTML = '';
			var text = document.createElement('p');
			text.textContent = message;
			alertEl.appendChild(text);
			if (errorOpts && errorOpts.retryLabel && typeof errorOpts.onRetry === 'function') {
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'navigation side-panel-retry';
				btn.textContent = errorOpts.retryLabel;
				btn.addEventListener('click', errorOpts.onRetry);
				alertEl.appendChild(btn);
			}
			alertEl.hidden = false;
		}

		function setLoading(statusText) {
			untrackForm();
			clearError();
			panelEl.setAttribute('aria-busy', 'true');
			if (bodyEl) {
				bodyEl.innerHTML = '<div class="side-panel-skeleton" aria-hidden="true">'
					+ '<div class="side-panel-skeleton-card"></div>'
					+ '<div class="side-panel-skeleton-line side-panel-skeleton-short"></div>'
					+ '<div class="side-panel-skeleton-box"></div>'
					+ '<div class="side-panel-skeleton-line side-panel-skeleton-short"></div>'
					+ '<div class="side-panel-skeleton-field"></div>'
					+ '<div class="side-panel-skeleton-line side-panel-skeleton-short"></div>'
					+ '<div class="side-panel-skeleton-field"></div>'
					+ '</div>';
			}
			setFooter('', '');
			announce(statusText || T('Loading…'));
		}

		function setLoadError(message, retryLabel, onRetry) {
			untrackForm();
			clearError();
			panelEl.removeAttribute('aria-busy');
			if (bodyEl) {
				bodyEl.innerHTML = '';
				var box = document.createElement('div');
				box.className = 'side-panel-error-state';
				box.setAttribute('role', 'alert');
				var p = document.createElement('p');
				p.textContent = message;
				box.appendChild(p);
				if (typeof onRetry === 'function') {
					var btn = document.createElement('button');
					btn.type = 'button';
					btn.className = 'btn';
					btn.textContent = retryLabel || T('Reload');
					btn.addEventListener('click', onRetry);
					box.appendChild(btn);
				}
				bodyEl.appendChild(box);
				var retryBtn = box.querySelector('button');
				if (retryBtn) { retryBtn.focus(); }
			}
			var closeBtn = '<button type="button" class="navigation" data-side-panel-close>' + T('Close') + '</button>';
			setFooter('', closeBtn);
		}

		function focusInside(target) {
			var el = null;
			if (target instanceof HTMLElement) {
				el = target;
			} else if (typeof target === 'string') {
				el = panelEl.querySelector(target);
			}
			if (!el) {
				el = panelEl.querySelector('[data-side-panel-focus]') || titleEl;
			}
			if (el && typeof el.focus === 'function') {
				el.focus({ preventScroll: true });
			}
		}

		function open(openOpts) {
			var cfg = openOpts || {};
			if (cfg.opener) {
				opener = cfg.opener;
			} else if (!isOpen() && document.activeElement instanceof HTMLElement && !panelEl.contains(document.activeElement)) {
				opener = document.activeElement;
			}
			if (cfg.row !== undefined) {
				setSelectedRow(cfg.row);
			}
			if (cfg.title !== undefined || cfg.subtitle !== undefined) {
				setTitle(cfg.title, cfg.subtitle, cfg.subtitleClass);
			}
			if (cfg.bodyHtml !== undefined) {
				setBody(cfg.bodyHtml);
			}
			if (cfg.footStartHtml !== undefined || cfg.footEndHtml !== undefined) {
				setFooter(cfg.footStartHtml, cfg.footEndHtml);
			}
			clearError();
			panelEl.hidden = false;
			panelEl.setAttribute('data-open', 'true');
			if (scrimEl) { scrimEl.hidden = false; }
			updateBodyState();
			syncOffline();
			if (cfg.focus !== false) {
				focusInside(cfg.focus);
			}
		}

		function confirmDiscard(onDiscard, dialogOpts) {
			if (!isDirty()) {
				if (typeof onDiscard === 'function') { onDiscard(); }
				return;
			}
			var returnEl = document.activeElement instanceof HTMLElement ? document.activeElement : titleEl;
			openDiscardDialog({
				message: (dialogOpts && dialogOpts.message) || opts.discardMessage,
				confirmLabel: (dialogOpts && dialogOpts.confirmLabel) || opts.discardConfirmLabel,
				cancelLabel: (dialogOpts && dialogOpts.cancelLabel) || opts.discardCancelLabel,
			}, function () {
				resetDirty();
				if (typeof onDiscard === 'function') { onDiscard(); }
			}, function () {
				if (returnEl && returnEl.isConnected) { returnEl.focus(); }
			});
		}

		function close(closeOpts) {
			var cfg = closeOpts || {};
			if (!cfg.force && isDirty()) {
				requestClose({ returnFocus: cfg.returnFocus !== false });
				return;
			}
			untrackForm();
			dirty = false;
			clearError();
			panelEl.removeAttribute('aria-busy');
			panelEl.removeAttribute('data-open');
			panelEl.hidden = true;
			if (scrimEl) { scrimEl.hidden = true; }
			setSelectedRow(null);
			updateBodyState();
			if (typeof opts.onClose === 'function') {
				opts.onClose();
			}
			if (cfg.returnFocus !== false && opener && opener.isConnected) {
				opener.focus();
			}
			opener = null;
		}

		function requestClose(closeOpts) {
			if (!isOpen()) { return; }
			confirmDiscard(function () {
				close({ force: true, returnFocus: !closeOpts || closeOpts.returnFocus !== false });
			});
		}

		panelEl.addEventListener('click', function (e) {
			var closeTrigger = e.target.closest('[data-side-panel-close]');
			if (!closeTrigger) { return; }
			e.preventDefault();
			requestClose({ returnFocus: true });
		});

		if (scrimEl) {
			scrimEl.addEventListener('click', function () {
				requestClose({ returnFocus: true });
			});
		}

		var controller = {
			el: panelEl,
			bodyEl: bodyEl,
			footStartEl: footStartEl,
			footEndEl: footEndEl,
			configure: function (nextOpts) {
				opts = Object.assign({}, opts, nextOpts || {});
			},
			isOpen: isOpen,
			isDirty: isDirty,
			setDirty: setDirty,
			trackForm: trackForm,
			resetDirty: resetDirty,
			open: open,
			close: close,
			requestClose: requestClose,
			confirmDiscard: confirmDiscard,
			setTitle: setTitle,
			setBody: setBody,
			setFooter: setFooter,
			setLoading: setLoading,
			setLoadError: setLoadError,
			setInlineError: setInlineError,
			clearError: clearError,
			announce: announce,
			setSelectedRow: setSelectedRow,
			focusInside: focusInside,
			isOffline: isOffline,
			syncOffline: syncOffline,
		};

		panelEl._taleaSidePanel = controller;
		panels.push(controller);

		// If the panel was rendered open on the server, wire body classes, focus and dirty tracking right away.
		if (isOpen()) {
			var serverForm = panelEl.querySelector('form[data-track-dirty]');
			if (serverForm) { trackForm(serverForm); }
			updateBodyState();
			syncOffline();
			focusInside();
		}

		return controller;
	}

	document.addEventListener('keydown', function (e) {
		if (hasOpenModalDialog()) { return; }
		var active = null;
		for (var i = panels.length - 1; i >= 0; i--) {
			if (panels[i].isOpen()) { active = panels[i]; break; }
		}
		if (!active) { return; }

		if (e.key === 'Escape') {
			e.preventDefault();
			active.requestClose({ returnFocus: true });
			return;
		}

		// Keep keyboard focus inside the full-screen modal panel on mobile viewports.
		if (e.key === 'Tab' && isMobile()) {
			var focusables = visibleFocusables(active.el);
			if (!focusables.length) {
				e.preventDefault();
				active.focusInside();
				return;
			}
			var first = focusables[0];
			var last = focusables[focusables.length - 1];
			if (e.shiftKey && (document.activeElement === first || !active.el.contains(document.activeElement))) {
				e.preventDefault();
				last.focus();
			} else if (!e.shiftKey && (document.activeElement === last || !active.el.contains(document.activeElement))) {
				e.preventDefault();
				first.focus();
			}
		}
	});

	window.addEventListener('online', function () {
		panels.forEach(function (c) { c.syncOffline(); });
	});
	window.addEventListener('offline', function () {
		panels.forEach(function (c) { c.syncOffline(); });
	});
	window.addEventListener('resize', updateBodyState);
	window.addEventListener('beforeunload', function (e) {
		if (panels.some(function (c) { return c.isOpen() && c.isDirty(); })) {
			e.preventDefault();
			e.returnValue = '';
		}
	});

	document.querySelectorAll('[data-side-panel]').forEach(function (el) {
		attach(el);
	});

	window.TaleaSidePanel = {
		attach: attach,
		for: function (el) { return el && el._taleaSidePanel ? el._taleaSidePanel : attach(el); },
	};
})();
