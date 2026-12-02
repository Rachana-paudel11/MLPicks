/**
 * Gutenberg Block: MLPicks Recommendations
 *
 * Registers a native block in the WordPress block editor with live preview
 * and sidebar controls for layout, count, heading, and metadata toggles.
 *
 * @package MLPicks
 */
(function (wp) {
	'use strict';

	var registerBlockType = wp.blocks.registerBlockType;
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor ? wp.blockEditor.InspectorControls : wp.editor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var RangeControl = wp.components.RangeControl;
	var TextControl = wp.components.TextControl;
	var ToggleControl = wp.components.ToggleControl;
	var serverSideRender = wp.serverSideRender || wp.components.ServerSideRender;

	if (!registerBlockType) {
		return;
	}

	registerBlockType('mlpicks/recommendations', {
		title: __('MLPicks Recommendations', 'mlpicks'),
		description: __('Display related posts, recent articles, or personalized recommendations.', 'mlpicks'),
		icon: 'grid-view',
		category: 'widgets',
		keywords: [
			__('related posts', 'mlpicks'),
			__('recommendations', 'mlpicks'),
			__('mlpicks', 'mlpicks')
		],
		attributes: {
			type: {
				type: 'string',
				default: 'related'
			},
			count: {
				type: 'number',
				default: 4
			},
			layout: {
				type: 'string',
				default: 'grid'
			},
			heading: {
				type: 'string',
				default: ''
			},
			show_date: {
				type: 'boolean',
				default: false
			},
			show_category: {
				type: 'boolean',
				default: false
			},
			show_reading_time: {
				type: 'boolean',
				default: false
			}
		},
		edit: function (props) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;

			var inspector = el(
				InspectorControls,
				{},
				el(
					PanelBody,
					{ title: __('Recommendation Settings', 'mlpicks'), initialOpen: true },
					el(SelectControl, {
						label: __('Content Type', 'mlpicks'),
						value: attributes.type,
						options: [
							{ label: __('Related Articles (Automatic)', 'mlpicks'), value: 'related' },
							{ label: __('Recent Articles', 'mlpicks'), value: 'recent' },
							{ label: __('Most Read Articles', 'mlpicks'), value: 'most_read' },
							{ label: __('Personalized Recommendations', 'mlpicks'), value: 'recommendations' },
							{ label: __('Mid-Article Inline Callout', 'mlpicks'), value: 'inline' }
						],
						onChange: function (val) {
							setAttributes({ type: val });
						}
					}),
					attributes.type !== 'inline' && el(SelectControl, {
						label: __('Display Layout', 'mlpicks'),
						value: attributes.layout,
						options: [
							{ label: __('Card Grid', 'mlpicks'), value: 'grid' },
							{ label: __('Compact List', 'mlpicks'), value: 'list' }
						],
						onChange: function (val) {
							setAttributes({ layout: val });
						}
					}),
					attributes.type !== 'inline' && el(RangeControl, {
						label: __('Number of Articles', 'mlpicks'),
						value: attributes.count,
						min: 1,
						max: 12,
						onChange: function (val) {
							setAttributes({ count: val });
						}
					}),
					el(TextControl, {
						label: __('Custom Heading', 'mlpicks'),
						value: attributes.heading,
						placeholder: (function () {
							switch (attributes.type) {
								case 'recommendations':
									return __('Recommended for you', 'mlpicks');
								case 'most_read':
									return __('Trending Now', 'mlpicks');
								case 'recent':
									return __('Recent articles', 'mlpicks');
								case 'inline':
									return __('Read next:', 'mlpicks');
								default:
									return __('Read next', 'mlpicks');
							}
						})(),
						help: __('Leave blank to use default heading', 'mlpicks'),
						onChange: function (val) {
							setAttributes({ heading: val });
						}
					})
				),
				attributes.type !== 'inline' && el(
					PanelBody,
					{ title: __('Card Metadata', 'mlpicks'), initialOpen: false },
					el(ToggleControl, {
						label: __('Show Publish Date', 'mlpicks'),
						checked: !!attributes.show_date,
						onChange: function (val) {
							setAttributes({ show_date: val });
						}
					}),
					el(ToggleControl, {
						label: __('Show Category Badge', 'mlpicks'),
						checked: !!attributes.show_category,
						onChange: function (val) {
							setAttributes({ show_category: val });
						}
					}),
					el(ToggleControl, {
						label: __('Show Estimated Reading Time', 'mlpicks'),
						checked: !!attributes.show_reading_time,
						onChange: function (val) {
							setAttributes({ show_reading_time: val });
						}
					})
				)
			);

			var preview = attributes.type === 'recommendations'
				? el(
					'div',
					{
						className: 'mlpicks-block-placeholder',
						style: {
							padding: '16px 20px',
							background: '#f6f7f7',
							border: '1px solid #dcdcde',
							borderRadius: '4px',
							color: '#1d2327'
						}
					},
					el('strong', { style: { display: 'block', marginBottom: '4px' } }, attributes.heading || __('Recommended for you', 'mlpicks')),
					el('span', { style: { fontSize: '13px', color: '#50575e' } }, __('Personalized cards populate per visitor on the live page (' + attributes.count + ' items, ' + attributes.layout + ' layout).', 'mlpicks'))
				)
				: (serverSideRender
					? el(serverSideRender, {
						block: 'mlpicks/recommendations',
						attributes: attributes
					})
					: el('div', { className: 'mlpicks-block-placeholder' }, __('MLPicks Recommendations (Save or preview post to view)', 'mlpicks')));

			return el(
				'div',
				{ className: 'mlpicks-block-editor-wrapper' },
				inspector,
				preview
			);
		},
		save: function () {
			return null;
		}
	});
})(window.wp);
