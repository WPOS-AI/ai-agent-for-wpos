import * as React from 'react';
import { useLayout, type TabType } from '../context/LayoutContext';
import { useChat } from '../context/ChatContext';
import { useT } from '../i18n/react';

/* ── Figma tab bar icons — all 14×14 viewBox, stroke currentColor ── */

/* Characters kept visible at the end of a truncated tab label. */
const TAB_LABEL_TAIL = 6;

function HomeIcon() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
      <path d="M7.573 1.612a.437.437 0 00-.526 0L3.09 4.69c-.264.205-.397.308-.492.437a1.167 1.167 0 00-.228.379c-.043.154-.043.322-.043.657v4.22c0 .654 0 .98.127 1.23.112.22.29.398.51.51.25.127.576.127 1.23.127h1.166c.164 0 .245 0 .308-.032a.292.292 0 00.127-.127c.032-.063.032-.144.032-.308V7.933c0-.327 0-.49.064-.615a.583.583 0 01.255-.255c.125-.063.288-.063.615-.063h1.634c.326 0 .49 0 .614.063a.583.583 0 01.255.255c.064.125.064.288.064.615v3.85c0 .164 0 .245.032.308a.292.292 0 00.127.127c.063.032.144.032.308.032h1.166c.654 0 .98 0 1.23-.127a1.167 1.167 0 00.51-.51c.127-.25.127-.576.127-1.23V6.163c0-.335 0-.503-.043-.657a1.167 1.167 0 00-.228-.38c-.095-.128-.228-.231-.492-.436L7.573 1.612z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function MessageIcon() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
      <path d="M1.75 4.55c0-.98 0-1.47.19-1.845a1.75 1.75 0 01.765-.765C3.08 1.75 3.57 1.75 4.55 1.75h4.9c.98 0 1.47 0 1.845.19a1.75 1.75 0 01.765.765c.19.375.19.865.19 1.845v3.15c0 .98 0 1.47-.19 1.845a1.75 1.75 0 01-.766.765c-.374.19-.864.19-1.844.19H5.649c-.364 0-.546 0-.72.036a1.75 1.75 0 00-.445.156c-.158.08-.3.194-.585.422l-1.391 1.113c-.243.194-.364.291-.466.292a.35.35 0 01-.228-.11C1.75 12.33 1.75 12.173 1.75 11.862V4.55z" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function SettingsIcon() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
      <path d="M1.75 4.666L8.75 4.666M8.75 4.666C8.75 5.633 9.534 6.416 10.5 6.416C11.467 6.416 12.25 5.633 12.25 4.666C12.25 3.7 11.467 2.916 10.5 2.916C9.534 2.916 8.75 3.7 8.75 4.666ZM5.25 9.333L12.25 9.333M5.25 9.333C5.25 10.3 4.467 11.083 3.5 11.083C2.534 11.083 1.75 10.3 1.75 9.333C1.75 8.367 2.534 7.583 3.5 7.583C4.467 7.583 5.25 8.367 5.25 9.333Z" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function CodeIcon() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
      <path d="M9.722 9.722L12.444 7 9.722 4.278M4.278 4.278L1.556 7l2.722 2.722M8.089 2.1L5.911 11.9" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function SearchIcon() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
      <path d="M11.667 11.667l-2.256-2.256M10.63 6.481a4.148 4.148 0 11-8.296 0 4.148 4.148 0 018.296 0z" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function ConnectorsIcon() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
      <g clipPath="url(#tab-conn)">
        <path d="M5.833 11.82A5.836 5.836 0 012.18 8.167M11.82 8.167a5.836 5.836 0 01-3.653 3.653M8.167 2.18a5.836 5.836 0 013.653 3.653M2.18 5.833A5.836 5.836 0 015.833 2.18M2.1 8.167h.467c.327 0 .49 0 .615-.064a.583.583 0 00.255-.255c.063-.125.063-.288.063-.615v-.466c0-.327 0-.49-.063-.615a.583.583 0 00-.255-.255c-.125-.064-.288-.064-.615-.064H2.1c-.327 0-.49 0-.615.064a.583.583 0 00-.255.255c-.063.125-.063.288-.063.615v.466c0 .327 0 .49.063.615a.583.583 0 00.255.255c.125.064.288.064.615.064zM11.433 8.167h.467c.327 0 .49 0 .615-.064a.583.583 0 00.255-.255c.064-.125.064-.288.064-.615v-.466c0-.327 0-.49-.064-.615a.583.583 0 00-.255-.255c-.125-.064-.288-.064-.615-.064h-.467c-.326 0-.49 0-.614.064a.583.583 0 00-.256.255c-.063.125-.063.288-.063.615v.466c0 .327 0 .49.063.615a.583.583 0 00.256.255c.125.064.288.064.614.064zM6.767 3.5h.466c.327 0 .49 0 .615-.064a.583.583 0 00.255-.255c.064-.125.064-.288.064-.614V2.1c0-.327 0-.49-.064-.615a.583.583 0 00-.255-.255c-.125-.063-.288-.063-.615-.063h-.466c-.327 0-.49 0-.615.063a.583.583 0 00-.256.255c-.063.125-.063.288-.063.615v.467c0 .326 0 .49.063.614a.583.583 0 00.256.255c.125.064.288.064.615.064zM6.767 12.833h.466c.327 0 .49 0 .615-.063a.583.583 0 00.255-.255c.064-.125.064-.289.064-.615v-.467c0-.327 0-.49-.064-.615a.583.583 0 00-.255-.255c-.125-.064-.288-.064-.615-.064h-.466c-.327 0-.49 0-.615.064a.583.583 0 00-.256.255c-.063.125-.063.288-.063.615v.467c0 .326 0 .49.063.615a.583.583 0 00.256.255c.125.063.288.063.615.063z" stroke="currentColor" strokeLinecap="round" strokeLinejoin="round"/>
      </g>
      <defs>
        <clipPath id="tab-conn"><rect width="14" height="14" fill="white"/></clipPath>
      </defs>
    </svg>
  );
}

