import * as React from 'react';
import { X, Check } from 'lucide-react';
import { useT } from '../../i18n/react';
import { t as translate } from '../../i18n';

type UpdateState = 'available' | 'updating' | 'updated' | 'error';

interface PluginUpdateBannerProps {
  onDismiss: () => void;
}

/**
 * Plugin update notification banner — Figma node 1970:4017.
 * Blue wrapper (#0f4f83, 21px radius) that sits above the chat input.
 *
 * Flow:
 * 1. "Plugin update is available" + "Update Now" button + X close
 * 2. Click "Update Now" → "Updating..." with dotted spinning circle
 * 3. Success → "Updated" for 3 seconds
 * 4. Auto-dismiss → banner disappears, input returns to normal
 */
export function PluginUpdateBanner({ onDismiss }: PluginUpdateBannerProps) {
  const { t } = useT();
  const [state, setState] = React.useState<UpdateState>('available');
  const [errorMsg, setErrorMsg] = React.useState('');

  const handleUpdate = React.useCallback(async () => {
    const config = window.wposConfig ?? window.wpchatNext;
    if (!config?.ajaxUrl || !config?.updateNonce || !config?.pluginFile) return;

    setState('updating');

    try {
      const body = new URLSearchParams();
      body.append('action', 'update-plugin');
      body.append('plugin', config.pluginFile);
      body.append('slug', String(config.pluginFile).split('/')[0]);
      body.append('_ajax_nonce', config.updateNonce);

      const resp = await fetch(config.ajaxUrl, {
        method: 'POST',
        credentials: 'same-origin',
        body,
      });

      const data = await resp.json();

      if (data.success) {
        setState('updated');

        // Prevent banner from reappearing on re-mount or tab switch:
        // 1. Clear the config flag so re-initialization sees false
        if (config) config.updateAvailable = false;
        // 2. Persist in sessionStorage so it survives within-page navigations
        try { sessionStorage.setItem('wpos_update_applied', config.updateVersion || 'true'); } catch {}

        // Auto-dismiss after 3 seconds
        setTimeout(() => onDismiss(), 3000);
      } else {
        const msg = data.data?.errorMessage || data.data || translate('chat.pluginUpdate.failed');
        setErrorMsg(typeof msg === 'string' ? msg : translate('chat.pluginUpdate.failed'));
        setState('error');
        // Allow retry after error — reset to available after 4 seconds
        setTimeout(() => {
          setState('available');
          setErrorMsg('');
        }, 4000);
      }
    } catch (err) {
      setErrorMsg(translate('chat.pluginUpdate.networkError'));
      setState('error');
      setTimeout(() => {
        setState('available');
        setErrorMsg('');
      }, 4000);
    }
  }, [onDismiss]);

  return (
    <div className="flex items-center justify-between px-[21px] py-[10px] min-h-[38px]">
      {/* Left: status text */}
      <div className="flex items-center gap-[8px] min-w-0">
        {state === 'updating' && <div className="update-spinner shrink-0" />}
        {state === 'updated' && <Check size={14} className="text-[#d3ecff] shrink-0" />}
        <p
          className="text-[14px] font-bold leading-[normal] text-[#d3ecff] truncate"
          style={{ fontFamily: 'var(--font-content)' }}
        >
          {state === 'available' && t('chat.pluginUpdate.available')}
          {state === 'updating' && t('chat.pluginUpdate.updating')}
          {state === 'updated' && t('chat.pluginUpdate.updated')}
          {state === 'error' && (errorMsg || t('chat.pluginUpdate.failed'))}
        </p>
      </div>

      {/* Right: action + close */}
      <div className="flex items-center gap-[10px] shrink-0">
        {state === 'available' && (
          <button
            onClick={handleUpdate}
            data-update-btn=""
            className="text-[14px] font-bold leading-[normal] text-[#d3ecff] px-[10px] py-[4.5px] rounded-[6px] whitespace-nowrap transition-colors"
            style={{ fontFamily: 'var(--font-content)' }}
          >
            {t('chat.pluginUpdate.updateNow')}
          </button>
        )}

        {(state === 'available' || state === 'error') && (
          <button
            onClick={onDismiss}
            className="text-[#d3ecff]/60 hover:text-[#d3ecff] transition-colors"
            aria-label={t('chat.pluginUpdate.dismiss')}
          >
            <X size={16} />
          </button>
        )}
      </div>
    </div>
  );
}
