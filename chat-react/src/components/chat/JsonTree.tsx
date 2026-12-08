import * as React from 'react';
import { ChevronRight } from 'lucide-react';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

/**
 * Collapsible, syntax-coloured JSON viewer for tool input and results.
 *
 * Why a tree rather than highlight.js over `JSON.stringify`: a flat highlighted
 * block still dumps a 200-line MCP response into the card. The reader needs to
 * fold the parts they do not care about, which only a real tree gives. Objects
 * and arrays past the first level start collapsed, so a big response opens as a
 * one-line overview the reader expands into.
 *
 * Colours mirror the highlight.js theme already used by the artifact viewer, so
 * JSON reads the same wherever it appears.
 */

const COLORS = {
  key: '#9cdcfe',
  string: '#ce9178',
  number: '#b5cea8',
  boolean: '#569cd6',
  null: '#569cd6',
  punctuation: 'var(--text-dim)',
  preview: 'var(--text-dim)',
};

/** Depth at which branches start folded. Level 0 and 1 stay open so the shape
 *  of the response is visible without a click. */
const COLLAPSE_FROM_DEPTH = 2;

/** How many entries a collapsed branch summarises before it just counts. */
const PREVIEW_KEYS = 3;

function isBranch(v: unknown): v is Record<string, unknown> | unknown[] {
  return v !== null && typeof v === 'object';
}

/** "{ id, title, status, … }" / "[ 12 items ]" for a folded branch. */
function previewOf(value: Record<string, unknown> | unknown[]): string {
  if (Array.isArray(value)) {
    return translate('chat.json.items', { count: value.length });
  }
  const keys = Object.keys(value);
  if (keys.length === 0) return translate('chat.json.empty');
  const shown = keys.slice(0, PREVIEW_KEYS).join(', ');
  return keys.length > PREVIEW_KEYS ? `${shown}, …` : shown;
}

/** Longest string shown before it folds behind a "show all" control. */
const MAX_STRING = 220;

/**
 * A long string value (a rendered stylesheet, a page of HTML) would otherwise
 * bury every other field in the object under thousands of characters, so it
 * clamps to its opening and expands on request.
 */
function LongString({ value }: { value: string }) {
  const { t } = useT();
  const [open, setOpen] = React.useState(false);
  return (
    <span style={{ color: COLORS.string }}>
      "{open ? value : value.slice(0, MAX_STRING) + '…'}"
      <button
        type="button"
        onClick={(e) => { e.stopPropagation(); setOpen((o) => !o); }}
        className="ms-1.5 bg-transparent p-0 text-[10.5px] font-semibold uppercase tracking-[0.06em]"
        style={{ color: COLORS.preview, cursor: 'pointer' }}
      >
        {open ? t('chat.json.less') : t('chat.json.showAll', { n: value.length.toLocaleString() })}
      </button>
    </span>
  );
}

function Scalar({ value }: { value: unknown }) {
  if (typeof value === 'string') {
    return value.length > MAX_STRING
      ? <LongString value={value} />
      : <span style={{ color: COLORS.string }}>"{value}"</span>;
  }
  if (typeof value === 'number') return <span style={{ color: COLORS.number }}>{String(value)}</span>;
  if (typeof value === 'boolean') return <span style={{ color: COLORS.boolean }}>{String(value)}</span>;
  if (value === null) return <span style={{ color: COLORS.null }}>null</span>;
  return <span style={{ color: COLORS.string }}>{String(value)}</span>;
}

function Node({
  label,
  value,
  depth,
  isLast,
}: {
  label?: string;
  value: unknown;
  depth: number;
  isLast: boolean;
}) {
  const { t } = useT();
  const [open, setOpen] = React.useState(depth < COLLAPSE_FROM_DEPTH);

  const keyPart = label !== undefined && (
    <>
      <span style={{ color: COLORS.key }}>"{label}"</span>
      <span style={{ color: COLORS.punctuation }}>: </span>
    </>
  );

  if (!isBranch(value)) {
    return (
      <div style={{ paddingInlineStart: depth * 12 }}>
        {keyPart}
        <Scalar value={value} />
        {!isLast && <span style={{ color: COLORS.punctuation }}>,</span>}
      </div>
    );
  }

  const entries: Array<[string | undefined, unknown]> = Array.isArray(value)
    ? value.map((v, i) => [undefined, v] as [undefined, unknown])
    : Object.entries(value);
  const openBrace = Array.isArray(value) ? '[' : '{';
  const closeBrace = Array.isArray(value) ? ']' : '}';

  return (
    <div style={{ paddingInlineStart: depth * 12 }}>
      <button
        type="button"
        onClick={(e) => { e.stopPropagation(); setOpen((o) => !o); }}
        className="inline-flex items-baseline gap-1 bg-transparent p-0 text-start"
        style={{ font: 'inherit', color: 'inherit', cursor: 'pointer' }}
        aria-expanded={open}
        aria-label={open ? t('chat.json.collapse', { label: label ?? t('chat.json.branch') }) : t('chat.json.expand', { label: label ?? t('chat.json.branch') })}
      >
        <ChevronRight
          size={11}
          className="shrink-0 transition-transform"
          style={{ color: COLORS.punctuation, transform: open ? 'rotate(90deg)' : undefined, alignSelf: 'center' }}
        />
        {keyPart}
        <span style={{ color: COLORS.punctuation }}>{openBrace}</span>
        {!open && (
          <>
            <span style={{ color: COLORS.preview }}> {previewOf(value)} </span>
            <span style={{ color: COLORS.punctuation }}>{closeBrace}{!isLast ? ',' : ''}</span>
          </>
        )}
      </button>
      {open && (
        <>
          {entries.map(([k, v], i) => (
            <Node
              key={k ?? i}
              label={k}
              value={v}
              depth={depth + 1}
              isLast={i === entries.length - 1}
            />
          ))}
          <div style={{ color: COLORS.punctuation, paddingInlineStart: depth * 12 }}>
            {closeBrace}{!isLast ? ',' : ''}
          </div>
        </>
      )}
    </div>
  );
}

export function JsonTree({ data, maxHeight = 260 }: { data: unknown; maxHeight?: number }) {
  return (
    <div
      className="overflow-auto font-mono text-[12px] leading-[19px]"
      style={{ maxHeight }}
    >
      <Node value={data} depth={0} isLast />
    </div>
  );
}
