# Änderungen

## 3.25.0

### Geändert

- **Ersparnis statt nur ein anderer Preis:** Beim Mitglieder- und beim Geschwisterpreis steht der reguläre Preis jetzt durchgestrichen vor dem neuen. In der Preisliste steht dazu, wie viel günstiger es ist, zum Beispiel „20 € günstiger“. Frei wählbare Tickets, etwa für Tagesgäste, zeigen weiter nur ihren Preis.

## 3.24.0

### Neu

- **Regelmäßige Treffs:** Was immer wieder stattfindet und keine Anmeldung braucht, zum Beispiel eine wöchentliche Gruppe, steht jetzt mit Rhythmus, Uhrzeit, Ort und den nächsten Terminen auf der Website. Ihr pflegt die Treffs in Nextcloud, auch Pausen wie Ferien. Dafür braucht ihr die App ab 0.0.60.
- Die Treffs erscheinen von selbst in der Übersicht aller Veranstaltungen. Mit dem Block „Regelmäßige Treffs“ oder `[leiterrunde_treffs]` zeigt ihr sie auch auf anderen Seiten, `termine="5"` sagt, wie viele der nächsten Termine dastehen.

## 3.23.2

### Neu

- **Karte auf der Veranstaltungsseite:** Liegt der Ort in Nextcloud auf der Karte, zeigt die Seite Adresse und Karte. Dafür braucht ihr die App ab 0.0.57. Je Ort könnt ihr das dort ausschalten, eure Notizen zum Ort sendet Nextcloud nie.
- **Karte für die Startseite:** Der Block „Veranstaltungen (Karte)“ oder `[leiterrunde_karte]` zeigt alle kommenden Veranstaltungen auf einer Karte, mit `vergangene="ja"` auch, wo schon etwas war.
- Die Karte kommt von OpenStreetMap, ist kostenlos und lädt erst nach einem Klick, weil der Dienst dabei die IP-Adresse erfährt. Bitte nehmt das in eure Datenschutzerklärung auf.

### Geändert

- **Veranstaltungsseite neu geordnet:** Oben stehen nur noch Wann und Wo, dann kommt der Flyer als Hauptsache. Anmeldung, Alter, Anmeldeschluss, Preise, Namen und die kleine Karte stehen daneben, auf dem Handy darunter. Die Preise sind jetzt eine gewöhnliche Angabe statt eines hervorgehobenen Kastens.
- Flyer mit mehreren Seiten lassen sich auf dem Handy zur Seite wischen.
- „Schon angemeldet?“ mit den Links zu euren Daten und zum Widerruf steht jetzt direkt bei der Anmeldung statt ganz unten.

### Behoben

- Kann der Server die PDF nicht umwandeln, zeichnet der Browser den Flyer. Themes mit strenger Content-Security-Policy haben diese Bilder blockiert, zu sehen war nur der Link zur PDF.

## 3.22.0

### Neu

- **Leitung auf der Veranstaltungsseite:** Die Seite nennt die Namen der Leitung. Die anderen aus dem Team erscheinen nur, wenn ihr das in Nextcloud bei der Veranstaltung auswählt, und ihr könnt die Namen dort auch ganz ausschalten. Nextcloud sendet nur die Namen, keine Rollen, Nummern oder Adressen. Nach der Veranstaltung sind sie weg. Dafür braucht ihr die App ab 0.0.56.

## 3.21.0

### Geändert

- **Viel seltener nachfragen:** Nextcloud meldet Änderungen jetzt an die Website und wiederholt jede Meldung, bis die Website den Empfang bestätigt (App ab 0.0.55). Solange das klappt, fragt die Website nur noch stündlich zur Sicherheit nach, statt alle 15 Minuten und bei Seitenaufrufen. Kommen keine Meldungen an, etwa wegen einer Firewall oder einer älteren App, fragt sie so oft wie bisher.
- **Einstellungen aufgeräumt:** Was Familien bekommen, steht zusammen, seltene Angaben stehen unten unter „Nur bei Bedarf“. Ein Tippfehler in einer E-Mail-Adresse wird gemeldet und löscht den alten Wert nicht mehr.
- **Bankverbindung nur noch aus Nextcloud:** Das Konto wählt ihr dort je Veranstaltung aus, die Felder in den Einstellungen der Website sind weg. Laufende Veranstaltungen ohne ausgewähltes Konto behalten das bisherige, bis ihr eines auswählt. Die Einstellungen nennen sie.
- In Nextcloud gelöschte Anmeldungen sind auf der Website sofort als gelöscht markiert.

