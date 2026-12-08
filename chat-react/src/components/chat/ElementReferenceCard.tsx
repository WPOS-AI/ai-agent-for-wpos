import * as React from 'react';
import { ChevronDown, ChevronLeft, ChevronRight, MousePointerClick, Copy, Check, MessageSquare } from 'lucide-react';
import type { ParsedElementReference } from '../../utils/parseElementReference';
import { useT } from '../../i18n/react';

interface Props {
  element: ParsedElementReference;
  /** 1-based position in a multi-select stack. Omitted for a lone element. */
  ordinal?: number;
  /** Controlled open state — supplied by ElementReferenceList. */
  open?: boolean;
  onToggle?: () => void;
}

/** Shared width for the card stack, so every card lines up edge to edge. */
const STACK_WIDTH = 'min(528px, 96%)';

/**
 * The whole inspector selection for one message: one card per picked element,
 * each with its own comment and its own expand state. Multi-select used to
 * fall through the parser and dump raw text into the bubble — every element
 * now gets the same card a single pick has always had.
 */
export function ElementReferenceList({ elements }: { elements: ParsedElementReference[] }) {
  const { t } = useT();
  const [openSet, setOpenSet] = React.useState<ReadonlySet<number>>(() => new Set<number>());
  /* WHICH PICK THIS MESSAGE IS SHOWING.
   *
   * The whole selection used to stack, one card under another, with an Expand
   * all above it. Four picks is four near-identical selectors and roughly half
   * the conversation's height, before anything was expanded — and a fifth
   * message with four more pushed the reply off the screen. One at a time with
   * a counter says how many there are without spending a row on each.
   */
  const [cursor, setCursor] = React.useState(0);

  // A different message (or an edited one) reuses this component instance —
  // reset so an index left open, or a cursor left mid-run, doesn't apply to a
  // different element.
  React.useEffect(() => {
    setOpenSet(new Set<number>());
    setCursor(0);
  }, [elements]);

  if (!elements.length) return null;

  const multiple = elements.length > 1;
  const withComments = elements.filter((el) => el.comment).length;
  /* Derived rather than clamped in state: `elements` can change length under a
     re-render (an edited message reparses), and a cursor past the end for one
     frame would index undefined. */
  const at = Math.min(cursor, elements.length - 1);
  const step = (delta: number) => {
    const n = elements.length;
    /* Wraps, so getting from the last back to the first is one click rather
       than n-1 in the wrong direction. */
    setCursor(((at + delta) % n + n) % n);
  };

  const toggleOne = (i: number) => {
    setOpenSet((prev) => {
      const next = new Set(prev);
      if (next.has(i)) next.delete(i);
      else next.add(i);
      return next;
    });
  };

  return (
    <div
      className="flex flex-col gap-[6px]"
      style={{ width: STACK_WIDTH, maxWidth: '96%' }}
    >
      {multiple && (
        <div className="flex items-center gap-[7px]" style={{ padding: '0 2px' }}>
          <MousePointerClick size={12} strokeWidth={1.8} style={{ color: '#6a6a6a' }} />
          <span
            style={{
              fontFamily: 'var(--font-system)',
              fontSize: 10.5,
              fontWeight: 600,
              letterSpacing: '0.07em',
              textTransform: 'uppercase',
              color: '#7a7a7a',
            }}
          >
            {t('chat.elementRef.elements', { n: elements.length })}
            {withComments > 0 && t('chat.elementRef.commented', { n: withComments })}
          </span>
          <div className="flex-1" />

          {/* THE PAGER, where Expand all used to be. Expanding all of them
              stopped meaning anything once only one is on screen — and it was
              the control most likely to bury the reply, since it opened four
              full detail views at once. */}
          <button
            type="button"
            onClick={() => step(-1)}
            aria-label={t('chat.elementRef.previous')}
            className="flex items-center justify-center transition-colors hover:text-[var(--ref-icon-hover)] cursor-pointer"
            style={{ background: 'transparent', border: 'none', padding: 0, color: '#7a7a7a' }}
          >
            <ChevronLeft size={14} strokeWidth={2.2} />
          </button>
          {/* "1 / 4", with no brackets around it — the arrows either side
              already point, and the cards below are full of angle brackets
              already. */}
          <span
            aria-live="polite"
            style={{
              fontFamily: 'var(--font-system)',
              fontSize: 11,
              fontWeight: 500,
              color: '#7a7a7a',
              minWidth: 34,
              textAlign: 'center',
            }}
          >
            {at + 1} / {elements.length}
          </span>
          <button
            type="button"
            onClick={() => step(1)}
            aria-label={t('chat.elementRef.next')}
            className="flex items-center justify-center transition-colors hover:text-[var(--ref-icon-hover)] cursor-pointer"
            style={{ background: 'transparent', border: 'none', padding: 0, color: '#7a7a7a' }}
          >
            <ChevronRight size={14} strokeWidth={2.2} />
          </button>
        </div>
      )}

      {/* One card. `key` carries the position so switching picks remounts
          rather than morphing one element's card into another's — which would
          animate the chevron and re-use the previous element's scroll box. */}
      <ElementReferenceCard
        key={`${elements[at].selector ?? elements[at].tag ?? 'el'}-${at}`}
        element={elements[at]}
        ordinal={multiple ? elements[at].index ?? at + 1 : undefined}
        open={openSet.has(at)}
        onToggle={() => toggleOne(at)}
      />
    </div>
  );
}

