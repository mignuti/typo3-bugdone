# bugd.one für TYPO3

Bindet [bugd.one](https://bugd.one) in deine TYPO3-Website ein, per TypoScript und ohne Änderung
am Fluid-Template:

- **Meldeknopf** für Besucher: Bug melden mit Text und Screenshot (Passwort- und Zahlungsfelder
  werden automatisch geschwärzt). Hast du im bugd.one-Projekt Support oder Feedback aktiviert,
  zusätzlich Fotos und Sprachnachrichten.
- **JavaScript-Fehler** (optional): unbehandelte Fehler im Browser deiner Besucher landen als
  Crashes im bugd.one-Dashboard, mit den letzten Schritten davor.

- **PHP-Fehler** (optional, mit Server-Key): nicht abgefangene Exceptions, Fehler in
  Inhaltselementen („Oops, an error occurred!“), von TYPO3 protokollierte Fehler (z. B.
  fehlgeschlagene Scheduler-Aufgaben) und fatale Fehler – in Frontend, Backend und CLI.

Der Crash-Reporter kommt in den `<head>`, das Meldeformular ans Seitenende. Die Sprache des
Formulars folgt der Sprache der Seite; als Release wird die TYPO3-Version gemeldet.

Kompatibel: **TYPO3 11.5, 12.4, 13.4 und 14**, PHP 7.4 bis 8.5. Getestet auf 13.4 und 14.3.

## Voraussetzung: bugd.one-Konto und Projekt

1. Auf [bugd.one](https://bugd.one) registrieren. Neue Konten testen alle Pro-Funktionen 7 Tage
   kostenlos, ohne Kreditkarte. Danach nimmt das Projekt mit Pro (9,90 €/Monat) oder Team
   (29,90 €/Monat) weiter Meldungen an.
2. Ein Projekt anlegen und unter **Projekt → Einstellungen** den **Projekt-Key** (`bk_live_…`)
   kopieren. Er ist öffentlich gedacht und steht später im Seitenquelltext. Den **Server-Key**
   (`bk_server_…`) brauchst du nur für PHP-Fehler – er gehört ausschließlich in die
   Erweiterungs-Konfiguration (siehe unten), nie in TypoScript.

## Installation

**Mit Composer** (Standard ab TYPO3 12): Den Ordner `bugdone` nach `packages/bugdone` in dein
Projekt kopieren und als lokales Paket einbinden:

```bash
composer config repositories.bugdone path packages/bugdone
composer require mignuti/typo3-bugdone:@dev
vendor/bin/typo3 extension:setup
```

**Ohne Composer** (klassische Installation): Die Datei
[bugdone.zip](https://bugd.one/downloads/typo3/bugdone.zip) unter **Admin Tools → Extensions →
Upload Extension (.zip)** hochladen und aktivieren. Der Dateiname muss `bugdone.zip` bleiben –
TYPO3 leitet daraus den Extension-Key ab.

> **TYPO3 12 und 13:** Der Upload bricht mit **„Extension bugdone is not available“** ab, solange
> die Extension-Verwaltung Erweiterungen nach dem Hochladen automatisch installiert (TYPO3-Fehler,
> auf 13.4 nachgestellt). Abhilfe: **Admin Tools → Settings → Extension Configuration → Configure
> extensions → extensionmanager** → Haken bei **„Install extensions automatically after download
> from TER or file upload“** entfernen, speichern, ZIP erneut hochladen („Extension Upload bugdone
> was uploaded!“) und **bugdone** in der Erweiterungsliste über das Plus-Symbol aktivieren.

## Einrichten

Welcher Weg passt?

- **TYPO3 14** (und 13.4, wenn die Website mit Site Sets arbeitet): **Site Set** – siehe
  „Einrichten mit Site Set“ unten.
- **TYPO3 11 bis 13 mit TypoScript-Datensatz** auf der Root-Seite (Standard bei Websites aus
  diesen Versionen): **statisches Template** – die Schritte direkt hier.

Nie beides gleichzeitig: Ein TypoScript-Datensatz auf der Root-Seite blendet das TypoScript von
Sets aus.

### Einrichten mit Site Set (TYPO3 14, 13.4)

1. **Set hinzufügen:** **Sites → Setup** (TYPO3 13.4: **Site Management → Sites**) → Website
   bearbeiten → Reiter **General** → Feld **Sets for this Site**: rechts unter **Available Items**
   **„bugd.one – Bug Reports & Error Tracking“** anklicken, damit es links unter **Selected Items**
   steht → **Save**.
2. **Einstellungen:** **Sites → Setup** → **Edit settings** bei deiner Website (oder im
   Site-Formular oben **Edit site settings**; TYPO3 13.4: **Site Management → Settings**) → links
   **bugd.one** → **Project key** eintragen, **Capture JavaScript errors** anhaken, optional
   **Privacy policy page** wählen → **Save**. Unter „Report button“ und „Environment and advanced“
   stehen dieselben Optionen wie in der Tabelle unten. Bei deutschem Backend sind die Beschriftungen
   deutsch.
3. Für PHP-Fehler weiter bei „PHP-Fehler erfassen“ – in TYPO3 14 heißt das Menü **System →
   Settings** statt Admin Tools → Settings.

Die Site-Einstellungen landen in `config/sites/<site>/settings.yaml`. Der geheime Server-Key gehört
deshalb nie dorthin, sondern in die Erweiterungs-Konfiguration.

### Einrichten mit statischem Template (TYPO3 11–13)

1. **TypoScript einbinden** – an der Root-Seite deiner Website (die mit dem Globus-Symbol):

   | TYPO3 | Weg |
   |---|---|
   | **13** | **Site Management → TypoScript** → Root-Seite im Seitenbaum anklicken → oben im Auswahlfeld **Edit TypoScript Record** → Datensatz bearbeiten → Reiter **Advanced Options** → Feld **Include TypoScript sets** |
   | **12** | **Site Management → TypoScript** (bzw. **Web → Template**) → Root-Seite → **Edit TypoScript Record** / **Info/Modify** → Reiter **Includes** → **Include static (from extensions)** |
   | **11** | **Web → Template** → Root-Seite → **Info/Modify** → **Edit the whole template record** → Reiter **Includes** → **Include static (from extensions)** |

   In der rechten Liste (**Available Items**) **„bugd.one – Bug Reports & Error Tracking (bugdone)“**
   anklicken, damit der Eintrag links unter **Selected Items** steht, dann **Save**. Hat die Root-Seite
   noch keinen TypoScript-Datensatz, legt TYPO3 ihn über **Create a root TypoScript record** an.
   Mit eigenem Sitepackage kannst du stattdessen
   `@import 'EXT:bugdone/Configuration/TypoScript/constants.typoscript'` (Konstanten) und
   `@import 'EXT:bugdone/Configuration/TypoScript/setup.typoscript'` (Setup) einbinden.
2. **Projekt-Key eintragen:** Im selben Modul (TYPO3 11: Web → Template) oben im Auswahlfeld
   **Constant Editor** wählen, darunter bei **Selected category** **„bugd.one“**. Ein Feld wird erst
   bearbeitbar, wenn du das **Stift-Symbol** davor anklickst. Mindestens **Project key** eintragen und
   – wenn gewünscht – **Capture JavaScript errors** anhaken, dann **Save**. Fehlt die Kategorie
   „bugd.one“, ist Schritt 1 nicht gespeichert oder du hast eine andere Seite gewählt.

| Konstante | Bedeutung |
|---|---|
| **Project key** | `bk_live_…` aus bugd.one. Pflicht: Ohne gültigen Key gibt die Erweiterung nichts aus. |
| **Show the report button** | Meldeknopf an/aus (Standard: an). |
| **Capture JavaScript errors** | Crash-Reporter auf allen Seiten (Standard: aus). |
| **Also report failed requests** | Nur mit JavaScript-Fehlererfassung: Anfragen der Seite an die eigene Website, die mit Serverfehler (5xx) oder Netzwerkfehler scheitern (z. B. Formulare, Shop-Anfragen), als eigene Meldung – Methode, Pfad ohne Query-String, Statuscode (Standard: aus). |
| **Show the report button to** | Allen Besuchern, nur angemeldeten Frontend-Benutzern oder nur Redakteuren mit Backend-Login (zum Testen vor dem Live-Gang). |
| **Privacy policy page** | Seiten-ID deiner Datenschutzerklärung; das Formular verlinkt sie neben der Einwilligung. **Bitte setzen** – du bist für die Meldungen verantwortlich. |
| **Button style / position / Primary color** | Aussehen des Knopfs. |
| **Bottom offset in px / Side offset in px** | Abstand des Knopfs vom unteren bzw. seitlichen Rand (ganze Zahl 0–400, leer = 16 px; gilt nicht für den Stil „Side tab“). Nur nötig, wenn ein anderer schwebender Knopf (Chat, Rückruf, Cookie-Einstellungen) in derselben Ecke sitzt, z. B. 90 bei „Bottom offset“. Mit Site Set (TYPO3 14, 13.4) sind es Site-Einstellungen unter „Report button“ (deutsches Backend: „Abstand unten/seitlich in px“). |
| **Environment** | `Automatic` folgt dem TYPO3-Anwendungskontext (Development/Testing → `development`); Websites unter localhost, *.local, *.test oder privaten IP-Adressen melden immer `development`. Nur `production` löst in bugd.one E-Mails, Webhooks und Chat-Nachrichten aus. |
| **Release** | Optional; Standard ist die TYPO3-Version. |
| **Host** | Nur für Self-Hosting oder Tests ändern. |

3. **Caches leeren:** Blitz-Symbol oben rechts → **Flush frontend caches** (oder Admin Tools →
   Maintenance → **Flush TYPO3 and PHP Cache**). Danach erscheint der Knopf auf der Website.

Heißt das PAGE-Objekt deiner Website nicht `page`, passe die Zeilen `page.headerData.1703` und
`page.footerData.1703` aus `Configuration/TypoScript/setup.typoscript` an deinen Objektnamen an.

## Domain freigeben

Pflegt dein bugd.one-Projekt eine Liste **erlaubter Domains** (Projekt → Einstellungen), trage
dort die Domain deiner Website ein (z. B. `https://example.com`), sonst lehnt bugd.one die
Meldungen ab. Eine leere Liste erlaubt alle Domains.

## Datenschutz

Für die Daten, die über die Erweiterung an bugd.one gehen, bist **du als Website-Betreiber
Verantwortlicher**. bugd.one (Mignuti Media) verarbeitet sie in deinem Auftrag.

**Bevor du den Knopf live schaltest:**

1. **bugd.one in deine Datenschutzerklärung aufnehmen** (Vorschlag unten).
2. Den **Auftragsverarbeitungsvertrag (AVV)** abschließen:
   [bugd.one/datenschutz/avv](https://bugd.one/datenschutz/avv).

**Welche Daten an bugd.one gehen:**

- **Meldeknopf** (nur wenn ein Besucher eine Meldung absendet): der eingegebene Text, was der
  Besucher selbst anhängt (Screenshot des sichtbaren Seitenbereichs – nur auf Knopfdruck, mit
  geschwärzten Passwort- und Zahlungsfeldern –, Bilder; Fotos und Sprachnachrichten nur, wenn im
  Projekt Support oder Feedback aktiv ist), Name und E-Mail-Adresse nur, wenn der Besucher sie
  angibt und einwilligt, die Seitenadresse ohne Parameter, Browser und Betriebssystem, die letzten
  Browser-Konsolenfehler und fehlgeschlagenen Anfragen (E-Mail-Adressen, Tokens und URL-Parameter
  werden vorher entfernt), die Umgebung und das Release.
- **JavaScript-Fehler** (nur wenn aktiviert, für alle Besucher): Fehlermeldung, Stacktrace,
  Seitenadresse ohne Parameter, Browser und Betriebssystem, Umgebung, Release und die letzten
  Schritte vor dem Fehler (Seitenwechsel, angeklicktes Element ohne Text oder Eingaben,
  fehlgeschlagene Anfragen ohne Parameter, Konsolenfehler). Mit **Also report failed requests**
  zusätzlich fehlgeschlagene Anfragen an die eigene Website (5xx, Netzwerkfehler): Methode, Pfad
  ohne Query-String und Statuscode, nie Inhalte von Anfrage oder Antwort.
- **PHP-Fehler** (nur wenn eingeschaltet, vom Server aus): siehe „PHP-Fehler erfassen“ unten –
  keine Besucherdaten, Fehlermeldungen werden vorher bereinigt.
- **Bestand der Erweiterungen** (nur mit Server-Key, abschaltbar): Namen und Versionen von TYPO3,
  PHP und den installierten Erweiterungen – keine personenbezogenen Daten.
- **Anfrage-Kennung** (nur bei eingeschalteter PHP-Fehlererfassung): ein Zufallswert je Aufruf im
  Header `X-Bugdone-Request` und im Meta-Tag `bugdone-request-id`, damit bugd.one Browser- und
  PHP-Fehler desselben Aufrufs verknüpfen kann – ohne Personenbezug, kein Cookie.
- **Nicht übertragen:** Daten deiner Frontend-Benutzer (keine Benutzer-ID, kein Name, keine
  E-Mail-Adresse), Cookies und Formulareingaben.

Wie bei jedem Abruf sieht bugd.one beim Laden der Skripte und beim Senden die IP-Adresse des
Besuchers; bugd.one nutzt sie nur gehasht zur Begrenzung von Anfragen und speichert sie nicht in
der Meldung. Die Erweiterung setzt **keine Cookies**. Erst nach dem Absenden einer Meldung
speichert das Formular einen Zugangsschlüssel im `localStorage` des Browsers, damit der Besucher
Status und Antworten unter „Meine Meldungen“ sehen kann. Die Daten werden bei Cloudflare mit
EU-Jurisdiktion gespeichert. Details: [bugd.one/datenschutz](https://bugd.one/datenschutz).

**Formulierungsvorschlag** für deine Datenschutzerklärung (an deine Einstellungen anpassen):

> Wir nutzen den Dienst bugd.one (Mignuti Media, Deutschland), um Bug-Meldungen,
> Support-Anfragen und Fehlerberichte zu erfassen. Wenn du eine Meldung absendest, werden der von
> dir eingegebene Text, technische Angaben zu Browser und Gerät, die Seitenadresse (ohne
> Parameter) und aktuelle Fehlermeldungen der Browser-Konsole übertragen, dazu alles, was du
> selbst anhängst: ein Screenshot des sichtbaren Seitenbereichs (nur wenn du „Screenshot machen“
> antippst; Passwort- und Zahlungsfelder werden geschwärzt), Bilder, Fotos und Sprachnachrichten.
> Eine E-Mail-Adresse wird nur übertragen, wenn du sie angibst. Ist die Fehlererfassung aktiv,
> werden Fehlermeldungen und technische Details zu Fehlern auf dieser Website (ohne Cookies,
> Formulardaten oder IP-Adressen) übertragen. bugd.one verarbeitet die Daten in unserem Auftrag;
> sie werden bei Cloudflare mit EU-Jurisdiktion gespeichert und nach den Speicherfristen von
> bugd.one gelöscht. Weitere Informationen: https://bugd.one/datenschutz

## PHP-Fehler erfassen

1. Im Menü links unter **Admin Tools** (TYPO3 14: **System**) auf **Settings** klicken. Achtung:
   Es gibt zweimal „Settings“ – das unter **Site Management** bzw. **Sites** ist etwas anderes. TYPO3 fragt dann dein Passwort ab
   („Verify with user password“). In der Kachel **Extension Configuration** auf
   **Configure extensions** klicken und **bugdone** aufklappen:
   - **Report PHP errors to bugd.one** anhaken,
   - **Server key** (`bk_server_…`) aus bugd.one → Projekt → Einstellungen eintragen – oder
     besser das Feld leer lassen und die Umgebungsvariable `BUGDONE_SERVER_KEY` setzen (z. B. in
     `.env` bzw. der Server-Konfiguration). Sie hat Vorrang; das Feld steht im Klartext in
     `config/system/settings.php`. Der Server-Key gehört zum selben Projekt wie der Projekt-Key:
     Wechselst du das Projekt, den Server-Key ebenfalls ersetzen,
   - optional **Also report warnings** (kann viele Meldungen erzeugen), Umgebung, Release.
   Unten auf **Save "bugdone" configuration** klicken. Die Werte landen in der TYPO3-Systemkonfiguration (`config/system/settings.php`
   bzw. `LocalConfiguration.php`) und gelten für Frontend, Backend und CLI.
2. **Testen:** `vendor/bin/typo3 bugdone:test` (klassisch: `typo3/sysext/core/bin/typo3 bugdone:test`).
   Der Testfehler erscheint in bugd.one unter **Crashes** (Filter: development) und löst keine
   Benachrichtigungen aus. Der Befehl sagt auch, wenn der Key falsch ist oder der Tarif fehlt.

**Was erfasst wird:**

- **Nicht abgefangene Exceptions:** Die Erweiterung meldet sie und gibt sie danach an TYPO3s
  eigene Fehlerbehandlung weiter – die Fehlerseite bleibt wie gewohnt.
- **Fehler, die TYPO3 abfängt und nur protokolliert:** vor allem Fehler in Inhaltselementen
  („Oops, an error occurred!“) und fehlgeschlagene Scheduler-Aufgaben – alle Protokolleinträge ab
  Level „error“ (mit Warnungen: ab „warning“). Deprecation-Protokolle werden nie gesendet.
- **Fatale Fehler** (z. B. „Allowed memory size exhausted“), am Ende der Anfrage.
- **Warnungen** (nur wenn eingeschaltet). PHP-Fehler, die TYPO3 laut `SYS/exceptionalErrors` als
  Exception wirft, kommen über den Exception-Weg und werden nicht doppelt gemeldet.

**Wie gesendet wird:** nie während der Anfrage, sondern danach (wo der Server es kann, erst nach
der Antwort an den Besucher), mit 2 Sekunden Timeout je Meldung und höchstens 3 Sekunden
insgesamt; ist bugd.one nicht erreichbar, verwirft die Erweiterung die restlichen Meldungen der
Anfrage. Derselbe Fehler wird höchstens alle 5 Minuten gemeldet, insgesamt höchstens 30 Meldungen
pro 10 Minuten und 5 Warnungen bzw. Protokolleinträge pro Anfrage – fatale Fehler und Exceptions
immer (Zähler in `var/bugdone/`). Die Erweiterung ändert TYPO3s Fehlerbehandlung nicht.

**Umgebung in der Konsole** (Scheduler, Befehle): Dort gibt es keinen aufgerufenen Host; bei
„Automatic“ zählt die Basis-URL der ersten Site (localhost, *.local, *.test, private IP-Adressen →
`development`).

**Gesendet:** Fehlermeldung und Typ (bei TYPO3-Exceptions mit Code), Stacktrace mit Dateipfaden
relativ zum Projekt (ohne Argumente), betroffene Erweiterung, Protokoll-Komponente, Seitenadresse
ohne Query-String, Anfrageart (Frontend/Backend/CLI), PHP-, TYPO3-Version und
Anwendungskontext, Umgebung und Release. **Nicht gesendet:** Cookies, Formulardaten, Query-Strings,
Benutzernamen, IP-Adressen. E-Mail-Adressen, Tokens, API-Keys, Passwörter in Verbindungsdaten und
Namen von Home-Verzeichnissen in Fehlermeldungen werden vor dem Senden durch Platzhalter ersetzt.

**Ein Fehler, zwei Seiten:** Jede Anfrage bekommt eine zufällige Kennung (Request-ID). Sie geht
mit jedem PHP-Fehler der Anfrage mit und steht im Header `X-Bugdone-Request` jeder Frontend-Antwort
sowie als `<meta name="bugdone-request-id">` auf Seiten mit Crash-Reporter oder Meldeknopf. Der
Crash-Reporter im Browser schickt sie mit, bugd.one zeigt dann Browser- und PHP-Fehler desselben
Aufrufs zusammen. Antworten, die ein Proxy oder CDN zwischenspeichern darf (`Cache-Control: public`
mit `max-age`), bekommen keine Kennung.

**Seit dem Update von …** (Einstellung **Report extensions**, Standard an, braucht nur den
Server-Key): Die Erweiterung meldet Namen und Versionen von TYPO3, PHP und allen installierten
Erweiterungen (Systemerweiterungen des Cores ausgenommen) an bugd.one – nur wenn sich etwas
geändert hat, geprüft höchstens alle 10 Minuten am Ende einer Anfrage und sofort nach dem
Aktivieren oder Deaktivieren einer Erweiterung. Updates per Composer fallen so ebenfalls auf.
bugd.one zeigt bei einem neuen Fehler dann, welches Update kurz vorher kam.

**Stille Fehler** (Einstellung **Report silent failures**, Standard an, braucht „Report PHP
errors“): Probleme ohne PHP-Fehler meldet die Erweiterung als Crash vom Typ `SilentFailure` –
Scheduler-Aufgaben, die mehr als eine Stunde überfällig sind (bei zwei Prüfungen hintereinander)
oder deren letzte Ausführung fehlschlug, und E-Mails, die TYPO3 nicht versenden konnte. Geprüft
wird höchstens alle 15 Minuten am Ende einer Anfrage (also auch, wenn der Scheduler gar nicht
läuft), jedes Problem höchstens alle 6 Stunden, solange es besteht. Gesendet werden nur Anzahlen
und Stunden.

**Grenzen:** Fehler, die auftreten, bevor TYPO3 die Erweiterungen lädt, und Exceptions in
CLI-Befehlen, die die Konsole selbst ausgibt (ohne sie zu protokollieren), kommen nicht an.

## Fehlerbehebung

- **Kategorie „bugd.one“ fehlt im Constant Editor:** Schritt 1 (TypoScript einbinden) ist nicht
  gespeichert, oder im Seitenbaum ist nicht die Root-Seite gewählt.
- **Eintrag „bugd.one“ fehlt bei „Include TypoScript sets“ / „Include static“:** Erweiterung im
  Extension-Manager aktivieren und Caches leeren (Admin Tools → Maintenance → Flush TYPO3 and PHP
  Cache). Erst ab Version 1.0.1 erscheint der Eintrag zuverlässig – ältere Versionen ersetzen.
- **Kein Knopf zu sehen:** Caches leeren, prüfen, ob das TypoScript eingebunden ist und
  der Key mit `bk_live_` beginnt. Der Knopf lädt erst kurz nach dem Laden der Seite. Im
  Seitenquelltext nach `widget.umd.js` suchen.
- **„Extension Configuration“ nicht gefunden:** Sie liegt unter **Admin Tools → Settings** (nicht
  Site Management → Settings) und braucht Administrator-Rechte und die Passwort-Bestätigung.
- **PHP-Fehler kommen nicht an:** `vendor/bin/typo3 bugdone:test` ausführen – der Befehl nennt
  falschen Key, fehlenden Tarif oder gesperrte Verbindung.
- **Meldung wird abgelehnt:** Domain unter „Erlaubte Domains“ eintragen (siehe oben) und prüfen,
  ob das bugd.one-Konto einen aktiven Tarif hat.
- **Knopf nur für Redakteure:** „Show the report button to“ steht auf „Logged-in backend users
  only“ – zum Testen gedacht.

## Deinstallieren

Beim Deaktivieren im Extension-Manager entfernt die Erweiterung den Ordner `var/bugdone/` (lokale
Drossel, Stand von Bestand und Prüfungen). Bei Composer-Installationen (`composer remove mignuti/typo3-bugdone`) gibt es dafür kein
Ereignis – `var/bugdone/` dann von Hand löschen. Den Server-Key entfernst du in der
Erweiterungs-Konfiguration (Feld leeren) bzw. aus `config/system/settings.php`
(`EXTENSIONS/bugdone`) und die Umgebungsvariable `BUGDONE_SERVER_KEY`, falls gesetzt.

## Versionen

- **1.3.0** (2026-12-09): **Seit dem Update von …** – die Erweiterung meldet Namen und Versionen
  von TYPO3, PHP und den installierten Erweiterungen, sobald sie sich ändern; bugd.one zeigt dann,
  nach welchem Update ein Fehler begann. **Ein Fehler, zwei Seiten** – eine Anfrage-Kennung
  verknüpft PHP- und Browserfehler desselben Aufrufs. **Stille Fehler** – überfällige oder
  fehlgeschlagene Scheduler-Aufgaben und fehlgeschlagener E-Mail-Versand werden gemeldet. Beides
  in der Erweiterungs-Konfiguration abschaltbar.
  Sicherheit: Zustandsdateien werden nur noch als eigene reguläre Datei geschrieben (kein Symlink,
  kein harter Link, gehört dem ausführenden Benutzer). Bei 401/403 (z. B. Testphase abgelaufen) gilt
  der Bestand nicht als gesendet: erneuter Versuch frühestens nach 24 Stunden, nach dem Bezahlen
  kommt er also an.

- **1.2.0** (2026-12-06): Neue Option **Also report failed requests** (fehlgeschlagene Anfragen
  an die eigene Website, wie im WordPress- und Contao-Plugin). Server-Key auch per
  Umgebungsvariable `BUGDONE_SERVER_KEY` (Vorrang vor dem Feld). Ein fataler Fehler oder eine
  Exception geht nach mehreren Warnungen in derselben Anfrage nicht mehr verloren. Senden höchstens
  3 Sekunden, bei nicht erreichbarem bugd.one wird der Rest verworfen (vorher bis zu 10 Sekunden
  ohne `fastcgi_finish_request`). Konsole: Umgebung „Automatic“ erkennt lokale Systeme über die
  Site-Basis. Kein `curl_close()` mehr (ab PHP 8.5 veraltet). Deaktivieren räumt `var/bugdone/` auf.
- **1.1.1** und älter: siehe Git-Historie.

## Support

[bugd.one/docs](https://bugd.one/docs#typo3) · media@mignuti.com

Lizenz: GPL-2.0-or-later. Ein Produkt von [Mignuti Media](https://mignuti.com).
