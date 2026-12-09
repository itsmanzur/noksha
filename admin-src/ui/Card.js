import { createElement } from '@wordpress/element';

export function Card({ title, actions, footer, children, className = '', padding = true }) {
	return createElement(
		'section',
		{ className: ['bpr-ui-card', padding ? 'has-padding' : '', className].filter(Boolean).join(' ') },
		title || actions
			? createElement(
					'header',
					{ className: 'bpr-ui-card-header' },
					title ? createElement('h3', { className: 'bpr-ui-card-title' }, title) : createElement('span'),
					actions ? createElement('div', { className: 'bpr-ui-card-actions' }, actions) : null,
				)
			: null,
		createElement('div', { className: 'bpr-ui-card-body' }, children),
		footer ? createElement('footer', { className: 'bpr-ui-card-footer' }, footer) : null,
	);
}