import * as React from 'react';
import { questionKeyFromText } from '../../utils/dismissedQuestions';
import { createPortal } from 'react-dom';
import { Play, Music, FileArchive, FileText, FileCode, Paperclip, File as FileIcon, MessageSquare } from 'lucide-react';
import { renderMarkdown, renderMarkdownBlocks, type MarkdownBlock } from '../../utils/markdown';
import { splitContentAtImages } from '../../utils/splitContentAtImages';
import { stripTodosBlock } from '../../utils/todosBlock';
import { stripAskBlock, extractAskBlock, extractNumberedQuestion } from '../../utils/askBlock';
export type { AskBlockQuestion } from '../../utils/askBlock';
import { copyToClipboard } from '../../utils/clipboard';
import { revealBus } from '../../services/revealBus';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';
import { ThinkingBlock } from './ThinkingBlock';
import { ToolUseDisplay } from './ToolUseDisplay';
import { TaskToolWidget } from './TaskToolWidget';
import { CollapsibleError } from './CollapsibleError';
import { QuestionBlock } from './QuestionBlock';
import { RevisionSelector } from './RevisionSelector';
// CC12: WidgetPreviewInline import removed — its only usage was the dead
// commented-out block, now deleted.
import { ChatImage } from './ChatImage';
// CC6: moved up from mid-file (were after downloadTableAsPdf) so all ES
// imports sit at the top of the module per spec.
import { ElementReferenceList } from './ElementReferenceCard';
import { parseElementReference } from '../../utils/parseElementReference';
import { useChat } from '../../context/ChatContext';
import { useOptionalLayout } from '../../context/LayoutContext';
import { connectorFocusBus } from '../../services/connectorFocusBus';
import { ImageLightbox } from '../modals/ImageLightbox';
import { isFontFile } from '../../utils/fileType';
import { getArtifactServeUrl, validateWorkspaceFilePath } from '../../utils/workspacePath';
import { resolveSitePreviewUrl } from '../../utils/chatLinks';
import type { Message as MessageType, TodoItem, UploadedFile, WidgetRevision } from '../../types';

/** Read a table cell as PDF-safe text. jsPDF's built-in Helvetica can't render
 *  emoji (they come out as garbage glyphs), so: keep any real text and drop the
 *  decorative emoji; for emoji-only cells, map status emoji → Yes / No / !. */
function pdfCellText(el: Element): string {
  const raw = (el.textContent || '').trim().replace(/\s+/g, ' ');
  // Status emoji → words (jsPDF's Helvetica can't render emoji).
  let t = raw
    .replace(/[✅✔]️?/g, 'Yes')
    .replace(/[❌✖✘]️?/g, 'No')
    .replace(/[⚠]️?/g, '! ')
    // Common typographic punctuation → ASCII (Helvetica = Latin-1 only, so
    // these would otherwise be dropped and corrupt the data).
    .replace(/[—–]/g, '-')        // em/en dash
    .replace(/→/g, '->')
    .replace(/←/g, '<-')
    .replace(/[“”]/g, '"')
    .replace(/[‘’]/g, "'")
    .replace(/•/g, '-')
    .replace(/…/g, '...')
    // Anything still outside Latin-1 (other emoji/symbols) → drop.
    .replace(/[^\x00-\xFF]/g, '')
    .replace(/\s+/g, ' ')
    .trim();
  return t;
}

/** Generate a clean, light-themed PDF of the table and download it directly
 *  (no new tab / print dialog) via jsPDF + autotable. Both are imported on
 *  click: they are ~400 KB that every chat load paid for a button few press. */
async function downloadTableAsPdf(table: HTMLTableElement): Promise<void> {
  const head = Array.from(table.querySelectorAll('thead tr')).map((tr) =>
    Array.from(tr.querySelectorAll('th,td')).map(pdfCellText)
  );
  const body = Array.from(table.querySelectorAll('tbody tr')).map((tr) =>
    Array.from(tr.querySelectorAll('th,td')).map(pdfCellText)
  );
  const [{ default: jsPDF }, { default: autoTable }] = await Promise.all([
    import('jspdf'),
    import('jspdf-autotable'),
  ]);
  const doc = new jsPDF({ orientation: 'landscape', unit: 'pt', format: 'a4' });
  autoTable(doc, {
    head,
    body,
    styles: { fontSize: 8, cellPadding: 4, overflow: 'linebreak' },
    headStyles: { fillColor: [241, 241, 241], textColor: 20, fontStyle: 'bold' },
    theme: 'grid',
    margin: { top: 28, left: 28, right: 28, bottom: 28 },
  });
  doc.save('table.pdf');
}

interface MessageProps {
  message: MessageType;
  isActivelyThinking?: boolean;
  thinkingDuration?: number;
  onRetry?: () => void;
  /** When true, this message has the latest TodoWrite — render task card inline */
  showTaskCard?: boolean;
  /** True only for the FIRST assistant bubble of a turn — renders the WPOS
   *  avatar. Later bubbles in the same turn get a spacer so their text aligns
   *  under it, giving one avatar per response instead of one per paragraph. */
  showAvatar?: boolean;
  /** True only for the very last message in the chat (latest slot, last msg).
   *  Gates the streaming reveal so only ONE message animates at a time; earlier
   *  segments of a multi-part turn snap to full instead of drain in parallel. */
  isLatestMessage?: boolean;
  /** True for the very last assistant message — routes a trailing plain-text
   *  numbered question to the questionnaire panel (#739). */
  isLastAssistant?: boolean;
}

function MessageInner({ message, isActivelyThinking, thinkingDuration, onRetry, showTaskCard, showAvatar, isLastAssistant, isLatestMessage }: MessageProps) {
  if (message.role === 'user') {
    return <UserMessage message={message} />;
  }
  return <AssistantMessage message={message} isActivelyThinking={isActivelyThinking} thinkingDuration={thinkingDuration} onRetry={onRetry} showTaskCard={showTaskCard} showAvatar={showAvatar} isLastAssistant={isLastAssistant} isLatestMessage={isLatestMessage} />;
}

// Sibling messages keep stable refs while the streaming one updates — so memoizing
// here means only the actively streaming message re-renders, not the whole list.
export const Message = React.memo(MessageInner, (prev, next) => (
  prev.message === next.message &&
  prev.isActivelyThinking === next.isActivelyThinking &&
  prev.thinkingDuration === next.thinkingDuration &&
  prev.onRetry === next.onRetry &&
  prev.showTaskCard === next.showTaskCard &&
  prev.showAvatar === next.showAvatar &&
  prev.isLastAssistant === next.isLastAssistant &&
  prev.isLatestMessage === next.isLatestMessage
));

/* #739 — the cloud agent sometimes asks a clarifying question as plain
   assistant text instead of calling AskUserQuestion. Safety net: surface it
   through the QuestionBlock panel — but ONLY when the message actually offers a
   NUMBERED list of choices (e.g. "Which section? 1. Hero  2. Features").
   Open-ended / conversational questions ("Want me to fix the broken image or
   make other changes?", "How can I help?") stay as plain text — the panel they
   used to open just duplicated the composer and was pure noise. */
/* The ask-block parsers moved to utils/askBlock.ts so the contract between the
   agent and this panel can be unit-tested without rendering a component. The
   AskBlockQuestion type is re-exported because other modules import it from
   here. */

/* What a question handed to the agent with "Auto answer" reads as in the reply
   sent on the user's behalf. Each such question gets its own line, so the sent
   message shows exactly which ones the agent is deciding. */
const AUTO_ANSWER_REPLY = 'Auto answer — use your best judgment';

/* ---- User Message ---- */
/* Figma 7779:37823 (User Message) — bg var(--surface-composer), 1px var(--border-composer) border, radius 12,
   padding 12/18, Geist Medium 15/24 var(--text-body) */