### Neu

- **Seite „Diagnose“:** Unter „Anmeldungen → Diagnose“ steht, ob die Meldungen aus Nextcloud ankommen, was in beide Richtungen noch wartet, die letzten Meldungen und aufgezeichnete Fehler, ohne Namen und E-Mail-Adressen. „Fälliges jetzt abarbeiten“ wartet nicht auf den nächsten Lauf.
- **Auf Wunsch nur von festen Adressen:** In den Einstellungen unter „Nur bei Bedarf“ könnt ihr festlegen, von welchen IP-Adressen Nextcloud sich melden darf, zusätzlich zur Signatur. Am Anfang ist das aus. Familien sind davon nicht betroffen.

## 3.20.1

### Behoben

- **„Stimmen eure Daten noch?“ kommt höchstens einmal:** Meldete der Mailversand der Website einen Fehler, schickte das Plugin die E-Mail bis zu achtmal, auch wenn sie schon angekommen war. Jetzt gibt es je Familie und Veranstaltung nur einen Versuch, auch bei getrennt angemeldeten Geschwistern. Wer sie vor dem Update vielleicht schon bekommen hat, bekommt keine weitere.
- **Keine E-Mail zu gelöschten Anmeldungen:** Vor dieser E-Mail und vor „Änderung“ fragt die Website in Nextcloud nach, ob es die Anmeldung noch gibt, vor der ersten auch, ob sie noch bestätigt ist. Gelöschte stehen in der Übersicht als „in Nextcloud gelöscht“, werden nicht mehr abgefragt und lösen keine Störungsmeldung mehr aus.

### Geändert

- Klappt der Versand einer E-Mail nicht, nennen Diagnose und Störungsmeldung den Grund, den der Mailversand angibt, ohne E-Mail-Adressen.

## 3.20.0

### Neu

- **Datenschutzerklärung aus Nextcloud:** Der Shortcode `[leiterrunde_datenschutz]` oder der Block „Datenschutzerklärung“ zeigt den Text, den ihr in Nextcloud unter „Einstellungen → Einverständnis“ pflegt. Im Anmeldeformular öffnet er sich als Fenster, die Eingaben bleiben stehen. Dafür braucht ihr die App ab 0.0.51.
- In der ersten E-Mail nach der Anmeldung steht weiter der Link, jetzt zu dieser Seite.
- Internet- und E-Mail-Adressen in beiden Texten lassen sich anklicken.

## 3.19.0

### Neu

- **Teilnahmebedingungen und Datenschutz in der E-Mail:** Die erste E-Mail nach der Anmeldung bringt die Teilnahmebedingungen als PDF mit, in der Fassung, der die Familie zugestimmt hat, dazu den Link zu den Datenschutzhinweisen. Das gilt auch für die Warteliste und für eigene Bestätigungstexte, ihr müsst nichts einstellen.
- **Vertraulichkeitshinweis:** Unter allen E-Mails an Familien steht, für wen sie bestimmt sind und was bei einem Irrläufer zu tun ist. Mit App 0.0.50 ändert ihr den Text in Nextcloud unter „Einstellungen → Absender“.

## 3.18.1

### Geändert

