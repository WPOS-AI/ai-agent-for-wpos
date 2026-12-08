/**
 * Settings REST API types — mirrors docs/settings-rest-contract.md.
 *
 * These types are the canonical client-side shape. Do NOT import from
 * `services/api.ts` here; types-first lets the API client and the React
 * panels share a contract without a circular dep.
 */

export type PreferredEditor = 'gutenberg' | 'elementor';
export type SecretKey = 'license' | 'figma' | 'woo_key' | 'woo_secret' | 'stitch' | 'figma_official' | 'monday' | 'shutterstock';
/** DELETE /secrets/{key} also accepts 'woo' which clears both halves atomically. */
export type DeletableSecretKey = SecretKey | 'woo';
export type ValidatableKey = 'license' | 'figma' | 'woo' | 'stitch' | 'figma_official' | 'monday' | 'shutterstock';
export type UsagePeriod = 'this_month' | 'last_month' | 'all_time';

export interface LicenseStatus {
  configured: boolean;
  valid: boolean;
  masked: string;
  /** The key in full, for reveal + copy. '' when the caller is behind an
   *  active handover — the client is usually an admin of their own site, so
   *  the capability check is not the boundary. Older PHP omits it. */
  key?: string;
  plan: string | null;
  plan_name: string | null;
  credits_remaining: number | null;
  credits_used: number | null;
}

export interface FigmaStatus {
  configured: boolean;
  masked: string;
}

export interface WooStatus {
  key_configured: boolean;
  secret_configured: boolean;
  key_masked: string;
  secret_masked: string;
  /** WooCommerce active on this site. Absent from older plugins: treat as installed. */
  installed?: boolean;
}

export interface GoogleStatus {
  connected: boolean;
  email: string | null;
}

export interface JotformStatus {
  connected: boolean;
  username: string | null;
  /** Space-separated list of scopes the user granted at consent time, e.g. "readOnly full". */
  scopes_granted: string | null;
}

export interface StitchStatus {
  configured: boolean;
  masked: string;
}

export interface FigmaOfficialStatus {
  configured: boolean;
  masked: string;
  /** Live check against Figma's /v1/me (5-min cached server-side).
   *  true = token still works · false = expired or revoked, show Reconnect ·
   *  null/undefined = couldn't verify (account-level key, or Figma
   *  unreachable) — treat as connected rather than accusing the user. */
  valid?: boolean | null;
  /** Why `valid` is false/null: 'invalid_token' | 'unreachable' | 'api_error'. */
  reason?: string | null;
  /** Figma account the token belongs to, when the probe could read it. */
  user_email?: string | null;
}

/** 'auto' follows the WordPress admin language. */
export type TextDirectionPreference = 'auto' | 'ltr' | 'rtl';

export interface SettingsSnapshot {
  enabled: boolean;
  api_url?: string;
  /** False on a production build — the Settings UI hides the API URL control. */
  api_url_editable: boolean;
  preferred_editor: PreferredEditor;
  /** Optional so a newer SPA tolerates an older PHP snapshot without it. */
  elementor_active?: boolean;
  analytics_enabled: boolean;
  /** Delete all WPOS data when the plugin is deleted. Optional so a newer SPA tolerates an older PHP snapshot. */
  remove_data_on_uninstall?: boolean;
  /** Announce published URLs to IndexNow (opt-in). Optional so a newer SPA tolerates an older PHP snapshot. */
  seo_indexnow_enabled?: boolean;
  /** Allow SVG uploads (sanitised) in WordPress's own uploaders. Optional so a newer SPA tolerates an older PHP snapshot. */
  svg_uploads_enabled?: boolean;
  /** Settings → Language, per user. Optional so a newer SPA tolerates an older PHP snapshot. */
  text_direction?: TextDirectionPreference;
  /** WordPress admin language's direction, what 'auto' resolves to. */
  wp_text_direction?: 'ltr' | 'rtl';
  /** Settings → Language, per user: 'auto' (the WordPress language) or a code. */
  ui_language?: string;
  /** The WordPress user locale ('ar', 'fr_FR'…), what an 'auto' language means. */
  wp_locale?: string;
  license: LicenseStatus;
  figma: FigmaStatus;
  woo: WooStatus;
  google: GoogleStatus;
  jotform: JotformStatus;
  /** Optional so a newer SPA tolerates an older PHP snapshot without it. */
  stitch?: StitchStatus;
  /** Optional so a newer SPA tolerates an older PHP snapshot without it. */
  figma_official?: FigmaOfficialStatus;
  /** Optional so a newer SPA tolerates an older PHP snapshot without it. */
  monday?: { configured: boolean; masked?: string };
  shutterstock?: { configured: boolean; masked?: string };
  preview_page_id: number;
  is_handoff_mode: boolean;
  dev_mode: boolean;
  site_id: string;
  site_url: string;
  version: string;
}

