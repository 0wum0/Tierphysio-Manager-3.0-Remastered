<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Database;
use App\Repositories\ConsentRepository;
use App\Services\DogProfileService;

/**
 * Hundeschul-Daten für Halter – gemeinsam genutzt vom Web-Portal
 * (OwnerPortalDogschoolController) und der Halter-App (OwnerPortalMobileController).
 *
 * Alle Methoden schränken strikt auf den übergebenen Halter ein.
 * Der Tabellen-Präfix kommt aus $db (beim App-Zugriff vorher per setPrefix gesetzt).
 */
class DogschoolPortalService
{
    public function __construct(private readonly Database $db) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    public static function isTrainerType(?string $type): bool
    {
        return in_array(strtolower((string)$type), ['trainer', 'dogschool', 'hundeschule'], true);
    }

    /** Überblick: Kurse, nächster Termin, Pläne, Hausaufgaben, Karten, Kennzahlen. */
    public function overview(int $ownerId): array
    {
        return (new DogProfileService($this->db))->forOwner($ownerId);
    }

    /**
     * Trainingspläne inkl. Übungen je Woche (assignment_id => [week => [übung…]]).
     * @param array<int,array<string,mixed>> $plans aus overview()['plans']
     */
    public function planExercises(array $plans): array
    {
        $out = [];
        foreach ($plans as $p) {
            $rows = $this->db->safeFetchAll(
                "SELECT pe.week_number, pe.session_number, pe.target_repetitions, pe.target_duration_minutes, pe.notes,
                        ex.id AS exercise_id, ex.name, ex.description, ex.instructions, ex.video_url, ex.difficulty,
                        (SELECT MAX(pg.mastery_level) FROM `{$this->t('dogschool_training_progress')}` pg
                          WHERE pg.assignment_id = ? AND pg.exercise_id = ex.id) AS mastery
                   FROM `{$this->t('dogschool_plan_exercises')}` pe
                   JOIN `{$this->t('dogschool_exercises')}` ex ON ex.id = pe.exercise_id
                  WHERE pe.plan_id = ?
                  ORDER BY pe.week_number, pe.session_number, pe.sort_order, pe.id",
                [(int)$p['id'], (int)$p['plan_id']]
            );
            $weeks = [];
            $seen  = [];
            foreach ($rows as $r) {
                $key = (int)$r['week_number'] . '-' . (int)$r['exercise_id'];
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $r['video_url'] = self::safeUrl($r['video_url'] ?? null);
                $r['mastery']   = $r['mastery'] !== null ? (int)$r['mastery'] : null;
                $weeks[(int)$r['week_number']][] = $r;
            }
            ksort($weeks);
            $out[(int)$p['id']] = $weeks;
        }
        return $out;
    }

    /** Offene Hausaufgaben + die der letzten 30 Tage erledigten. */
    public function homework(int $ownerId): array
    {
        $rows = $this->db->safeFetchAll(
            "SELECT h.id, h.title, h.description, h.due_date, h.status, h.owner_feedback, h.completed_at,
                    h.patient_id, pt.name AS patient_name, ex.name AS exercise_name, ex.instructions, ex.video_url
               FROM `{$this->t('dogschool_homework')}` h
               JOIN `{$this->t('patients')}` pt ON pt.id = h.patient_id AND pt.owner_id = ?
          LEFT JOIN `{$this->t('dogschool_exercises')}` ex ON ex.id = h.exercise_id
              WHERE h.status = 'open' OR h.completed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
              ORDER BY h.status = 'open' DESC, h.due_date IS NULL, h.due_date, h.completed_at DESC
              LIMIT 60",
            [$ownerId]
        );
        foreach ($rows as &$h) {
            $h['video_url'] = self::safeUrl($h['video_url'] ?? null);
            $h['late'] = $h['status'] === 'open' && $h['due_date'] && strtotime((string)$h['due_date']) < strtotime('today');
        }
        unset($h);
        return $rows;
    }

    /**
     * Hausaufgabe abhaken / wieder öffnen.
     * @return bool false = gehört nicht zu diesem Halter
     */
    public function updateHomework(int $id, int $ownerId, string $action, string $feedback = ''): bool
    {
        $own = (int)$this->db->safeFetchColumn(
            "SELECT COUNT(*) FROM `{$this->t('dogschool_homework')}` h
               JOIN `{$this->t('patients')}` pt ON pt.id = h.patient_id
              WHERE h.id = ? AND pt.owner_id = ?",
            [$id, $ownerId]
        );
        if ($own !== 1) {
            return false;
        }
        if ($action === 'reopen') {
            $this->db->safeExecute(
                "UPDATE `{$this->t('dogschool_homework')}` SET status = 'open', completed_at = NULL, updated_at = NOW() WHERE id = ?",
                [$id]
            );
        } else {
            $feedback = trim(mb_substr(strip_tags($feedback), 0, 1000));
            $this->db->safeExecute(
                "UPDATE `{$this->t('dogschool_homework')}`
                    SET status = 'done', completed_at = NOW(), owner_feedback = ?, updated_at = NOW()
                  WHERE id = ?",
                [$feedback !== '' ? $feedback : null, $id]
            );
        }
        return true;
    }

