/* ── Voice: visitors talk to the agent and hear it answer ─────────────────────────
   On/off, the ElevenLabs key (only the owner adds it), a voice library with
   previews, and how the voice sounds. The call itself runs in the site widget
   (assets/site-agents/voice.js); the backend docs are docs/site-agents-voice.md. */

import * as React from 'react';
import { ExternalLink, Mic, Pause, Play, Search } from 'lucide-react';
import { receptionistApi, errorText, type ReceptionistState, type VoiceInfo, type VoiceSettings } from '../../../services/receptionistApi';
import { useT } from '../../../i18n/react';
import { Banner, Button, C, Card, CardHead, Field, Input, Pill, Segments, Skeleton, Switch, TextArea, t11, t12, t13, paint, safeHref } from './ui';

// The shape of an ElevenLabs key, not words to translate.
const KEY_HINT = 'sk_…';

const DEFAULTS: VoiceSettings = {
  enabled: false, voice_id: 'EXAVITQu4vr4xnSDxMaL', voice_name: 'Sarah', quality: 'expressive', speed: 1, stability: 0.5,
  language: '', button_label: 'Talk', spoken_greeting: '',
};
const LANGUAGES = ['', 'en', 'es', 'fr', 'de', 'it', 'pt', 'nl', 'pl', 'ar', 'hi', 'ur', 'zh', 'ja', 'ko', 'tr', 'sv'];

type Run = (fn: () => Promise<ReceptionistState>, done?: string) => Promise<void>;

