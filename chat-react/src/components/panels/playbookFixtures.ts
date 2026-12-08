// Design-preview fixtures for the Playbook panel.
//
// These are bundled sample datasets so a designer can style EVERY state of the
// panel without needing a seeded backend. They are only ever loaded when the
// panel is opened in preview mode (`?pbpreview` on the Command Center URL); a
// real customer never sees them. Safe to delete once the design pass is done.

import type { PlaybookData, PlaybookEntry } from '../../types/playbook';

// Canonical chapter set (matches the backend's playbookService.CHAPTERS).
const CHAPTERS = [
  { id: 'brand', name: 'Brand', blurb: 'Colors, type, voice' },
  { id: 'audience', name: 'Audience', blurb: 'Who buys and why' },
  { id: 'decisions', name: 'Decisions', blurb: 'Product & architecture calls' },
  { id: 'components', name: 'Components', blurb: 'Reusable patterns built here' },
  { id: 'sitemap', name: 'Site map', blurb: 'Pages and where they route' },
  { id: 'lessons', name: 'Lessons', blurb: 'What went wrong' },
  { id: 'preferences', name: 'Preferences', blurb: "The owner's working style" },
];

// ---------------- Mature site ----------------
const MATURE: PlaybookData = {
  site: 'Harborline Coffee',
  identity: 'Specialty coffee roaster + online store (single-origin beans, subscriptions).',
  owner: 'Tidewater Studio',
  state: 'active',
  chapters: CHAPTERS,
  entries: [
    { id: 'brand-accent', ch: 'brand', text: 'Accent color is #1F5C4A (deep pine), used for primary CTAs and active states.', source: 'user', ref: '4821', conf: 'high', kind: 'constraint', scope: ['global'], ts: '2026-06-01', status: 'active', supersedes: 'brand-accent-old', pinned: true, pinWhy: 'Every CTA and active state depends on it.' },
    { id: 'brand-accent-old', ch: 'brand', text: 'Accent color is #2E4A3F (muted forest), from the original 2024 build.', source: 'user', ref: '3110', conf: 'high', kind: 'constraint', scope: ['global'], ts: '2024-09-12', status: 'superseded' },
    { id: 'no-stock', ch: 'brand', text: "Never use stock coffee-splash imagery, only the client's own roastery photos.", source: 'user', ref: '4830', conf: 'high', kind: 'constraint', scope: ['global'], ts: '2026-06-02', status: 'active', pinned: true, pinWhy: 'Touches every page that uses imagery.' },
    { id: 'brand-type', ch: 'brand', text: 'Headings use Fraunces (serif); body uses Inter.', source: 'user', ref: '4821', conf: 'high', kind: 'constraint', scope: ['global'], ts: '2026-06-01', status: 'active' },
    { id: 'brand-voice', ch: 'brand', text: 'Voice is warm and plainspoken: describe flavor honestly, avoid artisanal and premium.', source: 'agent', ref: '4825', conf: 'med', kind: 'default', scope: ['global'], ts: '2026-06-01', status: 'active' },
    { id: 'aud-core', ch: 'audience', text: 'Core buyer: at-home enthusiasts who grind fresh and care about origin and roast date.', source: 'user', ref: '4822', conf: 'high', kind: 'default', scope: ['global'], ts: '2026-06-01', status: 'active' },
    { id: 'aud-gift', ch: 'audience', text: 'Secondary: holiday gift buyers, likely needs a clear gift-subscription path.', source: 'agent', ref: '4822', conf: 'low', kind: 'observation', scope: ['global'], ts: '2026-06-01', status: 'active' },
    { id: 'goal-subs', ch: 'decisions', text: 'Subscriptions are the primary revenue goal; route pages toward Start a subscription.', source: 'user', ref: '4821', conf: 'high', kind: 'default', scope: ['global'], ts: '2026-06-01', status: 'active', pinned: true, pinWhy: 'Steers routing and CTAs across the whole site.' },
    { id: 'dec-woo', ch: 'decisions', text: "Checkout stays on WooCommerce (not a headless rebuild): the client's team runs it.", source: 'user', ref: '4827', conf: 'high', kind: 'constraint', scope: ['checkout'], ts: '2026-06-02', status: 'active' },
    { id: 'dec-roastdate', ch: 'decisions', text: 'Product pages show roast date + tasting notes above the buy button.', source: 'agent', ref: '4828', conf: 'med', kind: 'default', scope: ['product'], ts: '2026-06-02', status: 'active' },
    { id: 'dec-popup', ch: 'decisions', text: 'Exit-intent discount popup used during the 2024 launch. Retired, owner found it off-brand.', source: 'user', ref: '3340', conf: 'high', kind: 'default', scope: ['global'], ts: '2024-11-20', status: 'archived' },
    { id: 'comp-prodcard', ch: 'components', text: 'Product card pattern: roast-date badge, 3 tasting notes, Add to subscription as primary action.', source: 'agent', ref: '4828', conf: 'high', kind: 'default', scope: ['product', 'shop'], ts: '2026-06-02', status: 'active' },
    { id: 'comp-hero', ch: 'components', text: 'Homepage hero: full-bleed roastery photo + one CTA. No carousels (owner dislikes them).', source: 'user', ref: '4829', conf: 'high', kind: 'constraint', scope: ['home'], ts: '2026-06-02', status: 'active' },
    { id: 'map-pages', ch: 'sitemap', text: 'Core pages: Home, Shop, Subscriptions, Our Roastery, Journal, Account.', source: 'agent', ref: '4826', conf: 'high', kind: 'default', scope: ['global'], ts: '2026-06-01', status: 'active' },
    { id: 'map-hub', ch: 'sitemap', text: 'Subscriptions is the conversion hub, Shop and Home both funnel into it.', source: 'agent', ref: '4826', conf: 'med', kind: 'observation', scope: ['global'], ts: '2026-06-01', status: 'active' },
    { id: 'les-importer', ch: 'lessons', text: "Don't bulk-edit prices via the importer, it silently reset 12 SKUs to draft last time. Stage first.", source: 'agent', ref: '4831', conf: 'high', kind: 'default', scope: ['shop'], ts: '2026-06-03', status: 'active' },
    { id: 'les-megamenu', ch: 'lessons', text: "The theme's mega-menu breaks under 360px; test the nav at 320px before shipping.", source: 'agent', ref: '4833', conf: 'med', kind: 'observation', scope: ['global'], ts: '2026-06-03', status: 'active' },
    { id: 'pref-gutenberg', ch: 'preferences', text: 'Prefers Gutenberg blocks over page builders; do not introduce Elementor.', source: 'inherited', ref: null, conf: 'high', kind: 'constraint', scope: ['global'], ts: '2026-06-01', status: 'active' },
    { id: 'pref-draft', ch: 'preferences', text: 'Reviews copy before publish: draft pages, never auto-publish.', source: 'user', ref: '4820', conf: 'high', kind: 'constraint', scope: ['global'], ts: '2026-06-01', status: 'active' },
  ],
  branches: [
    { id: 'wholesale', name: 'Wholesale / cafe accounts', blurb: 'New B2B line, bulk beans for local cafes', opened: '2026-06-08', entries: [
      { id: 'whl-goal', text: 'Goal: land 10 local cafe accounts. Net-30 terms, 5lb / 2kg bag SKUs.', source: 'user', ref: '4840', conf: 'high', kind: 'default', scope: ['wholesale'], ts: '2026-06-08', status: 'active' },
      { id: 'whl-pricing', text: 'Wholesale pricing is 40% off retail, gated behind an approved trade account.', source: 'user', ref: '4840', conf: 'high', kind: 'constraint', scope: ['wholesale'], ts: '2026-06-08', status: 'active' },
      { id: 'whl-form', text: 'Wholesale inquiries use a gated application form, not the public checkout.', source: 'agent', ref: '4841', conf: 'med', kind: 'default', scope: ['wholesale'], ts: '2026-06-08', status: 'active' },
    ] },
  ],
  journal: [
    { ref: '4841', ts: '2026-06-08', text: 'Scoped the wholesale line: 10-account goal, Net-30, gated trade pricing, application form.' },
    { ref: '4833', ts: '2026-06-03', text: 'Mobile nav QA: mega-menu collapses under 360px. Shipped homepage hero with roastery photo.' },
    { ref: '4828', ts: '2026-06-02', text: 'Built product card pattern (roast date + tasting notes + subscription CTA).' },
    { ref: '4821', ts: '2026-06-01', text: 'Kickoff: brand colors, type, voice, primary subscription goal, core sitemap.' },
  ],
  inbox: [
    { id: 'prop-coldbrew', type: 'add', ch: 'decisions', text: 'You mentioned launching a cold-brew line this fall. Lock it into Decisions so it shapes the roadmap?', source: 'agent', conf: 'med', kind: 'default', target: 'decisions' },
    { id: 'chal-carousel', type: 'challenge', targetId: 'comp-hero', text: 'Your rule says no carousels. For the new wholesale page, a small logo strip of partner cafes is standard and is not a hero carousel. Allow an exception on wholesale pages only?', source: 'agent' },
  ],
  recentlyLearned: [
    { id: 'rl-shoplabel', ch: 'preferences', text: 'Owner prefers the nav label Shop over Store.', source: 'agent', ts: '2026-06-12' },
    { id: 'rl-roastfmt', ch: 'components', text: 'Roast date is written Roasted Jun 3, not a bare date.', source: 'agent', ts: '2026-06-12' },
  ],
  lastChange: { title: 'Updated the homepage hero', when: 'just now', used: ['no-stock', 'brand-accent', 'goal-subs', 'comp-hero'] },
};

