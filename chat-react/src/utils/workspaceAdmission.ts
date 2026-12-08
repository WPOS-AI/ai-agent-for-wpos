const CODES = new Set(['WORKSPACE_BUSY', 'STORAGE_CAPACITY', 'MIGRATION_REQUIRED', 'STORAGE_UNAVAILABLE', 'RUNTIME_DRAINING']);

import { t as translate } from '../i18n';

export function workspaceAdmissionStatus(msg: { code?: string; message?: string; retryable?: boolean }) {
  if (!msg.code || !CODES.has(msg.code)) return null;
  // Older beta backends marked capacity/migration retryable. These still need
  // an operator, so do not reconnect indefinitely against those versions.
  const retryable = msg.retryable !== false && !['STORAGE_CAPACITY', 'MIGRATION_REQUIRED'].includes(msg.code);
  return { retryable, message: retryable ? translate('notify.preparingWorkspace') : msg.message || translate('errors.workspaceUnavailable') };
}