export function VoiceSection({ state, busy, run, adopt }: {
  state: ReceptionistState; busy: boolean; run: Run; adopt: (s: ReceptionistState, keepDraft?: boolean) => void;
}) {
  const { t } = useT();
  const agent = state.agent!;
  const saved: VoiceSettings = { ...DEFAULTS, ...(agent.voice || {}) };
  const [draft, setDraft] = React.useState<VoiceSettings>(saved);
  React.useEffect(() => { setDraft({ ...DEFAULTS, ...(agent.voice || {}) }); }, [agent.id, JSON.stringify(agent.voice || {})]); // eslint-disable-line react-hooks/exhaustive-deps
  const voiceKey = state.keys?.keys.find((k) => k.provider === 'elevenlabs') || null;
  const [voices, setVoices] = React.useState<VoiceInfo[] | null>(null);
  const [voicesError, setVoicesError] = React.useState<string | null>(null);
  const [query, setQuery] = React.useState('');
  const [gender, setGender] = React.useState<'all' | 'female' | 'male'>('all');
  const [playing, setPlaying] = React.useState<string | null>(null);
  const audio = React.useRef<HTMLAudioElement | null>(null);

  const loadVoices = React.useCallback(() => {
    setVoicesError(null);
    receptionistApi.voices().then((r) => setVoices(r.voices)).catch((e) => { setVoices([]); setVoicesError(errorText(e, t('receptionist.voice.voicesError'))); });
  }, [t]);
  React.useEffect(() => { loadVoices(); }, [loadVoices, voiceKey?.id]);
  React.useEffect(() => () => { audio.current?.pause(); }, []);

  const dirty = JSON.stringify(draft) !== JSON.stringify(saved);
  const set = (patch: Partial<VoiceSettings>) => setDraft((d) => ({ ...d, ...patch }));
  // A quick change (on/off, Use) saves only itself: unsaved style edits stay a draft.
  const save = (patch?: Partial<VoiceSettings>) => run(() => receptionistApi.update({ voice: patch || draft }), t('receptionist.saved'));

  const preview = (v: VoiceInfo) => {
    const url = safeHref(v.preview_url);
    if (!url) return;
    if (playing === v.voice_id) { audio.current?.pause(); setPlaying(null); return; }
    audio.current?.pause();
    const a = new Audio(url);
    audio.current = a;
    a.onended = () => setPlaying(null);
    void a.play().then(() => setPlaying(v.voice_id)).catch(() => setPlaying(null));
  };

  const q = query.trim().toLowerCase();
  const shown = (voices || [])
    .filter((v) => gender === 'all' || v.gender === gender)
    .filter((v) => !q || `${v.name} ${v.description} ${v.accent} ${v.use_case}`.toLowerCase().includes(q))
    .slice(0, 60);
  const canTalk = !!voiceKey || !!(voices && voices.length);
  const tryUrl = safeHref(state.site_url) ? `${String(state.site_url).replace(/\/$/, '')}/?wpos_talk=1` : undefined;

  return (
    <>
      <Card>
        <CardHead title={t('receptionist.voice.title')} sub={t('receptionist.voice.sub')}
          right={<Switch on={!!agent.voice?.enabled} disabled={busy || (!canTalk && !agent.voice?.enabled)} label={t('receptionist.voice.title')}
            onChange={(on) => save({ enabled: on })} />} />
        {!canTalk && voices !== null && <Banner tone="info">{t('receptionist.voice.needKey')}</Banner>}
        {agent.voice?.enabled && tryUrl && (
          <a href={tryUrl} target="_blank" rel="noopener noreferrer" style={{ ...t13, color: C.info, display: 'inline-flex', alignItems: 'center', gap: 6 }}>
            <Mic size={14} />{t('receptionist.voice.tryIt')}<ExternalLink size={12} />
          </a>
        )}
      </Card>

      {!voiceKey && <VoiceKey adopt={adopt} />}

      <Card>
        <CardHead title={t('receptionist.voice.pickTitle')} sub={draft.voice_name ? t('receptionist.voice.current', { name: draft.voice_name }) : undefined} />
        {voicesError && <Banner tone="warn">{voicesError}</Banner>}
        {voices === null ? <Skeleton h={160} /> : voices.length > 0 && (
          <>
            <div style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
              <div style={{ position: 'relative', flex: '1 1 220px' }}>
                <Search size={13} color={C.dim} style={{ position: 'absolute', insetInlineStart: 10, top: 10 }} />
                <Input value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t('receptionist.voice.search')} aria-label={t('receptionist.voice.search')} style={{ paddingInlineStart: 30 }} />
              </div>
              <Segments<'all' | 'female' | 'male'> label={t('receptionist.voice.gender')} value={gender} onChange={setGender}
                options={[{ id: 'all', label: t('receptionist.voice.all') }, { id: 'female', label: t('receptionist.voice.female') }, { id: 'male', label: t('receptionist.voice.male') }]} />
            </div>
            <div role="listbox" aria-label={t('receptionist.voice.pickTitle')} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(210px, 1fr))', gap: 8, maxHeight: 420, overflowY: 'auto', paddingInlineEnd: 2 }}>
              {shown.map((v) => {
                const on = v.voice_id === draft.voice_id;
                return (
                  <div key={v.voice_id} role="option" aria-selected={on}
                    style={{ border: `1px solid ${on ? C.edge : C.stroke}`, background: on ? C.pill : 'transparent', borderRadius: 10, padding: '10px 11px', display: 'flex', flexDirection: 'column', gap: 6 }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                      <button type="button" data-styled data-rcp onClick={() => preview(v)} disabled={!v.preview_url}
                        aria-label={playing === v.voice_id ? t('receptionist.voice.stop', { name: v.name }) : t('receptionist.voice.play', { name: v.name })}
                        style={{ width: 30, height: 30, borderRadius: 15, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', cursor: 'pointer', flexShrink: 0, ...paint(C.card, `1px solid ${C.pillStroke}`, C.heading) }}>
                        {playing === v.voice_id ? <Pause size={13} /> : <Play size={13} />}
                      </button>
                      <span style={{ ...t13, color: C.heading, fontWeight: 600, flex: 1, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{v.name}</span>
                      {on ? <Pill tone="ok" dot>{t('receptionist.voice.inUse')}</Pill> : (
                        <Button kind="ghost" disabled={busy} onClick={() => { set({ voice_id: v.voice_id, voice_name: v.name }); void save({ voice_id: v.voice_id, voice_name: v.name }); }}>{t('receptionist.voice.use')}</Button>
                      )}
                    </div>
                    {v.description && <span style={{ ...t12, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{v.description}</span>}
                    <span style={t11}>{[v.gender, v.age, v.accent, v.use_case].filter(Boolean).map((x) => x.replace(/_/g, ' ')).join(' · ')}</span>
                  </div>
                );
              })}
              {shown.length === 0 && <span style={t12}>{t('receptionist.voice.none')}</span>}
            </div>
          </>
        )}
      </Card>

      <Card>
        <CardHead title={t('receptionist.voice.styleTitle')} sub={t('receptionist.voice.styleSub')} />
        <Segments<'fast' | 'expressive'> label={t('receptionist.voice.quality')} value={draft.quality} onChange={(v) => set({ quality: v })}
          options={[{ id: 'expressive', label: t('receptionist.voice.expressive') }, { id: 'fast', label: t('receptionist.voice.fast') }]} />
        <span style={t12}>{t(`receptionist.voice.quality.${draft.quality}`)}</span>
        <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 14 }}>
          <Field label={t('receptionist.voice.speed', { n: draft.speed.toFixed(2) })}>
            <input type="range" min={0.8} max={1.2} step={0.05} value={draft.speed} aria-label={t('receptionist.voice.speed', { n: draft.speed.toFixed(2) })} onChange={(e) => set({ speed: Number(e.target.value) })} />
          </Field>
          <Field label={t('receptionist.voice.stability', { n: Math.round(draft.stability * 100) })} hint={t('receptionist.voice.stabilityHint')}>
            <input type="range" min={0} max={1} step={0.05} value={draft.stability} aria-label={t('receptionist.voice.stability', { n: Math.round(draft.stability * 100) })} onChange={(e) => set({ stability: Number(e.target.value) })} />
          </Field>
          <Field label={t('receptionist.voice.language')} hint={t('receptionist.voice.languageHint')}>
            <select data-styled data-rcp value={draft.language} onChange={(e) => set({ language: e.target.value })}
              style={{ ...t13, ...paint(C.pill, `1px solid ${C.pillStroke}`, C.heading), borderRadius: 8, padding: '7px 10px' }}>
              {LANGUAGES.map((l) => <option key={l || 'auto'} value={l}>{l ? new Intl.DisplayNames(['en'], { type: 'language' }).of(l) : t('receptionist.voice.auto')}</option>)}
            </select>
          </Field>
          <Field label={t('receptionist.voice.button')}>
            <Input value={draft.button_label} maxLength={30} onChange={(e) => set({ button_label: e.target.value })} />
          </Field>
        </div>
        <Field label={t('receptionist.voice.greeting')} hint={t('receptionist.voice.greetingHint')}>
          <TextArea rows={2} maxLength={240} value={draft.spoken_greeting} placeholder={t('receptionist.voice.greetingPlaceholder', { name: agent.name })} onChange={(e) => set({ spoken_greeting: e.target.value })} />
        </Field>
        <div style={{ display: 'flex', gap: 8 }}>
          <Button kind="primary" disabled={busy || !dirty} onClick={() => void save()}>{t('receptionist.save')}</Button>
          {dirty && <Button kind="ghost" onClick={() => setDraft(saved)}>{t('receptionist.discard')}</Button>}
        </div>
        <span style={t11}>{t('receptionist.voice.costs')}</span>
      </Card>
    </>
  );
}

/** Connect ElevenLabs: the owner pastes a key; it is checked before it is saved, and never shown again. */
function VoiceKey({ adopt }: { adopt: (s: ReceptionistState, keepDraft?: boolean) => void }) {
  const { t } = useT();
  const [key, setKey] = React.useState('');
  const [saving, setSaving] = React.useState(false);
  const [msg, setMsg] = React.useState<{ tone: 'ok' | 'danger'; text: string } | null>(null);
  const save = async () => {
    setSaving(true); setMsg(null);
    try {
      const res = await receptionistApi.saveKey({ provider: 'elevenlabs', api_key: key.trim(), fast_model: 'eleven_flash_v2_5', scope: 'site' });
      setKey('');
      adopt(res.state, true);
      setMsg({ tone: 'ok', text: t('receptionist.voice.keySaved') });
    } catch (e) {
      setMsg({ tone: 'danger', text: errorText(e, t('receptionist.keys.error')) });
    } finally { setSaving(false); }
  };
  return (
    <Card>
      <CardHead title={t('receptionist.voice.keyTitle')} sub={t('receptionist.voice.keySub')} />
      <div style={{ display: 'flex', gap: 10, alignItems: 'flex-end' }}>
        <div style={{ flex: 1 }}>
          <Field label={t('receptionist.keys.key')}>
            <Input data-ph-mask="" type="password" autoComplete="off" value={key} placeholder={KEY_HINT} onChange={(e) => setKey(e.target.value)} />
          </Field>
        </div>
        <Button kind="primary" disabled={saving || key.trim().length < 16} onClick={() => void save()}>{saving ? t('receptionist.keys.testing') : t('receptionist.keys.saveTest')}</Button>
      </div>
      {msg && <Banner tone={msg.tone}>{msg.text}</Banner>}
      <span style={t11}>{t('receptionist.voice.keyHelp')}</span>
    </Card>
  );
}
