import { ApiError, TimeoutError } from '../../services/api';
import { t } from '../../i18n';

/* Turns whatever broke while sending a bug report or ticket into a sentence
   the person can act on. The backend's own text ("User not authenticated",
   "Upload failed", a bare status) means nothing to someone filing a report,
   so it never reaches the screen as-is. */
export function reportErrorMessage(err: unknown, status?: number): string {
  const code = status ?? (err instanceof ApiError ? err.status : undefined);
  const raw = err instanceof Error ? err.message : '';

  if (code === 401 || code === 403 || /not authenticated|unauthori[sz]ed|invalid token|jwt/i.test(raw)) {
    return t('modals.reportError.auth');
  }
  if (err instanceof TimeoutError) {
    return t('modals.reportError.timeout');
  }
  if (code === 413) {
    return t('modals.reportError.tooLarge');
  }
  if (code === 429) {
    return t('modals.reportError.rateLimited');
  }
  if (code !== undefined && code >= 500) {
    return t('modals.reportError.server');
  }
  if (err instanceof TypeError || /failed to fetch|network/i.test(raw)) {
    return t('modals.reportError.network');
  }
  return t('modals.reportError.generic');
}
