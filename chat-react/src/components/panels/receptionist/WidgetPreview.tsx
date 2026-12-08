/* ── What visitors will see ──────────────────────────────────────
   A faithful, static copy of the site widget (assets/site-agents/
   widget.js, v3) driven by the same theme fields, so every edit shows
   here as the owner makes it: accent, window background, chat button
   colours and icon, font, text size, roundness, width, height, avatar,
   subtitle, placeholder, starter questions, branding.

   It uses the widget's own class names (.panel .head .title .sub .hero
   .sug .field .foot .launch …) and is styled by a stylesheet, not inline
   styles, so the owner's Custom CSS is applied here exactly as on the
   site: it is nested under the preview's root, so it cannot leak out. */

import * as React from 'react';
import { useT } from '../../../i18n/react';
import type { Theme } from '../../../services/receptionistApi';

// The site widget's launcher icons (widget.js ICONS), same 24px grid.
const LAUNCHER_ICONS: Record<string, React.ReactNode> = {
  chat: <><path d="M20 12.5c0 3.9-3.6 7-8 7-1.2 0-2.3-.2-3.3-.6L4 20l1.2-3.6C4.4 15.3 4 14 4 12.5c0-3.9 3.6-7 8-7s8 3.1 8 7z" /><path d="M9 11.2v2.6M12 9.8v5.4M15 11.2v2.6" /></>,
  help: <><circle cx="12" cy="12" r="9" /><path d="M9.3 9.4a2.8 2.8 0 0 1 5.4 1c0 1.9-2.7 2.5-2.7 2.5" /><path d="M12 16.6h.01" /></>,
  phone: <path d="M21 16.4v2.7a1.8 1.8 0 0 1-2 1.8 17.8 17.8 0 0 1-7.7-2.8 17.5 17.5 0 0 1-5.4-5.4A17.8 17.8 0 0 1 3.1 5 1.8 1.8 0 0 1 4.9 3h2.7a1.8 1.8 0 0 1 1.8 1.6c.1.8.3 1.6.6 2.4a1.8 1.8 0 0 1-.4 1.9L8.4 10a14.4 14.4 0 0 0 5.4 5.4l1.1-1.1a1.8 1.8 0 0 1 1.9-.4c.8.3 1.6.5 2.4.6a1.8 1.8 0 0 1 1.6 1.9z" />,
  spark: <><path d="M12 3.5l1.7 5.1 5.3 1.9-5.3 1.9L12 17.5l-1.7-5.1L5 10.5l5.3-1.9z" /><path d="M18.5 16.5l.6 1.7 1.6.6-1.6.6-.6 1.6-.6-1.6-1.6-.6 1.6-.6z" /></>,
  calendar: <><rect x="3.5" y="5" width="17" height="15.5" rx="3" /><path d="M8 3v4M16 3v4M3.5 10h17" /></>,
};
const PHONE = LAUNCHER_ICONS.phone;

/** Fonts the owner can pick (stored as a font stack). Google fonts are loaded on demand, here and by the site widget. */
export const FONT_CHOICES: { id: string; label: string; google?: boolean }[] = [
  { id: 'Inter, sans-serif', label: 'Inter', google: true },
  { id: 'Poppins, sans-serif', label: 'Poppins', google: true },
  { id: 'Roboto, sans-serif', label: 'Roboto', google: true },
  { id: 'Open Sans, sans-serif', label: 'Open Sans', google: true },
  { id: 'Lato, sans-serif', label: 'Lato', google: true },
  { id: 'Montserrat, sans-serif', label: 'Montserrat', google: true },
  { id: 'Nunito, sans-serif', label: 'Nunito', google: true },
  { id: 'DM Sans, sans-serif', label: 'DM Sans', google: true },
  { id: 'Playfair Display, serif', label: 'Playfair Display', google: true },
  { id: 'Merriweather, serif', label: 'Merriweather', google: true },
  { id: 'Georgia, serif', label: 'Georgia' },
  { id: 'Arial, Helvetica, sans-serif', label: 'Arial' },
];
/**
 * Kept for callers; loads nothing. The visitor widget no longer fetches Google
 * Fonts (privacy: no third-party request for a font), so the preview does not
 * either. A picked family shows when the device already has it, else the
 * stack's fallback, exactly as visitors will see it.
 */