/**
 * Inspector-attached element rendered as a polished card in the user's
 * message stream. Replaces the raw `[Element Reference]` text dump with
 * a header chip + expandable detail view (CSS-highlighted selector,
 * structured bounds, computed-style grid, markup snippet).
 */
export function ElementReferenceCard({ element, ordinal, open: openProp, onToggle }: Props) {
  // Uncontrolled fallback keeps the card usable on its own (a lone element
  // rendered without the list wrapper).
  const { t } = useT();
  const [openLocal, setOpenLocal] = React.useState(false);
  const controlled = openProp !== undefined;
  const open = controlled ? !!openProp : openLocal;
  const setOpen = () => {
    if (controlled) onToggle?.();
    else setOpenLocal((v) => !v);
  };

  const tagPlain = buildTagPlain(element);
  const previewText = truncate(element.text ?? '', 110);
  const computedEntries = element.computed ? Object.entries(element.computed) : [];

  return (
    <div
      className="overflow-hidden transition-colors"
      style={{
        background: 'var(--code-bg)',
        border: '1px solid var(--surface-hover)',
        borderRadius: 12,
        // Inside the list wrapper the stack owns the width and every card
        // fills it edge to edge; standalone it keeps the measurement a lone
        // card has always used.
        maxWidth: '100%',
        width: controlled ? '100%' : STACK_WIDTH,
      }}
    >
      {/* ─── Header (always visible) ─── */}
      <button
        type="button"
        onClick={setOpen}
        className="w-full flex items-center gap-[10px] text-start transition-colors cursor-pointer hover:bg-[var(--surface-menu)]"
        style={{ padding: '10px 12px' }}
        aria-expanded={open}
      >
        {ordinal !== undefined ? (
          /* In a stack the ordinal replaces the cursor glyph: five identical
             icons say nothing, "3" says which pick this is. */
          <span
            className="shrink-0 flex items-center justify-center"
            style={{
              minWidth: 17,
              height: 17,
              borderRadius: 5,
              background: '#1f1f1f',
              border: '1px solid #2a2a2a',
              fontFamily: 'var(--font-system)',
              fontSize: 10,
              fontWeight: 600,
              lineHeight: '15px',
              color: '#8a8a8a',
            }}
          >
            {ordinal}
          </span>
        ) : (
          <MousePointerClick
            size={13}
            strokeWidth={1.8}
            className="shrink-0"
            style={{ color: '#6a6a6a' }}
          />
        )}

        <span
          className="truncate min-w-0"
          style={{
            fontFamily: "'SF Mono', 'Fira Code', ui-monospace, monospace",
            fontWeight: 500,
            fontSize: 12.5,
            lineHeight: '18px',
            color: 'var(--text-body)',
          }}
        >
          {tagPlain}
        </span>

        {element.size && (
          <span
            className="shrink-0"
            style={{
              fontFamily: 'var(--font-system)',
              fontWeight: 500,
              fontSize: 10.5,
              lineHeight: '16px',
              color: '#6e6e6e',
            }}
          >
            {element.size.width}×{element.size.height}
          </span>
        )}

        <div className="flex-1" />

        <ChevronDown
          size={14}
          className="shrink-0 transition-transform"
          style={{
            color: '#5a5a5a',
            transform: open ? 'rotate(180deg)' : 'rotate(0deg)',
          }}
          strokeWidth={2}
        />
      </button>

      {/* User's own note, dropped via the preview's comment pin — shown
          unconditionally (not gated by `open`) since it's the highest-signal
          part of the reference, not a detail to dig for. */}
      {element.comment && (
        <div
          className="flex items-start gap-[8px]"
          style={{
            margin: '0 12px 10px',
            padding: '8px 10px',
            background: 'var(--ref-note-bg)',
            borderInlineStart: '2px solid var(--ref-note-accent)',
            borderRadius: '0 8px 8px 0',
          }}
        >
          <MessageSquare size={13} strokeWidth={2} className="shrink-0 mt-[1px]" style={{ color: 'var(--ref-note-accent)' }} />
          <p
            style={{
              margin: 0,
              fontFamily: 'var(--font-system)',
              fontSize: 12.5,
              lineHeight: '18px',
              color: 'var(--text-body)',
              whiteSpace: 'pre-wrap',
              wordBreak: 'break-word',
            }}
          >
            {element.comment}
          </p>
        </div>
      )}

      {/* Optional preview text under the header — only when collapsed and present */}
      {!open && previewText && (
        <p
          className="truncate"
          style={{
            margin: 0,
            paddingBlock: '0 10px', paddingInline: '35px 12px',
            fontFamily: 'var(--font-system)',
            fontSize: 12,
            lineHeight: '17px',
            color: '#6e6e6e',
          }}
        >
          {previewText}
        </p>
      )}

      {/* ─── Expanded detail view ─── */}
      {open && (
        <div
          className="flex flex-col"
          style={{
            borderTop: '1px solid var(--surface-hover)',
            background: 'var(--bg-base)',
          }}
        >
          {element.selector && (
            <Section label={t('chat.elementRef.selector')}>
              <CodeLine code={element.selector} highlighter={highlightSelector} />
            </Section>
          )}

          {element.ancestor && (
            <Section label={t('chat.elementRef.ancestor')}>
              <CodeLine code={element.ancestor} highlighter={highlightSelector} />
            </Section>
          )}

          {(element.size || element.position) && (
            <Section label={t('chat.elementRef.bounds')}>
              <div className="flex flex-wrap items-center gap-[8px]">
                {element.size && (
                  <BoundsBadge
                    label={t('chat.elementRef.size')}
                    value={`${element.size.width} × ${element.size.height}`}
                    unit="px"
                  />
                )}
                {element.size && (
                  <BoundsBadge
                    label={t('chat.elementRef.at')}
                    value={`${element.size.x}, ${element.size.y}`}
                  />
                )}
                {element.position && !element.size && (
                  <BoundsBadge label={t('chat.elementRef.pos')} value={element.position} />
                )}
                {element.position && element.size && (
                  <BoundsBadge label={t('chat.elementRef.index')} value={shortPosition(element.position)} />
                )}
              </div>
            </Section>
          )}

          {element.widget && (
            <Section label={t('chat.elementRef.widget')}>
              <PlainValue value={element.widget} />
            </Section>
          )}

          {element.attributes && (
            <Section label={t('chat.elementRef.attributes')}>
              <CodeLine code={element.attributes} highlighter={highlightAttributes} />
            </Section>
          )}

          {element.inlineStyle && (
            <Section label={t('chat.elementRef.inlineStyle')}>
              <CodeLine code={element.inlineStyle} highlighter={highlightCss} />
            </Section>
          )}

          {computedEntries.length > 0 && (
            <Section label={t('chat.elementRef.computed')} badge={String(computedEntries.length)}>
              <div
                className="overflow-hidden"
                style={{
                  background: 'var(--bg-base)',
                  border: '1px solid var(--surface-composer)',
                  borderRadius: 8,
                }}
              >
                {computedEntries.map(([k, v], i) => (
                  <div
                    key={k}
                    className="flex items-baseline gap-[10px]"
                    style={{
                      padding: '6px 10px',
                      borderTop: i === 0 ? 'none' : '1px solid var(--surface-hover)',
                      fontFamily: "'SF Mono', 'Fira Code', ui-monospace, monospace",
                      fontSize: 11.5,
                      lineHeight: '16px',
                    }}
                  >
                    <span style={{ color: 'var(--syn-variable)', minWidth: 130, flexShrink: 0 }}>
                      {k}
                    </span>
                    <span style={{ color: 'var(--syn-string)', wordBreak: 'break-all' }}>
                      {v}
                    </span>
                  </div>
                ))}
              </div>
            </Section>
          )}

          {element.markup && (
            <Section label={t('chat.elementRef.markup')}>
              <pre
                className="overflow-x-auto"
                style={{
                  margin: 0,
                  padding: '10px 12px',
                  background: 'var(--bg-base)',
                  border: '1px solid var(--surface-composer)',
                  borderRadius: 8,
                  fontFamily: "'SF Mono', 'Fira Code', ui-monospace, monospace",
                  fontSize: 11.5,
                  lineHeight: '17px',
                  color: 'var(--syn-text)',
                  whiteSpace: 'pre-wrap',
                  // `break-all` chopped words mid-letter even when the line had
                  // room; `anywhere` only breaks a token that genuinely can't fit.
                  overflowWrap: 'anywhere',
                }}
                dangerouslySetInnerHTML={{ __html: highlightHtml(element.markup) }}
              />
            </Section>
          )}
        </div>
      )}
    </div>
  );
}

