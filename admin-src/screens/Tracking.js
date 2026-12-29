import { useEffect, useRef, useState } from '@wordpress/element';
import { Check, ChevronDown, CircleHelp, ExternalLink, TriangleAlert } from 'lucide-react';
import { api } from '../api';
import { formatNumber } from '../format';
import { pixelProblem, readPixel, tokenProblem } from '../pixelInput';
import { Button, Card, Input, RadioCards, SecretField } from '../ui';

const EVENTS_MANAGER = 'https://business.facebook.com/events_manager';

/*
 * Where each value is found. The menu names in "sketch" stay in English, as the
 * seller sees them there; "hot" marks what to click or copy.
 */
const GUIDES = {
  meta: {
    url: EVENTS_MANAGER,
    open: 'tracking.openMeta',
    steps: 3,
    sketch: { menu: ['Overview', 'Test events', 'Settings'], on: 2, rows: [{ name: 'Dataset ID', value: '1234567890123456', hot: true }] },
  },
  token: {
    url: EVENTS_MANAGER,
    open: 'tracking.openMeta',
    steps: 3,
    note: 'tracking.token.note',
    sketch: { menu: ['Overview', 'Test events', 'Settings'], on: 2, rows: [{ name: 'Conversions API' }, { name: 'Set up manually', value: 'Generate access token', hot: true }] },
  },
  meta_test: {
    url: EVENTS_MANAGER,
    open: 'tracking.openMeta',
    steps: 2,
    sketch: { menu: ['Overview', 'Test events', 'Settings'], on: 1, rows: [{ name: 'Test event code', value: 'TEST12345', hot: true }] },
  },
  ga4: {
    url: 'https://analytics.google.com/',
    open: 'tracking.openGoogle',
    steps: 3,
    sketch: { menu: ['Admin', 'Data streams', 'Web'], on: 1, rows: [{ name: 'Measurement ID', value: 'G-AB12CD34EF', hot: true }] },
  },
  tiktok: {
    url: 'https://ads.tiktok.com/',
    open: 'tracking.openTiktok',
    steps: 3,
    sketch: { menu: ['Tools', 'Events', 'Data sources'], on: 2, rows: [{ name: 'Pixel ID', value: 'C4ABCDEFGH1234567890', hot: true }] },
  },
};

function Sketch({ t, sketch }) {
  return (
    <figure className="bpr-track-sketch" aria-hidden="true">
      <div className="bpr-track-sketch-menu">
        {sketch.menu.map((name, i) => <span key={name} className={i === sketch.on ? 'is-on' : ''}>{name}</span>)}
      </div>
      {sketch.rows.map((row) => (
        <div key={row.name} className="bpr-track-sketch-row">
          <span>{row.name}</span>
          {row.value ? <b className={row.hot ? 'is-hot' : ''}>{row.value}</b> : null}
        </div>
      ))}
      <figcaption>{t('tracking.sketch')}</figcaption>
    </figure>
  );
}

/** One value: its number or tick, the box, and where to find it. The guide is open until the value is in. */
function Step({ t, number, guide, done, problem, title, why, children }) {
  const [open, setOpen] = useState(!done);
  useEffect(() => {
    if (problem) {
      setOpen(true);
    }
  }, [problem]);
  const info = guide ? GUIDES[guide] : null;
  const state = problem ? 'is-problem' : done ? 'is-done' : '';
  const guideId = `bpr-track-guide-${guide}`;
  return (
    <section className={`bpr-track-step ${state} ${number ? '' : 'is-single'}`}>
      {number ? <span className="bpr-track-mark">{number}</span> : null}
      <div className="bpr-track-main">
        {title ? (
          <h4>
            {title}
            {problem ? <TriangleAlert size={16} aria-hidden="true" /> : done ? <Check size={18} aria-hidden="true" /> : null}
          </h4>
        ) : null}
        {why ? <p className="bpr-track-why">{why}</p> : null}
        {children}
        {info ? (
          <button type="button" className="bpr-track-where" aria-expanded={open} aria-controls={guideId} onClick={() => setOpen(!open)}>
            <CircleHelp size={16} aria-hidden="true" />
            {t('tracking.where')}
            <ChevronDown size={16} aria-hidden="true" className={open ? 'is-open' : ''} />
          </button>
        ) : null}
        {info && open ? (
          <div className="bpr-track-guide" id={guideId}>
            <div>
              <ol>
                {Array.from({ length: info.steps }, (_, i) => <li key={i}>{t(`tracking.${guide}.step${i + 1}`)}</li>)}
              </ol>
              {info.note ? <p>{t(info.note)}</p> : null}
              <a className="bpr-track-open" href={info.url} target="_blank" rel="noopener noreferrer">
                {t(info.open)} <ExternalLink size={14} aria-hidden="true" />
              </a>
            </div>
            <Sketch t={t} sketch={info.sketch} />
          </div>
        ) : null}
      </div>
    </section>
  );
}

