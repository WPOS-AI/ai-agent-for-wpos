/**
 * SkillsPanel — browse, edit, create and duplicate per-workspace Claude
 * Code skills.
 *
 * Each skill is a folder containing `SKILL.md` (canonical entry point)
 * plus optional sibling files (scripts, references, JSON data). Built-in
 * skills (those that ship in backend/src/skills/) are read-only — the
 * panel offers a Duplicate button to make an editable copy.
 *
 * Layout (3 columns inside the right panel):
 *   ┌─ Skills rail ─┬─ Files rail ─┬─── File body ───────────────┐
 *   │ • foo (User)  │ • SKILL.md   │ <markdown / text contents>  │
 *   │ • bar (B-in)  │ • script.sh  │                             │
 *   │   …           │ • notes.md   │ (or binary stub)            │
 *   └───────────────┴──────────────┴─────────────────────────────┘
 */

import * as React from 'react';
import { Plus, Stars, Pencil, Trash2, Save, X, Copy, Lock, FileText } from 'lucide-react';
import {
  skillsApi,
  buildSkillTemplate,
  buildFileTemplate,
  SKILL_NAME_RE,
  FILE_NAME_RE,
  SKILL_FILE,
} from '../../services/skillsApi';
import type {
  SkillListEntry,
  SkillDetail,
  SkillFileEntry,
  SkillFileDetail,
} from '../../services/skillsApi';
import { cn } from '../../utils/cn';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

function relativeTime(iso: string): string {
  const ts = new Date(iso).getTime();
  if (!Number.isFinite(ts)) return '';
  const diff = Math.max(0, Date.now() - ts);
  const m = Math.floor(diff / 60000);
  if (m < 1) return translate('skills.time.justNow');
  if (m < 60) return translate('skills.time.minutes', { n: m });
  const h = Math.floor(m / 60);
  if (h < 24) return translate('skills.time.hours', { n: h });
  const d = Math.floor(h / 24);
  if (d < 7) return translate('skills.time.days', { n: d });
  const w = Math.floor(d / 7);
  if (w < 4) return translate('skills.time.weeks', { n: w });
  const mo = Math.floor(d / 30);
  if (mo < 12) return translate('skills.time.months', { n: mo });
  return translate('skills.time.years', { n: Math.floor(d / 365) });
}

