import * as React from 'react';
import { DocPreviewCard } from './DocPreviewCard';
import { useT } from '../../i18n/react';

/**
 * Selected-file preview card — dispatches to a per-variant renderer:
 *   - 'image' → 220 default base, but auto-sizes to the image's natural
 *               aspect ratio once it loads (clamped to IMAGE_WIDTH_RANGE)
 *               so the full image is visible without cropping. Image
 *               area is fixed at IMAGE_AREA_HEIGHT; the card width
 *               becomes height × aspect. 230 tall (160 media + 30 title +
 *               40 "Open file" footer, kanban #119 — same footer design as
 *               doc/audio below, not a floating corner icon).
 *   - 'video' → 300×230, autoplay-muted <video> + frosted play overlay
 *               (Figma 5464:28355) + "Open file" footer (kanban #119)
 *   - 'doc'   → 260×213, fetched text / extracted PDF text rendered as
 *               markdown; delegates to DocPreviewCard
 *   - 'audio' → 260×153, music glyph + filename, same "Open file" footer
 *               as the doc card (opens the track in its own right-panel
 *               tab instead of only toggling inline play/pause)
 */

const FONT_GEIST = 'Geist, Inter Tight, ui-sans-serif, system-ui';

const COLOR = {
  cardBg: 'var(--surface-composer)',
  cardStroke: 'var(--surface-hover)',
  imageFallback: 'var(--bg-elevated)',
  altLabel: 'var(--text-muted)',
  filename: '#6C8DA8',
  size: 'var(--text-placeholder)',
  playBg: 'rgba(34, 34, 34, 0.8)',
  playGlyph: '#FFFFFF',
} as const;

/* Compact hover-card sizes. The card floats over the file list, so it has
   to stay small enough that the rows around it remain readable — the old
   260-tall / up-to-600-wide image card and 462-wide video card covered
   most of the pane (kanban: "image preview becomes excessively large on
   hover" / "preview disrupts the file list layout"). */
const CARD_WIDTH = { image: 220, video: 300, doc: 260, audio: 260 } as const;
/* Image variant — width grows/shrinks with the picture's natural aspect
   ratio. Floor keeps narrow portraits readable; ceiling keeps wide
   panoramas from blowing past the panel edge. The image area height
   stays fixed so vertical card geometry (alt row, padding) is stable. */
const IMAGE_AREA_HEIGHT = 160;
const IMAGE_WIDTH_RANGE = { min: 160, max: 300 } as const;

interface SelectedFilePreviewCardProps {
  imageUrl?: string;
  alt: string;
  size?: string;
  variant?: 'image' | 'video' | 'doc' | 'audio';
  /** Invoked when the "Open file" action is clicked (doc/audio footer
   *  button, or the image/video quick-action icon). Opens the file in its
   *  own right-panel tab. */
  onOpenFile?: () => void;
}

