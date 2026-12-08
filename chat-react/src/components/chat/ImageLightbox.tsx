import * as React from 'react';
import { X } from 'lucide-react';
import { useT } from '../../i18n/react';

interface ImageLightboxProps {
  src: string;
  alt: string;
  onClose: () => void;
}

export function ImageLightbox({ src, alt, onClose }: ImageLightboxProps) {
  const { t } = useT();
  React.useEffect(() => {
    const handleKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', handleKey);
    return () => window.removeEventListener('keydown', handleKey);
  }, [onClose]);

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-black/80"
      onClick={onClose}
    >
      {/* Image wrapper — positions close button relative to image */}
      <div className="relative" onClick={(e) => e.stopPropagation()}>
        {/* Close button — top-right corner of image */}
        <button
          onClick={onClose}
          className="absolute -top-3 -end-3 z-10 w-8 h-8 flex items-center justify-center rounded-full bg-[var(--bg-elevated)] border border-[var(--border-composer)] hover:bg-[var(--border-composer)] text-[var(--text-body)] transition-colors"
          aria-label={t('common.close')}
        >
          <X size={16} />
        </button>

        <img
          src={src}
          alt={alt}
          className="max-w-[70vw] max-h-[75vh] object-contain rounded-[10px]"
        />
      </div>
    </div>
  );
}
