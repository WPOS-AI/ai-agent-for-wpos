import { useState, useRef, useEffect } from 'react';
import { ToastStack, useToasts } from './Toast';
import { MigrateConfirm } from './MigrateConfirm';
import { MigrateReport } from './MigrateReport';
import { t, translate } from '../i18n';
import { useT } from '../i18n/react';
import { dashboardUrl } from '../utils/dashboardUrl';
import { REST_NS_V1 } from '../constants/legacyProtocol';

// Buy-site / upgrade-plan page — adds another site slot to raise the limit
// when the "site limit reached" error shows. Production host (NOT the
// localhost:3001 dev URL, which 404s through the Cloudflare tunnel).
const BUY_SITE_URL = 'https://app.wpos.ai/dashboard/plan';

// The backend's plan/site-limit rejection (e.g. "Site limit reached. Your Free
// plan allows 1 site(s).") — when matched, we surface a "Manage sites" CTA.
const SITE_LIMIT_RE = /site limit|site\(s\)|allows?\s+\d+\s+site/i;

// One site, one workspace: the backend refuses a site another workspace owns
// with this code, and only support can move it. The backend sends its own
// support link (supportUrl); see ownedElsewhereSupportUrl for what is done with it.
const SITE_OWNED_ELSEWHERE = 'site_owned_by_another_workspace';

/**
 * Where "Contact support" goes: the support page of the dashboard THIS site talks to.
 *
 * It was the link the backend sent (always app.wpos.ai, whichever environment answered) or a hard-coded app.wpos.ai fallback, so a beta
 * or dev user was sent to the PRODUCTION app, where they have no session: login, then My Sites, never the support page. The page and its
 * query (?topic=site-transfer) are kept from the backend's link, but the host is this environment's own dashboard (dashboardUrl). A link
 * that is not https, or is not the dashboard's support page at all, is ignored for the plain support page.
 */