/* ─── Sub-components ─── */

function Section({
  label,
  badge,
  children,
}: {
  label: string;
  badge?: string;
  children: React.ReactNode;
}) {
  return (
    <div style={{ padding: '10px 14px', borderTop: '1px solid var(--surface-menu)' }}>
      <div className="flex items-center gap-[6px]" style={{ marginBottom: 6 }}>
        <span
          style={{
            fontFamily: 'var(--font-system)',
            fontSize: 10.5,
            fontWeight: 600,
            letterSpacing: '0.08em',
            textTransform: 'uppercase',
            color: '#6a6a6a',
          }}
        >
          {label}
        </span>
        {badge && (
          <span
            style={{
              fontFamily: 'var(--font-system)',
              fontSize: 10,
              fontWeight: 600,
              color: '#5a5a5a',
              padding: '0 5px',
              borderRadius: 3,
              background: 'var(--surface-composer)',
              lineHeight: '14px',
            }}
          >
            {badge}
          </span>
        )}
      </div>
      {children}
    </div>
  );
}

function BoundsBadge({
  label,
  value,
  unit,
}: {
  label: string;
  value: string;
  unit?: string;
}) {
  return (
    <div
      className="flex items-center gap-[6px]"
      style={{
        background: 'var(--bg-base)',
        border: '1px solid var(--surface-composer)',
        borderRadius: 6,
        padding: '4px 9px',
      }}
    >
      <span
        style={{
          fontFamily: 'var(--font-system)',
          fontSize: 10,
          fontWeight: 600,
          color: '#5a5a5a',
          textTransform: 'uppercase',
          letterSpacing: '0.06em',
        }}
      >
        {label}
      </span>
      <span
        style={{
          fontFamily: "'SF Mono', 'Fira Code', ui-monospace, monospace",
          fontSize: 11.5,
          color: 'var(--syn-text)',
        }}
      >
        {value}
        {unit && <span style={{ color: '#6a6a6a', marginInlineStart: 2 }}>{unit}</span>}
      </span>
    </div>
  );
}

