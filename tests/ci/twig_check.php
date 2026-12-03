<?php

declare(strict_types=1);

/**
 * Kompiliert (parst) alle Twig-Vorlagen: Praxis-App, Plugins, Theme-Layouts, SaaS-Plattform.
 * Findet Syntaxfehler, bevor sie live eine ganze Seite lahmlegen.
 * Unbekannte Funktionen/Filter/Tags (die erst zur Laufzeit registriert werden) werden toleriert.
 * Aufruf: php tests/ci/twig_check.php
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$loader = new \Twig\Loader\ArrayLoader([]);
$twig   = new \Twig\Environment($loader);
$twig->registerUndefinedFunctionCallback(fn(string $n) => new \Twig\TwigFunction($n, fn() => ''));
$twig->registerUndefinedFilterCallback(fn(string $n) => new \Twig\TwigFilter($n, fn($v) => $v));
$twig->registerUndefinedTestCallback(fn(string $n) => new \Twig\TwigTest($n, fn() => true));
$twig->registerUndefinedTokenParserCallback(fn(string $n) => null);

$dirs = [
    $root . '/templates',
    $root . '/plugins',
    $root . '/storage/themes',
    $root . '/saas-platform/templates',
];

$files = [];
foreach ($dirs as $dir) {
    if (!is_dir($dir)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.twig') && !str_contains($f->getPathname(), '/vendor/')) {
            $files[] = $f->getPathname();
        }
    }
}
sort($files);

$errors = [];
foreach ($files as $file) {
    $rel = substr($file, strlen($root) + 1);
    try {
        $twig->parse($twig->tokenize(new \Twig\Source((string)file_get_contents($file), $rel, $file)));
    } catch (\Twig\Error\SyntaxError $e) {
        $errors[] = $rel . ':' . $e->getTemplateLine() . ' → ' . $e->getRawMessage();
    }
}

echo count($files) . " Twig-Vorlagen geprüft\n";
if ($errors) {
    echo count($errors) . " mit Syntaxfehler:\n  " . implode("\n  ", $errors) . "\n";
    exit(1);
}
echo "keine Syntaxfehler\n";
