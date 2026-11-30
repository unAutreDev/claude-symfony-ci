<?php

declare(strict_types=1);

// Généré par symfony-ci. Les composants Symfony, les packs et Doctrine sont souvent utilisés
// uniquement via la configuration (bundles, YAML, attributs) : ils sont ignorés ici pour que
// composer-unused se concentre sur les bibliothèques tierces réellement importées dans le code.

use ComposerUnused\ComposerUnused\Configuration\Configuration;
use ComposerUnused\ComposerUnused\Configuration\PatternFilter;

return static function (Configuration $config): Configuration {
    return $config
        ->addPatternFilter(PatternFilter::fromString('/^ext-/'))
        ->addPatternFilter(PatternFilter::fromString('/^symfony\//'))
        ->addPatternFilter(PatternFilter::fromString('/^(doctrine\/(orm|doctrine-bundle|doctrine-migrations-bundle)|twig\/(extra-bundle|twig))$/'))
        ->addPatternFilter(PatternFilter::fromString('/^(phpdocumentor\/reflection-docblock|phpstan\/phpdoc-parser)$/'))
    ;
};
