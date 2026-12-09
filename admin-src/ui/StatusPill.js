import { createElement } from '@wordpress/element';

const STATUS_VAR = {
	pending: '--bpr-status-pending',
	awaiting_payment: '--bpr-status-awaiting',
	confirmed: '--bpr-status-confirmed',
	no_answer: '--bpr-status-no-answer',
	fake: '--bpr-status-fake',
	paid: '--bpr-status-paid',
	shipped: '--bpr-status-shipped',
	delivered: '--bpr-status-delivered',
	returned: '--bpr-status-returned',
	cancelled: '--bpr-status-cancelled',
};

export function StatusPill({ status, label, className = '' }) {
	const token = STATUS_VAR[status] || '--bpr-status-pending';
	const text = label ?? status?.replace(/_/g, ' ');
	return createElement(
		'span',
		{
			className: ['bpr-ui-status-pill', className].filter(Boolean).join(' '),
			style: { '--bpr-status-color': `var(${token})` },
		},
		text,
	);
}