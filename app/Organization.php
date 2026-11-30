<?php
/**
 * Organisation du Benny's : pôles, niveaux de plafond, grades (internes et
 * externes), permissions par grade et permissions par défaut des pôles.
 *
 * Règles de sécurité (pour qu'un gradé ne puisse pas se donner plus de droits) :
 *   - on modifie le nom, la couleur, la rémunération… des grades à partir du sien
 *     et en dessous ;
 *   - on règle les permissions, on supprime, on déplace uniquement les grades
 *     STRICTEMENT en dessous du sien (jamais le sien) ;
 *   - on ne donne jamais une portée plus large que la sienne ;
 *   - le super-administrateur n'a aucune de ces limites.
 *
 * Rien n'est supprimé : deleted_at est rempli, et tout se restaure.
 * Chaque écriture passe par le journal d'activité (valeur avant / après).
 */

declare(strict_types=1);

/** Erreurs de saisie d'un formulaire : [champ => message]. */
final class FormError extends DomainException
{
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}

final class Organization
{
    public const SCOPE_LABELS = ['none' => 'Rien', 'self' => 'Soi-même', 'pole' => 'Son pôle', 'all' => 'Tout'];

    public const PAGE_LABELS = [
        'garage'   => 'Garage',
        'team'     => 'Équipe',
        'hours'    => 'Tableau des heures',
        'compta'   => 'Compta',
        'settings' => 'Réglages',
        'log'      => 'Journal, corbeille et données de test',
    ];

    /** Champs d'un grade journalisés et comparés. */
    private const GRADE_FIELDS = [
        'name', 'color', 'pole_id', 'salary_level_id', 'pay_mode', 'quota_minutes',
        'base_amount', 'rate_per_hour', 'default_fixed_amount', 'subject_to_slot',
    ];

    // =========================================================================
    // Lecture
    // =========================================================================

    public static function poles(bool $deleted = false): array
    {
        return Database::fetchAll(
            'SELECT p.*,
                    (SELECT COUNT(*) FROM grades g WHERE g.pole_id = p.id AND g.deleted_at IS NULL) AS grade_count
             FROM poles p
             WHERE p.deleted_at IS ' . ($deleted ? 'NOT NULL ORDER BY p.deleted_at DESC' : 'NULL ORDER BY p.position, p.id')
        );
    }

    public static function pole(int $id, bool $withDeleted = false): ?array
    {
        return Database::fetch('SELECT * FROM poles WHERE id = ?' . ($withDeleted ? '' : ' AND deleted_at IS NULL'), [$id]);
    }

    public static function levels(bool $deleted = false): array
    {
        return Database::fetchAll(
            'SELECT l.*,
                    (SELECT COUNT(*) FROM grades g WHERE g.salary_level_id = l.id AND g.deleted_at IS NULL) AS grade_count
             FROM salary_levels l
             WHERE l.deleted_at IS ' . ($deleted ? 'NOT NULL ORDER BY l.deleted_at DESC' : 'NULL ORDER BY l.position, l.id')
        );
    }

    public static function level(int $id, bool $withDeleted = false): ?array
    {
        return Database::fetch('SELECT * FROM salary_levels WHERE id = ?' . ($withDeleted ? '' : ' AND deleted_at IS NULL'), [$id]);
    }

