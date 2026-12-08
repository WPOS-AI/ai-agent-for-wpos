import * as React from 'react';
import * as ReactDOM from 'react-dom';
import { Gift, Sparkles, X } from 'lucide-react';
import { runsOnOwnKey } from '../../utils/agentSupply';
import { useChat } from '../../context/ChatContext';
import { REFERRAL_COPY, canSeeReferrals } from '../../constants/referral';
import { useOpenReferrals } from '../../hooks/useOpenReferrals';
import { useMemberPermissions } from '../../hooks/useMemberPermissions';
import { useT } from '../../i18n/react';

// Add-ons / buy-credits destination (dashboardUrl) — same target as the credit-warning CTA.
import { dashboardUrl } from '../../utils/dashboardUrl';

/**
 * Blocking modal shown when the account's credits hit zero. Dims + blurs the
 * whole chat behind it (matching PermissionModal) and offers a single "Buy
 * credits" action. Self-contained: reads `credits` from ChatContext and only
 * renders when exhausted. Dismissible (X / backdrop) so the user can still read
 * their chat — the persistent inline "Credits exhausted" banner keeps nudging.
 */
export function CreditsExhaustedModal() {
  const { credits, creditsExhaustedNonce, agentSupply } = useChat();
  const memberPerms = useMemberPermissions();
  const { t } = useT();
  const [dismissed, setDismissed] = React.useState(false);
  // Opens Settings → Referrals behind the modal, then gets out of its way.
  const openReferrals = useOpenReferrals(React.useCallback(() => setDismissed(true), []));

  /* Who is looking at this, and may they act on it.
   *
   * Only the owner — or a member the owner has trusted with the plan, which is
   * exactly what the 'plan.view' grant says — can buy credits. Everyone else
   * was being shown a button that led to a billing page refusing them, which
   * turns "you are out of credits" into a dead end. They get the name of the
   * person to ask instead.
   *
   * Strings, because wp_localize_script drops booleans: '' means the plugin has
   * no cached licence response yet, and an unknown viewer keeps the button —
   * the behaviour before this existed. Only a definite '0' withholds it. */
  const cfg = window.wposConfig ?? window.wpchatNext;
  const canBuy = cfg?.canBuyCredits !== '0';
  const role = cfg?.memberRole || '';

  /* Who to ask, by rank. An operator's first port of call is the manager who
     gave them their budget; a manager's is the owner. Named by role rather
     than by email on purpose — the licence response carries no addresses, and
     inventing one here would be worse than saying "your agency manager". */
  const askMessage = role === 'operator'
    ? t('modals.creditsExhausted.askManagerOrOwner')
    : t('modals.creditsExhausted.askOwner');

  // A workspace on its own AI provider key isn't spending credits on turns.
  const exhausted = !!credits && credits.credits <= 0 && !runsOnOwnKey(agentSupply);

  // Re-show the modal if credits drop to zero again after a top-up cycle.
  React.useEffect(() => {
    if (!exhausted) setDismissed(false);
  }, [exhausted]);

  // Re-open after dismissal whenever the backend reports out-of-credits again —
  // e.g. the user closes the modal, sends another message, and the send is
  // rejected for no credits. The nonce bumps on each such event.
  React.useEffect(() => {
    if (creditsExhaustedNonce > 0) setDismissed(false);
  }, [creditsExhaustedNonce]);

  // P3 (a11y): focus the primary CTA on mount and close on Escape. Mirrors the
  // X button (sets `dismissed`) so Escape behaves like the only close affordance.
  const buyBtnRef = React.useRef<HTMLButtonElement>(null);
  const open = exhausted && !dismissed;
  React.useEffect(() => {
    if (!open) return;
    buyBtnRef.current?.focus();
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') setDismissed(true);
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open]);

  if (!exhausted || dismissed) return null;

  const buyCredits = () => {
    window.open(dashboardUrl('/dashboard/plan/addon'), '_blank', 'noopener');
  };

  // Portal into #wpos-chat-root (falling back to <body> if it's somehow
  // missing) with a very high z-index so the backdrop covers the whole command
  // center — including the chat's own conversations sidebar and top bar, which
  // otherwise render above a z-50 modal mounted inside the app shell and poke
  // through the dim (their bright icons/colors showed over the backdrop).
  // #wpos-chat-root is itself `position: fixed` and already scoped to
  // exclude the real WP admin bar/left menu (see ReactChatPage.php), so an
  // `absolute inset-0` child fills exactly that area instead of the full
  // browser viewport.
  const portalTarget = document.getElementById('wpos-chat-root') ?? document.body;
  return ReactDOM.createPortal(
    <div
      className="absolute inset-0 flex items-center justify-center"
      style={{ fontFamily: 'var(--font-geist)', zIndex: 100000 }}
    >
      {/* Backdrop — lighter dim so the chat behind stays visible, blur kept
          strong for the frosted look. No click-to-dismiss: closing is only via
          the X button (or buying credits), so an accidental outside click
          doesn't drop the modal. */}
      <div
        className="absolute inset-0"
        style={{ background: 'var(--fill_X6P9E9)', backdropFilter: 'blur(2px)' }}
      />

      {/* Card — design-system surface: B5-DM (var(--surface-composer)) + B6-DM (#222) hairline.
          Centered layout: icon on top, then title/message/CTA all centered. */}
      {/* P3 (a11y): labelled modal dialog. */}
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="credits-exhausted-title"
        className="relative w-full mx-4 text-center"
        style={{
          maxWidth: 400,
          background: 'var(--surface-composer)',
          border: '1px solid var(--border-composer)',
          borderRadius: 16,
          padding: '32px 28px 28px',
        }}
      >
        {/* Close (X) — top-right */}
        <button
          type="button"
          data-styled
          onClick={() => setDismissed(true)}
          aria-label={t('common.close')}
          className="absolute flex items-center justify-center transition-colors text-[#797979] hover:text-[var(--text-body)]"
          style={{ top: 14, insetInlineEnd: 14, width: 28, height: 28, borderRadius: 8, background: 'transparent', border: 'none', cursor: 'pointer' }}
        >
          <X size={18} />
        </button>

        {/* Title — centered, Geist (design-system UI font) */}
        <h3 id="credits-exhausted-title" style={{ fontFamily: 'var(--font-geist)', fontSize: 20, fontWeight: 600, lineHeight: '28px', color: 'var(--text-body)', marginBottom: 8 }}>
          {t('modals.creditsExhausted.title')}
        </h3>

        {/* Message — centered, Geist. Says what to DO, and that differs by who
            is reading it: buy some, or ask the person who can. */}
        <p style={{ fontFamily: 'var(--font-geist)', fontSize: 14, lineHeight: '21px', color: 'var(--G2-DM)', marginBottom: 22 }}>
          {canBuy
            ? t('modals.creditsExhausted.canBuyMessage')
            : askMessage}
        </p>

        {/* Primary action — Buy credits. Colors are inline (not Tailwind bg/
            text classes) because WP admin's button reset forces
            `background:none` + `color:inherit` on buttons, which strips a
            class-based fill — inline styles win as a fallback, but
            data-add-credits-btn + the matching globals.css rule (same
            !important-keyed pattern as the onboarding Activate button) is
            what actually wins against WP-admin's native button:focus style,
            which the auto-focus-on-mount below would otherwise expose as a
            stray blue outline. */}
        {/* Withheld from anyone who cannot buy, rather than shown disabled: a
            greyed button invites a click and then explains nothing, and the
            sentence above has already given them the actual next step. */}
        {canBuy && (
          <button
            ref={buyBtnRef}
            type="button"
            data-styled
            data-add-credits-btn=""
            onClick={buyCredits}
            className="flex items-center justify-center gap-2 w-full transition-opacity hover:opacity-90"
            style={{ height: 44, borderRadius: 10, fontFamily: 'var(--font-geist)', fontSize: 15, fontWeight: 600, border: 'none', cursor: 'pointer', background: '#D9D9D9', color: '#171717' }}
          >
            <Sparkles size={17} color="#171717" />
            {t('modals.creditsExhausted.addCredits')}
          </button>
        )}

        {/* Secondary — referral. The reward is paid to the account, so it
            is shown only to someone who can top it up AND owns the referral
            link (canSeeReferrals — the same gate as the rail card; a manager
            with plan.view can buy but the link is the owner's). Worded as "earn", not "free": it needs someone else to
            sign up and pay. Outline treatment (data-referral-btn in
            globals.css) keeps it clearly below the primary CTA. */}
        {canBuy && canSeeReferrals(memberPerms) && (
          <button
            type="button"
            data-styled
            data-referral-btn=""
            onClick={openReferrals}
            className="flex items-center justify-center gap-2 w-full transition-colors"
            style={{ marginTop: 10, height: 40, borderRadius: 10, fontFamily: 'var(--font-geist)', fontSize: 13, fontWeight: 500, border: '1px solid var(--border-composer)', cursor: 'pointer', background: 'transparent', color: 'var(--text-body)' }}
          >
            <Gift size={15} strokeWidth={1.6} style={{ color: 'var(--text-muted)' }} />
            <span style={{ color: 'var(--text-body)' }}>{REFERRAL_COPY.exhaustedAction}</span>
          </button>
        )}
      </div>
    </div>,
    portalTarget,
  );
}
