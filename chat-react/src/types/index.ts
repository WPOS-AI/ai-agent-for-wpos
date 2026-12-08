// Re-export message types
export * from './messages';

import type { UploadedFile } from './messages';

// Application state types
/** A chat dragged into the composer as context for a message. */
export interface ConversationRef {
  id: string;
  title: string;
}

export interface Message {
  id: string;
  role: 'user' | 'assistant';
  content: string;
  timestamp: number;
  tools?: ToolUse[];
  thinking?: ThinkingBlock[];
  isStreaming?: boolean;
  error?: string;
  files?: UploadedFile[];
  /** True for messages rehydrated from the DB (page reload / conversation
   *  switch) rather than received live over the WS this session. The Tasks
   *  panel keys off it so a checklist from a run that ended when the page was
   *  closed doesn't come back as "N active" on refresh. */
  restored?: boolean;
  /** Set only on a message the user sent INTO a turn that was already running
   *  (#1290 A). 'queued' from the moment it enters the thread until the backend
   *  acknowledges writing it to the live agent's stdin, then 'delivered'.
   *
   *  It exists because the two states are indistinguishable otherwise: a
   *  mid-run message renders as an ordinary user bubble, so a user who does not
   *  get an immediate reply cannot tell whether the agent has their correction
   *  or whether it went nowhere. Undefined on every ordinary prompt — those
   *  start their own turn, and the run indicator already says so. */
  clientMessageId?: string;
  steerState?: 'queued' | 'delivered' | 'unconfirmed' | 'next_turn' | 'not_delivered';
  /** Chats the user dragged into the composer for this message. */
  conversationRefs?: ConversationRef[];
  /** True for the synthetic auto-scan prompt (ChatContext's AUTO_SCAN_PROMPT)
   *  — sent to the backend like any other message so the agent has it as
   *  context, but never rendered: the user never typed it, so echoing it
   *  back as a chat bubble would look like a stray glitch rather than the
   *  agent's own initiative. MessageList filters these out of the transcript. */
  hidden?: boolean;
  metadata?: {
    todos?: TodoList;
    [key: string]: unknown;
  };
}

export interface SubagentLogEntry {
  timestamp: number;
  level: 'info' | 'tool' | 'error' | 'success' | 'text';
  message: string;
  toolName?: string;
  toolStatus?: 'running' | 'success' | 'error';
}

export interface ToolUse {
  id: string;
  name: string;
  displayName: string;
  input: Record<string, unknown>;
  status: 'pending' | 'running' | 'success' | 'error' | 'permission_required';
  result?: string;
  /** Renderable URLs for images the tool answered with (screenshots come back
   *  as base64 image blocks → data URLs) or wrote into the workspace. Shown
   *  inline in the result pane instead of just the filename. */
  resultImages?: string[];
  isError?: boolean;
  isCollapsed?: boolean;
  isStreaming?: boolean;
  streamingInput?: string;
  subagentLogs?: SubagentLogEntry[];
}

export interface ThinkingBlock {
  id: string;
  content: string;
  isCollapsed?: boolean;
}

// Todo types
export interface TodoItem {
  content: string;
  status: 'pending' | 'in_progress' | 'completed';
  activeForm?: string;
}

export interface TodoList {
  todos: TodoItem[];
  updatedAt: number;
}

export interface Conversation {
  id: string;
  title: string;
  lastMessage: string;
  updatedAt: number;
  createdAt: number;
  isFavorite: boolean;
  messageCount: number;
  agentId?: string;
}

export interface Plan {
  id: string;
  path: string;
  content: string;
  createdAt: number;
}

export interface ScrapedPage {
  url: string;
  title: string;
  path: string;
  scrapedAt: number;
}

// Permission modal types
export interface PermissionRequest {
  requestId: string;
  tool: string;
  input: Record<string, unknown>;
  description?: string;
  /** Human-approval gate prompt: never auto-allowed, no "Allow all". */
  gate?: import('./messages').GatePrompt;
  /** The input shown is a bounded copy of a larger one. */
  inputTruncated?: boolean;
  /** The call was refused (nothing to approve): its input was too large to review. */
  refusal?: 'input_too_large';
}

// Credits/Account types
export interface CreditsInfo {
  credits: number;
  plan: string;
  /**
   * Full plan allowance (current balance + credits already used), when the
   * backend has reported it (via the /license-info or license-activation HTTP
   * responses, which carry `credits.used`). Lets the usage-warning compute a
   * real "% used" — `(total - credits) / total` — instead of relying on the
   * hardcoded PLAN_LIMITS table, which is wrong for plans like `internal`.
   * Undefined until an HTTP source fills it; the WS balance updates preserve it.
   */
  total?: number;
}

