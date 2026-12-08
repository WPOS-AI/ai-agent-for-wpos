/* ── Test chat ────────────────────────────────────────────────────
   Talk to the agent exactly as a visitor would, from wp-admin,
   streamed from the same engine. Works while it is hidden from
   visitors. Marked as an owner test so it never counts in visitor
   statistics, and a proposed lead or action is shown but never carried out.
   "Test as" chats as a logged-out visitor or as a real user (a student, a
   member) with their own access; "On page" behaves as if they were on that
   page (a lesson). */

import * as React from 'react';
import { RotateCcw, UserRound } from 'lucide-react';
import { receptionistApi, type PreviewSession, type SiteUser } from '../../../services/receptionistApi';
import { useT } from '../../../i18n/react';
import { Button, C, FONT, Input, t11, t12, paint, safeHref } from './ui';

type Msg =
  | { kind: 'user' | 'bot'; text: string }
  | { kind: 'sources'; items: { title: string; url: string }[] }
  | { kind: 'lead'; fields: Record<string, string | null> }
  | { kind: 'action'; title: string; display: [string, string][] }
  | { kind: 'note'; text: string };

const OWNER_TEST_PAGE = { url: 'wpos://owner-test', title: 'Owner test' };

/** The widget's safe subset: **bold** and http(s) links, everything else as text. */
function RichText({ text }: { text: string }) {
  const parts: React.ReactNode[] = [];
  const re = /(\*\*[^*]+\*\*|\[[^\]]+\]\((https?:\/\/[^\s)]+)\)|https?:\/\/[^\s)]+)/g;
  let last = 0;
  let m: RegExpExecArray | null;
  while ((m = re.exec(text))) {
    if (m.index > last) parts.push(text.slice(last, m.index));
    const tok = m[0];
    if (tok.startsWith('**')) parts.push(<strong key={m.index}>{tok.slice(2, -2)}</strong>);
    else {
      const md = /^\[([^\]]+)\]\((.+)\)$/.exec(tok);
      parts.push(<a key={m.index} href={safeHref(md ? md[2] : tok)} target="_blank" rel="noopener noreferrer" style={{ color: 'inherit', textDecoration: 'underline' }}>{md ? md[1] : tok}</a>);
    }
    last = m.index + tok.length;
  }
  if (last < text.length) parts.push(text.slice(last));
  return <>{parts}</>;
}

/** Who the test chats as: you, a logged-out visitor, or a chosen user. */
type TestAs = { kind: 'me' } | { kind: 'anon' } | { kind: 'user'; user: SiteUser };

function TestAsPicker({ value, onChange }: { value: TestAs; onChange: (v: TestAs) => void }) {
  const { t } = useT();
  const [searching, setSearching] = React.useState(false);
  const [q, setQ] = React.useState('');
  const [found, setFound] = React.useState<SiteUser[]>([]);
  React.useEffect(() => {
    if (!searching) return;
    const id = window.setTimeout(() => { receptionistApi.users(q).then((r) => setFound(r.users)).catch(() => setFound([])); }, 250);
    return () => window.clearTimeout(id);
  }, [q, searching]);
  const chip = (on: boolean): React.CSSProperties => ({ ...t12, ...paint(on ? C.bright : C.pill, `1px solid ${on ? C.bright : C.pillStroke}`, on ? C.card : C.bright), borderRadius: 14, padding: '3px 10px', cursor: 'pointer' });
  // Opening the user search already selects "A user…": it is where the person is choosing, and "Me" must not look current meanwhile.
  const userOn = searching || value.kind === 'user';
  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
      <div role="radiogroup" aria-label={t('receptionist.test.as')} style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', gap: 6 }}>
        <span style={t12}>{t('receptionist.test.as')}</span>
        <button type="button" role="radio" aria-checked={value.kind === 'me' && !userOn} data-styled data-rcp style={chip(value.kind === 'me' && !userOn)} onClick={() => { setSearching(false); onChange({ kind: 'me' }); }}>{t('receptionist.test.asMe')}</button>
        <button type="button" role="radio" aria-checked={value.kind === 'anon' && !userOn} data-styled data-rcp style={chip(value.kind === 'anon' && !userOn)} onClick={() => { setSearching(false); onChange({ kind: 'anon' }); }}>{t('receptionist.test.asAnon')}</button>
        <button type="button" role="radio" aria-checked={userOn} data-styled data-rcp style={chip(userOn)} onClick={() => setSearching((s) => !s)}>
          <UserRound size={11} style={{ verticalAlign: '-1px', marginInlineEnd: 4 }} />
          {value.kind === 'user' ? value.user.name : t('receptionist.test.asUser')}
        </button>
      </div>
      {searching && (
        <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
          <Input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('receptionist.test.findUser')} aria-label={t('receptionist.test.findUser')} />
          {found.map((u) => (
            <button key={u.id} type="button" data-styled data-rcp onClick={() => { setSearching(false); onChange({ kind: 'user', user: u }); }}
              style={{ ...t12, ...paint('transparent', `1px solid ${C.stroke}`, C.heading), borderRadius: 8, padding: '5px 9px', textAlign: 'start', cursor: 'pointer' }}>
              {u.name} <span style={{ color: C.dim }}>· {u.login}{u.roles.length ? ` · ${u.roles.join(', ')}` : ''}</span>
            </button>
          ))}
        </div>
      )}
    </div>
  );
}

