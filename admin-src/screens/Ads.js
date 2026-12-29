import { useCallback, useEffect, useState } from '@wordpress/element';
import { useToast } from '../providers';
import { api } from '../api';
import { formatMoney, formatNumber } from '../format';
import { Button, Card, CopyField, DateRangePicker, EmptyState, Skeleton, StatCard, ScreenIcon } from '../ui';
import { AdCosts } from './AdCosts';

const RANGES = [
  { id: '7d', days: 7, labelKey: 'analytics.days7' },
  { id: '14d', days: 14, labelKey: 'analytics.days14' },
  { id: '30d', days: 30, labelKey: 'analytics.days30' },
  { id: '90d', days: 90, labelKey: 'ads.days90' },
];

// The URL parameters to paste into each platform's ad settings.
const TAGS = {
  facebook: 'utm_source=facebook&utm_medium=paid&utm_campaign={{campaign.name}}&utm_term={{adset.name}}&utm_content={{ad.name}}',
  tiktok: 'utm_source=tiktok&utm_medium=paid&utm_campaign=__CAMPAIGN_NAME__&utm_term=__AID_NAME__&utm_content=__CID_NAME__',
};

function rateClass(rate) {
  if (rate == null) {
    return '';
  }
  return rate >= 85 ? 'is-good' : rate < 70 ? 'is-bad' : 'is-mid';
}

/**
 * What each ad really brought: orders, fake ones, delivered and returned
 * parcels by ad source, campaign and ad.
 */
