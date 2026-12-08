/**
 * The inspector bridge announces itself ready once it has finished
 * initializing, so the parent can enable inspect mode (and answer it the
 * instant the fresh page's script is actually listening) instead of guessing
 * with a fixed timer that could fire before this never-browser-cached script
 * (see the `?v=` cache-buster PagePreviewPanel.tsx injects it with) finished
 * loading after a page navigation — the bug that left the inspector looking
 * on but silently ignoring every click until it was toggled off and back on.
 *
 * The bridge is a plain script injected into the preview iframe
 * (assets/preview-inspector/inspector-bridge.js); the real file is loaded
 * into jsdom and driven through the same postMessage protocol the chat uses,
 * like inspectorBridgeWorking.test.ts. This is a separate file so the
 * one-shot "ready" message (sent once per script injection) doesn't collide
 * with that file's own shared `beforeAll` eval.
 */
import { describe, expect, it } from 'vitest';
// ?raw: the real bridge file as text, bundled by Vite like the device-frame SVGs.
import bridgeSrc from '../../../../assets/preview-inspector/inspector-bridge.js?raw';

function nextMessage(): Promise<{ type: string; data: unknown }> {
  return new Promise((resolve) => {
    const onMessage = (e: MessageEvent) => {
      window.removeEventListener('message', onMessage);
      resolve(e.data);
    };
    window.addEventListener('message', onMessage);
  });
}

describe('inspector bridge: ready handshake', () => {
  it('announces ewb-inspector-ready, with no data, once initialization finishes', async () => {
    const received = nextMessage();
    // Indirect eval: runs the IIFE against this jsdom window like a <script>,
    // exactly as the real injected tag does.
    (0, eval)(bridgeSrc);
    await expect(received).resolves.toEqual({ type: 'ewb-inspector-ready', data: null });
  });
});
