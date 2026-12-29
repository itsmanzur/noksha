import { useEffect, useMemo, useState } from '@wordpress/element';
import { api } from '../api';
import { useToast } from '../providers';
import { readUiFont, readUiSize, saveUiFont, saveUiSize } from '../uiFont';
import {
  Button,
  Card,
  CopyField,
  Input,
  RadioCards,
  SecretField,
  Select,
  Skeleton,
  Textarea,
  Toggle,
} from '../ui';
import { OldData } from './OldData';
import { PrivacyTools } from './PrivacyTools';

const SMS_EVENTS = ['placed', 'confirmed', 'shipped', 'delivered', 'cancelled', 'abandoned', 'review'];

const TABS = [
  { id: 'general', labelKey: 'settings.tabGeneral' },
  { id: 'tracking', labelKey: 'settings.tabTracking' },
  { id: 'sms', labelKey: 'settings.tabSms' },
  { id: 'fraud', labelKey: 'settings.tabFraud' },
  { id: 'privacy', labelKey: 'settings.tabPrivacy' },
  { id: 'advanced', labelKey: 'settings.tabAdvanced' },
];

function snapshot(settings, capiToken, smsKey, bnDigits) {
  return JSON.stringify({ settings, capiToken, smsKey, bnDigits });
}

function pixelsConfigured(pixels) {
  if (!pixels) {
    return false;
  }
  return Boolean((pixels.meta || '').trim() || (pixels.ga4 || '').trim() || (pixels.tiktok || '').trim());
}

