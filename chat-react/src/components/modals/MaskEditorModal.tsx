import * as React from 'react';
import { X, Undo2, Trash2, Paintbrush } from 'lucide-react';
import { useT } from '../../i18n/react';

interface MaskEditorModalProps {
  imageUrl: string;
  onSubmit: (maskBase64: string) => void;
  onCancel: () => void;
}

/**
 * Canvas-based mask drawing modal for generative_fill / remove_object tools.
 * Draws a red semi-transparent overlay on the source image; on submit,
 * converts the drawn area to a black-and-white mask (white = masked).
 */
export function MaskEditorModal({ imageUrl, onSubmit, onCancel }: MaskEditorModalProps) {
  const { t } = useT();
  const canvasRef = React.useRef<HTMLCanvasElement>(null);
  const [isDrawing, setIsDrawing] = React.useState(false);
  const [brushSize, setBrushSize] = React.useState(20);
  const [history, setHistory] = React.useState<ImageData[]>([]);
  // Surfaces image-load / mask-export failures to the user instead of failing
  // silently (P2): set when crossOrigin/CORS or toDataURL throws. Holds an
  // i18n key, translated at render so a language switch reaches it.
  const [loadError, setLoadError] = React.useState<string | null>(null);

  // Cap undo history so a long mask-drawing session can't grow ImageData
  // snapshots unbounded (P1). We always keep history[0] (the clean base, used
  // by Clear + the submit diff) and at most the last MAX_HISTORY strokes.
  const MAX_HISTORY = 20;

  // ---------------------------------------------------------------------------
  // Initialise canvas with the source image
  // ---------------------------------------------------------------------------
  React.useEffect(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    const img = new Image();
    // crossOrigin='anonymous' lets us read pixels back via toDataURL when the
    // host serves proper CORS headers. If it does NOT, the canvas is tainted
    // and export throws — onerror below surfaces that instead of a silent fail.
    img.crossOrigin = 'anonymous';
    setLoadError(null);
    img.onload = () => {
      canvas.width = img.width;
      canvas.height = img.height;
      ctx.drawImage(img, 0, 0);
      // Save initial (clean) state
      setHistory([ctx.getImageData(0, 0, canvas.width, canvas.height)]);
    };
    // P2: surface load failures (CORS reject, 404, network) to the user so the
    // modal doesn't sit on a blank canvas with no feedback.
    img.onerror = () => {
      setLoadError('modals.maskEditor.loadFailed');
    };
    img.src = imageUrl;
  }, [imageUrl]);

  // ---------------------------------------------------------------------------
  // History helpers
  // ---------------------------------------------------------------------------
  const saveHistory = React.useCallback(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    setHistory((prev) => {
      const next = [...prev, ctx.getImageData(0, 0, canvas.width, canvas.height)];
      // Cap to base (index 0) + last MAX_HISTORY entries, shifting out the
      // oldest non-base snapshots so memory stays bounded (P1).
      if (next.length > MAX_HISTORY + 1) {
        return [next[0], ...next.slice(next.length - MAX_HISTORY)];
      }
      return next;
    });
  }, []);

  // ---------------------------------------------------------------------------
  // Coordinate helpers (account for CSS scaling)
  // ---------------------------------------------------------------------------
  const getPos = React.useCallback(
    (e: React.MouseEvent<HTMLCanvasElement>) => {
      const canvas = canvasRef.current!;
      const rect = canvas.getBoundingClientRect();
      const scaleX = canvas.width / rect.width;
      const scaleY = canvas.height / rect.height;
      return {
        x: (e.clientX - rect.left) * scaleX,
        y: (e.clientY - rect.top) * scaleY,
      };
    },
    [],
  );

  // ---------------------------------------------------------------------------
  // Drawing handlers
  // ---------------------------------------------------------------------------
  const drawDot = React.useCallback(
    (e: React.MouseEvent<HTMLCanvasElement>) => {
      const canvas = canvasRef.current;
      if (!canvas) return;
      const ctx = canvas.getContext('2d');
      if (!ctx) return;

      const { x, y } = getPos(e);
      ctx.globalCompositeOperation = 'source-over';
      ctx.fillStyle = 'rgba(255, 0, 0, 0.5)';
      ctx.beginPath();
      ctx.arc(x, y, brushSize / 2, 0, Math.PI * 2);
      ctx.fill();
    },
    [brushSize, getPos],
  );

  const startDrawing = React.useCallback(
    (e: React.MouseEvent<HTMLCanvasElement>) => {
      // P8: do NOT snapshot here. Snapshotting on every mousedown made one
      // undo wipe the *previous* completed stroke instead of the current one.
      // We snapshot on stroke-end (stopDrawing) so each finished stroke is a
      // single undo unit.
      setIsDrawing(true);
      drawDot(e);
    },
    [drawDot],
  );

  const draw = React.useCallback(
    (e: React.MouseEvent<HTMLCanvasElement>) => {
      if (!isDrawing) return;
      drawDot(e);
    },
    [isDrawing, drawDot],
  );

  const stopDrawing = React.useCallback(() => {
    // P8: commit the just-finished stroke as one history entry. Guard on
    // isDrawing so mouseleave/mouseup without an active stroke doesn't push a
    // duplicate snapshot.
    if (!isDrawing) return;
    setIsDrawing(false);
    saveHistory();
  }, [isDrawing, saveHistory]);

  // ---------------------------------------------------------------------------
  // Undo / Clear
  // ---------------------------------------------------------------------------
  const undo = React.useCallback(() => {
    if (history.length <= 1) return;
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    const newHistory = history.slice(0, -1);
    const lastState = newHistory[newHistory.length - 1];
    ctx.putImageData(lastState, 0, 0);
    setHistory(newHistory);
  }, [history]);

  const clear = React.useCallback(() => {
    if (history.length === 0) return;
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;

    // Restore to initial state (first history entry)
    ctx.putImageData(history[0], 0, 0);
    setHistory([history[0]]);
  }, [history]);

  // ---------------------------------------------------------------------------
  // Submit — convert drawn overlay to a black/white mask
  // ---------------------------------------------------------------------------
  const handleSubmit = React.useCallback(() => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    if (history.length === 0) return;

    const currentData = ctx.getImageData(0, 0, canvas.width, canvas.height);
    const initialData = history[0];

    // Build mask canvas: white where user painted, black everywhere else
    const maskCanvas = document.createElement('canvas');
    maskCanvas.width = canvas.width;
    maskCanvas.height = canvas.height;
    const maskCtx = maskCanvas.getContext('2d')!;
    const maskImageData = maskCtx.createImageData(canvas.width, canvas.height);

    for (let i = 0; i < currentData.data.length; i += 4) {
      const diff =
        Math.abs(currentData.data[i] - initialData.data[i]) +
        Math.abs(currentData.data[i + 1] - initialData.data[i + 1]) +
        Math.abs(currentData.data[i + 2] - initialData.data[i + 2]);

      if (diff > 30) {
        // Masked area → white
        maskImageData.data[i] = 255;
        maskImageData.data[i + 1] = 255;
        maskImageData.data[i + 2] = 255;
      } else {
        // Unmasked area → black
        maskImageData.data[i] = 0;
        maskImageData.data[i + 1] = 0;
        maskImageData.data[i + 2] = 0;
      }
      maskImageData.data[i + 3] = 255; // full opacity
    }

    maskCtx.putImageData(maskImageData, 0, 0);
    // P2: toDataURL throws a SecurityError if the source image tainted the
    // canvas (non-CORS host). Catch it and surface a clear message instead of
    // an unhandled exception that drops the submit with no feedback.
    let base64: string;
    try {
      base64 = maskCanvas.toDataURL('image/png').split(',')[1];
    } catch {
      setLoadError('modals.maskEditor.exportFailed');
      return;
    }
    onSubmit(base64);
  }, [history, onSubmit]);

  // ---------------------------------------------------------------------------
  // Keyboard shortcut: Escape to cancel, Ctrl+Z to undo
  // ---------------------------------------------------------------------------
  React.useEffect(() => {
    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        onCancel();
      } else if ((e.ctrlKey || e.metaKey) && e.key === 'z') {
        e.preventDefault();
        undo();
      }
    };
    window.addEventListener('keydown', handleKeyDown);
    return () => window.removeEventListener('keydown', handleKeyDown);
  }, [onCancel, undo]);

  // ---------------------------------------------------------------------------
  // Render
  // ---------------------------------------------------------------------------
  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-black/80"
      onClick={onCancel}
    >
      <div
        className="bg-[var(--bg-panel)] rounded-xl border border-[var(--border)] max-w-[90vw] max-h-[90vh] flex flex-col overflow-hidden"
        onClick={(e) => e.stopPropagation()}
      >
        {/* ---- Header ---- */}
        <div className="flex items-center justify-between px-4 py-3 border-b border-[var(--border)]">
          <h3 className="text-[15px] font-medium text-[var(--text-primary)]">{t('modals.maskEditor.title')}</h3>
          <button
            onClick={onCancel}
            className="text-[var(--text-muted)] hover:text-[var(--text-primary)] transition-colors"
          >
            <X size={18} />
          </button>
        </div>

        {/* ---- Canvas ---- */}
        <div className="flex-1 overflow-auto p-4 flex items-center justify-center">
          {/* P2: visible failure state for image-load / mask-export errors. */}
          {loadError && (
            <div
              role="alert"
              className="text-[13px] text-[var(--accent-red,var(--accent-red))] text-center max-w-xs"
            >
              {t(loadError)}
            </div>
          )}
          <canvas
            ref={canvasRef}
            className="max-w-full max-h-[60vh] cursor-crosshair rounded border border-[var(--border)]"
            onMouseDown={startDrawing}
            onMouseMove={draw}
            onMouseUp={stopDrawing}
            onMouseLeave={stopDrawing}
          />
        </div>

        {/* ---- Controls ---- */}
        <div className="flex items-center justify-between px-4 py-3 border-t border-[var(--border)] gap-4 flex-wrap">
          <div className="flex items-center gap-4">
            {/* Brush size */}
            <div className="flex items-center gap-2">
              <Paintbrush size={14} className="text-[var(--text-muted)]" />
              <input
                type="range"
                min={5}
                max={50}
                value={brushSize}
                onChange={(e) => setBrushSize(Number(e.target.value))}
                className="w-24 accent-[var(--accent-primary)]"
              />
              <span className="text-[12px] text-[var(--text-muted)] tabular-nums w-6 text-end">
                {brushSize}
              </span>
            </div>

            {/* Undo */}
            <button
              onClick={undo}
              disabled={history.length <= 1}
              className="flex items-center gap-1 px-2 py-1 text-[12px] text-[var(--text-muted)] hover:text-[var(--text-primary)] disabled:opacity-30 transition-colors"
            >
              <Undo2 size={14} />
              {t('modals.maskEditor.undo')}
            </button>

            {/* Clear */}
            <button
              onClick={clear}
              disabled={history.length <= 1}
              className="flex items-center gap-1 px-2 py-1 text-[12px] text-[var(--text-muted)] hover:text-[var(--text-primary)] disabled:opacity-30 transition-colors"
            >
              <Trash2 size={14} />
              {t('modals.maskEditor.clear')}
            </button>
          </div>

          {/* Action buttons */}
          <div className="flex items-center gap-2">
            <button
              onClick={onCancel}
              className="px-4 py-1.5 text-[13px] text-[var(--text-muted)] hover:text-[var(--text-primary)] rounded-md border border-[var(--border)] transition-colors"
            >
              {t('common.cancel')}
            </button>
            <button
              onClick={handleSubmit}
              className="px-4 py-1.5 text-[13px] text-white bg-[var(--accent-primary)] hover:opacity-90 rounded-md transition-opacity"
            >
              {t('modals.maskEditor.apply')}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