function UserMessage({ message }: { message: MessageType }) {
  // Pull the optional [Element Reference] blocks out so they render as cards
  // instead of a wall of plain text in the bubble. Multi-select sends one
  // block per picked element, so this is a list, not a single card.
  const { t } = useT();
  const { userText, elements } = React.useMemo(
    () => parseElementReference(message.content || ''),
    [message.content],
  );

  const [expanded, setExpanded] = React.useState(false);
  const [naturalHeight, setNaturalHeight] = React.useState(0);
  const textRef = React.useRef<HTMLParagraphElement>(null);
  const bubbleRef = React.useRef<HTMLDivElement>(null);

  // ChatGPT-style toggle: anchor the bubble's top to its current viewport
  // position across the expand/collapse so the message doesn't appear to
  // grow upward. The chat's MessageList uses a MutationObserver-based
  // auto-scroll (useAutoScroll.ts) that snaps to the bottom when the DOM
  // mutates while near-bottom — without this anchor, expanding a long
  // bubble pushes its top off the top of the viewport.
  const toggleExpanded = React.useCallback((next: boolean) => {
    const bubble = bubbleRef.current;
    const container = bubble?.closest('.chat-messages-scroll') as HTMLElement | null;
    if (!bubble || !container) {
      setExpanded(next);
      return;
    }
    const topBefore = bubble.getBoundingClientRect().top;
    setExpanded(next);
    // rAF runs after React commit + the auto-scroll MutationObserver
    // microtask, but before paint — so we get the final scrollTop and can
    // correct it in the same frame, no flicker.
    requestAnimationFrame(() => {
      const topAfter = bubble.getBoundingClientRect().top;
      const delta = topAfter - topBefore;
      if (delta !== 0) container.scrollTop += delta;
    });
  }, []);

  // Figma 4717:889: text is clamped to 144px (6 lines × 24px line-height) when
  // collapsed. We measure natural height so we can animate between the two,
  // which CSS line-clamp can't do.
  const COLLAPSED_PX = 144;

  React.useLayoutEffect(() => {
    const el = textRef.current;
    if (!el) return;
    const measure = () => {
      // Temporarily release the max-height to read the unconstrained height,
      // then restore. (scrollHeight returns the real content height even with
      // overflow:hidden, but only if max-height isn't already clamping it.)
      const prev = el.style.maxHeight;
      el.style.maxHeight = 'none';
      const h = el.scrollHeight;
      el.style.maxHeight = prev;
      setNaturalHeight(h);
    };
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    return () => ro.disconnect();
  }, [userText]);

  const overflows = naturalHeight > COLLAPSED_PX + 1;
  const showToggle = overflows || expanded;

  // When the message carries an upload, the text bubble matches the reference
  // "hyff" message — lighter grey fill + pill-like corners. A plain no-upload
  // message keeps the flat var(--surface-composer) / 12px bubble.
  const hasFiles = !!(message.files && message.files.length > 0);
  const bubbleBg = hasFiles ? 'var(--surface-hover)' : 'var(--surface-composer)';
  const bubbleRadius = hasFiles ? 26 : 12;

  /* This message was typed INTO a turn that was already running, and the
     backend has not yet confirmed writing it to the live agent's stdin
     (#1290 A). Mid-run messages start no new run indicator and the agent may
     say nothing about them for a minute, so without this the bubble is
     identical to one that went nowhere — the single most common reading of
     "steering doesn't work". The pill goes the moment the ack lands. */
  const isQueued = message.steerState === 'queued';

  return (
    <div className="flex flex-col items-end gap-[10px]">
      {/* File attachments — above the text bubble: image/video thumbnails +
          compact filename chips, ordered images → documents → others. */}
      {message.files && message.files.length > 0 && (
        <MessageAttachments files={message.files} />
      )}
      <ElementReferenceList elements={elements} />
      {/* Chats the user dragged in as context for this message. */}
      {message.conversationRefs && message.conversationRefs.length > 0 && (
        <div className="flex flex-wrap justify-end gap-2" style={{ maxWidth: 'min(610px, 80%)' }}>
          {message.conversationRefs.map((ref) => (
            <span
              key={ref.id}
              title={ref.title}
              className="inline-flex items-center gap-[6px] max-w-[260px] h-[26px] px-[8px] rounded-[8px] border border-[#2b2b2b] bg-[#1a1a1a]"
            >
              <MessageSquare size={12} className="shrink-0 text-[var(--text-dim)]" />
              <span
                className="truncate text-[12px] font-medium"
                style={{ fontFamily: 'var(--font-geist)', color: 'rgba(242,242,242,0.81)' }}
              >
                {ref.title}
              </span>
            </span>
          ))}
        </div>
      )}
      {userText && (
        <div
          ref={bubbleRef}
          className="relative overflow-hidden"
          style={{
            // Figma 4717:889 — long bubble is exactly 610px wide. Capping at
            // 610px (instead of 80% of the 948px chat area, which would let it
            // grow to 758px) makes the bubble proportions match the design.
            // Short messages still hug their content because the bubble is a
            // shrink-wrap flex child with no min-width.
            maxWidth: 'min(610px, 80%)',
            // Figma 7779:37823 (User Message) — flat dark bubble: var(--surface-composer) fill,
            // 1px var(--border-composer) border, uniform 12px radius (replaces the old #1B2534
            // tailed bubble). Text padding 12px / 18px.
            // With an upload the bubble matches the reference "hyff" message —
            // a lighter grey fill, soft near-borderless edge, and pill-like
            // corners. Without an upload it stays the flat var(--surface-composer) / 12px bubble.
            backgroundColor: 'var(--bubble-user)',
            border:'1px solid var(--border-composer)',
            borderRadius:  '12px',
            padding: '12px 18px',
            // Bottom padding makes room for the absolutely-positioned
            // Show more / Show less button at left:18, bottom:12.
            // - Collapsed (overflows): 18 — button overlaps the bottom of
            //   the clipped text, hidden by the fade gradient.
            // - Expanded (showToggle): 48 — text + 12 spacing + 24 button +
            //   12 button-to-bubble-bottom = same total bubble height as
            //   the previous in-flow Show less, so toggling the button
            //   doesn't shift the bubble vertically OR horizontally.
            // - No toggle: 12 — short message, no button, normal padding.
            paddingBottom: showToggle ? (expanded ? 48 : 18) : 12,
          }}
        >
          <p
            ref={textRef}
            dir="auto"
            className="font-medium whitespace-pre-wrap"
            style={{
              color: 'var(--text-body)',
              fontFamily: 'Geist, var(--font-content)',
              fontSize: '15px',
              lineHeight: '24px',
              margin: 0,
              overflow: 'hidden',
              maxHeight: !overflows
                ? 'none'
                : expanded
                  ? 'none'
                  : COLLAPSED_PX,
            }}
          >
            {userText}
          </p>

          {/* Collapsed-only: gradient + "Show more" overlay the bottom of the
              text. Per Figma 5091:7331 the fade is 62px tall and starts ~38px
              up into the last visible line, so the toggle reads on top of
              already-faded text. */}
          {overflows && !expanded && (
            <div
              style={{
                position: 'absolute',
                left: 0,
                right: 0,
                bottom: 0,
              }}
            >
              <div
                aria-hidden
                style={{
                  position: 'absolute',
                  left: 0,
                  right: 0,
                  bottom: 0,
                  height: 62,
                  pointerEvents: 'none',
                  background:
                    'linear-gradient(180deg, transparent 0%, var(--bubble-user) 45%)',
                  borderRadius: '0 0 12px 12px',
                }}
              />
              <button
                type="button"
                onClick={(e) => { e.stopPropagation(); toggleExpanded(true); }}
                className="flex items-center gap-[4px]"
                style={{
                  position: 'absolute',
                  insetInlineStart: 18,
                  bottom: 12,
                  zIndex: 1,
                  color: 'var(--text-body)',
                  fontFamily: 'Geist, var(--font-content)',
                  fontWeight: 500,
                  fontSize: 15,
                  lineHeight: '24px',
                  background: 'transparent',
                  border: 'none',
                  padding: 0,
                  cursor: 'pointer',
                }}
                aria-expanded={false}
              >
                {t('chat.message.showMore')}
                <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden>
                  <path
                    d="M4 6L8 10L12 6"
                    stroke="currentColor"
                    strokeWidth="1.4"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                  />
                </svg>
              </button>
            </div>
          )}

          {/* Expanded: "Show less" pinned to the same absolute spot as the
              collapsed "Show more" button (left:18, bottom:12) so toggling
              never moves the chevron horizontally or vertically. The bubble's
              paddingBottom: 48 above reserves the row for it. */}
          {expanded && showToggle && (
            <button
              type="button"
              onClick={(e) => { e.stopPropagation(); toggleExpanded(false); }}
              className="flex items-center gap-[4px]"
              style={{
                position: 'absolute',
                insetInlineStart: 18,
                bottom: 12,
                margin: 0,
                color: 'var(--text-body)',
                fontFamily: 'Geist, var(--font-content)',
                fontWeight: 500,
                fontSize: 15,
                lineHeight: '24px',
                background: 'transparent',
                border: 'none',
                padding: 0,
                cursor: 'pointer',
              }}
              aria-expanded={true}
            >
              {t('chat.message.showLess')}
              <svg
                width="16"
                height="16"
                viewBox="0 0 16 16"
                fill="none"
                aria-hidden
                style={{ transform: 'rotate(180deg)' }}
              >
                <path
                  d="M4 6L8 10L12 6"
                  stroke="currentColor"
                  strokeWidth="1.4"
                  strokeLinecap="round"
                  strokeLinejoin="round"
                />
              </svg>
            </button>
          )}
        </div>
      )}
      {isQueued && <QueuedSteerPill />}
      {message.steerState === 'unconfirmed' && (
        <span role="status" className="text-xs text-[var(--text-muted)]"
          title={t('chat.message.deliveryUnconfirmedHint')}>
          {t('chat.message.deliveryUnconfirmed')}
        </span>
      )}
      {message.steerState === 'next_turn' && (
        <span role="status" className="text-xs text-[var(--text-muted)]">{t('chat.message.sentAsNew')}</span>
      )}
      {message.steerState === 'not_delivered' && (
        <span role="status" className="text-xs text-[var(--text-muted)]">{t('chat.message.notSent')}</span>
      )}
    </div>
  );
}

