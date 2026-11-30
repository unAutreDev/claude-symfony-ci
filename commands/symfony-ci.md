---
description: Met en place et maintient la CI qualité/tests d'un projet Symfony (détection, préréglages, ajout/retrait d'outils, contrôle avant commit)
argument-hint: "[init | status | list | preset <nom> | add <outil>... | remove <outil>... | check]"
allowed-tools: Bash(php:*), Bash(git status:*), Bash(git diff:*), Read, Glob
---

# /symfony-ci

Tu aides l'utilisateur à mettre en place et maintenir la CI qualité/tests de son projet Symfony.
Réponds dans la langue de l'utilisateur (français par défaut).

Arguments reçus : `$ARGUMENTS`

## Ressources du plugin

- Détection : `php "${CLAUDE_PLUGIN_ROOT}/scripts/detect.php" "$PWD" [--write]` (sortie JSON)
- Gestion des outils : `php "${CLAUDE_PLUGIN_ROOT}/scripts/manage.php" <action> ... --project="$PWD"`
- Catalogue : `${CLAUDE_PLUGIN_ROOT}/registry/tools.json` (outils, groupes exclusifs, `conflicts`, `requires`, `presets`)
- Configuration du projet : `.symfony-ci.json` à la racine. Source de vérité des outils actifs.
  **Ne la modifie jamais à la main** : passe toujours par `detect.php --write` ou `manage.php`.

## Règles communes

- Avant toute action qui modifie le projet (`preset`, `add`, `remove`), vérifie avec `git status` que
  `composer.json` et `composer.lock` n'ont pas de modifications non commitées ; sinon préviens l'utilisateur
  et demande s'il veut continuer.
- Lance **toujours d'abord** la commande avec `--dry-run`, montre le plan (paquets installés/retirés,
  fichiers créés/supprimés/modifiés, notes) et demande confirmation. N'exécute qu'après accord.
- Si le script refuse (conflit, groupe exclusif, prérequis manquant), explique la raison en une phrase et
  propose l'option indiquée (`--replace`, `--cascade`, ou un autre choix). Ne contourne jamais un refus.
- Après une exécution réussie, résume : outils ajoutés/retirés, fichiers créés, fichiers conservés à
  vérifier à la main, et rappelle de commiter `composer.json`, `composer.lock`, `.symfony-ci.json` et les
  fichiers de config (et `vendor-bin/*/composer.*` pour les outils isolés).
- Le workflow GitHub Actions et le contrôle avant commit arrivent à l'étape 3 : `.symfony-ci.json` les
  alimentera, il n'y a rien d'autre à mettre à jour pour l'instant.

## Aiguillage selon le premier argument

### Aucun argument, `init` ou `status`

1. Exécute la détection, avec `--write` **uniquement** pour `init`. Sans argument ou avec `status`, rien
   n'est écrit : si `.symfony-ci.json` n'existe pas, propose `/symfony-ci init` à la fin.
2. Si `ok` vaut `false`, explique l'erreur et arrête-toi.
3. Présente un résumé court :
   - PHP : contrainte, minimum, version locale, matrice CI proposée (`php.ciMatrix`)
   - Symfony : version, branche, LTS ou non, source de l'information
   - Composants pertinents pour la CI (`features`) : Doctrine et type de base, Twig, BrowserKit/Panther
     (tests fonctionnels possibles), Messenger, etc.
   - Outils détectés (`detectedTools`) et, si `.symfony-ci.json` existe, outils actifs ; workflows existants
   - Les `warnings` et `conflicts`, s'il y en a
4. Pour `init`, si des outils sont marqués `"pending": "conflict"`, demande lequel garder puis utilise
   `manage.php remove` sur les autres.
5. Propose un préréglage (voir `preset`), **Essentiels** par défaut : PHP Parallel Lint, PHP-CS-Fixer
   **ou** PHPCS, PHPStan + extension Symfony, PHPUnit **ou** Pest, composer audit, linters Symfony.
   Mentionne l'alternative **Mago** (optionnelle, jamais par défaut) qui remplace PHP-CS-Fixer/PHPCS et
   PHPStan. Signale ce qui est déjà en place et ce qui manquerait.

### `preset <nom>`

`manage.php preset <nom> [--choose=a,b] [--with=a,b] [--without=a,b] [--replace]`

- Préréglages : `essentiels`, `qualite` (Qualité renforcée), `complet`.
- Pour chaque choix « au choix » du préréglage (PHPUnit/Pest, PHP-CS-Fixer/PHPCS, Infection/Pest Mutate),
  le script garde l'outil déjà présent ; sinon demande à l'utilisateur avant le `--dry-run` si le choix
  n'est pas évident et passe-le avec `--choose`.
- `--with=mago` écarte automatiquement PHP-CS-Fixer/PHPCS et PHPStan du préréglage.
- Un outil déjà en place l'emporte sur un outil incompatible du préréglage, sauf avec `--replace`.
- Les outils dont les prérequis manquent sont ignorés (ex. linters Symfony sans `bin/console`,
  Twig-CS-Fixer sans Twig, ParaTest sans PHPUnit) : relaie les notes.

### `add <outil>...`

`manage.php add <outil>... [--replace]`. Si l'outil est incompatible avec un outil en place (même groupe
exclusif, ou conflit Mago ⇄ PHP-CS-Fixer/PHPCS/PHPStan), le script refuse : propose `--replace`, qui retire
d'abord l'outil en place. Exemple : passer de PHPUnit à Pest = `add pest --replace`.

### `remove <outil>...`

`manage.php remove <outil>... [--cascade]`. Ne sont retirés que le paquet de l'outil et ceux que le
plugin a installés pour lui ; les fichiers de config créés par le plugin ne sont supprimés que s'ils n'ont
pas été modifiés. Si un autre outil en dépend (ParaTest ou Infection pour PHPUnit, Pest Mutate pour
Pest), le script refuse : propose `--cascade`.

### `list`

Lis `registry/tools.json`. Affiche d'abord les préréglages (en résolvant `extends`), puis les outils
regroupés par `group`, en marquant ceux actifs dans `.symfony-ci.json`. Rappelle que dans un groupe
`exclusive` un seul outil peut être actif (PHPUnit ou Pest, PHP-CS-Fixer ou PHPCS, Infection ou Pest
Mutate), et que Mago exclut PHP-CS-Fixer, PHPCS et PHPStan.

### `check`

Pas encore disponible (étape 3, avec le workflow GitHub Actions et le contrôle avant commit). Dis-le
simplement, sans le simuler.

### Argument inconnu

Affiche la liste des sous-commandes ci-dessus avec une ligne d'explication chacune.
