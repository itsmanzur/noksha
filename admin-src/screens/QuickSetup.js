import { useEffect, useState } from '@wordpress/element';
import { api } from '../api';
import { useToast } from '../providers';
import { Button, Input, RadioCards, Stepper, Textarea } from '../ui';
import { templateOptions } from './TemplateThumb';

const DESIGNS = ['single', 'fashion', 'food', 'health', 'home', 'beauty', 'gadget'];
const MAX_PRODUCTS = 20;

/**
 * Easy setup: three plain questions, then a draft page. For someone who has
 * never built a page; everything can still be changed in the editor.
 */
export function QuickSetup({ t, go, locale }) {
  const { success, toast } = useToast();
  const [step, setStep] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  // null while loading, then whether the shop has WooCommerce.
  const [hasStore, setHasStore] = useState(null);
  const [query, setQuery] = useState('');
  const [products, setProducts] = useState([]);
  const [picked, setPicked] = useState([]);
  const [form, setForm] = useState({
    source: 'custom',
    name: '',
    price: '',
    compareAt: '',
    imageUrl: '',
    description: '',
    inside: '60',
    outside: '120',
    shortForm: true,
    design: 'single',
    language: locale === 'bn' ? 'bn' : 'en',
    title: '',
  });
  const set = (partial) => {
    setError('');
    setForm((current) => ({ ...current, ...partial }));
  };

  useEffect(() => {
    api('wc-products?q=')
      .then((data) => {
        const active = data.active !== false && (data.products || []).length > 0;
        setHasStore(active);
        if (active) set({ source: 'woocommerce' });
      })
      .catch(() => setHasStore(false));
  }, []);

  useEffect(() => {
    if (!hasStore) return undefined;
    let cancelled = false;
    const timer = window.setTimeout(() => {
      api('wc-products?q=' + encodeURIComponent(query))
        .then((data) => { if (!cancelled) setProducts(data.products || []); })
        .catch(() => { if (!cancelled) setProducts([]); });
    }, query ? 250 : 0);
    return () => { cancelled = true; window.clearTimeout(timer); };
  }, [hasStore, query]);

  const fromStore = form.source === 'woocommerce';

  function toggle(product) {
    setError('');
    setPicked((current) => (current.some((item) => item.id === product.id)
      ? current.filter((item) => item.id !== product.id)
      : current.concat({ id: product.id, name: product.name }).slice(0, MAX_PRODUCTS)));
  }

  function chooseImage() {
    if (!window.wp || !window.wp.media) return;
    const frame = window.wp.media({ title: t('quick.photo'), multiple: false, library: { type: 'image' } });
    frame.on('select', () => set({ imageUrl: frame.state().get('selection').first().toJSON().url || '' }));
    frame.open();
  }

  // What is still missing on this step, in words; '' when it can go on.
  function missing() {
    if (step !== 0) return '';
    if (fromStore) return picked.length ? '' : t('quick.needProduct');
    if (!form.name.trim()) return t('quick.needName');
    return Number(form.price) > 0 ? '' : t('quick.needPrice');
  }

  function next() {
    const problem = missing();
    if (problem) {
      setError(problem);
      return;
    }
    setError('');
    setStep(step + 1);
    window.scrollTo(0, 0);
  }

  function create() {
    setBusy(true);
    setError('');
    api('pages/quick', { method: 'POST', body: { ...form, productIds: fromStore ? picked.map((item) => item.id) : [] } })
      .then((page) => {
        success(t('quick.made'));
        go('pages/' + page.id);
      })
      .catch((err) => {
        setError(err.message || t('common.error'));
        toast({ message: err.message || t('common.error') });
        setBusy(false);
      });
  }

  const steps = ['quick.stepProduct', 'quick.stepDelivery', 'quick.stepLook'].map((key) => ({ id: key, label: t(key) }));

  return (
    <div className="nk-welcome nk-quick">
      <div className="nk-welcome-card">
        <h1 style={{ margin: 0 }}>{t('quick.title')}</h1>
        <Stepper steps={steps} current={step} />

        {step === 0 && hasStore === null ? <p className="nk-muted">{t('common.loading')}</p> : null}
        {step === 0 && hasStore !== null ? (
          <div className="nk-detail-stack">
            <h2 className="nk-quick-question">{t('quick.what')}</h2>
            {hasStore ? (
              <RadioCards
                legend={t('quick.where')}
                value={form.source}
                onChange={(source) => set({ source })}
                options={[
                  { value: 'woocommerce', label: t('quick.fromStore'), description: t('quick.fromStoreHelp') },
                  { value: 'custom', label: t('quick.byHand'), description: t('quick.byHandHelp') },
                ]}
              />
            ) : null}
            {fromStore ? (
              <>
                <p className="nk-muted">{t('quick.pickHelp')}</p>
                <Input label={t('offer.wcSearch')} value={query} placeholder={t('offer.wcSearchPlaceholder')} onChange={(e) => setQuery(e.target.value)} />
                <ul className="nk-quick-products">
                  {products.map((product) => {
                    const on = picked.some((item) => item.id === product.id);
                    return (
                      <li key={product.id}>
                        <label className={on ? 'is-picked' : ''}>
                          <input type="checkbox" checked={on} onChange={() => toggle(product)} />
                          {product.imageUrl ? <img src={product.imageUrl} alt="" width="40" height="40" /> : <span className="nk-quick-noimg" />}
                          <span>
                            <strong>{product.name}</strong>
                            <small className="nk-muted">{product.priceHtml}{product.inStock ? '' : ' · ' + t('offer.wcOut')}</small>
                          </span>
                        </label>
                      </li>
                    );
                  })}
                </ul>
                {products.length === 0 ? <p className="nk-muted">{t('offer.wcNone')}</p> : null}
                {picked.length ? (
                  <p role="status">
                    <strong>{t('quick.picked').replace('{n}', String(picked.length))}</strong> {picked.map((item) => item.name).join(', ')}
                  </p>
                ) : null}
              </>
            ) : (
              <>
                <Input label={t('quick.name')} value={form.name} placeholder={t('quick.namePlaceholder')} maxLength={120} onChange={(e) => set({ name: e.target.value })} />
                <div className="nk-quick-two">
                  <Input label={t('quick.price')} type="number" min="0" value={form.price} onChange={(e) => set({ price: e.target.value })} />
                  <Input label={t('quick.compare')} type="number" min="0" value={form.compareAt} onChange={(e) => set({ compareAt: e.target.value })} />
                </div>
                <div className="nk-quick-photo">
                  {form.imageUrl ? <img src={form.imageUrl} alt="" width="96" height="96" /> : null}
                  <Button variant="secondary" onClick={chooseImage}>{form.imageUrl ? t('image.change') : t('quick.photo')}</Button>
                </div>
                <Textarea label={t('quick.description')} rows={3} value={form.description} maxLength={800} onChange={(e) => set({ description: e.target.value })} />
              </>
            )}
          </div>
        ) : null}

        {step === 1 ? (
          <div className="nk-detail-stack">
            <h2 className="nk-quick-question">{t('quick.delivery')}</h2>
            <p className="nk-muted">{t('quick.deliveryHelp')}</p>
            <div className="nk-quick-two">
              <Input label={t('quick.inside')} type="number" min="0" value={form.inside} onChange={(e) => set({ inside: e.target.value })} />
              <Input label={t('quick.outside')} type="number" min="0" value={form.outside} onChange={(e) => set({ outside: e.target.value })} />
            </div>
            <RadioCards
              legend={t('quick.formKind')}
              value={form.shortForm ? 'short' : 'full'}
              onChange={(kind) => set({ shortForm: kind === 'short' })}
              options={[
                { value: 'short', label: t('quick.formShort'), description: t('quick.formShortHelp') },
                { value: 'full', label: t('quick.formFull'), description: t('quick.formFullHelp') },
              ]}
            />
            <p className="nk-muted">{t('quick.payment')}</p>
          </div>
        ) : null}

        {step === 2 ? (
          <div className="nk-detail-stack">
            <h2 className="nk-quick-question">{t('quick.look')}</h2>
            <RadioCards
              legend={t('quick.design')}
              className="nk-template-picker"
              value={form.design}
              onChange={(design) => set({ design })}
              options={templateOptions(t).filter((option) => DESIGNS.includes(option.value)).map((option) => ({
                ...option,
                label: t('quick.color.' + option.value),
                description: '',
              }))}
            />
            <RadioCards
              legend={t('quick.language')}
              value={form.language}
              onChange={(language) => set({ language })}
              options={[{ value: 'bn', label: 'বাংলা' }, { value: 'en', label: 'English' }]}
            />
            <Input label={t('quick.pageName')} value={form.title} placeholder={fromStore ? (picked.length === 1 ? picked[0].name : t('quick.pageNameMany')) : form.name} maxLength={120} onChange={(e) => set({ title: e.target.value })} />
            <p className="nk-muted">{t('quick.next')}</p>
          </div>
        ) : null}

        {error ? <p className="nk-banner" role="alert">{error}</p> : null}

        <div className="nk-screen-actions" style={{ justifyContent: 'space-between' }}>
          <Button variant="ghost" onClick={() => go('pages')} disabled={busy}>{t('common.cancel')}</Button>
          <div className="nk-screen-actions">
            {step > 0 ? <Button variant="secondary" onClick={() => { setError(''); setStep(step - 1); }} disabled={busy}>{t('welcome.back')}</Button> : null}
            {step < 2 ? (
              <Button onClick={next} disabled={hasStore === null}>{t('welcome.next')}</Button>
            ) : (
              <Button onClick={create} loading={busy}>{t('quick.create')}</Button>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}
