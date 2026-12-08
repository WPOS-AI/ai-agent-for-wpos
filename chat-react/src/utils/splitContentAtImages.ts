/**
 * Split sanitized HTML at image boundaries so images can become
 * React components with real event handlers, while the rest stays
 * as dangerouslySetInnerHTML.
 *
 * Also auto-converts links, code blocks, and bare URLs pointing to
 * image files into inline images, since the AI often returns image
 * URLs in various formats rather than markdown image syntax.
 *
 * An image inside a link (`[![shot](a.png)](target)`) is left in the HTML with
 * its link: splitting there would leave the <a> empty in one chunk and its
 * </a> in another, so a click never reaches the link.
 */

export type ContentSegment =
  | { type: 'html'; content: string }
  | { type: 'image'; src: string; alt: string; title?: string };

// One HTML tag. A double-quoted attribute value may contain a raw `>` (HTML
// serializers were not required to escape it), so values are matched whole.
const TAG_RE = /<(\/?)([a-zA-Z][a-zA-Z0-9-]*)(?:[^>"]|"[^"]*")*>/g;

const IMG_EXT = '(?:png|jpe?g|gif|webp|svg|bmp|avif)';

// Matches <a> tags whose href ends in an image extension.
const IMG_LINK_RE = new RegExp(
  `<a(?:[^>"]|"[^"]*")*?\\shref="([^"]*\\.${IMG_EXT}(?:\\?[^"]*)?)"(?:[^>"]|"[^"]*")*>([^<]*)<\\/a>`,
  'gi',
);

// Matches <code> tags (with optional attributes) containing a URL ending in an image extension.
const IMG_CODE_RE = new RegExp(
  `<code[^>]*>(https?://[^<]*\\.${IMG_EXT}(?:\\?[^<]*)?)</code>`,
  'gi',
);

// Matches bare URLs (not inside href/src/code) ending in an image extension.
// Preceded by start-of-line, whitespace, or >
const IMG_BARE_URL_RE = new RegExp(
  `(^|>|\\s)(https?://[^\\s<"']*\\.${IMG_EXT}(?:\\?[^\\s<"']*)?)(?=\\s|<|$)`,
  'gi',
);

/** [start, end) offsets of each <a>…</a> in the HTML (an unclosed one runs to the end). */
function anchorRanges(html: string): Array<[number, number]> {
  const ranges: Array<[number, number]> = [];
  const re = new RegExp(TAG_RE.source, 'g');
  let open = -1;
  let m: RegExpExecArray | null;
  while ((m = re.exec(html)) !== null) {
    if (m[2].toLowerCase() !== 'a') continue;
    if (!m[1] && open < 0) open = m.index;
    else if (m[1] && open >= 0) {
      ranges.push([open, m.index + m[0].length]);
      open = -1;
    }
  }
  if (open >= 0) ranges.push([open, html.length]);
  return ranges;
}

/** Apply `fn` to the HTML outside links; a link's label is left as written. */
function replaceOutsideAnchors(html: string, fn: (chunk: string) => string): string {
  let out = '';
  let last = 0;
  for (const [start, end] of anchorRanges(html)) {
    out += fn(html.slice(last, start)) + html.slice(start, end);
    last = end;
  }
  return out + fn(html.slice(last));
}

/**
 * Convert various image URL patterns into <img> tags
 * so the splitter picks them up as image segments.
 */
function convertImageUrlsToImgTags(html: string): string {
  // 1. <a href="...image.png">...</a> → <img>
  let result = html.replace(IMG_LINK_RE, (match, href, text) => {
    // Workspace artifact links stay links (their click opens the artifact viewer).
    if (/\sdata-workspace-path=/.test(match)) return match;
    // `text` is serialized text content: already entity-escaped except quotes.
    const alt = text && !text.startsWith('http') ? text.replace(/"/g, '&quot;') : '';
    return `<img src="${href}" alt="${alt}" loading="lazy" draggable="false" />`;
  });

  // Steps 2 and 3 never touch a link's label: `[https://cdn/a.png](target)`
  // stays a link to its target instead of turning into an image.
  result = replaceOutsideAnchors(result, (chunk) => chunk
    // 2. <code>https://...image.webp</code> → <img>
    .replace(IMG_CODE_RE, (_match, url) => {
      return `<img src="${url}" alt="" loading="lazy" draggable="false" />`;
    })
    // 3. Bare URLs ending in image extensions → <img>
    // Only if not already inside an attribute (src=", href=")
    .replace(IMG_BARE_URL_RE, (match, prefix, url, offset: number, whole: string) => {
      if (/(?:src|href)=["'][^"']*$/.test(whole.slice(0, offset))) return match;
      return `${prefix}<img src="${url}" alt="" loading="lazy" draggable="false" />`;
    }));

  // 4. Clean up empty tags left behind after conversions
  // e.g. <p><code class="inline-code"></code></p> → remove
  result = result.replace(/<p>\s*(?:<code[^>]*>\s*<\/code>\s*)?<\/p>/gi, '');

  return result;
}

/**
 * Read an <img> tag's attributes through the HTML parser, so entity-escaped
 * values (`&amp;`, `&quot;`…) come out as the literal text React expects. The
 * tag is parsed into an inert <template>: nothing is fetched.
 */
function parseImageTag(tag: string): ContentSegment | null {
  const tpl = document.createElement('template');
  tpl.innerHTML = tag;
  const img = tpl.content.querySelector('img');
  const src = img?.getAttribute('src');
  if (!img || src == null) return null;
  const title = img.getAttribute('title');
  return {
    type: 'image',
    src,
    alt: img.getAttribute('alt') ?? '',
    ...(title ? { title } : {}),
  };
}

export function splitContentAtImages(html: string): ContentSegment[] {
  // Pre-process: convert various image URL patterns to <img> tags
  const processed = convertImageUrlsToImgTags(html);

  // Fast path: no images → single HTML segment
  if (!processed.includes('<img')) {
    return [{ type: 'html', content: html }];
  }

  const segments: ContentSegment[] = [];
  let lastIndex = 0;
  let inAnchor = false;

  const re = new RegExp(TAG_RE.source, 'g');
  let match: RegExpExecArray | null;

  while ((match = re.exec(processed)) !== null) {
    const name = match[2].toLowerCase();
    if (name === 'a') {
      inAnchor = !match[1];
      continue;
    }
    // Only a standalone image becomes a segment; one inside a link stays in the HTML.
    if (name !== 'img' || match[1] || inAnchor) continue;
    const image = parseImageTag(match[0]);
    if (!image) continue;

    // HTML before this image
    if (match.index > lastIndex) {
      const chunk = processed.slice(lastIndex, match.index).trim();
      if (chunk) {
        segments.push({ type: 'html', content: chunk });
      }
    }

    segments.push(image);

    lastIndex = match.index + match[0].length;
  }

  // Remaining HTML after last image
  if (lastIndex < processed.length) {
    const chunk = processed.slice(lastIndex).trim();
    if (chunk) {
      segments.push({ type: 'html', content: chunk });
    }
  }

  return segments;
}
