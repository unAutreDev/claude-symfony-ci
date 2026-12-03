<?php

/**
 * symfony-ci : ajout / retrait d'outils et application d'un préréglage.
 *
 * Usage :
 *   php manage.php add <outil>... [--replace] [--dry-run] [--project=DIR]
 *   php manage.php remove <outil>... [--cascade] [--dry-run] [--project=DIR]
 *   php manage.php preset <nom> [--choose=a,b] [--with=a,b] [--without=a,b] [--replace] [--dry-run] [--project=DIR]
 *
 * --dry-run   affiche le plan (commandes Composer, fichiers créés/supprimés) sans rien exécuter
 * --replace   retire d'abord les outils incompatibles déjà présents (ex. PHPUnit quand on ajoute Pest)
 * --cascade   retire aussi les outils qui dépendent de celui qu'on retire (ex. ParaTest avec PHPUnit)
 * --choose    pour les choix « au choix » d'un préréglage (ex. --choose=pest,phpcs)
 * --with      ajoute des outils au préréglage ; les outils incompatibles du préréglage sont écartés
 *             (ex. --with=mago écarte PHP-CS-Fixer/PHPCS et PHPStan)
 * --without   retire des outils du préréglage
 *
 * Variable d'environnement SYMFONY_CI_COMPOSER : commande Composer à utiliser (défaut : composer).
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

// --- Arguments ----------------------------------------------------------------
$options = ['dry-run' => false, 'replace' => false, 'cascade' => false, 'project' => (string) getcwd(),
    'choose' => [], 'with' => [], 'without' => []];
$positional = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        $name = $m[1];
        if (!array_key_exists($name, $options)) {
            fail("Option inconnue : --{$name}");
        }
        if (is_bool($options[$name])) {
            $options[$name] = true;
        } elseif (is_array($options[$name])) {
            $options[$name] = array_values(array_filter(array_map('trim', explode(',', $m[2] ?? ''))));
        } else {
            $options[$name] = $m[2] ?? '';
        }
    } else {
        $positional[] = $arg;
    }
}
$action = array_shift($positional);
if (!in_array($action, ['add', 'remove', 'preset'], true) || $positional === []) {
    fail("Usage : manage.php add|remove <outil>... | preset <nom>  (voir l'en-tête du script pour les options)");
}
$projectDir = rtrim((string) realpath($options['project']) ?: $options['project'], '/');

$registry = loadRegistry();
$tools = $registry['tools'];
$detection = detectProject($projectDir, $registry);
$config = loadConfig($projectDir);
if ($config === null) {
    writeInitialConfig($projectDir, $detection);
    $config = loadConfig($projectDir);
    if ($options['dry-run']) {
        // Une simulation n'écrit rien : la configuration initiale ne sert qu'au calcul du plan
        unlink($projectDir . '/' . CONFIG_FILE);
        out('Configuration initiale : ' . CONFIG_FILE . ' sera créé.');
    } else {
        out('Configuration initiale créée : ' . CONFIG_FILE);
    }
}
$features = $detection['features'];
$detected = (array) $detection['detectedTools'];
$composerJson = readJson($projectDir . '/composer.json') ?? [];
$directDeps = ($composerJson['require'] ?? []) + ($composerJson['require-dev'] ?? []);

// --- Helpers --------------------------------------------------------------------
function out(string $line = ''): void
{
    fwrite(STDOUT, $line . PHP_EOL);
}

/** Outils physiquement présents ou activés. */
function presentTools(array $config, array $detected): array
{
    $ids = array_keys($detected);
    foreach ($config['tools'] ?? [] as $id => $state) {
        if (($state['enabled'] ?? false) === true) {
            $ids[] = $id;
        }
    }

    return array_values(array_unique($ids));
}

/** Deux outils sont incompatibles : conflit déclaré ou même groupe exclusif. */
function incompatible(array $registry, string $a, string $b): bool
{
    if ($a === $b) {
        return false;
    }
    $tools = $registry['tools'];
    if (in_array($b, $tools[$a]['conflicts'] ?? [], true) || in_array($a, $tools[$b]['conflicts'] ?? [], true)) {
        return true;
    }
    $group = $tools[$a]['group'] ?? null;

    return $group !== null && $group === ($tools[$b]['group'] ?? null) && ($registry['groups'][$group]['exclusive'] ?? false);
}

