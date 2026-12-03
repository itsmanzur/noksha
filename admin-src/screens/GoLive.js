import { useCallback, useEffect, useState } from '@wordpress/element';
import { CheckCircle2, AlertTriangle, XCircle } from 'lucide-react';
import { api } from '../api';
import { Button, Card, EmptyState, Skeleton } from '../ui';

const ICONS = { ok: CheckCircle2, warn: AlertTriangle, fail: XCircle };

/** Where a check is fixed: a screen of this app, or a WordPress settings page. */
export function fixLink(fix, go) {
  if (!fix) {
    return null;
  }
  if (fix.startsWith('wp:')) {
    const base = (typeof window !== 'undefined' && window.nokshaBoot?.adminUrl) || '/wp-admin/';
    return () => { window.location.href = base + fix.slice(3); };
  }
  return () => go(fix);
}

function message(t, check, key) {
  let text = t('golive.' + check.id + '.' + key);
  Object.entries(check.facts || {}).forEach(([name, value]) => {
    text = text.replace('{' + name + '}', String(value));
  });
  return text;
}

/**
 * Before real orders: what is still set for testing, or missing. Red stops real
 * orders or payments; yellow costs sales or tracking.
 */
export function GoLive({ t, go }) {
  const [state, setState] = useState({ status: 'loading', data: null, error: '' });

  const load = useCallback(() => {
    setState((current) => ({ ...current, status: 'loading' }));
    api('go-live')
      .then((data) => setState({ status: 'ready', data, error: '' }))
      .catch((err) => setState({ status: 'error', data: null, error: err.message || t('common.error') }));
  }, [t]);

  useEffect(load, []);

  const data = state.data;
  const counts = { fail: 0, warn: 0, ok: 0 };
  (data?.checks || []).forEach((check) => {
    counts[check.state] += 1;
  });

  return (
    <div className="nk-screen">
      <header className="nk-screen-header">
        <div>
          <h1>{t('golive.title')}</h1>
          <p className="nk-muted">{t('golive.help')}</p>
        </div>
        <div className="nk-screen-actions">
          <Button variant="secondary" onClick={load} loading={state.status === 'loading' && Boolean(data)}>{t('golive.recheck')}</Button>
        </div>
      </header>

      {state.status === 'error' ? (
        <EmptyState title={t('common.error')} description={state.error} action={<Button onClick={load}>{t('common.retry')}</Button>} />
      ) : null}
      {!data && state.status === 'loading' ? <Skeleton height={320} /> : null}

      {data ? (
        <>
          <p className={'nk-golive-summary ' + (data.ready ? 'is-ready' : 'is-blocked')} role="status">
            {data.ready
              ? t(counts.warn > 0 ? 'golive.readyWithWarnings' : 'golive.ready').replace('{warn}', String(counts.warn))
              : t('golive.blocked').replace('{fail}', String(counts.fail)).replace('{warn}', String(counts.warn))}
          </p>
          <Card>
            <ul className="nk-golive-list">
              {data.checks.map((check) => {
                const Icon = ICONS[check.state];
                const onFix = check.state === 'ok' ? null : fixLink(check.fix, go);
                return (
                  <li key={check.id} className={'nk-golive-item is-' + check.state}>
                    <Icon size={20} aria-hidden="true" />
                    <div className="nk-golive-text">
                      <strong>{message(t, check, check.state === 'ok' ? 'ok' : 'title')}</strong>
                      {check.state !== 'ok' ? <p className="nk-muted">{message(t, check, 'help')}</p> : null}
                    </div>
                    {onFix ? (
                      <Button size="sm" variant={check.state === 'fail' ? 'primary' : 'secondary'} onClick={onFix}>{t('golive.fix')}</Button>
                    ) : null}
                    <span className="screen-reader-text">{t('golive.state.' + check.state)}</span>
                  </li>
                );
              })}
            </ul>
          </Card>
        </>
      ) : null}
    </div>
  );
}

/** On Home: one line while something still blocks real orders, or test mode is on. */
export function GoLiveBanner({ t, go }) {
  const [data, setData] = useState(null);
  useEffect(() => {
    api('go-live').then(setData).catch(() => {});
  }, []);
  if (!data || (data.ready && !data.sandbox)) {
    return null;
  }
  const fails = data.checks.filter((check) => check.state === 'fail').length;
  return (
    <div className="nk-golive-banner" role="status">
      <XCircle size={18} aria-hidden="true" />
      <span>{t('golive.banner').replace('{fail}', String(fails))}</span>
      <Button size="sm" onClick={() => go('go-live')}>{t('golive.open')}</Button>
    </div>
  );
}
