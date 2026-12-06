import React, { useEffect, useState, useCallback } from 'react';
import { apiGet, apiPost } from '../api.js';
import AccountTabs, { useCurrentAccount } from '../components/AccountTabs.jsx';
import PurgeConfirmDialog from '../components/PurgeConfirmDialog.jsx';
import { PageShell, PageTopbar, Section, SectionHeader } from '../components/Section.jsx';
import { safeExternalUrl } from '../safeUrl.js';

const STATUS_TONE = {
  unsubscribed: { label: 'abgemeldet', cls: 'mg-pill--ok' },
  needs_manual: { label: 'im Browser abschließen', cls: 'mg-pill--warn' },
  blocked:      { label: 'blockiert',  cls: 'mg-pill--err' },
  failed:       { label: 'fehler',     cls: 'mg-pill--err' },
  unknown:      { label: 'unbekannt',  cls: 'mg-pill--muted' },
  smtp_not_configured: { label: 'SMTP fehlt', cls: 'mg-pill--err' },
};

export default function Newsletters({ me }) {
  const [tab, setTab] = useState('subscriptions');
  const [accounts, accountId, switchAccount] = useCurrentAccount();
  const activeAccount = accounts.find((a) => a.id === accountId) || null;
  const TABS = [
    { id: 'subscriptions', label: 'ABOS' },
    { id: 'campaigns',     label: 'KAMPAGNEN' },
    { id: 'history',       label: 'HISTORIE' },
  ];
  return (
    <PageShell>
      <PageTopbar kicker="MAILGUARD · NEWSLETTER" user={me?.email} />

      <Section>
        <SectionHeader
          num="001"
          title={activeAccount ? `NEWSLETTER · ${(activeAccount.label || activeAccount.host || '').toUpperCase()}` : 'NEWSLETTER · ALLE'}
          right={
            <div className="mg-tabs-mono" role="tablist" aria-label="Ansicht">
              {TABS.map((t) => (
                <button
                  key={t.id}
                  className={'mg-tabs-mono__btn' + (tab === t.id ? ' mg-tabs-mono__btn--active' : '')}
                  onClick={() => setTab(t.id)}
                  role="tab" aria-selected={tab === t.id}
                >
                  <span className="mg-tabs-mono__label">{t.label}</span>
                </button>
              ))}
            </div>
          }
        />
        <AccountTabs accounts={accounts} activeId={accountId} onSwitch={switchAccount} />

        {tab === 'subscriptions' && <Subscriptions accountId={accountId} />}
        {tab === 'campaigns'     && <Campaigns />}
        {tab === 'history'       && <History accountId={accountId} />}
      </Section>
    </PageShell>
  );
}

