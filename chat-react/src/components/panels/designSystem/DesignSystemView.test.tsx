/**
 * The Design System panel: the sidebar and its pages, search, the Ask agent bar
 * and the empty / error states. The data hook and the chat are mocked; the
 * pages are real.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { buildDesignSystem, type DesignSystem, type WpDesignSystem } from '../../../utils/designSystem/designSystem';
import { parseBrandKitMd } from '../../../utils/designSystem/brandKitMd';

const h = vi.hoisted((): any => ({
  fonts: [] as any[],
  hook: {
    kit: null as unknown as DesignSystem,
    status: 'ready',
    error: null as { kind: string; status?: number } | null,
    skipped: [] as string[],
    reload: vi.fn(),
    files: { tokensCss: null, brandKitMd: null },
    /** Builds the kit for the `liveFirst` option, when a test cares about the toggle. */
    build: null as null | ((liveFirst: boolean) => unknown),
  },
  chat: { moodboard: null as unknown, requestLatestMoodboard: vi.fn(), moodboardOpenNonce: 0, sendMessage: vi.fn(async () => {}), connectionStatus: 'connected' },
}));
vi.mock('../../../hooks/useDesignSystem', () => ({
  useDesignSystem: (o?: { liveFirst?: boolean }) => (h.hook.build ? { ...h.hook, kit: h.hook.build(!!o?.liveFirst) } : h.hook),
}));
vi.mock('../../../hooks/useSiteFonts', () => ({
  useSiteFonts: () => ({ fonts: h.fonts, loading: false, refresh: async () => {}, remove: async () => true }),
}));
vi.mock('../../../context/ChatContext', () => ({ useChat: () => h.chat }));
vi.mock('../MoodboardPanel', () => ({ MoodboardPanel: () => <div>moodboard-panel</div> }));

import { DesignSystemView } from './DesignSystemView';

const GUIDE = [
  '---', 'name: Acme Home', 'version: 1.4', '---',
  '## Colors',
  '- Ink (text): #1A1A1A | Headlines, body', '- Cream (background): #F4EFE6 | Page background',
  '- Forest (primary): #2F4C3C | Buttons, nav', '- Clay (accent): #B8643F | Links', '- Sand (surface): #E5DCC8',
  '## Typography', '- Headings: Playfair Display | Headlines', '- Body: Poppins | Body, buttons',
  '## Logo', '- Primary: logo/p.svg (on light) | Light backgrounds', 'Clear space: Half the mark height', 'Minimum size: 120px',
  '### Incorrect usage', '- Never stretch the logo', '- Never recolor the logo',
  '## Icons', '- Home: icons/home.svg', '- Call',
  '## Recent changes', '- Forest applied to 14 pages | 2h ago',
].join('\n');

const WP: WpDesignSystem = {
  site: { name: 'Acme Home', host: 'acme.test', tagline: 'Warm homes, built well.', url: 'https://acme.test', logo: null, icon: null },
  colors: [
    { slug: 'text', name: 'Ink', color: '#1A1A1A' }, { slug: 'background', name: 'Cream', color: '#F4EFE6' },
    { slug: 'primary', name: 'Forest', color: '#2F4C3C' }, { slug: 'accent', name: 'Clay', color: '#B8643F' }, { slug: 'surface', name: 'Sand', color: '#E5DCC8' },
  ],
  fonts: [{ slug: 'heading', name: 'Headings', family: '"Playfair Display", serif' }, { slug: 'body', name: 'Body', family: 'Poppins' }],
  fontSizes: [],
  typography: [
    { role: 'h1', fontFamily: '"Playfair Display", serif', fontSize: '2.5rem', fontWeight: '700', lineHeight: '1.1', letterSpacing: '', textTransform: '' },
    { role: 'body', fontFamily: 'Poppins', fontSize: '1rem', fontWeight: '', lineHeight: '1.6', letterSpacing: '', textTransform: '' },
  ],
  spacing: [{ slug: 's', name: 'Small', size: '8px' }, { slug: 'm', name: 'Medium', size: '1.5rem' }],
  radius: [{ slug: 'button', name: 'Button', size: '8px' }],
  layout: { contentSize: '1280px', wideSize: '1600px', gap: '24px' },
  sources: { colors: 'theme.json', fonts: 'theme.json', typography: 'theme.json', spacing: 'theme.json', radius: 'theme.json', layout: 'theme.json' },
};

const fullKit = () => buildDesignSystem({ wp: WP, md: parseBrandKitMd(GUIDE), resolveAsset: (p) => `/served/${p}` });
const emptyKit = () => buildDesignSystem({ wp: { ...WP, colors: [], fonts: [], typography: [], spacing: [], radius: [], layout: null }, md: null, resolveAsset: () => null });

