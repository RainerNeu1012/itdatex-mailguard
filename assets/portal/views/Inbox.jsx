import React, { useEffect, useState, useCallback, useMemo, useRef } from 'react';
import { apiGet, apiPost, apiDelete } from '../api.js';
import { VerdictBadge, ReasonsList } from '../components/Verdict.jsx';
import AccountTabs, { loadStoredAccountId, saveStoredAccountId } from '../components/AccountTabs.jsx';
import PurgeConfirmDialog from '../components/PurgeConfirmDialog.jsx';
import { stripTrackingPixels } from '../mailBodySanitizer.js';
import { safeExternalUrl } from '../safeUrl.js';
import { PageShell, PageTopbar, Section, SectionHeader } from '../components/Section.jsx';
import { normalizeReason } from '../reasonLabels.js';

const TAB_STORAGE_KEY = 'mg_inbox_tab';

function loadTab() {
  try {
    const v = localStorage.getItem(TAB_STORAGE_KEY);
    return v === 'senders' ? 'senders' : 'chrono';
  } catch { return 'chrono'; }
}
function saveTab(v) {
  try { localStorage.setItem(TAB_STORAGE_KEY, v); } catch { /* ignore */ }
}

const EMPTY_FILTER = { account_id: 0, unsub_only: 0, verdict: '', q: '', fingerprint: '', page: 1, hide_quarantine: 1, hide_blocked: 1 };

function initialFilterFromUrl() {
  try {
    const p = new URLSearchParams(window.location.search);
    const fp = p.get('fingerprint');
    if (fp && /^[a-f0-9]{16}$/.test(fp)) {
      // Kampagnen-Filter aktiviert Quarantaene-/Blocked-Rows, sonst wuerde die
      // Kampagne bei bereits quarantaenisierten Mails leer wirken.
      return { ...EMPTY_FILTER, fingerprint: fp, hide_quarantine: 0, hide_blocked: 0 };
    }
  } catch { /* ignore */ }
  return EMPTY_FILTER;
}

export default function Inbox({ me }) {
  const [accounts, setAccounts]     = useState([]);
  const [filter, setFilter]         = useState(initialFilterFromUrl);
  const [tab, setTab]               = useState(loadTab);
  const [filtersOpen, setFiltersOpen] = useState(false);
  const [stats, setStats]           = useState(null);
  const [pulling, setPulling]       = useState(false);
  const [pullFlash, setPullFlash]   = useState(null);

  const loadAccounts = useCallback(async () => {
    const { body } = await apiGet('accounts');
    if (body && body.ok) setAccounts(body.items);
  }, []);

  const loadStats = useCallback(async (accountId) => {
    const qs = accountId ? `?account_id=${accountId}` : '';
    const { body } = await apiGet('inbox/stats' + qs);
    if (body && body.ok) setStats(body.stats);
  }, []);

  useEffect(() => { loadAccounts(); }, [loadAccounts]);

  // Sobald Accounts geladen sind: aktives Konto festlegen — gespeicherte Auswahl,
  // sonst erstes aktives Konto. Kein "alle Konten"-Modus mehr, damit Mails aus
  // verschiedenen Postfaechern nicht vermischt in einer Ansicht auftauchen.
  useEffect(() => {
    if (!accounts.length) return;
    if (filter.account_id && accounts.some((a) => a.id === filter.account_id)) return;
    const stored  = loadStoredAccountId();
    const preferred = stored && accounts.some((a) => a.id === stored) ? stored : (accounts.find((a) => a.status === 'active') || accounts[0]).id;
    setFilter((f) => ({ ...f, account_id: preferred, page: 1 }));
  }, [accounts]);

  // Stats folgen dem aktiven Konto.
  useEffect(() => { loadStats(filter.account_id); }, [loadStats, filter.account_id]);

  useEffect(() => {
    if (!pullFlash) return;
    const t = setTimeout(() => setPullFlash(null), 5000);
    return () => clearTimeout(t);
  }, [pullFlash]);

  const switchAccount = (id) => {
    if (id === filter.account_id) return;
    saveStoredAccountId(id);
    setFilter((f) => ({ ...f, account_id: id, page: 1 }));
  };

  const switchTab = (t) => {
    if (t === tab) return;
    setTab(t);
    saveTab(t);
    setFilter((f) => ({ ...f, page: 1 }));
  };

  const activeAccount     = accounts.find((a) => a.id === filter.account_id) || null;
  const activeFilterCount = countActive(filter);

  const pullAll = async () => {
    if (!accounts.length) { setPullFlash({ type: 'err', msg: 'Erst ein Postfach anlegen.' }); return; }
    setPulling(true);
    try {
      // Nur das aktive Konto pullen, sonst waere der Button irrefuehrend:
      // Anzeige zeigt Postfach A, Button holt auch B, C, D ab.
      const active = accounts.find((a) => a.id === filter.account_id);
      if (!active) { setPullFlash({ type: 'err', msg: 'Kein Konto ausgewählt.' }); return; }
      const { body } = await apiPost(`accounts/${active.id}/pull`);
      // scanned kommt seit Plugin v0.25.0 mit — Backend scannt neue Mails jetzt
      // direkt im Pull statt asynchron via Cron.
      const scanned = body.scanned ?? 0;
      const msg = `${active.label || active.host}: ` + (body.ok
        ? `+${body.fetched} (dup ${body.duplicates}${body.fetched > 0 ? `, ${scanned} gescannt` : ''})`
        : `Fehler ${body.error}`);
      setPullFlash({ type: body.ok ? 'ok' : 'err', msg });
      loadStats(filter.account_id);
      setFilter((f) => ({ ...f }));
    } finally {
      setPulling(false);
    }
  };

  return (
    <PageShell>
      <PageTopbar kicker="MAILGUARD · INBOX" user={me?.email} />

      <Section>
        <SectionHeader
          num="001"
          title={activeAccount ? `INBOX · ${(activeAccount.label || activeAccount.host || '').toUpperCase()}` : 'INBOX · ALLE'}
          counter={stats ? `${(stats.total || 0).toLocaleString('de-DE')} MAILS` : null}
          right={
            <button
              className="mg-btn mg-btn--primary"
              style={{ fontSize: '0.75rem', letterSpacing: '0.08em' }}
              disabled={pulling || !filter.account_id}
              onClick={pullAll}
            >
              {pulling ? '…' : '↓ JETZT ABHOLEN'}
            </button>
          }
        />
      </Section>

      {pullFlash && (
        <div className={'mg-card' + (pullFlash.type === 'err' ? ' mg-error' : '')} style={{ padding: '10px 14px' }}>
          {pullFlash.msg}
        </div>
      )}

      <AccountTabs accounts={accounts} activeId={filter.account_id} onSwitch={switchAccount} />

      {stats && (
        <div className="mg-dash__hero mg-dash__hero--compact">
          <HeroStat value={stats.total}       label="MAILS GESAMT" />
          <HeroStat value={stats.has_unsub}   label="NEWSLETTER" />
          <HeroStat value={stats.clean}       label="CLEAN"       tone="ok" />
          <HeroStat value={stats.suspicious}  label="SUSPICIOUS"  tone="warn" />
          <HeroStat value={stats.dangerous}   label="DANGEROUS"   tone="warn" />
          <HeroStat value={stats.pending_scan} label="SCAN PENDING" />
        </div>
      )}

      {filter.fingerprint && (
        <div className="mg-card" style={{ borderLeft: '4px solid var(--mg-accent, #666)', padding: '10px 14px', display: 'flex', gap: 10, alignItems: 'center' }}>
          <span style={{ fontSize: 20 }} aria-hidden>📇</span>
          <div style={{ flex: 1 }}>
            <strong>Kampagnen-Filter aktiv</strong>
            <div className="mg-muted mg-tiny">Fingerprint: <code>{filter.fingerprint}</code></div>
          </div>
          <button
            className="mg-btn"
            onClick={() => {
              try { window.history.replaceState({}, '', window.location.pathname); } catch { /* ignore */ }
              setFilter({ ...EMPTY_FILTER, account_id: filter.account_id });
            }}
          >Filter zurücksetzen</button>
        </div>
      )}

      <div className="mg-card mg-toolbar">
        <div className="mg-inbox__toolbar" role="tablist">
          <div className="mg-tabs-mono" role="group" aria-label="Ansicht">
            <button
              className={'mg-tabs-mono__btn' + (tab === 'chrono' ? ' mg-tabs-mono__btn--active' : '')}
              role="tab" aria-selected={tab === 'chrono'}
              onClick={() => switchTab('chrono')}
            >
              <span className="mg-tabs-mono__label">CHRONO</span>
            </button>
            <button
              className={'mg-tabs-mono__btn' + (tab === 'senders' ? ' mg-tabs-mono__btn--active' : '')}
              role="tab" aria-selected={tab === 'senders'}
              onClick={() => switchTab('senders')}
            >
              <span className="mg-tabs-mono__label">ABSENDER</span>
            </button>
          </div>
          <button
            className={'mg-btn mg-inbox__filter-btn' + (filtersOpen ? ' mg-inbox__filter-btn--active' : '')}
            aria-expanded={filtersOpen}
            onClick={() => setFiltersOpen((v) => !v)}
            style={{ fontSize: '0.72rem', letterSpacing: '0.1em' }}
          >
            ⌕ FILTER{activeFilterCount > 0 ? ` · ${activeFilterCount}` : ''}
          </button>
        </div>

        <div className={'mg-filter-sheet' + (filtersOpen ? ' mg-filter-sheet--open' : '')}>
          <div className="mg-filter-bar">
            <label className="mg-filter-bar__field mg-filter-bar__field--select" title="Nach Scan-Verdict filtern">
              <span>🏷</span>
              <select value={filter.verdict} onChange={(e) => setFilter({ ...filter, verdict: e.target.value, page: 1 })}>
                <option value="">Alle Verdicts</option>
                <option value="risky">⚠ verdächtig+gefährlich</option>
                <option value="dangerous">nur gefährlich</option>
                <option value="suspicious">nur verdächtig</option>
                <option value="clean">nur sauber</option>
                <option value="unscanned">noch nicht gescannt</option>
              </select>
            </label>

            <label className="mg-filter-bar__field mg-filter-bar__field--search" title="Volltext-Suche in Subject, Absender und Body-Preview">
              <span>🔍</span>
              <input type="search" placeholder="Subject, Absender, Text…" value={filter.q} onChange={(e) => setFilter({ ...filter, q: e.target.value, page: 1 })} />
            </label>

            <label className={'mg-filter-pill' + (filter.unsub_only ? ' mg-filter-pill--active' : '')} title="Nur Mails mit List-Unsubscribe-Header anzeigen">
              <input type="checkbox" checked={!!filter.unsub_only} onChange={(e) => setFilter({ ...filter, unsub_only: e.target.checked ? 1 : 0, page: 1 })} />
              <span className="mg-filter-pill__icon">📧</span>
              Newsletter
            </label>

            <label className={'mg-filter-pill' + (filter.hide_quarantine ? ' mg-filter-pill--active' : '')} title="Automatisch quarantinierte Mails ausblenden — 24h widerrufbar unter Aktionen">
              <input type="checkbox" checked={!!filter.hide_quarantine} onChange={(e) => setFilter({ ...filter, hide_quarantine: e.target.checked ? 1 : 0, page: 1 })} />
              <span className="mg-filter-pill__icon">🛡</span>
              Quarantäne
            </label>

            <label className={'mg-filter-pill' + (filter.hide_blocked ? ' mg-filter-pill--active' : '')} title="Mails von per Blacklist blockierten Absendern ausblenden">
              <input type="checkbox" checked={!!filter.hide_blocked} onChange={(e) => setFilter({ ...filter, hide_blocked: e.target.checked ? 1 : 0, page: 1 })} />
              <span className="mg-filter-pill__icon">⛔</span>
              Blockierte
            </label>

            {activeFilterCount > 0 && (
              <button className="mg-filter-bar__reset" onClick={() => setFilter((f) => ({ ...EMPTY_FILTER, account_id: f.account_id }))}>
                × Zurücksetzen
              </button>
            )}
          </div>
        </div>
      </div>

      {tab === 'chrono'
        ? <ChronoList filter={filter} setFilter={setFilter} onReload={loadStats} />
        : <SenderList  filter={filter} setFilter={setFilter} onReload={loadStats} />}
    </PageShell>
  );
}

