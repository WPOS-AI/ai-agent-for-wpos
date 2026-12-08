import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import '@testing-library/jest-dom/vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';

const api = vi.hoisted(() => ({
  upload: vi.fn(),
  refreshConnectionToken: vi.fn(),
}));

vi.mock('../../services/api', () => {
  class ApiError extends Error {
    constructor(message: string, public status: number) {
      super(message);
      this.name = 'ApiError';
    }
  }
  class TimeoutError extends Error {
    constructor(message = 'Request timed out') {
      super(message);
      this.name = 'TimeoutError';
    }
  }
  return { ApiError, TimeoutError, fileApi: { upload: api.upload }, refreshConnectionToken: api.refreshConnectionToken, ticketsApi: { attachmentBlob: vi.fn() } };
});

const recorder = vi.hoisted(() => ({
  state: 'idle', result: null as any, discardRecording: vi.fn(),
  isNearLimit: false, hasMic: false, formatDuration: () => '0:00', elapsed: 0, maxDuration: 60,
  stopRecording: vi.fn(),
}));
vi.mock('../../context/BugRecorderContext', () => ({ useBugRecorder: () => recorder }));
vi.mock('../../context/ChatContext', () => ({ useChat: () => ({ connectionStatus: 'connected' }) }));
const layout = vi.hoisted(() => ({ setActiveRightPanel: vi.fn() }));
vi.mock('../../context/LayoutContext', () => ({ useLayout: () => layout }));

import { ReportBugModal } from './ReportBugModal';
import { installConsoleCapture } from '../../services/consoleCapture';
import { setAnalyticsEnabled } from '../../utils/analytics';

beforeEach(() => {
  api.upload.mockReset();
  api.refreshConnectionToken.mockReset();
  layout.setActiveRightPanel.mockReset();
  recorder.discardRecording.mockReset();
  recorder.result = null;
  window.wposConfig = { apiUrl: 'https://api.test', siteId: 'site', token: 'rejected' } as typeof window.wposConfig;
  vi.stubGlobal('fetch', vi.fn());
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  window.wposConfig = undefined;
});

function submit() {
  render(<ReportBugModal inline onClose={vi.fn()} />);
  fireEvent.change(screen.getByPlaceholderText("e.g., Save button doesn't save my changes"), { target: { value: 'Broken save' } });
  fireEvent.click(screen.getByRole('button', { name: 'Send Report' }));
}

describe('ReportBugModal submission recovery', () => {
  it('uses an uncached token mint after the ticket endpoint rejects the cached token', async () => {
    const fetchMock = vi.mocked(fetch);
    fetchMock
      .mockResolvedValueOnce({ ok: false, status: 401 } as Response)
      .mockResolvedValueOnce({ ok: true, status: 201, json: () => Promise.resolve({ ticket: { id: 12 } }) } as Response);
    api.refreshConnectionToken.mockImplementation(async (force?: boolean) => {
      if (force) (window.wposConfig as any).token = 'fresh';
      return 'fresh';
    });

    submit();

    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
    expect(api.refreshConnectionToken).toHaveBeenCalledWith(true);
    expect((fetchMock.mock.calls[1][1] as RequestInit).headers).toMatchObject({ Authorization: 'Bearer fresh' });
  });

  it('keeps an upload timeout identifiable through the modal error path', async () => {
    recorder.result = { blob: new Blob(['video']), mimeType: 'video/webm', blobUrl: 'blob:test' };
    api.upload.mockResolvedValue({ success: false, files: [], duplicates: [], failures: [
      { name: 'recording.webm', message: 'Upload timed out', kind: 'timeout' },
    ] });

    submit();

    expect(await screen.findByText(/recording took too long to upload/i)).toBeInTheDocument();
  });
});

