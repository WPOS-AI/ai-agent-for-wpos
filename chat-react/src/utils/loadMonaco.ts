/**
 * Lazy-load Monaco (the VSCode editor) from the plugin's bundled assets via
 * the AMD loader. Idempotent singleton — the first call kicks off the
 * network fetch + editor.main bootstrap; every subsequent call (anywhere
 * in the app) resolves to the same `window.monaco` instance.
 *
 * AMD-conflict guard: WP admin and chat-react carry their own
 * `define`/`require` globals. We snapshot `define`, install Monaco's loader
 * config, then restore `define` after `editor.main` resolves so any later
 * AMD scripts on the page still work. We intentionally don't restore
 * `window.require` because Monaco needs it for any subsequent dynamic
 * loads (theme switches, language extensions).
 */
let monacoLoadPromise: Promise<unknown> | null = null;

/* Register our project-wide editor theme (`wpos-dark` — vs-dark with
   the panel's #1C1C1C background). Safe to call repeatedly: Monaco's
   defineTheme is idempotent on the same name. We invoke this on every
   loadMonaco() entry point, including the fast-path where window.monaco
   already exists (HMR + cross-mount caches), because that path skipped
   the AMD-loader callback where the theme was originally defined and
   any editor created with `theme: 'wpos-dark'` would silently fall
   back to the default white surface. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
function ensureWposTheme(monaco: any): void {
  /* Component CSS holds `{{ uc_id }}` placeholders that Monaco's CSS linter
     can't parse — it painted 100+ false "at-rule or selector expected"
     marks. Syntax highlighting stays; only the diagnostics go. */
  try {
    monaco.languages?.css?.cssDefaults?.setOptions({ validate: false });
  } catch { /* older Monaco without the css namespace */ }
  try {
    monaco.editor.defineTheme('wpos-dark', {
      base: 'vs-dark',
      inherit: true,
      rules: [],
      colors: {
        'editor.background': '#1C1C1C',
        'editorGutter.background': '#1C1C1C',
      },
    });
    // Light-mode counterpart — a clean white editor (base 'vs' gives the
    // GitHub-Light-style syntax) so the code viewers match the rest of the
    // light theme instead of staying a black box.
    monaco.editor.defineTheme('wpos-light', {
      base: 'vs',
      inherit: true,
      rules: [],
      colors: {
        // Neutral card tone (--surface-composer), matches the light ramp so
        // the editor sits in the palette instead of glaring pure white.
        'editor.background': '#FCFCFC',
        'editorGutter.background': '#FCFCFC',
      },
    });
  } catch { /* monaco missing defineTheme? — caller falls back to vs-dark */ }
}

/* Pick the Monaco theme that matches the app's current light/dark mode.
   Read at editor-creation time; useTheme also calls monaco.editor.setTheme
   on toggle so open editors re-theme live. */
export function wposMonacoTheme(): 'wpos-light' | 'wpos-dark' {
  try {
    return document.documentElement.getAttribute('data-theme') === 'light'
      ? 'wpos-light'
      : 'wpos-dark';
  } catch {
    return 'wpos-dark';
  }
}

export function loadMonaco(): Promise<unknown> {
  if (monacoLoadPromise) return monacoLoadPromise;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const w = window as any;
  if (w.monaco) {
    /* Re-define the theme on the fast path — previous AMD load may have
       finished before this util's theme block was added (HMR / older
       loader version), in which case the theme just isn't registered. */
    ensureWposTheme(w.monaco);
    monacoLoadPromise = Promise.resolve(w.monaco);
    return monacoLoadPromise;
  }
  monacoLoadPromise = new Promise((resolve, reject) => {
    const config = w.wposConfig ?? w.wpchatNext;
    const pluginUrl = config?.pluginUrl;
    if (!pluginUrl) return reject(new Error('pluginUrl not exposed in wposConfig'));
    const monacoBase = String(pluginUrl).replace(/\/$/, '') + '/assets/monaco-editor-0.55.1/package/min';

    const savedDefine = w.define;
    w.require = { paths: { vs: monacoBase + '/vs' } };

    const script = document.createElement('script');
    script.src = monacoBase + '/vs/loader.js';
    script.onload = () => {
      try {
        w.require(['vs/editor/editor.main'], () => {
          if (savedDefine) w.define = savedDefine;
          ensureWposTheme(w.monaco);
          resolve(w.monaco);
        });
      } catch (e) { reject(e); }
    };
    script.onerror = () => reject(new Error('Monaco loader.js failed to load'));
    document.head.appendChild(script);
  });
  return monacoLoadPromise;
}
