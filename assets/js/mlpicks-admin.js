/**
 * MLPicks Admin Scripts
 *
 * Tab switching, clipboard copy handler, and interactive shortcode builder.
 *
 * @package MLPicks
 */

/* global wp */

(function () {
	'use strict';

	/**
	 * Copy shortcode to clipboard with user feedback.
	 * Dynamically reads the current input value rather than a stale static string.
	 *
	 * @param {HTMLElement} btn The clicked button element.
	 * @param {string} fallbackText The fallback shortcode text if input is not found.
	 */
	window.mlpicksCopyShortcode = function (btn, fallbackText) {
		if (!btn) {
			return;
		}

		var row = btn.closest('.mlpicks-sc-row');
		var input = row ? row.querySelector('.mlpicks-sc-input') : null;
		var textToCopy = (input && input.value) ? input.value : (fallbackText || '');

		if (!textToCopy) {
			return;
		}

		function showStatus(success) {
			var orig = btn.innerHTML;
			var statusText = success
				? ((typeof wp !== 'undefined' && wp.i18n && wp.i18n.__) ? wp.i18n.__('Copied', 'mlpicks') : 'Copied')
				: ((typeof wp !== 'undefined' && wp.i18n && wp.i18n.__) ? wp.i18n.__('Copy failed', 'mlpicks') : 'Copy failed');
			var iconClass = success ? 'dashicons-yes-alt' : 'dashicons-warning';

			btn.classList.remove('is-copied', 'is-copy-error');
			btn.classList.add(success ? 'is-copied' : 'is-copy-error');
			btn.innerHTML = '<span class="dashicons ' + iconClass + '" aria-hidden="true"></span>' + statusText;

			setTimeout(function () {
				btn.classList.remove('is-copied', 'is-copy-error');
				btn.innerHTML = orig;
			}, 2000);
		}

		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(textToCopy).then(function () {
				showStatus(true);
			}).catch(function () {
				try {
					var ta = document.createElement('textarea');
					ta.value = textToCopy;
					ta.style.position = 'fixed';
					ta.style.opacity = '0';
					document.body.appendChild(ta);
					ta.select();
					var ok = document.execCommand('copy');
					document.body.removeChild(ta);
					showStatus(ok);
				} catch (err) {
					showStatus(false);
				}
			});
		} else {
			try {
				var ta = document.createElement('textarea');
				ta.value = textToCopy;
				ta.style.position = 'fixed';
				ta.style.opacity = '0';
				document.body.appendChild(ta);
				ta.select();
				var ok = document.execCommand('copy');
				document.body.removeChild(ta);
				showStatus(ok);
			} catch (err) {
				showStatus(false);
			}
		}
	};

	/**
	 * Initialize interactive shortcode builder with Option 2:
	 * Add / remove toggle badges showing current values and quick remove (x).
	 */
	function initShortcodeBuilder() {
		var lastFocusedInputByCard = new WeakMap();

		// Dropdown switcher: show only the selected shortcode card.
		var typeSelect = document.getElementById('mlpicks-sc-type-select');
		var typeHint   = document.getElementById('mlpicks-sc-type-hint');
		var typeDescriptions = {
			related: 'Matches the topic and categories of the current article.',
			recent: 'Shows the newest published articles on your site.',
			most_read: 'Shows articles with the highest view counts over your chosen window.',
			recommendations: 'Personalizes suggestions per visitor from their recent reading history.',
			comparison: 'Pairs the current article side-by-side with comparable alternatives.',
			inline: 'Places a single recommended article link mid-content.'
		};

		if (typeSelect) {
			var syncSelectedShortcodeCard = function () {
				var selected = typeSelect.value;
				var scCards  = document.querySelectorAll('.mlpicks-sc-card[data-sc-type]');
				scCards.forEach(function (card) {
					if (card.getAttribute('data-sc-type') === selected) {
						card.removeAttribute('hidden');
						var firstInput = card.querySelector('.mlpicks-sc-input');
						if (firstInput) {
							highlightActiveChips(card, firstInput);
						}
					} else {
						card.setAttribute('hidden', 'hidden');
					}
				});
				if (typeHint && typeDescriptions[selected]) {
					typeHint.textContent = typeDescriptions[selected];
				}
				try {
					localStorage.setItem('mlpicks_active_sc_type', selected);
				} catch (e) { }
			};

			try {
				var savedType = localStorage.getItem('mlpicks_active_sc_type');
				if (savedType && typeSelect.querySelector('option[value="' + savedType + '"]')) {
					typeSelect.value = savedType;
				}
			} catch (e) { }
			syncSelectedShortcodeCard();

			typeSelect.addEventListener('change', syncSelectedShortcodeCard);
		}

		// Track focused input per shortcode card so chips know which snippet to edit.
		var allInputs = document.querySelectorAll('.mlpicks-sc-input');
		allInputs.forEach(function (input) {
			var card = input.closest('.mlpicks-sc-card');
			if (card) {
				input.addEventListener('focus', function () {
					lastFocusedInputByCard.set(card, input);
					highlightActiveChips(card, input);
				});

				input.addEventListener('input', function () {
					highlightActiveChips(card, input);
				});
			}
		});

		/**
		 * Setup chip DOM elements: '+ ' prefix, text code, and 'x' remove button.
		 */
		var allChips = document.querySelectorAll('.mlpicks-attr-chip[data-attribute]');
		allChips.forEach(function (chip) {
			var attr = chip.getAttribute('data-attribute');
			var code = chip.querySelector('code');

			if (code && !chip.querySelector('.mlpicks-chip-text')) {
				// Remove old help icon that confused users
				var oldIcon = chip.querySelector('.dashicons-editor-help');
				if (oldIcon) {
					oldIcon.remove();
				}

				code.className = 'mlpicks-chip-text';
				code.textContent = attr;

				var prefix = document.createElement('span');
				prefix.className = 'mlpicks-chip-prefix';
				prefix.textContent = '+ ';
				chip.insertBefore(prefix, code);

				var removeBtn = document.createElement('span');
				removeBtn.className = 'mlpicks-chip-remove';
				removeBtn.setAttribute('role', 'button');
				removeBtn.setAttribute('tabindex', '-1');
				removeBtn.setAttribute('title', (typeof wp !== 'undefined' && wp.i18n && wp.i18n.__) ? wp.i18n.__('Remove attribute', 'mlpicks') : 'Remove attribute');
				removeBtn.innerHTML = '&times;';

				if (code.nextSibling) {
					chip.insertBefore(removeBtn, code.nextSibling);
				} else {
					chip.appendChild(removeBtn);
				}
			}
		});

		/**
		 * Synchronize active chips with shortcode text:
		 * - When in shortcode: show attribute="value" and show 'x' remove button.
		 * - When not in shortcode: show + attribute and hide 'x'.
		 *
		 * @param {HTMLElement} card The parent shortcode card.
		 * @param {HTMLInputElement} input The active shortcode input.
		 */
		function highlightActiveChips(card, input) {
			if (!card || !input) {
				return;
			}
			var val = input.value || '';
			var chips = card.querySelectorAll('.mlpicks-attr-chip[data-attribute]');

			chips.forEach(function (chip) {
				var attr = chip.getAttribute('data-attribute');
				if (!attr) {
					return;
				}

				var label = chip.querySelector('.mlpicks-chip-text');
				var prefix = chip.querySelector('.mlpicks-chip-prefix');
				var removeBtn = chip.querySelector('.mlpicks-chip-remove');

				var regex = new RegExp('\\b' + attr + '=(["\'])(.*?)\\1', 'i');
				var match = val.match(regex);

				if (match) {
					chip.classList.add('is-active');
					if (label) {
						label.textContent = attr + '="' + match[2] + '"';
					}
					if (prefix) {
						prefix.style.display = 'none';
					}
					if (removeBtn) {
						removeBtn.style.display = 'inline-flex';
					}
				} else {
					chip.classList.remove('is-active');
					if (label) {
						label.textContent = attr;
					}
					if (prefix) {
						prefix.style.display = 'inline';
					}
					if (removeBtn) {
						removeBtn.style.display = 'none';
					}
				}
			});
		}

		// Initial synchronization for each card snippet.
		document.querySelectorAll('.mlpicks-sc-card').forEach(function (card) {
			var firstInput = card.querySelector('.mlpicks-sc-row:last-of-type .mlpicks-sc-input') || card.querySelector('.mlpicks-sc-input');
			if (firstInput) {
				highlightActiveChips(card, firstInput);
			}
		});

		/**
		 * Handle click on attribute chips:
		 * - Click on 'x': removes the attribute from the shortcode.
		 * - Click on chip body when active: cycles options or highlights text for instant typing.
		 * - Click on chip body when inactive: inserts attribute with default value.
		 */
		function handleChipInteraction(chip, e) {
			var card = chip.closest('.mlpicks-sc-card');
			if (!card) {
				return;
			}

			// Find target input: prefer last focused, or the configurable second row, or first row.
			var targetInput = lastFocusedInputByCard.get(card);
			if (!targetInput) {
				var rows = card.querySelectorAll('.mlpicks-sc-row .mlpicks-sc-input');
				targetInput = rows.length > 1 ? rows[1] : rows[0];
			}

			if (!targetInput) {
				return;
			}

			var attr = chip.getAttribute('data-attribute');
			var defVal = chip.getAttribute('data-default-val') || '';
			var rawOptions = chip.getAttribute('data-options');
			var options = rawOptions ? rawOptions.split(',') : null;
			var val = targetInput.value;

			var isRemoveClick = e.target && e.target.closest && e.target.closest('.mlpicks-chip-remove');

			if (isRemoveClick) {
				// User clicked 'x': remove attribute from shortcode cleanly (supports both " and ').
				var removeRegex = new RegExp('\\s*\\b' + attr + '=(["\']).*?\\1', 'i');
				targetInput.value = val.replace(removeRegex, '');
				highlightActiveChips(card, targetInput);
				targetInput.focus();
				return;
			}

			// User clicked badge body.
			var attrRegex = new RegExp('(\\b' + attr + '=(["\']))(.*?)\\2', 'i');
			var match = val.match(attrRegex);

			if (match) {
				// Already in shortcode:
				if (options && options.length > 1) {
					// Cycle through available choices (e.g. grid -> list -> grid).
					var currentOpt = match[3];
					var currentIdx = options.indexOf(currentOpt);
					var nextIdx = (currentIdx + 1) % options.length;
					var nextVal = options[nextIdx];
					var startIdx = match.index + match[1].length;
					targetInput.value = val.substring(0, startIdx) + nextVal + val.substring(startIdx + match[3].length);

					targetInput.focus();
					targetInput.setSelectionRange(startIdx, startIdx + nextVal.length);
				} else {
					// Custom text: highlight value inside quotes so user can immediately type.
					var start = match.index + match[1].length;
					var end = start + match[3].length;
					targetInput.focus();
					targetInput.setSelectionRange(start, end);
				}
			} else {
				// Not in shortcode: insert before closing bracket.
				var insertStr = ' ' + attr + '="' + defVal + '"';
				var closeBracketIdx = val.lastIndexOf(']');

				if (closeBracketIdx !== -1) {
					targetInput.value = val.substring(0, closeBracketIdx).trim() + insertStr + ']';
					var selStart = val.substring(0, closeBracketIdx).trim().length + (' ' + attr + '="').length;
					var selEnd = selStart + defVal.length;
					targetInput.focus();
					targetInput.setSelectionRange(selStart, selEnd);
				} else {
					targetInput.value = val + insertStr;
					targetInput.focus();
				}
			}

			highlightActiveChips(card, targetInput);

			// Visual feedback pulse.
			chip.classList.add('mlpicks-chip-pulsed');
			setTimeout(function () {
				chip.classList.remove('mlpicks-chip-pulsed');
			}, 300);
		}

		allChips.forEach(function (chip) {
			chip.addEventListener('click', function (e) {
				e.preventDefault();
				handleChipInteraction(this, e);
			});

			chip.addEventListener('keydown', function (e) {
				if (e.key === 'Enter' || e.key === ' ' || e.keyCode === 13 || e.keyCode === 32) {
					e.preventDefault();
					handleChipInteraction(this, e);
				}
			});
		});
	}

	/**
	 * Initialize settings tab switching and state restoration.
	/**
	 * Show the "Inline injection position" row only when "Mid-article inline box" is checked.
	 */
	function initInlinePositionToggle() {
		var inlineCheckbox = document.getElementById('mlpicks_enable_inline');
		var posInput       = document.getElementById('mlpicks_inline_paragraph');
		if (!inlineCheckbox || !posInput) {
			return;
		}
		var posRow = posInput.closest('tr');
		if (!posRow) {
			return;
		}

		function syncPositionRow() {
			posRow.style.display = inlineCheckbox.checked ? '' : 'none';
		}

		syncPositionRow();
		inlineCheckbox.addEventListener('change', syncPositionRow);
	}

	/**
	 * Initialize Display & Placement sub-tabs (Placement, Card Appearance, Fallbacks).
	 */
	function initDisplaySubtabs() {
		var buttons = document.querySelectorAll('.mlpicks-subtab-btn');
		var panels  = document.querySelectorAll('.mlpicks-subtab-panel');
		if (!buttons.length || !panels.length) {
			return;
		}

		function activateSubtab(subtabId) {
			if (!subtabId) {
				return;
			}
			var target = document.getElementById(subtabId);
			if (!target) {
				return;
			}
			buttons.forEach(function (b) {
				var active = b.getAttribute('data-subtab') === subtabId;
				b.classList.toggle('is-active', active);
				b.setAttribute('aria-selected', active ? 'true' : 'false');
			});
			panels.forEach(function (p) {
				if (p.id === subtabId) {
					p.removeAttribute('hidden');
					p.classList.add('is-active');
				} else {
					p.setAttribute('hidden', 'hidden');
					p.classList.remove('is-active');
				}
			});
			try {
				localStorage.setItem('mlpicks_active_subtab', subtabId);
			} catch (e) { }
		}

		buttons.forEach(function (btn) {
			btn.addEventListener('click', function () {
				activateSubtab(btn.getAttribute('data-subtab'));
			});
		});

		var savedSubtab = null;
		try {
			savedSubtab = localStorage.getItem('mlpicks_active_subtab');
		} catch (e) { }
		if (savedSubtab && document.getElementById(savedSubtab)) {
			activateSubtab(savedSubtab);
		}
	}

	/**
	 * Initialize settings page tabs and restore active tab from URL hash or localStorage.
	 */
	document.addEventListener('DOMContentLoaded', function () {
		var tabs = document.querySelectorAll('.mlpicks-tab-nav .nav-tab');
		var panels = document.querySelectorAll('.mlpicks-tab-panel');
		var submitWrap = document.querySelector('.mlpicks-submit-wrap');

		if (!tabs.length || !panels.length) {
			return;
		}

		function switchTab(targetId) {
			if (!targetId) {
				return;
			}
			var activeTab = document.querySelector('.mlpicks-tab-nav .nav-tab[data-tab="' + targetId + '"]');
			var activePanel = document.getElementById(targetId);
			if (!activeTab || !activePanel) {
				return;
			}

			tabs.forEach(function (t) {
				t.classList.remove('nav-tab-active');
			});
			panels.forEach(function (p) {
				p.style.display = 'none';
				p.classList.remove('is-active');
			});

			activeTab.classList.add('nav-tab-active');
			activePanel.style.display = 'block';
			activePanel.classList.add('is-active');

			var topSaveBtn = document.querySelector('.mlpicks-top-save-btn');
			if (targetId === 'mlpicks-tab-shortcodes') {
				if (submitWrap) {
					submitWrap.style.display = 'none';
				}
				if (topSaveBtn) {
					topSaveBtn.style.display = 'none';
				}
			} else {
				if (submitWrap) {
					submitWrap.style.display = 'block';
				}
				if (topSaveBtn) {
					topSaveBtn.style.display = '';
				}
			}

			try {
				localStorage.setItem('mlpicks_active_tab', targetId);
			} catch (e) { }
		}

		tabs.forEach(function (tab) {
			tab.addEventListener('click', function (e) {
				e.preventDefault();
				var targetId = this.getAttribute('data-tab');
				switchTab(targetId);
				if (window.history && window.history.replaceState) {
					window.history.replaceState(null, null, '#' + targetId.replace('mlpicks-tab-', ''));
				}
			});
		});

		var hash = window.location.hash ? 'mlpicks-tab-' + window.location.hash.replace('#', '') : null;
		var saved = null;
		try {
			saved = localStorage.getItem('mlpicks_active_tab');
		} catch (e) { }

		var initial = hash || saved || 'mlpicks-tab-display';
		if (document.getElementById(initial)) {
			switchTab(initial);
		} else {
			switchTab('mlpicks-tab-display');
		}

		initShortcodeBuilder();
		initInlinePositionToggle();
		initDisplaySubtabs();
	});
})();
