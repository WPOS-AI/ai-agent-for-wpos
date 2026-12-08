import { useCallback, useSyncExternalStore } from 'react';
import { getI18nVersion, getLanguage, subscribeLanguage, t as translateCurrent, type TranslateVars } from './index';

/**
 * Translation hook. Re-renders the component when Settings → Language
 * switches the UI language.
 *
 *   const { t } = useT();
 *   <button>{t('common.save')}</button>
 */
export function useT(): { t: (key: string, vars?: TranslateVars) => string; lang: string } {
  const version = useSyncExternalStore(subscribeLanguage, getI18nVersion, getI18nVersion);
  // `version` keeps the callback identity tied to the language, so memoised
  // children that take `t` as a prop re-render on a switch too.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  const t = useCallback((key: string, vars?: TranslateVars) => translateCurrent(key, vars), [version]);
  return { t, lang: getLanguage() };
}
