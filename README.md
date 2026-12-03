# symfony-ci — plugin Claude Code

Met en place et maintient la CI qualité/tests d'un projet Symfony : style de code, analyse statique,
tests (PHPUnit ou Pest), tests de mutation, architecture… avec GitHub Actions, et permet à Claude
de lancer ces outils avant chaque commit.

> Version 0.5.0 : détection, préréglages, ajout et retrait d'outils, workflow GitHub Actions généré,
> contrôle avant commit, `/symfony-ci check` et scripts `composer ci` pour lancer les contrôles sans Claude.

## Installation

Le dépôt est à la fois le plugin et un « marketplace » Claude Code :

```
/plugin marketplace add unAutreDev/claude-symfony-ci     # ou un chemin local
/plugin install symfony-ci@unautredev-tools
```

Prérequis côté projet : PHP ≥ 8.0 en local et Composer.

Mise à jour : `/plugin marketplace update unautredev-tools`, puis redémarrer Claude Code. La mise à jour
automatique d'un marketplace tiers est désactivée par défaut (à activer dans `/plugin` > Marketplaces).

## Commandes

| Commande | Statut | Rôle |
|---|---|---|
| `/symfony-ci` ou `/symfony-ci status` | ✅ | Détecte PHP, Symfony, composants et outils déjà en place (n'écrit rien) |
| `/symfony-ci init` | ✅ | Idem + crée/met à jour `.symfony-ci.json` |
| `/symfony-ci list` | ✅ | Liste les préréglages et le catalogue d'outils |
| `/symfony-ci preset <nom>` | ✅ | Installe un préréglage (`essentiels`, `qualite`, `complet`) |
| `/symfony-ci add <outil>...` | ✅ | Installe un ou plusieurs outils et leur config |
| `/symfony-ci remove <outil>...` | ✅ | Retire un ou plusieurs outils |
| `/symfony-ci check [--fast] [--fix]` | ✅ | Lance les outils actifs (ou leurs corrections automatiques) |
| `/symfony-ci ci` | ✅ | Régénère le workflow et les scripts `composer ci` ; règle la base des tests fonctionnels, les branches, la matrice PHP et le contrôle avant commit |

Claude montre toujours le plan (`--dry-run`) et demande confirmation avant de modifier le projet.

Les scripts s'utilisent aussi sans Claude :

```
php scripts/manage.php preset essentiels --choose=pest --dry-run
php scripts/manage.php add mago --replace           # retire PHP-CS-Fixer/PHPCS/PHPStan, installe Mago
php scripts/manage.php add pest --replace           # passe de PHPUnit à Pest
php scripts/manage.php remove phpunit --cascade     # retire aussi ParaTest/Infection qui en dépendent
```

| Option | Effet |
|---|---|
| `--dry-run` | Affiche le plan sans rien exécuter |
| `--replace` | Retire d'abord les outils incompatibles déjà en place |
| `--cascade` | Retire aussi les outils qui dépendent de celui qu'on retire |
| `--choose=a,b` | Préréglage : tranche les choix « au choix » (ex. `pest`, `phpcs`) |
| `--with=a,b` / `--without=a,b` | Préréglage : ajoute / retire des outils (`--with=mago` écarte PHP-CS-Fixer/PHPCS et PHPStan) |
| `--project=DIR` | Projet cible (défaut : dossier courant) |

## CI GitHub Actions

`.github/workflows/ci.yaml` est généré à partir de `.symfony-ci.json` et régénéré automatiquement par
`preset`, `add` et `remove`. Jobs (seulement ceux qui ont des outils) :

| Job | Contenu |
|---|---|
| **Lint** | Parallel Lint, PHP-CS-Fixer/PHPCS, Twig-CS-Fixer, linters Symfony, composer audit/normalize/unused/require-checker |
| **Analyse statique** | PHPStan, Mago, Rector (`--dry-run`), Deptrac, PHPArkitect, PHPMD |
| **Tests** | PHPUnit, Pest ou ParaTest, sur la matrice PHP ; base de données de test en service (PostgreSQL, MySQL, MariaDB ou SQLite) avec création et migrations |
| **Mutation** | Infection ou Pest Mutate avec pcov, après les tests |
| **Rapports** | PhpMetrics (rapport HTML en artefact), churn-php ; non bloquant |

- Cache Composer (clé sur tous les `composer.lock`, y compris `vendor-bin/`), PHP via `shivammathur/setup-php`.
- Dans un job, chaque outil est une étape distincte et tous s'exécutent même si l'un échoue.
- La matrice PHP part de la plus petite version compatible avec `composer.lock` (pas seulement `composer.json`).
- Webpack Encore détecté : Node.js est installé et les assets compilés avant les tests.
- Un workflow modifié à la main n'est jamais écrasé : le plugin le signale (`/symfony-ci ci --force` pour régénérer).

## Lancer les contrôles sans Claude : `composer ci`

`preset`, `add`, `remove` et `/symfony-ci ci` écrivent aussi des scripts dans le `composer.json` du
projet. Ils ne dépendent pas du plugin : toute l'équipe peut les lancer, avec ou sans Claude Code.

| Commande | Rôle |
|---|---|
| `composer ci` | Contrôles bloquants de la CI (lint, analyse statique, tests), sans mutation ni rapports |
| `composer ci:fast` | Outils rapides seulement (ceux du contrôle avant commit par défaut) |
| `composer ci:fix` | Corrections automatiques (PHP-CS-Fixer/PHPCS, Rector, Mago, composer-normalize, Twig-CS-Fixer) |
| `composer ci:<outil>` | Un seul outil, par exemple `composer ci:phpstan` ou `composer ci:infection` |

- Les scripts s'enchaînent dans l'ordre des jobs (lint, analyse, tests) et s'arrêtent au premier échec,
  contrairement à `/symfony-ci check` qui lance tout et fait un bilan.
- Le délai maximal de Composer (300 s) est désactivé pour ces scripts.
- `composer list` les affiche avec leur description (`scripts-descriptions`).
- Un script du même nom déjà présent dans `composer.json` n'est jamais écrasé, et un script du plugin
  modifié à la main n'est plus touché (ni mis à jour, ni retiré). Les scripts gérés sont listés dans
  `.symfony-ci.json` (`composerScripts`).
- Pour ne pas les avoir : `/symfony-ci ci --composer-scripts=off` (les retire) ; `on` pour les remettre.

## Contrôle avant commit

Le plugin installe un hook Claude Code : chaque `git commit` lancé par Claude dans un projet qui a un
`.symfony-ci.json` déclenche `check.php --pre-commit`. Si un outil bloquant échoue, le commit est bloqué
et Claude reçoit le rapport pour corriger.

- Par défaut, seuls les outils rapides tournent (`speed: fast`, sans composer audit qui dépend du réseau) ;
  les tests et la mutation restent en CI. Réglage : `/symfony-ci ci --pre-commit=fast|all|on|off|outil1,outil2`.
- Les commits faits à la main dans un terminal ne sont pas concernés (le hook ne voit que les commandes de Claude).

## Préréglages

| Préréglage | Outils |
|---|---|
| **Essentiels** (défaut) | PHP Parallel Lint, PHP-CS-Fixer *ou* PHPCS, PHPStan + extension Symfony, PHPUnit *ou* Pest, composer audit, linters Symfony |
| **Qualité renforcée** | Essentiels + Deptrac, Rector, Infection (PHPUnit) *ou* Pest Mutate (Pest), composer-normalize, composer-unused, Twig-CS-Fixer (si Twig) |
| **Complet** | Qualité renforcée + PHPArkitect, ComposerRequireChecker, PHPMD, ParaTest (si PHPUnit) |

PhpMetrics et churn-php restent hors préréglages (rapports à lire plutôt que contrôles bloquants).

**Mago** (optionnel) : chaîne d'outils en Rust (formateur, linter, analyseur) qui peut remplacer
PHP-CS-Fixer/PHPCS **et** PHPStan dans n'importe quel préréglage. Les deux camps s'excluent : Mago ne peut
pas être activé avec PHP-CS-Fixer, PHPCS ou PHPStan, et inversement.

## Règles appliquées

- **Exclusivités** : un seul outil par groupe exclusif (PHPUnit/Pest, PHP-CS-Fixer/PHPCS,
  Infection/Pest Mutate) ; conflits déclarés (Mago ⇄ PHP-CS-Fixer, PHPCS, PHPStan). Un ajout incompatible
  est refusé, sauf `--replace`.
- **Prérequis** : linters Symfony (`bin/console`), Twig-CS-Fixer (Twig), ParaTest et Infection (PHPUnit),
  Pest Mutate (Pest). Un retrait qui casserait un autre outil est refusé, sauf `--cascade`.
- **Retraits prudents** : seuls le paquet de l'outil et ceux que le plugin a installés pour lui sont
  retirés ; un fichier de config créé par le plugin n'est supprimé que s'il n'a pas été modifié, sinon il
  est signalé.
- **Configs** : créées depuis `templates/` seulement si l'outil n'a pas déjà de config. Une recette Flex
  passe avant : le modèle n'est écrit qu'après `composer require`, et seulement si la recette n'a pas déjà
  créé le fichier (PHPUnit, PHP-CS-Fixer). Un fichier généré et non modifié est régénéré quand le contexte
  change (ex. `mago.toml` qui passe de l'intégration PHPUnit à Pest, `phpstan.dist.neon` quand `tests/`
  apparaît).
- **Échec de Composer** : si une commande Composer échoue, `composer.json` et `composer.lock` sont
  restaurés (sinon, relancée, la commande prendrait les paquets à moitié installés pour des outils déjà
  présents et ne saurait plus les retirer). Il reste à lancer `composer install`.
- **Après un ajout** : le script indique la commande `check.php --tools=…` à lancer ; Claude la lance et
  propose `check --fix` si besoin (Rector, par exemple, trouve des corrections même sur un Symfony neuf).
- **composer-normalize** : `composer normalize` est relancé après chaque opération Composer tant que
  l'outil est actif (`composer config` et `composer require` ajoutent des clés dans le désordre).
- **Caches** : les caches à la racine (`.php-cs-fixer.cache`, `.deptrac.cache`) sont supprimés au retrait
  de l'outil ; les modèles placent les caches dans `var/` quand l'outil le permet.
- **Outils isolés** : churn-php et ComposerRequireChecker entrent en conflit de dépendances avec Symfony 7 ;
  ils sont installés dans `vendor-bin/<outil>` via `bamarni/composer-bin-plugin` (binaires dans
  `vendor/bin`, `/vendor-bin/**/vendor/` ajouté au `.gitignore`).
- **Pest** : la ligne `SHELL_VERBOSITY=-1` de la config PHPUnit de Symfony rend Pest muet ; elle est
  retirée à l'installation de Pest.

## Validation sur un Symfony neuf

Le plugin a été validé de bout en bout sur [`unAutreDev/symfony-ci-sandbox`](https://github.com/unAutreDev/symfony-ci-sandbox)
(`symfony/skeleton` 7.4, PHP 8.3 en local), avec la CI GitHub Actions verte à chaque étape :

1. Préréglage **Essentiels** (PHP-CS-Fixer, PHPStan, PHPUnit…) : jobs Lint, Analyse statique, Tests sur
   PHP 8.3, 8.4 et 8.5 (la matrice part de 8.3 car PHPUnit 12 l'exige dans `composer.lock`).
2. Ajout de Rector, Deptrac, composer-normalize, Infection et composer-unused : job Mutation (Infection
   avec pcov) compris.
3. Retrait de Deptrac et composer-unused, passage de PHPUnit à Pest (+ Pest Mutate), puis de
   PHP-CS-Fixer à PHPCS.
4. Contrôle avant commit : le hook laisse passer un projet propre et bloque un commit avec une erreur de
   style et une erreur de type ; `check --fix` corrige le style.

Le préréglage **Complet** a aussi été installé et contrôlé en local sur un second projet neuf.

Pour lancer la CI d'une branche autre que celles de `--branches` : onglet Actions > CI > *Run workflow*
(le workflow accepte `workflow_dispatch`).

## Architecture

```
.claude-plugin/
  plugin.json            manifest du plugin
  marketplace.json       permet l'installation depuis le dépôt
commands/
  symfony-ci.md          la commande /symfony-ci et l'aiguillage des sous-commandes
scripts/
  lib.php                détection, configuration, conditions et rendu des modèles (partagé)
  detect.php             détection (sortie JSON, --write pour écrire .symfony-ci.json)
  manage.php             add / remove / preset (régénère le workflow)
  check.php              lance les outils actifs (--fast, --pre-commit, --tools, --fix)
  workflow.php           génère le workflow GitHub Actions, règle le contrôle avant commit
  pre-commit-hook.php    hook Claude Code avant git commit
  check-registry.php     vérifie la cohérence du catalogue (à lancer après chaque modification)
registry/
  tools.json             catalogue : groupes, conflits, prérequis, installation, commandes, préréglages
templates/               modèles de config ({{var}}, {{#if condition}}…{{/if}})
hooks/
  hooks.json             déclare le hook PreToolUse (Bash) du contrôle avant commit
```

- **`registry/tools.json`** : chaque outil décrit son installation (`install`), ses modèles
  (`templates`), ses commandes (`run.check` / `run.fix`), sa vitesse (`speed`, pour le contrôle avant
  commit) et son job CI (`ci.job`). Ajouter un outil = ajouter une entrée (+ un modèle), puis lancer
  `php scripts/check-registry.php`.
- **`.symfony-ci.json`** (dans le projet) : outils actifs, paquets et fichiers installés par le plugin
  (avec empreinte pour les retraits), matrice PHP, base de données de CI, branches, mode avant commit
  et empreinte du workflow généré.
- **Détection** : un outil n'est reconnu que s'il est demandé directement dans `composer.json`, pas s'il
  arrive en dépendance indirecte (Rector embarque PHPStan, Pest embarque PHPUnit) ni par un fichier de
  config seul. Les outils en conflit ne sont jamais activés d'office.

## Catalogue (22 outils)

Base : PHP-CS-Fixer ou PHPCS, PHPStan (+ extensions Symfony, Doctrine et PHPUnit selon le projet),
PHPUnit ou Pest.
Optionnels : Deptrac, PHPArkitect, Rector, composer audit, linters Symfony (container/yaml/twig/xliff),
Twig-CS-Fixer, PHP Parallel Lint, **Infection** ou **Pest Mutate** (mutation), composer-normalize,
composer-unused, ComposerRequireChecker, PHPMD, PhpMetrics, churn-php, ParaTest, Mago.

Les tests de mutation (Infection, Pest Mutate) ont besoin d'un pilote de couverture (pcov ou xdebug).
