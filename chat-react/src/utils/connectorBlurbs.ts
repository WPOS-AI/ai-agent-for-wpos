/**
 * One line that says what a connector is for, for the Connectors tab and the
 * composer's Use connector strip alike.
 *
 * The catalog copy is marketing prose written for a product page ("HubSpot is
 * an inbound marketing, sales, and customer service platform that helps..."),
 * and no amount of clipping turns it into a line: cut short it ended
 * mid-thought, shown whole it ran to three lines. Both surfaces show the same
 * curated set of connectors (isAllowedConnector), so each gets a line written
 * for it, short enough to fit a row. Anything outside the set falls back to
 * the catalog copy, trimmed to a complete phrase.
 *
 * The connectors people see first carry product-approved copy, used verbatim
 * here and in the account dashboard (user-app) so the two never disagree.
 */
import { t as translate, translate as translateIn } from '../i18n';

/* Values are catalog keys (composer.connectorBlurbs.*); the English lines live
   in the catalog and are read in the current language when shown. */
const BLURBS: Record<string, string> = {
  stripe: 'composer.connectorBlurbs.stripe',
  paypal: 'composer.connectorBlurbs.paypal',
  btcpayserver: 'composer.connectorBlurbs.btcpayserver',
  '1password': 'composer.connectorBlurbs.onePassword',
  clickup: 'composer.connectorBlurbs.clickup',
  persona: 'composer.connectorBlurbs.persona',
  shopify: 'composer.connectorBlurbs.shopify',
  canva: 'composer.connectorBlurbs.canva',
  webflow: 'composer.connectorBlurbs.webflow',
  zeplin: 'composer.connectorBlurbs.zeplin',
  cloudflare: 'composer.connectorBlurbs.cloudflare',
  cloudflareapikey: 'composer.connectorBlurbs.cloudflare',
  github: 'composer.connectorBlurbs.github',
  npm: 'composer.connectorBlurbs.npm',
  googleanalytics: 'composer.connectorBlurbs.googleanalytics',
  googlecalendar: 'composer.connectorBlurbs.googlecalendar',
  googleclassroom: 'composer.connectorBlurbs.googleclassroom',
  googledocs: 'composer.connectorBlurbs.googledocs',
  googledrive: 'composer.connectorBlurbs.googledrive',
  googlemaps: 'composer.connectorBlurbs.googlemaps',
  googlemeet: 'composer.connectorBlurbs.googlemeet',
  googlephotos: 'composer.connectorBlurbs.googlephotos',
  googlesearchconsole: 'composer.connectorBlurbs.googlesearchconsole',
  googlesheets: 'composer.connectorBlurbs.googlesheets',
  googleslides: 'composer.connectorBlurbs.googleslides',
  googlecontacts: 'composer.connectorBlurbs.googlecontacts',
  googleforms: 'composer.connectorBlurbs.googleforms',
  excel: 'composer.connectorBlurbs.excel',
  onedrive: 'composer.connectorBlurbs.onedrive',
  outlook: 'composer.connectorBlurbs.outlook',
  microsoftteams: 'composer.connectorBlurbs.microsoftteams',
  dropbox: 'composer.connectorBlurbs.dropbox',
  posthog: 'composer.connectorBlurbs.posthog',
  gmail: 'composer.connectorBlurbs.gmail',
  slack: 'composer.connectorBlurbs.slack',
  slackbot: 'composer.connectorBlurbs.slackbot',
  whatsapp: 'composer.connectorBlurbs.whatsapp',
  telegram: 'composer.connectorBlurbs.telegram',
  facebook: 'composer.connectorBlurbs.facebook',
  twitter: 'composer.connectorBlurbs.twitter',
  x: 'composer.connectorBlurbs.twitter',
  tiktok: 'composer.connectorBlurbs.tiktok',
  youtube: 'composer.connectorBlurbs.youtube',
  soundcloud: 'composer.connectorBlurbs.soundcloud',
  spotify: 'composer.connectorBlurbs.spotify',
  instagram: 'composer.connectorBlurbs.instagram',
  zoom: 'composer.connectorBlurbs.zoom',
  zohomail: 'composer.connectorBlurbs.zohomail',
  semrush: 'composer.connectorBlurbs.semrush',
  ahrefs: 'composer.connectorBlurbs.ahrefs',
  activecampaign: 'composer.connectorBlurbs.activecampaign',
  mailerlite: 'composer.connectorBlurbs.mailerlite',
  calendly: 'composer.connectorBlurbs.calendly',
  calcom: 'composer.connectorBlurbs.calcom',
  mailchimp: 'composer.connectorBlurbs.mailchimp',
  intercom: 'composer.connectorBlurbs.intercom',
  hubspot: 'composer.connectorBlurbs.hubspot',
  monday: 'composer.connectorBlurbs.monday',
  /* Keys are normalized (see key() below): mobbin_mcp is looked up as mobbinmcp. */
  mobbinmcp: 'composer.connectorBlurbs.mobbinMcp',
  notion: 'composer.connectorBlurbs.notion',
  jotform: 'composer.connectorBlurbs.jotform',
  /* First-party rows (served by the plugin, not Composio). */
  figma: 'composer.connectorBlurbs.figma',
  googlestitch: 'composer.connectorBlurbs.googlestitch',
  woocommerce: 'composer.connectorBlurbs.woocommerce',
  /* Ads and social, from the Composio catalog. */
  metaads: 'composer.connectorBlurbs.metaAds',
  googleads: 'composer.connectorBlurbs.googleAds',
  googleadsense: 'composer.connectorBlurbs.googleAdsense',
  linkedinads: 'composer.connectorBlurbs.linkedinAds',
  tiktokads: 'composer.connectorBlurbs.tiktokAds',
  pinterestads: 'composer.connectorBlurbs.pinterestAds',
  redditads: 'composer.connectorBlurbs.redditAds',
  threads: 'composer.connectorBlurbs.threads',
};

