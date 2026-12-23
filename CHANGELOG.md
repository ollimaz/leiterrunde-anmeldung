# Änderungen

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
