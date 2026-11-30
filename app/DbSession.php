<?php
/**
 * Sessions PHP stockées dans la base (table sessions).
 *
 * Sur Vercel, chaque requête peut tomber sur une machine différente : les
 * sessions en fichiers seraient perdues d'une page à l'autre. La table est
 * créée automatiquement au premier besoin (elle ne fait pas partie de
 * sql/schema.sql, pour ne pas gêner l'assistant d'installation).
 *
 * Si la base est injoignable, la session reste vide au lieu de bloquer la page.
 */

declare(strict_types=1);

final class DbSession implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    /** Ne réécrit pas une session inchangée plus d'une fois par minute. */
    private const TOUCH_EVERY = 60;

    /** Données lues au début de la requête : id => [données, horodatage Unix de la dernière écriture]. */
    private array $loaded = [];

    public static function register(): void
    {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        session_set_save_handler(new self(), true);
    }

    private function lifetime(): int
    {
        return max(1440, (int) ini_get('session.gc_maxlifetime'));
    }

    /** Exécute une requête ; crée la table si elle n'existe pas encore, puis réessaie. */
    private function run(string $sql, array $params = []): PDOStatement
    {
        try {
            return Database::query($sql, $params);
        } catch (PDOException $e) {
            if (($e->errorInfo[0] ?? '') !== '42P01') { // 42P01 = table inconnue
                throw $e;
            }
            Database::pdo()->exec(
                'CREATE TABLE IF NOT EXISTS sessions (
                    id         VARCHAR(128) NOT NULL PRIMARY KEY,
                    data       TEXT         NOT NULL,
                    updated_at TIMESTAMP(0) NOT NULL,
                    expires_at TIMESTAMP(0) NOT NULL
                )'
            );
            Database::pdo()->exec('CREATE INDEX IF NOT EXISTS idx_sessions_expires ON sessions (expires_at)');
            Database::pdo()->exec('ALTER TABLE sessions ENABLE ROW LEVEL SECURITY');
            return Database::query($sql, $params);
        }
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        try {
            $row = $this->run('SELECT data, updated_at FROM sessions WHERE id = ? AND expires_at > ?', [$id, now()])->fetch();
        } catch (Throwable $e) {
            error_log('Session (lecture) : ' . $e->getMessage());
            return '';
        }
        if (!is_array($row)) {
            return '';
        }
        $data = (string) base64_decode((string) $row['data'], true);
        $this->loaded[$id] = [$data, (int) strtotime((string) $row['updated_at'])];
        return $data;
    }

    public function write(string $id, string $data): bool
    {
        [$before, $at] = $this->loaded[$id] ?? [null, 0];
        if ($before === $data && time() - $at < self::TOUCH_EVERY) {
            return true;
        }
        try {
            $this->run(
                'INSERT INTO sessions (id, data, updated_at, expires_at) VALUES (?, ?, ?, ?)
                 ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, updated_at = EXCLUDED.updated_at, expires_at = EXCLUDED.expires_at',
                [$id, base64_encode($data), now(), date('Y-m-d H:i:s', time() + $this->lifetime())]
            );
            $this->loaded[$id] = [$data, time()];
        } catch (Throwable $e) {
            error_log('Session (écriture) : ' . $e->getMessage());
        }
        return true;
    }

    public function destroy(string $id): bool
    {
        try {
            $this->run('DELETE FROM sessions WHERE id = ?', [$id]);
        } catch (Throwable) {
        }
        unset($this->loaded[$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        try {
            return $this->run('DELETE FROM sessions WHERE expires_at < ?', [now()])->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }

    /** Mode strict : un identifiant inconnu est remplacé par un nouveau. */
    public function validateId(string $id): bool
    {
        try {
            return (bool) $this->run('SELECT 1 FROM sessions WHERE id = ? AND expires_at > ?', [$id, now()])->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }
}
