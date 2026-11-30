<?php
/**
 * Permissions du compte connecté (grades × pages × actions, avec portée).
 *
 * Portées : none < self < pole < all.
 * Sources : le grade du personnage actif + le grade externe éventuel du compte.
 * Quand les deux donnent une portée, la plus large l'emporte.
 * Le super-administrateur a tout, partout.
 *
 * Les permissions se règlent dans Réglages → Permissions (reglages/permissions.php).
 *
 * Utilisation dans les pages :
 *   Permissions::can('team.edit')                    → a-t-il la permission, quelle que soit la portée ?
 *   Permissions::allows('team.edit', $accountId, $poleId) → l'a-t-il sur CETTE personne ?
 */

declare(strict_types=1);

final class Permissions
{
    public const SCOPES = ['none' => 0, 'self' => 1, 'pole' => 2, 'all' => 3];

    private static ?array $cache = null;
    private static int|false|null $ownPole = false;
    private static int $elevated = 0;

    /**
     * Exécute $fn avec toutes les permissions (portée « tout »).
     * Sert au journal (log.undo) et à la corbeille (trash.restore) : ces
     * permissions dédiées autorisent à elles seules l'annulation ou la
     * restauration, qui réutilisent les fonctions des pages concernées.
     * La hiérarchie des grades (on n'agit pas sur un grade égal ou supérieur)
     * reste vérifiée par ces fonctions.
     */
    public static function elevate(callable $fn): mixed
    {
        self::$elevated++;
        try {
            return $fn();
        } finally {
            self::$elevated--;
        }
    }

    /** Portée de la permission pour le compte connecté : none, self, pole ou all. */
    public static function scope(string $key): string
    {
        $account = Auth::account();
        if ($account === null) {
            return 'none';
        }
        if (self::$elevated > 0 || (int) $account['is_superadmin'] === 1) {
            return 'all';
        }
        return self::load($account)[$key] ?? 'none';
    }

    /** Le compte connecté a-t-il cette permission (portée autre que « rien ») ? */
    public static function can(string $key): bool
    {
        return self::scope($key) !== 'none';
    }

    /** Arrête la page avec un message si la permission manque. */
    public static function require(string $key): void
    {
        if (!self::can($key)) {
            render_message('Accès refusé', 'Ton grade ne te permet pas d\'ouvrir cette page.', 403, url(''), 'Retour à l\'accueil');
        }
    }

    /**
     * La permission couvre-t-elle cette personne ?
     *   all  → tout le monde ;
     *   pole → les personnes du même pôle (soi-même compris) ;
     *   self → soi-même uniquement.
     * $targetAccountId : compte de la personne visée (null si inconnu, ex. employé importé).
     * $targetPoleId    : pôle du grade de la personne visée.
     */
    public static function allows(string $key, ?int $targetAccountId = null, ?int $targetPoleId = null): bool
    {
        $scope = self::scope($key);
        if ($scope === 'all') {
            return true;
        }
        if ($scope === 'none') {
            return false;
        }
        if ($targetAccountId !== null && $targetAccountId === Auth::id()) {
            return true;
        }
        if ($scope === 'pole') {
            $own = self::ownPoleId();
            return $own !== null && $targetPoleId !== null && $own === $targetPoleId;
        }
        return false;
    }

    /** Rang d'une portée (none 0 → all 3), pour comparer deux portées. */
    public static function rank(string $scope): int
    {
        return self::SCOPES[$scope] ?? 0;
    }

    /** Pôle du grade interne actif du compte connecté, ou null. */
    public static function ownPoleId(): ?int
    {
        if (self::$ownPole === false) {
            $id = Auth::id();
            $pole = $id === null ? null : Database::value(
                "SELECT g.pole_id FROM characters c
                 JOIN grades g ON g.id = c.grade_id AND g.deleted_at IS NULL
                 WHERE c.account_id = ? AND c.status = 'active' AND c.deleted_at IS NULL
                 LIMIT 1",
                [$id]
            );
            self::$ownPole = $pole === null ? null : (int) $pole;
        }
        return self::$ownPole;
    }

    /** Vide le cache (après un changement de grade ou de permissions). */
    public static function forget(): void
    {
        self::$cache = null;
        self::$ownPole = false;
    }

    private static function load(array $account): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $gradeIds = [];

        // Grade du personnage actif.
        $internal = Database::value(
            "SELECT c.grade_id FROM characters c
             JOIN grades g ON g.id = c.grade_id AND g.deleted_at IS NULL
             WHERE c.account_id = ? AND c.status = 'active' AND c.deleted_at IS NULL
             LIMIT 1",
            [(int) $account['id']]
        );
        if ($internal !== null) {
            $gradeIds[] = (int) $internal;
        }

        // Grade externe (staff serveur, développeur).
        if (!empty($account['external_grade_id'])) {
            $external = Database::value(
                'SELECT id FROM grades WHERE id = ? AND is_external = 1 AND deleted_at IS NULL',
                [(int) $account['external_grade_id']]
            );
            if ($external !== null) {
                $gradeIds[] = (int) $external;
            }
        }

        $map = [];
        if ($gradeIds !== []) {
            $in = implode(',', array_fill(0, count($gradeIds), '?'));
            foreach (Database::fetchAll("SELECT permission_key, scope FROM grade_permissions WHERE grade_id IN ($in)", $gradeIds) as $row) {
                $key = $row['permission_key'];
                if (!isset($map[$key]) || self::SCOPES[$row['scope']] > self::SCOPES[$map[$key]]) {
                    $map[$key] = $row['scope'];
                }
            }
        }
        return self::$cache = $map;
    }
}
