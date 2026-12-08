/* ── Site Agents: Conversations, Leads, Behaviour, Appearance ── */

import * as React from 'react';
import { AlertCircle, ArrowLeft, CheckCircle2, ExternalLink, Mail, Phone, Play, RefreshCw, Sparkles, XCircle } from 'lucide-react';
import {
  receptionistApi,
  errorText,
  type ConversationDetail,
  type ConversationRow,
  type Lead,
  type LeadStatus,
  type Receptionist,
  type ReceptionistPatch,
  type ReceptionistState,
  type Theme,
  type QualityCheck,
  type CheckRun,
  type Experience,
  type Preset,
  type BlockCatalog,
  type BotGuardMode,
  type BotGuardView,
} from '../../../services/receptionistApi';
import { chatInputBus } from '../../../services/chatInputBus';
import { ConfirmDialog } from '../../modals/ConfirmDialog';
import { useT } from '../../../i18n/react';
import { WidgetPreview, FONT_CHOICES } from './WidgetPreview';
import { ExperienceEditor } from './ExperienceEditor';
import {
  Banner, Button, C, Card, CardHead, Dropdown, Empty, Field, FONT, Input, Pill, Segments, Skeleton, Switch, TextArea,
  t11, t12, t13, timeAgo, paint, type Tone, safeHref } from './ui';

const WEBHOOK_EXAMPLE = 'https://hooks.zapier.com/…';

export const OUTCOME_TONE: Record<string, Tone> = { answered: 'ok', lead: 'info', handoff: 'warn', unanswered: 'danger', converted: 'ok', other: 'neutral' };
const LEAD_TONE: Record<LeadStatus, Tone> = { new: 'info', contacted: 'warn', won: 'ok', lost: 'neutral' };

function useAgo() {
  const { t } = useT();
  return (ts: string | number) => {
    const a = timeAgo(ts);
    return a.unit === 'now' ? t('receptionist.ago.now') : t(`receptionist.ago.${a.unit}`, { n: a.n });
  };
}

/* ── Conversations ─────────────────────────────────────────────── */

/** How often the open list looks for new chats and new messages (only while the tab is visible). */
const CONVERSATIONS_POLL_MS = 15_000;

/** The newest page, fresh, over the list as it was: older rows already loaded are kept; a row the fresh page also has is replaced. */
export function mergeNewest(current: ConversationRow[] | null, fresh: ConversationRow[]): ConversationRow[] {
  if (!current || fresh.length === 0) return current && fresh.length === 0 ? current : fresh;
  const ids = new Set(fresh.map((r) => r.id));
  const oldest = Date.parse(fresh[fresh.length - 1].last_message_at);
  const tail = current.filter((r) => !ids.has(r.id) && Date.parse(r.last_message_at) < oldest);
  return [...fresh, ...tail];
}

