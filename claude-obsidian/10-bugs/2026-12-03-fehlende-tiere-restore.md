# Fehlende Tiere nach Datenverlust – Prüfung & Wiederherstellung

Stand: 2026-12-03 · Praxis: Tenant `tierphysio_wenzel` · Namen bewusst nicht dokumentiert (öffentliches Repo).

## Vorgehen
1. Backups (Hostinger-Dump 11.10. und phpMyAdmin-Dump 13.10.) lokal in MariaDB eingespielt (nur im Scratchpad, nie ins Repo).
2. Suche über alle Tenant-Tabellen (patients, owners, appointments, timeline, invoices, intake, google_calendar_imported_events) nach Name/E-Mail/Telefon/Adresse.
3. Live-Abgleich nur lesend per phpMyAdmin-SSO.
4. Wiederherstellung ausschließlich per `INSERT IGNORE` (nie überschreiben), vorher mit der Praxis abgestimmt.

## Ergebnis
- Tier A: wiederhergestellt bzw. live vorhanden (Patient, Rechnung, Verlauf). Foto-Datei fehlt auf dem Server.
- Tier B (zweiter Hund derselben Halterin): in **keinem** Backup als Patient angelegt. Nur Kalendertitel deuten auf Behandlungen hin (Termin mit Zusatz „+ <Halterin> 1 std“ und ein Termin nur mit Halternamen). → nie erfasst, muss von der Praxis neu angelegt werden.
- Tier C: nur in einem Verlaufseintrag eines anderen Tieres erwähnt, nie als Patient angelegt.
- Patient-IDs live lückenlos fortlaufend seit 11.10. → seitdem kein Patient gelöscht.

## Lehre
- Termine ohne Patientenbezug (`patient_id NULL`) sind ein Hinweis auf nicht erfasste Tiere → Idee: Hinweis im Kalender „Termin ohne Patient“.
