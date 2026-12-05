/* Invite code and link (#112, #330): a native share button where the browser
 * has Web Share, otherwise copy buttons. Nothing is sent anywhere, the code is
 * never logged. Without JavaScript every button stays hidden and the code and
 * link are plain text to select. */
(function () {
	'use strict';
	var note = document.getElementById('jl-copied');
	var copyButtons = document.querySelectorAll('[data-copy]');
	var shareBtn = document.querySelector('[data-share-url]');

	function showCopy() {
		copyButtons.forEach(function (btn) { btn.hidden = false; });
	}

	copyButtons.forEach(function (btn) {
		btn.addEventListener('click', function () {
			var text = btn.getAttribute('data-copy');
			var done = function () { if (note) { note.textContent = btn.getAttribute('data-done') || ''; } };
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(text).then(done, function () { /* select it by hand */ });
			}
		});
	});

	if (shareBtn && navigator.share) {
		var data = {
			text: shareBtn.getAttribute('data-share-text') || '',
			url: shareBtn.getAttribute('data-share-url') || ''
		};
		if (!navigator.canShare || navigator.canShare(data)) {
			shareBtn.hidden = false;
			shareBtn.addEventListener('click', function () {
				var p;
				try {
					p = navigator.share(data);
				} catch (e) {
					showCopy();
					return;
				}
				if (p && p.catch) {
					p.catch(function (err) {
						if (!err || err.name !== 'AbortError') { showCopy(); }
					});
				}
			});
			return;
		}
	}
	showCopy();
}());
