<?php

declare(strict_types=1);

namespace Plugins\PatientIntake;

/**
 * Eingebaute Anamnesebogen-Vorlagen.
 *
 * Schema-Format (auch für selbst erstellte Bögen):
 *   ['sections' => [ ['title'=>'', 'intro'=>'', 'fields'=>[
 *       ['key'=>'', 'type'=>'text|textarea|number|date|select|radio|checkboxes|checkbox',
 *        'label'=>'', 'help'=>'', 'required'=>bool, 'options'=>[..], 'other'=>bool, 'maps_to'=>'reason'|null]
 *   ] ] ] ]
 *
 * `standard` hat kein Schema (= das bisherige feste Kurzformular in form.twig).
 */
final class IntakeFormTemplates
{
    public const FIELD_TYPES = ['text', 'textarea', 'number', 'date', 'select', 'radio', 'checkboxes', 'checkbox'];

    /** @return array<string,array{title:string,description:string,schema:?array}> */
    public static function builtins(): array
    {
        return [
            'standard' => [
                'title'       => 'Kurz-Anamnese (Standard)',
                'description' => 'Schlanker Bogen: Anliegen, Anmerkungen und kurze Gesundheitsangaben.',
                'schema'      => null,
            ],
            'physio' => [
                'title'       => 'Anmelde- und Anamnesebogen Tierphysiotherapie (ausführlich)',
                'description' => 'Ausführlicher Bogen: Herkunft, Beschwerden, Vorgeschichte, Medikamente, Alltag und Umgang.',
                'schema'      => self::physio(),
            ],
        ];
    }

    /**
     * Fester Standardbogen, solange die Praxis nichts anderes eingestellt hat:
     * Therapie-Praxen → ausführlicher Bogen (Wunsch Praxis: immer der ausführliche Bogen, ohne Auswahl),
     * Hundeschulen → Kurzbogen (der ausführliche Bogen ist physiotherapeutisch).
     */
    public static function defaultKey(string $practiceType): string
    {
        return $practiceType === 'trainer' ? 'standard' : 'physio';
    }

    /** Erkennt den allgemeinen Mustertext der Software (keine Praxis-Datenschutzerklärung). */
    public static function isSoftwarePrivacyText(string $text): bool
    {
        return trim($text) === '' || str_contains($text, 'cloudbasierte Softwarelösung');
    }

