import * as React from 'react';
import { Loader2, Download, Copy, File } from 'lucide-react';
import { workspaceApi, type WorkspaceFileNode } from '../services/api';
import { useChat } from '../context/ChatContext';
import { useT } from '../i18n/react';

const DEMO_MODE = !!(window as any).__EWB_DEMO__;

/** Build a serve URL for a workspace file */
function getFileUrl(filePath: string): string {
  const config = (window as any).wposConfig ?? (window as any).wpchatNext;
  if (!config?.apiUrl || !config?.siteId) return '';
  return `${config.apiUrl}/upload/serve/${config.siteId}/${encodeURIComponent(filePath)}`;
}

/**
 * Library panel — full content area view (Figma node 2236:2803).
 *
 * Layout: centered serif "Library" title + 3-tab bar (Media / Files / Docs).
 * - Media: image grid (150x150 thumbnails)
 * - Files: workspace file tree
 * - Docs: document card list (238x86)
 */

type LibraryTab = 'media' | 'files' | 'docs';

/* ── Figma icon sizes ── */
function DownloadIcon() {
  return <Download size={14} style={{ color: 'var(--text-body)' }} />;
}
function CopyIcon() {
  return <Copy size={14} style={{ color: 'var(--text-body)' }} />;
}

/* ── File type helpers ── */
const IMAGE_TYPES = /^image\//;
const VIDEO_TYPES = /^video\//;
const DOC_TYPES = /\.(pdf|doc|docx|txt|rtf|odt|xls|xlsx|csv|ppt|pptx|md|html|json)$/i;
const DOC_MIME = /^application\/(pdf|msword|vnd\.openxmlformats|vnd\.ms-|rtf|json)|^text\/(plain|csv|markdown|html)/;

function isMediaFile(node: WorkspaceFileNode): boolean {
  if (node.type === 'directory') return false;
  if (node.mimeType && (IMAGE_TYPES.test(node.mimeType) || VIDEO_TYPES.test(node.mimeType))) return true;
  return /\.(jpg|jpeg|png|gif|webp|svg|mp4|webm|mov|avi)$/i.test(node.name);
}

function isDocFile(node: WorkspaceFileNode): boolean {
  if (node.type === 'directory') return false;
  if (node.mimeType && DOC_MIME.test(node.mimeType)) return true;
  return DOC_TYPES.test(node.name);
}

function getFileExtension(name: string): string {
  const dot = name.lastIndexOf('.');
  return dot >= 0 ? name.substring(dot + 1).toUpperCase() : '';
}

