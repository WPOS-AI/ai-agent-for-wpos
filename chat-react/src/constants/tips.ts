/**
 * Platform tips shown while the agent is working (kanban #1290, part B).
 *
 * SCOPE DECISION (Atif): these are WPOS platform tips — what THIS product can
 * do — not generic "how to prompt an AI" advice. Content is drawn from
 * https://docs.wpos.ai and every tip links back to the page it came from.
 *
 * ── The rule for adding a tip ────────────────────────────────────────────
 * A tip must describe something a user can actually do in the build they are
 * running. The docs are the source of wording, NOT of truth about what ships:
 * they are versioned separately and already drift from the plugin. Two
 * concrete examples found while writing this set —
 *
 *   • docs/operate/chat lists an "Expert 1M" mode. It was retired; only
 *     Balanced and Expert ship (see MODEL_OPTIONS in ChatInput.tsx). A tip
 *     naming it would send users hunting for a control that isn't there.
 *   • docs/operate/chat describes an "Auto Plan" setting. There is no such
 *     setting in this client — no code references it at all.
 *
 * So: grep the client for the feature before adding a tip about it. A tip
 * that promises a control the user can't find is worse than no tip, because
 * it lands while they're already waiting on something.
 */

export interface Tip {
  id: string;
  /** ONE short sentence. Two hard limits, both enforced by the suite:
   *
   *   • No dashes of any kind (Atif). An em dash is where these were bolting a
   *     second clause onto a sentence already long enough; a hyphenated
   *     compound is the same reach for density.
   *   • 60 characters. The banner is a single 44px strip that truncates and
   *     carries no hover tooltip, so anything past the edge is simply lost —
   *     and the tip is only on screen for fifteen seconds (see useTips). If it
   *     cannot be read in one glance it may as well not appear. */
  message: string;
  /** Catalog key for the same sentence, which is what the banner shows. The
   *  English `message` above is the catalog's source text and what the suite
   *  checks; the UI renders this key in the current language. */
  messageKey: string;
  /** Docs page the wording was taken from. Provenance for whoever edits this
   *  file — the banner deliberately renders no link (a tip must not pull the
   *  user out to the docs mid-run). */
  href: string;
}

const DOCS = 'https://docs.wpos.ai';

/* Ordered roughly by how early a user benefits from knowing it. The rotation
   starts at a random index (see useTips), so this is a soft ordering, not a
   priority queue. */
export const TIPS: readonly Tip[] = [
  {
    id: 'click-element',
    message: 'Click an element in the preview to attach it.',
    messageKey: 'tips.clickElement',
    href: `${DOCS}/operate/command-center`,
  },
  {
    id: 'small-requests',
    message: 'Break big changes into smaller requests.',
    messageKey: 'tips.smallRequests',
    href: `${DOCS}/operate/command-center`,
  },
  {
    id: 'steer-while-busy',
    // Corrected once mid-run steering was actually verified: the message is
    // delivered INTO the running task, not held for the next one.
    message: 'Keep typing while the agent works.',
    messageKey: 'tips.steerWhileBusy',
    href: `${DOCS}/operate/chat`,
  },
  {
    id: 'modes',
    message: 'Expert mode handles the complex builds.',
    messageKey: 'tips.modes',
    href: `${DOCS}/operate/chat`,
  },
  {
    id: 'voice',
    message: 'Use the mic to dictate instead of typing.',
    messageKey: 'tips.voice',
    href: `${DOCS}/operate/chat`,
  },
  {
    id: 'site-tree',
    message: 'Site tree jumps you to any page or component.',
    messageKey: 'tips.siteTree',
    href: `${DOCS}/operate/site-tree`,
  },
  {
    id: 'connectors',
    message: 'Connect Figma, Stripe, Slack and more.',
    messageKey: 'tips.connectors',
    href: `${DOCS}/connect/connectors`,
  },
  {
    id: 'skills',
    message: 'Skills teach the agent your own procedures.',
    messageKey: 'tips.skills',
    href: `${DOCS}/memory/skills`,
  },
  {
    id: 'conversations',
    message: 'Reopen any earlier chat from your history.',
    messageKey: 'tips.conversations',
    href: `${DOCS}/operate/chat`,
  },
  {
    id: 'tasks',
    message: 'Long jobs show live status in the Tasks panel.',
    messageKey: 'tips.tasks',
    href: `${DOCS}/operate/chat`,
  },
  {
    id: 'files',
    message: 'Every image, video and document lives in Files.',
    messageKey: 'tips.files',
    href: `${DOCS}/operate/files`,
  },
  {
    id: 'forms',
    message: 'Ask WPOS to build and test a form.',
    messageKey: 'tips.forms',
    href: `${DOCS}/operate/forms`,
  },
  {
    id: 'styling',
    message: 'Ask for colours and fonts that match your brand.',
    messageKey: 'tips.styling',
    href: `${DOCS}/operate/styling`,
  },
  {
    id: 'compact',
    message: 'Compact the context when a chat gets long.',
    messageKey: 'tips.compact',
    href: `${DOCS}/operate/settings`,
  },
];
