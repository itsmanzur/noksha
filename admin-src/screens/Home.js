import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { Check, Coins, Percent, PhoneCall, Plus, ShoppingBag, Undo2, UserPlus, Wallet } from 'lucide-react';
import { GoLiveBanner } from './GoLive';
import {
  Avatar,
  Button,
  Card,
  DateRangePicker,
  EmptyState,
  RevenueChart,
  Skeleton,
  StatCard,
  StatusPill,
  Table,
} from '../ui';
import { api, cached } from '../api';
import { formatMoney, formatNumber, formatRelative } from '../format';
import '../styles/screens.css';

// In the order a new seller does them. Couriers and ad pixels can wait.
const CHECKLIST_STEPS = [
  { key: 'page', titleKey: 'onboarding.page', helpKey: 'onboarding.pageHelp', actionKey: 'quick.open', route: 'quick' },
  { key: 'payments', titleKey: 'onboarding.payments', helpKey: 'onboarding.paymentsHelp', actionKey: 'onboarding.openPayments', route: 'payments' },
  { key: 'test_order', titleKey: 'onboarding.testOrder', helpKey: 'onboarding.testOrderHelp', actionKey: 'onboarding.openPages', route: 'pages' },
  { key: 'shared', titleKey: 'onboarding.share', helpKey: 'onboarding.shareHelp', actionKey: 'onboarding.openPages', route: 'pages' },
];

function greetingKey() {
  const hour = new Date().getHours();
  if (hour < 12) return 'home.greetingMorning';
  if (hour < 17) return 'home.greetingAfternoon';
  return 'home.greetingEvening';
}

function rangeDaysFromPicker(picker) {
  const preset = picker?.preset || '7d';
  if (preset === 'today') return 1;
  if (preset === '30d') return 30;
  return 7;
}

function weightedReturnRate(byPage) {
  const rows = byPage || [];
  let weighted = 0;
  let total = 0;
  rows.forEach((row) => {
    const placed = Number(row.placed) || 0;
    if (placed < 1) return;
    weighted += (Number(row.returnRate) || 0) * placed;
    total += placed;
  });
  return total > 0 ? weighted / total : 0;
}

