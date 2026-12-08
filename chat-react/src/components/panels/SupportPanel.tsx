import * as React from 'react';
import { ticketsApi } from '../../services/api';
import { useChat } from '../../context/ChatContext';
import { useLayout } from '../../context/LayoutContext';
import { ticketFocusBus } from '../../services/ticketFocusBus';
import { getArtifactServeUrl } from '../../utils/workspacePath';
import type { Ticket, TicketResponse, TicketAttachment, TicketFile } from '../../types';
import { AttachFileButton, AttachmentChips, MAX_TICKET_FILES, TicketFileList, addTicketFiles, clipboardImages, toAttachmentPayload } from '../support/ticketFiles';
import { isPanelAvailable } from '../../constants/panelCapabilities';
import { useSubPermission } from '../../hooks/useSubPermission';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

/* The user's opening report: the title they typed, then the "Tell us more"
   description, the same as the Workspace Support page (RB-01). */
export function openingMessage(ticket: Ticket): string {
  const title = ticket.title || '';
  const description = ticket.description?.trim();
  return description ? `${title}\n\n${description}` : title;
}

/* Type + severity labels for the list row and ticket header (RB-06). */
const TYPE_LABELS: Record<string, string> = { bug: 'support.type.bug', feature: 'support.type.feature', question: 'support.type.question' };
const SEVERITY_LABELS: Record<string, string> = {
  blocker: 'support.severity.blocker',
  workaround: 'support.severity.workaround',
  minor: 'support.severity.minor',
};

export function ticketMeta(ticket: Pick<Ticket, 'type' | 'severity'>): string {
  const typeKey = TYPE_LABELS[ticket.type];
  const severityKey = ticket.severity ? SEVERITY_LABELS[ticket.severity] : undefined;
  const type = typeKey ? translate(typeKey) : '';
  const severity = severityKey ? translate(severityKey) : '';
  return [type, severity].filter(Boolean).join(' · ');
}

/* Below this width the list and the open conversation don't both fit, so an
   open ticket takes the whole panel with a Back button (RB-06). */
const SPLIT_MIN_WIDTH = 640;

/* Resolve the bug recording into a playable attachment. The backend returns
   it as a relative `uploads/…` path (recording_path); older shapes may send a
   pre-resolved { url } object instead.

   The serve endpoint is site-scoped and the recording is stored under the
   ticket's OWN site, so we resolve the URL with `ticket.site_id` rather than
   the viewer's current session site — otherwise a ticket filed from another
   site on the same account 404s. */
function ticketRecording(ticket: Ticket): TicketAttachment | null {
  if (ticket.recording?.url) return ticket.recording;
  if (ticket.recording_path) {
    return {
      url: getArtifactServeUrl(ticket.recording_path, ticket.site_id ?? undefined),
      mimeType: 'video/webm',
    };
  }
  return null;
}

/* Automated acknowledgement shown as the first support reply until a real
   team member responds (issue #227). Rendered client-side because the ticket
   backend doesn't post it itself. */
const AUTO_REPLY_KEY = 'support.autoReply';

/* Display labels for the server's status enum; an unknown status shows raw. */
const STATUS_LABELS: Record<string, string> = {
  open: 'support.status.open',
  in_progress: 'support.status.inProgress',
  resolved: 'support.status.resolved',
  closed: 'support.status.closed',
};

const STATUS_COLORS: Record<string, string> = {
  open: '#dc6803',
  in_progress: 'var(--accent-green)',
  resolved: 'var(--accent-green)',
  closed: '#6b7280',
};

function StatusIcon({ status, size = 12 }: { status: string; size?: number }) {
  const common = {
    width: size,
    height: size,
    viewBox: '0 0 24 24',
    fill: 'none',
    stroke: 'currentColor',
    strokeWidth: 2,
    strokeLinecap: 'round' as const,
    strokeLinejoin: 'round' as const,
    'aria-hidden': true,
  };
  switch (status) {
    case 'in_progress':
      return (
        <svg {...common}>
          <circle cx="12" cy="12" r="9" />
          <path d="M12 7.5V12l3 1.8" />
        </svg>
      );
    case 'resolved':
      return (
        <svg {...common}>
          <circle cx="12" cy="12" r="9" />
          <path d="M8.5 12.3l2.4 2.4 4.6-5.1" />
        </svg>
      );
    case 'closed':
      return (
        <svg {...common}>
          <circle cx="12" cy="12" r="9" />
          <path d="M15 9l-6 6M9 9l6 6" />
        </svg>
      );
    case 'open':
    default:
      return (
        <svg {...common}>
          <circle cx="12" cy="12" r="9" />
        </svg>
      );
  }
}