function ExternalLinkGlyph({ size = 14 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 14 14" fill="none" aria-hidden>
      <path d="M5.25 2.917H4.317c-.98 0-1.47 0-1.845.19a1.75 1.75 0 0 0-.765.765c-.19.375-.19.864-.19 1.845v4.083c0 .98 0 1.47.19 1.844.168.33.435.598.765.765.375.191.864.191 1.844.191h4.084c.98 0 1.47 0 1.844-.191a1.75 1.75 0 0 0 .765-.765c.19-.375.19-.864.19-1.844V8.75M11.667 4.083V2.333m0 0H9.917m1.75 0L7 7" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

/* ── Filename title row ──
   The row's own `title={file.name}` attribute was removed (it drew a
   native OS tooltip over this card), so the card is now the only place
   the full name appears on hover. Middle-truncated like DocTitle: the
   start ellipsizes, the last 10 chars (extension included) always stay
   visible — so hovering the title itself surfaces the untruncated name as
   a tooltip. That's safe here (unlike on the row, where the tooltip fired
   alongside the card and doubled the name): this only triggers once the
   cursor is already inside the card, on the title text specifically. */
function CardTitle({ alt }: { alt: string }) {
  return (
    <div
      title={alt}
      style={{
        flexShrink: 0,
        height: 30,
        display: 'flex',
        alignItems: 'center',
        padding: '0 12px',
        borderTop: `1px solid ${COLOR.cardStroke}`,
        overflow: 'hidden',
        whiteSpace: 'nowrap',
        fontFamily: FONT_GEIST,
        fontSize: 13,
        fontWeight: 700,
        lineHeight: '16px',
        color: 'var(--text-primary)',
      }}
    >
      {alt.length <= 16 ? alt : (
        <>
          <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', minWidth: 0, flexShrink: 1 }}>
            {alt.slice(0, -10)}
          </span>
          <span style={{ flexShrink: 0 }}>{alt.slice(-10)}</span>
        </>
      )}
    </div>
  );
}

function PlayGlyph() {
  return (
    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden>
      <path d="M7 5.5v13l11-6.5-11-6.5z" fill={COLOR.playGlyph} />
    </svg>
  );
}

export function SelectedFilePreviewCard({ imageUrl, alt, size, variant = 'image', onOpenFile }: SelectedFilePreviewCardProps) {
  const width = CARD_WIDTH[variant];

  if (variant === 'doc') {
    return <DocPreviewCard width={width} alt={alt} url={imageUrl} onOpenFile={onOpenFile} />;
  }

  if (variant === 'audio') {
    return <AudioCard width={width} alt={alt} onOpenFile={onOpenFile} />;
  }

  return <ImageVideoCard width={width} imageUrl={imageUrl} alt={alt} size={size} variant={variant} onOpenFile={onOpenFile} />;
}

/* ── Audio card — music glyph + filename + "Open file" footer, matching
   the doc card's footer band (Figma parity: same 260×293 frame). No
   content preview (nothing to render for a binary audio file), so this
   is just an identity card plus the open action. */

function MusicNoteGlyph({ size = 28 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden>
      <path d="M7.5 15V5.29622C7.5 4.89494 7.5 4.6943 7.573 4.53157C7.63735 4.38812 7.74097 4.2658 7.87189 4.17875C8.0204 4.07998 8.21831 4.047 8.61413 3.98103L15.9475 2.75881C16.4816 2.66978 16.7487 2.62527 16.9568 2.70258C17.1395 2.77042 17.2926 2.90012 17.3895 3.06913C17.5 3.26173 17.5 3.53249 17.5 4.074V13.3334M7.5 15C7.5 16.3808 6.38071 17.5 5 17.5C3.61929 17.5 2.5 16.3808 2.5 15C2.5 13.6193 3.61929 12.5 5 12.5C6.38071 12.5 7.5 13.6193 7.5 15ZM17.5 13.3334C17.5 14.7141 16.3807 15.8334 15 15.8334C13.6193 15.8334 12.5 14.7141 12.5 13.3334C12.5 11.9527 13.6193 10.8334 15 10.8334C16.3807 10.8334 17.5 11.9527 17.5 13.3334Z" stroke="currentColor" strokeWidth="1.3" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function AudioCard({ width, alt, onOpenFile }: { width: number; alt: string; onOpenFile?: () => void }) {
  const { t } = useT();
  return (
    <div
      style={{
        width,
        // Compact: 120 identity area + 33 footer (was 293).
        height: 153,
        backgroundColor: COLOR.cardBg,
        boxShadow: `0 0 0 1px ${COLOR.cardStroke}`,
        borderRadius: 8,
        display: 'flex',
        flexDirection: 'column',
        overflow: 'hidden',
        fontFamily: FONT_GEIST,
      }}
    >
      <div
        style={{
          width,
          height: 120,
          flexShrink: 0,
          display: 'flex',
          flexDirection: 'column',
          alignItems: 'center',
          justifyContent: 'center',
          gap: 12,
          padding: '0 16px',
          boxSizing: 'border-box',
          color: COLOR.altLabel,
        }}
      >
        <MusicNoteGlyph />
        {/* `title` shows the untruncated name on hover — same rule as
            CardTitle: fine inside the card, never on the row. */}
        <span
          title={alt}
          style={{
            width: '100%',
            textAlign: 'center',
            fontSize: 13,
            fontWeight: 600,
            color: 'var(--text-primary)',
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
          }}
        >
          {alt}
        </span>
      </div>
      <button
        type="button"
        data-styled
        className="ewb-doc-open-file"
        onClick={(e) => { e.stopPropagation(); onOpenFile?.(); }}
        disabled={!onOpenFile}
        style={{
          flex: 1,
          minHeight: 0,
          display: 'flex',
          alignItems: 'center',
          gap: 6,
          padding: '0 12px',
          backgroundColor: 'var(--surface-composer)',
          border: 'none',
          cursor: onOpenFile ? 'pointer' : 'default',
          textAlign: 'start',
          fontFamily: FONT_GEIST,
          fontSize: 13,
          fontWeight: 600,
          lineHeight: '20px',
          color: 'var(--text-primary)',
        }}
      >
        <span>{t('code.preview.openFile')}</span>
        <ExternalLinkGlyph size={14} />
      </button>
    </div>
  );
}

/* ── Image / Video card ── */

interface ImageVideoCardProps {
  width: number;
  imageUrl?: string;
  alt: string;
  size?: string;
  variant: 'image' | 'video';
  onOpenFile?: () => void;
}

function ImageVideoCard({ width, imageUrl, alt, size, variant, onOpenFile }: ImageVideoCardProps) {
  const { t } = useT();
  const videoRef = React.useRef<HTMLVideoElement | null>(null);
  const [overlayHidden, setOverlayHidden] = React.useState(false);
  /* Image variant tracks the natural aspect ratio so the card can size
     itself to the image instead of cropping with background-size:cover.
     null = not yet loaded (use the variant's default `width`). */
  const [imageAspect, setImageAspect] = React.useState<number | null>(null);

  React.useEffect(() => {
    if (variant !== 'video') return;
    const v = videoRef.current;
    if (!v || !imageUrl) return;
    v.muted = true;
    v.loop = true;
    v.play().catch(() => { /* muted autoplay should never reject */ });
  }, [variant, imageUrl]);

  /* Preload the image so we can read its natural dimensions before
     paint, then derive the card width from height × aspect (clamped).
     Reset between URL changes so a different image's aspect doesn't
     stick. */
  React.useEffect(() => {
    if (variant !== 'image' || !imageUrl) {
      setImageAspect(null);
      return;
    }
    let cancelled = false;
    const img = new window.Image();
    img.onload = () => {
      if (cancelled) return;
      if (img.naturalWidth > 0 && img.naturalHeight > 0) {
        setImageAspect(img.naturalWidth / img.naturalHeight);
      }
    };
    img.src = imageUrl;
    return () => { cancelled = true; };
  }, [variant, imageUrl]);

  /* Effective width: video keeps its fixed 462; image scales by aspect
     once known, otherwise falls back to the 260 default. */
  const effectiveWidth = variant === 'image' && imageAspect !== null
    ? Math.min(
        IMAGE_WIDTH_RANGE.max,
        Math.max(IMAGE_WIDTH_RANGE.min, IMAGE_AREA_HEIGHT * imageAspect),
      )
    : width;

  const handleCanPlay = (e: React.SyntheticEvent<HTMLVideoElement>) => {
    const v = e.currentTarget;
    if (v.paused) v.play().catch(() => { /* see useEffect */ });
  };

  const handlePlayClick = (e: React.MouseEvent) => {
    e.stopPropagation();
    e.preventDefault();
    const v = videoRef.current;
    if (!v) return;
    v.muted = false;
    v.loop = false;
    v.controls = true;
    setOverlayHidden(true);
    v.play().catch(() => { /* user gesture covers the policy */ });
  };

  return (
    <div
      style={{
        width: effectiveWidth,
        // Image area + 30 filename title + 40 "Open file" footer.
        // The title row replaces the old "Alt: …" caption: it carries the
        // real filename, which the row used to show as a native tooltip.
        height: IMAGE_AREA_HEIGHT + 30 + 40,
        backgroundColor: COLOR.cardBg,
        boxShadow: `0 0 0 1px ${COLOR.cardStroke}`,
        borderRadius: 8,
        display: 'flex',
        flexDirection: 'column',
        overflow: 'hidden',
        fontFamily: FONT_GEIST,
      }}
    >
      <div
        style={{
          position: 'relative',
          width: effectiveWidth,
          height: IMAGE_AREA_HEIGHT,
          backgroundColor: COLOR.imageFallback,
          flexShrink: 0,
          overflow: 'hidden',
        }}
        role="img"
        aria-label={alt}
      >
        {/* Image variant — <img> element with object-fit: contain so the
            entire picture is visible. Card width above already matches
            the image's aspect ratio, so contain essentially renders the
            image at 1:1 with the box (no letterbox / pillarbox). */}
        {variant === 'image' && imageUrl && (
          <img
            src={imageUrl}
            alt={alt}
            style={{
              width: '100%',
              height: '100%',
              objectFit: 'contain',
              objectPosition: 'center',
              display: 'block',
            }}
          />
        )}
        {variant === 'video' && imageUrl && (
          <video
            ref={videoRef}
            src={imageUrl}
            autoPlay
            muted
            loop
            playsInline
            preload="auto"
            onCanPlay={handleCanPlay}
            style={{ width: '100%', height: '100%', objectFit: 'cover', display: 'block' }}
          />
        )}
        {variant === 'video' && imageUrl && !overlayHidden && (
          <button
            type="button"
            onClick={handlePlayClick}
            aria-label={t('code.preview.playVideoWithSound')}
            style={{
              position: 'absolute',
              left: '50%',
              top: '50%',
              transform: 'translate(-50%, -50%)',
              width: 60,
              height: 60,
              borderRadius: '50%',
              backgroundColor: COLOR.playBg,
              backdropFilter: 'blur(12px)',
              WebkitBackdropFilter: 'blur(12px)',
              border: 'none',
              padding: 0,
              cursor: 'pointer',
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
            }}
          >
            <PlayGlyph />
          </button>
        )}
      </div>

      <CardTitle alt={alt} />

      {/* kanban #119 — "Open file" footer, same design/behavior as the
          doc/audio cards' footer band (not the old top-right corner icon
          this replaced) so all four variants share one open-file pattern. */}
      <button
        type="button"
        data-styled
        className="ewb-doc-open-file"
        onClick={(e) => { e.stopPropagation(); onOpenFile?.(); }}
        disabled={!onOpenFile}
        style={{
          flexShrink: 0,
          height: 40,
          display: 'flex',
          alignItems: 'center',
          gap: 6,
          padding: '0 12px',
          backgroundColor: 'var(--surface-composer)',
          border: 'none',
          borderTop: `1px solid ${COLOR.cardStroke}`,
          cursor: onOpenFile ? 'pointer' : 'default',
          textAlign: 'start',
          fontFamily: FONT_GEIST,
          fontSize: 13,
          fontWeight: 600,
          lineHeight: '20px',
          color: 'var(--text-primary)',
        }}
      >
        <span>{t('code.preview.openFile')}</span>
        <ExternalLinkGlyph size={14} />
      </button>
    </div>
  );
}