    /** Aktive Einwilligungen mit Status für diesen Halter. */
    public function consents(int $ownerId): array
    {
        $rows = $this->db->safeFetchAll(
            "SELECT c.id, c.name, c.content, c.version, c.type, c.is_required,
                    (SELECT s.status FROM `{$this->t('dogschool_consent_signatures')}` s
                      WHERE s.consent_id = c.id AND s.owner_id = ?
                      ORDER BY s.status = 'signed' DESC, s.id DESC LIMIT 1) AS sig_status,
                    (SELECT s.signed_at FROM `{$this->t('dogschool_consent_signatures')}` s
                      WHERE s.consent_id = c.id AND s.owner_id = ? AND s.status = 'signed'
                      ORDER BY s.signed_at DESC LIMIT 1) AS signed_at,
                    (SELECT s.signature_data FROM `{$this->t('dogschool_consent_signatures')}` s
                      WHERE s.consent_id = c.id AND s.owner_id = ? AND s.status = 'signed'
                      ORDER BY s.signed_at DESC LIMIT 1) AS signature_data
               FROM `{$this->t('dogschool_consents')}` c
              WHERE c.is_active = 1
              ORDER BY c.is_required DESC, c.name",
            [$ownerId, $ownerId, $ownerId]
        );
        foreach ($rows as &$r) {
            $r['is_required'] = (int)$r['is_required'] === 1;
            /* nur echte Bild-Unterschriften ausgeben */
            if (!is_string($r['signature_data']) || !str_starts_with($r['signature_data'], 'data:image/png;base64,')) {
                $r['signature_data'] = null;
            }
        }
        unset($r);
        return $rows;
    }

    /**
     * Einwilligung digital bestätigen.
     * @return string ok | not_found | invalid | error
     */
    public function signConsent(int $consentId, int $ownerId, string $name, bool $confirmed, string $channel, string $ip, string $ua, ?string $signatureData = null): string
    {
        $signatureData = $signatureData !== null && trim($signatureData) !== '' ? trim($signatureData) : null;
        if ($signatureData !== null && !self::validSignature($signatureData)) {
            return 'bad_signature';
        }
        $name = trim(mb_substr(strip_tags($name), 0, 200));
        if ($name === '' || !$confirmed) {
            return 'invalid';
        }
        $consent = $this->db->safeFetch(
            "SELECT id FROM `{$this->t('dogschool_consents')}` WHERE id = ? AND is_active = 1",
            [$consentId]
        );
        if (!$consent) {
            return 'not_found';
        }
        $repo = new ConsentRepository($this->db);
        /* Offene Anfrage der Hundeschule für diesen Halter verwenden, sonst neue anlegen */
        $sigId = (int)($this->db->safeFetchColumn(
            "SELECT id FROM `{$this->t('dogschool_consent_signatures')}`
              WHERE consent_id = ? AND owner_id = ? AND status = 'pending'
              ORDER BY patient_id IS NULL DESC, id DESC LIMIT 1",
            [$consentId, $ownerId]
        ) ?: 0);
        if ($sigId === 0) {
            $sigId = (int)$repo->createSignature($consentId, $ownerId, null);
        }
        $ok = $sigId > 0 ? $repo->sign($sigId, $name, $signatureData, $ip, substr($ua, 0, 500)) : 0;
        if ($ok <= 0) {
            return 'error';
        }
        try {
            $this->db->safeExecute(
                "UPDATE `{$this->t('dogschool_consent_signatures')}` SET notes = CONCAT(COALESCE(notes,''), ?) WHERE id = ?",
                ['Digital bestätigt (' . $channel . ($signatureData !== null ? ', mit Unterschrift' : '') . ').', $sigId]
            );
        } catch (\Throwable) {}
        return 'ok';
    }

    /**
     * Unterschrift muss ein echtes PNG als data-URL sein (max. ~300 KB, max. 2000×1000 px).
     */
    public static function validSignature(string $data): bool
    {
        if (strlen($data) > 400000 || !str_starts_with($data, 'data:image/png;base64,')) {
            return false;
        }
        $bin = base64_decode(substr($data, 22), true);
        if ($bin === false || strlen($bin) < 100 || !str_starts_with($bin, "\x89PNG\r\n\x1a\n")) {
            return false;
        }
        $size = @getimagesizefromstring($bin);
        return is_array($size) && $size[0] > 0 && $size[1] > 0 && $size[0] <= 2000 && $size[1] <= 1000;
    }

    /** Nur http(s)-Links durchlassen (Videos aus dem Übungskatalog). */
    public static function safeUrl(?string $url): ?string
    {
        $url = trim((string)$url);
        return preg_match('#^https?://#i', $url) ? $url : null;
    }
}
