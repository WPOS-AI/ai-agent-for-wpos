/**
 * Languages the WPOS UI can be shown in.
 *
 * Every language here appears in Settings → Language under its own (native)
 * name. A language only needs a catalog in ./locales/<code>.json to be
 * translated; without one, or for any string its catalog lacks, the UI falls
 * back to English. Direction is derived from the language: RTL scripts
 * (Arabic, Hebrew, Persian, Urdu…) lay the app out right-to-left.
 *
 * To add a language: add a row below (BCP 47 code, native name, English
 * name) and, when a translation exists, a locales/<code>.json file. Nothing
 * else needs to change.
 */
import type { TextDirection } from '../utils/direction';

export interface Language {
  /** BCP 47 code, e.g. 'ar', 'zh-CN', 'pt-BR'. */
  code: string;
  /** The language's name in itself, shown in the dropdown. */
  nativeName: string;
  /** English name, for search and for screen readers. */
  englishName: string;
}

export const DEFAULT_LANGUAGE = 'en';

/** Primary language subtags written right-to-left. */
export const RTL_LANGUAGES = new Set(['ar', 'he', 'fa', 'ur', 'ps', 'sd', 'ug', 'ckb', 'dv', 'yi']);

export const LANGUAGES: readonly Language[] = [
  { code: 'en', nativeName: 'English', englishName: 'English' },
  { code: 'ar', nativeName: 'العربية', englishName: 'Arabic' },
  { code: 'ur', nativeName: 'اردو', englishName: 'Urdu' },
  { code: 'hi', nativeName: 'हिन्दी', englishName: 'Hindi' },
  { code: 'fr', nativeName: 'Français', englishName: 'French' },
  { code: 'he', nativeName: 'עברית', englishName: 'Hebrew' },
  { code: 'fa', nativeName: 'فارسی', englishName: 'Persian' },
  { code: 'es', nativeName: 'Español', englishName: 'Spanish' },
  { code: 'zh-CN', nativeName: '简体中文', englishName: 'Chinese (Simplified)' },
  { code: 'zh-TW', nativeName: '繁體中文', englishName: 'Chinese (Traditional)' },
  { code: 'de', nativeName: 'Deutsch', englishName: 'German' },
  { code: 'pt-BR', nativeName: 'Português (Brasil)', englishName: 'Portuguese (Brazil)' },
  { code: 'pt-PT', nativeName: 'Português (Portugal)', englishName: 'Portuguese (Portugal)' },
  { code: 'it', nativeName: 'Italiano', englishName: 'Italian' },
  { code: 'nl', nativeName: 'Nederlands', englishName: 'Dutch' },
  { code: 'ru', nativeName: 'Русский', englishName: 'Russian' },
  { code: 'uk', nativeName: 'Українська', englishName: 'Ukrainian' },
  { code: 'pl', nativeName: 'Polski', englishName: 'Polish' },
  { code: 'tr', nativeName: 'Türkçe', englishName: 'Turkish' },
  { code: 'ja', nativeName: '日本語', englishName: 'Japanese' },
  { code: 'ko', nativeName: '한국어', englishName: 'Korean' },
  { code: 'id', nativeName: 'Bahasa Indonesia', englishName: 'Indonesian' },
  { code: 'ms', nativeName: 'Bahasa Melayu', englishName: 'Malay' },
  { code: 'vi', nativeName: 'Tiếng Việt', englishName: 'Vietnamese' },
  { code: 'th', nativeName: 'ไทย', englishName: 'Thai' },
  { code: 'bn', nativeName: 'বাংলা', englishName: 'Bengali' },
  { code: 'pa', nativeName: 'ਪੰਜਾਬੀ', englishName: 'Punjabi' },
  { code: 'gu', nativeName: 'ગુજરાતી', englishName: 'Gujarati' },
  { code: 'mr', nativeName: 'मराठी', englishName: 'Marathi' },
  { code: 'ta', nativeName: 'தமிழ்', englishName: 'Tamil' },
  { code: 'te', nativeName: 'తెలుగు', englishName: 'Telugu' },
  { code: 'kn', nativeName: 'ಕನ್ನಡ', englishName: 'Kannada' },
  { code: 'ml', nativeName: 'മലയാളം', englishName: 'Malayalam' },
  { code: 'ne', nativeName: 'नेपाली', englishName: 'Nepali' },
  { code: 'si', nativeName: 'සිංහල', englishName: 'Sinhala' },
  { code: 'ps', nativeName: 'پښتو', englishName: 'Pashto' },
  { code: 'sd', nativeName: 'سنڌي', englishName: 'Sindhi' },
  { code: 'ckb', nativeName: 'کوردی', englishName: 'Central Kurdish' },
  { code: 'ku', nativeName: 'Kurdî', englishName: 'Kurdish (Kurmanji)' },
  { code: 'ug', nativeName: 'ئۇيغۇرچە', englishName: 'Uyghur' },
  { code: 'dv', nativeName: 'ދިވެހި', englishName: 'Dhivehi' },
  { code: 'yi', nativeName: 'ייִדיש', englishName: 'Yiddish' },
  { code: 'sv', nativeName: 'Svenska', englishName: 'Swedish' },
  { code: 'da', nativeName: 'Dansk', englishName: 'Danish' },
  { code: 'nb', nativeName: 'Norsk bokmål', englishName: 'Norwegian Bokmål' },
  { code: 'fi', nativeName: 'Suomi', englishName: 'Finnish' },
  { code: 'is', nativeName: 'Íslenska', englishName: 'Icelandic' },
  { code: 'cs', nativeName: 'Čeština', englishName: 'Czech' },
  { code: 'sk', nativeName: 'Slovenčina', englishName: 'Slovak' },
  { code: 'hu', nativeName: 'Magyar', englishName: 'Hungarian' },
  { code: 'ro', nativeName: 'Română', englishName: 'Romanian' },
  { code: 'bg', nativeName: 'Български', englishName: 'Bulgarian' },
  { code: 'el', nativeName: 'Ελληνικά', englishName: 'Greek' },
  { code: 'sr', nativeName: 'Српски', englishName: 'Serbian' },
  { code: 'hr', nativeName: 'Hrvatski', englishName: 'Croatian' },
  { code: 'bs', nativeName: 'Bosanski', englishName: 'Bosnian' },
  { code: 'sl', nativeName: 'Slovenščina', englishName: 'Slovenian' },
  { code: 'mk', nativeName: 'Македонски', englishName: 'Macedonian' },
  { code: 'sq', nativeName: 'Shqip', englishName: 'Albanian' },
  { code: 'lt', nativeName: 'Lietuvių', englishName: 'Lithuanian' },
  { code: 'lv', nativeName: 'Latviešu', englishName: 'Latvian' },
  { code: 'et', nativeName: 'Eesti', englishName: 'Estonian' },
  { code: 'ka', nativeName: 'ქართული', englishName: 'Georgian' },
  { code: 'hy', nativeName: 'Հայերեն', englishName: 'Armenian' },
  { code: 'az', nativeName: 'Azərbaycan dili', englishName: 'Azerbaijani' },
  { code: 'kk', nativeName: 'Қазақ тілі', englishName: 'Kazakh' },
  { code: 'uz', nativeName: 'Oʻzbekcha', englishName: 'Uzbek' },
  { code: 'mn', nativeName: 'Монгол', englishName: 'Mongolian' },
  { code: 'km', nativeName: 'ខ្មែរ', englishName: 'Khmer' },
  { code: 'lo', nativeName: 'ລາວ', englishName: 'Lao' },
  { code: 'my', nativeName: 'မြန်မာ', englishName: 'Burmese' },
  { code: 'tl', nativeName: 'Tagalog', englishName: 'Filipino' },
  { code: 'sw', nativeName: 'Kiswahili', englishName: 'Swahili' },
  { code: 'am', nativeName: 'አማርኛ', englishName: 'Amharic' },
  { code: 'ha', nativeName: 'Hausa', englishName: 'Hausa' },
  { code: 'yo', nativeName: 'Yorùbá', englishName: 'Yoruba' },
  { code: 'ig', nativeName: 'Igbo', englishName: 'Igbo' },
  { code: 'zu', nativeName: 'isiZulu', englishName: 'Zulu' },
  { code: 'af', nativeName: 'Afrikaans', englishName: 'Afrikaans' },
  { code: 'ca', nativeName: 'Català', englishName: 'Catalan' },
  { code: 'eu', nativeName: 'Euskara', englishName: 'Basque' },
  { code: 'gl', nativeName: 'Galego', englishName: 'Galician' },
  { code: 'cy', nativeName: 'Cymraeg', englishName: 'Welsh' },
  { code: 'ga', nativeName: 'Gaeilge', englishName: 'Irish' },
];

