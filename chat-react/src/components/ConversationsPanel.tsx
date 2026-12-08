import * as React from 'react';
import { isRtl } from '../utils/direction';
import { Trash2, Pencil, Check, CircleAlert, Loader2, ChevronDown, File, Gift, CircleHelp, Hand } from 'lucide-react';
import { useLayout } from '../context/LayoutContext';
import { useChat, DEMO_MODE } from '../context/ChatContext';
import { ConfirmDialog } from './modals/ConfirmDialog';
import { cn } from '../utils/cn';
import { CHAT_REF_DRAG_TYPE } from '../constants/dragTypes';
import { REFERRAL_CARD_CREDIT_THRESHOLD, REFERRAL_TOTAL_CREDITS, canSeeReferrals } from '../constants/referral';
import { useOpenReferrals } from '../hooks/useOpenReferrals';
import { useMemberPermissions } from '../hooks/useMemberPermissions';
import { workspaceApi, conversationsApi, type WorkspaceFileNode } from '../services/api';
import { useChatCreditsUsed, formatCreditsUsed } from '../hooks/useChatCreditsUsed';
import { formatTokensCompact, formatContextTooltip } from '../utils/formatTokens';
import { jumpToMatch } from '../utils/jumpToMatch';
import type { Conversation } from '../types';
import { useT } from '../i18n/react';
import { isHandoffLocked } from '../utils/handoff';
import { OPEN_RECEPTIONIST_EVENT } from '../constants/receptionist';

/* Figma-exact SVG icons */

/* Figma (official MCP): flex-align-left 18x18, viewBox 0 0 18 18, stroke #999, 1.4px.
   Node 2104:7360. Rounded rect with vertical sidebar line on left. */
/* Soft "done" green: calmer than pure green-500 on the dark sidebar. */
const STATUS_GREEN = '#4cb782';

function FlexAlignLeftIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
      <path
        d="M4.875 13.125L4.875 4.875M5.85 2.25H12.15C13.4101 2.25 14.0402 2.25 14.5215 2.49524C14.9448 2.71095 15.289 3.05516 15.5048 3.47852C15.75 3.95982 15.75 4.58988 15.75 5.85V12.15C15.75 13.4101 15.75 14.0402 15.5048 14.5215C15.289 14.9448 14.9448 15.289 14.5215 15.5048C14.0402 15.75 13.4101 15.75 12.15 15.75H5.85C4.58988 15.75 3.95982 15.75 3.47852 15.5048C3.05516 15.289 2.71095 14.9448 2.49524 14.5215C2.25 14.0402 2.25 13.4101 2.25 12.15V5.85C2.25 4.58988 2.25 3.95982 2.49524 3.47852C2.71095 3.05516 3.05516 2.71095 3.47852 2.49524C3.95982 2.25 4.58988 2.25 5.85 2.25Z"
        stroke="currentColor"
        strokeWidth="1.4"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}

/* Figma (official MCP): nav icons — all 18x18, viewBox 0 0 18 18 */

function NavPlusIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
      <path d="M9 3.75V9V14.25M3.75 9H14.25" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function NavReceptionistIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 18 18" fill="none" aria-hidden>
      <path d="M3 10.5V9a6 6 0 0 1 12 0v1.5M15 10.5V12a1.5 1.5 0 0 1-1.5 1.5h-.75V9.75h.75A1.5 1.5 0 0 1 15 11.25zM3 10.5V12a1.5 1.5 0 0 0 1.5 1.5h.75V9.75H4.5A1.5 1.5 0 0 0 3 11.25zM13.5 13.5c0 1.243-2.015 2.25-4.5 2.25" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/** A ~90 char window of `text` around the first match of `q` (whitespace collapsed). */
function makeSnippet(text: string, q: string): string {
  const flat = text.replace(/\s+/g, ' ').trim();
  const i = flat.toLowerCase().indexOf(q.toLowerCase());
  if (i < 0) return flat.slice(0, 90);
  const start = Math.max(0, i - 30);
  return (start > 0 ? '…' : '') + flat.slice(start, start + 90) + (start + 90 < flat.length ? '…' : '');
}

function Highlight({ text, q }: { text: string; q: string }) {
  const i = text.toLowerCase().indexOf(q.toLowerCase());
  if (!q || i < 0) return <>{text}</>;
  return <>{text.slice(0, i)}<mark style={{ background: 'rgba(250,204,21,0.35)', color: 'inherit', borderRadius: 2 }}>{text.slice(i, i + q.length)}</mark>{text.slice(i + q.length)}</>;
}

function NavSearchIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
      <path d="M15 15L12.1 12.1M13.6667 8.33333C13.6667 11.2789 11.2789 13.6667 8.33333 13.6667C5.38781 13.6667 3 11.2789 3 8.33333C3 5.38781 5.38781 3 8.33333 3C11.2789 3 13.6667 5.38781 13.6667 8.33333Z" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function NavFolderIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
      <path d="M9.6 5.44444L8.93068 4.081C8.73804 3.6886 8.64172 3.49239 8.49802 3.34904C8.37095 3.22228 8.21779 3.12587 8.04964 3.0668C7.8595 3 7.64412 3 7.21338 3H4.92C4.24794 3 3.91191 3 3.65521 3.13321C3.42942 3.25039 3.24584 3.43737 3.13079 3.66734C3 3.92879 3 4.27105 3 4.95556V5.44444M3 5.44444H12.12C13.1281 5.44444 13.6321 5.44444 14.0172 5.64427C14.3559 5.82003 14.6312 6.1005 14.8038 6.44546C15 6.83763 15 7.35102 15 8.37778V11.0667C15 12.0934 15 12.6068 14.8038 12.999C14.6312 13.3439 14.3559 13.6244 14.0172 13.8002C13.6321 14 13.1281 14 12.12 14H5.88C4.87191 14 4.36786 14 3.98282 13.8002C3.64413 13.6244 3.36876 13.3439 3.19619 12.999C3 12.6068 3 12.0934 3 11.0667V5.44444Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function NavBezierCurveIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
      <path d="M7.49985 15.1975C5.18392 14.6389 3.36098 12.8159 2.80246 10.5M15.1977 10.5C14.6391 12.8159 12.8162 14.6389 10.5003 15.1974M10.5002 2.80243C12.8161 3.36097 14.6391 5.18395 15.1977 7.49992M2.80261 7.5C3.36114 5.18399 5.18415 3.36097 7.50015 2.80243M2.7 10.5H3.3C3.72004 10.5 3.93006 10.5 4.09049 10.4183C4.23161 10.3463 4.34635 10.2316 4.41825 10.0905C4.5 9.93006 4.5 9.72004 4.5 9.3V8.7C4.5 8.27996 4.5 8.06994 4.41825 7.90951C4.34635 7.76839 4.23161 7.65365 4.09049 7.58175C3.93006 7.5 3.72004 7.5 3.3 7.5H2.7C2.27996 7.5 2.06994 7.5 1.90951 7.58175C1.76839 7.65365 1.65365 7.76839 1.58175 7.90951C1.5 8.06994 1.5 8.27996 1.5 8.7V9.3C1.5 9.72004 1.5 9.93006 1.58175 10.0905C1.65365 10.2316 1.76839 10.3463 1.90951 10.4183C2.06994 10.5 2.27996 10.5 2.7 10.5ZM14.7 10.5H15.3C15.72 10.5 15.9301 10.5 16.0905 10.4183C16.2316 10.3463 16.3463 10.2316 16.4183 10.0905C16.5 9.93006 16.5 9.72004 16.5 9.3V8.7C16.5 8.27996 16.5 8.06994 16.4183 7.90951C16.3463 7.76839 16.2316 7.65365 16.0905 7.58175C15.9301 7.5 15.72 7.5 15.3 7.5H14.7C14.28 7.5 14.0699 7.5 13.9095 7.58175C13.7684 7.65365 13.6537 7.76839 13.5817 7.90951C13.5 8.06994 13.5 8.27996 13.5 8.7V9.3C13.5 9.72004 13.5 9.93006 13.5817 10.0905C13.6537 10.2316 13.7684 10.3463 13.9095 10.4183C14.0699 10.5 14.28 10.5 14.7 10.5ZM8.7 4.5H9.3C9.72004 4.5 9.93006 4.5 10.0905 4.41825C10.2316 4.34635 10.3463 4.23161 10.4183 4.09049C10.5 3.93006 10.5 3.72004 10.5 3.3V2.7C10.5 2.27996 10.5 2.06994 10.4183 1.90951C10.3463 1.76839 10.2316 1.65365 10.0905 1.58175C9.93006 1.5 9.72004 1.5 9.3 1.5H8.7C8.27996 1.5 8.06994 1.5 7.90951 1.58175C7.76839 1.65365 7.65365 1.76839 7.58175 1.90951C7.5 2.06994 7.5 2.27996 7.5 2.7V3.3C7.5 3.72004 7.5 3.93006 7.58175 4.09049C7.65365 4.23161 7.76839 4.34635 7.90951 4.41825C8.06994 4.5 8.27996 4.5 8.7 4.5ZM8.7 16.5H9.3C9.72004 16.5 9.93006 16.5 10.0905 16.4183C10.2316 16.3463 10.3463 16.2316 10.4183 16.0905C10.5 15.9301 10.5 15.72 10.5 15.3V14.7C10.5 14.28 10.5 14.0699 10.4183 13.9095C10.3463 13.7684 10.2316 13.6537 10.0905 13.5817C9.93006 13.5 9.72004 13.5 9.3 13.5H8.7C8.27996 13.5 8.06994 13.5 7.90951 13.5817C7.76839 13.6537 7.65365 13.7684 7.58175 13.9095C7.5 14.0699 7.5 14.28 7.5 14.7V15.3C7.5 15.72 7.5 15.9301 7.58175 16.0905C7.65365 16.2316 7.76839 16.3463 7.90951 16.4183C8.06994 16.5 8.27996 16.5 8.7 16.5Z" stroke="currentColor" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function NavCodeIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
      <path d="M12.5 12.3333L16 9L12.5 5.66667M5.5 5.66667L2 9L5.5 12.3333M10.4 3L7.6 15" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

