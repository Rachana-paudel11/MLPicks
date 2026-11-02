/**
 * MLPicks - Anonymous Impression & Click Tracker
 * Lightweight Vanilla JS (no jQuery). Compatible with page caching.
 *
 * @package MLPicks
 */

(function () {
	'use strict';

	/**
	 * Send JSON payload via navigator.sendBeacon with Blob, or fetch with keepalive.
	 *
	 * @param {string} url Target REST endpoint.
	 * @param {Object} payload Data object to serialize.
	 */
	function sendJson(url, payload) {
		var jsonString = JSON.stringify( payload );
		if (navigator.sendBeacon && window.Blob) {
			var blob = new Blob( [jsonString], { type: 'application/json' } );
			navigator.sendBeacon( url, blob );
		} else if (window.fetch) {
			fetch(
				url,
				{
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: jsonString,
					keepalive: true
				}
			).catch( function () {} );
		}
	}

	/**
	 * Record impression for a suggestions container once per page load.
	 *
	 * @param {HTMLElement} container Related suggestions container element.
	 */
	function recordImpression(container) {
		if ( ! container || container.getAttribute( 'data-mlpicks-imp-sent' ) === '1' || container.getAttribute( 'data-mlpicks-imp-sent' ) === '1') {
			return;
		}
		container.setAttribute( 'data-mlpicks-imp-sent', '1' );
		container.setAttribute( 'data-mlpicks-imp-sent', '1' );

		var endpoint = container.getAttribute( 'data-impression-endpoint' );
		var postId   = parseInt( container.getAttribute( 'data-post-id' ), 10 );
		if ( ! endpoint || ! postId) {
			return;
		}

		var cards       = container.querySelectorAll( '.mlpicks-card[data-related-id], .mlpicks-card[data-related-id]' );
		var cardsLength = cards.length;
		var relatedIds  = [];
		for (var i = 0; i < cardsLength; i++) {
			var id = parseInt( cards[i].getAttribute( 'data-related-id' ), 10 );
			if (id && relatedIds.indexOf( id ) === -1) {
				relatedIds.push( id );
			}
		}

		if (relatedIds.length > 0) {
			sendJson(
				endpoint,
				{
					post_id: postId,
					related_ids: relatedIds
				}
			);
		}
	}

	/**
	 * Initialize viewport observation for suggestion containers.
	 */
	function initImpressionTracker() {
		var containers = document.querySelectorAll( '.mlpicks-related-container[data-impression-endpoint], .mlpicks-related-container[data-impression-endpoint]' );
		if ( ! containers || ! containers.length) {
			return;
		}

		var containersLength = containers.length;
		for (var i = 0; i < containersLength; i++) {
			var container = containers[i];
			if ('IntersectionObserver' in window) {
				var observer = new IntersectionObserver(
					function (entries, obs) {
						var entriesLength = entries.length;
						for (var j = 0; j < entriesLength; j++) {
							var entry = entries[j];
							if (entry.isIntersecting || entry.intersectionRatio >= 0.25) {
								recordImpression( entry.target );
								obs.unobserve( entry.target );
							}
						}
					},
					{
						threshold: 0.25
					}
				);
				observer.observe( container );
			} else {
				// Fallback if IntersectionObserver is unsupported in the browser.
				recordImpression( container );
			}
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener( 'DOMContentLoaded', initImpressionTracker );
	} else {
		initImpressionTracker();
	}

	/**
	 * Anonymous click tracking.
	 */
	document.addEventListener(
		'click',
		function (event) {
			var link = event.target.closest( '.mlpicks-related-container a, .mlpicks-related-container a' );
			if ( ! link) {
				return;
			}

			var container = link.closest( '.mlpicks-related-container, .mlpicks-related-container' );
			if ( ! container) {
				return;
			}

			var postId    = parseInt( container.getAttribute( 'data-post-id' ), 10 );
			var endpoint  = container.getAttribute( 'data-endpoint' );
			var card      = link.closest( '.mlpicks-card, .mlpicks-card' );
			var relatedId = parseInt( card ? card.getAttribute( 'data-related-id' ) : link.getAttribute( 'data-related-id' ), 10 );

			if ( ! postId || ! relatedId || ! endpoint) {
				return;
			}

			sendJson(
				endpoint,
				{
					post_id: postId,
					related_post_id: relatedId
				}
			);
		}
	);
})();
