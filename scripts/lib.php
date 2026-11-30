<?php

/**
 * symfony-ci : fonctions partagées (détection du projet, catalogue, configuration .symfony-ci.json).
 */

declare(strict_types=1);

const CONFIG_FILE = '.symfony-ci.json';
const SUPPORTED_PHP = ['7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5'];
const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

function fail(string $message): void
{
    fwrite(STDERR, 'Erreur : ' . $message . PHP_EOL);
    if (defined('SFCI_JSON_OUTPUT')) {
        echo json_encode(['ok' => false, 'error' => $message], JSON_FLAGS) . PHP_EOL;
    }
    exit(1);
}

function readJson(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);

    return is_array($data) ? $data : null;
}

/** Plus petite version X.Y autorisée par une contrainte Composer (approximation suffisante pour la CI). */
function minVersion(?string $constraint): ?string
{
    if ($constraint === null || $constraint === '') {
        return null;
    }
    // Pour "^8.1 || ^8.2", le minimum est le plus petit de chaque alternative.
    $candidates = [];
    foreach (preg_split('/\s*\|\|?\s*/', $constraint) as $alt) {
        if (preg_match('/(?:^|[\s,])(?:\^|~|>=|==|=)?\s*v?(\d+)(?:\.(\d+|\*))?/', ' ' . $alt, $m)) {
            $minor = (isset($m[2]) && $m[2] !== '*') ? $m[2] : '0';
            $candidates[] = $m[1] . '.' . $minor;
        }
    }
    if ($candidates === []) {
        return null;
    }
    usort($candidates, 'version_compare');

    return $candidates[0];
}

/** Versions PHP supportées (parmi SUPPORTED_PHP) qui satisfont grossièrement la contrainte. */
function phpMatrix(?string $constraint, ?string $min): array
{
    if ($min === null) {
        return [];
    }
    $max = null;
    if ($constraint !== null && preg_match('/<\s*(\d+\.\d+)/', $constraint, $m)) {
        $max = $m[1];
    }
    $onlyMajor = $constraint !== null && preg_match('/^\s*(~\s*\d+\.\d+\.\d+|\d+\.\d+\.\*)\s*$/', $constraint) ? $min : null;

    return array_values(array_filter(SUPPORTED_PHP, static function (string $v) use ($min, $max, $onlyMajor, $constraint): bool {
        if (version_compare($v, $min, '<')) {
            return false;
        }
        if ($onlyMajor !== null) {
            return $v === $onlyMajor;
        }
        if ($max !== null && version_compare($v, $max, '>=')) {
            return false;
        }
        // ^8.x reste dans la majeure 8
        if ($constraint !== null && preg_match('/^\s*\^\s*(\d+)/', $constraint, $m) && !str_contains($constraint, '|')) {
            return explode('.', $v)[0] === $m[1];
        }

        return true;
    }));
}

function normalizeVersion(string $v): string
{
    return ltrim($v, 'v');
}


function loadRegistry(): array
{
    $registry = readJson(__DIR__ . '/../registry/tools.json');
    if ($registry === null) {
        fail('registry/tools.json est illisible : réinstalle le plugin.');
    }

    return $registry;
}

/** Lit .symfony-ci.json (null s'il n'existe pas ; erreur s'il est invalide). */
function loadConfig(string $projectDir): ?array
{
    $configPath = $projectDir . '/' . CONFIG_FILE;
    if (!is_file($configPath)) {
        return null;
    }
    $config = readJson($configPath);
    if ($config === null) {
        fail(CONFIG_FILE . " existe mais n'est pas un JSON valide : corrige-le ou supprime-le avant de relancer (il n'a pas été modifié).");
    }

    return $config;
}

function saveConfig(string $projectDir, array $config): void
{
    if (isset($config['tools']) && is_array($config['tools'])) {
        ksort($config['tools']);
        $config['tools'] = (object) $config['tools'];
    }
    file_put_contents($projectDir . '/' . CONFIG_FILE, json_encode($config, JSON_FLAGS) . PHP_EOL);
}

/**
 * Analyse le projet : PHP, Symfony, composants, outils du catalogue présents, conflits.
 */
