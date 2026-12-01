import { createElement } from '@wordpress/element';

export function FieldWrap({ id, label, help, error, required, children }) {
	const helpId = help ? `${id}-help` : undefined;
	const errId = error ? `${id}-error` : undefined;
	const describedBy = [errId, helpId].filter(Boolean).join(' ') || undefined;

	return createElement(
		'div',
		{ className: 'nk-ui-field' + (error ? ' is-error' : '') },
		label
			? createElement(
					'label',
					{ className: 'nk-ui-label', htmlFor: id },
					label,
					required ? createElement('span', { className: 'nk-ui-required', 'aria-hidden': true }, ' *') : null,
				)
			: null,
		// Always the same wrapper: if it came and went with the error or help text,
		// React would rebuild the input and the cursor would jump out of it while typing.
		createElement('div', { className: 'nk-ui-field-control' }, children(describedBy)),
		error
			? createElement('p', { id: errId, className: 'nk-ui-field-error', role: 'alert' }, error)
			: null,
		help && !error
			? createElement('p', { id: helpId, className: 'nk-ui-field-help' }, help)
			: null,
	);
}