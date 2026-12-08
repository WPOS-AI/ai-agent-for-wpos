import * as React from 'react';
import { createPortal } from 'react-dom';
import { CornerDownLeft, Plus } from 'lucide-react';
import { usePreview } from '../../context/PreviewContext';
import { useChat } from '../../context/ChatContext';
import { useLayout } from '../../context/LayoutContext';
import { buildElementReferenceBlock } from '../../utils/buildElementReference';
import { pickPage } from '../../utils/pickPage';
import { useT } from '../../i18n/react';

/**
 * On-element ask. When the inspector selects an element in the page preview,
 * this popover opens right next to it (below, or above when there is no room)
 * so the user describes the change where they are looking, instead of walking
 * down to the main composer. Sending hands the agent the exact same
 * `[Element Reference]` block the composer chip does (one shared builder), so
 * the two paths are interchangeable. One action only: Send. Esc cancels.
 * (An "Add to prompt" secondary action was removed on 26 Aug 2026: one
 * element, one sentence, one send.)
 *
 * Positioning: the bridge reports the element's rect in the iframe's own
 * coordinates; the iframe is transform-scaled to fit the panel, so the screen
 * position is iframe box + rect * scale. The popover portals into
 * #wpos-chat-root (theme scope, no transform) as a fixed-position layer
 * and re-anchors on scroll, resize, and the bridge's live rect updates.
 */

const POPOVER_W = 360;
const EST_H = 196; // header + textarea + footer, used to decide above/below
const GAP = 8;   // distance between the outline and the card
const PAD = 12;  // breathing room from the preview container's edges

type Rect = { x: number; y: number; width: number; height: number };

/** The on-screen part of `el`: its box cut down by every ancestor that clips
 *  (overflow hidden/auto/scroll/clip) and by the window. For the preview
 *  iframe this is exactly the area the user can see the page in. */
function visibleRect(el: HTMLElement): { left: number; top: number; right: number; bottom: number } {
  const r = el.getBoundingClientRect();
  let left = r.left, top = r.top, right = r.right, bottom = r.bottom;
  let n: HTMLElement | null = el.parentElement;
  while (n && n !== document.body) {
    const cs = getComputedStyle(n);
    if (/(auto|scroll|hidden|clip)/.test(`${cs.overflow} ${cs.overflowX} ${cs.overflowY}`)) {
      const nr = n.getBoundingClientRect();
      // A degenerate box cannot be a real clip (e.g. a collapsed wrapper).
      if (nr.width > 0 && nr.height > 0) {
        left = Math.max(left, nr.left);
        top = Math.max(top, nr.top);
        right = Math.min(right, nr.right);
        bottom = Math.min(bottom, nr.bottom);
      }
    }
    // Nothing above a fixed-position ancestor clips it (the Command Center
    // root is fixed and escapes wp-admin's overflow:hidden wrappers, whose
    // boxes are unrelated to what is actually visible).
    if (cs.position === 'fixed') break;
    n = n.parentElement;
  }
  return {
    left: Math.max(left, 0),
    top: Math.max(top, 0),
    right: Math.min(right, window.innerWidth),
    bottom: Math.min(bottom, window.innerHeight),
  };
}

