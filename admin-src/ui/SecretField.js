import { createElement, useEffect, useId, useRef, useState } from '@wordpress/element';
import { Eye, EyeOff } from 'lucide-react';
import { Button } from './Button';
import { IconButton } from './IconButton';
import { Input } from './Input';

const DOTS = '••••••••';

/**
 * A key or password. The parent holds what is typed (value) and saves it; a saved
 * one is never shown, only replaced. Save and Remove appear when they have a handler.
 */
export function SecretField({
	label,
	help,
	error,
	value = '',
	onChange,
	onSave,
	onRemove,
	saved = false,
	lockedByConstant = false,
	placeholder,
	saveLabel = 'Save',
	replaceLabel = 'Replace',
	removeLabel = 'Remove',
	savedLabel = 'Saved',
	lockedHelp = 'Defined in wp-config.php and cannot be changed here.',
	showLabel = 'Show secret',
	hideLabel = 'Hide secret',
}) {
	const id = `bpr-secret-${useId()}`;
	const [visible, setVisible] = useState(false);
	const [replacing, setReplacing] = useState(false);
	const typed = useRef(false);

	// Emptied by the parent (saved or discarded), not by typing: back to the saved look.
	useEffect(() => {
		if (value === '' && !typed.current) {
			setReplacing(false);
			setVisible(false);
		}
		typed.current = false;
	}, [value]);

	useEffect(() => {
		if (replacing) {
			document.getElementById(id)?.focus();
		}
	}, [replacing, id]);

	if (lockedByConstant) {
		return createElement(
			'div',
			{ className: 'bpr-ui-secret-field is-locked' },
			createElement(Input, { label, help: help || lockedHelp, value: DOTS, readOnly: true }),
			createElement('span', { className: 'bpr-ui-secret-saved' }, savedLabel),
		);
	}

	const masked = saved && !replacing && value === '';

	return createElement(
		'div',
		{ className: 'bpr-ui-secret-field' },
		createElement(Input, {
			id,
			label,
			help,
			error,
			type: visible && !masked ? 'text' : 'password',
			// Keeps the browser from filling in the WordPress login.
			autoComplete: 'new-password',
			spellCheck: false,
			value: masked ? DOTS : value,
			placeholder,
			onChange: (e) => {
				typed.current = true;
				setReplacing(true);
				onChange?.(e.target.value);
			},
			readOnly: masked,
		}),
		createElement(
			'div',
			{ className: 'bpr-ui-secret-actions' },
			masked
				? createElement(
						'div',
						{ className: 'bpr-ui-secret-saved-row' },
						createElement('span', { className: 'bpr-ui-secret-saved' }, savedLabel),
						createElement(Button, { variant: 'secondary', size: 'sm', onClick: () => setReplacing(true) }, replaceLabel),
						onRemove ? createElement(Button, { variant: 'ghost', size: 'sm', onClick: () => onRemove() }, removeLabel) : null,
					)
				: createElement(IconButton, {
						icon: visible ? EyeOff : Eye,
						'aria-label': visible ? hideLabel : showLabel,
						onClick: () => setVisible((v) => !v),
					}),
			onSave && !masked
				? createElement(Button, { variant: 'primary', size: 'sm', onClick: () => onSave(value), disabled: !value }, saveLabel)
				: null,
		),
	);
}
