import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { api, AsyncView, money, prime } from '../api';
import { useConfirm } from '../providers';
import { copyPageLink } from '../share';
import { Button, Modal, Tabs } from '../ui';
import { EditorTopBar } from './EditorTopBar';
import { readableUrl } from '../format';
import { walletNumberOk } from '../walletNumber';
import { EditorSectionList } from './EditorSectionList';
import { Icon, IconButton, SECTION_ICONS } from './editorShared';

/** Width the page is laid out at in the desktop/tablet preview; the frame is scaled down to fit the stage. */
const VIRTUAL_WIDTH = { desktop: 1100, tablet: 768 };

function previewScale(device, fit) {
  const virtual = VIRTUAL_WIDTH[device];
  if (!virtual || !fit.w) {
    return 1;
  }
  return Math.min(1, Math.max(0.3, (fit.w - 40) / virtual));
}

/** Section picker groups, ordered by what the seller is trying to do. */
const TYPE_GROUPS = [
  { key: 'attention', types: ['hero', 'countdown', 'whatsapp', 'call_button', 'proof'] },
  { key: 'trust', types: ['benefits', 'reviews', 'guarantee', 'trust', 'faq', 'tabs', 'compare', 'table', 'text'] },
  { key: 'product', types: ['product', 'bundles', 'gallery', 'before_after', 'video', 'video_review', 'steps', 'timeline', 'order_form'] },
  { key: 'advanced', types: ['columns', 'shortcode', 'html'] },
];

/** Tiny CSS wireframe so sellers can see what a section looks like before adding it. */
function SectionThumb({ type }) {
  return (
    <span className={`bpr-thumb bpr-thumb-${type}`} aria-hidden="true">
      <i />
      <i />
      <i />
    </span>
  );
}

/** Index where a new section goes: after the selected one, else above the order form. */
function insertIndex(sections, type, selectedId) {
  const formIndex = sections.findIndex((item) => item.type === 'order_form');
  if (type === 'order_form') {
    return sections.length;
  }
  const selectedIndex = selectedId ? sections.findIndex((item) => item.id === selectedId) : -1;
  if (selectedIndex >= 0) {
    const after = selectedIndex + 1;
    return formIndex >= 0 && after > formIndex ? formIndex : after;
  }
  return formIndex >= 0 ? formIndex : sections.length;
}
const HTML_LIMIT = 20000;
const CODE_LIMIT = 50000;
// JavaScript is only for users WordPress lets post unfiltered HTML.
const CAN_SCRIPT = Boolean(window.bepariBoot && window.bepariBoot.unfilteredHtml);

/** A CSS or JavaScript box. Scripts are read-only for users who may not add them. */
function CodeBox({ t, kind, value, onChange }) {
  const locked = kind === 'js' && !CAN_SCRIPT;
  return (
    <Field label={t('code.' + kind)} help={locked ? t('code.jsLocked') : t('code.' + kind + 'Help')}>
      <textarea
        className="bpr-code"
        rows={kind === 'js' ? 8 : 6}
        spellCheck="false"
        dir="ltr"
        value={value || ''}
        maxLength={CODE_LIMIT}
        readOnly={locked}
        placeholder={kind === 'js' ? "document.querySelector('.my-button')…" : '.my-box { padding: 16px; }'}
        onChange={(event) => onChange(event.target.value)}
      />
    </Field>
  );
}
const METHODS = ['cod', 'manual_bkash', 'manual_nagad', 'sslcommerz'];
const ITEM_LIMITS = { tabs: 6, benefits: 6, reviews: 8, faq: 12, steps: 6, timeline: 6, video_review: 6 };
const SINGLE_TYPES = ['order_form', 'whatsapp', 'proof', 'call_button'];
const BULLET_LIMIT = 8;
const COLOR_GROUPS = [
  ['colors.main', ['brand', 'brandForeground', 'accent']],
  ['colors.surface', ['canvas', 'card', 'text', 'muted', 'border']],
  ['colors.status', ['success', 'warning', 'danger']],
];
const PREVIEW_CSS = '[data-bpr-section]{cursor:pointer;outline:2px solid transparent;outline-offset:-2px;transition:outline-color .15s}'
  + '[data-bpr-section]:hover{outline-color:rgba(34,113,177,.45)}'
  + '[data-bpr-section].bpr-ed-sel{outline-color:#2271B1}'
  + '[data-bpr-prop]{outline:1px dashed transparent;outline-offset:2px;min-width:1ch}'
  + '[data-bpr-prop]:hover,[data-bpr-prop]:focus{outline-color:rgba(34,113,177,.55);background:rgba(34,113,177,.06)}'
  + '[data-bpr-prop][contenteditable="true"]{cursor:text}';

function setByPath(source, path, value) {
  const parts = String(path || '').split('.').filter(Boolean);
  if (parts.length === 0) {
    return source;
  }
  const clone = Array.isArray(source) ? source.slice() : { ...(source || {}) };
  let cursor = clone;
  for (let i = 0; i < parts.length - 1; i += 1) {
    const key = parts[i];
    const next = cursor[key];
    const copy = Array.isArray(next) ? next.slice() : { ...(next || {}) };
    cursor[key] = copy;
    cursor = copy;
  }
  cursor[parts[parts.length - 1]] = value;
  return clone;
}

function blankSection(type, t) {
  const props = {
    hero: { eyebrow: '', title: t('section.hero'), subtitle: '', imageUrl: '', buttonLabel: t('editor.orderNow') },
    benefits: { title: t('section.benefits'), items: [{ title: '', text: '' }] },
    product: { title: t('section.product'), text: '', imageUrl: '', bullets: [] },
    countdown: { title: t('section.countdown'), endsAt: '' },
    reviews: { title: t('section.reviews'), items: [{ name: '', text: '', rating: 5 }] },
    faq: { title: t('section.faq'), items: [{ q: '', a: '' }] },
    tabs: { title: '', items: [{ title: t('tabs.sample1'), text: '' }, { title: t('tabs.sample2'), text: '' }] },
    guarantee: { title: t('section.guarantee'), text: '' },
    before_after: { title: t('section.before_after'), beforeUrl: '', afterUrl: '', beforeLabel: '', afterLabel: '', caption: '' },
    video_review: { title: t('section.video_review'), items: [{ name: '', url: '', text: '' }] },
    timeline: { title: t('section.timeline'), items: [1, 2, 3, 4].map((n) => ({ title: t('timeline.t' + n), text: t('timeline.x' + n) })) },
    call_button: { title: '', phone: '', messenger: '', callLabel: '', messengerLabel: '' },
    trust: { title: '', badges: [{ key: 'cod', text: '' }, { key: 'delivery', text: '' }, { key: 'secure', text: '' }] },
    html: { html: '', css: '', js: '' },
    columns: {
      title: '',
      layout: '1-1',
      mobileReverse: false,
      align: 'top',
      gap: 'normal',
      card: '',
      columns: [
        { blocks: [{ type: 'text', body: '<p>' + t('columns.sampleText') + '</p>' }] },
        { blocks: [{ type: 'image', url: '', alt: '' }] },
      ],
    },
    shortcode: { code: '' },
    order_form: { title: t('section.order_form'), buttonLabel: t('editor.orderNow') },
    gallery: { title: t('section.gallery'), images: [] },
    video: { title: t('section.video'), url: '', caption: '' },
    steps: {
      title: t('section.steps'),
      items: [{ title: t('steps.s1'), text: '' }, { title: t('steps.s2'), text: '' }, { title: t('steps.s3'), text: '' }],
    },
    compare: {
      title: t('section.compare'),
      usLabel: t('compare.us'),
      themLabel: t('compare.them'),
      rows: [{ label: '', us: '✓', them: '✗' }],
    },
    whatsapp: { number: '', label: '', message: '' },
    proof: { days: 7, delay: 6, gap: 18, min: 3 },
    bundles: { title: t('section.bundles'), popular: 0, showSingle: true },
    table: { title: t('section.table'), headers: [t('table.size'), t('table.chest'), t('table.length')], rows: [['M', '', ''], ['L', '', '']], note: '' },
    text: { title: '', body: '' },
  };
  return {
    id: 's_' + Math.random().toString(36).slice(2, 10),
    type,
    hidden: false,
    props: props[type],
  };
}

function chooseImage(onPick) {
  if (!window.wp || !window.wp.media) {
    return false;
  }
  const frame = window.wp.media({ title: 'Bepari', multiple: false, library: { type: 'image' } });
  frame.on('select', () => {
    const file = frame.state().get('selection').first().toJSON();
    onPick(file.url || '');
  });
  frame.open();
  return true;
}

function gatewayIssue(method, settings) {
  if (!settings || !settings.gateways) {
    return '';
  }
  const gateway = settings.gateways[method];
  if (!gateway || !gateway.enabled) {
    return 'off';
  }
  if ((method === 'manual_bkash' || method === 'manual_nagad') && !walletNumberOk(gateway.number)) {
    return 'number';
  }
  if (method === 'sslcommerz' && !settings.ssl_ready) {
    return 'ssl';
  }
  return '';
}

