<?php

/**
 * symfony-ci : génère le workflow GitHub Actions et règle le contrôle avant commit.
 *
 * Usage :
 *   php workflow.php [--database=postgresql|mysql|mariadb|sqlite|none] [--branches=main,develop]
 *                    [--php=8.2,8.3] [--force] [--dry-run] [--project=DIR]
 *   php workflow.php --pre-commit=on|off|fast|all|outil1,outil2 [--project=DIR]
 *   php workflow.php --composer-scripts=on|off [--project=DIR]
 *
 * --database    base de données des tests fonctionnels (WebTestCase) en CI ; « none » pour aucune
 * --branches    branches dont les push déclenchent la CI (les pull requests la déclenchent toujours)
 * --php         versions de PHP de la matrice de tests
 * --force       régénère même si le fichier a été modifié à la main
 * --dry-run     affiche le workflow sans l'écrire
 * --pre-commit  active/désactive le contrôle avant commit, ou choisit ses outils
 * --composer-scripts  active/désactive les scripts « composer ci », « ci:fast », « ci:fix », « ci:<outil> »
 *               (sans l'option, ils sont mis à jour en même temps que le workflow)
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

$opts = ['project' => (string) getcwd(), 'force' => false, 'dry-run' => false];
foreach (array_slice($argv, 1) as $arg) {
    if (!preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m) || !in_array($m[1], ['project', 'force', 'dry-run', 'database', 'branches', 'php', 'pre-commit', 'composer-scripts'], true)) {
        fail("Argument inconnu : {$arg}");
    }
    $opts[$m[1]] = $m[2] ?? true;
}
$projectDir = rtrim((string) (realpath($opts['project']) ?: $opts['project']), '/');
$registry = loadRegistry();
$config = loadConfig($projectDir);
if ($config === null) {
    fail('Pas de ' . CONFIG_FILE . " dans {$projectDir} : lance d'abord /symfony-ci init.");
}

$list = static fn (string $v): array => array_values(array_filter(array_map('trim', explode(',', $v))));

if (isset($opts['pre-commit'])) {
    $value = (string) $opts['pre-commit'];
    $pre = $config['preCommit'] ?? ['enabled' => true, 'tools' => 'fast'];
    if ($value === 'on' || $value === 'off') {
        $pre['enabled'] = $value === 'on';
    } elseif ($value === 'fast' || $value === 'all') {
        $pre = ['enabled' => true, 'tools' => $value];
    } else {
        $ids = $list($value);
        $unknown = array_diff($ids, activeTools($config));
        if ($unknown !== []) {
            fail('Outils non actifs : ' . implode(', ', $unknown));
        }
        $pre = ['enabled' => true, 'tools' => $ids];
    }
    $config['preCommit'] = $pre;
    saveConfig($projectDir, $config);
    echo 'Contrôle avant commit : ' . ($pre['enabled'] ? 'actif, outils = ' . (is_array($pre['tools']) ? implode(', ', $pre['tools']) : $pre['tools']) : 'désactivé') . "\n";
    exit(0);
}

if (isset($opts['composer-scripts'])) {
    $value = (string) $opts['composer-scripts'];
    if ($value !== 'on' && $value !== 'off') {
        fail('--composer-scripts attend on ou off.');
    }
    $config['composerScripts']['enabled'] = $value === 'on';
    $config['composerScripts']['managed'] ??= [];
}
if (isset($opts['database'])) {
    $db = (string) $opts['database'];
    if ($db !== 'none' && !isset(CI_DATABASES[$db])) {
        fail('Base inconnue : ' . $db . '. Choix : ' . implode(', ', array_keys(CI_DATABASES)) . ', none');
    }
    $config['ci']['database'] = $db === 'none' ? null : $db;
}
if (isset($opts['branches'])) {
    $config['ci']['branches'] = $list((string) $opts['branches']);
}
if (isset($opts['php'])) {
    $config['php']['matrix'] = $list((string) $opts['php']);
}

$detection = detectProject($projectDir, $registry);
$features = $detection['features'];
if ($opts['dry-run']) {
    echo generateWorkflow($registry, $config, buildContext($projectDir, $features, $config, activeTools($config)));
    exit(0);
}
[$status, $message] = writeWorkflow($projectDir, $registry, $config, $features, (bool) $opts['force']);
[$scriptsChanged, $scriptMessages] = syncComposerScripts($projectDir, $registry, $config, $features);
saveConfig($projectDir, $config);
echo $message . "\n";
foreach ($scriptMessages as $line) {
    echo ucfirst($line) . "\n";
}
if ($scriptsChanged && in_array('composer-normalize', activeTools($config), true)) {
    passthru('cd ' . escapeshellarg($projectDir) . ' && composer normalize -n');
}
$floor = lockedPhpFloor($projectDir);
if ($floor !== null && version_compare($floor, (string) ($config['php']['min'] ?? '0'), '>')) {
    echo "Note : composer.lock exige PHP {$floor} (plus récent que le minimum de composer.json) : la CI démarre à {$floor}.\n";
}
$db = ciDatabase($config, $features);
echo 'Tests fonctionnels en CI : ' . ($db !== null ? "base {$db}" : 'sans base de données') . "\n";
exit($status === 'refused' ? 1 : 0);
