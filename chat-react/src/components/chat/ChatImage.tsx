import * as React from 'react';
import { Maximize2, Download, Copy, RefreshCw } from 'lucide-react';
import { ImageLightbox } from './ImageLightbox';
import { useChat } from '../../context/ChatContext';
import { useT } from '../../i18n/react';

interface ChatImageProps {
  src: string;
  alt: string;
  title?: string;
}

export function ChatImage({ src, alt, title }: ChatImageProps) {
  const { t } = useT();
  const [showLightbox, setShowLightbox] = React.useState(false);
  const [copyFeedback, setCopyFeedback] = React.useState(false);
  const [loaded, setLoaded] = React.useState(false);
  const { sendMessage } = useChat();

  const handleDownload = async () => {
    try {
      const res = await fetch(src);
      const blob = await res.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      const urlName = src.split('/').pop()?.split('?')[0] || 'image';
      a.download = alt || urlName;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      URL.revokeObjectURL(url);
    } catch {
      window.open(src, '_blank');
    }
  };

  const handleCopy = async () => {
    try {
      const res = await fetch(src);
      const blob = await res.blob();
      await navigator.clipboard.write([
        new ClipboardItem({ [blob.type]: blob }),
      ]);
      setCopyFeedback(true);
      setTimeout(() => setCopyFeedback(false), 2000);
    } catch {
      try {
        await navigator.clipboard.writeText(src);
        setCopyFeedback(true);
        setTimeout(() => setCopyFeedback(false), 2000);
      } catch { /* ignore */ }
    }
  };

  const handleRegenerate = () => {
    const prompt = alt
      ? `Regenerate this image: ${alt}`
      : 'Regenerate the last image';
    sendMessage(prompt);
  };

  return (
    <>
      {/* Figma: image 430px, rounded 10px, 16px gap to action bar, 14px gap between icons */}
      <div className="group/img my-[12px] max-w-[430px]">
        {/* Image — fades in smoothly when loaded, no skeleton to avoid aspect-ratio mismatch jumps */}
        <img
          src={src}
          alt={alt}
          title={title}
          loading="lazy"
          draggable={false}
          onDragStart={(e) => e.preventDefault()}
          className={`w-full rounded-[10px] cursor-pointer transition-opacity duration-500 ease-out${loaded ? ' opacity-100' : ' opacity-0'}`}
          style={{ margin: 0 }}
          onLoad={() => setLoaded(true)}
          onClick={() => setShowLightbox(true)}
        />

        {/* Action bar — Figma: 4 icons 14px, gap 14px, color var(--icon-muted), 16px below image, 10px left offset */}
        {/* Only visible on hover over image area */}
        <div className="flex gap-[14px] mt-[16px] ps-[10px] opacity-0 group-hover/img:opacity-100 transition-opacity">
          <ImageActionButton label={t('chat.image.expand')} onClick={() => setShowLightbox(true)}>
            <Maximize2 size={14} />
          </ImageActionButton>
          <ImageActionButton label={t('chat.image.download')} onClick={handleDownload}>
            <Download size={14} />
          </ImageActionButton>
          <ImageActionButton label={copyFeedback ? t('chat.image.copied') : t('common.copy')} onClick={handleCopy}>
            <Copy size={14} />
          </ImageActionButton>
          <ImageActionButton label={t('chat.image.regenerate')} onClick={handleRegenerate}>
            <RefreshCw size={14} />
          </ImageActionButton>
        </div>
      </div>

      {showLightbox && (
        <ImageLightbox
          src={src}
          alt={alt}
          onClose={() => setShowLightbox(false)}
        />
      )}
    </>
  );
}

function ImageActionButton({
  children,
  label,
  onClick,
}: {
  children: React.ReactNode;
  label: string;
  onClick: () => void;
}) {
  return (
    <button
      onClick={onClick}
      className="text-[var(--icon-muted)] hover:text-[var(--text-muted)] transition-colors"
      aria-label={label}
      title={label}
    >
      {children}
    </button>
  );
}
