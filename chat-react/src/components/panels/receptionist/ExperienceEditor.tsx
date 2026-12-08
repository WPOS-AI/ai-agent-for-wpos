/* ── Visual editor for an experience ─────────────────────────────────
   A full-screen popup over the app: block library and layers on the left,
   the live preview in the middle at desktop / tablet / phone width, and the
   selected block's settings on the right. The same block tree WPOS writes,
   edited by hand. Saving goes through the same validator as WPOS, so the
   editor can never save a shape the site would refuse.

   Keys: ⌘S save · ⌘Z undo · ⇧⌘Z redo · ⌘D duplicate · Delete remove ·
   ↑/↓ select · ⌥↑/⌥↓ move · Esc close. */

import * as React from 'react';
import { createPortal } from 'react-dom';
import {
  AlertCircle, AlignJustify, AppWindow, ArrowDown, ArrowUp, Columns2, Copy, ExternalLink, FileText, GripVertical, Heading, Image,
  Layers, LayoutGrid, ListChecks, ListOrdered, MessageCircle, MessagesSquare, Minus, Monitor, MousePointerClick, MoveVertical,
  PanelRight, PanelTop, RefreshCw, Rows3, Search, Shapes, ShoppingBag, ShoppingCart, SlidersHorizontal, Smartphone, Sparkles,
  Square, SquareChevronDown, Tablet, Tag, TextCursorInput, Trash2, Type, Undo2, Redo2, X, Plus, Mic,
  type LucideIcon,
} from 'lucide-react';
import { receptionistApi, errorText, type BlockCatalog, type Experience, type Placement, type PropSpec } from '../../../services/receptionistApi';
import { useT } from '../../../i18n/react';
import { Button, C, Field, Input, Switch, TextArea, t11, t12, t13, t15, paint, safeHref } from './ui';
import {
  blockLabel, duplicateNode, getNode, insertChild, insertNear, isContainer, moveNode, moveTo, newBlock, removeNode, setProp,
  type Block, type Path,
} from './experienceTree';

const PLACEMENTS: { id: Placement; icon: LucideIcon }[] = [
  { id: 'inline', icon: AlignJustify }, { id: 'page', icon: FileText }, { id: 'floating', icon: MessageCircle },
  { id: 'sidebar', icon: PanelRight }, { id: 'modal', icon: AppWindow },
];
// Shown as JSON (advanced): their shape is explained by the catalog "about".
const JSON_TYPES = ['action', 'args', 'fields', 'columns', 'item_actions', 'condition', 'style'];

const ICONS: Record<string, LucideIcon> = {
  stack: Rows3, grid: LayoutGrid, card: Square, split: Columns2, tabs: PanelTop, steps: ListOrdered,
  heading: Heading, text: Type, image: Image, badge: Tag, divider: Minus, spacer: MoveVertical,
  choice: ListChecks, input: TextCursorInput, select: SquareChevronDown, range: SlidersHorizontal, search: Search,
  chat: MessagesSquare, answer: Sparkles, voice: Mic, results: ShoppingBag, cart: ShoppingCart, button: MousePointerClick,
};
const GROUPS: { id: string; types: string[] }[] = [
  { id: 'layout', types: ['stack', 'grid', 'card', 'split', 'tabs', 'steps'] },
  { id: 'content', types: ['heading', 'text', 'image', 'badge', 'divider', 'spacer'] },
  { id: 'inputs', types: ['choice', 'input', 'select', 'range', 'search'] },
  { id: 'ai', types: ['chat', 'answer', 'voice', 'results', 'cart'] },
  { id: 'actions', types: ['button'] },
];
const DEVICES = [
  { id: 'desktop', icon: Monitor, width: 0 },
  { id: 'tablet', icon: Tablet, width: 820 },
  { id: 'phone', icon: Smartphone, width: 390 },
] as const;
type Device = (typeof DEVICES)[number]['id'];
const BLOCK_MIME = 'application/x-wpos-block';

const iconFor = (type: string): LucideIcon => ICONS[type] ?? Shapes;
const title = (type: string) => type.charAt(0).toUpperCase() + type.slice(1);

/** "root.children[1].children[0].text: …" → [1, 0] (the block the problem is in). */
export function errorPath(line: string): Path | null {
  const m = /^root((?:\.children\[\d+\])*)/.exec(line);
  if (!m) return null;
  return [...m[1].matchAll(/\[(\d+)\]/g)].map((x) => Number(x[1]));
}

