import { useCallback, useEffect, useState } from '@wordpress/element';
import { api } from '../api';
import { formatMoney, formatNumber, formatRelative } from '../format';
import { useConfirm, useToast } from '../providers';
import { Badge, Button, Card, EmptyState, Skeleton, Tabs, ScreenIcon } from '../ui';

const TYPES = ['sms', 'courier', 'wallet', 'sslcommerz', 'meta'];
const REASONS = {
  sms: ['no_key', 'bad_phone', 'request_failed', 'not_checked', '1002', '1007', '1031', '1032'],
  courier: ['courier_failed', 'courier_auth_failed', 'courier_not_ready', 'courier_area_unmatched'],
  wallet: ['mismatch', 'not_confirmed'],
  sslcommerz: ['not_configured', 'unreachable', 'refused', 'not_validated', 'closed_order'],
  meta: ['not_configured', 'request_failed', 'bad_token', 'bad_pixel'],
};
const COURIERS = { steadfast: 'Steadfast', pathao: 'Pathao', redx: 'RedX', manual_bkash: 'bKash', manual_nagad: 'Nagad' };

function reason(t, row) {
  if ((REASONS[row.type] || []).includes(row.code)) {
    return t('log.reason.' + row.type + '.' + row.code);
  }
  return t('log.reason.other').replace('{code}', row.code);
}

function title(t, row) {
  if (row.type === 'sms') {
    return t('log.type.sms') + (row.context ? ' · ' + t('log.sms.' + row.context) : '');
  }
  return t('log.type.' + row.type) + (COURIERS[row.context] ? ' · ' + COURIERS[row.context] : '');
}

/** The money left at the SMS provider, and whether each SMS can be checked. */
function SmsStatus({ t, locale, data, onCheck, checking }) {
  const balance = data.balance;
  if (balance.state === 'off') {
    return null;
  }
  const variant = { ok: 'success', low: 'warning', empty: 'danger' }[balance.state] || 'default';
  return (
    <Card
      title={t('log.balanceTitle')}
      actions={<Button size="sm" variant="secondary" loading={checking} onClick={onCheck}>{t('log.balanceCheck')}</Button>}
    >
      <p className="bpr-log-balance">
        {balance.balance === null ? <span>{t('log.balanceUnknown')}</span> : <strong>{formatMoney(balance.balance, locale)}</strong>}
        <Badge variant={variant}>{t('log.balance.' + balance.state)}</Badge>
      </p>
      {balance.error ? <p className="bpr-note-warn">{t('log.balanceError').replace('{code}', balance.error)}</p> : null}
      <p className="bpr-muted">{t('log.balanceHelp').replace('{low}', formatMoney(balance.low, locale))}</p>
      {data.mode === 'blind' ? <p className="bpr-muted">{t('log.blind')}</p> : null}
    </Card>
  );
}

/** What did not go through: SMS, courier bookings and payment checks of the last 30 days. */
export function Log({ t, locale, go }) {
  const confirm = useConfirm();
  const { error: toastError } = useToast();
  const [tab, setTab] = useState('all');
  const [state, setState] = useState({ status: 'loading', data: null, error: '' });
  const [checking, setChecking] = useState(false);

  const show = (data) => setState({ status: 'ready', data, error: '' });
  const load = useCallback(() => {
    api('failures')
      .then(show)
      .catch((err) => setState({ status: 'error', data: null, error: err.message || t('common.error') }));
  }, [t]);

  useEffect(load, []);

  function send(path, method) {
    return api(path, { method }).then(show).catch((err) => toastError(err.message || t('common.error')));
  }

  function checkBalance() {
    setChecking(true);
    send('failures/balance', 'POST').finally(() => setChecking(false));
  }

  async function clearAll() {
    const ok = await confirm({
      title: t('log.clear'),
      message: t('log.clearConfirm'),
      confirmLabel: t('log.clear'),
      cancelLabel: t('common.cancel'),
      danger: true,
    });
    if (ok) {
      send('failures', 'DELETE');
    }
  }

  const data = state.data;
  const rows = data?.rows || [];
  const shown = tab === 'all' ? rows : rows.filter((row) => row.type === tab);

  return (
    <div className="bpr-screen">
      <header className="bpr-screen-header">
        <ScreenIcon name="log" />
        <div>
          <h1>{t('log.title')}</h1>
          <p className="bpr-muted">{t('log.help')}</p>
        </div>
        <div className="bpr-screen-actions">
          <Button variant="secondary" onClick={load}>{t('log.refresh')}</Button>
          {rows.length > 0 ? <Button variant="ghost" onClick={clearAll}>{t('log.clear')}</Button> : null}
        </div>
      </header>

      {state.status === 'error' ? (
        <EmptyState title={t('common.error')} description={state.error} action={<Button onClick={load}>{t('common.retry')}</Button>} />
      ) : null}
      {state.status === 'loading' ? <Skeleton height={240} /> : null}

      {data ? (
        <>
          <SmsStatus t={t} locale={locale} data={data} onCheck={checkBalance} checking={checking} />
          {rows.length > 0 ? (
            <Tabs
              value={tab}
              onChange={setTab}
              tabs={['all', ...TYPES].map((id) => ({
                value: id,
                label: t(id === 'all' ? 'log.all' : 'log.type.' + id) + ' (' + formatNumber(id === 'all' ? rows.length : rows.filter((row) => row.type === id).length, locale) + ')',
              }))}
            />
          ) : null}
          {shown.length === 0 ? (
            <EmptyState title={t('log.empty')} description={t('log.emptyHelp')} />
          ) : (
            <Card>
              <ul className="bpr-log-list">
                {shown.map((row) => (
                  <li key={row.id} className="bpr-log-item">
                    <div className="bpr-log-text">
                      <strong>{title(t, row)}</strong>
                      <p>{reason(t, row)}</p>
                      <p className="bpr-muted">
                        {formatRelative(new Date(row.time * 1000).toISOString(), locale)}
                        {row.count > 1 ? ' · ' + t('log.times').replace('{n}', formatNumber(row.count, locale)) : ''}
                        {row.order ? ' · ' + row.order : ''}
                        {row.phone ? ' · ' + row.phone : ''}
                      </p>
                      {row.detail ? (
                        <details>
                          <summary>{t('log.detail')}</summary>
                          <code>{row.detail}</code>
                        </details>
                      ) : null}
                    </div>
                    <div className="bpr-screen-actions">
                      {row.order_id > 0 ? <Button size="sm" onClick={() => go('orders/' + row.order_id)}>{t('log.openOrder')}</Button> : null}
                      <Button size="sm" variant="ghost" onClick={() => send('failures/' + row.id, 'DELETE')}>{t('log.dismiss')}</Button>
                    </div>
                  </li>
                ))}
              </ul>
            </Card>
          )}
        </>
      ) : null}
    </div>
  );
}