/** Paquets Composer d'un outil (avec les paquets conditionnels applicables, ou tous si $all). */
function toolPackages(array $tool, array $ctx, bool $all = false): array
{
    $packages = $tool['install']['packages'] ?? $tool['packages'] ?? [];
    foreach ($tool['install']['conditionalPackages'] ?? [] as $cond => $extra) {
        if ($all || conditionHolds($cond, $ctx)) {
            $packages = array_merge($packages, $extra);
        }
    }

    return array_values(array_unique($packages));
}

/** Raison pour laquelle les prérequis d'un outil ne sont pas satisfaits (null si OK). */
function unmetRequirement(array $tool, array $features, array $finalTools): ?string
{
    foreach ($tool['requires']['features'] ?? [] as $feature) {
        if (empty($features[$feature])) {
            return "nécessite « {$feature} » dans le projet";
        }
    }
    foreach ($tool['requires']['tools'] ?? [] as $other) {
        if (!in_array($other, $finalTools, true)) {
            return "nécessite l'outil {$other}";
        }
    }
    $any = $tool['requires']['anyTools'] ?? [];
    if ($any !== [] && array_intersect($any, $finalTools) === []) {
        return 'nécessite un de ces outils : ' . implode(', ', $any);
    }

    return null;
}

function assertKnown(array $tools, array $ids): void
{
    foreach ($ids as $id) {
        if (!isset($tools[$id])) {
            fail("Outil inconnu : {$id}. Outils disponibles : " . implode(', ', array_keys($tools)));
        }
    }
}

function runCommand(string $cmd, string $projectDir): void
{
    out("  $ {$cmd}");
    $previous = getcwd();
    chdir($projectDir);
    passthru($cmd, $code);
    chdir((string) $previous);
    if ($code !== 0) {
        // Sans restauration, un échec pendant l'installation laisse les paquets dans composer.json : relancée,
        // la commande les prendrait pour des outils déjà présents et ne saurait plus les retirer.
        $restored = [];
        foreach ($GLOBALS['composerBackup'] ?? [] as $file => $content) {
            $path = $projectDir . '/' . $file;
            if ($content === null) {
                if (is_file($path)) {
                    unlink($path);
                    $restored[] = $file;
                }
            } elseif (!is_file($path) || file_get_contents($path) !== $content) {
                file_put_contents($path, $content);
                $restored[] = $file;
            }
        }
        fail("La commande a échoué (code {$code}) : {$cmd}. Arrêt : .symfony-ci.json n'a pas été modifié. "
            . ($restored !== []
                ? implode(' et ', $restored) . ' ont été restaurés ; lance « composer install » pour resynchroniser vendor/, '
                    . 'puis vérifie avec git status les fichiers ajoutés par des recettes Flex.'
                : 'composer.json et composer.lock sont inchangés.'));
    }
}

// --- Calcul du plan -------------------------------------------------------------
$present = presentTools($config, $detected);
$targets = [];     // outils à ajouter
$toRemove = [];    // outils à retirer
$notes = [];

