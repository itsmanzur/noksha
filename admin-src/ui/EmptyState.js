import { createElement } from '@wordpress/element';

export function EmptyState({ icon: Icon, title, description, action }) {
	return createElement(
		'div',
		{ className: 'bpr-ui-empty' },
		Icon ? createElement(Icon, { className: 'bpr-ui-empty-icon', size: 40, 'aria-hidden': true }) : null,
		title ? createElement('h3', { className: 'bpr-ui-empty-title' }, title) : null,
		description ? createElement('p', { className: 'bpr-ui-empty-desc' }, description) : null,
		action ? createElement('div', { className: 'bpr-ui-empty-action' }, action) : null,
	);
}