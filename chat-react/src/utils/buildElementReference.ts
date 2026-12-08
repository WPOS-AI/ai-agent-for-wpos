import type { ElementInfo } from '../types';

/**
 * The `[Element Reference]` block appended to a prompt when the user has an
 * element selected in the preview inspector. ONE builder shared by the main
 * composer (chip flow) and the on-element ask popover, so both paths hand the
 * agent exactly the same context. The on-wire shape is what
 * parseElementReference() reads back for the user bubble card.
 */
export function buildElementReferenceBlock(el: ElementInfo): string {
  const lines: string[] = ['[Element Reference]'];
  lines.push(`selector: ${el.cssSelector}`);
  if (el.pageUrl) lines.push(`page: ${el.pageUrl}`);
  lines.push(`tag: ${el.tagName}${el.id ? `#${el.id}` : ''}`);
  // The note the user left on this pick (comment pin / "Add" in the ask
  // card). Without it, sending from the card on a later pick dropped every
  // earlier pick's note and only the last typed sentence reached the agent.
  if (el.comment) lines.push(`comment: ${JSON.stringify(el.comment)}`);
  if (el.classes.length) lines.push(`classes: ${el.classes.join(' ')}`);
  if (el.textContent) lines.push(`text: "${el.textContent.replace(/"/g, '\\"').substring(0, 200)}"`);
  if (el.widgetContext) {
    const w = el.widgetContext;
    lines.push(`widget: ${w.widgetName || 'unknown'}${w.widgetId ? ` (id=${w.widgetId})` : ''}`);
  }
  if (el.ancestorContext) {
    const a = el.ancestorContext;
    const ancStr = `${a.tagName}${a.id ? `#${a.id}` : ''}${a.classes.length ? '.' + a.classes.join('.') : ''}`;
    lines.push(`ancestor: ${ancStr}`);
  }
  if (el.nthInParent) lines.push(`position: ${el.nthInParent.index} of ${el.nthInParent.total} ${el.tagName} in parent`);
  if (el.boundingRect) {
    const r = el.boundingRect;
    lines.push(`size: ${r.width}×${r.height}px at (${r.x}, ${r.y})`);
  }
  if (el.inlineStyle) lines.push(`inline-style: ${el.inlineStyle}`);
  if (el.attributes && Object.keys(el.attributes).length) {
    const attrStr = Object.entries(el.attributes)
      .map(([k, v]) => `${k}="${v}"`)
      .join(' ');
    lines.push(`attributes: ${attrStr}`);
  }
  const computedEntries = Object.entries(el.computedStyles);
  if (computedEntries.length) {
    lines.push('computed:');
    for (const [k, v] of computedEntries) lines.push(`  ${k}: ${v}`);
  }
  if (el.outerHTML) {
    const html = el.outerHTML.length > 600 ? el.outerHTML.substring(0, 600) + '…' : el.outerHTML;
    lines.push(`markup: ${html}`);
  }
  return lines.join('\n');
}

/** The short identity shown on the inspector tag and the composer chip:
 *  `tag.class.class.class` (up to three classes), straight from the element. */
export function elementShortLabel(el: ElementInfo): string {
  return `${el.tagName.toLowerCase()}${el.classes.slice(0, 3).map((c) => `.${c}`).join('')}`;
}