/* Figma (2236:2584): settings-04 — 18x18, viewBox 0 0 18 18, stroke currentColor, 1.3px.
   Two horizontal toggle lines with circles: top-right circle, bottom-left circle. */
function NavSettingsIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 18 18" fill="none">
      <path d="M3 5.92857L11 5.92857M11 5.92857C11 6.99369 11.8954 7.85714 13 7.85714C14.1046 7.85714 15 6.99369 15 5.92857C15 4.86345 14.1046 4 13 4C11.8954 4 11 4.86345 11 5.92857ZM7 11.0714L15 11.0714M7 11.0714C7 12.1365 6.10457 13 5 13C3.89543 13 3 12.1365 3 11.0714C3 10.0063 3.89543 9.14286 5 9.14286C6.10457 9.14286 7 10.0063 7 11.0714Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

/* Figma (official MCP): cursor-click-01 20x20, viewBox 0 0 20 20, stroke #CCC, 1.67px.
   Node 2104:7363. Color hardcoded to bypass WP admin `color: inherit !important`. */
function CursorClickIcon() {
  return (
    <svg width="16" height="16" viewBox="0 0 20 20" fill="none">
      <path
        d="M7.5 2.91661V1.66661M4.21722 4.21716L3.33333 3.33328M4.21722 10.8333L3.33333 11.7172M10.8333 4.21716L11.7172 3.33328M2.91667 7.49994H1.66667M13.2204 13.4913L11.1439 17.3475C10.9067 17.788 10.7881 18.0083 10.6454 18.064C10.5216 18.1123 10.3821 18.0987 10.27 18.0272C10.1408 17.9449 10.0671 17.7058 9.91984 17.2277L7.03766 7.87099C6.91733 7.48037 6.85717 7.28506 6.90558 7.15314C6.94774 7.03824 7.03829 6.94769 7.15319 6.90553C7.28511 6.85712 7.48042 6.91728 7.87104 7.03761L17.2277 9.91982C17.7059 10.0671 17.9449 10.1408 18.0273 10.27C18.0987 10.3821 18.1124 10.5216 18.064 10.6454C18.0083 10.7881 17.788 10.9067 17.3475 11.1439L13.4913 13.2203C13.4258 13.2556 13.3931 13.2732 13.3645 13.2959C13.339 13.316 13.316 13.339 13.2959 13.3644C13.2733 13.3931 13.2556 13.4258 13.2204 13.4913Z"
        stroke="#797979"
        strokeWidth="1.66873"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}

function FolderIcon() {
  return (
    <svg width="17" height="17" viewBox="0 0 17 17" fill="none" className="shrink-0">
      <path d="M9.20833 4.95833L8.41816 3.37798C8.19074 2.92315 8.07703 2.69573 7.90739 2.52957C7.75737 2.38264 7.57656 2.2709 7.37805 2.20243C7.15357 2.125 6.89931 2.125 6.39079 2.125H3.68333C2.88993 2.125 2.49322 2.125 2.19018 2.27941C1.92362 2.41523 1.70689 2.63195 1.57107 2.89851C1.41667 3.20156 1.41667 3.59826 1.41667 4.39167V4.95833M1.41667 4.95833H12.1833C13.3734 4.95833 13.9685 4.95833 14.4231 5.18994C14.8229 5.39368 15.148 5.71876 15.3517 6.1186C15.5833 6.57317 15.5833 7.16822 15.5833 8.35833V11.475C15.5833 12.6651 15.5833 13.2602 15.3517 13.7147C15.148 14.1146 14.8229 14.4397 14.4231 14.6434C13.9685 14.875 13.3734 14.875 12.1833 14.875H4.81667C3.62655 14.875 3.0315 14.875 2.57694 14.6434C2.17709 14.4397 1.85201 14.1146 1.64828 13.7147C1.41667 13.2602 1.41667 12.6651 1.41667 11.475V4.95833Z" stroke="#666" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

/* Figma: circular progress ring — Ellipse 9 (track) + Ellipse 10 (fill arc).
   Open sidebar: 16×16. Collapsed sidebar: 18×18. */
function ContextRing({ pct, size = 16 }: { pct: number; size?: number }) {
  const r = size * 0.375; // 6 for 16, 6.75 for 18
  const cx = size / 2;
  const cy = size / 2;
  const circumference = 2 * Math.PI * r;
  const offset = circumference - (pct / 100) * circumference;
  const stroke = pct > 80 ? '#f87171' : pct > 50 ? '#f97316' : 'var(--ring-neutral)';

  return (
    <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} className="shrink-0">
      <circle cx={cx} cy={cy} r={r} fill="none" stroke="var(--text-muted)" strokeWidth="1.5" />
      {pct > 0 && (
        <circle
          cx={cx} cy={cy} r={r}
          fill="none"
          stroke={stroke}
          strokeWidth="1.5"
          strokeDasharray={circumference}
          strokeDashoffset={offset}
          strokeLinecap="round"
          transform={`rotate(-90 ${cx} ${cy})`}
        />
      )}
    </svg>
  );
}

/* Tooltip — appears to the right of collapsed sidebar icons.
   Uses fixed positioning to escape parent overflow-hidden clipping. */
/* Referral purple — the card's accent, readable on both themes. */
const REFERRAL_PURPLE = '#A78BFA';

/* Referral card — "Get 5,000 credits". Always shown to the owner; turns
   purple (`highlight`) once the balance drops below
   REFERRAL_CARD_CREDIT_THRESHOLD. Sits between the task list and the
   context footer divider (NOT inside the 55px footer, which must stay aligned
   with the right panel's notch band). A div[role=button] because WP-admin
   forces <button> backgrounds transparent. Opens Settings → Referrals in the
   right panel, where the whole programme lives. */
function ReferralCard({ highlight }: { highlight: boolean }) {
  const openReferrals = useOpenReferrals();
  const { t } = useT();
  return (
    <div className="shrink-0 px-[10px] pt-[8px] pb-[10px]">
      <div
        role="button"
        tabIndex={0}
        data-referral-card=""
        data-highlight={highlight ? '' : undefined}
        onClick={openReferrals}
        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openReferrals(); } }}
        className="flex items-center gap-[10px] rounded-[10px] cursor-pointer hover:bg-[var(--row-hover)]"
        style={{
          padding: '9px 10px',
          background: highlight ? 'rgba(139, 92, 246, 0.10)' : 'var(--surface-composer)',
          border: highlight ? '1px solid rgba(167, 139, 250, 0.35)' : '1px solid var(--border-composer)',
          transition: 'background-color 0.4s cubic-bezier(0.4, 0, 0.2, 1)',
        }}
      >
        <span
          className="shrink-0 flex items-center justify-center rounded-[8px]"
          style={highlight
            ? { width: 28, height: 28, background: 'rgba(139, 92, 246, 0.14)', border: '1px solid rgba(167, 139, 250, 0.35)', color: REFERRAL_PURPLE }
            : { width: 28, height: 28, border: '1px solid var(--border-composer)', color: 'var(--text-muted)' }}
        >
          <Gift size={15} strokeWidth={1.6} />
        </span>
        <span className="flex flex-col min-w-0">
          <span
            className="text-[13px] leading-[18px] font-medium truncate"
            style={{ fontFamily: 'var(--font-geist)', color: highlight ? REFERRAL_PURPLE : 'var(--text-body)' }}
          >
            {t('shell.sidebar.referralTitle', { credits: REFERRAL_TOTAL_CREDITS.toLocaleString('en-US') })}
          </span>
          <span
            className="text-[12px] leading-[16px] truncate"
            style={{ fontFamily: 'var(--font-geist)', color: 'var(--text-muted)' }}
          >
            {t('shell.sidebar.referralSub')}
          </span>
        </span>
      </div>
    </div>
  );
}

