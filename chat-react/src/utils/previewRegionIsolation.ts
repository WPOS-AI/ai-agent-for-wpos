/**
 * Preview region isolation — render a single template part (header/footer/…)
 * or reusable block inside a full-page iframe by hiding everything else.
 *
 * This is the same technique the PreviewUrlDropdown right-pane hover preview
 * uses (PreviewUrlDropdown.tsx `apply()`); extracted here so the main
 * PagePreviewPanel can render Components the SAME way Pages render — both load
 * a real frontend iframe; Components additionally collapse the page down to the
 * selected region. Same-origin only — silently no-ops cross-origin.
 *
 * Flow for a component selection:
 *   1. Navigate the preview iframe to the site home URL (components have no
 *      public URL of their own).
 *   2. On load, call applyRegionIsolation() with a descriptor:
 *        - { kind: 'tpl', area, templateSlug } → locate the existing
 *          <header>/<footer> or .wp-block-template-part[data-slug] on the page.
 *        - { kind: 'block', html } → inject the block's rendered HTML into a
 *          host div appended to <body> (so it inherits the theme's CSS).
 *      Then hide every sibling not on the target's ancestor chain.
 *   3. Selecting a Page again uses { kind: 'page' }, which just restores the
 *      page and removes any injected block host.
 */

export type RegionDescriptor =
  | { kind: 'page' }
  | { kind: 'tpl'; area?: string; templateSlug?: string }
  | { kind: 'block'; html?: string };

/** Derive a region id (`tpl:…` / `block:…` / page URL) into a descriptor.
 *  Template-part ids look like `tpl:<theme>//<slug>` — the slug is the part
 *  after `//`; header/footer slugs also set `area` for the fast <header>/
 *  <footer> locator. Reusable-block ids look like `block:<numericId>`; the
 *  caller fetches the HTML and passes it in. Anything else is a page. */
export function isComponentId(id: string): boolean {
  return id.startsWith('tpl:') || id.startsWith('block:');
}

export function tplDescriptorFromId(id: string): { kind: 'tpl'; area?: string; templateSlug?: string } {
  const wpId = id.slice('tpl:'.length); // e.g. "twentytwentyfive//footer"
  const slug = (wpId.includes('//') ? wpId.split('//').pop() : wpId) || undefined;
  let area: string | undefined;
  if (slug) {
    if (/header/i.test(slug)) area = 'header';
    else if (/footer/i.test(slug)) area = 'footer';
  }
  return { kind: 'tpl', area, templateSlug: slug };
}

export function blockIdFromId(id: string): string {
  return id.slice('block:'.length);
}

/**
 * Apply (or clear) region isolation on a preview iframe.
 *
 * @param iframe     The preview iframe element (may be null — no-ops).
 * @param descriptor What to isolate ('page' restores the full page).
 * @param surroundBg Background painted around the isolated region (matches the
 *                   host panel so the surround reads as part of it).
 */
