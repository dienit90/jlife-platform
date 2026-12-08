/* #385 AJAX setting lifecycle, using the actual scripts with DOM/request doubles. */
'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = path.resolve(__dirname, '../..');
function control(value) {
 const handlers = {};
 return { value, checked: false, disabled: false, busy: false, handlers,
  addEventListener(name, fn) { handlers[name] = fn; } };
}
function boot(kind) {
 const first = control('en_US'), second = control(''), box = control('');
 const status = { textContent: '', classList: { toggle() {} } };
 const form = { dataset: { rest: '/settings', nonce: 'test', done: '/marathon/', i18n: JSON.stringify({ saved: 'Saved.', failed: 'Not saved.', saving: 'Saving…' }) },
  querySelector(s) { if (s.includes('status')) return status; if (s.includes('version_2')) return second; if (s.includes('checkbox')) return box; return first; },
  addEventListener(name, fn) { this[name] = fn; } };
 let requests = [], locations = [], events = {};
 const window = { jlifeBusy: { hold(c) { if (c.busy) return null; c.busy = true; return () => { c.busy = false; }; } }, location: { replace(url) { locations.push(url); } }, addEventListener(name, fn) { events[name] = fn; } };
 const document = { querySelectorAll() { return [form]; } };
 const fetch = (url, opts) => new Promise((resolve, reject) => requests.push({ body: JSON.parse(opts.body), resolve, reject }));
 vm.runInNewContext(fs.readFileSync(path.join(root, 'plugins/jlife-challenges/assets', kind + '.js'), 'utf8'), { window, document, fetch });
 return { first, second, box, status, form, requests, locations, events };
}
async function settle() { await new Promise(resolve => setImmediate(resolve)); }
function ok(request, data) { request.resolve({ ok: true, json: () => Promise.resolve(data) }); }
function submit(page, button) { page.form.submit({ submitter: button, preventDefault() {} }); }
test('reminder dims, rejects repeat submit while pending, and releases on failure and retry', async () => {
 const p = boot('reminder'); p.box.checked = true; p.box.handlers.change();
 assert.equal(p.box.busy, true); assert.equal(p.box.disabled, true);
 submit(p, control('')); assert.equal(p.requests.length, 1);
 p.requests[0].reject(Error('offline')); await settle();
 assert.equal(p.box.busy, false); assert.equal(p.box.disabled, false); assert.equal(p.box.checked, false);
 p.box.checked = true; p.box.handlers.change(); ok(p.requests[1], { on: true }); await settle();
 assert.equal(p.box.checked, true); assert.equal(p.box.busy, false);
});
test('Bible settings serialize pending edits, preserve returned values, release on failure', async () => {
 const p = boot('bible'); p.first.value = 'NKJV'; p.first.handlers.change();
 assert.equal(p.first.busy, true); assert.equal(p.first.disabled, true); assert.equal(p.second.disabled, true);
 submit(p, control('')); assert.equal(p.requests.length, 1);
 ok(p.requests[0], { bible_version: 'NKJV', bible_version_2: '' }); await settle();
 assert.equal(p.first.value, 'NKJV'); assert.equal(p.first.busy, false); assert.equal(p.second.disabled, false);
 p.second.value = 'other'; p.second.handlers.change(); p.requests[1].reject(Error('offline')); await settle();
 assert.equal(p.second.value, ''); assert.equal(p.second.busy, false); assert.equal(p.first.disabled, false);
});
test('language holds the chosen control during request, restores on failure, navigates on success', async () => {
 const p = boot('language'); p.first.value = 'vi'; p.first.handlers.change();
 assert.equal(p.first.busy, true); submit(p, control('')); assert.equal(p.requests.length, 1);
 p.requests[0].reject(Error('offline')); await settle();
 assert.equal(p.first.busy, false); assert.equal(p.first.disabled, false); assert.equal(p.first.value, 'en_US');
 p.first.value = 'vi'; p.first.handlers.change(); ok(p.requests[1], { locale: 'vi' }); await settle();
 assert.deepEqual(p.locations, ['/marathon/']);
 assert.equal(p.first.busy, false); assert.equal(p.first.disabled, false);
});