function countActive(f) {
  // account_id ist jetzt implizit im Tab, nicht mehr im Filter-Sheet — nicht zaehlen.
  let n = 0;
  if (f.verdict)    n++;
  if (f.q)          n++;
  if (f.unsub_only) n++;
  // hide_quarantine=1 ist Default → nur zaehlen wenn ausgeschaltet.
  if (!f.hide_quarantine) n++;
  if (!f.hide_blocked)    n++;
  return n;
}

/* -------------------------------------------------------------------------- */
/* Chronologisch (bestehende Liste)                                           */
/* -------------------------------------------------------------------------- */

function ChronoList({ filter, setFilter, onReload }) {
  const [data, setData]     = useState({ items: [], total: 0, per_page: 25 });
  const [loading, setLoading] = useState(false);
  const [busy, setBusy]     = useState({});
  const [expanded, setExpanded] = useState(null);
  const [error, setError]   = useState(null);
  // Blacklist-Ausblenden: Mails von Absendern die in einer Blacklist-Regel
  // stehen werden per Default weggefiltert — sonst sieht der Nutzer die
  // Nachrichten weiterhin obwohl er 'blockiert' geklickt hat.
  const [blacklist, setBlacklist] = useState({ addrs: new Set(), domains: new Set() });
  const [whitelist, setWhitelist] = useState({ addrs: new Set(), domains: new Set() });
  // MailGuard-Vorschlag pro Absender (Whitelist/Blacklist bei wiederholtem
  // User-Verhalten). Client-Dismissal wird zusaetzlich in dismissedSug
  // gehalten, damit ein "X"-Klick den Chip bis zum Reload ausblendet.
  const [suggestions, setSuggestions] = useState({});
  const [dismissedSug, setDismissedSug] = useState(new Set());

  const load = useCallback(async () => {
    setLoading(true); setError(null);
    try {
      const qs = buildQS(filter);
      const [msg, rules, sug] = await Promise.all([
        apiGet('inbox/messages?' + qs.toString()),
        apiGet('rules'),
        apiGet('senders/suggestions'),
      ]);
      if (msg.status >= 400) setError('HTTP ' + msg.status);
      else setData(msg.body);
      if (rules.status === 200 && rules.body && rules.body.ok) {
        const items = rules.body.items || [];
        const blAddrs = new Set(), blDomains = new Set();
        const wlAddrs = new Set(), wlDomains = new Set();
        for (const r of items) {
          if (!r.pattern) continue;
          const p = r.pattern.toLowerCase();
          if (r.kind === 'blacklist') {
            if (r.match_type === 'from_addr')   blAddrs.add(p);
            if (r.match_type === 'from_domain') blDomains.add(p);
          } else if (r.kind === 'whitelist') {
            if (r.match_type === 'from_addr')   wlAddrs.add(p);
            if (r.match_type === 'from_domain') wlDomains.add(p);
          }
        }
        setBlacklist({ addrs: blAddrs, domains: blDomains });
        setWhitelist({ addrs: wlAddrs, domains: wlDomains });
      }
      if (sug.status === 200 && sug.body && sug.body.ok) {
        const map = {};
        for (const s of sug.body.items || []) { map[s.from_addr] = s; }
        setSuggestions(map);
      }
    } catch (e) { setError(String(e)); }
    finally { setLoading(false); }
  }, [filter]);

  useEffect(() => { load(); }, [load]);

  const reloadAll = () => { load(); onReload(); };
  const [rowFlash, setRowFlash] = useState(null);
  const { dialogElement: msgPurgeDialog, requestPurge } = useMsgPurgeDialog(() => reloadAll(), setRowFlash);
  const { dialogElement: rowConfirmDialog, requestConfirm } = useRowConfirmDialog();
  useEffect(() => {
    if (!rowFlash) return;
    const t = setTimeout(() => setRowFlash(null), 5000);
    return () => clearTimeout(t);
  }, [rowFlash]);
  const handlers = useRowHandlers(busy, setBusy, reloadAll, requestPurge, requestConfirm, setRowFlash);
  const totalPages = Math.max(1, Math.ceil((data.total || 0) / (data.per_page || 25)));

  return (
    <>
      {error && <div className="mg-card mg-error">{error}</div>}
      {rowFlash && (
        <div className={'mg-card' + (rowFlash.type === 'err' ? ' mg-error' : '')} style={{ marginBottom: 8, display: 'flex', alignItems: 'center', gap: 12 }}>
          <span style={{ flex: 1 }}>{rowFlash.msg}</span>
          {rowFlash.undo && <button className="mg-btn" style={{ flexShrink: 0 }} onClick={() => { setRowFlash(null); rowFlash.undo(); }}>↶ Rückgängig</button>}
        </div>
      )}
      {loading && data.items.length === 0 && <div className="mg-card">Lade …</div>}
      {!loading && data.items.length === 0 && (
        <div className="mg-card mg-muted">
          Noch keine Mails hier. Klicke auf „↓ Jetzt abholen“, dann laden wir deine neuesten Nachrichten.
        </div>
      )}
      {data.items.length > 0 && (() => {
        // Clientseitige Filter: quarantinierte und blockierte Absender werden
        // per Default versteckt. Der /inbox/messages-Endpoint liefert sie
        // weiterhin mit, wir blenden nur die Anzeige aus.
        const isBlocked = (m) => {
          const addr = (m.from_addr || '').toLowerCase();
          if (!addr) return false;
          if (blacklist.addrs.has(addr)) return true;
          const at = addr.lastIndexOf('@');
          if (at < 0) return false;
          return blacklist.domains.has(addr.slice(at + 1));
        };
        const isWhitelisted = (m) => {
          const addr = (m.from_addr || '').toLowerCase();
          if (!addr) return false;
          if (whitelist.addrs.has(addr)) return true;
          const at = addr.lastIndexOf('@');
          if (at < 0) return false;
          return whitelist.domains.has(addr.slice(at + 1));
        };
        const quarantinedCount = data.items.filter((m) => !!m.quarantine_action_id).length;
        const blockedCount     = data.items.filter(isBlocked).length;
        const visible = data.items.filter((m) => {
          if (filter.hide_quarantine && m.quarantine_action_id) return false;
          if (filter.hide_blocked    && isBlocked(m))            return false;
          return true;
        });
        const hiddenParts = [];
        if (filter.hide_quarantine && quarantinedCount > 0)
          hiddenParts.push(`${quarantinedCount} in Quarantäne`);
        if (filter.hide_blocked && blockedCount > 0)
          hiddenParts.push(`${blockedCount} von blockierten Absendern`);
        return (
          <>
            {hiddenParts.length > 0 && (
              <div className="mg-card mg-muted" style={{ padding: '8px 12px', fontSize: 13 }}>
                🛡 {hiddenParts.join(', ')} ausgeblendet — Filter oben umschalten.
              </div>
            )}
            {visible.length === 0 ? (
              <div className="mg-card mg-muted">Alle Mails auf dieser Seite sind ausgeblendet.</div>
            ) : (
              <div className="mg-stack">
                {visible.map((m) => {
                  const addr = (m.from_addr || '').toLowerCase();
                  const sug = addr && !dismissedSug.has(addr) ? suggestions[addr] : null;
                  return (
                    <Row
                      key={m.id} m={m}
                      expanded={expanded === m.id}
                      busy={busy[m.id]}
                      whitelisted={isWhitelisted(m)}
                      suggestion={sug}
                      onDismissSuggestion={() => setDismissedSug((s) => { const n = new Set(s); n.add(addr); return n; })}
                      onApplySuggestion={async () => {
                        if (!sug) return;
                        setBusy((b) => ({ ...b, [m.id]: 'sug' }));
                        try {
                          await apiPost('rules', { kind: sug.kind, match_type: 'from_addr', pattern: sug.from_addr });
                          reloadAll();
                        } finally {
                          setBusy((b) => { const n = { ...b }; delete n[m.id]; return n; });
                        }
                      }}
                      onToggle={() => setExpanded(expanded === m.id ? null : m.id)}
                      {...handlers.for(m)}
                    />
                  );
                })}
              </div>
            )}
          </>
        );
      })()}
      {totalPages > 1 && (
        <div className="mg-card mg-pager">
          <button className="mg-btn" disabled={filter.page <= 1} onClick={() => setFilter({ ...filter, page: filter.page - 1 })}>‹ Zurück</button>
          {' '}Seite {filter.page} / {totalPages}{' '}
          <button className="mg-btn" disabled={filter.page >= totalPages} onClick={() => setFilter({ ...filter, page: filter.page + 1 })}>Weiter ›</button>
        </div>
      )}
      {msgPurgeDialog}
      {rowConfirmDialog}
    </>
  );
}

/* -------------------------------------------------------------------------- */
/* Nach Absender (SenderList + Accordion)                                     */
/* -------------------------------------------------------------------------- */

