/**
 * DearContentica - Anonymous Click Tracker
 * Lightweight Vanilla JS (no jQuery). Compatible with page caching.
 */
(function () {
	'use strict';

	document.addEventListener('click', function (event) {
		var link = event.target.closest('.dearc-related-container a');
		if (!link) {
			return;
		}

		var container = link.closest('.dearc-related-container');
		if (!container) {
			return;
		}

		var postId = container.getAttribute('data-post-id');
		var endpoint = container.getAttribute('data-endpoint');
		var card = link.closest('.dearc-card');
		var relatedId = card ? card.getAttribute('data-related-id') : link.getAttribute('data-related-id');

		if (!postId || !relatedId || !endpoint) {
			return;
		}

		var data = new FormData();
		data.append('post_id', postId);
		data.append('related_post_id', relatedId);

		if (navigator.sendBeacon) {
			navigator.sendBeacon(endpoint, data);
		} else if (window.fetch) {
			fetch(endpoint, {
				method: 'POST',
				body: data,
				keepalive: true
			}).catch(function () {});
		}
	});
})();