export function ownedElsewhereSupportUrl(fromBackend: unknown): string {
  const fallback = dashboardUrl('/dashboard/support');
  if (typeof fromBackend !== 'string' || !/^https:\/\//.test(fromBackend)) return fallback;
  try {
    const u = new URL(fromBackend);
    return /^\/dashboard\/support\/?$/.test(u.pathname) ? dashboardUrl(u.pathname + u.search) : fallback;
  } catch {
    return fallback;
  }
}

/**
 * License Onboarding Screen
 *
 * Shown when the plugin is activated for the first time and no license key is configured.
 * Matches Figma node 5252:23315 ("Chat > Welcome").
 *
 * Design specs (from Figma):
 * - Background: var(--surface-canvas) (B3-DM)
 * - Content: 432px wide, centered horizontally, positioned above vertical center
 * - Title "Welcome": Hedvig Letters Serif Regular 38px, var(--text-body) (G3-DM)
 * - Subtitle: Geist Medium 15/24, var(--text-placeholder) (G0-DM)
 * - Input: 432x60, bg var(--surface-composer) (B5-DM), border 1px var(--border-composer) (B6-DM), radius 12, padding 20
 *   Placeholder: Geist Medium 15/24 var(--text-placeholder), "XXXX-XXXX-XXXX-XXXX-XXXX"
 * - Button: 432x60, bg var(--text-placeholder) (G0-DM), radius 12, Geist SemiBold 15/24 var(--surface-hover) (B7-DM)
 * - Help text: Geist Medium 14, #797979 (G1-DM)
 * - Gaps: title→subtitle 10, subtitle→input 25, input→button 12, button→help 20
 */
/* The prefix the backend routes on (Security::isMigrationKey): a SITE licence
   key, the one that carries a site's chats, connectors and settings. */
const MIGRATION_KEY_RE = /^WPOS-MIG-/i;

/* Anything that could be a key at all — the same charset and bounds the plugin
   enforces server-side (Security::validateLicenseFormat). Deliberately NOT the
   exact generated shape: accounts issued before the current generator hold
   account keys with other prefixes and segment counts, and refusing one of
   those here would lock its owner out of their own site. The one rule this
   screen does enforce is WHICH KIND of key each tab takes — see keyProblem. */
const KEY_SHAPE_RE = /^[A-Za-z0-9-]{16,64}$/;

/* Where a site licence key is found. Repeated in every refusal below, because
   "wrong key" is only half an answer — the other half is where the right one
   is, and it is three clicks away in a different product. */
const DASHBOARD_PATH_KEY = 'licence.dashboardPath';

/* TWO LINES IS THE CEILING FOR ANYTHING THAT GOES WRONG.
 *
 * The red line under the field carries whatever the server said, and a server
 * says things like a PHP fatal, a WAF's block page reason or a stack of failed
 * plugin slugs. Those ran to eight and ten lines, which pushed the button off
 * the fold, moved the layout by hundreds of pixels between one attempt and the
 * next, and — the part that actually costs the user — buried the one sentence
 * they needed under a paragraph nobody reads at the moment something failed.
 *
 * Handled in two places, deliberately. Here, by cutting the text at a word so
 * the sentence that survives is a sentence; and in the styles, by a two-line
 * CSS clamp, which is the backstop for a message this cannot measure (a very
 * long single word, a different font, a narrower window). The full text is
 * always on the element's `title`, so nothing is actually lost.
 *
 * ONE BUDGET LEFT, and it is the note's: ~66 characters per line at 12.5px in
 * a 432px column, two lines. The error had two of its own — a shorter one for
 * when a CTA ("buy site", "connect this site anyway") had to fit on the line
 * beside it — and both went with the red line itself. A message in the corner
 * is not competing with a button for vertical space, so it is shown whole.
 */
const NOTE_MAX_CHARS = 128;

/* Cut at the last word that fits, not mid-word: "…could not be tra…" reads as a
   rendering fault, where a clean break plus an ellipsis reads as "there is more
   of this" — which is true, and is what the tooltip holds. */
/* A message from a WordPress is not guaranteed to be a sentence.

   wp_die() carries HTML, and a plugin that refuses one of the transfer's own
   deletions answers with an entire dialog — which is how the licence screen
   came to print "<h4> Are you sure you want to delete your Site Settings?</h4>
   <p> By removing…", tags and all, as the reason a migration failed.

   So markup is stripped rather than shown. Block-level tags become a space so
   two sentences cannot fuse into one word, everything else goes, and the few
   entities WordPress escapes on the way out are put back. The server's own
   words are unchanged — this is about how they are displayed. */
export const stripMarkup = (text: string): string =>
  String(text || '')
    .replace(/<(?:script|style)[^>]*>[^]*?<\/(?:script|style)>/gi, ' ')
    .replace(/<\/?(?:h[1-6]|p|div|br|li|tr|td|section|header|footer)\b[^>]*>/gi, ' ')
    .replace(/<[^>]*>/g, '')
    .replace(/&nbsp;/gi, ' ')
    .replace(/&#0?39;|&apos;/gi, '’')
    .replace(/&quot;/gi, '"')
    .replace(/&lt;/gi, '<')
    .replace(/&gt;/gi, '>')
    .replace(/&amp;/gi, '&');

const shorten = (text: string, max: number): string => {
  const clean = stripMarkup(text).replace(/\s+/g, ' ').trim();
  if (clean.length <= max) return clean;

  /* TRIM THE CONTEXT, KEEP THE INSTRUCTION.
   *
   * Cutting from the end throws away the last sentence, and on a refusal the
   * last sentence is the only part the user can act on. The backend's occupied
   * -destination message is 128 characters against a 118 budget, so it reached
   * the screen as "This install is already a site of its own, with its own
   * chats. Deactivate it in your WPOS dashboard first, then…" — everything
   * about the problem, nothing about the fix, and the six words that were cut
   * were the six that mattered.
   *
   * So when a message is more than one sentence and its last one fits on its
   * own, that sentence is kept whole and the earlier context is what gets
   * trimmed. Nothing is lost either way: the full text is always on `title`.
   */
  const sentences = clean.match(/[^.!?]+[.!?]+(?:\s|$)|[^.!?]+$/g);
  if (sentences && sentences.length > 1) {
    const last = sentences[sentences.length - 1].trim();
    const lead = sentences.slice(0, -1).join('').trim();
    /* Only when the tail is genuinely a sentence rather than a stray fragment,
       and only when there is room left to say anything at all about why —
       "…first, then migrate onto it." with no subject reads as a non sequitur,
       so below that threshold the tail stands alone. */
    if (last.length <= max - 12 && last.length > 12) {
      const room = max - last.length - 2;
      return room > 24 ? `${shorten(lead, room)} ${last}` : last;
    }
  }

  const cut = clean.slice(0, max - 1);
  const lastSpace = cut.lastIndexOf(' ');
  /* Only honour the word boundary if it leaves most of the budget used — a
     single 200-character token would otherwise collapse the whole message to
     nothing. */
  const body = lastSpace > max * 0.6 ? cut.slice(0, lastSpace) : cut;
  return `${body.replace(/[\s,.;:—-]+$/, '')}…`;
};

type ManualInstallItem = { slug?: string; name?: string; version?: string; status?: string; active?: boolean };

/* What a finished migration reports. Every field optional because it comes
   from a WordPress that may be an older build, and a summary that renders
   nothing is better than a screen that throws on a missing count. */
type MigrationSummary = {
  posts?: number;
  updated?: number;
  media?: number;
  /* Files that did not fit in the request and are being fetched by cron. The
     site is complete without them — what is still arriving is pixels — so this
     is reported as progress rather than as a shortfall. */
  media_queued?: number;
  terms?: number;
  options?: number;
  /* TWO ENGINES ANSWER INTO THIS SHAPE. The entity-level transfer sends a map
     of table name → rows written; the full-site clone's status summary sends
     the counts it has actually landed — `tables`, `rows` and `files` as plain
     numbers. Only the last three are read here, and only to tell "this install
     was written to" from "nothing was touched". */
  tables?: Record<string, number> | number;
  rows?: number;
  files?: number;
  stage?: string;
  percent?: number;
  plugins?: {
    installed?: number;
    activated?: number;
    skipped?: number;
    failed?: { slug?: string; name?: string; reason?: string }[];
    /* Code this edition does not install (WordPress.org package): the owner installs these. */
    manual_install_required?: ManualInstallItem[];
  };
  /* Clone engine: the same list for the whole run (result.install_manually). */
  install_manually?: ManualInstallItem[];
  themes?: {
    manual_install_required?: ManualInstallItem[];
    installed?: number;
    activated?: string;
    /* Whether the theme named in `activated` is one of `installed`. Sent so
       the line below can name that theme and count the others without
       subtracting a one that may not be there — the active theme is often
       already present on the destination and skipped. */
    active_installed?: boolean;
    skipped?: number;
    failed?: { slug?: string; name?: string; reason?: string }[];
  };
  errors?: string[];
};

/* "3 pages, 2 plugins, 1 image" — the migration in one line.
   Counted rather than described, because the one question a user has after a
   transfer is whether their site actually came across, and a number answers it
   where "Migration complete" does not. Zero-valued parts are dropped: naming
   what did NOT arrive reads as a list of failures when it is usually just a
   site that had none of that to begin with. */
const describeMigration = (s: MigrationSummary | null): string => {
  if (!s) return '';
  const plural = (n: number, key: string) => t(key, { count: n });
  const parts: string[] = [];

  const pages = (s.posts ?? 0) + (s.updated ?? 0);
  if (pages) parts.push(plural(pages, 'licence.summary.pages'));

  /* INSTALLED, not installed-plus-skipped. Counting the ones that were already
     here made the headline number agree with itself and disagree with the
     site: a sandbox that arrived with two stock plugins and failed to fetch
     Elementor and WooCommerce reported "2 plugins copied across", which is a
     true sentence about nothing the user cares about and reads as confirmation
     that the plugins came. What arrived is what is counted; what did not is
     named separately, by name. */
  const plugins = s.plugins?.installed ?? 0;
  if (plugins) parts.push(plural(plugins, 'licence.summary.plugins'));

  /* The theme, named rather than counted. "1 theme" is technically what
     happened and tells the user nothing; the NAME is what they recognise as
     the reason the site looks like itself again — and a migration that carried
     the pages onto a stock theme, which is what used to happen, is exactly the
     outcome this line exists to distinguish from. */
  const theme = s.themes?.activated;
  if (theme) parts.push(t('licence.summary.theme', { theme }));

  /* And the wardrobe. A transfer carries every theme the source had installed,
     not just the one it rendered — the one staged for a redesign, the one they
     switched away from, the premium one whose seat cannot be bought twice — and
     a user who does not know that goes looking for them under Appearance and
     concludes the migration dropped them. */
  const spareThemes =
    (s.themes?.installed ?? 0) - (s.themes?.active_installed ? 1 : 0);
  if (spareThemes > 0) parts.push(plural(spareThemes, 'licence.summary.otherThemes'));

  /* The clone engine puts a plain table COUNT in this field; only the
     entity-level transfer's map has a `widgets` entry to read. */
  const widgets = (typeof s.tables === 'object' ? s.tables?.widgets : 0) ?? 0;
  if (widgets) parts.push(plural(widgets, 'licence.summary.widgets'));

  if (s.media) parts.push(plural(s.media, 'licence.summary.images'));

  /* Menus and categories are terms, and a user does not think in terms — but
     they very much notice an empty header. Counted together and called what
     they are seen as. */
  if (s.terms) parts.push(plural(s.terms, 'licence.summary.terms'));

  if (s.options) parts.push(t('licence.summary.siteSettings'));

  return parts.join(', ');
};

/* The media library still coming over cron, said as progress.
   A user who counts the images and finds fewer than the old site had will
   conclude the transfer lost them. It did not — the rows are all here and the
   files land over the next few minutes — but only if somebody says so. */
const describeMediaQueue = (s: MigrationSummary | null): string => {
  const queued = s?.media_queued ?? 0;
  if (!queued) return '';
  return t('licence.summary.mediaQueued', { count: queued });
};

/* The plugins that did NOT make it, named.
   A count cannot be acted on — "2 plugins failed" leaves the user to work out
   which, on a site whose pages are already relying on them. A name can: they
   install it themselves and the page renders. This is the single most useful
   line on the screen when a transfer half-works, and it was the one thing the
   old panel never said. */
const describePluginFailures = (s: MigrationSummary | null): string => {
  const failed = s?.plugins?.failed;
  if (!Array.isArray(failed) || !failed.length) return '';

  const names = failed
    .map((f) => (f && (f.name || f.slug)) || '')
    .filter(Boolean);
  if (!names.length) return '';

  // The reason is the same for all of them far more often than not (the source
  // was unreachable), so it is worth stating once rather than per plugin.
  const reasons = Array.from(new Set(failed.map((f) => f?.reason).filter(Boolean)));
  const shown = names.slice(0, 6).join(', ');
  const rest = names.length > 6 ? ` ${t('licence.pluginFailures.rest', { count: names.length - 6 })}` : '';
  const why = reasons.length === 1 ? ` — ${reasons[0]}` : '';

  return t('licence.pluginFailures', { count: names.length, names: `${shown}${rest}${why}` });
};

/* Plugins and themes the run did not install (the WordPress.org edition copies
   no code): named so the owner can install them, at most six by name. */
const describeManualInstall = (s: MigrationSummary | null): string => {
  if (!s) return '';
  const items = [
    ...(Array.isArray(s.plugins?.manual_install_required) ? s.plugins!.manual_install_required! : []),
    ...(Array.isArray(s.themes?.manual_install_required) ? s.themes!.manual_install_required! : []),
    ...(Array.isArray(s.install_manually) ? s.install_manually : []),
  ];
  const names = Array.from(new Set(items.map((i) => (i && (i.name || i.slug)) || '').filter(Boolean)));
  if (!names.length) return '';
  const shown = names.slice(0, 6).join(', ');
  const rest = names.length > 6 ? ` ${t('licence.pluginFailures.rest', { count: names.length - 6 })}` : '';
  return t('licence.manualInstall', { names: `${shown}${rest}` });
};

/* What /transfer/status reports while an import is running. Every field is
   read defensively: the endpoint is served by whatever plugin build is on the
   site, and one that predates the progress option sends `progress: null`. */
type TransferProgress = {
  stage: string;
  done: number;
  total: number;
  percent: number;
  /* NAMED BY THE SERVER. The map below is kept as a fallback for a build that
     predates these fields, but it cannot be the primary: it was written for the
     entity-level engine's stage names, and the full clone's stages — db_data,
     files_sweep, url_rewrite — are not in it. On a clone every stage therefore
     fell through to the word "Migrating", which was the whole of what the
     screen said for the twenty minutes the database takes. */
  label?: string;
  /* The line that moves while the bar does not: the table being written, the
     count of files landed, the rows rewritten. */
  detail?: string;
  engine?: string;
  /* Which migration this reading belongs to. The never-backwards rule below
     needs it: without it the rule spans runs, and a second attempt inherits the
     first one's high-water mark. */
  run?: string;
};

/* One thing a narrower migration engine cannot carry: the short name of it, and
   the reason. See TransferApi::engineLimits for why it arrives in two halves. */
type EngineLimit = { label: string; detail: string };

/* ACCEPTS BOTH SHAPES, and not out of caution about our own server.
   This list is read from three different endpoints, any of which may be served
   by an older build during a rolling update — and the first version of the
   field was a flat array of full sentences. A plain string is therefore a real
   payload, not a malformed one: it becomes the label, with no detail to
   disclose. Anything else is dropped rather than stringified. */
const toEngineLimits = (raw: unknown): EngineLimit[] => {
  if (!Array.isArray(raw)) return [];
  return raw.flatMap((item): EngineLimit[] => {
    if (typeof item === 'string') {
      return item.trim() ? [{ label: item, detail: '' }] : [];
    }
    if (item && typeof item === 'object') {
      const label = String((item as Record<string, unknown>).label ?? '').trim();
      const detail = String((item as Record<string, unknown>).detail ?? '').trim();
      return label ? [{ label, detail }] : [];
    }
    return [];
  });
};

/**
 * The limited engine's list, in both places it appears.
 *
 * WHY IT IS FOLDED. The first version of this printed five full sentences, and
 * on the stack it is actually for — the SQLite sandbox — that is a fifteen-line
 * block of grey prose sitting between the tab strip and the key field, on a
 * screen whose whole job is "paste this and press the button". It was correct
 * and it was skipped, which makes it worse than shorter and read: a warning
 * nobody finishes is indistinguishable from one that was never shown.
 *
 * So the default state is five short labels — the things themselves, three or
 * four words each, scannable in about a second — and the reasoning is one click
 * away for whoever wants it. Nothing is removed; what changes is which half has
 * to be read before the user can get on.
 *
 * NOT AMBER, and not red. Nothing here has gone wrong: on this stack the
 * shorter list IS what a migration is, and painting it as a failure teaches
 * people to click past the one panel that tells them their user accounts are
 * not coming.
 */
function EngineLimitPanel({
  title, note, limits, open, onToggle, testAttr,
}: {
  title: string;
  note: string;
  limits: EngineLimit[];
  open: boolean;
  onToggle: () => void;
  testAttr: string;
}) {
  /* WHAT THE OPENING ANIMATES TO.
     `height: auto` cannot be transitioned, so the panel measures its own body
     once it is in the DOM and animates to that number. The body renders on the
     same commit the toggle flips — at height 0, so nothing is seen — and the
     effect that follows supplies the height for the transition to run to. One
     frame, and the alternative (a guessed max-height) eases wrong: it spends
     most of the duration travelling through empty space below the content. */
  const { t } = useT();
  const bodyRef = useRef<HTMLDivElement>(null);
  const [bodyHeight, setBodyHeight] = useState(0);

  useEffect(() => {
    if (!open) { setBodyHeight(0); return; }
    /* Re-measured per open rather than cached: the list is different in the two
       places this renders, and a long detail wraps to a different number of
       lines at different widths. */
    setBodyHeight(bodyRef.current?.scrollHeight ?? 0);
  }, [open, limits, note]);

  const count = limits.length;

  return (
    <div style={styles.engineNote} {...{ [testAttr]: '' }}>
      {/* THE WHOLE HEAD IS THE CONTROL.
          It was a title with a 12px "Why?" beside it — a text link the width of
          two words, on a screen where every other target is 44 or 60px tall.
          The row it sat in was already saying "there is more here"; making the
          row itself the button is what that row was for. */}
      <button
        type="button"
        data-styled
        data-onboarding-engine-toggle=""
        onClick={onToggle}
        style={styles.engineNoteHead}
        aria-expanded={open}
      >
        <span style={styles.engineNoteMarkIcon} aria-hidden="true">
          <svg width="15" height="15" viewBox="0 0 16 16" fill="none">
            <circle cx="8" cy="8" r="6.6" stroke="currentColor" strokeWidth="1.3" />
            <path d="M8 4.9v3.6" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round" />
            <circle cx="8" cy="11" r="0.85" fill="currentColor" />
          </svg>
        </span>

        <span style={styles.engineNoteTitle}>{title}</span>

        {/* The count carries the warning while the list is folded away. "Five
            things do not cross" is the fact; which five is the detail, and that
            is what the click is for. */}
        {/* One string, not `{count} things` — the latter is three text nodes,
            and a reader (or a test) looking for "5 things" finds neither. */}
        <span style={styles.engineNoteCount}>
          {t('licence.engine.things', { count })}
        </span>

        <span
          style={{
            ...styles.engineNoteChevron,
            transform: open ? 'rotate(180deg)' : 'rotate(0deg)',
          }}
          aria-hidden="true"
        >
          <svg width="13" height="13" viewBox="0 0 16 16" fill="none">
            <path
              d="M4 6.25 8 10.25l4-4"
              stroke="currentColor"
              strokeWidth="1.5"
              strokeLinecap="round"
              strokeLinejoin="round"
            />
          </svg>
        </span>
      </button>

      {/* The measured region. `overflow: hidden` is what makes the height mean
          anything, and it is dropped the moment the transition would matter
          less than a clipped focus ring — which is never, here, since nothing
          inside is focusable. */}
      <div
        style={{
          ...styles.engineNoteReveal,
          height: bodyHeight,
          opacity: open ? 1 : 0,
        }}
      >
        <div ref={bodyRef} style={styles.engineNoteBodyWrap}>
          {note && <span style={styles.engineNoteBody}>{note}</span>}

          <ul style={styles.engineNoteList}>
            {limits.map((limit, i) => (
              <li
                key={i}
                style={{
                  ...styles.engineNoteItem,
                  /* Each line arrives just after the one above it. 28ms is
                     under the threshold where a stagger reads as a queue and
                     over the one where it reads as nothing — the list assembles
                     rather than appearing, which is the difference between a
                     panel that opened and a panel that was always there. */
                  transitionDelay: open ? `${90 + i * 28}ms` : '0ms',
                  opacity: open ? 1 : 0,
                  transform: open ? 'translateY(0)' : 'translateY(-4px)',
                }}
              >
                {/* The dash is drawn rather than listed: the global reset strips
                    list markers, and five unmarked lines run together into one
                    paragraph — the exact shape this panel exists to avoid. */}
                <span style={styles.engineNoteMark} aria-hidden="true" />
                <span style={styles.engineNoteText}>
                  <span style={styles.engineNoteLabel} title={limit.detail || limit.label}>
                    {limit.label}
                  </span>
                  {limit.detail && (
                    <span style={styles.engineNoteDetail}>{limit.detail}</span>
                  )}
                </span>
              </li>
            ))}
          </ul>
        </div>
      </div>
    </div>
  );
}

/* The stage names the server writes, said in words a person recognises. Kept on
   this side rather than sent as a sentence so the label is one short line at a
   fixed width — the bar's own layout must not move while it fills. */
const STAGE_LABEL_KEY: Record<string, string> = {
  preparing: 'licence.stage.preparing',
  plugins:   'licence.stage.plugins',
  theme:     'licence.stage.theme',
  clearing:  'licence.stage.clearing',
  content:   'licence.stage.content',
  settings:  'licence.stage.settings',
  media:     'licence.stage.media',
  finishing: 'licence.stage.finishing',
  done:      'common.done',
};

/* "Copying pages — 142 of 380". The count is only added where it means whole
   items the user would recognise; "1 of 1" on a stage that is one step reads as
   a bar that has stalled at the beginning. */
const describeStage = (p: TransferProgress | null): string => {
  if (!p) return t('licence.stage.migratingEllipsis');
  /* The server's word first — it is the only party that knows which of the two
     engines is running, and therefore which vocabulary the stage name is in. */
  const stageKey = STAGE_LABEL_KEY[p.stage];
  const label = p.label || (stageKey ? t(stageKey) : '') || t('licence.stage.migrating');
  if (p.total > 1 && (p.stage === 'content' || p.stage === 'plugins' || p.stage === 'media' || p.stage === 'theme')) {
    return t('licence.stage.withCount', {
      label,
      done: Math.min(p.done, p.total).toLocaleString(),
      total: p.total.toLocaleString(),
    });
  }
  return label;
};

/* WHAT IS BEING COPIED RIGHT NOW, on its own line under the bar.
   The bar is deliberately held below 100 until the run is actually over (see
   CloneJob::percent), so on a long stage there can be minutes in which no
   number on screen changes — and a screen that does not change reads as a
   migration that has died, which is how people end up starting a second one on
   top of the first. This is the part that keeps moving. */
const describeDetail = (p: TransferProgress | null): string => {
  if (!p || !p.detail) return '';
  /* Never twice. `describeStage` already appends a count for the legacy
     engine's item stages, and the server sends the same figures as `detail`. */
  return describeStage(p).includes(p.detail) ? '' : p.detail;
};

/* The report's sentence becomes the support ticket's title, and support reads
   tickets in English. The two fallbacks this screen writes itself therefore go
   in English whatever the UI language; a sentence from the server is passed
   through untouched, as before. */
const TICKET_FALLBACK_KEYS = ['licence.outcome.partialFallback', 'licence.outcome.sourceUnreadable'];
function ticketMessage(text: string): string {
  for (const key of TICKET_FALLBACK_KEYS) {
    if (text === t(key)) return translate('en', key);
  }
  return text;
}

/** `onUseEmail`: set by ConnectScreen when this screen was opened from the
    email + code sign-in, which this link goes back to. */
export function LicenseOnboarding({ onUseEmail }: { onUseEmail?: () => void } = {}) {
  const { t } = useT();
  const [licenseKey, setLicenseKey] = useState('');
  const [isValidating, setIsValidating] = useState(false);
  /* How far the import that is running right now has got. Null means the run
     has not reported yet (or cannot), and the bar shows an indeterminate sweep
     rather than a number it would be making up. */
  const [progress, setProgress] = useState<TransferProgress | null>(null);
  /* THE MIGRATION IS NO LONGER IN THE REQUEST THAT STARTED IT.
   *
   * It used to be, and that is what produced the message this whole state
   * exists to stop showing: "Site returned HTTP 504, not JSON — a security
   * plugin or server error is blocking the REST API." Nothing was blocking
   * anything. A migration takes minutes — plugin directories, a theme, a media
   * library, thousands of posts — and no proxy lets a browser hold a request
   * open that long. Nginx cuts it at 60 seconds, Cloudflare at 100. PHP carried
   * on and finished; the browser got the proxy's HTML error page and reported a
   * failure over a migration that had worked.
   *
   * So the server queues the job and answers at once, and this holds what to do
   * when the job — watched through /transfer/status, which this screen was
   * already polling for the bar — reports that it is over:
   *
   *   'summary'  a plain migration: stay here, show what came across, and send
   *              the user to the Connect tab for their account key.
   *   'reload'   a copy or a move, which connected this install as well: drop
   *              into WPOS the way a connect does.
   *
   * Null means nothing is being waited on. */
  const [awaitingJob, setAwaitingJob] = useState<null | 'summary' | 'reload'>(null);
  /* WHERE THE SENTENCES GO NOW. Everything this screen has to SAY — a server
     refusal, what a migration carried, what it could not carry — is raised in
     the bottom-right corner instead of being written into the column between
     the field and the button. The state below is unchanged and still drives the
     screen's behaviour (which button is live, whether the key is re-sendable);
     only the rendering moved. See Toast.tsx for why. */
  const { toasts, push: pushToast, dismiss: dismissToast, clear: clearToasts } = useToasts();
  const [error, setError] = useState('');
  /* The licence landed but the source's pages did not — the one outcome where
     the message under the field is about something already DONE. Without this
     the screen still showed "Activate", so the only thing left to click
     repeated a migration that had already happened, and pasting the key again
     was how people got in: it looked like a fix, but the first paste was what
     connected them. */
  const [connectedWithWarning, setConnectedWithWarning] = useState(false);
  /* A migration that finished. Holds what came across, and its presence is
     what turns this screen into step two: the field is now asking for the
     account key, and the panel above it says why. Never set by a connect — a
     connect reloads into the app and this screen is gone. */
  const [migrated, setMigrated] = useState<{
    summary: MigrationSummary | null;
    warning: string;
    /* NOTHING RAN, as opposed to something that ran and stopped. The panel used
       to have one failure wording — "the migration did not finish… this install
       is part-way through a copy" — and used it for both, so a run the server
       refused before it opened a table told the user that half a site had
       landed on top of theirs. */
    started: boolean;
    /* SUCCESS IS NOT ONE THING. Where the clone cannot run, the migration falls
       back to the entity-level transfer and finishes — with users, comments and
       every plugin-owned table left behind. Reported as a plain "Migration
       finished", that is indistinguishable from a full clone. Empty for the
       clone, which leaves nothing. */
    limits: EngineLimit[];
  } | null>(null);
  /* The user has read the Reconnect tab's refusal and said "connect as a new
     site anyway". It exists because `everActivated` does NOT mean the site is
     still there: an install whose site was REMOVED from the dashboard is
     "returning" with no site key in existence anywhere, and refusing the only
     key it has locks it out of its own account. One extra, deliberate click
     keeps the accident the refusal was written for impossible, without making
     the outcome impossible. */
  const [forceConnect, setForceConnect] = useState(false);
  /* The last answer from the server was a refusal it is willing to be overruled
     on — it could not reach WPOS to check whether this site is still on the
     account, so it fell back to what this install believes (Api.php sends
     `code: 'already_connected_unverified'` for exactly that branch). The
     verdict where the account DID answer "still live" carries no code and is
     final, which is why this is read off the code rather than off the wording of
     the sentence. */
  const [escapableError, setEscapableError] = useState(false);
  /* Set when the refusal was "this site belongs to another workspace": the
     only way forward is support, so the error carries that link. */
  const [ownedElsewhereSupport, setOwnedElsewhereSupport] = useState<string | null>(null);
  /* WHAT IS ALREADY ON THIS INSTALL, read from the server rather than guessed.
   *
   * A full migration drops every table here and deletes the files the source
   * does not have, and the server (Migration\Guard) refuses to start one on a
   * destination that holds anything — unless it is told, in the same request,
   * that the replacement is wanted. This screen had no way to tell it, so the
   * refusal arrived AFTER the licence half had already run: a message reading
   * "confirm the replacement to go ahead" on a screen with nothing on it to
   * confirm with, and a key that had to be pasted a second time to get anywhere
   * at all. This is the answer to that message.
   *
   * Read from /migrate/inspect, which is the same measurement the guard makes,
   * so the box appears for every reason the guard refuses — users, media,
   * plugins — and not only for the pages `localContentCount` counts. Null while
   * it has not answered (or cannot), which is treated as "nothing known": the
   * screen offers the box anyway once the server has refused, so an inspect
   * that fails is a missing warning rather than a dead end. */
  const [replaceInspect, setReplaceInspect] = useState<{
    needsConfirm: boolean;
    reasons: string[];
    /* WHY the full clone cannot run here, and WHAT THE FALLBACK WILL NOT CARRY.
       An unsupported stack does not refuse the migration — Bridge::queue hands
       it to the entity-level engine and it succeeds with less. Said before the
       paste, because that is the only moment the user can still decide to
       migrate somewhere else instead. */
    engineNote: string;
    engineLimits: EngineLimit[];
    /* Whether the CLONE engine can run on this install at all. False on the
       SQLite drop-in every trial sandbox uses, where Bridge::queue hands off to
       the entity-level transfer BEFORE Guard::allow is ever reached — so
       `confirm` decides nothing there, and there is no refusal to answer. */
    engineSupported: boolean;
  } | null>(null);
  /* THE QUESTION, ON SCREEN. Clicking "Migrate site here" on the migrate tab
     opens it; nothing is sent until it is answered. It replaced a checkbox
     under the field, which had two problems this does not: it sat on screen
     before the user had decided anything, so it read as one more form control
     and was ticked the way cookie banners are; and it was withheld on the
     SQLite sandboxes on the grounds that the server's guard never reads the
     flag there — true, and beside the point, because the entity-level
     transfer that runs instead still deletes the pages and posts here. A
     dialog asks at the moment of the click, on every install, and its answer
     is deliberately NOT remembered anywhere — not sessionStorage, not across
     a tab change, not across a second click — because it authorises
     destroying this install and has to be given for the migration actually
     about to run. */
  const [confirmOpen, setConfirmOpen] = useState(false);
  /* THE FAILURE THE USER IS LOOKING AT, kept so it can be reported.
     Set wherever a migration ends badly and cleared when a new attempt starts,
     so the "Report this" control is offered for the run that actually failed
     and never for one two attempts ago. */
  const [reportable, setReportable] = useState<{ message: string; stage: string } | null>(null);
  const [reportOpen, setReportOpen] = useState(false);
  /* Read by the mount auto-focus timer, which fires on a delay and cannot see
     state from the closure it was created in. */
  const dialogOpenRef = useRef(false);
  dialogOpenRef.current = confirmOpen || reportOpen;
  /* The server refused this exact request for `destination_not_empty`. Held
     separately from `replaceInspect` so the box is offered even when the
     inspect call never answered: the refusal itself is proof the destination is
     occupied, and it is the more recent reading of the two. */
  const [serverWantsConfirm, setServerWantsConfirm] = useState(false);
  /* THE SERVER REFUSED FOR SOMETHING THE TICK CANNOT ANSWER.
   *
   * `destination_not_empty` is the local guard asking a question the checkbox
   * exists to answer. `destination_occupied` is the BACKEND refusing before any
   * of that is reached — this install is itself a live site on the account, and
   * the paste would take the address of a WordPress that is currently switched
   * on. Nothing about ticking a box changes that; the answer is to deactivate
   * the occupant in the dashboard.
   *
   * The two arrived on the same screen and the box was offered for both,
   * because it keys off "is there content here" — which is true either way. So
   * the user was asked to consent, in the strongest wording this product uses,
   * to a deletion that was not going to happen, and then refused again for the
   * same reason as before. Held until the field or the tab changes, because
   * both mean the refusal is about a different attempt than the one standing. */
  const [upstreamRefusal, setUpstreamRefusal] = useState(false);
  /* WHAT THE ENGINE THAT JUST TOOK THIS JOB CANNOT CARRY. Captured at queue
     time, where the server states it outright, and used as the fallback when
     the ending arrives from a status endpoint that does not repeat it.

     A ref and not state: the only reader is the poll's closure, and adding it
     to that effect's dependencies would tear down and restart the poll mid-run
     every time it changed. */
  const runLimitsRef = useRef<EngineLimit[]>([]);
  /* THE RUN TOKEN, KEPT THE MOMENT IT IS FIRST SEEN.
     It is the only credential this screen holds that outlives the database
     swap: a clone replaces `wp_users` and `wp_usermeta`, and where the migrated
     site already owned the operator's login they come back under a different
     user id, which is enough to kill every nonce this page was rendered with.
     The poll then answered 403 and the bar froze at the swap — about 35% — on a
     migration that went on to finish.
     So it is remembered while the job is still running (the server withholds it
     once the job is over, where there is nothing left to start) and used both
     to keep reading the progress and to sign the operator back in at the end.
     A ref for the same reason as the limits above: the poll's closure is the
     only reader. */
  const jobTokenRef = useRef<string>('');
  /* Whether the limits panel is showing its reasoning. One flag for both places
     it renders — only one is ever on screen at a time. Not remembered across a
     reload: it is a disclosure, not a setting. */
  const [limitsOpen, setLimitsOpen] = useState(false);
  /* Bumped to re-read /migrate/inspect — after a refusal, where its counts are
     the ones about to be shown next to the box. */
  const [inspectTick, setInspectTick] = useState(0);
  /* Which of the account's two keys the user says they hold, and therefore
     which tab is showing. It changes what this screen ASKS FOR: the field is
     emptied on every change (see the tab strip), so a key meant for one tab is
     never one click from being sent under the other. The backend still routes
     on the key's own prefix, so the mode decides the ask, not the action.
     It exists because "paste your key" gave no clue that moving an existing
     site here — with its chats, connectors and settings — was even possible;
     that was a sentence at the bottom of the screen, below the button, which is
     not where anyone looks for an option. */
  const [mode, setMode] = useState<'connect' | 'move'>(() => {
    // Set by the Settings → License card when one of its actions is clicked, so
    // this screen opens on the tab that was asked for. 'add' is still accepted
    // because an older bundle may have written it before copy-and-move became
    // one thing.
    try {
      const stored = sessionStorage.getItem('ewb-license-mode');
      if (stored === 'add' || stored === 'move') return 'move';
      if (stored === 'connect') return 'connect';
    } catch { /* private mode */ }
    return 'connect';
  });

  /* Arrived from Settings rather than from a site that fell off: the licence is
     still stored and still working, so this screen has to be leaveable. Without
     it, clicking "Migrate a site" to read what it does would strand the user on
     a screen demanding a key. */
  const [deliberate] = useState(() => {
    try { return sessionStorage.getItem('ewb-license-deliberate') === '1'; } catch { return false; }
  });

  const leaveScreen = () => {
    try {
      sessionStorage.removeItem('ewb-license-deliberate');
      sessionStorage.removeItem('ewb-license-mode');
      sessionStorage.removeItem('ewb-license-invalid');
    } catch { /* ignore */ }
    window.location.reload();
  };

  // The mode is consumed on arrival — a reload later should not reopen the tab
  // someone chose minutes ago.
  useEffect(() => {
    try { sessionStorage.removeItem('ewb-license-mode'); } catch { /* ignore */ }
  }, []);
  const inputRef = useRef<HTMLInputElement>(null);
  /* The pasting person's own licence key, collected only alongside a migration
     key. See the field itself for why the migration key cannot supply it. */
  const [memberKey, setMemberKey] = useState('');

  // Returning user — this site activated before but the key was removed/revoked
  // (e.g. removed from the wpos.ai dashboard). PHP sets `everActivated` ('1')
  // the moment a license is ever valid and never clears it on removal, so
  // instead of the brand-new "Welcome" we tell them plainly that their key is
  // gone and how to get back in. (wp_localize_script ships it as a string, so
  // accept '1'/true.)
  const cfg = window.wposConfig ?? window.wpchatNext;
  const isReturning = cfg?.everActivated === '1' || cfg?.everActivated === true;
  /* This install holds a working licence RIGHT NOW — it is on the screen
     deliberately (from Settings), not because anything fell off. It changes
     what the account key means when pasted: not "wrong kind of key" but
     "you are already in", which is the answer the user is actually looking
     for. (PHP ships it as '1'/'0' — wp_localize_script drops booleans.) */
  /* `cfg` was read when the page loaded, and a migration since then has
     cleared this install's licence on the WordPress side. Without the first
     clause the screen went on insisting "This site is already connected" in
     its own subtitle, directly above a panel telling the user to connect it —
     the two halves of one screen contradicting each other, with the stale half
     stated more confidently. */
  const alreadyConnected =
    !migrated && (cfg?.licenseValid === '1' || cfg?.licenseValid === true);
  /* The heading follows the tab, because the tab is the whole decision being
     made here and three screens sharing one title made them look like one
     screen with a toggle nobody read.
     Only the connect tab is ambiguous, and there the title says which of its
     three situations this is: "Time to reconnect" is true only when the licence
     actually went, since someone who came from Settings is connected and
     telling them their work is paused would be alarming and wrong. */
  /* A finished migration outranks all three. The user is not connecting a
     site, reconnecting one, or arriving from Settings — they are one step into
     a two-step job, and the heading is the only thing on screen that can say
     which step. */
  /* "Site license" was a label on a settings row, not a sentence about this
     screen, so it needed a subtitle underneath to say what it meant. Said
     properly it needs nothing: the person came here from Settings, and the one
     fact they came for is that the licence is fine. */
  const connectTitle = migrated
    ? t('licence.title.oneStepLeft')
    : deliberate ? t('licence.title.connected') : isReturning ? t('licence.title.reconnect') : t('licence.title.welcome');
  /* Two jobs, and each one does exactly one thing — which is now literally
     true, where before it was only nearly true.
     "Migrate a site" brings the other site's work here: its pages, its builder
     content, its plugin files, its chats and connectors. It does not connect
     this install and it does not touch the source, which keeps its licence and
     its place in the dashboard. Migrating used to do all three at once, so a
     re-domaining silently spent the licence and un-listed the domain it came
     from — the destructive two thirds of an operation nobody asked for.
     Connecting is the account license key, and it is now the ONLY way any
     install becomes a site. So the two are two steps, in that order — which is
     the other half of why they are no longer offered as a pair of tabs — and a
     migration ends by sending the user back to the first. */
  const isMigrating = mode === 'move';
  const title = isMigrating ? t('licence.migrateASite') : connectTitle;

  /* CHANGING THE QUESTION CLEARS EVERY ANSWER TO THE OLD ONE.
     The two modes take two different keys, so a key typed under one is never
     the answer under the other — leaving it there offered a wrong key
     pre-filled and one click from being sent. Everything else here is of the
     same kind: a refusal about a key this mode does not take, the report of a
     migration whose next step has just been walked away from, and — the one
     that matters — permission to wipe this install, which is given for one
     migration and must not survive a walk to the other side and back. */
  const switchMode = (value: 'connect' | 'move') => {
    if (value === mode) { inputRef.current?.focus(); return; }
    setMode(value);
    setLicenseKey('');
    setMemberKey('');
    setError('');
    setEscapableError(false);
    setOwnedElsewhereSupport(null);
    clearToasts();
    setConnectedWithWarning(false);
    setForceConnect(false);
    setConfirmOpen(false);
    setServerWantsConfirm(false);
    setUpstreamRefusal(false);
    /* Leaving the migrate side un-says "now paste your account key" — the
       panel is an instruction about the field underneath it, and the field has
       just changed question. */
    setMigrated(null);
    inputRef.current?.focus();
  };

  /* ASK THE SERVER WHAT IS HERE, before offering to destroy it.
   *
   * Only on the migrate tab — it is the only tab whose button replaces this
   * install — and only as a read: /migrate/inspect counts and returns, it
   * starts nothing. Its answer decides whether the confirmation box below the
   * field is shown at all, and supplies the sentence next to it, so it runs
   * before anything is pasted rather than after something has been refused.
   *
   * Every failure is swallowed to null. A screen that cannot reach its own REST
   * API has bigger problems than this, and the migration itself will say so;
   * what must not happen is this call turning into an error message about a
   * migration nobody has started yet. */
  useEffect(() => {
    if (!isMigrating) {
      return;
    }

    const config = window.wposConfig ?? window.wpchatNext;
    const restUrl = config?.restUrl;
    const nonce = config?.nonce;
    if (!restUrl || !nonce) return;

    let cancelled = false;

    (async () => {
      try {
        const res = await fetch(`${restUrl}/migrate/inspect`, {
          method: 'GET',
          headers: { 'X-WP-Nonce': nonce },
        });
        if (!res.ok) return;
        const data = await res.json();
        if (cancelled || !data) return;
        setReplaceInspect({
          needsConfirm: Boolean(data.needs_confirm),
          reasons: Array.isArray(data.reasons) ? data.reasons.map(String) : [],
          engineNote: String(data.engine_note ?? ''),
          engineLimits: toEngineLimits(data.engine_limits),
          /* Absent on a plugin that predates the field, which reads as `true`
             — "not known to be unsupported". That keeps the box, which is the
             safe way round: an unnecessary tick costs a click, a missing one
             costs the refusal this screen exists to answer. */
          engineSupported: data.engine_supported !== false,
        });
      } catch {
        /* No answer is not an answer of "empty" — see the state's comment. */
      }
    })();

    return () => { cancelled = true; };
  }, [isMigrating, inspectTick]);

  /* THE SAME QUESTION, ASKED ONCE AND ANSWERED NOW.
   *
   * The effect above keeps `replaceInspect` fresh for the render; this is for
   * the one moment that cannot wait for a render — a refusal has just come back
   * without a `reason` code, and the screen has to decide, before it draws
   * anything, whether that refusal was the guard asking for a confirmation or a
   * genuine failure. The two need opposite things from the user, and getting it
   * wrong is what produced "the migration did not finish" over a migration that
   * had not begun.
   *
   * Deliberately not read from `replaceInspect`: that may be null (the effect
   * failed, or the tab was only just switched to), and null there means "not
   * known", which is exactly the case this exists to resolve. Failure answers
   * false — the caller falls through to the behaviour that was there before. */
  const destinationNeedsConfirm = async (): Promise<boolean> => {
    const config = window.wposConfig ?? window.wpchatNext;
    const restUrl = config?.restUrl;
    const nonce = config?.nonce;
    if (!restUrl || !nonce) return false;

    try {
      const res = await fetch(`${restUrl}/migrate/inspect`, {
        method: 'GET',
        headers: { 'X-WP-Nonce': nonce },
      });
      if (!res.ok) return false;
      const data = await res.json();
      /* `engine_supported: false` is the SQLite drop-in, where Bridge::queue
         hands off before Guard::allow is ever called — there is no confirmation
         to give there, so a refusal cannot be this one. */
      return !!data && data.engine_supported !== false && !!data.needs_confirm;
    } catch {
      return false;
    }
  };

  /* ONE LINE, OR NONE.
     A subtitle earns its place by saying something the heading does not. "Time
     to reconnect" already says the licence went, so repeating it and then
     giving the instruction took two lines to deliver one; "This site is
     connected" is the whole message, so it gets nothing underneath at all —
     the empty string is the deliberate case, and the slot below reserves its
     height either way so the screen does not move.

     Migrating keeps two lines, and they are the two nobody can be asked to
     infer: what it overwrites, and that the source survives. */
  const connectSubtitle = isReturning
    ? t('licence.subtitle.returning')
    : t('licence.subtitle.firstTime');
  const subtitle =
    migrated
      ? t('licence.subtitle.migrated')
      : deliberate && mode === 'connect'
      ? ''
      /* TWO LINES, and it has to be two: the slot below reserves the height of
         two, so a third pushes the field — and with it the whole vertically
         centred column — down by a line on this side only, which is what made
         the two screens sit at different heights. Six words shorter, same two
         facts. */
      : isMigrating
        ? t('licence.subtitle.migrating')
        : connectSubtitle;

  /* Which of the two keys this tab takes, and it is now simply which tab it is.
     Migrating takes the migration key; connecting takes the account key,
     ALWAYS — first time, and coming back after the licence was removed.

     Reconnect used to demand the migration key instead, on the reasoning that
     the account key might register this install as a new, empty site. The
     server does not work that way: /api/license/validate is given the URL, and
     registerSite revives the row already parked at it, chats and all, falling
     back to a fresh site only when there is genuinely nothing there. So the
     account key reconnects when there is something to reconnect and activates
     when there is not, and the screen no longer has to guess which — it stopped
     being able to, the moment a site was removed from the dashboard and the
     migration key it was sending people to fetch no longer existed. */
  const wantsSiteKey = isMigrating;

  /* The tab's own rule, checked here rather than left to the round trip: both
     keys are valid credentials, so the server answering "valid" is not the
     same question as "is this the key you meant". What the server still owns
     is everything only it can know — whether the key exists, which site it
     names, whether that site is already here — and those refusals come back
     verbatim into the same slot. */
  const keyKindProblem = (key: string): string => {
    const isSiteKey = MIGRATION_KEY_RE.test(key);

    /* THE ACCOUNT KEY connects THIS install, and that is the whole of what it
       does. On "Connect a site" that is exactly the ask, so this screen has
       nothing to say about it — first time or returning, it goes to the server,
       which is the only side that can tell a reconnect from an activation.
       On "Migrate a site" it is the wrong key, and it fails in the worst shape
       a success can have: an account key is sent as key_mode 'reconnect'
       whatever tab it was typed into (see handleActivate), so the server's own
       copy/move refusal never fires, this install joins the account as its own
       site, and the screen reports success — under a heading that promised to
       bring ANOTHER site here, which sat exactly where it was. Hence a stop,
       here, with the key that does work named in it. */
    if (!isSiteKey) {
      if (!isMigrating) return '';

      /* Already connected. "That is not a migration key" is true and useless —
         it describes the key rather than the situation, and the situation is
         that this install is fine and the site being migrated is the one that
         needs a key. */
      /* Two sentences, and no more: what is wrong, then where the right key is.
         The long version explained that an account key "does not carry a site",
         which is an argument — nobody reading a red line under a field they have
         just pasted into wants the reasoning, they want the next move. Both
         cases (already connected or not) get the same answer, because from the
         migrate tab they ARE the same: this is the wrong key, and the right one
         is three clicks away in a different product. */
      /* Two lines, and both halves survive the cut: what is wrong, then where
         the right key is. */
      return t('licence.error.wrongKeyMigrate', { path: t(DASHBOARD_PATH_KEY) });
    }

    /* A migration key on "Connect a site". It names a DIFFERENT site, so it
       cannot connect this one. Both ways out are named, because which one is
       meant depends on something only the user knows. */
    if (!isMigrating) {
      return t('licence.error.siteKeyOnConnect');
    }

    return '';
  };

  /* Everything the tab can rule out on its own: the wrong KIND of key, plus a
     string that is not a key at all. Split from keyKindProblem because only
     the kind can be judged mid-typing — see liveProblem. */
  const keyProblem = (key: string): string => {
    if (!key) return isMigrating ? t('licence.error.pasteMigrationKey') : t('licence.error.pasteLicenseKey');
    return keyKindProblem(key) || (KEY_SHAPE_RE.test(key)
      ? ''
      : t('licence.error.notAKey'));
  };

  const trimmedKey = licenseKey.trim();

  /* Shown once what is in the field is actually a migration key — asking "who
     are you" beside an ACCOUNT key would be asking a question that key has
     already answered. */
  const showMemberKey = MIGRATION_KEY_RE.test(trimmedKey);

  /* Judged as they type, but not from the first character: 'WPOS-MIG-' is nine
     characters, so anything shorter cannot be told apart yet and objecting to
     it would just be the field arguing with someone mid-paste. The shape check
     stays out of this pass for the same reason — a half-typed key is short,
     and short is not wrong yet, so it waits for the button. */
  const liveProblem = trimmedKey.length >= 10 ? keyKindProblem(trimmedKey) : '';

  /* An account key that is going to be submitted — allowed by keyKindProblem,
     so `liveProblem` is empty and the button is live. The screen owes the user
     the one thing that is not obvious from the tab they picked: this connects
     the install, it does not bring any other site's work across. A note, not
     an error; nothing here is wrong, it is just not what the tab's heading
     said. */
  const connectsAsNewSite =
    trimmedKey.length >= 10 &&
    !MIGRATION_KEY_RE.test(trimmedKey) &&
    !isMigrating &&
    (!alreadyConnected || forceConnect) &&
    !liveProblem;

  /* An install that has activated before is being told something more: the
     outcome depends on whether its address is still on the account, which is
     the one thing this screen cannot see (registerSite revives a row sitting
     at the same URL, chats and all, and starts a fresh one otherwise). Stated
     as the two outcomes rather than guessing at one. Someone connecting for
     the first time has nothing to lose and does not need any of it. */
  /* Moving a site onto this install REPLACES what is here: every page and post
     is force-deleted past the trash, and what arrives takes their place. Stated
     before the paste, not after, because afterwards there is nothing on screen
     — or in the database — to undo it with. Not a blocker: replacing a site is
     a real thing to want, and the server refuses the cases that are not.

     Said on the migrate tab ALWAYS, and not (as it was) only when this install
     holds a WPOS licence. The deletion was never gated on that — the import
     clears on the shape of the pasted key alone — so an install with real
     WordPress content and no licence got no warning whatever and lost the lot.
     That is the case the feature is FOR, "migrate onto a fresh install", and
     fresh was an assumption nothing checked.

     The count is what makes it land. "Migrating replaces it" is abstract and
     reads as bookkeeping about a licence; "deletes 214 pages and posts" is the
     thing that actually happens, and it is hardest to click through on exactly
     the sites where clicking through is worst. */
  const localContent = Number(cfg?.localContentCount ?? 0) || 0;
  /* No key needed, and no licence state consulted: on this tab that is what the
     button does. It steps aside only for `liveProblem`, where the pasted key is
     the wrong kind and the error under the field is the more useful sentence.
     (`connectsAsNewSite` is not checked — it requires !isMigrating, so it is
     false on this tab by construction.) */
  const migrateReplacesThisSite = isMigrating && !liveProblem;

  /* IS THERE ANYTHING HERE TO LOSE — the same question the server asks, asked
     with whichever of the two readings this screen has.
     /migrate/inspect is the authority when it has answered: it is the guard's
     own measurement, so it sees the user accounts, the media library and the
     installed plugins that `localContentCount` (pages and posts only) cannot.
     Before it answers, a non-zero page count is still proof of occupation, so
     the warning is not withheld while a request is in flight. And a server that
     has already refused for `destination_not_empty` outranks both — it is the
     most recent reading, and it is the one that stopped a real migration.

     RE-READ RATHER THAN CARRIED, and the trade was weighed rather than missed.
     The counts could instead ride back on the refusal itself, straight from the
     measurement the guard refused on — one answer that cannot disagree with
     itself. What that cannot do is say anything at all when the refusal carries
     no counts, which is exactly the case this box exists for; re-reading covers
     it, because the refusal is itself proof the destination is occupied whether
     or not a count came with it.

     What is given up is that single-source property: between the refusal and
     the inspect call the site can change, so the figures shown can differ
     slightly from the ones the guard refused on. In practice that is a post
     appearing mid-decision, and this confirmation is about SCALE — "there is a
     real site here" — rather than an exact tally. Resilience is worth more than
     a consistency that was never load-bearing. */
  /* `migrateReplacesThisSite` and not `isMigrating`, so THE BOX CANNOT OUTLIVE
     THE WARNING IT CONSENTS TO.
     The two used to differ by one term — the warning stood down for
     `liveProblem`, this did not — and the gap was a state the screen could
     actually reach: an account key pasted on the Migrate tab. keyKindProblem
     answers "Wrong key. Migrating needs the other site's WPOS-MIG-… key", so
     the warning goes (keyNote falls through to '' on this tab) and the button
     is disabled. The checkbox stayed. What was left on screen was
     "Yes — replace this install. I understand it cannot be undone." with
     nothing above it saying what would be destroyed and a dead button beside
     it — asking for destructive consent in the one place it means nothing,
     which is the opposite of this screen's whole subject.

     And the clone engine has to be able to run at all. Where it cannot —
     the SQLite drop-in every trial sandbox uses — Bridge::queue hands off to
     the entity-level transfer BEFORE Guard::allow is ever called, so `confirm`
     decides nothing and there is no refusal to pre-empt. Asking anyway would
     put a mandatory "this cannot be undone" tick in front of the destination
     the product is most often pointed at, to authorise a check that is not
     made. `engineSupported` is undefined until /migrate/inspect answers, which
     reads as "not known to be unsupported" and keeps the box — the safe way
     round, and the same way `replaceInspect` being null already falls back. */
  const destinationOccupied =
    migrateReplacesThisSite &&
    replaceInspect?.engineSupported !== false &&
    /* And nothing upstream is refusing for a reason the tick cannot answer —
       see `upstreamRefusal`. Asking for irreversible consent to unblock
       something the consent does not unblock is worse than asking nothing: it
       spends the one warning on this screen that has to keep meaning what it
       says. */
    !upstreamRefusal &&
    (serverWantsConfirm || (replaceInspect ? replaceInspect.needsConfirm : localContent > 0));

  /* What is about to be destroyed, in the server's own words where it gave
     them ("24 posts and pages, 3 user accounts, 50 files in the media
     library"). The page count is the fallback for an inspect that has not
     answered; the last branch is for a refusal arriving without either, where
     saying something vague is better than saying nothing above a checkbox that
     authorises a wipe. */
  /* BOUNDED AT THREE, because the guard counts five things and a real site
     trips all of them: "33 posts and pages, 80 user accounts, 12 comments, 50
     files in the media library, 8 installed plugins" is a paragraph, and a
     paragraph beside a checkbox is read as boilerplate — which is the one thing
     this sentence must not be. Three named items and a count of the rest keeps
     it to a line that is still specific enough to stop somebody. */
  const replaceSummary = replaceInspect?.reasons.length
    ? (() => {
        const all = replaceInspect.reasons;
        const shown = all.slice(0, 3).join(', ');
        return all.length > 3 ? t('licence.replace.andMore', { items: shown, more: all.length - 3 }) : shown;
      })()
    : localContent > 0
      ? t('licence.replace.pagesAndPosts', { count: localContent, n: localContent.toLocaleString() })
      : t('licence.replace.everything');

  /* WHAT THE DIALOG SAYS IS ABOUT TO BE DESTROYED. The server's own list
     where it gave one, the page count where it did not, and the plain truth
     where nothing was measured — a sandbox on SQLite is never inspected, and
     the entity-level transfer still replaces its pages and posts. */
  const confirmMessage = t('licence.confirm.message', { summary: replaceSummary });

  /* Every branch fits the two lines the slot reserves. The count stays — it is
     the whole reason this sentence lands — and what went is the reassurance
     about the source, which the subtitle three lines up already says. */
  const keyNote = migrateReplacesThisSite
    ? destinationOccupied
      /* The server's own list where it gave one — "24 posts and pages, 3 user
         accounts, 50 files in the media library" — because the guard counts
         more than pages, and a warning that names only the pages understates
         what the tick below authorises. */
      ? t('licence.note.deletes', { summary: replaceSummary })
      : alreadyConnected
        ? t('licence.note.replacesConnected')
        : t('licence.note.lands')
    : !connectsAsNewSite
    ? ''
    : isReturning
      ? t('licence.note.rightKeyReturning')
      : t('licence.note.rightKeyFirstTime');

  /* What the slot says when nothing more specific has anything to say. It used
     to say nothing at all: an empty field, an empty message slot, and a button
     in its inactive colours — three blanks in a column, and no sentence
     anywhere naming the one thing that has to happen next. The migrate tab
     already fills the slot from the first render (keyNote is unconditional
     there), so this is the connect and reconnect tabs catching up.

     NOT CLEARED ON THE FIRST KEYSTROKE, which is what it used to do. The slot
     is a FIXED 46px box — deliberately, so the button cannot move out from
     under the cursor — so a hint that leaves before anything replaces it does
     not close the gap, it opens a hole. And on the connect tab it usually has
     nothing to replace it with: `keyNote` is empty until the typed text looks
     like a key, so typing two characters emptied the box and left a visible
     dead band between the field and the button. It stands until keyNote or an
     error has something better, which is exactly what `||` below already
     expresses. */
  /* BUT IT MUST NOT ASSERT AN EMPTY FIELD OVER A FULL ONE. Made
     unconditional, it did: on the Connect tab of an install that already holds
     a licence — the Settings entry point — `connectsAsNewSite` is false, so
     `keyNote` is '', and a complete account key sitting in the field was
     captioned "Paste your license key from your WPOS dashboard". The fix for a
     slot that empties itself is a sentence that stays TRUE while it is filled,
     not one that is always shown.
     So: the standing instruction until something is typed, and a neutral line
     about the button afterwards. Both keep the box at its fixed height, which
     is the property that mattered. */
  const emptyFieldHint = !trimmedKey
    ? t('licence.hint.empty')
    : t('licence.hint.ready');

  /* One sentence for the note half of the slot, whichever of the two it is. */
  const slotNote = keyNote || emptyFieldHint;

  /* The way past a refusal the SERVER sent, and only that one. It is offered
     for a single answer (see `escapableError`): the backend could not reach
     WPOS to check whether this site is still on the account, so it fell back to
     what this install believes — and what this install believes goes stale the
     moment the site is removed from the dashboard. That is precisely when
     someone most needs to paste their account key, so the refusal gets an
     ending rather than being a wall.
     It is no longer offered for anything this screen decided on its own: the
     account key is now accepted on "Connect a site" without argument, so there
     is nothing left here to click past. */
  const canForceConnect =
    !forceConnect &&
    escapableError &&
    trimmedKey.length >= 10 &&
    !MIGRATION_KEY_RE.test(trimmedKey) &&
    !isMigrating;

  /* THE REFUSAL, RAISED IN THE CORNER AND TIED TO THE STATE THAT OWNS IT.
   *
   * `error` still means exactly what it meant when it was a red line under the
   * field: the last answer to the last attempt, cleared the moment the user
   * starts a new one. So the box follows it in both directions — raised when a
   * message arrives, taken down again when the state that raised it is cleared
   * (a keystroke, a tab change, the box being ticked). Without the second half
   * a dismissed-by-nobody error would sit in the corner contradicting a form
   * the user has already corrected.
   *
   * It does not expire on its own (Toast.tsx gives errors `durationMs: 0`): it
   * is the answer to a click somebody is still waiting on. */
  const errorToastRef = useRef<{ text: string; id: number } | null>(null);
  useEffect(() => {
    const shown = errorToastRef.current;
    const text = stripMarkup(error);

    if (!text) {
      if (shown) dismissToast(shown.id);
      errorToastRef.current = null;
      return;
    }
    /* Same sentence, still standing — including the CTA it was raised with.
       A re-render must not restart it. */
    if (shown && shown.text === text) return;
    if (shown) dismissToast(shown.id);

    /* THE WAY OUT OF THE MESSAGE TRAVELS WITH IT. Both of these used to be
       inline links inside the red line, which is why that line had a shorter
       character budget than any other; in the corner the sentence is whole and
       the link is a control under it. */
    const action = ownedElsewhereSupport
      ? {
          label: t('licence.action.contactSupport'),
          onClick: () => window.open(ownedElsewhereSupport, '_blank', 'noopener'),
        }
      : SITE_LIMIT_RE.test(error)
      ? {
          label: t('licence.action.buySite'),
          onClick: () => window.open(BUY_SITE_URL, '_blank', 'noopener'),
        }
      /* A MIGRATION THAT FAILED HAS SOMEWHERE TO GO. Offered only for a
         migration failure, and only where there is a key to file it under —
         see MigrateReport for why the key is the credential. Ranked under
         "Buy a site" because a site limit has a cheaper answer than a ticket,
         and over "Connect anyway" because a run that has already failed is not
         something to force past. */
      : reportable && MIGRATION_KEY_RE.test(licenseKey.trim())
        ? {
            label: t('migrate.report.title'),
            onClick: () => setReportOpen(true),
          }
      : canForceConnect
        ? {
            label: t('licence.action.connectAnyway'),
            onClick: () => {
              setForceConnect(true);
              setError('');
              setEscapableError(false);
              inputRef.current?.focus();
            },
          }
        : undefined;

    errorToastRef.current = {
      text,
      id: pushToast({ variant: 'error', title: text, action }),
    };
  }, [error, canForceConnect, pushToast, dismissToast, reportable, licenseKey, ownedElsewhereSupport, t]);

  /* WHAT THE MIGRATION DID, once, when it lands.
     The panel above the field keeps the part that is an INSTRUCTION — this
     install still needs an account key — and everything that is NEWS about the
     run it just finished is said here instead: it belongs with the other
     answers, not stacked into the middle of a form the user still has to
     fill. */
  const migratedToastRef = useRef(false);
  useEffect(() => {
    if (!migrated) {
      migratedToastRef.current = false;
      return;
    }
    if (migratedToastRef.current) return;
    migratedToastRef.current = true;

    const carried = describeMigration(migrated.summary);
    const title = migrated.warning
      ? migrated.started
        ? t('licence.outcome.didNotFinish')
        : t('licence.outcome.didNotStart')
      : carried
        ? t('licence.outcome.copiedAcross', { carried })
        : t('licence.outcome.finished');

    /* The run's own complaints, in the order somebody chasing them would want
       them: what stopped it, then what it could not install, then what is
       still on its way. Joined into one box rather than three — a stack of
       boxes about a single migration is the same wall of text, moved. */
    const detail = [
      migrated.warning,
      describePluginFailures(migrated.summary),
      describeManualInstall(migrated.summary),
      describeMediaQueue(migrated.summary),
      ...(migrated.summary?.errors || [])
        .filter((e) => !/^Plugin /.test(e) && e !== migrated.warning)
        .slice(0, 2),
    ]
      .filter(Boolean)
      .join(' ');

    /* Reportable exactly when the news is bad. A clean migration has nothing
       to file, and offering to report one is how a product teaches people that
       its success messages are not to be trusted. */
    if (migrated.warning) {
      setReportable({ message: ticketMessage(migrated.warning || title), stage: 'outcome' });
    }

    pushToast({
      variant: migrated.warning ? 'error' : 'success',
      title,
      body: detail || undefined,
      /* A part-finished migration is read before it goes away; a clean one is
         already described by the panel under the tabs. */
      durationMs: migrated.warning ? 0 : 8000,
    });
  }, [migrated, pushToast, t]);

  /* WATCHING THE IMPORT THAT THIS SCREEN'S OWN REQUEST IS RUNNING.
   *
   * A migration is one POST that can take minutes — plugins downloaded, a theme
   * installed, a few thousand posts written, a media library fetched — and for
   * all of those minutes the only thing this screen changed was the word on the
   * button. A screen that does not move is a screen that has crashed, as far as
   * anyone watching it is concerned, and the thing they do about it (reload,
   * paste again) starts a SECOND import over a half-cleared site.
   *
   * So a second, cheap request runs alongside the first: /transfer/status reads
   * the option the import updates as it goes (TransferApi::progress). It is
   * strictly a read — nothing here can fail the migration, and every failure
   * mode (no route on an older plugin, a host that serialises the two requests)
   * simply leaves the bar indeterminate — except a refusal, which is said once
   * and then stops the polling. See the 403 branch in poll().
   *
   * Only on the migrate tab: connecting is a single round trip with nothing to
   * report progress about. */
  useEffect(() => {
    if (!isValidating || !isMigrating) return;

    const config = window.wposConfig ?? window.wpchatNext;
    const base = config?.restUrl;
    if (!base) return;

    let cancelled = false;
    let lastKick = 0;
    /* Refusals in a row while polling WITH a token — see poll(). */
    let tokenRefusals = 0;
    /* ONE READING IN FLIGHT AT A TIME.
       The interval is 1200ms and assumed a status read costs nothing, which is
       true right up until it is not: on the SQLite drop-in every trial sandbox
       uses, a status read DURING the migration was measured at fifteen to
       twenty seconds — the writer holds the database and the reader queues
       behind it. At 1200ms apart that is fifteen requests in flight at once,
       every one of them a PHP worker and an SQLite handle taken from the
       migration they are all waiting on, and all fifteen carrying whatever
       credential the first one was about to learn was wrong. It is why a
       single refused token showed up as a wall of twenty 401s rather than the
       two the drop-the-token rule is written around.
       So a tick that finds the last read still running does nothing. Skipping
       a reading costs at most one bar update; issuing it costs the migration
       a worker. */
    let reading = false;
    let timer: ReturnType<typeof setInterval> | undefined;

    /* THE THIRD WAY THE JOB GETS STARTED.
     *
     * The server dispatches its worker by loopback request and by cron, and on
     * some hosts neither arrives: loopback to one's own hostname is firewalled,
     * and WP-Cron is disabled in favour of a system crontab that runs every
     * fifteen minutes. So the browser starts it too, if it is still queued half
     * a minute in.
     *
     * The response is deliberately thrown away. This request DOES the whole
     * migration and will very likely be cut off at 504 exactly like the old one
     * was — and it no longer matters, because nothing is being read from it.
     * PHP ignores the dropped client and finishes; the ending arrives through
     * the poll below. */
    const kick = (token: string) => {
      const now = Date.now();
      if (!token || now - lastKick < 20000) return;
      lastKick = now;
      /* No nonce, for the reason given in readStatus: a stale one is refused
         above the route and would take the kick down with it — on exactly the
         hosts where the kick is the only thing starting the work. The token in
         the body is this route's credential and always was. */
      fetch(`${base}/transfer/run`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ token }),
        keepalive: true,
      }).catch(() => { /* see above: the answer is not in this request. */ });
    };

    /* One read of the progress, with whichever credential still works.
     *
     * THE SESSION IS NOT ASSUMED TO SURVIVE THE MIGRATION, because it does not
     * always: `db_swap` replaces the users tables in one rename, and an
     * operator whose login already existed on the migrated site comes back
     * under a different user id — which is enough to make every nonce this page
     * was rendered with fail, permanently.
     *
     * So the run token is sent alongside the nonce as soon as this screen has
     * seen one. The server takes either (TransferApi::authorizeStatus), and the
     * token is the one that keeps working, so the bar goes on filling to 100%
     * through a swap that used to freeze it at 35% and put a login box over it. */
    /* NOT `async`, and it is not a style note. An async wrapper around a single
       fetch resolves one microtask later than the fetch itself, and the poll
       re-checks `cancelled` the moment it comes back: that one tick was enough
       for a reading taken before the effect restarted to be thrown away instead
       of drawn. Harmless in a browser, where the polls are 1200ms apart — but
       it is a real reading being dropped for no reason, and the returned
       promise is the fetch's own. */
    const readStatus = (): Promise<Response> => {
      const token = jobTokenRef.current;

      /* A HEADER, NOT A QUERY PARAMETER. The token is live for the length of
         the run, and a URL is written to the access log, handed on in the
         referrer and kept in the browser's history.
         AND THE NONCE IS DROPPED THE MOMENT THERE IS A TOKEN, which is not an
         optimisation — it is the difference between the token working and not.
         WordPress checks the REST nonce in `rest_cookie_check_errors`, at the
         authentication layer, BEFORE any route's permission callback runs: a
         nonce that fails is a 403 for the whole request, and the route never
         gets the chance to say it would have taken the token instead. A request
         carrying no nonce is simply treated as unauthenticated, which is
         exactly what the token is for. */
      const headers: Record<string, string> = {};
      if (token) headers['X-WPOS-Transfer-Token'] = token;
      else if (config?.nonce) headers['X-WP-Nonce'] = config.nonce;

      return fetch(`${base}/transfer/status`, {
        headers,
        cache: 'no-store',
      });
    };

    /* Redeem the sign-in ticket, if this migration left one. See the call site
     * at the end of a finished run for why it exists. */
    const restoreSession = async (): Promise<void> => {
      const token = jobTokenRef.current;
      if (!token) return;

      try {
        /* Nonce-free, and it has to be: the whole point of this call is that
           the session it would be checked against may be gone. See readStatus
           — an unverifiable nonce is a 403 before the route is reached. */
        const res = await fetch(`${base}/transfer/relogin`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ token }),
        });
        if (!res.ok) return;

        const data = await res.json();
        if (!data?.ok || !data?.nonce) return;

        /* IN PLACE, on the object every other request on this screen reads its
           nonce from. Held in a variable instead, the requests that already
           closed over `config` would go on sending the dead one. */
        const live = window.wposConfig ?? window.wpchatNext;
        if (live) live.nonce = String(data.nonce);
      } catch {
        /* A migration that finished is not undone by a sign-in that did not
           happen. The operator signs in by hand, which is where they were
           before any of this existed. */
      }
    };

    const poll = async () => {
      if (reading) return;
      reading = true;
      try {
        const res = await readStatus();
        if (!res.ok || cancelled) {
          /* A REFUSAL IS NOT THE END OF THE READING ANY MORE, and saying it was
             is what this screen used to get wrong. It printed "sign in again
             shortly" and stopped polling — over a migration that was running
             perfectly, whose progress it could have gone on reading with the
             token it already held, and whose ending it was the only thing
             waiting for. The user was left looking at a frozen bar and a
             sentence about their session, which is exactly the state that makes
             somebody reload and paste the key a second time.
             So nothing is said and nothing stops. The next tick a second from
             now carries the token if one has arrived since, and if the refusal
             is something else entirely it costs one silent request. */
          /* UNLESS IT IS THE TOKEN BEING REFUSED. The server takes the token
             only while it names the job on disk; a clone that handed off to
             the entity engine (its record is removed, a legacy job with its
             own token follows), or a job from an earlier attempt, leaves this
             screen sending a token nothing recognises — and since a token
             request carries no nonce, that is a 401 on every tick for ever,
             over a migration that was running perfectly. Two refusals in a
             row and the token is dropped, so the next tick goes back to the
             nonce this session still has. A momentary refusal — the record
             mid-rewrite — costs nothing: the token is re-learned from the
             very next successful read. */
          if (!cancelled && jobTokenRef.current && (res.status === 401 || res.status === 403)) {
            tokenRefusals += 1;
            if (tokenRefusals >= 2) {
              jobTokenRef.current = '';
              tokenRefusals = 0;
            }
          }
          return;
        }
        tokenRefusals = 0;
        const data = await res.json();

        const p = data?.progress;
        if (p && typeof p === 'object') {
          const next: TransferProgress = {
            stage: String(p.stage ?? ''),
            done: Number(p.done) || 0,
            total: Number(p.total) || 0,
            percent: Math.max(0, Math.min(100, Number(p.percent) || 0)),
            label: p.label ? String(p.label) : undefined,
            detail: p.detail ? String(p.detail) : undefined,
            engine: p.engine ? String(p.engine) : undefined,
            run: p.run ? String(p.run) : undefined,
          };
          /* A bar never goes backwards. Two polls can cross on the wire, and a
             stage that reports its own fraction can dip on the boundary —
             either way a bar that retreats reads as a transfer coming undone.

             THE WORDS ARE NOT THE BAR, and holding them back with it was a bug
             of its own making. Keeping the whole previous object kept the
             previous stage name and the previous detail line too, so a poll
             that arrived one percent low froze the caption as well — on a
             migration whose percentage is now deliberately held short of 100
             for minutes at a time, that is every visible thing on the screen
             standing still. Only the number is protected.

             AND THE RULE STOPS AT THE END OF A RUN. It had no notion of which
             migration a reading belonged to, so a second attempt inherited the
             first one's high-water mark: the label came from the new run and
             the percentage from the old one, which is how "Installing themes —
             3 of 3" was drawn at 74% when that stage owns 30–38. A reading from
             a different run is not a lower reading of the same one — it
             replaces it outright. */
          setProgress((prev) =>
            prev && prev.run === next.run && prev.percent > next.percent
              ? { ...next, percent: prev.percent }
              : next,
          );
        }

        const job = data?.job;
        if (!job || typeof job !== 'object') return;

        /* KEPT BEFORE ANYTHING ELSE READS IT, and before the guard below can
           return past it. The server only sends the token while the job is
           queued or running, and this screen needs it after the job is over —
           to sign the operator back in — as well as during, so it is stashed
           the first time it appears and never cleared by a later poll that
           omits it. */
        if (job.token) {
          jobTokenRef.current = String(job.token);
        }

        /* Everything below is the OUTCOME, and it is only read when this screen
           is actually waiting on a queued job. A finished job from an earlier
           migration is still readable for a day, and acting on that would end a
           run that had barely started. */
        if (cancelled || !awaitingJob) return;

        const state = String(job.state ?? '');

        /* RUNNING IS KICKED TOO, and that is the state a lost hand-off leaves
           behind. A clone passes each tick on to the next by posting to itself,
           and on the hosts this fallback exists for that post is exactly what
           does not arrive — so the job does not sit at queued waiting to start,
           it sits at running having stopped. Kicking only queued covered the
           one case the browser was never needed for, and the server issues the
           token for both states for this reason.
           Safe either way: a live worker holds a lock and the kick returns
           immediately, and a dead one's lock is broken on age. */
        if (state === 'queued' || state === 'running') {
          kick(jobTokenRef.current || String(job.token ?? ''));
          return;
        }

        if (state === 'stalled') {
          setError(
            t('licence.error.stalled'),
          );
          setIsValidating(false);
          setAwaitingJob(null);
          return;
        }

        if (state !== 'done' && state !== 'failed') return;

        const ran = job.ran === true;
        const message = String(job.message ?? '');
        const rawSummary = (job.summary ?? null) as MigrationSummary | null;
        const manual = (job.result as { install_manually?: ManualInstallItem[] } | undefined)?.install_manually;
        const summary = rawSummary && Array.isArray(manual) && !rawSummary.install_manually
          ? { ...rawSummary, install_manually: manual }
          : rawSummary;
        /* FINISHED WITH GAPS. The entity engine reports a run that reached the
           end but left part of the site behind (a page of posts the source
           would not send, media that never arrived, plugins that ran out of
           time) as `state: done` plus `partial: true` — `done` so an older
           bundle does not poll for ever, the flag so this one does not show
           it under a green "Copied across". See Transfer\Job::state. */
        const partial = ran && job.partial === true;

        /* SIGNED BACK IN BEFORE THE SCREEN MOVES.
         *
         * A clone replaces the users table, and where the migrated site already
         * had somebody using the operator's login their account has to be
         * recreated under another name — at which point no cookie naming the
         * old one can ever validate again, however much of the session was put
         * back. Reloading there dropped them on the login screen, seconds after
         * being told the migration finished, with the password they had just
         * used no longer matching the name they had just used it under.
         *
         * So the run token redeems the one-time ticket Finalise left behind and
         * this browser comes back as whoever the operator ended up being. The
         * fresh nonce replaces the dead one in place, because the very next
         * thing this screen does on a plain migration is ask the user for
         * another key and send it with that nonce.
         *
         * Silent and non-blocking in every direction: an install with nothing
         * to redeem answers `no_ticket`, an older plugin answers 404, and both
         * mean the session was never lost in the first place. */
        await restoreSession();

        setIsValidating(false);
        setAwaitingJob(null);

        if (awaitingJob === 'reload') {
          /* A copy or a move: this install is connected as well as filled, so
             it goes where a connect goes. A transfer that failed still leaves a
             connected site, and the message says which. */
          if (!ran && message) {
            setError(t('licence.error.connectedPagesNotTransferred', { message }));
            setConnectedWithWarning(true);
            return;
          }
          if (partial) {
            setError(t('licence.error.connectedPartial', { message }));
            setConnectedWithWarning(true);
            return;
          }
          window.location.reload();
          return;
        }

        /* A plain migration. The work landed and this install is still not a
           site — so the screen stays, says what came across, and moves itself
           to the tab that finishes the job. */
        setMigrated({
          summary: ran ? summary : null,
          /* A partial run keeps its summary (what DID arrive is real) and
             carries the server's sentence as the warning, which makes the
             ending an error toast with the report button. The gap sentence is
             also the first entry in summary.errors, so it is dropped there to
             avoid saying it twice. */
          warning: ran ? (partial ? message || t('licence.outcome.partialFallback') : '') : message || t('licence.outcome.sourceUnreadable'),
          /* A QUEUED JOB IS NOT AUTOMATICALLY A JOB THAT WROTE SOMETHING.
             The clone fails at `preparing` for every reason that stops it
             before the first table is created — an unreadable source most of
             all — and `preparing` runs before Finalise::capture and before
             db_schema drops anything.

             THE SERVER ANSWERS THIS NOW, and the counts are only a fallback.
             Reading it from the summary was wrong on the entity engine: those
             three fields are the CLONE's shape, and the entity summary carries
             `tables` as an ARRAY with no rows and no files at all, so every
             count read as 0. A failed entity run — which force-deletes this
             install's posts and terms at its `clearing` stage, less than half
             way through — therefore reported "Nothing on this install was
             changed" over a site it had just emptied. On the engine every trial
             sandbox uses.
             `destructive_started` is the destination's own breadcrumb
             (`wpos_transfer_in_progress`), written immediately before that
             delete and cleared only on success, so it means precisely "past the
             delete, not yet finished". Trusted whenever the server sends it;
             the counts stay for an older plugin that does not. */
          started:
            ran ||
            job.destructive_started === true ||
            (job.destructive_started === undefined &&
              ((Number(summary?.tables) || 0) > 0 ||
                (Number(summary?.rows) || 0) > 0 ||
                (Number(summary?.files) || 0) > 0)),
          /* Which engine ran it, in its own words. Only on a run that
             SUCCEEDED: on a failure the limits are noise beside the reason it
             stopped, and listing what a narrower engine cannot carry under
             "the migration did not finish" reads as five more things that went
             wrong. */
          limits: !ran
            ? []
            : toEngineLimits(job.limits).length
              ? toEngineLimits(job.limits)
              : runLimitsRef.current,
        });
        setMode('connect');
        setLicenseKey('');
        setTimeout(() => inputRef.current?.focus(), 0);
      } catch {
        /* A poll that fails changes nothing: the run is server-side now, and
           the next poll a second from now reads the same option. */
      } finally {
        /* IN A FINALLY, because poll() returns from a dozen places inside the
           try — every outcome branch ends in one. Cleared anywhere else and
           the first refusal would leave the flag set and stop the polling
           dead, which is a worse bug than the one this fixes. */
        reading = false;
      }
    };

    poll();
    timer = setInterval(poll, 1200);
    return () => {
      cancelled = true;
      if (timer) clearInterval(timer);
    };
  }, [isValidating, isMigrating, awaitingJob]);

  // Auto-focus the input on mount
  useEffect(() => {
    // Small delay to ensure the component is fully rendered
    const timer = setTimeout(() => {
      /* UNLESS SOMETHING IS ASKING A QUESTION BY THEN. This fires 100ms after
         mount, and a dialog opened inside that window has already taken focus
         deliberately — onto Cancel, because what it is asking authorises
         emptying this install. Pulling focus back to the field would undo that
         silently and leave Enter pointed at the destructive answer. */
      if (dialogOpenRef.current) return;
      inputRef.current?.focus();
    }, 100);
    return () => clearTimeout(timer);
  }, []);

  /* THE CLICK. Checks the key, and on the migrate tab stops to ask before
     anything is sent — the dialog's Confirm is what calls `submitActivation`.
     The connect tab has nothing to destroy and goes straight through. */
  const handleActivate = () => {
    const trimmedKey = licenseKey.trim();

    /* The tab's rule is a stop, not a note. Nothing is sent, so a key of the
       wrong kind cannot connect, reconnect or move anything while the user is
       still reading the sentence that says it was wrong. */
    const problem = keyProblem(trimmedKey);
    if (problem) {
      setError(problem);
      inputRef.current?.focus();
      return;
    }

    /* The install's own question, asked in the browser so the answer travels
       WITH the request rather than being demanded after the licence half has
       already run. The server checks it again and is the authority — this
       only saves the user from spending that half on a clone that was going
       to be refused, which is the exact dead end this whole flow closes. */
    if (migrateReplacesThisSite) {
      setError('');
      setConfirmOpen(true);
      return;
    }

    void submitActivation(false);
  };

  /* Close the dialog on Yes and send, carrying the consent in the same
     request. */
  const confirmAndMigrate = () => {
    setConfirmOpen(false);
    void submitActivation(true);
  };

  const submitActivation = async (confirmed: boolean) => {
    const trimmedKey = licenseKey.trim();

    setError('');
    setEscapableError(false);
    /* A previous attempt's bar is not this attempt's progress. Cleared here
       rather than on completion so a failed run's last position never seeds the
       next one — the poll below fills it in within about a second. */
    setProgress(null);
    /* Nor a previous attempt's failure. The report control belongs to the run
       the user is looking at, and a stale one would file a ticket about a
       migration that has since been retried. */
    setReportable(null);
    /* And no leftover watch. A previous attempt's job is still readable for a
       day; entering this one still waiting on that one would let the poll
       finish this run with the last one's answer. */
    setAwaitingJob(null);
    /* And no leftover token. A previous attempt's run token names a job
       that this attempt replaces; sent instead of the nonce, it is refused
       on every poll and the new job's token is never read. */
    jobTokenRef.current = '';
    setIsValidating(true);

    try {
      const config = window.wposConfig ?? window.wpchatNext;
      const restUrl = config?.restUrl;
      const nonce = config?.nonce;

      if (!restUrl || !nonce) {
        setError(t('licence.error.config'));
        setIsValidating(false);
        return;
      }

      // ?rest_route= form — WordPress routes it with NO rewrite rules, so it
      // works when the pretty /wp-json/ form 404s (stale rules on a fresh or
      // migrated install, #1171). Config-supplied; derived from adminUrl as a
      // backup for a cached bundle running against an older PHP config.
      const restUrlFallback =
        config?.restUrlFallback ||
        (config?.adminUrl
          ? `${config.adminUrl.replace(/wp-admin\/?$/, '')}?rest_route=/${REST_NS_V1}`
          : '');

      const fetchOpts: RequestInit = {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': nonce,
        },
        /* key_mode only means anything for a site licence key: 'move'
           relocates the site, anything else adds this one carrying a copy of
           its work. Sent on every request so the backend never has to guess. */
        body: JSON.stringify({
          license_key: trimmedKey,
          /* Who is doing this, when the key being pasted cannot say. Sent only
             for a migration key, and empty means "the owner" — which is what
             the backend already falls back to. */
          member_key: showMemberKey ? memberKey.trim() : '',
          /* Only meaningful for a site licence key. 'reconnect' is the strict
             one: plug THIS install back in, and refuse a key that names another
             site rather than bringing it here by accident.
             An ACCOUNT key always goes as 'reconnect', whichever tab it was
             typed into: 'copy' and 'move' are refused outright for one (there
             is no site in it to copy or move), so sending the tab's mode would
             turn a first-time setup into a rejection over a tab the user never
             chose on purpose. */
          /* 'migrate', not 'move'. Same tab, same key, and a different
             promise: bring the work, connect nothing, leave the source alone.
             'move' still exists on the server for a genuine re-domaining —
             it relocates the licence and tombstones the old address — and this
             screen no longer asks for it, because it is not what "migrate" has
             ever meant to the person typing it. */
          key_mode: !MIGRATION_KEY_RE.test(trimmedKey)
            ? 'reconnect'
            : mode === 'move' ? 'migrate' : 'reconnect',
          /* The user has read "this site is already connected" and asked for it
             anyway. PHP holds the same guard off a locally cached licence
             status, which goes stale the moment a site is removed from the
             dashboard — so the deliberate choice has to travel with the
             request or the screen argues with itself. */
          force_connect: forceConnect,
          /* "Yes, replace what is on this install." Only ever true after the
             dialog was answered Yes, which is the only way a migrate-tab
             submit reaches here — so the connect tab sends false and the
             server's guard is left exactly as strict as it was.
             Sent on every request rather than only on the migrate tab: the
             server ignores it for an account key, and a field that appears and
             disappears from the payload is a field somebody eventually forgets
             to send. */
          confirm_replace: confirmed,
        }),
      };

      let response: Response;
      try {
        response = await fetch(`${restUrl}/validate-license`, fetchOpts);
      } catch (fetchErr) {
        // fetch() itself threw — actual network failure, CORS, or mixed content
        const msg = fetchErr instanceof Error ? fetchErr.message : t('licence.error.unknown');
        setError(t('licence.error.unreachable', { msg }));
        setIsValidating(false);
        return;
      }

      // A 404 from the pretty URL is almost always stale rewrite rules, not a
      // firewall. Retry once through the rest_route form; the server also
      // flushes its rewrite rules when reached this way, so the site heals
      // itself for every call after this one. (#1171)
      if (response.status === 404 && restUrlFallback) {
        try {
          response = await fetch(`${restUrlFallback}/validate-license`, fetchOpts);
        } catch {
          // keep the original 404 response — the JSON parse below reports it
        }
      }

      // Try to parse JSON — if this fails, the REST API returned non-JSON (HTML error page, WAF block, PHP fatal error)
      let data: any;
      try {
        data = await response.json();
      } catch (jsonErr) {
        if (response.status === 404) {
          // Both URL forms 404'd — don't blame firewalls; point at the one
          // known fix for stale rewrite rules.
          setError(t('licence.error.rest404'));
        } else {
          setError(t('licence.error.notJson', { status: response.status }));
        }
        setIsValidating(false);
        return;
      }

      if (response.ok && data.valid) {
        // License validated successfully — clear the runtime "license invalid"
        // flag so the post-reload app doesn't briefly re-show this screen before
        // credits_info arrives, then reload to initialize the full chat UI.
        // The reload is needed because:
        // 1. PHP needs to generate a new JWT connection token with the valid license
        // 2. The config object needs to be regenerated with the new token and siteId
        // 3. WebSocket connection requires the fresh token
        try {
          sessionStorage.removeItem('ewb-license-invalid');
          sessionStorage.removeItem('ewb-license-deliberate');
        } catch { /* ignore */ }

        /* The licence landing and the site's pages arriving are two different
           things, and only one of them is guaranteed. A transfer that connected
           but could not read the source has to say so HERE — after the reload
           the screen is gone, and the user is looking at an empty site with no
           idea whether that is the answer or a failure. */
        const content = data.content as
          | {
              ran?: boolean | null;
              queued?: boolean;
              message?: string;
              summary?: MigrationSummary;
              /* Why it did not run, when it did not. Only one value is acted
                 on — 'destination_not_empty', the guard refusing an occupied
                 install — because it is the only refusal the user can answer.
                 See Migration\Guard. */
              reason?: string;
              /* Which engine took the job — 'clone' for the full database copy,
                 'entity' for the narrower fallback — with the reason the clone
                 could not run here and what the fallback will not carry. Sent
                 with the QUEUEING as well as the ending, so the warning is on
                 screen while the bar is still filling. `limits` is unknown
                 rather than typed: the shape changed once already, and
                 toEngineLimits is what decides. */
              engine?: string;
              note?: string;
              limits?: unknown;
            }
          | null
          | undefined;

        /* THE ANSWER IS NOT IN THIS RESPONSE, and that is the fix.
         *
         * `queued` is the server saying the migration has been handed to a
         * worker that runs without a browser attached to it. This request came
         * back in milliseconds instead of holding a connection open for the
         * minutes a real transfer takes — which is what the proxy used to cut
         * off at 504, leaving this screen to report a blocked REST API over a
         * migration that was quietly succeeding underneath it.
         *
         * So nothing is concluded here. The poll above watches the job and
         * finishes the screen when there is something true to say. */
        /* REFUSED BEFORE IT TOUCHED ANYTHING, which is a different outcome from
           every other failure on this screen and has to read like one.
           `destination_not_empty` is the guard saying it did not start: no
           table was dropped, no file deleted, nothing on this install has
           changed. Reported as "the migration did not finish" — the wording for
           a run that stopped part way — it sent people looking for half-copied
           content that does not exist, and offered them no way forward but
           pasting the key again into the same refusal.
           So this branch does the one thing the screen was missing: it asks
           the question, with what the server just counted, and leaves the key
           in the field so the second attempt is one click. */
        /* AND NOT ON `reason` ALONE.
           The code is the good signal and the server sends it, but it is the
           NEWEST field in this exchange: an install running a build from before
           it existed answers the identical refusal with `ran:false` and prose,
           and the settings-panel path omitted it entirely for longer still.
           Keyed only on the code, this branch simply did not fire on those —
           the refusal fell through to `connected === false` below, which
           announced a half-finished migration and moved the user to the Connect
           tab, away from the one control that answers it.
           So when the code is missing, the destination is asked directly. A
           probe that cannot answer changes nothing. */
        const refusedByGuard =
          !!content && content.ran === false && !content.queued &&
          (content.reason === 'destination_not_empty' ||
            (!content.reason && (await destinationNeedsConfirm())));

        if (refusedByGuard) {
          setServerWantsConfirm(true);
          /* Re-read the counts. The message the server sent has them, but as
             prose inside a sentence; /migrate/inspect returns the same numbers
             as a list the box can lay out itself. */
          setInspectTick((n) => n + 1);
          setError(content?.message || t('licence.error.needsConfirm'));
          setIsValidating(false);
          /* The key is NOT cleared and the tab is NOT changed: the user is
             still doing the thing they started, and the only thing that was
             missing is the answer to a question nobody had asked them yet. So
             the question is put straight back on screen. */
          setConfirmOpen(true);
          return;
        }

        if (content?.queued) {
          runLimitsRef.current = toEngineLimits(content.limits);
          setAwaitingJob(data.connected === false ? 'summary' : 'reload');
          /* isValidating stays on: the button is still "Migrating…", the bar is
             still filling, and the screen is still doing the thing it says. */
          return;
        }
        /* A MIGRATION IS NOT AN ARRIVAL.
           `connected: false` is the server saying the work landed and this
           install is still not a site. Reloading here would drop the user into
           the licence screen again with no explanation of why, having just been
           told they succeeded — so the screen stays put, says what came across,
           and moves itself to the tab that finishes the job. */
        if (data.connected === false) {
          setMigrated({
            summary: content?.summary ?? null,
            warning: content && content.ran === false ? (content.message || '') : '',
            /* `queued` is the only proof a worker was ever handed the job.
               Without it nothing opened a table here, whatever the reason — so
               the panel must not describe this install as part-way through a
               copy. */
            started: !!content?.queued,
            /* A run that came back complete in this same request — the legacy
               engine's synchronous path. */
            limits: content?.ran === true ? toEngineLimits(content.limits) : [],
          });
          setMode('connect');
          setLicenseKey('');
          setIsValidating(false);
          // The account key is what goes in next, so put the cursor there.
          setTimeout(() => inputRef.current?.focus(), 0);
          return;
        }

        if (content && content.ran === false && content.message) {
          setError(t('licence.error.connectedPagesNotTransferred', { message: content.message }));
          /* The button becomes the way in rather than a second attempt — see
             connectedWithWarning. Everything else on this screen already
             happened; only the pages are missing. */
          setConnectedWithWarning(true);
          setIsValidating(false);
          return;
        }

        window.location.reload();
      } else {
        // Show the error message from the backend
        const message = data.message || data.data?.message || t('licence.error.invalidKey');
        setError(message);
        /* THE BACKEND SAID NO, AND THE CHECKBOX IS NOT THE ANSWER.
           Everything that reaches this branch was refused before the local
           guard was consulted at all — an occupied destination, a plan cap, a
           key of the wrong kind — so whatever the tick would authorise is not
           what is standing in the way. See `upstreamRefusal`. */
        setUpstreamRefusal(true);
        /* Only this one refusal gets an ending — see canForceConnect. */
        setEscapableError((data.code || data.data?.code) === 'already_connected_unverified');
        setOwnedElsewhereSupport((data.code || data.data?.code) === SITE_OWNED_ELSEWHERE
          ? ownedElsewhereSupportUrl(data.supportUrl)
          : null);
        setIsValidating(false);
        inputRef.current?.focus();
        inputRef.current?.select();
      }
    } catch (err) {
      // Unexpected error — should not normally happen
      const msg = err instanceof Error ? err.message : t('licence.error.unknown');
      setError(t('licence.error.unexpected', { msg }));
      setIsValidating(false);
    }
  };

  const handleKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'Enter' && !isValidating) {
      e.preventDefault();
      handleActivate();
    }
  };

  const handlePaste = (e: React.ClipboardEvent<HTMLInputElement>) => {
    // Clear any previous error when user pastes a new key
    if (error) setError('');
    if (escapableError) setEscapableError(false);
    if (connectedWithWarning) setConnectedWithWarning(false);
    if (forceConnect) setForceConnect(false);

    // Allow the paste to complete naturally, then trim
    setTimeout(() => {
      if (inputRef.current) {
        setLicenseKey(inputRef.current.value.trim());
      }
    }, 0);
  };

  return (
    <>
    {/* Every answer this screen gives, in the corner — errors that stay until
        they are read, outcomes that take themselves away. Rendered as a sibling
        of the panel and portalled onto the body from there, so a box is never
        inside the column it is commenting on. */}
    <ToastStack toasts={toasts} onDismiss={dismissToast} />

    {/* `thin-scrollbar` (globals.css) hides the native bar on both engines —
        the screen scrolls, nothing paints a grey track down the side of a
        centred, otherwise chromeless panel. */}
    <div className="thin-scrollbar" style={styles.container}>
      <div style={styles.content}>
        {/* Title — Figma 5252:23348 ("Welcome", or "Welcome back" for returning) */}
        <h1 style={styles.title}>{title}</h1>

        {/* Subtitle — Figma 5252:23390.
            Only when there is one. A state whose heading says the whole thing
            gets no empty box under it holding space for a sentence that is not
            coming — the h1 carries its own bottom margin instead, so the gap
            below the heading is the same either way. See `subtitle`. */}
        {subtitle && <p style={styles.subtitle}>{subtitle}</p>}

        {/* Step two, and the reason this screen did not just reload.
            A migration succeeded, nothing is connected yet, and the field below
            has quietly become a different question. Said here, above it, rather
            than left to the placeholder — a user who has just been told
            "success" and finds the same form waiting reads it as a failure. */}
        {migrated && (
          <div style={styles.migrated} role="status">
            {/* A FAILED JOB REACHES THIS SCREEN TOO — `state === 'failed'`
                falls through to the same handler as `done`, because a run that
                stopped part way has still written to this install and the user
                has to be told what is here. What it must NOT do is claim it
                finished. Announcing "Migration finished." above an error saying
                it stopped sends the user off to look for content that was never
                copied, and to read its absence as a second bug. */}
            {/* THREE OUTCOMES, NOT TWO, and the third is the common one.
                "Did not finish" was being said over every failure, including
                the ones the server refused or abandoned before it opened a
                single table — a run that never started being reported as a
                site half replaced. `started` is what separates them.

                THE HEADLINE ITSELF NOW LIVES IN THE CORNER, with the rest of
                what the run had to report (see the `migrated` effect above).
                What stays here is the half that is an INSTRUCTION rather than
                news — this install is not a site yet and the field underneath
                has changed question — because that has to be readable for as
                long as the field is on screen, which is longer than any
                message should be. */}
            {/* WHAT HAPPENED, and only that. "Paste your account license key"
                is the subtitle's line now and the button's after it, so saying
                it a third time here left three sentences competing to be the
                instruction. Each of these is the one fact the heading cannot
                carry: what state this install was left in. */}
            <span style={styles.migratedBody}>
              {migrated.warning && !migrated.started ? (
                <>
                  {t('licence.migrated.nothingChanged')}
                </>
              ) : migrated.warning ? (
                <>
                  {t('licence.migrated.partial')}
                </>
              ) : (
                <>
                  {t('licence.migrated.untouched')}
                </>
              )}
            </span>

            {/* WHAT WENT WRONG, WHAT COULD NOT BE INSTALLED AND WHAT IS STILL
                COMING all used to be stacked here, one span each, under a
                headline — five or six lines of report wedged between the tab
                strip and the field, in a column 432px wide. They are one box in
                the corner now, raised by the `migrated` effect above, where the
                text has room and an error stays up until it is dismissed.

                The one thing that did NOT move is the engine's list below: it
                is a disclosure with a control, not a sentence. */}

            {/* "IT SUCCEEDED, AND HERE IS WHAT IT COULD NOT CARRY."
                Only on a run that finished, and only when a narrower engine ran
                it — the full clone sends an empty list. This is the other half
                of the note above the field: that one is a decision, this one is
                the answer the user needs three minutes later when they go
                looking for their user accounts. */}
            {migrated.limits.length > 0 && (
              <EngineLimitPanel
                title={t('licence.engine.didNotCross')}
                note=""
                limits={migrated.limits}
                open={limitsOpen}
                onToggle={() => setLimitsOpen((v) => !v)}
                testAttr="data-onboarding-engine-limits"
              />
            )}

          </div>
        )}

        {/* License Input — Figma 5252:23368 (60×432, B5-DM, B6-DM stroke, r12) */}
        <div style={styles.inputWrapper}>
          <input
            ref={inputRef}
            type="text"
            value={licenseKey}
            onChange={(e) => {
              setLicenseKey(e.target.value);
              if (error) setError('');
              if (escapableError) setEscapableError(false);
              if (ownedElsewhereSupport) setOwnedElsewhereSupport(null);
              if (connectedWithWarning) setConnectedWithWarning(false);
              /* A different key is a different attempt, and the refusal
                 standing was about the last one. */
              if (upstreamRefusal) setUpstreamRefusal(false);
              /* A different key is a different decision — the override was
                 granted for the one that was in the field when it was read. */
              if (forceConnect) setForceConnect(false);
            }}
            onKeyDown={handleKeyDown}
            onPaste={handlePaste}
            /* The placeholder shows the key the tab actually takes — Reconnect
               asks for this site's own key, not the account one. */
            placeholder={wantsSiteKey ? 'WPOS-MIG-XXXXXXXX-XXXXXXXX-…' : 'XXXX-XXXX-XXXX-XXXX-XXXX'}
            disabled={isValidating}
            autoComplete="off"
            autoCorrect="off"
            autoCapitalize="off"
            spellCheck={false}
            dir="ltr"
            data-onboarding-input=""
            style={{
              ...styles.input,
              opacity: isValidating ? 0.5 : 1,
              cursor: isValidating ? 'not-allowed' : 'text',
            }}
          />
        </div>

        {/* WHO is bringing this site here.
​
            Only for a migration key, and only because that key cannot answer
            it: there is ONE per site, and the owner, the agency manager and the
            operator all copy the same string from their dashboards. Without
            this the site can only be keyed to the account owner — so an
            operator moved a site and then watched it spend the agency's pool
            and show the agency's balance instead of their own allowance.

            Optional, and said so on the field: an owner has nothing to add here
            and leaving it blank keeps the previous behaviour exactly. */}
        {showMemberKey && (
          <div style={{ ...styles.inputWrapper, marginTop: 12 }}>
            <input
              type="text"
              value={memberKey}
              onChange={(e) => {
                setMemberKey(e.target.value);
                if (error) setError('');
              }}
              onKeyDown={handleKeyDown}
              /* SHORT ENOUGH TO FIT. An input clips its placeholder with no
                 ellipsis and no way to scroll it, so the long version ended
                 mid-word — "…leave blank if you are the" — which reads as a
                 broken string rather than as a truncated one. The condition it
                 was trying to state is the whole subject of the note directly
                 underneath; the field only has to say that it is optional. */
              placeholder={t('licence.memberKey.placeholder')}
              disabled={isValidating}
              autoComplete="off"
              autoCorrect="off"
              autoCapitalize="off"
              spellCheck={false}
              style={{
                ...styles.input,
                opacity: isValidating ? 0.5 : 1,
                cursor: isValidating ? 'not-allowed' : 'text',
              }}
            />
            {/* SUBORDINATE TO THE FIELD IT EXPLAINS, not a peer of the slot
                note below it. Both were `styles.note` — same size, same colour,
                same centring — so the two sentences read as one four-line grey
                paragraph with an unexplained gap through the middle of it, and
                neither one was clearly attached to anything. Tied to the input
                above with a small margin and set one step down. */}
            <p style={styles.fieldNote}>
              {t('licence.memberKey.note')}
            </p>
          </div>
        )}

        {/* ONE SLOT, ONE HEIGHT, WHATEVER IS IN IT.
            It is what stops the button moving out from under the cursor
            between the tab being clicked and a key being typed — two moments
            when something else on the screen is already asking for attention.

            WHAT IS NO LONGER IN IT: the server's answer. `error` — a refusal, a
            WAF's block page, a PHP fatal arriving verbatim — is raised in the
            corner now (see the `error` effect above), along with the links out
            of it. That line was red, it was capped at two lines so it could not
            move the button, and that cap is the only reason the "buy site" link
            ever needed a shorter character budget to sit beside. None of those
            constraints exist in a box that has the corner to itself.

            WHAT IS STILL IN IT: the two sentences that are about the FIELD
            rather than about an attempt — what the pasted key will do, and the
            tab's own rule caught while typing. Neither is an outcome, so
            neither is an alarm; `liveProblem` is the reason the button beside
            it is held shut, not a report that something went wrong. And raising
            one of these in the corner would mean a box per keystroke. */}
        <div style={styles.messageSlot}>
        {(liveProblem || slotNote) && (
          /* ONE COLOUR IN THIS SLOT, WHATEVER THE SENTENCE SAYS.
             The destructive version of this note used to be set in the alarm
             red, which put a red paragraph, a red consent label and a red error
             on the same 432px column — three different things shouting in the
             same voice, and none of them the one the user had to act on. The
             count in the sentence is what carries the weight; the tick below it
             is what carries the decision. */
          <p style={styles.note} title={stripMarkup(liveProblem || slotNote)}>
            {shorten(liveProblem || slotNote, NOTE_MAX_CHARS)}
          </p>
        )}
        </div>

        {/* Activate Button — Figma 5252:23392 (60×432, r12).
            Two states (no hover treatment):
              • Inactive — empty input: G0-DM bg + B7-DM text (Figma default)
              • Active   — input has content (paste/typed): G3-DM bg + B3-DM text
            Both colors come from globals.css `!important` rules keyed off
            `data-active` so WP-admin button styles can't overrun them. */}
        <button
          onClick={connectedWithWarning ? () => window.location.reload() : handleActivate}
          /* Held shut while the field holds the wrong kind of key, so the
             refusal above it is a state of the screen rather than something
             that only happens after a click. Never held shut once the licence
             has landed — then it is the door, not the attempt.

             An EMPTY field is deliberately not in that list any more. Disabled
             is the right state for "this key is wrong", because the sentence
             saying so is already on screen; it was the wrong state for "no key
             yet", where nothing was on screen and the click did nothing at all
             — a dead button and no explanation anywhere. Now the click lands,
             keyProblem() answers 'Paste your license key.' and the field takes
             focus. */
          disabled={isValidating || (!connectedWithWarning && liveProblem !== '')}
          data-onboarding-btn=""
          data-active={
            connectedWithWarning || (trimmedKey.length > 0 && !liveProblem)
              ? 'true'
              : 'false'
          }
          data-styled
          style={{
            ...styles.button,
            opacity: isValidating ? 0.7 : 1,
            /* Pointer whenever the click does something — which now includes
               the empty field, where what it does is say what is missing. */
            cursor: isValidating
              ? 'not-allowed'
              : connectedWithWarning || !liveProblem
              ? 'pointer'
              : 'default',
          }}
        >
          {/* The button spins while it waits, and it is the only "working"
              signal the CONNECT tab has — that request has no stages to report
              and no bar under it, so without this the screen is once again a
              still image for however long the server takes. On the migrate tab
              it doubles up with the bar below, deliberately: the spinner says
              "this button is busy", the bar says "and here is how far". */}
          {isValidating && (
            <span data-onboarding-btn-spinner="" style={styles.buttonSpinner} aria-hidden="true" />
          )}
          {connectedWithWarning
            ? t('licence.button.continue')
            : isValidating
            ? (connectsAsNewSite ? t('licence.button.connecting') : isMigrating ? t('licence.stage.migratingEllipsis') : t('licence.button.activating'))
            /* Says what the pasted key does, not what the tab is called — the
               account key connects this install however it got here. */
            : (connectsAsNewSite ? t('licence.button.connectSite') : isMigrating ? t('licence.button.migrateHere') : t('licence.button.activate'))}
        </button>

        {/* THE BAR, and it stands exactly where the hint below it stands.
            Both occupy the same reserved 36px under the button, so the moment a
            migration starts nothing on the screen moves — the hint is replaced
            in place by the thing that is now worth looking at. (The hint says
            where to find a key, which is advice for someone who has not pasted
            one yet; during a run it is answering a question nobody has.) */}
        {isValidating && isMigrating ? (
          <div
            style={styles.progressSlot}
            role="progressbar"
            aria-label={t('licence.progress.aria')}
            aria-valuemin={0}
            aria-valuemax={100}
            /* Omitted while indeterminate, which is what tells a screen reader
               "running, position unknown" rather than "stuck at zero". */
            aria-valuenow={progress ? progress.percent : undefined}
            aria-valuetext={describeStage(progress)}
          >
            <div style={styles.progressLabelRow}>
              <span style={styles.progressLabel}>{describeStage(progress)}</span>
              {/* Just the figure — "26%". The "out of 100%" it briefly carried
                  said nothing a percent sign does not already say, and cost the
                  row two thirds of its width to say it.
                  Shown from the first frame, including before any poll has
                  landed, where it reads 0%: a number that only appeared once
                  the server answered left the bar captioned by nothing for its
                  first second, which is the second the user watches hardest. */}
              <span style={styles.progressPercent}>{progress ? progress.percent : 0}%</span>
            </div>
            <div style={styles.progressTrack}>
              <div
                data-onboarding-progress-fill=""
                /* No percentage to fill to yet: the CSS animation sweeps a
                   short bar across the track, which says "working" without
                   claiming a position. */
                data-indeterminate={progress ? 'false' : 'true'}
                style={{
                  ...styles.progressFill,
                  ...(progress
                    ? { width: `${progress.percent}%` }
                    : styles.progressFillIndeterminate),
                }}
              />
            </div>
            {/* UNDER THE BAR, and the only thing on this screen guaranteed to
                keep changing. The percentage is now held one short of 100 until
                the run is genuinely over — it used to saturate on an estimate
                and sit at 100 with tables still being written — so the number
                can be still for minutes at a time on a long stage. This says
                which table, which file, how many rows, and it moves. */}
            {describeDetail(progress) && (
              <span style={styles.progressDetail} data-onboarding-progress-detail="">
                {describeDetail(progress)}
              </span>
            )}
          </div>
        ) : (
          /* Where the key in the field is found. One line each: the second
             sentence the migrate side used to carry ("pages and snippets stay
             on their own site") is the subtitle's job, and was being made
             twice on one screen. */
          <p style={styles.migrationHint}>
            {!isMigrating
              /* One line, like the migrate side's. It ran to two, and the
                 second was the word "site." on its own under a full one. */
              ? t('licence.hint.connectWhere')
              : t('licence.hint.migrateWhere')}
          </p>
        )}

        {/* Reached from the email + code sign-in: the way back to it. */}
        {onUseEmail && !isValidating && (
          <button
            type="button"
            data-styled
            data-license-use-email=""
            onClick={onUseEmail}
            style={styles.backLink}
          >
            {t('emailLogin.useEmailInstead')}
          </button>
        )}

        {/* Came from Settings, so the licence still works and there is
            something to go back TO. */}
        {deliberate && (
          <button
            type="button"
            data-styled
            data-license-back=""
            onClick={leaveScreen}
            style={styles.backLink}
          >
            {t('licence.backToWpos')}
          </button>
        )}

        {/* Help text — Figma 5252:23388 */}
        <p style={styles.helpText}>
          {t('licence.help.noKey')}{' '}
          <a
            href="https://app.wpos.ai/dashboard"
            target="_blank"
            rel="noopener noreferrer"
            style={styles.helpLink}
          >
            wpos.ai
          </a>
        </p>

        {/* THE NARROWER ENGINE, NAMED BEFORE IT RUNS — and now named LAST.
            Where the full clone cannot work — the SQLite drop-in every WPOS
            trial sandbox uses — the migration is not refused: Bridge::queue
            hands it to the entity-level transfer and it succeeds, carrying
            less. Nothing said so. The user watched an ordinary progress bar,
            was told the migration finished, and then found no user accounts, no
            comments and a plugin's own tables simply absent — with the only
            available reading being that the migration was broken.

            It sat between the field and the button, which is the strongest
            position on the screen, and it is not the strongest thing on it: the
            key goes in the field and the migration starts at the button, and a
            folded panel wedged between the two put a closed box in the middle
            of that line. At the foot of the column it is where a footnote
            belongs and still on screen the whole time, which is all it needs
            to be — the fact travels in the row itself ("3 things"), so nothing
            about moving it hides anything. Before the paste it is still a
            decision: migrate onto a MySQL install instead, or accept the
            shorter list. */}
        {isMigrating && replaceInspect?.engineSupported === false && (
          <EngineLimitPanel
            title={t('licence.engine.limited')}
            note={replaceInspect.engineNote}
            limits={replaceInspect.engineLimits}
            open={limitsOpen}
            onToggle={() => setLimitsOpen((v) => !v)}
            testAttr="data-onboarding-engine-note"
          />
        )}
      </div>
    </div>

    {/* ONE DOOR, IN THE CORNER — not two tabs in the middle.
        A segmented control is for two things of equal standing, chosen between
        every time. These are not that: connecting is what nearly everybody
        arriving here is doing, and migrating is the occasional second job. The
        strip spent the widest control on the screen asking a question that
        already had an answer, and gave "Migrate a site" — which permanently
        replaces every page, file and setting on this install — the same weight
        as the thing the screen is for.

        Out of the column entirely now, so it takes nothing from the centre and
        pushes nothing down: a sibling of the scrolling panel rather than a
        child of it, which is what keeps it in the corner instead of scrolling
        away with a tall migration screen. `styles.container` is `inset: 0`
        under the same positioned ancestor, so both share one coordinate space.

        Big enough to be an obvious second door — 44px, fully round, its own
        label's width — and quiet enough that the Activate button in the middle
        is still plainly the first one. */}
    <div style={styles.cornerSlot}>
      <button
        type="button"
        data-styled
        /* The colours come from globals.css `!important` rules keyed off this
           attribute, not from the inline styles: WP admin's
           `button { background: none !important }` strips any inline fill and
           the `button[data-styled] { color: inherit }` reset takes the text
           colour. */
        data-onboarding-mode=""
        onClick={() => switchMode(isMigrating ? 'connect' : 'move')}
        style={styles.modeBtn}
      >
        {isMigrating ? (
          <>
            <svg width="15" height="15" viewBox="0 0 16 16" fill="none" aria-hidden="true">
              <path
                d="M9.75 3.5 5.25 8l4.5 4.5"
                stroke="currentColor"
                strokeWidth="1.4"
                strokeLinecap="round"
                strokeLinejoin="round"
              />
            </svg>
            {t('licence.connectASite')}
          </>
        ) : (
          <>
            {/* Two arrows passing — content coming here from somewhere else,
                which is the whole of what migrating is. */}
            <svg width="15" height="15" viewBox="0 0 16 16" fill="none" aria-hidden="true">
              <path
                d="M2.75 5.5h10.5M10.25 2.5l3 3-3 3"
                stroke="currentColor"
                strokeWidth="1.4"
                strokeLinecap="round"
                strokeLinejoin="round"
              />
              <path
                d="M13.25 10.5H2.75M5.75 7.5l-3 3 3 3"
                stroke="currentColor"
                strokeWidth="1.4"
                strokeLinecap="round"
                strokeLinejoin="round"
              />
            </svg>
            {t('licence.migrateASite')}
          </>
        )}
      </button>
    </div>

    {/* THE QUESTION, asked on the click and answered before anything is
        sent. See MigrateConfirm for why it is its own component rather than
        the `modals/` one every other screen uses: this one renders on the WP
        admin page, outside the app root, where Tailwind classes and the root's
        style resets do not reach. */}
    {/* AND THE WAY TO TELL SOMEBODY, when it went wrong. Opened from the
        failure toast's own action, so the report is one click from the
        sentence explaining what broke. */}
    {reportOpen && (
      <MigrateReport
        migrationKey={licenseKey.trim()}
        apiUrl={(window.wposConfig ?? window.wpchatNext)?.apiUrl || ''}
        failureMessage={reportable?.message || ''}
        diagnostics={{
          stage: reportable?.stage || '',
          engine: replaceInspect?.engineSupported === false ? 'entity' : 'clone',
          engineNote: replaceInspect?.engineNote || '',
          progress: progress || null,
          summary: migrated?.summary || null,
          destructiveStarted: !!migrated?.started,
          /* Read off the window rather than the typed config: the plugin's
             version is emitted by PHP but is not on the shared config type, and
             a report is not worth widening that for. */
          pluginVersion: String((window as unknown as Record<string, { pluginVersion?: unknown }>).wposConfig?.pluginVersion ?? ''),
          mode,
        }}
        onClose={() => setReportOpen(false)}
      />
    )}

    {confirmOpen && (
      <MigrateConfirm
        title={t('licence.confirm.title')}
        message={confirmMessage}
        note={t('licence.confirm.note')}
        confirmLabel={t('licence.confirm.yes')}
        cancelLabel={t('common.cancel')}
        busy={isValidating}
        onConfirm={confirmAndMigrate}
        onCancel={() => setConfirmOpen(false)}
      />
    )}
    </>
  );
}

