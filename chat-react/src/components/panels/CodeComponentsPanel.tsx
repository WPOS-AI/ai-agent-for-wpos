import { useState, useEffect, useRef, useCallback, useLayoutEffect } from 'react';
import { alignToInlineEnd, getDirection, portalRoot } from '../../utils/direction';
import { createPortal } from 'react-dom';
import { X, MoreHorizontal, Copy, Check } from 'lucide-react';
import { useLayout } from '../../context/LayoutContext';
import { widgetsApi, snippetsApi } from '../../services/api';
import type { Snippet } from '../../services/api';
import type { Widget } from '../../types';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

type Tab = 'widgets' | 'snippets';

/** Modal overlay that portals into the right section (#ewb-right-section).
 *  Covers tab bar + content area but NOT the left sidebar. */
function PanelOverlay({ onClick, children }: { onClick: () => void; children: React.ReactNode }) {
  const container = document.getElementById('ewb-right-section');
  if (!container) return null;
  return createPortal(
    <div
      onClick={onClick}
      style={{
        position: 'absolute',
        inset: 0,
        background: 'rgba(5,5,5,0.74)',
        zIndex: 100,
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
      }}
    >
      {children}
    </div>,
    container,
  );
}

/** Figma: 14x14 checkbox with 1px #666 border, 4px radius */
function Checkbox({ checked, onChange }: { checked: boolean; onChange: (v: boolean) => void }) {
  return (
    <div
      role="checkbox"
      aria-checked={checked}
      tabIndex={0}
      onClick={() => onChange(!checked)}
      onKeyDown={(e) => { if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); onChange(!checked); } }}
      style={{
        width: 14,
        height: 14,
        borderRadius: 4,
        border: '1px solid #666',
        background: checked ? 'var(--syn-variable)' : 'transparent',
        cursor: 'pointer',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        flexShrink: 0,
      }}
    >
      {checked && (
        <svg width="10" height="10" viewBox="0 0 10 10" fill="none">
          <path d="M2 5L4 7L8 3" stroke="var(--bg-base)" strokeWidth="1.5" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      )}
    </div>
  );
}

/** Figma: Status badge — Active (blue) or Inactive (gray) */
function StatusBadge({ active }: { active: boolean }) {
  const { t } = useT();
  return (
    <span
      style={{
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        padding: '5px 10px',
        borderRadius: 4,
        background: active ? 'var(--chip-active-bg)' : 'rgba(128,128,128,0.14)',
        fontFamily: 'var(--font-content)',
        fontSize: 14,
        fontWeight: 400,
        color: active ? 'var(--syn-variable)' : '#808080',
        whiteSpace: 'nowrap',
      }}
    >
      {active ? t('code.components.active') : t('code.components.inactive')}
    </span>
  );
}

/** Figma (1860:12694): Export modal — 310x237, centered, bg var(--bg-elevated), border 1px var(--border-input), radius 12px */
function ExportModal({ widgetIds, onClose }: { widgetIds: number[]; onClose: () => void }) {
  const { t } = useT();
  const [includeSnippets, setIncludeSnippets] = useState(true);
  const [includeThemes, setIncludeThemes] = useState(false);
  const [exporting, setExporting] = useState(false);

  const handleExport = async () => {
    setExporting(true);
    try {
      const params: { widget_ids?: number[]; all_themes?: boolean; all_snippets?: boolean } = { widget_ids: widgetIds };
      if (includeThemes) params.all_themes = true;
      if (includeSnippets) params.all_snippets = true;
      const resp = await widgetsApi.exportBundle(params);
      if (resp.success && resp.bundle) {
        const filename = `wpos-bundle-${new Date().toISOString().slice(0, 10)}.json`;
        const json = JSON.stringify(resp.bundle, null, 2);
        const blob = new Blob([json], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
        onClose();
      }
    } catch { /* ignore */ }
    setExporting(false);
  };

  return (
    <PanelOverlay onClick={onClose}>
      <div
        onClick={(e) => e.stopPropagation()}
        style={{
          width: 310,
          background: 'var(--bg-elevated)',
          border: '1px solid var(--border-input)',
          borderRadius: 12,
          padding: '30px 51px',
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
          gap: 30,
        }}
      >
        <span style={{ fontFamily: 'var(--font-content)', fontSize: 22, fontWeight: 500, color: 'var(--text-primary)' }}>
          {t('code.components.exportWidget')}
        </span>
        <div style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <label style={{ display: 'flex', gap: 8, alignItems: 'center', cursor: 'pointer' }}>
            <Checkbox checked={includeSnippets} onChange={setIncludeSnippets} />
            <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, fontWeight: 400, color: 'var(--text-body)' }}>{t('code.components.includeSnippets')}</span>
          </label>
          <label style={{ display: 'flex', gap: 8, alignItems: 'center', cursor: 'pointer' }}>
            <Checkbox checked={includeThemes} onChange={setIncludeThemes} />
            <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, fontWeight: 400, color: 'var(--text-body)' }}>{t('code.components.includeThemes')}</span>
          </label>
        </div>
        <button
          onClick={handleExport}
          disabled={exporting}
          className="code-btn"
          style={{
            width: 208,
            height: 38,
            background: 'var(--bg-panel)',
            border: '1px solid var(--border-input)',
            borderRadius: 10,
            fontFamily: 'var(--font-content)',
            fontSize: 14,
            fontWeight: 400,
            color: 'var(--text-body)',
            cursor: 'pointer',
          }}
        >
          {exporting ? t('code.components.exporting') : t('code.components.export')}
        </button>
      </div>
    </PanelOverlay>
  );
}

