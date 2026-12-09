import { useEffect, useState } from '@wordpress/element';
import { Check, ExternalLink, ImagePlus, PenLine, Search, Store, Trash2, X } from 'lucide-react';
import { api } from '../api';
import { formatMoney, formatNumber } from '../format';
import { useToast } from '../providers';
import { Button, Input, RadioCards, Stepper, Textarea } from '../ui';
import { LOOKS, templateOptions } from './TemplateThumb';

const DESIGNS = ['single', 'fashion', 'food', 'health', 'home', 'beauty', 'gadget'];
const MAX_PRODUCTS = 20;
const DELIVERY_PRESETS = [
  { inside: '60', outside: '120' },
  { inside: '70', outside: '130' },
  { inside: '80', outside: '150' },
  { inside: '0', outside: '0' },
];

function adminLink(path) {
  const base = (window.bepariBoot && window.bepariBoot.adminUrl) || '';
  return base ? base + path : '';
}

/**
 * Easy setup: three plain questions, then a draft page. For someone who has
 * never built a page; everything can still be changed in the editor.
 *
 * The first question is where the product comes from: the WooCommerce store
 * (name, price and photo are read from there) or written here by hand. A small
 * preview beside the questions shows the page as the answers come in.
 */
export function QuickSetup({ t, go, locale }) {
  const { success, toast } = useToast();
  const [step, setStep] = useState(0);
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState({});
  const [banner, setBanner] = useState('');
  // null while loading; then { active, count } for the WooCommerce store.
  const [store, setStore] = useState(null);
  const [query, setQuery] = useState('');
  const [searching, setSearching] = useState(false);
  const [products, setProducts] = useState([]);
  const [picked, setPicked] = useState([]);
  const [form, setForm] = useState({
    source: '',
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
    setBanner('');
    setErrors((current) => {
      const next = { ...current };
      Object.keys(partial).forEach((key) => { delete next[key]; });
      return next;
    });
    setForm((current) => ({ ...current, ...partial }));
  };

  useEffect(() => {
    api('wc-products?q=')
      .then((data) => {
        const active = data.active !== false;
        const list = data.products || [];
        setStore({ active, count: list.length });
        setProducts(list);
        // A shop with products starts on its products; otherwise writing by hand.
        setForm((current) => ({ ...current, source: active && list.length ? 'woocommerce' : 'custom' }));
      })
      .catch(() => {
        setStore({ active: false, count: 0 });
        setForm((current) => ({ ...current, source: 'custom' }));
      });
  }, []);

  const fromStore = form.source === 'woocommerce';

  useEffect(() => {
    if (!store || !store.active || !fromStore) return undefined;
    let cancelled = false;
    setSearching(true);
    const timer = window.setTimeout(() => {
      api('wc-products?q=' + encodeURIComponent(query))
        .then((data) => { if (!cancelled) setProducts(data.products || []); })
        .catch(() => { if (!cancelled) setProducts([]); })
        .finally(() => { if (!cancelled) setSearching(false); });
    }, query ? 250 : 0);
    return () => { cancelled = true; window.clearTimeout(timer); };
  }, [store, fromStore, query]);

  // The name box gets the cursor when the seller chooses to write by hand.
  useEffect(() => {
    const box = step === 0 && form.source === 'custom' ? document.getElementById('bpr-quick-name') : null;
    if (box) box.focus();
  }, [form.source, step]);

  function toggle(product) {
    if (!product.sellable) return;
    setBanner('');
    setErrors({});
    setPicked((current) => (current.some((item) => item.id === product.id)
      ? current.filter((item) => item.id !== product.id)
      : current.concat(product).slice(0, MAX_PRODUCTS)));
  }

  function chooseImage() {
    if (!window.wp || !window.wp.media) return;
    const frame = window.wp.media({ title: t('quick.photo'), multiple: false, library: { type: 'image' } });
    frame.on('select', () => set({ imageUrl: frame.state().get('selection').first().toJSON().url || '' }));
    frame.open();
  }

  // What is wrong on this step, by field; empty when it can go on.
  function problems() {
    if (step === 0) {
      if (fromStore) return picked.length ? {} : { products: t('quick.needProduct') };
      const out = {};
      if (!form.name.trim()) out.name = t('quick.needName');
      if (!(Number(form.price) > 0)) out.price = t('quick.needPrice');
      if (Number(form.compareAt) > 0 && Number(form.compareAt) <= Number(form.price)) out.compareAt = t('quick.compareLow');
      return out;
    }
    if (step === 1) {
      const out = {};
      if (form.inside === '' || Number(form.inside) < 0) out.inside = t('quick.needCharge');
      if (form.outside === '' || Number(form.outside) < 0) out.outside = t('quick.needCharge');
      return out;
    }
    return {};
  }

  function next(event) {
    if (event) event.preventDefault();
    const found = problems();
    if (Object.keys(found).length) {
      setErrors(found);
      return;
    }
    setErrors({});
    if (step < 2) {
      setStep(step + 1);
      window.scrollTo(0, 0);
    } else {
      create();
    }
  }

  function create() {
    setBusy(true);
    setBanner('');
    api('pages/quick', { method: 'POST', body: { ...form, productIds: fromStore ? picked.map((item) => item.id) : [] } })
      .then((page) => {
        success(t('quick.made'));
        go('pages/' + page.id);
      })
      .catch((err) => {
        setBanner(err.message || t('common.error'));
        toast({ message: err.message || t('common.error') });
        setBusy(false);
      });
  }

  const steps = ['quick.stepProduct', 'quick.stepDelivery', 'quick.stepLook'].map((key) => ({ id: key, label: t(key) }));
  const off = (() => {
    const price = Number(form.price);
    const was = Number(form.compareAt);
    return price > 0 && was > price ? Math.round(((was - price) / was) * 100) : 0;
  })();

  return (
    <div className="bpr-quick">
      <div className="bpr-quick-layout">
        <form className="bpr-welcome-card bpr-quick-main" onSubmit={next} noValidate>
          <h1 style={{ margin: 0 }}>{t('quick.title')}</h1>
          <Stepper steps={steps} current={step} />

          {step === 0 && store === null ? <p className="bpr-muted" role="status">{t('common.loading')}</p> : null}
          {step === 0 && store !== null ? (
            <div className="bpr-detail-stack">
              <h2 className="bpr-quick-question">{t('quick.what')}</h2>
              <RadioCards
                legend={t('quick.where')}
                className="bpr-quick-source"
                value={form.source}
                onChange={(source) => { set({ source }); setErrors({}); }}
                options={[
                  {
                    value: 'woocommerce',
                    icon: <Store size={22} />,
                    label: t('quick.fromStore'),
                    description: !store.active ? t('quick.noWoo') : t('quick.fromStoreHelp'),
                    disabled: !store.active,
                  },
                  { value: 'custom', icon: <PenLine size={22} />, label: t('quick.byHand'), description: t('quick.byHandHelp') },
                ]}
              />

              {fromStore ? (
                <StorePicker
                  t={t}
                  locale={locale}
                  query={query}
                  setQuery={setQuery}
                  searching={searching}
                  products={products}
                  picked={picked}
                  toggle={toggle}
                  storeEmpty={store.count === 0 && query === ''}
                  error={errors.products}
                />
              ) : null}

              {form.source === 'custom' ? (
                <>
                  <Input
                    id="bpr-quick-name"
                    label={t('quick.name')}
                    value={form.name}
                    placeholder={t('quick.namePlaceholder')}
                    maxLength={120}
                    required
                    error={errors.name}
                    onChange={(e) => set({ name: e.target.value })}
                  />
                  <div className="bpr-quick-two">
                    <Input label={t('quick.price')} type="number" min="0" inputMode="decimal" required value={form.price} error={errors.price} onChange={(e) => set({ price: e.target.value })} />
                    <Input
                      label={t('quick.compare')}
                      type="number"
                      min="0"
                      inputMode="decimal"
                      value={form.compareAt}
                      error={errors.compareAt}
                      help={off ? t('quick.offHelp').replace('{n}', formatNumber(off, locale)) : t('quick.compareHelp')}
                      onChange={(e) => set({ compareAt: e.target.value })}
                    />
                  </div>
                  <div className="bpr-quick-photo">
                    <span className="bpr-ui-label">{t('quick.photoLabel')}</span>
                    {form.imageUrl ? (
                      <div className="bpr-quick-photo-row">
                        <img src={form.imageUrl} alt="" width="96" height="96" />
                        <Button variant="secondary" onClick={chooseImage}>{t('image.change')}</Button>
                        <Button variant="ghost" onClick={() => set({ imageUrl: '' })}><Trash2 size={16} aria-hidden /> {t('quick.photoRemove')}</Button>
                      </div>
                    ) : (
                      <button type="button" className="bpr-quick-drop" onClick={chooseImage}>
                        <ImagePlus size={28} aria-hidden />
                        <strong>{t('quick.photo')}</strong>
                        <small>{t('quick.photoHelp')}</small>
                      </button>
                    )}
                  </div>
                  <Textarea
                    label={t('quick.description')}
                    rows={3}
                    value={form.description}
                    maxLength={800}
                    help={formatNumber(form.description.length, locale) + '/' + formatNumber(800, locale)}
                    onChange={(e) => set({ description: e.target.value })}
                  />
                </>
              ) : null}
            </div>
          ) : null}

          {step === 1 ? (
            <div className="bpr-detail-stack">
              <h2 className="bpr-quick-question">{t('quick.delivery')}</h2>
              <div className="bpr-quick-presets" role="group" aria-label={t('quick.presets')}>
                {DELIVERY_PRESETS.map((preset) => {
                  const on = preset.inside === String(form.inside) && preset.outside === String(form.outside);
                  const label = preset.inside === '0' && preset.outside === '0'
                    ? t('quick.free')
                    : `${formatMoney(preset.inside, locale)} / ${formatMoney(preset.outside, locale)}`;
                  return (
                    <button key={label} type="button" className={'bpr-quick-chip' + (on ? ' is-on' : '')} aria-pressed={on} onClick={() => set({ inside: preset.inside, outside: preset.outside })}>
                      {on ? <Check size={14} aria-hidden /> : null}{label}
                    </button>
                  );
                })}
              </div>
              <p className="bpr-muted">{t('quick.deliveryHelp')}</p>
              <div className="bpr-quick-two">
                <Input label={t('quick.inside')} type="number" min="0" inputMode="numeric" value={form.inside} error={errors.inside} onChange={(e) => set({ inside: e.target.value })} />
                <Input label={t('quick.outside')} type="number" min="0" inputMode="numeric" value={form.outside} error={errors.outside} onChange={(e) => set({ outside: e.target.value })} />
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
              <p className="bpr-muted">{t('quick.payment')}</p>
            </div>
          ) : null}

          {step === 2 ? (
            <div className="bpr-detail-stack">
              <h2 className="bpr-quick-question">{t('quick.look')}</h2>
              <RadioCards
                legend={t('quick.design')}
                className="bpr-template-picker"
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
                className="bpr-quick-lang"
                value={form.language}
                onChange={(language) => set({ language })}
                options={[{ value: 'bn', label: 'বাংলা' }, { value: 'en', label: 'English' }]}
              />
              <Input
                label={t('quick.pageName')}
                value={form.title}
                placeholder={fromStore ? (picked.length === 1 ? picked[0].name : t('quick.pageNameMany')) : form.name}
                help={t('quick.pageNameHelp')}
                maxLength={120}
                onChange={(e) => set({ title: e.target.value })}
              />
              <p className="bpr-quick-note">{t('quick.next')}</p>
            </div>
          ) : null}

          {banner ? <p className="bpr-banner" role="alert">{banner}</p> : null}

          <div className="bpr-screen-actions" style={{ justifyContent: 'space-between' }}>
            <Button variant="ghost" onClick={() => go('pages')} disabled={busy}>{t('common.cancel')}</Button>
            <div className="bpr-screen-actions">
              {step > 0 ? <Button variant="secondary" onClick={() => { setErrors({}); setStep(step - 1); }} disabled={busy}>{t('welcome.back')}</Button> : null}
              {step < 2 ? (
                <Button type="submit" disabled={store === null}>{t('welcome.next')}</Button>
              ) : (
                <Button type="submit" loading={busy}>{t('quick.create')}</Button>
              )}
            </div>
          </div>
        </form>

        <Preview t={t} form={form} picked={fromStore ? picked : null} off={off} />
      </div>
    </div>
  );
}

/** Search and tick store products; ticked ones show as chips that can be removed. */
function StorePicker({ t, locale, query, setQuery, searching, products, picked, toggle, storeEmpty, error }) {
  if (storeEmpty) {
    const add = adminLink('post-new.php?post_type=product');
    return (
      <div className="bpr-quick-empty">
        <strong>{t('quick.storeEmpty')}</strong>
        <p className="bpr-muted">{t('quick.storeEmptyHelp')}</p>
        {add ? <a className="bpr-ui-btn is-secondary is-md" href={add} target="_blank" rel="noreferrer">{t('quick.addInWoo')} <ExternalLink size={14} aria-hidden /></a> : null}
      </div>
    );
  }
  const one = picked.length === 1 ? picked[0] : null;
  const edit = one ? adminLink('post.php?post=' + one.id + '&action=edit') : '';
  return (
    <div className="bpr-detail-stack">
      <div className="bpr-quick-search">
        <Search size={18} aria-hidden />
        <input
          type="search"
          className="bpr-ui-input"
          value={query}
          placeholder={t('offer.wcSearchPlaceholder')}
          aria-label={t('offer.wcSearch')}
          onChange={(e) => setQuery(e.target.value)}
        />
      </div>
      <p className="bpr-muted" style={{ margin: 0 }}>{t('quick.pickHelp')}</p>

      {picked.length ? (
        <div className="bpr-quick-chips" aria-live="polite">
          <span className="bpr-muted">{t('quick.picked').replace('{n}', formatNumber(picked.length, locale))}</span>
          {picked.map((item) => (
            <button key={item.id} type="button" className="bpr-quick-chip is-on" onClick={() => toggle(item)} aria-label={t('quick.unpick').replace('{name}', item.name)}>
              {item.name} <X size={14} aria-hidden />
            </button>
          ))}
        </div>
      ) : null}

      <ul className={'bpr-quick-grid' + (searching ? ' is-busy' : '')} aria-busy={searching}>
        {products.map((product) => {
          const on = picked.some((item) => item.id === product.id);
          return (
            <li key={product.id}>
              <button
                type="button"
                className={'bpr-quick-product' + (on ? ' is-picked' : '') + (product.sellable ? '' : ' is-disabled')}
                aria-pressed={on}
                disabled={!product.sellable}
                onClick={() => toggle(product)}
              >
                <span className="bpr-quick-product-img">
                  {product.imageUrl ? <img src={product.imageUrl} alt="" loading="lazy" /> : null}
                  <span className="bpr-quick-tick" aria-hidden>{on ? <Check size={14} /> : null}</span>
                </span>
                <strong>{product.name}</strong>
                <span className="bpr-quick-product-price">
                  {product.price > 0 ? formatMoney(product.price, locale) : t('quick.noPrice')}
                  {product.regularPrice > product.price ? <s>{formatMoney(product.regularPrice, locale)}</s> : null}
                </span>
                <span className="bpr-quick-product-tags">
                  {product.inStock ? null : <span className="bpr-quick-tag is-warn">{t('offer.wcOut')}</span>}
                  {product.type === 'variable' ? <span className="bpr-quick-tag">{t('quick.hasOptions')}</span> : null}
                  {product.pages > 0 ? <span className="bpr-quick-tag">{t('quick.onPages').replace('{n}', formatNumber(product.pages, locale))}</span> : null}
                </span>
              </button>
            </li>
          );
        })}
      </ul>
      {!searching && products.length === 0 ? <p className="bpr-muted">{t('offer.wcNone')}</p> : null}
      {error ? <p className="bpr-ui-field-error" role="alert">{error}</p> : null}

      {one ? (
        <p className="bpr-quick-note">
          {t('quick.fromWooNote')}{' '}
          {edit ? <a href={edit} target="_blank" rel="noreferrer">{t('quick.editInWoo')} <ExternalLink size={12} aria-hidden /></a> : null}
        </p>
      ) : null}
      {picked.length > 1 ? <p className="bpr-quick-note">{t('quick.manyNote')}</p> : null}
    </div>
  );
}

/** A small picture of the page, in its colour and language, as the answers come in. */
function Preview({ t, form, picked, off }) {
  const look = LOOKS[form.design] || LOOKS.single;
  const lang = form.language;
  const bn = lang === 'bn';
  const words = {
    sample: bn ? 'আপনার পণ্যের নাম' : 'Your product name',
    many: bn ? 'আমাদের পণ্য' : 'Our products',
    order: bn ? 'এখনই অর্ডার' : 'Order now',
    cod: bn ? 'পার্সেল হাতে পেয়ে টাকা দিন' : 'Pay when the parcel arrives',
    inside: bn ? 'ঢাকার ভেতরে' : 'Inside Dhaka',
    outside: bn ? 'ঢাকার বাইরে' : 'Outside Dhaka',
    free: bn ? 'ফ্রি' : 'free',
    off: bn ? '{n}% ছাড়' : '{n}% off',
  };
  const money = (amount) => (Number(amount) > 0 ? formatMoney(Number(amount), lang) : words.free);

  let title = form.title.trim();
  let image = form.imageUrl;
  let price = Number(form.price) || 0;
  let was = Number(form.compareAt) || 0;
  let discount = off;
  if (picked) {
    const first = picked[0];
    title = title || (picked.length > 1 ? words.many : (first ? first.name : ''));
    image = first ? first.imageUrl : '';
    price = first ? Number(first.price) || 0 : 0;
    was = first && first.regularPrice > first.price ? Number(first.regularPrice) : 0;
    discount = was > price && price > 0 ? Math.round(((was - price) / was) * 100) : 0;
  } else {
    title = title || form.name.trim();
  }

  return (
    <aside className="bpr-quick-preview" aria-label={t('quick.preview')}>
      <p className="bpr-quick-preview-label">{t('quick.preview')}</p>
      <div className="bpr-quick-phone" style={{ '--qp-brand': look.brand, '--qp-canvas': look.canvas }} lang={lang}>
        <div className="bpr-quick-hero">
          <span className="bpr-quick-hero-title">{title || words.sample}</span>
          <span className="bpr-quick-hero-sub">{words.cod}</span>
          <span className="bpr-quick-hero-btn">{words.order}</span>
        </div>
        <div className="bpr-quick-card">
          <div className="bpr-quick-card-img">{image ? <img src={image} alt="" /> : <ImagePlus size={28} aria-hidden />}</div>
          {picked && picked.length > 1 ? (
            <ul className="bpr-quick-card-list">
              {picked.slice(0, 4).map((item) => (
                <li key={item.id}><span>{item.name}</span><strong>{formatMoney(Number(item.price) || 0, lang)}</strong></li>
              ))}
            </ul>
          ) : (
            <div className="bpr-quick-card-price">
              <strong>{price > 0 ? formatMoney(price, lang) : '৳—'}</strong>
              {was > price && price > 0 ? <s>{formatMoney(was, lang)}</s> : null}
              {discount ? <span className="bpr-quick-off">{words.off.replace('{n}', formatNumber(discount, lang))}</span> : null}
            </div>
          )}
          <div className="bpr-quick-card-ship">
            <span>{words.inside}: {money(form.inside)}</span>
            <span>{words.outside}: {money(form.outside)}</span>
          </div>
          <span className="bpr-quick-hero-btn is-wide">{words.order}</span>
        </div>
      </div>
      <p className="bpr-muted bpr-quick-preview-help">{t('quick.previewHelp')}</p>
    </aside>
  );
}
