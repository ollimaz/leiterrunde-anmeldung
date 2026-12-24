# Entwicklung

Jeder Push startet die GitHub Action **Prüfen und bauen**:

1. Tests mit einem echten WordPress auf PHP 8.1 und der ältesten unterstützten WordPress-Version sowie auf PHP 8.4 und der neuesten. Ohne Verbindung zu einer Nextcloud und ohne E-Mail-Versand.
2. Wenn alle Tests bestehen, das fertige Plugin als ZIP. Es liegt beim jeweiligen Lauf unter **Actions**, unten bei „Artifacts“, 30 Tage lang.

Das ZIP lässt sich in WordPress unter **Plugins → Plugin hochladen** direkt installieren.

## Neue Version veröffentlichen

1. Nummer in `leiterrunde-anmeldung.php` an beiden Stellen erhöhen: im Kopf und in `LRANM_VERSION`.
2. In `CHANGELOG.md` oben einen Abschnitt `## 1.2.3` mit den Änderungen ergänzen. Er wird zum Text des Releases.
3. Auf `main` pushen.

Danach laufen die Tests und ein Scan mit [Rafter](https://rafter.so). Jeder Fehler und jede Warnung verhindert das Release. Einzelheiten stehen im Rafter-Dashboard, weil das Protokoll hier öffentlich ist. Geprüfte Fehlalarme gehören mit Begründung in `.rafter.yml`. Der Schlüssel `RAFTER_API_KEY` liegt in der Umgebung `rafter`, die nur `main` nutzen darf. Jeder Scan zählt zum monatlichen Kontingent.

Ist beides in Ordnung, legt die Action den Tag und das Release mit dem ZIP selbst an. Gibt es die Version schon, passiert nichts. Pushes ohne neue Nummer veröffentlichen also nie etwas.

Secrets, Adressen einer echten Nextcloud und Anmeldedaten gehören nie in dieses Repository.
