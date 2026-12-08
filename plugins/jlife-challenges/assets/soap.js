/* SOAP form enhancements (M6, #61; one textbox, #98): debounced server
 * autosave of the single text, a scoped device copy, and no double submit.
 * The form works without this script. */
(function () {
	'use strict';
	var form = document.querySelector('form.jl-soap');
	if (!form) { return; }
	var box = form.elements.jl_text;
	if (!box) { return; }
	var key = 'jl-soap-' + form.dataset.owner + '-' + form.dataset.campaign + '-' + form.dataset.day;
	var status = form.querySelector('.jl-saved');
	var template = form.dataset.template || '';
	var prefill = form.dataset.prefill || ''; // the question(s) an older draft may hold untouched (#225; no longer typed into the box, #302)
	var timer = null;
	var msg = { saving: '\u2026', saved: '\u2713', local: '\u2713', restored: '\u2713', leave_failed: '', leave_unsaved: '', save_failed: '' };
	var trustedText = box.defaultValue;
	var lastSaved = form.dataset.unsaved === '1' ? null : trustedText;
	try { msg = JSON.parse(form.dataset.i18n); } catch (e) { /* keep fallbacks */ }

	// Anything beyond the headings? A blank box or the untouched template isn't a draft yet (#142).
	var headingOnly = /^[ \t]*[SOAP][ \t]*(?::|[\u2014\u2013]+|-+)[ \t]*(?:Scripture|Observation|Application|Prayer|Kinh Th\u00e1nh|Quan s\u00e1t|\u00c1p d\u1ee5ng|C\u1ea7u nguy\u1ec7n)?[\s:.\u2014\u2013-]*$/i;
	function hasWriting(text) {
		return text.split(/\r?\n/).some(function (line) {
			return line.trim() !== '' && !headingOnly.test(line);
		});
	}

	// A practice draft brought over for this day (#305): '' (not one), 'untouched' or 'edited'.
	var carried = form.dataset.carried || '';
	var fresh = false; // writing made without the carried draft replaces it: the next save says so
	var ticks = Array.from(form.querySelectorAll('input[name="jl_share_groups[]"]'));
	var trustedTicks = ticks.map(function (tick) { return tick.defaultChecked; });
	var recover = form.querySelector('.jl-recover-writing');
	var snapshot = null;
	var sequence = 0;
	var pageId = Date.now() + '-' + Math.random();

	function backup() {
		snapshot = JSON.stringify({ text: trustedText, carried: carried !== '', version: pageId + '-' + (++sequence) });
		try { localStorage.setItem(key, snapshot); } catch (e) { /* storage unavailable */ }
	}
	function deviceCopy() {
		try { return localStorage.getItem(key); } catch (e) { return null; }
	}
	function acknowledge(copy) {
		// A delayed response or another tab must never clear a newer device copy.
		if (copy === null || deviceCopy() !== copy) { return; }
		try { localStorage.removeItem(key); } catch (e) { /* storage unavailable */ }
	}

	function reconcile() {
		var changed = box.value !== trustedText;
		if (changed) { box.value = trustedText; }
		ticks.forEach(function (tick, index) {
			if (tick.checked !== trustedTicks[index]) {
				tick.checked = trustedTicks[index];
				changed = true;
			}
		});
		return changed;
	}

	// The person's own writing, made without the carried draft, takes its place: no ticks, no carried note or photo.
	function dropCarried() {
		fresh = true;
		carried = '';
		form.dataset.carried = '';
		trustedTicks.fill(false);
		reconcile();
		var note = form.querySelector('.jl-carried-note');
		if (note) { note.hidden = true; }
		var flag = document.createElement('input'); // for Save draft or Submit, if the save below does not get through
		flag.type = 'hidden';
		flag.name = 'jl_fresh';
		flag.value = '1';
		form.appendChild(flag);
		var preview = form.querySelector('.jl-photo-preview');
		if (preview && !preview.hidden) {
			var add = form.querySelector('.jl-photo-add');
			var groupNote = form.querySelector('.jl-share-photo-note');
			preview.hidden = true;
			if (add) { add.hidden = false; }
			if (groupNote) { groupNote.hidden = true; }
			var block = form.querySelector('.jl-photo');
			if (block) { block.dataset.has = '0'; }
		}
	}

	// Only read copies scoped to this account, site, campaign and day. Older
	// browser copies had no owner, so they cannot safely be attached to an account.
	var raw = deviceCopy();
	try {
		var kept = JSON.parse(raw);
		if (kept && typeof kept.text === 'string') {
			if (lastSaved !== null && kept.text.trim() === lastSaved.trim()) {
				// A fresh server-rendered page is the acknowledgement for a plain POST.
				acknowledge(raw);
			} else {
				var current = trustedText.trim();
				var untouched = lastSaved !== null && form.dataset.status !== 'submitted'
					&& (carried === 'untouched' || current === '' || current === template.trim() || (prefill !== '' && current === prefill.trim()));
				var restore = function () {
					if (deviceCopy() !== raw) { return; }
					trustedText = kept.text;
					snapshot = raw;
					if (carried === 'untouched' && !kept.carried) { dropCarried(); }
					reconcile();
					status.textContent = msg.restored;
					if (recover) { recover.hidden = true; }
				};
				if (untouched && hasWriting(kept.text)) {
					restore();
				} else if (recover && (hasWriting(kept.text) || !untouched)) {
					recover.hidden = false;
					recover.addEventListener('click', restore);
				}
			}
		}
	} catch (e) { /* ignore */ }
	reconcile();

	var saving = null;
	function save() {
		if (fallbackSubmitting || (window.jlifeBusy && window.jlifeBusy.isFormPending(form)) || queuedSubmit) { return Promise.resolve(false); }
		if (form.dataset.status === 'submitted') { return Promise.resolve(false); } // Edits to a submitted entry are saved with the button.
		if (saving) { return saving.then(save); } // Keep autosaves on this page in request order.
		var sent = trustedText;
		var copy = snapshot;
		var sentFresh = fresh;
		if (sent === lastSaved && carried === '' && !sentFresh) {
			acknowledge(copy);
			return Promise.resolve(true);
		}
		var written = hasWriting(sent);
		var data = { campaign_id: Number(form.dataset.campaign), day_key: form.dataset.day, text: sent };
		if (carried !== '') { // a carried draft remembers which boxes are ticked
			data.share_groups = Array.prototype.filter.call(ticks, function (t) { return t.checked; }).map(function (t) { return Number(t.value); });
		}
		if (sentFresh) { data.fresh = true; }
		status.textContent = written ? msg.saving : '';
		saving = fetch(form.dataset.rest, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': form.dataset.nonce },
			body: JSON.stringify(data)
		}).then(function (r) {
			if (!r.ok) { throw new Error(String(r.status)); }
			if (trustedText === sent) { status.textContent = written ? msg.saved : ''; }
			lastSaved = sent;
			if (sentFresh) {
				fresh = false;
				var flag = form.querySelector('input[name="jl_fresh"]');
				if (flag) { flag.remove(); }
			}
			acknowledge(copy);
			return true;
		}).catch(function () {
			status.textContent = snapshot !== null && deviceCopy() === snapshot ? msg.local : msg.save_failed;
			return false;
		}).then(function (ok) { saving = null; return ok; });
		return saving;
	}

	ticks.forEach(function (t, index) {
		t.addEventListener('change', function () {
			trustedTicks[index] = t.checked;
			if (carried !== '') { save(); }
		});
	});

	box.addEventListener('beforeinput', reconcile);
	box.addEventListener('input', function () {
		trustedText = box.value;
		backup();
		if (recover) { recover.hidden = true; }
		clearTimeout(timer);
		timer = setTimeout(save, 1500);
	});

	// Previous / next day arrows (#225): plain links that never lose writing. If the box holds
	// text the server hasn't got, save it first and leave only when the save worked; otherwise
	// stay on the page with a message (the local backup is kept too). Nothing is submitted or shared.
	// Modified clicks (new tab) leave this page alone, so they need nothing. Without this script
	// the links are plain links.
	document.querySelectorAll('a.jl-daynav-link').forEach(function (link) {
		link.addEventListener('click', function (e) {
			if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
			if (trustedText === lastSaved) { return; } // nothing unsaved: follow the link
			e.preventDefault();
			clearTimeout(timer);
			if (form.dataset.status === 'submitted') {
				backup();
				status.textContent = msg.leave_unsaved;
				box.focus();
				return;
			}
			var busy = window.jlifeBusy && window.jlifeBusy.beginNavigation(link);
			if (window.jlifeBusy && !busy) { return; }
			save().then(function (ok) {
				if (busy && !busy.isCurrent()) { busy.release(); return; }
				if (ok) {
					window.location.href = link.href;
				} else {
					if (busy) { busy.release(); }
					status.textContent = msg.leave_failed;
					box.focus();
				}
			}, function () {
				if (busy) { busy.release(); }
				status.textContent = msg.leave_failed;
				box.focus();
			});
		});
	});

	// "Use SOAP template" (#210): insert the four headings at the cursor, or at the end if the
	// box was never focused. Never replaces or removes typed text, even a selection. Without
	// this script the button is a submit that appends the headings (same result, server side).
	var cursorSet = false;
	box.addEventListener('focus', function () { cursorSet = true; });
	form.querySelectorAll('button[value=template]').forEach(function (tplButton) {
		tplButton.addEventListener('click', function (e) {
			e.preventDefault();
			var text = box.value;
			var at = cursorSet ? Math.max(box.selectionStart || 0, box.selectionEnd || 0) : text.length;
			var before = text.slice(0, at);
			var after = text.slice(at);
			var lead = before.trim() === '' ? '' : (/\n\n$/.test(before) ? '' : (/\n$/.test(before) ? '\n' : '\n\n'));
			var tail = after.trim() === '' ? '' : (/^\n\n/.test(after) ? '' : (/^\n/.test(after) ? '\n' : '\n\n'));
			var caret = before.length + lead.length + template.split('\n')[0].length + 1;
			box.value = before + lead + template + tail + after;
			box.focus();
			box.setSelectionRange(caret, caret);
			box.dispatchEvent(new Event('input', { bubbles: true }));
		});
	});

	// "More" beside the guided SOAP one-liner opens the "Use SOAP" box it jumps to (guided days only; #266 removed the plain form's box).
	form.querySelectorAll('a[href="#jlife-soap-help"]').forEach(function (link) {
		link.addEventListener('click', function () {
			var help = document.getElementById('jlife-soap-help');
			if (help && help.tagName === 'DETAILS') { help.open = true; }
		});
	});

	// Photo of a handwritten reflection (#244). The photo is saved with the draft the moment it is
	// chosen, so a dropped connection does not lose it; it never earns a point (only Submit does).
	// Replace and Remove work on the saved photo. Without this script the file input is sent with
	// Save draft or Submit and the Remove button submits the form; the page works the same.
	var photo = form.querySelector('.jl-photo');
	var photoBusy = false;
	if (photo && form.dataset.photoRest && window.fetch && window.FormData) {
		var photoInput = photo.querySelector('input[type=file]');
		var photoAdd = photo.querySelector('.jl-photo-add');
		var photoPreview = photo.querySelector('.jl-photo-preview');
		var photoImg = photo.querySelector('.jl-photo-img');
		var photoLink = photo.querySelector('.jl-photo-link');
		var photoStatus = photo.querySelector('.jl-photo-status');
		var photoRemove = photo.querySelector('.jl-photo-remove');
		var groupNote = form.querySelector('.jl-share-photo-note');
		var say = function (text, bad) {
			photoStatus.textContent = text;
			photoStatus.className = 'jl-photo-status' + (bad ? ' jl-photo-error' : '');
		};
		var show = function (has, thumb, full) {
			photo.dataset.has = has ? '1' : '0';
			if (photoAdd) { photoAdd.hidden = has; }
			if (photoPreview) { photoPreview.hidden = !has; }
			if (has && photoImg) { photoImg.src = thumb; }
			if (has && photoLink) { photoLink.href = full; }
			if (groupNote) { groupNote.hidden = !has; } // the photo privacy reminder
		};
		var send = function (url, extra) {
			var data = new FormData();
			data.append('campaign_id', form.dataset.campaign);
			data.append('day_key', form.dataset.day);
			if (extra) { data.append('photo', extra); }
			return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'X-WP-Nonce': form.dataset.nonce }, body: data })
				.then(function (r) {
					return r.json().catch(function () { return {}; }).then(function (j) {
						if (!r.ok) { var err = new Error(j && j.message ? j.message : ''); err.fromServer = true; throw err; }
						return j;
					});
				});
		};
		photoInput.addEventListener('change', function () {
			var file = photoInput.files && photoInput.files[0];
			if (!file || photoBusy) { return; }
			photoBusy = true;
			say(msg.photo_saving, false);
			send(form.dataset.photoRest, file).then(function (res) {
				show(true, res.thumb, res.url);
				say(msg.photo_saved, false);
			}).catch(function (err) {
				say(err && err.fromServer && err.message ? err.message : msg.photo_failed, true); // only the server's own (translated) text; a network error's English text never shows
			}).then(function () {
				photoBusy = false;
				photoInput.value = ''; // sent already (or failed): choosing the same file again must work
			});
		});
		if (photoRemove && form.dataset.photoRemove) {
			photoRemove.addEventListener('click', function (e) {
				e.preventDefault();
				if (photoBusy) { return; }
				photoBusy = true;
				var release = window.jlifeBusy ? window.jlifeBusy.hold(photoRemove) : function () {};
				send(form.dataset.photoRemove).then(function () {
					show(false, '', '');
					say(msg.photo_removed, false);
				}).catch(function (err) {
					say(err && err.fromServer && err.message ? err.message : msg.photo_failed, true); // only the server's own (translated) text; a network error's English text never shows
				}).then(function () { photoBusy = false; if (release) { release(); } });
			});
		}
	}

	var fallbackSubmitting = false;
	var fallbackTimer = null;
	var fallbackButtons = [];
	var queuedSubmit = false;
	window.addEventListener('pageshow', function (event) {
		reconcile();
		if (!event.persisted) { return; }
		fallbackSubmitting = false;
		clearTimeout(fallbackTimer);
		fallbackButtons.forEach(function (button) { button.disabled = false; });
		fallbackButtons = [];
		queuedSubmit = false;
	});
	form.addEventListener('submit', function (e) {
		if (photoBusy || fallbackSubmitting || queuedSubmit || (window.jlifeBusy && window.jlifeBusy.isFormPending(form))) {
			e.preventDefault();
			return;
		}
		if (reconcile()) { // History restoration can occur after pageshow.
			e.preventDefault();
			status.textContent = msg.review_restored;
			return;
		}
		clearTimeout(timer);
		if (trustedText !== lastSaved) { backup(); }
		if (saving && typeof form.requestSubmit === 'function') {
			// Finish an older draft request before the server handles this submission.
			e.preventDefault();
			var queued = {};
			queuedSubmit = queued;
			var release = window.jlifeBusy ? window.jlifeBusy.hold(window.jlifeBusy.getSubmitter(e)) : null;
			saving.then(function () {
				if (release) { release(); }
				if (queuedSubmit !== queued) { return; }
				queuedSubmit = false;
				if (e.submitter) { form.requestSubmit(e.submitter); } else { form.requestSubmit(); }
			}, function () {
				if (release) { release(); }
				if (queuedSubmit === queued) { queuedSubmit = false; }
			});
			return;
		}
		// The shared native-form lifecycle locks the accepted POST after this handler.
		if (!window.jlifeBusy) {
			// Keep the original submit protection if the shared asset did not load.
			fallbackSubmitting = true;
			fallbackTimer = setTimeout(function () {
				form.querySelectorAll('button[type=submit]').forEach(function (button) {
					if (!button.disabled) {
						fallbackButtons.push(button);
						button.disabled = true;
					}
				});
			}, 0); // after the submitter's value is captured
		}
	});
}());

