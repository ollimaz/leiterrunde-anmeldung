# Sicherheits-Checkliste

„Test“ nennt die Prüfung in `tests/run.php`. „Browser“ heißt: im Browser gegen eine simulierte Nextcloud geprüft. „Code“ heißt: umgesetzt, aber ohne eigene automatische Prüfung.

## Abschnitt 3: Signatur

| Anforderung | Umsetzung | Nachweis |
| --- | --- | --- |
| Exakt den gesendeten Text signieren | `Client::call` | Test 02b |
| Exakt den empfangenen Text prüfen | `Rest::signed` | Test 02 |
| Zeitstempel fehlt, ist keine Zahl oder weicht über 300 s ab | `lr_verify_body` | Test 01 |
| Vergleich mit `hash_equals` | `lr_verify_body` | Code |
| Neutrale Fehlermeldung | immer 401 `unauthorized` | Test 02 |
| 15 s Timeout, Wiederholung mit Pause | `Client::call` | Test 02b, 04b, 06d |
| TLS-Prüfung bleibt an, keine Weiterleitungen | `Client::call` | Test 02b |

Abweichung mit Absicht: Suche und Code-Prüfung werden nur wiederholt, wenn keine Verbindung zustande kam. Nach einem Timeout könnte Nextcloud sonst eine zweite Code-Mail senden.

## Abschnitt 10: Öffentliche Endpunkte

| Anforderung | Umsetzung | Nachweis |
| --- | --- | --- |
| Suche: 5 je IP in 10 Minuten, 20 am Tag | `Controller::lookup` | Test 09 |
| Code: 10 je IP in 10 Minuten, 5 je Challenge | `Controller::verify` | Test 09b (Challenge), IP-Grenze: Code |
| Anmeldung: 10 je IP und Stunde | `Controller::register` | Code |
| Schutz vor doppeltem Absenden | eindeutige Anmelde-ID, 24-Stunden-Sperre für gleiche Angaben | Test 06d, 06f |
| Honeypot und Mindest-Ausfüllzeit | `Controller` | Test 09d |
| `REMOTE_ADDR`, `X-Forwarded-For` nur mit Einstellung | `ClientIp` | Test 09, 09c |
| Nextcloud auf Wunsch nur von festen Adressen, geprüft erst nach der Signatur | `Rest::signed`, `Notices::source` | Test 23f |
| Nur Hashes gespeichert | `RateLimiter` | Test 09 |
| Neutrale Fehler | `Controller` | Test 04b, 06e |
| Größen, Typen und Längen | `Input`, `Event` | Test 03b, 06c |

Rate-Limits liegen in einer eigenen Tabelle statt in Transients. Transients zählen nicht atomar, parallele Anfragen könnten das Limit umgehen.

Die E-Mail-Länge ist auf 191 statt 320 Zeichen begrenzt, Vor- und Nachname auf je 127 (zusammen höchstens 255).

Statt WordPress-Nonces schützen eine Herkunftsprüfung und SameSite-Cookies vor fremden Formularen, weil Nonces auf gecachten Seiten ablaufen.

## Abschnitt 11: Datenschutz

| Anforderung | Umsetzung | Nachweis |
| --- | --- | --- |
| Nur nötige Daten in WordPress | Tabelle `lranm_registrations` | Code |
| Vollständige Angaben nur bis zur Antwort, verschlüsselt | `Registrar::reserve`, `send` | Test 06d |
| Tokens nicht im Browser | `Flow` | Test 04, 05, 11, Browser |
| Tokens verschlüsselt und kurzlebig | `Flow`, `Crypto` | Test 05c |
| Logs ohne Tokens und Personendaten | `Redactor`, `Diagnostics` | Test 10, 10b |
| Löschung nach der Frist | `Db::purge` | Test 08d |
| Einwilligung nicht vorausgewählt | `Form::details`, `Form::consents` | Test 06, 29 |
| Kein Tracking | keine externen Aufrufe im Formular | Code |

## Bekannte Restrisiken

- Der Token im Zusammenführungs-Link steht einmal im Zugriffsprotokoll des Webservers (siehe README).
- Wer Name und Geburtsdatum eines Kindes kennt, erfährt durch die Suche, dass die Familie bekannt ist, und sieht die maskierte Adresse. Das ist so im Protokoll vorgesehen und durch die Rate-Limits begrenzt.
- Die Verschlüsselung in der Datenbank schützt vor einem Datenbank-Leck, nicht vor Zugriff auf `wp-config.php`.