export interface SettingsPatch {
  enabled?: boolean;
  preferred_editor?: PreferredEditor;
  analytics_enabled?: boolean;
  remove_data_on_uninstall?: boolean;
  seo_indexnow_enabled?: boolean;
  svg_uploads_enabled?: boolean;
  text_direction?: TextDirectionPreference;
  ui_language?: string;
  api_url?: string;
}

export interface SetSecretResult {
  saved: boolean;
  validated: boolean;
  meta?:
    | { user_email?: string }
    | { store_url?: string }
    | { plan?: string; plan_name?: string; credits?: { balance: number; used: number } | null }
    | { pair_incomplete?: true }
    | { message?: string }
    | null;
}

export interface DeleteSecretResult {
  deleted: true;
  key: DeletableSecretKey;
  warning?: string;
  message?: string;
}

export interface ValidateResult {
  valid: boolean;
  message: string;
  meta?:
    | { user_email?: string }
    | { store_url?: string }
    | { plan?: string | null; plan_name?: string | null; credits?: { balance: number; used: number } | null }
    | null;
}

export interface ValidateWooValue {
  consumer_key: string;
  consumer_secret: string;
}

export interface HandoffState {
  /** The site's stored state, independent of any unlock session. */
  mode: boolean;
  /**
   * True when this admin is only past the lock screen because they entered the
   * handoff password. It admits this page load and no other — a reload or a new
   * tab returns to the lock screen — and the site stays handed over throughout.
   * Optional so a newer SPA tolerates an older PHP snapshot without it.
   */
  unlocked?: boolean;
  agency_name: string;
  show_widgets: boolean;
  show_snippets: boolean;
  /** Off by default — unlike widgets/snippets. Hiding chat is the point of handoff. */
  show_chat: boolean;
  /** http(s) only; '' when unset. Replaces the WPOS mark in admin chrome. */
  logo_url: string;
  /** '#RGB' or '#RRGGBB'; '' when unset. Server rejects anything else. */
  primary_color: string;
  has_password: boolean;
  /**
   * Resolved visibility for every gateable right-panel surface, as
   * `{ [panelKey]: visible }`. Always the full map even though the server
   * stores only overrides, so the UI never has to know the defaults.
   * Optional so a newer SPA tolerates an older PHP snapshot without it.
   */
  panels?: Record<string, boolean>;
  /**
   * Where "forgot password" reset links are delivered, redacted to
   * `ag****@ex****.com`. Optional so a newer SPA tolerates an older PHP
   * snapshot without it.
   */
  recovery_email_masked?: string;
}

export interface HandoffEnableInput {
  /**
   * Omit to re-enable with the password already stored on the site (the hash
   * survives a disable). Required only when no password is on file — the
   * server rejects that case, since it would leave handoff undisableable.
   */
  password?: string;
  agency_name?: string;
  show_widgets?: boolean;
  show_snippets?: boolean;
  show_chat?: boolean;
  logo_url?: string;
  primary_color?: string;
}

export interface HandoffPatchInput {
  agency_name?: string;
  show_widgets?: boolean;
  show_snippets?: boolean;
  show_chat?: boolean;
  logo_url?: string;
  primary_color?: string;
  /**
   * Per-panel visibility. Partial by design — send only the switch that moved.
   * The server merges rather than replaces, so a whole-map write is never
   * needed and would blank every other decision.
   */
  panels?: Partial<Record<string, boolean>>;
}

export interface PreviewPageSummary {
  id: number;
  title: string;
  edit_url: string;
  view_url: string;
}

export interface ElementorPagesResponse {
  elementor_active: boolean;
  pages: Array<{ id: number; title: string }>;
}

export interface NativeWidgetsState {
  enabled: boolean;
  elementor_ready: boolean;
  can_change: boolean;
  message: string | null;
}

export interface IntegrationStatus {
  license: {
    valid: boolean;
    plan: string | null;
    plan_name: string | null;
    credits: { balance: number | null; used: number | null } | null;
  };
  backend: {
    healthy: boolean;
    latency_ms: number | null;
    uptime?: number | null;
    message?: string;
  };
  mcp: {
    configured: boolean;
    synced_at: number;
    status: string;
  };
  figma: { configured: boolean; valid: boolean | null };
  woo: { configured: boolean; valid: boolean | null };
  google: GoogleStatus;
  jotform: JotformStatus;
  stitch?: { configured: boolean; valid: boolean | null };
  monday?: { configured: boolean; valid: boolean | null };
  shutterstock?: { configured: boolean; valid: boolean | null };
}

export interface SystemInfo {
  version: string;
  php_version: string;
  wp_version: string;
  ssl: boolean;
  locale: string;
  multisite: boolean;
  elementor: { active: boolean; version: string | null };
}

export interface UsageDailyRow {
  date: string;
  messages: number;
  credits: number;
  widgets: number;
  tokens: number;
  cost_usd: number;
}

export interface UsageResponse {
  period: UsagePeriod;
  summary: {
    messages: number;
    credits: number;
    widgets: number;
    tokens: number;
    cost_usd: number;
  };
  daily: UsageDailyRow[];
}

export interface LogoutResponse {
  logged_out: true;
  redirect_url: string;
}
