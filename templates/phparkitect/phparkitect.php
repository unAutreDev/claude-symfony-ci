<?php

declare(strict_types=1);

// Généré par symfony-ci. Ajoute tes règles : https://github.com/phparkitect/arkitect

use Arkitect\ClassSet;
use Arkitect\CLI\Config;
use Arkitect\Expression\ForClasses\HaveNameMatching;
use Arkitect\Expression\ForClasses\NotDependsOnTheseNamespaces;
use Arkitect\Expression\ForClasses\ResideInOneOfTheseNamespaces;
use Arkitect\Rules\Rule;

return static function (Config $config): void {
    $classSet = ClassSet::fromDir(__DIR__.'/src');

    $rules = [];

    $rules[] = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespaces('App\Controller'))
        ->should(new HaveNameMatching('*Controller'))
        ->because('les contrôleurs sont suffixés par Controller');

    $rules[] = Rule::allClasses()
        ->that(new ResideInOneOfTheseNamespaces('App\Entity'))
        ->should(new NotDependsOnTheseNamespaces(['App\Controller', 'App\Service']))
        ->because('les entités ne dépendent pas des couches supérieures');

    $config->add($classSet, ...$rules);
};