const same = (a: Path, b: Path | null) => !!b && a.length === b.length && a.every((v, i) => v === b[i]);
const typing = (el: EventTarget | null) => el instanceof HTMLElement && (/^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) || el.isContentEditable);

interface Snap { root: Block; name: string; placement: Placement }
interface Problem { path: Path | null; text: string }

/** Undo history. Typing in one field coalesces into one step. */
function useHistory(initial: Snap) {
  const [state, setState] = React.useState<{ past: Snap[]; now: Snap; future: Snap[] }>({ past: [], now: initial, future: [] });
  const last = React.useRef<{ key: string; at: number } | null>(null);
  const change = React.useCallback((next: Snap, key?: string) => {
    const t = Date.now();
    const merge = !!key && last.current?.key === key && t - last.current.at < 1200;
    last.current = key ? { key, at: t } : null;
    setState((s) => ({ past: merge ? s.past : [...s.past.slice(-99), s.now], now: next, future: [] }));
  }, []);
  const undo = React.useCallback(() => { last.current = null; setState((s) => (s.past.length ? { past: s.past.slice(0, -1), now: s.past[s.past.length - 1], future: [s.now, ...s.future] } : s)); }, []);
  const redo = React.useCallback(() => { last.current = null; setState((s) => (s.future.length ? { past: [...s.past, s.now], now: s.future[0], future: s.future.slice(1) } : s)); }, []);
  return { now: state.now, change, undo, redo, canUndo: state.past.length > 0, canRedo: state.future.length > 0 };
}