/* Sits under a mid-run message until the backend confirms it reached the
   running agent. Deliberately a quiet grey caption rather than a coloured
   badge: it is a transient reassurance, not a warning, and it must not pull
   the eye away from the work the agent is doing above it. */
function QueuedSteerPill() {
  const { t } = useT();
  return (
    <div
      className="flex items-center"
      style={{ gap: 6, paddingInlineEnd: 2 }}
      /* Announced politely so a screen-reader user gets the same confirmation
         sighted users get from the pill appearing and going. */
      role="status"
    >
      <svg width="10" height="10" viewBox="0 0 10 10" fill="none" aria-hidden>
        <circle cx="5" cy="5" r="4" stroke="#5E5E5E" strokeWidth="1.5" />
      </svg>
      <span
        style={{
          fontFamily: 'Geist, var(--font-content)',
          fontSize: 12,
          fontWeight: 500,
          lineHeight: '16px',
          color: '#797979',
        }}
      >
        {t('chat.message.queuedForRunningTask')}
      </span>
    </div>
  );
}

/* ---- Message Attachments (in-message, read-only) ---- */
/* Compact chip layout (reference): raster images + videos render as small
   square thumbnails; every other file as a compact chip — a small type-icon
   badge + truncated filename. Ordered images first, then documents, then
   others, wrapping right-aligned; all attachments shown. Images open a
   full-view lightbox on click. */

const CHIP_H = 38;        // chip + thumbnail height
const GAP_PX = 8;         // gap between attachments
const STRIP_MAX_PX = 560; // strip max width before wrapping

// SVG is image/* but has no meaningful raster thumbnail here — treat it as a
// chip, not a thumbnail.
const isImageFile = (f: UploadedFile) =>
  (f.type?.startsWith('image/') ?? false) && f.type !== 'image/svg+xml';
const isVideoFile = (f: UploadedFile) => f.type?.startsWith('video/') ?? false;
// Images + videos get a square thumbnail; everything else is a chip.
const isThumbFile = (f: UploadedFile) => isImageFile(f) || isVideoFile(f);

/** True for PDFs / office docs / plain-text-ish files — the "documents" group
 *  that sorts right after images and before everything else. */
function isDocumentFile(f: UploadedFile): boolean {
  const t = f.type || '';
  if (t === 'application/pdf' || t.startsWith('text/')) return true;
  if (/word|officedocument|excel|powerpoint|msword|rtf|opendocument/i.test(t)) return true;
  const ext = f.name.includes('.') ? f.name.split('.').pop()!.toLowerCase() : '';
  return ['pdf', 'doc', 'docx', 'txt', 'md', 'markdown', 'rtf', 'csv', 'xls', 'xlsx', 'ppt', 'pptx', 'odt'].includes(ext);
}

/** Sort rank: images/videos (0) → documents (1) → others (2). */
function attachmentRank(f: UploadedFile): number {
  if (isThumbFile(f)) return 0;
  if (isDocumentFile(f)) return 1;
  return 2;
}

const CODE_EXTS = ['js', 'jsx', 'ts', 'tsx', 'h', 'c', 'cc', 'cpp', 'py', 'rb', 'go', 'rs', 'php', 'css', 'scss', 'html', 'json', 'xml', 'yml', 'yaml', 'sh'];

/** Pick the chip's type-icon by MIME/extension. */
function chipIconFor(file: UploadedFile) {
  const t = file.type || '';
  const ext = file.name.includes('.') ? file.name.split('.').pop()!.toLowerCase() : '';
  if (isFontFile(file.name, t)) return Paperclip;
  if (t.startsWith('audio/') || ['mp3', 'wav', 'weba', 'ogg', 'm4a', 'flac', 'aac'].includes(ext)) return Music;
  if (t === 'application/zip' || t === 'application/x-zip-compressed' || ['zip', 'rar', '7z', 'gz', 'tar'].includes(ext)) return FileArchive;
  if (t === 'application/pdf' || ext === 'pdf') return FileText;
  if (CODE_EXTS.includes(ext)) return FileCode;
  if (isDocumentFile(file) || ext === 'svg') return FileText;
  return FileIcon; // exe / unknown
}

/** Hover-revealed tooltip showing the full filename. Wraps a chip/thumbnail —
 *  kept OUTSIDE the wrapped element's `overflow-hidden` so it isn't clipped.
 *  Uses local hover STATE (not Tailwind `group-hover`) so a `.group` ancestor
 *  elsewhere in the message can't reveal every tooltip at once. */
function WithTooltip({ label, children }: { label: string; children: React.ReactNode }) {
  const [show, setShow] = React.useState(false);
  return (
    <div
      className="relative shrink-0"
      onMouseEnter={() => setShow(true)}
      onMouseLeave={() => setShow(false)}
    >
      {children}
      {show && (
        <div
          role="tooltip"
          className="pointer-events-none absolute left-1/2 bottom-full mb-2 -translate-x-1/2 z-[70]"
          style={{
            background: 'var(--bg-base)',
            border: '1px solid var(--border-input)',
            color: 'var(--text-body)',
            fontSize: 12,
            lineHeight: '16px',
            padding: '6px 10px',
            borderRadius: 8,
            width: 'max-content',
            maxWidth: 280,
            whiteSpace: 'normal',
            wordBreak: 'break-word',
            fontFamily: 'var(--font-system)',
            boxShadow: 'none',
          }}
        >
          {label}
        </div>
      )}
    </div>
  );
}

/** Small square thumbnail for an image or video. Clicking opens the preview.
 *  Videos show the composer's Play glyph and play a muted preview on hover. */