function PixelInput({ t, field, label, value, onChange, placeholder }) {
  const [taken, setTaken] = useState(false);
  const problem = pixelProblem(field, value);
  return (
    <>
      <Input
        label={label}
        name={`bepari-${field}`}
        value={value}
        placeholder={placeholder}
        autoComplete="off"
        spellCheck={false}
        error={problem ? t(`tracking.${field}.${problem}`) : undefined}
        onChange={(e) => {
          const typed = e.target.value;
          const id = readPixel[field](typed);
          // The whole code or a link was pasted: keep only the ID.
          const pasted = id !== '' && typed.trim().length > id.length + 4;
          setTaken(pasted);
          onChange(pasted ? id : typed);
        }}
      />
      {taken && !problem ? <p className="bpr-track-good" role="status">{t('tracking.taken')}</p> : null}
    </>
  );
}

function CheckResult({ t, result, locale }) {
  if (!result) {
    return null;
  }
  const known = ['bad_token', 'bad_pixel', 'request_failed', 'not_configured'].includes(result.code);
  return (
    <div className={`bpr-track-result ${result.ok ? 'is-ok' : 'is-bad'}`} role="status">
      <strong>{t(result.ok ? 'tracking.check.ok' : known ? `tracking.check.${result.code}` : 'tracking.check.other')}</strong>
      <span>{t(result.ok ? 'tracking.check.okHelp' : known ? `tracking.check.${result.code}Help` : 'tracking.check.otherHelp')}</span>
      {!result.ok && result.detail ? <code>{result.detail}</code> : null}
      {result.time ? (
        <small>{t('tracking.check.at')} {new Date(result.time * 1000).toLocaleString(locale === 'bn' ? 'bn-BD' : 'en-GB', { dateStyle: 'medium', timeStyle: 'short' })}</small>
      ) : null}
    </div>
  );
}

/** The one thing to know right now: what is wrong, or that all is well. */
function verdict({ pixels, hasPixel, hasToken, later, result }) {
  if (!hasPixel && !pixels.ga4 && !pixels.tiktok) return ['idle', 'none'];
  if (hasPixel && hasToken && result && !result.ok) return ['bad', later ? 'brokenLater' : 'broken'];
  if (later && !(hasPixel && hasToken)) return ['bad', 'laterNoToken'];
  if (hasPixel && pixels.meta_test) return ['warn', 'testMode'];
  if (!hasPixel) return ['warn', 'noMeta'];
  if (!hasToken) return ['warn', 'noToken'];
  if (!result) return ['warn', 'unchecked'];
  return ['ok', 'ok'];
}