function SenderList({ filter, setFilter, onReload }) {
  const [data, setData]       = useState({ items: [], total: 0, per_page: 50 });
  const [loading, setLoading] = useState(false);
  const [error, setError]     = useState(null);
  // Pro from_addr: {loading:bool, items:[], expanded:bool}
  const [groups, setGroups]   = useState({});
  const [busy, setBusy]       = useState({});
  const [senderBusy, setSenderBusy] = useState({});
  const [expandedMsg, setExpandedMsg] = useState(null);
  const [purgeTarget, setPurgeTarget] = useState(null); // { from_addr, msg_count, domain }
  const [purgeAlsoDomain, setPurgeAlsoDomain] = useState(false);
  const [purgeCreateRule, setPurgeCreateRule] = useState(false);
  const [suggestions, setSuggestions] = useState([]);
  const [dismissedSug, setDismissedSug] = useState({});
  const [busySug, setBusySug] = useState(null);
  const [sugFlash, setSugFlash] = useState(null);
  const [sugErr, setSugErr] = useState(null);
  const [senderDialog, setSenderDialog] = useState(null);
  const [senderFlash, setSenderFlash] = useState(null);

  useEffect(() => {
    if (!senderFlash) return;
    const t = setTimeout(() => setSenderFlash(null), 5000);
    return () => clearTimeout(t);
  }, [senderFlash]);

  const load = useCallback(async () => {
    setLoading(true); setError(null);
    try {
      const qs = buildQS(filter, 50);
      const { body, status } = await apiGet('inbox/senders?' + qs.toString());
      if (status >= 400) setError('HTTP ' + status);
      else setData(body);
    } catch (e) { setError(String(e)); }
    finally { setLoading(false); }
  }, [filter]);

  useEffect(() => { load(); }, [load]);
  // Nach Filter-Wechsel Group-Cache invalidieren, damit alte Sender-Details nicht falsch bleiben.
  useEffect(() => { setGroups({}); }, [filter.account_id, filter.verdict, filter.q, filter.unsub_only]);

  const loadSuggestions = useCallback(async () => {
    try {
      const { body } = await apiGet('inbox/pattern-suggestions?window_hours=72');
      setSuggestions((body && body.ok) ? (body.items || []) : []);
    } catch { /* still, kein Blocker */ }
  }, []);
  useEffect(() => { loadSuggestions(); }, [loadSuggestions]);

  const applySuggestion = async (sug) => {
    setBusySug(sug.id); setSugFlash(null); setSugErr(null);
    try {
      const { status, body } = await apiPost('rules', {
        kind: sug.kind,
        match_type: sug.match_type,
        pattern: sug.pattern,
        note: `Aus Vorschlag: ${sug.reason_text}`.slice(0, 250),
      });
      if (status === 201 || (body && body.ok)) {
        setSugFlash(`Regel angelegt: ${sug.match_type} = ${sug.pattern}`);
        setDismissedSug((d) => ({ ...d, [sug.id]: true }));
        await Promise.all([load(), loadSuggestions()]);
      } else {
        setSugErr(body?.error || ('HTTP ' + status));
      }
    } catch { setSugErr('Netzwerkfehler.'); }
    finally { setBusySug(null); }
  };
  const dismissSuggestion = (sug) => setDismissedSug((d) => ({ ...d, [sug.id]: true }));
  const visibleSug = suggestions.filter((s) => !dismissedSug[s.id]);

  const reloadAll = () => { load(); onReload(); };

  const loadGroup = useCallback(async (from_addr) => {
    setGroups((g) => ({ ...g, [from_addr]: { ...(g[from_addr] || {}), loading: true, expanded: true } }));
    try {
      const qs = new URLSearchParams();
      qs.set('from_addr', from_addr);
      qs.set('per_page', 50);
      const { body } = await apiGet('inbox/messages?' + qs.toString());
      setGroups((g) => ({ ...g, [from_addr]: { loading: false, expanded: true, items: (body && body.items) || [] } }));
    } catch (e) {
      setGroups((g) => ({ ...g, [from_addr]: { loading: false, expanded: true, items: [], error: String(e) } }));
    }
  }, []);

  const toggleGroup = (from_addr) => {
    const g = groups[from_addr];
    if (g && g.items) {
      // schon geladen → nur expanded-flip
      setGroups((prev) => ({ ...prev, [from_addr]: { ...g, expanded: !g.expanded } }));
    } else {
      loadGroup(from_addr);
    }
  };

  const reloadGroup = (from_addr) => loadGroup(from_addr);

  const unsubSender = async (from_addr) => {
    setSenderBusy((b) => ({ ...b, [from_addr]: 'unsub' }));
    let delegated = false;
    try {
      const { body, status } = await apiPost('subscriptions/unsubscribe', { from_addr });
      const manualUrl = safeExternalUrl(body.manual_url || (body.api && body.api.manual_url));
      if (body.needs_manual && manualUrl) {
        window.open(manualUrl, '_blank', 'noopener');
      } else if (body.reason === 'endpoints_dead') {
        delegated = true;
        const cause = body.dead_cause === 'http'
          ? 'Die Abmelde-URL antwortet dauerhaft mit einem Fehler (Kampagne abgelaufen oder Endpoint zurückgezogen).'
          : 'Die Abmelde-Adressen sind im DNS nicht mehr erreichbar.';
        setSenderDialog({
          title: 'Abmeldung nicht möglich',
          description: `${from_addr} lässt sich nicht regulär abmelden. ${cause} Stattdessen direkt blockieren? Eine Blacklist-Regel wird angelegt; bestehende Mails bleiben unverändert.`,
          confirmLabel: '⛔ Blockieren',
          confirmStyle: { background: 'var(--mg-err)', color: '#fff' },
          onConfirm: async () => {
            setSenderDialog(null);
            setSenderBusy((b) => ({ ...b, [from_addr]: 'block' }));
            try {
              const { body: b2, status: s2 } = await apiPost('inbox/senders/block', { from_addr });
              if (s2 !== 200 || !b2.ok)    setSenderFlash({ type: 'err', msg: 'Blockieren hat nicht geklappt: ' + (b2.error || s2) });
              else if (b2.existed)         setSenderFlash({ type: 'ok', msg: 'ℹ Sender war bereits blockiert.' });
              else                         setSenderFlash({ type: 'ok', msg: '✔ Sender blockiert.' });
              reloadAll();
            } finally {
              setSenderBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
            }
          },
          onCancel: () => { setSenderDialog(null); reloadAll(); },
        });
      } else if (body.already) {
        setSenderFlash({ type: 'ok', msg: 'ℹ Bereits abgemeldet — kein neuer Versuch nötig.' });
      } else if (body.ok) {
        setSenderFlash({ type: 'ok', msg: `✔ Abgemeldet (${(body.api && body.api.status) || 'ok'})` });
      } else {
        setSenderFlash({ type: 'err', msg: formatUnsubError(body, status) });
      }
      if (!delegated) reloadAll();
    } finally {
      if (!delegated) setSenderBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
    }
  };

  const blockSender = (from_addr) => {
    setSenderDialog({
      title: 'Absender blockieren?',
      description: `${from_addr} wird auf die Blacklist gesetzt. Künftige Mails werden als gefährlich eingestuft — bei aktivierter Auto-Quarantäne automatisch verschoben. Bestehende Mails bleiben unverändert.`,
      confirmLabel: '⛔ Blockieren',
      confirmStyle: { background: 'var(--mg-err)', color: '#fff' },
      onConfirm: async () => {
        setSenderDialog(null);
        setSenderBusy((b) => ({ ...b, [from_addr]: 'block' }));
        try {
          const { body, status } = await apiPost('inbox/senders/block', { from_addr });
          if (status !== 200 || !body.ok) setSenderFlash({ type: 'err', msg: 'Blockieren hat nicht geklappt: ' + (body.error || status) });
          else if (body.existed) setSenderFlash({ type: 'ok', msg: 'ℹ Sender war bereits blockiert.' });
          else setSenderFlash({ type: 'ok', msg: '✔ Sender blockiert.' });
          reloadAll();
        } finally {
          setSenderBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
        }
      },
    });
  };

  // Ein-Klick-Auto-Vernichten. Legt blacklist from_addr mit action=purge an
  // (bzw. hebt eine bestehende quarantine-Regel per UPDATE hoch). Zukuenftige
  // Mails werden dann beim Scan direkt per IMAP EXPUNGE geloescht — kein
  // Papierkorb, keine Quarantaene. Undo geht ueber "Blockierung rueckgaengig"
  // (loescht die Regel ganz). Bestehende Mails bleiben unangetastet — dafuer
  // ist der "💥 Sender vernichten"-Button rechts daneben.
  const autoPurgeSender = (from_addr) => {
    setSenderDialog({
      title: `Auto-Vernichten für ${from_addr}?`,
      description: 'Künftige Mails werden direkt beim Scan endgültig gelöscht — kein Papierkorb, kein Undo. Aufheben später per "↺ Blockierung rückgängig". Bestehende Mails bleiben unverändert.',
      confirmLabel: '🚫 Aktivieren',
      confirmStyle: { background: 'var(--mg-err)', color: '#fff' },
      onConfirm: async () => {
        setSenderDialog(null);
        setSenderBusy((b) => ({ ...b, [from_addr]: 'auto_purge' }));
        try {
          const { body, status } = await apiPost('inbox/senders/block', { from_addr, action: 'purge' });
          if (status !== 200 || !body.ok) setSenderFlash({ type: 'err', msg: 'Auto-Vernichten hat nicht geklappt: ' + (body.error || status) });
          else if (body.upgraded) setSenderFlash({ type: 'ok', msg: '✔ Auf Auto-Vernichten hochgestuft.' });
          else if (body.existed) setSenderFlash({ type: 'ok', msg: 'ℹ Regel war bereits auf Auto-Vernichten.' });
          else setSenderFlash({ type: 'ok', msg: '✔ Auto-Vernichten aktiviert.' });
          reloadAll();
        } finally {
          setSenderBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
        }
      },
    });
  };

  // Domain-Block bzw. Whitelist per POST /rules. Nutzt die Rules-Engine
  // direkt, weil /inbox/senders/block nur from_addr kennt.
  const addSenderRule = (from_addr, kind, matchType, busyKey) => {
    const addr = String(from_addr || '').toLowerCase().trim();
    if (!addr) { setSenderFlash({ type: 'err', msg: 'Kein Absender bekannt.' }); return; }
    const pattern = matchType === 'from_domain'
      ? addr.slice(addr.lastIndexOf('@') + 1)
      : addr;
    if (!pattern) { setSenderFlash({ type: 'err', msg: 'Kein gültiges Muster ableitbar.' }); return; }
    const scope = matchType === 'from_domain' ? `*@${pattern}` : pattern;
    const listName = kind === 'whitelist' ? 'Whitelist' : 'Blacklist';
    const note  = kind === 'whitelist'
      ? 'Scan-Ergebnisse werden übersteuert — nicht mehr als gefährlich markiert.'
      : 'Künftige Mails werden als gefährlich eingestuft (Auto-Quarantäne ggf. aktiv).';
    setSenderDialog({
      title: `${scope} ${kind === 'whitelist' ? 'als sicher einstufen' : 'blockieren'}?`,
      description: `${note} Bereits vorhandene Mails bleiben unverändert.`,
      confirmLabel: kind === 'whitelist' ? '✓ In Whitelist' : '⛔ In Blacklist',
      confirmStyle: kind === 'whitelist'
        ? { background: 'var(--mg-ok)', color: '#fff' }
        : { background: 'var(--mg-err)', color: '#fff' },
      onConfirm: async () => {
        setSenderDialog(null);
        setSenderBusy((b) => ({ ...b, [from_addr]: busyKey }));
        try {
          const { body, status } = await apiPost('rules', {
            kind, match_type: matchType, pattern,
            note: 'Aus Absender-Übersicht',
          });
          if ((status === 200 || status === 201) && body && body.ok) {
            setSenderFlash({ type: 'ok', msg: `✔ ${scope} in ${listName} eingetragen.` });
          } else {
            setSenderFlash({ type: 'err', msg: 'Regel-Anlage hat nicht geklappt: ' + ((body && body.error) || status) });
          }
          reloadAll();
        } finally {
          setSenderBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
        }
      },
    });
  };
  const blockDomain     = (from_addr) => addSenderRule(from_addr, 'blacklist', 'from_domain', 'bl_domain');
  const whitelistAddr   = (from_addr) => addSenderRule(from_addr, 'whitelist', 'from_addr',  'wl_addr');
  const whitelistDomain = (from_addr) => addSenderRule(from_addr, 'whitelist', 'from_domain', 'wl_domain');

  // Rueckgaengig — loescht die vorhandene Block-/Whitelist-Regel via
  // Rule-ID aus der SenderIndex-Response. Kein zweiter Roundtrip auf /rules.
  const undoSenderRule = (sender, kind) => {
    const from_addr = sender.from_addr;
    const ruleId = kind === 'blacklist' ? sender.block_rule_id : sender.whitelist_rule_id;
    if (!ruleId) { setSenderFlash({ type: 'err', msg: 'Keine Regel gefunden — bereits entfernt?' }); reloadAll(); return; }
    const label = kind === 'blacklist' ? 'Blockierung' : 'Freigabe';
    setSenderDialog({
      title: `${label} für ${from_addr} aufheben?`,
      description: 'Die entsprechende Regel wird gelöscht. Bereits verarbeitete Mails bleiben unverändert.',
      confirmLabel: '↺ Aufheben',
      confirmStyle: {},
      onConfirm: async () => {
        setSenderDialog(null);
        setSenderBusy((b) => ({ ...b, [from_addr]: 'undo' }));
        try {
          const { body, status } = await apiDelete(`rules/${ruleId}`);
          if (status === 200 && body && body.ok) setSenderFlash({ type: 'ok', msg: `✔ ${label} für ${from_addr} aufgehoben.` });
          else if (status === 404) setSenderFlash({ type: 'ok', msg: 'ℹ Regel war bereits entfernt.' });
          else setSenderFlash({ type: 'err', msg: 'Aufheben hat nicht geklappt: ' + ((body && body.error) || status) });
          reloadAll();
        } finally {
          setSenderBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
        }
      },
    });
  };

  const openEradicateDialog = (from_addr, msg_count) => {
    const at = String(from_addr || '').lastIndexOf('@');
    const domain = at >= 0 ? String(from_addr).slice(at + 1).toLowerCase().trim() : '';
    setPurgeAlsoDomain(false);
    setPurgeCreateRule(false);
    setPurgeTarget({ from_addr, msg_count, domain });
  };
  const closeEradicateDialog = () => {
    setPurgeTarget(null);
    setPurgeAlsoDomain(false);
    setPurgeCreateRule(false);
  };

  const confirmEradicate = async () => {
    const t = purgeTarget;
    if (!t) return;
    const { from_addr, domain } = t;
    const alsoDomain = !!domain && purgeAlsoDomain;
    const createRule = purgeCreateRule;
    closeEradicateDialog();
    setSenderBusy((b) => ({ ...b, [from_addr]: 'eradicate' }));
    try {
      const { body, status } = await apiPost('subscriptions/eradicate', {
        from_addr,
        confirm: 'VERNICHTEN',
        create_purge_rule: createRule,
      });
      if (status === 422) {
        setSenderFlash({ type: 'err', msg: 'Abgebrochen: ' + (body.message || 'Bestätigung hat nicht geklappt.') });
        return;
      }
      let extra = '';
      if (alsoDomain) {
        const res = await apiPost('me/eradicate-domains', {
          domain,
          confirm: 'VERNICHTEN',
        });
        extra = res?.body?.ok
          ? ` ✔ Domain *@${domain} auf Auto-Vernichten gesetzt.`
          : ` ⚠ Domain-Auto-Vernichten hat nicht geklappt: ${res?.body?.message || 'unbekannter Fehler'}`;
      }
      setSenderFlash({ type: 'ok', msg: formatEradicateResult(body, from_addr) + extra });
      reloadAll();
    } finally {
      setSenderBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
    }
  };

  const { dialogElement: msgPurgeDialog, requestPurge } = useMsgPurgeDialog((from_addr) => {
    reloadAll();
    if (from_addr) reloadGroup(from_addr);
  }, setSenderFlash);
  const { dialogElement: rowConfirmDialog, requestConfirm } = useRowConfirmDialog();
  const handlers = useRowHandlers(busy, setBusy, (from_addr) => {
    reloadAll();
    if (from_addr) reloadGroup(from_addr);
  }, requestPurge, requestConfirm, setSenderFlash);

  const totalPages = Math.max(1, Math.ceil((data.total || 0) / (data.per_page || 50)));

  return (
    <>
      {visibleSug.length > 0 && (
        <div className="mg-card" style={{ marginBottom: 12, borderColor: 'var(--mg-accent, #6366f1)' }}>
          <div style={{ fontSize: 13, fontWeight: 600, marginBottom: 8, opacity: 0.85 }}>
            Muster-Vorschläge · letzte 72&nbsp;h
          </div>
          {sugFlash && <div className="mg-alert" style={{ marginBottom: 8 }}>{sugFlash}</div>}
          {sugErr && <div className="mg-alert mg-alert-err" style={{ marginBottom: 8 }}>{sugErr}</div>}
          <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
            {visibleSug.map((sug) => (
              <PortalSuggestionRow
                key={sug.id}
                sug={sug}
                busy={busySug === sug.id}
                onApply={() => applySuggestion(sug)}
                onDismiss={() => dismissSuggestion(sug)}
              />
            ))}
          </div>
        </div>
      )}
      {error && <div className="mg-card mg-error">{error}</div>}
      {senderFlash && (
        <div className={'mg-card' + (senderFlash.type === 'err' ? ' mg-error' : '')} style={{ marginBottom: 8, display: 'flex', alignItems: 'center', gap: 12 }}>
          <span style={{ flex: 1 }}>{senderFlash.msg}</span>
          {senderFlash.undo && <button className="mg-btn" style={{ flexShrink: 0 }} onClick={() => { setSenderFlash(null); senderFlash.undo(); }}>↶ Rückgängig</button>}
        </div>
      )}
      {loading && data.items.length === 0 && <div className="mg-card">Lade …</div>}
      {!loading && data.items.length === 0 && (
        <div className="mg-card mg-muted">
          Keine Absender gefunden — noch keine Mails abgeholt oder Filter zu eng.
        </div>
      )}
      {data.items.length > 0 && (
        <div className="mg-stack">
          {data.items.map((s) => {
            const g = groups[s.from_addr] || {};
            return (
              <SenderCard
                key={s.from_addr}
                sender={s}
                group={g}
                busy={senderBusy[s.from_addr]}
                onToggle={() => toggleGroup(s.from_addr)}
                onUnsub={() => unsubSender(s.from_addr)}
                onPurgeAll={() => openEradicateDialog(s.from_addr, s.msg_count)}
                onBlock={() => blockSender(s.from_addr)}
                onAutoPurge={() => autoPurgeSender(s.from_addr)}
                onBlockDomain={() => blockDomain(s.from_addr)}
                onWhitelistAddr={() => whitelistAddr(s.from_addr)}
                onWhitelistDomain={() => whitelistDomain(s.from_addr)}
                onUndoBlock={() => undoSenderRule(s, 'blacklist')}
                onUndoWhitelist={() => undoSenderRule(s, 'whitelist')}
                renderRow={(m) => (
                  <Row
                    key={m.id} m={m}
                    expanded={expandedMsg === m.id}
                    busy={busy[m.id]}
                    onToggle={() => setExpandedMsg(expandedMsg === m.id ? null : m.id)}
                    {...handlers.for(m, s.from_addr)}
                  />
                )}
              />
            );
          })}
        </div>
      )}
      {totalPages > 1 && (
        <div className="mg-card mg-pager">
          <button className="mg-btn" disabled={filter.page <= 1} onClick={() => setFilter({ ...filter, page: filter.page - 1 })}>‹ Zurück</button>
          {' '}Seite {filter.page} / {totalPages}{' '}
          <button className="mg-btn" disabled={filter.page >= totalPages} onClick={() => setFilter({ ...filter, page: filter.page + 1 })}>Weiter ›</button>
        </div>
      )}
      <PurgeConfirmDialog
        open={!!purgeTarget}
        title={purgeTarget ? `Absender ${purgeTarget.from_addr} vernichten?` : ''}
        description={purgeTarget && (
          <>
            <p style={{ margin: '0 0 8px' }}>Es passiert Folgendes:</p>
            <ul style={{ margin: '0 0 8px 18px', padding: 0 }}>
              <li>Best-effort Abmelde-Versuch beim Anbieter</li>
              <li>Blacklist-Regel angelegt (künftige Mails werden aussortiert)</li>
              <li>
                {purgeTarget.msg_count} Mail{purgeTarget.msg_count === 1 ? '' : 's'} werden per IMAP EXPUNGE endgültig gelöscht — <strong>kein Papierkorb, kein Undo</strong>.
              </li>
            </ul>
          </>
        )}
        extras={purgeTarget && purgeTarget.domain && (
          <label className="mg-row" style={{ gap: 8, alignItems: 'flex-start', fontSize: 14, margin: '12px 0 0', cursor: 'pointer' }}>
            <input
              type="checkbox"
              checked={purgeAlsoDomain}
              onChange={(e) => setPurgeAlsoDomain(e.target.checked)}
              style={{ marginTop: 2 }}
            />
            <span>
              Auch alle zukünftigen Mails von <strong className="mg-mono">*@{purgeTarget.domain}</strong> automatisch vernichten.
              {' '}Fängt Sub-Adress-Wechsel (news@, angebote@, …) ab, die die Sender-Regel nicht abdeckt.
            </span>
          </label>
        )}
        senderToggleLabel={purgeTarget ? (
          <>
            Absender <strong className="mg-mono">{purgeTarget.from_addr}</strong> künftig automatisch vernichten
            {' '}(statt in Quarantäne). Die Blacklist-Regel wird direkt mit Aktion <em>Vernichten</em> angelegt bzw. hochgestuft.
          </>
        ) : null}
        senderToggleChecked={purgeCreateRule}
        onSenderToggle={setPurgeCreateRule}
        onCancel={closeEradicateDialog}
        onConfirm={confirmEradicate}
      />
      {msgPurgeDialog}
      {senderDialog && (
        <SenderConfirmDialog
          dialog={senderDialog}
          onClose={() => setSenderDialog(null)}
        />
      )}
      {rowConfirmDialog}
    </>
  );
}

