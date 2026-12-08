import * as React from 'react';
import { createPortal } from 'react-dom';
import { X } from 'lucide-react';
import { useT } from '../../i18n/react';
import { useMemberPermissions } from '../../hooks/useMemberPermissions';
import {
  shutterstockApi,
  type ShutterstockApiError,
  type ShutterstockImportedItem,
  type ShutterstockResult,
} from '../../services/shutterstockApi';

export const SHUTTERSTOCK_MAX_SELECT = 12;

interface Props {
  /** Search pre-filled from the agent's suggested query. */
  initialQuery: string;
  /** Licensed Media Library items. Never called with preview URLs. */
  onConfirm: (items: ShutterstockImportedItem[]) => void;
  onCancel: () => void;
  /** Opens the Connectors panel on the Shutterstock row. */
  onConnect?: () => void;
}

type ErrorKind = 'notConnected' | 'unauthorized' | 'generic' | null;

const FONT = 'var(--font-content)';

export function ShutterstockPickerModal({ initialQuery, onConfirm, onCancel, onConnect }: Props) {
  const { t } = useT();
  // Presentation only: unknown ('') counts as allowed; only an explicit '0' blocks import.
  const canImport = useMemberPermissions().canConnectConnectors !== '0';
  const [query, setQuery] = React.useState(initialQuery);
  const [results, setResults] = React.useState<ShutterstockResult[]>([]);
  const [searched, setSearched] = React.useState(false);
  const [loading, setLoading] = React.useState(false);
  const [selected, setSelected] = React.useState<string[]>([]);
  const [importing, setImporting] = React.useState(false);
  const [error, setError] = React.useState<ErrorKind>(null);
  const [errorText, setErrorText] = React.useState('');
  const [failedCount, setFailedCount] = React.useState(0);
  const [showMax, setShowMax] = React.useState(false);

  const classify = (err: unknown): ErrorKind => {
    const e = err as ShutterstockApiError;
    if (e?.status === 409 && e?.code === 'not_connected') return 'notConnected';
    if (e?.status === 401) return 'unauthorized';
    return 'generic';
  };

  const runSearch = React.useCallback(async (q: string) => {
    const term = q.trim();
    if (!term) return;
    setLoading(true);
    setError(null);
    try {
      const res = await shutterstockApi.search(term, 1);
      setResults(res.results || []);
      setSearched(true);
    } catch (err) {
      setError(classify(err));
      setErrorText((err as Error)?.message || '');
    } finally {
      setLoading(false);
    }
  }, []);

  // Search once on open with the agent's suggestion.
  React.useEffect(() => {
    if (initialQuery.trim()) void runSearch(initialQuery);
  }, [initialQuery, runSearch]);

  const toggle = (id: string) => {
    setShowMax(false);
    setSelected((cur) => {
      if (cur.includes(id)) return cur.filter((x) => x !== id);
      if (cur.length >= SHUTTERSTOCK_MAX_SELECT) { setShowMax(true); return cur; }
      return [...cur, id];
    });
  };

  const confirm = async () => {
    if (!selected.length || importing) return;
    setImporting(true);
    setError(null);
    setFailedCount(0);
    try {
      const res = await shutterstockApi.importImages(selected, query.trim());
      const items = res.items || [];
      if (!items.length) {
        setFailedCount((res.failed || []).length || selected.length);
        setError('generic');
        setErrorText((res.failed && res.failed[0]?.error) || '');
        return;
      }
      if ((res.failed || []).length) setFailedCount(res.failed.length);
      onConfirm(items);
    } catch (err) {
      setError(classify(err));
      setErrorText((err as Error)?.message || '');
    } finally {
      setImporting(false);
    }
  };

  const errorMessage =
    error === 'notConnected' ? t('shutterstock.picker.notConnected')
      : error === 'unauthorized' ? t('shutterstock.picker.reconnect')
        : error === 'generic' ? (errorText || t('shutterstock.picker.error'))
          : '';

  const modal = (
    <div
      role="dialog"
      aria-modal="true"
      aria-label={t('shutterstock.picker.title')}
      data-testid="shutterstock-picker"
      style={{ position: 'fixed', inset: 0, zIndex: 100000, background: 'rgba(0,0,0,0.55)', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 16 }}
      onClick={(e) => { if (e.target === e.currentTarget && !importing) onCancel(); }}
    >
      <div style={{ width: 'min(860px, 100%)', maxHeight: '90vh', display: 'flex', flexDirection: 'column', background: 'var(--surface-canvas, #1a1a1a)', border: '1px solid var(--border-composer)', borderRadius: 12, fontFamily: FONT, color: 'var(--text-body)' }}>
        <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', padding: '14px 16px', borderBottom: '1px solid var(--border-composer)' }}>
          <strong style={{ fontSize: 15 }}>{t('shutterstock.picker.title')}</strong>
          <button type="button" onClick={onCancel} disabled={importing} aria-label={t('shutterstock.picker.close')} style={{ background: 'transparent', border: 0, cursor: 'pointer' }}>
            <X size={18} />
          </button>
        </div>

        <form
          onSubmit={(e) => { e.preventDefault(); void runSearch(query); }}
          style={{ display: 'flex', gap: 8, padding: '12px 16px 0' }}
        >
          <input
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={t('shutterstock.picker.searchPlaceholder')}
            aria-label={t('shutterstock.picker.searchPlaceholder')}
            style={{ flex: 1, height: 36, padding: '0 12px', borderRadius: 8, border: '1px solid var(--border-composer)', background: 'var(--bg-panel)', color: 'var(--text-body)', fontFamily: FONT, fontSize: 14 }}
          />
          <button type="submit" disabled={loading || !query.trim()} style={{ height: 36, padding: '0 16px', borderRadius: 8, border: 0, cursor: 'pointer', background: 'var(--btn-primary-bg)', color: 'var(--btn-primary-text)', fontWeight: 600 }}>
            {t('shutterstock.picker.search')}
          </button>
        </form>

        <p style={{ margin: '8px 16px 0', fontSize: 12, color: 'var(--text-placeholder)' }}>
          {t('shutterstock.picker.watermarkNote')}
        </p>

        <div style={{ flex: 1, overflowY: 'auto', padding: 16, minHeight: 160 }}>
          {loading && <p>{t('shutterstock.picker.searching')}</p>}
          {!loading && searched && results.length === 0 && !error && <p>{t('shutterstock.picker.noResults')}</p>}
          {error && (
            <div role="alert" style={{ marginBottom: 12, fontSize: 13, color: '#e5484d' }}>
              {errorMessage}
              {(error === 'notConnected' || error === 'unauthorized') && onConnect && (
                <button type="button" onClick={onConnect} style={{ marginInlineStart: 12, padding: '4px 12px', borderRadius: 6, border: 0, cursor: 'pointer', background: 'var(--btn-primary-bg)', color: 'var(--btn-primary-text)', fontWeight: 600 }}>
                  {t('shutterstock.picker.connect')}
                </button>
              )}
            </div>
          )}
          {failedCount > 0 && <p role="status" style={{ fontSize: 13 }}>{t('shutterstock.picker.failedSome', { n: failedCount })}</p>}
          {showMax && <p role="status" style={{ fontSize: 13 }}>{t('shutterstock.picker.maxSelected', { n: SHUTTERSTOCK_MAX_SELECT })}</p>}
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(150px, 1fr))', gap: 10 }}>
            {results.map((r) => {
              const on = selected.includes(r.id);
              return (
                <button
                  key={r.id}
                  type="button"
                  data-testid={`ss-result-${r.id}`}
                  aria-pressed={on}
                  title={r.description}
                  onClick={() => toggle(r.id)}
                  style={{ padding: 0, border: on ? '2px solid var(--btn-primary-bg, #3b82f6)' : '2px solid transparent', borderRadius: 8, overflow: 'hidden', cursor: 'pointer', background: 'var(--bg-panel)', position: 'relative' }}
                >
                  {/* Watermarked preview: browse only, never inserted anywhere. */}
                  <img src={r.previewUrl} alt={r.description} loading="lazy" style={{ display: 'block', width: '100%', height: 110, objectFit: 'cover' }} />
                  {on && <span aria-hidden style={{ position: 'absolute', top: 6, insetInlineEnd: 6, width: 20, height: 20, borderRadius: 10, background: 'var(--btn-primary-bg, #3b82f6)', color: '#fff', fontSize: 12, lineHeight: '20px' }}>{selected.indexOf(r.id) + 1}</span>}
                </button>
              );
            })}
          </div>
        </div>

        <div style={{ display: 'flex', justifyContent: 'flex-end', alignItems: 'center', gap: 12, padding: '12px 16px', borderTop: '1px solid var(--border-composer)' }}>
          {importing && <span style={{ fontSize: 13 }}>{t('shutterstock.picker.importing')}</span>}
          <button
            type="button"
            onClick={() => { void confirm(); }}
            disabled={!canImport || !selected.length || importing}
            title={canImport ? undefined : t('shutterstock.picker.importNotAllowed')}
            style={{ padding: '6px 16px', borderRadius: 6, border: 0, fontWeight: 600, cursor: canImport && selected.length && !importing ? 'pointer' : 'not-allowed', opacity: canImport && selected.length && !importing ? 1 : 0.6, background: 'var(--btn-primary-bg)', color: 'var(--btn-primary-text)' }}
          >
            {t('shutterstock.picker.useSelected', { n: selected.length })}
          </button>
        </div>
      </div>
    </div>
  );

  return createPortal(modal, document.body);
}
