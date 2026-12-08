/**
 * Typed client for /wpcursor/v1/site-agent/* — the Site Agents panel.
 *
 * Every route is a ReceptionistService call on the plugin, the same code the
 * wpos-site-agents/* abilities run, so the panel and the AI never disagree.
 * AI keys are write-only: the server never sends one back.
 */

import { wpRestFetch } from './api';

export type SupplyMode = 'auto' | 'wpos' | 'byok';
export type Provider = 'anthropic' | 'openai' | 'google' | 'openrouter' | 'elevenlabs';

/** Voice (docs/site-agents-voice.md in the backend). */
export interface VoiceSettings {
  enabled: boolean;
  voice_id: string;
  voice_name: string;
  quality: 'fast' | 'expressive';
  speed: number;
  stability: number;
  language: string;
  button_label: string;
  spoken_greeting: string;
}
export interface VoiceInfo {
  voice_id: string;
  name: string;
  description: string;
  gender: string;
  accent: string;
  age: string;
  use_case: string;
  category: string;
  preview_url: string | null;
}
export type Template = 'receptionist' | 'tutor' | 'faq' | 'leads' | 'custom';
export type ReplyLength = 'short' | 'normal' | 'long';
export type LeadStatus = 'new' | 'contacted' | 'won' | 'lost';
export type Outcome = 'answered' | 'lead' | 'handoff' | 'unanswered' | 'converted' | 'other';

/** The widget's look. Mirrors backend theme.js, which validates every field. */
export interface Theme {
  position?: 'right' | 'left';
  offset_x?: number;
  offset_y?: number;
  width?: number;
  height?: number;
  radius?: number;
  font_family?: string;
  font_size?: number;
  accent?: string;
  accent_text?: string;
  header_bg?: string;
  header_text?: string;
  panel_bg?: string;
  text?: string;
  bot_bubble_bg?: string;
  bot_bubble_text?: string;
  user_bubble_text?: string;
  launcher_bg?: string;
  launcher_text?: string;
  launcher_icon?: 'chat' | 'help' | 'phone' | 'spark' | 'calendar' | 'none';
  launcher_label?: string;
  launcher_size?: number;
  avatar_url?: string;
  subtitle?: string;
  placeholder?: string;
  suggestions?: string[];
  show_branding?: boolean;
}

export interface Receptionist {
  id: string;
  name: string;
  status: 'draft' | 'live' | 'paused';
  template: Template;
  business_name: string;
  greeting: string;
  instructions: string;
  accent_color: string;
  take_leads: boolean;
  pass_to_team: boolean;
  product_finder: boolean;
  retention_days: number;
  disclosure: string;
  supply_mode: SupplyMode;
  monthly_cap_usd: number;
  fallback_to_credits: boolean;
  theme: Theme;
  custom_css: string;
  checks: QualityCheck[];
  checks_last: CheckRun | null;
  reply_length: ReplyLength;
  voice?: Partial<VoiceSettings>;
  /** The site's main assistant (the one shown when nothing more specific fits). */
  primary: boolean;
  skills: string[];
  show_on: 'everywhere' | 'selected';
  post_types: string[];
  post_ids: number[];
  /** everyone | logged_in | role:<role> | <skill>:<audience> */
  audience: string;
}

export interface AgentSummary {
  id: string;
  name: string;
  template: Template;
  status: 'draft' | 'live' | 'paused';
  primary: boolean;
  shown: boolean;
  skills: string[];
}

export interface SkillInfo {
  id: string;
  label: string;
  description: string;
  available: boolean;
  tools: { name: string; description: string }[];
  audiences: { id: string; label: string }[];
}

export interface QualityCheck {
  question: string;
  must_include?: string[];
  must_not_include?: string[];
}

export interface CheckRun {
  at: string;
  passed: number;
  failed?: number;
  /** Questions that got no answer for a reason outside the agent (rate limit, cap). */
  errors?: number;
  total: number;
  results: Array<{ question: string; status?: 'pass' | 'fail' | 'error'; pass: boolean; reasons: string[]; answer: string; ms: number; conversation_id?: string }>;
}

export interface Usage {
  month: {
    conversations: number;
    inputTokens: number;
    outputTokens: number;
    estCostUsd: number;
    creditsDebited: number;
    byokCostUsd: number;
    avgLatencyMs: number | null;
  };
  spent_usd: number;
  cap_usd: number;
  outcomes: Record<Outcome, number>;
  daily: { day: string; conversations: number }[];
  unanswered: { conversation_id: string; question: string; at: string }[];
  answers_to_check: number;
  /** Results linked to chats this month (orders, enrolments, actions), per kind and currency. */
  conversions?: { kind: string; currency: string | null; count: number; value: number }[];
  supply: { mode: 'wpos' | 'byok' | null; provider?: Provider; scope?: 'site' | 'account' | 'wpos'; fast_model?: string; reason?: string };
  knowledge: { documents: number; chunks: number; lastSync: string | null };
}

