/*
 * Reads pixel IDs from what sellers paste: the ID, the whole pixel code, or a
 * link. Anything else gives ''. src/Analytics/PixelInput.php does the same on save.
 */
function plain(value) {
  return String(value || '').replace(/[০-৯]/g, (d) => String(d.charCodeAt(0) - 0x09e6)).trim();
}

function firstMatch(text, patterns) {
  for (const pattern of patterns) {
    const found = text.match(pattern);
    if (found) {
      return found[1];
    }
  }
  return '';
}

export const readPixel = {
  meta(value) {
    const text = plain(value);
    const digits = text.replace(/[\s-]+/g, '');
    return firstMatch(text, [
      /fbq\(\s*['"]init['"]\s*,\s*['"]?(\d+)/,
      /facebook\.com\/tr\/?\?(?:[^\s"']*?[&;])?id=(\d+)/,
      /events_manager2?\/list\/[a-z_]+\/(\d+)/,
    ]) || (/^\d+$/.test(digits) ? digits : '');
  },
  ga4(value) {
    return firstMatch(plain(value).toUpperCase(), [/\b(G-[A-Z0-9]+)\b/]);
  },
  tiktok(value) {
    return firstMatch(plain(value), [
      /ttq\.load\(\s*['"]([A-Za-z0-9]+)/,
      /[?&;]sdkid=([A-Za-z0-9]+)/,
      /^([A-Za-z0-9]+)$/,
    ]);
  },
  meta_test(value) {
    return firstMatch(plain(value).toUpperCase(), [/^(TEST[A-Z0-9]{1,16})$/]);
  },
};

/** What is wrong with a value, as the end of a message key, or ''. */
export function pixelProblem(field, value) {
  if (plain(value) === '') {
    return '';
  }
  const id = readPixel[field](value);
  if (id === '') {
    return 'bad';
  }
  return field === 'meta' && (id.length < 14 || id.length > 17) ? 'length' : '';
}

export function tokenProblem(token) {
  const text = String(token || '').trim();
  if (text === '') {
    return '';
  }
  if (/^\d+$/.test(text)) {
    return 'isPixel';
  }
  return !text.startsWith('EAA') || text.length < 60 || /\s/.test(text) ? 'odd' : '';
}
