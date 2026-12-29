import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { Copy, Download, ExternalLink, LayoutGrid, Link2, MoreVertical, Table as TableIcon, Trash2 } from 'lucide-react';
import {
  Button,
  Card,
  EmptyState,
  IconButton,
  Input,
  Modal,
  RadioCards,
  Select,
  Skeleton,
  StatusPill,
  Table,
  ScreenIcon,
} from '../ui';
import { api } from '../api';
import { formatNumber } from '../format';
import { useConfirm, useToast } from '../providers';
import { copyPageLink } from '../share';
import { templateOptions as pickerOptions } from './TemplateThumb';

export function Pages({ t, go, locale }) {
  const confirm = useConfirm();
  const { success, toast } = useToast();
  const [status, setStatus] = useState('loading');
  const [error, setError] = useState('');
  const [pages, setPages] = useState([]);
  const [meta, setMeta] = useState({ page: 1, totalPages: 1, total: 0 });
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [view, setView] = useState('grid');
  const [menuId, setMenuId] = useState(0);
  const [modalOpen, setModalOpen] = useState(false);
  const [createTemplate, setCreateTemplate] = useState('single');
  const [createLang, setCreateLang] = useState('en');
  const [createTitle, setCreateTitle] = useState('');
  const [busy, setBusy] = useState(false);
  const [bulkOpen, setBulkOpen] = useState(false);
  const [myTemplates, setMyTemplates] = useState([]);
  const [fromLibrary, setFromLibrary] = useState('');

  // The ⋮ menu closes on a click elsewhere or Escape.
  useEffect(() => {
    if (!menuId) {
      return undefined;
    }
    const close = (event) => {
      if (event.type === 'keydown' ? event.key === 'Escape' : !event.target.closest('.bpr-page-card.has-menu')) {
        setMenuId(0);
      }
    };
    document.addEventListener('mousedown', close);
    document.addEventListener('keydown', close);
    return () => {
      document.removeEventListener('mousedown', close);
      document.removeEventListener('keydown', close);
    };
  }, [menuId]);

  useEffect(() => {
    if (!modalOpen) {
      setFromLibrary('');
      return;
    }
    api('library').then((data) => setMyTemplates((data.items || []).filter((item) => item.kind === 'page'))).catch(() => setMyTemplates([]));
  }, [modalOpen]);

  function load(pageNum = 1) {
    setStatus('loading');
    const query = new URLSearchParams({ page: String(pageNum), per_page: '24' });
    api('pages?' + query.toString())
      .then((data) => {
        setPages(data.pages || []);
        setMeta({
          page: data.page || 1,
          totalPages: data.totalPages || 1,
          total: data.total || 0,
        });
        setStatus('ready');
      })
      .catch((err) => {
        setError(err.message);
        setStatus('error');
      });
  }

  useEffect(() => {
    load(1);
  }, []);

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase();
    return pages.filter((page) => {
      if (statusFilter === 'publish' && page.status !== 'publish') return false;
      if (statusFilter === 'draft' && page.status !== 'draft') return false;
      if (q && !String(page.title || '').toLowerCase().includes(q)) return false;
      return true;
    });
  }, [pages, search, statusFilter]);

  async function removePage(id) {
    const ok = await confirm({
      title: t('pages.delete'),
      message: t('pages.deleteConfirm'),
      confirmLabel: t('pages.delete'),
      cancelLabel: t('common.cancel'),
      danger: true,
    });
    if (!ok) return;
    api('pages/' + id, { method: 'DELETE' })
      .then(() => {
        success(t('pages.deleted'));
        load(meta.page);
      })
      .catch((err) => setError(err.message));
  }

  function copyLink(page) {
    const link = page.link || '';
    if (!link) {
      toast({ message: t('pages.noLiveLink') });
      return;
    }
    copyPageLink(link).then(() => success(t('pages.copied'))).catch(() => toast({ message: link }));
  }

  // Export: the whole page as one .json file.
  async function exportPage(page) {
    setMenuId(0);
    try {
      const data = await api('pages/' + page.id + '/export');
      const blob = new window.Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = 'bepari-' + (page.slug || 'page-' + page.id) + '.json';
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => window.URL.revokeObjectURL(url), 1000);
    } catch (err) {
      toast({ message: err.message || t('common.error') });
    }
  }

  // Import: a new draft page from an exported file.
  const importRef = useRef(null);
  async function importFile(event) {
    const file = event.target.files && event.target.files[0];
    event.target.value = '';
    if (!file) {
      return;
    }
    setBusy(true);
    try {
      let data;
      try {
        data = JSON.parse(await file.text());
      } catch (parseError) {
        throw new Error(t('transfer.badFile'));
      }
      const result = await api('pages/import', { method: 'POST', body: { data } });
      success(result.productDropped ? t('transfer.importedNoProduct') : t('transfer.imported'));
      go('pages/' + result.id);
    } catch (err) {
      toast({ message: err.message || t('common.error') });
    } finally {
      setBusy(false);
    }
  }

  async function duplicatePage(page) {
    setBusy(true);
    try {
      // A full copy: sections, offer, order form, colors, SEO and A/B test.
      const created = await api('pages/' + page.id + '/duplicate', {
        method: 'POST',
        body: { title: (page.title || t('editor.untitled')) + ' (2)' },
      });
      success(t('pages.duplicated'));
      go('pages/' + created.id);
    } catch (err) {
      toast({ message: err.message || t('common.error') });
    } finally {
      setBusy(false);
      setMenuId(0);
    }
  }

  function createPage() {
    setBusy(true);
    api('pages', {
      method: 'POST',
      body: {
        template: createTemplate,
        language: createLang,
        title: createTitle.trim(),
        library: fromLibrary,
      },
    })
      .then((page) => {
        setModalOpen(false);
        setCreateTitle('');
        go('pages/' + page.id);
      })
      .catch((err) => {
        setError(err.message);
        setBusy(false);
      });
  }

  const templateOptions = pickerOptions(t);

  if (status === 'loading' && !pages.length) {
    return (
      <div className="bpr-screen">
        <Skeleton height={48} />
        <div className="bpr-grid-cards">
          {[1, 2, 3].map((i) => (
            <Skeleton key={i} height={160} />
          ))}
        </div>
      </div>
    );
  }

  if (status === 'error' && !pages.length) {
    return (
      <Card>
        <p className="bpr-muted">{error || t('common.error')}</p>
        <Button onClick={() => load(1)}>{t('common.retry')}</Button>
      </Card>
    );
  }

  return (
    <div className="bpr-screen">
      <header className="bpr-screen-header">
        <ScreenIcon name="pages" />
        <h1>{t('pages.title')}</h1>
        <div className="bpr-screen-actions">
          <Button variant="ghost" onClick={() => importRef.current && importRef.current.click()} disabled={busy}>{t('transfer.import')}</Button>
          <input ref={importRef} type="file" accept="application/json,.json" hidden aria-label={t('transfer.import')} onChange={importFile} />
          <Button variant="ghost" onClick={() => setBulkOpen(true)}>{t('bulk.open')}</Button>
          <Button variant="ghost" onClick={() => setModalOpen(true)}>{t('pages.fromTemplate')}</Button>
          <Button onClick={() => go('quick')}>{t('quick.open')}</Button>
        </div>
      </header>

      <div className="bpr-filters bpr-pages-filters">
        <Input
          label={t('pages.search')}
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          placeholder={t('pages.search')}
        />
        <div className="bpr-page-filter" role="group" aria-label={t('pages.status')}>
          {[['all', 'pages.filterAll'], ['publish', 'pages.filterLive'], ['draft', 'pages.filterDraft']].map(([key, label]) => (
            <button
              key={key}
              type="button"
              className={statusFilter === key ? 'is-on' : ''}
              aria-pressed={statusFilter === key}
              onClick={() => setStatusFilter(key)}
            >
              {t(label)}
            </button>
          ))}
        </div>
        <div className="bpr-phone-actions" role="group" aria-label={t('pages.viewMode')}>
          <IconButton
            icon={LayoutGrid}
            aria-label={t('pages.viewGrid')}
            className={view === 'grid' ? 'is-active' : ''}
            onClick={() => setView('grid')}
          />
          <IconButton
            icon={TableIcon}
            aria-label={t('pages.viewTable')}
            className={view === 'table' ? 'is-active' : ''}
            onClick={() => setView('table')}
          />
        </div>
      </div>

      {filtered.length === 0 ? (
        <EmptyState
          title={t('pages.emptyTitle')}
          description={t('pages.emptyBody')}
          action={<Button onClick={() => go('quick')}>{t('quick.open')}</Button>}
        />
      ) : view === 'grid' ? (
        <div className="bpr-grid-cards">
          {filtered.map((page) => (
            <article key={page.id} className={'bpr-page-card' + (menuId === page.id ? ' has-menu' : '')}>
              <button
                type="button"
                className="bpr-page-card-thumb"
                aria-label={t('pages.edit') + ': ' + page.title}
                onClick={() => go('pages/' + page.id)}
                style={{
                  '--pc-brand': page.brand || '#0F6E56',
                  backgroundImage: page.image ? 'url("' + page.image.replace(/"/g, '%22') + '")' : undefined,
                }}
              >
                {page.image ? null : (
                  <span className="bpr-page-card-ph" aria-hidden="true">
                    <i /><i /><i />
                  </span>
                )}
                <span className="bpr-page-card-status">
                  <StatusPill
                    status={page.status === 'publish' ? 'delivered' : 'pending'}
                    label={page.status === 'publish' ? t('pages.published') : t('pages.draft')}
                  />
                </span>
                <span className="bpr-page-card-lang">{page.language === 'bn' ? 'বাংলা' : 'EN'}</span>
              </button>
              <h3 className="bpr-page-card-title" title={page.title}>{page.title || t('editor.untitled')}</h3>
              <dl className="bpr-page-card-stats">
                <div>
                  <dt>{t('pages.visits')}</dt>
                  <dd>{formatNumber(page.visits, locale)}</dd>
                </div>
                <div>
                  <dt>{t('pages.orders')}</dt>
                  <dd>{formatNumber(page.orders, locale)}</dd>
                </div>
                <div>
                  <dt>{t('pages.conversion')}</dt>
                  <dd>{formatNumber(page.conversion, locale)}%</dd>
                </div>
              </dl>
              <div className="bpr-screen-actions bpr-page-card-actions">
                <Button size="sm" onClick={() => go('pages/' + page.id)}>
                  {t('pages.edit')}
                </Button>
                {page.link || page.previewLink ? (
                  <a
                    className="bpr-ui-btn is-secondary is-sm bpr-card-view"
                    href={page.link || page.previewLink}
                    target="_blank"
                    rel="noreferrer"
                  >
                    <ExternalLink size={14} aria-hidden /> {page.link ? t('pages.view') : t('pages.preview')}
                  </a>
                ) : null}
                <div style={{ position: 'relative', marginInlineStart: 'auto' }}>
                  <IconButton
                    icon={MoreVertical}
                    aria-label={t('pages.more')}
                    onClick={() => setMenuId(menuId === page.id ? 0 : page.id)}
                  />
                  {menuId === page.id ? (
                    <div className="bpr-page-menu" role="menu">
                      <div className="bpr-detail-stack">
                        <Button variant="ghost" size="sm" onClick={() => { go('pages/' + page.id); setMenuId(0); }}>
                          {t('pages.edit')}
                        </Button>
                        {page.link || page.previewLink ? (
                          <a className="bpr-ui-btn is-ghost is-sm" href={page.link || page.previewLink} target="_blank" rel="noreferrer">
                            {page.link ? t('pages.view') : t('pages.preview')}
                          </a>
                        ) : null}
                        <Button variant="ghost" size="sm" onClick={() => copyLink(page)}>
                          {t('pages.copyLink')}
                        </Button>
                        <Button variant="ghost" size="sm" onClick={() => duplicatePage(page)} disabled={busy}>
                          {t('pages.duplicate')}
                        </Button>
                        <Button variant="ghost" size="sm" onClick={() => exportPage(page)}>
                          {t('transfer.export')}
                        </Button>
                        <Button variant="danger" size="sm" onClick={() => { setMenuId(0); removePage(page.id); }}>
                          {t('pages.delete')}
                        </Button>
                      </div>
                    </div>
                  ) : null}
                </div>
              </div>
            </article>
          ))}
        </div>
      ) : (
        <Table
          columns={[
            { key: 'title', label: t('pages.name') },
            { key: 'status', label: t('pages.status') },
            { key: 'visits', label: t('pages.visits'), sortable: true },
            { key: 'orders', label: t('pages.orders'), sortable: true },
            { key: 'conversion', label: t('pages.conversion'), sortable: true },
            { key: 'actions', label: '' },
          ]}
          rows={filtered.map((page) => ({
            id: page.id,
            title: (
              <Button variant="ghost" size="sm" onClick={() => go('pages/' + page.id)}>
                {page.title}
              </Button>
            ),
            status: (
              <StatusPill
                status={page.status === 'publish' ? 'delivered' : 'pending'}
                label={page.status === 'publish' ? t('pages.published') : t('pages.draft')}
              />
            ),
            visits: formatNumber(page.visits, locale),
            orders: formatNumber(page.orders, locale),
            conversion: `${formatNumber(page.conversion, locale)}%`,
            actions: (
              <div className="bpr-row-actions">
                <Button size="sm" onClick={() => go('pages/' + page.id)}>{t('pages.edit')}</Button>
                {page.link || page.previewLink ? (
                  <a
                    className="bpr-ui-icon-btn is-md"
                    href={page.link || page.previewLink}
                    target="_blank"
                    rel="noreferrer"
                    title={page.link ? t('pages.view') : t('pages.preview')}
                    aria-label={page.link ? t('pages.view') : t('pages.preview')}
                  >
                    <ExternalLink size={18} aria-hidden />
                  </a>
                ) : <span className="bpr-row-gap" aria-hidden="true" />}
                <IconButton icon={Copy} title={t('pages.duplicate')} aria-label={t('pages.duplicate')} disabled={busy} onClick={() => duplicatePage(page)} />
                <IconButton icon={Link2} title={t('pages.copyLink')} aria-label={t('pages.copyLink')} onClick={() => copyLink(page)} />
                <IconButton icon={Download} title={t('transfer.export')} aria-label={t('transfer.export')} onClick={() => exportPage(page)} />
                <IconButton icon={Trash2} className="is-danger" title={t('pages.delete')} aria-label={t('pages.delete')} onClick={() => removePage(page.id)} />
              </div>
            ),
          }))}
        />
      )}

      {meta.totalPages > 1 ? (
        <div className="bpr-pager">
          <span className="bpr-muted">
            {t('pages.pageOf')
              .replace('{page}', formatNumber(meta.page, locale))
              .replace('{total}', formatNumber(meta.totalPages, locale))}
          </span>
          <div className="bpr-screen-actions">
            <Button
              variant="secondary"
              size="sm"
              disabled={meta.page <= 1}
              onClick={() => load(meta.page - 1)}
            >
              {t('pages.prev')}
            </Button>
            <Button
              variant="secondary"
              size="sm"
              disabled={meta.page >= meta.totalPages}
              onClick={() => load(meta.page + 1)}
            >
              {t('pages.next')}
            </Button>
          </div>
        </div>
      ) : null}

      <FromProductsModal t={t} open={bulkOpen} onClose={() => setBulkOpen(false)} onMade={() => load(1)} go={go} defaultLang={createLang} />

      <Modal
        open={modalOpen}
        onClose={() => !busy && setModalOpen(false)}
        title={t('pages.createModal')}
        footer={
          <>
            <Button variant="ghost" onClick={() => setModalOpen(false)} disabled={busy}>
              {t('common.cancel')}
            </Button>
            <Button onClick={createPage} loading={busy}>
              {t('pages.new')}
            </Button>
          </>
        }
      >
        <div className="bpr-detail-stack">
          {myTemplates.length ? (
            <Select label={t('library.startFrom')} value={fromLibrary} onChange={(e) => setFromLibrary(e.target.value)}>
              <option value="">{t('library.builtIn')}</option>
              {myTemplates.map((item) => (
                <option key={item.id} value={item.id}>{item.name}</option>
              ))}
            </Select>
          ) : null}
          {fromLibrary ? null : (
          <RadioCards
            legend={t('pages.templatePick')}
            className="bpr-template-picker"
            value={createTemplate}
            onChange={setCreateTemplate}
            options={templateOptions}
          />
          )}
          {fromLibrary ? null : (
          <Select label={t('pages.language')} value={createLang} onChange={(e) => setCreateLang(e.target.value)}>
            <option value="en">{t('settings.english')}</option>
            <option value="bn">{t('settings.bangla')}</option>
          </Select>
          )}
          <Input
            label={t('pages.pageTitle')}
            value={createTitle}
            onChange={(e) => setCreateTitle(e.target.value)}
            placeholder={t('pages.pageTitlePlaceholder')}
          />
        </div>
      </Modal>
    </div>
  );
}
/**
 * Draft pages from store products, several at once. Each page gets the
 * product's own text and reviews; sections it has nothing for are hidden.
 */