export function Conversations() {
  const { t } = useT();
  const ago = useAgo();
  const [rows, setRows] = React.useState<ConversationRow[] | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [open, setOpen] = React.useState<ConversationDetail | null>(null);
  const [more, setMore] = React.useState(true);
  const [showTests, setShowTests] = React.useState(false);
  const [refreshing, setRefreshing] = React.useState(false);

  const load = React.useCallback(async (before?: string) => {
    try {
      setError(null);
      const res = await receptionistApi.conversations(before);
      setRows((r) => (before && r ? [...r, ...res.conversations] : res.conversations));
      setMore(res.conversations.length === 30);
    } catch (e) {
      setError(errorText(e, t('receptionist.error.generic')));
    }
  }, [t]);

  React.useEffect(() => { void load(); }, [load]);

  /* Keep the list current. The newest page is fetched again and merged over what is shown (older pages already loaded
     stay), so a new chat, or a new message or outcome on an existing one, appears without a reload. `quiet` refreshes
     (the timer, coming back to the tab) never show an error or a spinner: a failed one leaves the list as it was. */
  const refresh = React.useCallback(async (quiet: boolean) => {
    if (!quiet) { setRefreshing(true); setError(null); }
    try {
      const res = await receptionistApi.conversations();
      setRows((r) => mergeNewest(r, res.conversations));
    } catch (e) {
      if (!quiet) setError(errorText(e, t('receptionist.error.generic')));
    } finally {
      if (!quiet) setRefreshing(false);
    }
  }, [t]);

  React.useEffect(() => {
    if (open) return;
    const tick = () => { if (document.visibilityState === 'visible') void refresh(true); };
    const id = window.setInterval(tick, CONVERSATIONS_POLL_MS);
    document.addEventListener('visibilitychange', tick);
    window.addEventListener('focus', tick);
    return () => { window.clearInterval(id); document.removeEventListener('visibilitychange', tick); window.removeEventListener('focus', tick); };
  }, [open, refresh]);

  if (open) {
    return (
      <Card>
        <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
          <Button kind="ghost" onClick={() => setOpen(null)} icon={<ArrowLeft size={14} />}>{t('receptionist.conv.back')}</Button>
          {open.outcome && <Pill tone={OUTCOME_TONE[open.outcome]} dot>{t(`receptionist.outcome.${open.outcome}`)}</Pill>}
          <span style={{ ...t12, whiteSpace: 'nowrap', flexShrink: 0 }}>{ago(open.started_at)}</span>
          {open.page_url && !open.page_url.startsWith('wpos://') && (
            <a href={safeHref(open.page_url)} target="_blank" rel="noopener noreferrer" style={{ ...t12, color: C.info, marginInlineStart: 'auto', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', maxWidth: 260 }}>{open.page_url}</a>
          )}
        </div>
        <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
          {open.messages.map((m, i) => (
            <div key={i} style={{ alignSelf: m.role === 'user' ? 'flex-end' : 'flex-start', maxWidth: '86%', display: 'flex', flexDirection: 'column', gap: 5 }}>
              <div style={{ ...t13, color: C.heading, background: m.role === 'user' ? 'var(--B5-DM)' : C.pill, padding: '8px 11px', borderRadius: 12, whiteSpace: 'pre-wrap' }}>{m.content}</div>
              {m.flags?.some((f) => f.type === 'unverified_price') && (
                <span style={{ ...t11, color: C.warn }}>{t('receptionist.conv.flagPrice', { amounts: (m.flags.find((f) => f.type === 'unverified_price')?.amounts ?? []).join(', ') })}</span>
              )}
              {m.citations && m.citations.length > 0 && (
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
                  {m.citations.map((c) => <a key={c.url} href={safeHref(c.url)} target="_blank" rel="noopener noreferrer" style={{ ...t11, color: C.info, textDecoration: 'none' }}>↗ {c.title}</a>)}
                </div>
              )}
            </div>
          ))}
          {open.actions.map((a, i) => (
            <div key={`a${i}`} style={{ border: `1px dashed ${C.pillStroke}`, borderRadius: 10, padding: '8px 11px', display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
              <Pill tone={a.status === 'done' ? 'ok' : a.status === 'proposed' ? 'warn' : 'neutral'}>{t(`receptionist.action.${a.status}`)}</Pill>
              <span style={t12}>{[a.args.name, a.args.email, a.args.phone].filter(Boolean).join(' · ')}</span>
            </div>
          ))}
        </div>
      </Card>
    );
  }

  const visible = (rows || []).filter((r) => showTests || !r.is_test);
  return (
    <Card>
      <CardHead
        title={t('receptionist.conv.title')}
        sub={t('receptionist.conv.sub')}
        right={(
          <span style={{ display: 'inline-flex', alignItems: 'center', gap: 12 }}>
            <Button disabled={refreshing} icon={<RefreshCw size={13} className={refreshing ? 'animate-spin' : undefined} />} onClick={() => void refresh(false)}>{t('receptionist.conv.refresh')}</Button>
            <label style={{ display: 'flex', alignItems: 'center', gap: 8, ...t12 }}>{t('receptionist.conv.showTests')}<Switch on={showTests} onChange={setShowTests} label={t('receptionist.conv.showTests')} /></label>
          </span>
        )}
      />
      {error && <Banner tone="danger" action={<Button onClick={() => load()}>{t('receptionist.retry')}</Button>}>{error}</Banner>}
      {!rows && !error && <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}><Skeleton h={44} /><Skeleton h={44} /><Skeleton h={44} /></div>}
      {rows && visible.length === 0 && <Empty title={t('receptionist.conv.empty')} sub={t('receptionist.conv.emptySub')} />}
      <div style={{ display: 'flex', flexDirection: 'column' }}>
        {visible.map((r) => (
          <button key={r.id} type="button" data-styled data-rcp
            onClick={async () => { try { setOpen(await receptionistApi.conversation(r.id)); } catch (e) { setError(errorText(e, t('receptionist.error.generic'))); } }}
            style={{ textAlign: 'start', display: 'flex', alignItems: 'center', gap: 12, padding: '11px 4px', ...paint('transparent', '0', C.bright), borderTop: `1px solid ${C.hair}`, cursor: 'pointer' }}>
            <span style={{ flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column', gap: 3 }}>
              <span style={{ ...t13, color: C.heading, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{r.first_question || '…'}</span>
              <span style={t11}>{t('receptionist.conv.meta', { n: r.messages, when: ago(r.last_message_at) })}{r.is_test ? ` · ${t('receptionist.conv.test')}` : ''}</span>
            </span>
            {r.needs_review && <Pill tone="warn">{t('receptionist.conv.check')}</Pill>}
            <Pill tone={OUTCOME_TONE[r.outcome || 'other']} dot>{t(`receptionist.outcome.${r.outcome || 'other'}`)}</Pill>
          </button>
        ))}
      </div>
      {rows && more && rows.length > 0 && <div><Button onClick={() => load(rows[rows.length - 1].last_message_at)}>{t('receptionist.conv.more')}</Button></div>}
    </Card>
  );
}

/* ── Leads ─────────────────────────────────────────────────────── */

export function Leads({ state, onCounts }: { state: ReceptionistState; onCounts: () => void }) {
  const { t } = useT();
  const ago = useAgo();
  const [filter, setFilter] = React.useState<LeadStatus | 'all'>('all');
  const [leads, setLeads] = React.useState<Lead[] | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [notes, setNotes] = React.useState<Record<number, string>>({});

  const load = React.useCallback(async () => {
    try {
      setError(null);
      setLeads((await receptionistApi.leads(filter === 'all' ? undefined : filter)).leads);
    } catch (e) {
      setError(errorText(e, t('receptionist.error.generic')));
    }
  }, [filter, t]);
  React.useEffect(() => { setLeads(null); void load(); }, [load]);

  // A lead arrived (or changed) elsewhere: the counts moved, so the list is stale too.
  const leadTotal = Object.values(state.lead_counts).reduce((a, b) => a + b, 0);
  const seenTotal = React.useRef(leadTotal);
  React.useEffect(() => {
    if (seenTotal.current === leadTotal) return;
    seenTotal.current = leadTotal;
    void load();
  }, [leadTotal, load]);

  const patch = async (lead: Lead, p: { status?: LeadStatus; note?: string }) => {
    // Optimistic: the row changes at once, and goes back if the save fails.
    const before = leads;
    setLeads((ls) => ls?.map((l) => (l.id === lead.id && p.status ? { ...l, status: p.status } : l)) ?? null);
    try {
      const saved = await receptionistApi.updateLead(lead.id, p);
      setLeads((ls) => ls?.map((l) => (l.id === lead.id ? saved : l)) ?? null);
      if (p.note) setNotes((n) => ({ ...n, [lead.id]: '' }));
      onCounts();
    } catch (e) {
      setLeads(before);
      setError(errorText(e, t('receptionist.error.generic')));
    }
  };

  const counts = state.lead_counts;
  return (
    <Card>
      <CardHead title={t('receptionist.leads.title')} sub={t('receptionist.leads.sub', { email: state.lead_email || state.admin_email })}
        right={<a href={safeHref(state.leads_url)} style={{ ...t12, color: C.info, display: 'inline-flex', alignItems: 'center', gap: 4 }}><ExternalLink size={12} />{t('receptionist.leads.wpList')}</a>} />
      <Segments<LeadStatus | 'all'> label={t('receptionist.leads.filter')} value={filter} onChange={setFilter} options={[
        { id: 'all', label: t('receptionist.leads.all') },
        ...(['new', 'contacted', 'won', 'lost'] as LeadStatus[]).map((s) => ({ id: s, label: `${t(`receptionist.leadStatus.${s}`)} ${counts[s] ?? 0}` })),
      ]} />
      {state.lead_mail && !state.lead_mail.ok && <Banner tone="warn">{t('receptionist.leads.mailFailed')}</Banner>}
      {error && <Banner tone="danger" action={<Button onClick={load}>{t('receptionist.retry')}</Button>}>{error}</Banner>}
      {!leads && !error && <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}><Skeleton h={70} /><Skeleton h={70} /></div>}
      {leads && leads.length === 0 && <Empty title={t('receptionist.leads.empty')} sub={t('receptionist.leads.emptySub')} />}
      <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
        {leads?.map((l) => (
          <div key={l.id} style={{ border: `1px solid ${C.stroke}`, borderRadius: 10, padding: 14, display: 'flex', flexDirection: 'column', gap: 8 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
              <span style={{ ...t13, color: C.heading, fontWeight: 500, flex: 1, minWidth: 160 }}>{l.title}</span>
              <span style={t11}>{ago(l.created_at)}</span>
              <select aria-label={t('receptionist.leads.status')} value={l.status} onChange={(e) => patch(l, { status: e.target.value as LeadStatus })}
                style={{ height: 26, borderRadius: 6, background: C.field, color: C.heading, border: `1px solid ${C.stroke}`, fontFamily: FONT, fontSize: 12 }}>
                {(['new', 'contacted', 'won', 'lost'] as LeadStatus[]).map((s) => <option key={s} value={s}>{t(`receptionist.leadStatus.${s}`)}</option>)}
              </select>
              <Pill tone={LEAD_TONE[l.status]} dot>{t(`receptionist.leadStatus.${l.status}`)}</Pill>
            </div>
            <div style={{ display: 'flex', gap: 14, flexWrap: 'wrap' }}>
              {l.email && <a href={`mailto:${l.email}`} style={{ ...t12, color: C.info, display: 'inline-flex', gap: 5, alignItems: 'center' }}><Mail size={12} />{l.email}</a>}
              {l.phone && <a href={`tel:${l.phone.replace(/\s+/g, '')}`} style={{ ...t12, color: C.info, display: 'inline-flex', gap: 5, alignItems: 'center' }}><Phone size={12} />{l.phone}</a>}
            </div>
            <span style={{ ...t13, whiteSpace: 'pre-wrap' }}>{l.message}</span>
            {l.notes.filter((n) => n.text).map((n, i) => <span key={i} style={{ ...t12, borderInlineStart: `2px solid ${C.pillStroke}`, paddingInlineStart: 8 }}>{n.text} · {ago(n.at)}</span>)}
            <form onSubmit={(e) => { e.preventDefault(); if (notes[l.id]?.trim()) void patch(l, { note: notes[l.id] }); }} style={{ display: 'flex', gap: 8 }}>
              <Input value={notes[l.id] || ''} maxLength={2000} onChange={(e) => setNotes((n) => ({ ...n, [l.id]: e.target.value }))} placeholder={t('receptionist.leads.notePlaceholder')} aria-label={t('receptionist.leads.notePlaceholder')} />
              <Button type="submit" disabled={!notes[l.id]?.trim()}>{t('receptionist.leads.addNote')}</Button>
            </form>
          </div>
        ))}
      </div>
    </Card>
  );
}

/* ── Behaviour + Appearance share a draft with a save bar ─────── */

export type Draft = Pick<Receptionist, 'name' | 'business_name' | 'greeting' | 'instructions' | 'accent_color' | 'take_leads' | 'pass_to_team' | 'product_finder' | 'retention_days' | 'disclosure' | 'custom_css' | 'skills' | 'show_on' | 'post_types' | 'audience' | 'reply_length'>
  & { theme: Theme; lead_email: string; lead_webhook_url: string; weekly_digest: boolean;
    /** Site-wide hosts the chat may link to (PG-097), as typed: comma or space separated. */
    link_domains: string };

const DRAFT_KEYS = ['name', 'business_name', 'greeting', 'instructions', 'accent_color', 'take_leads', 'pass_to_team', 'product_finder', 'retention_days', 'disclosure', 'custom_css', 'lead_email', 'lead_webhook_url', 'weekly_digest', 'skills', 'show_on', 'post_types', 'audience', 'reply_length'] as const;

export function draftFrom(state: ReceptionistState): Draft | null {
  const a = state.agent;
  if (!a) return null;
  return {
    name: a.name, business_name: a.business_name, greeting: a.greeting, instructions: a.instructions, accent_color: a.accent_color,
    take_leads: a.take_leads, pass_to_team: a.pass_to_team, product_finder: !!a.product_finder, retention_days: a.retention_days ?? 30,
    disclosure: a.disclosure ?? '', custom_css: a.custom_css, theme: { ...(a.theme || {}) }, lead_email: state.lead_email,
    lead_webhook_url: state.routing?.webhook_url ?? '', weekly_digest: state.routing?.weekly_digest ?? true,
    skills: [...(a.skills ?? [])], show_on: a.show_on ?? 'everywhere', post_types: [...(a.post_types ?? [])], audience: a.audience ?? 'everyone',
    reply_length: a.reply_length ?? 'short',
    link_domains: (state.link_domains ?? []).join(', '),
  };
}

/** Example hosts for the link-domains field (not translated: they are hostnames). */
const LINK_DOMAINS_EXAMPLE = 'cal.com, app.example.com';

/** The link-domain text as the list the server stores (it validates each host). */
export function linkDomainList(text: string): string[] {
  return text.split(/[\s,]+/).map((d) => d.trim().toLowerCase()).filter(Boolean);
}

/** Only what changed, with removed theme fields sent as null (the backend clears them). */
export function diffDraft(base: Draft, next: Draft): ReceptionistPatch {
  const patch: ReceptionistPatch = {};
  DRAFT_KEYS.forEach((k) => {
    // Lists (skills, post types) compare by value.
    if (JSON.stringify(base[k]) !== JSON.stringify(next[k])) (patch as Record<string, unknown>)[k] = next[k];
  });
  const theme: Record<string, unknown> = {};
  const keys = new Set([...Object.keys(base.theme), ...Object.keys(next.theme)]) as Set<keyof Theme>;
  // An emptied field and a never-set field are the same thing: no change.
  const norm = (v: unknown) => (v === '' ? undefined : v);
  keys.forEach((k) => {
    const a = norm(base.theme[k]); const b = norm(next.theme[k]);
    if (JSON.stringify(a) !== JSON.stringify(b)) theme[k] = b === undefined ? null : b;
  });
  if (Object.keys(theme).length) patch.theme = theme as ReceptionistPatch['theme'];
  // Reformatting the same hosts is no change; an emptied field sends [] (any https link).
  const links = linkDomainList(next.link_domains ?? '');
  if (JSON.stringify(linkDomainList(base.link_domains ?? '')) !== JSON.stringify(links)) patch.link_domains = links;
  return patch;
}

export function Behaviour({ draft, set, adminEmail, shop }: { draft: Draft; set: (d: Partial<Draft>) => void; adminEmail: string; shop: boolean }) {
  const { t } = useT();
  return (
    <>
    <Card>
      <CardHead title={t('receptionist.behaviour.title')} sub={t('receptionist.behaviour.sub')} />
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: 14 }}>
        <Field label={t('receptionist.field.name')}><Input value={draft.name} maxLength={80} onChange={(e) => set({ name: e.target.value })} /></Field>
        <Field label={t('receptionist.field.business')}><Input value={draft.business_name} maxLength={120} onChange={(e) => set({ business_name: e.target.value })} /></Field>
      </div>
      <Field label={t('receptionist.field.greeting')}><Input value={draft.greeting} maxLength={300} onChange={(e) => set({ greeting: e.target.value })} /></Field>
      <Field label={t('receptionist.field.instructions')} hint={t('receptionist.field.instructionsHint')}>
        <TextArea value={draft.instructions} maxLength={4000} rows={5} onChange={(e) => set({ instructions: e.target.value })} />
      </Field>
      <div style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
        {([['take_leads', 'leads'], ['pass_to_team', 'handoff'], ...(shop ? [['product_finder', 'products']] as const : [])] as const).map(([k, key]) => (
          <div key={k} style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12 }}>
            <span style={{ display: 'flex', flexDirection: 'column', gap: 2 }}>
              <span style={{ ...t13, color: C.heading }}>{t(`receptionist.behaviour.${key}`)}</span>
              <span style={t12}>{t(`receptionist.behaviour.${key}Help`)}</span>
            </span>
            <Switch on={draft[k]} onChange={(v) => set({ [k]: v } as Partial<Draft>)} label={t(`receptionist.behaviour.${key}`)} />
          </div>
        ))}
      </div>
      <Field label={t('receptionist.field.leadEmail')} hint={t('receptionist.field.leadEmailHint')}>
        <Input type="email" value={draft.lead_email} placeholder={adminEmail} onChange={(e) => set({ lead_email: e.target.value })} />
      </Field>
      <Field label={t('receptionist.field.disclosure')} hint={t('receptionist.field.disclosureHint')}>
        <Input value={draft.disclosure} maxLength={240} onChange={(e) => set({ disclosure: e.target.value })} />
      </Field>
      <Field label={t('receptionist.field.linkDomains')} hint={t('receptionist.field.linkDomainsHint')}>
        <Input value={draft.link_domains} maxLength={4000} placeholder={LINK_DOMAINS_EXAMPLE} onChange={(e) => set({ link_domains: e.target.value })} />
      </Field>
      <Field label={t('receptionist.field.retention')} hint={t('receptionist.field.retentionHint')}>
        <select aria-label={t('receptionist.field.retention')} value={draft.retention_days} onChange={(e) => set({ retention_days: Number(e.target.value) })}
          style={{ height: 36, borderRadius: 8, fontFamily: FONT, fontSize: 13, padding: '0 8px', maxWidth: 220 }}>
          {[7, 14, 30, 90, 180, 365].map((d) => <option key={d} value={d}>{t('receptionist.field.retentionDays', { n: d })}</option>)}
        </select>
      </Field>
    </Card>
    <EmbedCard />
    </>
  );
}

/** Where the agent can appear besides the floating button. */
function EmbedCard() {
  const { t } = useT();
  const rows: [string, string, string][] = [
    ['block', t('receptionist.embed.block'), t('receptionist.embed.blockHow')],
    ['elementor', t('receptionist.embed.elementor'), t('receptionist.embed.elementorHow')],
    ['shortcode', t('receptionist.embed.shortcode'), '[wpos_agent mode="inline" height="560"]  ·  [wpos_agent mode="button" label="Chat with us"]'],
  ];
  return (
    <Card>
      <CardHead title={t('receptionist.embed.title')} sub={t('receptionist.embed.sub')} />
      {rows.map(([k, title, how]) => (
        <div key={k} style={{ display: 'flex', flexDirection: 'column', gap: 3, borderTop: `1px solid ${C.hair}`, paddingTop: 10 }}>
          <span style={{ ...t13, color: C.heading, fontWeight: 500 }}>{title}</span>
          <span style={{ ...t12, fontFamily: k === 'shortcode' ? 'ui-monospace, SFMono-Regular, Menlo, monospace' : undefined, userSelect: 'text' }}>{how}</span>
        </div>
      ))}
    </Card>
  );
}

/* ── Leads: where they go, and privacy ───────────────────────── */

export function Routing({ draft, set, state }: { draft: Draft; set: (d: Partial<Draft>) => void; state: ReceptionistState }) {
  const { t } = useT();
  const ago = useAgo();
  const [busy, setBusy] = React.useState<string | null>(null);
  const [note, setNote] = React.useState<{ tone: Tone; text: string } | null>(null);
  const [erase, setErase] = React.useState('');
  const [digest, setDigest] = React.useState<string | null>(null);
  const last = state.routing?.last_delivery;
  const savedUrl = state.routing?.webhook_url ?? '';

  const act = async (key: string, fn: () => Promise<void>) => {
    setBusy(key); setNote(null);
    try { await fn(); } catch (e) { setNote({ tone: 'danger', text: errorText(e, t('receptionist.error.generic')) }); } finally { setBusy(null); }
  };

  return (
    <>
      <Card>
        <CardHead title={t('receptionist.routing.title')} sub={t('receptionist.routing.sub')} />
        <Field label={t('receptionist.routing.webhook')} hint={t('receptionist.routing.webhookHint')}>
          <Input value={draft.lead_webhook_url} placeholder={WEBHOOK_EXAMPLE} onChange={(e) => set({ lead_webhook_url: e.target.value.trim() })} />
        </Field>
        <div style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
          <Button disabled={!savedUrl || busy !== null || draft.lead_webhook_url !== savedUrl} title={draft.lead_webhook_url !== savedUrl ? t('receptionist.routing.saveFirst') : undefined}
            onClick={() => act('test', async () => {
              const r = await receptionistApi.testWebhook();
              setNote(r.ok ? { tone: 'ok', text: t('receptionist.routing.testOk', { status: r.status }) } : { tone: 'danger', text: t('receptionist.routing.testFail', { error: r.error || String(r.status) }) });
            })}>
            {busy === 'test' ? t('receptionist.routing.testing') : t('receptionist.routing.test')}
          </Button>
          {state.routing?.secret_hint && <span style={t11}>{t('receptionist.routing.secret', { hint: state.routing.secret_hint })}</span>}
          {last && <Pill tone={last.ok ? 'ok' : 'danger'} dot>{t(last.ok ? 'receptionist.routing.lastOk' : 'receptionist.routing.lastFail', { when: ago(last.at) })}</Pill>}
        </div>
        <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12, borderTop: `1px solid ${C.hair}`, paddingTop: 12 }}>
          <span style={{ display: 'flex', flexDirection: 'column', gap: 2 }}>
            <span style={{ ...t13, color: C.heading }}>{t('receptionist.routing.digest')}</span>
            <span style={t12}>{t('receptionist.routing.digestHelp', { email: state.lead_email || state.admin_email })}</span>
          </span>
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <Button kind="ghost" disabled={busy !== null} onClick={() => act('digest', async () => { const d = await receptionistApi.digest(false); setDigest(`${d.subject}\n\n${d.body}`); })}>{t('receptionist.routing.preview')}</Button>
            <Button disabled={busy !== null} onClick={() => act('send', async () => { const d = await receptionistApi.digest(true); setNote(d.sent ? { tone: 'ok', text: t('receptionist.routing.sent', { to: d.to ?? '' }) } : { tone: 'danger', text: t('receptionist.routing.notSent') }); })}>{t('receptionist.routing.sendNow')}</Button>
            <Switch on={draft.weekly_digest} onChange={(v) => set({ weekly_digest: v })} label={t('receptionist.routing.digest')} />
          </div>
        </div>
        {digest && <pre style={{ ...t12, whiteSpace: 'pre-wrap', margin: 0, padding: 12, borderRadius: 8, background: C.field, border: `1px solid ${C.stroke}`, maxHeight: 280, overflow: 'auto' }}>{digest}</pre>}
        {note && <Banner tone={note.tone}>{note.text}</Banner>}
      </Card>

      <Card>
        <CardHead title={t('receptionist.privacy.title')} sub={t('receptionist.privacy.sub')} />
        <form style={{ display: 'flex', gap: 8 }} onSubmit={(e) => {
          e.preventDefault();
          const v = erase.trim();
          if (!v || !window.confirm(t('receptionist.privacy.confirm', { who: v }))) return;
          void act('erase', async () => {
            const r = await receptionistApi.erase(v.includes('@') ? { email: v } : v.startsWith('saconv_') ? { conversation_id: v } : { phone: v });
            setErase('');
            setNote({ tone: 'ok', text: t('receptionist.privacy.done', { leads: r.leads_deleted, conversations: r.conversations_deleted }) });
          });
        }}>
          <Input value={erase} onChange={(e) => setErase(e.target.value)} placeholder={t('receptionist.privacy.placeholder')} aria-label={t('receptionist.privacy.placeholder')} />
          <Button type="submit" kind="danger" disabled={!erase.trim() || busy !== null}>{busy === 'erase' ? t('receptionist.privacy.erasing') : t('receptionist.privacy.erase')}</Button>
        </form>
        <span style={t11}>{t('receptionist.privacy.core')}</span>
      </Card>
    </>
  );
}

/* The widget makes every other colour (header, text, bubbles, cards) from the
   accent with contrast checked; the window background only picks light or dark. */
const COLOR_ROWS: [keyof Theme, string][] = [
  ['accent', 'accent'], ['panel_bg', 'panelBg'], ['launcher_bg', 'launcherBg'], ['launcher_text', 'launcherText'],
];

/* What the widget uses when a colour is not set (widget.js applyTheme). Unlisted = the accent. */
const COLOR_DEFAULTS: Partial<Record<keyof Theme, string>> = {
  header_text: '#ffffff', user_bubble_text: '#ffffff', launcher_text: '#ffffff', panel_bg: '#ffffff',
  bot_bubble_bg: '#f1f3f6', text: '#16181d', bot_bubble_text: '#16181d',
};

/* The avatar is a URL, but nobody should need to host an image first: Upload sends the file
   straight to the WordPress media library and fills the field with its URL. */
function AvatarInput({ value, onChange, onCommit, busy: saving = false }: { value: string; onChange: (v: string) => void; onCommit?: (url: string) => void; busy?: boolean }) {
  const { t } = useT();
  const fileRef = React.useRef<HTMLInputElement>(null);
  const [busy, setBusy] = React.useState(false);
  const [err, setErr] = React.useState<string | null>(null);
  // An uploaded image waits for Use / Discard right here (no Save bar): Use saves just the avatar.
  const [pending, setPending] = React.useState<string | null>(null);
  const pick = async (file: File | undefined) => {
    if (!file) return;
    setBusy(true);
    setErr(null);
    try {
      const { uploadToMediaLibrary } = await import('../../../services/wpMediaUpload');
      const url = (await uploadToMediaLibrary(file)).url;
      if (onCommit) setPending(url); else onChange(url);
    } catch (e: any) {
      setErr(e?.message || t('receptionist.appearance.avatarUploadFailed'));
    } finally {
      setBusy(false);
      if (fileRef.current) fileRef.current.value = '';
    }
  };
  return (
    <div style={{ display: 'grid', gap: 6 }}>
      <div style={{ display: 'flex', gap: 8 }}>
        <div style={{ flex: 1, minWidth: 0 }}><Input value={value} maxLength={500} placeholder={t('receptionist.appearance.avatarPlaceholder')} onChange={(e) => onChange(e.target.value)} /></div>
        {pending ? (
          <>
            <img src={pending} alt="" width={36} height={36} style={{ borderRadius: '50%', objectFit: 'cover', flexShrink: 0 }} />
            <Button kind="primary" disabled={saving} onClick={() => { onCommit?.(pending); setPending(null); }}>{t('receptionist.appearance.avatarUse')}</Button>
            <Button kind="ghost" disabled={saving} onClick={() => setPending(null)}>{t('receptionist.discard')}</Button>
          </>
        ) : (
          <Button disabled={busy} onClick={() => fileRef.current?.click()}>{busy ? t('receptionist.appearance.avatarUploading') : t('receptionist.appearance.avatarUpload')}</Button>
        )}
        <input ref={fileRef} type="file" accept="image/*" hidden onChange={(e) => pick(e.target.files?.[0])} />
      </div>
      {err && <span role="alert" style={{ ...t12, color: C.danger }}>{err}</span>}
    </div>
  );
}

/* A font is picked, not typed: the common ones, the site's own font, or a custom stack. */
function FontPicker({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  const { t } = useT();
  const known = value === '' || value === 'inherit' || FONT_CHOICES.some((f) => f.id === value);
  const [custom, setCustom] = React.useState(!known);
  const sel = custom ? '__custom' : value === '' ? '__default' : value;
  return (
    <div style={{ display: 'grid', gap: 8 }}>
      <Dropdown label={t('receptionist.appearance.font')} value={sel}
        onChange={(v) => {
          if (v === '__custom') { setCustom(true); return; }
          setCustom(false);
          onChange(v === '__default' ? '' : v);
        }}
        options={[
          { id: '__default', label: t('receptionist.appearance.font.default') },
          { id: 'inherit', label: t('receptionist.appearance.font.inherit') },
          ...FONT_CHOICES.map((f) => ({ id: f.id, label: f.label })),
          { id: '__custom', label: t('receptionist.appearance.font.custom') },
        ]} />
      {custom && <Input value={value === 'inherit' ? '' : value} maxLength={120} placeholder={t('receptionist.appearance.fontPlaceholder')} onChange={(e) => onChange(e.target.value)} />}
    </div>
  );
}

function ColorInput({ value, fallback, onChange, label }: { value?: string; fallback: string; onChange: (v: string | undefined) => void; label: string }) {
  const { t } = useT();
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
      <input type="color" aria-label={label} value={value || fallback} onChange={(e) => onChange(e.target.value)} style={{ width: 30, height: 28, border: 0, padding: 0, background: 'transparent', cursor: 'pointer' }} />
      <span style={{ ...t12, color: value ? C.bright : C.dimmest, flex: 1 }}>{value || t('receptionist.appearance.default')}</span>
      {value && <Button kind="ghost" onClick={() => onChange(undefined)} title={t('receptionist.appearance.reset')}>↺</Button>}
    </div>
  );
}

function Range({ value, min, max, fallback, onChange, unit = 'px', label }: { value?: number; min: number; max: number; fallback: number; onChange: (v: number) => void; unit?: string; label: string }) {
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
      <input type="range" aria-label={label} min={min} max={max} value={value ?? fallback} onChange={(e) => onChange(Number(e.target.value))} style={{ flex: 1 }} />
      <span style={{ ...t12, width: 48, textAlign: 'end' }}>{value ?? fallback}{unit}</span>
    </div>
  );
}

/* The live preview is sticky, but scrolled fully up it starts below the agent header, so on a short panel its
   bottom (the message box) fell under the edge. Shrink it just enough to fit what is visible; it grows back to
   full size as the panel scrolls and the preview rises to its sticky spot. */
function useFitScale(col: React.RefObject<HTMLDivElement>, inner: React.RefObject<HTMLDivElement>, reserve: number): { scale: number; w: number; h: number } {
  const [fit, setFit] = React.useState({ scale: 1, w: 0, h: 0 });
  React.useLayoutEffect(() => {
    const c = col.current, el = inner.current;
    const sc = c?.closest('.rcp') as HTMLElement | null;
    if (!c || !el || !sc) return;
    let raf = 0;
    const measure = () => {
      raf = 0;
      const w = el.offsetWidth, h = el.offsetHeight;
      if (!w || !h) return; // no layout (hidden panel)
      // Room measured for the panel scrolled fully up (the worst case), so the size is one steady value: it never
      // changes while scrolling (no flicker), and the preview is fully visible at the top and when pinned.
      const parent = c.parentElement as HTMLElement;
      const topAtRest = parent.getBoundingClientRect().top - sc.getBoundingClientRect().top + sc.scrollTop + (el.getBoundingClientRect().top - c.getBoundingClientRect().top);
      const room = sc.clientHeight - topAtRest - 12 - reserve; // reserve: the pinned save bar / result popup
      // Width too: the settings keep at least ~300px beside the preview, so on a narrow panel the preview gives way first.
      const wRoom = parent.clientWidth - 16 - 300;
      const scale = Math.round(Math.max(0.5, Math.min(1, room / h, wRoom / w)) * 100) / 100;
      setFit((p) => (p.scale === scale && p.w === w && p.h === h ? p : { scale, w, h }));
    };
    const queue = () => { if (!raf) raf = requestAnimationFrame(measure); };
    measure();
    const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(queue) : null;
    ro?.observe(sc); ro?.observe(el); ro?.observe(c.parentElement as HTMLElement);
    return () => { ro?.disconnect(); if (raf) cancelAnimationFrame(raf); };
  }, [reserve]);
  return fit;
}

export function Appearance({ draft, set, onSaveTheme, busy = false, barOpen = false }: { draft: Draft; set: (d: Partial<Draft>) => void; onSaveTheme?: (patch: Partial<Theme>) => void; busy?: boolean; barOpen?: boolean }) {
  const { t } = useT();
  const th = draft.theme;
  const setT = (p: Partial<Theme>) => set({ theme: { ...th, ...p } });
  const [suggestion, setSuggestion] = React.useState('');
  const accent = th.accent || draft.accent_color;
  const setSuggestions = (list: string[]) => (onSaveTheme ? onSaveTheme({ suggestions: list }) : setT({ suggestions: list }));
  const col = React.useRef<HTMLDivElement>(null);
  const prev = React.useRef<HTMLDivElement>(null);
  const reserve = barOpen ? 64 : 0;
  const fit = useFitScale(col, prev, reserve);

  return (
    <div style={{ display: 'flex', gap: 16, alignItems: 'flex-start', flexWrap: 'nowrap' }}>
      <div style={{ flex: '1 1 0', display: 'flex', flexDirection: 'column', gap: 12, minWidth: 0 }}>
        <Card>
          <CardHead title={t('receptionist.appearance.launcher')} />
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 14 }}>
            <Field label={t('receptionist.appearance.position')}>
              <Segments label={t('receptionist.appearance.position')} value={th.position || 'right'} onChange={(v) => setT({ position: v })} options={[{ id: 'left', label: t('receptionist.appearance.left') }, { id: 'right', label: t('receptionist.appearance.right') }]} />
            </Field>
            <Field label={t('receptionist.appearance.icon')}>
              <Dropdown label={t('receptionist.appearance.icon')} value={(th.launcher_icon || 'avatar') as 'avatar' | NonNullable<Theme['launcher_icon']>}
                onChange={(v) => setT({ launcher_icon: v === 'avatar' ? undefined : v })}
                options={(['avatar', 'chat', 'help', 'phone', 'spark', 'calendar', 'none'] as const).map((i) => ({ id: i, label: t(`receptionist.appearance.icon.${i}`) }))} />
            </Field>
            <Field label={t('receptionist.appearance.label')} hint={t('receptionist.appearance.labelHint')}>
              <Input value={th.launcher_label || ''} maxLength={40} onChange={(e) => setT({ launcher_label: e.target.value })} />
            </Field>
            <Field label={t('receptionist.appearance.launcherSize')}><Range label={t('receptionist.appearance.launcherSize')} value={th.launcher_size} min={44} max={76} fallback={56} onChange={(v) => setT({ launcher_size: v })} /></Field>
            <Field label={t('receptionist.appearance.offsetX')}><Range label={t('receptionist.appearance.offsetX')} value={th.offset_x} min={0} max={200} fallback={20} onChange={(v) => setT({ offset_x: v })} /></Field>
            <Field label={t('receptionist.appearance.offsetY')}><Range label={t('receptionist.appearance.offsetY')} value={th.offset_y} min={0} max={200} fallback={20} onChange={(v) => setT({ offset_y: v })} /></Field>
          </div>
        </Card>

        <Card>
          <CardHead title={t('receptionist.appearance.window')} />
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 14 }}>
            <Field label={t('receptionist.appearance.subtitle')}><Input value={th.subtitle || ''} maxLength={80} placeholder={t('receptionist.appearance.subtitlePlaceholder')} onChange={(e) => setT({ subtitle: e.target.value })} /></Field>
            <Field label={t('receptionist.appearance.avatar')} hint={t('receptionist.appearance.avatarHint')}><AvatarInput value={th.avatar_url || ''} onChange={(v) => setT({ avatar_url: v })} onCommit={onSaveTheme ? (url) => onSaveTheme({ avatar_url: url }) : undefined} busy={busy} /></Field>
            <Field label={t('receptionist.appearance.placeholder')}><Input value={th.placeholder || ''} maxLength={80} onChange={(e) => setT({ placeholder: e.target.value })} /></Field>
            <Field label={t('receptionist.appearance.font')} hint={t('receptionist.appearance.fontHint')}><FontPicker value={th.font_family || ''} onChange={(v) => setT({ font_family: v })} /></Field>
            <Field label={t('receptionist.appearance.fontSize')}><Range label={t('receptionist.appearance.fontSize')} value={th.font_size} min={12} max={18} fallback={15} onChange={(v) => setT({ font_size: v })} /></Field>
            <Field label={t('receptionist.appearance.radius')}><Range label={t('receptionist.appearance.radius')} value={th.radius} min={8} max={28} fallback={20} onChange={(v) => setT({ radius: v })} /></Field>
            <Field label={t('receptionist.appearance.width')}><Range label={t('receptionist.appearance.width')} value={th.width} min={360} max={560} fallback={400} onChange={(v) => setT({ width: v })} /></Field>
            <Field label={t('receptionist.appearance.height')}><Range label={t('receptionist.appearance.height')} value={th.height} min={420} max={820} fallback={580} onChange={(v) => setT({ height: v })} /></Field>
          </div>
          <Field label={t('receptionist.appearance.suggestions')} hint={t('receptionist.appearance.suggestionsHint')}>
            <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
              {(th.suggestions || []).map((s) => (
                <span key={s} style={{ ...t12, color: C.bright, border: `1px solid ${C.pillStroke}`, borderRadius: 14, padding: '3px 4px 3px 10px', display: 'inline-flex', alignItems: 'center', gap: 4 }}>
                  {s}<button type="button" data-styled data-rcp aria-label={t('receptionist.appearance.removeSuggestion')} disabled={busy} onClick={() => setSuggestions((th.suggestions || []).filter((x) => x !== s))} style={{ ...paint('transparent', '0', C.dim), cursor: 'pointer' }}>×</button>
                </span>
              ))}
            </div>
            {(th.suggestions || []).length < 4 && (
              <form onSubmit={(e) => { e.preventDefault(); const v = suggestion.trim(); if (v && !busy && !(th.suggestions || []).includes(v)) { setSuggestions([...(th.suggestions || []), v]); setSuggestion(''); } }} style={{ display: 'flex', gap: 8 }}>
                <Input value={suggestion} maxLength={80} onChange={(e) => setSuggestion(e.target.value)} placeholder={t('receptionist.appearance.suggestionPlaceholder')} />
                <Button type="submit" disabled={!suggestion.trim() || busy}>{t('receptionist.appearance.add')}</Button>
              </form>
            )}
          </Field>
          <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between' }}>
            <span style={{ display: 'flex', flexDirection: 'column', gap: 2 }}>
              <span style={{ ...t13, color: C.heading }}>{t('receptionist.appearance.branding')}</span>
              <span style={t12}>{t('receptionist.appearance.brandingHelp')}</span>
            </span>
            <Switch on={th.show_branding === true} onChange={(v) => setT({ show_branding: v })} label={t('receptionist.appearance.branding')} />
          </div>
        </Card>

        <Card>
          <CardHead title={t('receptionist.appearance.colors')} sub={t('receptionist.appearance.colorsSub')} />
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 12 }}>
            {COLOR_ROWS.map(([k, key]) => (
              <Field key={k} label={t(`receptionist.appearance.color.${key}`)}>
                <ColorInput label={t(`receptionist.appearance.color.${key}`)} value={th[k] as string | undefined}
                  fallback={COLOR_DEFAULTS[k] ?? draft.accent_color}
                  onChange={(v) => setT({ [k]: v } as Partial<Theme>)} />
              </Field>
            ))}
          </div>
        </Card>

        <Card>
          <CardHead title={t('receptionist.appearance.css')} sub={t('receptionist.appearance.cssSub')} />
          <TextArea value={draft.custom_css} maxLength={8000} rows={6} spellCheck={false} onChange={(e) => set({ custom_css: e.target.value })}
            placeholder={'.head { border-bottom: 3px solid #e8590c; }\n.sug { font-weight: 600; }'} style={{ fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace', fontSize: 12 }} />
        </Card>
      </div>
      <div ref={col} style={{ flex: '0 0 auto', marginBottom: reserve, position: 'sticky', top: 'calc(var(--rcp-head, 160px) + 8px)', display: 'flex', flexDirection: 'column', gap: 8, alignItems: 'center' }}>
        <span style={t11}>{t('receptionist.preview.live')}</span>
        <div style={fit.w ? { width: fit.w * fit.scale, height: fit.h * fit.scale } : { visibility: 'hidden' }}>
          <div ref={prev} style={{ width: 'max-content', transform: fit.scale < 1 ? `scale(${fit.scale})` : undefined, transformOrigin: 'top left' }}>
            <WidgetPreview name={draft.name} color={accent} greeting={draft.greeting} theme={th} customCss={draft.custom_css} />
          </div>
        </div>
      </div>
    </div>
  );
}

