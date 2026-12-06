import React, { useEffect, useState, useCallback } from 'react';
import { PageShell, PageTopbar, Section, SectionHeader } from '../components/Section.jsx';
import { apiGet, apiPost, apiDelete } from '../api.js';
import PurgeConfirmDialog from '../components/PurgeConfirmDialog.jsx';

/**
 * Verwaltet die Auto-Vernichten-Liste. Jede eingetragene Domain sorgt dafür,
 * dass PullService jede neue Mail dieser Domain direkt beim IMAP-Fetch
 * verwirft, bevor sie in mg_messages landet.
 *
 * Zwei Wege, wie ein Eintrag hierher kommt:
 *  1. Über das "Vernichten"-Häkchen im Inbox/Newsletters-Flow — dort setzt
 *     der User Sender-Eradicate + Domain-Häkchen in einem Rutsch.
 *  2. Direkt hier, für Domains, die schon lange nerven, aber gerade keine
 *     aktuelle Mail zum Rechtsklicken haben.
 */
export default function EradicateDomains({ me }) {
  const [tab, setTab] = useState('domains');
  const TABS = [
    { id: 'domains', label: 'DOMAINS' },
    { id: 'tlds',    label: 'TLDS' },
    { id: 'content', label: 'INHALT' },
  ];
  return (
    <PageShell>
      <PageTopbar kicker="MAILGUARD · AUTO-VERNICHTEN" user={me?.email} />
      <Section>
        <SectionHeader
          num="001"
          title="PRE-INGEST FILTER"
          right={
            <div className="mg-tabs-mono" role="tablist">
              {TABS.map((t) => (
                <button key={t.id} className={'mg-tabs-mono__btn' + (tab === t.id ? ' mg-tabs-mono__btn--active' : '')}
                        onClick={() => setTab(t.id)}>
                  <span className="mg-tabs-mono__label">{t.label}</span>
                </button>
              ))}
            </div>
          }
        />
        <div className="mg-dash__shared-intro mg-mono">
          GREIFT VOR DEM INGEST · MAIL LANDET NIE IN DER INBOX · IMAP-SERVER-SEITIG VERWORFEN
        </div>
        {tab === 'domains' && <DomainsList />}
        {tab === 'tlds'    && <TldsList />}
        {tab === 'content' && <><PatternSuggestionsCard /><ContentBlocksList /></>}
      </Section>
    </PageShell>
  );
}

