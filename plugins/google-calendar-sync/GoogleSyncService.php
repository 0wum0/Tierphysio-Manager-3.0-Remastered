<?php

declare(strict_types=1);

namespace Plugins\GoogleCalendarSync;

use App\Core\Database;
use PDO;

/**
 * Core sync logic: create / update / delete Google Calendar events.
 * All events are pushed with colorId = "3" (Grape / Lila).
 * Errors are caught and logged — the app never crashes on sync failure.
 */
class GoogleSyncService
{
    public function __construct(
        private readonly GoogleCalendarRepository $repo,
        private readonly GoogleApiService $api,
        private readonly Database $db
    ) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    /* ─── Sync a newly created appointment ─── */

    public function syncCreated(int $appointmentId): void
    {
        $connection = $this->repo->getConnection();
        if (!$this->shouldSync($connection)) return;

        /* Idempotency: skip if this appointment is already synced to Google */
        $existingSync = $this->repo->getSyncEntryByAppointment($appointmentId);
        if ($existingSync && $existingSync['sync_status'] === 'synced' && !empty($existingSync['google_event_id'])) {
            return;
        }

        $appointment = $this->fetchAppointmentFull($appointmentId);
        if (!$appointment) return;

        /* Skip Google-imported appointments to prevent circular sync:
         * These entries were written by pullFromGoogle() and already live in Google. */
        if (!empty($appointment['google_event_id'])) {
            return;
        }

        if ($connection['skip_waitlist'] && ($appointment['status'] ?? '') === 'waitlist') return;

        try {
            $calendarId  = $connection['calendar_id'] ?: 'primary';
            $eventPayload = $this->api->buildEventPayload($appointment);
            $googleEvent  = $this->api->createEvent($connection, $calendarId, $eventPayload);

            $this->repo->createSyncEntry([
                'appointment_id'     => $appointmentId,
                'connection_id'      => (int)$connection['id'],
                'google_event_id'    => $googleEvent['id'],
                'google_calendar_id' => $calendarId,
                'sync_status'        => 'synced',
            ]);

            $this->repo->log(
                (int)$connection['id'], 'create', true,
                "Termin #{$appointmentId} → Google Event {$googleEvent['id']}",
                $appointmentId, $googleEvent['id']
            );
        } catch (\Throwable $e) {
            $this->logError($connection, 'create', $appointmentId, $e->getMessage());
        }
    }

    /* ─── Sync an updated appointment ─── */

    public function syncUpdated(int $appointmentId): void
    {
        $connection = $this->repo->getConnection();
        if (!$this->shouldSync($connection)) return;

        $appointment = $this->fetchAppointmentFull($appointmentId);
        if (!$appointment) return;

        $syncEntry = $this->repo->getSyncEntryByAppointment($appointmentId);

        /* If no sync entry exists yet, create it */
        if (!$syncEntry || $syncEntry['sync_status'] === 'deleted') {
            $this->syncCreated($appointmentId);
            return;
        }

        if ($syncEntry['sync_status'] === 'failed') {
            /* Retry create if it never made it to Google */
            if (empty($syncEntry['google_event_id'])) {
                $this->syncCreated($appointmentId);
                return;
            }
        }

        try {
            $calendarId   = $syncEntry['google_calendar_id'];
            $googleEventId = $syncEntry['google_event_id'];
            $eventPayload  = $this->api->buildEventPayload($appointment);

            $this->api->updateEvent($connection, $calendarId, $googleEventId, $eventPayload);

            $this->repo->updateSyncEntry((int)$syncEntry['id'], [
                'sync_status'   => 'synced',
                'last_synced_at'=> date('Y-m-d H:i:s'),
                'last_error'    => null,
            ]);

            $this->repo->log(
                (int)$connection['id'], 'update', true,
                "Termin #{$appointmentId} aktualisiert → Google Event {$googleEventId}",
                $appointmentId, $googleEventId
            );
        } catch (\Throwable $e) {
            $this->repo->markSyncFailed((int)$syncEntry['id'], $e->getMessage());
            $this->logError($connection, 'update', $appointmentId, $e->getMessage());
        }
    }

