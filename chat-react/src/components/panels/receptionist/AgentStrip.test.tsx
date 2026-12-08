/**
 * The row of this site's assistants: it scrolls sideways once there are more than fit, with back / next
 * arrows shown only when something is hidden; "+ New assistant" stays pinned at the end.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';

vi.mock('../../../context/ChatContext', () => ({ useChat: () => ({ pushNotification: vi.fn(), dismissNotification: vi.fn() }) }));
vi.mock('../../../services/receptionistApi', () => ({ receptionistApi: {}, errorText: (_e: unknown, f: string) => f }));
vi.mock('../../../i18n/react', () => {
  const t = (k: string) => k;
  return { useT: () => ({ t }) };
});

import { AgentStrip } from './ReceptionistPanel';

const agent = (id: string, name: string) => ({ id, name, template: 'receptionist', status: 'live', shown: true }) as never;
const agents = [agent('a1', 'Alpha'), agent('a2', 'Beta'), agent('a3', 'Gamma')];

// jsdom has no layout: give the scroller a width that overflows (or fits) on demand.
let scrollWidth = 500;
const scrollBy = vi.fn();
beforeEach(() => {
  scrollWidth = 500;
  scrollBy.mockReset();
  Object.defineProperty(HTMLElement.prototype, 'clientWidth', { configurable: true, get: () => 200 });
  Object.defineProperty(HTMLElement.prototype, 'scrollWidth', { configurable: true, get: () => scrollWidth });
  Element.prototype.scrollIntoView = (() => {}) as never;
  Element.prototype.scrollBy = scrollBy as never;
});
afterEach(cleanup);

describe('AgentStrip', () => {
  it('shows every assistant, marks the current one, and switches when another is chosen', () => {
    const onSwitch = vi.fn();
    render(<AgentStrip agents={agents} currentId="a2" canAdd onSwitch={onSwitch} onNew={vi.fn()} />);
    const tabs = screen.getAllByRole('tab');
    expect(tabs.map((t) => t.textContent)).toEqual([expect.stringContaining('Alpha'), expect.stringContaining('Beta'), expect.stringContaining('Gamma')]);
    expect(tabs[1]).toHaveAttribute('aria-selected', 'true');
    fireEvent.click(tabs[1]); // the current one does nothing
    expect(onSwitch).not.toHaveBeenCalled();
    fireEvent.click(tabs[2]);
    expect(onSwitch).toHaveBeenCalledWith('a3');
  });

  it('"+ New assistant" is there while a site can have more, and opens the wizard', () => {
    const onNew = vi.fn();
    const view = render(<AgentStrip agents={agents} currentId="a1" canAdd onSwitch={vi.fn()} onNew={onNew} />);
    fireEvent.click(screen.getByText('receptionist.agents.new'));
    expect(onNew).toHaveBeenCalledTimes(1);
    view.rerender(<AgentStrip agents={agents} currentId="a1" canAdd={false} onSwitch={vi.fn()} onNew={onNew} />);
    expect(screen.queryByText('receptionist.agents.new')).toBeNull();
  });

  it('arrows appear only when something is hidden, and scroll the row', () => {
    render(<AgentStrip agents={agents} currentId="a1" canAdd onSwitch={vi.fn()} onNew={vi.fn()} />);
    // Overflowing and at the start: only "next".
    expect(screen.queryByLabelText('receptionist.agents.back')).toBeNull();
    fireEvent.click(screen.getByLabelText('receptionist.agents.next'));
    expect(scrollBy).toHaveBeenCalledWith(expect.objectContaining({ left: expect.any(Number) }));
    expect(scrollBy.mock.calls[0][0].left).toBeGreaterThan(0);
  });

  it('no arrows when everything fits', () => {
    scrollWidth = 200;
    render(<AgentStrip agents={agents} currentId="a1" canAdd onSwitch={vi.fn()} onNew={vi.fn()} />);
    expect(screen.queryByLabelText('receptionist.agents.next')).toBeNull();
    expect(screen.queryByLabelText('receptionist.agents.back')).toBeNull();
  });
});