- **Teilnahmebedingungen im Formular als Fenster:** Ein Klick auf „Teilnahmebedingungen“ öffnet den Text aus Nextcloud über dem Formular, die Eingaben bleiben stehen. Ohne JavaScript lässt er sich weiter darunter aufklappen.
- **Datenschutz als letztes Pflicht-Häkchen:** Mit App 0.0.49 fragt das Formular bei jeder Anmeldung nach der Zustimmung, auch wenn noch keine Datenschutzseite eingetragen ist.
- Die Antworten zu den Fotos kommen aus Nextcloud. Ab App 0.0.49 sind das „Ja, auch öffentlich“ und „Nur intern“.

## 3.18.0

### Neu

- **Einverständnis bei jeder Anmeldung:** Vor dem Abschicken fragt das Formular nach der Fotoerlaubnis für jedes Kind, den Datenschutzhinweisen und den Teilnahmebedingungen. Haben Eltern eine Frage zur Gesundheit beantwortet, kommt die Einwilligung dafür dazu. Nichts ist vorausgewählt.
- Die Texte pflegt ihr in Nextcloud unter „Einstellungen → Einverständnis“. Dafür braucht ihr die App ab 0.0.48. Mit einer älteren App bleibt das Formular, wie es war.
- **Teilnahmebedingungen auf der Website:** Der Shortcode `[leiterrunde_teilnahmebedingungen]` oder der Block „Teilnahmebedingungen“ zeigt den Text aus Nextcloud. Ändert ihr ihn dort, ändert er sich hier und im Formular von selbst.
- Fehlt dort ein Link zu den Datenschutzhinweisen, nimmt das Formular die Datenschutzseite aus WordPress.

## 3.17.1

### Neu

- **Automatische Kurzlinks löschen und umbenennen:** Ein gelöschter bleibt gelöscht, auch wenn die nächste passende Veranstaltung kommt, und lässt sich wiederherstellen. Beim Umbenennen ziehen die Klicks mit um.

### Entfernt

- **Übernahme aus YOURLS:** Schon übernommene Links und Klicks bleiben.

## 3.17.0

### Neu

- **Kurzlinks, die sich selbst aktualisieren:** Jede Vorlage und jedes Schlagwort aus Nextcloud hat einen festen Link wie `/link/monatsaktion`. Er führt immer zur laufenden oder nächsten Veranstaltung. Ist nichts geplant, öffnet er die Liste aller Veranstaltungen.
- **Eigene Kurzlinks:** Unter „Anmeldungen → Kurzlinks“ legt ihr weitere an, auch zu festen Adressen.
- **Statistik:** Klicks je Tag, Monat und Veranstaltung, ohne IP-Adressen und Cookies.
- **Eigene Kurzdomain ohne YOURLS:** Dafür reicht eine einzige Datei, das Plugin zeigt den Inhalt an. Links und Klickzahlen aus YOURLS lassen sich übernehmen.

## 3.16.0

### Neu

- **Vorverkauf in der Liste:** Während des Vorverkaufs zeigt die Veranstaltungsliste „Vorverkauf für Mitglieder bis …“ statt „Anmeldung offen“. Danach wechselt der Text von selbst.

### Geändert

- **Laufende Veranstaltungen fallen mehr auf:** „Läuft gerade“ hat jetzt einen grünen, pulsierenden Punkt.

## 3.15.0

### Neu

- **Veranstaltungen ohne Anmeldung:** Schaltet das Team die Anmeldung in Nextcloud aus, steht die Veranstaltung weiter auf der Website, aber ohne Formular und ohne Hinweis zur Anmeldung in der Liste.
- **Nicht auf der Website zeigen:** Nextcloud kann eine Veranstaltung jetzt ausblenden. Sie verschwindet aus Listen und Suche, und ihre Seite ist nicht mehr erreichbar. Wer schon angemeldet ist, bekommt weiter seine E-Mails.
- **Schlagwörter:** `[leiterrunde_veranstaltungen schlagwort="minis"]` zeigt nur Veranstaltungen mit diesem Schlagwort, im Block gibt es dafür ein eigenes Feld. Auf Wunsch steht eine Veranstaltung nur in solchen Listen.
- **Fotos ansehen und hochladen:** Schaltet das Team die Links in Nextcloud ein, finden angemeldete Familien sie auf ihrer Familienseite, auch noch nach der Veranstaltung. Zu sehen sind nur die Fotos, die das Team ausgewählt hat.

