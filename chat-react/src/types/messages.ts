// WebSocket message types
export type WSMessageType =
  | 'auth'
  | 'auth_error'
  | 'connected'
  | 'prompt'
  | 'stream_event'
  | 'assistant_message'
  | 'tool_use'
  | 'tool_result'
  | 'permission_request'
  | 'permission_expired'
  | 'result'
  | 'error'
  | 'credits_info'
  | 'credit_consumed'
  | 'credits_deducted'
  | 'credits_reconciled'
  | 'credits_exhausted'
  | 'provider_key_problem'
  | 'supply_info'
  | 'credit_refunded'
  | 'feedback_request'
  | 'task_paused'
  | 'conversation_created'
  | 'conversation_title_updated'
  | 'follow_up_suggestions'
  | 'triage'
  | 'mcp_setup_complete'
  | 'mcp_setup_error'
  | 'mcp_status'
  | 'plan_created'
  | 'page_scraped'
  | 'scraped_pages'
  | 'pong'
  | 'user'
  | 'assistant'
  | 'abort_response'
  | 'question_answer_received'
  | 'switch_agent'
  | 'agent_switched'
  | 'get_current_agent'
  | 'current_agent'
  | 'process_end'
  | 'stderr'
  | 'preview_page'
  | 'preview_reload'
  | 'preview_scroll'
  | 'preview_click'
  | 'preview_type'
  | 'preview_highlight'
  | 'preview_get_info'
  | 'usage_update'
  | 'usage_streaming'
  | 'revision_selection'
  | 'compacting'
  | 'compact_result'
  | 'moodboard_update'
  | 'media_gallery_update'
  | 'moodboard_open'
  | 'moodboards_list'
  | 'media_gallery_open'
  | 'process_active'
  | 'session_resume'
  | 'permission_response'
  | 'abort'
  | 'setup_mcp_for_site'
  | 'set_model'
  | 'model_set'
  | 'runtime_selection'
  | 'runtime_selection_error'
  | 'set_runtime_selection'
  | 'get_runtime_selection'
  | 'set_default_model'
  | 'model_default'
  | 'question_answer'
  | 'ping'
  | 'ticket_response'
  | 'mcp_relay_request'
  | 'mcp_relay_response'
  | 'composio_reload_request'
  | 'composio_reload_ready';

// Stream event types from Claude
export type StreamEventType =
  | 'content_block_start'
  | 'content_block_delta'
  | 'content_block_stop'
  | 'message_start'
  | 'message_delta'
  | 'message_stop';

// Tool status
export type ToolStatus = 'pending' | 'running' | 'success' | 'error' | 'permission_required';

// Base WebSocket message
export interface WSMessage {
  type: WSMessageType;
  [key: string]: unknown;
}

// Specific message types
export interface ConnectedMessage extends WSMessage {
  type: 'connected';
  sessionId: string;
  /** This tier's PostHog project key (public write-only token), so a beta/dev/try
   *  site records into its own project instead of the one baked into the plugin. */
  analyticsKey?: string;
  /** Which deployment the backend is ('production' | 'beta' | 'development'),
   *  registered on the plugin's own PostHog events as `environment`. */
  analyticsEnv?: string;
}

export interface CreditsInfoMessage extends WSMessage {
  type: 'credits_info';
  balance: number;
  plan: string;
  // What pays for this workspace's turns (absent on older backends).
  supply?: unknown;
}

// Sent for every admitted turn: the payer can change between turns.
export interface SupplyInfoMessage extends WSMessage {
  type: 'supply_info';
  supply?: unknown;
}

export interface CreditConsumedMessage extends WSMessage {
  type: 'credit_consumed';
  newBalance: number;
  messageId: string;
}

export interface CreditsDeductedMessage extends WSMessage {
  type: 'credits_deducted';
  creditsUsed: number;
  newBalance: number;
  costSoFar: number;
}

export interface CreditsReconciledMessage extends WSMessage {
  type: 'credits_reconciled';
  finalCreditsUsed: number;
  actualCostUsd: number;
  newBalance: number;
}

export interface CreditsExhaustedMessage extends WSMessage {
  type: 'credits_exhausted';
  balance: number;
}

/** The workspace runs on its own AI provider key and the turn was refused:
 *  no key for the selected engine, or the provider rejected it. */
export interface ProviderKeyProblemMessage extends WSMessage {
  type: 'provider_key_problem';
  code: 'KEY_MISSING' | 'KEY_FAILING' | 'SUPPLY_UNAVAILABLE' | 'SUBSCRIPTION_EXPIRED' | 'SUBSCRIPTION_UNAVAILABLE';
}

