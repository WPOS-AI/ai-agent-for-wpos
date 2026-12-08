import { describe, it, expect, afterEach } from 'vitest';
import {
  hiddenPanelKeys,
  isPanelAvailable,
  allPanelsHidden,
  blockedCapabilities,
  withheldPanelsAreHidden,
  startPanelPreview,
  stopPanelPreview,
  PANEL_KEYS,
  panelKeyForView,
  hiddenSubPermissionKeys,
  isSubPermissionAvailable,
  SUB_PERMISSION_KEYS,
} from './panelCapabilities';
import { canSeeReferrals } from './referral';

/**
 * Who the handoff switches actually bite.
 *
 * The whole feature turns on one distinction: `handoffMode` is unlock-aware
 * ('1' for the client, '0' for an agency admin who just typed the password)
 * while `handoffHiddenPanels` is not (non-empty for both). Reading the second
 * without the first is what made an unlocked admin get a greyed Connectors row
 * and an agent that refused to open Preview on their own site.
 */

function setConfig(handoffMode: string, hidden: string[] | undefined) {
  (window as unknown as { wposConfig?: unknown }).wposConfig = {
    handoffMode,
    ...(hidden === undefined ? {} : { handoffHiddenPanels: JSON.stringify(hidden) }),
  };
}

afterEach(() => {
  stopPanelPreview();
  delete (window as unknown as { wposConfig?: unknown }).wposConfig;
  delete (window as unknown as { wpchatNext?: unknown }).wpchatNext;
});

describe('hiddenPanelKeys — who the switches bite', () => {
  it('withholds nothing from an unlocked agency admin, even though the config lists panels', () => {
    // The plugin still SENDS the handover's list to an unlocked admin; the app
    // is what decides not to honour it.
    setConfig('0', ['preview', 'skills', 'connectors', 'settings']);

    expect(hiddenPanelKeys()).toEqual([]);
    expect(isPanelAvailable('preview')).toBe(true);
    expect(isPanelAvailable('connectors')).toBe(true);
    expect(isPanelAvailable('settings')).toBe(true);
  });

  it('sends no blocked capabilities for an unlocked admin, so the agent does not refuse', () => {
    setConfig('0', ['preview', 'skills']);
    expect(blockedCapabilities()).toEqual([]);
  });

  it('withholds the listed panels from a client behind the handover', () => {
    setConfig('1', ['preview', 'skills', 'connectors', 'settings']);

    expect(hiddenPanelKeys()).toEqual(['preview', 'skills', 'connectors', 'settings']);
    expect(isPanelAvailable('preview')).toBe(false);
    expect(isPanelAvailable('site-tree')).toBe(true);
  });

  it('removes the client’s withheld surfaces rather than greying them', () => {
    setConfig('1', ['connectors']);
    expect(withheldPanelsAreHidden()).toBe(true);
  });

  it('still blocks the client’s capabilities so the agent reports the refusal', () => {
    setConfig('1', ['preview']);
    const blocked = blockedCapabilities();
    expect(blocked.map((c) => c.key)).toEqual(['preview']);
    expect(blocked[0].capability).toContain('previewing');
  });

  it('withholds nothing when the site was never handed over', () => {
    setConfig('0', []);
    expect(hiddenPanelKeys()).toEqual([]);
  });

  it('treats an unparseable list as nothing withheld', () => {
    (window as unknown as { wposConfig?: unknown }).wposConfig = {
      handoffMode: '1',
      handoffHiddenPanels: 'not json',
    };
    expect(hiddenPanelKeys()).toEqual([]);
  });

  it('drops keys that are not real panels', () => {
    setConfig('1', ['connectors', 'not-a-panel']);
    expect(hiddenPanelKeys()).toEqual(['connectors']);
  });
});

describe('chat preview — the agency’s look at the client view', () => {
  it('overrides the unlocked admin’s full access', () => {
    setConfig('0', []);
    startPanelPreview(['connectors', 'settings']);

    expect(hiddenPanelKeys()).toEqual(['connectors', 'settings']);
    expect(isPanelAvailable('connectors')).toBe(false);
    // Preview simulates the client, so surfaces are removed, not greyed.
    expect(withheldPanelsAreHidden()).toBe(true);
  });

  it('is fully reversible', () => {
    setConfig('0', []);
    startPanelPreview(['connectors']);
    stopPanelPreview();
    expect(hiddenPanelKeys()).toEqual([]);
  });
});

describe('allPanelsHidden — the chat-only handover', () => {
  it('is true only when every panel is withheld', () => {
    setConfig('1', PANEL_KEYS.slice());
    expect(allPanelsHidden()).toBe(true);

    setConfig('1', PANEL_KEYS.slice(1));
    expect(allPanelsHidden()).toBe(false);
  });

  it('is false for an unlocked admin no matter what the config lists', () => {
    setConfig('0', PANEL_KEYS.slice());
    expect(allPanelsHidden()).toBe(false);
  });
});

describe('abilities — its own switch', () => {
  it('is governed by the abilities key, not settings', () => {
    expect(panelKeyForView('abilities')).toBe('abilities');
  });

  it('withholds Abilities without withholding Settings, and tells the agent', () => {
    setConfig('1', ['abilities']);
    expect(isPanelAvailable('abilities')).toBe(false);
    expect(isPanelAvailable('settings')).toBe(true);
    expect(blockedCapabilities().map((c) => c.key)).toEqual(['abilities']);
  });
});

describe('sub-permissions — tabs inside a granted panel', () => {
  it('withholds one Settings tab without withholding Settings', () => {
    setConfig('1', ['settings.account']);
    expect(isPanelAvailable('settings')).toBe(true);
    expect(isSubPermissionAvailable('settings.account')).toBe(false);
    expect(isSubPermissionAvailable('settings.usage')).toBe(true);
  });

  it('withholds every sub-permission of a withheld panel', () => {
    setConfig('1', ['settings']);
    expect(hiddenSubPermissionKeys()).toEqual(SUB_PERMISSION_KEYS.filter((k) => k.startsWith('settings.')));
  });

  it('tells the agent about a withheld tab, but not twice under a withheld panel', () => {
    setConfig('1', ['settings.usage']);
    expect(blockedCapabilities().map((c) => c.key)).toEqual(['settings.usage']);

    setConfig('1', ['settings', 'settings.usage']);
    expect(blockedCapabilities().map((c) => c.key)).toEqual(['settings']);
  });

  it('withholds nothing from an unlocked agency admin', () => {
    setConfig('0', ['settings.account']);
    expect(hiddenSubPermissionKeys()).toEqual([]);
  });

  it('opens Referrals to a client only when the agency granted it', () => {
    setConfig('1', ['settings.referrals']);
    expect(canSeeReferrals({})).toBe(false);

    setConfig('1', []);
    expect(canSeeReferrals({})).toBe(true);
  });
});
