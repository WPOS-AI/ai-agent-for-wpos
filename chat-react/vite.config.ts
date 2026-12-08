import { defineConfig } from 'vite';
import path from 'path';
import react from '@vitejs/plugin-react';
import tailwindcss from 'tailwindcss';
import autoprefixer from 'autoprefixer';
import type { Plugin } from 'vite';

/* Dependencies carry dormant code paths that load scripts from a public CDN
   (jsPDF's "pdfobjectnewwindow" output injects PDFObject from cdnjs). The app
   never takes them, but WordPress.org forbids a plugin from loading remote
   code, and scripts/wporg/check-free-zip.sh fails on the bare host name. Blank
   every such URL literal in the emitted chunks so the path cannot fetch
   anything, and warn so a new one is noticed rather than silently shipped. */
const REMOTE_SCRIPT_URL = /(["'`])https?:\/\/(?:cdnjs\.cloudflare\.com|cdn\.jsdelivr\.net|unpkg\.com)\/[^"'`\s]*\1/g;
function stripRemoteScriptUrls(): Plugin {
  return {
    name: 'wpos-strip-remote-script-urls',
    apply: 'build',
    renderChunk(code, chunk) {
      let hits = 0;
      const out = code.replace(REMOTE_SCRIPT_URL, (_m, q: string) => {
        hits += 1;
        return q + q;
      });
      if (!hits) return null;
      this.warn(`blanked ${hits} remote script URL(s) in ${chunk.fileName}`);
      return { code: out, map: null };
    },
  };
}

/* cherry-markdown's icon font @font-face lists EOT, WOFF2, WOFF, TTF and SVG.
   Every browser WordPress supports takes the WOFF2, so the other four files
   (~70 KB in the zip) are never fetched. Keep only the WOFF2 source in the
   emitted stylesheet and drop the legacy files it no longer references. */
function woff2OnlyIconFonts(): Plugin {
  return {
    name: 'wpos-woff2-only-icon-fonts',
    apply: 'build',
    generateBundle(_opts, bundle) {
      const legacy = /\.(?:eot|woff|ttf|svg)$/;
      const cssAssets = Object.values(bundle).filter(
        (f) => f.type === 'asset' && f.fileName.endsWith('.css'),
      );
      for (const asset of cssAssets) {
        if (asset.type !== 'asset') continue;
        const css = String(asset.source);
        const next = css.replace(/@font-face\{[^}]*\}/g, (face) => {
          const woff2 = face.match(/url\(([^)]*?\.woff2)\)/);
          if (!woff2) return face;
          return face
            .replace(/src:[^;}]*;(?=\s*src:)/g, '')
            .replace(/src:[^;}]*/, `src:url(${woff2[1]}) format("woff2")`);
        });
        if (next !== css) asset.source = next;
      }
      const stillUsed = (name: string) =>
        Object.values(bundle).some((f) => {
          const text = f.type === 'asset' ? String(f.source) : f.code;
          return f.fileName !== name && text.includes(name.split('/').pop() as string);
        });
      for (const name of Object.keys(bundle)) {
        const f = bundle[name];
        if (f.type === 'asset' && /\/ch-icon-[^/]*$/.test(name) && legacy.test(name) && !stillUsed(name)) {
          delete bundle[name];
        }
      }
    },
  };
}

/* React comes from WordPress, not from this bundle. Core registers the script
   handles `react`, `react-dom` and `react-jsx-runtime` (React 18.3, the version
   package.json pins), which set window.React, window.ReactDOM and
   window.ReactJSXRuntime. WordPress.org guideline 13 asks plugins to use the
   copy WordPress ships, and Plugin Check fails a bundle that inlines its own.

   Rollup's `external` + `output.globals` only rewrites imports for iife/umd
   output; this build is ES modules with lazy chunks. So every React import,
   ours and every dependency's, resolves to a tiny virtual module that re-exports
   the global. chat.asset.php lists the handles
   (scripts/generate-asset-php.js) so WordPress prints them before chat.js.

   `react-dom/client` maps to wp.element (the `wp-element` handle), which is
   core's own build of react-dom/client on top of window.ReactDOM. Its
   createRoot sets the flag react-dom checks to tell a client-entry call apart;
   calling ReactDOM.createRoot directly logs a console error under
   SCRIPT_DEBUG.

   Build only: vitest has its own config and keeps the real packages. */
const WP_REACT_GLOBALS: Record<string, string> = {
  react: 'window.React',
  'react-dom': 'window.ReactDOM',
  'react/jsx-runtime': 'window.ReactJSXRuntime',
  'react-dom/client': 'window.wp.element',
};
const WP_REACT_PREFIX = '\0wp-react:';
function wordpressReact(): Plugin {
  return {
    name: 'wpos-wordpress-react',
    apply: 'build',
    enforce: 'pre',
    resolveId(id) {
      if (Object.hasOwn(WP_REACT_GLOBALS, id)) return WP_REACT_PREFIX + id;
      // Any other React entry point (react-dom/server, jsx-dev-runtime, …)
      // has no WordPress global; fail loudly instead of inlining a copy.
      if (/^react(-dom)?\//.test(id)) {
        this.error(`"${id}" has no WordPress global; map it in wordpressReact() or stop importing it`);
      }
      return null;
    },
    load(id) {
      if (!id.startsWith(WP_REACT_PREFIX)) return null;
      const global = WP_REACT_GLOBALS[id.slice(WP_REACT_PREFIX.length)];
      // syntheticNamedExports: a named import (useState, jsx, createPortal)
      // becomes a read of that property on the global, emitted only where it
      // is used, so nothing unused is touched.
      return { code: `export default ${global};`, syntheticNamedExports: true };
    },
  };
}

