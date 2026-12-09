import { useState } from '@wordpress/element';
import { api } from '../api';
import { formatMoney } from '../format';
import { useConfirm, useToast } from '../providers';
import { Badge, Button, Card, Input } from '../ui';

/**
 * One buyer's data: find it by phone number, email or order number, download a
 * copy, or erase it. WordPress's own tools in Tools > Erase Personal Data do the
 * same by email only; most buyers give none.
 */
export function PrivacyTools({ t, locale }) {
  const confirm = useConfirm();
  const { success, error: toastError } = useToast();
  const [query, setQuery] = useState('');
  const [found, setFound] = useState(null);
  const [asked, setAsked] = useState('');
  const [busy, setBusy] = useState('');
  const [notes, setNotes] = useState([]);

  // Not a form of its own: this sits inside the Settings form.
  function search() {
    const text = query.trim();
    if (text === '' || busy) {
      return;
    }
    setBusy('find');
    setNotes([]);
    api('privacy/find', { method: 'POST', body: { query: text } })
      .then((data) => {
        setFound(data);
        setAsked(text);
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setBusy(''));
  }

  function download() {
    setBusy('export');
    api('privacy/export', { method: 'POST', body: { query: asked } })
      .then((data) => {
        const blob = new Blob([JSON.stringify(data.groups, null, 2)], { type: 'application/json' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'bepari-buyer-data.json';
        link.click();
        URL.revokeObjectURL(link.href);
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setBusy(''));
  }

  async function erase() {
    const ok = await confirm({
      title: t('privacy.erase'),
      message: t('privacy.eraseConfirm'),
      confirmLabel: t('privacy.erase'),
      cancelLabel: t('common.cancel'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    setBusy('erase');
    api('privacy/erase', { method: 'POST', body: { query: asked } })
      .then((data) => {
        setFound(data.summary);
        setNotes(data.messages || []);
        success(t('privacy.erased').replace('{n}', String(data.removed)));
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setBusy(''));
  }

  const nothing = found && found.orders.length === 0 && found.leads === 0 && found.reviews === 0;
  const canErase = found && (found.orders.some((order) => order.erasable) || found.leads > 0 || found.reviews > 0);

  return (
    <Card className="bpr-settings-card" title={t('privacy.title')}>
      <p className="bpr-muted">{t('privacy.help')}</p>
      <div
        className="bpr-privacy-search"
        onKeyDown={(event) => {
          if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
            event.preventDefault();
            search();
          }
        }}
      >
        <Input
          label={t('privacy.query')}
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="01XXXXXXXXX, name@example.com, BP-…"
        />
        <Button type="button" variant="secondary" loading={busy === 'find'} disabled={query.trim() === ''} onClick={search}>{t('privacy.find')}</Button>
      </div>

      {nothing ? <p role="status">{t('privacy.nothing')}</p> : null}
      {found && !nothing ? (
        <div role="status">
          <ul className="bpr-privacy-orders">
            {found.orders.map((order) => (
              <li key={order.id}>
                <strong>{order.number}</strong>
                <span className="bpr-muted">{order.date.slice(0, 10)} · {formatMoney(order.total, locale)}</span>
                <Badge variant={order.erasable ? 'default' : 'brand'}>{order.status}</Badge>
              </li>
            ))}
          </ul>
          {found.leads > 0 ? <p>{t('privacy.leads').replace('{n}', String(found.leads))}</p> : null}
          {found.reviews > 0 ? <p>{t('privacy.reviews').replace('{n}', String(found.reviews))}</p> : null}
          {found.orders.some((order) => !order.erasable) ? <p className="bpr-muted">{t('privacy.open')}</p> : null}
          {found.blocked ? <p className="bpr-muted">{t('privacy.blocked')}</p> : null}
          <div className="bpr-screen-actions">
            <Button variant="secondary" loading={busy === 'export'} onClick={download}>{t('privacy.download')}</Button>
            <Button variant="danger" loading={busy === 'erase'} disabled={!canErase} onClick={erase}>{t('privacy.erase')}</Button>
          </div>
        </div>
      ) : null}
      {notes.length > 0 ? <ul className="bpr-muted">{notes.map((note) => <li key={note}>{note}</li>)}</ul> : null}
    </Card>
  );
}