export function Tracking({ t, locale, settings, patch, capiToken, setCapiToken, checkNow }) {
  const pixels = settings.pixels || {};
  const locked = Boolean(settings.locked_by_constant?.meta_capi_token);
  const [checking, setChecking] = useState(false);
  // The answer for exactly the values it was asked with; other values make it old.
  const [answer, setAnswer] = useState(null);
  const [savedPixel, setSavedPixel] = useState(pixels.meta || '');

  const setPixel = (key) => (value) => patch({ pixels: { ...pixels, [key]: value } });
  const meta = readPixel.meta(pixels.meta);
  const token = capiToken.trim();
  const hasPixel = meta !== '' && pixelProblem('meta', pixels.meta) !== 'bad';
  const hasToken = Boolean(settings.has_meta_capi_token || token || locked);
  const later = (pixels.purchase_when || 'order') !== 'order';
  const ask = `${meta}|${token}`;
  let result = answer && answer.ask === ask ? answer.result : null;
  if (!result && token === '' && meta === savedPixel) {
    result = settings.meta_check || null;
  }

  function check() {
    if (checking || !hasPixel || !hasToken) {
      return;
    }
    setChecking(true);
    api('tracking/meta-check', { method: 'POST', body: { pixel: meta, token, test_code: pixels.meta_test || '' } })
      .then((data) => setAnswer({ ask, result: data }))
      .catch((err) => setAnswer({ ask, result: { ok: false, code: 'other', detail: err.message, time: 0 } }))
      .finally(() => setChecking(false));
  }

  // Saved with a new Pixel ID or token: check at once, so a wrong one shows here and not weeks later.
  const seen = useRef(checkNow);
  useEffect(() => {
    if (seen.current !== checkNow) {
      seen.current = checkNow;
      setSavedPixel(pixels.meta || '');
      check();
    }
  });

  const num = (n) => formatNumber(n, locale === 'bn' ? 'bn' : 'en');
  const [tone, message] = verdict({ pixels, hasPixel, hasToken, later, result });
  const tokenIssue = tokenProblem(token);
  const testIssue = pixelProblem('meta_test', pixels.meta_test);

  return (
    <div className="bpr-track">
      <div className={`bpr-track-verdict is-${tone}`} role="status">
        {tone === 'ok' ? <Check size={20} aria-hidden="true" /> : <TriangleAlert size={20} aria-hidden="true" />}
        <div>
          <strong>{t(`tracking.now.${message}`)}</strong>
          <p>{t(`tracking.now.${message}Help`)}</p>
        </div>
      </div>

      <Card className="bpr-settings-card" title={t('tracking.metaTitle')}>
        <Step t={t} number={num(1)} guide="meta" title={t('settings.meta')} why={t('tracking.meta.why')} done={hasPixel} problem={pixelProblem('meta', pixels.meta)}>
          <PixelInput t={t} field="meta" value={pixels.meta || ''} onChange={setPixel('meta')} placeholder="1234567890123456" label={t('tracking.meta.label')} />
        </Step>

        <Step t={t} number={num(2)} guide="token" title={t('settings.metaCapi')} why={t('tracking.token.why')} done={hasToken} problem={tokenIssue || (result?.code === 'bad_token' ? 'bad' : '')}>
          <SecretField
            label={t('tracking.token.label')}
            error={tokenIssue ? t(`tracking.token.${tokenIssue}`) : undefined}
            saved={Boolean(settings.has_meta_capi_token)}
            savedLabel={t('tracking.token.saved')}
            replaceLabel={t('tracking.token.replace')}
            showLabel={t('tracking.token.show')}
            hideLabel={t('tracking.token.hide')}
            lockedHelp={t('tracking.token.locked')}
            placeholder="EAAB…"
            lockedByConstant={locked}
            value={capiToken}
            onChange={setCapiToken}
          />
        </Step>

        <Step t={t} number={num(3)} title={t('tracking.check.title')} why={t('tracking.check.why')} done={Boolean(result?.ok)} problem={result && !result.ok ? 'bad' : ''}>
          <div>
            <Button variant="secondary" onClick={check} loading={checking} disabled={!hasPixel || !hasToken}>
              {t(checking ? 'tracking.check.running' : 'tracking.check.button')}
            </Button>
          </div>
          {!hasPixel || !hasToken ? <p className="bpr-track-why">{t('tracking.check.first')}</p> : null}
          {checking ? null : <CheckResult t={t} result={result} locale={locale} />}
        </Step>

        <Step t={t} number={num(4)} title={t('settings.purchaseWhen')} why={t('tracking.when.why')} done={!later || (hasPixel && hasToken)} problem={later && !(hasPixel && hasToken) ? 'bad' : ''}>
          <RadioCards
            name="bpr-purchase-when"
            value={pixels.purchase_when || 'order'}
            onChange={setPixel('purchase_when')}
            options={['order', 'confirmed', 'delivered'].map((value) => ({
              value,
              label: t('settings.purchaseWhen.' + value),
              description: t('settings.purchaseWhen.' + value + 'Help'),
            }))}
          />
          <p className="bpr-track-why">{t(later ? 'tracking.when.later' : 'tracking.when.order')}</p>
        </Step>
      </Card>

      <More title={t('tracking.testTitle')} hint={pixels.meta_test ? t('tracking.on') : t('tracking.testHint')} startOpen={Boolean(pixels.meta_test)}>
        <Step t={t} guide="meta_test" why={t('tracking.meta_test.why')} done={Boolean(pixels.meta_test) && !testIssue} problem={testIssue}>
          <PixelInput t={t} field="meta_test" value={pixels.meta_test || ''} onChange={setPixel('meta_test')} placeholder="TEST12345" label={t('tracking.meta_test.label')} />
          {pixels.meta_test ? <div><Button variant="secondary" size="sm" onClick={() => setPixel('meta_test')('')}>{t('tracking.meta_test.clear')}</Button></div> : null}
        </Step>
      </More>

      <More title={t('settings.ga4')} hint={pixels.ga4 ? t('tracking.on') : t('tracking.optional')} startOpen={Boolean(pixelProblem('ga4', pixels.ga4))}>
        <Step t={t} guide="ga4" why={t('tracking.ga4.why')} done={Boolean(pixels.ga4)} problem={pixelProblem('ga4', pixels.ga4)}>
          <PixelInput t={t} field="ga4" value={pixels.ga4 || ''} onChange={setPixel('ga4')} placeholder="G-AB12CD34EF" label={t('tracking.ga4.label')} />
        </Step>
      </More>

      <More title={t('settings.tiktok')} hint={pixels.tiktok ? t('tracking.on') : t('tracking.optional')} startOpen={Boolean(pixelProblem('tiktok', pixels.tiktok))}>
        <Step t={t} guide="tiktok" why={t('tracking.tiktok.why')} done={Boolean(pixels.tiktok)} problem={pixelProblem('tiktok', pixels.tiktok)}>
          <PixelInput t={t} field="tiktok" value={pixels.tiktok || ''} onChange={setPixel('tiktok')} placeholder="C4ABCDEFGH1234567890" label={t('tracking.tiktok.label')} />
        </Step>
      </More>
    </div>
  );
}

function More({ title, hint, startOpen, children }) {
  const [open, setOpen] = useState(startOpen);
  return (
    <section className="bpr-track-more">
      <button type="button" aria-expanded={open} onClick={() => setOpen(!open)}>
        <strong>{title}</strong>
        <span>{hint}</span>
        <ChevronDown size={18} aria-hidden="true" className={open ? 'is-open' : ''} />
      </button>
      {open ? <div className="bpr-track-more-body">{children}</div> : null}
    </section>
  );
}