if ($action === 'preset') {
    $presetName = $positional[0];
    $presets = $registry['presets'] ?? [];
    if (!isset($presets[$presetName])) {
        fail("Préréglage inconnu : {$presetName}. Disponibles : " . implode(', ', array_keys($presets)));
    }
    assertKnown($tools, array_merge($options['choose'], $options['with'], $options['without']));
    // Résolution de extends
    $chain = [];
    for ($p = $presetName; $p !== null; $p = $presets[$p]['extends'] ?? null) {
        array_unshift($chain, $p);
    }
    // Choix « au choix » : 1) --choose, 2) outil déjà présent, 3) premier dont les prérequis sont
    // satisfaits une fois les autres choix faits (ex. Infection avec PHPUnit, Pest Mutate avec Pest).
    $wanted = [];
    $deferred = [];
    foreach ($chain as $p) {
        foreach ($presets[$p]['tools'] as $entry) {
            if (!is_array($entry)) {
                $wanted[] = $entry;
                continue;
            }
            $pick = array_values(array_intersect($entry, $options['choose']))[0] ?? null;
            if ($pick !== null) {
                $wanted[] = $pick;
            } else {
                $deferred[] = $entry;
            }
        }
    }
    foreach ($deferred as $entry) {
        $provisional = array_merge($wanted, $present, $options['with']);
        $satisfiable = array_values(array_filter($entry,
            static fn (string $id): bool => unmetRequirement($tools[$id], $features, $provisional) === null));
        $wanted[] = array_values(array_intersect($satisfiable, $present))[0] ?? $satisfiable[0] ?? $entry[0];
    }
    foreach ($options['with'] as $id) {
        foreach ($wanted as $i => $w) {
            if (incompatible($registry, $id, $w)) {
                $notes[] = "{$w} écarté : remplacé par {$id}";
                unset($wanted[$i]);
            }
        }
        $wanted[] = $id;
    }
    $wanted = array_values(array_unique(array_diff($wanted, $options['without'])));
    // Un outil déjà présent prime sur un outil incompatible du préréglage (sauf --replace)
    if (!$options['replace']) {
        $explicit = array_merge($options['with'], $options['choose']);
        foreach ($wanted as $i => $w) {
            if (in_array($w, $explicit, true)) {
                continue; // demandé explicitement : l'incompatibilité sera signalée plus bas
            }
            foreach ($present as $p) {
                if (incompatible($registry, $w, $p) && !in_array($p, $wanted, true)) {
                    $notes[] = "{$w} écarté : {$p} est déjà en place (--replace pour le remplacer)";
                    unset($wanted[$i]);
                    break;
                }
            }
        }
        $wanted = array_values($wanted);
    }
    // Prérequis
    do {
        $changed = false;
        foreach ($wanted as $i => $w) {
            $reason = unmetRequirement($tools[$w], $features, array_unique(array_merge($wanted, $present)));
            if ($reason !== null) {
                $notes[] = "{$w} ignoré : {$reason}";
                unset($wanted[$i]);
                $changed = true;
            }
        }
        $wanted = array_values($wanted);
    } while ($changed);
    $targets = $wanted;
    $config['preset'] = $presetName;
    $action = 'add';
} elseif ($action === 'add') {
    assertKnown($tools, $positional);
    $targets = array_values(array_unique($positional));
}

if ($action === 'add') {
    foreach ($targets as $i => $id) {
        if (($config['tools'][$id]['enabled'] ?? false) === true) {
            $notes[] = "{$id} déjà actif";
            unset($targets[$i]);
        }
    }
    $targets = array_values($targets);
    // Incompatibilités entre outils demandés, puis avec l'existant
    foreach ($targets as $i => $a) {
        foreach (array_slice($targets, $i + 1) as $b) {
            if (incompatible($registry, $a, $b)) {
                fail("{$a} et {$b} sont incompatibles : choisis-en un seul.");
            }
        }
        foreach ($present as $p) {
            if (incompatible($registry, $a, $p) && !in_array($p, $targets, true)) {
                if (!$options['replace']) {
                    fail("{$a} est incompatible avec {$p}, déjà en place. Relance avec --replace pour retirer {$p} et installer {$a}.");
                }
                $toRemove[] = $p;
            }
        }
    }
    $toRemove = array_values(array_unique($toRemove));
    $finalTools = array_values(array_unique(array_merge(array_diff($present, $toRemove), $targets)));
    foreach ($targets as $id) {
        $reason = unmetRequirement($tools[$id], $features, $finalTools);
        if ($reason !== null) {
            fail("Impossible d'ajouter {$id} : {$reason}.");
        }
    }
} else { // remove
    assertKnown($tools, $positional);
    $toRemove = array_values(array_unique($positional));
    foreach ($toRemove as $id) {
        if (!in_array($id, $present, true) && !isset($config['tools'][$id])) {
            fail("{$id} n'est ni installé ni activé dans ce projet.");
        }
    }
}

// Dépendants des outils retirés (ParaTest -> PHPUnit, Infection -> PHPUnit ou Pest...)
do {
    $changed = false;
    $finalTools = array_values(array_unique(array_merge(array_diff($present, $toRemove), $targets)));
    foreach ($finalTools as $id) {
        if (in_array($id, $targets, true)) {
            continue;
        }
        $reason = unmetRequirement($tools[$id], $features, $finalTools);
        if ($reason !== null && array_intersect($toRemove, array_merge($tools[$id]['requires']['tools'] ?? [], $tools[$id]['requires']['anyTools'] ?? [])) !== []) {
            if (!$options['cascade']) {
                fail("Retirer " . implode(', ', $toRemove) . " casserait {$id} ({$reason}). Relance avec --cascade pour retirer aussi {$id}.");
            }
            $toRemove[] = $id;
            $changed = true;
        }
    }
} while ($changed);
$finalTools = array_values(array_unique(array_merge(array_diff($present, $toRemove), $targets)));