### Nach dem Update

- Dazu gehört die App „Leiterrunde Veranstaltungen“ ab 0.0.41. Bitte zuerst dieses Plugin aktualisieren, dann die App.

## 3.12.2

### Geändert

- **Pulsierender Punkt deutlicher:** Der Punkt vor „Anmeldung offen“ blendet beim Pulsieren jetzt ganz aus statt nur zur Hälfte.

## 3.12.1

### Geändert

- **Offene Anmeldungen fallen mehr auf:** In der Veranstaltungsliste pulsiert der Punkt vor „Anmeldung offen“ jetzt langsam. Wer auf dem Gerät weniger Bewegung eingestellt hat, sieht ihn unbewegt.

## 3.12.0

### Neu

- **E-Mail zur abgelehnten Anmeldung:** Lehnt das Team eine noch nicht bestätigte Anmeldung ab, bekommt die Familie eine eigene E-Mail mit dem Grund. Auf der Familienseite steht dann „Abgelehnt“.
- **Grund bei einer Stornierung:** Gibt das Team in Nextcloud einen Grund an, steht er in der E-Mail zur Stornierung.
- **E-Mail zur abgelehnten Mitgliedschaft:** Lehnt das Team eine Mitgliedschaft ab, bekommt die Familie eine eigene E-Mail mit dem Grund und dem neuen Teilnahmebeitrag. Sie geht nach etwa 10 Minuten raus, Geschwister aus einer Buchung stehen in einer gemeinsamen E-Mail. Verifiziert das Team die Mitgliedschaft vorher doch noch, geht keine E-Mail raus.

### Nach dem Update

- Das alles braucht in Nextcloud die App „Veranstaltungen“ ab 0.0.30. Mit einer älteren App bleibt alles wie bisher.

## 3.11.0

### Neu

- **E-Mails auch für von Hand eingetragene Kinder:** Meldet das Team ein Kind in Nextcloud an, bekommt die Familie dieselben E-Mails wie nach einer Anmeldung auf der Website. Geschwister stehen in einer gemeinsamen E-Mail.
- **Eigene Anmeldebestätigung:** Hat das Team in Nextcloud für eine Veranstaltung einen eigenen Text hinterlegt, bekommen die Familien ihn statt der normalen Bestätigung. Fehlen darin die Zahlungsangaben, der Link zur Familienseite oder der Widerruf, ergänzt das Plugin sie.
- **Bankkonto je Veranstaltung:** Ist in Nextcloud ein Konto aus den Finanzen gewählt, stehen dessen Daten in den E-Mails und auf der Abschlussseite. Sonst gilt weiter das Konto aus den Einstellungen.

### Geändert

- **Familienseite übersichtlicher:** Offene Beiträge und die Kinder mit ihren Anmeldungen stehen jetzt oben, Kontakt, Adresse und Notfallkontakte darunter.
- **Ein Formular für Kontakt und Adresse:** Telefonnummern und Adresse ändern Familien jetzt zusammen.
- „Zugang beenden“ steht jetzt als Link oben auf der Seite.
- **Geschwisterpreis auch bei späterer Anmeldung:** Nextcloud erkennt Geschwister an E-Mail-Adresse, Nachname und Adresse. Der günstigere Preis steht auf der Abschlussseite und in der E-Mail.
- **Eine Bestätigung für Geschwister:** Bestätigt das Team erst nach der Anmeldung, wartet die E-Mail etwa 10 Minuten. Geschwister mit derselben E-Mail-Adresse stehen dann in einer gemeinsamen Bestätigung.

### Nach dem Update

- Aktualisiert in Nextcloud zuerst die Apps „Veranstaltungen“ auf 0.0.28 und „Finanzen“ auf 0.0.11. Öffnet danach jede veröffentlichte Veranstaltung in Nextcloud einmal und speichert sie.

## 3.9.0

