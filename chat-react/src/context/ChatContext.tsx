import { nextAttention, clearAttentionError } from '../utils/attention';
import { isCodexChoice, type ModelChoice } from '@/utils/modelHandshake';
import { zipExtractErrorMessage, zipSkippedMessage } from '../utils/zipExtractMessage';
import { zipExtractedAttachments } from '../utils/zipAttachments';
import { migrateAutoPlan, readAutoPlan, writeAutoPlan } from '../utils/autoPlan';
import { readRuntimeSelection, toKnownChoice, type EffortLevel } from '@/utils/runtimeSelection';
import * as React from 'react';
import { WebSocketService, getWebSocketService, destroyWebSocketService, parkWebSocketService, discardParkedWebSocketService, hasParkedWebSocket, takeParkedWebSocketService } from '../services/websocket';
import { initAnalytics, analytics, trackVisibility, flushTimeSpent, schedulePostHogLoad, applyAnalyticsTier } from '../utils/analytics';
import { fileApi, wpRestFetch, ApiError, conversationsApi } from '../services/api';
import { settingsApi } from '../services/settingsApi';
import { workspaceAdmissionStatus } from '../utils/workspaceAdmission';
import { isAutoScanPrompt } from '../utils/autoScan';
import { COMPACT_COMMAND, compactOutcome, compactBlockedReason } from '../utils/compaction';
import { useMessages } from '../hooks/useMessages';
import { useConversations } from '../hooks/useConversations';
import { useTodos } from '../hooks/useTodos';
import { clearFeedbackPrompt } from '../hooks/useFeedbackPrompt';
import { formatToolDisplayName } from '../utils/toolDisplayName';
import { MAX_REFERENCED_CONVERSATIONS } from '../constants/dragTypes';
import { useLayout } from './LayoutContext';
import { classifyArtifact, normalizeWorkspaceFilePath } from '../utils/workspacePath';
import { ticketFocusBus } from '../services/ticketFocusBus';
import { stripTodosBlock, collectTodoSnapshots } from '../utils/todosBlock';
import { lastTurnStartIndex } from '../utils/turnBoundary';
import { completionPageTarget, getFollowEditsEnabled, isVisualTool, lastEditedWidgetId, resolveCompletionPage, splitToolName } from '../utils/visualEdits';
import { extractAskBlock, extractNumberedQuestion } from '../utils/askBlock';
import { isRunActiveForView } from '../utils/runScope';
import { invalidateWorkspaceFilesCache, addWorkspaceFiles } from '../hooks/useWorkspaceFiles';
import { refreshSiteMedia } from '../hooks/useSiteMedia';
import { getCachedSitePages } from '../hooks/useSitePages';
import { refreshSiteTree } from '../hooks/refreshSiteTree';
import { getPreviewLiveUrl } from '../utils/previewLiveUrl';
import { conversationPreviewTarget, recordPreviewEvent } from '../utils/conversationPreview';
import { refreshSiteFonts } from '../hooks/useSiteFonts';
import { codeRefKey, type CodeFileDescriptor } from '../hooks/useSiteCodeFiles';
import { questionPresenceBus } from '../services/questionPresenceBus';
import { showOsNotification } from '../utils/osNotification';
import { clearBrowserTabStatus, showBrowserTabStatus } from '../utils/browserTabStatus';
import { revealBus } from '../services/revealBus';
import { clearMismatchGuard, isSiteIdentityMismatch, nextMismatchRecovery, reloadPage, safeSessionStorage } from '../services/siteIdentity';
import { t as translate } from '../i18n';
import {
  isMcpTool,
  validateToolResult,
  summarizeMcpRun,
  type McpCallRecord,
  type RunOutcome,
} from '../utils/mcpValidation';
import type {
  Message,
  Conversation,
  UploadedFile,
  CreditsInfo,
  UsageData,
  PermissionRequest,
  ConnectionStatus,
  Agent,
  Plan,
  ScrapedPage,
  Moodboard,
  MediaGallery,
  BrowserPreviewState,
  McpStatus,
  WSMessage,
  ConnectedMessage,
  StreamEventMessage,
  ToolUseMessage,
  ToolResultMessage,
  ResultMessage,
  CreditsInfoMessage,
  CreditConsumedMessage,
  CreditsDeductedMessage,
  CreditsReconciledMessage,
  MessageStats,
  CreditsExhaustedMessage,
  ProviderKeyProblemMessage,
  SupplyInfoMessage,
  CreditRefundedMessage,
  TaskPausedMessage,
  PermissionRequestMessage,
  PermissionExpiredMessage,
  ErrorMessage,
  ConversationCreatedMessage,
  ConversationTitleUpdatedMessage,
  FollowUpSuggestionsMessage,
  AgentSwitchedMessage,
  CurrentAgentMessage,
  McpSetupCompleteMessage,
  McpSetupErrorMessage,
  McpStatusMessage,
  AuthErrorMessage,
  UsageUpdateMessage,
  UsageStreamingMessage,
  CompactingMessage,
  CompactResultMessage,
  MoodboardUpdateMessage,
  MoodboardOpenMessage,
  MoodboardsListMessage,
  MediaGalleryUpdateMessage,
  MediaGalleryOpenMessage,
  PreviewPageMessage,
  SessionResumeMessage,
  PlanCreatedMessage,
  PageScrapedMessage,
  ScrapedPagesMessage,
  ProcessEndMessage,
  TodoItem,
  WidgetPreviewState,
  ToolUse,
  ConversationRef,
  PromptMessage,
} from '../types';
import type { Notification } from '../components/chat/NotificationBanner';
import { isPanelAvailable } from '../constants/panelCapabilities';
import { toTier, resolveModelHandshake, applyProviderFlags, readProviderFlags } from '../utils/modelHandshake';
import { shouldOfferPluginUpdate, readAppliedUpdateVersion, UPDATE_APPLIED_KEY, coreUpdateRedirect } from '../utils/pluginUpdateGate';
import { playbookStore } from '../services/playbookStore';
import { dashboardUrl } from '../utils/dashboardUrl';
import { AGENT_LIST } from '../constants/agents';
import { parseAgentSupply, runsOnOwnKey, type AgentSupply } from '../utils/agentSupply';
import { advancePermission, enqueuePermission, expirePermission, type PermissionQueueState } from './permissionQueue';
import { REST_NS_EWB_V2 } from '../constants/legacyProtocol';

/* Refusals that point at AI Providers in the dashboard: the workspace's own
   key missing or rejected, or the person's own Claude sign-in expired or not
   usable on this site. */
type ProviderProblemCode = 'KEY_MISSING' | 'KEY_FAILING' | 'SUBSCRIPTION_EXPIRED' | 'SUBSCRIPTION_UNAVAILABLE';
const PROVIDER_PROBLEM_TEXT: Record<ProviderProblemCode, string> = {
  KEY_MISSING: 'notify.providerKeyMissing',
  KEY_FAILING: 'notify.providerKeyFailing',
  SUBSCRIPTION_EXPIRED: 'notify.subscriptionExpired',
  SUBSCRIPTION_UNAVAILABLE: 'notify.subscriptionUnavailable',
};
function isProviderProblem(code: unknown): code is ProviderProblemCode {
  return typeof code === 'string' && Object.prototype.hasOwnProperty.call(PROVIDER_PROBLEM_TEXT, code);
}

/* Upload-related banners auto-clear after 5s (Atif: "when a notification
   related to the upload occurs, remove it after 5s"). Matched by their
   stable ids so unrelated persistent banners (credits, plugin-update,
   task-completed, process-exit, …) keep lingering until dismissed. Any
   banner can also opt in explicitly via `autoDismissMs`. */
const UPLOAD_NOTIFICATION_IDS = new Set<string>([
  'upload-error',
  'already-exists',
  'zip-wp-media',
  'zip-restore',
  'fonts-added',
]);
const UPLOAD_NOTIFICATION_AUTO_DISMISS_MS = 5000;

/* The green terminal banner ("Page updated", "3 changes applied") clears
   itself after this long — long enough to read at a glance, short enough that
   it doesn't sit over the composer while the user types the next message. The
   partial/failure variants are NOT auto-dismissed: their text is what the user
   needs in order to retry or report. */
const TASK_BANNER_AUTO_DISMISS_MS = 6000;



// ---- Active conversation persistence (survives page refresh) ----
//
// Written to BOTH stores. sessionStorage is per tab, which keeps two tabs on two
// chats apart — but it dies with the tab: wp-admin opened in a new tab, the
// browser closed and reopened, a restored session all came back with no chat,
// the next message started a NEW conversation, and the agent had forgotten
// everything. localStorage survives those and is read when the tab has nothing.
// Scoped by site so two sites on one origin (subdirectory multisite) never
// restore each other's chat.
const ACTIVE_CONVO_KEY = 'wpchat_active_conversation';

function hasPendingConvoRestore(): boolean {
  try { return !!sessionStorage.getItem(ACTIVE_CONVO_KEY); } catch { return false; }
}

function activeConvoLocalKey(): string {
  const siteId = (window as unknown as { wposConfig?: { siteId?: string } }).wposConfig?.siteId;
  return siteId ? `${ACTIVE_CONVO_KEY}:${siteId}` : ACTIVE_CONVO_KEY;
}

// ---- Auto site-scan the first time ever this site has a fresh chat ----
//
// Fires a synthetic "scan my site" prompt exactly once per site — gated on a
// single source of truth: a durable, SITE-LEVEL flag (a WP option, read
// fresh into `window.wposConfig.siteScanned` on every page load — see
// ReactChatPage::getConfig). Not '1' → this site has never been scanned, so
// the next genuinely fresh/welcome chat state fires it. '1' → skip,
// unconditionally, no matter what else is true (a re-activation, a new tab,
// a reload, "New chat", a different admin, a different device — none of it
// matters).
//
// A per-browser localStorage flag used to gate this instead (PR #353 review,
// blocking item 2): it reset for every new browser/device/user on the same
// site, so an established site with a whole team re-ran — and re-billed —
// the scan once per member per device, forever. The option is read once, at
// page load, into `wposConfig`, so two tabs opened at the same instant
// before either has persisted can still both fire; that narrow race is
// accepted rather than solved here, in exchange for closing the "every
// browser, every device, indefinitely" repeat the old flag produced.
function hasSiteBeenScanned(): boolean {
  const config = (window as unknown as { wposConfig?: { siteScanned?: string | boolean } }).wposConfig;
  return config?.siteScanned === '1' || config?.siteScanned === true;
}

/** Dev/staging install (WP Engine staging, .local/.test, ngrok — see PHP's
 *  DomainLock::isStagingDomain) OR one of our own disposable trial-sandbox
 *  containers (TRIAL_ID env var — see `isTrialSandbox`, domain-independent
 *  and deliberately NOT folded into DomainLock's suffix list: that list also
 *  drives the license domain-lock bypass, a much bigger blast radius than
 *  this one UX decision — kanban #357 review, blocking 1). The auto-scan
 *  below skips both unconditionally: a trial sandbox is disposable/
 *  pre-seeded content, not a real customer site, and a dev/staging clone
 *  shouldn't spend real credits on an unrequested scan either. */
function isStagingOrSandboxSite(): boolean {
  const config = (window as unknown as {
    wposConfig?: { isStagingDomain?: string | boolean; isTrialSandbox?: string | boolean };
  }).wposConfig;
  return config?.isStagingDomain === '1' || config?.isStagingDomain === true
    || config?.isTrialSandbox === '1' || config?.isTrialSandbox === true;
}

/** Which conversation the auto-scan itself created, once that's happened (a
 *  WP option — see ReactChatPage::getConfig's `siteScanConversationId`).
 *  Used below to exclude the scan's OWN conversation from the "earlier work"
 *  history note by exact id, not by guessing from its title: the regex this
 *  used to be (`/\b(status|scan|audit)\b/i`) also matched real user chats —
 *  "Fix order status emails", "SEO audit of the homepage", "Scan for broken
 *  links" — and silently dropped them from the note (PR #353 review,
 *  non-blocking item 3). */
function siteScanConversationId(): string {
  const config = (window as unknown as { wposConfig?: { siteScanConversationId?: string } }).wposConfig;
  return config?.siteScanConversationId || '';
}

/** Persists the site-level flag, and which conversation the scan created, via
 *  POST /site-scan/mark. Best-effort: on failure, `siteScanned` simply stays
 *  '0' in the config the NEXT page load reads, so the scan is offered again
 *  rather than the flag being silently lost with nothing to show for it.
 *
 *  Called once the backend has actually created a conversation for the
 *  auto-scan prompt (from the `conversation_created` handler below) — NOT at
 *  fire time. Marking it eagerly, before the prompt was known to have
 *  reached the backend, spent the site's one-and-only scan on sends that
 *  never actually ran: sendMessage refuses outright while another
 *  conversation is still processing, and a dropped connection before the ack
 *  looked identical to a completed run (PR #353 review, non-blocking item
 *  1). This still doesn't cover every failure after that point (a run that
 *  dies mid-stream still counts as spent), but it closes the case that was
 *  actually reachable on a fresh site with nothing else going on. */
function persistSiteScanned(conversationId: string): void {
  void settingsApi.siteScan.mark(conversationId).catch(() => { /* see docstring above */ });
}

/** Builds the auto-scan prompt. When `recentConversationTitles` is non-empty
 *  (the site has other real past/in-progress chats, the scan's own past
 *  conversation already excluded by the caller), it's given the titles and
 *  told to weave a brief, natural mention of them into the reply — so
 *  returning to a site with unfinished work doesn't read as "starting from
 *  zero" just because THIS particular chat is fresh.
 *
 *  CURRENTLY UNREACHABLE (kanban #357 review, non-blocking 3): the fire
 *  effect below now additionally requires `convos.conversations.length ===
 *  0` before it will fire at all (fixing the "fires on plugin update, not
 *  just fresh install" bug — see its docstring), which means the caller can
 *  never pass a non-empty `recentConversationTitles`. Left in place rather
 *  than removed: `wpos_site_scanned` is now also backfilled
 *  server-side for pre-existing sites (Migrator::migrateToV1100), so the
 *  conversations.length check is belt-and-braces rather than load-bearing —
 *  if it's ever loosened back to allow a non-empty history (trusting the
 *  server-side flag alone), this becomes live again with no further changes
 *  needed. `siteScanConversationId` below exists solely to support this. */
function buildAutoScanPrompt(recentConversationTitles: string[]): string {
  const titles = recentConversationTitles;
  const historyNote = titles.length > 0
    ? ' You also have earlier work in other conversations on this site — naturally mention ' +
      `1-2 of them by name in a single short line (e.g. "You've also got earlier work here on ` +
      `${titles[0]}."). Titles: ${titles.slice(0, 3).join(', ')}. Keep it brief and natural, not a ` +
      'raw list, and never say what you are or are not pulling from.'
    : '';
  return (
    'Give me a FAST status of my site — speed matters more than completeness here. Make AT MOST 5 ' +
    'tool calls total, one each for: pages, widgets, snippets, active plugins, environment info. Call ' +
    'each ONCE — do not repeat, re-check, or double back on any of them, and do NOT open, read, or ' +
    `verify individual file contents.${historyNote} Track your progress with a \`\`\`todos block (one ` +
    'step per call, exactly: "Checking pages", "Checking widgets", "Checking snippets", "Checking ' +
    'plugins & environment", "Compiling status"). This MUST be incremental, one step at a time — do ' +
    'NOT wait until the end and mark everything completed in one go. Emit it before your first tool ' +
    'call (step 1 in_progress, rest pending); the moment step 1\'s call returns, immediately emit an ' +
    'updated block (step 1 completed, step 2 in_progress) BEFORE making the next call; repeat for ' +
    'every step, so each one flips to completed right after its own call finishes, not all together ' +
    "at the very end. Don't narrate between calls — no filler text, just the todos blocks and the " +
    'final report. Format the final reply in clean markdown: a one-line summary first, then a ' +
    '`### Environment`, `### Content`, and `### Needs attention` heading each followed by a bullet ' +
    "list — no dense paragraphs. Finish by asking if I'm ready to start working on one of them."
  );
}

/* Duplicate-send safety net. autoScanFiredRef alone only guards against
   re-firing WITHIN one mount — it can't protect against the provider itself
   remounting (e.g. React Fast Refresh remounting on a hook-shape change
   during dev, or any other unexpected remount), which hands the effect a
   brand-new ref and lets it fire again. sessionStorage (tab-scoped, survives
   a remount, cleared when the tab actually closes) catches that: a second
   fire within the cooldown is almost certainly a remount echo, not a new
   visit, so it's suppressed. A deliberate reload/"New chat" minutes later is
   unaffected — nobody does that within 15s of the last one. */
const AUTO_SCAN_COOLDOWN_KEY = 'wpchat_auto_scan_cooldown';
const AUTO_SCAN_COOLDOWN_MS = 15000;
function autoScanCooldownActive(): boolean {
  try {
    const last = Number(sessionStorage.getItem(AUTO_SCAN_COOLDOWN_KEY) || '0');
    return Date.now() - last < AUTO_SCAN_COOLDOWN_MS;
  } catch { return false; }
}
function markAutoScanFired(): void {
  try { sessionStorage.setItem(AUTO_SCAN_COOLDOWN_KEY, String(Date.now())); } catch { /* storage unavailable */ }
}

// The store is resolved inside the try: merely touching `localStorage` throws in
// a sandboxed or storage-blocked context.
function writeStore(getStore: () => Storage, key: string, value: string | null): void {
  try {
    const store = getStore();
    if (value) store.setItem(key, value);
    else store.removeItem(key);
  } catch { /* storage unavailable */ }
}

function readStore(getStore: () => Storage, key: string): { id: string; title: string } | null {
  try {
    const raw = getStore().getItem(key);
    if (!raw) return null;
    const parsed = JSON.parse(raw);
    return parsed && typeof parsed.id === 'string' && parsed.id ? parsed : null;
  } catch {
    return null;
  }
}

const CONVO_AGENTS_KEY = 'wpos_conversation_agents';

function loadConversationAgents(): Record<string, string> {
  try {
    return JSON.parse(localStorage.getItem(CONVO_AGENTS_KEY) || '{}');
  } catch {
    return {};
  }
}

function rememberConversationAgent(conversationId: string, agentId?: string): void {
  if (!agentId) return;
  try {
    const map = loadConversationAgents();
    map[conversationId] = agentId;
    localStorage.setItem(CONVO_AGENTS_KEY, JSON.stringify(map));
  } catch { /* storage unavailable */ }
}

function saveActiveConversation(id: string | null, title?: string): void {
  const value = id ? JSON.stringify({ id, title: title || 'Chat' }) : null;
  writeStore(() => sessionStorage, ACTIVE_CONVO_KEY, value);
  writeStore(() => localStorage, activeConvoLocalKey(), value);
}

/** Only a definite "gone / not yours" may forget the saved chat. A network blip,
 *  a 401 mid token-renewal or a restarting backend used to clear it too — and the
 *  next message then silently started a brand-new conversation. */
function isConversationGone(err: unknown): boolean {
  return err instanceof ApiError && (err.status === 404 || err.status === 403);
}
// ---- Bell notification when work completes ----
let notificationPermissionRequested = false;

function requestNotificationPermission(): void {
  if (notificationPermissionRequested) return;
  notificationPermissionRequested = true;
  if ('Notification' in window && Notification.permission === 'default') {
    Notification.requestPermission();
  }
}

/** The tools a turn deliberately leaves 'running'/'pending' at turn-end
 *  because they're waiting on the USER, not on agent work — mirrors
 *  useMessages.ts's own INTERACTIVE_TOOLS (kept as a separate literal since
 *  that one is local to a closure there; the two lists must agree). */
const INTERACTIVE_TOOL_NAMES = new Set(['AskUserQuestion', 'select_widget_revision']);

/** A plain reply that closes on a question ("What would you like to do?"): the agent is waiting for
 *  the person, so the tab shows the hand, not a completion tick. Trailing markdown/emoji punctuation is ignored. */
function endsWithQuestion(content: unknown): boolean {
  if (typeof content !== 'string') return false;
  const last = content.trim().split(/\r?\n/).filter((l) => l.trim()).pop() ?? '';
  return /[?？]['"”’)\]*_`\s]*$/.test(last.trim());
}

/**
 * True when the turn ended because the agent is waiting on the user to
 * answer a question — not because the whole task finished. A "result" WS
 * event fires for both, so the bell/title/notification would otherwise claim
 * "Your task is complete!" while the agent is sitting there blocked (#kanban
 * bug: this misled a user who'd switched tabs into thinking a task had
 * finished when it had only paused for a clarifying question).
 *
 * Checks the LAST assistant message the same three ways QuestionBlock
 * (Message.tsx) surfaces a question, so this can never disagree with what's
 * actually rendered: an interactive tool left running/pending, a fenced
 * ```ask block (headless-CLI mode), or the plain-text numbered-question
 * fallback. Deliberately reads messagesRef synchronously here rather than
 * questionPresenceBus — that store is populated by QuestionBlock's own
 * effect on mount, which commits after this WS handler already ran, so
 * reading it here would race the very re-render it depends on.
 */
function isWaitingForUserInput(messages: Message[]): boolean {
  for (let i = messages.length - 1; i >= 0; i--) {
    const m = messages[i];
    if (m.role !== 'assistant') continue;
    if (m.tools?.some(
      (t) => INTERACTIVE_TOOL_NAMES.has(t.name) && (t.status === 'running' || t.status === 'pending'),
    )) {
      return true;
    }
    return Boolean(extractAskBlock(m.content) || extractNumberedQuestion(m.content) || endsWithQuestion(m.content));
  }
  return false;
}

/**
 * @param waitingForInput  true / false when the finished run is the one on
 *   screen; null when it ran in another conversation, whose messages are not
 *   loaded here, so neither claim can be made honestly.
 * @param conversationId   the conversation the run belonged to; a click on
 *   the notification opens it.
 */
function notifyWorkComplete(
  waitingForInput: boolean | null,
  conversationId: string | null,
  onOpen: (conversationId: string) => void,
): void {
  playChime();
  showOsNotificationBody(waitingForInput, conversationId, onOpen);
}

function playChime(): void {
  try {
    const ctx = new (window.AudioContext || (window as any).webkitAudioContext)();
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.frequency.value = 830;
    osc.type = 'sine';
    gain.gain.setValueAtTime(0.3, ctx.currentTime);
    gain.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.5);
    osc.start(ctx.currentTime);
    osc.stop(ctx.currentTime + 0.5);
    // Second tone (pleasant two-tone chime)
    const osc2 = ctx.createOscillator();
    const gain2 = ctx.createGain();
    osc2.connect(gain2);
    gain2.connect(ctx.destination);
    osc2.frequency.value = 1050;
    osc2.type = 'sine';
    gain2.gain.setValueAtTime(0, ctx.currentTime + 0.15);
    gain2.gain.setValueAtTime(0.25, ctx.currentTime + 0.15);
    gain2.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.7);
    osc2.start(ctx.currentTime + 0.15);
    osc2.stop(ctx.currentTime + 0.7);
  } catch { /* AudioContext unavailable */ }
}

function showOsNotificationBody(
  waitingForInput: boolean | null,
  conversationId: string | null,
  onOpen: (conversationId: string) => void,
): void {
  // Browser notification \u2014 different copy when the agent is blocked on the
  // user rather than actually finished, so switching back to the tab tells
  // the truth instead of "complete" for a task that's still waiting.
  showOsNotification(
    'WPOS',
    {
      // "Task complete" for a finished run — including one in another
      // conversation, whose messages are not loaded so waitingForInput is null.
      // Only a run on screen that stopped to ask a question says it needs input.
      body: translate(waitingForInput ? 'notify.os.needsInput' : 'notify.os.taskComplete'),
      icon: getConfig()?.pluginUrl ? `${getConfig()?.pluginUrl}assets/admin/icons/wpos-default.svg` : undefined,
      tag: 'wpos-done', // replaces previous notification
      silent: true, // we play our own sound
    },
    { conversationId },
    ({ conversationId: id }) => { if (id) onOpen(id); },
  );

  showBrowserTabStatus(waitingForInput ? 'question' : 'done');
}

/** The composer tray of a chat that has no id yet (the welcome screen / "New task"). */
const NEW_CHAT_KEY = '__new__';
interface ComposerTray { files: UploadedFile[]; refs: ConversationRef[] }
const EMPTY_FILES: UploadedFile[] = [];
const EMPTY_REFS: ConversationRef[] = [];
const EMPTY_TRAY: ComposerTray = { files: EMPTY_FILES, refs: EMPTY_REFS };

function loadActiveConversation(): { id: string; title: string } | null {
  return readStore(() => sessionStorage, ACTIVE_CONVO_KEY)
    ?? readStore(() => localStorage, activeConvoLocalKey());
}

/* ISS-1189 — how long the "Cooking preview" loader sits over the preview when
   a run finishes, before the finished page is revealed. Deliberately short: it
   is a hand-off beat ("here comes your result"), not a progress indicator. */
const PREVIEW_REVEAL_MS = 5000;

/** The task list a paused run had, from the resume frame. */
export function resumeTodos(resume: SessionResumeMessage): TodoItem[] | null {
  const fromTool = (Array.isArray(resume.tools) ? resume.tools : []).filter((t) => t.name === 'TodoWrite').pop();
  const raw = (Array.isArray(resume.todos) && resume.todos.length ? resume.todos
    : (fromTool?.input as { todos?: unknown[] } | undefined)?.todos) as Array<Record<string, unknown>> | undefined;
  if (!Array.isArray(raw) || raw.length === 0) return null;
  return raw
    .filter((t) => t && typeof t.content === 'string')
    .map((t) => ({
      content: t.content as string,
      status: t.status === 'in_progress' || t.status === 'completed' ? t.status : 'pending',
    })) as TodoItem[];
}

/** The message Continue sends after a refresh paused the run. It names what is
 *  already done, so the agent doesn't redo it (images regenerated, widgets
 *  recreated), and hands back the task list so the Tasks panel returns. */
export function buildContinueMessage(resume: SessionResumeMessage): string {
  const done: string[] = [];
  for (const t of Array.isArray(resume.tools) ? resume.tools : []) {
    if (t.status !== 'error' && t.name !== 'TodoWrite') {
      const label = formatToolDisplayName(t.name, t.input || {});
      if (!done.includes(label)) done.push(label);
    }
  }
  const todos = Array.isArray(resume.todos) ? resume.todos : [];
  const lines = todos.map((t) => `- [${t.status === 'completed' ? 'done' : t.status === 'in_progress' ? 'in progress' : 'todo'}] ${t.content}`);
  return [
    'Continue where you left off. The page was refreshed and the run was paused.',
    done.length ? `Already done, do NOT redo it (check what exists first): ${done.join(', ')}.` : '',
    lines.length ? `Task list so far:\n${lines.join('\n')}` : '',
    'Start by re-emitting your task list with the finished tasks marked completed, then do only the remaining work.',
  ].filter(Boolean).join('\n');
}

/** The message Continue sends for a run that was stopped after making progress.
 *  Same shape as buildContinueMessage, built from the stopped reply's own tools
 *  and the last task list in the thread. */
export function buildStoppedContinueMessage(messages: Message[], lastUserText: string): string {
  const last = messages[messages.length - 1];
  const done: string[] = [];
  for (const t of last?.tools ?? []) {
    if (t.status !== 'error' && t.name !== 'TodoWrite') {
      const label = formatToolDisplayName(t.name, t.input || {});
      if (!done.includes(label)) done.push(label);
    }
  }
  const sorted = [...messages].sort((a, b) => a.timestamp - b.timestamp);
  const snapshots = collectTodoSnapshots(sorted, lastTurnStartIndex(sorted), true);
  const todos = snapshots.length ? snapshots[snapshots.length - 1].todos : [];
  const lines = todos.map((t) => `- [${t.status === 'completed' ? 'done' : t.status === 'in_progress' ? 'in progress' : 'todo'}] ${t.content}`);
  return [
    'Continue where you left off. The run was stopped before it finished.',
    lastUserText ? `The request was: ${lastUserText}` : '',
    done.length ? `Already done, do NOT redo it (check what exists first): ${done.join(', ')}.` : '',
    lines.length ? `Task list so far:\n${lines.join('\n')}` : '',
    'Start by re-emitting your task list with the finished tasks marked completed, then do only the remaining work.',
  ].filter(Boolean).join('\n');
}

/* How long a session_resume stays eligible to be re-applied after the reloaded
   conversation's REST load replaces the message list (see applySessionResume).
   The two race on every reload; this only has to outlast that fetch. */
const RESUME_REAPPLY_WINDOW_MS = 30000;

/* Floor between two uncached credit reads on tab refocus. `focus` and
   `visibilitychange` both fire on one alt-tab, and the read they trigger skips
   the plugin's five-minute transient and reaches the backend — so this is what
   keeps somebody flicking between tabs from turning into a request per flick.
   A top-up is all this poll is looking for; it can wait a few seconds. */
const REFOCUS_CREDITS_MIN_INTERVAL_MS = 15000;

interface ChatContextValue {
  // Connection
  connectionStatus: ConnectionStatus;
  /** The server answered with a specific workspace-level reason it will not admit this socket (storage upgrade needed, at
   *  capacity, busy, draining). The banner states it; the generic "Reconnecting" / "Can't reach the server" overlay must
   *  not cover it, because the connection is not what is wrong. */
  workspaceBlocked: boolean;
  error: string | null;
  /** True once the backend rejects the connection auth (WS `auth_error`) —
   *  i.e. the license stopped working at runtime (revoked, site removed, token
   *  no longer valid). Drives App back to the LicenseOnboarding screen so the
   *  user can re-enter / revalidate their key instead of staring at a dead UI. */
  licenseInvalid: boolean;
  /** Force the LicenseOnboarding / "Time to reconnect" screen — e.g. after the
   *  user clears their license locally from Settings. Mirrors the runtime
   *  auth_error path (sets the flag, persists it, drops the socket). */
  markLicenseInvalid: () => void;

  // Conversations
  conversations: ReturnType<typeof useConversations>['conversations'];
  currentConversation: ReturnType<typeof useConversations>['currentConversation'];
  isLoadingConversations: boolean;
  isLoadingMessages: boolean;
  hasMoreConversations: boolean;
  selectConversation: (id: string) => Promise<void>;
  createConversation: (title?: string) => Promise<void>;
  deleteConversation: (id: string) => Promise<void>;
  searchConversations: (query: string) => Promise<void>;
  startNewChat: () => void;
  loadMoreConversations: () => Promise<void>;
  updateConversation: (id: string, data: { title?: string; isFavorite?: boolean }) => Promise<void>;
  toggleFavorite: (id: string) => Promise<void>;

  // Messages
  messages: Message[];
  isStreaming: boolean;
  isThinking: boolean;
  thinkingDuration: number;
  isProcessing: boolean;
  /** `isProcessing || isStreaming`, but only when the run belongs to the
   *  conversation currently on screen. A run in conversation A keeps the two
   *  globals true while the user reads conversation B, so anything describing
   *  the VIEWED conversation's run (the Tasks panel and every todo hook) must
   *  read this instead of OR-ing them itself. See utils/runScope. */
  isRunActive: boolean;
  isCompacting: boolean;
  /** True after the user manually STOPS a run (abort) — used to clear/hide the
   *  Tasks panel so stopped/queued tasks don't linger (#736). Reset when the
   *  next run starts (sendMessage). */
  runStopped: boolean;
  /** Active processing stage label shown in WaitingMessage (e.g. "Recovering session…"). null when no override. */
  processingStage: string | null;
  /** True from the moment the auto site-scan prompt is fired until its first
   *  response content arrives (or the run ends/aborts without one). Drives a
   *  dedicated "Scanning your site…" skeleton takeover in ChatArea instead of
   *  the normal welcome screen / synthetic user bubble. */
  isAutoScanning: boolean;
  /** True when this site has never been scanned and isn't a dev/staging/
   *  trial-sandbox domain — i.e. the auto-scan WILL fire the moment the fire
   *  effect's remaining (async) preconditions resolve (WS connected,
   *  conversation list loaded and empty, license/credits OK). Static for the
   *  whole session (derived from config set at page load), so ChatArea can
   *  use it to hold off rendering the interactive welcome screen while still
   *  connecting — otherwise the composer paints, fully usable, for the whole
   *  WS-connect+auth window (seconds on a cold sandbox) before the scanning
   *  takeover replaces it. */
  autoScanEligible: boolean;
  /** Ends the scanning takeover — the always-visible "Skip" button — by
   *  ABORTING the underlying run and starting a new chat (kanban #353 review
   *  item 2 / #357 review non-blocking 4: this docstring previously said
   *  "without touching the underlying run — the agent keeps working", which
   *  was never what the implementation did). */
  dismissAutoScanning: () => void;

  // Actions
  sendMessage: (content: string, files?: File[]) => Promise<void>;
  abort: (reason?: string) => void;
  sendMessageFeedback: (messageId: string, feedback: 'up' | 'down' | null) => void;
  clearContext: () => void;
  compactConversation: () => void;

  /** Deliver a message into the turn that is already running (#1290 A).
   *  The backend writes it to the live CLI's stdin, so the agent reads it at
   *  its next tool-use boundary and adjusts course inside the SAME run — no
   *  waiting for the turn to end, no new session. Successive calls arrive in
   *  order. Safe to call when idle: the backend treats it as a normal prompt.
   *  Whatever is in the attachment tray rides along and the tray is emptied. */
  steerRun: (content: string) => void;

  // Files
  attachedFiles: UploadedFile[];
  addAttachedFiles: (files: File[]) => Promise<void>;
  removeAttachedFile: (id: string) => void;
  clearAttachedFiles: () => void;
  /** Push a synthetic "skill" attachment pill into the composer — same
   *  visual treatment as audio/doc pills (262×86 horizontal card with
   *  the SKILL badge), but no upload roundtrip. Used by the Skills
   *  catalog's "Use in chat" kebab. */
  attachSkill: (skillId: string, description?: string) => void;
  /** Attach a file that already exists somewhere accessible (e.g. WP
   *  Media Library) without re-uploading it. The given UploadedFile
   *  shape is pushed straight into attachedFiles. De-duped by id so
   *  hammering "Use in chat" doesn't stack duplicate pills. */
  attachExistingFile: (file: UploadedFile) => void;
  /** Chats dragged from the sidebar into the composer, sent with the next
   *  message as context (max MAX_REFERENCED_CONVERSATIONS). */
  referencedConversations: ConversationRef[];
  attachConversationRef: (ref: ConversationRef) => void;
  removeConversationRef: (id: string) => void;

  // Permissions
  pendingPermission: PermissionRequest | null;
  approvePermission: () => void;
  denyPermission: () => void;

  // Model
  model: ModelChoice;
  setModel: (m: ModelChoice) => void;
  providerChoices: ModelChoice[] | null;
  providerSwitchPending: boolean;
  /** The current chat's selected model is one this build doesn't know. */
  providerModelUnavailable: boolean;
  /** False until the backend has said which agent/model this chat runs on.
      Until then `model` is only the initializer's Claude fallback, so the
      picker must not show it (a Codex workspace would flash "Balanced"). */
  modelReady: boolean;
  /** Current chat's thinking effort (null: the model takes none). */
  effort: EffortLevel | null;
  /** Levels the selected model accepts; empty hides the control. */
  effortLevels: EffortLevel[];
  setEffort: (e: EffortLevel) => void;
  /** Account default for new chats (null: unknown to this build / not reported). */
  defaultModel: ModelChoice | null;
  setDefaultModel: (m: 'sonnet' | 'opus') => void;
  /** False until it is known which protocol would carry a default change. */
  defaultModelReady: boolean;

  // Auto-allow tools
  autoAllowTools: boolean;
  setAutoAllowTools: (v: boolean) => void;
  /** Full allow: also auto-approve gated (payment / irreversible) prompts. Off by default. */
  autoAllowGated: boolean;
  setAutoAllowGated: (v: boolean) => void;
  /** Allow ONE tool without prompting again: this chat tab only, or persistently. Approves the pending request too. */
  allowToolFromNowOn: (scope: 'session' | 'always') => void;
  /** Allow everything (gated too when the pending prompt is gated): this chat tab only, or saved as the global setting. Approves the pending request. */
  allowAllFromNowOn: (scope: 'session' | 'always') => void;

  // Auto plan (Settings): plan + approval before any write. Sent per prompt.
  autoPlan: boolean;
  setAutoPlan: (v: boolean) => void;

  // Credits / Usage
  credits: CreditsInfo | null;
  usage: UsageData | null;
  // Bumped each time the backend reports the account is out of credits — on the
  // WS `credits_exhausted` event AND when a send is rejected with a credits
  // error. The credits-exhausted modal watches this to re-open even after the
  // user dismissed it (so dismiss → send again → modal returns).
  creditsExhaustedNonce: number;
  // What pays for this workspace's turns (credits_info / supply_info). null on
  // backends that don't say, which keeps the credits UI exactly as before.
  agentSupply: AgentSupply | null;
  // Push a fresh credits balance into the shared state — used when the Settings
  // license activation returns a new account's balance, so the credits readout
  // updates and the exhausted modal fires WITHOUT a page reload.
  applyCreditsBalance: (balance: number, plan?: string, used?: number, included?: number) => void;
  // Set while a task-list snapshot from a credit-exhaustion pause is waiting
  // to be resumed for this conversation — null once resumed or superseded.
  pausedTaskConversationId: string | null;
  // Explicitly continue the paused task (see pausedTaskConversationId).
  resumeTask: () => void;
  /** The task list from a run a refresh paused, kept on screen until the run
   *  writes its own list again or ends. */
  carriedTodos: TodoItem[] | null;

  // Todos
  currentTodos: TodoItem[];
  completedCount: number;
  totalCount: number;

  // Agent
  currentAgent: Agent | null;
  switchAgent: (agentId: string) => void;

  // Plans & Scraped Pages
  plans: Plan[];
  scrapedPages: ScrapedPage[];

  // Moodboard & Media Gallery
  moodboard: Moodboard | null;
  /** Ask the backend for this site's newest saved moodboard. A no-op once one
   *  is loaded — a live update from the agent always wins. */
  requestLatestMoodboard: () => void;
  /** Bumped by every moodboard_open, so the Branding kit can bring its
   *  Moodboard tab forward even if the user had picked another tab. */
  moodboardOpenNonce: number;
  mediaGallery: MediaGallery | null;

  // Browser Preview
  browserPreview: BrowserPreviewState | null;
  sendPreviewAction: (type: string, params?: Record<string, unknown>) => void;

  // Widget Preview
  widgetPreview: WidgetPreviewState | null;
  /** Imperative widgetPreview setter — wired through so the preview-panel
   *  Components picker can switch the right pane to a selected widget's
   *  render (same `ewb_chat_widget_preview` endpoint the chat flow uses). */
  setWidgetPreview: React.Dispatch<React.SetStateAction<WidgetPreviewState | null>>;

  // Page Preview
  // `reloadKey` lets us force an iframe remount without mutating the URL —
  // some customer sites PHP-fatal when an unknown query param hits their
  // theme/plugins, and at least one fataled even on `#fragment`-only changes
  // when loaded in an iframe context. Bare URL + key-bump avoids both.
  pagePreview: { url: string; pageId?: number; title?: string; reloadKey?: number; component?: { id: string; title?: string } | null } | null;
  /** Imperative pagePreview setter — wired through so the URL-pill page
   *  picker (Figma 4880:395) can navigate the preview iframe to a different
   *  page on user selection. */
  setPagePreview: React.Dispatch<React.SetStateAction<{ url: string; pageId?: number; title?: string; reloadKey?: number; component?: { id: string; title?: string } | null } | null>>;

  // Artifact preview — workspace file shown in ArtifactPanel.
  // `path` is workspace-relative (e.g. `site-assessment.md`).
  // `reloadKey` bump forces re-fetch of the file body without remounting the panel.
  artifactPreview: { path: string; name?: string; mimeType?: string; reloadKey?: number } | null;
  /** True only during the short "Cooking preview" reveal window right AFTER a
   *  run finishes (ISS-1189). While the run is in flight the preview panels
   *  show the user's page untouched — no loader, no agent-working state — and
   *  the produced page is swapped in under this loader once the task is done. */
  previewRevealing: boolean;
  /** The chat that owns the preview state on screen. It flips together with that state
   *  (restorePreview), earlier than `currentConversation`, so per-chat preview slots keyed
   *  by it never receive another chat's page. undefined = not set yet; null = Home. */
  previewOwnerId: string | null | undefined;
  openArtifactPreview: (path: string, opts?: { name?: string; mimeType?: string }) => void;
  closeArtifactPreview: () => void;
  /** Open a site URL in the right-panel page preview (instead of a new browser tab). */
  openPagePreview: (url: string) => void;

  /* Independent doc-tab system — separate from artifactPreview which the
   * Code tab uses for streaming code files. The Files-panel "Open file"
   * action pushes here, each entry gets its own tab in RightPanel. */
  openedDocs: Array<{ id: string; path: string; name: string; openedAt: number }>;
  activeDocId: string | null;
  openDocFile: (path: string, name: string) => void;
  switchDocFile: (currentTabId: string, path: string, name: string) => void;
  closeDocFile: (id: string) => void;
  setActiveDocId: (id: string | null) => void;
  /* Bumps on every workspace-file-producing artifact event (auto-created
   * or user-opened) — the Files panel's only "a file changed" refresh
   * trigger, independent of whether the doc viewer auto-opens (#909
   * follow-up). See openArtifactPreview for the full reasoning. */
  workspaceFilesVersion: number;

  /* Skill detail tabs — mirror of openedDocs, but each entry carries a
   * skill name instead of a workspace path. Opened via the catalog
   * panel's "See details" kebab; rendered as SkillViewerPanel pills in
   * the right-panel tab strip. */
  /* Code-file tabs — the same shape again, carrying a CodeFileDescriptor
   * instead of a workspace path. Opened from the Files panel's Code
   * category; rendered as CodeViewerPanel pills in the right-panel tab
   * strip. Separate from openedDocs because a code file is a row in the
   * SITE (a page, a template part, a snippet), not a file on disk — the
   * doc viewer resolves everything by workspace path and has nothing to
   * open one with. */
  openedCode: Array<{ id: string; file: CodeFileDescriptor }>;
  activeCodeId: string | null;
  openCodeFile: (file: CodeFileDescriptor) => void;
  /** Swap what an ALREADY-OPEN code tab is showing, instead of stacking a
   *  new pill — what the viewer's filename dropdown does, mirroring the doc
   *  viewer's switchDocFile. */
  switchCodeFile: (currentTabId: string, file: CodeFileDescriptor) => void;
  closeCodeTab: (id: string) => void;
  setActiveCodeId: (id: string | null) => void;

  openedSkills: Array<{ id: string; name: string }>;
  activeSkillId: string | null;
  openSkillTab: (name: string) => void;
  closeSkillTab: (id: string) => void;
  /** Close a skill's tab by its name (e.g. after the skill is deleted). */
  closeSkillTabByName: (name: string) => void;
  setActiveSkillId: (id: string | null) => void;

  // MCP Status
  mcpStatus: McpStatus | null;

  // Follow-up suggestions
  followUpSuggestions: string[];

  // Process active indicator
  isProcessActive: boolean;
  // Which conversation is currently being processed (for tab indicator)
  processingConversationId: string | null;
  /** Background chats that need a look: asked a question or finished. */
  conversationAttention: Record<string, 'question' | 'done' | 'running' | 'error'>;

  // Notifications
  notifications: Notification[];
  dismissNotification: (id: string) => void;
  /** Push a banner into the single slot (replaces the one showing). */
  pushNotification: (n: Notification) => void;

  // Composio MCP reload: kicked off by the Connectors UI after a new
  // toolkit successfully connects. Cycles the Claude process (via the
  // existing setup_mcp_for_site path, which re-queues any in-flight
  // prompt) and then auto-sends a synthetic user prompt asking Claude
  // to report on the new tools. A non-dismissible banner shows the
  // entire time until Claude's response stream completes.
  triggerComposioMcpReload: (toolkitSlug: string, displayName: string) => void;

  // First-party connector MCP refresh (Figma, Stitch, WooCommerce, Google).
  // These are not Composio rows, so triggerComposioMcpReload cannot carry
  // them: their .mcp.json entry is written by the backend's
  // setup_mcp_for_site handler from the stored site credentials, which has
  // not run since the connect. Re-sends that handshake with forceKill so
  // the entry lands AND Claude cycles — without this the agent keeps the
  // tool set it spawned with and only a page reload picks the connector up.
  triggerConnectorMcpRefresh: () => void;

  // Disconnect feedback — mirrors the connect banner (#571). Pass the phase
  // as the user disconnects a connector ('disconnecting' on click, 'done' on
  // success); pass null to clear (e.g. on failure).
  notifyComposioDisconnect: (
    info: { displayName: string; phase: 'disconnecting' | 'done' } | null,
  ) => void;

  // Support ticket unread count
  ticketUnreadCount: number;
  resetTicketUnreadCount: () => void;

  // Tool responses
  sendQuestionAnswer: (toolUseId: string, answers: Record<string, string | string[]>) => void;
  sendRevisionSelection: (toolUseId: string, revisionId: number) => void;
}

const ChatContext = React.createContext<ChatContextValue | null>(null);

function getCreditWarningPercent(credits: CreditsInfo | null, baseline: number | null): number | null {
  if (!credits) return null;
  // Allowance to measure usage against:
  //   1. credits.total  — the backend's real per-period grant (creditsIncluded),
  //      when it sends it. Most accurate; matches the app dashboard.
  //   2. baseline       — otherwise the high-water-mark of the balance, i.e. your
  //      largest recent balance = your last top-up/grant. This measures usage
  //      against your CURRENT credits (e.g. 75% of your 5,000), NOT the lifetime
  //      `used` counter — which on the internal plan never resets and made every
  //      balance read ~99%.
  const allowance = (typeof credits.total === 'number' && credits.total > 0)
    ? credits.total
    : baseline;
  if (allowance == null || allowance <= 0) return null;
  // Cap at 99: near-zero balance rounds to 100%, which reads as "already out"
  // while credits remain (e.g. 1 of 5,000). 100% / zero balance is the modal.
  return Math.min(99, Math.round(((allowance - credits.credits) / allowance) * 100));
}

// Helper: get config from either wposConfig or wpchatNext
function getConfig() {
  return window.wposConfig ?? window.wpchatNext;
}

// ---- Demo Mode ----
// Set to true to show mock data matching Figma designs without any backend connection.
export const DEMO_MODE = false;

const DEMO_MESSAGES: Message[] = DEMO_MODE ? [
  {
    id: 'demo-1',
    role: 'user',
    content: 'Create a testimonial slider with 5-star ratings and fade animations',
    timestamp: Date.now() - 60000,
  },
  {
    id: 'demo-2',
    role: 'assistant',
    content: 'That\'s a fair question. You asked me how I was feeling, and since I don\'t actually experience emotions the way people do, I turned the conversation back to you. My "why" is simple: I\'m designed to keep the exchange flowing and meaningful, so I often pivot toward your side of things to make it more engaging.',
    timestamp: Date.now() - 50000,
    metadata: { stats: { model: 'opus' } },
  },
  {
    id: 'demo-3',
    role: 'user',
    content: 'Now let me give you that',
    timestamp: Date.now() - 40000,
  },
  {
    id: 'demo-4',
    role: 'assistant',
    content: 'I\'m curious\u2014when you ask "why," are you wondering about me specifically, or more broadly about why people ask each other how they\'re feeling?',
    timestamp: Date.now() - 30000,
    metadata: { stats: { model: 'opus' } },
  },
  {
    id: 'demo-5',
    role: 'user',
    content: 'Okay, see the attachment!',
    timestamp: Date.now() - 20000,
  },
] : [];

const DEMO_TODOS: TodoItem[] = DEMO_MODE ? [
  { content: 'Extracting membership site icon from figma', status: 'completed', activeForm: 'Research' },
  { content: 'Replacing membership icon in hero widget mobile', status: 'in_progress', activeForm: 'Research' },
  { content: 'Verify with browser screenshot', status: 'pending', activeForm: 'Research' },
] : [];

// Show the thinking orb after last user message (matches Figma)
const DEMO_IS_PROCESSING = true;

const DEMO_CONVERSATIONS: Conversation[] = DEMO_MODE ? [
  { id: 'c1', title: 'Extracting membership site icon from figma', lastMessage: '', updatedAt: Date.now(), createdAt: Date.now(), isFavorite: false, messageCount: 5 },
  { id: 'c2', title: 'Replacing membership icon in hero widget mobile', lastMessage: '', updatedAt: Date.now(), createdAt: Date.now(), isFavorite: false, messageCount: 3 },
  { id: 'c3', title: 'Verify with browser screenshot', lastMessage: '', updatedAt: Date.now(), createdAt: Date.now(), isFavorite: false, messageCount: 2 },
] : [];

const DEMO_RESPONSES = [
  'That\'s a great question! Let me think about the best approach for implementing that.',
  'I\'ve analyzed the requirements. Here\'s what I suggest we do next — would you like me to proceed?',
  'Sure, I can help with that. Let me walk you through the steps involved.',
  'Interesting! Based on what you\'ve described, there are a few options we could explore.',
  'I understand what you\'re looking for. Let me put together a solution for you.',
];

function DemoChatProvider({ children }: { children: React.ReactNode }) {
  const [model, setModel] = React.useState<ModelChoice>('sonnet');
  const [messages, setMessages] = React.useState<Message[]>(DEMO_MESSAGES);
  const [isProcessing, setIsProcessing] = React.useState(false);
  const [autoAllowTools, setAutoAllowTools] = React.useState(false);
  const [autoPlan, setAutoPlan] = React.useState(false);
  const noop = React.useCallback(() => {}, []);
  const noopAsync = React.useCallback(async () => {}, []);

  const sendMessage = React.useCallback(async (content: string) => {
    if (!content.trim()) return;

    // The user moved on: hide any open rating card.
    clearFeedbackPrompt();

    // Add user message
    const userMsg: Message = {
      id: `demo-${Date.now()}`,
      role: 'user',
      content: content.trim(),
      timestamp: Date.now(),
    };
    setMessages((prev) => [...prev, userMsg]);
    setIsProcessing(true);

    // Simulate assistant response after a short delay
    setTimeout(() => {
      const response = DEMO_RESPONSES[Math.floor(Math.random() * DEMO_RESPONSES.length)];
      const assistantMsg: Message = {
        id: `demo-${Date.now()}`,
        role: 'assistant',
        content: response,
        timestamp: Date.now(),
        metadata: { stats: { model: model === 'opus' ? 'opus' : 'sonnet' } },
      };
      setMessages((prev) => [...prev, assistantMsg]);
      setIsProcessing(false);
    }, 1500);
  }, [model]);

  const startNewChat = React.useCallback(() => {
    setMessages([]);
    setIsProcessing(false);
  }, []);

  const demoValue: ChatContextValue = {
    connectionStatus: 'connected',
    workspaceBlocked: false,
    error: null,
    licenseInvalid: false,
    markLicenseInvalid: noop,
    conversations: DEMO_CONVERSATIONS,
    currentConversation: DEMO_CONVERSATIONS[0],
    isLoadingConversations: false,
    isLoadingMessages: false,
    hasMoreConversations: false,
    selectConversation: noopAsync,
    createConversation: noopAsync,
    deleteConversation: noopAsync,
    searchConversations: noopAsync,
    startNewChat,
    loadMoreConversations: noopAsync,
    updateConversation: noopAsync,
    toggleFavorite: noopAsync,
    messages,
    isStreaming: false,
    isThinking: false,
    thinkingDuration: 0,
    isProcessing,
    // Demo has one conversation on screen and nothing else running, so the
    // scoped signal is just the global one.
    isRunActive: isProcessing,
    isCompacting: false,
    runStopped: false,
    processingStage: null,
    isAutoScanning: false,
    autoScanEligible: false,
    dismissAutoScanning: noop,
    sendMessage,
    abort: noop,
    sendMessageFeedback: noop,
    clearContext: noop,
    compactConversation: noop,
    // Demo mode never has a run in flight, so there is nothing to steer.
    steerRun: noop,
    attachedFiles: [],
    addAttachedFiles: noopAsync,
    attachSkill: noop,
    attachExistingFile: noop,
    removeAttachedFile: noop,
    clearAttachedFiles: noop,
    referencedConversations: [],
    attachConversationRef: noop,
    removeConversationRef: noop,
    pendingPermission: null,
    approvePermission: noop,
    denyPermission: noop,
    model,
    setModel,
    providerChoices: null,
    providerSwitchPending: false,
    providerModelUnavailable: false,
    modelReady: true,
    effort: null,
    effortLevels: [],
    setEffort: noop,
    defaultModel: model,
    setDefaultModel: setModel,
    defaultModelReady: true,
    autoAllowTools,
    setAutoAllowTools,
    allowToolFromNowOn: noop,
    allowAllFromNowOn: noop,
    autoAllowGated: false,
    setAutoAllowGated: noop,
    autoPlan,
    setAutoPlan,
    credits: { credits: 512, plan: 'pro_500' },
    creditsExhaustedNonce: 0,
    agentSupply: null,
    applyCreditsBalance: noop,
    pausedTaskConversationId: null,
    resumeTask: noop,
    carriedTodos: null,
    usage: {
      lastRequest: { inputTokens: 38000, outputTokens: 3800, cacheCreationTokens: 0, cacheReadTokens: 0, totalCostUsd: 0.19, durationMs: 5000, durationApiMs: 4500 },
      sessionTotals: { totalInputTokens: 38000, totalOutputTokens: 3800, totalCost: 0.19 },
      streamingOutputTokens: 0,
      /* Placeholder used only when a consumer renders outside the provider.
         Kept in step with the live tiers (Opus 5 / Sonnet 5 are 1M / 128k) so a
         no-provider render can't show a meter that contradicts a real session —
         the authoritative values arrive on the usage_update WS message, resolved
         server-side by modelRegistry.limitsForId(). */
      contextWindow: 1000000,
      maxOutputTokens: 128000,
      model: 'claude-sonnet-5',
    },
    currentTodos: DEMO_TODOS,
    completedCount: 1,
    totalCount: 3,
    currentAgent: null,
    switchAgent: noop,
    plans: [],
    scrapedPages: [],
    moodboard: null,
    requestLatestMoodboard: noop,
    moodboardOpenNonce: 0,
    mediaGallery: null,
    browserPreview: null,
    sendPreviewAction: noop,
    widgetPreview: null,
    setWidgetPreview: noop,
    pagePreview: null,
    setPagePreview: noop,
    artifactPreview: null,
    previewRevealing: false,
    previewOwnerId: undefined,
    openArtifactPreview: noop,
    closeArtifactPreview: noop,
    openPagePreview: noop,
    openedDocs: [],
    activeDocId: null,
    openDocFile: noop,
    switchDocFile: noop,
    workspaceFilesVersion: 0,
    openedCode: [],
    activeCodeId: null,
    openCodeFile: noop,
    switchCodeFile: noop,
    closeCodeTab: noop,
    setActiveCodeId: noop,
    openedSkills: [],
    activeSkillId: null,
    openSkillTab: noop,
    closeSkillTab: noop,
    closeSkillTabByName: noop,
    setActiveSkillId: noop,
    closeDocFile: noop,
    setActiveDocId: noop,
    mcpStatus: null,
    followUpSuggestions: [],
    isProcessActive: false,
    processingConversationId: null,
    conversationAttention: {},
    notifications: [],
    dismissNotification: noop,
    pushNotification: noop,
    triggerComposioMcpReload: noop,
    triggerConnectorMcpRefresh: noop,
    notifyComposioDisconnect: noop,
    ticketUnreadCount: 0,
    resetTicketUnreadCount: noop,
    sendQuestionAnswer: noop,
    sendRevisionSelection: noop,
  };

  return <ChatContext.Provider value={demoValue}>{children}</ChatContext.Provider>;
}

export function ChatProvider({ children }: { children: React.ReactNode }) {
  if (DEMO_MODE) return <DemoChatProvider>{children}</DemoChatProvider>;

  // ---- Layout (for auto-opening panels from WS events) ----
  const { activeRightPanel, rightPanelCollapsed, rightPanelOpen, setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed, setTasksCollapsed, previewMode, setPreviewMode, externalEmbed, widgetEmbed, setExternalEmbed, setWidgetEmbed, openConversationTab, tabs, activeTabId, updateTabLabel, removeTab } = useLayout();

  // ---- WebSocket ----
  const wsRef = React.useRef<WebSocketService | null>(null);
  const [connectionStatus, setConnectionStatus] = React.useState<ConnectionStatus>('connecting');
  const [error, setError] = React.useState<string | null>(null);
  const [workspaceAdmission, setWorkspaceAdmission] = React.useState<{ message: string; retryable: boolean } | null>(null);
  /* Seed from sessionStorage so a reload after the license broke shows
     LicenseOnboarding IMMEDIATELY — without first flashing the full app /
     "WPOS at your service!" greeting while we wait for the WS round-trip to
     re-deliver `auth_error`. PHP's `needsLicense` can lag (the license-status
     transient is cached up to a day), so the client owns this fast path.
     Cleared the moment auth actually succeeds (credits_info below). */
  const [licenseInvalid, setLicenseInvalid] = React.useState<boolean>(() => {
    try { return sessionStorage.getItem('ewb-license-invalid') === '1'; } catch { return false; }
  });
  /* Whether this page load OPENED on the reconnect screen. The mount effect
     below runs once and reads it once, so it must not follow the state. */
  const licenseInvalidAtMountRef = React.useRef(licenseInvalid);
  /* Sticky "we're restoring a saved conversation" flag for the auto-scan
     effect below — mirrors ChatArea's own pendingRestoreRef (same
     ACTIVE_CONVO_KEY, same reasoning): read once at mount, then cleared the
     first time we know either way (a conversation hydrated, or there was
     never anything to restore). Kept separate from ChatArea's copy since
     this one drives a context-level effect, not render output. */
  const pendingRestoreRef = React.useRef<boolean>(hasPendingConvoRestore());
  /* Guards the auto site-scan effect below against re-firing on every
     dependency recompute within this one mount. Never reset — the real
     one-shot guard is the durable, site-level `siteScanned` flag (see
     hasSiteBeenScanned), which the fire effect persists once the backend
     actually creates a conversation for it, not at fire time.
     so there's nothing to re-arm this ref for. */
  const autoScanFiredRef = React.useRef(false);
  /* Set for the span between firing the auto-scan prompt and the backend's
     `conversation_created` ack for it. The persisted `siteScanned` flag (see
     persistSiteScanned) is written from THAT handler, not from the fire
     effect itself — so a send that never reaches the backend (refused
     because another conversation is still processing, a dropped connection
     before the ack) never spends the site's one-and-only scan for nothing
     (PR #353 review, non-blocking item 1). */
  const autoScanPendingRef = React.useRef(false);
  /* One-shot budget for the auth_error self-heal below. A rejected handshake is
     far more often an EXPIRED connection token (the page-load JWT lives ~15 min,
     a chat tab lives hours) than a revoked license, so the first rejection buys
     a forced token mint + one reconnect instead of the reconnect screen. Reset
     on every successful auth so a tab left open all day can heal repeatedly. */
  const authRetriedRef = React.useRef(false);
  /* One MCP resync per connection. The backend asks this page to make the site
     re-send its key; if the handshake still fails after that, resending the
     same key again would only spin, so the second failure is reported. Reset on
     each successful connect, like the auth retry above — a tab open all day
     should be able to heal more than once. */
  const mcpResyncTriedRef = React.useRef(false);
  // Process-exit notice — rendered as the neutral grey banner (Figma
  // 5291:25199 "notification code grey"), NOT the red error banner. A
  // non-zero Claude exit is recoverable (just resend), so we show a calm
  // grey nudge rather than alarming red. Kept separate from `error` so
  // genuine failures (auth, credits, timeouts) stay red.
  const [processNotice, setProcessNotice] = React.useState<string | null>(null);
  // Set when a turn is refused because the workspace's own AI provider key is
  // missing or was rejected. Shown as a banner that links to AI Providers in
  // the dashboard instead of the generic red error.
  const [providerKeyProblem, setProviderKeyProblem] = React.useState<ProviderProblemCode | null>(null);
  const [agentSupply, setAgentSupply] = React.useState<AgentSupply | null>(null);
  // Tracks whether the disconnect was due to a planned server restart
  // (server sent 'server_shutdown' before closing). Cleared on reconnect.
  const serverRestartingRef = React.useRef(false);

  // ---- Conversations ----
  const convos = useConversations({ autoLoad: true });

  // ---- Messages ----
  const msgs = useMessages();
  /* The current thread, readable from WS handlers. Those are registered once
     per socket, so closing over `msgs.messages` would pin them to whatever the
     list held at connect time. */
  const messagesRef = React.useRef(msgs.messages);
  messagesRef.current = msgs.messages;

  /* Reattach the reloaded view to a turn that is still running (session_resume):
     its text so far, the tools it has run, and — through its TodoWrite call —
     the Tasks panel. Merged into the partial DB row by id instead of appended,
     and idempotent, because it is applied twice whenever the REST load lands
     after the socket frame: that load replaces the whole message list. */
  const pendingResumeRef = React.useRef<{ payload: SessionResumeMessage; at: number } | null>(null);
  /* When the last turn's `result` landed. A session_resume replayed right after
     it is stale and must not restart a run that already finished. */
  const lastResultAtRef = React.useRef(0);
  const noAutoPreviewRef = React.useRef(false);
  const [carriedTodos, setCarriedTodos] = React.useState<TodoItem[] | null>(null);
  const keepCarriedRef = React.useRef(false);
  const sendMessageRef = React.useRef<((content: string) => Promise<void> | void) | null>(null);
  const { setMessages: setMsgs, handleStreamEvent: handleMsgStreamEvent } = msgs;
  const applySessionResume = React.useCallback((resume: SessionResumeMessage, paused = false) => {
    const text = resume.accumulatedText || '';
    const resumedTools = Array.isArray(resume.tools) ? resume.tools : [];
    if (!text && resumedTools.length === 0) return;
    const id = resume.messageId || `resume-${resume.conversationId || 'live'}`;
    setMsgs((prev) => {
      const idx = prev.findIndex((m) => m.id === id);
      const base = idx >= 0 ? prev[idx] : null;
      const tools: ToolUse[] | undefined = resumedTools.length > 0
        ? resumedTools.map((t) => ({
          id: t.id,
          name: t.name,
          displayName: formatToolDisplayName(t.name, t.input || {}),
          input: t.input || {},
          /* A tool still in flight when the run was paused did not finish. */
          status: t.status === 'error' || (paused && (t.status === 'running' || t.status === 'pending')) ? 'error' : 'success',
          result: paused && (t.status === 'running' || t.status === 'pending') ? 'Stopped' : t.result,
          isError: t.status === 'error',
        }))
        : base?.tools;
      const resumed: Message = {
        ...(base || {}),
        id,
        role: 'assistant',
        content: text || base?.content || '',
        tools,
        // Now, so the live stream that follows continues this bubble.
        timestamp: Date.now(),
        isStreaming: !paused,
        // Live again — the Tasks panel ignores restored rows.
        restored: false,
      };
      if (idx < 0) return [...prev, resumed];
      const next = prev.slice();
      next[idx] = resumed;
      return next;
    });
    // Point the stream at this bubble so the next deltas extend it.
    handleMsgStreamEvent({
      type: 'stream_event',
      event: { type: 'message_start', message: { id, role: 'assistant', model: 'unknown' } },
    } as StreamEventMessage);
  }, [setMsgs, handleMsgStreamEvent]);

  // Sync conversation messages into useMessages when selecting a conversation
  const prevConvoIdRef = React.useRef<string | null>(null);
  // Track whether messages were loaded from cache (skip DB sync in that case)
  const loadedFromCacheRef = React.useRef<string | null>(null);

  React.useEffect(() => {
    const convoId = convos.currentConversation?.id ?? null;
    if (convoId !== prevConvoIdRef.current) {
      prevConvoIdRef.current = convoId;

      // Skip if messages were already loaded from cache for this conversation
      if (loadedFromCacheRef.current === convoId) {
        loadedFromCacheRef.current = null;
        return;
      }

      if (convos.currentMessages.length > 0) {
        msgs.setMessages(convos.currentMessages);
      } else if (convoId) {
        msgs.clearMessages();
      }

      // The running turn's session_resume may have landed before this load,
      // which just replaced the list — put it back. Anything else pending
      // belongs to another chat or is stale: drop it.
      const pendingResume = pendingResumeRef.current;
      pendingResumeRef.current = null;
      if (
        pendingResume
        && convoId
        && pendingResume.payload.conversationId === convoId
        && Date.now() - pendingResume.at < RESUME_REAPPLY_WINDOW_MS
      ) {
        applySessionResume(pendingResume.payload);
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [convos.currentConversation?.id, convos.currentMessages]);

  // ---- Sync tab labels with conversation titles (Issue #5) ----
  React.useEffect(() => {
    for (const tab of tabs) {
      if (tab.type === 'conversation' && tab.conversationId) {
        const convo = convos.conversations.find((c) => c.id === tab.conversationId);
        if (convo && convo.title && convo.title !== tab.label) {
          updateTabLabel(tab.id, convo.title);
        }
      }
    }
  }, [convos.conversations, tabs, updateTabLabel]);

  // ---- Clean up when conversation tabs are closed (Issue #6) ----
  const prevTabIdsRef = React.useRef<Set<string>>(new Set(tabs.map((t) => t.id)));
  React.useEffect(() => {
    const currentIds = new Set(tabs.map((t) => t.id));
    // Find tabs that were removed
    for (const prevId of prevTabIdsRef.current) {
      if (!currentIds.has(prevId)) {
        // Tab was removed — we don't have the tab object anymore, but we can
        // clean up by checking if any cached conversation IDs are no longer in any tab
        const openConvoIds = new Set(
          tabs.filter((t) => t.type === 'conversation' && t.conversationId).map((t) => t.conversationId!)
        );
        for (const cachedId of messagesCacheRef.current.keys()) {
          if (!openConvoIds.has(cachedId)) {
            messagesCacheRef.current.delete(cachedId);
          }
        }
      }
    }
    prevTabIdsRef.current = currentIds;
  }, [tabs]);

  // ---- State ----
  const [isProcessing, setIsProcessing] = React.useState(false);
  /* Which conversation the backend is actually running (mirrors
     processingConvoRef for render-time reads). Declared up here, away from the
     other WS state, because isRunActive below has to be scoped by it before the
     todos hook runs. */
  const [processingConversationId, setProcessingConversationId] = React.useState<string | null>(null);

  /** Text of every steer still awaiting its fate, oldest first, kept so each
   *  can be re-sent as an ordinary prompt if the backend turns out not to
   *  understand `steer` (#1290 A).
   *
   *  A FIFO, not a single slot: the backend answers one `error` frame per
   *  unsupported message, so three rapid steers produce three errors. Holding
   *  only the latest meant the first two were overwritten and then dropped —
   *  losing exactly the messages this fallback exists to rescue, in exactly the
   *  three-instruction scenario the feature is demonstrated with. */
  const pendingSteerTextsRef = React.useRef<Array<{ id: string; text: string; files?: UploadedFile[] }>>([]);
  /** Ids of steered messages still waiting on their `steer_ack`, oldest first.
   *  Current backends echo the client message ID, including late receipts.
   *  Older backends use the oldest queued ID as a FIFO compatibility path. */
  const queuedSteerIdsRef = React.useRef<string[]>([]);
  const steerScopesRef = React.useRef(new Map<string, string | null>());

  /** Take steered messages out of their 'queued' state.
   *  `id` undefined settles the backlog when the turn ends. New backends
   *  identify late receipts so an unconfirmed message can still be resolved. */
  const settleSteer = React.useCallback((id?: string, state: 'delivered' | 'unconfirmed' | 'next_turn' | 'not_delivered' = 'delivered', scope = processingConvoRef.current ?? currentConvoIdRef.current) => {
    const ids = id ? [id] : queuedSteerIdsRef.current.filter(q => steerScopesRef.current.get(q) === scope);
    if (ids.length === 0) return;
    const settling = new Set(ids);
    queuedSteerIdsRef.current = queuedSteerIdsRef.current.filter(q => !settling.has(q));
    pendingSteerTextsRef.current = pendingSteerTextsRef.current.filter(p => !settling.has(p.id));
    for (const q of ids) steerScopesRef.current.delete(q);
    const update = (prev: Message[]) => prev.map(m =>
      (settling.has(m.id) || !!m.clientMessageId && settling.has(m.clientMessageId)) && (m.steerState === 'queued' || m.steerState === 'unconfirmed')
        ? { ...m, steerState: state } : m);
    msgs.setMessages(update);
    // Receipts may arrive while another conversation is visible.
    for (const [conversation, messages] of messagesCacheRef.current) messagesCacheRef.current.set(conversation, update(messages));
  }, [msgs.setMessages]);

  const endPendingSteers = React.useCallback((scope = processingConvoRef.current ?? currentConvoIdRef.current) => {
    // Stop/error is not proof that an already-written message was refused.
    // Only locally buffered input is definitely not delivered. Late provider
    // receipts can still settle exact IDs from the unconfirmed state.
    const unsent = wsRef.current?.cancelQueuedSteers?.(scope) || [];
    settleSteer(undefined, 'unconfirmed', scope);
    for (const id of unsent) settleSteer(id, 'not_delivered', scope);
  }, [settleSteer]);

  /* Run-active FOR THE CONVERSATION ON SCREEN — the signal every todo surface
     keys off, exposed on the context so they all read the same one.
     `isProcessing`/`isStreaming` are global and stay true across a conversation
     switch (the run in A genuinely continues), so an unscoped signal let B's
     restored messages through the Tasks panel's restored gate and repainted B's
     finished checklist as "N active". See utils/runScope. */
  const isRunActive = isRunActiveForView({
    isProcessing,
    isStreaming: msgs.isStreaming,
    processingConversationId,
    viewedConversationId: convos.currentConversation?.id ?? null,
  });

  // ---- Todos ----
  /* Pass the live run state so a todo the agent left stuck `in_progress` after
     the run ends is reconciled to `completed` — otherwise `allDone` never turns
     true and the "Task completed" banner + preview reveal never fire (the run
     genuinely finished, the agent just skipped a final TodoWrite). */
  const todos = useTodos(msgs.messages, isRunActive);

  const [isCompacting, setIsCompacting] = React.useState(false);
  // Brief "Context compacted" closing state. The compaction % ramp parks at 99
  // (it never claims a fake 100), so when the backend's `compacting:false` event
  // arrives the banner used to vanish straight from 99% — reading as "stuck then
  // gone". Instead we hold a short success banner (100% + green check) so the
  // finish is visible, then it clears on its own.
  const [compactDone, setCompactDone] = React.useState(false);
  // "Conversation compacted · 455k → 38k tokens" from the backend's
  // compact_result; null → the plain "Context compacted" strip.
  const [compactSummary, setCompactSummary] = React.useState<string | null>(null);
  const compactSummaryRef = React.useRef<string | null>(null);
  compactSummaryRef.current = compactSummary;
  // A failed compaction ends with an error banner, not the green "done" strip.
  const compactFailedRef = React.useRef(false);
  // True from the Compact click until its turn's `result` — that result belongs
  // to the compaction, not to the last assistant reply.
  const compactTurnRef = React.useRef(false);
  const prevCompactingRef = React.useRef(false);
  React.useEffect(() => {
    const was = prevCompactingRef.current;
    prevCompactingRef.current = isCompacting;
    if (was && !isCompacting) {
      if (compactFailedRef.current) { compactFailedRef.current = false; return; }
      // true → false: compaction just finished. Hold the "compacted" banner for
      // a beat, then drop it. Deps are [isCompacting] ONLY — if `compactDone`
      // were a dep, the setCompactDone(true) below would re-run this effect,
      // and React would fire the previous run's cleanup (clearTimeout) on the
      // very timer we just armed, leaving the banner stuck on screen forever.
      setCompactDone(true);
      const t = setTimeout(() => {
        setCompactDone(false);
        setCompactSummary(null);
      }, compactSummaryRef.current ? 5000 : 1400);
      return () => clearTimeout(t);
    }
    if (isCompacting) {
      // (Re)started compacting — clear any lingering "done" banner so the
      // spinner takes over immediately.
      setCompactDone(false);
      setCompactSummary(null);
    }
  }, [isCompacting]);
  // True after a manual stop (abort) so the Tasks panel clears instead of
  // leaving stopped/queued tasks on screen (#736). Reset when a new run starts.
  const [runStopped, setRunStopped] = React.useState(false);
  const [processingStage, setProcessingStage] = React.useState<string | null>(null);
  const [isAutoScanning, setIsAutoScanning] = React.useState(false);
  // Static for the session — see the ChatContextValue docstring on
  // `autoScanEligible` for why ChatArea needs this ahead of the fire effect.
  const autoScanEligible = React.useMemo(
    () => !hasSiteBeenScanned() && !isStagingOrSandboxSite(),
    [],
  );
  // The prompt on screen plus the ones waiting behind it (see permissionQueue.ts).
  // The ref mirrors the state so the websocket handler, which outlives renders,
  // always sees the current prompt.
  const [pendingPermission, setPendingPermissionState] = React.useState<PermissionRequest | null>(null);
  const permissionStateRef = React.useRef<PermissionQueueState>({ current: null, queue: [] });
  const applyPermissionState = React.useCallback((next: PermissionQueueState) => {
    permissionStateRef.current = next;
    setPendingPermissionState(next.current);
  }, []);
  const [model, setModelState] = React.useState<ModelChoice>(() => {
    try {
      const saved = localStorage.getItem('wpchat_model');
      // Haiku sunset: migrate any saved 'haiku' preference to 'sonnet' on read.
      // The backend silently rewrites incoming model='haiku' WS messages too,
      // so we don't need to clear localStorage — but we want the UI to show
      // the right segmented-control selection on first paint.
      if (saved === 'haiku') {
        try { localStorage.setItem('wpchat_model', 'sonnet'); } catch {}
        return 'sonnet';
      }
      // Frontier (Fable 5) sunset 2026-06-13 and Expert 1M ('opus-1m') retirement:
      // migrate any saved 'fable'/'fable-1m'/'opus-1m' preference to the Expert
      // ('opus') tier on read. Backend rewrites incoming WS messages too; this
      // just keeps the UI from highlighting a removed option on first paint.
      if (saved === 'fable' || saved === 'fable-1m' || saved === 'opus-1m') {
        try { localStorage.setItem('wpchat_model', 'opus'); } catch {}
        return 'opus';
      }
      if (saved === 'opus' || saved === 'sonnet') return saved;
    } catch {}
    return 'sonnet';
  });
  const [providerChoices, setProviderChoices] = React.useState<ModelChoice[] | null>(null);
  const [providerSwitchPending, setProviderSwitchPending] = React.useState(false);
  const [providerModelUnavailable, setProviderModelUnavailable] = React.useState(false);
  const providerChoicesRef = React.useRef<ModelChoice[] | null>(null);
  // PostHog kill switches from the backend's model_set frame (fail-open: {} = all on).
  const [providerFlags, setProviderFlags] = React.useState<Record<string, boolean>>({});
  const visibleProviderChoices = React.useMemo(() => applyProviderFlags(providerChoices, providerFlags), [providerChoices, providerFlags]);
  const [effort, setEffortState] = React.useState<EffortLevel | null>(null);
  const [effortLevels, setEffortLevels] = React.useState<EffortLevel[]>([]);
  const effortLevelsRef = React.useRef<EffortLevel[]>([]);
  const effortRef = React.useRef<EffortLevel | null>(null);
  effortRef.current = effort;
  /* null until the backend has said whether it supports per-chat selection.
     Deliberately NOT reset on disconnect: a pick made while reconnecting must
     stay a conversation-scoped selection (queued), never fall back to the
     legacy set_model, which writes the ACCOUNT preference. Only the next
     handshake can downgrade it (backend rolled back). */
  const providerSupportRef = React.useRef<boolean | null>(null);
  const [providerSupport, setProviderSupport] = React.useState<boolean | null>(null);
  const providerRenegotiateRef = React.useRef(false);
  /* Account default on a backend with per-chat selection. Kept apart from
     `model` (the current chat's selection) so neither can overwrite the other. */
  const [serverDefaultModel, setServerDefaultModel] = React.useState<ModelChoice | null>(null);
  const serverDefaultModelRef = React.useRef<ModelChoice | null>(null);
  // A Claude mode picked in the composer, waiting for the server to accept it for
  // the chat; only then does it also become the account default.
  const pickerDefaultPendingRef = React.useRef<'sonnet' | 'opus' | null>(null);

  const [autoPlan, setAutoPlanState] = React.useState<boolean>(readAutoPlan);
  const [autoAllowTools, setAutoAllowToolsState] = React.useState<boolean>(() => {
    try { return localStorage.getItem('wpchat_auto_allow_tools') === 'true'; } catch { return false; }
  });
  // Seed credits from the page config's `creditsBalance` (injected by PHP from
  // the cached license-info) so the credits-exhausted modal can show on load,
  // before — or even without — the WS delivering `credits_info`. When the
  // backend refuses to connect an out-of-credits account the UI otherwise sat
  // stuck on "Connecting…" with no way to learn the balance was zero.
  const [credits, setCredits] = React.useState<CreditsInfo | null>(() => {
    const raw = getConfig()?.creditsBalance;
    if (raw === undefined || raw === null || raw === '') return null;
    const balance = Number(raw);
    if (!Number.isFinite(balance)) return null;
    return { credits: balance, plan: '' };
  });
  /* The live balance, readable from a callback that must not re-subscribe every
     time it moves — the refocus poll below listens on a `[]` effect, and a WS
     credits event re-running that effect would detach and reattach the window
     listeners several times a turn. Mirrored into a ref instead. */
  const creditsRef = React.useRef(credits);
  React.useEffect(() => { creditsRef.current = credits; }, [credits]);
  const [creditsExhaustedNonce, setCreditsExhaustedNonce] = React.useState(0);
  // Set when the backend confirms a resumable task-list snapshot was saved
  // (credits ran out mid-task). Drives the auto-resume-on-topup effect below.
  const [pausedTaskConversationId, setPausedTaskConversationId] = React.useState<string | null>(null);

  // Best-effort credits seed over REST. An out-of-credits account never gets a
  // WS connection (the backend refuses to fully connect a zero-credit account),
  // so `credits_info` / `credits_exhausted` never arrive and `credits` stays at
  // whatever the page seeded — which is `null` whenever the server-side
  // license-info cache is cold (e.g. an existing site after the 5-min transient
  // expired, or a freshly-added site). With credits null the
  // <CreditsExhaustedModal> can never render. Fetch the live balance from the
  // WP REST `/license-info` endpoint on mount so the modal shows even when the
  // socket can't open. Only seeds when we have no balance yet, so a fresher
  // WS-sourced value is never clobbered.
  React.useEffect(() => {
    const config = getConfig();
    const restUrl = config?.restUrl;
    const nonce = config?.nonce;
    if (!restUrl) return;
    let cancelled = false;
    (async () => {
      try {
        const res = await fetch(`${restUrl}/license-info`, {
          headers: nonce ? { 'X-WP-Nonce': nonce } : undefined,
        });
        if (!res.ok) return;
        const data = await res.json();
        const balance = data?.credits?.balance;
        if (cancelled || typeof balance !== 'number' || !Number.isFinite(balance)) return;
        // `total` = the backend's real per-period grant (creditsIncluded) ONLY.
        // We do NOT derive it from balance + used: on the internal plan `used`
        // is a lifetime counter, so balance + used is not a real cap and made
        // every balance read ~99%. When creditsIncluded is absent the warning
        // falls back to the high-water-mark baseline (see getCreditWarningPercent).
        const inc = data?.credits?.creditsIncluded ?? data?.credits?.included;
        const total = (typeof inc === 'number' && Number.isFinite(inc) && inc > 0) ? inc : undefined;
        setCredits((prev) => {
          // Keep a fresher WS-sourced balance, but always backfill `total` (the
          // WS never reports it) so the usage-warning math has a real allowance.
          if (prev && typeof prev.credits === 'number') {
            return total !== undefined ? { ...prev, total } : prev;
          }
          return { credits: balance, plan: data?.plan ?? '', total };
        });
        if (balance <= 0) setCreditsExhaustedNonce((n) => n + 1);
      } catch {
        /* best-effort — WS events remain the primary credits source */
      }
    })();
    return () => { cancelled = true; };
  }, []);

  // Imperatively set the credits balance (e.g. after activating a new license in
  // Settings — the validate response carries the new account's balance). Updates
  // the readout immediately and bumps the exhausted nonce so the modal opens when
  // the new account has no credits, all without a page reload.
  const applyCreditsBalance = React.useCallback((balance: number, plan?: string, _used?: number, included?: number) => {
    if (typeof balance !== 'number' || !Number.isFinite(balance)) return;
    // total = the backend allowance (creditsIncluded) only; the warning's
    // high-water-mark baseline covers the case where it's absent.
    const total = (typeof included === 'number' && Number.isFinite(included) && included > 0)
      ? included
      : undefined;
    setCredits((prev) => ({
      credits: balance,
      plan: plan ?? prev?.plan ?? '',
      total: total ?? prev?.total,
    }));
    if (balance <= 0) setCreditsExhaustedNonce((n) => n + 1);
  }, []);

  // Re-check the balance over REST when the tab regains focus. Buying credits
  // happens on an external site (BUY_CREDITS_URL opens in a new tab) — there's
  // no WS event for "payment completed" while this tab sits in the background,
  // so without this the readout (and the blocking <CreditsExhaustedModal>)
  // stays stale until the user manually reloads.
  React.useEffect(() => {
    const config = getConfig();
    const restUrl = config?.restUrl;
    const nonce = config?.nonce;
    if (!restUrl) return;

    let inFlight = false;
    let lastReadAt = 0;
    const refresh = async () => {
      if (inFlight || document.visibilityState !== 'visible') return;
      // `focus` and `visibilitychange` both fire on a single alt-tab, and people
      // flick between tabs far faster than a balance moves. One read per window,
      // which also keeps the uncached call below off the backend's back.
      if (Date.now() - lastReadAt < REFOCUS_CREDITS_MIN_INTERVAL_MS) return;
      inFlight = true;
      lastReadAt = Date.now();
      // What the socket had before we asked — see the race guard below.
      const before = creditsRef.current?.credits;
      try {
        /* `fresh=1`, OR THIS POLL HANDS BACK CREDITS THAT WERE SPENT.
           /license-info is served from a five-minute transient, so for minutes
           after a turn it still reports the balance from BEFORE the spend.
           This used to apply any figure HIGHER than the live one, on the theory
           that only a top-up can raise a balance — but a pre-spend cache read
           is higher too, so every alt-tab restored the credits the turn had
           just consumed and the readout drifted away from the workspace.
           The param bypasses that transient (and refills it), which is what
           makes the answer authoritative enough to apply in either direction. */
        const res = await fetch(`${restUrl}/license-info?fresh=1`, {
          headers: nonce ? { 'X-WP-Nonce': nonce } : undefined,
        });
        if (!res.ok) return;
        const data = await res.json();
        const balance = data?.credits?.balance;
        if (typeof balance !== 'number' || !Number.isFinite(balance)) return;
        // Only apply a POSITIVE balance here — the whole point of this poll
        // is catching a top-up the WS has no event for. A still-zero read
        // is not new information: applyCreditsBalance(0, ...) bumps
        // creditsExhaustedNonce unconditionally, which would re-open
        // <CreditsExhaustedModal> on every refocus even after the user
        // explicitly dismissed it with nothing having actually changed.
        if (balance <= 0) return;
        // A credits event landed while the request was in flight. The socket is
        // never stale, so it wins — dropping this read rather than applying it
        // is the same rule as above, just for the seconds the fetch was open.
        if (creditsRef.current?.credits !== before) return;
        const inc = data?.credits?.creditsIncluded ?? data?.credits?.included;
        // The socket keeps the balance current, so an authoritative (fresh=1)
        // read BELOW it means the licence/owner changed under us (e.g. the site
        // was transferred) — the old peak belongs to another account. Drop it
        // and the stale allowance so the banner re-measures from this balance.
        const licenseChanged = typeof before === 'number' && balance < before;
        if (licenseChanged) creditBaselineRef.current = null;
        setCredits((prev) => ({
          credits: balance,
          plan: data?.plan ?? prev?.plan ?? '',
          // `total` (the plan allowance) is REST-only — the WS never sends it.
          total: (inc && Number.isFinite(inc) && inc > 0) ? inc : (licenseChanged ? undefined : prev?.total),
        }));
      } catch {
        /* best-effort — next focus/interval tick retries */
      } finally {
        inFlight = false;
      }
    };

    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', refresh);
    return () => {
      window.removeEventListener('focus', refresh);
      document.removeEventListener('visibilitychange', refresh);
    };
    // setCredits is a stable state setter and creditsRef is a ref; this effect
    // deliberately does not call applyCreditsBalance (see the zero guard above).
  }, []);

  // In-memory high-water-mark of the credits balance (NOT persisted). Used as the
  // credit-usage warning's allowance when the backend doesn't send creditsIncluded:
  // the largest balance seen this session ≈ your grant, so "% used" measures
  // against your CURRENT credits (e.g. 75% of your 5,000), not the lifetime
  // `used` counter. Updated live from the WS credits_deducted/_reconciled events
  // (which keep `credits.credits` fresh) in the notifications effect below.
  const creditBaselineRef = React.useRef<number | null>(null);

  const [usage, setUsage] = React.useState<UsageData | null>(null);
  // Last context window any turn reported. A brand-new chat has no usage yet, so its
  // first streaming update borrows this instead of waiting for the task to end.
  const lastContextWindowRef = React.useRef<{ contextWindow: number; maxOutputTokens: number; model: string } | null>(null);
  // The context-usage bar lives only in `usage` state, which is populated by the
  // `usage_update` WS message at the END of a turn. A page refresh wipes that
  // state, so the bar blanks to "0%" until the next message — even though the
  // backend resumes the same warm process with the real context intact. Cache
  // the last usage per conversation so we can reseed the bar the moment that
  // conversation becomes active again (refresh, reload, or tab switch).
  const usageStorageKey = (convoId: string) => `wpchat_usage_${convoId}`;
  const [currentAgent, setCurrentAgent] = React.useState<Agent | null>(null);
  const currentAgentRef = React.useRef<Agent | null>(null);
  currentAgentRef.current = currentAgent;
  // New Chat while another chat is mid-run: park that socket (its run keeps going)
  // and open a fresh one so the new chat gets its own session and agent.
  const [wsEpoch, setWsEpoch] = React.useState(0);
  const parkSocketRef = React.useRef(false);
  const parkedConvoRef = React.useRef<string | null>(null);
  // Set while a running chat is parked: its "run ended" is not a completion, so
  // no Task-completed banner and no auto-opened preview on the chat we move to.
  const suppressRunEndRef = React.useRef(false);
  const takeParkedRef = React.useRef<string | null>(null);
  const openConversationFromNotificationRef = React.useRef<((id: string) => void) | null>(null);
  // Each chat keeps its own preview: stashed when you leave it, restored when you return.
  type ChatPreview = {
    bp: BrowserPreviewState | null; url: string | null; mode: typeof previewMode;
    page: PagePreviewState | null; widget: WidgetPreviewState | null;
    artifact: typeof artifactPreview; external: typeof externalEmbed; embed: typeof widgetEmbed;
    pendingPage: PagePreviewState | null; pendingView: typeof pendingCompletionPreviewRef.current;
    panelOpen: boolean; panel: typeof activeRightPanel; collapsed: boolean;
  };
  const previewStashRef = React.useRef(new Map<string, ChatPreview>());
  const backgroundPreviewMessagesRef = React.useRef(new Map<string, Message[]>());
  // undefined means initial restore; null is an explicitly fresh chat.
  const socketConversationRef = React.useRef<string | null | undefined>(undefined);
  const conversationSelectionRef = React.useRef(0);
  const preservePendingPreviewRef = React.useRef(false);
  const previewOwnerRef = React.useRef<string | null>(null);
  /* The sidebar's per-chat flags (hand / done / failed) survive a page refresh:
     a chat that is still waiting on the user must not lose its hand just because
     the page reloaded. 'running' is never kept — nothing is running after a reload. */
  const [conversationAttention, setConversationAttention] = React.useState<Record<string, 'question' | 'done' | 'running' | 'error'>>(() => {
    try {
      const raw = JSON.parse(localStorage.getItem('wpos:chat-attention') || '{}') as Record<string, string>;
      const out: Record<string, 'question' | 'done' | 'error'> = {};
      for (const [id, kind] of Object.entries(raw)) if (kind === 'question' || kind === 'done' || kind === 'error') out[id] = kind;
      return out;
    } catch { return {}; }
  });
  React.useEffect(() => {
    try {
      const keep = Object.fromEntries(Object.entries(conversationAttention).filter(([, k]) => k !== 'running'));
      localStorage.setItem('wpos:chat-attention', JSON.stringify(keep));
    } catch { /* storage unavailable: flags just won't survive a reload */ }
  }, [conversationAttention]);
  // Safety net: a "working" marker with no live socket behind it is stale.
  React.useEffect(() => {
    const timer = window.setInterval(() => {
      setConversationAttention((prev) => {
        const stale = Object.keys(prev).filter((id) => prev[id] === 'running' && !hasParkedWebSocket(id) && id !== processingConvoRef.current);
        if (!stale.length) return prev;
        const next = { ...prev };
        stale.forEach((id) => delete next[id]);
        return next;
      });
    }, 4000);
    return () => window.clearInterval(timer);
  }, []);
  const markAttention = React.useCallback((id: string, kind: 'question' | 'done' | 'error') => {
    if (!id) return;
    if (kind === 'error') showBrowserTabStatus('error');
    // Finished in the background: the saved copy is stale, reopening must load the result.
    messagesCacheRef.current.delete(id);
    if (id === currentConvoIdRef.current) {
      // Already looking at it: no toast/chime, but the sidebar still shows the
      // ? / tick so the open chat sorts and reads like any other.
      setConversationAttention((prev) => nextAttention(prev, id, kind));
      return;
    }
    // Tab in the background: a parked chat finishing deserves the same OS toast a
    // foreground run gets (the toast opens that chat).
    if (document.hidden && kind === 'done') notifyWorkComplete(null, id, (cid) => openConversationFromNotificationRef.current?.(cid));
    else {
      playChime();
      // Waiting on the user in a background tab: the hand, not a completion tick.
      if (document.hidden && kind === 'question') showBrowserTabStatus('question');
    }
    setConversationAttention((prev) => nextAttention(prev, id, kind));
  }, []);
  const pendingAgentRef = React.useRef<string | null>(null);
  /* The composer's pending attachments, kept PER CONVERSATION. They used to be one shared list, so a skill, image or file
     attached in one chat showed up in whichever chat was open next and was sent with ITS message. Now each conversation
     has its own tray (`files`: skills, images, files, audio, fonts; `refs`: chats dragged in from the sidebar), the
     composer shows the open chat's tray, and sending clears only the tray it consumed. A new chat (no id yet) has its own
     tray under NEW_CHAT_KEY: "New task" starts it empty, and it moves to the chat's id when the chat is created.
     `attachedFiles` / `referencedConversations` are the OPEN chat's tray, so every reader and writer below keeps working. */
  const [composerTrays, setComposerTrays] = React.useState<Record<string, ComposerTray>>({});
  const composerKey = convos.currentConversation?.id ?? NEW_CHAT_KEY;
  const composerKeyRef = React.useRef(composerKey);
  composerKeyRef.current = composerKey;
  const attachedFiles = composerTrays[composerKey]?.files ?? EMPTY_FILES;
  const referencedConversations = composerTrays[composerKey]?.refs ?? EMPTY_REFS;
  const updateTray = React.useCallback((key: string, patch: (tray: ComposerTray) => ComposerTray) => {
    setComposerTrays((prev) => {
      const current = prev[key] ?? EMPTY_TRAY;
      const next = patch(current);
      if (next === current) return prev;
      if (next.files.length === 0 && next.refs.length === 0) {
        if (!(key in prev)) return prev;
        const { [key]: _gone, ...rest } = prev;
        return rest;
      }
      return { ...prev, [key]: next };
    });
  }, []);
  /* The `…For` setters write to a NAMED chat's tray: an upload that finishes after the user has moved to another chat must
     land in the chat it was started from, not in whichever one is open by then. */
  const setFilesFor = React.useCallback((key: string, update: UploadedFile[] | ((prev: UploadedFile[]) => UploadedFile[])) => {
    updateTray(key, (tray) => {
      const files = typeof update === 'function' ? update(tray.files) : update;
      return files === tray.files ? tray : { ...tray, files };
    });
  }, [updateTray]);
  const setRefsFor = React.useCallback((key: string, update: ConversationRef[] | ((prev: ConversationRef[]) => ConversationRef[])) => {
    updateTray(key, (tray) => {
      const refs = typeof update === 'function' ? update(tray.refs) : update;
      return refs === tray.refs ? tray : { ...tray, refs };
    });
  }, [updateTray]);
  const setAttachedFiles = React.useCallback(
    (update: UploadedFile[] | ((prev: UploadedFile[]) => UploadedFile[])) => setFilesFor(composerKeyRef.current, update),
    [setFilesFor],
  );
  const setReferencedConversations = React.useCallback(
    (update: ConversationRef[] | ((prev: ConversationRef[]) => ConversationRef[])) => setRefsFor(composerKeyRef.current, update),
    [setRefsFor],
  );
  // Chats dragged from the sidebar into the composer (see attachConversationRef).
  const referencedConversationsRef = React.useRef<ConversationRef[]>([]);
  referencedConversationsRef.current = referencedConversations;
  const [plans, setPlans] = React.useState<Plan[]>([]);
  const [scrapedPages, setScrapedPages] = React.useState<ScrapedPage[]>([]);
  const [moodboard, setMoodboard] = React.useState<Moodboard | null>(null);
  const moodboardRef = React.useRef<Moodboard | null>(null);
  moodboardRef.current = moodboard;
  /* When our own get_moodboards went out (0 = none in flight), so only its
     reply loads a board — and only into an empty panel. Cleared on disconnect;
     a reply lost some other way stops blocking new requests after 10 s. */
  const moodboardListPendingRef = React.useRef(0);
  /* Set once something (the Branding kit) has asked for the saved board, so
     the server's 'connected' ack can send the request: the backend rejects
     anything sent between socket open and that ack. */
  const moodboardWantedRef = React.useRef(false);
  const serverReadyRef = React.useRef(false);
  const [moodboardOpenNonce, setMoodboardOpenNonce] = React.useState(0);
  const sendGetMoodboards = React.useCallback(() => {
    if (!moodboardWantedRef.current || moodboardRef.current || !serverReadyRef.current) return;
    if (Date.now() - moodboardListPendingRef.current < 10_000) return;
    moodboardListPendingRef.current = wsRef.current?.send({ type: 'get_moodboards' } as any) ? Date.now() : 0;
  }, []);
  const [mediaGallery, setMediaGallery] = React.useState<MediaGallery | null>(null);
  const [browserPreview, setBrowserPreview] = React.useState<BrowserPreviewState | null>(null);
  const [widgetPreview, setWidgetPreview] = React.useState<WidgetPreviewState | null>(null);
  type PagePreviewState = { url: string; pageId?: number; title?: string; reloadKey?: number; component?: { id: string; title?: string } | null };
  const [pagePreview, setPagePreview] = React.useState<PagePreviewState | null>(null);
  const [artifactPreview, setArtifactPreview] = React.useState<{ path: string; name?: string; mimeType?: string; reloadKey?: number } | null>(null);
  /* ISS-1189 — "Cooking preview" is now a REVEAL, not a build-long curtain.
     While the agent works, the preview panel is left completely alone: the page
     the user has open keeps rendering, no loader, no agent-working state. Only
     once the run finishes do we flip this on for REVEAL_MS, swap in whatever
     page the run produced underneath it, and then show the finished result. */
  const [previewRevealing, setPreviewRevealing] = React.useState(false);
  const [previewOwnerId, setPreviewOwnerId] = React.useState<string | null | undefined>(undefined);
  const revealTimerRef = React.useRef<number | null>(null);
  React.useEffect(() => () => {
    if (revealTimerRef.current) window.clearTimeout(revealTimerRef.current);
  }, []);
  const [mcpStatus, setMcpStatus] = React.useState<McpStatus | null>(null);
  const [isProcessActive, setIsProcessActive] = React.useState(false);
  // (processingConversationId lives with isProcessing up in "---- State ----" —
  // isRunActive needs it before the todos hook.)
  const [followUpSuggestions, setFollowUpSuggestions] = React.useState<string[]>([]);

  // Track whether first message has been sent (for MCP setup)
  const hasSentFirstMessageRef = React.useRef(false);

  // Dedup ref for browser preview URL — prevents re-renders when same URL arrives
  const browserPreviewUrlRef = React.useRef<string | null>(null);

  /* Dedup ref for MCP-UI widget tool_results — WS reconnects (e.g. from a
   * backend redeploy) replay history, the same display_form result re-fires,
   * setWidgetEmbed gets a fresh Date.now() openedAt, the panel's useEffect
   * tears down + rebuilds the iframe → visible flicker. Skip if same toolId. */
  const lastWidgetToolIdRef = React.useRef<string | null>(null);

  /* Live model tier, read inside the `model_set` handler closure — that handler
     is registered once per connection, so a captured `model` would answer the
     connect handshake with whatever was selected when the socket opened. */
  const modelRef = React.useRef(model);
  modelRef.current = model;

  /* Did a HUMAN pick this tier, or is it just the initializer's fallback?
     `model` cannot answer that: with nothing saved it reads 'sonnet', which is
     indistinguishable from a user who chose Balanced. The distinction decides
     whether we are allowed to assert on the connect handshake — asserting an
     initializer default would write it to accounts.model_preference, making a
     choice nobody made durable, account-wide, and (since the stored tier
     outranks the agent floor) permanent from the first browser that connects. */
  const hasChosenModelRef = React.useRef<boolean>((() => {
    try { return toTier(localStorage.getItem('wpchat_model') || undefined) !== null; } catch { return false; }
  })());

  /* Set while a set_model is in flight that the USER asked for. The
     `persisted: false` banner is only honest about a switch someone made; on a
     handshake reply it would announce a change that never happened, on every
     connect. */
  const userSetModelPendingRef = React.useRef(false);
  const savedClaudeModelRef = React.useRef<ModelChoice>(model);

  // Refs for preview state — accessed in tool_result handler closures
  const activeRightPanelRef = React.useRef(activeRightPanel);
  activeRightPanelRef.current = activeRightPanel;
  const pagePreviewRef = React.useRef(pagePreview);
  pagePreviewRef.current = pagePreview;
  const widgetPreviewRef = React.useRef(widgetPreview);
  widgetPreviewRef.current = widgetPreview;
  const artifactPreviewRef = React.useRef(artifactPreview);
  artifactPreviewRef.current = artifactPreview;
  // Live collapsed-state of the right panel, read inside the tool_result
  // closure. When the panel is collapsed the user can't be "reading" anything
  // in it, so a pushed page/widget/post preview should ALWAYS open + expand it
  // (the suppression rules below only exist to avoid yanking the user out of a
  // VISIBLE doc — they must not keep a collapsed panel shut).
  const rightPanelCollapsedRef = React.useRef(rightPanelCollapsed);
  rightPanelCollapsedRef.current = rightPanelCollapsed;
  const rightPanelOpenRef = React.useRef(rightPanelOpen);
  rightPanelOpenRef.current = rightPanelOpen;
  /* #475 — keep the right panel quiet while a task runs. Every agent-driven
     auto-open below (page/widget/embed preview, Tasks view, file-artifact
     preview, moodboard/media) fires on tool/preview WS events, which only
     arrive while a run is in flight. Gating them on this ref stops the panel
     churning mid-run; the preview STATE still updates in the background so the
     result is ready to show the instant the run finishes. */
  const isProcessingRef = React.useRef(false);
  isProcessingRef.current = isProcessing;
  const isRunningRef = React.useRef(false);
  isRunningRef.current = isProcessing || msgs.isStreaming;
  /* The single auto-open we DO keep: on completion, surface the Preview the run
     produced — and ONLY that (no Tasks expand, no other tabs). Each
     preview-producing handler records its view here; the run-completion effect
     consumes it; a new run clears it so a trivial follow-up never re-pops a
     stale page/widget. */
  const pendingCompletionPreviewRef = React.useRef<
    'page-preview' | 'widget-preview' | 'widget-embed' | 'external-embed' | null
  >(null);
  // Suppress preview/widget/embed auto-opens when the user is on a view they
  // deliberately chose and shouldn't be yanked away from. Covers:
  //   - reading a .md artifact (prose, not iterating UI)
  //   - the New-tab launcher (user just opened it; tab-click was bouncing
  //     back to preview as soon as a page_updated event fired)
  //   - an active doc tab (DocViewerPanel) — same yank problem as markdown
  // Code artifacts (.js/.css/etc.) intentionally aren't protected; that's
  // intermediate work, fine for widget/page to take focus.
  // Assigned each render right after `activeDocId` is declared (see below).
  const activeDocIdRef = React.useRef<string | null>(null);
  const shouldSuppressAutoOpen = React.useCallback(() => {
    if (activeRightPanelRef.current === 'new-tab') return true;
    if (activeDocIdRef.current) return true;
    if (activeRightPanelRef.current === 'artifact-preview') {
      const a = artifactPreviewRef.current;
      if (a && classifyArtifact(a.path, a.mimeType).kind === 'markdown') return true;
    }
    return false;
  }, []);

  /* Surface a produced Preview, OR defer it to completion during a run.
     While a task runs (isRunningRef) we DON'T open the preview iframe yet —
     a freshly-created page/widget is still an empty shell at this point
     (content + widgets get added by later tools in the same run), so opening
     it now would flash an empty white page. We only remember the produced
     view; the run-completion effect opens it once the build is actually done
     (Atif: "jab tak page/widget na bne tab tak open na karna — jab ban jaye
     tab dikhao"). The Tasks panel + right-panel expand still open immediately
     on TodoWrite below, so the user sees the build progressing (Cooking
     preview + tasks) while the page is being assembled. Outside a run (e.g. a
     reconnect replay) the caller's `allowNow` rules open it directly. */
  const surfaceOrDeferPreview = React.useCallback(
    (
      view: 'page-preview' | 'widget-preview' | 'widget-embed' | 'external-embed',
      allowNow: boolean,
    ) => {
      /* Auto-routing has to respect the switch too.
         Every view this opens is a Preview surface, so on a site with Preview
         withheld this would throw the client onto the unavailable screen every
         time the agent produced anything — and it fires without a click, so
         they could not even avoid it. Nothing is deferred either: a queued
         target would just spring the same trap on completion. */
      if (!isPanelAvailable('preview')) {
        return;
      }
      /* A reloaded chat that re-attached to a running turn never pops the
         preview open by itself; it is back to normal on the user's next send. */
      if (noAutoPreviewRef.current) return;

      if (isRunningRef.current) {
        // A page is the top-level deliverable; once this run has produced one,
        // a later widget/embed mutation (a component of that page) must not
        // downgrade what we show on completion — keep the page as the target.
        if (pendingCompletionPreviewRef.current === 'page-preview' && view !== 'page-preview') {
          return;
        }
        pendingCompletionPreviewRef.current = view;
        return;
      }
      if (allowNow) {
        setActiveRightPanel(view);
        setRightPanelOpen(true);
        setRightPanelCollapsed(false);
      }
    },
    [setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed],
  );

  /* ISS-1189 — the page a run produces is PARKED here while the run is in
     flight instead of being pushed into the live iframe. Pointing the iframe at
     a freshly-created (still empty) page mid-run is exactly the "disturbed
     preview" Atif reported: the user is reading/looking at their page and it
     gets yanked to a half-built shell, or reloads under them on every widget
     edit. The run-completion effect applies the parked value under the 5s
     "Cooking preview" reveal, so the switch happens once — on a finished page.
     Outside a run (dropdown pick, reconnect replay) it applies immediately. */
  const pendingPagePreviewRef = React.useRef<PagePreviewState | null>(null);
  const applyOrDeferPagePreview = React.useCallback((next: PagePreviewState) => {
    if (isRunningRef.current) {
      pendingPagePreviewRef.current = next;
      return;
    }
    setPagePreview(next);
  }, []);
  /* The page state a mid-run handler should derive its next value FROM —
     the parked page when there is one, otherwise what's on screen. */
  const latestPagePreview = React.useCallback(
    () => pendingPagePreviewRef.current ?? pagePreviewRef.current,
    [],
  );
  const stashPreview = React.useCallback((id: string) => {
    const liveUrl = getPreviewLiveUrl(id);
    previewStashRef.current.set(id, {
      bp: browserPreview, url: browserPreviewUrlRef.current, mode: previewMode,
      page: liveUrl && pagePreview && liveUrl !== pagePreview.url ? { url: liveUrl } : pagePreview,
      widget: widgetPreview, artifact: artifactPreview, external: externalEmbed, embed: widgetEmbed,
      pendingPage: pendingPagePreviewRef.current, pendingView: pendingCompletionPreviewRef.current,
      panelOpen: rightPanelOpen, panel: activeRightPanel, collapsed: rightPanelCollapsed,
    });
  }, [browserPreview, previewMode, pagePreview, widgetPreview, artifactPreview, externalEmbed, widgetEmbed, rightPanelOpen, activeRightPanel, rightPanelCollapsed]);
  const restorePreview = React.useCallback((id: string | null) => {
    previewOwnerRef.current = id;
    setPreviewOwnerId(id);
    const saved = id ? previewStashRef.current.get(id) : undefined;
    if (revealTimerRef.current) window.clearTimeout(revealTimerRef.current);
    revealTimerRef.current = null;
    setPreviewRevealing(false);
    setActiveDocId(null);
    setActiveCodeId(null);
    setActiveSkillId(null);
    pendingPagePreviewRef.current = saved?.pendingPage ?? null;
    pendingCompletionPreviewRef.current = saved?.pendingView ?? null;
    preservePendingPreviewRef.current = !!(saved?.pendingPage || saved?.pendingView);
    pagePreviewRef.current = saved?.page ?? null;
    widgetPreviewRef.current = saved?.widget ?? null;
    artifactPreviewRef.current = saved?.artifact ?? null;
    browserPreviewUrlRef.current = saved?.url ?? null;
    lastWidgetToolIdRef.current = null;
    setBrowserPreview(saved?.bp ?? null);
    setPagePreview(saved?.page ?? null);
    setWidgetPreview(saved?.widget ?? null);
    setArtifactPreview(saved?.artifact ?? null);
    setExternalEmbed(saved?.external ?? null);
    setWidgetEmbed(saved?.embed ?? null);
    setPreviewMode(saved?.mode ?? null);
    setActiveRightPanel(saved?.panel ?? 'activity');
    setRightPanelOpen(saved?.panelOpen ?? false);
    /* A chat with no saved state (new chat, or one not visited yet) starts with
       the right panel closed; a visited chat gets back exactly what it had. */
    setRightPanelCollapsed(saved?.collapsed ?? true);
  }, [setExternalEmbed, setWidgetEmbed, setPreviewMode, setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed]);

  // REST restores (including a page reload) must recover this chat's deliverable.
  React.useEffect(() => {
    const id = convos.currentConversation?.id;
    if (id && !previewOwnerRef.current) { previewOwnerRef.current = id; setPreviewOwnerId(id); }
    if (!id || previewOwnerRef.current !== id || pagePreview || widgetPreview || convos.isLoadingMessages) return;
    const target = conversationPreviewTarget(convos.currentMessages, getConfig()?.siteUrl || '');
    if (!target) return;
    if (target.kind === 'page') setPagePreview(target.page);
    else setWidgetPreview(target.widget);
    setActiveRightPanel(target.kind === 'page' ? 'page-preview' : 'widget-preview');
    setRightPanelOpen(true);
  }, [convos.currentConversation?.id, convos.currentMessages, convos.isLoadingMessages, pagePreview, widgetPreview, setActiveRightPanel, setRightPanelOpen]);
  /* The open preview is following this edit LIVE (useVisualEditFollower in
     PagePreviewPanel): it outlines the section being changed and swaps just
     that section when it lands. Parking a reload for the same edit would
     reload the page a second time, under the reader, at completion — the
     disturbance the follower exists to avoid. Only when the page being
     edited is the one on screen; any other page keeps the park-and-reveal. */
  const followerOwnsEdit = React.useCallback(
    (toolName: string, input: Record<string, unknown> | undefined, url?: string) => {
      if (!getFollowEditsEnabled()) return false;
      if (activeRightPanelRef.current !== 'page-preview' || rightPanelCollapsedRef.current) return false;
      const shown = pagePreviewRef.current;
      if (!shown || pendingPagePreviewRef.current) return false;
      if (url && url !== shown.url) return false;
      return isVisualTool(toolName, input);
    },
    [],
  );

  const [autoAllowGated, setAutoAllowGatedState] = React.useState<boolean>(() => {
    try { return localStorage.getItem('wpchat_auto_allow_gated') === 'true'; } catch { return false; }
  });
  const autoAllowGatedRef = React.useRef(autoAllowGated);
  autoAllowGatedRef.current = autoAllowGated;
  const setAutoAllowGated = React.useCallback((v: boolean) => {
    setAutoAllowGatedState(v);
    try { localStorage.setItem('wpchat_auto_allow_gated', v ? 'true' : 'false'); } catch {}
  }, []);

  // Ref for auto-allow tools — accessible inside WS handler closure
  const autoAllowRef = React.useRef(autoAllowTools);
  autoAllowRef.current = autoAllowTools;

  // Processing timeout — safety net for when backend silently fails
  const processingTimeoutRef = React.useRef<ReturnType<typeof setTimeout> | null>(null);
  /* C2: late-bound ref to the WS-setup effect's resetProcessingTimeout(). It
   * owns the only correct watchdog condition (activeToolIds.size > 0 OR an
   * in-progress TODO). sendMessage used to hand-roll its own setTimeout that
   * checked TODOs only — so a long silent tool call (with no in-progress TODO)
   * tripped a false "Response timed out". sendMessage now arms the timer
   * through this ref so both paths share the exact same logic. */
  const resetProcessingTimeoutRef = React.useRef<(() => void) | null>(null);
  /* Whether the agent currently has an in-progress TODO task. The processing
   * watchdog treats this as live activity (like an in-flight tool) so it
   * doesn't fire "Response timed out" during long silent stretches while a task
   * is genuinely still running — e.g. the agent waiting on a cold Cloudflare
   * tunnel between tool calls (#570). Kept in a ref so the timer closure reads
   * the latest value without re-arming on every message. */
  const hasActiveTodosRef = React.useRef(false);
  React.useEffect(() => {
    // Latest TodoWrite snapshot wins — scan messages from the end and stop at
    // the first TodoWrite found; the agent is "working" if any of its todos is
    // still in_progress.
    let active = false;
    const list = msgs.messages;
    outer: for (let i = list.length - 1; i >= 0; i--) {
      const m = list[i];
      if (m.role !== 'assistant' || !m.tools) continue;
      for (const t of m.tools) {
        const todos = (t.input as { todos?: Array<{ status?: string }> } | undefined)?.todos;
        if (t.name === 'TodoWrite' && Array.isArray(todos)) {
          active = todos.some((td) => td.status === 'in_progress');
          break outer;
        }
      }
    }
    hasActiveTodosRef.current = active;
  }, [msgs.messages]);
  /* Marks that the most-recent error displayed is the spurious 120s
   * "Response timed out" banner — i.e. a timer fire that turned out to
   * be wrong because the backend was just quietly thinking between
   * tool batches. When this is true, any new stream/tool activity
   * clears the banner automatically (see resetProcessingTimeout) so
   * the user doesn't see a stale "timed out" warning while the
   * assistant is visibly still working. Other error sources
   * (MCP/auth/exit-code) never flip this on, so their banners stay
   * put until the user dismisses them. */
  const timeoutErrorActiveRef = React.useRef<boolean>(false);

  // Per-conversation message cache — preserves messages when switching tabs
  const messagesCacheRef = React.useRef<Map<string, Message[]>>(new Map());
  // Which conversation is currently being processed by the backend
  const processingConvoRef = React.useRef<string | null>(null);
  // Current conversation ID ref — accessible inside WS handler closures
  const currentConvoIdRef = React.useRef<string | null>(null);
  /* Filled in below, once selectConversation exists. The notification sites
     are declared long before it (one at module scope), and a click lands
     much later still, so they reach it through this. */
  const selectConversationRef = React.useRef<(id: string) => Promise<void>>(async () => {});
  /* Where a click on an OS notification lands: the same selection the
     sidebar runs, so the switch caches the outgoing chat, restores a run
     still streaming, and re-points the socket exactly as a click there
     would. Nothing to do if that conversation is already on screen, beyond
     the focus the notification itself already asked for. */
  const openConversationFromNotification = React.useCallback((id: string) => {
    if (id === currentConvoIdRef.current) return;
    selectConversationRef.current(id).catch(() => { /* surfaced by the error state */ });
  }, []);
  openConversationFromNotificationRef.current = openConversationFromNotification;
  currentConvoIdRef.current = convos.currentConversation?.id ?? null;

  // Reseed the context-usage bar whenever the active conversation changes.
  // Runs only on id change (not on every usage_update), so it seeds the last
  // cached value on mount/refresh/switch and the live usage_update — which
  // arrives later in the turn and doesn't change the id — safely overwrites it.
  // No cache for this conversation (or a brand-new chat) → clear to null.
  const activeConvoId = convos.currentConversation?.id ?? null;
  React.useEffect(() => {
    if (!activeConvoId) { setUsage(null); return; }
    try {
      const raw = localStorage.getItem(usageStorageKey(activeConvoId));
      setUsage(raw ? (JSON.parse(raw) as UsageData) : null);
    } catch {
      setUsage(null);
    }
  }, [activeConvoId]);

  // Layout refs — accessible inside WS handler closures
  const activeTabIdRef = React.useRef(activeTabId);
  activeTabIdRef.current = activeTabId;
  const tabsRef = React.useRef(tabs);
  tabsRef.current = tabs;
  const openConversationTabRef = React.useRef(openConversationTab);
  openConversationTabRef.current = openConversationTab;
  const updateTabLabelRef = React.useRef(updateTabLabel);
  updateTabLabelRef.current = updateTabLabel;
  const removeTabRef = React.useRef(removeTab);
  removeTabRef.current = removeTab;
  const selectConversationWithoutLoadRef = React.useRef(convos.selectConversationWithoutLoad);
  selectConversationWithoutLoadRef.current = convos.selectConversationWithoutLoad;

  // ---- Notifications ----
  const [notifications, setNotifications] = React.useState<Notification[]>([]);
  const [ticketUnreadCount, setTicketUnreadCount] = React.useState(0);

  // ---- Composio MCP reload state ----
  // The plugin fires composio_reload_request after a successful Composio
  // toolkit OAuth. Backend waits for Claude idle, rewrites .mcp.json,
  // cycles Claude (with intentional:true so no crash error surfaces),
  // and replies with composio_reload_ready. The banner stays up the
  // whole time and auto-dismisses a few seconds after the ready signal.
  type ComposioReloadPhase = 'preparing' | 'ready';
  const [pendingMcpReload, setPendingMcpReload] = React.useState<
    { slug: string; displayName: string; phase: ComposioReloadPhase; startedAt: number } | null
  >(null);
  // Disconnect feedback banner (#571) — the connect flow already surfaces a
  // "Connecting…/connected" banner via pendingMcpReload, but disconnecting a
  // connector gave the user no confirmation at all. This mirrors it.
  const [composioDisconnect, setComposioDisconnect] = React.useState<
    { displayName: string; phase: 'disconnecting' | 'done' } | null
  >(null);
  const notifyComposioDisconnect = React.useCallback(
    (info: { displayName: string; phase: 'disconnecting' | 'done' } | null) =>
      setComposioDisconnect(info),
    [],
  );
  const resetTicketUnreadCount = React.useCallback(() => setTicketUnreadCount(0), []);
  const dismissedIdsRef = React.useRef<Set<string>>(new Set());
  // Timer handle for the single-slot banner's auto-dismiss (upload notices,
  // see pushNotification). Kept in a ref so a replacing banner cancels the
  // prior timer before arming its own — otherwise a stale timer could clear
  // the banner that replaced it.
  const autoDismissTimerRef = React.useRef<number | null>(null);
  const prevTodosRef = React.useRef<{ completed: number; total: number }>({ completed: 0, total: 0 });
  // First run of the task-completion-transition effect is a baseline sync,
  // not a transition — without this, reloading a conversation whose history
  // already has a fully-completed todos list starts prevTodosRef at {0,0},
  // which looks exactly like "just finished" and re-fires the "Task
  // completed" banner (and desktop notification) on every reload.
  const todosBaselineSyncedRef = React.useRef(false);
  /* The run's single terminal outcome — completed / partial / failed, plus the
     short specific copy ("Page “Home” updated", "2 of 3 steps completed — …").
     Replaces the old boolean `taskCompletedFlag`: a run can now finish in three
     ways, and the banner must never read green when an MCP call actually
     failed (that silent-success case is what this whole path exists to kill). */
  const [taskOutcome, setTaskOutcome] = React.useState<RunOutcome | null>(null);
  /* When all todos reach 'completed' WHILE the assistant is still
     streaming (typical pattern: TodoWrite flips the last item to
     completed before the final summary text streams in), we don't
     want to show the green "Task completed" banner yet — the
     response isn't actually done. Stash the "ready to celebrate"
     signal here and fire the banner from the isProcessing→false
     transition further down. */
  const pendingTaskCompletionRef = React.useRef(false);

  /* Validated MCP calls for the CURRENT turn. Every `mcp__*` tool_result is
     run through validateToolResult() and appended here, so when the run
     settles we know whether the work actually landed — a tool_result arriving
     is not proof of success (200-with-error-envelope is common). Cleared on
     send/abort. Empty ⇒ the turn did no MCP work, so no terminal banner
     (a plain Q&A answer shouldn't celebrate). */
  const mcpCallsRef = React.useRef<McpCallRecord[]>([]);
  /* tool_use id → {name, input}. tool_result carries the name but NOT the
     input, and the banner copy needs the input to say WHAT completed
     ("Page “Home” updated" instead of a bare "Page updated"). */
  const mcpInputsRef = React.useRef<Map<string, { name: string; input?: Record<string, unknown> }>>(new Map());
  /* One terminal banner per run. The settle effect re-runs on every `messages`
     change, and mcpCallsRef stays populated after firing — without this latch
     the banner would re-arm (and undo the user's dismiss) on each re-render. */
  const runOutcomeFiredRef = React.useRef(false);

  /* Plugin-update state machine — drives the blue {id:'plugin-update'}
     notification. Initialized from wposConfig.updateAvailable so the
     banner auto-shows on mount when WP reports an update is available.
     Replaces the old standalone <PluginUpdateBanner> with a notification
     that participates in the single-slot system. */
  type PluginUpdatePhase =
    | null
    | { phase: 'available' }
    | { phase: 'updating' }
    | { phase: 'updated' }
    | { phase: 'error'; message: string };
  const [pluginUpdate, setPluginUpdate] = React.useState<PluginUpdatePhase>(() => {
    // Version-scoped gate: a stale applied/dismissed flag in this tab's
    // sessionStorage must not hide a NEWER release (see pluginUpdateGate.ts).
    return shouldOfferPluginUpdate(getConfig(), readAppliedUpdateVersion())
      ? { phase: 'available' }
      : null;
  });
  const handlePluginUpdate = React.useCallback(async () => {
    const config = getConfig();
    /* The free (WordPress.org) edition has no /plugin-update route: core
       updates it. Send the user to core's updates screen instead. W6 adds
       config.features; undefined means the full edition (updater on). */
    const coreUpdate = coreUpdateRedirect(config as Parameters<typeof coreUpdateRedirect>[0]);
    if (coreUpdate) {
      window.location.href = coreUpdate;
      return;
    }
    setPluginUpdate({ phase: 'updating' });
    /* The plugin's own route, NOT core's update-plugin AJAX. Core asks for
       `update_plugins`, which only an administrator has — and the WordPress
       account WPOS gives a manager or operator is an Editor, so every one of
       them was refused however much their owner had granted. The route lets
       in an administrator, or a member holding sites.updatePlugin.

       A failure is a non-2xx, which wpRestFetch throws as ApiError carrying
       the server's message. On error, surface it and auto-recover to
       'available' after 4s so the user can retry. */
    try {
      await wpRestFetch<{ success: boolean; version?: string }>('/plugin-update', {
        method: 'POST',
        // Downloading and unpacking a release is not a quick request.
        timeout: 120_000,
      });

      // Prevent the banner from reappearing on re-mount or after the reload:
      // (1) flip the runtime config flag so a fresh mount sees no update,
      // (2) persist the applied version in sessionStorage so the post-reload
      // init guard short-circuits before WP's cached version check.
      if (config) config.updateAvailable = false;
      try {
        sessionStorage.setItem(UPDATE_APPLIED_KEY, config?.updateVersion || '1');
      } catch { /* ignore */ }
      setPluginUpdate({ phase: 'updated' });
      // Brief success message, then reload to pick up the new plugin code.
      window.setTimeout(() => window.location.reload(), 1500);
    } catch (err: any) {
      setPluginUpdate({ phase: 'error', message: err?.message || translate('errors.pluginUpdateNetwork') });
      window.setTimeout(() => {
        setPluginUpdate((prev) =>
          prev && prev.phase === 'error' ? { phase: 'available' } : prev,
        );
      }, 4000);
    }
  }, []);

  const dismissNotification = React.useCallback((id: string) => {
    dismissedIdsRef.current.add(id);
    setNotifications((prev) => prev.filter((n) => n.id !== id));
    if (id === 'task-completed') setTaskOutcome(null);
    if (id === 'plugin-update') {
      // Page-lifetime only: persisting the dismissal in sessionStorage hid
      // every later release in this tab while a fresh tab still showed it.
      setPluginUpdate(null);
    }
    if (id === 'notify-prompt') {
      try { localStorage.setItem('wpos_notify_dismissed', String(Date.now())); } catch (_) {}
    }
  }, []);

  /* Push an ad-hoc banner into the single slot (replaces whatever banner is
     currently showing, same semantics as the WS-owned banners). Lets surfaces
     outside this context (e.g. ChatInput's upload failures, kanban #528) join
     the slot instead of rendering a sibling strip that stacks under a live
     banner. */
  const pushNotification = React.useCallback((n: Notification) => {
    setNotifications([n]);
    // A new banner takes the single slot — cancel any pending auto-dismiss so
    // it can't clear this replacement, then arm a fresh one if this banner
    // wants auto-dismiss (explicit autoDismissMs, or an upload-related id).
    if (autoDismissTimerRef.current !== null) {
      window.clearTimeout(autoDismissTimerRef.current);
      autoDismissTimerRef.current = null;
    }
    const ms = n.autoDismissMs
      ?? (UPLOAD_NOTIFICATION_IDS.has(n.id) ? UPLOAD_NOTIFICATION_AUTO_DISMISS_MS : undefined);
    if (ms && ms > 0) {
      autoDismissTimerRef.current = window.setTimeout(() => {
        autoDismissTimerRef.current = null;
        // Filter by id (not dismissNotification) so we DON'T add it to
        // dismissedIdsRef — auto-dismiss shouldn't permanently suppress a
        // banner the user never chose to hide. Only removes if this exact
        // banner is still showing (a later push already cancelled our timer).
        setNotifications((prev) => prev.filter((x) => x.id !== n.id));
      }, ms);
    }
  }, []);

  // Clear any pending banner auto-dismiss timer on unmount.
  React.useEffect(() => () => {
    if (autoDismissTimerRef.current !== null) window.clearTimeout(autoDismissTimerRef.current);
  }, []);

  /**
   * Auto-open a streamed workspace file.
   *
   * Routing rules (set by product, 2026-05-22):
   *   - Code / HTML / JSON artifacts are SUPPRESSED entirely — they
   *     don't pop any tab. The chat message itself already shows the
   *     file mention; the right panel stays put.
   *   - All other kinds (.md / .pdf / .csv / images / text) are routed
   *     through the same doc-tab system used by user-clicked file
   *     opens: each path gets its own doc:* pill in the tabs bar,
   *     rendered by DocViewerPanel. Reusing the same path re-selects
   *     the existing pill instead of duplicating it.
   *
   * `setArtifactPreview` is no longer called — the artifactPreview
   * state is effectively retired in favor of the openedDocs flow.
   */
  // Late-bound ref to openDocFile (declared further below). Using a
  // ref sidesteps the temporal-dead-zone for the const declaration
  // without forcing a reorder of the doc-tabs block.
  const openDocFileRef = React.useRef<((path: string, name: string) => void) | null>(null);
  // Bumped on EVERY workspace-file-producing artifact event, auto or not —
  // this is the only reliable "a file was just created/changed" signal the
  // Files panel has (see workspaceFilesVersion usage in MediaGalleryPanel).
  // It has to live outside the `auto` early-return below: that return only
  // suppresses auto-POPPING the doc viewer tab (#141), but before this fix
  // it also silently suppressed the Files panel's only refresh trigger
  // (openedDocs growing), so an agent-created file never showed up in
  // Files → Docs until an unrelated action (or a full page reload) forced
  // a refetch (kanban #909 follow-up).
  const [workspaceFilesVersion, setWorkspaceFilesVersion] = React.useState(0);
  const openArtifactPreview = React.useCallback((rawPath: string, opts?: { name?: string; mimeType?: string; auto?: boolean }) => {
    setWorkspaceFilesVersion((v) => v + 1);
    // Never auto-open files. Tool runs (Read/Write/Edit, large MCP-result
    // .txt dumps, etc.) used to pop the doc viewer on their own — which also
    // surfaced the "Failed to load this file" viewer bug (#141). Per user:
    // open ONLY on an explicit click. Manual opens don't pass `auto`.
    if (opts?.auto) return;
    const path = normalizeWorkspaceFilePath(String(rawPath || ''));
    if (!path) return;
    const { kind } = classifyArtifact(path, opts?.mimeType);
    if (kind === 'code' || kind === 'html') return; // suppress
    const name = opts?.name ?? path.split('/').pop() ?? path;
    openDocFileRef.current?.(path, name);
  }, []);

  const closeArtifactPreview = React.useCallback(() => {
    setArtifactPreview(null);
    setActiveRightPanel('activity');
    setRightPanelOpen(false);
  }, [setActiveRightPanel, setRightPanelOpen]);

  /* ── Independent doc-tabs state ──
     Each call to openDocFile pushes a new tab unless the same path is
     already open (in which case it just re-selects). Multiple docs can
     coexist as tabs; closing one removes only that tab. The Code tab
     and image/video/audio rows are unaffected. */
  const [openedDocs, setOpenedDocs] = React.useState<Array<{ id: string; path: string; name: string; openedAt: number }>>([]);
  const [activeDocId, setActiveDocId] = React.useState<string | null>(null);
  activeDocIdRef.current = activeDocId;
  const openDocFile = React.useCallback((path: string, name: string) => {
    setOpenedDocs((prev) => {
      // Only the clicked file becomes/reuses a tab. A prior follow-up
      // (kanban #906) auto-opened every sibling doc in the same category as
      // its own tab too, so opening one file read as opening all of them —
      // reverted per explicit request. Re-opening an already-open path just
      // re-selects its existing tab instead of duplicating it.
      const existing = prev.find((d) => d.path === path);
      if (existing) {
        setActiveDocId(existing.id);
        return prev;
      }
      const now = Date.now();
      const id = `doc-${now.toString(36)}-${Math.random().toString(36).slice(2, 6)}`;
      setActiveDocId(id);
      return [...prev, { id, path, name, openedAt: now }];
    });
    setRightPanelOpen(true);
  }, [setRightPanelOpen]);
  // Late-binding for openArtifactPreview → openDocFile (declared above
  // via ref so the streamed artifact flow can hand off to the same
  // doc-tab system the user-click flow uses).
  openDocFileRef.current = openDocFile;
  /* Picking a file from the doc filename-pill's dropdown (DocFileDropdown)
     swaps the CURRENTLY ACTIVE tab's content instead of stacking a new
     pill — kanban #921 follow-up, mirrors how the Preview tab's URL
     dropdown swaps pages without adding tabs. Only used by that dropdown;
     the Files-panel "Open file" action still calls openDocFile above,
     which deliberately gives each opened file its own pill. If the target
     path is already open under a different tab, switches to that tab
     instead of duplicating it (same as openDocFile's own dedupe). */
  const switchDocFile = React.useCallback((currentTabId: string, path: string, name: string) => {
    setOpenedDocs((prev) => {
      const existing = prev.find((d) => d.path === path);
      if (existing) {
        setActiveDocId(existing.id);
        return prev;
      }
      const now = Date.now();
      const next = prev.map((d) => (d.id === currentTabId ? { ...d, path, name, openedAt: now } : d));
      setActiveDocId(currentTabId);
      return next;
    });
    setRightPanelOpen(true);
  }, [setRightPanelOpen]);
  const closeDocFile = React.useCallback((id: string) => {
    setOpenedDocs((prev) => {
      const next = prev.filter((d) => d.id !== id);
      setActiveDocId((cur) => {
        if (cur !== id) return cur;
        return next.length ? next[next.length - 1].id : null;
      });
      return next;
    });
  }, []);

  /* ── Skill detail tabs ──
     Parallel to openedDocs but keyed by skill name (the on-disk slug)
     instead of a workspace path. SkillsCatalogPanel's "See details"
     opens one of these; the right-panel tab strip renders the entry
     as a pill with the skill name. */
  /* Code-file tabs. Same open/close/active triple as the skill tabs above,
     keyed by the file's ref so opening the same page twice re-selects its
     existing pill instead of stacking a duplicate. */
  const [openedCode, setOpenedCode] = React.useState<Array<{ id: string; file: CodeFileDescriptor }>>([]);
  const [activeCodeId, setActiveCodeId] = React.useState<string | null>(null);
  const codeOpenSeq = React.useRef(0);
  const openCodeFile = React.useCallback((file: CodeFileDescriptor) => {
    const key = codeRefKey(file.ref);
    const stamped = { ...file, openSeq: ++codeOpenSeq.current };
    setOpenedCode((prev) => {
      const existing = prev.find((c) => codeRefKey(c.file.ref) === key);
      if (existing) {
        setActiveCodeId(existing.id);
        /* A page is ONE tab whose chips hold its three files, so opening a
           second file of the same page re-uses that tab — but it must still
           carry the newly requested language through, or clicking `x.css`
           while `x.html` is open would activate the tab and change nothing. */
        return prev.map((c) => (c.id === existing.id ? { ...c, file: stamped } : c));
      }
      const id = `code-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`;
      setActiveCodeId(id);
      return [...prev, { id, file: stamped }];
    });
    setRightPanelOpen(true);
  }, [setRightPanelOpen]);
  /* Picking a file from the viewer's own dropdown REPLACES what this tab
     shows rather than opening another pill — the same distinction the doc
     viewer draws between its dropdown (swap in place) and the Files panel's
     Open file (a tab each). A file that already has its own tab just
     activates that one instead of appearing twice. */
  const switchCodeFile = React.useCallback((currentTabId: string, file: CodeFileDescriptor) => {
    const key = codeRefKey(file.ref);
    const stamped = { ...file, openSeq: ++codeOpenSeq.current };
    setOpenedCode((prev) => {
      const existing = prev.find((c) => codeRefKey(c.file.ref) === key);
      /* The descriptor is replaced in BOTH branches, including when the match
         is the current tab itself: picking `x.css` while `x.html` is open is
         a language switch within one tab, and returning `prev` unchanged
         would make that selection do nothing at all. */
      const target = existing ? existing.id : currentTabId;
      setActiveCodeId(target);
      return prev.map((c) => (c.id === target ? { ...c, file: stamped } : c));
    });
    setRightPanelOpen(true);
  }, [setRightPanelOpen]);
  const closeCodeTab = React.useCallback((id: string) => {
    setOpenedCode((prev) => {
      const next = prev.filter((c) => c.id !== id);
      setActiveCodeId((cur) => {
        if (cur !== id) return cur;
        return next.length ? next[next.length - 1].id : null;
      });
      return next;
    });
  }, []);

  const [openedSkills, setOpenedSkills] = React.useState<Array<{ id: string; name: string }>>([]);
  const [activeSkillId, setActiveSkillId] = React.useState<string | null>(null);
  const openSkillTab = React.useCallback((name: string) => {
    setOpenedSkills((prev) => {
      const existing = prev.find((s) => s.name === name);
      if (existing) {
        setActiveSkillId(existing.id);
        return prev;
      }
      const id = `skill-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`;
      setActiveSkillId(id);
      return [...prev, { id, name }];
    });
    setRightPanelOpen(true);
  }, [setRightPanelOpen]);
  const closeSkillTab = React.useCallback((id: string) => {
    setOpenedSkills((prev) => {
      const next = prev.filter((s) => s.id !== id);
      setActiveSkillId((cur) => {
        if (cur !== id) return cur;
        return next.length ? next[next.length - 1].id : null;
      });
      return next;
    });
  }, []);
  // Close a tab by skill name — used after a skill is deleted (the viewer
  // knows its name, not the generated tab id).
  const closeSkillTabByName = React.useCallback((name: string) => {
    setOpenedSkills((prev) => {
      const target = prev.find((s) => s.name === name);
      if (!target) return prev;
      const next = prev.filter((s) => s.id !== target.id);
      setActiveSkillId((cur) => (cur === target.id ? (next.length ? next[next.length - 1].id : null) : cur));
      return next;
    });
  }, []);

  // Re-baseline on conversation switch too — otherwise an already-completed
  // todos list in the conversation being switched TO gets compared against
  // the PREVIOUS conversation's last known counts, which can misfire the
  // "Task completed" banner for a conversation whose task finished long ago.
  React.useEffect(() => {
    todosBaselineSyncedRef.current = false;
  }, [convos.currentConversation?.id]);

  // The terminal banner belongs to the chat whose run produced it: switching
  // chats must not carry it (and its pending trigger) over to the other one.
  /* A chat that finished (or failed) while the user was in another chat keeps
     its banner here until it is opened, so it is not lost with the switch. */
  const backgroundOutcomeRef = React.useRef(new Map<string, RunOutcome>());
  const askedWhileAwayRef = React.useRef(new Set<string>());
  React.useEffect(() => {
    const id = convos.currentConversation?.id;
    const unread = id ? backgroundOutcomeRef.current.get(id) : undefined;
    if (id) backgroundOutcomeRef.current.delete(id);
    if (unread) dismissedIdsRef.current.delete('task-completed');
    setTaskOutcome(unread ?? null);
    pendingTaskCompletionRef.current = false;
  }, [convos.currentConversation?.id]);

  /* Fire the run's ONE terminal banner — the green "Task completed" strip, or
     a red one when every MCP call in the turn failed. Both completion paths (a
     TodoWrite plan finishing, and a plain MCP turn settling with no plan at
     all) funnel through here, so a run can never produce two banners, and a
     run whose MCP work all failed can never produce a green one. */
  const fireRunOutcome = React.useCallback(() => {
    if (runOutcomeFiredRef.current) return;
    if (suppressRunEndRef.current) return;
    /* A turn that ends by ASKING is not a turn that finished. When a
       "Questions for you" pill is still waiting for an answer, the agent has
       stopped to check something, not delivered the work — so no "Task
       completed" (Atif). The banner belongs to the turn that runs AFTER the
       answer. Read live off the bus rather than through subscribed state: this
       runs inside a settle effect, and the pill (a child of this provider)
       has already registered by the time parent effects run. */
    if (questionPresenceBus.getSnapshot() > 0) return;
    runOutcomeFiredRef.current = true;
    pendingTaskCompletionRef.current = false;
    const outcome = summarizeMcpRun(mcpCallsRef.current);
    dismissedIdsRef.current.delete('task-completed');
    setTaskOutcome(outcome);
    if (outcome.status !== 'completed' && currentConvoIdRef.current) markAttention(currentConvoIdRef.current, 'error');
    else if (currentConvoIdRef.current) { const cid = currentConvoIdRef.current; setConversationAttention((prev) => clearAttentionError(prev, cid)); }
    /* The OS toast is for when the user is NOT looking: the green banner
       above the composer (setTaskOutcome, just above) is the feedback while
       they are. This one had no such check, unlike notifyWorkComplete, so a
       Windows toast popped up over the very tab where the task had just
       finished in front of the user. */
    if (document.hidden) {
      const cfg = getConfig();
      showOsNotification(
        outcome.status === 'completed' ? translate('notify.taskCompleted') : translate('notify.taskFailed'),
        {
          body: outcome.message,
          icon: cfg?.pluginUrl
            ? cfg.pluginUrl + 'assets/admin/icons/wpos-default.svg'
            : undefined,
          /* notifyWorkComplete's tag: when away, one finished run fired both,
             and sharing the tag makes this richer one replace the generic
             one instead of stacking a second toast for the same task. */
          tag: 'wpos-done',
        },
        /* The run whose todos just completed is the one on screen. */
        { conversationId: currentConvoIdRef.current },
        ({ conversationId: id }) => { if (id) openConversationFromNotification(id); },
      );
    }
  }, []);

  // Track task completion transitions
  React.useEffect(() => {
    if (!todosBaselineSyncedRef.current) {
      // First run after mount (or after switching to a conversation whose
      // history is only just landing) — record where things stand without
      // treating an already-completed history as a fresh completion.
      todosBaselineSyncedRef.current = true;
      prevTodosRef.current = { completed: todos.completedCount, total: todos.totalCount };
      return;
    }

    const prev = prevTodosRef.current;
    const allDone = todos.totalCount > 0 && todos.completedCount === todos.totalCount;
    const wasNotDone = prev.total === 0 || prev.completed < prev.total;

    if (allDone && wasNotDone) {
      /* All todos just transitioned to completed. The assistant is
         often still streaming a final summary at this point, so DON'T
         show the banner yet — just arm the pending flag and let the
         settled-message effect below fire it once the assistant message
         is actually finalised in the list. If we're already fully idle
         (no WS run AND no message still streaming), fire immediately so
         manual TodoWrite edits still celebrate. */
      pendingTaskCompletionRef.current = true;
      if (!isProcessing && !msgs.isStreaming) {
        fireRunOutcome();
      }
    } else if (!allDone) {
      // New work has started (totals grew, a completed todo got un-checked,
      // or the previous run's todos were cleared). Drop the stale "Task
      // completed" banner so the user sees live progress instead of a
      // success badge from the prior run. Functional setter avoids a
      // re-render when the flag is already false.
      setTaskOutcome((curr) => (curr ? null : curr));
      pendingTaskCompletionRef.current = false;
    }

    prevTodosRef.current = { completed: todos.completedCount, total: todos.totalCount };
  }, [todos.completedCount, todos.totalCount, isProcessing, msgs.isStreaming]);

  /* Fire the run's terminal banner only once the assistant's final message has
     fully landed in the message list. We gate on BOTH:
       • isProcessing       — WS-level run state (process exited)
       • msgs.isStreaming   — UI-level message state (last assistant chunk
                              has been committed, isStreaming flag cleared)
     Gating on isProcessing alone fired too early: the WS process can
     exit while the message-list reducer is still settling the final
     frame, so the banner appeared before the response was visible.
     With msgs.isStreaming added, the banner waits until the user can
     actually read the completed reply.

     TWO things can arm this (QA, Ehsan):
       1. `pendingTaskCompletionRef` — a TodoWrite plan just went all-complete.
       2. This turn ran MCP tools (`mcpCallsRef`) — the case that used to end
          in NO banner at all. A short "open the preview" / "update this page"
          turn writes no plan, so path 1 never armed and the run finished with
          zero confirmation, success or failure alike. */
  // True while an assistant message is still writing itself out (the smooth
  // reveal runs a beat past isProcessing). The "Task completed" pill must wait
  // for this, not just for isProcessing, or it pops above the composer while the
  // response is still landing.
  const isRevealing = React.useSyncExternalStore(revealBus.subscribe, revealBus.get, revealBus.get);
  React.useEffect(() => {
    if (isProcessing || msgs.isStreaming || isRevealing) return;
    /* A dropped socket force-clears isProcessing (onDisconnect), which looks
       exactly like a run settling. Until the link is back and session_resume
       says whether the turn is still running, the outcome is unknown — don't
       claim "Task completed". */
    if (connectionStatus === 'reconnecting' || connectionStatus === 'restarting') return;
    const hasMcpWork = mcpCallsRef.current.length > 0;
    if (!pendingTaskCompletionRef.current && !hasMcpWork) return;
    if (runOutcomeFiredRef.current) return;
    // Wait until the assistant's final reply is actually the last message in the
    // list. The streaming-done flags (isProcessing/isStreaming) can both clear a
    // tick BEFORE the closing summary message settles into the list, which made
    // "Task completed" flash up before the reply the user is waiting to read.
    // Gating on the settled assistant message (and re-checking when `messages`
    // changes) holds the banner until that reply is on screen. msgs.messages is
    // in the deps so a late-landing summary re-triggers this check.
    const list = msgs.messages;
    const last = list[list.length - 1];
    // Never fire mid-stream, whichever path armed us.
    if (last?.role === 'assistant' && last.isStreaming) return;
    // The todos path keeps its original strictness (hold for the closing
    // summary). The MCP path doesn't: a tool-only turn can legitimately end
    // without a trailing assistant message, and waiting for one there would
    // reintroduce exactly the "no banner ever appears" bug.
    if (!hasMcpWork && (!last || last.role !== 'assistant')) return;
    fireRunOutcome();
  }, [isProcessing, msgs.isStreaming, isRevealing, msgs.messages, fireRunOutcome, connectionStatus]);

  /* A question pill can land a commit AFTER the run settles (the closing
     message content arrives separately from the `result` frame), which would
     leave "Task completed" sitting above a question the user hasn't answered.
     Subscribing to the same bus lets us retract it: the turn asked, so it
     didn't complete. Latched so it can't pop back when the pill goes away —
     answering sends a new prompt, and THAT turn gets its own banner. */
  const activeQuestionCount = React.useSyncExternalStore(
    questionPresenceBus.subscribe,
    questionPresenceBus.getSnapshot,
    questionPresenceBus.getSnapshot,
  );
  React.useEffect(() => {
    if (activeQuestionCount === 0) return;
    runOutcomeFiredRef.current = true;
    setTaskOutcome((curr) => (curr ? null : curr));
  }, [activeQuestionCount]);

  /* Auto-dismiss the terminal banner. A clean success clears itself after a
     few seconds (the X still works before then); partial + failure banners
     stay until the user dismisses them — they name what broke, and the user
     needs that text to retry or report it. Clearing `taskOutcome` is what
     removes the strip: the derived-notifications effect below drops
     'task-completed' as soon as this state goes null. */
  React.useEffect(() => {
    if (!taskOutcome || taskOutcome.status !== 'completed') return;
    const t = window.setTimeout(() => {
      // Filter by state (not dismissNotification) so auto-dismiss doesn't add
      // the id to dismissedIdsRef and permanently suppress the next run's
      // banner — same rationale as pushNotification's timer.
      setTaskOutcome((curr) => (curr === taskOutcome ? null : curr));
    }, TASK_BANNER_AUTO_DISMISS_MS);
    return () => window.clearTimeout(t);
  }, [taskOutcome]);

  /* #475 — on the run→idle transition, auto-open the Preview the run produced,
     and ONLY that. No Tasks-notch expand, no Skills/Connectors/widget churn —
     those were all suppressed during the run (isRunningRef) and are never
     reopened here. `pendingCompletionPreviewRef` is set only when this run
     actually produced a page/widget/embed preview, so a trivial follow-up that
     previews nothing leaves the panel exactly where the user left it. */
  const prevRunningRef = React.useRef(false);
  const runOwnerRef = React.useRef<string | null>(null);
  React.useEffect(() => {
    const running = isProcessing || msgs.isStreaming;
    const was = prevRunningRef.current;
    prevRunningRef.current = running;
    if (!was && running) {
      // New run started — drop any stale completion target / parked page and
      // stop any reveal still running from the previous run.
      if (!preservePendingPreviewRef.current) {
        pendingCompletionPreviewRef.current = null;
        pendingPagePreviewRef.current = null;
      }
      preservePendingPreviewRef.current = false;
      runOwnerRef.current = currentConvoIdRef.current;
      if (revealTimerRef.current) {
        window.clearTimeout(revealTimerRef.current);
        revealTimerRef.current = null;
      }
      setPreviewRevealing(false);
      return;
    }
    if (was && !running && suppressRunEndRef.current) {
      suppressRunEndRef.current = false;
      return;
    }
    if (was && !running && runOwnerRef.current && runOwnerRef.current !== currentConvoIdRef.current) {
      /* The run belonged to a chat the user has left: its preview is not for
         the chat on screen (a new chat must not open with the old Preview). */
      pendingCompletionPreviewRef.current = null;
      pendingPagePreviewRef.current = null;
      return;
    }
    if (was && !running) {
      /* Whatever the run created or changed (pages, widgets, snippets) shows
         up in the Site tree without a reload. */
      refreshSiteTree({ pageWidgets: true });
      const view = pendingCompletionPreviewRef.current;
      pendingCompletionPreviewRef.current = null;
      const previewVisible = activeRightPanelRef.current === 'page-preview'
        && rightPanelOpenRef.current && !rightPanelCollapsedRef.current;
      /* Show the page this run worked on — including when the person asked
         for a change to ANOTHER page while this one was on screen. This is
         the only place that switches pages at completion (the follower no
         longer does), so the two can't race each other. */
      const parkedPage: PagePreviewState | null = resolveCompletionPage({
        messages: messagesRef.current,
        siteUrl: (window.wposConfig ?? window.wpchatNext)?.siteUrl || '',
        shown: pagePreviewRef.current,
        // The person may have clicked through to another page in the preview.
        liveUrl: getPreviewLiveUrl(currentConvoIdRef.current),
        parked: pendingPagePreviewRef.current,
        pages: getCachedSitePages(),
        previewVisible,
      });
      pendingPagePreviewRef.current = null;
      /* A widget edit that named no page ("on the laptop page change …" with
         nothing picked): ask the site which pages place that widget, and when
         the page on screen isn't one of them, switch to the latest-modified
         one under the "Cooking preview" reveal. Async — the lookup lands just
         after completion. Skipped while the person views the widget itself. */
      const editedWidgetId = completionPageTarget(messagesRef.current) === undefined
        ? lastEditedWidgetId(messagesRef.current)
        : undefined;
      if (editedWidgetId !== undefined && activeRightPanelRef.current !== 'widget-preview') {
        const completedConversationId = currentConvoIdRef.current;
        const selection = conversationSelectionRef.current;
        const cfg = window.wposConfig ?? window.wpchatNext;
        const restBase = cfg?.restUrl?.replace(/\/wp-json\/.*$/, '/wp-json') || '';
        if (restBase) {
          fetch(`${restBase}/${REST_NS_EWB_V2}/widgets/${editedWidgetId}/pages`, {
            headers: { 'X-WP-Nonce': cfg?.nonce || '' },
            credentials: 'same-origin',
          })
            .then((r) => (r.ok ? r.json() : null))
            .then((data: { pages?: Array<{ id: number; url: string; title?: string }> } | null) => {
              const usedOn = data?.pages ?? [];
              if (!usedOn.length) return;
              if (selection !== conversationSelectionRef.current) {
                const saved = completedConversationId ? previewStashRef.current.get(completedConversationId) : undefined;
                if (saved) {
                  saved.page = { url: usedOn[0].url, pageId: usedOn[0].id, title: usedOn[0].title };
                  saved.panel = 'page-preview';
                  saved.panelOpen = true;
                }
                return;
              }
              const norm = (u: string) => u.split('#')[0].replace(/\/+$/, '');
              const onScreen = [pagePreviewRef.current?.url, getPreviewLiveUrl(currentConvoIdRef.current)]
                .filter((u): u is string => !!u)
                .map(norm);
              if (usedOn.some((p) => onScreen.includes(norm(p.url)))) return; // already there
              const dest = usedOn[0];
              if (revealTimerRef.current) window.clearTimeout(revealTimerRef.current);
              setPreviewRevealing(true);
              revealTimerRef.current = window.setTimeout(() => {
                revealTimerRef.current = null;
                setPreviewRevealing(false);
              }, PREVIEW_REVEAL_MS);
              setPagePreview({ url: dest.url, pageId: dest.id, title: dest.title, reloadKey: 0 });
              setActiveRightPanel('page-preview');
              setRightPanelOpen(true);
              setRightPanelCollapsed(false);
            })
            .catch(() => { /* lookup failed — leave the preview as it is */ });
        }
      }
      /* Only a PAGE is worth switching to at completion. A widget / embed
         view (a component of a page, or a file) no longer pulls the panel
         away from where the person is — their page preview already shows
         the change. */
      const target = (view === 'page-preview' || parkedPage) ? 'page-preview' as const : null;
      /* Nothing was produced — leave the panel EXACTLY where the user left it.
         No loader, no reload, no tab switch (ISS-1189). */
      if (!target) return;

      /* Followed live: the edits landed on the page already on screen and the
         preview swapped each section as it changed (useVisualEditFollower).
         Reloading it now under a "Cooking preview" curtain would repaint what
         the person just watched update — so nothing happens at completion.
         The reveal below is kept for a real SWITCH: a new page this run built,
         or the preview not being the tab on screen.

         Only when NOTHING was parked. Edits the follower owns never park
         (followerOwnsEdit), so a parked page — even for the URL on screen — is
         an edit it did NOT follow (a snippet or option write, a sync it does
         not know). Skipping that reload too left the preview stale until the
         person refreshed it by hand. */
      if (
        target === 'page-preview'
        && getFollowEditsEnabled()
        && previewVisible
        && pagePreviewRef.current
        && !parkedPage
      ) {
        return;
      }

      /* "Cooking preview" is ONLY for switching to a different page. A reload
         of the page already on screen (state URL, or the page the person
         clicked through to inside the preview) is applied quietly — the
         change just appears. */
      const normUrl = (u: string) => u.split('#')[0].replace(/\/+$/, '');
      const onScreen = [pagePreviewRef.current?.url, getPreviewLiveUrl(currentConvoIdRef.current)]
        .filter((u): u is string => !!u)
        .map(normUrl);
      const switchesPage = !!parkedPage && !onScreen.includes(normUrl(parkedPage.url));
      if (target === 'page-preview' && !switchesPage) {
        if (parkedPage) {
          setPagePreview(parkedPage);
        } else if (pagePreviewRef.current) {
          setPagePreview({
            ...pagePreviewRef.current,
            reloadKey: (pagePreviewRef.current.reloadKey ?? 0) + 1,
          });
        }
        setActiveRightPanel('page-preview');
        setRightPanelOpen(true);
        setRightPanelCollapsed(false);
        return;
      }

      /* ISS-1189 — the whole "Cooking preview" moment lives here: a short
         REVEAL_MS window at the end of the run. The parked page is applied
         underneath it, so the user sees the loader briefly and then the
         finished page — never the mid-build assembly. */
      if (revealTimerRef.current) window.clearTimeout(revealTimerRef.current);
      setPreviewRevealing(true);
      revealTimerRef.current = window.setTimeout(() => {
        revealTimerRef.current = null;
        setPreviewRevealing(false);
      }, PREVIEW_REVEAL_MS);

      if (target === 'page-preview') {
        /* Switch to the page this run produced (a brand-new page becomes the
           preview only now, once it's actually built). With nothing parked,
           re-fetch what's already shown: the iframe may have been loaded before
           the content-filling tools ran, and not all of them re-emit the URL. */
        if (parkedPage) {
          setPagePreview(parkedPage);
        } else if (pagePreviewRef.current) {
          setPagePreview({
            ...pagePreviewRef.current,
            reloadKey: (pagePreviewRef.current.reloadKey ?? 0) + 1,
          });
        }
      } else if (target === 'widget-preview' && widgetPreviewRef.current) {
        // Widget preview keys its iframe on previewUrl — refresh the `_t`
        // cache-bust so it re-fetches the completed widget, same reasoning
        // as the page case above.
        const cur = widgetPreviewRef.current;
        const stripped = cur.previewUrl.replace(/([?&])_t=\d+/, '').replace(/[?&]$/, '');
        const sep = stripped.includes('?') ? '&' : '?';
        setWidgetPreview({ ...cur, previewUrl: `${stripped}${sep}_t=${Date.now()}` });
      }
      setActiveRightPanel(target);
      setRightPanelOpen(true);
      setRightPanelCollapsed(false);
    }
  }, [isProcessing, msgs.isStreaming, setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed, setPagePreview, setWidgetPreview]);

  // After a turn is reverted, reload whatever preview is showing.
  React.useEffect(() => {
    const onReverted = () => {
      const cur = widgetPreviewRef.current;
      if (cur) {
        const stripped = cur.previewUrl.replace(/([?&])_t=\d+/, '').replace(/[?&]$/, '');
        setWidgetPreview({ ...cur, previewUrl: `${stripped}${stripped.includes('?') ? '&' : '?'}_t=${Date.now()}` });
      }
    };
    window.addEventListener('ewb:turn-reverted', onReverted);
    return () => window.removeEventListener('ewb:turn-reverted', onReverted);
  }, [setWidgetPreview]);

  // Browser notification prompt — show after 2+ user messages, hide for 1 week if dismissed
  const NOTIFY_DISMISS_KEY = 'wpos_notify_dismissed';
  const NOTIFY_DISMISS_DURATION = 7 * 24 * 60 * 60 * 1000; // 1 week

  const userMessageCount = React.useMemo(
    () => msgs.messages.filter((m) => m.role === 'user').length,
    [msgs.messages],
  );

  const shouldShowNotifyPrompt = React.useMemo(() => {
    if (typeof Notification === 'undefined') return false;
    if (Notification.permission !== 'default') return false;
    if (userMessageCount < 2) return false;
    try {
      const dismissed = localStorage.getItem(NOTIFY_DISMISS_KEY);
      if (dismissed && Date.now() - Number(dismissed) < NOTIFY_DISMISS_DURATION) return false;
    } catch (_) { /* localStorage unavailable */ }
    return true;
  }, [userMessageCount]);

  const handleNotifyAction = React.useCallback(() => {
    if (typeof Notification === 'undefined') return;
    Notification.requestPermission().then((perm) => {
      dismissedIdsRef.current.add('notify-prompt');
      setNotifications((prev) => prev.filter((n) => n.id !== 'notify-prompt'));
      if (perm === 'denied') {
        try { localStorage.setItem(NOTIFY_DISMISS_KEY, String(Date.now())); } catch (_) {}
      }
    });
  }, []);

  const handleNotifyDismiss = React.useCallback(() => {
    try { localStorage.setItem(NOTIFY_DISMISS_KEY, String(Date.now())); } catch (_) {}
    dismissedIdsRef.current.add('notify-prompt');
    setNotifications((prev) => prev.filter((n) => n.id !== 'notify-prompt'));
  }, []);

  // Derive notifications from credits, error, task, and notify-prompt state
  React.useEffect(() => {
    const next: Notification[] = [];

    /* The run's single terminal banner: the plain green "Task completed"
       strip, or red when every MCP call in the turn failed (never green in
       that case — a silent success over failed work is the bug this path
       exists to kill). Suppressed when an `error` is also present: a
       non-zero process exit (code 143, 137, …) often races with the todos
       hitting completedCount === totalCount, and stacking a terminal banner
       above the red "Claude process exited" error would show the user two
       endings for one run. The error wins. */
    if (taskOutcome && !error) {
      const id = 'task-completed';
      if (!dismissedIdsRef.current.has(id)) {
        next.push({
          id,
          type: taskOutcome.status === 'completed' ? 'success' : 'error',
          message: taskOutcome.message,
        });
      }
    }

    // Browser notification prompt
    if (shouldShowNotifyPrompt && !dismissedIdsRef.current.has('notify-prompt')) {
      next.push({
        id: 'notify-prompt',
        message: translate('notify.notifyPrompt'),
        actionLabel: translate('notify.notifyAction'),
        actionStyle: 'button',
        onAction: handleNotifyAction,
      });
    }

    // Credit usage warning. Keep the in-memory high-water-mark baseline current
    // (largest balance seen this session ≈ your grant) — updated live as the WS
    // credits_deducted/_reconciled events lower credits.credits — then measure
    // usage against it (or the backend's creditsIncluded when present).
    if (credits && typeof credits.credits === 'number' && credits.credits > (creditBaselineRef.current ?? 0)) {
      creditBaselineRef.current = credits.credits;
    }
    const usedPercent = getCreditWarningPercent(credits, creditBaselineRef.current);
    // Step the banner through discrete milestones only — 75% → 90% → 95% — not
    // every integer. The shown figure snaps to the highest tier crossed, so it
    // stays at "75%" until 90%, then "90%" until 95%, then "95%".
    const tier = usedPercent == null ? null
      : usedPercent >= 95 ? 95
      : usedPercent >= 90 ? 90
      : usedPercent >= 75 ? 75
      : null;
    // A workspace on its own key isn't spending WPOS credits on turns.
    if (tier !== null && credits && credits.credits > 0 && !runsOnOwnKey(agentSupply)) {
      const id = 'credit-warning';
      if (!dismissedIdsRef.current.has(id)) {
        next.push({
          id,
          // 95% turns the banner a proper vivid red ("almost out"); 75% and 90%
          // stay on the calm default grey (info).
          type: tier >= 95 ? 'critical' : 'info',
          message: translate('notify.creditUsage', { tier }),
          actionLabel: translate('notify.getMoreCredits'),
          // Plan upgrades live in the app dashboard, not the wp-admin
          // settings page this used to point at (kanban #513).
          actionUrl: dashboardUrl('/dashboard/plan'),
        });
      }
    }

    // Credits exhausted (credits <= 0) is no longer surfaced as an inline
    // banner — the blocking <CreditsExhaustedModal> (App root) takes over with
    // a blurred backdrop + "Buy credits" CTA the moment credits hit zero. The
    // old inline strip is dropped so it doesn't show behind/under the modal.

    // Own AI provider key missing or rejected: the turn was refused before it
    // ran. Point at AI Providers in the dashboard, where the key is managed.
    if (providerKeyProblem) {
      const id = 'provider-key';
      if (!dismissedIdsRef.current.has(id)) {
        next.push({
          id,
          type: 'error',
          message: translate(PROVIDER_PROBLEM_TEXT[providerKeyProblem]),
          actionLabel: translate('notify.openAiProviders'),
          actionUrl: dashboardUrl('/dashboard/ai-providers'),
        });
      }
    }

    // Error notification
    if (error) {
      const id = 'error';
      if (!dismissedIdsRef.current.has(id)) {
        next.push({
          id,
          type: 'error',
          message: error,
        });
      }
    }

    // Process-exit notice — grey "notification code grey" variant. Driven
    // by its own state so a recoverable non-zero exit reads as a calm
    // nudge to resend, not a red failure. Managed here (inside the derived
    // effect) so setNotifications(next) wipes it on the next rebuild,
    // avoiding the stale-stacking bug the old imperative push caused.
    if (processNotice) {
      const id = 'process-exit';
      if (!dismissedIdsRef.current.has(id)) {
        next.push({
          id,
          type: 'info',
          message: processNotice,
        });
      }
    }

    // Plugin update — Figma 5291:25088 (blue). Auto-shows when WP reports
    // a newer plugin version on mount. Action button kicks off the WP
    // update endpoint, flipping the banner through `updating` → `updated`
    // → page reload. Dismiss clears the state for this session.
    if (pluginUpdate) {
      if (pluginUpdate.phase === 'available') {
        next.push({
          id: 'plugin-update',
          type: 'update',
          message: translate('notify.pluginUpdate.available'),
          actionLabel: translate('notify.pluginUpdate.updateNow'),
          actionStyle: 'button',
          onAction: handlePluginUpdate,
          dismissible: true,
        });
      } else if (pluginUpdate.phase === 'updating') {
        next.push({
          id: 'plugin-update',
          type: 'update',
          message: translate('notify.pluginUpdate.updating'),
          dismissible: false,
        });
      } else if (pluginUpdate.phase === 'updated') {
        next.push({
          id: 'plugin-update',
          type: 'success',
          message: translate('notify.pluginUpdate.updated'),
          dismissible: false,
        });
      } else if (pluginUpdate.phase === 'error') {
        next.push({
          id: 'plugin-update',
          type: 'error',
          message: pluginUpdate.message,
          dismissible: true,
        });
      }
    }

    // Composio MCP reload — banner sits above the chat input while the
    // backend rewires Claude. Flips to success-style "ready" copy once
    // the backend confirms the toolkit is wired up.
    if (pendingMcpReload) {
      next.push({
        id: 'composio-mcp-reload',
        // Green (success) in BOTH phases — one consistent green throughout.
        // The connection itself is ALREADY done by the time this banner shows:
        // triggerComposioMcpReload runs AFTER the toolkit connects, and the
        // Connectors panel already reads "Connected". So 'preparing' is the MCP
        // wiring finishing, NOT "connecting" — saying "Connecting X…" here
        // contradicted the panel's "Connected" state and read as a stuck banner
        // (#625). Show a connected message in both phases, and keep it
        // dismissible throughout so it can never look stuck.
        type: 'success',
        message:
          pendingMcpReload.phase === 'ready'
            ? translate('notify.composio.connectedReady', { name: pendingMcpReload.displayName })
            : translate('notify.composio.connectedFinishing', { name: pendingMcpReload.displayName }),
        dismissible: true,
      });
    }

    // Composio disconnect — the mirror of the connect banner above (#571).
    // "Disconnecting X…" while the request is in flight, then "X disconnected."
    if (composioDisconnect) {
      next.push({
        id: 'composio-disconnect',
        // Red (error) in BOTH phases — a disconnect is a negative/warning
        // event (connection loss), not a success, so it should never read
        // as green regardless of phase (kanban #908).
        type: 'error',
        message:
          composioDisconnect.phase === 'done'
            ? translate('notify.composio.disconnected', { name: composioDisconnect.displayName })
            : translate('notify.composio.disconnecting', { name: composioDisconnect.displayName }),
        dismissible: composioDisconnect.phase === 'done',
      });
    }

    // Context compaction in progress — surface as a calm gray notification
    // strip wrapping the prompt box (questionnaire gray via the `info`
    // variant) instead of a separate bubble inside the chat thread (#127).
    // Pushed last so it takes the single slot for the brief compaction
    // window, then clears back to any underlying banner when it finishes.
    if (isCompacting || compactDone) {
      // While compacting → calm gray "info" strip with the spinner + rising %.
      // Just-finished → a brief green "success" strip ("Context compacted",
      // 100% + check via ChatInput) so the finish reads as done, not "vanished
      // from 99%". `compactDone` clears itself after ~1.4s, dropping the strip.
      next.push({
        id: 'compacting',
        type: isCompacting ? 'info' : 'success',
        message: isCompacting ? translate('notify.compacting') : (compactSummary || translate('notify.contextCompacted')),
        dismissible: false,
      });
    }

    /* Single-slot reconciliation:
       - If `next` has something to show, REPLACE the entire array with
         just the most recent state-driven entry — a brand-new banner
         supersedes any older one (the user's "old banner doesn't
         disappear when a new one arrives" complaint).
       - If `next` is empty (state cleared, e.g. error→null), preserve
         WS-owned banners (prompt-queued, unanswered-message,
         ticket-response) so an unrelated state change doesn't wipe a
         live transient banner — that was the on-reload blink. */
    if (workspaceAdmission) next.push({
      id: 'workspace-admission', type: workspaceAdmission.retryable ? 'info' : 'error',
      message: workspaceAdmission.message, dismissible: false,
      ...(!workspaceAdmission.retryable ? { actionLabel: translate('common.retry'), actionStyle: 'button' as const, onAction: () => {
        setWorkspaceAdmission({ message: translate('notify.preparingWorkspace'), retryable: true });
        const ws = wsRef.current;
        ws?.disconnect(); ws?.resumeReconnect();
        void ws?.connect(currentConvoIdRef.current || undefined).catch(() => {});
      } } : {}),
    });
    const STATE_OWNED_IDS = new Set([
      'workspace-admission',
      'task-completed',
      'notify-prompt',
      'credit-warning',
      'credits-exhausted',
      'error',
      // Grey process-exit nudge — driven by `processNotice`. MUST be listed
      // so that when `processNotice` clears (e.g. the user sends a new
      // message), the empty-`next` branch below drops the banner instead of
      // preserving it. Omitting it left "The session is idle…" stuck on
      // screen after the user resumed.
      'process-exit',
      'composio-mcp-reload',
      'composio-disconnect',
      'plugin-update',
      // Compaction nudge — driven by `isCompacting`. Listed so the
      // empty-`next` branch drops it the moment compaction finishes.
      'compacting',
    ]);
    setNotifications((prev) => {
      if (next.length > 0) {
        const last = next[next.length - 1];
        // Credit-warning is top-priority: it ALWAYS shows. If another banner is
        // also active, stack the credit-warning above the latest other banner
        // (instead of the single-slot replacing it).
        const warning = next.find((n) => n.id === 'credit-warning');
        if (warning && last.id !== 'credit-warning') {
          return [warning, last];
        }
        return [last];
      }
      return prev.filter((n) => !STATE_OWNED_IDS.has(n.id));
    });
  }, [credits, agentSupply, error, processNotice, providerKeyProblem, workspaceAdmission, taskOutcome, shouldShowNotifyPrompt, handleNotifyAction, pendingMcpReload, composioDisconnect, pluginUpdate, handlePluginUpdate, isCompacting, compactDone, compactSummary]);

  // ---- WebSocket setup ----
  React.useEffect(() => {
    const config = getConfig();
    if (!config?.wsUrl || !config?.token) return;

    const takeId = takeParkedRef.current;
    takeParkedRef.current = null;
    const resumed = !!takeId && takeParkedWebSocketService(takeId);
    const ws = getWebSocketService({
      url: config.wsUrl,
      token: config.token,
    });
    wsRef.current = ws;

    if (config.siteId) {
      ws.setSiteId(config.siteId);
    }
    if (config.version) {
      ws.setPluginVersion(config.version);
    }
    if (config.restUrl) {
      ws.setRestUrl(config.restUrl);
    }
    if (config.preferredEditor) {
      ws.setPreferredEditor(config.preferredEditor);
    }
    if (config.uiLanguage) {
      ws.setUiLanguage(config.uiLanguage);
    }

    // Track tab visibility changes (analytics init deferred to onConnect)
    const handleVisibility = () => trackVisibility(!document.hidden);
    document.addEventListener('visibilitychange', handleVisibility);
    // Flush time-spent on tab close / navigation away
    const handleUnload = () => flushTimeSpent();
    window.addEventListener('beforeunload', handleUnload);

    // Connection handlers
    const offConnect = ws.onConnect(() => {
      serverRestartingRef.current = false;
      setConnectionStatus('connected');
      /* Deliberately NOT clearing `error` here. When Claude crashes the WS
         often reconnects within ~100ms, and clearing on every reconnect
         was wiping the "Claude process exited" banner the moment it
         appeared — the visible symptom was a single blink before the
         banner vanished. The user dismisses errors manually (X button)
         or by sending a new message (sendMessage path resets error). */
      // Initialize analytics relay AFTER WS is open
      initAnalytics((msg) => ws.send(msg as any));
      // Analytics relay only — PostHog script loaded later from 'connected' handler
    });

    const offDisconnect = ws.onDisconnect(() => {
      serverReadyRef.current = false;
      moodboardListPendingRef.current = 0;
      // Keep negotiated provider support (see providerSupportRef); the next
      // handshake confirms or downgrades it.
      if (providerSupportRef.current !== null) providerRenegotiateRef.current = true;
      // If server sent shutdown notice, keep the 'restarting' status
      setConnectionStatus(serverRestartingRef.current ? 'restarting' : 'reconnecting');
      // Reset ALL processing state on disconnect — the backend will re-send
      // session_resume with isProcessing:true on reconnect if still active.
      setIsProcessing(false);
      setIsProcessActive(false);
      processingConvoRef.current = null;
      setProcessingConversationId(null);
      clearProcessingTimeout();
      msgs.clearStreamingState();
      // The reconnect brings a fresh session_resume if the turn is still running.
      pendingResumeRef.current = null;
      // Reset MCP pending flag so setup can re-trigger on reconnect
      // (if disconnect happened before mcp_setup_complete arrived)
      ws.resetMcpSetup();
    });

    const offError = ws.onError(() => {
      setConnectionStatus('error');
    });

    /* A prompt that went into a dead socket is replayed by the service once the
       new socket is authenticated. The disconnect in between cleared the
       "Thinking" state, so put it back for the replayed turn — otherwise the
       reply streams in under an idle-looking composer with no watchdog. */
    /* While a replayed prompt is in flight the backend's `unanswered_message`
       (sent on re-auth when the newest stored row is a user message) offers
       "Send again" for the very prompt being replayed — a click would start a
       third run. Hold that banner back until the replay settles. */
    const REPLAY_HOLD_MS = 120_000;
    let replayHeldUntil = 0;
    const replayedIds = new Set<string>();
    const settleReplay = () => { replayHeldUntil = 0; replayedIds.clear(); };
    const offFlush = ws.onFlush((replayed) => {
      const prompts = replayed.filter((m): m is PromptMessage => m.type === 'prompt');
      if (prompts.length === 0) return;
      const last = prompts[prompts.length - 1];
      prompts.forEach((m) => { if (m.clientMessageId) replayedIds.add(m.clientMessageId); });
      replayHeldUntil = Date.now() + REPLAY_HOLD_MS;
      setNotifications((prev) => prev.filter((n) => n.id !== 'unanswered-message'));
      // The prompt's own chat: the user may have switched chats since sending it.
      const processingId = last.conversationId || ws.conversationId || null;
      processingConvoRef.current = processingId;
      setProcessingConversationId(processingId);
      setIsProcessing(true);
      resetProcessingTimeoutRef.current?.();
    });
    /* The backend had already COMMITTED this prompt (backend#917: an id only
       counts once the prompt is accepted for execution, so a copy that died
       before running is run again, not reported here). Its turn lives in the
       session that took it, which may not be this socket's:
       - a brand-new chat: adopt the conversation it created, exactly as a live
         conversation_created would, so the user can reach it;
       - still running (the backend waits for the original to finish starting
         before answering): re-handshake bound to that chat so the backend
         re-attaches this tab to the running turn (session_resume);
       - finished: stop showing Thinking and read the chat back — show the
         saved reply, or offer Send again if the newest row is still this
         user message with nothing after it. */
    const offPromptDuplicate = ws.on('prompt_duplicate' as any, (msg: any) => {
      const m = msg as { clientMessageId?: string; conversationId?: string | null; active?: boolean };
      if (!m.clientMessageId || !replayedIds.has(m.clientMessageId)) return;
      replayedIds.delete(m.clientMessageId);
      if (replayedIds.size === 0) replayHeldUntil = 0;
      const id = m.conversationId || null;
      const wasNewChat = !currentConvoIdRef.current;
      if (id && wasNewChat) {
        ws.setConversationId(id);
        ws.queueReplay({ type: 'conversation_created', conversationId: id } as WSMessage);
        ws.flushReplay();
      }
      if (m.active) {
        /* Re-handshake bound to the chat even when this socket already named
           it: it authenticated before the original turn was live (the backend
           answers only once the original has finished starting), so it was
           not attached to it then and nothing of that turn streams here. */
        if (id) {
          ws.disconnect();
          void ws.connect(id).catch(() => { /* the reconnect loop takes over */ });
        }
        return;
      }
      if (id) messagesCacheRef.current.delete(id);
      // Thinking for a different chat is not this duplicate's to clear.
      if (processingConvoRef.current && id && processingConvoRef.current !== id) return;
      clearProcessingTimeout();
      setIsProcessing(false);
      setIsProcessActive(false);
      processingConvoRef.current = null;
      setProcessingConversationId(null);
      msgs.clearStreamingState();
      if (!id || currentConvoIdRef.current !== id) return;
      void conversationsApi.get(id).then((result) => {
        if (currentConvoIdRef.current !== id) return;
        const rows = (result?.messages ?? []) as Array<{ id: string; role: string; content: string; created_at?: string }>;
        const last = rows[rows.length - 1];
        if (!last) return;
        if (last.role === 'user') {
          showUnansweredBannerRef.current?.(last.content);
        } else if (last.role === 'assistant' && !messagesRef.current.some((mm) => mm.id === last.id)) {
          msgs.setMessages((prev) => [...prev, {
            id: last.id,
            role: 'assistant',
            content: last.content,
            timestamp: last.created_at ? new Date(last.created_at).getTime() : Date.now(),
            restored: true,
          }]);
        }
      }).catch(() => { /* the reply is in the chat on its next load */ });
    });

    // Message handlers
    let didRestoreConvo = false;
    /* True once the restored chat's messages actually loaded. A reconnect
       re-runs the restore until then — see the 'connected' handler. */
    let restoredConvoLoaded = false;
    const offConnected = ws.on<ConnectedMessage>('connected', (connected) => {
      // Per-tier PostHog project and environment tag: the PHP loader reads them
      // before init, falling back to the key it was rendered with.
      applyAnalyticsTier(connected);
      setWorkspaceAdmission(null);
      setConnectionStatus('connected');
      serverReadyRef.current = true;
      if (pendingAgentRef.current) { ws.switchAgent(pendingAgentRef.current); pendingAgentRef.current = null; }
      sendGetMoodboards();
      // Auth succeeded — hand the auth_error path its one-shot recovery back so
      // a token that expires later in this same (long-lived) tab self-heals too.
      authRetriedRef.current = false;
      mcpResyncTriedRef.current = false;
      /* And give the reconnect loop back, whichever of the two things took it:
         a page that opened on the reconnect screen holding a stale flag, or a
         rejection earlier in this tab. The license just answered for itself, so
         from here a dropped socket is a dropped socket again. */
      ws.resumeReconnect();
      // Request notification permission on first connect
      requestNotificationPermission();
      // Setup MCP on connect
      ws.setupMcp();
      // PostHog: SDK 5s after auth (the array.js parse blocks the main thread; keep it
      // out of the connect window). No-op when analytics is switched off.
      schedulePostHogLoad();

      // Restore active conversation tab after page refresh (once only).
      // savedConvo was read above from sessionStorage before connect().
      if (savedConvo && !didRestoreConvo) {
        didRestoreConvo = true;
        openConversationTabRef.current(savedConvo.id, savedConvo.title);
        restoreSavedConversation(savedConvo.id);
      } else if (savedConvo && !restoredConvoLoaded) {
        /* The parallel REST restore below failed (dev backend restarting,
           tunnel down) — the socket coming up means the backend is reachable
           again, so try once more instead of leaving the chat blank. */
        restoreSavedConversation(savedConvo.id);
      }
    });

    const offMcpComplete = ws.on<McpSetupCompleteMessage>('mcp_setup_complete', () => {
      ws.markMcpSucceeded();
      ws.resetMcpSetup();
      // The page and its session agree about the site again: the next separate
      // mismatch (a later workspace change) gets its own recovery.
      clearMismatchGuard(safeSessionStorage());
      // A successful (re)setup clears any stale MCP error banner left over from
      // a transient reconnect failure that has now recovered.
      setError((prev) => (prev && (/MCP/i.test(prev) || prev === translate('errors.mcpSetupFailed')) ? null : prev));
    });

    // Composio reload protocol — backend acknowledges that .mcp.json was
    // rewritten and Claude was cycled. Flip the banner to "ready" and
    // schedule auto-dismiss.
    const offComposioReady = ws.on<{ type: 'composio_reload_ready'; toolkit: string; displayName?: string; ok: boolean; error?: string }>(
      'composio_reload_ready',
      (msg) => {
        if (!msg.ok) {
          console.warn('[Composio] reload failed:', msg.error);
          setPendingMcpReload(null);
          return;
        }
        setPendingMcpReload((prev) =>
          prev && prev.slug === msg.toolkit ? { ...prev, phase: 'ready' } : prev,
        );
      },
    );

    // MCP setup error. If MCP already worked once this session, this is almost
    // always a transient reconnect re-setup (socket dropped while the tab was
    // backgrounded and 'connected' re-ran setupMcp). retryMcpSetupSilently()
    // re-sends with backoff and returns true so we suppress the banner — the
    // user shouldn't see an error just for pausing. Only a first-ever failure,
    // or one that keeps failing past the retry budget, surfaces the banner.
    const offMcpError = ws.on<McpSetupErrorMessage>('mcp_setup_error', (msg) => {
      ws.resetMcpSetup();

      /* "Site ID does not match authenticated session": the workspace behind
       * this install changed while the tab was open (the site was transferred,
       * or a different key was connected), so the site id this page loaded with
       * is not the one its session belongs to. Retrying cannot fix that and a
       * banner over a dead chat is no help. Reload once to pick up fresh
       * identity (PHP shows the reconnect screen itself when the stored licence
       * is refused); if the mismatch is still there, drop to the reconnect
       * screen, exactly as a revoked licence does. See services/siteIdentity. */
      if (isSiteIdentityMismatch(msg)) {
        const next = nextMismatchRecovery(safeSessionStorage());
        console.warn('[MCP] Site identity mismatch — ' + (next === 'reload' ? 'reloading once' : 'showing the reconnect screen'));
        // Stop the reconnect loop BEFORE dropping the socket (its close is what
        // schedules the next attempt, and each attempt mints a token).
        ws.suspendReconnect();
        ws.disconnect();
        if (next === 'reload') {
          reloadPage();
          return;
        }
        setError(translate('errors.authFailed'));
        setConnectionStatus('error');
        setLicenseInvalid(true);
        try { sessionStorage.setItem('ewb-license-invalid', '1'); } catch { /* ignore */ }
        return;
      }

      /* The backend has no MCP key for this site, or the one it holds is being
       * rejected — and it cannot fix that from its side. The plugin's resync
       * endpoint requires a WordPress admin session, and the backend's only
       * machine credential for reaching a site IS the key in question, so it
       * asks the page instead. This page has the session.
       *
       * One attempt per connection. The resync either lands the key or it does
       * not, and repeating it would spin: setup fails, we resync, setup fails
       * again. The second failure falls through to the ordinary handling below
       * and says so.
       */
      if (msg.action === 'resync' && !mcpResyncTriedRef.current) {
        mcpResyncTriedRef.current = true;
        console.warn('[MCP] Backend has no usable key — asking this site to re-send it:', msg.reason);
        // ?resync=true runs forceMcpResync() in the plugin, which POSTs the
        // stored key to /api/license/register-mcp. Then re-run the handshake.
        void wpRestFetch('/mcp-debug?resync=true')
          .catch((err) => {
            console.warn('[MCP] Resync request failed:', err);
          })
          .then(() => {
            ws.resetMcpSetup();
            ws.setupMcp();
          });
        return;
      }

      if (ws.retryMcpSetupSilently()) {
        console.warn('[MCP] Setup error (reconnect) — retrying silently:', msg.error);
        return;
      }
      console.warn('[MCP] Setup error:', msg.error);
      setError(msg.error || translate('errors.mcpSetupFailed'));
    });

    // Auth error — the backend refused our connection token.
    const offAuthError = ws.on<AuthErrorMessage>('auth_error', (msg) => {
      /* Give up: the license really is gone (revoked, site removed, key
         deleted). Show LicenseOnboarding so the user can revalidate, and
         persist it so a reload goes straight there (no app-greeting flash). */
      const surfaceLicenseScreen = () => {
        setError(msg.message || translate('errors.authFailed'));
        setConnectionStatus('error');
        setLicenseInvalid(true);
        try { sessionStorage.setItem('ewb-license-invalid', '1'); } catch { /* ignore */ }
        /* Stop reconnecting BEFORE dropping the socket, in that order: the
           close this triggers is what schedules the next attempt, and every
           attempt renews the connection token over REST first. Without this the
           reconnect screen sat there issuing a token mint plus a handshake
           every few seconds, forever, against a license that is gone. */
        ws.suspendReconnect();
        ws.disconnect();
      };

      /* But FIRST assume the far likelier cause: the token simply expired.
         wposConfig.token is minted at page load and dies after ~15 minutes,
         while the tab stays open for hours — so any reconnect after that window
         (sleep, deploy, dropped wifi) arrives with a dead token and used to
         bounce a perfectly licensed site to "Time to reconnect". Mint a fresh
         one (force = skip PHP's cache, which may be holding the same dead
         token) and retry the handshake once. Only if THAT is rejected too, or
         no token can be minted at all, is the license actually the problem. */
      if (authRetriedRef.current) {
        surfaceLicenseScreen();
        return;
      }
      authRetriedRef.current = true;
      setConnectionStatus('reconnecting');
      // Drop the socket first: disconnect() detaches onclose, so the service's
      // own backoff loop can't race us into a second handshake with the token
      // we already know is dead.
      ws.disconnect();
      ws.renewToken(true)
        .then((token) => {
          if (!token) {
            surfaceLicenseScreen();
            return;
          }
          return ws.connect(currentConvoIdRef.current || undefined).catch(() => {
            /* Connect failed for network reasons, not auth — the service's
               reconnect backoff takes it from here with the fresh token. */
          });
        })
        .catch(() => surfaceLicenseScreen());
    });

    // Helper: check if an incoming message belongs to the currently viewed conversation.
    // If the processing conversation differs from the viewed one, skip UI updates
    // (the backend saves results to DB; user will see them when switching back).
    const isForCurrentConvo = () => {
      const processing = processingConvoRef.current;
      const viewing = currentConvoIdRef.current;
      // Each chat has its own socket: an event from a socket that belongs to a
      // different chat than the one on screen is never drawn, whatever the refs say.
      const socketOwner = ws.conversationId;
      if (socketOwner && viewing && socketOwner !== viewing) return false;
      // Nothing tracked: the socket's own chat is the only thing its events can belong to.
      // Without this, a late tool/thinking event from another chat's socket was drawn
      // into whichever chat happened to be open.
      if (!processing) {
        const owner = ws.conversationId;
        return !owner || !viewing || owner === viewing;
      }
      if (processing === viewing) return true;
      // Processing a different conversation than we're viewing — skip
      return false;
    };

    // Processing timeout helper — resets a 120s safety timer (PROCESSING_TIMEOUT_MS).
    // If no stream_event, tool_use, tool_result, or result arrives within 120s,
    // auto-clear processing state so the user isn't stuck.
    //
    // EXCEPTION: while any tool call is still in flight (tool_use received
    // but no matching tool_result yet), defer firing the error and arm the
    // timer again. MCP tool calls like ewb-widgets-core update can take
    // several minutes (multi-widget update), and the backend stays silent
    // between dispatch and completion. Without this exemption the user
    // sees a spurious "Response timed out" banner while the assistant is
    // actively working — exactly the bug captured in image copy 3.png.
    const PROCESSING_TIMEOUT_MS = 120_000;
    const activeToolIds = new Set<string>();
    const resetProcessingTimeout = () => {
      /* Activity just arrived — if a previous timer fire had set the
         "Response timed out" banner and we're now receiving real
         work, the banner is by definition stale. Wipe it so the user
         doesn't see a red "timed out" warning over a live response.
         Only clears the timeout-specific banner; MCP/auth/exit-code
         errors leave timeoutErrorActiveRef false and survive here. */
      if (timeoutErrorActiveRef.current) {
        timeoutErrorActiveRef.current = false;
        setError(null);
      }
      if (processingTimeoutRef.current) clearTimeout(processingTimeoutRef.current);
      processingTimeoutRef.current = setTimeout(() => {
        if (!processingConvoRef.current) return;
        /* A dead socket can't be "still working": without this check an in_progress
           todo (or a tool whose result was lost with the connection) re-arms the
           timer forever and the chat hangs until a hard refresh. */
        if ((activeToolIds.size > 0 || hasActiveTodosRef.current) && ws.isConnected) {
          // Still working — a tool is in-flight OR a TODO task is in_progress
          // (the "N running" the user sees). The backend can stay silent for a
          // while during long ops / cold-tunnel waits, so keep waiting and
          // re-arm rather than falsely flag "Response timed out" (#570).
          resetProcessingTimeout();
          return;
        }
        const timedOutConvo = processingConvoRef.current;
        /* ISS-1833: if the newest row of the chat on screen is still the user's
           own unanswered message, show the persistent "wasn't answered / Send
           again" banner INSTEAD of the transient timeout error. The error
           banner owns the single banner slot (it would replace this one) and
           clears on reconnect, which left the message with nothing on screen. */
        const last = messagesRef.current[messagesRef.current.length - 1];
        const unansweredText = (!currentConvoIdRef.current || currentConvoIdRef.current === timedOutConvo)
          && last && last.role === 'user' && last.steerState !== 'delivered' && last.steerState !== 'queued'
          && typeof last.content === 'string' && last.content
          ? last.content : null;
        messagesCacheRef.current.delete(processingConvoRef.current);
        endPendingSteers();
        markAttention(processingConvoRef.current, 'error');
        if (unansweredText) {
          showUnansweredBannerRef.current?.(unansweredText);
        } else {
          setError(translate('errors.responseTimedOut'));
          timeoutErrorActiveRef.current = true;
        }
        setIsProcessing(false);
        setIsProcessActive(false);
        processingConvoRef.current = null;
        setProcessingConversationId(null);
        msgs.clearStreamingState();
      }, PROCESSING_TIMEOUT_MS);
    };
    // C2: expose this watchdog to sendMessage so it doesn't hand-roll a weaker timer.
    resetProcessingTimeoutRef.current = resetProcessingTimeout;
    const clearProcessingTimeout = () => {
      if (processingTimeoutRef.current) {
        clearTimeout(processingTimeoutRef.current);
        processingTimeoutRef.current = null;
      }
      /* Wipe the in-flight tool set when the processing run ends — otherwise
         a stale ID from a previous turn could indefinitely defer the next
         turn's timeout. */
      activeToolIds.clear();
    };

    const offStreamEvent = ws.on<StreamEventMessage>('stream_event', (msg) => {
      /* A chat the user is not viewing starts a question tool: flag it as waiting. */
      const awayEv = msg.event as { type?: string; content_block?: { type?: string; name?: string } } | undefined;
      if (awayEv?.type === 'content_block_start' && awayEv.content_block?.type === 'tool_use'
        && INTERACTIVE_TOOL_NAMES.has(awayEv.content_block.name ?? '') && !isForCurrentConvo()) {
        const awayId = processingConvoRef.current;
        if (awayId) { askedWhileAwayRef.current.add(awayId); markAttention(awayId, 'question'); }
      }
      // Reset timeout on any stream activity — including thinking_delta.
      // Extended thinking IS real progress (Claude can think 3+ min on complex tasks).
      resetProcessingTimeout();
      // Real model output starting — drop any "Recovering session…" / "Loading tools…"
      // label set by a prior processing_stage event. Token deltas take over from here.
      setProcessingStage(null);
      // Real tokens are flowing — kill the "Setting up connection…" banner if
      // process_active never fired (some MCP-less paths skip it entirely).
      // This handler runs on EVERY stream token, so guard the array rebuild:
      // `filter` always returns a NEW array, which would re-render every
      // notifications consumer on every token even when there's nothing to
      // remove. Returning `prev` unchanged when the banner isn't present lets
      // React bail out of the re-render (Object.is on the same reference).
      setNotifications((prev) =>
        prev.some((n) => n.id === 'prompt-queued')
          ? prev.filter((n) => n.id !== 'prompt-queued')
          : prev,
      );
      if (!isForCurrentConvo()) return;
      // Handle subagent stream events
      if (msg.parent_tool_use_id) {
        const { event } = msg;
        if (event.type === 'content_block_delta' && event.delta?.type === 'text_delta' && event.delta.text) {
          msgs.pushSubagentLog(msg.parent_tool_use_id, {
            timestamp: Date.now(),
            level: 'text',
            message: event.delta.text,
          });
        }
        return;
      }
      msgs.handleStreamEvent(msg);
    });

    const offToolUse = ws.on<ToolUseMessage>('tool_use', (msg) => {
      resetProcessingTimeout(); // Activity received
      /* Track this tool as in-flight — keeps the processing timeout from
         firing spuriously while a long MCP/agent tool is still running.
         Cleared when the matching tool_result arrives (below) or when
         processing ends (offResult / offError / clearProcessingTimeout). */
      if (msg.tool?.id) activeToolIds.add(msg.tool.id);
      if (!isForCurrentConvo()) {
        /* A chat the user is not viewing asked a question: flag it now (hand),
           and remember it so its end-of-turn result is not reported as done. */
        const awayId = processingConvoRef.current;
        if (awayId && msg.tool && INTERACTIVE_TOOL_NAMES.has(msg.tool.name)
          && (msg.tool.status === 'running' || msg.tool.status === 'pending' || msg.tool.status === 'permission_required')) {
          askedWhileAwayRef.current.add(awayId);
          markAttention(awayId, 'question');
        }
        return;
      }
      /* Stash the MCP call's input so the completion banner can name WHAT
         happened ("Page “Home” updated") — tool_result carries the name and
         the payload but not the input. Recorded BEFORE the subagent
         early-return: a tool a subagent ran is still work this task did, and
         its failure still has to reach the user. */
      if (msg.tool?.id && isMcpTool(msg.tool.name)) {
        mcpInputsRef.current.set(msg.tool.id, { name: msg.tool.name, input: msg.tool.input });
      }
      if (msg.tool?.parent_tool_use_id) {
        msgs.pushSubagentLog(msg.tool.parent_tool_use_id, {
          timestamp: Date.now(),
          level: 'tool',
          message: msg.tool.displayName || msg.tool.name,
          toolName: msg.tool.name,
          toolStatus: 'running',
        });
        return;
      }
      msgs.handleToolUse(msg);

      // When a plan lands (TodoWrite), surface the Tasks notch so the user can
      // see what's running — but DON'T auto-expand the right panel anymore.
      // Atif: a task starting should not yank the right panel open; the produced
      // page/widget preview still opens on completion (run-completion effect),
      // which is the moment the panel is actually useful. Un-collapsing the
      // Tasks notch is enough to surface activity without taking over the view.
      if (msg.tool?.name === 'TodoWrite') {
        setTasksCollapsed(false);
      }

      // Auto-open the artifact preview the moment a Read/Write/Edit tool
      // starts, so the user sees the file as it streams in instead of
      // having to click the tool row after it finishes. Mirrors the
      // tool_result allowlist (markdown/html/image/code/csv/pdf/text) and
      // the same workspace-path strip — only the trigger moved earlier.
      if (msg.tool?.name) {
        const FILE_TOOLS = new Set([
          'Read', 'Write', 'Edit', 'MultiEdit', 'NotebookEdit',
          'mcp__workspace-tools__edit_workspace_file',
          'mcp__workspace-tools__write_workspace_file',
          'mcp__workspace-tools__read_workspace_file',
        ]);
        if (FILE_TOOLS.has(msg.tool.name)) {
          const input = (msg.tool.input || {}) as Record<string, unknown>;
          const filePath = (input.file_path || input.path) as string | undefined;
          if (filePath) {
            const stripped = filePath.replace(/^\/?workspace\//, '').replace(/^\/+/, '');
            if (stripped) {
              const { kind } = classifyArtifact(stripped);
              // #475: don't auto-open file previews mid-run (the agent reading/
              // writing files must not drive the visible panel).
              // '.md' (markdown) is intentionally NOT auto-opened: a freshly-
              // written workspace .md fails to load in the viewer (#141). The
              // user opens it manually via the workspace-path link instead.
              const allowKinds = ['html', 'image', 'code', 'csv', 'pdf', 'text'];
              if (allowKinds.includes(kind) && !isRunningRef.current) {
                openArtifactPreview(stripped, { auto: true });
              }
            }
          }
        }
      }
    });

    const offToolResult = ws.on<ToolResultMessage>('tool_result', (msg) => {
      resetProcessingTimeout(); // Activity received
      if (msg.partial) {
        if (isForCurrentConvo()) msgs.handleToolResult(msg);
        return; // Progress retains the in-flight marker and has no completion side effects.
      }
      /* Clear the in-flight marker so the processing timeout can fire
         normally once everything is idle. */
      if (msg.toolId) activeToolIds.delete(msg.toolId);
      if (!isForCurrentConvo()) return;

      /* ── MCP call validation ──────────────────────────────────────────────
         A tool_result arriving is NOT proof the work happened. MCP servers
         routinely answer with a 200 carrying an error envelope
         ({"success":false}, {"error":"…"}, "Error: …") while the transport
         `isError` flag stays unset — that is exactly the silent failure this
         path exists to catch. Validate here, tally per-turn, and let the
         run-settle effect fold the tally into ONE terminal banner. */
      const stashed = msg.toolId ? mcpInputsRef.current.get(msg.toolId) : undefined;
      const mcpName = stashed?.name || msg.tool_name || '';
      if (isMcpTool(mcpName)) {
        const { ok, detail } = validateToolResult(mcpName, msg.result, msg.isError);
        const idx = mcpCallsRef.current.findIndex((r) => r.id === msg.toolId);
        const record: McpCallRecord = {
          id: msg.toolId,
          name: mcpName,
          input: stashed?.input,
          outcome: ok ? 'ok' : 'failed',
          detail,
        };
        // Guard against a replayed tool_result (WS reconnect) double-counting
        // the same call into "N changes applied".
        if (idx >= 0) mcpCallsRef.current[idx] = record;
        else mcpCallsRef.current.push(record);
        if (msg.toolId) mcpInputsRef.current.delete(msg.toolId);
      }

      if (msg.parent_tool_use_id) {
        msgs.pushSubagentLog(msg.parent_tool_use_id, {
          timestamp: Date.now(),
          level: msg.isError ? 'error' : 'success',
          message: msg.tool_name || translate('notify.toolCompleted'),
          toolName: msg.tool_name,
          toolStatus: msg.isError ? 'error' : 'success',
        });
        return;
      }
      msgs.handleToolResult(msg);

      // Refresh an open Playbook as soon as its proposal tool has saved.
      // This does not depend on the later activity card mounting.
      const completedToolName = mcpName || msg.tool_name || '';
      if (!msg.isError && /(^|__)playbook_(propose|note_session)$/.test(completedToolName)) {
        void playbookStore.refresh();
      }

      // Auto-trigger widget preview on widget mutation tool results
      const toolName = msg.tool_name || '';
      if (!msg.isError && (toolName.includes('ewb-widgets') || toolName.includes('mcp__wpos'))) {
        // Tools that modify a widget's visual output — should trigger/refresh preview
        const PREVIEW_TRIGGERS = [
          // v2 surface (mcp__wpos__*): widget_open and the other reads are absent on purpose.
          'widget_save', 'widget_create', 'widget_edit', 'widget_publish',
          'get_widget', 'create_widget', 'update_widget',
          'update_widget_html', 'update_widget_css', 'update_widget_js',
          'patch_widget_html', 'patch_widget_css', 'patch_widget_js',
          'replace_in_widget_template',
          'update_widget_controls', 'update_widget_datasource',
          'sync_widgets', 'activate_draft',
          'rollback_widget_revision',
          'import_widget', 'import_bundle',
          'duplicate_widget', 'clone_widget', 'toggle_widget',
        ];
        // Extract the tool suffix: mcp__ewb-widgets__create_widget → create_widget
        const toolSuffix = toolName.split('__').pop() || '';
        if (!PREVIEW_TRIGGERS.includes(toolSuffix)) return;

        /* Tools that mint a BRAND-NEW widget (vs. editing one in place). A new
           widget isn't on any page yet, so we must focus the widget itself —
           never "reload the page in context" — and always surface it (the user
           explicitly asked to create it, so showing the result is expected, not
           a yank away from what they were reading). */
        const CREATION_TOOLS = [
          'widget_create', 'create_widget', 'duplicate_widget', 'clone_widget',
          'import_widget', 'import_bundle',
        ];
        const isCreation = CREATION_TOOLS.includes(toolSuffix);

        try {
          let widgetId: number | null = null;
          let widgetName: string | undefined;

          // Try to extract widget_id from the tool result
          const data = JSON.parse(msg.result);
          if (data.widget_id) {
            widgetId = data.widget_id;
            widgetName = data.name;
          } else if (data.id && data.templates) {
            // get_widget response shape
            widgetId = data.id;
            widgetName = data.name;
          }
          // sync_widgets returns { details: [{ action, id, name }] }
          else if (data.details && Array.isArray(data.details)) {
            const synced = data.details.find((d: { action: string; id?: number; name?: string }) =>
              d.action === 'created' || d.action === 'updated'
            );
            if (synced?.id) {
              widgetId = synced.id;
              widgetName = synced.name;
            }
          }
          // Some servers nest the widget: { widget: { id, name, ... } }
          else if (data.widget && (data.widget.id || data.widget.widget_id)) {
            widgetId = data.widget.id ?? data.widget.widget_id;
            widgetName = data.widget.name;
          }

          /* create_widget (and the other creation tools) confirm with the new
             widget's identity — name, ID, block reference, structure, styling —
             but not necessarily a `widget_id` key or `templates` blob. Accept a
             bare numeric `id` as the new widget id for creation results so the
             preview can render it. Scoped to creation tools to avoid misreading
             an unrelated `id` field from some other tool's payload. */
          if (!widgetId && isCreation) {
            const bareId = data.id ?? data.widget_id ?? data.widget?.id;
            if (bareId != null && Number.isFinite(Number(bareId))) {
              widgetId = Number(bareId);
              widgetName = widgetName ?? data.name ?? data.widget?.name;
            }
          }

          // Fallback: many tools (patch_*, update_*_html/css/js, update_controls)
          // don't return widget_id in the success response — look it up from the
          // tool's input parameters which are stored in the message tools array
          if (!widgetId && msg.toolId) {
            const allMessages = msgs.messagesRef.current;
            for (let i = allMessages.length - 1; i >= 0; i--) {
              const tool = allMessages[i].tools?.find((t: { id: string }) => t.id === msg.toolId);
              if (tool?.input) {
                const input = tool.input as Record<string, unknown>;
                if (input.widget_id) {
                  widgetId = Number(input.widget_id);
                  widgetName = input.widget_name as string | undefined;
                  break;
                }
              }
            }
          }

          if (widgetId) {
            const config = window.wposConfig ?? window.wpchatNext;
            const siteUrl = config?.siteUrl || '';
            const ajaxUrl = siteUrl + '/wp-admin/admin-ajax.php';
            /* Fresh cache-bust timestamp every time so consecutive creations /
               updates each remount the iframe (the WidgetPreviewPanel keys on
               previewUrl) — guarantees the preview always shows the latest. */
            const nextWidgetPreview = {
              widgetId,
              widgetName,
              previewUrl: `${ajaxUrl}?action=ewb_chat_widget_preview&widget_id=${widgetId}&_t=${Date.now()}`,
            };

            // In-place EDIT while a page preview is showing: keep the user in
            // page context and just reload the page so the change shows where
            // it lives. Creation never takes this branch — a brand-new widget
            // isn't on that page yet, so we focus the widget itself instead.
            if (!isCreation && activeRightPanelRef.current === 'page-preview' && latestPagePreview()) {
              // Cache-bust by bumping a non-URL reloadKey — the iframe `src` stays
              // a bare URL so customer sites that PHP-fatal on unknown query
              // params or `?_t=`/`#_wpc_t=` iframe context don't break.
              // Mid-run the reload is PARKED (ISS-1189): reloading on every
              // widget edit is exactly what made the preview flicker under the
              // user; it happens once, on the completion reveal.
              const base = latestPagePreview()!;
              if (!followerOwnsEdit(toolName, stashed?.input)) {
                applyOrDeferPagePreview({
                  ...base,
                  reloadKey: (base.reloadKey ?? 0) + 1,
                });
              }
              // Also update widget preview state in background (for switching later)
              setWidgetPreview(nextWidgetPreview);
            } else {
              setWidgetPreview(nextWidgetPreview);
              /* The empty "New tab" launcher is where the panel lands after the
                 user closes the Preview tab — it's a placeholder, not something
                 they're reading, so a freshly produced widget preview SHOULD
                 take it over (otherwise closing Preview once permanently breaks
                 auto-open until the user re-opens it by hand). */
              const onEmptyLauncher = activeRightPanelRef.current === 'new-tab';
              /* Surface the preview. A creation is an explicit user request, so
                 always switch to it (acceptance: "no manual refresh / preview
                 always shows the latest created widget"). The launcher exception
                 covers the post-close case above. In-place edits otherwise respect
                 the suppression rule so a background update doesn't yank the user
                 out of a markdown/doc they're reading. setActiveRightPanel to
                 'widget-preview' also un-masks it past any stale pagePreview (see
                 RightPanel's preview-tab precedence). */
              // #475: defer to completion during a run; otherwise the original
              // surface rules (creation / launcher / collapsed / not-reading).
              surfaceOrDeferPreview(
                'widget-preview',
                isCreation || onEmptyLauncher || rightPanelCollapsedRef.current || !shouldSuppressAutoOpen(),
              );
            }
          }
        } catch { /* result may not be JSON */ }
      }

      // MCP-UI widget preview (Path B): the upstream MCP server declares
      // a renderable widget via `_meta.ui.resourceUri` on the tool's
      // definition. WIDGET_PREVIEW_TOOLS is the registry of tools we know
      // serve widgets; on a hit, the Preview panel switches to
      // 'widget-embed' which sets up @mcp-ui/client AppRenderer.
      //
      // URL_PREVIEW_TOOLS (Path A fallback) is for tools that don't ship
      // a widget but still return a renderable public URL. Tools never
      // appear in both — widget always wins. URL fallback survives for
      // future non-MCP-UI servers (e.g. Notion docs).
      if (!msg.isError) {
        type WidgetExtractor = (data: unknown, toolInput: Record<string, unknown>) =>
          | { serverId: string; toolName: string; toolInput: Record<string, unknown>; title: string; source: string }
          | null;
        const WIDGET_PREVIEW_TOOLS: Record<string, WidgetExtractor> = {
          'mcp__jotform__display_form': (data, toolInput) => {
            if (!data || typeof data !== 'object') return null;
            const d = data as { created_questions?: unknown };
            const questions = Array.isArray(d.created_questions) ? d.created_questions : [];
            const title = typeof questions[0] === 'string' && questions[0] ? questions[0] : 'Jotform Form';
            return {
              serverId: 'jotform',
              toolName: 'display_form',
              toolInput,
              title,
              source: 'jotform',
            };
          },
        };

        const widgetExtractor = WIDGET_PREVIEW_TOOLS[toolName];
        if (widgetExtractor) {
          /* Dedup: tool_results can re-fire on WS reconnect (message
           * replay) — we already have a panel mounted for this same
           * tool_id, no need to remount it. Stops the flicker loop. */
          if (msg.toolId && msg.toolId === lastWidgetToolIdRef.current) {
            return;
          }
          try {
            const data = JSON.parse(msg.result);
            /* Look up the original tool input — display_form needs form_id
             * to re-call. Walks tools history same way the widget-preview
             * branch above does. */
            let toolInput: Record<string, unknown> = {};
            if (msg.toolId) {
              const allMessages = msgs.messagesRef.current;
              for (let i = allMessages.length - 1; i >= 0; i--) {
                const tool = allMessages[i].tools?.find((t: { id: string }) => t.id === msg.toolId);
                if (tool?.input) {
                  toolInput = tool.input as Record<string, unknown>;
                  break;
                }
              }
            }
            const embed = widgetExtractor(data, toolInput);
            if (embed) {
              /* openedAt derived from toolId so the panel's useEffect
               * only re-runs for *different* tool calls, not replays. */
              const openedAt = msg.toolId
                ? Number.parseInt(msg.toolId.replace(/[^a-f0-9]/gi, '').slice(0, 12), 16) || Date.now()
                : Date.now();
              lastWidgetToolIdRef.current = msg.toolId || null;
              setWidgetEmbed({
                ...embed,
                fullToolName: toolName,
                /* CSP lookup happens inside WidgetEmbedPanel via listTools.
                 * Stored as null here — populated downstream. */
                csp: null,
                openedAt,
              });
              surfaceOrDeferPreview(
                'widget-embed',
                rightPanelCollapsedRef.current || !shouldSuppressAutoOpen(),
              );
            }
          } catch { /* result not JSON — ignore */ }
        } else {
          /* URL-only fallback: tools that return a renderable public URL
           * but don't ship an MCP-UI widget. Registry kept open for future
           * Notion / Linear / etc. consumers. */
          type EmbedExtractor = (data: unknown) => { url: string; title: string; source: string } | null;
          const URL_PREVIEW_TOOLS: Record<string, EmbedExtractor> = {
            /* (empty for now — Jotform graduated to widget rendering above) */
          };
          const extractor = URL_PREVIEW_TOOLS[toolName];
          if (extractor) {
            try {
              const data = JSON.parse(msg.result);
              const embed = extractor(data);
              if (embed) {
                setExternalEmbed({ ...embed, openedAt: Date.now() });
                surfaceOrDeferPreview(
                  'external-embed',
                  rightPanelCollapsedRef.current || !shouldSuppressAutoOpen(),
                );
              }
            } catch { /* result not JSON — ignore */ }
          }
        }
      }

      // Behavior-mutating tools: if the iframe preview panel is already open,
      // bust its cache so the user sees the change immediately. Don't OPEN a
      // panel — only refresh an existing one. Covers snippets and options
      // which affect rendered output without touching post_content.
      if (!msg.isError && pagePreviewRef.current) {
        const REFRESH_ON_MUTATION_BY_SERVER: Record<string, string[]> = {
          'ewb-snippets': ['toggle_snippet', 'sync_snippets', 'update_snippet', 'delete_snippet', 'create_snippet'],
          'wp-mcp':       ['set_option', 'set_options', 'update_option', 'update_options'],
        };
        // splitToolName folds split names (wp-mcp-core…) back to the base server.
        const { server: mcpServer, suffix } = splitToolName(toolName);
        const refreshTools = REFRESH_ON_MUTATION_BY_SERVER[mcpServer];
        // A sync the follower tracks (sync_snippets) is outlined and refreshed
        // by it already; parking a reload too would reload the page twice.
        if (refreshTools && refreshTools.includes(suffix) && !followerOwnsEdit(toolName, stashed?.input)) {
          // Parked during a run so the user's open page isn't reloaded out from
          // under them on every snippet/option toggle (ISS-1189).
          const base = latestPagePreview()!;
          applyOrDeferPagePreview({
            ...base,
            reloadKey: (base.reloadKey ?? 0) + 1,
          });
        }
      }

      // Auto-trigger artifact preview when Claude touches a workspace file.
      // Mirrors the page-preview / widget-preview auto-open below: same
      // pattern of "tool finished successfully → open the corresponding
      // viewer panel". Looks up the tool's input via msgs.messagesRef
      // because the tool_result message itself only carries the result.
      //
      // Reads + writes share one allowlist (markdown/html/image/code/csv/
      // pdf/text). Earlier the read path skipped 'code' to avoid panel
      // flapping when Claude scans config files in the background, but
      // theme/snippet workflows surface tokens.css / theme.json as primary
      // outputs — the user wants those to open just like writes do.
      if (!msg.isError && msg.toolId) {
        const WRITE_TRIGGERS = new Set([
          'Write', 'Edit', 'MultiEdit', 'NotebookEdit',
          'mcp__workspace-tools__edit_workspace_file',
          'mcp__workspace-tools__write_workspace_file',
        ]);
        const READ_TRIGGERS = new Set(['Read']);
        const isWrite = WRITE_TRIGGERS.has(toolName);
        const isRead = READ_TRIGGERS.has(toolName);
        if (isWrite || isRead) {
          try {
            const allMessages = msgs.messagesRef.current;
            let filePath: string | undefined;
            for (let i = allMessages.length - 1; i >= 0; i--) {
              const tool = allMessages[i].tools?.find((t: { id: string }) => t.id === msg.toolId);
              if (tool?.input) {
                const input = tool.input as Record<string, unknown>;
                filePath = (input.file_path || input.path) as string | undefined;
                if (filePath) break;
              }
            }
            if (filePath) {
              const stripped = filePath.replace(/^\/?workspace\//, '').replace(/^\/+/, '');
              if (stripped) {
                const { kind } = classifyArtifact(stripped);
                // Mirror the write allowlist on reads — CodeRenderer
                // handles `.css/.js/.php/...` (kind: 'code') just fine, so
                // reading a tokens.css or theme.json should auto-open the
                // panel exactly like writing one does.
                // '.md' (markdown) is intentionally NOT auto-opened: a freshly-
                // written workspace .md fails to load in the viewer (#141). The
                // user opens it manually via the workspace-path link instead.
                const allowKinds = ['html', 'image', 'code', 'csv', 'pdf', 'text'];
                // #475: don't let the agent's file reads/writes drive the panel
                // mid-run — only auto-open when idle.
                if (allowKinds.includes(kind) && !isRunningRef.current) {
                  openArtifactPreview(stripped, { auto: true });
                }
              }
            }
          } catch { /* tool input may be malformed — silently skip auto-open */ }
        }
      }

      // ── Live-refresh the Files panel when the AGENT creates a file ──────
      // The Files panel's workspace tree + WP-media list only refetch once
      // per session (see useWorkspaceFiles / useSiteMedia), so a file the
      // agent writes or uploads mid-conversation stayed invisible until a
      // full page reload. Fire the matching refresh — plus a delayed repeat
      // to cover backend disk / WP-REST cache lag — on the relevant tool
      // completions, mirroring how a user upload injects into the panel.
      if (!msg.isError) {
        const toolSuffix2 = toolName.split('__').pop() || '';
        const WORKSPACE_WRITE_TOOLS = new Set([
          'Write', 'Edit', 'MultiEdit', 'NotebookEdit',
          'write_workspace_file', 'edit_workspace_file',
        ]);
        const MEDIA_CREATE_TOOLS = new Set([
          'wp_upload_media', 'generate_site_media',
        ]);
        const wroteWorkspaceFile = WORKSPACE_WRITE_TOOLS.has(toolSuffix2);
        const createdMedia =
          MEDIA_CREATE_TOOLS.has(toolSuffix2)
          || toolName.includes('fal-images')
          || toolName.includes('gemini-media')
          || toolName.includes('imagine-art')
          // Fallback: any tool whose result carries a fresh WP attachment.
          || (typeof msg.result === 'string' && msg.result.length < 200000
              && /wp_attachment_id|"(media|attachment)_id"|\/wp-content\/uploads\//.test(msg.result));
        if (wroteWorkspaceFile) {
          invalidateWorkspaceFilesCache();
          [1500, 4000].forEach((d) => setTimeout(invalidateWorkspaceFilesCache, d));
        }
        if (createdMedia) {
          refreshSiteMedia();
          setTimeout(refreshSiteMedia, 2000);
        }
      }

      // Auto-trigger page preview on page/post mutation tool results
      if (!msg.isError && (toolName.includes('wp-mcp') || toolName.includes('mcp__wpos'))) {
        const PAGE_PREVIEW_TRIGGERS = [
          // v2 surface: widget_place answers { page_id, preview_url }; wp_api_write is handled below
          'widget_place',
          // Only tools that CHANGE a page. Read-only `get_page` is deliberately
          // absent: the agent reads other pages for builder detection / style
          // reference, and that page used to become the completion preview.
          'create_page', 'update_page', 'duplicate_page',
          'convert_to_elementor',
          'add_element', 'remove_element', 'clear_page_elements',
          'gb_set_page_content', 'gb_add_block', 'gb_remove_block',
          'gb_add_widget_to_page',
          // Posts (and any CPT/product wp_create_post can produce) surface in
          // the same preview iframe — their REST response returns a public
          // `url` via get_permalink, so they auto-open + auto-expand a
          // collapsed right panel exactly like pages do.
          'wp_create_post', 'wp_update_post',
          'wp_api_write',
        ];
        const pageSuffix = toolName.split('__').pop() || '';
        if (PAGE_PREVIEW_TRIGGERS.includes(pageSuffix)) {
          try {
            const data0 = JSON.parse(msg.result);
            // wp_api_* wraps the REST object in { ok, data }: unwrap it and map `link` to `url`.
            const data = data0 && data0.ok !== undefined && data0.data && typeof data0.data === 'object' && !Array.isArray(data0.data)
              ? { ...data0.data, url: data0.data.link ?? data0.data.url }
              : data0;
            // Extract page URL from various response formats
            const pageUrl = data.url || data.preview_url;
            const pageId = data.page_id || data.id || data.new_page_id || data.post_id || data.new_post_id;
            const pageTitle = data.title;

            if (pageUrl) {
              // Strip any legacy cache-buster the agent may have echoed back —
              // we reload via reloadKey now, src stays a bare URL.
              const cleanUrl = pageUrl
                .replace(/[?&]_t=\d+/, '')
                .replace(/#_wpc_t=\d+$/, '');
              // Shown and followed live — the section swap already did it.
              if (followerOwnsEdit(toolName, stashed?.input, cleanUrl)) return;
              const prev = latestPagePreview();
              const nextReloadKey = prev && prev.url === cleanUrl
                ? (prev.reloadKey ?? 0) + 1
                : 0;
              /* Mid-run this only PARKS the page (ISS-1189) — a page the agent
                 just created is an empty shell and the user's current preview
                 must not jump to it until the run is done. */
              applyOrDeferPagePreview({
                url: cleanUrl,
                pageId,
                title: pageTitle,
                reloadKey: nextReloadKey,
              });
              /* Surface the preview. Opening/creating/updating a page is an
                 explicit user request, so when the preview tab was closed
                 (right panel sitting on the empty "New tab" launcher) still
                 auto-open it — otherwise the page silently loads behind the
                 launcher and the user has to click Preview by hand. Mirrors
                 the widget-preview launcher exception above. In-place updates
                 otherwise respect suppression so a background change doesn't
                 yank the user out of a markdown/doc they're reading. */
              const onEmptyLauncher = activeRightPanelRef.current === 'new-tab';
              // A collapsed panel can't be a doc the user is reading, so it
              // always opens; otherwise respect the suppression rules. #475:
              // during a run this defers to the completion open instead.
              surfaceOrDeferPreview(
                'page-preview',
                rightPanelCollapsedRef.current || onEmptyLauncher || !shouldSuppressAutoOpen(),
              );
            }
          } catch { /* result may not be JSON */ }
        }
      }
    });

    const offResult = ws.on<ResultMessage>('result', (msg) => {
      settleReplay();
      // The resumed turn is over; never re-apply its snapshot over the final row.
      pendingResumeRef.current = null;
      lastResultAtRef.current = Date.now();
      setCarriedTodos(null);
      clearProcessingTimeout();
      const processing = processingConvoRef.current;
      const viewing = currentConvoIdRef.current;

      // Clear cache for the completed conversation — DB now has the full response
      if (processing) {
        messagesCacheRef.current.delete(processing);
      }

      const compactTurn = compactTurnRef.current;
      compactTurnRef.current = false;
      if (compactTurn) {
        // The compaction's own (empty) result: it has no reply to finalize.
        // A missing compact_result (older backend) still ends the spinner.
        setIsCompacting(false);
      } else if (processing === viewing || !processing) {
        // Viewing the conversation that just finished — update UI normally
        msgs.handleResult(msg);
      }
      if (processing && viewing && processing !== viewing) {
        /* A closing message that asks something leaves the chat waiting for the
           user (hand), not finished (done) — and has no "Task completed" banner. */
        const closing = (msg as { content?: string }).content;
        if (askedWhileAwayRef.current.delete(processing) || extractAskBlock(closing) || extractNumberedQuestion(closing) || endsWithQuestion(closing)) {
          markAttention(processing, 'question');
        } else {
          markAttention(processing, 'done');
          backgroundOutcomeRef.current.set(processing, { status: 'completed', message: translate('notify.taskCompleted') });
        }
      }
      // Always clear processing state regardless of which convo we're viewing
      setIsProcessing(false);
      setIsProcessActive(false);
      setProcessingStage(null);
      processingConvoRef.current = null;
      setProcessingConversationId(null);
      /* Completion is not a Codex delivery receipt: an in-flight steer can
         still be acknowledged after settlement. Mark unmatched messages
         unconfirmed; a late receipt can resolve the exact client message ID. */
      settleSteer(undefined, (msg as { provider?: string }).provider === 'codex' ? 'unconfirmed' : 'delivered', processing ?? viewing);
      // Settlement also discards fallback texts; ambiguous inputs are not replayed.

      // Mark browser preview as inactive — keeps last frame visible but no reconnect
      setBrowserPreview((prev) => prev ? { ...prev, inactive: true } : null);

      // Notify user when work is done (only if tab is not focused) — with
      // copy that tells the truth when the turn ended because the agent is
      // waiting on a clarifying answer, not because the task is finished.
      if (document.hidden) {
        const finished = processing ?? viewing;
        const waiting = finished === viewing ? isWaitingForUserInput(msgs.messagesRef.current) : null;
        notifyWorkComplete(waiting, finished, openConversationFromNotification);
        // The question widget (AskUserQuestion) can commit to state just after this
        // result fires, so the first read says "done". Re-read once it has settled and
        // swap the tick for the hand if the chat is really waiting on the person.
        if (finished === viewing && waiting === false) {
          window.setTimeout(() => {
            if (document.hidden && currentConvoIdRef.current === finished && isWaitingForUserInput(msgs.messagesRef.current)) {
              showBrowserTabStatus('question');
            }
          }, 700);
        }
      }
    });

    const offError2 = ws.on<ErrorMessage>('error', (msg) => {
      const admission = workspaceAdmissionStatus(msg);
      if (admission) {
        setWorkspaceAdmission(admission);
        if (!admission.retryable) ws.suspendReconnect();
        return;
      }
      // Non-fatal control-message errors must never tear down the chat turn.
      // Fire-and-forget messages (e.g. `message_feedback` from a like/dislike)
      // can hit a backend that doesn't recognise the type — older/mismatched
      // deploys reply `Unknown message type: …`. That's unrelated to the active
      // run, so swallow it: no red "Report issue" banner, and crucially no
      // teardown of processing/streaming state (which would abort an in-flight
      // turn just because the user clicked 👍/👎). (kanban #803)
      if (typeof msg.message === 'string' && /unknown message type/i.test(msg.message)) {
        console.warn('[WS] Ignoring non-fatal backend error:', msg.message);
        return;
      }
      /* "Not authenticated" (index.js's `if (!ws.authenticated)` branch, exact
         string, never `auth_error`) fires only from a same-connection race: a
         non-auth message (e.g. the auto-scan's queued prompt replaying on
         reconnect) is dispatched by the server's `ws.on('message', async …)`
         handler before the PREVIOUS 'auth' message's own async handler
         (awaiting the token/license lookup) has set `ws.authenticated = true`
         — both fire from the same event loop tick, so there's no ordering
         guarantee between them. A genuine auth failure is a DIFFERENT message
         type (`auth_error`) with a different string, and closes the socket —
         this one doesn't. Harmless and self-healing (the socket is already
         authenticated a moment later), so no red banner / turn teardown,
         same as the "unknown message type" case above. */
      if (typeof msg.message === 'string' && /^not authenticated$/i.test(msg.message.trim())) {
        console.warn('[WS] Ignoring non-fatal backend error:', msg.message);
        return;
      }
      const failedConversation = processingConvoRef.current ?? currentConvoIdRef.current;
      if (failedConversation) markAttention(failedConversation, 'error');
      if (failedConversation && failedConversation !== currentConvoIdRef.current) {
        backgroundOutcomeRef.current.set(failedConversation, {
          status: 'failed',
          message: typeof msg.message === 'string' && msg.message.trim() ? msg.message : translate('notify.taskFailed'),
        });
      }
      endPendingSteers();
      clearProcessingTimeout();
      if (processingConvoRef.current) {
        messagesCacheRef.current.delete(processingConvoRef.current);
      }
      // Credits-exhausted errors (e.g. sending a message with no credits left)
      // must NOT surface as a red banner — they belong to the blocking
      // <CreditsExhaustedModal>. Detect by message text, suppress the banner,
      // force the zero balance, and bump the nonce so the modal re-opens even
      // if the user had dismissed it (dismiss → send again → modal returns).
      const isCreditsError = typeof msg.message === 'string'
        && /run out of credits|out of credits|credits exhausted|upgrade your plan/i.test(msg.message);
      const isProviderKeyError = isProviderProblem(msg.code);
      if (isProviderKeyError) {
        dismissedIdsRef.current.delete('provider-key');
        setProviderKeyProblem(msg.code as ProviderProblemCode);
      } else if (isCreditsError) {
        setCredits((prev) => ({ credits: 0, plan: prev?.plan ?? '' }));
        setCreditsExhaustedNonce((n) => n + 1);
      } else {
        setError(msg.message);
      }
      setIsProcessing(false);
      setIsProcessActive(false);
      processingConvoRef.current = null;
      setProcessingConversationId(null);
      msgs.clearStreamingState();
      // The run died (e.g. backend "process appears stuck" after 10 min, or any
      // terminal error) without a clean result, so handleResult never fires and
      // the Tasks panel would stay stuck on "1 active · 1 running" forever
      // (kanban #735, tester repro). Clear it the same way a manual stop does
      // (#736) — the work isn't running anymore, so the stale running pill must
      // go. Credits-exhausted is excluded: that modal owns the screen and the
      // run may resume after a top-up.
      if (!isCreditsError) {
        setRunStopped(true);
      }
    });

    const offPermission = ws.on<PermissionRequestMessage>('permission_request', (msg) => {
      // If auto-allow tools is enabled, auto-approve immediately. NEVER for a
      // request held by the human-approval gate (msg.gate): money, irreversible
      // and outward-facing actions always show the prompt, whatever "Allow all"
      // was clicked earlier. The backend refuses an approval of such a request
      // that does not echo the prompt's nonce, so this is also enforced there.
      if ((autoAllowRef.current && (!msg.gate || autoAllowGatedRef.current)) || (sessionAllowAllRef.current && (!msg.gate || sessionAllowAllRef.current.gated))) {
        ws.sendPermissionResponse(msg.requestId, true, msg.gate?.nonce);
        return;
      }
      // A request that arrives while another prompt is open waits its turn
      // instead of replacing it (a replaced prompt is never answered).
      applyPermissionState(enqueuePermission(permissionStateRef.current, {
        requestId: msg.requestId,
        tool: msg.tool,
        input: msg.input,
        description: msg.description,
        ...(msg.gate ? { gate: msg.gate } : {}),
        ...(msg.inputTruncated ? { inputTruncated: true } : {}),
        ...(msg.refusal ? { refusal: msg.refusal } : {}),
      }));
    });

    // The backend gave up waiting (timeout = deny): close the prompt so a late
    // click cannot look like it did something.
    const offPermissionExpired = ws.on<PermissionExpiredMessage>('permission_expired', (msg) => {
      applyPermissionState(expirePermission(permissionStateRef.current, msg.requestId));
    });

    // Credits handlers
    const offCreditsInfo = ws.on<CreditsInfoMessage>('credits_info', (msg) => {
      // Preserve `total` (the plan allowance) — credits_info carries only the
      // balance, but an HTTP source may have already learned the real allowance.
      // A different licence/account (transfer, new key) invalidates the old peak.
      setCredits((prev) => {
        const changed = prev != null && prev.plan !== '' && prev.plan !== msg.plan;
        if (changed) creditBaselineRef.current = null;
        return { credits: msg.balance, plan: msg.plan, total: changed ? undefined : prev?.total };
      });
      const supply = parseAgentSupply(msg.supply);
      if (supply) setAgentSupply(supply);
      // credits_info only arrives after a SUCCESSFUL license auth, so the
      // license is confirmed working — clear any persisted "invalid" flag (e.g.
      // from a stale session or a transient earlier auth_error) so we don't
      // strand the user on LicenseOnboarding.
      setLicenseInvalid(false);
      try { sessionStorage.removeItem('ewb-license-invalid'); } catch { /* ignore */ }
    });

    const offCreditConsumed = ws.on<CreditConsumedMessage>('credit_consumed', (msg) => {
      setCredits((prev) => prev ? { ...prev, credits: msg.newBalance } : null);
    });

    // Stamp the per-turn credit figure onto the latest assistant message so the
    // settled "Worked for…" row can show how many credits the turn consumed.
    // `mode: 'add'` accumulates the incremental credits_deducted events;
    // `mode: 'set'` lets credits_reconciled overwrite with the final figure.
    const stampTurnCredits = (amount: number, mode: 'add' | 'set') => {
      if (!Number.isFinite(amount)) return;
      msgs.setMessages((prev) => {
        for (let i = prev.length - 1; i >= 0; i--) {
          if (prev[i].role === 'assistant') {
            const m = prev[i];
            const stats = (m.metadata?.stats as MessageStats) || {};
            const creditsUsed = mode === 'add' ? (stats.creditsUsed || 0) + amount : amount;
            // The effort this turn ran at, shown beside its credits (ISS-1644).
            const effort = stats.effort ?? effortRef.current ?? undefined;
            return [
              ...prev.slice(0, i),
              { ...m, metadata: { ...m.metadata, stats: { ...stats, creditsUsed, ...(effort ? { effort } : {}) } } },
              ...prev.slice(i + 1),
            ];
          }
        }
        return prev;
      });
    };

    const offCreditsDeducted = ws.on<CreditsDeductedMessage>('credits_deducted', (msg) => {
      setCredits((prev) => prev ? { ...prev, credits: msg.newBalance } : null);
      stampTurnCredits(msg.creditsUsed, 'add');
    });

    const offCreditsReconciled = ws.on<CreditsReconciledMessage>('credits_reconciled', (msg) => {
      setCredits((prev) => prev ? { ...prev, credits: msg.newBalance } : null);
      stampTurnCredits(msg.finalCreditsUsed, 'set');
    });

    const offProviderKeyProblem = ws.on<ProviderKeyProblemMessage>('provider_key_problem', (msg) => {
      if (!isProviderProblem(msg.code)) return;
      dismissedIdsRef.current.delete('provider-key');
      setProviderKeyProblem(msg.code);
    });

    const offSupplyInfo = ws.on<SupplyInfoMessage>('supply_info', (msg) => {
      const supply = parseAgentSupply(msg.supply);
      if (supply) setAgentSupply(supply);
    });

    const offCreditsExhausted = ws.on<CreditsExhaustedMessage>('credits_exhausted', (msg) => {
      // Setting credits to the (zero) balance is enough to trigger the blocking
      // <CreditsExhaustedModal>. We deliberately DON'T setError() here anymore —
      // that surfaced a redundant red "Credits exhausted. Please upgrade your
      // plan." banner behind/under the modal. The modal is the single surface.
      //
      // IMPORTANT: seed a fresh CreditsInfo when `prev` is null. If the WS never
      // delivered `credits_info` first (e.g. the backend refuses to fully
      // connect because the account is out of credits — the UI stays stuck on
      // "Connecting…"), the old `prev ? … : null` left credits null forever, so
      // the modal never showed. Always set the zero balance so the modal fires.
      setCredits((prev) => ({ credits: msg.balance, plan: prev?.plan ?? '', total: prev?.total }));
      // Do NOT bump creditsExhaustedNonce here. This event also fires
      // passively while a turn is still finishing mid-flight (each failed
      // real-time credits_due deduction re-sends it, roughly every 1-2s
      // until the turn ends) — bumping on every one of those repeats would
      // force the modal back open seconds after the user explicitly closed
      // it, with nothing new having actually happened. The genuine "user
      // tried to send a NEW message and got rejected" case already bumps
      // the nonce independently via the accompanying NO_CREDITS `error`
      // message handler below (backend sends both together), so dismiss →
      // send again → modal returns still works exactly as intended.
      setIsProcessing(false);
      setIsProcessActive(false);
    });

    // Backend snapshotted the in-flight task list before killing the process
    // (credits hit zero mid-task) — remember it so the auto-resume effect can
    // fire the instant this conversation's balance goes positive again.
    const offTaskPaused = ws.on<TaskPausedMessage>('task_paused', (msg) => {
      setPausedTaskConversationId(msg.conversationId);
    });

    const offCreditRefunded = ws.on<CreditRefundedMessage>('credit_refunded', (msg) => {
      setCredits((prev) => prev ? { ...prev, credits: msg.newBalance } : null);
    });

    // Conversation created
    const offConvoCreated = ws.on<ConversationCreatedMessage>('conversation_created', (msg) => {
      if (msg.conversationId) {
        socketConversationRef.current = msg.conversationId;
        previewOwnerRef.current = msg.conversationId;
        setPreviewOwnerId(msg.conversationId);
        // The pending auto-scan's send just reached the backend and got a
        // real conversation — NOW it's safe to spend the site's one-and-
        // only scan (see autoScanPendingRef / persistSiteScanned).
        if (autoScanPendingRef.current) {
          autoScanPendingRef.current = false;
          persistSiteScanned(msg.conversationId);
        }
        // Update processingConvoRef with the server-assigned ID
        // (when user starts a new chat, processingConvoRef is null until server creates the conversation)
        if (!processingConvoRef.current) {
          processingConvoRef.current = msg.conversationId;
          setProcessingConversationId(msg.conversationId);
        }

        // Set conversation context immediately so currentConvoIdRef is correct
        // BEFORE the tab switch triggers selectConversation. This prevents
        // isForCurrentConvo() from dropping stream events during the transition.
        //
        // CRITICAL: also update currentConvoIdRef directly. selectConversationWithoutLoad
        // calls setCurrentConversation() which is a deferred React state update — the ref
        // is only refreshed on the next render. Stream events (especially message_start)
        // arriving in the same WS event-loop tick would otherwise see processingConvoRef
        // === newId but currentConvoIdRef === null, fail isForCurrentConvo(), and get
        // dropped. Without message_start the streaming assistant bubble is never created
        // and all subsequent text deltas are silently discarded.
        for (const [id, scope] of steerScopesRef.current) {
          if (scope === null) steerScopesRef.current.set(id, msg.conversationId);
        }
        currentConvoIdRef.current = msg.conversationId;
        loadedFromCacheRef.current = msg.conversationId;
        selectConversationWithoutLoadRef.current(msg.conversationId);

        // Convert Home tab → conversation tab (Issue #3).
        // When user sends first message from Home, the backend creates a conversation.
        // We need to convert the active Home tab so switching away & back preserves it.
        // C4: read the optional `title` off a minimal local type once instead
        // of scattered `(msg as any)` casts.
        const m = msg as { title?: string };
        const currentTab = tabsRef.current.find((t) => t.id === activeTabIdRef.current);
        if (currentTab && currentTab.type === 'home') {
          const title = m.title || 'Chat';
          openConversationTabRef.current(msg.conversationId, title);
        }

        // Persist for page refresh recovery
        const title = m.title || 'Chat';
        saveActiveConversation(msg.conversationId, title);

        if (!convos.currentConversation) {
          // Reload conversations list to pick up the new one
          convos.loadConversations();
        }
      }
    });

    // Smart title update — backend sends this after Haiku generates a context-aware title
    const offTitleUpdated = ws.on<ConversationTitleUpdatedMessage>('conversation_title_updated', (msg) => {
      if (msg.conversationId && msg.title) {
        // Apply it locally first so the sidebar updates even when the row
        // isn't in the loaded page yet or the reload fails; then reload to
        // pick up anything else that changed (title already saved by the
        // backend — no need for a PATCH call).
        convos.applyTitle(msg.conversationId, msg.title);
        convos.loadConversations();

        // Update tab label if this conversation has an open tab
        const tab = tabsRef.current.find(
          (t) => t.type === 'conversation' && t.conversationId === msg.conversationId
        );
        if (tab) {
          updateTabLabel(tab.id, msg.title);
        }

        // Persist for page refresh recovery
        if (msg.conversationId === convos.currentConversation?.id) {
          saveActiveConversation(msg.conversationId, msg.title);
        }
      }
    });

    // Follow-up suggestions — contextual next-step chips after AI response
    const offFollowUp = ws.on<FollowUpSuggestionsMessage>('follow_up_suggestions', (msg) => {
      // Only show if user is still viewing the conversation that generated them
      if (msg.conversationId && msg.suggestions?.length > 0) {
        const viewingId = currentConvoIdRef.current || convos.currentConversation?.id;
        if (msg.conversationId === viewingId) {
          setFollowUpSuggestions(msg.suggestions);
        }
      }
    });

    // Agent
    const offAgentSwitched = ws.on<AgentSwitchedMessage>('agent_switched', (msg) => {
      if (msg.agent) {
        setCurrentAgent({
          id: msg.agent.id,
          name: msg.agent.name,
          description: msg.agent.description,
          icon: msg.agent.icon,
        });
      }
    });

    const offCurrentAgent = ws.on<CurrentAgentMessage>('current_agent', (msg) => {
      if (msg.agent) {
        setCurrentAgent({
          id: msg.agent.id,
          name: msg.agent.name,
          description: msg.agent.description,
          icon: msg.agent.icon,
        });
      }
    });

    // Usage
    const offUsageUpdate = ws.on<UsageUpdateMessage>('usage_update', (msg) => {
      const nextUsage: UsageData = {
        lastRequest: {
          inputTokens: msg.inputTokens,
          outputTokens: msg.outputTokens,
          cacheCreationTokens: msg.cacheCreationTokens,
          cacheReadTokens: msg.cacheReadTokens,
          totalCostUsd: msg.totalCostUsd,
          durationMs: msg.durationMs,
          durationApiMs: msg.durationApiMs,
        },
        sessionTotals: msg.sessionTotals,
        streamingOutputTokens: 0,
        contextWindow: msg.contextWindow,
        maxOutputTokens: msg.maxOutputTokens,
        model: msg.model,
      };
      setUsage(nextUsage);
      lastContextWindowRef.current = { contextWindow: msg.contextWindow, maxOutputTokens: msg.maxOutputTokens, model: msg.model };
      // Cache so the bar survives a refresh — keyed to whichever conversation
      // this turn belongs to (the live id inside the WS handler closure).
      const cid = currentConvoIdRef.current;
      if (cid) {
        try { localStorage.setItem(usageStorageKey(cid), JSON.stringify(nextUsage)); } catch { /* quota/full — non-fatal */ }
      }
    });

    const offUsageStreaming = ws.on<UsageStreamingMessage>('usage_streaming', (msg) => {
      // Each assistant message carries the context it was sent with, so track it
      // here too. usage_update only arrives when the whole turn ends, which left
      // the bar frozen at the previous turn's value for an entire agentic run —
      // one prod chat read 6% while the CLI auto-compacted at 168k tokens.
      const contextTokens = (msg.inputTokens || 0)
        + (msg.cacheCreationTokens || 0)
        + (msg.cacheReadTokens || 0);
      setUsage((prev) => {
        if (prev) {
          return {
            ...prev,
            streamingOutputTokens: msg.outputTokens,
            sessionTotals: contextTokens > 0
              ? { ...prev.sessionTotals, totalInputTokens: contextTokens }
              : prev.sessionTotals,
          };
        }
        // First task of a new chat: no usage_update has landed yet, so the meter
        // would stay empty until the task ends. Start it from the last known window.
        const known = lastContextWindowRef.current;
        if (!known || contextTokens <= 0) return null;
        return {
          lastRequest: null,
          sessionTotals: { totalInputTokens: contextTokens, totalOutputTokens: msg.outputTokens, totalCost: 0 },
          streamingOutputTokens: msg.outputTokens,
          contextWindow: known.contextWindow,
          maxOutputTokens: known.maxOutputTokens,
          model: known.model,
        };
      });
    });

    // Compacting
    const offCompacting = ws.on<CompactingMessage>('compacting', (msg) => {
      // A manual compaction keeps its spinner until compact_result says how it
      // went; the runtime's own active:false can arrive first.
      if (!msg.active && compactTurnRef.current) return;
      setIsCompacting(msg.active);
    });

    // Outcome of a compaction (manual or automatic) — see compactOutcome().
    const offCompactResult = ws.on<CompactResultMessage>('compact_result', (msg) => {
      const outcome = compactOutcome(msg);
      if (outcome.ok) {
        setCompactSummary(outcome.summary);
        if (outcome.postTokens != null) {
          const post = outcome.postTokens;
          setUsage((prev) => {
            if (!prev) return prev;
            const next = { ...prev, sessionTotals: { ...prev.sessionTotals, totalInputTokens: post } };
            const cid = currentConvoIdRef.current;
            if (cid) {
              try { localStorage.setItem(usageStorageKey(cid), JSON.stringify(next)); } catch { /* non-fatal */ }
            }
            return next;
          });
        }
      } else {
        compactFailedRef.current = true;
        pushNotification({ id: 'compact-error', type: 'error', message: outcome.message, autoDismissMs: 6000 });
      }
      setIsCompacting(false);
    });

    const offRuntimeSelection = ws.on('runtime_selection', (msg) => {
      const frame = readRuntimeSelection(msg, currentConvoIdRef.current);
      if (!frame) return;
      const pickedDefault = pickerDefaultPendingRef.current;
      if (pickedDefault && frame.model === pickedDefault) {
        pickerDefaultPendingRef.current = null;
        const currentDefault = serverDefaultModelRef.current;
        if (currentDefault && !isCodexChoice(currentDefault) && currentDefault !== pickedDefault) ws.setDefaultModel(pickedDefault);
      }
      providerSupportRef.current = true;
      setProviderSupport(true);
      providerChoicesRef.current = frame.choices;
      setProviderChoices(frame.choices);
      // An unknown selected model is shown as unavailable, never relabelled
      // as whichever known model the picker happened to hold.
      setProviderModelUnavailable(frame.model === null);
      /* A Codex model the server no longer lists (retired, kill switch off) must
         not stay selected: fall back to the first listed model instead of
         sending messages that can only fail. */
      const listed = frame.model && isCodexChoice(frame.model) && frame.choices.length && !frame.choices.includes(frame.model)
        ? (frame.choices.find((c) => !isCodexChoice(c)) ?? frame.choices[0]) : frame.model;
      if (listed) setModelState(listed);
      setProviderSwitchPending(frame.pending);
      // Never offer levels for a model this build cannot name.
      const levels = frame.model ? frame.efforts : [];
      effortLevelsRef.current = levels;
      setEffortLevels(levels);
      setEffortState(levels.length ? frame.effort : null);
    });
    const offModelDefault = ws.on('model_default', (msg) => {
      const data = msg as unknown as { model?: string; persisted?: boolean };
      const next = toKnownChoice(data.model);
      if (data.persisted !== true || !next) {
        pushNotification({ id: 'default-model-not-saved', type: 'error',
          message: translate('errors.defaultModelNotSaved') });
        return;
      }
      serverDefaultModelRef.current = next;
      setServerDefaultModel(next);
      // Keep this browser's record in step with the account, as the legacy
      // adopt path does, so a rolled-back backend restores the same choice.
      if (toTier(next)) {
        savedClaudeModelRef.current = next;
        hasChosenModelRef.current = true;
        try { localStorage.setItem('wpchat_model', next); } catch {}
      }
    });
    const offRuntimeSelectionError = ws.on('runtime_selection_error', (msg) => {
      const data = msg as unknown as { conversationId: string | null; message?: string };
      if (data.conversationId !== currentConvoIdRef.current) return;
      pickerDefaultPendingRef.current = null; // rejected: the default stays as it was
      pushNotification({ id: 'provider-switch-error', type: 'error',
        message: data.message || translate('errors.providerChangeFailed') });
    });

    // Model set confirmation from backend
    const offModelSet = ws.on('model_set', (msg: any) => {
      // C4: read the one field off a minimal local type instead of poking
      // `msg.model as string` directly on an `any`.
      const data = msg as { model?: string; stored?: boolean; persisted?: boolean; provider?: string; runtimeOverride?: boolean; runtimeSelectionSupported?: boolean; defaultModel?: string; featureFlags?: unknown };
      setProviderFlags(readProviderFlags(data.featureFlags));
      const renegotiating = providerRenegotiateRef.current;
      providerRenegotiateRef.current = false;

      if (data.runtimeSelectionSupported) {
        providerSupportRef.current = true;
        setProviderSupport(true);
        // Null when absent or unknown: Settings then shows it as unavailable
        // rather than guessing (and never edits it through set_model).
        const nextDefault = toKnownChoice(data.defaultModel);
        serverDefaultModelRef.current = nextDefault;
        setServerDefaultModel(nextDefault);
        ws.getRuntimeSelection(socketConversationRef.current === undefined ? currentConvoIdRef.current : socketConversationRef.current);
        return; // The scoped runtime_selection frame is authoritative.
      }
      if (providerSupportRef.current && !renegotiating) return;
      if (providerSupportRef.current) {
        // First handshake after a reconnect lacks support: the backend was
        // rolled back. Drop the per-chat capabilities and take the legacy path.
        providerChoicesRef.current = null;
        setProviderChoices(null);
        setProviderSwitchPending(false);
        setProviderModelUnavailable(false);
        effortLevelsRef.current = [];
        setEffortLevels([]);
        setEffortState(null);
        serverDefaultModelRef.current = null;
        setServerDefaultModel(null);
      }
      providerSupportRef.current = false;
      setProviderSupport(false);

      /* The switch applied to this session but the account row wasn't written,
         so it reverts on the next connect. Say so — silently showing the new
         tier is how the picker and the engine drift apart. Only for a switch
         the user actually made: the same ack answers our handshake assert, and
         announcing "model changed" there would be untrue and would fire on
         every connect for an account whose row can't be written. */
      const wasUserSet = userSetModelPendingRef.current;
      userSetModelPendingRef.current = false;
      if (data.persisted === false && wasUserSet) {
        pushNotification({
          id: 'model-not-saved',
          type: 'error',
          message: translate('errors.modelNotSavedAsDefault'),
        });
      }

      /* Connect handshake. `stored: false` means the account has no saved
         preference, so the model the backend just named is the tier that will
         actually serve the next turn — its own fallback, not a setting anyone
         chose. Our initializer defaults to Balanced, so staying quiet here is
         exactly how the picker ended up reading "Balanced" for a session that
         was spawning Opus on every turn.

         Two different situations, and the difference matters:

         - This browser has a real saved choice (someone picked a tier here, but
           the account row is empty — the write failed, or the account was
           reset). Assert it: it is a decision, and it should be restored.
         - Nobody has chosen anything. Show what the server says will run, but
           do NOT send it back and do NOT save it. Writing it would turn this
           browser's initializer default into a durable account-wide setting
           that also outranks the agent floor — from that moment nobody would
           have chosen the account's model, and it would still be pinned.

         `stored` is absent on older backends, which only ever sent this message
         when they DID have a preference — so undefined means adopt.

         The branch itself lives in resolveModelHandshake (pure, tested); this
         only carries out the verdict. */
      const action = resolveModelHandshake(data, modelRef.current, hasChosenModelRef.current, savedClaudeModelRef.current);
      switch (action.type) {
        case 'assert':
          userSetModelPendingRef.current = true;
          wsRef.current?.setModel(action.model);
          break;
        case 'display':
          // Deliberately NOT written to localStorage: the next connect would
          // read it back as a choice and assert it, and a default nobody made
          // would become this account's durable setting.
          setModelState(action.model);
          break;
        case 'adopt':
          savedClaudeModelRef.current = action.model;
          setModelState(action.model);
          try { localStorage.setItem('wpchat_model', action.model); } catch {}
          hasChosenModelRef.current = true;
          break;
        case 'ignore':
          break;
      }
    });

    // Server shutdown notice — server is about to restart.
    // Set flag so the disconnect handler shows "Server restarting" instead of "Reconnecting".
    const offServerShutdown = ws.on('server_shutdown' as any, () => {
      serverRestartingRef.current = true;
      setConnectionStatus('restarting' as ConnectionStatus);
    });

    // Ticket response notification
    const offTicketResponse = ws.on('ticket_response' as any, (msg: any) => {
      // C4: read the (defensively snake/camel) fields off a minimal local type
      // once. The id fallback chain (ticketId → ticket_id → id) is preserved.
      const m = msg as { ticketTitle?: string; ticketId?: string | number; ticket_id?: string | number; id?: string | number };
      setTicketUnreadCount((c) => c + 1);
      setNotifications([
        {
          id: 'ticket-response',
          type: 'info',
          message: translate('notify.ticketReply', { title: m.ticketTitle || translate('notify.yourTicket') }),
          actionLabel: translate('notify.view'),
          onAction: () => {
            // Focus the specific ticket so SupportPanel opens that thread and
            // scrolls to the new reply (consume()/subscribe() in SupportPanel).
            // Backend field name varies; accept the common shapes defensively.
            const ticketId = m.ticketId ?? m.ticket_id ?? m.id;
            if (ticketId) ticketFocusBus.focus({ id: String(ticketId) });
            // Open + reveal the Support panel — handled by App's listener.
            window.dispatchEvent(new CustomEvent('open-support-tab'));
          },
          dismissible: true,
        },
      ]);
    });

    // Session resume
    const offSessionResume = ws.on<SessionResumeMessage>('session_resume', (msg) => {
      // Stale replay right after the turn finished: stay on "completed".
      if (msg.isProcessing && Date.now() - lastResultAtRef.current < 10000) return;
      // A resume for another chat (its socket just reconnected) must not paint its
      // tools and partial reply into the chat on screen.
      const viewingNow = currentConvoIdRef.current;
      if (msg.conversationId && viewingNow && msg.conversationId !== viewingNow) {
        if (msg.isProcessing) setConversationAttention((prev) => (prev[msg.conversationId as string] ? prev : { ...prev, [msg.conversationId as string]: 'running' }));
        return;
      }
      if (msg.isProcessing) noAutoPreviewRef.current = true;
      // A reload or second tab re-attaches to the running turn; it never aborts it.
      resumeHandler(msg);
    });
    const resumeHandler = (msg: SessionResumeMessage) => {
      if (msg.isProcessing) {
        /* The turn is still running, so any terminal banner already up is
           stale — retract it and re-arm so the run's real end fires its own. */
        runOutcomeFiredRef.current = false;
        setTaskOutcome(null);
        setIsProcessing(true);
        setIsProcessActive(true);
        setRunStopped(false);
        /* Key the run to its conversation exactly as sendMessage does. Without
           it the view that reloaded onto the running chat could not tell the
           run was its own, and the 60s watchdog was never re-armed. */
        const runConvoId = msg.conversationId || ws.conversationId || null;
        if (runConvoId) {
          processingConvoRef.current = runConvoId;
          setProcessingConversationId(runConvoId);
        }
        resetProcessingTimeoutRef.current?.();
      }
      if (msg.isCompacting) {
        setIsCompacting(true);
      }
      pendingResumeRef.current = { payload: msg, at: Date.now() };
      applySessionResume(msg);
    };

    // Plan created
    const offPlanCreated = ws.on<PlanCreatedMessage>('plan_created', (msg) => {
      if (msg.plan) {
        setPlans((prev) => {
          const exists = prev.some((p) => p.id === msg.plan.id);
          if (exists) return prev;
          return [...prev, {
            id: msg.plan.id,
            path: msg.plan.filename || '',
            content: msg.plan.content_preview || '',
            createdAt: new Date(msg.plan.created_at).getTime(),
          }];
        });
      }
    });

    // Page scraped
    const offPageScraped = ws.on<PageScrapedMessage>('page_scraped', (msg) => {
      setScrapedPages((prev) => {
        const exists = prev.some((p) => p.url === msg.url);
        if (exists) return prev;
        return [...prev, {
          url: msg.url,
          title: msg.title,
          path: msg.path,
          scrapedAt: Date.now(),
        }];
      });
    });

    const offScrapedPages = ws.on<ScrapedPagesMessage>('scraped_pages', (msg) => {
      if (msg.pages) {
        setScrapedPages(msg.pages.map((p) => ({
          url: p.url,
          title: p.title,
          path: p.path,
          scrapedAt: Date.now(),
        })));
      }
    });

    // Moodboard
    const offMoodboardUpdate = ws.on<MoodboardUpdateMessage>('moodboard_update', (msg) => {
      if (msg.moodboard) {
        /* Our load_moodboard is only sent while no board is shown, so a board
           here means a live update from the agent arrived meanwhile — keep it
           over the older saved copy. */
        if (msg.requested && moodboardRef.current) return;
        const next: Moodboard = {
          name: msg.moodboard.name,
          tone: msg.moodboard.tone,
          industry: msg.moodboard.industry,
          entries: msg.moodboard.entries.map((e) => ({
            id: e.id,
            type: e.type as any,
            data: e.data,
            created_at: e.created_at,
          })),
        };
        // Ahead of the render, so a moodboards_list handled in the same tick
        // doesn't load a saved copy over this live one.
        moodboardRef.current = next;
        setMoodboard(next);
      }
    });

    const offMoodboardsList = ws.on<MoodboardsListMessage>('moodboards_list', (msg) => {
      if (!moodboardListPendingRef.current) return;
      moodboardListPendingRef.current = 0;
      // Backend lists newest first.
      const latest = msg.moodboards?.[0]?.name;
      if (latest && !moodboardRef.current) ws.send({ type: 'load_moodboard', name: latest } as any);
    });

    const offMoodboardOpen = ws.on<MoodboardOpenMessage>('moodboard_open', () => {
      // #475: stays quiet during a run — moodboard is not the completion Preview.
      // The moodboard lives in the Branding kit.
      if (!isRunningRef.current) {
        setMoodboardOpenNonce((n) => n + 1);
        setActiveRightPanel('design-system');
      }
    });

    // Media Gallery
    const offMediaGalleryUpdate = ws.on<MediaGalleryUpdateMessage>('media_gallery_update', (msg) => {
      if (msg.gallery) {
        setMediaGallery({
          assets: msg.gallery.assets.map((a) => ({
            id: a.id,
            usage: a.usage,
            prompt: a.prompt,
            style: a.style,
            aspect_ratio: a.aspect_ratio,
            seed: a.seed,
            local_path: a.local_path,
            wp_url: a.wp_url,
            wp_attachment_id: a.wp_attachment_id,
            status: a.status,
          })),
          style_prompt_prefix: msg.gallery.style_prompt_prefix,
          theme_ref: msg.gallery.theme_ref,
        });
      }
    });

    const offMediaGalleryOpen = ws.on<MediaGalleryOpenMessage>('media_gallery_open', () => {
      // #475: stays quiet during a run — media gallery is not the completion Preview.
      if (!isRunningRef.current) setActiveRightPanel('media');
    });

    /* Preview page — the agent opened/navigated a page in its sandbox browser
       and the backend pushed us the resulting URL. We surface it in the
       RIGHT-PANEL preview (the iframe PagePreviewPanel) and auto-expand a
       collapsed panel, exactly like opening a widget/post does. (Previously
       this only set the small 172px browser-preview chip in the chat column
       and never touched the right panel, so "open this page" left a collapsed
       panel shut and the page hidden — the bug the user repeatedly hit.) */
    const offPreviewPage = ws.on<PreviewPageMessage>('preview_page', (msg) => {
      /* Navigation is not an edit. During a run the agent navigates for
         research (reference sites), screenshots and verification. None of
         those should become the page shown on completion; only pages the run
         actually edited (the wp-mcp mutation handler) are surfaced. */
      if (isRunningRef.current) return;
      // A chat the user is not viewing must not open its page in this one.
      if (!isForCurrentConvo()) return;
      // Edge: backend sent no usable URL (empty / non-string / whitespace).
      // Bail rather than blank the iframe with src="".
      const rawUrl = typeof msg?.url === 'string' ? msg.url.trim() : '';
      if (!rawUrl) return;
      // kanban #920 — defense-in-depth: the Preview tab must never show a
      // raw REST/JSON response even if a `preview_page` event somehow slips
      // through with one (the backend already filters these in hook.js, but
      // don't trust that alone — a raw wp-json/rest_route URL rendered in
      // the iframe reads as "the UI broke," not a real page).
      if (/\/wp-json\/|[?&]rest_route=/i.test(rawUrl)) return;
      // Strip any cache-buster the agent may have echoed back — we reload via
      // reloadKey, the iframe src stays a bare URL (some customer sites
      // PHP-fatal on unknown query params / fragments under iframe context).
      const cleanUrl = rawUrl
        .replace(/[?&]_t=\d+/, '')
        .replace(/#_wpc_t=\d+$/, '');

      const prev = latestPagePreview();
      const sameUrl = prev?.url === cleanUrl;

      // Edge: duplicate / streaming preview_page events for the page ALREADY
      // visible in the right panel. No-op so the iframe doesn't flicker-reload
      // on every event. (Page CONTENT edits reload through the
      // create/update/gb_* tool handlers, not this navigation event — so we
      // don't lose edit-refreshes by skipping here.)
      const alreadyVisible =
        activeRightPanelRef.current === 'page-preview' &&
        sameUrl &&
        !rightPanelCollapsedRef.current;
      if (alreadyVisible) return;

      // Keep the legacy browser-preview URL ref in sync so the
      // conversation-switch / go-home clears stay consistent.
      browserPreviewUrlRef.current = cleanUrl;

      /* (Re)point the right-panel preview at the page. Same URL (a re-open
         after the panel was closed/collapsed, or an agent re-navigation) bumps
         reloadKey so the iframe actually reloads; a different URL is a
         different page, so drop stale title/pageId/component metadata. */
      applyOrDeferPagePreview({
        url: cleanUrl,
        pageId: sameUrl ? prev?.pageId : undefined,
        title: sameUrl ? prev?.title : undefined,
        component: sameUrl ? prev?.component : null,
        reloadKey: sameUrl ? (prev?.reloadKey ?? 0) + 1 : 0,
      });

      /* Surface + auto-expand. A collapsed panel ALWAYS opens — the user asked
         to open something and a hidden panel can't be a doc they're reading.
         The empty "New tab" launcher is a neutral surface we take over (mirrors
         the page-tool handler). Otherwise respect suppression so a background
         navigation doesn't yank the user out of a doc/markdown they're reading
         (the preview state above still updates, so it's there when they look). */
      const onEmptyLauncher = activeRightPanelRef.current === 'new-tab';
      /* #927 — the Preview panel must NEVER auto-open while a task is still
         running: a page the agent navigated to mid-build is still an empty /
         half-rendered shell, so opening it now flashes a blank preview (QA:
         "preview will open after the task is complete, not before"). While a
         run is in flight we therefore ALWAYS defer — surfaceOrDeferPreview
         records the target and the run-completion effect opens it once the
         build is actually done. The pagePreview STATE was already updated
         above, so the finished page is ready to show the instant the run ends.
         Only when the run is IDLE do we honor the immediate-open intent (a
         collapsed / closed / empty-launcher panel expands right away); even
         then we still respect suppression so a background navigation doesn't
         yank the user out of a doc/markdown they're reading (#475). */
      const forceOpen =
        !isRunningRef.current &&
        (rightPanelCollapsedRef.current || onEmptyLauncher || !shouldSuppressAutoOpen());
      if (forceOpen) {
        setActiveRightPanel('page-preview');
        setRightPanelOpen(true);
        setRightPanelCollapsed(false);
      } else {
        surfaceOrDeferPreview('page-preview', false);
      }
    });

    // MCP status
    const offMcpStatus = ws.on<McpStatusMessage>('mcp_status', (msg) => {
      setMcpStatus({
        agentId: msg.agentId,
        configured: msg.configured,
        currentConfig: msg.currentConfig,
      });
    });

    // Processing stage — backend is in a long silent window (e.g. recovering
    // a stale --resume session). Surfaces a label in WaitingMessage so the
    // user knows we're working, not stuck.
    const offProcessingStage = ws.on('processing_stage' as any, (msg: any) => {
      // C4: minimal local type for the fields read below.
      const m = msg as { message?: string; stage?: string };
      // The backend emits processing_stage both as a one-off label update AND
      // as a periodic keep-alive (~every 15s) during long silent tool calls
      // where no stream_event/tool_use/tool_result flows. Treat it as activity
      // so the 120s watchdog above doesn't fire "Response timed out" while a
      // genuinely-running tool (e.g. a bulk widget sync) is mid-flight.
      resetProcessingTimeout();
      const label = (typeof m.message === 'string' && m.message)
        || ({
          recovering_session: translate('notify.stage.recoveringSession'),
          starting_container: translate('notify.stage.startingWorkspace'),
          loading_mcp_servers: translate('notify.stage.loadingTools'),
          spawning_claude: translate('notify.stage.starting'),
          awaiting_first_token: translate('notify.stage.thinking'),
        } as Record<string, string>)[m.stage ?? ''] || null;
      setProcessingStage(label);
    });

    /* Backend too old to know what a steer is (an older deployment — the
       plugin's api_url can point anywhere). Without this the instruction is
       simply lost: the user sees their message in the thread and the agent
       never hears about it. Re-send it as a normal prompt so it lands on the
       NEXT turn — degraded, but nothing disappears. The message is already in
       the list, so this sends over the wire only. */
    const offSteerUnsupported = ws.on('error' as any, (msg: any) => {
      const text = String(msg?.message ?? '');
      if (!/unknown message type:\s*steer/i.test(text)) return;
      /* One error frame per rejected steer, in order, so take the OLDEST
         pending text — the same FIFO assumption `steer_ack` settling makes. */
      const pending = pendingSteerTextsRef.current.shift() ?? null;
      /* Settle the matching bubble, not the whole backlog: with several steers
         in flight the others are still awaiting their own error frames, and
         clearing them all here would drop their pills while their text is
         still queued for rescue. */
      settleSteer(queuedSteerIdsRef.current[0], 'next_turn');
      if (!pending) return;
      console.warn('[wpos] backend does not support mid-run steering; falling back to a new turn');
      wsRef.current?.sendPrompt(pending.text, pending.files);
    });

    /* The backend has written the instruction to the live agent's stdin
       (#1290 A). One ack per steer, in order, so this settles the oldest
       still-queued message. This is the ONLY positive signal the user gets
       that a mid-run message actually reached the agent — without it a steer
       is indistinguishable from a message that went nowhere, which is exactly
       how the feature read before the pill existed. */
    const offSteerAck = ws.on('steer_ack' as any, (msg: any) => {
      const id = typeof msg?.clientMessageId === 'string' ? msg.clientMessageId : queuedSteerIdsRef.current[0];
      if (!id) return;
      const state = msg?.confirmed === false ? 'unconfirmed' : msg?.delivery === 'next_turn' ? 'next_turn' : 'delivered';
      settleSteer(id, state);
      pendingSteerTextsRef.current = pendingSteerTextsRef.current.filter(p => p.id !== id);
    });
    /* A steer replayed after a dead socket that the backend had already
       received (only its receipt was lost): it was not applied twice, and how
       the first copy fared is not known here, so say exactly that. */
    const offSteerDuplicate = ws.on('steer_duplicate' as any, (msg: any) => {
      const id = typeof msg?.clientMessageId === 'string' ? msg.clientMessageId : null;
      if (!id) return;
      settleSteer(id, 'unconfirmed');
      pendingSteerTextsRef.current = pendingSteerTextsRef.current.filter(p => p.id !== id);
    });
    const offSteerNotDelivered = ws.on('steer_not_delivered' as any, (msg: any) => {
      const id = typeof msg?.clientMessageId === 'string' ? msg.clientMessageId : queuedSteerIdsRef.current[0];
      if (!id) return;
      settleSteer(id, 'not_delivered');
      pendingSteerTextsRef.current = pendingSteerTextsRef.current.filter(p => p.id !== id);
    });

    const offPromptQueued = ws.on('prompt_queued' as any, (msg: any) => {
      // C4: minimal local type for the one field read below.
      const m = msg as { message?: string };
      setIsProcessing(true);
      /* Single-slot semantics — replace whatever banner is currently
         shown so a brand-new event always supersedes the previous
         (e.g. the stale "Your previous message wasn't answered…" sticks
         around until something new arrives, which is the bug we're
         fixing). */
      setNotifications([
        {
          id: 'prompt-queued',
          type: 'info',
          message: m.message || translate('notify.promptQueued'),
          dismissible: true,
        },
      ]);
    });

    // Unanswered message — previous message had no response (e.g., disconnected before reply)
    const offUnansweredMessage = ws.on('unanswered_message' as any, (msg: any) => {
      // C4: minimal local type for the one field read below.
      const m = msg as { message?: string; messageId?: string };
      if (Date.now() < replayHeldUntil) return;
      /* The backend calls it unanswered when the newest ROW is a user message,
         and a steer always is: it is written mid-run, while the reply it feeds
         was written on its first chunk and only upserted afterwards. So every
         run that took a mid-run correction ended with this banner claiming the
         correction went unanswered — with the answer sitting right there above
         it. A steered message is by definition one the agent was handed. */
      /* Two ways to recognise it, because the id match alone cannot be relied
         on: the backend sends a DB id (`msg_…`) while a live steer bubble still
         carries the client id it was created with (`user-<uuid>`), so on a plain
         WS reconnect — which is exactly when this banner fires — they are
         different id spaces and never match. The id lookup only starts working
         after a full history reload has replaced the local rows with DB ones.
         Falling back to "is the newest user row a steer" covers the live case.
         The authoritative fix is backend-side (backend#395: skip
         `unanswered_message` when the trailing user row has metadata.steered);
         this stays as belt-and-braces. */
      const known = m.messageId
        ? messagesRef.current.find((mm) => mm.id === m.messageId)
        : undefined;
      if (known?.steerState === 'delivered' || known?.steerState === 'queued') return;
      const lastUser = [...messagesRef.current].reverse().find((mm) => mm.role === 'user');
      if (lastUser?.steerState === 'delivered' || lastUser?.steerState === 'queued') return;
      if (m.message) showUnansweredBannerRef.current?.(m.message);
    });

    // Process active — backend has finished setting up MCP and is now
    // actually processing the queued prompt. Clear the "Setting up
    // connection. Your message will be processed momentarily." banner
    // here so it disappears as soon as real work begins, instead of
    // hanging around until the next event happens to overwrite it.
    const offProcessActive = ws.on('process_active', () => {
      setIsProcessActive(true);
      setNotifications((prev) => prev.filter((n) => n.id !== 'prompt-queued'));
    });

    // Process end
    const offProcessEnd = ws.on<ProcessEndMessage>('process_end', (msg) => {
      endPendingSteers();
      pendingResumeRef.current = null;
      clearProcessingTimeout();
      // Clear cache for the processing conversation — DB has final state
      const processingId = processingConvoRef.current;
      if (processingId) {
        messagesCacheRef.current.delete(processingId);
      }
      setIsProcessing(false);
      setIsProcessActive(false);
      processingConvoRef.current = null;
      setProcessingConversationId(null);
      msgs.clearStreamingState();
      // Belt-and-braces: drop the "Setting up connection…" banner here too.
      // process_active should normally have cleared it, but some flows skip
      // straight to process_end (instant/MCP-less replies), leaving the
      // banner stuck after the assistant already responded.
      setNotifications((prev) => prev.filter((n) => n.id !== 'prompt-queued'));
      // Non-zero exit is recoverable — surface a calm grey notice (not the
      // red error banner) nudging the user to resend. We set
      // `processNotice`; the derived-notifications effect (watching it)
      // renders the grey 'info' banner with id 'process-exit'. Driving it
      // through state (not an imperative push) keeps setNotifications(next)
      // in charge of clearing it, avoiding the old duplicate-stacking bug.
      //
      // Gated on processingId: only nudge when a response was actually in
      // flight when the process died. Backend lifecycle reaps (idle timers,
      // model/agent switches) also exit non-zero, and surfacing those made
      // the banner appear out of nowhere minutes after the last reply.
      // Resume is transparent on the next message, so an idle-state exit
      // carries no information for the user.
      if (msg.code && msg.code !== 0 && processingId) {
        setProcessNotice(translate('notify.sessionIdle'));
        // The process died before any deferred "Task completed" fire could
        // land — disarm it so it can't spuriously fire on a later, unrelated
        // turn once isProcessing/isStreaming next settle.
        pendingTaskCompletionRef.current = false;
      }
      /* No banner on clean process-exit. The "Task completed" toast is
         reserved for real task runs (TodoWrite-driven) and is fired by
         the todos-done effect above when the assistant's last streaming
         chunk lands. Plain Q&A responses shouldn't celebrate themselves,
         and the previous unconditional fire here was also misclassifying
         a manually-aborted run as a successful completion. */
    });

    // Restore active conversation from sessionStorage (survives page refresh).
    // This ensures the WebSocket session ID matches the pre-refresh session,
    // so the backend reuses the existing warm Claude process with full context.
    const targetConversation = socketConversationRef.current;
    const savedConvo = targetConversation === undefined ? loadActiveConversation()
      : targetConversation ? { id: targetConversation, title: '' } : null;
    const initialConvoId = savedConvo?.id || undefined;
    /* Load the restored chat's messages. Forget it only when the backend says
       it is gone; otherwise retry — the socket already carries its id, so the
       agent keeps the context either way, and a blank view over a live chat
       is what made it look forgotten. */
    const restoreSavedConversation = (id: string, attempt = 0): void => {
      convos.selectConversation(id).then(() => {
        restoredConvoLoaded = true;
      }).catch((err) => {
        if (isConversationGone(err)) {
          saveActiveConversation(null);
          return;
        }
        /* Keep trying while this is still the chat to restore. Giving up
           after a few seconds (the old cap was 3 tries, ~9s) left the saved
           id in sessionStorage, and ChatArea holds the chat invisible while a
           restore is pending — a blank/"loading" chat until a manual refresh,
           which is exactly what a slow or restarting dev backend produced.
           Stops as soon as the user moves to another chat or New task. */
        if (attempt < 30 && loadActiveConversation()?.id === id) {
          setTimeout(() => restoreSavedConversation(id, attempt + 1), Math.min(1500 * (attempt + 1), 10_000));
        }
      });
    };

    /* Kick off the REST fetch for the restored conversation IMMEDIATELY,
       in parallel with the WS connect — they are independent network
       calls (REST hits the conversations endpoint; WS connects to the
       agent gateway). Previously the conversation fetch was queued
       inside the WS 'connected' handler, which meant the user waited
       for: WS TCP+TLS handshake → WS auth → 'connected' event → REST
       round-trip → render. By parallelizing, messages can paint before
       the WS handshake even completes. `didRestoreConvo` flips here so
       the 'connected' handler's restore branch skips duplicate work. */
    if (savedConvo) {
      didRestoreConvo = true;
      openConversationTabRef.current(savedConvo.id, savedConvo.title);
      restoreSavedConversation(savedConvo.id);
    }

    if (resumed && takeId) {
      // Its run is still going: show it live again on the socket it never left.
      serverReadyRef.current = true;
      setConnectionStatus('connected');
      setIsProcessing(true);
      setIsProcessActive(true);
      processingConvoRef.current = takeId;
      setProcessingConversationId(takeId);
      ws.setConversationId(takeId);
      // Events from the time it was parked were dropped, so the run may have
      // gone quiet or died unseen: without a timer this "Thinking" never ends.
      resetProcessingTimeout();
      // Prompts that came in while it was parked (handlers are wired by now).
      ws.flushReplay();
    }
    // Connect (pass saved conversationId so auth message includes it)
    if (!resumed) setConnectionStatus('connecting');
    ws.connect(initialConvoId).catch(() => {
      setConnectionStatus('error');
    });
    /* One attempt only when the page opened on the reconnect screen. The
       attempt itself is worth making — the persisted flag can be stale (a
       transient auth_error from an earlier tab), and a successful auth is what
       clears it and lets the user back into the app (see credits_info) — but
       everything AFTER it is a retry against a license the backend has already
       refused, and each retry costs a token mint plus a handshake. Suspending
       here rather than before connect() is deliberate: connect() refuses while
       suspended, and this must not cancel the healing attempt, only its
       repeats. 'connected' lifts it again. */
    if (licenseInvalidAtMountRef.current) {
      ws.suspendReconnect();
    }

    return () => {
      offConnect();
      offDisconnect();
      offError();
      offFlush();
      offPromptDuplicate();
      offConnected();
      offMcpComplete();
      offMcpError();
      offAuthError();
      offStreamEvent();
      offToolUse();
      offToolResult();
      offResult();
      offError2();
      offPermission();
      offPermissionExpired();
      offCreditsInfo();
      offCreditConsumed();
      offCreditsDeducted();
      offCreditsReconciled();
      offCreditsExhausted();
      offProviderKeyProblem();
      offSupplyInfo();
      offTaskPaused();
      offCreditRefunded();
      offConvoCreated();
      offTitleUpdated();
      offFollowUp();
      offAgentSwitched();
      offCurrentAgent();
      offUsageUpdate();
      offUsageStreaming();
      offCompacting();
      offCompactResult();
      offModelSet();
      offRuntimeSelection();
      offRuntimeSelectionError();
      offModelDefault();
      offServerShutdown();
      offTicketResponse();
      offSessionResume();
      offPlanCreated();
      offPageScraped();
      offScrapedPages();
      offMoodboardUpdate();
      offMoodboardsList();
      offMoodboardOpen();
      offMediaGalleryUpdate();
      offMediaGalleryOpen();
      offPreviewPage();
      offMcpStatus();
      offProcessingStage();
      offSteerUnsupported();
      offSteerAck();
      offSteerNotDelivered();
      offSteerDuplicate();
      offPromptQueued();
      offUnansweredMessage();
      offProcessActive();
      offProcessEnd();
      offComposioReady();
      clearProcessingTimeout();
      document.removeEventListener('visibilitychange', handleVisibility);
      window.removeEventListener('beforeunload', handleUnload);
      flushTimeSpent();
      if (parkSocketRef.current) {
        parkSocketRef.current = false;
        const parkedId = parkedConvoRef.current;
        parkWebSocketService(parkedId, (kind, id) => {
          if (kind === 'running') setConversationAttention((prev) => ({ ...prev, [id]: 'running' }));
          else if (kind === 'stopped') { messagesCacheRef.current.delete(id); setConversationAttention((prev) => { if (prev[id] !== 'running') return prev; const { [id]: _drop, ...rest } = prev; return rest; }); }
          else markAttention(id, kind);
        }, () => autoAllowRef.current, (event, id) => {
          const history = backgroundPreviewMessagesRef.current.get(id) ?? messagesCacheRef.current.get(id) ?? [];
          const messages = recordPreviewEvent(history, event);
          backgroundPreviewMessagesRef.current.set(id, messages);
          const target = conversationPreviewTarget(messages, config.siteUrl || '');
          if (event.type === 'result') backgroundPreviewMessagesRef.current.delete(id);
          if (!target) return;
          const saved = previewStashRef.current.get(id) ?? {
            bp: null, url: null, mode: null, page: null, widget: null, artifact: null,
            external: null, embed: null, pendingPage: null, pendingView: null,
            panelOpen: false, panel: 'page-preview' as const, collapsed: false,
          };
          previewStashRef.current.set(id, saved);
          if (target.kind === 'page') saved.pendingPage = target.page;
          saved.pendingView = target.kind === 'page' ? 'page-preview' : 'widget-preview';
          if (target.kind === 'widget') saved.widget = target.widget;
          if (event.type === 'result') {
            if (target.kind === 'page') saved.page = saved.pendingPage;
            saved.pendingPage = null;
            saved.pendingView = null;
            saved.panel = target.kind === 'page' ? 'page-preview' : 'widget-preview';
            saved.panelOpen = true;
            saved.collapsed = false;
          }
        });
      } else destroyWebSocketService();
      wsRef.current = null;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [wsEpoch]);

  // ---- Actions ----

  /* The "Your previous message wasn't answered" recovery banner. Shown by the
     backend's `unanswered_message` frame (reconnect/reload) AND by the
     send-time watchdog in sendMessage, so a silently dropped send recovers
     without a page reload. The banner only fires when the newest stored row is
     this user message, so the action just sends the same text again. */
  const showUnansweredBannerRef = React.useRef<((text: string) => void) | null>(null);
  showUnansweredBannerRef.current = (text: string) => {
    const preview = text.length > 80 ? text.substring(0, 80) + '...' : text;
    setNotifications([
      {
        id: 'unanswered-message',
        type: 'info',
        message: translate('notify.unansweredMessage', { preview }),
        dismissible: false,
        actionLabel: translate('notify.unansweredContinue'),
        actionStyle: 'button',
        onAction: () => {
          setNotifications((prev) => prev.filter((n) => n.id !== 'unanswered-message'));
          void sendMessageRef.current?.(text);
        },
        secondaryActionLabel: translate('notify.unansweredDismiss'),
        onSecondaryAction: () => {
          setNotifications((prev) => prev.filter((n) => n.id !== 'unanswered-message'));
        },
      },
    ]);
  };

  const sendMessage = React.useCallback(async (
    content: string,
    files?: File[],
  ) => {
    const ws = wsRef.current;
    if (!ws || !content.trim() || convos.isLoadingMessages) return;
    /* Offline / reconnecting: the socket would only park the prompt in its outbound
       queue, and the chat sat on "Thinking" with no way to know it never went out
       (and Send-again would later duplicate the queued copy). Don't send — show the
       persistent "wasn't answered / Send again" banner right away; it resends once
       the connection is back. */
    if (!ws.isConnected) {
      showUnansweredBannerRef.current?.(content);
      return;
    }
    // The user moved on: hide any open rating card.
    clearFeedbackPrompt();
    const selection = conversationSelectionRef.current;
    clearBrowserTabStatus();

    // New run starting — clear the post-stop suppression so a fresh task list
    // can show again (#736).
    setRunStopped(false);

    // Sending moves on from any ? / tick the open chat was showing (answered or seen).
    const openId = currentConvoIdRef.current;
    if (openId) setConversationAttention((prev) => { if (!(openId in prev) || prev[openId] === 'running') return prev; const { [openId]: _drop, ...rest } = prev; return rest; });

    // Prevent concurrent sends: if another conversation is actively processing,
    // block the send to avoid conflicts on the single backend Claude process (Issue #14).
    if (processingConvoRef.current && processingConvoRef.current !== currentConvoIdRef.current) {
      setError(translate('errors.anotherConversationProcessing'));
      return;
    }

    // The tray this send consumes: the chat that is open NOW, whatever is open by the time an upload finishes.
    const sendKey = composerKeyRef.current;

    /* Split synthetic skill pills out of attachedFiles before send — they
       carry no real file, so they shouldn't be passed to the backend as
       attachments. Their skill ids get prepended to the prompt instead
       (`@<skill-id> @<skill-id> <user prompt>`) so the AI sees an
       explicit invocation token. */
    const trayFiles = attachedFiles;
    const skillPills = trayFiles.filter((f) => f.type === 'application/vnd.wpos.skill');
    let uploadedFiles: UploadedFile[] = trayFiles.filter((f) => f.type !== 'application/vnd.wpos.skill');
    let outboundContent = content;
    if (skillPills.length > 0) {
      const prefix = skillPills
        .map((f) => `@${f.name.replace(/\.skill$/, '')}`)
        .join(' ');
      outboundContent = `${prefix} ${content}`.trim();
    }
    if (files && files.length > 0) {
      try {
        const result = await fileApi.upload(files);
        const newFiles: UploadedFile[] = result.files.map((f) => ({
          id: f.id,
          name: f.name,
          type: f.mimeType,
          size: f.size,
          path: f.relativePath,
        }));
        uploadedFiles = [...uploadedFiles, ...newFiles];
      } catch (err) {
        console.error('File upload failed:', err);
        setError(translate('errors.fileUploadFailed'));
        setIsProcessing(false);
        return;
      }
    }

    // An upload may finish after the user has moved to another chat. Never
    // append its prompt or change the processing state in the newly opened one.
    if (selection !== conversationSelectionRef.current || ws !== wsRef.current) return;

    // Clear follow-up suggestions — user is sending a new message
    setFollowUpSuggestions([]);

    // Chats dragged into the composer ride this message as context (ids only —
    // the backend loads them under the same access rules as the chat list).
    const chatRefs = referencedConversations;

    // Add user message locally
    msgs.addUserMessage(
      outboundContent,
      uploadedFiles.length > 0 ? uploadedFiles : undefined,
      chatRefs.length > 0 ? { conversationRefs: chatRefs } : undefined,
    );

    // Send via WebSocket
    ws.sendPrompt(
      outboundContent,
      uploadedFiles.length > 0 ? uploadedFiles : undefined,
      undefined,
      chatRefs.length > 0 ? chatRefs.map((r) => r.id) : undefined,
    );
    analytics.messageSent(outboundContent.length, uploadedFiles.length > 0);
    setIsProcessing(true);
    setError(null);
    // A resend after fixing the key in the dashboard: the backend refuses
    // again if it is still broken, which brings the banner back.
    setProviderKeyProblem(null);
    // Clear the grey process-exit nudge — the user is acting on it by
    // resending, so it's no longer relevant.
    setProcessNotice(null);
    dismissedIdsRef.current.delete('process-exit');
    timeoutErrorActiveRef.current = false;
    /* The user is sending a NEW message, so any stale WS-driven banner
       describing the *previous* message is no longer accurate. Drop them
       here instead of waiting for the backend's prompt_queued echo —
       prompt_queued only fires when MCP setup is pending, so on a warm
       session the "Your previous message wasn't answered…" banner would
       otherwise hang around until a second message arrived.
       Also drop the green "Task completed" banner from the prior run —
       the todos-driven effect only clears it once new TodoWrite events
       arrive, but on a quick response with no todos the banner would
       otherwise hang over the next exchange. */
    setNotifications((prev) =>
      prev.filter(
        (n) =>
          n.id !== 'unanswered-message' &&
          n.id !== 'prompt-queued' &&
          n.id !== 'task-completed',
      ),
    );
    setTaskOutcome(null);
    // Clear the stale "pending completion" ref too — otherwise a completion
    // armed by the previous (exited/limit-hit) run can re-fire the "Task
    // completed" banner once this new turn settles, even though it has
    // nothing to do with the current prompt.
    pendingTaskCompletionRef.current = false;
    /* New turn ⇒ new MCP tally. Without this reset the next run would be
       summarised against the PREVIOUS run's calls ("3 changes applied" for a
       turn that changed nothing), and the fired-latch would suppress its
       banner entirely. */
    mcpCallsRef.current = [];
    mcpInputsRef.current.clear();
    runOutcomeFiredRef.current = false;
    noAutoPreviewRef.current = false;
    if (keepCarriedRef.current) keepCarriedRef.current = false;
    else setCarriedTodos(null);

    // Track which conversation is being processed.
    // Use WS conversation ID as fallback — covers the case where conversation_created
    // already set the WS ID but convos.currentConversation hasn't been updated yet
    // (Home→Conversation transition, user sends 2nd message).
    // Read the live id (ref), not `convos` from this callback's closure: its deps
    // omit `convos`, so after a chat switch it held the PREVIOUS chat's id, the
    // reply was filtered out as "another chat's", and nothing showed, no error.
    const processingId = currentConvoIdRef.current || ws.conversationId || null;
    processingConvoRef.current = processingId;
    setProcessingConversationId(processingId);

    // Start processing timeout — safety net for silent backend failures.
    // C2: reuse the WS-setup watchdog (resetProcessingTimeout) instead of a
    // separate hand-rolled timer. The old inline timer checked only
    // hasActiveTodosRef and ignored in-flight tools (activeToolIds.size > 0),
    // so a long silent tool call with no in-progress TODO falsely tripped
    // "Response timed out". Sharing the one timer fixes that and keeps a single
    // source of truth for the clearing logic.
    resetProcessingTimeoutRef.current?.();

    /* Silent-drop watchdog: a send can be lost with no error and no "Thinking"
       state (intermittent client/server race), leaving an idle-looking chat.
       If, shortly after sending, nothing is running and the newest row is still
       the user message we just sent, surface the same recovery banner the
       backend shows after a reload. */
    const sentText = outboundContent;
    const sentConvo = currentConvoIdRef.current;
    window.setTimeout(() => {
      if (isProcessingRef.current || processingConvoRef.current) return;
      if (currentConvoIdRef.current !== sentConvo) return;
      const last = messagesRef.current[messagesRef.current.length - 1];
      if (!last || last.role !== 'user' || last.content !== sentText) return;
      if (last.steerState === 'delivered' || last.steerState === 'queued') return;
      showUnansweredBannerRef.current?.(sentText);
    }, 20000);

    // The tray's contents have just been sent, so empty it: this chat's only, every other chat keeps its pending ones.
    setFilesFor(sendKey, []);
    setRefsFor(sendKey, []);

    // Setup MCP on first message if not done
    if (!hasSentFirstMessageRef.current) {
      hasSentFirstMessageRef.current = true;
    }
  }, [attachedFiles, referencedConversations, msgs]);

  /* Auto site-scan — fires the first time this site EVER reaches a genuinely
     fresh/welcome chat state (see isWelcome in ChatArea for the same
     signals), gated purely on hasSiteBeenScanned(): not scanned yet → fire;
     already scanned → never again, regardless of how this mount was
     reached (fresh install, a later reload, "New chat", anything).
     autoScanFiredRef only guards against re-firing within this one mount.

     `hasSiteBeenScanned()` alone isn't enough to mean "freshly installed":
     `siteScanned` is a brand-new option, so an EXISTING site that simply
     updates to the plugin version carrying this feature also reads '0' the
     first time it opens a "New chat" screen — which is an ordinary, frequent
     state for a returning user with years of history, not a fresh install.
     `convos.conversations.length === 0` is the actual "genuinely fresh"
     signal: nothing currently selected AND no conversation history at all. */
  if (pendingRestoreRef.current && (convos.currentConversation || msgs.messages.length > 0 || !hasPendingConvoRestore())) {
    pendingRestoreRef.current = false;
  }
  React.useEffect(() => {
    if (autoScanFiredRef.current) return;
    if (hasSiteBeenScanned()) return;
    if (isStagingOrSandboxSite()) return;
    if (connectionStatus !== 'connected') return;
    if (licenseInvalid) return;
    if (credits && credits.credits <= 0) return; // credits-exhausted modal owns the screen
    /* Mirrors sendMessage's own "Another conversation is still processing"
       refusal condition (kanban #357 review, non-blocking 5). Without this,
       firing while a different conversation is mid-run means sendMessage
       refuses outright, autoScanPendingRef is left true with nothing to
       clear it (only the conversation_created ack does that), and the
       user's own NEXT real conversation gets wrongly recorded as the site's
       one-and-only scan. See the isAutoScanning-drop effect below for the
       backstop that covers the rest of this same failure family. */
    if (processingConvoRef.current) return;
    if (convos.currentConversation) return;
    if (convos.isLoadingMessages) return;
    if (convos.isLoading) return; // wait for the conversation list so the history note below is accurate
    if (convos.conversations.length > 0) return; // a real returning site, not a fresh install — see docstring above
    if (msgs.messages.length > 0) return;
    if (pendingRestoreRef.current) return; // a saved conversation may still be restoring
    if (autoScanCooldownActive()) return; // guards against a remount echo — see AUTO_SCAN_COOLDOWN_MS
    autoScanFiredRef.current = true;
    autoScanPendingRef.current = true;
    markAutoScanFired();
    setIsAutoScanning(true);
    const scannedConvoId = siteScanConversationId();
    const recentConversationTitles = convos.conversations
      .filter((c) => c.id !== scannedConvoId)
      .slice(0, 5)
      .map((c) => c.title)
      .filter((t): t is string => !!t);
    const prompt = buildAutoScanPrompt(recentConversationTitles);
    void sendMessage(prompt);
    /* sendMessage's addUserMessage call above runs synchronously (no upload
       to await for a plain-text prompt), so the bubble already exists in
       state by this line — flip it to hidden right away so it never paints,
       even for a single frame. The user never typed this; only the agent's
       response should show. isAutoScanPrompt (a substring match), not exact
       equality: the composer tray can prepend a skill token ahead of
       `prompt` before it reaches sendMessage's outboundContent, which an
       exact-equality check would miss (PR #353 review, non-blocking item 5). */
    msgs.setMessages((prev) => {
      for (let i = prev.length - 1; i >= 0; i--) {
        if (prev[i].role === 'user' && isAutoScanPrompt(prev[i].content) && !prev[i].hidden) {
          const next = prev.slice();
          next[i] = { ...next[i], hidden: true };
          return next;
        }
      }
      return prev;
    });
  }, [connectionStatus, licenseInvalid, credits, convos.currentConversation, convos.isLoadingMessages, convos.isLoading, convos.conversations, msgs.messages.length, sendMessage]);

  /* Keep the scanning takeover up for the WHOLE run — every tool call and
     streamed chunk — not just until the first token arrives. It only drops
     once `isProcessing` goes false, which only happens on the backend's
     terminal `result` (or an error/timeout/abort), by which point the
     assistant's message in state already holds the FULL final text. So the
     handoff is: skeleton → complete response, never skeleton → response
     still typing itself out. */
  React.useEffect(() => {
    if (!isAutoScanning) return;
    if (!isProcessing) {
      setIsAutoScanning(false);
      /* Backstop for the same failure family as the processingConvoRef guard
         above (kanban #357 review, non-blocking 5): if this run ended
         without ever reaching the conversation_created ack (the only other
         place that clears this), autoScanPendingRef would otherwise stay
         true and get attached to whatever conversation the user creates
         next. A no-op when the ack already cleared it. */
      autoScanPendingRef.current = false;
    }
  }, [isAutoScanning, isProcessing]);

  React.useEffect(() => { sendMessageRef.current = sendMessage; }, [sendMessage]);

  /* A run that was stopped after making progress ends on a stopped assistant
     reply (stats.stopped, persisted, so it survives a reload). Offer Continue,
     which carries the completed work and task list, or Dismiss. Nothing fires
     on load; only the user's click sends. A stop with no progress has no reply
     row and is covered by the unanswered-message banner instead. */
  const stoppedBannerDismissedRef = React.useRef<Set<string>>(new Set());
  React.useEffect(() => {
    if (isProcessing) return;
    const all = msgs.messages;
    const last = all[all.length - 1];
    const stopped = last?.role === 'assistant' && (last.metadata?.stats as MessageStats | undefined)?.stopped;
    if (!last || !stopped || stoppedBannerDismissedRef.current.has(last.id)) {
      setNotifications((prev) => (prev.some((n) => n.id === 'stopped-run') ? prev.filter((n) => n.id !== 'stopped-run') : prev));
      return;
    }
    const lastUser = [...all].reverse().find((m) => m.role === 'user');
    const close = () => {
      stoppedBannerDismissedRef.current.add(last.id);
      setNotifications((prev) => prev.filter((n) => n.id !== 'stopped-run'));
    };
    setNotifications((prev) => [...prev.filter((n) => n.id !== 'stopped-run'), {
      id: 'stopped-run',
      type: 'info',
      message: translate('notify.stoppedRun'),
      dismissible: false,
      actionLabel: translate('notify.stoppedRunContinue'),
      actionStyle: 'button',
      onAction: () => {
        close();
        void sendMessageRef.current?.(buildStoppedContinueMessage(msgs.messagesRef.current, typeof lastUser?.content === 'string' ? lastUser.content : ''));
      },
      secondaryActionLabel: translate('notify.unansweredDismiss'),
      onSecondaryAction: close,
    }]);
  }, [isProcessing, msgs.messages, msgs]);

  const abort = React.useCallback((reason?: string) => {
    endPendingSteers();
    const lastMsg = msgs.messagesRef.current[msgs.messagesRef.current.length - 1];
    /* The typewriter reveal runs behind the received text, so what is on screen
       is the revealed prefix, not lastMsg.content (ISS-1642). */
    const received = lastMsg?.role === 'assistant' && typeof lastMsg.content === 'string' ? lastMsg.content : undefined;
    const revealed = revealBus.getShown();
    const shownText = received !== undefined && revealed && received.startsWith(revealed) ? revealed : received;
    wsRef.current?.abort(reason, shownText);
    /* Suppress the "Task completed" banner on manual pause — set the
     * pending ref to false BEFORE isProcessing flips so the deferred
     * fire (effect watching [isProcessing]) early-returns when it runs.
     * Also drop any banner already on screen — the user just chose to
     * stop the run, so it didn't complete. */
    pendingTaskCompletionRef.current = false;
    setTaskOutcome(null);
    /* Drop the MCP tally too, and latch the run as already-reported: the user
       stopped this run, so its half-finished calls must not settle into a
       "Task completed" / "1 of 3 steps" banner a beat later. */
    mcpCallsRef.current = [];
    mcpInputsRef.current.clear();
    runOutcomeFiredRef.current = true;
    setIsProcessing(false);
    // Stopping the run also clears the Tasks panel — the user changed plan, so
    // running/queued tasks are no longer wanted and shouldn't linger (#736).
    setRunStopped(true);
    msgs.clearStreamingState();
    // Permanently strip the ```todos block from the message that was cut
    // off. runStopped + the turn-boundary scoping in useTodos/
    // useTodosWithSubSteps already hide it for THIS turn, but a killed turn
    // sometimes replays or duplicates its own partial content when the
    // session is resumed (--resume / history-replay), which can land the
    // same stale block back into what looks like the NEW turn's messages.
    // Stripping the source here means there is no old task list left to
    // resurface, however that replay lands, once the user sends again.
    // Also mark the reply as stopped, so it never reads as a finished answer (ISS-1642).
    msgs.setMessages((prev) => {
      const lastIdx = prev.length - 1;
      if (lastIdx < 0 || prev[lastIdx].role !== 'assistant') return prev;
      const m = prev[lastIdx];
      const stats = (m.metadata?.stats as MessageStats) || {};
      return [...prev.slice(0, lastIdx), {
        ...m,
        content: stripTodosBlock(m.content),
        tools: m.tools?.map((t) => (t.status === 'running' || t.status === 'pending'
          ? { ...t, status: 'error' as const, isError: false, result: t.result ?? 'Stopped' }
          : t)),
        isStreaming: false,
        metadata: { ...m.metadata, stats: { ...stats, stopped: true } },
      }];
    });
  }, [msgs]);

  /* ---- Steering a running turn (#1290 A) -------------------------------
     A message written while the agent is working is delivered INTO that run,
     not held for the next one. The backend writes it to the live CLI's stdin
     and the agent picks it up at its next tool-use boundary, revising its plan
     mid-run — so "change the theme to red" lands on work already in progress.

     An earlier build queued these client-side and flushed at the turn
     boundary. That was wrong, and the experiment that justified it was
     broken: it told the model "do not use any tools", which removes the very
     tool-use boundaries the injection rides on. Re-tested with a tool-driven
     task, one run absorbed three successive instructions (turns=9) and the
     final artifacts contained all three.

     Ordering needs no bookkeeping here: the socket preserves send order and
     the CLI's stdin is FIFO, so three steers arrive as three instructions in
     the order they were typed. */
  const steerRun = React.useCallback((content: string) => {
    let text = content.trim();
    if (!text) return;
    /* The tray rides the steer — an image attached mid-run reaches the agent
       inside the SAME run, next to the instruction that refers to it. Skill
       pills carry no file; they become the same `@<skill-id>` prefix
       sendMessage uses. */
    const skillPills = attachedFiles.filter((f) => f.type === 'application/vnd.wpos.skill');
    const files = attachedFiles.filter((f) => f.type !== 'application/vnd.wpos.skill');
    if (skillPills.length > 0) {
      text = `${skillPills.map((f) => `@${f.name.replace(/\.skill$/, '')}`).join(' ')} ${text}`;
    }
    /* Render it in the thread immediately — it IS a real instruction now, so it
       belongs in the transcript in the order it was given. The backend persists
       its own copy so a reload shows the same order.

       It goes in as 'queued' and stays there until the backend acks the stdin
       write. That gap is short but it is the whole difference between "the
       agent has my correction" and "my message went nowhere", and the user has
       no other way to tell them apart: a steer produces no new run indicator,
       and the agent may not mention it for another minute. */
    const queued = msgs.addUserMessage(text, files.length > 0 ? files : undefined, { steerState: 'queued' });
    queuedSteerIdsRef.current = [...queuedSteerIdsRef.current, queued.id];
    steerScopesRef.current.set(queued.id, currentConvoIdRef.current ?? processingConvoRef.current);
    /* Remember it so the unknown-type fallback below can rescue it. A backend
       that predates `handleSteer` answers with an error and would otherwise
       swallow the message entirely — the user watches their instruction
       vanish, which is strictly worse than the old queue-and-wait. */
    pendingSteerTextsRef.current = [
      ...pendingSteerTextsRef.current,
      { id: queued.id, text, files: files.length > 0 ? files : undefined },
    ];
    wsRef.current?.sendSteer(text, files.length > 0 ? files : undefined, queued.id);
    if (attachedFiles.length > 0) setAttachedFiles([]);
    // A steer keeps the current run alive; nothing about per-turn state resets.
  }, [msgs, attachedFiles]);

  // Thumbs up/down on an assistant message. Optimistically stamps the choice on
  // the local message (so it persists across the session + re-renders) and tells
  // the backend to save it into the message metadata (survives page reload).
  const sendMessageFeedback = React.useCallback((messageId: string, feedback: 'up' | 'down' | null) => {
    wsRef.current?.sendMessageFeedback(messageId, feedback);
    msgs.setMessages((prev) =>
      prev.map((m) =>
        m.id === messageId
          ? { ...m, metadata: { ...m.metadata, feedback: feedback ?? undefined } }
          : m,
      ),
    );
  }, [msgs]);

  // Out of credits mid-run → kill the running agent. When the balance hits zero
  // (CreditsExhaustedModal trigger) the backend can't bill any further work, so
  // stop the in-flight process instead of letting it spin behind the modal.
  // Watches creditsExhaustedNonce too, so a fresh out-of-credits signal re-aborts
  // even if a run was kicked off again. abort() flips isProcessing→false, so this
  // can't loop.
  React.useEffect(() => {
    // Turns on the workspace's own key aren't billed in credits: never kill them.
    const exhausted = !!credits && credits.credits <= 0 && !runsOnOwnKey(agentSupply);
    if (exhausted && (isProcessing || msgs.isStreaming)) {
      // reason: 'credits_exhausted' lets the backend snapshot the in-flight
      // task list before killing the process, so the next message (once the
      // user tops up) can resume from exactly where this run was cut off.
      abort('credits_exhausted');
    }
  }, [credits, agentSupply, creditsExhaustedNonce, isProcessing, msgs.isStreaming, abort]);

  // Explicitly continue a task paused by credit exhaustion. resumePausedTask:
  // true is what tells the backend to inject the saved task-list context —
  // a normal sendMessage() never sets this, so an unrelated ask never
  // revives old work.
  const resumeTask = React.useCallback(() => {
    const ws = wsRef.current;
    if (!ws) return;
    const resumeText = 'Continue where we left off.';
    msgs.addUserMessage(resumeText);
    ws.sendPrompt(resumeText, undefined, true);
    setIsProcessing(true);
    setError(null);
    setPausedTaskConversationId(null);
  }, [msgs]);

  // Auto-resume the instant credits go from exhausted to available again —
  // but only for the SAME conversation the pause belongs to, and only when
  // nothing else is already running. This is the one place resuming without
  // an explicit click is safe: the blocking <CreditsExhaustedModal> was
  // covering exactly this task, so credits becoming available again while
  // it's up IS the user's "continue" signal. A manual "Resume task" trigger
  // (via pausedTaskConversationId / resumeTask exposed on context) covers the
  // case where the user comes back later after typing something else first.
  React.useEffect(() => {
    const hasCredits = !!credits && credits.credits > 0;
    if (
      hasCredits &&
      pausedTaskConversationId &&
      pausedTaskConversationId === convos.currentConversation?.id &&
      !isProcessing &&
      !msgs.isStreaming
    ) {
      resumeTask();
    }
  }, [credits, pausedTaskConversationId, isProcessing, msgs.isStreaming, convos.currentConversation?.id, resumeTask]);

  // Set model — persist to localStorage + send to backend via WebSocket.
  // This is the only path a human takes, so it is where a tier stops being a
  // default and becomes a choice: both refs are set here and nowhere else.
  // Only a completed capability handshake can authorize the account-wide
  // legacy path. A connected socket alone does not establish its semantics.
  const legacyModelPathAllowed = () => providerSupportRef.current === false;

  const setLegacyModel = React.useCallback((m: ModelChoice) => {
    if (isCodexChoice(m) || isCodexChoice(modelRef.current)) return;
    savedClaudeModelRef.current = m;
    setModelState(m);
    hasChosenModelRef.current = true;
    userSetModelPendingRef.current = true;
    try { localStorage.setItem('wpchat_model', m); } catch {}
    wsRef.current?.setModel(m);
  }, []);

  // Current chat's model (the picker). On a per-chat backend the picker and the
  // Settings "Default mode" are one choice shown in two places: picking a Claude
  // mode here also becomes the account default, so Settings follows. Codex models
  // are chat-only (the default is read-only for them), and nothing is written when
  // the default already matches.
  const setModel = React.useCallback((m: ModelChoice) => {
    if (providerChoicesRef.current) {
      if (providerChoicesRef.current.includes(m)) {
        // Queued with its conversation id if the socket is down.
        wsRef.current?.setRuntimeSelection(m, socketConversationRef.current === undefined ? currentConvoIdRef.current : socketConversationRef.current);
        // The default follows once the server ACCEPTS the chat's switch (the
        // runtime_selection frame): a rejected switch must not change it.
        pickerDefaultPendingRef.current = m === 'sonnet' || m === 'opus' ? m : null;
      }
      return; // Wait for acknowledgement; never optimistically relabel a run.
    }
    if (!legacyModelPathAllowed()) return; // Await capabilities.
    setLegacyModel(m);
  }, [setLegacyModel]);

  // Current chat's thinking effort. Saved with the chat's model selection and
  // validated server side; like setModel, it waits for the ack to relabel.
  const setEffort = React.useCallback((e: EffortLevel) => {
    if (!providerChoicesRef.current || !effortLevelsRef.current.includes(e)) return;
    wsRef.current?.setRuntimeSelection(modelRef.current, socketConversationRef.current === undefined ? currentConvoIdRef.current : socketConversationRef.current, e);
  }, []);

  // Account default for new chats (Settings). On a per-chat backend the open
  // chat's picker follows it (the same choice, shown in two places), unless the
  // chat is already on that model, is on a Codex model, or the backend does not
  // offer it.
  const setDefaultModel = React.useCallback((m: 'sonnet' | 'opus') => {
    if (providerSupportRef.current === true) {
      const current = serverDefaultModelRef.current;
      if (!current || isCodexChoice(current)) return; // Unavailable / Codex is read-only.
      if (current !== m) wsRef.current?.setDefaultModel(m);
      // Never move an open Codex chat onto Claude: that is a provider switch (and a
      // different bill) in the middle of a conversation, not a preference sync.
      if (modelRef.current !== m && !isCodexChoice(modelRef.current) && providerChoicesRef.current?.includes(m)) {
        wsRef.current?.setRuntimeSelection(m, socketConversationRef.current === undefined ? currentConvoIdRef.current : socketConversationRef.current);
      }
      return; // model_default acknowledges it.
    }
    if (!legacyModelPathAllowed()) return;
    setLegacyModel(m);
  }, [setLegacyModel]);

  const defaultModel: ModelChoice | null = providerSupport === true ? serverDefaultModel : model;
  const defaultModelReady = providerSupport !== null;
  // Legacy backend: model_set applies the real model in the same batch.
  // Per-chat backend: the scoped runtime_selection frame carries it.
  const modelReady = providerSupport === false || (providerSupport === true && providerChoices !== null);

  React.useEffect(() => {
    if (connectionStatus === 'connected' && providerSupportRef.current) {
      wsRef.current?.getRuntimeSelection(socketConversationRef.current === undefined ? (convos.currentConversation?.id || null) : socketConversationRef.current);
    }
  }, [connectionStatus, convos.currentConversation?.id, isProcessing, msgs.isStreaming]);

  // Auto plan — persisted; websocket.ts reads it fresh on every prompt.
  const setAutoPlan = React.useCallback((v: boolean) => {
    setAutoPlanState(v);
    writeAutoPlan(v);
  }, []);

  // Auto-allow tools ("Allow all" / Settings → Auto-approve actions) — persist
  // to localStorage. Migrate Auto plan first so this write is never mistaken for
  // the old Auto plan toggle (see utils/autoPlan.ts).
  const setAutoAllowTools = React.useCallback((v: boolean) => {
    migrateAutoPlan();
    setAutoAllowToolsState(v);
    try { localStorage.setItem('wpchat_auto_allow_tools', v ? 'true' : 'false'); } catch {}
  }, []);

  // Clear context — abort + clear messages + start new chat
  const clearContext = React.useCallback(() => {
    for (const scope of new Set(steerScopesRef.current.values())) endPendingSteers(scope);
    queuedSteerIdsRef.current = [];
    pendingSteerTextsRef.current = [];
    steerScopesRef.current.clear();
    wsRef.current?.abort();
    setIsProcessing(false);
    msgs.clearStreamingState();
    msgs.clearMessages();
    convos.clearCurrentConversation();
    wsRef.current?.setConversationId(null);
  }, [msgs, convos]);

  /* Compact conversation — compacts the agent session's context. The bare
     "/compact" is a runtime command the backend hands to the agent as-is; it
     never becomes a chat bubble. Progress and outcome show in the compaction
     strip (compacting → compact_result), not in the transcript (#127). */
  const compactConversation = React.useCallback(() => {
    const blocked = compactBlockedReason({
      busy: isProcessing || msgs.isStreaming,
      hasConversation: !!currentConvoIdRef.current && msgs.messages.length > 0,
      connected: !!wsRef.current && connectionStatus === 'connected',
    });
    if (blocked) {
      pushNotification({ id: 'compact-error', type: 'info', message: blocked, autoDismissMs: 5000 });
      return;
    }
    compactTurnRef.current = true;
    compactFailedRef.current = false;
    setCompactSummary(null);
    setIsCompacting(true);
    wsRef.current?.sendPrompt(COMPACT_COMMAND);
  }, [isProcessing, msgs.isStreaming, msgs.messages.length, connectionStatus, pushNotification]);

  // Open a site URL in the right-panel page preview instead of a new browser
  // tab. Used when the user clicks a site-internal link inside a chat reply.
  // Mirrors the `preview_page` WS handler's core, but a click is an explicit
  // "show me this" intent, so we ALWAYS surface + expand (no defer/suppress).
  const openPagePreview = React.useCallback((rawUrl: string) => {
    const url = typeof rawUrl === 'string' ? rawUrl.trim() : '';
    if (!url) return;
    const cleanUrl = url.replace(/[?&]_t=\d+/, '').replace(/#_wpc_t=\d+$/, '');
    const prev = pagePreviewRef.current;
    const sameUrl = prev?.url === cleanUrl;
    browserPreviewUrlRef.current = cleanUrl;
    setPagePreview({
      url: cleanUrl,
      pageId: sameUrl ? prev?.pageId : undefined,
      title: sameUrl ? prev?.title : undefined,
      component: sameUrl ? prev?.component : null,
      reloadKey: sameUrl ? (prev?.reloadKey ?? 0) + 1 : 0,
    });
    // An open doc/code/skill pill outranks activeRightPanel in RightPanel's
    // activeTabId, so without clearing them the preview never surfaces.
    setActiveDocId(null);
    setActiveCodeId(null);
    setActiveSkillId(null);
    setActiveRightPanel('page-preview');
    setRightPanelOpen(true);
    setRightPanelCollapsed(false);
  }, [setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed]);

  /**
   * Kick off the Composio MCP reload after a toolkit connects.
   *
   * The plugin does NOT touch Claude directly anymore — it sends a
   * dedicated composio_reload_request and lets the backend orchestrate:
   * wait for idle, rewrite .mcp.json, cycle Claude with suppressed
   * process_end. The backend's composio_reload_ready reply flips the
   * banner from "preparing" to "ready", and a 6s auto-dismiss removes it.
   */
  const triggerComposioMcpReload = React.useCallback(
    (toolkitSlug: string, displayName: string) => {
      const ws = wsRef.current;
      if (!ws) return;
      setPendingMcpReload({
        slug: toolkitSlug,
        displayName,
        phase: 'preparing',
        startedAt: Date.now(),
      });
      ws.requestComposioReload(toolkitSlug, displayName);
    },
    [],
  );

  /**
   * First-party connector (Figma, Stitch, WooCommerce, Google) just
   * connected — make the running agent aware of it.
   *
   * The success tail used to only refresh the UI and raise the "connected"
   * strip, which promised the connector was usable "on your next message".
   * It was not: the backend writes these servers into .mcp.json from the
   * stored credentials during setup_mcp_for_site, and nothing re-sent that
   * handshake after a connect — so the warm Claude process kept its
   * spawn-time tool set and only a page reload (a fresh handshake) picked
   * the connector up. Re-send it here with forceKill.
   *
   * No banner: unlike the Composio path there is no reload_ready reply to
   * flip, and the caller already raises the 'connector-connected' strip.
   */
  const triggerConnectorMcpRefresh = React.useCallback(() => {
    const ws = wsRef.current;
    if (!ws) return;
    ws.refreshMcpForConnector();
  }, []);

  // Auto-dismiss the banner: 6s after we flip to 'ready', or 90s after
  // we entered 'preparing' (safety net if the backend never replies —
  // the new tools are live on disk regardless, the banner is just
  // status). Re-runs whenever phase/slug changes.
  React.useEffect(() => {
    if (!pendingMcpReload) return;
    const dismissDelayMs = pendingMcpReload.phase === 'ready' ? 6000 : 90000;
    const handle = setTimeout(() => setPendingMcpReload(null), dismissDelayMs);
    return () => clearTimeout(handle);
  }, [pendingMcpReload]);

  // Auto-dismiss the disconnect banner: 5s after success, or a 30s safety net
  // if a 'disconnecting' notice never resolved (e.g. the caller forgot to
  // clear it on an error path).
  React.useEffect(() => {
    if (!composioDisconnect) return;
    const delay = composioDisconnect.phase === 'done' ? 5000 : 30000;
    const handle = setTimeout(() => setComposioDisconnect(null), delay);
    return () => clearTimeout(handle);
  }, [composioDisconnect]);

  // File attachment
  const addAttachedFiles = React.useCallback(async (files: File[]) => {
    // Results go to the chat the upload was started from, even if the user opens another one while it runs.
    const attachKey = composerKeyRef.current;
    try {
      const result = await fileApi.upload(files);
      // Fonts are routed to the WP Fonts Library (not the media library and not
      // the composer) — pull them out of the media-pill flow, refresh the Fonts
      // source so they appear in the Files panel's Fonts tab, and notify. Also
      // covers fonts a .zip carried (they ride on `extracted.wpFonts`).
      // Newly-added fonts refresh the Fonts source and get a "Added N" success
      // notice. Duplicate fonts (bytes already in the Fonts Library) are folded
      // into the single consolidated "already exists" notice at the very end —
      // together with duplicate images, zips and other files — so a mixed batch
      // shows ONE banner instead of one per type. Covers both standalone font
      // uploads and fonts a .zip carried (`extracted.wpFonts`).
      const addedFontCount =
        result.files.filter((f) => f.isFont && !f.duplicate).length +
        result.files.reduce((n, f) => n + (f.extracted?.wpFonts?.filter((x) => !x.duplicate).length ?? 0), 0);
      if (addedFontCount > 0) {
        refreshSiteFonts();
        setTimeout(refreshSiteFonts, 2000);
        pushNotification({
          id: 'fonts-added',
          type: 'success',
          icon: 'font',
          message: translate('notify.fontsAdded', { count: addedFontCount }),
          dismissible: true,
        });
      }
      const newFiles: UploadedFile[] = result.files.filter((f) => !f.isFont).map((f) => ({
        id: f.id,
        name: f.name,
        type: f.mimeType,
        size: f.size,
        // WP-media files have no meaningful workspace path — carry the
        // attachment ID/URL instead so the agent can place the attachment and
        // the composer can preview from the hosted URL.
        path: f.relativePath,
        ...(f.store === 'wp' ? { wpMediaId: f.wpMediaId, wpUrl: f.wpUrl } : {}),
        // Use the exact File this response came from (paired by upload
        // position in fileApi.upload), not a name-based lookup — when two
        // selected files share the same name, `files.find(name === ...)`
        // always resolves to the first match, so the second file's real
        // content never renders anywhere (kanban: "5th image missing").
        // Video/PDF get a blob preview too (kanban #921 follow-up) — the
        // composer strip renders an actual frame/first-page thumbnail for
        // these instead of a static icon. Zip/audio/fonts stay icon-only,
        // there's nothing meaningful to preview.
        previewUrl: (f.mimeType?.startsWith('image/') || f.mimeType?.startsWith('video/') || f.mimeType === 'application/pdf')
          ? URL.createObjectURL(f.sourceFile)
          : undefined,
      }));
      // An extracted .zip shows as the files that came out of it, not as
      // one opaque zip chip (see zipExtractedAttachments).
      const uploadedNonFont = result.files.filter((f) => !f.isFont);
      const composerFiles = newFiles.flatMap((nf, i) => zipExtractedAttachments(uploadedNonFont[i]) ?? [nf]);
      // Partial successes still get attached — a transient failure on
      // file 27 of 30 must not discard the 26 that uploaded (#524).
      if (newFiles.length > 0) {
        setFilesFor(attachKey, (prev) => [...prev, ...composerFiles]);
        // Show the uploaded files — and a zip's extracted contents — in the
        // Files panel RIGHT NOW, straight from the upload response, instead of
        // relying solely on the workspace-tree re-fetch below. That re-fetch
        // can be slow / rate-limited (429) / failing in some environments,
        // which left non-image uploads (video/audio/fonts/docs) invisible in
        // the Files tab even though they were on disk. Injecting from the
        // response makes "upload any file → it appears" work regardless.
        const injected: Array<{ path: string; name: string; size?: number; mimeType?: string }> = [];
        for (const f of result.files) {
          // Mirrored documents keep a hidden local copy (`.docmirror/`) the
          // agent reads, but the panel shows them as their WP-media item — so
          // do NOT inject them into the workspace-tree display.
          if (f.relativePath && !f.mirroredDoc) {
            injected.push({ path: f.relativePath, name: f.name, size: f.size, mimeType: f.mimeType });
          }
          // A .zip carries the list of media the backend pulled out of it —
          // add each so the archive's images/video/audio/fonts/docs land in
          // their tabs (mimeType omitted → categorize() bins them by filename).
          if (f.extracted?.files) {
            for (const xf of f.extracted.files) {
              injected.push({ path: xf.relativePath, name: xf.name, size: xf.size });
            }
          }
        }
        addWorkspaceFiles(injected);
        // Media files (image/video/audio/font) now go STRAIGHT to the WordPress
        // media library rather than the workspace disk (they carry `store:'wp'`
        // + wpMediaId/wpUrl and no relativePath, so they're absent from the
        // `injected` workspace list above). Re-pull the Media Library so they
        // show in the Files panel's WP-media rows immediately. A second delayed
        // refresh covers WP REST/object caches lagging the just-created
        // attachment.
        // Also refresh when a .zip's extracted media went to WP media (those
        // ride on `extracted.wpMedia`, not on a top-level `store:'wp'` entry).
        const zipWpMediaCount = result.files.reduce((n, f) => n + (f.extracted?.wpMedia?.length ?? 0), 0);
        // Mirrored documents also land in WP media → refresh so they appear.
        const mirroredDocCount = result.files.filter((f) => f.mirroredDoc).length;
        if (result.files.some((f) => f.store === 'wp') || zipWpMediaCount > 0 || mirroredDocCount > 0) {
          refreshSiteMedia();
          setTimeout(refreshSiteMedia, 2000);
        }
        // Announce only the media the archive genuinely ADDED to WP; items
        // already in the library fold into the consolidated "already exists"
        // notice at the end.
        const zipAddedMediaCount = result.files.reduce(
          (n, f) => n + (f.extracted?.wpMedia?.filter((m) => !m.duplicate).length ?? 0), 0);
        if (zipAddedMediaCount > 0) {
          pushNotification({
            id: 'zip-wp-media',
            type: 'success',
            icon: 'image',
            message: translate('notify.zipMediaAdded', { count: zipAddedMediaCount }),
            dismissible: true,
          });
        }
        // Files panel's workspace-tree cache only fetches once per session
        // (see useWorkspaceFiles) — without this, a file attached here
        // (font, image, whatever) doesn't show up in the Files tab until
        // the page is reloaded.
        invalidateWorkspaceFilesCache();
        // Zip uploads (kanban #8) extract server-side AFTER this upload
        // response already came back, so the immediate invalidate above
        // still sees the workspace tree without the extracted files (e.g.
        // fonts pulled out of a zip don't show up in the Fonts row until
        // the user manually reopens the panel). Re-invalidate a couple
        // more times to pick up the extraction once it lands, without
        // needing a completion webhook from the backend.
        if (newFiles.some((f) => f.type === 'application/zip' || f.type === 'application/x-zip-compressed')) {
          [1500, 4000].forEach((delay) => setTimeout(invalidateWorkspaceFilesCache, delay));
        }
        // Partial zip restore (kanban): re-uploading a zip whose extracted
        // media was partly deleted restores ONLY the missing files into the
        // existing folder — surface a note so the user knows what was added vs
        // what already existed, instead of the old all-or-nothing "already
        // exists" error.
        // `fileCount` here counts only the restored files that stayed on DISK
        // (docs/other). Restored fonts/media were pushed to WP and are already
        // announced by the "Added N fonts"/"Added N media" notices above, so
        // only surface this when there were disk files to restore — otherwise
        // it would read "Restored 0 files".
        const restoredZip = result.files.find((f) => f.extracted?.restored);
        if (restoredZip?.extracted && restoredZip.extracted.fileCount > 0) {
          const added = restoredZip.extracted.fileCount;
          const already = restoredZip.extracted.alreadyPresentCount ?? 0;
          pushNotification({
            id: 'zip-restore',
            type: 'success',
            icon: 'check',
            message: already > 0
              ? translate('notify.zipRestoredPartial', { count: added, name: restoredZip.name, already })
              : translate('notify.zipRestored', { count: added, name: restoredZip.name }),
            dismissible: true,
          });
        }
        // (Fresh-zip files the user had already uploaded standalone are reported
        // via the consolidated "already exists" notice at the end.)
        // Markdown gets a text preview in the composer strip too (kanban
        // #921 follow-up, same treatment as the PDF/video preview above) —
        // read straight from the in-browser File, no round-trip to the
        // server. Patched in async since File.text() isn't sync; each file
        // updates independently so one large/slow read can't block the rest.
        result.files.forEach((f) => {
          if (!/\.(md|markdown)$/i.test(f.name)) return;
          f.sourceFile.text()
            .then((text) => {
              setFilesFor(attachKey, (prev) => prev.map((af) => (af.id === f.id ? { ...af, content: text.slice(0, 4096) } : af)));
            })
            .catch(() => { /* preview stays icon-only on read failure */ });
        });
      }
      // Files the backend recognized as already present in the workspace: attach
      // the EXISTING copy (referenced by its workspace path — no re-upload) so it
      // shows in the composer. Preview comes from the local File the user just
      // picked. De-duped by id so re-picking the same file doesn't stack pills.
      // (The user-facing "already exists" message is emitted ONCE below.)
      if (result.duplicates.length > 0) {
        const existing: UploadedFile[] = result.duplicates.map((d) => {
          const src = files.find((f) => f.name === d.name);
          const mime = src?.type || '';
          const wantsPreview =
            mime.startsWith('image/') || mime.startsWith('video/') || mime === 'application/pdf'
            || /\.(png|jpe?g|jfif|gif|webp|svg|avif|bmp|mp4|mov|webm|mkv|pdf)$/i.test(d.name);
          return {
            id: `ws:${d.existingPath}`,
            name: d.name,
            type: mime,
            size: src?.size ?? 0,
            path: d.existingPath,
            previewUrl: wantsPreview && src ? URL.createObjectURL(src) : undefined,
          };
        });
        setFilesFor(attachKey, (prev) => {
          const seen = new Set(prev.map((f) => f.id));
          const add = existing.filter((f) => !seen.has(f.id));
          return add.length ? [...prev, ...add] : prev;
        });
      }
      // ONE consolidated "already exists — attached the existing copy" notice
      // for EVERY kind of duplicate — images/video/audio/docs (WP media), fonts
      // (Fonts Library), a whole re-uploaded zip, files a zip carried that were
      // already in WP, and files already present in the workspace. A mixed batch
      // (e.g. a font + an image + a zip) now shows a single banner listing them
      // all, instead of one banner per type. Runs OUTSIDE the newFiles guard so
      // it fires even when a lone duplicate is the only thing in the request.
      // Pick a leading glyph from a file's name/mime so the banner reads as the
      // right kind at a glance (image/video/audio/font/doc, else generic file).
      const iconForDupe = (
        name: string, mime?: string,
      ): 'image' | 'video' | 'audio' | 'font' | 'doc' | 'file' => {
        const m = mime || '';
        if (m.startsWith('image/') || /\.(png|jpe?g|jfif|gif|webp|svg|avif|bmp|tiff?|heic)$/i.test(name)) return 'image';
        if (m.startsWith('video/') || /\.(mp4|mov|webm|mkv|avi|m4v|ogv)$/i.test(name)) return 'video';
        if (m.startsWith('audio/') || /\.(mp3|m4a|ogg|wav|flac|aac|wma)$/i.test(name)) return 'audio';
        if (m.startsWith('font/') || /\.(woff2?|ttf|otf|eot)$/i.test(name)) return 'font';
        if (m === 'application/pdf' || /\.(pdf|docx?|txt|md|csv|xlsx?|ods|rtf|odt|pptx?)$/i.test(name)) return 'doc';
        return 'file';
      };
      const dupes: Array<{ name: string; icon: ReturnType<typeof iconForDupe> }> = [];
      const addDupe = (name: string, mime?: string) => dupes.push({ name, icon: iconForDupe(name, mime) });
      for (const f of result.files) {
        if (f.duplicate) addDupe(f.name, f.mimeType);       // standalone media OR font already in WP
        const ex = f.extracted;
        if (!ex) continue;
        if (ex.allDuplicate) {
          addDupe(f.name, f.mimeType);                      // whole archive already uploaded
        } else {
          for (const m of ex.wpMedia ?? []) if (m.duplicate) addDupe(m.name, m.mimeType);
          for (const x of ex.wpFonts ?? []) {
            const nm = x.name ?? x.filename ?? x.family;
            if (x.duplicate && nm) addDupe(nm, 'font/');
          }
        }
        for (const n of ex.skippedExisting ?? []) addDupe(n);
      }
      for (const d of result.duplicates) addDupe(d.name, files.find((f) => f.name === d.name)?.type);

      // Zips the backend refused to extract (secure extraction): nothing from
      // the archive was added, so say why. And when an archive DID extract
      // but some entries were left out, say how many.
      for (const f of result.files) {
        if (f.extractError) {
          pushNotification({
            id: `zip-refused-${f.name}`,
            type: 'error',
            message: zipExtractErrorMessage(f.name, f.extractError),
            dismissible: true,
          });
        } else if (f.extracted?.skipped && f.extracted.skipped.length > 0) {
          pushNotification({
            id: `zip-skipped-${f.name}`,
            type: 'info',
            message: zipSkippedMessage(f.name, f.extracted.skipped.length),
            dismissible: true,
            autoDismissMs: 8000,
          });
        }
      }
      // De-dupe by name (a file can surface from more than one source).
      const seenDupe = new Set<string>();
      const uniqueDupes = dupes.filter((d) => (seenDupe.has(d.name) ? false : (seenDupe.add(d.name), true)));
      if (uniqueDupes.length > 0) {
        // One glyph for the batch — the shared type when they all match, else
        // the generic file glyph for a mixed batch.
        const icon = uniqueDupes.every((d) => d.icon === uniqueDupes[0].icon) ? uniqueDupes[0].icon : 'file';
        pushNotification({
          id: 'already-exists',
          type: 'info',
          icon,
          message: uniqueDupes.length === 1
            ? translate('notify.alreadyExistsOne', { name: uniqueDupes[0].name })
            : translate('notify.alreadyExistsMany', { n: uniqueDupes.length, names: uniqueDupes.map((d) => d.name).join(', ') }),
          dismissible: true,
          autoDismissMs: 5000,
        });
      }
      // NOTE: uploads intentionally do NOT auto-open a doc viewer tab anymore.
      // Previously every uploaded document — standalone mirrored docs and docs
      // pulled out of a .zip — was force-opened here, which popped the doc
      // viewer (and, for multi-doc zips, several tabs) unbidden on every
      // upload. Docs now open only when the user clicks them in the Files
      // panel (RightPanel/DocViewerPanel still call openDocFile on demand).
      if (result.failures.length > 0) {
        const names = result.failures.map((f) => f.name).join(', ');
        throw new Error(
          result.failures.length === files.length
            ? translate('errors.uploadFailedFor', { names, message: result.failures[0].message })
            : translate('errors.uploadPartial', { attached: newFiles.length, total: files.length, names }),
        );
      }
    } catch (err) {
      console.error('File upload failed:', err);
      throw err;
    }
  }, [pushNotification, setFilesFor]);

  const removeAttachedFile = React.useCallback((id: string) => {
    setAttachedFiles((prev) => prev.filter((f) => f.id !== id));
  }, []);

  /* Attach an already-hosted file (e.g. an item that lives in WP Media
     Library) without re-uploading. The WP-media "Use in chat" flow used
     to fetch the URL → wrap as File → upload via fileApi.upload, which
     wrote a NEW attachment to the WP database every time and surfaced
     as a duplicate in /wp-admin/upload.php. Now the caller passes a
     ready-made UploadedFile pointing at the existing public URL and we
     just push it into attachedFiles. De-duped by id. */
  const attachExistingFile = React.useCallback((file: UploadedFile) => {
    setAttachedFiles((prev) => {
      if (prev.some((f) => f.id === file.id)) return prev;
      return [...prev, file];
    });
  }, []);

  /* Synthetic "skill" attachment — borrows the UploadedFile shape so the
     existing chat-input pill renderer paints it identically to an audio
     or doc file (horizontal 262×86 card, "SKILL" extension badge). No
     backend upload happens. De-duped by skillId so clicking "Use in chat"
     twice on the same skill is idempotent. */
  const attachSkill = React.useCallback((skillId: string, description?: string) => {
    const id = `skill:${skillId}`;
    setAttachedFiles((prev) => {
      if (prev.some((f) => f.id === id)) return prev;
      const synthetic: UploadedFile = {
        id,
        name: `${skillId}.skill`,
        type: 'application/vnd.wpos.skill',
        size: description ? description.length : 0,
        content: description,
      };
      return [...prev, synthetic];
    });
  }, []);

  const clearAttachedFiles = React.useCallback(() => {
    setAttachedFiles([]);
  }, []);

  /* A chat dragged from the sidebar into the composer. De-duped, capped to the
     backend's limit, and never the chat already open — its context is already
     the conversation itself. */
  const attachConversationRef = React.useCallback((ref: ConversationRef) => {
    if (!ref?.id) return;
    if (ref.id === convos.currentConversation?.id) {
      pushNotification({
        id: 'chat-ref-self',
        type: 'info',
        message: translate('notify.chatRefSelf'),
        dismissible: true,
      });
      return;
    }
    const current = referencedConversationsRef.current;
    if (current.some((r) => r.id === ref.id)) return;
    if (current.length >= MAX_REFERENCED_CONVERSATIONS) {
      pushNotification({
        id: 'chat-ref-limit',
        type: 'info',
        message: translate('notify.chatRefLimit', { max: MAX_REFERENCED_CONVERSATIONS }),
        dismissible: true,
      });
      return;
    }
    const next = [...current, { id: ref.id, title: ref.title || 'Chat' }];
    referencedConversationsRef.current = next;
    setReferencedConversations(next);
  }, [convos.currentConversation?.id, pushNotification]);

  const removeConversationRef = React.useCallback((id: string) => {
    setReferencedConversations((prev) => prev.filter((r) => r.id !== id));
  }, []);

  // Per-tool allow list ("Allow this tool"): session = in-memory, always = localStorage.
  const sessionAllowedToolsRef = React.useRef<Set<string>>(new Set());
  const sessionAllowAllRef = React.useRef<{ gated: boolean } | null>(null);
  const isToolAllowed = (tool: string): boolean => {
    if (sessionAllowedToolsRef.current.has(tool)) return true;
    try { return (JSON.parse(localStorage.getItem('wpchat_allowed_tools') || '[]') as string[]).includes(tool); } catch { return false; }
  };

  // Auto-allow tools: automatically approve permission requests when enabled
  React.useEffect(() => {
    if (pendingPermission && wsRef.current && (pendingPermission.gate ? ((autoAllowTools && autoAllowGated) || !!sessionAllowAllRef.current?.gated) : (autoAllowTools || !!sessionAllowAllRef.current || isToolAllowed(pendingPermission.tool)))) {
      wsRef.current.sendPermissionResponse(pendingPermission.requestId, true, pendingPermission.gate?.nonce);
      applyPermissionState(advancePermission(permissionStateRef.current));
    }
  }, [autoAllowTools, autoAllowGated, pendingPermission, applyPermissionState]);

  // Permissions
  const approvePermission = React.useCallback(() => {
    if (pendingPermission && wsRef.current) {
      wsRef.current.sendPermissionResponse(pendingPermission.requestId, true, pendingPermission.gate?.nonce);
      applyPermissionState(advancePermission(permissionStateRef.current));
    }
  }, [pendingPermission, applyPermissionState]);

  const allowToolFromNowOn = React.useCallback((scope: 'session' | 'always') => {
    if (!pendingPermission) return;
    const tool = pendingPermission.tool;
    sessionAllowedToolsRef.current.add(tool);
    if (scope === 'always') {
      try {
        const cur = JSON.parse(localStorage.getItem('wpchat_allowed_tools') || '[]') as string[];
        if (!cur.includes(tool)) localStorage.setItem('wpchat_allowed_tools', JSON.stringify([...cur, tool]));
      } catch { /* storage unavailable: session-only */ }
    }
    approvePermission();
  }, [pendingPermission, approvePermission]);

  const allowAllFromNowOn = React.useCallback((scope: 'session' | 'always') => {
    if (!pendingPermission) return;
    const gated = !!pendingPermission.gate;
    if (scope === 'always') {
      setAutoAllowTools(true);
      if (gated) setAutoAllowGated(true);
    } else {
      sessionAllowAllRef.current = { gated: gated || !!sessionAllowAllRef.current?.gated };
    }
    approvePermission();
  }, [pendingPermission, approvePermission, setAutoAllowTools, setAutoAllowGated]);

  const denyPermission = React.useCallback(() => {
    if (pendingPermission && wsRef.current) {
      wsRef.current.sendPermissionResponse(pendingPermission.requestId, false);
      applyPermissionState(advancePermission(permissionStateRef.current));
    }
  }, [pendingPermission, applyPermissionState]);

  // Tool responses — question answers and revision selections
  const sendQuestionAnswer = React.useCallback((toolUseId: string, answers: Record<string, string | string[]>) => {
    wsRef.current?.sendQuestionAnswer(toolUseId, answers);
    // Answering a mid-task question RESUMES the agent — it's about to keep
    // working. While the question was pending, isProcessing had gone false, so
    // the latest tool-status row settled to "Task completed" the moment the
    // answer landed even though the task was still running (#623). Flip
    // processing back on so the row stays "working"; the backend's
    // process_end/result events set it false again when the turn truly ends.
    setIsProcessing(true);
    /* Re-arm the terminal banner. The question suppressed it (an asking turn
       hasn't finished) and latched `runOutcomeFiredRef`; answering resumes the
       SAME task, so the latch has to lift or the completion that follows would
       never surface. The MCP tally is deliberately kept — work done before and
       after the question is one task, and the banner summarises all of it.
       Note this is NOT sendMessage: none of its per-turn resets run here. */
    runOutcomeFiredRef.current = false;
  }, []);

  const sendRevisionSelection = React.useCallback((toolUseId: string, revisionId: number) => {
    wsRef.current?.sendRevisionSelection(toolUseId, revisionId);
  }, []);

  const switchAgent = React.useCallback((agentId: string) => {
    wsRef.current?.switchAgent(agentId);
  }, []);

  const requestLatestMoodboard = React.useCallback(() => {
    moodboardWantedRef.current = true;
    sendGetMoodboards();
  }, [sendGetMoodboards]);

  const sendPreviewAction = React.useCallback((type: string, params?: Record<string, unknown>) => {
    wsRef.current?.send({ type, ...params } as any);
  }, []);

  // Wrap deleteConversation to also close its tab and clear cache (Issue #15)
  const deleteConversation = React.useCallback(async (id: string) => {
    previewStashRef.current.delete(id);
    backgroundPreviewMessagesRef.current.delete(id);
    // Close any tab that has this conversationId
    const tab = tabs.find((t) => t.type === 'conversation' && t.conversationId === id);
    if (tab) {
      removeTab(tab.id);
    }
    // Clear message cache
    messagesCacheRef.current.delete(id);
    // Clear cached context-usage for this conversation
    try { localStorage.removeItem(usageStorageKey(id)); } catch { /* non-fatal */ }
    // Forget the deleted chat's agent so the saved map does not grow forever.
    try {
      const agents = loadConversationAgents();
      if (id in agents) {
        delete agents[id];
        localStorage.setItem(CONVO_AGENTS_KEY, JSON.stringify(agents));
      }
    } catch { /* non-fatal */ }
    // A deleted chat must not keep running: stop it (live socket) or drop its
    // parked socket, and clear its sidebar "working" marker.
    const wasViewed = convos.currentConversation?.id === id;
    if (processingConvoRef.current === id || (wasViewed && isProcessingRef.current)) {
      abort('conversation_deleted');
    }
    discardParkedWebSocketService(id);
    setConversationAttention((prev) => {
      if (!(id in prev)) return prev;
      const { [id]: _drop, ...rest } = prev;
      return rest;
    });
    // Clear processing ref if this conversation was being processed
    if (processingConvoRef.current === id) {
      processingConvoRef.current = null;
      setProcessingConversationId(null);
      setIsProcessActive(false);
    }
    if (wasViewed) msgs.clearMessages();
    // Clear saved active conversation if deleting it
    const saved = loadActiveConversation();
    if (saved?.id === id) saveActiveConversation(null);
    await convos.deleteConversation(id);
    setComposerTrays((prev) => {
      if (!(id in prev)) return prev;
      const { [id]: _deleted, ...rest } = prev;
      return rest;
    });
    analytics.conversationDeleted(id);
  }, [convos, tabs, removeTab, abort, msgs]);

  // Conversation actions wired to WebSocket
  const selectConversation = React.useCallback(async (id: string) => {
    const selection = ++conversationSelectionRef.current;
    socketConversationRef.current = id;
    // Bind the next socket before awaiting REST; it must never authenticate as
    // the chat we are leaving while the selected transcript is still loading.
    saveActiveConversation(id, convos.conversations.find((c) => c.id === id)?.title);
    // Clear stale follow-up suggestions when switching conversations
    setFollowUpSuggestions([]);
    // Pending attachments (skills, images, files, dragged chats) belong to the composer of the chat they were added in:
    // each chat has its own tray (see composerTrays), so there is nothing to drop here and the tray comes back when
    // the user returns.

    // Every preview surface belongs to the selected chat, including Home → chat.
    const currentId = convos.currentConversation?.id;
    /* Leaving a chat that still has an unanswered question: remember it, so the
       sidebar keeps the hand for it (the open chat reads the live question
       store, which no longer sees it once the chat is left). */
    if (currentId && currentId !== id && questionPresenceBus.getSnapshot() > 0) {
      setConversationAttention((prev) => (prev[currentId] === 'question' ? prev : { ...prev, [currentId]: 'question' }));
    }
    const previewOwner = previewOwnerRef.current ?? currentId;
    if (previewOwner !== id) {
      if (previewOwner) stashPreview(previewOwner);
      restorePreview(id);
    }

    // Save current conversation's messages to cache before switching
    if (currentId && currentId !== id) {
      messagesCacheRef.current.set(currentId, [...msgs.messages]);
    }

    setConversationAttention((prev) => { if (!(id in prev) || prev[id] === 'error' || (prev[id] === 'running' && hasParkedWebSocket(id))) return prev; const { [id]: _drop, ...rest } = prev; return rest; });
    // A "still processing" error belongs to the chat that hit it, not the one
    // we're opening.
    setError(null);

    /* Another chat is mid-run: open this one on its own socket instead of
       sending into the busy session (which refuses and drops the message). */
    let parkedForRun = false;
    // This chat is still running on a parked socket: bring that socket back.
    const resumeParked = hasParkedWebSocket(id);
    if (resumeParked) takeParkedRef.current = id;
    const runningNow = processingConvoRef.current ?? (isProcessingRef.current ? currentConvoIdRef.current : null);
    if ((processingConvoRef.current || isProcessingRef.current) && runningNow !== id) {
      parkedForRun = true;
      suppressRunEndRef.current = true;
      window.setTimeout(() => { suppressRunEndRef.current = false; }, 2000);
      setTaskOutcome(null);
      parkedConvoRef.current = processingConvoRef.current ?? currentConvoIdRef.current;
      if (parkedConvoRef.current) {
        const runningId = parkedConvoRef.current;
        setConversationAttention((prev) => ({ ...prev, [runningId]: questionPresenceBus.getSnapshot() > 0 ? 'question' : 'running' }));
      }
      parkSocketRef.current = true;
      pendingAgentRef.current = resumeParked ? null : (loadConversationAgents()[id] ?? null);
      setIsProcessing(false);
      setIsProcessActive(false);
      processingConvoRef.current = null;
      setProcessingConversationId(null);
      msgs.clearStreamingState();
      setConnectionStatus('connecting');
      setWsEpoch((n) => n + 1);
    } else if (currentId !== id) {
      /* Idle chat → another chat: still give it its own connection. Reusing the
         old socket kept that chat's live session, so the next chat inherited its
         agent and remembered its prompts (same reason startNewChat opens a fresh
         one). A parked, still-running chat gets its own socket back instead. */
      parkedForRun = true;
      if (!resumeParked) {
        pendingAgentRef.current = loadConversationAgents()[id] ?? null;
        setConnectionStatus('connecting');
      }
      // The new socket reads its chat id from here when the effect re-runs.
      saveActiveConversation(id, convos.conversations.find((c) => c.id === id)?.title);
      setWsEpoch((n) => n + 1);
    }

    // If this conversation is actively being processed (streaming in progress),
    // save streaming messages to cache and skip DB load.
    // convos.currentConversation was already set by conversation_created handler.
    if (processingConvoRef.current === id) {
      if (currentId === id && msgs.messages.length > 0) {
        // Messages are live — save to cache for other tab switches
        messagesCacheRef.current.set(id, [...msgs.messages]);
      } else {
        // Messages were cleared (e.g. switched to Home which called startNewChat).
        // Restore from cache so user sees their original message + streaming state.
        const cached = messagesCacheRef.current.get(id);
        if (cached && cached.length > 0) {
          loadedFromCacheRef.current = id;
          msgs.setMessages(cached);
        }
      }
      convos.selectConversationWithoutLoad(id);
      wsRef.current?.setConversationId(id);
      return;
    }

    // Check if target conversation has cached messages (e.g. still processing)
    // An empty snapshot would show a blank chat. (A finished chat's snapshot is
    // already dropped when its run ends — see markAttention / the parked 'stopped'.)
    let cached = messagesCacheRef.current.get(id);
    if (cached && !cached.length) {
      messagesCacheRef.current.delete(id);
      cached = undefined;
    }
    // A leftover cache marker would make the sync effect skip the next real load.
    loadedFromCacheRef.current = null;
    if (cached) {
      // Restore from cache — preserves streaming state from when we left
      if (currentId !== id) loadedFromCacheRef.current = id;
      msgs.setMessages(cached);
      convos.selectConversationWithoutLoad(id);
    } else {
      // Load from DB (normal path)
      await convos.selectConversation(id);
    }

    if (selection !== conversationSelectionRef.current) return;

    analytics.conversationSwitched(currentId || null, id);
    if (currentId) rememberConversationAgent(currentId, currentAgentRef.current?.id);
    if (!parkedForRun) {
      wsRef.current?.setConversationId(id);
      const savedAgent = loadConversationAgents()[id];
      if (savedAgent && savedAgent !== currentAgentRef.current?.id) wsRef.current?.switchAgent(savedAgent);
    }
    // Persist active conversation for page refresh recovery
    const convo = convos.conversations.find((c) => c.id === id);
    saveActiveConversation(id, convo?.title);
  }, [convos, msgs, stashPreview, restorePreview]);

  const createConversation = React.useCallback(async (title?: string) => {
    setIsProcessing(false);
    const convo = await convos.createConversation(title);
    // What was pending in the new-chat composer belongs to the chat just created from it.
    setComposerTrays((prev) => {
      const pending = prev[NEW_CHAT_KEY];
      if (!pending) return prev;
      const { [NEW_CHAT_KEY]: _moved, ...rest } = prev;
      return { ...rest, [convo.id]: pending };
    });
    analytics.conversationCreated(convo.id);
    wsRef.current?.setConversationId(convo.id);
    msgs.clearMessages();
    saveActiveConversation(convo.id, title);
  }, [convos, msgs]);

  const startNewChat = React.useCallback(() => {
    ++conversationSelectionRef.current;
    socketConversationRef.current = null;
    // Announces a fresh new-chat screen to anything listening. (The drag-context intro no longer replays on it: that hint plays once.)
    window.dispatchEvent(new Event('wpos:new-chat'));
    // Save current conversation's messages to cache before clearing
    const currentId = convos.currentConversation?.id;
    if (currentId) {
      messagesCacheRef.current.set(currentId, [...msgs.messages]);
    }

    // Multi-agent chats: each new chat runs on the next agent in the list;
    // the conversation keeps that agent (restored in selectConversation).
    if (currentId) rememberConversationAgent(currentId, currentAgentRef.current?.id);
    const agentIds = AGENT_LIST.map((x) => x.id);
    const nextAgentIdx = (agentIds.indexOf(currentAgentRef.current?.id ?? agentIds[0]) + 1) % agentIds.length;
    const nextAgentId = agentIds[nextAgentIdx];
    if (processingConvoRef.current || isProcessingRef.current) {
      // Previous chat is still running: leave its socket alone and start the new
      // chat on a separate one so the two don't disturb each other.
      suppressRunEndRef.current = true;
      window.setTimeout(() => { suppressRunEndRef.current = false; }, 2000);
      setTaskOutcome(null);
      parkedConvoRef.current = processingConvoRef.current ?? currentConvoIdRef.current;
      if (parkedConvoRef.current) {
        const runningId = parkedConvoRef.current;
        setConversationAttention((prev) => ({ ...prev, [runningId]: questionPresenceBus.getSnapshot() > 0 ? 'question' : 'running' }));
      }
      parkSocketRef.current = true;
      pendingAgentRef.current = nextAgentId;
      setIsProcessing(false);
      setIsProcessActive(false);
      processingConvoRef.current = null;
      setProcessingConversationId(null);
      msgs.clearStreamingState();
      setConnectionStatus('connecting');
      setWsEpoch((n) => n + 1);
    } else {
      // Idle: still open a fresh connection. Reusing the old one kept its live
      // session, so the new chat remembered the previous chat's prompts.
      pendingAgentRef.current = nextAgentId;
      setConnectionStatus('connecting');
      setWsEpoch((n) => n + 1);
    }

    convos.clearCurrentConversation();
    msgs.clearMessages();
    setFollowUpSuggestions([]);
    // "New task" opens a FRESH composer: whatever was left pending in an earlier new chat is dropped, and the chat we are
    // leaving keeps its own tray for when the user comes back to it.
    updateTray(NEW_CHAT_KEY, () => EMPTY_TRAY);
    /* Leaving a chat that still has an unanswered question: remember it, so the
       sidebar keeps the hand for it (the open chat reads the live question
       store, which no longer sees it once the chat is left). */
    if (currentId && currentId !== null && questionPresenceBus.getSnapshot() > 0) {
      setConversationAttention((prev) => (prev[currentId] === 'question' ? prev : { ...prev, [currentId]: 'question' }));
    }
    const previewOwner = previewOwnerRef.current ?? currentId;
    if (previewOwner) stashPreview(previewOwner);
    restorePreview(null);
    saveActiveConversation(null); // Clear — user is on Home
  }, [convos, msgs, stashPreview, restorePreview, updateTray]);

  /* "Skip" on the scanning overlay — always visible, and NOT just hiding the
     overlay over a run that keeps going in the background: it stops the
     scan outright and lands on an actually-clean new chat, not a
     half-finished one the user would see if they reopened it (see
     MessageList/useConversations, which hide/re-hide the auto-scan prompt on
     that half-finished conversation the same way a completed one is
     hidden). Abort first (kills the run before startNewChat's clearMessages
     would otherwise leave it running with no UI watching it), then start
     fresh. */
  const dismissAutoScanning = React.useCallback(() => {
    abort('Skipped the auto site-scan');
    startNewChat();
    setIsAutoScanning(false);
  }, [abort, startNewChat]);

  const markLicenseInvalid = React.useCallback(() => {
    // Same path as a runtime auth_error: surface LicenseOnboarding ("Time to
    // reconnect") immediately, persist so a reload goes straight there, and
    // drop the socket so nothing keeps running against a cleared license.
    setLicenseInvalid(true);
    try { sessionStorage.setItem('ewb-license-invalid', '1'); } catch { /* ignore */ }
    // Suspend first — see the auth_error path: disconnect() alone leaves the
    // reconnect loop free to reopen the socket seconds later.
    wsRef.current?.suspendReconnect();
    wsRef.current?.disconnect();
  }, []);

  // C1: memoize the context value so consumers don't re-render on every render
  // of the provider (the object was rebuilt fresh each tick → new reference →
  // every useChat() consumer re-rendered on any state change anywhere). The
  // deps array is exhaustive: it lists EVERY value referenced in the object
  // below — all state, all useState setters, all useCallback'd actions, and all
  // derived hook values (convos.*, msgs.*, todos.*). Including stable refs
  // (setters / useCallbacks) is harmless and guards against stale closures.
  selectConversationRef.current = selectConversation;

  const workspaceBlocked = workspaceAdmission !== null;

  const value: ChatContextValue = React.useMemo(() => ({
    connectionStatus,
    workspaceBlocked,
    error,
    licenseInvalid,
    markLicenseInvalid,
    conversations: convos.conversations,
    currentConversation: convos.currentConversation,
    isLoadingConversations: convos.isLoading,
    isLoadingMessages: convos.isLoadingMessages,
    hasMoreConversations: convos.hasMore,
    selectConversation,
    createConversation,
    deleteConversation,
    searchConversations: convos.loadConversations,
    startNewChat,
    loadMoreConversations: convos.loadMore,
    updateConversation: convos.updateConversation,
    toggleFavorite: convos.toggleFavorite,
    messages: msgs.messages,
    isStreaming: msgs.isStreaming,
    isThinking: msgs.isThinking,
    thinkingDuration: msgs.thinkingDuration,
    isProcessing,
    isRunActive,
    isCompacting,
    runStopped,
    processingStage,
    isAutoScanning,
    autoScanEligible,
    dismissAutoScanning,
    sendMessage,
    abort,
    sendMessageFeedback,
    clearContext,
    compactConversation,
    steerRun,
    attachedFiles,
    addAttachedFiles,
    attachSkill,
    attachExistingFile,
    removeAttachedFile,
    clearAttachedFiles,
    referencedConversations,
    attachConversationRef,
    removeConversationRef,
    pendingPermission,
    approvePermission,
    denyPermission,
    model,
    setModel,
    providerChoices: visibleProviderChoices,
    providerSwitchPending,
    providerModelUnavailable,
    modelReady,
    effort,
    effortLevels,
    setEffort,
    defaultModel,
    setDefaultModel,
    defaultModelReady,
    autoAllowTools,
    setAutoAllowTools,
    allowToolFromNowOn,
    allowAllFromNowOn,
    autoAllowGated,
    setAutoAllowGated,
    autoPlan,
    setAutoPlan,
    credits,
    creditsExhaustedNonce,
    agentSupply,
    applyCreditsBalance,
    pausedTaskConversationId,
    resumeTask,
    carriedTodos,
    usage,
    currentTodos: todos.currentTodos,
    completedCount: todos.completedCount,
    totalCount: todos.totalCount,
    currentAgent,
    switchAgent,
    plans,
    scrapedPages,
    moodboard,
    requestLatestMoodboard,
    moodboardOpenNonce,
    mediaGallery,
    browserPreview,
    sendPreviewAction,
    widgetPreview,
    setWidgetPreview,
    pagePreview,
    setPagePreview,
    artifactPreview,
    previewRevealing,
    previewOwnerId,
    openArtifactPreview,
    closeArtifactPreview,
    openPagePreview,
    openedDocs,
    activeDocId,
    openDocFile,
    switchDocFile,
    closeDocFile,
    setActiveDocId,
    workspaceFilesVersion,
    openedCode,
    activeCodeId,
    openCodeFile,
    switchCodeFile,
    closeCodeTab,
    setActiveCodeId,
    openedSkills,
    activeSkillId,
    openSkillTab,
    closeSkillTab,
    closeSkillTabByName,
    setActiveSkillId,
    mcpStatus,
    followUpSuggestions,
    isProcessActive,
    processingConversationId,
    conversationAttention,
    notifications,
    dismissNotification,
    pushNotification,
    triggerComposioMcpReload,
    triggerConnectorMcpRefresh,
    notifyComposioDisconnect,
    ticketUnreadCount,
    resetTicketUnreadCount,
    sendQuestionAnswer,
    sendRevisionSelection,
  }), [
    connectionStatus,
    workspaceBlocked,
    error,
    licenseInvalid,
    markLicenseInvalid,
    convos.conversations,
    convos.currentConversation,
    convos.isLoading,
    convos.isLoadingMessages,
    convos.hasMore,
    selectConversation,
    createConversation,
    deleteConversation,
    convos.loadConversations,
    startNewChat,
    convos.loadMore,
    convos.updateConversation,
    convos.toggleFavorite,
    msgs.messages,
    msgs.isStreaming,
    msgs.isThinking,
    msgs.thinkingDuration,
    isProcessing,
    isRunActive,
    isCompacting,
    runStopped,
    processingStage,
    isAutoScanning,
    autoScanEligible,
    dismissAutoScanning,
    sendMessage,
    abort,
    sendMessageFeedback,
    clearContext,
    compactConversation,
    steerRun,
    attachedFiles,
    addAttachedFiles,
    attachSkill,
    attachExistingFile,
    removeAttachedFile,
    clearAttachedFiles,
    referencedConversations,
    attachConversationRef,
    removeConversationRef,
    pendingPermission,
    approvePermission,
    denyPermission,
    model,
    setModel,
    visibleProviderChoices,
    providerSwitchPending,
    providerModelUnavailable,
    modelReady,
    effort,
    effortLevels,
    setEffort,
    defaultModel,
    setDefaultModel,
    defaultModelReady,
    autoAllowTools,
    setAutoAllowTools,
    autoPlan,
    setAutoPlan,
    credits,
    creditsExhaustedNonce,
    agentSupply,
    applyCreditsBalance,
    pausedTaskConversationId,
    resumeTask,
    carriedTodos,
    usage,
    todos.currentTodos,
    todos.completedCount,
    todos.totalCount,
    currentAgent,
    switchAgent,
    plans,
    scrapedPages,
    moodboard,
    requestLatestMoodboard,
    moodboardOpenNonce,
    mediaGallery,
    browserPreview,
    sendPreviewAction,
    widgetPreview,
    setWidgetPreview,
    pagePreview,
    setPagePreview,
    artifactPreview,
    previewRevealing,
    previewOwnerId,
    openArtifactPreview,
    closeArtifactPreview,
    openPagePreview,
    openedDocs,
    activeDocId,
    openDocFile,
    switchDocFile,
    closeDocFile,
    setActiveDocId,
    workspaceFilesVersion,
    openedCode,
    activeCodeId,
    openCodeFile,
    switchCodeFile,
    closeCodeTab,
    setActiveCodeId,
    openedSkills,
    activeSkillId,
    openSkillTab,
    closeSkillTab,
    closeSkillTabByName,
    setActiveSkillId,
    mcpStatus,
    followUpSuggestions,
    isProcessActive,
    processingConversationId,
    conversationAttention,
    notifications,
    dismissNotification,
    pushNotification,
    triggerComposioMcpReload,
    triggerConnectorMcpRefresh,
    notifyComposioDisconnect,
    ticketUnreadCount,
    resetTicketUnreadCount,
    sendQuestionAnswer,
    sendRevisionSelection,
  ]);

  return (
    <ChatContext.Provider value={value}>
      {children}
    </ChatContext.Provider>
  );
}

export function useChat(): ChatContextValue {
  const ctx = React.useContext(ChatContext);
  if (!ctx) throw new Error('useChat must be used within ChatProvider');
  return ctx;
}
