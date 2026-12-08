import * as React from 'react';
import {
  AlertTriangle,
  Check,
  ChevronRight,
  Copy,
  Loader2,
  Maximize2,
  XCircle,
  type LucideIcon,
} from 'lucide-react';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';
import { ImageLightbox } from './ImageLightbox';
import { JsonTree } from './JsonTree';
import { CodeBlock, codeForCopy, languageForPath } from './CodeBlock';
import {
  stripLineNumbers,
  summarizeToolResult,
  type MetaRow,
  type ResultStatus,
  type SummarizeInput,
} from '../../utils/toolResultSummary';

/**
 * Structured renderer for a tool result.
 *
 * Every MCP tool used to dump its raw body into one monospace block, so
 * "the file was updated" and a 200-line JSON response looked identical and
 * read equally badly. This gives every tool the same four beats, in the same
 * order, whatever server answered:
 *
 *   status line + action headline  →  the file it touched  →  a human
 *   summary  →  the full body, folded away under Details.
 *
 * Nothing is dropped. Anything the summariser cannot interpret still shows in
 * Details verbatim, so an unrecognised server degrades to today's behaviour
 * rather than losing output.
 */

/* Semantic colours, kept apart from the UI accent so state reads as state. */
const STATE: Record<ResultStatus, { color: string; labelKey: string; Icon: LucideIcon }> = {
  success: { color: 'oklch(72.3% 0.219 149.579)', labelKey: 'chat.status.success', Icon: Check },
  warning: { color: 'oklch(79.5% 0.184 86.047)', labelKey: 'chat.status.warning', Icon: AlertTriangle },
  error: { color: 'oklch(63.7% 0.237 25.331)', labelKey: 'common.error', Icon: XCircle },
  running: { color: 'oklch(70.7% 0.165 254.624)', labelKey: 'chat.status.running', Icon: Loader2 },
};

const SUCCESS = STATE.success.color;
const ERROR = STATE.error.color;

/** One renderable image from a tool result, with the name to label it by. */
export interface ToolResultImage {
  url: string;
  name: string;
}

/** Small uppercase section label, shared by every block below. */
function SectionLabel({ children, tone }: { children: React.ReactNode; tone?: 'error' }) {
  return (
    <div
      className="text-[10px] font-semibold uppercase tracking-[0.08em]"
      style={{ color: tone === 'error' ? ERROR : 'var(--text-dim)' }}
    >
      {children}
    </div>
  );
}

/**
 * One plain status line: "✓ Success · Page created".
 *
 * Deliberately no pill, box or bold anywhere in the row. A tinted SUCCESS pill
 * followed by a bold icon-led headline read as a pair of buttons, and users
 * tried to click them. The state is carried by colour alone, the headline is
 * regular muted text, so the row reads as a sentence about what happened.
 */
function StatusHeader({ status, title }: { status: ResultStatus; title: string }) {
  const { t } = useT();
  const { color, labelKey, Icon } = STATE[status];
  const label = t(labelKey);
  return (
    <div className="flex min-w-0 items-center gap-1.5 text-[12px] leading-[18px]">
      <Icon
        size={12}
        strokeWidth={status === 'success' ? 3 : 2.25}
        className={cn('shrink-0', status === 'running' && 'animate-spin')}
        style={{ color }}
        aria-hidden="true"
      />
      <span className="shrink-0 font-medium" style={{ color }}>{label}</span>
      <span className="shrink-0 text-[var(--text-dim)]" aria-hidden="true">·</span>
      <span className="min-w-0 flex-1 truncate font-normal text-[var(--text-muted)]">
        {title}
      </span>
    </div>
  );
}

/**
 * The facts about the call, listed apart from the log body. A reader checking
 * which page was previewed at which viewport should not have to read a
 * paragraph to find out.
 */
function MetaCards({ rows }: { rows: MetaRow[] }) {
  const { t } = useT();
  return (
    <dl
      className="m-0 grid gap-1.5"
      style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(136px, 1fr))' }}
    >
      {rows.map((row) => (
        <div
          key={row.label}
          className="group/meta flex min-w-0 flex-col gap-[2px] rounded-[7px] border border-[#242424] bg-[var(--bg-base,#141414)] px-2.5 py-[7px]"
        >
          <dt className="text-[9.5px] font-semibold uppercase tracking-[0.08em] text-[var(--text-dim)]">
            {row.label}
          </dt>
          <dd className="m-0 flex min-w-0 items-center gap-1.5">
            <span
              className="min-w-0 flex-1 truncate text-[12.5px] leading-[17px] text-[var(--text-body)]"
              title={row.value}
            >
              {row.value}
            </span>
            <CopyButton
              value={row.value}
              label={t('chat.toolResult.copyField', { field: row.label.toLowerCase() })}
              className="opacity-0 group-hover/meta:opacity-100 focus-visible:opacity-100"
            />
          </dd>
        </div>
      ))}
    </dl>
  );
}

