/* Feed times (#340): the server prints each stored UTC moment in labeled
 * campaign time; this shows it in the reader's own time zone and the page
 * language. Display only: nothing is sent, stored or scored. The campaign time
 * stays as the tooltip, and stays on the page without this script. */
(function () {
	'use strict';
	var lang = document.documentElement.lang || 'en';

	function two(n) { return (n < 10 ? '0' : '') + n; }

	function repeatedTimeOffset(d) {
		var instant = d.getTime();
		var offset = d.getTimezoneOffset();
		var day = 24 * 60 * 60 * 1000;
		// Test the same wall time under the offsets on either side of a clock change.
		var repeated = [new Date(instant - day), new Date(instant + day)].some(function (nearby) {
			var other = nearby.getTimezoneOffset();
			return other !== offset && new Date(instant + (other - offset) * 60000).getTimezoneOffset() === other;
		});
		var minutes = Math.abs(offset);
		return repeated ? ' (UTC' + (offset > 0 ? '\u2212' : '+') + two(Math.floor(minutes / 60)) + ':' + two(minutes % 60) + ')' : '';
	}

	function label(d) {
		if (/^vi/i.test(lang)) { // the same order as the server's Vietnamese: 16:56, 5 tháng 12, 2026
			return two(d.getHours()) + ':' + two(d.getMinutes()) + ', ' + d.getDate() + ' tháng ' + (d.getMonth() + 1) + ', ' + d.getFullYear();
		}
		return d.toLocaleString(lang, { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' });
	}

	Array.prototype.forEach.call(document.querySelectorAll('time.jl-time'), function (el) {
		var utc = el.getAttribute('datetime');
		if (!utc) { return; }
		var d = new Date(utc);
		if (isNaN(d.getTime())) { return; }
		try {
			var text = label(d) + repeatedTimeOffset(d);
			el.title = el.textContent;
			el.textContent = text;
		} catch (e) { /* keep the campaign time */ }
	});
}());
