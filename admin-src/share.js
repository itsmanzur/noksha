import { api } from './api';

/** Copy text, also on sites without https where the clipboard API is missing. */
export function copyText(text) {
  const fallback = () => new Promise((resolve, reject) => {
    const box = document.createElement('textarea');
    box.value = text;
    box.setAttribute('readonly', '');
    box.style.position = 'fixed';
    box.style.opacity = '0';
    document.body.appendChild(box);
    box.select();
    const done = document.execCommand('copy');
    box.remove();
    if (done) {
      resolve();
    } else {
      reject(new Error('copy'));
    }
  });
  if (window.navigator.clipboard && window.navigator.clipboard.writeText) {
    return window.navigator.clipboard.writeText(text).catch(fallback);
  }
  return fallback();
}

/** Copy a page's address and tick "share your page" on the home checklist. */
export function copyPageLink(link) {
  return copyText(link).then(() => {
    api('onboarding', { method: 'PUT', body: { shared: true } }).catch(() => {});
  });
}
