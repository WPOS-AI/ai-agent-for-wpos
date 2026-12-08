/* ── Site Agents panel ─────────────────────────────────────────
   The site's visitor-facing AI agent, as its own surface (left
   sidebar, new-tab launcher, wp-admin menu). Same page pattern as
   Abilities and Connectors: sticky header, 40px side padding, cards.

   Overview · Conversations · Leads · Assistant · Appearance · AI.
   Assistant and Appearance edit one draft with a save bar, so the
   live preview follows every keystroke and nothing is saved by
   accident. Everything here is also an ability (wpos-site-agents/*),
   so the WPOS chat can do any of it; "Fix with WPOS" hands work over. */

import * as React from 'react';
import { ChevronLeft, ChevronRight, ExternalLink, Plus, RefreshCw, Sparkles, Trash2 } from 'lucide-react';
import {
  receptionistApi,
  errorText,
  type Provider,
  type ReceptionistState,
  type SupplyMode,
  type Theme,
} from '../../../services/receptionistApi';
import { chatInputBus } from '../../../services/chatInputBus';
import { isHandoffLocked } from '../../../utils/handoff';
import { useT } from '../../../i18n/react';
import { useChat } from '../../../context/ChatContext';
import { ToastStack, useToasts } from '../../Toast';
import { assistantTabBus } from '../../../services/assistantTabBus';
import { Setup } from './Setup';
import { ModelCombobox } from './ModelCombobox';
import { TestChat } from './TestChat';
import { Appearance, Behaviour, Conversations, Leads, OUTCOME_TONE, QualityChecks, Routing, SkillsSection, ExperiencesSection, BotProtection, salesLine, diffDraft, draftFrom, type Draft } from './sections';
import { VoiceSection } from './VoiceSection';
import {
  Banner, Button, C, Card, CardHead, Empty, Field, FONT, Input, Pill, Segments, SectionTabs, Skeleton, Spark, Stat, Switch,
  t11, t12, t13, usd, paint, safeHref } from './ui';

type Section = 'overview' | 'conversations' | 'leads' | 'assistant' | 'skills' | 'experiences' | 'appearance' | 'voice' | 'ai';

const PROVIDER_LABEL: Record<Provider, string> = { anthropic: 'Anthropic', openai: 'OpenAI', google: 'Google Gemini', openrouter: 'OpenRouter', elevenlabs: 'ElevenLabs (voice)' };
const KEY_PLACEHOLDER: Record<Provider, string> = { anthropic: 'sk-ant-…', openai: 'sk-…', google: 'AIza…', openrouter: 'sk-or-…', elevenlabs: 'sk_…' };

/** 'new' = the "Add an assistant" wizard on its own (it lives in its own right-panel tab). */
/**
 * Is the panel on screen? The right panel keeps every tab's body mounted and hides the inactive ones with
 * `visibility: hidden`, so "mounted" says nothing; the computed style does. A panel that is not yet in the
 * DOM counts as shown, so a first load is never skipped.
 */
export function panelIsShown(el: HTMLElement | null): boolean {
  if (!el || !el.isConnected) return true;
  const style = window.getComputedStyle(el);
  return style.visibility !== 'hidden' && style.display !== 'none';
}