export interface CreditRefundedMessage extends WSMessage {
  type: 'credit_refunded';
  newBalance: number;
  creditsRefunded?: number;
  reason: string;
}

/** Sent when a turn is cut off by credit exhaustion and a resumable task-list
 *  snapshot was captured — lets the client auto-resume once topped up. */
export interface TaskPausedMessage extends WSMessage {
  type: 'task_paused';
  conversationId: string;
  todoCount: number;
}

export interface AuthErrorMessage extends WSMessage {
  type: 'auth_error';
  message: string;
}

export interface ProcessEndMessage extends WSMessage {
  type: 'process_end';
  code: number | null;
  signal: string | null;
}

export interface StderrMessage extends WSMessage {
  type: 'stderr';
  content: string;
}

export interface McpStatusMessage extends WSMessage {
  type: 'mcp_status';
  agentId: string;
  configured: string[];
  currentConfig: Record<string, unknown>;
}

export interface ConversationCreatedMessage extends WSMessage {
  type: 'conversation_created';
  conversationId: string;
  title?: string;
}

export interface ConversationTitleUpdatedMessage extends WSMessage {
  type: 'conversation_title_updated';
  conversationId: string;
  title: string;
}

export interface FollowUpSuggestionsMessage extends WSMessage {
  type: 'follow_up_suggestions';
  conversationId: string;
  suggestions: string[];
}

export interface StreamEventMessage extends WSMessage {
  type: 'stream_event';
  event: StreamEvent;
  parent_tool_use_id?: string;
}

export interface StreamEvent {
  type: StreamEventType;
  index?: number;
  content_block?: ContentBlock;
  delta?: StreamDelta;
  message?: {
    id: string;
    role: 'assistant';
    model: string;
  };
}

export interface ContentBlock {
  type: 'text' | 'tool_use' | 'thinking' | 'tool_result';
  id?: string;
  text?: string;
  name?: string;
  input?: Record<string, unknown>;
  tool_use_id?: string;
  content?: unknown;
  is_error?: boolean;
}

export interface StreamDelta {
  type: 'text_delta' | 'input_json_delta' | 'thinking_delta';
  text?: string;
  partial_json?: string;
  thinking?: string;
}

export interface ToolUseMessage extends WSMessage {
  type: 'tool_use';
  tool: ToolUseData;
}

export interface ToolUseData {
  id: string;
  name: string;
  displayName: string;
  input: Record<string, unknown>;
  status: ToolStatus;
  parent_tool_use_id?: string;
}

export interface ToolResultMessage extends WSMessage {
  type: 'tool_result';
  /** Bounded live command output; the tool is still running. */
  partial?: boolean;
  toolId: string;
  result: string;
  /** Image blocks the tool answered with, forwarded by the backend next to the
   *  text summary. Base64 payloads or ready-made URLs — normalised by
   *  extractResultImages() at the WS boundary. */
  images?: unknown[];
  isError?: boolean;
  parent_tool_use_id?: string;
  tool_name?: string;
}

/** Set on requests held by the backend's human-approval gate (money, irreversible, outward-facing). */
export interface GatePrompt {
  /** One-time nonce: an approval only counts when it echoes this (gateAck). */
  nonce: string;
  headline: string;
  title: string;
  category: string;
  irreversible: boolean;
  lines: Array<{ label: string; value: string }>;
  note?: string;
  argsHash?: string;
  expiresInMs?: number;
}

export interface PermissionRequestMessage extends WSMessage {
  type: 'permission_request';
  requestId: string;
  tool: string;
  input: Record<string, unknown>;
  description?: string;
  gate?: GatePrompt;
  /** The input shown is a bounded copy of a larger one (the approval still binds to the full arguments). */
  inputTruncated?: boolean;
  /** The backend refused the call instead of prompting: its input was too large to review. */
  refusal?: 'input_too_large';
}

export interface PermissionExpiredMessage extends WSMessage {
  type: 'permission_expired';
  requestId: string;
}

export interface ErrorMessage extends WSMessage {
  type: 'error';
  message: string;
  code?: string;
  retryable?: boolean;
}

export interface ResultMessage extends WSMessage {
  type: 'result';
  content: string;
  duration_ms?: number;
  duration_api_ms?: number;
  cost_usd?: number;
  num_turns?: number;
  /** The run (this turn) the backend filed plugin writes under; "Revert this turn" targets it. */
  wpos_run_id?: string;
}

