/**
 * Site Agents -> Try it: "Test as" shows which mode is active.
 *
 * Reported: clicking "A user..." left "Me" looking selected, because the chip only followed the chosen user, and opening the
 * search chose no one yet. The chip is now current while the search is open (and once a user is picked); "Me" and
 * "Logged-out visitor" stand down meanwhile; closing the search or picking Me restores it.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import globalCss from '../../../styles/globals.css?raw';

vi.mock('../../../services/receptionistApi', () => ({
  receptionistApi: { users: () => Promise.resolve({ users: [] }), previewSession: vi.fn() },
}));
vi.mock('../../../i18n/react', () => {
  const t = (k: string) => k;
  return { useT: () => ({ t }) };
});

import { TestChat } from './TestChat';

afterEach(cleanup);
Element.prototype.scrollTo = (() => {}) as never;

const radio = (name: string) => screen.getByRole('radio', { name: new RegExp(name) });

describe('Test as', () => {
  it('starts on Me', () => {
    render(<TestChat color="#000" greeting="Hi" suggestions={[]} siteUrl="https://x.test" />);
    expect(radio('asMe')).toHaveAttribute('aria-checked', 'true');
    expect(radio('asUser')).toHaveAttribute('aria-checked', 'false');
  });

  it('clicking "A user…" marks it selected and un-marks Me', () => {
    render(<TestChat color="#000" greeting="Hi" suggestions={[]} siteUrl="https://x.test" />);
    fireEvent.click(radio('asUser'));
    expect(radio('asUser')).toHaveAttribute('aria-checked', 'true');
    expect(radio('asMe')).toHaveAttribute('aria-checked', 'false');
    expect(radio('asAnon')).toHaveAttribute('aria-checked', 'false');
  });

  it('picking Me again, or closing the search, brings Me back', () => {
    render(<TestChat color="#000" greeting="Hi" suggestions={[]} siteUrl="https://x.test" />);
    fireEvent.click(radio('asUser'));
    fireEvent.click(radio('asMe'));
    expect(radio('asMe')).toHaveAttribute('aria-checked', 'true');
    expect(radio('asUser')).toHaveAttribute('aria-checked', 'false');
    fireEvent.click(radio('asUser'));
    fireEvent.click(radio('asUser'));
    expect(radio('asMe')).toHaveAttribute('aria-checked', 'true');
  });
});

describe('Site Agents fields in dark theme', () => {
  it('keep their text colour over the host page and the browser autofill', () => {
    const rule = /\.rcp\.rcp-layer input:not\(\[type="range"\]\):not\(\[type="color"\]\),[\s\S]*?\{([^}]*)\}/.exec(globalCss)?.[1] ?? '';
    expect(rule).toMatch(/color:\s*var\(--G3-DM\)\s*!important/);
    expect(rule).toMatch(/-webkit-text-fill-color:\s*var\(--G3-DM\)/);
    expect(globalCss).toMatch(/\.rcp input:-webkit-autofill[\s\S]*?-webkit-text-fill-color:\s*var\(--G3-DM\)\s*!important/);
  });
});
