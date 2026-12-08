import { isCodexChoice, type ModelChoice } from '@/utils/modelHandshake';
import { alignToInlineEnd, getDirection } from '../../utils/direction';
import { EFFORT_HINTS, EFFORT_LABELS, type EffortLevel } from '@/utils/runtimeSelection';
import * as React from 'react';
import { ALLOWED_EXTENSIONS, FILE_ACCEPT_ATTR } from '../../utils/fileAccept';
import { createPortal } from 'react-dom';
import { Plus, ArrowUp, Square, ChevronDown, X, Check, Play, Music, FileArchive, FileText, Sparkles, Image as ImageIcon, Film, MessageSquare } from 'lucide-react';
import { useChat } from '../../context/ChatContext';
import { usePreview, SELECTION_LIMIT } from '../../context/PreviewContext';
import { useLayout } from '../../context/LayoutContext';
import { cn } from '../../utils/cn';
import { CHAT_REF_DRAG_TYPE } from '../../constants/dragTypes';
import { PluginUpdateBanner } from './PluginUpdateBanner';
import { NotificationStack, useTasksPanelState, type StackNotification, type TaskItem, type TasksSummary } from './NotificationStack';
import { AnnotationNote } from './AnnotationNote';
import { AttachMenu, type AttachMenuAction } from './AttachMenu';
import { LibraryPicker } from './LibraryPicker';
import { SkillPicker } from './SkillPicker';
import { ConnectorPicker } from './ConnectorPicker';
import type { ConnectorRow } from './ConnectorPicker';
import { connectorFocusBus } from '../../services/connectorFocusBus';
import type { SkillListEntry } from '../../services/skillsApi';
import type { SiteMedia as SiteMediaItem } from '../../hooks/useSiteMedia';
import { advanceStaleTodos, fallbackSubSteps, useTodosWithSubSteps } from '../../hooks/useTodosWithSubSteps';
import { lastTurnStartIndex } from '../../utils/turnBoundary';
import { isRunOwnedByView } from '../../utils/runScope';
import { isTasksPanelVisible } from '../../utils/tasksPanel';
import { toTaskItems } from '../../utils/taskItems';
import { InspectorIcon } from '../icons/LinkExternalIcon';
import { canSubmitAlone, chatInputBus } from '../../services/chatInputBus';
import { placeholderHold, planStarterFill } from '../../services/firstRunSuggestions';
import { useTips } from '../../hooks/useTips';
import { SLASH_COMMANDS, filterSlashCommands } from '../../constants/slashCommands';
import { SlashCommandMenu, toRow, type SlashRow } from './SlashCommandMenu';
import type { RightPanelView } from '../../context/LayoutContext';
import { questionPresenceBus } from '../../services/questionPresenceBus';
import { bugPrefillBus } from '../../services/bugPrefillBus';
import { AttachmentGalleryModal } from '../modals/AttachmentGalleryModal';
import { ImageLightbox } from '../modals/ImageLightbox';
import { ZipContentsDialog, type ZipReviewItem } from '../modals/ZipContentsDialog';
import { inspectZip, isZipUpload } from '../../utils/zipPreview';
import { PdfThumbnail } from '../panels/PdfCanvasViewer';
import { guessMimeFromName } from '../panels/MediaGalleryPanel';
import { useWorkspaceFiles } from '../../hooks/useWorkspaceFiles';
import { checkMediaExists, peekSiteMedia, ensureSiteMediaLoaded, type MediaMatch } from '../../hooks/useSiteMedia';
import { peekSiteFonts, ensureSiteFontsLoaded, type SiteFont } from '../../hooks/useSiteFonts';
import { getArtifactServeUrl } from '../../utils/workspacePath';
import { isFontFile, isCodeFile } from '../../utils/fileType';
import type { WorkspaceFileNode } from '../../services/api';
import { dashboardUrl } from '../../utils/dashboardUrl';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

// Kanban #828 / #880 (+ follow-up) — the attachment strip caps images AND
// non-image files at 4 visible cards EACH (independent budgets); anything
// past either cap collapses into a single combined "See more" overflow
// card that opens the full gallery popup.
const MAX_INLINE_IMAGE_THUMBNAILS = 4;

/** Figma "recording-01" icon — 5 vertical bars, stroke #A6A6A6, viewBox 0 0 17 17 */
/* stroke=currentColor so the voice button's text colour (idle #797979,
   hover brighter — see the button's classes) drives the glyph. A hardcoded
   stroke left the button with no visible hover state at all. */
function RecordingIcon({ size = 20 }: { size?: number }) {
  return (
   <svg width={size} height={size} viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden>
<path d="M2.5 8.33333L2.5 11.6667M6.25 5L6.25 15M10 2.5V17.5M13.75 5V15M17.5 8.33333V11.6667" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"/>
</svg>

  );
}

/** Upload skeleton tile — a content-placeholder card with a light sweep
 * across shimmer bars (two lines top, one line bottom). Shared by the
 * image / non-image / "See more" in-flight upload placeholders so they all
 * read as the same loading state. Fills the 86x86 attachment tile. */
function UploadSkeleton() {
  return (
    <div className="skeleton-card w-full h-full flex flex-col justify-between p-[12px]">
      <div className="flex flex-col gap-[7px]">
        <div className="skeleton-line h-[7px] w-[72%]" />
        <div className="skeleton-line h-[7px] w-[48%]" />
      </div>
      <div className="skeleton-line h-[7px] w-[40%]" />
    </div>
  );
}

/** Format seconds as m:ss */
function formatTime(seconds: number): string {
  const m = Math.floor(seconds / 60);
  const s = seconds % 60;
  return `${m}:${s.toString().padStart(2, '0')}`;
}

/** Real waveform visualizer — reads RMS level from AnalyserNode, draws scrolling bars */
function WaveformVisualizer({ analyser }: { analyser: AnalyserNode | null }) {
  const canvasRef = React.useRef<HTMLCanvasElement>(null);
  const barsRef = React.useRef<number[]>([]);
  const frameRef = React.useRef<number>(0);
  const lastUpdateRef = React.useRef<number>(0);
  const dataArrayRef = React.useRef<Uint8Array | null>(null);

  React.useEffect(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    const rect = canvas.getBoundingClientRect();
    const dpr = window.devicePixelRatio || 1;
    canvas.width = rect.width * dpr;
    canvas.height = rect.height * dpr;
    ctx.scale(dpr, dpr);

    const drawWidth = rect.width;
    const drawHeight = rect.height;
    const barWidth = 2;
    const gap = 2;
    const totalBars = Math.floor(drawWidth / (barWidth + gap));
    const minH = 2;

    barsRef.current = new Array(totalBars).fill(minH);

    if (analyser) {
      dataArrayRef.current = new Uint8Array(analyser.fftSize);
    }

    /** Compute RMS audio level (0..1) from the analyser */
    const getLevel = (): number => {
      // CC11: with no analyser (e.g. mic permission denied) the waveform used
      // to feed in Math.random(), faking a live signal even though nothing is
      // being recorded. Return a flat 0 so the bars render as a static idle row
      // (each falls back to the minH floor below) instead of jittering.
      if (!analyser || !dataArrayRef.current) return 0;
      analyser.getByteTimeDomainData(dataArrayRef.current as Uint8Array<ArrayBuffer>);
      let sum = 0;
      for (let i = 0; i < dataArrayRef.current.length; i++) {
        const val = (dataArrayRef.current[i] - 128) / 128;
        sum += val * val;
      }
      return Math.sqrt(sum / dataArrayRef.current.length);
    };

    const animate = (time: number) => {
      if (time - lastUpdateRef.current > 60) {
        lastUpdateRef.current = time;
        const bars = barsRef.current;
        bars.shift();
        const level = getLevel();
        // Map RMS (typically 0..0.5 for speech) to bar height
        const barH = Math.max(minH, level * drawHeight * 3);
        bars.push(Math.min(barH, drawHeight * 0.9));
      }

      const bars = barsRef.current;
      ctx.clearRect(0, 0, drawWidth, drawHeight);

      for (let i = 0; i < bars.length; i++) {
        const x = i * (barWidth + gap);
        const barH = bars[i];
        const y = (drawHeight - barH) / 2;
        const alpha = 0.3 + (i / bars.length) * 0.7;
        ctx.fillStyle = `rgba(166, 166, 166, ${alpha})`;
        ctx.beginPath();
        ctx.roundRect(x, y, barWidth, barH, 1);
        ctx.fill();
      }

      frameRef.current = requestAnimationFrame(animate);
    };

    frameRef.current = requestAnimationFrame(animate);
    return () => cancelAnimationFrame(frameRef.current);
  }, [analyser]);

  return <canvas ref={canvasRef} className="w-full h-[30px] block" />;
}

/* ── Attachment allowlist ─────────────────────────────────────────
 * Mirror of the backend upload gate (backend
 * src/routes/upload.js: ALLOWED_MIMES + TEXT_EXTENSIONS + wholesale
 * image/video/audio/text MIME prefixes). The backend stays the real
 * gate; this mirror exists so (a) the OS file dialog only offers
 * files that will actually upload (kanban #524) and (b) drag-drop or
 * "All Files" picks of unsupported types fail instantly with a clear
 * message instead of a doomed network upload.
 * WIDEN BOTH LISTS TOGETHER or the dialog hides uploadable files. */
const ALLOWED_MIMES = new Set([
  'application/pdf',
  'application/msword',
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  'application/json',
  'application/zip',
  'application/x-zip-compressed',
  'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  'application/vnd.ms-excel',
  'application/vnd.oasis.opendocument.spreadsheet',
  'application/javascript',
  'application/xml',
  'application/x-yaml',
  'application/x-php',
  'application/x-python',
  // Fonts (kanban #859) — browsers/OSes are inconsistent about which of
  // these they report, so both the modern `font/*` prefix (handled below
  // via ALLOWED_MIME_PREFIXES) and the legacy `application/font-*` /
  // `application/x-font-*` / .eot forms need explicit entries.
  'application/font-woff',
  'application/font-woff2',
  'application/font-sfnt',
  'application/x-font-ttf',
  'application/x-font-otf',
  'application/vnd.ms-fontobject',
]);
const ALLOWED_MIME_PREFIXES = ['image/', 'video/', 'audio/', 'text/', 'font/'];
const ALLOWED_EXTENSION_SET = new Set(ALLOWED_EXTENSIONS);

/* OS shortcut/link formats. Windows Explorer ALWAYS shows .lnk/.url
 * in file dialogs regardless of the accept filter (they are shell
 * link objects), so they can be picked even though we never offer
 * them. Worse, some systems register them with a text/* MIME, which
 * would slip past the wholesale text/* allow rule on both ends.
 * Deny by extension BEFORE any MIME check. */
const DENIED_EXTENSIONS = new Set(['.url', '.lnk', '.webloc', '.desktop']);


/** True when the backend upload fileFilter would accept this file. */
function isAllowedFile(f: File): boolean {
  const dot = f.name.lastIndexOf('.');
  const ext = dot >= 0 ? f.name.slice(dot).toLowerCase() : '';
  if (DENIED_EXTENSIONS.has(ext)) return false;
  if (f.type && ALLOWED_MIME_PREFIXES.some((p) => f.type.startsWith(p))) return true;
  if (f.type && ALLOWED_MIMES.has(f.type)) return true;
  return ext !== '' && ALLOWED_EXTENSION_SET.has(ext);
}

// CC13: removed the unused `SpeechRecognitionType` alias (it was never
// referenced). Minimal structural types below describe just the bits of the
// vendor-prefixed SpeechRecognition API we actually use, so the refs are no
// longer `any`.
interface MinimalSpeechRecognition {
  continuous: boolean;
  interimResults: boolean;
  lang: string;
  onresult: ((event: SpeechRecognitionResultEventLike) => void) | null;
  onerror: ((event: { error: string }) => void) | null;
  start: () => void;
  stop: () => void;
}
interface SpeechRecognitionResultEventLike {
  resultIndex: number;
  results: ArrayLike<ArrayLike<{ transcript: string }> & { isFinal: boolean }>;
}

/**
 * Chat input with voice recording support.
 * Uses getUserMedia + AnalyserNode for waveform, SpeechRecognition for STT.
 */
/** Typing animation suffixes for the welcome screen placeholder */
/* Catalog keys, read when each one is typed so the words follow the UI
   language. The sentence around them is `composer.typing.placeholder`, whose
   {thing} is the part being typed; English reads "Ask WPOS to create a "
   followed by the suffix, exactly as before. */
const TYPING_SUFFIX_KEYS = [
  'composer.typing.landingPage',
  'composer.typing.blogPost',
  'composer.typing.heroSection',
  'composer.typing.contactForm',
  'composer.typing.pricingTable',
  'composer.typing.photoGallery',
  'composer.typing.testimonialsSlider',
  'composer.typing.faqSection',
  'composer.typing.teamPage',
  'composer.typing.portfolioGrid',
];
const TYPING_SPEED = 65;   // ms per character typing
const ERASING_SPEED = 35;  // ms per character erasing
const PAUSE_AFTER_TYPE = 2000;  // ms pause after fully typed
const PAUSE_AFTER_ERASE = 400;  // ms pause after fully erased

/** Hook: animated placeholder with typing effect */
function useTypingPlaceholder(active: boolean): string {
  /* Only the typed part is state; the sentence around it is read at render,
     so a language switch shows at once. */
  const [display, setDisplay] = React.useState('');
  const stateRef = React.useRef({
    suffixIndex: 0,
    charIndex: 0,
    phase: 'typing' as 'typing' | 'pausing' | 'erasing' | 'waiting',
  });

  React.useEffect(() => {
    if (!active) {
      setDisplay('');
      return;
    }

    const tick = () => {
      const s = stateRef.current;
      const suffix = translate(TYPING_SUFFIX_KEYS[s.suffixIndex]);

      if (s.phase === 'typing') {
        s.charIndex++;
        setDisplay(suffix.slice(0, s.charIndex));
        if (s.charIndex >= suffix.length) {
          s.phase = 'pausing';
          timer = window.setTimeout(tick, PAUSE_AFTER_TYPE);
          return;
        }
        timer = window.setTimeout(tick, TYPING_SPEED);
      } else if (s.phase === 'pausing') {
        s.phase = 'erasing';
        timer = window.setTimeout(tick, ERASING_SPEED);
      } else if (s.phase === 'erasing') {
        s.charIndex--;
        setDisplay(suffix.slice(0, s.charIndex));
        if (s.charIndex <= 0) {
          s.phase = 'waiting';
          timer = window.setTimeout(tick, PAUSE_AFTER_ERASE);
          return;
        }
        timer = window.setTimeout(tick, ERASING_SPEED);
      } else if (s.phase === 'waiting') {
        s.suffixIndex = (s.suffixIndex + 1) % TYPING_SUFFIX_KEYS.length;
        s.charIndex = 0;
        s.phase = 'typing';
        timer = window.setTimeout(tick, TYPING_SPEED);
      }
    };

    let timer = window.setTimeout(tick, TYPING_SPEED);
    return () => clearTimeout(timer);
  }, [active]);

  return translate('composer.typing.placeholder', { thing: display });
}

/* ── Model picker ─────────────────────────────────────────────────
 * Extracted so the dropdown menu can be rendered through a React portal
 * (`createPortal` → document.body). The chat-input wrapper applies
 * `overflow-hidden` whenever a notification banner is showing — that
 * was clipping the top of the inline-positioned menu, so the "Balanced"
 * row at the top of the list disappeared behind the wrapper edge
 * whenever the red error banner was up. Portaling escapes the clip and
 * lets the dropdown paint at its real coordinates above the trigger. */


/* Labels are catalog keys, read in modelOptions() when the menu renders. */
const MODEL_OPTIONS: { value: ModelChoice; labelKey: string; descKey: string }[] = [
  // 'Quick' (haiku) was sunset 2026-05-05 — Haiku in WPOS's MCP-heavy
  // workspace had a 172K baseline because the CLI dumps full tool schemas
  // instead of deferring (Haiku doesn't reliably use ToolSearch), which
  // caused auto-compaction on every short turn. The backend silently
  // rewrites any incoming model:'haiku' WS message to 'sonnet' so older
  // plugin builds still work.
  { value: 'sonnet', labelKey: 'composer.model.balanced', descKey: 'composer.model.balancedDesc' },
  { value: 'opus', labelKey: 'composer.model.expert', descKey: 'composer.model.expertDesc' },
  // 'Expert 1M' (opus-1m) was retired — only Balanced/Expert ship now. Backend
  // coerces any stray 'opus-1m' from old clients to 'opus'.
  // Frontier (Fable 5) was removed 2026-06-13 after Anthropic pulled the
  // model. Backend downgrades any stray 'fable'/'fable-1m' to opus.
];

function modelLabel(m: ModelChoice): string {
  if (m === 'gpt-6-astra') return 'Codex Astra';
  if (m === 'gpt-6.1-sol') return 'Codex 6.1 Sol';
  if (m === 'gpt-6-luna') return 'Codex Luna';
  if (m === 'codex') return 'Codex';
  return m === 'opus' ? translate('composer.model.expert') : translate('composer.model.balanced');
}

function modelOptions(model: ModelChoice, choices?: ModelChoice[] | null) {
  if (choices) return [
    { value: 'codex' as const, label: 'Codex', desc: translate('composer.model.codexDesc') },
    { value: 'gpt-6-astra' as const, label: 'Codex Astra', desc: translate('composer.model.astraDesc') },
    { value: 'gpt-6.1-sol' as const, label: 'Codex 6.1 Sol', desc: translate('composer.model.solDesc') },
    { value: 'gpt-6-luna' as const, label: 'Codex Luna', desc: translate('composer.model.lunaDesc') },
    { value: 'sonnet' as const, label: translate('composer.model.claudeMode', { mode: translate('composer.model.balanced') }), desc: translate('composer.model.claudeBalancedDesc') },
    { value: 'opus' as const, label: translate('composer.model.claudeMode', { mode: translate('composer.model.expert') }), desc: translate('composer.model.claudeExpertDesc') },
  ].filter(option => choices.includes(option.value));
  return isCodexChoice(model)
    ? [{ value: 'codex' as const, label: 'Codex', desc: translate('composer.model.codexOnlyDesc') }]
    : MODEL_OPTIONS.map(({ value, labelKey, descKey }) => ({ value, label: translate(labelKey), desc: translate(descKey) }));
}

interface ModelPickerProps {
  model: ModelChoice;
  choices?: ModelChoice[] | null;
  pending?: boolean;
  /** The server selected a model this build doesn't know; never relabel it. */
  unavailable?: boolean;
  /** False until the backend has named the agent; show nothing provider-specific. */
  ready?: boolean;
  setModel: (m: ModelChoice) => void;
  /** Current chat's thinking effort; shown as "Claude Expert · High". */
  effort?: EffortLevel | null;
  /** Levels the selected model accepts. Empty or absent hides the section. */
  effortLevels?: EffortLevel[];
  setEffort?: (e: EffortLevel) => void;
  isOpen: boolean;
  setIsOpen: (open: boolean) => void;
}

