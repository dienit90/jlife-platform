'use strict';

// The SOAP page script (#98): one textbox, autosave of the single text, a local
// backup that survives a dropped connection. Runs the real script against
// a minimal fake page, so no browser is needed.

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '..', '..', 'plugins', 'jlife-challenges', 'assets', 'soap.js'), 'utf8');
const HEADINGS = ['S — Scripture', 'O — Observation', 'A — Application', 'P — Prayer'];
const TEMPLATE = HEADINGS.join('\n\n');
const KEY = 'jl-soap-1-20-7-d001';

// `carried` is the form's data-carried: a practice draft brought over for this day (#305),
// with one ticked group box, its note and its copied photo.
function load({ serverText = TEMPLATE, backup, status = 'draft', storageThrows = false, carried, store = new Map(), owner = '1-20', campaign = '7', day = 'd001', network, unsaved = false } = {}) {
	if (backup !== undefined) { store.set(KEY, backup); }
	const timers = [];
	const fetches = [];
	const box = {
		value: serverText,
		defaultValue: serverText,
		handlers: {},
		addEventListener(type, fn) { (this.handlers[type] = this.handlers[type] || []).push(fn); },
		dispatchEvent() {},
		focus() {},
		setSelectionRange() {}
	};
	const saved = { textContent: '' };
	const tick = { checked: true, defaultChecked: true, value: '12', addEventListener() {} };
	const recover = { hidden: true, addEventListener(name, fn) { this[name] = fn; } };
	const button = { disabled: false };
	const events = {};
	const windowEvents = {};
	const note = { hidden: false };
	const photo = { hidden: false };
	const added = [];
	const parts = carried ? { '.jl-carried-note': note, '.jl-photo-preview': photo } : {};
	const form = {
		elements: { jl_text: box },
		dataset: {
			owner,
			campaign,
			day,
			status,
			unsaved: unsaved ? '1' : '',
			rest: '/wp-json/jlife/v1/soap/draft',
			nonce: 'nonce123',
			template: TEMPLATE,
			i18n: JSON.stringify({ saving: 'Saving…', saved: 'Draft saved', local: 'Saved on this device (offline)', restored: 'Restored your unsaved draft', save_failed: 'Could not save', review_restored: 'Review your writing' })
		},
		querySelector(sel) { return sel === '.jl-saved' ? saved : sel === '.jl-recover-writing' ? recover : (parts[sel] || null); },
		querySelectorAll(sel) {
			if (sel === 'button[type=submit]') { return [button]; }
			return carried && sel === 'input[name="jl_share_groups[]"]' ? [tick] : [];
		},
		appendChild(node) { added.push(node); },
		addEventListener(name, fn) { events[name] = fn; }
	};
	if (carried) { form.dataset.carried = carried; }
	const storage = storageThrows
		? { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); }, removeItem() { throw new Error('blocked'); } }
		: {
			getItem(k) { return store.has(k) ? store.get(k) : null; },
			setItem(k, v) { store.set(k, String(v)); },
			removeItem(k) { store.delete(k); }
		};
	const context = {
		document: {
			querySelector(sel) { return sel === 'form.jl-soap' ? form : null; },
			querySelectorAll() { return []; },
			createElement() { return {}; }
		},
		localStorage: storage,
		window: { addEventListener(name, fn) { windowEvents[name] = fn; } },
		fetch(url, opts) { fetches.push({ url, opts }); return network ? network() : Promise.resolve({ ok: true }); },
		setTimeout(fn, ms) { timers.push({ fn, ms }); return timers.length; },
		clearTimeout() {},
		Event: class { constructor(type) { this.type = type; } }
	};
	vm.createContext(context);
	vm.runInContext(SOURCE, context);
	return { box, saved, store, timers, fetches, tick, note, photo, added, recover, button, events, windowEvents };
}

function type(page, text) {
	page.box.value = text;
	page.box.handlers.input.forEach((fn) => fn());
}

test('copies without a known owner are kept on the device but never restored across accounts', () => {
	const old = JSON.stringify({ text: 'private legacy draft' });
	const store = new Map([['jl-soap-7-d001', old], [KEY, old]]);
	for (const scope of [{ owner: '1-21' }, { owner: '2-20' }, { campaign: '8' }, { day: 'd002' }]) {
		assert.strictEqual(load({ store, ...scope }).box.value, TEMPLATE);
	}
	assert.strictEqual(store.get('jl-soap-7-d001'), old);
});