function PlainValue({ value }: { value: string }) {
  return (
    <span
      style={{
        fontFamily: 'var(--font-system)',
        fontSize: 12.5,
        lineHeight: '17px',
        color: 'var(--text-body)',
      }}
    >
      {value}
    </span>
  );
}

function CodeLine({
  code,
  highlighter,
}: {
  code: string;
  highlighter: (s: string) => string;
}) {
  const { t } = useT();
  const [copied, setCopied] = React.useState(false);

  const handleCopy = async (e: React.MouseEvent) => {
    e.stopPropagation();
    try {
      await navigator.clipboard.writeText(code);
      setCopied(true);
      setTimeout(() => setCopied(false), 1200);
    } catch {
      // ignore
    }
  };

  return (
    <div
      className="group relative flex items-start gap-[10px]"
      style={{
        background: 'var(--bg-base)',
        border: '1px solid var(--surface-composer)',
        borderRadius: 8,
        padding: '8px 12px',
      }}
    >
      <code
        className="flex-1 min-w-0"
        style={{
          fontFamily: "'SF Mono', 'Fira Code', ui-monospace, monospace",
          fontSize: 11.5,
          lineHeight: '17px',
          color: 'var(--syn-text)',
          wordBreak: 'break-all',
          whiteSpace: 'pre-wrap',
        }}
        dangerouslySetInnerHTML={{ __html: highlighter(code) }}
      />
      <button
        type="button"
        onClick={handleCopy}
        className="shrink-0 transition-opacity opacity-0 group-hover:opacity-100"
        style={{
          background: 'transparent',
          border: 'none',
          padding: 2,
          color: copied ? 'var(--accent-green)' : '#6a6a6a',
          cursor: 'pointer',
        }}
        aria-label={copied ? t('common.copied') : t('common.copy')}
      >
        {copied ? <Check size={12} /> : <Copy size={12} />}
      </button>
    </div>
  );
}