export function TestChat({ color, greeting, suggestions, siteUrl }: { color: string; greeting: string; suggestions: string[]; siteUrl: string }) {
  const { t } = useT();
  const [as, setAs] = React.useState<TestAs>({ kind: 'me' });
  const [viewing, setViewing] = React.useState('');
  const [msgs, setMsgs] = React.useState<Msg[]>([]);
  const [input, setInput] = React.useState('');
  const [busy, setBusy] = React.useState(false);
  const [status, setStatus] = React.useState<string | null>(null);
  const session = React.useRef<PreviewSession | null>(null);
  const conversationId = React.useRef<string | null>(null);
  const logRef = React.useRef<HTMLDivElement>(null);

  React.useEffect(() => { logRef.current?.scrollTo({ top: logRef.current.scrollHeight }); }, [msgs, status]);

  const reset = () => { setMsgs([]); conversationId.current = null; };
  // A different person or page is a fresh visit.
  const changeAs = (v: TestAs) => { setAs(v); session.current = null; reset(); };
  const viewingUrl = (() => {
    const v = viewing.trim();
    if (!v) return undefined;
    if (/^https?:\/\//.test(v)) return v;
    return siteUrl.replace(/\/$/, '') + (v.startsWith('/') ? v : `/${v}`);
  })();

  const send = async (text: string) => {
    const message = text.trim();
    if (!message || busy) return;
    setInput('');
    setBusy(true);
    setStatus(t('receptionist.test.thinking'));
    setMsgs((m) => [...m, { kind: 'user', text: message }]);
    let answer = '';
    const pending: Msg[] = [];
    try {
      if (!session.current) session.current = await receptionistApi.previewSession(as.kind === 'me' ? undefined : as.kind === 'anon' ? 0 : as.user.id);
      const s = session.current;
      const res = await fetch(`${s.api_base}/chat`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${s.token}` },
        body: JSON.stringify({ agent_id: s.agent_id, message, conversation_id: conversationId.current, page: { ...OWNER_TEST_PAGE, viewing: viewingUrl } }),
      });
      if (res.status === 401) { session.current = null; throw new Error('session'); }
      if (res.status === 429) throw new Error('slow');
      if (!res.ok || !res.body) throw new Error(`http_${res.status}`);
      const reader = res.body.getReader();
      const dec = new TextDecoder();
      let buf = '';
      let started = false;
      for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        buf += dec.decode(value, { stream: true });
        const parts = buf.split('\n\n');
        buf = parts.pop() ?? '';
        for (const part of parts) {
          const ev = /^event: (.+)$/m.exec(part)?.[1];
          const raw = /^data: (.*)$/m.exec(part)?.[1];
          if (!ev || raw === undefined) continue;
          const data = JSON.parse(raw);
          if (ev === 'meta') conversationId.current = data.conversation_id;
          else if (ev === 'status') setStatus(data.tool === 'search_site' ? t('receptionist.test.searching') : t('receptionist.test.preparing'));
          else if (ev === 'delta') {
            answer += data.text;
            setStatus(null);
            // Read the flag now: the updater runs later, after it has flipped.
            const replace = started;
            const text = answer;
            started = true;
            setMsgs((m) => (replace ? [...m.slice(0, -1), { kind: 'bot', text }] : [...m, { kind: 'bot', text }]));
          } else if (ev === 'citations') pending.push({ kind: 'sources', items: data.items || [] });
          // Things a visitor's browser would do (cart, coupons, a page): shown, never done in a test.
          else if (ev === 'client') pending.push(data.kind === 'navigate'
            ? { kind: 'action', title: t('receptionist.test.wouldOpen', { url: data.url }), display: [] }
            : { kind: 'action', title: data.ui?.note || t('receptionist.test.wouldDo', { tool: data.tool }), display: Object.entries((data.body || {}) as Record<string, unknown>).map(([k, v]) => [k, String(v)] as [string, string]) });
          else if (ev === 'cards') pending.push({ kind: 'sources', items: (data.items || []).map((c: { title: string; url: string; price?: string }) => ({ title: c.price ? `${c.title} · ${c.price}` : c.title, url: c.url })) });
          else if (ev === 'action') pending.push(data.title ? { kind: 'action', title: data.title, display: data.display || [] } : { kind: 'lead', fields: data.fields || {} });
          else if (ev === 'fallback') pending.push({ kind: 'note', text: t(`receptionist.fallback.${data.reason}`) });
        }
      }
      setMsgs((m) => [...m, ...pending]);
    } catch (e) {
      const why = e instanceof Error ? e.message : '';
      const key = why === 'session' ? 'session' : why === 'slow' ? 'slow' : why.startsWith('http_') ? 'server' : 'network';
      // The cached session carries the backend address the browser was told to use; after a failure to connect, ask again so a corrected address is picked up on the next try.
      if (key === 'network') session.current = null;
      setMsgs((m) => [...m, { kind: 'note', text: `${t(`receptionist.test.failed.${key}`)}${why.startsWith('http_') ? ` (${why.slice(5)})` : ''}` }]);
    } finally {
      setBusy(false);
      setStatus(null);
    }
  };

  const bubble = (mine: boolean): React.CSSProperties => ({
    alignSelf: mine ? 'flex-end' : 'flex-start', maxWidth: '86%', padding: '8px 11px', borderRadius: 12, whiteSpace: 'pre-wrap', wordBreak: 'break-word',
    fontFamily: FONT, fontSize: 13, lineHeight: '19px', background: mine ? color : C.pill, color: mine ? '#fff' : C.heading,
    borderEndEndRadius: mine ? 4 : 12, borderEndStartRadius: mine ? 12 : 4,
  });

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
    <TestAsPicker value={as} onChange={changeAs} />
    <Input value={viewing} onChange={(e) => { setViewing(e.target.value); session.current = null; conversationId.current = null; }} placeholder={t('receptionist.test.onPage')} aria-label={t('receptionist.test.onPage')} />
    <div style={{ display: 'flex', flexDirection: 'column', border: `1px solid ${C.stroke}`, borderRadius: 'var(--radius-md)', overflow: 'hidden', background: C.canvas }}>
      <div ref={logRef} aria-live="polite" style={{ minHeight: 150, maxHeight: 340, overflowY: 'auto', padding: 12, display: 'flex', flexDirection: 'column', gap: 8 }}>
        <div style={bubble(false)}>{greeting}</div>
        {msgs.length === 0 && (
          <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, marginTop: 4 }}>
            {suggestions.map((s) => (
              <button key={s} type="button" data-styled data-rcp onClick={() => send(s)} style={{ ...t12, ...paint(C.pill, `1px solid ${C.pillStroke}`, C.bright), borderRadius: 14, padding: '4px 10px', cursor: 'pointer' }}>{s}</button>
            ))}
          </div>
        )}
        {msgs.map((m, i) => {
          if (m.kind === 'user' || m.kind === 'bot') return <div key={i} style={bubble(m.kind === 'user')}>{m.kind === 'bot' ? <RichText text={m.text} /> : m.text}</div>;
          if (m.kind === 'sources') return (
            <div key={i} style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
              {m.items.map((s) => <a key={s.url} href={safeHref(s.url)} target="_blank" rel="noopener noreferrer" style={{ ...t11, color: C.info, border: `1px solid ${C.pillStroke}`, borderRadius: 10, padding: '2px 8px', textDecoration: 'none' }}>{s.title}</a>)}
            </div>
          );
          if (m.kind === 'lead') return (
            <div key={i} style={{ border: `1px dashed ${C.pillStroke}`, borderRadius: 10, padding: '9px 11px', display: 'flex', flexDirection: 'column', gap: 4 }}>
              <span style={{ ...t12, color: C.heading, fontWeight: 500 }}>{t('receptionist.test.leadTitle')}</span>
              <span style={t12}>{[m.fields.name, m.fields.email, m.fields.phone].filter(Boolean).join(' · ')}</span>
              {m.fields.message && <span style={t12}>{m.fields.message}</span>}
              <span style={t11}>{t('receptionist.test.leadNote')}</span>
            </div>
          );
          if (m.kind === 'action') return (
            <div key={i} style={{ border: `1px dashed ${C.pillStroke}`, borderRadius: 10, padding: '9px 11px', display: 'flex', flexDirection: 'column', gap: 4 }}>
              <span style={{ ...t12, color: C.heading, fontWeight: 500 }}>{m.title}?</span>
              {m.display.map(([k, v]) => <span key={k} style={t12}><span style={{ color: C.dim }}>{k}:</span> {v}</span>)}
              <span style={t11}>{t('receptionist.test.actionNote')}</span>
            </div>
          );
          return <div key={i} style={{ ...t12, alignSelf: 'center' }}>{m.text}</div>;
        })}
        {status && <div style={{ ...t12, alignSelf: 'flex-start' }}>{status}</div>}
      </div>
      <form onSubmit={(e) => { e.preventDefault(); void send(input); }} style={{ display: 'flex', alignItems: 'center', gap: 8, padding: 10, borderTop: `1px solid ${C.stroke}` }}>
        <Input style={{ height: 30 }} value={input} maxLength={2000} onChange={(e) => setInput(e.target.value)} placeholder={t('receptionist.test.placeholder')} aria-label={t('receptionist.test.placeholder')} />
        <Button kind="primary" type="submit" disabled={busy || !input.trim()}>{t('receptionist.test.send')}</Button>
        <Button kind="ghost" onClick={reset} disabled={busy || msgs.length === 0} title={t('receptionist.test.reset')} icon={<RotateCcw size={14} />} />
      </form>
    </div>
    </div>
  );
}