export function applyRegionIsolation(
  iframe: HTMLIFrameElement | null | undefined,
  descriptor: RegionDescriptor,
  surroundBg = '#0F0F0F',
): void {
  if (!iframe) return;
  try {
    const doc = iframe.contentDocument;
    const win = iframe.contentWindow;
    if (!doc || !win) return;

    // Restore anything we previously hid before re-isolating.
    doc.querySelectorAll<HTMLElement>('[data-wpc-isolate-hidden]').forEach((el) => {
      el.style.display = el.dataset.wpcPrevDisplay ?? '';
      delete el.dataset.wpcPrevDisplay;
      el.removeAttribute('data-wpc-isolate-hidden');
    });

    // Restore body styles (centering / dark bg) from an earlier isolated render.
    const stash = doc.body.dataset.wpcOrigStyles;
    if (stash) {
      try {
        const orig = JSON.parse(stash) as Record<string, string>;
        for (const k of Object.keys(orig)) {
          (doc.body.style as unknown as Record<string, string>)[k] = orig[k];
        }
      } catch { /* malformed stash — ignore */ }
      delete doc.body.dataset.wpcOrigStyles;
    }

    // Restore per-target background overrides.
    doc.querySelectorAll<HTMLElement>('[data-wpc-bg-applied]').forEach((el) => {
      el.style.backgroundColor = el.dataset.wpcOrigBg ?? '';
      delete el.dataset.wpcOrigBg;
      el.removeAttribute('data-wpc-bg-applied');
    });

    if (descriptor.kind === 'page') {
      // Pages → leave page intact, drop any leftover injected block host.
      doc.querySelectorAll('[data-wpc-block-host]').forEach((n) => n.remove());
      win.scrollTo({ top: 0 });
      return;
    }

    let target: HTMLElement | null = null;
    if (descriptor.kind === 'tpl') {
      const area = descriptor.area;
      if (area === 'header') target = doc.querySelector('header');
      else if (area === 'footer') target = doc.querySelector('footer');
      if (!target && descriptor.templateSlug) {
        target = doc.querySelector<HTMLElement>(
          `.wp-block-template-part[data-slug="${descriptor.templateSlug}"]`,
        );
      }
      // Last-resort slug fallbacks for common areas that themes don't always
      // wrap in <header>/<footer> (e.g. a classic sidebar widget area).
      if (!target && descriptor.templateSlug) {
        target =
          doc.querySelector<HTMLElement>(`#${descriptor.templateSlug}`) ||
          doc.querySelector<HTMLElement>(`.${descriptor.templateSlug}`) ||
          (descriptor.templateSlug === 'sidebar'
            ? doc.querySelector<HTMLElement>('aside, [role="complementary"], .sidebar')
            : null);
      }
    } else {
      // Block: inject the rendered HTML into a reusable host appended to <body>.
      const html = descriptor.html;
      if (html === undefined) return; // still fetching — wait for re-apply.
      let host = doc.querySelector<HTMLElement>('[data-wpc-block-host]');
      if (!host) {
        host = doc.createElement('div');
        host.setAttribute('data-wpc-block-host', '');
        host.style.padding = '24px';
        doc.body.appendChild(host);
      }
      host.innerHTML = html || '<!-- empty block -->';
      target = host;
    }
    if (!target) return; // couldn't locate — leave page intact.

    // Build the ancestor chain (target → … → <body>); hide every sibling not
    // on the chain so only the column containing the target remains.
    const chain = new Set<Element>();
    let node: Element | null = target;
    while (node) { chain.add(node); node = node.parentElement; }

    chain.forEach((el) => {
      const parent = el.parentElement;
      if (!parent) return;
      Array.from(parent.children).forEach((sib) => {
        if (chain.has(sib)) return;
        const h = sib as HTMLElement;
        if (h.hasAttribute('data-wpc-isolate-hidden')) return;
        h.dataset.wpcPrevDisplay = h.style.display;
        h.style.display = 'none';
        h.setAttribute('data-wpc-isolate-hidden', '');
      });
    });

    // Capture the theme's natural body bg BEFORE overriding it, so the visible
    // region keeps readable contrast against our dark surround.
    if (!doc.body.dataset.wpcOrigBgComputed) {
      const cb = win.getComputedStyle(doc.body).backgroundColor;
      const isTransparent = !cb || cb === 'rgba(0, 0, 0, 0)' || cb === 'transparent';
      doc.body.dataset.wpcOrigBgComputed = isTransparent ? '#ffffff' : cb;
    }
    const themeBg = doc.body.dataset.wpcOrigBgComputed!;

    if (!doc.body.dataset.wpcOrigStyles) {
      doc.body.dataset.wpcOrigStyles = JSON.stringify({
        display: doc.body.style.display,
        flexDirection: doc.body.style.flexDirection,
        alignItems: doc.body.style.alignItems,
        justifyContent: doc.body.style.justifyContent,
        minHeight: doc.body.style.minHeight,
        margin: doc.body.style.margin,
        padding: doc.body.style.padding,
        boxSizing: doc.body.style.boxSizing,
        backgroundColor: doc.body.style.backgroundColor,
      });
    }
    doc.body.style.display = 'flex';
    doc.body.style.flexDirection = 'column';
    doc.body.style.alignItems = 'stretch';
    doc.body.style.justifyContent = 'center';
    doc.body.style.minHeight = '100vh';
    doc.body.style.margin = '0';
    doc.body.style.padding = '0';
    doc.body.style.boxSizing = 'border-box';
    doc.body.style.backgroundColor = surroundBg;

    if (!target.hasAttribute('data-wpc-bg-applied')) {
      target.dataset.wpcOrigBg = target.style.backgroundColor;
      target.setAttribute('data-wpc-bg-applied', '');
    }
    target.style.backgroundColor = themeBg;

    win.scrollTo({ top: 0 });
  } catch {
    /* Cross-origin — nothing we can do. */
  }
}