afterEach(cleanup);

beforeEach(() => {
  window.localStorage.clear();
  h.hook.kit = fullKit();
  h.hook.status = 'ready';
  h.hook.error = null;
  h.hook.skipped = [];
  h.hook.build = null;
  h.hook.reload.mockClear();
  h.chat.moodboard = null;
  h.chat.moodboardOpenNonce = 0;
  h.chat.requestLatestMoodboard.mockClear();
  h.chat.sendMessage.mockReset();
  h.chat.sendMessage.mockResolvedValue(undefined);
  h.chat.connectionStatus = 'connected';
  h.fonts = [];
});

const nav = () => screen.getByRole('navigation');
const goTo = (name: RegExp) => fireEvent.click(within(nav()).getByRole('button', { name }));

describe('DesignSystemView: navigation', () => {
  it('opens on the overview with the real counts and the site name', () => {
    render(<DesignSystemView />);

    expect(screen.getByRole('heading', { name: 'Design System' })).toBeTruthy();
    expect(screen.getByText(/Everything Acme Home inherits/)).toBeTruthy();
    expect(screen.getByText('Color tokens')).toBeTruthy();
    expect(h.chat.requestLatestMoodboard).toHaveBeenCalled();
  });

  it('has every page the design has, plus the moodboard', () => {
    render(<DesignSystemView />);
    for (const label of ['Overview', 'Logo', 'Colors', 'Typography', 'UI elements', 'Spacing & icons', 'Moodboard']) {
      expect(within(nav()).getByRole('button', { name: new RegExp(label) })).toBeTruthy();
    }
    expect(within(nav()).getByRole('button', { name: /Overview/ }).getAttribute('aria-current')).toBe('page');
  });

  it('leads with the moodboard when there is one, and keeps it reachable', () => {
    h.chat.moodboard = { name: 'board', entries: [] };
    render(<DesignSystemView />);
    expect(screen.getByText('moodboard-panel')).toBeTruthy();
    goTo(/Colors/);
    expect(screen.queryByText('moodboard-panel')).toBeNull();
    goTo(/Moodboard/);
    expect(screen.getByText('moodboard-panel')).toBeTruthy();
  });

  it('takes you to a page from an overview row', () => {
    render(<DesignSystemView />);
    fireEvent.click(screen.getByRole('button', { name: /Palette, tints and live contrast checks/ }));
    expect(screen.getByRole('heading', { name: 'Colors' })).toBeTruthy();
  });

  it('says Live only for design data WordPress reported, with the guide version labelled as the guide\'s', () => {
    render(<DesignSystemView />);
    expect(within(nav()).getByText('Live')).toBeTruthy();
    expect(within(nav()).queryByText('Synced')).toBeNull();
    expect(within(nav()).getByText('Tokens v1.4')).toBeTruthy();
    expect(nav().querySelector('[title*="theme.json"]')).toBeTruthy();
  });

  it.each([
    ['a failed WordPress read', () => { h.hook.error = { kind: 'timeout' }; }, 'Partly loaded'],
    ['a read still in flight', () => { h.hook.status = 'loading'; }, null],
    ['no live design data, only a guide logo', () => {
      h.hook.kit = buildDesignSystem({ wp: { ...WP, colors: [], fonts: [], typography: [], spacing: [], radius: [], layout: null }, md: parseBrandKitMd(GUIDE), resolveAsset: (p) => `/served/${p}` });
    }, 'No live data'],
  ])('does not say Live with %s', (_name, arrange, text) => {
    arrange();
    render(<DesignSystemView />);
    if (text) expect(within(nav()).getByText(text)).toBeTruthy();
    else expect(within(nav()).getByRole('status', { name: 'Reading…' })).toBeTruthy();
    expect(within(nav()).queryByText('Live')).toBeNull();
  });
});