/**
 * Copy affordance shared by paths, ids and the JSON body. An id a reader needs
 * for the next call should never have to be retyped from a log line.
 */
function CopyButton({
  value,
  label,
  text,
  className,
}: {
  value: string;
  label: string;
  /** Render the label beside the glyph, for a standalone control. */
  text?: string;
  className?: string;
}) {
  const { t } = useT();
  const [copied, setCopied] = React.useState(false);
  const timer = React.useRef<number | undefined>(undefined);
  React.useEffect(() => () => window.clearTimeout(timer.current), []);

  const copy = React.useCallback((e: React.MouseEvent) => {
    e.stopPropagation();
    navigator.clipboard?.writeText(value).then(
      () => {
        setCopied(true);
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => setCopied(false), 1400);
      },
      () => {},
    );
  }, [value]);

  return (
    <button
      type="button"
      onClick={copy}
      title={copied ? t('common.copied') : label}
      aria-label={copied ? t('common.copied') : label}
      className={cn(
        'inline-flex shrink-0 items-center gap-1 bg-transparent p-0 transition-opacity',
        text && 'text-[10px] font-semibold uppercase tracking-[0.08em] text-[var(--text-dim)] hover:text-[var(--text-muted)]',
        className,
      )}
    >
      {copied
        ? <Check size={12} style={{ color: SUCCESS }} />
        : <Copy size={12} className={text ? undefined : 'text-[var(--text-dim)]'} />}
      {text && (copied ? t('common.copied') : text)}
    </button>
  );
}

/** The touched file or address, in a code block with a copy affordance. */
function PathBlock({ path }: { path: string }) {
  const { t } = useT();
  return (
    <div className="group/path flex items-start gap-2 rounded-[6px] border border-[#2b2b2b] bg-[var(--bg-base,#141414)] px-2.5 py-1.5">
      <code className="min-w-0 flex-1 break-all font-mono text-[11.5px] leading-[17px] text-[var(--text-muted)]">
        {path}
      </code>
      <CopyButton
        value={path}
        label={t('chat.toolResult.copyPath')}
        className="mt-[1px] opacity-0 group-hover/path:opacity-100 focus-visible:opacity-100"
      />
    </div>
  );
}

/**
 * The images a tool answered with, shown as centred thumbnails.
 *
 * Deliberately a THUMBNAIL, not a full-width preview: the tool card is a
 * compact disclosure, and a capture blown up to the pane width pushed the
 * result text off screen. Click opens it full size in the lightbox.
 *
 * Any source that fails to load (a workspace path the serve endpoint does not
 * have, an expired data URL) drops itself silently, so the pane falls back to
 * the text-only layout rather than showing a broken image.
 */
export function ToolResultImages({ images }: { images: ToolResultImage[] }) {
  const { t } = useT();
  const [failed, setFailed] = React.useState<Record<string, boolean>>({});
  const [lightbox, setLightbox] = React.useState<ToolResultImage | null>(null);
  const visible = images.filter((img) => !failed[img.url]);
  if (visible.length === 0) return null;
  return (
    <>
      <div className="flex flex-wrap items-start justify-center gap-3">
        {visible.map((img) => (
          <figure key={img.url} className="m-0 flex min-w-0 flex-col items-center gap-1">
            <button
              type="button"
              title={t('chat.toolResult.openFullSize')}
              onClick={(e) => { e.stopPropagation(); setLightbox(img); }}
              className="group/shot relative block overflow-hidden rounded-[8px] border border-[#2b2b2b] p-0"
            >
              <img
                src={img.url}
                alt={img.name}
                loading="lazy"
                onError={() => setFailed((f) => ({ ...f, [img.url]: true }))}
                /* Height-capped with auto width so the capture keeps its own
                   proportions. A fixed box letterboxed it with dead fill. */
                className="block h-[120px] w-auto max-w-full object-contain"
              />
              <span className="pointer-events-none absolute end-1.5 top-1.5 flex h-6 w-6 items-center justify-center rounded-[6px] bg-black/60 opacity-0 transition-opacity group-hover/shot:opacity-100">
                <Maximize2 size={12} className="text-white" />
              </span>
            </button>
            <figcaption className="max-w-[220px] truncate text-center text-[11px] leading-[16px] text-[var(--text-dim)]">
              {img.name}
            </figcaption>
          </figure>
        ))}
      </div>
      {lightbox && (
        <ImageLightbox src={lightbox.url} alt={lightbox.name} onClose={() => setLightbox(null)} />
      )}
    </>
  );
}

