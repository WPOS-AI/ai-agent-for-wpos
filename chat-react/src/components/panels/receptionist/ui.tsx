/* ── Site Agents: shared pieces ─────────────────────────────
   Theme tokens only (light and dark both work), same chrome as the
   Abilities and Connectors panels. */

import * as React from 'react';

export const FONT = 'Geist, Inter Tight, ui-sans-serif, system-ui';

export const C = {
  stroke: 'var(--border-composer)',
  card: 'var(--surface-card)',
  hair: 'var(--hairline-soft)',
  field: 'var(--field-bg)',
  canvas: 'var(--surface-canvas)',
  heading: 'var(--G3-DM)',
  bright: 'var(--G2-DM)',
  /** The edge of a SELECTED card, tab or option: the design system's quiet input edge, not the near-white text colour. */
  edge: 'var(--border-input)',
  dim: 'var(--G1-DM)',
  dimmest: 'var(--G0-DM)',
  pill: 'var(--B6-DM)',
  pillStroke: 'var(--B7-DM)',
  ok: 'var(--status-ok)',
  warn: 'var(--status-warn)',
  danger: 'var(--status-danger)',
  info: 'var(--status-info)',
} as const;

export const t11: React.CSSProperties = { fontFamily: FONT, fontSize: 11, lineHeight: '14px', color: C.dim };
export const t12: React.CSSProperties = { fontFamily: FONT, fontSize: 11.5, lineHeight: '16px', color: C.dim };
export const t13: React.CSSProperties = { fontFamily: FONT, fontSize: 12.5, lineHeight: '18px', color: C.bright };
export const t15: React.CSSProperties = { fontFamily: FONT, fontSize: 14, lineHeight: '20px', color: C.heading, fontWeight: 500 };

/**
 * Background / border / text for a button inside the panel. The app's global
 * resets force these to none with !important, so the values travel as CSS
 * variables and globals.css (".rcp button[data-rcp]") applies them. Spread
 * into the style and add data-rcp to the button.
 */
export function paint(bg: string, border: string, color: string): React.CSSProperties {
  return { ['--rcp-bg' as string]: bg, ['--rcp-bd' as string]: border, ['--rcp-fg' as string]: color } as React.CSSProperties;
}

/**
 * A URL that is safe to put in href: http(s) only. Page URLs, citations and
 * links in replies can come from visitors or the model, and React 18 still
 * renders javascript: URLs, which would run on the wp-admin origin.
 */
export function safeHref(url: unknown): string | undefined {
  return typeof url === 'string' && /^https?:\/\//i.test(url.trim()) ? url : undefined;
}

export type Tone = 'neutral' | 'ok' | 'warn' | 'danger' | 'info';
const toneColor = (tone: Tone) => (tone === 'ok' ? C.ok : tone === 'warn' ? C.warn : tone === 'danger' ? C.danger : tone === 'info' ? C.info : C.dim);

export function Card({ children, style, pad = 20 }: { children: React.ReactNode; style?: React.CSSProperties; pad?: number }) {
  return (
    <div style={{ border: '1px solid var(--B6-DM)', background: 'transparent', borderRadius: 'var(--radius-md)', boxSizing: 'border-box', padding: `clamp(14px, 3.5%, ${pad - 2}px) clamp(14px, 3.5%, ${pad}px)`, display: 'flex', flexDirection: 'column', gap: 12, ...style }}>
      {children}
    </div>
  );
}

export function CardHead({ title, sub, right }: { title: string; sub?: string; right?: React.ReactNode }) {
  return (
    <div style={{ display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 12 }}>
      <div style={{ display: 'flex', flexDirection: 'column', gap: 4, minWidth: 0 }}>
        <span style={{ ...t15, fontWeight: 600 }}>{title}</span>
        {sub && <span style={{ ...t12, lineHeight: '16px' }}>{sub}</span>}
      </div>
      {right && <div style={{ flexShrink: 0, display: 'flex', alignItems: 'center', gap: 8 }}>{right}</div>}
    </div>
  );
}

export function Pill({ children, tone = 'neutral', dot }: { children: React.ReactNode; tone?: Tone; dot?: boolean }) {
  return (
    <span style={{ display: 'inline-flex', alignItems: 'center', gap: 5, height: 20, padding: '0 8px', borderRadius: 10, background: C.pill, border: `1px solid ${C.pillStroke}`, ...t11, color: toneColor(tone), whiteSpace: 'nowrap' }}>
      {dot && <span style={{ width: 6, height: 6, borderRadius: 3, background: toneColor(tone) }} />}
      {children}
    </span>
  );
}