export interface MessageStats {
  model?: string;
  durationMs?: number;
  durationApiMs?: number;
  costUsd?: number;
  numTurns?: number;
  /** Credits consumed by THIS turn — accumulated from the WS
   *  credits_deducted events and finalized by credits_reconciled. Shown on the
   *  settled "Worked for…" row. */
  creditsUsed?: number;
  /** Thinking effort the turn ran at (ISS-1644); absent for models without one. */
  effort?: string;
  /** The user pressed Stop on this turn; the reply is cut off (ISS-1642). */
  stopped?: boolean;
  /** Undo-ledger run id of this turn (X-WPOS-Run-Id); enables "Revert this turn". */
  runId?: string;
}

export interface TriageMessage extends WSMessage {
  type: 'triage';
  agentName: string;
  agentDescription: string;
}

export interface PlanCreatedMessage extends WSMessage {
  type: 'plan_created';
  plan: {
    id: string;
    title: string;
    filename: string;
    content_preview?: string;
    created_at: string;
    updated_at: string;
  };
}

export interface PageScrapedMessage extends WSMessage {
  type: 'page_scraped';
  url: string;
  title: string;
  path: string;
}

export interface ScrapedPagesMessage extends WSMessage {
  type: 'scraped_pages';
  pages: Array<{
    url: string;
    title: string;
    path: string;
  }>;
}

export interface AgentSwitchedMessage extends WSMessage {
  type: 'agent_switched';
  agent: {
    id: string;
    name: string;
    description: string;
    icon: string;
  };
}

export interface CurrentAgentMessage extends WSMessage {
  type: 'current_agent';
  agent: {
    id: string;
    name: string;
    description: string;
    icon: string;
  };
}

export interface McpSetupCompleteMessage extends WSMessage {
  type: 'mcp_setup_complete';
  siteId: string;
  configured: string[];
}

export interface McpSetupErrorMessage extends WSMessage {
  type: 'mcp_setup_error';
  error: string;
  code?: string;
  /** Why, when the backend can say. 'no_credentials' = it has never been sent
   *  this site's MCP key; 'stale_credentials' = the key it holds is rejected. */
  reason?: 'no_credentials' | 'stale_credentials';
  /**
   * What would fix it, when something here can.
   *
   * 'resync' means: ask THIS site to re-send its MCP key, then retry setup. The
   * backend cannot do that itself — the plugin's resync endpoint requires a
   * WordPress admin session and the backend has no cookie, while its usual
   * machine credential is the very key that is missing or wrong. This page does
   * have that session, so the round trip lands here.
   */
  action?: 'resync';
  /** True when a retry can plausibly fix it, so the banner can stay down. */
  recoverable?: boolean;
}

export interface PreviewPageMessage extends WSMessage {
  type: 'preview_page';
  url: string;
  viewport?: 'mobile' | 'tablet' | 'desktop';
}

export interface PreviewReloadMessage extends WSMessage {
  type: 'preview_reload';
}

export interface PreviewScrollMessage extends WSMessage {
  type: 'preview_scroll';
  to?: 'top' | 'bottom' | number;
  selector?: string;
}

export interface PreviewClickMessage extends WSMessage {
  type: 'preview_click';
  selector: string;
}

export interface PreviewTypeMessage extends WSMessage {
  type: 'preview_type';
  selector: string;
  text: string;
}

export interface PreviewHighlightMessage extends WSMessage {
  type: 'preview_highlight';
  selector: string;
  duration?: number;
}

export interface PreviewGetInfoMessage extends WSMessage {
  type: 'preview_get_info';
}

// Usage tracking messages
export interface UsageUpdateMessage extends WSMessage {
  type: 'usage_update';
  inputTokens: number;
  outputTokens: number;
  cacheCreationTokens: number;
  cacheReadTokens: number;
  totalCostUsd: number;
  durationMs: number;
  durationApiMs: number;
  numTurns: number;
  contextWindow: number;
  maxOutputTokens: number;
  model: string;
  sessionTotals: {
    totalInputTokens: number;
    totalOutputTokens: number;
    totalCost: number;
  };
}

export interface UsageStreamingMessage extends WSMessage {
  type: 'usage_streaming';
  outputTokens: number;
  inputTokens?: number;
  cacheCreationTokens?: number;
  cacheReadTokens?: number;
}

export interface CompactingMessage extends WSMessage {
  type: 'compacting';
  active: boolean;
}

/** Outcome of a context compaction (backend manualCompaction.js). */
export interface CompactResultMessage extends WSMessage {
  type: 'compact_result';
  ok: boolean;
  trigger?: 'manual' | 'auto';
  preTokens?: number | null;
  postTokens?: number | null;
  /** Plain, user-facing reason when ok is false. */
  message?: string;
}

