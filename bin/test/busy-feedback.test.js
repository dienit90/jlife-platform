/* Tests for the busy-feedback lifecycle; DOM event doubles, not browser QA. */
'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
const authSource = fs.readFileSync(path.join(root, 'plugins/jlife-auth/assets/busy.js'), 'utf8');
const challengesSource = fs.readFileSync(path.join(root, 'plugins/jlife-challenges/assets/busy.js'), 'utf8');
function target() {
	const handlers = new Map();
	return { addEventListener(name, fn) { handlers.set(name, [...(handlers.get(name) || []), fn]); }, fire(name, event) { for (const fn of handlers.get(name) || []) { fn(event); if (event.stopped) break; } } };
}
function boot(auth, all = false) {
	const document = Object.assign(target(), { currentScript: { hasAttribute: name => (auth && name === 'data-jl-busy-auth') || (all && name === 'data-jl-busy-all') } });
	const window = Object.assign(target(), { navigation: target(), location: new URL('https://example.test/today/') });
	vm.runInNewContext(authSource, { document, window, Map, Array, URL });
	return { document, window };
}
function form(marked = true, method = 'post') {
	const f = { tagName: 'FORM', method, hasAttribute: n => marked && n === 'data-jl-busy-form', elements: [] };
	const make = (name, value, label) => {
		const attrs = new Map();
		const classes = new Set();
		const button = { tagName: 'BUTTON', form: f, type: 'submit', name, value, textContent: label, disabled: false,
			classList: { add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c) },
			getAttribute: n => attrs.has(n) ? attrs.get(n) : null,
			setAttribute: (n, v) => attrs.set(n, v), removeAttribute: n => attrs.delete(n), closest: selector => selector.includes('button') ? button : null };
		f.elements.push(button); return button;
	};
	return { f, b: make('jl_encourage', '5-3-on', 'Encourage'), make };
}
function event(target, submitter, canceled = false) {
	return { target, submitter, button: 0, defaultPrevented: canceled, stopped: false,
		preventDefault() { this.defaultPrevented = true; }, stopImmediatePropagation() { this.stopped = true; } };
}
test('both standalone plugins ship identical behavior', () => assert.equal(authSource, challengesSource));
test('first activation dims; original label and submitter value remain intact', () => {
	const { document } = boot(false); const { f, b } = form();
	const e = event(f, b); document.fire('submit', e);
	assert.equal(e.defaultPrevented, false); assert.equal(b.classList.contains('jl-busy'), true);
	assert.equal(b.getAttribute('aria-busy'), 'true'); assert.equal(b.getAttribute('aria-disabled'), 'true');
	assert.equal(b.disabled, false); assert.equal(b.value, '5-3-on'); assert.equal(b.textContent, 'Encourage');
});
test('repeat click and keyboard submit are blocked while other forms remain usable', () => {
	const { document } = boot(false); const { f, b } = form();
	document.fire('submit', event(f, b)); const click = event(b); document.fire('click', click);
	assert.equal(click.defaultPrevented, true); assert.equal(click.stopped, true);
	const repeat = event(f); document.fire('submit', repeat); assert.equal(repeat.defaultPrevented, true);
	const other = form(); const next = event(other.f, other.b); document.fire('submit', next); assert.equal(next.defaultPrevented, false);
});
test('auth language button retains its submitter value and original Vietnamese text', () => {
	const { document } = boot(true); const { f, make } = form(false);
	const lang = make('jl_relang', 'vi', 'Tiếng Việt'); document.fire('submit', event(f, lang));
	assert.equal(lang.value, 'vi'); assert.equal(lang.textContent, 'Tiếng Việt'); assert.equal(lang.disabled, false);
	assert.equal(lang.classList.contains('jl-busy'), true);
});
test('unmarked challenge forms, GET, dialog and prevented submission are untouched', () => {
	const { document } = boot(false);
	for (const { f, b } of [form(false), form(true, 'get'), form(true, 'dialog')]) {
		document.fire('submit', event(f, b)); assert.equal(b.classList.contains('jl-busy'), false);
	}
	const { f, b } = form(); document.fire('submit', event(f, b, true));
	assert.equal(b.classList.contains('jl-busy'), false);
});
test('Enter fallback marks a submit button without disabling it', () => {
	const { document } = boot(true); const { f, b } = form(false);
	document.fire('submit', event(f)); assert.equal(b.classList.contains('jl-busy'), true); assert.equal(b.disabled, false);
});
test('restoration preserves earlier ARIA values and allows the next deliberate action', () => {
	const { document, window } = boot(false); const { f, b } = form(); b.setAttribute('aria-disabled', 'false');
	document.fire('submit', event(f, b)); window.fire('pageshow', { persisted: false });
	assert.equal(b.classList.contains('jl-busy'), true);
	window.fire('pageshow', { persisted: true }); assert.equal(b.classList.contains('jl-busy'), false);
	assert.equal(b.getAttribute('aria-busy'), null); assert.equal(b.getAttribute('aria-disabled'), 'false');
	const next = event(f, b); document.fire('submit', next); assert.equal(next.defaultPrevented, false);
});
test('navigation failure resets; no timer unlocks a pending native POST', () => {
	const { document, window } = boot(true); const { f, b } = form(false);
	document.fire('submit', event(f, b)); assert.equal(b.classList.contains('jl-busy'), true);
	assert.doesNotMatch(authSource, /setTimeout|setInterval/);
	window.navigation.fire('navigateerror', {}); assert.equal(b.classList.contains('jl-busy'), false);
	const retry = event(f, b); document.fire('submit', retry); assert.equal(retry.defaultPrevented, false);
});

