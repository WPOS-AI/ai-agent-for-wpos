import { describe, expect, it } from 'vitest';
import { advancePermission, enqueuePermission, expirePermission, type PermissionQueueState } from './permissionQueue';
import type { PermissionRequest } from '../types';

const plain = (id: string): PermissionRequest => ({ requestId: id, tool: 'mcp__x__do_thing', input: {} });
const gated = (id: string): PermissionRequest => ({
  requestId: id,
  tool: 'mcp__gate__woo_create_refund',
  input: {},
  gate: { nonce: `n-${id}`, headline: 'Refund', title: 'Refund an order', category: 'money', irreversible: true, lines: [] },
});
const empty: PermissionQueueState = { current: null, queue: [] };

describe('permission queue', () => {
  it('shows the first request immediately', () => {
    const s = enqueuePermission(empty, plain('a'));
    expect(s.current?.requestId).toBe('a');
    expect(s.queue).toEqual([]);
  });

  it('a non-gated request arriving behind a gated modal is queued, not substituted', () => {
    let s = enqueuePermission(empty, gated('g'));
    s = enqueuePermission(s, plain('p'));
    expect(s.current?.requestId).toBe('g');
    expect(s.current?.gate?.nonce).toBe('n-g');
    expect(s.queue.map((q) => q.requestId)).toEqual(['p']);
  });

  it('answering the gated prompt reveals the queued one, in arrival order', () => {
    let s = enqueuePermission(empty, gated('g'));
    s = enqueuePermission(s, plain('p1'));
    s = enqueuePermission(s, plain('p2'));
    s = advancePermission(s);
    expect(s.current?.requestId).toBe('p1');
    s = advancePermission(s);
    expect(s.current?.requestId).toBe('p2');
    s = advancePermission(s);
    expect(s).toEqual(empty);
  });

  it('a repeated requestId is not queued twice', () => {
    let s = enqueuePermission(empty, plain('a'));
    s = enqueuePermission(s, plain('b'));
    s = enqueuePermission(s, plain('b'));
    s = enqueuePermission(s, plain('a'));
    expect(s.queue.map((q) => q.requestId)).toEqual(['b']);
  });

  it('expiry of the current prompt advances; expiry of a queued one just removes it', () => {
    let s = enqueuePermission(empty, gated('g'));
    s = enqueuePermission(s, plain('p1'));
    s = enqueuePermission(s, plain('p2'));
    s = expirePermission(s, 'p1');
    expect(s.current?.requestId).toBe('g');
    expect(s.queue.map((q) => q.requestId)).toEqual(['p2']);
    s = expirePermission(s, 'g');
    expect(s.current?.requestId).toBe('p2');
    expect(expirePermission(s, 'unknown')).toBe(s);
  });
});
