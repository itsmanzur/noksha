/**
 * WordPress measures the page once, on load, to decide where its own left menu stops
 * while scrolling. Bepari's screens fill in after that, so ask it to measure again
 * whenever the page or the menu (hidden in full screen) changes height.
 */
export function keepAdminMenuPinned(root) {
  const menu = document.getElementById('adminmenuwrap');
  const jq = window.jQuery;
  if (!menu || !jq || typeof window.ResizeObserver !== 'function') {
    return;
  }

  let measured = '';
  let frame = 0;
  const observer = new window.ResizeObserver(() => {
    window.cancelAnimationFrame(frame);
    frame = window.requestAnimationFrame(() => {
      const next = root.offsetHeight + '/' + menu.offsetHeight;
      if (next !== measured) {
        measured = next;
        jq(document).trigger('wp-pin-menu');
      }
    });
  });
  observer.observe(root);
  observer.observe(menu);
}
