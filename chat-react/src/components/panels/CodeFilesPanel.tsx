import * as React from 'react';
import { CookingLoader } from './CookingLoader';
import { useT } from '../../i18n/react';
import { REST_NS_V1 } from '../../constants/legacyProtocol';

/**
 * Code-files browser — body of the "Code" tab in the right panel.
 *
 * Lists project source files grouped by extension (.php, .css, .js, .ts,
 * .tsx, .json, .md). Pulls from the plugin REST endpoint
 * `/wp-json/wpcursor/v1/code-files` when available; if the endpoint
 * returns 404 or fails, falls back to an empty state with a friendly
 * message. (Backend endpoint can be added in a follow-up.)
 */

interface CodeFile {
  path: string;            // path relative to plugin root
  ext: string;             // extension without dot (lowercased)
  size?: number;           // bytes (optional — may be omitted by server)
}

const TEXT_PRIMARY = 'var(--text-muted)';
const TEXT_DIM = 'var(--G1-DM)';
const TEXT_SOFT = 'var(--text-placeholder)';
const PILL_BG = 'var(--border-composer)';
const ROW_HOVER = 'var(--surface-composer)';
const DIVIDER = 'var(--bg-elevated)';

/* Friendly extension → display label / accent. Keeps the visual hierarchy
   consistent with the rest of the right panel (Geist 13/16, dim grays). */
const EXT_META: Record<string, { label: string; color: string }> = {
  php:  { label: 'PHP',          color: 'var(--syn-keyword)' },
  css:  { label: 'CSS',          color: 'var(--syn-variable)' },
  js:   { label: 'JS',           color: 'var(--syn-function)' },
  ts:   { label: 'TS',           color: '#5DA9DC' },
  tsx:  { label: 'TSX',          color: '#5DA9DC' },
  jsx:  { label: 'JSX',          color: 'var(--syn-function)' },
  json: { label: 'JSON',         color: 'var(--syn-type)' },
  md:   { label: 'Markdown',     color: 'var(--text-muted)' },
  html: { label: 'HTML',         color: 'var(--syn-string)' },
  scss: { label: 'SCSS',         color: '#E08FB1' },
};

function extLabel(ext: string) {
  return EXT_META[ext]?.label ?? ext.toUpperCase();
}
function extColor(ext: string) {
  return EXT_META[ext]?.color ?? TEXT_DIM;
}

function formatSize(bytes?: number) {
  if (bytes === undefined) return '';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

function useCodeFiles() {
  const [files, setFiles] = React.useState<CodeFile[] | null>(null);
  const [error, setError] = React.useState<string | null>(null);

  React.useEffect(() => {
    let cancelled = false;
    const config = window.wposConfig ?? window.wpchatNext;
    const root = config?.siteUrl ?? '';
    const url = `${root}/wp-json/${REST_NS_V1}/code-files`;
    const headers: Record<string, string> = {};
    if (config?.nonce) headers['X-WP-Nonce'] = config.nonce;

    fetch(url, { credentials: 'same-origin', headers })
      .then((r) => (r.ok ? r.json() : Promise.reject(new Error(`HTTP ${r.status}`))))
      .then((data) => {
        if (cancelled) return;
        if (Array.isArray(data)) setFiles(data as CodeFile[]);
        else setFiles([]);
      })
      .catch((e) => {
        if (cancelled) return;
        setFiles([]);
        setError(e?.message ?? 'Failed to load files');
      });

    return () => {
      cancelled = true;
    };
  }, []);

  return { files, error };
}

export function CodeFilesPanel() {
  const { t } = useT();
  const { files } = useCodeFiles();

  /* Group by extension for the section headers (PHP / CSS / JS / …).
     Within each group, sort by path for stable, scannable lists. The
     panel's search box was relocated to the Library tab so it works as
     a global file search across Media / Files / Docs there. */
  const grouped = React.useMemo(() => {
    if (!files) return null;
    const map = new Map<string, CodeFile[]>();
    for (const f of files) {
      const arr = map.get(f.ext) ?? [];
      arr.push(f);
      map.set(f.ext, arr);
    }
    for (const arr of map.values()) arr.sort((a, b) => a.path.localeCompare(b.path));
    /* Stable order across renders — sort groups by the friendly label. */
    return Array.from(map.entries()).sort(([a], [b]) =>
      extLabel(a).localeCompare(extLabel(b)),
    );
  }, [files]);

  // Loading state — shared cooking-loader visual (Figma 5227:17519).
  if (files === null) {
    return <CookingLoader className="h-full" />;
  }

  return (
    <div className="flex flex-col h-full" style={{ backgroundColor: 'var(--surface-canvas)' }}>
      {/* List body — the search box used to live above this; it now lives
          in the Library tab as a global file search. */}
      <div className="flex-1 min-h-0 overflow-y-auto" style={{ padding: '8px 4px 16px 4px' }}>
        {grouped && grouped.length === 0 && (
          <div
            className="flex flex-col items-center justify-center text-center px-6 py-16 gap-1"
            style={{ height: '100%' }}
          >
            <p
              style={{
                fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
                fontWeight: 500,
                fontSize: 14,
                lineHeight: '20px',
                color: TEXT_PRIMARY,
              }}
            >
              {t('code.files.emptyTitle')}
            </p>
            <p
              style={{
                fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
                fontWeight: 400,
                fontSize: 12,
                lineHeight: '18px',
                color: TEXT_SOFT,
              }}
            >
              {t('code.files.emptyBody')}
            </p>
          </div>
        )}

        {grouped?.map(([ext, list]) => (
          <div key={ext} style={{ marginBottom: 14 }}>
            {/* Group header — extension chip + count */}
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 8,
                padding: '6px 12px 4px 12px',
              }}
            >
              <span
                style={{
                  display: 'inline-flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  height: 20,
                  padding: '0 8px',
                  borderRadius: 4,
                  backgroundColor: PILL_BG,
                  fontFamily: 'JetBrains Mono, Geist Mono, monospace',
                  fontWeight: 500,
                  fontSize: 11,
                  lineHeight: '14px',
                  color: extColor(ext),
                }}
              >
                {extLabel(ext)}
              </span>
              <span
                style={{
                  fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
                  fontSize: 12,
                  lineHeight: '16px',
                  color: TEXT_SOFT,
                }}
              >
                {t('code.files.fileCount', { count: list.length })}
              </span>
            </div>

            {/* Rows — file path + size, hover = var(--surface-composer) bg. */}
            {list.map((f) => (
              <FileRow key={f.path} file={f} />
            ))}
          </div>
        ))}
      </div>
    </div>
  );
}

