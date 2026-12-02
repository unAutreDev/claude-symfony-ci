<?php

declare(strict_types=1);

// Généré par symfony-ci. https://getrector.com/documentation

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/src',
{{#if dir:tests}}        __DIR__.'/tests',
{{/if}}    ])
    // Fichier de la recette Symfony de PHPUnit, recréé par Flex à chaque réinstallation
    ->withSkip([__DIR__.'/tests/bootstrap.php'])
    ->withPhpSets()
    ->withComposerBased(symfony: true, doctrine: true, phpunit: true, twig: true)
    ->withPreparedSets(deadCode: true, codeQuality: true, typeDeclarations: true)
;
