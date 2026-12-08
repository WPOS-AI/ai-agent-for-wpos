import * as React from 'react';
import {
  skillsApi,
  SKILL_FILE,
  SKILL_NAME_RE,
  FILE_NAME_RE,
  type SkillFileEntry,
  type SkillFileDetail,
} from '../../services/skillsApi';
import { useSkillDetail, duplicateSkill, deleteSkill } from '../../hooks/useSkills';
import { ApiError } from '../../services/api';
import { writeCache, dropCache, hydrateMap } from '../../services/skillCacheStore';
import { useChat } from '../../context/ChatContext';
import { relativeTime, IconLock, useSkillErrorBanner } from './SkillsCatalogPanel';
import { CherryMarkdownEditor } from './CherryMarkdownEditor';
import { useSubPermission } from '../../hooks/useSubPermission';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

/**
 * SkillViewerPanel — full feature parity with dev's editor-style
 * SkillsPanel, surfaced as a right-panel tab opened from
 * SkillsCatalogPanel's kebab → "See details".
 *
 * Layout (Figma 5721:2208 + dev's SkillsPanel three-column model
 * compressed into the right-panel width):
 *
 *   ┌─ Header ─────────────────────────────────────────────────┐
 *   │ skill-name  [Built-in / Custom]  3d ago    [Duplicate ⌄] │
 *   ├──────────────────┬──────────────────────────────────────┤
 *   │ Files rail (200) │ File body editor (flex 1)             │
 *   │ • SKILL.md       │  ┌────────────────────────────────┐  │
 *   │ • script.sh      │  │ <SKILL.md / script.sh body>    │  │
 *   │ • notes.md       │  └────────────────────────────────┘  │
 *   │ + Add file       │  [ Edit ]  or [ Save / Cancel ]      │
 *   └──────────────────┴──────────────────────────────────────┘
 *
 * Every action from dev's SkillsPanel is preserved:
 *   - Skill-level Duplicate (always) + Delete (custom only, inline confirm)
 *   - File-level select / Edit / Save / Cancel
 *   - File-level + Add (with filename validation) / Delete (custom only,
 *     inline confirm)
 *   - Binary file stub
 *   - Loading + error states per region
 */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';
const FONT_MONO = 'Menlo, Consolas, "Courier New", monospace';

const COLOR = {
  panelBg: 'var(--surface-canvas)',
  border: 'var(--border-composer)',
  bg2: 'var(--surface-composer)',
  pillBg: 'var(--border-composer)',
  pillStroke: 'var(--surface-hover)',
  textBright: 'var(--text-muted)',
  textHeading: 'var(--text-body)',
  textDim: '#797979',
  iconDim: '#797979',
  iconDimmest: 'var(--text-placeholder)',
  danger: 'var(--accent-red)',
  dangerBg: 'rgba(219,104,104,0.07)',
} as const;

interface SkillViewerPanelProps {
  /** Skill slug (kebab-case folder name). */
  name: string;
}

/* ── Icon glyphs ── */

