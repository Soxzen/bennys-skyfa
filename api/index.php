<?php
/**
 * Point d'entrée unique sur Vercel.
 *
 * vercel.json envoie toutes les requêtes (sauf /assets/) vers ce fichier,
 * qui exécute la page PHP demandée comme le ferait Apache :
 *   /                    → index.php
 *   /compta/             → compta/index.php
 *   /compta              → redirection vers /compta/
 *   /auth/callback.php   → auth/callback.php
 * Les dossiers internes (app, sql, docs, api) et les fichiers commençant
 * par « _ » ou « . » ne sont jamais servis.
 *
 * En local (Laragon / Apache), ce fichier n'est pas utilisé.
 */

declare(strict_types=1);

$__root = dirname(__DIR__);
$__path = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
$__path = '/' . ltrim(str_replace('\\', '/', $__path), '/');

$__notFound = static function (): never {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Page introuvable.';
    exit;
};

// Chemins suspects ou internes.
if (str_contains($__path, '..') || str_contains($__path, "\0")) {
    $__notFound();
}
$__segments = array_values(array_filter(explode('/', $__path), 'strlen'));
$__first = $__segments[0] ?? '';
if (in_array($__first, ['app', 'sql', 'docs', 'api', 'vendor', 'node_modules'], true)) {
    $__notFound();
}
foreach ($__segments as $__s) {
    if ($__s[0] === '.' || $__s[0] === '_') {
        $__notFound();
    }
}

// Dossier : index.php (avec « / » final, pour que les liens relatifs fonctionnent).
$__target = $__root . $__path;
if (is_dir($__target)) {
    if (!str_ends_with($__path, '/')) {
        $__query = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY);
        header('Location: ' . $__path . '/' . ($__query !== '' ? '?' . $__query : ''), true, 301);
        exit;
    }
    $__path .= 'index.php';
    $__target = $__root . $__path;
}

if (!str_ends_with($__path, '.php') || !is_file($__target) || $__path === '/config.php') {
    $__notFound();
}

// Variables vues par la page, comme sous Apache.
$_SERVER['SCRIPT_FILENAME'] = $__target;
$_SERVER['SCRIPT_NAME']     = $__path;
$_SERVER['PHP_SELF']        = $__path;
$_SERVER['DOCUMENT_ROOT']   = $__root;
chdir(dirname($__target));

$__file = $__target;
unset($__root, $__path, $__notFound, $__segments, $__first, $__s, $__target, $__query);

require $__file;
