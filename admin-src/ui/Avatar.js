import { createElement } from '@wordpress/element';

/** First letter as people read it: a Bangla vowel sign stays with its consonant. */
function firstLetter(name) {
	const text = String(name || '').trim();
	if (!text) {
		return '?';
	}
	if (typeof Intl !== 'undefined' && Intl.Segmenter) {
		const first = new Intl.Segmenter('bn', { granularity: 'grapheme' }).segment(text)[Symbol.iterator]().next();
		return first.value ? first.value.segment : text[0];
	}
	return text[0];
}

/** A buyer's initial on a soft tint; the same name always gets the same tint. */
export function Avatar({ name }) {
	const sum = Array.from(String(name || '')).reduce((n, c) => n + c.codePointAt(0), 0);
	return createElement('span', { className: `bpr-person-mark is-${sum % 5}`, 'aria-hidden': true }, firstLetter(name));
}
