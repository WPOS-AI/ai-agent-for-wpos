/**
 * Settings "Default mode" vs the per-chat provider picker (PR #472 review H4,
 * L1, L2), through the real ChatProvider and the real Settings preferences.
 *
 * The account default and the current chat's selection are different things:
 * Settings writes only the account default (set_default_model on a per-chat
 * backend, legacy set_model otherwise) and the picker writes only the current
 * chat (set_runtime_selection). A reconnect must not turn either into the
 * other.
 */
import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';

type Handler = (msg: unknown) => void;
const handlers = new Map<string, Set<Handler>>();
const connectHandlers = new Set<() => void>();
const disconnectHandlers = new Set<() => void>();
const emit = (type: string, msg: Record<string, unknown> = {}) => {
  handlers.get(type)?.forEach((h) => h({ type, ...msg }));
};

const base: Record<string, unknown> = {
  on(type: string, fn: Handler) {
    if (!handlers.has(type)) handlers.set(type, new Set());
    handlers.get(type)!.add(fn);
    return () => handlers.get(type)?.delete(fn);
  },
  onConnect: (fn: () => void) => { connectHandlers.add(fn); return () => connectHandlers.delete(fn); },
  onFlush: () => () => {},
  onDisconnect: (fn: () => void) => { disconnectHandlers.add(fn); return () => disconnectHandlers.delete(fn); },
  onError: () => () => {},
  connect: () => Promise.resolve(),
  retryMcpSetupSilently: () => false,
  conversationId: null,
  setModel: vi.fn(),
  setDefaultModel: vi.fn(() => true),
  setRuntimeSelection: vi.fn(() => true),
  getRuntimeSelection: vi.fn(),
};
const wsFn = (name: string) => base[name] as ReturnType<typeof vi.fn>;

const fakeWs = new Proxy(base, {
  get(target, prop) {
    if (prop in target) return target[prop as string];
    return () => undefined;
  },
});

vi.mock('@/services/websocket', () => ({
  WebSocketService: class {},
  getWebSocketService: () => fakeWs,
  destroyWebSocketService: () => {},
  parkWebSocketService: () => {},
  hasParkedWebSocket: () => false,
  takeParkedWebSocketService: () => false,
}));

const okJson = () =>
  Promise.resolve({
    ok: true,
    status: 200,
    headers: { get: () => 'application/json' },
    json: () => Promise.resolve({}),
    text: () => Promise.resolve('{}'),
  } as unknown as Response);

import { ChatProvider, useChat } from '@/context/ChatContext';
import { LayoutProvider } from '@/context/LayoutContext';
import { PreferencesContent } from '@/components/SettingsPanel';

let ctx: ReturnType<typeof useChat> | null = null;
function Probe() {
  ctx = useChat();
  return null;
}

const renderSettings = () =>
  render(
    <LayoutProvider>
      <ChatProvider>
        <Probe />
        <PreferencesContent totalTokens={0} contextWindowSize={200000} contextPct={0} />
      </ChatProvider>
    </LayoutProvider>,
  );

const connect = () => act(() => connectHandlers.forEach((fn) => fn()));
const disconnect = () => act(() => disconnectHandlers.forEach((fn) => fn()));
const segment = (label: 'Expert' | 'Balanced') => screen.getByText(label).closest('[role="button"]') as HTMLElement;
const isActive = (label: 'Expert' | 'Balanced') => segment(label).className.includes('bg-[var(--G3-DM)]');
const selection = (extra: Record<string, unknown> = {}) => ({
  conversationId: null, supported: true, choices: ['gpt-6-astra', 'sonnet', 'opus'],
  model: 'sonnet', currentModel: 'sonnet', pending: false, ...extra,
});

