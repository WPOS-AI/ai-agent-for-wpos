import * as React from 'react';
/* Load cherry-markdown.min.css via a <link> tag pointing at the `?url`
   import. Vite's normal CSS import would extract this through its CSS
   pipeline and lose the relative `./fonts/...` URL anchor that the
   icon font @font-face needs. As a <link>, the browser resolves those
   relative URLs against the CSS file's served location, so the fonts
   load from `/node_modules/cherry-markdown/dist/fonts/...` directly. */
import cherryCssUrl from 'cherry-markdown/dist/cherry-markdown.min.css?url';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

/**
 * React wrapper around Tencent's cherry-markdown editor.
 *
 * Used by SkillViewerPanel for SKILL.md (and any other *.md file) so
 * the user sees rendered markdown in view mode and gets a split
 * editor+preview in edit mode.
 *
 * - Cherry instance is created ONCE on mount and updated via its
 *   imperative API (`setValue`, `switchModel`). Re-creating it on every
 *   prop change would lose cursor position.
 * - Locale forced to `en_US` (Cherry defaults to Simplified Chinese).
 * - Theme set to dark via `themeSettings.mainTheme`.
 */

export type CherryMode = 'preview' | 'edit';

interface CherryMarkdownEditorProps {
  value: string;
  onChange?: (markdown: string) => void;
  mode: CherryMode;
  className?: string;
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type CherryInstance = any;

/* Edit uses `editOnly` (single full-width editor), NOT `edit&preview`: the
   skill viewer lives in the narrow right panel, where the side-by-side
   editor+preview split renders two unusably-cramped ~165px panes ("both
   pages"). A single editor uses the full width; the rendered doc is one
   click away via Save → view. */
function modeToDefaultModel(mode: CherryMode): 'previewOnly' | 'editOnly' {
  return mode === 'preview' ? 'previewOnly' : 'editOnly';
}

/* Inject cherry's stylesheet exactly once. Idempotent via a known id.
   The href has to be an ABSOLUTE URL on the Vite origin — `?url`
   imports return a path like `/node_modules/...` which, when used on
   a <link>, resolves against the WP admin's origin (cloudflare tunnel
   #1), not Vite's origin (cloudflare tunnel #2). Browser then 404s
   the CSS, the @font-face never registers, and toolbar icons go
   missing. Anchor the URL against `import.meta.url` (which IS on
   Vite's origin) so the <link> points at the right host. */
const CHERRY_LINK_ID = 'ewb-cherry-css';
function ensureCherryCss() {
  if (typeof document === 'undefined') return;
  if (document.getElementById(CHERRY_LINK_ID)) return;
  const link = document.createElement('link');
  link.id = CHERRY_LINK_ID;
  link.rel = 'stylesheet';
  /* `import.meta.url` is this module's served URL — on Vite's origin
     in dev, on the plugin asset path in prod. Either way we resolve
     `cherryCssUrl` against it to get a same-origin absolute URL. */
  try {
    link.href = new URL(cherryCssUrl, import.meta.url).href;
  } catch {
    link.href = cherryCssUrl; // best-effort fallback
  }
  document.head.appendChild(link);
}

/* Cherry is ~7 MB unminified — most of what chat.js used to weigh — and only
   the skill viewer needs it. A static import made every Command Center open
   download and parse it before the composer was usable, so it is fetched as
   its own chunk the first time an editor mounts. One shared promise: two
   editors mounting together trigger a single fetch. */
let cherryModule: Promise<new (opts: object) => CherryInstance> | null = null;
export function loadCherry() {
  if (!cherryModule) {
    cherryModule = import('cherry-markdown/dist/cherry-markdown.core.js').then((m) => m.default).catch((err) => {
      cherryModule = null; // let the next mount retry rather than caching the failure
      throw err;
    });
  }
  return cherryModule;
}

/* Warm the editor chunk + CSS in the background once the Skills tab is open,
   so the first "See details"/Edit doesn't sit on "Loading editor…" while
   ~5 MB downloads. Idle-scheduled so it never competes with the list fetch. */
export function prefetchCherry() {
  const run = () => { ensureCherryCss(); loadCherry().catch(() => {}); };
  const ric = (window as unknown as { requestIdleCallback?: (cb: () => void, o?: { timeout: number }) => number }).requestIdleCallback;
  if (ric) ric(run, { timeout: 2000 }); else setTimeout(run, 300);
}

export function CherryMarkdownEditor({ value, onChange, mode, className }: CherryMarkdownEditorProps) {
  const hostRef = React.useRef<HTMLDivElement | null>(null);
  const cherryRef = React.useRef<CherryInstance | null>(null);
  const { t } = useT();
  const onChangeRef = React.useRef(onChange);
  React.useEffect(() => { onChangeRef.current = onChange; }, [onChange]);

  /* Latest props, read when the lazily-loaded editor is finally built — by
     then the user may have changed the value or mode it was opened with. */
  const valueRef = React.useRef(value);
  valueRef.current = value;
  const modeRef = React.useRef(mode);
  modeRef.current = mode;

  /* The editor chunk is ~1.6 MB gzipped: say so while it loads, and offer a
     retry if it fails (loadCherry() drops a failed promise, so Retry really
     fetches again). `attempt` re-runs the mount effect. */
  const [status, setStatus] = React.useState<'loading' | 'ready' | 'error'>('loading');
  const [attempt, setAttempt] = React.useState(0);

  React.useEffect(() => {
    if (!hostRef.current) return;
    ensureCherryCss();
    let cancelled = false;
    let cherry: CherryInstance | null = null;
    setStatus('loading');
    loadCherry().then((Cherry) => {
      if (cancelled || !hostRef.current) return;
      cherry = new Cherry({
        el: hostRef.current,
        value: valueRef.current,
        locale: 'en_US',
        editor: {
          defaultModel: modeToDefaultModel(modeRef.current),
          height: '100%',
        },
        callback: {
          afterChange: (md: string) => {
            if (onChangeRef.current) onChangeRef.current(md);
          },
        },
        themeSettings: {
          themeList: [
            { className: 'default', label: translate('docs.editor.themeDefault') },
            { className: 'dark', label: translate('docs.editor.themeDark') },
          ],
          mainTheme: 'dark',
          codeBlockTheme: 'dark',
          inlineCodeTheme: 'red',
        },
      });
      cherryRef.current = cherry;
      setStatus('ready');
    }).catch((err) => {
      if (cancelled) return;
      console.error('[WPOS] markdown editor failed to load', err);
      setStatus('error');
    });
    return () => {
      cancelled = true;
      try { cherry?.destroy?.(); } catch { /* swallow */ }
      cherryRef.current = null;
    };
    /* eslint-disable-next-line react-hooks/exhaustive-deps */
  }, [attempt]);

  React.useEffect(() => {
    const cherry = cherryRef.current;
    if (!cherry) return;
    const current = typeof cherry.getMarkdown === 'function'
      ? cherry.getMarkdown()
      : cherry.getValue?.();
    if (current !== value) {
      try { cherry.setValue?.(value); } catch { /* noop */ }
    }
  }, [value]);

  React.useEffect(() => {
    const cherry = cherryRef.current;
    if (!cherry) return;
    const next = modeToDefaultModel(mode);
    try { cherry.switchModel?.(next); } catch { /* noop */ }
  }, [mode]);

  /* Cherry owns the host div's children, so the status overlay is a sibling
     in a wrapper rather than something React renders inside the host. */
  return (
    <div style={{ flex: 1, minHeight: 0, display: 'flex', flexDirection: 'column', position: 'relative' }}>
      <div
        ref={hostRef}
        className={className}
        style={{
          flex: 1,
          minHeight: 0,
          display: 'flex',
          flexDirection: 'column',
        }}
      />
      {status !== 'ready' && (
        <div
          role={status === 'error' ? 'alert' : 'status'}
          className="absolute inset-0 flex flex-col items-center justify-center gap-3 text-[13px] text-[var(--text-muted)]"
        >
          {status === 'loading' ? (
            <span>{t('docs.editor.loading')}</span>
          ) : (
            <>
              <span>{t('docs.editor.loadFailed')}</span>
              <button
                type="button"
                onClick={() => setAttempt((n) => n + 1)}
                className="rounded-md border border-[var(--border-input)] px-3 py-1.5 text-[var(--text-primary)]"
              >
                {t('common.retry')}
              </button>
            </>
          )}
        </div>
      )}
    </div>
  );
}
