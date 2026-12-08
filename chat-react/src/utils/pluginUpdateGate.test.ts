import { describe, it, expect, beforeEach } from 'vitest';
import { shouldOfferPluginUpdate, readAppliedUpdateVersion, UPDATE_APPLIED_KEY, coreUpdateRedirect } from './pluginUpdateGate';

const offer = { updateAvailable: true, updateVersion: '2.4.0', canUpdatePlugin: '1' };

describe('shouldOfferPluginUpdate', () => {
  it('offers the update in a fresh tab (dashboard "Build with AI" path)', () => {
    expect(shouldOfferPluginUpdate(offer, null)).toBe(true);
  });

  it('still offers a NEWER release in a tab that applied an older one (direct path)', () => {
    expect(shouldOfferPluginUpdate(offer, '2.3.0')).toBe(true);
  });

  it('still offers the release in a tab that carries a legacy "dismissed" flag', () => {
    expect(shouldOfferPluginUpdate(offer, 'dismissed')).toBe(true);
  });

  it('still offers when a legacy version-less applied marker is present', () => {
    expect(shouldOfferPluginUpdate(offer, '1')).toBe(true);
    expect(shouldOfferPluginUpdate(offer, 'true')).toBe(true);
  });

  it('hides the exact version just applied (post-update reload)', () => {
    expect(shouldOfferPluginUpdate(offer, '2.4.0')).toBe(false);
  });

  it('hides when no update is available or config is missing', () => {
    expect(shouldOfferPluginUpdate({ ...offer, updateAvailable: false }, null)).toBe(false);
    expect(shouldOfferPluginUpdate(null, null)).toBe(false);
    expect(shouldOfferPluginUpdate(undefined, null)).toBe(false);
  });

  it('hides for a member whose owner withheld canUpdatePlugin, shows when unknown', () => {
    expect(shouldOfferPluginUpdate({ ...offer, canUpdatePlugin: '0' }, null)).toBe(false);
    expect(shouldOfferPluginUpdate({ ...offer, canUpdatePlugin: '' }, null)).toBe(true);
  });
});

describe('readAppliedUpdateVersion', () => {
  beforeEach(() => sessionStorage.clear());

  it('reads the applied marker from sessionStorage', () => {
    expect(readAppliedUpdateVersion()).toBeNull();
    sessionStorage.setItem(UPDATE_APPLIED_KEY, '2.4.0');
    expect(readAppliedUpdateVersion()).toBe('2.4.0');
  });
});

describe('coreUpdateRedirect (features.self_updater)', () => {
  it('uses the plugin\'s own updater when features is missing (full edition)', () => {
    expect(coreUpdateRedirect(undefined)).toBeNull();
    expect(coreUpdateRedirect(null)).toBeNull();
    expect(coreUpdateRedirect({ adminUrl: 'https://s.test/wp-admin/' })).toBeNull();
    expect(coreUpdateRedirect({ features: {} })).toBeNull();
    expect(coreUpdateRedirect({ features: { self_updater: true } })).toBeNull();
  });

  it('sends the free edition to core\'s updates screen', () => {
    expect(coreUpdateRedirect({ features: { self_updater: false }, adminUrl: 'https://s.test/wp-admin/' }))
      .toBe('https://s.test/wp-admin/update-core.php');
    expect(coreUpdateRedirect({ features: { self_updater: false }, adminUrl: 'https://s.test/wp-admin' }))
      .toBe('https://s.test/wp-admin/update-core.php');
    expect(coreUpdateRedirect({ features: { self_updater: false } })).toBe('/wp-admin/update-core.php');
  });
});