function SenderConfirmDialog({ dialog, onClose }) {
  if (!dialog) return null;
  const { title, description, confirmLabel = 'Bestätigen', confirmStyle = {}, onConfirm, onCancel } = dialog;
  const handleCancel = onCancel || onClose;
  return (
    <div
      role="dialog"
      aria-modal="true"
      style={{
        position: 'fixed', inset: 0,
        background: 'rgba(0,0,0,0.55)',
        display: 'flex', alignItems: 'center', justifyContent: 'center',
        zIndex: 1000, padding: 20,
        backdropFilter: 'blur(4px)',
      }}
      onClick={(e) => { if (e.target === e.currentTarget) handleCancel(); }}
    >
      <div style={{
        background: 'var(--mg-surface, #0e0e14)',
        border: '1px solid var(--mg-border)',
        borderRadius: 'var(--mg-radius-xl, 14px)',
        boxShadow: 'var(--mg-shadow-2)',
        maxWidth: 480, width: '100%', padding: 24,
      }}>
        <h2 style={{ fontSize: 17, margin: '0 0 12px', fontWeight: 600 }}>{title}</h2>
        {description && <div style={{ fontSize: 14, lineHeight: 1.6, opacity: 0.85 }}>{description}</div>}
        <div className="mg-row" style={{ gap: 8, justifyContent: 'flex-end', marginTop: 20 }}>
          <button className="mg-btn" onClick={handleCancel}>Abbrechen</button>
          <button className="mg-btn" onClick={onConfirm} style={confirmStyle}>{confirmLabel}</button>
        </div>
      </div>
    </div>
  );
}

function SenderCard({ sender, group, busy, onToggle, onUnsub, onPurgeAll, onBlock, onAutoPurge, onBlockDomain, onWhitelistAddr, onWhitelistDomain, onUndoBlock, onUndoWhitelist, renderRow }) {
  const s = sender;
  const [menuOpen, setMenuOpen] = useState(false);
  const menuRef = useRef(null);

  useEffect(() => {
    if (!menuOpen) return;
    const clickHandler = (e) => { if (menuRef.current && !menuRef.current.contains(e.target)) setMenuOpen(false); };
    const keyHandler = (e) => { if (e.key === 'Escape') setMenuOpen(false); };
    document.addEventListener('mousedown', clickHandler);
    document.addEventListener('keydown', keyHandler);
    return () => {
      document.removeEventListener('mousedown', clickHandler);
      document.removeEventListener('keydown', keyHandler);
    };
  }, [menuOpen]);

  const worst = s.worst_verdict;
  const worstClass = worst === 'dangerous' ? ' mg-sender--danger' : '';
  const canUnsub = s.has_unsub === 1 && !s.sender_unsubscribed;
  const isBlocked      = !!s.sender_blocked;
  const isPurgeBlocked = isBlocked && s.block_rule_action === 'purge';
  const isWhitelisted  = !!s.sender_whitelisted;

  const menuItems = [
    !isWhitelisted && !isBlocked && {
      label: '✓ Absender als sicher',
      busyKey: 'wl_addr',
      onClick: onWhitelistAddr,
      title: `Whitelist-Regel für ${s.from_addr}`,
    },
    {
      label: '✓ Domain als sicher',
      busyKey: 'wl_domain',
      onClick: onWhitelistDomain,
      title: 'Whitelist-Regel für die ganze Absender-Domain',
    },
    !isBlocked && {
      label: '⛔ Absender blockieren',
      busyKey: 'block',
      onClick: isWhitelisted ? null : onBlock,
      disabled: isWhitelisted,
      title: isWhitelisted ? 'Erst Freigabe aufheben' : `Blacklist-Regel für ${s.from_addr}`,
      danger: true,
    },
    !isPurgeBlocked && !isWhitelisted && {
      label: isBlocked ? '⚡ Hochstufen: Auto-Vernichten' : '🚫 Auto-Vernichten',
      busyKey: 'auto_purge',
      onClick: onAutoPurge,
      title: isBlocked ? 'Blockier-Regel auf Auto-Vernichten hochstufen' : `Künftige Mails direkt beim Scan endgültig löschen`,
      danger: true,
    },
    {
      label: '⛔ Domain blockieren',
      busyKey: 'bl_domain',
      onClick: onBlockDomain,
      title: 'Ganze Absender-Domain auf die Blacklist',
      danger: true,
    },
  ].filter(Boolean);

  return (
    <div className={'mg-card mg-sender' + worstClass}>
      <div className="mg-sender__head" role="button" tabIndex={0} onClick={onToggle}
           onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); onToggle(); } }}>
        <div className="mg-sender__from">
          <strong>{s.latest_from_name || s.from_addr_display || s.from_addr}</strong>
          {s.latest_from_name && <div className="mg-muted mg-tiny">{s.from_addr_display || s.from_addr}</div>}
        </div>
        <div className="mg-sender__subject">
          <span className="mg-muted mg-tiny">Zuletzt: </span>{s.latest_subject || '(kein Subject)'}
        </div>
        <div className="mg-sender__meta">
          <VerdictBadge verdict={worst === 'pending' ? '' : worst} status={worst === 'pending' ? 'pending' : 'done'} />
          <span className="mg-sender__count" title={s.msg_count + ' Mails'}>
            {s.msg_count} {s.msg_count === 1 ? 'Mail' : 'Mails'}
          </span>
          {s.has_unsub === 1 && (s.sender_unsubscribed
            ? <span className="mg-pill mg-pill--muted" title="Sender bereits abgemeldet">✓ abgemeldet</span>
            : <span className="mg-pill mg-pill--ok">Newsletter</span>)}
          {isBlocked && (isPurgeBlocked
            ? <span className="mg-pill mg-pill--err" title="Auto-Vernichten aktiv — künftige Mails werden direkt gelöscht">🚫 auto-vernichten</span>
            : <span className="mg-pill mg-pill--err" title="Blacklist-Regel aktiv">⛔ blockiert</span>)}
          {isWhitelisted && <span className="mg-pill mg-pill--ok" title="Whitelist-Regel aktiv">✓ erlaubt</span>}
          <span className="mg-muted mg-tiny">{fmtDate(s.latest_at)}</span>
          <span className={'mg-sender__chevron' + (group.expanded ? ' mg-sender__chevron--open' : '')} aria-hidden="true">▾</span>
        </div>
      </div>

      <div className="mg-sender__actions">
        {canUnsub && (
          <button
            className="mg-btn mg-btn--primary"
            disabled={!!busy}
            onClick={(e) => { e.stopPropagation(); onUnsub(); }}
            title={`Alle ${s.msg_count} Mails dieses Absenders abmelden`}
          >
            {busy === 'unsub' ? '…' : '✉ Newsletter abmelden'}
          </button>
        )}
        {isWhitelisted && (
          <button
            className="mg-btn"
            disabled={!!busy}
            onClick={(e) => { e.stopPropagation(); onUndoWhitelist && onUndoWhitelist(); }}
            title={`Whitelist-Regel für ${s.from_addr} aufheben`}
          >
            {busy === 'undo' ? '…' : '↺ Freigabe rückgängig'}
          </button>
        )}
        {isBlocked && (
          <button
            className="mg-btn mg-btn--warn"
            disabled={!!busy}
            onClick={(e) => { e.stopPropagation(); onUndoBlock && onUndoBlock(); }}
            title={isPurgeBlocked ? `Auto-Vernichten für ${s.from_addr} aufheben` : `Blockierung für ${s.from_addr} aufheben`}
          >
            {busy === 'undo' ? '…' : (isPurgeBlocked ? '↺ Auto-Vernichten aus' : '↺ Blockierung rückgängig')}
          </button>
        )}
        {menuItems.length > 0 && (
          <div style={{ display: 'contents' }} ref={menuRef}>
            <button
              className="mg-btn"
              disabled={!!busy}
              onClick={(e) => { e.stopPropagation(); setMenuOpen((o) => !o); }}
              title="Weitere Aktionen"
              aria-haspopup="true"
              aria-expanded={menuOpen}
            >
              ⋯
            </button>
            {menuOpen && (
              <div style={{
                flex: '1 0 100%',
                background: 'var(--mg-surface, #0e0e14)',
                border: '1px solid var(--mg-border)',
                borderRadius: 'var(--mg-radius-xl, 10px)',
                padding: 6,
                display: 'flex', flexDirection: 'column', gap: 2,
              }}>
                {menuItems.map((item, i) => (
                  <button
                    key={i}
                    className={'mg-btn' + (item.danger ? ' mg-btn--danger' : '')}
                    disabled={!!busy || item.disabled}
                    title={item.title}
                    onClick={(e) => {
                      e.stopPropagation();
                      setMenuOpen(false);
                      if (item.onClick && !item.disabled) item.onClick();
                    }}
                    style={{ width: '100%', textAlign: 'left', justifyContent: 'flex-start', marginBottom: i < menuItems.length - 1 ? 2 : 0 }}
                  >
                    {busy === item.busyKey ? '…' : item.label}
                  </button>
                ))}
              </div>
            )}
          </div>
        )}
        <button
          className="mg-btn mg-btn--danger"
          disabled={!!busy}
          onClick={(e) => { e.stopPropagation(); onPurgeAll(); }}
          title={`Abmelden + blockieren + alle ${s.msg_count} Mails ENDGÜLTIG löschen`}
        >
          {busy === 'eradicate' ? '…' : `💥 Vernichten (${s.msg_count})`}
        </button>
      </div>

      {group.expanded && (
        <div className="mg-sender__list">
          {group.loading && !group.items?.length && <div className="mg-muted">Lade Mails …</div>}
          {group.error && <div className="mg-error">{group.error}</div>}
          {!group.loading && group.items && group.items.length === 0 && (
            <div className="mg-muted">Keine Mails zu diesem Absender.</div>
          )}
          {group.items && group.items.map((m) => renderRow(m))}
        </div>
      )}
    </div>
  );
}