export function Ads({ t, locale }) {
  const [preset, setPreset] = useState('30d');
  const [state, setState] = useState({ status: 'loading', data: null, error: '' });
  const [open, setOpen] = useState({});
  const [editing, setEditing] = useState(null);
  const [saving, setSaving] = useState(false);
  const { success, error: toastError } = useToast();
  const days = () => RANGES.find((range) => range.id === preset).days;

  const load = useCallback((days) => {
    setState((current) => ({ ...current, status: 'loading' }));
    api('ad-results?range=' + days)
      .then((data) => setState({ status: 'ready', data, error: '' }))
      .catch((err) => setState({ status: 'error', data: null, error: err.message || t('common.error') }));
  }, [t]);

  useEffect(() => {
    load(30);
  }, []);

  function pick(next) {
    const match = RANGES.find((range) => range.id === next?.preset);
    if (match) {
      setPreset(match.id);
      load(match.days);
    }
  }

  const toggle = (key) => setOpen((current) => ({ ...current, [key]: !current[key] }));

  function saveSpend(event) {
    event.preventDefault();
    const amount = Number(String(editing.value).replace(/[^\d.]/g, '')) || 0;
    setSaving(true);
    api('ad-spend', { method: 'POST', body: { source: editing.source, campaign: editing.campaign, amount, range: days() } })
      .then((data) => {
        setState({ status: 'ready', data, error: '' });
        setEditing(null);
        success(t('ads.spendSaved'));
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setSaving(false));
  }
  const data = state.data;
  const sourceName = (key) => (['facebook', 'tiktok', 'google', 'none'].includes(key) ? t('ads.source.' + key) : key);
  const pct = (value) => (value == null ? '–' : `${formatNumber(value, locale)}%`);

  const times = (value) => (value == null ? '–' : `${formatNumber(value, locale)}×`);

  function profitCell(item) {
    if (!item.delivered && !item.returned && !item.spend) {
      return '–';
    }
    return (
      <span className={'bpr-ads-profit ' + (item.profit < 0 ? 'is-bad' : 'is-good')}>
        {formatMoney(item.profit, locale)}
        {item.verdict ? <span className={'bpr-ads-rate ' + (item.verdict === 'loss' ? 'is-bad' : 'is-good')}>{t('ads.verdict.' + item.verdict)}</span> : null}
      </span>
    );
  }
  const moneyOrDash = (value) => (value == null ? '–' : formatMoney(value, locale));

  function spendCell(item, key, level, source) {
    if (level !== 2) {
      return item.spend > 0 ? formatMoney(item.spend, locale) : '–';
    }
    if (editing && editing.key === key) {
      return (
        <form className="bpr-ads-spend-form" onSubmit={saveSpend}>
          <input
            type="text"
            inputMode="decimal"
            aria-label={t('ads.spendFor').replace('{name}', item.name || t('ads.noName'))}
            value={editing.value}
            onChange={(e) => setEditing({ ...editing, value: e.target.value })}
            autoFocus
          />
          <Button size="sm" type="submit" loading={saving}>{t('common.save')}</Button>
          <Button size="sm" variant="ghost" type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</Button>
        </form>
      );
    }
    return (
      <button
        type="button"
        className="bpr-ads-spend"
        aria-label={t('ads.spendFor').replace('{name}', item.name || t('ads.noName'))}
        onClick={() => setEditing({ key, source, campaign: item.name, value: item.spend > 0 ? String(item.spend) : '' })}
      >
        {item.spend > 0 ? formatMoney(item.spend, locale) : t('ads.addSpend')}
      </button>
    );
  }

  function row(item, key, label, level, children, source) {
    const expandable = children && children.length > 0;
    return (
      <tr key={key} className={'bpr-ads-level-' + level}>
        <th scope="row">
          {expandable ? (
            <button type="button" className="bpr-ads-toggle" aria-expanded={Boolean(open[key])} onClick={() => toggle(key)}>
              <span aria-hidden="true">{open[key] ? '▾' : '▸'}</span> {label}
            </button>
          ) : (
            <span className="bpr-ads-name">{label}</span>
          )}
        </th>
        <td>{formatNumber(item.orders, locale)}</td>
        <td>{formatNumber(item.dropped, locale)} <span className="bpr-muted">({pct(item.dropRate)})</span></td>
        <td>{formatNumber(item.open, locale)}</td>
        <td>{formatNumber(item.delivered, locale)}</td>
        <td>{formatNumber(item.returned, locale)}</td>
        <td><span className={'bpr-ads-rate ' + rateClass(item.deliveryRate)}>{pct(item.deliveryRate)}</span></td>
        <td>{formatMoney(item.deliveredValue, locale)}</td>
        <td>{level === 3 ? '' : spendCell(item, key, level, source)}</td>
        <td>{level === 3 ? '' : moneyOrDash(item.costPerDelivered)}</td>
        <td>{level === 3 ? '' : <span className={'bpr-ads-rate ' + (item.returnOnAds == null ? '' : item.returnOnAds >= 3 ? 'is-good' : item.returnOnAds < 1.5 ? 'is-bad' : 'is-mid')}>{times(item.returnOnAds)}</span>}</td>
        <td>{level === 3 ? '' : profitCell(item)}</td>
      </tr>
    );
  }

  const rows = [];
  (data?.sources || []).forEach((source) => {
    const sKey = 's:' + source.key;
    rows.push(row(source, sKey, sourceName(source.key), 1, source.campaigns, source.key));
    if (open[sKey]) {
      source.campaigns.forEach((campaign) => {
        const cKey = sKey + '|c:' + campaign.name;
        rows.push(row(campaign, cKey, campaign.name || t('ads.noName'), 2, campaign.ads.length > 1 || campaign.ads[0]?.name ? campaign.ads : [], source.key));
        if (open[cKey]) {
          campaign.ads.forEach((ad) => rows.push(row(ad, cKey + '|a:' + ad.name, ad.name || t('ads.noName'), 3, [], source.key)));
        }
      });
    }
  });

  const totals = data?.totals;
  const tagHelp = (
    <Card title={t('ads.tagTitle')}>
      <p className="bpr-muted">{t('ads.tagHelp')}</p>
      <CopyField label={t('ads.tagFacebook')} value={TAGS.facebook} copyLabel={t('common.copy')} copiedLabel={t('common.copied')} />
      <CopyField label={t('ads.tagTiktok')} value={TAGS.tiktok} copyLabel={t('common.copy')} copiedLabel={t('common.copied')} />
    </Card>
  );

  return (
    <div className="bpr-screen bpr-ads-screen">
      <header className="bpr-screen-header">
        <ScreenIcon name="ads" />
        <div>
          <h1>{t('ads.title')}</h1>
          <p className="bpr-muted">{t('ads.help')}</p>
        </div>
        <div className="bpr-screen-actions">
          <DateRangePicker
            presets={RANGES.map((range) => ({ id: range.id, label: t(range.labelKey) }))}
            value={{ preset }}
            onChange={pick}
          />
        </div>
      </header>

      {state.status === 'error' ? (
        <EmptyState
          title={t('common.error')}
          description={state.error}
          action={<Button onClick={() => load(days())}>{t('common.retry')}</Button>}
        />
      ) : null}

      {state.status === 'loading' && !data ? <Skeleton height={240} /> : null}

      {totals ? (
        <>
          <div className="bpr-kpi-row">
            <StatCard label={t('ads.orders')} value={formatNumber(totals.orders, locale)} />
            <StatCard label={t('ads.dropped')} value={`${formatNumber(totals.dropped, locale)} (${pct(totals.dropRate)})`} />
            <StatCard label={t('ads.deliveryRate')} value={pct(totals.deliveryRate)} />
            <StatCard label={t('ads.deliveredValue')} value={formatMoney(totals.deliveredValue, locale)} />
          </div>
          <div className="bpr-kpi-row">
            <StatCard label={t('ads.spend')} value={formatMoney(totals.spend, locale)} />
            <StatCard label={t('ads.costPerDelivered')} value={moneyOrDash(totals.costPerDelivered)} />
            <StatCard label={t('ads.returnOnAds')} value={times(totals.returnOnAds)} />
            <StatCard label={t('ads.profit')} value={formatMoney(totals.profit, locale)} />
          </div>
          {totals.missingCost > 0 ? (
            <p className="bpr-note-warn" role="status">{t('ads.missingCost').replace('{n}', formatNumber(totals.missingCost, locale))}</p>
          ) : null}

          {totals.orders === 0 ? (
            <EmptyState title={t('ads.empty')} />
          ) : (
            <Card title={t('ads.bySource')}>
              {data.tagged === 0 ? <p className="bpr-recovery">{t('ads.untagged')}</p> : null}
              <div className="bpr-ads-scroll">
                <table className="bpr-ads-table">
                  <thead>
                    <tr>
                      <th scope="col">{t('ads.col.name')}</th>
                      <th scope="col">{t('ads.orders')}</th>
                      <th scope="col">{t('ads.dropped')}</th>
                      <th scope="col">{t('ads.open')}</th>
                      <th scope="col">{t('ads.delivered')}</th>
                      <th scope="col">{t('ads.returned')}</th>
                      <th scope="col">{t('ads.deliveryRate')}</th>
                      <th scope="col">{t('ads.deliveredValue')}</th>
                      <th scope="col">{t('ads.spend')}</th>
                      <th scope="col">{t('ads.costPerDelivered')}</th>
                      <th scope="col">{t('ads.returnOnAds')}</th>
                      <th scope="col">{t('ads.profit')}</th>
                    </tr>
                  </thead>
                  <tbody>{rows}</tbody>
                </table>
              </div>
              <p className="bpr-help">{t('ads.tableHelp')}</p>
              <p className="bpr-help">{t('ads.spendHelp')}</p>
              <p className="bpr-help">{t('ads.profitHelp')}</p>
              {totals.returnedShipping > 0 ? (
                <p className="bpr-help">{t('ads.returnedShipping').replace('{amount}', formatMoney(totals.returnedShipping, locale))}</p>
              ) : null}
            </Card>
          )}
          <AdCosts t={t} locale={locale} data={data} days={days()} onSaved={(report) => setState({ status: 'ready', data: report, error: '' })} />
          {tagHelp}
        </>
      ) : null}
    </div>
  );
}
