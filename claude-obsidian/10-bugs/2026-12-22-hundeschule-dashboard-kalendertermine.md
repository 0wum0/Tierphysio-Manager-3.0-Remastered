# Hundeschul-Dashboard zeigte keine Kalendertermine (Ticket #37)

- **Symptom:** Im TheraPano-Kalender eingetragene Termine erschienen auf `/hundeschule` nicht unter „Heute“ bzw. „Nächste 7 Tage“.
- **Ursache:** `DogschoolDashboardController` lud dort nur Kurs-Termine (`dogschool_course_sessions` via `CourseRepository::sessionsBetween`), nie die Tabelle `appointments`.
- **Fix:**
  - `calendarAppointments()` lädt Termine von heute bis +7 Tage.
  - Ausgeschlossen sind abgesagte und nicht erschienene Termine sowie aus Google importierte (`google_event_id`), wie beim Praxis-Dashboard.
  - Der Halter kommt aus dem Termin oder, falls dort keiner steht, über das Tier.
  - `buildAgenda()` führt Kurs- und Kalendertermine zeitlich sortiert zusammen (`agenda_today`, `agenda_upcoming`).
  - Kalendertermine tragen das Badge „Kalender“ und verlinken auf `/kalender`.
  - Der Anwesenheits-Link erscheint nur bei Kurs-Terminen.
  - Wiederholungstermine sind im Kalender als eigene Zeilen gespeichert und erscheinen daher automatisch.
- **Getestet (lokal):**
  - Über `/api/kalender/events` angelegt: Termin heute, in 3 Tagen, abgesagt und in 10 Tagen.
  - Dazu Kurs-Termine heute und in 2 Tagen.
  - Ergebnis: korrekte Mischung und Sortierung, Abgesagtes und der Termin in 10 Tagen nicht sichtbar.
  - CI 10/10.
