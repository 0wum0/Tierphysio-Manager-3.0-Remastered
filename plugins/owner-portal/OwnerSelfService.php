<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Database;
use App\Services\PushNotificationService;

/**
 * Selbstverwaltung im Besitzerportal (Web + App):
 *  - eigene Kontaktdaten lesen/ändern
 *  - Einwilligungen einsehen (DSGVO + Hundeschul-Einwilligungen)
 *  - Tierdaten ändern
 *  - Tier als verstorben melden (Praxis wird per Portal-Nachricht,
 *    Timeline-Eintrag, Push und – falls konfiguriert – E-Mail informiert)
 *
 * Erwartet, dass der Tenant-Präfix der Database bereits gesetzt ist
 * (Web: Session, App: requireMobileAuth()).
 */
class OwnerSelfService
{
    public const OWNER_FIELDS = ['first_name', 'last_name', 'phone', 'birth_date', 'street', 'zip', 'city'];
    public const PET_FIELDS   = ['name', 'species', 'breed', 'birth_date', 'gender', 'color', 'chip_number', 'weight'];
    public const GENDERS      = ['männlich', 'weiblich', 'kastriert', 'sterilisiert', 'unbekannt'];

    public function __construct(
        private readonly Database $db,
        private readonly ?PushNotificationService $push = null
    ) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    /** Gleiche Bereinigung wie Controller::sanitize() – so bleibt der Datenbestand einheitlich. */
    private static function clean(mixed $v, int $max = 255): string
    {
        $s = htmlspecialchars(strip_tags(trim((string)$v)), ENT_QUOTES, 'UTF-8');
        return mb_substr($s, 0, $max);
    }

    /** Macht gespeicherte HTML-Entities für JSON/App wieder lesbar. */
    public static function plain(?string $v): string
    {
        return html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8');
    }

    private static function validDate(string $d, bool $allowFuture = false): bool
    {
        $dt = \DateTime::createFromFormat('!Y-m-d', $d);
        if (!$dt || $dt->format('Y-m-d') !== $d) return false;
        if ((int)$dt->format('Y') < 1900) return false;
        return $allowFuture || $dt <= new \DateTime('today');
    }

    /* ───────────────────────── Besitzerdaten ───────────────────────── */

    public function ownerData(int $ownerId): array
    {
        $row = $this->db->query(
            "SELECT * FROM `{$this->t('owners')}` WHERE id = ? LIMIT 1",
            [$ownerId]
        )->fetch(\PDO::FETCH_ASSOC) ?: [];

        $out = [];
        foreach (array_merge(self::OWNER_FIELDS, ['email']) as $f) {
            $out[$f] = self::plain($row[$f] ?? '');
        }
        $out['birth_date'] = $row['birth_date'] ? substr((string)$row['birth_date'], 0, 10) : '';
        return $out;
    }

