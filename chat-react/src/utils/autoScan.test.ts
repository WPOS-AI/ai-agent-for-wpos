import { describe, expect, it } from 'vitest';
import { AUTO_SCAN_PROMPT_SIGNATURE, isAutoScanPrompt } from './autoScan';

describe('isAutoScanPrompt', () => {
  it('matches the exact synthetic prompt', () => {
    expect(isAutoScanPrompt(AUTO_SCAN_PROMPT_SIGNATURE)).toBe(true);
  });

  it('matches when the signature is only a prefix of a longer prompt', () => {
    expect(isAutoScanPrompt(`${AUTO_SCAN_PROMPT_SIGNATURE} — speed matters more than completeness here.`)).toBe(true);
  });

  it('matches when a composer skill token is prepended ahead of it', () => {
    // sendMessage prefixes `@skill-id …` from the tray before the real prompt
    // reaches outboundContent — the matcher must survive that (PR #353
    // review, non-blocking item 5).
    expect(isAutoScanPrompt(`@some-skill ${AUTO_SCAN_PROMPT_SIGNATURE}`)).toBe(true);
  });

  it('does not match an ordinary user message', () => {
    expect(isAutoScanPrompt('What plugins do I have installed?')).toBe(false);
  });

  it('does not match a real message that merely mentions status/scan/audit', () => {
    expect(isAutoScanPrompt('Fix order status emails')).toBe(false);
    expect(isAutoScanPrompt('Scan for broken links')).toBe(false);
  });

  it('is safe against non-string content', () => {
    expect(isAutoScanPrompt(undefined as unknown as string)).toBe(false);
    expect(isAutoScanPrompt(null as unknown as string)).toBe(false);
  });
});