function detectProject(string $projectDir, array $registry): array
{
    $composer = readJson($projectDir . '/composer.json');
    if ($composer === null) {
        fail("Aucun composer.json lisible dans {$projectDir}. Ce n'est pas un projet PHP/Composer.");
    }
    $lock = readJson($projectDir . '/composer.lock');

    $require = $composer['require'] ?? [];
    $requireDev = $composer['require-dev'] ?? [];
    $allRequired = $require + $requireDev;

    // Paquets installés (lock) : nom => version
    $locked = [];
    foreach (['packages', 'packages-dev'] as $section) {
        foreach ($lock[$section] ?? [] as $pkg) {
            $locked[$pkg['name']] = normalizeVersion((string) $pkg['version']);
        }
    }
    // $has : paquet présent, même en dépendance indirecte (pour les fonctionnalités du projet).
    // $direct : paquet demandé explicitement dans composer.json (pour les outils, sinon Rector
    // ferait détecter PHPStan, Pest ferait détecter PHPUnit, etc.).
    $has = static fn (string $p): bool => isset($allRequired[$p]) || isset($locked[$p]);
    $direct = static fn (string $p): bool => isset($allRequired[$p]);

    // --- PHP ---------------------------------------------------------------------
    $phpConstraint = $require['php'] ?? null;
    $platformPhp = $composer['config']['platform']['php'] ?? null;
    $phpMin = minVersion($phpConstraint);
    $php = [
        'constraint' => $phpConstraint,
        'platform' => $platformPhp,
        'min' => $platformPhp !== null ? implode('.', array_slice(explode('.', (string) $platformPhp), 0, 2)) : $phpMin,
        'local' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
    ];
    $php['ciMatrix'] = phpMatrix($phpConstraint, $php['min']);
    $warnings = [];
    if ($phpConstraint === null) {
        $warnings[] = 'Aucune contrainte "php" dans composer.json : la matrice CI ne peut pas être déduite.';
    }
    if ($php['min'] !== null && version_compare(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $php['min'], '<')) {
        $warnings[] = "Le PHP local ({$php['local']}) est plus ancien que le minimum du projet ({$php['min']}).";
    }

    // --- Symfony -----------------------------------------------------------------
    $sfVersion = null;
    $sfSource = null;
    foreach (['symfony/framework-bundle', 'symfony/http-kernel', 'symfony/symfony'] as $pkg) {
        if (isset($locked[$pkg])) {
            $sfVersion = $locked[$pkg];
            $sfSource = "composer.lock ({$pkg})";
            break;
        }
    }
    $sfRequire = $composer['extra']['symfony']['require'] ?? null;
    if ($sfVersion === null) {
        $constraint = $sfRequire ?? $allRequired['symfony/framework-bundle'] ?? $allRequired['symfony/symfony'] ?? null;
        if ($constraint !== null) {
            $sfVersion = minVersion($constraint);
            $sfSource = $sfRequire !== null ? 'composer.json (extra.symfony.require)' : 'composer.json (require)';
        }
    }
    $symfony = null;
    if ($sfVersion !== null) {
        [$maj, $min] = array_pad(explode('.', $sfVersion), 2, '0');
        $symfony = [
            'version' => $sfVersion,
            'branch' => "{$maj}.{$min}",
            'source' => $sfSource,
            'extraRequire' => $sfRequire,
            // LTS : x.4
            'lts' => $min === '4',
            'flex' => $has('symfony/flex'),
        ];
        $req = $sfRequire !== null ? minVersion($sfRequire) : null;
        $pinned = $sfRequire !== null && preg_match('/^\s*\d+\.\d+\.\*\s*$/', $sfRequire) === 1;
        if ($req !== null && $sfSource !== null && str_starts_with($sfSource, 'composer.lock')
            && (version_compare($symfony['branch'], $req, '<') || ($pinned && $req !== $symfony['branch']))) {
            $warnings[] = "Symfony installé en {$symfony['branch']} alors que extra.symfony.require vaut {$sfRequire} (Flex inactif ou contrainte à mettre à jour ?).";
        }
    } else {
        $warnings[] = "Symfony non détecté (pas de symfony/framework-bundle). Le plugin vise les projets Symfony ; certaines étapes seront limitées.";
    }

    // --- Composants utiles pour la CI -----------------------------------------
    $features = [
        'console' => is_file($projectDir . '/bin/console'),
        'doctrineOrm' => $has('doctrine/orm') || $has('doctrine/doctrine-bundle'),
        'doctrineMigrations' => $has('doctrine/doctrine-migrations-bundle'),
        'twig' => $has('symfony/twig-bundle') || $has('twig/twig'),
        'browserKit' => $has('symfony/browser-kit'),
        'panther' => $has('symfony/panther'),
        'messenger' => $has('symfony/messenger'),
        'apiPlatform' => $has('api-platform/core') || $has('api-platform/symfony'),
        'assetMapper' => $has('symfony/asset-mapper'),
        'webpackEncore' => $has('symfony/webpack-encore-bundle'),
    ];
    $features['functionalTests'] = $features['browserKit'] || $features['panther'];

    // Base de données (DATABASE_URL dans .env / .env.test)
    $dbDriver = null;
    foreach (['.env.test', '.env.local', '.env'] as $envFile) {
        $content = @file_get_contents($projectDir . '/' . $envFile);
        if ($content !== false && preg_match('/^\s*DATABASE_URL\s*=\s*["\']?([a-z0-9]+):/mi', $content, $m)) {
            $dbDriver = strtolower($m[1]);
            break;
        }
    }
    $features['database'] = $dbDriver;

    // --- Outils du catalogue déjà présents -------------------------------------
    $detectedTools = [];
    foreach ($registry['tools'] as $id => $tool) {
        $foundPackage = null;
        foreach ($tool['packages'] ?? [] as $pkg) {
            if ($direct($pkg)) {
                $foundPackage = $pkg;
                break;
            }
        }
        $foundConfig = null;
        foreach ($tool['configFiles'] ?? [] as $file) {
            if (is_file($projectDir . '/' . $file)) {
                $foundConfig = $file;
                break;
            }
        }
        // Un fichier de config seul ne suffit pas (phpunit.dist.xml sert aussi à Pest, un mago.toml peut
        // rester après un retrait) : l'outil doit être demandé dans composer.json.
        if ($foundPackage !== null) {
            $detectedTools[$id] = array_filter([
                'package' => $foundPackage,
                'version' => $foundPackage !== null ? ($locked[$foundPackage] ?? $allRequired[$foundPackage] ?? null) : null,
                'config' => $foundConfig,
            ], static fn ($v) => $v !== null);
        }
    }

    // --- Conflits entre outils (relation symétrique, ex. Mago <-> PHP-CS-Fixer/PHPCS/PHPStan) ---
    $conflicts = [];
    foreach (array_keys($detectedTools) as $id) {
        foreach ($registry['tools'][$id]['conflicts'] ?? [] as $other) {
            $pair = [$id, $other];
            sort($pair);
            if (isset($detectedTools[$other]) && !in_array($pair, $conflicts, true)) {
                $conflicts[] = $pair;
                $warnings[] = "Outils incompatibles présents ensemble : {$pair[0]} et {$pair[1]}. Il faudra en retirer un.";
            }
        }
    }

    // --- Groupes exclusifs (ex. PHPUnit et Pest, PHP-CS-Fixer et PHPCS) ---------
    $byGroup = [];
    foreach (array_keys($detectedTools) as $id) {
        $group = $registry['tools'][$id]['group'] ?? null;
        if ($group !== null && ($registry['groups'][$group]['exclusive'] ?? false)) {
            $byGroup[$group][] = $id;
        }
    }
    foreach ($byGroup as $group => $ids) {
        if (count($ids) > 1) {
            $conflicts[] = $ids;
            $label = $registry['groups'][$group]['label'] ?? $group;
            $warnings[] = "Plusieurs outils du groupe exclusif « {$label} » sont présents : " . implode(', ', $ids) . '. Il faudra en garder un seul.';
        }
    }
    $inConflict = array_values(array_unique(array_merge([], ...$conflicts)));

    // --- Existant CI / git -------------------------------------------------------
    $workflows = [];
    foreach (glob($projectDir . '/.github/workflows/*.{yml,yaml}', GLOB_BRACE) ?: [] as $wf) {
        $workflows[] = substr($wf, strlen($projectDir) + 1);
    }

    $result = [
        'ok' => true,
        'projectDir' => $projectDir,
        'projectName' => $composer['name'] ?? basename($projectDir),
        'php' => $php,
        'symfony' => $symfony,
        'features' => $features,
        'detectedTools' => (object) $detectedTools,
        'ci' => [
            'githubWorkflows' => $workflows,
            'git' => is_dir($projectDir . '/.git'),
        ],
        'conflicts' => $conflicts, // paires d'outils incompatibles et groupes exclusifs en double
        'composerLock' => $lock !== null,
        'warnings' => $warnings,
    ];

    return $result;
}