beforeEach(() => {
  handlers.clear();
  connectHandlers.clear();
  disconnectHandlers.clear();
  ctx = null;
  for (const name of ['setModel', 'setDefaultModel', 'setRuntimeSelection', 'getRuntimeSelection']) wsFn(name).mockClear();
  localStorage.clear();
  vi.stubGlobal('fetch', vi.fn(okJson));
  (window as unknown as Record<string, unknown>).wposConfig = {
    wsUrl: 'ws://localhost/ws',
    token: 'test-token',
    restUrl: 'http://localhost/wp-json/',
    pluginUrl: 'http://localhost/plugin/',
  };
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Settings default model on a per-chat backend', () => {
  it('writes the account default and leaves an open Codex chat on Codex', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'opus', runtimeSelectionSupported: true, defaultModel: 'opus' }));
    act(() => emit('runtime_selection', selection({ model: 'gpt-6-astra', currentModel: 'gpt-6-astra' })));
    expect(isActive('Expert')).toBe(true);

    fireEvent.click(segment('Balanced'));
    expect(wsFn('setDefaultModel')).toHaveBeenCalledWith('sonnet');
    expect(wsFn('setModel')).not.toHaveBeenCalled();
    // A chat on a Codex model is never moved to Claude by a Settings change.
    expect(wsFn('setRuntimeSelection')).not.toHaveBeenCalled();
    // Waits for the acknowledgement rather than claiming it saved.
    expect(isActive('Expert')).toBe(true);

    act(() => emit('model_default', { model: 'sonnet', persisted: true }));
    expect(isActive('Balanced')).toBe(true);
    expect(ctx!.defaultModel).toBe('sonnet');
    expect(ctx!.model).toBe('gpt-6-astra');
    expect(localStorage.getItem('wpchat_model')).toBe('sonnet');
  });

  it('changing Default mode moves an open Claude chat to it', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'opus', runtimeSelectionSupported: true, defaultModel: 'opus' }));
    act(() => emit('runtime_selection', selection({ model: 'opus', currentModel: 'opus' })));
    fireEvent.click(segment('Balanced'));
    expect(wsFn('setDefaultModel')).toHaveBeenCalledWith('sonnet');
    expect(wsFn('setRuntimeSelection')).toHaveBeenCalledWith('sonnet', null);
  });

  it('the picker also becomes the account default, so Settings follows', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'sonnet', runtimeSelectionSupported: true, defaultModel: 'sonnet' }));
    act(() => emit('runtime_selection', selection()));
    act(() => ctx!.setModel('opus'));
    expect(wsFn('setRuntimeSelection')).toHaveBeenCalledWith('opus', null);
    // Not before the server has accepted the chat's switch.
    expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
    act(() => emit('runtime_selection', selection({ model: 'opus', currentModel: 'opus' })));
    expect(wsFn('setDefaultModel')).toHaveBeenCalledWith('opus');
    act(() => emit('model_default', { model: 'opus', persisted: true }));
    expect(isActive('Expert')).toBe(true);
  });

  it('a rejected picker switch leaves the account default alone', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'sonnet', runtimeSelectionSupported: true, defaultModel: 'sonnet' }));
    act(() => emit('runtime_selection', selection()));
    act(() => ctx!.setModel('opus'));
    act(() => emit('runtime_selection_error', { conversationId: null, message: 'no' }));
    act(() => emit('runtime_selection', selection({ model: 'opus', currentModel: 'opus' })));
    expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
  });

  it('picking the model the default already is writes nothing extra', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'sonnet', runtimeSelectionSupported: true, defaultModel: 'sonnet' }));
    act(() => emit('runtime_selection', selection()));
    act(() => ctx!.setModel('sonnet'));
    expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
  });

  it('reports an unsaved default instead of showing it as saved', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'opus', runtimeSelectionSupported: true, defaultModel: 'opus' }));
    fireEvent.click(segment('Balanced'));
    act(() => emit('model_default', { model: 'sonnet', persisted: false }));
    expect(isActive('Expert')).toBe(true);
    expect(ctx!.notifications.some((n) => n.id === 'default-model-not-saved')).toBe(true);
  });

  it('keeps a Codex workspace default read-only even while this chat uses Claude', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'gpt-6-astra', runtimeSelectionSupported: true, defaultModel: 'gpt-6-astra' }));
    act(() => emit('runtime_selection', selection({ model: 'sonnet', currentModel: 'sonnet' })));
    expect(ctx!.model).toBe('sonnet');
    expect(screen.getByText('Codex')).toBeTruthy();
    expect(screen.getByText('Codex is enabled for this workspace')).toBeTruthy();
    expect(screen.queryByText('Balanced')).toBeNull();
    act(() => ctx!.setDefaultModel('opus'));
    expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
    expect(wsFn('setModel')).not.toHaveBeenCalled();
  });

  it('shows an unknown or missing default as unavailable rather than editable', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'sonnet', runtimeSelectionSupported: true, defaultModel: 'claude-next' }));
    expect(screen.getByText('Unavailable')).toBeTruthy();
    act(() => ctx!.setDefaultModel('opus'));
    expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
    expect(wsFn('setModel')).not.toHaveBeenCalled();
  });
});

