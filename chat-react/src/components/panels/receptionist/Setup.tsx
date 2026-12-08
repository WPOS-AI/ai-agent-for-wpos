/* ── First run: three steps to a live receptionist ────────────────
   1. What should it do (template)   2. Make it yours (name, colour,
   greeting, with the live widget beside it)   3. Who pays for the AI.
   "Go live" creates it, shows it on the site and reads every page. */

import * as React from 'react';
import { Check, GraduationCap, Headphones, Inbox, MessageCircleQuestion, Sparkles, X } from 'lucide-react';
import { receptionistApi, errorText, type Provider, type ReceptionistState, type SupplyMode, type Template } from '../../../services/receptionistApi';
import { useT } from '../../../i18n/react';
import { WidgetPreview } from './WidgetPreview';
import { ModelCombobox } from './ModelCombobox';
import { Banner, Button, C, Card, Field, FONT, Input, Segments, t11, t12, t13, t15, paint } from './ui';

const TEMPLATES: { id: Template; icon: React.ReactNode }[] = [
  { id: 'receptionist', icon: <Headphones size={18} /> },
  { id: 'tutor', icon: <GraduationCap size={18} /> },
  { id: 'leads', icon: <Inbox size={18} /> },
  { id: 'faq', icon: <MessageCircleQuestion size={18} /> },
  { id: 'custom', icon: <Sparkles size={18} /> },
];

const PROVIDER_LABEL: Partial<Record<Provider, string>> = { anthropic: 'Anthropic', openai: 'OpenAI', google: 'Google Gemini', openrouter: 'OpenRouter' };
const KEY_PLACEHOLDER: Partial<Record<Provider, string>> = { anthropic: 'sk-ant-…', openai: 'sk-…', google: 'AIza…', openrouter: 'sk-or-…' };

const SWATCHES = ['#3b5bdb', '#0c8599', '#2f9e44', '#e8590c', '#c2255c', '#7048e8', '#212529'];