function DomainsList() {
  const [items, setItems]   = useState(null);
  const [error, setError]   = useState(null);
  const [busy, setBusy]     = useState({});
  const [form, setForm]     = useState({ domain: '', purge_history: false });
  const [saving, setSaving] = useState(false);
  const [pending, setPending] = useState(null); // { domain, purge_history }
  const [pendingAck, setPendingAck] = useState(false);
  const [expanded, setExpanded] = useState({}); // { [domainId]: bool }

  const load = useCallback(async () => {
    setError(null);
    const { status, body } = await apiGet('me/eradicate-domains');
    if (status >= 400) setError('HTTP ' + status);
    else setItems(body.items || []);
  }, []);

  useEffect(() => { load(); }, [load]);

  const add = (e) => {
    e.preventDefault();
    const domain = (form.domain || '').trim().toLowerCase();
    if (!domain) return;
    setPendingAck(false);
    setPending({ domain, purge_history: !!form.purge_history });
  };

  const closePending = () => {
    setPending(null);
    setPendingAck(false);
  };

  const confirmAdd = async () => {
    const p = pending;
    if (!p) return;
    closePending();
    setSaving(true); setError(null);
    try {
      const { status, body } = await apiPost('me/eradicate-domains', {
        domain: p.domain,
        purge_history: !!p.purge_history,
        confirm: 'VERNICHTEN',
      });
      if (status >= 400 || !body?.ok) {
        setError(body?.message || body?.error || ('HTTP ' + status));
        return;
      }
      if (body.purge) {
        const pr = body.purge;
        alert(
          (body.existed ? 'Domain war bereits aktiv.' : `Domain ${body.domain} aktiviert.`) +
          `\n\nHistorien-Löschung: ${pr.purged} gelöscht` +
          (pr.skipped ? ` · ${pr.skipped} übersprungen` : '') +
          (pr.failed  ? ` · ${pr.failed} fehlgeschlagen`  : '')
        );
      }
      setForm({ domain: '', purge_history: false });
      load();
    } finally {
      setSaving(false);
    }
  };

  const purgeHistory = async (id, domain) => {
    if (!window.confirm(
      `Alle bereits eingegangenen Mails von *@${domain} JETZT loeschen?\n\n` +
      `Per IMAP EXPUNGE — kein Papierkorb, kein Undo.\n\n` +
      `Dies erfasst Mails die vor Hinzufuegen des Filters schon in der Inbox waren.`
    )) return;
    setBusy((b) => ({ ...b, [id]: 'purge' }));
    try {
      const { status, body } = await apiPost(`me/eradicate-domains/${id}/purge-history`, {
        confirm: 'VERNICHTEN',
      });
      if (status >= 400 || !body?.ok) {
        alert('Verlauf-Loeschen hat nicht geklappt: ' + (body?.message || body?.error || ('HTTP ' + status)));
        return;
      }
      const pr = body.purge || {};
      alert(
        `Verlauf-Loeschung fuer *@${domain}:\n\n` +
        `${pr.purged || 0} geloescht` +
        (pr.skipped ? ` · ${pr.skipped} uebersprungen` : '') +
        (pr.failed  ? ` · ${pr.failed} fehlgeschlagen`  : '')
      );
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[id]; return n; });
    }
  };

  const remove = async (id, domain) => {
    if (!window.confirm(`Auto-Vernichten für *@${domain} wieder aufheben?\n\nZukünftige Mails der Domain landen dann wieder ganz normal in deiner Inbox.`)) return;
    setBusy((b) => ({ ...b, [id]: 'del' }));
    try {
      const { status, body } = await apiDelete(`me/eradicate-domains/${id}`);
      if (status >= 400) {
        alert('Löschen hat nicht geklappt: ' + (body?.message || body?.error || ('HTTP ' + status)));
        return;
      }
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[id]; return n; });
    }
  };

  return (
    <>
      <EradicateSuggestionsCard onAdded={load} />
      <form className="mg-card mg-form" onSubmit={add}>
        <h3 style={{ margin: '0 0 0.5rem' }}>Neue Domain</h3>
        <label>Domain
          <input
            type="text"
            required
            value={form.domain}
            onChange={(e) => setForm({ ...form, domain: e.target.value })}
            placeholder="example.com"
            autoCapitalize="none"
            autoCorrect="off"
            spellCheck={false}
          />
        </label>
        <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexDirection: 'row' }}>
          <input
            type="checkbox"
            checked={form.purge_history}
            onChange={(e) => setForm({ ...form, purge_history: e.target.checked })}
          />
          <span>Auch alle bereits eingegangenen Mails dieser Domain endgültig löschen</span>
        </label>
        {error && <div className="mg-error">{error}</div>}
        <div style={{ display: 'flex', justifyContent: 'flex-end' }}>
          <button type="submit" className="mg-btn mg-btn--danger" disabled={saving}>
            {saving ? '…' : '+ Hinzufügen'}
          </button>
        </div>
      </form>

      {items === null && <div className="mg-card">Lade …</div>}
      {items !== null && items.length === 0 && (
        <div className="mg-card mg-muted">
          Noch keine Domain auf Auto-Vernichten. Sobald du eine hinzufügst, filtert
          MailGuard passende Mails direkt am IMAP-Server, bevor sie in deine
          Inbox laufen.
        </div>
      )}
      {items !== null && items.length > 0 && (
        <div className="mg-card">
          <table className="mg-rules">
            <thead>
              <tr>
                <th>Domain</th>
                <th>Aktiv seit</th>
                <th>Zuletzt gefangen</th>
                <th>Treffer</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {items.map((r) => {
                const hasSenders = Array.isArray(r.recent_senders) && r.recent_senders.length > 0;
                const isOpen = !!expanded[r.id];
                return (
                  <React.Fragment key={r.id}>
                    <tr>
                      <td><code>*@{r.domain}</code></td>
                      <td className="mg-muted mg-tiny">{fmtDate(r.created_at)}</td>
                      <td className="mg-muted mg-tiny">{r.last_hit_at ? fmtDate(r.last_hit_at) : '—'}</td>
                      <td>
                        {hasSenders ? (
                          <button
                            className="mg-btn mg-tiny"
                            style={{ padding: '0.1rem 0.5rem', fontSize: '0.75rem' }}
                            onClick={() => setExpanded((s) => ({ ...s, [r.id]: !s[r.id] }))}
                            title="Absender anzeigen"
                          >
                            {r.hit_count} {isOpen ? '▴' : '▾'}
                          </button>
                        ) : (
                          <span className="mg-muted">{r.hit_count}</span>
                        )}
                      </td>
                      <td>
                        <div style={{ display: 'flex', gap: 4 }}>
                          <button
                            className="mg-btn mg-tiny"
                            disabled={!!busy[r.id]}
                            onClick={() => purgeHistory(r.id, r.domain)}
                            title="Alle bereits eingegangenen Mails dieser Domain jetzt per IMAP EXPUNGE loeschen (unwiderruflich)"
                            style={{ fontSize: '0.75rem' }}
                          >
                            {busy[r.id] === 'purge' ? '…' : '🗑 Verlauf'}
                          </button>
                          <button
                            className="mg-btn"
                            disabled={!!busy[r.id]}
                            onClick={() => remove(r.id, r.domain)}
                            title="Domain aus Auto-Vernichten-Liste entfernen"
                          >
                            {busy[r.id] === 'del' ? '…' : '×'}
                          </button>
                        </div>
                      </td>
                    </tr>
                    {isOpen && hasSenders && (
                      <tr>
                        <td colSpan="5" style={{ padding: '0.5rem 1rem', background: 'var(--mg-surface-2, #f7f7f7)' }}>
                          <div className="mg-muted mg-tiny" style={{ marginBottom: 6 }}>
                            Letzte {r.recent_senders.length} gefangene Absender:
                          </div>
                          <ul style={{ margin: 0, padding: 0, listStyle: 'none' }}>
                            {r.recent_senders.map((s, i) => (
                              <li key={i} style={{ display: 'flex', gap: 8, padding: '3px 0', borderBottom: i < r.recent_senders.length - 1 ? '1px dashed var(--mg-border)' : 'none', fontSize: '0.8rem' }}>
                                <code style={{ flex: '0 0 auto', color: 'var(--mg-fg)' }}>{s.addr || '?'}</code>
                                <span className="mg-muted" style={{ flex: '1 1 auto', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{s.subject || '(kein Subject)'}</span>
                                <span className="mg-muted mg-tiny" style={{ flex: '0 0 auto' }}>{s.ts ? fmtDate(s.ts) : ''}</span>
                              </li>
                            ))}
                          </ul>
                        </td>
                      </tr>
                    )}
                  </React.Fragment>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
      <PurgeConfirmDialog
        open={!!pending}
        title={pending ? `Domain *@${pending.domain} auf Auto-Vernichten setzen?` : ''}
        description={pending && (
          <>
            <p style={{ margin: '0 0 8px' }}>Ab jetzt filtert MailGuard alle neuen Mails dieser Domain direkt am IMAP-Server, bevor sie in die Inbox laufen.</p>
            {pending.purge_history ? (
              <p style={{ margin: '0 0 8px', color: 'var(--mg-err, #c33)' }}>
                <strong>Zusätzlich</strong> werden alle bereits eingegangenen Mails der Domain per IMAP EXPUNGE endgültig gelöscht — kein Papierkorb, kein Undo.
              </p>
            ) : (
              <p style={{ margin: '0 0 8px' }} className="mg-muted">
                Bereits in der Inbox liegende Mails bleiben unangetastet — nur neue Zustellungen ab jetzt.
              </p>
            )}
          </>
        )}
        checked={pendingAck}
        onToggle={setPendingAck}
        onCancel={closePending}
        onConfirm={confirmAdd}
        confirmLabel={pending && pending.purge_history ? 'Aktivieren + Verlauf vernichten' : 'Aktivieren'}
      />
    </>
  );
}

// Vorschlags-Karte: liest /inbox/auto-destroy-suggestions und schlaegt Domains
// vor, die der User >= 3-mal gepurgt und 0-mal zurueckgeholt hat.
function EradicateSuggestionsCard({ onAdded }) {
  const [items, setItems] = useState([]);
  const [dismissed, setDismissed] = useState({});
  const [busy, setBusy] = useState(null);
  const [flash, setFlash] = useState(null);
  const [err, setErr] = useState(null);
  const [pending, setPending] = useState(null); // { domain, reason_text }
  const [pendingAck, setPendingAck] = useState(false);

  const load = useCallback(async () => {
    try {
      const { body } = await apiGet('inbox/auto-destroy-suggestions?window_days=90');
      setItems((body && body.ok) ? (body.items || []) : []);
    } catch { /* still, kein Blocker */ }
  }, []);
  useEffect(() => { load(); }, [load]);

  const visible = items.filter((s) => !dismissed[s.id]);
  if (visible.length === 0 && !flash && !err) return null;

  const confirmAdd = async () => {
    if (!pending) return;
    setBusy(pending.id); setErr(null); setFlash(null);
    try {
      const { status, body } = await apiPost('me/eradicate-domains', {
        domain: pending.domain,
        purge_history: false,
        confirm: 'VERNICHTEN',
      });
      if (status < 400 && body?.ok) {
        setFlash(`@${pending.domain} wird ab jetzt automatisch vernichtet.`);
        setDismissed((d) => ({ ...d, [pending.id]: true }));
        setPending(null); setPendingAck(false);
        await load();
        if (typeof onAdded === 'function') onAdded();
      } else {
        setErr(body?.error || body?.message || ('HTTP ' + status));
      }
    } catch { setErr('Netzwerkfehler.'); }
    finally { setBusy(null); }
  };

  const dismiss = (sug) => setDismissed((d) => ({ ...d, [sug.id]: true }));

  return (
    <>
      <div className="mg-card" style={{ borderColor: 'var(--mg-accent, #6366f1)' }}>
        <div style={{ fontSize: 13, fontWeight: 600, marginBottom: 8, opacity: 0.85 }}>
          Vorschläge · aus deiner Purge-Historie (90&nbsp;Tage)
        </div>
        {flash && <div className="mg-alert" style={{ marginBottom: 8 }}>{flash}</div>}
        {err && <div className="mg-alert mg-alert-err" style={{ marginBottom: 8 }}>{err}</div>}
        <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
          {visible.map((sug) => (
            <div key={sug.id} className="mg-suggestion-row">
              <div className="mg-suggestion-row__body">
                <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                  <span style={{ fontSize: 11, padding: '2px 6px', border: '1px solid var(--mg-border)', borderRadius: 999 }}>Domain</span>
                  <strong className="mg-mono" style={{ fontSize: 13, wordBreak: 'break-all' }}>@{sug.domain}</strong>
                  <span style={{ fontSize: 12, opacity: 0.7 }}>
                    · {sug.purge_count}× gepurgt, {sug.distinct_senders} verschiedene Absender
                  </span>
                </div>
                <div style={{ fontSize: 12, marginTop: 4, opacity: 0.85 }}>{sug.reason_text}</div>
                {Array.isArray(sug.sample_senders) && sug.sample_senders.length > 0 && (
                  <div style={{ marginTop: 6, fontSize: 12 }} className="mg-mono">
                    <span className="mg-muted" style={{ marginRight: 6 }}>Beispiel-Absender:</span>
                    {sug.sample_senders.slice(0, 5).map((addr, i) => (
                      <code key={i} style={{ marginRight: 8, display: 'inline-block', color: 'var(--mg-fg)' }}>{addr}</code>
                    ))}
                  </div>
                )}
              </div>
              <div className="mg-suggestion-row__actions">
                <button className="mg-btn mg-btn--danger" onClick={() => { setPending(sug); setPendingAck(false); }} disabled={busy === sug.id}>
                  {busy === sug.id ? '…' : 'Auto-Vernichten'}
                </button>
                <button className="mg-btn" onClick={() => dismiss(sug)} disabled={busy === sug.id}>Ignorieren</button>
              </div>
            </div>
          ))}
        </div>
      </div>
      <PurgeConfirmDialog
        open={!!pending}
        title={pending ? `Domain @${pending.domain} auf Auto-Vernichten setzen?` : ''}
        description={pending && (
          <>
            <p style={{ margin: '0 0 8px' }}>Es passiert Folgendes:</p>
            <ul style={{ margin: '0 0 8px 18px', padding: 0 }}>
              <li>Alle zukünftigen Mails von <strong className="mg-mono">*@{pending.domain}</strong> werden direkt beim IMAP-Fetch per EXPUNGE verworfen.</li>
              <li>Kein Ingest, kein Papierkorb, kein Undo.</li>
              <li>Bereits eingegangene Mails bleiben unverändert — löschen musst du die manuell.</li>
            </ul>
            <p style={{ margin: '0 0 8px', fontSize: 13, opacity: 0.85 }}>Grund für Vorschlag: {pending.reason_text}</p>
          </>
        )}
        checked={pendingAck}
        onToggle={setPendingAck}
        onCancel={() => { setPending(null); setPendingAck(false); }}
        onConfirm={confirmAdd}
        confirmLabel="Aktivieren"
      />
    </>
  );
}

// TLD-Sperre: gleiche Wirkung wie Absender-Domain, aber matched per
// Endung. `.tm`, `.icu`, `co.uk` — was auf `.<tld>` endet wird beim
// naechsten Pull direkt am IMAP-Server verworfen.
function TldsList() {
  const [items, setItems] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy]   = useState({});
  const [tld, setTld]     = useState('');
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setError(null);
    const { status, body } = await apiGet('me/blocked-tlds');
    if (status >= 400) setError('HTTP ' + status);
    else setItems(body.items || []);
  }, []);

  useEffect(() => { load(); }, [load]);

  const add = async (e) => {
    e.preventDefault();
    const v = (tld || '').trim().toLowerCase().replace(/^\.+/, '');
    if (!v) return;
    if (!window.confirm(`Alle Mails deren Absender auf ".${v}" endet automatisch verwerfen?\n\nSchon in der Inbox liegende Mails bleiben. Nur neue Zustellungen ab jetzt.`)) return;
    setSaving(true); setError(null);
    try {
      const { status, body } = await apiPost('me/blocked-tlds', { tld: v });
      if (status >= 400 || !body?.ok) {
        setError(body?.error || ('HTTP ' + status));
        return;
      }
      setTld('');
      load();
    } finally { setSaving(false); }
  };

  const remove = async (id, v) => {
    if (!window.confirm(`TLD-Sperre für ".${v}" wieder aufheben? Mails der Endung landen dann wieder in deiner Inbox.`)) return;
    setBusy((b) => ({ ...b, [id]: 'del' }));
    try {
      const { status, body } = await apiDelete(`me/blocked-tlds/${id}`);
      if (status >= 400) { alert('Löschen hat nicht geklappt: HTTP ' + status); return; }
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[id]; return n; });
    }
  };

  const SUGGESTIONS = ['tm', 'tk', 'ml', 'ga', 'cf', 'icu', 'top', 'xyz', 'rest', 'zip'];

  return (
    <>
      <form className="mg-card mg-form" onSubmit={add}>
        <h3 style={{ margin: '0 0 0.5rem' }}>Neue TLD sperren</h3>
        <label>Endung (ohne führenden Punkt)
          <input
            type="text"
            required
            value={tld}
            onChange={(e) => setTld(e.target.value)}
            placeholder="tm  oder  co.uk"
            autoCapitalize="none"
            autoCorrect="off"
            spellCheck={false}
          />
        </label>
        <div className="mg-muted mg-tiny">
          Schnellauswahl:{' '}
          {SUGGESTIONS.map((s) => (
            <button
              key={s}
              type="button"
              className="mg-btn mg-tiny"
              style={{ padding: '2px 8px', fontSize: 11, marginRight: 4 }}
              onClick={() => setTld(s)}
            >.{s}</button>
          ))}
        </div>
        {error && <div className="mg-error">{error}</div>}
        <div style={{ display: 'flex', justifyContent: 'flex-end' }}>
          <button type="submit" className="mg-btn mg-btn--danger" disabled={saving}>
            {saving ? '…' : '+ Hinzufügen'}
          </button>
        </div>
      </form>

      {items === null && <div className="mg-card">Lade …</div>}
      {items !== null && items.length === 0 && (
        <div className="mg-card mg-muted">
          Noch keine TLD gesperrt. Beispiele wie <code>.tm</code>, <code>.icu</code>,{' '}
          <code>.tk</code> sind statistisch fast ausschliesslich Spam-Quellen — ein
          Klick oben blockiert sie komplett.
        </div>
      )}
      {items !== null && items.length > 0 && (
        <div className="mg-card">
          <table className="mg-rules">
            <thead>
              <tr>
                <th>Endung</th>
                <th>Aktiv seit</th>
                <th>Zuletzt gefangen</th>
                <th>Treffer</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {items.map((r) => (
                <tr key={r.id}>
                  <td><code>*.{r.tld}</code></td>
                  <td className="mg-muted mg-tiny">{fmtDate(r.created_at)}</td>
                  <td className="mg-muted mg-tiny">{r.last_hit_at ? fmtDate(r.last_hit_at) : '—'}</td>
                  <td>{r.hit_count}</td>
                  <td>
                    <button
                      className="mg-btn"
                      disabled={!!busy[r.id]}
                      onClick={() => remove(r.id, r.tld)}
                    >
                      {busy[r.id] === 'del' ? '…' : '×'}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}

function fmtDate(s) {
  if (!s) return '';
  const d = new Date(s.replace(' ', 'T') + 'Z');
  if (isNaN(d.getTime())) return s;
  return d.toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' });
}

// Inhalts-Muster: Substring auf Subject/Body. Matched Mails werden vor dem
// Ingest per EXPUNGE geloescht — analog zu TLD-Sperre und Absender-Domain.
// Whitelist-Rules greifen hier NICHT. Whole-word verhindert False-Positives
// bei kurzen Wortstaemmen ("date" -> auch "update", "sex" -> auch "sexy").
function PatternSuggestionsCard() {
  const [items, setItems] = useState([]);
  const [dismissed, setDismissed] = useState({});
  const [busy, setBusy] = useState(null);
  const [flash, setFlash] = useState(null);
  const [err, setErr] = useState(null);

  const load = useCallback(async () => {
    try {
      const { body } = await apiGet('inbox/pattern-suggestions?window_hours=72');
      const all = (body && body.ok) ? (body.items || []) : [];
      setItems(all.filter((s) => s.match_type === 'subject_contains'));
    } catch { /* non-blocking */ }
  }, []);

  useEffect(() => { load(); }, [load]);

  const visible = items.filter((s) => !dismissed[s.id]);
  if (visible.length === 0 && !flash && !err) return null;

  const apply = async (sug) => {
    setBusy(sug.id); setFlash(null); setErr(null);
    try {
      const { status, body } = await apiPost('me/content-blocks', {
        pattern: sug.pattern, scope: 'subject', case_sensitive: false, whole_word: true,
      });
      if (status < 400 && body?.ok) {
        setFlash(body.existed
          ? `Muster "${sug.pattern}" war bereits aktiv.`
          : `Muster "${sug.pattern}" als Inhalts-Regel gespeichert.`);
        setDismissed((d) => ({ ...d, [sug.id]: true }));
        await load();
      } else {
        setErr(body?.error || ('HTTP ' + status));
      }
    } catch { setErr('Netzwerkfehler.'); }
    finally { setBusy(null); }
  };

  return (
    <div className="mg-card" style={{ borderColor: 'var(--mg-accent, #6366f1)' }}>
      <div style={{ fontSize: 13, fontWeight: 600, marginBottom: 8, opacity: 0.85 }}>
        Inhalts-Vorschläge · aus deiner Purge-Historie (72&nbsp;h)
      </div>
      {flash && <div className="mg-alert" style={{ marginBottom: 8 }}><span>✓</span> {flash}</div>}
      {err && <div className="mg-alert mg-alert-err" style={{ marginBottom: 8 }}><span>⚠</span> {err}</div>}
      <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
        {visible.map((sug) => (
          <div key={sug.id} className="mg-suggestion-row">
            <div className="mg-suggestion-row__body">
              <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                <span style={{ fontSize: 11, padding: '2px 6px', border: '1px solid var(--mg-border)', borderRadius: 999 }}>Betreff</span>
                <strong className="mg-mono" style={{ fontSize: 13, wordBreak: 'break-all' }}>{sug.pattern}</strong>
                <span style={{ fontSize: 12, opacity: 0.7 }}>· {sug.sample_count} Mails</span>
              </div>
              <div style={{ fontSize: 12, marginTop: 4, opacity: 0.85 }}>{sug.reason_text}</div>
            </div>
            <div className="mg-suggestion-row__actions">
              <button className="mg-btn mg-btn--danger" onClick={() => apply(sug)} disabled={busy === sug.id}>
                {busy === sug.id ? '…' : '+ Inhalts-Regel'}
              </button>
              <button className="mg-btn" onClick={() => setDismissed((d) => ({ ...d, [sug.id]: true }))} disabled={busy === sug.id}>
                Ignorieren
              </button>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}

function ContentBlocksList() {
  const [items, setItems] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy]   = useState({});
  const [form, setForm]   = useState({ pattern: '', scope: 'both', case_sensitive: false, whole_word: true });
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setError(null);
    const { status, body } = await apiGet('me/content-blocks');
    if (status >= 400) setError('HTTP ' + status);
    else setItems(body.items || []);
  }, []);

  useEffect(() => { load(); }, [load]);

  const add = async (e) => {
    e.preventDefault();
    const pattern = (form.pattern || '').trim();
    if (!pattern) return;
    const scopeLabel = form.scope === 'subject' ? 'Betreff'
                     : form.scope === 'body'    ? 'Body'
                     : 'Betreff + Body';
    if (!window.confirm(
      `Alle Mails deren ${scopeLabel} "${pattern}" enthaelt automatisch vernichten?\n\n` +
      `${form.whole_word ? 'Ganzes Wort' : 'Substring'} · ${form.case_sensitive ? 'case-sensitive' : 'case-insensitive'}.\n\n` +
      `Schon in der Inbox liegende Mails bleiben. Nur neue Zustellungen ab jetzt.`
    )) return;
    setSaving(true); setError(null);
    try {
      const { status, body } = await apiPost('me/content-blocks', {
        pattern, scope: form.scope,
        case_sensitive: form.case_sensitive,
        whole_word: form.whole_word,
      });
      if (status >= 400 || !body?.ok) {
        setError(body?.error || ('HTTP ' + status));
        return;
      }
      setForm({ pattern: '', scope: 'both', case_sensitive: false, whole_word: true });
      load();
    } finally { setSaving(false); }
  };

  const remove = async (id, pattern) => {
    if (!window.confirm(`Inhalts-Muster "${pattern}" wieder entfernen? Mails mit diesem Muster landen dann wieder in deiner Inbox.`)) return;
    setBusy((b) => ({ ...b, [id]: 'del' }));
    try {
      const { status } = await apiDelete(`me/content-blocks/${id}`);
      if (status >= 400) { alert('Löschen hat nicht geklappt: HTTP ' + status); return; }
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[id]; return n; });
    }
  };

  const SUGGESTIONS = ['viagra', 'bitcoin gewinn', 'crypto', 'casino', 'dating', 'sex', 'porno', 'kredit', 'lotto', 'erbschaft'];

  return (
    <>
      <form className="mg-card mg-form" onSubmit={add}>
        <h3 style={{ margin: '0 0 0.5rem' }}>Neues Muster hinzufügen</h3>
        <label>Text-Muster
          <input
            type="text"
            required
            value={form.pattern}
            onChange={(e) => setForm({ ...form, pattern: e.target.value })}
            placeholder="viagra  oder  bitcoin gewinn"
            autoCapitalize="none"
            autoCorrect="off"
            spellCheck={false}
          />
        </label>
        <div className="mg-form__row" style={{ gap: 12, alignItems: 'center', flexWrap: 'wrap' }}>
          <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}>
            <input
              type="radio"
              name="scope"
              value="subject"
              checked={form.scope === 'subject'}
              onChange={() => setForm({ ...form, scope: 'subject' })}
            /> nur Betreff
          </label>
          <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}>
            <input
              type="radio"
              name="scope"
              value="body"
              checked={form.scope === 'body'}
              onChange={() => setForm({ ...form, scope: 'body' })}
            /> nur Body
          </label>
          <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}>
            <input
              type="radio"
              name="scope"
              value="both"
              checked={form.scope === 'both'}
              onChange={() => setForm({ ...form, scope: 'both' })}
            /> Betreff + Body
          </label>
        </div>
        <div className="mg-form__row" style={{ gap: 12, alignItems: 'center', flexWrap: 'wrap' }}>
          <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}>
            <input
              type="checkbox"
              checked={form.whole_word}
              onChange={(e) => setForm({ ...form, whole_word: e.target.checked })}
            /> ganzes Wort (empfohlen — verhindert Treffer wie "date" in "update")
          </label>
          <label style={{ display: 'flex', gap: 6, alignItems: 'center' }}>
            <input
              type="checkbox"
              checked={form.case_sensitive}
              onChange={(e) => setForm({ ...form, case_sensitive: e.target.checked })}
            /> Gross-/Kleinschreibung beachten
          </label>
        </div>
        <div className="mg-muted mg-tiny">
          Schnellauswahl:{' '}
          {SUGGESTIONS.map((s) => (
            <button
              key={s}
              type="button"
              className="mg-btn mg-tiny"
              style={{ padding: '2px 8px', fontSize: 11, marginRight: 4 }}
              onClick={() => setForm({ ...form, pattern: s })}
            >{s}</button>
          ))}
        </div>
        {error && <div className="mg-error">{error}</div>}
        <div style={{ display: 'flex', justifyContent: 'flex-end' }}>
          <button type="submit" className="mg-btn mg-btn--danger" disabled={saving}>
            {saving ? '…' : '+ Hinzufügen'}
          </button>
        </div>
      </form>

      {items === null && <div className="mg-card">Lade …</div>}
      {items !== null && items.length === 0 && (
        <div className="mg-card mg-muted">
          Noch keine Inhalts-Muster. Beispiele: „viagra", „bitcoin gewinn", „casino"
          werden fast ausschliesslich in Spam verwendet — mit „ganzes Wort" aktiv,
          um Fehl-Treffer wie „Casinoplatz" zu vermeiden.
        </div>
      )}
      {items !== null && items.length > 0 && (
        <div className="mg-card">
          <table className="mg-rules">
            <thead>
              <tr>
                <th>Muster</th>
                <th>Wo</th>
                <th>Modus</th>
                <th>Aktiv seit</th>
                <th>Zuletzt gefangen</th>
                <th>Treffer</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              {items.map((r) => (
                <tr key={r.id}>
                  <td><code>{r.pattern}</code></td>
                  <td className="mg-muted mg-tiny">
                    {r.scope === 'subject' ? 'Betreff' : r.scope === 'body' ? 'Body' : 'Beides'}
                  </td>
                  <td className="mg-muted mg-tiny">
                    {r.whole_word ? '⚑ Wort' : '~ Substring'}
                    {r.case_sensitive ? ' · Aa' : ''}
                  </td>
                  <td className="mg-muted mg-tiny">{fmtDate(r.created_at)}</td>
                  <td className="mg-muted mg-tiny">{r.last_hit_at ? fmtDate(r.last_hit_at) : '—'}</td>
                  <td>{r.hit_count}</td>
                  <td>
                    <button
                      className="mg-btn"
                      disabled={!!busy[r.id]}
                      onClick={() => remove(r.id, r.pattern)}
                    >
                      {busy[r.id] === 'del' ? '…' : '×'}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  );
}