export interface ProviderKey {
  id: string;
  site_id: string | null;
  provider: Provider;
  key_last4: string;
  fast_model: string;
  smart_model: string | null;
  status: 'unverified' | 'verified' | 'failing';
  last_error: string | null;
}

export interface Lead {
  id: number;
  title: string;
  kind: 'lead' | 'callback' | 'handoff' | 'message';
  status: LeadStatus;
  email: string;
  phone: string;
  message: string;
  conversation_id: string;
  notes: { at: number; by: number; text: string }[];
  created_at: number;
  edit_url: string;
}

export interface ReceptionistState {
  connected: boolean;
  show_on_site: boolean;
  lead_email: string;
  admin_email: string;
  site_name: string;
  agent: Receptionist | null;
  usage: Usage | null;
  keys: {
    byok_allowed: boolean;
    providers: Provider[];
    verified_models: Record<Provider, { fast: string[]; smart: string[] }>;
    keys: ProviderKey[];
  } | null;
  leads: Lead[];
  lead_counts: Record<LeadStatus, number>;
  /** Leads stored this month (all statuses). */
  lead_month?: number;
  /** Outcome of the last per-lead notification email; null until one was tried. */
  lead_mail?: { ok: boolean; at: number; error: string } | null;
  leads_url: string;
  site_url: string;
  shop: boolean;
  agents: AgentSummary[];
  skills: SkillInfo[];
  post_types: { name: string; label: string }[];
  roles: { id: string; label: string }[];
  routing: { webhook_url: string; secret_hint: string; weekly_digest: boolean; last_delivery: { ok: boolean; status: number; error: string; at: number; test?: boolean } | null };
  /** Hosts the chat may show as links, site-wide (PG-097); [] = any https link. */
  link_domains?: string[];
  error: string;
}

export interface ConversationRow {
  id: string;
  outcome: Outcome | null;
  page_url: string | null;
  started_at: string;
  last_message_at: string;
  messages: number;
  first_question: string;
  is_test: boolean;
  needs_review: boolean;
}

export interface ConversationDetail {
  id: string;
  outcome: Outcome | null;
  page_url: string | null;
  started_at: string;
  messages: { role: 'user' | 'assistant'; content: string; citations: { title: string; url: string }[] | null; flags: { type: string; amounts?: string[] }[] | null; created_at: string }[];
  actions: { tool: string; args: Record<string, string | null>; status: string; created_at: string }[];
}

/** Everything the agent's settings can take; every field optional. */
export type ReceptionistPatch = Partial<Omit<Receptionist, 'id' | 'status' | 'template' | 'theme' | 'primary' | 'voice'>> & {
  voice?: Partial<VoiceSettings>;
  /** Merged over the current theme; null resets a field. */
  theme?: { [K in keyof Theme]?: Theme[K] | null };
  status?: 'live' | 'paused';
  show_on_site?: boolean;
  lead_email?: string;
  lead_webhook_url?: string;
  weekly_digest?: boolean;
  rotate_webhook_secret?: boolean;
  /** Replaces the site-wide chat link allowlist (PG-097); [] = any https link. */
  link_domains?: string[];
};

export interface Experience {
  id: string;
  name: string;
  agent_id: string;
  enabled: boolean;
  spec: { placement: Placement; root: unknown; values?: Record<string, unknown>; launcher?: Record<string, unknown> };
  preview_url: string;
  /** Actually live somewhere: shown on its pages (floating / sidebar) or its shortcode is in a published post. */
  placed?: boolean;
  updated_at: number;
  /** Tools of the assistant's switched-on skills: what blocks may call. */
  tools?: string[];
}

export type Placement = 'inline' | 'page' | 'floating' | 'sidebar' | 'modal';

export interface PropSpec { type: string; required?: boolean; values?: (string | number)[]; min?: number; max?: number; about?: string }
export interface BlockSpec { about: string; props: Record<string, PropSpec>; children: string | null }
export interface BlockCatalog {
  blocks: Record<string, BlockSpec>;
  common: Record<string, string>;
  actions: Record<string, string>;
  placements: Record<string, string>;
  presets: Record<string, Preset>;
}

export interface Preset { label: string; about: string; needs: string[] }

export interface SiteUser {
  id: number;
  name: string;
  login: string;
  roles: string[];
}

export interface PreviewSession {
  token: string;
  agent_id: string;
  api_base: string;
}

/* The assistant the panel is looking at. Every call carries it (?agent=);
   routes that are site-wide ignore it. null = the site's main assistant. */
let currentAgent: string | null = null;
const scoped = (path: string) => (currentAgent ? `${path}${path.includes('?') ? '&' : '?'}agent=${encodeURIComponent(currentAgent)}` : path);
const call = <T,>(path: string, init?: Parameters<typeof wpRestFetch>[1]) => wpRestFetch<T>(scoped(path), init);