describe('ReportBugModal QA findings (RB-03/07/09/10/11)', () => {
  it('sends one ticket on a double-click and includes console logs', async () => {
    const fetchMock = vi.mocked(fetch);
    let resolve!: (r: Response) => void;
    fetchMock.mockReturnValue(new Promise<Response>((r) => { resolve = r; }));
    installConsoleCapture();
    console.error('QA-CONSOLE-TEST-123');

    render(<ReportBugModal inline onClose={vi.fn()} />);
    fireEvent.change(screen.getByPlaceholderText("e.g., Save button doesn't save my changes"), { target: { value: 'Broken save' } });
    const send = screen.getByRole('button', { name: 'Send Report' });
    fireEvent.click(send);
    fireEvent.click(send);
    resolve({ ok: true, status: 201, json: () => Promise.resolve({ ticket: { id: 1 } }) } as Response);

    await waitFor(() => expect(layout.setActiveRightPanel).toHaveBeenCalledWith('support'));
    expect(fetchMock).toHaveBeenCalledTimes(1);
    const body = JSON.parse((fetchMock.mock.calls[0][1] as RequestInit).body as string);
    expect(body.diagnostics.consoleLogs.some((l: { message: string }) => l.message.includes('QA-CONSOLE-TEST-123'))).toBe(true);
  });

  it('sends no replay URL (the plugin does not record the screen) and still marks the bug in PostHog', async () => {
    const fetchMock = vi.mocked(fetch);
    const ok = { ok: true, status: 201, json: () => Promise.resolve({ ticket: { id: 3 } }) } as Response;
    fetchMock.mockResolvedValue(ok);
    const capture = vi.fn();
    (window as any).posthog = { __loaded: true, capture };
    // PostHog only hears about the bug once the admin opted in to analytics.
    setAnalyticsEnabled(true);

    submit();
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    const body = JSON.parse((fetchMock.mock.calls[0][1] as RequestInit).body as string);
    expect(body.diagnostics).not.toHaveProperty('replayUrl');
    await waitFor(() => expect(capture).toHaveBeenCalledWith('bug_reported', { ticket_id: '3', type: 'bug' }));
    delete (window as any).posthog;
    setAnalyticsEnabled(false);
  });

  it('caps the title at 150 characters', () => {
    render(<ReportBugModal inline onClose={vi.fn()} />);
    const input = screen.getByPlaceholderText("e.g., Save button doesn't save my changes") as HTMLInputElement;
    fireEvent.change(input, { target: { value: 'x'.repeat(540) } });
    expect(input.value).toHaveLength(150);
    expect(screen.getByText('150/150')).toBeInTheDocument();
  });

  it('lets a picked severity be cleared and exposes it as pressed', () => {
    render(<ReportBugModal inline onClose={vi.fn()} />);
    const minor = screen.getByRole('button', { name: 'Minor annoyance' });
    fireEvent.click(minor);
    expect(minor).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(minor);
    expect(minor).toHaveAttribute('aria-pressed', 'false');
  });

  it('keeps the typed draft when the tab is closed and reopened', () => {
    const first = render(<ReportBugModal inline onClose={vi.fn()} />);
    fireEvent.change(screen.getByPlaceholderText("e.g., Save button doesn't save my changes"), { target: { value: 'Draft title' } });
    first.unmount();
    render(<ReportBugModal inline onClose={vi.fn()} />);
    expect(screen.getByDisplayValue('Draft title')).toBeInTheDocument();
  });
});

describe('ReportBugModal attachments (RB-08)', () => {
  const fileInput = () => screen.getByTestId('ticket-file-input') as HTMLInputElement;
  const pick = (files: File[]) => fireEvent.change(fileInput(), { target: { files } });
  const png = (name: string, bytes = 'png-bytes') => new File([bytes], name, { type: 'image/png' });

  it('offers Attach file next to Record Screen', () => {
    render(<ReportBugModal inline onClose={vi.fn()} />);
    expect(screen.getByRole('button', { name: 'Attach file' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Record Screen/ })).toBeInTheDocument();
  });

  it('sends picked files as base64 attachments and clears them after', async () => {
    const fetchMock = vi.mocked(fetch);
    fetchMock.mockResolvedValueOnce({ ok: true, status: 201, json: () => Promise.resolve({ ticket: { id: 7 } }) } as Response);
    render(<ReportBugModal inline onClose={vi.fn()} />);
    pick([png('shot.png', 'hello'), new File(['line'], 'debug.log', { type: '' })]);
    expect(screen.getByText('shot.png')).toBeInTheDocument();
    expect(screen.getByText('debug.log')).toBeInTheDocument();

    fireEvent.change(screen.getByPlaceholderText("e.g., Save button doesn't save my changes"), { target: { value: 'With files' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send Report' }));

    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    const body = JSON.parse((fetchMock.mock.calls[0][1] as RequestInit).body as string);
    expect(body.attachments).toEqual([
      { name: 'shot.png', contentType: 'image/png', dataBase64: btoa('hello') },
      { name: 'debug.log', contentType: 'text/plain', dataBase64: btoa('line') },
    ]);
    await waitFor(() => expect(screen.queryByText('shot.png')).toBeNull());
  });

  it('pasting a screenshot into the description attaches it', () => {
    render(<ReportBugModal inline onClose={vi.fn()} />);
    const img = png('image.png');
    fireEvent.paste(screen.getByLabelText('Tell us more'), {
      clipboardData: { items: [{ kind: 'file', type: 'image/png', getAsFile: () => img }], getData: () => '' },
    });
    expect(screen.getByText(/^pasted-screenshot-.*\.png$/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /^Remove pasted-screenshot/ }));
    expect(screen.queryByText(/^pasted-screenshot-/)).toBeNull();
  });

  it('enforces type, size and count limits with a clear message', () => {
    render(<ReportBugModal inline onClose={vi.fn()} />);
    pick([new File(['x'], 'evil.exe', { type: 'application/x-msdownload' })]);
    expect(screen.getByRole('alert')).toHaveTextContent("evil.exe can't be attached");
    expect(screen.queryByText('evil.exe')).toBeNull();

    const big = png('big.png');
    Object.defineProperty(big, 'size', { value: 11 * 1024 * 1024 });
    pick([big]);
    expect(screen.getByRole('alert')).toHaveTextContent('big.png is larger than 10 MB');

    pick(Array.from({ length: 6 }, (_, i) => png(`f${i}.png`)));
    expect(screen.getByRole('alert')).toHaveTextContent('at most 5 attachments');
    expect(screen.getAllByRole('button', { name: /^Remove f\d\.png$/ })).toHaveLength(5);

    // leave the module-level draft empty for whoever renders next
    for (let i = 0; i < 5; i++) fireEvent.click(screen.getAllByRole('button', { name: /^Remove f\d\.png$/ })[0]);
    expect(screen.queryByRole('button', { name: /^Remove / })).toBeNull();
  });
});