function Subscriptions({ accountId }) {
  const [items, setItems] = useState(null);
  const [busy, setBusy]   = useState({});
  const [error, setError] = useState(null);
  const [purgeTarget, setPurgeTarget] = useState(null); // { from_addr, msg_count, domain }
  const [purgeAck, setPurgeAck] = useState(false);
  const [purgeAlsoDomain, setPurgeAlsoDomain] = useState(false);
  const [purgeCreateRule, setPurgeCreateRule] = useState(false);

  const load = useCallback(async () => {
    setError(null);
    try {
      const qs = accountId ? `?account_id=${accountId}` : '';
      const { status, body } = await apiGet('subscriptions' + qs);
      if (status >= 400) setError('HTTP ' + status);
      else setItems(body.items);
    } catch (e) { setError(String(e)); }
  }, [accountId]);

  useEffect(() => { load(); }, [load]);

  const unsub = async (from_addr) => {
    setBusy((b) => ({ ...b, [from_addr]: 'unsub' }));
    try {
      const { body, status } = await apiPost('subscriptions/unsubscribe', { from_addr });
      const manualUrl = safeExternalUrl(body.manual_url || (body.api && body.api.manual_url));
      if (body.needs_manual && manualUrl) {
        // Direkt neuen Tab aufmachen — der User hat gerade explizit auf 'Abmelden' geklickt,
        // der Popup-Blocker haelt das durch. Der Reload zeigt danach den persistenten Button.
        window.open(manualUrl, '_blank', 'noopener');
      } else if (body.reason === 'endpoints_dead') {
        // Anbieter hat die Abmelde-URL stillgelegt. Anbieten, direkt zu blockieren —
        // sonst hat der User keine Handhabe außer resigniert wegzuklicken.
        const cause = body.dead_cause === 'http'
          ? 'Die Abmelde-URL antwortet dauerhaft mit einem Fehler (Kampagne abgelaufen oder Endpoint zurückgezogen).'
          : 'Die Abmelde-Adressen sind im DNS nicht mehr erreichbar.';
        if (window.confirm(
          `Absender ${from_addr} lässt sich nicht mehr regulär abmelden.\n\n${cause}\n\n` +
          `Direkt blockieren? Es wird eine Blacklist-Regel angelegt; bestehende Mails bleiben unverändert.`
        )) {
          const { body: b2, status: s2 } = await apiPost('inbox/senders/block', { from_addr });
          if (s2 !== 200 || !b2.ok)     alert('Blockieren hat nicht geklappt: ' + (b2.error || s2));
          else if (b2.existed)          alert('ℹ Sender war bereits blockiert.');
          else                          alert('✔ Sender blockiert (Regel angelegt).');
        }
      } else if (body.already) {
        alert('ℹ Bereits abgemeldet — kein neuer Versuch nötig.');
      } else if (body.ok) {
        alert(`✔ Abgemeldet (${(body.api && body.api.status) || 'ok'})`);
      } else {
        alert(formatUnsubError(body, status));
      }
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
    }
  };

  const block = async (from_addr) => {
    if (!window.confirm(
      `Absender ${from_addr} blockieren?\n\n` +
      `Es wird eine Blacklist-Regel angelegt. Künftige Mails dieses Senders werden als gefährlich eingestuft ` +
      `und — bei aktivierter Auto-Quarantäne-Schwelle — automatisch in Quarantäne verschoben.\n\n` +
      `Diese Aktion löscht keine bereits vorhandenen Mails.`
    )) return;
    setBusy((b) => ({ ...b, [from_addr]: 'block' }));
    try {
      const { body, status } = await apiPost('inbox/senders/block', { from_addr });
      if (status !== 200 || !body.ok) alert('Blockieren hat nicht geklappt: ' + (body.error || status));
      else if (body.existed)          alert('ℹ Sender war bereits blockiert.');
      else                            alert('✔ Sender blockiert (Regel angelegt).');
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
    }
  };

  const blockDomain = async (from_addr) => {
    const at = String(from_addr || '').lastIndexOf('@');
    const domain = at >= 0 ? String(from_addr).slice(at + 1).toLowerCase().trim() : '';
    if (!domain) { alert('Kein gueltiges Muster ableitbar.'); return; }
    if (!window.confirm(
      `Ganze Domain *@${domain} blockieren?\n\n` +
      `Es wird eine Blacklist-Regel fuer die Domain angelegt. Kuenftige Mails jedes Absenders unter dieser Domain ` +
      `werden als gefaehrlich markiert und ggf. automatisch quarantaeniert.\n\n` +
      `Bereits vorhandene Mails bleiben unveraendert.`
    )) return;
    setBusy((b) => ({ ...b, [from_addr]: 'bl_domain' }));
    try {
      const { body, status } = await apiPost('rules', {
        kind: 'blacklist', match_type: 'from_domain', pattern: domain,
        note: 'Aus Newsletter-Uebersicht',
      });
      if ((status === 200 || status === 201) && body && body.ok) alert(`✔ *@${domain} in Blacklist eingetragen.`);
      else alert('Regel-Anlage hat nicht geklappt: ' + ((body && body.error) || status));
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
    }
  };

  const purge = async (from_addr, msg_count) => {
    const ok = window.confirm(
      `${msg_count} Newsletter-Mail${msg_count === 1 ? '' : 's'} von ${from_addr} in den Papierkorb verschieben ` +
      `und künftige Mails dieses Senders automatisch aussortieren?\n\n` +
      `Die Mails bleiben im Papierkorb wiederherstellbar.`
    );
    if (!ok) return;
    setBusy((b) => ({ ...b, [from_addr]: 'purge' }));
    try {
      const { body } = await apiPost('subscriptions/purge', { from_addr, auto_rule: true });
      const parts = [];
      if (body.moved)   parts.push(`${body.moved} verschoben`);
      if (body.skipped) parts.push(`${body.skipped} übersprungen`);
      if (body.failed)  parts.push(`${body.failed} fehlgeschlagen`);
      const ruleTxt = body.rule_id ? ' · Auto-Regel aktiv' : '';
      alert((body.ok ? '✔ ' : '⚠ ') + (parts.join(', ') || 'keine Änderung') + ruleTxt);
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
    }
  };

  const autoPurge = async (from_addr) => {
    // Auto-Vernichten: Blacklist-Regel mit action=purge anlegen bzw. hochstufen.
    // Bestehende Mails bleiben — nur kuenftige Mails werden direkt beim Scan
    // endgueltig geloescht. Fuer "auch vorhandene weg" ist der Vernichten-Button.
    setBusy((b) => ({ ...b, [from_addr]: 'auto_purge' }));
    try {
      const { body, status } = await apiPost('inbox/senders/block', { from_addr, action: 'purge', note: 'Aus Newsletter-Uebersicht' });
      if (status === 200 && body?.ok) {
        const msg = body.existed
          ? `✔ Regel war bereits aktiv (${from_addr}).`
          : `✔ Auto-Vernichten aktiviert für ${from_addr}. Künftige Mails werden direkt beim Scan endgültig gelöscht.`;
        alert(msg);
        load();
      } else {
        alert('⚠ Auto-Vernichten hat nicht geklappt: ' + (body?.error || status));
      }
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
    }
  };

  const openEradicateDialog = (from_addr, msg_count) => {
    setPurgeAck(false);
    setPurgeAlsoDomain(false);
    setPurgeCreateRule(false);
    setPurgeTarget({ from_addr, msg_count, domain: extractDomain(from_addr) });
  };
  const closeEradicateDialog = () => {
    setPurgeTarget(null);
    setPurgeAck(false);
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
    setBusy((b) => ({ ...b, [from_addr]: 'eradicate' }));
    try {
      const { body, status } = await apiPost('subscriptions/eradicate', {
        from_addr,
        confirm: 'VERNICHTEN',
        create_purge_rule: createRule,
      });
      if (status === 422) {
        alert('Abgebrochen: ' + (body.message || 'Bestätigung hat nicht geklappt.'));
        return;
      }
      let extra = '';
      if (alsoDomain) {
        const res = await apiPost('me/eradicate-domains', {
          domain,
          confirm: 'VERNICHTEN',
        });
        extra = res?.body?.ok
          ? `\n\n✔ Domain *@${domain} auf Auto-Vernichten gesetzt.`
          : `\n\n⚠ Domain-Auto-Vernichten hat nicht geklappt: ${res?.body?.message || 'unbekannter Fehler'}`;
      }
      alert(formatEradicateResult(body, from_addr) + extra);
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[from_addr]; return n; });
    }
  };

  function extractDomain(addr) {
    const at = String(addr || '').lastIndexOf('@');
    if (at < 0) return '';
    return String(addr).slice(at + 1).toLowerCase().trim();
  }

  if (error)        return <div className="mg-card mg-error">{error}</div>;
  if (items === null) return <div className="mg-card">Lade …</div>;
  if (items.length === 0) {
    return (
      <div className="mg-card mg-muted">
        Aktuell keine Newsletter mit erkanntem List-Unsubscribe-Header. Sobald solche Mails ankommen, tauchen sie hier auf.
      </div>
    );
  }

  return (
    <>
    <ul className="mg-sublist">
      {items.map((s) => {
        const lu = s.last_unsub;
        const apiPill = lu ? (STATUS_TONE[lu.api_status] || { label: lu.api_status || '—', cls: 'mg-pill--muted' }) : null;
        const dsnPill = lu && lu.dsn_status ? (STATUS_TONE[lu.dsn_status] || { label: lu.dsn_status, cls: 'mg-pill--muted' }) : null;
        const unsubscribed = lu && lu.api_status === 'unsubscribed';
        const manualHref   = lu ? safeExternalUrl(lu.manual_url) : '';
        const needsManual  = lu && lu.api_status === 'needs_manual' && manualHref;
        const lastFailed   = lu && lu.api_status === 'failed';
        return (
          <li key={s.from_addr} className="mg-sublist__row">
            <div className="mg-sublist__head">
              <div className="mg-sublist__name">
                <strong>{s.from_name || s.from_addr}</strong>
                <span className="mg-sublist__from mg-mono">{s.from_addr}</span>
              </div>
              <div className="mg-sublist__meta mg-mono">
                <span>{s.msg_count} MAILS</span>
                <span className="mg-sublist__dot">·</span>
                <span>LAST {fmtDate(s.latest_at)}</span>
                {apiPill && <span className={'mg-verdict mg-verdict--' + (apiPill.cls.includes('ok') ? 'clean' : apiPill.cls.includes('warn') ? 'susp' : apiPill.cls.includes('err') ? 'danger' : 'pending')}>{(apiPill.label || '').toUpperCase()}</span>}
                {dsnPill && <span className="mg-verdict mg-verdict--pending">DSN · {(dsnPill.label || '').toUpperCase()}</span>}
              </div>
            </div>
            <div className="mg-sublist__actions">
              {unsubscribed ? (
                <button className="mg-btn" disabled style={{ fontSize: '0.72rem', letterSpacing: '0.08em' }}>✔ ABGEMELDET</button>
              ) : needsManual ? (
                <a className="mg-btn mg-btn--primary" href={manualHref} target="_blank" rel="noopener noreferrer" style={{ fontSize: '0.72rem', letterSpacing: '0.08em' }}>
                  ↗ ABMELDE-SEITE
                </a>
              ) : (
                <button className="mg-btn mg-btn--primary" disabled={!!busy[s.from_addr]} onClick={() => unsub(s.from_addr)} style={{ fontSize: '0.72rem', letterSpacing: '0.08em' }}>
                  {busy[s.from_addr] === 'unsub' ? '…' : '✉ ABMELDEN'}
                </button>
              )}
              <button className="mg-btn" disabled={!!busy[s.from_addr]} onClick={() => block(s.from_addr)} style={{ fontSize: '0.72rem', letterSpacing: '0.08em' }} title="Sender blockieren">
                {busy[s.from_addr] === 'block' ? '…' : '⛔ SENDER'}
              </button>
              <button className="mg-btn" disabled={!!busy[s.from_addr]} onClick={() => blockDomain(s.from_addr)} style={{ fontSize: '0.72rem', letterSpacing: '0.08em' }} title="Domain blockieren">
                {busy[s.from_addr] === 'bl_domain' ? '…' : '⛔ DOMAIN'}
              </button>
              <button className="mg-btn mg-btn--danger-ghost" disabled={!!busy[s.from_addr]} onClick={() => autoPurge(s.from_addr)} style={{ fontSize: '0.72rem', letterSpacing: '0.08em' }} title="Blacklist-Regel mit Auto-Vernichten anlegen — künftige Mails direkt beim Scan löschen (vorhandene bleiben)">
                {busy[s.from_addr] === 'auto_purge' ? '…' : '🚫 AUTO-VERNICHTEN'}
              </button>
              {s.msg_count > 0 && (
                <button className="mg-btn mg-btn--danger-ghost" disabled={!!busy[s.from_addr]} onClick={() => openEradicateDialog(s.from_addr, s.msg_count)} style={{ fontSize: '0.72rem', letterSpacing: '0.08em' }} title="Alles vernichten — bestehende Mails + Auto-Regel">
                  {busy[s.from_addr] === 'eradicate' ? '…' : `💥 VERNICHTEN · ${s.msg_count}`}
                </button>
              )}
            </div>
          </li>
        );
      })}
    </ul>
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
      checked={purgeAck}
      onToggle={setPurgeAck}
      onCancel={closeEradicateDialog}
      onConfirm={confirmEradicate}
    />
    </>
  );
}