export function Editor({ t, id, go }) {
  const confirm = useConfirm();
  const [status, setStatus] = useState('loading');
  const [error, setError] = useState('');
  const [page, setPage] = useState(null);
  const [saved, setSaved] = useState('');
  const [liveStatus, setLiveStatus] = useState('draft');
  const [view, setView] = useState({ kind: 'home' });
  const [device, setDevice] = useState('phone');
  const [html, setHtml] = useState('');
  const [previewError, setPreviewError] = useState(false);
  const [previewBusy, setPreviewBusy] = useState(false);
  const [saving, setSaving] = useState('');
  const [justSaved, setJustSaved] = useState(false);
  const [settings, setSettings] = useState(null);
  const [history, setHistory] = useState([]);
  const [redoStack, setRedoStack] = useState([]);
  const [settingsTab, setSettingsTab] = useState('offer');
  // Counts up each time the link under the title is clicked: opens the link field.
  const [linkFocus, setLinkFocus] = useState(0);
  const [addOpen, setAddOpen] = useState(false);
  const [historyOpen, setHistoryOpen] = useState(false);
  // The look-over before going live: its findings, and whether publishing is waiting on it.
  const [checkup, setCheckup] = useState(null);
  const checkingRef = useRef(false);
  // The address, shown right after the page goes live.
  const [wentLive, setWentLive] = useState('');
  // Focus mode by default: hides the WP admin menu/bar so the preview gets the full width.
  const [fullscreen, setFullscreen] = useState(true);

  const frameRef = useRef(null);
  const scrollRef = useRef(0);
  const selectedRef = useRef('');
  const requestRef = useRef(0);
  // The page whose preview came with it when the editor opened; no need to ask for it again.
  const seededRef = useRef(null);
  const pageRef = useRef(null);
  const actionsRef = useRef({});
  const autosaveRef = useRef(0);
  const queuedRef = useRef(null);
  const skipHistoryRef = useRef(false);
  const editingRef = useRef(false);
  const [toolbar, setToolbar] = useState(null);
  const deviceRef = useRef(null);
  const fitObserver = useRef(null);
  const [fit, setFit] = useState({ w: 0, h: 0 });
  const fitRef = useCallback((node) => {
    if (fitObserver.current) {
      fitObserver.current.disconnect();
      fitObserver.current = null;
    }
    if (!node || !window.ResizeObserver) {
      return;
    }
    const measure = () => setFit((prev) => (
      prev.w === node.clientWidth && prev.h === node.clientHeight ? prev : { w: node.clientWidth, h: node.clientHeight }
    ));
    fitObserver.current = new window.ResizeObserver(measure);
    fitObserver.current.observe(node);
    measure();
  }, []);

  const dirty = page ? JSON.stringify(page) !== saved : false;
  pageRef.current = page;

  // One request brings the page, the library, the settings, the scroll report and
  // the first preview, instead of five.
  function load() {
    setStatus('loading');
    api('pages/' + id + '/editor').then((bundle) => {
      const data = bundle.page;
      setLibrary(bundle.library || []);
      if (bundle.settings) {
        setSettings(bundle.settings);
      }
      if (bundle.reach) {
        prime('reach?page_id=' + id + '&range=30', bundle.reach);
      }
      if (typeof bundle.html === 'string') {
        seededRef.current = data;
        setHtml(bundle.html);
        setPreviewError(false);
      }
      setPage(data);
      setSaved(JSON.stringify(data));
      setLiveStatus(data.status);
      setView({ kind: 'home' });
      setStatus('ready');
    }).catch((err) => {
      setError(err.message);
      setStatus('error');
    });
  }

  useEffect(load, [id]);

  // "My sections" and "My templates".
  const [library, setLibrary] = useState([]);

  useEffect(() => {
    if (!page || editingRef.current) {
      return undefined;
    }
    if (seededRef.current === page) {
      seededRef.current = null;
      setPreviewBusy(false);
      return undefined;
    }
    seededRef.current = null;
    setPreviewBusy(true);
    const handle = window.setTimeout(() => {
      if (editingRef.current) {
        setPreviewBusy(false);
        return;
      }
      const request = ++requestRef.current;
      api('preview', { method: 'POST', body: page }).then((data) => {
        if (request !== requestRef.current || editingRef.current) {
          return;
        }
        try {
          const win = frameRef.current && frameRef.current.contentWindow;
          scrollRef.current = win ? win.scrollY || 0 : 0;
        } catch (err) {
          scrollRef.current = 0;
        }
        setHtml(data.html || '');
        setPreviewError(false);
        setPreviewBusy(false);
      }).catch(() => {
        if (request === requestRef.current) {
          setPreviewError(true);
          setPreviewBusy(false);
        }
      });
    }, 350);
    return () => window.clearTimeout(handle);
  }, [page]);

  useEffect(() => {
    if (!dirty) {
      return undefined;
    }
    const warn = (event) => {
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  useEffect(() => {
    const onKey = (event) => {
      if ((event.ctrlKey || event.metaKey) && String(event.key).toLowerCase() === 's') {
        event.preventDefault();
        actionsRef.current.save();
      }
      if ((event.ctrlKey || event.metaKey) && String(event.key).toLowerCase() === 'z' && !event.shiftKey) {
        event.preventDefault();
        actionsRef.current.undo();
      }
      if ((event.ctrlKey || event.metaKey) && (String(event.key).toLowerCase() === 'y' || (String(event.key).toLowerCase() === 'z' && event.shiftKey))) {
        event.preventDefault();
        actionsRef.current.redo();
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, []);

  useEffect(() => {
    if (!page || !dirty || saving) {
      return undefined;
    }
    const handle = window.setTimeout(() => {
      autosaveRef.current += 1;
      actionsRef.current.save();
    }, 4000);
    return () => window.clearTimeout(handle);
  }, [page, dirty, saving]);

  useEffect(() => {
    document.body.classList.toggle('bepari-fullscreen', fullscreen);
    document.documentElement.classList.toggle('bepari-fullscreen', fullscreen);
    return () => {
      document.body.classList.remove('bepari-fullscreen');
      document.documentElement.classList.remove('bepari-fullscreen');
    };
  }, [fullscreen]);

  const selectedId = view.kind === 'section' ? view.id : '';
  useEffect(() => {
    selectedRef.current = selectedId;
    markSelected(selectedId, view.from !== 'preview');
    placeToolbar(selectedId);
  }, [selectedId, html, device, fit.w, fit.h]);

  function frameDoc() {
    try {
      return frameRef.current ? frameRef.current.contentDocument : null;
    } catch (err) {
      return null;
    }
  }

  function markSelected(sectionId, scroll) {
    const doc = frameDoc();
    if (!doc) {
      return;
    }
    doc.querySelectorAll('.bpr-ed-sel').forEach((node) => node.classList.remove('bpr-ed-sel'));
    if (!sectionId) {
      return;
    }
    const node = doc.querySelector('[data-bpr-section="' + sectionId + '"]');
    if (!node) {
      return;
    }
    node.classList.add('bpr-ed-sel');
    if (scroll) {
      // Scroll only the preview iframe — scrollIntoView would also scroll the whole WP admin page.
      const win = doc.defaultView;
      if (win) {
        win.scrollTo({ top: Math.max(0, node.getBoundingClientRect().top + win.scrollY - 12), behavior: 'smooth' });
      }
    }
  }

  function applyPropPath(sectionId, path, value) {
    setPage((current) => {
      if (!current) {
        return current;
      }
      pushHistory(current);
      return {
        ...current,
        sections: current.sections.map((section) => {
          if (section.id !== sectionId) {
            return section;
          }
          return { ...section, props: setByPath(section.props || {}, path, value) };
        }),
      };
    });
  }

  function placeToolbar(sectionId) {
    const doc = frameDoc();
    const frame = frameRef.current;
    if (!doc || !frame || !sectionId) {
      setToolbar(null);
      return;
    }
    const node = doc.querySelector('[data-bpr-section="' + sectionId + '"]');
    if (!node) {
      setToolbar(null);
      return;
    }
    // Coordinates are relative to the .bpr-device-fit wrapper; the toolbar sits outside the scaled frame.
    const scale = previewScale(device, fit);
    const deviceEl = deviceRef.current;
    const nodeRect = node.getBoundingClientRect();
    const originX = scale < 1 ? (fit.w - VIRTUAL_WIDTH[device] * scale) / 2 : (deviceEl ? deviceEl.offsetLeft : 0);
    const originY = scale < 1 ? 0 : (deviceEl ? deviceEl.offsetTop : 0);
    // Sit just above the section so the bar does not cover its content; when there is no room above,
    // tuck it into the section's top-right corner instead.
    const sectionTop = originY + (frame.offsetTop + nodeRect.top) * scale;
    const above = sectionTop - 26;
    const flip = above < 4;
    setToolbar({
      id: sectionId,
      flip,
      top: Math.min(flip ? 4 : above, Math.max(4, fit.h - 40)),
      left: Math.max(8, originX + (frame.offsetLeft + (flip ? nodeRect.right : nodeRect.left)) * scale + (flip ? -6 : 0)),
    });
  }

  function onFrameLoad() {
    const doc = frameDoc();
    if (!doc || !doc.head) {
      return;
    }
    const style = doc.createElement('style');
    style.textContent = PREVIEW_CSS;
    doc.head.appendChild(style);
    // Keep the floating toolbar glued to the selected section while the preview scrolls (incl. smooth scroll).
    let scrollFrame = 0;
    doc.addEventListener('scroll', () => {
      if (scrollFrame) {
        return;
      }
      scrollFrame = window.requestAnimationFrame(() => {
        scrollFrame = 0;
        actionsRef.current.place();
      });
    }, { passive: true });
    doc.addEventListener('click', (event) => {
      const editable = event.target && event.target.closest ? event.target.closest('[data-bpr-prop]') : null;
      if (editable) {
        const sectionNode = editable.closest('[data-bpr-section]');
        if (sectionNode) {
          actionsRef.current.pick(sectionNode.getAttribute('data-bpr-section'));
        }
        return;
      }
      const node = event.target && event.target.closest ? event.target.closest('[data-bpr-section]') : null;
      if (!node) {
        return;
      }
      event.preventDefault();
      actionsRef.current.pick(node.getAttribute('data-bpr-section'));
    }, true);
    doc.addEventListener('focusin', (event) => {
      const editable = event.target && event.target.closest ? event.target.closest('[data-bpr-prop]') : null;
      if (!editable) {
        return;
      }
      editingRef.current = true;
      editable.setAttribute('contenteditable', 'true');
    }, true);
    doc.addEventListener('focusout', (event) => {
      const editable = event.target && event.target.closest ? event.target.closest('[data-bpr-prop]') : null;
      if (!editable) {
        return;
      }
      const sectionNode = editable.closest('[data-bpr-section]');
      const sectionId = sectionNode ? sectionNode.getAttribute('data-bpr-section') : '';
      const path = editable.getAttribute('data-bpr-prop') || '';
      const value = (editable.textContent || '').trim();
      editable.removeAttribute('contenteditable');
      editingRef.current = false;
      if (sectionId && path) {
        applyPropPath(sectionId, path, value);
      }
    }, true);
    doc.addEventListener('keydown', (event) => {
      const editable = event.target && event.target.closest ? event.target.closest('[data-bpr-prop]') : null;
      if (!editable) {
        return;
      }
      if (event.key === 'Enter' && editable.tagName !== 'P' && !editable.closest('.bpr-lead')) {
        event.preventDefault();
        editable.blur();
      }
    }, true);
    doc.addEventListener('submit', (event) => event.preventDefault(), true);
    try {
      frameRef.current.contentWindow.scrollTo(0, scrollRef.current);
    } catch (err) {
      // The preview is same-origin; ignore if the browser blocks it.
    }
    markSelected(selectedRef.current, false);
    placeToolbar(selectedRef.current);
  }

  function pushHistory(snapshot) {
    if (skipHistoryRef.current || !snapshot) {
      return;
    }
    setHistory((current) => current.concat(JSON.stringify(snapshot)).slice(-30));
    setRedoStack([]);
  }

  // The other-language link is saved by its own request, so it does not make the page "unsaved".
  function setTranslation(translation) {
    setPage((current) => ({ ...current, translation }));
    setSaved((current) => {
      try {
        return JSON.stringify({ ...JSON.parse(current), translation });
      } catch (err) {
        return current;
      }
    });
  }

  function patch(partial) {
    setPage((current) => {
      pushHistory(current);
      return { ...current, ...partial };
    });
  }

  function setSections(next) {
    setPage((current) => {
      pushHistory(current);
      return { ...current, sections: typeof next === 'function' ? next(current.sections) : next };
    });
  }

  function undo() {
    const currentPage = pageRef.current;
    if (!currentPage) {
      return;
    }
    setHistory((current) => {
      if (current.length === 0) {
        return current;
      }
      const next = current.slice();
      const raw = next.pop();
      try {
        skipHistoryRef.current = true;
        setRedoStack((redo) => redo.concat(JSON.stringify(currentPage)).slice(-30));
        setPage(JSON.parse(raw));
      } catch (err) {
        // Ignore bad history entries.
      }
      skipHistoryRef.current = false;
      return next;
    });
  }

  function redo() {
    setRedoStack((current) => {
      if (current.length === 0 || !pageRef.current) {
        return current;
      }
      const next = current.slice();
      const raw = next.pop();
      try {
        skipHistoryRef.current = true;
        setHistory((hist) => hist.concat(JSON.stringify(pageRef.current)).slice(-30));
        setPage(JSON.parse(raw));
      } catch (err) {
        // Ignore bad redo entries.
      }
      skipHistoryRef.current = false;
      return next;
    });
  }

  function openSettings(tab) {
    setSettingsTab(tab);
    setView({ kind: 'settings' });
  }

  function replaceSection(sectionId, next) {
    setSections((sections) => sections.map((item) => (item.id === sectionId ? next : item)));
    setView({ kind: 'section', id: next.id });
  }

  function insertShared(item) {
    const created = { id: 's_' + Math.random().toString(36).slice(2, 10), type: 'shared', hidden: false, props: { ref: item.id, name: item.name }, style: {} };
    const anchorId = selectedRef.current;
    setSections((sections) => {
      const next = sections.slice();
      next.splice(insertIndex(sections, item.type, anchorId), 0, created);
      return next;
    });
    setView({ kind: 'section', id: created.id });
    setAddOpen(false);
  }

  function patchSection(sectionId, props) {
    setSections((sections) => sections.map((section) => (
      section.id === sectionId ? { ...section, props: { ...section.props, ...props } } : section
    )));
  }

  function renameSection(sectionId, name) {
    setSections((sections) => sections.map((section) => (
      section.id === sectionId ? { ...section, name } : section
    )));
  }

  // Settings of the section itself, outside its content and look (its id and classes).
  function patchSectionMeta(sectionId, partial) {
    setSections((sections) => sections.map((section) => (
      section.id === sectionId ? { ...section, ...partial } : section
    )));
  }

  function patchSectionStyle(sectionId, style) {
    setSections((sections) => sections.map((section) => (
      section.id === sectionId ? { ...section, style: { ...(section.style || {}), ...style } } : section
    )));
  }

  function reorder(from, to) {
    if (from === to || from < 0 || to < 0) {
      return;
    }
    setSections((sections) => {
      if (from >= sections.length || to >= sections.length) {
        return sections;
      }
      const next = sections.slice();
      const [item] = next.splice(from, 1);
      next.splice(to, 0, item);
      return next;
    });
  }

  function toggleHidden(sectionId) {
    setSections((sections) => sections.map((item) => (item.id === sectionId ? { ...item, hidden: !item.hidden } : item)));
  }

  function duplicateSection(sectionId) {
    const source = page.sections.find((item) => item.id === sectionId);
    if (!source || SINGLE_TYPES.includes(source.type)) {
      return;
    }
    const copy = JSON.parse(JSON.stringify(source));
    copy.id = 's_' + Math.random().toString(36).slice(2, 10);
    // An HTML id names one element only, so the copy starts without it.
    delete copy.anchor;
    setSections((sections) => {
      const next = sections.slice();
      next.splice(sections.findIndex((item) => item.id === sectionId) + 1, 0, copy);
      return next;
    });
    setView({ kind: 'section', id: copy.id });
  }

  async function removeSection(sectionId) {
    const ok = await confirm({
      title: t('common.confirm'),
      message: t('editor.removeConfirm'),
      confirmLabel: t('common.confirm'),
      cancelLabel: t('common.cancel'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    setSections((sections) => sections.filter((item) => item.id !== sectionId));
    setView({ kind: 'home' });
  }

  function addSection(type) {
    const created = blankSection(type, t);
    const anchorId = selectedRef.current;
    setSections((sections) => {
      const next = sections.slice();
      next.splice(insertIndex(sections, type, anchorId), 0, created);
      return next;
    });
    setView({ kind: 'section', id: created.id });
    setAddOpen(false);
  }

  function insertSaved(item) {
    const created = { ...item.section, id: 's_' + Math.random().toString(36).slice(2, 10), hidden: false };
    const anchorId = selectedRef.current;
    setSections((sections) => {
      const next = sections.slice();
      next.splice(insertIndex(sections, created.type, anchorId), 0, created);
      return next;
    });
    setView({ kind: 'section', id: created.id });
    setAddOpen(false);
  }

  async function deleteSaved(item) {
    const ok = await confirm({
      title: t('common.confirm'),
      message: (item.kind === 'shared' ? t('shared.deleteConfirm') : t('library.deleteConfirm')).replace('{name}', item.name),
      confirmLabel: t('common.confirm'),
      cancelLabel: t('common.cancel'),
      danger: true,
    });
    if (ok) {
      api('library/' + item.id, { method: 'DELETE' }).then((data) => setLibrary(data.items || [])).catch(() => {});
    }
  }

  // A save asked for while another runs (Publish during an autosave): done right after it.
  function runQueued() {
    const queued = queuedRef.current;
    queuedRef.current = null;
    if (queued !== null) {
      window.setTimeout(() => actionsRef.current.saveAs(queued || undefined), 0);
    }
  }

  function save(nextStatus) {
    const current = pageRef.current;
    if (!current) {
      return;
    }
    if (saving) {
      // Publishing wins over a plain save that was already waiting.
      queuedRef.current = nextStatus || queuedRef.current || '';
      return;
    }
    const target = nextStatus || current.status;
    const goingLive = target === 'publish' && liveStatus !== 'publish';
    const body = { ...current, status: target };
    setSaving(target === 'publish' && liveStatus !== 'publish' ? 'publish' : 'save');
    setError('');
    api('pages/' + current.id, { method: 'PUT', body }).then((data) => {
      const latest = pageRef.current;
      if (JSON.stringify(latest) === JSON.stringify(current)) {
        setPage(data);
        setSaved(JSON.stringify(data));
      } else {
        const merged = { ...latest, status: data.status, link: data.link, slug: data.slug };
        setPage(merged);
        setSaved(JSON.stringify({ ...current, status: data.status, link: data.link, slug: data.slug }));
      }
      setLiveStatus(data.status);
      if (goingLive && data.status === 'publish') {
        setWentLive(data.link || '');
      }
      setSaving('');
      setJustSaved(true);
      window.setTimeout(() => setJustSaved(false), 2500);
      runQueued();
    }).catch((err) => {
      setError(err.message);
      setSaving('');
      queuedRef.current = null;
    });
  }

  function checkPage(publishing) {
    if (checkingRef.current || !pageRef.current) {
      return;
    }
    checkingRef.current = true;
    api('pages/check', { method: 'POST', body: pageRef.current }).then((data) => {
      const issues = data.issues || [];
      if (publishing && !issues.length) {
        save('publish');
      } else {
        setCheckup({ issues, publishing });
      }
    }).catch((err) => {
      // The check is a help, not a gate: if it cannot run, publishing goes on.
      if (publishing) {
        save('publish');
      } else {
        setError(err.message);
      }
    }).then(() => { checkingRef.current = false; });
  }

  // The button beside a finding goes to where it is fixed.
  function fixIssue(issue) {
    setCheckup(null);
    if (issue.screen) {
      leave(issue.screen);
    } else if (issue.sectionId) {
      setView({ kind: 'section', id: issue.sectionId });
    } else if (issue.tab) {
      openSettings(issue.tab);
    }
  }

  async function leave(path) {
    if (dirty) {
      const ok = await confirm({
        title: t('common.confirm'),
        message: t('editor.leaveConfirm'),
        confirmLabel: t('common.confirm'),
        cancelLabel: t('common.cancel'),
        danger: true,
      });
      if (!ok) {
        return;
      }
    }
    setSaved(JSON.stringify(pageRef.current));
    go(path);
  }

  async function removePage() {
    const ok = await confirm({
      title: t('common.confirm'),
      message: t('pages.deleteConfirm'),
      confirmLabel: t('common.confirm'),
      cancelLabel: t('common.cancel'),
      danger: true,
    });
    if (!ok) {
      return;
    }
    api('pages/' + page.id, { method: 'DELETE' }).then(() => {
      setSaved(JSON.stringify(pageRef.current));
      go('pages');
    }).catch((err) => setError(err.message));
  }

  actionsRef.current = {
    save: () => save(),
    saveAs: (status) => save(status),
    undo,
    redo,
    pick: (sectionId) => setView({ kind: 'section', id: sectionId, from: 'preview' }),
    place: () => placeToolbar(selectedRef.current),
  };

  const scale = previewScale(device, fit);
  const deviceClass = device === 'tablet' ? 'is-tablet' : (device === 'desktop' ? 'is-desktop' : 'is-phone');

  const section = page && selectedId ? page.sections.find((item) => item.id === selectedId) : null;
  let stateText = t('editor.allSaved');
  if (saving) stateText = t('editor.saving');
  else if (dirty) stateText = t('editor.unsaved');
  else if (justSaved) stateText = t('editor.saved');

  return (
    <AsyncView status={status} error={error} t={t} onRetry={load}>
      {page ? (
        <div className={`bpr-editor-shell bpr-ed${fullscreen ? ' is-full' : ''}`}>
          <EditorTopBar
            t={t}
            page={page}
            liveStatus={liveStatus}
            dirty={dirty}
            saving={saving}
            stateText={stateText}
            canUndo={history.length > 0}
            canRedo={redoStack.length > 0}
            device={device}
            fullscreen={fullscreen}
            onLeave={leave}
            onTitleChange={(title) => patch({ title })}
            onEditLink={() => {
              openSettings('more');
              setLinkFocus((count) => count + 1);
            }}
            onUndo={undo}
            onRedo={redo}
            onToggleFullscreen={() => setFullscreen((value) => !value)}
            onDevice={setDevice}
            onSave={(status) => (status === 'publish' ? checkPage(true) : save(status))}
            onCheck={() => checkPage(false)}
            onSaveDraft={() => save('draft')}
            onUnpublish={() => save('draft')}
            onHistory={() => setHistoryOpen(true)}
          />
          {wentLive ? <PageIsLive t={t} link={wentLive} onClose={() => setWentLive('')} /> : null}
          {checkup ? (
            <PageCheck
              t={t}
              checkup={checkup}
              onClose={() => setCheckup(null)}
              onFix={fixIssue}
              onPublish={() => { setCheckup(null); save('publish'); }}
            />
          ) : null}
          {historyOpen ? (
            <VersionHistory
              t={t}
              pageId={page.id}
              dirty={dirty}
              live={liveStatus === 'publish'}
              onClose={() => setHistoryOpen(false)}
              onRestored={(data) => {
                setPage(data);
                setSaved(JSON.stringify(data));
                setLiveStatus(data.status);
                setHistory([]);
                setRedoStack([]);
                setView({ kind: 'home' });
              }}
            />
          ) : null}
          {error ? <div className="bpr-banner bpr-ed-error" role="alert">{error}</div> : null}
          <div className="bpr-editor-cols bpr-ed-body">
            <aside className="bpr-editor-pane bpr-ed-side">
              {view.kind === 'home' ? (
                <EditorSectionList
                  t={t}
                  page={page}
                  selectedId={selectedId}
                  onOpen={(sectionId) => setView({ kind: 'section', id: sectionId })}
                  onToggle={toggleHidden}
                  onDuplicate={duplicateSection}
                  onRemove={removeSection}
                  onRename={renameSection}
                  onReorder={reorder}
                  onAdd={() => setAddOpen(true)}
                  onOpenSettings={() => openSettings(settingsTab)}
                />
              ) : (
                <EditorInspector
                  t={t}
                  view={view}
                  section={section}
                  page={page}
                  settings={settings}
                  settingsTab={settingsTab}
                  linkFocus={linkFocus}
                  onSettingsTab={setSettingsTab}
                  onBack={() => setView({ kind: 'home' })}
                  onPatch={patch}
                  onTranslation={setTranslation}
                  onPatchSection={patchSection}
                  onPatchStyle={patchSectionStyle}
                  onRename={renameSection}
                  onPatchMeta={patchSectionMeta}
                  onOpenSettings={openSettings}
                  onToggleHidden={toggleHidden}
                  onRemoveSection={removeSection}
                  onDuplicateSection={duplicateSection}
                  onLibraryChange={setLibrary}
                  library={library}
                  onReplaceSection={replaceSection}
                  onRemovePage={removePage}
                  onLeave={leave}
                />
              )}
            </aside>
            <section className="bpr-editor-preview bpr-ed-stage" aria-label={t('editor.preview')}>
              <div className="bpr-ed-stage-bar">
                <span className="bpr-muted">{t('editor.previewHint')}</span>
                {previewBusy ? <span className="bpr-ed-busy">{t('editor.previewUpdating')}</span> : null}
              </div>
              <div ref={fitRef} className={`bpr-device-fit${scale < 1 ? ' is-scaled' : ''}`}>
              <div
                ref={deviceRef}
                className={`bpr-editor-frame bpr-device ${deviceClass}`}
                style={scale < 1
                  ? {
                    width: VIRTUAL_WIDTH[device],
                    maxWidth: 'none',
                    height: fit.h / scale,
                    transform: `translateX(-50%) scale(${scale})`,
                  }
                  : undefined}
              >
                {device === 'desktop' ? (
                  <div className="bpr-device-bar" aria-hidden="true">
                    <i /><i /><i />
                    <span>{readableUrl(page.link || (window.location.origin + '/offer/' + page.slug + '/'))}</span>
                  </div>
                ) : null}
                {previewError ? (
                  <div className="bpr-banner">{t('editor.previewFailed')}</div>
                ) : (
                  <iframe ref={frameRef} className="bpr-editor-iframe" title={t('editor.preview')} srcDoc={html} onLoad={onFrameLoad} />
                )}
              </div>
                {toolbar && section ? (
                  <div className={`bpr-canvas-bar${toolbar.flip ? ' is-flip' : ''}`} style={{ top: toolbar.top, left: toolbar.left }}>
                    <button type="button" className="bpr-btn-ghost" onClick={() => {
                      const index = page.sections.findIndex((item) => item.id === section.id);
                      reorder(index, index - 1);
                    }}>{t('editor.up')}</button>
                    <button type="button" className="bpr-btn-ghost" onClick={() => {
                      const index = page.sections.findIndex((item) => item.id === section.id);
                      reorder(index, index + 1);
                    }}>{t('editor.down')}</button>
                    <button type="button" className="bpr-btn-ghost" onClick={() => toggleHidden(section.id)}>
                      {section.hidden ? t('editor.showSection') : t('editor.hideSection')}
                    </button>
                    <button type="button" className="bpr-btn-ghost" onClick={() => setView({ kind: 'section', id: section.id })}>
                      {t('editor.section')}
                    </button>
                  </div>
                ) : null}
              </div>
            </section>
          </div>
          <Modal open={addOpen} onClose={() => setAddOpen(false)} title={t('editor.addTitle')} size="lg">
            <p className="bpr-muted">
              {section && section.type !== 'order_form'
                ? `${t('editor.addAfter')} ${t('section.' + section.type)}`
                : t('editor.addHelp')}
            </p>
            {library.some((item) => item.kind === 'shared') ? (
              <div className="bpr-type-group">
                <h3 className="bpr-type-group-title">{t('shared.group')}</h3>
                <ul className="bpr-library-list">
                  {library.filter((item) => item.kind === 'shared').map((item) => (
                    <li key={item.id}>
                      <button type="button" className="bpr-library-item" onClick={() => insertShared(item)}>
                        <span className="bpr-type-icon"><Icon name="link" size={16} /></span>
                        <strong>{item.name}</strong>
                        <small>{t('section.' + item.type)}</small>
                      </button>
                      <IconButton icon="trash" label={t('shared.delete')} danger onClick={() => deleteSaved(item)} />
                    </li>
                  ))}
                </ul>
              </div>
            ) : null}
            {library.some((item) => item.kind === 'section') ? (
              <div className="bpr-type-group">
                <h3 className="bpr-type-group-title">{t('library.mySections')}</h3>
                <ul className="bpr-library-list">
                  {library.filter((item) => item.kind === 'section').map((item) => {
                    const taken = SINGLE_TYPES.includes(item.type) && page.sections.some((row) => row.type === item.type);
                    return (
                      <li key={item.id}>
                        <button type="button" className="bpr-library-item" disabled={taken} onClick={() => insertSaved(item)}>
                          <span className="bpr-type-icon"><Icon name={SECTION_ICONS[item.type] || 'layout'} size={16} /></span>
                          <strong>{item.name}</strong>
                          <small>{taken ? t('editor.alreadyAdded') : t('section.' + item.type)}</small>
                        </button>
                        <IconButton icon="trash" label={t('library.delete')} danger onClick={() => deleteSaved(item)} />
                      </li>
                    );
                  })}
                </ul>
              </div>
            ) : null}
            {TYPE_GROUPS.map((group) => (
              <div key={group.key} className="bpr-type-group">
                <h3 className="bpr-type-group-title">{t('editor.group.' + group.key)}</h3>
                <div className="bpr-type-grid">
                  {group.types.map((type) => {
                    const taken = SINGLE_TYPES.includes(type) && page.sections.some((item) => item.type === type);
                    return (
                      <button key={type} type="button" className="bpr-type" disabled={taken} onClick={() => addSection(type)}>
                        <SectionThumb type={type} />
                        <span className="bpr-type-title">
                          <span className="bpr-type-icon"><Icon name={SECTION_ICONS[type]} size={16} /></span>
                          <strong>{t('section.' + type)}</strong>
                        </span>
                        <small>{taken ? t('editor.alreadyAdded') : t('sectionHelp.' + type)}</small>
                      </button>
                    );
                  })}
                </div>
              </div>
            ))}
          </Modal>
        </div>
      ) : null}
    </AsyncView>
  );
}

function EditorInspector({
  t,
  view,
  section,
  page,
  settings,
  settingsTab,
  linkFocus,
  onSettingsTab,
  onBack,
  onPatch,
  onTranslation,
  onPatchSection,
  onPatchStyle,
  onRename,
  onPatchMeta,
  onOpenSettings,
  onToggleHidden,
  onRemoveSection,
  onDuplicateSection,
  onRemovePage,
  onLeave,
  onLibraryChange,
  library,
  onReplaceSection,
}) {
  const [formOpen, setFormOpen] = useState(false);
  const formModal = (
    <Modal
      open={formOpen}
      onClose={() => setFormOpen(false)}
      size="lg"
      title={t('checkout.popupTitle')}
      closeLabel={t('common.close')}
      footer={(
        <div className="bpr-ui-confirm-actions">
          <Button onClick={() => setFormOpen(false)}>{t('checkout.popupDone')}</Button>
        </div>
      )}
    >
      <p className="bpr-muted">{t('checkout.popupHelp')}</p>
      <CheckoutFields
        t={t}
        checkout={page.checkout}
        settings={settings}
        onChange={(checkout) => onPatch({ checkout })}
        onSetup={() => { setFormOpen(false); onLeave('payments'); }}
      />
    </Modal>
  );
  // Choosing the order form tab in page settings opens the same popup.
  const onCheckoutTab = view.kind === 'settings' && settingsTab === 'checkout';
  useEffect(() => {
    if (onCheckoutTab) setFormOpen(true);
  }, [onCheckoutTab]);
  if (view.kind === 'section' && section) {
    return (
      <div className="bpr-panel-view">
        <div className="bpr-panel-head">
          <button type="button" className="bpr-link-back" onClick={onBack}>
            <Icon name="back" size={16} /> {t('editor.sections')}
          </button>
          <h2>
            <span className="bpr-head-icon"><Icon name={SECTION_ICONS[section.type]} /></span>
            {section.name || t('section.' + section.type)}
          </h2>
          <p className="bpr-muted">{t('sectionHelp.' + section.type)}</p>
        </div>
        <div className="bpr-panel-body">
          <TextField
            label={t('prop.sectionName')}
            help={t('prop.sectionNameHelp')}
            value={section.name}
            maxLength={60}
            placeholder={t('section.' + section.type)}
            onChange={(name) => onRename(section.id, name)}
          />
          {section.hidden ? (
            <p className="bpr-note"><Icon name="eyeOff" size={16} /> {t('editor.hiddenNote')}</p>
          ) : null}
          {section.type === 'shared' ? (
            <SharedBlockFields
              key={section.id}
              t={t}
              section={section}
              page={page}
              library={library || []}
              onOpen={onOpenSettings}
              onLibraryChange={onLibraryChange}
              onRefresh={() => onPatchSection(section.id, { v: Date.now() })}
              onDetach={(copy) => onReplaceSection(section.id, { ...copy, id: section.id, hidden: section.hidden })}
            />
          ) : (
            <>
              <SectionFields
                key={section.id}
                t={t}
                section={section}
                onChange={(props) => onPatchSection(section.id, props)}
                onOpen={onOpenSettings}
                onEditForm={() => setFormOpen(true)}
                offer={page.offer}
              />
              <StyleFields key={section.id} t={t} section={section} onChange={(style) => onPatchStyle(section.id, style)} />
              <SaveToLibrary
                key={'save-' + section.id}
                t={t}
                label={t('library.saveSection')}
                help={t('library.saveSectionHelp')}
                defaultName={t('section.' + section.type)}
                onSave={(name) => api('library', { method: 'POST', body: { kind: 'section', name, section } }).then((data) => onLibraryChange && onLibraryChange(data.items || []))}
              />
              {section.type !== 'order_form' ? (
                <SaveToLibrary
                  key={'share-' + section.id}
                  t={t}
                  label={t('shared.make')}
                  help={t('shared.makeHelp')}
                  defaultName={t('section.' + section.type)}
                  onSave={(name) => api('library', { method: 'POST', body: { kind: 'shared', name, section } }).then((data) => {
                    if (onLibraryChange) onLibraryChange(data.items || []);
                    onReplaceSection(section.id, { id: section.id, type: 'shared', hidden: section.hidden, props: { ref: data.id, name }, style: {} });
                  })}
                />
              ) : null}
            </>
          )}
          <More key={'meta-' + section.id} title={t('prop.idClass')} open={Boolean(section.anchor || section.className)}>
            {section.type === 'order_form' ? null : (
              <TextField
                label={t('prop.anchor')}
                help={t('prop.anchorHelp')}
                value={section.anchor}
                maxLength={60}
                placeholder="offer"
                onChange={(value) => onPatchMeta(section.id, { anchor: value.replace(/[^A-Za-z0-9_-]/g, '') })}
              />
            )}
            <TextField
              label={t('prop.className')}
              help={t('prop.classNameHelp')}
              value={section.className}
              maxLength={300}
              placeholder="my-box dark"
              onChange={(className) => onPatchMeta(section.id, { className })}
            />
          </More>
          <div className="bpr-panel-foot">
            <button type="button" className="bpr-btn-ghost bpr-btn-icon" onClick={() => onToggleHidden(section.id)}>
              <Icon name={section.hidden ? 'eye' : 'eyeOff'} size={16} /> {section.hidden ? t('editor.showSection') : t('editor.hideSection')}
            </button>
            {SINGLE_TYPES.includes(section.type) ? null : (
              <button type="button" className="bpr-btn-ghost bpr-btn-icon" onClick={() => onDuplicateSection(section.id)}>
                <Icon name="copy" size={16} /> {t('editor.duplicateSection')}
              </button>
            )}
            <button type="button" className="bpr-btn-danger bpr-btn-icon" onClick={() => onRemoveSection(section.id)}>
              <Icon name="trash" size={16} /> {t('editor.deleteSection')}
            </button>
          </div>
        </div>
        {section.type === 'order_form' ? formModal : null}
      </div>
    );
  }

  if (view.kind === 'section' && !section) {
    return (
      <div className="bpr-panel-view">
        <p className="bpr-muted">{t('editor.missingSection')}</p>
      </div>
    );
  }

  const settingsTabs = [
    {
      value: 'offer',
      label: t('editor.offerTitle'),
      content: (
        <>
          <p className="bpr-muted">{t('offer.helpIntro')}</p>
          <OfferFields
            t={t}
            pageId={page.id}
            offer={page.offer}
            onChange={(offer) => onPatch({ offer })}
            afterProduct={<WcSuggestions t={t} page={page} onPatchSection={onPatchSection} />}
          />
        </>
      ),
    },
    {
      value: 'delivery',
      label: t('editor.deliveryTitle'),
      content: <DeliveryFields t={t} offer={page.offer} onChange={(offer) => onPatch({ offer })} />,
    },
    {
      value: 'checkout',
      label: t('editor.checkoutTitle'),
      content: (
        <div className="bpr-form-stack">
          <p className="bpr-muted">{t('checkout.popupHelp')}</p>
          <button type="button" className="bpr-jump" onClick={() => setFormOpen(true)}>
            <Icon name="card" size={16} /> <span>{t('help.orderForm')}</span> <Icon name="next" size={16} />
          </button>
        </div>
      ),
    },
    {
      value: 'more',
      label: t('editor.moreTitle'),
      content: (
        <div className="bpr-form-stack">
          <More title={t('editor.colorsTitle')}>
            <p className="bpr-muted">{t('editor.colorsHelp')}</p>
            <ColorFields t={t} tokens={page.tokens} onChange={(tokens) => onPatch({ tokens })} />
          </More>
          <More title={t('editor.pageTitle')} focus={linkFocus}>
          <PageMetaFields t={t} page={page} focus={linkFocus} onChange={onPatch} onDelete={onRemovePage} />
          <TranslationFields t={t} page={page} onLinked={onTranslation} onOpen={(id) => onLeave('pages/' + id)} />
          <SaveToLibrary
            t={t}
            label={t('library.savePage')}
            help={t('library.savePageHelp')}
            defaultName={page.title}
            onSave={(name) => api('library', { method: 'POST', body: { kind: 'page', name, pageId: page.id, page: { language: page.language, sections: page.sections, checkout: page.checkout, offer: page.offer, tokens: page.tokens } } }).then((data) => onLibraryChange && onLibraryChange(data.items || []))}
          />
          </More>
          <More title={t('code.title')} open={Boolean(page.code && (page.code.css || page.code.js))}>
            <p className="bpr-muted">{t('code.pageHelp')}</p>
            <CodeBox t={t} kind="css" value={page.code && page.code.css} onChange={(css) => onPatch({ code: { ...(page.code || {}), css } })} />
            <CodeBox t={t} kind="js" value={page.code && page.code.js} onChange={(js) => onPatch({ code: { ...(page.code || {}), js } })} />
          </More>
          <More title={t('editor.seoTab')}>
            <PageSeoFields t={t} page={page} onChange={onPatch} />
          </More>
          <More title={t('ab.title')} open={page.ab && page.ab.enabled}>
            <PageAbFields t={t} page={page} onChange={onPatch} />
          </More>
        </div>
      ),
    },
  ];

  return (
    <div className="bpr-panel-view bpr-editor-inspector">
      <div className="bpr-panel-head">
        <button type="button" className="bpr-link-back" onClick={onBack}>
          <Icon name="back" size={16} /> {t('editor.sections')}
        </button>
        <h2>{t('editor.pageSettings')}</h2>
        <p className="bpr-muted">{t('editor.settingsHelp')}</p>
      </div>
      <Tabs tabs={settingsTabs} value={settingsTab} onChange={onSettingsTab} />
      {formModal}
    </div>
  );
}

const TRUST_KEYS = ['cod', 'ret', 'delivery', 'genuine', 'secure', 'support'];

/** Tick the badges to show; type your own words to replace the ready-made line. */
function TrustFields({ t, badges, onChange }) {
  const byKey = {};
  badges.forEach((badge) => { byKey[badge.key] = badge; });
  function set(key, patch, on) {
    const next = TRUST_KEYS
      .filter((k) => (k === key ? on : Boolean(byKey[k])))
      .map((k) => (k === key ? { key: k, text: (byKey[k] && byKey[k].text) || '', ...patch } : byKey[k]));
    onChange(next);
  }
  return (
    <div className="bpr-assure-fields">
      <p className="bpr-help">{t('trust.help')}</p>
      {TRUST_KEYS.map((key) => {
        const badge = byKey[key];
        return (
          <div key={key} className={'bpr-assure-row' + (badge ? ' is-on' : '')}>
            <Switch checked={Boolean(badge)} label={t('trust.' + key)} onChange={(on) => set(key, {}, on)} />
            {badge ? (
              <input
                type="text"
                value={badge.text || ''}
                maxLength={40}
                placeholder={t('trust.own')}
                aria-label={t('trust.' + key) + ': ' + t('trust.own')}
                onChange={(event) => set(key, { text: event.target.value }, true)}
              />
            ) : null}
          </div>
        );
      })}
    </div>
  );
}

function Field({ label, help, children }) {
  return (
    <div className="bpr-ed-field">
      <label>
        <span className="bpr-ed-label">{label}</span>
        {children}
      </label>
      {help ? <p className="bpr-help">{help}</p> : null}
    </div>
  );
}

function TextField({ label, help, value, onChange, multiline, maxLength = 120, placeholder }) {
  return (
    <Field label={label} help={help}>
      {multiline ? (
        <textarea rows="3" value={value || ''} maxLength={maxLength} placeholder={placeholder} onChange={(event) => onChange(event.target.value)} />
      ) : (
        <input type="text" value={value || ''} maxLength={maxLength} placeholder={placeholder} onChange={(event) => onChange(event.target.value)} />
      )}
    </Field>
  );
}

function MoneyField({ label, help, value, onChange }) {
  return (
    <Field label={label} help={help}>
      <span className="bpr-money">
        <span aria-hidden="true">৳</span>
        <input type="number" min="0" step="1" inputMode="decimal" value={value} onChange={(event) => onChange(event.target.value === '' ? 0 : Math.max(0, Number(event.target.value)))} />
      </span>
    </Field>
  );
}

function ImageField({ t, label, help, value, onChange }) {
  const [paste, setPaste] = useState(false);
  function pick() {
    if (!chooseImage(onChange)) {
      setPaste(true);
    }
  }
  return (
    <div className="bpr-ed-field">
      <span className="bpr-ed-label">{label}</span>
      {value ? (
        <div className="bpr-image">
          <img src={value} alt="" />
          <div className="bpr-image-tools">
            <button type="button" className="bpr-btn-ghost" onClick={pick}>{t('image.change')}</button>
            <button type="button" className="bpr-btn-danger" onClick={() => onChange('')}>{t('image.remove')}</button>
          </div>
        </div>
      ) : (
        <button type="button" className="bpr-image-empty" onClick={pick}>
          <Icon name="image" size={22} />
          <span>{t('editor.chooseImage')}</span>
        </button>
      )}
      {paste ? (
        <input type="url" className="bpr-image-url" placeholder="https://" value={value || ''} onChange={(event) => onChange(event.target.value)} aria-label={t('image.paste')} />
      ) : (
        <button type="button" className="bpr-text-btn" onClick={() => setPaste(true)}>{t('image.paste')}</button>
      )}
      {help ? <p className="bpr-help">{help}</p> : null}
    </div>
  );
}

function Switch({ checked, onChange, disabled, label }) {
  return (
    <label className={`bpr-switch${disabled ? ' is-disabled' : ''}`}>
      <input type="checkbox" role="switch" checked={Boolean(checked)} disabled={disabled} onChange={(event) => onChange(event.target.checked)} />
      <span className="bpr-switch-track" aria-hidden="true" />
      {label ? <span className="bpr-switch-label">{label}</span> : null}
    </label>
  );
}

function Choice({ label, value, options, onChange }) {
  return (
    <div className="bpr-choice" role="radiogroup" aria-label={label}>
      {options.map(([key, text]) => (
        <button key={key} type="button" role="radio" aria-checked={value === key} className={value === key ? 'is-active' : ''} onClick={() => onChange(key)}>{text}</button>
      ))}
    </div>
  );
}

/** Layout variants per section type (first = default). Mirrors Sanitizer::LAYOUTS. */
const STYLE_LAYOUTS = {
  hero: ['split', 'center', 'overlay'],
  benefits: ['cards', 'list', 'numbers'],
  reviews: ['slider', 'grid'],
  product: ['side', 'reverse', 'stacked'],
  gallery: ['slider', 'grid'],
};
const STYLE_BACKGROUNDS = ['none', 'soft', 'warm', 'dark', 'brand', 'gradient'];
const STYLE_SPACINGS = ['none', 'compact', 'normal', 'roomy'];
const STYLE_SHOWS = ['all', 'mobile', 'desktop'];
const STYLE_WHENS = ['always', 'sale', 'not_sale', 'in_stock', 'sold_out', 'dates'];
const STYLE_SIZES = ['sm', 'md', 'lg', 'xl'];
const STYLE_WIDTHS = ['narrow', 'normal', 'wide', 'full'];
const STYLE_ALIGNS = ['default', 'left', 'center', 'right'];
const BOX_SIDES = [['t', 'top'], ['r', 'right'], ['b', 'bottom'], ['l', 'left']];
const BOX_KEYS = ['pt', 'pr', 'pb', 'pl', 'mt', 'mr', 'mb', 'ml'];
const STYLE_SIZE_SCALE = { sm: 0.88, md: 1, lg: 1.15, xl: 1.3 };
const STYLE_RATIOS = ['auto', 'square', '4-3', '16-9', '3-4'];
const STYLE_FITS = ['cover', 'contain'];
const STYLE_ROUNDS = ['none', 'md', 'lg', 'full'];
const STYLE_IMAGE_TYPES = ['hero', 'product', 'gallery'];

/** Approximate heading size in px at phone and desktop widths, for the size hint. */
function headingRange(type, size) {
  const scale = STYLE_SIZE_SCALE[size] || 1;
  const [low, high] = type === 'hero' ? [28, 52] : [22, 32];
  return Math.round(low * scale) + '–' + Math.round(high * scale) + 'px';
}

/** Look & feel: layout variant, background band and spacing for one section. */
/**
 * Other language: link this page to the same page in Bangla or English. Both
 * pages then show a language switch. "Make the copy" creates the other page.
 */
function TranslationFields({ t, page, onLinked, onOpen }) {
  const confirm = useConfirm();
  const other = page.translation || null;
  const otherLang = page.language === 'bn' ? 'en' : 'bn';
  const [pages, setPages] = useState(null);
  const [pick, setPick] = useState('');
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');

  useEffect(() => {
    if (other) {
      return;
    }
    api('pages?per_page=100').then((data) => setPages((data.pages || []).filter((row) => row.id !== page.id && row.language === otherLang))).catch(() => setPages([]));
  }, [page.id, other ? other.id : 0, otherLang]);

  function run(request) {
    setBusy(true);
    setMessage('');
    return request
      .catch((err) => {
        setMessage(err.message || t('common.error'));
        return null;
      })
      .then((data) => {
        setBusy(false);
        return data;
      });
  }

  async function makeCopy() {
    const ok = await confirm({
      title: t('translation.copy.' + otherLang),
      message: t('translation.copyConfirm'),
      confirmLabel: t('translation.copy.' + otherLang),
      cancelLabel: t('common.cancel'),
    });
    if (!ok) {
      return;
    }
    const data = await run(api('pages/' + page.id + '/translation/copy', { method: 'POST' }));
    if (data) {
      onLinked(data.translation);
      setMessage(t('translation.copied'));
    }
  }

  async function link(id) {
    const data = await run(api('pages/' + page.id + '/translation', { method: 'POST', body: { pageId: id } }));
    if (data) {
      onLinked(data.translation);
    }
  }

  return (
    <div className="bpr-translation">
      <h3 className="bpr-group-title">{t('translation.title')}</h3>
      <p className="bpr-help">{t('translation.help')}</p>
      {other ? (
        <div className="bpr-translation-linked">
          <p>
            <strong>{t('translation.lang.' + other.language)}:</strong> {other.title}
            {other.status !== 'publish' ? <span className="bpr-muted"> ({t('translation.draft')})</span> : null}
          </p>
          <div className="bpr-library-actions">
            <button type="button" className="bpr-btn-ghost" onClick={() => onOpen(other.id)}>{t('translation.open')}</button>
            <button type="button" className="bpr-btn-ghost" disabled={busy} onClick={() => link(0)}>{t('translation.unlink')}</button>
          </div>
        </div>
      ) : (
        <>
          <button type="button" className="bpr-btn" disabled={busy} onClick={makeCopy}>{t('translation.copy.' + otherLang)}</button>
          {pages && pages.length ? (
            <div className="bpr-translation-pick">
              <label className="bpr-field">
                <span>{t('translation.pick.' + otherLang)}</span>
                <select value={pick} onChange={(event) => setPick(event.target.value)}>
                  <option value="">—</option>
                  {pages.map((row) => <option key={row.id} value={row.id}>{row.title}</option>)}
                </select>
              </label>
              <button type="button" className="bpr-btn-ghost" disabled={busy || !pick} onClick={() => link(Number(pick))}>{t('translation.link')}</button>
            </div>
          ) : null}
        </>
      )}
      {message ? <p className="bpr-muted" role="status">{message}</p> : null}
    </div>
  );
}

/** The page just went live: its address, to copy or open. */
function PageIsLive({ t, link, onClose }) {
  const [copied, setCopied] = useState(false);
  return (
    <Modal
      open
      onClose={onClose}
      title={t('live.title')}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>{t('check.close')}</Button>
          <a className="bpr-ui-btn is-secondary is-md bpr-live-open" href={link} target="_blank" rel="noreferrer">{t('live.open')}</a>
          <Button onClick={() => copyPageLink(link).then(() => setCopied(true)).catch(() => {})}>{copied ? t('live.copied') : t('live.copy')}</Button>
        </>
      }
    >
      <p>{t('live.help')}</p>
      <input type="text" className="bpr-live-link" readOnly value={link} aria-label={t('live.address')} onFocus={(event) => event.target.select()} />
    </Modal>
  );
}

/**
 * What to look at before the page goes live, each with a button to fix it.
 * An error (buyers could not order) holds publishing back.
 */
function PageCheck({ t, checkup, onClose, onFix, onPublish }) {
  const { issues, publishing } = checkup;
  const blocked = issues.some((issue) => issue.level === 'error');
  const words = (issue) => t('check.' + issue.code)
    .replace('{section}', issue.sectionType ? t('section.' + issue.sectionType) : '')
    .replace('{n}', String(issue.count || ''))
    .replace('{method}', issue.method ? t('check.method.' + issue.method) : '');
  return (
    <Modal
      open
      onClose={onClose}
      title={t(publishing ? 'check.beforePublish' : 'check.open')}
      footer={
        <>
          <Button variant="ghost" onClick={onClose}>{t('check.close')}</Button>
          {publishing && !blocked ? <Button onClick={onPublish}>{t('check.publishAnyway')}</Button> : null}
        </>
      }
    >
      {issues.length === 0 ? <p>{t('check.allGood')}</p> : (
        <>
          <p className="bpr-muted">{t(blocked ? 'check.blocked' : 'check.intro')}</p>
          <ul className="bpr-check-list">
            {issues.map((issue, index) => (
              <li key={index} className={issue.level === 'error' ? 'is-error' : ''}>
                <span className="bpr-check-mark" aria-hidden="true">{issue.level === 'error' ? '✕' : '!'}</span>
                <span>{words(issue)}</span>
                {issue.tab || issue.sectionId || issue.screen ? (
                  <Button size="sm" variant="secondary" onClick={() => onFix(issue)}>{t('check.fix')}</Button>
                ) : null}
              </li>
            ))}
          </ul>
        </>
      )}
    </Modal>
  );
}

/**
 * Version history: earlier states of the page, newest first, each with a Restore button.
 */
function VersionHistory({ t, pageId, dirty, live, onClose, onRestored }) {
  const confirm = useConfirm();
  const [rows, setRows] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(0);
  useEffect(() => {
    api('pages/' + pageId + '/versions').then((data) => setRows(data.versions || [])).catch((err) => setError(err.message || t('common.error')));
  }, [pageId]);

  async function restore(row) {
    const ok = await confirm({
      title: t('versions.restore'),
      message: [t('versions.confirm'), live ? t('versions.confirmLive') : '', dirty ? t('versions.confirmDirty') : ''].filter(Boolean).join(' '),
      confirmLabel: t('versions.restore'),
      cancelLabel: t('common.cancel'),
    });
    if (!ok) {
      return;
    }
    setBusy(row.id);
    setError('');
    api('pages/' + pageId + '/versions/' + row.id + '/restore', { method: 'POST' })
      .then((data) => {
        setRows(data.versions || []);
        onRestored(data.page);
        onClose();
      })
      .catch((err) => setError(err.message || t('common.error')))
      .then(() => setBusy(0));
  }

  return (
    <Modal open onClose={onClose} title={t('versions.title')} size="md">
      <p className="bpr-muted">{t('versions.help')}</p>
      {error ? <p className="bpr-banner" role="alert">{error}</p> : null}
      {rows === null && !error ? <p className="bpr-muted">{t('common.loading')}</p> : null}
      {rows && rows.length === 0 ? <p className="bpr-muted">{t('versions.none')}</p> : null}
      {rows && rows.length ? (
        <ul className="bpr-version-list">
          {rows.map((row) => (
            <li key={row.id} className="bpr-version-row">
              <div>
                <strong>{new Date(row.time).toLocaleString()}</strong>
                <small>
                  {t('versions.reason.' + row.reason)}
                  {row.user ? ' · ' + row.user : ''}
                  {' · ' + t('versions.sections').replace('{n}', String(row.sections))}
                </small>
              </div>
              <button type="button" className="bpr-btn-ghost" disabled={busy !== 0} onClick={() => restore(row)}>
                {busy === row.id ? t('common.loading') : t('versions.restore')}
              </button>
            </li>
          ))}
        </ul>
      ) : null}
    </Modal>
  );
}

/**
 * Table: column headings and rows of short text. The first column reads as the row's name.
 */
function TableFields({ t, props, onChange }) {
  const headers = Array.isArray(props.headers) && props.headers.length ? props.headers : [''];
  const rows = Array.isArray(props.rows) ? props.rows : [];
  const width = headers.length;
  const setHeader = (i, value) => onChange({ headers: headers.map((h, j) => (j === i ? value : h)) });
  const setCell = (r, c, value) => onChange({ rows: rows.map((row, i) => (i === r ? headers.map((_, j) => (j === c ? value : row[j] || '')) : row)) });
  return (
    <div className="bpr-table-edit">
      <TextField label={t('prop.title')} value={props.title} onChange={(title) => onChange({ title })} />
      <div className="bpr-table-grid" style={{ gridTemplateColumns: 'repeat(' + width + ', minmax(70px, 1fr)) 32px' }}>
        {headers.map((header, i) => (
          <input key={'h' + i} className="bpr-table-head" aria-label={t('table.heading').replace('{n}', String(i + 1))} value={header} maxLength={60} onChange={(event) => setHeader(i, event.target.value)} />
        ))}
        <span />
        {rows.map((row, r) => (
          <div key={'r' + r} className="bpr-table-row-edit" style={{ display: 'contents' }}>
            {headers.map((_, c) => (
              <input key={c} aria-label={t('table.cell').replace('{row}', String(r + 1)).replace('{col}', String(c + 1))} value={row[c] || ''} maxLength={80} onChange={(event) => setCell(r, c, event.target.value)} />
            ))}
            <IconButton icon="trash" label={t('table.removeRow')} onClick={() => onChange({ rows: rows.filter((__, i) => i !== r) })} />
          </div>
        ))}
      </div>
      <div className="bpr-library-actions">
        {rows.length < 20 ? <button type="button" className="bpr-btn-ghost" onClick={() => onChange({ rows: rows.concat([headers.map(() => '')]) })}>{t('table.addRow')}</button> : null}
        {width < 6 ? <button type="button" className="bpr-btn-ghost" onClick={() => onChange({ headers: headers.concat(''), rows: rows.map((row) => row.concat('')) })}>{t('table.addColumn')}</button> : null}
        {width > 1 ? <button type="button" className="bpr-btn-ghost" onClick={() => onChange({ headers: headers.slice(0, -1), rows: rows.map((row) => row.slice(0, width - 1)) })}>{t('table.removeColumn')}</button> : null}
      </div>
      <TextField label={t('table.note')} value={props.note} multiline maxLength={300} onChange={(note) => onChange({ note })} />
    </div>
  );
}

/**
 * Formatted text: bold, italic, lists, links and a small heading. The page keeps
 * only these (the server removes anything else).
 */
/** Column layouts: key, how many columns, and the widths drawn on the picker. */
const COLUMN_LAYOUTS = [
  ['1-1', [1, 1]],
  ['1-1-1', [1, 1, 1]],
  ['1-1-1-1', [1, 1, 1, 1]],
  ['2-1', [2, 1]],
  ['1-2', [1, 2]],
  ['1', [1]],
];
const COLUMN_BLOCK_TYPES = ['heading', 'text', 'image', 'icon', 'badge', 'button', 'video', 'divider', 'spacer', 'html', 'shortcode'];
const COLUMN_BLOCKS = 8;
const COLUMN_ICONS = ['check', 'star', 'heart', 'bolt', 'gift', 'cod', 'ret', 'delivery', 'genuine', 'secure', 'support'];

/** Ready-made column setups: pick one, then change the words and pictures. */
function columnPresets(t) {
  const text = (body) => ({ type: 'text', body: '<p>' + body + '</p>' });
  const benefit = (n, icon) => ({ blocks: [{ type: 'icon', icon, title: t('columns.sample.benefit' + n), text: t('columns.sample.benefitText') }] });
  return [
    ['imageText', { layout: '1-1', card: '', gap: 'normal', align: 'center', mobileReverse: false, columns: [
      { blocks: [{ type: 'image', url: '', alt: '' }] },
      { blocks: [{ type: 'heading', text: t('columns.sample.heading') }, text(t('columns.sampleText')), { type: 'button', label: t('editor.orderNow'), link: '#bpr-order' }] },
    ] }],
    ['benefits', { layout: '1-1-1', card: 'soft', gap: 'normal', align: 'top', mobileReverse: false, columns: [
      benefit(1, 'delivery'), benefit(2, 'secure'), benefit(3, 'genuine'),
    ] }],
    ['textButton', { layout: '2-1', card: 'line', gap: 'normal', align: 'center', mobileReverse: false, columns: [
      { blocks: [{ type: 'heading', text: t('columns.sample.heading') }, text(t('columns.sampleText'))] },
      { blocks: [{ type: 'button', label: t('editor.orderNow'), link: '#bpr-order' }] },
    ] }],
    ['videoText', { layout: '1-1', card: '', gap: 'normal', align: 'center', mobileReverse: false, columns: [
      { blocks: [{ type: 'video', url: '' }] },
      { blocks: [{ type: 'heading', text: t('columns.sample.heading') }, text(t('columns.sampleText'))] },
    ] }],
  ];
}

function blankBlock(type) {
  return {
    text: { type, body: '' },
    image: { type, url: '', alt: '', link: '' },
    badge: { type, text: '', tone: 'brand' },
    spacer: { type, size: 'm' },
    button: { type, label: '', link: '#bpr-order' },
    html: { type, html: '' },
    shortcode: { type, code: '' },
    heading: { type, text: '' },
    icon: { type, icon: 'check', title: '', text: '' },
    video: { type, url: '' },
    divider: { type },
  }[type];
}

/**
 * One row of columns. Each column holds up to six blocks: text, a picture, a
 * button, HTML or a shortcode. On phones the columns stack.
 */
function ColumnsFields({ t, props, onChange }) {
  const layout = COLUMN_LAYOUTS.some(([key]) => key === props.layout) ? props.layout : '1-1';
  const widths = COLUMN_LAYOUTS.find(([key]) => key === layout)[1];
  const all = Array.isArray(props.columns) ? props.columns : [];
  // Columns past the layout are kept until saved, so switching back restores them.
  const columns = widths.map((_, i) => all[i] || { blocks: [] });
  function setColumn(index, blocks) {
    const next = widths.map((_, i) => all[i] || { blocks: [] });
    next[index] = { blocks };
    onChange({ columns: next.concat(all.slice(widths.length)) });
  }
  return (
    <>
      <TextField label={t('columns.title')} value={props.title || ''} onChange={(title) => onChange({ title })} />
      <div className="bpr-ed-field">
        <span className="bpr-ed-label">{t('columns.presets')}</span>
        <div className="bpr-preset-row">
          {columnPresets(t).map(([key, preset]) => (
            <button key={key} type="button" onClick={() => {
              const filled = all.some((column) => (column.blocks || []).some((block) => block.body || block.url || block.html || block.code || block.text || block.title || block.label));
              if (!filled || window.confirm(t('columns.presetConfirm'))) onChange(preset);
            }}>{t('columns.preset.' + key)}</button>
          ))}
        </div>
      </div>
      <div className="bpr-ed-field">
        <span className="bpr-ed-label">{t('columns.layout')}</span>
        <div className="bpr-layout-pick" role="radiogroup" aria-label={t('columns.layout')}>
          {COLUMN_LAYOUTS.map(([key, parts]) => (
            <button key={key} type="button" role="radio" aria-checked={layout === key} aria-label={t('columns.layout.' + key)} title={t('columns.layout.' + key)} className={layout === key ? 'is-active' : ''} onClick={() => onChange({ layout: key })}>
              {parts.map((part, i) => <i key={i} style={{ flexGrow: part }} />)}
            </button>
          ))}
        </div>
      </div>
      <Switch checked={Boolean(props.mobileReverse)} label={t('columns.mobileReverse')} onChange={(mobileReverse) => onChange({ mobileReverse })} />
      <span className="bpr-ed-label">{t('columns.align')}</span>
      <Choice label={t('columns.align')} value={props.align === 'center' ? 'center' : 'top'} onChange={(align) => onChange({ align })} options={[
        ['top', t('columns.alignTop')],
        ['center', t('columns.alignCenter')],
      ]} />
      <span className="bpr-ed-label">{t('columns.gap')}</span>
      <Choice label={t('columns.gap')} value={['small', 'large'].includes(props.gap) ? props.gap : 'normal'} onChange={(gap) => onChange({ gap })} options={[
        ['small', t('columns.gapSmall')],
        ['normal', t('columns.gapNormal')],
        ['large', t('columns.gapLarge')],
      ]} />
      <span className="bpr-ed-label">{t('columns.card')}</span>
      <Choice label={t('columns.card')} value={['line', 'soft', 'shadow'].includes(props.card) ? props.card : 'none'} onChange={(card) => onChange({ card: card === 'none' ? '' : card })} options={[
        ['none', t('columns.cardNone')],
        ['line', t('columns.cardLine')],
        ['soft', t('columns.cardSoft')],
        ['shadow', t('columns.cardShadow')],
      ]} />
      {columns.map((column, ci) => (
        <ColumnBlocks key={ci} t={t} number={ci + 1} blocks={Array.isArray(column.blocks) ? column.blocks : []} onChange={(blocks) => setColumn(ci, blocks)} />
      ))}
    </>
  );
}

function ColumnBlocks({ t, number, blocks, onChange }) {
  const set = (index, partial) => onChange(blocks.map((block, i) => (i === index ? { ...block, ...partial } : block)));
  const move = (index, direction) => {
    const next = blocks.slice();
    next.splice(index + direction, 0, next.splice(index, 1)[0]);
    onChange(next);
  };
  return (
    <div className="bpr-col-edit">
      <h4>{t('columns.column').replace('{n}', String(number))}</h4>
      {blocks.length === 0 ? <p className="bpr-muted">{t('columns.empty')}</p> : null}
      {blocks.map((block, index) => (
        <div className="bpr-block-edit" key={index}>
          <div className="bpr-block-edit-head">
            <strong>{t('columns.block.' + block.type)}</strong>
            <span className="bpr-row-tools">
              <IconButton icon="up" label={t('checkout.moveUp')} disabled={index === 0} onClick={() => move(index, -1)} />
              <IconButton icon="down" label={t('checkout.moveDown')} disabled={index === blocks.length - 1} onClick={() => move(index, 1)} />
              <IconButton icon="trash" label={t('columns.remove')} onClick={() => onChange(blocks.filter((_, i) => i !== index))} />
            </span>
          </div>
          {block.type === 'text' ? <RichTextField t={t} value={block.body || ''} onChange={(body) => set(index, { body })} /> : null}
          {block.type === 'image' ? (
            <>
              <ImageField t={t} label={t('columns.block.image')} value={block.url} onChange={(url) => set(index, { url })} />
              <TextField label={t('columns.alt')} help={t('columns.altHelp')} value={block.alt || ''} maxLength={120} onChange={(alt) => set(index, { alt })} />
              <TextField label={t('columns.imageLink')} help={t('columns.imageLinkHelp')} value={block.link || ''} maxLength={300} onChange={(link) => set(index, { link })} />
            </>
          ) : null}
          {block.type === 'button' ? (
            <>
              <TextField label={t('columns.buttonLabel')} value={block.label || ''} maxLength={40} onChange={(label) => set(index, { label })} />
              <TextField label={t('columns.buttonLink')} help={t('columns.buttonLinkHelp')} value={block.link || '#bpr-order'} maxLength={300} onChange={(link) => set(index, { link })} />
            </>
          ) : null}
          {block.type === 'html' ? (
            <Field label={t('prop.html')} help={t('help.htmlSafe')}>
              <textarea className="bpr-code" rows="6" spellCheck="false" dir="ltr" value={block.html || ''} maxLength={HTML_LIMIT} onChange={(event) => set(index, { html: event.target.value })} />
            </Field>
          ) : null}
          {block.type === 'heading' ? (
            <TextField label={t('columns.block.heading')} value={block.text || ''} maxLength={120} onChange={(text) => set(index, { text })} />
          ) : null}
          {block.type === 'icon' ? (
            <>
              <label className="bpr-field">
                <span>{t('columns.icon')}</span>
                <select value={block.icon || 'check'} onChange={(event) => set(index, { icon: event.target.value })}>
                  {COLUMN_ICONS.map((icon) => <option key={icon} value={icon}>{t('columns.icon.' + icon)}</option>)}
                </select>
              </label>
              <TextField label={t('columns.iconTitle')} value={block.title || ''} maxLength={80} onChange={(title) => set(index, { title })} />
              <TextField label={t('columns.iconText')} value={block.text || ''} maxLength={300} onChange={(text) => set(index, { text })} />
            </>
          ) : null}
          {block.type === 'video' ? (
            <TextField label={t('columns.videoUrl')} help={t('columns.videoHelp')} placeholder="https://www.youtube.com/watch?v=" value={block.url || ''} maxLength={300} onChange={(url) => set(index, { url })} />
          ) : null}
          {block.type === 'badge' ? (
            <>
              <TextField label={t('columns.badgeText')} value={block.text || ''} maxLength={40} onChange={(text) => set(index, { text })} />
              <Choice label={t('columns.badgeTone')} value={block.tone || 'brand'} onChange={(tone) => set(index, { tone })} options={[
                ['brand', t('columns.toneBrand')], ['success', t('columns.toneSuccess')], ['danger', t('columns.toneDanger')],
              ]} />
            </>
          ) : null}
          {block.type === 'spacer' ? (
            <Choice label={t('columns.spacerSize')} value={block.size || 'm'} onChange={(size) => set(index, { size })} options={[
              ['s', t('columns.gapSmall')], ['m', t('columns.gapNormal')], ['l', t('columns.gapLarge')],
            ]} />
          ) : null}
          {block.type === 'divider' ? <p className="bpr-muted">{t('columns.dividerHelp')}</p> : null}
          {block.type === 'shortcode' ? (
            <TextField label={t('columns.shortcode')} help={t('columns.shortcodeHelp')} placeholder={'[contact-form-7 id="12"]'} value={block.code || ''} maxLength={1000} onChange={(code) => set(index, { code })} />
          ) : null}
        </div>
      ))}
      {blocks.length < COLUMN_BLOCKS ? (
        <label className="bpr-field bpr-add-block">
          <span>{t('columns.add')}</span>
          <select value="" onChange={(event) => { if (event.target.value) onChange(blocks.concat(blankBlock(event.target.value))); }}>
            <option value="">{t('columns.addPick')}</option>
            {COLUMN_BLOCK_TYPES.map((type) => <option key={type} value={type}>{t('columns.block.' + type)}</option>)}
          </select>
        </label>
      ) : null}
    </div>
  );
}

function RichTextField({ t, value, onChange }) {
  const ref = useRef(null);
  useEffect(() => {
    if (ref.current && ref.current.innerHTML !== value) {
      ref.current.innerHTML = value;
    }
  }, [value]);
  const run = (command, arg) => {
    if (ref.current) {
      ref.current.focus();
    }
    document.execCommand(command, false, arg);
    if (ref.current) {
      onChange(ref.current.innerHTML);
    }
  };
  const link = () => {
    const url = window.prompt(t('rich.linkPrompt'), 'https://');
    if (url) {
      run('createLink', url);
    }
  };
  return (
    <div className="bpr-ed-field">
      <span className="bpr-ed-label" id="bpr-rich-label">{t('rich.body')}</span>
      <div className="bpr-rich-toolbar" role="toolbar" aria-label={t('rich.body')}>
        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => run('bold')} aria-label={t('rich.bold')}><strong>B</strong></button>
        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => run('italic')} aria-label={t('rich.italic')}><em>I</em></button>
        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => run('insertUnorderedList')} aria-label={t('rich.list')}>• —</button>
        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => run('insertOrderedList')} aria-label={t('rich.numbers')}>1.</button>
        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => run('formatBlock', 'h3')} aria-label={t('rich.heading')}>H</button>
        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={link} aria-label={t('rich.link')}>🔗</button>
      </div>
      <div
        ref={ref}
        className="bpr-rich-input"
        contentEditable
        role="textbox"
        aria-multiline="true"
        aria-label={t('rich.body')}
        suppressContentEditableWarning
        onInput={(event) => onChange(event.currentTarget.innerHTML)}
      />
      <p className="bpr-help">{t('rich.help')}</p>
    </div>
  );
}

/**
 * A shared block on this page: edit the library copy, then save it for every
 * page that shows it. "Make it this page's own" turns it back into a normal section.
 */
function SharedBlockFields({ t, section, page, library, onOpen, onLibraryChange, onRefresh, onDetach }) {
  const item = library.find((row) => row.id === (section.props || {}).ref && row.kind === 'shared');
  const [draft, setDraft] = useState(item ? item.section : null);
  const [message, setMessage] = useState('');
  const [saving, setSaving] = useState(false);
  useEffect(() => {
    setDraft(item ? item.section : null);
  }, [item ? item.id : '']);

  if (!item || !draft) {
    return <p className="bpr-banner" role="alert">{t('shared.missing')}</p>;
  }

  function save() {
    setSaving(true);
    api('library/' + item.id, { method: 'PUT', body: { section: draft } })
      .then((data) => {
        if (onLibraryChange) onLibraryChange(data.items || []);
        setMessage(t('shared.saved').replace('{n}', String(data.pages || 0)));
        onRefresh();
      })
      .catch((err) => setMessage(err.message || t('common.error')))
      .then(() => setSaving(false));
  }

  return (
    <div className="bpr-shared-block">
      <p className="bpr-note"><Icon name="link" size={16} /> {t('shared.note').replace('{name}', item.name)}</p>
      <SectionFields
        t={t}
        section={draft}
        onChange={(props) => setDraft((current) => ({ ...current, props: { ...current.props, ...props } }))}
        onOpen={onOpen}
        offer={page.offer}
      />
      <StyleFields t={t} section={draft} onChange={(style) => setDraft((current) => ({ ...current, style: { ...(current.style || {}), ...style } }))} />
      <div className="bpr-library-actions">
        <button type="button" className="bpr-btn" disabled={saving} onClick={save}>{t('shared.save')}</button>
        <button type="button" className="bpr-btn-ghost" onClick={() => onDetach(draft)}>{t('shared.detach')}</button>
      </div>
      {message ? <p className="bpr-muted" role="status">{message}</p> : null}
    </div>
  );
}

/**
 * "Save to my sections" / "Save as my template": a name, then save.
 */
function SaveToLibrary({ t, label, help, defaultName, onSave }) {
  const [open, setOpen] = useState(false);
  const [name, setName] = useState(defaultName || '');
  const [state, setState] = useState('idle');
  const [message, setMessage] = useState('');
  function submit() {
    setState('saving');
    Promise.resolve(onSave(name.trim()))
      .then(() => { setState('saved'); setOpen(false); setMessage(t('library.saved')); })
      .catch((err) => { setState('idle'); setMessage(err.message || t('common.error')); });
  }
  return (
    <div className="bpr-library-save">
      {open ? (
        <>
          <label className="bpr-field">
            <span>{t('library.name')}</span>
            <input type="text" value={name} maxLength={80} onChange={(event) => setName(event.target.value)} />
          </label>
          <div className="bpr-library-actions">
            <button type="button" className="bpr-btn" disabled={!name.trim() || state === 'saving'} onClick={submit}>{t('library.save')}</button>
            <button type="button" className="bpr-btn-ghost" onClick={() => setOpen(false)}>{t('common.cancel')}</button>
          </div>
        </>
      ) : (
        <button type="button" className="bpr-btn-ghost bpr-btn-icon" onClick={() => { setOpen(true); setMessage(''); setName(defaultName || ''); }}>
          <Icon name="plus" size={16} /> {label}
        </button>
      )}
      {help ? <p className="bpr-help">{help}</p> : null}
      {message ? <p className="bpr-muted" role="status">{message}</p> : null}
    </div>
  );
}

/** Four numbers (top, right, bottom, left) in px for a section's padding or margin; empty keeps the preset. */
function BoxField({ t, label, prefix, style, min, onChange }) {
  return (
    <div className="bpr-ed-field">
      <span className="bpr-ed-label">{label}</span>
      <div className="bpr-box-grid">
        {BOX_SIDES.map(([key, name]) => (
          <label key={key} className="bpr-box-cell">
            <span>{t('look.side.' + name)}</span>
            <input
              type="number"
              min={min}
              max="400"
              step="4"
              placeholder="–"
              value={style[prefix + key] ?? ''}
              onChange={(event) => onChange({ [prefix + key]: event.target.value })}
            />
          </label>
        ))}
      </div>
    </div>
  );
}

/** The last copied section look (background, spacing, width, text size, image style); kept while the editor is open. */
let lookClip = null;

function StyleFields({ t, section, onChange }) {
  if (SINGLE_TYPES.includes(section.type)) {
    return null;
  }
  const style = section.style || {};
  const layouts = STYLE_LAYOUTS[section.type] || [];
  const layout = layouts.includes(style.layout) ? style.layout : layouts[0];
  const bg = STYLE_BACKGROUNDS.includes(style.bg) ? style.bg : 'none';
  const space = STYLE_SPACINGS.includes(style.space) ? style.space : 'normal';
  const size = STYLE_SIZES.includes(style.size) ? style.size : 'md';
  const width = STYLE_WIDTHS.includes(style.width) ? style.width : 'normal';
  const align = ['left', 'center', 'right'].includes(style.align) ? style.align : 'default';
  const hasBox = BOX_KEYS.some((key) => style[key] !== undefined && style[key] !== '');
  const ratio = STYLE_RATIOS.includes(style.ratio) ? style.ratio : 'auto';
  const fit = STYLE_FITS.includes(style.fit) ? style.fit : 'cover';
  const round = STYLE_ROUNDS.includes(style.round) ? style.round : 'md';
  const show = STYLE_SHOWS.includes(style.show) ? style.show : 'all';
  const when = STYLE_WHENS.includes(style.when) ? style.when : 'always';
  const hasImage = STYLE_IMAGE_TYPES.includes(section.type);
  const [, refresh] = useState(0);
  function copyLook() {
    lookClip = { bg, space, size, width, ratio, fit, round, align: align === 'default' ? '' : align };
    BOX_KEYS.forEach((key) => { lookClip[key] = style[key] ?? ''; });
    refresh((n) => n + 1);
  }
  function pasteLook() {
    if (lookClip) onChange({ ...lookClip });
  }
  return (
    <div className="bpr-style-box">
      <h3 className="bpr-group-title">{t('look.title')}</h3>
      <div className="bpr-look-tools">
        <button type="button" className="bpr-btn-ghost" onClick={copyLook}>{t('look.copy')}</button>
        <button type="button" className="bpr-btn-ghost" disabled={!lookClip} title={t('look.pasteHelp')} onClick={pasteLook}>{t('look.paste')}</button>
      </div>
      <details className="bpr-fold" open>
        <summary>{t('look.groupLook')}</summary>
        {layouts.length > 1 ? (
          <Field label={t('look.layout')}>
            <Choice label={t('look.layout')} value={layout} options={layouts.map((key) => [key, t('look.layout.' + key)])} onChange={(value) => onChange({ layout: value })} />
          </Field>
        ) : null}
        <Field label={t('look.background')}>
          <div className="bpr-swatches" role="radiogroup" aria-label={t('look.background')}>
            {STYLE_BACKGROUNDS.map((key) => (
              <button
                key={key}
                type="button"
                role="radio"
                aria-checked={bg === key}
                title={t('look.bg.' + key)}
                className={`bpr-swatch bpr-swatch-${key}${bg === key ? ' is-active' : ''}`}
                onClick={() => onChange({ bg: key })}
              >
                <span className="bpr-sr">{t('look.bg.' + key)}</span>
              </button>
            ))}
          </div>
        </Field>
        <Field label={t('look.spacing')}>
          <Choice label={t('look.spacing')} value={space} options={STYLE_SPACINGS.map((key) => [key, t('look.space.' + key)])} onChange={(value) => onChange({ space: value })} />
        </Field>
        <Field label={t('look.width')} help={t('look.widthHelp')}>
          <Choice label={t('look.width')} value={width} options={STYLE_WIDTHS.map((key) => [key, t('look.width.' + key)])} onChange={(value) => onChange({ width: value })} />
        </Field>
        <Field label={t('look.textSize')} help={t('look.textSizeHint').replace('{range}', headingRange(section.type, size))}>
          <Choice label={t('look.textSize')} value={size} options={STYLE_SIZES.map((key) => [key, t('look.size.' + key)])} onChange={(value) => onChange({ size: value })} />
        </Field>
        <Field label={t('look.align')} help={t('look.alignHelp')}>
          <Choice label={t('look.align')} value={align} options={STYLE_ALIGNS.map((key) => [key, t('look.align.' + key)])} onChange={(value) => onChange({ align: value === 'default' ? '' : value })} />
        </Field>
      </details>
      <details className="bpr-fold" open={hasBox}>
        <summary>{t('look.groupBox')}</summary>
        <BoxField t={t} label={t('look.padding')} prefix="p" style={style} min={0} onChange={onChange} />
        <BoxField t={t} label={t('look.margin')} prefix="m" style={style} min={-200} onChange={onChange} />
        <p className="bpr-help">{t('look.boxHelp')}</p>
        {hasBox ? (
          <button type="button" className="bpr-btn-ghost" onClick={() => onChange(Object.fromEntries(BOX_KEYS.map((key) => [key, ''])))}>{t('look.boxReset')}</button>
        ) : null}
      </details>
      {hasImage ? (
        <details className="bpr-fold" open>
          <summary>{t('look.image')}</summary>
          <Field label={t('look.ratio')}>
            <Choice label={t('look.ratio')} value={ratio} options={STYLE_RATIOS.map((key) => [key, t('look.ratio.' + key)])} onChange={(value) => onChange({ ratio: value })} />
          </Field>
          <Field label={t('look.fit')}>
            <Choice label={t('look.fit')} value={fit} options={STYLE_FITS.map((key) => [key, t('look.fit.' + key)])} onChange={(value) => onChange({ fit: value })} />
          </Field>
          <Field label={t('look.round')}>
            <Choice label={t('look.round')} value={round} options={STYLE_ROUNDS.map((key) => [key, t('look.round.' + key)])} onChange={(value) => onChange({ round: value })} />
          </Field>
        </details>
      ) : null}
      <details className="bpr-fold" open={show !== 'all' || when !== 'always'}>
        <summary>{t('look.groupWhen')}</summary>
        <Field label={t('look.show')} help={t('look.showHelp')}>
          <Choice label={t('look.show')} value={show} options={STYLE_SHOWS.map((key) => [key, t('look.show.' + key)])} onChange={(value) => onChange({ show: value })} />
        </Field>
        <label className="bpr-field">
          <span>{t('look.when')}</span>
          <select value={when} onChange={(event) => onChange({ when: event.target.value })}>
            {STYLE_WHENS.map((key) => <option key={key} value={key}>{t('look.when.' + key)}</option>)}
          </select>
        </label>
        {when === 'dates' ? (
          <div className="bpr-when-dates">
            <label className="bpr-field">
              <span>{t('look.from')}</span>
              <input type="datetime-local" value={style.from || ''} onChange={(event) => onChange({ from: event.target.value })} />
            </label>
            <label className="bpr-field">
              <span>{t('look.to')}</span>
              <input type="datetime-local" value={style.to || ''} onChange={(event) => onChange({ to: event.target.value })} />
            </label>
          </div>
        ) : null}
        {when !== 'always' ? <p className="bpr-help">{t('look.whenHelp')}</p> : null}
      </details>
    </div>
  );
}

function SectionFields({ t, section, onChange, onOpen, onEditForm, offer }) {
  const props = section.props;
  const type = section.type;
  return (
    <div className="bpr-form-stack">
      {type === 'table' ? <TableFields t={t} props={props} onChange={onChange} /> : null}
      {type === 'text' ? (
        <>
          <TextField label={t('prop.title')} value={props.title} onChange={(title) => onChange({ title })} />
          <RichTextField t={t} value={props.body || ''} onChange={(body) => onChange({ body })} />
        </>
      ) : null}
      {type === 'columns' ? <ColumnsFields t={t} props={props} onChange={onChange} /> : null}
      {type === 'shortcode' ? (
        <TextField label={t('columns.shortcode')} help={t('columns.shortcodeHelp')} placeholder={'[contact-form-7 id="12"]'} value={props.code || ''} maxLength={1000} onChange={(code) => onChange({ code })} />
      ) : null}
      {type === 'bundles' ? (
        <>
          <TextField label={t('prop.title')} value={props.title} onChange={(title) => onChange({ title })} />
          <Switch checked={props.showSingle !== false} label={t('bundles.showSingle')} onChange={(showSingle) => onChange({ showSingle })} />
          <label className="bpr-field">
            <span>{t('bundles.popular')}</span>
            <select value={props.popular || 0} onChange={(event) => onChange({ popular: Number(event.target.value) })}>
              <option value={0}>{t('bundles.popularNone')}</option>
              {[1].concat(((offer && offer.tiers) || []).map((tier) => Number(tier.qty))).map((qty) => (
                <option key={qty} value={qty}>{t('bundles.pieces').replace('{n}', String(qty))}</option>
              ))}
            </select>
          </label>
          <p className="bpr-help">{t('bundles.help')}</p>
          <button type="button" className="bpr-jump" onClick={() => onOpen('offer')}>{t('bundles.editSteps')}</button>
        </>
      ) : null}
      {type !== 'html' && type !== 'whatsapp' ? <p className="bpr-help bpr-token-help">{t('tokens.help')}</p> : null}
      {type === 'hero' ? (
        <>
          <TextField label={t('prop.eyebrow')} help={t('help.eyebrow')} value={props.eyebrow} onChange={(eyebrow) => onChange({ eyebrow })} />
          <TextField label={t('prop.title')} value={props.title} maxLength={180} onChange={(title) => onChange({ title })} />
          <TextField label={t('prop.subtitle')} value={props.subtitle} multiline maxLength={800} onChange={(subtitle) => onChange({ subtitle })} />
          <TextField label={t('prop.button')} help={t('help.button')} value={props.buttonLabel} maxLength={40} onChange={(buttonLabel) => onChange({ buttonLabel })} />
          <ImageField t={t} label={t('prop.image')} value={props.imageUrl} onChange={(imageUrl) => onChange({ imageUrl })} />
        </>
      ) : null}
      {type === 'product' ? (
        <>
          <TextField label={t('prop.title')} value={props.title} onChange={(title) => onChange({ title })} />
          <TextField label={t('prop.text')} value={props.text} multiline maxLength={800} onChange={(text) => onChange({ text })} />
          <ImageField t={t} label={t('prop.image')} value={props.imageUrl} onChange={(imageUrl) => onChange({ imageUrl })} />
          <BulletsEditor t={t} bullets={props.bullets || []} onChange={(bullets) => onChange({ bullets })} />
          <button type="button" className="bpr-jump" onClick={() => onOpen('offer')}>
            <Icon name="tag" size={16} /> <span>{t('help.productPrice')}</span> <Icon name="next" size={16} />
          </button>
        </>
      ) : null}
      {type === 'countdown' ? (
        <>
          <TextField label={t('prop.title')} value={props.title} onChange={(title) => onChange({ title })} />
          <Field label={t('prop.endsAt')} help={t('help.endsAt')}>
            <input type="datetime-local" value={props.endsAt || ''} onChange={(event) => onChange({ endsAt: event.target.value })} />
          </Field>
        </>
      ) : null}
      {type === 'guarantee' ? (
        <>
          <TextField label={t('prop.title')} value={props.title} onChange={(title) => onChange({ title })} />
          <TextField label={t('prop.text')} value={props.text} multiline maxLength={800} onChange={(text) => onChange({ text })} />
        </>
      ) : null}
      {type === 'proof' ? (
        <>
          <p className="bpr-help">{t('proof.help')}</p>
          {[['days', 1, 30], ['delay', 2, 60], ['gap', 6, 120], ['min', 1, 5]].map(([key, min, max]) => (
            <label key={key} className="bpr-field">
              <span>{t('proof.' + key)}</span>
              <input
                type="number"
                min={min}
                max={max}
                value={props[key] != null ? props[key] : ''}
                onChange={(event) => onChange({ [key]: event.target.value === '' ? '' : Math.max(min, Math.min(max, Number(event.target.value))) })}
              />
            </label>
          ))}
          <p className="bpr-help">{t('proof.privacy')}</p>
        </>
      ) : null}
      {type === 'trust' ? (
        <>
          <TextField label={t('prop.sectionTitle')} value={props.title} onChange={(title) => onChange({ title })} />
          <TrustFields t={t} badges={props.badges || []} onChange={(badges) => onChange({ badges })} />
        </>
      ) : null}
      {type === 'order_form' ? (
        <>
          <TextField label={t('prop.title')} value={props.title} onChange={(title) => onChange({ title })} />
          <TextField label={t('prop.button')} value={props.buttonLabel} maxLength={40} onChange={(buttonLabel) => onChange({ buttonLabel })} />
          <Switch checked={props.sticky !== 'off'} label={t('prop.sticky')} onChange={(on) => onChange({ sticky: on ? 'on' : 'off' })} />
          {props.sticky !== 'off' ? (
            <TextField label={t('prop.stickyLabel')} help={t('prop.stickyHelp')} value={props.stickyLabel || ''} maxLength={40} onChange={(stickyLabel) => onChange({ stickyLabel })} />
          ) : null}
          <button type="button" className="bpr-jump" onClick={() => (onEditForm ? onEditForm() : onOpen('checkout'))}>
            <Icon name="card" size={16} /> <span>{t('help.orderForm')}</span> <Icon name="next" size={16} />
          </button>
        </>
      ) : null}
      {type === 'gallery' ? (
        <>
          <TextField label={t('prop.sectionTitle')} value={props.title} onChange={(title) => onChange({ title })} />
          <GalleryEditor t={t} images={props.images || []} onChange={(images) => onChange({ images })} />
        </>
      ) : null}
      {type === 'video' ? (
        <>
          <TextField label={t('prop.sectionTitle')} value={props.title} onChange={(title) => onChange({ title })} />
          <TextField label={t('prop.videoUrl')} help={t('help.videoUrl')} value={props.url} maxLength={300} onChange={(url) => onChange({ url })} />
          <TextField label={t('prop.caption')} value={props.caption} maxLength={160} onChange={(caption) => onChange({ caption })} />
        </>
      ) : null}
      {type === 'compare' ? (
        <>
          <TextField label={t('prop.sectionTitle')} value={props.title} onChange={(title) => onChange({ title })} />
          <div className="bpr-two">
            <TextField label={t('prop.usLabel')} value={props.usLabel} maxLength={40} onChange={(usLabel) => onChange({ usLabel })} />
            <TextField label={t('prop.themLabel')} value={props.themLabel} maxLength={40} onChange={(themLabel) => onChange({ themLabel })} />
          </div>
          <CompareEditor t={t} rows={props.rows || []} onChange={(rows) => onChange({ rows })} />
        </>
      ) : null}
      {type === 'before_after' ? (
        <>
          <TextField label={t('prop.sectionTitle')} value={props.title} onChange={(title) => onChange({ title })} />
          <ImageField t={t} label={t('ba.before')} value={props.beforeUrl} onChange={(beforeUrl) => onChange({ beforeUrl })} />
          <ImageField t={t} label={t('ba.after')} value={props.afterUrl} onChange={(afterUrl) => onChange({ afterUrl })} />
          <div className="bpr-two">
            <TextField label={t('ba.beforeLabel')} value={props.beforeLabel} maxLength={24} onChange={(beforeLabel) => onChange({ beforeLabel })} />
            <TextField label={t('ba.afterLabel')} value={props.afterLabel} maxLength={24} onChange={(afterLabel) => onChange({ afterLabel })} />
          </div>
          <TextField label={t('prop.caption')} value={props.caption} maxLength={160} onChange={(caption) => onChange({ caption })} />
        </>
      ) : null}
      {type === 'call_button' ? (
        <>
          <TextField label={t('prop.sectionTitle')} value={props.title} onChange={(title) => onChange({ title })} />
          <TextField label={t('call.phone')} help={t('call.phoneHelp')} value={props.phone} maxLength={16} onChange={(phone) => onChange({ phone })} />
          <TextField label={t('call.messenger')} help={t('call.messengerHelp')} value={props.messenger} maxLength={100} onChange={(messenger) => onChange({ messenger })} />
          <div className="bpr-two">
            <TextField label={t('call.callLabel')} value={props.callLabel} maxLength={30} onChange={(callLabel) => onChange({ callLabel })} />
            <TextField label={t('call.messengerLabel')} value={props.messengerLabel} maxLength={30} onChange={(messengerLabel) => onChange({ messengerLabel })} />
          </div>
        </>
      ) : null}
      {type === 'whatsapp' ? (
        <>
          <TextField label={t('prop.waNumber')} help={t('help.waNumber')} value={props.number} maxLength={20} onChange={(number) => onChange({ number })} />
          <TextField label={t('prop.waLabel')} value={props.label} maxLength={40} onChange={(label) => onChange({ label })} />
          <TextField label={t('prop.waMessage')} help={t('help.waMessage')} value={props.message} multiline maxLength={200} onChange={(message) => onChange({ message })} />
        </>
      ) : null}
      {type === 'html' ? (
        <>
        <Field label={t('prop.html')} help={t('help.htmlSafe')}>
          <textarea
            className="bpr-code"
            rows="14"
            spellCheck="false"
            dir="ltr"
            value={props.html || ''}
            maxLength={HTML_LIMIT}
            placeholder={'<div style="text-align:center">\n  <h2>…</h2>\n</div>'}
            onChange={(event) => onChange({ html: event.target.value })}
          />
        </Field>
        <CodeBox t={t} kind="css" value={props.css} onChange={(css) => onChange({ css })} />
        <CodeBox t={t} kind="js" value={props.js} onChange={(js) => onChange({ js })} />
        </>
      ) : null}
      {type === 'benefits' || type === 'reviews' || type === 'faq' || type === 'tabs' || type === 'steps' || type === 'timeline' || type === 'video_review' ? (
        <>
          <TextField label={t('prop.sectionTitle')} value={props.title} onChange={(title) => onChange({ title })} />
          <ItemsEditor t={t} type={type} items={props.items || []} onChange={(items) => onChange({ items })} />
        </>
      ) : null}
    </div>
  );
}

function GalleryEditor({ t, images, onChange }) {
  const limit = 8;
  function add() {
    if (!chooseImage((url) => onChange(images.concat({ url, alt: '' })))) {
      const url = window.prompt('https://');
      if (url) {
        onChange(images.concat({ url, alt: '' }));
      }
    }
  }
  return (
    <div className="bpr-ed-field">
      <span className="bpr-ed-label">{t('prop.photos')}</span>
      <div className="bpr-photo-grid">
        {images.map((image, index) => (
          <div key={index} className="bpr-photo-cell">
            <img src={image.url} alt="" />
            <IconButton icon="trash" danger label={t('editor.remove')} onClick={() => onChange(images.filter((_, i) => i !== index))} />
          </div>
        ))}
      </div>
      {images.length < limit ? (
        <button type="button" className="bpr-add-row" onClick={add}><Icon name="plus" size={16} /> {t('prop.addPhoto')}</button>
      ) : (
        <p className="bpr-help">{t('items.limit').replace('{n}', String(limit))}</p>
      )}
    </div>
  );
}

function CompareEditor({ t, rows, onChange }) {
  const limit = 8;
  function update(index, partial) {
    onChange(rows.map((row, i) => (i === index ? { ...row, ...partial } : row)));
  }
  return (
    <div className="bpr-ed-field">
      <span className="bpr-ed-label">{t('prop.rows')}</span>
      <div className="bpr-items">
        {rows.map((row, index) => (
          <div key={index} className="bpr-item is-open">
            <div className="bpr-item-body">
              <TextField label={t('prop.feature')} value={row.label} maxLength={80} onChange={(label) => update(index, { label })} />
              <div className="bpr-two">
                <TextField label={t('prop.us')} value={row.us} maxLength={30} onChange={(us) => update(index, { us })} />
                <TextField label={t('prop.them')} value={row.them} maxLength={30} onChange={(them) => update(index, { them })} />
              </div>
              <button type="button" className="bpr-text-btn" onClick={() => onChange(rows.filter((_, i) => i !== index))}>{t('editor.remove')}</button>
            </div>
          </div>
        ))}
      </div>
      {rows.length < limit ? (
        <button type="button" className="bpr-add-row" onClick={() => onChange(rows.concat({ label: '', us: '✓', them: '✗' }))}><Icon name="plus" size={16} /> {t('prop.addRow')}</button>
      ) : (
        <p className="bpr-help">{t('items.limit').replace('{n}', String(limit))}</p>
      )}
    </div>
  );
}

function BulletsEditor({ t, bullets, onChange }) {
  return (
    <div className="bpr-ed-field">
      <span className="bpr-ed-label">{t('prop.bullets')}</span>
      <div className="bpr-bullets">
        {bullets.map((bullet, index) => (
          <div key={index} className="bpr-bullet">
            <input type="text" value={bullet} maxLength={160} aria-label={t('prop.bullets') + ' ' + (index + 1)} onChange={(event) => onChange(bullets.map((row, i) => (i === index ? event.target.value : row)))} />
            <IconButton icon="trash" danger label={t('editor.remove')} onClick={() => onChange(bullets.filter((_, i) => i !== index))} />
          </div>
        ))}
      </div>
      {bullets.length < BULLET_LIMIT ? (
        <button type="button" className="bpr-add-row" onClick={() => onChange(bullets.concat(''))}><Icon name="plus" size={16} /> {t('prop.addBullet')}</button>
      ) : null}
    </div>
  );
}

function Stars({ t, value, onChange }) {
  return (
    <div className="bpr-stars" role="radiogroup" aria-label={t('prop.rating')}>
      {[1, 2, 3, 4, 5].map((star) => (
        <button key={star} type="button" role="radio" aria-checked={value === star} aria-label={String(star)} className={star <= value ? 'is-on' : ''} onClick={() => onChange(star)}>
          <Icon name="star" size={20} />
        </button>
      ))}
    </div>
  );
}

function ItemsEditor({ t, type, items, onChange }) {
  const [open, setOpen] = useState(items.length === 1 ? 0 : -1);
  const limit = ITEM_LIMITS[type] || 6;
  const shape = type === 'reviews' ? { name: '', text: '', rating: 5 } : (type === 'faq' ? { q: '', a: '' } : (type === 'video_review' ? { name: '', url: '', text: '' } : { title: '', text: '' }));

  function update(index, partial) {
    onChange(items.map((row, i) => (i === index ? { ...row, ...partial } : row)));
  }

  function move(index, direction) {
    const next = index + direction;
    if (next < 0 || next >= items.length) return;
    const copy = items.slice();
    const [row] = copy.splice(index, 1);
    copy.splice(next, 0, row);
    onChange(copy);
    setOpen(next);
  }

  return (
    <div className="bpr-ed-field">
      <span className="bpr-ed-label">{t('items.title.' + type)}</span>
      <div className="bpr-items">
        {items.map((item, index) => {
          const isOpen = open === index;
          const label = item.title || item.name || item.q || t('editor.untitled');
          return (
            <div key={index} className={`bpr-item${isOpen ? ' is-open' : ''}`}>
              <div className="bpr-item-head">
                <button type="button" className="bpr-item-toggle" aria-expanded={isOpen} onClick={() => setOpen(isOpen ? -1 : index)}>
                  <span className="bpr-item-num">{index + 1}</span>
                  <span className="bpr-item-label">{label}</span>
                  <Icon name={isOpen ? 'up' : 'down'} size={16} />
                </button>
                <IconButton icon="up" label={t('editor.up')} disabled={index === 0} onClick={() => move(index, -1)} />
                <IconButton icon="down" label={t('editor.down')} disabled={index === items.length - 1} onClick={() => move(index, 1)} />
                <IconButton icon="trash" danger label={t('editor.remove')} onClick={() => {
                  onChange(items.filter((_, i) => i !== index));
                  setOpen(-1);
                }} />
              </div>
              {isOpen ? (
                <div className="bpr-item-body">
                  {type === 'video_review' ? (
                    <>
                      <TextField label={t('prop.name')} value={item.name} maxLength={60} onChange={(name) => update(index, { name })} />
                      <TextField label={t('prop.videoUrl')} help={t('help.videoUrl')} value={item.url} maxLength={300} onChange={(url) => update(index, { url })} />
                      <TextField label={t('prop.itemText')} value={item.text} maxLength={160} onChange={(text) => update(index, { text })} />
                    </>
                  ) : null}
                  {type === 'benefits' || type === 'steps' || type === 'timeline' || type === 'tabs' ? (
                    <>
                      <TextField label={t('prop.itemTitle')} value={item.title} onChange={(title) => update(index, { title })} />
                      <TextField label={t('prop.itemText')} value={item.text} multiline maxLength={800} onChange={(text) => update(index, { text })} />
                    </>
                  ) : null}
                  {type === 'reviews' ? (
                    <>
                      <TextField label={t('prop.name')} value={item.name} onChange={(name) => update(index, { name })} />
                      <TextField label={t('prop.review')} value={item.text} multiline maxLength={800} onChange={(text) => update(index, { text })} />
                      <div className="bpr-ed-field">
                        <span className="bpr-ed-label">{t('prop.rating')}</span>
                        <Stars t={t} value={Number(item.rating) || 5} onChange={(rating) => update(index, { rating })} />
                      </div>
                    </>
                  ) : null}
                  {type === 'faq' ? (
                    <>
                      <TextField label={t('prop.question')} value={item.q} onChange={(q) => update(index, { q })} />
                      <TextField label={t('prop.answer')} value={item.a} multiline maxLength={800} onChange={(a) => update(index, { a })} />
                    </>
                  ) : null}
                </div>
              ) : null}
            </div>
          );
        })}
      </div>
      {items.length < limit ? (
        <button type="button" className="bpr-add-row" onClick={() => {
          onChange(items.concat({ ...shape }));
          setOpen(items.length);
        }}><Icon name="plus" size={16} /> {t('items.add.' + type)}</button>
      ) : (
        <p className="bpr-help">{t('items.limit').replace('{n}', String(limit))}</p>
      )}
    </div>
  );
}

/**
 * Picks a WooCommerce product. Only ids are saved; name, price, image and
 * stock shown here are read live from WooCommerce and cannot be edited.
 */
function WcSearchList({ t, selectedId, simpleOnly, withOptions, onPick }) {
  const [query, setQuery] = useState('');
  const [state, setState] = useState({ status: 'loading', active: true, products: [] });

  useEffect(() => {
    let cancelled = false;
    const timer = window.setTimeout(() => {
      setState((prev) => ({ ...prev, status: 'loading' }));
      api('wc-products?q=' + encodeURIComponent(query) + (simpleOnly ? '&simple=1' : '') + (withOptions ? '&options=1' : ''))
        .then((data) => {
          if (!cancelled) setState({ status: 'ready', active: data.active !== false, products: data.products || [] });
        })
        .catch(() => {
          if (!cancelled) setState({ status: 'error', active: true, products: [] });
        });
    }, query ? 250 : 0);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
    };
  }, [query, simpleOnly, withOptions]);

  if (state.status !== 'loading' && !state.active) {
    return <p className="bpr-banner" role="alert">{t('offer.wcInactive')}</p>;
  }

  return (
    <>
      <label className="bpr-field">
        <span>{t('offer.wcSearch')}</span>
        <input type="search" value={query} placeholder={t('offer.wcSearchPlaceholder')} onChange={(event) => setQuery(event.target.value)} />
      </label>
      {state.status === 'error' ? <p className="bpr-banner" role="alert">{t('common.error')}</p> : null}
      {state.status === 'ready' && state.products.length === 0 ? <p className="bpr-muted">{t('offer.wcNone')}</p> : null}
      <ul className="bpr-wc-results">
        {state.products.map((product) => (
          <li key={product.id}>
            <button type="button" className="bpr-wc-result" onClick={() => { onPick(product); setQuery(''); }} aria-pressed={product.id === selectedId}>
              {product.imageUrl ? <img src={product.imageUrl} alt="" width="40" height="40" /> : <span className="bpr-wc-noimg" />}
              <span>
                <strong>{product.name}</strong>
                <small>{product.priceHtml}{product.sku ? ' · ' + product.sku : ''}{product.type === 'variable' ? ' · ' + t('offer.wcVariable') : ''}{product.inStock ? '' : ' · ' + t('offer.wcOut')}</small>
              </span>
            </button>
          </li>
        ))}
      </ul>
    </>
  );
}

function WcProductPicker({ t, offer, onChange }) {
  function pick(product) {
    onChange({
      ...offer,
      source: 'woocommerce',
      productId: product.id,
      variationId: 0,
      productName: product.name,
      price: product.price,
      imageUrl: product.imageUrl || '',
      wc: null,
    });
  }

  const wc = offer.wc || null;
  const selected = offer.productId > 0;
  return (
    <div className="bpr-wc-picker">
      {selected ? (
        <div className="bpr-wc-selected">
          {offer.imageUrl ? <img src={offer.imageUrl} alt="" width="56" height="56" /> : null}
          <div>
            <strong>{offer.productName || '#' + offer.productId}</strong>
            <div className="bpr-muted">
              {money(offer.price)}
              {offer.compareAt > offer.price ? <s> {money(offer.compareAt)}</s> : null}
              {wc && wc.stock != null ? ' · ' + t('offer.wcStock').replace('{n}', String(wc.stock)) : ''}
            </div>
            {wc && wc.available === false ? (
              <em className="bpr-tag is-warn">{t('offer.wcUnavailable')}</em>
            ) : null}
            {wc && wc.variations && wc.variations.length ? (
              <div className="bpr-muted">{t('offer.wcVariations').replace('{n}', String(wc.variations.length))}</div>
            ) : null}
          </div>
        </div>
      ) : (
        <p className="bpr-muted">{t('offer.wcPick')}</p>
      )}
      <p className="bpr-help">{t('offer.wcLive')}</p>
      <WcSearchList t={t} selectedId={offer.productId} onPick={pick} />
    </div>
  );
}

const MAX_ITEMS = 20;
const MAX_AREAS = 6;

/** The page's own product fields follow the first product in the list. */
function withItems(offer, items) {
  const first = items[0] || null;
  return {
    ...offer,
    items,
    productId: first ? first.productId : 0,
    variationId: first ? first.variationId : 0,
  };
}

/** Optional, ticked when the page opens, or always in the cart. */
function ItemStart({ t, item, onChange }) {
  const value = item.required ? 'required' : (item.selected ? 'selected' : 'optional');
  return (
    <label className="bpr-item-start">
      <span>{t('offer.itemStart')}</span>
      <select value={value} onChange={(event) => onChange({ selected: event.target.value !== 'optional', required: event.target.value === 'required' })}>
        <option value="optional">{t('offer.itemOptional')}</option>
        <option value="selected">{t('offer.itemSelected')}</option>
        <option value="required">{t('offer.itemRequired')}</option>
      </select>
    </label>
  );
}

/** Several products written by hand, without WooCommerce. */
function CustomItemList({ t, offer, onChange }) {
  const items = Array.isArray(offer.customItems) ? offer.customItems : [];
  const set = (customItems) => onChange({ ...offer, customItems });
  const patch = (index, partial) => set(items.map((item, i) => (i === index ? { ...item, ...partial } : item)));
  const move = (index, direction) => {
    const next = items.slice();
    next.splice(index + direction, 0, next.splice(index, 1)[0]);
    set(next);
  };
  return (
    <div className="bpr-form-stack">
      <p className="bpr-help">{t('offer.customItemsHelp')}</p>
      {items.map((item, index) => {
        const name = item.name || t('offer.itemNew') + ' ' + (index + 1);
        return (
          <div className="bpr-custom-item" key={item.id}>
            <div className="bpr-custom-item-head">
              <strong>{name}</strong>
              <span className="bpr-wc-item-tools">
                <IconButton icon="up" label={t('checkout.moveUp') + ': ' + name} disabled={index === 0} onClick={() => move(index, -1)} />
                <IconButton icon="down" label={t('checkout.moveDown') + ': ' + name} disabled={index === items.length - 1} onClick={() => move(index, 1)} />
                <IconButton icon="trash" label={t('offer.itemRemove') + ': ' + name} onClick={() => set(items.filter((_, i) => i !== index))} />
              </span>
            </div>
            <TextField label={t('offer.productName')} value={item.name} maxLength={180} onChange={(value) => patch(index, { name: value })} />
            <MoneyField label={t('offer.price')} value={item.price} onChange={(price) => patch(index, { price })} />
            <MoneyField label={t('offer.itemWas')} value={item.regularPrice} onChange={(regularPrice) => patch(index, { regularPrice })} />
            <ImageField t={t} label={t('offer.image')} value={item.imageUrl} onChange={(imageUrl) => patch(index, { imageUrl })} />
            <ItemStart t={t} item={item} onChange={(partial) => patch(index, partial)} />
          </div>
        );
      })}
      {items.length < MAX_ITEMS ? (
        <button type="button" className="bpr-add-row" onClick={() => set(items.concat(newCustomItem()))}>
          <Icon name="plus" size={16} /> {t('offer.itemAdd')}
        </button>
      ) : <p className="bpr-help">{t('items.limit').replace('{n}', String(MAX_ITEMS))}</p>}
    </div>
  );
}

function newCustomItem(fields) {
  return { id: 100000 + Math.floor(Math.random() * 899999999), name: '', price: 0, regularPrice: 0, imageUrl: '', selected: false, required: false, ...fields };
}

/**
 * Several store products: the buyer ticks any of them. Only ids and how each
 * starts are saved; the rest is read live from WooCommerce.
 */
function WcItemList({ t, offer, onChange }) {
  const items = Array.isArray(offer.items) ? offer.items : [];
  const set = (next) => onChange(withItems(offer, next));
  const move = (index, direction) => {
    const next = items.slice();
    next.splice(index + direction, 0, next.splice(index, 1)[0]);
    set(next);
  };
  function add(product) {
    // A product with options is listed one option at a time.
    const found = product.type === 'variable'
      ? (product.options || []).map((option) => ({ ...option, productId: product.id, variationId: option.id }))
      : [{ productId: product.id, variationId: 0, name: product.name, price: product.price, imageUrl: product.imageUrl || '', available: product.inStock }];
    const have = new Set(items.map((item) => item.variationId || item.productId));
    const fresh = found.filter((item) => !have.has(item.variationId || item.productId))
      .map((item) => ({ ...item, selected: false }));
    if (fresh.length) set(items.concat(fresh).slice(0, MAX_ITEMS));
  }
  return (
    <div className="bpr-wc-picker">
      <p className="bpr-help">{t('offer.itemsHelp')}</p>
      {items.length === 0 ? <p className="bpr-muted">{t('offer.itemsNone')}</p> : null}
      <ul className="bpr-wc-items">
        {items.map((item, index) => {
          const name = item.name || '#' + (item.variationId || item.productId);
          return (
            <li key={item.variationId || item.productId}>
              {item.imageUrl ? <img src={item.imageUrl} alt="" width="40" height="40" /> : <span className="bpr-wc-noimg" />}
              <div className="bpr-wc-item-text">
                <strong>{name}</strong>
                <small className="bpr-muted">{item.price ? money(item.price) : ''}{item.available === false ? ' · ' + t('offer.wcUnavailable') : ''}</small>
                <ItemStart t={t} item={item} onChange={(partial) => set(items.map((row, i) => (i === index ? { ...row, ...partial } : row)))} />
              </div>
              <span className="bpr-wc-item-tools">
                <IconButton icon="up" label={t('checkout.moveUp') + ': ' + name} disabled={index === 0} onClick={() => move(index, -1)} />
                <IconButton icon="down" label={t('checkout.moveDown') + ': ' + name} disabled={index === items.length - 1} onClick={() => move(index, 1)} />
                <IconButton icon="trash" label={t('offer.itemRemove') + ': ' + name} onClick={() => set(items.filter((_, i) => i !== index))} />
              </span>
            </li>
          );
        })}
      </ul>
      {items.length < MAX_ITEMS ? (
        <WcSearchList t={t} selectedId={0} withOptions onPick={add} />
      ) : <p className="bpr-help">{t('items.limit').replace('{n}', String(MAX_ITEMS))}</p>}
    </div>
  );
}

/** The delivery areas the buyer picks from, with the page owner's own names and charges. */
function AreaFields({ t, offer, onChange }) {
  const areas = Array.isArray(offer.shippingOptions) ? offer.shippingOptions : [];
  const set = (shippingOptions) => onChange({ ...offer, shippingOptions });
  const patch = (index, partial) => set(areas.map((area, i) => (i === index ? { ...area, ...partial } : area)));
  const newId = () => 'a_' + Math.random().toString(36).slice(2, 8);
  return (
    <div className="bpr-form-stack">
      {areas.length === 0 ? <p className="bpr-help">{t('offer.areasDefault')}</p> : null}
      {areas.map((area, index) => (
        <div className="bpr-area-edit" key={area.id}>
          <TextField label={t('offer.areaName')} value={area.label} maxLength={80} onChange={(label) => patch(index, { label })} />
          <MoneyField label={t('offer.areaPrice')} value={area.price} onChange={(price) => patch(index, { price })} />
          <IconButton icon="trash" label={t('offer.areaRemove')} onClick={() => set(areas.filter((_, i) => i !== index))} />
        </div>
      ))}
      {areas.length < MAX_AREAS ? (
        <button type="button" className="bpr-add-row" onClick={() => set(areas.length ? areas.concat({ id: newId(), label: '', price: 0 }) : [
          { id: 'inside_dhaka', label: '', price: Number(offer.shippingInside) || 0 },
          { id: 'outside_dhaka', label: '', price: Number(offer.shippingOutside) || 0 },
        ])}>
          <Icon name="plus" size={16} /> {areas.length ? t('offer.areaAdd') : t('offer.areaOwn')}
        </button>
      ) : null}
    </div>
  );
}

/**
 * Page content suggested from the store product: headline, description, key
 * points, benefits and real reviews. Nothing changes until a button is pressed,
 * and "fill empty" never replaces text that is already there.
 */
function WcSuggestions({ t, page, onPatchSection }) {
  const confirm = useConfirm();
  const productId = page.offer ? page.offer.productId : 0;
  const [state, setState] = useState({ status: 'idle', data: null });
  const [used, setUsed] = useState({});

  useEffect(() => {
    if (!(productId > 0)) {
      setState({ status: 'idle', data: null });
      return undefined;
    }
    let cancelled = false;
    setState({ status: 'loading', data: null });
    setUsed({});
    api('wc-products/' + productId + '/suggestions')
      .then((data) => { if (!cancelled) setState({ status: 'ready', data }); })
      .catch(() => { if (!cancelled) setState({ status: 'error', data: null }); });
    return () => { cancelled = true; };
  }, [productId]);

  if (!(productId > 0) || state.status === 'idle') {
    return null;
  }
  if (state.status === 'loading') {
    return <p className="bpr-muted">{t('common.loading')}</p>;
  }
  if (state.status === 'error' || !state.data) {
    return <p className="bpr-banner" role="alert">{t('common.error')}</p>;
  }

  const d = state.data;
  const find = (type) => (page.sections || []).find((section) => section.type === type);
  const hero = find('hero');
  const info = find('product');
  const benefits = find('benefits');
  const reviews = find('reviews');
  const mark = (key) => setUsed((current) => ({ ...current, [key]: true }));

  function use(key, section, props) {
    if (!section) return;
    onPatchSection(section.id, props);
    mark(key);
  }

  function fillEmpty() {
    if (hero && !hero.props.subtitle && d.hero.subtitle) use('subtitle', hero, { subtitle: d.hero.subtitle });
    if (info && !info.props.text && d.info.text) use('text', info, { text: d.info.text });
    if (info && !(info.props.bullets || []).length && d.info.bullets.length) use('points', info, { bullets: d.info.bullets });
    if (benefits && !(benefits.props.items || []).length && d.benefits.length) use('benefits', benefits, { items: d.benefits });
    if (reviews && !(reviews.props.items || []).length && d.reviews.length) use('reviews', reviews, { items: d.reviews });
  }

  async function replaceReviews() {
    if (!reviews) return;
    const ok = await confirm({
      title: t('common.confirm'),
      message: t('suggest.replaceConfirm'),
      confirmLabel: t('common.confirm'),
      cancelLabel: t('common.cancel'),
      danger: true,
    });
    if (ok) use('reviews-all', reviews, { items: d.reviews });
  }

  function addReview(review) {
    if (!reviews) return;
    const current = reviews.props.items || [];
    if (current.length >= 8) return;
    use('review-' + review.id, reviews, { items: current.concat(review) });
  }

  const needs = (type) => t('suggest.noSection').replace('{section}', t('section.' + type));
  const Row = ({ id, label, value, section, type, props }) => (
    <li className="bpr-suggest-row">
      <div>
        <strong>{label}</strong>
        <p className="bpr-muted">{value}</p>
      </div>
      <button type="button" className="bpr-btn" disabled={!section || used[id]} title={section ? '' : needs(type)} onClick={() => use(id, section, props)}>
        {used[id] ? t('suggest.used') : t('suggest.use')}
      </button>
    </li>
  );

  const nothing = !d.hero.subtitle && !d.info.text && !d.info.bullets.length && !d.benefits.length && !d.reviews.length;
  return (
    <div className="bpr-suggest">
      <h3 className="bpr-group-title">{t('suggest.title')}</h3>
      <p className="bpr-help">{t('suggest.help')}</p>
      {nothing ? <p className="bpr-muted">{t('suggest.none')}</p> : (
        <>
          <button type="button" className="bpr-btn" onClick={fillEmpty}>{t('suggest.fillEmpty')}</button>
          <p className="bpr-help">{t('suggest.fillEmptyHelp')}</p>
          <ul className="bpr-suggest-list">
            <Row id="title" label={t('suggest.headline')} value={d.hero.title} section={hero} type="hero" props={{ title: d.hero.title }} />
            {d.hero.subtitle ? <Row id="subtitle" label={t('suggest.subtitle')} value={d.hero.subtitle} section={hero} type="hero" props={{ subtitle: d.hero.subtitle }} /> : null}
            {d.info.text ? <Row id="text" label={t('suggest.description')} value={d.info.text} section={info} type="product" props={{ text: d.info.text }} /> : null}
            {d.info.bullets.length ? <Row id="points" label={t('suggest.points')} value={d.info.bullets.join(' · ')} section={info} type="product" props={{ bullets: d.info.bullets }} /> : null}
            {d.benefits.length ? <Row id="benefits" label={t('suggest.benefits')} value={d.benefits.map((item) => item.title).join(' · ')} section={benefits} type="benefits" props={{ items: d.benefits }} /> : null}
          </ul>
          {d.reviews.length ? (
            <>
              <h4 className="bpr-group-title">{t('suggest.reviews')}</h4>
              <ul className="bpr-suggest-list">
                {d.reviews.map((review) => (
                  <li key={review.id} className="bpr-suggest-row">
                    <div>
                      <strong>{'★'.repeat(review.rating)} {review.name}{review.verified ? ' · ' + t('suggest.verified') : ''}</strong>
                      <p className="bpr-muted">{review.text}</p>
                    </div>
                    <button type="button" className="bpr-btn" disabled={!reviews || used['review-' + review.id]} title={reviews ? '' : needs('reviews')} onClick={() => addReview(review)}>
                      {used['review-' + review.id] ? t('suggest.used') : t('suggest.add')}
                    </button>
                  </li>
                ))}
              </ul>
              <button type="button" className="bpr-btn" disabled={!reviews} onClick={replaceReviews}>{t('suggest.replaceReviews')}</button>
            </>
          ) : null}
        </>
      )}
    </div>
  );
}

/**
 * One paid add-on beside the order summary. A page can have up to three.
 */
function BumpFields({ t, index, bump, isWc, onChange, onRemove }) {
  const bumpIsWc = isWc && bump.source === 'woocommerce';
  return (
    <div className="bpr-bump-edit">
      {index > 0 || onRemove ? (
        <div className="bpr-bump-edit-head">
          <strong>{t('offer.bumpNumber').replace('{n}', String(index + 1))}</strong>
          {onRemove ? <IconButton icon="trash" label={t('offer.bumpRemove')} onClick={onRemove} /> : null}
        </div>
      ) : null}
      <Switch
        checked={Boolean(bump.enabled)}
        label={t('offer.bumpEnable')}
        onChange={(enabled) => onChange({ ...bump, enabled })}
      />
      {bump.enabled ? (
        <>
          {isWc ? (
            <fieldset className="bpr-source">
              <legend>{t('offer.source')}</legend>
              <label>
                <input type="radio" name={'bpr-bump-source-' + index} checked={!bumpIsWc} onChange={() => onChange({ ...bump, source: 'custom', productId: 0 })} />
                {' '}{t('offer.sourceCustom')}
              </label>
              <label>
                <input type="radio" name={'bpr-bump-source-' + index} checked={bumpIsWc} onChange={() => onChange({ ...bump, source: 'woocommerce' })} />
                {' '}{t('offer.sourceWc')}
              </label>
            </fieldset>
          ) : null}
          {bumpIsWc ? (
            <div className="bpr-wc-picker">
              {bump.productId > 0 ? (
                <div className="bpr-wc-selected">
                  {bump.imageUrl ? <img src={bump.imageUrl} alt="" width="56" height="56" /> : null}
                  <div>
                    <strong>{bump.name || '#' + bump.productId}</strong>
                    <div className="bpr-muted">{money(bump.price || 0)}</div>
                  </div>
                </div>
              ) : <p className="bpr-muted">{t('offer.wcPick')}</p>}
              <p className="bpr-help">{t('offer.bumpWcHelp')}</p>
              <WcSearchList
                t={t}
                simpleOnly
                selectedId={bump.productId}
                onPick={(product) => onChange({ ...bump, source: 'woocommerce', productId: product.id, name: product.name, price: product.price, imageUrl: product.imageUrl || '' })}
              />
            </div>
          ) : (
            <>
              <TextField label={t('offer.bumpName')} value={bump.name || ''} maxLength={120} onChange={(name) => onChange({ ...bump, name })} />
              <MoneyField label={t('offer.bumpPrice')} value={bump.price || 0} onChange={(value) => onChange({ ...bump, price: value })} />
            </>
          )}
          <Switch
            checked={Boolean(bump.checkedDefault)}
            label={t('offer.bumpDefault')}
            onChange={(checkedDefault) => onChange({ ...bump, checkedDefault })}
          />
        </>
      ) : null}
    </div>
  );
}

/** Part of a settings tab that most sellers can leave alone. Open when it is in use. */
function More({ title, open, focus = 0, children }) {
  const [startOpen] = useState(Boolean(open));
  const ref = useRef(null);
  // A changed focus count opens it, even when it is already on screen, closed.
  useEffect(() => {
    if (focus > 0 && ref.current) {
      ref.current.open = true;
    }
  }, [focus]);
  return (
    <details ref={ref} className="bpr-more" open={startOpen || undefined}>
      <summary>{title}</summary>
      <div className="bpr-form-stack">{children}</div>
    </details>
  );
}

/** Delivery charges: the page's own two charges, areas the buyer picks, or the store's zones. */
function DeliveryFields({ t, offer, onChange }) {
  const price = Number(offer.price) || 0;
  const compare = Number(offer.compareAt) || 0;
  const isWc = offer.source === 'woocommerce';
  const isMulti = Boolean(offer.multi);
  const choosesArea = Boolean(offer.shippingChoice);
  const ownAreas = choosesArea && Array.isArray(offer.shippingOptions) && offer.shippingOptions.length > 0;
  const inside = Number(offer.shippingInside != null ? offer.shippingInside : offer.shipping) || 0;
  const outside = Number(offer.shippingOutside != null ? offer.shippingOutside : offer.shipping) || 0;
  const off = compare > price && price > 0 ? Math.round((1 - price / compare) * 100) : 0;
  function setShipping(partial) {
    const nextInside = partial.shippingInside != null ? partial.shippingInside : inside;
    const nextOutside = partial.shippingOutside != null ? partial.shippingOutside : outside;
    onChange({
      ...offer,
      ...partial,
      shippingInside: nextInside,
      shippingOutside: nextOutside,
      shippingDefault: nextOutside,
      shipping: nextOutside,
      shippingZones: [
        { id: 'inside_dhaka', label: 'Inside Dhaka', price: nextInside, districtIds: ['47'], upazilaIds: [] },
        { id: 'outside_dhaka', label: 'Outside Dhaka', price: nextOutside, districtIds: [], upazilaIds: [] },
      ],
    });
  }
  return (
    <div className="bpr-form-stack">
      {ownAreas ? null : (
        <div className="bpr-two">
          <MoneyField label={t('offer.shippingInside')} help={t('offer.shippingInsideHelp')} value={inside} onChange={(value) => setShipping({ shippingInside: value })} />
          <MoneyField label={t('offer.shippingOutside')} help={t('offer.shippingOutsideHelp')} value={outside} onChange={(value) => setShipping({ shippingOutside: value })} />
        </div>
      )}
      <MoneyField label={t('offer.freeOver')} help={t('offer.freeOverHelp')} value={Number(offer.freeShippingOver) || 0} onChange={(freeShippingOver) => onChange({ ...offer, freeShippingOver })} />
      <Switch checked={choosesArea} label={t('offer.shippingChoice')} onChange={(shippingChoice) => onChange({ ...offer, shippingChoice })} />
      <p className="bpr-help">{t('offer.shippingChoiceHelp')}</p>
      {choosesArea ? <AreaFields t={t} offer={offer} onChange={onChange} /> : null}
      {isMulti || ownAreas ? null : <div className="bpr-total">
        <div>
          <span className="bpr-muted">{t('offer.customerPays')}</span>
          <strong>{money(price + inside)} / {money(price + outside)}</strong>
        </div>
        <small>
          {t('offer.shippingZones').replace('{inside}', money(inside)).replace('{outside}', money(outside))}
          {off > 0 ? <em className="bpr-tag is-ok">{t('offer.off').replace('{n}', String(off))}</em> : null}
        </small>
      </div>}
      {isWc && !choosesArea ? (
        <More title={t('offer.shippingStore')} open={(offer.shippingSource || 'bepari') !== 'bepari'}>
          <label className="bpr-field">
            <span>{t('offer.shippingSource')}</span>
            <select value={offer.shippingSource || 'bepari'} onChange={(event) => onChange({ ...offer, shippingSource: event.target.value })}>
              <option value="bepari">{t('offer.shippingSourceBepari')}</option>
              <option value="woocommerce">{t('offer.shippingSourceWc')}</option>
              <option value="auto">{t('offer.shippingSourceAuto')}</option>
            </select>
            <small className="bpr-help">{t('offer.shippingSourceHelp')}</small>
          </label>
        </More>
      ) : null}
    </div>
  );
}

/**
 * The offer after the order: one product on the thank-you message that the buyer
 * adds to the same order with a tap. A store product only when the page sells one.
 */
function UpsellFields({ t, offer, isWc, pageId, onChange }) {
  const up = { enabled: false, source: 'custom', productId: 0, name: '', price: 0, compareAt: 0, imageUrl: '', title: '', text: '', minutes: 30, ...(offer.upsell || {}) };
  const set = (partial) => onChange({ ...offer, upsell: { ...up, ...partial } });
  const fromStore = isWc && up.source === 'woocommerce';
  const [stats, setStats] = useState(null);
  useEffect(() => {
    if (pageId) {
      api('pages/' + pageId + '/upsell-stats').then(setStats).catch(() => setStats(null));
    }
  }, [pageId]);
  return (
    <>
      <p className="bpr-muted">{t('upsell.help')}</p>
      <Switch checked={Boolean(up.enabled)} label={t('upsell.on')} onChange={(enabled) => set({ enabled })} />
      {up.enabled ? (
        <>
          <TextField label={t('upsell.headline')} placeholder={t('upsell.headlinePlaceholder')} value={up.title} maxLength={120} onChange={(title) => set({ title })} />
          <TextField label={t('upsell.text')} value={up.text} multiline maxLength={300} onChange={(text) => set({ text })} />
          {isWc ? (
            <fieldset className="bpr-source">
              <legend>{t('offer.source')}</legend>
              <label>
                <input type="radio" name="bpr-upsell-source" checked={!fromStore} onChange={() => set({ source: 'custom', productId: 0 })} />
                {' '}{t('offer.sourceCustom')}
              </label>
              <label>
                <input type="radio" name="bpr-upsell-source" checked={fromStore} onChange={() => set({ source: 'woocommerce' })} />
                {' '}{t('offer.sourceWc')}
              </label>
            </fieldset>
          ) : null}
          {fromStore ? (
            <div className="bpr-wc-picker">
              {up.productId > 0 ? (
                <div className="bpr-wc-selected">
                  {up.imageUrl ? <img src={up.imageUrl} alt="" width="56" height="56" /> : null}
                  <strong>{up.name || '#' + up.productId}</strong>
                </div>
              ) : <p className="bpr-muted">{t('offer.wcPick')}</p>}
              <WcSearchList t={t} simpleOnly selectedId={up.productId} onPick={(product) => set({ source: 'woocommerce', productId: product.id, name: product.name, imageUrl: product.imageUrl || '' })} />
              <MoneyField label={t('upsell.special')} help={t('upsell.specialHelp')} value={up.price} onChange={(price) => set({ price })} />
            </div>
          ) : (
            <>
              <TextField label={t('offer.productName')} value={up.name} maxLength={120} onChange={(name) => set({ name })} />
              <div className="bpr-two">
                <MoneyField label={t('offer.price')} value={up.price} onChange={(price) => set({ price })} />
                <MoneyField label={t('offer.compareAt')} value={up.compareAt} onChange={(compareAt) => set({ compareAt })} />
              </div>
              <ImageField t={t} label={t('offer.image')} value={up.imageUrl} onChange={(imageUrl) => set({ imageUrl })} />
            </>
          )}
          <label className="bpr-field">
            <span>{t('upsell.minutes')}</span>
            <select value={String(up.minutes)} onChange={(event) => set({ minutes: Number(event.target.value) })}>
              {[15, 30, 60, 1440].map((minutes) => <option key={minutes} value={minutes}>{t('upsell.min' + minutes)}</option>)}
            </select>
          </label>
          {stats ? (
            <p className="bpr-help">{t('upsell.stats').replace('{taken}', String(stats.taken)).replace('{declined}', String(stats.declined))}</p>
          ) : null}
        </>
      ) : null}
    </>
  );
}

function OfferFields({ t, offer, onChange, afterProduct, pageId }) {
  const price = Number(offer.price) || 0;
  const isWc = offer.source === 'woocommerce';
  const isMulti = Boolean(offer.multi);
  function setMulti(multi) {
    if (!isWc) {
      const written = Array.isArray(offer.customItems) ? offer.customItems : [];
      if (multi) {
        // Start the list with the product already written.
        const start = written.length ? written : [newCustomItem({
          name: offer.productName || '', price: Number(offer.price) || 0, regularPrice: Number(offer.compareAt) || 0, imageUrl: offer.imageUrl || '', selected: true,
        })];
        onChange({ ...offer, multi: true, customItems: start });
        return;
      }
      const one = written[0];
      onChange({ ...offer, multi: false, ...(one ? { productName: one.name, price: one.price, compareAt: one.regularPrice, imageUrl: one.imageUrl || '' } : {}) });
      return;
    }
    const items = Array.isArray(offer.items) ? offer.items : [];
    if (multi) {
      // Start the list with the product already chosen.
      const start = items.length || !(offer.productId > 0) ? items : [{
        productId: offer.productId, variationId: offer.variationId || 0, selected: true,
        name: offer.productName, price: offer.price, imageUrl: offer.imageUrl, available: true,
      }];
      onChange({ ...withItems(offer, start), multi: true });
      return;
    }
    const first = items[0];
    onChange({ ...offer, multi: false, ...(first ? { productName: first.name, price: first.price, imageUrl: first.imageUrl || '', wc: null } : {}) });
  }
  const tiers = Array.isArray(offer.tiers) ? offer.tiers : [];
  function setTier(index, partial) {
    onChange({ ...offer, tiers: tiers.map((tier, i) => (i === index ? { ...tier, ...partial } : tier)) });
  }
  // Add-ons: a list (up to 3). Older pages have one in offer.bump.
  const bumps = Array.isArray(offer.bumps) && offer.bumps.length ? offer.bumps : [offer.bump || { enabled: false }];
  function setBumps(list) {
    onChange({ ...offer, bumps: list, bump: list[0] });
  }
  return (
    <div className="bpr-form-stack">
      <fieldset className="bpr-source">
        <legend>{t('offer.source')}</legend>
        <label>
          <input type="radio" name="bpr-offer-source" checked={!isWc} onChange={() => onChange({ ...offer, source: 'custom', productId: 0, variationId: 0 })} />
          {' '}{t('offer.sourceCustom')}
        </label>
        <label>
          <input type="radio" name="bpr-offer-source" checked={isWc} onChange={() => onChange({ ...offer, source: 'woocommerce' })} />
          {' '}{t('offer.sourceWc')}
        </label>
      </fieldset>
      <Switch checked={isMulti} label={t('offer.multi')} onChange={setMulti} />
      {isMulti && !isWc ? (
        <CustomItemList t={t} offer={offer} onChange={onChange} />
      ) : isMulti ? (
        <WcItemList t={t} offer={offer} onChange={onChange} />
      ) : isWc ? (
        <>
          <WcProductPicker t={t} offer={offer} onChange={onChange} />
          <More title={t('offer.displayTitle')} open={offer.gallery === false || offer.stockHint}>
            <Switch checked={offer.gallery !== false} label={t('offer.gallery')} onChange={(gallery) => onChange({ ...offer, gallery })} />
            <Switch checked={Boolean(offer.stockHint)} label={t('offer.stockHint')} onChange={(stockHint) => onChange({ ...offer, stockHint })} />
            {offer.stockHint ? (
              <label className="bpr-field">
                <span>{t('offer.stockHintMax')}</span>
                <input type="number" min="1" max="50" value={offer.stockHintMax || 10} onChange={(event) => onChange({ ...offer, stockHintMax: Math.max(1, Math.min(50, Number(event.target.value) || 10)) })} />
              </label>
            ) : null}
            <p className="bpr-help">{t('offer.stockHintHelp')}</p>
          </More>
          {afterProduct}
        </>
      ) : (
        <>
          <TextField label={t('offer.productName')} value={offer.productName} maxLength={180} onChange={(productName) => onChange({ ...offer, productName })} />
          <div className="bpr-two">
            <MoneyField label={t('offer.price')} value={offer.price} onChange={(value) => onChange({ ...offer, price: value })} />
            <MoneyField label={t('offer.compareAt')} help={t('offer.compareHelp')} value={offer.compareAt} onChange={(value) => onChange({ ...offer, compareAt: value })} />
          </div>
        </>
      )}
      {isWc ? null : (
        <ImageField t={t} label={t('offer.image')} value={offer.imageUrl} onChange={(imageUrl) => onChange({ ...offer, imageUrl })} />
      )}
      <More title={t('offer.tiersTitle')} open={tiers.length > 0}>
        <p className="bpr-muted">{t(isMulti ? 'offer.tiersHelpMulti' : 'offer.tiersHelp')}</p>
        {tiers.map((tier, index) => (
          <div className="bpr-tier-edit" key={index}>
            <label className="bpr-field">
              <span>{t('offer.tierQty')}</span>
              <input type="number" min="2" max="10" value={tier.qty} onChange={(event) => setTier(index, { qty: Math.max(2, Math.min(10, Number(event.target.value) || 2)) })} />
            </label>
            <MoneyField label={t('offer.tierDiscount')} value={tier.discount} onChange={(value) => setTier(index, { discount: value })} />
            <IconButton icon="trash" label={t('offer.tierRemove')} onClick={() => onChange({ ...offer, tiers: tiers.filter((_, i) => i !== index) })} />
            {isMulti ? null : <small className="bpr-help">{t('offer.tierPays').replace('{n}', String(tier.qty)).replace('{total}', money(Math.max(0, price * tier.qty - (Number(tier.discount) || 0))))}</small>}
          </div>
        ))}
        {tiers.length < 4 ? (
          <button type="button" className="bpr-add-row" onClick={() => onChange({ ...offer, tiers: tiers.concat({ qty: Math.min(10, (tiers.length ? Number(tiers[tiers.length - 1].qty) : 1) + 1), discount: 0 }) })}>
            <Icon name="plus" size={16} /> {t('offer.tierAdd')}
          </button>
        ) : null}
      </More>
      <More title={t('offer.bumpTitle')} open={bumps.some((item) => item.enabled)}>
        <p className="bpr-muted">{t('offer.bumpHelp')}</p>
        {bumps.map((bump, index) => (
          <BumpFields
            key={index}
            t={t}
            index={index}
            bump={bump}
            isWc={isWc}
            onChange={(next) => setBumps(bumps.map((item, i) => (i === index ? next : item)))}
            onRemove={bumps.length > 1 ? () => setBumps(bumps.filter((_, i) => i !== index)) : null}
          />
        ))}
        {bumps.length < 3 && bumps.every((item) => item.enabled) ? (
          <button type="button" className="bpr-add-row" onClick={() => setBumps(bumps.concat({ enabled: true, source: 'custom', productId: 0, name: '', price: 0, imageUrl: '', checkedDefault: false }))}>
            <Icon name="plus" size={16} /> {t('offer.bumpAdd')}
          </button>
        ) : null}
      </More>
      <More title={t('upsell.title')} open={Boolean(offer.upsell && offer.upsell.enabled)}>
        <UpsellFields t={t} offer={offer} isWc={isWc} pageId={pageId} onChange={onChange} />
      </More>
    </div>
  );
}

/**
 * An advance on cash on delivery: the delivery charge or a set amount, sent by
 * bKash or Nagad before the order is accepted. The courier collects the rest.
 */
function AdvanceFields({ t, checkout, settings, onChange, onSetup }) {
  const advance = checkout.advance || { mode: 'off', amount: 0, who: 'all' };
  const on = advance.mode && advance.mode !== 'off';
  const set = (partial) => onChange({ ...checkout, advance: { ...advance, ...partial } });
  const gateways = (settings && settings.gateways) || {};
  // A wallet buyers can send to: turned on, with a number (as on the page).
  const ready = ['manual_bkash', 'manual_nagad'].some((id) => gateways[id] && gateways[id].enabled && walletNumberOk(gateways[id].number));
  return (
    <div className="bpr-group">
      <h3>{t('advance.title')}</h3>
      <p className="bpr-help">{t('advance.help')}</p>
      <Switch checked={on} label={t('advance.on')} onChange={(value) => set({ mode: value ? 'delivery' : 'off' })} />
      {on ? (
        <>
          <span className="bpr-ed-label">{t('advance.how')}</span>
          <Choice label={t('advance.how')} value={advance.mode} onChange={(mode) => set({ mode })} options={[
            ['delivery', t('advance.delivery')],
            ['fixed', t('advance.fixed')],
          ]} />
          {advance.mode === 'fixed' ? <MoneyField label={t('advance.amount')} value={advance.amount} onChange={(amount) => set({ amount })} /> : null}
          <span className="bpr-ed-label">{t('advance.who')}</span>
          <Choice label={t('advance.who')} value={advance.who || 'all'} onChange={(who) => set({ who })} options={[
            ['all', t('advance.whoAll')],
            ['outside', t('advance.whoOutside')],
            ['risky', t('advance.whoRisky')],
          ]} />
          <p className="bpr-help">{t('advance.whoHelp.' + (advance.who || 'all'))}</p>
          {ready ? null : (
            <p className="bpr-pay-issue">
              <Icon name="alert" size={14} /> {t('advance.noWallet')}{' '}
              <button type="button" className="bpr-text-btn" onClick={onSetup}>{t('checkout.setup')}</button>
            </p>
          )}
        </>
      ) : null}
    </div>
  );
}

/**
 * A discount for paying the whole amount now (bKash, Nagad or online), taken off
 * the products. The page shows "Save ..." beside those payment methods.
 */
function PrepaidFields({ t, checkout, onChange }) {
  const rule = checkout.prepaid || { type: 'off', amount: 0 };
  const on = rule.type && rule.type !== 'off';
  const set = (partial) => onChange({ ...checkout, prepaid: { ...rule, ...partial } });
  const prepaidOn = (checkout.payments || []).some((method) => ['manual_bkash', 'manual_nagad', 'sslcommerz'].includes(method));
  return (
    <div className="bpr-group">
      <h3>{t('prepaid.title')}</h3>
      <p className="bpr-help">{t('prepaid.help')}</p>
      <Switch checked={on} label={t('prepaid.on')} onChange={(value) => set(value ? { type: 'fixed', amount: Number(rule.amount) || 50 } : { type: 'off' })} />
      {on ? (
        <>
          <Choice label={t('prepaid.kind')} value={rule.type} onChange={(type) => set({ type, amount: type === 'percent' ? Math.min(50, Number(rule.amount) || 5) : Number(rule.amount) || 50 })} options={[
            ['fixed', t('prepaid.fixed')],
            ['percent', t('prepaid.percent')],
          ]} />
          {rule.type === 'percent' ? (
            <label className="bpr-field">
              <span>{t('prepaid.percentLabel')}</span>
              <input type="number" min="1" max="50" value={rule.amount} onChange={(event) => set({ amount: Math.max(0, Math.min(50, Number(event.target.value) || 0)) })} />
            </label>
          ) : (
            <MoneyField label={t('prepaid.amount')} value={rule.amount} onChange={(amount) => set({ amount })} />
          )}
          {prepaidOn ? null : <p className="bpr-pay-issue"><Icon name="alert" size={14} /> {t('prepaid.noMethod')}</p>}
        </>
      ) : null}
    </div>
  );
}

/** Where the buyer lands after ordering. */
function ThanksFields({ t, checkout, onChange }) {
  const thanks = checkout.thanks || { mode: 'same', pageId: 0 };
  const mode = thanks.mode || 'same';
  const [pages, setPages] = useState(null);
  const set = (partial) => onChange({ ...checkout, thanks: { ...thanks, ...partial } });
  useEffect(() => {
    if (mode !== 'page' || pages !== null) return;
    api('wp-pages').then((data) => setPages(data.items || [])).catch(() => setPages([]));
  }, [mode, pages]);
  const missing = mode === 'page' && pages !== null && !pages.some((item) => item.id === thanks.pageId);
  return (
    <div className="bpr-ed-field">
      <label className="bpr-field">
        <span>{t('checkout.thanks')}</span>
        <select value={mode} onChange={(event) => set({ mode: event.target.value })}>
          <option value="same">{t('checkout.thanksSame')}</option>
          <option value="separate">{t('checkout.thanksSeparate')}</option>
          <option value="page">{t('checkout.thanksPage')}</option>
        </select>
      </label>
      {mode === 'page' ? (
        <label className="bpr-field">
          <span>{t('checkout.thanksPick')}</span>
          <select value={missing ? 0 : thanks.pageId || 0} onChange={(event) => set({ pageId: Number(event.target.value) })}>
            <option value={0}>{pages === null ? t('common.loading') : t('checkout.thanksNone')}</option>
            {(pages || []).map((item) => <option key={item.id} value={item.id}>{item.title}</option>)}
          </select>
        </label>
      ) : null}
      <p className="bpr-help">{t(mode === 'page' ? 'checkout.thanksPageHelp' : 'checkout.thanksHelp')}</p>
    </div>
  );
}

function CheckoutFields({ t, checkout, settings, onChange, onSetup }) {
  const customs = Array.isArray(checkout.customFields) ? checkout.customFields : [];
  const order = Array.isArray(checkout.fieldOrder) && checkout.fieldOrder.length
    ? checkout.fieldOrder
    : ['name', 'phone', 'email', 'area', 'address', 'note'].concat(customs.map((item) => item.id));
  function move(key, direction) {
    const from = order.indexOf(key);
    const to = from + direction;
    if (from < 0 || to < 0 || to >= order.length) return;
    const next = order.slice();
    next.splice(to, 0, next.splice(from, 1)[0]);
    onChange({ ...checkout, fieldOrder: next });
  }
  function setCustom(id, partial) {
    onChange({ ...checkout, customFields: customs.map((item) => (item.id === id ? { ...item, ...partial } : item)) });
  }
  function addCustom() {
    const id = 'c_' + Math.random().toString(36).slice(2, 8);
    onChange({
      ...checkout,
      customFields: customs.concat({ id, label: t('checkout.customNew'), type: 'text', options: [], required: false }),
      fieldOrder: order.concat(id),
    });
  }
  function removeCustom(id) {
    onChange({ ...checkout, customFields: customs.filter((item) => item.id !== id), fieldOrder: order.filter((key) => key !== id) });
  }
  function setField(key, partial) {
    const field = checkout.fields[key];
    const next = { ...field, ...partial };
    if (!next.enabled) next.required = false;
    onChange({ ...checkout, fields: { ...checkout.fields, [key]: next } });
  }

  function togglePayment(method, on) {
    const payments = on ? checkout.payments.concat(method) : checkout.payments.filter((item) => item !== method);
    onChange({ ...checkout, payments: payments.length ? payments : ['cod'] });
  }

  function movePayment(method, direction) {
    const index = checkout.payments.indexOf(method);
    const next = index + direction;
    if (index < 0 || next < 0 || next >= checkout.payments.length) return;
    const payments = checkout.payments.slice();
    const [item] = payments.splice(index, 1);
    payments.splice(next, 0, item);
    onChange({ ...checkout, payments });
  }

  const ordered = checkout.payments.concat(METHODS.filter((method) => !checkout.payments.includes(method)));

  return (
    <div className="bpr-form-stack">
      <div className="bpr-group">
        <h3>{t('checkout.fields')}</h3>
        <p className="bpr-help">{t('checkout.fieldsHelp')}</p>
        <div className="bpr-rows">
          <div className="bpr-row bpr-row-head" aria-hidden="true">
            <span />
            <span>{t('checkout.show')}</span>
            <span>{t('checkout.required')}</span>
          </div>
          {order.map((key, index) => {
            const arrows = (
              <span className="bpr-move">
                <IconButton icon="up" label={t('checkout.moveUp')} disabled={index === 0} onClick={() => move(key, -1)} />
                <IconButton icon="down" label={t('checkout.moveDown')} disabled={index === order.length - 1} onClick={() => move(key, 1)} />
              </span>
            );
            const custom = customs.find((item) => item.id === key);
            if (custom) {
              return (
                <div key={key} className="bpr-row bpr-row-custom">
                  <span className="bpr-row-name">
                    <span className="bpr-row-title">
                      <b>{t('checkout.customLabel')}</b>
                    </span>
                    <span className="bpr-row-edit">
                      <input type="text" aria-label={t('checkout.customLabel')} value={custom.label} maxLength={60} onChange={(event) => setCustom(key, { label: event.target.value })} />
                      <span className="bpr-row-tools">
                        {arrows}
                        <IconButton icon="trash" label={t('checkout.customRemove')} danger onClick={() => removeCustom(key)} />
                      </span>
                    </span>
                    <select aria-label={t('checkout.customType')} value={custom.type} onChange={(event) => setCustom(key, { type: event.target.value })}>
                      {['text', 'textarea', 'select', 'date'].map((type) => <option key={type} value={type}>{t('checkout.type.' + type)}</option>)}
                    </select>
                    {custom.type === 'select' ? (
                      <textarea aria-label={t('checkout.customOptions')} placeholder={t('checkout.customOptions')} rows={3} value={(custom.options || []).join('\n')} onChange={(event) => setCustom(key, { options: event.target.value.split('\n') })} />
                    ) : null}
                  </span>
                  <span className="bpr-muted bpr-row-always">{t('checkout.always')}</span>
                  <Switch checked={Boolean(custom.required)} onChange={(required) => setCustom(key, { required })} label={<span className="bpr-sr">{t('checkout.required')} {custom.label}</span>} />
                </div>
              );
            }
            const parts = key === 'area' ? ['division', 'district', 'upazila'] : [key];
            return (
              <div key={key} className={key === 'area' ? 'bpr-row-group' : ''}>
                {key === 'area' ? <div className="bpr-row-group-head"><strong>{t('checkout.area')}</strong>{arrows}</div> : null}
                {parts.map((part) => {
                  const field = checkout.fields[part];
                  const locked = part === 'name' || part === 'phone';
                  return (
                    <div key={part} className="bpr-row">
                      <span className="bpr-row-name">
                        <span className="bpr-row-title">
                          <b>{t('field.' + part)}</b>
                          {locked ? <small>{t('checkout.always')}</small> : null}
                        </span>
                        <span className="bpr-row-edit">
                          <input type="text" aria-label={t('checkout.labelFor').replace('{field}', t('field.' + part))} placeholder={t('field.' + part)} value={field.label || ''} maxLength={60} onChange={(event) => setField(part, { label: event.target.value })} />
                          {key !== 'area' ? <span className="bpr-row-tools">{arrows}</span> : null}
                        </span>
                      </span>
                      <Switch checked={field.enabled} disabled={locked} onChange={(enabled) => setField(part, { enabled })} label={<span className="bpr-sr">{t('checkout.show')} {t('field.' + part)}</span>} />
                      <Switch checked={field.required} disabled={locked || !field.enabled} onChange={(required) => setField(part, { required })} label={<span className="bpr-sr">{t('checkout.required')} {t('field.' + part)}</span>} />
                    </div>
                  );
                })}
              </div>
            );
          })}
        </div>
        {customs.length < 5 ? (
          <button type="button" className="bpr-add-row" onClick={addCustom}>
            <Icon name="plus" size={16} /> {t('checkout.customAdd')}
          </button>
        ) : null}
      </div>

      <div className="bpr-group">
        <h3>{t('checkout.payments')}</h3>
        <p className="bpr-help">{t('checkout.paymentsHelp')}</p>
        <div className="bpr-pay-list">
          {ordered.map((method) => {
            const on = checkout.payments.includes(method);
            const index = checkout.payments.indexOf(method);
            const issue = on ? gatewayIssue(method, settings) : '';
            return (
              <div key={method} className={`bpr-pay-row${on ? ' is-on' : ''}`}>
                <Switch checked={on} onChange={(value) => togglePayment(method, value)} label={<strong>{t('pay.' + method)}</strong>} />
                {on && index === 0 ? <em className="bpr-tag">{t('checkout.default')}</em> : null}
                {on ? (
                  <span className="bpr-pay-tools">
                    <IconButton icon="up" label={t('editor.up')} disabled={index === 0} onClick={() => movePayment(method, -1)} />
                    <IconButton icon="down" label={t('editor.down')} disabled={index === checkout.payments.length - 1} onClick={() => movePayment(method, 1)} />
                  </span>
                ) : null}
                {issue ? (
                  <p className="bpr-pay-issue">
                    <Icon name="alert" size={14} /> {t('checkout.notReady')}{' '}
                    <button type="button" className="bpr-text-btn" onClick={onSetup}>{t('checkout.setup')}</button>
                  </p>
                ) : null}
              </div>
            );
          })}
        </div>
      </div>

      <AdvanceFields t={t} checkout={checkout} settings={settings} onChange={onChange} onSetup={onSetup} />
      <PrepaidFields t={t} checkout={checkout} onChange={onChange} />

      <Switch
        checked={Boolean(checkout.coupon)}
        label={t('checkout.coupon')}
        onChange={(coupon) => onChange({ ...checkout, coupon })}
      />
      <p className="bpr-help">{t('checkout.couponHelp')}</p>
      <ThanksFields t={t} checkout={checkout} onChange={onChange} />
      <TextField label={t('checkout.assurance')} help={t('checkout.assuranceHelp')} value={checkout.assurance || ''} maxLength={120} onChange={(assurance) => onChange({ ...checkout, assurance })} />
      <TextField label={t('checkout.note')} help={t('checkout.noteHelp')} value={checkout.deliveryNote} multiline maxLength={300} onChange={(deliveryNote) => onChange({ ...checkout, deliveryNote })} />

      <More title={t('checkout.moreLook')} open={checkout.multiStep}>
      <div className="bpr-group">
        <h3>{t('checkout.summary')}</h3>
        <Choice label={t('checkout.summary')} value={checkout.summaryPosition} onChange={(summaryPosition) => onChange({ ...checkout, summaryPosition })} options={[
          ['left', t('checkout.left')],
          ['right', t('checkout.right')],
          ['bottom', t('checkout.bottom')],
        ]} />
      </div>

      <div className="bpr-group">
        <h3>{t('checkout.trust')}</h3>
        <p className="bpr-help">{t('checkout.trustHelp')}</p>
        <div className="bpr-chips">
          {['secure', 'cod', 'delivery'].map((badge) => {
            const on = checkout.trustBadges.includes(badge);
            return (
              <button key={badge} type="button" aria-pressed={on} className={`bpr-chip-toggle${on ? ' is-on' : ''}`} onClick={() => onChange({
                ...checkout,
                trustBadges: on ? checkout.trustBadges.filter((item) => item !== badge) : checkout.trustBadges.concat(badge),
              })}>{t('trust.' + badge)}</button>
            );
          })}
        </div>
      </div>

      <Switch
        checked={Boolean(checkout.multiStep)}
        label={t('checkout.multiStep')}
        onChange={(multiStep) => onChange({ ...checkout, multiStep })}
      />
      <p className="bpr-help">{t('checkout.multiStepHelp')}</p>
      </More>
    </div>
  );
}

function PageMetaFields({ t, page, focus = 0, onChange, onDelete }) {
  const slugInput = useRef(null);
  // After the section above has opened.
  useEffect(() => {
    if (focus > 0) {
      const timer = window.setTimeout(() => {
        slugInput.current?.focus();
        slugInput.current?.select();
      }, 0);
      return () => window.clearTimeout(timer);
    }
    return undefined;
  }, [focus]);
  const suffix = page.slug + '/';
  const base = page.link && page.link.endsWith(suffix)
    ? page.link.slice(0, page.link.length - suffix.length)
    : window.location.origin + '/offer/';
  return (
    <div className="bpr-form-stack">
      <Field label={t('editor.slug')} help={t('editor.slugHelp')}>
        <span className="bpr-slug">
          <span className="bpr-slug-base">{readableUrl(base).replace(/^https?:\/\//, '')}</span>
          <input ref={slugInput} type="text" value={readableUrl(page.slug)} onChange={(event) => onChange({ slug: event.target.value.replace(/\s+/g, '-').toLowerCase() })} />
        </span>
      </Field>
      <div className="bpr-ed-field">
        <span className="bpr-ed-label">{t('editor.language')}</span>
        <Choice label={t('editor.language')} value={page.language} onChange={(language) => onChange({ language })} options={[
          ['bn', t('settings.bangla')],
          ['en', t('settings.english')],
        ]} />
        <p className="bpr-help">{t('editor.languageHelp')}</p>
      </div>
      <div className="bpr-ed-field">
        <span className="bpr-ed-label">{t('editor.motion')}</span>
        <Choice label={t('editor.motion')} value={page.motion === 'lively' ? 'lively' : 'simple'} onChange={(motion) => onChange({ motion })} options={[
          ['simple', t('editor.motion.simple')],
          ['lively', t('editor.motion.lively')],
        ]} />
        <p className="bpr-help">{t('editor.motionHelp')}</p>
      </div>
      <div className="bpr-ed-field">
        <span className="bpr-ed-label">{t('editor.status')}</span>
        <Choice label={t('editor.status')} value={page.status} onChange={(value) => onChange({ status: value })} options={[
          ['draft', t('pages.draft')],
          ['publish', t('pages.published')],
        ]} />
        <p className="bpr-help">{t('editor.statusHelp')}</p>
      </div>
      <div className="bpr-danger">
        <h3>{t('editor.danger')}</h3>
        <p className="bpr-help">{t('editor.dangerHelp')}</p>
        <button type="button" className="bpr-btn-danger bpr-btn-icon" onClick={onDelete}><Icon name="trash" size={16} /> {t('pages.delete')}</button>
      </div>
    </div>
  );
}

function PageSeoFields({ t, page, onChange }) {
  const seo = page.seo || { title: '', description: '', imageUrl: '' };
  return (
    <div className="bpr-form-stack">
      <TextField label={t('seo.title')} help={t('seo.titleHelp')} value={seo.title} maxLength={70} onChange={(title) => onChange({ seo: { ...seo, title } })} />
      <TextField label={t('seo.description')} help={t('seo.descriptionHelp')} value={seo.description} multiline maxLength={200} onChange={(description) => onChange({ seo: { ...seo, description } })} />
      <ImageField t={t} label={t('seo.image')} value={seo.imageUrl} onChange={(imageUrl) => onChange({ seo: { ...seo, imageUrl } })} />
    </div>
  );
}

function PageAbFields({ t, page, onChange }) {
  const ab = page.ab || { enabled: false, split: 50, sections: [] };
  function setAb(partial) {
    onChange({ ab: { ...ab, ...partial } });
  }
  function copyVariantB() {
    const clone = (page.sections || [])
      .filter((section) => section.type !== 'order_form')
      .map((section) => ({
        ...section,
        id: 'ab_' + Math.random().toString(36).slice(2, 10),
        props: { ...(section.props || {}) },
      }));
    setAb({ enabled: true, sections: clone });
  }
  return (
    <div className="bpr-form-stack">
      <p className="bpr-muted">{t('ab.help')}</p>
      <Switch checked={Boolean(ab.enabled)} label={t('ab.enable')} onChange={(enabled) => setAb({ enabled })} />
      {ab.enabled ? (
        <>
          <Field label={t('ab.split')} help={t('ab.splitHelp')}>
            <input type="number" min="10" max="90" value={ab.split || 50} onChange={(event) => setAb({ split: Number(event.target.value) || 50 })} />
          </Field>
          <p className="bpr-muted">{t('ab.sections').replace('{n}', String((ab.sections || []).length))}</p>
          <button type="button" className="bpr-btn-ghost" onClick={copyVariantB}>{t('ab.copy')}</button>
        </>
      ) : null}
    </div>
  );
}

function ColorFields({ t, tokens, onChange }) {
  const brand = (window.bepariBoot && window.bepariBoot.tokens && window.bepariBoot.tokens.color) || {};
  const on = Boolean(tokens && tokens.enabled);
  const colors = on ? tokens.color || {} : brand;

  function setColor(key, value) {
    onChange({ enabled: true, color: { ...colors, [key]: value.toUpperCase() } });
  }

  return (
    <div className="bpr-form-stack">
      <Switch checked={on} label={t('editor.customColors')} onChange={(value) => onChange(value ? { enabled: true, color: { ...brand, ...((tokens && tokens.color) || {}) } } : null)} />
      {on ? (
        <>
          {COLOR_GROUPS.map(([groupKey, keys]) => (
            <div key={groupKey} className="bpr-group">
              <h3>{t(groupKey)}</h3>
              <div className="bpr-colors">
                {keys.map((key) => (
                  <label key={key} className="bpr-color-row">
                    <input type="color" value={colors[key] || '#000000'} onChange={(event) => setColor(key, event.target.value)} />
                    <span>
                      <strong>{t('brand.' + key)}</strong>
                      <small>{colors[key]}</small>
                    </span>
                  </label>
                ))}
              </div>
            </div>
          ))}
          <button type="button" className="bpr-btn-ghost" onClick={() => onChange({ enabled: true, color: { ...brand } })}>{t('editor.resetColors')}</button>
        </>
      ) : (
        <div className="bpr-swatches" aria-hidden="true">
          {['brand', 'accent', 'canvas', 'text'].map((key) => <i key={key} style={{ background: brand[key] }} />)}
        </div>
      )}
    </div>
  );
}
