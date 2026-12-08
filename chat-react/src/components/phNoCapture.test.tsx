/**
 * Pins the PostHog session-replay exclusions on the Files panel and the
 * connector credential forms. rrweb blocks every element matching
 * `.ph-no-capture` (blockSelector in ReactChatPage.php), so each of these must
 * carry the class on its OWN root: the three credential modals are portalled
 * out of the panel tree, so nothing above them can cover them.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

vi.mock('../services/hostingApi', async (orig) => ({
  ...(await orig<typeof import('../services/hostingApi')>()),
  listHostingProviders: vi.fn(async () => [{
    id: 'kinsta',
    label: 'Kinsta',
    docsUrl: 'https://example.com',
    fields: [{ name: 'api_key', label: 'API key', secret: true }],
    tools: [],
    connection: null,
  }]),
}));

vi.mock('../hooks/useSiteMedia', () => ({
  useSiteMedia: () => ({ media: [], loading: false, error: null, refresh: vi.fn(), remove: vi.fn(), removeMultiple: vi.fn() }),
}));
vi.mock('../hooks/useSiteFonts', () => ({
  useSiteFonts: () => ({ fonts: [], loading: false, error: null, refresh: vi.fn(), remove: vi.fn() }),
}));
vi.mock('../hooks/useWorkspaceFiles', () => ({
  useWorkspaceFiles: () => ({ files: [], loading: false, error: null, refresh: vi.fn() }),
}));
vi.mock('../hooks/useSiteCodeFiles', () => ({
  useSiteCodeFiles: () => ({ entries: [], loading: false, error: null, refresh: vi.fn() }),
}));
vi.mock('../context/ChatContext', () => ({
  useChat: () => new Proxy({}, { get: () => vi.fn() }),
}));

import { MediaGalleryPanel } from './panels/MediaGalleryPanel';
import { ConnectorDetailModal } from './SettingsPanel';
import { ComposioSetupModal } from './modals/ComposioSetupModal';
import { HostingConnectorRows } from './settings/HostingConnectors';

afterEach(cleanup);

describe('ph-no-capture on the Files panel and connector credential forms', () => {
  it('Files panel: the panel root carries it', () => {
    const { container } = render(<MediaGalleryPanel />);
    const root = container.firstElementChild as HTMLElement;
    expect(root.classList.contains('ph-no-capture')).toBe(true);
    // The search box and file list sit inside it.
    expect(root.querySelector('input')).not.toBeNull();
  });

  it('first-party connector card (token / key pair fields): the modal root carries it', () => {
    render(
      <ConnectorDetailModal
        connector={{ name: 'Figma', mcpId: 'figma', status: 'configure', icon: () => null, category: 'configurable' }}
        onClose={() => {}}
      />,
    );
    const dialogRoot = screen.getByText('Figma').closest('.ph-no-capture');
    expect(dialogRoot).not.toBeNull();
    expect((dialogRoot as HTMLElement).className).toMatch(/\binset-0\b/);
  });

  it('Composio BYO credentials modal: the modal root carries it', () => {
    render(
      <ComposioSetupModal
        toolkit={{ slug: 'jotform', name: 'Jotform', supported_schemes: ['API_KEY'] }}
        onClose={() => {}}
        onCreated={() => {}}
      />,
    );
    const root = document.querySelector('.ewb-composio-modal') as HTMLElement;
    expect(root).not.toBeNull();
    expect(root.classList.contains('ph-no-capture')).toBe(true);
    expect(root.querySelector('input')).not.toBeNull();
  });

  it('hosting provider credentials modal: the modal root carries it', async () => {
    render(<HostingConnectorRows query="" canConnect canDisconnect />);
    const connect = await screen.findByRole('button', { name: /connect/i });
    fireEvent.click(connect);
    await waitFor(() => expect(document.querySelector('.ewb-composio-modal')).not.toBeNull());
    const root = document.querySelector('.ewb-composio-modal') as HTMLElement;
    expect(root.classList.contains('ph-no-capture')).toBe(true);
    expect(root.querySelector('input[type="password"]')).not.toBeNull();
  });
});
