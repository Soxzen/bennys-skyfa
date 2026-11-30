<?php
/**
 * Connexion Discord (OAuth2, portées identify et guilds).
 * Aucun bot : une simple application Discord suffit.
 */

declare(strict_types=1);

final class Discord
{
    private const API       = 'https://discord.com/api/v10';
    private const AUTHORIZE = 'https://discord.com/oauth2/authorize';
    private const CDN       = 'https://cdn.discordapp.com';

    /**
     * Problème visible dans la configuration Discord (fichier config.php ou variables d'environnement Vercel),
     * ou null si elle a l'air correcte. Les identifiants Discord sont des nombres
     * de 17 à 20 chiffres.
     */
    public static function configProblem(): ?string
    {
        $snowflake = fn ($v) => is_string($v) || is_int($v) ? preg_match('/^\d{17,20}$/', (string) $v) === 1 : false;
        if (!$snowflake(config('discord.client_id'))) {
            return 'L\'identifiant de l\'application Discord (client_id) est vide ou mal formé : ce doit être un nombre de 17 à 20 chiffres.';
        }
        if (trim((string) config('discord.client_secret', '')) === '') {
            return 'Le secret de l\'application Discord (client_secret) est vide.';
        }
        if (!$snowflake(config('discord.guild_id'))) {
            return 'L\'identifiant du serveur Discord (guild_id) est vide ou mal formé : ce doit être un nombre de 17 à 20 chiffres.';
        }
        return null;
    }