// ── Quality checks ───────────────────────────────────────────────────────────────
// Golden questions asked as a visitor would, graded on what the answer must (not)
// contain. Written by the owner or by WPOS ("write quality checks from my pages").

/** The last run, but only while it still matches the current list of questions. */
/** "£243.00 from 2 orders" — the money first (largest currency), then the other results. */
export function salesLine(conv: { kind: string; currency: string | null; count: number; value: number }[] | undefined): { money: string | null; count: number } {
  const list = conv ?? [];
  const paid = list.filter((c) => c.value > 0 && c.currency).sort((a, b) => b.value - a.value)[0];
  let money: string | null = null;
  if (paid) {
    try { money = new Intl.NumberFormat(undefined, { style: 'currency', currency: paid.currency as string }).format(paid.value); } catch { money = `${paid.value.toFixed(2)} ${paid.currency}`; }
  }
  return { money, count: list.reduce((n, c) => n + c.count, 0) };
}

export function freshRun(checks: QualityCheck[], last: CheckRun | null | undefined): CheckRun | null {
  return last && last.results.length === checks.length && last.results.every((r, i) => r.question === checks[i]?.question) ? last : null;
}

export const checkStatus = (r: CheckRun['results'][number]): 'pass' | 'fail' | 'error' => r.status ?? (r.pass ? 'pass' : 'fail');