function formatFileSize(bytes?: number): string {
  if (!bytes) return '';
  if (bytes < 1024) return `${bytes}b`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)}kb`;
  return `${(bytes / (1024 * 1024)).toFixed(1)}mb`;
}

function flattenFiles(nodes: WorkspaceFileNode[]): WorkspaceFileNode[] {
  const result: WorkspaceFileNode[] = [];
  for (const n of nodes) {
    if (n.type === 'file') result.push(n);
    if (n.children) result.push(...flattenFiles(n.children));
  }
  return result;
}

/* ── Main component ── */
export function LibraryPanel() {
  const { t } = useT();
  const [activeTab, setActiveTab] = React.useState<LibraryTab>('media');
  const [files, setFiles] = React.useState<WorkspaceFileNode[]>([]);
  const [isLoading, setIsLoading] = React.useState(!DEMO_MODE);
  const [hasLoaded, setHasLoaded] = React.useState(DEMO_MODE);
  const [searchQuery, setSearchQuery] = React.useState('');

  React.useEffect(() => {
    if (hasLoaded) return;
    setHasLoaded(true);
    setIsLoading(true);
    workspaceApi.listFiles()
      .then((result) => {
        const filtered = (result.tree || []).filter((n) => !n.name.startsWith('.'));
        setFiles(filtered);
      })
      .catch(() => { })
      .finally(() => setIsLoading(false));
  }, [hasLoaded]);

  const allFlat = React.useMemo(() => flattenFiles(files), [files]);
  /* Search predicate — case-insensitive match on file name or path. The
     same predicate filters all three tabs (Media / Files / Docs) so the
     search field works as a global filter. */
  const matchesSearch = React.useCallback(
    (n: WorkspaceFileNode) => {
      const q = searchQuery.trim().toLowerCase();
      if (!q) return true;
      return (
        n.name.toLowerCase().includes(q) ||
        (n.path?.toLowerCase().includes(q) ?? false)
      );
    },
    [searchQuery],
  );
  const mediaFiles = React.useMemo(
    () => allFlat.filter(isMediaFile).filter(matchesSearch),
    [allFlat, matchesSearch],
  );
  const docFiles = React.useMemo(
    () => allFlat.filter(isDocFile).filter(matchesSearch),
    [allFlat, matchesSearch],
  );
  /* Files tree is hierarchical — for search, fall back to a flat filtered
     list (the FilesTree component keeps its tree rendering when no query
     is set). */
  const allFilesFiltered = React.useMemo(
    () => allFlat.filter(matchesSearch),
    [allFlat, matchesSearch],
  );

  const tabs: { key: LibraryTab; label: string }[] = [
    { key: 'media', label: t('shell.library.tabMedia') },
    { key: 'files', label: t('shell.library.tabFiles') },
    { key: 'docs', label: t('shell.library.tabDocs') },
  ];

  return (
    // Outer container is now NOT scrollable. Header (title + tab bar) is
    // shrink-0 above; the inner content area has its own overflow-y-auto so
    // long file lists scroll while the navigation stays put. Previously the
    // whole pane scrolled, which made the title + tabs disappear once a user
    // scrolled into the file list — they perceived that as "Library stops
    // showing content" because they lost the way back to other tabs.
    <div className="h-full flex flex-col items-center" style={{ scrollbarGutter: 'stable' }}>
      {/* Fixed-width centered column — prevents layout shift when switching tabs */}
      <div className="shrink-0 flex flex-col items-center pt-[100px]" style={{ width: 700, maxWidth: '100%', paddingInlineStart: 20, paddingInlineEnd: 20 }}>
        {/* Title — Figma: Hedvig Letters Serif Regular 36px var(--text-primary) */}
        <h1
          className="shrink-0 leading-[normal] font-normal"
          style={{ fontFamily: 'var(--font-serif)', color: 'var(--text-primary)', fontSize: 36 }}
        >
          {t('shell.library.title')}
        </h1>

        {/* Tab bar — Figma: 394x45, bg var(--bg-panel), rounded 12px, mt 44px */}
        <div
          className="shrink-0 mt-[44px] flex items-center relative"
          style={{
            width: 394,
            maxWidth: '100%',
            height: 45,
            background: 'var(--bg-panel)',
            borderRadius: 12,
            padding: 4,
          }}
        >
          {tabs.map((tab) => {
            const isActive = activeTab === tab.key;
            return (
              <div
                key={tab.key}
                onClick={() => setActiveTab(tab.key)}
                className="flex-1 flex items-center justify-center cursor-pointer relative z-[1]"
                style={{
                  height: 37,
                  borderRadius: 8,
                  background: isActive ? 'var(--surface-composer)' : 'transparent',
                  fontFamily: '"Inter Tight", var(--font-content)',
                  fontSize: 16,
                  fontWeight: 500,
                  color: isActive ? 'var(--text-body)' : '#808080',
                  transition: 'background 0.2s, color 0.2s',
                }}
              >
                {tab.label}
              </div>
            );
          })}
        </div>

        {/* Search box — moved here from the Code tab. Filters all three
            Library tabs (Media / Files / Docs) as a global query.
            22px gap below the tab pill mirrors the existing 50px content
            top-margin while keeping the search visually attached to the
            tab navigation. */}
        <div
          style={{
            marginTop: 22,
            width: 394,
            maxWidth: '100%',
            display: 'flex',
            alignItems: 'center',
            gap: 6,
            height: 36,
            padding: '0 12px',
            borderRadius: 8,
            backgroundColor: 'var(--bg-panel)',
            border: '1px solid var(--border-composer)',
          }}
        >
          <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
            <path
              d="M12.25 12.25L9.7125 9.7125M11.0833 6.41667C11.0833 8.994 8.994 11.0833 6.41667 11.0833C3.83934 11.0833 1.75 8.994 1.75 6.41667C1.75 3.83934 3.83934 1.75 6.41667 1.75C8.994 1.75 11.0833 3.83934 11.0833 6.41667Z"
              stroke="var(--text-placeholder)"
              strokeWidth="1.3"
              strokeLinecap="round"
              strokeLinejoin="round"
            />
          </svg>
          <input
            type="text"
            value={searchQuery}
            onChange={(e) => setSearchQuery(e.target.value)}
            placeholder={t('shell.library.searchPlaceholder')}
            style={{
              flex: 1,
              minWidth: 0,
              fontFamily: '"Inter Tight", var(--font-content)',
              fontWeight: 500,
              fontSize: 14,
              lineHeight: '18px',
              color: 'var(--text-body)',
            }}
          />
        </div>
      </div>

      {/* Scrollable content — flex:1 + min-h-0 lets it claim remaining height
          and scroll independently of the pinned header above. */}
      <div className="flex-1 min-h-0 w-full overflow-y-auto settings-overlay-scroll flex justify-center">
        <div className="shrink-0 mt-[50px] pb-[100px]" style={{ width: 700, maxWidth: '100%' }}>
          {isLoading ? (
            <div className="flex items-center justify-center gap-2 py-12 text-[14px]" style={{ color: '#808080' }}>
              <Loader2 size={16} className="animate-spin" />
              {t('shell.library.loadingFiles')}
            </div>
          ) : (
            <>
              {activeTab === 'media' && <MediaGrid files={mediaFiles} />}
              {activeTab === 'files' && (
                /* While searching, render the flat filtered list — file
                   matches surface without forcing the user to expand every
                   folder. FilesTree iterates `files.map(<FileRow>)` so a
                   pre-flattened array renders fine; FileRow handles both
                   file and directory nodes. With no query, fall back to
                   the hierarchical tree as before. */
                <FilesTree files={searchQuery.trim() ? allFilesFiltered : files} />
              )}
              {activeTab === 'docs' && <DocsGrid files={docFiles} />}
            </>
          )}
        </div>
      </div>
    </div >
  );
}

/* ── Media Grid — Figma: 128x128 cards, 5 columns, gap 15px ── */
function MediaGrid({ files }: { files: WorkspaceFileNode[] }) {
  const { t } = useT();
  if (files.length === 0) {
    return (
      <div className="flex flex-col items-center justify-center py-16 gap-3">
        {/* Document icon — same as chat file attachment (55x70, folded corner) */}
        <div className="shrink-0 relative flex items-end justify-center" style={{ width: 55, height: 70 }}>
          <svg width="55" height="70" viewBox="0 0 55 70" fill="none" className="absolute inset-0">
            <path d="M0 4C0 1.79 1.79 0 4 0H35L55 20V66C55 68.21 53.21 70 51 70H4C1.79 70 0 68.21 0 66V4Z" fill="var(--border-composer)"/>
            <path d="M35 0L55 20H39C36.79 20 35 18.21 35 16V0Z" fill="#636363"/>
          </svg>
          <span
            className="relative text-[13px] font-semibold pb-[14px]"
            style={{ fontFamily: '"Reddit Sans", var(--font-content)', color: 'var(--text-primary)' }}
          >
            IMG
          </span>
        </div>
        <p className="text-[15px] font-normal" style={{ fontFamily: '"Inter Tight", var(--font-content)', color: '#808080' }}>
          {t('shell.library.noMedia')}
        </p>
      </div>
    );
  }

  return (
    <div className="grid gap-x-[15px] gap-y-[15px]" style={{ gridTemplateColumns: 'repeat(5, 128px)', justifyContent: 'center' }}>
      {files.map((file) => (
        <MediaCard key={file.path} file={file} />
      ))}
    </div>
  );
}

function MediaCard({ file }: { file: WorkspaceFileNode }) {
  const [hovered, setHovered] = React.useState(false);
  const [imgError, setImgError] = React.useState(false);
  const ext = getFileExtension(file.name);
  const fileUrl = getFileUrl(file.path);
  const { openArtifactPreview } = useChat();
  const { t } = useT();

  return (
    <div
      className="relative cursor-pointer"
      style={{
        width: 128,
        height: 128,
        borderRadius: 14,
        background: 'var(--bg-panel)',
        border: '1px solid var(--border-input)',
        overflow: 'hidden',
      }}
      onMouseEnter={() => setHovered(true)}
      onMouseLeave={() => setHovered(false)}
      onClick={() => openArtifactPreview(file.path, { name: file.name, mimeType: file.mimeType })}
    >
      {/* Thumbnail */}
      {fileUrl && !imgError ? (
        <img
          src={fileUrl}
          alt={file.name}
          className="absolute inset-0 w-full h-full object-cover"
          onError={() => setImgError(true)}
          loading="lazy"
        />
      ) : (
        <div className="absolute inset-0 flex items-center justify-center">
          <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="#555" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round">
            <rect x="3" y="3" width="18" height="18" rx="2" />
            <circle cx="8.5" cy="8.5" r="1.5" />
            <path d="m21 15-5-5L5 21" />
          </svg>
        </div>
      )}

      {/* Hover overlay — badge + actions all appear on hover */}
      {hovered && (
        <>
          {/* Action buttons — Figma: 28px circle buttons, top-right */}
          <div className="absolute top-[10px] end-[10px] flex gap-[8px] z-[2]">
            <div
              role="button"
              tabIndex={0}
              className="flex items-center justify-center cursor-pointer"
              style={{ width: 28, height: 28, borderRadius: '50%', background: 'var(--overlay-close-bg)', boxShadow: '0 0 0 1px var(--overlay-chip-ring)', backdropFilter: 'blur(100px)', border: 'none', padding: 0 }}
              title={t('shell.library.copyUrl')}
              onClick={(e) => { e.stopPropagation(); if (fileUrl) navigator.clipboard.writeText(fileUrl); }}
              onKeyDown={(e) => { if (e.key === 'Enter') { e.stopPropagation(); if (fileUrl) navigator.clipboard.writeText(fileUrl); } }}
            >
              <CopyIcon />
            </div>
            <a
              href={fileUrl}
              download={file.name}
              className="flex items-center justify-center cursor-pointer"
              style={{ width: 28, height: 28, borderRadius: '50%', background: 'var(--overlay-close-bg)', boxShadow: '0 0 0 1px var(--overlay-chip-ring)', backdropFilter: 'blur(100px)', border: 'none', padding: 0, textDecoration: 'none' }}
              title={t('shell.library.download')}
              onClick={(e) => e.stopPropagation()}
            >
              <DownloadIcon />
            </a>
          </div>

          {/* File type badge — Figma: backdrop-blur, bg rgba(5,5,5,0.8), rounded 5px */}
          {ext && (
            <div
              className="absolute bottom-[10px] start-[10px] flex items-center justify-center px-[5px] py-px z-[1]"
              style={{
                borderRadius: 5,
                background: 'var(--overlay-chip-bg)',
                boxShadow: '0 0 0 1px var(--overlay-chip-ring)',
                backdropFilter: 'blur(100px)',
              }}
            >
              <span
                className="text-[16px] font-semibold leading-[normal]"
                style={{ fontFamily: '"Reddit Sans", var(--font-content)', color: 'var(--text-primary)' }}
              >
                {ext}
              </span>
            </div>
          )}
        </>
      )}
    </div>
  );
}

/* ── Files Tree — workspace file tree view ── */
function FilesTree({ files }: { files: WorkspaceFileNode[] }) {
  const { t } = useT();
  if (files.length === 0) {
    return (
      <div className="flex flex-col items-center justify-center py-16 gap-3">
        <div
          className="flex items-center justify-center"
          style={{ width: 64, height: 64, borderRadius: 14, background: 'var(--bg-panel)', border: '1px solid var(--border-input)' }}
        >
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#808080" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round">
            <path d="M4 20h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.93a2 2 0 0 1-1.66-.9l-.82-1.2A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13c0 1.1.9 2 2 2Z" />
          </svg>
        </div>
        <p className="text-[15px] font-normal" style={{ fontFamily: '"Inter Tight", var(--font-content)', color: '#808080' }}>
          {t('shell.library.noFiles')}
        </p>
        <p className="text-[13px] font-normal" style={{ fontFamily: '"Inter Tight", var(--font-content)', color: '#555' }}>
          {t('shell.library.noFilesHint')}
        </p>
      </div>
    );
  }

  return (
    <div className="flex flex-col gap-[6px]">
      {files.map((node) => (
        <FileRow key={node.path} node={node} depth={0} />
      ))}
    </div>
  );
}

function FileRow({ node, depth }: { node: WorkspaceFileNode; depth: number }) {
  const [isOpen, setIsOpen] = React.useState(false);
  const [hovered, setHovered] = React.useState(false);
  const isDir = node.type === 'directory';
  const fileUrl = !isDir ? getFileUrl(node.path) : '';
  const { openArtifactPreview } = useChat();
  const { t } = useT();

  return (
    <div>
      <div
        className="flex items-center gap-[10px] cursor-pointer rounded-[8px] hover:bg-[var(--surface-canvas)] transition-colors"
        style={{
          height: 38,
          paddingInlineStart: 12 + depth * 20,
          paddingInlineEnd: 12,
        }}
        onClick={() => {
          if (isDir) setIsOpen(!isOpen);
          else openArtifactPreview(node.path, { name: node.name, mimeType: node.mimeType });
        }}
        onMouseEnter={() => setHovered(true)}
        onMouseLeave={() => setHovered(false)}
      >
        {isDir ? (
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#808080" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round">
            <path d="M4 20h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.93a2 2 0 0 1-1.66-.9l-.82-1.2A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13c0 1.1.9 2 2 2Z" />
          </svg>
        ) : (
          <File size={18} style={{ color: '#666' }} className="shrink-0" />
        )}
        <span
          className="flex-1 truncate text-[15px] font-normal leading-[normal]"
          style={{ fontFamily: '"Inter Tight", var(--font-content)', color: isDir ? 'var(--text-body)' : 'var(--text-body)' }}
        >
          {node.name}
        </span>
        {!isDir && hovered && fileUrl && (
          <div className="shrink-0 flex items-center gap-[6px]" onClick={(e) => e.stopPropagation()}>
            <button
              type="button"
              className="flex items-center justify-center cursor-pointer hover:bg-[var(--surface-hover)] rounded-[6px]"
              style={{ width: 26, height: 26, background: 'transparent', border: 'none', padding: 0 }}
              title={t('shell.library.copyUrl')}
              onClick={(e) => { e.stopPropagation(); navigator.clipboard.writeText(fileUrl); }}
            >
              <Copy size={14} style={{ color: 'var(--text-body)' }} />
            </button>
            <a
              href={fileUrl}
              download={node.name}
              className="flex items-center justify-center cursor-pointer hover:bg-[var(--surface-hover)] rounded-[6px]"
              style={{ width: 26, height: 26, background: 'transparent', border: 'none', padding: 0, textDecoration: 'none' }}
              title={t('shell.library.download')}
              onClick={(e) => e.stopPropagation()}
            >
              <Download size={14} style={{ color: 'var(--text-body)' }} />
            </a>
          </div>
        )}
        {!isDir && !hovered && node.size && (
          <span
            className="shrink-0 text-[12px] font-medium leading-[normal]"
            style={{ fontFamily: '"Reddit Sans", var(--font-content)', color: '#808080' }}
          >
            {formatFileSize(node.size)}
          </span>
        )}
        {isDir && (
          <svg
            width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#808080" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"
            className="shrink-0 transition-transform"
            style={{ transform: isOpen ? 'rotate(180deg)' : 'rotate(0deg)' }}
          >
            <path d="m6 9 6 6 6-6" />
          </svg>
        )}
      </div>
      {isDir && isOpen && node.children && node.children.length > 0 && (
        <div className="flex flex-col gap-[2px]">
          {node.children
            .filter((c) => !c.name.startsWith('.'))
            .map((child) => (
              <FileRow key={child.path} node={child} depth={depth + 1} />
            ))}
        </div>
      )}
    </div>
  );
}

/* ── Docs Grid — Figma: 238x86 cards, 3 columns, gap 20px ── */
function DocsGrid({ files }: { files: WorkspaceFileNode[] }) {
  const { t } = useT();
  if (files.length === 0) {
    return (
      <div className="flex flex-col items-center justify-center py-16 gap-3">
        {/* Document icon — same as chat file attachment (55x70, folded corner) */}
        <div className="shrink-0 relative flex items-end justify-center" style={{ width: 55, height: 70 }}>
          <svg width="55" height="70" viewBox="0 0 55 70" fill="none" className="absolute inset-0">
            <path d="M0 4C0 1.79 1.79 0 4 0H35L55 20V66C55 68.21 53.21 70 51 70H4C1.79 70 0 68.21 0 66V4Z" fill="var(--border-composer)"/>
            <path d="M35 0L55 20H39C36.79 20 35 18.21 35 16V0Z" fill="#636363"/>
          </svg>
          <span
            className="relative text-[13px] font-semibold pb-[14px]"
            style={{ fontFamily: '"Reddit Sans", var(--font-content)', color: 'var(--text-primary)' }}
          >
            DOC
          </span>
        </div>
        <p className="text-[15px] font-normal" style={{ fontFamily: '"Inter Tight", var(--font-content)', color: '#808080' }}>
          {t('shell.library.noDocs')}
        </p>
      </div>
    );
  }

  return (
    <div className="grid gap-[20px]" style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(200px, 1fr))' }}>
      {files.map((file) => (
        <DocCard key={file.path} file={file} />
      ))}
    </div>
  );
}

function DocCard({ file }: { file: WorkspaceFileNode }) {
  const ext = getFileExtension(file.name);
  const nameWithoutExt = file.name.replace(/\.[^.]+$/, '');
  const fileUrl = getFileUrl(file.path);
  const { openArtifactPreview } = useChat();

  return (
    <a
      href={fileUrl}
      onClick={(e) => { e.preventDefault(); openArtifactPreview(file.path, { name: file.name, mimeType: file.mimeType }); }}
      className="flex items-center gap-[12px] cursor-pointer hover:bg-[var(--row-hover)] no-underline"
      style={{
        height: 86,
        borderRadius: 6,
        border: '1px solid var(--border-input)',
        paddingInlineStart: 8,
        paddingInlineEnd: 12,
        transition: 'background 0.15s',
      }}
    >
      {/* Doc type icon — Figma: 55x70 with centered extension label */}
      <div
        className="shrink-0 flex items-center justify-center relative"
        style={{
          width: 55,
          height: 70,
          borderRadius: 4,
          background: 'var(--bg-elevated)',
        }}
      >
        {/* Folded corner */}
        <svg width="55" height="70" viewBox="0 0 55 70" className="absolute inset-0">
          <path d="M0 4C0 1.79 1.79 0 4 0H38L55 17V66C55 68.21 53.21 70 51 70H4C1.79 70 0 68.21 0 66V4Z" fill="var(--bg-elevated)" />
          <path d="M38 0L55 17H42C39.79 17 38 15.21 38 13V0Z" fill="var(--border-input)" />
        </svg>
        <span
          className="relative z-[1] text-[13px] font-semibold leading-[normal] mt-[8px]"
          style={{ fontFamily: '"Reddit Sans", var(--font-content)', color: 'var(--text-primary)' }}
        >
          {ext}
        </span>
      </div>

      {/* File info */}
      <div className="flex-1 min-w-0 flex flex-col gap-[4px]">
        <span
          className="truncate text-[15px] font-normal leading-[normal]"
          style={{ fontFamily: '"Reddit Sans", var(--font-content)', color: 'var(--text-body)' }}
        >
          {nameWithoutExt}
        </span>
        {file.size && (
          <span
            className="text-[12px] font-medium leading-[normal]"
            style={{ fontFamily: '"Reddit Sans", var(--font-content)', color: '#808080' }}
          >
            {formatFileSize(file.size)}
          </span>
        )}
      </div>
    </a>
  );
}
