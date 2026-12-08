import { useState } from 'react';
import { EmailCodeOnboarding } from './EmailCodeOnboarding';
import { LicenseOnboarding } from './LicenseOnboarding';

/**
 * What App shows when this site is not connected.
 *
 * The email + code sign-in first — one field, the whole onboarding for a new
 * install — with the licence-key screen one click away. Settings opens the
 * licence screen directly (Migrate a site, Reconnect: it sets
 * `ewb-license-deliberate` / `ewb-license-mode`), so those flows are untouched.
 */
function settingsAskedForLicenceScreen(): boolean {
  try {
    return sessionStorage.getItem('ewb-license-deliberate') === '1'
      || !!sessionStorage.getItem('ewb-license-mode');
  } catch {
    return false;
  }
}

export function ConnectScreen() {
  const [withKey, setWithKey] = useState(settingsAskedForLicenceScreen);

  if (withKey) {
    return <LicenseOnboarding onUseEmail={() => setWithKey(false)} />;
  }
  return <EmailCodeOnboarding onUseLicenseKey={() => setWithKey(true)} />;
}