$ctx = buildContext($projectDir, $features, $config, $finalTools);

// Paquets encore nécessaires après l'opération (pour ne pas retirer un paquet partagé)
$stillNeeded = [];
foreach ($finalTools as $id) {
    $stillNeeded = array_merge($stillNeeded, toolPackages($tools[$id], $ctx, true));
}

// Retraits
$removePackages = [];
$deleteFiles = [];
$deleteDirs = [];
$keptFiles = [];
foreach ($toRemove as $id) {
    // Seuls le paquet de l'outil lui-même et ceux que le plugin a installés pour lui sont retirés
    // (jamais un paquet que le projet avait déjà, comme symfony/browser-kit).
    if (is_dir($projectDir . '/vendor-bin/' . $id)) {
        $deleteDirs[] = 'vendor-bin/' . $id;
    }
    $candidates = array_merge($tools[$id]['packages'] ?? [], $config['tools'][$id]['packages'] ?? []);
    foreach (array_unique($candidates) as $pkg) {
        if (isset($directDeps[$pkg]) && !in_array($pkg, $stillNeeded, true)) {
            $removePackages[] = $pkg;
        }
    }
    $created = $config['tools'][$id]['files'] ?? [];
    foreach ($created as $file => $hash) {
        $path = $projectDir . '/' . $file;
        if (is_file($path)) {
            if (sha1_file($path) === $hash) {
                $deleteFiles[] = $file;
            } else {
                $keptFiles[] = "{$file} (modifié depuis sa création)";
            }
        }
    }
    foreach ($tools[$id]['cacheFiles'] ?? [] as $file) {
        if (is_file($projectDir . '/' . $file)) {
            $deleteFiles[] = $file;
        }
    }
    $reusedByTargets = [];
    foreach ($targets as $t) {
        $reusedByTargets = array_merge($reusedByTargets, array_keys($tools[$t]['templates'] ?? []));
    }
    foreach ($tools[$id]['configFiles'] ?? [] as $file) {
        if (is_file($projectDir . '/' . $file) && !isset($created[$file]) && !in_array($file, $reusedByTargets, true)) {
            $keptFiles[] = "{$file} (non créé par le plugin)";
        }
    }
}
// Paquets à retirer avant l'installation (ex. phpunit/phpunit en direct avant Pest)
foreach ($targets as $id) {
    foreach ($tools[$id]['install']['removeFirst'] ?? [] as $pkg) {
        if (isset($directDeps[$pkg]) && !in_array($pkg, $removePackages, true)) {
            $removePackages[] = $pkg;
        }
    }
}
$removePackages = array_values(array_unique($removePackages));