/** Which checks to list: everything that needs attention, then passes up to 4 rows, unless expanded. */
export function visibleChecks(count: number, run: CheckRun | null, all: boolean): number[] {
  const idx = Array.from({ length: count }, (_, i) => i);
  if (all || count <= 5) return idx;
  const problems = idx.filter((i) => run && checkStatus(run.results[i]) !== 'pass');
  const rest = idx.filter((i) => !problems.includes(i)).slice(0, Math.max(0, 4 - problems.length));
  return [...problems, ...rest];
}

export function QualityChecks({ agent, onRan }: { agent: Receptionist; onRan: () => void }) {
  const { t } = useT();
  const ago = useAgo();
  const [running, setRunning] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [open, setOpen] = React.useState<number | null>(null);
  const [showAll, setShowAll] = React.useState(false);
  const checks = agent.checks ?? [];
  const last = agent.checks_last;
  const fresh = freshRun(checks, last);

  const runNow = async () => {
    setRunning(true); setError(null);
    try {
      await receptionistApi.runChecks();
      onRan();
    } catch (e) {
      setError(errorText(e, t('receptionist.checks.failed')));
    } finally {
      setRunning(false);
    }
  };

  const errors = fresh ? fresh.results.filter((r) => checkStatus(r) === 'error').length : 0;
  const failed = fresh ? fresh.results.filter((r) => checkStatus(r) === 'fail').length : 0;
  return (
    <Card>
      <CardHead
        title={t('receptionist.checks.title')}
        sub={checks.length ? t('receptionist.checks.sub', { n: checks.length }) : t('receptionist.checks.subEmpty')}
        right={checks.length > 0 && (
          <Button kind={fresh ? 'secondary' : 'primary'} disabled={running} icon={<Play size={13} />} onClick={runNow}>
            {running ? t('receptionist.checks.running', { n: checks.length }) : t('receptionist.checks.run')}
          </Button>
        )}
      />
      {error && <Banner tone="danger">{error}</Banner>}
      {checks.length === 0 ? (
        <div style={{ display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap' }}>
          <span style={{ ...t12, flex: 1, minWidth: 200 }}>{t('receptionist.checks.empty')}</span>
          <Button icon={<Sparkles size={13} />} onClick={() => chatInputBus.emit(t('receptionist.checks.writePrompt', { name: agent.name }))}>{t('receptionist.checks.write')}</Button>
        </div>
      ) : (
        <>
          {fresh && (
            <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
              <Pill tone={failed ? 'danger' : errors ? 'warn' : 'ok'} dot>{t('receptionist.checks.score', { passed: fresh.passed, total: fresh.total })}</Pill>
              {errors > 0 && <Pill tone="warn">{t('receptionist.checks.errors', { n: errors })}</Pill>}
              <span style={t12}>{ago(fresh.at)}</span>
            </div>
          )}
          {visibleChecks(checks.length, fresh, showAll).map((i) => {
            const c = checks[i];
            const r = fresh?.results[i];
            const st = r ? checkStatus(r) : null;
            return (
              <div key={i} style={{ borderTop: `1px solid ${C.hair}`, paddingTop: 10, display: 'flex', flexDirection: 'column', gap: 6 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                  {st === 'pass' ? <CheckCircle2 size={15} color={C.ok} /> : st === 'fail' ? <XCircle size={15} color={C.danger} /> : st === 'error' ? <AlertCircle size={15} color={C.warn} /> : <span style={{ width: 15, height: 15, borderRadius: 8, border: `1.5px dashed ${C.dim}` }} />}
                  <button type="button" data-styled data-rcp onClick={() => setOpen(open === i ? null : i)} disabled={!r}
                    style={{ ...t13, ...paint('transparent', 'none', C.heading), flex: 1, textAlign: 'start', padding: 0, cursor: r ? 'pointer' : 'default' }}>
                    “{c.question}”
                  </button>
                  {r && st === 'fail' && (
                    <Button icon={<Sparkles size={13} />} onClick={() => chatInputBus.emit(t('receptionist.checks.fixPrompt', { name: agent.name, question: c.question, reasons: r.reasons.join('; ') }))}>{t('receptionist.overview.fix')}</Button>
                  )}
                </div>
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 4, paddingInlineStart: 23 }}>
                  {(c.must_include ?? []).map((m) => <Pill key={`i${m}`} tone="ok">{t('receptionist.checks.must', { text: m })}</Pill>)}
                  {(c.must_not_include ?? []).map((m) => <Pill key={`x${m}`} tone="neutral">{t('receptionist.checks.mustNot', { text: m })}</Pill>)}
                </div>
                {r && st !== 'pass' && r.reasons.length > 0 && <span style={{ ...t12, color: st === 'error' ? C.warn : C.danger, paddingInlineStart: 23 }}>{r.reasons.join(' · ')}</span>}
                {r && open === i && (
                  <div style={{ ...t12, color: C.bright, background: C.pill, borderRadius: 8, padding: '8px 10px', marginInlineStart: 23, whiteSpace: 'pre-wrap' }}>
                    {r.answer.replace(/\[([^\]]+)\]\([^)]+\)/g, '$1') || t('receptionist.checks.noAnswer')}
                    <div style={{ ...t11, marginTop: 4 }}>{(r.ms / 1000).toFixed(1)}s</div>
                  </div>
                )}
              </div>
            );
          })}
          {!showAll && visibleChecks(checks.length, fresh, false).length < checks.length && (
            <Button kind="ghost" onClick={() => setShowAll(true)}>{t('receptionist.checks.showAll', { n: checks.length })}</Button>
          )}
          <Button kind="ghost" icon={<Sparkles size={13} />} onClick={() => chatInputBus.emit(t('receptionist.checks.morePrompt', { name: agent.name }))}>{t('receptionist.checks.more')}</Button>
        </>
      )}
    </Card>
  );
}