export function Switch({ on, onChange, disabled, label }: { on: boolean; onChange: (v: boolean) => void; disabled?: boolean; label: string }) {
  return (
    <button
      type="button" role="switch" aria-checked={on} aria-label={label} data-styled data-rcp disabled={disabled}
      onClick={() => onChange(!on)}
      style={{ width: 36, height: 21, borderRadius: 11, ...paint(on ? C.ok : 'transparent', `1px solid ${on ? C.ok : C.dim}`, 'inherit'), position: 'relative', cursor: disabled ? 'not-allowed' : 'pointer', opacity: disabled ? 0.5 : 1, padding: 0, flexShrink: 0, transition: 'background 140ms ease, border-color 140ms ease' }}
    >
      <span style={{ position: 'absolute', top: 2, insetInlineStart: on ? 17 : 2, width: 15, height: 15, borderRadius: 8, background: on ? '#FFFFFF' : C.bright, transition: 'inset-inline-start 140ms ease' }} />
    </button>
  );
}

export function Button({ children, onClick, disabled, kind = 'secondary', icon, type = 'button', title }: {
  children?: React.ReactNode; onClick?: () => void; disabled?: boolean; kind?: 'primary' | 'secondary' | 'ghost' | 'danger';
  icon?: React.ReactNode; type?: 'button' | 'submit'; title?: string;
}) {
  const primary = kind === 'primary';
  return (
    <button
      type={type} data-styled data-rcp disabled={disabled} onClick={onClick} title={title} aria-label={title}
      className="connector-action-btn"
      style={{
        display: 'inline-flex', alignItems: 'center', justifyContent: 'center', gap: 6, height: 30, padding: children ? '0 13px' : '0 8px',
        borderRadius: 8, fontFamily: FONT, fontSize: 12.5, fontWeight: 500, cursor: disabled ? 'default' : 'pointer', opacity: disabled ? 0.5 : 1, whiteSpace: 'nowrap',
        ...paint(
          primary ? 'var(--G3-DM)' : kind === 'ghost' ? 'transparent' : C.pill,
          `1px solid ${primary || kind === 'ghost' ? 'transparent' : C.pillStroke}`,
          primary ? 'var(--surface-canvas)' : kind === 'danger' ? C.danger : C.bright,
        ),
      }}
    >
      {icon}{children}
    </button>
  );
}

export function Field({ label, hint, children, error }: { label: string; hint?: string; children: React.ReactNode; error?: string | null }) {
  return (
    <label style={{ display: 'flex', flexDirection: 'column', gap: 5, minWidth: 0 }}>
      <span style={{ ...t12, color: C.bright, fontWeight: 500 }}>{label}</span>
      {children}
      {error ? <span style={{ ...t12, color: C.danger }}>{error}</span> : hint ? <span style={t11}>{hint}</span> : null}
    </label>
  );
}

const inputBase: React.CSSProperties = {
  width: '100%', boxSizing: 'border-box', background: C.field, border: `1px solid ${C.stroke}`, borderRadius: 8,
  fontFamily: FONT, fontSize: 12.5, color: C.heading, outline: 'none', padding: '0 12px',
};

export const Input = React.forwardRef<HTMLInputElement, React.InputHTMLAttributes<HTMLInputElement>>(function Input(props, ref) {
  return <input ref={ref} {...props} style={{ ...inputBase, height: 34, ...props.style }} />;
});

export function TextArea(props: React.TextareaHTMLAttributes<HTMLTextAreaElement>) {
  return <textarea {...props} style={{ ...inputBase, padding: '8px 12px', lineHeight: '18px', resize: 'vertical', minHeight: 72, ...props.style }} />;
}

export function Segments<T extends string>({ value, options, onChange, label }: { value: T; options: { id: T; label: string; disabled?: boolean; hint?: string }[]; onChange: (v: T) => void; label: string }) {
  return (
    <div role="tablist" aria-label={label} style={{ display: 'inline-flex', flexWrap: 'wrap', maxWidth: '100%', boxSizing: 'border-box', gap: 4, padding: 4, borderRadius: 'var(--radius-md)', background: 'transparent', border: '1px solid var(--B6-DM)' }}>
      {options.map((o) => {
        const active = o.id === value;
        return (
          <button
            key={o.id} type="button" role="tab" aria-selected={active} data-styled data-rcp disabled={o.disabled} title={o.hint}
            onClick={() => onChange(o.id)}
            style={{ height: 28, padding: '0 12px', borderRadius: 8, cursor: o.disabled ? 'not-allowed' : 'pointer', opacity: o.disabled ? 0.45 : 1, ...paint(active ? 'var(--B5-DM)' : 'transparent', active ? `1px solid ${C.pillStroke}` : '1px solid transparent', active ? C.heading : C.dim), fontFamily: FONT, fontSize: 12.5, fontWeight: 500, whiteSpace: 'nowrap' }}
          >
            {o.label}
          </button>
        );
      })}
    </div>
  );
}