## Flyer und Mitgliedschaft (seit 2.1.0)

| Anforderung | Umsetzung | Nachweis |
| --- | --- | --- |
| Nur PDF bis 20 MB mit passender Prüfsumme | `Flyer::refresh` | Test 13 |
| Dateiname aus geprüfter Prüfsumme, kein Pfad von außen | `Flyer::name` | Test 13 |
| Zurückgezogene und ausgeblendete Flyer werden gelöscht | `Flyer::remove` | Test 13 |
| Partnerverein nur aus der Liste von Nextcloud, gibt allein keinen Zugang | `Input::person` | Test 06a |

## Mitgliedsnummer, Tickets und Geschwister (seit 3.0.0)

| Anforderung | Umsetzung | Nachweis |
| --- | --- | --- |
| Eigene Nummer gilt nur, wenn Nextcloud Nummer, Name und Geburtsdatum bestätigt; beim Anmelden prüft Nextcloud erneut | `Controller::person` | Test 06g |
| Durchprobieren gebremst: 10 Versuche je 10 Minuten und IP, 10 je Nummer und Tag | `Controller::person` | Test 06g |
| Preis und Ticketart kommen vom Server, nie aus dem Browser | `Ticket::pick`, Antwort von Nextcloud | Test 06h |
| Kein Bildschirm überspringbar, Angaben liegen nur verschlüsselt auf dem Server | `Controller::at`, `Flow` | Test 06l |
| Pause und Start gelten auch für laufende Vorgänge | `Controller::register` | Test 06k |

## Seiten und Listen (seit 3.1.0)

- `GET public/past` liefert nur Titel, Datum, Ort und Adresse vergangener, sichtbarer Veranstaltungen. Keine Anmeldedaten, keine Nextcloud-ID.
- Alle Werte aus Nextcloud werden bei der Ausgabe maskiert; Entwürfe und ausgeblendete Veranstaltungen erscheinen weder in Listen noch als Seite.
- Seiten entstehen nur durch signierte Aufrufe aus Nextcloud, nicht im Browser. Sie lassen sich in WordPress nicht anlegen oder löschen.

## REST-Sperren der Website (seit 3.1.1)

- Sperrt die Website die REST-API für nicht angemeldete Personen (401), nimmt das Plugin nur `leiterrunde-anmeldung/v1/` davon aus. Alle anderen Adressen bleiben gesperrt.
- Die Signaturprüfung von `/event` und die Prüfung der Formularaufrufe laufen danach unverändert.
- Antworten mit 403 (Firewall, IP-Sperre, ungültiger Nonce) hebt das Plugin nie auf.

## Familienseite und Widerruf (seit 3.9.0)

| Anforderung | Umsetzung | Nachweis |
| --- | --- | --- |
| Daten nur mit Code aus dem gespeicherten Postfach. Nextcloud signiert den Zugang mit einem Schlüssel, den die Website nicht kennt | `Family`, App: `FamilyProfileService` | Tests der App |
| Bekannte und unbekannte Adressen: gleiche Antwort, gleiche Dauer | `Family::send_code`, `pad` | Dauer: Code |
| 4 Codes je Adresse und Stunde, 5 Versuche je Code | `Family` | Test 25b |
| Namen und E-Mail-Adresse lassen sich auch mit veränderten Formularen nicht ändern | `Family::save`, App | Test 25c |
| Änderungen nur mit CSRF-Token und von der eigenen Seite, nie gegen einen veralteten Stand | `Family::post` | Test 25, 25c |
| Kennung wechselt nach dem Code, Cookie HttpOnly und SameSite Strict | `Flow` | Browser |
| Keine Skripte, keine fremden Inhalte, kein Einbetten, kein Cache | `Sheet::serve` | Browser |
| Link in E-Mails öffnet nichts und löst nichts aus | `Family::link` | Test 27 |
| Widerruf storniert nichts selbst und verrät keine Anmeldung | `Withdrawal` | Test 26 |
| Widerruf geht bei gestörtem Mailversand nicht verloren | `Withdrawal::record` | Test 26 |
| Empfangsbestätigung taugt nicht für Spam: keine Links in Namen, 5 je Adresse und Tag | `Withdrawal::post` | Test 26 |

Restrisiko: Wer das Postfach der Familie lesen kann, kommt auch an die Daten.
