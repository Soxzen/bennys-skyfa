<?php
/**
 * Session de l'utilisateur connecté : connexion, déconnexion, super-administrateur,
 * et contrôle d'accès aux pages (dossier validé obligatoire, voir Signup).
 * Les permissions par grade sont dans Permissions.
 */

declare(strict_types=1);

final class Auth
{
    private static ?array $account = null;
    private static bool $loaded = false;

    /** Compte connecté, ou null. */
    public static function account(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = (int) ($_SESSION['account_id'] ?? 0);
            if ($id > 0) {
                $row = Database::fetch('SELECT * FROM accounts WHERE id = ?', [$id]);
                self::$account = ($row && !(int) $row['is_blocked']) ? $row : null;
                if (self::$account === null) {
                    unset($_SESSION['account_id']);
                }
            }
        }
        return self::$account;
    }

    public static function check(): bool
    {
        return self::account() !== null;
    }

    public static function id(): ?int
    {
        $account = self::account();
        return $account ? (int) $account['id'] : null;
    }

    public static function isSuperAdmin(): bool
    {
        return (bool) (self::account()['is_superadmin'] ?? false);
    }

    /** Exige une connexion, sinon renvoie vers l'accueil (page de connexion). */
    public static function requireLogin(): array
    {
        $account = self::account();
        if ($account === null) {
            redirect(url(''));
        }
        return $account;
    }

    /**
     * Exige un compte qui a accès au site : personnage validé, ou
     * super-administrateur / grade externe. Sinon, direction le dossier
     * d'inscription (ou la page d'attente).
     */
    public static function requireAccess(): array
    {
        $account = self::requireLogin();
        if (!Signup::hasAccess($account)) {
            redirect(url('inscription/'));
        }
        return $account;
    }

    /**
     * Crée ou met à jour le compte à partir du profil Discord
     * (nom et avatar rafraîchis à chaque connexion). Renvoie l'id du compte.
     */
    public static function upsertFromDiscord(array $user): int
    {
        $discordId  = (string) $user['id'];
        $username   = (string) ($user['username'] ?? 'inconnu');
        $globalName = isset($user['global_name']) ? (string) $user['global_name'] : null;
        $avatar     = Discord::avatarUrl($user);
        $now        = now();

        $existing = Database::fetch('SELECT id FROM accounts WHERE discord_id = ?', [$discordId]);
        if ($existing) {
            // La photo affichée reste celle choisie par la personne, s'il y en a une.
            Database::query(
                "UPDATE accounts SET discord_username = ?, discord_global_name = ?, discord_avatar_url = ?,
                        avatar_url = COALESCE(NULLIF(custom_avatar_url, ''), ?), last_login_at = ? WHERE id = ?",
                [$username, $globalName, $avatar, $avatar, $now, $existing['id']]
            );
            return (int) $existing['id'];
        }

        Database::query(
            'INSERT INTO accounts (discord_id, discord_username, discord_global_name, avatar_url, discord_avatar_url, created_at, last_login_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$discordId, $username, $globalName, $avatar, $avatar, $now, $now]
        );
        return Database::lastId();
    }

    /**
     * Photo de profil choisie par la personne (lien https vers une image, hors
     * Discord dont les liens expirent). Vide : retour à l'avatar Discord.
     * Seul le propriétaire du compte (ou le super-admin) peut la changer.
     */
    public static function setCustomAvatar(array $actor, int $accountId, string $raw): string
    {
        if ((int) $actor['id'] !== $accountId && (int) ($actor['is_superadmin'] ?? 0) !== 1) {
            throw new DomainException('Seule la personne concernée peut changer sa photo de profil.');
        }
        $acc = Database::fetch('SELECT id, avatar_url, discord_avatar_url, custom_avatar_url FROM accounts WHERE id = ?', [$accountId]);
        if ($acc === null) {
            throw new DomainException('Compte introuvable.');
        }
        $url = trim($raw);
        if ($url !== '' && ($msg = self::checkAvatarUrl($url)) !== null) {
            throw new FormError(['photo_url' => $msg]);
        }
        $custom = $url === '' ? null : $url;
        if ($custom === ($acc['custom_avatar_url'] === '' ? null : $acc['custom_avatar_url'])) {
            return 'Aucun changement.';
        }
        $discord = (string) ($acc['discord_avatar_url'] ?? '') !== '' ? (string) $acc['discord_avatar_url'] : (string) $acc['avatar_url'];
        $shown = $custom ?? $discord;
        Database::query('UPDATE accounts SET custom_avatar_url = ?, avatar_url = ? WHERE id = ?', [$custom, $shown, $accountId]);
        ActivityLog::record('account.avatar', 'accounts', $accountId,
            ['custom_avatar_url' => $acc['custom_avatar_url'], 'avatar_url' => $acc['avatar_url']],
            ['custom_avatar_url' => $custom, 'avatar_url' => $shown],
            $custom === null ? 'Photo de profil : retour à l\'avatar Discord' : 'Photo de profil changée');
        self::$loaded = false;
        return $custom === null ? 'Photo de profil : tu retrouves ton avatar Discord.' : 'Photo de profil enregistrée.';
    }

    /** Lien de photo de profil : https, hors Discord, 500 caractères au plus. Null si correct. */
    public static function checkAvatarUrl(string $url): ?string
    {
        if (strlen($url) > 500) {
            return 'Le lien est trop long (500 caractères au maximum).';
        }
        $parts = parse_url($url);
        if ($parts === false || !filter_var($url, FILTER_VALIDATE_URL) || empty($parts['host'])) {
            return 'Ce n\'est pas un lien valide.';
        }
        if (strtolower($parts['scheme'] ?? '') !== 'https') {
            return 'Le lien doit commencer par https://.';
        }
        $host = strtolower($parts['host']);
        foreach (['discord.com', 'discordapp.com', 'discordapp.net', 'discord.gg'] as $blocked) {
            if ($host === $blocked || str_ends_with($host, '.' . $blocked)) {
                return 'Les liens Discord expirent : laisse vide pour garder ton avatar Discord, ou héberge l\'image ailleurs (Imgur par exemple).';
            }
        }
        return null;
    }

    /** Ouvre la session pour ce compte. */
    public static function login(int $accountId): void
    {
        session_regenerate_id(true);
        $_SESSION['account_id'] = $accountId;
        self::$loaded = false;
    }

    /** Ferme la session. */
    public static function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        self::$account = null;
        self::$loaded = true;
    }
}
