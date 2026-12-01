/* My Group (#308): long shared reflections collapse to about six lines with a
 * See more / See less button, only in day sections the server marked with
 * data-jl-clamp. Display only: without this script every text shows in full,
 * and a body is never clamped unless it has a button to open it. */
(function () {
	'use strict';
	var feed = document.querySelector('.jl-group-feed');
	if (!feed) { return; }
	var more = feed.getAttribute('data-more');
	var less = feed.getAttribute('data-less');
	var CLAMP = 'jl-clamped';
	var BODY = 'article.jl-post > p.jl-excerpt';

	function each(root, selector, fn) {
		Array.prototype.forEach.call(root.querySelectorAll(selector), fn);
	}

	// Draw the body and its button for the current state (body.jlOpen).
	function render(body) {
		var button = body.jlButton;
		body.classList.toggle(CLAMP, !!button && !body.jlOpen);
		if (button) {
			button.setAttribute('aria-expanded', body.jlOpen ? 'true' : 'false');
			button.textContent = body.jlOpen ? less : more;
		}
	}

	// The height of the sticky navigation that covers the top of the viewport.
	function navHeight() {
		var nav = document.querySelector('.jl-nav');
		return nav ? nav.offsetHeight : 0;
	}

	function toggle(body) {
		var button = body.jlButton;
		var post = body.parentNode;
		var collapsing = !!body.jlOpen;
		// Collapsing from below the card's top: keep the button where the finger is.
		// Expanding: keep the text where it is, so reading continues downwards.
		var mark = collapsing ? button : body;
		var hold = !collapsing || post.getBoundingClientRect().top < navHeight();
		var before = mark.getBoundingClientRect().top;
		body.jlOpen = !collapsing;
		render(body);
		if (hold) {
			var moved = mark.getBoundingClientRect().top - before;
			if (moved) { window.scrollBy(0, moved); }
		}
		if (collapsing) {
			button.focus({ preventScroll: true });
			// A button that was low or high on the screen must still be visible.
			var box = button.getBoundingClientRect();
			if (box.top < navHeight() || box.bottom > window.innerHeight) {
				button.scrollIntoView({ block: 'center' });
			}
		}
	}

	function makeButton(body) {
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'jl-more';
		button.setAttribute('aria-controls', body.id);
		button.addEventListener('click', function () { toggle(body); });
		body.parentNode.insertBefore(button, body.nextSibling);
		return button;
	}

	// Give the body a button only while its text really is taller than the clamp.
	function measure(body) {
		body.classList.add(CLAMP);
		if (!body.clientHeight) { render(body); return; } // Not laid out: decide later.
		if (body.scrollHeight > body.clientHeight + 1) {
			if (!body.jlButton) { body.jlButton = makeButton(body); }
		} else if (body.jlButton && body.jlButton !== document.activeElement) {
			body.parentNode.removeChild(body.jlButton);
			body.jlButton = null;
		}
		render(body);
	}

	// Closed day sections have no layout, so they are measured when opened.
	function measureGroup(group) {
		if (group.open) { each(group, BODY, measure); }
	}

	function measureAll() {
		each(feed, 'details.jl-day-group[data-jl-clamp]', measureGroup);
	}

	// A link to a post (#jl-post-12) opens its day and shows the whole text.
	function showLinked() {
		var match = /^#(jl-post-\d+)$/.exec(window.location.hash);
		var post = match && document.getElementById(match[1]);
		if (!post || !feed.contains(post)) { return; }
		var group = post.closest('details.jl-day-group');
		if (group) {
			group.open = true;
			if (group.hasAttribute('data-jl-clamp')) {
				measureGroup(group);
				each(group, '#' + match[1] + ' > p.jl-excerpt', function (body) {
					body.jlOpen = true;
					render(body);
				});
			}
		}
		post.scrollIntoView();
	}

	each(feed, 'details.jl-day-group[data-jl-clamp]', function (group) {
		group.addEventListener('toggle', function () { measureGroup(group); });
	});
	measureAll();
	showLinked();
	window.addEventListener('hashchange', showLinked);

	// A link on a hidden line can still be reached with Tab, so focus inside a
	// collapsed body opens it, as See more would. Focus stays where it is.
	feed.addEventListener('focusin', function (event) {
		var body = event.target.closest('p.jl-excerpt');
		if (body && body.jlButton && !body.jlOpen) {
			body.jlOpen = true;
			render(body);
			// The browser aimed its scroll at the collapsed text, so a link further
			// down can be left off screen: centre it, as the browser would have.
			var box = event.target.getBoundingClientRect();
			if (box.top < navHeight() || box.bottom > window.innerHeight) {
				event.target.scrollIntoView({ block: 'center' });
			}
		}
	});

	// Only a width change rewraps text; phones also "resize" as the address bar hides.
	var width = window.innerWidth;
	var timer = null;
	window.addEventListener('resize', function () {
		clearTimeout(timer);
		timer = setTimeout(function () {
			if (window.innerWidth === width) { return; }
			width = window.innerWidth;
			measureAll();
		}, 150);
	});
	if (document.fonts && document.fonts.ready) { document.fonts.ready.then(measureAll); }
}());