    /** Datenschutztext (Markdown light, wie Einstellungen → Datenschutz) sicher als HTML. */
    public static function privacyHtml(string $text, array $vars): string
    {
        $text = str_replace(array_keys($vars), array_values($vars), $text);
        $h = htmlspecialchars(str_replace("\r\n", "\n", $text), ENT_QUOTES, 'UTF-8');
        $h = preg_replace('/^### (.*)$/m', '<h4>$1</h4>', $h);
        $h = preg_replace('/^## (.*)$/m', '<h3>$1</h3>', $h);
        $h = preg_replace('/^# (.*)$/m', '<h2>$1</h2>', $h);
        $h = preg_replace('/^(?:-|\*|\d+\.) (.*)$/m', '<li>$1</li>', $h);
        $h = preg_replace('/((?:<li>.*<\/li>\n?)+)/', "<ul>$1</ul>\n", $h);
        $h = preg_replace('/^---+$/m', '<hr>', $h);
        $h = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $h);
        $out = '';
        foreach (preg_split('/\n{2,}/', trim((string)$h)) as $block) {
            $block = trim($block);
            if ($block === '') { continue; }
            $out .= preg_match('/^<(h[2-4]|ul|hr)/', $block) ? $block . "\n" : '<p>' . nl2br($block) . "</p>\n";
        }
        return $out;
    }

    private static function yn(string $key, string $label, bool $req = false): array
    {
        return ['key' => $key, 'type' => 'radio', 'label' => $label, 'required' => $req, 'options' => ['Nein', 'Ja']];
    }

    private static function physio(): array
    {
        return ['sections' => [
            ['title' => 'Zusätzliche Angaben zu Ihnen', 'intro' => '', 'fields' => [
                ['key' => 'aufmerksam', 'type' => 'radio', 'label' => 'Wie sind Sie auf unsere Praxis aufmerksam geworden?', 'options' => [
                    'Empfehlung durch Tierarzt / Tierklinik', 'Empfehlung durch Bekannte / Freunde', 'Google / Website / Social Media'], 'other' => true],
                ['key' => 'aufmerksam_tierarzt', 'type' => 'text', 'label' => 'Falls Tierarzt / Tierklinik: Name', 'required' => false],
            ]],
            ['title' => 'Ergänzende Angaben zum Tier', 'intro' => '', 'fields' => [
                ['key' => 'kastration', 'type' => 'text', 'label' => 'Kastrationsdatum / -alter (falls bekannt)', 'required' => false],
                ['key' => 'gewicht', 'type' => 'number', 'label' => 'Aktuelles Gewicht (ca. in kg)', 'required' => false],
                ['key' => 'versicherung', 'type' => 'radio', 'label' => 'Besteht eine Tierkranken- oder OP-Versicherung?', 'options' => ['Nein', 'Ja'],
                 'help' => 'Bitte klären Sie vorab, ob physiotherapeutische Leistungen übernommen werden.'],
                ['key' => 'versicherung_name', 'type' => 'text', 'label' => 'Falls ja: bei welcher Versicherung?', 'required' => false],
            ]],
            ['title' => 'Herkunft und Auslandsaufenthalte', 'intro' => '', 'fields' => [
                ['key' => 'herkunft', 'type' => 'radio', 'label' => 'Woher stammt Ihr Tier?', 'options' => [
                    'Züchter (Inland)', 'Züchter (Ausland)', 'Tierschutz / Tierheim (Inland)', 'Auslandstierschutz'], 'other' => true],
                ['key' => 'herkunft_land', 'type' => 'text', 'label' => 'Falls Ausland: aus welchem Land stammt das Tier?', 'required' => false],
                ['key' => 'in_deutschland_seit', 'type' => 'text', 'label' => 'Seit wann lebt das Tier in Deutschland?', 'required' => false],
                ['key' => 'mittelmeer_test', 'type' => 'radio', 'label' => 'Wurde ein Test auf Mittelmeer- / Reisekrankheiten durchgeführt?', 'options' => [
                    'Ja, ohne Befund (negativ)', 'Ja, mit Befund (positiv)', 'Nein / Unbekannt']],
                ['key' => 'mittelmeer_befund', 'type' => 'text', 'label' => 'Falls positiv: auf welche Erkrankung?', 'required' => false],
                ['key' => 'ausland_urlaub', 'type' => 'radio', 'label' => 'War Ihr Tier (auch als Urlaubsbegleitung) schon einmal im Ausland?', 'options' => ['Nein', 'Ja']],
                ['key' => 'ausland_laender', 'type' => 'text', 'label' => 'Falls ja: in welchen Ländern?', 'required' => false],
            ]],
            ['title' => 'Vorstellungsgrund & aktuelle Beschwerden', 'intro' => '', 'fields' => [
                ['key' => 'hauptgrund', 'type' => 'textarea', 'label' => 'Was ist der Hauptgrund für Ihren Besuch bei uns? (Bitte beschreiben Sie kurz Ihr Anliegen)', 'required' => true, 'maps_to' => 'reason'],
                ['key' => 'seit_wann', 'type' => 'text', 'label' => 'Seit wann bestehen die Beschwerden bzw. wann fand eine eventuelle OP statt?', 'required' => false],
                ['key' => 'symptome', 'type' => 'checkboxes', 'label' => 'Welche Symptome oder Veränderungen fallen Ihnen im Alltag auf? (Mehrfachauswahl möglich)', 'options' => [
                    'Lahmheit / Humpeln', 'Anlaufschwierigkeiten (z. B. steifes Aufstehen nach dem Liegen)', 'Probleme beim Treppensteigen oder Ins-Auto-Springen',
                    'Verkürzte Spaziergänge / schnelle Ermüdung', 'Schmerzäußerungen (Winseln, Wegzucken bei Berührung, Hecheln in Ruhe)',
                    'Veränderte Körperhaltung (z. B. aufgezogener Rücken, schiefes Sitzen)', 'Schleifen der Pfoten / abgenutzte Krallen',
                    'Nachsorge nach Operation (Rehabilitation)', 'Prävention / Wellness / Muskelaufbau (z. B. Sporthunde, Senioren)'], 'other' => true],
                ['key' => 'lahmheit_bein', 'type' => 'text', 'label' => 'Bei Lahmheit: welches Bein?', 'required' => false],
                ['key' => 'verstaerkt', 'type' => 'checkboxes', 'label' => 'Wann treten die Beschwerden verstärkt auf?', 'options' => [
                    'Nach Ruhephasen', 'Nach starker Belastung / langem Toben', 'Bei nasskaltem Wetter', 'Dauerhaft / gleichbleibend', 'Unregelmäßig / schubweise']],
            ]],
            ['title' => 'Medizinische Vorgeschichte & Tierärztliche Betreuung', 'intro' => '', 'fields' => [
                ['key' => 'tierarzt', 'type' => 'text', 'label' => 'Haustierarzt / behandelnde Tierklinik (Name & Ort)', 'required' => false],
                ['key' => 'diagnose_vorhanden', 'type' => 'radio', 'label' => 'Liegt bereits eine tierärztliche Diagnose vor?', 'options' => ['Nein', 'Ja']],
                ['key' => 'diagnosen', 'type' => 'textarea', 'label' => 'Falls ja: folgende Diagnose(n)', 'required' => false,
                 'help' => 'Röntgenbilder, MRT-/CT-Befunde, OP-Berichte oder Laborwerte senden Sie uns bitte vorab per E-Mail oder bringen Sie zum Termin mit.'],
                ['key' => 'operationen', 'type' => 'textarea', 'label' => 'Bisherige Operationen oder schwere Unfälle (mit ca. Jahreszahl)', 'required' => false],
                ['key' => 'vorerkrankungen', 'type' => 'checkboxes', 'label' => 'Bekannte Vorerkrankungen / chronische Leiden (Mehrfachauswahl möglich)', 'options' => [
                    'Keine bekannt', 'Arthrose / Spondylose / HD / ED', 'Bandscheibenvorfall / neurologische Ausfälle', 'Herz-Kreislauf-Erkrankungen', 'Epilepsie',
                    'Schilddrüsenerkrankung (z. B. Unterfunktion)', 'Organerkrankungen (Leber, Niere, Magen-Darm)', 'Allergien / Unverträglichkeiten', 'Tumorerkrankungen'], 'other' => true],
                ['key' => 'vorerkrankungen_details', 'type' => 'text', 'label' => 'Details zu Allergien / Tumorerkrankungen (Welche? Wo / wann?)', 'required' => false],
            ]],
            ['title' => 'Medikamente & Futterzusätze', 'intro' => '', 'fields' => [
                ['key' => 'medikamente', 'type' => 'radio', 'label' => 'Bekommt Ihr Tier aktuell Medikamente (Dauertherapie oder akut)?', 'options' => ['Nein', 'Ja']],
                ['key' => 'medikamente_details', 'type' => 'textarea', 'label' => 'Falls ja: Name, Dosierung und seit wann (z. B. Schmerzmittel, Herzmedikamente, Schilddrüsentabletten)', 'required' => false],
                ['key' => 'zusaetze', 'type' => 'radio', 'label' => 'Bekommt Ihr Tier Nahrungsergänzungsmittel (z. B. Grünlippmuschel, Kollagen, CBD, Teufelskralle)?', 'options' => ['Nein', 'Ja']],
                ['key' => 'zusaetze_details', 'type' => 'text', 'label' => 'Falls ja: welche?', 'required' => false],
            ]],
            ['title' => 'Alltag, Haltung & Vorbereitung auf den Termin', 'intro' => '', 'fields' => [
                ['key' => 'wohnsituation', 'type' => 'checkboxes', 'label' => 'Wie ist die Wohnsituation?', 'options' => [
                    'Ebenerdig / Aufzug vorhanden', 'Treppen im Haus / in der Wohnung', 'Glatte Böden (Fliesen, Parkett, Laminat) vorhanden']],
                ['key' => 'treppen_anzahl', 'type' => 'text', 'label' => 'Falls Treppen: Anzahl der Stufen / Stockwerke', 'required' => false],
                ['key' => 'bewegung', 'type' => 'textarea', 'label' => 'Wie sieht das aktuelle Bewegungsprogramm aus? (Anzahl & Dauer der Spaziergänge, Hundesport, Toben mit Artgenossen)', 'required' => false],
                ['key' => 'umgang', 'type' => 'checkboxes', 'label' => 'Gibt es im Umgang mit Ihrem Tier etwas Besonderes zu beachten? (Mehrfachauswahl möglich)', 'options' => [
                    'Sehr ängstlich / schreckhaft bei fremden Menschen', 'Mag bestimmte Körperregionen nicht berührt bekommen', 'Futterneid / Allergien gegen bestimmte Leckerlis',
                    'Maulkorb gewöhnt / notwendig bei Untersuchung', 'Unverträglich mit anderen Hunden (wichtig für die Terminplanung)'], 'other' => true,
                 'help' => 'Bei starken Schmerzen kann auch der liebste Hund schnappen – das ist völlig normal und kein Makel.'],
                ['key' => 'umgang_koerperregion', 'type' => 'text', 'label' => 'Falls Körperregionen: welche?', 'required' => false],
                ['key' => 'leckerlis', 'type' => 'radio', 'label' => 'Darf ich beim Termin Leckerlis geben?', 'options' => ['Ja', 'Nein, ich bringe eigene mit']],
            ]],
            ['title' => 'Hinweise für einen optimalen Behandlungsablauf', 'intro' =>
                "Wohlfühlfaktor: Bringen Sie gerne die eigene Hundedecke oder etwas Vertrautes von zu Hause mit – der bekannte Geruch hilft Ihrem Tier, sich schneller zu entspannen.\n\n"
                . "Vor dem Termin: Eine kurze, ruhige Aufwärmrunde ist ideal, damit Ihr Tier sich noch einmal lösen kann. Bitte verzichten Sie direkt vor dem Termin auf lange Spaziergänge bei Regen, Schnee oder Matsch: "
                . "Nasses Fell kühlt die Muskulatur aus und erschwert das Lösen von Verspannungen, Nässe und Sand sind außerdem schädlich für die Therapiegeräte.\n\n"
                . "Bei nasskaltem Wetter: Bitte bringen Sie ein Handtuch zum Abtrocknen und – falls vorhanden – einen wärmenden Mantel mit.", 'fields' => []],
            ['title' => 'Einverständnis', 'intro' => 'Termine, Ausfallregelung und Datenschutz bestätigen Sie im letzten Schritt.', 'fields' => [
                ['key' => 'schweigepflicht', 'type' => 'checkbox', 'label' => 'Schweigepflichtentbindung (optional): Ich bin damit einverstanden, dass sich die Praxis bei Bedarf mit meinem behandelnden Tierarzt / meiner Tierklinik über Befunde und den Therapieverlauf austauscht.', 'required' => false],
            ]],
        ]];
    }

    /**
     * Prüft und bereinigt ein (vom Builder gesendetes) Schema. Wirft \InvalidArgumentException bei Unbrauchbarem.
     * @param mixed $raw dekodiertes JSON
     */
    public static function sanitizeSchema(mixed $raw): array
    {
        if (!is_array($raw) || !isset($raw['sections']) || !is_array($raw['sections'])) {
            throw new \InvalidArgumentException('Der Bogen ist leer.');
        }
        $clean = ['sections' => []];
        $usedKeys = [];
        $fieldCount = 0;
        foreach (array_slice($raw['sections'], 0, 25) as $sec) {
            if (!is_array($sec)) { continue; }
            $fields = [];
            foreach (array_slice((array)($sec['fields'] ?? []), 0, 60) as $f) {
                if (!is_array($f)) { continue; }
                $type  = (string)($f['type'] ?? 'text');
                $label = trim(mb_substr(strip_tags((string)($f['label'] ?? '')), 0, 400));
                if (!in_array($type, self::FIELD_TYPES, true) || $label === '') { continue; }
                $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($f['key'] ?? ''))) ?? '';
                if ($key === '' || strlen($key) > 40) { $key = 'f' . (++$fieldCount) . '_' . substr(md5($label), 0, 6); }
                while (isset($usedKeys[$key])) { $key .= 'x'; }
                $usedKeys[$key] = true;
                $opts = [];
                if (in_array($type, ['select', 'radio', 'checkboxes'], true)) {
                    foreach ((array)($f['options'] ?? []) as $o) {
                        $o = trim(mb_substr(strip_tags((string)$o), 0, 200));
                        if ($o !== '' && !in_array($o, $opts, true)) { $opts[] = $o; }
                    }
                    $opts = array_slice($opts, 0, 40);
                    if (!$opts) { continue; }
                }
                $row = [
                    'key' => $key, 'type' => $type, 'label' => $label,
                    'help' => trim(mb_substr(strip_tags((string)($f['help'] ?? '')), 0, 400)),
                    'required' => !empty($f['required']),
                ];
                if ($opts) { $row['options'] = $opts; }
                if (!empty($f['other']) && in_array($type, ['radio', 'checkboxes'], true)) { $row['other'] = true; }
                if (($f['maps_to'] ?? '') === 'reason' && $type === 'textarea') { $row['maps_to'] = 'reason'; }
                $fields[] = $row;
            }
            $title = trim(mb_substr(strip_tags((string)($sec['title'] ?? '')), 0, 150));
            $intro = trim(mb_substr(strip_tags((string)($sec['intro'] ?? '')), 0, 2000));
            if ($title === '' && !$fields && $intro === '') { continue; }
            $clean['sections'][] = ['title' => $title, 'intro' => $intro, 'fields' => $fields];
        }
        $n = 0; foreach ($clean['sections'] as $s) { $n += count($s['fields']); }
        if ($n === 0) { throw new \InvalidArgumentException('Bitte mindestens eine Frage hinzufügen.'); }
        /* höchstens EIN Feld darf den Anlass („Warum kommen Sie?") abbilden */
        $seen = false;
        foreach ($clean['sections'] as &$s) { foreach ($s['fields'] as &$f) { if (!empty($f['maps_to'])) { if ($seen) { unset($f['maps_to']); } $seen = true; } } unset($f); }
        unset($s);
        return $clean;
    }
}
