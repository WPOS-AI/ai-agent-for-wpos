import { act, renderHook, cleanup } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';
vi.mock('../services/api', () => ({conversationsApi: {get: vi.fn()}}));
import { conversationsApi } from '../services/api';
import { useConversations } from './useConversations';
import { startsNewTurn } from '../utils/turnBoundary';
afterEach(cleanup);

it('restores next-turn receipts, client correlation and ordering without converting them to steers', async () => {
  vi.mocked(conversationsApi.get).mockResolvedValue({conversation:{id:'c'},messages:[
    {id:'p',role:'user',content:'first',created_at:'2026-09-24T00:00:00Z'},
    {id:'a',role:'assistant',content:'answer',created_at:'2026-09-24T00:00:01Z'},
    {id:'n',role:'user',content:'next',created_at:'2026-09-24T00:00:02Z',metadata:{steered:true,steerDelivery:'next_turn',clientMessageId:'client-n'}},
  ]} as any);
  const {result} = renderHook(() => useConversations({autoLoad:false}));
  await act(async () => { await result.current.selectConversation('c'); });
  expect(result.current.currentMessages.map(m => m.id)).toEqual(['p','a','n']);
  const next = result.current.currentMessages[2];
  expect(next.steerState).toBe('next_turn');
  expect(next.clientMessageId).toBe('client-n');
  expect(startsNewTurn(next)).toBe(true);
});