type SideOffset = { left?: number; right?: number };

/* Viewport offset for a fixed popover that opens 8px past the sidebar's inner
   edge: its right border in LTR, its left border in RTL (where the sidebar
   sits on the right of the screen). */
function besideSidebar(el: HTMLElement): SideOffset {
  const panel = (el.closest('.overflow-hidden') ?? el).getBoundingClientRect();
  return isRtl(el)
    ? { right: window.innerWidth - panel.left + 8 }
    : { left: panel.right + 8 };
}

function SidebarTooltip({ label, children }: { label: React.ReactNode; children: React.ReactNode }) {
  const [show, setShow] = React.useState(false);
  const [pos, setPos] = React.useState<{ top: number } & SideOffset>({ top: 0, left: 0 });
  const triggerRef = React.useRef<HTMLDivElement>(null);

  const handleEnter = () => {
    if (triggerRef.current) {
      const rect = triggerRef.current.getBoundingClientRect();
      // 8px gap from the sidebar's inner border (overflow-hidden wrapper in App.tsx)
      setPos({ top: rect.top + rect.height / 2, ...besideSidebar(triggerRef.current) });
    }
    setShow(true);
  };

  return (
    // Hide on press too: a click that toggles the sidebar swaps layers under a
    // still cursor, so mouseleave can come late and leave a stale label up.
    <div ref={triggerRef} onMouseEnter={handleEnter} onMouseLeave={() => setShow(false)} onMouseDown={() => setShow(false)}>
      {children}
      {show && (
        <div
          className="fixed px-[10px] py-[6px] rounded-[6px] whitespace-nowrap pointer-events-none z-[99999]"
          style={{
            top: pos.top, left: pos.left, right: pos.right, transform: 'translateY(-50%)',
            background: 'var(--bg-panel)', border: 'none',
            fontFamily: 'var(--font-geist)', fontSize: 12, color: 'var(--text-body)', lineHeight: 'normal',
          }}
        >
          {label}
        </div>
      )}
    </div>
  );
}

/* Collapsed context ring with tooltip + click popover (fixed positioning to escape overflow-hidden) */
function CollapsedContextRing({ contextPct, tokenDisplay, creditsDisplay }: { contextPct: number; tokenDisplay: string | null; creditsDisplay: string | null }) {
  const { t } = useT();
  const [open, setOpen] = React.useState(false);
  const [popoverPos, setPopoverPos] = React.useState<{ bottom: number } & SideOffset>({ bottom: 0, left: 0 });
  const ref = React.useRef<HTMLDivElement>(null);

  // Close popover on outside click
  React.useEffect(() => {
    if (!open) return;
    const handler = (e: MouseEvent) => {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false);
    };
    document.addEventListener('mousedown', handler);
    return () => document.removeEventListener('mousedown', handler);
  }, [open]);

  const handleClick = () => {
    if (ref.current) {
      const rect = ref.current.getBoundingClientRect();
      setPopoverPos({ bottom: window.innerHeight - rect.bottom, ...besideSidebar(ref.current) });
    }
    setOpen((v) => !v);
  };

  return (
    <div ref={ref} className="shrink-0 flex justify-center" style={{ marginBottom: 12 }}>
      <SidebarTooltip label={t('shell.sidebar.contextPct', { pct: contextPct })}>
        <button
          onClick={handleClick}
          className="cursor-pointer"
          style={{ padding: 0, border: 'none', background: 'transparent', lineHeight: 0 }}
          aria-label={t('shell.sidebar.contextPct', { pct: contextPct })}
        >
          <ContextRing pct={contextPct} size={18} />
        </button>
      </SidebarTooltip>

      {/* Click popover — fixed position to escape overflow-hidden */}
      {open && (
        <div
          className="fixed px-[12px] py-[10px] rounded-[8px] z-[99999]"
          style={{
            bottom: popoverPos.bottom, left: popoverPos.left, right: popoverPos.right,
            background: 'var(--bg-panel)', border: 'none',
            whiteSpace: 'nowrap', fontFamily: 'var(--font-geist)',
          }}
        >
          <div className="flex items-center gap-[8px] mb-[6px]">
            <ContextRing pct={contextPct} size={16} />
            <span style={{ fontSize: 12, color: 'var(--text-body)', fontWeight: 500 }}>{t('shell.sidebar.contextPct', { pct: contextPct })}</span>
          </div>
          {tokenDisplay && (
            <div style={{ fontSize: 11, color: 'var(--text-muted)', marginBottom: 2 }}>
              {t('shell.sidebar.tokens', { tokens: tokenDisplay })}
            </div>
          )}
          {creditsDisplay && (
            <div style={{ fontSize: 11, color: 'var(--text-muted)' }}>
              {creditsDisplay}
            </div>
          )}
        </div>
      )}
    </div>
  );
}

/**
 * Left panel — Conversation history list + Library + Context bar.
 */