    /* ─── Sync a deleted/cancelled appointment ─── */

    public function syncDeleted(int $appointmentId): void
    {
        $connection = $this->repo->getConnection();
        if (!$this->shouldSync($connection)) return;

        $syncEntry = $this->repo->getSyncEntryByAppointment($appointmentId);
        if (!$syncEntry || empty($syncEntry['google_event_id'])) return;
        if ($syncEntry['sync_status'] === 'deleted') return;

        try {
            $this->api->deleteEvent(
                $connection,
                $syncEntry['google_calendar_id'],
                $syncEntry['google_event_id']
            );

            $this->repo->updateSyncEntry((int)$syncEntry['id'], [
                'sync_status'   => 'deleted',
                'last_synced_at'=> date('Y-m-d H:i:s'),
                'last_error'    => null,
            ]);

            $this->repo->log(
                (int)$connection['id'], 'delete', true,
                "Termin #{$appointmentId} gelöscht in Google (Event {$syncEntry['google_event_id']})",
                $appointmentId, $syncEntry['google_event_id']
            );
        } catch (\Throwable $e) {
            $this->repo->markSyncFailed((int)$syncEntry['id'], $e->getMessage());
            $this->logError($connection, 'delete', $appointmentId, $e->getMessage());
        }
    }

    /* ─── Bulk sync all unsynced appointments ─── */

    public function bulkSyncAll(): array
    {
        $connection = $this->repo->getConnection();
        if (!$this->shouldSync($connection)) {
            /* Detailed skip reason for logging */
            if (!$connection) {
                $reason = 'no_connection';
            } elseif (empty($connection['sync_enabled'])) {
                $reason = 'sync_disabled';
            } elseif (empty($connection['auto_sync'])) {
                $reason = 'auto_sync_disabled';
            } else {
                $reason = 'no_access_token';
            }
            return ['success' => 0, 'skipped' => 0, 'failed' => 0, 'error' => "Push skipped: {$reason}"];
        }

        $stmt = $this->db->query(
            "SELECT a.id FROM `{$this->t('appointments')}` a
             LEFT JOIN `{$this->t('google_calendar_sync_map')}` m ON m.appointment_id = a.id
             WHERE m.id IS NULL
               AND a.status NOT IN ('cancelled','noshow')
               AND a.start_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
               AND (a.google_event_id IS NULL OR a.google_event_id = '')
             LIMIT 20"
        );
        $unsynced = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $success = 0;
        $failed  = 0;
        $skipped = 0;

        foreach ($unsynced as $row) {
            try {
                /* Double-check: skip if a valid sync record was created concurrently */
                $existing = $this->repo->getSyncEntryByAppointment((int)$row['id']);
                if ($existing && $existing['sync_status'] === 'synced' && !empty($existing['google_event_id'])) {
                    $skipped++;
                } else {
                    $this->syncCreated((int)$row['id']);
                    $success++;
                    /* Pause (250 ms) to respect Google rate limits */
                    usleep(250000);
                }
            } catch (\Throwable $e) {
                $failed++;
                $errorMsg = $e->getMessage();

                /* Abort on rate-limit errors to avoid burning quota */
                if (str_contains($errorMsg, 'rateLimitExceeded') || str_contains($errorMsg, 'usageLimits')) {
                    return [
                        'success' => $success,
                        'skipped' => $skipped,
                        'failed'  => $failed,
                        'error'   => 'Google Rate Limit erreicht. Sync pausiert.',
                    ];
                }
            }
        }

        return ['success' => $success, 'skipped' => $skipped, 'failed' => $failed];
    }

    /* ─── Test sync (single test event) ─── */

