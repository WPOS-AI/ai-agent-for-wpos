import { beforeEach, describe, expect, it, vi } from 'vitest';

const list = vi.fn();
vi.mock('./hostingApi', () => ({ listHostingProviders: () => list() }));

import { getCachedHostingProviders, preloadHostingProviders, refreshHostingProviders, __resetHostingCache } from './hostingCache';

beforeEach(() => { __resetHostingCache(); list.mockReset().mockResolvedValue([{ id: 'cloudways' }]); });

describe('hosting providers cache', () => {
  it('is empty until the first answer, then readable synchronously', async () => {
    expect(getCachedHostingProviders()).toBeNull();
    await refreshHostingProviders();
    expect(getCachedHostingProviders()).toEqual([{ id: 'cloudways' }]);
  });

  it('shares one request between concurrent callers and the warm-up', async () => {
    preloadHostingProviders();
    await Promise.all([refreshHostingProviders(), refreshHostingProviders()]);
    expect(list).toHaveBeenCalledTimes(1);
  });

  it('warm-up is a no-op once full, and a failure leaves the cache empty and retryable', async () => {
    await refreshHostingProviders();
    preloadHostingProviders();
    expect(list).toHaveBeenCalledTimes(1);
    __resetHostingCache();
    list.mockRejectedValueOnce(new Error('down'));
    preloadHostingProviders();
    await new Promise((r) => setTimeout(r, 0));
    expect(getCachedHostingProviders()).toBeNull();
    await expect(refreshHostingProviders()).resolves.toEqual([{ id: 'cloudways' }]);
  });
});
