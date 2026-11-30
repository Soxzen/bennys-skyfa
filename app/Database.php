<?php
/**
 * Connexion PDO unique à la base PostgreSQL (Supabase en ligne, ou un
 * PostgreSQL local sous Laragon).
 *
 * Compatible avec le « pooler » de Supabase (Supavisor), y compris en mode
 * transaction : requêtes préparées émulées par PHP, et identifiant de la
 * dernière ligne insérée lu par RETURNING (jamais par lastval(), qui pourrait
 * tomber sur une autre connexion du pooler).
 */

declare(strict_types=1);

final class Database
{
    private static ?PDO $pdo = null;

    /** Identifiant renvoyé par le dernier INSERT passé par query(). */
    private static ?int $lastId = null;

    /** Connexion partagée, ouverte au premier appel. */
    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = self::connect((array) config('db', []));
        }
        return self::$pdo;
    }

    /**
     * Ouvre une connexion à partir d'un tableau de paramètres
     * (host, port, name, user, pass, sslmode). Utilisé aussi par l'assistant
     * pour tester les identifiants avant d'écrire la configuration.
     */
    public static function connect(array $db, bool $withDatabase = true): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s;connect_timeout=10',
            $db['host'] ?? 'localhost',
            (int) ($db['port'] ?? 5432),
            $withDatabase ? ($db['name'] ?? 'postgres') : 'postgres',
            $db['sslmode'] ?? 'prefer'
        );

        $pdo = new PDO($dsn, (string) ($db['user'] ?? ''), (string) ($db['pass'] ?? ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Émulées : indispensable avec le pooler de Supabase en mode transaction.
            PDO::ATTR_EMULATE_PREPARES   => true,
        ]);

        // PostgreSQL travaille dans le même fuseau que PHP (NOW(), CURRENT_DATE).
        $pdo->exec('SET TIME ZONE ' . $pdo->quote(date_default_timezone_get()));
        $pdo->exec("SET client_encoding = 'UTF8'");

        return $pdo;
    }

    /** Exécute une requête préparée et renvoie le statement. */
    public static function query(string $sql, array $params = []): PDOStatement
    {
        // PHP envoie false sous forme de chaîne vide : on passe les booléens en 0 / 1.
        foreach ($params as $k => $v) {
            if (is_bool($v)) {
                $params[$k] = $v ? 1 : 0;
            }
        }

        $isInsert = (bool) preg_match('/^\s*INSERT\b/i', $sql);
        if ($isInsert && !preg_match('/\bRETURNING\b/i', $sql)) {
            $sql = rtrim($sql, " \t\n\r;") . ' RETURNING *';
        }

        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);

        if ($isInsert) {
            $row = $stmt->fetch();
            self::$lastId = is_array($row) && isset($row['id']) ? (int) $row['id'] : null;
            $stmt->closeCursor();
        }
        return $stmt;
    }

    /** Première ligne d'une requête, ou null. */
    public static function fetch(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** Toutes les lignes d'une requête. */
    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    /** Première colonne de la première ligne, ou null. */
    public static function value(string $sql, array $params = []): mixed
    {
        $value = self::query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** Identifiant de la dernière ligne insérée. */
    public static function lastId(): int
    {
        return (int) self::$lastId;
    }

    /** La table existe-t-elle dans la base courante ? */
    public static function tableExists(string $table): bool
    {
        return (bool) self::value(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?',
            [$table]
        );
    }

    /** L'erreur est-elle un doublon sur une clé unique ? */
    public static function isDuplicate(PDOException $e): bool
    {
        return ($e->errorInfo[0] ?? $e->getCode()) === '23505';
    }

    /** L'erreur est-elle une violation d'intégrité (doublon, clé étrangère…) ? */
    public static function isIntegrityError(PDOException $e): bool
    {
        return str_starts_with((string) ($e->errorInfo[0] ?? $e->getCode()), '23');
    }
}

/** Raccourci vers la connexion PDO. */
function db(): PDO
{
    return Database::pdo();
}
