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
        $dir = substr($cond, 4);
        // tests/ est créé pendant l'installation de PHPUnit/Pest (recette Flex ou modèle), après le rendu
        // des modèles : on le considère présent dès qu'un outil de tests est actif.
        if ($dir === 'tests' && array_intersect(['phpunit', 'pest'], $ctx['tools']) !== []) {
            return true;
        }

        return is_dir($ctx['projectDir'] . '/' . $dir);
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

/** Outils activés dans .symfony-ci.json. */
function activeTools(array $config): array
{
    return array_keys(array_filter($config['tools'] ?? [], static fn ($t): bool => ($t['enabled'] ?? false) === true));
}

/** Contexte d'évaluation des conditions ({{#if}}, 'when') pour un ensemble d'outils actifs. */
function buildContext(string $projectDir, array $features, array $config, array $tools): array
{
    $dirs = array_values(array_filter(['src', 'tests'], static fn (string $d): bool => is_dir($projectDir . '/' . $d)));

    return [
        'projectDir' => $projectDir,
        'features' => $features,
        'tools' => $tools,
        'vars' => [
            'phpMin' => $config['php']['min'] ?? '8.2',
            'testFramework' => in_array('pest', $tools, true) ? 'pest' : 'phpunit',
            'sourcePaths' => implode(', ', array_map(static fn (string $d): string => "\"{$d}\"", $dirs ?: ['src'])),
        ],
    ];
}

/**
 * Commandes d'un outil ('check' ou 'fix'), conditions 'when' évaluées.
 * Retourne [] si l'outil est remplacé par un autre outil actif (ex. PHPUnit lancé via ParaTest).
 */
function toolCommands(array $registry, string $id, string $kind, array $ctx): array
{
    foreach ($ctx['tools'] as $other) {
        if (($registry['tools'][$other]['ci']['replacesRunOf'] ?? null) === $id) {
            return [];
        }
    }
    $commands = [];
    foreach ($registry['tools'][$id]['run'][$kind] ?? [] as $entry) {
        if (is_array($entry)) {
            if (isset($entry['when']) && !conditionHolds($entry['when'], $ctx)) {
                continue;
            }
            $entry = $entry['cmd'];
        }
        $commands[] = $entry;
    }

    return $commands;
}

// --- YAML (sous-ensemble suffisant pour un workflow GitHub Actions) ----------------

function yamlScalar(mixed $v): string
{
    if ($v === null) {
        return 'null';
    }
    if (is_bool($v)) {
        return $v ? 'true' : 'false';
    }
    if (is_int($v)) {
        return (string) $v;
    }
    $s = (string) $v;
    $needsQuotes = $s === ''
        || preg_match('/^(true|false|yes|no|on|off|null|~|[-+]?[0-9][0-9._]*(e[-+]?[0-9]+)?)$/i', $s)
        || preg_match('/^[-?:,\[\]{}#&*!|>\'"%@`\s]/', $s)
        || str_contains($s, ': ') || str_contains($s, ' #') || str_ends_with($s, ':') || str_ends_with($s, ' ');

    return $needsQuotes ? "'" . str_replace("'", "''", $s) . "'" : $s;
}

function yamlDump(array $data, int $indent = 0): string
{
    $pad = str_repeat('  ', $indent);
    $out = '';
    $isList = array_is_list($data);
    foreach ($data as $key => $value) {
        $prefix = $isList ? "{$pad}- " : $pad . yamlScalar((string) $key) . ':';
        if (is_array($value) && $value !== []) {
            if ($isList && !array_is_list($value)) {
                // Premier couple clé/valeur sur la ligne du tiret
                $inner = yamlDump($value, $indent + 1);
                $out .= $prefix . ltrim($inner);
            } else {
                $out .= ($isList ? rtrim($prefix) : $prefix) . "\n" . yamlDump($value, $indent + 1);
            }
        } elseif (is_array($value)) {
            $out .= $prefix . ($isList ? '' : ' ') . (array_is_list($value) ? '[]' : '{}') . "\n";
        } elseif (is_string($value) && str_contains($value, "\n")) {
            $body = '';
            foreach (explode("\n", rtrim($value, "\n")) as $line) {
                $body .= ($line === '' ? '' : $pad . '  ' . ($isList ? '  ' : '') . $line) . "\n";
            }
            $out .= $prefix . ($isList ? '' : ' ') . "|\n" . $body;
        } else {
            $out .= $prefix . ($isList ? '' : ' ') . yamlScalar($value) . "\n";
        }
    }

    return $out;
}

// --- Workflow GitHub Actions ----------------------------------------------------------

