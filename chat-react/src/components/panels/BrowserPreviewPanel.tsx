import * as React from 'react';
import { Loader2, X } from 'lucide-react';
import { useChat } from '../../context/ChatContext';

interface BrowserPreviewPanelProps {
  expanded?: boolean;
  onExpand?: () => void;
  onCollapse?: () => void;
}

export function BrowserPreviewPanel({ expanded = false, onExpand, onCollapse }: BrowserPreviewPanelProps) {
  const { browserPreview, sendPreviewAction } = useChat();
  const canvasRef = React.useRef<HTMLCanvasElement>(null);
  const wsRef = React.useRef<WebSocket | null>(null);
  const disconnectTimerRef = React.useRef<ReturnType<typeof setTimeout> | null>(null);
  const prevObjectUrlRef = React.useRef<string | null>(null);
  const cachedImgRef = React.useRef<HTMLImageElement | null>(null);
  // The connection token is mutable across reconnects so we can swap in a fresh
  // one minted via the WP REST /token route after the server rejects an expired JWT.
  const tokenRef = React.useRef<string>('');
  // Number of consecutive handshake failures (close fired without a prior open).
  // Reset on a successful open. Used to (a) trigger a token refresh on retry and
  // (b) stop the reconnect loop once it's clear the token will never be accepted.
  const handshakeFailuresRef = React.useRef<number>(0);
  const sessionExpiredRef = React.useRef<boolean>(false);
  const [isConnected, setIsConnected] = React.useState(false);
  const [isScreencasting, setIsScreencasting] = React.useState(false);
  const [statusMessage, setStatusMessage] = React.useState('Connecting...');
  const [currentUrl, setCurrentUrl] = React.useState(browserPreview?.url || '');
  const [reconnectKey, setReconnectKey] = React.useState(0);
  const [isHovered, setIsHovered] = React.useState(false);

  // Max consecutive handshake failures before we stop retrying and ask the user
  // to refresh. 5 × ~3s ≈ 15s of trying before giving up.
  const MAX_HANDSHAKE_FAILURES = 5;

  React.useEffect(() => {
    if (browserPreview?.url) setCurrentUrl(browserPreview.url);
  }, [browserPreview?.url]);

  // Render a raw binary image blob onto the canvas (reuses Image to reduce GC)
  const renderBlobFrame = React.useCallback((blob: Blob) => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    if (prevObjectUrlRef.current) {
      URL.revokeObjectURL(prevObjectUrlRef.current);
    }
    const imageUrl = URL.createObjectURL(blob);
    prevObjectUrlRef.current = imageUrl;
    if (!cachedImgRef.current) {
      cachedImgRef.current = new window.Image();
    }
    const img = cachedImgRef.current;
    img.onload = () => {
      if (canvas.width !== img.width || canvas.height !== img.height) {
        canvas.width = img.width;
        canvas.height = img.height;
      }
      ctx.drawImage(img, 0, 0);
    };
    img.src = imageUrl;
  }, []);

  // Render a base64 JPEG frame onto the canvas
  const renderBase64Frame = React.useCallback((base64Data: string) => {
    const canvas = canvasRef.current;
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (!ctx) return;
    const img = new window.Image();
    img.onload = () => {
      if (canvas.width !== img.width || canvas.height !== img.height) {
        canvas.width = img.width;
        canvas.height = img.height;
      }
      ctx.drawImage(img, 0, 0);
    };
    img.src = `data:image/jpeg;base64,${base64Data}`;
  }, []);

  // Parse JSON messages
  const handleJsonMessage = React.useCallback((text: string) => {
    try {
      const msg = JSON.parse(text);
      if (msg.type === 'status') {
        setIsConnected(msg.connected ?? false);
        setIsScreencasting(msg.screencasting ?? false);
        if (msg.message) setStatusMessage(msg.message);
        else if (msg.error) setStatusMessage(`Error: ${msg.error}`);
        else if (msg.connected && msg.screencasting) setStatusMessage('Streaming');
        else if (msg.connected) setStatusMessage('Connected');
        else setStatusMessage('Disconnected');
      } else if (msg.type === 'frame' && msg.data) {
        renderBase64Frame(msg.data);
        setIsScreencasting(true);
        setIsConnected(true);
        setStatusMessage('Streaming');
      }
    } catch { /* ignore */ }
  }, [renderBase64Frame]);

  // WebSocket connection
  React.useEffect(() => {
    const config = window.wposConfig ?? window.wpchatNext;
    if (!config?.wsUrl || !config?.siteId) return;
    if (sessionExpiredRef.current) return;

    let cancelled = false;
    let opened = false;

    // PHP renders the page with a freshly-minted JWT, but it has a fixed TTL
    // (24h). Tabs left open past TTL replay the dead token forever. To
    // recover, we hit the plugin's REST /token route — it's already cached
    // for 14 minutes server-side and re-fetches from backend on miss.
    const fetchFreshToken = async (): Promise<string | null> => {
      if (!config.restUrl) return null;
      try {
        const res = await fetch(`${config.restUrl}/token`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': config.nonce,
          },
          body: '{}',
          credentials: 'same-origin',
        });
        if (!res.ok) return null;
        const data = await res.json();
        return typeof data?.token === 'string' && data.token ? data.token : null;
      } catch {
        return null;
      }
    };

    const connect = async () => {
      // On a retry after a failed handshake, swap in a fresh token first.
      // Initial mount uses the token PHP injected (no extra round-trip on
      // the happy path).
      if (handshakeFailuresRef.current > 0) {
        const fresh = await fetchFreshToken();
        if (cancelled) return;
        if (fresh) tokenRef.current = fresh;
      } else if (!tokenRef.current) {
        tokenRef.current = config.token || '';
      }

      const wsUrl = config.wsUrl.replace(/\/ws\/?$/, '');
      const streamUrl = `${wsUrl}/ws/browser-stream/${config.siteId}?token=${encodeURIComponent(tokenRef.current)}`;
      const ws = new WebSocket(streamUrl);
      wsRef.current = ws;

      ws.onopen = () => {
        opened = true;
        handshakeFailuresRef.current = 0;
        setStatusMessage('Connected, waiting for browser...');
      };

      ws.onmessage = async (event) => {
        try {
          if (disconnectTimerRef.current) {
            clearTimeout(disconnectTimerRef.current);
            disconnectTimerRef.current = null;
          }
          if (event.data instanceof Blob) {
            const arrayBuffer = await event.data.arrayBuffer();
            const bytes = new Uint8Array(arrayBuffer);
            const isJPEG = bytes[0] === 0xFF && bytes[1] === 0xD8;
            const isPNG = bytes[0] === 0x89 && bytes[1] === 0x50 && bytes[2] === 0x4E && bytes[3] === 0x47;
            if (isJPEG || isPNG) {
              renderBlobFrame(event.data);
              setIsScreencasting(true);
              setIsConnected(true);
              setStatusMessage('Streaming');
              return;
            }
            const text = new TextDecoder().decode(bytes);
            handleJsonMessage(text);
            return;
          }
          if (typeof event.data === 'string') handleJsonMessage(event.data);
        } catch { /* ignore */ }
      };

      ws.onclose = () => {
        if (cancelled) return;
        // onopen never firing means the server rejected the upgrade (auth, in
        // practice). A normal mid-stream disconnect would have fired onopen
        // first and we keep retrying those without bumping the counter.
        if (!opened) {
          handshakeFailuresRef.current += 1;
          if (handshakeFailuresRef.current >= MAX_HANDSHAKE_FAILURES) {
            sessionExpiredRef.current = true;
            setIsConnected(false);
            setIsScreencasting(false);
            setStatusMessage('Session expired — please refresh the page.');
            return;
          }
        }
        disconnectTimerRef.current = setTimeout(() => {
          disconnectTimerRef.current = null;
          if (cancelled) return;
          setIsConnected(false);
          setIsScreencasting(false);
          setStatusMessage('Connecting...');
          setReconnectKey((k) => k + 1);
        }, 3000);
      };
      ws.onerror = () => { setIsConnected(false); setStatusMessage('Connection error'); };
    };

    connect();

    return () => {
      cancelled = true;
      wsRef.current?.close();
      wsRef.current = null;
      if (prevObjectUrlRef.current) {
        URL.revokeObjectURL(prevObjectUrlRef.current);
        prevObjectUrlRef.current = null;
      }
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [reconnectKey]);

  const handleReconnect = () => {
    handshakeFailuresRef.current = 0;
    sessionExpiredRef.current = false;
    setReconnectKey((k) => k + 1);
  };
  const handleReload = () => sendPreviewAction('preview_reload');

  // Scale mouse position to canvas coordinates
  const getScaledPosition = React.useCallback((e: React.MouseEvent<HTMLCanvasElement>) => {
    const canvas = canvasRef.current;
    if (!canvas) return null;
    const rect = canvas.getBoundingClientRect();
    return {
      x: Math.round((e.clientX - rect.left) * (canvas.width / rect.width)),
      y: Math.round((e.clientY - rect.top) * (canvas.height / rect.height)),
    };
  }, []);

  const sendMouseInput = React.useCallback((
    eventType: string,
    e: React.MouseEvent<HTMLCanvasElement>,
    extra?: { deltaX?: number; deltaY?: number; button?: string; clickCount?: number },
  ) => {
    const ws = wsRef.current;
    if (!ws || ws.readyState !== WebSocket.OPEN) return;
    const pos = getScaledPosition(e);
    if (!pos) return;
    ws.send(JSON.stringify({
      type: 'input_mouse', eventType, x: pos.x, y: pos.y,
      button: extra?.button || 'left', clickCount: extra?.clickCount || 1,
      deltaX: extra?.deltaX || 0, deltaY: extra?.deltaY || 0,
    }));
  }, [getScaledPosition]);

  const handleMouseDown = React.useCallback((e: React.MouseEvent<HTMLCanvasElement>) => {
    e.preventDefault();
    sendMouseInput('mousePressed', e, { button: e.button === 0 ? 'left' : e.button === 1 ? 'middle' : 'right', clickCount: 1 });
  }, [sendMouseInput]);

  const handleMouseUp = React.useCallback((e: React.MouseEvent<HTMLCanvasElement>) => {
    e.preventDefault();
    sendMouseInput('mouseReleased', e, { button: e.button === 0 ? 'left' : e.button === 1 ? 'middle' : 'right' });
  }, [sendMouseInput]);

  const handleMouseMove = React.useCallback((e: React.MouseEvent<HTMLCanvasElement>) => {
    sendMouseInput('mouseMoved', e);
  }, [sendMouseInput]);

  const handleWheel = React.useCallback((e: React.WheelEvent<HTMLCanvasElement>) => {
    e.preventDefault();
    sendMouseInput('mouseWheel', e, { deltaX: e.deltaX, deltaY: e.deltaY });
  }, [sendMouseInput]);

  const handleContextMenu = React.useCallback((e: React.MouseEvent<HTMLCanvasElement>) => {
    e.preventDefault();
    sendMouseInput('mousePressed', e, { button: 'right', clickCount: 1 });
    sendMouseInput('mouseReleased', e, { button: 'right' });
  }, [sendMouseInput]);

  const handleKeyDown = React.useCallback((e: React.KeyboardEvent<HTMLCanvasElement>) => {
    e.preventDefault();
    const ws = wsRef.current;
    if (!ws || ws.readyState !== WebSocket.OPEN) return;
    let modifiers = 0;
    if (e.altKey) modifiers |= 1;
    if (e.ctrlKey) modifiers |= 2;
    if (e.metaKey) modifiers |= 4;
    if (e.shiftKey) modifiers |= 8;
    ws.send(JSON.stringify({ type: 'input_keyboard', eventType: 'keyDown', key: e.key, code: e.code, modifiers, text: e.key.length === 1 ? e.key : '' }));
  }, []);

  const handleKeyUp = React.useCallback((e: React.KeyboardEvent<HTMLCanvasElement>) => {
    e.preventDefault();
    const ws = wsRef.current;
    if (!ws || ws.readyState !== WebSocket.OPEN) return;
    ws.send(JSON.stringify({ type: 'input_keyboard', eventType: 'keyUp', key: e.key, code: e.code, modifiers: 0 }));
  }, []);

  // Truncate URL for display
  const displayUrl = React.useMemo(() => {
    try {
      const u = new URL(currentUrl);
      const path = u.pathname === '/' ? '' : u.pathname;
      const full = u.hostname + (path.length > 30 ? path.slice(0, 30) + '...' : path);
      return full;
    } catch {
      return currentUrl.replace(/^https?:\/\//, '').slice(0, 40);
    }
  }, [currentUrl]);

  if (!browserPreview) return null;

  const isInactive = !!browserPreview.inactive;
  const hasFrames = isConnected || isScreencasting;

  // Preview content — hidden per UX decision
  const previewContent: React.ReactNode = null;
  /* const previewContent = isInactive ? (
    <div className="flex flex-col items-center justify-center w-full h-full" style={{ background: 'var(--bg-elevated)' }}>
      <p className="text-[10px] text-[#666]">Inactive</p>
    </div>
  ) : hasFrames ? (
    <canvas
      ref={canvasRef}
      data-browser-frame=""
      tabIndex={0}
      onMouseDown={handleMouseDown}
      onMouseUp={handleMouseUp}
      onMouseMove={handleMouseMove}
      onWheel={handleWheel}
      onContextMenu={handleContextMenu}
      onKeyDown={handleKeyDown}
      onKeyUp={handleKeyUp}
      className="block w-full h-full cursor-pointer outline-none"
    />
  ) : (
    <div className="flex flex-col items-center justify-center w-full h-full" style={{ background: 'var(--bg-elevated)' }}>
      <Loader2 size={expanded ? 16 : 12} className="animate-spin text-[#555] mb-2" />
      <p className="text-[11px] text-[#666]">Connecting</p>
    </div>
  ); */

  // Loading overlay — hidden per UX decision
  const loadingOverlay: React.ReactNode = null;
  /* const loadingOverlay = isConnected && !isScreencasting && !isInactive && (
    <div className="absolute inset-0 flex items-center justify-center bg-[var(--bg-base)]/80">
      <div className="flex items-center gap-2">
        <Loader2 size={14} className="animate-spin text-[#666]" />
        <span className="text-[11px] text-[#666]">Connecting</span>
      </div>
    </div>
  ); */

  /* ── Expanded state — hidden per UX decision ── */
  if (expanded) return null;
  /* if (expanded) {
    return (
      <div className="flex flex-col w-full h-full">
        <div
          className="flex items-center justify-between shrink-0"
          style={{ height: 70, paddingInlineStart: 25, paddingInlineEnd: 25, borderBottom: '1px solid var(--border)' }}
        >
          <div style={{ width: 20, height: 20 }} />
          <span
            className="truncate"
            style={{
              fontFamily: '"Reddit Sans", var(--font-content)',
              fontSize: 16, fontWeight: 400, color: '#808080',
              lineHeight: '22px', textAlign: 'center',
            }}
          >
            {displayUrl}
          </span>
          <div
            role="button" tabIndex={0}
            onClick={(e) => { e.stopPropagation(); onCollapse?.(); }}
            onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onCollapse?.(); } }}
            className="cursor-pointer transition-colors"
            style={{ color: 'var(--text-muted)' }}
            onMouseEnter={(e) => (e.currentTarget.style.color = 'var(--text-primary)')}
            onMouseLeave={(e) => (e.currentTarget.style.color = 'var(--text-muted)')}
            aria-label="Close browser panel"
          >
            <X size={20} />
          </div>
        </div>
        <div className="relative flex-1 min-h-0 flex items-center" style={{ padding: '0 20px' }}>
          <div className="relative w-full overflow-hidden" style={{ borderRadius: 4, background: 'var(--bg-elevated)', height: 478 }}>
            {previewContent}
          </div>
          {loadingOverlay}
        </div>
      </div>
    );
  } */

  /* ── Collapsed state — hidden per UX decision ── */
  return null;
  /* return (
    <div
      onMouseEnter={() => setIsHovered(true)}
      onMouseLeave={() => setIsHovered(false)}
      onClick={onExpand}
      style={{
        width: 172, borderRadius: 12, background: 'var(--bg-elevated)',
        overflow: 'hidden', cursor: 'pointer',
        paddingInlineStart: 2, paddingInlineEnd: 2, paddingBottom: 2,
        paddingTop: isHovered ? 0 : 2,
        transition: 'padding-top 0.2s ease',
      }}
    >
      <div style={{
        height: isHovered ? 31 : 0, overflow: 'hidden',
        transition: 'height 0.2s ease',
        display: 'flex', alignItems: 'center', justifyContent: 'center',
      }}>
        <div style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
          <span style={{
            fontFamily: 'Inter, var(--font-content)',
            fontSize: 12, fontWeight: 500, color: 'var(--text-body)',
            lineHeight: 'normal', whiteSpace: 'nowrap',
          }}>
            Expand Browser
          </span>
          <svg width="11" height="11" viewBox="0 0 11 11" fill="none" style={{ flexShrink: 0 }}>
            <path d="M6.41667 4.58333L9.625 1.375M9.625 1.375H6.875M9.625 1.375V4.125M4.58333 6.41667L1.375 9.625M1.375 9.625H4.125M1.375 9.625L1.375 6.875"
              stroke="var(--text-body)" strokeWidth="1.1" strokeLinecap="round" strokeLinejoin="round" />
          </svg>
        </div>
      </div>
      <div className="relative" style={{ width: 168, height: 95, borderRadius: 10, overflow: 'hidden' }}>
        {previewContent}
        {loadingOverlay}
      </div>
    </div>
  ); */
}