- Neue Familienseite unter `/meine-familie/`: Eltern sehen ihre Kontaktdaten, Notfallkontakte, Kinder und Anmeldungen und ändern Telefonnummern, Adresse und Notfallkontakte. Ein Konto brauchen sie nicht, Nextcloud schickt einen Code an die gespeicherte E-Mail-Adresse. Alle Daten bleiben in Nextcloud. Name, Geburtsdatum und E-Mail-Adresse ändert nur das Team.
- Stornieren: Bis 14 Tage nach der Anmeldung stornieren Familien dort selbst. Danach geht eine Anfrage an das Team.
- Neue Seite „Vertrag widerrufen“ unter `/vertrag-widerrufen/`, ohne Code erreichbar. Die Familie bekommt eine Empfangsbestätigung, das Team eine E-Mail. Storniert wird dabei nichts automatisch. Die Beschriftung ist einstellbar.
- Neue E-Mail 7 Tage vor der Veranstaltung: Familien prüfen, ob ihre Daten noch stimmen. Die Zahl der Tage ist einstellbar.
- Familienseite und E-Mail zum Prüfen brauchen die App „Leiterrunde Veranstaltungen“ ab 0.0.22. Der Widerruf geht auch ohne.

## 3.8.0

- Mehrere Kinder zusammen anmelden: Ist eines davon schon angemeldet, werden die neuen trotzdem angemeldet. Die vorhandene Anmeldung bleibt, wie sie ist, und die Abschlussseite zeigt, wer neu dabei ist.

## 3.7.1

- Der Link „Alle Veranstaltungen“ führte nach einem Update auf manchen Websites zur Startseite, bis jemand die Permalinks neu gespeichert hat. Das Plugin richtet seine Adressen jetzt selbst wieder ein.
- Der Link steht schlicht unter der Liste und nur noch, wenn es dort mehr zu sehen gibt. Die Liste nutzt immer die ganze Breite, auch wenn das Theme Inhalte nebeneinander anordnet oder Listen einrückt.

## 3.7.0

- Liste der Veranstaltungen neu gestaltet: flache Flächen, links das Datum, rechts der Stand der Anmeldung. Auf dem Handy rückt alles eng zusammen. Abstände, Farben und Unterstreichungen des Themes verändern die Liste nicht mehr.

## 3.6.0

- Notfallkontakte: Personen lassen sich per Knopf hinzufügen und entfernen. Bekannte Familien sehen nach dem Code ihre gespeicherten Kontakte mit Name und den letzten beiden Ziffern der Nummer. Dafür braucht es die App „Leiterrunde Veranstaltungen“ ab 0.0.19.
- Zu viele Versuche: Antwortet Nextcloud nicht, zählt das nicht mehr als Versuch. Je Anschluss sind mehr Versuche erlaubt, weil sich im Mobilfunk viele Familien eine Adresse teilen. Dafür gibt es eine eigene Grenze je Kind, damit niemand mit Code-Mails überhäuft wird.
- Die Übersicht im Plugin warnt, wenn die Website hinter einem Proxy läuft, der nicht eingetragen ist.

## 3.5.0

- Bestätigung: Ob Anmeldungen automatisch oder vom Team bestätigt werden, stellt ihr pro Veranstaltung in Nextcloud ein. Formular und E-Mails erklären es den Familien.
- Neue E-Mails: Storno auch nach der Bestätigung, Zahlung erhalten, Änderung von Zeitraum, Ort, Ticket oder Beitrag. Jede Art lässt sich in den Einstellungen abschalten.
- Änderungen in Nextcloud kommen sofort an statt erst mit der nächsten Statusabfrage.
- Für alles davon braucht es die App „Leiterrunde Veranstaltungen“ ab 0.0.18. Mit älteren Versionen läuft das Plugin wie bisher.

## 3.4.0