    /**
     * Vérifie une fois (par identifiant) que l'application Discord existe :
     * un client_id bien formé mais faux ferait sinon afficher une erreur sur le site de Discord.
     * Renvoie un message si Discord répond que l'application n'existe pas, null sinon
     * (y compris si Discord est injoignable : on laisse alors la connexion se tenter).
     */
    public static function checkApplication(): ?string
    {
        $id = (string) config('discord.client_id');
        $mark = hash('sha256', $id);
        try {
            if (Settings::get('discord_app_checked', '') === $mark) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }
        try {
            self::request('GET', self::API . '/applications/' . rawurlencode($id) . '/rpc');
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'HTTP 404') || str_contains($e->getMessage(), 'HTTP 400')) {
                return 'Discord ne connaît aucune application avec l\'identifiant (client_id) de la configuration du site.';
            }
            return null;
        }
        Settings::set('discord_app_checked', $mark);
        return null;
    }

    /** Note la dernière erreur de connexion due à la configuration (affichée au super-admin). */
    public static function recordError(string $message): void
    {
        try {
            Settings::set('discord_last_error', json_encode(['at' => now(), 'message' => $message], JSON_UNESCAPED_UNICODE));
        } catch (Throwable) {
            // la base peut être inaccessible : rien de plus à faire
        }
    }

    public static function clearError(): void
    {
        try {
            if (Settings::get('discord_last_error', '') !== '') {
                Settings::set('discord_last_error', '');
            }
        } catch (Throwable) {
        }
    }

    /** Dernière erreur notée : ['at' => …, 'message' => …] ou null. */
    public static function lastError(): ?array
    {
        $raw = (string) Settings::get('discord_last_error', '');
        $data = $raw === '' ? null : json_decode($raw, true);
        return is_array($data) && isset($data['message']) ? $data : null;
    }

    /** Message lisible pour une erreur renvoyée par Discord pendant la connexion. */
    public static function explain(Throwable $e): string
    {
        $m = mb_strtolower($e->getMessage());
        if (str_contains($m, 'invalid_client') || str_contains($m, 'invalid client') || str_contains($m, 'unknown application')) {
            return 'Discord refuse l\'application : l\'identifiant (client_id) ou le secret (client_secret) de la configuration du site est faux.';
        }
        if (str_contains($m, 'redirect_uri')) {
            return 'L\'URL de redirection ne correspond pas : déclare ' . self::redirectUri() . ' dans le portail développeur Discord, et vérifie l\'URL du site dans la configuration du site.';
        }
        if (str_contains($m, 'invalid_grant')) {
            return 'Le code de connexion a expiré ou a déjà servi. Recommence la connexion.';
        }
        return 'La connexion avec Discord a échoué. Réessaie dans un instant.';
    }

    /** URL de redirection à déclarer dans le portail développeur Discord. */
    public static function redirectUri(): string
    {
        return url('auth/callback.php');
    }

    /** URL d'autorisation Discord vers laquelle on envoie l'utilisateur. */
    public static function authorizeUrl(string $state): string
    {
        return self::AUTHORIZE . '?' . http_build_query([
            'client_id'     => config('discord.client_id'),
            'redirect_uri'  => self::redirectUri(),
            'response_type' => 'code',
            'scope'         => 'identify guilds',
            'state'         => $state,
            'prompt'        => 'none',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Échange le code reçu contre un jeton d'accès. */
    public static function exchangeCode(string $code): string
    {
        $response = self::request('POST', self::API . '/oauth2/token', [
            'Content-Type: application/x-www-form-urlencoded',
        ], http_build_query([
            'client_id'     => config('discord.client_id'),
            'client_secret' => config('discord.client_secret'),
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => self::redirectUri(),
        ]));

        if (empty($response['access_token'])) {
            throw new RuntimeException('Discord n\'a pas renvoyé de jeton d\'accès.');
        }
        return (string) $response['access_token'];
    }

    /** Profil de l'utilisateur connecté. */
    public static function user(string $token): array
    {
        return self::request('GET', self::API . '/users/@me', ['Authorization: Bearer ' . $token]);
    }

    /** Liste des serveurs de l'utilisateur. */
    public static function guilds(string $token): array
    {
        return self::request('GET', self::API . '/users/@me/guilds', ['Authorization: Bearer ' . $token]);
    }

    /** L'utilisateur est-il membre du serveur configuré ? */
    public static function isMemberOfConfiguredGuild(string $token): bool
    {
        $guildId = (string) config('discord.guild_id');
        foreach (self::guilds($token) as $guild) {
            if ((string) ($guild['id'] ?? '') === $guildId) {
                return true;
            }
        }
        return false;
    }

    /** URL de l'avatar Discord (avatar par défaut de Discord s'il n'y en a pas). */
    public static function avatarUrl(array $user): string
    {
        $id = (string) ($user['id'] ?? '0');

        if (!empty($user['avatar'])) {
            $hash = (string) $user['avatar'];
            $ext  = str_starts_with($hash, 'a_') ? 'gif' : 'png';
            return self::CDN . "/avatars/{$id}/{$hash}.{$ext}?size=128";
        }

        // Nouveaux noms d'utilisateur : (id >> 22) % 6 ; anciens : discriminant % 5.
        $discriminator = (string) ($user['discriminator'] ?? '0');
        $index = $discriminator !== '0'
            ? ((int) $discriminator) % 5
            : (((int) $id) >> 22) % 6;

        return self::CDN . "/embed/avatars/{$index}.png";
    }

    /**
     * Requête HTTP vers l'API Discord, réponse JSON décodée.
     * Limite de débit (HTTP 429, fréquente sur la liste des serveurs) :
     * on attend le délai indiqué par Discord et on réessaie une fois.
     */
    private static function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $headers[] = 'Accept: application/json';
        $headers[] = 'User-Agent: BennysSite (interne, 1.0)';

        for ($attempt = 1; ; $attempt++) {
            [$status, $raw] = self::send($method, $url, $headers, $body);
            $data = json_decode($raw, true);

            if ($status === 429 && $attempt === 1) {
                $wait = (float) ($data['retry_after'] ?? 1);
                if ($wait <= 5) {
                    usleep((int) (max(0.2, $wait) * 1_000_000));
                    continue;
                }
            }

            if ($status < 200 || $status >= 300 || !is_array($data)) {
                $detail = is_array($data) ? trim(($data['error'] ?? '') . ' ' . ($data['error_description'] ?? $data['message'] ?? '')) : '';
                if ($status === 429) {
                    $detail = 'trop de connexions en même temps, réessaie dans quelques secondes';
                }
                throw new RuntimeException("Erreur Discord (HTTP {$status}) " . $detail);
            }
            return $data;
        }
    }

    /** Envoie la requête (cURL, sinon flux PHP). Renvoie [code HTTP, corps]. */
    private static function send(string $method, string $url, array $headers, ?string $body): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_TIMEOUT        => 15,
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $raw    = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error  = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                throw new RuntimeException('Impossible de joindre Discord : ' . $error);
            }
            return [$status, (string) $raw];
        }

        $context = stream_context_create(['http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'content'       => $body ?? '',
            'timeout'       => 15,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            throw new RuntimeException('Impossible de joindre Discord.');
        }
        preg_match('{HTTP/\S+\s(\d{3})}', $http_response_header[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), (string) $raw];
    }
}
