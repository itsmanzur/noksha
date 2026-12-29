import { useCallback, useEffect, useState } from '@wordpress/element';
import { CheckCircle2, AlertTriangle, XCircle } from 'lucide-react';
import { api } from '../api';
import { Button, Card, CopyField, EmptyState, Skeleton, ScreenIcon } from '../ui';

const ICONS = { ok: CheckCircle2, warn: AlertTriangle, fail: XCircle };

/** Where a check is fixed: a screen of this app, or a WordPress settings page. */
export function fixLink(fix, go) {
  if (!fix) {
    return null;
  }
  if (fix.startsWith('wp:')) {
    const base = (typeof window !== 'undefined' && window.bepariBoot?.adminUrl) || '/wp-admin/';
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
    <div className="bpr-screen">
      <header className="bpr-screen-header">
        <ScreenIcon name="go-live" />
        <div>
          <h1>{t('golive.title')}</h1>
          <p className="bpr-muted">{t('golive.help')}</p>
        </div>
        <div className="bpr-screen-actions">
          <Button variant="secondary" onClick={load} loading={state.status === 'loading' && Boolean(data)}>{t('golive.recheck')}</Button>
        </div>
      </header>

      {state.status === 'error' ? (
        <EmptyState title={t('common.error')} description={state.error} action={<Button onClick={load}>{t('common.retry')}</Button>} />
      ) : null}
      {!data && state.status === 'loading' ? <Skeleton height={320} /> : null}

      {data ? (
        <>
          <p className={'bpr-golive-summary ' + (data.ready ? 'is-ready' : 'is-blocked')} role="status">
            {data.ready
              ? t(counts.warn > 0 ? 'golive.readyWithWarnings' : 'golive.ready').replace('{warn}', String(counts.warn))
              : t('golive.blocked').replace('{fail}', String(counts.fail)).replace('{warn}', String(counts.warn))}
          </p>
          <Card>
            <ul className="bpr-golive-list">
              {data.checks.map((check) => {
                const Icon = ICONS[check.state];
                const onFix = check.state === 'ok' ? null : fixLink(check.fix, go);
                return (
                  <li key={check.id} className={'bpr-golive-item is-' + check.state}>
                    <Icon size={20} aria-hidden="true" />
                    <div className="bpr-golive-text">
                      <strong>{message(t, check, check.state === 'ok' ? 'ok' : 'title')}</strong>
                      {check.state !== 'ok' ? <p className="bpr-muted">{message(t, check, 'help')}</p> : null}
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
          {data.cron?.state === 'late' && data.cron.jobs.length > 0 ? <CronHelp t={t} cron={data.cron} /> : null}
        </>
      ) : null}
    </div>
  );
}

/** How to let the host run WordPress's tasks on time, shown when they are late. */
function CronHelp({ t, cron }) {
  return (
    <Card title={t('cron.title')}>
      <p>{t(cron.silent >= 30 ? 'cron.silent' : 'cron.gaps').replace('{minutes}', String(cron.silent >= 30 ? cron.silent : cron.worst))}</p>
      <p className="bpr-muted">{t('cron.why')}</p>
      <ol className="bpr-cron-steps">
        <li>{t('cron.step1')}</li>
        <li>
          {t('cron.step2')}
          <CopyField label={t('cron.command')} value={cron.command} copyLabel={t('common.copy')} copiedLabel={t('common.copied')} />
        </li>
        {!cron.disabled ? (
          <li>
            {t('cron.step3')}
            <CopyField label="wp-config.php" value={cron.define} copyLabel={t('common.copy')} copiedLabel={t('common.copied')} />
          </li>
        ) : null}
      </ol>
      <p className="bpr-muted">{t(cron.disabled ? 'cron.disabledHelp' : 'cron.after')}</p>
    </Card>
  );
}

/** On Home: one line while something still blocks real orders, or test mode is on. */
export function GoLiveBanner({ t, go }) {
  const [data, setData] = useState(null);
  useEffect(() => {
    api('go-live').then(setData).catch(() => {});
  }, []);
  if (!data) {
    return null;
  }
  const fails = data.checks.filter((check) => check.state === 'fail').length;
  const blocked = !data.ready || data.sandbox;
  const late = data.cron?.state === 'late' && data.cron.jobs.length > 0;
  const money = data.balance?.state;
  return (
    <>
      {money === 'empty' || money === 'low' ? (
        <div className={'bpr-golive-banner' + (money === 'low' ? ' is-warn' : '')} role="status">
          <AlertTriangle size={18} aria-hidden="true" />
          <span>{t('log.banner.' + money)}</span>
          <Button size="sm" variant="secondary" onClick={() => go('log')}>{t('log.open')}</Button>
        </div>
      ) : null}
      {data.failures > 0 ? (
        <div className="bpr-golive-banner is-warn" role="status">
          <AlertTriangle size={18} aria-hidden="true" />
          <span>{t('log.banner.failures').replace('{n}', String(data.failures))}</span>
          <Button size="sm" variant="secondary" onClick={() => go('log')}>{t('log.open')}</Button>
        </div>
      ) : null}
      {blocked ? (
        <div className="bpr-golive-banner" role="status">
          <XCircle size={18} aria-hidden="true" />
          <span>{t('golive.banner').replace('{fail}', String(fails))}</span>
          <Button size="sm" onClick={() => go('go-live')}>{t('golive.open')}</Button>
        </div>
      ) : null}
      {late ? (
        <div className="bpr-golive-banner is-warn" role="status">
          <AlertTriangle size={18} aria-hidden="true" />
          <span>{t('cron.banner')}</span>
          <Button size="sm" variant="secondary" onClick={() => go('go-live')}>{t('golive.fix')}</Button>
        </div>
      ) : null}
    </>
  );
}