    public function testSync(): array
    {
        $connection = $this->repo->getConnection();
        if (!$connection) {
            return ['success' => false, 'message' => 'Kein Google Konto verbunden.'];
        }

        try {
            $calendarId = $connection['calendar_id'] ?: 'primary';
            $testPayload = [
                'summary'     => '✅ Tierphysio Test-Sync',
                'description' => 'Dieser Test-Termin wurde von Tierphysio Manager erstellt und wird automatisch gelöscht.',
                'colorId'     => GoogleApiService::COLOR_ID_GRAPE,
                'start'       => ['dateTime' => date(\DateTime::RFC3339, strtotime('+1 hour')), 'timeZone' => 'Europe/Berlin'],
                'end'         => ['dateTime' => date(\DateTime::RFC3339, strtotime('+2 hours')), 'timeZone' => 'Europe/Berlin'],
            ];

            $event = $this->api->createEvent($connection, $calendarId, $testPayload);
            /* Delete it right away */
            $this->api->deleteEvent($connection, $calendarId, $event['id']);

            $this->repo->log((int)$connection['id'], 'test', true, 'Test-Sync erfolgreich: Event ' . $event['id'] . ' erstellt und gelöscht.');

            return ['success' => true, 'message' => 'Test-Sync erfolgreich! Lila Event wurde kurz erstellt und wieder gelöscht.'];
        } catch (\Throwable $e) {
            $this->repo->log((int)($connection['id'] ?? 0), 'test', false, $e->getMessage());
            return ['success' => false, 'message' => 'Test fehlgeschlagen: ' . $e->getMessage()];
        }
    }

    /* ─── Pull Google → Tierphysio (2-way sync) ─── */

    public function pullFromGoogle(?string $timeMin = null): array
    {
        /* EINWEG-SYNCHRONISATION (Entscheidung des Betreibers, Dez 2026):
           Es werden ausschließlich Termine aus TheraPano an Google übertragen. Einträge aus dem
           Google-Kalender (z. B. private Termine, Geburtstage) werden NICHT in die Praxis übernommen.
           Alle Aufrufer (Button, Cron, Mobile-API) laufen hier durch und bekommen ein "übersprungen". */
        return [
            'success'  => true,
            'message'  => 'Einweg-Synchronisation: Es werden nur Termine aus TheraPano an Google übertragen. Google-Einträge werden nicht übernommen.',
            'imported' => 0, 'updated' => 0, 'deleted' => 0, 'skipped' => true,
        ];

        $connection = $this->repo->getConnection();
        if (!$connection) {
            return ['success' => false, 'message' => 'Kein Google Konto verbunden.', 'imported' => 0, 'updated' => 0, 'deleted' => 0];
        }

        /* Sync muss aktiv sein — gleiche Logik wie shouldSync() */
        if (empty($connection['sync_enabled'])) {
            return ['success' => false, 'message' => 'Google Sync deaktiviert (sync_enabled=0).', 'imported' => 0, 'updated' => 0, 'deleted' => 0, 'skipped' => true];
        }

        if (empty($connection['auto_sync'])) {
            return ['success' => false, 'message' => 'Auto-Sync deaktiviert (auto_sync=0).', 'imported' => 0, 'updated' => 0, 'deleted' => 0, 'skipped' => true];
        }

        if (empty($connection['access_token'])) {
            return ['success' => false, 'message' => 'Kein Access Token vorhanden. Bitte Google Konto erneut verbinden.', 'imported' => 0, 'updated' => 0, 'deleted' => 0];
        }

        $calendarId = $connection['calendar_id'] ?: 'primary';
        $syncToken  = !empty($connection['sync_token']) ? $connection['sync_token'] : null;

        $imported = 0;
        $updated  = 0;
        $deleted  = 0;

        try {
            $result = $this->api->listEvents($connection, $calendarId, $syncToken, $timeMin);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'SYNC_TOKEN_EXPIRED') {
                /* syncToken expired — clear it and do a full re-sync */
                $this->repo->clearSyncToken((int)$connection['id']);
                $this->repo->log((int)$connection['id'], 'pull', true, 'SyncToken abgelaufen, führe vollständige Synchronisation durch.');
                return $this->pullFromGoogle($timeMin);
            }
            if ($e->getMessage() === 'TOKEN_REVOKED') {
                $msg = '[RECONNECT REQUIRED] Google Refresh Token ist abgelaufen oder widerrufen. '
                     . 'Tenant muss Google Konto unter /google-kalender erneut verbinden. '
                     . 'Account: ' . ($connection['google_email'] ?? 'unbekannt');
                $this->repo->log((int)$connection['id'], 'error', false, $msg);
                error_log('[GoogleCalendarSync] ' . $msg);
                return ['success' => false, 'message' => $msg, 'imported' => 0, 'updated' => 0, 'deleted' => 0, 'reconnect_required' => true];
            }
            $msg = 'Pull fehlgeschlagen (RuntimeException): ' . $e->getMessage();
            $this->repo->log((int)$connection['id'], 'error', false, $msg);
            error_log('[GoogleCalendarSync] ' . $msg);
            return ['success' => false, 'message' => $e->getMessage(), 'imported' => 0, 'updated' => 0, 'deleted' => 0];
        } catch (\Throwable $e) {
            $msg = 'Pull fehlgeschlagen (Exception): ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
            $this->repo->log((int)$connection['id'], 'error', false, $msg);
            error_log('[GoogleCalendarSync] ' . $msg);
            return ['success' => false, 'message' => $e->getMessage(), 'imported' => 0, 'updated' => 0, 'deleted' => 0];
        }

