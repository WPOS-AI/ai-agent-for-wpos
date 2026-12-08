import * as React from 'react';
import { conversationsApi } from '../services/api';
import { formatToolDisplayName } from '../utils/toolDisplayName';
import { orderRestoredMessages } from '../utils/turnBoundary';
import { isAutoScanPrompt } from '../utils/autoScan';
import type { Conversation, Message } from '../types';
import { t as translate } from '../i18n';

/**
 * Restore paragraph breaks in a stored assistant message.
 *
 * The backend concatenates a turn's streamed text blocks with NO separator, so
 * on reload the steps run together ("...page.Let me check...exist.There's...").
 * We re-insert a blank line wherever sentence-ending punctuation is IMMEDIATELY
 * followed (no space) by the start of a new block — a capital letter, a
 * markdown header (`## `), or bold (`**Word`). Normal, correctly-spaced
 * sentences ("...page. Let me...") have a space after the period, and
 * mid-sentence abbreviations ("a, b, etc. Then") are spaced too, so neither is
 * touched — only true zero-gap block boundaries match.
 *
 * Code is never altered: fenced ``` blocks and inline `code` spans are split
 * out and passed through verbatim, so legit code like `foo.Bar()` is safe.
 *
 * This is a display-side normalization; the proper fix is for the backend to
 * store the blocks with separators (or per-step messages).
 */
const MERGED_BOUNDARY_RE = /([a-z0-9)\]'"%])([.!?])(?=[A-Z]|#{1,6}\s|\*\*[A-Za-z0-9])/g;