export function ConversationsPanel() {
  const { t } = useT();
  const { conversationsOpen, toggleConversations } = useLayout();
  const {
    conversations,
    currentConversation,
    isLoadingConversations,
    hasMoreConversations,
    deleteConversation,
    startNewChat,
    loadMoreConversations,
    updateConversation,
    toggleFavorite,
    usage,
    selectConversation,
    credits,
    conversationAttention,
    processingConversationId,
  } = useChat();

  // Referral entry points: never in demo mode, and only for whoever holds
  // `referrals.view` — the owner, or a member the owner granted it (rewards are
  // still paid to the account). Purple once the balance is running low (below 500 credits).
  const memberPerms = useMemberPermissions();
  const lowCredits = credits != null && Number.isFinite(credits.credits) && credits.credits < REFERRAL_CARD_CREDIT_THRESHOLD;
  const showReferral = !DEMO_MODE && canSeeReferrals(memberPerms);
  const openReferrals = useOpenReferrals();

  const [deleteTarget, setDeleteTarget] = React.useState<string | null>(null);
  const [editingId, setEditingId] = React.useState<string | null>(null);
  const [editTitle, setEditTitle] = React.useState('');
  const taskListRef = React.useRef<HTMLDivElement>(null);
  const [taskListScrolled, setTaskListScrolled] = React.useState(false);
  const [taskListAtBottom, setTaskListAtBottom] = React.useState(false);
  const [scrollThumb, setScrollThumb] = React.useState<{ top: number; height: number } | null>(null);
  const [taskListHovered, setTaskListHovered] = React.useState(false);

  const updateScrollThumb = React.useCallback(() => {
    const el = taskListRef.current;
    if (!el) { setScrollThumb(null); return; }
    const { scrollTop, scrollHeight, clientHeight } = el;
    if (scrollHeight <= clientHeight) { setScrollThumb(null); return; }
    const thumbH = Math.max(20, (clientHeight / scrollHeight) * clientHeight);
    const thumbTop = (scrollTop / (scrollHeight - clientHeight)) * (clientHeight - thumbH);
    setScrollThumb({ top: thumbTop, height: thumbH });
  }, []);

  const handleTaskListScroll = React.useCallback(() => {
    const el = taskListRef.current;
    if (el) {
      setTaskListScrolled(el.scrollTop > 0);
      setTaskListAtBottom(el.scrollTop + el.clientHeight >= el.scrollHeight - 2);
    }
    updateScrollThumb();
  }, [updateScrollThumb]);

  // Update thumb + bottom fade when conversations change or on mount
  React.useEffect(() => {
    updateScrollThumb();
    const el = taskListRef.current;
    if (el) {
      setTaskListAtBottom(el.scrollTop + el.clientHeight >= el.scrollHeight - 2);
    }
  }, [conversations.length, updateScrollThumb]);

  // Context bar computations (moved from RightPanel — Figma shows it on left panel)
  const contextTokens = usage?.sessionTotals?.totalInputTokens || 0;

  const contextPct = React.useMemo(() => {
    if (!usage?.contextWindow || !contextTokens) return 0;
    return Math.min(100, Math.round((contextTokens / usage.contextWindow) * 100));
  }, [usage?.contextWindow, contextTokens]);

  const tokenDisplay = React.useMemo(() => {
    if (!usage?.contextWindow) return null;
    return `${formatTokensCompact(contextTokens)} / ${formatTokensCompact(usage.contextWindow)}`;
  }, [usage?.contextWindow, contextTokens]);

  /* Spend shown as credits charged in this chat, from the credit ledger (the
     same rows billing uses), not a dollar figure derived from tokens. */
  /* The key also carries the live balance: credits_deducted lands on every step of a
     task, so this figure follows spend during the run instead of jumping at the end. */
  const creditsLiveKey = `${credits?.credits ?? ''}|${usage?.sessionTotals?.totalInputTokens ?? ''}|${usage?.streamingOutputTokens ?? ''}`;
  const creditsUsed = useChatCreditsUsed(DEMO_MODE ? null : currentConversation?.id, creditsLiveKey);
  const creditsDisplay = creditsUsed == null ? null : formatCreditsUsed(creditsUsed);
  const contextTooltip = usage?.contextWindow
    ? formatContextTooltip(contextTokens, usage.contextWindow, creditsUsed)
    : undefined;


  /* Working chats come first; otherwise preserve server order. */
  const [searchQuery, setSearchQuery] = React.useState('');
  const searchInputRef = React.useRef<HTMLInputElement>(null);
  /* Collapsed Search icon: open the sidebar, then focus the search box once it is visible. */
  const openSearch = React.useCallback(() => {
    if (!conversationsOpen) toggleConversations();
    window.setTimeout(() => searchInputRef.current?.focus(), 200);
  }, [conversationsOpen, toggleConversations]);
  /* The sidebar status strip is for chats you are NOT looking at (working / done /
     waiting for an answer in the background). The open chat shows its own question
     in the message list, so it never gets the ? hand here. */
  const attnOf = React.useCallback((id: string) => {
    const a = conversationAttention?.[id];
    if (a === 'error') return 'error' as const;
    if (id === currentConversation?.id && a === 'question') return undefined;
    return a;
  }, [conversationAttention, currentConversation?.id]);
  const isWorking = React.useCallback((id: string) => {
    const a = attnOf(id);
    return processingConversationId === id || (a === 'running');
  }, [attnOf, processingConversationId]);
  /* Chats waiting for the user's answer (the open one reads the presence bus). */
  const questionIds = React.useMemo(
    () => conversations.filter((c) => attnOf(c.id) === 'question').map((c) => c.id),
    [conversations, attnOf, currentConversation?.id],
  );
  const runningIds = React.useMemo(
    () => conversations.filter((c) => c.id !== currentConversation?.id && attnOf(c.id) !== 'question' && attnOf(c.id) !== 'error' && isWorking(c.id)).map((c) => c.id),
    [conversations, attnOf, isWorking],
  );
  const doneIds = React.useMemo(
    () => conversations.filter((c) => c.id !== currentConversation?.id && attnOf(c.id) === 'done' && !isWorking(c.id)).map((c) => c.id),
    [conversations, attnOf, isWorking],
  );
  const errorIds = React.useMemo(
    () => conversations.filter((c) => c.id !== currentConversation?.id && attnOf(c.id) === 'error').map((c) => c.id),
    [conversations, attnOf],
  );
  /* Order: working / needs-answer first, then finished or failed, then the rest. */
  const numbered = React.useMemo(() => {
    const rank = (id: string) => {
      const a = attnOf(id);
      if (isWorking(id) || a === 'question') return 0;
      if (a === 'done' || a === 'error') return 1;
      return 2;
    };
    return conversations
      .map((c, i) => ({ convo: c, no: i + 1, r: rank(c.id) }))
      .sort((x, y) => x.r - y.r || x.no - y.no);
  }, [conversations, attnOf, isWorking]);
  // Slack-style results: message snippets whose text matches the query.
  type SearchHit = { id: string; title: string; at: number | null; snippet: string };
  const [hits, setHits] = React.useState<SearchHit[]>([]);
  const [searchFocused, setSearchFocused] = React.useState(false);
  const [searchDone, setSearchDone] = React.useState(false); // results for the current query have arrived
  const [activeHit, setActiveHit] = React.useState(0);
  React.useEffect(() => {
    const q = searchQuery.trim();
    setSearchDone(false);
    setActiveHit(0);
    if (q.length < 2 || DEMO_MODE) {
      setHits([]);
      return;
    }
    let cancelled = false;
    const timer = window.setTimeout(() => {
      conversationsApi
        .searchContent(q)
        .then((res) => {
          if (cancelled) return;
          setHits((res.results || []).map((r) => {
            const ts = r.last_message_at ? new Date(r.last_message_at).getTime() : NaN;
            return { id: r.id, title: r.title, at: Number.isNaN(ts) ? null : ts, snippet: makeSnippet(r.matching_content || '', q) };
          }));
          setSearchDone(true);
        })
        .catch(() => { if (!cancelled) { setHits([]); setSearchDone(true); } });
    }, 300);
    return () => { cancelled = true; window.clearTimeout(timer); };
  }, [searchQuery]);
  const openHit = React.useCallback((id: string) => {
    const q = searchQuery.trim();
    selectConversation(id).catch(() => { /* surfaced by ChatContext error state */ });
    jumpToMatch(q);
    setSearchQuery('');
    setHits([]);
  }, [selectConversation, searchQuery]);
  const onSearchKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'Escape') { setSearchQuery(''); setHits([]); (e.target as HTMLInputElement).blur(); return; }
    if (!hits.length) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); setActiveHit((i) => (i + 1) % hits.length); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); setActiveHit((i) => (i - 1 + hits.length) % hits.length); }
    else if (e.key === 'Enter') { e.preventDefault(); openHit(hits[activeHit]?.id ?? hits[0].id); }
  };
  const searching = searchQuery.trim().length >= 2 && !DEMO_MODE;
  const visibleChats = React.useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return q ? numbered.filter((x) => x.convo.title.toLowerCase().includes(q)) : numbered;
  }, [numbered, searchQuery]);

  // --- Nav actions — open as tabs ---

  const handleNewTask = () => {
    startNewChat();
  };

  /* Support / Report-a-Bug now live in the New-tab launcher (after the
     Connectors row), reached via the right-panel "+" → launcher rows — so the
     sidebar no longer owns dedicated entry points for them. */

  const handleSelectConversation = (id: string) => {
    // Direct selection — TabBar was removed when the sidebar shipped, so the
    // sidebar now drives currentConversation in ChatContext directly.
    selectConversation(id).catch(() => { /* surfaced by ChatContext error state */ });
  };

  const handleDelete = async () => {
    if (deleteTarget) {
      await deleteConversation(deleteTarget);
      setDeleteTarget(null);
    }
  };

  /* Enter or the tick saves and drops straight back to the normal row (edit +
     delete icons). The row closes even if the save fails — the list keeps
     the old name and ChatContext's error state surfaces the failure — so the
     input can never get stuck open. An empty or unchanged name just closes. */
  const handleRename = async (id: string) => {
    const title = editTitle.trim();
    const current = conversations.find((c) => c.id === id)?.title;
    setEditingId(null);
    setEditTitle('');
    if (!title || title === current) return;
    try {
      await updateConversation(id, { title });
    } catch { /* surfaced by ChatContext error state */ }
  };

  /* The site's agents have their own panel; one click from the rail.
     Not offered to a client behind a handover. */
  const siteAgentsOff = String((window.wposConfig ?? window.wpchatNext)?.siteAgentsAvailable ?? '1') === '0';
  const receptionistNav = (isHandoffLocked() || siteAgentsOff) ? [] : [{
    icon: <NavReceptionistIcon />,
    label: t('shell.sidebar.receptionist'),
    action: () => window.dispatchEvent(new Event(OPEN_RECEPTIONIST_EVENT)),
    active: false,
  }];

  const startEditing = (convo: Conversation) => {
    setEditingId(convo.id);
    setEditTitle(convo.title);
  };

  /* ── Collapsed sidebar — Figma (2253:3209): 58px wide icon strip ── */
  /* Mirrors open sidebar layout structure exactly so icons stay in the same Y positions.
     Rendered as a layer inside the animating wrapper below — fills its 58px
     layer (bg + right border live on the wrapper). */
  const collapsedPanel = (
      <div className="flex flex-col h-full w-full">
        {/* Header — 50px bar with the toggle icon vertically centered, keeping
             the icon in the same Y position as the expanded logo (no jump on
             toggle). No bottom border in the narrow strip (its right-edge border
             is the divider). */}
        <div
          className="flex items-center justify-center px-5 shrink-0"
          style={{ height: 50, boxSizing: 'border-box' }}
        >
          <SidebarTooltip label={t('shell.sidebar.openSidebar')}>
          <button
            onClick={toggleConversations}
            className="shrink-0 cursor-pointer transition-colors"
            style={{
              padding: 0, border: 'none', background: 'transparent',
              lineHeight: 0, minHeight: 0, width: 20, height: 20,
              display: 'flex', alignItems: 'center', justifyContent: 'center',
              position: 'relative', overflow: 'visible',
            }}
            aria-label={conversations.length > 1 ? `${t('shell.sidebar.openSidebar')} (${conversations.length})` : t('shell.sidebar.openSidebar')}
          >
            {/* Color lives on this span, not the <button> — WP admin's
                `button { color: inherit !important }` reset would otherwise
                override an inline button color. The svg uses currentColor. */}
            <span style={{ color: '#797979', display: 'flex' }}>
              <FlexAlignLeftIcon />
            </span>
          </button>
          </SidebarTooltip>
        </div>

        {/* Nav icons — collapsed sidebar shows only New chat (other surfaces
            moved out when the sidebar was removed; this slim restore covers
            only chat history + context). */}
        <nav className="shrink-0 px-[10px] flex flex-col gap-[6px]" style={{ paddingTop: 0 }}>
          {[
            { icon: <NavPlusIcon />, label: t('shell.sidebar.newTask'), action: handleNewTask, active: false },
          ].map((item) => (
            <SidebarTooltip key={item.label} label={item.label}>
              <div
                role="button"
                tabIndex={0}
                onClick={item.action}
                onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); item.action(); } }}
                className={cn('flex items-center justify-center rounded-[8px] cursor-pointer hover:bg-[var(--row-hover)]', item.active && 'bg-[var(--row-active)]')}
                style={{ height: 34, color: 'var(--text-muted)', transition: 'background-color 0.4s cubic-bezier(0.4, 0, 0.2, 1)' }}
                aria-label={item.label}
              >
                <span className="shrink-0" style={{ width: 18, height: 18, display: 'flex', alignItems: 'center', justifyContent: 'center', color: 'var(--G1-DM)' }}>
                  {item.icon}
                </span>
              </div>
            </SidebarTooltip>
          ))}
        </nav>

        {/* The only chat signal in the closed sidebar, and only when it needs
            the user: a hand when a chat is waiting for an answer. Finished /
            working / failed chats stay quiet here (they show in the open
            sidebar) so the strip never nags. Click jumps to that chat. */}
        {questionIds.length > 0 && (
          <div className="shrink-0 px-[10px]" style={{ paddingTop: 6 }}>
            <SidebarTooltip label={questionIds.length > 1 ? `${t('shell.sidebar.chatNeedsAnswer')} (${questionIds.length})` : t('shell.sidebar.chatNeedsAnswer')}>
              <div
                role="button"
                tabIndex={0}
                onClick={toggleConversations}
                onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleConversations(); } }}
                className="relative flex items-center justify-center rounded-[8px] cursor-pointer hover:bg-[var(--row-hover)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[var(--accent-primary)]"
                style={{ height: 34, color: 'var(--accent-primary)' }}
                aria-label={questionIds.length > 1 ? `${t('shell.sidebar.chatNeedsAnswer')} (${questionIds.length})` : t('shell.sidebar.chatNeedsAnswer')}
              >
                <Hand size={18} strokeWidth={1.9} aria-hidden="true" />
                {questionIds.length > 1 && (
                  <span aria-hidden="true" className="absolute font-semibold" style={{ top: 3, insetInlineEnd: 5, fontSize: 9, lineHeight: 1 }}>{questionIds.length}</span>
                )}
              </div>
            </SidebarTooltip>
          </div>
        )}

        {/* A failed chat: a quiet red dot, under the hand when both show.
            Click jumps to the failed chat (another one first if you're in it). */}
        {errorIds.length > 0 && (
          <div className="shrink-0 px-[10px]" style={{ paddingTop: 6 }}>
            <SidebarTooltip label={errorIds.length > 1 ? `${t('shell.sidebar.chatError')} (${errorIds.length})` : t('shell.sidebar.chatError')}>
              <div
                role="button"
                tabIndex={0}
                onClick={toggleConversations}
                onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleConversations(); } }}
                className="flex items-center justify-center gap-[3px] rounded-[8px] cursor-pointer hover:bg-[var(--row-hover)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-red-500"
                style={{ height: 34 }}
                aria-label={errorIds.length > 1 ? `${t('shell.sidebar.chatError')} (${errorIds.length})` : t('shell.sidebar.chatError')}
              >
                <span aria-hidden="true" className="rounded-full bg-red-500" style={{ width: 9, height: 9 }} />
                {errorIds.length > 1 && <span aria-hidden="true" className="font-semibold text-red-500" style={{ fontSize: 10, lineHeight: 1 }}>{errorIds.length}</span>}
              </div>
            </SidebarTooltip>
          </div>
        )}

        {/* Working (pulsing dot) and finished-unread (green tick): quiet, small,
            below the hand and the red dot. Click jumps to that chat (another
            one first if you're already in it). */}
        {([
          { key: 'running', ids: runningIds, label: t('shell.sidebar.chatWorking') },
          { key: 'done', ids: doneIds, label: t('shell.sidebar.chatDone') },
        ] as const).filter((g) => g.ids.length > 0).map(({ key, ids, label }) => {
          const go = toggleConversations;
          const text = ids.length > 1 ? `${label} (${ids.length})` : label;
          return (
            <div key={key} className="shrink-0 px-[10px]" style={{ paddingTop: 6 }}>
              <SidebarTooltip label={text}>
                <div
                  role="button"
                  tabIndex={0}
                  onClick={go}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } }}
                  className="flex items-center justify-center gap-[3px] rounded-[8px] cursor-pointer hover:bg-[var(--row-hover)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-[var(--accent-primary)]"
                  style={{ height: 34 }}
                  aria-label={text}
                >
                  {key === 'done'
                    ? <span aria-hidden="true" className="rounded-full" style={{ width: 9, height: 9, background: STATUS_GREEN }} />
                    : <span aria-hidden="true" className="rounded-full motion-safe:animate-pulse" style={{ width: 9, height: 9, background: 'var(--accent-primary)' }} />}
                  {ids.length > 1 && <span aria-hidden="true" className="font-semibold" style={{ fontSize: 10, lineHeight: 1, color: key === 'done' ? STATUS_GREEN : 'var(--accent-primary)' }}>{ids.length}</span>}
                </div>
              </SidebarTooltip>
            </div>
          );
        })}


        {/* The closed sidebar lists no chats: just a spacer. Chat status is
            summarised by the single badge on the toggle above. */}
        <div className="flex-1 min-h-0" />


        {/* Site Agents */}
        {receptionistNav.length > 0 && (
          <nav className="shrink-0 px-[10px] pt-[8px] pb-[6px] flex flex-col gap-[6px]">
            {receptionistNav.map((item) => (
              <SidebarTooltip key={item.label} label={item.label}>
                <div
                  role="button"
                  tabIndex={0}
                  onClick={item.action}
                  onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); item.action(); } }}
                  className="flex items-center justify-center rounded-[8px] cursor-pointer hover:bg-[var(--row-hover)]"
                  style={{ height: 34, color: 'var(--text-muted)' }}
                  aria-label={item.label}
                >
                  <span className="shrink-0" style={{ width: 18, height: 18, display: 'flex', alignItems: 'center', justifyContent: 'center', color: 'var(--G1-DM)' }}>
                    {item.icon}
                  </span>
                </div>
              </SidebarTooltip>
            ))}
          </nav>
        )}

        {/* Support + Report a Bug moved into the New-tab launcher (after the
            Connectors row), so the collapsed strip no longer carries them. */}

        {/* Theme control moved to Settings > Preferences > Appearance
            (System / Dark / Light). */}

        {/* Referral — icon only in the collapsed strip, copy in the tooltip. */}
        {showReferral && (
          <div className="shrink-0 px-[10px] pb-[6px]">
            <SidebarTooltip label={`${t('shell.sidebar.referralTitle', { credits: REFERRAL_TOTAL_CREDITS.toLocaleString('en-US') })} · ${t('shell.sidebar.referralSub')}`}>
              <div
                role="button"
                tabIndex={0}
                onClick={openReferrals}
                onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openReferrals(); } }}
                className="flex items-center justify-center rounded-[8px] cursor-pointer hover:bg-[var(--row-hover)]"
                style={{ height: 34, color: lowCredits ? REFERRAL_PURPLE : 'var(--text-muted)', transition: 'background-color 0.4s cubic-bezier(0.4, 0, 0.2, 1)' }}
                aria-label={t('shell.sidebar.referralTitle', { credits: REFERRAL_TOTAL_CREDITS.toLocaleString('en-US') })}
              >
                <Gift size={16} strokeWidth={1.5} />
              </div>
            </SidebarTooltip>
          </div>
        )}

        {/* Context ring — Figma: 18×18, bottom 12px, centered in 58px strip */}
        <CollapsedContextRing contextPct={contextPct} tokenDisplay={tokenDisplay} creditsDisplay={creditsDisplay} />
      </div>
  );

  /* ── Expanded sidebar ── rendered as a layer inside the animating wrapper
     below. Fills its --conversations-width layer; the fixed-width layer keeps
     long chat titles truncating instead of widening the panel (kanban #214). */
  const expandedPanel = (
    <div className="flex flex-col h-full w-full">
      {/* Header — a 50px bar that mirrors the right-panel tabs bar (height 50 +
          1px bottom border) so the left divider lines up with the right panel's
          border, logo vertically centered. */}
      <div
        className="flex items-center justify-between px-5 shrink-0"
        style={{ height: 50, boxSizing: 'border-box', borderBottom: '1px solid var(--border-composer)' }}
      >
        {/* Left: logo toggle + WPOS text — Figma: gap 8px, horizontal center-aligned */}
        <div className="flex items-center gap-[8px]">
          <button
            onClick={toggleConversations}
            className="shrink-0 cursor-pointer"
            style={{
              padding: 0,
              margin: 0,
              border: 'none',
              background: 'transparent',
              lineHeight: 0,
              minHeight: 0,
              width: 20,
              height: 20,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
            }}
            aria-label={t('shell.sidebar.closeSidebar')}
          >
            <CursorClickIcon />
          </button>

          <span
            className="text-[13px] leading-[normal] font-medium uppercase"
            style={{ fontFamily: 'var(--font-geist)', color: 'var(--text-muted)', letterSpacing: '2px' }}
          >
            WPOS
          </span>
        </div>

        {/* Right: new chat icon. The light/dark toggle now lives at the rail
            footer (bottom-anchored) so its placement matches the collapsed
            rail instead of sitting diagonally opposite in the header. */}
        <div className="flex items-center gap-[12px] shrink-0">
          {/* new chat icon — Figma: flex-align-left 18x18 at right=20 from panel edge */}
          <SidebarTooltip label={t('shell.sidebar.closeSidebar')}>
          <div
            role="button"
            tabIndex={0}
            onClick={toggleConversations}
            onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleConversations(); } }}
            className="transition-colors cursor-pointer shrink-0"
            style={{ color: 'var(--icon-muted)' }}
            onMouseEnter={(e) => (e.currentTarget.style.color = 'var(--icon-muted-hover)')}
            onMouseLeave={(e) => (e.currentTarget.style.color = 'var(--icon-muted)')}
            aria-label={t('shell.sidebar.togglePanel')}
          >
            <FlexAlignLeftIcon />
          </div>
          </SidebarTooltip>
        </div>
      </div>

      {/* Divider now lives on the header's borderBottom (above) so it aligns
          with the right-panel tabs bar border on the same horizontal line. */}

      {/* Content area — no outer scroll; each section scrolls independently */}
      <div className="flex flex-col flex-1 overflow-hidden">

        {/* Nav — slim restore: only New chat. Other surfaces (Library /
             Connectors / Code / Settings / Support / Report-a-Bug) live
             elsewhere in the app after the sidebar removal. */}
        <nav className="shrink-0 px-[10px] flex flex-col gap-[6px]" style={{ paddingTop: 12 }}>
          {[
            { icon: <NavPlusIcon />, label: t('shell.sidebar.newTask'), action: handleNewTask, active: false },
          ].map((item) => (
            <div
              key={item.label}
              role="button"
              tabIndex={0}
              onClick={item.action}
              onKeyDown={(e) => { if ((e.key === 'Enter' || e.key === ' ') && item.action) { e.preventDefault(); item.action(); } }}
              className={cn('flex items-center gap-[8px] rounded-[8px] cursor-pointer hover:bg-[var(--row-active)]', item.active && 'bg-[var(--row-active)]')}
              style={{ height: 34, paddingInlineStart: 10, paddingInlineEnd: 10, color: 'var(--text-body)', transition: 'background-color 0.4s cubic-bezier(0.4, 0, 0.2, 1)' }}
            >
              <span className="shrink-0" style={{ width: 18, height: 18, display: 'flex', alignItems: 'center', justifyContent: 'center', color: 'var(--G1-DM)' }}>
                {item.icon}
              </span>
              <span className="text-[13px] leading-[22px] font-medium whitespace-nowrap"
                style={{ fontFamily: 'var(--font-geist)', color: 'var(--text-body)' }}>{item.label}</span>
            </div>
          ))}
        </nav>

        {/* Search */}
        <div className="px-[10px] pt-[6px] shrink-0">
          <div
            className="flex items-center gap-[8px] rounded-[10px] transition-colors"
            style={{
              height: 36,
              paddingInlineStart: 10,
              paddingInlineEnd: 10,
              color: 'var(--G1-DM)',
              background: 'var(--surface-composer)',
              border: `1px solid ${searchFocused ? 'var(--border-composer-focus)' : 'var(--border-composer)'}`,
            }}
          >
            <span className="shrink-0" style={{ width: 18, height: 18, display: 'flex', alignItems: 'center', justifyContent: 'center' }}><NavSearchIcon /></span>
            <input
              ref={searchInputRef}
              type="text"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              onKeyDown={onSearchKeyDown}
              onFocus={() => setSearchFocused(true)}
              onBlur={() => window.setTimeout(() => setSearchFocused(false), 150)}
              placeholder={t('shell.sidebar.search')}
              aria-label={t('shell.sidebar.search')}
              className="flex-1 min-w-0 bg-transparent text-[13px] font-medium"
              style={{ fontFamily: 'var(--font-geist)', color: 'var(--text-body)', outline: 'none', border: 'none', boxShadow: 'none', padding: 0, margin: 0, minHeight: 0, height: 22 }}
            />
          </div>
        </div>

        {!searching && (<>
        {/* "All tasks" section header — Inter Tight Medium 15px #808080. Tighter
             top gap so it sits close under the New task nav row. */}
        <div className="px-5 pt-[16px] pb-[12px] shrink-0">
          <span
            className="text-[13px] leading-[normal] font-medium"
            style={{ fontFamily: 'var(--font-geist)', color: 'var(--G1-DM)' }}
          >
            {t('shell.sidebar.allTasks')}
          </span>
        </div>

        {/* Expanded sidebar uses the full available height for the chat list. */}
        <div
          className="relative flex-1 min-h-0 flex flex-col"
          onMouseEnter={() => { setTaskListHovered(true); updateScrollThumb(); }}
          onMouseLeave={() => setTaskListHovered(false)}
        >
          {/* Scroll-edge fades removed — the bottom fade (linear-gradient
              var(--surface-canvas)→transparent) overlaid the last visible row and, on hover,
              darkened its lower half on top of the var(--surface-hover) hover bg, so the
              hover read as a vertical gradient instead of a clean solid color.
              The custom scroll thumb below already signals scrollability, so the
              fades were redundant. (taskListScrolled / taskListAtBottom state is
              left in place but now unused — harmless, noUnusedLocals is off.) */}
          {/* Custom scroll indicator — no native browser hover effects */}
          {taskListHovered && scrollThumb && (
            <div
              className="absolute end-[2px] z-10 pointer-events-none"
              style={{
                top: scrollThumb.top,
                height: scrollThumb.height,
                width: 4,
                borderRadius: 4,
                background: 'var(--surface-hover)',
                transition: 'opacity 0.15s',
              }}
            />
          )}
        <div className="px-[10px] py-[2px] overflow-y-auto thin-scrollbar flex-1 min-h-0" ref={taskListRef} onScroll={handleTaskListScroll}>
          {isLoadingConversations && conversations.length === 0 ? (
            <div className="flex flex-col gap-[8px]">
              {[65, 80, 55, 72, 48].map((w, i) => (
                <div key={i} className="flex items-center rounded-[8px]" style={{ height: 36, paddingInlineStart: 10 }}>
                  <div className="rounded" style={{ height: 12, width: `${w}%`, background: 'var(--row-hover)', opacity: 0.6 }} />
                </div>
              ))}
            </div>
          ) : conversations.length === 0 ? null : (
            <div className="flex flex-col gap-[8px]">
              {visibleChats.map(({ convo }) => (
                <ConversationItem
                  key={convo.id}
                  conversation={convo}
                  active={currentConversation?.id === convo.id}
                  attention={attnOf(convo.id)}
                  running={processingConversationId === convo.id}
                  isEditing={editingId === convo.id}
                  editTitle={editTitle}
                  onSelect={() => handleSelectConversation(convo.id)}
                  onDelete={() => setDeleteTarget(convo.id)}
                  onStartEdit={() => startEditing(convo)}
                  onEditChange={setEditTitle}
                  onEditSubmit={() => handleRename(convo.id)}
                  onEditCancel={() => { setEditingId(null); setEditTitle(''); }}
                  onToggleFavorite={() => toggleFavorite(convo.id)}
                />
              ))}

              {/* Load more */}
              {hasMoreConversations && (
                <div className="py-4 text-center">
                  <button
                    onClick={loadMoreConversations}
                    className="text-[13px] font-medium text-[var(--text-dim)] hover:text-[var(--text-muted)] transition-colors"
                  >
                    {t('shell.sidebar.loadMore')}
                  </button>
                </div>
              )}
            </div>
          )}
        </div>
        </div>
        </>)}

        {searching && (
          <div
            role="listbox"
            data-search-results
            className="flex-1 min-h-0 overflow-y-auto thin-scrollbar px-[10px] pt-[10px]"
            style={{ animation: 'ewb-sr-in 180ms ease-out both' }}
          >
            <style>{`@keyframes ewb-sr-in{from{opacity:0;transform:translateY(-6px)}to{opacity:1;transform:none}}@media (prefers-reduced-motion:reduce){[data-search-results],[data-search-hit]{animation:none!important}}`}</style>
            {searchDone && hits.length === 0 && (
              <div className="px-[12px] py-[10px] text-[13px]" style={{ color: 'var(--G1-DM)', fontFamily: 'var(--font-geist)' }}>
                {t('composer.library.noMatches')}
              </div>
            )}
            {hits.map((h, idx) => (
              <button
                key={h.id}
                type="button"
                role="option"
                aria-selected={idx === activeHit}
                data-search-hit
                onMouseEnter={() => setActiveHit(idx)}
                onClick={() => openHit(h.id)}
                className="w-full text-start px-[12px] py-[10px] block rounded-[8px] transition-colors outline-none"
                style={{
                  background: idx === activeHit ? 'var(--surface-hover)' : 'transparent',
                  borderTop: idx > 0 ? '1px solid var(--hairline-soft)' : 'none',
                  fontFamily: 'var(--font-geist)',
                  animation: `ewb-sr-in 200ms ease-out ${Math.min(idx, 8) * 35}ms both`,
                }}
              >
                <div className="text-[13px] leading-[18px] truncate" style={{ color: 'var(--text-body)' }}>
                  <Highlight text={h.snippet || h.title} q={searchQuery.trim()} />
                </div>
                <div className="text-[11px] leading-[16px] truncate" style={{ color: 'var(--G1-DM)' }}>
                  {h.title}{h.at ? ` · ${new Date(h.at).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}` : ''}
                </div>
              </button>
            ))}
          </div>
        )}
      </div>

      {/* Support + Report a Bug moved into the New-tab launcher (after the
           Connectors row), so the sidebar footer nav was removed. */}

      {/* Site Agents — pinned at the bottom, like the closed strip. */}
      {receptionistNav.length > 0 && (
        <nav className="shrink-0 px-[10px] pt-[6px] pb-[6px] flex flex-col gap-[6px]">
          {receptionistNav.map((item) => (
            <div
              key={item.label}
              role="button"
              tabIndex={0}
              onClick={item.action}
              onKeyDown={(e) => { if ((e.key === 'Enter' || e.key === ' ') && item.action) { e.preventDefault(); item.action(); } }}
              className="flex items-center gap-[8px] rounded-[8px] cursor-pointer hover:bg-[var(--row-active)]"
              style={{ height: 34, paddingInlineStart: 10, paddingInlineEnd: 10, color: 'var(--text-body)' }}
            >
              <span className="shrink-0" style={{ width: 18, height: 18, display: 'flex', alignItems: 'center', justifyContent: 'center', color: 'var(--G1-DM)' }}>
                {item.icon}
              </span>
              <span className="text-[13px] leading-[22px] font-medium whitespace-nowrap"
                style={{ fontFamily: 'var(--font-geist)', color: 'var(--text-body)' }}>{item.label}</span>
            </div>
          ))}
        </nav>
      )}

      {/* Referral card — permanent, directly above the footer divider. */}
      {showReferral && <ReferralCard highlight={lowCredits} />}

      {/* Theme control moved to Settings > Preferences > Appearance
          (System / Dark / Light). */}

      {/* Divider above the context footer bar */}
      <div className="shrink-0" style={{ height: 1, background: 'var(--border-composer)' }} />

      {/* Footer "Context" bar — ring at left=10, then two rows: "Context" / X%
           (text-body) and compact tokens / credits (text-muted); hover for exact values.
           Height 55 so this bar + its 1px top divider form a 56px band that
           matches the right-panel Tasks notch band — so the left context border
           and the Tasks panel border land on the same horizontal line. */}
      <div
        className="shrink-0 flex items-center gap-[8px] px-[10px] tabular-nums"
        style={{ height: 55, background: 'var(--sidebar-bg)', fontFamily: 'var(--font-geist)' }}
        title={contextTooltip}
      >
        <ContextRing pct={contextPct} />
        {/* Two rows so the figures never compete for one line: "Context" /
            pct on top, tokens · credits below. Numbers are nowrap + shrink-0
            and never truncate; only the "Context" label may yield. */}
        <div className="flex flex-col gap-[3px] min-w-0 flex-1 text-[12px] leading-[normal] font-medium whitespace-nowrap">
          <div className="flex items-center justify-between gap-[8px]" style={{ color: 'var(--text-body)' }}>
            <span className="min-w-0 overflow-hidden">{t('shell.sidebar.context')}</span>
            <span className="shrink-0">{contextPct}%</span>
          </div>
          {(tokenDisplay || creditsUsed != null) && (
            <div className="flex items-center justify-between gap-[8px]" style={{ color: 'var(--text-muted)' }}>
              {tokenDisplay && <span className="shrink-0">{tokenDisplay}</span>}
              {creditsUsed != null && (
                <span className="shrink-0">
                  {t('shell.sidebar.creditsUsed', { count: Math.max(0, Math.round(creditsUsed)), n: Math.max(0, Math.round(creditsUsed)).toLocaleString('en-US') })}
                </span>
              )}
            </div>
          )}
        </div>
      </div>

      {/* Delete confirmation */}
      {deleteTarget && (
        <ConfirmDialog
          title={t('shell.sidebar.deleteTitle')}
          message={t('shell.sidebar.deleteMessage')}
          onConfirm={handleDelete}
          onCancel={() => setDeleteTarget(null)}
        />
      )}
    </div>
  );

  /* Animating wrapper — width slides between the collapsed strip (58px) and
     the expanded panel (--conversations-width), mirroring the right panel's
     expand/collapse. The two layouts are layered absolutely and left-anchored
     so the wrapper just clips/reveals them as the width animates, while a
     cross-fade swaps which one reads. bg + right border live here so the
     layers never double up. */
  return (
    <div
      className="relative flex h-full overflow-hidden"
      style={{
        width: conversationsOpen ? 'var(--conversations-width)' : 58,
        minWidth: conversationsOpen ? 'var(--conversations-width)' : 58,
        maxWidth: conversationsOpen ? 'var(--conversations-width)' : 58,
        background: 'var(--sidebar-bg)',
        borderInlineEnd: '1px solid var(--sidebar-border)',
        transition:
          'width 160ms cubic-bezier(0.22, 1, 0.36, 1), min-width 160ms cubic-bezier(0.22, 1, 0.36, 1), max-width 160ms cubic-bezier(0.22, 1, 0.36, 1)',
      }}
    >
      {/* Expanded layout — pinned at full width, left-anchored. */}
      {/* The hidden layer is inert as well as aria-hidden: otherwise its
          "Close sidebar" button could still be focused and reached
          while the sidebar is closed. `inert: ''` is right for React 18;
          React 19 treats inert as a boolean (and '' as false), so this
          becomes `inert` / `inert={true}` on that upgrade. */}
      <div
        aria-hidden={!conversationsOpen}
        {...(!conversationsOpen ? { inert: '' } : {})}
        style={{
          position: 'absolute',
          top: 0,
          insetInlineStart: 0,
          height: '100%',
          width: 'var(--conversations-width)',
          opacity: conversationsOpen ? 1 : 0,
          pointerEvents: conversationsOpen ? 'auto' : 'none',
          transition: 'opacity 160ms cubic-bezier(0.22, 1, 0.36, 1)',
        }}
      >
        {expandedPanel}
      </div>

      {/* Collapsed icon strip — pinned at 58px, left-anchored, fades in as the
          wrapper narrows. */}
      <div
        data-chat-strip=""
        aria-hidden={conversationsOpen}
        {...(conversationsOpen ? { inert: '' } : {})}
        style={{
          position: 'absolute',
          top: 0,
          insetInlineStart: 0,
          height: '100%',
          width: 58,
          opacity: conversationsOpen ? 0 : 1,
          pointerEvents: conversationsOpen ? 'none' : 'auto',
          transition: 'opacity 160ms cubic-bezier(0.22, 1, 0.36, 1)',
        }}
      >
        {collapsedPanel}
      </div>
    </div>
  );
}

