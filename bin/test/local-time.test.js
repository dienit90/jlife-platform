'use strict';
// assets/local-time.js (#340): feed times in the reader's own zone, EN and VI.
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../plugins/jlife-challenges/assets/local-time.js'), 'utf8');

function render(zone, lang, datetime) {
	const before = process.env.TZ;
	process.env.TZ = zone;
	try {
		const el = { textContent: 'CAMPAIGN TIME', title: '', getAttribute: () => datetime };
		vm.runInThisContext('(function (document) {' + source + '\n})')({ documentElement: { lang }, querySelectorAll: () => [el] });
		return { text: el.textContent.replace(/ /g, ' '), title: el.title };
	} finally {
		if (before === undefined) { delete process.env.TZ; } else { process.env.TZ = before; }
	}
}

const LA = 'America/Los_Angeles';
const VN = 'Asia/Ho_Chi_Minh';

test('the same moment in California and Vietnam, in both languages', () => {
	const at = '2026-12-06T00:56:00Z';
	assert.match(render(LA, 'en-US', at).text, /^December 5, 2026(,| at) 4:56 PM$/);
	assert.match(render(VN, 'en-US', at).text, /^December 6, 2026(,| at) 7:56 AM$/);
	assert.equal(render(LA, 'vi', at).text, '16:56, 5 tháng 12, 2026');
	assert.equal(render(VN, 'vi', at).text, '07:56, 6 tháng 12, 2026');
	assert.equal(render(VN, 'vi', at).title, 'CAMPAIGN TIME');
});

test('local midnight and both daylight saving changes', () => {
	assert.equal(render(VN, 'vi', '2026-12-05T16:59:59Z').text, '23:59, 5 tháng 12, 2026');
	assert.equal(render(VN, 'vi', '2026-12-05T17:00:00Z').text, '00:00, 6 tháng 12, 2026');
	assert.equal(render(LA, 'vi', '2027-03-14T09:59:00Z').text, '01:59, 14 tháng 3, 2027');
	assert.equal(render(LA, 'vi', '2027-03-14T10:00:00Z').text, '03:00, 14 tháng 3, 2027');
	assert.equal(render(LA, 'vi', '2027-11-07T08:30:00Z').text, '01:30, 7 tháng 11, 2027 (UTC−07:00)');
	assert.equal(render(LA, 'vi', '2027-11-07T09:30:00Z').text, '01:30, 7 tháng 11, 2027 (UTC−08:00)');
	assert.equal(render(LA, 'vi', '2027-11-07T10:00:00Z').text, '02:00, 7 tháng 11, 2027');
});

test('fractional offsets and the date line keep the right wall time and date', () => {
	assert.equal(render('Asia/Kathmandu', 'vi', '2026-12-06T00:56:00Z').text, '06:41, 6 tháng 12, 2026');
	assert.equal(render('Pacific/Kiritimati', 'vi', '2026-12-06T12:00:00Z').text, '02:00, 7 tháng 12, 2026');
});

test('a half-hour fall-back has distinct, visible local labels in English', () => {
	const lordHowe = 'Australia/Lord_Howe';
	assert.match(render(lordHowe, 'en-US', '2027-04-03T14:45:00Z').text, /1:45 AM \(UTC\+11:00\)$/);
	assert.match(render(lordHowe, 'en-US', '2027-04-03T15:15:00Z').text, /1:45 AM \(UTC\+10:30\)$/);
});

test('an unreadable moment or language keeps the campaign time', () => {
	assert.deepEqual(render(LA, 'en-US', 'nope'), { text: 'CAMPAIGN TIME', title: '' });
	assert.deepEqual(render(LA, 'en-US', null), { text: 'CAMPAIGN TIME', title: '' });
	assert.equal(render(LA, 'not a language', '2026-12-06T00:56:00Z').text, 'CAMPAIGN TIME');
});