const CI_DATABASES = [
    'postgresql' => [
        'service' => ['image' => 'postgres:16-alpine', 'env' => ['POSTGRES_USER' => 'app', 'POSTGRES_PASSWORD' => '!ChangeMe!', 'POSTGRES_DB' => 'app'],
            'ports' => ['5432:5432'], 'options' => '--health-cmd "pg_isready -U app" --health-interval 5s --health-timeout 5s --health-retries 10'],
        'url' => 'postgresql://app:!ChangeMe!@127.0.0.1:5432/app?serverVersion=16&charset=utf8',
        'extension' => 'pdo_pgsql',
    ],
    'mysql' => [
        'service' => ['image' => 'mysql:8.4', 'env' => ['MYSQL_ROOT_PASSWORD' => 'root', 'MYSQL_DATABASE' => 'app'],
            'ports' => ['3306:3306'], 'options' => '--health-cmd "mysqladmin ping -proot" --health-interval 5s --health-timeout 5s --health-retries 10'],
        'url' => 'mysql://root:root@127.0.0.1:3306/app?serverVersion=8.4&charset=utf8mb4',
        'extension' => 'pdo_mysql',
    ],
    'mariadb' => [
        'service' => ['image' => 'mariadb:11.4', 'env' => ['MARIADB_ROOT_PASSWORD' => 'root', 'MARIADB_DATABASE' => 'app'],
            'ports' => ['3306:3306'], 'options' => '--health-cmd "healthcheck.sh --connect --innodb_initialized" --health-interval 5s --health-timeout 5s --health-retries 10'],
        'url' => 'mysql://root:root@127.0.0.1:3306/app?serverVersion=11.4.0-MariaDB&charset=utf8mb4',
        'extension' => 'pdo_mysql',
    ],
    'sqlite' => [
        'service' => null,
        'url' => 'sqlite:///%kernel.project_dir%/var/data_test.db',
        'extension' => 'pdo_sqlite',
    ],
];

/** Base de données des tests fonctionnels en CI : choix enregistré, sinon déduit de la détection. */
function ciDatabase(array $config, array $features): ?string
{
    if (array_key_exists('database', $config['ci'] ?? [])) {
        return $config['ci']['database'];
    }
    $driver = $features['database'] ?? null;
    $driver = ['pgsql' => 'postgresql', 'postgres' => 'postgresql', 'pdo-pgsql' => 'postgresql'][$driver] ?? $driver;

    return !empty($features['doctrineOrm']) && !empty($features['functionalTests']) && isset(CI_DATABASES[$driver]) ? $driver : null;
}

