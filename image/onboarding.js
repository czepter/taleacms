/* Talea – split-screen site onboarding (TALEA-205). No dependencies, CSP script-src 'self' compliant.
 * Syncs unsaved values into the admin session and updates the live preview iframe after every input.
 * Supports PNG/JPG/SVG/WebP temp logo upload, All 14 looks dialog, mobile preview toggle, and cancellable AI requests.
 */
document.addEventListener('DOMContentLoaded', function () {
	'use strict';

	var T = function (s) {
		var dict = window.TALEA_TRANSLATIONS || {};
		return Object.prototype.hasOwnProperty.call(dict, s) ? dict[s] : s;
	};

	var shell = document.querySelector('[data-ob-shell]');
	if (!shell) { return; }

	var pane = shell.querySelector('[data-ob-pane]');
	var stage = shell.querySelector('[data-ob-stage]');
	var frame = shell.querySelector('[data-ob-frame]');
	var iframe = shell.querySelector('[data-ob-preview]');
	var previewStatus = shell.querySelector('[data-ob-preview-status]');
	var previewBase = shell.getAttribute('data-ob-preview-base') || '';
	var lastCss = '';

	// Scale desktop iframe (1200px wide) smoothly into the stage; on mobile render at native width
	var resizeFrame = function () {
		if (!frame || !iframe) { return; }
		var mobile = window.matchMedia('(max-width: 900px)').matches;
		var available = frame.clientWidth;
		if (available <= 0) { return; }
		if (mobile) {
			iframe.style.width = '100%';
			iframe.style.height = '100%';
			iframe.style.transform = '';
			iframe.style.left = '';
			return;
		}
		var targetWidth = 1140;
		var scale = Math.min(1, available / targetWidth);
		iframe.style.width = targetWidth + 'px';
		iframe.style.height = Math.max(frame.clientHeight / scale, 640) + 'px';
		iframe.style.transform = 'scale(' + scale + ')';
		iframe.style.left = Math.max(0, (available - targetWidth * scale) / 2) + 'px';
	};
	if (window.ResizeObserver && frame) {
		new ResizeObserver(resizeFrame).observe(frame);
	}
	window.addEventListener('resize', resizeFrame);
	resizeFrame();

	var injectCss = function (css) {
		if (!iframe || !css) { return false; }
		try {
			var doc = iframe.contentDocument;
			if (!doc || !doc.head) { return false; }
			var style = doc.getElementById('tl-onboarding-preview');
			if (!style) {
				style = doc.createElement('style');
				style.id = 'tl-onboarding-preview';
				doc.head.appendChild(style);
			}
			style.textContent = css;
			return true;
		} catch (e) {
			return false;
		}
	};

	var reloadPreview = function (url) {
		if (!iframe) { return; }
		var target = url || previewBase;
		if (!target) { return; }
		var sep = target.indexOf('?') === -1 ? '?' : '&';
		if (previewStatus) { previewStatus.textContent = T('Updating preview...'); }
		iframe.src = target + sep + '_t=' + Date.now();
	};

	if (iframe) {
		iframe.addEventListener('load', function () {
			if (lastCss) { injectCss(lastCss); }
			if (previewStatus) { previewStatus.textContent = T('Preview updated'); }
		});
	}

	// Mobile view toggle: questions <-> live preview
	var setMobileView = function (view) {
		shell.setAttribute('data-ob-view', view);
		shell.querySelectorAll('[data-ob-mobile-toggle]').forEach(function (btn) {
			var showingPreview = view === 'preview';
			btn.setAttribute('aria-expanded', showingPreview ? 'true' : 'false');
			if (btn.closest('[data-ob-stage]')) {
				btn.textContent = T('Back to questions');
			} else {
				btn.textContent = showingPreview ? T('Back to questions') : T('View preview');
			}
		});
		resizeFrame();
		if (view === 'preview' && stage) {
			var backBtn = stage.querySelector('[data-ob-mobile-toggle]');
			if (backBtn) { backBtn.focus(); }
		} else if (pane) {
			var firstFocus = pane.querySelector('h1, input, select, button');
			if (firstFocus && firstFocus.focus) { firstFocus.focus(); }
		}
	};

	shell.addEventListener('click', function (e) {
		var toggle = e.target.closest('[data-ob-mobile-toggle]');
		if (!toggle) { return; }
		e.preventDefault();
		var next = shell.getAttribute('data-ob-view') === 'preview' ? 'form' : 'preview';
		setMobileView(next);
	});

	// Step form live sync
	var form = shell.querySelector('[data-ob-form]');
	var syncTimer = null;
	var syncController = null;

	var syncPreview = function (cssOnly) {
		if (!form) { return; }
		var url = form.getAttribute('data-ob-state-url');
		if (!url) { return; }
		if (syncController) { syncController.abort(); }
		syncController = new AbortController();
		var body = new FormData(form);
		if (previewStatus) { previewStatus.textContent = T('Updating preview...'); }
		fetch(url, {
			method: 'POST',
			body: body,
			credentials: 'same-origin',
			headers: { 'Accept': 'application/json' },
			signal: syncController.signal
		}).then(function (r) {
			return r.ok ? r.json() : null;
		}).then(function (data) {
			if (!data || !data.ok) { return; }
			if (data.css) { lastCss = data.css; }
			if (cssOnly && data.css && injectCss(data.css)) {
				if (previewStatus) { previewStatus.textContent = T('Preview updated'); }
			} else {
				reloadPreview();
			}
		}).catch(function () {});
	};

	var scheduleSync = function (cssOnly, delay) {
		clearTimeout(syncTimer);
		syncTimer = setTimeout(function () { syncPreview(cssOnly); }, delay);
	};

	if (form) {
		form.addEventListener('input', function (e) {
			if (e.target.matches('[data-ob-logo-input]')) { return; }
			if (e.target.type === 'text') {
				scheduleSync(false, 220);
			}
		});
		form.addEventListener('change', function (e) {
			if (e.target.matches('[data-ob-logo-input]')) { return; }
			if (e.target.tagName === 'SELECT' || e.target.type === 'checkbox') {
				scheduleSync(false, 60);
			}
		});

		// Logo upload & remove (PNG, JPG, SVG, WebP -> temp session storage)
		var logoInput = form.querySelector('[data-ob-logo-input]');
		var logoTrigger = form.querySelector('[data-ob-logo-trigger]');
		var logoActive = form.querySelector('[data-ob-logo-active]');
		var logoThumb = form.querySelector('[data-ob-logo-thumb]');
		var logoFilename = form.querySelector('[data-ob-logo-filename]');
		var logoRemove = form.querySelector('[data-ob-logo-remove]');
		var logoError = form.querySelector('[data-ob-logo-error]');
		var csrfField = form.querySelector('input[name="_csrf"]');

		var showLogoError = function (msg) {
			if (!logoError) { return; }
			logoError.textContent = msg || '';
			logoError.hidden = !msg;
		};

		if (logoTrigger && logoInput) {
			logoTrigger.addEventListener('click', function () {
				logoInput.click();
			});
			logoInput.addEventListener('change', function () {
				var file = logoInput.files && logoInput.files[0];
				if (!file) { return; }
				var ext = (file.name.split('.').pop() || '').toLowerCase();
				if (['png', 'jpg', 'jpeg', 'svg', 'webp'].indexOf(ext) === -1) {
					showLogoError(T('Only PNG, JPG, SVG and WebP files are allowed.'));
					logoInput.value = '';
					return;
				}
				showLogoError('');
				var data = new FormData();
				if (csrfField) { data.append('_csrf', csrfField.value); }
				data.append('logo', file);
				var uploadUrl = form.getAttribute('data-ob-upload-url');
				if (previewStatus) { previewStatus.textContent = T('Updating preview...'); }
				fetch(uploadUrl + (uploadUrl.indexOf('?') === -1 ? '?' : '&') + 'format=json', {
					method: 'POST',
					body: data,
					credentials: 'same-origin',
					headers: { 'Accept': 'application/json' }
				}).then(function (r) {
					return r.json();
				}).then(function (j) {
					if (!j || !j.ok || !j.logo) {
						showLogoError((j && j.error) || T('The logo could not be uploaded.'));
						logoInput.value = '';
						return;
					}
					if (logoThumb) { logoThumb.src = j.logo.url; }
					if (logoFilename) { logoFilename.textContent = j.logo.name; }
					if (logoActive) { logoActive.hidden = false; }
					logoTrigger.hidden = true;
					logoInput.value = '';
					reloadPreview();
				}).catch(function () {
					showLogoError(T('The logo could not be uploaded.'));
					logoInput.value = '';
				});
			});
		}

		if (logoRemove) {
			logoRemove.addEventListener('click', function () {
				showLogoError('');
				var data = new FormData();
				if (csrfField) { data.append('_csrf', csrfField.value); }
				var removeUrl = form.getAttribute('data-ob-remove-url');
				fetch(removeUrl + (removeUrl.indexOf('?') === -1 ? '?' : '&') + 'format=json', {
					method: 'POST',
					body: data,
					credentials: 'same-origin',
					headers: { 'Accept': 'application/json' }
				}).then(function (r) { return r.json(); }).then(function (j) {
					if (!j || !j.ok) { return; }
					if (logoActive) { logoActive.hidden = true; }
					if (logoThumb) { logoThumb.removeAttribute('src'); }
					if (logoFilename) { logoFilename.textContent = ''; }
					if (logoTrigger) { logoTrigger.hidden = false; logoTrigger.focus(); }
					reloadPreview();
				}).catch(function () {});
			});
		}

		// Step 3: Look, accent palettes, button corners, button style, font choice
		var lookInput = form.querySelector('[data-ob-look-input]');
		var paletteInput = form.querySelector('[data-ob-palette-input]');
		var radiusInput = form.querySelector('[data-ob-radius-input]');
		var styleInput = form.querySelector('[data-ob-style-input]');
		var fontInput = form.querySelector('[data-ob-font-input]');
		var looksBox = form.querySelector('[data-ob-looks]');
		var palettesBox = form.querySelector('[data-ob-palettes]');

		var renderPalettes = function (colors, activeIdx) {
			if (!palettesBox) { return; }
			palettesBox.innerHTML = '';
			(colors || []).forEach(function (hex, idx) {
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'ob-pal' + (idx === activeIdx ? ' on' : '');
				btn.setAttribute('data-ob-palette', String(idx));
				btn.setAttribute('aria-pressed', idx === activeIdx ? 'true' : 'false');
				btn.setAttribute('aria-label', T('Colour %d').replace('%d', String(idx + 1)));
				btn.style.background = hex;
				palettesBox.appendChild(btn);
			});
		};

		var selectLook = function (key, meta) {
			if (!lookInput) { return; }
			lookInput.value = key;
			if (paletteInput) { paletteInput.value = '0'; }
			if (looksBox) {
				var existing = looksBox.querySelector('[data-ob-look="' + key + '"]');
				if (!existing && meta) {
					var cards = looksBox.querySelectorAll('[data-ob-look]');
					var slot = cards[cards.length - 1];
					if (slot) {
						slot.setAttribute('data-ob-look', key);
						slot.setAttribute('data-palettes', JSON.stringify(meta.palettes || []));
						var sample = slot.querySelector('.ob-look-sample');
						if (sample) {
							sample.style.background = meta.bg || '';
							sample.style.color = meta.tx || '';
							sample.style.fontFamily = meta.font || '';
						}
						var label = slot.querySelector('.ob-look-name');
						if (label) { label.textContent = meta.name || key; }
						existing = slot;
					}
				}
				looksBox.querySelectorAll('[data-ob-look]').forEach(function (b) {
					var active = b.getAttribute('data-ob-look') === key;
					b.classList.toggle('on', active);
					b.setAttribute('aria-pressed', active ? 'true' : 'false');
				});
				if (existing) {
					try {
						renderPalettes(JSON.parse(existing.getAttribute('data-palettes') || '[]'), 0);
					} catch (e) {}
				}
			}
			var gallery = document.querySelector('[data-ob-gallery]');
			if (gallery) {
				gallery.querySelectorAll('[data-ob-gallery-pick]').forEach(function (b) {
					var active = b.getAttribute('data-ob-gallery-pick') === key;
					b.classList.toggle('on', active);
					b.setAttribute('aria-pressed', active ? 'true' : 'false');
				});
			}
			lastCss = '';
			scheduleSync(false, 20);
		};

		form.addEventListener('click', function (e) {
			var lookBtn = e.target.closest('[data-ob-look]');
			if (lookBtn) {
				selectLook(lookBtn.getAttribute('data-ob-look'));
				return;
			}
			var palBtn = e.target.closest('[data-ob-palette]');
			if (palBtn && paletteInput) {
				var idx = palBtn.getAttribute('data-ob-palette');
				paletteInput.value = idx;
				form.querySelectorAll('[data-ob-palette]').forEach(function (b) {
					var on = b === palBtn;
					b.classList.toggle('on', on);
					b.setAttribute('aria-pressed', on ? 'true' : 'false');
				});
				scheduleSync(true, 20);
				return;
			}
			var radBtn = e.target.closest('[data-ob-button-radius]');
			if (radBtn && radiusInput) {
				radiusInput.value = radBtn.getAttribute('data-ob-button-radius');
				form.querySelectorAll('[data-ob-button-radius]').forEach(function (b) {
					b.setAttribute('aria-pressed', b === radBtn ? 'true' : 'false');
				});
				scheduleSync(true, 20);
				return;
			}
			var styBtn = e.target.closest('[data-ob-button-style]');
			if (styBtn && styleInput) {
				styleInput.value = styBtn.getAttribute('data-ob-button-style');
				form.querySelectorAll('[data-ob-button-style]').forEach(function (b) {
					b.setAttribute('aria-pressed', b === styBtn ? 'true' : 'false');
				});
				scheduleSync(true, 20);
				return;
			}
			var fntBtn = e.target.closest('[data-ob-font-choice]');
			if (fntBtn && fontInput) {
				fontInput.value = fntBtn.getAttribute('data-ob-font-choice');
				form.querySelectorAll('[data-ob-font-choice]').forEach(function (b) {
					b.setAttribute('aria-pressed', b === fntBtn ? 'true' : 'false');
				});
				scheduleSync(true, 20);
			}
		});

		// All 14 looks modal dialog
		var galleryOpen = form.querySelector('[data-ob-gallery-open]');
		var gallery = document.querySelector('[data-ob-gallery]');
		if (galleryOpen && gallery && typeof gallery.showModal === 'function') {
			var closeBtn = gallery.querySelector('[data-ob-gallery-close]');
			galleryOpen.addEventListener('click', function (e) {
				e.preventDefault();
				gallery.showModal();
				var active = gallery.querySelector('[data-ob-gallery-pick][aria-pressed="true"]') || closeBtn;
				if (active && active.focus) { active.focus(); }
			});
			if (closeBtn) {
				closeBtn.addEventListener('click', function () {
					gallery.close();
				});
			}
			gallery.addEventListener('click', function (e) {
				if (e.target === gallery) {
					gallery.close();
					return;
				}
				var pick = e.target.closest('[data-ob-gallery-pick]');
				if (!pick) { return; }
				var palettes = [];
				try { palettes = JSON.parse(pick.getAttribute('data-palettes') || '[]'); } catch (err) {}
				selectLook(pick.getAttribute('data-ob-gallery-pick'), {
					name: pick.getAttribute('data-look-name') || '',
					bg: pick.getAttribute('data-bg') || '',
					tx: pick.getAttribute('data-tx') || '',
					font: pick.getAttribute('data-font') || '',
					palettes: palettes
				});
				gallery.close();
			});
			gallery.addEventListener('close', function () {
				galleryOpen.focus();
			});
		}
	}

	// Cancellable AI form handling (plan, apply, retry_pages) – up to 3 min, preserves inputs on cancel/error
	var bindAiForms = function (root) {
		if (!root) { return; }
		root.querySelectorAll('[data-ob-ai-form]').forEach(function (aiForm) {
			if (aiForm.dataset.obAiBound === '1') { return; }
			aiForm.dataset.obAiBound = '1';
			var container = aiForm.closest('.ob-ai-pane') || root;
			var loading = container.querySelector('[data-ob-ai-loading]');
			var elapsedEl = container.querySelector('[data-ob-ai-elapsed]');
			var cancelBtn = container.querySelector('[data-ob-ai-cancel]');
			var errorBox = container.querySelector('[data-ob-ai-error]');
			var errorText = container.querySelector('[data-ob-ai-error-text]');
			var controller = null;
			var tickTimer = null;
			var timeoutTimer = null;
			var timedOut = false;

			var stopTimers = function () {
				clearInterval(tickTimer);
				clearTimeout(timeoutTimer);
				tickTimer = null;
				timeoutTimer = null;
			};

			var showError = function (msg) {
				if (errorText) { errorText.textContent = msg; }
				if (errorBox) {
					errorBox.hidden = false;
					errorBox.setAttribute('tabindex', '-1');
					errorBox.focus();
				}
			};

			var restoreForm = function () {
				stopTimers();
				if (loading) { loading.hidden = true; }
				aiForm.hidden = false;
				controller = null;
			};

			if (cancelBtn) {
				cancelBtn.addEventListener('click', function () {
					if (controller) {
						timedOut = false;
						controller.abort();
					}
				});
			}

			aiForm.addEventListener('submit', function (e) {
				if (!window.fetch || !window.AbortController) { return; }
				e.preventDefault();
				if (errorBox) { errorBox.hidden = true; }
				aiForm.hidden = true;
				if (loading) { loading.hidden = false; }
				var startedAt = Date.now();
				if (elapsedEl) { elapsedEl.textContent = '0:00'; }
				tickTimer = setInterval(function () {
					var sec = Math.floor((Date.now() - startedAt) / 1000);
					var m = Math.floor(sec / 60);
					var s = sec % 60;
					if (elapsedEl) { elapsedEl.textContent = m + ':' + (s < 10 ? '0' : '') + s; }
				}, 1000);
				if (cancelBtn) { cancelBtn.focus(); }

				controller = new AbortController();
				timedOut = false;
				var maxSec = parseInt(aiForm.getAttribute('data-ob-ai-timeout') || '185', 10);
				timeoutTimer = setTimeout(function () {
					timedOut = true;
					if (controller) { controller.abort(); }
				}, maxSec * 1000);

				var action = aiForm.getAttribute('action') || '';
				var sep = action.indexOf('?') === -1 ? '?' : '&';
				fetch(action + sep + 'format=json', {
					method: 'POST',
					body: new FormData(aiForm),
					credentials: 'same-origin',
					headers: { 'Accept': 'application/json' },
					signal: controller.signal
				}).then(function (r) {
					return r.json().then(function (data) { return { status: r.status, data: data }; });
				}).then(function (res) {
					stopTimers();
					if (!res.data || !res.data.ok) {
						restoreForm();
						showError((res.data && res.data.error) || T('The request failed. Try again or choose a look instead.'));
						return;
					}
					if (pane && res.data.html) {
						var bars = pane.querySelector('.ob-bars');
						var barsHtml = bars ? bars.outerHTML : '';
						pane.innerHTML = (res.data.preview_url ? '' : barsHtml) + res.data.html;
						bindAiForms(pane);
						var h1 = pane.querySelector('h1');
						if (h1) { h1.setAttribute('tabindex', '-1'); h1.focus(); }
						if (res.data.preview_url) {
							previewBase = res.data.preview_url;
							reloadPreview(res.data.preview_url);
						}
					}
				}).catch(function (err) {
					restoreForm();
					if (err && err.name === 'AbortError') {
						showError(timedOut ? T('The request timed out. Try again or choose a look instead.') : T('Cancelled. Your entries were kept.'));
					} else {
						showError(T('The request failed. Try again or choose a look instead.'));
					}
				});
			});
		});
	};

	bindAiForms(pane);
});
