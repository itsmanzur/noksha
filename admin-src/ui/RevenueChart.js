import { useState } from '@wordpress/element';
import { formatMoney, formatNumber } from '../format';

/** A round top for the axis: 1, 2, 2.5 or 5 times a power of ten, in three equal steps. */
function axisStep(max) {
	const raw = Math.max(1, max) / 3;
	const pow = 10 ** Math.floor(Math.log10(raw));
	return [1, 2, 2.5, 5, 10].map((m) => m * pow).find((s) => s >= raw);
}

function dayLabel(date, locale) {
	const d = new Date(`${date}T00:00:00`);
	if (Number.isNaN(d.getTime())) {
		return String(date || '');
	}
	return new Intl.DateTimeFormat(locale === 'bn' ? 'bn-BD' : 'en-GB', { day: 'numeric', month: 'short' }).format(d);
}

/** Revenue per day. The best day carries its amount; the rest show it on hover or focus. */
export function RevenueChart({ series = [], locale, label, ordersLabel }) {
	const [active, setActive] = useState(-1);
	const values = series.map((d) => Number(d.revenue) || 0);
	const max = Math.max(0, ...values);
	const step = axisStep(max);
	const top = step * 3;
	const best = max > 0 ? values.indexOf(max) : -1;
	const every = Math.max(1, Math.ceil(series.length / 8));

	return (
		<div className="bpr-rev" role="group" aria-label={label}>
			<div className="bpr-rev-axis" aria-hidden="true">
				{[3, 2, 1, 0].map((n) => (
					<span key={n}>{formatNumber(step * n, locale)}</span>
				))}
			</div>
			<div className="bpr-rev-plot" onMouseLeave={() => setActive(-1)}>
				{series.map((day, i) => {
					const show = active === -1 ? i === best : i === active;
					return (
						<div
							key={day.date}
							className={i === active ? 'bpr-rev-day is-active' : 'bpr-rev-day'}
							tabIndex={0}
							role="img"
							aria-label={`${dayLabel(day.date, locale)}: ${formatMoney(values[i], locale)}, ${formatNumber(day.orders || 0, locale)} ${ordersLabel}`}
							onMouseEnter={() => setActive(i)}
							onFocus={() => setActive(i)}
							onBlur={() => setActive(-1)}
						>
							<div className="bpr-rev-col">
								<i style={{ height: `${(values[i] / top) * 100}%` }}>
									{show ? (
										<b>
											{formatMoney(values[i], locale)}
											{i === active ? <small>{formatNumber(day.orders || 0, locale)} {ordersLabel}</small> : null}
										</b>
									) : null}
								</i>
							</div>
							<span>{i % every === 0 || i === active ? dayLabel(day.date, locale) : ''}</span>
						</div>
					);
				})}
			</div>
		</div>
	);
}
