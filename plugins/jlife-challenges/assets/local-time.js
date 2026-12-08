/* Feed times (#340): the server prints each stored UTC moment in labeled
 * campaign time; this shows it in the reader's own time zone and the page
 * language. Display only: nothing is sent, stored or scored. The campaign time
 * stays as the tooltip, and stays on the page without this script. */
(function () {
	'use strict';
	var lang = document.documentElement.lang || 'en';

	function two(n) { return (n < 10 ? '0' : '') + n; }

	function label(d) {
		if (/^vi/i.test(lang)) { // the same order as the server's Vietnamese: 16:56, 5 tháng 12, 2026
			return two(d.getHours()) + ':' + two(d.getMinutes()) + ', ' + d.getDate() + ' tháng ' + (d.getMonth() + 1) + ', ' + d.getFullYear();
		}
		return d.toLocaleString(lang, { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' });
	}

	Array.prototype.forEach.call(document.querySelectorAll('time.jl-time'), function (el) {
		var d = new Date(el.getAttribute('datetime'));
		if (isNaN(d.getTime())) { return; }
		try {
			var text = label(d);
			el.title = el.textContent;
			el.textContent = text;
		} catch (e) { /* keep the campaign time */ }
	});
}());