/** Delete confirmation modal — same visual style as ExportModal */
function DeleteConfirmModal({ count, onConfirm, onClose }: { count: number; onConfirm: () => void; onClose: () => void }) {
  const { t } = useT();
  const [deleting, setDeleting] = useState(false);

  const handleDelete = async () => {
    setDeleting(true);
    await onConfirm();
    setDeleting(false);
  };

  return (
    <PanelOverlay onClick={onClose}>
      <div
        onClick={(e) => e.stopPropagation()}
        style={{
          width: 310,
          background: 'var(--bg-elevated)',
          border: '1px solid var(--border-input)',
          borderRadius: 12,
          padding: '30px 40px',
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
          gap: 16,
        }}
      >
        <span style={{ fontFamily: 'var(--font-content)', fontSize: 22, fontWeight: 500, color: 'var(--text-primary)' }}>
          {t('code.components.deleteTitle', { count })}
        </span>
        <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, fontWeight: 400, color: 'var(--text-muted)', textAlign: 'center', lineHeight: '20px' }}>
          {t('code.components.deleteBody', { count })}
        </span>
        <div style={{ display: 'flex', gap: 12, marginTop: 8 }}>
          <button
            onClick={onClose}
            className="code-btn"
            style={{
              width: 100,
              height: 38,
              background: 'var(--bg-panel)',
              border: '1px solid var(--border-input)',
              borderRadius: 10,
              fontFamily: 'var(--font-content)',
              fontSize: 14,
              fontWeight: 400,
              color: 'var(--text-body)',
              cursor: 'pointer',
            }}
          >
            {t('common.cancel')}
          </button>
          <button
            onClick={handleDelete}
            disabled={deleting}
            className="code-btn-delete"
            style={{
              width: 100,
              height: 38,
              borderRadius: 10,
              fontFamily: 'var(--font-content)',
              fontSize: 14,
              fontWeight: 400,
              cursor: 'pointer',
            }}
          >
            {deleting ? t('code.components.deleting') : t('common.delete')}
          </button>
        </div>
      </div>
    </PanelOverlay>
  );
}

/** PHP code for the Quick Start guide */
const QUICK_START_CODE = `add_action('wpos/widgets/register', function($registry) {
    $registry->register([
        'name' => 'my_widget',
        'title' => 'My Custom Widget',
        'icon' => 'eicon-code',
        'templates' => [
            'html' => '<div class="my-widget">{{ title }}</div>',
            'css' => '.my-widget { padding: 20px; }',
            'js' => ''
        ],
        'controls' => [
            ['type' => 'section', 'name' => 'content', 'label' => 'Content', 'controls' => [
                ['type' => 'text', 'name' => 'title', 'label' => 'Title', 'default' => 'Hello']
            ]]
        ]
    ]);
});`;

/** Simple PHP syntax highlighter for the Quick Start code block */
function highlightPhp(code: string) {
  const lines = code.split('\n');
  return lines.map((line, i) => {
    // Tokenize: strings first, then keywords/variables
    const parts: { text: string; color: string }[] = [];
    let remaining = line;
    while (remaining.length > 0) {
      // Single-quoted string
      const strMatch = remaining.match(/^'([^'\\]*(?:\\.[^'\\]*)*)'/);
      if (strMatch) {
        parts.push({ text: strMatch[0], color: 'var(--syn-type)' });
        remaining = remaining.slice(strMatch[0].length);
        continue;
      }
      // Variable ($name)
      const varMatch = remaining.match(/^\$[a-zA-Z_]\w*/);
      if (varMatch) {
        parts.push({ text: varMatch[0], color: 'var(--danger-strong)' });
        remaining = remaining.slice(varMatch[0].length);
        continue;
      }
      // Arrow =>
      const arrowMatch = remaining.match(/^=>/);
      if (arrowMatch) {
        parts.push({ text: '=>', color: 'var(--syn-variable)' });
        remaining = remaining.slice(2);
        continue;
      }
      // Keywords
      const kwMatch = remaining.match(/^(function|add_action)\b/);
      if (kwMatch) {
        parts.push({ text: kwMatch[0], color: 'var(--syn-keyword)' });
        remaining = remaining.slice(kwMatch[0].length);
        continue;
      }
      // Default char
      parts.push({ text: remaining[0], color: 'var(--text-body)' });
      remaining = remaining.slice(1);
    }
    return (
      <div key={i} style={{ minHeight: '20px' }}>
        {parts.map((p, j) => (
          <span key={j} style={{ color: p.color }}>{p.text}</span>
        ))}
      </div>
    );
  });
}

/** Figma (1860:13221): About Code Snippets modal — 772x432, centered, overlay rgba(5,5,5,0.74) */
function SnippetDetailsModal({ onClose }: { onClose: () => void }) {
  const { t } = useT();
  return (
    <PanelOverlay onClick={onClose}>
      <div
        onClick={(e) => e.stopPropagation()}
        style={{
          width: 772,
          background: 'var(--bg-elevated)',
          border: '1px solid var(--border-input)',
          borderRadius: 12,
          padding: '30px 30px',
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
        }}
      >
        {/* Title */}
        <span style={{
          fontFamily: 'var(--font-content)',
          fontSize: 22,
          fontWeight: 500,
          color: 'var(--text-primary)',
          textAlign: 'center',
        }}>
          {t('code.components.aboutSnippetsTitle')}
        </span>

        {/* Subtitle */}
        <span style={{
          fontFamily: 'var(--font-content)',
          fontSize: 14,
          fontWeight: 400,
          color: 'var(--text-body)',
          textAlign: 'center',
          maxWidth: 400,
          lineHeight: '20px',
          marginTop: 10,
        }}>
          {t('code.components.aboutSnippetsBody')}
        </span>

        {/* Content box */}
        <div style={{
          width: 712,
          background: 'var(--bg-panel)',
          borderRadius: 10,
          padding: '24px 28px',
          marginTop: 24,
        }}>
          {/* Execution Types */}
          <span style={{
            fontFamily: 'var(--font-content)',
            fontSize: 14,
            fontWeight: 600,
            color: 'var(--text-body)',
            display: 'block',
          }}>
            {t('code.components.executionTypes')}
          </span>
          <ul style={{
            margin: 0,
            padding: 0,
            paddingInlineStart: 18,
            listStyle: 'disc',
            marginTop: 10,
          }}>
            <li style={{
              fontFamily: 'var(--font-content)',
              fontSize: 15,
              fontWeight: 400,
              color: '#6e6e73',
              lineHeight: '24px',
            }}>
              <strong style={{ color: '#6e6e73', fontWeight: 600 }}>{t('code.components.execGlobal')}</strong>{' '}{t('code.components.execGlobalDesc')}
            </li>
            <li style={{
              fontFamily: 'var(--font-content)',
              fontSize: 15,
              fontWeight: 400,
              color: '#6e6e73',
              lineHeight: '24px',
            }}>
              <strong style={{ color: '#6e6e73', fontWeight: 600 }}>{t('code.components.execFrontend')}</strong>{' '}{t('code.components.execFrontendDesc')}
            </li>
            <li style={{
              fontFamily: 'var(--font-content)',
              fontSize: 15,
              fontWeight: 400,
              color: '#6e6e73',
              lineHeight: '24px',
            }}>
              <strong style={{ color: '#6e6e73', fontWeight: 600 }}>{t('code.components.execAdmin')}</strong>{' '}{t('code.components.execAdminDesc')}
            </li>
          </ul>

          {/* Security */}
          <span style={{
            fontFamily: 'var(--font-content)',
            fontSize: 14,
            fontWeight: 600,
            color: 'var(--text-body)',
            display: 'block',
            marginTop: 20,
          }}>
            {t('code.components.security')}
          </span>
          <p style={{
            fontFamily: 'var(--font-content)',
            fontSize: 15,
            fontWeight: 400,
            color: '#6e6e73',
            lineHeight: '24px',
            marginTop: 10,
          }}>
            {t('code.components.securityBody')}
          </p>
        </div>
      </div>
    </PanelOverlay>
  );
}

/** Figma (1860:13014): Quick Start Guide modal — 578x497, centered */
function QuickStartModal({ onClose }: { onClose: () => void }) {
  const { t } = useT();
  const [copied, setCopied] = useState(false);

  const handleCopy = async () => {
    try {
      await navigator.clipboard.writeText(QUICK_START_CODE);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch { /* ignore */ }
  };

  return (
    <PanelOverlay onClick={onClose}>
      <div
        onClick={(e) => e.stopPropagation()}
        style={{
          width: 578,
          background: 'var(--bg-elevated)',
          border: '1px solid var(--border-input)',
          borderRadius: 12,
          padding: '30px 30px',
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
        }}
      >
        <span style={{ fontFamily: 'var(--font-content)', fontSize: 22, fontWeight: 500, color: 'var(--text-primary)', textAlign: 'center' }}>
          {t('code.components.registerProgrammatically')}
        </span>
        <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, fontWeight: 400, color: 'var(--text-body)', textAlign: 'center', marginTop: 14 }}>
          {t('code.components.addThisCode')}
        </span>
        <div
          style={{
            width: '100%',
            background: 'var(--bg-panel)',
            borderRadius: 10,
            padding: '20px 20px',
            position: 'relative',
            marginTop: 30,
          }}
        >
          <button
            onClick={handleCopy}
            className="code-btn-copy"
            style={{
              position: 'absolute',
              top: 14,
              insetInlineEnd: 14,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              cursor: 'pointer',
              color: copied ? '#22c55e' : '#808080',
              padding: 0,
              background: 'none',
              border: 'none',
            }}
            aria-label={t('code.components.copyCode')}
          >
            {copied ? <Check size={16} /> : <Copy size={16} />}
          </button>
          <pre
            style={{
              margin: 0,
              fontFamily: "'Reddit Sans', monospace",
              fontSize: 13,
              lineHeight: '20px',
              whiteSpace: 'pre',
              overflowX: 'auto',
            }}
          >
            {highlightPhp(QUICK_START_CODE)}
          </pre>
        </div>
      </div>
    </PanelOverlay>
  );
}