/* `height` pins the chip to a fixed box so it can sit beside another chip (the
   ticket header's type/severity tag) on one shared height and baseline. */
function StatusChip({ status, height }: { status: string; height?: number }) {
  const { t } = useT();
  const c = STATUS_COLORS[status] || '#8a8f98';
  return (
    <span
      style={{
        display: 'inline-flex',
        alignItems: 'center',
        gap: 4,
        fontSize: 11,
        fontWeight: 600,
        padding: '2px 8px',
        ...(height ? { height, boxSizing: 'border-box' as const } : null),
        borderRadius: 6,
        color: c,
        background: `${c}22`,
        textTransform: 'capitalize',
        whiteSpace: 'nowrap',
      }}
    >
      <StatusIcon status={status} size={12} />
      {STATUS_LABELS[status] ? t(STATUS_LABELS[status]) : status.replace('_', ' ')}
    </span>
  );
}

/* In-thread video attachment player.
 *
 * Renders the remote URL inline with a plain `<video src>`, exactly like the
 * Files/Media section — which plays these recordings fine. A media element
 * loads cross-origin video without a CORS preflight, so this works where a
 * `fetch()`-to-blob approach is blocked by CORS. `preload="metadata"` keeps it
 * inert (no autoplay) until the user presses play.
 *
 * Only the frosted circular play button shows up front (same design as the
 * Files-section preview card); the native control bar (scrubber, volume,
 * fullscreen) stays hidden until the clip is first played, then stays on for
 * pause / seek / volume. */
function TicketVideo({
  url,
  onMouseEnter,
  onMouseLeave,
}: {
  url: string;
  onMouseEnter?: () => void;
  onMouseLeave?: () => void;
}) {
  const { t } = useT();
  const videoRef = React.useRef<HTMLVideoElement>(null);
  // Native controls are revealed only after the first play, so the resting
  // state shows just the big play button. Once they're on, the big button
  // stays gone, or pausing would show two play buttons (RB-14).
  const [started, setStarted] = React.useState(false);

  const handlePlay = (e: React.MouseEvent) => {
    e.preventDefault();
    e.stopPropagation();
    videoRef.current?.play().catch(() => { /* user gesture satisfies autoplay policy */ });
  };

  return (
    <div
      onMouseEnter={onMouseEnter}
      onMouseLeave={onMouseLeave}
      style={{
        position: 'relative',
        display: 'inline-block',
        width: '100%',
        maxWidth: 320,
        lineHeight: 0,
      }}
    >
      <video
        ref={videoRef}
        src={url}
        controls={started}
        preload="metadata"
        onPlay={() => setStarted(true)}
        style={{
          width: '100%',
          maxHeight: 220,
          borderRadius: 12,
          border: '1px solid var(--border-input)',
          background: '#000',
          objectFit: 'contain',
          boxShadow: '0 4px 14px rgba(0,0,0,0.32)',
          display: 'block',
        }}
      />
      {!started && (
        <button
          type="button"
          onClick={handlePlay}
          aria-label={t('support.playRecording')}
          style={{
            position: 'absolute',
            left: '50%',
            top: '50%',
            transform: 'translate(-50%, -50%)',
            width: 58,
            height: 58,
            borderRadius: '50%',
            background: 'rgba(20,20,20,0.45)',
            backdropFilter: 'blur(12px)',
            WebkitBackdropFilter: 'blur(12px)',
            border: '1px solid var(--border-input)',
            boxShadow: '0 2px 10px rgba(0,0,0,0.35)',
            padding: 0,
            cursor: 'pointer',
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
          }}
        >
          <svg width="24" height="24" viewBox="0 0 24 24" fill="#fff" aria-hidden style={{ marginInlineStart: 3 }}>
            <path d="M8 5.5v13l11-6.5z" />
          </svg>
        </button>
      )}
    </div>
  );
}