test('a single-text backup is restored when the server copy is empty or just the template', () => {
	const backup = JSON.stringify({ v: 2, text: 'S — Scripture\nLuke 3\n\nO — Observation\nseen' });
	assert.strictEqual(load({ backup, serverText: TEMPLATE }).box.value, 'S — Scripture\nLuke 3\n\nO — Observation\nseen');
	assert.strictEqual(load({ backup, serverText: '' }).box.value, 'S — Scripture\nLuke 3\n\nO — Observation\nseen');
});

test('a backup never overwrites what the server already holds', () => {
	const backup = JSON.stringify({ v: 2, text: 'older local text' });
	const page = load({ backup, serverText: 'S — Scripture\nsaved on the server' });
	assert.strictEqual(page.box.value, 'S — Scripture\nsaved on the server');
	assert.strictEqual(page.recover.hidden, false);
});

test('an empty or template-only backup restores nothing', () => {
	const empty = JSON.stringify({ scripture: '', observation: '', application: '', prayer: '' });
	assert.strictEqual(load({ backup: empty }).box.value, TEMPLATE);
	assert.strictEqual(load({ backup: JSON.stringify({ v: 2, text: TEMPLATE }) }).box.value, TEMPLATE);
	assert.strictEqual(load({ backup: 'not json' }).box.value, TEMPLATE);
});

test('typing is backed up at once and autosaved as ONE text after a pause', async () => {
	const page = load();
	type(page, 'S — Scripture\nJohn 1:14\n\nO — Observation\nThe Word');
	assert.strictEqual(JSON.parse(page.store.get(KEY)).text, 'S — Scripture\nJohn 1:14\n\nO — Observation\nThe Word');
	assert.strictEqual(page.fetches.length, 0, 'not on every keystroke');
	assert.strictEqual(page.timers[page.timers.length - 1].ms, 1500);

	await page.timers[page.timers.length - 1].fn();
	assert.strictEqual(page.fetches.length, 1);
	const sent = page.fetches[0];
	assert.strictEqual(sent.url, '/wp-json/jlife/v1/soap/draft');
	assert.strictEqual(sent.opts.headers['X-WP-Nonce'], 'nonce123');
	assert.deepStrictEqual(JSON.parse(sent.opts.body), {
		campaign_id: 7,
		day_key: 'd001',
		text: 'S — Scripture\nJohn 1:14\n\nO — Observation\nThe Word'
	});
	assert.strictEqual(page.saved.textContent, 'Draft saved');
	assert.strictEqual(page.store.has(KEY), false, 'the local backup is cleared once the server has it');
});

test('a submitted entry is only backed up, never autosaved over', () => {
	const page = load({ status: 'submitted', serverText: 'S — Scripture\nx' });
	type(page, 'S — Scripture\nedited');
	page.timers[page.timers.length - 1].fn();
	assert.strictEqual(page.fetches.length, 0);
	assert.ok(page.store.has(KEY));
});

test('restore a submitted edit explicitly and retain it after failed or unacknowledged POST', () => {
	const oldText = 'server submitted text';
	const edit = 'unsubmitted changes';
	const page = load({ status: 'submitted', serverText: oldText });
	type(page, edit);
	page.events.submit({ submitter: { value: 'submit' } });
	assert.strictEqual(JSON.parse(page.store.get(KEY)).text, edit);

	const failure = load({ status: 'submitted', serverText: edit, store: page.store, unsaved: true });
	assert.ok(failure.store.has(KEY), 'a POST error is not a server acknowledgement');
	const back = load({ status: 'submitted', serverText: oldText, store: page.store });
	assert.strictEqual(back.box.value, oldText);
	assert.strictEqual(back.recover.hidden, false);
	back.recover.click();
	assert.strictEqual(back.box.value, edit);
	assert.strictEqual(back.fetches.length, 0);

	load({ status: 'submitted', serverText: edit, store: page.store });
	assert.ok(!page.store.has(KEY), 'rendered persisted text acknowledges the write');
});

test('older autosave acknowledgements never clear newer typing', async () => {
	let reply;
	const page = load({ network: () => new Promise(resolve => { reply = resolve; }) });
	type(page, 'first sent version');
	const older = page.timers.at(-1).fn();
	type(page, 'newer unsaved typing');
	const copy = page.store.get(KEY);
	assert.ok(copy, 'the newer words have a device copy while the first request is in flight');
	reply({ ok: true });
	await older;
	assert.strictEqual(page.store.get(KEY), copy);

	const latest = page.timers.at(-1).fn();
	reply({ ok: true });
	await latest;
	assert.ok(!page.store.has(KEY));
});