function IconCopy() {
  return (
    <svg width="15" height="15" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M5 5V3.125C5 2.50368 5.50368 2 6.125 2H11.875C12.4963 2 13 2.50368 13 3.125V8.875C13 9.49632 12.4963 10 11.875 10H10M3.125 13H8.875C9.49632 13 10 12.4963 10 11.875V6.125C10 5.50368 9.49632 5 8.875 5H3.125C2.50368 5 2 5.50368 2 6.125V11.875C2 12.4963 2.50368 13 3.125 13Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconPencil() {
  return (
    <svg width="13" height="13" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M1.75 12.25L4.97829 11.0188C5.18439 10.9402 5.28744 10.9009 5.38386 10.8492C5.46945 10.8033 5.55089 10.7501 5.62732 10.6903C5.71339 10.623 5.79096 10.5455 5.94611 10.3903L12.25 4.08333C12.8943 3.43904 12.8943 2.39429 12.25 1.75C11.6057 1.10571 10.561 1.10571 9.91667 1.75L3.6097 8.05389C3.45455 8.20905 3.37697 8.28662 3.30968 8.37268C3.24985 8.44912 3.19673 8.53055 3.15077 8.61614C3.09908 8.71256 3.05978 8.81561 2.98119 9.02171L1.75 12.25Z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconTrash() {
  return (
    <svg width="13" height="13" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M5.625 1.875H9.375M1.875 3.75H13.125M11.875 3.75L11.4367 10.3246C11.3709 11.311 11.3381 11.8042 11.125 12.1781C10.9374 12.5074 10.6545 12.7721 10.3135 12.9373C9.92623 13.125 9.43193 13.125 8.44334 13.125H6.55666C5.56807 13.125 5.07377 13.125 4.68646 12.9373C4.34547 12.7721 4.06256 12.5074 3.87499 12.1781C3.66194 11.8042 3.62906 11.311 3.5633 10.3246L3.125 3.75M6.25 6.5625V9.6875M8.75 6.5625V9.6875" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconPlus() {
  return (
    <svg width="12" height="12" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M7 2.917V11.083M2.917 7H11.083" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function IconFile() {
  return (
    <svg width="13" height="13" viewBox="0 0 15 15" fill="none" aria-hidden>
      <path d="M9 1.875H4.5C3.67157 1.875 3 2.54657 3 3.375V11.625C3 12.4534 3.67157 13.125 4.5 13.125H10.5C11.3284 13.125 12 12.4534 12 11.625V4.875L9 1.875Z" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M9 1.875V4.875H12" stroke="currentColor" strokeWidth="1.1" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* ── Helpers ── */

function formatBytes(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

/* Why a SKILL.md draft would leave an unusable skill, or null when it is fine.
   The agent finds a skill by its frontmatter: it must open the file, and
   carry a description plus a name equal to the folder name. */
export function skillMdProblem(text: string, folderName: string): string | null {
  const m = text.match(/^---\r?\n([\s\S]*?)\r?\n---[ \t]*(?:\r?\n|$)/);
  if (!m) return translate('skills.viewer.problem.noFrontmatter');
  const name = m[1].match(/^name[ \t]*:[ \t]*(.*)$/m)?.[1].trim().replace(/^(['"])(.*)\1$/, '$2');
  if (!name) return translate('skills.viewer.problem.noName');
  if (name !== folderName) return translate('skills.viewer.problem.nameMismatch', { expected: folderName, actual: name });
  if (!/^description[ \t]*:[ \t]*\S/m.test(m[1])) return translate('skills.viewer.problem.noDescription');
  return null;
}

type Mode =
  | { kind: 'view' }
  | { kind: 'edit'; draft: string }
  | { kind: 'new-file'; filename: string; draft: string };

/* Module-level caches so switching away from a skill tab and back does NOT
   re-hit the API. (useSkillDetail already caches the metadata; these cover the
   file list + per-file body.) Mutations keep them in sync — see handleSave /
   handleCreateFile / handleDeleteFile.

   Both are seeded from / mirrored to sessionStorage (skillCacheStore) so the
   cache also survives a full page reload — opening a skill after a reload no
   longer re-hits the backend until the entry's TTL lapses. */
const filesCache = new Map<string, SkillFileEntry[]>();
hydrateMap('files:', filesCache);
const fileCache = new Map<string, SkillFileDetail>();
hydrateMap('file:', fileCache);
const fileKey = (name: string, path: string) => `${name}::${path}`;

/* Per-skill VIEW state (selected file + edit-mode draft), keyed by skill name.
   Each skill tab mounts its own SkillViewerPanel instance (key={skill.id} in
   RightPanel) so state can't bleed between skills — but that also means a tab
   switch unmounts/remounts the panel and would reset `selectedFile`/`mode` to
   their defaults, dumping the user back on SKILL.md (and losing an open edit).
   This cache restores exactly where they were. In-memory only (transient edit
   state, no need to survive a full page reload like the content caches do). */
type SkillUiState = { selectedFile: string; mode: Mode };
const uiStateCache = new Map<string, SkillUiState>();

export function SkillViewerPanel({ name }: SkillViewerPanelProps) {
  const canManage = useSubPermission('skills.manage');
  const { t } = useT();
  const { openSkillTab, closeSkillTabByName } = useChat();
  const { detail, loading: detailLoading, error: detailError, refresh: refreshDetail } = useSkillDetail(name);

  const [files, setFiles] = React.useState<SkillFileEntry[]>([]);
  const [filesLoading, setFilesLoading] = React.useState(true);
  const [filesError, setFilesError] = React.useState<string | null>(null);

  const loadFiles = React.useCallback((force = false) => {
    let cancelled = false;
    const cached = filesCache.get(name);
    if (cached && !force) {
      // Cache hit — render instantly, no API call (e.g. re-opening the tab).
      setFiles(cached);
      setFilesError(null);
      setFilesLoading(false);
      return () => { cancelled = true; };
    }
    setFilesLoading(true);
    setFilesError(null);
    skillsApi.listFiles(name)
      .then((r) => { const f = r.files || []; filesCache.set(name, f); writeCache('files:' + name, f); if (!cancelled) setFiles(f); })
      .catch((e: unknown) => {
        if (!cancelled) setFilesError(e instanceof Error ? e.message : translate('skills.viewer.error.loadFiles'));
      })
      .finally(() => { if (!cancelled) setFilesLoading(false); });
    return () => { cancelled = true; };
  }, [name]);

  React.useEffect(() => loadFiles(), [loadFiles]);

  const [selectedFile, setSelectedFile] = React.useState<string>(
    () => uiStateCache.get(name)?.selectedFile ?? SKILL_FILE,
  );
  const [fileData, setFileData] = React.useState<SkillFileDetail | null>(null);
  const [fileLoading, setFileLoading] = React.useState(false);
  const [fileError, setFileError] = React.useState<string | null>(null);

  React.useEffect(() => {
    let cancelled = false;
    const cached = fileCache.get(fileKey(name, selectedFile));
    if (cached) {
      // Cache hit — show instantly without an API call on tab re-open / re-select.
      setFileData(cached);
      setFileError(null);
      setFileLoading(false);
      return () => { cancelled = true; };
    }
    setFileLoading(true);
    setFileError(null);
    setFileData(null);
    skillsApi.getFile(name, selectedFile)
      .then((d) => { fileCache.set(fileKey(name, selectedFile), d); writeCache('file:' + fileKey(name, selectedFile), d); if (!cancelled) setFileData(d); })
      .catch((e: unknown) => {
        if (!cancelled) setFileError(e instanceof Error ? e.message : translate('skills.viewer.error.loadFile'));
      })
      .finally(() => { if (!cancelled) setFileLoading(false); });
    return () => { cancelled = true; };
  }, [name, selectedFile]);

  const [mode, setMode] = React.useState<Mode>(
    () => uiStateCache.get(name)?.mode ?? { kind: 'view' },
  );
  const [saving, setSaving] = React.useState(false);
  /* Action failures (save, delete, duplicate, add file, SKILL.md check) show in
     the error banner above the chat input; load failures stay inline. */
  const setActionError = useSkillErrorBanner();

  /* Mirror the live view state into the name-keyed cache on every change so a
     remount (tab switch back to this skill) restores the selected file and any
     unsaved edit draft instead of snapping back to the SKILL.md view. */
  React.useEffect(() => {
    uiStateCache.set(name, { selectedFile, mode });
  }, [name, selectedFile, mode]);
  // Skill metadata (origin badge / mtime / file count) is non-critical — when
  // it fails (e.g. a 429 from the open-time request burst) we just omit the
  // badge rather than block the viewer with a "Request failed" banner while
  // the file content loaded fine. Reads now retry transient 429s, so this is
  // also a belt-and-suspenders guard. detailError is intentionally excluded.
  void detailError;
  const error = fileError ?? filesError;

  const [confirmDeleteSkill, setConfirmDeleteSkill] = React.useState(false);
  const [confirmDeleteFile, setConfirmDeleteFile] = React.useState<string | null>(null);

  const [duplicating, setDuplicating] = React.useState(false);
  const handleDuplicate = React.useCallback(async () => {
    if (duplicating) return;
    setDuplicating(true);
    setActionError(null);
    try {
      const created = await duplicateSkill(name);
      openSkillTab(created.name);
    } catch (e) {
      setActionError(e instanceof Error ? e.message : translate('skills.error.duplicate'));
    } finally {
      setDuplicating(false);
    }
  }, [name, duplicating, openSkillTab, setActionError]);

  const origin = detail?.origin ?? null;
  const isBuiltin = origin === 'builtin';
  /* Built-ins are read-only for everyone; a handover can make every skill
     read-only for the client (sub-permission skills.manage). Until the
     origin is known the view stays read-only too — otherwise a built-in
     briefly showed Delete and Add file while it loaded. */
  const readOnly = origin === null || isBuiltin || !canManage;
  const isEditable = fileData?.encoding === 'utf-8';
  /* The header count follows the file list, which is refetched after every
     add/delete; the detail's fileCount is only fetched once. */
  const fileCount = filesLoading ? detail?.fileCount : files.length;

  const handleSave = React.useCallback(async () => {
    if (mode.kind !== 'edit' || saving) return;
    if (selectedFile === SKILL_FILE) {
      const problem = skillMdProblem(mode.draft, name);
      if (problem) { setActionError(problem); return; }
    }
    setSaving(true);
    setActionError(null);
    try {
      if (selectedFile === SKILL_FILE) {
        await skillsApi.update(name, mode.draft);
        await refreshDetail();
      } else {
        await skillsApi.writeFile(name, selectedFile, mode.draft);
      }
      const next = await skillsApi.getFile(name, selectedFile);
      fileCache.set(fileKey(name, selectedFile), next); // keep cache fresh after save
      writeCache('file:' + fileKey(name, selectedFile), next);
      setFileData(next);
      loadFiles(true);                                  // mtime/size changed → refetch list
      setMode({ kind: 'view' });
    } catch (e) {
      setActionError(e instanceof Error ? e.message : translate('skills.error.save'));
    } finally {
      setSaving(false);
    }
  }, [mode, saving, name, selectedFile, refreshDetail, loadFiles, setActionError]);

  const handleCreateFile = React.useCallback(async () => {
    if (mode.kind !== 'new-file' || saving) return;
    const fname = mode.filename.trim();
    if (!FILE_NAME_RE.test(fname)) {
      setActionError(translate('skills.viewer.fileNameHint'));
      return;
    }
    setSaving(true);
    setActionError(null);
    try {
      await skillsApi.createFile(name, fname, mode.draft);
      loadFiles(true);                                  // new file → refetch list
      setSelectedFile(fname);
      setMode({ kind: 'view' });
    } catch (e) {
      setActionError(e instanceof Error ? e.message : translate('skills.error.create'));
    } finally {
      setSaving(false);
    }
  }, [mode, saving, name, loadFiles, setActionError]);

  const handleDeleteFile = React.useCallback(async (path: string) => {
    setActionError(null);
    try {
      await skillsApi.deleteFile(name, path);
      fileCache.delete(fileKey(name, path));            // drop the deleted file's cache
      dropCache('file:' + fileKey(name, path));
      loadFiles(true);                                  // file removed → refetch list
      if (selectedFile === path) setSelectedFile(SKILL_FILE);
      setConfirmDeleteFile(null);
    } catch (e) {
      setActionError(e instanceof Error ? e.message : translate('skills.error.delete'));
    }
  }, [name, selectedFile, loadFiles, setActionError]);

  const handleDeleteSkill = React.useCallback(async () => {
    setActionError(null);
    // Purge this skill's caches (in-memory + sessionStorage) and close its tab —
    // the tab now points at something that no longer exists.
    const purgeAndClose = () => {
      filesCache.delete(name);
      dropCache('files:' + name);
      for (const k of [...fileCache.keys()]) {
        if (k.startsWith(name + '::')) { fileCache.delete(k); dropCache('file:' + k); }
      }
      uiStateCache.delete(name);                        // drop persisted view/edit state
      setConfirmDeleteSkill(false);
      closeSkillTabByName(name);
    };
    try {
      await deleteSkill(name);
      purgeAndClose();
    } catch (e) {
      // A 404 means the skill is already gone — close the tab anyway. Any other
      // error is a real failure, so keep the tab and surface the message.
      if (e instanceof ApiError && e.status === 404) {
        purgeAndClose();
      } else {
        setActionError(e instanceof Error ? e.message : translate('skills.error.delete'));
      }
    }
  }, [name, closeSkillTabByName, setActionError]);

  return (
    <div
      style={{
        fontFamily: FONT_GEIST,
        display: 'flex',
        flexDirection: 'column',
        height: '100%',
        minHeight: 0,
        backgroundColor: COLOR.panelBg,
        position: 'relative',
      }}
    >
      <div
        style={{
          flexShrink: 0,
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          gap: 12,
          padding: '12px 16px',
          borderBottom: `1px solid ${COLOR.border}`,
        }}
      >
        <div style={{ minWidth: 0, display: 'flex', flexDirection: 'column', gap: 4 }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: 8, minWidth: 0 }}>
            <div
              style={{
                fontWeight: 500,
                fontSize: 15,
                lineHeight: '20px',
                color: COLOR.textHeading,
                overflow: 'hidden',
                textOverflow: 'ellipsis',
                whiteSpace: 'nowrap',
                minWidth: 0,
              }}
              title={name}
            >
              {name}
            </div>
            {origin && (
              <span
                title={isBuiltin ? t('skills.origin.builtinTitle') : t('skills.catalog.userCreatedTitle')}
                style={{
                  flexShrink: 0,
                  display: 'inline-flex',
                  alignItems: 'center',
                  gap: 4,
                  height: 18,
                  padding: '0 6px',
                  borderRadius: 4,
                  backgroundColor: isBuiltin ? COLOR.pillBg : 'transparent',
                  border: `1px solid ${COLOR.pillStroke}`,
                  fontWeight: 500,
                  fontSize: 11,
                  lineHeight: '14px',
                  color: COLOR.textDim,
                  whiteSpace: 'nowrap',
                }}
              >
                {isBuiltin && (
                  <span style={{ display: 'inline-flex', alignItems: 'center', color: COLOR.iconDimmest }}>
                    <IconLock />
                  </span>
                )}
                {isBuiltin ? t('skills.origin.builtin') : t('skills.origin.custom')}
              </span>
            )}
            {detail?.mtime && (
              <span style={{ fontSize: 11, lineHeight: '14px', color: COLOR.iconDimmest, whiteSpace: 'nowrap' }}>
                {relativeTime(detail.mtime)}
              </span>
            )}
          </div>
          {fileCount != null && (
            <div style={{ fontSize: 12, lineHeight: '14px', color: COLOR.textDim }}>
              {t('skills.viewer.fileCount', { count: fileCount })}
            </div>
          )}
        </div>
        <div style={{ display: 'flex', alignItems: 'center', gap: 6, flexShrink: 0 }}>
          {/* Hidden while the confirm bar is up — that bar has its own
              Cancel, and a second one here (still with the trash icon)
              was confusing. */}
          {!readOnly && !confirmDeleteSkill && (
            <PillButton
              danger
              onClick={() => setConfirmDeleteSkill(true)}
              label={t('common.delete')}
              icon={<IconTrash />}
            />
          )}
          {canManage && (
            <PillButton
              onClick={handleDuplicate}
              disabled={duplicating || detailLoading}
              busy={duplicating}
              label={duplicating ? t('skills.detail.duplicating') : t('skills.detail.duplicate')}
              icon={<IconCopy />}
            />
          )}
        </div>
      </div>

      {confirmDeleteSkill && (
        <ConfirmBar
          message={t('skills.viewer.confirmDeleteSkill', { name })}
          confirmLabel={t('common.delete')}
          onConfirm={handleDeleteSkill}
          onCancel={() => setConfirmDeleteSkill(false)}
        />
      )}

      <div style={{ flex: 1, minHeight: 0, display: 'flex' }}>
        <nav
          style={{
            flexShrink: 0,
            width: 200,
            borderInlineEnd: `1px solid ${COLOR.border}`,
            overflowY: 'auto',
            backgroundColor: COLOR.panelBg,
            display: 'flex',
            flexDirection: 'column',
          }}
        >
          {filesLoading ? (
            <div style={{ padding: '12px 14px', fontSize: 12, color: COLOR.textDim }}>{t('common.loading')}</div>
          ) : (
            files.map((f) => {
              const isActive = f.path === selectedFile;
              const isSkillFile = f.path === SKILL_FILE;
              const showConfirm = confirmDeleteFile === f.path;
              return (
                <div key={f.path} style={{ position: 'relative' }}>
                  <button
                    type="button"
                    data-styled
                    onClick={() => {
                      if (mode.kind !== 'view') setMode({ kind: 'view' });
                      setSelectedFile(f.path);
                    }}
                    style={{
                      display: 'flex',
                      width: '100%',
                      alignItems: 'center',
                      gap: 8,
                      padding: '10px 12px',
                      backgroundColor: isActive ? COLOR.bg2 : 'transparent',
                      border: 'none',
                      borderInlineStart: isActive ? `2px solid ${COLOR.textBright}` : '2px solid transparent',
                      cursor: 'pointer',
                      textAlign: 'start',
                    }}
                  >
                    <span style={{ color: COLOR.iconDim, display: 'inline-flex', flexShrink: 0 }}>
                      <IconFile />
                    </span>
                    <span style={{ flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column', gap: 2 }}>
                      <span
                        style={{
                          fontWeight: isSkillFile ? 600 : 500,
                          fontSize: 13,
                          lineHeight: '16px',
                          color: COLOR.textBright,
                          overflow: 'hidden',
                          textOverflow: 'ellipsis',
                          whiteSpace: 'nowrap',
                        }}
                      >
                        {f.path}
                      </span>
                      <span style={{ fontSize: 11, lineHeight: '14px', color: COLOR.textDim }}>
                        {relativeTime(f.mtime)} · {formatBytes(f.size)}
                      </span>
                    </span>
                    {!readOnly && !isSkillFile && (
                      <span
                        role="button"
                        aria-label={t('skills.viewer.deleteFileAria', { path: f.path })}
                        onClick={(e) => { e.stopPropagation(); setConfirmDeleteFile(f.path); }}
                        style={{
                          flexShrink: 0,
                          color: COLOR.iconDimmest,
                          padding: 4,
                          cursor: 'pointer',
                        }}
                      >
                        <IconTrash />
                      </span>
                    )}
                  </button>
                  {showConfirm && (
                    <ConfirmBar
                      compact
                      message={t('skills.confirm.deleteFile', { path: f.path })}
                      confirmLabel={t('common.delete')}
                      onConfirm={() => handleDeleteFile(f.path)}
                      onCancel={() => setConfirmDeleteFile(null)}
                    />
                  )}
                </div>
              );
            })
          )}

          {!readOnly && mode.kind !== 'new-file' && (
            <button
              type="button"
              data-styled
              onClick={() => setMode({ kind: 'new-file', filename: '', draft: '' })}
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 6,
                padding: '10px 12px',
                backgroundColor: 'transparent',
                border: 'none',
                borderTop: `1px solid ${COLOR.border}`,
                color: COLOR.textDim,
                fontFamily: FONT_GEIST,
                fontWeight: 500,
                fontSize: 12,
                lineHeight: '16px',
                cursor: 'pointer',
                textAlign: 'start',
              }}
            >
              <IconPlus />
              {t('skills.files.addTitle')}
            </button>
          )}
        </nav>

        <div style={{ flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column' }}>
          {error && (
            <div
              style={{
                flexShrink: 0,
                padding: '8px 12px',
                fontSize: 12,
                lineHeight: '16px',
                color: COLOR.danger,
                backgroundColor: COLOR.dangerBg,
                borderBottom: `1px solid ${COLOR.border}`,
              }}
            >
              {error}
            </div>
          )}

          {mode.kind === 'new-file' ? (
            <NewFileForm
              mode={mode}
              saving={saving}
              onChange={(patch) => setMode((m) => (m.kind === 'new-file' ? { ...m, ...patch } : m))}
              onCancel={() => { setMode({ kind: 'view' }); setActionError(null); }}
              onCreate={handleCreateFile}
            />
          ) : mode.kind === 'edit' ? (
            /* Markdown files (SKILL.md or any *.md) → cherry-markdown's
               split editor+preview. Non-markdown sibling files keep the
               plain monospace textarea since they aren't markdown. */
            selectedFile === SKILL_FILE || selectedFile.endsWith('.md') ? (
              <CherryEditForm
                draft={mode.draft}
                saving={saving}
                onChange={(draft) => setMode({ kind: 'edit', draft })}
                onCancel={() => { setMode({ kind: 'view' }); setActionError(null); }}
                onSave={handleSave}
              />
            ) : (
              <EditForm
                draft={mode.draft}
                saving={saving}
                onChange={(draft) => setMode({ kind: 'edit', draft })}
                onCancel={() => { setMode({ kind: 'view' }); setActionError(null); }}
                onSave={handleSave}
              />
            )
          ) : (
            <ViewBody
              fileData={fileData}
              fileLoading={fileLoading}
              readOnly={readOnly}
              readOnlyNote={
                isBuiltin ? t('skills.viewer.builtinNote')
                  : origin && !canManage ? t('skills.viewer.readOnly')
                    : null
              }
              isEditable={isEditable}
              selectedFile={selectedFile}
              onEdit={() => {
                if (fileData?.encoding === 'utf-8') setMode({ kind: 'edit', draft: fileData.body });
              }}
            />
          )}
        </div>
      </div>
    </div>
  );
}

/* ── Subcomponents ── */

function PillButton({
  label, icon, onClick, disabled, busy, danger,
}: {
  label: string;
  icon?: React.ReactNode;
  onClick: () => void;
  disabled?: boolean;
  busy?: boolean;
  danger?: boolean;
}) {
  return (
    <button
      type="button"
      data-styled
      onClick={onClick}
      disabled={disabled}
      aria-busy={busy}
      style={{
        display: 'inline-flex',
        alignItems: 'center',
        gap: 6,
        height: 26,
        padding: '0 10px',
        backgroundColor: COLOR.pillBg,
        border: `1px solid ${COLOR.pillStroke}`,
        borderRadius: 6,
        fontFamily: FONT_GEIST,
        fontWeight: 500,
        fontSize: 12,
        lineHeight: '16px',
        color: danger ? COLOR.danger : COLOR.textHeading,
        cursor: disabled ? 'default' : 'pointer',
        opacity: disabled ? 0.55 : 1,
        whiteSpace: 'nowrap',
      }}
    >
      {icon && <span style={{ display: 'inline-flex' }}>{icon}</span>}
      {label}
    </button>
  );
}

function ConfirmBar({
  message, confirmLabel, onConfirm, onCancel, compact,
}: {
  message: string;
  confirmLabel: string;
  onConfirm: () => void;
  onCancel: () => void;
  compact?: boolean;
}) {
  const { t } = useT();
  return (
    <div
      style={{
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'space-between',
        gap: 8,
        padding: compact ? '6px 10px' : '8px 16px',
        backgroundColor: COLOR.dangerBg,
        borderBottom: `1px solid ${COLOR.border}`,
        flexShrink: 0,
      }}
    >
      <span style={{ fontSize: compact ? 11 : 12, color: COLOR.danger, fontWeight: 500 }}>
        {message}
      </span>
      <div style={{ display: 'flex', gap: 6, flexShrink: 0 }}>
        <button
          type="button"
          data-styled
          onClick={onCancel}
          style={{
            height: compact ? 22 : 26,
            padding: '0 10px',
            backgroundColor: 'transparent',
            border: `1px solid ${COLOR.pillStroke}`,
            borderRadius: 6,
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 12,
            color: COLOR.textBright,
            cursor: 'pointer',
          }}
        >
          {t('common.cancel')}
        </button>
        <button
          type="button"
          data-styled
          onClick={onConfirm}
          style={{
            height: compact ? 22 : 26,
            padding: '0 10px',
            backgroundColor: 'transparent',
            border: `1px solid ${COLOR.danger}`,
            borderRadius: 6,
            fontFamily: FONT_GEIST,
            fontWeight: 500,
            fontSize: 12,
            color: COLOR.danger,
            cursor: 'pointer',
          }}
        >
          {confirmLabel}
        </button>
      </div>
    </div>
  );
}

function ViewBody({
  fileData, fileLoading, readOnly, readOnlyNote, isEditable, selectedFile, onEdit,
}: {
  fileData: SkillFileDetail | null;
  fileLoading: boolean;
  readOnly: boolean;
  /** Why editing is off; null while the skill's origin is still loading. */
  readOnlyNote: string | null;
  isEditable: boolean;
  selectedFile: string;
  onEdit: () => void;
}) {
  const { t } = useT();
  const body = fileData && fileData.encoding === 'utf-8' ? fileData.body : '';
  const isMarkdown = selectedFile === SKILL_FILE || selectedFile.endsWith('.md');
  return (
    <>
      {fileLoading ? (
        <div style={{ flex: 1, padding: 16, fontSize: 12, color: COLOR.textDim, fontFamily: FONT_GEIST }}>
          {t('common.loading')}
        </div>
      ) : !fileData ? (
        <div style={{ flex: 1, padding: 16, fontSize: 12, color: COLOR.textDim, fontFamily: FONT_GEIST }}>
          {t('skills.viewer.empty')}
        </div>
      ) : fileData.encoding === 'binary' ? (
        <div style={{ flex: 1, padding: 16, fontSize: 12, color: COLOR.textDim, fontFamily: FONT_GEIST }}>
          {t('skills.file.binary', { size: formatBytes(fileData.size) })}
        </div>
      ) : isMarkdown ? (
        /* Markdown files (SKILL.md / *.md) → cherry-markdown preview, styled
           as a clean document "page" card via .ewb-skill-doc (see globals.css). */
        <CherryMarkdownEditor mode="preview" value={body} className="ewb-skill-doc" />
      ) : (
        <div
          style={{
            flex: 1,
            minHeight: 0,
            overflowY: 'auto',
            padding: '16px',
            fontFamily: FONT_MONO,
            fontSize: 12,
            lineHeight: '18px',
            color: COLOR.textBright,
            whiteSpace: 'pre-wrap',
            wordBreak: 'break-word',
          }}
        >
          {body || <span style={{ color: COLOR.textDim, fontFamily: FONT_GEIST }}>{t('skills.viewer.emptyFile')}</span>}
        </div>
      )}
      <div
        style={{
          flexShrink: 0,
          display: 'flex',
          gap: 8,
          padding: '10px 16px',
          borderTop: `1px solid ${COLOR.border}`,
        }}
      >
        <PillButton
          label={t('common.edit')}
          icon={<IconPencil />}
          disabled={readOnly || !isEditable}
          onClick={onEdit}
        />
        {readOnly && readOnlyNote && (
          <span style={{ alignSelf: 'center', fontSize: 11, color: COLOR.textDim }}>
            {readOnlyNote}
          </span>
        )}
      </div>
    </>
  );
}

/* Cherry-markdown split editor — used for SKILL.md / *.md in edit mode.
   Editor on the left, live preview on the right; dark theme via the
   wrapper's themeSettings.mainTheme. */
function CherryEditForm({
  draft, saving, onChange, onCancel, onSave,
}: {
  draft: string;
  saving: boolean;
  onChange: (draft: string) => void;
  onCancel: () => void;
  onSave: () => void;
}) {
  const { t } = useT();
  return (
    <>
      <CherryMarkdownEditor mode="edit" value={draft} onChange={onChange} className="ewb-skill-edit" />
      <div
        style={{
          flexShrink: 0,
          display: 'flex',
          gap: 8,
          padding: '10px 16px',
          borderTop: `1px solid ${COLOR.border}`,
        }}
      >
        <PillButton
          label={saving ? t('common.saving') : t('common.save')}
          onClick={onSave}
          disabled={saving}
          busy={saving}
        />
        <PillButton label={t('common.cancel')} onClick={onCancel} disabled={saving} />
      </div>
    </>
  );
}

function EditForm({
  draft, saving, onChange, onCancel, onSave,
}: {
  draft: string;
  saving: boolean;
  onChange: (draft: string) => void;
  onCancel: () => void;
  onSave: () => void;
}) {
  const { t } = useT();
  return (
    <>
      <textarea
        value={draft}
        onChange={(e) => onChange(e.target.value)}
        spellCheck={false}
        style={{
          flex: 1,
          minHeight: 0,
          padding: '16px',
          backgroundColor: COLOR.panelBg,
          color: COLOR.textHeading,
          border: 'none',
          outline: 'none',
          resize: 'none',
          fontFamily: FONT_MONO,
          fontSize: 12,
          lineHeight: '18px',
        }}
      />
      <div
        style={{
          flexShrink: 0,
          display: 'flex',
          gap: 8,
          padding: '10px 16px',
          borderTop: `1px solid ${COLOR.border}`,
        }}
      >
        <PillButton
          label={saving ? t('common.saving') : t('common.save')}
          onClick={onSave}
          disabled={saving}
          busy={saving}
        />
        <PillButton label={t('common.cancel')} onClick={onCancel} disabled={saving} />
      </div>
    </>
  );
}

function NewFileForm({
  mode, saving, onChange, onCancel, onCreate,
}: {
  mode: { kind: 'new-file'; filename: string; draft: string };
  saving: boolean;
  onChange: (patch: Partial<{ filename: string; draft: string }>) => void;
  onCancel: () => void;
  onCreate: () => void;
}) {
  const { t } = useT();
  const trimmed = mode.filename.trim();
  const valid = FILE_NAME_RE.test(trimmed);
  return (
    <>
      <div style={{ padding: '12px 16px', borderBottom: `1px solid ${COLOR.border}`, flexShrink: 0 }}>
        <input
          type="text"
          value={mode.filename}
          onChange={(e) => onChange({ filename: e.target.value })}
          placeholder={t('skills.viewer.filenamePlaceholder')}
          spellCheck={false}
          style={{
            width: '100%',
            height: 32,
            padding: '0 10px',
            backgroundColor: COLOR.bg2,
            border: `1px solid ${trimmed && !valid ? COLOR.danger : COLOR.pillStroke}`,
            borderRadius: 6,
            outline: 'none',
            fontFamily: FONT_MONO,
            fontSize: 13,
            color: COLOR.textHeading,
          }}
        />
      </div>
      <textarea
        value={mode.draft}
        onChange={(e) => onChange({ draft: e.target.value })}
        spellCheck={false}
        placeholder={t('skills.form.fileContentsPlaceholder')}
        style={{
          flex: 1,
          minHeight: 0,
          padding: '16px',
          backgroundColor: COLOR.panelBg,
          color: COLOR.textHeading,
          border: 'none',
          outline: 'none',
          resize: 'none',
          fontFamily: FONT_MONO,
          fontSize: 12,
          lineHeight: '18px',
        }}
      />
      <div
        style={{
          flexShrink: 0,
          display: 'flex',
          gap: 8,
          padding: '10px 16px',
          borderTop: `1px solid ${COLOR.border}`,
        }}
      >
        <PillButton
          label={saving ? t('skills.creating') : t('skills.create')}
          onClick={onCreate}
          disabled={saving || !trimmed}
          busy={saving}
        />
        <PillButton label={t('common.cancel')} onClick={onCancel} disabled={saving} />
      </div>
    </>
  );
}

/* SKILL_NAME_RE is re-exported by the catalog elsewhere; we keep this
   no-op reference so the import stays alive in case a future "rename
   skill" flow needs it. */
void SKILL_NAME_RE;
