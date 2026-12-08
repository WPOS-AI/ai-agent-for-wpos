/* Ticket attachments (ISS-1638 RB-08): the "Attach file" control and chips
   shared by the Report a Bug form and the Support reply composer, and the
   thread renderer that shows what was attached.

   Files travel inline as base64 on POST /tickets and POST /tickets/:id/responses
   and are stored server-side in ticket_attachments. The limits below mirror
   the backend's (routes/tickets.js parseUserAttachments) so the user hears
   about a problem before the upload, not after it. */
import * as React from 'react';
import { ticketsApi } from '../../services/api';
import type { TicketAttachmentUpload, TicketFile } from '../../types';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

/** Per ticket, across the report and every reply. */
export const MAX_TICKET_FILES = 5;
export const MAX_TICKET_FILE_BYTES = 10 * 1024 * 1024;
export const TICKET_FILE_ACCEPT = 'image/png,image/jpeg,image/gif,image/webp,application/pdf,text/plain,.txt,.log';

const ALLOWED_TYPES = new Set(['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain']);
const TYPE_ALIASES: Record<string, string> = { 'image/jpg': 'image/jpeg', 'text/x-log': 'text/plain', 'text/log': 'text/plain' };

/** The MIME type a file is sent as, or null when it can't be attached. */
export function ticketFileType(file: File): string | null {
  let type = (file.type || '').split(';')[0].trim().toLowerCase();
  type = TYPE_ALIASES[type] ?? type;
  if (!type && /\.(log|txt)$/i.test(file.name)) type = 'text/plain';
  return ALLOWED_TYPES.has(type) ? type : null;
}

export function formatBytes(n: number): string {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${Math.round(n / 1024)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

/**
 * Add `incoming` to `current`, keeping only what may be attached. `max` is how
 * many files this message may still carry (5 minus what the ticket already has).
 * Returns the new list plus one message naming the first problem, or null.
 */
export function addTicketFiles(current: File[], incoming: File[], max = MAX_TICKET_FILES): { files: File[]; error: string | null } {
  const files = [...current];
  let error: string | null = null;
  for (const f of incoming) {
    if (!ticketFileType(f)) { error ??= translate('support.files.badType', { name: f.name }); continue; }
    if (f.size > MAX_TICKET_FILE_BYTES) { error ??= translate('support.files.tooLarge', { name: f.name, mb: MAX_TICKET_FILE_BYTES / (1024 * 1024) }); continue; }
    if (f.size === 0) { error ??= translate('support.files.empty', { name: f.name }); continue; }
    if (files.length >= max) { error ??= translate('support.files.tooMany', { max: MAX_TICKET_FILES }); break; }
    files.push(f);
  }
  return { files, error };
}

/** Image files on the clipboard, renamed so a pasted "image.png" is recognisable. */
export function clipboardImages(data: DataTransfer | null): File[] {
  if (!data) return [];
  const out: File[] = [];
  for (const item of Array.from(data.items || [])) {
    if (item.kind !== 'file' || !item.type.startsWith('image/')) continue;
    const f = item.getAsFile();
    if (!f) continue;
    const ext = (f.type.split('/')[1] || 'png').replace('jpeg', 'jpg');
    out.push(new File([f], `pasted-screenshot-${Date.now()}-${out.length + 1}.${ext}`, { type: f.type }));
  }
  return out;
}

function readBase64(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => {
      const s = String(reader.result || '');
      resolve(s.slice(s.indexOf(',') + 1));
    };
    reader.onerror = () => reject(reader.error || new Error(translate('support.files.readFailed', { name: file.name })));
    reader.readAsDataURL(file);
  });
}

export async function toAttachmentPayload(files: File[]): Promise<TicketAttachmentUpload[]> {
  return Promise.all(files.map(async (f) => ({
    name: f.name,
    contentType: ticketFileType(f) || f.type,
    dataBase64: await readBase64(f),
  })));
}

