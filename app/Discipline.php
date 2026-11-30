<?php
/**
 * Discipline et félicitations (cahier des charges, « Discipline et félicitations »).
 *
 * Avertissements
 *   - Types configurables (Réglages → Avertissements) : nom et malus (0 = ne
 *     retire pas d'argent). Le malus est recopié sur l'avertissement : changer
 *     le type ensuite ne touche pas aux avertissements déjà posés.
 *   - Le malus s'applique à la semaine de compta en cours au moment où
 *     l'avertissement est posé (week_id), sur le salaire total, avant le plafond
 *     (calcul dans Compta::computeLive).
 *   - Statut actif / inactif. Au bout du délai réglé, le site PROPOSE de le
 *     passer en inactif ; un gradé confirme. Le malus déjà appliqué reste.
 *   - À partir de X avertissements actifs (réglable), le site PROPOSE le
 *     licenciement. On peut passer outre : la proposition revient au prochain
 *     avertissement actif.
 *   - Poser un avertissement (team.warn) : uniquement sur un employé actif, de
 *     grade strictement inférieur au sien, jamais sur soi-même.
 *
 * Félicitations (team.commend)
 *   - Simple trace, ou prime ajoutée au salaire de la semaine en cours.
 *   - Jamais pour soi-même.
 *
 * Chaque entrée garde la date, le motif et l'auteur. L'employé voit son
 * historique, mais pas les montants (pas de fiche de paie) sauf s'il a une
 * permission qui les montre. Rien n'est supprimé : corbeille + journal.
 */

declare(strict_types=1);

final class Discipline
{
    /** Nom affiché d'un avertissement posé sans type (motif libre). */
    public const FREE_LABEL = 'Avertissement libre';

    /** Réglages (table settings). */
    public const SETTING_DELAY     = 'warning_inactive_after_days';
    public const SETTING_THRESHOLD = 'warning_dismissal_threshold';

    private static ?array $proposalsCache = null;

    // =========================================================================
    // Réglages
    // =========================================================================

    /** Délai (jours) après lequel le site propose de passer un avertissement en inactif. 0 = jamais. */
    public static function inactiveAfterDays(): int
    {
        return max(0, Settings::int(self::SETTING_DELAY, 30));
    }

    /** Nombre d'avertissements actifs à partir duquel le licenciement est proposé. 0 = jamais. */
    public static function dismissalThreshold(): int
    {
        return max(0, Settings::int(self::SETTING_THRESHOLD, 3));
    }

    public static function canManageTypes(): bool
    {
        return Permissions::can('settings.warning_types');
    }

    private static function assertManageTypes(): void
    {
        if (!self::canManageTypes()) {
            throw new DomainException('Ton grade ne te permet pas de gérer les avertissements dans les réglages.');
        }
    }

