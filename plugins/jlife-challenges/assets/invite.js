/* Invite code and link (#112, #330): a native share button where the browser
 * has Web Share, otherwise copy buttons. The person-plus icon beside the group
 * name (#372) opens the same share sheet; without Web Share, or without
 * JavaScript, it stays a plain link to the invite section. Nothing is sent
 * anywhere, the code is never logged. Without JavaScript every button stays
 * hidden and the code and link are plain text to select. */
(function () {
	'use strict';
	var note = document.getElementById('jl-copied');
	var copyButtons = document.querySelectorAll('[data-copy]');
	var shareBtn = document.querySelector('[data-share-url]');
	var icon = document.querySelector('a.jl-invite-icon');

	function showCopy() {
		copyButtons.forEach(function (btn) { btn.hidden = false; });
	}

	/* To the invite section, also when the address already points at it. */
	function goToSection() {
		var target = document.getElementById(icon.hash.slice(1));
		if (window.location.hash !== icon.hash) {
			window.location.hash = icon.hash;
		} else if (target) {
			target.scrollIntoView();
		}
	}

	copyButtons.forEach(function (btn) {
		btn.addEventListener('click', function () {
			var text = btn.getAttribute('data-copy');
			var done = function () { if (note) { note.textContent = btn.getAttribute('data-done') || ''; } };
			if (navigator.clipboard && navigator.clipboard.writeText) {
				var release = window.jlifeBusy ? window.jlifeBusy.hold(btn) : function () {};
				if (!release) { return; }
				try {
					navigator.clipboard.writeText(text).then(done, function () { /* select it by hand */ }).then(release, release);
				} catch (err) { release(); }
			}
		});
	});

	if (shareBtn && navigator.share) {
		var data = {
			text: shareBtn.getAttribute('data-share-text') || '',
			url: shareBtn.getAttribute('data-share-url') || ''
		};
		if (!navigator.canShare || navigator.canShare(data)) {
			/* Cancelling is silent; any other failure runs failed(). */
			var sharing = null;
			window.addEventListener('pageshow', function (event) { if (event.persisted) { sharing = null; } });
			var share = function (control, failed) {
				if (sharing) { return; }
				var release = window.jlifeBusy ? window.jlifeBusy.hold(control) : function () {};
				if (!release) { return; }
				var attempt = {};
				sharing = attempt;
				function finish() { var current = sharing === attempt; if (current) { sharing = null; } release(); return current; }
				function reject(err) {
					if (finish() && (!err || err.name !== 'AbortError')) { failed(err); }
				}
				try { navigator.share(data).then(finish, reject); }
				catch (err) { reject(err); }
			};
			shareBtn.hidden = false;
			shareBtn.addEventListener('click', function () { share(shareBtn, showCopy); });
			if (icon) {
				icon.addEventListener('click', function (event) {
					if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) { return; }
					event.preventDefault();
					share(icon, function () { showCopy(); goToSection(); });
				});
			}
			return;
		}
	}
	showCopy();
}());