function formatBytes(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

type Mode =
  | { kind: 'view' }
  | { kind: 'edit'; draft: string }
  | { kind: 'new-skill'; name: string; draft: string }
  | { kind: 'new-file'; filename: string; draft: string };

export function SkillsPanel() {
  const { t } = useT();
  // Skill list
  const [skills, setSkills] = React.useState<SkillListEntry[] | null>(null);
  const [listError, setListError] = React.useState<string | null>(null);
  const [selectedName, setSelectedName] = React.useState<string | null>(null);

  // Selected skill detail + file list
  const [detail, setDetail] = React.useState<SkillDetail | null>(null);
  const [files, setFiles] = React.useState<SkillFileEntry[] | null>(null);
  const [detailError, setDetailError] = React.useState<string | null>(null);
  const [detailLoading, setDetailLoading] = React.useState(false);

  // Currently selected file within the skill (defaults to SKILL.md)
  const [selectedFile, setSelectedFile] = React.useState<string>(SKILL_FILE);
  const [fileData, setFileData] = React.useState<SkillFileDetail | null>(null);
  const [fileLoading, setFileLoading] = React.useState(false);
  const [fileError, setFileError] = React.useState<string | null>(null);

  // Edit / new-skill / new-file modes share a single Mode union
  const [mode, setMode] = React.useState<Mode>({ kind: 'view' });
  const [saving, setSaving] = React.useState(false);
  const [confirmDelete, setConfirmDelete] = React.useState<
    | { kind: 'skill' }
    | { kind: 'file'; path: string }
    | null
  >(null);

  const isBuiltin = detail?.origin === 'builtin';
  const readOnly = isBuiltin;

  // ── List loading ────────────────────────────────────────────────
  const refreshList = React.useCallback(async () => {
    try {
      const { skills } = await skillsApi.list();
      setSkills(skills);
      setListError(null);
    } catch (err) {
      setListError(err instanceof Error ? err.message : translate('skills.error.loadList'));
      setSkills([]);
    }
  }, []);

  React.useEffect(() => {
    void refreshList();
  }, [refreshList]);

  React.useEffect(() => {
    if (selectedName === null && skills && skills.length > 0 && mode.kind === 'view') {
      setSelectedName(skills[0].name);
    }
  }, [skills, selectedName, mode.kind]);

  // ── Skill detail + file list loading ────────────────────────────
  React.useEffect(() => {
    if (!selectedName || mode.kind === 'new-skill') {
      setDetail(null);
      setFiles(null);
      return;
    }
    let cancelled = false;
    setDetailLoading(true);
    setDetailError(null);
    setSelectedFile(SKILL_FILE);
    Promise.all([
      skillsApi.get(selectedName),
      skillsApi.listFiles(selectedName),
    ])
      .then(([d, f]) => {
        if (cancelled) return;
        setDetail(d);
        setFiles(f.files);
        setDetailLoading(false);
      })
      .catch((err) => {
        if (cancelled) return;
        setDetailError(err instanceof Error ? err.message : translate('skills.error.loadSkill'));
        setDetail(null);
        setFiles(null);
        setDetailLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [selectedName, mode.kind]);

  // ── File body loading whenever selectedFile changes ─────────────
  React.useEffect(() => {
    if (!selectedName || !selectedFile || mode.kind === 'new-skill' || mode.kind === 'new-file') {
      setFileData(null);
      return;
    }
    let cancelled = false;
    setFileLoading(true);
    setFileError(null);
    skillsApi
      .getFile(selectedName, selectedFile)
      .then((d) => {
        if (cancelled) return;
        setFileData(d);
        setFileLoading(false);
      })
      .catch((err) => {
        if (cancelled) return;
        setFileError(err instanceof Error ? err.message : translate('skills.error.readFile'));
        setFileData(null);
        setFileLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [selectedName, selectedFile, mode.kind]);

  // ── Actions ─────────────────────────────────────────────────────
  function selectSkill(name: string) {
    setSelectedName(name);
    setMode({ kind: 'view' });
    setConfirmDelete(null);
  }

  function selectFile(path: string) {
    setSelectedFile(path);
    setMode({ kind: 'view' });
    setConfirmDelete(null);
  }

  function startEditFile() {
    if (!fileData || fileData.encoding !== 'utf-8') return;
    setMode({ kind: 'edit', draft: fileData.body });
    setConfirmDelete(null);
  }

  function startNewSkill() {
    setMode({ kind: 'new-skill', name: '', draft: buildSkillTemplate('my-skill') });
    setSelectedName(null);
    setDetail(null);
    setFiles(null);
    setConfirmDelete(null);
  }

  function startNewFile() {
    if (!selectedName || readOnly) return;
    setMode({ kind: 'new-file', filename: '', draft: '' });
    setConfirmDelete(null);
  }

  function cancel() {
    setMode({ kind: 'view' });
    setConfirmDelete(null);
    setFileError(null);
    setDetailError(null);
  }

  async function saveFileEdit() {
    if (mode.kind !== 'edit' || !selectedName || !selectedFile) return;
    setSaving(true);
    try {
      if (selectedFile === SKILL_FILE) {
        // Use the SKILL.md-specific endpoint so the listing's mtime + description refresh.
        await skillsApi.update(selectedName, mode.draft);
      } else {
        await skillsApi.writeFile(selectedName, selectedFile, mode.draft);
      }
      await refreshList();
      const [d, f, fd] = await Promise.all([
        skillsApi.get(selectedName),
        skillsApi.listFiles(selectedName),
        skillsApi.getFile(selectedName, selectedFile),
      ]);
      setDetail(d);
      setFiles(f.files);
      setFileData(fd);
      setMode({ kind: 'view' });
    } catch (err) {
      setFileError(err instanceof Error ? err.message : t('skills.error.save'));
    } finally {
      setSaving(false);
    }
  }

  async function saveNewSkill() {
    if (mode.kind !== 'new-skill') return;
    const name = mode.name.trim();
    if (!SKILL_NAME_RE.test(name)) {
      setDetailError(t('skills.error.invalidName'));
      return;
    }
    setSaving(true);
    setDetailError(null);
    try {
      await skillsApi.create(name, mode.draft);
      await refreshList();
      setSelectedName(name);
      setMode({ kind: 'view' });
    } catch (err) {
      setDetailError(err instanceof Error ? err.message : t('skills.error.create'));
    } finally {
      setSaving(false);
    }
  }

  async function saveNewFile() {
    if (mode.kind !== 'new-file' || !selectedName) return;
    const filename = mode.filename.trim();
    if (!FILE_NAME_RE.test(filename)) {
      setFileError(t('skills.error.invalidFilename'));
      return;
    }
    setSaving(true);
    setFileError(null);
    try {
      await skillsApi.createFile(selectedName, filename, mode.draft || buildFileTemplate(filename));
      const f = await skillsApi.listFiles(selectedName);
      setFiles(f.files);
      setSelectedFile(filename);
      setMode({ kind: 'view' });
    } catch (err) {
      setFileError(err instanceof Error ? err.message : t('skills.error.create'));
    } finally {
      setSaving(false);
    }
  }

  async function deleteSkill() {
    if (!selectedName) return;
    setSaving(true);
    try {
      await skillsApi.delete(selectedName);
      setSelectedName(null);
      setDetail(null);
      setFiles(null);
      setSelectedFile(SKILL_FILE);
      setConfirmDelete(null);
      setMode({ kind: 'view' });
      await refreshList();
    } catch (err) {
      setDetailError(err instanceof Error ? err.message : t('skills.error.delete'));
    } finally {
      setSaving(false);
    }
  }

  async function deleteFile(filePath: string) {
    if (!selectedName) return;
    setSaving(true);
    try {
      await skillsApi.deleteFile(selectedName, filePath);
      const f = await skillsApi.listFiles(selectedName);
      setFiles(f.files);
      setSelectedFile(SKILL_FILE);
      setConfirmDelete(null);
    } catch (err) {
      setFileError(err instanceof Error ? err.message : t('skills.error.delete'));
    } finally {
      setSaving(false);
    }
  }

  async function duplicateSkill() {
    if (!selectedName) return;
    setSaving(true);
    try {
      const result = await skillsApi.duplicate(selectedName);
      await refreshList();
      setSelectedName(result.name);
      setSelectedFile(SKILL_FILE);
      setMode({ kind: 'view' });
    } catch (err) {
      setDetailError(err instanceof Error ? err.message : t('skills.error.duplicate'));
    } finally {
      setSaving(false);
    }
  }

  // ── Render ──────────────────────────────────────────────────────
  return (
    <div className="flex flex-col h-full overflow-hidden">
      {/* Header */}
      <div className="flex items-center justify-between px-4 pt-4 pb-3 shrink-0">
        <div className="flex items-center gap-2">
          <Stars size={16} className="text-[var(--text-muted)]" />
          <h3 className="text-[15px] font-medium text-[var(--text-primary)]">{t('skills.title')}</h3>
        </div>
        <button
          type="button"
          data-styled
          onClick={startNewSkill}
          className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--text-primary)] bg-[var(--bg-surface)] border border-[var(--border)] hover:bg-[var(--surface-hover)] rounded-[6px] px-2.5 py-1.5 transition-colors"
        >
          <Plus size={13} />
          {t('skills.newSkill')}
        </button>
      </div>

      {/* Three-column body */}
      <div className="flex flex-1 min-h-0 border-t border-[var(--border)]">
        {/* Skills rail */}
        <div
          className="w-[200px] shrink-0 overflow-y-auto border-e border-[var(--border)]"
          style={{ background: 'var(--bg-surface, transparent)' }}
        >
          {skills === null && (
            <div className="p-3 text-[12px] text-[var(--text-dim)]">{t('common.loading')}</div>
          )}
          {skills !== null && skills.length === 0 && !listError && (
            <div className="p-3 text-[12px] text-[var(--text-dim)]">
              {t('skills.empty.before')} <strong>{t('skills.newSkillPlus')}</strong> {t('skills.empty.after')}
            </div>
          )}
          {listError && (
            <div className="p-3 text-[12px] text-[#f87171]">{listError}</div>
          )}
          <ul className="flex flex-col">
            {skills?.map((s) => {
              const active = s.name === selectedName && mode.kind !== 'new-skill';
              return (
                <li key={s.name}>
                  <button
                    type="button"
                    data-styled
                    onClick={() => selectSkill(s.name)}
                    className={cn(
                      'w-full text-start cursor-pointer px-3 py-2.5 border-b border-[var(--border)] transition-colors',
                      active
                        ? 'bg-[var(--bg-elevated,var(--bg-elevated))]'
                        : 'hover:bg-[var(--surface-hover)]',
                    )}
                  >
                    <div className="flex items-center justify-between gap-2">
                      <span className="text-[13px] font-medium text-[var(--text-primary)] truncate">
                        {s.name}
                      </span>
                      <SkillOriginPill origin={s.origin} />
                    </div>
                    {s.description && (
                      <p className="text-[11px] text-[var(--text-muted)] mt-0.5 line-clamp-2">
                        {s.description}
                      </p>
                    )}
                    <p className="text-[10px] text-[var(--text-dim)] mt-1">
                      {relativeTime(s.mtime)}
                    </p>
                  </button>
                </li>
              );
            })}
          </ul>
        </div>

        {/* Right side — files rail + body, OR the new-skill form full-width */}
        <div className="flex-1 min-w-0 flex">
          {mode.kind === 'new-skill' ? (
            <div className="flex-1 min-w-0">
              <NewSkillForm
                name={mode.name}
                draft={mode.draft}
                onNameChange={(n) => setMode({ kind: 'new-skill', name: n, draft: mode.draft })}
                onDraftChange={(d) => setMode({ kind: 'new-skill', name: mode.name, draft: d })}
                onCancel={cancel}
                onSave={saveNewSkill}
                saving={saving}
                error={detailError}
              />
            </div>
          ) : detailLoading ? (
            <div className="p-4 text-[12px] text-[var(--text-dim)]">{t('common.loading')}</div>
          ) : detailError && !detail ? (
            <div className="p-4 text-[12px] text-[#f87171]">{detailError}</div>
          ) : !detail ? (
            <div className="flex-1 min-w-0">
              <EmptyDetail onNew={startNewSkill} />
            </div>
          ) : (
            <>
              {/* Files rail */}
              <FilesRail
                files={files}
                selectedFile={selectedFile}
                onSelect={selectFile}
                onNew={readOnly ? undefined : startNewFile}
                onDelete={(p) => setConfirmDelete({ kind: 'file', path: p })}
                readOnly={readOnly}
                disabled={mode.kind === 'edit' || mode.kind === 'new-file'}
              />

              {/* Body pane */}
              <div className="flex-1 min-w-0 flex flex-col overflow-hidden">
                <DetailHeader
                  detail={detail}
                  selectedFile={selectedFile}
                  fileData={fileData}
                  readOnly={readOnly}
                  saving={saving}
                  mode={mode}
                  onEdit={startEditFile}
                  onDelete={() => setConfirmDelete({ kind: 'skill' })}
                  onDuplicate={duplicateSkill}
                />

                {/* Inline confirms */}
                {confirmDelete?.kind === 'skill' && (
                  <ConfirmBar
                    label={t('skills.confirm.deleteSkill', { name: detail.name })}
                    onConfirm={deleteSkill}
                    onCancel={() => setConfirmDelete(null)}
                    saving={saving}
                  />
                )}
                {confirmDelete?.kind === 'file' && (
                  <ConfirmBar
                    label={t('skills.confirm.deleteFile', { path: confirmDelete.path })}
                    onConfirm={() => deleteFile(confirmDelete.path)}
                    onCancel={() => setConfirmDelete(null)}
                    saving={saving}
                  />
                )}

                {/* Body — edit / new-file / view */}
                {mode.kind === 'edit' ? (
                  <EditView
                    draft={mode.draft}
                    onDraftChange={(d) => setMode({ kind: 'edit', draft: d })}
                    onCancel={cancel}
                    onSave={saveFileEdit}
                    saving={saving}
                    error={fileError}
                  />
                ) : mode.kind === 'new-file' ? (
                  <NewFileForm
                    filename={mode.filename}
                    draft={mode.draft}
                    onFilenameChange={(n) =>
                      setMode({ kind: 'new-file', filename: n, draft: mode.draft })
                    }
                    onDraftChange={(d) =>
                      setMode({ kind: 'new-file', filename: mode.filename, draft: d })
                    }
                    onCancel={cancel}
                    onSave={saveNewFile}
                    saving={saving}
                    error={fileError}
                  />
                ) : (
                  <ReadFileBody
                    fileData={fileData}
                    loading={fileLoading}
                    error={fileError}
                  />
                )}
              </div>
            </>
          )}
        </div>
      </div>
    </div>
  );
}

/* ───────────────────────── Sub-views ─────────────────────────────── */

function SkillOriginPill({ origin }: { origin: SkillListEntry['origin'] }) {
  const { t } = useT();
  if (origin === 'workspace') {
    return (
      <span
        className="shrink-0 text-[10px] px-1.5 py-0.5 rounded-full border text-[var(--badge-builtin-fg)] border-[var(--status-update-bg)] bg-[var(--status-update-bg)]"
        title={t('skills.origin.workspaceTitle')}
      >
        {t('skills.origin.workspace')}
      </span>
    );
  }
  if (origin === 'builtin') {
    return (
      <span
        className="shrink-0 inline-flex items-center gap-0.5 text-[10px] px-1.5 py-0.5 rounded-full border text-[var(--badge-builtin-fg)] border-[var(--status-update-bg)] bg-[var(--status-update-bg)]"
        title={t('skills.origin.builtinTitle')}
      >
        <Lock size={9} />
        {t('skills.origin.builtin')}
      </span>
    );
  }
  return (
    <span className="shrink-0 text-[10px] px-1.5 py-0.5 rounded-full border text-[#34d399] border-[var(--status-success-border)] bg-[var(--status-success-bg)]">
      {t('skills.origin.custom')}
    </span>
  );
}

function EmptyDetail({ onNew }: { onNew: () => void }) {
  const { t } = useT();
  return (
    <div className="flex flex-col items-center justify-center py-12 px-4 text-center w-full">
      <Stars size={32} className="text-[var(--text-dim)] mb-3" />
      <p className="text-[14px] text-[var(--text-muted)]">{t('skills.noneSelected')}</p>
      <p className="text-[12px] text-[var(--text-dim)] mt-1 mb-3">
        {t('skills.noneSelectedHint')}
      </p>
      <button
        type="button"
        data-styled
        onClick={onNew}
        className="cursor-pointer text-[12px] text-[var(--text-primary)] bg-[var(--bg-surface)] border border-[var(--border)] rounded-[6px] px-3 py-1.5"
      >
        {t('skills.newSkillPlus')}
      </button>
    </div>
  );
}

function FilesRail({
  files,
  selectedFile,
  onSelect,
  onNew,
  onDelete,
  readOnly,
  disabled,
}: {
  files: SkillFileEntry[] | null;
  selectedFile: string;
  onSelect: (p: string) => void;
  onNew?: () => void;
  onDelete: (p: string) => void;
  readOnly: boolean;
  disabled: boolean;
}) {
  const { t } = useT();
  return (
    <div
      className="w-[200px] shrink-0 overflow-y-auto border-e border-[var(--border)]"
      style={{ background: 'var(--bg-surface, transparent)' }}
    >
      <div className="flex items-center justify-between gap-2 px-3 py-2 border-b border-[var(--border)] sticky top-0 bg-[var(--bg-surface,var(--surface-canvas))] z-10">
        <span className="text-[10px] uppercase tracking-wider text-[var(--text-dim)]">
          {t('skills.files.heading')} {files ? `(${files.length})` : ''}
        </span>
        {onNew && (
          <button
            type="button"
            data-styled
            onClick={onNew}
            disabled={disabled}
            title={t('skills.files.addTitle')}
            className="cursor-pointer flex items-center gap-1 text-[11px] text-[var(--text-muted)] hover:text-[var(--text-primary)] disabled:opacity-50"
          >
            <Plus size={12} />
            {t('skills.files.add')}
          </button>
        )}
      </div>
      {files === null && (
        <div className="p-3 text-[11px] text-[var(--text-dim)]">{t('common.loading')}</div>
      )}
      <ul className="flex flex-col">
        {files?.map((f) => {
          const active = f.path === selectedFile;
          const canDelete = !readOnly && f.path !== SKILL_FILE;
          return (
            <li key={f.path}>
              <div
                className={cn(
                  'group flex items-center justify-between gap-1 px-3 py-2 border-b border-[var(--border)] transition-colors',
                  active
                    ? 'bg-[var(--bg-elevated,var(--bg-elevated))]'
                    : 'hover:bg-[var(--surface-hover)]',
                )}
              >
                <button
                  type="button"
                  data-styled
                  onClick={() => onSelect(f.path)}
                  className="cursor-pointer flex-1 text-start min-w-0"
                >
                  <div className="flex items-center gap-1.5 min-w-0">
                    <FileText size={11} className="shrink-0 text-[var(--text-dim)]" />
                    <span
                      className={cn(
                        'text-[12px] truncate',
                        f.path === SKILL_FILE
                          ? 'text-[var(--text-primary)] font-medium'
                          : 'text-[var(--text-primary)]',
                      )}
                    >
                      {f.path}
                    </span>
                  </div>
                  <div className="text-[10px] text-[var(--text-dim)] mt-0.5">
                    {relativeTime(f.mtime)} · {formatBytes(f.size)}
                  </div>
                </button>
                {canDelete && (
                  <button
                    type="button"
                    data-styled
                    onClick={(e) => {
                      e.stopPropagation();
                      onDelete(f.path);
                    }}
                    disabled={disabled}
                    title={t('skills.files.deleteTitle')}
                    className="cursor-pointer p-1 text-[var(--text-dim)] opacity-0 group-hover:opacity-100 hover:text-[#f87171] disabled:opacity-50 transition-opacity"
                  >
                    <Trash2 size={11} />
                  </button>
                )}
              </div>
            </li>
          );
        })}
      </ul>
    </div>
  );
}

function DetailHeader({
  detail,
  selectedFile,
  fileData,
  readOnly,
  saving,
  mode,
  onEdit,
  onDelete,
  onDuplicate,
}: {
  detail: SkillDetail;
  selectedFile: string;
  fileData: SkillFileDetail | null;
  readOnly: boolean;
  saving: boolean;
  mode: Mode;
  onEdit: () => void;
  onDelete: () => void;
  onDuplicate: () => void;
}) {
  const { t } = useT();
  const isEditingOrNew = mode.kind === 'edit' || mode.kind === 'new-file';
  const fileIsText = fileData?.encoding === 'utf-8';

  return (
    <div className="flex items-start justify-between gap-3 px-4 pt-4 pb-3 border-b border-[var(--border)] shrink-0">
      <div className="min-w-0">
        <div className="flex items-center gap-2">
          <h4 className="text-[15px] font-medium text-[var(--text-primary)] truncate">
            {detail.name}
          </h4>
          <SkillOriginPill origin={detail.origin} />
        </div>
        <p className="text-[11px] text-[var(--text-dim)] mt-0.5">
          {selectedFile} · {t('skills.detail.lastEdited')}{' '}
          {fileData ? relativeTime(fileData.mtime) : relativeTime(detail.mtime)}
        </p>
      </div>
      {!isEditingOrNew && (
        <div className="flex items-center gap-2 shrink-0">
          {readOnly ? (
            <button
              type="button"
              data-styled
              onClick={onDuplicate}
              disabled={saving}
              title={t('skills.detail.duplicateTitle')}
              className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--text-primary)] bg-[var(--bg-surface)] border border-[var(--border)] hover:bg-[var(--surface-hover)] rounded-[6px] px-2.5 py-1.5 disabled:opacity-50"
            >
              <Copy size={12} />
              {saving ? t('skills.detail.duplicating') : t('skills.detail.duplicate')}
            </button>
          ) : (
            <>
              {fileIsText && (
                <button
                  type="button"
                  data-styled
                  onClick={onEdit}
                  className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--text-primary)] bg-[var(--bg-surface)] border border-[var(--border)] hover:bg-[var(--surface-hover)] rounded-[6px] px-2.5 py-1.5"
                >
                  <Pencil size={12} />
                  {t('common.edit')}
                </button>
              )}
              <button
                type="button"
                data-styled
                onClick={onDelete}
                disabled={saving}
                title={t('skills.detail.deleteTitle')}
                className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[#f87171] bg-transparent border border-[var(--status-error-bg-solid)] hover:bg-[var(--status-error-bg-solid)] rounded-[6px] px-2.5 py-1.5"
              >
                <Trash2 size={12} />
                {t('common.delete')}
              </button>
            </>
          )}
        </div>
      )}
    </div>
  );
}

function ConfirmBar({
  label,
  onConfirm,
  onCancel,
  saving,
}: {
  label: string;
  onConfirm: () => void;
  onCancel: () => void;
  saving: boolean;
}) {
  const { t } = useT();
  return (
    <div className="px-4 py-3 border-b border-[var(--border)] bg-[var(--status-error-bg-solid)] shrink-0">
      <p className="text-[12px] text-[#f87171] mb-2">{label}</p>
      <div className="flex items-center gap-2">
        <button
          type="button"
          data-styled
          onClick={onConfirm}
          disabled={saving}
          className="cursor-pointer text-[12px] text-white bg-[#dc2626] hover:bg-[#b91c1c] rounded-[6px] px-2.5 py-1.5 disabled:opacity-50"
        >
          {saving ? t('skills.deleting') : t('common.delete')}
        </button>
        <button
          type="button"
          data-styled
          onClick={onCancel}
          disabled={saving}
          className="cursor-pointer text-[12px] text-[var(--text-muted)] bg-transparent hover:text-[var(--text-primary)] rounded-[6px] px-2.5 py-1.5"
        >
          {t('common.cancel')}
        </button>
      </div>
    </div>
  );
}

function ReadFileBody({
  fileData,
  loading,
  error,
}: {
  fileData: SkillFileDetail | null;
  loading: boolean;
  error: string | null;
}) {
  const { t } = useT();
  if (loading) {
    return <div className="p-4 text-[12px] text-[var(--text-dim)]">{t('common.loading')}</div>;
  }
  if (error) {
    return <div className="p-4 text-[12px] text-[#f87171]">{error}</div>;
  }
  if (!fileData) {
    return <div className="p-4 text-[12px] text-[var(--text-dim)]">{t('skills.file.noneSelected')}</div>;
  }
  if (fileData.encoding === 'binary') {
    return (
      <div className="flex-1 flex items-center justify-center p-6">
        <div className="text-center max-w-[320px]">
          <FileText size={28} className="mx-auto text-[var(--text-dim)] mb-2" />
          <p className="text-[13px] text-[var(--text-muted)]">
            {t('skills.file.binary', { size: formatBytes(fileData.size) })}
          </p>
          <p className="text-[11px] text-[var(--text-dim)] mt-1">
            {t('skills.file.binaryModified', { ago: relativeTime(fileData.mtime) })}
          </p>
        </div>
      </div>
    );
  }
  return (
    <pre
      className="flex-1 overflow-auto px-4 py-3 text-[12px] text-[var(--text-primary)] whitespace-pre-wrap break-words"
      style={{ fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Monaco, monospace' }}
    >
      {fileData.body}
    </pre>
  );
}

function EditView({
  draft,
  onDraftChange,
  onCancel,
  onSave,
  saving,
  error,
}: {
  draft: string;
  onDraftChange: (s: string) => void;
  onCancel: () => void;
  onSave: () => void;
  saving: boolean;
  error: string | null;
}) {
  const { t } = useT();
  return (
    <div className="flex flex-col flex-1 min-h-0">
      <div className="flex items-center justify-end gap-2 px-4 py-2 border-b border-[var(--border)] shrink-0">
        <button
          type="button"
          data-styled
          onClick={onSave}
          disabled={saving}
          className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--accent-btn-text)] bg-[var(--accent-btn-bg)] hover:bg-[var(--accent-btn-bg-hover)] rounded-[6px] px-2.5 py-1.5 disabled:opacity-50"
        >
          <Save size={12} />
          {saving ? t('common.saving') : t('common.save')}
        </button>
        <button
          type="button"
          data-styled
          onClick={onCancel}
          disabled={saving}
          className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--text-muted)] bg-transparent hover:text-[var(--text-primary)] rounded-[6px] px-2.5 py-1.5"
        >
          <X size={12} />
          {t('common.cancel')}
        </button>
      </div>
      {error && (
        <div className="px-4 py-2 text-[12px] text-[#f87171] border-b border-[var(--border)] shrink-0">
          {error}
        </div>
      )}
      <textarea
        value={draft}
        onChange={(e) => onDraftChange(e.target.value)}
        spellCheck={false}
        className="flex-1 w-full resize-none outline-none p-4 text-[12px] text-[var(--text-primary)] bg-transparent"
        style={{
          fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Monaco, monospace',
          lineHeight: '1.5',
        }}
      />
    </div>
  );
}