/* ─── Helpers ─── */

function buildTagPlain(el: ParsedElementReference): string {
  const tag = el.tag || 'div';
  const classes = (el.classes ?? []).slice(0, 4);
  const cls = classes.length ? '.' + classes.join('.') : '';
  return `<${tag}${cls}>`;
}

function highlightSelector(s: string): string {
  return colorizeSelector(s);
}

function highlightCss(s: string): string {
  return escapeHtml(s)
    .replace(
      /([a-z-]+)(\s*:\s*)([^;]+?)(?=;|$)/gi,
      '<span style="color:var(--syn-variable)">$1</span>$2<span style="color:var(--syn-string)">$3</span>',
    );
}

function highlightAttributes(s: string): string {
  return escapeHtml(s).replace(
    /([a-z][\w-]*)(=)("[^"]*"|'[^']*')/gi,
    '<span style="color:var(--syn-variable)">$1</span><span style="color:#7e7e7e">$2</span><span style="color:var(--syn-string)">$3</span>',
  );
}

/**
 * Markup colorizer — a real tokenizer, for the same reason `colorizeSelector`
 * is one. The chained-regex version it replaced ran its last pass over HTML it
 * had already injected, so every `/` and `&gt;` inside its own `</span>` tags
 * got wrapped again and the closing tags surfaced as literal text in the card.
 */
