import * as React from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import {
  Search, Star, Lock, Check, Pencil, Trash2, ChevronDown, ChevronUp, X,
  RotateCcw, ArrowRight, BookOpen, Plus, Globe,
} from 'lucide-react';
import { cn } from '../../utils/cn';
import { ApiError, playbookApi } from '../../services/api';
import { playbookStore } from '../../services/playbookStore';
import { chatInputBus } from '../../services/chatInputBus';
import { useSubPermission } from '../../hooks/useSubPermission';
import { PLAYBOOK_FIXTURES } from './playbookFixtures';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import type {
  PlaybookData, PlaybookEntry, PlaybookSource, PlaybookKind,
} from '../../types/playbook';

/*
 * PlaybookPanel — the per-site self-growing memory surface.
 *
 * Every action (pin/edit/retire/confirm/dismiss, inbox accept/dismiss,
 * challenge keep/exception, branch promote) is saved through playbookApi and
 * the panel redraws from the playbook the server answers with. The design
 * preview switcher (dev builds only) applies the same actions to fixtures
 * locally.
 *
 * Design system, neutral by rule: every value is a B/G-ramp token (globals.css)
 * — NO coloured accents. "Premium" comes from layered surfaces, soft elevation,
 * generous spacing, a clear type scale, and quiet motion. Depth is carried by
 * background brightness (B2 page → B5 card → B6 raised) + subtle shadow, not by
 * heavy borders.
 *
 * Type scale (px): section 13.5/600 · entry 13/1.6 · meta 11 · micro-label 10.5.
 * Accessibility: every control is a real <button> with an aria-label, the
 * collapsibles expose aria-expanded, and focus is always visible.
 */

// ---- presentation maps (panel owns labels + brightness; backend returns raw) ----
// Labels are catalog keys, translated where they render.
const SOURCE_META: Record<PlaybookSource, { labelKey: string; shortKey: string; color: string }> = {
  user:      { labelKey: 'playbook.source.user.label',      shortKey: 'playbook.source.user.short',      color: 'var(--text-body)' },     // brightest = most trusted
  agent:     { labelKey: 'playbook.source.agent.label',     shortKey: 'playbook.source.agent.short',     color: 'var(--text-muted)' },
  inherited: { labelKey: 'playbook.source.inherited.label', shortKey: 'playbook.source.inherited.short', color: 'var(--text-dim)' },
};
const KIND_META: Record<PlaybookKind, { labelKey: string; noteKey: string; lock?: boolean }> = {
  constraint:  { labelKey: 'playbook.kind.constraint.label',  noteKey: 'playbook.kind.constraint.note', lock: true },
  default:     { labelKey: 'playbook.kind.default.label',     noteKey: 'playbook.kind.default.note' },
  observation: { labelKey: 'playbook.kind.observation.label', noteKey: 'playbook.kind.observation.note' },
};
/** "2026-10-01" as "1 Oct 2026". The YY-MM-DD it replaced ("26-10-01") read
 *  like 26 October 2001. */
const fmtDate = (ts?: string | null) => {
  if (!ts) return '';
  const d = new Date(`${ts.slice(0, 10)}T00:00:00Z`);
  return Number.isNaN(d.getTime()) ? ts : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
};
/** How long the "Retire this fact?" question waits for an answer. */
export const RETIRE_ASK_MS = 10_000;
/** A fact the owner confirmed is no longer a guess: the strength the agent
 *  suggested, and never "Maybe" (that is what "Hunches to verify" lists). */
const confirmedKind = (e: { kind: PlaybookKind; suggestKind?: PlaybookKind }): PlaybookKind => {
  const k = e.suggestKind || e.kind;
  return k === 'observation' ? 'default' : k;
};

/** A textarea that grows with its text, so the last line is never cut off. */
function useAutoGrow(ref: React.RefObject<HTMLTextAreaElement | null>, value: string) {
  React.useLayoutEffect(() => {
    const el = ref.current;
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = `${el.scrollHeight + 2}px`;
  }, [ref, value]);
}

// Flat layered surfaces — depth comes from brightness, not borders/shadows.
// page B3 → top-level cards B5 → nested entries B6 → chips B7.
const SURFACE = 'rounded-[12px] bg-[var(--surface-composer)]';
const FOCUS = 'focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-[var(--G1-DM)] focus-visible:ring-offset-2 focus-visible:ring-offset-[var(--surface-canvas)]';

// ---- reusable atoms ------------------------------------------------------
function SourceChip({ source }: { source: PlaybookSource }) {
  const { t } = useT();
  const m = SOURCE_META[source] || SOURCE_META.user;
  return (
    <span className="inline-flex items-center gap-1.5 rounded-full bg-[var(--surface-hover)] px-2 py-0.5 text-[11px] font-normal" style={{ color: m.color }}>
      <span className="h-1.5 w-1.5 rounded-full" style={{ background: m.color }} />{t(m.shortKey)}
    </span>
  );
}
function KindChip({ kind }: { kind: PlaybookKind }) {
  const { t } = useT();
  const m = KIND_META[kind]; if (!m) return null;
  return (
    <span title={`${t(m.labelKey)}: ${t(m.noteKey)}`}
      className="inline-flex items-center gap-1 rounded-full bg-[var(--surface-hover)] px-2 py-0.5 text-[11px] text-[var(--text-muted)]">
      {m.lock && <Lock size={9} />}{t(m.labelKey)}
    </span>
  );
}
function ScopeChips({ scope }: { scope?: string[] }) {
  if (!scope || !scope.length || (scope.length === 1 && scope[0] === 'global')) return null;
  return <>{scope.map(s => (
    <span key={s} className="rounded-[6px] bg-[var(--surface-hover)] px-1.5 py-0.5 text-[10.5px] text-[var(--text-dim)]">{s}</span>
  ))}</>;
}
function NeedPill() {
  const { t } = useT();
  return (
    <span title={t('playbook.needPill.title')}
      className="rounded-full bg-[var(--surface-hover)] px-2 py-0.5 text-[11px] text-[var(--text-muted)]">{t('playbook.needPill.label')}</span>
  );
}