test('browser-restored controls cannot change a fresh form, and a live form keeps its own edits', () => {
	const page = load({ carried: 'untouched', serverText: 'Server copy' });
	page.box.value = 'Browser refill from another day';
	page.tick.checked = false;
	let prevented = false;
	page.events.submit({ preventDefault() { prevented = true; } });
	assert.ok(prevented, 'restored controls require a fresh decision before the POST');
	assert.strictEqual(page.saved.textContent, 'Review your writing');
	assert.strictEqual(page.box.value, 'Server copy');
	assert.strictEqual(page.tick.checked, true);
	page.events.submit({});
	page.timers.at(-1).fn();
	assert.strictEqual(page.button.disabled, true);
	type(page, 'Text typed on this form');
	page.box.value = 'Browser reset its control';
	page.windowEvents.pageshow({ persisted: true });
	assert.strictEqual(page.box.value, 'Text typed on this form');
	assert.strictEqual(page.button.disabled, false);
});

test('a failed autosave never claims a device copy when storage is blocked', async () => {
	const page = load({ storageThrows: true, network: () => Promise.resolve({ ok: false }) });
	type(page, 'My unsaved words');
	await page.timers.at(-1).fn();
	assert.strictEqual(page.saved.textContent, 'Could not save');
});

// Practice drafts carried into the Marathon (#305).
const PRACTICE = 'What I wrote in the practice period.';

function assertCarriedKept(page) {
	assert.strictEqual(page.tick.checked, true);
	assert.strictEqual(page.note.hidden, false);
	assert.strictEqual(page.photo.hidden, false);
	assert.strictEqual(page.added.length, 0, 'no jl_fresh field');
}

test('a backup written on the carried draft is an edit of it: it does not replace the draft', () => {
	const backup = JSON.stringify({ v: 2, text: PRACTICE + ' Edited offline.', carried: true });
	const page = load({ carried: 'untouched', serverText: PRACTICE, backup });
	assert.strictEqual(page.box.value, PRACTICE + ' Edited offline.', 'the offline edit is not lost');
	assertCarriedKept(page);
	assert.strictEqual(page.fetches.length, 0, 'nothing is sent, so never "fresh"');

	// Saving it still keeps the draft: the ticks go along, "fresh" does not.
	type(page, page.box.value);
	page.timers[page.timers.length - 1].fn();
	assert.deepStrictEqual(JSON.parse(page.fetches[0].opts.body), { campaign_id: 7, day_key: 'd001', text: PRACTICE + ' Edited offline.', share_groups: [12] });
});

for (const [name, extra] of [['from before the deploy (no "carried")', {}], ['marked carried:false', { carried: false }]]) {
	test(`own writing in a backup ${name} replaces an untouched carried draft`, () => {
		const backup = JSON.stringify({ v: 2, text: 'My new words.', ...extra });
		const page = load({ carried: 'untouched', serverText: PRACTICE, backup });
		assert.strictEqual(page.box.value, 'My new words.');
		assert.strictEqual(page.tick.checked, false);
		assert.strictEqual(page.note.hidden, true);
		assert.strictEqual(page.photo.hidden, true);
		assert.deepStrictEqual(page.added.map((f) => [f.name, f.value]), [['jl_fresh', '1']]);
		assert.strictEqual(page.fetches.length, 0, 'restoring device writing does not send anything');
		type(page, page.box.value);
		page.timers.at(-1).fn();
		assert.strictEqual(page.fetches.length, 1);
		assert.deepStrictEqual(JSON.parse(page.fetches[0].opts.body), { campaign_id: 7, day_key: 'd001', text: 'My new words.', fresh: true });
		assert.strictEqual(JSON.parse(page.store.get(KEY)).carried, false, 'still own writing if that save fails');
	});
}

test('a template-only backup does not replace a carried draft', () => {
	for (const backup of [{ v: 2, text: TEMPLATE, carried: false }, { v: 2, text: TEMPLATE }]) {
		const page = load({ carried: 'untouched', serverText: PRACTICE, backup: JSON.stringify(backup) });
		assert.strictEqual(page.box.value, PRACTICE);
		assertCarriedKept(page);
		assert.strictEqual(page.fetches.length, 0);
	}
});

test('a carried draft already changed on the server is never overwritten by a backup', () => {
	const page = load({ carried: 'edited', serverText: 'Changed online.', backup: JSON.stringify({ v: 2, text: 'old', carried: false }) });
	assert.strictEqual(page.box.value, 'Changed online.');
	assertCarriedKept(page);
});

test('blocked storage never breaks the form', () => {
	const page = load({ storageThrows: true });
	assert.doesNotThrow(() => type(page, 'S — Scripture\nstill typing'));
	assert.strictEqual(page.box.value, 'S — Scripture\nstill typing');
});
