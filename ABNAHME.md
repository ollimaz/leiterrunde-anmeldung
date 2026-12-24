# Manuelle Abnahme gegen eine echte Nextcloud

Diese Punkte sind noch **offen**. Sie brauchen eine Nextcloud mit `family_verify`, `registration_status` und Vorverkauf. Bisher lief der Ablauf nur gegen eine simulierte Nextcloud.

- [ ] Ohne Vorverkauf: Anmeldung ist sofort bestätigt.
- [ ] Vorverkauf aktiv, unbekanntes Kind: vorgemerkt, keine Zahlungshinweise.
- [ ] Dieselbe Anmeldung nach dem Vorverkauf: Nextcloud gibt frei, Bestätigung kommt genau einmal.
- [ ] Kind mit Vorabzugang: Code geht an die gespeicherte Adresse, danach sofort bestätigt.
- [ ] Falscher, veränderter und abgelaufener Code: neutrale Fehlermeldung.
- [ ] Entzogener oder abgelaufener Vorabzugang: keine sofortige Bestätigung.
- [ ] Vorabzugang nach vorgemerkter Anmeldung: Bestätigung kommt genau einmal.
- [ ] Wiederholung mit derselben Anmelde-ID: keine doppelte Anmeldung in Nextcloud.
- [ ] Anmeldestart in der Zukunft: Die Seite zeigt den Start, der Knopf erscheint von selbst.
- [ ] Pausieren in Nextcloud: Die Seite zeigt die Pause, ein laufender Vorgang kann nicht abgeschickt werden.
- [ ] Eigene Mitgliedsnummer: richtige Nummer gibt Mitgliederpreis und Vorverkauf sofort, falsche wird abgelehnt.
- [ ] Zwei Geschwister auf einmal: zweites Kind zum Geschwisterpreis, eine gemeinsame Mail, eine Familie in Nextcloud.
- [ ] Partnerverein abgelehnt: Nextcloud stellt auf den normalen Preis um, die Bestätigung nennt ihn.
- [ ] Partnerverein im Vorverkauf angegeben: vorgemerkt, Anfrage steht in Nextcloud, nach der Prüfung kommt die Bestätigung genau einmal.
- [ ] Flyer freigegeben: erscheint auf der Seite. Abgelehnt oder gelöscht: verschwindet wieder.
- [ ] Mehrdeutige Suche: Hinweis auf das Team.
- [ ] Zusammenführung: Mail an die eingegebene Adresse, Zusammenführung erst nach Bestätigung.
- [ ] Secret und vollständige gespeicherte Adresse sind weder in HTML, JavaScript, REST-Antworten noch Logs zu finden.
- [ ] Familienseite: Code kommt an, Änderung steht danach in Nextcloud bei der Familie.
- [ ] Anmeldung auf der Familienseite storniert: in Nextcloud storniert, je eine E-Mail an Familie und Team.
- [ ] „Vertrag widerrufen“: Empfangsbestätigung und E-Mail an das Team kommen an.
