import { useEffect, useRef, useState } from 'react';
import { useT } from '../i18n/react';
import { onboardingStyles as styles } from './LicenseOnboarding';

/**
 * EMAIL + CODE SIGN-IN — the first screen a new install shows.
 *
 * One field: an email. Send code → the email carries a 6-digit code → type it
 * → this site is connected and the chat opens. No password, no licence key, no
 * plan picker, no trip to app.wpos.ai. A new address gets a WPOS account
 * silently; a known one is signed in and this site is added to it. The backend
 * decides which and never says (spec/wporg-free/EMAIL-CODE-ONBOARDING.md).
 *
 * Nothing leaves this site until the user has typed an address and clicked
 * Send (WordPress.org guideline 7). The PHP side (Chat/EmailLoginApi.php)
 * stores the connection exactly as a pasted licence key would.
 *
 * The licence-key screen is one click away for people who have a key, move a
 * site, or are a workspace member with their own key.
 */

const TERMS_URL = 'https://wpos.ai/legal/terms-of-service/';
const PRIVACY_URL = 'https://wpos.ai/legal/privacy-policy/';
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
const CODE_LENGTH = 6;
const DEFAULT_RESEND_SECONDS = 60;
/** Remembered across a reload so a refresh on the code step does not lose it. */
const PENDING_KEY = 'wpos-email-login-pending';

type Step = 'email' | 'code' | 'connecting';

interface Answer {
  ok: boolean;
  status: number;
  data: Record<string, unknown>;
}

async function postJson(path: string, body: Record<string, unknown>): Promise<Answer> {
  const config = window.wposConfig ?? window.wpchatNext;
  const restUrl = config?.restUrl;
  const nonce = config?.nonce;
  if (!restUrl || !nonce) return { ok: false, status: 0, data: { code: 'config' } };
  const opts: RequestInit = {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
    body: JSON.stringify(body),
  };
  let res: Response;
  try {
    res = await fetch(`${restUrl}${path}`, opts);
    /* Stale rewrite rules (#1171): the ?rest_route= form needs none. */
    if (res.status === 404 && config?.restUrlFallback) {
      res = await fetch(`${config.restUrlFallback}${path}`, opts);
    }
  } catch {
    return { ok: false, status: 0, data: { code: 'network' } };
  }
  let data: Record<string, unknown> = {};
  try {
    data = (await res.json()) as Record<string, unknown>;
  } catch {
    data = { code: 'not_json' };
  }
  return { ok: res.ok, status: res.status, data };
}

