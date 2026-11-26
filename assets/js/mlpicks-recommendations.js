/**
 * MLPicks - Personalized Recommendations Hydration
 * Checks consent, reads local history, queries /recommendations, and hydrates cards with zero CLS.
 *
 * @package MLPicks
 */

(function () {
	'use strict';

	/**
	 * Verify visitor privacy consent for preferences/history.
	 *
	 * @return {boolean} True if personalization consent is permitted.
	 */
	function hasConsent() {
		if (typeof window.mlpicks_has_consent === 'function') {
			return Boolean( window.mlpicks_has_consent() );
		}
		if (typeof window.wp_has_consent === 'function') {
			return Boolean( window.wp_has_consent( 'preferences' ) );
		}
		if (window.Cookiebot && window.Cookiebot.consent && ! window.Cookiebot.consent.preferences) {
			return false;
		}
		if (typeof window.cmplz_has_consent === 'function' && ! window.cmplz_has_consent( 'preferences' )) {
			return false;
		}
		return true;
	}

	/**
	 * Escape string for safe text node injection.
	 *
	 * @param {string} str Input string.
	 * @return {string} Escaped string.
	 */
	function escapeHtml(str) {
		var div = document.createElement( 'div' );
		div.appendChild( document.createTextNode( str || '' ) );
		return div.innerHTML;
	}

	/**
	 * Hydrate recommendations container.
	 *
	 * @param {HTMLElement} container Recommendations container.
	 */
	function hydrateContainer(container) {
		if ( ! container || container.getAttribute( 'data-hydrated' ) === '1') {
			return;
		}
		container.setAttribute( 'data-hydrated', '1' );

		var endpoint = container.getAttribute( 'data-endpoint' );
		var count    = parseInt( container.getAttribute( 'data-count' ), 10 ) || 4;
		var exclude  = parseInt( container.getAttribute( 'data-exclude' ), 10 ) || 0;
		if ( ! endpoint) {
			return;
		}

		var history = [];
		if (hasConsent()) {
			try {
				var raw = localStorage.getItem( 'mlpicks_history' );
				if (raw) {
					var parsed = JSON.parse( raw );
					if (Array.isArray( parsed )) {
						history = parsed;
					}
				}
			} catch (e) {}
		}

		var payload = {
			count: count,
			history: history
		};
		if (exclude > 0) {
			payload.exclude = exclude;
		}

		fetch(
			endpoint,
			{
				method: 'POST',
				headers: {
					'Content-Type': 'application/json',
					'Accept': 'application/json'
				},
				body: JSON.stringify( payload )
			}
		)
			.then(
				function (res) {
					if ( ! res.ok) {
						throw new Error( 'Failed to fetch recommendations' );
					}
					return res.json();
				}
			)
			.then(
				function (data) {
					if ( ! data || ! data.items || ! Array.isArray( data.items ) || data.items.length === 0) {
						container.style.display = 'none';
						return;
					}
					var list = container.querySelector( '.mlpicks-recommendations-items, .mlpicks-recommendations-grid, .mlpicks-recommendations-list' );
					if ( ! list) {
						return;
					}

					var html = '';
					for (var i = 0; i < data.items.length; i++) {
						var item      = data.items[i];
						var cardClass = item.thumb_url ? 'mlpicks-card-has-thumb' : 'mlpicks-card-no-thumb';
						var itemId    = parseInt( item.id, 10 ) || 0;
						html         += '<li class="mlpicks-card mlpicks-card-personalized ' + cardClass + '" data-discovery-type="personalized"' + ( itemId > 0 ? ' data-related-id="' + itemId + '"' : '' ) + '>';
						html         += '<a href="' + encodeURI( item.url ) + '" class="mlpicks-card-link">';
						if (item.thumb_url) {
							html += '<span class="mlpicks-thumb-wrap"><img src="' + encodeURI( item.thumb_url ) + '" class="mlpicks-thumb wp-post-image" alt="" loading="lazy" /></span>';
						}
						html += '<span class="mlpicks-card-body">';
						html += '<span class="mlpicks-card-title">' + escapeHtml( item.title ) + '</span>';
						if (item.excerpt && !item.thumb_url) {
							html += '<span class="mlpicks-card-excerpt">' + escapeHtml( item.excerpt ) + '</span>';
						}
						html += '</span>';
						html += '</a></li>';
					}
					list.innerHTML = html;
				}
			)
			.catch(
				function () {
					container.style.display = 'none';
				}
			);
	}

	/**
	 * Find and hydrate all recommendation containers on the page.
	 */
	function init() {
		var containers = document.querySelectorAll( '.mlpicks-recommendations-container' );
		for (var i = 0; i < containers.length; i++) {
			hydrateContainer( containers[i] );
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
})();
