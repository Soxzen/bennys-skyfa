<?php
/**
 * Logique de l'assistant d'installation :
 *   1. vérification de l'hébergement et écriture du fichier de configuration ;
 *   2. création des tables et des données de départ ;
 *   3. première connexion Discord = super-administrateur, puis verrouillage.
 */

declare(strict_types=1);

final class Installer
{
    public const STATE_CONFIG   = 'config';    // pas de fichier de configuration
    public const STATE_DB_ERROR = 'db_error';  // configuration présente, base injoignable
    public const STATE_DATABASE = 'database';  // base vide : tables à créer
    public const STATE_PARTIAL  = 'partial';   // création interrompue
    public const STATE_ADMIN    = 'admin';     // en attente du premier administrateur
    public const STATE_LOCKED   = 'locked';    // installation terminée

    public static function configPath(): string
    {
        return BASE_PATH . '/config.php';
    }

    /** Configuration chargée (null = pas encore lue). */
    private static ?array $config = null;

    /** Le site tourne-t-il sur Vercel ? (fichiers en lecture seule, réglages par variables d'environnement) */
    public static function onVercel(): bool
    {
        return self::env('VERCEL') !== null;
    }

    /** Variable d'environnement, ou null si absente / vide. */
    public static function env(string $name): ?string
    {
        $v = getenv($name);
        if ($v === false || $v === '') {
            $v = $_ENV[$name] ?? $_SERVER[$name] ?? null;
        }
        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    /**
     * Variables d'environnement nécessaires en ligne (Vercel). Pour chacune :
     * nom => [obligatoire, explication].
     */
    public const ENV_VARS = [
        'DATABASE_URL'          => [true,  'Chaîne de connexion Supabase (Connect → Session pooler), mot de passe compris'],
        'DISCORD_CLIENT_ID'     => [true,  'ID client de l\'application Discord'],
        'DISCORD_CLIENT_SECRET' => [true,  'Secret client de l\'application Discord'],
        'DISCORD_GUILD_ID'      => [true,  'ID du serveur Discord du Benny\'s'],
        'SITE_URL'              => [false, 'Adresse du site, sans « / » final (par défaut : le domaine de production Vercel)'],
        'APP_TIMEZONE'          => [false, 'Fuseau horaire (par défaut : Europe/Paris)'],
        'APP_KEY'               => [false, 'Clé secrète aléatoire (64 caractères conseillés)'],
        'APP_DEBUG'             => [false, '1 pour afficher le détail des erreurs (à éviter en production)'],
    ];

    /** Variables obligatoires absentes. */
    public static function missingEnv(): array
    {
        $missing = [];
        foreach (self::ENV_VARS as $name => [$required]) {
            if ($required && self::env($name) === null) {
                $missing[] = $name;
            }
        }
        return $missing;
    }

    /**
     * Découpe DATABASE_URL (postgresql://utilisateur:motdepasse@serveur:port/base?sslmode=require)
     * en paramètres de connexion. Renvoie null si l'adresse est illisible.
     */
    public static function parseDatabaseUrl(string $url): ?array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['postgres', 'postgresql'], true) || empty($parts['host'])) {
            return null;
        }
        parse_str($parts['query'] ?? '', $query);
        $host = (string) $parts['host'];
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        return [
            'host'    => $host,
            'port'    => (int) ($parts['port'] ?? 5432),
            'name'    => ltrim(rawurldecode((string) ($parts['path'] ?? '/postgres')), '/') ?: 'postgres',
            'user'    => rawurldecode((string) ($parts['user'] ?? 'postgres')),
            'pass'    => rawurldecode((string) ($parts['pass'] ?? '')),
            'sslmode' => (string) ($query['sslmode'] ?? ($local ? 'prefer' : 'require')),
        ];
    }

    /** Configuration lue dans les variables d'environnement, ou null si incomplète. */
    public static function envConfig(): ?array
    {
        if (self::missingEnv() !== []) {
            return null;
        }
        $db = self::parseDatabaseUrl((string) self::env('DATABASE_URL'));
        if ($db === null) {
            return null;
        }
        $siteUrl = self::env('SITE_URL');
        if ($siteUrl === null) {
            $host = self::env('VERCEL_PROJECT_PRODUCTION_URL') ?? self::env('VERCEL_URL');
            $siteUrl = $host !== null ? 'https://' . $host : self::guessSiteUrl();
        }
        return [
            'app' => [
                'url'      => rtrim($siteUrl, '/'),
                'timezone' => self::env('APP_TIMEZONE') ?? 'Europe/Paris',
                'key'      => self::env('APP_KEY') ?? hash('sha256', (string) self::env('DISCORD_CLIENT_SECRET')),
                'debug'    => in_array(strtolower((string) self::env('APP_DEBUG')), ['1', 'true', 'yes', 'on'], true),
            ],
            'db'      => $db,
            'discord' => [
                'client_id'     => (string) self::env('DISCORD_CLIENT_ID'),
                'client_secret' => (string) self::env('DISCORD_CLIENT_SECRET'),
                'guild_id'      => (string) self::env('DISCORD_GUILD_ID'),
            ],
        ];
    }

    /**
     * Configuration du site : variables d'environnement si elles sont toutes
     * présentes (Vercel), sinon le fichier config.php (installation locale).
     */
    public static function loadConfig(): array
    {
        if (self::$config === null) {
            $config = self::envConfig();
            if ($config === null && is_file(self::configPath())) {
                $config = require self::configPath();
            }
            self::$config = is_array($config) ? $config : [];
        }
        return self::$config;
    }

    public static function hasConfig(): bool
    {
        return self::loadConfig() !== [];
    }

    /** Noms des tables déclarées dans sql/schema.sql. */
    public static function expectedTables(): array
    {
        preg_match_all('/^CREATE TABLE\s+`?(\w+)`?/mi', (string) file_get_contents(BASE_PATH . '/sql/schema.sql'), $m);
        return $m[1];
    }

    /** Tables du site déjà présentes dans la base. */
    public static function existingTables(): array
    {
        $rows = Database::fetchAll(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'"
        );
        $present = array_column($rows, 'table_name');
        return array_values(array_intersect(self::expectedTables(), $present));
    }

    /** État déjà calculé pendant cette requête (installation terminée uniquement). */
    private static bool $lockedCache = false;

    /** État courant de l'installation. */
    public static function state(): string
    {
        if (self::$lockedCache) {
            return self::STATE_LOCKED;
        }
        if (!self::hasConfig()) {
            return self::STATE_CONFIG;
        }
        try {
            Database::pdo();
        } catch (Throwable) {
            return self::STATE_DB_ERROR;
        }

        // Chemin rapide (chaque page) : une seule requête quand l'installation est terminée.
        try {
            if (Database::value("SELECT setting_value FROM settings WHERE setting_key = 'install_locked'") === '1') {
                self::$lockedCache = true;
                return self::STATE_LOCKED;
            }
        } catch (PDOException) {
            // Table settings absente : on poursuit avec la vérification complète.
        }

        $expected = self::expectedTables();
        $existing = self::existingTables();
        if ($existing === []) {
            return self::STATE_DATABASE;
        }
        if (count($existing) < count($expected)) {
            return self::STATE_PARTIAL;
        }
        $locked = Database::value("SELECT setting_value FROM settings WHERE setting_key = 'install_locked'");
        if ($locked === null) {
            return self::STATE_PARTIAL; // tables créées mais données de départ absentes
        }
        return $locked === '1' ? self::STATE_LOCKED : self::STATE_ADMIN;
    }

    public static function isLocked(): bool
    {
        try {
            return self::state() === self::STATE_LOCKED;
        } catch (Throwable) {
            return false;
        }
    }

    /** Version du schéma de la base attendue par ce code (voir upgrade()). */
    public const SCHEMA_VERSION = 6;

    private static function hasColumn(string $table, string $column): bool
    {
        return (int) Database::value(
            'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
            [$table, $column]
        ) > 0;
    }

    /**
     * Met la base à jour après une nouvelle version du site : chaque étape
     * vérifie d'abord si elle est déjà faite, puis la version est notée dans
     * settings (schema_version) pour ne plus rien vérifier ensuite.
     *   2 : demandes d'absence (statut, validation) ; photo de profil personnalisée.
     *   6 : règles fiscales paramétrables (tax_regimes, weeks.tax_regime_id / tax_detail).
     */
    public static function upgrade(): void
    {
        if (self::state() !== self::STATE_LOCKED) {
            return;
        }
        $current = (int) (Database::value("SELECT setting_value FROM settings WHERE setting_key = 'schema_version'") ?? 1);
        if ($current >= self::SCHEMA_VERSION) {
            return;
        }
        if ($current < 2) {
            if (!self::hasColumn('justified_absences', 'status')) {
                Database::query("ALTER TABLE justified_absences
                    ADD COLUMN status VARCHAR(8) NOT NULL DEFAULT 'approved' CHECK (status IN ('pending','approved','rejected')),
                    ADD COLUMN reviewed_by INTEGER NULL,
                    ADD COLUMN reviewed_at TIMESTAMP(0) NULL,
                    ADD COLUMN review_note VARCHAR(500) NULL,
                    ADD CONSTRAINT fk_ja_rev FOREIGN KEY (reviewed_by) REFERENCES accounts (id)");
            }
            if (!self::hasColumn('accounts', 'discord_avatar_url')) {
                Database::query("ALTER TABLE accounts
                    ALTER COLUMN avatar_url TYPE VARCHAR(500),
                    ADD COLUMN discord_avatar_url VARCHAR(255) NULL,
                    ADD COLUMN custom_avatar_url VARCHAR(500) NULL");
                Database::query('UPDATE accounts SET discord_avatar_url = avatar_url WHERE discord_avatar_url IS NULL');
            }
        }
        if ($current < 3) {
            // Absences sur plusieurs jours : les jours d'une même demande partagent request_group.
            if (!self::hasColumn('justified_absences', 'request_group')) {
                Database::query('ALTER TABLE justified_absences ADD COLUMN request_group CHAR(16) NULL');
                Database::query('CREATE INDEX IF NOT EXISTS idx_ja_group ON justified_absences (request_group)');
            }
            // Montant forcé versé même au-dessus du plafond.
            if (!self::hasColumn('week_salaries', 'forced_over_cap')) {
                Database::query("ALTER TABLE week_salaries
                    ADD COLUMN forced_over_cap SMALLINT NOT NULL DEFAULT 0");
            }
        }
        if ($current < 4) {
            // Solde réel en jeu appliqué comme solde théorique B (motif).
            if (!self::hasColumn('weeks', 'real_balance_reason')) {
                Database::query("ALTER TABLE weeks ADD COLUMN real_balance_reason VARCHAR(500) NULL");
            }
        }
        if ($current < 5) {
            // Compte de début de semaine (A) modifiable à la main (motif).
            if (!self::hasColumn('weeks', 'opening_balance_forced')) {
                Database::query("ALTER TABLE weeks
                    ADD COLUMN opening_balance_forced BIGINT NULL,
                    ADD COLUMN opening_balance_reason VARCHAR(500) NULL");
            }
        }
        if ($current < 6) {
            // Règles fiscales paramétrables (plusieurs impôts, bases et barèmes au choix).
            if (!in_array('tax_regimes', array_column(Database::fetchAll(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema()"
            ), 'table_name'), true)) {
                Database::query("CREATE TABLE tax_regimes (
                    id             INTEGER GENERATED BY DEFAULT AS IDENTITY,
                    name           VARCHAR(100)  NOT NULL,
                    effective_from TIMESTAMP(0)  NOT NULL,
                    config         TEXT          NOT NULL,
                    notes          VARCHAR(2000) NULL,
                    created_at     TIMESTAMP(0)  NOT NULL,
                    created_by     INTEGER       NULL,
                    updated_at     TIMESTAMP(0)  NULL,
                    updated_by     INTEGER       NULL,
                    deleted_at     TIMESTAMP(0)  NULL,
                    PRIMARY KEY (id),
                    CONSTRAINT fk_tr_created FOREIGN KEY (created_by) REFERENCES accounts (id),
                    CONSTRAINT fk_tr_updated FOREIGN KEY (updated_by) REFERENCES accounts (id)
                )");
                Database::query('CREATE INDEX IF NOT EXISTS idx_tax_regimes_eff ON tax_regimes (effective_from)');
            }
            if (!self::hasColumn('weeks', 'tax_regime_id')) {
                Database::query('ALTER TABLE weeks ADD COLUMN tax_regime_id INTEGER NULL, ADD COLUMN tax_detail TEXT NULL');
            }
            // Premier jeu de règles : reprend les paliers d'impôt existants (lus « jusqu'à » sur D, un seul taux).
            if ((int) Database::value('SELECT COUNT(*) FROM tax_regimes') === 0) {
                $brackets = [];
                foreach (Database::fetchAll('SELECT threshold_min, rate_percent FROM tax_brackets WHERE deleted_at IS NULL ORDER BY threshold_min') as $b) {
                    $brackets[] = ['threshold' => (int) $b['threshold_min'], 'rate' => (float) $b['rate_percent']];
                }
                Database::query(
                    'INSERT INTO tax_regimes (name, effective_from, config, notes, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$brackets === [] ? 'Règles de départ' : 'Règles d\'origine', '2000-01-01 00:00:00',
                     json_encode(TaxRules::legacyConfig($brackets), JSON_UNESCAPED_UNICODE),
                     $brackets === [] ? null : 'Reprises automatiquement des anciens paliers d\'impôt.', now()]
                );
            }
            Database::query("UPDATE permissions SET label = 'Configurer les impôts et les paliers de plafond' WHERE permission_key = 'compta.brackets_manage'");
        }
        Database::query(
            "INSERT INTO settings (setting_key, setting_value, updated_at) VALUES ('schema_version', ?, ?)
             ON CONFLICT (setting_key) DO UPDATE SET setting_value = EXCLUDED.setting_value, updated_at = EXCLUDED.updated_at",
            [(string) self::SCHEMA_VERSION, now()]
        );
    }

    /** Vérifications de l'hébergement : [libellé, ok, bloquant, détail]. */
    public static function requirements(): array
    {
        $httpOk = function_exists('curl_init') || (ini_get('allow_url_fopen') && extension_loaded('openssl'));
        $host   = $_SERVER['HTTP_HOST'] ?? '';
        $local  = (bool) preg_match('/^(localhost|127\.0\.0\.1|.*\.test|.*\.local)(:\d+)?$/', $host);

        return [
            ['PHP 8.1 ou plus', version_compare(PHP_VERSION, '8.1.0', '>='), true, 'Version actuelle : ' . PHP_VERSION],
            ['Extension PDO PostgreSQL (pdo_pgsql)', extension_loaded('pdo_pgsql'), true, 'Laragon : Menu → PHP → Extensions → pdo_pgsql'],
            ['Extension JSON', function_exists('json_encode'), true, ''],
            ['Sessions PHP', function_exists('session_start'), true, ''],
            ['Appels vers Discord (cURL ou allow_url_fopen + OpenSSL)', $httpOk, true, ''],
            self::onVercel()
                ? ['Variables d\'environnement Vercel', self::missingEnv() === [], true, self::missingEnv() === [] ? '' : 'Manquantes : ' . implode(', ', self::missingEnv())]
                : ['Dossier du site accessible en écriture (pour créer config.php)', is_writable(BASE_PATH) || self::hasConfig(), true, BASE_PATH],
            ['Connexion HTTPS', is_https() || $local, false, $local ? 'Local : HTTP accepté' : 'Recommandé en ligne (Vercel le fournit)'],
        ];
    }

    public static function requirementsOk(): bool
    {
        foreach (self::requirements() as [, $ok, $blocking]) {
            if ($blocking && !$ok) {
                return false;
            }
        }
        return true;
    }

    /** URL du site devinée à partir de la requête courante (dossier racine du site). */
    public static function guessSiteUrl(): string
    {
        $scheme = is_https() ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        // Profondeur du script courant sous la racine du site (index.php = 1, install/index.php = 2).
        $script = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: '';
        $root   = realpath(BASE_PATH) ?: BASE_PATH;
        $rel    = str_replace('\\', '/', substr($script, strlen($root)));
        $depth  = max(1, substr_count($rel, '/'));
        $dir    = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php', $depth));
        $dir    = rtrim($dir, '/');
        return $scheme . '://' . $host . $dir;
    }

    /**
     * Teste la connexion. Si la base n'existe pas (cas de Laragon), tente
     * de la créer. Renvoie null si tout va bien, sinon un message d'erreur.
     */
    public static function testDatabase(array $db): ?string
    {
        try {
            Database::connect($db, true);
            return null;
        } catch (PDOException $e) {
            // Base inconnue : on essaie de la créer (fonctionne en local).
            if (str_contains($e->getMessage(), 'does not exist') && str_contains($e->getMessage(), 'database')) {
                try {
                    $server = Database::connect($db, false);
                    $name = str_replace('"', '', (string) $db['name']);
                    $server->exec("CREATE DATABASE \"{$name}\" ENCODING 'UTF8'");
                    Database::connect($db, true);
                    return null;
                } catch (PDOException) {
                    return 'La base « ' . $db['name'] . ' » n\'existe pas et n\'a pas pu être créée. Crée-la depuis le panneau de ton hébergeur.';
                }
            }
            return 'Connexion impossible : ' . $e->getMessage();
        }
    }

    /** Écrit config.php de façon atomique (fichier temporaire puis renommage). */
    public static function writeConfig(array $config): void
    {
        $content = "<?php\n"
            . "/**\n"
            . " * Site Benny's — fichier de configuration unique.\n"
            . " * Généré par l'assistant d'installation le " . date('d/m/Y à H:i') . ".\n"
            . " * Il contient des secrets : ne le partage jamais et ne l'envoie sur aucun dépôt public.\n"
            . " * Pour relancer l'assistant depuis zéro, supprime ce fichier.\n"
            . " */\n\n"
            . 'return ' . self::export($config) . ";\n";

        $tmp = self::configPath() . '.tmp' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            throw new RuntimeException('Impossible d\'écrire le fichier de configuration dans ' . BASE_PATH);
        }
        if (!rename($tmp, self::configPath())) {
            @unlink($tmp);
            throw new RuntimeException('Impossible de finaliser config.php.');
        }
        @chmod(self::configPath(), 0640);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate(self::configPath(), true);
        }
    }

    /** Exporte un tableau PHP lisible (syntaxe courte, indentation de 4). */
    private static function export(mixed $value, int $level = 0): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        $pad   = str_repeat('    ', $level + 1);
        $lines = [];
        foreach ($value as $key => $item) {
            $lines[] = $pad . var_export($key, true) . ' => ' . self::export($item, $level + 1) . ',';
        }
        return "[\n" . implode("\n", $lines) . "\n" . str_repeat('    ', $level) . ']';
    }

    /** Découpe un fichier SQL en instructions (une instruction se termine par « ; » en fin de ligne). */
    public static function splitSql(string $sql): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $sql) as $line) {
            if (preg_match('/^\s*--/', $line)) {
                continue; // commentaire
            }
            $lines[] = $line;
        }
        $statements = preg_split('/;\s*(?:\R|$)/', implode("\n", $lines));
        return array_values(array_filter(array_map('trim', $statements), fn ($s) => $s !== ''));
    }

    /** Crée les tables puis insère les données de départ. */
    public static function createTables(): void
    {
        $pdo = Database::pdo();
        // PostgreSQL annule tout en cas d'erreur : jamais de base à moitié créée.
        $pdo->beginTransaction();
        try {
            self::runSqlFiles($pdo);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function runSqlFiles(PDO $pdo): void
    {
        foreach (['schema.sql', 'seed.sql'] as $file) {
            $sql = file_get_contents(BASE_PATH . '/sql/' . $file);
            if ($sql === false) {
                throw new RuntimeException("Fichier sql/{$file} introuvable.");
            }
            foreach (self::splitSql($sql) as $i => $statement) {
                try {
                    $pdo->exec($statement);
                } catch (PDOException $e) {
                    $preview = substr(preg_replace('/\s+/', ' ', $statement), 0, 120);
                    throw new RuntimeException("Erreur dans sql/{$file}, instruction n° " . ($i + 1) . " ({$preview}…) : " . $e->getMessage());
                }
            }
        }
    }

    /** Supprime les tables du site (uniquement tant que l'installation n'est pas terminée). */
    public static function dropSiteTables(): void
    {
        if (self::state() === self::STATE_LOCKED) {
            throw new RuntimeException('Installation verrouillée.');
        }
        $pdo = Database::pdo();
        foreach (self::existingTables() as $table) {
            $pdo->exec("DROP TABLE IF EXISTS \"{$table}\" CASCADE");
        }
    }

    /**
     * Appelé à la connexion Discord : si l'installation attend son premier
     * administrateur, ce compte le devient et l'assistant se verrouille.
     * Renvoie true si le compte vient d'être promu.
     */
    public static function claimFirstAdmin(int $accountId): bool
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            // Verrou de ligne : deux connexions simultanées ne peuvent pas être promues.
            $locked = Database::value("SELECT setting_value FROM settings WHERE setting_key = 'install_locked' FOR UPDATE");
            $admins = (int) Database::value('SELECT COUNT(*) FROM accounts WHERE is_superadmin = 1');
            if ($locked !== '0' || $admins > 0) {
                $pdo->commit();
                return false;
            }
            Database::query('UPDATE accounts SET is_superadmin = 1 WHERE id = ?', [$accountId]);
            Database::query(
                "UPDATE settings SET setting_value = '1', updated_at = ?, updated_by = ? WHERE setting_key = 'install_locked'",
                [now(), $accountId]
            );
            ActivityLog::record('install.first_admin', 'accounts', $accountId, ['is_superadmin' => 0], ['is_superadmin' => 1],
                'Premier administrateur : installation verrouillée', null, $accountId);
            $pdo->commit();
            return true;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
