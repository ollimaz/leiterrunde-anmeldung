# Entwicklung

Jeder Push startet die GitHub Action **Prüfen und bauen**:

1. Tests mit einem echten WordPress auf PHP 8.1 und der ältesten unterstützten WordPress-Version sowie auf PHP 8.4 und der neuesten. Ohne Verbindung zu einer Nextcloud und ohne E-Mail-Versand.
2. Wenn alle Tests bestehen, das fertige Plugin als ZIP. Es liegt beim jeweiligen Lauf unter **Actions**, unten bei „Artifacts“, 30 Tage lang.

Das ZIP lässt sich in WordPress unter **Plugins → Plugin hochladen** direkt installieren.

Neue Version: Die Nummer steht in `leiterrunde-anmeldung.php` zweimal, im Kopf und in `LRANM_VERSION`. Die Action bricht ab, wenn beide nicht übereinstimmen.

Secrets, Adressen einer echten Nextcloud und Anmeldedaten gehören nie in dieses Repository.
