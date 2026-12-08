/**
 * Pins the platform-tips surface (kanban #1290, part B).
 *
 * Three things are worth locking down here:
 *
 *  1. **The schedule.** Atif's spec: first tip three minutes after the user
 *     starts working, up for fifteen seconds, then one every five
 *     minutes. This is an ambient hint on the session's clock, not a
 *     while-you-wait filler keyed to the run — the earlier version showed one
 *     4s into every run and rotated every 9s, which turned the strip into a
 *     ticker on any long task.
 *
 *  2. **Suppression.** A tip must not sit beside a live Tasks panel, and being
 *     suppressed must not silently cost it its turn — otherwise a user whose
 *     work always has a checklist would never see a tip at all.
 *
 *  3. **Truthfulness and length.** The content is taken from docs.wpos.ai,
 *     which is versioned separately from the plugin and already drifts from it
 *     — the docs still describe an "Expert 1M" mode and an "Auto Plan"
 *     setting, neither of which exists in this client. And on a strip that
 *     truncates without a tooltip, a long tip is simply not read.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import { useTips } from './useTips';
import { TIPS } from '../constants/tips';

const FIRST_DELAY = 3 * 60 * 1000;
const REPEAT_EVERY = 5 * 60 * 1000;
/** How long one tip stays up. Named, because several tests have to step over a
 *  tip's turn before the next one is scheduled. */
const VISIBLE = 15 * 1000;

afterEach(() => {
  vi.useRealTimers();
});

/** Render with the clock frozen, already "working". */
function renderTips(initialActive = true) {
  vi.useFakeTimers();
  return renderHook(({ active }) => useTips(active), { initialProps: { active: initialActive } });
}

describe('when the first tip appears', () => {
  it('stays away for the first three minutes of work', () => {
    const { result } = renderTips();

    expect(result.current.tip, 'nothing on the very first frame').toBeNull();
    act(() => { vi.advanceTimersByTime(FIRST_DELAY - 1000); });
    expect(result.current.tip, 'still nothing just short of three minutes').toBeNull();
  });

  it('shows once three minutes of work have passed', () => {
    const { result } = renderTips();

    act(() => { vi.advanceTimersByTime(FIRST_DELAY); });
    expect(result.current.tip).not.toBeNull();
    expect(result.current.tip!.message.length).toBeGreaterThan(0);
  });

  it('never counts time while tips are not allowed', () => {
    const { result } = renderTips(false);

    act(() => { vi.advanceTimersByTime(FIRST_DELAY * 5); });
    expect(result.current.tip, 'the clock starts when work does').toBeNull();
  });
});

describe('how long a tip stays', () => {
  it('takes itself down after fifteen seconds', () => {
    const { result } = renderTips();
    act(() => { vi.advanceTimersByTime(FIRST_DELAY); });
    expect(result.current.tip).not.toBeNull();

    act(() => { vi.advanceTimersByTime(VISIBLE - 1); });
    expect(result.current.tip, 'still up just short of fifteen seconds').not.toBeNull();

    act(() => { vi.advanceTimersByTime(1); });
    expect(result.current.tip, 'and gone at fifteen').toBeNull();
  });

  it('waits five minutes before the next one', () => {
    const { result } = renderTips();
    act(() => { vi.advanceTimersByTime(FIRST_DELAY + VISIBLE); });
    expect(result.current.tip, 'the first one has had its turn').toBeNull();

    act(() => { vi.advanceTimersByTime(REPEAT_EVERY - 1000); });
    expect(result.current.tip, 'nothing just short of five minutes').toBeNull();

    act(() => { vi.advanceTimersByTime(1000); });
    expect(result.current.tip, 'the second tip arrives on schedule').not.toBeNull();
  });

  it('shows a different tip the second time', () => {
    const { result } = renderTips();
    act(() => { vi.advanceTimersByTime(FIRST_DELAY); });
    const first = result.current.tip!.id;

    /* Each act() has to stop at the cycle boundary: the timer that ends a tip
       arms the next one from an EFFECT, and React only flushes effects when the
       act scope closes. Advance straight through and the second tip is never
       scheduled at all. */
    act(() => { vi.advanceTimersByTime(VISIBLE); });
    act(() => { vi.advanceTimersByTime(REPEAT_EVERY); });

    expect(result.current.tip, 'the second tip arrives').not.toBeNull();
    expect(result.current.tip!.id, 'the set rotates rather than repeating').not.toBe(first);
  });
});

