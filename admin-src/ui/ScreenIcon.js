import { createElement } from '@wordpress/element';
import {
	BarChart3,
	CreditCard,
	FileText,
	Megaphone,
	Palette,
	Rocket,
	Settings,
	ShoppingBag,
	Star,
	TriangleAlert,
	Users,
} from 'lucide-react';

const ICONS = {
	pages: FileText,
	orders: ShoppingBag,
	leads: Users,
	reviews: Star,
	log: TriangleAlert,
	analytics: BarChart3,
	ads: Megaphone,
	payments: CreditCard,
	brand: Palette,
	settings: Settings,
	'go-live': Rocket,
};

/** The screen's own menu icon, beside its title. */
export function ScreenIcon({ name }) {
	const Icon = ICONS[name];
	if (!Icon) {
		return null;
	}
	return createElement(
		'span',
		{ className: 'bpr-screen-icon', 'aria-hidden': true },
		createElement(Icon, { size: 22, strokeWidth: 1.9 }),
	);
}