export function Home({ t, go, locale }) {
  const [status, setStatus] = useState('loading');
  const [error, setError] = useState('');
  const [data, setData] = useState(null);
  const [onboarding, setOnboarding] = useState(null);
  const [shell, setShell] = useState({ needsCall: 0, leadsToday: 0 });
  const [range, setRange] = useState({ preset: '7d' });

  const userName = (window.bepariBoot && window.bepariBoot.user) || 'there';

  const load = useCallback(() => {
    setStatus('loading');
    const days = rangeDaysFromPicker(range);
    Promise.all([
      api(`analytics?range=${days}`),
      cached('onboarding').catch(() => null),
      cached('shell').catch(() => ({ needsCall: 0, leadsToday: 0 })),
    ])
      .then(([report, board, shellData]) => {
        setData(report);
        setOnboarding(board);
        setShell({
          needsCall: Number(shellData?.needsCall) || 0,
          leadsToday: Number(shellData?.leadsToday) || 0,
        });
        setStatus('ready');
      })
      .catch((err) => {
        setError(err.message);
        setStatus('error');
      });
  }, [range]);

  useEffect(() => {
    load();
  }, [load]);

  const checklistState = useMemo(() => {
    if (!onboarding) return [];
    return CHECKLIST_STEPS.map((step) => ({ ...step, done: Boolean(onboarding[step.key]) }));
  }, [onboarding]);

  const doneCount = checklistState.filter((s) => s.done).length;
  const allDone = doneCount >= CHECKLIST_STEPS.length;
  const showChecklist = onboarding && !onboarding.dismissed && !allDone;

  const funnel = data?.funnel || null;
  const today = data?.today || null;
  const usingToday = range?.preset === 'today';
  const kpi = usingToday && today ? today : funnel;
  const deltas = usingToday ? (data?.todayDeltas || {}) : (data?.deltas || {});
  const rangeDays = rangeDaysFromPicker(range);

  const returnRate = weightedReturnRate(data?.byPage);
  const codUnsettled = Number(data?.codOpen?.unsettled ?? data?.codReconcile?.unsettled) || 0;

  const topRevenue = Math.max(1, ...(data?.topPages || []).map((page) => Number(page.revenue) || 0));
  const ordersLabel = usingToday ? t('home.todayOrders') : t('home.orders');
  const chartTitle = usingToday
    ? t('home.chartToday')
    : t('home.chart').replace('{days}', formatNumber(rangeDays, locale));

  const tasks = [
    { id: 'calls', icon: PhoneCall, label: t('home.actionOrdersHelp'), value: formatNumber(shell.needsCall, locale), waiting: shell.needsCall > 0, route: 'orders' },
    { id: 'leads', icon: UserPlus, label: t('home.actionLeadsHelp'), value: formatNumber(shell.leadsToday, locale), waiting: shell.leadsToday > 0, route: 'leads' },
    { id: 'cod', icon: Wallet, label: t('home.actionCodHelp'), value: formatMoney(codUnsettled, locale), waiting: codUnsettled > 0, route: 'orders' },
  ];

  function dismissChecklist() {
    api('onboarding', { method: 'PUT', body: { dismissed: true } })
      .then(setOnboarding)
      .catch(() => {});
  }

  function markStep(step) {
    api('onboarding', { method: 'PUT', body: { [step]: true } })
      .then(setOnboarding)
      .catch(() => {});
  }

  const datePresets = useMemo(
    () => [
      { id: 'today', label: t('home.rangeToday') },
      { id: '7d', label: t('home.range7d') },
      { id: '30d', label: t('home.range30d') },
    ],
    [t],
  );

  if (status === 'loading' && !data) {
    return (
      <div className="bpr-screen">
        <Skeleton height={40} />
        <div className="bpr-kpi-row">
          {[1, 2, 3, 4, 5, 6].map((i) => (
            <Skeleton key={i} height={96} />
          ))}
        </div>
        <Skeleton height={240} />
      </div>
    );
  }

  if (status === 'error') {
    return (
      <Card>
        <p className="bpr-muted">{error || t('common.error')}</p>
        <Button onClick={load}>{t('common.retry')}</Button>
      </Card>
    );
  }

  return (
    <div className="bpr-screen">
      <header className="bpr-hero">
        <div className="bpr-hero-top">
          <div>
            <h1>{t(greetingKey())}, {userName}</h1>
            <p>{t('home.actionNeeded')}</p>
          </div>
          <Button className="bpr-hero-cta" onClick={() => go('quick')}>
            <Plus size={18} aria-hidden="true" />
            {t('quick.open')}
          </Button>
        </div>
        <div className="bpr-hero-tasks">
          {tasks.map(({ id, icon: Icon, label, value, waiting, route }) => (
            <button key={id} type="button" className={waiting ? 'is-waiting' : ''} onClick={() => go(route)}>
              <Icon size={20} aria-hidden="true" />
              <span>{label}</span>
              <strong>{value}</strong>
            </button>
          ))}
        </div>
      </header>

      <GoLiveBanner t={t} go={go} />

      {showChecklist ? (
        <Card
          title={t('onboarding.title')}
          actions={
            <Button variant="ghost" size="sm" onClick={dismissChecklist}>
              {t('onboarding.dismiss')}
            </Button>
          }
        >
          <div className="bpr-start-progress">
            <div className="bpr-progress" aria-hidden="true">
              <span style={{ width: `${(doneCount / CHECKLIST_STEPS.length) * 100}%` }} />
            </div>
            <span className="bpr-muted">
              {t('home.checklistProgress')
                .replace('{done}', formatNumber(doneCount, locale))
                .replace('{total}', formatNumber(CHECKLIST_STEPS.length, locale))}
            </span>
          </div>
          <ol className="bpr-start">
            {checklistState.map((step) => (
              <li key={step.key} className={step.done ? 'is-done' : ''}>
                {step.done ? <Check size={18} aria-label={t('home.stepDone')} /> : null}
                <strong>{t(step.titleKey)}</strong>
                {!step.done ? <p className="bpr-muted">{t(step.helpKey)}</p> : null}
                {!step.done ? (
                  <Button
                    size="sm"
                    variant="secondary"
                    onClick={() => {
                      if (step.mark) markStep(step.mark);
                      go(step.route);
                    }}
                  >
                    {t(step.actionKey)}
                  </Button>
                ) : null}
              </li>
            ))}
          </ol>
        </Card>
      ) : null}

      <div className="bpr-section-head">
        <h2>{t('home.howItGoes')}</h2>
        <DateRangePicker value={range} onChange={setRange} presets={datePresets} />
      </div>

      <div className="bpr-kpi-row">
        <StatCard
          icon={ShoppingBag}
          label={ordersLabel}
          value={formatNumber(kpi?.orders ?? 0, locale)}
          delta={deltas.orders}
        />
        <StatCard
          icon={Coins}
          label={t('home.revenue')}
          value={formatMoney(kpi?.revenue ?? 0, locale)}
          delta={deltas.revenue}
        />
        <StatCard
          icon={Percent}
          label={t('home.conversion')}
          value={
            kpi?.conversion == null
              ? t('home.notEnoughData')
              : `${formatNumber(kpi.conversion, locale)}%`
          }
          delta={kpi?.conversion == null ? undefined : deltas.conversion}
        />
        <StatCard
          icon={Undo2}
          tone="warm"
          label={t('home.returnRate')}
          value={`${formatNumber(returnRate.toFixed(1), locale)}%`}
        />
      </div>

      <div className="bpr-split-2">
        <Card title={chartTitle}>
          {(data?.series || []).length === 0 ? (
            <p className="bpr-muted">{t('home.emptyChart')}</p>
          ) : (
            <RevenueChart series={data.series} locale={locale} label={chartTitle} ordersLabel={t('home.orders')} />
          )}
        </Card>
        <Card title={t('home.topPages')}>
          {(data?.topPages || []).length === 0 ? (
            <EmptyState title={t('home.emptyPages')} />
          ) : (
            <ol className="bpr-rank">
              {data.topPages.map((page) => (
                <li key={page.id}>
                  <button type="button" onClick={() => go('pages/' + page.id)}>
                    <span className="bpr-rank-name">{page.title}</span>
                    <strong>{formatMoney(page.revenue, locale)}</strong>
                    <span className="bpr-rank-bar" aria-hidden="true">
                      <i style={{ width: `${((Number(page.revenue) || 0) / topRevenue) * 100}%` }} />
                    </span>
                    <small>{formatNumber(page.orders, locale)} {t('pages.orders')}</small>
                  </button>
                </li>
              ))}
            </ol>
          )}
        </Card>
      </div>

      <Card
        title={t('home.recent')}
        className="is-flush"
        actions={<Button variant="ghost" size="sm" onClick={() => go('orders')}>{t('home.allOrders')}</Button>}
      >
        {(data?.recentOrders || []).length === 0 ? (
          <EmptyState title={t('home.emptyOrders')} />
        ) : (
          <Table
            columns={[
              {
                key: 'name',
                label: t('field.name'),
                render: (order) => (
                  <div className="bpr-person">
                    <Avatar name={order.name} />
                    <div>
                      <strong>{order.name || '—'}</strong>
                      <small className="bpr-nowrap">{order.number}</small>
                    </div>
                  </div>
                ),
              },
              { key: 'total', label: t('orders.total'), render: (order) => <strong className="bpr-nowrap">{formatMoney(order.total, locale)}</strong> },
              { key: 'status', label: t('pages.status'), render: (order) => <StatusPill status={order.status} label={t('status.' + order.status)} /> },
              { key: 'createdAt', label: t('orders.when'), render: (order) => <span className="bpr-muted">{formatRelative(order.createdAt, locale)}</span> },
            ]}
            rows={data.recentOrders}
            onRowClick={(order) => go('orders/' + order.id)}
          />
        )}
      </Card>
    </div>
  );
}