/** The section tabs: the same chips as the Settings panel (36px, 8px radius, 15px Geist, active = composer border). */
export function SectionTabs<T extends string>({ value, options, onChange, label }: { value: T; options: { id: T; label: string }[]; onChange: (v: T) => void; label: string }) {
  const ref = React.useRef<HTMLElement>(null);
  // A narrow panel scrolls the row; keep the chosen tab in view.
  React.useEffect(() => {
    ref.current?.querySelector<HTMLElement>('[aria-current="page"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  }, [value]);
  return (
    <nav ref={ref} aria-label={label} className="flex"
      style={{ gap: 4, flexWrap: 'nowrap', overflowX: 'auto', scrollbarWidth: 'none', padding: 4, margin: -4 }}>
      {options.map((o) => {
        const active = o.id === value;
        return (
          <button key={o.id} type="button" data-styled aria-current={active ? 'page' : undefined} onClick={() => onChange(o.id)}
            className={`cursor-pointer ewb-settings-nav-btn${active ? '' : ' ewb-settings-nav-item'}`}
            style={{
              display: 'flex', alignItems: 'center', justifyContent: 'center', height: 36, borderRadius: 8, padding: '0 14px',
              whiteSpace: 'nowrap', boxSizing: 'border-box', flexShrink: 0,
              backgroundColor: active ? 'var(--border-composer)' : 'transparent',
              border: `1px solid ${active ? 'var(--border-composer)' : 'transparent'}`,
              ['--ewb-tab-border' as string]: active ? 'var(--border-composer)' : 'transparent',
              transition: 'background-color 140ms ease, border-color 140ms ease, color 140ms ease',
            } as React.CSSProperties}>
            <span style={{ fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui', fontSize: 15, lineHeight: '20px', fontWeight: 500, color: active ? 'var(--text-muted)' : '#6E6E73', whiteSpace: 'nowrap', transition: 'color 140ms ease' }}>
              {o.label}
            </span>
          </button>
        );
      })}
    </nav>
  );
}

export function Stat({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 2, minWidth: 0, boxSizing: 'border-box', border: '1px solid var(--B6-DM)', borderRadius: 8, padding: '8px 10px' }}>
      <span style={{ ...t11, fontSize: 10, lineHeight: '13px', textTransform: 'uppercase', letterSpacing: 0.4, minHeight: 26 }}>{label}</span>
      <span style={{ fontFamily: FONT, fontSize: 16, lineHeight: '22px', fontWeight: 600, color: C.heading }}>{value}</span>
      {/* undefined, not 'visible': a hard-set visibility escapes a hidden keep-alive panel slot (rightPanelKeepAlive.test). */}
      <span style={{ ...t11, fontSize: 10, minHeight: 13, visibility: sub ? undefined : 'hidden' }}>{sub || '·'}</span>
    </div>
  );
}

export function Banner({ tone, children, action, floating }: { tone: Tone; children: React.ReactNode; action?: React.ReactNode; floating?: boolean }) {
  return (
    <div role={tone === 'danger' ? 'alert' : 'status'} style={{ display: 'flex', alignItems: 'center', gap: 12, justifyContent: 'space-between', padding: '10px 14px', borderRadius: 10, border: `1px solid ${C.stroke}`, borderInlineStart: `3px solid ${toneColor(tone)}`, background: C.card, ...(floating ? { boxShadow: '0 8px 24px rgba(0,0,0,.25)' } : null) }}>
      <span style={{ ...t13 }}>{children}</span>
      {action}
    </div>
  );
}

export function Skeleton({ h = 16, w = '100%' }: { h?: number; w?: number | string }) {
  return <div style={{ height: h, width: w, borderRadius: 6, background: C.pill, opacity: 0.6 }} />;
}

export function Empty({ title, sub, action }: { title: string; sub?: string; action?: React.ReactNode }) {
  return (
    <div style={{ display: 'flex', flexDirection: 'column', alignItems: 'center', textAlign: 'center', gap: 8, padding: '28px 12px' }}>
      <span style={{ ...t13, color: C.heading, fontWeight: 500 }}>{title}</span>
      {sub && <span style={{ ...t12, maxWidth: 380 }}>{sub}</span>}
      {action}
    </div>
  );
}

/** Tiny bar chart for the last 14 days. */
export function Spark({ values, color = C.info, label }: { values: number[]; color?: string; label: string }) {
  const max = Math.max(1, ...values);
  return (
    <div role="img" aria-label={label} style={{ display: 'flex', alignItems: 'flex-end', gap: 3, height: 40 }}>
      {values.map((v, i) => (
        <div key={i} title={String(v)} style={{ flex: 1, height: `${Math.max(6, (v / max) * 100)}%`, borderRadius: 2, background: v ? color : C.pill, opacity: v ? 0.85 : 1 }} />
      ))}
    </div>
  );
}

export function timeAgo(ts: string | number, now = Date.now()): { n: number; unit: 'now' | 'm' | 'h' | 'd' } {
  const ms = typeof ts === 'number' ? ts * 1000 : Date.parse(ts);
  const s = Math.max(0, Math.floor((now - ms) / 1000));
  if (s < 60) return { n: 0, unit: 'now' };
  if (s < 3600) return { n: Math.floor(s / 60), unit: 'm' };
  if (s < 86400) return { n: Math.floor(s / 3600), unit: 'h' };
  return { n: Math.floor(s / 86400), unit: 'd' };
}

export function usd(n: number): string {
  if (!n) return '$0';
  return n < 1 ? `$${n.toFixed(3)}` : `$${n.toFixed(2)}`;
}

/**
 * A themed dropdown. The browser's own select list is painted by the OS (white in dark mode) and
 * the page's resets strip its box and arrow, so this draws its own: a full-width field with a
 * visible edge and chevron, and a list that uses the panel's tokens. Keyboard: arrows, Enter, Esc.
 */
export function Dropdown<T extends string>({ value, options, onChange, label }: {
  value: T; options: { id: T; label: string }[]; onChange: (v: T) => void; label: string;
}) {
  const [open, setOpen] = React.useState(false);
  const [hot, setHot] = React.useState(0);
  const box = React.useRef<HTMLDivElement>(null);
  const cur = Math.max(0, options.findIndex((o) => o.id === value));
  React.useEffect(() => {
    if (!open) return;
    const away = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false); };
    document.addEventListener('mousedown', away);
    return () => document.removeEventListener('mousedown', away);
  }, [open]);
  const pick = (i: number) => { onChange(options[i].id); setOpen(false); };
  const onKey = (e: React.KeyboardEvent) => {
    if (e.key === 'Escape') { setOpen(false); return; }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (!open) { setHot(cur); setOpen(true); return; }
      setHot((h) => (h + (e.key === 'ArrowDown' ? 1 : options.length - 1)) % options.length);
    } else if ((e.key === 'Enter' || e.key === ' ') && open) { e.preventDefault(); pick(hot); }
  };
  return (
    <div ref={box} style={{ position: 'relative', width: '100%' }} onKeyDown={onKey}>
      <button type="button" data-styled data-rcp aria-label={label} aria-haspopup="listbox" aria-expanded={open}
        onClick={() => { setHot(cur); setOpen((o) => !o); }}
        style={{ ...paint(C.field, `1px solid ${C.edge}`, C.heading), width: '100%', height: 36, borderRadius: 8, padding: '0 12px', display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 8, cursor: 'pointer', fontFamily: FONT, fontSize: 13, textAlign: 'start' }}>
        <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{options[cur]?.label}</span>
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke={C.dim} strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden style={{ flexShrink: 0, transform: open ? 'rotate(180deg)' : undefined, transition: 'transform .15s' }}><path d="M6 9l6 6 6-6" /></svg>
      </button>
      {open && (
        <ul role="listbox" aria-label={label} style={{ position: 'absolute', zIndex: 20, insetInline: 0, top: 'calc(100% + 4px)', margin: 0, padding: 4, listStyle: 'none', borderRadius: 10, border: `1px solid ${C.edge}`, background: C.card, boxShadow: '0 8px 24px rgba(0,0,0,.35)', maxHeight: 240, overflowY: 'auto' }}>
          {options.map((o, i) => (
            <li key={o.id} role="option" aria-selected={o.id === value} onMouseEnter={() => setHot(i)} onMouseDown={(e) => { e.preventDefault(); pick(i); }}
              style={{ padding: '8px 10px', borderRadius: 7, cursor: 'pointer', fontFamily: FONT, fontSize: 13, color: C.heading, background: i === hot ? C.pill : 'transparent', fontWeight: o.id === value ? 600 : 400 }}>
              {o.label}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