function AttachmentThumb({ file, onClick }: { file: UploadedFile; onClick: () => void }) {
  const isVideo = isVideoFile(file);
  const videoRef = React.useRef<HTMLVideoElement>(null);
  const [hovering, setHovering] = React.useState(false);
  const mediaSrc = file.previewUrl || (file.path ? getArtifactServeUrl(file.path) : undefined);

  const handleEnter = () => {
    setHovering(true);
    if (isVideo && videoRef.current) {
      videoRef.current.currentTime = 0;
      void videoRef.current.play().catch(() => {});
    }
  };
  const handleLeave = () => {
    setHovering(false);
    if (isVideo && videoRef.current) {
      videoRef.current.pause();
      videoRef.current.currentTime = 0;
    }
  };

  return (
    <div
      role="button"
      tabIndex={0}
      onClick={onClick}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onClick(); } }}
      onMouseEnter={handleEnter}
      onMouseLeave={handleLeave}
      className="shrink-0 relative rounded-[9px] border border-[var(--border-input)] overflow-hidden bg-[var(--bg-elevated)] cursor-pointer"
      style={{ width: CHIP_H, height: CHIP_H }}
    >
      {isVideo ? (
        mediaSrc ? (
          <video
            ref={videoRef}
            src={mediaSrc}
            muted
            loop
            playsInline
            preload="metadata"
            draggable={false}
            onDragStart={(e) => e.preventDefault()}
            className="w-full h-full object-cover"
          />
        ) : (
          <div className="w-full h-full" />
        )
      ) : file.previewUrl ? (
        <img src={file.previewUrl} alt="" draggable={false} onDragStart={(e) => e.preventDefault()} className="w-full h-full object-cover" />
      ) : (
        <div className="w-full h-full" />
      )}
      {/* Composer-style Play glyph overlay — hidden while the hover preview plays. */}
      {isVideo && !hovering && (
        <div
          className="absolute inset-0 flex items-center justify-center"
          style={{ background: 'rgba(0,0,0,0.28)', color: '#e8e8e8' }}
        >
          <Play size={18} />
        </div>
      )}
    </div>
  );
}

/** Compact chip for a non-thumbnail file: icon badge + truncated filename.
 *  Clicking opens the preview modal (shows "Preview not available" for
 *  non-media files, which are still downloadable there). */
function FileChip({ file, onClick }: { file: UploadedFile; onClick: () => void }) {
  const Icon = chipIconFor(file);
  return (
    <div
      role="button"
      tabIndex={0}
      onClick={onClick}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onClick(); } }}
      className="shrink-0 flex items-center gap-[8px] rounded-[10px] border border-[var(--border-input)] bg-[var(--surface-composer)] hover:bg-[var(--surface-hover)] transition-colors cursor-pointer ps-[5px] pe-[12px]"
      style={{ height: CHIP_H }}
    >
      <div
        className="shrink-0 flex items-center justify-center rounded-[7px] bg-[var(--border-input)]"
        style={{ width: 28, height: 28, color: 'var(--text-muted)' }}
      >
        <Icon size={15} strokeWidth={1.7} />
      </div>
      <span
        className="text-[13px] font-medium text-[var(--text-body)] truncate"
        style={{ maxWidth: 180, fontFamily: 'var(--font-system)' }}
      >
        {file.name}
      </span>
    </div>
  );
}

function MessageAttachments({ files }: { files: UploadedFile[] }) {
  // Index into `ordered` of the attachment open in the preview. null = closed.
  // Media plays/shows; other files get a "ready to use" card — but every
  // attachment is previewable/steppable.
  const [lightboxIndex, setLightboxIndex] = React.useState<number | null>(null);

  // Images first, then documents, then others — stable within each group.
  const ordered = React.useMemo(
    () => files.map((f, i) => [f, i] as const)
      .sort((a, b) => attachmentRank(a[0]) - attachmentRank(b[0]) || a[1] - b[1])
      .map(([f]) => f),
    [files],
  );

  const openPreviewFor = React.useCallback((file: UploadedFile) => {
    const idx = ordered.findIndex((f) => f.id === file.id);
    if (idx >= 0) setLightboxIndex(idx);
  }, [ordered]);

  const portalTarget = document.getElementById('wpos-chat-root') ?? document.body;

  return (
    <>
      {/* Right-aligned wrapping strip — thumbnails for images/videos, compact
          chips for everything else; all attachments shown, each with a
          full-name tooltip on hover and a click-to-preview. */}
      <div className="flex flex-wrap justify-end" style={{ maxWidth: STRIP_MAX_PX, gap: GAP_PX }}>
        {ordered.map((file) => (
          <WithTooltip key={file.id} label={file.name}>
            {isThumbFile(file) ? (
              <AttachmentThumb file={file} onClick={() => openPreviewFor(file)} />
            ) : (
              <FileChip file={file} onClick={() => openPreviewFor(file)} />
            )}
          </WithTooltip>
        ))}
      </div>

      {lightboxIndex !== null && ordered.length > 0 && createPortal(
        <ImageLightbox
          images={ordered}
          index={Math.min(lightboxIndex, ordered.length - 1)}
          onIndexChange={(i) => setLightboxIndex(i)}
          onClose={() => setLightboxIndex(null)}
        />,
        portalTarget,
      )}
    </>
  );
}

/* ---- Smooth streaming reveal ---- */
/* The wire is a staircase: the Claude CLI batches partial messages into lumps
   of roughly 50 to 250 characters every ~700 ms (measured 26 to 27 Aug 2026,
   STREAMING-INVESTIGATION.md). The reveal hides that staircase the way the
   ChatGPT-class UIs do:
     - a JITTER BUFFER: the cursor runs a small, fixed distance behind the wire
       (about one lump, REVEAL_LAG_MS) at the wire's own measured rate, so the
       text moves at ONE speed for the whole reply. The previous engine (a fixed
       110 chars/s floor plus backlog catch-up) started slow, sped up as the
       backlog grew, ran 2 to 4 s behind the model and drained for 4 s after
       message_stop; under a slow wire it stop-started at the lump period.
     - the rate is a moving estimate of the arrival rate over the recent lumps;
       a proportional term nudges the speed up or down to keep the reserve near
       the target, so lump-timing jitter is absorbed instead of shown. A gap
       longer than RATE_GAP_PAUSE_MS is a pause (tool call, thinking), not a
       slow wire, and does not drag the estimate down.
     - when the reserve runs thin the reveal eases down to a floor instead of
       stopping dead; when the buffer is empty it waits (nothing to show).
     - after message_stop the remainder drains at a capped rate so the tail
       ends within DRAIN_MS, never a long crawl.
     - the exposed slice is kept SAFE to parse: balanced inline markdown
       (balancedCut) and no half-typed block opener (stableCut): a lone "##",
       "-", "1.", ">" or "```lang" line, a table without its separator row, or
       a link whose URL has not closed is held back until it is unambiguous, so
       a painted paragraph never flips into a heading, bullet, code block,
       table or link a frame later.
   The cursor and both cuts are monotonic within a bubble: text never shrinks.
   Very large content skips the reveal: rendering is per block (only the open
   block re-parses per frame), but marked's lexer still walks the whole text
   each frame, so the cap bounds that at a size no reply reaches in practice. */
const SMOOTH_STREAM_MAX_CHARS = 60000;
const REVEAL_LAG_MS = 1000;      // reserve to hold: about one wire lump plus jitter
const REVEAL_DEFAULT_CPS = 160;  // until the wire rate has been measured
const REVEAL_MIN_CPS = 40;       // floor while text is pending: eases, never freezes
const REVEAL_MAX_CPS = 900;      // ceiling: faster is a blur, not reading
const RATE_WINDOW_MS = 3000;     // arrival-rate estimate window
const RATE_GAP_PAUSE_MS = 2000;  // a longer gap is a pause, not a slow wire
const DRAIN_MS = 900;            // after message_stop, finish the tail within this
const MAX_FRAME_DT_MS = 100;     // clamp dt after a hidden tab so we don't jump