function link(href, target = '') {
 const attrs = new Map([['href', href]]); const classes = new Set();
 const a = { tagName: 'A', href: new URL(href, 'https://example.test/today/').href, target,
   hasAttribute: n => attrs.has(n), getAttribute: n => attrs.get(n) ?? null,
   setAttribute: (n,v) => attrs.set(n,v), removeAttribute: n => attrs.delete(n),
   classList: { add: c => classes.add(c), remove: c => classes.delete(c), contains: c => classes.has(c) },
   closest: s => s.includes('a[href]') ? a : null };
 return a;
}
test('challenge native POST forms opt in through the standalone shell', () => {
 const { document } = boot(false, true); const { f, b } = form(false);
 document.fire('submit', event(f,b)); assert.equal(b.classList.contains('jl-busy'), true);
});
test('same navigation destination is locked, different destinations remain usable', () => {
 const { document, window } = boot(false, true);
 const a = link('/group/'), duplicate = link('/group/'), b = link('/marathon/');
 document.fire('click', event(a)); assert.equal(a.classList.contains('jl-busy'),true);
 const e = event(duplicate); document.fire('click',e); assert.equal(e.defaultPrevented,true);
 const other = event(b); document.fire('click',other); assert.equal(other.defaultPrevented,false);
 assert.equal(b.classList.contains('jl-busy'),true);
 window.fire('pageshow',{persisted:true}); assert.equal(a.classList.contains('jl-busy'),false); assert.equal(b.classList.contains('jl-busy'),false);
});
test('local anchors, canceled events, modified clicks, external and new-tab links stay native', () => {
 const { document } = boot(false,true);
 for (const a of [link('#help'),link('https://elsewhere.test/'),link('/group/','_blank')]) {
   const e = event(a); document.fire('click',e); assert.equal(a.classList.contains('jl-busy'),false); assert.equal(e.defaultPrevented,false);
 }
 const a = link('/group/'); const modified = event(a); modified.ctrlKey = true;
 document.fire('click',modified); assert.equal(a.classList.contains('jl-busy'),false);
 document.fire('click',event(a,undefined,true)); assert.equal(a.classList.contains('jl-busy'),false);
 document.fire('click',event(a)); const next = event(a); next.metaKey = true;
 document.fire('click',next); assert.equal(next.defaultPrevented,false);
});
test('explicit async control can settle or cancel independently of navigation', () => {
 const { window, document } = boot(false,true); const { b } = form();
 const release = window.jlifeBusy.hold(b); assert.equal(b.classList.contains('jl-busy'),true);
 assert.equal(window.jlifeBusy.hold(b),null);
 const e = event(b); document.fire('click',e); assert.equal(e.defaultPrevented,true);
 window.navigation.fire('navigateerror',{}); assert.equal(b.classList.contains('jl-busy'),true);
 release(); assert.equal(b.classList.contains('jl-busy'),false);
 const next = window.jlifeBusy.hold(b); release(); assert.equal(b.classList.contains('jl-busy'),true); next();
});
test('deferred navigation yields to a newer destination and releases on failure', () => {
 const { window } = boot(false,true); const a = link('/soap/?day=d005'), b = link('/soap/?day=d007');
 const first = window.jlifeBusy.beginNavigation(a); assert.equal(first.isCurrent(),true);
 assert.equal(window.jlifeBusy.beginNavigation(a),null);
 const next = window.jlifeBusy.beginNavigation(b); assert.equal(first.isCurrent(),false); assert.equal(next.isCurrent(),true);
 first.release(); assert.equal(next.isCurrent(),true); next.release(); assert.equal(b.classList.contains('jl-busy'),false);
});
