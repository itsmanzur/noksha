/**
 * Dashboard font choice. Saved in this browser only (like the digit style);
 * landing pages keep their own font from the Brand screen.
 */
const KEY = 'noksha_ui_font';
const EVENT = 'noksha-ui-font';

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
    '--nk-font-bn': bangla + ', "Source Sans 3", sans-serif',
    '--nk-font-en': '"Source Sans 3", ' + bangla + ', sans-serif',
  };
}