// Usage tracking types
export interface UsageData {
  lastRequest: {
    inputTokens: number;
    outputTokens: number;
    cacheCreationTokens: number;
    cacheReadTokens: number;
    totalCostUsd: number;
    durationMs: number;
    durationApiMs: number;
  } | null;
  sessionTotals: {
    totalInputTokens: number;
    totalOutputTokens: number;
    totalCost: number;
  };
  streamingOutputTokens: number;
  contextWindow: number;
  maxOutputTokens: number;
  model: string;
}

// Agent types
export interface Agent {
  id: string;
  name: string;
  description: string;
  icon: string;
}

// Moodboard types
export interface MoodboardEntry {
  id: string;
  /** The backend's entry types (design-research add_to_moodboard). Kept open:
   *  a newer backend may add one, and the panel skips what it can't draw. */
  type: 'screenshot' | 'palette' | 'typography' | 'brand_asset' | 'generated_media' | 'note' | (string & {});
  data: Record<string, unknown>;
  created_at: string;
}

export interface Moodboard {
  name: string;
  tone?: string;
  industry?: string;
  entries: MoodboardEntry[];
}

// Media Gallery types
export interface MediaAsset {
  id: string;
  usage: string;
  prompt: string;
  style?: string;
  aspect_ratio?: string;
  seed?: number;
  local_path?: string;
  wp_url?: string;
  wp_attachment_id?: number;
  status: 'pending' | 'approved' | 'rejected';
}

export interface MediaGallery {
  assets: MediaAsset[];
  style_prompt_prefix?: string;
  theme_ref?: string;
}

// Design System types
export interface DesignSystemToken {
  name: string;
  type: 'color' | 'typography' | 'spacing' | 'shadow' | 'radius';
  value: string;
  category?: string;
}

// Widget types
export interface Widget {
  id: number;
  name: string;
  title: string;
  icon: string;
  is_active: boolean;
  created_at: string;
  updated_at: string;
}

// Browser Preview types
export interface BrowserPreviewState {
  url: string;
  viewport?: 'mobile' | 'tablet' | 'desktop';
  isConnected: boolean;
  inactive?: boolean;
}

// MCP Status types
export interface McpStatus {
  agentId: string;
  configured: string[];
  currentConfig: Record<string, unknown>;
}

// Connection status
export type ConnectionStatus = 'disconnected' | 'connecting' | 'connected' | 'error' | 'reconnecting' | 'restarting';

// Preview Command for AI-controlled preview interactions
export type PreviewCommand =
  | { type: 'reload' }
  | { type: 'scroll'; to?: 'top' | 'bottom' | number; selector?: string }
  | { type: 'click'; selector: string }
  | { type: 'type'; selector: string; text: string }
  | { type: 'highlight'; selector: string; duration?: number }
  | { type: 'get_info' };

// Chat state
export interface ChatState {
  messages: Message[];
  conversations: Conversation[];
  currentConversationId: string | null;
  isLoading: boolean;
  isStreaming: boolean;
  connectionStatus: ConnectionStatus;
  credits: CreditsInfo | null;
  error: string | null;
  pendingPermission: PermissionRequest | null;
  plans: Plan[];
  scrapedPages: ScrapedPage[];
  currentAgent: Agent | null;
}

