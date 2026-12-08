/* LATOC #385: shared busy lifecycle for accepted native forms, server-backed
 * navigation and explicitly managed asynchronous controls. Both standalone
 * plugins ship identical copies (bin/test/busy-feedback.test.js). */
(function () {
	'use strict';
	var script = document.currentScript;
	var allForms = script && (script.hasAttribute('data-jl-busy-auth') || script.hasAttribute('data-jl-busy-all'));
	var forms = new Map();
	var links = new Map();
	var controls = new Map();
	var latestLink = null;

	// Retain native submitter values, focus and accessible names. No label changes.
	function hold(control) {
		if (!control || controls.has(control)) { return null; }
		var names = ['aria-busy', 'aria-disabled'];
		var old = names.map(function (name) { return control.getAttribute(name); });
		var entry = {};
		controls.set(control, entry);
		control.classList.add('jl-busy');
		names.forEach(function (name) { control.setAttribute(name, 'true'); });
		entry.release = function () {
			if (controls.get(control) !== entry) { return; }
			controls.delete(control);
			control.classList.remove('jl-busy');
			names.forEach(function (name, i) {
				if (old[i] === null) { control.removeAttribute(name); }
				else { control.setAttribute(name, old[i]); }
			});
		};
		return entry.release;
	}
	function eligible(form) {
		return form && form.tagName === 'FORM' && form.method.toLowerCase() === 'post' &&
			(allForms || form.hasAttribute('data-jl-busy-form'));
	}
	function submitter(element) {
		return element && element.form && (element.type === 'submit' || element.type === 'image') ? element : null;
	}
	function getSubmitter(event) {
		var form = event.target;
		var control = submitter(event.submitter);
		if (control) { return control; }
		var focused = submitter(document.activeElement);
		return focused && focused.form === form ? focused : Array.from(form.elements).find(function (element) {
			return submitter(element) && !element.disabled;
		});
	}
	function ordinaryClick(event) {
		return !event.defaultPrevented && event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
	}
	function destination(link) {
		if (!link || link.tagName !== 'A' || link.hasAttribute('download') || (link.target && link.target.toLowerCase() !== '_self')) { return null; }
		var url = new URL(link.href, window.location.href);
		if (!/^https?:$/.test(url.protocol) || url.origin !== window.location.origin) { return null; }
		// Local anchors, including invite fallback and SOAP help, do not load a page.
		if (url.pathname === window.location.pathname && url.search === window.location.search && (url.hash || link.getAttribute('href').charAt(0) === '#')) { return null; }
		return url.href;
	}
	function beginNavigation(link) {
		var key = destination(link);
		if (!key || links.has(key)) { return null; }
		var release = hold(link);
		if (!release) { return null; }
		var entry = {
			isCurrent: function () { return latestLink === entry; },
			release: function () {
				if (links.get(key) !== entry) { return; }
				links.delete(key);
				if (latestLink === entry) { latestLink = null; }
				release();
			}
		};
		links.set(key, entry);
		latestLink = entry;
		return entry;
	}
	function resetNavigation() {
		forms.forEach(function (release) { if (release) { release(); } });
		forms.clear();
		links.forEach(function (entry) { entry.release(); });
		latestLink = null;
	}
	window.jlifeBusy = { hold: hold, getSubmitter: getSubmitter, ordinaryClick: ordinaryClick, beginNavigation: beginNavigation, isFormPending: function (form) { return forms.has(form); } };

	// Block repeats only for actions actually marked busy. Modified link clicks
	// retain the browser's open-in-new-tab behavior even while a link is busy.
	document.addEventListener('click', function (event) {
		var control = event.target.closest && event.target.closest('button,input,a[href],select');
		if (!control) { return; }
		if (control.tagName === 'A' && !ordinaryClick(event)) { return; }
		var submit = submitter(control);
		if (controls.has(control) || (submit && forms.has(submit.form))) {
			event.preventDefault();
			event.stopImmediatePropagation();
		}
	}, true);
	// Native validation has already succeeded; local handlers can cancel first.
	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!eligible(form)) { return; }
		if (forms.has(form)) { event.preventDefault(); return; }
		if (event.defaultPrevented) { return; }
		forms.set(form, hold(getSubmitter(event)));
	});
	// Standalone participant pages: only same-origin, same-tab document links.
	// Existing handlers (dialog, invite sheet, SOAP autosave) run first.
	document.addEventListener('click', function (event) {
		if (!ordinaryClick(event)) { return; }
		var link = event.target.closest && event.target.closest('a[href]');
		var key = destination(link);
		if (!key) { return; }
		if (links.has(key)) { event.preventDefault(); return; }
		beginNavigation(link);
	});
	window.addEventListener('pageshow', function (event) {
		if (!event.persisted) { return; }
		resetNavigation();
		controls.forEach(function (entry) { entry.release(); });
	});
	// No cosmetic timeout: a native POST may still be executing on the server.
	// Navigation failure must not unlock an unrelated asynchronous share/copy.
	if (window.navigation && window.navigation.addEventListener) {
		window.navigation.addEventListener('navigateerror', resetNavigation);
	}
}());
