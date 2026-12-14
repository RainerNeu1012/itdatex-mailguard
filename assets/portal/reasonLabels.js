// Lesbare Namen fuer die Scan-Gruende des Servers (scan_reasons[].rule).
// Unbekannte Codes fallen auf den Code selbst zurueck.
export const REASON_LABELS = {
  sender_content_mismatch:    { icon: '🎭', label: 'Absender passt nicht zum Inhalt' },
  display_name_spoof:         { icon: '🎭', label: 'Markenname im Absender gefälscht' },
  auto_destroy_skipped:       { icon: '🛡', label: 'Nicht automatisch vernichtet' },
  llm_second_opinion:         { icon: '🧠', label: 'KI-Zweitmeinung' },
  llm_analysis:               { icon: '🧠', label: 'LLM-Analyse' },
  llm_cache_hit:              { icon: '💾', label: 'LLM-Cache' },
  sender_trust:               { icon: '👤', label: 'Absender-Vertrauen' },
  crowd_domain:               { icon: '👥', label: 'Von mehreren Kunden gesperrt' },
  customer_whitelist:         { icon: '✓', label: 'Deine Whitelist-Regel' },
  customer_blacklist:         { icon: '⛔', label: 'Deine Blacklist-Regel' },
  unresolvable_sender_domain: { icon: '🌐', label: 'Absender-Domain unglaubwürdig' },
  unresolvable_link_domain:   { icon: '🔗', label: 'Link-Domain unglaubwürdig' },
  lookalike_domain:           { icon: '🔤', label: 'Nachgeahmte Domain' },
  punycode_domain:            { icon: '🔤', label: 'Sonderzeichen-Domain' },
  mixed_script_domain:        { icon: '🔤', label: 'Gemischte Schriftzeichen in Domain' },
  young_domain:               { icon: '🆕', label: 'Sehr junge Domain' },
  reply_to_mismatch:          { icon: '↩', label: 'Antwort-Adresse weicht ab' },
  auth_spf_fail:              { icon: '✉', label: 'SPF fehlgeschlagen' },
  auth_dkim_fail:             { icon: '✉', label: 'DKIM fehlgeschlagen' },
  auth_dmarc_fail:            { icon: '✉', label: 'DMARC fehlgeschlagen' },
  urlhaus_hit:                { icon: '☣', label: 'Gemeldete Schad-URL' },
  url_reputation:             { icon: '☣', label: 'Von Google als gefährlich gemeldet' },
  qrcode_in_mail:             { icon: '▦', label: 'QR-Code in der Mail' },
  quishing_suspicion:         { icon: '▦', label: 'QR-Code-Phishing-Verdacht' },
  cold_outreach:              { icon: '📢', label: 'Kaltakquise-Muster' },
  'attachment.malware_found':          { icon: '☣', label: 'Schadsoftware im Anhang' },
  'attachment.dangerous_ext':          { icon: '📎', label: 'Gefährlicher Anhang-Typ' },
  'attachment.double_extension':       { icon: '📎', label: 'Doppelte Dateiendung' },
  'attachment.macro_office':           { icon: '📎', label: 'Office-Datei mit Makros' },
  'attachment.mime_mismatch':          { icon: '📎', label: 'Anhang-Typ passt nicht zur Endung' },
  'attachment.encrypted_archive_hint': { icon: '📎', label: 'Verschlüsseltes Archiv' },
  'email.url::url.long':                { icon: '🔗', label: 'Ungewöhnlich langer Link' },
  'email.url::url.credential_keywords': { icon: '🔗', label: 'Login-Wörter im Link' },
  'email.url::url.suspicious_tld':      { icon: '🔗', label: 'Link mit auffälliger Endung' },
  'email.url::url.nonstandard_port':    { icon: '🔗', label: 'Link mit ungewöhnlichem Port' },
  'email.url::url.shortener':           { icon: '🔗', label: 'Kurzlink' },
  'email.url::url.many_subdomains':     { icon: '🔗', label: 'Link mit vielen Subdomains' },
  'email.url::url.ip_host':             { icon: '🔗', label: 'Link auf IP-Adresse' },
  url_shortener:              { icon: '🔗', label: 'Kurzlink' },
  'email.money_keywords':     { icon: '💰', label: 'Geld-Wortfeld' },
  'email.urgency_keywords':   { icon: '⏰', label: 'Zeitdruck-Formulierung' },
  'email.shouting_subject':   { icon: '📣', label: 'Betreff in Großbuchstaben' },
  bec_heuristic:              { icon: '💼', label: 'Chef-Betrug-Muster' },
  user_feedback_trust:        { icon: '👍', label: 'Deine Rückmeldung: sicher' },
  user_feedback_boost:        { icon: '👎', label: 'Deine Rückmeldung: verdächtig' },
  llm_unavailable:            { icon: '🧠', label: 'KI nicht erreichbar' },
  backfill_fail:              { icon: '⚠', label: 'Nachladen fehlgeschlagen' },
  scan_error:                 { icon: '⚠', label: 'Scan-Fehler' },
  sender_spoof:               { icon: '👥', label: 'Absender-Spoofing' },
  phish_keyword:              { icon: '⚠', label: 'Phishing-Wortfeld' },
  suspicious_link:            { icon: '🔗', label: 'Verdächtiger Link' },
  urgent_call_to_action:      { icon: '⏰', label: 'Zeitdruck-Formulierung' },
  known_newsletter:           { icon: '📰', label: 'Bekannter Newsletter' },
  known_service:              { icon: '✓', label: 'Bekannter Anbieter' },
  trusted_sender:             { icon: '👤', label: 'Vertrauenswürdiger Absender' },
  unknown_sender:             { icon: '❓', label: 'Unbekannter Absender' },
  attachment_pdf:             { icon: '📄', label: 'PDF-Anhang' },
  small_amount_pay:           { icon: '💰', label: 'Klein-Betrag-Zahlung' },
  loud_marketing:             { icon: '📣', label: 'Marketing-Sprache' },
};

// Vereinheitlicht einen Grund. Die KI-Zweitmeinung kommt als
// {code, label, detail:{reasons:[]}} statt {rule, description}.
export function normalizeReason(r) {
  if (typeof r === 'string') return { rule: '', icon: '•', label: r, description: r, score: 0 };
  const rule = String(r?.rule || r?.code || '');
  const meta = REASON_LABELS[rule] || { icon: '•', label: rule || 'Sonstiges' };
  let description = [r?.description, r?.label, r?.detail].find((v) => typeof v === 'string' && v) || '';
  const sub = r?.detail && Array.isArray(r.detail.reasons) ? r.detail.reasons.filter((x) => typeof x === 'string') : [];
  if (sub.length) description = (description ? description + ': ' : '') + sub.join('; ');
  const score = Number(r?.score) || 0;
  return { rule, icon: meta.icon, label: meta.label, description, score };
}

// "+40", "−30", "" bei 0
export function scoreText(score) {
  const n = Number(score) || 0;
  return n > 0 ? '+' + n : n < 0 ? '−' + Math.abs(n) : '';
}