type Arrival = { t: number; len: number };

/** Chars/second across the latest run of arrivals (no pause gaps) inside the
 *  window; null until two lumps at least 300 ms apart have been seen. */
function estimateWireRate(arrivals: Arrival[]): number | null {
  if (arrivals.length < 2) return null;
  let i = arrivals.length - 1;
  const now = arrivals[i].t;
  while (
    i > 0 &&
    arrivals[i].t - arrivals[i - 1].t <= RATE_GAP_PAUSE_MS &&
    now - arrivals[i - 1].t <= RATE_WINDOW_MS
  ) i--;
  const first = arrivals[i];
  const last = arrivals[arrivals.length - 1];
  const spanMs = last.t - first.t;
  if (spanMs < 300 || last.len <= first.len) return null;
  return (last.len - first.len) / (spanMs / 1000);
}

// Trim the slice back so its inline markdown is balanced — never expose an open
// **bold or `code run as literal syntax. Monotonic as the slice grows: an open
// token holds the cut at its opener until the closer arrives, then it jumps
// forward. Leaves an open fenced code block alone (marked renders it fine).
function balancedCut(s: string): string {
  if ((s.match(/```/g) || []).length % 2 === 1) return s; // inside an open fence
  let cut = s.length;
  if ((s.match(/`/g) || []).length % 2 === 1) cut = Math.min(cut, s.lastIndexOf('`'));
  if ((s.match(/\*\*/g) || []).length % 2 === 1) cut = Math.min(cut, s.lastIndexOf('**'));
  return cut < s.length ? s.slice(0, cut) : s;
}