function FromProductsModal({ t, open, onClose, onMade, go, defaultLang }) {
  const [query, setQuery] = useState('');
  const [products, setProducts] = useState([]);
  const [loading, setLoading] = useState(false);
  const [picked, setPicked] = useState([]);
  const [lang, setLang] = useState(defaultLang || 'en');
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState(null);
  const [searchError, setSearchError] = useState(false);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    if (!open) {
      setQuery('');
      setPicked([]);
      setResult(null);
      return undefined;
    }
    let cancelled = false;
    setLoading(true);
    setSearchError(false);
    const timer = window.setTimeout(() => {
      api('wc-products?q=' + encodeURIComponent(query))
        .then((data) => { if (!cancelled) setProducts(data.products || []); })
        .catch(() => {
          if (!cancelled) {
            setProducts([]);
            setSearchError(true);
          }
        })
        .then(() => { if (!cancelled) setLoading(false); });
    }, query ? 250 : 0);
    return () => { cancelled = true; window.clearTimeout(timer); };
  }, [open, query, attempt]);

  function toggle(id) {
    setPicked((current) => (current.includes(id) ? current.filter((item) => item !== id) : (current.length < 20 ? current.concat(id) : current)));
  }

  async function make() {
    setBusy(true);
    try {
      const data = await api('pages/from-products', { method: 'POST', body: { productIds: picked, language: lang } });
      setResult(data);
      setPicked([]);
      onMade();
    } catch (err) {
      setResult({ made: [], failed: [{ productId: 0, message: err.message }] });
    } finally {
      setBusy(false);
    }
  }

  return (
    <Modal
      open={open}
      onClose={() => !busy && onClose()}
      title={t('bulk.title')}
      footer={
        result ? (
          <Button onClick={onClose}>{t('bulk.done')}</Button>
        ) : (
          <>
            <Button variant="ghost" onClick={onClose} disabled={busy}>{t('common.cancel')}</Button>
            <Button onClick={make} loading={busy} disabled={!picked.length}>
              {t('bulk.make').replace('{n}', String(picked.length))}
            </Button>
          </>
        )
      }
    >
      {result ? (
        <div className="bpr-detail-stack">
          <p>{t('bulk.made').replace('{n}', String(result.made.length))}</p>
          <ul className="bpr-bulk-list">
            {result.made.map((row) => (
              <li key={row.pageId}>
                <span>{row.title}</span>
                <Button size="sm" variant="ghost" onClick={() => { onClose(); go('pages/' + row.pageId); }}>{t('bulk.openPage')}</Button>
              </li>
            ))}
          </ul>
          {result.failed.length ? (
            <p className="bpr-banner" role="alert">{t('bulk.failed').replace('{n}', String(result.failed.length))} {result.failed.map((row) => row.message).join(' ')}</p>
          ) : null}
        </div>
      ) : (
        <div className="bpr-detail-stack">
          <p className="bpr-muted">{t('bulk.help')}</p>
          <Input label={t('offer.wcSearch')} value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t('offer.wcSearchPlaceholder')} />
          <Select label={t('pages.language')} value={lang} onChange={(e) => setLang(e.target.value)}>
            <option value="en">{t('settings.english')}</option>
            <option value="bn">{t('settings.bangla')}</option>
          </Select>
          {loading ? <p className="bpr-muted">{t('common.loading')}</p> : null}
          {!loading && searchError ? (
            <div className="bpr-banner" role="alert">
              <p>{t('common.error')}</p>
              <Button size="sm" variant="ghost" onClick={() => setAttempt((n) => n + 1)}>{t('common.retry')}</Button>
            </div>
          ) : null}
          {!loading && !searchError && products.length === 0 ? <p className="bpr-muted">{t('offer.wcNone')}</p> : null}
          <ul className="bpr-bulk-list">
            {products.map((product) => (
              <li key={product.id}>
                <label>
                  <input type="checkbox" checked={picked.includes(product.id)} onChange={() => toggle(product.id)} />
                  {' '}{product.name}
                  {product.pages > 0 ? <em className="bpr-tag">{t('bulk.hasPage').replace('{n}', String(product.pages))}</em> : null}
                </label>
                <small className="bpr-muted">{product.priceHtml}</small>
              </li>
            ))}
          </ul>
        </div>
      )}
    </Modal>
  );
}