/**
 * Crée ou met à jour .symfony-ci.json à partir de la détection, en conservant les choix existants.
 * Retourne true si le fichier a été créé.
 */
function writeInitialConfig(string $projectDir, array $detection): bool
{
    $php = $detection['php'];
    $symfony = $detection['symfony'];
    $detectedTools = (array) $detection['detectedTools'];
    $inConflict = array_values(array_unique(array_merge([], ...$detection['conflicts'])));
    $existing = loadConfig($projectDir);
    $configExisted = $existing !== null;
    $existing ??= [];
    $tools = $existing['tools'] ?? [];
    foreach (array_keys($detectedTools) as $id) {
        // Un outil déjà présent dans le projet est considéré comme activé,
        // sauf si l'utilisateur l'a explicitement désactivé.
        // En cas de conflit, rien n'est activé d'office : c'est à l'utilisateur de trancher.
        $tools[$id] ??= in_array($id, $inConflict, true)
            ? ['enabled' => false, 'source' => 'detected', 'pending' => 'conflict']
            : ['enabled' => true, 'source' => 'detected'];
    }
    ksort($tools);
    $config = [
        '$schema' => 'symfony-ci/config-v1',
        'php' => [
            'min' => $existing['php']['min'] ?? $php['min'],
            'matrix' => $existing['php']['matrix'] ?? $php['ciMatrix'],
        ],
        'symfony' => $symfony !== null ? ['branch' => $symfony['branch']] : ($existing['symfony'] ?? null),
        'ci' => $existing['ci'] ?? [
            'provider' => 'github-actions',
            'workflowFile' => '.github/workflows/ci.yaml',
        ],
        // Préréglage choisi à l'init (voir registry/tools.json > presets) ; null tant que l'utilisateur n'a pas choisi.
        'preset' => $existing['preset'] ?? null,
        'preCommit' => $existing['preCommit'] ?? [
            'enabled' => true,
            'tools' => 'fast', // "fast" = outils rapides seulement, "all", ou une liste d'ids
        ],
        'tools' => $tools,
        'detectedAt' => date('c'),
    ];
    saveConfig($projectDir, $config);

    return !$configExisted;
}

/**
 * Évalue une condition de modèle ou de commande : nom de feature, 'tool:<id>', 'dir:<chemin>', '!' pour nier.
 * $ctx : ['projectDir' => ..., 'features' => [...], 'tools' => [ids actifs], 'vars' => [...]]
 */
function conditionHolds(string $cond, array $ctx): bool
{
    $cond = trim($cond);
    if (str_starts_with($cond, '!')) {
        return !conditionHolds(substr($cond, 1), $ctx);
    }
    if (str_starts_with($cond, 'tool:')) {
        return in_array(substr($cond, 5), $ctx['tools'], true);
    }
    if (str_starts_with($cond, 'dir:')) {
        return is_dir($ctx['projectDir'] . '/' . substr($cond, 4));
    }

    return !empty($ctx['features'][$cond]);
}

function render(string $template, array $ctx): string
{
    $template = (string) preg_replace_callback('/\{\{#if ([^}]+)\}\}(.*?)\{\{\/if\}\}/s',
        static fn (array $m): string => conditionHolds($m[1], $ctx) ? $m[2] : '', $template);

    return (string) preg_replace_callback('/\{\{(\w+)\}\}/',
        static fn (array $m): string => (string) ($ctx['vars'][$m[1]] ?? $m[0]), $template);
}