// ---------------- Large site (scale) ----------------
const SECTIONS: Record<string, string[]> = {
  brand: ['Homepage', 'Shop', 'Product detail', 'Category', 'Checkout', 'Account', 'Blog', 'Sale'],
  audience: ['Shop', 'Hiking', 'Camping', 'Apparel', 'Gifts', 'Sale'],
  decisions: ['Shop', 'Checkout', 'Product detail', 'Category', 'Cart', 'Reviews', 'Returns', 'Shipping'],
  components: ['Shop', 'Product detail', 'Category', 'Cart', 'Homepage', 'Search', 'Sale'],
  sitemap: ['Boots', 'Tents', 'Backpacks', 'Jackets', 'Sale'],
  lessons: ['the shop', 'the catalog', 'checkout', 'the blog', 'category pages'],
  preferences: ['homepage', 'shop', 'blog', 'product'],
};
const TMPL: Record<string, string[]> = {
  brand: ['Section {x} uses the deep-spruce accent #1F5C4A on its primary CTA.', 'Imagery for {x} is real field photography, never stock.', 'Buttons across {x} are pill-shaped, 44px tall.'],
  audience: ['{x} shoppers are weekend hikers who compare specs before buying.', 'The {x} segment skews gift-buyers near the holidays.'],
  decisions: ['Checkout for {x} stays on WooCommerce, not a headless rebuild.', '{x} routes its primary CTA toward the membership program.', 'Reviews on {x} are gated to verified purchasers only.'],
  components: ['Product card on {x}: photo, price, rating, quick-add to cart.', '{x} hero is a single full-bleed photo with one CTA, no carousel.', 'The {x} filter rail collapses to a drawer under 900px.'],
  sitemap: ['{x} lives under /shop/ and funnels into the membership hub.', 'Breadcrumbs on {x} are Home / Shop / Category / Product.'],
  lessons: ['Bulk price edits on {x} via CSV reset SKUs to draft last time. Stage first.', 'The {x} mega-menu broke under 360px; test at 320px.'],
  preferences: ['Owner reviews {x} copy before publish, never auto-publish.', 'Prefers Gutenberg on {x}, do not introduce Elementor.'],
};
const TARGET: Record<string, number> = { brand: 9, audience: 6, decisions: 9, components: 8, sitemap: 5, lessons: 5, preferences: 4 };
const SRC: Array<PlaybookEntry['source']> = ['user', 'user', 'agent', 'agent', 'inherited'];
const KND: Array<PlaybookEntry['kind']> = ['constraint', 'default', 'default', 'observation'];
function buildScaleEntries(): PlaybookEntry[] {
  let s = 99;
  const rnd = () => { s = (s * 1103515245 + 12345) & 0x7fffffff; return s / 0x7fffffff; };
  const out: PlaybookEntry[] = [];
  let gi = 0;
  for (const ch of Object.keys(TARGET)) {
    const secs = SECTIONS[ch], tmpl = TMPL[ch], n = TARGET[ch];
    for (let i = 0; i < n; i++) {
      const x = secs[i % secs.length];
      const src = SRC[Math.floor(rnd() * SRC.length)];
      let kind = KND[Math.floor(rnd() * KND.length)];
      if (src === 'agent' && rnd() < 0.3) kind = 'observation';
      out.push({
        id: `${ch}-${i}`, ch, text: tmpl[i % tmpl.length].replace('{x}', x),
        source: src, ref: src === 'inherited' ? null : String(4000 + gi),
        conf: kind === 'observation' ? 'low' : 'high', kind,
        scope: ch === 'brand' && i % 3 === 0 ? ['global'] : [secs[i % secs.length].toLowerCase().split(' ')[0]],
        ts: '2026-05-20', status: rnd() < 0.06 ? 'archived' : 'active',
      });
      gi++;
    }
  }
  out[0].pinned = true; out[0].pinWhy = 'Load-bearing across the whole catalog.';
  out[18] && (out[18].pinned = true, out[18].pinWhy = 'Steers every product page.');
  return out;
}
const SCALE: PlaybookData = {
  site: 'Northwind Outdoors', identity: 'Large outdoor-gear store (1,400 SKUs, membership program).', owner: 'Granite Peak Agency',
  state: 'active', chapters: CHAPTERS, entries: buildScaleEntries(),
  branches: [
    { id: 'membership', name: 'Membership relaunch', blurb: 'Reworking the paid membership tier', opened: '2026-05-20', entries: [
      { id: 'mem-2', text: 'Price is $39/yr; gate member pricing behind login.', source: 'user', ref: '5201', conf: 'high', kind: 'constraint', scope: ['membership'], ts: '2026-05-20', status: 'active' },
      { id: 'mem-3', text: 'Show a member-savings badge on product cards when logged in.', source: 'agent', ref: '5204', conf: 'med', kind: 'default', scope: ['product'], ts: '2026-05-21', status: 'active' },
    ] },
  ],
  journal: Array.from({ length: 8 }, (_, i) => ({ ref: String(5400 - i * 3), ts: '2026-05-1' + (i % 9), text: 'Reworked the category filter rail and shipped the membership badge.' })),
  inbox: [
    { id: 'big-chal', type: 'challenge', targetId: 'components-1', text: 'Your rule says heroes have no carousel. The membership landing wants a 3-logo partner strip. Allow an exception on membership pages only?', source: 'agent' },
  ],
  recentlyLearned: [{ id: 'rlb-1', ch: 'preferences', text: 'Owner prefers Add to bag over Add to cart.', source: 'agent', ts: '2026-06-12' }],
  lastChange: { title: 'Built the membership savings badge', used: ['brand-0', 'components-0'] },
};