/** Figma (1860:12695): Import widget modal — 310x215, centered overlay */
function ImportModal({ onClose, onSuccess }: { onClose: () => void; onSuccess: () => void }) {
  const { t } = useT();
  const [importing, setImporting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const fileInputRef = useRef<HTMLInputElement>(null);

  const handleUpload = () => {
    fileInputRef.current?.click();
  };

  const handleFileChange = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;

    setImporting(true);
    setError(null);

    try {
      const text = await file.text();
      const bundle = JSON.parse(text);
      await widgetsApi.importBundle(bundle);
      onSuccess();
      onClose();
    } catch (err) {
      if (err instanceof SyntaxError) {
        setError(translate('code.components.invalidJson'));
      } else {
        setError(err instanceof Error ? err.message : translate('code.components.importFailed'));
      }
    } finally {
      setImporting(false);
      if (fileInputRef.current) fileInputRef.current.value = '';
    }
  };

  return (
    <PanelOverlay onClick={onClose}>
      <div
        onClick={(e) => e.stopPropagation()}
        style={{
          width: 310,
          background: 'var(--bg-elevated)',
          border: '1px solid var(--border-input)',
          borderRadius: 12,
          padding: '30px 20px',
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
        }}
      >
        {/* Title — 22px Medium var(--text-primary), 30px from card top */}
        <span style={{
          fontFamily: 'var(--font-content)',
          fontSize: 22,
          fontWeight: 500,
          color: 'var(--text-primary)',
          whiteSpace: 'nowrap',
        }}>
          {t('code.components.importWidget')}
        </span>

        {/* Subtitle — 14px Regular #ccc, 22px below title, width 270px, centered */}
        <span style={{
          fontFamily: 'var(--font-content)',
          fontSize: 14,
          fontWeight: 400,
          color: 'var(--text-body)',
          textAlign: 'center',
          marginTop: 22,
          width: 270,
          lineHeight: 'normal',
        }}>
          {t('code.components.selectA')}{' '}
          <span style={{ fontWeight: 600, color: 'var(--text-primary)' }}>.json</span>
          {' '}{t('code.components.bundleFileSuffix')}
        </span>

        {/* Error message */}
        {error && (
          <span style={{
            fontFamily: 'var(--font-content)',
            fontSize: 13,
            color: 'var(--danger-strong)',
            marginTop: 12,
            textAlign: 'center',
          }}>
            {error}
          </span>
        )}

        {/* Upload button — 208x38, bg var(--bg-panel), border 1px var(--border-input), radius 10px, 30px below subtitle */}
        <input
          ref={fileInputRef}
          type="file"
          accept=".json"
          onChange={handleFileChange}
          style={{ display: 'none' }}
        />
        <button
          onClick={handleUpload}
          disabled={importing}
          className="code-btn-upload"
          style={{
            width: 208,
            height: 38,
            borderRadius: 10,
            marginTop: error ? 12 : 30,
            fontFamily: 'var(--font-content)',
            fontSize: 14,
            fontWeight: 400,
            color: 'var(--text-body)',
            cursor: importing ? 'wait' : 'pointer',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            background: 'var(--bg-panel)',
            border: '1px solid var(--border-input)',
            opacity: importing ? 0.6 : 1,
          }}
        >
          {importing ? t('code.components.importing') : t('code.components.upload')}
        </button>
      </div>
    </PanelOverlay>
  );
}

/** Figma (1860:12483): Dropdown menu — 116x auto, bg var(--bg-elevated), border 1px var(--border-input), radius 12px */
/** Shared dropdown menu — renders via portal to avoid overflow clipping.
 *  Opens downward from the trigger button. */
