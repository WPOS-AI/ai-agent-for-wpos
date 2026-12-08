/**
 * "Allow all" on a permission prompt must never turn Auto plan on.
 *
 * Allow all writes wpchat_auto_allow_tools=true. readAutoPlan() used to fall
 * back to that key whenever wpchat_auto_plan was unset, so a user who had never
 * touched Settings → Auto plan clicked Allow all and, from the next prompt, had
 * to approve a plan before every task. The legacy key is now migrated once, at
 * app start, and never read again.
 */
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { migrateAutoPlan, readAutoPlan, writeAutoPlan } from './autoPlan';

const LEGACY = 'wpchat_auto_allow_tools';
const KEY = 'wpchat_auto_plan';
const MIGRATED = 'wpchat_auto_plan_migrated';

/* What ChatContext's setAutoAllowTools(true) does to storage. */
const clickAllowAll = (): void => {
  migrateAutoPlan();
  localStorage.setItem(LEGACY, 'true');
};

beforeEach(() => localStorage.clear());
afterEach(() => localStorage.clear());

describe('Allow all never switches Auto plan on', () => {
  it('fresh storage → app start → Allow all → Auto plan is still OFF', () => {
    expect(readAutoPlan()).toBe(false); // ChatContext seeds its state at mount
    clickAllowAll();
    expect(readAutoPlan()).toBe(false);
  });

  it('fresh storage → Allow all before anything read Auto plan → still OFF', () => {
    clickAllowAll();
    expect(readAutoPlan()).toBe(false);
  });

  it('Allow all in an earlier page load, then a reload: still OFF', () => {
    readAutoPlan();
    clickAllowAll();
    // next page load
    expect(readAutoPlan()).toBe(false);
    expect(localStorage.getItem(KEY)).toBe('false');
  });

  it('turning auto-approve off and on again never moves Auto plan', () => {
    writeAutoPlan(true);
    localStorage.setItem(LEGACY, 'false');
    expect(readAutoPlan()).toBe(true);
    clickAllowAll();
    expect(readAutoPlan()).toBe(true);
    writeAutoPlan(false);
    clickAllowAll();
    expect(readAutoPlan()).toBe(false);
  });
});

describe('one-time migration off the legacy key', () => {
  it('a legacy auto-approve ON (old toggle or an earlier Allow all) migrates to Auto plan OFF, written to its own key', () => {
    localStorage.setItem(LEGACY, 'true');
    expect(readAutoPlan()).toBe(false);
    expect(localStorage.getItem(KEY)).toBe('false');
    expect(localStorage.getItem(LEGACY)).toBe('true'); // auto-approve itself is kept
    expect(localStorage.getItem(MIGRATED)).toBe('1');
  });

  it('after the migration the legacy key is never read again', () => {
    localStorage.setItem(LEGACY, 'true');
    readAutoPlan();
    writeAutoPlan(false);
    expect(readAutoPlan()).toBe(false);
    localStorage.removeItem(KEY); // even with its own key gone, the legacy key is ignored
    expect(readAutoPlan()).toBe(false);
  });

  it('runs once: a later legacy write is not migrated', () => {
    migrateAutoPlan();
    expect(localStorage.getItem(KEY)).toBe('false');
    localStorage.setItem(LEGACY, 'true');
    migrateAutoPlan();
    expect(readAutoPlan()).toBe(false);
  });

  it('an explicit Auto plan choice wins over the legacy key', () => {
    writeAutoPlan(false);
    localStorage.setItem(LEGACY, 'true');
    expect(readAutoPlan()).toBe(false);
    expect(localStorage.getItem(MIGRATED)).toBe('1');
  });
});
