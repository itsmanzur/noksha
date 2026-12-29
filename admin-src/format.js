const BN = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

export function toBanglaDigits(str) {
	return String(str).replace(/\d/g, (d) => BN[Number(d)]);
}

export function formatNumber(n, locale) {
	const num = Number(n);
	if (Number.isNaN(num)) {
		return locale === 'bn' ? toBanglaDigits(String(n)) : String(n);
	}
	const formatted = new Intl.NumberFormat(locale === 'bn' ? 'bn-BD' : 'en-US').format(num);
	return locale === 'bn' ? toBanglaDigits(formatted) : formatted;
}

export function formatMoney(amount, locale) {
	const value = formatNumber(amount, locale);
	return `৳${value}`;
}

/**
 * A moment in milliseconds. A saved time such as "2026-12-29 14:01:00" names no time
 * zone: it is the site's, which need not be the browser's.
 */
export function toMillis(date) {
	const bare = typeof date === 'string' && date.match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}(?::\d{2})?)$/);
	const offset = typeof window !== 'undefined' ? window.bepariBoot?.utcOffset : undefined;
	if (bare && typeof offset === 'number') {
		return Date.parse(`${bare[1]}T${bare[2]}Z`) - offset * 60000;
	}
	return (date instanceof Date ? date : new Date(date)).getTime();
}

function relativeValue(date) {
	const ms = toMillis(date);
	if (Number.isNaN(ms)) {
		return null;
	}
	const diffSec = Math.round((ms - Date.now()) / 1000);
	const abs = Math.abs(diffSec);
	if (abs < 60) {
		return { value: diffSec, unit: 'second' };
	}
	if (abs < 3600) {
		return { value: Math.round(diffSec / 60), unit: 'minute' };
	}
	if (abs < 86400) {
		return { value: Math.round(diffSec / 3600), unit: 'hour' };
	}
	if (abs < 2592000) {
		return { value: Math.round(diffSec / 86400), unit: 'day' };
	}
	if (abs < 31536000) {
		return { value: Math.round(diffSec / 2592000), unit: 'month' };
	}
	return { value: Math.round(diffSec / 31536000), unit: 'year' };
}

export function formatRelative(date, locale) {
	const rel = relativeValue(date);
	if (!rel) {
		return '';
	}
	const tag = locale === 'bn' ? 'bn' : 'en';
	const out = new Intl.RelativeTimeFormat(tag, { numeric: 'auto' }).format(rel.value, rel.unit);
	return locale === 'bn' ? toBanglaDigits(out) : out;
}
/** Show a percent-encoded URL/slug (Bangla etc.) the way people read it. */
export function readableUrl(value) {
  const text = String(value || '');
  try {
    return decodeURIComponent(text);
  } catch (error) {
    return text;
  }
}
