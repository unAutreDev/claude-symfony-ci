<?php

declare(strict_types=1);

/*
 * Généré par symfony-ci. https://pestphp.com/docs/configuring-tests
 *
 * Les tests de tests/Feature étendent WebTestCase (client HTTP, conteneur de services) ;
 * les autres tests utilisent le TestCase de PHPUnit par défaut.
 */

pest()->extend(Symfony\Bundle\FrameworkBundle\Test\WebTestCase::class)->in('Feature');