/* -------------------------------------------------------------------------- */
/* Shared: Row + Handlers                                                     */
/* -------------------------------------------------------------------------- */

// Generischer Promise-basierter Confirm-Dialog fuer useRowHandlers.
// requestConfirm({ title, description, confirmLabel, confirmStyle })
// gibt ein Promise<boolean> zurueck — true wenn bestaetigt.
function useRowConfirmDialog() {
  const [dialog, setDialog] = useState(null);
  const resolveRef = useRef(null);

  const requestConfirm = useCallback((config) => {
    return new Promise((resolve) => {
      resolveRef.current = resolve;
      setDialog(config);
    });
  }, []);

  const handle = (confirmed) => {
    const res = resolveRef.current;
    resolveRef.current = null;
    setDialog(null);
    res?.(confirmed);
  };

  const dialogElement = dialog ? (
    <SenderConfirmDialog
      dialog={{ ...dialog, onConfirm: () => handle(true), onCancel: () => handle(false) }}
      onClose={() => handle(false)}
    />
  ) : null;

  return { dialogElement, requestConfirm };
}

function useRowHandlers(busy, setBusy, reload, requestPurge, requestConfirm, showFlash) {
  // Reload akzeptiert optional from_addr, damit SenderList die Gruppe re-fetchen kann.
  const reloadRef = useRef(reload);
  reloadRef.current = reload;
  const purgeRef = useRef(requestPurge);
  purgeRef.current = requestPurge;
  const confirmRef = useRef(requestConfirm);
  confirmRef.current = requestConfirm;
  const flashRef = useRef(showFlash);
  flashRef.current = showFlash;
  const flash = (type, msg, undo) => flashRef.current?.({ type, msg, undo });
  return useMemo(() => ({
    for(m, from_addr = null) {
      const finish = () => reloadRef.current && reloadRef.current(from_addr || null);
      const confirm = (cfg) => confirmRef.current?.(cfg) ?? Promise.resolve(false);
      // Whitelist/Blacklist-Regel-Anlage aus einer Nachricht heraus.
      const addRule = async (kind, matchType) => {
        const addr = (m.from_addr || '').toLowerCase().trim();
        if (!addr) { flash('err', 'Kein Absender bekannt.'); return; }
        const pattern = matchType === 'from_domain'
          ? addr.slice(addr.lastIndexOf('@') + 1)
          : addr;
        if (!pattern) { flash('err', 'Kein gültiges Muster ableitbar.'); return; }
        const scope = matchType === 'from_domain' ? `*@${pattern}` : pattern;
        const listName = kind === 'whitelist' ? 'Whitelist' : 'Blacklist';
        const kindNote = kind === 'whitelist'
          ? 'Scan-Ergebnisse werden übersteuert — nicht mehr als gefährlich markiert.'
          : 'Künftige Mails werden als gefährlich eingestuft.';
        const ok = await confirm({
          title: `${scope} ${kind === 'whitelist' ? 'als sicher einstufen' : 'blockieren'}?`,
          description: `${kindNote} Bereits vorhandene Mails bleiben unverändert.`,
          confirmLabel: kind === 'whitelist' ? '✓ In Whitelist' : '⛔ In Blacklist',
          confirmStyle: kind === 'whitelist' ? { background: 'var(--mg-ok)', color: '#fff' } : { background: 'var(--mg-err)', color: '#fff' },
        });
        if (!ok) return;
        const busyKey = (kind === 'whitelist' ? 'wl_' : 'bl_') + (matchType === 'from_domain' ? 'domain' : 'addr');
        setBusy((b) => ({ ...b, [m.id]: busyKey }));
        try {
          const { body, status } = await apiPost('rules', { kind, match_type: matchType, pattern, note: 'Aus Nachricht ' + m.id });
          if ((status === 200 || status === 201) && body && body.ok) {
            flash('ok', `✔ ${scope} in ${listName} eingetragen.`);
          } else {
            flash('err', 'Regel-Anlage hat nicht geklappt: ' + ((body && body.error) || status));
          }
          finish();
        } finally { setBusy((b) => { const n = { ...b }; delete n[m.id]; return n; }); }
      };
      return {
        onWhitelistAddr:   () => addRule('whitelist', 'from_addr'),
        onWhitelistDomain: () => addRule('whitelist', 'from_domain'),
        onBlacklistAddr:   () => addRule('blacklist', 'from_addr'),
        onBlacklistDomain: () => addRule('blacklist', 'from_domain'),
        onAutoPurgeAddr: async () => {
          const addr = (m.from_addr || '').toLowerCase().trim();
          if (!addr) { flash('err', 'Kein Absender bekannt.'); return; }
          const ok = await confirm({
            title: `Auto-Vernichten für ${addr}?`,
            description: 'Künftige Mails werden direkt beim Scan endgültig gelöscht — kein Papierkorb. Aufheben in der Absender-Ansicht per "↺ Auto-Vernichten aus".',
            confirmLabel: '🚫 Aktivieren',
            confirmStyle: { background: 'var(--mg-err)', color: '#fff' },
          });
          if (!ok) return;
          setBusy((b) => ({ ...b, [m.id]: 'auto_purge' }));
          try {
            const { body, status } = await apiPost('inbox/senders/block', { from_addr: addr, action: 'purge' });
            if (status !== 200 || !body.ok) flash('err', 'Auto-Vernichten hat nicht geklappt: ' + (body.error || status));
            else if (body.upgraded) flash('ok', '✔ Auf Auto-Vernichten hochgestuft.');
            else if (body.existed)  flash('ok', 'ℹ Regel war bereits auf Auto-Vernichten.');
            else                    flash('ok', '✔ Auto-Vernichten aktiviert.');
            finish();
          } finally { setBusy((b) => { const n = { ...b }; delete n[m.id]; return n; }); }
        },
        onRescan: async () => {
          setBusy((b) => ({ ...b, [m.id]: 'rescan' }));
          try { await apiPost(`inbox/messages/${m.id}/rescan`); finish(); }
          finally { setBusy((b) => { const n = { ...b }; delete n[m.id]; return n; }); }
        },
        onUnsub: async () => {
          if (m.scan_verdict === 'dangerous') {
            const ok = await confirm({
              title: 'Mail als Phishing eingestuft',
              description: 'Diese Mail ist als gefährlich markiert. Trotzdem auf den Abmelde-Link klicken? (Empfehlung: Abbrechen)',
              confirmLabel: 'Trotzdem abmelden',
              confirmStyle: { background: 'var(--mg-err)', color: '#fff' },
            });
            if (!ok) return;
          }
          setBusy((b) => ({ ...b, [m.id]: 'unsub' }));
          try {
            const { body, status } = await apiPost(`inbox/messages/${m.id}/unsubscribe`, {});
            const manualUrl = safeExternalUrl(body.manual_url || (body.api && body.api.manual_url));
            if (body.needs_manual && manualUrl) {
              window.open(manualUrl, '_blank', 'noopener');
            } else if (body.reason === 'endpoints_dead' && m.from_addr) {
              const cause = body.dead_cause === 'http'
                ? 'Die Abmelde-URL antwortet dauerhaft mit einem Fehler (Kampagne abgelaufen oder Endpoint zurückgezogen).'
                : 'Die Abmelde-Adressen sind im DNS nicht mehr erreichbar.';
              const ok2 = await confirm({
                title: 'Abmeldung nicht möglich',
                description: `${m.from_addr} lässt sich nicht regulär abmelden. ${cause} Stattdessen direkt blockieren? Bestehende Mails bleiben unverändert.`,
                confirmLabel: '⛔ Blockieren',
                confirmStyle: { background: 'var(--mg-err)', color: '#fff' },
              });
              if (ok2) {
                const { body: b2, status: s2 } = await apiPost('inbox/senders/block', { from_addr: m.from_addr });
                if (s2 !== 200 || !b2.ok)  flash('err', 'Blockieren hat nicht geklappt: ' + (b2.error || s2));
                else if (b2.existed)        flash('ok', 'ℹ Sender war bereits blockiert.');
                else                        flash('ok', '✔ Sender blockiert.');
              }
            } else if (body.already) {
              flash('ok', 'ℹ Bereits abgemeldet — kein neuer Versuch nötig.');
            } else if (body.ok) {
              flash('ok', `✔ Abgemeldet (${(body.api && body.api.status) || 'ok'})`);
            } else {
              flash('err', formatUnsubError(body, status));
            }
            finish();
          } finally { setBusy((b) => { const n = { ...b }; delete n[m.id]; return n; }); }
        },
        onQuarantine: async () => {
          const score = m.scan_score;
          if (score === null || score < 70) {
            const ok = await confirm({
              title: 'Mail nicht eindeutig gefährlich',
              description: `Score: ${score ?? '–'}. Diese Mail ist nicht eindeutig als gefährlich eingestuft. Trotzdem in Quarantäne verschieben?`,
              confirmLabel: '🛡 Verschieben',
              confirmStyle: {},
            });
            if (!ok) return;
          }
          setBusy((b) => ({ ...b, [m.id]: 'quarantine' }));
          try {
            const { body, status } = await apiPost(`inbox/messages/${m.id}/quarantine`);
            if (status === 200 && body.ok) {
              const actionId = body.action_id;
              flash('ok', '✔ In Quarantäne verschoben.', actionId
                ? async () => { await apiPost(`actions/${actionId}/undo`); finish(); }
                : undefined);
            } else {
              flash('err', 'Quarantäne hat nicht geklappt: ' + (body.error || status) + (body.detail ? ' · ' + body.detail : ''));
            }
            finish();
          } finally { setBusy((b) => { const n = { ...b }; delete n[m.id]; return n; }); }
        },
        onUndoQuarantine: async () => {
          if (!m.quarantine_action_id) return;
          setBusy((b) => ({ ...b, [m.id]: 'undo' }));
          try {
            const { body, status } = await apiPost(`actions/${m.quarantine_action_id}/undo`);
            if (status !== 200 || !body.ok) flash('err', 'Wiederherstellen hat nicht geklappt: ' + (body.error || status) + (body.detail ? ' · ' + body.detail : ''));
            finish();
          } finally { setBusy((b) => { const n = { ...b }; delete n[m.id]; return n; }); }
        },
        onPurge: () => {
          if (purgeRef.current) { purgeRef.current(m, from_addr); return; }
          // Fallback: sollte in Prod nicht passieren
          (async () => {
            const ok = await confirm({
              title: 'Mail endgültig löschen?',
              description: 'Kein Papierkorb, kein Undo.',
              confirmLabel: '🗑 Löschen',
              confirmStyle: { background: 'var(--mg-err)', color: '#fff' },
            });
            if (!ok) return;
            setBusy((b) => ({ ...b, [m.id]: 'purge' }));
            try {
              const endpoint = m.quarantine_action_id
                ? `actions/${m.quarantine_action_id}/purge`
                : `inbox/messages/${m.id}/purge`;
              const { body, status } = await apiPost(endpoint);
              if (status !== 200 || !body.ok) flash('err', 'Löschen hat nicht geklappt: ' + (body.error || status));
              finish();
            } finally { setBusy((b) => { const n = { ...b }; delete n[m.id]; return n; }); }
          })();
        },
      };
    }
  }), [busy, setBusy]);
}