describe('Settings default model on an older backend', () => {
  it('keeps the legacy set_model path', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'opus', stored: true }));
    expect(isActive('Expert')).toBe(true);
    fireEvent.click(segment('Balanced'));
    expect(wsFn('setModel')).toHaveBeenCalledWith('sonnet');
    expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
    expect(isActive('Balanced')).toBe(true);
  });

  it('does not queue an account write before it knows which protocol to use', () => {
    renderSettings();
    // The Claude selector isn't rendered until the protocol is known.
    expect(screen.queryByText('Expert')).toBeNull();
    act(() => ctx!.setModel('opus'));
    act(() => ctx!.setDefaultModel('opus'));
    expect(wsFn('setModel')).not.toHaveBeenCalled();
    expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
  });
});

describe('reconnect keeps per-chat support (L2)', () => {
  it('a pick while reconnecting stays a chat-scoped selection, never an account write', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'sonnet', runtimeSelectionSupported: true, defaultModel: 'sonnet' }));
    act(() => emit('runtime_selection', selection()));
    disconnect();

    act(() => ctx!.setModel('opus'));
    expect(wsFn('setRuntimeSelection')).toHaveBeenCalledWith('opus', null);
    fireEvent.click(segment('Expert'));
    expect(wsFn('setDefaultModel')).toHaveBeenCalledWith('opus');
    expect(wsFn('setModel')).not.toHaveBeenCalled();
    expect(ctx!.providerChoices).toEqual(['gpt-6-astra', 'sonnet', 'opus']);
  });

  it('a rolled-back backend downgrades on the next handshake', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'sonnet', runtimeSelectionSupported: true, defaultModel: 'sonnet' }));
    act(() => emit('runtime_selection', selection()));
    // While still negotiated, a stray legacy frame doesn't override anything.
    act(() => emit('model_set', { model: 'opus', stored: true }));
    expect(ctx!.providerChoices).not.toBeNull();

    disconnect();
    connect();
    act(() => emit('model_set', { model: 'opus', stored: true }));
    expect(ctx!.providerChoices).toBeNull();
    expect(ctx!.defaultModel).toBe('opus');
    act(() => ctx!.setModel('sonnet'));
    expect(wsFn('setModel')).toHaveBeenCalledWith('sonnet');
    expect(wsFn('setRuntimeSelection')).not.toHaveBeenCalled();
  });
});

describe('newer model catalogs (L1)', () => {
  it('filters unknown choices and marks an unknown selected model unavailable', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'sonnet', runtimeSelectionSupported: true, defaultModel: 'sonnet' }));
    act(() => emit('runtime_selection', selection({ choices: ['gpt-7-nova', 'sonnet', 'opus'] })));
    expect(ctx!.providerChoices).toEqual(['sonnet', 'opus']);
    expect(ctx!.providerModelUnavailable).toBe(false);

    act(() => emit('runtime_selection', selection({ choices: ['gpt-7-nova', 'sonnet'], model: 'gpt-7-nova', currentModel: 'gpt-7-nova' })));
    expect(ctx!.providerModelUnavailable).toBe(true);
    expect(ctx!.providerChoices).toEqual(['sonnet']);
    // The picker still works for the models this build knows.
    act(() => ctx!.setModel('sonnet'));
    expect(wsFn('setRuntimeSelection')).toHaveBeenCalledWith('sonnet', null);
    act(() => ctx!.setModel('opus'));
    expect(wsFn('setRuntimeSelection')).toHaveBeenCalledTimes(1);
  });
});


