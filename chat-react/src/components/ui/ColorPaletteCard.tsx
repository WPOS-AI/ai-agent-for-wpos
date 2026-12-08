import * as React from 'react';

interface ColorEntry {
  hex: string;
  name?: string;
}

interface ColorPaletteCardProps {
  colors: ColorEntry[];
  title?: string;
}

export function ColorPaletteCard({ colors, title }: ColorPaletteCardProps) {
  return (
    <div className="bg-[var(--bg-surface)] rounded-[8px] p-3 border border-[var(--border)]">
      {title && (
        <p className="text-[13px] font-medium text-[var(--text-body)] mb-2">
          {title}
        </p>
      )}
      <div className="grid grid-cols-5 gap-2">
        {colors.map((color, i) => (
          <div key={i} className="flex flex-col items-center gap-1">
            <div
              className="w-8 h-8 rounded-md border border-[var(--border)]"
              style={{ backgroundColor: color.hex }}
            />
            <span className="text-[10px] text-[var(--text-dim)] font-mono truncate max-w-[40px]">
              {color.hex}
            </span>
            {color.name && (
              <span className="text-[9px] text-[var(--text-dim)] truncate max-w-[40px]">
                {color.name}
              </span>
            )}
          </div>
        ))}
      </div>
    </div>
  );
}
