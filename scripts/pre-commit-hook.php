<?php

/**
 * symfony-ci : hook Claude Code (PreToolUse sur Bash).
 *
 * Quand Claude lance « git commit » dans un projet qui a un .symfony-ci.json, lance les outils du
 * contrôle avant commit (preCommit dans .symfony-ci.json, outils rapides par défaut). Si un outil
 * bloquant échoue, le commit est bloqué (code 2) et le rapport est renvoyé à Claude pour qu'il corrige.
 *
 * Désactivation pour un projet : /symfony-ci ci --pre-commit=off (preCommit.enabled = false).
 */

declare(strict_types=1);

$input = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($input) || ($input['tool_name'] ?? '') !== 'Bash') {
    exit(0);
}
$command = (string) ($input['tool_input']['command'] ?? '');
$cwd = (string) ($input['cwd'] ?? getcwd());

// « git commit », y compris « git -C dir commit », « cd dir && git commit », après ; && || |
if (!preg_match('/(?:^|[;&|(]\s*|\s)git\s+((?:-[Cc]\s+\S+\s+|-\S+\s+)*)commit(?:\s|$)/', $command, $m, PREG_OFFSET_CAPTURE)) {
    exit(0);
}
$before = substr($command, 0, $m[0][1]);
$dir = $cwd;
if (preg_match_all('/(?:^|[;&|]\s*)cd\s+("[^"]+"|\'[^\']+\'|[^\s;&|]+)/', $before, $cds)) {
    $target = trim(end($cds[1]), '"\'');
    $dir = str_starts_with($target, '/') ? $target : (str_starts_with($target, '~') ? (getenv('HOME') . substr($target, 1)) : $cwd . '/' . $target);
}
if (preg_match('/-C\s+("[^"]+"|\'[^\']+\'|\S+)/', $m[1][0], $c)) {
    $target = trim($c[1], '"\'');
    $dir = str_starts_with($target, '/') ? $target : $dir . '/' . $target;
}
$dir = realpath($dir) ?: $dir;

// Projet : premier dossier parent qui contient .symfony-ci.json (sans dépasser la racine git)
$projectDir = null;
for ($d = $dir; $d !== '' && $d !== '/' && $d !== '.'; $d = dirname($d)) {
    if (is_file($d . '/.symfony-ci.json')) {
        $projectDir = $d;
        break;
    }
    if (is_dir($d . '/.git')) {
        break;
    }
}
if ($projectDir === null) {
    exit(0);
}

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/check.php') . ' --pre-commit --project=' . escapeshellarg($projectDir) . ' 2>&1';
exec($cmd, $output, $code);

if ($code === 0) {
    exit(0);
}
if ($code !== 1) {
    // Erreur d'usage ou de configuration : on prévient sans bloquer
    fwrite(STDERR, "symfony-ci : le contrôle avant commit n'a pas pu s'exécuter :\n" . implode("\n", array_slice($output, -20)) . "\n");
    exit(1);
}

$report = implode("\n", array_slice($output, -80));
$checkScript = __DIR__ . '/check.php';
fwrite(STDERR, <<<TXT
symfony-ci : commit bloqué, le contrôle avant commit a échoué.

{$report}

Corrige les erreurs (pour le style : php "{$checkScript}" --fix --project="{$projectDir}", ou /symfony-ci check --fix),
relance /symfony-ci check, puis refais le commit. Ne contourne pas ce contrôle (pas de --no-verify ni de désactivation)
sans l'accord explicite de l'utilisateur.
TXT);
exit(2);
