/**
 * WPOS UI translations.
 *
 *   t('settings.language.title')                       → "Language"
 *   t('toast.saved', { name: 'Hero' })                  → "Saved Hero"   ({name} placeholders)
 *   t('credits.remaining', { count: 3 })                → picks credits.remaining_one / _other
 *
 * English (locales/en.json) is the source catalog and is bundled. Every other
 * language is a lazily loaded JSON chunk, so adding languages never grows the
 * startup bundle. Lookup falls back key by key: the selected language, its
 * base language (pt-BR → pt), then English, then the key itself — a missing
 * translation shows English, never a blank.
 *
 * Components read strings through useT() (./react), which re-renders them
 * when the language changes.
 */
import en from './locales/en.json';
import { DEFAULT_LANGUAGE, matchLanguage } from './languages';

export type Catalog = Record<string, string>;
export type TranslateVars = Record<string, string | number>;

const loaders = import.meta.glob<{ default: Catalog }>(['./locales/*.json', '!./locales/en.json']);

const catalogs: Record<string, Catalog> = { [DEFAULT_LANGUAGE]: en as Catalog };
let current = DEFAULT_LANGUAGE;
let version = 0;
const listeners = new Set<() => void>();

function loaderFor(code: string): (() => Promise<{ default: Catalog }>) | undefined {
  return loaders[`./locales/${code}.json`];
}

/** Languages that ship a catalog (English included). */
export function translatedLanguages(): string[] {
  return [DEFAULT_LANGUAGE, ...Object.keys(loaders).map((p) => p.replace(/^.*\/(.+)\.json$/, '$1'))];
}

/** Load a language's catalog (and its base language's) without switching to it. */
export async function loadLanguage(code: string): Promise<void> {
  const chain = fallbackChain(code).filter((c) => c !== DEFAULT_LANGUAGE && !catalogs[c]);
  await Promise.all(chain.map(async (c) => {
    const load = loaderFor(c);
    if (!load) return;
    try {
      catalogs[c] = (await load()).default;
    } catch {
      /* A chunk that fails to load leaves English in place. */
    }
  }));
}

/**
 * Switch the UI language. Unknown codes fall back to English. Resolves once
 * the catalog is loaded and every useT() consumer has been told.
 */
export async function setLanguage(code: string): Promise<void> {
  const next = matchLanguage(code)?.code ?? DEFAULT_LANGUAGE;
  await loadLanguage(next);
  current = next;
  version++;
  if (typeof document !== 'undefined') {
    for (const id of ['wpos-chat-root', 'wpchat-next-root', 'wpos-portal-root']) {
      document.getElementById(id)?.setAttribute('lang', next);
    }
  }
  listeners.forEach((fn) => fn());
}

export function getLanguage(): string {
  return current;
}

/** Changes on every language switch; the useSyncExternalStore snapshot. */
export function getI18nVersion(): number {
  return version;
}

export function subscribeLanguage(fn: () => void): () => void {
  listeners.add(fn);
  return () => { listeners.delete(fn); };
}

function fallbackChain(code: string): string[] {
  const chain = [code];
  const base = code.split('-')[0];
  if (base !== code) chain.push(base);
  if (!chain.includes(DEFAULT_LANGUAGE)) chain.push(DEFAULT_LANGUAGE);
  return chain;
}

function lookup(key: string, lang: string): string | undefined {
  for (const c of fallbackChain(lang)) {
    const v = catalogs[c]?.[key];
    if (typeof v === 'string' && v !== '') return v;
  }
  return undefined;
}

const pluralRules = new Map<string, Intl.PluralRules>();
function pluralCategory(lang: string, count: number): string {
  let rules = pluralRules.get(lang);
  if (!rules) {
    try { rules = new Intl.PluralRules(lang); } catch { rules = new Intl.PluralRules(DEFAULT_LANGUAGE); }
    pluralRules.set(lang, rules);
  }
  return rules.select(count);
}

function interpolate(text: string, vars?: TranslateVars): string {
  if (!vars) return text;
  return text.replace(/\{(\w+)\}/g, (m, name: string) => (name in vars ? String(vars[name]) : m));
}

/** Translate `key` in the current language. */
export function t(key: string, vars?: TranslateVars): string {
  return translate(current, key, vars);
}

/** Translate `key` in an explicit language (tests, previews). */
export function translate(lang: string, key: string, vars?: TranslateVars): string {
  let text: string | undefined;
  if (vars && typeof vars.count === 'number') {
    const n = vars.count;
    text = lookup(`${key}_${pluralCategory(lang, n)}`, lang)
      ?? lookup(`${key}_other`, lang)
      // English plural forms as the last resort, so a catalog that only
      // translated the base key still gets a grammatical English fallback.
      ?? catalogs[DEFAULT_LANGUAGE][`${key}_${pluralCategory(DEFAULT_LANGUAGE, n)}`];
  }
  text = text ?? lookup(key, lang);
  if (text === undefined) {
    if (import.meta.env?.DEV) console.warn(`[i18n] missing key: ${key}`);
    return key;
  }
  return interpolate(text, vars);
}

/** Test helper: forget loaded catalogs and go back to English. */
export function resetI18nForTests(): void {
  for (const k of Object.keys(catalogs)) if (k !== DEFAULT_LANGUAGE) delete catalogs[k];
  current = DEFAULT_LANGUAGE;
  version++;
  listeners.forEach((fn) => fn());
}
