# Leiterrunde Anmeldung

**Anmeldungen für Freizeiten und Aktionen auf eurer WordPress-Website.** Familien melden ihre Kinder in wenigen Schritten an, auch am Handy. Die Daten landen direkt in eurer Nextcloud, in der App [Veranstaltungen](https://github.com/ollimaz/leiterrunde_veranstaltungen).

[Neueste Version herunterladen](https://github.com/ollimaz/leiterrunde-anmeldung/releases/latest) · [Änderungen](CHANGELOG.md) · [Fehler melden](https://github.com/ollimaz/leiterrunde-anmeldung/issues)

![Vier Schritte der Anmeldung am Handy](.github/screenshots/anmeldung.png)

## Was das Plugin kann

- **Einfache Anmeldung:** eine Frage pro Bildschirm, Geschwister in einem Durchgang, auch ohne JavaScript.
- **Seiten für jede Veranstaltung:** Termin, Ort, Preise und Flyer kommen von selbst aus Nextcloud, dazu eine Liste aller Veranstaltungen.
- **Bekannte Familien:** Mit einem Code aus der E-Mail müssen sie nicht alles neu eingeben.
- **Warteliste, Vorverkauf, Mitglieder- und Geschwisterpreise:** So, wie ihr es in Nextcloud eingestellt habt.
- **E-Mails:** Bestätigung mit Zahlungsangaben, Änderungen, Zahlungseingang und eine Erinnerung, die Daten zu prüfen. Einen eigenen Text für die Bestätigung hinterlegt ihr in Nextcloud.
- **Familienseite:** Eltern sehen Kinder, Anmeldungen und offene Beiträge, ändern Kontaktdaten und stornieren selbst.
- **Datensparsam:** WordPress behält nur, was es für die E-Mails braucht, und löscht es nach der Veranstaltung. Der Browser spricht nie direkt mit Nextcloud.

![Seite einer Veranstaltung mit Flyer und Anmeldung](.github/screenshots/veranstaltung.png)

![Familienseite mit offenen Beiträgen, Kindern und Kontaktdaten](.github/screenshots/familienseite.png)

## Die Apps der Leiterrunde

| App | Wofür |
|---|---|
| [Leiterrunde](https://github.com/ollimaz/leiterrunde) | Personen, Rollen und Rechte, Dokumente. Grundlage für alle anderen Apps |
| [Veranstaltungen](https://github.com/ollimaz/leiterrunde_veranstaltungen) | Freizeiten und Aktionen mit Anmeldungen, Familien, Nachrichten und Kiosk |
| [Finanzen](https://github.com/ollimaz/leiterrunde_finanzen) | Auslagen, Zahlungseingänge, Bankkonten |
| [Schulungen](https://github.com/ollimaz/leiterrunde_schulungen) | Nachweise, Führungszeugnisse, Erinnerungen |
| [Messdienerplan](https://github.com/ollimaz/leiterrunde_messdienerplan) | Dienstplan mit Abfrage und automatischer Einteilung |
| [Leiterrunde Anmeldung](https://github.com/ollimaz/leiterrunde-anmeldung) | WordPress-Plugin: Anmeldung auf eurer Website |

## Voraussetzungen

- WordPress 6.2 oder neuer, PHP 8.1 oder neuer, HTTPS
- Nextcloud mit den Apps „Leiterrunde“ und „Veranstaltungen“. Für alle Funktionen braucht es „Veranstaltungen“ ab 0.0.28, für das Bankkonto in Zahlungshinweisen auch „Finanzen“ ab 0.0.11.

## Installation

1. Das ZIP der [neuesten Version](https://github.com/ollimaz/leiterrunde-anmeldung/releases/latest) in WordPress unter „Plugins → Neues Plugin hinzufügen → Plugin hochladen“ installieren und aktivieren.
2. In `wp-config.php` eintragen (oberhalb von „That's all, stop editing“):

   ```php
   define( 'LR_NC_SYNC_URL', 'https://cloud.example.org/index.php/apps/leiterrunde/api/sync' );
   define( 'LR_SHARED_SECRET', '...' ); // aus den Nextcloud-Einstellungen
   ```

   Alternativ geht beides unter „Anmeldungen → Einstellungen“. Konstanten haben Vorrang.
3. In Nextcloud als Website-Adresse die Basis-URL von WordPress eintragen, ohne Pfad.
4. In WordPress unter „Einstellungen → Allgemein“ die Zeitzone „Berlin“ wählen. Anmeldeschluss und Vorverkauf richten sich danach.
5. „Verbindung testen“ klicken.
6. Veranstaltung in Nextcloud veröffentlichen. Sie erscheint unter „Anmeldungen“.
7. Block „Leiterrunde Anmeldung“ oder Shortcode auf einer Seite einfügen:

   - `[leiterrunde_anmeldung]` zeigt die offene Veranstaltung, bei mehreren eine Auswahl.
   - `[leiterrunde_anmeldung event="evt-…"]` zeigt genau eine. Die Kennung steht in der Übersicht.

   - `[leiterrunde_teilnahmebedingungen]` zeigt die Teilnahmebedingungen aus Nextcloud (App ab 0.0.48). Es gibt auch den Block „Teilnahmebedingungen“. Ändert ihr den Text in Nextcloud, ändert er sich auf der Seite und im Formular.
   - `[leiterrunde_datenschutz]` zeigt genauso die Datenschutzerklärung aus Nextcloud (App ab 0.0.51), auch als Block. Die Seite am besten zusätzlich unter „Einstellungen → Datenschutz“ in WordPress auswählen.
   - `[leiterrunde_veranstaltungen]` listet alle kommenden Veranstaltungen, darunter ein Knopf zur Übersicht. `anzahl="3"` begrenzt die Liste, `vergangene="ja"` zeigt auch die vergangenen. `schlagwort="minis"` zeigt nur Veranstaltungen mit diesem Schlagwort, mehrere mit Komma getrennt.
   - `[leiterrunde_karte]` oder der Block „Veranstaltungen (Karte)“ zeigt die kommenden Veranstaltungen auf einer Karte, zum Beispiel auf der Startseite. `vergangene="ja"` zeigt auch, wo schon etwas war, `schlagwort="minis"` wählt aus. Liegt noch kein Ort auf der Karte, bleibt die Stelle leer.
   - `[leiterrunde_treffs]` oder der Block „Regelmäßige Treffs“ zeigt, was sich wiederholt und keine Anmeldung braucht, mit den nächsten Terminen (`termine="5"`, sonst drei). In der Übersicht aller Veranstaltungen stehen die Treffs von selbst.

### Seiten der Veranstaltungen (seit 3.1.0)

Jede Veranstaltung, die Nextcloud sendet, bekommt von selbst eine Seite:

- `/veranstaltung/2027/zeltlager/`: Termin, Ort, Beschreibung, Flyer und Anmeldung.
- `/veranstaltungen/`: alle kommenden und darunter alle vergangenen, nach Jahren. Ältere laden beim Scrollen nach, ohne JavaScript über einen Link. Eine eigene Seite mit dieser Adresse hat Vorrang.

Titel, Termin und Ort kommen immer aus Nextcloud. Im Menü des Plugins unter **Seiten der Veranstaltungen** lassen sich je Seite ein eigener Text und ein Beitragsbild ergänzen; beides bleibt beim nächsten Abgleich erhalten. Wird ein Termin in ein anderes Jahr verschoben, leitet die alte Adresse weiter. Ausgeblendete Veranstaltungen haben keine öffentliche Seite.

### Was auf der Website steht (seit 3.13.0, mit App 0.0.36)

In Nextcloud legt das Team je Veranstaltung unter **Einstellungen → Website und Flyer** fest, wo sie erscheint:

- **Überall:** in der Übersicht und in allen Listen ohne Schlagwort. Hat sie Schlagwörter, steht sie auch in deren Listen.
- **Nur mit Schlagwort:** nur in Listen wie `[leiterrunde_veranstaltungen schlagwort="minis"]`. Ihre Seite ist über den Link erreichbar, steht aber nicht in Suche und Sitemap und bittet Suchmaschinen, sie nicht aufzunehmen. Ein Schlagwort ist kein Passwort: Wer den Link hat, sieht die Seite.
- **Nicht zeigen:** keine Seite, keine Liste, keine neue Anmeldung. Wer schon angemeldet ist, bekommt weiter seine E-Mails und behält die Familienseite.

Seit 3.22.0 (mit App 0.0.56) nennt die Seite die Namen der **Leitung**. Im Team der Veranstaltung könnt ihr stattdessen „Leitung und ganzes Team“ oder „Keine Namen“ auswählen. Die Website bekommt nur die Namen und zeigt sie bis zum letzten Tag der Veranstaltung.

Seit 3.23.2 (mit App 0.0.57) zeigt sie auch Adresse und **Karte**, wenn der Ort in Nextcloud unter „Orte“ auf der Karte liegt. Die Bilder der Karte kommen von [OpenStreetMap](https://www.openstreetmap.org/copyright) und laden erst nach einem Klick, weil der Dienst dabei die IP-Adresse erfährt. Die Karte selbst zeichnet das mitgelieferte [Leaflet](https://leafletjs.com) 1.9.4 (BSD-2-Clause). Schickt ein Sicherheits-Plugin den Header `Referrer-Policy: no-referrer`, bleibt die Karte trotzdem nutzbar.

Unter **Einstellungen → Anmeldung** lässt sich die Anmeldung über die Website ganz ausschalten. Die Veranstaltung bleibt dann sichtbar, nur ohne Formular.

Wird eine Veranstaltung in Nextcloud gelöscht, verschwindet sie samt Seite und Flyer auch von der Website. Nextcloud meldet die Löschung sofort (ab der Version nach 0.0.13 der App „Leiterrunde Veranstaltungen“). Ohne diese Meldung gleicht WordPress ab, sobald jemand eine Seite oder Liste mit Veranstaltungen aufruft, höchstens einmal je Minute und im Hintergrund, sonst per Cron. Kommen die Meldungen von Nextcloud zuverlässig an (App ab 0.0.54), reicht ein Abgleich je Stunde. Diese Seiten werden nicht zwischengespeichert, und nach Änderungen leert das Plugin verbreitete Seiten-Caches (eigene Caches lassen sich über die Aktion `lranm_purge` anbinden). „Jetzt mit Nextcloud abgleichen“ in der Übersicht prüft alle sofort. Anmeldungen bleiben bis zum Ende der Löschfrist gespeichert. Ist Nextcloud nur nicht erreichbar, bleibt alles stehen.

Die Adressen brauchen „sprechende“ Permalinks (Einstellungen → Permalinks, nicht „Einfach“). Block-Themes können die beiden Vorlagen im Website-Editor anpassen, klassische Themes mit `single-lranm_event.php` und `archive-lranm_event.php`. Die Akzentfarbe lässt sich über `--lranm-accent` setzen, der Abstand über den Seiten mit `.lranm-page { --lranm-top: 8rem; }`.

### Kurzlinks (seit 3.17.0)

`/link/monatsaktion` führt immer zur laufenden oder nächsten Veranstaltung aus der Vorlage „Monatsaktion“, `/link/minis` zur nächsten mit dem Schlagwort „minis“. Diese Links gibt es von selbst. Ist nichts geplant, öffnet sich die Liste aller Veranstaltungen. Bei Vorlagen für Kinder und Jugendliche gilt auch der gemeinsame Name, zum Beispiel `/link/ferienfreizeit`. Veranstaltungen, die nur mit Schlagwort auf der Website stehen, erreicht nur der Link mit diesem Schlagwort.

Unter **Anmeldungen → Kurzlinks** lassen sich weitere anlegen, auch zu festen Adressen. Alle lassen sich umbenennen und löschen, auch die automatischen; gelöschte automatische kommen nicht von selbst wieder, lassen sich dort aber wiederherstellen. Dort stehen auch die Klicks je Tag, Monat und Veranstaltung.

Eigene Kurzdomain, zum Beispiel als Ersatz für YOURLS:

1. Unter **Einstellungen → Kurzlinks** die Kurzdomain eintragen, zum Beispiel `link.example.org`.
2. Weitere Links, die es dort schon gab, unter **Kurzlinks** anlegen.
3. Im Ordner der Kurzdomain die alte Software sichern und entfernen und dort nur die angezeigte `.htaccess` ablegen (Apache oder LiteSpeed). Bei nginx: `location ~ ^/([A-Za-z0-9_-]+)/?$ { return 302 https://www.example.org/link/$1; }`

### Umstieg von Version 1.x

Version 1.x sprach mit dem internen WordPress-Plugin. Version 2 spricht nur mit Nextcloud. Die Tabellen `*_lra_events` und `*_lra_registrations` bleiben unverändert in der Datenbank, werden aber nicht mehr angezeigt. Der alte Shortcode `[lr_anmeldung]` muss ersetzt werden. Beide Versionen können nicht gleichzeitig aktiv sein; Version 2 schaltet sich dann mit einem Hinweis ab.

## Einstellungen

| Feld | Bedeutung |
| --- | --- |
| Sync-Adresse, Shared Secret | Verbindung zu Nextcloud. Das Secret liegt verschlüsselt in der Datenbank und wird nie wieder angezeigt. |
| Lokale Entwicklung | Nur auf lokalen Websites zu sehen. Erlaubt `http://`, aber nur zu `localhost`, `*.local`, `*.test`, `*.internal` und privaten IPs. |
| Absender, Kontakt | Absender der Mails und Adresse für Rückfragen. |
| Störungsmeldungen an | Empfänger für Betriebsfehler. |
| Aufbewahrung | Tage nach Veranstaltungsende bis zur Löschung (Standard 30). |
| Kurzdomain | Eigene Domain für Kurzlinks. Leer: Sie laufen über die Website unter `/link/`. |
| Nur diese Adressen | Meldungen aus Nextcloud nur von diesen IP-Adressen annehmen. Leer: keine Einschränkung. |
| Vertrauenswürdige Proxys | Nur dann wird `X-Forwarded-For` für Rate-Limits ausgewertet. |

Die Akzentfarbe lässt sich per CSS ändern: `.lranm { --lranm-accent: #005a9c; }`

## Ablauf

Eine Frage pro Bildschirm, mit „Zurück“ und Fortschrittsbalken:

1. **Kind:** Vorname, Nachname, Geburtsdatum. Kennt Nextcloud die Familie, verschickt Nextcloud einen Code an die gespeicherte Adresse.
2. **Code:** nur bei einem Treffer. Wer keinen Zugriff auf das Postfach hat, kann ohne Verifizierung weitermachen. Dann entscheidet Nextcloud wie bei einer unbekannten Familie.
3. **Mitgliedschaft und Ticket:** nur wenn es Vorverkauf, einen Mitgliederpreis oder frei wählbare Tickets gibt. Mitglieder- und Geschwisterpreis stehen neben dem durchgestrichenen regulären Preis.
4. **Fragen der Veranstaltung:** höchstens vier pro Bildschirm.
5. **Kontakt, Adresse, Notfallkontakt:** Verifizierte Familien sehen nur Name und E-Mail; Nextcloud behält die übrigen gespeicherten Werte. Ihre gespeicherten Notfallkontakte erscheinen mit Name und den letzten beiden Ziffern der Nummer und lassen sich entfernen oder ergänzen (App ab 0.0.19). Die ganze Nummer verlässt Nextcloud nicht.
6. **Übersicht:** Preise, Ändern, Geschwisterkind hinzufügen (bis zu 8 Personen), abschicken.

Start, Pause, Preise und Fragen werden in Nextcloud im Reiter „Anmeldungen“ der Veranstaltung eingestellt. Eine offene Seite zeigt Start und Pause ohne Neuladen.

Das Formular funktioniert auch ohne JavaScript.

### Familienseite

`/meine-familie/` zeigt Eltern ihre Daten aus Nextcloud (App ab 0.0.22). Ablauf: E-Mail-Adresse eingeben, Code aus der E-Mail eingeben, ansehen und ändern. Nach 30 Minuten ohne Aufruf, spätestens nach einer Stunde, ist der Zugang zu Ende.

- **Änderbar:** Telefonnummern, Adresse, Notfallkontakte.
- **Nur sichtbar:** Name, E-Mail-Adresse, Kinder mit Geburtsdatum, Anmeldungen mit Stand und Beitrag. Von Notfallnummern sind nur die letzten beiden Ziffern zu sehen. Antworten aus dem Formular, zum Beispiel Allergien, stehen dort nicht.
- **Fotos ansehen und hochladen** (App ab 0.0.41): Hat das Team es für eine Veranstaltung erlaubt, stehen dort die Links für angemeldete Familien. Sie führen direkt zu Nextcloud, die Website speichert keine Fotos.
- **Stornieren:** selbst bis zum Ende des 14. Tages nach der Anmeldung, solange die Veranstaltung nicht begonnen hat. Danach geht eine Anfrage an das Team.

### Widerruf

`/vertrag-widerrufen/` ist ohne Code erreichbar, wie es § 356a BGB für Verträge mit Widerrufsrecht verlangt. Ob es für eure Veranstaltungen ein Widerrufsrecht gibt, klärt bitte rechtlich. Für Freizeitangebote mit festem Termin kann es eine Ausnahme geben (§ 312g Abs. 2 Nr. 9 BGB). In den Einstellungen lassen sich die Beschriftungen ändern; ein leeres Feld schaltet Link und Seite ab.

Der Link steht bei jeder Veranstaltung, auf der Familienseite und in den E-Mails zur Anmeldung. Am besten nehmt ihr ihn auch in das Menü im Fuß der Website auf. Die Seite storniert nichts und verrät nicht, ob es eine Anmeldung gibt. Das Team bekommt eine E-Mail an den „Kontakt für Familien“ und storniert in Nextcloud.

### Mitgliedschaft

- **Eigene Mitglieder** geben ihre Mitgliedsnummer an. Nextcloud vergleicht sie sofort mit der Mitgliederliste (Nummer und Name, Geburtsdatum falls hinterlegt).
- **Warteliste:** Nextcloud zählt die Plätze (Kapazität der Veranstaltung). Sind alle vergeben, weist das Formular vorher darauf hin, und die Anmeldung kommt auf die Warteliste, ohne Zahlungsdaten. Das Team lässt in Nextcloud nachrücken, dann kommt die normale Bestätigung. Den Stand der Plätze holt WordPress nach jeder Anmeldung und beim Abgleich; es entscheidet immer Nextcloud. Ältere Apps ohne Warteliste begrenzen die Plätze nicht.
- **Alter:** Mindest- und Höchstalter kommen aus Nextcloud, es zählt das Alter am ersten Tag. Wer zu jung oder zu alt ist, sieht einen Hinweis und kann sich trotzdem anmelden. Nextcloud berechnet den Hinweis für das Team selbst aus dem Geburtsdatum.
- **Mitglieder eines Partnervereins** wählen den Verein und geben die Nummer an. Die Anmeldung bleibt vorgemerkt, bis das Team sie in Nextcloud unter „Mitgliedschaften“ bestätigt. Wird sie abgelehnt, gilt der normale Preis.

Die Liste und die Partnervereine werden nur in Nextcloud gepflegt.

### Flyer

WordPress holt den freigegebenen Flyer (PDF, bis 20 MB) kurz nach dem Veröffentlichen und danach, sobald Nextcloud eine Änderung meldet, sonst stündlich (mit einer App vor 0.0.54 alle 15 Minuten). „Jetzt mit Nextcloud abgleichen“ in der Übersicht wartet nicht so lange. Ein abgelehnter oder gelöschter Flyer verschwindet auch in WordPress.

Kann der Server PDFs umwandeln (Imagick mit Ghostscript), zeigt die Seite fertige Bilder aller Seiten (höchstens 20). Sonst zeichnet das mitgelieferte PDF.js die Seiten im Browser. Ohne JavaScript bleibt ein Link zur PDF. Die Datei liegt öffentlich in `wp-content/uploads/lranm-flyer/`.

## Statusabfrage (Cron)

WP-Cron läuft alle 15 Minuten (`lranm_cron`):

1. lokale Daten löschen, deren Frist abgelaufen ist
2. unterbrochene Übermittlungen mit derselben Anmelde-ID wiederholen, bis zu 3 Tage lang
3. vorgemerkte Anmeldungen abfragen, bei Fehlern mit wachsender Pause bis 6 Stunden
4. fällige E-Mails senden
5. geänderte Flyer abholen

WP-Cron startet nur bei Seitenaufrufen. Auf der echten Website besser einen Server-Cron einrichten:

```
*/15 * * * * curl -fsS https://www.example.org/wp-cron.php?doing_wp_cron >/dev/null
```

und in `wp-config.php` `define( 'DISABLE_WP_CRON', true );` setzen.

Dazu holt WordPress alle Änderungen an Anmeldungen ab (`registration_changes`, ab App 0.0.18), auch nach der Bestätigung. Nextcloud gibt nach jeder Änderung einen signierten Hinweis, dann passiert das sofort. Ab App 0.0.54 wiederholt Nextcloud den Hinweis, bis WordPress den Empfang bestätigt, und meldet sich auch ohne Änderung einmal am Tag. Solange das klappt, fragt WordPress Änderungen und Flyer nur noch stündlich ab. Bleiben die Hinweise länger als 26 Stunden aus, fragt es wieder bei jedem Lauf. Mit älteren Apps sieht WordPress nur vorgemerkte Anmeldungen und die auf der Warteliste. Eine in Nextcloud gelöschte Anmeldung löst keine Mail aus; dafür „Anmeldung stornieren“ verwenden. Gelöschte bekommen auch später keine: Vor „Änderung“ und „Daten prüfen“ fragt WordPress nach, ob es die Anmeldung noch gibt.

## E-Mails

| Mail | Absender | Auslöser |
| --- | --- | --- |
| Bestätigungscode | Nextcloud | Treffer bei der Suche |
| Anmeldung eingegangen | WordPress | Status `pending`, ohne Zahlungshinweise |
| Anmeldung bestätigt | WordPress | Status `active`, sofort oder nach Statusabfrage. Mit eigenem Text aus Nextcloud (`confirmation_mail`) kommt dieser statt der normalen Mail |
| Familiendaten zusammenführen | WordPress | `email_match` mit `merge_token` |
| Anmeldung storniert | WordPress | Status `cancelled`, abschaltbar. Mit dem Grund, den das Team in Nextcloud angibt (App ab 0.0.30) |
| Anmeldung abgelehnt | WordPress | Status `cancelled` mit `declined` (App ab 0.0.30), mit Grund. Gleicher Schalter wie „storniert“ |
| Mitgliedschaft nicht bestätigt | WordPress | vom Team abgelehnt, solange die Anmeldung noch nicht bestätigt war (App ab 0.0.30). Nach 10 Minuten, mit Grund und neuem Beitrag. Verifiziert das Team vorher doch, geht keine Mail raus |
| Zahlung erhalten | WordPress | in Nextcloud als bezahlt markiert, abschaltbar |
| Änderung | WordPress | Ticket, Beitrag oder Zahlung (nach 10 Minuten), Zeitraum oder Ort (nach 30 Minuten), abschaltbar. Wird die Änderung vorher zurückgenommen, geht keine Mail raus |
| Daten prüfen | WordPress | 7 Tage vor dem Start (einstellbar), ab 9 Uhr, an bestätigte Familien. Eine Mail je Familie und Veranstaltung. Wer sich erst danach anmeldet, bekommt keine. Sie wird nie wiederholt, auch nicht nach einem Fehler beim Versand; der Grund steht dann in der Diagnose |
| Widerruf, Storno durch die Familie, Anfrage zur Abmeldung | WordPress | sofort, eine Mail an die Familie mit Datum und Uhrzeit, eine an das Team |
| Störung | WordPress | ab dem dritten Fehler in Folge, höchstens alle 6 Stunden. Sofort, wenn etwas endgültig nicht zugestellt wurde |

Die Bankverbindung kommt aus Nextcloud (`bank_account`), ausgewählt je Veranstaltung. Fehlt sie, nennen Seite und E-Mail nur Betrag und Verwendungszweck. Bis 3.20 stand ein Konto in den Einstellungen: Veranstaltungen, die es beim Update noch brauchen, behalten es, bis in Nextcloud eines ausgewählt ist.

Die erste Mail nach der Anmeldung (vorgemerkt, Warteliste oder bestätigt) enthält die Teilnahmebedingungen als PDF im Anhang, genau in der Fassung, der die Familie zugestimmt hat, und den Link zu den Datenschutzhinweisen. Stehen die Bedingungen nur als Link in Nextcloud, kommt der Link in die Mail. Das gilt auch mit eigenem Text aus Nextcloud. Vom Team eingetragene Anmeldungen bekommen beides nicht. Unter jeder Mail an Familien steht ein Vertraulichkeitshinweis; das Team kann ihn in Nextcloud unter „Einstellungen → Absender“ ändern (App ab 0.0.50).

Geschwister aus einer gemeinsamen Anmeldung bekommen bei gleichem Stand eine gemeinsame Mail. Kommt die Bestätigung erst nach der Anmeldung, wartet sie 10 Minuten und fasst alle Kinder mit derselben E-Mail-Adresse zusammen. Jede Mail wird genau einmal verschickt. Wird eine Anmeldung storniert und wieder aktiviert, gibt es eine neue Bestätigung. Schlägt der Versand fehl, folgen bis zu 7 weitere Versuche. Bricht PHP mitten im Versand ab, wird nach einer Stunde neu gesendet; nur in diesem seltenen Fall ist eine doppelte Mail möglich.

Texte anpassen:

```php
add_filter( 'lranm_mail_template', function ( $tpl, $type ) {
	if ( 'confirmed' === $type ) {
		$tpl['subject'] = 'Wir freuen uns auf {kind}!';
	}
	return $tpl;
}, 10, 2 );
```

Arten: `pending`, `waitlist`, `confirmed`, `cancelled`, `declined`, `rejected`, `paid`, `changed`, `check`, `merge`. Platzhalter: `{kind}`, `{veranstaltung}`, `{details}`, `{grund}`, `{beitrag}`, `{freigabe}`, `{zahlung}`, `{aenderungen}`, `{link}`, `{pruefen}`, `{familie}`, `{widerruf}`, `{kontakt}`, `{hinweis}`, `{absender}`.

Für zuverlässige Zustellung ein SMTP-Plugin verwenden.

## Speicherung

Eigene Tabellen statt Custom Post Type: Veranstaltungen werden nicht in WordPress bearbeitet, und Anmeldungen brauchen eindeutige Schlüssel und atomare Statuswechsel.

| Tabelle | Inhalt |
| --- | --- |
| `lranm_events` | Kopie der veröffentlichten Veranstaltungen, stabile `remote_id` |
| `lranm_registrations` | Anmelde-ID, Veranstaltung, Nextcloud-ID, Name, E-Mail, Status, Ticket, Preis, Zahlungsreferenz, Mail-Status, Teilnahmebedingungen bis zur ersten E-Mail, Gründe des Teams für Storno, Ablehnung oder abgelehnte Mitgliedschaft |
| `lranm_notices` | Widerrufe und Abmeldungen, verschlüsselt, nur bis die E-Mails verschickt sind |
| `lranm_limits` | Rate-Limits, nur Hashes |
| `lranm_links`, `lranm_link_clicks` | Kurzlinks und ihre Klicks als Summe je Tag und Veranstaltung |

## Datenschutz

- **Einverständnis** (App ab 0.0.48): Vor dem Abschicken fragt das Formular bei jeder Veranstaltung nach der Fotoerlaubnis je Kind, den Teilnahmebedingungen, falls Fragen zur Gesundheit beantwortet wurden nach der Einwilligung dafür, und zum Schluss nach der Zustimmung zum Datenschutz. Die Texte pflegt das Team in Nextcloud unter „Einstellungen → Einverständnis“. Steht dort der Text der Datenschutzerklärung (App ab 0.0.51), öffnet er sich im Formular als Fenster. Ist dort weder Text noch Link eingetragen, gilt die Datenschutzseite aus „Einstellungen → Datenschutz“ in WordPress. Fehlt auch die, fragt das Formular (App ab 0.0.49) trotzdem nach der Zustimmung, nur ohne Link.
- **Dauerhaft in WordPress:** nur die Felder oben. Löschung nach Veranstaltungsende plus Aufbewahrungsfrist. Veranstaltungen ohne Datum: ein Jahr nach der Anmeldung.
- **Vollständige Angaben:** liegen verschlüsselt in WordPress, bis Nextcloud geantwortet hat, normalerweise wenige Sekunden. Bei einem Ausfall höchstens 3 Tage. Der betriebliche Grund: Sonst ginge die Anmeldung verloren.
- **Während des Ausfüllens:** Die Angaben und Tokens liegen bis zu 2 Stunden verschlüsselt in einem Transient. Der Browser hat nur eine zufällige Kennung im HttpOnly-Cookie. Für die Datenschutzerklärung: Die Cookies `lranm_flow`, `lranm_merge` und `lranm_familie` sind technisch notwendig.
- **Familienseite:** Die Daten kommen bei jedem Aufruf aus Nextcloud und werden in WordPress nicht gespeichert. Der Link in den E-Mails enthält die Anmelde-ID und zeigt ohne Code nur eine verdeckte E-Mail-Adresse.
- **Auskunft und Löschung:** Die WordPress-Werkzeuge „Personenbezogene Daten exportieren/löschen“ erfassen die lokalen Daten. Die eigentlichen Daten müssen in Nextcloud gelöscht werden.
- **Zugriffsprotokoll:** Der Link zur Zusammenführung enthält einen Token und steht deshalb einmal im Zugriffsprotokoll des Webservers. Das Protokoll kurz aufbewahren oder den Parameter `lranm_merge` dort ausschließen.
- **Kurzlinks:** Gespeichert wird nur die Zahl der Klicks je Tag, keine IP-Adresse, kein Gerät und keine Herkunft.
- **Deinstallation:** Beim Löschen des Plugins werden Tabellen und Einstellungen entfernt.

## Zusätzlicher Bot-Schutz

Honeypot, Mindest-Ausfüllzeit, Herkunftsprüfung und Rate-Limits sind eingebaut. Turnstile oder reCAPTCHA lassen sich über den Filter `lranm_allow_request` ergänzen: `false` lehnt die Anfrage ab.

## Fehlersuche

| Problem | Lösung |
| --- | --- |
| Nextcloud meldet `cURL error 7` beim Veröffentlichen, „Verbindung testen“ klappt aber | Nextcloud erreicht die Website-Adresse nicht. „Verbindung testen“ prüft nur die andere Richtung. Läuft Nextcloud in Docker, ist `localhost` dort der Container selbst |
| Nextcloud meldet HTTP 401 beim Veröffentlichen | Secret auf beiden Seiten vergleichen, Uhrzeit prüfen (höchstens 5 Minuten Abweichung) |
| HTTP 422 beim Veröffentlichen | Die Antwort nennt das ungültige Feld |
| HTTP 404 beim Veröffentlichen | In WordPress die Permalinks auf „Beitragsname“ stellen |
| Veranstaltung „nicht sichtbar“ | Startdatum fehlt oder sie wurde ausgeblendet |
| Anmeldungen bleiben „vorgemerkt“ | Cron prüfen, „Verbindung testen“ klicken |
| „Zu viele Versuche“ bei allen Besuchern | Website steht hinter einem Proxy: „Vertrauenswürdige Proxys“ ausfüllen |
| Familie nennt eine Referenz `LR-…` | Unter „Anmeldungen“ in „Übersicht“ und „Diagnose“ suchen |
| Meldungen aus Nextcloud kommen nicht an | „Diagnose“ hier und „Einstellungen → Website-Diagnose“ in Nextcloud vergleichen. HTTP 403 heißt: Firewall, Sicherheits-Plugin oder „Nur diese Adressen“ |
| „address not allowed“ | Die Adresse dieser Website hat sich geändert: in der Website-Diagnose von Nextcloud die neue übernehmen. Anmeldungen warten so lange, höchstens 3 Tage |
| Status „fehlgeschlagen“ | Anmeldung kam nicht in Nextcloud an. Familie kontaktieren |

## Tests

```
wp eval-file wp-content/plugins/leiterrunde-anmeldung/tests/run.php
```

Läuft ohne Netzwerk und ohne Mailversand in eigenen Tabellen. Die manuelle Prüfliste gegen eine echte Nextcloud steht in `ABNAHME.md`, die Sicherheits-Checkliste in `SICHERHEIT.md`.

## Ältere Versionen der Nextcloud-App

Das Plugin braucht diese Fähigkeiten von `leiterrunde_veranstaltungen`:

- `family_lookup` liefert `challenge_token` und verschickt den Code
- `family_verify`
- `registration` liefert `status` (`active` oder `pending`)
- `registration_status`
- `presale` im Event-Push
- `membership_group` für die Mitglieds-Angabe (ab 0.0.11)
- Anmeldestart, Pause, Ticketarten und `member_check` (ab 0.0.13)
- `event_flyer` für den Flyer (ab 0.0.11)

Vorhanden sind sie ab `leiterrunde_veranstaltungen` 0.0.10. Mit einer älteren App gilt:

- Familien werden nie als verifiziert behandelt. Der Token, den die alte App ohne Code-Prüfung liefert, wird absichtlich verworfen.
- Jede Anmeldung bleibt in WordPress „vorgemerkt“, weil die App keinen Status meldet und nicht abgefragt werden kann.

Der Knopf „Verbindung testen“ in den Einstellungen erkennt diesen Fall.

## Lizenz

Siehe [LICENSE](LICENSE).