/**
 * Modal-Flow fuer das endgueltige Loeschen einer einzelnen Mail. Vorher hing
 * das an einem window.confirm() im Row-Handler; das Modal traegt jetzt zwei
 * Checkboxen (Ack + optionaler "Absender kuenftig auto-vernichten"-Toggle)
 * und wird von ChronoList und SenderList gleichermassen genutzt.
 */
function useMsgPurgeDialog(afterPurge, showFlash) {
  const [target, setTarget] = useState(null);
  const [ack, setAck] = useState(false);
  const [createRule, setCreateRule] = useState(false);
  const [busy, setBusy] = useState(false);

  const close = () => { setTarget(null); setAck(false); setCreateRule(false); setBusy(false); };

  const requestPurge = (m, from_addr) => {
    setAck(false); setCreateRule(false);
    setTarget({ m, from_addr: from_addr || null });
  };

  const confirmPurge = async () => {
    if (!target) return;
    const m = target.m;
    setBusy(true);
    try {
      const endpoint = m.quarantine_action_id
        ? `actions/${m.quarantine_action_id}/purge`
        : `inbox/messages/${m.id}/purge`;
      const { body, status } = await apiPost(endpoint, { create_purge_rule: !!createRule });
      if (status !== 200 || !body.ok) {
        showFlash?.({ type: 'err', msg: 'Löschen hat nicht geklappt: ' + (body.error || status) + (body.detail ? ' — ' + body.detail : '') });
      }
      const cbFromAddr = target.from_addr || (m.from_addr || null);
      close();
      afterPurge && afterPurge(cbFromAddr);
    } catch (e) {
      showFlash?.({ type: 'err', msg: 'Löschen hat nicht geklappt: ' + String(e) });
      setBusy(false);
    }
  };

  const m = target && target.m;
  const senderAddr = m ? (m.from_addr || '') : '';
  const dialogElement = (
    <PurgeConfirmDialog
      open={!!target}
      title="Mail endgültig löschen?"
      description={m && (
        <>
          <p style={{ margin: '0 0 8px' }}>
            Die Mail wird per IMAP EXPUNGE endgültig entfernt — <strong>kein Papierkorb, kein Undo</strong>.
          </p>
          {m.subject && (
            <p style={{ margin: '0 0 8px', fontSize: 13 }}>
              <span className="mg-muted">Betreff:</span> <strong className="mg-mono">{m.subject}</strong>
            </p>
          )}
          {senderAddr && (
            <p style={{ margin: '0 0 8px', fontSize: 13 }}>
              <span className="mg-muted">Absender:</span> <strong className="mg-mono">{senderAddr}</strong>
            </p>
          )}
        </>
      )}
      senderToggleLabel={senderAddr ? (
        <>
          Absender <strong className="mg-mono">{senderAddr}</strong> künftig automatisch vernichten.
          {' '}Legt eine Blacklist-Regel mit Aktion <em>Vernichten</em> an — nächste Mail wird direkt beim Scan gelöscht.
        </>
      ) : null}
      senderToggleChecked={createRule}
      onSenderToggle={setCreateRule}
      checked={ack}
      onToggle={setAck}
      onCancel={busy ? () => {} : close}
      onConfirm={confirmPurge}
      busy={busy}
    />
  );

  return { dialogElement, requestPurge };
}

function HeroStat({ value, label, tone }) {
  const display = value == null ? '—' : Number(value).toLocaleString('de-DE');
  return (
    <div className={'mg-dash__hero-stat' + (tone ? ' mg-dash__hero-stat--' + tone : '')}>
      <div className="mg-dash__hero-num">{display}</div>
      <div className="mg-dash__hero-label mg-mono">{label}</div>
    </div>
  );
}

function Stat({ label, value, tone }) {
  return (
    <div className={'mg-stat mg-stat--' + (tone || 'default')}>
      <div className="mg-stat__value">{value ?? 0}</div>
      <div className="mg-stat__label">{label}</div>
    </div>
  );
}

