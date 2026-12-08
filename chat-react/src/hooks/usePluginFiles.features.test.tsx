/**
 * Plugin Files (the plugin's own .php editor) is full-edition only
 * (`features.file_editor`). A missing features map or key means the full
 * edition, so the editor is on; `false` hides it and makes no request.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, renderHook, waitFor } from '@testing-library/react';
import { fileEditorEnabled, usePluginFiles } from './usePluginFiles';

const w = window as any;

beforeEach(() => {
  vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve({ tree: [] }) })));
});
afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  delete w.wposConfig; delete w.wpchatNext;
});

describe('fileEditorEnabled', () => {
  it('is on when the config, the features map or the key is missing', () => {
    expect(fileEditorEnabled()).toBe(true);
    w.wposConfig = {};
    expect(fileEditorEnabled()).toBe(true);
    w.wposConfig = { features: {} };
    expect(fileEditorEnabled()).toBe(true);
    w.wposConfig = { features: { file_editor: true } };
    expect(fileEditorEnabled()).toBe(true);
  });

  it('is off only for an explicit false', () => {
    w.wposConfig = { features: { file_editor: false } };
    expect(fileEditorEnabled()).toBe(false);
  });
});

describe('usePluginFiles', () => {
  it('fetches the tree in the full edition (no features map)', async () => {
    w.wposConfig = { restUrl: 'https://s.test/wp-json/wpos/v1/', nonce: 'n' };
    const { result } = renderHook(() => usePluginFiles());
    await waitFor(() => expect(result.current.loading).toBe(false));
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(String(vi.mocked(fetch).mock.calls[0][0])).toContain('/file-editor/tree');
  });

  it('makes no request in the free edition', async () => {
    w.wposConfig = { restUrl: 'https://s.test/wp-json/wpos/v1/', nonce: 'n', features: { file_editor: false } };
    const { result } = renderHook(() => usePluginFiles());
    await waitFor(() => expect(result.current.loading).toBe(false));
    expect(fetch).not.toHaveBeenCalled();
    expect(result.current.files).toEqual([]);
    expect(result.current.error).toBeNull();
  });
});