export function ModelPicker({ model, choices, pending, unavailable, ready = true, setModel, effort, effortLevels, setEffort, isOpen, setIsOpen }: ModelPickerProps) {
  const { t } = useT();
  const triggerRef = React.useRef<HTMLDivElement>(null);
  const [coords, setCoords] = React.useState<{ left: number; top?: number; bottom?: number; width: number; maxHeight: number } | null>(null);
  const options = modelOptions(model, choices);
  const efforts = !unavailable && setEffort ? effortLevels ?? [] : [];
  const shownEffort = effort && efforts.includes(effort) ? effort : null;
  /* The effort section always shows (so the menu doesn't change size between
     providers); with no levels for this model it is disabled with a note. */
  const showEffortSection = !unavailable && !!setEffort;
  const effortNote = isCodexChoice(model)
    ? t('composer.model.effortUnavailableCodex')
    : t('composer.model.effortUnavailable');
  const MENU_WIDTH = 236;
  const MENU_OFFSET = 8;
  /* Room under the selector that still makes a usable menu. The full menu
     (models + effort row) is ~270px; with less it scrolls inside maxHeight
     rather than jumping above and covering the welcome heading. A composer
     pinned to the bottom of a conversation has far less, so it opens up. */
  const MENU_MIN_BELOW = 160;

  /* Re-measure every time the dropdown opens, then again on scroll/resize
     while it's open. Pointer-events on the backdrop keep clicks routed
     correctly even though the menu lives outside the wrapper. */
  React.useLayoutEffect(() => {
    if (!isOpen) {
      setCoords(null);
      return;
    }
    const place = () => {
      const el = triggerRef.current;
      if (!el) return;
      const r = el.getBoundingClientRect();
      const width = Math.min(MENU_WIDTH, window.innerWidth - 16);
      // Edge-aligned with the selector on its inline-end side.
      const left = Math.max(8, Math.min(alignToInlineEnd(r, width, getDirection(el)), window.innerWidth - width - 8));
      /* Anchor by `bottom` so the menu grows upward from just above the
         trigger regardless of how many rows it holds — positioning the top
         edge from a hardcoded height guess clipped the last rows below the
         viewport once the model list outgrew the guess (#523). */
      /* Open from the selector itself, right edges aligned, and never under
         the WP admin bar (it's drawn on top of us). */
      const anchorTop = r.top;
      const adminBar = document.getElementById('wpadminbar');
      const topLimit = (adminBar ? Math.max(0, adminBar.getBoundingClientRect().bottom) : 0) + 8;
      const roomAbove = anchorTop - MENU_OFFSET - topLimit;
      const roomBelow = window.innerHeight - r.bottom - MENU_OFFSET - 8;
      /* Down when it fits, like the + menu beside it (AttachMenu): on the
         new-task screen the composer is centred, so the menu drops under the
         selector and the welcome heading stays readable; in a conversation
         the composer is pinned to the bottom, nothing fits below, and it
         opens upward as before. Neither fits: the roomier side. */
      if (roomBelow >= MENU_MIN_BELOW || roomBelow > roomAbove) {
        setCoords({ left, top: r.bottom + MENU_OFFSET, width, maxHeight: Math.max(160, roomBelow) });
      } else {
        setCoords({ left, bottom: window.innerHeight - anchorTop + MENU_OFFSET, width, maxHeight: Math.max(160, roomAbove) });
      }
    };
    place();
    window.addEventListener('scroll', place, true);
    window.addEventListener('resize', place);
    return () => {
      window.removeEventListener('scroll', place, true);
      window.removeEventListener('resize', place);
    };
  }, [isOpen]);

  if (!ready) return <span aria-busy="true" className="text-[14px] leading-[20px] text-[var(--text-placeholder)]">{t('common.loading')}</span>;
  if (isCodexChoice(model) && !choices) return <span className="text-[14px] leading-[20px] text-[var(--text-placeholder)]">Codex</span>;
  if (choices && !choices.length) {
    return <span className="text-[14px] leading-[20px] text-[var(--text-placeholder)]">{unavailable ? t('composer.model.unavailable') : modelLabel(model)}</span>;
  }

  return (
    <div className="relative min-w-[34px]">
      <div
        ref={triggerRef}
        role="button"
        aria-label={t('composer.model.triggerLabel')}
        aria-expanded={isOpen}
        tabIndex={0}
        onClick={() => setIsOpen(!isOpen)}
        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setIsOpen(!isOpen); } }}
        className={cn('ewb-model-trigger flex items-center max-w-full gap-[4px] ps-[10px] pe-[6px] rounded-[8px] font-medium text-[14px] leading-[20px] transition-colors cursor-pointer', pending ? 'min-h-[38px] py-[4px]' : 'h-[30px]', isOpen && 'is-open')}
        style={{ fontFamily: 'var(--font-geist)' }}
      >
        <span className="flex flex-col items-start min-w-0">
          {/* Chevron lives on the name row so it stays aligned with the model name
              when the "Next reply" label adds a second line. */}
          <span className={cn('flex items-center gap-[4px] max-w-full min-w-0', pending && 'leading-[16px]')}>
            <span className="truncate">
              {unavailable ? t('composer.model.unavailable') : choices && !isCodexChoice(model) ? t('composer.model.claudeMode', { mode: modelLabel(model) }) : modelLabel(model)}
              {shownEffort && ` · ${EFFORT_LABELS[shownEffort]}`}
            </span>
            <ChevronDown size={18} className="shrink-0" />
          </span>
          {pending && <span className="text-[11px] leading-[14px]">{t('composer.model.nextReply')}</span>}
        </span>
      </div>

      {isOpen && coords && createPortal(
        <>
          {/* Backdrop — full-viewport click trap so anywhere outside the menu dismisses it. */}
          <div className="fixed inset-0 z-[9998]" onClick={() => setIsOpen(false)} />
          <div
            role="group"
            aria-label={t('composer.model.menuLabel')}
            className="ewb-model-menu fixed z-[9999] flex flex-col gap-[1px] overflow-y-auto overflow-x-hidden rounded-[12px] border border-[var(--border-composer)] bg-[var(--surface-menu)] p-[4px]"
            style={{
              left: coords.left, top: coords.top, bottom: coords.bottom, width: coords.width, maxHeight: coords.maxHeight,
              fontFamily: 'var(--font-system)',
            }}
          >
            <div className="px-[8px] pt-[6px] pb-[4px] text-[11px] leading-[14px] font-medium text-[var(--text-dim)]">{t('composer.model.heading')}</div>
            {options.map((opt, i) => {
              const isSelected = !unavailable && model === opt.value;
              const next = options[i + 1];
              const endsGroup = next && (!choices || isCodexChoice(opt.value) !== isCodexChoice(next.value));
              const pick = () => { setModel(opt.value); setIsOpen(false); };
              return (
                <React.Fragment key={opt.value}>
                  <div
                    role="button"
                    tabIndex={0}
                    aria-pressed={isSelected}
                    onClick={pick}
                    onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } }}
                    className="w-full shrink-0 flex items-center gap-[8px] px-[8px] py-[5px] rounded-[8px] transition-colors cursor-pointer outline-none hover:bg-[var(--surface-hover)] focus-visible:bg-[var(--surface-hover)]"
                  >
                    <div className="flex flex-1 flex-col items-start min-w-0">
                      <span className="text-[13px] font-medium leading-[18px] text-[var(--text-primary)]">
                        {opt.label}
                      </span>
                      <span className="text-[11.5px] leading-[15px] text-[var(--text-dim)]">
                        {opt.desc}
                      </span>
                    </div>
                    <span aria-hidden="true" className="w-[16px] shrink-0 flex justify-center">
                      {isSelected && <Check size={14} strokeWidth={2.2} className="text-[var(--text-primary)]" />}
                    </span>
                  </div>
                  {endsGroup && <div className="h-px shrink-0 mx-[8px] my-[3px] bg-[var(--border-composer)]" />}
                </React.Fragment>
              );
            })}
            {/* Thinking effort (#1629): one compact segmented row, so the menu
                fits short screens (ISS-1647). Always shown; disabled with a
                note when the model takes no effort (Codex), so the menu keeps
                its size when switching providers. */}
            {showEffortSection && <div role="group" aria-label={t('composer.model.effortHeading')} aria-disabled={efforts.length === 0} className="shrink-0 flex flex-col gap-[7px] mt-[3px] pt-[9px] px-[8px] pb-[6px] border-t border-[var(--border-composer)]">
              <span className="text-[11px] leading-[14px] font-medium text-[var(--text-dim)]">{t('composer.model.effortHeading')}</span>
              <div
                className="flex gap-[2px] p-[3px] rounded-[9px] bg-[var(--surface-hover)]"
                style={{ opacity: efforts.length ? 1 : 0.45 }}
              >
                {(efforts.length ? efforts : (['low', 'medium', 'high', 'max'] as EffortLevel[])).map(level => {
                  const enabled = efforts.length > 0;
                  const selected = shownEffort === level;
                  const pick = () => { if (!enabled) return; setEffort?.(level); setIsOpen(false); };
                  return (
                    <div
                      key={level}
                      role="button"
                      tabIndex={enabled ? 0 : -1}
                      aria-pressed={selected}
                      aria-disabled={!enabled}
                      title={enabled ? EFFORT_HINTS[level] : effortNote}
                      onClick={pick}
                      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } }}
                      className={cn(
                        'ewb-effort-seg flex-auto px-[8px] h-[24px] flex items-center justify-center rounded-[6px] text-[12px] font-medium transition-all select-none outline-none',
                        enabled ? 'cursor-pointer' : 'cursor-not-allowed',
                        selected
                          ? 'bg-[var(--surface-menu)] text-[var(--text-primary)]'
                          : cn('text-[var(--text-dim)]', enabled && 'hover:text-[var(--text-primary)] focus-visible:text-[var(--text-primary)]'),
                      )}
                    >
                      {EFFORT_LABELS[level]}
                    </div>
                  );
                })}
              </div>
              <div className="text-[11.5px] leading-[15px] text-[var(--text-dim)] min-h-[15px] px-[1px]">
                {efforts.length ? (shownEffort ? EFFORT_HINTS[shownEffort] : t('composer.model.effortPrompt')) : effortNote}
              </div>
            </div>}
          </div>
        </>,
        document.getElementById('wpos-chat-root') ?? document.body,
      )}
    </div>
  );
}

/* Normalize a media filename to a comparison key that's stable across the
   renames WordPress and this app apply on (re-)upload, so a file dropped again
   is recognized as the SAME asset even when the stored copy was renamed:
     • app upload rename    "photo-1729000000000-a1b2c3.jpg" → "photo"
     • WP collision suffix  "photo-1.jpg" / "photo-2.jpg"     → "photo"
     • WP big-image scaled  "photo-scaled.jpg"                → "photo"
     • WP size variant      "photo-214x300.jpg"               → "photo"
   The extension is kept in the key so "photo.jpg" never matches "photo.png".
   Collapsing is deliberately aggressive; the caller pairs it with a file-size
   check so two genuinely-different files that share a base name aren't merged. */
function mediaDedupeKey(filename: string): string {
  const dot = filename.lastIndexOf('.');
  const ext = dot > 0 ? filename.slice(dot + 1).toLowerCase() : '';
  let base = dot > 0 ? filename.slice(0, dot) : filename;
  base = base.replace(/\s+/g, '-');                   // WP turns spaces into "-"
  base = base.replace(/-\d{10,}-[0-9a-f]{6,}$/i, ''); // app "-<ts>-<hash>"
  base = base.replace(/-scaled$/i, '');               // WP big-image scaled
  base = base.replace(/-\d+x\d+$/i, '');              // WP "-WxH" size variant
  base = base.replace(/-\d{1,4}$/i, '');              // WP "-N" collision copy
  base = base.replace(/-+/g, '-').replace(/^-|-$/g, ''); // tidy repeats/edges
  return `${base.toLowerCase()}.${ext}`;
}