        foreach ($result['items'] as $event) {
            $googleEventId = $event['id'] ?? null;
            if (!$googleEventId) continue;

            /* Skip events originally pushed by Tierphysio to avoid duplicates */
            $source = $event['extendedProperties']['private']['tierphysio_source'] ?? null;
            if ($source === 'tierphysio-manager') continue;

            /* Handle cancellations / deletions */
            if (($event['status'] ?? '') === 'cancelled') {
                $this->repo->deleteImportedEvent($googleEventId, (int)$connection['id']);

                // NEU: Dazugehörigen Appointment-Eintrag canceln
                $this->db->execute(
                    "UPDATE `{$this->t('appointments')}` SET status = 'cancelled', updated_at = NOW()
                     WHERE google_event_id = ?",
                    [$googleEventId]
                );

                $deleted++;
                continue;
            }

            /* Parse start/end — support both dateTime and all-day date */
            $isAllDay  = isset($event['start']['date']) && !isset($event['start']['dateTime']);
            $startRaw  = $event['start']['dateTime'] ?? ($event['start']['date'] ?? null);
            $endRaw    = $event['end']['dateTime']   ?? ($event['end']['date']   ?? null);

            if (!$startRaw) continue;

            try {
                $startDt = new \DateTime($startRaw);
                $endDt   = $endRaw ? new \DateTime($endRaw) : (clone $startDt)->modify('+1 hour');
                $berlinTz = new \DateTimeZone('Europe/Berlin');
                $startDt->setTimezone($berlinTz);
                $endDt->setTimezone($berlinTz);
            } catch (\Throwable) {
                continue;
            }

            $existing = $this->repo->getImportedEventByGoogleId($googleEventId, (int)$connection['id']);

            $this->repo->upsertImportedEvent([
                'connection_id'      => (int)$connection['id'],
                'google_event_id'    => $googleEventId,
                'google_calendar_id' => $calendarId,
                'appointment_id'     => $existing['appointment_id'] ?? null,
                'event_title'        => mb_substr($event['summary'] ?? '(Kein Titel)', 0, 500),
                'event_start'        => $startDt->format('Y-m-d H:i:s'),
                'event_end'          => $endDt->format('Y-m-d H:i:s'),
                'event_description'  => mb_substr($event['description'] ?? '', 0, 65535),
                'is_all_day'         => $isAllDay ? 1 : 0,
                'google_status'      => $event['status'] ?? 'confirmed',
                'raw_json'           => json_encode($event),
            ]);

            // NEU: Google-Termin auch in appointments schreiben (Flutter-Sichtbarkeit)
            $this->upsertAppointmentFromGoogle($event, $googleEventId, $startDt, $endDt, $isAllDay);

            if ($existing) {
                $updated++;
            } else {
                $imported++;
            }
        }

