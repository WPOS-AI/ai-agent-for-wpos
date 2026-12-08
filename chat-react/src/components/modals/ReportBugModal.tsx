import * as React from 'react';
import * as ReactDOM from 'react-dom';
import { useBugRecorder } from '../../context/BugRecorderContext';
import { ApiError, fileApi, refreshConnectionToken, TimeoutError } from '../../services/api';
import { reportErrorMessage } from './reportErrorMessage';
import { t } from '../../i18n';
import { useT } from '../../i18n/react';
import { useChat } from '../../context/ChatContext';
import { useLayout } from '../../context/LayoutContext';
import { ticketFocusBus } from '../../services/ticketFocusBus';
import { bugPrefillBus } from '../../services/bugPrefillBus';
import { getConsoleLogs } from '../../services/consoleCapture';
import { captureBugReported } from '../../utils/analytics';
import { AttachFileButton, AttachmentChips, addTicketFiles, clipboardImages, toAttachmentPayload } from '../support/ticketFiles';

/* Figma (2582:3830): Report a Bug modal — 846×615 (741 with recording), centered overlay.
   Overlay: var(--bg-base) a=0.74, covers only the right section (not left panel).
   Modal: bg var(--bg-elevated), stroke var(--border-input) 1px, cornerRadius 12, padding 30px (40px bottom). */

type TabId = 'bug' | 'feature' | 'question';
type Severity = 'blocker' | 'workaround' | 'minor';

// ── Icons ──────────────────────────────────────────────────────

