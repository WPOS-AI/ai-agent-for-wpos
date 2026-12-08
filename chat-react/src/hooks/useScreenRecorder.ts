/**
 * useScreenRecorder — browser screen + microphone recording hook.
 *
 * Uses getDisplayMedia (screen capture) + getUserMedia (microphone)
 * combined into a single MediaRecorder stream.
 *
 * Output: WebM blob with VP8/VP9 video + Opus audio.
 */
import { useState, useRef, useCallback, useEffect } from 'react';
import fixWebmDuration from 'fix-webm-duration';
import { t as translate } from '../i18n';

export type RecorderState = 'idle' | 'requesting' | 'recording' | 'stopping';

export interface RecordingResult {
  blob: Blob;
  blobUrl: string; // Object URL for playback
  duration: number; // seconds
  mimeType: string;
}

const MAX_DURATION_SEC = 180; // 3 minutes hard cap
const WARNING_SEC = 150; // 2:30 warning
const VIDEO_BITRATE = 1_000_000; // 1 Mbps
const AUDIO_BITRATE = 128_000; // 128 kbps

function getPreferredMimeType(): string {
  const candidates = [
    'video/webm;codecs=vp9,opus',
    'video/webm;codecs=vp8,opus',
    'video/webm;codecs=vp8',
    'video/webm',
  ];
  for (const mime of candidates) {
    if (MediaRecorder.isTypeSupported(mime)) return mime;
  }
  return '';
}

