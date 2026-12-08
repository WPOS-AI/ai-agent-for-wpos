import * as React from 'react';
import { settingsApi } from '../../services/settingsApi';
import type { NativeWidgetsState } from '../../types/settings';
import { SettingsCard, SettingsRowTitle, SettingsToggle } from './primitives';
import { t as translate } from '../../i18n';
import { useT } from '../../i18n/react';

export function NativeWidgetsSection() {
  const { t } = useT();
  const [state, setState] = React.useState<NativeWidgetsState | null>(null);
  const [busy, setBusy] = React.useState(false);
  const [loading, setLoading] = React.useState(true);
  const [error, setError] = React.useState<string | null>(null);
  const [saved, setSaved] = React.useState(false);

  const load = React.useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      setState(await settingsApi.widgetBuilder.getNativeWidgets());
    } catch (e) {
      setError(e instanceof Error ? e.message : translate('settingsSections.nativeWidgets.error.load'));
    } finally {
      setLoading(false);
    }
  }, []);

  React.useEffect(() => { void load(); }, [load]);

  const toggle = async () => {
    if (!state || busy || loading) return;
    setBusy(true);
    setSaved(false);
    setError(null);
    try {
      setState(await settingsApi.widgetBuilder.setNativeWidgets(!state.enabled));
      setSaved(true);
    } catch (e) {
      setError(e instanceof Error ? e.message : t('settingsSections.nativeWidgets.error.change'));
      // Another admin or site-code override may have changed the setting.
      try { setState(await settingsApi.widgetBuilder.getNativeWidgets()); } catch { /* keep the refusal visible */ }
    } finally {
      setBusy(false);
    }
  };

  return (
    <SettingsCard layout="stack">
      <div className="flex items-center justify-between" style={{ gap: 16 }}>
        <SettingsRowTitle
          title={t('settingsSections.nativeWidgets.title')}
          subtitle={t('settingsSections.nativeWidgets.subtitle')}
        />
        {state || loading ? (
          <SettingsToggle
            checked={!!state?.enabled}
            onChange={() => { void toggle(); }}
            label={t('settingsSections.nativeWidgets.toggleLabel')}
            disabled={loading || busy || !state || !state.can_change || (!state.enabled && !state.elementor_ready)}
          />
        ) : (
          <button
            type="button"
            onClick={() => { void load(); }}
            className="native-widgets-btn inline-flex items-center justify-center shrink-0"
            aria-label={t('settingsSections.nativeWidgets.retryLabel')}
          >
            {t('common.retry')}
          </button>
        )}
      </div>
      {state?.message && <p style={{ marginTop: 10, fontSize: 13 }}>{state.message}</p>}
      {saved && <p role="status" style={{ marginTop: 10, fontSize: 13 }}>{t('settingsSections.nativeWidgets.saved')}</p>}
      {error && <p role="alert" style={{ marginTop: 10, fontSize: 13, color: 'var(--color-error, #ef4444)' }}>{error}</p>}
    </SettingsCard>
  );
}
