export function api(path, options = {}) {
  const boot = window.bepariBoot || {};
  const method = options.method || 'GET';
  return window.fetch(boot.root + String(path).replace(/^\//, ''), {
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