// Hold back a block opener until its shape is decided, so nothing paints as a
// paragraph and then turns into something else. Applied after balancedCut.
function stableCut(s: string): string {
  // Inside an open fence: the opener line itself ("```php") is held until its
  // newline; after that marked renders the partial code as a code block.
  if ((s.match(/```/g) || []).length % 2 === 1) {
    const open = s.lastIndexOf('```');
    if (s.indexOf('\n', open) === -1) return s.slice(0, s.lastIndexOf('\n', open) + 1);
    // A closing fence in progress ("`" or "``" alone on the last line) would
    // paint as code and then vanish when the third backtick lands.
    const codeBase = s.replace(/\n+$/, '');
    const codeLineStart = codeBase.lastIndexOf('\n') + 1;
    if (/^\s{0,3}`{1,2}$/.test(codeBase.slice(codeLineStart))) return codeBase.slice(0, codeLineStart);
    return s;
  }
  // Work on the last NON-EMPTY line: a slice that ends in a newline still has
  // a last line that can be undecided (a table row waiting for its separator).
  const base = s.replace(/\n+$/, '');
  const lineStart = base.lastIndexOf('\n') + 1;
  const lastLine = base.slice(lineStart);
  const para = base.lastIndexOf('\n\n', Math.max(0, lineStart - 1));
  const blockStart = para === -1 ? 0 : para + 2;
  // A table is only a table once its separator row is COMPLETE (terminated by
  // a newline); until then the rows would paint as a paragraph of pipes. Hold
  // the whole block. Once live, rows may end mid-cell, that is fine.
  if (/^\s{0,3}\|/.test(base.slice(blockStart))) {
    if (!/^\s{0,3}\|?\s*:?-{2,}[^\n]*\n/m.test(s.slice(blockStart))) return base.slice(0, blockStart);
    return s;
  }
  // A line with no letter or digit yet: a bare heading / list / quote marker,
  // a lone emphasis or backtick opener ("- *", "``", "**"), a rule in
  // progress. Its shape is not decided, so hold the line.
  // The marker itself does not count as content: "1. *" and "## " are as
  // undecided as "- *". A bare number is a numbered marker in progress.
  const body = lastLine.replace(/^\s{0,3}(#{1,6}|[-*+]|\d{1,3}[.)]|>)\s*/, '');
  if (lastLine.trim() && (!/[\p{L}\p{N}]/u.test(body) || /^\s{0,3}\d{1,3}$/.test(lastLine))) {
    return base.slice(0, lineStart);
  }
  // A link in the making: "[text", "[text]" (the next character decides) or
  // "[text](http..." would paint as literal text and then flip into a link;
  // hold from the bracket (and from the "!" of an image). Bounded to the last
  // 400 characters so a stray bracket far back cannot hide the rest forever.
  const lb = s.lastIndexOf('[');
  if (lb !== -1 && s.length - lb < 400) {
    const tail = s.slice(lb);
    if (!tail.includes(']') || /^\[[^\]]*\]$/.test(tail) || /^\[[^\]]*\]\([^)]*$/.test(tail)) {
      return s.slice(0, lb > 0 && s[lb - 1] === '!' ? lb - 1 : lb);
    }
  }
  return s;
}

let revealIdCounter = 0;

function useSmoothStream(content: string, isStreaming: boolean, isLatest: boolean): string {
  const skip = content.length > SMOOTH_STREAM_MAX_CHARS || !isLatest;
  // Cursor starts at 0 for a streaming, latest message so text flows in from the
  // start; a settled/historical message, or ANY message that is no longer the
  // latest (an earlier segment of a multi-part turn), shows in full immediately.
  // This is what prevents two segments from revealing at once: the moment a new
  // segment appears, every earlier one snaps to full instead of continuing to
  // drain in parallel (which read as scattered half-lines in odd order).
  const [shownLen, setShownLen] = React.useState(isStreaming && !skip ? 0 : content.length);
  const targetRef = React.useRef(content);
  const streamingRef = React.useRef(isStreaming);
  const cursorRef = React.useRef<number>(isStreaming && !skip ? 0 : content.length); // fractional
  const rafRef = React.useRef<number | null>(null);
  // Wire-rate estimate: one arrival per render in which the buffer grew (the
  // client already coalesces deltas to one state update per frame, so an
  // arrival is one wire lump).
  const arrivalsRef = React.useRef<Arrival[]>([]);
  const lastLenRef = React.useRef(content.length);
  const rateRef = React.useRef(REVEAL_DEFAULT_CPS);
  // Stable per-instance id for revealBus (id-set model): this message's own slot
  // in the "still revealing" set, so it can never clobber another segment's.
  const revealIdRef = React.useRef<string>('');
  if (!revealIdRef.current) revealIdRef.current = `rv${++revealIdCounter}`;
  targetRef.current = content;
  streamingRef.current = isStreaming;

  if (content.length > lastLenRef.current) {
    const now = performance.now();
    const arr = arrivalsRef.current;
    arr.push({ t: now, len: content.length });
    while (arr.length > 2 && now - arr[0].t > RATE_WINDOW_MS * 4) arr.shift();
    const est = estimateWireRate(arr);
    if (est !== null) rateRef.current = Math.min(REVEAL_MAX_CPS, Math.max(REVEAL_MIN_CPS, est));
  } else if (content.length < lastLenRef.current) {
    arrivalsRef.current = [];
  }
  lastLenRef.current = content.length;

  React.useEffect(() => {
    if (skip) {
      setShownLen(targetRef.current.length);
      cursorRef.current = targetRef.current.length;
      if (rafRef.current) cancelAnimationFrame(rafRef.current);
      rafRef.current = null;
      return;
    }
    // One continuous rAF loop advancing the cursor. Keeps running across the
    // streaming→settled transition so the tail drains smoothly instead of
    // snapping; stops itself once caught up AND settled.
    let stop = false;
    let last = 0;
    const tick = (now: number) => {
      if (stop) return;
      if (!last) last = now;
      const dt = Math.min(now - last, MAX_FRAME_DT_MS);
      last = now;
      const target = targetRef.current.length;
      let cur = cursorRef.current;
      if (cur < target) {
        const backlog = target - cur;
        const wire = rateRef.current;
        let cps: number;
        if (!streamingRef.current) {
          // Drain: never slower than the wire pace, and done within DRAIN_MS.
          cps = Math.max(wire, backlog / (DRAIN_MS / 1000));
        } else {
          // Jitter buffer: hold about REVEAL_LAG_MS of text in reserve. At the
          // target the speed equals the wire; a fatter reserve speeds up a
          // little, a thinner one eases down, so lump jitter never shows.
          const reserve = wire * (REVEAL_LAG_MS / 1000);
          const ratio = reserve > 0 ? backlog / reserve : 1;
          cps = wire * Math.min(1.8, Math.max(0.5, ratio));
        }
        cps = Math.min(REVEAL_MAX_CPS, Math.max(REVEAL_MIN_CPS, cps));
        cur = Math.min(cur + (dt / 1000) * cps, target);
        cursorRef.current = cur;
        const fl = Math.floor(cur);
        setShownLen((prev) => (prev !== fl ? fl : prev));
      } else if (!streamingRef.current) {
        stop = true; rafRef.current = null; return; // caught up + settled → idle
      }
      rafRef.current = requestAnimationFrame(tick);
    };
    rafRef.current = requestAnimationFrame(tick);
    return () => {
      stop = true;
      if (rafRef.current) cancelAnimationFrame(rafRef.current);
      rafRef.current = null;
    };
  }, [isStreaming, skip]);

  // Compute the string we will actually render.
  let displayed: string;
  if (skip || (!isStreaming && shownLen >= content.length)) {
    displayed = content; // oversized, or settled + fully caught up → verbatim
  } else {
    const cur = Math.min(shownLen, content.length);
    // Expose at least the first completed word the instant it exists, so the
    // opening paints in ONE piece at the thinking->response handoff: no empty
    // beat while the from-0 cursor catches up, and no char-by-char "H-i-!"
    // flicker. Until a whole word exists, show nothing rather than "H".
    const firstWs = content.search(/\s/);
    const end = firstWs > 0 ? Math.max(cur, firstWs) : 0;
    displayed = stableCut(balancedCut(content.slice(0, end)));
  }

  // Reveal signal, keyed on the ACTUAL displayed string vs the final content,
  // NOT the cursor: the cuts can render fewer chars than the cursor (a held
  // opener, a dangling **), so a cursor-based signal read "done" while the
  // visible text was still short and let the pill / questionnaire fire early.
  // Derived from render state (not the rAF loop lifecycle), and it does not
  // flip at the streaming→settled moment (the text is still behind then), so
  // nothing that reads revealBus can settle early.
  const behind = !skip && displayed.length < content.length;
  React.useEffect(() => {
    revealBus.set(revealIdRef.current, behind);
  }, [behind]);
  React.useEffect(() => {
    if (isLatest) revealBus.setShown(displayed);
  }, [isLatest, displayed]);
  React.useEffect(() => {
    const id = revealIdRef.current;
    return () => revealBus.set(id, false);
  }, []);

  return displayed;
}

/* ---- Stable markdown container ---- */
/* Renders markdown blocks into a container whose children React never
   touches: a small keyed reconciler keeps the DOM of every finished block as
   it is and replaces only the blocks whose source changed (during a stream,
   the last one). Text selection, hover states and the layout of earlier
   paragraphs survive every frame. The previous path rebuilt the whole subtree
   per frame through innerHTML: 16,700 nodes replaced for one reply
   (STREAMING-INVESTIGATION.md, finding 3). The block elements are direct
   children of the container exactly as before, so every `.markdown-content`
   style and the click delegation on the wrapper keep working. */
function StableMarkdown({ blocks, className }: { blocks: MarkdownBlock[]; className: string }) {
  const ref = React.useRef<HTMLDivElement>(null);
  const renderedRef = React.useRef<{ raw: string; nodes: ChildNode[] }[]>([]);
  React.useLayoutEffect(() => {
    const el = ref.current;
    if (!el) return;
    const prev = renderedRef.current;
    let i = 0;
    while (i < blocks.length && i < prev.length && prev[i].raw === blocks[i].raw) i++;
    for (let j = i; j < prev.length; j++) {
      for (const n of prev[j].nodes) if (n.parentNode === el) el.removeChild(n);
    }
    const next = prev.slice(0, i);
    const tpl = document.createElement('template');
    for (let j = i; j < blocks.length; j++) {
      tpl.innerHTML = blocks[j].html;
      const nodes = Array.from(tpl.content.childNodes);
      for (const n of nodes) el.appendChild(n);
      next.push({ raw: blocks[j].raw, nodes });
    }
    renderedRef.current = next;
  }, [blocks]);
  // dir="auto": the reply lays out by its own text, not the UI language.
  return <div ref={ref} dir="auto" className={className} />;
}

/* ---- Assistant Message ---- */
/* Figma: text #ccc, Reddit Sans Medium 16px leading 26px, max-width ~806px */

function AssistantMessage({
  message,
  isActivelyThinking,
  thinkingDuration,
  onRetry,
  showTaskCard,
  showAvatar,
  isLastAssistant,
  isLatestMessage = true,
}: {
  message: MessageType;
  isActivelyThinking?: boolean;
  thinkingDuration?: number;
  onRetry?: () => void;
  showTaskCard?: boolean;
  showAvatar?: boolean;
  isLatestMessage?: boolean;
  isLastAssistant?: boolean;
}) {
  const [imageHovered, setImageHovered] = React.useState(false);
  const { sendQuestionAnswer, sendRevisionSelection, openArtifactPreview, openPagePreview, sendMessage, isProcessing } = useChat();
  const layout = useOptionalLayout();
  // Image-source question -> "Connect Shutterstock": raise the Connectors panel on that row.
  const openShutterstockConnector = React.useCallback(() => {
    connectorFocusBus.focus({ slug: 'shutterstock', name: 'Shutterstock' });
    layout?.setActiveRightPanel('connectors');
    layout?.setRightPanelOpen(true);
    layout?.setRightPanelCollapsed(false);
  }, [layout]);

  // Event delegation for code block copy buttons + workspace-path links
  // (both are rendered as HTML via dangerouslySetInnerHTML).
  const handleContentClick = React.useCallback(async (e: React.MouseEvent) => {
    const target = e.target as HTMLElement;

    // Workspace artifact — a bare path mention (a.ewb-workspace-link) or an
    // explicit Markdown link like [report](/workspace/report.md) — → open the
    // artifact viewer. Checked before the site-link interception below: those
    // hrefs are root-relative and would otherwise open as a 404 site page. A
    // modified click on a link with an href (the backend serve URL) is left to
    // the browser.
    const wsLink = target.closest('a[data-workspace-path]');
    if (wsLink) {
      const path = validateWorkspaceFilePath(wsLink.getAttribute('data-workspace-path'));
      if (!path) {
        e.preventDefault();
        e.stopPropagation();
        return;
      }
      const modified = e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0;
      if (modified && wsLink.hasAttribute('href')) return;
      e.preventDefault();
      e.stopPropagation();
      openArtifactPreview(path);
      return;
    }

    // Links in a reply. A plain click on a front-end page of the user's own site
    // opens it in the right-hand preview and stays in this tab: it used to open
    // the preview AND a new browser tab (#1625), which put the same page on
    // screen twice. The old cancel-and-preview version left the click doing
    // nothing whenever the preview could not surface; openPagePreview now clears
    // the doc/code/skill pills that held the panel, so that no longer applies.
    // Still opened in a new tab, as the anchor's target=_blank rel=noopener says:
    //   - a link the preview cannot show (wp-admin, wp-login: "Edit in Elementor")
    //   - a link to another site
    //   - a modified click (Ctrl/Cmd/Shift/Alt or a non-primary button), which is
    //     the reader asking for a tab
    const mdLink = target.closest('a.markdown-link') as HTMLAnchorElement | null;
    if (mdLink) {
      const cfg = window.wposConfig ?? window.wpchatNext;
      const previewUrl = resolveSitePreviewUrl(mdLink.getAttribute('href') || '', cfg?.siteUrl, window.location.origin);
      if (previewUrl) {
        // A relative site link left to the browser would resolve against
        // wp-admin; point it at the site before any new tab opens.
        mdLink.setAttribute('href', previewUrl);
        mdLink.setAttribute('target', '_blank');
        mdLink.setAttribute('rel', 'noopener noreferrer');
        const modified = e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0;
        if (!modified && !/\/wp-(admin|login\.php)(\/|$)/.test(new URL(previewUrl).pathname)) {
          e.preventDefault();
          openPagePreview(previewUrl);
        }
      }
      return;
    }

    // Table download → open a print view of the table for Save-as-PDF.
    const tableDownloadBtn = target.closest('.table-download-btn');
    if (tableDownloadBtn) {
      e.preventDefault();
      e.stopPropagation();
      const table = tableDownloadBtn.closest('.table-block')?.querySelector('table');
      if (table && tableDownloadBtn.getAttribute('aria-busy') !== 'true') {
        // jsPDF is fetched on first click; show it is working, and ignore
        // repeat clicks until it finishes.
        tableDownloadBtn.setAttribute('aria-busy', 'true');
        (tableDownloadBtn as HTMLElement).style.opacity = '0.5';
        void downloadTableAsPdf(table as HTMLTableElement)
          .catch((err) => { console.error('[WPOS] table PDF export failed', err); })
          .finally(() => {
            tableDownloadBtn.removeAttribute('aria-busy');
            (tableDownloadBtn as HTMLElement).style.opacity = '';
          });
      }
      return;
    }

    if (!target.classList.contains('code-copy-btn')) return;
    e.preventDefault();
    e.stopPropagation();
    const codeBlock = target.closest('.code-block');
    const code = codeBlock?.querySelector('code');
    if (!code) return;
    const ok = await copyToClipboard(code.textContent || '');
    if (ok) {
      target.textContent = translate('chat.message.codeCopied');
      target.classList.add('copied');
      setTimeout(() => {
        target.textContent = translate('common.copy');
        target.classList.remove('copied');
      }, 2000);
    }
  }, [openArtifactPreview, openPagePreview]);

  // Memoize the tools array so downstream useMemos (e.g. toolImages, which
  // regex-scans every tool.result on each call) get a stable dep — otherwise
  // they re-run on every render even when message.tools hasn't changed.
  const allTools = React.useMemo(() => message.tools || [], [message.tools]);
  const taskTools = allTools.filter((t) => t.subagentLogs?.length);
  const nonTaskTools = allTools.filter((t) => !t.subagentLogs?.length);

  // Separate special interactive tools from regular tool displays
  const questionTools = nonTaskTools.filter((t) => t.name === 'AskUserQuestion');
  const revisionTools = nonTaskTools.filter((t) => t.name === 'select_widget_revision');
  const todoTools = nonTaskTools.filter((t) => t.name === 'TodoWrite');
  // CC12: the `widgetPreviewTools` computation (and its PREVIEW_TOOL_SUFFIXES
  // table) was only consumed by a fully commented-out render block below, so
  // both have been removed as dead code. Widget previews now live solely in the
  // right-side WidgetPreviewPanel.
  // Regular (mergeable) tools are aggregated into ONE working-status line per
  // response by MessageList — not rendered here. Interactive (questions/
  // revisions) and subagent task widgets stay inline below.

  // Extract images from tool results (e.g. imagine-art returns ![alt](url))
  const toolImages = React.useMemo(() => {
    const images: { src: string; alt: string }[] = [];
    const imgMdRe = /!\[([^\]]*)\]\(([^)]+)\)/g;
    for (const tool of allTools) {
      if (!tool.result) continue;
      let m: RegExpExecArray | null;
      imgMdRe.lastIndex = 0;
      while ((m = imgMdRe.exec(tool.result)) !== null) {
        images.push({ alt: m[1], src: m[2] });
      }
    }
    return images;
  }, [allTools]);

  // Strip the structured ```ask (clarifying questions, #734) and ```todos
  // (task list, #735) blocks before display so the raw JSON never shows —
  // they render as the "Questions for you" panel / Tasks panel instead.
  const strippedContent = React.useMemo(
    () => stripTodosBlock(stripAskBlock(message.content)),
    [message.content],
  );
  // Pace the backend's chunky bursts into a smooth, word-by-word reveal while
  // streaming (see useSmoothStream) — the continuous flow of beui.dev's
  // streaming-response, without the old typewriter's letter-by-letter jitter or
  // mid-token markdown flicker. Snaps to full the instant streaming stops.
  const displayedContent = useSmoothStream(strippedContent, !!message.isStreaming, isLatestMessage);

  // Reveal is fully done: the stream has stopped AND the smooth reveal has caught
  // up to the final text. Anything that should appear only AFTER the answer has
  // finished writing (the questionnaire panels below) gates on this, not on
  // `!isStreaming` alone — otherwise it pops in while the last words are still
  // landing.
  const revealComplete = !message.isStreaming && displayedContent.length >= strippedContent.length;

  // Per-block render: finished blocks come from a cache and their DOM is never
  // touched again (StableMarkdown); only the open last block re-parses per
  // frame. The old whole-document render + innerHTML swap rebuilt the entire
  // reply on every streamed frame (STREAMING-INVESTIGATION.md, finding 3).
  const blocks = React.useMemo(() => renderMarkdownBlocks(displayedContent), [displayedContent]);
  const mayHaveImages = React.useMemo(() => blocks.some((b) => /<img\s/i.test(b.html)), [blocks]);

  // The image path keeps the React segment renderer (lightbox, hover, dedupe
  // against tool images). It needs the whole-document HTML, so build that only
  // when a block actually carries an image.
  const renderedContent = React.useMemo(
    () => (mayHaveImages ? renderMarkdown(displayedContent) : ''),
    [mayHaveImages, displayedContent],
  );

  // Build a set of image URLs already shown via tool results to prevent duplicates
  const toolImageUrls = React.useMemo(() => new Set(toolImages.map((img) => img.src)), [toolImages]);

  const contentSegments = React.useMemo(
    () => (mayHaveImages
      ? splitContentAtImages(renderedContent).filter(
        // Remove image segments that are already shown via toolImages
        (seg) => seg.type !== 'image' || !toolImageUrls.has(seg.src)
      )
      : []),
    [mayHaveImages, renderedContent, toolImageUrls],
  );

  const hasImages = contentSegments.some((seg) => seg.type === 'image');

    return (
    // Avatar icon removed per request — no avatar, no spacer, no gap. The
    // response fills the column the icon used to occupy and aligns to the slot's
    // left edge (which matches the chat input box edge). `[&>*:first-child]:!mt-0`
    // keeps the first block flush. WaitingMessage's "Thinking" indicator drops
    // its avatar the same way, so nothing shifts on hand-off to this response.
    <div className="flex items-start">
      <div className="group relative flex-1 min-w-0 [&>*:first-child]:!mt-0" onClick={handleContentClick}>
      {/* Thinking blocks — only show while actively thinking (completed thinking is just noise) */}
      {isActivelyThinking && message.thinking?.filter((block) => block.content?.trim() || isActivelyThinking).map((block) => (
        <ThinkingBlock
          key={block.id}
          content={block.content}
          duration={thinkingDuration}
          isStreaming={isActivelyThinking}
        />
      ))}

      {/* Task tool widgets (subagent logs) */}
      {taskTools.map((tool) => (
        <TaskToolWidget
          key={tool.id}
          toolName={tool.displayName || tool.name}
          logs={tool.subagentLogs || []}
          isStreaming={tool.isStreaming || tool.status === 'running'}
        />
      ))}

      {/* Main content — gated on the STRIPPED text (displayedContent), not raw
          message.content: a turn that's only a ```todos / ```ask block has
          non-empty raw content but strips to "", and the raw-content gate used
          to mount this div anyway with empty innerHTML — a blank bubble where
          the "Thinking" indicator had just been. */}
      {displayedContent.trim() && !hasImages && (
        <StableMarkdown blocks={blocks} className="markdown-content assistant-msg-geist" />
      )}
      {displayedContent.trim() && hasImages && (
        <div
          dir="auto"
          className="markdown-content assistant-msg-geist"
        >
          {contentSegments.map((seg, i) =>
            // CC9: key by stable content (html body / image src) plus the index
            // as a tiebreaker, instead of the raw array index — during
            // streaming the segment list grows/reshuffles and pure-index keys
            // made React re-mount the wrong nodes (image flicker).
            seg.type === 'html' ? (
              <div key={`html-${i}-${seg.content.length}`} dangerouslySetInnerHTML={{ __html: seg.content }} />
            ) : (
              <div
                key={`img-${seg.src}-${i}`}
                onMouseEnter={() => setImageHovered(true)}
                onMouseLeave={() => setImageHovered(false)}
              >
                <ChatImage src={seg.src} alt={seg.alt} title={seg.title} />
              </div>
            ),
          )}
        </div>
      )}

      {/* Regular tools are merged into one working-status line per response
          by MessageList — nothing rendered here. */}

      {/* Images extracted from tool results — only show if content doesn't already contain them */}
      {toolImages.length > 0 && !hasImages && toolImages.map((img, i) => (
        // CC9: key by the image src (stable) plus index tiebreaker rather than
        // the streaming-derived array index alone, so newly-extracted tool
        // images don't re-key/flicker the already-rendered ones (and duplicate
        // srcs in one message can't collide on the key).
        <div
          key={`tool-img-${img.src}-${i}`}
          onMouseEnter={() => setImageHovered(true)}
          onMouseLeave={() => setImageHovered(false)}
        >
          <ChatImage src={img.src} alt={img.alt} />
        </div>
      ))}

      {/* Inline question blocks (AskUserQuestion tool). Gated on revealComplete
          so a live question waits for the answer text above it to finish
          writing; a settled/historical message has revealComplete=true, so
          already-asked/answered questions still render. */}
      {revealComplete && questionTools.map((tool) => {
        const input = tool.input as { questions?: Array<{ question: string; header?: string; options: Array<{ label: string; description?: string }>; multiSelect?: boolean }> };
        if (!Array.isArray(input.questions) || !input.questions.length) return <ToolUseDisplay key={tool.id} tool={tool} />;
        // A question whose tool already has a terminal result was answered (or
        // auto-answered) in a previous turn — persisted in the message history.
        // Pass that through so the block renders its answered recap instead of
        // re-opening as a live question when the conversation remounts (e.g.
        // switching to a new task on the left and back). Without this, local
        // submit state is lost on remount and the answered question pops open.
        const answered = tool.status === 'success' || tool.status === 'error' || !!tool.result;
        return (
          <QuestionBlock
            key={tool.id}
            persistKey={`tool:${tool.id}`}
            questions={input.questions}
            onConnectShutterstock={openShutterstockConnector}
            onSubmit={(answers) => sendQuestionAnswer(tool.id, answers)}
            answered={answered}
            answeredResult={tool.result}
          />
        );
      })}

      {/* #734 (Plan B) — structured clarifying questions via a fenced ```ask
          block (AskUserQuestion is disabled in the backend's headless CLI mode).
          Renders the full "Questions for you" panel with options/multiSelect.
          Answers are sent back as a normal chat message so the agent resumes. */}
      {isLastAssistant && revealComplete && questionTools.length === 0 && (() => {
        const askQuestions = extractAskBlock(message.content);
        if (!askQuestions) return null;
        return (
          <QuestionBlock
            key={`ask-${message.id}`}
            persistKey={questionKeyFromText('ask', message.content)}
            questions={askQuestions}
            onConnectShutterstock={openShutterstockConnector}
            onSubmit={(answers) => {
              // One "header: answer" line per question, in the order they were
              // asked, so the agent knows which answer maps to which question.
              //
              // `_auto` names ONLY the questions the user handed over with
              // "Auto answer". It used to be a batch-wide flag that returned
              // early, throwing away every answer the user had actually given —
              // one auto-answered question decided them all. Each handed-over
              // question now gets its own line saying so, so the sent message
              // shows WHICH ones the agent is choosing rather than burying them
              // in a trailing sentence.
              const auto = answers._auto;
              const autoKeys = (Array.isArray(auto) ? auto : []).map(String);
              const used = new Set<string>();
              const lines = askQuestions
                .map((q, qIdx) => {
                  const key = q.header || `question_${qIdx}`;
                  used.add(key);
                  if (autoKeys.includes(key)) return `${key}: ${AUTO_ANSWER_REPLY}`;
                  const v = answers[key];
                  if (v == null) return null;
                  const text = Array.isArray(v) ? v.join(', ') : v;
                  return text ? `${key}: ${text}` : null;
                })
                .filter((l): l is string => !!l);
              // Defensive: never silently drop an answer keyed by something the
              // question list doesn't account for.
              for (const [k, v] of Object.entries(answers)) {
                if (k === '_auto' || used.has(k)) continue;
                const text = Array.isArray(v) ? v.join(', ') : v;
                if (text) lines.push(`${k}: ${text}`);
              }
              if (!lines.length) {
                // Legacy 'true' marker, or an empty payload.
                if (auto) sendMessage('Use your best judgment.');
                return;
              }
              sendMessage(lines.join('\n'));
            }}
          />
        );
      })()}

      {/* #739 — agent asked a question as plain text (no AskUserQuestion tool):
          surface it through the questionnaire panel ONLY when it offers a
          NUMBERED list of choices. Open-ended / conversational questions stay
          as plain text. Only on the final, settled message. */}
      {isLastAssistant && revealComplete && !isProcessing && questionTools.length === 0 && !extractAskBlock(message.content) && (() => {
        const parsed = extractNumberedQuestion(message.content);
        if (!parsed) return null;
        return (
          <QuestionBlock
            key={`inline-q-${message.id}`}
            persistKey={questionKeyFromText('inline', message.content)}
            questions={[{ question: parsed.question, header: 'reply', options: parsed.options }]}
            onSubmit={(answers) => {
              // Selected option (or typed "Something else") → send as a normal
              // chat message; auto-answer → let the agent pick a sensible default.
              const reply = Object.entries(answers)
                .filter(([k]) => k !== '_auto')
                .map(([, v]) => (Array.isArray(v) ? v.join(', ') : v))
                .filter(Boolean)
                .join(' ')
                .trim();
              if (reply) sendMessage(reply);
              else if (answers._auto) sendMessage('Use your best judgment.');
            }}
          />
        );
      })()}

      {/* Inline revision selectors (select_widget_revision tool) */}
      {revisionTools.map((tool) => {
        const input = tool.input as { widget_name?: string; widget_title?: string; revisions?: WidgetRevision[] };
        if (!Array.isArray(input.revisions)) return <ToolUseDisplay key={tool.id} tool={tool} />;
        return (
          <RevisionSelector
            key={tool.id}
            widgetName={input.widget_name || ''}
            widgetTitle={input.widget_title || ''}
            revisions={input.revisions}
            onSelect={(revisionId) => sendRevisionSelection(tool.id, revisionId)}
          />
        );
      })}

      {/* CC12: removed the commented-out inline widget-preview block (and its
          dead `widgetPreviewTools` source). Previews live only in the
          right-side WidgetPreviewPanel now. */}

      {/* Tasks now render in PagePreviewPanel / WidgetPreviewPanel, not inline in messages. */}

      {/* Error */}
      {message.error && (
        <CollapsibleError error={message.error} onRetry={onRetry} />
      )}

      {/* Copy/Retry action bar moved OUT of the message — it used to be
          absolutely positioned 16px below the text and now collided with the
          merged tool line. It's rendered once at the END of the response by
          MessageList instead (below the tool line). */}
      </div>
    </div>
  );
}
