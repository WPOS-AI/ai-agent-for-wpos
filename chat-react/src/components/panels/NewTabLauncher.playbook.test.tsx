/**
 * The Playbook row in the New tab launcher.
 *
 * The row was filtered out unconditionally while the panel was unfinished.
 * Now it ships, so it has to show like any other surface: listed by default,
 * gone once its tab is already open, and gone when an agency withholds it.
 */

import * as React from 'react';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';

const h = vi.hoisted(() => ({ hidden: [] as string[], withheld: false }));

vi.mock('../../context/LayoutContext', () => ({
  useLayout: () => ({ setActiveRightPanel: vi.fn(), setSettingsInitialTab: vi.fn() }),
}));
vi.mock('../../context/ChatContext', () => ({
  useChat: () => ({
    conversations: [], selectConversation: vi.fn(), currentTodos: [], openSkillTab: vi.fn(),
    attachExistingFile: vi.fn(), attachedFiles: [],
  }),
}));
vi.mock('../../hooks/useSkills', () => ({ useSkills: () => ({ skills: [] }) }));
vi.mock('../../hooks/useSiteMedia', () => ({ useSiteMedia: () => ({ media: [] }) }));
vi.mock('../../hooks/useMemberPermissions', () => ({ useMemberPermissions: () => ({}) }));
vi.mock('../../hooks/usePanelPreview', () => ({ usePanelPreview: () => false }));
vi.mock('../../services/api', async (importOriginal) => {
  const real = await importOriginal<typeof import('../../services/api')>();
  return { ...real, ticketsApi: { listCached: () => Promise.resolve({ tickets: [], total: 0 }) } };
});
vi.mock('../../services/composioApi', () => ({
  getCachedComposioCatalog: () => [],
  getCachedComposioConnections: () => [],
}));
vi.mock('../../constants/panelCapabilities', async (importOriginal) => {
  const real = await importOriginal<typeof import('../../constants/panelCapabilities')>();
  return {
    ...real,
    hiddenPanelKeys: () => h.hidden,
    withheldPanelsAreHidden: () => h.withheld,
  };
});

import { NewTabLauncher } from './NewTabLauncher';

afterEach(() => {
  cleanup();
  h.hidden = [];
  h.withheld = false;
});

describe('NewTabLauncher Playbook row', () => {
  it('lists Playbook by default', () => {
    render(<NewTabLauncher />);
    expect(screen.getByText('Playbook')).toBeTruthy();
  });

  it('drops the row once the Playbook tab is already open', () => {
    render(<NewTabLauncher openTabIds={['playbook']} />);
    expect(screen.queryByText('Playbook')).toBeNull();
  });

  it('drops the row when the agency withholds the Playbook', () => {
    h.hidden = ['playbook'];
    h.withheld = true;
    render(<NewTabLauncher />);
    expect(screen.queryByText('Playbook')).toBeNull();
  });
});