describe('closing a tip', () => {
  it('takes that tip down immediately', () => {
    const { result } = renderTips();
    act(() => { vi.advanceTimersByTime(FIRST_DELAY); });
    expect(result.current.tip).not.toBeNull();

    act(() => { result.current.dismiss(); });
    expect(result.current.tip).toBeNull();
  });

  it('closes the tip, not the feature', () => {
    /* The old behaviour killed tips for the whole session. Atif's spec treats
       the X as "I've read this one" — the next tip still comes at its own
       time, exactly as if this one had timed out. */
    const { result } = renderTips();
    act(() => { vi.advanceTimersByTime(FIRST_DELAY); });
    act(() => { result.current.dismiss(); });

    act(() => { vi.advanceTimersByTime(REPEAT_EVERY); });
    expect(result.current.tip, 'the schedule survives a dismissal').not.toBeNull();
  });

  it('does not bring the next tip forward', () => {
    const { result } = renderTips();
    act(() => { vi.advanceTimersByTime(FIRST_DELAY); });
    act(() => { result.current.dismiss(); });

    act(() => { vi.advanceTimersByTime(REPEAT_EVERY - 1000); });
    expect(result.current.tip, 'closing early must not shorten the gap').toBeNull();
  });
});

describe('while the Tasks panel has work on it', () => {
  it('does not show a tip', () => {
    const { result, rerender } = renderTips(false);

    rerender({ active: false });
    act(() => { vi.advanceTimersByTime(FIRST_DELAY * 3); });
    expect(result.current.tip, 'a checklist the user is watching owns the stack').toBeNull();
  });

  it('takes a tip down if tasks start while it is up', () => {
    const { result, rerender } = renderTips();
    act(() => { vi.advanceTimersByTime(FIRST_DELAY); });
    expect(result.current.tip).not.toBeNull();

    rerender({ active: false });
    expect(result.current.tip).toBeNull();
  });

  it('holds the turn it was owed rather than skipping it', () => {
    /* Without this a user whose work always produces a checklist would never
       see a tip: every slot would land while the panel was up and be lost. */
    const { result, rerender } = renderTips();
    act(() => { vi.advanceTimersByTime(60_000); });

    rerender({ active: false });
    act(() => { vi.advanceTimersByTime(FIRST_DELAY * 4); });
    expect(result.current.tip, 'nothing while suppressed').toBeNull();

    rerender({ active: true });
    act(() => { vi.advanceTimersByTime(0); });
    expect(result.current.tip, 'the tip it was owed arrives once the stack clears').not.toBeNull();
  });
});

describe('the tip content set', () => {
  it('has unique ids', () => {
    const ids = TIPS.map((t) => t.id);
    expect(new Set(ids).size).toBe(ids.length);
  });

  it('points every tip at a real docs.wpos.ai page', () => {
    for (const t of TIPS) {
      expect(t.href, `${t.id} must link to the docs`).toMatch(/^https:\/\/docs\.wpos\.ai\//);
    }
  });

  it('keeps every tip readable in the fifteen seconds it gets', () => {
    /* One 44px strip, truncating, no hover tooltip, fifteen seconds on screen.
       Past ~60 characters it stops being a glance and starts being a paragraph
       the user never finishes. */
    for (const t of TIPS) {
      expect(t.message.length, `${t.id} is too long to read at a glance`).toBeLessThanOrEqual(60);
    }
  });

  it('writes every tip without a dash', () => {
    /* Atif's rule. An em dash was how these bolted a second clause onto a
       sentence already at the strip's limit; a hyphenated compound is the same
       reach for density on a surface read in a glance. */
    for (const t of TIPS) {
      expect(t.message, `${t.id} uses a dash, split or shorten it instead`)
        .not.toMatch(/[-–—]/);
    }
  });

  it('never advertises a feature this build does not ship', () => {
    /* Docs drift guard. Both of these are documented on docs.wpos.ai but are
       NOT in this client: "Expert 1M" was retired (only Balanced/Expert remain
       in MODEL_OPTIONS) and "Auto Plan" has no implementation at all. If
       someone refreshes the tip set from the docs later, this fails rather
       than shipping a tip that points at a control the user can't find. */
    const retired = [/Expert\s*1M/i, /Auto[\s-]?Plan/i];
    for (const t of TIPS) {
      for (const pattern of retired) {
        expect(t.message, `${t.id} names a feature this build does not have`).not.toMatch(pattern);
      }
    }
  });
});