export function Settings({ t, locale }) {
  const { success, error: toastError } = useToast();
  const [status, setStatus] = useState('loading');
  const [error, setError] = useState('');
  const [settings, setSettings] = useState(null);
  const [baseline, setBaseline] = useState('');
  // A link can open a tab: #/settings/sms
  const [tab, setTab] = useState(() => {
    const wanted = (window.location.hash.split('/')[2] || '').toLowerCase();
    return TABS.some((item) => item.id === wanted) ? wanted : 'general';
  });
  const [capiToken, setCapiToken] = useState('');
  const [smsKey, setSmsKey] = useState('');
  const [uiFont, setUiFont] = useState(readUiFont);
  const [uiSize, setUiSize] = useState(readUiSize);
  const [bnDigits, setBnDigits] = useState(() => window.localStorage.getItem('bepari_bn_digits') === '1');
  const [saving, setSaving] = useState(false);
  const [testPhone, setTestPhone] = useState('');
  const [testing, setTesting] = useState(false);

  function sendTest() {
    if (testing || testPhone.trim() === '') {
      return;
    }
    setTesting(true);
    api('sms/test', { method: 'POST', body: { phone: testPhone.trim() } })
      .then((result) => {
        if (result.ok) {
          success(t('sms.testSent'));
        } else {
          toastError(`${t('sms.testFailed')} ${result.body || result.error || ''}`.trim());
        }
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setTesting(false));
  }

  function load() {
    setStatus('loading');
    setError('');
    api('settings')
      .then((data) => {
        setSettings(data);
        setCapiToken('');
        setSmsKey('');
        const digits = window.localStorage.getItem('bepari_bn_digits') === '1';
        setBnDigits(digits);
        setBaseline(snapshot(data, '', '', digits));
        setStatus('ready');
      })
      .catch((err) => {
        setError(err.message || t('common.error'));
        setStatus('error');
      });
  }

  useEffect(load, []);

  const dirty = useMemo(() => {
    if (!settings) {
      return false;
    }
    return snapshot(settings, capiToken, smsKey, bnDigits) !== baseline;
  }, [settings, capiToken, smsKey, bnDigits, baseline]);

  function patch(partial) {
    setSettings({ ...settings, ...partial });
  }

  function discard() {
    if (!baseline) {
      return;
    }
    try {
      const parsed = JSON.parse(baseline);
      setSettings(parsed.settings);
      setCapiToken(parsed.capiToken || '');
      setSmsKey(parsed.smsKey || '');
      setBnDigits(Boolean(parsed.bnDigits));
    } catch {
      load();
    }
  }

  function save(event) {
    event?.preventDefault?.();
    if (!settings || saving) {
      return;
    }
    setSaving(true);
    const body = { ...settings };
    if (capiToken.trim() !== '') {
      body.meta_capi_token = capiToken.trim();
    }
    if (smsKey.trim() !== '') {
      body.sms_api_key = smsKey.trim();
    }
    api('settings', { method: 'PUT', body })
      .then((data) => {
        setSettings(data);
        setCapiToken('');
        setSmsKey('');
        window.localStorage.setItem('bepari_bn_digits', bnDigits ? '1' : '0');
        const nextBaseline = snapshot(data, '', '', bnDigits);
        setBaseline(nextBaseline);
        success(t('settings.saved'));
        if (pixelsConfigured(data.pixels)) {
          api('onboarding', { method: 'PUT', body: { pixels: true } }).catch(() => {});
        }
      })
      .catch((err) => toastError(err.message || t('common.error')))
      .finally(() => setSaving(false));
  }

  if (status === 'error') {
    return (
      <div className="bpr-screen">
        <h1>{t('settings.title')}</h1>
        <Card>
          <p>{error}</p>
          <Button onClick={load}>{t('common.retry')}</Button>
        </Card>
      </div>
    );
  }

  if (!settings || status === 'loading') {
    return (
      <div className="bpr-screen">
        <h1>{t('settings.title')}</h1>
        <Skeleton height={320} />
      </div>
    );
  }

  const otpOptions = [
    { value: 'off', label: t('payments.otpOff'), description: t('payments.otpHelp') },
    { value: 'risk', label: t('payments.otpRisk'), description: t('payments.otpHelp') },
    { value: 'always', label: t('payments.otpAlways'), description: t('payments.otpHelp') },
  ];

  let panel = null;
  if (tab === 'general') {
    panel = (
      <Card className="bpr-settings-card" title={t('settings.tabGeneral')}>
        <Select
          label={t('settings.language')}
          value={settings.default_language}
          onChange={(e) => patch({ default_language: e.target.value })}
        >
          <option value="en">{t('settings.english')}</option>
          <option value="bn">{t('settings.bangla')}</option>
        </Select>
        <Select
          label={t('settings.uiFont')}
          help={t('settings.uiFontHelp')}
          value={uiFont}
          onChange={(e) => { setUiFont(e.target.value); saveUiFont(e.target.value); }}
        >
          <option value="noto">Noto Sans Bengali</option>
          <option value="hind">Hind Siliguri</option>
          <option value="anek">Anek Bangla</option>
        </Select>
        <Select
          label={t('settings.uiSize')}
          help={t('settings.uiSizeHelp')}
          value={uiSize}
          onChange={(e) => { setUiSize(e.target.value); saveUiSize(e.target.value); }}
        >
          <option value="small">{t('settings.uiSizeSmall')}</option>
          <option value="normal">{t('settings.uiSizeNormal')}</option>
          <option value="large">{t('settings.uiSizeLarge')}</option>
        </Select>
        <Input
          label={t('settings.storeName')}
          help={t('settings.storeNameHelp')}
          value={settings.store_name || ''}
          onChange={(e) => patch({ store_name: e.target.value })}
          placeholder={typeof window !== 'undefined' ? (window.bepariBoot?.storeName || '') : ''}
        />
        <div>
          <CopyField label={t('settings.trackUrl')} value={settings.trackUrl || ''} copyLabel={t('common.copy')} copiedLabel={t('common.copied')} />
          <p className="bpr-muted" style={{ margin: '4px 0 0' }}>{t('settings.trackUrlHelp')}</p>
        </div>
        <Toggle
          label={t('settings.wcEmails')}
          help={t('settings.wcEmailsHelp')}
          checked={settings.woocommerce?.emails !== false}
          onChange={(v) => patch({ woocommerce: { ...(settings.woocommerce || {}), emails: v } })}
        />
        <Toggle
          label={t('settings.bnDigits')}
          help={t('settings.bnDigitsHelp')}
          checked={bnDigits}
          onChange={setBnDigits}
        />
        <p className="bpr-muted">{t('settings.regionHelp')}</p>
        <Select label={t('settings.region')} value="bd" disabled>
          <option value="bd">{t('settings.regionBd')}</option>
        </Select>
      </Card>
    );
  } else if (tab === 'tracking') {
    panel = (
      <Card className="bpr-settings-card" title={t('settings.pixels')}>
        <p className="bpr-muted">{t('settings.pixelsHelp')}</p>
        <Input
          label={t('settings.meta')}
          value={settings.pixels?.meta || ''}
          onChange={(e) => patch({ pixels: { ...settings.pixels, meta: e.target.value } })}
        />
        <Input
          label={t('settings.ga4')}
          value={settings.pixels?.ga4 || ''}
          onChange={(e) => patch({ pixels: { ...settings.pixels, ga4: e.target.value } })}
        />
        <Input
          label={t('settings.tiktok')}
          value={settings.pixels?.tiktok || ''}
          onChange={(e) => patch({ pixels: { ...settings.pixels, tiktok: e.target.value } })}
        />
        <Input
          label={t('settings.metaTest')}
          help={t('settings.metaTestHelp')}
          autoComplete="off"
          value={settings.pixels?.meta_test || ''}
          onChange={(e) => patch({ pixels: { ...settings.pixels, meta_test: e.target.value } })}
        />
        <SecretField
          label={t('settings.metaCapi')}
          help={t('settings.metaCapiHelp')}
          saved={Boolean(settings.has_meta_capi_token)}
          savedLabel={t('settings.metaCapiSet')}
          placeholder={t('settings.metaCapiPlaceholder')}
          lockedByConstant={Boolean(settings.locked_by_constant?.meta_capi_token)}
          value={capiToken}
          onChange={setCapiToken}
        />
        <RadioCards
          name="bpr-purchase-when"
          legend={t('settings.purchaseWhen')}
          value={settings.pixels?.purchase_when || 'order'}
          onChange={(value) => patch({ pixels: { ...settings.pixels, purchase_when: value } })}
          options={['order', 'confirmed', 'delivered'].map((value) => ({
            value,
            label: t('settings.purchaseWhen.' + value),
            description: t('settings.purchaseWhen.' + value + 'Help'),
          }))}
        />
        <p className="bpr-muted">{t('settings.purchaseWhenHelp')}</p>
        {(settings.pixels?.purchase_when || 'order') !== 'order'
          && !((settings.pixels?.meta || '').trim() && (settings.has_meta_capi_token || capiToken.trim() || settings.locked_by_constant?.meta_capi_token)) ? (
            <p className="bpr-note-warn" role="status">{t('settings.purchaseWhenNeedsToken')}</p>
          ) : null}
      </Card>
    );
  } else if (tab === 'sms') {
    panel = (
      <Card className="bpr-settings-card" title={t('payments.sms')}>
        <p className="bpr-muted">{t('payments.smsHelp')}</p>
        <Toggle
          label={t('payments.smsEnabled')}
          checked={Boolean(settings.sms?.enabled)}
          onChange={(v) => patch({ sms: { ...(settings.sms || {}), enabled: v } })}
        />
        <Input
          label={t('payments.smsSender')}
          value={settings.sms?.sender || ''}
          onChange={(e) => patch({ sms: { ...(settings.sms || {}), sender: e.target.value } })}
        />
        <SecretField
          label={t('payments.smsKey')}
          saved={Boolean(settings.has_sms_key)}
          savedLabel={t('payments.secretSet')}
          lockedByConstant={Boolean(settings.locked_by_constant?.sms_api_key)}
          value={smsKey}
          onChange={setSmsKey}
        />
        <RadioCards
          legend={t('payments.otpMode')}
          value={settings.sms?.otp_mode || 'risk'}
          onChange={(v) => patch({ sms: { ...(settings.sms || {}), otp_mode: v } })}
          options={otpOptions}
        />
        <Input
          type="number"
          label={t('settings.otpTtl')}
          value={String(settings.sms?.otp_ttl ?? 300)}
          onChange={(e) => patch({ sms: { ...(settings.sms || {}), otp_ttl: Number(e.target.value) || 300 } })}
        />
        <Input
          type="number"
          min="0"
          label={t('sms.lowBalance')}
          value={String(settings.sms?.low_balance ?? 100)}
          onChange={(e) => patch({ sms: { ...(settings.sms || {}), low_balance: Math.max(0, Number(e.target.value) || 0) } })}
        />
        <h3 style={{ margin: '20px 0 4px' }}>{t('sms.testTitle')}</h3>
        <p className="bpr-muted" style={{ margin: 0 }}>{t('sms.testHelp')}</p>
        <div style={{ display: 'flex', gap: 8, alignItems: 'flex-end', marginTop: 8 }}>
          <Input
            label={t('sms.testPhone')}
            value={testPhone}
            onChange={(e) => setTestPhone(e.target.value)}
            placeholder="01XXXXXXXXX"
          />
          <Button type="button" variant="secondary" onClick={sendTest} disabled={testing || testPhone.trim() === ''}>
            {t('sms.testSend')}
          </Button>
        </div>
        <h3 style={{ margin: '24px 0 4px' }}>{t('sms.confirmTitle')}</h3>
        <Toggle
          label={t('sms.confirmOn')}
          checked={Boolean(settings.sms?.confirm_link)}
          onChange={(v) => patch({ sms: { ...(settings.sms || {}), confirm_link: v } })}
        />
        <p className="bpr-muted" style={{ margin: 0 }}>{t('sms.confirmHelp')}</p>
        <h3 style={{ margin: '24px 0 4px' }}>{t('sms.eventsTitle')}</h3>
        <p className="bpr-muted" style={{ margin: 0 }}>{t('sms.eventsHelp')}</p>
        {SMS_EVENTS.map((event) => {
          const row = settings.sms?.events?.[event] || {};
          const defaults = settings.sms_defaults?.[event] || {};
          const setRow = (partial) => patch({
            sms: {
              ...(settings.sms || {}),
              events: { ...(settings.sms?.events || {}), [event]: { ...row, ...partial } },
            },
          });
          return (
            <div key={event} style={{ marginTop: 16, paddingTop: 12, borderTop: '1px solid var(--bpr-border)' }}>
              <Toggle
                label={t(`sms.event.${event}`)}
                help={event === 'cancelled' ? t('sms.cancelledHelp') : (event === 'abandoned' ? t('sms.abandonedHelp') : (event === 'review' ? t('sms.reviewHelp') : undefined))}
                checked={Boolean(row.enabled)}
                onChange={(v) => setRow({ enabled: v })}
              />
              {event === 'abandoned' && row.enabled ? (
                <Select
                  label={t('sms.reminderDelay')}
                  value={String(settings.sms?.reminder_delay || 60)}
                  onChange={(e) => patch({ sms: { ...(settings.sms || {}), reminder_delay: Number(e.target.value) } })}
                >
                  <option value="30">{t('sms.delay30')}</option>
                  <option value="60">{t('sms.delay60')}</option>
                  <option value="180">{t('sms.delay180')}</option>
                </Select>
              ) : null}
              {event === 'review' && row.enabled ? (
                <Select
                  label={t('sms.reminderDelay')}
                  value={String(settings.sms?.review_delay || 24)}
                  onChange={(e) => patch({ sms: { ...(settings.sms || {}), review_delay: Number(e.target.value) } })}
                >
                  <option value="2">{t('sms.review2')}</option>
                  <option value="24">{t('sms.review24')}</option>
                  <option value="72">{t('sms.review72')}</option>
                </Select>
              ) : null}
              <Textarea
                label={t('sms.textEn')}
                rows={2}
                maxLength={320}
                value={row.en || ''}
                placeholder={defaults.en || ''}
                onChange={(e) => setRow({ en: e.target.value })}
              />
              <Textarea
                label={t('sms.textBn')}
                rows={2}
                maxLength={320}
                value={row.bn || ''}
                placeholder={defaults.bn || ''}
                onChange={(e) => setRow({ bn: e.target.value })}
              />
            </div>
          );
        })}
      </Card>
    );
  } else if (tab === 'fraud') {
    panel = (
      <Card className="bpr-settings-card" title={t('settings.tabFraud')}>
        <p className="bpr-muted">{t('settings.fraudHelp')}</p>
        <Toggle
          label={t('settings.fraudHistory')}
          help={t('settings.fraudHistoryHelp')}
          checked={settings.fraud_history !== false}
          onChange={(v) => patch({ fraud_history: v })}
        />
      </Card>
    );
  } else if (tab === 'privacy') {
    panel = <PrivacyTools t={t} locale={locale} />;
  } else {
    panel = (
      <>
      <Card className="bpr-settings-card" title={t('settings.tabAdvanced')}>
        <p className="bpr-muted">{t('settings.advancedHelp')}</p>
        <Toggle
          label={t('settings.leanPages')}
          help={t('settings.leanPagesHelp')}
          checked={settings.lean_pages !== false}
          onChange={(v) => patch({ lean_pages: v })}
        />
        <Toggle
          label={t('settings.removeData')}
          help={t('settings.removeDataHelp')}
          checked={Boolean(settings.remove_data)}
          onChange={(v) => patch({ remove_data: v })}
        />
        <div className="bpr-screen-actions">
          <Button variant="secondary" onClick={() => { window.location.hash = '#/payments'; }}>{t('nav.payments')}</Button>
          <Button variant="secondary" onClick={() => { window.location.hash = '#/brand'; }}>{t('nav.brand')}</Button>
        </div>
      </Card>
      <OldData
        t={t}
        locale={locale}
        cleanup={settings.cleanup || { events_days: 180, leads_days: 180 }}
        onChange={(cleanup) => patch({ cleanup })}
      />
      </>
    );
  }

  return (
    <form className="bpr-screen" onSubmit={save}>
      <header className="bpr-screen-header">
        <h1>{t('settings.title')}</h1>
      </header>
      <div className="bpr-settings-layout">
        <nav className="bpr-settings-nav" aria-label={t('settings.title')}>
          {TABS.map((item) => (
            <button
              key={item.id}
              type="button"
              className={tab === item.id ? 'is-active' : ''}
              onClick={() => setTab(item.id)}
            >
              {t(item.labelKey)}
            </button>
          ))}
        </nav>
        <div>{panel}</div>
      </div>
      {dirty ? (
        <div className="bpr-sticky-save">
          <span className="bpr-muted">{t('settings.unsaved')}</span>
          <Button type="button" variant="secondary" onClick={discard}>{t('settings.discard')}</Button>
          <Button type="submit" disabled={saving}>{saving ? t('editor.saving') : t('common.save')}</Button>
        </div>
      ) : null}
    </form>
  );
}