describe('DesignSystemView: pages', () => {
  it('Colors: lists the tokens with hex and role, tints and measured contrast', () => {
    render(<DesignSystemView />);
    goTo(/Colors/);

    expect(screen.getByText('#2F4C3C')).toBeTruthy();
    expect(screen.getByText('Forest · Primary')).toBeTruthy();
    expect(screen.getByText('Tints')).toBeTruthy();
    expect(screen.getByText(/Ink on Cream/)).toBeTruthy();
    expect(screen.getAllByText(/: 1$/).length).toBeGreaterThan(0);
  });

  it('Colors: the pencil prefills the Ask agent bar for that colour', () => {
    render(<DesignSystemView />);
    goTo(/Colors/);
    fireEvent.click(screen.getByRole('button', { name: 'Change Forest' }));
    expect((screen.getByLabelText('Ask the agent about your brand') as HTMLInputElement).value).toBe('Change the color Forest: ');
  });

  it('Typography: shows the families and the type scale in the real fonts', () => {
    render(<DesignSystemView />);
    goTo(/Typography/);

    expect(screen.getAllByText('Playfair Display').length).toBeGreaterThan(0);
    expect(screen.getByText('H1')).toBeTruthy();
    expect(screen.getAllByText('Warm homes, built well.')[0].getAttribute('style')).toContain('Playfair Display');
  });

  it('Logo: shows the variations, the rules and the incorrect usage', () => {
    render(<DesignSystemView />);
    goTo(/Logo/);

    const img = document.querySelector('img[src="/served/logo/p.svg"]');
    expect(img).toBeTruthy();
    expect(screen.getByText('Half the mark height')).toBeTruthy();
    expect(screen.getByText('min width 120 px')).toBeTruthy();
    expect(screen.getByText('Never stretch the logo')).toBeTruthy();
  });

  it('Logo: incorrect usage takes the full width when there is no favicon column beside it', () => {
    render(<DesignSystemView />);
    goTo(/Logo/);

    const grid = screen.getByText('Incorrect usage').closest('section')!.parentElement!;
    expect(grid.className).not.toContain('154px');
  });

  it('UI elements: draws the controls in the brand colours', () => {
    render(<DesignSystemView />);
    goTo(/UI elements/);

    const button = screen.getAllByText('Get started')[0];
    expect(button.getAttribute('style')).toContain('--bk-primary');
    expect(screen.getByText('Request sent. We reply within a day.')).toBeTruthy();
  });

  it('Spacing & icons: shows the scale, radius, layout grid and the icon set', () => {
    render(<DesignSystemView />);
    goTo(/Spacing & icons/);

    // 8px is both a spacing step and the button radius; 1.5rem is the 24 step
    expect(screen.getByText('24')).toBeTruthy();
    expect(screen.getByText('r8 · button')).toBeTruthy();
    expect(screen.getByText('1280 px · 24 px gutters')).toBeTruthy();
    expect(document.querySelector('img[alt="Home"]')).toBeTruthy();
    expect(screen.getByText('Call')).toBeTruthy();
  });
});

