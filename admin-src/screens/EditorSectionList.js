import { useEffect, useRef, useState } from '@wordpress/element';
import { api } from '../api';
import { Button } from '../ui';
import { Icon, IconButton, SECTION_ICONS, summaryOf } from './editorShared';

const SINGLE = ['order_form', 'whatsapp', 'proof', 'call_button'];
// These show nowhere in the flow of the page, so "scrolled to it" means nothing.
const NO_REACH = ['order_form', 'whatsapp', 'proof'];

export function EditorSectionList({
  t,
  page,
  selectedId,
  onOpen,
  onToggle,
  onDuplicate,
  onRemove,
  onRename,
  onReorder,
  onAdd,
  onOpenSettings,
}) {
  const dragRef = useRef(-1);
  const [over, setOver] = useState(-1);
  const sections = page.sections;
  const [reach, setReach] = useState(null);
  const [renaming, setRenaming] = useState('');
  const [draft, setDraft] = useState('');
  const clickTimer = useRef(0);

  // One click opens the section; a double click renames it instead, so the open waits a moment.
  function openSoon(id) {
    window.clearTimeout(clickTimer.current);
    clickTimer.current = window.setTimeout(() => onOpen(id), 220);
  }
  function startRename(item) {
    window.clearTimeout(clickTimer.current);
    setDraft(item.name || '');
    setRenaming(item.id);
  }
  function finishRename(item, save) {
    setRenaming('');
    if (save && draft.trim() !== (item.name || '')) {
      onRename(item.id, draft.trim());
    }
  }
  useEffect(() => () => window.clearTimeout(clickTimer.current), []);

  // How far visitors scrolled over the last 30 days; empty until the page has had visits.
  useEffect(() => {
    if (!page.id) return undefined;
    let cancelled = false;
    api('reach?page_id=' + page.id + '&range=30')
      .then((data) => {
        if (!cancelled) setReach(data);
      })
      .catch(() => {});
    return () => {
      cancelled = true;
    };
  }, [page.id]);
  const showReach = reach && reach.visits >= 5;

  return (
    <div className="bpr-panel-view bpr-editor-sections">
      <div className="bpr-panel-head">
        <h2>{t('editor.sections')}</h2>
        <p className="bpr-muted">{t('editor.contentHelp')}</p>
      </div>
      <div className="bpr-panel-body">
        <button type="button" className="bpr-settings-entry" onClick={onOpenSettings}>
          <span className="bpr-block-icon"><Icon name="tag" /></span>
          <span className="bpr-block-text">
            <strong>{t('editor.pageSettings')}</strong>
            <small>{t('editor.settingsEntryHint')}</small>
          </span>
          <Icon name="chevron" size={16} />
        </button>
        {sections.length === 0 ? <p className="bpr-muted">{t('editor.emptyContent')}</p> : null}
        {showReach ? <p className="bpr-reach-note">{t('reach.note').replace('{n}', String(reach.visits))}</p> : null}
        <ol className="bpr-blocks">
          {sections.map((item, index) => (
            <li
              key={item.id}
              className={`bpr-block bpr-section-row${item.hidden ? ' is-hidden' : ''}${over === index ? ' is-over' : ''}${selectedId === item.id ? ' is-active' : ''}`}
              draggable
              onDragStart={(event) => {
                dragRef.current = index;
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', String(index));
              }}
              onDragOver={(event) => {
                event.preventDefault();
                if (over !== index) setOver(index);
              }}
              onDragLeave={() => setOver(-1)}
              onDrop={(event) => {
                event.preventDefault();
                onReorder(dragRef.current, index);
                dragRef.current = -1;
                setOver(-1);
              }}
              onDragEnd={() => {
                dragRef.current = -1;
                setOver(-1);
              }}
            >
              <span className="bpr-grip" title={t('editor.dragHint')}><Icon name="grip" size={16} /></span>
              {renaming === item.id ? (
                <div className="bpr-block-main is-renaming">
                  <span className="bpr-block-icon"><Icon name={SECTION_ICONS[item.type]} /></span>
                  <input
                    className="bpr-rename"
                    type="text"
                    autoFocus
                    maxLength={60}
                    value={draft}
                    placeholder={t('section.' + item.type)}
                    aria-label={t('prop.sectionName')}
                    onChange={(event) => setDraft(event.target.value)}
                    onBlur={() => finishRename(item, true)}
                    onKeyDown={(event) => {
                      if (event.key === 'Enter') finishRename(item, true);
                      if (event.key === 'Escape') finishRename(item, false);
                    }}
                  />
                </div>
              ) : (
              <button type="button" className="bpr-block-main" title={t('editor.renameHint')} onClick={() => openSoon(item.id)} onDoubleClick={() => startRename(item)}>
                <span className="bpr-block-icon"><Icon name={SECTION_ICONS[item.type]} /></span>
                <span className="bpr-block-text">
                  <strong>
                    {item.name || t('section.' + item.type)}
                    {item.name ? <em className="bpr-tag">{t('section.' + item.type)}</em> : null}
                    {item.hidden ? <em className="bpr-tag">{t('editor.hiddenTag')}</em> : null}
                    {!item.hidden && item.style && (item.style.show === 'mobile' || item.style.show === 'desktop')
                      ? <em className="bpr-tag">{t('look.show.' + item.style.show)}</em>
                      : null}
                  </strong>
                  <small>{summaryOf(item, t)}</small>
                  {showReach && !item.hidden && !NO_REACH.includes(item.type) ? (
                    <span className="bpr-reach" title={t('reach.pct').replace('{p}', String((reach.sections[item.id] || {}).percent || 0))}>
                      <i style={{ width: ((reach.sections[item.id] || {}).percent || 0) + '%' }} />
                      <b>{t('reach.pct').replace('{p}', String((reach.sections[item.id] || {}).percent || 0))}</b>
                    </span>
                  ) : null}
                </span>
              </button>
              )}
              <span className="bpr-block-tools">
                <IconButton icon="up" label={t('editor.up')} disabled={index === 0} onClick={() => onReorder(index, index - 1)} />
                <IconButton icon="down" label={t('editor.down')} disabled={index === sections.length - 1} onClick={() => onReorder(index, index + 1)} />
                {SINGLE.includes(item.type) ? null : (
                  <IconButton icon="copy" label={t('editor.duplicateSection')} onClick={() => onDuplicate(item.id)} />
                )}
                <IconButton icon="trash" danger label={t('editor.deleteSection')} onClick={() => onRemove(item.id)} />
                <IconButton
                  icon={item.hidden ? 'eyeOff' : 'eye'}
                  label={item.hidden ? t('editor.showSection') : t('editor.hideSection')}
                  onClick={() => onToggle(item.id)}
                />
              </span>
            </li>
          ))}
        </ol>
        <Button variant="secondary" size="sm" className="bpr-add-block" onClick={onAdd}>
          {t('editor.add')}
        </Button>
      </div>
    </div>
  );
}