// ── Skills, placement, audience ───────────────────────────────────────────────
// Skills are connected by WPOS (or a plugin): abilities, REST routes, content and
// pages read as the visitor. Here the owner switches them on per assistant and
// says where the assistant appears and who may chat with it.

export function SkillsSection({ draft, set, state }: { draft: Draft; set: (p: Partial<Draft>) => void; state: ReceptionistState }) {
  const { t } = useT();
  const agentName = draft.name || state.agent?.name || '';
  const toggle = <T,>(list: T[], v: T) => (list.includes(v) ? list.filter((x) => x !== v) : [...list, v]);
  const audiences = [
    { id: 'everyone', label: t('receptionist.skills.audEveryone') },
    { id: 'logged_in', label: t('receptionist.skills.audLoggedIn') },
    ...state.roles,
    ...state.skills.flatMap((s) => (s.available ? s.audiences : [])),
  ];
  return (
    <>
      <Card>
        <CardHead
          title={t('receptionist.skills.title')}
          sub={t('receptionist.skills.sub')}
          right={<Button icon={<Sparkles size={13} />} onClick={() => chatInputBus.emit(t('receptionist.skills.connectPrompt', { name: agentName }))}>{t('receptionist.skills.connect')}</Button>}
        />
        {state.skills.length === 0 ? (
          <span style={t12}>{t('receptionist.skills.none')}</span>
        ) : state.skills.map((sk) => {
          const on = draft.skills.includes(sk.id);
          return (
            <div key={sk.id} style={{ display: 'flex', gap: 12, alignItems: 'flex-start', borderTop: `1px solid ${C.hair}`, paddingTop: 12, opacity: sk.available ? 1 : 0.55 }}>
              <div style={{ flex: 1, display: 'flex', flexDirection: 'column', gap: 4 }}>
                <span style={{ ...t13, color: C.heading }}>{sk.label}{!sk.available && <span style={t12}> · {t('receptionist.skills.unavailable')}</span>}</span>
                {sk.description && <span style={t12}>{sk.description}</span>}
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 4 }}>
                  {sk.tools.map((tool) => <span key={tool.name} title={tool.description}><Pill tone="neutral">{tool.name}</Pill></span>)}
                </div>
              </div>
              <Switch on={on} disabled={!sk.available} label={sk.label} onChange={() => set({ skills: toggle(draft.skills, sk.id) })} />
            </div>
          );
        })}
        <span style={t12}>{t('receptionist.skills.safety')}</span>
      </Card>

      <Card>
        <CardHead title={t('receptionist.skills.whereTitle')} sub={t('receptionist.skills.whereSub')} />
        <Segments<'everywhere' | 'selected'> label={t('receptionist.skills.whereTitle')} value={draft.show_on} onChange={(v) => set({ show_on: v })}
          options={[{ id: 'everywhere', label: t('receptionist.skills.everywhere') }, { id: 'selected', label: t('receptionist.skills.selected') }]} />
        {draft.show_on === 'selected' && (
          <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
            {state.post_types.map((pt) => {
              const on = draft.post_types.includes(pt.name);
              return (
                <button key={pt.name} type="button" data-styled data-rcp aria-pressed={on} onClick={() => set({ post_types: toggle(draft.post_types, pt.name) })}
                  style={{ ...t12, ...paint(on ? C.bright : C.pill, `1px solid ${on ? C.bright : C.pillStroke}`, on ? C.card : C.bright), borderRadius: 14, padding: '4px 10px', cursor: 'pointer' }}>
                  {pt.label}
                </button>
              );
            })}
          </div>
        )}
        <Field label={t('receptionist.skills.audience')}>
          <select data-styled data-rcp value={draft.audience} onChange={(e) => set({ audience: e.target.value })}
            style={{ ...t13, ...paint(C.pill, `1px solid ${C.pillStroke}`, C.heading), borderRadius: 8, padding: '7px 10px' }}>
            {audiences.map((a) => <option key={a.id} value={a.id}>{a.label}</option>)}
          </select>
        </Field>
        <span style={t12}>{t('receptionist.skills.audienceHelp')}</span>
        <Segments<Draft['reply_length']> label={t('receptionist.skills.length')} value={draft.reply_length} onChange={(v) => set({ reply_length: v })}
          options={[{ id: 'short', label: t('receptionist.skills.short') }, { id: 'normal', label: t('receptionist.skills.normal') }, { id: 'long', label: t('receptionist.skills.long') }]} />
      </Card>
    </>
  );
}