describe('DesignSystemView: empty, loading and error', () => {
  it('says there is no live design data, instead of showing made-up branding', () => {
    h.hook.kit = emptyKit();
    render(<DesignSystemView />);

    expect(screen.getByText('No live design data was found')).toBeTruthy();
    expect(screen.queryByText('No branding found yet')).toBeNull();
  });

  it.each([
    [/Colors/, 'Not available from the live site'],
    [/Typography/, 'Not available from the live site'],
    [/Logo/, 'Not available from the live site'],
    [/UI elements/, 'Not available from the live site'],
  ])('marks %s as unavailable when WordPress reported other sections but not this one', (page, text) => {
    h.hook.kit = buildDesignSystem({ wp: { ...WP, colors: [], fonts: [], typography: [], radius: [], layout: null }, md: null, resolveAsset: () => null });
    render(<DesignSystemView />);
    goTo(page);
    expect(screen.getByText(text)).toBeTruthy();
  });

  it('shows a loading message until the first answer, not an empty-state flash', () => {
    h.hook.kit = emptyKit();
    h.hook.status = 'loading';
    render(<DesignSystemView />);
    // a skeleton, not a line of text, and never an empty-state flash
    expect(screen.getByRole('status', { name: 'Reading your brand…' }).getAttribute('aria-busy')).toBe('true');
    expect(document.querySelectorAll('.skeleton-bone').length).toBeGreaterThan(5);
    expect(screen.queryByText('Reading your brand…')).toBeNull();
    expect(screen.queryByText('No live design data was found')).toBeNull();
  });

  it('shows what loaded and a retry when the WordPress read failed', () => {
    h.hook.error = { kind: 'http', status: 500 };
    render(<DesignSystemView />);

    const alert = screen.getByRole('alert');
    expect(alert.textContent).toContain('WordPress returned an error (500)');
    expect(screen.getByRole('heading', { name: 'Design System' })).toBeTruthy();
    fireEvent.click(within(alert).getByRole('button', { name: 'Retry' }));
    expect(h.hook.reload).toHaveBeenCalledTimes(1);
  });

  it.each([
    [{ kind: 'timeout' }, 'WordPress took too long to answer.'],
    [{ kind: 'network' }, 'Could not reach WordPress.'],
    [{ kind: 'invalid' }, 'WordPress answered with something the Design System could not read.'],
  ])('says plainly why the read failed: %j', (error, text) => {
    h.hook.error = error;
    render(<DesignSystemView />);
    expect(screen.getByRole('alert').textContent).toContain(text);
  });

  it('offers no retry for a permission failure, which a retry cannot fix', () => {
    h.hook.error = { kind: 'forbidden', status: 401 };
    render(<DesignSystemView />);
    const alert = screen.getByRole('alert');
    expect(alert.textContent).toContain('sign in as an administrator');
    expect(within(alert).queryByRole('button', { name: 'Retry' })).toBeNull();
  });

  it('says the read failed, not that the site has no branding, when nothing at all could be read', () => {
    h.hook.kit = emptyKit();
    h.hook.error = { kind: 'timeout' };
    render(<DesignSystemView />);

    expect(screen.getByText("Could not read the site's design settings")).toBeTruthy();
    expect(screen.getByText('WordPress took too long to answer.')).toBeTruthy();
    expect(screen.queryByText('No branding found yet')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    expect(h.hook.reload).toHaveBeenCalledTimes(1);
  });

  it('says which workspace file was not read because it was too large', () => {
    h.hook.skipped = ['brand-kit.md'];
    render(<DesignSystemView />);
    expect(screen.getByText(/too large to be a brand guide: brand-kit.md/)).toBeTruthy();
  });
});

describe('DesignSystemView: live data only', () => {
  const guideOnly = () => buildDesignSystem({
    wp: { ...WP, colors: [], fonts: [], typography: [], spacing: [], radius: [], layout: null },
    md: parseBrandKitMd(GUIDE),
    resolveAsset: (p) => `/served/${p}`,
  });

  it('has no guide-versus-live toggle or conflict notice at all', () => {
    h.hook.kit = buildDesignSystem({ wp: WP, md: parseBrandKitMd('---\nname: Other Brand\n---\n## Colors\n- One (primary): #FF0000'), resolveAsset: () => null });
    render(<DesignSystemView />);
    goTo(/Colors/);
    expect(screen.queryByRole('button', { name: /Show (the guide's|live site)/ })).toBeNull();
    expect(screen.queryByText(/differs from the live site/)).toBeNull();
    // the live palette is shown, not the guide's one colour
    expect(screen.queryByText('#FF0000')).toBeNull();
    expect(screen.getByText('#2F4C3C')).toBeTruthy();
  });

  it('shows a centred "no live design data" notice in the tab when WordPress reported nothing', () => {
    h.hook.kit = emptyKit();
    render(<DesignSystemView />);
    const notice = screen.getByText('No live design data was found').closest('[role="status"]') as HTMLElement;
    expect(notice.className).toContain('justify-center');
    expect(notice.className).toContain('h-full');
    expect(screen.getByText(/Nothing from the workspace is shown in their place/)).toBeTruthy();
    // on every design page, not only the overview
    goTo(/Colors/);
    expect(screen.getByText('No live design data was found')).toBeTruthy();
  });

  it('shows what WordPress reported and marks the missing sections "Not available from the live site"', () => {
    h.hook.kit = buildDesignSystem({ wp: { ...WP, fonts: [], typography: [], spacing: [], radius: [], layout: null }, md: null, resolveAsset: () => null });
    render(<DesignSystemView />);
    goTo(/Colors/);
    expect(screen.getByText('#2F4C3C')).toBeTruthy();
    goTo(/Typography/);
    expect(screen.getByText('Not available from the live site')).toBeTruthy();
    goTo(/Spacing & icons/);
    expect(screen.getByText('Not available from the live site')).toBeTruthy();
  });

  it('never shows workspace colours or fonts when WordPress has none, only the guide\'s logo and icons, labelled', () => {
    h.hook.kit = guideOnly();
    render(<DesignSystemView />);
    goTo(/Colors/);
    expect(screen.getByText('Not available from the live site')).toBeTruthy();
    expect(screen.queryByText('#2F4C3C')).toBeNull();

    goTo(/Logo/);
    expect(document.querySelector('img[src="/served/logo/p.svg"]')).toBeTruthy();
    expect(screen.getAllByText('From the guide').length).toBeGreaterThan(0);

    goTo(/Spacing & icons/);
    expect(screen.getByText('Call')).toBeTruthy();
    expect(screen.getAllByText('From the guide').length).toBeGreaterThan(0);
  });

  it('does not label the site\'s own logo as the guide\'s', () => {
    h.hook.kit = buildDesignSystem({ wp: { ...WP, site: { ...WP.site, logo: { id: 1, url: 'https://acme.test/logo.png', width: 10, height: 10 } } }, md: null, resolveAsset: () => null });
    render(<DesignSystemView />);
    goTo(/Logo/);
    expect(document.querySelector('img[src="https://acme.test/logo.png"]')).toBeTruthy();
    expect(screen.queryByText('From the guide')).toBeNull();
  });
});

describe('DesignSystemView: files that do not load', () => {
  it('shows the logo tile as unavailable, not as a broken image', () => {
    render(<DesignSystemView />);
    goTo(/Logo/);
    const before = document.querySelectorAll('img[src="/served/logo/p.svg"]').length;
    fireEvent.error(document.querySelector('img[src="/served/logo/p.svg"]') as HTMLImageElement);
    // the variation tile says so; the rule previews below keep drawing their own copy
    expect(screen.getAllByText('Could not load this file')).toHaveLength(1);
    expect(document.querySelectorAll('img[src="/served/logo/p.svg"]')).toHaveLength(before - 1);
  });

  it('draws the generic glyph for an icon whose file is missing', () => {
    render(<DesignSystemView />);
    goTo(/Spacing & icons/);
    const img = document.querySelector('img[src="/served/icons/home.svg"]') as HTMLImageElement;
    expect(img).toBeTruthy();
    fireEvent.error(img);
    expect(document.querySelector('img[src="/served/icons/home.svg"]')).toBeNull();
    expect(screen.getByText('Home')).toBeTruthy();
  });
});

describe('DesignSystemView: search', () => {
  const search = () => screen.getByRole('combobox', { name: 'Search the design system' }) as HTMLInputElement;

  it('finds a token and opens its page', () => {
    render(<DesignSystemView />);
    fireEvent.change(search(), { target: { value: 'clay' } });

    const option = screen.getByRole('option', { name: /Clay/ });
    fireEvent.mouseDown(option);

    expect(screen.getByRole('heading', { name: 'Colors' })).toBeTruthy();
    expect(search().value).toBe('');
  });

  it('tells assistive tech which result is active', () => {
    render(<DesignSystemView />);
    fireEvent.change(search(), { target: { value: 'clay' } });

    const option = screen.getByRole('option', { name: /Clay/ });
    expect(option.id).toBeTruthy();
    expect(search().getAttribute('aria-activedescendant')).toBe(option.id);
    expect(search().getAttribute('aria-autocomplete')).toBe('list');
  });

  it('opens the first hit on Enter and clears on Escape', () => {
    render(<DesignSystemView />);
    fireEvent.change(search(), { target: { value: 'playfair' } });
    fireEvent.keyDown(search(), { key: 'Enter' });
    expect(screen.getByRole('heading', { name: 'Typography' })).toBeTruthy();

    fireEvent.change(search(), { target: { value: 'forest' } });
    fireEvent.keyDown(search(), { key: 'Escape' });
    expect(search().value).toBe('');
  });

  it('says so when nothing matches', () => {
    render(<DesignSystemView />);
    fireEvent.change(search(), { target: { value: 'zzzz' } });
    expect(screen.getByText('Nothing matches "zzzz"')).toBeTruthy();
  });
});

describe('DesignSystemView: Ask agent', () => {
  const input = () => screen.getByLabelText('Ask the agent about your brand') as HTMLInputElement;

  it('suggests a request that names a real colour of this brand', () => {
    render(<DesignSystemView />);
    expect(input().placeholder).toBe('Change any token. Try "make Forest warmer" or "swap the body font"');
  });

  it('suggests something that fits the page, naming real tokens of the brand', () => {
    render(<DesignSystemView />);
    goTo(/Colors/);
    expect(input().placeholder).toBe('Try "make Forest warmer" or "add a darker shade of Sand"');
    goTo(/Typography/);
    expect(input().placeholder).toBe('Try "swap Playfair Display for another font" or "tighten the heading scale"');
    goTo(/UI elements/);
    expect(input().placeholder).toBe('Try "round the buttons more" or "make focus rings Forest"');
    goTo(/Logo/);
    expect(input().placeholder).toBe('Try "make a stacked version of the logo" or "generate a lighter mark"');
    goTo(/Spacing & icons/);
    expect(input().placeholder).toBe('Try "loosen section spacing" or "add a 96 step for heroes"');
  });

  it('keeps the button off until there is something to send', () => {
    render(<DesignSystemView />);
    expect((screen.getByRole('button', { name: 'Ask agent' }) as HTMLButtonElement).disabled).toBe(true);
  });

  const ask = (text: string) => {
    fireEvent.change(input(), { target: { value: text } });
    fireEvent.click(screen.getByRole('button', { name: 'Ask agent' }));
  };

  it('never sends on the first press: it asks first, and says the agent can change the site', () => {
    render(<DesignSystemView />);
    ask('make Forest warmer');

    const group = screen.getByRole('group', { name: 'Send this to the agent?' });
    expect(group.textContent).toContain("can change your site's design directly");
    expect(group.textContent).toContain('not a lock');
    expect(h.chat.sendMessage).not.toHaveBeenCalled();
    expect(input().value).toBe('make Forest warmer');
  });

  it('sends the request after the user confirms, asking the agent to propose first by default', async () => {
    render(<DesignSystemView />);
    ask('make Forest warmer');
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    await screen.findByText('Sent to the agent. Follow along in the chat.');
    const sent = h.chat.sendMessage.mock.calls[0][0] as string;
    expect(sent).toContain('Before you change anything, describe exactly what you would change');
    expect(sent.endsWith('make Forest warmer')).toBe(true);
    expect(input().value).toBe('');
  });

  it('sends the plain request when "propose first" is switched off', async () => {
    render(<DesignSystemView />);
    ask('make Forest warmer');
    fireEvent.click(screen.getByRole('checkbox', { name: 'Propose first, and wait for my OK' }));
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    await screen.findByText('Sent to the agent. Follow along in the chat.');
    expect(h.chat.sendMessage).toHaveBeenCalledWith('make Forest warmer');
  });

  it('sends nothing on Cancel and keeps what was typed', () => {
    render(<DesignSystemView />);
    ask('make Forest warmer');
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));

    expect(h.chat.sendMessage).not.toHaveBeenCalled();
    expect(screen.queryByRole('group', { name: 'Send this to the agent?' })).toBeNull();
    expect(input().value).toBe('make Forest warmer');
  });

  it('does not claim a send while the chat is not connected', async () => {
    h.chat.connectionStatus = 'reconnecting';
    render(<DesignSystemView />);
    ask('make Forest warmer');
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    await screen.findByText('Could not send that. Try again in a moment.');
    expect(h.chat.sendMessage).not.toHaveBeenCalled();
    expect(input().value).toBe('make Forest warmer');
  });

  it('keeps the text and says so when the send fails', async () => {
    h.chat.sendMessage.mockRejectedValue(new Error('offline'));
    render(<DesignSystemView />);
    ask('swap the body font');
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));

    await screen.findByText('Could not send that. Try again in a moment.');
    expect(input().value).toBe('swap the body font');
  });
});

describe('DesignSystemView: the design, and the brand inside it', () => {
  const root = () => document.querySelector('.bk-ds') as HTMLElement;

  it('is the neutral Geist interface, with the brand only in variables for the previews', () => {
    render(<DesignSystemView />);
    const style = root().getAttribute('style') ?? '';
    expect(style).toContain('font-family: var(--font-geist)');
    expect(style).toContain('--bk-primary: #2F4C3C');
    expect(style).toContain('--bk-font-heading');
  });

  it('shows the overview the design has: four stat tiles, five rows, health, banner and recent changes', () => {
    render(<DesignSystemView />);
    for (const label of ['Color tokens', 'Font families', 'Icons', 'Text styles']) expect(screen.getByText(label)).toBeTruthy();
    for (const row of [/Wordmark, mark and favicon rules/, /Palette, tints and live contrast checks/, /full type scale/, /Buttons, forms, cards and notices/, /Rhythm, radius, grid and the icon set/]) {
      expect(screen.getByText(row)).toBeTruthy();
    }
    expect(screen.getByText(/contrast passes AA on .* of .* pairs/)).toBeTruthy();
    expect(screen.getByText('Last change · Forest applied to 14 pages · 2h ago')).toBeTruthy();
    expect(screen.getByText('Recent changes')).toBeTruthy();
    expect(screen.getByText('Warm homes, built well.')).toBeTruthy();
  });

  it('draws the banner and the sample button in the brand colours and fonts', () => {
    render(<DesignSystemView />);
    const banner = screen.getByText('Warm homes, built well.').parentElement as HTMLElement;
    expect(banner.getAttribute('style')).toContain('var(--bk-bg)');
    expect(screen.getByText('Warm homes, built well.').getAttribute('style')).toContain('var(--bk-font-heading');
    expect(screen.getAllByText('Get a quote').pop()!.getAttribute('style')).toContain('var(--bk-primary)');
  });

  it('falls back to the neutral surface when the brand has no background colour', () => {
    h.hook.kit = buildDesignSystem({ wp: { ...WP, colors: [], fonts: [{ slug: 'b', name: 'Body', family: 'Poppins' }] }, md: null, resolveAsset: () => null });
    render(<DesignSystemView />);
    const banner = screen.getByText('Warm homes, built well.').parentElement as HTMLElement;
    expect(banner.getAttribute('style')).toContain('var(--bg-elevated)');
  });

  it('counts only what exists: no components tile, no invented icons', () => {
    h.hook.kit = emptyKit();
    render(<DesignSystemView />);
    expect(screen.queryByText(/Components/i)).toBeNull();
  });

  it('loads the brand fonts from the Fonts Library into the page', () => {
    h.fonts = [{ id: 1, family: 'Poppins', weight: '400', style: 'normal', url: 'https://acme.test/p.woff2' }];
    h.hook.kit = buildDesignSystem({ wp: { ...WP, fonts: [{ slug: 'b', name: 'Body', family: 'Poppins' }] }, md: null, resolveAsset: () => null });
    const { container } = render(<DesignSystemView />);
    expect(container.querySelector('style')?.textContent).toContain('font-family:"Poppins"');
  });

  it('adds no stylesheet when there is nothing to load', () => {
    const { container } = render(<DesignSystemView />);
    expect(container.querySelector('style')).toBeNull();
  });
});

describe('DesignSystemView: UI elements specimens', () => {
  const style = (el: Element) => el.getAttribute('style') ?? '';

  it('lays out the specimens the design has, each under its own title', () => {
    render(<DesignSystemView />);
    goTo(/UI elements/);
    for (const title of ['Buttons', 'Form fields', 'Selection controls', 'Card and chips', 'Notices']) {
      expect(screen.getByRole('heading', { name: title })).toBeTruthy();
    }
    expect(screen.getByText('2 styles · 3 states')).toBeTruthy();
    expect(screen.getByText('default · focused · error')).toBeTruthy();
    expect(screen.getAllByText('Get started')).toHaveLength(3);
    expect(screen.getAllByText('See more')).toHaveLength(3);
    for (const state of ['default', 'hover', 'disabled']) expect(screen.getAllByText(state)).toHaveLength(2);
  });

  it('draws the buttons from the brand tokens: solid, hover, disabled, outlined', () => {
    render(<DesignSystemView />);
    goTo(/UI elements/);
    const [solid, hover, disabled] = screen.getAllByText('Get started');
    expect(style(solid)).toContain('var(--bk-primary,');
    expect(style(hover)).toContain('var(--bk-primary-hover');
    expect(style(disabled)).toContain('var(--bk-surface');
    const [outline] = screen.getAllByText('See more');
    expect(style(outline)).toContain('inset 0 0 0 1.2px var(--bk-primary');
    expect(style(outline)).toContain('transparent');
  });

  it('shows a focused field in the primary colour and an error field in the accent', () => {
    render(<DesignSystemView />);
    goTo(/UI elements/);
    const edge = (label: string) => screen.getByText(label).nextElementSibling as HTMLElement;
    expect(style(edge('Email address'))).toContain('1.5px var(--bk-primary');
    expect(style(edge('Phone number'))).toContain('1.5px var(--accent-red');
    expect(style(edge('Your name'))).toContain('1px var(--bk-soft');
  });

  it('derives the card, muted and notice colours from the palette', () => {
    render(<DesignSystemView />);
    const root = (document.querySelector('.bk-ds') as HTMLElement).getAttribute('style') ?? '';
    for (const token of ['--bk-card', '--bk-muted', '--bk-primary-soft', '--bk-accent-soft', '--bk-accent-ink']) expect(root).toContain(token);
  });

  it("uses the live palette's own card colour when it has one", () => {
    h.hook.kit = buildDesignSystem({ wp: { ...WP, colors: [...WP.colors, { slug: 'card', name: 'Linen', color: '#FFFCF7' }] }, md: null, resolveAsset: () => null });
    render(<DesignSystemView />);
    expect((document.querySelector('.bk-ds') as HTMLElement).getAttribute('style')).toContain('--bk-card: #FFFCF7');
  });

  it('falls back to the neutral panel colours when the brand has none', () => {
    h.hook.kit = buildDesignSystem({ wp: { ...WP, colors: [], fonts: [{ slug: 'b', name: 'Body', family: 'Poppins' }] }, md: null, resolveAsset: () => null });
    render(<DesignSystemView />);
    goTo(/UI elements/);
    expect(style(screen.getAllByText('Get started')[0])).toContain('var(--bk-primary, var(--G3-DM))');
    expect((document.querySelector('.bk-ds') as HTMLElement).getAttribute('style') ?? '').not.toContain('--bk-card');
  });
});

describe('DesignSystemView: the radius the brand gives its controls', () => {
  const radiusOf = () => ((document.querySelector('.bk-ds') as HTMLElement).getAttribute('style') ?? '').match(/--bk-radius: ([^;]+);/)?.[1];
  const withRadius = (radius: { slug: string; name: string; size: string }[]) => {
    h.hook.kit = buildDesignSystem({ wp: { ...WP, radius }, md: parseBrandKitMd(GUIDE), resolveAsset: () => null });
    render(<DesignSystemView />);
  };

  it('prefers the brand button radius', () => {
    withRadius([{ slug: 'sm', name: 'Sm', size: '0' }, { slug: 'button', name: 'Button', size: '12px' }]);
    expect(radiusOf()).toBe('12px');
  });

  it('otherwise takes the middle step, not the first, and ignores a pill', () => {
    withRadius([{ slug: 'sm', name: 'Sm', size: '0' }, { slug: 'md', name: 'Md', size: '0.125rem' }, { slug: 'lg', name: 'Lg', size: '0.25rem' }, { slug: 'full', name: 'Full', size: '9999px' }]);
    expect(radiusOf()).toBe('0.125rem');
  });

  it('sets none when the brand has no radius, so controls keep the design default', () => {
    withRadius([]);
    expect(radiusOf()).toBeUndefined();
  });
});

describe('DesignSystemView: Spacing & icons design', () => {
  it('titles the sections as the design does, with real counts', () => {
    render(<DesignSystemView />);
    goTo(/Spacing & icons/);
    for (const title of ['Spacing scale', 'Corner radius', 'Layout grid', 'Icon set']) expect(screen.getByRole('heading', { name: title })).toBeTruthy();
    expect(screen.getByText('2 steps')).toBeTruthy();
    expect(screen.getByText('2 icons · 1.5 px stroke')).toBeTruthy();
  });

  it('draws one bar per measurable step, longer for a bigger step', () => {
    render(<DesignSystemView />);
    goTo(/Spacing & icons/);
    const bars = [...document.querySelectorAll('main ul li > span[aria-hidden="true"]')] as HTMLElement[];
    expect(bars).toHaveLength(2);
    const px = (el: HTMLElement) => parseFloat(el.style.width);
    expect(px(bars[1])).toBeGreaterThan(px(bars[0]));
  });

  it('draws one content bar from the live widths, and ignores a column count from the guide', () => {
    h.hook.kit = buildDesignSystem({ wp: WP, md: parseBrandKitMd(GUIDE.replace('## Icons', '## Layout\n- 12 column grid\n## Icons')), resolveAsset: () => null });
    render(<DesignSystemView />);
    goTo(/Spacing & icons/);
    expect(screen.getByText('1280 px · 24 px gutters')).toBeTruthy();
    expect(screen.queryByText(/12 columns/)).toBeNull();
  });

  it('gives a known icon name its glyph and an unknown one a neutral glyph', () => {
    h.hook.kit = buildDesignSystem({ wp: WP, md: parseBrandKitMd(GUIDE.replace('- Call', '- Call\n- Zorbulate')), resolveAsset: () => null });
    render(<DesignSystemView />);
    goTo(/Spacing & icons/);
    expect(screen.getByText('Zorbulate')).toBeTruthy();
    expect(document.querySelectorAll('main ul svg').length).toBeGreaterThanOrEqual(2);
  });
});

describe('DesignSystemView: the change history of the live design', () => {
  const KEY = 'wpos-design-system-history:acme.test';
  beforeEach(() => window.localStorage.clear());

  it('shows nothing the first time: a read only sets the baseline', () => {
    h.hook.kit = buildDesignSystem({ wp: WP, md: null, resolveAsset: () => null });
    render(<DesignSystemView />);
    expect(screen.queryByText('Recent changes')).toBeNull();
    expect(window.localStorage.getItem(KEY)).toBeTruthy();
  });

  it('shows a colour that changed since the last read in the card, the last-change line and the footer', () => {
    // the panel last saw Forest as #111111
    window.localStorage.setItem(KEY, JSON.stringify({
      snapshot: { 'color:primary:Forest': { label: 'Forest', value: '#111111' } }, entries: [],
    }));
    h.hook.kit = buildDesignSystem({ wp: WP, md: null, resolveAsset: () => null });
    render(<DesignSystemView />);

    expect(screen.getByText('Recent changes')).toBeTruthy();
    expect(screen.getAllByText('Forest color switched to #2F4C3C').length).toBeGreaterThan(0);
    expect(screen.getAllByText('just now').length).toBeGreaterThan(0);
    expect(within(nav()).getByText('updated just now')).toBeTruthy();
  });

  it('puts the guide\'s own change log in a separate card marked as the guide\'s', () => {
    h.hook.kit = buildDesignSystem({ wp: WP, md: parseBrandKitMd(GUIDE), resolveAsset: (p) => `/served/${p}` });
    render(<DesignSystemView />);
    expect(screen.getByText('Forest applied to 14 pages')).toBeTruthy();
    expect(screen.getAllByText('From the guide').length).toBeGreaterThan(0);
  });
});