export function ReceptionistPanel({ mode = 'full' }: { mode?: 'full' | 'new' } = {}) {
  const { t } = useT();
  const [state, setState] = React.useState<ReceptionistState | null>(null);
  const [loadError, setLoadError] = React.useState<string | null>(null);
  const [section, setSection] = React.useState<Section>('overview');
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);
  const [draft, setDraft] = React.useState<Draft | null>(null);
  const [base, setBase] = React.useState<Draft | null>(null);
  const [creating, setCreating] = React.useState(mode === 'new');
  const panelRef = React.useRef<HTMLDivElement>(null);

  const adopt = React.useCallback((s: ReceptionistState, keepDraft = false) => {
    // Stay on the assistant the server answered about (a new one, after setup).
    if (s.agent) receptionistApi.select(s.agent.id);
    setState(s);
    const d = draftFrom(s);
    setBase(d);
    if (!keepDraft) setDraft(d);
  }, []);

  const load = React.useCallback(async (quiet = false) => {
    try {
      if (!quiet) setLoadError(null);
      adopt(await receptionistApi.get(), quiet);
    } catch (e) {
      if (!quiet) setLoadError(errorText(e, t('receptionist.error.load')));
    }
  }, [adopt, t]);

  React.useEffect(() => { void load(); }, [load]);

  // An assistant was made in the wizard tab: pick it up here and land on its overview.
  React.useEffect(() => {
    if (mode === 'new') return;
    return assistantTabBus.onCreated(() => { setSection('overview'); void load(true); });
  }, [mode, load]);

  // Fresh numbers on every tab (the Leads count and its tab badge change while it is open), every 30s and the
  // moment the browser tab or window comes back into focus, but only while this panel is the one on screen.
  React.useEffect(() => {
    if (mode === 'new') return; // the wizard has nothing live to keep fresh
    const refresh = () => { if (document.visibilityState === 'visible' && panelIsShown(panelRef.current)) void load(true); };
    const id = window.setInterval(refresh, 30_000);
    document.addEventListener('visibilitychange', refresh);
    window.addEventListener('focus', refresh);
    return () => {
      window.clearInterval(id);
      document.removeEventListener('visibilitychange', refresh);
      window.removeEventListener('focus', refresh);
    };
  }, [mode, load]);

  const run = async (fn: () => Promise<ReceptionistState>, done?: string) => {
    setBusy(true); setError(null); setNotice(null);
    try {
      adopt(await fn());
      if (done) setNotice(done);
    } catch (e) {
      setError(errorText(e, t('receptionist.error.generic')));
    } finally {
      setBusy(false);
    }
  };

  /* "WPOS credits are not available" and its kin are an app-level problem, so they
     join the notification slot above the chat input (same as credits, uploads, …)
     instead of sitting inside this panel. */
  const { pushNotification, dismissNotification } = useChat();
  const supplyProblem = state?.agent && state.usage?.supply && !state.usage.supply.mode ? supplyLine(state, t) : '';
  React.useEffect(() => {
    // The wizard tab shares this banner id with the main panel; only the main panel may push it and, on unmount, dismiss it.
    if (mode === 'new' || !supplyProblem) return;
    pushNotification({
      id: 'site-agent-supply', type: 'error', message: supplyProblem, dismissible: true,
      actionLabel: t('receptionist.overview.fixAi'), actionStyle: 'button', onAction: () => setSection('ai'),
    });
    return () => dismissNotification('site-agent-supply');
  }, [mode, supplyProblem, pushNotification, dismissNotification, t]);

  const patch = base && draft ? diffDraft(base, draft) : {};
  const dirty = Object.keys(patch).length > 0;
  // Starter questions and an uploaded avatar are deliberate, confirmed actions: they save themselves (only that field), other unsaved edits stay a draft.
  const saveTheme = async (themePatch: Partial<Theme>) => {
    setBusy(true); setError(null); setNotice(null);
    try {
      adopt(await receptionistApi.update({ theme: themePatch }), true);
      setDraft((d) => (d ? { ...d, theme: { ...d.theme, ...themePatch } } : d));
      setNotice(t('receptionist.saved'));
    } catch (e) {
      setError(errorText(e, t('receptionist.error.generic')));
    } finally {
      setBusy(false);
    }
  };
  const showSaveBar = dirty && (section === 'assistant' || section === 'skills' || section === 'appearance' || section === 'leads');
  const setD = (p: Partial<Draft>) => setDraft((d) => (d ? { ...d, ...p } : d));

  // Results are toasts (bottom-right, over everything), so they are seen wherever the panel is scrolled.
  // Confirmations fade on their own; an error stays until it is closed.
  const { toasts, push: pushToast, dismiss: dismissToast } = useToasts();
  React.useEffect(() => {
    if (!notice) return;
    pushToast({ variant: 'success', title: notice, durationMs: 3000 });
    setNotice(null);
  }, [notice, pushToast]);
  React.useEffect(() => {
    if (!error) return;
    pushToast({ variant: 'error', title: error });
    setError(null);
  }, [error, pushToast]);

  // Don't lose edits to a closed tab.
  React.useEffect(() => {
    if (!dirty) return;
    const warn = (e: BeforeUnloadEvent) => { e.preventDefault(); e.returnValue = ''; };
    window.addEventListener('beforeunload', warn);
    return () => window.removeEventListener('beforeunload', warn);
  }, [dirty]);

  if (isHandoffLocked()) {
    return <Shell><Empty title={t('receptionist.title')} sub={t('receptionist.handoff')} /></Shell>;
  }
  if (!state) {
    return (
      <Shell>
        {loadError
          ? <Banner tone="danger" action={<Button onClick={() => load()}>{t('receptionist.retry')}</Button>}>{loadError}</Banner>
          : <div style={{ display: 'flex', flexDirection: 'column', gap: 12 }}><Skeleton h={28} w={240} /><Skeleton h={120} /><Skeleton h={220} /></div>}
      </Shell>
    );
  }
  if (!state.connected) {
    return <Shell><Empty title={t('receptionist.title')} sub={t('receptionist.notConnected')} /></Shell>;
  }
  if (!state.agent || creating) {
    return (
      <Shell>
        {state.error && <Banner tone="danger">{t('receptionist.error.backend')}</Banner>}
        <Setup state={state} isNew={creating && !!state.agent}
          onCancel={creating ? () => (mode === 'new' ? assistantTabBus.close() : setCreating(false)) : undefined}
          onDone={(s) => {
            adopt(s);
            if (mode === 'new') { assistantTabBus.created(); assistantTabBus.close(); return; }
            setCreating(false); setSection('overview'); setNotice(t('receptionist.setup.done'));
          }} />
      </Shell>
    );
  }

  const switchTo = (id: string) => {
    if (dirty && !window.confirm(t('receptionist.agents.discardEdits'))) return;
    receptionistApi.select(id);
    setSection('overview');
    setState(null);
    void load();
  };

  const agent = state.agent;
  const usage = state.usage;
  const live = state.show_on_site && agent.status === 'live';
  const accent = draft?.theme.accent || draft?.accent_color || agent.accent_color;

  const sections: { id: Section; label: string }[] = [
    { id: 'overview', label: t('receptionist.nav.overview') },
    { id: 'conversations', label: t('receptionist.nav.conversations') },
    { id: 'leads', label: `${t('receptionist.nav.leads')}${state.lead_counts.new ? ` · ${state.lead_counts.new}` : ''}` },
    { id: 'assistant', label: t('receptionist.nav.assistant') },
    { id: 'skills', label: `${t('receptionist.nav.skills')}${agent.skills?.length ? ` · ${agent.skills.length}` : ''}` },
    { id: 'experiences', label: t('receptionist.nav.experiences') },
    { id: 'appearance', label: t('receptionist.nav.appearance') },
    { id: 'voice', label: t('receptionist.nav.voice') },
    { id: 'ai', label: t('receptionist.nav.ai') },
  ];

  return (
    <Shell
      resetKey={section}
      outerRef={panelRef}
      header={
        <div style={{ border: '1px solid var(--B6-DM)', borderRadius: 'var(--radius-md)', boxSizing: 'border-box', padding: '14px 16px', display: 'flex', flexDirection: 'column', gap: 12 }}>
          <div style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: '10px 14px' }}>
            <span style={{ width: 32, height: 32, borderRadius: 16, background: accent, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', color: '#fff', fontFamily: FONT, fontWeight: 600, fontSize: 14, flexShrink: 0 }}>
              {(agent.name || '?').slice(0, 1).toUpperCase()}
            </span>
            <div style={{ flex: '1 1 180px', minWidth: 0, display: 'flex', flexDirection: 'column', gap: 3 }}>
              <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                <span style={{ fontFamily: FONT, fontSize: 16, lineHeight: '20px', fontWeight: 600, color: C.heading }}>{agent.name}</span>
                <Pill tone={live ? 'ok' : agent.status === 'paused' ? 'warn' : 'neutral'} dot>{live ? t('receptionist.status.live') : agent.status === 'paused' ? t('receptionist.status.paused') : t('receptionist.status.hidden')}</Pill>
              </div>
              <span style={{ ...t12, lineHeight: '16px' }}>{t(`receptionist.template.${agent.template}`)}</span>
            </div>
            <a href={safeHref(state.site_url)} target="_blank" rel="noopener noreferrer" className="connector-action-btn" style={{ display: 'inline-flex', alignItems: 'center', gap: 6, height: 30, padding: '0 12px', borderRadius: 8, border: `1px solid ${C.pillStroke}`, background: C.pill, ...t13, fontSize: 12, textDecoration: 'none' }}>
              <ExternalLink size={13} />{t('receptionist.openSite')}
            </a>
            <label style={{ display: 'flex', alignItems: 'center', gap: 8, ...t12 }}>
              {t('receptionist.showOnSite')}
              <Switch on={live} disabled={busy} label={t('receptionist.showOnSite')}
                onChange={(on) => run(() => receptionistApi.update(on ? { show_on_site: true, status: 'live' } : { show_on_site: false }), on ? (() => {
                  // Only one assistant serves the widget: say which one was switched off.
                  const other = state.agents.find((x) => x.id !== agent.id && x.shown && x.status === 'live');
                  return other ? t('receptionist.nowLiveReplaced', { name: other.name }) : t('receptionist.nowLive');
                })() : t('receptionist.nowHidden'))} />
            </label>
          </div>
          <AgentStrip agents={state.agents} currentId={agent.id} canAdd={state.agents.length < 5} onSwitch={switchTo} onNew={() => assistantTabBus.open()} />
        </div>
      }
      tabs={<SectionTabs<Section> label={t('receptionist.nav.label')} value={section} onChange={setSection} options={sections} />}
    >
      {state.error && <Banner tone="warn" action={<Button onClick={() => load()}>{t('receptionist.retry')}</Button>}>{t('receptionist.error.backend')}</Banner>}

      {section === 'overview' && <Overview state={state} accent={accent} busy={busy} onResync={() => run(() => receptionistApi.resync(), t('receptionist.overview.resynced'))} onOpen={setSection} onRefresh={() => load(true)} />}
      {section === 'conversations' && <Conversations />}
      {section === 'leads' && <Leads state={state} onCounts={() => load(true)} />}
      {section === 'leads' && draft && <Routing draft={draft} set={setD} state={state} />}
      {section === 'assistant' && draft && <Behaviour draft={draft} set={setD} adminEmail={state.admin_email} shop={state.shop} />}
      {section === 'skills' && draft && <SkillsSection draft={draft} set={setD} state={state} />}
      {section === 'skills' && !agent.primary && (
        <Card>
          <CardHead title={t('receptionist.agents.deleteTitle', { name: agent.name })} sub={t('receptionist.agents.deleteSub')}
            right={<Button kind="danger" disabled={busy} icon={<Trash2 size={13} />} onClick={() => {
              if (!window.confirm(t('receptionist.agents.deleteConfirm', { name: agent.name }))) return;
              void run(async () => { const r = await receptionistApi.deleteAgent(agent.id); receptionistApi.select(null); return r.state; }, t('receptionist.agents.deleted'));
            }}>{t('receptionist.agents.delete')}</Button>} />
        </Card>
      )}
      {section === 'experiences' && <ExperiencesSection agentName={agent.name} />}
      {section === 'appearance' && draft && <Appearance draft={draft} set={setD} onSaveTheme={saveTheme} busy={busy} barOpen={showSaveBar} />}
      {section === 'voice' && <VoiceSection state={state} busy={busy} run={run} adopt={adopt} />}
      {section === 'ai' && <AiProvider state={state} busy={busy} run={run} setError={setError} setNotice={setNotice} adopt={adopt} />}
      {section === 'ai' && <BotProtection />}

      {/* Save results and the unsaved-changes bar share one pinned stack, so a result is visible wherever the panel is scrolled. */}
      <ToastStack toasts={toasts} onDismiss={dismissToast} />
      {showSaveBar && (
        /* A compact pill pinned to the bottom: centred, as wide as its content (never wider than the panel), and it wraps
           onto two lines on a narrow panel instead of squeezing. The wrapper lets clicks through around it. */
        <div style={{ position: 'sticky', bottom: 12, zIndex: 3, display: 'flex', justifyContent: 'center', pointerEvents: 'none' }}>
          <div role="status" style={{ pointerEvents: 'auto', display: 'flex', alignItems: 'center', justifyContent: 'center', flexWrap: 'wrap', gap: '8px 14px', maxWidth: '100%', padding: '8px 8px 8px 16px', borderRadius: 14, border: `1px solid ${C.pillStroke}`, background: C.card, boxShadow: '0 8px 24px rgba(0,0,0,.3)' }}>
            <span style={{ ...t13, display: 'inline-flex', alignItems: 'center', gap: 8 }}>
              <span aria-hidden style={{ width: 7, height: 7, borderRadius: '50%', background: C.warn, flexShrink: 0 }} />
              {t('receptionist.unsaved')}
            </span>
            <div style={{ display: 'flex', gap: 6 }}>
              <Button kind="ghost" disabled={busy} onClick={() => setDraft(base)}>{t('receptionist.discard')}</Button>
              <Button kind="primary" disabled={busy} onClick={() => run(() => receptionistApi.update(patch), t('receptionist.saved'))}>{busy ? t('receptionist.saving') : t('receptionist.save')}</Button>
            </div>
          </div>
        </div>
      )}
    </Shell>
  );
}

