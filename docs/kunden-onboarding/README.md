# MailGuard – Kunden-Onboarding

**Willkommen bei MailGuard.** Diese Anleitung fuehrt Sie Schritt fuer
Schritt durch die Einrichtung – vom ersten Konto bis zum automatischen
Schutz Ihres Posteingangs. Rechnen Sie mit etwa **15–20 Minuten** fuer
die Grundeinrichtung.

> **Was macht MailGuard?** MailGuard verbindet sich mit Ihrem Postfach
> (Outlook, Gmail, GMX, etc.), scannt eingehende Mails auf Phishing,
> Spam, Werbung und unerwuenschte Absender – und raeumt sie je nach
> Einstellung automatisch weg. Sie entscheiden welcher Absender wohin
> gehoert; MailGuard merkt sich das.

---

## Inhalt

1. [Bevor Sie anfangen](#0-bevor-sie-anfangen)
2. [Konto anlegen](#1-konto-anlegen)
3. [Postfach verbinden](#2-postfach-verbinden)
   - [Weg A – Outlook / Hotmail / Office 365](#2a-outlook--hotmail--office-365-microsoft-login)
   - [Weg B – Gmail](#2b-gmail-google-login)
   - [Weg C – GMX, web.de, 1&1 oder andere (IMAP + Passwort)](#2c-gmx-webde-1u1-oder-andere-imap--passwort)
4. [Dashboard – Ihre Schutzuebersicht](#3-dashboard--ihre-schutzuebersicht)
5. [Quarantaene durchsehen](#4-quarantaene-durchsehen)
6. [Newsletter sauber abbestellen](#5-newsletter-sauber-abbestellen)
7. [Auto-Vernichten einrichten](#6-auto-vernichten-einrichten)
8. [Muster- und Inhaltsfilter](#7-muster--und-inhaltsfilter)
9. [Konto absichern – 2FA und Passkeys](#8-konto-absichern--2fa-und-passkeys)
10. [Desktop-App fuer Windows (optional)](#9-desktop-app-fuer-windows-optional)
11. [Haeufige Fragen](#10-haeufige-fragen)

---

## 0. Bevor Sie anfangen

Sie brauchen:

- Eine **gueltige E-Mail-Adresse** fuer Ihr MailGuard-Konto (das muss
  nicht das Postfach sein das Sie schuetzen wollen).
- Zugang zu dem Postfach **das Sie schuetzen moechten** – entweder das
  Login-Passwort (bei GMX/web.de/1&1) **oder** Microsoft-/Google-Login
  (bei Outlook/Gmail).
- Einen aktuellen Browser (Chrome, Firefox, Edge, Safari).

**Portal-Adresse:** `https://wp.itdatex.support/portal/`

Wenn Sie MailGuard zum ersten Mal oeffnen, sehen Sie den Login-Bildschirm.

![Login-Bildschirm](img/00-login.png)

---

## 1. Konto anlegen

### 1.1 Registrieren

Auf dem Login-Bildschirm unten **„Jetzt kostenlos registrieren"** klicken.

![Registrieren-Link](img/01-register-link.png)

Formular ausfuellen:

- **E-Mail:** Ihre Kontakt-Adresse (hier kommen spaeter Warnungen hin)
- **Passwort:** mindestens 12 Zeichen, nicht Ihr Mail-Passwort
- **Passwort wiederholen**

Auf **„Konto anlegen"** klicken.

![Registrierungsformular](img/02-register-form.png)

### 1.2 E-Mail bestaetigen

MailGuard schickt Ihnen jetzt eine Bestaetigungs-Mail. Oeffnen Sie das
Postfach, suchen Sie die Mail von **shop@wp.itdatex.support** und klicken
Sie den Link.

> **Keine Mail bekommen?** Im Spam-Ordner nachsehen. Falls nach 5 Minuten
> immer noch nichts: im Portal unten **„Mail erneut senden"**.

![E-Mail-Verifizierung](img/03-verify-email.png)

### 1.3 Erster Login

Nach Klick auf den Verifizierungs-Link landen Sie automatisch im Portal.
Beim naechsten Besuch melden Sie sich mit Mail + Passwort an.

![Dashboard leer](img/04-dashboard-empty.png)

Das Dashboard ist noch leer – weil Sie noch kein Postfach verbunden haben.
Das ist der naechste Schritt.

---

## 2. Postfach verbinden

Klicken Sie links in der Seitenleiste auf **„Postfaecher"** und dann auf
**„+ Postfach hinzufuegen"**.

![Postfaecher-Uebersicht](img/05-mailboxes-empty.png)

Jetzt waehlen Sie wie Ihr Postfach angeschlossen werden soll. Es gibt
drei Wege – MailGuard schlaegt automatisch den passenden fuer Ihre
E-Mail-Adresse vor:

| Ihr Postfach-Anbieter | Passender Weg |
|---|---|
| @outlook.com, @hotmail.com, @live.de, @msn.com, Office-365 Firmenaccount | **Weg A** |
| @gmail.com, @googlemail.com | **Weg B** |
| @gmx.de, @gmx.net, @web.de, @1und1.de, @t-online.de, @fastmail.com, Firmen-Mail mit IMAP | **Weg C** |

### 2a. Outlook / Hotmail / Office 365 (Microsoft-Login)

Im Postfach-Formular Ihre Mail-Adresse eintragen (z. B.
`max.mustermann@outlook.com`). MailGuard erkennt den Anbieter und zeigt
den blauen **„Mit Microsoft anmelden"**-Button.

![Microsoft-Button](img/06a-microsoft-login.png)

Nach Klick oeffnet sich das Microsoft-Fenster. Dort normal einloggen
(falls Sie nicht schon eingeloggt sind) und die Berechtigung bestaetigen:

- Zugriff auf Posteingang lesen
- Mails verschieben (fuer die Quarantaene)
- Als gelesen markieren

![Microsoft-Berechtigung](img/06b-microsoft-consent.png)

Zurueck im Portal: Haekchen gruen, Status **„Verbunden"**.

![Microsoft-verbunden](img/06c-microsoft-done.png)

> **Firmen-Office-365:** Wenn Ihr Admin OAuth-Apps sperrt, bekommen Sie
> eine Fehlermeldung „nicht autorisiert". In dem Fall mit Weg C
> probieren oder Admin fragen.

### 2b. Gmail (Google-Login)

Mail-Adresse eintragen (`vorname@gmail.com`). MailGuard zeigt
**„Mit Google anmelden"**.

![Google-Button](img/07a-google-login.png)

Google-Fenster: Konto waehlen, dann Berechtigung bestaetigen.

![Google-Berechtigung](img/07b-google-consent.png)

> **Hinweis:** Google zeigt beim ersten Mal „diese App wurde nicht
> verifiziert" – das ist bei selbst gehosteten Tools wie MailGuard
> normal. Klicken Sie **„Erweitert"** → **„weiter zu MailGuard"**.

Zurueck im Portal: Status **„Verbunden"**.

![Gmail-verbunden](img/07c-google-done.png)

### 2c. GMX, web.de, 1&1 oder andere (IMAP + Passwort)

Fuer Anbieter ohne Ein-Klick-Login: Mail-Adresse eintragen, dann
Passwort. MailGuard erkennt den Anbieter und fuellt Server-Daten
automatisch aus.

![IMAP-Formular](img/08a-imap-form.png)

> **Wichtiger Hinweis:** Bei GMX, web.de und 1&1 funktioniert
> **kein** separates „App-Passwort". Sie geben einfach Ihr normales
> Mail-Passwort ein. MailGuard speichert es verschluesselt.

Auf **„Testen & Speichern"** klicken. Der Test dauert 2–5 Sekunden.

![IMAP-Test-OK](img/08b-imap-ok.png)

#### Was tun, wenn der Test scheitert?

- **„authentication failed"** – Passwort ist falsch. **Tipp bei GMX:**
  Haben Sie Ihr Passwort seit dem letzten Login geaendert? Dann einmal
  im GMX-Webmail abmelden und mit dem neuen Passwort direkt im MailGuard
  eintragen.
- **„connect timeout"** – Internet-Problem. 30 Sekunden warten, erneut
  versuchen.
- **„SSL error"** – Anbieter hat Server-Namen geaendert. Haken bei
  **„Erweiterte Einstellungen"** → Server-Daten manuell eintragen.

![IMAP-Fehler-Erweitert](img/08c-imap-advanced.png)

---

## 3. Dashboard – Ihre Schutzuebersicht

Nach dem Verbinden geht's zurueck zum Dashboard – das sieht jetzt so aus:

![Dashboard voll](img/09-dashboard-full.png)

**Die wichtigsten Kacheln:**

| Kachel | Bedeutung |
|---|---|
| **Heute geschuetzt** | Mails die heute geblockt oder gelockt wurden |
| **Diese Woche** | Rueckblick 7 Tage |
| **Aktuelle Warnungen** | Phishing-/Betrugs-Treffer der letzten 24 h |
| **Postbox-Gesundheit** | Score 0–100 (hoch = sauber) |

Der erste Scan Ihres Postfachs laeuft **automatisch im Hintergrund**. Je
nach Postfach-Groesse dauert das 1–30 Minuten. Sie koennen schon jetzt
weitermachen – Ergebnisse tropfen rein sobald sie fertig sind.

> **Tipp:** Wenn Sie in den naechsten Minuten noch nichts sehen, kommen
> Sie spaeter wieder. Scans laufen alle 5 Minuten automatisch.

---

## 4. Quarantaene durchsehen

Klicken Sie links auf **„Quarantaene"** (bzw. **„Scanner"**). Hier
landen Mails die MailGuard als gefaehrlich oder stark verdaechtig
eingestuft hat:

- Phishing (gefaelschte Bank-/PayPal-/Amazon-Mails)
- Betrug (Erbschafts-Scam, gefaelschte Rechnungen)
- Gefaehrliche Anhaenge (Makros, EXE)

![Quarantaene-Liste](img/10-scanner-list.png)

Jede Zeile zeigt:

- **Absender** (Name + Adresse)
- **Betreff**
- **Score** (je hoeher, desto gefaehrlicher – ab 80 ist "sicher Phishing")
- **Warum** (z. B. „Verdaechtige Domain", „Kein SPF", „Passwort gefragt")

Klick auf eine Zeile oeffnet die Mail-Vorschau. Links die Mail, rechts
die Signale die MailGuard gesehen hat.

![Quarantaene-Detail](img/11-scanner-detail.png)

### Ihre Optionen pro Mail

- **In Posteingang zurueck** – falls MailGuard sich geirrt hat
- **Als gefaehrlich bestaetigen** – MailGuard lernt dazu, aehnliche
  Mails werden automatisch gefiltert
- **Fuer immer vernichten** – Mail wird endgueltig geloescht
- **Absender dauerhaft blockieren** – alle kuenftigen Mails von dem
  Absender landen direkt in der Quarantaene

> **Wichtig:** Loeschen in der Quarantaene ist endgueltig. Wenn Sie
> unsicher sind: erst „In Posteingang zurueck", dann in Ruhe pruefen.

---

## 5. Newsletter sauber abbestellen

Links auf **„Newsletter"**. Hier sammelt MailGuard alles was wie
Werbung/Newsletter aussieht – aber **nicht** direkt Spam ist (Sie haben
sich vermutlich irgendwann angemeldet).

![Newsletter-Liste](img/12-newsletters.png)

Pro Absender sehen Sie wie viele Mails er in den letzten 30 Tagen
geschickt hat. Entscheidung:

- **„Zustellen"** – ich will das weiter bekommen → nichts weiter tun
- **„Abbestellen"** – MailGuard klickt fuer Sie den Abbestellen-Link
  in der letzten Mail des Absenders und markiert den Absender als
  abgemeldet
- **„Hart blockieren"** – Absender komplett ignorieren, keine
  Abbestell-Mail (fuer Absender die auf Abbestellen nicht reagieren)

![Newsletter-abbestellen](img/13-unsubscribe.png)

> **Was passiert beim Abbestellen?** MailGuard oeffnet den
> Abbestell-Link in einem geschuetzten Fenster (ohne dass Ihre IP oder
> Cookies verraten werden). Nach 48 h sollten keine Mails mehr kommen.

---

## 6. Auto-Vernichten einrichten

**Auto-Vernichten** ist die schaerfste Waffe von MailGuard: Mails von
bestimmten Absendern oder Domains werden **sofort und endgueltig**
geloescht – ohne dass sie je in Ihrem Posteingang auftauchen.

Links auf **„Auto-Vernichten"**:

![Auto-Vernichten-Uebersicht](img/14-eradicate-overview.png)

Oben sehen Sie **Vorschlaege** – Absender die MailGuard schon oft fuer
Sie wegsortiert hat und die ein guter Kandidat fuer Auto-Vernichten
waeren:

![Vorschlag-Karte](img/15-eradicate-suggestion.png)

Jede Karte zeigt:

- Welche Domain / welcher Absender (plus Beispiel-Adressen)
- Wie viele Mails die letzten 30 Tage
- Warum MailGuard ihn vorschlaegt („nie geantwortet", „immer geloescht")

**Zwei Entscheidungen pro Karte:**

- **„Jetzt vernichten"** – alle kuenftigen Mails von der Adresse werden
  endgueltig geloescht. Historische Mails bleiben wo sie sind.
- **„Jetzt vernichten + Verlauf"** – wie oben, aber zusaetzlich alle
  **bestehenden** Mails von dem Absender werden sofort unwiderruflich
  weggeraeumt. Vorsicht – kein Zurueck.

![Vernichten-Dialog](img/16-eradicate-confirm.png)

> **Confirm-Dialog:** Bei Verlauf-Loesch muss „VERNICHTEN" eingetippt
> werden. Das ist bewusst – wir wollen keine Unfall-Loeschungen.

### Bestehenden Eintrag erweitern

In der Auto-Vernichten-Liste haben Sie pro Eintrag drei Buttons:

- 🗑 **Verlauf nachtraeglich vernichten** – raeumt alte Mails des
  Absenders auf (falls Sie das beim Anlegen nicht wollten)
- **Bearbeiten** – Pattern anpassen
- **× Loeschen** – Auto-Vernichten fuer diesen Absender deaktivieren

![Eradicate-Zeile](img/17-eradicate-row.png)

---

## 7. Muster- und Inhaltsfilter

Fortgeschritten – fuer Spam-Wellen die kein einzelner Absender sind,
sondern per Inhalt / Betreff erkennbar.

Links auf **„Filter"** (bzw. **„Regeln"**):

![Filter-Uebersicht](img/18-rules-overview.png)

### Content-Filter (Inhalt)

Beispiele:

- Alle Mails mit „Gewinnspiel" im Betreff → Quarantaene
- Mails mit Makro-Anhaengen (xls, doc) → Quarantaene
- Mails von unbekannter Domain mit „RE:" im Betreff → Quarantaene

![Content-Filter-Formular](img/19-content-filter.png)

Pro Regel:

- **Was pruefen?** Betreff / Absender-Name / Body / Anhang-Dateiname
- **Wonach suchen?** Exakter Text oder Platzhalter-Muster
- **Was tun?** Quarantaene / Auto-Vernichten / Markieren

### Postbox-Regeln

Globale Regeln pro Postfach – zum Beispiel:

- Alle Mails der letzten 30 Tage mit „Firmen-XYZ" → Ordner „Projekt A"
- Alle Mails von @spam-domain.ru → sofort loeschen

![Postbox-Regel](img/20-postbox-rule.png)

---

## 8. Konto absichern – 2FA und Passkeys

Ihr MailGuard-Konto hat Zugriff auf Ihr **E-Mail-Passwort**. Das muss
gut geschuetzt sein. Zwei Optionen – wir empfehlen **beide**:

### 8.1 Zwei-Faktor-Authentifizierung (2FA)

Zusaetzlich zum Passwort brauchen Sie einen 6-stelligen Code aus einer
Authenticator-App (Google Authenticator, Authy, 1Password, Microsoft
Authenticator).

Links auf **„Konto"** → **„Zwei-Faktor"** → **„Aktivieren"**.

![2FA-Setup-QR](img/21-2fa-setup.png)

- QR-Code mit der Authenticator-App scannen
- 6-stelligen Code eintippen den die App zeigt
- **„Aktivieren"**

Jetzt zeigt MailGuard **10 Backup-Codes**:

![Backup-Codes](img/22-2fa-backup-codes.png)

> **Sichern Sie die Codes JETZT.** Ausdrucken oder in Password-Manager
> speichern. Jeder Code funktioniert einmal. Ohne die Codes und ohne
> Authenticator-App kommen Sie bei Handy-Verlust nur noch per E-Mail-
> Reset rein (dauert 15 Minuten).

Beim naechsten Login werden Sie zusaetzlich zum Passwort nach dem
6-stelligen Code gefragt.

### 8.2 Passkey (noch einfacher + sicherer)

Passkey = Fingerabdruck/Gesichtsscan statt Passwort. Funktioniert mit
iPhone (Face ID), Android (Fingerabdruck), Windows Hello, Mac Touch ID.

Links auf **„Konto"** → **„Passkeys"** → **„Passkey hinzufuegen"**.

![Passkey-Dialog](img/23-passkey-add.png)

Das Geraet fragt nach Fingerabdruck / Face ID. Fertig. Beim naechsten
Login auf **„Mit Passkey anmelden"** klicken – kein Passwort mehr
noetig.

> **Tipp:** Passkey auf mehreren Geraeten anlegen (Handy + Laptop).
> Falls ein Geraet verloren geht, kommen Sie trotzdem rein.

### 8.3 Vertraute Geraete

Links auf **„Konto"** → **„Geraete"**. Hier sehen Sie alle Geraete die
in den letzten 30 Tagen bei MailGuard angemeldet waren.

![Geraete-Liste](img/24-devices.png)

**Was Sie tun koennen:**

- Fremdes Geraet (unbekannter Ort, fremde IP)? → **„Abmelden"** klicken
- Geraet soll 2FA ueberspringen? → Haken bei **„Vertrauen"** (30 Tage lang)
- Alle Geraete auf einmal abmelden (bei Passwort-Diebstahl) → Button
  oben **„Alle anderen Sitzungen beenden"**

---

## 9. Desktop-App fuer Windows (optional)

Die Windows-App laeuft als kleines Tray-Icon neben der Uhr. Vorteile:

- **Push-Benachrichtigung** bei Phishing-Treffern
- **Autostart** – oeffnet sich beim Hochfahren im Hintergrund
- **Kein Browser-Tab noetig** – schneller Zugriff per Klick auf's Icon
- **Automatische Updates** – signiert, verifizierbar

### Download

Portal → **„Konto"** → **„Desktop-App"** oder direkt unter:

`https://wp.itdatex.support/itdatex-mailguard-app/`

![App-Download](img/25-app-download.png)

Zwei Varianten:

- **NSIS-Installer** (`Setup.exe`) – fuer die meisten Nutzer
- **MSI-Paket** (`Setup_de.msi`) – fuer Firmen-Rollout per Group Policy

### Installation

- `Setup.exe` doppelklicken
- Windows warnt evtl. „Unbekannter Herausgeber" – **„Weitere
  Informationen"** → **„Trotzdem ausfuehren"** (die App ist mit Azure
  Trusted Signing signiert – der Warning kommt nur bei brandneuen
  Installern bevor Microsoft sie „kennt")
- Standard-Installation durchklicken

![App-Installer](img/26-app-install.png)

### Erste Nutzung

- App startet automatisch nach Installation
- Login mit Mail + Passwort (+ 2FA wenn aktiv)
- Alle Daten die Sie im Portal eingerichtet haben sind sofort da
- Einmal **„Beim Hochfahren starten"** aktivieren (Settings → Autostart)

![App-Login](img/27-app-login.png)

> **Automatische Updates:** Die App prueft beim Start und alle 6 h ob
> eine neue Version verfuegbar ist. Updates sind minisign-signiert und
> werden nur installiert wenn die Signatur passt.

---

## 10. Haeufige Fragen

### Wie viele Postfaecher kann ich verbinden?

Abhaengig vom Plan – siehe **„Plan"** links in der Seitenleiste. Der
Gratis-Plan startet mit 1 Postfach; Upgrades schalten mehr frei.

### Sieht MailGuard den Inhalt meiner Mails?

Ja – das ist der Punkt. MailGuard liest die Mails um sie zu scannen.
**Die Mails werden nicht bei uns gespeichert** – nur Metadaten (Absender,
Betreff, Score, Zeitpunkt) landen in unserer Datenbank, damit das
Dashboard und die Lern-Logik funktionieren. Die Mail-Inhalte bleiben auf
Ihrem Mail-Server.

### Kann ich MailGuard spaeter wieder loeschen?

Klar. **„Konto"** → **„Konto loeschen"**. Alle Daten (Metadaten,
Passwoerter, Audit-Log) werden innerhalb 24 h unwiderruflich entfernt.
Vor dem Loeschen sollten Sie alle Auto-Vernichten-Eintraege deaktivieren,
sonst bleiben die Mails die MailGuard schon weggeraeumt hat halt weg.

### Was ist mit dem Datenschutz?

Siehe `https://wp.itdatex.support/datenschutz/`. DSGVO-konform,
Server-Standort Deutschland, keine Weitergabe an Dritte, LLM-Scans
laufen gegen Anthropic (USA – mit Standardvertragsklauseln). Wenn Sie
LLM-Scans deaktivieren moechten: **„Konto"** → **„Scanner-Einstellungen"**
→ Haken bei „LLM-Zweitmeinung" entfernen.

### Ich habe mein Passwort vergessen.

Login-Bildschirm → **„Passwort vergessen?"** → Mail-Adresse eintragen.
Sie bekommen einen Reset-Link (15 Minuten gueltig).

### Ich habe mein Handy verloren und komme nicht mehr an 2FA ran.

- Erst: Backup-Codes probieren (haben Sie beim 2FA-Setup gespeichert)
- Wenn auch die weg sind: Login-Bildschirm → **„2FA verloren?"** →
  Mail-Adresse eintragen → 6-stelligen Code aus Reset-Mail eingeben →
  2FA ist deaktiviert → neu einrichten

### Warum landen manche wichtige Mails in der Quarantaene?

Zwei Gruende:
- Der Absender hat kein SPF/DKIM – MailGuard erkennt das als
  „nicht authentifiziert"
- Der Inhalt enthaelt Phishing-Vokabeln (z. B. „Account verifizieren")

**Loesung:** Mail in der Quarantaene oeffnen → „In Posteingang zurueck"
+ „Absender dauerhaft erlauben". Beim naechsten Mal laesst MailGuard
diese Absender durch.

### Mein Postfach ist bei einem Firmen-Exchange-Server. Geht das?

Ja, per **Weg C** (IMAP + Passwort). Wenn Exchange IMAP nicht
freigeschaltet hat, bitten Sie Ihren Admin das zu aktivieren. Alternative:
Exchange → Outlook.com-Weiterleitung → **Weg A**.

### Wie kann ich Support kontaktieren?

Mail an **support@itdatex.support**. Antwort ueblicherweise innerhalb
24 h (Werktage).

---

**Fertig.** Ihr Postfach ist jetzt geschuetzt. Wenn Sie in ein paar Tagen
wiederkommen: Dashboard zeigt wie viel MailGuard fuer Sie geblockt hat.
Hoffentlich viel. 👊

---

*Letzte Aktualisierung: 2026-11-20 — MailGuard v0.74.6*
