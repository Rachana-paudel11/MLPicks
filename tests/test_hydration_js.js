/**
 * Regression test: exercises assets/js/mlpicks-recommendations.js hydration
 * for both grid and list layouts in a lightweight DOM + fetch mock.
 *
 * Run:
 *   node tests/test_hydration_js.js
 */
'use strict';

const fs   = require('fs');
const path = require('path');
const vm   = require('vm');

function makeListEl(classes) {
	return {
		className: classes,
		innerHTML: '<li class="mlpicks-card mlpicks-card-placeholder" aria-hidden="true"></li>',
		matchesSelector(sel) {
			const parts = sel.split(',').map((s) => s.trim().replace(/^\./, ''));
			const own   = this.className.split(/\s+/);
			return parts.some((cls) => own.includes(cls));
		}
	};
}

function makeContainer(layout, listEl) {
	const attrs = {
		'data-endpoint': 'http://localhost/wp-json/mlpicks/v1/recommendations',
		'data-count': '2',
		'data-exclude': '0'
	};
	return {
		layout,
		style: { display: '' },
		listEl,
		getAttribute(name) {
			return Object.prototype.hasOwnProperty.call(attrs, name) ? attrs[name] : null;
		},
		setAttribute(name, val) {
			attrs[name] = String(val);
		},
		querySelector(sel) {
			return listEl.matchesSelector(sel) ? listEl : null;
		}
	};
}

const gridListEl = makeListEl('mlpicks-grid mlpicks-recommendations-grid mlpicks-recommendations-items');
const listListEl = makeListEl('mlpicks-list mlpicks-recommendations-list mlpicks-recommendations-items');

const gridContainer = makeContainer('grid', gridListEl);
const listContainer = makeContainer('list', listListEl);

let fetchCalls = 0;

const sandbox = {
	console,
	encodeURI,
	parseInt,
	Array,
	JSON,
	Boolean,
	window: {
		mlpicks_has_consent: () => true
	},
	localStorage: {
		getItem: () => JSON.stringify([{ id: 10, time: 1700000000 }])
	},
	document: {
		readyState: 'complete',
		addEventListener() {},
		createElement() {
			return {
				_text: '',
				appendChild(node) {
					this._text = node.text;
				},
				get innerHTML() {
					return this._text
						.replace(/&/g, '&amp;')
						.replace(/</g, '&lt;')
						.replace(/>/g, '&gt;');
				}
			};
		},
		createTextNode(text) {
			return { text: String(text) };
		},
		querySelectorAll(sel) {
			if (sel.includes('.mlpicks-recommendations-container')) {
				return [gridContainer, listContainer];
			}
			return [];
		}
	},
	fetch(url, opts) {
		fetchCalls++;
		return Promise.resolve({
			ok: true,
			json() {
				return Promise.resolve({
					items: [
						{ id: 101, title: 'First Card', url: 'https://example.test/first', thumb_url: '', excerpt: 'Summary one' },
						{ id: 102, title: 'Second Card', url: 'https://example.test/second', thumb_url: 'https://example.test/img.jpg', excerpt: '' }
					]
				});
			}
		});
	}
};

const scriptPath = path.join(__dirname, '..', 'assets', 'js', 'mlpicks-recommendations.js');
const code       = fs.readFileSync(scriptPath, 'utf8');
vm.runInNewContext(code, sandbox, { filename: 'mlpicks-recommendations.js' });

// Flush microtasks for fetch().then().then().
setImmediate(() => {
	let failed = 0;
	function check(label, cond) {
		if (cond) {
			console.log('[PASS] ' + label);
		} else {
			console.log('[FAIL] ' + label);
			failed++;
		}
	}

	check('HYDRATE-JS fetch called for both grid and list containers', fetchCalls === 2);

	for (const [name, c] of [['grid', gridContainer], ['list', listContainer]]) {
		const html = c.listEl.innerHTML;
		check(`HYDRATE-JS ${name}: placeholders removed`, !html.includes('mlpicks-card-placeholder'));
		check(`HYDRATE-JS ${name}: personalized cards rendered`, html.includes('mlpicks-card-personalized'));
		check(`HYDRATE-JS ${name}: clickable card links rendered`, html.includes('<a href="https://example.test/first" class="mlpicks-card-link">'));
		check(`HYDRATE-JS ${name}: container remains visible`, c.style.display !== 'none');
		check(`HYDRATE-JS ${name}: data-hydrated="1" set`, c.getAttribute('data-hydrated') === '1');
	}

	process.exit(failed > 0 ? 1 : 0);
});