export function ElementAskPopover({
  iframeRef,
  surface = 'page-preview',
}: {
  iframeRef: React.RefObject<HTMLIFrameElement | null>;
  /** Which right-panel view owns this card: the page preview or the widget
   *  (component) preview. Both previews host the same card; the surface is
   *  what "leaving the preview" is measured against. */
  surface?: 'page-preview' | 'widget-preview';
}) {
  const { selectedElements, clearSelection, inspectorMode } = usePreview();
  const { t: tr } = useT();
  // Anchor on the most recent pick ON THE PAGE BEING SHOWN. Picks from other
  // preview pages carry rects from those pages, so anchoring on one put the
  // card over unrelated content. The rest stay selected and are all included
  // when the note is sent, so one card serves the whole selection.
  let shownPage: string | undefined;
  try { shownPage = iframeRef.current?.contentWindow?.location.href.split('#')[0]; } catch { /* cross-origin */ }
  const onThisPage = shownPage
    ? selectedElements.filter((el) => !pickPage(el) || pickPage(el) === shownPage)
    : selectedElements;
  const selectedElement = onThisPage.length ? onThisPage[onThisPage.length - 1] : null;
  const { sendMessage, steerRun, isProcessing } = useChat();
  const { activeRightPanel, rightPanelCollapsed } = useLayout();

  // Leaving the preview cancels the ask. The card is a fixed-position portal,
  // so it would otherwise stay pinned on screen when the user switches to
  // another right-panel tab, hides the panel, or turns inspect off (the panel
  // underneath stays mounted, only hidden). Clearing the selection closes the
  // card and tells the bridge to drop the outline in one move.
  const previewVisible = activeRightPanel === surface && !rightPanelCollapsed && inspectorMode;
  React.useEffect(() => {
    if (selectedElement && !previewVisible) setDismissed(true);
  }, [previewVisible, selectedElement]);

  // A selection that already exists when the card mounts cannot be one of
  // ours (selections only happen while the card is mounted), so it is left
  // over from another surface or an earlier session: drop it rather than
  // open on a rect that belongs to a different iframe.
  const mountedRef = React.useRef(false);
  React.useEffect(() => {
    if (mountedRef.current) return;
    mountedRef.current = true;
    // Picks deliberately survive a picker toggle and a panel switch in
    // this inspector, so a selection present at mount is legitimate.
    // Open closed on it rather than destroying the user's picks.
    if (selectedElement) setDismissed(true);
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  // Belt and braces for any other way the iframe can leave the screen
  // (another preview tab, a collapsed layout): when the iframe stops being
  // visible while an element is selected, cancel as well.
  React.useEffect(() => {
    const iframe = iframeRef.current;
    if (!iframe || !selectedElement || typeof IntersectionObserver === 'undefined') return;
    const io = new IntersectionObserver((entries) => {
      if (entries.some((en) => !en.isIntersecting)) setDismissed(true);
    });
    io.observe(iframe);
    return () => io.disconnect();
  }, [iframeRef, selectedElement]);

  const [value, setValue] = React.useState('');
  const [rect, setRect] = React.useState<Rect | null>(null);
  const [pos, setPos] = React.useState<{ left: number; top: number } | null>(null);
  // Card width follows the container: 360 when there is room, narrower in a
  // narrow panel or the mobile viewport, never wider than the visible area
  // minus the inset on both sides (floor 220 so the field stays usable).
  const [cardW, setCardW] = React.useState(POPOVER_W);
  const textareaRef = React.useRef<HTMLTextAreaElement>(null);
  const boxRef = React.useRef<HTMLDivElement>(null);

  // A new selection re-opens the popover on the new element (a dismissed
  // popover stays dismissed only for the element it was dismissed on).
  // It also opens EMPTY: the sentence was written about the previous element,
  // and carrying it over would put a wrong instruction under the new one,
  // one reflex Enter away from being sent (Ali, 26 Aug: one element, one
  // sentence, one Send). Re-picking after a mis-click costs one retyped line.
  const keyOf = (el: { cssSelector: string; textContent: string }) => `${el.cssSelector}|${el.textContent}`;
  const selectionKey = selectedElement ? keyOf(selectedElement) : null;
  /* Dismissal is remembered per pick, not as one flag. The pick shown here
     is the newest one on the page on screen, so moving the preview to
     another page (a chip click) takes the key to null and back; a single
     flag was reset on the way and re-opened a card the person had closed
     (#468 review). A key is forgotten once its pick leaves the selection,
     so removing a pick and picking it again still opens the card. */
  const [dismissedKeys, setDismissedKeys] = React.useState<ReadonlySet<string>>(() => new Set());
  const dismissed = !!selectionKey && dismissedKeys.has(selectionKey);
  const setDismissed = (next: boolean) => {
    if (!selectionKey) return;
    setDismissedKeys((prev) => {
      if (prev.has(selectionKey) === next) return prev;
      const copy = new Set(prev);
      if (next) copy.add(selectionKey); else copy.delete(selectionKey);
      return copy;
    });
  };
  const liveKeys = selectedElements.map(keyOf).join('\n');
  React.useEffect(() => {
    const live = new Set(liveKeys.split('\n'));
    setDismissedKeys((prev) => {
      const kept = [...prev].filter((k) => live.has(k));
      return kept.length === prev.size ? prev : new Set(kept);
    });
  }, [liveKeys]);
  // Only a selection made AFTER the card mounted re-opens it. The card is
  // unmounted while inspect is off, so turning inspect off and on again
  // mounts it with the earlier pick still selected; this effect used to run
  // on that mount too and undo the dismissal above, popping the old pick's
  // card open with nothing newly selected. The key it mounted with (and a
  // StrictMode re-run) leaves it as it is.
  const shownKeyRef = React.useRef(selectionKey);
  React.useEffect(() => {
    setRect(selectedElement?.boundingRect ?? null);
    if (selectionKey === shownKeyRef.current) return;
    shownKeyRef.current = selectionKey;
    setValue('');
  }, [selectionKey]); // eslint-disable-line react-hooks/exhaustive-deps

  // Live rect while the page scrolls or resizes under the selection.
  React.useEffect(() => {
    function onMessage(e: MessageEvent) {
      if (!e.data || e.data.type !== 'ewb-inspector-selected-rect') return;
      if (iframeRef.current && e.source !== iframeRef.current.contentWindow) return;
      const r = e.data.rect as Rect | null;
      if (r) setRect(r);
    }
    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, [iframeRef]);

  const compute = React.useCallback(() => {
    const iframe = iframeRef.current;
    if (!iframe || !rect) { setPos(null); return; }
    const box = iframe.getBoundingClientRect();
    const scale = iframe.offsetWidth > 0 ? box.width / iframe.offsetWidth : 1;
    const elLeft = box.left + rect.x * scale;
    const elTop = box.top + rect.y * scale;
    const elBottom = elTop + rect.height * scale;
    const h = boxRef.current?.offsetHeight || EST_H;

    // The card lives INSIDE the preview's visible area, never over the tab
    // bar, the URL bar, or anything outside the panel. `clip` is the part of
    // the iframe actually on screen (its box cut by every clipping ancestor
    // and by the window), inset by PAD on all sides.
    const clip = visibleRect(iframe);
    const w = Math.max(220, Math.min(POPOVER_W, clip.right - clip.left - 2 * PAD));
    setCardW(w);
    const minLeft = clip.left + PAD;
    const maxLeft = Math.max(minLeft, clip.right - PAD - w);
    const minTop = clip.top + PAD;
    const maxTop = Math.max(minTop, clip.bottom - PAD - h);

    const left = Math.min(Math.max(elLeft, minLeft), maxLeft);
    const below = elBottom + GAP;
    const above = elTop - GAP - h;
    let top: number;
    if (below + h <= clip.bottom - PAD) top = below;          // room under the element
    else if (above >= minTop) top = above;                    // otherwise above it
    else top = below;                                         // neither: fall through to the clamp
    // Element scrolled out of view (or the card does not fit): park the card
    // at the nearest edge of the container, PAD away from it, instead of
    // following the element out of the panel.
    top = Math.min(Math.max(top, minTop), maxTop);
    setPos({ left, top });
  }, [iframeRef, rect]);

  React.useLayoutEffect(() => { compute(); }, [compute, value]);
  React.useEffect(() => {
    window.addEventListener('scroll', compute, true);
    window.addEventListener('resize', compute);
    // The panel can change size without a window resize (splitter drag,
    // viewport toggle), so watch the iframe's own box too.
    const iframe = iframeRef.current;
    const ro = iframe && typeof ResizeObserver !== 'undefined' ? new ResizeObserver(() => compute()) : null;
    if (ro && iframe) ro.observe(iframe);
    return () => {
      window.removeEventListener('scroll', compute, true);
      window.removeEventListener('resize', compute);
      if (ro) ro.disconnect();
    };
  }, [compute, iframeRef]);

  // Focus the field the moment the popover appears for a selection.
  const open = !!selectedElement && !dismissed;

  // A click anywhere outside the card (the annotation list, the chat, the
  // panel) puts it away. Clicks inside the preview never reach this document;
  // picking another element there opens the card on that element instead.
  React.useEffect(() => {
    if (!open) return;
    const onDown = (e: MouseEvent) => {
      if (boxRef.current && e.target instanceof Node && boxRef.current.contains(e.target)) return;
      setDismissed(true);
    };
    document.addEventListener('mousedown', onDown, true);
    return () => document.removeEventListener('mousedown', onDown, true);
  }, [open]);
  React.useEffect(() => {
    if (!open) return;
    const t = setTimeout(() => textareaRef.current?.focus(), 0);
    return () => clearTimeout(t);
  }, [open, selectionKey]);

  if (!open || !pos || !selectedElement) return null;

  const el = selectedElement;
  const canSend = value.trim().length > 0;
  // Send posts every queued pick, not just this one, so the label says how many.
  const n = selectedElements.length;
  const sendLabel = tr('preview.ask.send', { count: n });

  const send = () => {
    const text = value.trim();
    if (!text) return;
    // With several picks, the sentence typed here is the annotation of the
    // pick the card is anchored on, sent exactly like the others' notes. As
    // a separate top-line message it read as THE instruction and the agent
    // treated the other annotations as stale ("older comments").
    const multi = selectedElements.length > 1;
    const blocks = selectedElements.map((sel, idx) => {
      const withNote = multi && sel === el
        ? { ...sel, comment: sel.comment ? `${sel.comment}\n${text}` : text }
        : sel;
      return multi
        ? `[Element Reference ${idx + 1} of ${selectedElements.length}]\n${buildElementReferenceBlock(withNote)}`
        : buildElementReferenceBlock(withNote);
    });
    const prompt = multi ? blocks.join('\n\n') : `${text}\n\n${blocks.join('\n\n')}`;
    // Same routing as the composer: a run in flight is steered, otherwise a
    // new turn starts.
    if (isProcessing) steerRun(prompt);
    else sendMessage(prompt);
    setValue('');
    clearSelection();
  };
  // Escape closes this card only. Clearing the whole selection is the
  // pin X or "Clear all", not a dismiss.
  /* Leaves the note ON the element instead of sending it. The bridge owns
     the comment (it lives in selectedComments inside the iframe and rides
     back out on the next broadcast as el.comment), so this posts it in
     rather than writing to context, and the chip above the composer picks
     it up. The pick stays selected; only the card closes. */
  const addToSelection = () => {
    const text = value.trim();
    if (!text || !el) return;
    iframeRef.current?.contentWindow?.postMessage(
      { type: 'ewb-inspector-set-comment', data: { cssSelector: el.cssSelector, comment: text } },
      '*',
    );
    setValue('');
    setDismissed(true);
  };

  const cancel = () => { setValue(''); setDismissed(true); };

  // Enter sends from the field; Esc cancels from anywhere in the card (the
  // field or the Send button, after tabbing to it). Keys stop at the card so
  // the app's own shortcuts do not fire while the user types here.
  const onKeyDown = (e: React.KeyboardEvent<HTMLTextAreaElement>) => {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); e.stopPropagation(); send(); }
  };
  const onCardKeyDown = (e: React.KeyboardEvent<HTMLDivElement>) => {
    e.stopPropagation();
    if (e.key === 'Escape') { e.preventDefault(); cancel(); }
  };

  const root = document.getElementById('wpos-chat-root') || document.body;

  return createPortal(
    <div
      ref={boxRef}
      role="dialog"
      aria-label={tr('preview.ask.ariaLabel')}
      onMouseDown={(e) => e.stopPropagation()}
      onKeyDown={onCardKeyDown}
      style={{
        position: 'fixed',
        left: pos.left,
        top: pos.top,
        width: cardW,
        zIndex: 100000,
        display: 'flex',
        flexDirection: 'column',
        gap: 10,
        padding: 12,
        boxSizing: 'border-box',
        background: 'var(--surface-menu)',
        border: '1px solid var(--border-composer)',
        borderRadius: 12,
        boxShadow: 'none',
        fontFamily: 'var(--font-geist)',
      }}
    >
      {/* No identity row: the blue tag on the outline directly above already
          names the element, and the popover is attached to that outline. */}

      {/* The field chrome lives on a wrapper: wp-admin's form reset forces
          textarea backgrounds transparent with !important inside the root, so
          the fill and border would not survive on the textarea itself. */}
      <div
        style={{
          background: 'var(--surface-composer)',
          border: '1px solid var(--border-composer)',
          borderRadius: 10,
          padding: '10px 12px',
        }}
      >
        <textarea
          ref={textareaRef}
          data-styled
          value={value}
          onChange={(e) => setValue(e.target.value)}
          onKeyDown={onKeyDown}
          placeholder={tr('preview.ask.placeholder')}
          rows={3}
          style={{
            display: 'block',
            width: '100%',
            boxSizing: 'border-box',
            resize: 'none',
            margin: 0,
            padding: 0,
            background: 'transparent',
            border: 'none',
            color: 'var(--text-body)',
            fontFamily: 'var(--font-geist)',
            fontSize: 14,
            lineHeight: '20px',
            outline: 'none',
            boxShadow: 'none',
          }}
        />
      </div>

      {/* Footer: both actions, always. Add leaves the note on the element and
          keeps the pick; Send posts the message now. Enter sends, so the
          keyboard path matches the primary button. Empty box leaves both
          inert rather than hiding them, so the card never changes shape as
          you type. */}
      <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'flex-end', gap: 8, whiteSpace: 'nowrap' }}>
        <button
          type="button"
          data-styled
          className="ewb-ask-add"
          onClick={addToSelection}
          disabled={!canSend}
          aria-label={tr('preview.ask.addAria')}
          title={tr('preview.ask.addTitle')}
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: 6,
            height: 32,
            padding: '0 12px',
            borderRadius: 8,
            background: 'var(--surface-composer)',
            border: '1px solid var(--border-composer)',
            color: 'var(--text-body)',
            fontFamily: 'var(--font-geist)',
            fontSize: 13,
            fontWeight: 500,
            cursor: canSend ? 'pointer' : 'default',
            opacity: canSend ? 1 : 0.45,
            transition: 'opacity 140ms ease, background-color 140ms ease, transform 140ms cubic-bezier(0.16, 1, 0.3, 1)',
          }}
        >
          <Plus size={14} strokeWidth={2.25} /> {tr('preview.ask.add')}
        </button>

        <button
          type="button"
          data-styled
          className="ewb-ask-send"
          onClick={send}
          disabled={!canSend}
          aria-label={sendLabel}
          title={tr('preview.ask.sendTitle', { label: sendLabel })}
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: 8,
            height: 32,
            padding: '0 12px',
            border: 'none',
            borderRadius: 8,
            background: 'var(--text-primary)',
            color: 'var(--bg-base)',
            fontFamily: 'var(--font-geist)',
            fontSize: 13,
            fontWeight: 500,
            cursor: canSend ? 'pointer' : 'default',
            opacity: canSend ? 1 : 0.45,
            transition: 'opacity 140ms ease, filter 140ms ease, transform 140ms cubic-bezier(0.16, 1, 0.3, 1)',
          }}
        >
          {sendLabel} <CornerDownLeft size={14} />
        </button>
      </div>
    </div>,
    root,
  );
}
