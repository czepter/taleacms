/* Talea – Enquiries inbox side panel, live mailto: builder, template insertion and offline guard (TALEA-205).
 * Builds on the shared window.TaleaSidePanel component (image/side-panel.js). No libraries, no build step.
 */

(function () {
	'use strict';

	var T = function (s) { return typeof window.T === 'function' ? window.T(s) : s; };
	var DEFAULT_MAILTO_LIMIT = 1800;
	var replaceDialog = null;

	var EMAIL_PATTERN = /^[\p{L}0-9_+'-]+(?:\.[\p{L}0-9_+'-]+)*@(?:[\p{L}0-9](?:[\p{L}0-9-]*[\p{L}0-9])?\.)+[\p{L}0-9](?:[\p{L}0-9-]*[\p{L}0-9])?$/u;

	/**
	 * Validates a single email address against the strict allowlist without trimming whitespace or newlines.
	 */
	function isValidEmail(email) {
		return typeof email === 'string' && EMAIL_PATTERN.test(email);
	}

	function encodeMailtoPart(value) {
		return encodeURIComponent(value).replace(/'/g, '%27');
	}

	/**
	 * Validates a single email address against the strict allowlist and percent-encodes local-part and domain
	 * for use in a RFC 6068 mailto: URI.
	 */
	function mailtoAddress(email) {
		if (!isValidEmail(email)) {
			return '';
		}
		var at = email.indexOf('@');
		return encodeMailtoPart(email.slice(0, at)) + '@' + encodeMailtoPart(email.slice(at + 1));
	}

	/**
	 * Builds a RFC 6068 mailto: URL using CRLF (%0D%0A) and encodeURIComponent (%20, never +).
	 * Above maxLength (default 1800), returns the bodyless URL in href and marks tooLong = true.
	 */
	function buildMailto(email, subject, body, maxLength) {
		var cleanEmail = mailtoAddress(email);
		if (!cleanEmail) {
			return { href: '', full: '', base: '', tooLong: false, length: 0 };
		}
		var cleanSubject = String(subject || '').replace(/[\r\n]+/g, ' ').trim();
		var normalizedBody = String(body || '').replace(/\r\n|\r|\n/g, '\r\n');
		var limit = maxLength > 0 ? maxLength : DEFAULT_MAILTO_LIMIT;
		var base = 'mailto:' + cleanEmail + '?subject=' + encodeURIComponent(cleanSubject);
		var full = normalizedBody !== '' ? base + '&body=' + encodeURIComponent(normalizedBody) : base;
		var tooLong = normalizedBody !== '' && full.length > limit;
		return {
			href: tooLong ? base : full,
			full: full,
			base: base,
			tooLong: tooLong,
			length: full.length,
		};
	}

	function escapeHtml(text) {
		return String(text == null ? '' : text)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#39;');
	}

	function copyText(text, fallbackInput) {
		var value = String(text || '');
		if (navigator.clipboard && navigator.clipboard.writeText) {
			return navigator.clipboard.writeText(value).then(function () { return true; }, function () {
				return copyTextFallback(value, fallbackInput);
			});
		}
		return Promise.resolve(copyTextFallback(value, fallbackInput));
	}

	function copyTextFallback(value, fallbackInput) {
		try {
			if (fallbackInput && typeof fallbackInput.select === 'function') {
				fallbackInput.focus();
				fallbackInput.select();
				if (document.execCommand('copy')) { return true; }
			}
			var tmp = document.createElement('textarea');
			tmp.value = value;
			tmp.setAttribute('readonly', '');
			tmp.style.position = 'fixed';
			tmp.style.opacity = '0';
			document.body.appendChild(tmp);
			tmp.select();
			var ok = document.execCommand('copy');
			tmp.remove();
			return !!ok;
		} catch (e) {
			return false;
		}
	}

	function flashButton(button, text) {
		if (!button) { return; }
		var original = button.dataset.origLabel || button.textContent;
		button.dataset.origLabel = original;
		button.textContent = text;
		window.clearTimeout(button._flashTimer);
		button._flashTimer = window.setTimeout(function () {
			button.textContent = original;
		}, 2000);
	}

	function confirmReplaceTemplate(onConfirm, onCancel) {
		if (!replaceDialog) {
			replaceDialog = document.createElement('dialog');
			replaceDialog.className = 'confirmation';
			replaceDialog.innerHTML = '<p></p><div><button type="button" class="btn" data-replace-yes></button> <button type="button" class="navigation" data-replace-no></button></div>';
			document.body.appendChild(replaceDialog);
		}
		var yes = replaceDialog.querySelector('[data-replace-yes]');
		var no = replaceDialog.querySelector('[data-replace-no]');
		replaceDialog.querySelector('p').textContent = T('Replace the drafted reply with the saved reply?');
		yes.textContent = T('Replace');
		no.textContent = T('Cancel');
		var settled = false;
		var finish = function (confirmed) {
			if (settled) { return; }
			settled = true;
			if (replaceDialog.open) { replaceDialog.close(); }
			if (confirmed) {
				if (typeof onConfirm === 'function') { onConfirm(); }
			} else if (typeof onCancel === 'function') {
				onCancel();
			}
		};
		yes.onclick = function () { finish(true); };
		no.onclick = function () { finish(false); };
		replaceDialog.oncancel = function (e) {
			e.preventDefault();
			finish(false);
		};
		replaceDialog.showModal();
		no.focus();
	}

	/**
	 * Wires live mailto: rebuilding, >=1800 char copy-and-open fallback, always-visible Copy reply,
	 * and instant saved-reply template filling inside a container (side panel or detail screen).
	 */
	function wireReplyControls(scope, cfg) {
		if (!scope) { return; }
		var email = cfg.email || '';
		var subject = cfg.subject || '';
		var limit = cfg.limit || DEFAULT_MAILTO_LIMIT;
		var textarea = scope.querySelector('[data-mailto-body]');
		var openLink = scope.querySelector('[data-mailto-open]');
		var copyBtn = scope.querySelector('[data-copy-reply]');
		var hintEl = scope.querySelector('[data-mailto-hint]');
		var templateSelect = scope.querySelector('[data-reply-template]');
		var lastInserted = null;
		var prevTemplateIndex = templateSelect ? templateSelect.selectedIndex : 0;

		function showHint(text) {
			if (!hintEl) { return; }
			hintEl.textContent = text || '';
			hintEl.hidden = !text;
		}

		function syncMailto() {
			if (!openLink || !email) { return null; }
			var bodyText = textarea ? textarea.value : '';
			var built = buildMailto(email, subject, bodyText, limit);
			openLink.setAttribute('href', built.href);
			if (built.tooLong) {
				openLink.setAttribute('data-mailto-too-long', '1');
			} else {
				openLink.removeAttribute('data-mailto-too-long');
			}
			return built;
		}

		if (textarea) {
			textarea.addEventListener('input', function () {
				syncMailto();
				if (typeof cfg.onInput === 'function') { cfg.onInput(textarea.value); }
			});
			textarea.addEventListener('change', function () {
				syncMailto();
			});
		}

		if (openLink) {
			openLink.addEventListener('click', function () {
				var built = syncMailto();
				if (!built) { return; }
				// Opening the email client never changes the enquiry status.
				if (built.tooLong) {
					var textToCopy = textarea ? textarea.value : '';
					copyText(textToCopy, textarea).then(function (ok) {
						showHint(ok
							? T('Reply copied – paste it into your email app.')
							: T('Reply is too long for the email link – please copy it manually.'));
					});
				} else {
					showHint(T('Email app did not open? Copy the reply.'));
				}
			});
		}

		if (copyBtn) {
			copyBtn.addEventListener('click', function () {
				var selector = copyBtn.getAttribute('data-copy-reply');
				var target = (selector && selector.charAt(0) === '#' ? document.querySelector(selector) : null) || textarea;
				var value = target ? target.value : '';
				copyText(value, target).then(function (ok) {
					if (ok) {
						flashButton(copyBtn, T('Copied'));
						if (typeof cfg.onCopy === 'function') { cfg.onCopy(); }
					} else {
						showHint(T('Selected – press Ctrl+C (⌘C) to copy'));
					}
				});
			});
		}

		if (templateSelect && textarea) {
			templateSelect.addEventListener('change', function () {
				var option = templateSelect.options[templateSelect.selectedIndex];
				var text = option ? option.getAttribute('data-reply-text') : null;
				if (!text) {
					prevTemplateIndex = templateSelect.selectedIndex;
					return;
				}
				var apply = function () {
					textarea.value = text;
					lastInserted = text;
					prevTemplateIndex = templateSelect.selectedIndex;
					syncMailto();
					textarea.dispatchEvent(new Event('input', { bubbles: true }));
					if (typeof cfg.onTemplateApplied === 'function') { cfg.onTemplateApplied(text); }
					textarea.focus();
				};
				var current = textarea.value.trim();
				if (current !== '' && current !== String(lastInserted || '').trim()) {
					confirmReplaceTemplate(apply, function () {
						templateSelect.selectedIndex = prevTemplateIndex;
						templateSelect.focus();
					});
				} else {
					apply();
				}
			});
		}

		syncMailto();
		return { syncMailto: syncMailto };
	}

	function escapeAttr(value) {
		var str = String(value || '');
		return window.CSS && typeof window.CSS.escape === 'function' ? window.CSS.escape(str) : str.replace(/["\\]/g, '\\$&');
	}

	function initDetail() {
		/* ---------- Full detail page (views/admin/enquiries/detail.php) ---------- */
		var detailScope = document.querySelector('[data-enquiry-reply-scope]');
		if (!detailScope) { return; }
		wireReplyControls(detailScope, {
			email: detailScope.getAttribute('data-mailto-email') || '',
			subject: detailScope.getAttribute('data-mailto-subject') || '',
			limit: parseInt(detailScope.getAttribute('data-mailto-limit'), 10) || DEFAULT_MAILTO_LIMIT,
		});

		var detailOfflineHint = detailScope.querySelector('[data-offline-hint]');
		var syncDetailOffline = function () {
			var offline = navigator.onLine === false;
			if (detailOfflineHint) { detailOfflineHint.hidden = !offline; }
			detailScope.querySelectorAll('[data-online-only]').forEach(function (btn) {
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
		};
		window.addEventListener('online', syncDetailOffline);
		window.addEventListener('offline', syncDetailOffline);
		syncDetailOffline();
	}

	function initInbox() {
		/* ---------- Inbox list + shared right-hand side panel (views/admin/enquiries/list.php) ---------- */
		var inboxEl = document.querySelector('[data-enquiries-inbox]');
		var panelEl = document.getElementById('enquiry-panel');
		if (!inboxEl || !panelEl || !window.TaleaSidePanel) { return; }
		var panel = window.TaleaSidePanel.for(panelEl);
		var panelUrl = inboxEl.getAttribute('data-panel-url') || '';
		var activeFilter = inboxEl.getAttribute('data-filter') || 'open';
		var mailtoLimit = parseInt(inboxEl.getAttribute('data-mailto-limit'), 10) || DEFAULT_MAILTO_LIMIT;
		var currentId = '';
		var currentData = null;
		var loadSeq = 0;
		var autosaveTimer = null;

		function clearAutosaveTimer() {
			if (autosaveTimer !== null) {
				window.clearTimeout(autosaveTimer);
				autosaveTimer = null;
			}
		}

		panel.configure({
			onClose: function () {
				clearAutosaveTimer();
				currentId = '';
				currentData = null;
			},
		});

		function buildPanelUrl(id) {
			var sep = panelUrl.indexOf('?') >= 0 ? '&' : '?';
			return panelUrl + sep + 'id=' + encodeURIComponent(id);
		}

		function postJson(url, data) {
			return fetch(url, {
				method: 'POST',
				body: data,
				credentials: 'same-origin',
				headers: { Accept: 'application/json' },
			}).then(function (r) {
				return r.json().catch(function () { return {}; }).then(function (json) {
					if (!r.ok) {
						var err = new Error(json.error || T('Saving failed.'));
						err.status = r.status;
						throw err;
					}
					return json;
				});
			});
		}

		function saveDraft(data, replyValue, stateEl) {
			if (!data || !data.triage_url || panel.isOffline() || document.querySelector('dialog[open]')) {
				return Promise.resolve();
			}
			clearAutosaveTimer();
			if (stateEl) { stateEl.textContent = T('Saving…'); }
			var fd = new FormData();
			fd.append('_csrf', data.csrf || '');
			fd.append('id', data.id);
			fd.append('suggested_reply', replyValue);
			fd.append('autosave', '1');
			return postJson(data.triage_url, fd).then(function () {
				if (currentId !== data.id) { return; }
				data.suggested_reply = replyValue;
				panel.resetDirty();
				panel.clearError();
				if (stateEl) { stateEl.textContent = T('Saved'); }
			}).catch(function (err) {
				if (currentId !== data.id) { return; }
				if (stateEl) { stateEl.textContent = ''; }
				panel.setInlineError(err.message || T('Saving failed.'), {
					retryLabel: T('Save again'),
					onRetry: function () { saveDraft(data, replyValue, stateEl); },
				});
			});
		}

		function updateListAfterStatus(res, changedId, newStatus) {
			var h1 = document.querySelector('.page-title h1');
			if (h1 && res.headline) {
				h1.textContent = res.headline;
			}
			if (res.counts) {
				var map = {
					open: res.counts.todo,
					waiting: res.counts.waiting,
					spam: res.counts.spam,
					trash: res.counts.trash,
				};
				Object.keys(map).forEach(function (key) {
					var badge = inboxEl.querySelector('[data-enquiry-tab-count="' + key + '"]');
					if (badge && typeof map[key] === 'number') {
						badge.textContent = String(map[key]);
					}
				});
			}

			var row = inboxEl.querySelector('tr[data-enquiry-row="' + escapeAttr(changedId) + '"]');
			var leavesTab = (activeFilter === 'open' && newStatus !== 0 && newStatus !== 1)
				|| (activeFilter === 'waiting' && newStatus !== 3)
				|| (activeFilter === 'resolved' && newStatus !== 2);
			var nextFocus = null;
			if (row && leavesTab) {
				var nextRow = row.nextElementSibling || row.previousElementSibling;
				if (nextRow) {
					nextFocus = nextRow.querySelector('[data-enquiry-open]');
				}
				row.remove();
			}

			var tbody = inboxEl.querySelector('[data-enquiries-list] tbody');
			if (tbody && tbody.querySelectorAll('tr').length === 0) {
				var wrap = tbody.closest('.tab-wrap');
				if (wrap) {
					var empty = document.createElement('div');
					empty.className = 'enquiries-empty';
					empty.setAttribute('data-enquiries-empty', '');
					empty.setAttribute('tabindex', '-1');
					var p = document.createElement('p');
					p.className = 'enquiries-empty-title';
					p.textContent = activeFilter === 'open' ? T('Nobody is waiting for you') : T('No enquiries here.');
					empty.appendChild(p);
					wrap.replaceWith(empty);
					nextFocus = empty;
				}
				var selBar = inboxEl.querySelector('.selection-bar');
				if (selBar) { selBar.hidden = true; }
			}

			return nextFocus;
		}

		function applyStatus(data, targetStatus, triggerBtn) {
			if (panel.isOffline()) {
				panel.syncOffline();
				return;
			}
			clearAutosaveTimer();
			if (triggerBtn) { triggerBtn.disabled = true; }
			panel.clearError();

			var fd = new FormData();
			fd.append('_csrf', data.csrf || '');
			fd.append('enquiry_id', data.id);
			fd.append('status', String(targetStatus));
			postJson(data.status_url, fd).then(function (res) {
				if (currentId !== data.id) { return; }
				var nextFocus = updateListAfterStatus(res, data.id, targetStatus);
				panel.resetDirty();
				panel.announce(res.message || T('Saved.'));
				panel.close({ force: true, returnFocus: !nextFocus });
				if (nextFocus && nextFocus.isConnected) {
					nextFocus.focus();
				}
			}).catch(function (err) {
				if (triggerBtn) { triggerBtn.disabled = false; }
				panel.syncOffline();
				panel.setInlineError(err.message || T('Could not update the status.'), {
					retryLabel: T('Try again'),
					onRetry: function () { applyStatus(data, targetStatus, triggerBtn); },
				});
			});
		}

		function renderEnquiry(data) {
			currentData = data;
			var subtitle = data.email || data.waiting_text || '';
			panel.setTitle(data.sender || T('Enquiry'), subtitle);

			var html = '<form class="enquiry-panel-form" data-track-dirty>';
			if (data.message) {
				html += '<blockquote class="enquiry-panel-quote" dir="auto">' + escapeHtml(data.message).replace(/\r\n|\r|\n/g, '<br>') + '</blockquote>';
			}
			html += '<div class="enquiry-panel-meta">';
			if (data.waiting_text && data.status !== 2) {
				html += '<span class="enquiries-wait' + (data.waiting_urgent ? ' enquiries-wait-urgent' : '') + '">' + escapeHtml(data.waiting_text) + '</span>';
			} else if (data.created_label) {
				html += '<span>' + escapeHtml(data.created_label) + '</span>';
			}
			if (data.detail_url) {
				html += '<a class="quiet-link" href="' + escapeHtml(data.detail_url) + '">' + escapeHtml(T('All details')) + '</a>';
			}
			html += '</div>';

			if (Array.isArray(data.details) && data.details.length > 0) {
				html += '<details class="enquiry-panel-details"><summary>' + escapeHtml(T('Further details')) + '</summary><dl class="enquiry-panel-dl">';
				data.details.forEach(function (d) {
					html += '<dt>' + escapeHtml(d.label) + '</dt><dd>';
					if (d.attachment_url) {
						html += '<a href="' + escapeHtml(d.attachment_url) + '">' + escapeHtml(d.value) + '</a>';
					} else {
						html += escapeHtml(d.value || '—');
					}
					html += '</dd>';
				});
				html += '</dl></details>';
			}

			if (!data.anonymised) {
				if (Array.isArray(data.templates) && data.templates.length > 0) {
					html += '<div class="enquiry-panel-field">'
						+ '<label for="enquiry-panel-template">' + escapeHtml(T('Template')) + '</label>'
						+ '<select id="enquiry-panel-template" data-reply-template>'
						+ '<option value="">' + escapeHtml(T('Choose a template')) + '</option>';
					data.templates.forEach(function (tpl) {
						html += '<option value="' + escapeHtml(tpl.id) + '" data-reply-text="' + escapeHtml(tpl.body) + '">' + escapeHtml(tpl.name) + '</option>';
					});
					html += '</select></div>';
				} else if (data.can_write_replies && data.replies_url) {
					html += '<p class="enquiry-panel-no-templates"><a class="quiet-link" href="' + escapeHtml(data.replies_url) + '">' + escapeHtml(T('Manage saved replies')) + '</a></p>';
				}

				html += '<div class="enquiry-panel-field">'
					+ '<div class="enquiry-panel-field-head">'
					+ '<label for="enquiry-panel-reply">' + escapeHtml(T('Reply')) + '</label>'
					+ '<span class="enquiry-panel-saved" data-panel-autosave-state aria-live="polite"></span>'
					+ '</div>'
					+ '<textarea id="enquiry-panel-reply" class="textbox enquiry-panel-textarea" name="suggested_reply" rows="8" data-mailto-body data-side-panel-focus>' + escapeHtml(data.suggested_reply || '') + '</textarea>'
					+ '<p class="enquiry-panel-help">' + escapeHtml(T('You send the email in your email app.')) + '</p>'
					+ '</div>';

				html += '<div class="enquiry-panel-secondary">'
					+ '<button type="button" class="navigation" data-copy-reply>' + escapeHtml(T('Copy reply')) + '</button>';
				if (data.status === 3) {
					html += '<button type="button" class="navigation" data-enquiry-status="1" data-requires-online>' + escapeHtml(T('Customer answered')) + '</button>';
				} else if (data.status !== 2) {
					html += '<button type="button" class="navigation" data-enquiry-status="3" data-requires-online>' + escapeHtml(T('Waiting for the customer')) + '</button>';
				}
				html += '</div>';
				html += '<p class="enquiry-panel-hint" role="status" data-mailto-hint hidden></p>';
			}
			html += '</form>';

			var footStart = data.status === 2
				? '<button type="button" class="navigation" data-enquiry-status="1" data-requires-online>' + escapeHtml(T('Reopen')) + '</button>'
				: '<button type="button" class="navigation" data-enquiry-status="2" data-requires-online>' + escapeHtml(T('Mark as answered')) + '</button>';
			var footEnd = '';
			if (data.email && !data.anonymised) {
				var initialMailto = buildMailto(data.email, data.subject, data.suggested_reply || '', mailtoLimit);
				if (initialMailto.href !== '') {
					footEnd = '<a class="btn" href="' + escapeHtml(initialMailto.href) + '" data-mailto-open>' + escapeHtml(T('Open in email')) + '</a>';
				}
			}

			panel.setBody(html);
			panel.setFooter(footStart, footEnd);

			var form = panel.bodyEl ? panel.bodyEl.querySelector('form') : null;
			if (form) {
				form.addEventListener('submit', function (e) { e.preventDefault(); });
				panel.trackForm(form);
			}

			var stateEl = panel.bodyEl ? panel.bodyEl.querySelector('[data-panel-autosave-state]') : null;
			var scheduleAutosave = function (val) {
				clearAutosaveTimer();
				if (panel.isOffline()) { return; }
				autosaveTimer = window.setTimeout(function () {
					autosaveTimer = null;
					if (currentId !== data.id || !panel.isOpen()) { return; }
					if (document.querySelector('dialog[open]')) {
						scheduleAutosave(val);
						return;
					}
					saveDraft(data, val, stateEl);
				}, 1000);
			};
			wireReplyControls(panel.el, {
				email: data.email || '',
				subject: data.subject || '',
				limit: mailtoLimit,
				onInput: function (val) {
					if (stateEl) { stateEl.textContent = ''; }
					scheduleAutosave(val);
				},
				onTemplateApplied: function (val) {
					if (!panel.isOffline()) {
						saveDraft(data, val, stateEl);
					}
				},
				onCopy: function () {
					panel.announce(T('Reply copied.'));
				},
			});

			panel.el.querySelectorAll('[data-enquiry-status]').forEach(function (btn) {
				btn.addEventListener('click', function () {
					var targetStatus = parseInt(btn.getAttribute('data-enquiry-status'), 10);
					applyStatus(data, targetStatus, btn);
				});
			});

			panel.focusInside();
		}

		function openEnquiry(id, opener, row) {
			if (!id) { return; }
			var proceed = function () {
				clearAutosaveTimer();
				currentId = id;
				var seq = ++loadSeq;
				var senderTitle = (row && row.querySelector('.enquiries-sender')) ? row.querySelector('.enquiries-sender').textContent.trim() : T('Enquiry');
				panel.open({
					opener: opener,
					row: row || null,
					title: senderTitle,
					subtitle: '',
					focus: false,
				});
				panel.setLoading(T('Loading enquiry…'));
				panel.focusInside();

				fetch(buildPanelUrl(id), {
					credentials: 'same-origin',
					headers: { Accept: 'application/json' },
				}).then(function (r) {
					return r.json().catch(function () { return {}; }).then(function (json) {
						if (!r.ok) {
							var err = new Error(json.error || T('The enquiry could not be loaded.'));
							err.status = r.status;
							throw err;
						}
						return json;
					});
				}).then(function (json) {
					if (seq !== loadSeq || !panel.isOpen()) { return; }
					renderEnquiry(json);
				}).catch(function (err) {
					if (seq !== loadSeq || !panel.isOpen()) { return; }
					panel.setLoadError(
						err.message || T('The enquiry could not be loaded.'),
						T('Reload'),
						function () { openEnquiry(id, opener, row); }
					);
				});
			};

			if (panel.isOpen() && currentId !== id) {
				panel.confirmDiscard(proceed);
			} else {
				proceed();
			}
		}

		inboxEl.addEventListener('click', function (e) {
			var trigger = e.target.closest('[data-enquiry-open]');
			if (trigger) {
				if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) { return; }
				e.preventDefault();
				var id = trigger.getAttribute('data-enquiry-open');
				openEnquiry(id, trigger, trigger.closest('tr[data-enquiry-row]'));
				return;
			}
			// Clicking a row outside interactive controls opens that enquiry in the panel.
			var row = e.target.closest('tr[data-enquiry-row]');
			if (!row || e.target.closest('a, button, input, label, form, summary, [popover]')) { return; }
			var rowTrigger = row.querySelector('[data-enquiry-open]');
			if (!rowTrigger) { return; }
			openEnquiry(rowTrigger.getAttribute('data-enquiry-open'), rowTrigger, row);
		});

		var initialOpenId = inboxEl.getAttribute('data-open-id');
		if (initialOpenId) {
			var initialRow = inboxEl.querySelector('tr[data-enquiry-row="' + escapeAttr(initialOpenId) + '"]');
			var initialTrigger = initialRow ? initialRow.querySelector('[data-enquiry-open]') : null;
			openEnquiry(initialOpenId, initialTrigger, initialRow);
		}
	}

	var initialized = false;
	function init() {
		if (initialized) { return; }
		initialized = true;
		initDetail();
		initInbox();
	}

	if (window.TaleaSidePanel) {
		init();
	} else {
		document.addEventListener('DOMContentLoaded', init);
	}

	window.TaleaEnquiries = {
		isValidEmail: isValidEmail,
		mailtoAddress: mailtoAddress,
		buildMailto: buildMailto,
	};
})();
