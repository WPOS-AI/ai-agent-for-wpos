/* ── Settings primitives ──────────────────────────────────────────
   The card-row chrome every Settings tab is built from. Lifted out of
   SettingsPanel.tsx so tabs that live in their own file (AgentsContent)
   can share them without importing the 6,000-line panel. */

import * as React from 'react';
import { inlineX } from '../../utils/direction';
import { cn } from '../../utils/cn';

/* ── Settings Card ──────────────────────────────────────────────────
   V1 chrome — mirrors ConnectorRow exactly (SettingsPanel.tsx:2992)
   so Preferences / Handoff / Account / Usage read as a "list of
   objects" that matches the Connectors tab.
     - Border:  1px var(--B6-DM), hover lifts to var(--border-input)
     - Radius:  var(--radius-md) (10px)
     - Row layout (default): minHeight 79, padding 12px 20px, items-center
     - Stack layout: minHeight 79, padding 18px 20px, flex-col for cards that grow */
export function SettingsCard({
  children,
  layout = 'row',
  className,
  style,
}: {
  children: React.ReactNode;
  layout?: 'row' | 'stack';
  className?: string;
  style?: React.CSSProperties;
}) {
  const isRow = layout === 'row';
  return (
    <div
      className={cn(
        'flex transition-colors hover:border-[var(--border-input)]',
        isRow ? 'items-center justify-between' : 'flex-col',
        className,
      )}
      style={{
        width: '100%',
        minHeight: 79,
        borderRadius: 'var(--radius-md)',
        border: '1px solid var(--B6-DM)',
        padding: isRow ? '12px 20px' : '18px 20px',
        justifyContent: isRow ? undefined : 'center',
        boxSizing: 'border-box',
        backgroundColor: 'transparent',
        ...style,
      }}
    >
      {children}
    </div>
  );
}

/* ── Settings Row Title — title 15px Medium G2-DM + subtitle 13px
   Medium G1-DM. Mirrors ConnectorRow's name/description typography so
   every card-row's left block reads identically across tabs. */
export function SettingsRowTitle({ title, subtitle }: { title: string; subtitle?: string }) {
  return (
    <div className="flex flex-col" style={{ minWidth: 0, flex: 1 }}>
      <span
        className="font-medium"
        style={{
          fontFamily: 'var(--font-content)',
          fontSize: 15,
          lineHeight: '19.5px',
          color: 'var(--G2-DM)',
        }}
      >
        {title}
      </span>
      {subtitle && (
        <span
          className="font-medium"
          style={{
            fontFamily: 'var(--font-content)',
            fontSize: 13,
            lineHeight: '16px',
            color: 'var(--G1-DM)',
            marginTop: 3,
          }}
        >
          {subtitle}
        </span>
      )}
    </div>
  );
}

export function SettingsRow({
  title,
  subtitle,
  children,
}: {
  title: string;
  subtitle?: string;
  children: React.ReactNode;
}) {
  return (
    <SettingsCard layout="row">
      <SettingsRowTitle title={title} subtitle={subtitle} />
      <div className="shrink-0" style={{ marginInlineStart: 16 }}>{children}</div>
    </SettingsCard>
  );
}

/* ── Segmented control — V1 chrome at card-row scale.
   Outer var(--B1_5-DM) trough, var(--B5-DM) active pill, 13px Medium
   labels (G3-DM active / text-dim inactive). Fits inside a 79px card
   without crowding the title/subtitle block. Width defaults to 320
   but accepts overrides for two-option pills. */
