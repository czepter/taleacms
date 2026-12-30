/* Talea – Pages screen right-hand side panel (TALEA-205). Saves solely via Pages::actionSettingsSave(). */

(function () {
	'use strict';

	function init() {
	var panelEl = document.querySelector('[data-pages-panel]');
	if (!panelEl || !window.TaleaSidePanel) { return; }

	var T = function (s) { return typeof window.T === 'function' ? window.T(s) : s; };
	var panelEndpoint = panelEl.getAttribute('data-pages-panel') || '';
	var saveEndpoint = panelEl.getAttribute('data-pages-save') || '';
	var listStatus = panelEl.getAttribute('data-pages-status') || '';
	var gapCount = parseInt(panelEl.getAttribute('data-pages-gap-count') || '0', 10) || 0;
	var adminUrl = document.documentElement.getAttribute('data-admin-url') || 'admin.php';
	var accountId = document.documentElement.getAttribute('data-account') || '';

	var currentId = '';
	var currentPage = null;
	var requestSeq = 0;
	var saving = false;

	function escapeHtml(text) {
		return String(text == null ? '' : text)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	function formatText(template) {
		var args = Array.prototype.slice.call(arguments, 1);
		var index = 0;
		return String(template).replace(/%[sd]/g, function () {
			return args[index] !== undefined ? String(args[index++]) : '';
		});
	}

	function buildUrl(base, params) {
		var url = new URL(base, window.location.origin);
		Object.keys(params).forEach(function (key) {
			if (params[key] === '' || params[key] === null || params[key] === undefined) {
				url.searchParams.delete(key);
			} else {
				url.searchParams.set(key, String(params[key]));
			}
		});
		return url.pathname + url.search;
	}

	function syncUrlPanel(id) {
		if (!window.history || !window.history.replaceState) { return; }
		var url = new URL(window.location.href);
		if (id) {
			url.searchParams.set('panel', id);
		} else {
			url.searchParams.delete('panel');
		}
		window.history.replaceState(null, '', url.pathname + url.search + url.hash);
	}

	function rowFor(id) {
		return document.querySelector('tr[data-page-row="' + CSS.escape(id) + '"]');
	}

	function nextGapRow(afterId) {
		var rows = Array.prototype.slice.call(document.querySelectorAll('tr[data-page-row]'));
		var startIndex = rows.findIndex(function (r) { return r.getAttribute('data-page-row') === afterId; });
		if (startIndex < 0) { return null; }
		for (var i = startIndex + 1; i < rows.length; i++) {
			if (rows[i].getAttribute('data-page-has-gaps') === '1') {
				return rows[i];
			}
		}
		for (var j = 0; j < startIndex; j++) {
			if (rows[j].getAttribute('data-page-has-gaps') === '1') {
				return rows[j];
			}
		}
		return null;
	}

	function composeSerpTitle(title, seoTitle, siteName, separator) {
		var chosen = (seoTitle && seoTitle.trim() !== '') ? seoTitle.trim() : title.trim();
		if (!chosen) { return siteName || ''; }
		if (!siteName || chosen.toLowerCase().indexOf(siteName.toLowerCase()) !== -1) {
			return chosen;
		}
		return chosen + ' ' + (separator || '–') + ' ' + siteName;
	}

	function updateHeadlineAndTabCount(delta) {
		if (!delta) { return; }
		gapCount = Math.max(0, gapCount + delta);
		panelEl.setAttribute('data-pages-gap-count', String(gapCount));

		// Update the "With gaps" tab badge
		document.querySelectorAll('.pages-toolbar .list-tabs a').forEach(function (link) {
			if (link.href.indexOf('status=gaps') !== -1) {
				var badge = link.querySelector('.list-tab-count');
				if (badge) { badge.textContent = String(gapCount); }
			}
		});

		// Update main heading
		var h1 = document.querySelector('.page-title h1');
		if (h1) {
			if (gapCount <= 0) {
				h1.textContent = T('Pages');
			} else if (gapCount === 1) {
				h1.textContent = T('1 page is missing something');
			} else {
				h1.textContent = formatText(T('%d pages are missing something'), gapCount);
			}
		}
	}

	function updateEmptyGapsState() {
		if (listStatus !== 'gaps') { return; }
		var remaining = document.querySelectorAll('tr[data-page-row][data-page-has-gaps="1"]').length;
		var listWrap = document.querySelector('[data-pages-list-wrap]');
		var emptyBox = document.querySelector('[data-pages-empty]');
		if (remaining === 0 && listWrap && emptyBox) {
			listWrap.hidden = true;
			emptyBox.hidden = false;
		}
	}

	function updateRowFromPage(page) {
		var row = rowFor(page.public_id);
		if (!row) { return; }
		var hadGaps = row.getAttribute('data-page-has-gaps') === '1';
		var hasGaps = Array.isArray(page.gaps) && page.gaps.length > 0;
		row.setAttribute('data-page-title', page.title || '');
		row.setAttribute('data-page-has-gaps', hasGaps ? '1' : '0');

		var trigger = row.querySelector('[data-page-panel]');
		if (trigger) {
			trigger.textContent = page.title || '';
			trigger.setAttribute('title', page.title || '');
		}
		var gapCell = row.querySelector('[data-page-gaps]');
		if (gapCell) {
			if (page.gap_summary) {
				gapCell.textContent = page.gap_summary;
			} else {
				gapCell.innerHTML = '<span class="pages-gap-ok">' + escapeHtml(T('Complete')) + '</span>';
			}
		}
		if (hadGaps !== hasGaps) {
			updateHeadlineAndTabCount(hasGaps ? 1 : -1);
		}
	}

	var controller = window.TaleaSidePanel.attach(panelEl, {
		onClose: function () {
			currentId = '';
			currentPage = null;
			syncUrlPanel('');
			updateEmptyGapsState();
		},
	});

	function bindPanelForm(form, pageMeta) {
		if (!form) { return; }
		controller.trackForm(form);

		var descInput = form.querySelector('#pp-description');
		var titleInput = form.querySelector('#pp-title');
		var countEl = panelEl.querySelector('[data-panel-char-count]');
		var serpEl = panelEl.querySelector('[data-panel-serp]');
		var serpTitleEl = panelEl.querySelector('[data-panel-serp-title]');
		var serpDescEl = panelEl.querySelector('[data-panel-serp-desc]');

		var siteName = pageMeta ? pageMeta.site_name : (serpEl ? serpEl.getAttribute('data-site-name') || '' : '');
		var separator = pageMeta ? pageMeta.title_separator : (serpEl ? serpEl.getAttribute('data-separator') || '–' : '–');
		var seoTitle = pageMeta ? pageMeta.seo_title : (serpEl ? serpEl.getAttribute('data-seo-title') || '' : '');

		function updateLivePreview() {
			if (descInput) {
				var len = Array.from(descInput.value).length;
				if (countEl) {
					countEl.textContent = formatText(T('%d of %d characters'), len, 160);
					countEl.classList.toggle('is-over', len > 160);
				}
				if (serpDescEl) {
					var trimmedDesc = descInput.value.trim();
					serpDescEl.textContent = trimmedDesc !== '' ? trimmedDesc : T('Without a description, Google picks a snippet itself.');
					serpDescEl.classList.toggle('is-empty', trimmedDesc === '');
				}
			}
			if (titleInput && serpTitleEl) {
				serpTitleEl.textContent = composeSerpTitle(titleInput.value, seoTitle, siteName, separator);
			}
		}

		if (descInput) { descInput.addEventListener('input', updateLivePreview); }
		if (titleInput) { titleInput.addEventListener('input', updateLivePreview); }

		var editorLink = panelEl.querySelector('[data-panel-editor-link]');
		if (editorLink) {
			editorLink.addEventListener('click', function (e) {
				if (!controller.isDirty()) { return; }
				e.preventDefault();
				var href = editorLink.href;
				controller.confirmDiscard(function () {
					window.location.href = href;
				});
			});
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			submitPanelForm(form);
		});
	}

	function renderPage(page, focusTarget) {
		currentId = page.public_id;
		currentPage = page;
		var canEdit = !!page.can_edit;
		var dirAttr = page.dir === 'rtl' ? ' dir="rtl"' : '';
		var readonlyAttr = canEdit ? '' : ' readonly aria-readonly="true"';
		var desc = page.description || '';
		var descLen = Array.from(desc).length;
		var subClass = page.status_kind === 'live' ? 'is-ok' : 'is-warn';

		controller.setTitle(page.title || '', page.status_label || '', subClass);

		var noteHtml = !canEdit
			? '<p class="pages-panel-note pages-panel-note-readonly">' + escapeHtml(T('View only – you cannot edit published pages.')) + '</p>'
			: (page.visible
				? '<p class="pages-panel-note">' + escapeHtml(T('This page is published. Saved changes go live immediately.')) + '</p>'
				: '<p class="pages-panel-note">' + escapeHtml(T('This page is hidden. Changes are not visible to visitors yet.')) + '</p>');

		var placeholdersHtml = '';
		if (Array.isArray(page.placeholders) && page.placeholders.length > 0) {
			placeholdersHtml = '<div class="pages-panel-placeholders">'
				+ '<strong>' + escapeHtml(T('Placeholders in square brackets')) + '</strong>'
				+ '<p>' + escapeHtml(formatText(T('Replace %s in the editor.'), page.placeholders.join(', '))) + '</p>'
				+ '</div>';
		}

		var serpDesc = (page.serp_description || '').trim();
		var bodyHtml = noteHtml
			+ placeholdersHtml
			+ '<div class="pages-panel-group">'
			+ '<span class="pages-panel-label">' + escapeHtml(T('Roughly how it looks on Google')) + '</span>'
			+ '<div class="pages-panel-serp" data-panel-serp>'
			+ '<span class="pages-panel-serp-title" data-panel-serp-title' + dirAttr + '>' + escapeHtml(page.serp_title || '') + '</span>'
			+ '<span class="pages-panel-serp-desc' + (serpDesc === '' ? ' is-empty' : '') + '" data-panel-serp-desc' + dirAttr + '>'
			+ escapeHtml(serpDesc !== '' ? serpDesc : T('Without a description, Google picks a snippet itself.'))
			+ '</span></div></div>'
			+ '<form class="pages-panel-form" id="pages-panel-form" method="post" action="' + escapeHtml(saveEndpoint) + '" data-track-dirty>'
			+ '<input type="hidden" name="_csrf" value="' + escapeHtml(page.csrf || '') + '">'
			+ '<input type="hidden" name="id" value="' + escapeHtml(page.public_id) + '">'
			+ '<input type="hidden" name="tab" value="panel">'
			+ '<input type="hidden" name="expected_updated_at" value="' + escapeHtml(page.updated_at || '') + '">'
			+ '<div class="pages-panel-field">'
			+ '<label class="pages-panel-label" for="pp-description">' + escapeHtml(T('Description')) + '</label>'
			+ '<textarea class="textbox pages-panel-input" id="pp-description" name="description" rows="4" maxlength="300" placeholder="' + escapeHtml(T('What will visitors find on this page?')) + '"' + readonlyAttr + (canEdit ? ' data-side-panel-focus' : '') + dirAttr + '>' + escapeHtml(desc) + '</textarea>'
			+ '<p class="pages-panel-hint' + (descLen > 160 ? ' is-over' : '') + '" data-panel-char-count>' + escapeHtml(formatText(T('%d of %d characters'), descLen, 160)) + '</p>'
			+ '</div>'
			+ '<div class="pages-panel-field">'
			+ '<label class="pages-panel-label" for="pp-keywords">' + escapeHtml(T('Search term')) + '</label>'
			+ '<input class="textfield pages-panel-input" id="pp-keywords" type="text" name="focus_keywords" maxlength="500" value="' + escapeHtml(page.focus_keywords || '') + '" placeholder="' + escapeHtml(T('e.g. wedding photographer Jena')) + '"' + readonlyAttr + dirAttr + '>'
			+ '</div>'
			+ '<div class="pages-panel-field">'
			+ '<label class="pages-panel-label" for="pp-title">' + escapeHtml(T('Page title')) + '</label>'
			+ '<input class="textfield pages-panel-input" id="pp-title" type="text" name="title" maxlength="200" value="' + escapeHtml(page.title || '') + '" required' + readonlyAttr + dirAttr + '>'
			+ '</div>'
			+ '</form>';

		var footStartHtml = '';
		var footEndHtml = '';
		if (canEdit) {
			var nextRow = nextGapRow(page.public_id);
			var nextId = nextRow ? nextRow.getAttribute('data-page-row') || '' : '';
			var nextTitle = nextRow ? nextRow.getAttribute('data-page-title') || '' : '';
			var saveLabel = nextTitle !== '' ? formatText(T('Save, next: %s'), nextTitle) : T('Save');
			footStartHtml = '<a class="pages-panel-editor-link" href="' + escapeHtml(page.editor_url || '') + '" data-panel-editor-link>' + escapeHtml(T('Open in editor')) + '</a>';
			footEndHtml = '<button class="btn" type="submit" form="pages-panel-form" data-requires-online data-panel-save data-next-id="' + escapeHtml(nextId) + '">' + escapeHtml(saveLabel) + '</button>';
		} else {
			footEndHtml = '<button class="navigation" type="button" data-side-panel-close>' + escapeHtml(T('Close')) + '</button>';
		}

		controller.clearError();
		controller.setBody(bodyHtml);
		controller.setFooter(footStartHtml, footEndHtml);

		var form = panelEl.querySelector('#pages-panel-form');
		bindPanelForm(form, page);
		controller.focusInside(focusTarget || (canEdit ? '[data-side-panel-focus]' : '[data-side-panel-title]'));
	}

	function loadPage(id, openerEl, rowEl) {
		var seq = ++requestSeq;
		var rowTitle = rowEl ? rowEl.getAttribute('data-page-title') || '' : '';
		currentId = id;
		syncUrlPanel(id);

		controller.open({
			opener: openerEl,
			row: rowEl,
			title: rowTitle || T('Page'),
			subtitle: '',
			focus: '[data-side-panel-title]',
		});
		controller.setLoading(T('Loading page details…'));

		fetch(buildUrl(panelEndpoint, { id: id }), {
			method: 'GET',
			credentials: 'same-origin',
			headers: { Accept: 'application/json' },
		})
			.then(function (res) {
				if (!res.ok) { throw new Error('HTTP ' + res.status); }
				return res.json();
			})
			.then(function (data) {
				if (seq !== requestSeq || !controller.isOpen()) { return; }
				if (!data || !data.ok || !data.page) { throw new Error('Invalid payload'); }
				renderPage(data.page);
			})
			.catch(function () {
				if (seq !== requestSeq || !controller.isOpen()) { return; }
				controller.setLoadError(T('The pages could not be loaded.'), T('Reload'), function () {
					loadPage(id, openerEl, rowEl);
				});
			});
	}

	function refreshCsrfAndRetry(form, saveBtn) {
		fetch(buildUrl(adminUrl, { action: 'token' }), {
			method: 'GET',
			credentials: 'same-origin',
			headers: { Accept: 'application/json' },
		})
			.then(function (res) { return res.ok ? res.json() : null; })
			.then(function (data) {
				if (data && data.csrf && (!accountId || data.user === accountId)) {
					var csrfInput = form.querySelector('input[name="_csrf"]');
					if (csrfInput) { csrfInput.value = data.csrf; }
					saving = false;
					submitPanelForm(form, true);
					return;
				}
				handleSaveError(T('Your session expired. Sign in again in a new tab, then save again.'), saveBtn);
			})
			.catch(function () {
				handleSaveError(T('Saving failed. Your entries are still here.'), saveBtn);
			});
	}

	function handleSaveError(message, saveBtn, extraOpts) {
		saving = false;
		panelEl.removeAttribute('aria-busy');
		controller.setInlineError(message, extraOpts);
		if (saveBtn) {
			saveBtn.textContent = T('Save again');
			if (!controller.isOffline()) {
				saveBtn.disabled = false;
				saveBtn.removeAttribute('aria-disabled');
			}
		}
		controller.announce(message);
	}

	function submitPanelForm(form, isRetry) {
		if (saving || controller.isOffline()) { return; }
		if (typeof form.reportValidity === 'function' && !form.reportValidity()) { return; }

		var saveBtn = panelEl.querySelector('[data-panel-save]');
		var nextId = saveBtn ? saveBtn.getAttribute('data-next-id') || '' : '';
		saving = true;
		controller.clearError();
		panelEl.setAttribute('aria-busy', 'true');
		if (saveBtn) {
			saveBtn.disabled = true;
			saveBtn.setAttribute('aria-disabled', 'true');
		}
		controller.announce(T('Saving…'));

		var body = new FormData(form);
		fetch(form.action || saveEndpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { Accept: 'application/json' },
			body: body,
		})
			.then(function (res) {
				var refused = res.headers.get('X-Talea-Refused') || '';
				if (refused === 'form-token' && !isRetry) {
					refreshCsrfAndRetry(form, saveBtn);
					return null;
				}
				if (refused === 'signed-out' || res.status === 401) {
					handleSaveError(T('Your session expired. Sign in again in a new tab, then save again.'), saveBtn);
					return null;
				}
				return res.json()
					.catch(function () { return null; })
					.then(function (data) { return { status: res.status, ok: res.ok, data: data }; });
			})
			.then(function (result) {
				if (!result) { return; }
				var data = result.data || {};
				if (result.status === 409) {
					handleSaveError(
						data.error || T('This page was changed elsewhere in the meantime. Reload to see the current state.'),
						saveBtn,
						{
							retryLabel: T('Reload'),
							onRetry: function () {
								var id = currentId;
								var row = rowFor(id);
								controller.resetDirty();
								loadPage(id, row ? row.querySelector('[data-page-panel]') : null, row);
							},
						}
					);
					return;
				}
				if (!result.ok || !data.ok || !data.page) {
					handleSaveError(data.error || T('Saving failed. Your entries are still here.'), saveBtn);
					return;
				}

				saving = false;
				panelEl.removeAttribute('aria-busy');
				currentPage = data.page;

				var updatedInput = form.querySelector('input[name="expected_updated_at"]');
				if (updatedInput) { updatedInput.value = data.page.updated_at || ''; }
				var csrfInput = form.querySelector('input[name="_csrf"]');
				if (csrfInput && data.page.csrf) { csrfInput.value = data.page.csrf; }

				controller.resetDirty();
				updateRowFromPage(data.page);
				controller.announce(data.message || T('Saved.'));

				var nextRow = nextId ? rowFor(nextId) : null;
				if (nextRow && nextRow.getAttribute('data-page-has-gaps') === '1') {
					loadPage(nextId, nextRow.querySelector('[data-page-panel]'), nextRow);
					return;
				}

				// Stay on the saved page cleanly, updating its title/status and Save button label
				renderPage(data.page, '[data-side-panel-title]');
				controller.announce(data.message || T('Saved.'));
				updateEmptyGapsState();
			})
			.catch(function () {
				handleSaveError(T('Saving failed. Your entries are still here.'), saveBtn);
			});
	}

	// Clicking a page title or anywhere on a page row opens the side panel (with unsaved-changes guard)
	document.addEventListener('click', function (e) {
		var trigger = e.target.closest('[data-page-panel]');
		var row = trigger ? trigger.closest('tr[data-page-row]') : e.target.closest('tr[data-page-row]');
		if (!row) { return; }
		if (!trigger && e.target.closest('a, button, input, label, select, textarea, dialog, [popover]')) { return; }
		if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) { return; }

		var id = (trigger && trigger.getAttribute('data-page-panel')) || row.getAttribute('data-page-row');
		if (!id) { return; }
		e.preventDefault();

		var openerEl = trigger || row.querySelector('[data-page-panel]');
		if (controller.isOpen() && currentId === id) {
			controller.focusInside();
			return;
		}
		controller.confirmDiscard(function () {
			loadPage(id, openerEl, row);
		});
	});

	// Hydrate a server-rendered open panel (?panel=<id>)
	if (controller.isOpen()) {
		var serverForm = panelEl.querySelector('#pages-panel-form');
		if (serverForm) {
			var idField = serverForm.querySelector('input[name="id"]');
			if (idField) {
				currentId = idField.value;
				var activeRow = rowFor(currentId);
				if (activeRow) { controller.setSelectedRow(activeRow); }
			}
			bindPanelForm(serverForm, null);
		}
	}
	}

	if (window.TaleaSidePanel) {
		init();
	} else {
		document.addEventListener('DOMContentLoaded', init);
	}
})();