/** Collapsible section wrapper used by Details. */
export function Disclosure({
  label,
  defaultOpen = false,
  children,
}: {
  label: string;
  defaultOpen?: boolean;
  children: React.ReactNode;
}) {
  const [open, setOpen] = React.useState(defaultOpen);
  return (
    <div>
      <button
        type="button"
        onClick={(e) => { e.stopPropagation(); setOpen((o) => !o); }}
        aria-expanded={open}
        className="flex items-center gap-1 bg-transparent p-0 text-[10px] font-semibold uppercase tracking-[0.08em] text-[var(--text-dim)] transition-colors hover:text-[var(--text-muted)]"
      >
        <ChevronRight
          size={11}
          className={cn('shrink-0 transition-transform', open && 'rotate-90')}
        />
        {label}
      </button>
      {open && <div className="mt-1.5">{children}</div>}
    </div>
  );
}

export interface ToolResultPaneProps {
  tool: SummarizeInput;
  /** Result body already clipped for display by the caller. */
  displayText: string | null;
  images: ToolResultImage[];
  /** Renders workspace paths inside plain text as clickable links. */
  renderText: (text: string) => React.ReactNode;
}

export function ToolResultPane({ tool, displayText, images, renderText }: ToolResultPaneProps) {
  const { t } = useT();
  const view = React.useMemo(() => summarizeToolResult(tool), [tool]);
  const isError = view.status === 'error';
  const liveOutput = view.status === 'running' && !!displayText;
  // The summariser clears `text` when the summary line already said everything,
  // so Details never renders the same sentence a second time.
  const detailText = view.text ? displayText : null;
  const hasDetails = view.json !== undefined || !!detailText;

  // Code view when the body IS a file: either the path names a language, or
  // the body arrived with a line-number gutter, which only file reads do.
  const language = languageForPath(view.path);
  const isCode = !!detailText && (!!language || stripLineNumbers(detailText) !== undefined);

  return (
    <div className="space-y-2.5">
      <StatusHeader status={view.status} title={view.title} />

      {view.path && (
        <div className="space-y-1">
          <SectionLabel>{view.action === 'preview' || /^https?:/i.test(view.path) ? t('chat.toolResult.address') : t('chat.toolResult.file')}</SectionLabel>
          <PathBlock path={view.path} />
        </div>
      )}

      {view.meta.length > 0 && <MetaCards rows={view.meta} />}

      {view.summary && !liveOutput && (
        <div className="space-y-1">
          <SectionLabel tone={isError ? 'error' : undefined}>
            {isError ? t('common.error') : t('chat.toolResult.summary')}
          </SectionLabel>
          <p
            className="m-0 break-words text-[11.5px] leading-[17px]"
            style={{ color: isError ? 'color-mix(in oklch, ' + ERROR + ' 80%, white)' : 'var(--text-muted)' }}
          >
            {renderText(view.summary)}
          </p>
        </div>
      )}

      {images.length > 0 && <ToolResultImages images={images} />}

      {liveOutput && (
        <div className="space-y-1">
          <SectionLabel>{t('chat.toolResult.liveOutput')}</SectionLabel>
          <pre className="m-0 max-h-64 overflow-auto whitespace-pre-wrap break-words text-[11px] leading-[17px] text-[var(--text-muted)]">
            {displayText}
          </pre>
        </div>
      )}

      {hasDetails && !liveOutput && (
        <Disclosure label={t('chat.toolResult.details')}>
          {view.json !== undefined ? (
            <div className="space-y-1.5">
              <div className="flex items-center justify-end gap-3">
                {/* The server cut the body off, so say so rather than letting
                    the reader assume these are all the fields there were. */}
                {view.jsonTruncated && (
                  <span className="me-auto text-[10.5px] leading-[15px] text-[var(--text-dim)]">
                    {t('chat.toolResult.responseCutOff')}
                  </span>
                )}
                {view.jsonTruncated && displayText && (
                  <CopyButton value={displayText} label={t('chat.toolResult.copyRawResponse')} text={t('chat.toolResult.copyRaw')} />
                )}
                <CopyButton
                  value={JSON.stringify(view.json, null, 2)}
                  label={t('chat.toolResult.copyJson')}
                  text={t('chat.toolResult.copyJson')}
                />
              </div>
              <JsonTree data={view.json} />
            </div>
          ) : (
            <div className="space-y-1.5">
              <div className="flex justify-end">
                <CopyButton value={codeForCopy(detailText || '')} label={t('chat.toolResult.copyOutput')} text={t('common.copy')} />
              </div>
              {/* File content gets a real code view; logs and prose keep the
                  plain block, where workspace paths stay clickable. */}
              {isCode ? (
                <CodeBlock text={detailText || ''} language={language} />
              ) : (
                <pre className={cn(
                  'm-0 max-h-[220px] overflow-y-auto whitespace-pre-wrap break-all font-mono text-[12px] leading-[18px]',
                  isError ? 'text-red-400/80' : 'text-[var(--text-muted)]',
                )}>
                  {renderText(detailText || '')}
                </pre>
              )}
            </div>
          )}
        </Disclosure>
      )}
    </div>
  );
}