function TicketBubble({
  side,
  text,
  time,
  attachment,
  ticketId,
  files = [],
}: {
  side: 'you' | 'support';
  text: string;
  time: string;
  attachment?: TicketAttachment | null;
  /** Files the customer attached to this message (RB-08). */
  ticketId?: string;
  files?: TicketFile[];
}) {
  const { t } = useT();
  const isYou = side === 'you';
  const videoUrl =
    attachment?.url && (attachment.mimeType?.startsWith('video') ?? true)
      ? attachment.url
      : null;
  return (
    <div style={{ display: 'flex', flexDirection: 'column', alignItems: isYou ? 'flex-end' : 'flex-start', gap: 4 }}>
      {videoUrl && (
        // Recorded bug video (issue #227) — rendered ABOVE the text so the
        // screen capture reads first, with the message beneath it. Normal
        // uploads stream inline; non-seekable webm recordings fall back to a
        // downloaded blob (see TicketVideo).
        <TicketVideo
          url={videoUrl}
        />
      )}
      {text && (
        <div
          style={{
            maxWidth: '82%',
            padding: '9px 14px',
            borderRadius: isYou ? '16px 16px 4px 16px' : '16px 16px 16px 4px',
            background: isYou ? 'var(--fill_EJ8PKH)' : 'var(--border-composer)',
            border: `1px solid ${isYou ? 'var(--border-composer)' : 'var(--border-input)'}`,
            color: isYou ? 'var(--text-body)' : 'var(--text-body)',
            fontSize: 13.5,
            lineHeight: 1.5,
            whiteSpace: 'pre-wrap',
            wordBreak: 'break-word',
          }}
        >
          {text}
        </div>
      )}
      {ticketId && files.length > 0 && (
        <TicketFileList ticketId={ticketId} files={files} align={isYou ? 'flex-end' : 'flex-start'} />
      )}
      <span
        style={{
          fontSize: 10,
          color: 'var(--text-placeholder)',
          padding: '0 4px',
        }}
      >
        {isYou ? t('support.thread.you') : t('support.thread.support')} · {new Date(time).toLocaleString([], {
          day: 'numeric',
          month: 'short',
          year: 'numeric',
          hour: 'numeric',
          minute: '2-digit',
          hour12: true,
        })}
      </span>
    </div>
  );
}

