import React, { useEffect, useState } from 'react';
import { apiGet, apiPost } from '../api.js';
import { VerdictBadge, ReasonsList } from '../components/Verdict.jsx';
import { PageShell, PageTopbar, Section, SectionHeader } from '../components/Section.jsx';

const MODES = [
  { id: 'url',   label: 'URL' },
  { id: 'email', label: 'E-Mail' },
];

export default function Scanner({ me }) {
  const [mode, setMode]     = useState('url');
  const [url, setUrl]       = useState('');
  const [subject, setSubject]   = useState('');
  const [fromAddr, setFromAddr] = useState('');
  const [body, setBody]         = useState('');
  const [headersRaw, setHeadersRaw] = useState('');
  const [loading, setLoading] = useState(false);
  const [result, setResult] = useState(null);
  const [error, setError]   = useState(null);
  const [quota, setQuota]   = useState(null);

  const loadQuota = async () => {
    const { body } = await apiGet('scan/quota');
    if (body && body.ok) setQuota({ used: body.used, limit: body.limit, remaining: body.remaining });
  };

  useEffect(() => { loadQuota(); }, []);

  const reset = () => { setResult(null); setError(null); };

  const submit = async (e) => {
    e.preventDefault();
    reset(); setLoading(true);
    try {
      if (mode === 'url') {
        if (!/^https?:\/\/\S+/.test(url)) { setError('Bitte eine vollständige URL (https://…) eingeben.'); return; }
        const { status, body: b } = await apiPost('scan/url', { url: url.trim() });
        if (status === 429) { setError('Tages-Quota verbraucht. Bitte morgen erneut.'); return; }
        if (status >= 400)  { setError('HTTP ' + status); return; }
        setResult(b.result);
        if (typeof b.remaining === 'number') setQuota({ used: b.limit - b.remaining, limit: b.limit, remaining: b.remaining });
      } else {
        const payload = {
          subject, body, from_addr: fromAddr || null,
          headers: parseHeaders(headersRaw),
        };
        const { status, body: b } = await apiPost('scan/email', payload);
        if (status === 429) { setError('Tages-Quota verbraucht. Bitte morgen erneut.'); return; }
        if (status >= 400)  { setError('HTTP ' + status); return; }
        setResult(b.result);
        if (typeof b.remaining === 'number') setQuota({ used: b.limit - b.remaining, limit: b.limit, remaining: b.remaining });
      }
    } catch (err) {
      setError(String(err));
    } finally {
      setLoading(false);
    }
  };

  return (
    <PageShell>
      <PageTopbar
        kicker="MAILGUARD · SCANNER"
        user={me?.email}
        right={quota && <span className="mg-dash__clock">{quota.remaining}/{quota.limit} HEUTE</span>}
      />

      <Section>
        <SectionHeader num="001" title="MANUELLER CHECK — URL ODER MAIL-SNIPPET" />

      <p className="mg-muted" style={{ margin: '0 0 1rem' }}>
        Schneller geht es per Mail: verdächtige Nachricht an{' '}
        <a href="mailto:check@itdatex.support"><strong>check@itdatex.support</strong></a>{' '}
        weiterleiten, die Einschätzung kommt als Antwort. Funktioniert von jeder Adresse, auch ohne Konto.
      </p>

      <form className="mg-card mg-form" onSubmit={submit}>
        <div className="mg-tabs-mono" role="group" aria-label="Scan-Modus">
          {MODES.map((m) => (
            <button key={m.id} type="button"
              className={'mg-tabs-mono__btn' + (mode === m.id ? ' mg-tabs-mono__btn--active' : '')}
              onClick={() => { setMode(m.id); reset(); }}
            >
              <span className="mg-tabs-mono__label">{m.label.toUpperCase()}</span>
            </button>
          ))}
        </div>

        {mode === 'url' && (
          <label>URL
            <input type="text" required value={url} onChange={(e) => setUrl(e.target.value)} placeholder="https://..." autoFocus />
          </label>
        )}

        {mode === 'email' && (
          <>
            <label>Subject<input type="text" value={subject} onChange={(e) => setSubject(e.target.value)} /></label>
            <label>Absender (From)<input type="text" value={fromAddr} onChange={(e) => setFromAddr(e.target.value)} placeholder="name@example.com" /></label>
            <label>Body<textarea rows={6} value={body} onChange={(e) => setBody(e.target.value)} /></label>
            <label>Header (optional, eine pro Zeile <code>Header: Wert</code>)
              <textarea rows={3} value={headersRaw} onChange={(e) => setHeadersRaw(e.target.value)} placeholder={'List-Unsubscribe: <https://...>\nList-Unsubscribe-Post: List-Unsubscribe=One-Click'} />
            </label>
          </>
        )}

        {error && <div className="mg-error">{error}</div>}

        <button type="submit" className="mg-btn mg-btn--primary" disabled={loading}>
          {loading ? 'Scanne …' : 'Scannen'}
        </button>
      </form>

      {result && (
        <>
          <SectionHeader num="002" title="ERGEBNIS" counter={`SCORE ${result.score}/100`} />
          <div className="mg-card">
            <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', marginBottom: '0.5rem' }}>
              <VerdictBadge verdict={result.verdict} score={result.score} status="done" />
              <span className="mg-muted mg-tiny">Score {result.score} / 100</span>
            </div>
            <ReasonsList reasons={result.reasons} />
          </div>
        </>
      )}
      </Section>
    </PageShell>
  );
}

function parseHeaders(raw) {
  const out = {};
  if (!raw) return out;
  for (const line of raw.split(/\r?\n/)) {
    const m = line.match(/^([A-Za-z0-9-]+)\s*:\s*(.*)$/);
    if (m) out[m[1]] = out[m[1]] ? out[m[1]] + ', ' + m[2] : m[2];
  }
  return out;
}
