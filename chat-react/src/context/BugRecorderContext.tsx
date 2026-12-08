import * as React from 'react';
import { useScreenRecorder } from '../hooks/useScreenRecorder';

/**
 * Hoists the screen-recorder lifecycle ABOVE the Report-a-bug tab so it
 * survives tab switches. Previously the recorder lived inside ReportBugModal,
 * which unmounts the moment you open another tab — killing the in-flight
 * recording AND discarding the finished result (the preview vanished).
 *
 * Living here, the capture keeps running while the user navigates the UI to
 * reproduce the bug, and the result blob persists — so the recorded clip is
 * still there in the Report-a-bug preview when they return. The Stop control
 * stays reachable via the global <RecordingOverlay/>.
 */
type Recorder = ReturnType<typeof useScreenRecorder>;

const BugRecorderContext = React.createContext<Recorder | null>(null);

export function BugRecorderProvider({ children }: { children: React.ReactNode }) {
  const recorder = useScreenRecorder();
  return <BugRecorderContext.Provider value={recorder}>{children}</BugRecorderContext.Provider>;
}

export function useBugRecorder(): Recorder {
  const ctx = React.useContext(BugRecorderContext);
  if (!ctx) throw new Error('useBugRecorder must be used within a BugRecorderProvider');
  return ctx;
}
