import * as React from 'react';
/* Verbatim Figma brand logos (node 5874:912), imported as raw strings so the
   original paths bundle into chat.js with no asset-URL hop. */
import svgHtml5 from '../../icons/site-tree/logo-html5.svg?raw';
import svgCss3 from '../../icons/site-tree/logo-css3.svg?raw';
import svgJs from '../../icons/site-tree/logo-javascript.svg?raw';

/**
 * The HTML / CSS / JavaScript chip row shared by the Site tree's code view
 * and the Files panel's code viewer.
 *
 * Extracted from SiteTreePanel rather than copied: the two surfaces show the
 * same thing (a page's source, split by language) and a second implementation
 * would drift — the chips carry Figma-exact pixel widths and a className that
 * has to match the !important rules in globals.css, both of which are easy to
 * get subtly wrong twice.
 */

const FONT = 'var(--font-geist, "Geist", "Inter Tight", ui-sans-serif, system-ui)';

export type CodeLangKey = 'html' | 'css' | 'js';

function RawSvg({ raw, size }: { raw: string; size: number }) {
  return (
    <span
      aria-hidden
      className="ewb-stree-icon"
      style={{ display: 'inline-flex', width: size, height: size }}
      dangerouslySetInnerHTML={{ __html: raw }}
    />
  );
}

export function IconHtml({ size = 16 }: { size?: number }) {
  /* HTML5 brand logo — Figma component 5874:912. */
  return <RawSvg raw={svgHtml5} size={size} />;
}

export function IconCss({ size = 16 }: { size?: number }) {
  return <RawSvg raw={svgCss3} size={size} />;
}

export function IconJs({ size = 16 }: { size?: number }) {
  return <RawSvg raw={svgJs} size={size} />;
}

/* PHP elephant-purple logo — Material-icon-style inline SVG. We don't ship a
   verbatim brand SVG for PHP yet (Figma only includes HTML5/CSS3/JS logos for
   the lang chip row), so this approximates the canonical PHP wordmark inside
   the elephant-blue oval used in most editor icon sets. */
export function IconPhp({ size = 16 }: { size?: number }) {
  return (
    <svg width={size} height={size} viewBox="0 0 16 16" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden>
      <ellipse cx="8" cy="8" rx="7.25" ry="4.25" fill="#777BB4" />
      <text x="8" y="10" fontSize="4.6" fontFamily="'Helvetica Neue', Arial, sans-serif" fontWeight="700" fill="#FFFFFF" textAnchor="middle" letterSpacing="0.2">PHP</text>
    </svg>
  );
}

export function LangChip({
  active,
  width,
  onClick,
  children,
}: {
  active: boolean;
  /** Figma-exact pixel width — 121 (HTML/Twig), 71 (CSS), 111 (JS). */
  width: number;
  onClick: () => void;
  children: React.ReactNode;
}) {
  return (
    <button
      type="button"
      data-styled
      onClick={onClick}
      aria-pressed={active}
      /* className driven (not inline) so WP admin's
         `button { background: none !important }` reset can be overridden
         with !important rules in globals.css — same pattern as
         .ewb-stree-code (Code/Visual toggle). */
      className={`ewb-stree-langchip${active ? ' is-active' : ''}`}
      style={{
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        gap: 6,
        /* Shrinkable: at narrow panel widths the chips give way so the
           Visual/Code toggle isn't pushed past the panel edge. */
        flex: '0 1 auto',
        minWidth: 0,
        overflow: 'hidden',
        width,
        height: 32,
        padding: 0,
        border: 'none',
        borderRadius: 6,
        color: active ? 'var(--text-body)' : 'var(--G1-DM)',
        fontFamily: FONT,
        fontWeight: 500,
        fontSize: 13,
        lineHeight: '16px',
        cursor: 'pointer',
        whiteSpace: 'nowrap',
      }}
    >
      {children}
    </button>
  );
}

/** The three chips as one row — the exact set the Site tree renders. */
export function LangChipRow({ value, onChange }: { value: CodeLangKey; onChange: (l: CodeLangKey) => void }) {
  return (
    <div style={{ display: 'flex', alignItems: 'center', gap: 4, flex: '0 0 auto' }}>
      <LangChip active={value === 'html'} width={121} onClick={() => onChange('html')}>
        <IconHtml />
        <span>HTML / Twig</span>
      </LangChip>
      <LangChip active={value === 'css'} width={71} onClick={() => onChange('css')}>
        <IconCss />
        <span>CSS</span>
      </LangChip>
      <LangChip active={value === 'js'} width={111} onClick={() => onChange('js')}>
        <IconJs />
        <span>JavaScript</span>
      </LangChip>
    </div>
  );
}