const key = (s?: string) => (s || '').toLowerCase().replace(/[^a-z0-9]/g, '');

/* The fallback's ceiling: about one row's width at the strip's 12px. */
const MAX = 56;

/** The connector's one line. `slug` is tried after the name. */
export function connectorBlurb(name: string, description?: string, slug?: string): string {
  return blurb((k) => translate(k), name, description, slug);
}

/** The same line in English, whatever the UI language. For search, which
 *  keeps matching the English text as well as the one on screen. */
export function connectorBlurbEnglish(name: string, description?: string, slug?: string): string {
  return blurb((k) => translateIn('en', k), name, description, slug);
}

function blurb(read: (key: string) => string, name: string, description?: string, slug?: string): string {
  const curated = BLURBS[key(name)] ?? BLURBS[key(slug)];
  if (curated) return read(curated);

  let out = (description || '').replace(/\s+/g, ' ').trim();
  if (!out) return '';

  // Drop the product name the row already shows: "X is a ...", "X provides ...".
  const name_ = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  out = out
    .replace(new RegExp('^' + name_ + '\\s+(is|are)\\s+(a|an|the)\\s+', 'i'), '')
    .replace(new RegExp('^' + name_ + '\\s+(provides|offers|lets you|helps you|allows you to)\\s+', 'i'), '');

  // The first sentence, then its first clause: each is a complete phrase.
  const sentence = out.search(/[.!?](\s|$)/);
  if (sentence > 0) out = out.slice(0, sentence);
  if (out.length > MAX) {
    const clause = out.search(/[,;:]\s/);
    if (clause >= 16) out = out.slice(0, clause);
  }
  // Still too long for one line: end at the last whole word that fits.
  if (out.length > MAX) {
    const cut = out.slice(0, MAX);
    const space = cut.lastIndexOf(' ');
    out = cut.slice(0, space > 24 ? space : MAX).replace(/[\s,;:]+$/, '')
      // Never end on a word that only makes sense with what followed it.
      .replace(/\s+(and|or|of|for|to|with|the|a|an|in|on|by|that)$/i, '');
  }
  return out.charAt(0).toUpperCase() + out.slice(1);
}
