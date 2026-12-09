import { useEffect, useState } from '@wordpress/element';
import { useToast } from '../providers';
import { api } from '../api';
import { formatMoney, formatNumber } from '../format';
import { Button, Card, Input } from '../ui';

const clean = (value) => String(value ?? '').replace(/[^\d.]/g, '');

/**
 * What the seller pays: each product's cost and the courier charges. The Ad
 * results screen takes them off to show profit.
 */
export function AdCosts({ t, locale, data, days, onSaved }) {
  const { success, error: toastError } = useToast();
  const [fees, setFees] = useState({});
  const [items, setItems] = useState({});
  const [saving, setSaving] = useState(false);
  const [all, setAll] = useState(false);
  // The best sellers first; the rest on request.
  const shown = all ? data.products : data.products.slice(0, 10);

  // Fresh values each time the report changes (another range, or after saving).
  useEffect(() => {
    setFees({
      deliveredFee: String(data.fees.deliveredFee || ''),
      returnFee: String(data.fees.returnFee || ''),
      codPercent: String(data.fees.codPercent ?? 1),
    });
    const next = {};
    data.products.forEach((product) => {
      next[product.key] = product.cost == null ? '' : String(product.cost);
    });
    setItems(next);
  }, [data]);

  function save(event) {
    event.preventDefault();
    setSaving(true);
    const body = {
      range: days,
      deliveredFee: clean(fees.deliveredFee) || 0,
      returnFee: clean(fees.returnFee) || 0,
      codPercent: clean(fees.codPercent) || 0,
      items: Object.fromEntries(Object.entries(items).map(([key, value]) => [key, clean(value)])),
    };
    api('ad-costs', { method: 'POST', body })
      .then((report) => {
        onSaved(report);
        success(t('ads.costsSaved'));
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setSaving(false));
  }

  return (
    <Card title={t('ads.costsTitle')}>
      <form onSubmit={save} className="bpr-ads-costs">
        <p className="bpr-muted">{t('ads.costsHelp')}</p>
        <div className="bpr-ads-fees">
          <Input label={t('ads.deliveredFee')} inputMode="decimal" value={fees.deliveredFee || ''} onChange={(e) => setFees({ ...fees, deliveredFee: e.target.value })} />
          <Input label={t('ads.returnFee')} inputMode="decimal" value={fees.returnFee || ''} onChange={(e) => setFees({ ...fees, returnFee: e.target.value })} />
          <Input label={t('ads.codPercent')} inputMode="decimal" value={fees.codPercent || ''} onChange={(e) => setFees({ ...fees, codPercent: e.target.value })} />
        </div>
        {data.products.length > 0 ? (
          <div className="bpr-ads-scroll">
            <table className="bpr-ads-table bpr-ads-products">
              <thead>
                <tr>
                  <th scope="col">{t('ads.product')}</th>
                  <th scope="col">{t('ads.sold')}</th>
                  <th scope="col">{t('ads.salePrice')}</th>
                  <th scope="col">{t('ads.costPrice')}</th>
                </tr>
              </thead>
              <tbody>
                {shown.map((product) => (
                  <tr key={product.key}>
                    <th scope="row">{product.name}</th>
                    <td>{formatNumber(product.qty, locale)}</td>
                    <td>{formatMoney(product.price, locale)}</td>
                    <td>
                      <input
                        type="text"
                        inputMode="decimal"
                        className="bpr-ads-cost-input"
                        aria-label={t('ads.costFor').replace('{name}', product.name)}
                        placeholder={product.storeCost != null ? formatNumber(product.storeCost, locale) : ''}
                        value={items[product.key] ?? ''}
                        onChange={(e) => setItems({ ...items, [product.key]: e.target.value })}
                      />
                      {product.storeCost != null && (items[product.key] ?? '') === '' ? (
                        <span className="bpr-muted bpr-ads-store-cost">{t('ads.storeCost')}</span>
                      ) : null}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : null}
        {data.products.length > 10 ? (
          <Button variant="ghost" size="sm" type="button" aria-expanded={all} onClick={() => setAll(!all)}>
            {all ? t('ads.fewerProducts') : t('ads.allProducts').replace('{n}', formatNumber(data.products.length, locale))}
          </Button>
        ) : null}
        <div className="bpr-screen-actions">
          <Button type="submit" loading={saving}>{t('ads.saveCosts')}</Button>
        </div>
      </form>
    </Card>
  );
}
