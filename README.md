# symfony-ci — plugin Claude Code

Met en place et maintient la CI qualité/tests d'un projet Symfony : style de code, analyse statique,
tests (PHPUnit ou Pest), tests de mutation, architecture… avec GitHub Actions, et permet à Claude
de lancer ces outils avant chaque commit.

> Version 0.1.0 : squelette + détection. `add`/`remove` (étape 2) et workflow/hook/`check` (étape 3) à venir.

## Installation

Le dépôt est à la fois le plugin et un « marketplace » Claude Code :

```
/plugin marketplace add unAutreDev/claude-symfony-ci     # ou un chemin local
/plugin install symfony-ci@unautredev-tools
```

Prérequis côté projet : PHP ≥ 8.0 en local et Composer.

## Commandes

| Commande | Statut | Rôle |
|---|---|---|
| `/symfony-ci` ou `/symfony-ci status` | ✅ | Détecte PHP, Symfony, composants et outils déjà en place (n'écrit rien) |
| `/symfony-ci init` | ✅ | Idem + crée/met à jour `.symfony-ci.json` |
| `/symfony-ci list` | ✅ | Liste le catalogue d'outils |
| `/symfony-ci add <outil>` / `remove <outil>` | étape 2 | Installe/retire le paquet, sa config, et met à jour le workflow |
| `/symfony-ci check` | étape 3 | Lance les outils configurés (aussi utilisé par le hook avant commit) |

## Architecture

```
.claude-plugin/
  plugin.json          manifest du plugin
  marketplace.json     permet l'installation depuis le dépôt
commands/
  symfony-ci.md        la commande /symfony-ci et l'aiguillage des sous-commandes
scripts/
  detect.php           détection (sortie JSON, --write pour écrire .symfony-ci.json)
  check-registry.php   vérifie la cohérence du catalogue (à lancer après chaque modification)
registry/
  tools.json           catalogue des outils (groupes, conflits, prérequis, préréglages)
```

Points d'extension prévus :

- **`registry/tools.json`** : chaque outil a un `group` (les groupes `exclusive` n'autorisent qu'un outil :
  PHPUnit *ou* Pest, PHP-CS-Fixer *ou* PHPCS) et un `tier` (`base`/`optional`). L'étape 2 y ajoutera
  pour chaque outil l'installation, les modèles de config, la commande à lancer et son job CI.
  Ajouter un outil = ajouter une entrée, puis lancer `php scripts/check-registry.php`.
- **Détection** : un outil n'est reconnu que s'il est demandé directement dans `composer.json` (ou si son
  fichier de config existe), pas s'il arrive en dépendance indirecte (Rector embarque PHPStan, Pest
  embarque PHPUnit). Les outils en conflit ne sont jamais activés d'office.
- **`.symfony-ci.json`** (dans le projet) : source de vérité des outils activés, de la matrice PHP et du
  mode avant commit (`preCommit.tools` : `fast`, `all` ou liste d'ids). Le workflow et le hook seront
  générés à partir de ce fichier.

## Préréglages

| Préréglage | Outils |
|---|---|
| **Essentiels** (défaut) | PHP Parallel Lint, PHP-CS-Fixer *ou* PHPCS, PHPStan + extension Symfony, PHPUnit *ou* Pest, composer audit, linters Symfony |
| **Qualité renforcée** | Essentiels + Deptrac, Rector, Infection, composer-normalize, composer-unused, Twig-CS-Fixer (si Twig) |
| **Complet** | Qualité renforcée + PHPArkitect, ComposerRequireChecker, PHPMD, ParaTest |

À l'init, le plugin propose un préréglage puis on ajuste outil par outil avec `add`/`remove`.
PhpMetrics et churn-php restent hors préréglages (rapports à lire plutôt que contrôles bloquants).

**Mago** (optionnel) : chaîne d'outils en Rust (formateur, linter, analyseur) qui peut remplacer
PHP-CS-Fixer/PHPCS **et** PHPStan dans n'importe quel préréglage. Les deux camps s'excluent : Mago ne peut
pas être activé avec PHP-CS-Fixer, PHPCS ou PHPStan, et inversement (champ `conflicts` du catalogue).

## Catalogue (21 outils)

Base : PHP-CS-Fixer ou PHPCS, PHPStan (+ extension Symfony), PHPUnit ou Pest.
Optionnels : Deptrac, PHPArkitect, Rector, composer audit, linters Symfony (container/yaml/twig),
Twig-CS-Fixer, PHP Parallel Lint, **Infection** (mutation), composer-normalize, composer-unused,
ComposerRequireChecker, PHPMD, PhpMetrics, churn-php, ParaTest, Mago.