/** Construit le contenu du workflow à partir de .symfony-ci.json et du catalogue. */
function generateWorkflow(array $registry, array $config, array $ctx): string
{
    $features = $ctx['features'];
    $active = $ctx['tools'];
    $phpMin = (string) ($config['php']['min'] ?? '8.2');
    $floor = lockedPhpFloor($ctx['projectDir']);
    if ($floor !== null && version_compare($floor, $phpMin, '>')) {
        $phpMin = $floor; // composer.lock impose une version plus récente que composer.json
    }
    $matrix = array_values(array_filter(array_map('strval', $config['php']['matrix'] ?? []),
        static fn (string $v): bool => version_compare($v, $phpMin, '>='))) ?: [$phpMin];
    $database = ciDatabase($config, $features);
    $db = $database !== null ? CI_DATABASES[$database] : null;
    $extensions = implode(', ', array_filter(['intl', 'ctype', 'iconv', $db['extension'] ?? null]));

    $setup = static function (string $php, string $coverage) use ($extensions): array {
        return [
            ['name' => 'Récupération du code', 'uses' => 'actions/checkout@v5'],
            ['name' => 'Installation de PHP', 'uses' => 'shivammathur/setup-php@v2',
                'with' => ['php-version' => $php, 'coverage' => $coverage, 'extensions' => $extensions, 'tools' => 'composer:v2']],
            ['name' => 'Dossier du cache Composer', 'id' => 'composer-cache',
                'run' => 'echo "dir=$(composer config cache-files-dir)" >> "$GITHUB_OUTPUT"'],
            ['name' => 'Cache Composer', 'uses' => 'actions/cache@v4', 'with' => [
                'path' => '${{ steps.composer-cache.outputs.dir }}',
                'key' => "composer-\${{ runner.os }}-php{$php}-\${{ hashFiles('**/composer.lock') }}",
                'restore-keys' => "composer-\${{ runner.os }}-php{$php}-",
            ]],
            ['name' => 'Installation des dépendances', 'run' => 'composer install --no-interaction --no-progress --prefer-dist'],
        ];
    };
    $toolSteps = static function (string $job) use ($registry, $active, $ctx): array {
        $steps = [];
        foreach ($active as $id) {
            $tool = $registry['tools'][$id] ?? null;
            if ($tool === null || ($tool['ci']['job'] ?? null) !== $job) {
                continue;
            }
            $commands = toolCommands($registry, $id, 'check', $ctx);
            if ($commands === []) {
                continue;
            }
            $steps[] = [
                'name' => $tool['name'],
                'if' => '${{ !cancelled() }}',
                'run' => count($commands) > 1 ? implode("\n", $commands) . "\n" : $commands[0],
            ];
        }

        return $steps;
    };
    $dbJob = static function (array $job) use ($db, $features): array {
        if ($db === null) {
            return $job;
        }
        if ($db['service'] !== null) {
            $job['services'] = ['database' => $db['service']];
        }
        $job['env']['DATABASE_URL'] = $db['url'];
        $prepare = "php bin/console doctrine:database:create --if-not-exists --env=test\n";
        $prepare .= !empty($features['doctrineMigrations'])
            ? "php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test\n"
            : "php bin/console doctrine:schema:update --force --complete --env=test\n";
        $job['steps'][] = ['name' => 'Préparation de la base de test', 'run' => $prepare];

        return $job;
    };
    $assets = static function (array $job) use ($features): array {
        if (!empty($features['webpackEncore'])) {
            $job['steps'][] = ['name' => 'Installation de Node.js', 'uses' => 'actions/setup-node@v4', 'with' => ['node-version' => 'lts/*', 'cache' => 'npm']];
            $job['steps'][] = ['name' => 'Compilation des assets', 'run' => "npm ci\nnpm run build\n"];
        }

        return $job;
    };

    $jobs = [];
    foreach (['lint' => 'Lint', 'analysis' => 'Analyse statique'] as $key => $label) {
        $steps = $toolSteps($key);
        if ($steps !== []) {
            $jobs[$key] = ['name' => $label, 'runs-on' => 'ubuntu-latest', 'steps' => array_merge($setup($phpMin, 'none'), $steps)];
        }
    }
    $testSteps = $toolSteps('tests');
    if ($testSteps !== []) {
        $job = [
            'name' => 'Tests (PHP ${{ matrix.php }})',
            'runs-on' => 'ubuntu-latest',
            'strategy' => ['fail-fast' => false, 'matrix' => ['php' => $matrix]],
            'env' => ['APP_ENV' => 'test'],
            'steps' => $setup('${{ matrix.php }}', 'none'),
        ];
        $job = $assets($dbJob($job));
        $job['steps'] = array_merge($job['steps'], array_map(static fn (array $s): array => array_diff_key($s, ['if' => true]), $testSteps));
        $jobs['tests'] = $job;
    }
    $mutationSteps = $toolSteps('mutation');
    if ($mutationSteps !== []) {
        $job = ['name' => 'Tests de mutation', 'runs-on' => 'ubuntu-latest', 'env' => ['APP_ENV' => 'test'], 'steps' => $setup($phpMin, 'pcov')];
        if (isset($jobs['tests'])) {
            $job = ['name' => $job['name'], 'needs' => 'tests'] + $job;
        }
        $job = $assets($dbJob($job));
        $job['steps'] = array_merge($job['steps'], array_map(static fn (array $s): array => array_diff_key($s, ['if' => true]), $mutationSteps));
        $jobs['mutation'] = $job;
    }
    $reportSteps = $toolSteps('report');
    if ($reportSteps !== []) {
        $steps = array_merge($setup($phpMin, 'none'), $reportSteps);
        if (in_array('phpmetrics', $active, true)) {
            $steps[] = ['name' => 'Rapport PhpMetrics', 'if' => '${{ !cancelled() }}', 'uses' => 'actions/upload-artifact@v4',
                'with' => ['name' => 'phpmetrics', 'path' => 'var/phpmetrics', 'if-no-files-found' => 'ignore']];
        }
        $jobs['report'] = ['name' => 'Rapports (non bloquants)', 'runs-on' => 'ubuntu-latest', 'continue-on-error' => true, 'steps' => $steps];
    }

    $workflow = [
        'name' => 'CI',
        'on' => [
            'push' => ['branches' => $config['ci']['branches'] ?? ['main']],
            'pull_request' => null,
            'workflow_dispatch' => null,
        ],
        'concurrency' => ['group' => 'ci-${{ github.ref }}', 'cancel-in-progress' => true],
        'permissions' => ['contents' => 'read'],
        'jobs' => $jobs ?: ['empty' => ['name' => 'Aucun outil actif', 'runs-on' => 'ubuntu-latest',
            'steps' => [['run' => 'echo "Ajoute des outils avec /symfony-ci preset ou /symfony-ci add"']]]],
    ];

    return "# Généré par le plugin Claude Code symfony-ci à partir de .symfony-ci.json.\n"
        . "# Ne pas modifier à la main : il est régénéré par /symfony-ci add, remove, preset et ci.\n"
        . "# Une modification manuelle bloque la régénération (le plugin la signale au lieu de l'écraser).\n\n"
        . yamlDump($workflow);
}