function DropdownMenu({ items, anchorRef, onClose }: {
  items: { label: string; action: () => void; color?: string }[];
  anchorRef: React.RefObject<HTMLButtonElement | null>;
  onClose: () => void;
}) {
  const menuRef = useRef<HTMLDivElement>(null);
  const [pos, setPos] = useState<{ top: number; left: number } | null>(null);

  useLayoutEffect(() => {
    const btn = anchorRef.current;
    if (!btn) return;
    const rect = btn.getBoundingClientRect();
    // Edge-aligned with the kebab on its inline-end side (right in LTR, left in RTL).
    setPos({ top: rect.bottom + 4, left: alignToInlineEnd(rect, 116, getDirection(btn)) });
  }, [anchorRef]);

  useEffect(() => {
    const handler = (e: MouseEvent) => {
      if (menuRef.current && !menuRef.current.contains(e.target as Node) &&
          anchorRef.current && !anchorRef.current.contains(e.target as Node)) {
        onClose();
      }
    };
    document.addEventListener('mousedown', handler);
    return () => document.removeEventListener('mousedown', handler);
  }, [onClose, anchorRef]);

  // Close on scroll so menu doesn't float detached
  useEffect(() => {
    const scrollEl = anchorRef.current?.closest('.overflow-y-auto');
    if (!scrollEl) return;
    const handler = () => onClose();
    scrollEl.addEventListener('scroll', handler, { passive: true });
    return () => scrollEl.removeEventListener('scroll', handler);
  }, [onClose, anchorRef]);

  if (!pos) return null;

  return createPortal(
    <div
      ref={menuRef}
      className="code-dropdown-portal"
      style={{
        position: 'fixed',
        top: pos.top,
        left: pos.left,
        width: 116,
        borderRadius: 12,
        padding: '6px 6px',
        zIndex: 100000,
      }}
    >
      {items.map((item, i) => (
        <button
          key={item.label}
          className={`code-menu-item${item.color ? ' code-menu-delete' : ''}`}
          onClick={() => { item.action(); onClose(); }}
          style={{
            display: 'block',
            width: '100%',
            padding: '4px 6px',
            borderRadius: 6,
            fontFamily: 'var(--font-content)',
            fontSize: 14,
            fontWeight: 400,
            cursor: 'pointer',
            textAlign: 'start',
            lineHeight: '18px',
            marginBottom: i < items.length - 1 ? 4 : 0,
          }}
        >
          {item.label}
        </button>
      ))}
    </div>,
    portalRoot()
  );
}

