<?php

declare(strict_types=1);

/**
 * Prüfadresse für das automatische Einspielen (GitHub Actions → Hostinger).
 * Liefert, welcher Git-Commit live läuft. Enthält keine Praxis- oder Zugangsdaten
 * und lädt bewusst NICHT das Framework (funktioniert auch, wenn die App selbst einen Fehler hat).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex');

function healthz_commit(string $gitDir): ?string
{
    $head = @file_get_contents($gitDir . '/HEAD');
    if ($head === false) {
        return null;
    }
    $head = trim($head);
    if (preg_match('/^[0-9a-f]{40}$/', $head)) {
        return $head;
    }
    if (!str_starts_with($head, 'ref: ')) {
        return null;
    }
    $ref = substr($head, 5);
    if (!preg_match('#^refs/[A-Za-z0-9._/-]+$#', $ref)) {
        return null;
    }
    $loose = @file_get_contents($gitDir . '/' . $ref);
    if ($loose !== false && preg_match('/^[0-9a-f]{40}/', trim($loose), $m)) {
        return $m[0];
    }
    $packed = @file($gitDir . '/packed-refs', FILE_IGNORE_NEW_LINES) ?: [];
    foreach ($packed as $line) {
        if (preg_match('/^([0-9a-f]{40}) ' . preg_quote($ref, '/') . '$/', $line, $m)) {
            return $m[1];
        }
    }
    return null;
}

$commit = healthz_commit(dirname(__DIR__) . '/.git');

echo json_encode([
    'ok'     => $commit !== null,
    'commit' => $commit,
    'php'    => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    'time'   => gmdate('c'),
], JSON_UNESCAPED_SLASHES);