/* The assistants of this site: one row that scrolls sideways once there are more than fit, with
   back / next arrows (shown only when something is hidden). "+ New assistant" stays pinned at the end. */
export function AgentStrip({ agents, currentId, canAdd, onSwitch, onNew }: {
  agents: ReceptionistState['agents']; currentId: string; canAdd: boolean; onSwitch: (id: string) => void; onNew: () => void;
}) {
  const { t } = useT();
  const scroller = React.useRef<HTMLDivElement>(null);
  const [edge, setEdge] = React.useState({ left: false, right: false });
  const measure = React.useCallback(() => {
    const el = scroller.current;
    if (!el) return;
    setEdge({ left: el.scrollLeft > 1, right: el.scrollLeft + el.clientWidth < el.scrollWidth - 1 });
  }, []);
  React.useEffect(() => {
    const el = scroller.current;
    if (!el) return;
    measure();
    /* Keep the selected tab visible by scrolling ONLY this strip sideways.
       scrollIntoView also scrolls every ancestor, so each background refresh
       (a new `agents` array) yanked the whole panel back to the top. */
    const sel = el.querySelector<HTMLElement>('[aria-selected="true"]');
    if (sel) {
      // Viewport rects, so this holds in RTL too (scrollLeft is zero/negative there).
      const s = sel.getBoundingClientRect();
      const c = el.getBoundingClientRect();
      if (s.left < c.left) el.scrollLeft -= c.left - s.left;
      else if (s.right > c.right) el.scrollLeft += s.right - c.right;
    }
    if (typeof ResizeObserver === 'undefined') return;
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    return () => ro.disconnect();
  }, [agents, currentId, measure]);
  const by = (dir: 1 | -1) => scroller.current?.scrollBy({ left: dir * Math.max(120, scroller.current.clientWidth * 0.7), behavior: 'smooth' });
  const arrow = (dir: 1 | -1, show: boolean) => show && (
    <button type="button" data-styled data-rcp onClick={() => by(dir)} aria-label={t(dir === 1 ? 'receptionist.agents.next' : 'receptionist.agents.back')}
      style={{ ...paint('transparent', `1px solid ${C.stroke}`, C.bright), borderRadius: 6, width: 22, height: 22, flexShrink: 0, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer' }}>
      {dir === 1 ? <ChevronRight size={13} /> : <ChevronLeft size={13} />}
    </button>
  );
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 6, paddingTop: 12, borderTop: '1px solid var(--B6-DM)' }}>
      {arrow(-1, edge.left)}
      <div ref={scroller} role="tablist" aria-label={t('receptionist.agents.label')} onScroll={measure}
        style={{ flex: 1, minWidth: 0, display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'nowrap', overflowX: 'auto', scrollbarWidth: 'none' }}>
        <span aria-hidden style={{ marginInlineStart: 'auto' }} />
        {agents.map((a) => {
          const on = a.id === currentId;
          return (
            <button key={a.id} type="button" role="tab" aria-selected={on} data-styled data-rcp onClick={() => !on && onSwitch(a.id)}
              style={{ ...t12, ...paint(on ? C.card : 'transparent', `1px solid ${on ? C.pillStroke : C.stroke}`, on ? C.heading : C.dim), borderRadius: 6, padding: '2px 8px', fontSize: 11, cursor: on ? 'default' : 'pointer', display: 'inline-flex', alignItems: 'center', gap: 6, flexShrink: 0, whiteSpace: 'nowrap' }}>
              <span style={{ width: 6, height: 6, borderRadius: 3, background: a.shown && a.status === 'live' ? C.ok : C.dim }} />
              {a.name}<span style={{ opacity: 0.7 }}>· {t(`receptionist.template.${a.template}`)}</span>
            </button>
          );
        })}
      </div>
      {arrow(1, edge.right)}
      {canAdd && (
        <button type="button" data-styled data-rcp onClick={onNew}
          style={{ ...t12, ...paint('transparent', `1px dashed ${C.pillStroke}`, C.bright), borderRadius: 6, padding: '2px 8px', fontSize: 11, cursor: 'pointer', display: 'inline-flex', alignItems: 'center', gap: 4, flexShrink: 0, whiteSpace: 'nowrap' }}>
          <Plus size={12} />{t('receptionist.agents.new')}
        </button>
      )}
    </div>
  );
}

