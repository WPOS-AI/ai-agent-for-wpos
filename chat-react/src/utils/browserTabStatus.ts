import { t } from '../i18n';

type TabStatus = 'done' | 'question' | 'error';
let restoreStatus: (() => void) | null = null;
let currentStatus: TabStatus | null = null;

export function clearBrowserTabStatus(): void {
  restoreStatus?.();
}

/** Keep one temporary indicator, restoring the site's original title and icons. */
export function showBrowserTabStatus(status: TabStatus): void {
  if (!document.hidden) {
    clearBrowserTabStatus();
    return;
  }
  // A trailing result must not turn a failed run into a completion indicator.
  if (currentStatus === 'error' && status !== 'error') return;
  clearBrowserTabStatus();
  currentStatus = status;
  const originalTitle = document.title;
  const icons = Array.from(document.querySelectorAll<HTMLLinkElement>('link[rel~="icon"]'));
  const saved = icons.map((icon) => ({ icon, href: icon.getAttribute('href'), type: icon.getAttribute('type'), sizes: icon.getAttribute('sizes') }));
  const created = icons.length === 0 ? document.createElement('link') : null;
  if (created) {
    created.rel = 'icon';
    document.head.appendChild(created);
    icons.push(created);
  }
  /* Same status language as the sidebar, with no background disc: just the glyph in
     its status colour, filling the tab icon. A hand when the chat is waiting for an
     answer, a tick when finished, an exclamation mark when failed. */
  const color = status === 'error' ? '#ef4444' : status === 'question' ? '#4b5bf0' : '#16c05a';
  const glyph = status === 'question'
    ? '<g transform="translate(1.6 1.6) scale(1.2)"><path d="M18 11V6a2 2 0 0 0-2-2a2 2 0 0 0-2 2"/><path d="M14 10V4a2 2 0 0 0-2-2a2 2 0 0 0-2 2v2"/><path d="M10 10.5V6a2 2 0 0 0-2-2a2 2 0 0 0-2 2v8"/><path d="M18 8a2 2 0 1 1 4 0v6a8 8 0 0 1-8 8h-2c-2.8 0-4.5-.86-5.99-2.34l-3.6-3.6a2 2 0 0 1 2.83-2.82L7 15"/></g>'
    : status === 'error'
      ? '<path d="M16 4.5v16"/><path d="M16 27.2v.1"/>'
      : '<path d="M4.5 17l8 8L27.5 7.5"/>';
  const sw = status === 'question' ? 2.4 : 4.6;
  /* The hand is white like the sidebar's. A thin dark halo underneath keeps it readable
     on a light browser tab strip too; the tick and "!" keep their status colours. */
  const layer = (stroke: string, width: number, extra = '') => `<g fill="none" stroke="${stroke}" stroke-width="${width}" stroke-linecap="round" stroke-linejoin="round"${extra}>${glyph}</g>`;
  const body = status === 'question' ? layer('#1d2327', sw + 2.2, ' opacity="0.55"') + layer('#ffffff', sw) : layer(color, sw);
  const href = `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">${body}</svg>`)}`;
  icons.forEach((icon) => {
    icon.href = href;
    icon.type = 'image/svg+xml';
    icon.setAttribute('sizes', 'any');
  });
  document.title = t(status === 'error' ? 'notify.tabTitle.error' : status === 'question' ? 'notify.tabTitle.needsInput' : 'notify.tabTitle.done');
  const restore = () => {
    document.title = originalTitle;
    saved.forEach(({ icon, ...attributes }) => {
      Object.entries(attributes).forEach(([name, value]) => {
        if (value === null) icon.removeAttribute(name);
        else icon.setAttribute(name, value);
      });
    });
    /* Removing a link we created leaves Chrome showing the last icon it drew (our
       status dot) until a new one loads. Point it back at the site default instead. */
    if (created) {
      created.removeAttribute('type');
      created.removeAttribute('sizes');
      created.href = `${location.origin}/favicon.ico`;
    }
    document.removeEventListener('visibilitychange', handleVisibility);
    clearTimeout(timer);
    restoreStatus = null;
    currentStatus = null;
  };
  const handleVisibility = () => {
    if (!document.hidden) restore();
  };
  const timer = setTimeout(restore, 60000);
  restoreStatus = restore;
  document.addEventListener('visibilitychange', handleVisibility);
}