const PaperclipIcon = () => (
  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden>
    <path d="M21 11.5l-8.6 8.6a5.5 5.5 0 0 1-7.8-7.8l8.6-8.6a3.7 3.7 0 0 1 5.2 5.2l-8.6 8.6a1.8 1.8 0 0 1-2.6-2.6l7.9-7.9" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" />
  </svg>
);

/** "Attach file" — a div with role=button (WP admin strips <button> fills),
 *  driving a hidden file input. `compact` renders the icon-only variant. */
export function AttachFileButton({
  onFiles, disabled = false, compact = false,
}: { onFiles: (files: File[]) => void; disabled?: boolean; compact?: boolean }) {
  const { t } = useT();
  const inputRef = React.useRef<HTMLInputElement>(null);
  const open = () => { if (!disabled) inputRef.current?.click(); };
  return (
    <>
      <input
        ref={inputRef}
        type="file"
        multiple
        accept={TICKET_FILE_ACCEPT}
        data-testid="ticket-file-input"
        style={{ display: 'none' }}
        onChange={(e) => {
          const list = Array.from(e.target.files || []);
          e.target.value = '';
          if (list.length) onFiles(list);
        }}
      />
      <div
        role="button"
        tabIndex={disabled ? -1 : 0}
        aria-label={t('support.files.attach')}
        aria-disabled={disabled || undefined}
        title={t('support.files.attachTitle')}
        onClick={open}
        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } }}
        style={{
          display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 6,
          height: compact ? 34 : 32, width: compact ? 34 : undefined,
          padding: compact ? 0 : '0 12px', borderRadius: compact ? 'var(--radius-md)' : 8,
          boxSizing: 'border-box', outline: 'none', userSelect: 'none', flexShrink: 0,
          cursor: disabled ? 'not-allowed' : 'pointer', opacity: disabled ? 0.5 : 1,
          fontSize: 12.5, fontWeight: 600, lineHeight: 'normal',
          background: compact ? 'transparent' : 'var(--bg-elevated)',
          color: compact ? 'var(--text-placeholder)' : 'var(--text-body)',
          border: compact ? 'none' : '1px solid var(--border-input)',
        }}
      >
        <PaperclipIcon />
        {!compact && t('support.files.attach')}
      </div>
    </>
  );
}

/** Chips for files picked but not yet sent: name, size, and a remove ×. */
export function AttachmentChips({ files, onRemove }: { files: File[]; onRemove: (index: number) => void }) {
  const { t } = useT();
  if (!files.length) return null;
  return (
    <ul aria-label={t('support.files.attachedList')} style={{ listStyle: 'none', margin: 0, padding: 0, display: 'flex', flexWrap: 'wrap', gap: 6 }}>
      {files.map((f, i) => (
        <li
          key={`${f.name}-${i}`}
          style={{
            display: 'inline-flex', alignItems: 'center', gap: 6, maxWidth: '100%',
            height: 28, paddingBlock: '0 0', paddingInline: '10px 6px', borderRadius: 999, boxSizing: 'border-box',
            background: 'var(--bg-elevated)', border: '1px solid var(--border-input)',
            fontSize: 12, color: 'var(--text-body)',
          }}
        >
          <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', maxWidth: 180 }} title={f.name}>{f.name}</span>
          <span style={{ color: 'var(--text-placeholder)', flexShrink: 0 }}>{formatBytes(f.size)}</span>
          <span
            role="button"
            tabIndex={0}
            aria-label={t('support.files.remove', { name: f.name })}
            onClick={() => onRemove(i)}
            onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onRemove(i); } }}
            style={{
              display: 'inline-flex', alignItems: 'center', justifyContent: 'center',
              width: 18, height: 18, borderRadius: '50%', cursor: 'pointer', flexShrink: 0,
              color: 'var(--text-placeholder)',
            }}
          >
            <svg width="10" height="10" viewBox="0 0 10 10" fill="none" aria-hidden>
              <path d="M2 2l6 6M8 2l-6 6" stroke="currentColor" strokeWidth="1.5" strokeLinecap="round" />
            </svg>
          </span>
        </li>
      ))}
    </ul>
  );
}

