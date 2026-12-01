'use strict';

// See more / See less on My Group (#308): a link on a hidden line of a collapsed
// body can still be reached with Tab, so focus inside the body must open it.
// Runs the real script against a minimal fake page, so no browser is needed;
// real layout and scrolling still need a browser check.

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '..', '..', 'plugins', 'jlife-challenges', 'assets', 'see-more.js'), 'utf8');

// One qualifying day with one post. The synthetic body holds a link on its ninth
// line; `lines` is how tall the text is, and the clamp shows six.
function load({ lines = 9, linkBottom = 225 } = {}) {
	const classes = new Set();
	const handlers = {};
	let button = null;
	let focused = 0;
	let revealed = 0;
	const body = {
		id: 'jl-body-1',
		classList: {
			add(c) { classes.add(c); },
			toggle(c, on) { if (on) { classes.add(c); } else { classes.delete(c); } }
		},
		get clientHeight() { return classes.has('jl-clamped') ? Math.min(lines, 6) * 25 : lines * 25; },
		get scrollHeight() { return lines * 25; },
		parentNode: {
			insertBefore(node) { button = node; },
			removeChild() { button = null; }
		}
	};
	const link = {
		closest(sel) { return sel === 'p.jl-excerpt' ? body : null; },
		focus() { focused++; },
		getBoundingClientRect() { return { top: linkBottom - 25, bottom: linkBottom }; },
		scrollIntoView() { revealed++; }
	};
	const group = { open: true, addEventListener() {}, querySelectorAll() { return [body]; } };
	const feed = {
		getAttribute(name) { return name === 'data-more' ? 'See more' : 'See less'; },
		querySelectorAll() { return [group]; },
		addEventListener(type, fn) { handlers[type] = fn; }
	};
	let scrolls = 0;
	const context = {
		document: {
			querySelector(sel) { return sel === '.jl-group-feed' ? feed : null; },
			createElement() {
				return { attributes: {}, setAttribute(k, v) { this.attributes[k] = v; }, addEventListener() {} };
			}
		},
		window: { location: { hash: '' }, innerWidth: 320, innerHeight: 640, addEventListener() {}, scrollBy() { scrolls++; } },
		setTimeout() {},
		clearTimeout() {}
	};
	vm.createContext(context);
	vm.runInContext(SOURCE, context);
	return {
		button: () => button,
		clamped: () => classes.has('jl-clamped'),
		focusIn: (target = link) => handlers.focusin({ target }),
		moved: () => scrolls + focused,
		revealed: () => revealed
	};
}

test('focus on a link inside a collapsed body opens it, without moving focus or scrolling', () => {
	const page = load();
	assert.strictEqual(page.clamped(), true);
	assert.strictEqual(page.button().attributes['aria-expanded'], 'false');

	page.focusIn();

	assert.strictEqual(page.clamped(), false);
	assert.strictEqual(page.button().attributes['aria-expanded'], 'true');
	assert.strictEqual(page.button().textContent, 'See less');
	assert.strictEqual(page.moved(), 0);
	assert.strictEqual(page.revealed(), 0, 'a link already on screen is not scrolled');

	page.focusIn();
	assert.strictEqual(page.button().attributes['aria-expanded'], 'true', 'focus never collapses it again');
});

test('a focused link left below the screen is brought into view once', () => {
	const page = load({ linkBottom: 900 });
	page.focusIn();
	page.focusIn();
	assert.strictEqual(page.revealed(), 1);
	assert.strictEqual(page.moved(), 0, 'focus stays on the link');
});

test('focus elsewhere, or in a body that fits, changes nothing', () => {
	const page = load();
	page.focusIn({ closest: () => null });
	assert.strictEqual(page.clamped(), true);
	assert.strictEqual(page.button().textContent, 'See more');

	const short = load({ lines: 3 });
	short.focusIn();
	assert.strictEqual(short.button(), null);
	assert.strictEqual(short.clamped(), false);
});
