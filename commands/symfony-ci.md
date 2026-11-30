---
description: Met en place et maintient la CI qualité/tests d'un projet Symfony (détection, ajout/retrait d'outils, contrôle avant commit)
argument-hint: "[init | status | list | add <outil> | remove <outil> | check]"
allowed-tools: Bash(php:*), Read, Edit, Glob
---

# /symfony-ci

Tu aides l'utilisateur à mettre en place et maintenir la CI qualité/tests de son projet Symfony.
Réponds dans la langue de l'utilisateur (français par défaut).

Arguments reçus : `$ARGUMENTS`

## Ressources du plugin

- Script de détection : `${CLAUDE_PLUGIN_ROOT}/scripts/detect.php`
- Catalogue des outils : `${CLAUDE_PLUGIN_ROOT}/registry/tools.json`
- Configuration du projet (créée par le plugin) : `.symfony-ci.json` à la racine du projet.
  C'est la source de vérité des outils activés ; ne la modifie que via les sous-commandes.

## Aiguillage selon le premier argument

### Aucun argument, `init` ou `status`

1. Exécute `php "${CLAUDE_PLUGIN_ROOT}/scripts/detect.php" "$PWD"`, en ajoutant `--write` **uniquement**
   pour `init`. Sans argument ou avec `status`, rien n'est écrit : si `.symfony-ci.json` n'existe pas,
   propose `/symfony-ci init` à la fin.
2. Si `ok` vaut `false`, explique l'erreur et arrête-toi.
3. Présente un résumé court :
   - PHP : contrainte, minimum, version locale, matrice CI proposée (`php.ciMatrix`)
   - Symfony : version, branche, LTS ou non, source de l'information
   - Composants pertinents pour la CI (`features`) : Doctrine et type de base, Twig, BrowserKit/Panther
     (tests fonctionnels possibles), Messenger, etc.
   - Outils du catalogue déjà présents (`detectedTools`) et workflows GitHub existants
   - Les `warnings` et `conflicts`, s'il y en a
4. Si la config a été écrite, dis-le (`configCreated` indique une création). Les outils marqués
   `"pending": "conflict"` n'ont pas été activés : demande lequel garder.
5. Termine en proposant un préréglage (`presets` dans `registry/tools.json`), **Essentiels** par défaut :
   PHP Parallel Lint, PHP-CS-Fixer **ou** PHPCS, PHPStan + extension Symfony, PHPUnit **ou** Pest,
   composer audit, linters Symfony. Une sous-liste `[a, b]` est un choix exclusif : si un des deux
   outils est déjà présent dans le projet, garde-le ; sinon demande, avec le premier en défaut.
   Ignore les outils dont les `requires` ne sont pas satisfaits (`features` de la détection, ou outil
   requis non retenu : ParaTest n'a pas de sens avec Pest). Signale ce qui est déjà en place et ce qui
   manquerait. Pour `init`, enregistre le préréglage choisi dans le champ `preset` de `.symfony-ci.json`
   avec l'outil Edit (l'installation des outils arrive à l'étape 2).
6. Propose aussi l'alternative **Mago** (optionnelle, jamais par défaut) : il remplace PHP-CS-Fixer/PHPCS
   et PHPStan. Un outil ne peut jamais être activé en même temps qu'un outil listé dans ses `conflicts`
   (relation symétrique) : si Mago est retenu, retire ces outils du préréglage, et inversement.
   Si `conflicts` n'est pas vide dans la détection, signale-le et demande lequel garder.

### `list`

Lis `registry/tools.json`. Affiche d'abord les préréglages (`presets`, en résolvant `extends`), puis
les outils regroupés par `group`, en séparant `base` et `optional`,
et en marquant ceux activés dans `.symfony-ci.json`. Rappelle que dans un groupe `exclusive`
un seul outil peut être actif (ex. PHPUnit ou Pest), et que les outils en `conflicts` s'excluent
(Mago d'un côté, PHP-CS-Fixer/PHPCS et PHPStan de l'autre).

### `add <outil>` / `remove <outil>` / `check`

Pas encore disponibles dans cette version (0.1.0). Dis-le simplement à l'utilisateur :
`add`/`remove` arrivent à l'étape 2, `check` et le contrôle automatique avant commit à l'étape 3.
N'essaie pas de les simuler.

### Argument inconnu

Affiche la liste des sous-commandes ci-dessus avec une ligne d'explication chacune.
