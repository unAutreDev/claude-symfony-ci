<?php

/**
 * Vérifie la cohérence de registry/tools.json. Usage : php scripts/check-registry.php
 * Sort avec le code 1 et liste les erreurs si le catalogue est incohérent.
 */

declare(strict_types=1);

$registry = json_decode((string) file_get_contents(__DIR__ . '/../registry/tools.json'), true);
if (!is_array($registry)) {
    fwrite(STDERR, "registry/tools.json n'est pas un JSON valide.\n");
    exit(1);
}
$tools = $registry['tools'] ?? [];
$groups = $registry['groups'] ?? [];
$presets = $registry['presets'] ?? [];
$errors = [];
$knownFeatures = ['console', 'doctrineOrm', 'doctrineMigrations', 'twig', 'browserKit', 'panther', 'messenger',
    'apiPlatform', 'assetMapper', 'webpackEncore', 'functionalTests', 'database'];

foreach ($tools as $id => $tool) {
    foreach (['name', 'group', 'tier'] as $key) {
        if (!isset($tool[$key])) {
            $errors[] = "{$id} : champ '{$key}' manquant";
        }
    }
    if (isset($tool['group']) && !isset($groups[$tool['group']])) {
        $errors[] = "{$id} : groupe inconnu '{$tool['group']}'";
    }
    if (!in_array($tool['tier'] ?? null, ['base', 'optional'], true)) {
        $errors[] = "{$id} : tier doit valoir 'base' ou 'optional'";
    }
    if (empty($tool['packages']) && empty($tool['builtin'])) {
        $errors[] = "{$id} : ni 'packages', ni 'builtin'";
    }
    if (!empty($tool['packages']) && empty($tool['install']['packages'])) {
        $errors[] = "{$id} : 'install.packages' manquant";
    }
    if (empty($tool['run']['check'])) {
        $errors[] = "{$id} : 'run.check' manquant";
    }
    if (!in_array($tool['speed'] ?? null, ['fast', 'slow'], true)) {
        $errors[] = "{$id} : 'speed' doit valoir fast ou slow";
    }
    if (!in_array($tool['ci']['job'] ?? null, ['lint', 'analysis', 'tests', 'mutation', 'report'], true)) {
        $errors[] = "{$id} : 'ci.job' doit valoir lint, analysis, tests, mutation ou report";
    }
    if (isset($tool['ci']['replacesRunOf']) && !isset($tools[$tool['ci']['replacesRunOf']])) {
        $errors[] = "{$id} : 'ci.replacesRunOf' désigne un outil inconnu";
    }
    foreach ($tool['templates'] ?? [] as $dest => $source) {
        if (!is_file(__DIR__ . '/../templates/' . $source)) {
            $errors[] = "{$id} : modèle introuvable templates/{$source}";
        }
    }
    foreach ($tool['conflicts'] ?? [] as $other) {
        if (!isset($tools[$other])) {
            $errors[] = "{$id} : conflit avec un outil inconnu '{$other}'";
        } elseif (!in_array($id, $tools[$other]['conflicts'] ?? [], true)) {
            $errors[] = "{$id} -> {$other} : conflit non symétrique (ajouter '{$id}' dans {$other}.conflicts)";
        }
    }
    foreach ($tool['requires']['tools'] ?? [] as $other) {
        if (!isset($tools[$other])) {
            $errors[] = "{$id} : requiert un outil inconnu '{$other}'";
        }
    }
    foreach ($tool['requires']['features'] ?? [] as $feature) {
        if (!in_array($feature, $knownFeatures, true)) {
            $errors[] = "{$id} : requiert une fonctionnalité inconnue '{$feature}'";
        }
    }
}

$defaults = 0;
foreach ($presets as $pid => $preset) {
    $defaults += (int) ($preset['default'] ?? false);
    if (isset($preset['extends']) && !isset($presets[$preset['extends']])) {
        $errors[] = "préréglage {$pid} : étend un préréglage inconnu '{$preset['extends']}'";
    }
    foreach ($preset['tools'] ?? [] as $entry) {
        $choice = (array) $entry;
        foreach ($choice as $id) {
            if (!isset($tools[$id])) {
                $errors[] = "préréglage {$pid} : outil inconnu '{$id}'";
            }
        }
        if (is_array($entry)) {
            $g = array_unique(array_map(static fn ($id) => $tools[$id]['group'] ?? '?', $choice));
            if (count($g) !== 1 || !($groups[$g[0]]['exclusive'] ?? false)) {
                $errors[] = "préréglage {$pid} : le choix [" . implode(', ', $choice) . '] doit porter sur un même groupe exclusif';
            }
        }
    }
}
if ($defaults !== 1) {
    $errors[] = "il faut exactement un préréglage 'default' (trouvé : {$defaults})";
}

if ($errors !== []) {
    fwrite(STDERR, "Catalogue incohérent :\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}
echo 'Catalogue OK : ' . count($tools) . ' outils, ' . count($presets) . " préréglages.\n";
