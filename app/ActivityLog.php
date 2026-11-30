<?php
/**
 * Journal d'activité : chaque action est enregistrée avec qui, quand,
 * la valeur avant et après. Le bouton « Annuler » s'appuie dessus
 * (mis en place aux étapes suivantes).
 */

declare(strict_types=1);

final class ActivityLog
{
    private static ?int $last = null;
    private static ?string $batch = null;

    /** Regroupe les écritures suivantes sous un même lot (actions en cascade). */
    public static function beginBatch(): string
    {
        return self::$batch = bin2hex(random_bytes(8));
    }

    public static function endBatch(): void
    {
        self::$batch = null;
    }

    /** Action faite par le compte connecté (ou par $accountId s'il est donné). */
    public static function record(
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        ?array $before = null,
        ?array $after = null,
        ?string $summary = null,
        ?string $reason = null,
        ?int $accountId = null
    ): int {
        return self::write($action, $entityType, $entityId, $before, $after, $summary, $reason, $accountId ?? Auth::id());
    }

    /**
     * Action faite automatiquement par le site (ex. fin de service après une
     * pause trop longue) : aucun auteur, même si quelqu'un est connecté.
     */
    public static function system(
        string $action,
        ?string $entityType = null,
        ?int $entityId = null,
        ?array $before = null,
        ?array $after = null,
        ?string $summary = null
    ): int {
        return self::write($action, $entityType, $entityId, $before, $after, $summary, null, null);
    }

    private static function write(
        string $action,
        ?string $entityType,
        ?int $entityId,
        ?array $before,
        ?array $after,
        ?string $summary,
        ?string $reason,
        ?int $accountId
    ): int {
        Database::query(
            'INSERT INTO activity_log
                (batch_id, account_id, action, entity_type, entity_id, summary, before_data, after_data, reason, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                self::$batch,
                $accountId,
                $action,
                $entityType,
                $entityId,
                $summary,
                $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
                $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
                $reason,
                $_SERVER['REMOTE_ADDR'] ?? null,
                now(),
            ]
        );
        return self::$last = Database::lastId();
    }

    /** Dernière ligne écrite pendant cette requête (pour le message « Action faite · Annuler »), ou null. */
    public static function lastId(): ?int
    {
        return self::$last;
    }
}