function VideoRecorderIcon({ size = 18, sw = 1.6 }: { size?: number; sw?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 18 18" fill="none">
      <path d="M16.5 6.69853C16.5 6.24417 16.5 6.01699 16.4102 5.91179C16.3322 5.82051 16.2152 5.77207 16.0956 5.78149C15.9577 5.79234 15.797 5.95298 15.4757 6.27426L12.75 9L15.4757 11.7257C15.797 12.047 15.9577 12.2077 16.0956 12.2185C16.2152 12.2279 16.3322 12.1795 16.4102 12.0882C16.5 11.983 16.5 11.7558 16.5 11.3015V6.69853Z" stroke="currentColor" strokeWidth={sw} strokeLinecap="round" strokeLinejoin="round"/>
      <path d="M1.5 7.35C1.5 6.08988 1.5 5.45982 1.74524 4.97852C1.96095 4.55516 2.30516 4.21095 2.72852 3.99524C3.20982 3.75 3.83988 3.75 5.1 3.75H9.15C10.4101 3.75 11.0402 3.75 11.5215 3.99524C11.9448 4.21095 12.289 4.55516 12.5048 4.97852C12.75 5.45982 12.75 6.08988 12.75 7.35V10.65C12.75 11.9101 12.75 12.5402 12.5048 13.0215C12.289 13.4448 11.9448 13.7891 11.5215 14.0048C11.0402 14.25 10.4101 14.25 9.15 14.25H5.1C3.83988 14.25 3.20982 14.25 2.72852 14.0048C2.30516 13.7891 1.96095 13.4448 1.74524 13.0215C1.5 12.5402 1.5 11.9101 1.5 10.65V7.35Z" stroke="currentColor" strokeWidth={sw} strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function PlayTriangleIcon({ size = 24 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 24 24" fill="none">
      <path d="M8 5.14v13.72a1 1 0 0 0 1.5.86l11.04-6.86a1 1 0 0 0 0-1.72L9.5 4.28a1 1 0 0 0-1.5.86Z" fill="currentColor" />
    </svg>
  );
}

function CloseXIcon() {
  return (
    <svg width="12" height="12" viewBox="0 0 12 12" fill="none">
      <path d="M3 3L9 9M9 3L3 9" stroke="var(--text-body)" strokeWidth="1.2" strokeLinecap="round" />
    </svg>
  );
}

function StopSquareIcon() {
  return (
    <svg width="12" height="12" viewBox="0 0 12 12" fill="none">
      <rect x="1" y="1" width="10" height="10" rx="2" fill="currentColor" />
    </svg>
  );
}

function MicIcon({ active }: { active?: boolean }) {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
      <rect x="4.5" y="1" width="5" height="8" rx="2.5" stroke={active ? 'var(--report-accent)' : '#6e6e73'} strokeWidth="1.2" />
      <path d="M2.5 6.5C2.5 6.5 2.5 10 7 10C11.5 10 11.5 6.5 11.5 6.5" stroke={active ? 'var(--report-accent)' : '#6e6e73'} strokeWidth="1.2" strokeLinecap="round" />
      <path d="M7 10V13" stroke={active ? 'var(--report-accent)' : '#6e6e73'} strokeWidth="1.2" strokeLinecap="round" />
      {!active && <path d="M1.5 1.5L12.5 12.5" stroke="#ef4444" strokeWidth="1.4" strokeLinecap="round" />}
    </svg>
  );
}

// ── Constants ──────────────────────────────────────────────────

const TABS: { id: TabId; labelKey: string }[] = [
  { id: 'bug', labelKey: 'modals.reportBug.tab.bug' },
  { id: 'feature', labelKey: 'modals.reportBug.tab.feature' },
  { id: 'question', labelKey: 'modals.reportBug.tab.question' },
];

const SEVERITIES: { id: Severity; labelKey: string }[] = [
  { id: 'blocker', labelKey: 'modals.reportBug.severity.blocker' },
  { id: 'workaround', labelKey: 'modals.reportBug.severity.workaround' },
  { id: 'minor', labelKey: 'modals.reportBug.severity.minor' },
];

const FONT = 'var(--font-geist)';

export const TITLE_MAX = 150;

/* Unsent report, kept at module level so closing the Report a Bug tab (which
   unmounts this form) doesn't throw away what the user typed (RB-07). Cleared
   only when the report is sent. */
const draft: { tab: TabId; title: string; description: string; severity: Severity | null; files: File[] } = {
  tab: 'bug', title: '', description: '', severity: null, files: [],
};

/* Right-panel tab title for the selected ticket type. Lives beside the draft so
   the tab bar (outside this form) can follow the type live. */
const TAB_TITLES: Record<TabId, string> = { bug: 'modals.reportBug.tabTitle.bug', feature: 'modals.reportBug.tabTitle.feature', question: 'modals.reportBug.tabTitle.question' };
const kindListeners = new Set<() => void>();
export const ticketTabTitle = (): string => t(TAB_TITLES[draft.tab]);
export const subscribeTicketKind = (fn: () => void) => { kindListeners.add(fn); return () => { kindListeners.delete(fn); }; };

/* Selected pill: accent ring + tint, so the choice reads at a glance (RB-11). */
function pillStyle(selected: boolean): React.CSSProperties {
  return {
    background: selected ? 'var(--border-composer)' : 'var(--bg-elevated)',
    color: selected ? 'var(--text-primary)' : 'var(--text-body)',
    border: `1px solid ${selected ? 'var(--border-input)' : 'var(--border-composer)'}`,
    fontWeight: selected ? 600 : 500,
  };
}

// ── Global recording indicator ─────────────────────────────────
//
// Rendered once at the app root (see AppShell) so the red border + Stop bar
// stay on screen for the WHOLE recording, independent of which tab is open —
// the capture keeps running while the user navigates the UI to reproduce the
// bug, and they can stop it from anywhere. Portals into #ewb-right-section so
// it frames only the content area, not the left rail.
export function RecordingOverlay() {
  const recorder = useBugRecorder();
  const { t } = useT();
  if (recorder.state !== 'recording') return null;

  /* Portal into the FULL app-shell (left rail + conversations + right
     section), not just #ewb-right-section — otherwise the red recording frame
     stops at the chat column and leaves the left-side panel uncovered. The
     shell is position:relative, so the inset:0 border below spans the whole
     app. Falls back to the right section, then null (renders in place). */
  const portalTarget =
    document.getElementById('ewb-app-shell') ||
    document.getElementById('ewb-right-section');
  const ui = (
    <>
      {/* Red border around the content area */}
      <div
        className="rbm-red-border"
        style={{
          position: 'absolute',
          inset: 0,
          zIndex: 99998,
          pointerEvents: 'none',
          border: '3px solid #ef4444',
          borderRadius: 0,
        }}
      />

      {/* Bottom recording bar: at the top it covered the right panel's tab
          strip (RB-05). The full-width container is click-through
          (pointerEvents:none) so the strip beneath it stays interactive while
          recording; only the bar itself takes pointer events. */}
      <div
        className="absolute bottom-0 inset-x-0 z-[99999] flex justify-center"
        style={{ padding: '0 20px 16px', pointerEvents: 'none' }}
      >
        <div
          className="rbm-recording-bar"
          style={{
            pointerEvents: 'auto',
            display: 'flex',
            alignItems: 'center',
            gap: 10,
            height: 40,
            padding: '0 14px',
            borderRadius: 10,
            fontFamily: FONT,
            fontSize: 13,
            fontWeight: 500,
            boxShadow: '0 4px 24px rgba(0,0,0,0.6)',
          }}
        >
          {/* Pulsing red dot */}
          <span
            className="rbm-recording-dot"
            style={{ width: 8, height: 8, borderRadius: '50%', background: '#ef4444', flexShrink: 0 }}
          />

          {/* Timer */}
          <span
            style={{
              color: recorder.isNearLimit ? '#ef4444' : 'var(--text-primary)',
              fontVariantNumeric: 'tabular-nums',
              minWidth: 36,
              transition: 'color 0.3s',
            }}
          >
            {recorder.formatDuration(recorder.elapsed)}
          </span>

          <span style={{ color: '#555', fontSize: 11 }}>/ {recorder.formatDuration(recorder.maxDuration)}</span>

          {/* Mic indicator */}
          <MicIcon active={recorder.hasMic} />

          {/* Stop button */}
          <button
            className="rbm-stop-btn"
            onClick={recorder.stopRecording}
            style={{
              display: 'flex',
              alignItems: 'center',
              gap: 5,
              height: 28,
              padding: '0 12px',
              borderRadius: 6,
              cursor: 'pointer',
              fontFamily: FONT,
              fontSize: 12,
              fontWeight: 600,
              lineHeight: 'normal',
            }}
          >
            <StopSquareIcon />
            {t('modals.reportBug.stop')}
          </button>
        </div>
      </div>
    </>
  );

  return portalTarget ? ReactDOM.createPortal(ui, portalTarget) : ui;
}

// ── Component ──────────────────────────────────────────────────

interface ReportBugModalProps {
  onClose: () => void;
  /* When true the form renders inline (no overlay / card chrome) so it can
     live inside the Settings page as a tab instead of as a centered modal.
     On success it shows an inline confirmation + "Send another" instead of
     calling onClose. */
  inline?: boolean;
}

export function ReportBugModal({ onClose, inline = false }: ReportBugModalProps) {
  const { connectionStatus, credits, mcpStatus, currentAgent, usage, model } = useChat();
  const { setActiveRightPanel } = useLayout();
  const { t } = useT();
  const [activeTab, setActiveTab] = React.useState<TabId>(draft.tab);
  const [title, setTitle] = React.useState(draft.title);
  const [description, setDescription] = React.useState(draft.description);
  const [severity, setSeverity] = React.useState<Severity | null>(draft.severity);
  // Picked screenshots/files (RB-08). Kept in the in-memory draft with the text.
  const [attachFiles, setAttachFiles] = React.useState<File[]>(draft.files);
  const [attachError, setAttachError] = React.useState<string | null>(null);
  React.useEffect(() => {
    const kindChanged = draft.tab !== activeTab;
    draft.tab = activeTab; draft.title = title; draft.description = description; draft.severity = severity; draft.files = attachFiles;
    if (kindChanged) kindListeners.forEach((fn) => fn());
  }, [activeTab, title, description, severity, attachFiles]);
  const addFiles = React.useCallback((incoming: File[]) => {
    setAttachFiles((prev) => {
      const { files, error } = addTicketFiles(prev, incoming);
      setAttachError(error);
      return files;
    });
  }, []);
  const removeFile = (i: number) => { setAttachFiles((prev) => prev.filter((_, j) => j !== i)); setAttachError(null); };
  // Locks Send on the first click; state alone lets a double-click through (RB-09).
  const submittingRef = React.useRef(false);
  const [isSubmitting, setIsSubmitting] = React.useState(false);
  const [submitError, setSubmitError] = React.useState<string | null>(null);
  const [submitted, setSubmitted] = React.useState(false);
  const [isPlaying, setIsPlaying] = React.useState(false);
  const modalRef = React.useRef<HTMLDivElement>(null);
  const videoRef = React.useRef<HTMLVideoElement>(null);

  // Recorder lives in BugRecorderProvider (above the tab) so the capture and
  // its result survive tab switches; leaving the bug tab auto-stops it.
  const recorder = useBugRecorder();
  const isRecording = recorder.state === 'recording';
  const hasRecording = !!recorder.result;

  const resetForm = React.useCallback(() => {
    setActiveTab('bug');
    setTitle('');
    setDescription('');
    setSeverity(null);
    setSubmitError(null);
    setAttachFiles([]);
    setAttachError(null);
    recorder.discardRecording();
  }, [recorder]);

  // Close on overlay click (not during recording)
  const handleOverlayClick = (e: React.MouseEvent) => {
    if (isRecording) return;
    if (modalRef.current && !modalRef.current.contains(e.target as Node)) {
      onClose();
    }
  };

  // Close on Escape (not during recording). Skipped inline — there's no
  // overlay to dismiss when the form lives inside the Settings page.
  React.useEffect(() => {
    if (inline) return;
    const handler = (e: KeyboardEvent) => {
      if (e.key === 'Escape' && !isRecording) onClose();
    };
    document.addEventListener('keydown', handler);
    return () => document.removeEventListener('keydown', handler);
  }, [onClose, isRecording, inline]);

  // Reset playback when recording is discarded
  React.useEffect(() => {
    if (!hasRecording) setIsPlaying(false);
  }, [hasRecording]);

  // Pre-fill "What went wrong?" when opened from an error banner's "Report
  // issue" action. `consume()` covers the tab mounting AFTER the seed call
  // (the usual path: the click switches the panel, which mounts this form);
  // `subscribe()` handles a fresh seed while the bug tab is already open. The
  // seeded value lands in the editable `title` state — the user can refine it
  // before sending. Force the Bug tab so the label reads "What went wrong?".
  React.useEffect(() => {
    const apply = (t: string) => { setActiveTab('bug'); setTitle(t.slice(0, TITLE_MAX)); };
    const pending = bugPrefillBus.consume();
    if (pending) apply(pending);
    return bugPrefillBus.subscribe(apply);
  }, []);

  const collectDiagnostics = () => {
    const config = (window as any).wposConfig ?? (window as any).wpchatNext;
    return {
      // Browser & environment
      browser: navigator.userAgent,
      url: window.location.href,
      viewport: `${window.innerWidth}x${window.innerHeight}`,
      screenRes: `${screen.width}x${screen.height}`,
      language: navigator.language,
      timestamp: new Date().toISOString(),
      timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,

      // Plugin & site
      pluginVersion: config?.version || 'unknown',
      siteId: config?.siteId || 'unknown',
      siteUrl: config?.siteUrl || 'unknown',
      siteName: config?.siteName || 'unknown',

      // Connection state
      wsConnection: connectionStatus,
      wsUrl: config?.wsUrl ? 'configured' : 'missing',
      apiUrl: config?.apiUrl ? 'configured' : 'missing',
      relayUrl: config?.relayUrl ? 'configured' : 'not set',

      // MCP servers
      mcpServers: mcpStatus?.configured || [],
      mcpAgentId: mcpStatus?.agentId || 'none',

      // AI state
      currentModel: model || 'auto',
      currentAgent: currentAgent?.id || 'none',
      agentName: currentAgent?.name || 'none',

      // Credits & plan
      plan: credits?.plan || 'unknown',
      creditsRemaining: credits?.credits ?? 'unknown',

      // Usage (current session)
      sessionTokens: usage ? {
        input: usage.sessionTotals.totalInputTokens,
        output: usage.sessionTotals.totalOutputTokens,
        cost: `$${usage.sessionTotals.totalCost.toFixed(4)}`,
        contextUsed: usage.contextWindow > 0 ? `${Math.round((usage.sessionTotals.totalInputTokens / usage.contextWindow) * 100)}%` : 'unknown',
        model: usage.model,
      } : null,

      // WordPress environment (from config)
      wpUserId: config?.userId || 'unknown',
      licenseValid: config?.licenseValid ?? 'unknown',
      updateAvailable: config?.updateAvailable || false,
      updateVersion: config?.updateVersion || null,

      // Recent console errors/warnings and uncaught errors (RB-03)
      consoleLogs: getConsoleLogs(),
    };
  };

  const handleSubmit = async () => {
    if (!title.trim() || submittingRef.current) return;
    submittingRef.current = true;
    setIsSubmitting(true);
    setSubmitError(null);

    try {
      const diagnostics = collectDiagnostics();
      const files: File[] = [];

      if (recorder.result) {
        const ext = recorder.result.mimeType.includes('webm') ? 'webm' : 'mp4';
        const filename = `bug-recording-${Date.now()}.${ext}`;
        files.push(new File([recorder.result.blob], filename, { type: `video/${ext}` }));
      }

      /* `store: 'disk'` keeps the recording in the workspace instead of the
         site's WP media library. The ticket references it by workspace path
         (recording_path), and a WP-media upload returns no `relativePath` —
         so without this the clip lands in Media → Library and the ticket is
         saved with no recording at all. */
      let uploadedFiles: { relativePath: string; name: string }[] = [];
      if (files.length > 0) {
        const uploadResult = await fileApi.upload(files, { store: 'disk' });
        uploadedFiles = uploadResult.files
          .filter((f) => !!f.relativePath)
          .map((f) => ({ relativePath: f.relativePath, name: f.name }));
        // Never send the report as if the clip made it. A recording the ticket
        // can't reference is worse than a visible failure — the user thinks
        // support has the video and support sees a bare text ticket.
        if (uploadedFiles.length === 0) {
          const failure = uploadResult.failures[0];
          if (failure?.kind === 'timeout') {
            throw new TimeoutError(failure.message);
          }
          throw new ApiError(failure?.message || 'Upload failed', failure?.status ?? 0);
        }
      }

      const attachments = attachFiles.length ? await toAttachmentPayload(attachFiles) : undefined;
      const body = JSON.stringify({
        type: activeTab,
        title: title.trim(),
        description: description.trim(),
        severity: activeTab === 'bug' ? severity : null,
        diagnostics,
        recording: uploadedFiles[0] || null,
        ...(attachments ? { attachments } : {}),
      });
      const postTicket = () => {
        // Read config per attempt: a token refresh patches it in place.
        const config = (window as any).wposConfig ?? (window as any).wpchatNext;
        return fetch(`${config?.apiUrl}/tickets`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-Site-ID': config?.siteId || '',
            'Authorization': `Bearer ${config?.token || ''}`,
          },
          body,
        });
      };
      let res = await postTicket();
      // The page's token expires after ~15 min; mint a fresh one and resend once.
      if (res.status === 401 && (await refreshConnectionToken(true))) {
        res = await postTicket();
      }
      if (!res.ok) {
        // A refused attachment (type/size/count) comes back as a 400 that says which.
        const err = res.status === 400 ? await res.json().catch(() => null) : null;
        if (typeof err?.error === 'string') { setSubmitError(err.error); return; }
        throw new ApiError('Failed to send report.', res.status);
      }
      const data = await res.json().catch(() => null);
      const newTicketId = data?.ticket?.id != null ? String(data.ticket.id) : null;

      // Mark that the user now has at least one ticket so the launcher reveals
      // the Support row (it stays hidden until the first ticket is generated).
      try { localStorage.setItem('wpos:has-tickets', '1'); } catch { /* ignore */ }
      captureBugReported({ ticket_id: newTicketId, type: activeTab });

      // Land the user in the Support panel on the just-created ticket so the
      // report shows "in the form of a message" (issue #227). The automated
      // agent reply + the recorded video are attached server-side and appear
      // in the thread once the backend returns them.
      resetForm();
      if (newTicketId) ticketFocusBus.focus({ id: newTicketId });
      setActiveRightPanel('support');
      if (!inline) onClose();
    } catch (err: unknown) {
      setSubmitError(reportErrorMessage(err));
    } finally {
      submittingRef.current = false;
      setIsSubmitting(false);
    }
  };

  const toggleVideoPlayback = () => {
    if (!videoRef.current) return;
    if (isPlaying) {
      videoRef.current.pause();
      setIsPlaying(false);
    } else {
      videoRef.current.play();
      setIsPlaying(true);
    }
  };

  const portalTarget = document.getElementById('ewb-right-section');

  // The recording indicator (red border + Stop bar) is rendered globally by
  // <RecordingOverlay/> at the app root, so it stays visible while recording
  // even after the user switches tabs (the capture keeps running). It is no
  // longer short-circuited here.

  // ── Inline confirmation (after a successful send) ──
  if (inline && submitted) {
    return (
      <div style={{
        height: '100%',
        display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center',
        padding: '24px',
        boxSizing: 'border-box',
        fontFamily: FONT,
        textAlign: 'center',
      }}>
        {/* Success check badge */}
        <div style={{
          width: 56, height: 56, borderRadius: '50%', marginBottom: 20,
          background: 'color-mix(in srgb, var(--report-accent) 12%, transparent)', border: '1px solid color-mix(in srgb, var(--report-accent) 32%, transparent)',
          display: 'flex', alignItems: 'center', justifyContent: 'center',
        }}>
          <svg width="26" height="26" viewBox="0 0 24 24" fill="none" aria-hidden>
            <path d="M5 12.5L10 17.5L19 7.5" stroke="var(--report-accent)" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" />
          </svg>
        </div>
        <p style={{ margin: 0, fontSize: 16, fontWeight: 600, color: 'var(--text-primary)', fontFamily: FONT, letterSpacing: '-0.01em' }}>
          {t('modals.reportBug.sentTitle')}
        </p>
        <p style={{ margin: '8px 0 0', fontSize: 14, fontWeight: 500, color: '#6e6e73', fontFamily: FONT, lineHeight: 1.5 }}>
          {t('modals.reportBug.sentBody')}
        </p>
        <div
          role="button"
          tabIndex={0}
          onClick={() => setSubmitted(false)}
          onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setSubmitted(false); } }}
          style={{
            display: 'inline-flex', alignItems: 'center', justifyContent: 'center',
            marginTop: 24, height: 44, padding: '0 22px', borderRadius: 10,
            cursor: 'pointer', fontSize: 14, fontWeight: 600, fontFamily: FONT,
            outline: 'none', userSelect: 'none', boxSizing: 'border-box',
            background: 'var(--border-composer)', color: 'var(--text-primary)', border: 'none',
            transition: 'background 0.15s',
          }}
        >
          {t('modals.reportBug.sendAnother')}
        </div>
      </div>
    );
  }

  // ── Form body — shared by the centered modal and the inline Settings tab ──
  const formBody = (
    <>
        {/* Row 1: Type tag pills + Record Screen button */}
        <div className="flex items-center justify-between" style={{ gap: 12 }}>
          <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8 }}>
            {TABS.map((tab) => {
              const isActive = activeTab === tab.id;
              return (
                <div
                  key={tab.id}
                  role="button"
                  tabIndex={0}
                  aria-pressed={isActive}
                  // Rendered as a div (not <button>) on purpose: WP admin forces
                  // `background:none !important` on every <button> in the host,
                  // which strips the active pill fill. Divs aren't reset, so the
                  // inline background renders.
                  onClick={() => setActiveTab(tab.id)}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setActiveTab(tab.id); } }}
                  style={{
                    display: 'inline-flex', alignItems: 'center', justifyContent: 'center',
                    height: 30,
                    padding: '0 14px',
                    borderRadius: 999,
                    cursor: 'pointer',
                    outline: 'none',
                    userSelect: 'none',
                    boxSizing: 'border-box',
                    fontFamily: FONT,
                    fontSize: 13,
                    lineHeight: 'normal',
                    whiteSpace: 'nowrap',
                    ...pillStyle(isActive),
                    transition: 'background 0.15s, color 0.15s, border-color 0.15s',
                  }}
                >
                  {t(tab.labelKey)}
                </div>
              );
            })}
          </div>

          <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexShrink: 0 }}>
          <AttachFileButton onFiles={addFiles} disabled={isSubmitting} />
          {!hasRecording && (
            <div
              role="button"
              tabIndex={0}
              aria-pressed={isRecording}
              onClick={() => { if (isRecording) recorder.stopRecording(); else if (recorder.state === 'idle') recorder.startRecording(); }}
              onKeyDown={(e) => {
                if (e.key !== 'Enter' && e.key !== ' ') return;
                e.preventDefault();
                if (isRecording) recorder.stopRecording(); else if (recorder.state === 'idle') recorder.startRecording();
              }}
              style={{
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                gap: 6,
                height: 32,
                outline: 'none',
                userSelect: 'none',
                boxSizing: 'border-box',
                padding: '0 12px',
                borderRadius: 8,
                cursor: recorder.state === 'requesting' ? 'wait' : 'pointer',
                fontFamily: FONT,
                fontSize: 12.5,
                fontWeight: 600,
                lineHeight: 'normal',
                background: isRecording ? 'rgba(239,68,68,0.1)' : 'var(--bg-elevated)',
                color: isRecording ? '#ef4444' : 'var(--text-body)',
                border: `1px solid ${isRecording ? 'rgba(239,68,68,0.5)' : 'var(--border-input)'}`,
                flexShrink: 0,
                opacity: recorder.state === 'requesting' ? 0.6 : 1,
                transition: 'opacity 0.2s, background 0.15s',
              }}
            >
              {isRecording ? <StopSquareIcon /> : <VideoRecorderIcon />}
              {recorder.state === 'requesting'
                ? t('modals.reportBug.recordStarting')
                : isRecording
                  ? t('modals.reportBug.recordingStop', { duration: recorder.formatDuration(recorder.elapsed) })
                  : recorder.state === 'stopping'
                    ? t('common.saving')
                    : t('modals.reportBug.recordScreen')}
            </div>
          )}
          </div>
        </div>

        {/* Picked screenshots / files (RB-08) */}
        {(attachFiles.length > 0 || attachError) && (
          <div style={{ marginTop: 12, display: 'flex', flexDirection: 'column', gap: 8, fontFamily: FONT }}>
            <AttachmentChips files={attachFiles} onRemove={removeFile} />
            {attachError && (
              <div role="alert" style={{
                padding: '8px 12px', borderRadius: 6,
                background: 'rgba(239,68,68,0.1)', border: '1px solid rgba(239,68,68,0.3)',
                fontSize: 13, color: '#f87171',
              }}>
                {attachError}
              </div>
            )}
          </div>
        )}

        {/* Error messages */}
        {recorder.error && (
          <div style={{
            marginTop: 12, padding: '8px 12px', borderRadius: 6,
            background: 'rgba(239,68,68,0.1)', border: '1px solid rgba(239,68,68,0.3)',
            fontSize: 13, color: '#f87171', fontFamily: FONT,
          }}>
            {recorder.error}
          </div>
        )}

        {/* Recording preview card — with inline video playback */}
        {hasRecording && recorder.result && (
          <div
            style={{
              marginTop: 40,
              width: '100%',
              borderRadius: 10,
              padding: 8,
              boxSizing: 'border-box',
              position: 'relative',
              background: 'var(--bg-elevated)',
              border: '1px solid var(--border-input)',
            }}
          >
            {/* Top row: thumbnail + info + X close */}
            <div style={{ display: 'flex', alignItems: 'center' }}>
              {/* Clickable thumbnail — plays/pauses video */}
              <div
                role="button"
                tabIndex={0}
                aria-label={isPlaying ? t('modals.reportBug.pauseRecording') : t('modals.reportBug.playRecording')}
                onClick={toggleVideoPlayback}
                onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleVideoPlayback(); } }}
                style={{
                  width: 55,
                  height: 70,
                  borderRadius: 6,
                  background: 'var(--border-composer)',
                  flexShrink: 0,
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  cursor: 'pointer',
                  color: isPlaying ? '#4ade80' : 'var(--text-muted)',
                  transition: 'color 0.2s',
                }}
              >
                <PlayTriangleIcon size={28} />
              </div>

              {/* Text column */}
              <div style={{ marginInlineStart: 16, display: 'flex', flexDirection: 'column', justifyContent: 'center' }}>
                <span style={{ fontSize: 15, fontWeight: 400, color: 'var(--text-body)', fontFamily: FONT, lineHeight: '19px' }}>
                  {t('modals.reportBug.issueRecorded')}
                </span>
                <span style={{ fontSize: 12, fontWeight: 500, color: '#7f7f7f', fontFamily: FONT, lineHeight: '16px', marginTop: 3 }}>
                  {recorder.formatDuration(recorder.result.duration)}
                  <span style={{ marginInlineStart: 8, fontSize: 11, color: '#555' }}>
                    ({(recorder.result.blob.size / (1024 * 1024)).toFixed(1)} MB)
                  </span>
                </span>
                {/* Mic status */}
                <div style={{ display: 'flex', alignItems: 'center', gap: 4, marginTop: 4 }}>
                  <MicIcon active={recorder.hasMic} />
                  <span style={{ fontSize: 11, color: recorder.hasMic ? 'var(--report-accent)' : '#6e6e73', fontFamily: FONT }}>
                    {recorder.hasMic ? t('modals.reportBug.voiceRecorded') : t('modals.reportBug.noMicrophone')}
                  </span>
                </div>
              </div>

              {/* X close button */}
              <button
                aria-label={t('modals.reportBug.removeRecording')}
                onClick={() => { recorder.discardRecording(); setIsPlaying(false); }}
                className="rbm-close-x"
                style={{
                  position: 'absolute',
                  top: 6,
                  insetInlineEnd: 6,
                  width: 18,
                  height: 18,
                  borderRadius: '50%',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  cursor: 'pointer',
                  padding: 0,
                  lineHeight: 0,
                }}
              >
                <CloseXIcon />
              </button>
            </div>

            {/* Inline video player — expands below the info row when playing */}
            {isPlaying && (
              <div style={{ marginTop: 8, borderRadius: 6, overflow: 'hidden', background: '#000' }}>
                <video
                  ref={videoRef}
                  src={recorder.result.blobUrl}
                  controls
                  autoPlay
                  onEnded={() => setIsPlaying(false)}
                  style={{
                    width: '100%',
                    maxHeight: 300,
                    display: 'block',
                    borderRadius: 6,
                  }}
                />
              </div>
            )}

            {/* Hidden video element for non-playing state (loads metadata) */}
            {!isPlaying && (
              <video
                ref={videoRef}
                src={recorder.result.blobUrl}
                preload="metadata"
                style={{ display: 'none' }}
              />
            )}
          </div>
        )}

        {/* "What went wrong?" */}
        <div style={{ marginTop: 40 }}>
          <label style={{
            display: 'block', fontSize: 15, fontWeight: 400, color: 'var(--text-body)', fontFamily: FONT, lineHeight: 'normal',
          }}>
            {activeTab === 'bug' ? t('modals.reportBug.titleLabel.bug') : activeTab === 'feature' ? t('modals.reportBug.titleLabel.feature') : t('modals.reportBug.titleLabel.question')}
          </label>
          {/* Bordered wrapper — the global input reset strips borders/bg off
              the <input> itself (border:none !important), so the visible box
              lives on this div and the input sits transparent inside it. */}
          <div style={{ marginTop: 12, background: 'var(--bg-elevated)', border: '1px solid var(--border-input)', borderRadius: 10 }}>
            <input
              type="text"
              value={title}
              maxLength={TITLE_MAX}
              onChange={(e) => setTitle(e.target.value.slice(0, TITLE_MAX))}
              placeholder={
                activeTab === 'bug'
                  ? t('modals.reportBug.titlePlaceholder.bug')
                  : activeTab === 'feature'
                    ? t('modals.reportBug.titlePlaceholder.feature')
                    : t('modals.reportBug.titlePlaceholder.question')
              }
              style={{
                display: 'block', width: '100%', height: 47,
                padding: '14px 16px', fontSize: 15, fontWeight: 500,
                fontFamily: FONT, color: 'var(--text-primary)', boxSizing: 'border-box',
              }}
            />
          </div>
          {title.length >= TITLE_MAX - 30 && (
            <div style={{ marginTop: 6, textAlign: 'end', fontSize: 12, fontFamily: FONT, color: title.length >= TITLE_MAX ? '#ef4444' : '#6e6e73' }}>
              {title.length}/{TITLE_MAX}
            </div>
          )}
        </div>

        {/* "Tell us more" */}
        <div style={{ marginTop: 26 }}>
          <label style={{
            display: 'block', fontSize: 15, fontWeight: 400, color: 'var(--text-body)', fontFamily: FONT, lineHeight: 'normal',
          }}>
            {t('modals.reportBug.descriptionLabel')}
          </label>
          <div style={{ marginTop: 12, background: 'var(--bg-elevated)', border: '1px solid var(--border-input)', borderRadius: 10 }}>
            <textarea
              value={description}
              onChange={(e) => setDescription(e.target.value)}
              // Pasting a screenshot attaches it; pasted text still lands in the box.
              onPaste={(e) => {
                const images = clipboardImages(e.clipboardData);
                if (!images.length) return;
                if (!e.clipboardData.getData('text/plain')) e.preventDefault();
                addFiles(images);
              }}
              aria-label={t('modals.reportBug.descriptionLabel')}
              placeholder={
                activeTab === 'bug'
                  ? t('modals.reportBug.descriptionPlaceholder.bug')
                  : activeTab === 'feature'
                    ? t('modals.reportBug.descriptionPlaceholder.feature')
                    : t('modals.reportBug.descriptionPlaceholder.question')
              }
              style={{
                display: 'block', width: '100%', height: 131,
                padding: '14px 16px', fontSize: 15, fontWeight: 500,
                fontFamily: FONT, resize: 'none',
                boxSizing: 'border-box', lineHeight: '19px',
                color: 'var(--text-primary)',
              }}
            />
          </div>
        </div>

        {activeTab === 'bug' && (<>
        {/* "How severe is this?" */}
        <div style={{ marginTop: 30 }}>
          <label style={{
            display: 'block', fontSize: 15, fontWeight: 400, color: 'var(--text-body)', fontFamily: FONT, lineHeight: 'normal',
          }}>
            {t('modals.reportBug.severityLabel')}
          </label>
          <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8, marginTop: 14 }}>
            {SEVERITIES.map((opt) => {
              const sel = severity === opt.id;
              return (
                <div
                  key={opt.id}
                  role="button"
                  tabIndex={0}
                  aria-pressed={sel}
                  // Clicking the picked option again clears it (severity is optional).
                  onClick={() => setSeverity(sel ? null : opt.id)}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setSeverity(sel ? null : opt.id); } }}
                  style={{
                    display: 'inline-flex', alignItems: 'center', justifyContent: 'center',
                    height: 30,
                    padding: '0 14px',
                    borderRadius: 999,
                    cursor: 'pointer',
                    outline: 'none',
                    userSelect: 'none',
                    boxSizing: 'border-box',
                    fontSize: 13,
                    fontFamily: FONT,
                    lineHeight: 'normal',
                    whiteSpace: 'nowrap',
                    ...pillStyle(sel),
                    transition: 'background 0.15s, color 0.15s, border-color 0.15s',
                  }}
                >
                  {t(opt.labelKey)}
                </div>
              );
            })}
          </div>
        </div>
        </>)}

        {/* Submit error */}
        {submitError && (
          <div style={{
            marginTop: 12, padding: '8px 12px', borderRadius: 6,
            background: 'rgba(239,68,68,0.1)', border: '1px solid rgba(239,68,68,0.3)',
            fontSize: 13, color: '#f87171', fontFamily: FONT,
          }}>
            {submitError}
          </div>
        )}

        {/* Send Report — div, not <button>, so its fill survives WP admin's
            `background:none !important` button reset. */}
        {(() => {
          // #1B2534 navy fill (app's user-bubble color, unchanged in dark).
          // Label is a fixed light #F2F2F2 (== dark --text-primary) so it
          // reads on the navy in BOTH themes; the old var(--text-primary)
          // went dark-on-dark in light. Dimmed via opacity until there's
          // text in "What went wrong?", then full-brightness + clickable.
          const canSubmit = !isSubmitting && title.trim().length > 0;
          return (
            <div
              role="button"
              className={canSubmit ? 'bg-[var(--border-composer)] hover:bg-[var(--segment-hover)] hover:-translate-y-px hover:shadow-md active:translate-y-0 active:shadow-none' : 'bg-[var(--border-composer)]'}
              tabIndex={canSubmit ? 0 : -1}
              aria-disabled={!canSubmit}
              onClick={() => { if (canSubmit) handleSubmit(); }}
              onKeyDown={(e) => { if ((e.key === 'Enter' || e.key === ' ') && canSubmit) { e.preventDefault(); handleSubmit(); } }}
              style={{
                display: 'flex', alignItems: 'center', justifyContent: 'center',
                marginTop: 36, width: '100%', height: 47, borderRadius: 10,
                cursor: isSubmitting ? 'wait' : canSubmit ? 'pointer' : 'not-allowed',
                fontSize: 15, fontWeight: 600, fontFamily: FONT,
                lineHeight: 'normal', outline: 'none', userSelect: 'none', boxSizing: 'border-box',
                color: canSubmit ? 'var(--text-primary)' : 'var(--text-dim)',
                border: 'none',
                opacity: canSubmit ? 1 : 0.55,
                transition: 'opacity 0.15s, color 0.15s, background-color 0.15s, transform 0.15s, box-shadow 0.15s',
              }}
            >
              {isSubmitting
                ? (hasRecording ? t('modals.reportBug.uploadingRecording') : attachFiles.length ? t('modals.reportBug.uploadingFiles') : t('modals.reportBug.sending'))
                : activeTab === 'bug' ? t('modals.reportBug.send.bug') : activeTab === 'feature' ? t('modals.reportBug.send.feature') : t('modals.reportBug.send.question')}
            </div>
          );
        })()}

        {/* Footer */}
        <p style={{
          margin: '20px 0 0 0', textAlign: 'center',
          fontSize: 12, fontWeight: 500, color: '#6e6e73', fontFamily: FONT, lineHeight: 'normal',
        }}>
          {t('modals.reportBug.footer')}
        </p>
    </>
  );

  // Inline (right-panel 'bug' tab): just the scrollable form body — no header
  // or divider (removed per design feedback).
  if (inline) {
    return (
      <div className="thin-scrollbar" style={{ height: '100%', overflowY: 'auto', padding: '24px', fontFamily: FONT }}>
        {formBody}
      </div>
    );
  }

  // ── Full modal (idle / has recording) — overlay + centered card ──
  const content = (
    <div
      className="absolute inset-0 z-[99999] flex items-center justify-center"
      style={{ background: 'rgba(5, 5, 5, 0.74)' }}
      onClick={handleOverlayClick}
    >
      <div
        ref={modalRef}
        style={{
          width: 846,
          maxWidth: 'calc(100% - 40px)',
          maxHeight: 'calc(100% - 40px)',
          background: 'var(--bg-elevated)',
          border: '1px solid var(--border-input)',
          borderRadius: 12,
          padding: '30px 30px 40px 30px',
          fontFamily: FONT,
          overflowY: 'auto',
        }}
      >
        {formBody}
      </div>
    </div>
  );

  if (portalTarget) return ReactDOM.createPortal(content, portalTarget);
  return content;
}