// ── Experiences: building blocks → any shape ─────────────────────────────────────
// Prebuilt shapes to start from, and whatever WPOS composes from the blocks.

export function ExperiencesSection({ agentName }: { agentName: string }) {
  const { t } = useT();
  const [list, setList] = React.useState<Experience[] | null>(null);
  const [presets, setPresets] = React.useState<Record<string, Preset>>({});
  const [catalog, setCatalog] = React.useState<BlockCatalog | null>(null);
  const [editing, setEditing] = React.useState<string | null>(null);
  const [open, setOpen] = React.useState<string | null>(null);
  // Reloads an open inline preview after the editor saved.
  const [openKey, setOpenKey] = React.useState(0);
  const [error, setError] = React.useState<string | null>(null);
  const [idea, setIdea] = React.useState('');
  const load = React.useCallback(() => {
    receptionistApi.experiences().then((r) => setList(r.experiences)).catch((e) => setError(errorText(e, t('receptionist.error.load'))));
  }, [t]);
  React.useEffect(() => {
    load();
    receptionistApi.blocks().then((r) => { setPresets(r.presets); setCatalog(r); }).catch(() => undefined);
  }, [load]);
  const build = (prompt: string) => chatInputBus.emit(prompt);
  const [deleting, setDeleting] = React.useState<string | null>(null);
  const remove = async (id: string) => {
    setDeleting(null);
    try { await receptionistApi.deleteExperience(id); load(); } catch (e) { setError(errorText(e, t('receptionist.error.generic'))); }
  };
  const edited = editing && list ? list.find((e) => e.id === editing) : null;
  const PLACEMENT: Record<string, string> = { inline: t('receptionist.exp.inline'), page: t('receptionist.exp.page'), floating: t('receptionist.exp.floating'), sidebar: t('receptionist.exp.sidebar'), modal: t('receptionist.exp.modal') };
  const deletingExp = deleting && list ? list.find((x) => x.id === deleting) : null;
  return (
    <>
      {deletingExp && (
        <ConfirmDialog
          title={t('receptionist.exp.deleteTitle')}
          message={t('receptionist.exp.deleteConfirm', { name: deletingExp.name })}
          onConfirm={() => remove(deletingExp.id)}
          onCancel={() => setDeleting(null)}
        />
      )}
      {edited && catalog && (
        <ExperienceEditor experience={edited} catalog={catalog} onClose={() => { setEditing(null); setOpenKey((k) => k + 1); }}
          onSaved={(e) => setList((l) => (l ?? []).map((x) => (x.id === e.id ? { ...x, ...e } : x)))} />
      )}
      <Card>
        <CardHead title={t('receptionist.exp.buildTitle')} sub={t('receptionist.exp.buildSub')} />
        <form onSubmit={(e) => { e.preventDefault(); if (idea.trim()) { build(t('receptionist.exp.customPrompt', { idea: idea.trim(), name: agentName })); setIdea(''); } }} style={{ display: 'flex', gap: 8 }}>
          <Input value={idea} onChange={(e) => setIdea(e.target.value)} placeholder={t('receptionist.exp.ideaPlaceholder')} aria-label={t('receptionist.exp.buildTitle')} />
          <Button kind="primary" type="submit" icon={<Sparkles size={13} />} disabled={!idea.trim()}>{t('receptionist.exp.buildIt')}</Button>
        </form>
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 10 }}>
          {Object.entries(presets).map(([id, p]) => (
            <div key={id} style={{ border: `1px solid ${C.stroke}`, borderRadius: 10, padding: 12, display: 'flex', flexDirection: 'column', gap: 6 }}>
              <span style={{ ...t13, color: C.heading, fontWeight: 600 }}>{p.label}</span>
              <span style={{ ...t12, flex: 1 }}>{p.about}</span>
              <Button icon={<Sparkles size={13} />} onClick={() => build(t('receptionist.exp.presetPrompt', { shape: p.label, name: agentName }))}>{t('receptionist.exp.withWpos')}</Button>
            </div>
          ))}
        </div>
      </Card>

      <Card>
        <CardHead title={t('receptionist.exp.listTitle')} sub={t('receptionist.exp.listSub')} />
        {error && <Banner tone="danger">{error}</Banner>}
        {list === null ? <Skeleton h={80} /> : list.length === 0 ? <span style={t12}>{t('receptionist.exp.none')}</span> : list.map((e) => (
          <div key={e.id} style={{ borderTop: `1px solid ${C.hair}`, paddingTop: 10, display: 'flex', flexDirection: 'column', gap: 8 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
              <span style={{ ...t13, color: C.heading, flex: 1, minWidth: 160 }}>{e.name}</span>
              {e.placed === false
                ? <Pill tone="warn" dot>{t('receptionist.exp.notPlaced')}</Pill>
                : <Pill tone={e.enabled ? 'ok' : 'neutral'} dot>{PLACEMENT[e.spec.placement] ?? e.spec.placement}</Pill>}
              <code style={{ ...t11, background: C.pill, borderRadius: 6, padding: '2px 6px' }}>[wpos_experience id=&quot;{e.id}&quot;]</code>
              <Button kind="ghost" onClick={() => setOpen(open === e.id ? null : e.id)}>{open === e.id ? t('receptionist.exp.hide') : t('receptionist.exp.preview')}</Button>
              <a href={safeHref(e.preview_url)} target="_blank" rel="noopener noreferrer" style={{ ...t12, color: C.info, display: 'inline-flex', alignItems: 'center', gap: 4 }}><ExternalLink size={12} />{t('receptionist.exp.openTab')}</a>
              <Button kind="secondary" disabled={!catalog} onClick={() => setEditing(e.id)}>{t('receptionist.exp.edit')}</Button>
              <Button kind="ghost" onClick={() => build(t('receptionist.exp.changePrompt', { name: e.name, id: e.id }))}>{t('receptionist.exp.change')}</Button>
              <Button kind="danger" onClick={() => setDeleting(e.id)}>{t('receptionist.exp.delete')}</Button>
            </div>
            {open === e.id && (
              <iframe key={openKey} title={e.name} src={e.preview_url} style={{ width: '100%', height: 620, border: `1px solid ${C.stroke}`, borderRadius: 10, background: '#f6f7f9' }} />
            )}
          </div>
        ))}
      </Card>
    </>
  );
}

