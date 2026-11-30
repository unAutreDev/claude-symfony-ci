<?php

/**
 * symfony-ci : détection de l'environnement d'un projet Symfony.
 *
 * Usage : php detect.php [dossier-projet] [--write]
 *
 * Affiche un JSON décrivant : versions PHP (contrainte, minimum, locale),
 * version Symfony, composants utiles à la CI (Doctrine, Twig, BrowserKit...),
 * outils du catalogue déjà présents, conflits, workflows GitHub existants.
 * Avec --write, crée ou met à jour .symfony-ci.json à la racine du projet
 * (en conservant les choix déjà enregistrés par l'utilisateur).
 */

declare(strict_types=1);

const SFCI_JSON_OUTPUT = true;

require __DIR__ . '/lib.php';

$args = array_slice($argv, 1);
$write = in_array('--write', $args, true);
$args = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '--')));
$projectDir = rtrim($args[0] ?? (string) getcwd(), '/');

$result = detectProject($projectDir, loadRegistry());
if ($write) {
    $result['configCreated'] = writeInitialConfig($projectDir, $result);
    $result['configWritten'] = CONFIG_FILE;
}

echo json_encode($result, JSON_FLAGS) . PHP_EOL;