function FolderIcon() {
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none">
      <path d="M7.525 4.326l-.586-1.193c-.168-.343-.253-.515-.378-.64a1.167 1.167 0 00-.393-.247c-.166-.058-.355-.058-.732-.058H3.43c-.588 0-.882 0-1.107.117a1.167 1.167 0 00-.459.467c-.114.229-.114.528-.114 1.127v.429M1.75 4.326h7.98c.882 0 1.323 0 1.66.176.297.154.538.399.689.701.172.343.172.793.172 1.691v2.353c0 .898 0 1.348-.172 1.691a1.75 1.75 0 01-.688.701c-.338.176-.779.176-1.66.176H4.27c-.882 0-1.323 0-1.66-.176a1.75 1.75 0 01-.689-.701c-.171-.343-.171-.793-.171-1.691V4.326z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function PlusIcon() {
  return (
    <svg width="9.77" height="9.77" viewBox="0 0 9.76667 9.76667" fill="none">
      <path d="M4.88333 0.8V8.96667M0.8 4.88333H8.96667" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function StarsIcon() {
  return (
    <svg width="15" height="15" viewBox="0 0 18 18" fill="none">
      <path d="M11.25 1.5L12.134 3.798c.211.55.317.825.482 1.056.145.205.324.384.53.53.23.164.506.27 1.056.482L16.5 6.75l-2.298.884c-.55.211-.825.317-1.056.482a2.25 2.25 0 00-.53.53c-.164.231-.27.506-.482 1.056L11.25 12l-.884-2.298c-.211-.55-.317-.825-.482-1.056a2.25 2.25 0 00-.53-.53c-.23-.164-.506-.27-1.056-.482L6 6.75l2.298-.884c.55-.211.825-.317 1.056-.482a2.25 2.25 0 00.53-.53c.165-.23.27-.506.482-1.056L11.25 1.5z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round"/>
      <path d="M4.875 9.75l.588 1.177c.199.398.299.597.432.77.118.153.255.29.408.408.173.133.372.232.77.432L8.25 13.125l-1.177.588c-.398.199-.597.299-.77.432a2.25 2.25 0 00-.408.408c-.133.173-.232.372-.432.77L4.875 16.5l-.588-1.177c-.199-.398-.299-.597-.432-.77a2.25 2.25 0 00-.408-.408c-.173-.133-.372-.232-.77-.432L1.5 13.125l1.177-.588c.398-.199.597-.299.77-.432.153-.118.29-.255.408-.408.133-.173.232-.372.432-.77L4.875 9.75z" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round"/>
    </svg>
  );
}

function CloseIcon() {
  return (
    <svg width="10" height="10" viewBox="0 0 10 10" fill="none">
      <path d="M1.5 1.5l7 7M8.5 1.5l-7 7" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round"/>
    </svg>
  );
}

function SupportIcon() {
  return (
    <svg width="14" height="14" viewBox="0 0 18 18" fill="none">
      <path d="M9 16.5C13.142 16.5 16.5 13.142 16.5 9C16.5 4.858 13.142 1.5 9 1.5C4.858 1.5 1.5 4.858 1.5 9C1.5 10.242 1.796 11.417 2.323 12.458L1.5 16.5L5.542 15.677C6.583 16.204 7.758 16.5 9 16.5Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round"/>
      <path d="M6.75 7.5H11.25M6.75 10.5H9.75" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round"/>
    </svg>
  );
}

/* ── Icon map for tab types ── */
const TAB_ICONS: Record<TabType, () => React.ReactElement> = {
  home: HomeIcon,
  conversation: MessageIcon,
  settings: SettingsIcon,
  code: CodeIcon,
  search: SearchIcon,
  connectors: ConnectorsIcon,
  library: FolderIcon,
  support: SupportIcon,
};

/* ── TabBar Component ── */
export function TabBar() {
  const { t } = useT();
  const { tabs, activeTabId, setActiveTab, removeTab, addTab } = useLayout();
  const { credits, startNewChat, processingConversationId } = useChat();

  const handleNewTab = () => {
    // Switch to Home tab and start a fresh chat — avoids creating orphan
    // conversation tabs with no conversationId (Issue #1).
    setActiveTab('home');
    startNewChat();
  };

  return (
    <div
      className="flex items-stretch shrink-0"
      style={{
        height: 40,
        background: 'var(--bg-panel)',
        borderBottom: '1px solid var(--border)',
      }}
    >
      {/* Tabs — flex row, shrink when space runs out */}
      <div className="flex items-stretch min-w-0 flex-1">
        {tabs.map((tab) => {
          const isActive = tab.id === activeTabId;
          const Icon = TAB_ICONS[tab.type] ?? MessageIcon;
          const isCloseable = tab.type !== 'home';
          const isProcessing = tab.type === 'conversation' && tab.conversationId === processingConversationId;

          return (
            <TabItem
              key={tab.id}
              label={tab.label}
              icon={<Icon />}
              isActive={isActive}
              isCloseable={isCloseable}
              isProcessing={isProcessing}
              onClick={() => setActiveTab(tab.id)}
              onClose={() => removeTab(tab.id)}
            />
          );
        })}

        {/* Plus button — Figma: 14×14 icon, 14px left gap from last tab, vertically centered */}
        <button
          onClick={handleNewTab}
          className="shrink-0 flex items-center justify-center cursor-pointer"
          style={{
            width: 14,
            height: 14,
            marginInlineStart: 14,
            alignSelf: 'center',
            color: '#696969',
            background: 'transparent',
            border: 'none',
            padding: 0,
          }}
          aria-label={t('shell.tabs.newTab')}
        >
          <PlusIcon />
        </button>
      </div>

      {/* Credits — far right */}
      {credits && (
        <div
          className="shrink-0 flex items-center"
          style={{
            gap: 6,
            paddingInlineStart: 20,
            paddingInlineEnd: 20,
            color: '#696969',
          }}
        >
          <StarsIcon />
          <span
            style={{
              fontFamily: '"Reddit Sans", var(--font-content)',
              fontWeight: 500,
              fontSize: 14,
              lineHeight: 'normal',
              whiteSpace: 'nowrap',
            }}
          >
            {credits.credits}
          </span>
        </div>
      )}
    </div>
  );
}

/* ── Individual Tab Item ── */
function TabItem({
  label,
  icon,
  isActive,
  isCloseable,
  isProcessing,
  onClick,
  onClose,
}: {
  label: string;
  icon: React.ReactElement;
  isActive: boolean;
  isCloseable: boolean;
  isProcessing: boolean;
  onClick: () => void;
  onClose: () => void;
}) {
  const { t } = useT();
  const [hovered, setHovered] = React.useState(false);

  return (
    <div
      role="tab"
      tabIndex={0}
      onClick={onClick}
      onKeyDown={(e) => {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onClick(); }
      }}
      onMouseEnter={() => setHovered(true)}
      onMouseLeave={() => setHovered(false)}
      className="flex items-center min-w-0 cursor-pointer select-none"
      style={{
        height: 40,
        paddingInlineStart: 40,
        paddingInlineEnd: isCloseable ? 14 : 46,
        gap: 6,
        background: isActive ? 'var(--bg-base)' : 'var(--bg-panel)',
        borderInlineEnd: '1px solid var(--border)',
        borderBottom: isActive ? 'none' : '1px solid var(--border)',
        color: isActive ? 'var(--text-body)' : '#696969',
        transition: 'background-color 0.2s ease',
        /* Shrink tabs when space is tight — min 80px, let them flex equally */
        flexShrink: 1,
        flexGrow: 0,
        flexBasis: 'auto',
        maxWidth: 240,
      }}
      aria-selected={isActive}
    >
      {/* Icon — 14x14, never shrinks */}
      <span className="shrink-0 flex items-center justify-center relative" style={{ width: 14, height: 14 }}>
        {icon}
        {isProcessing && (
          <span
            className="absolute"
            style={{
              top: -2,
              insetInlineEnd: -2,
              width: 6,
              height: 6,
              borderRadius: '50%',
              background: '#4ade80',
              animation: 'pulse 1.5s ease-in-out infinite',
            }}
          />
        )}
      </span>

      {/* Label — truncates in the middle: the head ellipsizes while the last
          few characters stay visible, so "browser-research" and
          "browser-research-copy" don't both read "browser-res…". */}
      <span
        title={label}
        style={{
          display: 'flex',
          fontFamily: '"Reddit Sans", var(--font-content)',
          fontWeight: 500,
          fontSize: 14,
          lineHeight: 'normal',
          whiteSpace: 'nowrap',
          minWidth: 0,
        }}
      >
        {label.length > TAB_LABEL_TAIL + 8 ? (
          <>
            <span className="truncate" style={{ minWidth: 0 }}>{label.slice(0, -TAB_LABEL_TAIL)}</span>
            <span className="shrink-0">{label.slice(-TAB_LABEL_TAIL)}</span>
          </>
        ) : (
          <span className="truncate" style={{ minWidth: 0 }}>{label}</span>
        )}
      </span>

      {/* Close button — only on hover, only for closeable tabs */}
      {isCloseable && (
        <span
          className="shrink-0 flex items-center justify-center rounded-[4px]"
          onClick={(e) => {
            e.stopPropagation();
            onClose();
          }}
          style={{
            width: 18,
            height: 18,
            marginInlineStart: 8,
            color: hovered ? (isActive ? 'var(--text-muted)' : '#808080') : 'transparent',
            cursor: 'pointer',
            transition: 'color 0.15s ease',
          }}
          role="button"
          tabIndex={-1}
          aria-label={t('shell.tabs.closeTab', { label })}
        >
          <CloseIcon />
        </span>
      )}
    </div>
  );
}