// Ajouts
$requirePackages = [];
$allowPlugins = [];
$composerFlags = [];
$writeFiles = [];
$postInstall = [];
$patches = [];
$isolatedInstalls = [];
$toolFiles = [];
$toolTemplates = [];
$toolPackages = [];
foreach ($targets as $id) {
    $tool = $tools[$id];
    $pkgs = toolPackages($tool, $ctx);
    if ($tool['install']['isolated'] ?? false) {
        // Installé à part (bamarni/composer-bin-plugin, dossier vendor-bin/<outil>) pour éviter
        // les conflits de dépendances avec le projet. Les binaires restent dans vendor/bin.
        $isolatedInstalls[$id] = $pkgs;
        $toolPackages[$id] = [];
        $pkgs = [];
    } else {
        $toolPackages[$id] = $pkgs;
    }
    foreach ($pkgs as $pkg) {
        if (!isset($directDeps[$pkg]) || in_array($pkg, $removePackages, true)) {
            $requirePackages[] = $pkg;
        }
    }
    $allowPlugins = array_merge($allowPlugins, $tool['install']['allowPlugins'] ?? []);
    $composerFlags = array_merge($composerFlags, $tool['install']['composerFlags'] ?? []);
    $postInstall = array_merge($postInstall, $tool['install']['postInstall'] ?? []);
    foreach ($tool['install']['patches'] ?? [] as $patch) {
        foreach ($patch['files'] as $file) {
            $patches[] = ['file' => $file] + $patch;
        }
    }
    $hasConfig = false;
    foreach ($tool['configFiles'] ?? [] as $file) {
        if (is_file($projectDir . '/' . $file) && !in_array($file, $deleteFiles, true)) {
            $hasConfig = true;
        }
    }
    $toolFiles[$id] = [];
    $toolTemplates[$id] = [];
    if (!$hasConfig) {
        foreach ($tool['templates'] ?? [] as $dest => $source) {
            // Tous les modèles sont gardés : un fichier présent maintenant peut disparaître pendant
            // l'installation (désinstallation d'une recette Flex), l'inverse aussi. Tranché à l'exécution.
            $content = render((string) file_get_contents(__DIR__ . '/../templates/' . $source), $ctx);
            $toolTemplates[$id][$dest] = $content;
            if (is_file($projectDir . '/' . $dest) && !in_array($dest, $deleteFiles, true)) {
                continue;
            }
            $writeFiles[$dest] = $content;
        }
    }
}
// Fichiers générés par le plugin pour les outils restants, à régénérer si le contexte change
// (ex. infection.json5 et mago.toml quand on passe de PHPUnit à Pest), uniquement s'ils n'ont pas été modifiés.
$refreshFiles = [];
foreach (array_diff($finalTools, $targets) as $id) {
    foreach ($config['tools'][$id]['files'] ?? [] as $dest => $hash) {
        $path = $projectDir . '/' . $dest;
        $source = $tools[$id]['templates'][$dest] ?? null;
        if ($source === null || !is_file($path) || sha1_file($path) !== $hash) {
            continue;
        }
        $content = render((string) file_get_contents(__DIR__ . '/../templates/' . $source), $ctx);
        if (sha1($content) !== $hash) {
            $refreshFiles[$id][$dest] = $content;
        }
    }
}
if ($isolatedInstalls !== [] && !isset($directDeps['bamarni/composer-bin-plugin'])) {
    $requirePackages[] = 'bamarni/composer-bin-plugin';
    $allowPlugins[] = 'bamarni/composer-bin-plugin';
    $binPluginSetup = true;
}
$requirePackages = array_values(array_unique($requirePackages));
foreach ($toolPackages as $id => $pkgs) {
    $toolPackages[$id] = array_values(array_intersect($pkgs, $requirePackages)); // réellement installés par le plugin
}
$allowPlugins = array_values(array_unique($allowPlugins));
$composerFlags = array_values(array_unique($composerFlags));

// --- Affichage du plan ------------------------------------------------------------
$composer = getenv('SYMFONY_CI_COMPOSER') ?: 'composer';
$commands = [];
if ($removePackages !== []) {
    $commands[] = "{$composer} remove --dev -n " . implode(' ', array_map('escapeshellarg', $removePackages));
}
foreach ($allowPlugins as $plugin) {
    $commands[] = "{$composer} config --no-plugins allow-plugins." . escapeshellarg($plugin) . ' true';
}
if (!empty($binPluginSetup)) {
    foreach (['bin-links' => 'true', 'forward-command' => 'true', 'target-directory' => '\'"vendor-bin"\''] as $key => $value) {
        $commands[] = "{$composer} config --no-plugins --json extra.bamarni-bin.{$key} {$value}";
    }
}
if ($requirePackages !== []) {
    $commands[] = "{$composer} require --dev -n " . implode(' ', array_merge($composerFlags, array_map('escapeshellarg', $requirePackages)));
}
foreach ($isolatedInstalls as $id => $pkgs) {
    $commands[] = "{$composer} bin {$id} require --dev -n " . implode(' ', array_map('escapeshellarg', $pkgs));
}