        /* Save the new syncToken for next incremental pull */
        if (!empty($result['nextSyncToken'])) {
            $this->repo->saveSyncToken((int)$connection['id'], $result['nextSyncToken']);
        }

        $total = $imported + $updated + $deleted;
        $this->repo->log(
            (int)$connection['id'], 'pull', true,
            "Pull abgeschlossen: {$imported} neu, {$updated} aktualisiert, {$deleted} gelöscht. Gesamt: {$total} Events."
        );

        return [
            'success'  => true,
            'message'  => "Pull erfolgreich: {$imported} neue, {$updated} aktualisierte, {$deleted} gelöschte Events.",
            'imported' => $imported,
            'updated'  => $updated,
            'deleted'  => $deleted,
        ];
    }

    /* ─── Helpers ─── */

    /** Anzahl der früher aus Google importierten Einträge, die noch im Praxiskalender stehen. */
    public function countImportedInCalendar(): int
    {
        $ia = $this->t('appointments'); $im = $this->t('google_calendar_imported_events'); $map = $this->t('google_calendar_sync_map');
        $row = $this->db->fetch(
            "SELECT COUNT(*) AS c FROM `{$ia}` a
              WHERE a.id IN (SELECT appointment_id FROM `{$im}` WHERE appointment_id IS NOT NULL)
                AND a.id NOT IN (SELECT appointment_id FROM `{$map}`)"
        );
        return (int)($row['c'] ?? 0);
    }

    /**
     * Entfernt früher importierte Google-Einträge (Geburtstage, private Termine …) aus dem Praxiskalender.
     * Betrifft NUR Termine, die per Import entstanden sind (Verknüpfung in google_calendar_imported_events)
     * und NICHT aus TheraPano nach Google übertragen wurden (kein Eintrag in google_calendar_sync_map).
     * Die Rohdaten bleiben in google_calendar_imported_events erhalten (Archiv), werden aber nicht mehr angezeigt.
     */
    public function removeImportedFromCalendar(): int
    {
        $ia = $this->t('appointments'); $im = $this->t('google_calendar_imported_events'); $map = $this->t('google_calendar_sync_map');
        $ids = array_column($this->db->fetchAll(
            "SELECT a.id FROM `{$ia}` a
              WHERE a.id IN (SELECT appointment_id FROM `{$im}` WHERE appointment_id IS NOT NULL)
                AND a.id NOT IN (SELECT appointment_id FROM `{$map}`)"
        ), 'id');
        foreach ($ids as $id) {
            $this->db->execute("DELETE FROM `{$ia}` WHERE id = ?", [(int)$id]);
        }
        return count($ids);
    }

    private function shouldSync(?array $connection): bool
    {
        return $connection !== null
            && !empty($connection['sync_enabled'])
            && !empty($connection['auto_sync'])
            && !empty($connection['access_token']);
    }

    private function fetchAppointmentFull(int $id): ?array
    {
        try {
            $stmt = $this->db->query(
                "SELECT a.*,
                        p.name AS patient_name,
                        o.first_name, o.last_name,
                        tt.name AS treatment_type_name
                 FROM `{$this->t('appointments')}` a
                 LEFT JOIN `{$this->t('patients')}` p ON p.id = a.patient_id
                 LEFT JOIN `{$this->t('owners')}` o ON o.id = a.owner_id
                 LEFT JOIN `{$this->t('treatment_types')}` tt ON tt.id = a.treatment_type_id
                 WHERE a.id = ? LIMIT 1",
                [$id]
            );
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function logError(?array $connection, string $action, int $appointmentId, string $error): void
    {
        $connectionId = $connection ? (int)$connection['id'] : 0;
        error_log("[GoogleCalendarSync] {$action} failed for appointment #{$appointmentId}: {$error}");
        $this->repo->log($connectionId, 'error', false, $error, $appointmentId);
    }

    /**
     * Google-Event in die appointments-Tabelle schreiben/aktualisieren.
     * Macht Google-Termine für die Flutter App sichtbar (die nur appointments liest).
     * Versucht außerdem, Tier-/Besitzername im Titel/Beschreibung zu erkennen.
     * Fehler werden still geloggt — der Pull läuft immer weiter.
     */
    private function upsertAppointmentFromGoogle(
        array     $event,
        string    $googleEventId,
        \DateTime $startDt,
        \DateTime $endDt,
        bool      $isAllDay = false
    ): void {
        try {
            $existing = $this->db->fetch(
                "SELECT id FROM `{$this->t('appointments')}` WHERE google_event_id = ? LIMIT 1",
                [$googleEventId]
            );

            $title = mb_substr($event['summary'] ?? '(Google Termin)', 0, 255);
            $desc  = mb_substr($event['description'] ?? '', 0, 65535);

            /* --- Patient / Owner Matching --- */
            $patientId = null;
            $ownerId   = null;

            if (!$existing) {
                /* Only attempt matching for new imports */
                [$patientId, $ownerId] = $this->matchPatientOwnerFromText($title, $desc);
            } else {
                /* For updates, preserve existing patient/owner assignment */
                $existingAppt = $this->db->fetch(
                    "SELECT patient_id, owner_id FROM `{$this->t('appointments')}` WHERE google_event_id = ? LIMIT 1",
                    [$googleEventId]
                );
                $patientId = $existingAppt['patient_id'] ?? null;
                $ownerId   = $existingAppt['owner_id'] ?? null;
            }

            if ($existing) {
                /* Update existing — preserve patient_id/owner_id if already set.
                 * reminder_sent-Reset bei Zeitänderung: steht in der SET-Liste VOR
                 * start_at (MySQL wertet SET links-nach-rechts aus) — nach einer
                 * Verschiebung in Google bekommt der Kunde so eine Erinnerung
                 * mit der neuen Uhrzeit statt keiner/einer veralteten. */
                $this->db->execute(
                    "UPDATE `{$this->t('appointments')}`
                     SET reminder_sent = IF(start_at <=> ?, reminder_sent, 0),
                         title       = ?,
                         description = ?,
                         start_at    = ?,
                         end_at      = ?,
                         all_day     = ?,
                         updated_at  = NOW()
                     WHERE google_event_id = ?",
                    [
                        $startDt->format('Y-m-d H:i:s'),
                        $title,
                        $desc,
                        $startDt->format('Y-m-d H:i:s'),
                        $endDt->format('Y-m-d H:i:s'),
                        $isAllDay ? 1 : 0,
                        $googleEventId,
                    ]
                );
            } else {
                /* Insert new appointment */
                $this->db->execute(
                    "INSERT INTO `{$this->t('appointments')}`
                         (title, description, start_at, end_at, status,
                          google_event_id, color, all_day, patient_id, owner_id, created_at, updated_at)
                     VALUES (?, ?, ?, ?, 'scheduled', ?, '#4285F4', ?, ?, ?, NOW(), NOW())",
                    [
                        $title,
                        $desc,
                        $startDt->format('Y-m-d H:i:s'),
                        $endDt->format('Y-m-d H:i:s'),
                        $googleEventId,
                        $isAllDay ? 1 : 0,
                        $patientId,
                        $ownerId,
                    ]
                );

                /* Backlink: set appointment_id in imported_events */
                $newId = $this->db->lastInsertId();
                if ($newId) {
                    $this->db->execute(
                        "UPDATE `{$this->t('google_calendar_imported_events')}`
                         SET appointment_id = ?
                         WHERE google_event_id = ?",
                        [(int)$newId, $googleEventId]
                    );
                }
            }
        } catch (\Throwable $e) {
            error_log('[GoogleSync] upsertAppointmentFromGoogle failed for '
                . $googleEventId . ': ' . $e->getMessage());
        }
    }

    /**
     * Versucht aus Titel + Beschreibung einen Patienten und/oder Besitzer zu erkennen.
     *
     * Strategie:
     *  1. Suche alle Tokens (Wörter ≥ 2 Zeichen) aus Titel + Beschreibung.
     *  2. Exakter Match gegen patient.name (Tiername).
     *  3. Exakter Match gegen CONCAT(owners.first_name, ' ', owners.last_name).
     *  4. Nur wenn eindeutig (genau 1 Treffer) zuordnen; bei Mehrdeutigkeit: null.
     *
     * @return array{0: int|null, 1: int|null}  [patient_id, owner_id]
     */
    private function matchPatientOwnerFromText(string $title, string $description): array
    {
        $patientId = null;
        $ownerId   = null;

        try {
            /* Collect words/tokens — split on whitespace and common separators */
            $combined = $title . ' ' . $description;
            $tokens   = array_unique(
                array_filter(
                    preg_split('/[\s,\/\-\.\|]+/u', $combined),
                    fn(string $t): bool => mb_strlen($t) >= 2
                ) ?: []
            );

            if (empty($tokens)) {
                return [null, null];
            }

            /* --- Patient matching (exact name, case-insensitive) --- */
            $patientRows = $this->db->fetchAll(
                "SELECT id, name FROM `{$this->t('patients')}`
                 WHERE LOWER(name) IN ("
                    . implode(',', array_fill(0, count($tokens), '?'))
                    . ") LIMIT 10",
                array_map('mb_strtolower', array_values($tokens))
            );

            /* Also try multi-word patient names appearing as substring in title */
            if (empty($patientRows)) {
                $allPatients = $this->db->fetchAll(
                    "SELECT id, name FROM `{$this->t('patients')}` WHERE name IS NOT NULL AND name != '' LIMIT 500"
                );
                $titleLower = mb_strtolower($combined);
                $patientRows = array_filter(
                    $allPatients,
                    fn(array $p): bool => mb_strlen($p['name']) >= 2
                        && str_contains($titleLower, mb_strtolower($p['name']))
                );
                $patientRows = array_values($patientRows);
            }

            if (count($patientRows) === 1) {
                $patientId = (int)$patientRows[0]['id'];
            }

            /* --- Owner matching (first_name + last_name, case-insensitive) --- */
            $ownerRows = $this->db->fetchAll(
                "SELECT id,
                        TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,''))) AS full_name
                 FROM `{$this->t('owners')}`
                 WHERE LOWER(TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,'')))) IN ("
                    . implode(',', array_fill(0, count($tokens), '?'))
                    . ") LIMIT 10",
                array_map('mb_strtolower', array_values($tokens))
            );

            /* Also try full-name substring match */
            if (empty($ownerRows)) {
                $allOwners = $this->db->fetchAll(
                    "SELECT id,
                            TRIM(CONCAT(COALESCE(first_name,''), ' ', COALESCE(last_name,''))) AS full_name
                     FROM `{$this->t('owners')}` LIMIT 500"
                );
                $titleLower = mb_strtolower($combined);
                $ownerRows  = array_filter(
                    $allOwners,
                    fn(array $o): bool => mb_strlen($o['full_name']) >= 3
                        && str_contains($titleLower, mb_strtolower($o['full_name']))
                );
                $ownerRows = array_values($ownerRows);
            }

            if (count($ownerRows) === 1) {
                $ownerId = (int)$ownerRows[0]['id'];
            }

            /* If owner found but no patient, try to derive patient via owner */
            if ($ownerId !== null && $patientId === null) {
                $patientsOfOwner = $this->db->fetchAll(
                    "SELECT id, name FROM `{$this->t('patients')}` WHERE owner_id = ? LIMIT 10",
                    [$ownerId]
                );
                if (count($patientsOfOwner) === 1) {
                    $patientId = (int)$patientsOfOwner[0]['id'];
                }
            }
        } catch (\Throwable $e) {
            error_log('[GoogleSync] matchPatientOwnerFromText failed: ' . $e->getMessage());
        }

        return [$patientId, $ownerId];
    }
}