function FileRow({ file }: { file: CodeFile }) {
  const [hover, setHover] = React.useState(false);
  return (
    <div
      onMouseEnter={() => setHover(true)}
      onMouseLeave={() => setHover(false)}
      style={{
        display: 'flex',
        alignItems: 'center',
        gap: 10,
        padding: '6px 12px',
        borderRadius: 4,
        cursor: 'pointer',
        backgroundColor: hover ? ROW_HOVER : 'transparent',
        transition: 'background-color 80ms',
      }}
    >
      <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
        <path
          d="M8.16667 1.75H4.55C3.56991 1.75 3.07986 1.75 2.70552 1.94074C2.37623 2.10852 2.10852 2.37623 1.94074 2.70552C1.75 3.07986 1.75 3.56991 1.75 4.55V9.45C1.75 10.4301 1.75 10.9201 1.94074 11.2945C2.10852 11.6238 2.37623 11.8915 2.70552 12.0593C3.07986 12.25 3.56991 12.25 4.55 12.25H9.45C10.4301 12.25 10.9201 12.25 11.2945 12.0593C11.6238 11.8915 11.8915 11.6238 12.0593 11.2945C12.25 10.9201 12.25 10.4301 12.25 9.45V5.83333M8.16667 1.75L12.25 5.83333M8.16667 1.75V4.55C8.16667 4.94337 8.16667 5.14005 8.24322 5.29032C8.31055 5.42252 8.41789 5.52985 8.55009 5.59719C8.70035 5.67373 8.89703 5.67373 9.29039 5.67373H12.25"
          stroke={TEXT_SOFT}
          strokeWidth="1.3"
          strokeLinecap="round"
          strokeLinejoin="round"
        />
      </svg>
      <span
        style={{
          flex: 1,
          minWidth: 0,
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
          fontWeight: 500,
          fontSize: 13,
          lineHeight: '16px',
          color: TEXT_PRIMARY,
          whiteSpace: 'nowrap',
          overflow: 'hidden',
          textOverflow: 'ellipsis',
        }}
        title={file.path}
      >
        {file.path}
      </span>
      {file.size !== undefined && (
        <span
          style={{
            flexShrink: 0,
            fontFamily: 'JetBrains Mono, Geist Mono, monospace',
            fontSize: 11,
            lineHeight: '14px',
            color: TEXT_SOFT,
          }}
        >
          {formatSize(file.size)}
        </span>
      )}
    </div>
  );
}
