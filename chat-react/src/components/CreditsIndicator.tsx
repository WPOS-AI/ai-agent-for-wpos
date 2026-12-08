import * as React from 'react';
import { useChat } from '../context/ChatContext';
import { CreditsIcon } from './icons/CreditsIcon';
import { useT } from '../i18n/react';
import { runsOnOwnKey, runsOnOwnPlan, supplyProviderLabelKey } from '../utils/agentSupply';

/**
 * Top-right credits readout — Figma node 304:654.
 * stars-01 icon (15×15) + Geist Medium 13/16 in #797979.
 *
 * Sourced from useChat().credits.credits, hydrated by the WS `credits_info`
 * event on connect and kept fresh by `credit_consumed` / `credits_deducted`
 * / `credits_reconciled` / `credit_refunded`.
 *
 * When the workspace runs on its own AI provider key (`agentSupply.mode ===
 * 'byok'`), turns don't spend credits, so it names the key instead.
 */
export function CreditsIndicator(props: React.HTMLAttributes<HTMLDivElement>) {
  const { t } = useT();
  const { credits, agentSupply } = useChat();
  const { style, ...rest } = props;
  const ownKey = runsOnOwnKey(agentSupply);
  const ownPlan = runsOnOwnPlan(agentSupply);
  const provider = ownKey ? t(supplyProviderLabelKey(agentSupply?.kind)) : '';
  const title = ownPlan
    ? t('shell.credits.ownPlanTitle')
    : ownKey
      ? t('shell.credits.ownKeyTitle', { provider })
    : credits ? t('shell.credits.remainingCount', { credits: credits.credits }) : t('shell.credits.title');
  return (
    <div
      title={title}
      aria-label={ownKey ? title : t('shell.credits.remaining')}
      data-supply={ownPlan ? 'subscription' : ownKey ? 'byok' : undefined}
      {...rest}
      style={{
        display: 'inline-flex',
        alignItems: 'center',
        gap: 6,
        color: '#797979',
        ...style,
      }}
    >
      <CreditsIcon size={15} />
      <span
        style={{
          fontFamily: 'Geist, Inter Tight, ui-sans-serif, system-ui',
          fontWeight: 500,
          fontSize: 13,
          lineHeight: '16px',
        }}
      >
        {ownPlan
          ? t('shell.credits.ownPlan')
          : ownKey
            ? t('shell.credits.ownKey', { provider })
          : typeof credits?.credits === 'number' ? credits.credits.toLocaleString() : '—'}
      </span>
    </div>
  );
}