function History({ accountId }) {
  const [items, setItems]   = useState(null);
  const [busy, setBusy]     = useState({});
  const [error, setError]   = useState(null);
  const [page, setPage]     = useState(1);
  const [total, setTotal]   = useState(0);

  // Beim Postfach-Wechsel: zurueck auf Seite 1, sonst zeigt der Pager unpassende
  // Seiten fuer das neu gewaehlte Konto.
  useEffect(() => { setPage(1); }, [accountId]);

  const load = useCallback(async () => {
    setError(null);
    try {
      const acc = accountId ? `&account_id=${accountId}` : '';
      const { status, body } = await apiGet(`unsubs?page=${page}&per_page=25${acc}`);
      if (status >= 400) setError('HTTP ' + status);
      else { setItems(body.items); setTotal(body.total); }
    } catch (e) { setError(String(e)); }
  }, [page, accountId]);

  useEffect(() => { load(); }, [load]);

  const refresh = async (id) => {
    setBusy((b) => ({ ...b, [id]: 'status' }));
    try {
      await apiPost(`unsubs/${id}/status`, {});
      load();
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[id]; return n; });
    }
  };

  const totalPages = Math.max(1, Math.ceil((total || 0) / 25));

  if (error)         return <div className="mg-card mg-error">{error}</div>;
  if (items === null) return <div className="mg-card">Lade …</div>;
  if (items.length === 0) {
    return <div className="mg-card mg-muted">Noch keine durchgeführten Abmeldungen.</div>;
  }

  return (
    <div className="mg-stack">
      {items.map((u) => {
        const apiPill = STATUS_TONE[u.api_status] || { label: u.api_status || '—', cls: 'mg-pill--muted' };
        const dsnPill = u.dsn_status ? (STATUS_TONE[u.dsn_status] || { label: u.dsn_status, cls: 'mg-pill--muted' }) : null;
        const manualUrl = safeExternalUrl(u.api_detail && u.api_detail.manual_url);
        const needsManual = u.api_status === 'needs_manual' && manualUrl;
        return (
          <div key={u.id} className="mg-card">
            <div style={{ display: 'flex', justifyContent: 'space-between', gap: '1rem', flexWrap: 'wrap' }}>
              <div style={{ flex: 1, minWidth: 0 }}>
                <strong>{u.msg_from_name || u.msg_from_addr || '(unbekannter Absender)'}</strong>
                <div className="mg-muted mg-tiny">{u.msg_subject || '(kein Subject)'}</div>
              </div>
              <div style={{ display: 'flex', gap: '0.4rem', flexWrap: 'wrap', alignItems: 'baseline' }}>
                <span className={'mg-pill ' + apiPill.cls}>{apiPill.label}</span>
                {dsnPill && <span className={'mg-pill ' + dsnPill.cls}>DSN: {dsnPill.label}</span>}
                {u.kind && <span className="mg-pill mg-pill--muted">{u.kind}{u.one_click ? ' · 1-click' : ''}</span>}
              </div>
            </div>
            <p className="mg-muted mg-tiny" style={{ margin: '0.5rem 0 0', wordBreak: 'break-all' }}>
              {u.target} · {fmtDate(u.created_at)}
            </p>
            {(needsManual || u.kind === 'mailto' || u.api_message_id) && (
              <div style={{ marginTop: '0.5rem', display: 'flex', gap: '0.4rem', flexWrap: 'wrap' }}>
                {needsManual && (
                  <a
                    className="mg-btn mg-btn--primary"
                    href={manualUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    title="Anbieter akzeptiert keine 1-Klick-Abmeldung — Formular im Browser abschließen."
                  >
                    ↗ Abmelde-Seite öffnen
                  </a>
                )}
                {(u.kind === 'mailto' || u.api_message_id) && (
                  <button className="mg-btn" disabled={!!busy[u.id]} onClick={() => refresh(u.id)}>
                    {busy[u.id] === 'status' ? '…' : '↻ Status'}
                  </button>
                )}
              </div>
            )}
          </div>
        );
      })}

      {totalPages > 1 && (
        <div className="mg-card" style={{ textAlign: 'center' }}>
          <button className="mg-btn" disabled={page <= 1} onClick={() => setPage(page - 1)}>‹ Zurück</button>
          {' '}Seite {page} / {totalPages}{' '}
          <button className="mg-btn" disabled={page >= totalPages} onClick={() => setPage(page + 1)}>Weiter ›</button>
        </div>
      )}
    </div>
  );
}

