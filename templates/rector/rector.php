<?php

declare(strict_types=1);

// Généré par symfony-ci. https://getrector.com/documentation

use Rector\Config\RectorConfig;

return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/src',
{{#if dir:tests}}        __DIR__.'/tests',
{{/if}}    ])
    ->withPhpSets()
    ->withComposerBased(symfony: true, doctrine: true, phpunit: true, twig: true)
    ->withPreparedSets(deadCode: true, codeQuality: true, typeDeclarations: true)
;