function highlightHtml(raw: string): string {
  const COLOR = {
    punct: '#7e7e7e',   // < > / =
    tag: 'var(--syn-markup-tag)',     // div, span
    attr: 'var(--syn-variable)',    // class, href
    value: 'var(--syn-string)',   // "hero"
    text: '#d4d4d4',    // text nodes
    comment: '#6a9955', // <!-- … -->
  };

  const out: string[] = [];
  const push = (text: string, color?: string) => {
    if (!text) return;
    out.push(
      color
        ? `<span style="color:${color}">${escapeHtml(text)}</span>`
        : escapeHtml(text),
    );
  };

  /** One `<…>` tag, split into name / attributes / punctuation. */
  const pushTag = (src: string) => {
    let k = 0;
    const len = src.length;
    const eat = (re: RegExp): string => {
      let s = '';
      while (k < len && re.test(src[k])) {
        s += src[k];
        k++;
      }
      return s;
    };

    // `<` or `</`
    push(src[k] === '<' ? (src[k + 1] === '/' ? '</' : '<') : '', COLOR.punct);
    k += src[k + 1] === '/' ? 2 : 1;

    push(eat(/[\w:.-]/), COLOR.tag);

    while (k < len) {
      const c = src[k];
      if (/\s/.test(c)) {
        push(eat(/\s/));
        continue;
      }
      if (c === '>' || c === '/') {
        push(c, COLOR.punct);
        k++;
        continue;
      }
      if (c === '=') {
        push('=', COLOR.punct);
        k++;
        // Quoted or bare attribute value.
        if (src[k] === '"' || src[k] === "'") {
          const q = src[k];
          let v = q;
          k++;
          while (k < len && src[k] !== q) {
            v += src[k];
            k++;
          }
          if (k < len) {
            v += q;
            k++;
          }
          push(v, COLOR.value);
        } else {
          push(eat(/[^\s>]/), COLOR.value);
        }
        continue;
      }
      const name = eat(/[^\s=>/]/);
      if (name) push(name, COLOR.attr);
      else {
        // Nothing consumed — emit the char verbatim so we can't spin here.
        push(c);
        k++;
      }
    }
  };

  let i = 0;
  const n = raw.length;
  while (i < n) {
    const lt = raw.indexOf('<', i);
    if (lt === -1) {
      push(raw.slice(i), COLOR.text);
      break;
    }
    if (lt > i) push(raw.slice(i, lt), COLOR.text);
    i = lt;

    if (raw.startsWith('<!--', i)) {
      const end = raw.indexOf('-->', i + 4);
      const stop = end === -1 ? n : end + 3;
      push(raw.slice(i, stop), COLOR.comment);
      i = stop;
      continue;
    }

    // Scan to the tag's `>`, ignoring any that sit inside an attribute value.
    // The sender truncates long markup, so an unterminated tag is expected —
    // it just runs to the end of the string.
    let j = i + 1;
    let quote: string | null = null;
    while (j < n) {
      const ch = raw[j];
      if (quote) {
        if (ch === quote) quote = null;
      } else if (ch === '"' || ch === "'") {
        quote = ch;
      } else if (ch === '>') {
        break;
      }
      j++;
    }
    pushTag(raw.slice(i, Math.min(j + 1, n)));
    i = j + 1;
  }

  return out.join('');
}

/**
 * CSS selector colorizer — proper tokenizer instead of chained regex
 * replacements (which break on nested markup). Uses the Atom One Dark
 * palette: tags red, classes orange, ids amber, pseudos cyan, combinators gray.
 */