/**
 * Écrit le workflow si possible. Retourne [statut, message] ; statut : written, unchanged, refused.
 * Refuse d'écraser un fichier modifié à la main (ou étranger au plugin), sauf $force.
 * Met à jour $config['ci']['workflowHash'] (à sauvegarder par l'appelant).
 */
function writeWorkflow(string $projectDir, array $registry, array &$config, array $features, bool $force = false): array
{
    if (($config['ci']['provider'] ?? 'github-actions') !== 'github-actions') {
        return ['unchanged', 'CI désactivée (ci.provider).'];
    }
    $file = $config['ci']['workflowFile'] ?? '.github/workflows/ci.yaml';
    $path = $projectDir . '/' . $file;
    $ctx = buildContext($projectDir, $features, $config, activeTools($config));
    $content = generateWorkflow($registry, $config, $ctx);
    $known = $config['ci']['workflowHash'] ?? null;
    if (is_file($path) && !$force) {
        $current = sha1_file($path);
        if ($current === sha1($content)) {
            $config['ci']['workflowHash'] = $current;

            return ['unchanged', "{$file} est déjà à jour."];
        }
        if ($current !== $known) {
            return ['refused', "{$file} a été modifié à la main ou n'a pas été créé par le plugin : il n'est pas écrasé. "
                . 'Relance /symfony-ci ci --force pour le régénérer, ou change ci.workflowFile.'];
        }
    }
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $content);
    $config['ci']['workflowHash'] = sha1($content);

    return ['written', "{$file} régénéré."];
}

/**
 * Plus petite version de PHP compatible avec composer.lock (contraintes « php » des paquets verrouillés).
 * Une CI qui lance « composer install » sur une version plus ancienne échouerait.
 */
function lockedPhpFloor(string $projectDir): ?string
{
    $lock = readJson($projectDir . '/composer.lock');
    if ($lock === null) {
        return null;
    }
    $floor = null;
    foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $pkg) {
        $min = minVersion($pkg['require']['php'] ?? null);
        if ($min !== null && ($floor === null || version_compare($min, $floor, '>'))) {
            $floor = $min;
        }
    }

    return $floor;
}

// --- Scripts Composer (composer ci) ---------------------------------------------------

const SCRIPT_JOB_ORDER = ['lint', 'analysis', 'tests', 'mutation', 'report'];

/** Commande du catalogue → entrée de script Composer (même PHP et même Composer que l'appelant). */
function composerScriptCommand(string $cmd): string
{
    if (str_starts_with($cmd, 'composer ')) {
        return '@composer ' . substr($cmd, 9);
    }
    if (str_starts_with($cmd, 'php ')) {
        return '@php ' . substr($cmd, 4);
    }

    return $cmd;
}

/**
 * Scripts Composer à écrire dans composer.json : [nom => [commandes]], et leurs descriptions.
 * ci = contrôles bloquants (sans mutation ni rapports), ci:fast = outils rapides, ci:fix = corrections,
 * ci:<outil> = un outil.
 */