/* The right panel gives each view a fixed-height slot with overflow hidden, so
   the view owns its scroll container (same as Abilities / Connectors). The
   header sticks to the top of it; the save bar sticks to the bottom. */
function Shell({ children, header, tabs, resetKey, outerRef }: { children: React.ReactNode; header?: React.ReactNode; tabs?: React.ReactNode; resetKey?: string; outerRef?: React.RefObject<HTMLDivElement> }) {
  const own = React.useRef<HTMLDivElement>(null);
  const scroller = outerRef ?? own;
  const head = React.useRef<HTMLDivElement>(null);
  /* Last position the USER left the panel at. A background refresh re-renders
     the panel; if that ever leaves the scroller at the top while the section
     is unchanged, put it back instead of losing the reader's place. */
  const lastTop = React.useRef(0);
  const settingTop = React.useRef(false);
  // A new section starts at its top.
  React.useEffect(() => { lastTop.current = 0; scroller.current?.scrollTo({ top: 0 }); }, [resetKey]);
  React.useLayoutEffect(() => {
    const el = scroller.current;
    if (el && el.scrollTop === 0 && lastTop.current > 0) {
      settingTop.current = true;
      el.scrollTop = lastTop.current;
    }
  });
  // Expose the sticky header's height so things that stick below it (the
  // Appearance preview) sit under it, not behind it.
  React.useLayoutEffect(() => {
    const el = head.current;
    if (!el || typeof ResizeObserver === 'undefined') return;
    const ro = new ResizeObserver(() => scroller.current?.style.setProperty('--rcp-head', `${el.offsetHeight}px`));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  return (
    <div ref={scroller} onScroll={(e) => { if (settingTop.current) { settingTop.current = false; return; } lastTop.current = e.currentTarget.scrollTop; }} className="rcp flex flex-col h-full overflow-y-auto settings-overlay-scroll" style={{ scrollbarGutter: 'stable', overscrollBehavior: 'contain' }}>
      <div style={{ padding: '0 clamp(14px, 4%, 24px)', boxSizing: 'border-box' }}>
        {tabs && <div ref={head} style={{ position: 'sticky', top: 0, zIndex: 2, background: 'var(--surface-canvas)', padding: '12px 0', margin: '0 -4px', borderBottom: '1px solid var(--B6-DM)' }}><div style={{ padding: '0 4px' }}>{tabs}</div></div>}
        {header && <div style={{ paddingTop: 14, paddingBottom: 12 }}>{header}</div>}
        <div style={{ display: 'flex', flexDirection: 'column', gap: 12, paddingTop: tabs || header ? 0 : 20, paddingBottom: 40 }}>{children}</div>
      </div>
    </div>
  );
}

function supplyLine(state: ReceptionistState, t: (k: string, v?: Record<string, string | number>) => string): string {
  const s = state.usage?.supply;
  if (!s) return '';
  if (s.mode === 'wpos') return t('receptionist.supply.nowWpos');
  if (s.mode === 'byok') return t('receptionist.supply.nowByok', { provider: PROVIDER_LABEL[s.provider as Provider] ?? String(s.provider) });
  return t(`receptionist.supply.none.${s.reason ?? 'no_supply'}`);
}

/* ── Overview ───────────────────────────────────────────────────── */

function Overview({ state, accent, busy, onResync, onOpen, onRefresh }: { state: ReceptionistState; accent: string; busy: boolean; onResync: () => void; onOpen: (s: Section) => void; onRefresh: () => void }) {
  const { t } = useT();
  const u = state.usage;
  const agent = state.agent!;
  const outcomes = { answered: 0, lead: 0, handoff: 0, unanswered: 0, converted: 0, other: 0, ...(u?.outcomes ?? {}) };
  const sales = salesLine(u?.conversions);
  const total = Object.values(outcomes).reduce((a, b) => a + b, 0);
  const capPct = u && u.cap_usd > 0 ? Math.min(100, (u.spent_usd / u.cap_usd) * 100) : 0;

  const fixPrompt = (q: string) => t('receptionist.overview.fixPrompt', { question: q, name: agent.name });

  return (
    <>
      <Card>
        <CardHead title={t('receptionist.overview.month')} sub={t('receptionist.overview.monthSub')} />
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(112px, 1fr))', gap: 8 }}>
          <Stat label={t('receptionist.overview.conversations')} value={String(u?.month.conversations ?? 0)} />
          <Stat label={t('receptionist.overview.leads')} value={String(state.lead_month ?? outcomes.lead)} sub={t('receptionist.overview.leadsNew', { n: state.lead_counts.new })} />
          <Stat label={t('receptionist.overview.answered')} value={total ? `${Math.round(((outcomes.answered + outcomes.lead + outcomes.converted) / total) * 100)}%` : '–'} />
          <Stat label={t('receptionist.overview.reply')} value={u?.month.avgLatencyMs ? `${(u.month.avgLatencyMs / 1000).toFixed(1)}s` : '–'} />
          {sales.count > 0 && <Stat label={t('receptionist.overview.fromChat')} value={sales.money ?? String(sales.count)} sub={t('receptionist.overview.fromChatSub', { n: sales.count })} />}
          <Stat label={t('receptionist.overview.toCheck')} value={String(u?.answers_to_check ?? 0)} sub={u?.answers_to_check ? t('receptionist.overview.toCheckSub') : undefined} />
        </div>
        {u && <Spark label={t('receptionist.overview.trend')} values={u.daily.map((d) => d.conversations)} color={accent} />}
        {total > 0 && (
          <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
            <div style={{ display: 'flex', height: 8, borderRadius: 4, overflow: 'hidden', background: C.pill }}>
              {(['converted', 'answered', 'lead', 'handoff', 'unanswered', 'other'] as const).map((k) => outcomes[k] > 0 && (
                <div key={k} title={`${t(`receptionist.outcome.${k}`)}: ${outcomes[k]}`} style={{ width: `${(outcomes[k] / total) * 100}%`, background: `var(--status-${OUTCOME_TONE[k] === 'neutral' ? 'info' : OUTCOME_TONE[k]})`, opacity: k === 'other' ? 0.35 : 0.9 }} />
              ))}
            </div>
            <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
              {(['converted', 'answered', 'lead', 'handoff', 'unanswered', 'other'] as const).map((k) => <Pill key={k} tone={OUTCOME_TONE[k]} dot>{t(`receptionist.outcome.${k}`)} {outcomes[k]}</Pill>)}
            </div>
          </div>
        )}
      </Card>

      <QualityChecks agent={agent} onRan={onRefresh} />

      <Card>
        <CardHead title={t('receptionist.overview.unanswered')} sub={t('receptionist.overview.unansweredSub')} />
        {(u?.unanswered ?? []).length === 0
          ? <span style={t12}>{t('receptionist.overview.unansweredNone')}</span>
          : u!.unanswered.map((q) => (
            <div key={q.conversation_id} style={{ display: 'flex', alignItems: 'center', gap: 10, borderTop: `1px solid ${C.hair}`, paddingTop: 10 }}>
              <span style={{ ...t13, flex: 1, color: C.heading }}>“{q.question}”</span>
              <Button icon={<Sparkles size={13} />} onClick={() => chatInputBus.emit(fixPrompt(q.question))}>{t('receptionist.overview.fix')}</Button>
            </div>
          ))}
      </Card>

      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(300px, 1fr))', gap: 14 }}>
        <Card>
          <CardHead title={t('receptionist.overview.test')} sub={t('receptionist.overview.testSub')} />
          <TestChat siteUrl={state.site_url} color={accent} greeting={agent.greeting} suggestions={(agent.theme?.suggestions?.length ? agent.theme.suggestions : [t('receptionist.test.s1'), t('receptionist.test.s2'), t('receptionist.test.s3')])} />
        </Card>
        <div style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <Card>
            <CardHead title={t('receptionist.overview.knowledge')} right={<Button disabled={busy} icon={<RefreshCw size={13} />} onClick={onResync}>{t('receptionist.overview.resync')}</Button>} />
            <span style={t13}>{t('receptionist.overview.knowledgeLine', { n: u?.knowledge.documents ?? 0, when: u?.knowledge.lastSync ? new Date(u.knowledge.lastSync).toLocaleString() : t('receptionist.overview.never') })}</span>
            <span style={t12}>{t('receptionist.overview.knowledgeHelp')}</span>
          </Card>
          <Card>
            <CardHead title={t('receptionist.overview.spend')} sub={supplyLine(state, t)} />
            <div style={{ height: 6, borderRadius: 3, background: C.pill, overflow: 'hidden' }}>
              <div style={{ width: `${capPct}%`, height: '100%', background: capPct > 85 ? C.danger : C.ok }} />
            </div>
            <span style={t12}>{t('receptionist.overview.spendLine', { spent: usd(u?.spent_usd ?? 0), cap: usd(u?.cap_usd ?? 0), credits: u?.month.creditsDebited ?? 0 })}</span>
          </Card>
          <Card>
            <CardHead title={t('receptionist.overview.askAi')} />
            <span style={t12}>{t('receptionist.overview.askAiHelp')}</span>
            <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
              {['a1', 'a2', 'a3'].map((k) => (
                <button key={k} type="button" data-styled data-rcp onClick={() => chatInputBus.emit(t(`receptionist.overview.ask.${k}`))}
                  style={{ ...t12, ...paint(C.pill, `1px solid ${C.pillStroke}`, C.bright), borderRadius: 14, padding: '4px 10px', cursor: 'pointer', textAlign: 'start' }}>
                  {t(`receptionist.overview.ask.${k}`)}
                </button>
              ))}
            </div>
          </Card>
        </div>
      </div>
    </>
  );
}