export function useScreenRecorder() {
  const [state, setState] = useState<RecorderState>('idle');
  const [elapsed, setElapsed] = useState(0);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<RecordingResult | null>(null);
  const [hasMic, setHasMic] = useState(false);

  const recorderRef = useRef<MediaRecorder | null>(null);
  const chunksRef = useRef<Blob[]>([]);
  const timerRef = useRef<ReturnType<typeof setInterval> | null>(null);
  const startTimeRef = useRef(0);
  const screenStreamRef = useRef<MediaStream | null>(null);
  const micStreamRef = useRef<MediaStream | null>(null);
  const mimeTypeRef = useRef('');
  const blobUrlRef = useRef<string | null>(null);

  const cleanup = useCallback(() => {
    if (timerRef.current) {
      clearInterval(timerRef.current);
      timerRef.current = null;
    }
    screenStreamRef.current?.getTracks().forEach((t) => t.stop());
    micStreamRef.current?.getTracks().forEach((t) => t.stop());
    screenStreamRef.current = null;
    micStreamRef.current = null;
    recorderRef.current = null;
    chunksRef.current = [];
  }, []);

  useEffect(() => {
    return () => {
      cleanup();
      if (blobUrlRef.current) URL.revokeObjectURL(blobUrlRef.current);
    };
  }, [cleanup]);

  const startRecording = useCallback(async () => {
    setError(null);
    setHasMic(false);

    // Revoke old blob URL if any
    if (blobUrlRef.current) {
      URL.revokeObjectURL(blobUrlRef.current);
      blobUrlRef.current = null;
    }
    setResult(null);
    setElapsed(0);
    setState('requesting');

    try {
      // 1. Request screen capture — preferCurrentTab hints browser to pre-select this tab
      const screenStream = await navigator.mediaDevices.getDisplayMedia({
        video: {
          width: { ideal: 1280, max: 1920 },
          height: { ideal: 720, max: 1080 },
          frameRate: { ideal: 15, max: 30 },
        },
        audio: true,
        preferCurrentTab: true,
      } as DisplayMediaStreamOptions);
      screenStreamRef.current = screenStream;

      // 2. Request microphone (optional — gracefully degrade if denied)
      let micStream: MediaStream | null = null;
      try {
        micStream = await navigator.mediaDevices.getUserMedia({
          audio: {
            echoCancellation: true,
            noiseSuppression: true,
            sampleRate: 48000,
          },
        });
        micStreamRef.current = micStream;
        setHasMic(true);
      } catch {
        console.warn('[ScreenRecorder] Microphone denied — recording without voice.');
        setHasMic(false);
      }

      // 3. Combine all tracks into one stream
      const combinedTracks: MediaStreamTrack[] = [
        ...screenStream.getVideoTracks(),
        ...screenStream.getAudioTracks(), // system/tab audio
      ];
      if (micStream) {
        combinedTracks.push(...micStream.getAudioTracks());
      }
      const combinedStream = new MediaStream(combinedTracks);

      // 4. Create MediaRecorder
      mimeTypeRef.current = getPreferredMimeType();
      const recorder = new MediaRecorder(combinedStream, {
        mimeType: mimeTypeRef.current || undefined,
        videoBitsPerSecond: VIDEO_BITRATE,
        audioBitsPerSecond: AUDIO_BITRATE,
      });
      recorderRef.current = recorder;
      chunksRef.current = [];

      recorder.ondataavailable = (e) => {
        if (e.data.size > 0) chunksRef.current.push(e.data);
      };

      recorder.onstop = () => {
        // H9: if no data chunks were captured (e.g. the recorder stopped before
        // the first `ondataavailable` fired, or the track produced nothing), a
        // Blob([]) is a silent 0-byte WebM that looks like a valid recording but
        // can't be played or uploaded. Surface an error instead of returning an
        // empty blob.
        if (chunksRef.current.length === 0) {
          setError(translate('errors.recorder.noData'));
          setResult(null);
          setState('idle');
          cleanup();
          return;
        }

        const mime = mimeTypeRef.current || 'video/webm';
        const raw = new Blob(chunksRef.current, { type: mime });
        const durationMs = Date.now() - startTimeRef.current;
        const duration = Math.round(durationMs / 1000);
        cleanup();

        // MediaRecorder writes WebM with no duration header, so players report
        // Infinity and can't seek. Patch it in; keep the raw blob if that fails.
        const finish = (blob: Blob) => {
          const blobUrl = URL.createObjectURL(blob);
          blobUrlRef.current = blobUrl;
          setResult({ blob, blobUrl, duration, mimeType: mime });
          setState('idle');
        };
        if (mime.includes('webm')) {
          fixWebmDuration(raw, durationMs, { logger: false })
            .then((fixed) => finish(fixed.type ? fixed : new Blob([fixed], { type: mime })))
            .catch(() => finish(raw));
        } else {
          finish(raw);
        }
      };

      recorder.onerror = () => {
        setError(translate('errors.recorder.failed'));
        setState('idle');
        cleanup();
      };

      // 5. If user stops sharing via browser's native "Stop sharing" button
      screenStream.getVideoTracks()[0]?.addEventListener('ended', () => {
        if (recorderRef.current?.state === 'recording') {
          recorderRef.current.stop();
        }
      });

      // 6. Start
      recorder.start(1000);
      startTimeRef.current = Date.now();
      setState('recording');

      // 7. Elapsed timer
      timerRef.current = setInterval(() => {
        const sec = Math.round((Date.now() - startTimeRef.current) / 1000);
        setElapsed(sec);
        if (sec >= MAX_DURATION_SEC) {
          if (recorderRef.current?.state === 'recording') {
            recorderRef.current.stop();
          }
        }
      }, 200);
    } catch (err: unknown) {
      // Cancelling the share picker is the user's choice, not an error.
      const cancelled = err instanceof DOMException && err.name === 'NotAllowedError';
      setError(cancelled ? null : translate('errors.recorder.startFailed'));
      setState('idle');
      cleanup();
    }
  }, [cleanup]);

  const stopRecording = useCallback(() => {
    if (recorderRef.current?.state === 'recording') {
      setState('stopping');
      recorderRef.current.stop();
    }
  }, []);

  const discardRecording = useCallback(() => {
    if (blobUrlRef.current) {
      URL.revokeObjectURL(blobUrlRef.current);
      blobUrlRef.current = null;
    }
    setResult(null);
    setError(null);
    setElapsed(0);
    setHasMic(false);
  }, []);

  const formatDuration = useCallback((seconds: number): string => {
    const m = Math.floor(seconds / 60);
    const s = seconds % 60;
    return `${m}:${s.toString().padStart(2, '0')}`;
  }, []);

  return {
    state,
    elapsed,
    error,
    result,
    hasMic,
    isNearLimit: elapsed >= WARNING_SEC,
    maxDuration: MAX_DURATION_SEC,
    startRecording,
    stopRecording,
    discardRecording,
    formatDuration,
  };
}
