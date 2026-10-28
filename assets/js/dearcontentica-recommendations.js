/**
 * DearContentica - Personalized Recommendations Hydration
 * Checks consent, reads local history, queries /recommendations, and hydrates cards with zero CLS.
 *
 * @package DearContentica
 */

(function () {
	'use strict';

	/**
	 * Verify visitor privacy consent for preferences/history.
	 *
	 * @return {boolean} True if personalization consent is permitted.
	 */
	function hasConsent() {
		if (typeof window.dearc_has_consent === 'function') {
			return Boolean( window.dearc_has_consent() );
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
				var raw = localStorage.getItem( 'dearc_history' );
				if (raw) {
					var parsed = JSON.parse( raw );
					if (Array.isArray( parsed )) {
						history = parsed;
					}
				}
			} catch (e) {}
		}

		var sep = endpoint.indexOf( '?' ) === -1 ? '?' : '&';
		var url = endpoint + sep +
			'count=' + encodeURIComponent( count ) +
			(exclude > 0 ? '&exclude=' + encodeURIComponent( exclude ) : '') +
			'&history=' + encodeURIComponent( JSON.stringify( history ) );

		fetch( url, { method: 'GET', headers: { 'Accept': 'application/json' } } )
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
						return;
					}
					var grid = container.querySelector( '.dearc-recommendations-grid' );
					if ( ! grid) {
						return;
					}

					var html = '';
					for (var i = 0; i < data.items.length; i++) {
						var item = data.items[i];
						html    += '<li class="dearc-card dearc-card-personalized" data-discovery-type="personalized">';
						html    += '<a href="' + encodeURI( item.url ) + '" class="dearc-card-link">';
						if (item.thumb_url) {
							html += '<span class="dearc-thumb-wrap"><img src="' + encodeURI( item.thumb_url ) + '" class="dearc-thumb wp-post-image" alt="" loading="lazy" /></span>';
						}
						html += '<span class="dearc-card-title">' + escapeHtml( item.title ) + '</span>';
						html += '</a></li>';
					}
					grid.innerHTML = html;
				}
			)
			.catch( function () {} );
	}

	/**
	 * Find and hydrate all recommendation containers on the page.
	 */
	function init() {
		var containers = document.querySelectorAll( '.dearc-recommendations-container' );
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
