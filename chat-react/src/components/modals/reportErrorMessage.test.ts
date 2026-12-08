import { describe, it, expect } from 'vitest';
import { ApiError, TimeoutError } from '../../services/api';
import { reportErrorMessage } from './reportErrorMessage';

describe('reportErrorMessage', () => {
  it('never shows the raw backend auth text', () => {
    const msg = reportErrorMessage(new ApiError('User not authenticated', 401));
    expect(msg).not.toMatch(/User not authenticated/);
    expect(msg).toMatch(/Refresh the page/);
  });

  it('treats an auth message with no status as an auth failure', () => {
    expect(reportErrorMessage(new ApiError('User not authenticated', 0))).toMatch(/WPOS connection/);
    expect(reportErrorMessage(new ApiError('Forbidden', 403))).toMatch(/WPOS connection/);
  });

  it('words upload size, rate limit, server and timeout failures', () => {
    expect(reportErrorMessage(new ApiError('x', 413))).toMatch(/too large/);
    expect(reportErrorMessage(new ApiError('x', 429))).toMatch(/Wait a few seconds/);
    expect(reportErrorMessage(new ApiError('x', 502))).toMatch(/on our side/);
    expect(reportErrorMessage(new TimeoutError('Upload timed out'))).toMatch(/too long to upload/);
  });

  it('words a network drop', () => {
    expect(reportErrorMessage(new TypeError('Failed to fetch'))).toMatch(/internet connection/);
  });

  it('falls back to a plain retry prompt', () => {
    expect(reportErrorMessage(new Error('weird'))).toBe("Couldn't send your report. Please try again.");
    expect(reportErrorMessage('nope')).toBe("Couldn't send your report. Please try again.");
  });

  it('uses no dashes to join clauses', () => {
    for (const s of [401, 413, 429, 500]) {
      expect(reportErrorMessage(new ApiError('x', s))).not.toMatch(/[—–]/);
    }
  });
});