function composerScripts(array $registry, array $config, array $ctx): array
{
    $tools = $ctx['tools'];
    usort($tools, static function (string $a, string $b) use ($registry): int {
        $ja = array_search($registry['tools'][$a]['ci']['job'] ?? 'report', SCRIPT_JOB_ORDER, true);
        $jb = array_search($registry['tools'][$b]['ci']['job'] ?? 'report', SCRIPT_JOB_ORDER, true);

        return [$ja, array_search($a, array_keys($registry['tools']), true)]
            <=> [$jb, array_search($b, array_keys($registry['tools']), true)];
    });
    $noTimeout = 'Composer\\Config::disableProcessTimeout';
    $scripts = [];
    $descriptions = [];
    $all = $fast = $fix = [];
    foreach ($tools as $id) {
        $tool = $registry['tools'][$id] ?? null;
        $commands = $tool === null ? [] : toolCommands($registry, $id, 'check', $ctx);
        if ($commands === []) {
            continue;
        }
        $name = 'ci:' . $id;
        $scripts[$name] = array_merge([$noTimeout], array_map('composerScriptCommand', $commands));
        $descriptions[$name] = 'symfony-ci : lance ' . ($tool['name'] ?? $id);
        $blocking = $tool['ci']['blocking'] ?? true;
        if ($blocking && !($tool['ci']['coverage'] ?? false)) {
            $all[] = '@' . $name;
            if (($tool['speed'] ?? 'slow') === 'fast' && ($tool['preCommit'] ?? true) !== false) {
                $fast[] = '@' . $name;
            }
        }
        foreach (toolCommands($registry, $id, 'fix', $ctx) as $cmd) {
            $fix[] = composerScriptCommand($cmd);
        }
    }
    $top = [];
    if ($all !== []) {
        $top['ci'] = array_merge([$noTimeout], $all);
        $descriptions['ci'] = 'symfony-ci : contrôles de la CI (style, analyse statique, tests), sauf mutation et rapports';
    }
    if ($fast !== []) {
        $top['ci:fast'] = array_merge([$noTimeout], $fast);
        $descriptions['ci:fast'] = 'symfony-ci : outils rapides seulement (ceux du contrôle avant commit par défaut)';
    }
    if ($fix !== []) {
        $top['ci:fix'] = array_merge([$noTimeout], $fix);
        $descriptions['ci:fix'] = 'symfony-ci : corrections automatiques (style, Rector, composer normalize...)';
    }

    return [array_merge($top, $scripts), $descriptions];
}

/**
 * Synchronise les scripts Composer gérés par le plugin dans composer.json.
 * Un script du même nom écrit par quelqu'un d'autre, ou modifié à la main, n'est jamais touché.
 * Met à jour $config['composerScripts'] (à sauvegarder par l'appelant). Retourne [modifié ?, messages].
 */
function syncComposerScripts(string $projectDir, array $registry, array &$config, array $features, bool $dryRun = false): array
{
    $state = $config['composerScripts'] ?? ['enabled' => true, 'managed' => []];
    $managed = (array) ($state['managed'] ?? []);
    $path = $projectDir . '/composer.json';
    $raw = is_file($path) ? (string) file_get_contents($path) : '';
    $json = json_decode($raw, false);
    if (!$json instanceof stdClass) {
        return [false, ['composer.json illisible : scripts Composer non mis à jour.']];
    }
    [$wanted, $descriptions] = ($state['enabled'] ?? true)
        ? composerScripts($registry, $config, buildContext($projectDir, $features, $config, activeTools($config)))
        : [[], []];
    $scripts = isset($json->scripts) && $json->scripts instanceof stdClass ? (array) $json->scripts : [];
    $descs = isset($json->{'scripts-descriptions'}) && $json->{'scripts-descriptions'} instanceof stdClass
        ? (array) $json->{'scripts-descriptions'} : [];
    $hash = static fn (mixed $v): string => sha1((string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $messages = [];
    $newManaged = [];

    foreach ($managed as $name => $known) {
        if (isset($wanted[$name]) || !array_key_exists($name, $scripts)) {
            continue;
        }
        if ($hash($scripts[$name]) === $known) {
            unset($scripts[$name], $descs[$name]);
            $messages[] = "script « {$name} » retiré";
        } else {
            $messages[] = "script « {$name} » modifié à la main : conservé, retire-le toi-même s'il ne sert plus";
        }
    }
    foreach ($wanted as $name => $commands) {
        if (array_key_exists($name, $scripts) && ($managed[$name] ?? null) !== $hash($scripts[$name])) {
            if ($hash($scripts[$name]) !== $hash($commands)) {
                $messages[] = "script « {$name} » déjà défini dans composer.json (pas par le plugin) : conservé tel quel";
                continue;
            }
        }
        $scripts[$name] = $commands;
        $descs[$name] = $descriptions[$name];
        $newManaged[$name] = $hash($commands);
    }

    $json->scripts = (object) $scripts;
    if ($scripts === []) {
        unset($json->scripts);
    }
    $json->{'scripts-descriptions'} = (object) $descs;
    if ($descs === []) {
        unset($json->{'scripts-descriptions'});
    }
    $content = json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $changed = $content !== $raw && json_decode($content, true) !== json_decode($raw, true);
    if ($changed && !$dryRun) {
        file_put_contents($path, $content);
    }
    if (!$dryRun) {
        $config['composerScripts'] = ['enabled' => $state['enabled'] ?? true, 'managed' => (object) $newManaged];
    }
    if ($changed && $newManaged !== []) {
        $messages[] = 'scripts Composer : composer ' . implode(', composer ', array_keys($newManaged));
    }

    return [$changed, $messages];
}