/* ── Thread rendering ─────────────────────────────────────────── */

function TicketImage({ ticketId, file }: { ticketId: string; file: TicketFile }) {
  const { t } = useT();
  const [url, setUrl] = React.useState<string | null>(null);
  const [failed, setFailed] = React.useState(false);
  React.useEffect(() => {
    let objectUrl: string | null = null;
    let live = true;
    ticketsApi.attachmentBlob(ticketId, file.id)
      .then((blob) => {
        if (!live) return;
        objectUrl = URL.createObjectURL(blob);
        setUrl(objectUrl);
      })
      .catch(() => { if (live) setFailed(true); });
    return () => { live = false; if (objectUrl) URL.revokeObjectURL(objectUrl); };
  }, [ticketId, file.id]);

  const box: React.CSSProperties = {
    width: 96, height: 72, borderRadius: 8, overflow: 'hidden', flexShrink: 0,
    background: 'var(--border-composer)', border: '1px solid var(--border-input)',
    display: 'flex', alignItems: 'center', justifyContent: 'center',
    fontSize: 11, color: 'var(--text-placeholder)',
  };
  if (failed) return <div style={box} title={file.name}>{t('support.files.unavailable')}</div>;
  if (!url) return <div style={box} aria-busy="true" title={file.name}>{t('common.loading')}</div>;
  return (
    <a href={url} target="_blank" rel="noopener noreferrer" aria-label={t('support.files.openFull', { name: file.name })} title={file.name} style={box}>
      <img src={url} alt={file.name} style={{ width: '100%', height: '100%', objectFit: 'cover', display: 'block' }} />
    </a>
  );
}

function TicketFileLink({ ticketId, file }: { ticketId: string; file: TicketFile }) {
  const { t } = useT();
  const [busy, setBusy] = React.useState(false);
  const [failed, setFailed] = React.useState(false);
  const download = async () => {
    if (busy) return;
    setBusy(true);
    setFailed(false);
    try {
      const blob = await ticketsApi.attachmentBlob(ticketId, file.id);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = file.name;
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 10_000);
    } catch {
      setFailed(true);
    } finally {
      setBusy(false);
    }
  };
  return (
    <div
      role="button"
      tabIndex={0}
      aria-label={t('support.files.download', { name: file.name })}
      onClick={download}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); download(); } }}
      style={{
        display: 'inline-flex', alignItems: 'center', gap: 6, maxWidth: 240,
        height: 30, padding: '0 10px', borderRadius: 8, boxSizing: 'border-box',
        background: 'var(--bg-elevated)', border: '1px solid var(--border-input)',
        fontSize: 12, color: failed ? '#f87171' : 'var(--text-body)', cursor: busy ? 'wait' : 'pointer',
      }}
    >
      <PaperclipIcon />
      <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{file.name}</span>
      <span style={{ color: 'var(--text-placeholder)', flexShrink: 0 }}>{failed ? t('support.files.retry') : formatBytes(file.size)}</span>
    </div>
  );
}

/** Attachments under one message: images as thumbnails, the rest as links. */
export function TicketFileList({ ticketId, files, align = 'flex-end' }: { ticketId: string; files: TicketFile[]; align?: 'flex-start' | 'flex-end' }) {
  if (!files.length) return null;
  return (
    <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, justifyContent: align, maxWidth: '82%' }}>
      {files.map((f) => (f.type.startsWith('image/')
        ? <TicketImage key={f.id} ticketId={ticketId} file={f} />
        : <TicketFileLink key={f.id} ticketId={ticketId} file={f} />))}
    </div>
  );
}
