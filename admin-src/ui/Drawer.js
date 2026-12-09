import { createElement, useEffect } from '@wordpress/element';
import { X } from 'lucide-react';
import { IconButton } from './IconButton';

export function Drawer({ open, onClose, title, children, width = 400, closeLabel = 'Close' }) {
	useEffect(() => {
		if (!open) {
			return undefined;
		}
		function onKey(e) {
			if (e.key === 'Escape') {
				onClose?.();
			}
		}
		document.addEventListener('keydown', onKey);
		return () => document.removeEventListener('keydown', onKey);
	}, [open, onClose]);

	if (!open) {
		return null;
	}

	return createElement(
		'div',
		{ className: 'bpr-ui-drawer-root' },
		createElement('button', {
			type: 'button',
			className: 'bpr-ui-drawer-overlay',
			'aria-label': closeLabel,
			onClick: () => onClose?.(),
		}),
		createElement(
			'aside',
			{
				className: 'bpr-ui-drawer',
				style: { '--bpr-drawer-width': typeof width === 'number' ? `${width}px` : width },
				role: 'dialog',
				'aria-modal': true,
				'aria-label': title || 'Drawer',
			},
			createElement(
				'header',
				{ className: 'bpr-ui-drawer-header' },
				title ? createElement('h2', { className: 'bpr-ui-drawer-title' }, title) : null,
				createElement(IconButton, { icon: X, 'aria-label': closeLabel, onClick: () => onClose?.() }),
			),
			createElement('div', { className: 'bpr-ui-drawer-body' }, children),
		),
	);
}