export function CodeComponentsPanel({ onClose }: { onClose?: () => void } = {}) {
  const { t } = useT();
  const { setCodeViewOpen } = useLayout();
  const [activeTab, setActiveTab] = useState<Tab>('widgets');
  const [widgets, setWidgets] = useState<Widget[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
  const [openMenuId, setOpenMenuId] = useState<number | null>(null);
  const openMenuAnchor = useRef<HTMLButtonElement | null>(null);
  const [exportIds, setExportIds] = useState<number[] | null>(null);
  const [deleteConfirm, setDeleteConfirm] = useState(false);
  const [pendingDeleteWidget, setPendingDeleteWidget] = useState<Widget | null>(null);
  const [showQuickStart, setShowQuickStart] = useState(false);
  const [showSnippetDetails, setShowSnippetDetails] = useState(false);
  const [showImport, setShowImport] = useState(false);

  // Snippet state
  const [snippets, setSnippets] = useState<Snippet[]>([]);
  const [snippetsLoading, setSnippetsLoading] = useState(false);
  const [snippetsError, setSnippetsError] = useState<string | null>(null);
  const [snippetSelectedIds, setSnippetSelectedIds] = useState<Set<number>>(new Set());
  const [snippetOpenMenuId, setSnippetOpenMenuId] = useState<number | null>(null);
  const snippetOpenMenuAnchor = useRef<HTMLButtonElement | null>(null);
  const [pendingDeleteSnippet, setPendingDeleteSnippet] = useState<Snippet | null>(null);
  const [snippetDeleteConfirm, setSnippetDeleteConfirm] = useState(false);
  const [snippetExportIds, setSnippetExportIds] = useState<number[] | null>(null);

  // Fetch widgets on mount
  const fetchWidgets = useCallback(async () => {
    try {
      setLoading(true);
      setError(null);
      const data = await widgetsApi.list();
      setWidgets(data.widgets || []);
    } catch (err) {
      setError(err instanceof Error ? err.message : translate('code.components.loadWidgetsFailed'));
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    fetchWidgets();
  }, [fetchWidgets]);

  // Selection helpers
  const allSelected = widgets.length > 0 && selectedIds.size === widgets.length;
  const toggleSelectAll = () => {
    if (allSelected) {
      setSelectedIds(new Set());
    } else {
      setSelectedIds(new Set(widgets.map((w) => w.id)));
    }
  };
  const toggleSelect = (id: number) => {
    setSelectedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  // Actions
  const handleEdit = (w: Widget) => {
    const config = window.wposConfig ?? window.wpchatNext;
    if (config?.adminUrl) {
      window.open(`${config.adminUrl}admin.php?page=wpos-widget-edit&widget_id=${w.id}`, '_blank');
    }
  };

  const handleDuplicate = async (w: Widget) => {
    try {
      await widgetsApi.duplicate(w.id);
      fetchWidgets();
    } catch { /* ignore */ }
  };

  const handleToggle = async (w: Widget) => {
    try {
      await widgetsApi.toggle(w.id);
      fetchWidgets();
    } catch { /* ignore */ }
  };

  const handleExport = (w: Widget) => {
    setExportIds([w.id]);
  };

  const handleBulkExport = () => {
    if (selectedIds.size === 0) return;
    setExportIds(Array.from(selectedIds));
  };

  const handleDelete = (w: Widget) => {
    setPendingDeleteWidget(w);
  };

  const confirmDeleteWidget = async () => {
    if (!pendingDeleteWidget) return;
    try {
      await widgetsApi.delete(pendingDeleteWidget.id);
      setSelectedIds((prev) => { const n = new Set(prev); n.delete(pendingDeleteWidget.id); return n; });
      fetchWidgets();
    } catch { /* ignore */ }
    setPendingDeleteWidget(null);
  };

  const handleBulkDelete = async () => {
    if (selectedIds.size === 0) return;
    for (const id of selectedIds) {
      try { await widgetsApi.delete(id); } catch { /* ignore */ }
    }
    setSelectedIds(new Set());
    fetchWidgets();
  };

  const handleAddNew = () => {
    const config = window.wposConfig ?? window.wpchatNext;
    if (config?.adminUrl) {
      window.open(`${config.adminUrl}admin.php?page=wpos-widget-new`, '_blank');
    }
  };

  // --- Snippet helpers ---
  const fetchSnippets = useCallback(async () => {
    try {
      setSnippetsLoading(true);
      setSnippetsError(null);
      const data = await snippetsApi.list();
      setSnippets(data.snippets || []);
    } catch (err) {
      setSnippetsError(err instanceof Error ? err.message : translate('code.components.loadSnippetsFailed'));
    } finally {
      setSnippetsLoading(false);
    }
  }, []);

  // Fetch snippets when tab switches to snippets
  useEffect(() => {
    if (activeTab === 'snippets' && snippets.length === 0 && !snippetsLoading) {
      fetchSnippets();
    }
  }, [activeTab, snippets.length, snippetsLoading, fetchSnippets]);

  const snippetAllSelected = snippets.length > 0 && snippetSelectedIds.size === snippets.length;
  const toggleSnippetSelectAll = () => {
    if (snippetAllSelected) {
      setSnippetSelectedIds(new Set());
    } else {
      setSnippetSelectedIds(new Set(snippets.map((s) => s.id)));
    }
  };
  const toggleSnippetSelect = (id: number) => {
    setSnippetSelectedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  const handleSnippetEdit = (s: Snippet) => {
    const config = window.wposConfig ?? window.wpchatNext;
    if (config?.adminUrl) {
      window.open(`${config.adminUrl}admin.php?page=wpos-snippet-edit&snippet_id=${s.id}`, '_blank');
    }
  };

  const handleSnippetDuplicate = async (s: Snippet) => {
    try {
      await snippetsApi.duplicate(s.id);
      fetchSnippets();
    } catch { /* ignore */ }
  };

  const handleSnippetToggle = async (s: Snippet) => {
    try {
      await snippetsApi.toggle(s.id);
      fetchSnippets();
    } catch { /* ignore */ }
  };

  const handleSnippetExport = (s: Snippet) => {
    setSnippetExportIds([s.id]);
  };

  const handleSnippetBulkExport = () => {
    if (snippetSelectedIds.size === 0) return;
    setSnippetExportIds(Array.from(snippetSelectedIds));
  };

  const handleSnippetDelete = (s: Snippet) => {
    setPendingDeleteSnippet(s);
  };

  const confirmDeleteSnippet = async () => {
    if (!pendingDeleteSnippet) return;
    try {
      await snippetsApi.delete(pendingDeleteSnippet.id);
      setSnippetSelectedIds((prev) => { const n = new Set(prev); n.delete(pendingDeleteSnippet.id); return n; });
      fetchSnippets();
    } catch { /* ignore */ }
    setPendingDeleteSnippet(null);
  };

  const handleSnippetBulkDelete = async () => {
    if (snippetSelectedIds.size === 0) return;
    for (const id of snippetSelectedIds) {
      try { await snippetsApi.delete(id); } catch { /* ignore */ }
    }
    setSnippetSelectedIds(new Set());
    fetchSnippets();
  };

  const handleSnippetAddNew = () => {
    const config = window.wposConfig ?? window.wpchatNext;
    if (config?.adminUrl) {
      window.open(`${config.adminUrl}admin.php?page=wpos-snippet-new`, '_blank');
    }
  };

  return (
    <div className="h-full flex flex-col" style={{ background: 'var(--bg-base)', position: 'relative' }}>
      {/* Header — 70px, border-bottom */}
      <div
        className="flex items-center justify-between shrink-0"
        style={{
          height: 70,
          borderBottom: '1px solid var(--border)',
          padding: '0 20px',
          position: 'relative',
        }}
      >
        {/* Left spacer to keep close button right-aligned */}
        <div style={{ width: 30 }} />

        {/* Center: tab switcher */}
        <div
          style={{
            position: 'absolute',
            left: '50%',
            top: '50%',
            transform: 'translate(-50%, -50%)',
          }}
        >
          <div
            className="flex items-center"
            style={{
              width: 310,
              height: 43,
              background: 'var(--bg-panel)',
              borderRadius: 10,
              padding: 3,
            }}
          >
            {(['widgets', 'snippets'] as const).map((tab) => (
              <button
                key={tab}
                onClick={() => setActiveTab(tab)}
                className={`cursor-pointer ${activeTab === tab ? 'code-tab-active' : 'code-tab-inactive'}`}
                style={{
                  width: 150,
                  height: 37,
                  borderRadius: 7,
                  background: activeTab === tab ? 'var(--surface-composer)' : 'transparent',
                  border: 'none',
                  padding: 0,
                  margin: '0 auto',
                  fontFamily: 'var(--font-content)',
                  fontSize: 15,
                  fontWeight: 400,
                  color: activeTab === tab ? 'var(--text-body)' : '#808080',
                  cursor: 'pointer',
                  transition: 'background 0.15s, color 0.15s',
                }}
              >
                {t(`code.components.tab.${tab}`)}
              </button>
            ))}
          </div>
        </div>

        {/* Close — top right, mirrors the 30px left spacer */}
        {onClose && (
          <button
            onClick={onClose}
            aria-label={t('common.close')}
            title={t('code.components.backToChat')}
            className="cursor-pointer"
            style={{
              width: 30,
              height: 30,
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              background: 'transparent',
              border: 'none',
              padding: 0,
              color: '#808080',
              borderRadius: 6,
            }}
            onMouseEnter={(e) => (e.currentTarget.style.color = 'var(--text-body)')}
            onMouseLeave={(e) => (e.currentTarget.style.color = '#808080')}
          >
            <X size={18} />
          </button>
        )}

      </div>

      {/* Content area */}
      <div className="flex-1 overflow-y-auto" style={{ padding: '0 clamp(20px, 5vw, 100px)', paddingBottom: 100 }}>
        {activeTab === 'widgets' && (
          <>
            {/* Action buttons row — Figma: 70px below header, gap 16px */}
            <div className="flex items-center" style={{ gap: 16, paddingTop: 70 }}>
              <button
                onClick={handleAddNew}
                className="cursor-pointer code-btn"
                style={{
                  width: 100,
                  height: 37,
                  borderRadius: 7,
                  fontFamily: 'var(--font-content)',
                  fontSize: 15,
                  fontWeight: 500,
                  color: 'var(--text-body)',
                  cursor: 'pointer',
                }}
              >
                {t('code.components.addNew')}
              </button>
              <button
                onClick={() => setShowImport(true)}
                className="cursor-pointer code-btn"
                style={{
                  width: 86,
                  height: 37,
                  borderRadius: 7,
                  fontFamily: 'var(--font-content)',
                  fontSize: 15,
                  fontWeight: 500,
                  color: 'var(--text-body)',
                  cursor: 'pointer',
                }}
              >
                {t('code.components.import')}
              </button>
              {selectedIds.size > 0 && (
                <>
                  <button
                    onClick={handleBulkExport}
                    className="cursor-pointer code-btn"
                    style={{
                      height: 37,
                      borderRadius: 7,
                      fontFamily: 'var(--font-content)',
                      fontSize: 15,
                      fontWeight: 500,
                      color: 'var(--text-body)',
                      cursor: 'pointer',
                      padding: '0 16px',
                    }}
                  >
                    {allSelected ? t('code.components.exportAll') : t('code.components.export')}
                  </button>
                  <button
                    onClick={() => setDeleteConfirm(true)}
                    className="cursor-pointer code-btn-delete"
                    style={{
                      height: 37,
                      borderRadius: 7,
                      fontFamily: 'var(--font-content)',
                      fontSize: 15,
                      fontWeight: 500,
                      color: 'var(--danger-strong)',
                      cursor: 'pointer',
                      padding: '0 16px',
                    }}
                  >
                    {allSelected ? t('code.components.deleteAll') : t('common.delete')}
                  </button>
                </>
              )}
            </div>

            {/* Widgets table — Figma: 16px below buttons */}
            <div
              style={{
                marginTop: 16,
                background: 'var(--bg-panel)',
                borderRadius: 10,
              }}
            >
              {/* Table header — 48px, bg var(--surface-composer) */}
              <div
                className="flex items-center"
                style={{
                  height: 48,
                  background: 'var(--surface-composer)',
                  borderRadius: '10px 10px 0 0',
                  paddingBlock: '0 0', paddingInline: '20px 40px',
                }}
              >
                <div style={{ width: 34, flexShrink: 0 }}>
                  <Checkbox checked={allSelected} onChange={toggleSelectAll} />
                </div>
                {/* Column headers — flex layout with Figma proportions */}
                <div className="flex items-center flex-1" style={{ minWidth: 0 }}>
                  <span style={{ flex: '1 1 0', minWidth: 80, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colTitle')}
                  </span>
                  <span style={{ flex: '1 1 0', minWidth: 80, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colName')}
                  </span>
                  <span style={{ flex: '1 1 0', minWidth: 80, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colStatus')}
                  </span>
                  <span style={{ width: 45, flexShrink: 0, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colAction')}
                  </span>
                </div>
              </div>

              {/* Loading state */}
              {loading && (
                <div style={{ padding: '40px 20px', textAlign: 'center' }}>
                  <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, color: '#808080' }}>
                    {t('code.components.loadingWidgets')}
                  </span>
                </div>
              )}

              {/* Error state */}
              {error && !loading && (
                <div style={{ padding: '40px 20px', textAlign: 'center' }}>
                  <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, color: 'var(--danger-strong)' }}>
                    {error}
                  </span>
                </div>
              )}

              {/* Empty state */}
              {!loading && !error && widgets.length === 0 && (
                <div style={{ padding: '40px 20px', textAlign: 'center' }}>
                  <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, color: '#808080' }}>
                    {t('code.components.noWidgets')}
                  </span>
                </div>
              )}

              {/* Table rows — 58px each, 1px divider */}
              {!loading && !error && widgets.map((widget) => (
                <div
                  key={widget.id}
                  className="flex items-center"
                  style={{
                    height: 58,
                    paddingBlock: '0 0', paddingInline: '20px 40px',
                    borderTop: '1px solid var(--border)',
                  }}
                >
                  <div style={{ width: 34, flexShrink: 0 }}>
                    <Checkbox
                      checked={selectedIds.has(widget.id)}
                      onChange={() => toggleSelect(widget.id)}
                    />
                  </div>
                  <div className="flex items-center flex-1" style={{ minWidth: 0 }}>
                    <span
                      className="truncate"
                      role="button"
                      tabIndex={0}
                      onClick={() => handleEdit(widget)}
                      onKeyDown={(e) => { if (e.key === 'Enter') handleEdit(widget); }}
                      style={{
                        flex: '1 1 0',
                        minWidth: 80,
                        fontFamily: 'var(--font-content)',
                        fontSize: 14,
                        fontWeight: 400,
                        color: 'var(--text-body)',
                        cursor: 'pointer',
                      }}
                    >
                      {widget.title}
                    </span>
                    <span
                      className="truncate"
                      style={{
                        flex: '1 1 0',
                        minWidth: 80,
                        fontFamily: 'var(--font-content)',
                        fontSize: 14,
                        fontWeight: 400,
                        color: '#808080',
                      }}
                    >
                      {widget.name}
                    </span>
                    <span style={{ flex: '1 1 0', minWidth: 80 }}>
                      <StatusBadge active={widget.is_active} />
                    </span>
                    <span
                      style={{
                        width: 45,
                        flexShrink: 0,
                        display: 'flex',
                        justifyContent: 'flex-start',
                        position: 'relative',
                      }}
                    >
                      <button
                        ref={openMenuId === widget.id ? openMenuAnchor : undefined}
                        onClick={(e) => {
                          if (openMenuId === widget.id) { setOpenMenuId(null); }
                          else { openMenuAnchor.current = e.currentTarget; setOpenMenuId(widget.id); }
                        }}
                        className="cursor-pointer"
                        aria-label={t('code.components.widgetActions')}
                        style={{
                          width: 20,
                          height: 20,
                          border: 'none',
                          background: 'transparent',
                          color: 'var(--text-muted)',
                          cursor: 'pointer',
                          padding: 0,
                          display: 'flex',
                          alignItems: 'center',
                          justifyContent: 'center',
                        }}
                      >
                        <MoreHorizontal size={20} />
                      </button>
                      {openMenuId === widget.id && (
                        <DropdownMenu
                          anchorRef={openMenuAnchor}
                          onClose={() => setOpenMenuId(null)}
                          items={[
                            { label: t('common.edit'), action: () => handleEdit(widget) },
                            { label: t('code.components.duplicate'), action: () => handleDuplicate(widget) },
                            { label: widget.is_active ? t('code.components.deactivate') : t('code.components.activate'), action: () => handleToggle(widget) },
                            { label: t('code.components.export'), action: () => handleExport(widget) },
                            { label: t('common.delete'), action: () => handleDelete(widget), color: 'var(--danger-strong)' },
                          ]}
                        />
                      )}
                    </span>
                  </div>
                </div>
              ))}
            </div>

            {/* Quick Start banner — Figma: 30px below table, 83px tall */}
            <div
              className="flex items-center justify-between"
              style={{
                marginTop: 30,
                height: 83,
                background: 'var(--bg-panel)',
                borderRadius: 10,
                padding: '0 30px',
              }}
            >
              <span style={{ fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 500 }}>
                <span style={{ color: 'var(--text-body)' }}>{t('code.components.quickStartLabel')}</span>
                <span style={{ color: '#808080' }}>{t('code.components.registerProgrammatically')}</span>
              </span>
              <button
                onClick={() => setShowQuickStart(true)}
                className="code-btn-details cursor-pointer"
                style={{
                  width: 115,
                  height: 37,
                  borderRadius: 7,
                  background: 'var(--surface-hover)',
                  border: 'none',
                  fontFamily: 'var(--font-content)',
                  fontSize: 15,
                  fontWeight: 500,
                  color: 'var(--text-body)',
                  cursor: 'pointer',
                }}
              >
                {t('code.components.seeDetails')}
              </button>
            </div>
          </>
        )}

        {activeTab === 'snippets' && (
          <>
            {/* Action buttons row — Add new + Import always; Export + Delete only when selected */}
            <div className="flex items-center" style={{ gap: 16, paddingTop: 70 }}>
              <button
                onClick={handleSnippetAddNew}
                className="cursor-pointer code-btn"
                style={{
                  width: 100,
                  height: 37,
                  borderRadius: 7,
                  fontFamily: 'var(--font-content)',
                  fontSize: 15,
                  fontWeight: 500,
                  color: 'var(--text-body)',
                  cursor: 'pointer',
                }}
              >
                {t('code.components.addNew')}
              </button>
              <button
                onClick={() => setShowImport(true)}
                className="cursor-pointer code-btn"
                style={{
                  width: 86,
                  height: 37,
                  borderRadius: 7,
                  fontFamily: 'var(--font-content)',
                  fontSize: 15,
                  fontWeight: 500,
                  color: 'var(--text-body)',
                  cursor: 'pointer',
                }}
              >
                {t('code.components.import')}
              </button>
              {snippetSelectedIds.size > 0 && (
                <>
                  <button
                    onClick={handleSnippetBulkExport}
                    className="cursor-pointer code-btn"
                    style={{
                      height: 37,
                      borderRadius: 7,
                      fontFamily: 'var(--font-content)',
                      fontSize: 15,
                      fontWeight: 500,
                      color: 'var(--text-body)',
                      cursor: 'pointer',
                      padding: '0 16px',
                    }}
                  >
                    {snippetAllSelected ? t('code.components.exportAll') : t('code.components.export')}
                  </button>
                  <button
                    onClick={() => setSnippetDeleteConfirm(true)}
                    className="cursor-pointer code-btn-delete"
                    style={{
                      height: 37,
                      borderRadius: 7,
                      fontFamily: 'var(--font-content)',
                      fontSize: 15,
                      fontWeight: 500,
                      color: 'var(--danger-strong)',
                      cursor: 'pointer',
                      padding: '0 16px',
                    }}
                  >
                    {snippetAllSelected ? t('code.components.deleteAll') : t('common.delete')}
                  </button>
                </>
              )}
            </div>

            {/* Snippets table — Figma: 16px below buttons, 5 columns */}
            <div
              style={{
                marginTop: 16,
                background: 'var(--bg-panel)',
                borderRadius: 10,
              }}
            >
              {/* Table header — 48px, bg var(--surface-composer) */}
              <div
                className="flex items-center"
                style={{
                  height: 48,
                  background: 'var(--surface-composer)',
                  borderRadius: '10px 10px 0 0',
                  paddingBlock: '0 0', paddingInline: '20px 40px',
                }}
              >
                <div style={{ width: 34, flexShrink: 0 }}>
                  <Checkbox checked={snippetAllSelected} onChange={toggleSnippetSelectAll} />
                </div>
                {/* 5 columns: Title, Language, Status, Errors, Action — Figma: equal widths */}
                <div className="flex items-center flex-1" style={{ minWidth: 0, gap: 8 }}>
                  <span style={{ flex: '1 1 0', minWidth: 80, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colTitle')}
                  </span>
                  <span style={{ flex: '1 1 0', minWidth: 60, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colLanguage')}
                  </span>
                  <span style={{ flex: '1 1 0', minWidth: 60, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colStatus')}
                  </span>
                  <span style={{ flex: '1 1 0', minWidth: 60, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colErrors')}
                  </span>
                  <span style={{ width: 45, flexShrink: 0, fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 600, color: 'var(--text-body)' }}>
                    {t('code.components.colAction')}
                  </span>
                </div>
              </div>

              {/* Loading state */}
              {snippetsLoading && (
                <div style={{ padding: '40px 20px', textAlign: 'center' }}>
                  <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, color: '#808080' }}>
                    {t('code.components.loadingSnippets')}
                  </span>
                </div>
              )}

              {/* Error state */}
              {snippetsError && !snippetsLoading && (
                <div style={{ padding: '40px 20px', textAlign: 'center' }}>
                  <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, color: 'var(--danger-strong)' }}>
                    {snippetsError}
                  </span>
                </div>
              )}

              {/* Empty state */}
              {!snippetsLoading && !snippetsError && snippets.length === 0 && (
                <div style={{ padding: '40px 20px', textAlign: 'center' }}>
                  <span style={{ fontFamily: 'var(--font-content)', fontSize: 14, color: '#808080' }}>
                    {t('code.components.noSnippets')}
                  </span>
                </div>
              )}

              {/* Table rows — 58px each, 1px divider */}
              {!snippetsLoading && !snippetsError && snippets.map((snippet) => (
                <div
                  key={snippet.id}
                  className="flex items-center"
                  style={{
                    height: 58,
                    paddingBlock: '0 0', paddingInline: '20px 40px',
                    borderTop: '1px solid var(--border)',
                  }}
                >
                  <div style={{ width: 34, flexShrink: 0 }}>
                    <Checkbox
                      checked={snippetSelectedIds.has(snippet.id)}
                      onChange={() => toggleSnippetSelect(snippet.id)}
                    />
                  </div>
                  <div className="flex items-center flex-1" style={{ minWidth: 0, gap: 8 }}>
                    {/* Title */}
                    <span
                      className="truncate"
                      role="button"
                      tabIndex={0}
                      onClick={() => handleSnippetEdit(snippet)}
                      onKeyDown={(e) => { if (e.key === 'Enter') handleSnippetEdit(snippet); }}
                      style={{
                        flex: '1 1 0',
                        minWidth: 80,
                        fontFamily: 'var(--font-content)',
                        fontSize: 14,
                        fontWeight: 400,
                        color: 'var(--text-body)',
                        cursor: 'pointer',
                      }}
                    >
                      {snippet.title}
                    </span>
                    {/* Language */}
                    <span
                      style={{
                        flex: '1 1 0',
                        minWidth: 60,
                        fontFamily: 'var(--font-content)',
                        fontSize: 14,
                        fontWeight: 400,
                        color: '#808080',
                        textTransform: 'uppercase',
                      }}
                    >
                      {snippet.language}
                    </span>
                    {/* Status */}
                    <span style={{ flex: '1 1 0', minWidth: 60 }}>
                      <StatusBadge active={snippet.is_active} />
                    </span>
                    {/* Errors */}
                    <span
                      style={{
                        flex: '1 1 0',
                        minWidth: 60,
                        fontFamily: 'var(--font-content)',
                        fontSize: 14,
                        fontWeight: 400,
                        color: snippet.error_count > 0 ? 'var(--danger-strong)' : '#808080',
                      }}
                    >
                      {snippet.error_count > 0 ? snippet.error_count : t('code.components.none')}
                    </span>
                    {/* Action dots */}
                    <span
                      style={{
                        width: 45,
                        flexShrink: 0,
                        display: 'flex',
                        justifyContent: 'flex-start',
                        position: 'relative',
                      }}
                    >
                      <button
                        ref={snippetOpenMenuId === snippet.id ? snippetOpenMenuAnchor : undefined}
                        onClick={(e) => {
                          if (snippetOpenMenuId === snippet.id) { setSnippetOpenMenuId(null); }
                          else { snippetOpenMenuAnchor.current = e.currentTarget; setSnippetOpenMenuId(snippet.id); }
                        }}
                        className="cursor-pointer"
                        aria-label={t('code.components.snippetActions')}
                        style={{
                          width: 20,
                          height: 20,
                          border: 'none',
                          background: 'transparent',
                          color: 'var(--text-muted)',
                          cursor: 'pointer',
                          padding: 0,
                          display: 'flex',
                          alignItems: 'center',
                          justifyContent: 'center',
                        }}
                      >
                        <MoreHorizontal size={20} />
                      </button>
                      {snippetOpenMenuId === snippet.id && (
                        <DropdownMenu
                          anchorRef={snippetOpenMenuAnchor}
                          onClose={() => setSnippetOpenMenuId(null)}
                          items={[
                            { label: t('common.edit'), action: () => handleSnippetEdit(snippet) },
                            { label: t('code.components.duplicate'), action: () => handleSnippetDuplicate(snippet) },
                            { label: snippet.is_active ? t('code.components.deactivate') : t('code.components.activate'), action: () => handleSnippetToggle(snippet) },
                            { label: t('code.components.export'), action: () => handleSnippetExport(snippet) },
                            { label: t('common.delete'), action: () => handleSnippetDelete(snippet), color: 'var(--danger-strong)' },
                          ]}
                        />
                      )}
                    </span>
                  </div>
                </div>
              ))}
            </div>

            {/* About Code Snippets banner — Figma: 30px below table, 83px tall */}
            <div
              className="flex items-center justify-between"
              style={{
                marginTop: 30,
                height: 83,
                background: 'var(--bg-panel)',
                borderRadius: 10,
                padding: '0 30px',
              }}
            >
              <span style={{ fontFamily: 'var(--font-content)', fontSize: 15, fontWeight: 500 }}>
                <span style={{ color: 'var(--text-body)' }}>{t('code.components.aboutSnippetsLabel')}</span>
                <span style={{ color: '#808080' }}>{t('code.components.aboutSnippetsBody')}</span>
              </span>
              <button
                onClick={() => setShowSnippetDetails(true)}
                className="code-btn-details cursor-pointer"
                style={{
                  width: 115,
                  height: 37,
                  borderRadius: 7,
                  background: 'var(--surface-hover)',
                  border: 'none',
                  fontFamily: 'var(--font-content)',
                  fontSize: 15,
                  fontWeight: 500,
                  color: 'var(--text-body)',
                  cursor: 'pointer',
                  flexShrink: 0,
                }}
              >
                {t('code.components.seeDetails')}
              </button>
            </div>
          </>
        )}
      </div>

      {exportIds && (
        <ExportModal widgetIds={exportIds} onClose={() => setExportIds(null)} />
      )}
      {deleteConfirm && (
        <DeleteConfirmModal
          count={selectedIds.size}
          onConfirm={async () => { await handleBulkDelete(); setDeleteConfirm(false); }}
          onClose={() => setDeleteConfirm(false)}
        />
      )}
      {pendingDeleteWidget && (
        <DeleteConfirmModal
          count={1}
          onConfirm={confirmDeleteWidget}
          onClose={() => setPendingDeleteWidget(null)}
        />
      )}
      {showQuickStart && (
        <QuickStartModal onClose={() => setShowQuickStart(false)} />
      )}
      {showImport && (
        <ImportModal onClose={() => setShowImport(false)} onSuccess={activeTab === 'snippets' ? fetchSnippets : fetchWidgets} />
      )}
      {/* Snippet modals */}
      {pendingDeleteSnippet && (
        <DeleteConfirmModal
          count={1}
          onConfirm={confirmDeleteSnippet}
          onClose={() => setPendingDeleteSnippet(null)}
        />
      )}
      {snippetDeleteConfirm && (
        <DeleteConfirmModal
          count={snippetSelectedIds.size}
          onConfirm={async () => { await handleSnippetBulkDelete(); setSnippetDeleteConfirm(false); }}
          onClose={() => setSnippetDeleteConfirm(false)}
        />
      )}
      {snippetExportIds && (
        <ExportModal widgetIds={snippetExportIds} onClose={() => setSnippetExportIds(null)} />
      )}
      {showSnippetDetails && (
        <SnippetDetailsModal onClose={() => setShowSnippetDetails(false)} />
      )}
    </div>
  );
}