function NewSkillForm({
  name,
  draft,
  onNameChange,
  onDraftChange,
  onCancel,
  onSave,
  saving,
  error,
}: {
  name: string;
  draft: string;
  onNameChange: (s: string) => void;
  onDraftChange: (s: string) => void;
  onCancel: () => void;
  onSave: () => void;
  saving: boolean;
  error: string | null;
}) {
  const { t } = useT();
  const nameValid = SKILL_NAME_RE.test(name.trim());
  return (
    <div className="flex flex-col h-full">
      <div className="flex items-center justify-between gap-3 px-4 pt-4 pb-3 border-b border-[var(--border)]">
        <h4 className="text-[15px] font-medium text-[var(--text-primary)]">{t('skills.newSkill')}</h4>
        <div className="flex items-center gap-2 shrink-0">
          <button
            type="button"
            data-styled
            onClick={onSave}
            disabled={saving || !nameValid}
            className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--accent-btn-text)] bg-[var(--accent-btn-bg)] hover:bg-[var(--accent-btn-bg-hover)] rounded-[6px] px-2.5 py-1.5 disabled:opacity-50"
          >
            <Save size={12} />
            {saving ? t('skills.creating') : t('skills.create')}
          </button>
          <button
            type="button"
            data-styled
            onClick={onCancel}
            disabled={saving}
            className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--text-muted)] bg-transparent hover:text-[var(--text-primary)]"
          >
            <X size={12} />
            {t('common.cancel')}
          </button>
        </div>
      </div>

      <div className="px-4 pt-3 pb-2 border-b border-[var(--border)]">
        <label className="block text-[11px] text-[var(--text-muted)] mb-1" htmlFor="skill-name">
          {t('skills.form.nameLabel')}
        </label>
        <input
          id="skill-name"
          type="text"
          value={name}
          onChange={(e) => onNameChange(e.target.value)}
          placeholder="my-skill"
          spellCheck={false}
          className="w-full text-[13px] text-[var(--text-primary)] bg-[var(--bg-surface)] border border-[var(--border)] rounded-[6px] px-2.5 py-1.5 outline-none focus:border-[var(--text-muted)]"
        />
        {!nameValid && name.length > 0 && (
          <p className="text-[11px] text-[#f87171] mt-1">
            {t('skills.form.nameHint')}
          </p>
        )}
      </div>

      {error && (
        <div className="px-4 py-2 text-[12px] text-[#f87171] border-b border-[var(--border)]">
          {error}
        </div>
      )}

      <textarea
        value={draft}
        onChange={(e) => onDraftChange(e.target.value)}
        spellCheck={false}
        className="flex-1 w-full resize-none outline-none p-4 text-[12px] text-[var(--text-primary)] bg-transparent"
        style={{
          fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Monaco, monospace',
          lineHeight: '1.5',
        }}
      />
    </div>
  );
}

