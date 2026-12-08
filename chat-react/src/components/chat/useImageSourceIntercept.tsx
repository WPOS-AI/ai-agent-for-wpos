import * as React from 'react';
import { createPortal } from 'react-dom';
import { useT } from '../../i18n/react';
import { useMemberPermissions } from '../../hooks/useMemberPermissions';
import type { Question } from './QuestionBlock';
import { ShutterstockPickerModal } from './ShutterstockPickerModal';
import { shutterstockApi, type ShutterstockImportedItem } from '../../services/shutterstockApi';
import {
  IMAGE_SOURCE_HEADER,
  WEB_IMAGES_ANSWER,
  buildShutterstockAnswer,
  canonicalizeImageSourceQuestion,
  classifyOption,
  clearImageSourcePref,
  findOption,
  getImageSourcePref,
  isImageSourceQuestion,
  isWebDisclaimerRemembered,
  parseSuggestedQuery,
  setImageSourcePref,
  type ImageSourceChoice,
} from '../../utils/imageSource';

type Payload = Record<string, string | string[]>;

type Overlay =
  | { kind: 'picker'; query: string }
  | { kind: 'disclaimer' }
  | null;

interface Options {
  questions: Question[];
  answered: boolean;
  /** Opens Connectors on the Shutterstock row. */
  onConnect?: () => void;
}

const CONNECT_LABEL = 'Connect Shutterstock';

/**
 * Behaviour of the "Image source" question, layered onto QuestionBlock:
 *  - the agent always offers "Shutterstock"; when the connector is not
 *    connected that option is shown as "Connect Shutterstock" and opens the
 *    Connectors panel instead of the picker (nothing is submitted);
 *  - Shutterstock opens the picker and answers with licensed Media Library IDs;
 *  - Free web images needs the disclaimer accepted first;
 *  - "Always use this source" remembers the choice and auto-answers next time.
 * Every other question passes through untouched (`active` is false).
 */