export interface MoodboardUpdateMessage extends WSMessage {
  type: 'moodboard_update';
  /** Set on the backend's reply to our own load_moodboard (a saved copy). */
  requested?: boolean;
  moodboard: {
    name: string;
    tone?: string;
    industry?: string;
    entries: Array<{
      id: string;
      type: string;
      data: any;
      created_at: string;
    }>;
  };
}

export interface MediaGalleryUpdateMessage extends WSMessage {
  type: 'media_gallery_update';
  gallery: {
    assets: Array<{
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
    }>;
    style_prompt_prefix?: string;
    theme_ref?: string;
  };
}

export interface MoodboardsListMessage extends WSMessage {
  type: 'moodboards_list';
  /** Newest first. Metadata only — load_moodboard fetches the entries. */
  moodboards: Array<{ name: string; tone?: string; industry?: string; updated_at?: string; entries_count?: number }>;
}

export interface MoodboardOpenMessage extends WSMessage {
  type: 'moodboard_open';
  name: string;
}

export interface MediaGalleryOpenMessage extends WSMessage {
  type: 'media_gallery_open';
  name: string;
}

export interface SessionResumeMessage extends WSMessage {
  type: 'session_resume';
  isProcessing: boolean;
  isCompacting: boolean;
  accumulatedText: string;
  agentId: string;
  /** Conversation the resumed turn belongs to, so the frontend can key its
   *  convo-scoped processing state and re-arm the watchdog. Backend-supplied. */
  conversationId?: string | null;
  /** DB row the partial reply is saved under — merge into it, don't append. */
  messageId?: string | null;
  /** The running turn's tools so far; a TodoWrite carries the full task list. */
  tools?: Array<{
    id: string;
    name: string;
    status?: string;
    input?: Record<string, unknown>;
    result?: string;
  }>;
  todos?: Array<Record<string, unknown>> | null;
  startedAt?: number | null;
}

// Outgoing message types
export interface AuthMessage {
  type: 'auth';
  token: string;
  conversationId?: string;
  analyticsConsent?: boolean;
}

export interface PromptMessage {
  type: 'prompt';
  prompt: string;
  /** Idempotency key: a prompt replayed after a dead socket carries the same
   *  id, and the backend acknowledges it (prompt_duplicate) instead of running
   *  it again. */
  clientMessageId?: string;
  conversationId?: string;
  files?: UploadedFile[];
  /** Ids of chats dragged into the composer as context for this message. */
  conversationRefs?: string[];
  /** Settings → Auto plan is on: plan and wait for approval before any write. */
  autoPlan?: boolean;
  /** Explicit ask to continue a task paused by credit exhaustion — set only
   *  by the auto-resume-on-topup flow or a "Resume task" click, never by a
   *  normal typed message (so an unrelated ask never revives the old task). */
  resumePausedTask?: boolean;
  /**
   * Right-panel surfaces this handover withholds, sent so the agent refuses
   * the work behind a hidden panel instead of doing it in chat.
   *
   * Per-prompt, because the toggle can move mid-conversation. Omitted entirely
   * when nothing is withheld. NOT an authorisation boundary — it is computed
   * in the client's browser and the backend treats it as site-owner policy for
   * a cooperating user; anything that must hold regardless is enforced in the
   * plugin's REST layer.
   */
  blockedCapabilities?: Array<{ key: string; label: string; capability: string }>;
}


export interface PermissionResponseMessage {
  type: 'permission_response';
  requestId: string;
  approved: boolean;
  /** Echo of GatePrompt.nonce; required for an approval of a gated request. */
  gateAck?: string;
}

export interface AbortMessage {
  type: 'abort_response';
}

// File upload types
export interface UploadedFile {
  id: string;
  name: string;
  type: string;
  size: number;
  path?: string;
  previewUrl?: string;
  content?: string;
  /** Set when the file lives in the WordPress media library (uploaded straight
   *  to WP, not the workspace disk). `wpMediaId` is the attachment ID and
   *  `wpUrl` its public URL — passed to the agent so "use this as the header"
   *  resolves to the already-uploaded attachment instead of re-uploading. */
  wpMediaId?: number;
  wpUrl?: string;
}

// Question types for AskUserQuestion tool
export interface QuestionOption {
  label: string;
  description?: string;
}

export interface Question {
  question: string;
  header: string;
  options: QuestionOption[];
  multiSelect: boolean;
}

export interface AskUserQuestionInput {
  questions: Question[];
}

// Widget revision types for select_widget_revision tool
export interface WidgetRevision {
  id: number;
  widget_id: number;
  created_at: string;
  created_by: number | null;
  summary?: string | null;
}

export interface SelectWidgetRevisionInput {
  widget_id: number;
  widget_name: string;
  widget_title: string;
  revisions: WidgetRevision[];
  requiresUserSelection: boolean;
  message?: string;
}