// Use function form so `command` is available:
//   - `vite build` (command === 'build') → production-identical output.
//   - `vite` / `vite dev` (command === 'serve') → dev server with React Fast
//      Refresh. Plugin is only loaded on serve so prod bundles are unchanged.
export default defineConfig(({ command }) => ({
  plugins: command === 'serve' ? [react()] : [wordpressReact(), stripRemoteScriptUrls(), woff2OnlyIconFonts()],
  root: '.',
  base: './',
  esbuild: {
    jsxImportSource: 'react',
    jsx: 'automatic',
  },
  // Inline PostCSS config so Vite never silently skips tailwind discovery
  // (auto-loading postcss.config.js fails under some ESM + Vite v6 combos
  // and emits a CSS bundle with zero utility classes, breaking the layout).
  css: {
    postcss: {
      plugins: [
        tailwindcss({ config: path.resolve(__dirname, 'tailwind.config.js') }),
        autoprefixer(),
      ],
    },
  },
  // Dev server. wp-admin loads modules cross-origin so CORS must allow it.
  // When the WP page is served over the cloudflare tunnel (so prod-backend
  // tool calls keep working), vite must also be reachable over HTTPS via a
  // second cloudflared quick tunnel — that means accepting a dynamic Host
  // header (allowedHosts: true) and routing the HMR websocket through the
  // same tunnel via VITE_HMR_* env vars set by .claude/skills/wp-dev/dev.sh.
  server: {
    host: 'localhost',
    port: 5173,
    strictPort: true,
    cors: { origin: true, credentials: true },
    allowedHosts: true,
    /* Do not watch what the app never loads. Vite reloads the whole page when a
       watched file changes and no module accepts the update; editing a test, or
       running `tsc -b` / vitest (which rewrite tsconfig.tsbuildinfo and the
       coverage folder), did exactly that: a full reload of the chat on every
       test edit, throwing away the open conversation. These are ADDED to Vite's
       own defaults (.git, node_modules, test-results). Vitest has its own
       config, so tests are unaffected. */
    watch: {
      ignored: [
        '**/*.test.{ts,tsx}',
        '**/*.spec.{ts,tsx}',
        '**/coverage/**',
        '**/e2e/**',
        '**/tsconfig.tsbuildinfo',
        '**/*.tsbuildinfo',
      ],
    },
    /* Where the dev server's own files live, prefixed onto every asset URL it
       hands out. Without it an imported asset comes back root-relative
       ("/src/assets/connectors/google-stitch.svg"), and since the page is
       wp-admin on WordPress's origin, the browser asked WordPress for it and
       drew a broken image: every connector logo shipped as a file was blank
       in dev. The built plugin is unaffected; base './' resolves there. */
    origin: process.env.VITE_HMR_HOST
      ? `${process.env.VITE_HMR_PROTOCOL === 'ws' ? 'http' : 'https'}://${process.env.VITE_HMR_HOST}`
      : 'http://localhost:5173',
    hmr: process.env.VITE_HMR_HOST
      ? {
          host: process.env.VITE_HMR_HOST,
          protocol: process.env.VITE_HMR_PROTOCOL || 'wss',
          clientPort: Number(process.env.VITE_HMR_CLIENT_PORT || 443),
        }
      : { host: 'localhost', port: 5173 },
  },
  build: {
    outDir: path.resolve(__dirname, '../assets/chat-react'),
    emptyOutDir: true,
    // Release builds only (WPOS_SOURCEMAPS=1, set in release.yml): 'hidden'
    // writes .map files without a sourceMappingURL comment in the bundle.
    // The workflow uploads them to PostHog error tracking, and
    // build-plugin.sh deletes every .map before zipping, so customer sites
    // never receive them. Local and dev builds are unchanged.
    sourcemap: process.env.WPOS_SOURCEMAPS === '1' ? 'hidden' : false,
    // Force all CSS into a single chat.css. Without this Vite splits
    // globals.css into two chunks (one keeps tokens + cherry-markdown,
    // the other ends up with all Tailwind utilities); both want to be
    // named chat.css so Rollup renames the second to chat2.css, which
    // WordPress doesn't enqueue — and the UI loads with no layout.
    cssCodeSplit: false,
    rollupOptions: {
      /* chat.js is a loader: its only code is `import('./main')`, so the app
         and everything it shares live in hashed chunks. WordPress enqueues
         the entry as `chat.js?ver=<hash>`; if app code lived in it, every
         lazy chunk would import shared code (React, helpers) back from
         `../chat.js` — no query, so a different module URL — and the browser
         would evaluate the whole app a second time: a second React, a second
         root. Vite's preload helper is the one module the loader itself
         needs, so it gets its own chunk rather than staying in the entry.
         scripts/check-entry-imports.js fails the build if a chunk ever
         imports the entry again. */
      input: 'src/chat-loader.ts',
      output: {
        entryFileNames: 'chat.js',
        manualChunks: (id) => (id.includes('vite/preload-helper') ? 'preload-helper' : undefined),
        assetFileNames: (info) => {
          // Only the bundled app stylesheet (from `import './styles/globals.css'`
          // in main.tsx) collapses to chat.css. Third-party CSS pulled in via
          // `?url` (e.g. cherry-markdown) keeps a hashed name in assets/,
          // otherwise it collides on `chat.css` and Rollup renames the loser
          // to `chat2.css` which WordPress never enqueues — breaking layout.
          if (info.name === 'globals.css' || info.name === 'style.css') {
            return 'chat.css';
          }
          return 'assets/[name]-[hash][extname]';
        },
      },
    },
  },
  resolve: {
    alias: {
      '@': path.resolve(__dirname, 'src'),
    },
  },
}));
