/**
 * Keeps the last few console errors/warnings (and uncaught errors) in memory
 * so a bug report can attach them to its diagnostics. Installed once from
 * main.tsx; the Report-a-bug form reads them with getConsoleLogs().
 */

export interface ConsoleLogEntry {
  level: 'error' | 'warn';
  message: string;
  time: string;
}

const MAX_ENTRIES = 50;
const MAX_MESSAGE_CHARS = 1000;

const entries: ConsoleLogEntry[] = [];
let installed = false;

function stringify(arg: unknown): string {
  if (arg instanceof Error) return arg.stack || `${arg.name}: ${arg.message}`;
  if (typeof arg === 'string') return arg;
  try {
    return JSON.stringify(arg);
  } catch {
    return String(arg);
  }
}

export function recordConsoleEntry(level: ConsoleLogEntry['level'], args: unknown[]): void {
  const message = args.map(stringify).join(' ').slice(0, MAX_MESSAGE_CHARS);
  entries.push({ level, message, time: new Date().toISOString() });
  if (entries.length > MAX_ENTRIES) entries.splice(0, entries.length - MAX_ENTRIES);
}

export function getConsoleLogs(): ConsoleLogEntry[] {
  return entries.slice();
}

export function installConsoleCapture(): void {
  if (installed || typeof window === 'undefined') return;
  installed = true;

  for (const level of ['error', 'warn'] as const) {
    const original = console[level].bind(console);
    console[level] = (...args: unknown[]) => {
      recordConsoleEntry(level, args);
      original(...args);
    };
  }

  window.addEventListener('error', (e) => {
    recordConsoleEntry('error', [e.error ?? e.message]);
    holdEarlyError(e.error ?? new Error(String(e.message)));
  });
  window.addEventListener('unhandledrejection', (e) => {
    recordConsoleEntry('error', ['Unhandled rejection:', e.reason]);
    holdEarlyError(e.reason);
  });
}

// ---- Uncaught errors from before the PostHog SDK loaded ----
//
// The SDK arrives ~5s after the socket authenticates, and its own exception
// autocapture only sees errors from then on. Uncaught errors thrown before
// that are held here (bounded) and handed over once it is ready.

const MAX_EARLY_ERRORS = 20;
const earlyErrors: unknown[] = [];

function holdEarlyError(err: unknown): void {
  const ph = (window as any).posthog;
  if (ph && ph.__loaded) return; // the SDK captures it itself
  if (earlyErrors.length < MAX_EARLY_ERRORS) earlyErrors.push(err);
}

/** Hand back (and clear) the uncaught errors held before the SDK loaded. */
export function takeEarlyErrors(): unknown[] {
  return earlyErrors.splice(0, earlyErrors.length);
}

/** Test-only: empty the buffer. */
export function _resetConsoleLogs(): void {
  entries.length = 0;
  earlyErrors.length = 0;
}