function restoreParagraphBreaks(content: string): string {
  if (!content) return content;
  // Split on fenced code blocks first; odd indices are the code blocks.
  return content
    .split(/(```[\s\S]*?```)/g)
    .map((chunk, i) => {
      if (i % 2 === 1) return chunk; // fenced code — leave verbatim
      // Within prose, also leave inline `code` spans untouched.
      return chunk
        .split(/(`[^`]*`)/g)
        .map((seg, j) => (j % 2 === 1 ? seg : seg.replace(MERGED_BOUNDARY_RE, '$1$2\n\n')))
        .join('');
    })
    .join('');
}

/**
 * Rebuild a reloaded message's `metadata.stats` from the flat fields the
 * backend persists, so the "Worked for Xm Ys · N credits used" footer renders
 * after a page reload (kanban #777). The live UI (handleResult / stampTurnCredits)
 * stamps `metadata.stats.{durationMs, creditsUsed}`, but the backend stores them
 * flat (`durationMs`, `creditsConsumed`, `costUsd`, `numTurns`) in the message
 * metadata JSON. Map the persisted fields back into the `stats` shape; fall back
 * to the dedicated DB columns when metadata is absent (older messages).
 */
function restoreStats(msg: any): Record<string, any> | undefined {
  const meta = (msg && typeof msg.metadata === 'object' && msg.metadata) || {};
  const existingStats = (meta.stats && typeof meta.stats === 'object') ? meta.stats : {};

  const durationMs = meta.durationMs ?? existingStats.durationMs;
  const creditsUsed = meta.creditsConsumed ?? msg?.credits_consumed ?? existingStats.creditsUsed;
  const costUsd = meta.costUsd ?? msg?.cost_usd ?? existingStats.costUsd;
  const numTurns = meta.numTurns ?? msg?.num_turns ?? existingStats.numTurns;
  const model = meta.model ?? existingStats.model;
  const effort = meta.effort ?? existingStats.effort;

  const stats: Record<string, any> = { ...existingStats };
  if (durationMs != null) stats.durationMs = durationMs;
  if (creditsUsed != null) stats.creditsUsed = creditsUsed;
  if (costUsd != null) stats.costUsd = costUsd;
  if (numTurns != null) stats.numTurns = numTurns;
  if (model != null) stats.model = model;
  if (effort != null) stats.effort = effort;
  if (meta.stopped) stats.stopped = true;

  const hasStats = Object.keys(stats).length > 0;
  // Preserve the rest of the persisted metadata (e.g. `feedback` — the saved
  // like/dislike rating) even when there are no stats, so the thumbs state
  // survives reload.
  if (!hasStats && Object.keys(meta).length === 0) return undefined;
  return hasStats ? { ...meta, stats } : { ...meta };
}

/**
 * Rebuild a reloaded message's tool list from the lightweight entries the
 * backend persists in metadata.tools (#777). Each entry is { id, name, status }
 * — fill in the rest of the ToolUse shape so ToolActivityGroup / ToolUseDisplay
 * render it exactly like a live tool (displayName uses the same name → spaced
 * fallback; empty input simply hides the expandable "Input" section).
 */
function restoreTools(msg: any): any[] {
  const raw = (msg?.metadata && Array.isArray(msg.metadata.tools))
    ? msg.metadata.tools
    : (Array.isArray(msg?.tools) ? msg.tools : []);
  return raw.map((t: any) => ({
    id: t.id,
    name: t.name,
    displayName: t.displayName || formatToolDisplayName(t.name, t.input),
    input: t.input || {},
    status: t.status || 'success',
    result: t.result,
    isError: t.status === 'error' || t.isError,
  }));
}

interface UseConversationsOptions {
  autoLoad?: boolean;
  pageSize?: number;
}

interface UseConversationsReturn {
  conversations: Conversation[];
  currentConversation: Conversation | null;
  currentMessages: Message[];
  isLoading: boolean;
  isLoadingMessages: boolean;
  hasMore: boolean;
  error: string | null;
  loadConversations: (search?: string) => Promise<void>;
  loadMore: () => Promise<void>;
  selectConversation: (id: string) => Promise<void>;
  selectConversationWithoutLoad: (id: string) => void;
  createConversation: (title?: string) => Promise<Conversation>;
  updateConversation: (id: string, data: { title?: string; isFavorite?: boolean }) => Promise<void>;
  /** Set a title the backend already saved (auto/smart title push) on the
   *  list + current conversation — no request, no reload. */
  applyTitle: (id: string, title: string) => void;
  deleteConversation: (id: string) => Promise<void>;
  toggleFavorite: (id: string) => Promise<void>;
  clearCurrentConversation: () => void;
  setCurrentMessages: React.Dispatch<React.SetStateAction<Message[]>>;
}

export function useConversations(options: UseConversationsOptions = {}): UseConversationsReturn {
  const { autoLoad = true, pageSize = 20 } = options;

  const [conversations, setConversations] = React.useState<Conversation[]>([]);
  const [currentConversation, setCurrentConversation] = React.useState<Conversation | null>(null);
  const [currentMessages, setCurrentMessages] = React.useState<Message[]>([]);
  const [isLoading, setIsLoading] = React.useState(false);
  const [isLoadingMessages, setIsLoadingMessages] = React.useState(false);
  const [hasMore, setHasMore] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [page, setPage] = React.useState(1);
  const [searchQuery, setSearchQuery] = React.useState('');
  // H5: retryCount lives in a ref, not state. As state it was a dependency of
  // loadConversations, so the callback's identity changed on every failure
  // (re-subscribing effects/consumers) and there was no reliable reset path.
  // A ref keeps loadConversations' identity STABLE across retries; we read the
  // live count, bump it on failure, and reset to 0 on success.
  const retryCountRef = React.useRef(0);
  // Tracks the conversation id currently being fetched, to dedup concurrent
  // selectConversation() calls for the same id (see below).
  const loadingConvoIdRef = React.useRef<string | null>(null);
  // H3: monotonic token identifying the most recent selectConversation() call;
  // in-flight responses whose token is no longer current are discarded.
  const selectGenRef = React.useRef(0);
  const maxRetries = 10;
  // Once the cap is hit, further loads are refused only for this long. A
  // permanent refusal meant a burst of failures (dev backend restarting, a
  // dropped tunnel) froze the sidebar — new chats, titles — until a reload.
  const retryCooldownMs = 30_000;
  const lastFailureAtRef = React.useRef(0);

  const loadConversations = React.useCallback(async (search?: string) => {
    if (retryCountRef.current >= maxRetries) {
      if (Date.now() - lastFailureAtRef.current < retryCooldownMs) {
        console.error('Max retry limit reached for conversations');
        setError(translate('errors.conversations.loadAfterRetries'));
        return;
      }
      retryCountRef.current = 0; // cooled down — give it another go
    }

    setIsLoading(true);
    setError(null);
    setPage(1);
    setSearchQuery(search || '');

    try {
      const result = await conversationsApi.list({
        page: 1,
        limit: pageSize,
        search,
      });

      setConversations(result.conversations);
      setHasMore(result.hasMore);
      retryCountRef.current = 0; // success — reset the retry counter
    } catch (err) {
      const message = err instanceof Error ? err.message : translate('errors.conversations.loadList');
      setError(message);
      retryCountRef.current += 1;
      lastFailureAtRef.current = Date.now();
    } finally {
      setIsLoading(false);
    }
  }, [pageSize]);

  const loadMore = React.useCallback(async () => {
    if (isLoading || !hasMore) return;

    setIsLoading(true);
    const nextPage = page + 1;

    try {
      const result = await conversationsApi.list({
        page: nextPage,
        limit: pageSize,
        search: searchQuery || undefined,
      });

      setConversations((prev) => [...prev, ...result.conversations]);
      setHasMore(result.hasMore);
      setPage(nextPage);
    } catch (err) {
      console.error('Failed to load more conversations:', err);
    } finally {
      setIsLoading(false);
    }
  }, [isLoading, hasMore, page, pageSize, searchQuery]);

  const selectConversation = React.useCallback(async (id: string) => {
    if (currentConversation?.id === id) return;
    // Dedup concurrent loads of the SAME conversation. On page reload two
    // restore paths (the parallel REST kick-off + a tab-sync effect) can both
    // call selectConversation(savedId) before currentConversation is set, which
    // fired GET /conversations/{id} twice. Skip if that id is already loading.
    if (loadingConvoIdRef.current === id) return;
    loadingConvoIdRef.current = id;

    // H3: conversation-switch race. Selecting A then B could let a slow A
    // response resolve AFTER B and overwrite B's messages. Stamp each call with
    // a monotonically increasing generation token; only the LATEST request is
    // allowed to commit its result. Any earlier (stale) response is ignored.
    const requestGen = ++selectGenRef.current;

    setIsLoadingMessages(true);
    setError(null);

    try {
      const result = await conversationsApi.get(id);

      // A newer selectConversation() started while this fetch was in flight —
      // discard this stale result so it can't clobber the newer selection.
      if (requestGen !== selectGenRef.current) return;

      const transformedMessages = result.messages.map((msg: any) => ({
        id: msg.id,
        clientMessageId: msg.metadata?.clientMessageId,
        role: msg.role,
        // Assistant turns are stored as one blob with the streamed text blocks
        // merged with no separators — restore the paragraph breaks so reloaded
        // responses don't render as a single run-on wall of text (#135).
        content: msg.role === 'assistant' ? restoreParagraphBreaks(msg.content) : msg.content,
        timestamp: msg.created_at ? new Date(msg.created_at).getTime() : Date.now(),
        // Restore the turn's tool list (persisted in metadata.tools by the
        // backend) so the "Worked for …" chevron + MCP tool names come back on
        // reload (#777). Normalised to the live ToolUse shape so the reloaded
        // row renders identically (displayName falls back to the same
        // name → spaced transform the live stream uses).
        tools: restoreTools(msg),
        thinking: msg.thinking || [],
        // Restore user-message attachments the backend persisted in
        // metadata.attachments (image/media/doc references). Without this a
        // reloaded conversation drops the files the user originally sent.
        // Repair any dead `blob:` preview/path URLs (older rows saved before
        // the backend started rewriting them) by falling back to the hosted
        // WP URL so the thumbnail renders instead of breaking.
        files: Array.isArray(msg.metadata?.attachments) && msg.metadata.attachments.length > 0
          ? msg.metadata.attachments.map((f: any) => {
              const previewUrl = typeof f.previewUrl === 'string' && f.previewUrl.startsWith('blob:')
                ? (f.wpUrl || f.path || undefined)
                : f.previewUrl;
              const path = typeof f.path === 'string' && f.path.startsWith('blob:')
                ? (f.wpUrl || undefined)
                : f.path;
              return { ...f, previewUrl, path };
            })
          : undefined,
        // Rebuild metadata.stats so the "Worked for Xm Ys · N credits used"
        // footer survives a page reload (kanban #777). The backend stores these
        // flat in the message metadata JSON (durationMs, creditsConsumed, …);
        // the live UI reads them from metadata.stats.{durationMs, creditsUsed},
        // so map the persisted fields back into that shape.
        metadata: restoreStats(msg),
        /* The backend stamps `steered: true` on a message that was delivered
           INTO a running turn (#1290 A). Carry it across a reload: without it
           the message reads as an ordinary prompt, and every surface that
           scopes itself to "the last message that started a turn" would split
           the restored transcript there — the turn it actually belonged to cut
           in half. Explicit delivery outcomes preserve failed or uncertain
           messages without claiming that they reached the running turn. */
        steerState: msg.metadata?.steerDelivery === 'next_turn' ? ('next_turn' as const)
          : msg.metadata?.steerDelivery === 'not_delivered' ? ('not_delivered' as const)
          : msg.metadata?.steerDelivery === 'unconfirmed' ? ('unconfirmed' as const)
          : msg.metadata?.steered ? ('delivered' as const) : undefined,
        // Chats the user dragged in as context for this message (backend
        // persists them in metadata.conversationRefs).
        conversationRefs: Array.isArray(msg.metadata?.conversationRefs) && msg.metadata.conversationRefs.length > 0
          ? msg.metadata.conversationRefs
          : undefined,
        // Came from the DB, not from this session's live stream. Consumers that
        // must not resurrect a dead run's state (the Tasks panel) check this.
        restored: true,
        // The auto-scan's synthetic prompt (see ChatContext) is hidden client
        // side the instant it's sent, but that in-memory flag doesn't survive
        // a reload — the backend persists no `hidden` field of its own. Redo
        // the same hide here so it doesn't come back as the user's own chat
        // bubble on the next load of this conversation (PR #353 review).
        hidden: msg.role === 'user' && isAutoScanPrompt(msg.content),
      }));

      setCurrentConversation(result.conversation);
      /* Rows come back ordered by when they were WRITTEN, which puts a steer
         below the reply that answers it — see orderRestoredMessages. */
      setCurrentMessages(orderRestoredMessages(transformedMessages));
    } catch (err) {
      // Only the latest request may surface an error (a stale A failure must
      // not flash an error over a successfully-loaded B).
      if (requestGen === selectGenRef.current) {
        const message = err instanceof Error ? err.message : translate('errors.conversations.loadOne');
        setError(message);
      }
      // Re-throw so callers relying on rejection can react — most
      // importantly the page-reload restore path in ChatContext, which
      // clears the stale sessionStorage conversation id on failure. Without
      // this, a conversation that 404s (deleted, backend restarted with a
      // fresh in-memory/db state, etc.) silently "succeeded" from the
      // caller's point of view: the stale id stays in sessionStorage
      // forever, every future reload retries the same dead id, and the
      // chat area is stuck permanently blank (isLoadingMessages resolves,
      // but currentConversation/messages never populate, so the
      // welcome-screen fallback in ChatArea never kicks in either).
      throw err;
    } finally {
      // Only the latest request owns the loading flag; a stale finally must not
      // clear the spinner the newer request is still showing.
      if (requestGen === selectGenRef.current) {
        setIsLoadingMessages(false);
      }
      if (loadingConvoIdRef.current === id) loadingConvoIdRef.current = null;
    }
  }, [currentConversation?.id]);

  const createConversation = React.useCallback(async (title?: string): Promise<Conversation> => {
    setError(null);

    try {
      const result = await conversationsApi.create(title);
      const newConversation = result.conversation;

      if (!newConversation || !newConversation.id) {
        throw new Error(translate('errors.conversations.invalidResponse'));
      }

      setConversations((prev) => [newConversation, ...prev]);
      setCurrentConversation(newConversation);
      setCurrentMessages([]);

      return newConversation;
    } catch (err) {
      const message = err instanceof Error ? err.message : translate('errors.conversations.create');
      setError(message);
      throw err;
    }
  }, []);

  const updateConversation = React.useCallback(async (
    id: string,
    data: { title?: string; isFavorite?: boolean }
  ) => {
    setError(null);

    try {
      const result = await conversationsApi.update(id, data);
      const updated = result.conversation;

      setConversations((prev) =>
        prev.map((c) => (c.id === id ? updated : c))
      );

      if (currentConversation?.id === id) {
        setCurrentConversation(updated);
      }
    } catch (err) {
      const message = err instanceof Error ? err.message : translate('errors.conversations.update');
      setError(message);
      throw err;
    }
  }, [currentConversation?.id]);

  const applyTitle = React.useCallback((id: string, title: string) => {
    setConversations((prev) => prev.map((c) => (c.id === id && c.title !== title ? { ...c, title } : c)));
    setCurrentConversation((prev) => (prev && prev.id === id && prev.title !== title ? { ...prev, title } : prev));
  }, []);

  const deleteConversation = React.useCallback(async (id: string) => {
    setError(null);

    try {
      await conversationsApi.delete(id);

      setConversations((prev) => prev.filter((c) => c.id !== id));

      if (currentConversation?.id === id) {
        setCurrentConversation(null);
        setCurrentMessages([]);
      }
    } catch (err) {
      const message = err instanceof Error ? err.message : translate('errors.conversations.delete');
      setError(message);
      throw err;
    }
  }, [currentConversation?.id]);

  const toggleFavorite = React.useCallback(async (id: string) => {
    const conversation = conversations.find((c) => c.id === id);
    if (!conversation) return;

    await updateConversation(id, { isFavorite: !conversation.isFavorite });
  }, [conversations, updateConversation]);

  // Switch to a conversation without loading from DB (used when restoring from cache)
  const selectConversationWithoutLoad = React.useCallback((id: string) => {
    ++selectGenRef.current;
    loadingConvoIdRef.current = null;
    setIsLoadingMessages(false);
    const convo = conversations.find(c => c.id === id);
    if (convo) {
      setCurrentConversation(convo);
    } else {
      // Conversation not in list yet — set a minimal placeholder
      setCurrentConversation({ id, title: '', createdAt: 0, updatedAt: 0, lastMessage: '', isFavorite: false, messageCount: 0 });
    }
  }, [conversations]);

  const clearCurrentConversation = React.useCallback(() => {
    ++selectGenRef.current;
    loadingConvoIdRef.current = null;
    setIsLoadingMessages(false);
    setCurrentConversation(null);
    setCurrentMessages([]);
  }, []);

  const hasLoadedRef = React.useRef(false);
  React.useEffect(() => {
    if (autoLoad && !hasLoadedRef.current) {
      hasLoadedRef.current = true;
      loadConversations();
    }
  }, [autoLoad]); // eslint-disable-line react-hooks/exhaustive-deps

  return {
    conversations,
    currentConversation,
    currentMessages,
    isLoading,
    isLoadingMessages,
    hasMore,
    error,
    loadConversations,
    loadMore,
    selectConversation,
    selectConversationWithoutLoad,
    createConversation,
    updateConversation,
    applyTitle,
    deleteConversation,
    toggleFavorite,
    clearCurrentConversation,
    setCurrentMessages,
  };
}
