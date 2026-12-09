import { useEffect, useState } from '@wordpress/element';
import { api } from '../api';
import { formatNumber, formatRelative } from '../format';
import { useConfirm, useToast } from '../providers';
import { Button, Card, Select } from '../ui';

const CHOICES = [90, 180, 365, 0];

/**
 * Page-view records and unfinished orders nothing shows after a while. They are
 * removed once a day; orders are never touched.
 */
export function OldData({ t, locale, cleanup, onChange }) {
  const confirm = useConfirm();
  const { success, error: toastError } = useToast();
  const [status, setStatus] = useState(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api('cleanup').then(setStatus).catch(() => {});
  }, []);

  async function run() {
    const ok = await confirm({
      title: t('cleanup.now'),
      message: t('cleanup.confirm'),
      confirmLabel: t('cleanup.now'),
      cancelLabel: t('common.cancel'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    setBusy(true);
    api('cleanup/run', { method: 'POST' })
      .then((data) => {
        setStatus(data);
        success(t('cleanup.done').replace('{events}', formatNumber(data.last?.events || 0, locale)).replace('{leads}', formatNumber(data.last?.leads || 0, locale)));
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setBusy(false));
  }

  const choose = (key) => (event) => onChange({ ...cleanup, [key]: Number(event.target.value) });
  const options = CHOICES.map((days) => (
    <option key={days} value={days}>{days === 0 ? t('cleanup.forever') : t('cleanup.days').replace('{n}', String(days))}</option>
  ));
  const due = status ? status.pending.events + status.pending.leads : 0;

  return (
    <Card className="bpr-settings-card" title={t('cleanup.title')}>
      <p className="bpr-muted">{t('cleanup.help')}</p>
      <Select label={t('cleanup.events')} value={String(cleanup.events_days)} onChange={choose('events_days')}>{options}</Select>
      <Select label={t('cleanup.leads')} value={String(cleanup.leads_days)} onChange={choose('leads_days')}>{options}</Select>
      {status ? (
        <p role="status">
          {due > 0
            ? t('cleanup.due').replace('{events}', formatNumber(status.pending.events, locale)).replace('{leads}', formatNumber(status.pending.leads, locale))
            : t('cleanup.none')}
          {status.last ? ' ' + t('cleanup.last').replace('{when}', formatRelative(new Date(status.last.time * 1000).toISOString(), locale)).replace('{events}', formatNumber(status.last.events, locale)).replace('{leads}', formatNumber(status.last.leads, locale)) : ''}
        </p>
      ) : null}
      <p className="bpr-muted">{t('cleanup.saveFirst')}</p>
      <div className="bpr-screen-actions">
        <Button variant="secondary" loading={busy} disabled={due === 0} onClick={run}>{t('cleanup.now')}</Button>
      </div>
    </Card>
  );
}