export function loadGoogleFont(_stack: string | undefined) {}

const HEX = /^#[0-9a-fA-F]{6}$/;
const hex = (v: string | undefined) => (v && HEX.test(v) ? v : '');
/** Relative luminance (same formula as widget.js lum()). */
function lum(h: string): number {
  const n = parseInt(h.slice(1), 16);
  const c = [(n >> 16) & 255, (n >> 8) & 255, n & 255].map((v) => { const s = v / 255; return s <= 0.04045 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4); });
  return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
}

/** The owner's CSS, minus anything that loads or runs (the server strips the same on save; this guards the unsaved draft). */
export function safePreviewCss(css: string | undefined): string {
  if (!css) return '';
  return css.slice(0, 8000)
    .replace(/<\/?\s*style/gi, '').replace(/[<>]/g, '')
    .replace(/\\[0-9a-f]{1,6}\s?|\\[\s\S]?/gi, '').replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/@font-face\s*\{[^}]*\}?/gi, '').replace(/(?:-webkit-)?image-set\s*\([^)]*\)/gi, 'none')
    .replace(/@import[^;]*;?/gi, '').replace(/expression\s*\(/gi, '').replace(/behavior\s*:/gi, '').replace(/-moz-binding\s*:/gi, '').replace(/javascript\s*:/gi, '')
    .replace(/url\s*\(\s*(?!['"]?data:image\/(?:png|jpeg|gif|webp|svg\+xml)[;,])[^)]*\)/gi, 'none')
    .trim();
}

/* The app styles h1–h6 and p by element id (#wpos-chat-root h2 …), which would beat plain class rules, so the preview's rules
   (and the owner's CSS nested after them) carry the same id to stay in charge of their own text. */
const SCOPE = ':is(#wpos-chat-root, #wpchat-next-root, body)';

const BASE_CSS = `
.wpv{display:flex;flex-direction:column;justify-content:flex-end;gap:12px;width:360px;height:calc(377px + 12px + var(--lh) + 60px);padding:0 var(--ox-p) var(--oy-p);-webkit-font-smoothing:antialiased;font-family:var(--ff);color:var(--ink);line-height:1.3;text-align:start}
.wpv *,.wpv *::before,.wpv *::after{box-sizing:border-box}
.wpv.left{align-items:flex-start}.wpv.right{align-items:flex-end}
.wpv .panel{width:300px;height:377px;border-radius:var(--r-sheet);overflow:hidden;background:var(--surface);color:var(--ink);box-shadow:0 2px 24px 1px rgba(0,0,0,.16);display:flex;flex-direction:column}
.wpv .head{padding:12px 12px 6px 14px;display:flex;align-items:center;gap:8px}
.wpv .oimg{display:inline-block;flex-shrink:0;border-radius:50%;background:var(--orb)}
.wpv .head .oimg{width:22px;height:22px}
.wpv .who{flex:1;min-width:0;display:flex;flex-direction:column}
.wpv .title{font-size:12px;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wpv .sub{font-size:10px;color:var(--ink2);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.wpv .x{display:none!important;width:26px;height:26px;border-radius:13px;background:var(--surface2);display:grid;place-items:center;flex-shrink:0}
.wpv .hero{flex:1;min-height:0;padding:10px 14px 12px;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;gap:8px;overflow:hidden}
.wpv .horb{width:96px;height:96px;border-radius:50%;background:var(--orb);display:grid;place-items:center;flex-shrink:0}
.wpv .call{width:32px;height:32px;border-radius:16px;background:#fff;color:#000;display:grid;place-items:center;box-shadow:0 2px 10px rgba(0,0,0,.18)}
.wpv .hero h2{margin:0;color:var(--ink);font-size:calc(12.5px*var(--fz));line-height:1.35;font-weight:600}
.wpv .hero p{margin:0;font-size:calc(10.5px*var(--fz));line-height:1.45;color:var(--ink2);display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.wpv .sugs{display:flex;flex-wrap:wrap;justify-content:center;gap:5px}
.wpv .sug{font-size:calc(10px*var(--fz));border:1px solid var(--line);color:var(--ink);background:var(--surface);border-radius:999px;padding:4px 9px;white-space:nowrap}
.wpv .composer{display:flex;gap:6px;padding:0 10px 10px;align-items:center}
.wpv .cb{width:34px;height:34px;border-radius:50%;border:1px solid var(--line);display:grid;place-items:center;flex-shrink:0;color:var(--ink)}
.wpv .field{flex:1;min-width:0;height:34px;border-radius:17px;border:1px solid var(--line);display:flex;align-items:center;gap:4px;padding:0 3px 0 12px;background:var(--surface)}
.wpv .ph{flex:1;min-width:0;font-size:calc(11px*var(--fz));color:var(--ink2);overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.wpv .send{width:26px;height:26px;border-radius:50%;background:var(--accent);color:var(--on-accent);display:grid;place-items:center;flex-shrink:0}
.wpv .foot{font-size:9px;color:var(--ink2);opacity:.8;text-align:center;padding-bottom:6px}
.wpv .launch{height:var(--lh);min-width:var(--lh);border-radius:999px;background:var(--lbg);color:var(--ltx);box-shadow:0 2px 40px 1px rgba(0,0,0,.12),0 0 0 1px var(--line);display:flex;align-items:center;gap:8px;padding:6px;font-size:12.5px;font-weight:500}
.wpv .launch.label{padding-right:16px}.wpv .launch.noic.label{padding-left:16px}
.wpv .launch .oimg{width:calc(var(--lh) - 12px);height:calc(var(--lh) - 12px)}
.wpv .launch .lic{width:calc(var(--lh) - 12px);height:calc(var(--lh) - 12px);border-radius:50%;display:grid;place-items:center;flex-shrink:0;background:var(--lic-bg);color:var(--lic-fg)}
`;

export function WidgetPreview({ name, color, greeting, theme = {}, customCss = '', scale = 1 }: {
  name: string; color: string; greeting: string; theme?: Theme; customCss?: string; scale?: number;
}) {
  const { t } = useT();
  const brand = hex(theme.accent) || hex(color) || '#3b5bdb';
  const font = theme.font_family && theme.font_family !== 'inherit' ? theme.font_family : 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';
  React.useEffect(() => loadGoogleFont(theme.font_family), [theme.font_family]);
  const left = theme.position === 'left';
  const shown = name || t('receptionist.preview.defaultName');
  const text = (greeting || t('receptionist.preview.defaultGreeting')).trim();
  const first = (/^.+?[.!?](\s|$)/.exec(text) || [text])[0].trim();
  const rest = text.slice(first.length).trim();

  // Same rules as widget.js applyTheme: a dark window colour flips the text colours; the chat button's text contrasts its background.
  const pbg = hex(theme.panel_bg);
  const dark = !!pbg && lum(pbg) < 0.18;
  const lb = hex(theme.launcher_bg), lt = hex(theme.launcher_text);
  const ltx = lt || (lb ? (lum(lb) < 0.18 ? '#ffffff' : '#0a0a0a') : '#0a0a0a');
  const onAccent = lum(brand) < 0.4 ? '#ffffff' : '#0a0a0a';
  const radius = typeof theme.radius === 'number' ? theme.radius : 20;
  const hasLabel = !!(theme.launcher_label || name);
  // Same rule as the site: colours asked for but no icon picked shows the chat bubble.
  const iconName = theme.launcher_icon || (lb || lt ? 'chat' : '');
  const glyph = iconName ? LAUNCHER_ICONS[iconName] : undefined;
  // The picked icon also marks the voice buttons inside the chat (none / unset = the phone).
  const chatGlyph = iconName && iconName !== 'none' ? LAUNCHER_ICONS[iconName] : PHONE;
  // "No icon" is label only; with no label either the site falls back to the avatar, so the button is never empty.
  const noIcon = iconName === 'none' && hasLabel;
  const avatar = theme.avatar_url && /^https?:\/\//.test(theme.avatar_url) ? theme.avatar_url : '';
  const orbBg = avatar
    ? `center/cover url("${avatar.replace(/"/g, '%22')}")`
    : `radial-gradient(circle at 35% 30%, #fff 0%, color-mix(in srgb, ${brand} 35%, #fff) 28%, ${brand} 70%, color-mix(in srgb, ${brand} 80%, #000) 100%)`;

  // The preview keeps one fixed size whatever the width / height sliders say (they change the real chat, not this frame), so it never jumps while you drag them.
  const vars = {
    '--ff': font,
    '--accent': brand, '--on-accent': onAccent,
    '--surface': pbg || '#ffffff', '--surface2': pbg ? 'color-mix(in srgb, var(--ink) 5%, var(--surface))' : dark ? '#ffffff1f' : '#f3f4f6',
    '--ink': dark ? '#f5f5f5' : '#0a0a0a', '--ink2': pbg ? 'color-mix(in srgb, var(--ink) 78%, var(--surface))' : dark ? '#a1a1aa' : '#6b7280',
    '--line': pbg ? 'color-mix(in srgb, var(--ink) 16%, var(--surface))' : dark ? '#ffffff26' : '#e5e7eb',
    '--orb': orbBg,
    '--lh': `${Math.round(((theme.launcher_size ?? 56) - 8) * 0.96)}px`,
    // Distance from side / bottom move the chat and the button inside a fixed frame (0–200px on the site → 0–60px here).
    '--ox-p': `${Math.round(Math.min(200, Math.max(0, theme.offset_x ?? 20)) * 0.3)}px`,
    '--oy-p': `${Math.round(Math.min(200, Math.max(0, theme.offset_y ?? 20)) * 0.3)}px`,
    '--fz': Math.max(0.8, Math.min(1.2, (theme.font_size ?? 15) / 15)),
    '--r-sheet': `${Math.round(radius * 1.1)}px`,
    '--lbg': lb || '#ffffff', '--ltx': ltx,
    '--lic-bg': lb ? 'transparent' : brand, '--lic-fg': lt || (lb ? ltx : onAccent),
  } as React.CSSProperties;
  const css = safePreviewCss(customCss);

  return (
    <div role="img" aria-label={t('receptionist.preview.label')} className={`wpv ${left ? 'left' : 'right'}`}
      style={{ ...vars, transform: scale !== 1 ? `scale(${scale})` : undefined, transformOrigin: left ? 'top left' : 'top right' }}>
      <style>{BASE_CSS.replace(/(^|,)\.wpv/gm, `$1${SCOPE} .wpv`)}{css ? `${SCOPE} .wpv{${css}}` : ''}</style>
      <div className="panel">
        <div className="head">
          <span className="oimg" />
          <div className="who">
            <b className="title">{shown}</b>
            <span className="sub">{theme.subtitle || t('receptionist.preview.subtitle')}</span>
          </div>
          <span className="x">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" aria-hidden><path d="M6 9.5l6 6 6-6" /></svg>
          </span>
        </div>
        <div className="hero">
          <span className="horb">
            {!avatar && (
              <span className="call">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#000" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden>{chatGlyph}</svg>
              </span>
            )}
          </span>
          <h2>{first}</h2>
          {rest && <p>{rest}</p>}
          {(theme.suggestions || []).length > 0 && (
            <div className="sugs">
              {(theme.suggestions || []).slice(0, 3).map((s) => <span key={s} className="sug">{s}</span>)}
            </div>
          )}
        </div>
        <div className="composer">
          <span className="cb">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden>{chatGlyph}</svg>
          </span>
          <span className="field">
            <span className="ph">{theme.placeholder || t('receptionist.preview.placeholder')}</span>
            <span className="send">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden><path d="M12 19V5M5.5 11.5L12 5l6.5 6.5" /></svg>
            </span>
          </span>
        </div>
        {theme.show_branding === true && <div className="foot">{t('receptionist.preview.branding')}</div>}
      </div>
      <div className={`launch${hasLabel ? ' label' : ''}${glyph ? ' ic' : ''}${noIcon ? ' noic' : ''}`}>
        {glyph
          ? <span className="lic"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" strokeLinejoin="round" aria-hidden>{glyph}</svg></span>
          : !noIcon && <span className="oimg" />}
        {hasLabel && <span className="ll">{theme.launcher_label || `${t('receptionist.preview.talkTo')} ${shown}`}</span>}
      </div>
    </div>
  );
}