/** isNew: adding another assistant next to the existing ones (it starts hidden-safe: same flow). */
export function Setup({ state, onDone, isNew = false, onCancel }: { state: ReceptionistState; onDone: (s: ReceptionistState) => void; isNew?: boolean; onCancel?: () => void }) {
  const { t } = useT();
  const [step, setStep] = React.useState(1);
  const [template, setTemplate] = React.useState<Template>('receptionist');
  const [name, setName] = React.useState('');
  const [business, setBusiness] = React.useState(state.site_name);
  const [color, setColor] = React.useState(SWATCHES[0]);
  const [greeting, setGreeting] = React.useState('');
  // Two choices: WPOS credits (WPOS's own AI, paid in credits) or the owner's own key.
  const [supply, setSupply] = React.useState<SupplyMode>('wpos');
  const [provider, setProvider] = React.useState<Provider>('anthropic');
  const [apiKey, setApiKey] = React.useState('');
  const [model, setModel] = React.useState('');
  // Each step runs once: a retry after a failure must neither create a second agent nor re-check an already stored key.
  const created = React.useRef<ReceptionistState | null>(null);
  const keySaved = React.useRef(false);
  const byokAllowed = !!state.keys?.byok_allowed;
  const providers = (state.keys?.providers ?? ['anthropic', 'openai', 'google', 'openrouter']).filter((p): p is Provider => p !== 'elevenlabs');
  const verified = state.keys?.verified_models?.[provider]?.fast ?? [];
  const keyReady = supply !== 'byok' || (apiKey.trim().length >= 16 && !!(model.trim() || verified[0]));
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const defaultGreeting = t(`receptionist.template.${template}.greeting`);
  const defaultName = t('receptionist.setup.defaultName');

  const goLive = async () => {
    setBusy(true);
    setError(null);
    try {
      // Own key first: it belongs to the site, not to an agent, so it can be tested and stored before the agent
      // exists. A key that does not work stops here, and no agent is ever created (or shown on the site) on it.
      if (supply === 'byok' && !keySaved.current) {
        await receptionistApi.saveKey({ provider, api_key: apiKey.trim(), fast_model: model.trim() || verified[0] || '', scope: 'site' });
        keySaved.current = true;
      }
      if (!created.current) {
        created.current = await receptionistApi.setup({
          template, name: name.trim() || defaultName, business_name: business.trim(), accent_color: color,
          greeting: greeting.trim() || defaultGreeting, supply_mode: supply, ...(isNew ? { new: true } : {}),
        });
      }
      onDone(created.current);
    } catch (e) {
      setError(errorText(e, t('receptionist.error.generic')));
      setBusy(false);
    }
  };

  const steps = [t('receptionist.setup.step1'), t('receptionist.setup.step2'), t('receptionist.setup.step3')];

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
      <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
        <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
          <span style={{ flex: 1, fontFamily: FONT, fontSize: 18, lineHeight: '24px', fontWeight: 600, color: C.heading }}>{t(isNew ? 'receptionist.setup.titleNew' : 'receptionist.setup.title')}</span>
          {onCancel && <Button kind="ghost" onClick={onCancel} title={t('receptionist.discard')} icon={<X size={16} />} />}
        </div>
        <span style={{ ...t13, color: C.dim, maxWidth: 560 }}>{t('receptionist.setup.subtitle')}</span>
      </div>

      <ol aria-label={t('receptionist.setup.progress')} style={{ display: 'flex', gap: 8, listStyle: 'none', margin: 0, padding: 0 }}>
        {steps.map((label, i) => {
          const n = i + 1;
          const done = n < step;
          const active = n === step;
          return (
            <li key={label} aria-current={active ? 'step' : undefined} style={{ flex: 1, display: 'flex', alignItems: 'center', gap: 8, padding: '8px 10px', borderRadius: 10, border: `1px solid ${active ? C.edge : C.stroke}`, background: active ? C.card : 'transparent' }}>
              <span style={{ width: 20, height: 20, borderRadius: 10, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', fontFamily: FONT, fontSize: 11, background: done ? C.ok : C.pill, color: done ? '#fff' : C.bright }}>{done ? <Check size={12} /> : n}</span>
              <span style={{ ...t12, color: active ? C.heading : C.dim }}>{label}</span>
            </li>
          );
        })}
      </ol>

      {error && <Banner tone="danger">{error}</Banner>}

      {step === 1 && (
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 10 }}>
          {TEMPLATES.map((tp) => {
            const on = tp.id === template;
            return (
              <button key={tp.id} type="button" data-styled data-rcp aria-pressed={on} onClick={() => setTemplate(tp.id)}
                style={{ textAlign: 'start', cursor: 'pointer', padding: 16, borderRadius: 12, ...paint(on ? C.card : 'transparent', `1px solid ${on ? C.edge : C.stroke}`, C.bright), display: 'flex', flexDirection: 'column', gap: 8 }}>
                <span style={{ color: on ? C.heading : C.dim, display: 'flex' }}>{tp.icon}</span>
                <span style={t15}>{t(`receptionist.template.${tp.id}`)}</span>
                <span style={t12}>{t(`receptionist.template.${tp.id}.help`)}</span>
              </button>
            );
          })}
        </div>
      )}

      {step === 2 && (
        <div style={{ display: 'flex', gap: 24, flexWrap: 'wrap', alignItems: 'flex-start' }}>
          <div style={{ flex: '1 1 260px', display: 'flex', flexDirection: 'column', gap: 14 }}>
            <Field label={t('receptionist.field.name')} hint={t('receptionist.field.nameHint')}>
              <Input value={name} maxLength={80} placeholder={defaultName} onChange={(e) => setName(e.target.value)} />
            </Field>
            <Field label={t('receptionist.field.business')}>
              <Input value={business} maxLength={120} onChange={(e) => setBusiness(e.target.value)} />
            </Field>
            <Field label={t('receptionist.field.greeting')}>
              <Input value={greeting} maxLength={300} placeholder={defaultGreeting} onChange={(e) => setGreeting(e.target.value)} />
            </Field>
            <Field label={t('receptionist.field.color')}>
              <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                {SWATCHES.map((s) => (
                  <button key={s} type="button" data-styled data-rcp aria-label={s} aria-pressed={s === color} onClick={() => setColor(s)}
                    style={{ width: 26, height: 26, borderRadius: 13, cursor: 'pointer', ...paint(s, s === color ? `2px solid ${C.heading}` : '2px solid transparent', '#fff'), boxShadow: s === color ? `0 0 0 2px ${C.canvas} inset` : 'none' }} />
                ))}
                <input type="color" aria-label={t('receptionist.field.customColor')} value={color} onChange={(e) => setColor(e.target.value)} style={{ width: 30, height: 26, border: 0, background: 'transparent', cursor: 'pointer', padding: 0 }} />
              </div>
            </Field>
          </div>
          <WidgetPreview name={name || defaultName} color={color} greeting={greeting || defaultGreeting} />
        </div>
      )}

      {step === 3 && (
        <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
          {(['wpos', 'byok'] as SupplyMode[]).map((m) => {
            const on = m === supply;
            return (
              <button key={m} type="button" data-styled data-rcp aria-pressed={on} disabled={m === 'byok' && !byokAllowed} title={m === 'byok' && !byokAllowed ? t('receptionist.ai.paidOnly') : undefined} onClick={() => setSupply(m)}
                style={{ textAlign: 'start', cursor: 'pointer', padding: '14px 16px', borderRadius: 12, ...paint(on ? C.card : 'transparent', `1px solid ${on ? C.edge : C.stroke}`, C.bright), display: 'flex', gap: 12, alignItems: 'flex-start' }}>
                <span style={{ marginTop: 2, width: 16, height: 16, borderRadius: 8, border: `2px solid ${on ? C.heading : C.dim}`, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0 }}>
                  {on && <span style={{ width: 7, height: 7, borderRadius: 4, background: C.heading }} />}
                </span>
                <span style={{ display: 'flex', flexDirection: 'column', gap: 3 }}>
                  <span style={t15}>{t(`receptionist.supply.${m}`)}</span>
                  <span style={t12}>{t(`receptionist.supply.${m}.help`)}</span>
                </span>
              </button>
            );
          })}
          {supply === 'byok' && (
            <Card pad={14} style={{ gap: 10 }}>
              <Segments<Provider> label={t('receptionist.keys.provider')} value={provider} onChange={(p) => { setProvider(p); setModel(''); }} options={providers.map((p) => ({ id: p, label: PROVIDER_LABEL[p] ?? p }))} />
              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))', gap: 10 }}>
                <Field label={t('receptionist.keys.key')}>
                  <Input data-ph-mask="" type="password" autoComplete="off" value={apiKey} placeholder={KEY_PLACEHOLDER[provider] ?? ''} onChange={(e) => setApiKey(e.target.value)} />
                </Field>
                <Field label={t('receptionist.keys.model')}>
                  <ModelCombobox value={model} options={verified} placeholder={verified[0] ?? ''} onChange={setModel} />
                </Field>
              </div>
              <span style={t11}>{t('receptionist.keys.help')}</span>
            </Card>
          )}
          <span style={t12}>{t('receptionist.setup.supplyLater')}</span>
        </div>
      )}

      <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
        <Button kind="ghost" onClick={() => setStep((s) => Math.max(1, s - 1))} disabled={step === 1 || busy}>{t('receptionist.setup.back')}</Button>
        {step < 3
          ? <Button kind="primary" onClick={() => setStep((s) => s + 1)}>{t('receptionist.setup.next')}</Button>
          : <Button kind="primary" onClick={goLive} disabled={busy || !keyReady}>{busy ? t('receptionist.setup.creating') : t('receptionist.setup.goLive')}</Button>}
      </div>

      <Card pad={14} style={{ gap: 6 }}>
        <span style={{ ...t12, color: C.bright, fontWeight: 500 }}>{t('receptionist.setup.askAiTitle')}</span>
        <span style={t12}>{t('receptionist.setup.askAi')}</span>
      </Card>
    </div>
  );
}