const BY_CODE = new Map(LANGUAGES.map((l) => [l.code.toLowerCase(), l]));

/**
 * The supported language for any locale string — a WordPress locale
 * ('fr_FR', 'zh_CN', 'pt_BR'), a BCP 47 tag, or a bare language — or
 * null. Tries the exact region first, then the base language.
 */
export function matchLanguage(locale: string | null | undefined): Language | null {
  if (!locale) return null;
  const tag = String(locale).trim().replace(/_/g, '-').toLowerCase();
  if (!tag) return null;
  const exact = BY_CODE.get(tag);
  if (exact) return exact;
  const base = tag.split('-')[0];
  if (base === 'zh') return BY_CODE.get(tag.includes('tw') || tag.includes('hk') || tag.includes('hant') ? 'zh-tw' : 'zh-cn') ?? null;
  if (base === 'pt') return BY_CODE.get('pt-br') ?? null;
  return BY_CODE.get(base) ?? null;
}

/** Writing direction of a language (by its primary subtag). */
export function languageDirection(code: string | null | undefined): TextDirection {
  const base = String(code || '').replace(/_/g, '-').toLowerCase().split('-')[0];
  return RTL_LANGUAGES.has(base) ? 'rtl' : 'ltr';
}

/**
 * The layout direction WPOS renders in:
 *  - a forced Settings → Layout direction ('ltr' / 'rtl') wins;
 *  - otherwise a language chosen in Settings → Language decides (Urdu,
 *    Arabic, Hebrew, Persian… are RTL);
 *  - otherwise ('auto' language) the WordPress admin language does, which
 *    is exactly the behaviour before either setting existed.
 */
export function effectiveDirection(
  directionPreference: string | null | undefined,
  languagePreference: string | null | undefined,
  wordpress: TextDirection,
): TextDirection {
  if (directionPreference === 'ltr' || directionPreference === 'rtl') return directionPreference;
  if (languagePreference && languagePreference !== 'auto' && matchLanguage(languagePreference)) {
    return languageDirection(languagePreference);
  }
  return wordpress;
}
