/*
 * Answers kept in memory so screens do not ask the server for the same thing
 * again. "remember" stores an answer, "cached" reads it while it is fresh, and
 * "prime" leaves one answer for the next GET of that exact path. Any change
 * sent to the server (POST, PUT, DELETE) forgets the kept answers, because it
 * may have changed them; the answer to the change itself is kept for its path.
 */
const memo = new Map();
const primed = new Map();

function key(path) {
  return String(path).replace(/^\//, '');
}

export function remember(path, data) {
  memo.set(key(path), { data, at: Date.now() });
}

export function prime(path, data) {
  primed.set(key(path), data);
}

export function cached(path, maxAge = 30000) {
  const hit = memo.get(key(path));
  if (hit && Date.now() - hit.at < maxAge) {
    return Promise.resolve(hit.data);
  }
  return api(path).then((data) => {
    remember(path, data);
    return data;
  });
}

export function api(path, options = {}) {
  const boot = window.bepariBoot || {};
  const method = options.method || 'GET';
  if (method === 'GET' && primed.has(key(path))) {
    const data = primed.get(key(path));
    primed.delete(key(path));
    return Promise.resolve(data);
  }
  return window.fetch(boot.root + key(path), {
    method,
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      'X-WP-Nonce': boot.nonce,
    },
    body: options.body ? JSON.stringify(options.body) : undefined,
  }).then(async (res) => {
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      const error = new Error(data.message || 'Request failed');
      error.code = data.code || 'http_error';
      throw error;
    }
    if (method !== 'GET') {
      memo.clear();
      if (data && typeof data === 'object') {
        remember(path, data);
      }
    }
    return data;
  });
}

export function money(value) {
  const amount = Number(value) || 0;
  const digits = Math.round(amount) === amount ? 0 : 2;
  return '৳' + amount.toLocaleString('en-US', {
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  });
}

export function when(value) {
  if (!value) {
    return '';
  }
  const date = new Date(String(value).replace(' ', 'T'));
  if (Number.isNaN(date.getTime())) {
    return value;
  }
  return date.toLocaleString();
}

export function tokenStyle(tokens) {
  const color = tokens.color || {};
  return {
    '--bepari-color-canvas': color.canvas,
    '--bepari-color-card': color.card,
    '--bepari-color-text': color.text,
    '--bepari-color-muted': color.muted,
    '--bepari-color-border': color.border,
    '--bepari-color-brand': color.brand,
    '--bepari-color-brand-foreground': color.brandForeground,
    '--bepari-color-accent': color.accent,
    '--bepari-color-success': color.success,
    '--bepari-color-warning': color.warning,
    '--bepari-color-danger': color.danger,
    '--bepari-font-sans': tokens.font ? tokens.font.sans : 'sans-serif',
    '--bepari-radius': tokens.radius,
    '--bepari-shadow': tokens.shadow,
    '--bepari-space': tokens.space || '16px',
  };
}

export function AsyncView({ status, error, t, onRetry, children }) {
  if (status === 'loading') {
    return <p className="bpr-muted">{t('common.loading')}</p>;
  }
  if (status === 'error') {
    return (
      <div className="bpr-banner" role="alert">
        <p>{error || t('common.error')}</p>
        {onRetry ? <button type="button" className="bpr-btn" onClick={onRetry}>{t('common.retry')}</button> : null}
      </div>
    );
  }
  return children;
}
