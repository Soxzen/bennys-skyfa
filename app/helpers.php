<?php
/**
 * Fonctions utilitaires communes à tout le site.
 */

declare(strict_types=1);

/** Échappe une valeur pour l'affichage HTML. */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Valeur du fichier de configuration (notation pointée : 'discord.client_id'). */
function config(string $key, mixed $default = null): mixed
{
    $value = $GLOBALS['BENNYS_CONFIG'] ?? [];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

/** Où se corrige la configuration : texte à afficher dans les messages d'erreur. */
function config_location(): string
{
    return class_exists('Installer') && Installer::onVercel()
        ? 'les variables d\'environnement du projet Vercel'
        : 'le fichier config.php';
}

/** URL absolue du site à partir d'un chemin relatif. */
function url(string $path = ''): string
{
    $base = rtrim((string) config('app.url', ''), '/');
    return $base . '/' . ltrim($path, '/');
}

/**
 * URL d'un fichier CSS/JS du site, avec sa date de modification : après une
 * mise à jour, le navigateur recharge le nouveau fichier au lieu de garder l'ancien en cache.
 */
function asset_url(string $path): string
{
    $file = BASE_PATH . '/' . ltrim($path, '/');
    // Sur Vercel, les dates des fichiers ne bougent pas : on prend l'identifiant du déploiement.
    $v = (string) (getenv('VERCEL_DEPLOYMENT_ID') ?: getenv('VERCEL_GIT_COMMIT_SHA') ?: '');
    if ($v === '') {
        $v = is_file($file) ? (string) filemtime($file) : '';
    } else {
        $v = substr(preg_replace('/\W/', '', $v) ?? '', -12);
    }
    return url($path) . ($v !== '' ? '?v=' . $v : '');
}

/** Redirection HTTP puis arrêt. */
function redirect(string $location): never
{
    header('Location: ' . $location);
    exit;
}

/** Date/heure courante au format SQL (AAAA-MM-JJ HH:MM:SS), dans le fuseau du site. */
function now(): string
{
    return date('Y-m-d H:i:s');
}

/** Jeton CSRF de la session. */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** Champ caché CSRF à placer dans chaque formulaire POST. */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** Vérifie le jeton CSRF d'une requête POST. */
function csrf_check(): bool
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && $sent !== '' && hash_equals(csrf_token(), $sent);
}

/** Message flash à afficher à la page suivante. */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/**
 * Message de succès d'une petite action, avec un bouton « Annuler »
 * (« Action faite · Annuler » plutôt qu'une confirmation). $logId : ligne
 * du journal à annuler. Le bouton n'apparaît que si l'utilisateur peut annuler.
 */
function flash_undo(string $message, ?int $logId): void
{
    $_SESSION['flash'][] = ['type' => 'success', 'message' => $message, 'undo' => $logId];
}

/** HTML d'un message flash (avec le bouton « Annuler » éventuel). */
function render_flash(array $flash): string
{
    $html = '<div class="flash flash-' . e((string) $flash['type']) . '">' . e((string) $flash['message']);
    $logId = (int) ($flash['undo'] ?? 0);
    if ($logId > 0 && class_exists('Undo')) {
        $row = Undo::entry($logId);
        if ($row !== null && $row['undone_at'] === null && Undo::canUndo($row)) {
            $html .= '<form class="flash-undo" method="post" action="' . e(url('reglages/journal.php')) . '">'
                . csrf_field()
                . '<input type="hidden" name="action" value="undo">'
                . '<input type="hidden" name="id" value="' . $logId . '">'
                . '<input type="hidden" name="back" value="' . e((string) ($_SERVER['REQUEST_URI'] ?? '')) . '">'
                . '<button class="btn btn-small" type="submit">Annuler</button></form>';
        }
    }
    return $html . '</div>';
}

/** Récupère et vide les messages flash. */
function take_flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

/** L'URL actuelle est-elle servie en HTTPS ? */
function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/** Démarre la session avec des cookies sûrs. */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    // Sessions en base dès que la configuration existe (indispensable sur Vercel).
    if (class_exists('Installer') && class_exists('DbSession') && Installer::hasConfig()) {
        DbSession::register();
    }
    session_name('bennys_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/** Affiche le haut d'une page HTML. */
function render_header(string $title, array $options = []): void
{
    $theme = $options['theme'] ?? 'auto';
    ?><!DOCTYPE html>
<html lang="fr" data-theme="<?= e($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?> · Benny's</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Anton&amp;family=Barlow+Condensed:ital,wght@0,600;0,700;0,800;1,600;1,700&amp;family=Inter:wght@400;500;600;700&amp;family=JetBrains+Mono:wght@500;700&amp;display=swap">
    <link rel="stylesheet" href="<?= e($options['css'] ?? asset_url('assets/css/app.css')) ?>">
    <script>try { if (localStorage.getItem('bennys-sidebar') === 'collapsed') document.documentElement.classList.add('sb-collapsed'); } catch (e) {}</script>
</head>
<body>
<?php
    foreach (take_flashes() as $flash) {
        echo render_flash($flash);
    }
}

/** Affiche le bas d'une page HTML. */
function render_footer(): void
{
    echo "\n</body>\n</html>\n";
}

/** Page simple de message (erreur, accès refusé…), puis arrêt. */
function render_message(string $title, string $message, int $status = 200, ?string $linkUrl = null, string $linkLabel = 'Retour'): never
{
    http_response_code($status);
    render_header($title);
    echo '<main class="center-box"><div class="card">';
    echo '<h1>' . e($title) . '</h1>';
    echo '<p>' . $message . '</p>';
    if ($linkUrl !== null) {
        echo '<p><a class="btn" href="' . e($linkUrl) . '">' . e($linkLabel) . '</a></p>';
    }
    echo '</div></main>';
    render_footer();
    exit;
}

/**
 * Montant saisi (« 55 000 », « 55000 $ », « 55.000 ») → entier, ou null si vide/invalide.
 * Les montants du site sont des entiers sans décimales.
 */
function parse_amount(string $raw): ?int
{
    $s = preg_replace('/[\s\x{00A0}\x{202F}$€.]/u', '', $raw) ?? '';
    if ($s === '' || !preg_match('/^\d{1,15}$/', $s)) {
        return null;
    }
    return (int) $s;
}

/**
 * Durée saisie en heures → minutes, ou null si vide/invalide.
 * Accepte « 10 », « 10,5 », « 10.5 », « 10h30 », « 10 h 30 », « 10:30 ».
 */
function parse_hours(string $raw): ?int
{
    $s = strtolower(preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $raw) ?? '');
    if ($s === '') {
        return null;
    }
    if (preg_match('/^(\d{1,3})(?:[h:](\d{1,2})?)?$/', $s, $m)) {
        $minutes = (int) ($m[2] ?? 0);
        return $minutes > 59 ? null : (int) $m[1] * 60 + $minutes;
    }
    if (preg_match('/^(\d{1,3})[.,](\d{1,2})$/', $s, $m)) {
        return (int) round((float) ($m[1] . '.' . $m[2]) * 60);
    }
    return null;
}

/** Garde la saisie et les erreurs d'un formulaire pour la page suivante. */
function keep_old(array $input, array $errors = []): void
{
    unset($input['_csrf']);
    $_SESSION['old_input'] = ['input' => $input, 'errors' => $errors];
}

/** Récupère (et vide) la saisie gardée : ['input' => [...], 'errors' => [...]]. */
function take_old(): array
{
    $old = $_SESSION['old_input'] ?? ['input' => [], 'errors' => []];
    unset($_SESSION['old_input']);
    return $old;
}