export function SettingsSegmented<T extends string>({
  options,
  value,
  onChange,
  width = 320,
  ariaLabel,
}: {
  /* `disabled` options stay visible but can't be picked; `hint` is their
     tooltip (e.g. "Elementor is not installed"). */
  options: ReadonlyArray<{ id: T; label: string; disabled?: boolean; hint?: string }>;
  value: T;
  onChange: (v: T) => void;
  width?: number | string;
  ariaLabel?: string;
}) {
  return (
    <div
      role="group"
      aria-label={ariaLabel}
      className="flex items-center"
      style={{
        width,
        height: 40,
        // Recessed track: B3-DM surface + B6-DM hairline, matching the
        // design system (right-panel / tasks surface) instead of the
        // near-black B1_5-DM that read as a flat black box on the B5 card.
        background: 'var(--B3-DM)',
        border: '1px solid var(--B6-DM)',
        borderRadius: 8,
        padding: 3,
        gap: 0,
        boxSizing: 'border-box',
      }}
    >
      {options.map((opt) => {
        const active = opt.id === value;
        const pick = () => { if (!opt.disabled) onChange(opt.id); };
        return (
          <div
            key={opt.id}
            role="button"
            tabIndex={0}
            aria-pressed={active}
            aria-disabled={opt.disabled || undefined}
            title={opt.hint}
            onClick={pick}
            onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } }}
            className={cn(
              'flex-1 flex items-center justify-center transition-colors',
              opt.disabled ? 'cursor-not-allowed opacity-50' : 'cursor-pointer',
              active ? 'bg-[var(--G3-DM)]' : !opt.disabled && 'hover:bg-[var(--segment-hover)]',
            )}
            // Active pill: filled with the strong text colour (G3-DM, dark in
            // light mode and light in dark mode) so the selected option is
            // unmistakable; a thin border alone was too faint to read.
            style={{ height: 34, borderRadius: 6, border: active ? '1px solid var(--B6-DM)' : '1px solid transparent', boxSizing: 'border-box' }}
          >
            <span
              className="font-medium"
              style={{
                fontFamily: 'var(--font-content)',
                fontSize: 13,
                color: active ? 'var(--surface-canvas)' : 'var(--text-dim)',
                whiteSpace: 'nowrap',
              }}
            >
              {opt.label}
            </span>
          </div>
        );
      })}
    </div>
  );
}

/* ── Settings status badge — single label that mirrors the Connector
   "Connected" treatment: just a colored label, no surrounding pill.
   For Settings rows that need a small "On / Off / Active / Inactive"
   indicator next to the title block. */
export function SettingsStatusBadge({ on, label }: { on: boolean; label: string }) {
  return (
    <span
      className="font-medium"
      style={{
        fontFamily: 'var(--font-content)',
        fontSize: 13,
        lineHeight: '16px',
        color: on ? 'var(--accent-green)' : 'var(--text-dim)',
        transition: 'color 140ms ease',
      }}
    >
      {label}
    </span>
  );
}

/* ── Input box — V1 chrome for single-line text/password fields.
   Bg var(--B5-DM), 1px var(--B6-DM) border that lifts to
   var(--border-input) on hover/focus. Used inside SettingsCard
   stack layouts (License key, Agency name, API URL, password
   fields). The class is applied so focus-within can drive the
   border without inline mouse handlers. */
export function SettingsInputBox({
  children,
  full = true,
}: {
  children: React.ReactNode;
  full?: boolean;
}) {
  return (
    <div
      className="flex items-center transition-colors"
      style={{
        width: full ? '100%' : undefined,
        height: 40,
        padding: '0 14px',
        borderRadius: 8,
        backgroundColor: 'var(--B5-DM)',
        border: '1px solid var(--B6-DM)',
      }}
    >
      {children}
    </div>
  );
}

/* ── Toggle switch — same chrome as the Preferences toggles in SettingsPanel.
   A <div role="switch"> (not a <button>) to dodge WordPress's button resets. */
export function SettingsToggle({
  checked,
  onChange,
  label,
  disabled = false,
}: {
  checked: boolean;
  onChange: (v: boolean) => void;
  label: string;
  disabled?: boolean;
}) {
  const flip = () => { if (!disabled) onChange(!checked); };
  return (
    <div
      role="switch"
      aria-checked={checked}
      aria-label={label}
      aria-disabled={disabled}
      tabIndex={disabled ? -1 : 0}
      onClick={flip}
      onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); flip(); } }}
      className="relative shrink-0 rounded-full transition-colors"
      style={{
        width: 38,
        height: 22,
        cursor: disabled ? 'not-allowed' : 'pointer',
        opacity: disabled ? 0.5 : 1,
        backgroundColor: checked ? 'var(--accent-green)' : 'var(--border-composer)',
      }}
    >
      <div
        className="absolute rounded-full bg-white transition-transform"
        style={{
          width: 18,
          height: 18,
          top: 2,
          insetInlineStart: 2,
          transform: checked ? `translateX(${inlineX(16)}px)` : 'translateX(0)',
          boxShadow: '0 1px 2px rgba(0, 0, 0, 0.45)',
        }}
      />
    </div>
  );
}
