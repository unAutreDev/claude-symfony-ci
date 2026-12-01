<?php

/**
 * symfony-ci : lance les outils actifs du projet (ceux de .symfony-ci.json).
 *
 * Usage : php check.php [--fast | --all | --pre-commit | --tools=a,b] [--fix] [--project=DIR]
 *
 *   --all          tous les outils actifs (défaut)
 *   --fast         uniquement les outils rapides (speed = fast)
 *   --pre-commit   la sélection de preCommit.tools dans .symfony-ci.json ("fast", "all" ou liste d'ids) ;
 *                  ne fait rien si preCommit.enabled vaut false
 *   --tools=a,b    uniquement ces outils
 *   --fix          lance les commandes de correction (run.fix) au lieu des vérifications
 *
 * Code de sortie : 0 si tout passe, 1 si un outil bloquant échoue, 2 en cas d'erreur d'usage.
 * Les outils non bloquants (rapports : PhpMetrics, churn) n'influencent pas le code de sortie.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

$options = ['mode' => 'all', 'fix' => false, 'tools' => [], 'project' => (string) getcwd()];
foreach (array_slice($argv, 1) as $arg) {
    if (in_array($arg, ['--all', '--fast', '--pre-commit'], true)) {
        $options['mode'] = substr($arg, 2);
    } elseif ($arg === '--fix') {
        $options['fix'] = true;
    } elseif (str_starts_with($arg, '--tools=')) {
        $options['mode'] = 'list';
        $options['tools'] = array_values(array_filter(explode(',', substr($arg, 8))));
    } elseif (str_starts_with($arg, '--project=')) {
        $options['project'] = substr($arg, 10);
    } else {
        fwrite(STDERR, "Argument inconnu : {$arg}\n");
        exit(2);
    }
}
$projectDir = rtrim((string) (realpath($options['project']) ?: $options['project']), '/');

$registry = loadRegistry();
$config = loadConfig($projectDir);
if ($config === null) {
    fwrite(STDERR, "Pas de " . CONFIG_FILE . " dans {$projectDir} : lance d'abord /symfony-ci init.\n");
    exit(2);
}
$active = activeTools($config);

// Sélection des outils
$selection = $active;
if ($options['mode'] === 'pre-commit') {
    $pre = $config['preCommit'] ?? ['enabled' => true, 'tools' => 'fast'];
    if (($pre['enabled'] ?? true) === false) {
        echo "Contrôle avant commit désactivé (preCommit.enabled = false).\n";
        exit(0);
    }
    $mode = $pre['tools'] ?? 'fast';
    if (is_array($mode)) {
        $selection = array_values(array_intersect($active, $mode));
    } elseif ($mode === 'fast') {
        $options['mode'] = 'fast';
    }
}
if ($options['mode'] === 'fast') {
    $selection = array_values(array_filter($active, static fn (string $id): bool => ($registry['tools'][$id]['speed'] ?? 'slow') === 'fast'
        && ($registry['tools'][$id]['preCommit'] ?? true) !== false));
} elseif ($options['mode'] === 'list') {
    foreach ($options['tools'] as $id) {
        if (!in_array($id, $active, true)) {
            fwrite(STDERR, "{$id} n'est pas actif dans ce projet. Actifs : " . implode(', ', $active) . "\n");
            exit(2);
        }
    }
    $selection = $options['tools'];
}

$detection = detectProject($projectDir, $registry);
$ctx = buildContext($projectDir, $detection['features'], $config, $active);
$kind = $options['fix'] ? 'fix' : 'check';
$coverageDriver = extension_loaded('pcov') || extension_loaded('xdebug');

$results = [];
chdir($projectDir);
foreach ($selection as $id) {
    $tool = $registry['tools'][$id] ?? null;
    if ($tool === null) {
        $results[] = [$id, 'ignoré', 'outil inconnu du catalogue'];
        continue;
    }
    $commands = toolCommands($registry, $id, $kind, $ctx);
    if ($commands === []) {
        if (!$options['fix'] && $options['mode'] === 'list') {
            $results[] = [$id, 'ignoré', 'lancé par un autre outil (ex. ParaTest)'];
        }
        continue;
    }
    if (!$options['fix'] && ($tool['ci']['coverage'] ?? false) && !$coverageDriver) {
        $results[] = [$id, 'ignoré', 'pas de pilote de couverture (pcov ou xdebug) en local ; lancé en CI'];
        continue;
    }
    $blocking = $tool['ci']['blocking'] ?? true;
    $status = 'ok';
    foreach ($commands as $cmd) {
        echo "\n▶ [{$id}] {$cmd}\n";
        passthru($cmd, $code);
        if ($code !== 0) {
            $status = $blocking ? 'ÉCHEC' : 'avertissement';
            break;
        }
    }
    $results[] = [$id, $status, $status === 'ok' ? '' : "commande en échec : {$cmd}"];
}

echo "\n── Résultat" . ($options['fix'] ? ' (corrections)' : '') . " ──\n";
$failed = [];
foreach ($results as [$id, $status, $detail]) {
    printf("  %-26s %-14s %s\n", $id, $status, $detail);
    if ($status === 'ÉCHEC') {
        $failed[] = $id;
    }
}
if ($results === []) {
    echo "  Aucun outil à lancer.\n";
}
if ($failed !== []) {
    $fixable = array_values(array_filter($failed, static fn (string $id): bool => !empty($registry['tools'][$id]['run']['fix'])));
    echo "\nÉchec : " . implode(', ', $failed) . ".";
    if ($fixable !== [] && !$options['fix']) {
        echo ' Correction automatique possible pour : ' . implode(', ', $fixable) . ' (/symfony-ci check --fix).';
    }
    echo "\n";
    exit(1);
}
echo "\nTout est vert.\n";
exit(0);