export function EmailCodeOnboarding({ onUseLicenseKey }: { onUseLicenseKey: () => void }) {
  const { t } = useT();
  const initialPending = (() => {
    try { return sessionStorage.getItem(PENDING_KEY) || ''; } catch { return ''; }
  })();
  const [step, setStep] = useState<Step>(initialPending ? 'code' : 'email');
  const [email, setEmail] = useState(initialPending);
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [info, setInfo] = useState('');
  const [cooldown, setCooldown] = useState(0);
  const emailRef = useRef<HTMLInputElement>(null);
  const codeRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    (step === 'email' ? emailRef : codeRef).current?.focus();
  }, [step]);

  useEffect(() => {
    if (cooldown <= 0) return undefined;
    const timer = window.setTimeout(() => setCooldown((n) => n - 1), 1000);
    return () => window.clearTimeout(timer);
  }, [cooldown]);

  /** The sentence for a refusal: the server's own when it sent one. */
  const describe = (a: Answer): string => {
    const c = String(a.data.code || '');
    const server = typeof a.data.message === 'string' ? a.data.message : '';
    if (c === 'network') return t('emailLogin.error.network');
    if (c === 'config') return t('licence.error.config');
    if (c === 'not_json') return t('licence.error.notJson', { status: a.status });
    if (c === 'code_incorrect' && typeof a.data.attemptsLeft === 'number') {
      return t('emailLogin.error.wrongCode', { count: a.data.attemptsLeft });
    }
    if (c === 'code_expired') return t('emailLogin.error.expired');
    if (c === 'too_many_attempts') return t('emailLogin.error.tooManyAttempts');
    if ((c === 'rate_limited' || c === 'resend_too_soon') && typeof a.data.retryAfter === 'number') {
      return t('emailLogin.error.rateLimited', { seconds: a.data.retryAfter });
    }
    return server || t('emailLogin.error.generic');
  };

  const trimmedEmail = email.trim();
  const emailLooksValid = EMAIL_RE.test(trimmedEmail);

  const sendCode = async (resend = false) => {
    if (busy) return;
    if (!emailLooksValid) {
      setError(t('emailLogin.error.invalidEmail'));
      emailRef.current?.focus();
      return;
    }
    setBusy(true);
    setError('');
    setInfo('');
    const a = await postJson('/email-login/send', { email: trimmedEmail });
    setBusy(false);
    if (a.ok && a.data.sent) {
      try { sessionStorage.setItem(PENDING_KEY, trimmedEmail); } catch { /* private mode */ }
      setCooldown(typeof a.data.resendAfterSeconds === 'number' ? a.data.resendAfterSeconds : DEFAULT_RESEND_SECONDS);
      setCode('');
      setStep('code');
      if (resend) setInfo(t('emailLogin.resent'));
      return;
    }
    if (typeof a.data.retryAfter === 'number') setCooldown(a.data.retryAfter);
    setError(describe(a));
  };

  const verify = async (value: string) => {
    if (busy) return;
    const digits = value.replace(/\D/g, '');
    if (digits.length !== CODE_LENGTH) {
      setError(t('emailLogin.error.codeLength'));
      codeRef.current?.focus();
      return;
    }
    setBusy(true);
    setError('');
    setInfo('');
    setStep('connecting');
    const a = await postJson('/email-login/verify', { email: trimmedEmail, code: digits });
    if (a.ok && a.data.valid) {
      /* Same exit as the licence screen: the page has to be rendered again so
         PHP mints a connection token for the licence it has just stored. */
      try {
        sessionStorage.removeItem(PENDING_KEY);
        sessionStorage.removeItem('ewb-license-invalid');
        sessionStorage.removeItem('ewb-license-deliberate');
      } catch { /* ignore */ }
      window.location.reload();
      return;
    }
    setBusy(false);
    setStep('code');
    const c = String(a.data.code || '');
    if (c === 'too_many_attempts' || c === 'code_expired') setCode('');
    setError(describe(a));
  };

  const changeEmail = () => {
    try { sessionStorage.removeItem(PENDING_KEY); } catch { /* ignore */ }
    setStep('email');
    setCode('');
    setError('');
    setInfo('');
    setCooldown(0);
  };

  const onCodeChange = (raw: string) => {
    const digits = raw.replace(/\D/g, '').slice(0, CODE_LENGTH);
    setCode(digits);
    if (error) setError('');
    // Pasted or typed the last digit: go, no extra click.
    if (digits.length === CODE_LENGTH && !busy) void verify(digits);
  };

  const legal = t('emailLogin.legal', { terms: '{terms}', privacy: '{privacy}' })
    .split(/(\{terms\}|\{privacy\})/)
    .map((part, i) => {
      if (part === '{terms}') {
        return <a key={i} href={TERMS_URL} target="_blank" rel="noopener noreferrer" style={styles.helpLink}>{t('emailLogin.terms')}</a>;
      }
      if (part === '{privacy}') {
        return <a key={i} href={PRIVACY_URL} target="_blank" rel="noopener noreferrer" style={styles.helpLink}>{t('emailLogin.privacy')}</a>;
      }
      return <span key={i}>{part}</span>;
    });

  const onCodeStep = step === 'code' || step === 'connecting';
  const buttonActive = onCodeStep ? code.length === CODE_LENGTH : emailLooksValid;

  return (
    <div className="thin-scrollbar" style={styles.container} data-email-login="">
      <div style={styles.content}>
        <h1 style={styles.title}>
          {onCodeStep ? t('emailLogin.title.code') : t('emailLogin.title.email')}
        </h1>
        <p style={styles.subtitle}>
          {onCodeStep ? t('emailLogin.subtitle.code', { email: trimmedEmail }) : t('emailLogin.subtitle.email')}
        </p>

        <form
          style={{ width: '100%' }}
          onSubmit={(e) => {
            e.preventDefault();
            if (onCodeStep) void verify(code);
            else void sendCode();
          }}
          noValidate
        >
          <div style={styles.inputWrapper}>
            {onCodeStep ? (
              <input
                ref={codeRef}
                key="code"
                type="text"
                inputMode="numeric"
                autoComplete="one-time-code"
                pattern="[0-9]*"
                maxLength={CODE_LENGTH + 4}
                value={code}
                onChange={(e) => onCodeChange(e.target.value)}
                placeholder="000000"
                aria-label={t('emailLogin.codeLabel')}
                disabled={busy}
                dir="ltr"
                data-onboarding-input=""
                data-email-login-code=""
                style={{
                  ...styles.input,
                  textAlign: 'center',
                  letterSpacing: '0.5em',
                  fontSize: 22,
                  opacity: busy ? 0.5 : 1,
                }}
              />
            ) : (
              <input
                ref={emailRef}
                key="email"
                type="email"
                inputMode="email"
                autoComplete="email"
                value={email}
                onChange={(e) => {
                  setEmail(e.target.value);
                  if (error) setError('');
                }}
                placeholder={t('emailLogin.emailPlaceholder')}
                aria-label={t('emailLogin.emailLabel')}
                disabled={busy}
                autoCapitalize="off"
                spellCheck={false}
                dir="ltr"
                data-onboarding-input=""
                data-email-login-email=""
                style={{ ...styles.input, opacity: busy ? 0.5 : 1 }}
              />
            )}
          </div>

          <button
            type="submit"
            disabled={busy}
            data-onboarding-btn=""
            data-email-login-submit=""
            data-active={buttonActive ? 'true' : 'false'}
            data-styled
            style={{ ...styles.button, opacity: busy ? 0.7 : 1, cursor: busy ? 'not-allowed' : 'pointer' }}
          >
            {busy && <span data-onboarding-btn-spinner="" style={styles.buttonSpinner} aria-hidden="true" />}
            {step === 'connecting'
              ? t('emailLogin.button.connecting')
              : onCodeStep
              ? (busy ? t('emailLogin.button.verifying') : t('emailLogin.button.verify'))
              : (busy ? t('emailLogin.button.sending') : t('emailLogin.button.send'))}
          </button>
        </form>

        <div style={{ minHeight: 40, marginTop: 12, width: '100%' }}>
          {error && (
            <p role="alert" data-email-login-error="" style={{ ...styles.note, color: '#FF7262', WebkitLineClamp: 3 }}>
              {error}
            </p>
          )}
          {!error && info && (
            <p role="status" style={styles.note}>{info}</p>
          )}
        </div>

        {onCodeStep && (
          <div style={{ display: 'flex', gap: 20, justifyContent: 'center', flexWrap: 'wrap' }}>
            <button
              type="button"
              data-styled
              data-email-login-resend=""
              onClick={() => void sendCode(true)}
              disabled={busy || cooldown > 0}
              style={{ ...styles.backLink, marginTop: 0, cursor: busy || cooldown > 0 ? 'default' : 'pointer', opacity: cooldown > 0 ? 0.6 : 1 }}
            >
              {cooldown > 0 ? t('emailLogin.resendIn', { seconds: cooldown }) : t('emailLogin.resend')}
            </button>
            <button
              type="button"
              data-styled
              data-email-login-change=""
              onClick={changeEmail}
              disabled={busy}
              style={{ ...styles.backLink, marginTop: 0 }}
            >
              {t('emailLogin.differentEmail')}
            </button>
          </div>
        )}

        {!onCodeStep && (
          <p style={{ ...styles.helpText, fontSize: 13 }} data-email-login-legal="">
            {legal}
          </p>
        )}

        {!busy && (
          <button
            type="button"
            data-styled
            data-email-login-use-key=""
            onClick={onUseLicenseKey}
            style={styles.backLink}
          >
            {t('emailLogin.useLicenseKey')}
          </button>
        )}
      </div>
    </div>
  );
}
