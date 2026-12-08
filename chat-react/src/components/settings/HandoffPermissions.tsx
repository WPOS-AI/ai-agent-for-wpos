/* ── Handoff permissions ─────────────────────────────────────────
   The panel switches and their sub-permissions, as one list of cards.

   Each panel is a card: icon tile, name, what it lets the client do, a
   status chip and its switch. A granted panel with sub-permissions folds
   open onto a recessed tray of the same switches, so the agency reads the
   panel first and the detail second rather than one long flat list.

   Kept plain on purpose: the switch is the only thing that turns green. An
   off panel or sub-permission is dimmed, and the chip says it in words.

   Switches flip on click, not on the server's answer. The parent's save drops
   a second request while one is in flight, so quick clicks used to vanish;
   here each flip shows at once (an overlay on the server map) and the
   patches go out one after another. When a patch settles its overlay is
   cleared, so a refused save springs back to the server's state on its own.
   `panels` stays the server's resolved map — nothing here decides a default. */

import * as React from 'react';
import { inlineX } from '../../utils/direction';
import {
  Monitor, GitBranch, Folder, Sparkles, BookOpen, Plug, Zap,
  LifeBuoy, Bug, Settings as SettingsIcon, Palette, ChevronDown,
  type LucideIcon,
} from 'lucide-react';
import {
  PANEL_CAPABILITIES,
  subPermissionsOf,
  type PanelKey,
} from '../../constants/panelCapabilities';
import { useT } from '../../i18n/react';

const PANEL_ICONS: Record<PanelKey, LucideIcon> = {
  preview: Monitor,
  'site-tree': GitBranch,
  library: Folder,
  skills: Sparkles,
  playbook: BookOpen,
  connectors: Plug,
  abilities: Zap,
  support: LifeBuoy,
  bug: Bug,
  settings: SettingsIcon,
  'branding-kit': Palette,
};

const GREEN = 'var(--accent-green)';

/* What the card says under the panel name. The registry's `capability`
   is phrased for the agent ("viewing, adding or editing skills"); the
   agency wants it as a sentence. Settings carries its own line because
   the one thing it never grants — the Handoff tab — needs saying. */
function describe(key: PanelKey, t: (key: string) => string): string {
  if (key === 'settings') return t('settingsSections.handoffPermissions.settingsDescription');
  const c = PANEL_CAPABILITIES[key].capability;
  return c.charAt(0).toUpperCase() + c.slice(1) + '.';
}

/* One switch for panels and sub-permissions alike — same size, same look. */
function Switch({
  checked,
  onChange,
  label,
}: {
  checked: boolean;
  onChange: (v: boolean) => void;
  label: string;
}) {
  const w = 40;
  const h = 24;
  const knob = h - 4;
  /* A div, like the Settings Toggle — not a <button>. WP admin's
     `button { background: none !important }` beats an inline fill, which left
     only the white knob on screen with no track behind it. */
  return (
    <div
      role="switch"
      tabIndex={0}
      aria-checked={checked}
      aria-label={label}
      onClick={(e) => { e.stopPropagation(); onChange(!checked); }}
      onKeyDown={(e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          e.stopPropagation();
          onChange(!checked);
        }
      }}
      className="relative shrink-0 cursor-pointer rounded-full focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
      style={{
        width: w,
        height: h,
        backgroundColor: checked ? GREEN : 'var(--border-composer)',
        outlineColor: GREEN,
        transition: 'background-color 180ms ease',
      }}
    >
      <span
        className="absolute rounded-full bg-white"
        style={{
          width: knob,
          height: knob,
          top: 2,
          insetInlineStart: 2,
          transform: checked ? `translateX(${inlineX(w - knob - 4)}px)` : 'translateX(0)',
          transition: 'transform 200ms cubic-bezier(0.3, 0.7, 0.4, 1)',
          boxShadow: '0 1px 2px rgba(0, 0, 0, 0.45)',
        }}
      />
    </div>
  );
}

/* Status chip — "Full access", "2 of 4", "Off". Neutral: the switch is the
   one thing that goes green; the chip says the state in words. */
function StatusChip({ tone, children }: { tone: 'on' | 'partial' | 'off'; children: React.ReactNode }) {
  return (
    <span
      className="font-medium shrink-0 inline-flex items-center"
      style={{
        gap: 4,
        fontFamily: 'var(--font-content)',
        fontSize: 12,
        lineHeight: '16px',
        padding: '2px 8px',
        borderRadius: 999,
        color: tone === 'off' ? 'var(--text-dim)' : 'var(--G2-DM)',
        border: '1px solid var(--B6-DM)',
        backgroundColor: 'var(--B3-DM)',
        whiteSpace: 'nowrap',
        transition: 'color 180ms ease, background-color 180ms ease, border-color 180ms ease',
      }}
    >

      {children}
    </span>
  );
}