/**
 * Styles — pixel-perfect from Figma node 5252:23315 ("Chat > Welcome").
 * Inline styles avoid clashes with WP admin's global resets.
 */
const styles: Record<string, React.CSSProperties> = {
  container: {
    position: 'absolute',
    inset: 0,
    display: 'flex',
    flexDirection: 'column',
    alignItems: 'center',
    /* SCROLLS WHEN IT HAS TO, CENTRED WHEN IT DOESN'T.
       This screen is short on the connect tab and tall on the migration one —
       a finished-migration notice, the SQLite warning, the field, the button
       and the help line together outrun a laptop viewport, and with the box
       fixed to inset 0 and no overflow the ends were simply cut off: the title
       clipped at the top, the footer below the fold, nothing to scroll.
       `justifyContent: 'center'` is what made it unrecoverable rather than
       merely tall — a centred flex line that overflows spills past BOTH edges
       and the top half cannot be scrolled back to. Vertical centring now comes
       from the auto margins on `content`, which give up the moment free space
       goes negative, so the overflow only ever runs downward where the scroll
       can reach it. Padding keeps the first and last line off the edges once
       it does scroll. */
    overflowY: 'auto',
    overscrollBehavior: 'contain',
    padding: '24px 0',
    boxSizing: 'border-box' as const,
    backgroundColor: '#171717', // B3-DM
  },

  content: {
    display: 'flex',
    flexDirection: 'column',
    alignItems: 'center',
    width: 432, // Figma input/button width
    maxWidth: '90vw',
    /* Vertical centring, deliberately not `justifyContent` on the parent — see
       the note there. Horizontal stays with the parent's alignItems. */
    margin: 'auto 0',
  },

  /* ONE HEADING RULE FOR FIVE HEADINGS.
     Figma sized this box for "Welcome" — 163×51, and a 51px line-height set to
     match. Four of the five states say something longer than one word, and
     "This site is connected" is 22 characters of 38px serif in a 432px column,
     so it wraps: at a 51px line-height that opens a gap between the two lines
     wide enough to read as two separate headings. A ratio holds at any length
     where a fixed pixel value only held at one.
     The bottom margin lives HERE, not on the subtitle, because the subtitle is
     no longer always there — the gap under the heading has to be the same
     whether a sentence follows it or the field does. */
  title: {
    fontFamily: '"Hedvig Letters Serif", serif',
    fontWeight: 400,
    fontSize: 38,
    lineHeight: 1.18,
    color: '#D9D9D9', // G3-DM
    textAlign: 'center' as const,
    margin: 0,
    marginBottom: 12,
    padding: 0,
    letterSpacing: 0,
    maxWidth: '100%',
    /* Two short lines rather than a full one and an orphan — the difference
       between "This site is / connected" and "This site is connected /" with
       one word beneath it. Ignored where unsupported, which is the pre-existing
       behaviour. */
    textWrap: 'balance' as const,
  },

  subtitle: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 15,
    lineHeight: '24px',
    color: 'var(--text-placeholder)', // G0-DM
    textAlign: 'center' as const,
    margin: 0,
    padding: 0,
    letterSpacing: 0,
    /* THE BOX IS ITS TEXT, AND NOTHING MORE.
       It used to reserve two lines whatever the state said, so that the field
       sat at the same height in both modes. That is the right instinct on a
       control the user has just pressed and is about to press again — it was
       written when the mode switch lived directly under this box — and the
       wrong one now that the switch is a pill in the corner, outside the
       column entirely.

       What it cost was paid on every one-line state: 24px of reserved space
       with nothing in it, split above and below the sentence by the centring,
       which pushed the heading up and the field down and left the connect
       screen visibly airier than the migrate one beside it. The rhythm is the
       same on both now — 12 under the heading, 25 above the field — and the
       only difference between the two is the line the migrate warning
       genuinely needs. The column is centred, so half of that lands top and
       half bottom, and the field moves 12px between modes rather than not at
       all. That is the trade, and at 12px with nothing under the cursor it is
       the better half. */
    display: 'block',
    /* EVEN LINES, NOT A FULL ONE AND A REMAINDER. Every sentence on this screen
       is centred, and centred text is where ragged wrapping shows worst: a
       two-line subtitle ending in one short word reads as a mistake rather than
       as a line break. `balance` splits the text evenly instead. Ignored where
       unsupported, which is exactly the wrapping there was before. */
    textWrap: 'balance' as const,
  },

  /* The bottom-left corner of the panel, and deliberately outside the scrolling
     column — see the note at the element. `left`/`bottom` rather than a flex
     row, so the control sits in the corner at every height the screen takes,
     and the centred column above never knows it is there. */
  cornerSlot: {
    position: 'absolute',
    insetInlineEnd: 24,
    bottom: 24,
    zIndex: 2,
    display: 'flex',
    alignItems: 'center',
  },

  /* ONE PILL, THE SAME BOTH WAYS.
     It was two: a bordered pill going out to the migration and a borderless
     link coming back. Two different controls in one corner, of two different
     widths, doing one job — so the corner changed shape under the pointer that
     had just used it, and the way back read as an afterthought rather than as
     the other half of a switch. Same surface, same weight, same fixed width
     now; only the label and the arrow change.

     176px is the wider of the two labels with room to breathe, set once so
     neither side is measured against its own text. 44px tall on the B5-DM
     surface the input uses — the same order of size as the controls in the
     middle, because a 34px chip in a corner reads as a footnote and this is a
     door. Fully round, which is the shape nothing else here has: the field and
     the Activate button are both 12px rectangles, so roundness alone says
     "different kind of thing" before the label is read. */
  modeBtn: {
    display: 'inline-flex',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 9,
    width: 176,
    height: 44,
    padding: '0 18px',
    borderRadius: 999,
    /* backgroundColor, NOT the `background` shorthand: the globals.css rules
       that have to win against WP admin set the longhand, and mixing the two
       leaves React removing one while the other still stands. */
    backgroundColor: '#1C1C1C', // B5-DM
    border: '1px solid #262626', // just above B6-DM, so the edge reads at 44px
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 13.5,
    lineHeight: '20px',
    color: '#9A9A9A',
    cursor: 'pointer',
    transition: 'background-color 150ms ease, border-color 150ms ease, color 150ms ease',
    whiteSpace: 'nowrap' as const,
  },


  /* The one place under the field where anything is ever said, sized for the
     most it can ever say: two lines at 18px, plus the 10px that used to sit on
     each message's own marginTop. Fixed rather than min, because the whole
     point is that it does not respond to its contents — a note, an error, a
     three-line server complaint and nothing at all all leave the button exactly
     where it was. */
  messageSlot: {
    width: '100%',
    height: 46,
    paddingTop: 10,
    boxSizing: 'border-box' as const,
    display: 'flex',
    alignItems: 'flex-start',
    justifyContent: 'center',
  },

  /* A note that belongs to the field directly above it, rather than to the
     screen. Smaller and dimmer than `note` so the pair reads as field-then-
     caption; hugged to the input with 8px so there is no doubt which one it is
     about. Two lines, clipped, so it cannot push the button down. */
  fieldNote: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 400,
    fontSize: 11.5,
    lineHeight: '17px',
    color: '#6E6E6E',
    textAlign: 'center' as const,
    margin: 0,
    marginTop: 8,
    padding: 0,
    /* Two lines still, but clipped by height rather than by `-webkit-box`:
       that display value is not a block container, so `text-wrap: balance` is
       dropped on it — and this is the sentence that most needs balancing,
       since the server's own count of what is about to be deleted makes its
       length unpredictable. 2 x 17px. */
    maxHeight: 34,
    overflow: 'hidden',
    textWrap: 'balance' as const,
  },

  /* Quieter than the error line it shares a slot with — it reports what will
     happen, it does not object. */
  note: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 12.5,
    lineHeight: '18px',
    color: '#797979', // G1-DM
    textAlign: 'center' as const,
    margin: 0,
    padding: 0,
    /* The backstop behind `shorten`. That trims by character count, which is an
       estimate — this is the browser measuring the actual text and cutting it
       at two lines regardless. Both are needed: the clamp alone would cut
       mid-word with no ellipsis of its own on some engines, and the character
       count alone cannot know the width of what it trimmed. */
    display: '-webkit-box',
    WebkitBoxOrient: 'vertical' as const,
    WebkitLineClamp: 2,
    overflow: 'hidden',
  },

  /* `noteDestructive` used to live here — the same note in #FF7262, for the one
     sentence that names pages about to be deleted. Gone with the rest of the
     red: the screen now says that in the note colour and asks, in a dialog,
     on the click. */

  inputWrapper: {
    width: '100%',
    marginTop: 25,
  },

  input: {
    width: '100%',
    height: 60,
    backgroundColor: 'var(--surface-composer)', // B5-DM — verbatim Figma 5252:23368
    border: '1px solid var(--border-composer)', // B6-DM — verbatim
    borderRadius: 12,
    padding: '0 20px',
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 15,
    lineHeight: '24px',
    /* Typed text uses G3-DM so it's readable; the placeholder echoes
       G0-DM via the globals.css ::placeholder rule (Figma spec). */
    color: 'var(--text-body)',
    letterSpacing: 0,
    outline: 'none',
    boxSizing: 'border-box' as const,
    transition: 'border-color 200ms ease',
  },

  /* `error` used to live here — 13px, #FF7262, centred, clamped to two lines.
     It is Toast.tsx now. */

  /* The finished-migration panel. Deliberately NOT styled like the error
     slot below — this is the good outcome, and the only thing it has in
     common with a failure is that the form is still on screen. */
  migrated: {
    display: 'flex',
    flexDirection: 'column' as const,
    gap: 8,
    width: '100%',
    boxSizing: 'border-box' as const,
    padding: '16px 18px',
    /* Spacing lives on ONE side. The panel sat flush against the tab strip
       above it and 39px clear of the field below (its own 14 plus the input
       wrapper's 25), so it read as part of the tabs and unrelated to the thing
       it is an instruction about. Margin above, and the wrapper's existing 25
       below — the panel belongs to the field. */
    marginTop: 16,
    marginBottom: 0,
    background: '#1C1C1C',
    border: '1px solid #2A3A2E',
    borderRadius: 12,
    textAlign: 'start' as const,
  },
  migratedBody: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 13,
    lineHeight: '19px',
    color: '#9A9A9A',
    textWrap: 'balance' as const,
  },
  /* `migratedTitle`, `migratedWarning`, `migratedNote` and `buySiteLink` used
     to live here — the headline, the amber warning line, the dim note line,
     and the inline CTA that shared the error's line. All four are Toast.tsx
     now, which is why the panel above is down to one paragraph and a
     disclosure. */

  /* The spinner inside the Activate/Migrate button.
     Drawn in `currentColor` so it follows the button through both its states —
     dark on the bright active fill, and the dimmer B7-DM on the inactive one —
     rather than being pinned to one of them and disappearing into the other.
     The rotation itself is a keyframe in globals.css; inline styles cannot
     declare one. */
  buttonSpinner: {
    width: 18,
    height: 18,
    flexShrink: 0,
    /* Border-box, or WP admin's own box model adds the 2px stroke on top of the
       18 and the ring comes out 22 across — noticeably heavier than the 15px
       label it stands beside. */
    boxSizing: 'border-box' as const,
    borderRadius: '50%',
    border: '2px solid currentColor',
    /* The gap that makes it read as a rotating arc rather than a ring. */
    borderTopColor: 'transparent',
    opacity: 0.85,
  },

  button: {
    width: '100%',
    height: 60,
    /* Flex, so the spinner and the label sit as one centred pair. It replaces
       the old textAlign centring, which had nothing to centre the two of them
       against each other with. */
    display: 'flex',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 10,
    backgroundColor: '#575757', // G0-DM — verbatim Figma 5252:23392
    border: 'none',
    borderRadius: 12,
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 600,
    fontSize: 15,
    lineHeight: '24px',
    color: 'var(--surface-hover)', // B7-DM — verbatim Figma 5252:23393
    textAlign: 'center' as const,
    marginTop: 12,
    padding: 0,
    letterSpacing: 0,
    transition: 'opacity 150ms ease',
  },

  /* THE MIGRATION BAR.
     Sized to the exact box `migrationHint` reserves below the button — 18px of
     margin, then 36px of content — because it stands in that hint's place while
     a run is going. Same footprint, so the screen does not jump at the one
     moment the user is least able to tell a jump from a failure. */
  progressSlot: {
    width: '100%',
    marginTop: 18,
    minHeight: 36,
    display: 'flex',
    flexDirection: 'column' as const,
    justifyContent: 'center',
    gap: 8,
    boxSizing: 'border-box' as const,
  },

  progressLabelRow: {
    display: 'flex',
    alignItems: 'baseline',
    justifyContent: 'space-between',
    gap: 12,
  },

  progressLabel: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 12.5,
    lineHeight: '18px',
    color: '#9F9F9F',
    whiteSpace: 'nowrap' as const,
    overflow: 'hidden',
    textOverflow: 'ellipsis',
  },

  /* The number, in the accent the bar itself is drawn in, so the two read as
     one control rather than as a caption beside a graphic. */
  progressPercent: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 600,
    fontSize: 12.5,
    lineHeight: '18px',
    color: '#89CAFF',
    fontVariantNumeric: 'tabular-nums' as const,
    whiteSpace: 'nowrap' as const,
  },

  /* WPOS blue, the dashboard's own — #2271b1 with #89caff as its lift on a dark
     ground, and #16283f for the trough, which is the same pairing the dashboard
     uses for a blue chip on dark. Deliberately NOT another grey: this is the
     one element on the screen that has to be found at a glance from across a
     desk, by someone checking whether a migration is still moving. */
  /* Under the track, and quieter than the stage label above it — the label is
     what the migration is doing, this is where it has got to inside that. One
     line, clipped: a table name on a site with a long prefix must not wrap and
     push the layout around while the bar is filling. */
  progressDetail: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 400,
    fontSize: 11.5,
    lineHeight: '16px',
    color: '#7A7A7A',
    fontVariantNumeric: 'tabular-nums' as const,
    whiteSpace: 'nowrap' as const,
    overflow: 'hidden',
    textOverflow: 'ellipsis',
  },

  /* THE LIMITED ENGINE'S PANEL, in both places it appears — above the field
     before the run, and inside the ending after it. A left edge rather than a
     tinted block: a filled panel competes with the Activate button, which is
     the only thing on this screen that should pull the eye. */
  engineNote: {
    width: '100%',
    /* 12, the same gap the button below takes. The panel sits between the
       message slot and the Activate button, so an odd margin on one side of it
       made the button look detached from the column rather than the next step
       in it. */
    /* 20, not the 12 it took between the field and the button. It is the last
       thing in the column now, under the help line rather than inside the
       run of controls, and 12 there left it looking like a fourth line of the
       same paragraph. */
    marginTop: 20,
    /* Padding moved onto the head and the revealed body, so a folded panel is
       exactly the height of its own row — 46px — with no dead space under it
       pretending there is content. */
    padding: 0,
    boxSizing: 'border-box' as const,
    /* 12, matching the field above it and the button below, so the three read
       as one stack rather than a card wedged between two controls. */
    borderRadius: 12,
    border: '1px solid #222222',
    borderInlineStart: '2px solid #2271B1',
    backgroundColor: '#1A1A1A',
    display: 'flex',
    flexDirection: 'column' as const,
    textAlign: 'start' as const,
    overflow: 'hidden',
  },

  /* THE WHOLE ROW IS THE BUTTON. Icon, title, count, chevron — 46px of target
     where there used to be a two-word text link, on a screen where everything
     else you can press is at least 44. */
  engineNoteHead: {
    display: 'flex',
    alignItems: 'center',
    gap: 9,
    width: '100%',
    minHeight: 46,
    padding: '0 13px',
    boxSizing: 'border-box' as const,
    background: 'none',
    border: 'none',
    textAlign: 'start' as const,
    cursor: 'pointer',
    transition: 'background-color 160ms ease',
  },

  /* Blue, not amber. Nothing has gone wrong — on this stack the shorter list IS
     what a migration is — and an alarm colour here teaches people to click past
     the one panel that tells them their user accounts are not coming. */
  engineNoteMarkIcon: {
    display: 'inline-flex',
    flexShrink: 0,
    color: '#5EA8E8',
  },

  engineNoteTitle: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 600,
    fontSize: 12.5,
    lineHeight: '18px',
    letterSpacing: '-0.01em',
    color: '#E8E8E8',
    /* Takes the slack, so the count and the chevron stay pinned right however
       long the title is. */
    flex: 1,
    minWidth: 0,
  },

  /* WHAT SURVIVES THE FOLD. The list is one click away now, so the row itself
     has to carry the fact — five things do not cross — and leave only which
     five behind the click. */
  engineNoteCount: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 11.5,
    lineHeight: '16px',
    color: '#8A8A8A',
    flexShrink: 0,
    whiteSpace: 'nowrap' as const,
  },

  engineNoteChevron: {
    display: 'inline-flex',
    flexShrink: 0,
    color: '#6E6E6E',
    /* The one part of the control that says which way it is about to go, so it
       turns on the same curve the panel opens on. */
    transition: 'transform 260ms cubic-bezier(0.22, 0.61, 0.36, 1)',
  },

  /* The measured region — see `bodyHeight`. Height carries the motion; opacity
     keeps the text from being legible while it is still moving, which is what
     stops a fast open from reading as a flicker. */
  engineNoteReveal: {
    overflow: 'hidden',
    transition: 'height 280ms cubic-bezier(0.22, 0.61, 0.36, 1), opacity 200ms ease',
  },

  engineNoteBodyWrap: {
    display: 'flex',
    flexDirection: 'column' as const,
    gap: 8,
    padding: '2px 13px 13px',
  },

  engineNoteBody: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 400,
    fontSize: 11.5,
    lineHeight: '17px',
    color: '#8A8A8A',
  },

  engineNoteList: {
    margin: 0,
    padding: 0,
    listStyle: 'none' as const,
    display: 'flex',
    flexDirection: 'column' as const,
    gap: 7,
  },

  /* Flex, not text-indent. The old marker was a character in the string, so a
     label that wrapped tucked its second line under the bullet; a fixed first
     column keeps every line of every item on one left edge. */
  engineNoteItem: {
    display: 'flex',
    alignItems: 'flex-start',
    gap: 8,
    /* The stagger's own curve. Delay is per item and set inline; this is the
       part that is the same for all of them. */
    transition: 'opacity 200ms ease, transform 240ms cubic-bezier(0.22, 0.61, 0.36, 1)',
  },

  /* A short rule rather than a round bullet — quieter, and it echoes the 2px
     edge of the card. Nudged to sit on the text's midline. */
  engineNoteMark: {
    width: 6,
    height: 1,
    marginTop: 8,
    flexShrink: 0,
    backgroundColor: '#4A4A4A',
    borderRadius: 1,
  },

  engineNoteText: {
    display: 'flex',
    flexDirection: 'column' as const,
    gap: 2,
    minWidth: 0,
  },

  /* Brighter than the reasoning under it: this is the half that has to survive
     a one-second scan. */
  engineNoteLabel: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 12,
    lineHeight: '17px',
    color: '#C4C4C4',
  },

  engineNoteDetail: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 400,
    fontSize: 11,
    lineHeight: '16px',
    color: '#7A7A7A',
  },

  progressTrack: {
    width: '100%',
    height: 8,
    borderRadius: 999,
    backgroundColor: '#16283F',
    overflow: 'hidden',
    position: 'relative' as const,
  },

  progressFill: {
    height: '100%',
    borderRadius: 999,
    background: 'linear-gradient(90deg, #2271B1 0%, #89CAFF 100%)',
    /* Long, because the underlying number moves in jumps: a poll arrives once
       a second and a stage boundary can carry the bar several percent at once.
       The easing is what turns those jumps back into travel. */
    transition: 'width 900ms cubic-bezier(0.22, 0.61, 0.36, 1)',
    width: 0,
  },

  /* Nothing to point at yet — the first poll has not landed, or this site's
     plugin is too old to report. A short bar sweeping the track says "running"
     without inventing a position. The keyframes live in globals.css; inline
     styles cannot declare an animation. */
  progressFillIndeterminate: {
    width: '38%',
    transition: 'none',
  },

  helpText: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 14,
    lineHeight: '18px',
    color: '#797979', // G1-DM
    textAlign: 'center' as const,
    margin: 0,
    marginTop: 20,
    padding: 0,
    letterSpacing: 0,
  },

  helpLink: {
    color: '#797979', // G1-DM
    textDecoration: 'underline',
    transition: 'color 150ms ease',
  },

  /* The way out, for someone who opened this screen from Settings rather than
     being sent here by a missing licence. Deliberately plain — leaving is not
     what this screen is for. */
  backLink: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 500,
    fontSize: 13,
    lineHeight: '18px',
    color: '#797979', // G1-DM
    background: 'transparent',
    border: 'none',
    padding: 0,
    marginTop: 18,
    cursor: 'pointer',
  },

  /* One step quieter than helpText — it answers a question most arrivals do
     not have, and must not compete with the key field above it. */
  migrationHint: {
    fontFamily: '"Geist", "Inter", system-ui, sans-serif',
    fontWeight: 400,
    fontSize: 13,
    lineHeight: '18px',
    color: '#5F5F5F',
    textAlign: 'center' as const,
    margin: 0,
    marginTop: 18,
    padding: 0,
    letterSpacing: 0,
    // Two lines reserved, for the same reason as the subtitle: this sentence
    // also changes with the tab, and it is inside the vertically centred column.
    minHeight: 36,
    display: 'flex',
    alignItems: 'center',
    justifyContent: 'center',
    textWrap: 'balance' as const,
  },
};

/** The screen's look, shared with EmailCodeOnboarding so both read as one product. */
export const onboardingStyles = styles;