// ── Bot protection (site-wide): a check before any chat session starts ─────────────

export function BotProtection() {
  const { t } = useT();
  const [view, setView] = React.useState<BotGuardView | null>(null);
  const [mode, setMode] = React.useState<BotGuardMode>('proof_of_work');
  const [siteKey, setSiteKey] = React.useState('');
  const [secret, setSecret] = React.useState('');
  const [busy, setBusy] = React.useState(false);
  const [msg, setMsg] = React.useState<{ tone: 'ok' | 'danger'; text: string } | null>(null);
  React.useEffect(() => {
    receptionistApi.botGuard().then((v) => { setView(v); setMode(v.mode); setSiteKey(v.turnstile_site_key); }).catch(() => undefined);
  }, []);
  if (!view) return <Skeleton h={120} />;
  const dirty = mode !== view.mode || siteKey !== view.turnstile_site_key || secret !== '';
  const save = async () => {
    setBusy(true); setMsg(null);
    try {
      const v = await receptionistApi.saveBotGuard({ mode, turnstile_site_key: siteKey, ...(secret ? { turnstile_secret: secret } : {}) });
      setView(v); setSecret(''); setMsg({ tone: 'ok', text: t('receptionist.bot.saved') });
    } catch (e) {
      setMsg({ tone: 'danger', text: errorText(e, t('receptionist.error.generic')) });
    } finally { setBusy(false); }
  };
  return (
    <Card>
      <CardHead title={t('receptionist.bot.title')} sub={t('receptionist.bot.sub')} />
      <Segments<BotGuardMode> label={t('receptionist.bot.mode')} value={mode} onChange={setMode} options={[
        { id: 'proof_of_work', label: t('receptionist.bot.pow') },
        { id: 'turnstile', label: t('receptionist.bot.turnstile') },
        { id: 'off', label: t('receptionist.bot.off') },
      ]} />
      <span style={t12}>{t(`receptionist.bot.about.${mode}`)}</span>
      {mode === 'turnstile' && (
        <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 12 }}>
          <Field label={t('receptionist.bot.siteKey')}><Input value={siteKey} onChange={(e) => setSiteKey(e.target.value.trim())} placeholder="0x4AAAAAAA…" /></Field>
          <Field label={t('receptionist.bot.secret')} hint={view.turnstile_secret_set ? t('receptionist.bot.secretSet') : undefined}>
            <Input type="password" autoComplete="off" value={secret} onChange={(e) => setSecret(e.target.value.trim())} placeholder={view.turnstile_secret_set ? '••••••••' : ''} />
          </Field>
        </div>
      )}
      {msg && <Banner tone={msg.tone}>{msg.text}</Banner>}
      <div><Button kind="primary" disabled={busy || !dirty} onClick={() => void save()}>{busy ? t('receptionist.saving') : t('receptionist.save')}</Button></div>
    </Card>
  );
}
