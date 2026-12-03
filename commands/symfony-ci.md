---
description: Met en place et maintient la CI qualité/tests d'un projet Symfony (détection, préréglages, ajout/retrait d'outils, contrôle avant commit)
argument-hint: "[init | status | list | preset <nom> | add <outil>... | remove <outil>... | check [--fix] | ci]"
allowed-tools: Bash(php:*), Bash(git status:*), Bash(git diff:*), Read, Glob
---

# /symfony-ci

Tu aides l'utilisateur à mettre en place et maintenir la CI qualité/tests de son projet Symfony.
Réponds dans la langue de l'utilisateur (français par défaut).

Arguments reçus : `$ARGUMENTS`

## Ressources du plugin

- Détection : `php "${CLAUDE_PLUGIN_ROOT}/scripts/detect.php" "$PWD" [--write]` (sortie JSON)
- Gestion des outils : `php "${CLAUDE_PLUGIN_ROOT}/scripts/manage.php" <action> ... --project="$PWD"`
- Contrôle : `php "${CLAUDE_PLUGIN_ROOT}/scripts/check.php" [--all|--fast|--pre-commit|--tools=a,b] [--fix] --project="$PWD"`
- Workflow CI et contrôle avant commit : `php "${CLAUDE_PLUGIN_ROOT}/scripts/workflow.php" [options] --project="$PWD"`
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
- Après un `preset` ou un `add` réussi, lance tout de suite le contrôle des outils ajoutés
  (`check.php --tools=<outils ajoutés>`) : sur un projet existant (et même sur un Symfony neuf),
  Rector, composer-normalize ou PHPStan trouvent souvent des choses à corriger, et la CI serait rouge au
  premier push. Montre ce qui échoue ; si c'est corrigeable (`check --fix`), propose-le et, avec l'accord de
  l'utilisateur, applique-le puis montre le `git diff --stat`. Pour PHPStan, propose de corriger le code
  ou de baisser `level` dans `phpstan.dist.neon`, jamais une baseline sans son accord. Pour
  ComposerRequireChecker, les symboles inconnus viennent de paquets utilisés directement mais installés
  seulement en dépendance indirecte (sur un Symfony neuf : `symfony/http-foundation`,
  `symfony/http-kernel`, `symfony/routing` via `symfony/framework-bundle`) : propose de les ajouter à
  `require` avec `composer require` (même contrainte de version que les autres composants Symfony).
- `preset`, `add` et `remove` mettent aussi à jour les scripts Composer du projet (`composer ci`,
  `ci:fast`, `ci:fix`, `ci:<outil>`), qui lancent les contrôles sans Claude : mentionne-les dans le résumé.
- `preset`, `add` et `remove` régénèrent eux-mêmes le workflow GitHub Actions
  (`.github/workflows/ci.yaml` par défaut). S'il a été modifié à la main, il n'est pas écrasé : relaie
  le message et propose `/symfony-ci ci --force` (après avoir montré ce qui serait perdu avec `git diff`).
- Un hook du plugin lance le contrôle avant commit à chaque `git commit` que tu exécutes. S'il bloque,
  corrige (commence par `check.php --fix` pour le style), relance le contrôle, puis refais le commit.
  Ne contourne jamais le hook (`--no-verify`, désactivation, commit hors Bash) sans l'accord explicite
  de l'utilisateur.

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

### `check [--fast | --all | --pre-commit | <outil>...] [--fix]`

Lance `check.php` (par défaut `--all` ; avec des noms d'outils, `--tools=a,b`). Résume le tableau final :
outils en échec, avec l'essentiel de leur sortie, et ce qui est corrigeable automatiquement. Avec
`--fix`, lance les corrections (PHP-CS-Fixer, PHPCS, Rector, Mago, composer-normalize, Twig-CS-Fixer)
puis relance le contrôle des mêmes outils et montre le `git diff --stat`. Les tests de mutation sont
ignorés en local sans pcov/xdebug (ils tournent en CI).

### `ci [--database=…] [--branches=…] [--php=…] [--pre-commit=…] [--composer-scripts=…] [--force]`

Lance `workflow.php` :
- sans option : (ré)génère le workflow à partir de `.symfony-ci.json` ;
- `--database=postgresql|mysql|mariadb|sqlite|none` : base pour les tests fonctionnels (WebTestCase) en
  CI ; par défaut celle de `DATABASE_URL` si Doctrine et BrowserKit sont présents ;
- `--branches=main,develop` : branches dont les push lancent la CI (les pull requests la lancent toujours) ;
- `--php=8.3,8.4` : matrice des tests (bornée par ce qu'exige `composer.lock`) ;
- `--pre-commit=on|off|fast|all|outil1,outil2` : contrôle avant commit (par défaut `fast` = outils
  rapides, sans les tests) ;
- `--composer-scripts=on|off` : ajoute ou retire les scripts `composer ci`, `ci:fast`, `ci:fix` et
  `ci:<outil>` (sans l'option, ils sont mis à jour avec le workflow) ;
- `--dry-run` montre le YAML sans l'écrire ; `--force` écrase un workflow modifié à la main.

Rappelle de commiter `.github/workflows/ci.yaml`, `.symfony-ci.json` et `composer.json`.

### Argument inconnu

Affiche la liste des sous-commandes ci-dessus avec une ligne d'explication chacune.
