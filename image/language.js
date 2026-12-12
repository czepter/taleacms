/* Talea - the visitor's language version, a script of its own: Front\Seo::head() adds it only to a page with language versions. */

/* ---------- language versions: on the first visit the version in the browser's language, then always the visitor's choice ----------
 * No cookies – the choice is in localStorage. Redirects only on entering the site (not while browsing), only to a page that has
 * a translation in that language (hreflang links in the head; <meta name="tl-versions"> on a page whose translations search
 * engines do not get), and never search engine bots. A click in the language switcher changes the choice. */
(function () {
	var alternatives = [].map.call(document.querySelectorAll('link[rel="alternate"][hreflang]:not([hreflang="x-default"])'), function (l) { return [l.getAttribute('hreflang'), l.href]; });
	var versions = document.querySelector('meta[name="tl-versions"]');
	if (versions) { try { alternatives = Object.entries(JSON.parse(versions.content)); } catch (e) { /* unreadable – the links stay */ } }
	if (alternatives.length < 2 || navigator.webdriver || /bot|crawl|spider|slurp|facebookexternalhit|preview|lighthouse|headless/i.test(navigator.userAgent)) { return; }
	var save = function (language) { try { localStorage.setItem('tl-language', language); } catch (e) { /* storage unavailable – nothing */ } };
	document.addEventListener('click', function (e) {
		var link = e.target.closest && e.target.closest('.tl-languages a[hreflang], .tl-languages-select a[hreflang]');
		if (link) { save(link.getAttribute('hreflang')); }
	});
	var storedItem = null;
	try { storedItem = localStorage.getItem('tl-language'); } catch (e) { return; }
	if (storedItem) { return; }
	var version = {};
	alternatives.forEach(function (a) { version[a[0].toLowerCase().slice(0, 2)] = a[1]; });
	var current = (document.documentElement.lang || '').toLowerCase().slice(0, 2);
	var wanted = null;
	(navigator.languages && navigator.languages.length ? navigator.languages : [navigator.language || '']).some(function (j) {
		j = String(j).toLowerCase().slice(0, 2);
		if (version[j]) { wanted = j; return true; }
		return false;
	});
	save(wanted || current);
	var fromSite = document.referrer !== '' && document.referrer.indexOf(location.origin + '/') === 0;
	if (wanted && wanted !== current && !fromSite) { location.replace(version[wanted]); }
})();
