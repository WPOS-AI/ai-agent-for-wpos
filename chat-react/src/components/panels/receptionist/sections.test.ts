import { describe, expect, it } from 'vitest';
import { checkStatus, salesLine, visibleChecks, diffDraft, draftFrom, freshRun, linkDomainList, type Draft } from './sections';
import type { ReceptionistState } from '../../../services/receptionistApi';

const state = {
  lead_email: '',
  agent: {
    id: 'agent_x', name: 'Sunny', status: 'live', template: 'receptionist', business_name: 'Sunrise', greeting: 'Hi', instructions: 'Be kind',
    accent_color: '#3b5bdb', take_leads: true, pass_to_team: true, supply_mode: 'auto', monthly_cap_usd: 25, fallback_to_credits: false,
    theme: { radius: 20, subtitle: 'Fast', suggestions: ['A?'] }, custom_css: '',
  },
} as unknown as ReceptionistState;

describe('receptionist editor draft', () => {
  it('builds a draft from the server state, and nothing differs before an edit', () => {
    const d = draftFrom(state)!;
    expect(d.name).toBe('Sunny');
    expect(diffDraft(d, { ...d, theme: { ...d.theme } })).toEqual({});
  });

  it('sends only what changed', () => {
    const base = draftFrom(state)!;
    const next: Draft = { ...base, greeting: 'Hello!', theme: { ...base.theme, radius: 8, header_bg: '#000000' } };
    expect(diffDraft(base, next)).toEqual({ greeting: 'Hello!', theme: { radius: 8, header_bg: '#000000' } });
  });

  it('a removed or emptied theme field is sent as null so the server resets it', () => {
    const base = draftFrom(state)!;
    const { subtitle: _gone, ...rest } = base.theme;
    void _gone;
    const next: Draft = { ...base, theme: { ...rest, suggestions: ['A?', 'B?'], launcher_label: '' } };
    expect(diffDraft(base, next)).toEqual({ theme: { subtitle: null, suggestions: ['A?', 'B?'] } });
  });

  it('link domains (PG-097): shown as text, sent as a list only when the hosts change', () => {
    const base = draftFrom({ ...state, link_domains: ['cal.com', 'app.example.com'] } as ReceptionistState)!;
    expect(base.link_domains).toBe('cal.com, app.example.com');
    expect(diffDraft(base, { ...base, link_domains: 'cal.com,  app.example.com ' })).toEqual({});
    expect(diffDraft(base, { ...base, link_domains: 'cal.com stripe.com' })).toEqual({ link_domains: ['cal.com', 'stripe.com'] });
    expect(diffDraft(base, { ...base, link_domains: '' })).toEqual({ link_domains: [] });
    expect(linkDomainList(' A.com,\nb.com ')).toEqual(['a.com', 'b.com']);
    expect(draftFrom(state)!.link_domains).toBe('');
  });

  it('no draft without a receptionist', () => {
    expect(draftFrom({ ...state, agent: null } as ReceptionistState)).toBeNull();
  });
});

describe('freshRun', () => {
  const checks = [{ question: 'a' }, { question: 'b' }];
  const run = (qs: string[]) => ({ at: '', passed: 1, total: qs.length, results: qs.map((q) => ({ question: q, pass: true, reasons: [], answer: '', ms: 1 })) });
  it('keeps a run that matches the questions', () => expect(freshRun(checks, run(['a', 'b']))).not.toBeNull());
  it('drops a run once the questions changed', () => {
    expect(freshRun(checks, run(['a']))).toBeNull();
    expect(freshRun(checks, run(['a', 'c']))).toBeNull();
    expect(freshRun(checks, null)).toBeNull();
  });
});

describe('checkStatus', () => {
  const r = { question: 'q', pass: false, reasons: [], answer: '', ms: 1 };
  it('uses the server status, and reads older runs from pass', () => {
    expect(checkStatus({ ...r, status: 'error' })).toBe('error');
    expect(checkStatus(r)).toBe('fail');
    expect(checkStatus({ ...r, pass: true })).toBe('pass');
  });
});

describe('visibleChecks', () => {
  const res = (statuses: string[]) => ({ at: '', passed: 0, total: statuses.length, results: statuses.map((s) => ({ question: 'q', status: s as 'pass', pass: s === 'pass', reasons: [], answer: '', ms: 1 })) });
  it('lists problems first and folds the passes', () => {
    expect(visibleChecks(3, null, false)).toEqual([0, 1, 2]);
    expect(visibleChecks(8, res(['pass', 'pass', 'pass', 'pass', 'pass', 'fail', 'pass', 'error']), false)).toEqual([5, 7, 0, 1]);
    expect(visibleChecks(8, null, false)).toEqual([0, 1, 2, 3]);
    expect(visibleChecks(8, null, true)).toHaveLength(8);
  });
});

describe('diffDraft lists', () => {
  it('sends skills and post types only when their contents change', () => {
    const base = { ...(draftFrom(state) as Draft), skills: ['courses'], post_types: ['lesson'] };
    expect(diffDraft(base, { ...base, skills: ['courses'], post_types: ['lesson'] })).toEqual({});
    expect(diffDraft(base, { ...base, skills: ['courses', 'events'] })).toEqual({ skills: ['courses', 'events'] });
  });
});

describe('salesLine', () => {
  it('leads with the money and counts every result', () => {
    const r = salesLine([{ kind: 'order', currency: 'GBP', count: 2, value: 243 }, { kind: 'action', currency: null, count: 1, value: 0 }]);
    expect(r.count).toBe(3);
    expect(r.money).toMatch(/243/);
    expect(salesLine(undefined)).toEqual({ money: null, count: 0 });
  });
});