function PanelCard({
  panelKey,
  panels,
  onPatch,
}: {
  panelKey: PanelKey;
  panels: Record<string, boolean>;
  onPatch: (patch: Record<string, boolean>) => void;
}) {
  const { t } = useT();
  const def = PANEL_CAPABILITIES[panelKey];
  const Icon = PANEL_ICONS[panelKey];
  const granted = panels[panelKey] !== false;
  const subs = subPermissionsOf(panelKey);
  const subsOn = subs.filter((s) => panels[s.key] !== false).length;
  const [open, setOpen] = React.useState(false);
  const expandable = granted && subs.length > 0;

  const tone: 'on' | 'partial' | 'off' = !granted
    ? 'off'
    : subs.length > 0 && subsOn < subs.length ? 'partial' : 'on';
  const chip = !granted
    ? t('settingsSections.handoffPermissions.chip.off')
    : subs.length === 0 || subsOn === subs.length
      ? t('settingsSections.handoffPermissions.chip.full')
      : t('settingsSections.handoffPermissions.chip.partial', { on: subsOn, total: subs.length });

  return (
    <div
      data-state={granted ? 'on' : 'off'}
      style={{
        borderRadius: 'var(--radius-md)',
        border: '1px solid var(--B6-DM)',
        backgroundColor: 'transparent',
        overflow: 'hidden',
        transition: 'border-color 180ms ease, background-color 180ms ease',
      }}
    >
      <div
        className={expandable ? 'cursor-pointer' : undefined}
        onClick={expandable ? () => setOpen((o) => !o) : undefined}
        style={{ display: 'flex', alignItems: 'center', gap: 14, padding: '14px 16px' }}
      >
        <span
          className="flex items-center justify-center shrink-0"
          style={{
            width: 36,
            height: 36,
            borderRadius: 10,
            backgroundColor: 'var(--B5-DM)',
            border: '1px solid var(--B6-DM)',
            color: granted ? 'var(--G3-DM)' : 'var(--text-dim)',
            transition: 'background-color 180ms ease, border-color 180ms ease, color 180ms ease',
          }}
        >
          <Icon size={17} strokeWidth={1.8} />
        </span>

        <div style={{ flex: 1, minWidth: 0, opacity: granted ? 1 : 0.7, transition: 'opacity 180ms ease' }}>
          <div className="flex items-center flex-wrap" style={{ gap: 8 }}>
            <span
              className="font-medium"
              style={{
                fontFamily: 'var(--font-content)',
                fontSize: 15,
                lineHeight: '19.5px',
                color: 'var(--G2-DM)',
              }}
            >
              {def.label}
            </span>
            <StatusChip tone={tone}>{chip}</StatusChip>
          </div>
          <span
            className="font-medium block"
            style={{
              fontFamily: 'var(--font-content)',
              fontSize: 13,
              lineHeight: '16px',
              color: 'var(--G1-DM)',
              marginTop: 3,
            }}
          >
            {describe(panelKey, t)}
          </span>
        </div>

        {expandable && (
          <ChevronDown
            size={16}
            aria-hidden
            className="shrink-0"
            style={{
              color: 'var(--text-dim)',
              transform: open ? 'rotate(180deg)' : 'none',
              transition: 'transform 200ms ease',
            }}
          />
        )}
        <Switch
          checked={granted}
          label={t('settingsSections.handoffPermissions.allowPanel', { panel: def.label })}
          onChange={(v) => {
            onPatch({ [panelKey]: v });
            // Granting a panel with detail opens it — the next thing the
            // agency wants is usually to narrow it.
            setOpen(v && subs.length > 0);
          }}
        />
      </div>

      {expandable && open && (
        <div
          style={{
            borderTop: '1px solid var(--B6-DM)',
            backgroundColor: 'var(--B3-DM)',
            paddingBlock: '4px 8px', paddingInline: '66px 16px',
          }}
        >
          {subs.map((sub, i) => {
            const on = panels[sub.key] !== false;
            return (
              <div
                key={sub.key}
                className="flex items-center"
                style={{
                  gap: 12,
                  padding: '10px 0',
                  borderTop: i === 0 ? 'none' : '1px dashed var(--B6-DM)',
                }}
              >
                <div style={{ flex: 1, minWidth: 0, opacity: on ? 1 : 0.65, transition: 'opacity 180ms ease' }}>
                  <span
                    className="font-medium block"
                    style={{
                      fontFamily: 'var(--font-content)',
                      fontSize: 14,
                      lineHeight: '18px',
                      color: 'var(--G2-DM)',
                    }}
                  >
                    {sub.label}
                  </span>
                  <span
                    className="font-medium block"
                    style={{
                      fontFamily: 'var(--font-content)',
                      fontSize: 12,
                      lineHeight: '15px',
                      color: 'var(--G1-DM)',
                      marginTop: 2,
                    }}
                  >
                    {sub.capability.charAt(0).toUpperCase() + sub.capability.slice(1) + '.'}
                  </span>
                  {sub.enforcementNote && (
                    <span
                      className="font-medium block"
                      style={{
                        fontFamily: 'var(--font-content)',
                        fontSize: 12,
                        lineHeight: '15px',
                        color: 'var(--text-dim)',
                        fontStyle: 'italic',
                        marginTop: 2,
                      }}
                    >
                      {sub.enforcementNote}
                    </span>
                  )}
                </div>
                <Switch
                  checked={on}
                  label={t('settingsSections.handoffPermissions.allowSub', { panel: def.label, sub: sub.label })}
                  onChange={(v) => onPatch({ [sub.key]: v })}
                />
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}

export function HandoffPermissions({
  keys,
  panels,
  onPatch,
}: {
  /** Panels to list, in order. */
  keys: PanelKey[];
  /** The server's resolved map — panels and sub-permissions. */
  panels: Record<string, boolean>;
  /** Persist a patch. Awaited so the next one waits its turn. */
  onPatch: (patch: Record<string, boolean>) => void | Promise<void>;
}) {
  const { t } = useT();
  /* Flips not yet confirmed by the server, drawn over `panels`. */
  const [pending, setPending] = React.useState<Record<string, boolean>>({});
  const queue = React.useRef<Promise<void>>(Promise.resolve());

  const send = React.useCallback(
    (patch: Record<string, boolean>) => {
      setPending((p) => ({ ...p, ...patch }));
      queue.current = queue.current
        .then(() => onPatch(patch))
        .catch(() => {})
        .then(() => {
          // Clear only what this patch set, and only if a later click hasn't
          // already moved the same key on again.
          setPending((p) => {
            const next = { ...p };
            for (const [k, v] of Object.entries(patch)) {
              if (next[k] === v) delete next[k];
            }
            return next;
          });
        });
    },
    [onPatch]
  );

  const effective = React.useMemo(() => ({ ...panels, ...pending }), [panels, pending]);
  const allowed = keys.filter((k) => effective[k] !== false).length;

  /* One PATCH for the whole list, so "Restrict all" is one write, one stamp
     bump and one reload for the client — not eleven. Sub-permissions are
     left as they are: they only matter under a granted panel, and keeping
     them means "Allow all" restores the agency's finer choices. */
  const setAll = (v: boolean) => send(Object.fromEntries(keys.map((k) => [k, v])));

  const linkStyle: React.CSSProperties = {
    fontFamily: 'var(--font-content)',
    fontSize: 13,
    lineHeight: '16px',
    color: 'var(--G2-DM)',
    background: 'none',
    border: 'none',
    padding: 0,
    cursor: 'pointer',
    textDecoration: 'underline',
    textUnderlineOffset: 3,
    textDecorationColor: 'var(--B6-DM)',
  };

  return (
    <div className="flex flex-col" style={{ gap: 8 }}>
      <div className="flex items-center" style={{ gap: 12, marginBottom: 2 }}>
        <span
          className="font-medium inline-flex items-center"
          style={{ gap: 6, fontFamily: 'var(--font-content)', fontSize: 13, color: 'var(--G1-DM)', flex: 1 }}
        >
          <span
            aria-hidden
            className="rounded-full"
            style={{ width: 7, height: 7, backgroundColor: allowed > 0 ? GREEN : 'var(--text-dim)' }}
          />
          {t('settingsSections.handoffPermissions.summary', { allowed, total: keys.length })}
        </span>
        <button type="button" className="font-medium" style={linkStyle} onClick={() => setAll(true)}>
          {t('settingsSections.handoffPermissions.allowAll')}
        </button>
        <button type="button" className="font-medium" style={linkStyle} onClick={() => setAll(false)}>
          {t('settingsSections.handoffPermissions.restrictAll')}
        </button>
      </div>
      {keys.map((k) => (
        <PanelCard key={k} panelKey={k} panels={effective} onPatch={send} />
      ))}
    </div>
  );
}