function colorizeSelector(raw: string): string {
  const COLOR = {
    tag: 'var(--syn-keyword)',         // section, div, h1
    cls: 'var(--syn-number)',         // .foo
    id: 'var(--syn-function)',          // #foo
    pseudo: 'var(--syn-type)',      // :nth-child, :hover
    attr: 'var(--syn-number)',        // [type="x"]
    combinator: 'var(--syn-text)',  // > + ~
    number: 'var(--syn-number)',      // 1, 2n+1
    string: 'var(--syn-type)',      // "x"
    punct: 'var(--syn-text)',       // (), default
  };

  const out: string[] = [];
  const push = (text: string, color?: string) => {
    if (!text) return;
    out.push(
      color
        ? `<span style="color:${color}">${escapeHtml(text)}</span>`
        : escapeHtml(text),
    );
  };

  let i = 0;
  const n = raw.length;

  const eatWhile = (re: RegExp): string => {
    let s = '';
    while (i < n && re.test(raw[i])) {
      s += raw[i];
      i++;
    }
    return s;
  };

  while (i < n) {
    const c = raw[i];

    // Combinators
    if (c === '>' || c === '+' || c === '~') {
      push(c, COLOR.combinator);
      i++;
      continue;
    }

    // Whitespace
    if (/\s/.test(c)) {
      push(eatWhile(/\s/));
      continue;
    }

    // ID selector
    if (c === '#') {
      i++;
      const name = eatWhile(/[\w-]/);
      push('#' + name, COLOR.id);
      continue;
    }

    // Class selector
    if (c === '.') {
      i++;
      const name = eatWhile(/[\w-]/);
      push('.' + name, COLOR.cls);
      continue;
    }

    // Pseudo (single `:` or double `::`) + optional parens
    if (c === ':') {
      let prefix = ':';
      i++;
      if (raw[i] === ':') {
        prefix += ':';
        i++;
      }
      const name = eatWhile(/[\w-]/);
      push(prefix + name, COLOR.pseudo);

      if (raw[i] === '(') {
        push('(', COLOR.punct);
        i++;
        // Color numbers inside green, everything else default.
        let buf = '';
        let depth = 1;
        while (i < n && depth > 0) {
          const ch = raw[i];
          if (ch === '(') depth++;
          else if (ch === ')') {
            depth--;
            if (depth === 0) break;
          }
          buf += ch;
          i++;
        }
        // Highlight numbers and `n` keyword inside e.g. `2n+1`
        const numHighlighted = buf.replace(
          /\d+|\bn\b/g,
          (m) => `<span style="color:${COLOR.number}">${m}</span>`,
        );
        out.push(numHighlighted);
        if (raw[i] === ')') {
          push(')', COLOR.punct);
          i++;
        }
      }
      continue;
    }

    // Attribute selector [attr="value"]
    if (c === '[') {
      let s = '[';
      i++;
      while (i < n && raw[i] !== ']') {
        s += raw[i];
        i++;
      }
      if (raw[i] === ']') {
        s += ']';
        i++;
      }
      push(s, COLOR.attr);
      continue;
    }

    // Tag selector (or universal `*`)
    if (c === '*') {
      push('*', COLOR.tag);
      i++;
      continue;
    }
    if (/[a-zA-Z]/.test(c)) {
      const name = eatWhile(/[\w-]/);
      push(name, COLOR.tag);
      continue;
    }

    // Fallback — punctuation, comma, etc.
    push(c, COLOR.punct);
    i++;
  }

  return out.join('');
}

function escapeHtml(s: string): string {
  return s
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function shortPosition(p: string): string {
  // "2 of 4 div in parent" → "2/4"
  const m = p.match(/^(\d+)\s+of\s+(\d+)/i);
  return m ? `${m[1]}/${m[2]}` : p;
}

function truncate(s: string, n: number): string {
  const collapsed = s.replace(/\s+/g, ' ').trim();
  if (collapsed.length <= n) return collapsed;
  return collapsed.slice(0, n - 1).trimEnd() + '…';
}