- Notfallkontakt: Die sorgeberechtigte Person ist schon eingetragen und muss ihre Daten nicht noch einmal eingeben. Weitere Personen lassen sich hinzufügen. Dafür braucht es die passende Version der App „Leiterrunde Veranstaltungen“, sonst bleibt es bei einem Kontakt.
- Übersicht: Kontakt, Adresse und Notfallkontakt lassen sich einzeln ändern, danach geht es direkt zurück zur Übersicht.

## 3.3.0

- Alter: Hat eine Veranstaltung in Nextcloud ein Mindest- oder Höchstalter, steht es auf der Seite der Veranstaltung. Passt das Alter am ersten Tag nicht, zeigt das Formular einen Hinweis. Anmelden bleibt möglich. Braucht die passende Version der App „Leiterrunde Veranstaltungen“.

## 3.2.0

- Warteliste: Sind alle Plätze vergeben, zeigt das Formular das vor der Anmeldung an, und die Anmeldung kommt auf die Warteliste. Bis ein Platz frei wird, ist nichts zu bezahlen. Die Plätze zählt Nextcloud, dafür braucht es eine Version der App „Leiterrunde Veranstaltungen“ mit Warteliste.
- Eigene E-Mail für die Warteliste. Beim Nachrücken kommt die normale Bestätigung mit den Zahlungsdaten.

## 3.1.6

- In Nextcloud gelöschte Veranstaltungen verschwinden viel schneller. Nextcloud kann die Löschung sofort melden (braucht die nächste Version der App „Leiterrunde Veranstaltungen“). Ohne diese Meldung gleicht die Website bei Besuchen höchstens einmal je Minute im Hintergrund ab, auch vergangene Veranstaltungen.
- Seiten und Listen der Veranstaltungen werden nicht mehr zwischengespeichert. Nach Änderungen leert das Plugin verbreitete Seiten-Caches.

## 3.1.5

- Mehr Abstand über den Seiten der Veranstaltungen und der Übersicht.

## 3.1.4

- Der Server erzeugt jetzt Bilder aller Flyerseiten, wenn er PDFs umwandeln kann. Vorher zeichnete der Browser die weiteren Seiten, was nicht auf jeder Website klappte. Vorhandene Flyer werden von selbst ergänzt.
- Seiten der Veranstaltungen und die Übersicht sind zentriert und haben auf breiten Bildschirmen Rand an beiden Seiten.
- Die Übersicht im Plugin zeigt, wie viele Flyerseiten es gibt.

## 3.1.3

- In Nextcloud gelöschte Veranstaltungen verschwinden mit Seite und Flyer von selbst auch von der Website, spätestens nach etwa 15 Minuten. Vergangene Veranstaltungen folgen nach und nach.
- „Jetzt mit Nextcloud abgleichen“ in der Übersicht ersetzt „Flyer jetzt abholen“ und prüft Flyer und Löschungen sofort.

## 3.1.2

- Formular, Listen und Seiten der Veranstaltungen passen sich an dunkle Websites an.
- Der Flyer zeigt alle Seiten, nicht nur die erste. Weitere Seiten laden erst beim Scrollen.

## 3.1.1

- Der Abgleich mit Nextcloud und das Formular funktionieren auch auf Websites, die die REST-API nur für angemeldete Personen freigeben (Fehler „401 rest_not_logged_in“). Die Sperre gilt weiter für alle anderen Adressen, und Nextcloud weist sich weiter mit der Signatur aus.

## 3.1.0

- Jede Veranstaltung aus Nextcloud bekommt von selbst eine Seite: `/veranstaltung/{Jahr}/{Name}/`.
- Neue Übersicht unter `/veranstaltungen/` mit kommenden und vergangenen Veranstaltungen. Ältere laden beim Scrollen nach.
- Neuer Shortcode `[leiterrunde_veranstaltungen]` für kommende Veranstaltungen, auch als Block.
- Eigener Text und Beitragsbild je Veranstaltung.
- Der Neustart-Knopf im Formular bleibt sicher auf der eigenen Seite.

Benötigt WordPress 6.7, PHP 8.1 und in Nextcloud `leiterrunde_veranstaltungen` ab 0.0.13.