export type BotGuardMode = 'proof_of_work' | 'turnstile' | 'off';
export interface BotGuardView { mode: BotGuardMode; turnstile_site_key: string; turnstile_secret_set: boolean }

export const receptionistApi = {
  /** Switch the panel to another assistant (null = the main one). */
  select: (agentId: string | null) => { currentAgent = agentId; },
  selected: () => currentAgent,

  get: () => call<ReceptionistState>('/site-agent'),

  deleteAgent: (id: string) => wpRestFetch<{ deleted: string; state: ReceptionistState }>(`/site-agent/agents/${encodeURIComponent(id)}`, { method: 'DELETE' }),

  setup: (input: ReceptionistPatch & { template: Template; new?: boolean }) =>
    call<ReceptionistState>('/site-agent/setup', { method: 'POST', body: JSON.stringify(input), timeout: 120_000 }),

  update: (patch: ReceptionistPatch) =>
    call<ReceptionistState>('/site-agent', { method: 'PATCH', body: JSON.stringify(patch) }),

  resync: () => call<ReceptionistState>('/site-agent/sync', { method: 'POST', timeout: 120_000 }),

  /** asUserId: undefined = you, 0 = a logged-out visitor, n = that user (e.g. a student). */
  previewSession: (asUserId?: number) =>
    call<PreviewSession>('/site-agent/preview-session', { method: 'POST', body: JSON.stringify(asUserId === undefined ? {} : { as_user_id: asUserId }) }),

  experiences: () => wpRestFetch<{ experiences: Experience[] }>('/site-agent/experiences'),
  blocks: () => wpRestFetch<BlockCatalog>('/site-agent/blocks'),
  saveExperience: (input: { id: string; name?: string; agent?: string; spec: Experience['spec'] }) =>
    wpRestFetch<Experience>('/site-agent/experiences', { method: 'PUT', body: JSON.stringify(input) }),
  deleteExperience: (id: string) => wpRestFetch<{ deleted: string }>(`/site-agent/experiences/${encodeURIComponent(id)}`, { method: 'DELETE' }),

  voices: () => call<{ supply: 'byok' | 'wpos' | null; voices: VoiceInfo[] }>('/site-agent/voices'),
  botGuard: () => call<BotGuardView>('/site-agent/bot-guard'),
  saveBotGuard: (body: { mode?: BotGuardMode; turnstile_site_key?: string; turnstile_secret?: string }) =>
    call<BotGuardView>('/site-agent/bot-guard', { method: 'PUT', body: JSON.stringify(body) }),

  users: (search: string) => call<{ users: SiteUser[] }>(`/site-agent/users?search=${encodeURIComponent(search)}`),

  conversations: (before?: string) =>
    call<{ conversations: ConversationRow[] }>(`/site-agent/conversations?limit=30${before ? `&before=${encodeURIComponent(before)}` : ''}`),

  conversation: (id: string) => call<ConversationDetail>(`/site-agent/conversations/${encodeURIComponent(id)}`),

  leads: (status?: LeadStatus) =>
    call<{ leads: Lead[]; total: number }>(`/site-agent/leads?limit=50${status ? `&status=${status}` : ''}`),

  updateLead: (id: number, patch: { status?: LeadStatus; note?: string }) =>
    call<Lead>(`/site-agent/leads/${id}`, { method: 'PATCH', body: JSON.stringify(patch) }),

  runChecks: () => call<CheckRun>('/site-agent/checks/run', { method: 'POST', body: '{}', timeout: 300_000 }),

  testWebhook: () => call<{ ok: boolean; status: number; error: string }>('/site-agent/webhook-test', { method: 'POST', timeout: 30_000 }),

  digest: (send: boolean) => call<{ subject?: string; body?: string; sent?: boolean; to?: string }>('/site-agent/digest', { method: 'POST', body: JSON.stringify({ send }), timeout: 60_000 }),

  erase: (match: { email?: string; phone?: string; conversation_id?: string }) =>
    call<{ leads_deleted: number; conversations_deleted: number }>('/site-agent/erase', { method: 'POST', body: JSON.stringify(match), timeout: 60_000 }),

  saveKey: (input: { provider: Provider; api_key: string; fast_model: string; scope: 'site' | 'account' }) =>
    call<{ warning: string | null; state: ReceptionistState }>('/site-agent/keys', { method: 'PUT', body: JSON.stringify(input), timeout: 60_000 }),

  deleteKey: (id: string) => call<ReceptionistState>(`/site-agent/keys/${encodeURIComponent(id)}`, { method: 'DELETE' }),
};

/** The server's sentence when it sent one, else a generic fallback. */
export function errorText(e: unknown, fallback: string): string {
  return e instanceof Error && e.message && e.message !== 'Request failed' ? e.message : fallback;
}
