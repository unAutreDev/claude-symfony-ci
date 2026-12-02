<?php

declare(strict_types=1);

// Généré par symfony-ci. Les composants Symfony, les packs et Doctrine sont souvent utilisés
// uniquement via la configuration (bundles, YAML, attributs) : ils sont ignorés ici pour que
// composer-unused se concentre sur les bibliothèques tierces réellement importées dans le code.

use ComposerUnused\ComposerUnused\Configuration\Configuration;
use ComposerUnused\ComposerUnused\Configuration\PatternFilter;

return static function (Configuration $config): Configuration {
    $patterns = [
        '/^ext-/',
        '/^symfony\//',
        '/^(doctrine\/(orm|doctrine-bundle|doctrine-migrations-bundle)|twig\/(extra-bundle|twig))$/',
        '/^(phpdocumentor\/reflection-docblock|phpstan\/phpdoc-parser)$/',
    ];
    // Un filtre qui ne correspond à aucun paquet est signalé comme « zombie » et fait échouer
    // composer-unused : on n'ajoute que ceux qui servent dans ce projet.
    $composer = json_decode((string) file_get_contents(__DIR__.'/composer.json'), true);
    $required = array_keys(is_array($composer) ? $composer['require'] ?? [] : []);
    foreach ($patterns as $pattern) {
        if ([] !== preg_grep($pattern, $required)) {
            $config->addPatternFilter(PatternFilter::fromString($pattern));
        }
    }

    return $config;
};