/**
 * Fasst die drei Teilergebnisse einer "Sender vernichten"-Aktion in einem
 * User-lesbaren Text zusammen. Zeigt jede Teil-Aktion als eigene Zeile, damit
 * der User sieht, was durchging und was nicht (z.B. Abmeldung tot, Purge ok).
 */
// Kampagnen-Ansicht: gruppiert Mails nach body_fingerprint (Newsletter-
// oder Massenmail-Vorlagen). Aus jeder Kampagne ist mit einem Klick
// alles zu quarantaenisieren/loeschen/whitelisten/blacklisten — statt
// jede Mail einzeln.
function Campaigns() {
  const [items, setItems] = useState(null);
  const [busy, setBusy]   = useState({});
  const [error, setError] = useState(null);
  const [expanded, setExpanded] = useState(null);
  const [minCount, setMinCount] = useState(3);

  const load = useCallback(async () => {
    setError(null);
    try {
      const { status, body } = await apiGet(`inbox/campaigns?min_count=${minCount}`);
      if (status === 200 && body?.ok) setItems(body.items || []);
      else setError('HTTP ' + status);
    } catch (e) { setError(String(e)); }
  }, [minCount]);

  useEffect(() => { load(); }, [load]);

  const doAction = async (fp, action, label) => {
    if (!window.confirm(`${label} — bist du sicher? Betrifft alle Mails dieser Kampagne.`)) return;
    setBusy((b) => ({ ...b, [fp]: action }));
    try {
      const { status, body } = await apiPost(`inbox/campaigns/${fp}/action`, { action });
      if (status === 200 && body?.ok) {
        const parts = [];
        if (typeof body.done === 'number')          parts.push(`${body.done} bearbeitet`);
        if (body.skipped)                            parts.push(`${body.skipped} übersprungen`);
        if (body.errors)                             parts.push(`${body.errors} Fehler`);
        if (typeof body.rules_created === 'number')  parts.push(`${body.rules_created} Regel(n) angelegt`);
        alert(parts.join(', ') || 'ok');
        load();
      } else {
        alert('Fehlgeschlagen: HTTP ' + status);
      }
    } finally {
      setBusy((b) => { const n = { ...b }; delete n[fp]; return n; });
    }
  };

  if (error) return <div className="mg-card mg-error">{error}</div>;
  if (items === null) return <div className="mg-card">Lade …</div>;

  return (
    <>
      <div className="mg-row" style={{ gap: 6, marginBottom: 8, alignItems: 'center' }}>
        <span className="mg-muted mg-tiny">Mindestgröße:</span>
        {[3, 5, 10, 25].map((n) => (
          <button
            key={n}
            className={'mg-btn mg-tiny ' + (minCount === n ? 'mg-btn--primary' : '')}
            onClick={() => setMinCount(n)}
          >≥ {n}</button>
        ))}
      </div>
      {items.length === 0 ? (
        <div className="mg-card mg-muted">Keine Kampagnen mit ≥ {minCount} Mails gefunden.</div>
      ) : (
        <div className="mg-stack">
          {items.map((c) => {
            const isOpen = expanded === c.body_fingerprint;
            const dangerous  = c.max_verdict === 'dangerous';
            const suspicious = c.max_verdict === 'suspicious';
            return (
              <div key={c.body_fingerprint} className="mg-card" style={{ padding: '12px 14px' }}>
                <div style={{ display: 'flex', gap: 10, alignItems: 'baseline', flexWrap: 'wrap' }} onClick={() => setExpanded(isOpen ? null : c.body_fingerprint)} role="button" tabIndex={0}>
                  <strong style={{ fontSize: 14 }}>{c.from_name || c.from_addr || '(unbekannt)'}</strong>
                  {c.from_name && c.from_addr && <span className="mg-muted mg-tiny">{c.from_addr}</span>}
                  <span className={'mg-pill ' + (dangerous ? 'mg-pill--err' : suspicious ? 'mg-pill--warn' : 'mg-pill--muted')}>
                    {c.message_count} Mails
                  </span>
                  {c.quarantined_count > 0 && <span className="mg-pill mg-pill--muted">🛡 {c.quarantined_count} quar.</span>}
                  {c.unsub_count > 0        && <span className="mg-pill mg-pill--ok">✉ {c.unsub_count} Unsub</span>}
                  <span className="mg-muted mg-tiny" style={{ marginLeft: 'auto' }}>{fmtDate(c.last_seen)}</span>
                </div>
                <div style={{ fontSize: 13, marginTop: 6 }}>{c.sample_subject || <em className="mg-muted">(kein Betreff)</em>}</div>
                {isOpen && (
                  <div className="mg-form__row" style={{ marginTop: 10, gap: 6, flexWrap: 'wrap' }}>
                    <button className="mg-btn mg-tiny" onClick={() => navigateInboxByFingerprint(c.body_fingerprint)}>Alle Mails zeigen</button>
                    <button className="mg-btn mg-tiny" disabled={!!busy[c.body_fingerprint]} onClick={() => doAction(c.body_fingerprint, 'whitelist', 'Absender whitelisten')}>
                      {busy[c.body_fingerprint] === 'whitelist' ? '…' : '✓ Absender als sicher'}
                    </button>
                    <button className="mg-btn mg-tiny" disabled={!!busy[c.body_fingerprint]} onClick={() => doAction(c.body_fingerprint, 'blacklist', 'Absender blockieren')}>
                      {busy[c.body_fingerprint] === 'blacklist' ? '…' : '⛔ Absender blocken'}
                    </button>
                    <button className="mg-btn mg-tiny" disabled={!!busy[c.body_fingerprint]} onClick={() => doAction(c.body_fingerprint, 'quarantine', 'Alle Mails der Kampagne quarantänisieren')}>
                      {busy[c.body_fingerprint] === 'quarantine' ? '…' : '🛡 Alle in Quarantäne'}
                    </button>
                    <button className="mg-btn mg-tiny" style={{ color: 'var(--mg-err)' }} disabled={!!busy[c.body_fingerprint]} onClick={() => doAction(c.body_fingerprint, 'purge', 'Alle Mails der Kampagne endgueltig löschen')}>
                      {busy[c.body_fingerprint] === 'purge' ? '…' : '🗑 Alle endgültig weg'}
                    </button>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}
    </>
  );
}

function navigateInboxByFingerprint(fp) {
  // Portal-Inbox mit Fingerprint-Filter — die Inbox-View liest ?fingerprint aus URL-Params.
  const base = (((window.itdatexMailguard || {}).portalUrl || '/portal/').replace(/\/$/, ''));
  window.location.href = `${base}/inbox?fingerprint=${encodeURIComponent(fp)}`;
}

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
 * Baut aus der Unsub-API-Antwort eine für den User lesbare Fehlermeldung.
 * Priorisiert `detail` (Backend-Erklärung) über den letzten attempt-Status
 * über den generischen error-Code. HTTP 409 = Doppelklick-Lock, 422 = keine
 * Optionen im List-Unsubscribe-Header — beide brauchen eigene Texte, weil
 * der User sonst denkt, das System sei kaputt.
 */
function formatUnsubError(body, status) {
  if (status === 402 && body.error === 'plan_limit_reached') {
    return '⚠ Free-Plan-Limit erreicht: ' + body.used + ' von ' + body.limit + ' Abmeldungen in diesem Monat verbraucht. Upgrade unter „Plan" für unbegrenzt.';
  }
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

function fmtDate(s) {
  if (!s) return '';
  const d = new Date(s.replace(' ', 'T') + 'Z');
  return isNaN(d) ? s : d.toLocaleString();
}