export function ChatInput({ welcomeMode = false }: { welcomeMode?: boolean }) {
  const {
    sendMessage,
    steerRun,
    abort,
    isStreaming,
    isProcessing,
    isRunActive,
    processingConversationId,
    currentConversation,
    model,
    setModel,
    providerChoices,
    providerSwitchPending,
    providerModelUnavailable,
    modelReady,
    effort,
    effortLevels,
    setEffort,
    attachedFiles,
    addAttachedFiles,
    attachExistingFile,
    attachSkill,
    openSkillTab,
    removeAttachedFile,
    clearAttachedFiles,
    referencedConversations,
    attachConversationRef,
    removeConversationRef,
    connectionStatus,
    browserPreview,
    pagePreview,
    notifications,
    dismissNotification,
    pushNotification,
    messages,
    runStopped,
    carriedTodos,
    conversations,
    selectConversation,
    startNewChat,
    compactConversation,
    clearContext,
    setActiveDocId,
    setActiveSkillId,
  } = useChat();
  const { t: tr } = useT();
  const {
    selectedElements, removeSelectedElement, clearSelection, setElementComment, focusSelectedElement, activatedPick,
    selectionLimitHitAt, inspectorMode, setInspectorMode,
  } = usePreview();
  const { activeRightPanel, rightPanelOpen, setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed } = useLayout();
  const previewOpen = !!browserPreview || !!pagePreview
    || (rightPanelOpen && (activeRightPanel === 'page-preview' || activeRightPanel === 'widget-preview'));

  const [value, setValue] = React.useState('');

  /* ── New stacked notifications + Tasks panel (Figma 8391:4446 / 8425:1604) ──
     ALL ChatContext notifications now render here, in the new stacked design,
     instead of the old single-slot NotificationBanner merged into the composer. */

  // Open the bug reporter (right-panel 'bug' view) — wired to the "Report
  // issue" action on error banners. When invoked from a banner it seeds the
  // failing message as the (editable) bug title so "What went wrong?" opens
  // pre-filled with the issue.
  const openBugReport = React.useCallback((prefillTitle?: string) => {
    if (prefillTitle) bugPrefillBus.set(prefillTitle);
    setActiveRightPanel('bug');
    setRightPanelOpen(true);
    // If the right panel is collapsed, auto-expand it so the Report-a-Bug
    // tab is actually visible when the user clicks "Report issue".
    setRightPanelCollapsed(false);
  }, [setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed]);

  // Compaction elapsed-time readout (kanban #916) — the backend `compacting`
  // event carries no real progress, and a fabricated percentage that eases
  // toward 99% and freezes there reads as "stuck"/broken. Elapsed time is
  // honest about what we actually know (how long it's been running) and
  // keeps advancing for as long as compaction does. Keyed on the banner's
  // PRESENCE (not isCompacting) so it also animates when force-previewed.
  const compactingActive = React.useMemo(
    () => notifications.some((n) => n.id === 'compacting'),
    [notifications],
  );
  const [compactElapsedLabel, setCompactElapsedLabel] = React.useState('0:00');
  React.useEffect(() => {
    if (!compactingActive) { setCompactElapsedLabel('0:00'); return; }
    const startedAt = Date.now();
    const tick = () => {
      const secs = Math.floor((Date.now() - startedAt) / 1000);
      setCompactElapsedLabel(`${Math.floor(secs / 60)}:${String(secs % 60).padStart(2, '0')}`);
    };
    tick();
    const id = window.setInterval(tick, 1000);
    return () => window.clearInterval(id);
  }, [compactingActive]);

  // Map ChatContext notifications → the stacked design. Error banners without
  // their own action get a "Report issue" CTA that opens the bug reporter.
  //
  // CC8: this base map deliberately does NOT depend on `compactElapsedLabel`.
  // It updates every second while compacting, and folding it in here rebuilt
  // the WHOLE notifications array (new object identities for every banner) on
  // every tick, re-rendering each banner — and each one paints a
  // backdrop-filter blur, so the per-tick churn was expensive. Here the
  // compacting entry gets its icon/colour but a fixed placeholder `progress`;
  // the live elapsed-time string is injected in a
  // second, cheaper pass below so only that one entry's object changes per tick.
  const baseStackNotifications = React.useMemo<StackNotification[]>(() => {
    return notifications.map((n) => {
      const mapped: StackNotification = {
        id: n.id,
        type: n.type,
        message: n.message,
        actionLabel: n.actionLabel,
        actionUrl: n.actionUrl,
        onAction: n.onAction,
        secondaryActionLabel: n.secondaryActionLabel,
        onSecondaryAction: n.onSecondaryAction,
        dismissible: n.dismissible,
      };
      // "Report issue" on error banners → open the bug reporter. Excludes
      // composio-disconnect: it's shown in red/error styling because a
      // disconnect is a negative event (kanban #908), but it's a normal
      // user-initiated action that succeeded, not a failure — it shouldn't
      // prompt the user to file a bug report about their own action.
      // composio-connect-error is also excluded: a failed/abandoned OAuth
      // connect (e.g. "connection window closed") is a normal, retryable
      // connector event — not a bug to report — same rationale as disconnect.
      if (
        n.type === 'error' && !n.actionLabel
        && n.id !== 'composio-disconnect' && n.id !== 'composio-connect-error'
      ) {
        mapped.actionLabel = translate('composer.notifications.reportIssue');
        mapped.onAction = () => openBugReport(n.message);
        mapped.actionUrl = undefined;
      }
      // Plan connector limit (Free = 0): say what to do and link to the plan page.
      if (n.id === 'composio-connect-error' && /integration limit reached/i.test(n.message)) {
        mapped.message = /allows 0 /i.test(n.message)
          ? translate('composer.notifications.connectorsNeedPlan')
          : n.message;
        mapped.actionLabel = translate('composer.notifications.upgrade');
        mapped.actionUrl = dashboardUrl('/dashboard/plan');
        mapped.onAction = undefined;
      }
      // "Add credits" on the credit-usage warning → route to the add-ons page
      // (render-layer only — the ChatContext notification is left untouched).
      if (n.id === 'credit-warning') {
        mapped.actionLabel = translate('composer.notifications.addCredits');
        mapped.actionUrl = dashboardUrl('/dashboard/plan/addon');
        mapped.onAction = undefined;
      }
      // Connector connect/disconnect → the bezier connector icon. On connect,
      // shorten the verbose "X connected — WPOS can use it…" copy to just
      // "X connected" (render-layer only). Both untouched in ChatContext.
      if (
        n.id === 'composio-mcp-reload' || n.id === 'composio-disconnect'
        || n.id === 'composio-connect-error'
        /* First-party connects (Figma, Stitch, WooCommerce, Google) raised
           from ConnectorDetailModal. Listed here so they get the same icon and
           the same shortening as a Composio connect — the user connected a
           connector either way, and which backend carries it is not something
           the strip should betray. */
        || n.id === 'connector-connected'
        || n.id === 'connector-connected-unverified'
      ) {
        mapped.iconKey = 'bezier';
        /* Only the connect-success copy carries "X connected" to shorten; the
           error message has no such match so it passes through unchanged.

           The unverified variant is exempt: it is also "X connected — …", so
           the regex would match and throw away the only part that matters —
           that the credential was saved but never proven. Same icon, full
           sentence. */
        if (n.id !== 'connector-connected-unverified') {
          const m = n.message.match(/^(.*?) connected\b/);
          if (m) mapped.message = translate('composer.notifications.connected', { name: m[1] });
        }
      }
      // Compaction strip. In progress → orange running spinner with a live
      // elapsed-time readout (kanban #916). Just-finished (ChatContext sets
      // type 'success') → green check with NO time value (kanban #934 — the
      // elapsed-time ref resets to 0:00 the instant compaction ends, so the
      // done banner was showing a bogus "0:00" instead of the real duration;
      // simplest correct fix is to just not show a number once it's done).
      // The live elapsed-time string for the in-progress case is injected in
      // the pass below (CC8), not here.
      if (n.id === 'compacting') {
        const done = n.type === 'success';
        mapped.iconKey = done ? 'check' : 'spinner';
        // Tokens, not hexes: their dark values are these same two colours, and
        // light swaps them for ones that read on white.
        mapped.iconColor = done ? 'var(--status-success-accent)' : 'var(--accent-orange)';
        mapped.progress = done ? undefined : '0:00';
      }
      // Explicit per-notification icon opt-in — the zip file-restore banner
      // sets `icon: 'check'` so it leads with a green check instead of the
      // success variant's default 'activity' glyph. Kept as an explicit flag
      // (not a blanket success→check rule) so task-complete green banners stay
      // on the activity icon. Colour falls back to the variant accent (#6EC095).
      // Pass an explicit icon straight through — 'check' (zip restore) plus the
      // file-type glyphs (image/video/audio/font/doc/file) used by the
      // "attached the existing copy" banner. All are valid NotifIconKeys.
      if (n.icon) {
        mapped.iconKey = n.icon;
      }
      return mapped;
    });
  },
  [notifications, openBugReport]);

  // CC8: inject the live compaction elapsed-time string into ONLY the
  // 'compacting' entry. This re-runs every tick (compactElapsedLabel changes)
  // but reuses the base array and every other banner's object reference
  // unchanged — so when NotificationStack's Banner is memo-comparable, only
  // the compacting banner re-renders, not the whole (blur-heavy) stack. A
  // finished ('success') compaction keeps its frozen elapsed time from the
  // base map and is left untouched here.
  const compactAdjustedNotifications = React.useMemo<StackNotification[]>(() => {
    const idx = baseStackNotifications.findIndex(
      (n) => n.id === 'compacting' && n.iconKey === 'spinner',
    );
    if (idx === -1) return baseStackNotifications;
    const next = baseStackNotifications.slice();
    next[idx] = { ...next[idx], progress: compactElapsedLabel };
    return next;
  }, [baseStackNotifications, compactElapsedLabel]);

  // Live tasks for the Tasks panel — same source as the right-panel drawer.
  // `isRunActive` (not the raw isProcessing/isStreaming) so a todo left stuck
  // `in_progress` after the run ends stops counting as "running" — and so a run
  // in ANOTHER conversation can't keep this conversation's restored checklist
  // alive on screen.
  const { currentTodos: ownTodos, subStepsByTodo: ownSubSteps } = useTodosWithSubSteps(messages, isRunActive);
  /* A run a refresh paused keeps its task list on screen: while paused, and after
     Continue until the agent writes a list of its own. */
  const useCarried = !!carriedTodos && (ownTodos.length === 0 || !isRunActive);
  /* The paused list is the agent's last snapshot; correct it with the work the
     run actually did (images generated, widgets built) before it was stopped. */
  const carriedShown = React.useMemo(() => {
    if (!carriedTodos) return null;
    const sorted = [...messages].sort((a, b) => a.timestamp - b.timestamp);
    return advanceStaleTodos(carriedTodos, sorted, lastTurnStartIndex(sorted), true);
  }, [carriedTodos, messages]);
  const currentTodos = useCarried ? carriedShown! : ownTodos;
  const subStepsByTodo = React.useMemo(() => {
    if (!useCarried) return ownSubSteps;
    const sorted = [...messages].sort((a, b) => a.timestamp - b.timestamp);
    const turn = lastTurnStartIndex(sorted);
    const out: Record<string, ReturnType<typeof fallbackSubSteps>> = {};
    for (const t of currentTodos) if (t.status === 'in_progress') out[t.content] = fallbackSubSteps(t.content, sorted, turn);
    return out;
  }, [useCarried, ownSubSteps, currentTodos, messages]);
  // Sort like the old panel: running (in_progress) pinned to the top, pending
  // next, completed sink to the bottom. See toTaskItems for the text/subtitle
  // fallback that keeps a running row from ever showing as a bare spinner.
  const taskItems = React.useMemo<TaskItem[]>(
    () => toTaskItems(currentTodos, subStepsByTodo, tr),
    [currentTodos, subStepsByTodo, tr],
  );
  const tasksSummary = React.useMemo<TasksSummary>(() => ({
    active: currentTodos.filter((t) => t.status !== 'completed').length,
    running: currentTodos.filter((t) => t.status === 'in_progress').length,
    items: taskItems,
  }), [currentTodos, taskItems]);

  /* Whether the Tasks panel shows at all — no plan, a stopped run, or nothing
     left incomplete all hide it. The rule (and why an all-complete plan hides
     mid-run) lives in utils/tasksPanel. */
  const tasksVisible = useCarried || isTasksPanelVisible(currentTodos, { isRunActive, runStopped });

  /* Platform tip (#1290 B). Rendered through the SAME stack as the real banners
     rather than as its own widget: that inherits the Figma strip styling, the
     6px gaps and the skirt for free, and guarantees a tip can never overlap a
     banner. It is appended LAST so a genuine notification (error, credits,
     compaction) always sits above it — a tip must never outrank something the
     user has to act on.

     Deliberately NOT routed through ChatContext.notifications: those have
     single-slot replace semantics and their own dismissal bookkeeping, so a
     tip landing there would evict real banners. Computed at render instead, so
     it never enters that state at all.

     When it's allowed on screen at all (Atif): ONLY while the agent is
     actually working. An idle composer is the user's turn to think, and a hint
     that appears while they are typing is an interruption, not a help. Tied to
     `isRunActive` rather than the raw processing flags so a run in ANOTHER
     conversation can't put a tip on this one.

     Still suppressed while the Tasks panel has something on it: the tip and
     the panel share this stack, and a hint about some other feature does not
     belong next to a checklist the user is watching run. The schedule itself
     (three minutes in, then one every five) lives in useTips, and a tip
     suppressed here keeps its turn rather than losing it — so gating on the
     run costs the user nothing, it just moves the tip to a moment they are
     waiting anyway. This is why the block sits below `tasksVisible` instead of
     up with the other banner memos. */
  const tipsAllowed = isRunActive && !welcomeMode && !tasksVisible;
  const { tip, dismiss: dismissTip } = useTips(tipsAllowed);
  const stackNotifications = React.useMemo<StackNotification[]>(() => {
    if (!tip) return compactAdjustedNotifications;
    return [
      ...compactAdjustedNotifications,
      {
        id: `tip:${tip.id}`,
        type: 'info',
        iconKey: 'stars',
        message: tr(tip.messageKey),
        /* One line, no "Learn more", no hover tooltip (Atif). It keeps the exact
           44px Figma strip every other banner uses and offers nothing to click
           or hover: sending the user to the docs is the opposite of the point,
           and the native tooltip only repeated text already on screen while
           covering the composer under it. Tips are written to be read at a
           glance: fifteen seconds on screen (VISIBLE_MS in useTips), and 60
           characters at most (see constants/tips.ts). */
        dismissible: true,
        hideTooltip: true,
      },
    ];
  }, [compactAdjustedNotifications, tip, tr]);

  /* The stack's dismiss handler is ChatContext's, which knows nothing about
     tips — route the tip's X to the hook instead of leaking a fake id into
     the notification store. */
  const handleStackDismiss = React.useCallback((id: string) => {
    if (id.startsWith('tip:')) dismissTip();
    else dismissNotification(id);
  }, [dismissTip, dismissNotification]);
  // True whenever a "Questions for you" pill is active anywhere (it portals into
  // the slot above the input) — drives the Tasks-panel auto-collapse.
  const questionActiveCount = React.useSyncExternalStore(questionPresenceBus.subscribe, questionPresenceBus.getSnapshot);
  const questionActive = questionActiveCount > 0;
  /* The panel's expand state, owned HERE rather than inside TasksBlock: an
     all-complete beat mid-run unmounts the panel (see tasksVisible), and
     component-local state would make that blink collapse an expanded task list
     and every open sub-step row. */
  const tasksPanelState = useTasksPanelState(!welcomeMode && questionActive);
  // What chatInputBus.submit needs, kept current every render (the bus
  // subscription below is made once).
  const submitStateRef = React.useRef<{ send: (text: string) => Promise<void>; canSend: boolean }>({ send: async () => {}, canSend: false });
  // The composer text for handlers that outlive a render (the bus above).
  const valueRef = React.useRef(value);
  valueRef.current = value;
  // The first-run starter last placed in the box: what to replace if another
  // card is clicked untouched, and which [placeholder] still needs filling.
  const starterRef = React.useRef<{ value: string; placeholder: string | null; warned: boolean } | null>(null);
  // What to select after a starter lands (a new object each time, so a second
  // card re-selects). Applied in the effect below, after the text is rendered.
  const [starterSelection, setStarterSelection] = React.useState<{ start: number; end: number } | null>(null);
  React.useEffect(() => {
    if (!starterSelection) return;
    const ta = textareaRef.current;
    if (!ta) return;
    ta.focus();
    try { ta.setSelectionRange(starterSelection.start, starterSelection.end); } catch { /* noop */ }
  }, [starterSelection]);
  /* Subscribe to chatInputBus so external surfaces (e.g. SkillsCatalog's
     "Use in chat" kebab) can drop trigger text straight into the composer.
     Appends with a leading space when the current value isn't empty so
     the user's in-flight draft isn't clobbered, and focuses the textarea
     so the caret lands where they expect. */
  React.useEffect(() => {
    return chatInputBus.subscribe((text, opts) => {
      // A one-action request (e.g. "Read my site") is sent straight away,
      // unless it can't go out cleanly on its own (canSubmitAlone): then it
      // waits in the box like any text.
      if (opts?.submit && submitStateRef.current.canSend) {
        void submitStateRef.current.send(text);
        return;
      }
      // A first-run starter card: into the box (never sent), with its first
      // [placeholder] selected so typing replaces it. See planStarterFill.
      if (opts?.starter) {
        const plan = planStarterFill(valueRef.current, starterRef.current?.value ?? null, text);
        starterRef.current = { value: plan.value, placeholder: plan.placeholder, warned: false };
        valueRef.current = plan.value;
        setValue(plan.value);
        // Selected by the effect below, once React has put the text in the box
        // (a frame callback can run before that commit and select nothing).
        setStarterSelection({ ...plan.selection });
        return;
      }
      setValue((prev) => {
        if (!prev) return text;
        return prev.endsWith(' ') ? prev + text : `${prev} ${text}`;
      });
      // Defer focus to the next tick so it runs after the controlled
      // textarea has rendered the new value.
      requestAnimationFrame(() => {
        const ta = textareaRef.current;
        if (!ta) return;
        ta.focus();
        const end = ta.value.length;
        try { ta.setSelectionRange(end, end); } catch { /* noop */ }
      });
    });
  }, []);
  // Which selected-element pill (by cssSelector) currently has its full
  // comment expanded below the pill strip — only one at a time, like an
  // accordion, so expanding a second pick's note doesn't stack several
  // detail blocks under a short scrollable row.
  const [expandedPillSelector, setExpandedPillSelector] = React.useState<string | null>(null);
  const noteCommitRef = React.useRef<(() => void) | null>(null);
  const [attachMenuOpen, setAttachMenuOpen] = React.useState(false);
  const [libraryOpen, setLibraryOpen] = React.useState(false);
  const [skillsOpen, setSkillsOpen] = React.useState(false);
  const [connectorsOpen, setConnectorsOpen] = React.useState(false);
  const openRightPanel = React.useCallback((id: RightPanelView) => {
    setActiveRightPanel(id);
    setRightPanelOpen(true);
    setRightPanelCollapsed(false);
  }, [setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed]);
  const onLibraryAttach = React.useCallback((m: SiteMediaItem) => {
    const mime = m.mimeType || guessMimeFromName(m.filename);
    /* PDFs render from previewUrl, so the URL is enough. Markdown is the
       exception: the composer previews it from `content`, which a hosted
       file has no reason to carry, so it is fetched and filled in after the
       pill is already on screen. */
    const showsPreview = mime.startsWith('image/') || mime.startsWith('video/') || mime === 'application/pdf';
    const isMd = /\.(md|markdown)$/i.test(m.filename || '') || mime === 'text/markdown';
    const attached = {
      id: `wp:${m.id}`,
      name: m.filename,
      type: mime,
      size: m.filesize,
      path: m.url,
      previewUrl: showsPreview ? m.url : undefined,
      wpMediaId: m.id,
      wpUrl: m.url,
    };
    attachExistingFile(attached);
    if (isMd && m.url) {
      /* Only the opening: the pill preview is 86px, and attachExistingFile
         de-dupes by id so re-attaching with the text just updates it. */
      fetch(m.url)
        /* An error page is served with a body like any other response, and
           unchecked it became the pill's preview text. */
        .then((r) => { if (!r.ok) throw new Error(String(r.status)); return r.text(); })
        .then((text) => attachExistingFile({ ...attached, content: text.slice(0, 2000) }))
        .catch(() => { /* the pill keeps its glyph */ });
    }
  }, [attachExistingFile]);
  /* The last resort, not the usual path. The picker runs the connect itself
     now (one flow, shared with the tab via useComposioConnect) and raises the
     tab's own cards in place, so this fires only for a row it could not
     finish: an already-live Composio connection, whose Disconnect lives over
     there. connectorFocusBus is the same channel the tab already listens on
     when it comes back from an OAuth popup. */
  const onConnectorPick = React.useCallback((row: ConnectorRow) => {
    connectorFocusBus.focus({ name: row.name, slug: row.slug });
    openRightPanel('connectors');
  }, [openRightPanel]);
  const onSkillAttach = React.useCallback((k: SkillListEntry) => {
    attachSkill(k.name, k.description);
  }, [attachSkill]);
  const onAttachMenuSelect = React.useCallback((action: AttachMenuAction) => {
    if (action === 'upload') { fileInputRef.current?.click(); return; }
    /* Opening one closes the rest of the stack, the slash menu and the
       annotations list included: they share the space above the composer,
       and two of them open at once walked the message box off screen. */
    /* closeSlash also empties the box, which is right for a half-typed
       `/command` but wiped an ordinary draft the moment a skill/file/connector
       was attached. Only clear when the box holds a slash command. */
    if (valueRef.current.startsWith('/')) closeSlash();
    else { setSlashSubmenu(null); setSlashIndex(0); }
    setGroupCollapsed(true);
    setLibraryOpen(action === 'library');
    setSkillsOpen(action === 'skills');
    setConnectorsOpen(action === 'connectors');
  /* Empty on purpose. Everything above is either a state setter, a ref or
     `closeSlash`, which is a useCallback with no deps of its own and so never
     changes identity. It cannot be listed here anyway: it is declared further
     down, and naming it in the array would read it before initialisation. The
     list said [openRightPanel], which this callback does not touch at all. */
  }, []);
  const [groupCollapsed, setGroupCollapsed] = React.useState(true);
  const selectionCount = selectedElements.length;
  React.useEffect(() => {
    if (selectionCount === 0) setGroupCollapsed(true);
  }, [selectionCount]);

  /* Opening the strip asks any open question to fold to its pill. Both
     live in the same stack above the composer, and two expanded panels
     pushed the message box most of the way down the panel. Only on the
     way OPEN, and only while a question is actually up. */
  React.useEffect(() => {
    if (!groupCollapsed && questionActive) questionPresenceBus.requestCollapse();
  }, [groupCollapsed, questionActive]);

  React.useEffect(() => {
    if (libraryOpen && questionActive) questionPresenceBus.requestCollapse();
  }, [libraryOpen, questionActive]);

  React.useEffect(() => {
    if (skillsOpen && questionActive) questionPresenceBus.requestCollapse();
  }, [skillsOpen, questionActive]);

  React.useEffect(() => {
    if (connectorsOpen && questionActive) questionPresenceBus.requestCollapse();
  }, [connectorsOpen, questionActive]);

  /* And the question opening by hand puts all of them away, which is the
     same rule read from the other end. Whichever of the two the user just
     asked for is the one that stays. */
  React.useEffect(() => questionPresenceBus.subscribeExpand(() => {
    setAttachMenuOpen(false);
    setLibraryOpen(false);
    setSkillsOpen(false);
    setConnectorsOpen(false);
    setGroupCollapsed(true);
  }), []);

  /* One panel open above the composer at a time. Tasks, the selected-elements
     strip and the three pickers (Skills / Library / Connectors) share the space
     above the box, and two of them open at once pushed the composer off screen.
     The one the user just opened stays; the OTHER ones fold away. Each effect
     runs only on its own panel's change, so they cannot fight: opening a picker
     collapses Tasks and the strip (A), opening Tasks closes the pickers and the
     strip (B), opening the strip closes Tasks and the pickers (C). */
  const anyPickerOpen = libraryOpen || skillsOpen || connectorsOpen;
  const setTasksOpen = tasksPanelState.setOpen;
  React.useEffect(() => {
    if (anyPickerOpen) { setTasksOpen(false); setGroupCollapsed(true); }
  }, [anyPickerOpen, setTasksOpen]);
  React.useEffect(() => {
    if (tasksPanelState.open) {
      setLibraryOpen(false);
      setSkillsOpen(false);
      setConnectorsOpen(false);
      setGroupCollapsed(true);
    }
  }, [tasksPanelState.open]);
  React.useEffect(() => {
    if (!groupCollapsed) {
      setTasksOpen(false);
      setLibraryOpen(false);
      setSkillsOpen(false);
      setConnectorsOpen(false);
    }
  }, [groupCollapsed, setTasksOpen]);

  /* And opening the annotations list puts the pickers away, the mirror of
     the rule above. */
  React.useEffect(() => {
    if (groupCollapsed) return;
    setLibraryOpen(false);
    setSkillsOpen(false);
    setConnectorsOpen(false);
  }, [groupCollapsed]);

  /* A marker clicked in the preview opens the list on that annotation, with
     its note row open for editing (empty if it has no note yet). */
  React.useEffect(() => {
    if (!activatedPick) return;
    setGroupCollapsed(false);
    setExpandedPillSelector(activatedPick.key);
  }, [activatedPick]);
  /* THE ATTACHED ELEMENTS ARE ALWAYS ALL SHOWN.

     Three shapes were tried before this one and each hid something. A
     horizontal scroller put five near-identical selectors off the right edge
     under a fade, so you could not tell how many there were without dragging.
     A pager showed one at a time, which fixed the counting and made the
     reading worse. A View all / Show less pair kept two on a row and put the
     rest behind a click — a control whose only job was to undo a limit nothing
     was asking for.

     They wrap. Five picks is five chips over two or three rows, and the
     composer grows by exactly the height it needs. The cap that mattered is
     SELECTION_LIMIT, upstream, which is what stops this becoming a wall. */
  const [isModelOpen, setIsModelOpen] = React.useState(false);
  const [isRecording, setIsRecording] = React.useState(false);
  const [recordingTime, setRecordingTime] = React.useState(0);
  const [analyserNode, setAnalyserNode] = React.useState<AnalyserNode | null>(null);
  const [uploadingFiles, setUploadingFiles] = React.useState<{ name: string; type: string; size: number }[]>([]);
  // Drag-and-drop attach (GPT/Claude-style). `isDragActive` drives the
  // overlay; the depth counter cancels out the dragenter/dragleave events
  // that fire as the cursor crosses child elements, so the overlay doesn't
  // flicker while dragging over the textarea, attachment strip, or buttons.
  const [isDragActive, setIsDragActive] = React.useState(false);
  // What is being dragged over the chat — decides the drop overlay's label.
  const [dragKind, setDragKind] = React.useState<'files' | 'chat'>('files');
  const dragDepthRef = React.useRef(0);
  const textareaRef = React.useRef<HTMLTextAreaElement>(null);
  const fileInputRef = React.useRef<HTMLInputElement>(null);
  /* Upload failures go through the single-slot notification stream — the
     newest banner replaces whatever is showing — instead of the old
     sibling strip, which stacked UNDER a live banner (e.g. session-idle +
     upload-failed both visible, kanban #528). "add new" reopens the
     picker like the old strip's link did. */
  const pushUploadError = React.useCallback((message: string) => {
    pushNotification({
      id: 'upload-error',
      type: 'error',
      message,
      actionLabel: translate('composer.upload.addNew'),
      onAction: () => {
        dismissNotification('upload-error');
        fileInputRef.current?.click();
      },
      dismissible: true,
    });
  }, [pushNotification, dismissNotification]);

  /* The bridge inside the preview iframe enforces the 5-element cap (it owns
     the click handler); this just surfaces WHY a 6th click did nothing, since
     silence there reads as a bug, not a limit. `selectionLimitHitAt` is a
     timestamp rather than a boolean so a second refusal while the first
     toast is still showing still re-fires this (a boolean flipping true
     twice in a row is not a change React would re-render on). */
  const lastSelectionLimitToastRef = React.useRef<number | null>(null);
  React.useEffect(() => {
    if (!selectionLimitHitAt || selectionLimitHitAt === lastSelectionLimitToastRef.current) return;
    lastSelectionLimitToastRef.current = selectionLimitHitAt;
    pushNotification({
      id: 'selection-limit',
      type: 'info',
      message: translate('composer.selectionLimit', { count: SELECTION_LIMIT }),
      dismissible: true,
    });
  }, [selectionLimitHitAt, pushNotification]);

  /* Root of the composer region — used to geometrically scope the
     "keep prompt focused" document listener to the empty canvas below
     the prompt box (issue #128). */
  const rootElRef = React.useRef<HTMLDivElement>(null);
  const typingPlaceholder = useTypingPlaceholder(welcomeMode && !value && !isRecording);

  /* See effect below — tracks whether the auto-focus has already
     fired so we never steal focus on a transient WS reconnect. */
  const didInitialFocusRef = React.useRef<boolean>(false);

  // Caps must stay in sync with the backend (multer in upload.js):
  //   MAX_FILE_SIZE = 200 MB per file
  //   MAX_ATTACHMENTS = 30 files per message
  const MAX_FILE_SIZE = 200 * 1024 * 1024;
  const MAX_ATTACHMENTS = 30;
  // Workspace files already uploaded (any past message/session) get reused
  // instead of re-uploaded — same fast path MediaGalleryPanel's "Use in
  // chat" already uses for wp:/ws: assets (kanban #921 follow-up). Keyed by
  // name+size, same fingerprint as the in-message duplicate check below.
  const { files: workspaceTree } = useWorkspaceFiles();
  const workspaceIndex = React.useMemo(() => {
    const idx = new Map<string, WorkspaceFileNode>();
    const walk = (nodes: WorkspaceFileNode[]) => {
      for (const n of nodes) {
        if (n.type === 'file' && typeof n.size === 'number') idx.set(`${n.name}:${n.size}`, n);
        if (n.children) walk(n.children);
      }
    };
    walk(workspaceTree);
    return idx;
  }, [workspaceTree]);

  // .zip files wait here until the user has seen what is inside them and
  // pressed Extract (ZipContentsDialog). null = no review open.
  const [zipReview, setZipReview] = React.useState<ZipReviewItem[] | null>(null);

  const addFilesNow = React.useCallback(async (files: File[]) => {
    const currentCount = attachedFiles.length + uploadingFiles.length;
    const remaining = Math.max(0, MAX_ATTACHMENTS - currentCount);

    // Duplicate check: same name + size as something already attached,
    // still uploading, or repeated within THIS same pick/drop (e.g. the OS
    // file dialog letting the same file be selected twice). Name+size is a
    // cheap, good-enough fingerprint — content hashing would need reading
    // every file up front just to reject a handful of dupes.
    const existingKeys = new Set([
      ...attachedFiles.map((f) => `${f.name}:${f.size}`),
      ...uploadingFiles.map((f) => `${f.name}:${f.size}`),
    ]);
    const seenInThisPick = new Set<string>();
    const duplicates: string[] = [];
    const deduped: File[] = [];
    for (const f of files) {
      const key = `${f.name}:${f.size}`;
      if (existingKeys.has(key) || seenInThisPick.has(key)) {
        duplicates.push(f.name);
        continue;
      }
      seenInThisPick.add(key);
      deduped.push(f);
    }

    const unsupported: string[] = [];
    const codeFiles: string[] = [];
    const tooLarge: string[] = [];
    const underCap: File[] = [];
    for (const f of deduped) {
      if (!isAllowedFile(f)) {
        unsupported.push(f.name);
      } else if (isCodeFile(f.name)) {
        // Code/source files (.php, .js, .py, …) aren't a Files-panel media
        // type — they'd upload but never show in any tab. Reject them up front
        // with a clear "not allowed" notice instead of accepting them silently.
        codeFiles.push(f.name);
      } else if (f.size > MAX_FILE_SIZE) {
        tooLarge.push(f.name);
      } else {
        underCap.push(f);
      }
    }

    // Show skeleton placeholders immediately for every eligible file, BEFORE
    // the media-exists / workspace lookups run — otherwise the composer shows
    // nothing for the duration of the checkMediaExists() round-trip and the
    // skeletons only appear once the real upload starts. The render layer caps
    // these to the visible budget, and files that turn out to already exist in
    // Media/workspace get swapped for real cards as attachExistingFile() runs.
    setUploadingFiles(underCap.map((f) => ({ name: f.name, type: f.type, size: f.size })));

    // Reject files that already exist in the WP Media Library — a re-upload
    // of an already-present file is skipped with an "already exists" notice
    // (the rest of the pick still proceeds). Server-side check because the
    // client only caches the 100 most-recent media items. Fails open, so a
    // transient error never blocks a legitimate upload.
    // Files already in the WP Media Library. Previously these were skipped
    // outright; now — when the server returns a hosted URL — we ATTACH the
    // existing copy (same "already-hosted" fast path as workspace files) so it
    // shows in the composer with no re-upload, AND still surface a notice.
    // A match WITHOUT a URL (older plugin build) falls back to skip-with-notice.
    const fromMedia: Array<{ file: File; match: MediaMatch }> = [];
    const mediaSkipped: string[] = [];
    let notInMedia = underCap;
    if (underCap.length > 0) {
      const existing = await checkMediaExists(underCap.map((f) => f.name));
      if (existing.size > 0) {
        notInMedia = underCap.filter((f) => {
          const match = existing.get(f.name);
          if (match && match.url) { fromMedia.push({ file: f, match }); return false; }
          if (match) { mediaSkipped.push(f.name); return false; }
          return true;
        });
      }
    }

    // Second media pass: the server check above matches by EXACT filename, so it
    // misses a file WordPress already holds under a renamed copy (a prior
    // "photo.jpg" now stored as "photo-1.jpg" because its content hash wasn't on
    // record — the exact case Atif hit: re-dropping the same file spawned a
    // renamed duplicate). Match the leftovers against the recently-loaded Media
    // Library cache by a rename-stable key (mediaDedupeKey) + exact byte size,
    // and attach the existing copy instead of re-uploading. Size-gated so two
    // genuinely-different files that share a base name are never merged; when the
    // stored size is unknown (0) we fall back to an exact-filename match only.
    if (notInMedia.length > 0) {
      // Warm the cache on-demand when it's cold (Files panel never opened / the
      // boot preload didn't resolve) so the dedupe actually runs on the first
      // drop instead of silently no-opping and letting WP mint a "-1" copy.
      let mediaCache = peekSiteMedia();
      if (mediaCache.length === 0) {
        try { mediaCache = await ensureSiteMediaLoaded(); } catch { mediaCache = []; }
      }
      if (mediaCache.length > 0) {
        const stillNotInMedia: File[] = [];
        for (const f of notInMedia) {
          const key = mediaDedupeKey(f.name);
          const hit = mediaCache.find((m) => {
            if (!m.url) return false;
            if (m.filesize > 0 && f.size > 0) {
              return m.filesize === f.size && mediaDedupeKey(m.filename) === key;
            }
            return m.filename === f.name;
          });
          if (hit) {
            fromMedia.push({ file: f, match: { id: hit.id, url: hit.url, mime: hit.mimeType, size: hit.filesize } });
          } else {
            stillNotInMedia.push(f);
          }
        }
        notInMedia = stillNotInMedia;
      }
    }

    // Split off files that already exist in the workspace — those attach
    // directly from their existing hosted copy (no re-upload) via the same
    // "already-hosted" fast path Files-panel "Use in chat" uses.
    const fromWorkspace: Array<{ file: File; node: WorkspaceFileNode }> = [];
    let toUpload: File[] = [];
    for (const f of notInMedia) {
      const node = workspaceIndex.get(`${f.name}:${f.size}`);
      if (node) fromWorkspace.push({ file: f, node });
      else toUpload.push(f);
    }

    // Fonts live in the WP Fonts Library (wp_font_family / wp_font_face), NOT
    // the Media Library — so none of the media checks above catch a re-uploaded
    // font, and it would upload a duplicate silently. Match font picks against
    // the Fonts Library cache (rename-stable key + byte size, exact-name
    // fallback) and attach the existing hosted copy, exactly like the Media /
    // workspace fast paths, so the "attached the existing copy" notice fires for
    // fonts too.
    const fromFonts: Array<{ file: File; font: SiteFont }> = [];
    if (toUpload.some((f) => MEDIA_PREDICATES.fonts(f))) {
      let fontCache = peekSiteFonts();
      if (fontCache.length === 0) {
        try { fontCache = await ensureSiteFontsLoaded(); } catch { fontCache = []; }
      }
      if (fontCache.length > 0) {
        const stillToUpload: File[] = [];
        for (const f of toUpload) {
          if (!MEDIA_PREDICATES.fonts(f)) { stillToUpload.push(f); continue; }
          const key = mediaDedupeKey(f.name);
          const hit = fontCache.find((fc) => {
            if (!fc.url) return false;
            if (fc.size > 0 && f.size > 0) {
              return fc.size === f.size && mediaDedupeKey(fc.filename) === key;
            }
            return fc.filename === f.name;
          });
          if (hit) fromFonts.push({ file: f, font: hit });
          else stillToUpload.push(f);
        }
        toUpload = stillToUpload;
      }
    }

    // Fill the remaining attachment budget in priority order: existing Media
    // Library copies, then existing workspace copies, then fresh uploads.
    const acceptedFromMedia = fromMedia.slice(0, remaining);
    const remAfterMedia = Math.max(0, remaining - acceptedFromMedia.length);
    const acceptedFromWorkspace = fromWorkspace.slice(0, remAfterMedia);
    const remAfterWorkspace = Math.max(0, remAfterMedia - acceptedFromWorkspace.length);
    const acceptedFromFonts = fromFonts.slice(0, remAfterWorkspace);
    const remAfterFonts = Math.max(0, remAfterWorkspace - acceptedFromFonts.length);
    const acceptedToUpload = toUpload.slice(0, remAfterFonts);
    const overCount = (fromMedia.length - acceptedFromMedia.length)
      + (fromWorkspace.length - acceptedFromWorkspace.length)
      + (fromFonts.length - acceptedFromFonts.length)
      + (toUpload.length - acceptedToUpload.length);

    // Attach the accepted Media Library copies from their hosted URL.
    for (const { file, match } of acceptedFromMedia) {
      const mime = match.mime || guessMimeFromName(file.name);
      const isImage = mime.startsWith('image/');
      const isVideo = mime.startsWith('video/');
      const isPdf = mime === 'application/pdf';
      attachExistingFile({
        id: `wp:${match.id}`,
        name: file.name,
        type: mime,
        size: match.size || file.size,
        path: match.url,
        previewUrl: (isImage || isVideo || isPdf) ? match.url : undefined,
        // Carry the attachment ID so the agent can place THIS existing media
        // item ("use it as the header") instead of re-uploading it.
        ...(match.id ? { wpMediaId: match.id, wpUrl: match.url } : {}),
      });
    }

    for (const { node } of acceptedFromWorkspace) {
      const mime = node.mimeType || guessMimeFromName(node.name);
      const url = getArtifactServeUrl(node.path);
      const isImage = mime.startsWith('image/');
      const isVideo = mime.startsWith('video/');
      const isPdf = mime === 'application/pdf';
      attachExistingFile({
        id: `ws:${node.path}`,
        name: node.name,
        type: mime,
        size: node.size ?? 0,
        path: node.path,
        previewUrl: (isImage || isVideo || isPdf) ? url : undefined,
      });
    }

    // Attach the accepted Fonts Library copies from their hosted URL. Fonts have
    // no meaningful thumbnail (the strip renders an "Aa" glyph), so no previewUrl.
    for (const { file, font } of acceptedFromFonts) {
      const mime = file.type || guessMimeFromName(file.name);
      attachExistingFile({
        id: `wpfont:${font.id}`,
        name: file.name,
        type: mime,
        size: font.size || file.size,
        path: font.url,
      });
    }

    // RED (error) banner — genuine rejections ONLY: the same file attached
    // twice in the composer, plus unsupported / code / oversized files and the
    // per-message attachment cap. Nothing got attached for these.
    const errors: string[] = [];
    // BLACK (info) banner — purely informational "already exists, attached the
    // existing copy" notices (Media Library / workspace). These are NOT errors
    // (the file IS attached / was already present), so they must not paint red.
    const infoNotes: string[] = [];
    if (duplicates.length > 0) {
      errors.push(translate('composer.upload.alreadyAttached', { names: duplicates.join(', ') }));
    }
    if (acceptedFromMedia.length > 0) {
      const names = acceptedFromMedia.map((m) => m.file.name).join(', ');
      infoNotes.push(translate('composer.upload.existingMediaAttached', { names }));
    }
    if (mediaSkipped.length > 0) {
      infoNotes.push(translate('composer.upload.existingMediaSkipped', { names: mediaSkipped.join(', ') }));
    }
    // A file the user re-picked that's ALREADY in their workspace (e.g. it was
    // pulled out of a zip they uploaded earlier) is reused from that existing
    // copy rather than re-uploaded — so no duplicate is created. Previously this
    // happened silently; surface it so the user knows the file already exists
    // instead of wondering why "nothing happened" (kanban: "show notification
    // that this file already occurs in the zip").
    if (acceptedFromWorkspace.length > 0) {
      const names = acceptedFromWorkspace.map((w) => w.file.name).join(', ');
      infoNotes.push(translate('composer.upload.existingFileAttached', { names }));
    }
    if (acceptedFromFonts.length > 0) {
      const names = acceptedFromFonts.map((m) => m.file.name).join(', ');
      infoNotes.push(translate('composer.upload.existingFontAttached', { names }));
    }
    if (unsupported.length > 0) {
      errors.push(translate('composer.upload.unsupportedType', { names: unsupported.join(', ') }));
    }
    if (codeFiles.length > 0) {
      errors.push(translate('composer.upload.codeNotAllowed', { count: codeFiles.length, names: codeFiles.join(', ') }));
    }
    if (tooLarge.length > 0) {
      errors.push(translate('composer.upload.tooLarge', { count: tooLarge.length }));
    }
    if (overCount > 0) {
      errors.push(translate('composer.upload.overLimit', { max: MAX_ATTACHMENTS, skipped: overCount }));
    }
    // Info first, then error — a genuine rejection (red) outranks an
    // informational "already exists" (black) for the single banner slot.
    if (infoNotes.length > 0) {
      pushNotification({
        id: 'already-exists',
        type: 'info',
        icon: 'file',
        message: infoNotes.join('. '),
        dismissible: true,
        autoDismissMs: 5000,
      });
    }
    if (errors.length > 0) {
      pushUploadError(errors.join('. '));
    }

    if (acceptedToUpload.length > 0) {
      // Narrow the optimistic skeletons (set above) down to the files that are
      // actually being uploaded — the rest attached instantly from Media/workspace.
      setUploadingFiles(acceptedToUpload.map(f => ({ name: f.name, type: f.type, size: f.size })));
      try {
        await addAttachedFiles(acceptedToUpload);
      } catch (err) {
        // Surface the real reason (which files failed and why) — the old
        // generic copy hid rate-limit rejections behind "file may be too
        // large" and sent QA down the wrong path (#524). Pushed through the
        // single-slot stream so it replaces any live banner (#528).
        pushUploadError(
          err instanceof Error && err.message
            ? err.message
            : translate('composer.upload.failed'),
        );
      } finally {
        setUploadingFiles([]);
      }
    } else {
      // Nothing to upload (all files were duplicates or already existed in
      // Media/workspace) — clear the optimistic skeletons we set above.
      setUploadingFiles([]);
    }
  }, [addAttachedFiles, attachExistingFile, attachedFiles.length, uploadingFiles.length, pushUploadError, workspaceIndex]);

  /* Zips are listed first (read in the browser, nothing uploaded yet); every
     other file goes straight through. */
  const validateAndAddFiles = React.useCallback(async (files: File[]) => {
    const zips = files.filter((f) => isZipUpload(f));
    const others = files.filter((f) => !isZipUpload(f));
    if (others.length > 0) void addFilesNow(others);
    if (zips.length === 0) return;
    const items = await Promise.all(zips.map(async (file) => ({ file, preview: await inspectZip(file) })));
    setZipReview((prev) => [...(prev ?? []), ...items]);
  }, [addFilesNow]);

  // Non-image files (video/audio/font/doc/zip/...) now get the SAME
  // treatment as images: shown as their own inline card up to a 4-file
  // cap, 5th+ collapsing into the combined "See more" overflow tile
  // alongside any overflow images. Supersedes kanban #880's original
  // "non-images always hidden" behavior per explicit follow-up request.
  // Fonts are matched by extension too, not just MIME — browsers often report
  // a .ttf/.otf upload with an empty or generic MIME (see utils/fileType).
  const MEDIA_PREDICATES = {
    images: (f: { type?: string }) => f.type?.startsWith('image/') ?? false,
    videos: (f: { type?: string }) => f.type?.startsWith('video/') ?? false,
    audio: (f: { type?: string }) => f.type?.startsWith('audio/') ?? false,
    fonts: (f: { name?: string; type?: string }) => isFontFile(f.name, f.type),
  } as const;

  const imageAttachments = React.useMemo(() => attachedFiles.filter((f) => MEDIA_PREDICATES.images(f)), [attachedFiles]);
  const videoAttachments = React.useMemo(() => attachedFiles.filter((f) => MEDIA_PREDICATES.videos(f)), [attachedFiles]);
  const audioAttachments = React.useMemo(() => attachedFiles.filter((f) => MEDIA_PREDICATES.audio(f)), [attachedFiles]);
  const fontAttachments = React.useMemo(() => attachedFiles.filter((f) => MEDIA_PREDICATES.fonts(f)), [attachedFiles]);
  const otherAttachments = React.useMemo(
    () => attachedFiles.filter((f) => !MEDIA_PREDICATES.images(f) && !MEDIA_PREDICATES.videos(f)
      && !MEDIA_PREDICATES.audio(f) && !MEDIA_PREDICATES.fonts(f)),
    [attachedFiles],
  );
  // Every non-image file in ONE combined, order-preserving list — shares a
  // single 4-slot cap across video/audio/font/other rather than 4 slots
  // PER type (which would let the strip balloon to 16 pills before anything
  // overflowed).
  const nonImageAttachments = React.useMemo(
    () => attachedFiles.filter((f) => !MEDIA_PREDICATES.images(f)),
    [attachedFiles],
  );

  const uploadingImageFiles = React.useMemo(() => uploadingFiles.filter((f) => MEDIA_PREDICATES.images(f)), [uploadingFiles]);
  const uploadingNonImageFiles = React.useMemo(() => uploadingFiles.filter((f) => !MEDIA_PREDICATES.images(f)), [uploadingFiles]);

  // ── Single-line responsive attachment strip ─────────────────────────
  // The strip must never wrap to a second row on ANY screen size. We
  // measure the strip's content width and fit as many 86px tiles as the
  // row can hold; every attachment past that — image, video, zip, doc,
  // audio, font, ANY type — folds into ONE combined "+N See more" tile at
  // the end of the row. Replaces the old fixed per-type 4-slot caps, which
  // let the strip grow up to 9 tiles wide and wrap on narrow viewports.
  const TILE_PX = 86; // fixed tile footprint (w-[86px])
  const GAP_PX = 8;   // gap-2 between tiles
  const [stripWidth, setStripWidth] = React.useState(0);
  const stripResizeObs = React.useRef<ResizeObserver | null>(null);
  const attachStripRef = React.useCallback((node: HTMLDivElement | null) => {
    stripResizeObs.current?.disconnect();
    if (!node) return;
    const ro = new ResizeObserver((entries) => {
      const w = entries[0]?.contentRect.width ?? node.clientWidth;
      setStripWidth(w);
    });
    ro.observe(node);
    stripResizeObs.current = ro;
    // Seed with the current width so the first paint is already correct.
    setStripWidth(node.clientWidth);
  }, []);

  const totalImageCount = imageAttachments.length + uploadingImageFiles.length;
  const totalNonImageCount = nonImageAttachments.length + uploadingNonImageFiles.length;
  const totalTiles = totalImageCount + totalNonImageCount;

  // How many whole 86px tiles fit on one measured row. Before the first
  // measurement (stripWidth 0), fall back to the old 8-tile budget so the
  // very first paint isn't over-collapsed.
  const tilesThatFit = stripWidth > 0
    ? Math.max(1, Math.floor((stripWidth + GAP_PX) / (TILE_PX + GAP_PX)))
    : MAX_INLINE_IMAGE_THUMBNAILS * 2;

  // If everything fits, show it all; otherwise reserve the last slot for the
  // combined "+N See more" tile and collapse the remainder into it.
  const fitsInline = totalTiles <= tilesThatFit;
  const visibleBudget = fitsInline ? totalTiles : Math.max(1, tilesThatFit - 1);
  const combinedHiddenCount = fitsInline ? 0 : totalTiles - visibleBudget;

  // Fill the row images-first, then non-images (video/audio/font/zip/doc/…),
  // real cards before in-flight upload skeletons within each group.
  const imageBudget = Math.min(totalImageCount, visibleBudget);
  const visibleRealImageCount = Math.min(imageAttachments.length, imageBudget);
  const visibleImageAttachments = imageAttachments.slice(0, visibleRealImageCount);
  const visibleUploadingImages = uploadingImageFiles.slice(0, Math.max(0, imageBudget - visibleRealImageCount));

  const nonImageBudget = Math.max(0, visibleBudget - imageBudget);
  const visibleRealNonImageCount = Math.min(nonImageAttachments.length, nonImageBudget);
  const visibleNonImageAttachments = nonImageAttachments.slice(0, visibleRealNonImageCount);
  const visibleUploadingNonImages = uploadingNonImageFiles.slice(0, Math.max(0, nonImageBudget - visibleRealNonImageCount));

  // Files the "See more" gallery actually lists: overflow images (5th+)
  // plus overflow non-images (5th+) — real only, in-flight uploads aren't
  // in attachedFiles yet. The ones already shown inline aren't repeated
  // here.
  const galleryFiles = React.useMemo(
    () => [
      ...imageAttachments.slice(visibleRealImageCount),
      ...nonImageAttachments.slice(visibleRealNonImageCount),
    ],
    [imageAttachments, visibleRealImageCount, nonImageAttachments, visibleRealNonImageCount],
  );

  // Single combined gallery — images, videos, audio, fonts and other files
  // all live in one "See more" popup now (#880), not one per media type.
  const [galleryOpen, setGalleryOpen] = React.useState(false);
  // Which attachment is open in the full-view lightbox — images and videos
  // both get one (video plays inline with controls); audio/font don't have
  // a visual preview to zoom into, so the gallery's remove action is enough
  // for those. null = lightbox closed.
  // 'files' steps through EVERY attachment — used when opening a non-image
  // card (pdf/audio/zip/doc…); the lightbox shows a "Preview not available,
  // ready to use" card for anything it can't render inline.
  const [lightboxTarget, setLightboxTarget] = React.useState<{ kind: 'images' | 'videos' | 'files'; index: number } | null>(null);
  const lightboxFiles = lightboxTarget?.kind === 'videos' ? videoAttachments
    : lightboxTarget?.kind === 'files' ? attachedFiles
    : imageAttachments;
  // Collapse the gallery back to the plain inline view once there's nothing
  // left for it to show (removing files, or the whole attachment set being
  // cleared, can do this) — don't leave an empty/stale popup open.
  React.useEffect(() => {
    if (galleryOpen && galleryFiles.length === 0) setGalleryOpen(false);
  }, [galleryOpen, galleryFiles.length]);
  // Close the lightbox if its file was removed (or all cleared) out from
  // under it — don't let a stale index point past the array end.
  React.useEffect(() => {
    if (lightboxTarget && lightboxTarget.index >= lightboxFiles.length) {
      setLightboxTarget(lightboxFiles.length > 0 ? { ...lightboxTarget, index: lightboxFiles.length - 1 } : null);
    }
  }, [lightboxTarget, lightboxFiles.length]);

  // Audio/recognition refs (not state — don't need re-renders)
  const streamRef = React.useRef<MediaStream | null>(null);
  const audioCtxRef = React.useRef<AudioContext | null>(null);
  // CC13: typed as MinimalSpeechRecognition instead of `any`.
  const recognitionRef = React.useRef<MinimalSpeechRecognition | null>(null);
  const transcriptRef = React.useRef<string>('');

  // Per-conversation busy: only treat the input as "busy" if THIS view's
  // conversation is the one actually being processed. Otherwise the user
  // sees a Stop button that, if clicked, would abort an unrelated convo.
  // - welcome/home tab: never busy (always a fresh chat).
  // - viewing convo X while convo Y is processing: not busy.
  // - viewing the processing convo or no specific convo: busy when streaming/processing.
  const isOwnedProcessing = isRunOwnedByView(processingConversationId, currentConversation?.id);
  const isBusy = welcomeMode ? false : ((isStreaming || isProcessing) && isOwnedProcessing);
  const isDisconnected = connectionStatus !== 'connected';
  // Block sending while any attachment is still uploading — the message would
  // otherwise go out without the in-flight files. The send button is disabled
  // for the duration and re-enables the moment every upload settles.
  const isUploading = uploadingFiles.length > 0;
  submitStateRef.current = {
    send: sendMessage,
    canSend: canSubmitAlone({
      busy: isBusy || isProcessing || isStreaming,
      disconnected: isDisconnected,
      uploading: isUploading,
      trayItems: attachedFiles.length + referencedConversations.length,
    }),
  };

  /* Partner to the textarea's `autoFocus` attribute: when WP
   * Command Center opens while the WebSocket is still connecting,
   * the textarea mounts in the `disabled` state and `autoFocus` is
   * a no-op. This effect fires once on the disabled→enabled
   * transition so the user can start typing the moment the chat is
   * actually ready, without a manual click. `didInitialFocusRef`
   * guards against re-stealing focus on subsequent reconnects
   * (e.g. user is editing the prompt when a transient WS drop and
   * reconnect fires; we don't want to yank their caret back to the
   * end). */
  React.useEffect(() => {
    if (didInitialFocusRef.current) return;
    if (isDisconnected) return;
    const ta = textareaRef.current;
    if (!ta) return;
    ta.focus();
    didInitialFocusRef.current = true;
  }, [isDisconnected]);

  // Timer for recording duration
  React.useEffect(() => {
    if (!isRecording) return;
    setRecordingTime(0);
    const interval = setInterval(() => setRecordingTime((t) => t + 1), 1000);
    return () => clearInterval(interval);
  }, [isRecording]);

  /** Clean up all audio/recognition resources */
  const cleanup = React.useCallback(() => {
    try { recognitionRef.current?.stop(); } catch (_) {}
    streamRef.current?.getTracks().forEach((t) => t.stop());
    try { audioCtxRef.current?.close(); } catch (_) {}
    recognitionRef.current = null;
    streamRef.current = null;
    audioCtxRef.current = null;
    transcriptRef.current = '';
    setAnalyserNode(null);
  }, []);

  /** Start recording: mic access + waveform analyser + speech recognition */
  const startRecording = React.useCallback(async () => {
    try {
      // 1. Get microphone stream
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      // CC3: the component may have unmounted while the getUserMedia permission
      // prompt was open. If so, don't store the stream or touch state — just
      // stop the freshly-acquired tracks so the mic is released, then bail.
      if (!isMountedRef.current) {
        stream.getTracks().forEach((t) => t.stop());
        return;
      }
      streamRef.current = stream;

      // 2. Set up AudioContext + AnalyserNode for waveform
      const audioCtx = new AudioContext();
      // Chrome may suspend AudioContext if user-gesture context expired during getUserMedia await
      if (audioCtx.state === 'suspended') {
        await audioCtx.resume();
      }
      // CC3: re-check after the resume() await — if we unmounted in between,
      // tear down the stream + context instead of wiring up dead nodes/state.
      if (!isMountedRef.current) {
        stream.getTracks().forEach((t) => t.stop());
        try { audioCtx.close(); } catch (_) {}
        streamRef.current = null;
        return;
      }
      const source = audioCtx.createMediaStreamSource(stream);
      const analyser = audioCtx.createAnalyser();
      analyser.fftSize = 512;
      source.connect(analyser);
      audioCtxRef.current = audioCtx;
      setAnalyserNode(analyser);

      // 3. Start SpeechRecognition for transcription
      // CC13: the constructor is still reached via a cast (the API is
      // vendor-prefixed and not in the DOM lib types), but the instance + its
      // events are typed via MinimalSpeechRecognition rather than `any`.
      const SR = (window as unknown as {
        SpeechRecognition?: new () => MinimalSpeechRecognition;
        webkitSpeechRecognition?: new () => MinimalSpeechRecognition;
      }).SpeechRecognition
        || (window as unknown as { webkitSpeechRecognition?: new () => MinimalSpeechRecognition }).webkitSpeechRecognition;
      if (SR) {
        const recognition: MinimalSpeechRecognition = new SR();
        recognition.continuous = true;
        recognition.interimResults = true;
        recognition.lang = 'en-US';

        let finalTranscript = '';
        recognition.onresult = (event: SpeechRecognitionResultEventLike) => {
          let interim = '';
          for (let i = event.resultIndex; i < event.results.length; i++) {
            if (event.results[i].isFinal) {
              finalTranscript += event.results[i][0].transcript + ' ';
            } else {
              interim += event.results[i][0].transcript;
            }
          }
          transcriptRef.current = (finalTranscript + interim).trim();
        };

        recognition.onerror = (event: { error: string }) => {
          console.warn('SpeechRecognition error:', event.error);
        };

        recognition.start();
        recognitionRef.current = recognition;
      } else {
        console.warn('SpeechRecognition API not available in this browser');
      }

      setIsRecording(true);
    } catch (err) {
      console.error('Microphone access denied:', err);
      cleanup();
    }
  }, [cleanup]);

  /** Cancel: discard everything */
  const cancelRecording = React.useCallback(() => {
    cleanup();
    setIsRecording(false);
  }, [cleanup]);

  /** Confirm: place transcribed text into the textarea */
  const confirmRecording = React.useCallback(() => {
    const text = transcriptRef.current.trim();
    cleanup();
    setIsRecording(false);
    if (text) {
      setValue(text);
      setTimeout(() => {
        const el = textareaRef.current;
        if (el) {
          el.focus();
          el.setSelectionRange(text.length, text.length);
        }
      }, 50);
    }
  }, [cleanup]);

  // CC3: track mount state so the async startRecording guard can bail out (and
  // release any just-acquired hardware) if the component unmounted mid-await.
  const isMountedRef = React.useRef(true);

  // Cleanup on unmount
  React.useEffect(() => {
    isMountedRef.current = true;
    return () => {
      isMountedRef.current = false;
      cleanup();
    };
  }, [cleanup]);

  // Auto-resize textarea
  React.useEffect(() => {
    const el = textareaRef.current;
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 200) + 'px';
  }, [value]);

  /* ── `/` command palette ──────────────────────────────────────────────
     Opens when the composer starts with a slash, exactly like Claude Code.
     Everything it lists is a capability that already exists (see
     constants/slashCommands.ts); the palette is a faster route to shipped
     features, never a menu of intentions. */
  const [slashIndex, setSlashIndex] = React.useState(0);
  const [slashSubmenu, setSlashSubmenu] = React.useState<null | 'resume' | 'model'>(null);

  const slashActive = value.startsWith('/');
  const slashQuery = slashActive ? value.slice(1) : '';

  // Leaving slash-mode (cleared, or the text no longer starts with `/`) must
  // drop any open submenu too, or reopening shows a stale second level.
  React.useEffect(() => {
    if (!slashActive && slashSubmenu) setSlashSubmenu(null);
  }, [slashActive, slashSubmenu]);

  const slashRows = React.useMemo<SlashRow[]>(() => {
    if (!slashActive) return [];
    if (slashSubmenu === 'resume') {
      // Most-recent first; the composer is not a conversation manager, so this
      // is a shortlist, not the full history (that's the Conversations panel).
      return [...conversations]
        .sort((a, b) => b.updatedAt - a.updatedAt)
        .slice(0, 8)
        .map((c) => ({
          key: c.id,
          label: c.title?.trim() || tr('composer.slash.untitledConversation'),
          description: c.lastMessage?.trim().slice(0, 60) || undefined,
        }));
    }
    if (slashSubmenu === 'model') {
      if (!modelReady) return [];
      return modelOptions(model, providerChoices).map((m) => ({
        key: m.value,
        label: m.label,
        description: !providerModelUnavailable && model === m.value ? tr('composer.slash.currentModel', { desc: m.desc }) : m.desc,
      }));
    }
    return filterSlashCommands(slashQuery, { isRunning: isBusy }).map(toRow);
  }, [slashActive, slashSubmenu, slashQuery, conversations, model, providerChoices, providerModelUnavailable, modelReady, isBusy, tr]);

  /* Open only while the palette has something to offer. `slashActive` alone is
     just "the text starts with `/`", which in a WordPress product is most of
     the paths a user will ever type — `/checkout page is 404ing`,
     `/wp-content/uploads/hero.png is broken`. Opening on those stole Enter and
     showed an empty menu, so a perfectly ordinary prompt looked unsendable.
     A submenu stays open even when it is empty (no conversations to resume),
     because there the palette is a place the user navigated INTO and Escape is
     the way back out. */
  const slashOpen = slashActive && !isDisconnected && (slashSubmenu !== null || slashRows.length > 0);

  // Any change to the row set can leave the cursor past the end.
  React.useEffect(() => {
    setSlashIndex((i) => (i < slashRows.length ? i : 0));
  }, [slashRows.length]);

  /* The slash menu opens over the same stack, so typing `/` puts the strips
     away rather than sliding the list down behind the menu. */
  React.useEffect(() => {
    if (!slashOpen) return;
    setLibraryOpen(false);
    setSkillsOpen(false);
    setConnectorsOpen(false);
  }, [slashOpen]);

  const closeSlash = React.useCallback(() => {
    setSlashSubmenu(null);
    setSlashIndex(0);
    setValue('');
    if (textareaRef.current) textareaRef.current.style.height = 'auto';
  }, []);

  const openPanel = React.useCallback((panel: RightPanelView) => {
    /* An open doc or skill pill outranks the routed view when RightPanel picks
       the active tab, so without clearing them first a panel command lands on
       the view but the user keeps staring at the PDF they had open — the
       command reads as broken. Clicking a tab already does this (handleTabClick);
       the palette is the same kind of navigation and has to do it too. */
    setActiveDocId(null);
    setActiveSkillId(null);
    setActiveRightPanel(panel);
    setRightPanelOpen(true);
    // A collapsed panel would "open" invisibly — expand so the command
    // visibly does what it says.
    setRightPanelCollapsed(false);
  }, [setActiveDocId, setActiveSkillId, setActiveRightPanel, setRightPanelOpen, setRightPanelCollapsed]);

  const runSlashRow = React.useCallback((index: number) => {
    const row = slashRows[index];
    if (!row) return;

    if (slashSubmenu === 'resume') {
      void selectConversation(row.key);
      closeSlash();
      return;
    }
    if (slashSubmenu === 'model') {
      if (row.key === 'codex' && !providerChoices?.includes('codex')) { closeSlash(); return; }
      setModel(row.key as ModelChoice);
      closeSlash();
      return;
    }

    const cmd = SLASH_COMMANDS.find((c) => c.name === row.key);
    if (!cmd) return;
    switch (cmd.action.kind) {
      case 'submenu':
        // Second level replaces the list in place; the composer keeps `/` so
        // the palette stays open and Esc still backs out.
        setSlashSubmenu(cmd.action.submenu);
        setSlashIndex(0);
        setValue('/');
        return;
      case 'panel':
        openPanel(cmd.action.panel);
        break;
      case 'link':
        window.open(cmd.action.url, '_blank', 'noopener');
        break;
      case 'action':
        if (cmd.action.action === 'newChat') startNewChat();
        else if (cmd.action.action === 'compact') compactConversation();
        else if (cmd.action.action === 'clearContext') clearContext();
        else if (cmd.action.action === 'stop') abort();
        break;
    }
    closeSlash();
  }, [slashRows, slashSubmenu, selectConversation, setModel, providerChoices, closeSlash, openPanel,
      startNewChat, compactConversation, clearContext, abort]);

  /** Returns true when the palette consumed the key. */
  const handleSlashKey = React.useCallback((e: React.KeyboardEvent): boolean => {
    if (!slashOpen) return false;
    switch (e.key) {
      case 'ArrowDown':
        e.preventDefault();
        setSlashIndex((i) => (slashRows.length ? (i + 1) % slashRows.length : 0));
        return true;
      case 'ArrowUp':
        e.preventDefault();
        setSlashIndex((i) => (slashRows.length ? (i - 1 + slashRows.length) % slashRows.length : 0));
        return true;
      case 'Enter':
        if (e.shiftKey) return false; // newline still works
        // Nothing to run — hand the key back so the message sends. Consuming
        // it here was what made a `/`-prefixed prompt look broken: the palette
        // swallowed Enter and then did nothing with it.
        if (!slashRows.length) return false;
        e.preventDefault();
        runSlashRow(slashIndex);
        return true;
      case 'Tab':
        // Complete the highlighted command name rather than running it.
        if (slashSubmenu || !slashRows.length) return false;
        e.preventDefault();
        setValue(`/${slashRows[slashIndex].key} `);
        return true;
      case 'Escape':
        e.preventDefault();
        // Back out one level at a time: submenu → command list → closed.
        if (slashSubmenu) { setSlashSubmenu(null); setSlashIndex(0); }
        else closeSlash();
        return true;
      default:
        return false;
    }
  }, [slashOpen, slashRows, slashIndex, slashSubmenu, runSlashRow, closeSlash]);

  /* Mid-run + chat references = a send that would silently lose them: the
     backend's `handleSteer` doesn't load referenced conversations into the
     live run. Rather than blocking the send outright, hold the draft and fire
     it as a normal new message the moment the run finishes — see the
     isBusy-edge effect below. Attachments are NOT blocked: they ride the
     steer into the running turn (steerRun sends the tray with it). Computed
     here rather than inside the button so `handleSubmit` (Enter) and the
     button agree on one rule. */
  const steerBlocked = isBusy && referencedConversations.length > 0;
  const [queuedForNextMessage, setQueuedForNextMessage] = React.useState(false);
  const wasBusyRef = React.useRef(isBusy);

  const handleSubmit = () => {
    /* `isBusy` no longer blocks the send (#1290 A) — it routes it. A prompt
       written during a run is delivered INTO that run instead of being
       dropped on the floor. Disconnected/uploading still block outright:
       there's no live run to steer, and the message would go out without its
       in-flight attachments.

       An empty text box only blocks the send when there's nothing else to
       send either — a selected element (with or without its own comment)
       supplies real prompt content on its own via the reference block
       appended below, so "commented on a pick, typed nothing else" must
       still be sendable, not silently dropped. */
    if ((!value.trim() && selectedElements.length === 0) || isDisconnected || isUploading) return;
    /* A first-run starter still holding its [placeholder] would send the
       brackets to the agent. Hold the first send, select the placeholder and
       say so; a second send goes through, so nobody gets stuck. */
    const starter = starterRef.current;
    const hold = starter ? placeholderHold(value, starter.placeholder, starter.warned) : null;
    if (starter && hold) {
      starter.warned = true;
      const ta = textareaRef.current;
      if (ta) {
        ta.focus();
        try { ta.setSelectionRange(hold.start, hold.end); } catch { /* noop */ }
      }
      pushNotification({
        id: 'starter-placeholder',
        type: 'info',
        message: translate('composer.fillStarterPlaceholder'),
        dismissible: true,
      });
      return;
    }
    starterRef.current = null;
    /* Can't steer with attachments in tow (see steerBlocked above) — leave the
       draft in the box and mark it to auto-send as a fresh message once the
       run ends, instead of dropping it or forcing the user to strip files. */
    if (steerBlocked) {
      setQueuedForNextMessage(true);
      pushNotification({
        id: 'queued-for-next-message',
        type: 'info',
        message: translate('composer.queuedForNextMessage'),
        dismissible: true,
      });
      return;
    }
    let prompt = value.trim();

    // Append element reference context for every selected element (multi-
    // select — the preview toggles elements in/out, so this can be several).
    // Multi-line block per element for higher signal density vs a one-liner;
    // numbered headers only when there's more than one to point at.
    if (selectedElements.length) {
      const blocks = selectedElements.map((el, i) => {
        const lines: string[] = [
          selectedElements.length > 1 ? `[Element Reference ${i + 1} of ${selectedElements.length}]` : '[Element Reference]',
        ];
        lines.push(`selector: ${el.cssSelector}`);
        lines.push(`tag: ${el.tagName}${el.id ? `#${el.id}` : ''}`);
        // The user's own note for this element, dropped via the preview's
        // comment pin — surfaced right after the selector so it reads as the
        // highest-signal line in the block, not buried under computed styles.
        if (el.comment) lines.push(`comment: ${JSON.stringify(el.comment)}`);
        if (el.classes.length) lines.push(`classes: ${el.classes.join(' ')}`);
        if (el.textContent) lines.push(`text: "${el.textContent.replace(/"/g, '\\"').substring(0, 200)}"`);
        if (el.widgetContext) {
          const w = el.widgetContext;
          lines.push(`widget: ${w.widgetName || 'unknown'}${w.widgetId ? ` (id=${w.widgetId})` : ''}`);
        }
        if (el.ancestorContext) {
          const a = el.ancestorContext;
          const ancStr = `${a.tagName}${a.id ? `#${a.id}` : ''}${a.classes.length ? '.' + a.classes.join('.') : ''}`;
          lines.push(`ancestor: ${ancStr}`);
        }
        if (el.nthInParent) lines.push(`position: ${el.nthInParent.index} of ${el.nthInParent.total} ${el.tagName} in parent`);
        if (el.boundingRect) {
          const r = el.boundingRect;
          lines.push(`size: ${r.width}×${r.height}px at (${r.x}, ${r.y})`);
        }
        if (el.inlineStyle) lines.push(`inline-style: ${el.inlineStyle}`);
        if (el.attributes && Object.keys(el.attributes).length) {
          const attrStr = Object.entries(el.attributes)
            .map(([k, v]) => `${k}="${v}"`)
            .join(' ');
          lines.push(`attributes: ${attrStr}`);
        }
        const computedEntries = Object.entries(el.computedStyles);
        if (computedEntries.length) {
          lines.push('computed:');
          for (const [k, v] of computedEntries) lines.push(`  ${k}: ${v}`);
        }
        if (el.outerHTML) {
          const html = el.outerHTML.length > 600 ? el.outerHTML.substring(0, 600) + '…' : el.outerHTML;
          lines.push(`markup: ${html}`);
        }
        return lines.join('\n');
      });
      prompt += `\n\n${blocks.join('\n\n')}`;
      clearSelection();
    }

    /* Busy ⇒ steer the run in flight rather than starting a new turn: the
       backend writes it to the live CLI's stdin and the agent folds it into
       the work already underway (#1290 A). */
    if (isBusy) steerRun(prompt);
    else sendMessage(prompt);
    setValue('');
    if (textareaRef.current) {
      textareaRef.current.style.height = 'auto';
    }
  };

  /* Flush a draft that was held back by `steerBlocked` the moment the run
     that blocked it finishes. By then `isBusy` is false, so this just calls
     the normal handleSubmit path — text + attachments go out together as a
     fresh message, exactly like a send typed after the run had ended. */
  React.useEffect(() => {
    if (wasBusyRef.current && !isBusy && queuedForNextMessage) {
      setQueuedForNextMessage(false);
      dismissNotification('queued-for-next-message');
      handleSubmit();
    }
    wasBusyRef.current = isBusy;
  }, [isBusy]);

  /* THE PREVIEW NO LONGER SUBMITS ON THE PERSON'S BEHALF, and the effect that
     let it has gone with the button that fired it.

     The comment popup used to carry a Send that finished the whole turn, so
     annotating a second element meant either sending a half-formed message or
     knowing to click away instead of pressing the obvious button. Its + adds
     the note to the pick and stops there; the chip is already in the composer,
     and the person sends when they have finished saying what they want. There
     is no longer any path from the iframe to handleSubmit. */

  const handleKeyDown = (e: React.KeyboardEvent) => {
    /* The palette gets first refusal on every key: while it's open, Enter
       must run the highlighted command rather than send "/settings" as a
       prompt, and Escape must close the menu rather than stop the run. */
    if (handleSlashKey(e)) return;

    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault();
      handleSubmit();
      return;
    }
    /* Esc stops the run (#1290 A). Needed because the action button now shows
       Send instead of Stop whenever there's text in the box — without this, a
       user who had started typing would have to clear the textarea just to
       reach Stop. Matches the Claude Code binding.

       Two guards, because Escape is also the universal "dismiss this" key and
       aborting a run has no undo:
         - `isComposing`: for IME users (Japanese/Chinese/Korean) Escape cancels
           the in-progress composition. Backing out of a half-typed word must
           not kill the agent's turn.
         - text in the box: Escape there reads as "clear what I'm typing", not
           "destroy the work in flight". With text present the visible Stop is
           already one click away via the hover state on the send button. */
    if (
      e.key === 'Escape'
      && isBusy
      && !(e.nativeEvent as unknown as { isComposing?: boolean }).isComposing
      && !value.trim()
    ) {
      e.preventDefault();
      abort();
    }
  };

  const handlePaste = (e: React.ClipboardEvent) => {
    const items = Array.from(e.clipboardData.items);
    const imageFiles = items
      .filter((item) => item.type.startsWith('image/'))
      .map((item) => item.getAsFile())
      .filter(Boolean) as File[];
    if (imageFiles.length > 0) {
      e.preventDefault();
      validateAndAddFiles(imageFiles);
    }
  };

  const handleFileSelect = (e: React.ChangeEvent<HTMLInputElement>) => {
    const files = Array.from(e.target.files || []);
    if (files.length > 0) validateAndAddFiles(files);
    if (fileInputRef.current) fileInputRef.current.value = '';
  };

  /* ── Full-window drag-and-drop attach (GPT/Claude-style) ───────────
     Dragging files (from the OS, or an <img> off a web page) ANYWHERE
     over the chat pops a full-screen drop overlay and attaches them on
     release — no need to hit the prompt bubble or open the picker.
     Window-level so the whole surface is a drop target.
       • Only real file drags trigger it: a `types` list containing
         'Files' rules out in-page text/selection drags, so native text
         drag-drop into the textarea keeps working untouched.
       • dragover MUST preventDefault — that both enables the drop and
         stops the browser from navigating away to open the dropped file.
       • A depth counter cancels the enter/leave pairs that fire while
         the cursor crosses child elements, so the overlay never flickers. */
  React.useEffect(() => {
    const hasFiles = (e: DragEvent) =>
      Array.from(e.dataTransfer?.types ?? []).includes('Files');
    // A file dragged FROM the Files panel — it's already hosted (WP media /
    // workspace), so we attach the EXISTING copy by reference instead of
    // re-uploading it (which would create a duplicate in WP + the composer).
    const hasPanelFile = (e: DragEvent) =>
      Array.from(e.dataTransfer?.types ?? []).includes('application/x-wpos-file');
    // A chat dragged from the sidebar — becomes a reference chip, and the
    // backend loads that conversation as context for the next message.
    const hasChatRef = (e: DragEvent) =>
      Array.from(e.dataTransfer?.types ?? []).includes(CHAT_REF_DRAG_TYPE);
    const isOurDrag = (e: DragEvent) => hasFiles(e) || hasPanelFile(e) || hasChatRef(e);

    const onEnter = (e: DragEvent) => {
      if (!isOurDrag(e)) return;
      e.preventDefault();
      dragDepthRef.current += 1;
      setDragKind(hasChatRef(e) ? 'chat' : 'files');
      if (!isDisconnected) setIsDragActive(true);
    };
    const onOver = (e: DragEvent) => {
      if (!isOurDrag(e)) return;
      e.preventDefault();
      if (e.dataTransfer) e.dataTransfer.dropEffect = isDisconnected ? 'none' : 'copy';
    };
    const onLeave = (e: DragEvent) => {
      if (!isOurDrag(e)) return;
      dragDepthRef.current -= 1;
      if (dragDepthRef.current <= 0) {
        dragDepthRef.current = 0;
        setIsDragActive(false);
      }
    };
    const onDrop = (e: DragEvent) => {
      dragDepthRef.current = 0;
      setIsDragActive(false);
      if (hasChatRef(e)) {
        e.preventDefault();
        if (isDisconnected) return;
        try {
          const ref = JSON.parse(e.dataTransfer!.getData(CHAT_REF_DRAG_TYPE));
          if (ref?.id) attachConversationRef({ id: String(ref.id), title: String(ref.title || 'Chat') });
        } catch { /* ignore malformed payload */ }
        return;
      }
      // Panel drag → attach the existing hosted copy, never re-upload.
      if (hasPanelFile(e)) {
        e.preventDefault();
        if (isDisconnected) return;
        try {
          const info = JSON.parse(e.dataTransfer!.getData('application/x-wpos-file'));
          if (!info?.id) return;
          const mime: string = info.type || guessMimeFromName(info.name || '');
          const wantsPreview = /^(image|video)\//.test(mime) || mime === 'application/pdf';
          const wpId = typeof info.id === 'string' && info.id.startsWith('wp:') ? Number(info.id.slice(3)) : undefined;
          attachExistingFile({
            id: info.id,
            name: info.name,
            type: mime,
            size: 0,
            path: info.url || undefined,
            previewUrl: wantsPreview && info.url ? info.url : undefined,
            ...(wpId && Number.isFinite(wpId) ? { wpMediaId: wpId, wpUrl: info.url } : {}),
          });
        } catch { /* ignore malformed payload */ }
        return;
      }
      if (!hasFiles(e)) return;
      e.preventDefault(); // don't let the browser open the file
      if (isDisconnected) return;
      const files = Array.from(e.dataTransfer?.files ?? []);
      if (files.length > 0) validateAndAddFiles(files);
    };

    window.addEventListener('dragenter', onEnter);
    window.addEventListener('dragover', onOver);
    window.addEventListener('dragleave', onLeave);
    window.addEventListener('drop', onDrop);
    return () => {
      window.removeEventListener('dragenter', onEnter);
      window.removeEventListener('dragleave', onLeave);
      window.removeEventListener('dragover', onOver);
      window.removeEventListener('drop', onDrop);
    };
  }, [isDisconnected, validateAndAddFiles, attachExistingFile, attachConversationRef]);

  /* Keep the prompt focused when the user clicks the empty/non-interactive
     chrome around the composer — the var(--surface-canvas) background that surrounds the
     bubble and the area below the prompt box. A plain mousedown on a
     non-focusable element makes the browser blur the textarea, so the next
     keystroke is dropped until the user clicks back in (issue #128).
     `mousedown` (not click) is what moves focus, so calling preventDefault
     here cancels the focus-shift entirely — the caret never leaves the
     prompt. Real controls (textarea, buttons, links, the model picker's
     role=button rows, attachment cards' close buttons) are exempted via
     the interactive-ancestor check so they still focus/activate normally.
     Runs on the capture phase so it wins before the focus change commits. */
  const keepPromptFocused = React.useCallback((e: React.MouseEvent) => {
    if (isDisconnected) return; // textarea is disabled — nothing to focus
    if (e.button !== 0) return; // primary button only; let right-click menus work
    const target = e.target as HTMLElement | null;
    if (!target) return;
    if (target.closest('button, a, input, textarea, select, [role="button"], [contenteditable="true"]')) {
      return;
    }
    e.preventDefault();
    const ta = textareaRef.current;
    if (ta && document.activeElement !== ta) ta.focus();
  }, [isDisconnected]);

  /* Companion to keepPromptFocused for clicks that land OUTSIDE the React
     composer subtree — the empty panel canvas directly below the prompt
     box (issue #128). The onMouseDownCapture handler can only see clicks
     within ChatInput's own DOM; this document-level capture listener
     handles the dead zone beneath it. It is geometrically scoped to the
     composer's horizontal band and to y >= the composer's top edge, so it
     never pulls focus from the message list above, the header, or a side
     panel to the right. Welcome mode is excluded (its centered input has
     no canvas below it). */
  React.useEffect(() => {
    if (welcomeMode) return;
    const onDocDown = (e: MouseEvent) => {
      if (isDisconnected || e.button !== 0) return;
      const ta = textareaRef.current;
      const root = rootElRef.current;
      if (!ta || !root) return;
      const target = e.target as HTMLElement | null;
      if (!target) return;
      if (root.contains(target)) return; // already handled by onMouseDownCapture
      if (target.closest('button, a, input, textarea, select, [role="button"], [contenteditable="true"]')) {
        return;
      }
      const rect = root.getBoundingClientRect();
      if (e.clientX < rect.left || e.clientX > rect.right) return; // outside chat column
      if (e.clientY < rect.top) return; // above the composer — leave message list alone
      e.preventDefault();
      if (document.activeElement !== ta) ta.focus();
    };
    document.addEventListener('mousedown', onDocDown, true);
    return () => document.removeEventListener('mousedown', onDocDown, true);
  }, [welcomeMode, isDisconnected]);

  // In chat mode the outer ChatArea wrapper supplies the 20px on every
  // side (Figma 5268:24481 — prompt bubble x=20, y=970, 920×116 inside
  // a 960-wide chat column). Internal L/R padding + pb-6 are kept ONLY
  // for welcome mode, where the bubble sits inside the WelcomeScreen
  // 790px container with its own breathing room.
  return (
    <div
      ref={rootElRef}
      data-chat-composer={welcomeMode ? '' : undefined}
      className={welcomeMode ? 'shrink-0 pb-6 bg-[var(--surface-canvas)]' : 'shrink-0'}
      style={welcomeMode
        ? { paddingInlineStart: 'var(--chat-pad-x, 20px)', paddingInlineEnd: 'var(--chat-pad-x, 20px)' }
        : undefined}
      onMouseDownCapture={keepPromptFocused}
    >
      <div className="mx-auto" style={{ maxWidth: 'var(--chat-content-max)' }}>
        {/* Live notifications + Tasks panel in the new stacked design
            (Figma 8391:4446 / 8425:1604). All ChatContext notifications flow
            here; the Tasks row only appears when there are active todos. */}
        {/* `/` palette — same slot as the banners so the two can never
            overlap, and directly above the composer the user is typing in. */}
        {slashOpen && (
          <SlashCommandMenu
            rows={slashRows}
            activeIndex={slashIndex}
            heading={
              slashSubmenu === 'resume' ? tr('composer.slash.resumeHeading')
              : slashSubmenu === 'model' ? tr('composer.slash.modelHeading')
              : undefined
            }
            emptyLabel={
              slashSubmenu === 'resume' ? tr('composer.slash.noConversations') : tr('composer.slash.noMatches')
            }
            onPick={runSlashRow}
            onHover={setSlashIndex}
          />
        )}
        <NotificationStack
          notifications={stackNotifications}
          onDismiss={handleStackDismiss}
          tasks={tasksVisible ? tasksSummary : undefined}
          tasksState={tasksPanelState}
          questionActive={!welcomeMode && questionActive}
        />
          <ConnectorPicker
            open={connectorsOpen}
            onClose={() => setConnectorsOpen(false)}
            boundary={rootElRef}
            onPick={onConnectorPick}
            onError={(message) => pushNotification({
              id: 'connector-error',
              type: 'error',
              message,
              dismissible: true,
            })}
          />

          <SkillPicker
            open={skillsOpen}
            onClose={() => setSkillsOpen(false)}
            boundary={rootElRef}
            onAttach={onSkillAttach}
            onDetach={removeAttachedFile}
            attached={attachedFiles}
          />

          <LibraryPicker
            open={libraryOpen}
            onClose={() => setLibraryOpen(false)}
            boundary={rootElRef}
            onAttach={onLibraryAttach}
            onDetach={removeAttachedFile}
            attached={attachedFiles}
          />

          {/* Selected elements strip — the same panel the Tasks block uses
              (NotificationStack's TasksBlock), because it is the same kind of
              object: a count you can open into a list, sitting above the
              composer rather than inside it. Collapsed it is one 44px row;
              open, the list animates in on grid-template-rows like Tasks does.
              One row per element picked in the preview, numbered to match the
              pin the bridge drew on the page. */}
          {selectedElements.length > 0 && (
            <div
              className="grid"
              style={{
                transition: 'grid-template-rows 260ms cubic-bezier(0.16, 1, 0.3, 1), margin-bottom 260ms cubic-bezier(0.16, 1, 0.3, 1)',
                gridTemplateRows: groupCollapsed ? '0fr' : '1fr',
                marginBottom: groupCollapsed ? 0 : 6,
              }}
            >
              {(() => {
                // Rows always fill the panel width; the 300px cap was for the
                // old flat row inside the composer.
                const stacked = true;
                return (
                <>
                  {/* The chrome lives inside the collapsing track, so fill and
                      border go with the list rather than outlasting it. */}
                  <div style={{ overflow: 'hidden' }}>
                    <div
                      style={{
                        backgroundColor: 'var(--surface-composer)',
                        borderRadius: 14,
                        border: '1px solid var(--border-composer)',
                        boxSizing: 'border-box',
                        overflow: 'hidden',
                        opacity: groupCollapsed ? 0 : 1,
                        transition: 'opacity 200ms ease',
                      }}
                    >
                      <div
                        className="ewb-ns-scroll"
                        style={{ display: 'flex', flexDirection: 'column', gap: 3, padding: 8, maxHeight: 204, overflowY: 'auto' }}
                      >
                  {selectedElements.map((el, i) => {
                  const pickKey = `${el.pageUrl || ''}|${el.cssSelector}`;
                  const isExpanded = expandedPillSelector === pickKey;
                  return (
                  <div
                    key={pickKey}
                    role="button"
                    tabIndex={0}
                    onClick={() => { focusSelectedElement(el.cssSelector, el.pageUrl); setExpandedPillSelector(isExpanded ? null : pickKey); }}
                    onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); focusSelectedElement(el.cssSelector, el.pageUrl); setExpandedPillSelector(isExpanded ? null : pickKey); } }}
                    className="relative flex items-center rounded-[10px] group overflow-hidden min-w-0"
                    style={{
                      height: 32,
                      padding: '0 12px',
                      paddingInlineEnd: isExpanded ? 56 : 34,
                      gap: 6,
                      // Capped so several fit on a row rather than one long
                      // selector claiming the whole width and forcing a wrap
                      // after every chip. The full text is a hover title away,
                      // and a comment opens in full below.
                      maxWidth: stacked ? undefined : 300,
                      width: stacked ? '100%' : undefined,
                      // Plain, no icon, no blue tint, and the same fill as the
                      // "N annotations" badge, comment or not.
                      backgroundColor: 'var(--annotation-badge-bg)',
                      border: '1px solid transparent',
                      cursor: 'pointer',
                    }}
                  >
                    {/* WHICH PIN THIS IS. The preview draws a numbered pin on
                        every pick and this is the other half of that pair: five
                        chips reading `<a.p-stack-md…>` are indistinguishable at
                        a glance, and a comment like "make this green" said
                        nothing about which one it was attached to.

                        `i + 1` needs no plumbing to stay in step — the bridge
                        broadcasts its whole selection in pin order and
                        setSelectedElements stores that array as-is, so position
                        here IS the number over there. */}
                    <span
                      className="shrink-0 flex items-center justify-center"
                      aria-hidden
                      style={{
                        minWidth: 17,
                        height: 17,
                        borderRadius: 5,
                        background: 'var(--surface-composer)',
                        fontFamily: 'var(--font-system)',
                        fontWeight: 600,
                        fontSize: 10,
                        lineHeight: '17px',
                        color: 'var(--text-dim)',
                      }}
                    >
                      {i + 1}
                    </span>

                    <span
                      className="whitespace-nowrap shrink-0"
                      style={{
                        fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
                        fontWeight: 500,
                        fontSize: 13,
                        lineHeight: '18px',
                        color: 'var(--text-muted)',
                      }}
                    >
                      {'<'}
                      {el.tagName.toLowerCase()}
                      {el.classes.slice(0, 3).map((c) => `.${c}`).join('')}
                      {'>'}
                    </span>

                    {el.comment && (
                      <>
                        <span className="shrink-0" style={{ color: 'var(--text-placeholder)', fontSize: 13, lineHeight: '18px' }}>·</span>
                        {/* Single-line, ellipsis-truncated — the full text is
                            one click away (below), so the pill itself stays
                            compact no matter how long the note is. */}
                        <span
                          className="truncate min-w-0"
                          style={{
                            fontFamily: 'var(--font-system)',
                            fontSize: 13,
                            lineHeight: '18px',
                            color: 'var(--text-body)',
                          }}
                        >
                          {el.comment}
                        </span>
                        <ChevronDown
                          size={13}
                          strokeWidth={2.25}
                          className="shrink-0 transition-transform"
                          style={{ color: 'var(--text-placeholder)', transform: isExpanded ? 'rotate(180deg)' : 'rotate(0deg)' }}
                        />
                      </>
                    )}

                    {/* Gradient fade over the right edge (hover only) */}
                    <div
                      className="pointer-events-none absolute top-0 end-0 h-full opacity-0 group-hover:opacity-100 transition-opacity"
                      style={{
                        width: 56,
                        background: 'linear-gradient(270deg, var(--annotation-badge-bg) 0%, var(--annotation-badge-bg) 42%, rgba(0,0,0,0) 100%)',
                      }}
                    />
                    {/* ✓ beside the X while the note is open: saves the note and closes it */}
                    {isExpanded && (
                      <div
                        role="button"
                        tabIndex={0}
                        onClick={(e) => { e.stopPropagation(); if (noteCommitRef.current) noteCommitRef.current(); else setExpandedPillSelector(null); }}
                        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); if (noteCommitRef.current) noteCommitRef.current(); else setExpandedPillSelector(null); } }}
                        aria-label={tr('composer.elements.saveNote')}
                        title={tr('common.save')}
                        className="absolute top-1/2 -translate-y-1/2 flex items-center justify-center cursor-pointer"
                        style={{ insetInlineEnd: 30, width: 14, height: 14, color: 'var(--text-muted)' }}
                      >
                        <Check size={14} />
                      </div>
                    )}
                    {/* Close X (hover only) — always shown while the note is open */}
                    <div
                      data-annotation-remove
                      role="button"
                      tabIndex={0}
                      onClick={(e) => { e.stopPropagation(); removeSelectedElement(el.cssSelector, el.pageUrl); }}
                      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); removeSelectedElement(el.cssSelector, el.pageUrl); } }}
                      aria-label={tr('composer.elements.remove', { tag: `<${el.tagName.toLowerCase()}>` })}
                      className={`absolute end-2 top-1/2 -translate-y-1/2 flex items-center justify-center cursor-pointer ${isExpanded ? 'opacity-100' : 'opacity-0'} group-hover:opacity-100 transition-opacity`}
                      style={{ width: 14, height: 14, color: 'var(--text-muted)' }}
                    >
                      <X size={14} />
                    </div>
                  </div>
                  );
                  })}
                      {/* The note for the expanded chip, editable in place.
                          The track is always here so opening a row animates its
                          height rather than the note snapping into existence. */}
                      {(() => {
                      const expandedEl = selectedElements.find((el) => `${el.pageUrl || ''}|${el.cssSelector}` === expandedPillSelector);
                      return (
                      <div
                      className="grid"
                      style={{
                      transition: 'grid-template-rows 220ms cubic-bezier(0.16, 1, 0.3, 1)',
                      gridTemplateRows: expandedEl ? '1fr' : '0fr',
                      }}
                      >
                      <div style={{ overflow: 'hidden' }}>
                      {expandedEl && (
                      <AnnotationNote
                      key={expandedPillSelector}
                      value={expandedEl.comment || ''}
                      onSave={(next) => setElementComment(expandedEl.cssSelector, next, expandedEl.pageUrl)}
                      onClose={() => setExpandedPillSelector(null)}
                      commitRef={noteCommitRef}
                      />
                      )}
                      </div>
                      </div>
                      );
                      })()}
                      </div>
                    </div>
                  </div>
                </>
                );
              })()}

            </div>
          )}
        {/* Slot where an ACTIVE question pill portals in — sits in the stack
            above the input, alongside notifications/Tasks. empty:hidden so it
            takes no space (no stray gap) until a pill is present. The real
            QuestionBlock (mounted per-message in the chat) portals its pill here
            while pending; its answer recap stays inline in the chat history. */}
        {!welcomeMode && <div id="wpc-question-slot" className="empty:hidden" style={{ marginBottom: 6 }} />}
        {/* Unified prompt-bubble card.
            Per Figma 5291:25064 / 25088 / 25199 / 25289, banner + prompt
            bubble share ONE rounded 21px card. The card's bg matches the
            TOPMOST banner so its color "peeks out" as a 38px strip at
            the top and a 1px outline on the sides + bottom. The
            individual NotificationBanner rows each paint their own bg
            too, so when multiple stack (rare) they read as distinct
            rows; the wrapper bg only matters for the 1px outline + the
            top edge above the topmost banner. */}
        {(() => {
          /* Banners now render in <NotificationStack> above the composer (new
             stacked design — Figma 8391:4446). Nothing is merged into the
             prompt bubble anymore, so it's always the plain bordered card. */
          const hasAnyBanner = false;
          return (
        <div
          className={hasAnyBanner ? 'rounded-[19px] px-[1px] pb-[1px] overflow-hidden' : ''}
        >
          {/* Plugin update banner moved into the single-slot notifications
              stream as {id:'plugin-update', type:'update'} — see
              ChatContext `pluginUpdate` state + `handlePluginUpdate`.
              Keeping <PluginUpdateBanner /> in the repo for reference;
              it's no longer rendered here. */}
          {/* The old standalone upload-error strip is gone — upload failures
              are pushed into the single-slot `notifications` stream (id:
              'upload-error', type:'error', "add new" action), so they
              REPLACE whatever banner is up instead of stacking under it
              (kanban #528). */}
          {/* Input container — no border when ANY banner is showing, because the
              wrapper already provides the 1px edge. Without this, the idle/info
              banner (a `notifications` entry, not showUpdateBanner) left the
              input's own border on, stacking with the wrapper edge to read as
              a 2px border on the left/right/bottom. */}
          {/* Figma 6402:29605: the dark "Prompt bubble" is a nested rounded
              card (cornerRadius 18 on all corners) inset 1px inside the blue
              card, with the blue showing as a 38px banner strip on top + a 1px
              edge on the sides/bottom. So the input keeps all four corners
              rounded — the subtle blue at the top corners is intended. */}
          <div
            className={cn(
              'ewb-composer-card relative bg-[var(--surface-composer)]',
              hasAnyBanner ? 'rounded-[18px]' : 'border border-[var(--border-composer)] rounded-[20px]',
            )}
            style={{ boxShadow: 'var(--composer-shadow)' }}
          >
          {/* Drag-and-drop attach hint — sits INSIDE the composer while a file
              is dragged over the chat (not a full-screen modal). Design-system
              tokens + compact type. pointer-events-none so the drop still lands
              on the window-level listeners above, wherever it's released. */}
          {isDragActive && (
            <div
              className={cn(
                'ewb-drop-overlay absolute inset-0 z-20 flex flex-col items-center justify-center gap-3 pointer-events-none',
                hasAnyBanner ? 'rounded-[18px]' : 'rounded-[20px]',
              )}
              style={{ background: 'rgba(28,28,28,0.92)' }}
            >
              {/* Flush dashed frame — the drop affordance (no inset padding) */}
              <div
                className={cn('absolute inset-0', hasAnyBanner ? 'rounded-[18px]' : 'rounded-[20px]')}
                style={{ border: '1px solid var(--text-dim)' }}
              />
              {/* Three tilted file cards — image / document / media */}
              <div className="flex items-end">
                <div className="ewb-drop-card" style={{ transform: 'rotate(-10deg)', zIndex: 1 }}>
                  <ImageIcon size={15} strokeWidth={1.75} style={{ color: 'var(--text-primary)' }} />
                </div>
                <div className="ewb-drop-card" style={{ marginInlineStart: -8, transform: 'translateY(-4px)', zIndex: 3 }}>
                  <FileText size={15} strokeWidth={1.75} style={{ color: 'var(--text-primary)' }} />
                </div>
                <div className="ewb-drop-card" style={{ marginInlineStart: -8, transform: 'rotate(10deg)', zIndex: 2 }}>
                  <Film size={15} strokeWidth={1.75} style={{ color: 'var(--text-primary)' }} />
                </div>
              </div>
              <span
                className="text-[13px] font-medium leading-none"
                style={{ fontFamily: 'var(--font-geist)', color: 'var(--text-primary)' }}
              >
                {dragKind === 'chat' ? tr('composer.drop.chat') : tr('composer.drop.files')}
              </span>
            </div>
          )}

          {/* The annotations chip lives INSIDE the composer, next to the other
              things attached to this message. Opening it does not grow the
              composer: the list is a panel above it (see the strip rendered
              beside NotificationStack), so a long run of picks never pushes
              the message box down the panel. */}
          {selectedElements.length > 0 && (
            /* flex + justify-start rather than a bare block: on the welcome
               screen the composer centres its contents, and an inline-flex
               chip inherited that and sat in the middle of the box. */
            <div className="px-5 pt-4 flex justify-start text-start">
              <div
                role="button"
                tabIndex={0}
                onClick={() => setGroupCollapsed(!groupCollapsed)}
                onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setGroupCollapsed(!groupCollapsed); } }}
                aria-expanded={!groupCollapsed}
                aria-label={groupCollapsed ? tr('composer.elements.show', { count: selectedElements.length }) : tr('composer.elements.hide')}
                /* Light grey in light mode, unchanged on hover. The
                   selected-element tags above share this exact fill
                   (ewb-annotation-badge in globals.css). */
                className="ewb-annotation-badge group inline-flex items-center rounded-[10px] cursor-pointer transition-colors"
                style={{
                  height: 32,
                  padding: '0 12px',
                  gap: 8,
                }}
              >
                <MessageSquare size={14} strokeWidth={2} style={{ color: 'var(--text-muted)', flexShrink: 0 }} />
                <span
                  className="whitespace-nowrap shrink-0"
                  style={{
                    fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
                    fontWeight: 500,
                    fontSize: 13,
                    lineHeight: '18px',
                    color: 'var(--text-body)',
                  }}
                >
                  {selectedElements.length} {selectedElements.length === 1 ? 'annotation' : 'annotations'}
                </span>
                <ChevronDown
                  size={14}
                  strokeWidth={2.25}
                  className="shrink-0 transition-transform"
                  style={{ color: 'var(--text-muted)', transform: groupCollapsed ? 'rotate(0deg)' : 'rotate(180deg)' }}
                />
                <span
                  role="button"
                  tabIndex={0}
                  onClick={(e) => { e.stopPropagation(); clearSelection(); clearAttachedFiles(); }}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); clearSelection(); clearAttachedFiles(); } }}
                  aria-label={tr('composer.attachments.clearAllLabel')}
                  title={tr('composer.attachments.clearAll')}
                  className="flex w-0 overflow-hidden opacity-0 transition-all duration-150 group-hover:ms-1 group-hover:w-[14px] group-hover:opacity-100 focus:ms-1 focus:w-[14px] focus:opacity-100 shrink-0 items-center justify-center cursor-pointer"
                  style={{ height: 14, color: 'var(--text-muted)' }}
                >
                  <X size={14} strokeWidth={2.4} />
                </span>
              </div>
            </div>
          )}
          {/* Chats dragged in from the sidebar — sent as context with the next
              message. */}
          {referencedConversations.length > 0 && (
            <div className="flex flex-wrap gap-2 px-5 pt-4" data-testid="chat-reference-chips">
              {referencedConversations.map((ref) => (
                <span
                  key={ref.id}
                  title={ref.title}
                  className="inline-flex items-center gap-[6px] max-w-[260px] h-[28px] ps-[8px] pe-[4px] rounded-[8px] border border-[var(--border-input)] bg-[var(--bg-elevated)]"
                >
                  <MessageSquare size={13} className="shrink-0 text-[var(--text-dim)]" />
                  <span
                    className="truncate text-[12px] font-medium"
                    style={{ fontFamily: 'var(--font-geist)', color: 'rgba(242,242,242,0.81)' }}
                  >
                    {ref.title}
                  </span>
                  <button
                    type="button"
                    aria-label={tr('composer.attachments.remove', { name: ref.title })}
                    onClick={() => removeConversationRef(ref.id)}
                    className="shrink-0 p-[3px] rounded text-[var(--text-dim)] hover:text-[var(--text-primary)]"
                  >
                    <X size={12} />
                  </button>
                </span>
              ))}
            </div>
          )}
          {/* Attached files inside the bubble — wrapped in a collapsible grid
              so the composer height animates smoothly BOTH ways: open when a
              file is added, closed when the last one is removed. Always mounted
              (not conditionally rendered) so the close transition can play. */}
          <div
            className="ewb-attach-collapse"
            data-open={(attachedFiles.length > 0 || uploadingFiles.length > 0) ? 'true' : 'false'}
          >
            <div className="min-h-0 overflow-hidden">
            <div ref={attachStripRef} className="flex flex-nowrap gap-2 px-5 pt-5 overflow-hidden">
              {/* Image thumbnails — capped at 4, same as non-image cards
                  below (each type has its own independent 4-slot budget). */}
              {visibleImageAttachments.map((file, i) => {
                const ext = file.name.split('.').pop()?.toUpperCase() || '';
                /* Image files — 86x86 square thumbnail (Figma node 1666:1276).
                   Click opens the full-view lightbox (kanban #828 follow-up). */
                return (
                  <div
                    key={file.id}
                    role="button"
                    tabIndex={0}
                    onClick={() => setLightboxTarget({ kind: 'images', index: i })}
                    onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setLightboxTarget({ kind: 'images', index: i }); } }}
                    className="shrink-0 relative w-[86px] h-[86px] cursor-pointer group"
                  >
                    <div className="w-full h-full rounded-[6px] border border-[var(--border-input)] overflow-hidden">
                      {file.previewUrl ? (
                        <img src={file.previewUrl} alt="" className="w-full h-full object-cover" />
                      ) : (
                        <div className="w-full h-full bg-[var(--bg-elevated)]" />
                      )}
                      {ext && (
                        <div
                          className="absolute bottom-[6px] start-[6px] rounded-[5px] px-[5px] py-px"
                          /* The Files panel's file-type chip, token for token: a dark scrim in dark
                             mode, a white chip in light, and the label follows. Theming only the
                             label, as a light-mode pass once did, left dark text on the dark scrim. */
                          style={{ background: 'var(--overlay-chip-bg)', boxShadow: '0 0 0 1px var(--overlay-chip-ring)', backdropFilter: 'blur(100px)' }}
                        >
                          <span className="text-[12px] font-semibold leading-none" style={{ fontFamily: 'var(--font-system)', color: 'var(--text-primary)' }}>{ext}</span>
                        </div>
                      )}
                    </div>
                    <div
                      role="button"
                      tabIndex={0}
                      onClick={(e) => { e.stopPropagation(); removeAttachedFile(file.id); }}
                      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); removeAttachedFile(file.id); } }}
                      className="absolute -top-1 -end-1 w-[18px] h-[18px] rounded-full bg-[#050505cc] flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity cursor-pointer"
                    >
                      <X size={12} className="text-white" />
                    </div>
                  </div>
                );
              })}
              {visibleUploadingImages.map((uf, i) => (
                /* Uploading-image skeleton — counts toward the same 4-slot
                   cap as real thumbnails (kanban #828 follow-up). */
                <div key={`uploading-img-${i}`} className="shrink-0 w-[86px] h-[86px] rounded-[6px] border border-[var(--border-input)] overflow-hidden">
                  <UploadSkeleton />
                </div>
              ))}
              {visibleNonImageAttachments.map((file) => {
                const ext = file.name.split('.').pop()?.toUpperCase() || '';
                const isVideo = MEDIA_PREDICATES.videos(file);
                const isAudio = MEDIA_PREDICATES.audio(file);
                const isFont = MEDIA_PREDICATES.fonts(file);
                const isPdf = file.type === 'application/pdf';
                const isZip = file.type === 'application/zip' || file.type === 'application/x-zip-compressed';
                const isMarkdown = /\.(md|markdown)$/i.test(file.name);
                /* Skill pills (attachSkill) have no file to preview — the tile
                   names the skill instead of a bare "SKILL" badge, and a click
                   opens the skill's details tab. */
                const isSkill = file.type === 'application/vnd.wpos.skill';
                const skillName = isSkill ? file.name.replace(/\.skill$/, '') : '';
                const openTile = () => {
                  if (isSkill) openSkillTab(skillName);
                  else setLightboxTarget({ kind: 'files', index: attachedFiles.findIndex((f) => f.id === file.id) });
                };
                /* Non-image files — same 86x86 footprint + extension badge
                   as image thumbnails. Video/PDF get an actual preview
                   (frame / first page) when a blob previewUrl is available;
                   markdown gets a small text preview once its content has
                   been read client-side (kanban #921 follow-up). Zip/audio/
                   fonts stay icon-only — nothing meaningful to preview. No
                   click-to-open lightbox for icon-only cards — only the
                   remove (×) affordance. */
                return (
                  <div
                    key={file.id}
                    role="button"
                    tabIndex={0}
                    onClick={openTile}
                    onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openTile(); } }}
                    title={isSkill ? `${tr('composer.attachments.skillTitle', { name: skillName })}${file.content ? ` — ${file.content}` : ''}` : file.name}
                    aria-label={isSkill ? tr('composer.attachments.skillLabel', { name: skillName }) : undefined}
                    className="shrink-0 relative w-[86px] h-[86px] group cursor-pointer"
                  >
                    <div className="w-full h-full rounded-[6px] border border-[var(--border-input)] overflow-hidden">
                    {isSkill ? (
                      <div
                        className="w-full h-full flex flex-col items-start bg-[var(--bg-elevated)]"
                        style={{ padding: 8, gap: 4, color: 'var(--icon-muted)' }}
                      >
                        <Sparkles size={16} />
                        <span
                          style={{
                            fontFamily: 'var(--font-system)',
                            fontSize: 11,
                            lineHeight: '13px',
                            fontWeight: 500,
                            color: 'var(--text-primary)',
                            wordBreak: 'break-word',
                            display: '-webkit-box',
                            WebkitLineClamp: 2,
                            WebkitBoxOrient: 'vertical',
                            overflow: 'hidden',
                          }}
                        >
                          {skillName}
                        </span>
                      </div>
                    ) : isPdf && file.previewUrl ? (
                      /* Video shows the play-square ICON here (matching the
                         attachment modal + Files panel), NOT a video-frame
                         thumbnail — per request the composer strip is icon-based
                         for video, so it drops through to the SquarePlay glyph
                         below instead of rendering a <video> preview. */
                      <div className="w-full h-full flex items-start justify-center bg-white">
                        <PdfThumbnail url={file.previewUrl} width={86} maxHeight={86} />
                      </div>
                    ) : isMarkdown && file.content ? (
                      <div
                        className="w-full h-full overflow-hidden"
                        style={{ background: 'var(--bg-elevated)', padding: 6, color: 'var(--text-muted)', fontSize: 7, lineHeight: '9px', fontFamily: 'var(--font-system)' }}
                      >
                        {file.content}
                      </div>
                    ) : (
                      <div className="w-full h-full flex items-center justify-center bg-[var(--bg-elevated)]" style={{ color: 'var(--icon-muted)' }}>
                        {isVideo && <Play size={22} />}
                        {isAudio && <Music size={22} />}
                        {isFont && <span style={{ fontFamily: 'Georgia, serif', fontWeight: 700, fontSize: 20 }}>Aa</span>}
                        {isZip && <FileArchive size={22} />}
                        {/* Catch-all for everything else (txt, docx, csv, code
                            files, ...) — was rendering a blank tile. */}
                        {!isVideo && !isAudio && !isFont && !isZip && <FileText size={22} />}
                      </div>
                    )}
                    {ext && (
                      <div
                        className="absolute bottom-[6px] start-[6px] rounded-[5px] px-[5px] py-px"
                        /* The Files panel's file-type chip, token for token: a dark scrim in dark
                           mode, a white chip in light, and the label follows. Theming only the
                           label, as a light-mode pass once did, left dark text on the dark scrim. */
                        style={{ background: 'var(--overlay-chip-bg)', boxShadow: '0 0 0 1px var(--overlay-chip-ring)', backdropFilter: 'blur(100px)' }}
                      >
                        <span className="text-[12px] font-semibold leading-none" style={{ fontFamily: 'var(--font-system)', color: 'var(--text-primary)' }}>{ext}</span>
                      </div>
                    )}
                    </div>
                    <div
                      role="button"
                      tabIndex={0}
                      onClick={(e) => { e.stopPropagation(); removeAttachedFile(file.id); }}
                      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); e.stopPropagation(); removeAttachedFile(file.id); } }}
                      className="absolute -top-1 -end-1 w-[18px] h-[18px] rounded-full bg-[#050505cc] flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity cursor-pointer"
                    >
                      <X size={12} className="text-white" />
                    </div>
                  </div>
                );
              })}
              {visibleUploadingNonImages.map((uf, i) => (
                /* Uploading-non-image skeleton — mirrors the image upload
                   skeleton, counts toward the same 4-slot non-image cap. */
                <div key={`uploading-nonimg-${i}`} className="shrink-0 w-[86px] h-[86px] rounded-[6px] border border-[var(--border-input)] overflow-hidden">
                  <UploadSkeleton />
                </div>
              ))}
              {combinedHiddenCount > 0 && (
                uploadingFiles.length > 0 ? (
                  /* Still uploading — the gallery this card would open can
                     only show finished attachments, not these in-flight
                     ones, so a clickable "+N See more" here would undercount
                     / look broken. Show a skeleton instead until every
                     upload in this batch finishes. */
                  <div className="shrink-0 w-[86px] h-[86px] rounded-[6px] border border-[var(--border-input)] overflow-hidden">
                    <UploadSkeleton />
                  </div>
                ) : (
                  /* Single combined "See more" overflow card — same 86x86
                     footprint as a thumbnail. Covers overflow images PLUS
                     every non-image attachment (kanban #880). */
                  <div
                    role="button"
                    tabIndex={0}
                    onClick={() => setGalleryOpen(true)}
                    onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setGalleryOpen(true); } }}
                    className="shrink-0 relative w-[86px] h-[86px] rounded-[6px] border border-[var(--border-input)] bg-[var(--bg-elevated)] hover:bg-[var(--border-composer)] transition-colors cursor-pointer flex flex-col items-center justify-center gap-0.5"
                    aria-label={tr('composer.attachments.seeMoreLabel', { count: combinedHiddenCount })}
                  >
                    <span className="text-[16px] font-semibold text-white leading-none">+{combinedHiddenCount}</span>
                    <span className="text-[11px] font-medium text-[var(--G2-DM)] leading-none">{tr('composer.attachments.seeMore')}</span>
                  </div>
                )
              )}
            </div>
            </div>
          </div>
          {/* Content area — textarea or waveform */}
          <div className="px-5 pt-[18px] pb-2">
            {isRecording ? (
              <div className="flex items-center gap-3">
                <WaveformVisualizer analyser={analyserNode} />
                <span className="text-[14px] text-[var(--text-muted)] font-mono tabular-nums shrink-0">
                  {formatTime(recordingTime)}
                </span>
              </div>
            ) : (
              <div className="ewb-composer-field relative">
                <textarea
                  ref={textareaRef}
                  /* Auto-focus on mount so the user can start typing
                     immediately when the WP Command Center opens.
                     Without this the placeholder caret animation
                     makes the field LOOK ready, but the textarea
                     isn't actually focused and the first keystroke
                     is dropped until the user clicks. autoFocus is
                     a no-op when `disabled` so it self-skips while
                     the WS is reconnecting. */
                  autoFocus
                  value={value}
                  onChange={(e) => setValue(e.target.value)}
                  onKeyDown={handleKeyDown}
                  onPaste={handlePaste}
                  placeholder={welcomeMode ? typingPlaceholder : tr('composer.placeholder')}
                  rows={1}
                  disabled={isDisconnected}
                  data-ph-mask=""
                  className="ewb-chat-input-textarea w-full bg-transparent text-white font-medium text-[16px] leading-[24px] placeholder-[var(--text-placeholder)] resize-none disabled:opacity-50"
                  style={{ maxHeight: '200px' }}
                />
                {/* The welcome hint types itself out as the textarea's own placeholder (above), so there is ONE caret: the
                    real one, the same before and after a click. It used to be drawn as a stand-in beside an overlay and then
                    swapped for the real caret on focus, which changed its colour, height and place. */}
              </div>
            )}
          </div>

          {/* Controls row */}
          {/* Narrow panel (the chat beside a wide preview is ~215px): the icons on the left (+, inspect) and on the right
              (model, stop, voice) add up to more than the row, so the model picker was squeezed to its chevron and sat on
              top of the stop button. Tighter gaps (8px) make them fit down to ~215px, and wrapping keeps them from ever
              overlapping below that. */}
          <div className="ewb-composer-controls flex flex-wrap items-center justify-between gap-x-2 gap-y-2 px-5 pb-[14px]">
            <div className="flex items-center gap-2 shrink-0">
              {/* Attach button — div role=button to bypass WP !important
                  overrides. `relative` so the menu can anchor to it, and
                  `flex` so the box is the icon: as a block it carried a line
                  box under the inline svg, and the menu measured its gap from
                  the bottom of that empty strip rather than the glyph. */}
              <div className="relative flex">
                <div
                  role="button"
                  tabIndex={0}
                  onClick={() => setAttachMenuOpen((o) => !o)}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setAttachMenuOpen((o) => !o); } }}
                  /* Hover brightens the glyph only, no highlight behind it: a
                     filled square around a lone + read as a pressed button.
                     Colour is class-driven (not an inline style) so :hover can
                     win; the p/-m pair keeps the 20px footprint the menu
                     anchors to (and a comfortable hit area). */
                  className={cn(
                    'p-[4px] -m-[4px] rounded-[6px] transition-colors cursor-pointer hover:text-[var(--icon-muted-hover)]',
                    attachMenuOpen ? 'text-[var(--icon-muted-hover)]' : 'text-[var(--icon-muted)]',
                  )}
                  data-testid="composer-attach"
                  aria-label={tr('composer.attach.menuLabel')}
                  aria-haspopup="menu"
                  aria-expanded={attachMenuOpen}
                >
                  <Plus
                    size={20}
                    className="transition-transform"
                    style={{ transform: attachMenuOpen ? 'rotate(45deg)' : 'rotate(0deg)' }}
                  />
                </div>
                <AttachMenu
                  open={attachMenuOpen}
                  onClose={() => setAttachMenuOpen(false)}
                  onSelect={onAttachMenuSelect}
                />
              </div>

              {/* Inspector toggle — only when a preview/browser is open.
                  At the 5-element cap the button is fully inert (no click,
                  no keyboard activation at all — not even to turn the
                  picker off) and plain grey, never blue, regardless of
                  whether inspectorMode happens to be on. To pick a new
                  element the user must remove one first (a pill's X or
                  "Clear all"), which drops selectedElements.length below
                  the cap and re-activates this button automatically. */}
              {previewOpen && (() => {
                const atCap = selectedElements.length >= SELECTION_LIMIT;
                return (
                  <div
                    role="button"
                    tabIndex={atCap ? -1 : 0}
                    aria-disabled={atCap}
                    onClick={() => { if (!atCap) setInspectorMode(!inspectorMode); }}
                    onKeyDown={(e) => {
                      if (atCap) return;
                      if (e.key !== 'Enter' && e.key !== ' ') return;
                      e.preventDefault();
                      setInspectorMode(!inspectorMode);
                    }}
                    className="transition-colors"
                    style={{
                      color: atCap ? 'var(--icon-muted)' : inspectorMode ? 'var(--inspector-active)' : 'var(--icon-muted)',
                      cursor: atCap ? 'not-allowed' : 'pointer',
                      opacity: atCap ? 0.4 : 1,
                    }}
                    onMouseEnter={(e) => { if (!inspectorMode && !atCap) e.currentTarget.style.color = 'var(--text-muted)'; }}
                    onMouseLeave={(e) => { if (!inspectorMode && !atCap) e.currentTarget.style.color = 'var(--icon-muted)'; }}
                    aria-label={atCap ? tr('composer.inspector.full') : inspectorMode ? tr('composer.inspector.disable') : tr('composer.inspector.inspect')}
                    title={atCap ? tr('composer.inspector.fullTitle', { count: SELECTION_LIMIT }) : inspectorMode ? tr('composer.inspector.disable') : tr('composer.inspector.inspect')}
                  >
                    <InspectorIcon color={atCap ? 'currentColor' : inspectorMode ? 'var(--inspector-active-glyph)' : 'currentColor'} />
                  </div>
                );
              })()}
            </div>
            {/* accept mirrors the backend upload gate — see the
                attachment-allowlist block at the top of this file
                before changing it (kanban #524). */}
            <input
              ref={fileInputRef}
              type="file"
              multiple
              onChange={handleFileSelect}
              className="hidden"
              accept={FILE_ACCEPT_ATTR}
            />

            {isRecording ? (
              /* Recording controls: cancel + confirm */
              <div className="flex items-center gap-2">
                <div
                  role="button"
                  tabIndex={0}
                  onClick={cancelRecording}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); cancelRecording(); } }}
                  className="w-[34px] h-[34px] rounded-full flex items-center justify-center bg-[var(--control-pill-bg)] text-[var(--text-muted)] hover:text-[var(--text-primary)] transition-colors cursor-pointer"
                  aria-label={tr('composer.voice.cancel')}
                >
                  <X size={16} />
                </div>
                <div
                  role="button"
                  tabIndex={0}
                  onClick={confirmRecording}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); confirmRecording(); } }}
                  className="w-[34px] h-[34px] rounded-full flex items-center justify-center bg-[var(--control-pill-bg)] text-[var(--text-muted)] hover:text-[var(--text-primary)] transition-colors cursor-pointer"
                  aria-label={tr('composer.voice.confirm')}
                >
                  <Check size={16} />
                </div>
              </div>
            ) : (
              /* Normal controls: model selector + action button */
              <div className="flex items-center gap-2 min-w-0 ms-auto">
                {/* Model selector — Figma node 1652:1046 */}
                <ModelPicker
                  model={model}
                  choices={providerChoices}
                  pending={providerSwitchPending}
                  unavailable={providerModelUnavailable}
                  ready={modelReady}
                  setModel={setModel}
                  effort={effort}
                  effortLevels={effortLevels}
                  setEffort={setEffort}
                  isOpen={isModelOpen}
                  setIsOpen={setIsModelOpen}
                />

                {/* Stop, as its own control, for the entire time a run is busy.
                    The main action button is always Voice/Send (never Stop) so
                    that voice input stays reachable while a run is in progress
                    — previously an empty box during a run collapsed the main
                    button into Stop-only, hiding voice input entirely. Escape
                    (bound on the textarea) still works too, but a user who
                    clicked into the preview had no other way to stop the run. */}
                {isBusy && (
                  <div
                    role="button"
                    tabIndex={0}
                    onClick={() => abort()}
                    onKeyDown={(e) => {
                      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); abort(); }
                    }}
                    className="w-[34px] h-[34px] shrink-0 rounded-full flex items-center justify-center bg-red-500/20 text-red-400 hover:bg-red-500/30 transition-colors cursor-pointer"
                    aria-label={tr('composer.stop')}
                    title={tr('composer.slash.stop')}
                  >
                    <Square size={14} fill="currentColor" />
                  </div>
                )}

                {/* Action button — 34x34, bg #212121, rounded-full — div to bypass WP !important */}
                {(() => {
                  /* Two roles — Stop lives in its own control above for the
                     whole time a run is busy, so this button never needs a
                     Stop role:
                       text OR a selected element → Send/queue (queues when busy)
                       neither                    → Voice input (reachable even mid-run)
                     A selected element counts as "text" here too — it's
                     real prompt content via the reference block handleSubmit
                     appends, even with the box itself empty (e.g. commented
                     on a pick and nothing else) — see the matching guard in
                     handleSubmit. Without this the button silently fell back
                     to the voice-input role and there was no visible way to
                     send at all. */
                  const isSendRole = !!value.trim() || selectedElements.length > 0;
                  // Send is blocked while attachments upload — the click/key
                  // handlers no-op and the button dims to not-allowed, but only
                  // in its "send" role. Voice-input and Stop are unaffected.
                  // `isBusy` is no longer an exemption: during a run a send
                  // role IS a send (it queues), so an in-flight upload has to
                  // block it the same way (#1290 A). `steerBlocked` is NOT
                  // included here — that case is queued (see handleSubmit),
                  // not disabled, so the button stays clickable.
                  const sendBlocked = isUploading && isSendRole;
                  const inert = isDisconnected || sendBlocked;
                  return (
                <div
                  role="button"
                  tabIndex={0}
                  aria-disabled={sendBlocked || undefined}
                  onClick={inert ? undefined : (isSendRole ? handleSubmit : startRecording)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                      e.preventDefault();
                      if (inert) return;
                      if (isSendRole) handleSubmit();
                      else startRecording();
                    }
                  }}
                  className={cn(
                    'w-[34px] h-[34px] shrink-0 rounded-full flex items-center justify-center transition-colors cursor-pointer',
                    isSendRole && !isDisconnected
                      // Brand accent. Defaults to the stock near-white token,
                      // so this is a no-op until a handoff partner sets a
                      // primary_color; the contrast pair keeps the glyph
                      // readable on whatever they pick.
                      ? 'bg-[var(--accent-primary)] text-[var(--accent-primary-contrast)]'
                      // Voice role: idle grey glyph on the composer bg; hover
                      // lifts the circle + brightens the glyph so it reads as
                      // clickable (it previously had no hover state at all —
                      // the icon hardcoded its stroke colour).
                      : 'bg-[var(--surface-canvas)] text-[var(--G1-DM)]',
                    !inert && !isSendRole ? 'hover:bg-[var(--B7-DM)] hover:text-[var(--G3-DM)]' : '',
                    inert ? 'opacity-50 cursor-not-allowed' : '',
                  )}
                  aria-label={
                    isSendRole
                      ? (steerBlocked
                          ? tr('composer.send.queue')
                          : isUploading
                            ? tr('composer.send.uploading')
                            // Not "Queue": during a run this is delivered
                            // INTO the run, it is not held for the next one.
                            : isBusy ? tr('composer.send.steer') : tr('composer.send.send'))
                      : tr('composer.voice.input')
                  }
                  title={
                    steerBlocked
                      ? tr('composer.send.steerBlockedTitle')
                      : isUploading && isSendRole
                        ? tr('composer.send.uploadingTitle')
                        : isSendRole && isBusy
                          ? tr('composer.send.steerTitle')
                          : undefined
                  }
                >
                  {isSendRole ? <ArrowUp size={18} /> : <RecordingIcon size={18} />}
                </div>
                  );
                })()}
              </div>
            )}
          </div>
          </div>
        </div>
          );
        })()}
      </div>
      {galleryOpen && createPortal(
        <AttachmentGalleryModal
          files={galleryFiles}
          onRemove={removeAttachedFile}
          onClose={() => setGalleryOpen(false)}
          onMediaClick={(file) => {
            if (MEDIA_PREDICATES.images(file)) {
              const idx = imageAttachments.findIndex((f) => f.id === file.id);
              if (idx >= 0) setLightboxTarget({ kind: 'images', index: idx });
            } else if (MEDIA_PREDICATES.videos(file)) {
              const idx = videoAttachments.findIndex((f) => f.id === file.id);
              if (idx >= 0) setLightboxTarget({ kind: 'videos', index: idx });
            } else {
              // pdf / audio / zip / doc / … → preview modal ("not available,
              // ready to use") stepping through all attachments.
              const idx = attachedFiles.findIndex((f) => f.id === file.id);
              if (idx >= 0) setLightboxTarget({ kind: 'files', index: idx });
            }
          }}
        />,
        document.getElementById('wpos-chat-root') ?? document.body,
      )}
      {zipReview && (
        <ZipContentsDialog
          items={zipReview}
          onExtract={(zips) => { setZipReview(null); void addFilesNow(zips); }}
          onCancel={() => setZipReview(null)}
        />
      )}
      {lightboxTarget && createPortal(
        <ImageLightbox
          images={lightboxFiles}
          index={lightboxTarget.index}
          onIndexChange={(i) => setLightboxTarget({ ...lightboxTarget, index: i })}
          onClose={() => setLightboxTarget(null)}
        />,
        document.getElementById('wpos-chat-root') ?? document.body,
      )}
    </div>
  );
}