// Config passed from PHP
export interface WPChatNextConfig {
  wsUrl: string;
  restUrl: string;
  // ?rest_route= form of restUrl — routes without any rewrite rules. Used by
  // LicenseOnboarding as a retry when the pretty /wp-json/ form 404s (#1171).
  restUrlFallback?: string;
  nonce: string;
  token: string;
  siteId: string;
  siteName: string;
  // Writing direction of the admin locale ('ltr' | 'rtl'); see utils/direction.
  textDirection?: 'ltr' | 'rtl';
  // The user's saved Settings → Language choice ('auto' follows WordPress)
  // and WordPress's own direction, so Settings can switch it live.
  textDirectionPreference?: 'auto' | 'ltr' | 'rtl';
  wpTextDirection?: 'ltr' | 'rtl';
  // UI language: the resolved code ('ur', 'zh-CN'…), the user's saved choice
  // ('auto' = the WordPress language), and the WordPress user locale.
  uiLanguage?: string;
  uiLanguagePreference?: string;
  wpLocale?: string;
  // '1' when the "Revert this turn" affordance is on (undo ledger present, admin,
  // option wpos_undo_revert_ui not '0'). Presentation only: the route checks
  // manage_options itself.
  undoRevertUi?: boolean | string;
  userId: number;
  userName: string;
  userEmail: string;
  adminUrl: string;
  ajaxUrl: string;
  pluginUrl: string;
  version: string;
  /** 'free' (WordPress.org package) or 'full' (direct build). */
  edition?: 'free' | 'full';
  /** FULL_ONLY feature map from Edition::features(). Read features.<name>; undefined means true. */
  features?: Record<string, boolean>;
  /** Free edition: the hosted WPOS MCP server URL for "Connect an AI client". Absent / '' / null in the full edition. */
  mcpConnect?: { url: string } | string | null;
  apiUrl: string;
  // Preferred page builder selected in Settings (gutenberg|elementor).
  // Forwarded to the backend in the setup_mcp_for_site WS handshake so pages
  // are built/edited with the chosen builder. Absent → backend defaults.
  preferredEditor?: string;
  posthogKey?: string;
  /** JSON string read only by utils/posthogLoader.ts, after opt-in. */
  posthogMeta?: string;
  /** The page renders '1' / '0' (wp_localize_script stringifies); read it through isAnalyticsEnabled(). */
  analyticsEnabled?: boolean | string;
  accountEmail?: string;
  accountId?: string;
  updateAvailable?: boolean;
  updateVersion?: string;
  updateNonce?: string;
  pluginFile?: string;
  needsLicense?: boolean | string;
  licenseValid?: boolean | string;
  // everActivated — '1' if this site has ever had a valid license (even if the
  // key was later removed). Lets the onboarding screen show "Welcome back"
  // (reconnect) instead of "Welcome" for returning users. See LicenseOnboarding.
  everActivated?: boolean | string;
  // isStagingDomain — '1' on a dev/staging install (WP Engine staging,
  // .local/.test, ngrok — see PHP's DomainLock::isStagingDomain). Already
  // used to suppress the "update available" nag on these installs; the auto
  // site-scan (see `siteScanned` below) skips them too. NOT how our own
  // trial sandboxes are detected — see `isTrialSandbox`.
  isStagingDomain?: boolean | string;
  // isTrialSandbox — '1' inside one of our own disposable trial-sandbox
  // containers (try.wpos.ai), detected via the container's TRIAL_ID
  // env var (domain-independent — see PHP's ReactChatPage::getConfig).
  // Only skips the auto site-scan; unrelated to license/domain-lock.
  isTrialSandbox?: boolean | string;
  // localContentCount — how many pages and posts this install holds, as a
  // numeric string. Migrating force-deletes every one of them, so the licence
  // screen says the number before the key is pasted. See LicenseOnboarding.
  localContentCount?: string;
  // siteScanned — '1' once the one-time auto site-scan has fired for THIS
  // SITE (a WP option, read fresh on every page load — see
  // ReactChatPage::getConfig). Site-level, not per-browser: holds across
  // every admin/device that opens this install. See ChatContext's fire
  // effect and settingsApi.siteScan.mark().
  siteScanned?: boolean | string;
  // siteScanConversationId — the conversation id the auto-scan itself
  // created, once known (a WP option). Lets the client exclude that one
  // conversation from the "earlier work" history note by exact id instead
  // of guessing from its title. '' when the scan hasn't run yet.
  siteScanConversationId?: string;
  siteUrl?: string;
  // Credits balance injected by PHP from the cached license-info, as a numeric
  // string ('' when unknown). Lets the credits-exhausted modal show on load
  // without waiting for the WS. See ChatContext `credits` init.
  creditsBalance?: string;
  /* Who this site is connected AS, from the same cached license-info.
   *
   * 'owner' | 'manager' | 'operator', and '1'/'0' for whether they may buy
   * credits — which follows the owner's 'plan.view' grant, not the role. Both
   * are '' when no licence response has been cached yet, and the
   * credits-exhausted modal treats unknown as "allowed" so it keeps its
   * original behaviour rather than hiding the button on a cold start. */
  memberRole?: string;
  canBuyCredits?: string;
  /* The workspace's "Handoff mode" grant, same '1'/'0' shape and the same
     unknown-means-allowed rule: '' on a cold start, and '1' for a site
     connected with the account key, whose owner holds everything. Presentation
     only — the REST routes carry the real refusal. */
  canHandoff?: string;
  /* May they press "Update now"? '1' for an administrator or a member holding
     the sites.updatePlugin grant; '0' hides the banner rather than offering a
     button the route would refuse. Same '' = unknown = allowed rule. */
  canUpdatePlugin?: string;
  /* The rest of the member's grants, same '1'/'0'/'' shape and the same
     unknown-means-allowed rule as canHandoff above. Presentation only — the
     REST routes carry the real refusal.

     `canMigrate` is ONE flag from two grants (sites.migrate, sandbox.migrate).
     The destination install cannot know which one governs the key being pasted
     — that is a property of the SOURCE site — so the plugin opens the door when
     either is held and lets the backend refuse the specific key. */
  canMigrate?: string;
  canViewConnectors?: string;
  canConnectConnectors?: string;
  canDisconnectConnectors?: string;
  canViewHosting?: string;
  canConnectHosting?: string;
  canDisconnectHosting?: string;
  /* Referral programme grants (referrals.view / referrals.share). '1'/'0',
     '' when unknown. */
  canViewReferrals?: string;
  canShareReferrals?: string;
  // Handoff branding + lockout. handoffMode is '1'/'0' (wp_localize_script drops
  // booleans). When it is on, chat may still be visible (show_chat) but Settings
  // stays locked — see isHandoffLocked().
  handoffMode?: boolean | string;
  siteAgentsAvailable?: boolean | string;
  handoffLogoUrl?: string;
  handoffPrimaryColor?: string;
}

