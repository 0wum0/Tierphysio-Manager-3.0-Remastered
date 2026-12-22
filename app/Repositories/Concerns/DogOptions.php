<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

/**
 * Hunde mit Halter für die Hundesuche (`dogschool/_ui.twig` → dogpicker).
 * Nutzt `$this->db` und `$this->t()` des Repositories.
 */
trait DogOptions
{
    public function dogOptions(): array
    {
        return $this->db->safeFetchAll(
            "SELECT p.id, p.name, p.breed, p.owner_id,
                    TRIM(CONCAT(COALESCE(o.first_name,''), ' ', COALESCE(o.last_name,''))) AS owner_name
               FROM `{$this->t('patients')}` p
               LEFT JOIN `{$this->t('owners')}` o ON o.id = p.owner_id
              WHERE p.owner_id IS NOT NULL
                AND COALESCE(p.status, '') NOT IN ('verstorben','deceased','archiviert','archived')
              ORDER BY p.name ASC LIMIT 2000"
        );
    }
}
