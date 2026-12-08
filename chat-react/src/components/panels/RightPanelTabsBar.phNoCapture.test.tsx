/**
 * Pins that a tab named after the customer's own content (an opened file, code
 * file or skill) is blocked from PostHog session replay, while the fixed tabs
 * stay readable. The name sits on the pill as text AND in title / aria-label
 * (and the close X's aria-label, inside the pill); masking only hides text nodes, so the whole
 * pill carries ph-no-capture (rrweb blockSelector in ReactChatPage.php).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';

vi.mock('../../context/LayoutContext', () => ({ useLayout: () => ({ rightPanelCollapsed: false, toggleRightPanelCollapsed: () => {} }) }));
vi.mock('../../context/ChatContext', () => ({ useChat: () => ({ credits: null }) }));

import { RightPanelTabsBar, type RightPanelTab } from './RightPanelTabsBar';

afterEach(cleanup);

const TABS: RightPanelTab[] = [
  { id: 'library', label: 'Files', icon: 'folder' },
  { id: 'preview', label: 'Preview', icon: 'monitor' },
  { id: 'doc:d1', label: 'atif-photo-1.jpg', icon: 'file-image' },
  { id: 'code:c1', label: 'my-snippet.php', icon: 'code' },
  { id: 'skill:s1', label: 'Client onboarding', icon: 'stars' },
];

const pill = (name: string) => screen.getByRole('button', { name });

describe('ph-no-capture on right panel tab pills', () => {
  it('blocks file, code and skill pills, name attributes included', () => {
    render(<RightPanelTabsBar tabs={TABS} activeId="doc:d1" onTabClick={() => {}} onTabClose={() => {}} />);
    for (const name of ['atif-photo-1.jpg', 'my-snippet.php', 'Client onboarding']) {
      const p = pill(name);
      expect(p.classList.contains('ph-no-capture')).toBe(true);
      // The attributes that repeat the name sit on the blocked pill itself (the
      // close X, when the bar is wide enough to draw it, is inside it too).
      expect(p.getAttribute('title')).toBe(name);
      expect(p.getAttribute('aria-label')).toBe(name);
    }
  });

  it('leaves the fixed tabs readable', () => {
    render(<RightPanelTabsBar tabs={TABS} activeId="library" onTabClick={() => {}} onTabClose={() => {}} />);
    expect(pill('Files').classList.contains('ph-no-capture')).toBe(false);
    expect(pill('Preview').classList.contains('ph-no-capture')).toBe(false);
  });
});
