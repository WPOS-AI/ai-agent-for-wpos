/* Whether the "bring a previous chat into this one" intro has played here. Kept out of DragContextDemo.tsx: a component file
   that also exports a plain value cannot be hot-replaced in dev. */

/** Per site, not per browser: a new sandbox is a new site and shows the intro again (its address, up to wp-admin, is the scope). */
export function dragDemoSeenKey(): string {
  let scope = '';
  try { scope = window.location.href.split('wp-admin')[0].split('#')[0]; } catch { /* no window: one shared key */ }
  return `wpos:drag-context-demo-seen:${scope}`;
}
