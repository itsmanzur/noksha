import { useEffect, useMemo, useState } from '@wordpress/element';
import { Banknote } from 'lucide-react';
import {
  Badge,
  Button,
  Card,
  CopyField,
  Drawer,
  Input,
  SecretField,
  Select,
  Skeleton,
  Textarea,
  Toggle,
  ScreenIcon,
} from '../ui';
import { walletNumberOk } from '../walletNumber';
import { formatRelative } from '../format';
import { api } from '../api';
import { useToast } from '../providers';

const GATEWAYS = ['cod', 'manual_bkash', 'manual_nagad', 'sslcommerz'];
const COURIERS = ['steadfast', 'pathao', 'redx', 'custom'];

// Couriers shops here often use beside the connected ones: one tap instead of typing.
const COMMON_OWN = ['Sundarban', 'AJR', 'SA Paribahan', 'Janani'];

/** The shop's own couriers: a name each, and a tracking link where there is one. */
function OwnCouriers({ t, setting, onChange }) {
  const list = setting?.list || [];
  // Kept with the setting: a name typed but not added is still saved.
  const draft = setting?.draft || '';
  const setDraft = (value) => onChange({ draft: value });
  const has = (name) => list.some((row) => row.name.trim().toLowerCase() === name.trim().toLowerCase());
  const save = (next, partial = {}) => onChange({ list: next, enabled: next.length > 0, ...partial });
  const add = (name) => {
    const clean = name.trim();
    if (clean && !has(clean)) {
      save(list.concat({ id: '', name: clean, track_url: '' }), name === draft ? { draft: '' } : {});
    } else {
      setDraft('');
    }
  };
  const edit = (index, partial) => onChange({ list: list.map((row, i) => (i === index ? { ...row, ...partial } : row)) });
  return (
    <div className="bpr-detail-stack">
      <p className="bpr-muted" style={{ margin: 0 }}>{t('payments.customHelp')}</p>
      {list.map((row, index) => (
        <div className="bpr-own-courier" key={row.id || 'new' + index}>
          <div className="bpr-own-courier-head">
            <Input label={t('payments.customName')} maxLength={40} value={row.name} onChange={(e) => edit(index, { name: e.target.value })} />
            <Button type="button" variant="ghost" size="sm" onClick={() => save(list.filter((_, i) => i !== index))}>{t('payments.customRemove')}</Button>
          </div>
          <Input
            label={t('payments.customTrack')}
            inputMode="url"
            placeholder="https://example.com/track/{code}"
            value={row.track_url || ''}
            onChange={(e) => edit(index, { track_url: e.target.value })}
          />
        </div>
      ))}
      {list.length ? <p className="bpr-muted" style={{ margin: 0 }}>{t('payments.customTrackHelp')}</p> : null}
      <div className="bpr-own-courier-head">
        <Input
          label={t('payments.customAdd')}
          placeholder={t('payments.customNameExample')}
          maxLength={40}
          value={draft}
          onChange={(e) => setDraft(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter') {
              e.preventDefault();
              add(draft);
            }
          }}
        />
        <Button type="button" variant="secondary" onClick={() => add(draft)}>{t('payments.customAddButton')}</Button>
      </div>
      <div className="bpr-own-courier-common">
        {COMMON_OWN.filter((name) => !has(name)).map((name) => (
          <Button key={name} type="button" variant="secondary" size="sm" onClick={() => add(name)}>+ {name}</Button>
        ))}
      </div>
    </div>
  );
}

/** What to paste into the courier's own panel, so "delivered" and "returned" come in by themselves. */
function CourierUpdates({ t, id, hook, locale }) {
  if (!hook) {
    return null;
  }
  const ago = (time) => formatRelative(new Date(time * 1000), locale);
  const refused = hook.refused > hook.ok;
  return (
    <section className="bpr-courier-updates">
      <h3>{t('payments.updates')}</h3>
      <p className="bpr-muted">{t('payments.updates.' + id)}</p>
      <CopyField label={t('payments.updatesUrl')} value={hook.url} copyLabel={t('common.copy')} copiedLabel={t('common.copied')} />
      {hook.key ? <CopyField label={t('payments.updatesKey.' + id)} value={hook.key} copyLabel={t('common.copy')} copiedLabel={t('common.copied')} /> : null}
      <p className="bpr-courier-updates-state">
        <Badge variant={refused ? 'warning' : hook.ok ? 'success' : 'default'}>
          {refused
            ? t('payments.updatesRefused').replace('{when}', ago(hook.refused))
            : hook.ok
              ? t('payments.updatesOk').replace('{when}', ago(hook.ok))
              : t('payments.updatesNone')}
        </Badge>
      </p>
    </section>
  );
}

