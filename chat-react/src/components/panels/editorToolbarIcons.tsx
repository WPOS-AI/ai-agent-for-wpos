import * as React from 'react';

/**
 * Save / Versions glyphs shared by every editable code surface this app
 * has (SiteTreePanel's SnippetView / PluginFileView / CodeView / composed
 * page editor, and CodeViewerPanel's own toolbar) — one pair of icons kept
 * in one place so the "what does Save look like" answer can't drift across
 * five separate toolbars.
 *
 * 14×14, stroke-only, `currentColor` — same convention as CodeViewerPanel's
 * own IconCopy/IconCheck and SiteTreePanel's Figma-exported icon set, so
 * these read as part of the same icon family rather than a mismatched
 * import.
 */

export function IconSaveGlyph() {
  /* save-01 (Untitled-UI) — floppy disk, simplified to match this app's
     hand-drawn icon weight (1.2 stroke, round joins). */
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path
        d="M2.333 2.333c0-.644.523-1.166 1.167-1.166h5.157c.31 0 .606.122.825.341l1.842 1.842c.219.219.343.515.343.825v6.158c0 .644-.523 1.167-1.167 1.167H3.5c-.644 0-1.167-.523-1.167-1.167V2.333Z"
        stroke="currentColor"
        strokeWidth="1.2"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <path d="M4.667 1.75v2.333h3.5V1.75" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path
        d="M4.083 12.25V8.75c0-.322.261-.583.584-.583h4.666c.323 0 .584.26.584.583v3.5"
        stroke="currentColor"
        strokeWidth="1.2"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
    </svg>
  );
}

export function IconVersionsGlyph() {
  /* clock-rewind (Untitled-UI) — a version history glyph: circular arrow
     (rewind) around a clock face. */
  return (
    <svg width="14" height="14" viewBox="0 0 14 14" fill="none" aria-hidden>
      <path
        d="M1.868 5.25A5.25 5.25 0 1 1 1.75 7.583"
        stroke="currentColor"
        strokeWidth="1.2"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <path d="M1.75 2.333V5.25h2.917" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
      <path d="M7 4.083V7l2.042 1.167" stroke="currentColor" strokeWidth="1.2" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}