// Support Tickets
export interface Ticket {
  id: string;
  /** Owning account / site. The bug recording is stored per-site, so the
   *  serve URL must be built with THIS site_id — not the viewer's current
   *  site — or it 404s when the ticket was filed from another site on the
   *  same account. */
  account_id?: string;
  site_id?: string;
  type: 'bug' | 'feature' | 'question';
  title: string;
  description?: string;
  severity?: string;
  status: 'open' | 'in_progress' | 'resolved' | 'closed';
  priority: string;
  created_at: string;
  updated_at: string;
  response_count?: number;
  unread_count?: number;
  /** Screen recording attached at report time (issue #227). The backend
   *  returns the uploaded file as a relative workspace path under `uploads/`
   *  (e.g. "uploads/bug-recording-….webm"); resolve it to a playable URL with
   *  getArtifactServeUrl() and render it as a <video> in the support thread. */
  recording_path?: string | null;
  /** Alternative shape: an already-resolved attachment object. Either this or
   *  recording_path may be present depending on the backend version. */
  recording?: TicketAttachment | null;
}

/** A file the customer attached to a ticket or a reply (RB-08), as the
 *  ticket detail lists it. Bytes come from GET /tickets/:id/attachments/:id. */
export interface TicketFile {
  id: string;
  name: string;
  type: string;
  size: number;
  /** The reply that carried it; null = attached to the ticket itself. */
  responseId: string | null;
}

/** A file on its way up, inline in the create / reply request. */
export interface TicketAttachmentUpload {
  name: string;
  contentType: string;
  dataBase64: string;
}

/** A video/file attachment carried by a ticket or a ticket response. */
export interface TicketAttachment {
  /** Direct playable/served URL (preferred — set by the backend). */
  url?: string;
  /** Original filename. */
  name?: string;
  /** MIME type, e.g. 'video/webm'. */
  mimeType?: string;
}

export interface TicketResponse {
  id: string;
  author_type: 'admin' | 'user';
  author_name?: string;
  content: string;
  is_read: boolean;
  created_at: string;
  /** Optional video/file attachment on a reply (issue #227). */
  attachment?: TicketAttachment | null;
}

// ── Preview & Inspector types ──

export interface ElementInfo {
  /** URL of the preview page the element was picked on. */
  pageUrl?: string;
  /** Which preview page a pick belongs to, for keeping picks per page. Set on
   *  every pick, unlike pageUrl, which is left out for wp-admin/REST pages so
   *  the preview never returns to one after a task. */
  pageKey?: string;
  tagName: string;
  id?: string;
  classes: string[];
  textContent: string;
  computedStyles: Record<string, string>;
  inlineStyle?: string | null;
  attributes?: Record<string, string>;
  cssSelector: string;
  boundingRect: { x: number; y: number; width: number; height: number };
  widgetContext?: { widgetId: number; widgetName: string } | null;
  ancestorContext?: { tagName: string; classes: string[]; id?: string } | null;
  nthInParent?: { index: number; total: number } | null;
  innerHTML?: string;
  outerHTML?: string;
  /** User's note attached to this specific pick via the preview's Figma-style
   *  comment pin — distinct from the free-text prompt, which applies to the
   *  whole message rather than one element. */
  comment?: string;
}

export interface WidgetPreviewState {
  widgetId: number;
  widgetName?: string;
  widgetTitle?: string;
  previewUrl: string;
}

// Declare global window config — support both wposConfig (ewb) and wpchatNext (wpchat-next)
declare global {
  interface Window {
    wposConfig?: WPChatNextConfig;
    wpchatNext?: WPChatNextConfig;
  }
}