/** The wallet's or courier's initial in the colour buyers know it by; not its logo. */
function ProviderMark({ id, label }) {
  return (
    <span className="bpr-provider-mark" aria-hidden="true">
      {id === 'cod' ? <Banknote size={20} /> : String(label).trim().charAt(0)}
    </span>
  );
}

export function Payments({ t, onSandbox, locale }) {
  const { success } = useToast();
  const [status, setStatus] = useState('loading');
  const [error, setError] = useState('');
  const [settings, setSettings] = useState(null);
  const [password, setPassword] = useState('');
  const [smsKey, setSmsKey] = useState('');
  const [courierSecrets, setCourierSecrets] = useState({});
  const [drawerId, setDrawerId] = useState('');
  const [saving, setSaving] = useState(false);

  function load() {
    setStatus('loading');
    api('settings')
      .then((data) => {
        setSettings(data);
        setStatus('ready');
      })
      .catch((err) => {
        setError(err.message);
        setStatus('error');
      });
  }

  useEffect(load, []);

  function patchGateway(id, partial) {
    setSettings({
      ...settings,
      gateways: {
        ...settings.gateways,
        [id]: { ...settings.gateways[id], ...partial },
      },
    });
  }

  function patchCourier(id, partial) {
    setSettings({
      ...settings,
      couriers: {
        ...settings.couriers,
        [id]: { ...(settings.couriers?.[id] || {}), ...partial },
      },
    });
  }

  function providerLabel(id) {
    if (COURIERS.includes(id)) return t('courier.' + id);
    return t('pay.' + id);
  }

  function providerStatus(id) {
    if (!settings) return 'off';
    const isCourier = COURIERS.includes(id);
    const enabled = isCourier
      ? Boolean(settings.couriers?.[id]?.enabled)
      : Boolean(settings.gateways?.[id]?.enabled);
    if (!enabled) return 'off';
    if (id === 'cod') return 'ready';
    if (id === 'sslcommerz') {
      return settings.ssl_ready && settings.sslcommerz_store_id ? 'ready' : 'needs';
    }
    // Buyers see a wallet as soon as it has a right number; automatic checking is extra.
    if (id === 'manual_bkash' || id === 'manual_nagad') {
      return walletNumberOk(settings.gateways?.[id]?.number) ? 'ready' : 'needs';
    }
    // The shop's own couriers need only a name.
    if (id === 'custom') return (settings.couriers?.custom?.list || []).some((row) => row.name.trim()) ? 'ready' : 'needs';
    if (settings.shipping?.couriers?.[id]?.ready) return 'ready';
    return 'needs';
  }

  function statusLabel(code) {
    if (code === 'ready') return t('payments.statusReady');
    if (code === 'needs') return t('payments.statusNeedsInfo');
    return t('payments.statusOff');
  }

  function save(event) {
    event?.preventDefault?.();
    if (!settings) return;
    setSaving(true);
    setError('');
    const own = settings.couriers?.custom || {};
    const typed = String(own.draft || '').trim();
    const body = {
      ...settings,
      couriers: {
        ...settings.couriers,
        custom: typed
          ? { enabled: true, list: (own.list || []).concat({ id: '', name: typed, track_url: '' }) }
          : { enabled: Boolean(own.enabled), list: own.list || [] },
      },
      sslcommerz_store_passwd: password,
      sms_api_key: smsKey,
      ...courierSecrets,
    };
    api('settings', { method: 'PUT', body })
      .then((data) => {
        setSettings(data);
        setPassword('');
        setSmsKey('');
        setCourierSecrets({});
        setDrawerId('');
        success(t('payments.saved'));
        onSandbox(Boolean(data.sandbox));
      })
      .catch((err) => setError(err.message))
      .finally(() => setSaving(false));
  }

  const sslOn = settings && settings.gateways?.sslcommerz?.enabled;
  const sslMissing = sslOn && !settings.ssl_ready && password === '';

  function card(id) {
    const isCourier = COURIERS.includes(id);
    const enabled = isCourier
      ? Boolean(settings.couriers?.[id]?.enabled)
      : Boolean(settings.gateways?.[id]?.enabled);
    return (
      <div key={id} className={'bpr-provider-card is-' + id + (enabled ? ' is-on' : '')}>
        <div className="bpr-provider-head">
          <ProviderMark id={id} label={providerLabel(id)} />
          <strong>{providerLabel(id)}</strong>
          <Badge variant={{ ready: 'success', needs: 'warning' }[providerStatus(id)] || 'default'}>{statusLabel(providerStatus(id))}</Badge>
        </div>
        <p className="bpr-muted bpr-provider-about">
          {id === 'custom' && (settings.couriers?.custom?.list || []).length
            ? settings.couriers.custom.list.map((row) => row.name).join(', ')
            : t('payments.about.' + id)}
        </p>
        <Toggle
          checked={enabled}
          onChange={(checked) => {
            if (isCourier) patchCourier(id, { enabled: checked });
            else patchGateway(id, { enabled: checked });
          }}
          label={t('payments.enabled')}
        />
        <Button type="button" variant="secondary" size="sm" onClick={() => setDrawerId(id)}>
          {t('payments.configure')}
        </Button>
      </div>
    );
  }

  const drawerTitle = drawerId ? providerLabel(drawerId) : '';

  const drawerBody = useMemo(() => {
    if (!settings || !drawerId) return null;
    if (drawerId === 'cod') {
      return <p className="bpr-muted">{t('payments.codHelp')}</p>;
    }
    if (drawerId === 'manual_bkash' || drawerId === 'manual_nagad') {
      const gw = settings.gateways[drawerId];
      return (
        <div className="bpr-detail-stack">
          <Input
            label={t('payments.number')}
            value={gw.number || ''}
            onChange={(e) => patchGateway(drawerId, { number: e.target.value })}
          />
          <Textarea
            label={t('payments.instructions')}
            rows={3}
            value={gw.instructions || ''}
            onChange={(e) => patchGateway(drawerId, { instructions: e.target.value })}
          />
          <details className="bpr-more">
          <summary>{t('payments.autoTitle')}</summary>
          <div className="bpr-detail-stack">
          <Toggle
            checked={Boolean(gw.auto_verify)}
            onChange={(checked) => patchGateway(drawerId, { auto_verify: checked })}
            label={t('payments.autoVerify')}
          />
          <p className="bpr-muted">{t('payments.autoVerifyHelp')}</p>
          <Card padding={false}>
            <p className="bpr-muted" style={{ padding: 12, margin: 0 }}>{t('payments.autoVerifyNote')}</p>
          </Card>
          {drawerId === 'manual_bkash' ? (
            <>
              <SecretField
                label={t('payments.bkashAppKey')}
                value={courierSecrets.bkash_app_key || ''}
                onChange={(v) => setCourierSecrets({ ...courierSecrets, bkash_app_key: v })}
                saved={settings.has_bkash_api}
              />
              <SecretField
                label={t('payments.bkashAppSecret')}
                value={courierSecrets.bkash_app_secret || ''}
                onChange={(v) => setCourierSecrets({ ...courierSecrets, bkash_app_secret: v })}
                saved={false}
              />
              <SecretField
                label={t('payments.bkashUser')}
                value={courierSecrets.bkash_username || ''}
                onChange={(v) => setCourierSecrets({ ...courierSecrets, bkash_username: v })}
                saved={false}
              />
              <SecretField
                label={t('payments.bkashPass')}
                value={courierSecrets.bkash_password || ''}
                onChange={(v) => setCourierSecrets({ ...courierSecrets, bkash_password: v })}
                saved={false}
              />
              {settings.walletVerify?.bkash ? <Badge>{t('payments.walletReady')}</Badge> : null}
            </>
          ) : (
            <>
              <SecretField
                label={t('payments.nagadMerchant')}
                value={courierSecrets.nagad_merchant_id || ''}
                onChange={(v) => setCourierSecrets({ ...courierSecrets, nagad_merchant_id: v })}
                saved={settings.has_nagad_api}
              />
              <Input
                label={t('payments.nagadVerifyUrl')}
                value={courierSecrets.nagad_verify_url || ''}
                onChange={(e) => setCourierSecrets({ ...courierSecrets, nagad_verify_url: e.target.value })}
              />
              {settings.walletVerify?.nagad ? <Badge>{t('payments.walletReady')}</Badge> : null}
            </>
          )}
          </div>
          </details>
        </div>
      );
    }
    if (drawerId === 'sslcommerz') {
      return (
        <div className="bpr-detail-stack">
          <Input
            label={t('payments.storeId')}
            value={settings.sslcommerz_store_id || ''}
            onChange={(e) => setSettings({ ...settings, sslcommerz_store_id: e.target.value })}
          />
          <SecretField
            label={t('payments.password')}
            value={password}
            onChange={setPassword}
            saved={settings.ssl_ready}
          />
          <p className="bpr-muted">{t('payments.passwordHelp')}</p>
          {sslMissing ? <p className="bpr-muted">{t('payments.missing')}</p> : null}
        </div>
      );
    }
    if (drawerId === 'steadfast') {
      return (
        <div className="bpr-detail-stack">
          <SecretField
            label={t('payments.apiKey')}
            value={courierSecrets.steadfast_api_key || ''}
            onChange={(v) => setCourierSecrets({ ...courierSecrets, steadfast_api_key: v })}
            saved={settings.shipping?.couriers?.steadfast?.has_keys}
          />
          <SecretField
            label={t('payments.secretKey')}
            value={courierSecrets.steadfast_secret_key || ''}
            onChange={(v) => setCourierSecrets({ ...courierSecrets, steadfast_secret_key: v })}
            saved={false}
          />
          <CourierUpdates t={t} id="steadfast" hook={settings.courierHooks?.steadfast} locale={locale} />
        </div>
      );
    }
    if (drawerId === 'pathao') {
      return (
        <div className="bpr-detail-stack">
          <Input
            label={t('payments.storeId')}
            value={settings.couriers?.pathao?.store_id || ''}
            onChange={(e) => patchCourier('pathao', { store_id: e.target.value })}
          />
          <SecretField
            label="Client ID"
            value={courierSecrets.pathao_client_id || ''}
            onChange={(v) => setCourierSecrets({ ...courierSecrets, pathao_client_id: v })}
            saved={false}
          />
          <SecretField
            label="Client secret"
            value={courierSecrets.pathao_client_secret || ''}
            onChange={(v) => setCourierSecrets({ ...courierSecrets, pathao_client_secret: v })}
            saved={false}
          />
          <Input
            label="Username"
            value={courierSecrets.pathao_username || ''}
            onChange={(e) => setCourierSecrets({ ...courierSecrets, pathao_username: e.target.value })}
          />
          <SecretField
            label="Password"
            value={courierSecrets.pathao_password || ''}
            onChange={(v) => setCourierSecrets({ ...courierSecrets, pathao_password: v })}
            saved={false}
          />
          <CourierUpdates t={t} id="pathao" hook={settings.courierHooks?.pathao} locale={locale} />
        </div>
      );
    }
    if (drawerId === 'custom') {
      return <OwnCouriers t={t} setting={settings.couriers?.custom} onChange={(partial) => patchCourier('custom', partial)} />;
    }
    if (drawerId === 'redx') {
      return (
        <div className="bpr-detail-stack">
          <Input
            label={t('payments.storeId')}
            value={settings.couriers?.redx?.store_id || ''}
            onChange={(e) => patchCourier('redx', { store_id: e.target.value })}
          />
          <SecretField
            label={t('payments.apiKey')}
            value={courierSecrets.redx_api_key || ''}
            onChange={(v) => setCourierSecrets({ ...courierSecrets, redx_api_key: v })}
            saved={settings.shipping?.couriers?.redx?.has_keys}
          />
          <CourierUpdates t={t} id="redx" hook={settings.courierHooks?.redx} locale={locale} />
        </div>
      );
    }
    return null;
  }, [settings, drawerId, password, courierSecrets, sslMissing, t, locale]);

  if (status === 'loading' && !settings) {
    return (
      <div className="bpr-screen">
        <Skeleton height={48} />
        <p className="bpr-muted">{t('common.loading')}</p>
      </div>
    );
  }

  if (status === 'error' && !settings) {
    return (
      <Card>
        <p className="bpr-muted">{error || t('common.error')}</p>
        <Button onClick={load}>{t('common.retry')}</Button>
      </Card>
    );
  }

  if (!settings) return null;

  return (
    <form className="bpr-screen" onSubmit={save}>
      <header className="bpr-screen-header">
        <ScreenIcon name="payments" />
        <div>
          <h1>{t('payments.title')}</h1>
          <p className="bpr-muted">{t('payments.intro')}</p>
        </div>
      </header>

      {error ? (
        <Card>
          <p className="bpr-muted">{error}</p>
        </Card>
      ) : null}

      <section className="bpr-detail-stack">
        <h2 style={{ margin: 0 }}>{t('payments.getPaid')}</h2>
        <p className="bpr-muted">{t('payments.getPaidHelp')}</p>
        <div className="bpr-provider-grid">{GATEWAYS.map(card)}</div>
      </section>

      <section className="bpr-detail-stack">
        <h2 style={{ margin: 0 }}>{t('payments.sendParcels')}</h2>
        <p className="bpr-muted">{t('payments.sendParcelsHelp')}</p>
        <div className="bpr-provider-grid">{COURIERS.map(card)}</div>
      </section>

      <details className="bpr-more">
      <summary>{t('payments.advanced')}</summary>
      <div className="bpr-detail-stack">
      <Card title={t('payments.testTitle')}>
        <Toggle
          checked={Boolean(settings.sandbox)}
          onChange={(checked) => {
            setSettings({ ...settings, sandbox: checked });
            onSandbox(checked);
          }}
          label={t('payments.sandboxMode')}
        />
        <p className="bpr-muted">{t(settings.sandbox ? 'payments.sandboxHelp' : 'payments.liveWarning')}</p>
      </Card>

      <Card title={t('payments.smsBlock')}>
        <p className="bpr-muted">{t('payments.smsHelp')}</p>
        <Toggle
          checked={Boolean(settings.sms?.enabled)}
          onChange={(checked) => setSettings({ ...settings, sms: { ...(settings.sms || {}), enabled: checked } })}
          label={t('payments.smsEnabled')}
        />
        <Input
          label={t('payments.smsSender')}
          value={settings.sms?.sender || ''}
          onChange={(e) => setSettings({ ...settings, sms: { ...(settings.sms || {}), sender: e.target.value } })}
        />
        <SecretField
          label={t('payments.smsKey')}
          value={smsKey}
          onChange={setSmsKey}
          saved={settings.has_sms_key}
        />
        <Select
          label={t('payments.otpMode')}
          value={settings.sms?.otp_mode || 'risk'}
          onChange={(e) => setSettings({ ...settings, sms: { ...(settings.sms || {}), otp_mode: e.target.value } })}
        >
          <option value="off">{t('payments.otpOff')}</option>
          <option value="risk">{t('payments.otpRisk')}</option>
          <option value="always">{t('payments.otpAlways')}</option>
        </Select>
        <p className="bpr-muted">{t('payments.otpHelp')}</p>
      </Card>
      </div>
      </details>

      <div className="bpr-sticky-save">
        <Button type="submit" loading={saving}>
          {t('common.save')}
        </Button>
      </div>

      <Drawer
        open={Boolean(drawerId)}
        onClose={() => setDrawerId('')}
        title={drawerTitle}
        width={420}
      >
        {drawerBody}
        <div className="bpr-screen-actions" style={{ marginTop: 16 }}>
          <Button type="submit" loading={saving}>
            {t('common.save')}
          </Button>
        </div>
      </Drawer>
    </form>
  );
}