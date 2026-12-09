/**
 * Dashboard font choice. Saved in this browser only (like the digit style);
 * landing pages keep their own font from the Brand screen.
 */
const KEY = 'bepari_ui_font';
const EVENT = 'bepari-ui-font';

export const UI_FONTS = {
  noto: '"Noto Sans Bengali"',
  hind: '"Hind Siliguri"',
  anek: '"Anek Bangla"',
};

export function readUiFont() {
  try {
    const value = window.localStorage.getItem(KEY);
    return UI_FONTS[value] ? value : 'noto';
  } catch (error) {
    return 'noto';
  }
}

export function saveUiFont(value) {
  const next = UI_FONTS[value] ? value : 'noto';
  try {
    window.localStorage.setItem(KEY, next);
  } catch (error) {
    // Private mode: the choice just lasts until the page is closed.
  }
  window.dispatchEvent(new CustomEvent(EVENT, { detail: next }));
}

export function onUiFontChange(callback) {
  const handler = (event) => callback(event.detail);
  window.addEventListener(EVENT, handler);
  return () => window.removeEventListener(EVENT, handler);
}

/** CSS variables that put the chosen Bangla font first in the dashboard. */
export function uiFontStyle(key) {
  const bangla = UI_FONTS[key] || UI_FONTS.noto;
  return {
    '--bpr-font-bn': bangla + ', "Source Sans 3", sans-serif',
    '--bpr-font-en': '"Source Sans 3", ' + bangla + ', sans-serif',
  };
}

/**
 * Dashboard text size. Bangla glyphs look bigger than Latin at the same size,
 * so Bangla starts a little smaller. Saved in this browser only.
 */
const SIZE_KEY = 'bepari_ui_size';
const SIZE_EVENT = 'bepari-ui-size';
const SIZES = { small: 0.93, normal: 1, large: 1.08 };

export function readUiSize() {
  try {
    const value = window.localStorage.getItem(SIZE_KEY);
    return SIZES[value] ? value : 'normal';
  } catch (error) {
    return 'normal';
  }
}

export function saveUiSize(value) {
  const next = SIZES[value] ? value : 'normal';
  try {
    window.localStorage.setItem(SIZE_KEY, next);
  } catch (error) {
    // Private mode: the choice just lasts until the page is closed.
  }
  window.dispatchEvent(new CustomEvent(SIZE_EVENT, { detail: next }));
}

export function onUiSizeChange(callback) {
  const handler = (event) => callback(event.detail);
  window.addEventListener(SIZE_EVENT, handler);
  return () => window.removeEventListener(SIZE_EVENT, handler);
}

export function uiSizeStyle(size, lang) {
  const base = lang === 'bn' ? 0.94 : 1;
  return { '--bpr-ui-scale': String(Math.round(base * (SIZES[size] || 1) * 1000) / 1000) };
}