// ---------------- Existing-site import ----------------
const disc = (o: Partial<PlaybookEntry> & { id: string; ch: string; text: string }): PlaybookEntry => ({
  source: 'agent', ref: null, conf: 'low', kind: 'observation', scope: ['global'], ts: '2026-06-14', status: 'active', provisional: true, ...o,
});
const IMPORT: PlaybookData = {
  site: 'Cedar & Pine Interiors', identity: 'Discovered: interior-design studio + online shop (WooCommerce, 38 products).', owner: 'Your agency',
  state: 'import', chapters: CHAPTERS, import: { scanned: 'the homepage, active theme, 9 pages, 38 products, and active plugins', found: 12 },
  entries: [
    disc({ id: 'd-accent', ch: 'brand', text: 'Brand palette looks like sage #3F5E4E + brass #C9A14A (read from the global styles).', conf: 'med', suggestKind: 'constraint' }),
    disc({ id: 'd-type', ch: 'brand', text: 'Headings appear to use Cormorant; body uses Mulish.', conf: 'med', suggestKind: 'constraint' }),
    disc({ id: 'd-voice', ch: 'brand', text: 'Recent posts read warm and editorial, design-forward, not salesy. (inferred from copy)', suggestKind: 'default' }),
    disc({ id: 'd-photo', ch: 'brand', text: "Imagery looks like original interior photography, but I can't be sure it isn't stock.", suggestKind: 'default' }),
    disc({ id: 'd-woo', ch: 'decisions', text: 'WooCommerce is active with 38 products across Furniture, Lighting, Decor. Checkout is WooCommerce.', conf: 'high', scope: ['checkout'], suggestKind: 'constraint' }),
    disc({ id: 'd-builder', ch: 'decisions', text: 'Elementor is the active page builder on most pages.', conf: 'high', suggestKind: 'constraint' }),
    disc({ id: 'd-forms', ch: 'components', text: 'The Contact page uses a Gravity Forms form.', conf: 'med', scope: ['account'], suggestKind: 'default' }),
    disc({ id: 'd-shopgrid', ch: 'components', text: 'Shop shows a 3-column product grid with price and a brass View button.', conf: 'med', scope: ['shop'], suggestKind: 'default' }),
    disc({ id: 'd-pages', ch: 'sitemap', text: 'Pages found: Home (front page), Shop, Portfolio, About, Journal, Contact.', conf: 'high', suggestKind: 'default' }),
    disc({ id: 'd-nav', ch: 'sitemap', text: 'Primary nav has 5 items: Shop, Portfolio, About, Journal, Contact.', conf: 'high', suggestKind: 'default' }),
    disc({ id: 'd-yoast', ch: 'preferences', text: 'Yoast SEO is active; titles and meta are set per page.', conf: 'med', suggestKind: 'default' }),
    disc({ id: 'd-blogcad', ch: 'preferences', text: 'The Journal publishes roughly twice a month.', scope: ['blog'], suggestKind: 'observation' }),
  ],
  branches: [], journal: [
    { ref: null, ts: '2026-06-14', text: 'Installed on an existing site. Scanned the theme, plugins, 9 pages, and 38 products. Proposed 12 facts to confirm.' },
  ],
  inbox: [], recentlyLearned: [], lastChange: null,
};