function NewFileForm({
  filename,
  draft,
  onFilenameChange,
  onDraftChange,
  onCancel,
  onSave,
  saving,
  error,
}: {
  filename: string;
  draft: string;
  onFilenameChange: (s: string) => void;
  onDraftChange: (s: string) => void;
  onCancel: () => void;
  onSave: () => void;
  saving: boolean;
  error: string | null;
}) {
  const { t } = useT();
  const filenameValid = FILE_NAME_RE.test(filename.trim());
  return (
    <div className="flex flex-col flex-1 min-h-0">
      <div className="flex items-center justify-between gap-3 px-4 py-2 border-b border-[var(--border)] shrink-0">
        <span className="text-[12px] text-[var(--text-muted)]">{t('skills.form.newFile')}</span>
        <div className="flex items-center gap-2 shrink-0">
          <button
            type="button"
            data-styled
            onClick={onSave}
            disabled={saving || !filenameValid}
            className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--accent-btn-text)] bg-[var(--accent-btn-bg)] hover:bg-[var(--accent-btn-bg-hover)] rounded-[6px] px-2.5 py-1.5 disabled:opacity-50"
          >
            <Save size={12} />
            {saving ? t('skills.creating') : t('skills.create')}
          </button>
          <button
            type="button"
            data-styled
            onClick={onCancel}
            disabled={saving}
            className="cursor-pointer flex items-center gap-1.5 text-[12px] text-[var(--text-muted)] bg-transparent hover:text-[var(--text-primary)]"
          >
            <X size={12} />
            {t('common.cancel')}
          </button>
        </div>
      </div>

      <div className="px-4 pt-3 pb-2 border-b border-[var(--border)] shrink-0">
        <label className="block text-[11px] text-[var(--text-muted)] mb-1" htmlFor="new-filename">
          {t('skills.form.filenameLabel')}
        </label>
        <input
          id="new-filename"
          type="text"
          value={filename}
          onChange={(e) => onFilenameChange(e.target.value)}
          placeholder="notes.md"
          spellCheck={false}
          className="w-full text-[13px] text-[var(--text-primary)] bg-[var(--bg-surface)] border border-[var(--border)] rounded-[6px] px-2.5 py-1.5 outline-none focus:border-[var(--text-muted)]"
        />
        {!filenameValid && filename.length > 0 && (
          <p className="text-[11px] text-[#f87171] mt-1">
            {t('skills.form.filenameHint')}
          </p>
        )}
      </div>

      {error && (
        <div className="px-4 py-2 text-[12px] text-[#f87171] border-b border-[var(--border)] shrink-0">
          {error}
        </div>
      )}

      <textarea
        value={draft}
        onChange={(e) => onDraftChange(e.target.value)}
        spellCheck={false}
        placeholder={t('skills.form.fileContentsPlaceholder')}
        className="flex-1 w-full resize-none outline-none p-4 text-[12px] text-[var(--text-primary)] bg-transparent"
        style={{
          fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Monaco, monospace',
          lineHeight: '1.5',
        }}
      />
    </div>
  );
}
