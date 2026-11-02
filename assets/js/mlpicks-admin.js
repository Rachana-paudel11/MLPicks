/**
 * MLPicks Admin Scripts
 *
 * Tab switching and clipboard copy handler for MLPicks admin settings.
 *
 * @package MLPicks
 */

/* global wp */

( function() {
	'use strict';

	/**
	 * Copy shortcode to clipboard with user feedback.
	 *
	 * @param {HTMLElement} btn The clicked button element.
	 * @param {string} text The shortcode text to copy.
	 */
	window.mlpicksCopyShortcode = function( btn, text ) {
		if ( ! btn || ! text ) {
			return;
		}

		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text );
		} else {
			var ta = document.createElement( 'textarea' );
			ta.value = text;
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild( ta );
			ta.select();
			document.execCommand( 'copy' );
			document.body.removeChild( ta );
		}

		var copiedText = ( typeof wp !== 'undefined' && wp.i18n && wp.i18n.__ )
			? wp.i18n.__( 'Copied!', 'mlpicks' )
			: 'Copied!';

		var orig = btn.innerHTML;
		btn.innerHTML = '<span class="dashicons dashicons-yes-alt" style="vertical-align: text-top; font-size: 16px; width: 16px; height: 16px; margin-right: 4px;"></span>' + copiedText;

		setTimeout( function() {
			btn.innerHTML = orig;
		}, 2000 );
	};

	/**
	 * Initialize settings tab switching and state restoration.
	 */
	document.addEventListener( 'DOMContentLoaded', function() {
		var tabs = document.querySelectorAll( '.mlpicks-tab-nav .nav-tab' );
		var panels = document.querySelectorAll( '.mlpicks-tab-panel' );
		var submitWrap = document.querySelector( '.mlpicks-submit-wrap' );

		if ( ! tabs.length || ! panels.length ) {
			return;
		}

		function switchTab( targetId ) {
			if ( ! targetId ) {
				return;
			}
			var activeTab = document.querySelector( '.mlpicks-tab-nav .nav-tab[data-tab="' + targetId + '"]' );
			var activePanel = document.getElementById( targetId );
			if ( ! activeTab || ! activePanel ) {
				return;
			}

			tabs.forEach( function( t ) {
				t.classList.remove( 'nav-tab-active' );
			} );
			panels.forEach( function( p ) {
				p.style.display = 'none';
				p.classList.remove( 'is-active' );
			} );

			activeTab.classList.add( 'nav-tab-active' );
			activePanel.style.display = 'block';
			activePanel.classList.add( 'is-active' );

			if ( submitWrap ) {
				submitWrap.style.display = 'block';
			}

			try {
				localStorage.setItem( 'mlpicks_active_tab', targetId );
			} catch ( e ) {}
		}

		tabs.forEach( function( tab ) {
			tab.addEventListener( 'click', function( e ) {
				e.preventDefault();
				var targetId = this.getAttribute( 'data-tab' );
				switchTab( targetId );
				if ( window.history && window.history.replaceState ) {
					window.history.replaceState( null, null, '#' + targetId.replace( 'mlpicks-tab-', '' ) );
				}
			} );
		} );

		var hash = window.location.hash ? 'mlpicks-tab-' + window.location.hash.replace( '#', '' ) : null;
		var saved = null;
		try {
			saved = localStorage.getItem( 'mlpicks_active_tab' );
		} catch ( e ) {}

		var initial = hash || saved || 'mlpicks-tab-display';
		if ( document.getElementById( initial ) ) {
			switchTab( initial );
		} else {
			switchTab( 'mlpicks-tab-display' );
		}
	} );
} )();
