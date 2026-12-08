import { afterEach, describe, it, expect } from 'vitest';
import { cleanup, fireEvent, render } from '@testing-library/react';
import { CONNECTORS, connectorIcon, composioRowIcon, connectabilityOf, isAllowedConnector } from './SettingsPanel';
import { connectorBlurbEnglish } from '../utils/connectorBlurbs';
import digitalOceanSvg from '../assets/connectors/digitalocean.svg?raw';
import { HOSTING_DOMAINS } from '../services/hostingApi';

/**
 * Connector marks, matched to the account dashboard (user-app).
 *
 * Google Stitch and WooCommerce are logo FILES both apps ship, byte for byte.
 * The dashboard draws them on a fixed #1f1f1f tile. The plugin put a theme
 * token behind them instead, light grey in light mode, and the Stitch logo is
 * a transparent PNG, so the same logo showed on a pale tile here and a dark
 * one there.
 */
afterEach(cleanup);

const byId = (mcpId: string) => CONNECTORS.find((c) => c.mcpId === mcpId)!;
const tileBg = (el: Element | null) => (el as HTMLElement | null)?.style.backgroundColor;
const DASHBOARD_TILE = 'rgb(31, 31, 31)'; // #1f1f1f

describe('connector marks', () => {
  it('draws Google Stitch and WooCommerce on the dashboard’s dark tile, from the first-party rows', () => {
    for (const id of ['stitch', 'woocommerce']) {
      const { container } = render(connectorIcon(byId(id), new Map()));
      const img = container.querySelector('img');
      expect(img, id).toBeTruthy();
      expect(tileBg(img), id).toBe(DASHBOARD_TILE);
      cleanup();
    }
  });

  it('draws them the same way when they come through as Composio rows', () => {
    const { container } = render(composioRowIcon('woocommerce'));
    expect(tileBg(container.querySelector('img'))).toBe(DASHBOARD_TILE);
  });

  it('draws Figma as the dashboard does, not Composio’s catalog logo', () => {
    // A catalog logo for "figma" is exactly what used to win.
    const catalog = new Map([['figma', 'https://composio.test/figma.png']]);
    const { container } = render(connectorIcon(byId('figma-official'), catalog));
    expect(container.querySelector('img'), 'no catalog image').toBeNull();
    expect(container.querySelector('svg path[fill="#FF7262"]'), 'the five-shape mark').toBeTruthy();
  });
});

describe('Composio row logos', () => {
  it('draws Calendly with the catalog logo, matching the dashboard (not a pinned favicon)', () => {
    const { container } = render(composioRowIcon('calendly', 'https://logos.test/calendly.png'));
    expect(container.querySelector('img')?.getAttribute('src')).toBe('https://logos.test/calendly.png');
  });

  it('falls back to the shipped brand favicon, then the letter tile, when the logo fails to load', () => {
    const { container } = render(composioRowIcon('kinsta', 'https://logos.test/kinsta.png'));
    fireEvent.error(container.querySelector('img')!);
    const src = container.querySelector('img')?.getAttribute('src') ?? '';
    // The fallback is the favicon shipped in the plugin, never a Google favicon URL.
    expect(src).toContain('kinsta.com');
    expect(src).not.toContain('google.com');
    fireEvent.error(container.querySelector('img')!);
    expect(container.querySelector('img')).toBeNull();
    expect(container.textContent).toMatch(/K/i);
  });

  it('goes straight to the letter tile when no favicon is shipped for the brand (no remote favicon fetch)', () => {
    const { container } = render(composioRowIcon('acme', 'https://logos.test/acme.png'));
    fireEvent.error(container.querySelector('img')!);
    expect(container.querySelector('img')).toBeNull();
    expect(container.textContent).toMatch(/A/i);
  });
});

describe('Composio connectability', () => {
  it('treats DCR toolkits (dcr_oauth, e.g. Mobbin) as one-click, like managed auth', () => {
    expect(connectabilityOf({ dcr_oauth: true })).toBe('managed');
    expect(connectabilityOf({ composio_managed_auth: true })).toBe('managed');
  });

  it('still needs credentials when neither flag is set', () => {
    expect(connectabilityOf({ supported_schemes: ['API_KEY'] })).toBe('byo');
    expect(connectabilityOf({ supported_schemes: [] })).toBe('unsupported');
  });
});

describe('PostHog connector', () => {
  it('is in the curated list by its Composio name and slug', () => {
    expect(isAllowedConnector('PostHog', 'posthog')).toBe(true);
  });

  it('Mobbin (an underscored slug) shows its curated line', () => {
    expect(connectorBlurbEnglish('Mobbin MCP', 'catalog copy', 'mobbin_mcp'))
      .toBe('Browse app screens, flows, and UI design patterns.');
  });
});

describe('hosting provider marks', () => {
  const favicon = (domain: string) => `https://www.google.com/s2/favicons?domain=${domain}&sz=64`;

  it('DigitalOcean uses its shipped brand mark, not the black favicon that vanishes on the dark tile', () => {
    const { container } = render(composioRowIcon('digitalocean', favicon(HOSTING_DOMAINS.digitalocean)));
    const img = container.querySelector('img');
    // Vite inlines a file this small as a data URL, so read the image itself.
    const src = decodeURIComponent(img?.getAttribute('src') ?? '');
    expect(src).toContain('<title>DigitalOcean</title>');
    expect(src).toContain('#0080FF');
    expect(src).not.toContain('google.com/s2/favicons');
    expect(tileBg(img)).toBe(DASHBOARD_TILE);
    expect(img?.style.width).toBe('35px');
    expect(img?.style.height).toBe('35px');
  });

  it('the shipped mark is the DigitalOcean logo itself, unmodified: brand blue, a plain vector, no black fill', () => {
    expect(digitalOceanSvg).toContain('fill="#0080FF"');
    expect(digitalOceanSvg).toContain('<title>DigitalOcean</title>');
    expect(digitalOceanSvg).not.toMatch(/fill="(#000|#000000|black)"/i);
    expect(digitalOceanSvg).not.toMatch(/<image/i); // a vector, not an embedded bitmap
    expect(digitalOceanSvg).toContain('viewBox="0 0 24 24"'); // the published artboard, no added margin
    expect(digitalOceanSvg).toContain('M12.04 0C5.408-.02.005 5.37.005 11.992'); // the published outline
  });

  it('every other hosting provider keeps its brand favicon', () => {
    for (const [id, domain] of Object.entries(HOSTING_DOMAINS)) {
      if (id === 'digitalocean') continue;
      const { container } = render(composioRowIcon(id, favicon(domain)));
      expect(container.querySelector('img')?.getAttribute('src'), id).toBe(favicon(domain));
      cleanup();
    }
  });
});
