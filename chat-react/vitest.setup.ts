import '@testing-library/jest-dom/vitest';

// jsdom does not implement these, and components under test call them during
// mount. Carried over from the previous (never-runnable) jest.setup.js so the
// existing component specs in src/__tests__ have the environment they expect.
if (typeof globalThis.requestAnimationFrame !== 'function') {
  globalThis.requestAnimationFrame = ((cb: FrameRequestCallback) =>
    setTimeout(() => cb(Date.now()), 0) as unknown as number) as typeof globalThis.requestAnimationFrame;
  globalThis.cancelAnimationFrame = ((id: number) => clearTimeout(id)) as typeof globalThis.cancelAnimationFrame;
}

if (typeof globalThis.crypto === 'undefined') {
  (globalThis as { crypto?: Crypto }).crypto = {} as Crypto;
}
if (typeof globalThis.crypto.randomUUID !== 'function') {
  let counter = 0;
  (globalThis.crypto as { randomUUID: () => string }).randomUUID = () =>
    `00000000-0000-4000-8000-${String(counter++).padStart(12, '0')}`;
}

// jsdom has no layout engine, so anything that scrolls a list into view throws
// unless stubbed. Chat message lists do this on every append.
if (typeof Element.prototype.scrollIntoView !== 'function') {
  Element.prototype.scrollIntoView = () => {};
}