    public static function saveSettings(array $actor, array $post): string
    {
        self::assertManageTypes();
        $errors = [];
        $values = [];
        foreach ([self::SETTING_DELAY => 'delay', self::SETTING_THRESHOLD => 'threshold'] as $key => $field) {
            $raw = trim((string) ($post[$field] ?? ''));
            if ($raw === '') {
                $raw = '0';
            }
            if (!preg_match('/^\d{1,4}$/', $raw)) {
                $errors[$field] = 'Un nombre entier (0 pour désactiver).';
                continue;
            }
            $values[$key] = (string) (int) $raw;
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $before = [];
        $after = [];
        foreach ($values as $key => $value) {
            $old = (string) Settings::get($key, '');
            if ($old !== $value) {
                $before[$key] = $old;
                $after[$key] = $value;
                Settings::set($key, $value, (int) $actor['id']);
            }
        }
        if ($after === []) {
            return 'Aucun changement.';
        }
        ActivityLog::record(
            'settings.discipline', 'settings', null, $before, $after,
            'Règles des avertissements : inactif proposé après ' . self::daysText((int) $values[self::SETTING_DELAY])
            . ', licenciement proposé ' . self::thresholdText((int) $values[self::SETTING_THRESHOLD])
        );
        self::$proposalsCache = null;
        return 'Règles des avertissements enregistrées.';
    }

    public static function daysText(int $days): string
    {
        return $days === 0 ? 'jamais' : $days . ' jour' . ($days > 1 ? 's' : '');
    }

    public static function thresholdText(int $n): string
    {
        return $n === 0 ? 'jamais' : 'à partir de ' . $n . ' avertissement' . ($n > 1 ? 's' : '') . ' actif' . ($n > 1 ? 's' : '');
    }

    // =========================================================================
    // Types d'avertissement
    // =========================================================================

    public static function types(bool $deleted = false): array
    {
        return Database::fetchAll(
            'SELECT * FROM warning_types WHERE deleted_at IS ' . ($deleted ? 'NOT NULL ORDER BY deleted_at DESC' : 'NULL ORDER BY position, name, id')
        );
    }

    public static function type(int $id, bool $withDeleted = false): ?array
    {
        return Database::fetch(
            'SELECT * FROM warning_types WHERE id = ?' . ($withDeleted ? '' : ' AND deleted_at IS NULL'),
            [$id]
        );
    }

    /** Crée (id 0) ou modifie un type. */
    public static function saveType(array $actor, int $id, array $post): string
    {
        self::assertManageTypes();
        $errors = [];
        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            $errors['name'] = 'Indique un nom (64 caractères au maximum).';
        }
        $rawMalus = trim((string) ($post['malus_amount'] ?? ''));
        $malus = $rawMalus === '' ? 0 : parse_amount($rawMalus);
        if ($malus === null) {
            $errors['malus_amount'] = 'Un montant entier, ou 0 si ce type ne retire pas d\'argent.';
        }
        if ($name !== '' && Database::value(
            'SELECT COUNT(*) FROM warning_types WHERE deleted_at IS NULL AND LOWER(name) = LOWER(?) AND id <> ?',
            [$name, $id]
        )) {
            $errors['name'] = 'Un type porte déjà ce nom.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $now = now();
        if ($id === 0) {
            $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM warning_types WHERE deleted_at IS NULL');
            Database::query(
                'INSERT INTO warning_types (name, malus_amount, position, created_at) VALUES (?, ?, ?, ?)',
                [$name, $malus, $position, $now]
            );
            $newId = Database::lastId();
            ActivityLog::record('warning_type.create', 'warning_types', $newId, null, ['name' => $name, 'malus_amount' => $malus, 'position' => $position],
                'Type d\'avertissement créé : ' . $name . ($malus > 0 ? ' (malus ' . fmt_amount($malus) . ')' : ' (sans malus)'));
            return 'Type « ' . $name . ' » créé.';
        }
        $old = self::type($id) ?? throw new DomainException('Ce type n\'existe plus.');
        $before = [];
        $after = [];
        if ($old['name'] !== $name) {
            $before['name'] = $old['name'];
            $after['name'] = $name;
        }
        if ((int) $old['malus_amount'] !== $malus) {
            $before['malus_amount'] = (int) $old['malus_amount'];
            $after['malus_amount'] = $malus;
        }
        if ($after === []) {
            return 'Aucun changement.';
        }
        Database::query('UPDATE warning_types SET name = ?, malus_amount = ?, updated_at = ? WHERE id = ?', [$name, $malus, $now, $id]);
        ActivityLog::record('warning_type.update', 'warning_types', $id, $before, $after, 'Type d\'avertissement modifié : ' . $name);
        return 'Type « ' . $name . ' » enregistré. Les avertissements déjà posés gardent leur malus.';
    }

    public static function moveType(array $actor, int $id, string $direction): void
    {
        self::assertManageTypes();
        $types = self::types();
        $ids = array_map(fn ($t) => (int) $t['id'], $types);
        $i = array_search($id, $ids, true);
        if ($i === false) {
            throw new DomainException('Ce type n\'existe plus.');
        }
        $j = $direction === 'up' ? $i - 1 : $i + 1;
        if ($j < 0 || $j >= count($ids)) {
            return;
        }
        $before = [];
        foreach ($types as $t) {
            $before[(int) $t['id']] = (int) $t['position'];
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        $after = [];
        foreach ($ids as $k => $tid) {
            $after[$tid] = $k + 1;
            Database::query('UPDATE warning_types SET position = ?, updated_at = ? WHERE id = ?', [$k + 1, now(), $tid]);
        }
        ActivityLog::record('warning_type.reorder', 'warning_types', null, ['positions' => $before], ['positions' => $after], 'Ordre des types d\'avertissement modifié');
    }

    public static function deleteType(array $actor, int $id): string
    {
        self::assertManageTypes();
        $type = self::type($id) ?? throw new DomainException('Ce type n\'existe plus.');
        $now = now();
        Database::query('UPDATE warning_types SET deleted_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $id]);
        ActivityLog::record('warning_type.delete', 'warning_types', $id, ['deleted_at' => null], ['deleted_at' => $now], 'Type d\'avertissement supprimé : ' . $type['name']);
        return 'Type « ' . $type['name'] . ' » supprimé. Les avertissements déjà posés le gardent ; il reste restaurable.';
    }

    public static function restoreType(array $actor, int $id): string
    {
        self::assertManageTypes();
        $type = self::type($id, true);
        if ($type === null || $type['deleted_at'] === null) {
            throw new DomainException('Ce type n\'est pas dans la corbeille.');
        }
        if (Database::value('SELECT COUNT(*) FROM warning_types WHERE deleted_at IS NULL AND LOWER(name) = LOWER(?)', [$type['name']])) {
            throw new DomainException('Un autre type porte déjà le nom « ' . $type['name'] . ' » : renomme-le d\'abord.');
        }
        $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM warning_types WHERE deleted_at IS NULL');
        Database::query('UPDATE warning_types SET deleted_at = NULL, position = ?, updated_at = ? WHERE id = ?', [$position, now(), $id]);
        ActivityLog::record('warning_type.restore', 'warning_types', $id, ['deleted_at' => $type['deleted_at']], ['deleted_at' => null], 'Type d\'avertissement restauré : ' . $type['name']);
        return 'Type « ' . $type['name'] . ' » restauré.';
    }

    // =========================================================================
    // Droits sur une personne
    // =========================================================================

    /** Peut-on poser / gérer les avertissements de cette personne ? */
    public static function canWarn(array $actor, array $person): bool
    {
        return in_array($person['status'], ['active', 'departed', 'dead'], true)
            && Team::allows('team.warn', $person)
            && Team::outranks($actor, $person);
    }

    /** Peut-on poser / gérer les félicitations de cette personne ? */
    public static function canCommend(array $actor, array $person): bool
    {
        if (!in_array($person['status'], ['active', 'departed', 'dead'], true) || !Team::allows('team.commend', $person)) {
            return false;
        }
        return !Team::isMine($person) || (int) $actor['is_superadmin'] === 1;
    }

    /** Les montants (malus, primes) sont-ils visibles ? L'employé ne voit pas ses montants. */
    public static function canSeeAmounts(array $actor, array $person): bool
    {
        return self::canWarn($actor, $person)
            || self::canCommend($actor, $person)
            || Team::allows('team.view_pay_history', $person);
    }

    // =========================================================================
    // Lecture
    // =========================================================================

    private const AUTHOR = "COALESCE(NULLIF(a.discord_global_name, ''), a.discord_username)";

    /** Avertissements d'un personnage (les plus récents d'abord). */
    public static function warningsOf(int $characterId, bool $deleted = false): array
    {
        return Database::fetchAll(
            'SELECT w.*, t.name AS type_name, ' . self::AUTHOR . ' AS author_name,
                    COALESCE(NULLIF(ia.discord_global_name, \'\'), ia.discord_username) AS inactivated_by_name,
                    wk.starts_at AS week_starts_at, wk.cut_at AS week_cut_at, wk.status AS week_status
             FROM warnings w
             LEFT JOIN warning_types t ON t.id = w.warning_type_id
             LEFT JOIN accounts a ON a.id = w.created_by
             LEFT JOIN accounts ia ON ia.id = w.inactivated_by
             LEFT JOIN weeks wk ON wk.id = w.week_id
             WHERE w.character_id = ? AND w.deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . '
             ORDER BY w.created_at DESC, w.id DESC',
            [$characterId]
        );
    }

    /** Félicitations d'un personnage (les plus récentes d'abord). */
    public static function commendationsOf(int $characterId, bool $deleted = false): array
    {
        return Database::fetchAll(
            'SELECT c.*, ' . self::AUTHOR . ' AS author_name,
                    wk.starts_at AS week_starts_at, wk.cut_at AS week_cut_at, wk.status AS week_status
             FROM commendations c
             LEFT JOIN accounts a ON a.id = c.created_by
             LEFT JOIN weeks wk ON wk.id = c.week_id
             WHERE c.character_id = ? AND c.deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . '
             ORDER BY c.created_at DESC, c.id DESC',
            [$characterId]
        );
    }

    public static function activeCount(int $characterId): int
    {
        return (int) Database::value(
            "SELECT COUNT(*) FROM warnings WHERE character_id = ? AND status = 'active' AND deleted_at IS NULL",
            [$characterId]
        );
    }

    /** L'avertissement a-t-il dépassé le délai (le site propose de le passer en inactif) ? */
    public static function isStale(array $warning): bool
    {
        $days = self::inactiveAfterDays();
        return $days > 0
            && $warning['status'] === 'active'
            && $warning['deleted_at'] === null
            && strtotime((string) $warning['created_at']) <= time() - $days * 86400;
    }

    /**
     * Nombre d'avertissements actifs au moment où un gradé a choisi de
     * « passer outre » la dernière proposition de licenciement (0 = jamais).
     * Le choix est une ligne du journal : l'annuler fait revenir la proposition.
     */
    public static function skippedAt(int $characterId): int
    {
        $row = Database::fetch(
            "SELECT after_data FROM activity_log
             WHERE action = 'discipline.dismissal_skip' AND entity_type = 'characters' AND entity_id = ? AND undone_at IS NULL
             ORDER BY id DESC LIMIT 1",
            [$characterId]
        );
        if ($row === null) {
            return 0;
        }
        $data = json_decode((string) $row['after_data'], true);
        return (int) ($data['active_count'] ?? 0);
    }

    /** Proposition de licenciement : ['count' => n, 'threshold' => x] ou null. */
    public static function dismissalProposal(array $person): ?array
    {
        $threshold = self::dismissalThreshold();
        if ($threshold === 0 || $person['status'] !== 'active') {
            return null;
        }
        $count = self::activeCount((int) $person['id']);
        if ($count < $threshold || $count <= self::skippedAt((int) $person['id'])) {
            return null;
        }
        return ['count' => $count, 'threshold' => $threshold];
    }

    /**
     * Ce qui attend un gradé (page Équipe, badge du menu) :
     * [character_id => ['person' => …, 'stale' => n, 'dismissal' => ?array]].
     * Seulement les personnes sur lesquelles le compte connecté peut agir.
     */
    public static function proposals(array $actor): array
    {
        if (self::$proposalsCache !== null) {
            return self::$proposalsCache;
        }
        if (!Permissions::can('team.warn')) {
            return self::$proposalsCache = [];
        }
        $days = self::inactiveAfterDays();
        $threshold = self::dismissalThreshold();
        if ($days === 0 && $threshold === 0) {
            return self::$proposalsCache = [];
        }
        $limit = $days > 0 ? date('Y-m-d H:i:s', time() - $days * 86400) : '0000-00-00 00:00:00';
        $rows = Database::fetchAll(
            "SELECT w.character_id, COUNT(*) AS active_count, SUM(CASE WHEN w.created_at <= ? THEN 1 ELSE 0 END) AS stale_count
             FROM warnings w
             JOIN characters c ON c.id = w.character_id AND c.deleted_at IS NULL AND c.status = 'active'
             WHERE w.status = 'active' AND w.deleted_at IS NULL
             GROUP BY w.character_id",
            [$limit]
        );
        $out = [];
        foreach ($rows as $r) {
            $cid = (int) $r['character_id'];
            $stale = $days > 0 ? (int) $r['stale_count'] : 0;
            $count = (int) $r['active_count'];
            $dismissal = $threshold > 0 && $count >= $threshold && $count > self::skippedAt($cid)
                ? ['count' => $count, 'threshold' => $threshold] : null;
            if ($stale === 0 && $dismissal === null) {
                continue;
            }
            $person = Team::find($cid);
            if ($person === null || !Team::canSee($person) || !self::canWarn($actor, $person)) {
                continue;
            }
            $out[$cid] = ['person' => $person, 'stale' => $stale, 'dismissal' => $dismissal];
        }
        return self::$proposalsCache = $out;
    }

    /** Nombre de propositions à traiter (badge du menu Équipe). */
    public static function pendingCount(array $actor): int
    {
        $n = 0;
        foreach (self::proposals($actor) as $p) {
            $n += ($p['stale'] > 0 ? 1 : 0) + ($p['dismissal'] !== null ? 1 : 0);
        }
        return $n;
    }

    // =========================================================================
    // Semaine de compta où compte l'argent
    // =========================================================================

    /**
     * Semaine à laquelle rattacher un nouvel avertissement / une félicitation.
     * Avec un montant, la semaine doit être modifiable (ouverte ou coupée).
     */
    private static function weekFor(int $amount, string $what): ?array
    {
        $week = Compta::current();
        if ($amount === 0) {
            return $week !== null && Compta::isEditable($week) ? $week : null;
        }
        if ($week === null) {
            throw new DomainException('La compta n\'est pas encore démarrée : ' . $what . ' ne pourrait compter dans aucune semaine. Démarre la compta d\'abord.');
        }
        if (!Compta::isEditable($week)) {
            throw new DomainException('La semaine de compta est en vérification : reviens à la saisie dans la Compta avant de poser ' . $what . '.');
        }
        return $week;
    }

    /** Une ligne avec un montant peut-elle encore changer (sa semaine n'est pas figée) ? */
    private static function assertMoneyEditable(?int $weekId, int $amount, string $what): void
    {
        if ($amount === 0 || $weekId === null) {
            return;
        }
        $week = Compta::week($weekId);
        if ($week === null) {
            return;
        }
        if (Compta::isClosed($week)) {
            throw new DomainException('La semaine ' . Compta::shortLabel($week) . ' est clôturée : ' . $what . ' y est figé. Rouvre la semaine dans la Compta pour le modifier.');
        }
        if ($week['status'] === 'verifying') {
            throw new DomainException('La semaine ' . Compta::shortLabel($week) . ' est en vérification : reviens à la saisie dans la Compta pour modifier ' . $what . '.');
        }
    }

    private static function touchWeek(?int $weekId): void
    {
        if ($weekId !== null) {
            Database::query('UPDATE weeks SET updated_at = ? WHERE id = ?', [now(), $weekId]);
        }
        Compta::forget();
        self::$proposalsCache = null;
    }

    private static function checkReason(string $raw, string $field): string
    {
        $reason = trim($raw);
        if (mb_strlen($reason) < 3) {
            throw new FormError([$field => 'Indique le motif (3 caractères au minimum).']);
        }
        if (mb_strlen($reason) > 500) {
            throw new FormError([$field => '500 caractères au maximum.']);
        }
        return $reason;
    }

    // =========================================================================
    // Avertissements
    // =========================================================================

    /** Pose un avertissement. Renvoie [message, id de la ligne du journal]. */
    public static function addWarning(array $actor, int $characterId, array $post): array
    {
        $person = Team::visible($characterId);
        if ($person['status'] !== 'active') {
            throw new DomainException(Team::fullName($person) . ' n\'est pas un employé actif.');
        }
        if (!Team::allows('team.warn', $person)) {
            throw new DomainException('Ton grade ne te permet pas de poser un avertissement à ' . Team::fullName($person) . '.');
        }
        if (Team::isMine($person) && (int) $actor['is_superadmin'] !== 1) {
            throw new DomainException('Tu ne peux pas te poser un avertissement : un autre gradé doit s\'en charger.');
        }
        if (!Team::outranks($actor, $person)) {
            throw new DomainException(Team::fullName($person) . ' a un grade égal ou supérieur au tien : tu ne peux pas lui poser d\'avertissement.');
        }
        // Type : un type des Réglages, ou « free » (avertissement libre, sans type).
        $rawType = trim((string) ($post['warning_type_id'] ?? ''));
        $type = null;
        if ($rawType !== 'free') {
            $type = self::type((int) $rawType);
            if ($type === null) {
                throw new FormError(['warning_type_id' => 'Choisis le type d\'avertissement, ou « Autre (motif libre) ».']);
            }
        }
        $reason = self::checkReason((string) ($post['warning_reason'] ?? ''), 'warning_reason');
        // Malus : celui du type, sauf si un montant est saisi (0 accepté : pas de malus).
        $rawMalus = trim((string) ($post['warning_malus'] ?? ''));
        if ($rawMalus === '') {
            $malus = $type === null ? 0 : (int) $type['malus_amount'];
        } else {
            $parsed = parse_amount($rawMalus);
            if ($parsed === null) {
                throw new FormError(['warning_malus' => 'Un montant entier (0 pour aucun malus), ou vide pour le malus du type.']);
            }
            $malus = $parsed;
        }
        $typeName = $type === null ? self::FREE_LABEL : (string) $type['name'];
        $week = self::weekFor($malus, 'ce malus');
        $now = now();
        $weekId = $week === null ? null : (int) $week['id'];

        Database::query(
            "INSERT INTO warnings (character_id, warning_type_id, week_id, reason, malus_amount, status, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, 'active', ?, ?)",
            [$characterId, $type === null ? null : (int) $type['id'], $weekId, $reason, $malus, (int) $actor['id'], $now]
        );
        $id = Database::lastId();
        self::touchWeek($weekId);
        $name = Team::fullName($person);
        $logId = ActivityLog::record(
            'warning.create', 'warnings', $id, null,
            ['character_id' => $characterId, 'type' => $typeName, 'malus_amount' => $malus, 'week_id' => $weekId, 'status' => 'active'],
            'Avertissement « ' . $typeName . ' » pour ' . $name . ($malus > 0 ? ' (malus ' . fmt_amount($malus) . ')' : ''),
            $reason
        );

        $msg = 'Avertissement « ' . $typeName . ' » posé à ' . $name
            . ($malus > 0 && $week !== null ? ' : malus de ' . fmt_amount($malus) . ' sur la semaine ' . Compta::shortLabel($week) . '.' : '.');
        $proposal = self::dismissalProposal($person);
        if ($proposal !== null) {
            $msg .= ' ' . $name . ' a maintenant ' . $proposal['count'] . ' avertissements actifs : le site propose le licenciement (voir la fiche).';
        }
        return [$msg, $logId];
    }

    private static function warning(int $id, bool $deleted = false): array
    {
        $w = Database::fetch('SELECT * FROM warnings WHERE id = ? AND deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL'), [$id]);
        if ($w === null) {
            throw new DomainException($deleted ? 'Cet avertissement n\'est pas dans la corbeille.' : 'Cet avertissement n\'existe plus.');
        }
        return $w;
    }

    /** Personne visée par une ligne, avec contrôle des droits. */
    private static function targetFor(array $actor, int $characterId, string $kind): array
    {
        $person = Team::find($characterId);
        if ($person === null || !Team::canSee($person)) {
            throw new DomainException('Cette fiche n\'est pas visible avec ton grade.');
        }
        $ok = $kind === 'warning' ? self::canWarn($actor, $person) : self::canCommend($actor, $person);
        if (!$ok) {
            throw new DomainException($kind === 'warning'
                ? 'Ton grade ne te permet pas de gérer les avertissements de ' . Team::fullName($person) . '.'
                : 'Ton grade ne te permet pas de gérer les félicitations de ' . Team::fullName($person) . '.');
        }
        return $person;
    }

    /** Passe un avertissement en inactif ($active = false) ou le réactive. */
    public static function setWarningStatus(array $actor, int $warningId, bool $active): array
    {
        $w = self::warning($warningId);
        $person = self::targetFor($actor, (int) $w['character_id'], 'warning');
        $want = $active ? 'active' : 'inactive';
        if ($w['status'] === $want) {
            return [$active ? 'Cet avertissement est déjà actif.' : 'Cet avertissement est déjà inactif.', null];
        }
        $now = now();
        Database::query(
            'UPDATE warnings SET status = ?, inactivated_at = ?, inactivated_by = ? WHERE id = ?',
            [$want, $active ? null : $now, $active ? null : (int) $actor['id'], $warningId]
        );
        self::$proposalsCache = null;
        $logId = ActivityLog::record(
            $active ? 'warning.reactivate' : 'warning.inactivate', 'warnings', $warningId,
            ['status' => $w['status'], 'inactivated_at' => $w['inactivated_at'], 'inactivated_by' => $w['inactivated_by'] === null ? null : (int) $w['inactivated_by']],
            ['status' => $want, 'inactivated_at' => $active ? null : $now, 'inactivated_by' => $active ? null : (int) $actor['id']],
            'Avertissement du ' . fmt_date($w['created_at']) . ' de ' . Team::fullName($person) . ($active ? ' réactivé' : ' passé en inactif')
        );
        return [$active
            ? 'Avertissement réactivé.'
            : 'Avertissement passé en inactif. Son malus éventuel reste dans la semaine où il a été posé.', $logId];
    }

    /** Passe en inactif tous les avertissements de la personne qui ont dépassé le délai. */
    public static function inactivateStale(array $actor, int $characterId): array
    {
        $person = self::targetFor($actor, $characterId, 'warning');
        $stale = array_filter(self::warningsOf($characterId), [self::class, 'isStale']);
        if ($stale === []) {
            return ['Aucun avertissement à passer en inactif.', null];
        }
        $now = now();
        $logId = null;
        ActivityLog::beginBatch();
        try {
            foreach ($stale as $w) {
                Database::query(
                    "UPDATE warnings SET status = 'inactive', inactivated_at = ?, inactivated_by = ? WHERE id = ?",
                    [$now, (int) $actor['id'], (int) $w['id']]
                );
                $id = ActivityLog::record(
                    'warning.inactivate', 'warnings', (int) $w['id'],
                    ['status' => 'active', 'inactivated_at' => null, 'inactivated_by' => null],
                    ['status' => 'inactive', 'inactivated_at' => $now, 'inactivated_by' => (int) $actor['id']],
                    'Avertissement du ' . fmt_date($w['created_at']) . ' de ' . Team::fullName($person) . ' passé en inactif (délai dépassé)'
                );
                $logId ??= $id;
            }
        } finally {
            ActivityLog::endBatch();
        }
        self::$proposalsCache = null;
        $n = count($stale);
        return [$n . ' avertissement' . ($n > 1 ? 's' : '') . ' passé' . ($n > 1 ? 's' : '') . ' en inactif.', $logId];
    }

    public static function deleteWarning(array $actor, int $warningId): array
    {
        $w = self::warning($warningId);
        $person = self::targetFor($actor, (int) $w['character_id'], 'warning');
        self::assertMoneyEditable($w['week_id'] === null ? null : (int) $w['week_id'], (int) $w['malus_amount'], 'son malus');
        $now = now();
        Database::query('UPDATE warnings SET deleted_at = ? WHERE id = ?', [$now, $warningId]);
        self::touchWeek($w['week_id'] === null ? null : (int) $w['week_id']);
        $logId = ActivityLog::record('warning.delete', 'warnings', $warningId, ['deleted_at' => null], ['deleted_at' => $now],
            'Avertissement du ' . fmt_date($w['created_at']) . ' de ' . Team::fullName($person) . ' mis à la corbeille');
        return ['Avertissement mis à la corbeille' . ((int) $w['malus_amount'] > 0 ? ' : son malus est retiré de la semaine.' : '.'), $logId];
    }

    public static function restoreWarning(array $actor, int $warningId): string
    {
        $w = self::warning($warningId, true);
        $person = self::targetFor($actor, (int) $w['character_id'], 'warning');
        self::assertMoneyEditable($w['week_id'] === null ? null : (int) $w['week_id'], (int) $w['malus_amount'], 'son malus');
        Database::query('UPDATE warnings SET deleted_at = NULL WHERE id = ?', [$warningId]);
        self::touchWeek($w['week_id'] === null ? null : (int) $w['week_id']);
        ActivityLog::record('warning.restore', 'warnings', $warningId, ['deleted_at' => $w['deleted_at']], ['deleted_at' => null],
            'Avertissement du ' . fmt_date($w['created_at']) . ' de ' . Team::fullName($person) . ' restauré');
        return 'Avertissement de ' . Team::fullName($person) . ' restauré.';
    }

    /** « Passer outre » la proposition de licenciement. */
    public static function skipDismissal(array $actor, int $characterId, string $note): array
    {
        $person = self::targetFor($actor, $characterId, 'warning');
        $proposal = self::dismissalProposal($person);
        if ($proposal === null) {
            return ['Aucune proposition de licenciement en cours.', null];
        }
        $note = trim($note);
        if (mb_strlen($note) > 500) {
            throw new FormError(['skip_note' => '500 caractères au maximum.']);
        }
        $logId = ActivityLog::record(
            'discipline.dismissal_skip', 'characters', $characterId, null,
            ['active_count' => $proposal['count'], 'threshold' => $proposal['threshold']],
            'Licenciement proposé non retenu pour ' . Team::fullName($person) . ' (' . $proposal['count'] . ' avertissements actifs)',
            $note === '' ? null : $note
        );
        self::$proposalsCache = null;
        return ['Proposition écartée : elle reviendra au prochain avertissement actif.', $logId];
    }

    // =========================================================================
    // Félicitations
    // =========================================================================

    public static function addCommendation(array $actor, int $characterId, array $post): array
    {
        $person = Team::visible($characterId);
        if ($person['status'] !== 'active') {
            throw new DomainException(Team::fullName($person) . ' n\'est pas un employé actif.');
        }
        if (!Team::allows('team.commend', $person)) {
            throw new DomainException('Ton grade ne te permet pas de féliciter ' . Team::fullName($person) . '.');
        }
        if (Team::isMine($person) && (int) $actor['is_superadmin'] !== 1) {
            throw new DomainException('Tu ne peux pas te féliciter toi-même.');
        }
        $reason = self::checkReason((string) ($post['commend_reason'] ?? ''), 'commend_reason');
        $raw = trim((string) ($post['bonus_amount'] ?? ''));
        $bonus = $raw === '' ? 0 : parse_amount($raw);
        if ($bonus === null) {
            throw new FormError(['bonus_amount' => 'Un montant entier, ou vide pour une simple trace.']);
        }
        $week = self::weekFor($bonus, 'cette prime');
        $weekId = $week === null ? null : (int) $week['id'];
        $now = now();
        Database::query(
            'INSERT INTO commendations (character_id, week_id, reason, bonus_amount, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$characterId, $weekId, $reason, $bonus, (int) $actor['id'], $now]
        );
        $id = Database::lastId();
        self::touchWeek($weekId);
        $name = Team::fullName($person);
        $logId = ActivityLog::record(
            'commendation.create', 'commendations', $id, null,
            ['character_id' => $characterId, 'bonus_amount' => $bonus, 'week_id' => $weekId],
            'Félicitation pour ' . $name . ($bonus > 0 ? ' (prime ' . fmt_amount($bonus) . ')' : ''),
            $reason
        );
        return ['Félicitation enregistrée pour ' . $name
            . ($bonus > 0 && $week !== null ? ' : prime de ' . fmt_amount($bonus) . ' ajoutée à la semaine ' . Compta::shortLabel($week) . '.' : '.'), $logId];
    }

    private static function commendation(int $id, bool $deleted = false): array
    {
        $c = Database::fetch('SELECT * FROM commendations WHERE id = ? AND deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL'), [$id]);
        if ($c === null) {
            throw new DomainException($deleted ? 'Cette félicitation n\'est pas dans la corbeille.' : 'Cette félicitation n\'existe plus.');
        }
        return $c;
    }

    public static function deleteCommendation(array $actor, int $id): array
    {
        $c = self::commendation($id);
        $person = self::targetFor($actor, (int) $c['character_id'], 'commendation');
        self::assertMoneyEditable($c['week_id'] === null ? null : (int) $c['week_id'], (int) $c['bonus_amount'], 'sa prime');
        $now = now();
        Database::query('UPDATE commendations SET deleted_at = ? WHERE id = ?', [$now, $id]);
        self::touchWeek($c['week_id'] === null ? null : (int) $c['week_id']);
        $logId = ActivityLog::record('commendation.delete', 'commendations', $id, ['deleted_at' => null], ['deleted_at' => $now],
            'Félicitation du ' . fmt_date($c['created_at']) . ' de ' . Team::fullName($person) . ' mise à la corbeille');
        return ['Félicitation mise à la corbeille' . ((int) $c['bonus_amount'] > 0 ? ' : sa prime est retirée de la semaine.' : '.'), $logId];
    }

    public static function restoreCommendation(array $actor, int $id): string
    {
        $c = self::commendation($id, true);
        $person = self::targetFor($actor, (int) $c['character_id'], 'commendation');
        self::assertMoneyEditable($c['week_id'] === null ? null : (int) $c['week_id'], (int) $c['bonus_amount'], 'sa prime');
        Database::query('UPDATE commendations SET deleted_at = NULL WHERE id = ?', [$id]);
        self::touchWeek($c['week_id'] === null ? null : (int) $c['week_id']);
        ActivityLog::record('commendation.restore', 'commendations', $id, ['deleted_at' => $c['deleted_at']], ['deleted_at' => null],
            'Félicitation du ' . fmt_date($c['created_at']) . ' de ' . Team::fullName($person) . ' restaurée');
        return 'Félicitation de ' . Team::fullName($person) . ' restaurée.';
    }
}