it('a connected socket before its first model handshake cannot turn picker or Settings clicks into account writes', () => {
  renderSettings();
  connect();
  expect(ctx!.defaultModelReady).toBe(false);
  act(() => ctx!.setModel('opus'));
  act(() => ctx!.setDefaultModel('opus'));
  expect(wsFn('setModel')).not.toHaveBeenCalled();
  expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
  expect(wsFn('setRuntimeSelection')).not.toHaveBeenCalled();
});

it('a Codex workspace never shows the Claude selector while the handshake is pending', () => {
  renderSettings();
  connect();
  expect(ctx!.modelReady).toBe(false);
  expect(screen.queryByText('Balanced')).toBeNull();
  expect(document.querySelector('[aria-busy="true"]')).toBeTruthy();
  act(() => emit('model_set', { model: 'codex', runtimeSelectionSupported: true, defaultModel: 'codex' }));
  // Default is known now, but this chat's agent still awaits runtime_selection.
  expect(screen.getByText('Codex is enabled for this workspace')).toBeTruthy();
  expect(ctx!.modelReady).toBe(false);
  act(() => emit('runtime_selection', selection({ choices: ['codex'], model: 'codex', currentModel: 'codex' })));
  expect(ctx!.modelReady).toBe(true);
  expect(ctx!.model).toBe('codex');
});

it('a Codex model the server no longer lists is not left selected', () => {
  renderSettings();
  connect();
  act(() => emit('model_set', { model: 'opus', runtimeSelectionSupported: true, defaultModel: 'opus' }));
  act(() => emit('runtime_selection', selection({ choices: ['sonnet', 'opus'], model: 'codex', currentModel: 'codex' })));
  expect(ctx!.model).toBe('sonnet');
});

describe('per-chat thinking effort (#1629)', () => {
  const efforts = ['low', 'medium', 'high', 'max'];
  it('sends the chosen level with the chat selection and relabels only on the ack', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'opus', runtimeSelectionSupported: true, defaultModel: 'opus' }));
    act(() => emit('runtime_selection', selection({ model: 'opus', currentModel: 'opus', effort: 'medium', efforts })));
    expect(ctx!.effort).toBe('medium');
    expect(ctx!.effortLevels).toEqual(efforts);
    act(() => ctx!.setEffort('high'));
    expect(wsFn('setRuntimeSelection')).toHaveBeenCalledWith('opus', null, 'high');
    expect(ctx!.effort).toBe('medium');
    act(() => emit('runtime_selection', selection({ model: 'opus', currentModel: 'opus', effort: 'high', efforts })));
    expect(ctx!.effort).toBe('high');
    expect(wsFn('setDefaultModel')).not.toHaveBeenCalled();
  });

  it('does not send a level the selected model does not offer', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'gpt-6-astra', runtimeSelectionSupported: true, defaultModel: 'gpt-6-astra' }));
    act(() => emit('runtime_selection', selection({ model: 'gpt-6-astra', currentModel: 'gpt-6-astra', effort: null, efforts: [] })));
    expect(ctx!.effortLevels).toEqual([]);
    act(() => ctx!.setEffort('high'));
    expect(wsFn('setRuntimeSelection')).not.toHaveBeenCalled();
  });

  it('drops the effort control when a reconnect lands on a backend without per-chat selection', () => {
    renderSettings();
    connect();
    act(() => emit('model_set', { model: 'opus', runtimeSelectionSupported: true, defaultModel: 'opus' }));
    act(() => emit('runtime_selection', selection({ model: 'opus', currentModel: 'opus', effort: 'max', efforts })));
    disconnect();
    connect();
    act(() => emit('model_set', { model: 'opus', stored: true }));
    expect(ctx!.effortLevels).toEqual([]);
    expect(ctx!.effort).toBeNull();
  });
});