// ---------------- New site (cold start) ----------------
const NEW: PlaybookData = {
  site: 'Untitled site', identity: 'Just connected, still learning what this site is.', owner: 'Your agency',
  state: 'new', chapters: CHAPTERS,
  entries: [
    { id: 'seed-platform', ch: 'decisions', text: 'Detected WooCommerce with 14 published products. Checkout is WooCommerce.', source: 'agent', ref: null, conf: 'high', kind: 'constraint', scope: ['checkout'], ts: '2026-06-13', status: 'active' },
    { id: 'seed-pages', ch: 'sitemap', text: 'Found pages: Home, Shop, About, Contact. Home is the front page.', source: 'agent', ref: null, conf: 'high', kind: 'default', scope: ['global'], ts: '2026-06-13', status: 'active' },
  ],
  branches: [], journal: [{ ref: null, ts: '2026-06-13', text: 'Connected the site. Crawled the homepage, detected WooCommerce + 14 products, read the existing pages.' }],
  inbox: [], recentlyLearned: [], lastChange: null,
};

export const PLAYBOOK_FIXTURES: Record<string, { label: string; data: PlaybookData }> = {
  active: { label: 'Mature', data: MATURE },
  scale: { label: 'Large site', data: SCALE },
  import: { label: 'Existing (import)', data: IMPORT },
  new: { label: 'New site', data: NEW },
};
export type PlaybookPreviewKey = keyof typeof PLAYBOOK_FIXTURES;
