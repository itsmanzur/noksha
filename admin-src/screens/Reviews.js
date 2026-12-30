import { useCallback, useEffect, useState } from '@wordpress/element';
import { api } from '../api';
import { formatRelative } from '../format';
import { useConfirm, useToast } from '../providers';
import { Badge, Button, Card, EmptyState, Skeleton, Tabs, ScreenIcon } from '../ui';

/**
 * Reviews buyers left from the link after delivery. Each waits for approval;
 * "Show on the page" also adds it to the landing page's Reviews section.
 */
export function Reviews({ t, locale, go }) {
  const confirm = useConfirm();
  const { success, error: toastError } = useToast();
  const [tab, setTab] = useState('waiting');
  const [state, setState] = useState({ status: 'loading', reviews: [], askOn: true });
  const [busy, setBusy] = useState(0);

  const load = useCallback(() => {
    setState((current) => ({ ...current, status: 'loading' }));
    api('reviews?status=' + tab)
      .then((data) => setState({ status: 'ready', reviews: data.reviews || [], askOn: Boolean(data.askOn) }))
      .catch((err) => {
        setState({ status: 'error', reviews: [], askOn: true });
        toastError(err.message || t('common.error'));
      });
  }, [tab, t, toastError]);

  useEffect(load, [tab]);

  async function act(review, action) {
    if (action === 'delete') {
      const ok = await confirm({
        title: t('reviews.delete'),
        message: t('reviews.deleteConfirm'),
        confirmLabel: t('reviews.delete'),
        cancelLabel: t('common.cancel'),
        danger: true,
      });
      if (!ok) {
        return;
      }
    }
    setBusy(review.id);
    api('reviews/' + review.id, { method: 'POST', body: { action } })
      .then(() => {
        success(t('reviews.done.' + action));
        load();
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setBusy(0));
  }

  const list = state.status === 'loading' ? (
    <Skeleton height={120} />
  ) : state.reviews.length === 0 ? (
    <EmptyState title={t(tab === 'approved' ? 'reviews.emptyApproved' : 'reviews.empty')} description={state.askOn ? '' : t('reviews.askOff')} />
  ) : (
    <div className="bpr-review-list">
      {state.reviews.map((review) => (
        <article key={review.id} className="bpr-review-row">
          {review.photo ? <img src={review.photo} alt="" width="88" height="88" /> : null}
          <div className="bpr-review-body">
            <p className="bpr-review-stars" aria-label={t('reviews.stars').replace('{n}', String(review.rating))}>
              {'★'.repeat(review.rating)}<span aria-hidden="true">{'★'.repeat(5 - review.rating)}</span>
            </p>
            {review.text ? <p className="bpr-review-text">{review.text}</p> : <p className="bpr-muted">{t('reviews.noText')}</p>}
            <p className="bpr-muted bpr-review-meta">
              {review.name} · {review.about} · {review.orderNumber} · {formatRelative(review.date, locale) || review.date}
              {review.store ? <Badge>{t('reviews.store')}</Badge> : null}
              {review.onPage ? <Badge variant="success">{t('reviews.onPage')}</Badge> : null}
            </p>
            <div className="bpr-screen-actions">
              {!review.approved ? (
                <Button size="sm" loading={busy === review.id} onClick={() => act(review, 'approve')}>{t('reviews.approve')}</Button>
              ) : (
                <Button size="sm" variant="secondary" loading={busy === review.id} onClick={() => act(review, 'hold')}>{t('reviews.hold')}</Button>
              )}
              {!review.onPage && review.pageId > 0 ? (
                <Button size="sm" variant="secondary" loading={busy === review.id} onClick={() => act(review, 'show')}>{t('reviews.show')}</Button>
              ) : null}
              {review.pageId > 0 ? (
                <Button size="sm" variant="ghost" onClick={() => go('pages/' + review.pageId)}>{t('reviews.openPage')}</Button>
              ) : null}
              <Button size="sm" variant="ghost" loading={busy === review.id} onClick={() => act(review, 'delete')}>{t('reviews.delete')}</Button>
            </div>
          </div>
        </article>
      ))}
    </div>
  );

  return (
    <div className="bpr-screen">
      <header className="bpr-screen-header">
        <ScreenIcon name="reviews" />
        <div>
          <h1>{t('reviews.title')}</h1>
          <p className="bpr-muted">{t('reviews.help')}</p>
        </div>
      </header>
      {!state.askOn ? (
        <p className="bpr-recovery">{t('reviews.askOff')}</p>
      ) : null}
      <Card>
        <Tabs
          value={tab}
          onChange={setTab}
          tabs={[
            { value: 'waiting', label: t('reviews.waiting'), content: list },
            { value: 'approved', label: t('reviews.approved'), content: list },
          ]}
        />
      </Card>
    </div>
  );
}