/* ---- Conversation Item ---- */
/* Figma (2104:7375–7407): 292x34, rounded 8px.
   Text: Inter Tight Medium 15px var(--text-body). Selected: bg var(--surface-canvas). Hover: bg var(--surface-canvas). */

interface ConversationItemProps {
  conversation: Conversation;
  attention?: 'question' | 'done' | 'running' | 'error';
  running?: boolean;
  active: boolean;
  isEditing: boolean;
  editTitle: string;
  onSelect: () => void;
  onDelete: () => void;
  onStartEdit: () => void;
  onEditChange: (value: string) => void;
  onEditSubmit: () => void;
  onEditCancel: () => void;
  onToggleFavorite: () => void;
}

function ConversationItem({
  conversation,
  attention,
  running,
  active,
  isEditing,
  editTitle,
  onSelect,
  onDelete,
  onStartEdit,
  onEditChange,
  onEditSubmit,
  onEditCancel,
  onToggleFavorite,
}: ConversationItemProps) {
  const { t } = useT();
  const working = (running || attention === 'running') && attention !== 'question';
  const editInputRef = React.useRef<HTMLInputElement>(null);

  React.useEffect(() => {
    if (isEditing) editInputRef.current?.focus();
  }, [isEditing]);

  if (isEditing) {
    return (
      <div className="flex items-center gap-2 px-[10px] rounded-[8px] bg-[var(--row-active)]" style={{ height: 34 }}>
        <input
          ref={editInputRef}
          type="text"
          value={editTitle}
          onChange={(e) => onEditChange(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter') onEditSubmit();
            if (e.key === 'Escape') onEditCancel();
          }}
          className="flex-1 bg-transparent text-[15px] font-medium min-w-0"
          style={{ fontFamily: 'var(--font-geist)', color: 'var(--text-body)' }}
        />
        <button onClick={onEditSubmit} className="text-[var(--accent-green)] hover:opacity-80" aria-label={t('shell.sidebar.saveName')}>
          <Check size={14} />
        </button>
      </div>
    );
  }

  return (
    <div
      className={cn(
        'group relative flex items-center px-[10px] rounded-[8px] overflow-hidden cursor-pointer',
        /* Selection states ride the shared B-DM ramp, matching the
           right-panel tabs bar: hover = B5-DM (var(--surface-composer)), active/selected =
           B6-DM (var(--border-composer)) — a notch brighter than hover so the selected chat
           reads as clearly distinct against the B3-DM (var(--surface-canvas)) panel. */
        active ? 'bg-[var(--row-active)]' : 'hover:bg-[var(--row-hover)]',
      )}
      style={{ height: 36, transition: 'background-color 0.4s cubic-bezier(0.4, 0, 0.2, 1)' }}
      onClick={onSelect}
      /* Drag a chat onto the composer to use it as context for the next
         message (ChatInput's window-level drop handler). A drag never fires
         onClick, so selecting still works. */
      draggable
      data-chat-row=""
      onDragStart={(e) => {
        e.dataTransfer.effectAllowed = 'copy';
        e.dataTransfer.setData(CHAT_REF_DRAG_TYPE, JSON.stringify({ id: conversation.id, title: conversation.title }));
      }}
    >
      <span
        /* overflow-hidden + whitespace-nowrap + text-clip = hard cut-off with
           NO ellipsis (the `truncate` shorthand would add the "…" dots). */
        className="ewb-bidi flex-1 overflow-hidden whitespace-nowrap text-clip text-[13px] leading-[normal] font-medium"
        style={working ? {
          fontFamily: 'var(--font-geist)',
          // Same sweep as the "thinking" label in the chat.
          backgroundImage: 'linear-gradient(90deg, #7C7C7C 35%, var(--text-primary) 50%, #7C7C7C 65%)',
          backgroundSize: '200% 100%',
          WebkitBackgroundClip: 'text',
          backgroundClip: 'text',
          color: 'transparent',
          animation: 'wpos-shimmer-text 2.4s linear infinite',
        } : { fontFamily: 'var(--font-geist)', color: 'var(--text-body)' }}
      >
        {conversation.title}
      </span>

      {/* Same status language as the closed sidebar: hand = waiting for your
          answer, red dot = failed, pulsing dot = working, green dot = finished
          and not opened yet. One fixed-size slot so rows never shift. */}
      {attention === 'question' ? (
        <span className="shrink-0 flex items-center justify-center" style={{ width: 16, height: 16 }} role="img" aria-label={t('shell.sidebar.chatNeedsAnswer')}>
          <Hand size={15} strokeWidth={2} className="text-[var(--accent-primary)]" />
        </span>
      ) : working ? (
        <span className="shrink-0 flex items-center justify-center" style={{ width: 16, height: 16 }} role="img" aria-label={t('shell.sidebar.chatWorking')}>
          <span className="rounded-full motion-safe:animate-pulse" style={{ width: 8, height: 8, background: 'var(--accent-primary)' }} />
        </span>
      ) : attention === 'error' ? (
        <span className="shrink-0 flex items-center justify-center" style={{ width: 16, height: 16 }} role="img" aria-label={t('shell.sidebar.chatError')}>
          <span className="rounded-full bg-red-500" style={{ width: 8, height: 8 }} />
        </span>
      ) : attention === 'done' ? (
        <span className="shrink-0 flex items-center justify-center" style={{ width: 16, height: 16 }} role="img" aria-label={t('shell.sidebar.chatDone')}>
          <span className="rounded-full" style={{ width: 8, height: 8, background: STATUS_GREEN }} />
        </span>
      ) : null}

      {/* Action buttons — absolute right. The icon block carries the row bg so
          it masks any title text behind it (no gradient fade). Its fade is
          pinned to the SAME 0.4s + easing as the row background above so the
          strip and the icon pill appear as one, with no staggered load. */}
      <div
        className="absolute end-0 inset-y-0 flex items-center opacity-0 group-hover:opacity-100"
        style={{ transition: 'opacity 0.4s cubic-bezier(0.4, 0, 0.2, 1)' }}
        onClick={(e) => e.stopPropagation()}
      >
        <div className="flex items-center gap-0.5 pe-[10px]" style={{ background: active ? 'var(--row-active)' : 'var(--row-hover)', fontFamily: 'var(--font-geist)' }}>
          <button
            onClick={onStartEdit}
            className="p-1 text-[var(--text-placeholder)] hover:text-[var(--text-muted)] transition-colors"
            aria-label={t('shell.sidebar.rename')}
            style={{ fontFamily: 'var(--font-geist)' }}
          >
            <Pencil size={13} />
          </button>
          <button
            onClick={onDelete}
            className="p-1 text-[var(--text-placeholder)] hover:text-red-400 transition-colors"
            aria-label={t('common.delete')}
            style={{ fontFamily: 'var(--font-geist)' }}
          >
            <Trash2 size={13} />
          </button>
        </div>
      </div>
    </div>
  );
}

