<?php
/**
 * Retour de Discord après autorisation.
 *   1. Vérifie le paramètre state (protection CSRF).
 *   2. Échange le code contre un jeton, lit le profil et la liste des serveurs.
 *   3. Refuse l'accès si l'utilisateur n'est pas membre du serveur du Benny's.
 *   4. Crée ou met à jour le compte (nom, avatar), ouvre la session.
 *   5. Pendant l'installation : la première personne devient super-administrateur.
 *   6. Oriente vers l'accueil, le dossier d'inscription ou la page d'attente.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$retry = url('auth/login.php');

// L'utilisateur a refusé l'autorisation sur Discord.
if (isset($_GET['error'])) {
    render_message('Connexion annulée', 'La connexion Discord a été annulée.', 200, url(''), 'Retour à l\'accueil');
}

$expected = (string) ($_SESSION['oauth_state'] ?? '');
unset($_SESSION['oauth_state']);
$state = (string) ($_GET['state'] ?? '');
$code  = (string) ($_GET['code'] ?? '');

if ($expected === '' || $state === '' || !hash_equals($expected, $state) || $code === '') {
    render_message('Connexion expirée', 'La demande de connexion a expiré ou est invalide. Recommence.', 400, $retry, 'Se reconnecter');
}

try {
    $token    = Discord::exchangeCode($code);
    $user     = Discord::user($token);
    $isMember = Discord::isMemberOfConfiguredGuild($token);
} catch (Throwable $e) {
    error_log('[Bennys] Connexion Discord : ' . $e->getMessage());
    $explained = Discord::explain($e);
    if (!str_contains($explained, 'Réessaie') && !str_contains($explained, 'expiré')) {
        Discord::recordError($explained); // erreur de configuration : le super-admin la verra sur le site
    }
    $detail = config('app.debug') ? '<br><small>' . e($e->getMessage()) . '</small>' : '';
    render_message('Erreur Discord', e($explained) . (str_contains($explained, 'configuration') || str_contains($explained, 'portail') ? '<br>Préviens l\'administrateur du site.' : '') . $detail, 502, $retry, 'Réessayer');
}

// Le super-admin passe même s'il n'est pas sur le serveur : il doit pouvoir corriger un mauvais ID de serveur.
$known = Database::fetch('SELECT id, is_superadmin FROM accounts WHERE discord_id = ?', [(string) ($user['id'] ?? '')]);
$superBypass = !$isMember && $known !== null && (int) $known['is_superadmin'] === 1;
if ($superBypass) {
    Discord::recordError('Le super-administrateur n\'est pas membre du serveur configuré (guild_id ' . (string) config('discord.guild_id') . '). Si personne ne peut se connecter, cet identifiant est sans doute faux.');
}

if (!$isMember && !$superBypass) {
    $who = e((string) (($user['global_name'] ?? '') ?: ($user['username'] ?? '')));
    render_message(
        'Accès refusé',
        'Ce site est réservé aux membres du serveur Discord du Benny\'s.<br>'
        . 'Tu es connecté à Discord en tant que <strong>' . $who . '</strong>, et ce compte n\'est pas sur le serveur.<br>'
        . 'Rejoins le serveur avec ce compte (ou connecte-toi à Discord avec le bon compte), puis reconnecte-toi ici.<br>'
        . '<small>Tu es pourtant bien sur le serveur ? L\'identifiant du serveur dans la configuration du site est peut-être faux : préviens l\'administrateur.</small>',
        403,
        $retry,
        'Se reconnecter'
    );
}

$accountId = Auth::upsertFromDiscord($user);

$account = Database::fetch('SELECT is_blocked FROM accounts WHERE id = ?', [$accountId]);
if ((int) ($account['is_blocked'] ?? 0) === 1) {
    render_message('Accès désactivé', 'Ton accès au site a été désactivé. Contacte la direction du Benny\'s.', 403);
}

// Installation : la première personne qui se connecte devient super-administrateur.
$promoted = false;
if (Installer::state() === Installer::STATE_ADMIN) {
    $promoted = Installer::claimFirstAdmin($accountId);
}

Auth::login($accountId);
if (!$superBypass) {
    Discord::clearError();
} else {
    flash('error', 'Attention : ton compte Discord n\'est pas membre du serveur configuré dans le site. Si personne d\'autre ne peut se connecter, vérifie l\'ID du serveur Discord dans ' . config_location() . '.');
}

if ($promoted) {
    flash('success', 'Installation terminée : tu es super-administrateur. L\'assistant est maintenant verrouillé.');
} elseif (Installer::state() !== Installer::STATE_LOCKED) {
    // Quelqu'un d'autre a été plus rapide pendant l'installation : on reste cohérent.
    redirect(url('install/'));
}

// Accès au site, ou dossier d'inscription / page d'attente.
$account = Auth::account();
redirect($account !== null && Signup::hasAccess($account) ? url('') : url('inscription/'));