    /**
     * Ändert die Kontaktdaten. Die Anmelde-E-Mail wird hier bewusst NICHT
     * geändert (sie ist der Login und muss tenantübergreifend eindeutig sein).
     *
     * @return array{ok:bool,error?:string,changed?:array}
     */
    public function updateOwner(int $ownerId, array $in): array
    {
        $before = $this->ownerData($ownerId);
        $data   = [];
        foreach (self::OWNER_FIELDS as $f) {
            if (!array_key_exists($f, $in)) continue;
            $data[$f] = self::clean($in[$f], $f === 'zip' ? 10 : ($f === 'phone' ? 50 : 100));
        }
        if (!$data) return ['ok' => false, 'error' => 'Keine Daten übermittelt.'];

        if (array_key_exists('first_name', $data) && $data['first_name'] === '') return ['ok' => false, 'error' => 'Bitte geben Sie Ihren Vornamen an.'];
        if (array_key_exists('last_name', $data) && $data['last_name'] === '')   return ['ok' => false, 'error' => 'Bitte geben Sie Ihren Nachnamen an.'];
        if (!empty($data['phone']) && !preg_match('/^[0-9+()\/\-.\s]{3,50}$/u', self::plain($data['phone']))) {
            return ['ok' => false, 'error' => 'Die Telefonnummer enthält ungültige Zeichen.'];
        }
        if (!empty($data['zip']) && !preg_match('/^[0-9A-Za-z\- ]{3,10}$/', $data['zip'])) {
            return ['ok' => false, 'error' => 'Bitte prüfen Sie die Postleitzahl.'];
        }
        if (array_key_exists('birth_date', $data)) {
            if ($data['birth_date'] === '') {
                $data['birth_date'] = null;
            } elseif (!self::validDate($data['birth_date'])) {
                return ['ok' => false, 'error' => 'Bitte prüfen Sie das Geburtsdatum.'];
            }
        }

        $sets = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($data)));
        $this->db->execute(
            "UPDATE `{$this->t('owners')}` SET {$sets} WHERE id = ?",
            [...array_values($data), $ownerId]
        );

        $after   = $this->ownerData($ownerId);
        $changed = [];
        foreach (self::OWNER_FIELDS as $f) {
            if (($before[$f] ?? '') !== ($after[$f] ?? '')) $changed[] = $f;
        }

        if ($changed) {
            $name   = trim($after['first_name'] . ' ' . $after['last_name']);
            $labels = ['first_name' => 'Vorname', 'last_name' => 'Nachname', 'phone' => 'Telefon', 'birth_date' => 'Geburtsdatum',
                       'street' => 'Straße', 'zip' => 'PLZ', 'city' => 'Ort'];
            $this->notifyPractice(
                'owner_data_changed',
                "{$name} hat Kontaktdaten im Portal aktualisiert (" . implode(', ', array_map(fn($f) => $labels[$f], $changed)) . ').',
                ['screen' => 'owner_detail', 'owner_id' => $ownerId],
                'owner', $ownerId
            );
        }

        return ['ok' => true, 'changed' => $changed];
    }

    /* ───────────────────────── Einwilligungen ───────────────────────── */

    public function consents(int $ownerId): array
    {
        $items = [];

        // DSGVO / Datenschutz-Einwilligung (Anamnesebogen, Einladung, Praxis)
        try {
            $row = $this->db->query(
                "SELECT gdpr_consent, gdpr_consent_at FROM `{$this->t('owners')}` WHERE id = ? LIMIT 1",
                [$ownerId]
            )->fetch(\PDO::FETCH_ASSOC) ?: [];
            $given = (int)($row['gdpr_consent'] ?? 0) === 1;
            $items[] = [
                'id'         => 'gdpr',
                'title'      => 'Datenschutz-Einwilligung',
                'type'       => 'data_protection',
                'text'       => 'Einwilligung in die Verarbeitung Ihrer personenbezogenen Daten und der Daten Ihres Tieres zur Behandlung, Terminplanung und Abrechnung.',
                'status'     => $given ? 'signed' : 'missing',
                'signed_at'  => $given ? ($row['gdpr_consent_at'] ?? null) : null,
                'revoked_at' => null,
                'version'    => null,
                'pet_name'   => null,
                'signed_by'  => null,
            ];
        } catch (\Throwable) {
            // Spalte fehlt in sehr alten Tenants – dann gibt es nichts anzuzeigen.
        }

        // Hundeschul-Einwilligungen (Teilnahme, Foto/Video, Haftung …)
        try {
            $rows = $this->db->query(
                "SELECT s.id, s.status, s.signed_at, s.revoked_at, s.signature_name,
                        c.name, c.content, c.version, c.type,
                        p.name AS pet_name
                   FROM `{$this->t('dogschool_consent_signatures')}` s
                   JOIN `{$this->t('dogschool_consents')}` c ON c.id = s.consent_id
              LEFT JOIN `{$this->t('patients')}` p ON p.id = s.patient_id AND p.owner_id = s.owner_id
                  WHERE s.owner_id = ? AND s.status IN ('signed','revoked')
                  ORDER BY COALESCE(s.signed_at, s.created_at) DESC",
                [$ownerId]
            )->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $items[] = [
                    'id'         => 'ds-' . (int)$r['id'],
                    'title'      => self::plain($r['name']),
                    'type'       => $r['type'],
                    'text'       => self::plain($r['content']),
                    'status'     => $r['status'],
                    'signed_at'  => $r['signed_at'],
                    'revoked_at' => $r['revoked_at'],
                    'version'    => $r['version'],
                    'pet_name'   => $r['pet_name'] !== null ? self::plain($r['pet_name']) : null,
                    'signed_by'  => $r['signature_name'] !== null ? self::plain($r['signature_name']) : null,
                ];
            }
        } catch (\Throwable) {
            // Tabellen existieren nur bei Hundeschul-Tenants.
        }

        return $items;
    }

    /* ───────────────────────── Tiere ───────────────────────── */

    /**
     * Prüft und bereinigt Tierdaten. Nur übergebene Felder werden geändert.
     * @return array{data?:array,error?:string}
     */
    public function validatePet(array $in): array
    {
        $data = [];
        foreach (self::PET_FIELDS as $f) {
            if (!array_key_exists($f, $in)) continue;
            $data[$f] = self::clean($in[$f], $f === 'name' ? 100 : 100);
        }
        if (array_key_exists('name', $data) && $data['name'] === '') {
            return ['error' => 'Der Name darf nicht leer sein.'];
        }
        if (array_key_exists('birth_date', $data)) {
            if ($data['birth_date'] === '') {
                $data['birth_date'] = null;
            } elseif (!self::validDate($data['birth_date'])) {
                return ['error' => 'Bitte prüfen Sie das Geburtsdatum.'];
            }
        }
        if (array_key_exists('gender', $data) && $data['gender'] !== '' && !in_array(self::plain($data['gender']), self::GENDERS, true)) {
            return ['error' => 'Bitte wählen Sie ein gültiges Geschlecht.'];
        }
        if (array_key_exists('gender', $data)) {
            $data['gender'] = $data['gender'] === '' ? 'unbekannt' : self::plain($data['gender']);
        }
        if (array_key_exists('weight', $data)) {
            $w = str_replace(',', '.', $data['weight']);
            if ($w === '') {
                $data['weight'] = null;
            } elseif (!is_numeric($w) || (float)$w <= 0 || (float)$w > 2000) {
                return ['error' => 'Bitte geben Sie das Gewicht in kg an (z. B. 12,5).'];
            } else {
                $data['weight'] = round((float)$w, 2);
            }
        }
        return ['data' => $data];
    }

    public function updatePet(int $petId, array $data): void
    {
        if (!$data) return;
        $sets = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($data)));
        $this->db->execute(
            "UPDATE `{$this->t('patients')}` SET {$sets} WHERE id = ?",
            [...array_values($data), $petId]
        );
    }

    /**
     * Speichert ein hochgeladenes Tierfoto (bereits per finfo geprüft) unter
     * storage/patients/{id}/ und trägt es am Tier ein.
     * @return array{ok:bool,error?:string,filename?:string}
     */
    public function storePetPhoto(int $petId, array $file, int $maxBytes = 10485760): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            return ['ok' => false, 'error' => 'Das Foto konnte nicht übertragen werden.'];
        }
        if ((int)$file['size'] > $maxBytes) {
            return ['ok' => false, 'error' => 'Das Foto ist zu groß (maximal ' . (int)round($maxBytes / 1048576) . ' MB).'];
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);
        $ext  = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$mime] ?? null;
        if ($ext === null) {
            return ['ok' => false, 'error' => 'Bitte wählen Sie ein Bild (JPG, PNG oder WebP).'];
        }
        $dir = tenant_storage_path('patients/' . $petId);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'Speicherort nicht verfügbar.'];
        }
        $name = 'portal_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $name)) {
            return ['ok' => false, 'error' => 'Das Foto konnte nicht gespeichert werden.'];
        }
        $this->updatePet($petId, ['photo' => $name]);
        return ['ok' => true, 'filename' => $name];
    }

    /**
     * Meldet ein Tier als verstorben. Idempotent: ein zweiter Aufruf erzeugt
     * keine zweite Nachricht.
     * @return array{ok:bool,error?:string,already?:bool,thread_id?:int}
     */
    public function markDeceased(array $owner, array $pet, string $date, string $note = ''): array
    {
        $petId = (int)$pet['id'];
        if (($pet['status'] ?? '') === 'verstorben' && !empty($pet['deceased_date'])) {
            return ['ok' => true, 'already' => true];
        }
        if ($date === '') $date = date('Y-m-d');
        if (!self::validDate($date)) {
            return ['ok' => false, 'error' => 'Bitte prüfen Sie das Datum.'];
        }
        $note    = trim(strip_tags($note));
        $note    = mb_substr($note, 0, 2000);
        $petName = self::plain($pet['name'] ?? 'Ihr Tier');
        $owner   = array_map(fn($v) => is_string($v) ? self::plain($v) : $v, $owner);
        $ownerId = (int)$owner['owner_id'];
        $who     = trim(($owner['first_name'] ?? '') . ' ' . ($owner['last_name'] ?? ''));
        $dateDe  = \DateTime::createFromFormat('!Y-m-d', $date)->format('d.m.Y');

        $this->db->execute(
            "UPDATE `{$this->t('patients')}` SET status = 'verstorben', deceased_date = ? WHERE id = ? AND owner_id = ?",
            [$date, $petId, $ownerId]
        );

        // Aktive Übungspläne archivieren – sonst gingen weiter Übungs-Erinnerungen raus.
        try {
            $this->db->execute(
                "UPDATE `{$this->t('portal_homework_plans')}` SET status = 'archived' WHERE patient_id = ? AND status = 'active'",
                [$petId]
            );
        } catch (\Throwable) {}

        // Timeline-Eintrag beim Patienten
        try {
            $this->db->execute(
                "INSERT INTO `{$this->t('patient_timeline')}` (patient_id, user_id, type, title, content, entry_date)
                 VALUES (?, NULL, 'note', ?, ?, NOW())",
                [
                    $petId,
                    'Verstorben (vom Besitzer im Portal gemeldet)',
                    "{$who} hat im Besitzerportal gemeldet, dass {$petName} am {$dateDe} verstorben ist."
                        . ($note !== '' ? "\n\nNachricht: {$note}" : ''),
                ]
            );
        } catch (\Throwable) {}

        // Portal-Nachricht an die Praxis – so kann das Team direkt antworten.
        $threadId = null;
        try {
            $msg      = new MessagingRepository($this->db);
            $subject  = "{$petName} ist verstorben";
            $body     = "Liebes Praxisteam,\n\nleider ist {$petName} am {$dateDe} verstorben."
                      . ($note !== '' ? "\n\n{$note}" : '')
                      . "\n\n{$who}\n\n(Automatisch gesendet über das Besitzerportal)";
            $threadId = $msg->createThread($ownerId, $subject, 'owner');
            $msg->addMessage($threadId, 'owner', $ownerId, $body);
            $this->mailPractice($who, $threadId, $subject, $body);
        } catch (\Throwable) {}

        $this->notifyPractice(
            'pet_deceased',
            "{$who} meldet: {$petName} ist am {$dateDe} verstorben.",
            ['screen' => 'patient_detail', 'patient_id' => $petId],
            'patient', $petId,
            'high'
        );

        return ['ok' => true, 'thread_id' => $threadId];
    }

    /* ───────────────────────── Benachrichtigung ───────────────────────── */

    private function notifyPractice(string $event, string $body, array $data, string $sourceType, ?int $sourceId, string $priority = 'normal'): void
    {
        if ($this->push === null) return;
        try {
            $this->push->notifyAllTherapists($this->push->currentTenantId(), $event, $body, $data, $sourceType, $sourceId, $priority);
        } catch (\Throwable) {}
    }

    private function mailPractice(string $ownerName, int $threadId, string $subject, string $body): void
    {
        try {
            $container = \App\Core\Application::getInstance()->getContainer();
            $settings  = new \App\Repositories\SettingsRepository($this->db);
            $adminMail = $settings->get('mail_from', '') ?: $settings->get('smtp_user', '');
            if ($adminMail === '') return;
            $mailer = new MessagingMailService($settings, $container->get(\App\Services\MailService::class));
            $mailer->notifyAdminNewMessage($adminMail, $ownerName, $threadId, $subject, $body);
        } catch (\Throwable) {}
    }
}