    /**
     * Grades internes ($external = false) ou externes, dans l'ordre de la hiérarchie,
     * avec le nom du pôle, du niveau et le nombre de membres.
     */
    public static function grades(bool $external = false, bool $deleted = false): array
    {
        return Database::fetchAll(
            'SELECT g.*, p.name AS pole_name, p.color AS pole_color, p.deleted_at AS pole_deleted_at,
                    l.name AS level_name, l.deleted_at AS level_deleted_at,
                    CASE WHEN g.is_external = 1
                         THEN (SELECT COUNT(*) FROM accounts a WHERE a.external_grade_id = g.id)
                         ELSE (SELECT COUNT(*) FROM characters c
                               WHERE c.grade_id = g.id AND c.status = \'active\' AND c.deleted_at IS NULL)
                    END AS member_count
             FROM grades g
             LEFT JOIN poles p ON p.id = g.pole_id
             LEFT JOIN salary_levels l ON l.id = g.salary_level_id
             WHERE g.is_external = ? AND g.deleted_at IS ' . ($deleted ? 'NOT NULL ORDER BY g.deleted_at DESC' : 'NULL ORDER BY g.position, g.id'),
            [$external ? 1 : 0]
        );
    }

    public static function grade(int $id, bool $withDeleted = false): ?array
    {
        return Database::fetch(
            'SELECT g.*, p.name AS pole_name, l.name AS level_name
             FROM grades g
             LEFT JOIN poles p ON p.id = g.pole_id
             LEFT JOIN salary_levels l ON l.id = g.salary_level_id
             WHERE g.id = ?' . ($withDeleted ? '' : ' AND g.deleted_at IS NULL'),
            [$id]
        );
    }

    /** Membres actuels d'un grade : personnages actifs (interne) ou comptes (externe). */
    public static function gradeMembers(array $grade): array
    {
        if ((int) $grade['is_external'] === 1) {
            return Database::fetchAll(
                'SELECT a.id AS account_id, a.avatar_url, a.discord_username, a.discord_global_name,
                        COALESCE(NULLIF(a.discord_global_name, \'\'), a.discord_username) AS display_name
                 FROM accounts a WHERE a.external_grade_id = ? ORDER BY display_name',
                [(int) $grade['id']]
            );
        }
        return Database::fetchAll(
            "SELECT c.id AS character_id, c.account_id, a.avatar_url,
                    CONCAT(c.first_name, ' ', c.last_name) AS display_name
             FROM characters c
             LEFT JOIN accounts a ON a.id = c.account_id
             WHERE c.grade_id = ? AND c.status = 'active' AND c.deleted_at IS NULL
             ORDER BY c.last_name, c.first_name",
            [(int) $grade['id']]
        );
    }

    /** Catalogue des permissions, groupé par page : [page => [lignes]]. */
    public static function catalog(): array
    {
        $grouped = [];
        foreach (Database::fetchAll('SELECT * FROM permissions ORDER BY position, permission_key') as $row) {
            $grouped[$row['page']][] = $row;
        }
        return $grouped;
    }

    /** Liste à plat du catalogue : [clé => ligne]. */
    public static function catalogFlat(): array
    {
        $flat = [];
        foreach (self::catalog() as $rows) {
            foreach ($rows as $row) {
                $flat[$row['permission_key']] = $row;
            }
        }
        return $flat;
    }

    /** Portées autorisées pour une permission du catalogue. */
    public static function allowedScopes(array $permission): array
    {
        return (int) $permission['has_scope'] === 1 ? ['none', 'self', 'pole', 'all'] : ['none', 'all'];
    }

    /** Permissions d'un grade : [clé => portée] (les absentes valent « none »). */
    public static function gradePermissions(int $gradeId): array
    {
        $map = [];
        foreach (Database::fetchAll('SELECT permission_key, scope FROM grade_permissions WHERE grade_id = ?', [$gradeId]) as $row) {
            $map[$row['permission_key']] = $row['scope'];
        }
        return $map;
    }

    /** Permissions par défaut d'un pôle : [clé => portée]. */
    public static function poleDefaults(int $poleId): array
    {
        $map = [];
        foreach (Database::fetchAll('SELECT permission_key, scope FROM pole_default_permissions WHERE pole_id = ?', [$poleId]) as $row) {
            $map[$row['permission_key']] = $row['scope'];
        }
        return $map;
    }

    /** Toutes les permissions de tous les grades : [grade_id => [clé => portée]]. */
    public static function allGradePermissions(): array
    {
        $all = [];
        foreach (Database::fetchAll('SELECT grade_id, permission_key, scope FROM grade_permissions') as $row) {
            $all[(int) $row['grade_id']][$row['permission_key']] = $row['scope'];
        }
        return $all;
    }

    /** Tous les défauts de pôle : [pole_id => [clé => portée]]. */
    public static function allPoleDefaults(): array
    {
        $all = [];
        foreach (Database::fetchAll('SELECT pole_id, permission_key, scope FROM pole_default_permissions') as $row) {
            $all[(int) $row['pole_id']][$row['permission_key']] = $row['scope'];
        }
        return $all;
    }

    // =========================================================================
    // Hiérarchie : qui peut toucher à quoi
    // =========================================================================

    public static function isSuperAdmin(array $actor): bool
    {
        return (int) ($actor['is_superadmin'] ?? 0) === 1;
    }

    /** Position du grade interne de l'acteur (1 = le plus haut), ou null s'il n'en a pas. */
    public static function actorPosition(array $actor): ?int
    {
        return self::isSuperAdmin($actor) ? null : Signup::ownGradePosition($actor);
    }

    /** Ce grade est-il celui de l'acteur (grade interne actif ou grade externe) ? */
    public static function isOwnGrade(array $actor, array $grade): bool
    {
        if ((int) $grade['is_external'] === 1) {
            return (int) ($actor['external_grade_id'] ?? 0) === (int) $grade['id'];
        }
        return (bool) Database::value(
            "SELECT 1 FROM characters WHERE account_id = ? AND grade_id = ? AND status = 'active' AND deleted_at IS NULL LIMIT 1",
            [(int) $actor['id'], (int) $grade['id']]
        );
    }

    /** Peut modifier le nom, la couleur, le pôle, la rémunération… (son grade et en dessous). */
    public static function canEditGrade(array $actor, array $grade): bool
    {
        if (self::isSuperAdmin($actor)) {
            return true;
        }
        if ((int) $grade['is_external'] === 1) {
            return !self::isOwnGrade($actor, $grade);
        }
        $own = self::actorPosition($actor);
        return $own === null || (int) $grade['position'] >= $own;
    }

    /** Peut régler les permissions, supprimer ou déplacer (strictement sous son grade). */
    public static function canControlGrade(array $actor, array $grade): bool
    {
        if (self::isSuperAdmin($actor)) {
            return true;
        }
        if (self::isOwnGrade($actor, $grade)) {
            return false;
        }
        if ((int) $grade['is_external'] === 1) {
            return true;
        }
        $own = self::actorPosition($actor);
        return $own === null || (int) $grade['position'] > $own;
    }

    /** Explication affichée quand un grade est verrouillé pour l'acteur. */
    public static function lockReason(array $actor, array $grade): string
    {
        if (self::isOwnGrade($actor, $grade)) {
            return 'C\'est ton grade : un gradé au-dessus de toi (ou le super-administrateur) doit le régler.';
        }
        return 'Ce grade est au-dessus du tien dans la hiérarchie.';
    }

    /**
     * Vérifie qu'un ensemble de portées ne dépasse pas celles de l'acteur.
     * $current : portées déjà en place (une portée déjà là et inchangée est tolérée).
     * Renvoie la liste des libellés en dépassement.
     */
    public static function scopesBeyondActor(array $actor, array $scopes, array $current = []): array
    {
        if (self::isSuperAdmin($actor)) {
            return [];
        }
        $catalog = self::catalogFlat();
        $beyond = [];
        foreach ($scopes as $key => $scope) {
            if ($scope === 'none' || ($current[$key] ?? 'none') === $scope) {
                continue;
            }
            if (Permissions::rank($scope) > Permissions::rank(Permissions::scope($key))) {
                $beyond[] = $catalog[$key]['label'] ?? $key;
            }
        }
        return $beyond;
    }

    /** « A, B, C et 4 autres » : liste courte pour un message. */
    public static function shortList(array $items, int $max = 3): string
    {
        if (count($items) <= $max) {
            return implode(', ', $items);
        }
        $rest = count($items) - $max;
        return implode(', ', array_slice($items, 0, $max)) . ' et ' . $rest . ' autre' . ($rest > 1 ? 's' : '');
    }

    // =========================================================================
    // Grades
    // =========================================================================

    /** Valeurs d'un grade à partir d'un formulaire. Lève FormError. */
    public static function gradeInput(array $post, bool $external): array
    {
        $errors = [];
        $name  = trim((string) ($post['name'] ?? ''));
        $color = strtolower(trim((string) ($post['color'] ?? '')));

        if ($name === '' || mb_strlen($name) > 64) {
            $errors['name'] = 'Le nom est obligatoire (64 caractères au plus).';
        }
        if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
            $errors['color'] = 'Choisis une couleur.';
        }

        if ($external) {
            if ($errors) {
                throw new FormError($errors);
            }
            return [
                'name' => $name, 'color' => $color, 'pole_id' => null, 'salary_level_id' => null,
                'pay_mode' => 'fixed', 'quota_minutes' => 0, 'base_amount' => 0, 'rate_per_hour' => 0,
                'default_fixed_amount' => null, 'subject_to_slot' => 0,
            ];
        }

        $poleId  = (int) ($post['pole_id'] ?? 0);
        $levelId = (int) ($post['salary_level_id'] ?? 0);
        if (self::pole($poleId) === null) {
            $errors['pole_id'] = 'Choisis un pôle.';
        }
        if (self::level($levelId) === null) {
            $errors['salary_level_id'] = 'Choisis un niveau de plafond.';
        }

        $payMode = (string) ($post['pay_mode'] ?? '');
        if (!in_array($payMode, ['fixed', 'variable'], true)) {
            $errors['pay_mode'] = 'Choisis un mode de rémunération.';
            $payMode = 'variable';
        }

        $quotaRaw = trim((string) ($post['quota'] ?? ''));
        $baseRaw  = trim((string) ($post['base_amount'] ?? ''));
        $rateRaw  = trim((string) ($post['rate_per_hour'] ?? ''));
        $fixedRaw = trim((string) ($post['default_fixed_amount'] ?? ''));

        $quota = $quotaRaw === '' ? null : parse_hours($quotaRaw);
        $base  = $baseRaw === '' ? 0 : parse_amount($baseRaw);
        $rate  = $rateRaw === '' ? 0 : parse_amount($rateRaw);
        $fixed = $fixedRaw === '' ? null : parse_amount($fixedRaw);

        if ($payMode === 'variable') {
            if ($quota === null || $quota <= 0 || $quota > 168 * 60) {
                $errors['quota'] = 'Quota d\'heures invalide (ex. 10,5 ou 10h30).';
            }
            if ($base === null) {
                $errors['base_amount'] = 'Montant invalide (chiffres uniquement).';
            }
            if ($rate === null) {
                $errors['rate_per_hour'] = 'Montant invalide (chiffres uniquement).';
            }
        } else {
            if ($fixedRaw !== '' && $fixed === null) {
                $errors['default_fixed_amount'] = 'Montant invalide (chiffres uniquement).';
            }
            // En prime fixe, on garde les valeurs variables saisies (utiles si on rebascule).
            $quota ??= 630;
            $base  ??= 0;
            $rate  ??= 0;
        }

        if ($errors) {
            throw new FormError($errors);
        }

        return [
            'name' => $name, 'color' => $color, 'pole_id' => $poleId, 'salary_level_id' => $levelId,
            'pay_mode' => $payMode, 'quota_minutes' => (int) $quota, 'base_amount' => (int) $base,
            'rate_per_hour' => (int) $rate, 'default_fixed_amount' => $payMode === 'fixed' ? $fixed : null,
            'subject_to_slot' => !empty($post['subject_to_slot']) ? 1 : 0,
        ];
    }

    /** Crée un grade (placé en bas de la hiérarchie). Les permissions viennent du pôle. */
    public static function createGrade(array $actor, array $data, bool $external): int
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $position = (int) Database::value(
                'SELECT COALESCE(MAX(position), 0) + 1 FROM grades WHERE is_external = ? AND deleted_at IS NULL',
                [$external ? 1 : 0]
            );
            Database::query(
                'INSERT INTO grades (name, color, position, pole_id, salary_level_id, pay_mode, quota_minutes,
                                     base_amount, rate_per_hour, default_fixed_amount, subject_to_slot, is_external, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $data['name'], $data['color'], $position, $data['pole_id'], $data['salary_level_id'],
                    $data['pay_mode'], $data['quota_minutes'], $data['base_amount'], $data['rate_per_hour'],
                    $data['default_fixed_amount'], $data['subject_to_slot'], $external ? 1 : 0, now(),
                ]
            );
            $id = Database::lastId();

            $permissions = [];
            if (!$external && $data['pole_id'] !== null) {
                $permissions = self::poleDefaults((int) $data['pole_id']);
                self::writeGradePermissions($id, $permissions);
            }

            ActivityLog::record(
                'grade.create', 'grades', $id, null,
                $data + ['position' => $position, 'is_external' => $external ? 1 : 0, 'permissions' => $permissions],
                ($external ? 'Grade externe créé : ' : 'Grade créé : ') . $data['name']
            );
            $pdo->commit();
            Permissions::forget();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Modifie un grade. Renvoie le nombre de champs changés. */
    public static function updateGrade(array $actor, int $id, array $data): int
    {
        $grade = self::grade($id);
        if ($grade === null) {
            throw new DomainException('Ce grade n\'existe plus.');
        }
        if (!self::canEditGrade($actor, $grade)) {
            throw new DomainException(self::lockReason($actor, $grade));
        }

        $before = [];
        $after  = [];
        foreach (self::GRADE_FIELDS as $field) {
            $old = $grade[$field] === null ? null : (string) $grade[$field];
            $new = $data[$field] === null ? null : (string) $data[$field];
            if ($old !== $new) {
                $before[$field] = $grade[$field];
                $after[$field]  = $data[$field];
            }
        }
        if ($after === []) {
            return 0;
        }

        $set = implode(', ', array_map(fn ($f) => "$f = ?", array_keys($after)));
        Database::query("UPDATE grades SET $set, updated_at = ? WHERE id = ?", [...array_values($after), now(), $id]);
        ActivityLog::record('grade.update', 'grades', $id, $before, $after, 'Grade modifié : ' . $data['name']);
        return count($after);
    }

    /**
     * Nouvel ordre de la hiérarchie (liste d'identifiants, du plus haut au plus bas).
     * Un gradé ne peut ni déplacer les grades au-dessus du sien, ni le sien,
     * ni placer un grade au-dessus du sien.
     */
    public static function reorderGrades(array $actor, array $ids, bool $external): void
    {
        $current = self::grades($external);
        $currentIds = array_map(fn ($g) => (int) $g['id'], $current);
        $ids = array_values(array_map('intval', $ids));

        $sortedNew = $ids;
        $sortedOld = $currentIds;
        sort($sortedNew);
        sort($sortedOld);
        if ($sortedNew !== $sortedOld) {
            throw new DomainException('La liste des grades a changé entre-temps. Recharge la page et recommence.');
        }
        if ($ids === $currentIds) {
            return;
        }

        if (!$external && !self::isSuperAdmin($actor)) {
            $own = self::actorPosition($actor);
            if ($own !== null) {
                // Les grades au-dessus du sien ET le sien restent en tête, dans le même ordre.
                $locked = array_values(array_map(
                    fn ($g) => (int) $g['id'],
                    array_filter($current, fn ($g) => (int) $g['position'] <= $own)
                ));
                if (array_slice($ids, 0, count($locked)) !== $locked) {
                    throw new DomainException('Tu ne peux pas déplacer ton grade, ni les grades au-dessus, ni placer un grade au-dessus du tien.');
                }
            }
        }
        if ($external && !self::isSuperAdmin($actor)) {
            foreach ($current as $g) {
                if (self::isOwnGrade($actor, $g) && array_search((int) $g['id'], $ids, true) !== array_search((int) $g['id'], $currentIds, true)) {
                    throw new DomainException('Tu ne peux pas déplacer ton propre grade.');
                }
            }
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $before = [];
            foreach ($current as $g) {
                $before[(int) $g['id']] = (int) $g['position'];
            }
            $after = [];
            foreach ($ids as $i => $gid) {
                $after[$gid] = $i + 1;
                Database::query('UPDATE grades SET position = ?, updated_at = ? WHERE id = ?', [$i + 1, now(), $gid]);
            }
            ActivityLog::record(
                'grade.reorder', 'grades', null, ['positions' => $before], ['positions' => $after],
                $external ? 'Ordre des grades externes modifié' : 'Hiérarchie des grades modifiée'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Grades vers lesquels on peut basculer les membres d'un grade supprimé. */
    public static function transferTargets(array $actor, array $grade): array
    {
        $own = self::actorPosition($actor);
        $targets = [];
        foreach (self::grades((int) $grade['is_external'] === 1) as $g) {
            if ((int) $g['id'] === (int) $grade['id']) {
                continue;
            }
            if ((int) $grade['is_external'] === 0 && $own !== null && (int) $g['position'] < $own) {
                continue; // pas de promotion au-dessus de son propre grade
            }
            if ((int) $grade['is_external'] === 1 && self::scopesBeyondActor($actor, self::gradePermissions((int) $g['id'])) !== []) {
                continue; // on ne donne pas un grade externe plus puissant que soi
            }
            $targets[] = $g;
        }
        return $targets;
    }

    /**
     * Supprime un grade (corbeille). Ses membres actuels basculent vers $targetId.
     * Grade externe : $targetId = 0 retire simplement le grade aux comptes.
     */
    public static function deleteGrade(array $actor, int $id, int $targetId): string
    {
        $grade = self::grade($id);
        if ($grade === null) {
            throw new DomainException('Ce grade n\'existe plus.');
        }
        if (!self::canControlGrade($actor, $grade)) {
            throw new DomainException(self::lockReason($actor, $grade));
        }
        $external = (int) $grade['is_external'] === 1;
        if (!$external && count(self::grades(false)) <= 1) {
            throw new DomainException('Il faut garder au moins un grade.');
        }

        $members = self::gradeMembers($grade);
        $target  = null;
        if ($members !== []) {
            if ($external && $targetId === 0) {
                $target = null;
            } else {
                foreach (self::transferTargets($actor, $grade) as $g) {
                    if ((int) $g['id'] === $targetId) {
                        $target = $g;
                    }
                }
                if ($target === null) {
                    throw new FormError(['target_id' => 'Choisis vers quel grade basculer ' . (count($members) > 1 ? 'les ' . count($members) . ' membres' : 'le membre') . '.']);
                }
            }
        }

        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        ActivityLog::beginBatch();
        try {
            $moved = [];
            foreach ($members as $m) {
                if ($external) {
                    $aid = (int) $m['account_id'];
                    Database::query('UPDATE accounts SET external_grade_id = ? WHERE id = ?', [$target['id'] ?? null, $aid]);
                    ActivityLog::record(
                        'account.external_grade', 'accounts', $aid,
                        ['external_grade_id' => $id], ['external_grade_id' => $target['id'] ?? null],
                        $m['display_name'] . ' : ' . $grade['name'] . ' → ' . ($target['name'] ?? 'aucun grade externe')
                    );
                    $moved[] = $aid;
                } else {
                    $cid = (int) $m['character_id'];
                    Database::query('UPDATE characters SET grade_id = ?, updated_at = ? WHERE id = ?', [$target['id'], $now, $cid]);
                    Database::query('UPDATE character_grade_history SET ends_at = ? WHERE character_id = ? AND ends_at IS NULL', [$now, $cid]);
                    Database::query(
                        'INSERT INTO character_grade_history (character_id, grade_id, starts_at, changed_by) VALUES (?, ?, ?, ?)',
                        [$cid, $target['id'], $now, (int) $actor['id']]
                    );
                    ActivityLog::record(
                        'character.grade_change', 'characters', $cid,
                        ['grade_id' => $id], ['grade_id' => (int) $target['id']],
                        $m['display_name'] . ' : ' . $grade['name'] . ' → ' . $target['name'] . ' (grade supprimé)'
                    );
                    $moved[] = $cid;
                }
            }

            Database::query('UPDATE grades SET deleted_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $id]);
            self::compactPositions('grades', 'is_external = ?', [$external ? 1 : 0]);
            ActivityLog::record(
                'grade.delete', 'grades', $id,
                ['deleted_at' => null],
                ['deleted_at' => $now, 'moved_to' => $target['id'] ?? null, 'moved' => $moved],
                'Grade supprimé : ' . $grade['name'] . ($moved ? ' (' . count($moved) . ' membre' . (count($moved) > 1 ? 's' : '') . ' → ' . ($target['name'] ?? 'aucun') . ')' : '')
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        } finally {
            ActivityLog::endBatch();
        }
        Permissions::forget();
        return $grade['name'];
    }

    /** Restaure un grade supprimé, placé en bas de la hiérarchie. */
    public static function restoreGrade(array $actor, int $id): string
    {
        $grade = self::grade($id, true);
        if ($grade === null || $grade['deleted_at'] === null) {
            throw new DomainException('Ce grade n\'est pas dans la corbeille.');
        }
        $external = (int) $grade['is_external'] === 1;
        $changes = ['deleted_at' => null];
        $changes['position'] = (int) Database::value(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM grades WHERE is_external = ? AND deleted_at IS NULL',
            [$external ? 1 : 0]
        );
        // Pôle ou niveau supprimé entre-temps : on prend le premier disponible.
        if (!$external) {
            if ($grade['pole_id'] === null || self::pole((int) $grade['pole_id']) === null) {
                $changes['pole_id'] = (int) (self::poles()[0]['id'] ?? 0) ?: null;
            }
            if ($grade['salary_level_id'] === null || self::level((int) $grade['salary_level_id']) === null) {
                $changes['salary_level_id'] = (int) (self::levels()[0]['id'] ?? 0) ?: null;
            }
        }
        $set = implode(', ', array_map(fn ($f) => "$f = ?", array_keys($changes)));
        Database::query("UPDATE grades SET $set, updated_at = ? WHERE id = ?", [...array_values($changes), now(), $id]);
        self::compactPositions('grades', 'is_external = ?', [$external ? 1 : 0]);
        ActivityLog::record(
            'grade.restore', 'grades', $id,
            array_intersect_key($grade, $changes), $changes,
            'Grade restauré : ' . $grade['name']
        );
        Permissions::forget();
        return $grade['name'];
    }

    /** Renumérote les positions 1, 2, 3… (après une suppression ou une restauration). */
    private static function compactPositions(string $table, string $where = '1 = 1', array $params = []): void
    {
        $ids = array_map('intval', array_column(
            Database::fetchAll("SELECT id FROM $table WHERE deleted_at IS NULL AND $where ORDER BY position, id", $params),
            'id'
        ));
        foreach ($ids as $i => $id) {
            Database::query("UPDATE $table SET position = ? WHERE id = ? AND position <> ?", [$i + 1, $id, $i + 1]);
        }
    }

    // =========================================================================
    // Permissions
    // =========================================================================

    /** Remplace les permissions d'un grade (sans contrôle : usage interne). */
    private static function writeGradePermissions(int $gradeId, array $scopes): void
    {
        Database::query('DELETE FROM grade_permissions WHERE grade_id = ?', [$gradeId]);
        foreach ($scopes as $key => $scope) {
            if ($scope !== 'none') {
                Database::query('INSERT INTO grade_permissions (grade_id, permission_key, scope) VALUES (?, ?, ?)', [$gradeId, $key, $scope]);
            }
        }
    }

    /** Remplace les défauts d'un pôle (sans contrôle : usage interne). */
    private static function writePoleDefaults(int $poleId, array $scopes): void
    {
        Database::query('DELETE FROM pole_default_permissions WHERE pole_id = ?', [$poleId]);
        foreach ($scopes as $key => $scope) {
            if ($scope !== 'none') {
                Database::query('INSERT INTO pole_default_permissions (pole_id, permission_key, scope) VALUES (?, ?, ?)', [$poleId, $key, $scope]);
            }
        }
    }

    /**
     * Normalise une saisie [clé => portée] sur tout le catalogue.
     * Une portée inconnue ou non autorisée pour la permission lève une erreur.
     */
    public static function normalizeScopes(array $input): array
    {
        $scopes = [];
        foreach (self::catalogFlat() as $key => $perm) {
            $scope = (string) ($input[$key] ?? 'none');
            if (!in_array($scope, self::allowedScopes($perm), true)) {
                throw new DomainException('Portée invalide pour « ' . $perm['label'] . ' ».');
            }
            $scopes[$key] = $scope;
        }
        return $scopes;
    }

    /** Différences entre deux jeux de portées : [before, after] limités aux clés changées. */
    private static function diffScopes(array $old, array $new): array
    {
        $before = [];
        $after  = [];
        foreach ($new as $key => $scope) {
            $was = $old[$key] ?? 'none';
            if ($was !== $scope) {
                $before[$key] = $was;
                $after[$key]  = $scope;
            }
        }
        return [$before, $after];
    }

    /** Enregistre les permissions d'un grade. Renvoie le nombre de permissions changées. */
    public static function saveGradePermissions(array $actor, int $gradeId, array $input): int
    {
        $grade = self::grade($gradeId);
        if ($grade === null) {
            throw new DomainException('Ce grade n\'existe plus.');
        }
        if (!self::canControlGrade($actor, $grade)) {
            throw new DomainException(self::lockReason($actor, $grade));
        }
        $scopes  = self::normalizeScopes($input);
        $current = self::gradePermissions($gradeId);
        $beyond  = self::scopesBeyondActor($actor, $scopes, $current);
        if ($beyond !== []) {
            throw new DomainException('Tu ne peux pas donner plus que tes propres droits : ' . self::shortList($beyond) . '.');
        }
        [$before, $after] = self::diffScopes($current, $scopes);
        if ($after === []) {
            return 0;
        }

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            self::writeGradePermissions($gradeId, $scopes);
            ActivityLog::record(
                'grade.permissions', 'grades', $gradeId, $before, $after,
                'Permissions du grade ' . $grade['name'] . ' : ' . count($after) . ' changement' . (count($after) > 1 ? 's' : '')
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Permissions::forget();
        return count($after);
    }

    /** Enregistre les permissions par défaut d'un pôle. */
    public static function savePoleDefaults(array $actor, int $poleId, array $input): int
    {
        $pole = self::pole($poleId);
        if ($pole === null) {
            throw new DomainException('Ce pôle n\'existe plus.');
        }
        $scopes  = self::normalizeScopes($input);
        $current = self::poleDefaults($poleId);
        $beyond  = self::scopesBeyondActor($actor, $scopes, $current);
        if ($beyond !== []) {
            throw new DomainException('Tu ne peux pas donner plus que tes propres droits : ' . self::shortList($beyond) . '.');
        }
        [$before, $after] = self::diffScopes($current, $scopes);
        if ($after === []) {
            return 0;
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            self::writePoleDefaults($poleId, $scopes);
            ActivityLog::record(
                'pole.defaults', 'poles', $poleId, $before, $after,
                'Permissions par défaut du pôle ' . $pole['name'] . ' : ' . count($after) . ' changement' . (count($after) > 1 ? 's' : '')
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return count($after);
    }

    /**
     * Aperçu de l'application des défauts d'un pôle à ses grades :
     * pour chaque grade, nombre de droits ajoutés / élargis et retirés / réduits.
     */
    public static function previewPoleDefaults(array $actor, int $poleId): array
    {
        $defaults = self::normalizeScopes(self::poleDefaults($poleId));
        $rows = [];
        foreach (self::grades(false) as $g) {
            if ((int) $g['pole_id'] !== $poleId) {
                continue;
            }
            $current = self::gradePermissions((int) $g['id']);
            $up = 0;
            $down = 0;
            foreach ($defaults as $key => $scope) {
                $diff = Permissions::rank($scope) - Permissions::rank($current[$key] ?? 'none');
                if ($diff > 0) {
                    $up++;
                } elseif ($diff < 0) {
                    $down++;
                }
            }
            $rows[] = $g + [
                'gain' => $up,
                'loss' => $down,
                'allowed' => self::canControlGrade($actor, $g) && self::scopesBeyondActor($actor, $defaults, $current) === [],
            ];
        }
        return $rows;
    }

    /** Applique les défauts du pôle aux grades cochés. Renvoie les noms des grades modifiés. */
    public static function applyPoleDefaults(array $actor, int $poleId, array $gradeIds): array
    {
        $pole = self::pole($poleId);
        if ($pole === null) {
            throw new DomainException('Ce pôle n\'existe plus.');
        }
        $wanted = array_map('intval', $gradeIds);
        $defaults = self::poleDefaults($poleId);
        $done = [];
        ActivityLog::beginBatch();
        try {
            foreach (self::previewPoleDefaults($actor, $poleId) as $g) {
                if (!in_array((int) $g['id'], $wanted, true)) {
                    continue;
                }
                if (!$g['allowed']) {
                    throw new DomainException('Tu ne peux pas modifier les permissions du grade ' . $g['name'] . '.');
                }
                if (self::saveGradePermissions($actor, (int) $g['id'], $defaults) > 0) {
                    $done[] = $g['name'];
                }
            }
        } finally {
            ActivityLog::endBatch();
        }
        return $done;
    }

    // =========================================================================
    // Pôles
    // =========================================================================

    public static function poleInput(array $post): array
    {
        $errors = [];
        $name  = trim((string) ($post['name'] ?? ''));
        $color = strtolower(trim((string) ($post['color'] ?? '')));
        if ($name === '' || mb_strlen($name) > 64) {
            $errors['name'] = 'Le nom est obligatoire (64 caractères au plus).';
        }
        if (!preg_match('/^#[0-9a-f]{6}$/', $color)) {
            $errors['color'] = 'Choisis une couleur.';
        }
        if ($errors) {
            throw new FormError($errors);
        }
        return ['name' => $name, 'color' => $color, 'is_direction' => !empty($post['is_direction']) ? 1 : 0];
    }

    /** Crée un pôle ; ses permissions par défaut peuvent être copiées d'un autre pôle. */
    public static function createPole(array $actor, array $data, int $copyFromPoleId = 0): int
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM poles WHERE deleted_at IS NULL');
            Database::query(
                'INSERT INTO poles (name, color, position, is_direction, created_at) VALUES (?, ?, ?, ?, ?)',
                [$data['name'], $data['color'], $position, $data['is_direction'], now()]
            );
            $id = Database::lastId();
            $defaults = [];
            if ($copyFromPoleId > 0 && self::pole($copyFromPoleId) !== null) {
                $defaults = self::poleDefaults($copyFromPoleId);
                $beyond = self::scopesBeyondActor($actor, $defaults);
                if ($beyond !== []) {
                    throw new DomainException('Tu ne peux pas copier des droits que tu n\'as pas : ' . self::shortList($beyond) . '.');
                }
                self::writePoleDefaults($id, $defaults);
            }
            ActivityLog::record('pole.create', 'poles', $id, null, $data + ['position' => $position, 'defaults' => $defaults], 'Pôle créé : ' . $data['name']);
            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function updatePole(array $actor, int $id, array $data): int
    {
        $pole = self::pole($id);
        if ($pole === null) {
            throw new DomainException('Ce pôle n\'existe plus.');
        }
        $before = [];
        $after  = [];
        foreach (['name', 'color', 'is_direction'] as $f) {
            if ((string) $pole[$f] !== (string) $data[$f]) {
                $before[$f] = $pole[$f];
                $after[$f]  = $data[$f];
            }
        }
        if ($after === []) {
            return 0;
        }
        $set = implode(', ', array_map(fn ($f) => "$f = ?", array_keys($after)));
        Database::query("UPDATE poles SET $set, updated_at = ? WHERE id = ?", [...array_values($after), now(), $id]);
        ActivityLog::record('pole.update', 'poles', $id, $before, $after, 'Pôle modifié : ' . $data['name']);
        return count($after);
    }

    /** Supprime un pôle (corbeille). Ses grades basculent vers $targetId. */
    public static function deletePole(array $actor, int $id, int $targetId): string
    {
        $pole = self::pole($id);
        if ($pole === null) {
            throw new DomainException('Ce pôle n\'existe plus.');
        }
        if (count(self::poles()) <= 1) {
            throw new DomainException('Il faut garder au moins un pôle.');
        }
        $grades = array_values(array_filter(self::grades(false), fn ($g) => (int) $g['pole_id'] === $id));
        $target = null;
        if ($grades !== []) {
            $target = $targetId !== $id ? self::pole($targetId) : null;
            if ($target === null) {
                throw new FormError(['target_id' => 'Choisis vers quel pôle déplacer ' . (count($grades) > 1 ? 'les ' . count($grades) . ' grades' : 'le grade') . '.']);
            }
            foreach ($grades as $g) {
                if (!self::canEditGrade($actor, $g)) {
                    throw new DomainException('Le grade ' . $g['name'] . ' est au-dessus du tien : tu ne peux pas changer son pôle.');
                }
            }
        }

        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        ActivityLog::beginBatch();
        try {
            foreach ($grades as $g) {
                Database::query('UPDATE grades SET pole_id = ?, updated_at = ? WHERE id = ?', [$target['id'], $now, $g['id']]);
                ActivityLog::record('grade.update', 'grades', (int) $g['id'], ['pole_id' => $id], ['pole_id' => (int) $target['id']], 'Grade ' . $g['name'] . ' déplacé vers le pôle ' . $target['name']);
            }
            Database::query('UPDATE poles SET deleted_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $id]);
            self::compactPositions('poles');
            ActivityLog::record(
                'pole.delete', 'poles', $id, ['deleted_at' => null],
                ['deleted_at' => $now, 'moved_to' => $target['id'] ?? null, 'grades' => array_map(fn ($g) => (int) $g['id'], $grades)],
                'Pôle supprimé : ' . $pole['name']
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        } finally {
            ActivityLog::endBatch();
        }
        Permissions::forget();
        return $pole['name'];
    }

    public static function restorePole(array $actor, int $id): string
    {
        $pole = self::pole($id, true);
        if ($pole === null || $pole['deleted_at'] === null) {
            throw new DomainException('Ce pôle n\'est pas dans la corbeille.');
        }
        $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM poles WHERE deleted_at IS NULL');
        Database::query('UPDATE poles SET deleted_at = NULL, position = ?, updated_at = ? WHERE id = ?', [$position, now(), $id]);
        self::compactPositions('poles');
        ActivityLog::record('pole.restore', 'poles', $id, ['deleted_at' => $pole['deleted_at']], ['deleted_at' => null, 'position' => $position], 'Pôle restauré : ' . $pole['name']);
        return $pole['name'];
    }

    // =========================================================================
    // Niveaux de plafond
    // =========================================================================

    public static function levelInput(array $post): array
    {
        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new FormError(['name' => 'Le nom est obligatoire (64 caractères au plus).']);
        }
        return ['name' => $name];
    }

    /**
     * Change le niveau de plafond de plusieurs grades d'un coup ([grade_id => level_id]).
     * Un gradé ne change que les grades strictement sous le sien (super-admin : tous).
     * Renvoie le nombre de grades modifiés.
     */
    public static function setGradeLevels(array $actor, array $wanted): int
    {
        $levels = [];
        foreach (self::levels() as $l) {
            $levels[(int) $l['id']] = (string) $l['name'];
        }
        $changed = 0;
        foreach (self::grades(false) as $g) {
            $gid = (int) $g['id'];
            if (!array_key_exists($gid, $wanted)) {
                continue;
            }
            $new = (int) $wanted[$gid];
            $old = $g['salary_level_id'] === null ? 0 : (int) $g['salary_level_id'];
            if ($new === $old) {
                continue;
            }
            if (!isset($levels[$new])) {
                throw new DomainException('Niveau inconnu pour le grade « ' . $g['name'] . ' ».');
            }
            if (!self::canControlGrade($actor, $g)) {
                throw new DomainException('Tu ne peux pas changer le niveau du grade « ' . $g['name'] . ' » : ' . self::lockReason($actor, $g));
            }
            Database::query('UPDATE grades SET salary_level_id = ?, updated_at = ? WHERE id = ?', [$new, now(), $gid]);
            ActivityLog::record('grade.update', 'grades', $gid, ['salary_level_id' => $old === 0 ? null : $old], ['salary_level_id' => $new],
                'Grade ' . $g['name'] . ' plafonné au niveau « ' . $levels[$new] . ' »' . ($old !== 0 && isset($levels[$old]) ? ' (avant : « ' . $levels[$old] . ' »)' : ''));
            $changed++;
        }
        return $changed;
    }

    public static function createLevel(array $actor, array $data): int
    {
        $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM salary_levels WHERE deleted_at IS NULL');
        Database::query('INSERT INTO salary_levels (name, position, created_at) VALUES (?, ?, ?)', [$data['name'], $position, now()]);
        $id = Database::lastId();
        ActivityLog::record('level.create', 'salary_levels', $id, null, $data + ['position' => $position], 'Niveau de plafond créé : ' . $data['name']);
        return $id;
    }

    public static function updateLevel(array $actor, int $id, array $data): int
    {
        $level = self::level($id);
        if ($level === null) {
            throw new DomainException('Ce niveau n\'existe plus.');
        }
        if ($level['name'] === $data['name']) {
            return 0;
        }
        Database::query('UPDATE salary_levels SET name = ?, updated_at = ? WHERE id = ?', [$data['name'], now(), $id]);
        ActivityLog::record('level.update', 'salary_levels', $id, ['name' => $level['name']], ['name' => $data['name']], 'Niveau de plafond renommé : ' . $level['name'] . ' → ' . $data['name']);
        return 1;
    }

    /** Supprime un niveau (corbeille). Ses grades basculent vers $targetId. */
    public static function deleteLevel(array $actor, int $id, int $targetId): string
    {
        $level = self::level($id);
        if ($level === null) {
            throw new DomainException('Ce niveau n\'existe plus.');
        }
        if (count(self::levels()) <= 1) {
            throw new DomainException('Il faut garder au moins un niveau de plafond.');
        }
        $grades = array_values(array_filter(self::grades(false), fn ($g) => (int) $g['salary_level_id'] === $id));
        $target = null;
        if ($grades !== []) {
            $target = $targetId !== $id ? self::level($targetId) : null;
            if ($target === null) {
                throw new FormError(['target_id' => 'Choisis vers quel niveau basculer ' . (count($grades) > 1 ? 'les ' . count($grades) . ' grades' : 'le grade') . '.']);
            }
            foreach ($grades as $g) {
                if (!self::canEditGrade($actor, $g)) {
                    throw new DomainException('Le grade ' . $g['name'] . ' est au-dessus du tien : tu ne peux pas changer son niveau.');
                }
            }
        }

        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        ActivityLog::beginBatch();
        try {
            foreach ($grades as $g) {
                Database::query('UPDATE grades SET salary_level_id = ?, updated_at = ? WHERE id = ?', [$target['id'], $now, $g['id']]);
                ActivityLog::record('grade.update', 'grades', (int) $g['id'], ['salary_level_id' => $id], ['salary_level_id' => (int) $target['id']], 'Grade ' . $g['name'] . ' : niveau de plafond ' . $target['name']);
            }
            Database::query('UPDATE salary_levels SET deleted_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $id]);
            self::compactPositions('salary_levels');
            ActivityLog::record(
                'level.delete', 'salary_levels', $id, ['deleted_at' => null],
                ['deleted_at' => $now, 'moved_to' => $target['id'] ?? null, 'grades' => array_map(fn ($g) => (int) $g['id'], $grades)],
                'Niveau de plafond supprimé : ' . $level['name']
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        } finally {
            ActivityLog::endBatch();
        }
        return $level['name'];
    }

    public static function restoreLevel(array $actor, int $id): string
    {
        $level = self::level($id, true);
        if ($level === null || $level['deleted_at'] === null) {
            throw new DomainException('Ce niveau n\'est pas dans la corbeille.');
        }
        $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM salary_levels WHERE deleted_at IS NULL');
        Database::query('UPDATE salary_levels SET deleted_at = NULL, position = ?, updated_at = ? WHERE id = ?', [$position, now(), $id]);
        self::compactPositions('salary_levels');
        ActivityLog::record('level.restore', 'salary_levels', $id, ['deleted_at' => $level['deleted_at']], ['deleted_at' => null, 'position' => $position], 'Niveau de plafond restauré : ' . $level['name']);
        return $level['name'];
    }

    // =========================================================================
    // Réordonner pôles et niveaux
    // =========================================================================

    /** Nouvel ordre des pôles ou des niveaux ($table : poles | salary_levels). */
    public static function reorder(string $table, array $ids): void
    {
        if (!in_array($table, ['poles', 'salary_levels'], true)) {
            throw new InvalidArgumentException($table);
        }
        $rows = $table === 'poles' ? self::poles() : self::levels();
        $currentIds = array_map(fn ($r) => (int) $r['id'], $rows);
        $ids = array_values(array_map('intval', $ids));
        $a = $ids;
        $b = $currentIds;
        sort($a);
        sort($b);
        if ($a !== $b) {
            throw new DomainException('La liste a changé entre-temps. Recharge la page et recommence.');
        }
        if ($ids === $currentIds) {
            return;
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $before = [];
            foreach ($rows as $r) {
                $before[(int) $r['id']] = (int) $r['position'];
            }
            $after = [];
            foreach ($ids as $i => $id) {
                $after[$id] = $i + 1;
                Database::query("UPDATE $table SET position = ?, updated_at = ? WHERE id = ?", [$i + 1, now(), $id]);
            }
            ActivityLog::record(
                $table === 'poles' ? 'pole.reorder' : 'level.reorder', $table, null,
                ['positions' => $before], ['positions' => $after],
                $table === 'poles' ? 'Ordre des pôles modifié' : 'Ordre des niveaux de plafond modifié'
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // =========================================================================
    // Grades externes attribués aux comptes
    // =========================================================================

    /** Comptes Discord connus, avec leur grade externe et leur personnage en cours. */
    public static function accounts(): array
    {
        return Database::fetchAll(
            "SELECT a.id, a.discord_id, a.discord_username, a.discord_global_name, a.avatar_url,
                    a.is_superadmin, a.is_blocked, a.external_grade_id, a.last_login_at,
                    COALESCE(NULLIF(a.discord_global_name, ''), a.discord_username) AS display_name,
                    g.name AS external_grade_name, g.color AS external_grade_color,
                    (SELECT CONCAT(c.first_name, ' ', c.last_name) FROM characters c
                     WHERE c.account_id = a.id AND c.status IN ('pending','active') AND c.deleted_at IS NULL LIMIT 1) AS character_name
             FROM accounts a
             LEFT JOIN grades g ON g.id = a.external_grade_id AND g.deleted_at IS NULL
             ORDER BY display_name"
        );
    }

    /** Attribue (ou retire, $gradeId = 0) un grade externe à un compte. */
    public static function setExternalGrade(array $actor, int $accountId, int $gradeId): array
    {
        $target = Database::fetch(
            "SELECT a.*, COALESCE(NULLIF(a.discord_global_name, ''), a.discord_username) AS display_name FROM accounts a WHERE a.id = ?",
            [$accountId]
        );
        if ($target === null) {
            throw new DomainException('Ce compte n\'existe pas.');
        }
        if ($accountId === (int) $actor['id'] && !self::isSuperAdmin($actor)) {
            throw new DomainException('Tu ne peux pas changer ton propre grade externe.');
        }
        $grade = null;
        if ($gradeId > 0) {
            $grade = self::grade($gradeId);
            if ($grade === null || (int) $grade['is_external'] !== 1) {
                throw new DomainException('Choisis un grade externe.');
            }
            $beyond = self::scopesBeyondActor($actor, self::gradePermissions($gradeId));
            if ($beyond !== []) {
                throw new DomainException('Ce grade externe a des droits que tu n\'as pas (' . self::shortList($beyond) . ') : tu ne peux pas l\'attribuer.');
            }
        }
        $old = $target['external_grade_id'] === null ? null : (int) $target['external_grade_id'];
        if ($old !== null && $old !== $gradeId) {
            $oldGrade = self::grade($old);
            if ($oldGrade !== null && self::scopesBeyondActor($actor, self::gradePermissions($old)) !== []) {
                throw new DomainException('Ce compte a un grade externe plus puissant que le tien : tu ne peux pas le modifier.');
            }
        }
        $new = $grade === null ? null : (int) $grade['id'];
        if ($old === $new) {
            return [$target, $grade];
        }
        Database::query('UPDATE accounts SET external_grade_id = ? WHERE id = ?', [$new, $accountId]);
        ActivityLog::record(
            'account.external_grade', 'accounts', $accountId,
            ['external_grade_id' => $old], ['external_grade_id' => $new],
            $target['display_name'] . ' : ' . ($grade ? 'grade externe ' . $grade['name'] : 'grade externe retiré')
        );
        return [$target, $grade];
    }
}
