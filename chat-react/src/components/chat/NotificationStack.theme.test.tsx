import { afterEach, describe, it, expect } from 'vitest';
import * as React from 'react';
import { cleanup, render } from '@testing-library/react';
// `?raw` rather than node:fs, as attachmentBadge.theme.test.ts explains.
import css from '../../styles/globals.css?raw';
import stackSrc from './NotificationStack.tsx?raw';
import inputSrc from './ChatInput.tsx?raw';
import { NotificationStack, type TasksSummary } from './NotificationStack';

/**
 * The Tasks panel and the banners above the composer follow the light theme.
 *
 * Both were built in dark and carried hexes the light token swap could not
 * reach. In light the panel was a white card of white rows with no edge between
 * them and no lift off the canvas, the rest-state greys (#797979) were the dark
 * ramp's, and the sub-step greys kept dark's order, so a queued step read
 * stronger than a finished one. The fix is the design system's own rule: a
 * token whose dark value is the exact hex it replaces, and a light value.
 *
 * So what this pins is (1) the components paint through those tokens, and
 * (2) every token they lean on has a value in BOTH theme blocks, because a
 * token missing from the light block silently renders its dark value.
 */

afterEach(cleanup);

/** Body of the first rule whose selector is exactly `selector`. */
function block(selector: string): string {
  const at = css.indexOf(`${selector} {`);
  expect(at, `${selector} block missing from globals.css`).toBeGreaterThan(-1);
  return css.slice(at, css.indexOf('\n}', at));
}

function tokenValue(body: string, name: string): string | undefined {
  return new RegExp(`${name.replace(/[-]/g, '\\-')}:\\s*([^;]+);`).exec(body)?.[1].trim();
}

const DARK = () => block(':root');
const LIGHT = () => block(':root[data-theme="light"]');

const NEW_TOKENS: Record<string, string> = {
  '--task-row-bg': '#1A1A1A',
  '--substep-done-fg': '#8C8C8C',
  '--substep-queued': '#5E5E5E',
  '--notif-close-hover-filter': 'brightness(1.25)',
};

describe('theme tokens behind the Tasks panel and banners', () => {
  it.each(Object.entries(NEW_TOKENS))('%s keeps its exact dark value and has its own light one', (name, dark) => {
    expect(tokenValue(DARK(), name), 'dark must stay pixel-identical').toBe(dark);
    const light = tokenValue(LIGHT(), name);
    expect(light, `${name} has no light value, so light renders the dark one`).toBeDefined();
    expect(light).not.toBe(dark);
  });

  it('light keeps a queued sub-step fainter than a finished one', () => {
    // Faintest and muted rungs of the light G ramp.
    expect(tokenValue(LIGHT(), '--substep-queued')).toBe(tokenValue(LIGHT(), '--G0-DM'));
    expect(tokenValue(LIGHT(), '--substep-done-fg')).toBe(tokenValue(LIGHT(), '--G1-DM'));
  });

  it('the hover filter token is what the dismiss X actually uses', () => {
    expect(css).toMatch(/\.ewb-notif-close:hover\s*\{\s*filter:\s*var\(--notif-close-hover-filter\);/);
  });
});

const summary: TasksSummary = {
  active: 2,
  running: 1,
  items: [
    { text: 'Build chapters', status: 'running' },
    { text: 'Verify with screenshots', status: 'pending' },
  ],
};

describe('the Tasks panel paints through tokens', () => {
  it('lifts off the canvas the way the composer does', () => {
    const { container } = render(<NotificationStack notifications={[]} onDismiss={() => {}} tasks={summary} />);
    const card = container.querySelector<HTMLElement>('.ewb-task-pill')!.parentElement!;
    expect(card.style.boxShadow).toBe('var(--composer-shadow)');
  });

  it('sets each row a step down from the panel, not the same white', () => {
    const { getByText } = render(<NotificationStack notifications={[]} onDismiss={() => {}} tasks={summary} />);
    const row = getByText('Verify with screenshots').closest('.group\\/row') as HTMLElement;
    expect(row.style.backgroundColor).toBe('var(--task-row-bg)');
  });

  it('draws a resting title in the themed grey, and a running one in body text', () => {
    const { getByText } = render(<NotificationStack notifications={[]} onDismiss={() => {}} tasks={summary} />);
    expect(getByText('Verify with screenshots').style.color).toBe('var(--G1-DM)');
    expect(getByText('Build chapters').style.color).toBe('var(--text-body)');
  });

  it('carries no dark-only greys in its source', () => {
    // #797979 survives only inside a comment naming the G1 value.
    const code = stackSrc.replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
    for (const hex of ['#797979', '#5E5E5E', '#8C8C8C']) {
      expect(code, `${hex} is a dark-ramp grey with no light counterpart`).not.toContain(hex);
    }
  });
});

describe('banners above the composer', () => {
  it('an info banner uses the themed grey, and its X the themed hover', () => {
    const { getByText, getByLabelText } = render(
      <NotificationStack notifications={[{ id: 'n', type: 'info', message: 'Heads up' }]} onDismiss={() => {}} />,
    );
    expect(getByText('Heads up').style.color).toBe('var(--G1-DM)');
    const x = getByLabelText('Dismiss notification');
    expect(x.className).toContain('ewb-notif-close');
    expect(x.className, 'a hard-coded brighten washes the X out on white').not.toContain('hover:brightness-125');
  });

  it('the compaction strip colours its icon with tokens, not the dark hexes', () => {
    const line = inputSrc.split(/\r?\n/).find((l) => l.includes('mapped.iconColor = done'));
    expect(line).toBeDefined();
    expect(line).toContain("'var(--status-success-accent)'");
    expect(line).toContain("'var(--accent-orange)'");
    // …whose dark values are the hexes they replaced.
    expect(tokenValue(DARK(), '--status-success-accent')).toBe('#6EC095');
    expect(tokenValue(DARK(), '--accent-orange')).toBe('#f97316');
  });
});