/* ── AI provider ────────────────────────────────────────────────── */

function AiProvider({ state, busy, run, setError, setNotice, adopt }: {
  state: ReceptionistState; busy: boolean; run: (fn: () => Promise<ReceptionistState>, done?: string) => Promise<void>;
  setError: (e: string | null) => void; setNotice: (n: string | null) => void; adopt: (s: ReceptionistState, keepDraft?: boolean) => void;
}) {
  const { t } = useT();
  const agent = state.agent!;
  const keys = state.keys;
  const [cap, setCap] = React.useState(String(agent.monthly_cap_usd));
  const [provider, setProvider] = React.useState<Provider>('anthropic');
  const [scope, setScope] = React.useState<'site' | 'account'>('site');
  const [apiKey, setApiKey] = React.useState('');
  const [model, setModel] = React.useState('');
  const [testing, setTesting] = React.useState(false);
  const verified = keys?.verified_models?.[provider]?.fast ?? [];
  const byokAllowed = !!keys?.byok_allowed;

  const saveKey = async () => {
    setTesting(true); setError(null); setNotice(null);
    try {
      const res = await receptionistApi.saveKey({ provider, api_key: apiKey.trim(), fast_model: model.trim() || verified[0] || '', scope });
      setApiKey('');
      adopt(res.state, true);
      setNotice(res.warning ? t('receptionist.keys.savedCustom') : t('receptionist.keys.saved'));
    } catch (e) {
      setError(errorText(e, t('receptionist.keys.error')));
    } finally {
      setTesting(false);
    }
  };

  return (
    <>
      <Card>
        <CardHead title={t('receptionist.ai.title')} sub={t(byokAllowed ? 'receptionist.ai.sub' : 'receptionist.ai.subFree')} />
        <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
          {(['wpos', 'byok'] as SupplyMode[]).map((m) => {
            // An older agent set to "automatic" runs on its own key when one is saved, otherwise on credits.
            const effective: SupplyMode = agent.supply_mode === 'auto' ? (keys?.keys?.length ? 'byok' : 'wpos') : agent.supply_mode;
            const on = effective === m;
            const disabled = m === 'byok' && !byokAllowed;
            return (
              <button key={m} type="button" data-styled data-rcp aria-pressed={on} disabled={busy || disabled} title={disabled ? t('receptionist.ai.paidOnly') : undefined}
                onClick={() => !on && run(() => receptionistApi.update({ supply_mode: m }), t('receptionist.saved'))}
                style={{ textAlign: 'start', cursor: disabled ? 'not-allowed' : 'pointer', opacity: disabled ? 0.5 : 1, padding: '12px 14px', borderRadius: 10, ...paint(on ? C.card : 'transparent', `1px solid ${on ? C.edge : C.stroke}`, C.bright), display: 'flex', gap: 12 }}>
                <span style={{ marginTop: 2, width: 16, height: 16, borderRadius: 8, border: `2px solid ${on ? C.heading : C.dim}`, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0 }}>{on && <span style={{ width: 7, height: 7, borderRadius: 4, background: C.heading }} />}</span>
                <span style={{ display: 'flex', flexDirection: 'column', gap: 2 }}>
                  <span style={{ ...t13, color: C.heading, fontWeight: 500 }}>{t(`receptionist.supply.${m}`)}</span>
                  <span style={t12}>{t(`receptionist.supply.${m}.help`)}</span>
                </span>
              </button>
            );
          })}
        </div>
      </Card>

      <Card>
        <CardHead title={t('receptionist.ai.limit')} sub={t('receptionist.ai.limitSub')} />
        <div style={{ display: 'flex', alignItems: 'flex-end', gap: 10 }}>
          <div style={{ width: 160 }}>
            <Field label={t('receptionist.ai.perMonth')}>
              <Input inputMode="decimal" value={cap} onChange={(e) => setCap(e.target.value.replace(/[^0-9.]/g, ''))} />
            </Field>
          </div>
          <Button disabled={busy || cap === String(agent.monthly_cap_usd) || cap === ''} onClick={() => run(() => receptionistApi.update({ monthly_cap_usd: Number(cap) }), t('receptionist.saved'))}>{t('receptionist.save')}</Button>
        </div>
        {byokAllowed && (
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12 }}>
            <span style={{ display: 'flex', flexDirection: 'column', gap: 2 }}>
              <span style={{ ...t13, color: C.heading }}>{t('receptionist.ai.fallback')}</span>
              <span style={t12}>{t('receptionist.ai.fallbackHelp')}</span>
            </span>
            <Switch on={agent.fallback_to_credits} disabled={busy} label={t('receptionist.ai.fallback')} onChange={(v) => run(() => receptionistApi.update({ fallback_to_credits: v }), t('receptionist.saved'))} />
          </div>
        )}
      </Card>

      {byokAllowed && keys && (agent.supply_mode === 'byok' || (agent.supply_mode === 'auto' && keys.keys.length > 0)) && (
        <Card>
          <CardHead title={t('receptionist.keys.title')} sub={t('receptionist.keys.sub')} />
          {keys.keys.map((k) => (
            <React.Fragment key={k.id}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '10px 12px', borderRadius: 10, border: `1px solid ${C.stroke}` }}>
              <span style={{ ...t13, color: C.heading, flex: 1 }}>{PROVIDER_LABEL[k.provider]} <span style={t12}>· {k.fast_model} · ••••{k.key_last4} · {t(k.site_id ? 'receptionist.keys.scopeSite' : 'receptionist.keys.scopeAccount')}</span></span>
              <Pill tone={k.status === 'verified' ? 'ok' : k.status === 'failing' ? 'danger' : 'neutral'} dot>{t(`receptionist.keys.status.${k.status}`)}</Pill>
              <Button kind="danger" disabled={busy} title={t('receptionist.keys.remove')} icon={<Trash2 size={13} />} onClick={() => run(() => receptionistApi.deleteKey(k.id), t('receptionist.keys.removed'))} />
            </div>
            {(k.last_error === 'free_tier_rate_limit' || k.last_error === 'rate_limit') && (
              <Banner tone="warn">{t(k.last_error === 'free_tier_rate_limit' ? 'receptionist.keys.freeTier' : 'receptionist.keys.rateLimited')}</Banner>
            )}
            </React.Fragment>
          ))}
          <div style={{ display: 'flex', flexDirection: 'column', gap: 12, paddingTop: 4 }}>
            <Segments<Provider> label={t('receptionist.keys.provider')} value={provider} onChange={(p) => { setProvider(p); setModel(''); }} options={(keys.providers || []).map((p) => ({ id: p, label: PROVIDER_LABEL[p] }))} />
            <div style={{ display: 'grid', gridTemplateColumns: '2fr 1fr', gap: 12 }}>
              <Field label={t('receptionist.keys.key')}>
                <Input data-ph-mask="" type="password" autoComplete="off" value={apiKey} placeholder={KEY_PLACEHOLDER[provider]} onChange={(e) => setApiKey(e.target.value)} />
              </Field>
              <Field label={t('receptionist.keys.model')}>
                <ModelCombobox value={model} options={verified} placeholder={verified[0] ?? ''} onChange={setModel} />
              </Field>
            </div>
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap' }}>
              <Segments<'site' | 'account'> label={t('receptionist.keys.scope')} value={scope} onChange={setScope} options={[{ id: 'site', label: t('receptionist.keys.scopeSite') }, { id: 'account', label: t('receptionist.keys.scopeAccount') }]} />
              <Button kind="primary" disabled={testing || apiKey.trim().length < 16 || !(model.trim() || verified[0])} onClick={saveKey}>{testing ? t('receptionist.keys.testing') : t('receptionist.keys.saveTest')}</Button>
            </div>
            <span style={t11}>{t('receptionist.keys.help')}</span>
          </div>
        </Card>
      )}
    </>
  );
}