// Section header — an icon tile + title + count + helper note. Gives the panel
// its "dashboard" rhythm and makes each group instantly identifiable.
function SectionHeader({ icon, children, note, count }: { icon?: React.ReactNode; children: React.ReactNode; note?: string; count?: number }) {
  return (
    <div className="mb-2.5 mt-7 flex items-center gap-2.5 first:mt-1">
      {icon && <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-[7px] bg-[var(--border-composer)] text-[var(--text-muted)]">{icon}</span>}
      <span className="text-[15px] font-medium tracking-[-0.01em] text-[var(--text-muted)]">{children}</span>
      {count !== undefined && <span className="rounded-full bg-[var(--border-composer)] px-1.5 text-[11px] tabular-nums text-[var(--text-muted)]">{count}</span>}
      {note && <span className="ms-auto truncate text-[11px] text-[var(--text-placeholder)]">{note}</span>}
    </div>
  );
}

// Reusable empty state — centred icon tile + message.
function EmptyState({ icon, children }: { icon: React.ReactNode; children: React.ReactNode }) {
  return (
    <div className="flex items-center gap-2.5 rounded-[10px] bg-[var(--surface-composer)] px-3 py-2 text-[12.5px] leading-[1.4] text-[var(--text-dim)]">
      <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-[6px] bg-[var(--border-composer)] text-[var(--text-placeholder)]">{icon}</span>
      <span>{children}</span>
    </div>
  );
}

function highlight(text: string, q: string) {
  if (!q) return text;
  const i = text.toLowerCase().indexOf(q.toLowerCase());
  if (i < 0) return text;
  return (<>
    {text.slice(0, i)}
    <mark className="rounded-[3px] px-0.5 text-[var(--text-body)]" style={{ background: 'color-mix(in srgb, var(--text-muted) 30%, transparent)' }}>{text.slice(i, i + q.length)}</mark>
    {text.slice(i + q.length)}
  </>);
}

// ---- buttons (inline colour beats the non-!important #chat-root button reset) ----
function IconButton({ label, onClick, children }: { label: string; onClick: () => void; children: React.ReactNode }) {
  return (
    <button type="button" data-styled aria-label={label} title={label} onClick={onClick}
      className={cn('flex h-7 w-7 items-center justify-center rounded-[8px] transition-colors hover:bg-[var(--surface-hover)]', FOCUS)}
      style={{ color: 'var(--text-dim)' }}>
      {children}
    </button>
  );
}
function Button({ children, onClick, primary }: { children: React.ReactNode; onClick: () => void; primary?: boolean }) {
  return (
    <button type="button" data-styled onClick={onClick}
      className={cn('inline-flex items-center gap-1 rounded-[8px] px-3 py-1.5 text-[11.5px] font-medium transition-opacity duration-150 hover:opacity-85', FOCUS, primary ? 'pb-btn-primary' : 'pb-btn-ghost')}
      style={primary
        ? { background: 'var(--surface-hover)', color: 'var(--text-muted)' }
        : { background: 'var(--surface-hover)', color: 'var(--text-muted)' }}>
      {children}
    </button>
  );
}

// ---- entry card ----
interface EntryProps {
  entry: PlaybookEntry;
  byId: Record<string, PlaybookEntry>;
  query: string;
  editing: boolean;
  variant?: 'chapter' | 'branch' | 'discovered' | 'flat';
  chapterName?: string;
  onEditStart: (id: string) => void;
  onEditSave: (id: string, text: string, kind: PlaybookKind) => void;
  onEditCancel: () => void;
  onTogglePin: (id: string) => void;
  onRetire: (id: string) => void;
  onConfirm: (id: string) => void;
  onDismissDisc: (id: string) => void;
  /** Other active entries in the same chapter this one could replace. */
  replaceCandidates?: (e: PlaybookEntry) => PlaybookEntry[];
  onReplace?: (id: string, oldId: string) => void;
}
function EntryCard(p: EntryProps) {
  /* Handoff sub-permission playbook.edit: without it a card is read-only. */
  const canEdit = useSubPermission('playbook.edit');
  const { t } = useT();
  const { entry: e, query, variant = 'chapter' } = p;
  const dim = e.status !== 'active';
  const discovered = variant === 'discovered';
  const flat = variant === 'flat';
  const [dOpen, setDOpen] = useState(true); // discovered cards: collapse/expand
  const [picking, setPicking] = useState(false); // "replaces an older entry" list
  // Retire asks once more before it happens (it cannot be undone from here).
  // The question goes away by itself if it is left unanswered. The trash
  // button it replaces unmounts, so focus moves to "Keep it" (the safe
  // answer) and comes back to the trash when the question goes away.
  const [retiring, setRetiring] = useState(false);
  const actionsRef = useRef<HTMLDivElement>(null);
  const wasRetiring = useRef(false);
  useEffect(() => {
    const box = actionsRef.current;
    if (retiring) {
      box?.querySelector<HTMLElement>(`[aria-label=${JSON.stringify(translate('playbook.entry.keepIt'))}]`)?.focus();
    } else if (wasRetiring.current) {
      const lost = !document.activeElement || document.activeElement === document.body;
      if (lost) box?.querySelector<HTMLElement>(`[aria-label=${JSON.stringify(translate('playbook.entry.retireKept'))}]`)?.focus();
    }
    wasRetiring.current = retiring;
    if (!retiring) return;
    const t = setTimeout(() => setRetiring(false), RETIRE_ASK_MS);
    return () => clearTimeout(t);
  }, [retiring]);
  const candidates = variant === 'chapter' && !dim && p.replaceCandidates ? p.replaceCandidates(e) : [];

  if (p.editing) {
    return (
      <div className="my-2.5 rounded-[10px] border border-[var(--border-composer)] bg-transparent p-3.5">
        {/* Saving a guess confirms it, so its strength starts at what a
            confirmation gives it, never "Maybe". */}
        <EditBox initial={e.text} initialKind={e.provisional ? confirmedKind(e) : e.kind}
          onSave={(v, k) => p.onEditSave(e.id, v, k)} onCancel={p.onEditCancel} />
      </div>
    );
  }

  const meta = SOURCE_META[e.source] || SOURCE_META.user;

  const metaRow = (
    <div className="mt-3 flex flex-wrap items-center gap-1.5">
      {flat && p.chapterName && <span className="rounded-[6px] bg-[var(--surface-hover)] px-2 py-0.5 text-[10.5px] uppercase tracking-wide text-[var(--text-placeholder)]">{p.chapterName}</span>}
      <SourceChip source={e.source} />
      <KindChip kind={e.kind} />
      {e.provisional && <NeedPill />}
      <ScopeChips scope={e.scope} />
      {e.pinned && (
        <span title={e.pinWhy ? t('playbook.entry.pinnedTitleWhy', { why: e.pinWhy }) : t('playbook.entry.pinnedTitle')}
          className="inline-flex items-center gap-1 rounded-full bg-[var(--surface-hover)] px-2 py-0.5 text-[11px] text-[var(--text-muted)]">
          <Star size={9} fill="currentColor" /> {t('playbook.entry.pinned')}
        </span>
      )}
      {dim && <span className="rounded-full bg-[var(--surface-hover)] px-2 py-0.5 text-[10.5px] uppercase tracking-wide text-[var(--text-muted)]">{e.status === 'superseded' ? t('playbook.entry.statusReplaced') : t('playbook.entry.statusRetired')}</span>}
      <span className="flex-1" />
      <span className="shrink-0 text-[11px] text-[var(--text-placeholder)]">{e.ref ? `#${e.ref}` : t(meta.labelKey)}{e.ts ? ` · ${fmtDate(e.ts)}` : ''}</span>
    </div>
  );

  return (
    <div id={`pb-ent-${e.id}`}
      className="group relative my-2.5 rounded-[10px] border border-[var(--border-composer)] bg-transparent p-3.5 transition-colors hover:border-[var(--border-input)]"
      style={{ opacity: dim ? 0.55 : 1 }}>
      <div className="flex items-start gap-2">
        <div className={cn('min-w-0 flex-1 text-[13px] leading-[1.6] text-[var(--text-muted)]', dim && 'line-through')}>{highlight(e.text, query)}</div>
        {/* discovered cards collapse/expand; other active cards show hover actions */}
        {discovered ? (
          <button type="button" data-styled aria-label={dOpen ? t('playbook.entry.collapse') : t('playbook.entry.expand')} aria-expanded={dOpen} onClick={() => setDOpen(o => !o)}
            className={cn('-me-1 -mt-1 flex h-7 w-7 shrink-0 items-center justify-center rounded-[8px] transition-colors hover:bg-[var(--surface-hover)]', FOCUS)} style={{ color: 'var(--text-dim)' }}>
            {dOpen ? <ChevronUp size={14} /> : <ChevronDown size={14} />}
          </button>
        ) : e.status === 'active' && !flat && canEdit && (
          <div ref={actionsRef} className={cn('-me-1 -mt-1 flex shrink-0 items-center gap-0.5 opacity-0 transition-opacity duration-150 focus-within:opacity-100 group-hover:opacity-100', retiring && 'opacity-100')}>
            <IconButton label={t('playbook.entry.editMemory')} onClick={() => p.onEditStart(e.id)}><Pencil size={13} /></IconButton>
            {variant !== 'branch' && (
              <IconButton label={e.pinned ? t('playbook.entry.stopAlwaysRemember') : t('playbook.entry.alwaysRemember')} onClick={() => p.onTogglePin(e.id)}><Star size={13} fill={e.pinned ? 'currentColor' : 'none'} /></IconButton>
            )}
            {candidates.length > 0 && (
              <IconButton label={t('playbook.entry.replacesOlder')} onClick={() => setPicking(v => !v)}><RotateCcw size={13} /></IconButton>
            )}
            {retiring ? (
              <span role="group" aria-label={t('playbook.entry.retireAsk')} className="flex items-center gap-1">
                <Button onClick={() => { setRetiring(false); p.onRetire(e.id); }}><Trash2 size={11} /> {t('playbook.entry.retire')}</Button>
                <IconButton label={t('playbook.entry.keepIt')} onClick={() => setRetiring(false)}><X size={13} /></IconButton>
              </span>
            ) : (
              <IconButton label={t('playbook.entry.retireKept')} onClick={() => setRetiring(true)}><Trash2 size={13} /></IconButton>
            )}
          </div>
        )}
      </div>

      {/* Link a replacement the agent did not name: pick the older entry this
          one replaces. It is retired and kept in history as "replaced". */}
      {picking && candidates.length > 0 && (
        <div role="group" aria-label={t('playbook.entry.pickReplaces')} className="mt-3 rounded-[8px] border border-[var(--border-composer)] p-2">
          <div className="mb-1.5 px-1 text-[10.5px] uppercase tracking-[0.08em] text-[var(--text-dim)]">{t('playbook.entry.thisReplaces')}</div>
          {candidates.map(c => (
            <button key={c.id} type="button" data-styled onClick={() => { setPicking(false); p.onReplace?.(e.id, c.id); }}
              className={cn('flex w-full items-start gap-2 rounded-[6px] px-2 py-1.5 text-start text-[12px] leading-[1.5] transition-colors hover:bg-[var(--surface-hover)]', FOCUS)}
              style={{ color: 'var(--text-muted)', background: 'transparent', border: 'none', cursor: 'pointer' }}>
              <RotateCcw size={11} className="mt-[4px] shrink-0" />
              <span className="min-w-0 flex-1">{c.text}</span>
            </button>
          ))}
          <div className="mt-1 px-1"><Button onClick={() => setPicking(false)}>{t('common.cancel')}</Button></div>
        </div>
      )}

      {e.supersedes && p.byId[e.supersedes] && (
        <div className="mt-2 flex items-center gap-1.5 text-[11px] text-[var(--text-dim)]"><RotateCcw size={11} /> {t('playbook.entry.replacedEarlier')}</div>
      )}
      {e.exceptionTo && p.byId[e.exceptionTo] && (
        <div title={p.byId[e.exceptionTo].text} className="mt-2 flex items-center gap-1.5 text-[11px] text-[var(--text-dim)]"><Lock size={11} /> {t('playbook.entry.exceptionTo')}</div>
      )}

      {discovered ? (
        <div className={cn('grid transition-[grid-template-rows] duration-200 ease-out', dOpen ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]')}>
          <div className="overflow-hidden">
            {metaRow}
            {canEdit && <div className="mt-3 flex flex-wrap gap-2 border-t border-[var(--border)] pt-3">
              <Button primary onClick={() => p.onConfirm(e.id)}><Check size={12} /> {t('common.confirm')}</Button>
              <Button onClick={() => p.onEditStart(e.id)}><Pencil size={12} /> {t('common.edit')}</Button>
              <Button onClick={() => p.onDismissDisc(e.id)}>{t('playbook.entry.notRight')}</Button>
            </div>}
          </div>
        </div>
      ) : metaRow}
    </div>
  );
}

// "Add a fact": a quiet link that opens a small form. The kind choice uses the
// same Always / Usually / Maybe words as the chips on every card.
function AddFact({ where, onAdd }: { where: string; onAdd: (text: string, kind: PlaybookKind) => Promise<boolean> }) {
  const [open, setOpen] = useState(false);
  const [text, setText] = useState('');
  const [kind, setKind] = useState<PlaybookKind>('default');
  const [emptyErr, setEmptyErr] = useState(false);
  const taRef = useRef<HTMLTextAreaElement>(null);
  useAutoGrow(taRef, open ? text : '');
  const canEdit = useSubPermission('playbook.edit');
  const { t } = useT();
  if (!canEdit) return null;
  if (!open) {
    return (
      <button type="button" data-styled onClick={() => setOpen(true)}
        className={cn('mt-1 flex items-center gap-1.5 rounded-md px-1 py-1.5 text-[12px] transition-colors hover:text-[var(--text-muted)]', FOCUS)}
        style={{ color: 'var(--text-dim)' }}>
        <Plus size={12} /> {t('playbook.addFact.open')}
      </button>
    );
  }
  const submit = async () => {
    const v = text.trim();
    if (!v) { setEmptyErr(true); taRef.current?.focus(); return; }
    setEmptyErr(false);
    if (await onAdd(v, kind)) { setText(''); setKind('default'); setOpen(false); }
  };
  return (
    <div className="my-2.5 rounded-[10px] border border-[var(--border-composer)] p-3.5">
      <div className="mb-1.5 text-[10.5px] uppercase tracking-[0.08em] text-[var(--text-dim)]">{t('playbook.addFact.heading', { where })}</div>
      <textarea ref={taRef} autoFocus aria-label={t('playbook.addFact.ariaLabel')} value={text} onChange={(e) => { setText(e.target.value); if (emptyErr) setEmptyErr(false); }} placeholder={t('playbook.addFact.placeholder')}
        className={cn('min-h-[56px] w-full resize-y rounded-[9px] bg-[var(--surface-hover)] p-3 text-[13px] leading-[1.6] text-[var(--text-muted)]', FOCUS)} />
      {emptyErr && <div role="alert" className="mt-1.5 text-[12px] text-[#e5484d]">{t('playbook.addFact.empty')}</div>}
      <StrengthChips value={kind} onChange={setKind} />
      <div className="mt-3 flex flex-wrap items-center gap-2">
        <Button primary onClick={() => { void submit(); }}>{t('common.save')}</Button>
        <Button onClick={() => { setOpen(false); setText(''); }}>{t('common.cancel')}</Button>
      </div>
    </div>
  );
}

// "Read my site" sends this as one action: it is what the owner sees as their
// message and as the task's title, so it is short and in their words. How to
// do it (playbook_propose with type "discover", one fact per call, observed
// facts only) is in the agent's own Playbook instructions and tool
// description; naming the tool here showed it to the owner.
export const READ_SITE_REQUEST =
  'Read my site and suggest facts for my Playbook. Only what you can see on it, and change nothing.';

/** Always / Usually / Maybe: how firmly the agent follows a fact. The look of
 *  the selected chip lives in globals.css (pb-strength), because WP admin
 *  resets an inline button background. */
function StrengthChips({ value, onChange }: { value: PlaybookKind; onChange: (k: PlaybookKind) => void }) {
  const { t } = useT();
  return (
    <div role="radiogroup" aria-label={t('playbook.strength.ariaLabel')} className="mt-2.5 flex flex-wrap items-center gap-1.5">
      {(Object.keys(KIND_META) as PlaybookKind[]).map(k => (
        <button key={k} type="button" data-styled role="radio" aria-checked={value === k} title={t(KIND_META[k].noteKey)} onClick={() => onChange(k)}
          className={cn('pb-strength inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[11px] transition-colors', value === k && 'is-on', FOCUS)}>
          {KIND_META[k].lock && <Lock size={9} />}{t(KIND_META[k].labelKey)}
        </button>
      ))}
    </div>
  );
}

function EditBox({ initial, initialKind, onSave, onCancel }: { initial: string; initialKind: PlaybookKind; onSave: (v: string, kind: PlaybookKind) => void; onCancel: () => void }) {
  const [v, setV] = useState(initial);
  const [kind, setKind] = useState<PlaybookKind>(initialKind);
  const taRef = useRef<HTMLTextAreaElement>(null);
  useAutoGrow(taRef, v);
  const { t } = useT();
  return (
    <div>
      <div className="mb-1.5 text-[10.5px] uppercase tracking-[0.08em] text-[var(--text-dim)]">{t('playbook.entry.editMemory')}</div>
      <textarea ref={taRef} autoFocus aria-label={t('playbook.edit.textAria')} value={v} onChange={(e) => setV(e.target.value)}
        className={cn('min-h-[66px] w-full resize-y rounded-[9px] bg-[var(--surface-hover)] p-3 text-[13px] leading-[1.6] text-[var(--text-muted)]', FOCUS)} />
      <StrengthChips value={kind} onChange={setKind} />
      <div className="mt-2.5 flex flex-wrap items-center gap-2">
        <Button primary onClick={() => onSave(v.trim(), kind)}>{t('common.save')}</Button>
        <Button onClick={onCancel}>{t('common.cancel')}</Button>
        <span className="text-[11px] text-[var(--text-dim)]">{t('playbook.edit.savingNote.before')} <b className="text-[var(--text-body)]">{t('playbook.edit.savingNote.yours')}</b>{t('playbook.edit.savingNote.after')}</span>
      </div>
    </div>
  );
}

// ---- collapsible (accessible: aria-expanded, animated affordance) ----
function Collapsible({ open, onToggle, header, children, quiet }: { open: boolean; onToggle: () => void; header: React.ReactNode; children: React.ReactNode; quiet?: boolean }) {
  return (
    // --card-ring: nothing in dark (depth is brightness there), a hairline in
    // light where a white card on the near-white canvas has no edge.
    <div className={cn('mb-2 overflow-hidden rounded-[12px]', quiet ? 'bg-transparent' : 'bg-[var(--surface-composer)]')}
      style={quiet ? undefined : { boxShadow: 'var(--card-ring)' }}>
      <button type="button" data-styled aria-expanded={open} onClick={onToggle}
        className={cn('flex w-full items-center gap-2.5 px-4 py-3 text-start transition-colors hover:bg-[var(--card-header-hover)]', FOCUS)} style={{ color: 'var(--text-body)' }}>
        {header}
        {open
          ? <ChevronUp size={14} className="ms-auto shrink-0 text-[var(--text-dim)]" />
          : <ChevronDown size={14} className="ms-auto shrink-0 text-[var(--text-dim)]" />}
      </button>
      {/* animated expand/collapse — grid-rows 0fr→1fr is the smoothest height
          transition without measuring; inner wrapper clips the overflow. */}
      <div className={cn('grid transition-[grid-template-rows] duration-200 ease-out', open ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]')}>
        <div className="overflow-hidden">
          <div className="border-t border-[var(--border-input)] px-3 pb-3 pt-1.5">{children}</div>
        </div>
      </div>
    </div>
  );
}

// filter-lines glyph — mirrors the Connectors panel's IconFilterLines.
function IconFilterLines() {
  return (
    <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
      <path d="M4 8H12M2 4H14M6 12H10" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

// ---- memory filter: by how firmly the agent follows an entry, or who it came from ----
type MemoryFilter = 'all' | PlaybookKind | 'user' | 'agent';
// The strength filters use the same words as the chips on every card
// (Always / Usually / Maybe), so a filter and the cards it shows match.
const FILTERS: { key: MemoryFilter; labelKey: string }[] = [
  { key: 'all', labelKey: 'playbook.filter.all' },
  { key: 'constraint', labelKey: KIND_META.constraint.labelKey },
  { key: 'default', labelKey: KIND_META.default.labelKey },
  { key: 'observation', labelKey: KIND_META.observation.labelKey },
  { key: 'user', labelKey: 'playbook.filter.user' },
  { key: 'agent', labelKey: 'playbook.filter.agent' },
];
const passesFilter = (e: PlaybookEntry, f: MemoryFilter) =>
  f === 'all' || e.kind === f || e.source === f;

// The filter button beside search, and its menu. Tokens follow the design
// system: the button is a field like the search box (--field-bg); the menu is
// the model picker's popover (--surface-menu on a --border-composer edge,
// lifted by --composer-shadow, which is `none` in dark).
function FilterDropdown({ value, onChange }: { value: MemoryFilter; onChange: (f: MemoryFilter) => void }) {
  const [open, setOpen] = useState(false);
  const { t } = useT();
  const current = FILTERS.find(f => f.key === value);
  return (
    // Never wider than 150px, so it cannot push past the panel's edge; a long
    // label is cut with an ellipsis (the menu shows it in full).
    <div style={{ position: 'relative', flexShrink: 0, maxWidth: 150 }}>
      <button type="button" data-styled aria-haspopup="menu" aria-expanded={open} aria-label={t('playbook.filter.ariaLabel')}
        className={cn('ewb-pb-filter inline-flex max-w-full items-center', FOCUS)}
        onClick={(e) => { e.stopPropagation(); setOpen(v => !v); }}
        style={{ height: 32, padding: '0 10px', gap: 8, borderRadius: 6, border: 'none', color: value === 'all' ? 'var(--G1-DM)' : 'var(--text-body)', fontFamily: 'var(--font-content)', fontSize: 13, fontWeight: 500, lineHeight: '16px', cursor: 'pointer', whiteSpace: 'nowrap' }}>
        <span className="flex shrink-0"><IconFilterLines /></span>
        <span className="min-w-0 truncate">{value === 'all' ? t('playbook.filter.button') : current && t(current.labelKey)}</span>
      </button>
      {open && (
        <>
          {/* click-away catcher */}
          <div className="fixed inset-0" style={{ zIndex: 20 }} onClick={() => setOpen(false)} />
          <div onClick={(e) => e.stopPropagation()} role="menu" aria-label={t('playbook.filter.ariaLabel')}
            style={{ position: 'absolute', top: 'calc(100% + 6px)', insetInlineEnd: 0, width: 180, backgroundColor: 'var(--surface-menu)', border: '1px solid var(--border-composer)', boxShadow: 'none', borderRadius: 8, padding: 4, display: 'flex', flexDirection: 'column', zIndex: 30, boxSizing: 'border-box' }}>
            {FILTERS.map(f => {
              const active = f.key === value;
              return (
                <button key={f.key} type="button" data-styled role="menuitemradio" aria-checked={active}
                  className={cn('ewb-pb-menu-row flex w-full items-center gap-2 rounded-[6px] px-2.5 py-1.5 text-start', FOCUS)}
                  onClick={() => { onChange(f.key); setOpen(false); }}
                  style={{ fontFamily: 'var(--font-content)', fontSize: 13, fontWeight: 500, lineHeight: '17px', border: 'none', cursor: 'pointer', color: active ? 'var(--text-body)' : 'var(--text-muted)' }}>
                  <span className="min-w-0 flex-1">{t(f.labelKey)}</span>
                  {active && <Check size={13} className="shrink-0" />}
                </button>
              );
            })}
          </div>
        </>
      )}
    </div>
  );
}

// ========================= main panel =========================
export function PlaybookPanel() {
  const canEdit = useSubPermission('playbook.edit');
  const { t } = useT();
  const [data, setData] = useState<PlaybookData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [query, setQuery] = useState('');
  const [editingId, setEditingId] = useState<string | null>(null);
  // Accordion: at most one chapter (and one experiment) open at a time —
  // opening another closes the previous.
  const [openChapter, setOpenChapter] = useState<string | null>(null);
  const [openBranch, setOpenBranch] = useState<string | null>(null);
  const [collapsedNeeds, setCollapsedNeeds] = useState<Set<string>>(new Set());
  const [openAlways, setOpenAlways] = useState(false);
  const [openImport, setOpenImport] = useState(true);
  const [openDiscovered, setOpenDiscovered] = useState(true);
  const [citeOpen, setCiteOpen] = useState(false);
  const [openQuiet, setOpenQuiet] = useState<Set<string>>(new Set());

  // Design preview: `?pbpreview=<fixture>` (active, scale, import, new) shows
  // sample data for design work, in dev builds only, so a real owner never
  // lands on it. There is no on-screen switcher: the button beside search is
  // the memory filter.
  const previewParam = import.meta.env.DEV && typeof window !== 'undefined'
    ? new URLSearchParams(window.location.search).get('pbpreview') : null;
  const [previewKey] = useState<string>(
    previewParam && PLAYBOOK_FIXTURES[previewParam] ? previewParam : 'live');
  const [filter, setFilter] = useState<MemoryFilter>('all');

  const applyDefaults = (_pb: PlaybookData) => { setOpenChapter(null); setOpenBranch(null); };

  // Live data comes from the shared playbookStore: the last copy shows at once
  // when the tab opens, a fresh one is fetched every time it does, and any
  // later refresh (a finished agent turn that proposed something) redraws the
  // panel while it stays open, with no need to close and reopen it.
  useEffect(() => {
    setQuery(''); setEditingId(null);
    if (previewKey !== 'live' && PLAYBOOK_FIXTURES[previewKey]) {
      const fx = PLAYBOOK_FIXTURES[previewKey];
      setData(structuredClone(fx.data)); setError(null); setLoading(false);
      applyDefaults(fx.data);
      return;
    }
    let first = true;
    const draw = () => {
      const s = playbookStore.get();
      if (s.data) {
        setData(s.data); setError(null); setLoading(false);
        if (first) { applyDefaults(s.data); first = false; }
      } else if (s.error && !s.loading) {
        setError(loadErrorMessage(s.error)); setLoading(false);
      }
    };
    const off = playbookStore.subscribe(draw);
    draw();
    void playbookStore.refresh();
    return off;
  }, [previewKey]);

  // ---- actions. Live: the server applies the change and answers with the
  // saved playbook, and that is what gets drawn; nothing changes on screen
  // until it is saved. Design preview: fixtures only, changed locally, nothing
  // is sent. Success is silent (no toasts, by request); a failure says so.
  const [notice, setNotice] = useState<string | null>(null);
  const busyRef = useRef(false);
  const isLive = previewKey === 'live';
  useEffect(() => { setNotice(null); }, [previewKey]);

  const mutate = (fn: (d: PlaybookData) => void) => setData(prev => { if (!prev) return prev; const next = structuredClone(prev) as PlaybookData; fn(next); return next; });
  const findEntry = (d: PlaybookData, id: string): PlaybookEntry | undefined =>
    d.entries.find(e => e.id === id) || d.branches.flatMap(b => b.entries).find(e => e.id === id);
  const today = () => new Date().toISOString().slice(0, 10);

  // A failed refresh keeps what is on screen; the notice already explains.
  const refetch = () => playbookStore.refresh();

  /** Resolves true once the change is saved (or applied, in preview). */
  const save = async (call: () => Promise<{ playbook: PlaybookData }>, preview: (d: PlaybookData) => void): Promise<boolean> => {
    if (!isLive) { mutate(preview); return true; }
    if (busyRef.current) return false; // one write at a time; a double click is not two edits
    busyRef.current = true;
    setNotice(null);
    try {
      const { playbook } = await call();
      playbookStore.set(playbook); // redraws this panel (subscribed) and every chat card
      return true;
    } catch (e) {
      setNotice(saveErrorMessage(e));
      // Gone or changed underneath us: show what is really there now.
      if (e instanceof ApiError && (e.status === 404 || e.status === 409)) void refetch();
      return false;
    } finally {
      busyRef.current = false;
    }
  };

  // Always remembering a hunch makes it more than a hunch: pinning a "Maybe"
  // raises it to "Usually" in the same save, so a pinned fact never reads
  // "Maybe" and "Pinned" at once. Unpinning leaves the strength alone.
  const onTogglePin = (id: string) => {
    const pinned = !byId[id]?.pinned;
    const raise = pinned && byId[id]?.kind === 'observation';
    void save(() => playbookApi.updateEntry(id, raise ? { pinned, kind: 'default' } : { pinned }),
      d => { const e = findEntry(d, id); if (e) { e.pinned = pinned; if (raise) e.kind = 'default'; } });
  };
  const onRetire = (id: string) => void save(() => playbookApi.retireEntry(id),
    d => { const e = findEntry(d, id); if (e) { e.status = 'archived'; e.ts = today(); e.pinned = false; } });
  // Confirming a guess in one write. POST /confirm applies the strength the
  // agent suggested; with none it would leave the fact at "Maybe", still a
  // guess. A confirmed fact is at least "Usually", so then the confirmation
  // goes as one PATCH {text, kind} instead: sending the text confirms a guess
  // in place on the server, and the kind is set in the same save. Never two
  // writes, so a failure can't leave it confirmed but still "Maybe".
  const confirmAs = (e: PlaybookEntry, kind: PlaybookKind, text?: string) =>
    !text && e.suggestKind === kind
      ? playbookApi.confirmEntry(e.id)
      : playbookApi.updateEntry(e.id, { text: text ?? e.text, kind });
  const onEditSave = (id: string, text: string, kind: PlaybookKind) => {
    if (!text) return;
    const cur = byId[id];
    const wasProv = !!cur?.provisional;
    // A guess reworded by the owner is a confirmation in their words.
    void save(() => (wasProv && cur
      ? confirmAs(cur, kind, text)
      : playbookApi.updateEntry(id, { text, ...(kind !== cur?.kind ? { kind } : {}) })),
      d => { const e = findEntry(d, id); if (e) { e.text = text; e.source = 'user'; e.conf = 'high'; e.ref = null; e.ts = today(); e.kind = kind; if (wasProv) { e.provisional = false; delete e.suggestKind; } } })
      .then(ok => { if (ok) setEditingId(null); }); // on failure the editor stays open with their text
  };
  const onConfirm = (id: string) => {
    const e0 = byId[id];
    if (!e0) return;
    const kind = confirmedKind(e0);
    void save(() => confirmAs(e0, kind),
      d => { const e = findEntry(d, id); if (e) { e.provisional = false; e.source = 'user'; e.conf = 'high'; e.kind = kind; delete e.suggestKind; e.ts = today(); } });
  };
  const onDismissDisc = (id: string) => void save(() => playbookApi.dismissEntry(id),
    d => { const e = findEntry(d, id); if (e) { e.provisional = false; e.status = 'archived'; } });
  const onLock = (id: string) => void save(() => playbookApi.acceptInbox(id),
    d => {
      const p = d.inbox.find(x => x.id === id);
      if (!p || p.type === 'challenge') return;
      const old = p.replaces ? d.entries.find(e => e.id === p.replaces && e.status === 'active') : undefined;
      d.entries.push({ id: p.id, ch: p.target, text: p.fact || p.text, source: p.source, ref: null, conf: p.conf || 'med', ts: today(), kind: p.kind || 'default', scope: ['global'], status: 'active', ...(old ? { supersedes: old.id, ...(old.pinned ? { pinned: true } : {}) } : {}) });
      if (old) { old.status = 'superseded'; old.pinned = false; }
      d.inbox = d.inbox.filter(x => x.id !== id);
    });
  const onDismissInbox = (id: string) => void save(() => playbookApi.dismissInbox(id),
    d => { d.inbox = d.inbox.filter(x => x.id !== id); });
  const onAllowException = (id: string) => void save(() => playbookApi.resolveChallenge(id, 'exception'),
    d => { const p = d.inbox.find(x => x.id === id); const rule = p?.type === 'challenge' ? d.entries.find(e => e.id === p.targetId) : undefined; if (p?.type === 'challenge' && rule) d.entries.push({ id: `${p.id}-exception`, ch: rule.ch, text: p.exception || p.text, source: 'user', ref: null, conf: 'high', ts: today(), kind: 'default', scope: p.scope || rule.scope, status: 'active', exceptionTo: rule.id }); d.inbox = d.inbox.filter(x => x.id !== id); });
  const onKeepRule = (id: string) => void save(() => playbookApi.resolveChallenge(id, 'keep'),
    d => { d.inbox = d.inbox.filter(x => x.id !== id); });
  const onPromote = (bid: string) => void save(() => playbookApi.promoteBranch(bid),
    d => { const b = d.branches.find(x => x.id === bid); if (!b) return; d.chapters.push({ id: b.id, name: b.name, blurb: b.blurb || '' }); b.entries.forEach(e => { e.ch = b.id; d.entries.push(e); }); d.branches = d.branches.filter(x => x.id !== bid); });
  /** Owner adds a fact by hand; resolves true once saved so the form can close. */
  /** `id` replaces `oldId`: the older entry is retired, kept as "replaced". */
  const onReplace = (id: string, oldId: string) => void save(() => playbookApi.replaceEntry(id, oldId),
    d => {
      const old = d.entries.find(e => e.id === oldId); const next = d.entries.find(e => e.id === id);
      if (!old || !next) return;
      old.status = 'superseded'; next.supersedes = old.id;
      if (old.pinned) { next.pinned = true; old.pinned = false; }
    });
  const replaceCandidates = (e: PlaybookEntry) => (data?.entries || [])
    .filter(x => x.ch === e.ch && x.id !== e.id && x.status === 'active' && !x.provisional);
  const onAddFact = (ch: string, text: string, kind: PlaybookKind) => save(() => playbookApi.addEntry({ ch, text, kind }),
    d => {
      const e: PlaybookEntry = { id: `${ch}-${Date.now()}`, text, source: 'user', ref: null, conf: 'high', kind, scope: ['global'], ts: today(), status: 'active' };
      const b = d.branches.find(x => x.id === ch);
      if (b) b.entries.push(e); else d.entries.push({ ...e, ch });
    });

  const byId = useMemo(() => {
    const m: Record<string, PlaybookEntry> = {};
    if (data) [...data.entries, ...data.branches.flatMap(b => b.entries)].forEach(e => { m[e.id] = e; });
    return m;
  }, [data]);

  // ---- preview switcher bar (design-system segmented control) ----
  if (loading) return <div className="flex h-full flex-col bg-[var(--surface-canvas)]" style={{ fontFamily: 'var(--font-geist)' }}><CenterMsg>{t('playbook.loading')}</CenterMsg></div>;
  if (error || !data) return <div className="flex h-full flex-col bg-[var(--surface-canvas)]" style={{ fontFamily: 'var(--font-geist)' }}><CenterMsg>{error || t('playbook.empty')}</CenterMsg></div>;

  const entryProps = { byId, query, onEditStart: setEditingId, onEditSave, onEditCancel: () => setEditingId(null), onTogglePin, onRetire, onConfirm, onDismissDisc, replaceCandidates, onReplace };
  const activeCount = data.entries.filter(e => e.status === 'active' && !e.provisional).length;
  const pinnedCount = data.entries.filter(e => e.pinned && e.status === 'active' && !e.provisional).length;
  const isBig = activeCount > 40;
  const chapName = (id?: string) => data.chapters.find(c => c.id === id)?.name || data.branches.find(b => b.id === id)?.name || id || '';

  // ---- search view ----
  const q = query.trim();
  const searching = q.length >= 2;
  const hits = searching ? (() => {
    const ql = q.toLowerCase();
    const all = [...data.entries, ...data.branches.flatMap(b => b.entries)].filter(e => e.text.toLowerCase().includes(ql) && passesFilter(e, filter));
    const jr = data.journal.filter(j => j.text.toLowerCase().includes(ql));
    return { all, jr };
  })() : null;

  return (
    <div className="ewb-playbook flex h-full flex-col bg-[var(--surface-canvas)]" style={{ fontFamily: 'var(--font-geist)' }}>
      {/* one scroll container so the sticky header and the body share the same
          scrollbar gutter — their left AND right content edges stay aligned. */}
      <div className="flex-1 overflow-y-auto settings-overlay-scroll" style={{ scrollbarGutter: 'stable' }}>
      {/* header — search + dashboard stats + preview tabs. Padding (40px L/R,
          40/20 T/B) + no bottom border to match the Connectors tab (#631). */}
      <div className="sticky top-0 z-20 px-10 pb-5 pt-10" style={{ background: 'var(--surface-canvas)' }}>
        <div className="flex items-center" style={{ gap: 8 }}>
          {/* --field-bg: the design system's search field. Same #1C1C1C as
              before in dark; a visible #F2F2F2 field in light instead of white
              on the near-white canvas. */}
          {/* min-w-0: the field gives way, so the filter stays inside the panel. */}
          <div className="flex min-w-0 flex-1 items-center" style={{ height: 32, backgroundColor: 'var(--field-bg)', borderRadius: 6, padding: '0 9px', gap: 6 }}>
            <Search size={14} color="var(--text-placeholder)" strokeWidth={2} className="shrink-0" />
            <input type="text" value={query} onChange={(e) => setQuery(e.target.value)} aria-label={t('playbook.search.ariaLabel')} placeholder={t('playbook.search.placeholder')}
              className="ewb-connector-search-input min-w-0 flex-1 bg-transparent outline-none border-none"
              style={{ fontFamily: 'var(--font-content)', fontSize: 13, fontWeight: 500, lineHeight: '16px', color: 'var(--G1-DM)', padding: 0, margin: 0 }} />
            {query && <button type="button" data-styled aria-label={t('playbook.search.clear')} onClick={() => setQuery('')} className="flex shrink-0" style={{ color: 'var(--text-placeholder)', background: 'none', border: 'none', cursor: 'pointer' }}><X size={14} /></button>}
          </div>
          <FilterDropdown value={filter} onChange={setFilter} />
        </div>
        {notice && (
          <div role="alert" className="mt-3 flex items-start gap-2 rounded-[8px] bg-[var(--surface-composer)] px-3 py-2 text-[12px] leading-[1.5] text-[var(--text-muted)]">
            <span className="min-w-0 flex-1">{notice}</span>
            <button type="button" data-styled aria-label={t('common.dismiss')} onClick={() => setNotice(null)} className={cn('flex shrink-0 rounded-[6px]', FOCUS)} style={{ color: 'var(--text-dim)', background: 'none', border: 'none', cursor: 'pointer' }}><X size={12} /></button>
          </div>
        )}

      </div>

      {/* citation trail */}
      {data.lastChange && !searching && (
        <div className={cn('mx-10 mt-3 overflow-hidden', SURFACE)}>
          <button type="button" data-styled aria-expanded={citeOpen} onClick={() => setCiteOpen(o => !o)} className={cn('flex w-full items-center gap-2.5 px-4 py-3 text-start', FOCUS)} style={{ color: 'var(--text-muted)' }}>
            <span className="min-w-0 flex-1 truncate text-[13px]">
              <span className="font-medium text-[var(--text-muted)]">{data.lastChange.title}</span>
              <span className="text-[var(--text-dim)]"> · {t('playbook.lastChange.memories', { count: data.lastChange.used.length })}</span>
            </span>
            {citeOpen
              ? <ChevronUp size={14} className="shrink-0 text-[var(--text-dim)]" />
              : <ChevronDown size={14} className="shrink-0 text-[var(--text-dim)]" />}
          </button>
          {/* animated reveal (matches the chapter dropdowns) */}
          <div className={cn('grid transition-[grid-template-rows] duration-200 ease-out', citeOpen ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]')}>
            <div className="overflow-hidden">
              <div className="px-4 pb-3.5">
                <div className="mb-2 text-[11px] uppercase tracking-[0.08em] text-[var(--text-placeholder)]">{t('playbook.lastChange.memoriesUsed')}</div>
                <div className="flex flex-col gap-1">
                  {data.lastChange.used.map(id => byId[id]).filter(Boolean).map(e => (
                    <button type="button" data-styled key={e.id} onClick={() => { const el = document.getElementById(`pb-ent-${e.id}`); el?.scrollIntoView({ behavior: 'smooth', block: 'center' }); }}
                      className={cn('flex w-full items-center gap-2 rounded-[8px] bg-[var(--border-composer)] px-2.5 py-2 text-start text-[12px] transition-colors hover:bg-[var(--surface-hover)]', FOCUS)} style={{ color: 'var(--text-muted)' }}>
                      <span className="h-1.5 w-1.5 shrink-0 rounded-full" style={{ background: (SOURCE_META[e.source] || SOURCE_META.user).color }} />
                      <span className="min-w-0 flex-1 truncate">{e.text}</span>
                    </button>
                  ))}
                </div>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* body — 40px L/R + 100px bottom tail to match the Connectors tab. No
          top padding: the header's pb-5 (20px) already supplies the gap to the
          first chapter, so pt-10 here was doubling it into a ~60px gap (#631). */}
      <div className="px-10 pb-[100px] pt-0">
        {searching && hits ? (
          <>
            <div className="mb-1 mt-4 text-[12px] text-[var(--text-dim)]">
              <b className="text-[var(--text-muted)] tabular-nums">{hits.all.length + hits.jr.length}</b> {t('playbook.search.matches', { count: hits.all.length + hits.jr.length, q })}
              <span className="text-[var(--text-placeholder)]"> · {t('playbook.search.across')}</span>
            </div>
            {hits.all.length + hits.jr.length === 0 && (
              <div className="mt-4"><EmptyState icon={<Search size={15} />}>{t('playbook.search.noMatches', { q })}</EmptyState></div>
            )}
            {hits.all.map(e => (
              <EntryCard key={e.id} entry={e} {...entryProps} editing={editingId === e.id} variant="flat"
                chapterName={chapName(e.ch || data.branches.find(b => b.entries.some(x => x.id === e.id))?.id)} />
            ))}
            {hits.jr.map((j, i) => (
              <div key={i} className={cn('my-2.5 p-3.5', SURFACE)}>
                <div className="text-[13px] leading-[1.6] text-[var(--text-muted)]">{highlight(j.text, q)}</div>
                <div className="mt-2.5 flex items-center gap-2 text-[11px] text-[var(--text-placeholder)]"><span className="rounded-[6px] bg-[var(--border-composer)] px-2 py-0.5 uppercase tracking-wide">{t('playbook.search.journalTag')}</span><span className="flex-1" />{fmtDate(j.ts)}{j.ref ? ` · #${j.ref}` : ''}</div>
              </div>
            ))}
          </>
        ) : (
          <>
            {/* a brand-new Playbook: offer to read the site (the import) */}
            {data.state === 'new' && (
              // Lifted by --composer-shadow, the composer's own elevation: white
              // on the #FDFDFD canvas has no edge in light, and the token is
              // `none` in dark, where brightness already separates it.
              <div className={cn('mt-4 flex items-start gap-3 px-4 py-3.5', SURFACE)} style={{ boxShadow: 'var(--composer-shadow)' }}>
                <span className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-[7px] bg-[var(--border-composer)] text-[var(--text-muted)]"><Globe size={13} /></span>
                <div className="min-w-0 flex-1">
                  <div className="text-[13.5px] font-medium text-[var(--text-muted)]">{t('playbook.start.title')}</div>
                  <div className="mt-1 text-[12.5px] leading-[1.5] text-[var(--text-dim)]">{t('playbook.start.body')}</div>
                  {canEdit && <div className="mt-3"><Button primary onClick={() => chatInputBus.submit(READ_SITE_REQUEST)}>{t('playbook.start.readMySite')} <ArrowRight size={11} /></Button></div>}
                </div>
              </div>
            )}

            {/* import summary — collapsible like the other sections */}
            {data.state === 'import' && (
              <div className="mt-4">
                <Collapsible open={openImport} onToggle={() => setOpenImport(o => !o)}
                  header={<>
                    <span className="shrink-0 text-[13.5px] font-medium text-[var(--text-muted)]">{t('playbook.import.heading')}</span>
                    <span className="min-w-0 flex-1 truncate text-[12px] text-[var(--text-dim)]">{t('playbook.import.toConfirm', { n: data.import?.found ?? data.entries.filter(e => e.provisional).length })}</span>
                  </>}>
                  <div className="px-1 text-[13px] leading-[1.6] text-[var(--text-muted)]" style={{ fontFamily: 'var(--font-geist)' }}>
                    {t('playbook.import.found.before')} <b className="font-semibold text-[var(--text-body)]">{data.import?.found ?? data.entries.filter(e => e.provisional).length}</b> {t('playbook.import.found.after', { scanned: data.import?.scanned || t('playbook.import.yourSite') })}
                  </div>
                </Collapsible>
              </div>
            )}

            {/* discovery review: shown whenever guesses are waiting, not only
                during a first import (the owner can read the site again) */}
            {(() => {
              const prov = data.entries.filter(e => e.provisional && e.status === 'active');
              if (!prov.length) return null;
              return (
                <div className="mt-2">
                  <Collapsible open={openDiscovered} onToggle={() => setOpenDiscovered(o => !o)}
                    header={<>
                      <span className="shrink-0 text-[13.5px] font-medium text-[var(--text-muted)]">{t('playbook.discovered.heading')}</span>
                      <span className="min-w-0 flex-1 truncate text-[12px] text-[var(--text-dim)]">{t('playbook.discovered.note')}</span>
                      <span className="ms-auto shrink-0 rounded-full bg-[var(--border)] px-2 py-0.5 text-[11px] tabular-nums text-[var(--text-muted)]">{prov.length}</span>
                    </>}>
                    {prov.map(e => <EntryCard key={e.id} entry={e} {...entryProps} editing={editingId === e.id} variant="discovered" />)}
                  </Collapsible>
                </div>
              );
            })()}

            {/* review inbox */}
            {data.inbox.length > 0 && (
              <>
                <SectionHeader count={data.inbox.length} note={t('playbook.inbox.note')}>{t('playbook.inbox.heading')}</SectionHeader>
                {data.inbox.map(p => {
                  const isChal = p.type === 'challenge';
                  const isOpen = !collapsedNeeds.has(p.id);
                  return (
                    <div key={p.id} className="my-3">
                      <Collapsible open={isOpen}
                        onToggle={() => setCollapsedNeeds(s => { const n = new Set(s); n.has(p.id) ? n.delete(p.id) : n.add(p.id); return n; })}
                        header={<>
                          <span className="shrink-0 rounded-full bg-[var(--surface-hover)] px-2 py-0.5 text-[10.5px] uppercase tracking-wide text-[var(--text-muted)]">{isChal ? t('playbook.inbox.challenge') : t('playbook.inbox.proposal')}</span>
                          <span className="min-w-0 flex-1 truncate text-[11px] text-[var(--text-placeholder)]">{isChal ? t('playbook.inbox.challengeNote') : t('playbook.inbox.addToNote', { chapter: chapName(p.target) })}</span>
                        </>}>
                        <div className="text-[13px] leading-[1.6] text-[var(--text-muted)]">{p.text}</div>
                        {!isChal && p.replaces && byId[p.replaces] && (
                          <div className="mt-2.5 flex items-start gap-1.5 text-[12px] leading-[1.5] text-[var(--text-dim)]">
                            <RotateCcw size={11} className="mt-[3px] shrink-0" />
                            <span>{t('playbook.inbox.replaces.before')} <span className="text-[var(--text-muted)] line-through">{byId[p.replaces].text}</span>{t('playbook.inbox.replaces.after')}</span>
                          </div>
                        )}
                        {!isChal && <div className="mt-3 flex flex-wrap items-center gap-1.5"><SourceChip source={p.source} />{p.kind && <KindChip kind={p.kind} />}</div>}
                        <div className="mt-4 flex flex-wrap gap-2.5">
                          {isChal
                            ? !canEdit ? null : <><Button primary onClick={() => onAllowException(p.id)}>{t('playbook.inbox.allowException')}</Button><Button onClick={() => onKeepRule(p.id)}>{t('playbook.inbox.keepRule')}</Button></>
                            : !canEdit ? null : <><Button primary onClick={() => onLock(p.id)}>{t('playbook.inbox.addTo', { chapter: chapName(p.target) })}</Button><Button onClick={() => onDismissInbox(p.id)}>{t('common.dismiss')}</Button></>}
                        </div>
                      </Collapsible>
                    </div>
                  );
                })}
              </>
            )}

            {/* chapters */}
            <SectionHeader note={isBig ? t('playbook.chapters.noteBig') : t('playbook.chapters.note')}>{t('playbook.chapters.heading')}</SectionHeader>
            {isBig && (
              <div className="mb-2 rounded-[10px] bg-[var(--surface-composer)] px-3.5 py-2.5 text-[12px] leading-[1.5] text-[var(--text-dim)]">
                {t('playbook.chapters.large.before')}<b>{activeCount}</b> {t('playbook.chapters.large.middle')} <b>{t('playbook.chapters.large.search')}</b> {t('playbook.chapters.large.after')}
              </div>
            )}
            {data.chapters.map((c) => {
              const all = data.entries.filter(e => e.ch === c.id);
              const live = all.filter(e => e.status === 'active' && !e.provisional && passesFilter(e, filter));
              const old = all.filter(e => e.status !== 'active' && passesFilter(e, filter));
              const isOpen = openChapter === c.id;
              return (
                <Collapsible key={c.id} open={isOpen}
                  onToggle={() => setOpenChapter(prev => prev === c.id ? null : c.id)}
                  header={<>
                    <span className="shrink-0 text-[13.5px] font-medium text-[var(--text-muted)]">{c.name}</span>
                    <span className="min-w-0 flex-1 truncate text-[12px] text-[var(--text-dim)]">{c.blurb}</span>
                    <span className={cn('ms-auto shrink-0 rounded-full px-2 py-0.5 text-[11px] tabular-nums', live.length ? 'bg-[var(--border-composer)] text-[var(--text-muted)]' : 'text-[var(--text-placeholder)]')}>{live.length}</span>
                  </>}>
                  {live.length ? live.map(e => <EntryCard key={e.id} entry={e} {...entryProps} editing={editingId === e.id} />)
                    : filter !== 'all' ? (
                      <div className="px-1 py-1.5 text-[12.5px] leading-[1.5] text-[var(--text-dim)]">{t('playbook.chapters.noFilterMatch', { chapter: c.name })}</div>
                    ) : (data.state === 'new' || data.state === 'import') && (
                      <div className="flex items-center gap-2.5 px-1 py-1.5">
                        <span className="flex h-5 w-5 shrink-0 items-center justify-center rounded-[6px] bg-[var(--border-composer)] text-[var(--text-placeholder)]"><BookOpen size={14} /></span>
                        <span className="text-[12.5px] leading-[1.5] text-[var(--text-dim)]">{data.state === 'import' ? t('playbook.chapters.importEmpty') : t('playbook.chapters.newEmpty', { chapter: c.name.toLowerCase() })}</span>
                      </div>
                    )}
                  {old.length > 0 && <ArchiveDrawer entries={old} entryProps={entryProps} editingId={editingId} />}
                  <AddFact where={c.name} onAdd={(text, kind) => onAddFact(c.id, text, kind)} />
                </Collapsible>
              );
            })}

            {/* always remembered — collapsible pill, separated from the chapters */}
            <div className="mt-6 border-t border-[var(--border-input)] pt-6">
              {(() => {
                const pinned = data.entries.filter(e => e.pinned && e.status === 'active' && !e.provisional && passesFilter(e, filter));
                return (
                  <Collapsible open={openAlways} onToggle={() => setOpenAlways(o => !o)}
                    header={<>
                      <span className="shrink-0 text-[13.5px] font-medium text-[var(--text-muted)]">{t('playbook.always.heading')}</span>
                      <span className="min-w-0 flex-1 truncate text-[12px] text-[var(--text-dim)]">{t('playbook.always.note')}</span>
                      <span className={cn('ms-auto shrink-0 rounded-full px-2 py-0.5 text-[11px] tabular-nums', pinnedCount ? 'bg-[var(--border)] text-[var(--text-muted)]' : 'text-[var(--text-placeholder)]')}>{pinnedCount}</span>
                    </>}>
                    {pinned.length
                      ? pinned.map(e => {
                          const m = SOURCE_META[e.source] || SOURCE_META.user;
                          return (
                            <div key={e.id} title={e.pinWhy || ''} className="flex items-center gap-3 border-t border-[var(--border-input)] px-1 py-2.5 text-[13px] text-[var(--text-muted)] first:border-t-0">
                              <Star size={12} fill="currentColor" className="shrink-0 text-[var(--text-muted)]" />
                              <span className="min-w-0 flex-1 truncate">{e.text}</span>
                              <span className="h-1.5 w-1.5 shrink-0 rounded-full" style={{ background: m.color }} title={t(m.labelKey)} />
                            </div>
                          );
                        })
                      : <div className="px-1 py-1.5 text-[12.5px] leading-[1.5] text-[var(--text-dim)]">{data.state === 'import'
                          ? <>{t('playbook.always.nothingYet')} <span className="text-[var(--text-muted)]">{t('playbook.always.confirmDiscovery')}</span> {t('playbook.always.toAlwaysRemember')}</>
                          : <>{t('playbook.always.nothingYet')} <span className="text-[var(--text-muted)]">{t('playbook.always.pinAnEntry')}</span> {t('playbook.always.pinHint')}</>}</div>}
                  </Collapsible>
                );
              })()}
            </div>

            {/* experiments */}
            {data.branches.length > 0 && (
              <>
                <SectionHeader count={data.branches.length} note={t('playbook.branches.note')}>{t('playbook.branches.heading')}</SectionHeader>
                {data.branches.map(b => {
                  const isOpen = openBranch === b.id;
                  return (
                    <Collapsible key={b.id} open={isOpen}
                      onToggle={() => setOpenBranch(prev => prev === b.id ? null : b.id)}
                      header={<>
                        <span className="shrink-0 text-[13.5px] font-medium text-[var(--text-muted)]">{b.name}</span>
                        <span className="min-w-0 flex-1 truncate text-[12px] text-[var(--text-dim)]">{b.blurb}</span>
                        <span className="shrink-0 rounded-full bg-[var(--border-composer)] px-2 py-0.5 text-[11px] tabular-nums text-[var(--text-muted)]">{b.entries.filter(e => passesFilter(e, filter)).length}</span>
                      </>}>
                      {b.entries.filter(e => passesFilter(e, filter)).map(e => <EntryCard key={e.id} entry={e} {...entryProps} editing={editingId === e.id} variant="branch" />)}
                      <AddFact where={b.name} onAdd={(text, kind) => onAddFact(b.id, text, kind)} />
                      <div className="mt-2 flex items-center justify-between gap-2 px-1 pt-1 text-[11px] text-[var(--text-placeholder)]">
                        <span className="min-w-0 truncate">{b.opened ? t('playbook.branches.opened', { date: fmtDate(b.opened) }) : ''}</span>
                        {canEdit && <Button onClick={() => onPromote(b.id)}>{t('playbook.branches.makePermanent')} <ArrowRight size={11} /></Button>}
                      </div>
                    </Collapsible>
                  );
                })}
              </>
            )}

            {/* recently learned — same chapter-pill style */}
            {data.recentlyLearned.length > 0 && (
              <div className="mt-2">
                <Collapsible open={openQuiet.has('recent')} onToggle={() => toggleQuiet('recent', setOpenQuiet)}
                  header={<>
                    <span className="shrink-0 text-[13.5px] font-medium text-[var(--text-muted)]">{t('playbook.recent.heading')}</span>
                    <span className="min-w-0 flex-1 truncate text-[12px] text-[var(--text-dim)]">{t('playbook.recent.note')}</span>
                    <span className="ms-auto shrink-0 rounded-full bg-[var(--border)] px-2 py-0.5 text-[11px] tabular-nums text-[var(--text-muted)]">{data.recentlyLearned.length}</span>
                  </>}>
                  {data.recentlyLearned.map(r => (
                    <div key={r.id} className="flex items-start gap-3 border-t border-[var(--border)] py-3 text-[13px] leading-[1.5] text-[var(--text-muted)] first:border-t-0">
                      <span className="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full" style={{ background: (SOURCE_META[r.source] || SOURCE_META.agent).color }} />
                      <span className="min-w-0 flex-1">{r.text} <span className="text-[11px] text-[var(--text-placeholder)]">→ {chapName(r.ch)}</span></span>
                      <span className="shrink-0 whitespace-nowrap text-[11px] text-[var(--text-placeholder)]">{fmtDate(r.ts)}</span>
                    </div>
                  ))}
                </Collapsible>
              </div>
            )}

            {/* journal — same chapter-pill style */}
            {data.journal.length > 0 && (
              <div className="mt-2">
                <Collapsible open={openQuiet.has('journal')} onToggle={() => toggleQuiet('journal', setOpenQuiet)}
                  header={<>
                    <span className="shrink-0 text-[13.5px] font-medium text-[var(--text-muted)]">{t('playbook.journal.heading')}</span>
                    <span className="min-w-0 flex-1 truncate text-[12px] text-[var(--text-dim)]">{t('playbook.journal.note')}</span>
                    <span className="ms-auto shrink-0 rounded-full bg-[var(--border)] px-2 py-0.5 text-[11px] tabular-nums text-[var(--text-muted)]">{data.journal.length}</span>
                  </>}>
                  <div className="mb-2 mt-1 text-[12px] leading-[1.5] text-[var(--text-dim)]">{t('playbook.journal.body')}</div>
                  {data.journal.map((j, i) => (
                    <div key={i} className="flex items-start gap-3 border-t border-[var(--border)] py-3 first:border-t-0">
                      <span className="min-w-0 flex-1 text-[13px] leading-[1.6] text-[var(--text-muted)]">{j.text}</span>
                      <span className="shrink-0 whitespace-nowrap text-[11px] font-medium tracking-wide text-[var(--text-placeholder)]">{fmtDate(j.ts)}{j.ref ? ` · #${j.ref}` : ''}</span>
                    </div>
                  ))}
                </Collapsible>
              </div>
            )}
          </>
        )}
      </div>
      </div>
    </div>
  );
}

function toggleQuiet(key: string, set: React.Dispatch<React.SetStateAction<Set<string>>>) {
  set(s => { const n = new Set(s); n.has(key) ? n.delete(key) : n.add(key); return n; });
}

function ArchiveDrawer({ entries, entryProps, editingId }: { entries: PlaybookEntry[]; entryProps: any; editingId: string | null }) {
  const [open, setOpen] = useState(false);
  const { t } = useT();
  return (
    <div>
      <button type="button" data-styled aria-expanded={open} onClick={() => setOpen(o => !o)} className={cn('flex items-center gap-1.5 rounded-md px-1 pb-1 pt-2 text-[12px] transition-colors hover:text-[var(--text-muted)]', FOCUS)} style={{ color: 'var(--text-dim)' }}>
        {open ? <ChevronUp size={12} className="text-[var(--text-placeholder)]" /> : <ChevronDown size={12} className="text-[var(--text-placeholder)]" />} {t('playbook.archive.toggle', { n: entries.length })}
      </button>
      {open && <div className="ms-1.5 border-s border-[var(--border)] ps-2.5">{entries.map(e => <EntryCard key={e.id} entry={e} {...entryProps} editing={editingId === e.id} />)}</div>}
    </div>
  );
}

// The backend's own error text is not passed through apiFetch, so the panel
// words each case itself, by status.
function loadErrorMessage(e: unknown): string {
  if (e instanceof ApiError && e.status === 404) return translate('playbook.error.notEnabled');
  return translate('playbook.error.load');
}
function saveErrorMessage(e: unknown): string {
  const status = e instanceof ApiError ? e.status : 0;
  if (status === 404 || status === 409) return translate('playbook.error.conflict');
  if (status === 400) return translate('playbook.error.badRequest');
  if (status === 503) return translate('playbook.error.unavailable');
  return translate('playbook.error.save');
}

function CenterMsg({ children }: { children: React.ReactNode }) {
  return <div className="flex h-full items-center justify-center px-6 text-center text-[13px] text-[var(--text-dim)]" style={{ fontFamily: 'var(--font-geist)' }}>{children}</div>;
}

export default PlaybookPanel;