export function useImageSourceIntercept({ questions: rawQuestions, answered, onConnect }: Options) {
  const { t } = useT();
  // Presentation only: unknown ('') counts as allowed, only an explicit '0' hides (the plugin route refuses anyway).
  const canImport = useMemberPermissions().canConnectConnectors !== '0';
  const active = isImageSourceQuestion(rawQuestions);
  const questions = React.useMemo(
    () => (active ? rawQuestions.map(canonicalizeImageSourceQuestion) : rawQuestions),
    [rawQuestions, active],
  );
  const [connected, setConnected] = React.useState<boolean | null>(null);
  const [always, setAlways] = React.useState(false);
  const [pref, setPref] = React.useState<ImageSourceChoice | null>(() => (active ? getImageSourcePref() : null));
  const [overlay, setOverlay] = React.useState<Overlay>(null);
  const resolver = React.useRef<((v: unknown) => void) | null>(null);

  React.useEffect(() => {
    if (!active || answered) return;
    let cancelled = false;
    shutterstockApi.status()
      .then((s) => { if (!cancelled) setConnected(!!s.connected); })
      .catch(() => { /* unknown: keep the agent's label; the picker reports the error */ });
    return () => { cancelled = true; };
  }, [active, answered]);

  /** The questions as displayed: "Shutterstock" becomes "Connect Shutterstock" when not connected. */
  const displayQuestions = React.useMemo(() => {
    if (!active) return questions;
    return questions.map((q) => ({
      ...q,
      // QuestionBlock shows an option's description INSTEAD of its label, so
      // fold the label in (and keep the agent's "query: ..." hint out of sight).
      options: q.options.filter((o) => canImport || (classifyOption(o.label) !== 'shutterstock' && classifyOption(o.label) !== 'connect')).map((o) => {
        const kind = classifyOption(o.label);
        const notConnected = kind === 'shutterstock' && connected === false;
        const label = notConnected ? CONNECT_LABEL : o.label;
        const hint = (o.description || '').trim();
        const showHint = hint && kind !== null && kind !== 'shutterstock' && kind !== 'connect';
        return kind === null ? o : { ...o, label, description: showHint ? `${label} - ${hint}` : label };
      }),
    }));
  }, [questions, active, connected, canImport]);

  const ask = <T,>(next: Overlay): Promise<T | null> => new Promise((resolve) => {
    resolver.current = resolve as (v: unknown) => void;
    setOverlay(next);
  });
  const settle = (value: unknown) => {
    const r = resolver.current;
    resolver.current = null;
    setOverlay(null);
    r?.(value);
  };

  const remember = (choice: ImageSourceChoice, webAccepted = false) => {
    if (!always) return;
    setImageSourcePref(choice, { webDisclaimerAccepted: webAccepted });
    setPref(choice);
  };

  /**
   * Runs between "user picked an answer" and "answer is sent".
   * Resolves the payload to send, or null to send nothing (question stays open).
   */
  const intercept = async (payload: Payload): Promise<Payload | null> => {
    const q = questions[0];
    const key = q.header || IMAGE_SOURCE_HEADER;
    if (Array.isArray(payload._auto) && payload._auto.includes(key)) return payload; // agent decides
    const raw = payload[key];
    const value = Array.isArray(raw) ? raw[0] : raw;
    const kind = classifyOption(String(value || ''));

    if (!canImport && (kind === 'connect' || kind === 'shutterstock')) return null;

    if (kind === 'connect') { onConnect?.(); return null; }

    if (kind === 'shutterstock') {
      let isConnected = true;
      try { isConnected = !!(await shutterstockApi.status()).connected; } catch { /* picker will surface the error */ }
      if (!isConnected) { setConnected(false); onConnect?.(); return null; }
      const items = await ask<ShutterstockImportedItem[]>({ kind: 'picker', query: parseSuggestedQuery(findOption(q, 'shutterstock')) });
      if (!items || !items.length) return null;
      remember('shutterstock');
      return { ...payload, [key]: buildShutterstockAnswer(items.map((i) => i.attachmentId)) };
    }

    if (kind === 'web') {
      if (!isWebDisclaimerRemembered()) {
        const ok = await ask<boolean>({ kind: 'disclaimer' });
        if (!ok) return null;
      }
      remember('web', true);
      return { ...payload, [key]: WEB_IMAGES_ANSWER };
    }

    if (kind === 'ai') remember('ai');
    return payload;
  };

  /** The option label to auto-answer with when a preference is stored. */
  const autoLabel = React.useMemo(() => {
    if (!active || answered || !pref) return null;
    if (pref === 'shutterstock' && (connected === false || !canImport)) return null; // nothing to pick from: leave the question to the user
    const opt = findOption(questions[0], pref);
    return opt ? opt.label : null;
  }, [active, answered, pref, questions, connected, canImport]);

  const modals = overlay && createPortal(
    overlay.kind === 'picker' ? (
      <ShutterstockPickerModal
        initialQuery={overlay.query}
        onConfirm={(items) => settle(items)}
        onCancel={() => settle(null)}
        onConnect={() => { settle(null); onConnect?.(); }}
      />
    ) : (
      <div
        role="dialog"
        aria-modal="true"
        aria-label={t('imageSource.disclaimer.title')}
        style={{ position: 'fixed', inset: 0, zIndex: 100000, background: 'rgba(0,0,0,0.55)', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 16 }}
      >
        <div style={{ width: 'min(440px, 100%)', padding: 20, borderRadius: 12, background: 'var(--surface-canvas, #1a1a1a)', border: '1px solid var(--border-composer)', color: 'var(--text-body)', fontFamily: 'var(--font-content)' }}>
          <strong style={{ display: 'block', marginBottom: 8 }}>{t('imageSource.disclaimer.title')}</strong>
          <p style={{ margin: '0 0 16px', fontSize: 14, lineHeight: '20px' }}>{t('imageSource.disclaimer.text')}</p>
          <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}>
            <button type="button" onClick={() => settle(false)} style={{ padding: '6px 16px', borderRadius: 6, border: 0, cursor: 'pointer', background: 'var(--surface-hover)', color: 'var(--text-muted)' }}>
              {t('imageSource.disclaimer.cancel')}
            </button>
            <button type="button" onClick={() => settle(true)} style={{ padding: '6px 16px', borderRadius: 6, border: 0, cursor: 'pointer', fontWeight: 600, background: 'var(--btn-primary-bg)', color: 'var(--btn-primary-text)' }}>
              {t('imageSource.disclaimer.accept')}
            </button>
          </div>
        </div>
      </div>
    ),
    document.body,
  );

  const footer = active && !answered ? (
    <div style={{ display: 'flex', alignItems: 'center', gap: 12, paddingTop: 10, paddingInlineStart: 8, fontSize: 12, color: 'var(--text-placeholder)', fontFamily: 'var(--font-content)' }}>
      <label style={{ display: 'inline-flex', alignItems: 'center', gap: 6, cursor: 'pointer' }}>
        <input type="checkbox" checked={always} onChange={(e) => setAlways(e.target.checked)} />
        {t('imageSource.alwaysUse')}
      </label>
      {pref && (
        <button
          type="button"
          onClick={() => { clearImageSourcePref(); setPref(null); }}
          style={{ background: 'transparent', border: 0, padding: 0, cursor: 'pointer', textDecoration: 'underline', color: 'inherit' }}
        >
          {t('imageSource.reset')}
        </button>
      )}
    </div>
  ) : null;

  return { active, questions: displayQuestions, intercept, autoLabel, modals, footer };
}
