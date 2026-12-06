# Onboarding-Consent für Cloud-LLM (Solo/Plus/Pro)

**Stand:** 2026-12-05

## Kontext

Die Pläne Solo, Plus und Pro setzen `llm_enabled = 1` (`src/Saas/Plans.php`).
Damit fließen Subject + Body von Grauzonen-Mails (Heuristik-Score 30–69) an
zwei Empfänger in den USA:

- **Ollama Inc. (USA)** — Tiefenanalyse (`deep`-Modus über den Antiphish-API-Dienst).
- **Anthropic, PBC (San Francisco, USA)** — KI-Zweitmeinung (Claude), nur wenn
  `llm_enabled = 1` und `cloud_consent_at` gesetzt ist.

Zusätzlich wird bei der automatischen IMAP-Erkennung nur die **Domain** der
Mail-Adresse an Ollama Inc. übermittelt (kein Mail-Inhalt, keine Einwilligung
gekoppelt — Abschnitt 10.2 der Datenschutzerklärung).
Der Free-Plan hat keine Cloud-Analyse.

## Consent-Text (Checkbox-Label vor Plan-Auswahl)

> ☐ **Ich willige ein, dass für die KI-gestützte Phishing-Erkennung Subject und
> Body verdächtiger E-Mails (Heuristik-Score 30–69, typisch < 10 % der Mails)
> an Ollama Inc. (USA) zur Tiefenanalyse und an Anthropic, PBC (San Francisco,
> USA) zur KI-Zweitmeinung (Claude) übermittelt und dort durch KI-Modelle bewertet
> werden. Diese Übermittlung in ein Drittland (USA) erfolgt auf Grundlage der
> EU-Standardvertragsklauseln (SCC, Modul 2) gemäß Art. 46 Abs. 2 lit. c DSGVO.
> Ich wurde in der
> [Datenschutzerklärung Abschnitt 10.2](https://wp.itdatex.support/datenschutz/#sec-10-2)
> über die Einzelheiten informiert. Ich kann diese Einwilligung jederzeit
> mit Wirkung für die Zukunft widerrufen (Plan-Wechsel auf Free oder Abwahl der
> Checkbox im Portal unter „Plan"). Die Rechtmäßigkeit der bis zum Widerruf
> erfolgten Verarbeitung bleibt davon unberührt.**

## Begleittext oberhalb der Checkbox

> Der von dir gewählte Plan (Solo / Plus / Pro) enthält die KI-Tiefenanalyse
> über Ollama Inc. und Anthropic (USA). Wenn du das nicht möchtest, wähle den
> **Free**-Plan — dort findet ausschließlich die lokale heuristische Prüfung
> statt; keine Mail-Inhalte werden an einen KI-Anbieter übermittelt.

## Umsetzungshinweise

1. **DB-Migration v11:** neue Spalte `mg_customers.cloud_consent_at DATETIME NULL`.
   Bei NULL gilt: keine Einwilligung erteilt; Deep-Scan darf nicht aktiv sein.
   (Teilweise umgesetzt: Spalte existiert, Widerruf über Portal-Checkbox.)
2. **`src/Customer/Auth::register`** + **`src/Saas/Onboard::handle_checkout_start`**
   erweitern: Pflicht-Checkbox-Param `cloud_consent: true`, vor Stripe-Checkout
   validieren. Bei `false` → kein kostenpflichtiger Plan möglich (Auto-Downgrade auf Free).
3. **`src/Saas/Webhook::set_plan_for_customer`**: `llm_enabled` nur dann auf 1
   setzen, wenn `cloud_consent_at IS NOT NULL`. Sonst auf 0 zwingen, auch
   wenn der Plan technisch `llm_enabled => true` sagt.
4. **Plan.jsx Toggle:** On/Off-Schalter über `POST /itdatex-mailguard/v1/me/cloud-consent`
   (setzt/zieht `cloud_consent_at` zurück; Aus = `llm_enabled` synchron auf 0).
5. **Bestands-Kunden:** Für Einzelfälle, die vor dem Consent-Text-Update vom
   2026-12-05 eingewilligt haben und dessen Weitergeltung ausdrücklich geprüft
   wurde, ist kein erneuter Dialog vorgesehen. Für alle übrigen Bestandskunden ist
   das Vorgehen offen. Ohne `cloud_consent_at` läuft keine Cloud-Analyse; das
   erzwingt `ScanService::scan_message()`.
6. **Auditierbarkeit:** zusätzliche Spalte `cloud_consent_text_version
   VARCHAR(20)` mitloggen, damit bei späteren Text-Änderungen klar bleibt,
   welcher Wortlaut Zustimmungsgrundlage war.