export function SupportPanel() {
  /* Handoff sub-permission: tickets stay readable, replying can be withheld. */
  const canReply = useSubPermission('support.reply');
  const { t: tr } = useT();
  const { resetTicketUnreadCount } = useChat();
  const { setActiveRightPanel } = useLayout();
  // Seed from the shared ticket cache (also used by NewTabLauncher) so a
  // re-open paints instantly and never re-hits /tickets.
  const cachedTickets = ticketsApi.getCachedTickets();
  const [tickets, setTickets] = React.useState<Ticket[]>(cachedTickets ?? []);
  const [loading, setLoading] = React.useState(cachedTickets === null);
  const [filter, setFilter] = React.useState<string>('');
  const [selectedId, setSelectedId] = React.useState<string | null>(null);
  const [detail, setDetail] = React.useState<{ ticket: Ticket; responses: TicketResponse[]; attachments?: TicketFile[] } | null>(null);
  const [detailLoading, setDetailLoading] = React.useState(false);
  const [replyText, setReplyText] = React.useState('');
  const [replying, setReplying] = React.useState(false);
  // Files picked for the next reply (RB-08) and any problem with them / the send.
  const [replyFiles, setReplyFiles] = React.useState<File[]>([]);
  const [replyError, setReplyError] = React.useState<string | null>(null);
  const ticketFiles = detail?.attachments ?? [];
  const canSendReply = !!replyText.trim() || replyFiles.length > 0;
  const addReplyFiles = (incoming: File[]) => {
    const { files, error } = addTicketFiles(replyFiles, incoming, MAX_TICKET_FILES - ticketFiles.length);
    setReplyFiles(files);
    setReplyError(error);
  };
  const threadEndRef = React.useRef<HTMLDivElement | null>(null);
  const rootRef = React.useRef<HTMLDivElement | null>(null);
  const [narrow, setNarrow] = React.useState(false);

  React.useEffect(() => {
    const el = rootRef.current;
    if (!el || typeof ResizeObserver === 'undefined') return;
    const ro = new ResizeObserver(([entry]) => setNarrow(entry.contentRect.width < SPLIT_MIN_WIDTH));
    ro.observe(el);
    return () => ro.disconnect();
  }, []);
  const showList = !narrow || !selectedId;
  const showDetail = !narrow || !!selectedId;

  // Keep the latest message in view when a thread opens or a reply is appended.
  React.useEffect(() => {
    threadEndRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
  }, [detail?.responses.length]);

  // Fetch the full list via the shared, deduped cache. The All/Open/Resolved
  // tabs filter the already-loaded tickets client-side (see `visibleTickets`),
  // so switching tabs is instant and never re-hits /tickets. `force` bypasses
  // the cache when a fresh ticket is filed (ticketFocusBus).
  const loadTickets = React.useCallback(async (force = false) => {
    try {
      setLoading(true);
      const data = await ticketsApi.listCached(force);
      setTickets(data.tickets);
    } catch {
      // silently fail
    } finally {
      setLoading(false);
    }
  }, []);

  React.useEffect(() => {
    // listCached() returns the cache instantly when warm and dedupes concurrent
    // callers — re-opening the panel (after switching tabs) won't refetch.
    if (ticketsApi.getCachedTickets() === null) loadTickets();
    resetTicketUnreadCount();
  }, [loadTickets, resetTicketUnreadCount]);

  // Client-side tab filter — Open groups active tickets (open + in_progress),
  // Resolved groups finished ones (resolved + closed); '' shows everything.
  const visibleTickets = React.useMemo(() => {
    if (!filter) return tickets;
    if (filter === 'open') return tickets.filter((t) => t.status === 'open' || t.status === 'in_progress');
    if (filter === 'resolved') return tickets.filter((t) => t.status === 'resolved' || t.status === 'closed');
    return tickets.filter((t) => t.status === filter);
  }, [tickets, filter]);

  const loadDetail = React.useCallback(async (id: string) => {
    setSelectedId(id);
    setDetailLoading(true);
    setReplyText('');
    setReplyFiles([]);
    setReplyError(null);
    try {
      const data = await ticketsApi.get(id);
      setDetail(data);
      if (Number((data.ticket as any).unread_count ?? 0) > 0) {
        ticketsApi.markRead(id).catch(() => {});
      }
    } catch {
      setDetail(null);
    } finally {
      setDetailLoading(false);
    }
  }, []);

  // Open a ticket pushed via ticketFocusBus — e.g. right after filing a bug
  // report, the modal focuses the new ticket and flips the panel here so the
  // report shows as a message (issue #227). `consume()` covers the case where
  // this panel mounts AFTER the focus call; `subscribe()` handles focuses that
  // arrive while it's already open.
  React.useEffect(() => {
    const open = (t: { id: string }) => {
      loadTickets(true);  // force-refresh to surface the freshly-created ticket
      loadDetail(t.id);   // and open it in the detail pane
    };
    const pendingFocus = ticketFocusBus.consume();
    if (pendingFocus) open(pendingFocus);
    return ticketFocusBus.subscribe(open);
  }, [loadTickets, loadDetail]);

  const handleReply = async () => {
    const text = replyText.trim();
    if ((!text && !replyFiles.length) || !selectedId || replying) return;
    setReplying(true);
    setReplyError(null);
    try {
      const payload = replyFiles.length ? await toAttachmentPayload(replyFiles) : undefined;
      const { response, attachments: sent = [] } = await ticketsApi.addResponse(selectedId, text, payload);
      setReplyText('');
      setReplyFiles([]);
      // Append the new message to the open thread in place — no full reload,
      // the only loading indicator is the send button spinner (`replying`).
      setDetail((prev) =>
        prev && prev.ticket.id === selectedId
          ? { ...prev, responses: [...prev.responses, response], attachments: [...(prev.attachments ?? []), ...sent] }
          : prev
      );
      // Bump the list's response_count locally so the badge updates without refetch.
      setTickets((prev) => {
        const next = prev.map((t) =>
          t.id === selectedId
            ? { ...t, response_count: Number(t.response_count ?? 0) + 1 }
            : t
        );
        ticketsApi.setCachedTickets(next); // keep the shared cache in sync
        return next;
      });
    } catch (err) {
      // Text replies used to fail silently; a refused file must say why.
      if (replyFiles.length) setReplyError(err instanceof Error && err.message ? err.message : tr('support.reply.sendFilesFailed'));
    } finally {
      setReplying(false);
    }
  };

  return (
    <div ref={rootRef} style={{ display: 'flex', height: '100%', background: 'var(--surface-canvas)', color: 'var(--text-body)', fontFamily: 'Inter Tight, system-ui, sans-serif' }}>

      {/* ── Left: Ticket list ── */}
      {showList && (
      <div style={{ width: narrow ? '100%' : 300, borderInlineEnd: narrow ? 'none' : '1px solid var(--border-composer)', display: 'flex', flexDirection: 'column', flexShrink: 0 }}>

        {/* Segmented filter control (All / Open / Resolved) */}
        <div style={{ boxSizing: 'border-box', padding: '10px 12px', borderBottom: '1px solid var(--border-composer)' }}>
          <div style={{ display: 'flex', gap: 6, height: 32 }}>
            {(['', 'open', 'resolved'] as const).map((f) => {
              const active = filter === f;
              return (
                <button
                  key={f}
                  onClick={() => setFilter(f)}
                  className={`ewb-support-tab${active ? ' is-active' : ''}`}
                  style={{
                    flex: 1,
                    // Fill the full 32px row height + center the label so the
                    // active chip spans the whole bar with no surrounding gap.
                    height: '100%',
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    padding: 0,
                    boxSizing: 'border-box',
                    fontSize: 13,
                    fontWeight: active ? 600 : 500,
                    border: 'none',
                    borderRadius: 7,
                    cursor: 'pointer',
                    whiteSpace: 'nowrap',
                    transition: 'background 120ms, color 120ms',
                    fontFamily: 'inherit',
                  }}
                >
                  {f === '' ? tr('support.filter.all') : f === 'open' ? tr('support.filter.open') : tr('support.filter.resolved')}
                </button>
              );
            })}
          </div>
        </div>

        {/* Ticket list */}
        <div style={{ flex: 1, overflowY: 'auto', padding: 0 }}>
          {loading ? (
            <div style={{ padding: 20, textAlign: 'center', color: 'var(--text-dim)', fontSize: 13 }}>{tr('support.loading')}</div>
          ) : visibleTickets.length === 0 ? (
            <div style={{ padding: '32px 20px', textAlign: 'center', color: 'var(--text-dim)', fontSize: 13, lineHeight: 1.6 }}>
              {tickets.length === 0 ? (
                <>{tr('support.list.empty')}<br />{tr('support.list.emptyHint')}</>
              ) : (
                <>{filter === 'open' ? tr('support.list.noOpen') : tr('support.list.noResolved')}</>
              )}
            </div>
          ) : (
            visibleTickets.map((t) => {
              const active = selectedId === t.id;
              return (
                <div
                  key={t.id}
                  role="button"
                  tabIndex={0}
                  onClick={() => loadDetail(t.id)}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); loadDetail(t.id); } }}
                  onMouseEnter={(e) => { if (!active) e.currentTarget.style.background = 'var(--surface-canvas)'; }}
                  onMouseLeave={(e) => { if (!active) e.currentTarget.style.background = 'transparent'; }}
                  style={{
                    // Flush full-width row (Files-panel style) — no side margins,
                    // no gaps, divider between rows, full-width active highlight.
                    padding: '14px 16px',
                    cursor: 'pointer',
                    background: active ? 'var(--surface-composer)' : 'transparent',
                    borderBottom: '1px solid var(--border-composer)',
                    transition: 'background 120ms',
                  }}
                >
                  {/* Row 1 — title */}
                  <div style={{ display: 'flex', alignItems: 'flex-start', gap: 8, marginBottom: 9 }}>
                    <div
                      style={{
                        fontSize: 14,
                        fontWeight: 600,
                        // Mirror the tab colors exactly: selected row reads bright
                        // white (active), unselected rows sit dim (inactive).
                        color: active ? 'var(--text-primary)' : 'var(--G1-DM)',
                        lineHeight: 1.3,
                        display: '-webkit-box',
                        WebkitLineClamp: 2,
                        WebkitBoxOrient: 'vertical',
                        overflow: 'hidden',
                      }}
                    >
                      {t.title}
                    </div>
                  </div>

                  {/* Row 2 — date (left) + status chip (right) */}
                  <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8 }}>
                    <span style={{ display: 'flex', alignItems: 'center', gap: 5, fontSize: 11, color: 'var(--G1-DM)' }}>
                      <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
                        <rect x="3" y="4" width="18" height="18" rx="2" />
                        <path d="M16 2v4M8 2v4M3 10h18" />
                      </svg>
                      {new Date(t.created_at).toLocaleDateString('en-GB', { month: 'short', day: 'numeric', year: 'numeric' })}
                      {ticketMeta(t) && <span style={{ color: 'var(--text-placeholder)' }}>· {ticketMeta(t)}</span>}
                    </span>
                    <StatusChip status={t.status} />
                  </div>
                </div>
              );
            })
          )}
        </div>

        {/* Footer — New ticket button. No padding so the button is a flush,
            full-width row (matches the ticket-list rows above) and its hover
            fill spans edge-to-edge with no surrounding gap.

            Follows the Bug switch, not the Support one: reading existing
            tickets and opening new ones are different grants, and the sensible
            middle setting is "you can see your history, but raise things with
            us rather than filing them yourself". The button routes to the bug
            view, so leaving it would also be a way into a withheld panel. */}
        {isPanelAvailable('bug') && (
        <div style={{ borderTop: '1px solid var(--border-composer)', flexShrink: 0 }}>
          <button
            className="ewb-new-ticket-btn"
            data-styled
            onClick={() => setActiveRightPanel('bug')}
            /* No border — the rest state is a borderless row. Hover lives in
               globals.css (.ewb-new-ticket-btn) and mirrors the ticket-list /
               message-card hover: a transparent base that fills with --B3_5-DM.
               It MUST use !important there because WP-admin's `button { background:
               none !important }` reset strips inline button backgrounds. */
            style={{
              width: '100%',
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              gap: 7,
              padding: '14px 16px',
              fontSize: 12.5,
              fontWeight: 600,
              color: 'var(--text-body)',
              background: 'transparent',
              border: 'none',
              borderRadius: 0,
              cursor: 'pointer',
              transition: 'background 120ms',
            }}
          >
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
              <path d="M12 5v14M5 12h14" />
            </svg>
            {tr('support.newTicket')}
          </button>
        </div>
        )}
      </div>
      )}

      {/* ── Right: Detail ── */}
      {showDetail && (
      <div style={{ flex: 1, display: 'flex', flexDirection: 'column', minWidth: 0 }}>
        {narrow && selectedId && (
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, padding: '10px 12px', borderBottom: '1px solid var(--border-composer)', flexShrink: 0 }}>
            <button
              type="button"
              onClick={() => { setSelectedId(null); setDetail(null); }}
              aria-label={tr('support.backToTickets')}
              style={{ display: 'inline-flex', alignItems: 'center', gap: 4, padding: '4px 6px', border: 'none', background: 'transparent', color: 'var(--text-body)', fontSize: 13, fontWeight: 600, cursor: 'pointer', fontFamily: 'inherit' }}
            >
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
                <path d="M15 18l-6-6 6-6" />
              </svg>
              {tr('support.tickets')}
            </button>
          </div>
        )}
        {!selectedId ? (
          <div style={{ flex: 1, display: 'flex', alignItems: 'center', justifyContent: 'center', color: 'var(--text-placeholder)', fontSize: 14 }}>
            {tr('support.selectTicket')}
          </div>
        ) : detailLoading ? (
          <div style={{ flex: 1, display: 'flex', alignItems: 'center', justifyContent: 'center', color: 'var(--text-placeholder)', fontSize: 14 }}>
            {tr('support.loading')}
          </div>
        ) : detail ? (
          <>
            {/* Conversation thread */}
            <div style={{ flex: 1, overflowY: 'auto', padding: '16px 18px', display: 'flex', flexDirection: 'column', gap: 12 }}>
              {ticketMeta(detail.ticket) && (
                <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexShrink: 0, fontSize: 11, fontWeight: 600, color: 'var(--G1-DM)' }}>
                  {/* Same 24px box as the status chip beside it: the border used to make this one
                      taller and its text sit on a different line. */}
                  <span style={{ display: 'inline-flex', alignItems: 'center', height: 24, boxSizing: 'border-box', padding: '0 8px', borderRadius: 6, border: '1px solid var(--border-input)', whiteSpace: 'nowrap' }}>{ticketMeta(detail.ticket)}</span>
                  <StatusChip status={detail.ticket.status} height={24} />
                </div>
              )}
              {/* Opening message — the user's report (title + optional
                  description) and the recorded video. Always present. */}
              <TicketBubble
                side="you"
                text={openingMessage(detail.ticket)}
                time={detail.ticket.created_at}
                attachment={ticketRecording(detail.ticket)}
                ticketId={detail.ticket.id}
                files={ticketFiles.filter((f) => !f.responseId)}
              />
              {/* Automated acknowledgement — shown until a real support member
                  replies (the backend doesn't post one itself). */}
              {!detail.responses.some((r) => r.author_type === 'admin') && (
                <TicketBubble
                  side="support"
                  text={tr(AUTO_REPLY_KEY)}
                  time={detail.ticket.created_at}
                />
              )}
              {detail.responses.map((r) => (
                <TicketBubble
                  key={r.id}
                  side={r.author_type === 'admin' ? 'support' : 'you'}
                  text={r.content}
                  time={r.created_at}
                  attachment={r.attachment}
                  ticketId={detail.ticket.id}
                  files={ticketFiles.filter((f) => f.responseId === r.id)}
                />
              ))}
              <div ref={threadEndRef} />
            </div>

            {/* Reply composer */}
            {detail.ticket.status !== 'closed' && canReply && (
              <div>
                <div
                  style={{
                    display: 'flex',
                    flexDirection: 'column',
                    gap: 8,
                    background: 'var(--surface-composer)',
                    borderTop: '1px solid var(--border-input)',
                    borderRadius: 0,
                    padding: '14px 16px',
                    minHeight: 104,
                    boxSizing: 'border-box',
                  }}
                >
                  <textarea
                    value={replyText}
                    onChange={(e) => {
                      setReplyText(e.target.value);
                      e.target.style.height = 'auto';
                      e.target.style.height = Math.min(e.target.scrollHeight, 140) + 'px';
                    }}
                    placeholder={tr('support.reply.placeholder')}
                    aria-label={tr('support.reply.ariaLabel')}
                    onPaste={(e) => {
                      const images = clipboardImages(e.clipboardData);
                      if (!images.length) return;
                      if (!e.clipboardData.getData('text/plain')) e.preventDefault();
                      addReplyFiles(images);
                    }}
                    rows={2}
                    style={{
                      flex: 1,
                      width: '100%',
                      minHeight: 44,
                      maxHeight: 140,
                      background: 'transparent',
                      border: 'none',
                      color: 'var(--text-body)',
                      fontSize: 14,
                      lineHeight: '21px',
                      fontFamily: 'inherit',
                      resize: 'none',
                      outline: 'none',
                      padding: 0,
                    }}
                    onKeyDown={(e) => {
                      if (e.key === 'Enter' && !e.shiftKey) {
                        e.preventDefault();
                        handleReply();
                      }
                    }}
                  />
                  <AttachmentChips files={replyFiles} onRemove={(i) => { setReplyFiles((prev) => prev.filter((_, j) => j !== i)); setReplyError(null); }} />
                  {replyError && (
                    <div role="alert" style={{ padding: '6px 10px', borderRadius: 6, background: 'rgba(239,68,68,0.1)', border: '1px solid rgba(239,68,68,0.3)', fontSize: 12.5, color: '#f87171' }}>
                      {replyError}
                    </div>
                  )}
                  <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                    <AttachFileButton compact onFiles={addReplyFiles} disabled={replying || ticketFiles.length + replyFiles.length >= MAX_TICKET_FILES} />
                    <button
                      onClick={handleReply}
                      disabled={replying || !canSendReply}
                      aria-label={tr('support.reply.send')}
                      title={tr('support.reply.sendTitle')}
                      style={{
                        flexShrink: 0,
                        width: 34,
                        height: 34,
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        background: replying || !canSendReply ? 'var(--border-composer)' : 'var(--fill_QH65CO)',
                        color: replying || !canSendReply ? 'var(--text-placeholder)' : 'var(--W-GM)',
                        border: 'none',
                        borderRadius: 'var(--radius-md)',
                        cursor: replying || !canSendReply ? 'default' : 'pointer',
                        transition: 'background 120ms, color 120ms',
                      }}
                    >
                      {replying ? (
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" style={{ animation: 'update-spin 0.9s linear infinite' }} aria-hidden>
                          <circle cx="8" cy="8" r="6" stroke="currentColor" strokeOpacity="0.3" strokeWidth="1.6" />
                          <path d="M14 8A6 6 0 0 0 8 2" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" />
                        </svg>
                      ) : (
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
                          <path d="M8 13V3M8 3L3.5 7.5M8 3L12.5 7.5" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
                        </svg>
                      )}
                    </button>
                  </div>
                </div>
              </div>
            )}
          </>
        ) : (
          <div style={{ flex: 1, display: 'flex', alignItems: 'center', justifyContent: 'center', color: 'var(--text-placeholder)' }}>
            {tr('support.loadFailed')}
          </div>
        )}
      </div>
      )}
    </div>
  );
}