function Row({ m, expanded, busy, whitelisted, suggestion, onDismissSuggestion, onApplySuggestion, onToggle, onRescan, onUnsub, onQuarantine, onUndoQuarantine, onPurge, onWhitelistAddr, onWhitelistDomain, onBlacklistAddr, onBlacklistDomain, onAutoPurgeAddr }) {
  const dangerous   = m.scan_verdict === 'dangerous';
  const suspicious  = m.scan_verdict === 'suspicious';
  const flagged     = dangerous || suspicious;
  const quarantined = !!m.quarantine_action_id;
  const attachmentCount = (m.attachment_count | 0);
  const hasAttachments  = attachmentCount > 0 || m.has_attachments === 1;
  const showQuickWhitelist = flagged && !!m.from_addr && !whitelisted;
  return (
    <div className={'mg-mail' + (dangerous ? ' mg-mail--danger' : '') + (quarantined ? ' mg-mail--quarantined' : '')}>
      <div className="mg-mail__head" onClick={onToggle} role="button" tabIndex={0}>
        <div className="mg-mail__from">
          <strong>{m.from_name || m.from_addr || '(unbekannt)'}</strong>
          {m.from_name && m.from_addr && <span className="mg-muted mg-tiny"> · {m.from_addr}</span>}
          {whitelisted && <span className="mg-pill mg-pill--ok" style={{ marginLeft: 6 }} title="Absender ist als sicher eingetragen">✓ sicher</span>}
        </div>
        <div className="mg-mail__subject">{m.subject || '(kein Subject)'}</div>
        {quarantined && <QuarantineSummary m={m} />}
        <div className="mg-mail__meta">
          <VerdictBadge verdict={m.scan_verdict} score={m.scan_score} status={m.scan_status} />
          {quarantined && <span className="mg-pill mg-pill--muted" title="In Quarantäne verschoben">🛡 Quarantäne</span>}
          {hasAttachments && (
            <span
              className="mg-pill mg-pill--muted"
              title={`${attachmentCount} Anhang${attachmentCount === 1 ? '' : 'e'} — Details in der aufgeklappten Ansicht`}
            >📎 {attachmentCount || ''}</span>
          )}
          {m.has_unsub && (m.sender_unsubscribed
            ? <span className="mg-pill mg-pill--muted" title="Sender wurde bereits abgemeldet">✓ abgemeldet</span>
            : <span className="mg-pill mg-pill--ok">Newsletter</span>)}
          {showQuickWhitelist && (
            <button
              type="button"
              className="mg-btn"
              disabled={!!busy}
              onClick={(e) => { e.stopPropagation(); onWhitelistAddr && onWhitelistAddr(); }}
              onKeyDown={(e) => e.stopPropagation()}
              title="Absender als sicher eintragen — kuenftige Mails werden nicht mehr als gefaehrlich/verdaechtig markiert"
              style={{ padding: '2px 8px', height: 22, fontSize: 11 }}
            >
              {busy === 'wl_addr' ? '…' : '✓ Als sicher'}
            </button>
          )}
          {flagged && !!m.from_addr && !whitelisted && (
            <button
              type="button"
              className="mg-btn"
              disabled={!!busy}
              onClick={(e) => { e.stopPropagation(); onAutoPurgeAddr && onAutoPurgeAddr(); }}
              onKeyDown={(e) => e.stopPropagation()}
              title="Absender auf Auto-Vernichten stellen — kuenftige Mails werden direkt beim Scan endgueltig geloescht"
              style={{ padding: '2px 8px', height: 22, fontSize: 11 }}
            >
              {busy === 'auto_purge' ? '…' : '🚫 Auto-Vernichten'}
            </button>
          )}
          {suggestion && (
            <span
              className={'mg-pill ' + (suggestion.kind === 'blacklist' ? 'mg-pill--err' : 'mg-pill--warn')}
              title={suggestion.reason_text}
              style={{ marginLeft: 4 }}
            >
              💡 Vorschlag
            </span>
          )}
          <span className="mg-muted mg-tiny">{fmtDate(m.date_hdr || m.fetched_at)}</span>
        </div>
      </div>
      {expanded && (
        <div className="mg-mail__body">
          {suggestion && (
            <div
              className="mg-card"
              style={{
                padding: '10px 12px', marginBottom: 10,
                borderLeft: suggestion.kind === 'blacklist' ? '4px solid var(--mg-err)' : '4px solid var(--mg-ok)',
                display: 'flex', alignItems: 'center', gap: 10,
              }}
            >
              <span style={{ fontSize: 18 }} aria-hidden>💡</span>
              <div style={{ flex: 1, minWidth: 0, fontSize: 13 }}>
                <strong>MailGuard-Vorschlag:</strong> {suggestion.reason_text}
              </div>
              <button
                className="mg-btn"
                disabled={busy === 'sug'}
                onClick={(e) => { e.stopPropagation(); onApplySuggestion && onApplySuggestion(); }}
              >
                {busy === 'sug' ? '…' : (suggestion.kind === 'blacklist' ? '⛔ Blockieren' : '✓ Als sicher')}
              </button>
              <button
                className="mg-btn"
                title="Vorschlag verwerfen (erscheint beim naechsten Reload wieder)"
                onClick={(e) => { e.stopPropagation(); onDismissSuggestion && onDismissSuggestion(); }}
              >×</button>
            </div>
          )}
          <LlmReasoningInline reasons={m.scan_reasons} messageId={m.id} score={m.scan_score} />
          <MessageBody messageId={m.id} preview={m.body_preview} fromAddr={m.from_addr} subject={m.subject} />
          {hasAttachments && <AttachmentList messageId={m.id} />}
          {Array.isArray(m.scan_reasons) && m.scan_reasons.length > 0 && (
            <>
              <p className="mg-muted mg-tiny" style={{ margin: '0.75rem 0 0.25rem' }}>Scan-Treffer:</p>
              <ReasonsList reasons={m.scan_reasons} />
            </>
          )}
          <div className="mg-mail__actions">
            <ReplyButton message={m} />
            <button className="mg-btn" disabled={!!busy} onClick={(e) => { e.stopPropagation(); onRescan(); }}>
              {busy === 'rescan' ? '…' : '↻ Erneut scannen'}
            </button>
            <button
              className="mg-btn" disabled={!!busy || !m.from_addr}
              onClick={(e) => { e.stopPropagation(); onWhitelistAddr && onWhitelistAddr(); }}
              title="Whitelist-Regel fuer diesen Absender — kuenftige Mails immer als sauber durchlassen"
            >
              {busy === 'wl_addr' ? '…' : '✓ Absender als sicher'}
            </button>
            <button
              className="mg-btn" disabled={!!busy || !m.from_addr}
              onClick={(e) => { e.stopPropagation(); onWhitelistDomain && onWhitelistDomain(); }}
              title="Whitelist-Regel fuer die ganze Absender-Domain"
            >
              {busy === 'wl_domain' ? '…' : '✓ Domain als sicher'}
            </button>
            <button
              className="mg-btn" disabled={!!busy || !m.from_addr}
              onClick={(e) => { e.stopPropagation(); onBlacklistAddr && onBlacklistAddr(); }}
              title="Blacklist-Regel fuer diesen Absender"
            >
              {busy === 'bl_addr' ? '…' : '⛔ Absender blocken'}
            </button>
            <button
              className="mg-btn mg-btn--danger" disabled={!!busy || !m.from_addr}
              onClick={(e) => { e.stopPropagation(); onAutoPurgeAddr && onAutoPurgeAddr(); }}
              title="Kuenftige Mails dieses Absenders direkt beim Scan endgueltig loeschen (kein Papierkorb)"
            >
              {busy === 'auto_purge' ? '…' : '🚫 Absender auto-vernichten'}
            </button>
            <button
              className="mg-btn" disabled={!!busy || !m.from_addr}
              onClick={(e) => { e.stopPropagation(); onBlacklistDomain && onBlacklistDomain(); }}
              title="Blacklist-Regel fuer die ganze Absender-Domain"
            >
              {busy === 'bl_domain' ? '…' : '⛔ Domain blocken'}
            </button>
            {m.has_unsub && !m.sender_unsubscribed && (
              <button className="mg-btn mg-btn--primary" disabled={!!busy} onClick={(e) => { e.stopPropagation(); onUnsub(); }}>
                {busy === 'unsub' ? '…' : '✉ Newsletter abmelden'}
              </button>
            )}
            {m.has_unsub && m.sender_unsubscribed && (
              <span className="mg-muted mg-tiny" style={{ alignSelf: 'center' }}>Sender bereits abgemeldet — siehe Newsletter-Page</span>
            )}
            {!quarantined && (
              <button className="mg-btn mg-btn--danger" disabled={!!busy} onClick={(e) => { e.stopPropagation(); onQuarantine(); }}>
                {busy === 'quarantine' ? '…' : '🛡 In Quarantäne verschieben'}
              </button>
            )}
            {quarantined && (
              <button className="mg-btn" disabled={!!busy} onClick={(e) => { e.stopPropagation(); onUndoQuarantine(); }}>
                {busy === 'undo' ? '…' : '↶ Aus Quarantäne wiederherstellen'}
              </button>
            )}
            <button
              className="mg-btn mg-btn--danger" disabled={!!busy}
              onClick={(e) => { e.stopPropagation(); onPurge(); }}
              title="Mail endgültig vom Server löschen — nicht wiederherstellbar"
            >
              {busy === 'purge' ? '…' : '🗑 Endgültig löschen'}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}

function AttachmentList({ messageId }) {
  const [items, setItems] = useState(null);
  const [error, setError] = useState(null);
  const [busy, setBusy] = useState(null);
  const [attachErr, setAttachErr] = useState(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      try {
        const { body, status } = await apiGet(`inbox/messages/${messageId}/attachments`);
        if (cancelled) return;
        if (status >= 400) setError('HTTP ' + status);
        else setItems(body.items || []);
      } catch (e) {
        if (!cancelled) setError(String(e));
      }
    })();
    return () => { cancelled = true; };
  }, [messageId]);

  const download = async (att) => {
    setBusy(att.id); setAttachErr(null);
    try {
      const { body, status } = await apiGet(`inbox/messages/${messageId}/attachments/${att.id}/content`);
      if (status < 400 && body?.ok && body?.content_b64) {
        const bytes = Uint8Array.from(atob(body.content_b64), (c) => c.charCodeAt(0));
        const blob = new Blob([bytes], { type: body.mime_type || 'application/octet-stream' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url; a.download = body.filename || att.filename || 'attachment';
        document.body.appendChild(a); a.click(); document.body.removeChild(a);
        URL.revokeObjectURL(url);
      } else {
        setAttachErr('Anhang konnte nicht geladen werden: ' + (body?.error || ('HTTP ' + status)));
      }
    } catch (e) { setAttachErr('Netzwerkfehler: ' + e.message); }
    finally { setBusy(null); }
  };

  if (error) return <p className="mg-muted mg-tiny" style={{ margin: '0.75rem 0 0' }}>Anhänge nicht ladbar: {error}</p>;
  if (items === null) return <p className="mg-muted mg-tiny" style={{ margin: '0.75rem 0 0' }}>Lade Anhänge …</p>;
  if (items.length === 0) return null;

  return (
    <div style={{ margin: '0.75rem 0 0' }}>
      {attachErr && <p className="mg-tiny" style={{ margin: '0 0 0.5rem', color: 'var(--mg-err)' }}>{attachErr}</p>}
      <p className="mg-muted mg-tiny" style={{ margin: '0 0 0.25rem' }}>Anhänge:</p>
      <ul style={{ listStyle: 'none', padding: 0, margin: 0, display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
        {items.map((a) => (
          <li key={a.id} style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexWrap: 'wrap' }}>
            <span>📎 <strong style={{ wordBreak: 'break-all' }}>{a.filename || '(ohne Namen)'}</strong></span>
            <span className="mg-muted mg-tiny">· {a.mime_type || '?'} · {fmtSize(a.size_bytes)}</span>
            {a.is_suspicious === 1 && (
              <span
                className="mg-pill mg-pill--warn"
                title={a.reasons.map((r) => r.description).join(' | ')}
              >⚠ verdächtig</span>
            )}
            <button className="mg-btn" onClick={(e) => { e.stopPropagation(); download(a); }} disabled={busy === a.id}>
              {busy === a.id ? '…' : '⬇ Download'}
            </button>
          </li>
        ))}
      </ul>
    </div>
  );
}

// LLM-Reasoning gross und lesbar in der aufgeklappten Row + Feedback-
// Buttons fuer spaeteres Modell-Feintuning. Portal-Pendant zur
// LlmReasoningCard in der App-MessageDetail.
function QuarantineSummary({ m }) {
  const reasons = (Array.isArray(m.scan_reasons) ? m.scan_reasons : [])
    .filter((r) => !r || r.rule !== 'auto_destroy_skipped')
    .map((r) => { const n = normalizeReason(r); return n.description || n.label; })
    .filter(Boolean);
  const domain = (m.from_addr || '').split('@')[1] || '';
  const count = Number(m.quarantine_domain_count) || 0;
  return (
    <div className="mg-muted mg-tiny" style={{ marginTop: 4 }}>
      <div>🛡 In Quarantäne</div>
      {reasons.length > 0 && <div title={reasons.join(' | ')}>Grund: {reasons.join(' · ')}</div>}
      {domain && count > 0 && <div>Absender-Domain @{domain}: {count}× in Quarantäne (inkl. diese)</div>}
    </div>
  );
}

function LlmReasoningInline({ reasons, messageId, score }) {
  const [feedback, setFeedback] = useState(null);
  const [busy, setBusy] = useState(false);
  if (!Array.isArray(reasons)) return null;
  const llm = reasons.find((r) => r && r.rule === 'llm_analysis');
  if (!llm) return null;
  const desc = String(llm.description || '').trim();
  if (!desc) return null;
  const llmScore = Number.isFinite(+llm.score) ? +llm.score : (score || 0);
  const cached   = reasons.some((r) => r && r.rule === 'llm_cache_hit');
  const parts = desc.split(/\s*;\s*/).map((p) => p.trim()).filter(Boolean);
  const asBullets = parts.length >= 2;
  const tone = llmScore >= 60 ? 'var(--mg-err)' : llmScore >= 30 ? 'var(--mg-warn)' : 'var(--mg-fg-muted, #888)';

  const rate = async (t) => {
    if (busy) return;
    setBusy(true);
    const prev = feedback;
    setFeedback(t);
    try { await apiPost(`inbox/messages/${messageId}/llm-feedback`, { thumbs: t }); }
    catch { setFeedback(prev); }
    finally { setBusy(false); }
  };

  return (
    <div style={{ marginBottom: 12, padding: '10px 12px', background: 'var(--mg-surface-2)', borderLeft: `3px solid ${tone}`, borderRadius: 4 }}>
      <div style={{ display: 'flex', gap: 8, alignItems: 'baseline' }}>
        <span style={{ fontSize: 16 }} aria-hidden>🧠</span>
        <strong style={{ fontSize: 12, color: tone }}>KI-Bewertung · {llmScore}/100</strong>
        {cached && <span className="mg-muted mg-tiny">💾 Cache</span>}
      </div>
      {asBullets ? (
        <ul style={{ margin: '6px 0 0', paddingLeft: 22, fontSize: 13, lineHeight: 1.5 }}>
          {parts.map((p, i) => <li key={i}>{p.replace(/\.$/, '')}</li>)}
        </ul>
      ) : (
        <div style={{ marginTop: 4, fontSize: 13, lineHeight: 1.5 }}>{desc}</div>
      )}
      <div style={{ display: 'flex', gap: 6, marginTop: 8, justifyContent: 'flex-end' }}>
        <span className="mg-muted mg-tiny" style={{ alignSelf: 'center', marginRight: 4 }}>Passt die Bewertung?</span>
        <button
          className="mg-btn mg-tiny"
          disabled={busy || feedback === 'up'}
          onClick={(e) => { e.stopPropagation(); rate('up'); }}
          style={{ borderColor: feedback === 'up' ? 'var(--mg-ok)' : undefined }}
        >👍</button>
        <button
          className="mg-btn mg-tiny"
          disabled={busy || feedback === 'down'}
          onClick={(e) => { e.stopPropagation(); rate('down'); }}
          style={{ borderColor: feedback === 'down' ? 'var(--mg-err)' : undefined }}
        >👎</button>
      </div>
    </div>
  );
}

function fmtSize(bytes) {
  if (!bytes) return '0 B';
  const units = ['B', 'KB', 'MB', 'GB'];
  let i = 0;
  let n = bytes;
  while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
  return (i === 0 ? n : n.toFixed(1)) + ' ' + units[i];
}

function buildQS(filter, defaultPerPage = 25) {
  const qs = new URLSearchParams();
  if (filter.account_id) qs.set('account_id', filter.account_id);
  if (filter.unsub_only) qs.set('unsub_only', '1');
  if (filter.verdict)    qs.set('verdict', filter.verdict);
  if (filter.q)          qs.set('q', filter.q);
  if (filter.fingerprint) qs.set('fingerprint', filter.fingerprint);
  qs.set('page', filter.page);
  qs.set('per_page', defaultPerPage);
  return qs;
}

function fmtDate(s) {
  if (!s) return '';
  const d = new Date(s.replace(' ', 'T') + 'Z');
  return isNaN(d) ? s : d.toLocaleString();
}

/**
 * Spiegelt Newsletters.jsx::formatEradicateResult.
 */
function formatEradicateResult(body, from_addr) {
  const lines = [`Ergebnis für ${from_addr}:`];
  const u = body.unsub || {};
  if (u.ok && u.already)         lines.push('• Abmeldung: bereits zuvor erfolgt');
  else if (u.ok)                 lines.push('• Abmeldung: erfolgreich');
  else if (u.needs_manual)       lines.push('• Abmeldung: manuell im Browser abzuschließen');
  else if (u.reason === 'endpoints_dead') {
    lines.push('• Abmeldung: Anbieter-Endpunkte tot (übersprungen)');
  } else {
    lines.push('• Abmeldung: fehlgeschlagen (' + (u.error || 'unbekannt') + ')');
  }
  const b = body.block || {};
  if (b.ok && b.existed) lines.push('• Blockiert: Regel bestand bereits');
  else if (b.ok)         lines.push('• Blockiert: neue Regel angelegt');
  else                   lines.push('• Blockieren: fehlgeschlagen (' + (b.error || 'unbekannt') + ')');
  const p = body.purge || {};
  const parts = [];
  if (p.purged)  parts.push(`${p.purged} endgültig gelöscht`);
  if (p.skipped) parts.push(`${p.skipped} übersprungen`);
  if (p.failed)  parts.push(`${p.failed} fehlgeschlagen`);
  lines.push('• Purge: ' + (parts.length ? parts.join(', ') : 'nichts zu löschen'));
  const heading = body.ok ? '✔ Sender vernichtet' : '⚠ Teilweise erledigt';
  return heading + '\n\n' + lines.join('\n');
}

/**
 * Spiegelt Newsletters.jsx::formatUnsubError — bewusst dupliziert, damit
 * beide Views ohne shared-module-Boilerplate unabhängig funktionieren.
 */
function formatUnsubError(body, status) {
  if (status === 409) return 'ℹ Es läuft bereits eine Abmeldung — bitte kurz warten und Seite neu laden.';
  if (status === 422 || body.error === 'no_options' || body.error === 'no_option_picked') {
    return '⚠ Diese Mail enthält keine gültige Abmelde-Information. Bitte manuell im Newsletter selbst abmelden oder Sender blockieren.';
  }
  if (body.detail && typeof body.detail === 'string') {
    return '⚠ Abmeldung hat nicht geklappt: ' + body.detail;
  }
  const attempts = Array.isArray(body.attempts) ? body.attempts : [];
  const last = attempts.length ? attempts[attempts.length - 1] : null;
  if (last) {
    const parts = [last.kind || '?', last.status || '?'];
    if (last.http_status) parts.push('HTTP ' + last.http_status);
    if (last.detail)      parts.push(last.detail);
    return '⚠ Abmeldung hat nicht geklappt (' + parts.join(' · ') + ')';
  }
  return '⚠ Abmeldung hat nicht geklappt: ' + (body.error || 'unbekannter Fehler');
}

function PortalSuggestionRow({ sug, busy, onApply, onDismiss }) {
  const badge = sug.match_type === 'from_domain' ? 'Domain'
              : sug.match_type === 'from_name_contains' ? 'Anzeigename'
              : sug.match_type === 'subject_contains' ? 'Betreff'
              : sug.match_type;
  return (
    <div className="mg-suggestion-row">
      <div className="mg-suggestion-row__body">
        <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
          <span style={{ fontSize: 11, padding: '2px 6px', border: '1px solid var(--mg-border)', borderRadius: 999 }}>{badge}</span>
          <strong className="mg-mono" style={{ fontSize: 13, wordBreak: 'break-all' }}>{sug.pattern}</strong>
          <span style={{ fontSize: 12, opacity: 0.7 }}>· {sug.sample_count} Mails</span>
        </div>
        <div style={{ fontSize: 12, marginTop: 4, opacity: 0.85 }}>{sug.reason_text}</div>
      </div>
      <div className="mg-suggestion-row__actions">
        <button className="mg-btn" onClick={onApply} disabled={busy}>{busy ? '…' : 'Regel anlegen'}</button>
        <button className="mg-btn" onClick={onDismiss} disabled={busy}>Ignorieren</button>
      </div>
    </div>
  );
}

// Full-Body-Fetch mit HTML/Text-Toggle + Load-Images-Toggle. Rendert HTML
// in einem sandboxed iframe mit strikter CSP (kein JS, keine externen
// Ressourcen ausser Bildern nach User-Wunsch).
function MessageBody({ messageId, preview, fromAddr, subject }) {
  const [format, setFormat] = useState('html');
  const [body, setBody] = useState(null);
  const [err, setErr] = useState(null);
  const [loadImages, setLoadImages] = useState(false);

  useEffect(() => {
    let cancelled = false;
    setBody(null); setErr(null);
    (async () => {
      try {
        const suffix = format === 'html' ? '?format=html' : '';
        const { body: r, status } = await apiGet(`inbox/messages/${messageId}/body${suffix}`);
        if (cancelled) return;
        if (status >= 400 || !r?.ok) setErr(r?.message || r?.error || ('HTTP ' + status));
        else setBody(r.body || r.body_text || '');
      } catch { if (!cancelled) setErr('Netzwerkfehler.'); }
    })();
    return () => { cancelled = true; };
  }, [messageId, format]);

  const csp = loadImages
    ? "default-src 'none'; img-src http: https: data:; style-src 'unsafe-inline'; font-src data:;"
    : "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:;";

  // Anti-Tracking-Pixel-Filter: entfernt 1x1-Pixel und bekannte Marketing-
  // Tracker (Mailchimp/HubSpot/Pardot etc.) bevor das HTML gerendert wird.
  // Side-effect: beim Anzeigen wird NICHT mehr an Mailchimp etc. 'opened'
  // zurueckgemeldet.
  const sanitized = body ? stripTrackingPixels(body) : { html: body || '', removed: 0 };
  const sanitizedBody = sanitized.html;
  const trackersRemoved = sanitized.removed;

  // Click-Protection: href="http(s)..." → /portal/go?u=encoded&m=<msgId>
  // Clicks fliegen durch unseren Safe-Browsing + URLhaus + DNS + TLD-Block.
  // target="_top" damit der Click im sandbox-iframe die Top-Navigation triggert.
  // sandbox darunter muss 'allow-top-navigation-by-user-activation' haben.
  const guardedBody = sanitizedBody
    ? sanitizedBody.replace(/href\s*=\s*(["'])(https?:\/\/[^"'<>]+)\1/gi, (m, q, url) => {
        // Schon ein Guard-Link (z.B. aus unseren eigenen Mails): nicht doppelt verpacken.
        const target = url.startsWith(window.location.origin + '/portal/go?')
          ? url
          : `/portal/go?u=${encodeURIComponent(url)}&m=${messageId}`;
        return `href=${q}${target}${q} target="_top" rel="noopener nofollow"`;
      })
    : sanitizedBody;

  const iframeDoc = guardedBody ? `<!DOCTYPE html><html><head><meta http-equiv="Content-Security-Policy" content="${csp}"><style>body{margin:0;padding:12px;font-family:system-ui,sans-serif;font-size:14px;line-height:1.5;color:#111;word-wrap:break-word;overflow-wrap:break-word}img{max-width:100%;height:auto}a{color:#2563eb}</style></head><body>${guardedBody}</body></html>` : '';

  return (
    <div style={{ marginTop: 8 }}>
      <div style={{ display: 'flex', gap: 6, alignItems: 'center', marginBottom: 6, flexWrap: 'wrap' }}>
        <span className="mg-muted mg-tiny">{body === null ? 'Lade…' : (format === 'html' ? 'HTML' : 'Text')}</span>
        <button className="mg-btn" style={{ opacity: format === 'html' ? 1 : 0.6 }} onClick={(e) => { e.stopPropagation(); setFormat('html'); }} disabled={body === null}>HTML</button>
        <button className="mg-btn" style={{ opacity: format === 'text' ? 1 : 0.6 }} onClick={(e) => { e.stopPropagation(); setFormat('text'); }} disabled={body === null}>Text</button>
        {format === 'html' && (
          <button className="mg-btn" onClick={(e) => { e.stopPropagation(); setLoadImages((v) => !v); }}>
            {loadImages ? '✓ Bilder' : 'Bilder laden'}
          </button>
        )}
        {format === 'html' && trackersRemoved > 0 && (
          <span className="mg-pill mg-pill--ok" title="Mail-Marketing-Tracker (1×1-Pixel / Open-Tracking) wurden entfernt — Absender wird nicht benachrichtigt dass du geoeffnet hast">
            🛡 {trackersRemoved} Tracker entfernt
          </span>
        )}
      </div>
      {err && <p className="mg-tiny" style={{ color: 'var(--mg-err)', margin: 0 }}>{err}</p>}
      {body === null && !err && <p style={{ whiteSpace: 'pre-wrap', margin: 0 }}>{preview || <em className="mg-muted">…</em>}</p>}
      {body === '' && !err && (
        <div className="mg-muted" style={{ padding: 16, border: '1px dashed var(--mg-border)', borderRadius: 4, fontSize: 13, textAlign: 'center' }}>
          <strong>Diese Mail enthaelt keinen Textinhalt.</strong>
          <div style={{ marginTop: 6, fontSize: 12, opacity: 0.8 }}>
            Moeglicherweise reine Binaer-/Report-Mail (z.B. DMARC-Report, Kalender-Invite, verschluesseltes Attachment).
            {subject && <><br/>Betreff: <em>{subject}</em></>}
            {fromAddr && <><br/>Absender: <code>{fromAddr}</code></>}
          </div>
        </div>
      )}
      {body && format === 'html' && (
        <iframe
          key={String(loadImages)}
          title="mail-body"
          sandbox="allow-top-navigation-by-user-activation"
          srcDoc={iframeDoc}
          style={{ width: '100%', height: '50vh', minHeight: 260, border: '1px solid var(--mg-border)', borderRadius: 4, background: '#fff' }}
        />
      )}
      {body && format === 'text' && (
        <div style={{ whiteSpace: 'pre-wrap', wordBreak: 'break-word', maxHeight: '50vh', overflowY: 'auto', padding: 8, border: '1px solid var(--mg-border)', borderRadius: 4, background: 'var(--mg-surface, #fff)', fontSize: 13, lineHeight: 1.5 }}>{body}</div>
      )}
    </div>
  );
}

// Reply-Button in mg-mail__actions. Oeffnet Modal fuer Antwort via Resend.
function ReplyButton({ message }) {
  const [available, setAvailable] = useState(false);
  const [from, setFrom] = useState('');
  const [open, setOpen] = useState(false);
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [sending, setSending] = useState(false);
  const [result, setResult] = useState(null);

  useEffect(() => {
    (async () => {
      const { body, status } = await apiGet('outbound/config');
      if (status < 400 && body?.ok) {
        setAvailable(!!body.available);
        setFrom(body.from_address || '');
      }
    })();
  }, []);

  const openModal = (e) => {
    e.stopPropagation();
    const subj = (message.subject || '').trim();
    setSubject(subj.toLowerCase().startsWith('re:') ? subj : ('Re: ' + subj));
    setBody(`\n\nAm ${message.date_hdr || ''} schrieb ${message.from_addr || ''}:\n${(message.body_preview || '').split('\n').map((l) => '> ' + l).join('\n')}`);
    setResult(null);
    setOpen(true);
  };

  const send = async () => {
    if (!body.trim()) return;
    setSending(true); setResult(null);
    const { body: r, status } = await apiPost(`inbox/messages/${message.id}/reply`, { body, subject_override: subject });
    setSending(false);
    if (r?.ok) setResult({ ok: true, msg: `Gesendet. Empfaenger sieht ${from || 'noreply@send.itdatex.support'} als Absender.` });
    else       setResult({ ok: false, msg: r?.message || r?.error || ('HTTP ' + status) });
  };

  if (!available) return null;
  return (
    <>
      <button className="mg-btn" onClick={openModal}>✉ Antworten</button>
      {open && (
        <div
          role="dialog" aria-modal="true"
          style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.5)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 1000, padding: 20 }}
          onClick={(e) => { e.stopPropagation(); if (e.target === e.currentTarget && !sending) setOpen(false); }}
        >
          <div style={{ background: 'var(--mg-surface, #fff)', border: '1px solid var(--mg-border)', borderRadius: 8, boxShadow: '0 12px 32px rgba(0,0,0,0.2)', maxWidth: 640, width: '100%', maxHeight: '90vh', overflowY: 'auto', padding: 20 }} onClick={(e) => e.stopPropagation()}>
            <h3 style={{ marginTop: 0 }}>Antworten</h3>
            <p className="mg-tiny mg-muted">Sendet via Resend als <code>{from || 'noreply@send.itdatex.support'}</code>, Reply-To auf deine echte Adresse.</p>
            <p className="mg-tiny">An: <code>{message.from_addr}</code></p>
            <label style={{ display: 'block', marginBottom: 8 }}>
              <span className="mg-tiny mg-muted">Betreff</span>
              <input type="text" style={{ width: '100%' }} value={subject} onChange={(e) => setSubject(e.target.value)} disabled={sending} />
            </label>
            <label style={{ display: 'block', marginBottom: 8 }}>
              <span className="mg-tiny mg-muted">Text</span>
              <textarea style={{ width: '100%', minHeight: 220, fontFamily: 'inherit', fontSize: 14, lineHeight: 1.5 }} value={body} onChange={(e) => setBody(e.target.value)} disabled={sending} autoFocus />
            </label>
            {result && (
              <div className="mg-tiny" style={{ marginBottom: 8, color: result.ok ? 'var(--mg-ok)' : 'var(--mg-err)' }}>{result.msg}</div>
            )}
            <div style={{ display: 'flex', gap: 8, justifyContent: 'flex-end' }}>
              <button className="mg-btn" onClick={() => setOpen(false)} disabled={sending}>{result?.ok ? 'Schliessen' : 'Abbrechen'}</button>
              {!result?.ok && (
                <button className="mg-btn mg-btn--primary" onClick={send} disabled={sending || !body.trim()}>
                  {sending ? 'Sendet…' : 'Senden'}
                </button>
              )}
            </div>
          </div>
        </div>
      )}
    </>
  );
}