/* ---- Workspace Files (moved from RightPanel) ---- */
/* Figma: folder icon 17px, name Regular 15px #ccc, gap 8px horizontal, gap 12px vertical */

const DEMO_FILES: WorkspaceFileNode[] = [
  { name: 'media', path: '/media', type: 'directory', children: [] },
  { name: 'design system', path: '/design-system', type: 'directory', children: [] },
  { name: 'sitemap', path: '/sitemap', type: 'directory', children: [] },
];

function WorkspaceFiles() {
  const { t } = useT();
  const [files, setFiles] = React.useState<WorkspaceFileNode[]>(DEMO_MODE ? DEMO_FILES : []);
  const [isLoading, setIsLoading] = React.useState(false);
  const [hasLoaded, setHasLoaded] = React.useState(DEMO_MODE);

  React.useEffect(() => {
    if (hasLoaded) return;
    setIsLoading(true);
    setHasLoaded(true);
    workspaceApi.listFiles()
      .then((result) => {
        // Filter out dotfiles/system directories (e.g. .claude-sessions, .playwright-mcp)
        const filtered = (result.tree || []).filter((n) => !n.name.startsWith('.'));
        setFiles(filtered);
      })
      .catch(() => {})
      .finally(() => setIsLoading(false));
  }, [hasLoaded]);

  if (isLoading) {
    return (
      <div className="flex items-center gap-2 text-[13px] text-[var(--text-dim)]">
        <Loader2 size={14} className="animate-spin" />
        {t('shell.sidebar.loadingFiles')}
      </div>
    );
  }

  if (files.length === 0) {
    return <p className="text-[13px] text-[var(--text-dim)] italic">{t('shell.sidebar.noWorkspaceFiles')}</p>;
  }

  return (
    <div className="flex flex-col gap-[12px]">
      {files.map((node) => (
        <FileTreeNode key={node.path} node={node} depth={0} />
      ))}
    </div>
  );
}

function FileTreeNode({ node, depth }: { node: WorkspaceFileNode; depth: number }) {
  const [isOpen, setIsOpen] = React.useState(false);
  const isDir = node.type === 'directory';

  return (
    <div>
      <div
        className="flex items-center gap-[8px] text-[15px] font-normal text-[var(--text-body)] cursor-pointer hover:text-[var(--text-primary)] transition-colors leading-[normal]"
        style={{ paddingInlineStart: depth * 16, fontFamily: 'var(--font-geist)' }}
        onClick={() => isDir && setIsOpen(!isOpen)}
      >
        {isDir ? (
          <FolderIcon />
        ) : (
          <File size={17} className="text-[#666] shrink-0" />
        )}
        <span className="truncate">{node.name}</span>
      </div>
      {isDir && isOpen && node.children && node.children.length > 0 && (
        <div className="flex flex-col gap-[12px] mt-[10px]">
          {node.children.map((child) => (
            <FileTreeNode key={child.path} node={child} depth={depth + 1} />
          ))}
        </div>
      )}
    </div>
  );
}