export function ExperienceEditor({ experience, catalog, onClose, onSaved }: {
  experience: Experience; catalog: BlockCatalog; onClose: () => void; onSaved: (e: Experience) => void;
}) {
  const { t } = useT();
  const initial: Snap = { root: experience.spec.root as Block, name: experience.name, placement: experience.spec.placement };
  const h = useHistory(initial);
  const { root, name, placement } = h.now;
  const [saved, setSaved] = React.useState<Snap>(initial);
  const [sel, setSel] = React.useState<Path>([]);
  const [busy, setBusy] = React.useState(false);
  const [problems, setProblems] = React.useState<Problem[]>([]);
  const [justSaved, setJustSaved] = React.useState(false);
  const [previewKey, setPreviewKey] = React.useState(0);
  const [previewLoading, setPreviewLoading] = React.useState(true);
  const [device, setDevice] = React.useState<Device>('desktop');
  const [leftTab, setLeftTab] = React.useState<'blocks' | 'layers'>('layers');
  const [query, setQuery] = React.useState('');
  const [drag, setDrag] = React.useState<Path | null>(null);
  const [dropAt, setDropAt] = React.useState<string | null>(null);
  const dialog = React.useRef<HTMLDivElement>(null);
  const tools = experience.tools ?? [];
  const dirty = JSON.stringify(h.now) !== JSON.stringify(saved);
  const selected = getNode(root, sel);

  const set = (patch: Partial<Snap>, key?: string) => h.change({ ...h.now, ...patch }, key);
  const apply = (r: { root: Block; path: Path }) => { set({ root: r.root }); setSel(r.path); };
  const remove = () => { if (sel.length) { set({ root: removeNode(root, sel) }); setSel(sel.slice(0, -1)); } };

  const save = React.useCallback(async () => {
    if (busy) return;
    setBusy(true); setProblems([]); setJustSaved(false);
    try {
      const out = await receptionistApi.saveExperience({ id: experience.id, name, spec: { ...experience.spec, placement, root } });
      onSaved(out);
      setSaved({ root, name, placement });
      setPreviewLoading(true);
      setPreviewKey((k) => k + 1);
      setJustSaved(true);
    } catch (e) {
      // The validator says exactly where and what: jump to the first broken
      // block and list each problem without the technical path.
      const lines = errorText(e, t('receptionist.error.generic')).split('\n').filter(Boolean);
      const list = lines.map((l) => ({ path: errorPath(l), text: l.replace(/^root(\.children\[\d+\])*(\.[a-z_]+)?(\[\d+\](\.[a-z_]+)?)*:\s*/, '') }));
      setProblems(list);
      const first = list.find((p) => p.path !== null);
      if (first?.path) { setSel(first.path); setLeftTab('layers'); }
    } finally {
      setBusy(false);
    }
  }, [busy, experience, name, placement, root, onSaved, t]);

  const close = React.useCallback(() => {
    if (dirty && !window.confirm(t('receptionist.editor.closeConfirm'))) return;
    onClose();
  }, [dirty, onClose, t]);

  // ---- Layers (flattened tree)
  const rows: { node: Block; path: Path; depth: number }[] = [];
  const walk = (n: Block, path: Path, depth: number) => {
    rows.push({ node: n, path, depth });
    (n.children ?? []).forEach((c, i) => walk(c, [...path, i], depth + 1));
  };
  walk(root, [], 0);
  const badPaths = problems.filter((p) => p.path).map((p) => (p.path as Path).join('.'));

  // ---- Keyboard
  React.useEffect(() => {
    const before = document.activeElement as HTMLElement | null;
    dialog.current?.focus();
    return () => { before?.focus?.(); };
  }, []);
  React.useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const mod = e.metaKey || e.ctrlKey;
      if (mod && e.key.toLowerCase() === 's') { e.preventDefault(); void save(); return; }
      if (e.key === 'Escape') { e.preventDefault(); close(); return; }
      if (typing(e.target)) return;
      if (mod && e.key.toLowerCase() === 'z') { e.preventDefault(); if (e.shiftKey) h.redo(); else h.undo(); return; }
      if (mod && e.key.toLowerCase() === 'y') { e.preventDefault(); h.redo(); return; }
      if (mod && e.key.toLowerCase() === 'd') { e.preventDefault(); if (sel.length) apply(duplicateNode(root, sel)); return; }
      if ((e.key === 'Delete' || e.key === 'Backspace') && sel.length) { e.preventDefault(); remove(); return; }
      if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
        e.preventDefault();
        if (e.altKey) { if (sel.length) apply(moveNode(root, sel, e.key === 'ArrowUp' ? -1 : 1)); return; }
        const i = rows.findIndex((r) => same(r.path, sel));
        const next = rows[Math.max(0, Math.min(rows.length - 1, i + (e.key === 'ArrowUp' ? -1 : 1)))];
        if (next) setSel(next.path);
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  });

  const add = (type: string) => { apply(insertNear(root, sel, newBlock(type, tools))); setLeftTab('layers'); };
  const dropOn = (path: Path, e: React.DragEvent) => {
    e.preventDefault();
    setDropAt(null);
    const type = e.dataTransfer.getData(BLOCK_MIME);
    const target = getNode(root, path);
    if (type) {
      // A new block: into a container (at the end), otherwise before the row.
      if (isContainer(target)) apply(insertChild(root, path, newBlock(type, tools)));
      else if (path.length) apply(insertChild(root, path.slice(0, -1), newBlock(type, tools), path[path.length - 1]));
      return;
    }
    if (drag && path.length) apply(moveTo(root, drag, path));
    setDrag(null);
  };

  // On document.body: the app root is position:fixed (its own stacking layer),
  // so anything inside it stays under the wp-admin menu and toolbar. The
  // panel's scoped styles also match ".rcp.rcp-layer" (globals.css).
  const host = document.body;
  const width = DEVICES.find((d) => d.id === device)?.width ?? 0;
  const q = query.trim().toLowerCase();

  const ui = (
    <div className="rcp rcp-layer" style={{ position: 'fixed', inset: 0, zIndex: 100000, background: 'rgba(8, 10, 14, 0.55)', backdropFilter: 'blur(3px)', display: 'flex', padding: 'min(2.5vw, 28px)' }}
      onMouseDown={(e) => { if (e.target === e.currentTarget) close(); }}>
      <div ref={dialog} role="dialog" aria-modal="true" aria-label={t('receptionist.editor.dialog', { name })} tabIndex={-1}
        style={{ flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column', background: C.card, border: `1px solid ${C.stroke}`, borderRadius: 14, overflow: 'hidden', boxShadow: '0 24px 80px rgba(0,0,0,0.35)', outline: 'none', animation: 'rcp-pop 160ms ease-out' }}>
        <style>{'@keyframes rcp-pop{from{opacity:0;transform:translateY(8px) scale(.99)}to{opacity:1;transform:none}}@keyframes rcp-spin{to{transform:rotate(360deg)}}.rcp .rcp-row .rcp-act{display:none}.rcp .rcp-row:hover .rcp-act,.rcp .rcp-row:focus-within .rcp-act{display:inline-flex}@media (prefers-reduced-motion: reduce){.rcp *{animation:none!important}}'}</style>

        {/* ── Top bar */}
        <div style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '10px 14px', borderBottom: `1px solid ${C.stroke}`, flexWrap: 'wrap' }}>
          <Button kind="ghost" title={t('receptionist.editor.close')} icon={<X size={15} />} onClick={close} />
          <input data-styled value={name} aria-label={t('receptionist.editor.name')} onChange={(e) => set({ name: e.target.value }, 'name')}
            style={{ ...t15, background: 'transparent', border: '1px solid transparent', borderRadius: 7, padding: '4px 8px', minWidth: 160, maxWidth: 320, flex: '0 1 280px' }} />
          <span style={{ ...t11, color: dirty ? C.warn : C.dim, whiteSpace: 'nowrap' }} aria-live="polite">
            {busy ? t('receptionist.saving') : dirty ? t('receptionist.editor.unsaved') : justSaved ? t('receptionist.editor.allSaved') : ''}
          </span>
          <div style={{ flex: 1 }} />
          <Segmented label={t('receptionist.editor.placement')} value={placement} onChange={(v) => set({ placement: v as Placement })}
            options={PLACEMENTS.map((p) => ({ id: p.id, icon: p.icon, label: t(`receptionist.exp.${p.id}`) }))} showLabels />
          <Divider />
          <Button kind="ghost" title={t('receptionist.editor.undo')} icon={<Undo2 size={14} />} disabled={!h.canUndo} onClick={h.undo} />
          <Button kind="ghost" title={t('receptionist.editor.redo')} icon={<Redo2 size={14} />} disabled={!h.canRedo} onClick={h.redo} />
          <Divider />
          <Segmented label={t('receptionist.editor.device')} value={device} onChange={(v) => setDevice(v as Device)}
            options={DEVICES.map((d) => ({ id: d.id, icon: d.icon, label: t(`receptionist.editor.device.${d.id}`) }))} />
          <a href={safeHref(experience.preview_url)} target="_blank" rel="noopener noreferrer" title={t('receptionist.editor.openTab')} aria-label={t('receptionist.editor.openTab')}
            style={{ color: C.dim, display: 'inline-flex', padding: 6 }}><ExternalLink size={15} /></a>
          <Button kind="primary" disabled={busy || !dirty} onClick={() => void save()}>
            {busy ? t('receptionist.saving') : t('receptionist.save')}
          </Button>
        </div>

        <div style={{ flex: 1, minHeight: 0, display: 'grid', gridTemplateColumns: 'minmax(250px, 300px) minmax(0, 1fr) minmax(270px, 320px)' }}>
          {/* ── Left: library and layers */}
          <aside style={{ borderInlineEnd: `1px solid ${C.stroke}`, display: 'flex', flexDirection: 'column', minHeight: 0 }}>
            <div role="tablist" style={{ display: 'flex', gap: 4, padding: 8, borderBottom: `1px solid ${C.hair}` }}>
              {(['layers', 'blocks'] as const).map((id) => {
                const on = leftTab === id;
                const Icon = id === 'layers' ? Layers : Plus;
                return (
                  <button key={id} type="button" role="tab" aria-selected={on} data-styled data-rcp onClick={() => setLeftTab(id)}
                    style={{ ...t12, flex: 1, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', gap: 6, padding: '6px 8px', borderRadius: 8, cursor: 'pointer', fontWeight: 600, ...paint(on ? C.pill : 'transparent', `1px solid ${on ? C.pillStroke : 'transparent'}`, on ? C.heading : C.dim) }}>
                    <Icon size={13} />{t(`receptionist.editor.${id}`)}
                  </button>
                );
              })}
            </div>

            {leftTab === 'blocks' ? (
              <div style={{ flex: 1, overflowY: 'auto', padding: 10, display: 'flex', flexDirection: 'column', gap: 12 }}>
                <div style={{ position: 'relative' }}>
                  <Search size={13} color={C.dim} style={{ position: 'absolute', insetInlineStart: 9, top: 9 }} />
                  <Input value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t('receptionist.editor.searchBlocks')} aria-label={t('receptionist.editor.searchBlocks')} style={{ paddingInlineStart: 28 }} />
                </div>
                <span style={t11}>{isContainer(selected) ? t('receptionist.editor.addInside') : t('receptionist.editor.addAfter')} {t('receptionist.editor.orDrag')}</span>
                {GROUPS.map((g) => {
                  const types = [...g.types, ...(g.id === 'actions' ? Object.keys(catalog.blocks).filter((x) => !GROUPS.some((gg) => gg.types.includes(x))) : [])]
                    .filter((x) => catalog.blocks[x] && (!q || x.includes(q) || (catalog.blocks[x].about ?? '').toLowerCase().includes(q)));
                  if (!types.length) return null;
                  return (
                    <div key={g.id} style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                      <span style={{ ...t11, textTransform: 'uppercase', letterSpacing: '0.06em', fontWeight: 600 }}>{t(`receptionist.editor.group.${g.id}`)}</span>
                      <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 6 }}>
                        {types.map((type) => {
                          const Icon = iconFor(type);
                          return (
                            <button key={type} type="button" data-styled data-rcp draggable title={catalog.blocks[type]?.about}
                              onDragStart={(e) => { e.dataTransfer.setData(BLOCK_MIME, type); e.dataTransfer.effectAllowed = 'copy'; setLeftTab('layers'); }}
                              onClick={() => add(type)}
                              style={{ ...t12, display: 'flex', flexDirection: 'column', alignItems: 'flex-start', gap: 6, padding: '9px 10px', borderRadius: 9, cursor: 'grab', textAlign: 'start', ...paint(C.field, `1px solid ${C.stroke}`, C.heading) }}>
                              <Icon size={15} />
                              <span style={{ fontWeight: 600 }}>{title(type)}</span>
                            </button>
                          );
                        })}
                      </div>
                    </div>
                  );
                })}
                {GROUPS.every((g) => !g.types.some((x) => catalog.blocks[x] && (!q || x.includes(q) || (catalog.blocks[x].about ?? '').toLowerCase().includes(q)))) && (
                  <span style={t12}>{t('receptionist.editor.noBlocks')}</span>
                )}
              </div>
            ) : (
              <div role="tree" aria-label={t('receptionist.editor.layers')} style={{ flex: 1, overflowY: 'auto', padding: 6, display: 'flex', flexDirection: 'column', gap: 1 }}>
                {rows.map(({ node, path, depth }) => {
                  const on = same(path, sel);
                  const key = path.join('.') || 'root';
                  const Icon = iconFor(node.type);
                  const bad = badPaths.includes(path.join('.'));
                  return (
                    <div key={key} className="rcp-row" role="treeitem" aria-selected={on} aria-level={depth + 1} draggable={path.length > 0}
                      onDragStart={(e) => { e.dataTransfer.effectAllowed = 'move'; setDrag(path); }} onDragEnd={() => { setDrag(null); setDropAt(null); }}
                      onDragOver={(e) => { if ((drag && path.length) || e.dataTransfer.types.includes(BLOCK_MIME)) { e.preventDefault(); setDropAt(key); } }}
                      onDragLeave={() => setDropAt((d) => (d === key ? null : d))}
                      onDrop={(e) => dropOn(path, e)}
                      onClick={() => setSel(path)}
                      style={{ display: 'flex', alignItems: 'center', gap: 6, padding: '6px 6px', paddingInlineStart: 6 + depth * 14, borderRadius: 7, cursor: 'pointer', position: 'relative',
                        background: on ? C.pill : 'transparent', border: `1px solid ${on ? C.pillStroke : 'transparent'}`,
                        boxShadow: dropAt === key ? `inset 0 2px 0 ${C.info}` : undefined, opacity: drag && same(drag, path) ? 0.4 : 1 }}>
                      {path.length > 0 ? <GripVertical size={12} color={C.dimmest} /> : <span style={{ width: 12 }} />}
                      <Icon size={13} color={on ? C.heading : C.dim} />
                      <span style={{ ...t12, color: C.heading, fontWeight: 600 }}>{title(node.type)}</span>
                      <span style={{ ...t11, flex: 1, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{blockLabel(node)}</span>
                      {bad && <AlertCircle size={13} color={C.danger} aria-label={t('receptionist.editor.hasProblem')} />}
                      {node.show_when ? <span style={{ ...t11, color: C.info }} title={JSON.stringify(node.show_when)}>if</span> : null}
                      {path.length > 0 && (
                        <span className="rcp-act" style={{ gap: 0 }}>
                          <IconBtn label={t('receptionist.editor.up')} onClick={() => apply(moveNode(root, path, -1))}><ArrowUp size={12} /></IconBtn>
                          <IconBtn label={t('receptionist.editor.down')} onClick={() => apply(moveNode(root, path, 1))}><ArrowDown size={12} /></IconBtn>
                          <IconBtn label={t('receptionist.editor.duplicate')} onClick={() => apply(duplicateNode(root, path))}><Copy size={12} /></IconBtn>
                          <IconBtn label={t('receptionist.editor.remove')} danger onClick={() => { set({ root: removeNode(root, path) }); setSel(path.slice(0, -1)); }}><Trash2 size={12} /></IconBtn>
                        </span>
                      )}
                    </div>
                  );
                })}
                <div style={{ padding: 8 }}>
                  <Button icon={<Plus size={12} />} onClick={() => setLeftTab('blocks')}>{t('receptionist.editor.add')}</Button>
                </div>
              </div>
            )}
          </aside>

          {/* ── Centre: live preview */}
          <main style={{ minWidth: 0, display: 'flex', flexDirection: 'column', background: C.canvas, backgroundImage: `radial-gradient(${C.hair} 1px, transparent 1px)`, backgroundSize: '16px 16px' }}>
            {problems.length > 0 && (
              <div role="alert" style={{ margin: '12px 14px 0', padding: '10px 12px', borderRadius: 10, border: `1px solid ${C.danger}`, background: C.card, display: 'flex', flexDirection: 'column', gap: 4 }}>
                <span style={{ ...t12, color: C.danger, fontWeight: 600 }}>{t('receptionist.editor.problems', { n: problems.length })}</span>
                {problems.map((p, i) => (
                  <button key={i} type="button" data-styled data-rcp onClick={() => { if (p.path) { setSel(p.path); setLeftTab('layers'); } }}
                    style={{ ...t12, textAlign: 'start', cursor: p.path ? 'pointer' : 'default', padding: 0, ...paint('transparent', 'none', C.bright) }}>
                    {p.text}
                  </button>
                ))}
              </div>
            )}
            {dirty && (
              <div style={{ margin: '12px auto 0', display: 'inline-flex', alignItems: 'center', gap: 10, padding: '6px 8px 6px 12px', borderRadius: 999, background: C.card, border: `1px solid ${C.stroke}`, boxShadow: '0 4px 16px rgba(0,0,0,0.08)' }}>
                <span style={t12}>{t('receptionist.editor.stale')}</span>
                <Button kind="primary" disabled={busy} onClick={() => void save()}>{busy ? t('receptionist.saving') : t('receptionist.editor.saveRefresh')}</Button>
              </div>
            )}
            <div style={{ flex: 1, minHeight: 0, padding: 16, display: 'flex', justifyContent: 'center' }}>
              <div style={{ position: 'relative', width: width ? Math.min(width, 9999) : '100%', maxWidth: '100%', height: '100%', borderRadius: device === 'phone' ? 26 : 12, overflow: 'hidden', border: `1px solid ${C.stroke}`, background: '#fff', boxShadow: '0 10px 40px rgba(0,0,0,0.12)', transition: 'width 220ms ease, border-radius 220ms ease' }}>
                {previewLoading && (
                  <div aria-hidden style={{ position: 'absolute', inset: 0, display: 'flex', alignItems: 'center', justifyContent: 'center', background: 'rgba(255,255,255,0.7)', zIndex: 1 }}>
                    <RefreshCw size={18} color="#667085" style={{ animation: 'rcp-spin 900ms linear infinite' }} />
                  </div>
                )}
                <iframe key={previewKey} title={t('receptionist.editor.previewTitle', { name })} src={experience.preview_url} onLoad={() => setPreviewLoading(false)}
                  style={{ width: '100%', height: '100%', border: 0, display: 'block' }} />
              </div>
            </div>
          </main>

          {/* ── Right: settings for the selected block */}
          <aside style={{ borderInlineStart: `1px solid ${C.stroke}`, overflowY: 'auto', padding: 14, display: 'flex', flexDirection: 'column', gap: 12 }} aria-label={t('receptionist.editor.inspector')}>
            {selected ? (
              <>
                <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                  <span style={{ width: 30, height: 30, borderRadius: 8, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', background: C.pill, border: `1px solid ${C.pillStroke}`, color: C.heading }}>
                    {React.createElement(iconFor(selected.type), { size: 15 })}
                  </span>
                  <div style={{ display: 'flex', flexDirection: 'column', minWidth: 0, flex: 1 }}>
                    <span style={{ ...t13, color: C.heading, fontWeight: 600 }}>{title(selected.type)}</span>
                    <span style={{ ...t11, overflow: 'hidden', textOverflow: 'ellipsis' }}>{sel.length ? blockLabel(selected) : t('receptionist.editor.rootBlock')}</span>
                  </div>
                  {sel.length > 0 && (
                    <>
                      <IconBtn label={t('receptionist.editor.duplicate')} onClick={() => apply(duplicateNode(root, sel))}><Copy size={13} /></IconBtn>
                      <IconBtn label={t('receptionist.editor.remove')} danger onClick={remove}><Trash2 size={13} /></IconBtn>
                    </>
                  )}
                </div>
                {catalog.blocks[selected.type]?.about && <span style={t12}>{catalog.blocks[selected.type]?.about}</span>}
                {problems.filter((p) => p.path && same(p.path, sel)).map((p, i) => (
                  <span key={i} style={{ ...t12, color: C.danger, display: 'flex', gap: 6, alignItems: 'flex-start' }}><AlertCircle size={13} style={{ flexShrink: 0, marginTop: 1 }} />{p.text}</span>
                ))}
                {Object.entries({ ...(catalog.blocks[selected.type]?.props ?? {}) }).map(([key, spec]) => (
                  <PropField key={`${sel.join('.')}:${key}`} name={key} spec={spec} value={selected[key]} tools={tools}
                    onChange={(v) => set({ root: setProp(root, sel, key, v) }, `${sel.join('.')}:${key}`)} />
                ))}
                <details style={{ borderTop: `1px solid ${C.hair}`, paddingTop: 10 }}>
                  <summary style={{ ...t12, cursor: 'pointer', fontWeight: 600 }}>{t('receptionist.editor.more')}</summary>
                  <div style={{ display: 'flex', flexDirection: 'column', gap: 10, paddingTop: 10 }}>
                    {Object.entries(catalog.common).map(([key, about]) => (
                      <PropField key={`${sel.join('.')}:${key}`} name={key} spec={{ type: key === 'id' ? 'ident' : 'condition', about }} value={selected[key]} tools={tools}
                        onChange={(v) => set({ root: setProp(root, sel, key, v) }, `${sel.join('.')}:${key}`)} />
                    ))}
                  </div>
                </details>
              </>
            ) : <span style={t12}>{t('receptionist.editor.pick')}</span>}
            <span style={{ ...t11, marginTop: 'auto', paddingTop: 12, borderTop: `1px solid ${C.hair}` }}>{t('receptionist.editor.keys')}</span>
          </aside>
        </div>
      </div>
    </div>
  );
  return createPortal(ui, host);
}

function Divider() {
  return <span aria-hidden style={{ width: 1, height: 20, background: C.stroke }} />;
}

function IconBtn({ label, onClick, danger, children }: { label: string; onClick: () => void; danger?: boolean; children: React.ReactNode }) {
  return (
    <button type="button" data-styled data-rcp title={label} aria-label={label}
      onClick={(e) => { e.stopPropagation(); onClick(); }}
      style={{ display: 'inline-flex', alignItems: 'center', justifyContent: 'center', width: 24, height: 24, borderRadius: 6, cursor: 'pointer', padding: 0, ...paint('transparent', '1px solid transparent', danger ? C.danger : C.dim) }}>
      {children}
    </button>
  );
}

function Segmented({ label, value, onChange, options, showLabels }: {
  label: string; value: string; onChange: (v: string) => void; options: { id: string; icon: LucideIcon; label: string }[]; showLabels?: boolean;
}) {
  return (
    <div role="radiogroup" aria-label={label} style={{ display: 'inline-flex', gap: 2, padding: 2, borderRadius: 9, background: C.field, border: `1px solid ${C.stroke}` }}>
      {options.map((o) => {
        const on = o.id === value;
        const Icon = o.icon;
        return (
          <button key={o.id} type="button" role="radio" aria-checked={on} aria-label={o.label} title={o.label} data-styled data-rcp onClick={() => onChange(o.id)}
            style={{ ...t12, display: 'inline-flex', alignItems: 'center', gap: 5, padding: showLabels ? '4px 8px' : '4px 7px', borderRadius: 7, cursor: 'pointer', fontWeight: on ? 600 : 400, ...paint(on ? C.card : 'transparent', `1px solid ${on ? C.pillStroke : 'transparent'}`, on ? C.heading : C.dim), boxShadow: on ? '0 1px 2px rgba(0,0,0,0.08)' : undefined }}>
            <Icon size={13} />{showLabels && <span>{o.label}</span>}
          </button>
        );
      })}
    </div>
  );
}

/** One field, its control chosen by the catalog type. */
function PropField({ name, spec, value, tools, onChange }: { name: string; spec: PropSpec; value: unknown; tools: string[]; onChange: (v: unknown) => void }) {
  const { t } = useT();
  const label = `${name.replace(/_/g, ' ')}${spec.required ? ' *' : ''}`;
  const [jsonText, setJsonText] = React.useState(() => (value === undefined ? '' : JSON.stringify(value, null, 1)));
  const [jsonError, setJsonError] = React.useState<string | null>(null);
  const select = (options: (string | number)[], current: unknown, cast: (s: string) => unknown) => (
    <select data-styled data-rcp aria-label={label} value={current === undefined ? '' : String(current)} onChange={(e) => onChange(e.target.value === '' ? undefined : cast(e.target.value))}
      style={{ ...t13, ...paint(C.pill, `1px solid ${C.pillStroke}`, C.heading), borderRadius: 8, padding: '7px 10px' }}>
      <option value="">—</option>
      {options.map((o) => <option key={String(o)} value={String(o)}>{String(o)}</option>)}
    </select>
  );
  let control: React.ReactNode;
  if (spec.type === 'bool') {
    control = <Switch on={!!value} label={label} onChange={(v) => onChange(v || undefined)} />;
  } else if (spec.type === 'enum') {
    control = select(spec.values ?? [], value, (s) => (typeof spec.values?.[0] === 'number' ? Number(s) : s));
  } else if (spec.type === 'tool') {
    control = tools.length ? select(tools, value, (s) => s) : <span style={t12}>{t('receptionist.editor.noTools')}</span>;
  } else if (spec.type === 'int' || spec.type === 'number') {
    control = <Input type="number" aria-label={label} min={spec.min} max={spec.max} value={value === undefined ? '' : String(value)} onChange={(e) => onChange(e.target.value === '' ? undefined : Number(e.target.value))} />;
  } else if (spec.type === 'longtext') {
    control = <TextArea rows={3} aria-label={label} value={String(value ?? '')} onChange={(e) => onChange(e.target.value)} />;
  } else if (spec.type === 'list') {
    control = <TextArea rows={3} aria-label={label} value={Array.isArray(value) ? value.join('\n') : ''} placeholder={t('receptionist.editor.onePerLine')}
      onChange={(e) => onChange(e.target.value.split('\n').map((x) => x.trim()).filter(Boolean))} />;
  } else if (spec.type === 'options') {
    const opts = Array.isArray(value) ? (value as { label: string; value: string; description?: string }[]) : [];
    const setOpt = (i: number, k: 'label' | 'value', v: string) => onChange(opts.map((o, j) => (j === i ? { ...o, [k]: v } : o)));
    control = (
      <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
        {opts.map((o, i) => (
          <div key={i} style={{ display: 'flex', gap: 4 }}>
            <Input value={o.label} aria-label={`${name} ${i + 1} label`} placeholder={t('receptionist.editor.optLabel')} onChange={(e) => setOpt(i, 'label', e.target.value)} />
            <Input value={o.value} aria-label={`${name} ${i + 1} value`} placeholder={t('receptionist.editor.optValue')} onChange={(e) => setOpt(i, 'value', e.target.value)} />
            <IconBtn label={t('receptionist.editor.remove')} danger onClick={() => onChange(opts.filter((_, j) => j !== i))}><Trash2 size={12} /></IconBtn>
          </div>
        ))}
        <Button kind="ghost" icon={<Plus size={12} />} onClick={() => onChange([...opts, { label: `Option ${opts.length + 1}`, value: `option_${opts.length + 1}` }])}>{t('receptionist.editor.addOption')}</Button>
      </div>
    );
  } else if (JSON_TYPES.includes(spec.type)) {
    control = (
      <TextArea rows={3} aria-label={label} value={jsonText} style={{ fontFamily: 'ui-monospace, monospace', fontSize: 12 }}
        onChange={(e) => {
          setJsonText(e.target.value);
          if (!e.target.value.trim()) { setJsonError(null); onChange(undefined); return; }
          try { onChange(JSON.parse(e.target.value)); setJsonError(null); } catch { setJsonError(t('receptionist.editor.badJson')); }
        }} />
    );
  } else {
    control = <Input aria-label={label} value={String(value ?? '')} onChange={(e) => onChange(e.target.value)} />;
  }
  return <Field label={label} hint={spec.about} error={jsonError}>{control}</Field>;
}
