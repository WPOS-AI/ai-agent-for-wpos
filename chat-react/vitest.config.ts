import { defineConfig } from 'vitest/config';
import path from 'path';

// Standalone test config (vitest prefers vitest.config.ts over vite.config.ts,
// so the app's build/server settings never leak into test runs).
//
// No react() plugin here on purpose: the app's vite.config.ts only loads
// @vitejs/plugin-react for `vite dev` (Fast Refresh) — production builds rely
// on esbuild's automatic JSX runtime, and tests mirror the build path.
export default defineConfig({
  esbuild: {
    jsxImportSource: 'react',
    jsx: 'automatic',
  },
  resolve: {
    alias: {
      '@': path.resolve(__dirname, 'src'),
    },
  },
  // The inspector-bridge suite imports the real bridge script as text
  // (`assets/preview-inspector/inspector-bridge.js?raw`), which lives in the
  // plugin root, OUTSIDE this Vite project. Vite's fs guard denies that by
  // default ("Denied ID …?raw" on Linux CI), so the plugin root is allowed —
  // test config only; the app build never reads outside chat-react.
  server: {
    fs: {
      allow: [path.resolve(__dirname, '..')],
    },
  },
  test: {
    environment: 'jsdom',
    // Vitest hands every .css import back as an empty string, `?raw` included,
    // so a test that reads the theme tokens would read nothing and pass on it.
    // Only the token sheet is let through; no test imports it for its styles.
    css: { include: [/styles[\/]globals\.css/] },
    include: ['src/**/*.test.{ts,tsx}'],
    coverage: {
      provider: 'v8',
      reporter: ['text', 'lcov'],
      reportsDirectory: './coverage',
      include: ['src/**/*.{ts,tsx}'],
      exclude: ['src/**/*.d.ts', 'src/main.tsx'],
    },
  },
});
