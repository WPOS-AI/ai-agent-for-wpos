/**
 * The translation system behind Settings → Language: lookup with an English
 * fallback per key, placeholders, plurals, live switching, and the language
 * registry (native names, RTL detection, WordPress-locale matching).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import en from './locales/en.json';
import {
  getLanguage, resetI18nForTests, setLanguage, subscribeLanguage, t, translate, translatedLanguages,
} from './index';
import { effectiveDirection, LANGUAGES, languageDirection, matchLanguage, RTL_LANGUAGES } from './languages';

afterEach(() => {
  resetI18nForTests();
  document.body.innerHTML = '';
});

describe('t()', () => {
  it('returns the English text by default', () => {
    expect(t('common.save')).toBe('Save');
    expect(getLanguage()).toBe('en');
  });

  it('fills {placeholders}', () => {
    expect(t('settings.language.auto', { name: 'اردو' })).toBe('Auto (اردو)');
  });

  it('leaves an unknown placeholder visible rather than dropping text', () => {
    expect(translate('en', 'settings.language.auto', {})).toBe('Auto ({name})');
  });

  it('returns the key itself for a key no catalog has, never a blank', () => {
    expect(t('no.such.key')).toBe('no.such.key');
  });
});

describe('setLanguage()', () => {
  it('switches language, tells subscribers and tags the app with lang=""', async () => {
    document.body.innerHTML = '<div id="wpos-chat-root"></div>';
    const seen = vi.fn();
    const off = subscribeLanguage(seen);
    await setLanguage('ur');
    off();
    expect(getLanguage()).toBe('ur');
    expect(seen).toHaveBeenCalled();
    expect(document.getElementById('wpos-chat-root')).toHaveProperty('lang', 'ur');
  });

  it('matches a WordPress locale to a supported language', async () => {
    await setLanguage('fr_FR');
    expect(getLanguage()).toBe('fr');
    await setLanguage('zh_CN');
    expect(getLanguage()).toBe('zh-CN');
  });

  it('falls back to English for an unsupported code', async () => {
    await setLanguage('tlh');
    expect(getLanguage()).toBe('en');
  });

  it('falls back to English per key when a catalog lacks a string', async () => {
    // Swahili is offered in the dropdown but ships no catalog.
    await setLanguage('sw');
    expect(getLanguage()).toBe('sw');
    expect(t('common.save')).toBe('Save');
  });
});

describe('plurals', () => {
  it('picks the CLDR plural form for the language', () => {
    const cat = en as Record<string, string>;
    const pluralKey = Object.keys(cat).find((k) => k.endsWith('_one'));
    if (!pluralKey) return; // no plural strings extracted yet
    const base = pluralKey.slice(0, -'_one'.length);
    expect(translate('en', base, { count: 1 })).toBe(cat[`${base}_one`].replace('{count}', '1'));
    expect(translate('en', base, { count: 5 })).toBe(cat[`${base}_other`].replace('{count}', '5'));
  });
});

describe('language registry', () => {
  it('lists every language once, under its native name', () => {
    const codes = LANGUAGES.map((l) => l.code.toLowerCase());
    expect(new Set(codes).size).toBe(codes.length);
    const byCode = Object.fromEntries(LANGUAGES.map((l) => [l.code, l.nativeName]));
    expect(byCode.ur).toBe('اردو');
    expect(byCode.ar).toBe('العربية');
    expect(byCode.hi).toBe('हिन्दी');
    expect(byCode.fr).toBe('Français');
    expect(byCode.he).toBe('עברית');
    expect(byCode.fa).toBe('فارسی');
    expect(byCode.es).toBe('Español');
    expect(byCode['zh-CN']).toBe('简体中文');
    expect(byCode.de).toBe('Deutsch');
  });

  it('lays out Urdu, Arabic, Hebrew and Persian right-to-left', () => {
    for (const code of ['ur', 'ar', 'he', 'fa', 'ar-EG', 'fa_IR']) expect(languageDirection(code)).toBe('rtl');
  });

  it('lays out English, Hindi, French and others left-to-right', () => {
    for (const code of ['en', 'hi', 'fr', 'es', 'zh-CN', 'de', 'ku']) expect(languageDirection(code)).toBe('ltr');
  });

  it('every RTL language in the set is offered in the dropdown', () => {
    for (const code of RTL_LANGUAGES) expect(matchLanguage(code)?.code).toBe(code);
  });

  it('matches WordPress locales, regions and scripts', () => {
    expect(matchLanguage('ur')?.code).toBe('ur');
    expect(matchLanguage('de_DE')?.code).toBe('de');
    expect(matchLanguage('pt_PT')?.code).toBe('pt-PT');
    expect(matchLanguage('pt_AO')?.code).toBe('pt-BR');
    expect(matchLanguage('zh_TW')?.code).toBe('zh-TW');
    expect(matchLanguage('zh_HK')?.code).toBe('zh-TW');
    expect(matchLanguage('xx')).toBeNull();
  });

  it('every shipped catalog belongs to an offered language', () => {
    for (const code of translatedLanguages()) expect(matchLanguage(code)?.code).toBe(code);
  });
});

describe('effectiveDirection', () => {
  it('a forced layout direction wins', () => {
    expect(effectiveDirection('ltr', 'ar', 'rtl')).toBe('ltr');
    expect(effectiveDirection('rtl', 'fr', 'ltr')).toBe('rtl');
  });
  it('otherwise the chosen language decides', () => {
    expect(effectiveDirection('auto', 'ur', 'ltr')).toBe('rtl');
    expect(effectiveDirection('auto', 'hi', 'rtl')).toBe('ltr');
  });
  it('with both on auto, WordPress decides (the original behaviour)', () => {
    expect(effectiveDirection('auto', 'auto', 'ltr')).toBe('ltr');
    expect(effectiveDirection('auto', 'auto', 'rtl')).toBe('rtl');
    expect(effectiveDirection(undefined, undefined, 'rtl')).toBe('rtl');
  });
});