/* Bible reader above the SOAP form (#92). The frame loads Bible Gateway only
 * when the participant opens the reader or picks a version, never on page
 * load. It sits outside the form, so opening, closing or switching versions
 * never touches what the participant has typed. If the frame hasn't loaded
 * after 20 seconds, a note points to the Bible Gateway link, which is always
 * shown. */
(function () {
	'use strict';
	var reader = document.querySelector('details.jl-reader');
	if (!reader) { return; }

	function load(pane) {
		if (!pane) { return; }
		// A pane for a language that isn't framed holds only a link: nothing to load.
		var frame = pane.querySelector('iframe[data-src]');
		if (!frame || frame.getAttribute('src')) { return; }
		var fail = pane.querySelector('.jl-reader-fail');
		var timer = setTimeout(function () { if (fail) { fail.hidden = false; } }, 20000);
		frame.addEventListener('load', function () {
			clearTimeout(timer);
			if (fail) { fail.hidden = true; }
		});
		frame.setAttribute('src', frame.getAttribute('data-src'));
	}
	function visiblePane() {
		return reader.querySelector('[data-reader-pane]:not([hidden])');
	}

	reader.addEventListener('toggle', function () {
		if (reader.open) { load(visiblePane()); }
	});
	reader.querySelectorAll('[data-reader-lang]').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var lang = btn.getAttribute('data-reader-lang');
			reader.querySelectorAll('[data-reader-lang]').forEach(function (b) {
				b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
			});
			reader.querySelectorAll('[data-reader-pane]').forEach(function (p) {
				p.hidden = p.getAttribute('data-reader-pane') !== lang;
			});
			load(visiblePane());
		});
	});
}());