out('Projet : ' . $projectDir);
out('Outils ajoutés : ' . ($targets ? implode(', ', $targets) : 'aucun'));
out('Outils retirés : ' . ($toRemove ? implode(', ', $toRemove) : 'aucun'));
foreach ($notes as $note) {
    out("  note : {$note}");
}
out('Commandes Composer :' . ($commands === [] ? ' aucune' : ''));
foreach ($commands as $c) {
    out("  $ {$c}");
}
if ($deleteFiles !== []) {
    out('Fichiers supprimés (créés par le plugin, non modifiés) : ' . implode(', ', $deleteFiles));
}
if ($deleteDirs !== []) {
    out('Dossiers supprimés (outils isolés) : ' . implode(', ', $deleteDirs));
}
if ($keptFiles !== []) {
    out('Fichiers conservés (à supprimer à la main si besoin) : ' . implode(', ', $keptFiles));
}
$gitignoreLine = '/vendor-bin/**/vendor/';
$gitignorePath = $projectDir . '/.gitignore';
$needsGitignore = $isolatedInstalls !== []
    && !str_contains(is_file($gitignorePath) ? (string) file_get_contents($gitignorePath) : '', $gitignoreLine);
if ($needsGitignore) {
    out("Ajout dans .gitignore : {$gitignoreLine}");
}
if ($writeFiles !== []) {
    out('Fichiers créés (sauf si une recette Flex les fournit) : ' . implode(', ', array_keys($writeFiles)));
}
foreach ($patches as $patch) {
    if (is_file($projectDir . '/' . $patch['file'])) {
        out("Fichier corrigé : {$patch['file']} ({$patch['reason']})");
    }
}
if ($refreshFiles !== []) {
    out('Fichiers régénérés (non modifiés depuis leur création) : ' . implode(', ', array_merge(...array_values(array_map('array_keys', $refreshFiles)))));
}
// Commandes à relancer après toute opération Composer tant que l'outil reste actif : « composer config »
// et « composer require » ajoutent des clés que composer-normalize trierait autrement.
$afterComposer = [];
if ($commands !== []) {
    foreach ($finalTools as $id) {
        $afterComposer = array_merge($afterComposer, $tools[$id]['install']['afterComposer'] ?? []);
    }
}
$afterComposer = array_values(array_diff(array_unique($afterComposer), $postInstall));
if ($postInstall !== [] || $afterComposer !== []) {
    out('Commandes après installation : ' . implode(' ; ', array_merge($postInstall, $afterComposer)));
}
if ($targets === [] && $toRemove === []) {
    out('Rien à faire.');
}

if ($options['dry-run']) {
    out();
    out('Workflow CI : ' . ($config['ci']['workflowFile'] ?? '.github/workflows/ci.yaml') . ' sera régénéré.');
    out('Scripts Composer : composer ci, ci:fast, ci:fix et ci:<outil> seront mis à jour dans composer.json.');
    out('(simulation : rien n\'a été exécuté)');
    exit(0);
}

