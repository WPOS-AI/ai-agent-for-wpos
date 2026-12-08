/**
 * With four tabs open the pill labels ellipsize ("Se…", "Pr…", "Su…", "Re…"),
 * so each pill must still carry its full name as a hover tooltip and as its
 * accessible name (ISS-1638 QA).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, render, screen } from '@testing-library/react';

vi.mock('../../context/LayoutContext', () => ({ useLayout: () => ({ rightPanelCollapsed: false, toggleRightPanelCollapsed: () => {} }) }));
vi.mock('../../context/ChatContext', () => ({ useChat: () => ({ credits: null }) }));

import { RightPanelTabsBar, type RightPanelTab } from './RightPanelTabsBar';

afterEach(cleanup);

const TABS: RightPanelTab[] = [
  { id: 'settings', label: 'Settings', icon: 'settings' },
  { id: 'preview', label: 'Preview', icon: 'monitor' },
  { id: 'support', label: 'Support', icon: 'support' },
  { id: 'bug', label: 'Report a Bug', icon: 'bug' },
];

describe('right panel tab names', () => {
  it('every pill carries its full name as title and accessible name', () => {
    render(<RightPanelTabsBar tabs={TABS} activeId="settings" onTabClick={() => {}} onTabClose={() => {}} />);
    for (const t of TABS) {
      const pill = screen.getByRole('button', { name: t.label });
      expect(pill).toHaveAttribute('title', t.label);
    }
  });

  it('a withheld pill names why in both', () => {
    render(<RightPanelTabsBar tabs={[{ id: 'support', label: 'Support', icon: 'support', disabled: true, disabledReason: 'Disabled by handoff' }]} activeId={null} onTabClick={() => {}} />);
    const pill = screen.getByRole('button', { name: 'Support — Disabled by handoff' });
    expect(pill).toHaveAttribute('title', 'Support — Disabled by handoff');
  });
});
