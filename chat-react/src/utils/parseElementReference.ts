/**
 * Parses the trailing `[Element Reference]` blocks that ChatInput appends to
 * user messages when elements are selected via the inspector. Returns the
 * user-visible prompt and a structured representation of every element so the
 * UI can render cards instead of the raw text dump.
 *
 * The on-wire shape (what the AI sees) is unchanged — only how we display
 * the message in the user bubble.
 *
 * Multi-select sends one block per element, and numbers the headers
 * (`[Element Reference 2 of 5]`) once there's more than one. Matching only the
 * bare `[Element Reference]` marker — as this parser used to — meant a
 * multi-select message matched nothing and the whole dump rendered as plain
 * text in the bubble.
 */

export interface ParsedElementReference {
  selector?: string;
  tag?: string;
  classes?: string[];
  text?: string;
  widget?: string;
  ancestor?: string;
  position?: string;
  size?: { width: number; height: number; x: number; y: number };
  inlineStyle?: string;
  attributes?: string;
  computed?: Record<string, string>;
  markup?: string;
  comment?: string;
  /** 1-based ordinal from the block header, when the sender numbered them. */
  index?: number;
  /** Total the header claimed, when the sender numbered the blocks. */
  total?: number;
}

/** A block header, on its own line: `[Element Reference]` or `[Element Reference 2 of 5]`. */
const HEADER_RE = /^\[Element Reference(?:\s+(\d+)\s+of\s+(\d+))?\]\s*$/i;

export function parseElementReference(content: string): {
  userText: string;
  elements: ParsedElementReference[];
} {
  const lines = content.split('\n');

  const starts: number[] = [];
  for (let i = 0; i < lines.length; i++) {
    if (HEADER_RE.test(lines[i])) starts.push(i);
  }
  if (!starts.length) return { userText: content, elements: [] };

  const elements: ParsedElementReference[] = [];
  for (let n = 0; n < starts.length; n++) {
    const end = n + 1 < starts.length ? starts[n + 1] : lines.length;
    const parsed = parseBlock(lines.slice(starts[n], end));
    if (parsed) elements.push(parsed);
  }

  // Nothing usable came out of any block — fall back to showing the raw text
  // rather than swallowing it.
  if (!elements.length) return { userText: content, elements: [] };

  return { userText: lines.slice(0, starts[0]).join('\n').trimEnd(), elements };
}

function parseBlock(lines: string[]): ParsedElementReference | null {
  const result: ParsedElementReference = {};
  const computed: Record<string, string> = {};
  let inComputed = false;

  const header = lines[0].match(HEADER_RE);
  if (header && header[1]) {
    result.index = Number(header[1]);
    result.total = Number(header[2]);
  }

  for (let i = 1; i < lines.length; i++) {
    const raw = lines[i];

    if (raw === 'computed:') {
      inComputed = true;
      continue;
    }

    if (inComputed && /^\s{2,}/.test(raw)) {
      const m = raw.match(/^\s+([^:]+):\s*(.+)$/);
      if (m) computed[m[1].trim()] = m[2].trim();
      continue;
    }
    inComputed = false;

    const m = raw.match(/^([a-z][a-z-]*):\s*(.+)$/i);
    if (!m) continue;
    const key = m[1].toLowerCase();
    const value = m[2];

    switch (key) {
      case 'selector':
        result.selector = value;
        break;
      case 'tag':
        result.tag = value;
        break;
      case 'classes':
        result.classes = value.split(/\s+/).filter(Boolean);
        break;
      case 'text': {
        // strip surrounding quotes added by the sender
        const unquoted = value.replace(/^"/, '').replace(/"$/, '');
        result.text = unquoted.replace(/\\"/g, '"');
        break;
      }
      case 'comment': {
        try {
          result.comment = JSON.parse(value);
        } catch {
          result.comment = value.replace(/^"/, '').replace(/"$/, '');
        }
        break;
      }
      case 'widget':
        result.widget = value;
        break;
      case 'ancestor':
        result.ancestor = value;
        break;
      case 'position':
        result.position = value;
        break;
      case 'size': {
        const sm = value.match(/(\d+)\s*[×x]\s*(\d+)px(?:\s+at\s+\((-?\d+),\s*(-?\d+)\))?/);
        if (sm) {
          result.size = {
            width: Number(sm[1]),
            height: Number(sm[2]),
            x: sm[3] ? Number(sm[3]) : 0,
            y: sm[4] ? Number(sm[4]) : 0,
          };
        }
        break;
      }
      case 'inline-style':
        result.inlineStyle = value;
        break;
      case 'attributes':
        result.attributes = value;
        break;
      case 'markup':
        // `markup` is always last in a block and outerHTML can carry newlines,
        // so take the rest of the block verbatim. Parsing it line-by-line let
        // markup lines like `background: red` masquerade as block fields.
        result.markup = [value, ...lines.slice(i + 1)].join('\n').trimEnd();
        i = lines.length;
        break;
    }
  }

  if (Object.keys(computed).length) result.computed = computed;

  // Treat as parsed only if at least one field landed — otherwise the caller
  // falls back to raw text.
  const hasAny =
    !!result.selector ||
    !!result.tag ||
    (result.classes?.length ?? 0) > 0 ||
    !!result.text ||
    !!result.size ||
    !!result.ancestor;

  return hasAny ? result : null;
}
