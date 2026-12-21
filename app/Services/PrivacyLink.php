<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Application;
use App\Core\Database;

/**
 * Öffentlicher Link zur Datenschutzerklärung DER jeweiligen Praxis.
 *
 * app.therapano.de wird von allen Praxen geteilt (keine Subdomains) – ohne Kennung im Link
 * wüsste die Seite nicht, welche Praxis gemeint ist. Darum hängt an jedem Link die
 * Praxis-Kennung (Hex-Teil des DB-Präfixes, identisch zum Anmeldelink /anmeldung/{kennung}).
 * Seite: GET /datenschutz/{kennung} (plugins/patient-intake → IntakeController::privacy).
 */
final class PrivacyLink
{
    /** Kennung aus einem DB-Präfix (z. B. "t_praxis_name_2fb09a_" → "2fb09a"); '' wenn keine. */
    public static function slugFromPrefix(string $prefix): string
    {
        $parts = explode('_', rtrim($prefix, '_'));
        $last  = (string)end($parts);
        return ($last !== '' && ctype_xdigit($last)) ? strtolower($last) : '';
    }

    /** Kennung der Praxis, deren Daten dieser Request gerade nutzt ('' wenn unbekannt). */
    public static function currentSlug(): string
    {
        try {
            $db = Application::getInstance()->getContainer()->get(Database::class);
            return self::slugFromPrefix($db->getPrefix());
        } catch (\Throwable) {
            return '';
        }
    }

    /** Pfad zur Datenschutzerklärung der aktuellen Praxis; ohne bekannte Praxis '/datenschutz' (neutrale Seite). */
    public static function currentPath(): string
    {
        $slug = self::currentSlug();
        return $slug !== '' ? '/datenschutz/' . $slug : '/datenschutz';
    }

    /** Absoluter Link (zum Kopieren auf die Praxis-Homepage / in E-Mails). */
    public static function currentUrl(): string
    {
        $base = rtrim((string)($_ENV['APP_URL'] ?? ''), '/');
        if ($base === '') {
            $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            $base  = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'app.therapano.de');
        }
        return $base . self::currentPath();
    }
}