// --- Exécution ------------------------------------------------------------------
out();
$composerBackup = [];
foreach (['composer.json', 'composer.lock'] as $file) {
    $path = $projectDir . '/' . $file;
    $composerBackup[$file] = is_file($path) ? (string) file_get_contents($path) : null;
}
foreach ($commands as $i => $c) {
    if ($i === 0 && $removePackages !== []) {
        runCommand($c, $projectDir);
        foreach ($deleteFiles as $file) {
            // La désinstallation d'une recette Flex a pu supprimer le fichier
            if (is_file($projectDir . '/' . $file)) {
                unlink($projectDir . '/' . $file);
            }
            out("  - supprimé {$file}");
        }
        $deleteFiles = [];
        continue;
    }
    runCommand($c, $projectDir);
}
foreach ($deleteFiles as $file) {
    if (is_file($projectDir . '/' . $file)) {
        unlink($projectDir . '/' . $file);
    }
    out("  - supprimé {$file}");
}
foreach ($keptFiles as $kept) {
    $file = strstr($kept, ' (', true) ?: $kept;
    if (!is_file($projectDir . '/' . $file)) {
        out("  - supprimé {$file} (par la désinstallation de sa recette Flex)");
    }
}
foreach ($deleteDirs as $dir) {
    $real = realpath($projectDir . '/' . $dir);
    // Liens de vendor/bin qui pointaient vers cet outil isolé
    foreach (glob($projectDir . '/vendor/bin/*') ?: [] as $link) {
        $target = is_link($link) ? (string) readlink($link) : (string) @file_get_contents($link, false, null, 0, 8192);
        if (str_contains($target, $dir . '/')) {
            unlink($link);
        }
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator((string) $real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir((string) $real);
    out("  - supprimé {$dir}/");
}
// Modèles écrits seulement si le fichier n'existe pas à ce moment : une recette Flex appliquée pendant
// « composer require » (phpunit.dist.xml, .php-cs-fixer.dist.php…) passe avant le modèle du plugin.
$written = [];
foreach ($toolTemplates as $id => $templates) {
    foreach ($templates as $dest => $content) {
        $path = $projectDir . '/' . $dest;
        if (isset($written[$dest])) {
            $toolFiles[$id][$dest] = sha1($content);
            continue;
        }
        if (is_file($path)) {
            if (isset($writeFiles[$dest])) {
                out("  = conservé {$dest} (créé pendant l'installation, recette Flex)");
            }
            continue;
        }
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
        $written[$dest] = true;
        $toolFiles[$id][$dest] = sha1($content);
        out("  + créé {$dest}");
    }
}
if ($needsGitignore) {
    file_put_contents($gitignorePath, "\n###> symfony-ci ###\n{$gitignoreLine}\n###< symfony-ci ###\n", FILE_APPEND);
    out("  ~ modifié .gitignore");
}
foreach ($patches as $patch) {
    $path = $projectDir . '/' . $patch['file'];
    // Vérifié au moment de l'exécution : une recette Flex a pu recréer le fichier pendant l'installation.
    if (!is_file($path) || !str_contains((string) file_get_contents($path), $patch['removeLinesContaining'])) {
        continue;
    }
    $lines = file($path) ?: [];
    file_put_contents($path, implode('', array_filter($lines, static fn (string $l): bool => !str_contains($l, $patch['removeLinesContaining']))));
    out("  ~ modifié {$patch['file']}");
}
foreach ($refreshFiles as $id => $files) {
    foreach ($files as $dest => $content) {
        file_put_contents($projectDir . '/' . $dest, $content);
        $config['tools'][$id]['files'][$dest] = sha1($content);
        out("  ~ régénéré {$dest}");
    }
}
// Scripts Composer (composer ci...) calculés avec les outils finaux, avant composer normalize.
$scriptConfig = $config;
foreach ($toRemove as $id) {
    unset($scriptConfig['tools'][$id]);
}
foreach ($targets as $id) {
    $scriptConfig['tools'][$id]['enabled'] = true;
}
[$scriptsChanged, $scriptMessages] = syncComposerScripts($projectDir, $registry, $scriptConfig, $features);
$config['composerScripts'] = $scriptConfig['composerScripts'];
foreach ($scriptMessages as $message) {
    out("  ~ {$message}");
}
foreach ($postInstall as $cmd) {
    runCommand($cmd, $projectDir);
}
foreach ($afterComposer as $cmd) {
    runCommand($cmd, $projectDir);
}
if ($scriptsChanged && $afterComposer === [] && in_array('composer-normalize', $finalTools, true)) {
    runCommand('composer normalize -n', $projectDir);
}

foreach ($toRemove as $id) {
    unset($config['tools'][$id]);
}
foreach ($targets as $id) {
    $config['tools'][$id] = array_filter([
        'enabled' => true,
        'source' => isset($detected[$id]) ? 'detected' : 'plugin',
        'packages' => $toolPackages[$id] ?: null,
        'files' => $toolFiles[$id] ?: null,
        'isolated' => isset($isolatedInstalls[$id]) ? true : null,
    ], static fn ($v) => $v !== null);
}
[, $workflowMessage] = writeWorkflow($projectDir, $registry, $config, $features);
saveConfig($projectDir, $config);
out();
out('Workflow CI : ' . $workflowMessage);
out('OK : ' . CONFIG_FILE . ' mis à jour. Outils actifs : ' . implode(', ', array_keys(array_filter(
    $config['tools'], static fn ($t) => ($t['enabled'] ?? false) === true))));
if ($targets !== []) {
    out('À faire maintenant : php ' . escapeshellarg(__DIR__ . '/check.php') . ' --tools=' . implode(',', $targets)
        . ' --project=' . escapeshellarg($projectDir)
        . ' (un outil ajouté trouve souvent des corrections à faire, la CI serait rouge au premier push).');
}
