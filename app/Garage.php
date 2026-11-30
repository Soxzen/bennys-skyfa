<?php
/**
 * Page Garage : tableau de dispatch et pointeuse.
 *
 * Règles (cahier des charges, « Page Garage et pointeuse ») :
 *   - seuls les boutons font pointer : Prendre le service place la pastille
 *     dans la zone d'arrivée, Fin de service la remet hors service ;
 *   - entre les zones, déplacer une pastille est une affectation sans effet
 *     sur les heures ; déplacer celle d'un autre demande garage.move_others ;
 *   - la pause n'est pas comptée. Au-delà du délai réglé (10 min par défaut),
 *     le service se termine tout seul, arrêté à l'heure du début de la pause.
 *     Aucune tâche planifiée : c'est vérifié à chaque consultation ;
 *   - corrections (garage.correct_shift, motif obligatoire, journalisées) :
 *     pointage oublié, début ou fin modifiés, service lancé pour quelqu'un
 *     avec une heure passée, service terminé pour quelqu'un ;
 *   - une semaine clôturée est figée : ses pointages ne se corrigent plus.
 *
 * Les heures sont calculées à la volée à partir des pointages et des pauses.
 */

declare(strict_types=1);

final class Garage
{
    public const ZONE_TYPES = [
        'workshop'     => 'Atelier',
        'intervention' => 'Interventions',
        'high_rank'    => 'Haut gradé',
        'stand'        => 'Stand',
        'other'        => 'Autre',
    ];

    /** Délai pendant lequel on peut annuler sa prise ou sa fin de service. */
    public const UNDO_SECONDS = 300;

    /** Jours d'historique montrés dans le panneau des pointages. */
    public const HISTORY_DAYS = 14;

    // =========================================================================
    // Réglages
    // =========================================================================

    public static function pauseTimeoutMinutes(): int
    {
        return max(1, min(240, Settings::int('pause_timeout_minutes', 10)));
    }

    public static function pollSeconds(): int
    {
        return max(3, min(60, Settings::int('garage_poll_seconds', 5)));
    }

    public static function dailyQuotaMinutes(): int
    {
        return max(1, Settings::int('daily_quota_minutes', 90));
    }

    /** Les grades d'un pôle de direction arrivent-ils dans la zone « Haut gradé » ? */
    public static function directionToHighRank(): bool
    {
        return Settings::bool('garage_direction_to_high_rank', true);
    }

    public static function radio(): string
    {
        return (string) Settings::get('radio_frequency', '');
    }

    /** Modifie la fréquence radio (garage.edit_radio). */
    public static function setRadio(array $actor, string $value): string
    {
        if (!Permissions::can('garage.edit_radio')) {
            throw new DomainException('Ton grade ne te permet pas de changer la fréquence radio.');
        }
        $value = trim($value);
        if (!preg_match('/^[0-9A-Za-z.,\- ]{0,20}$/u', $value)) {
            throw new DomainException('Fréquence invalide : 20 caractères au maximum (chiffres, lettres, point, virgule).');
        }
        $old = self::radio();
        if ($old === $value) {
            return $value;
        }
        Settings::set('radio_frequency', $value, (int) $actor['id']);
        ActivityLog::record(
            'garage.radio', 'settings', null,
            ['radio_frequency' => $old], ['radio_frequency' => $value],
            $value === '' ? 'Fréquence radio effacée' : 'Fréquence radio : ' . $value
        );
        return $value;
    }

    // =========================================================================
    // Zones
    // =========================================================================

    public static function zones(bool $deleted = false): array
    {
        return Database::fetchAll(
            'SELECT * FROM zones WHERE deleted_at IS ' . ($deleted ? 'NOT NULL ORDER BY deleted_at DESC' : 'NULL ORDER BY position, id')
        );
    }

    public static function zone(int $id, bool $withDeleted = false): ?array
    {
        return Database::fetch(
            'SELECT * FROM zones WHERE id = ?' . ($withDeleted ? '' : ' AND deleted_at IS NULL'),
            [$id]
        );
    }

    /** Zone d'arrivée par défaut (cochée dans les réglages, sinon la première). */
    public static function defaultZoneId(): ?int
    {
        $id = Database::value('SELECT id FROM zones WHERE deleted_at IS NULL ORDER BY is_default DESC, position, id LIMIT 1');
        return $id === null ? null : (int) $id;
    }

    /** Zone où arrive une personne qui prend son service. */
    public static function startZoneFor(array $person): ?int
    {
        if (self::directionToHighRank() && (int) ($person['is_direction'] ?? 0) === 1) {
            $id = Database::value("SELECT id FROM zones WHERE deleted_at IS NULL AND zone_type = 'high_rank' ORDER BY position, id LIMIT 1");
            if ($id !== null) {
                return (int) $id;
            }
        }
        return self::defaultZoneId();
    }

    /** Champs d'une zone saisis dans les réglages. */
    public static function zoneInput(array $post): array
    {
        $errors = [];
        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            $errors['name'] = 'Donne un nom (64 caractères au maximum).';
        }
        $type = (string) ($post['zone_type'] ?? 'other');
        if (!isset(self::ZONE_TYPES[$type])) {
            $errors['zone_type'] = 'Type inconnu.';
        }
        $image = trim((string) ($post['image_url'] ?? ''));
        if ($image !== '' && ($msg = Signup::checkImageUrl($image)) !== null) {
            $errors['image_url'] = $msg;
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        return [
            'name'       => $name,
            'zone_type'  => $type,
            'image_url'  => $image === '' ? null : $image,
            'is_default' => !empty($post['is_default']) ? 1 : 0,
        ];
    }

    public static function createZone(array $actor, array $data): int
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM zones WHERE deleted_at IS NULL');
            $hasDefault = (bool) Database::value('SELECT COUNT(*) FROM zones WHERE deleted_at IS NULL AND is_default = 1');
            $isDefault = $data['is_default'] === 1 || !$hasDefault ? 1 : 0;
            if ($isDefault === 1) {
                Database::query('UPDATE zones SET is_default = 0, updated_at = ? WHERE is_default = 1', [now()]);
            }
            Database::query(
                'INSERT INTO zones (name, zone_type, image_url, position, is_default, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$data['name'], $data['zone_type'], $data['image_url'], $position, $isDefault, now()]
            );
            $id = Database::lastId();
            ActivityLog::record('zone.create', 'zones', $id, null, $data + ['position' => $position, 'is_default' => $isDefault], 'Zone créée : ' . $data['name']);
            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function updateZone(array $actor, int $id, array $data): int
    {
        $zone = self::zone($id);
        if ($zone === null) {
            throw new DomainException('Cette zone n\'existe plus.');
        }
        if ((int) $zone['is_default'] === 1 && $data['is_default'] === 0) {
            throw new FormError(['is_default' => 'Il faut toujours une zone d\'arrivée : coche-la sur une autre zone, celle-ci sera décochée.']);
        }
        $fields = ['name', 'zone_type', 'image_url', 'is_default'];
        $before = [];
        $after = [];
        foreach ($fields as $f) {
            $old = $zone[$f] === null ? null : ($f === 'is_default' ? (int) $zone[$f] : (string) $zone[$f]);
            if ($old !== $data[$f]) {
                $before[$f] = $old;
                $after[$f] = $data[$f];
            }
        }
        if ($after === []) {
            return 0;
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            if ($data['is_default'] === 1 && (int) $zone['is_default'] === 0) {
                Database::query('UPDATE zones SET is_default = 0, updated_at = ? WHERE is_default = 1', [now()]);
            }
            Database::query(
                'UPDATE zones SET name = ?, zone_type = ?, image_url = ?, is_default = ?, updated_at = ? WHERE id = ?',
                [$data['name'], $data['zone_type'], $data['image_url'], $data['is_default'], now(), $id]
            );
            ActivityLog::record('zone.update', 'zones', $id, $before, $after, 'Zone modifiée : ' . $data['name']);
            $pdo->commit();
            return count($after);
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Nombre de personnes en service dans une zone. */
    public static function zoneOccupancy(int $zoneId): int
    {
        return (int) Database::value('SELECT COUNT(*) FROM shifts WHERE zone_id = ? AND ended_at IS NULL AND deleted_at IS NULL', [$zoneId]);
    }

    /** Supprime une zone (corbeille). Les personnes présentes vont dans la zone d'arrivée. */
    public static function deleteZone(array $actor, int $id): string
    {
        $zone = self::zone($id);
        if ($zone === null) {
            throw new DomainException('Cette zone n\'existe plus.');
        }
        if ((int) $zone['is_default'] === 1) {
            throw new DomainException('C\'est la zone d\'arrivée : coche d\'abord « zone d\'arrivée » sur une autre zone.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $target = self::defaultZoneId();
            $moved = Database::fetchAll('SELECT id FROM shifts WHERE zone_id = ? AND ended_at IS NULL AND deleted_at IS NULL', [$id]);
            Database::query('UPDATE shifts SET zone_id = ?, updated_at = ? WHERE zone_id = ? AND ended_at IS NULL AND deleted_at IS NULL', [$target, now(), $id]);
            Database::query('UPDATE zones SET deleted_at = ?, updated_at = ? WHERE id = ?', [now(), now(), $id]);
            ActivityLog::record(
                'zone.delete', 'zones', $id,
                ['deleted_at' => null, 'shifts_in_zone' => array_map('intval', array_column($moved, 'id'))],
                ['deleted_at' => now(), 'moved_to_zone_id' => $target],
                'Zone supprimée : ' . $zone['name']
            );
            self::compactZonePositions();
            $pdo->commit();
            return $zone['name'];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function restoreZone(array $actor, int $id): string
    {
        $zone = self::zone($id, true);
        if ($zone === null || $zone['deleted_at'] === null) {
            throw new DomainException('Cette zone n\'est pas dans la corbeille.');
        }
        $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM zones WHERE deleted_at IS NULL');
        Database::query('UPDATE zones SET deleted_at = NULL, is_default = 0, position = ?, updated_at = ? WHERE id = ?', [$position, now(), $id]);
        ActivityLog::record('zone.restore', 'zones', $id, ['deleted_at' => $zone['deleted_at']], ['deleted_at' => null, 'position' => $position], 'Zone restaurée : ' . $zone['name']);
        return $zone['name'];
    }

    public static function reorderZones(array $actor, array $ids): void
    {
        $rows = self::zones();
        $current = array_map(fn ($r) => (int) $r['id'], $rows);
        $ids = array_values(array_map('intval', $ids));
        $a = $ids;
        $b = $current;
        sort($a);
        sort($b);
        if ($a !== $b) {
            throw new DomainException('La liste a changé entre-temps. Recharge la page et recommence.');
        }
        if ($ids === $current) {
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
            foreach ($ids as $i => $zid) {
                $after[$zid] = $i + 1;
                Database::query('UPDATE zones SET position = ?, updated_at = ? WHERE id = ?', [$i + 1, now(), $zid]);
            }
            ActivityLog::record('zone.reorder', 'zones', null, ['positions' => $before], ['positions' => $after], 'Ordre des zones modifié');
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function compactZonePositions(): void
    {
        foreach (self::zones() as $i => $z) {
            if ((int) $z['position'] !== $i + 1) {
                Database::query('UPDATE zones SET position = ? WHERE id = ?', [$i + 1, (int) $z['id']]);
            }
        }
    }

    // =========================================================================
    // Personnel
    // =========================================================================

    private const PERSON_SELECT = "
        SELECT c.id, c.account_id, c.first_name, c.last_name, c.status, c.grade_id,
               g.name AS grade_name, g.color AS grade_color, g.position AS grade_position,
               g.pole_id, g.subject_to_slot, COALESCE(p.is_direction, 0) AS is_direction,
               a.avatar_url
        FROM characters c
        JOIN grades g ON g.id = c.grade_id AND g.is_external = 0
        LEFT JOIN poles p ON p.id = g.pole_id
        LEFT JOIN accounts a ON a.id = c.account_id";

    /** Employés actifs, triés par grade puis par nom : [character_id => ligne]. */
    public static function staff(): array
    {
        $rows = Database::fetchAll(
            self::PERSON_SELECT . "
            WHERE c.status = 'active' AND c.deleted_at IS NULL
            ORDER BY g.position, c.first_name, c.last_name, c.id"
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['id']] = $r;
        }
        return $map;
    }

    /** Un employé actif, ou null. */
    public static function person(int $characterId): ?array
    {
        return Database::fetch(
            self::PERSON_SELECT . " WHERE c.id = ? AND c.status = 'active' AND c.deleted_at IS NULL",
            [$characterId]
        );
    }

    /**
     * Un employé, actif ou parti (licencié, démission, mort RP), ou null.
     * Sert aux corrections depuis le tableau des heures et aux absences.
     */
    public static function anyPerson(int $characterId): ?array
    {
        return Database::fetch(
            self::PERSON_SELECT . " WHERE c.id = ? AND c.status IN ('active','departed','dead') AND c.deleted_at IS NULL",
            [$characterId]
        );
    }

    /** Personnage actif du compte connecté (avec son grade), ou null. */
    public static function myPerson(array $account): ?array
    {
        return Database::fetch(
            self::PERSON_SELECT . " WHERE c.account_id = ? AND c.status = 'active' AND c.deleted_at IS NULL LIMIT 1",
            [(int) $account['id']]
        );
    }

    public static function fullName(array $person): string
    {
        return trim($person['first_name'] . ' ' . $person['last_name']);
    }

    public static function initials(string $name): string
    {
        $out = '';
        foreach (preg_split('/\s+/u', trim($name)) ?: [] as $word) {
            if ($word !== '') {
                $out .= mb_substr($word, 0, 1);
            }
        }
        return mb_strtoupper(mb_substr($out, 0, 2));
    }

    // =========================================================================
    // Permissions sur une personne
    // =========================================================================

    private static function isMine(array $actor, array $person): bool
    {
        return $person['account_id'] !== null && (int) $person['account_id'] === (int) $actor['id'];
    }

    private static function targetAccount(array $person): ?int
    {
        return $person['account_id'] === null ? null : (int) $person['account_id'];
    }

    public static function canMove(array $actor, array $person): bool
    {
        if (self::isMine($actor, $person)) {
            return Permissions::can('garage.clock');
        }
        return Permissions::allows('garage.move_others', self::targetAccount($person), $person['pole_id'] === null ? null : (int) $person['pole_id'])
            && Permissions::scope('garage.move_others') !== 'self';
    }

    /**
     * Permission qui autorise les corrections : garage.correct_shift depuis la
     * page Garage, hours.correct depuis le tableau des heures.
     */
    private static string $correctionPermission = 'garage.correct_shift';

    /** À appeler avant une correction lancée depuis le tableau des heures. */
    public static function useCorrectionPermission(string $key): void
    {
        if (!in_array($key, ['garage.correct_shift', 'hours.correct'], true)) {
            throw new InvalidArgumentException('Permission de correction inconnue : ' . $key);
        }
        self::$correctionPermission = $key;
    }

    public static function canCorrect(array $actor, array $person): bool
    {
        return Permissions::allows(self::$correctionPermission, self::targetAccount($person), $person['pole_id'] === null ? null : (int) $person['pole_id']);
    }

    /** Peut-il terminer ce service depuis le tableau (le sien, ou celui d'un autre avec motif) ? */
    public static function canEnd(array $actor, array $person): bool
    {
        return self::isMine($actor, $person) ? Permissions::can('garage.clock') : self::canCorrect($actor, $person);
    }

    // =========================================================================
    // Services ouverts, pauses, fin automatique
    // =========================================================================

    /**
     * Services en cours : [character_id => ligne], avec la pause en cours
     * (pause_started) et le total des pauses terminées (paused_seconds).
     */
    public static function openShifts(): array
    {
        $rows = Database::fetchAll(
            "SELECT s.*,
                    (SELECT sp.started_at FROM shift_pauses sp
                      WHERE sp.shift_id = s.id AND sp.ended_at IS NULL AND sp.deleted_at IS NULL
                      ORDER BY sp.started_at DESC LIMIT 1) AS pause_started,
                    (SELECT COALESCE(SUM(EXTRACT(EPOCH FROM (sp.ended_at - sp.started_at)))::bigint, 0) FROM shift_pauses sp
                      WHERE sp.shift_id = s.id AND sp.ended_at IS NOT NULL AND sp.deleted_at IS NULL) AS paused_seconds
             FROM shifts s
             WHERE s.ended_at IS NULL AND s.deleted_at IS NULL
             ORDER BY s.started_at"
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['character_id']] = $r;
        }
        return $map;
    }

    public static function openShiftOf(int $characterId, bool $lock = false): ?array
    {
        return Database::fetch(
            'SELECT * FROM shifts WHERE character_id = ? AND ended_at IS NULL AND deleted_at IS NULL ORDER BY started_at DESC LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
            [$characterId]
        );
    }

    private static function openPauseOf(int $shiftId): ?array
    {
        return Database::fetch(
            'SELECT * FROM shift_pauses WHERE shift_id = ? AND ended_at IS NULL AND deleted_at IS NULL ORDER BY started_at DESC LIMIT 1',
            [$shiftId]
        );
    }

    /**
     * Termine les services dont la pause dépasse le délai réglé, arrêtés à
     * l'heure du début de la pause. Appelé à chaque consultation (pas de cron).
     */
    public static function expirePauses(): int
    {
        $limit = date('Y-m-d H:i:s', time() - self::pauseTimeoutMinutes() * 60);
        $rows = Database::fetchAll(
            'SELECT sp.id AS pause_id, sp.started_at AS pause_started, s.id AS shift_id, s.character_id,
                    c.first_name, c.last_name
             FROM shift_pauses sp
             JOIN shifts s ON s.id = sp.shift_id AND s.ended_at IS NULL AND s.deleted_at IS NULL
             JOIN characters c ON c.id = s.character_id
             WHERE sp.ended_at IS NULL AND sp.deleted_at IS NULL AND sp.started_at <= ?',
            [$limit]
        );
        $done = 0;
        foreach ($rows as $r) {
            $pdo = Database::pdo();
            $pdo->beginTransaction();
            try {
                $n = Database::query(
                    "UPDATE shifts SET ended_at = GREATEST(started_at, ?), end_reason = 'pause_timeout', ended_by = NULL, updated_at = ?
                     WHERE id = ? AND ended_at IS NULL",
                    [$r['pause_started'], now(), (int) $r['shift_id']]
                )->rowCount();
                if ($n === 1) {
                    Database::query('UPDATE shift_pauses SET ended_at = started_at WHERE id = ?', [(int) $r['pause_id']]);
                    ActivityLog::system(
                        'shift.pause_timeout', 'shifts', (int) $r['shift_id'],
                        ['ended_at' => null],
                        ['ended_at' => $r['pause_started'], 'end_reason' => 'pause_timeout'],
                        'Fin de service automatique (pause de plus de ' . self::pauseTimeoutMinutes() . ' min) : '
                            . $r['first_name'] . ' ' . $r['last_name'] . ', arrêté à ' . substr((string) $r['pause_started'], 11, 5)
                    );
                    $done++;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
        return $done;
    }

    // =========================================================================
    // Pointeuse (boutons de « Mon service »)
    // =========================================================================

    /** Personnage de l'acteur, verrouillé, prêt à pointer. */
    private static function lockMine(array $actor): array
    {
        if (!Permissions::can('garage.clock')) {
            throw new DomainException('Ton grade ne te permet pas de pointer.');
        }
        $person = self::myPerson($actor);
        if ($person === null) {
            throw new DomainException('Tu n\'as pas de personnage embauché : pas de pointage possible.');
        }
        Database::fetch('SELECT id FROM characters WHERE id = ? FOR UPDATE', [(int) $person['id']]);
        return $person;
    }

    private static function currentPeriodId(int $characterId): ?int
    {
        $id = Database::value(
            'SELECT id FROM employment_periods WHERE character_id = ? AND left_at IS NULL AND deleted_at IS NULL ORDER BY hired_at DESC LIMIT 1',
            [$characterId]
        );
        return $id === null ? null : (int) $id;
    }

    /** Prendre le service. Renvoie [message, annulation]. */
    public static function clockIn(array $actor): array
    {
        self::expirePauses();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $person = self::lockMine($actor);
            $cid = (int) $person['id'];
            if (self::openShiftOf($cid) !== null) {
                throw new DomainException('Tu es déjà en service.');
            }
            $zoneId = self::startZoneFor($person);
            $now = now();
            Database::query(
                'INSERT INTO shifts (character_id, employment_period_id, zone_id, started_at, started_by, created_at)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$cid, self::currentPeriodId($cid), $zoneId, $now, (int) $actor['id'], $now]
            );
            $shiftId = Database::lastId();
            ActivityLog::record('shift.start', 'shifts', $shiftId, null, ['started_at' => $now, 'zone_id' => $zoneId], 'Prise de service : ' . self::fullName($person));
            $pdo->commit();
            $zone = $zoneId ? self::zone($zoneId) : null;
            return ['Service pris' . ($zone ? ' · ' . $zone['name'] : ''), ['action' => 'undo_clock_in', 'shift_id' => $shiftId]];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function pause(array $actor): array
    {
        self::expirePauses();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $person = self::lockMine($actor);
            $shift = self::openShiftOf((int) $person['id']);
            if ($shift === null) {
                throw new DomainException('Tu n\'es pas en service.');
            }
            if (self::openPauseOf((int) $shift['id']) !== null) {
                throw new DomainException('Tu es déjà en pause.');
            }
            $now = now();
            Database::query('INSERT INTO shift_pauses (shift_id, started_at, created_at) VALUES (?, ?, ?)', [(int) $shift['id'], $now, $now]);
            ActivityLog::record('shift.pause', 'shifts', (int) $shift['id'], null, ['pause_started' => $now], 'Pause : ' . self::fullName($person));
            $pdo->commit();
            return ['En pause · fin automatique du service au bout de ' . self::pauseTimeoutMinutes() . ' min', null];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function resume(array $actor): array
    {
        self::expirePauses();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $person = self::lockMine($actor);
            $shift = self::openShiftOf((int) $person['id']);
            if ($shift === null) {
                $last = Database::fetch(
                    "SELECT ended_at FROM shifts WHERE character_id = ? AND deleted_at IS NULL AND end_reason = 'pause_timeout' ORDER BY ended_at DESC LIMIT 1",
                    [(int) $person['id']]
                );
                throw new DomainException(
                    $last
                        ? 'Ta pause a dépassé ' . self::pauseTimeoutMinutes() . ' min : ton service s\'est terminé à ' . substr((string) $last['ended_at'], 11, 5) . '. Reprends ton service.'
                        : 'Tu n\'es pas en service.'
                );
            }
            $pause = self::openPauseOf((int) $shift['id']);
            if ($pause === null) {
                throw new DomainException('Tu n\'es pas en pause.');
            }
            $now = now();
            Database::query('UPDATE shift_pauses SET ended_at = ? WHERE id = ?', [$now, (int) $pause['id']]);
            ActivityLog::record('shift.resume', 'shifts', (int) $shift['id'], ['pause_started' => $pause['started_at']], ['pause_ended' => $now], 'Fin de pause : ' . self::fullName($person));
            $pdo->commit();
            return ['Pause terminée', null];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function clockOut(array $actor): array
    {
        self::expirePauses();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $person = self::lockMine($actor);
            $shift = self::openShiftOf((int) $person['id']);
            if ($shift === null) {
                throw new DomainException('Tu n\'es pas en service.');
            }
            $now = now();
            $pause = self::openPauseOf((int) $shift['id']);
            if ($pause !== null) {
                Database::query('UPDATE shift_pauses SET ended_at = ? WHERE id = ?', [$now, (int) $pause['id']]);
            }
            Database::query(
                "UPDATE shifts SET ended_at = ?, end_reason = 'manual', ended_by = ?, updated_at = ? WHERE id = ?",
                [$now, (int) $actor['id'], $now, (int) $shift['id']]
            );
            ActivityLog::record(
                'shift.end', 'shifts', (int) $shift['id'],
                ['ended_at' => null], ['ended_at' => $now, 'end_reason' => 'manual'],
                'Fin de service : ' . self::fullName($person)
            );
            $pdo->commit();
            $seconds = self::shiftSeconds((int) $shift['id']);
            return ['Fin de service · ' . fmt_minutes(intdiv($seconds, 60)) . ' pointées', ['action' => 'undo_clock_out', 'shift_id' => (int) $shift['id']]];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Annule sa prise de service (dans les 5 minutes) : le pointage part à la corbeille. */
    public static function undoClockIn(array $actor, int $shiftId): array
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $person = self::lockMine($actor);
            $shift = Database::fetch('SELECT * FROM shifts WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$shiftId]);
            if ($shift === null || (int) $shift['character_id'] !== (int) $person['id'] || $shift['ended_at'] !== null
                || time() - strtotime((string) $shift['started_at']) > self::UNDO_SECONDS) {
                throw new DomainException('Trop tard pour annuler : demande une correction à un gradé.');
            }
            $now = now();
            Database::query('UPDATE shift_pauses SET deleted_at = ? WHERE shift_id = ? AND deleted_at IS NULL', [$now, $shiftId]);
            Database::query('UPDATE shifts SET deleted_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $shiftId]);
            ActivityLog::record('shift.undo_start', 'shifts', $shiftId, ['deleted_at' => null], ['deleted_at' => $now], 'Prise de service annulée : ' . self::fullName($person));
            $pdo->commit();
            return ['Prise de service annulée', null];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Annule sa fin de service (dans les 5 minutes) : le service reprend comme s'il n'avait pas été arrêté. */
    public static function undoClockOut(array $actor, int $shiftId): array
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $person = self::lockMine($actor);
            $shift = Database::fetch('SELECT * FROM shifts WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$shiftId]);
            if ($shift === null || (int) $shift['character_id'] !== (int) $person['id'] || $shift['end_reason'] !== 'manual'
                || time() - strtotime((string) $shift['ended_at']) > self::UNDO_SECONDS) {
                throw new DomainException('Trop tard pour annuler : reprends ton service.');
            }
            if (self::openShiftOf((int) $person['id']) !== null) {
                throw new DomainException('Tu es déjà de nouveau en service.');
            }
            Database::query(
                'UPDATE shifts SET ended_at = NULL, end_reason = NULL, ended_by = NULL, updated_at = ? WHERE id = ?',
                [now(), $shiftId]
            );
            ActivityLog::record(
                'shift.undo_end', 'shifts', $shiftId,
                ['ended_at' => $shift['ended_at'], 'end_reason' => 'manual'], ['ended_at' => null],
                'Fin de service annulée : ' . self::fullName($person)
            );
            $pdo->commit();
            return ['Fin de service annulée : tu es de nouveau en service', null];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Déplace une pastille vers une autre zone (affectation, sans effet sur les heures). */
    public static function move(array $actor, int $characterId, int $zoneId): array
    {
        $person = self::person($characterId);
        if ($person === null) {
            throw new DomainException('Cette personne n\'est plus employée.');
        }
        if (!self::canMove($actor, $person)) {
            throw new DomainException('Ton grade ne te permet pas de déplacer la pastille de ' . self::fullName($person) . '.');
        }
        $zone = self::zone($zoneId);
        if ($zone === null) {
            throw new DomainException('Cette zone n\'existe plus.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $shift = self::openShiftOf($characterId, true);
            if ($shift === null) {
                throw new DomainException(self::fullName($person) . ' n\'est plus en service.');
            }
            $from = $shift['zone_id'] === null ? null : (int) $shift['zone_id'];
            if ($from === $zoneId) {
                $pdo->commit();
                return ['Déjà dans ' . $zone['name'], null];
            }
            Database::query(
                'UPDATE shifts SET zone_id = ?, zone_moved_by = ?, zone_moved_at = ?, updated_at = ? WHERE id = ?',
                [$zoneId, (int) $actor['id'], now(), now(), (int) $shift['id']]
            );
            ActivityLog::record(
                'shift.move', 'shifts', (int) $shift['id'],
                ['zone_id' => $from], ['zone_id' => $zoneId],
                self::fullName($person) . ' → ' . $zone['name']
            );
            $pdo->commit();
            $undo = $from !== null && self::zone($from) !== null
                ? ['action' => 'move', 'character_id' => $characterId, 'zone_id' => $from]
                : null;
            $who = self::isMine($actor, $person) ? '' : self::fullName($person) . ' · ';
            return [$who . 'Déplacé vers ' . $zone['name'], $undo];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // =========================================================================
    // Calcul des heures
    // =========================================================================

    private static function ts(?string $datetime): ?int
    {
        if ($datetime === null || $datetime === '') {
            return null;
        }
        $t = strtotime($datetime);
        return $t === false ? null : $t;
    }

    /**
     * Secondes travaillées (pauses déduites) entre deux instants, par personnage :
     * [character_id => secondes]. Les services en cours comptent jusqu'à maintenant.
     */
    public static function workedSeconds(array $characterIds, int $from, int $to): array
    {
        $characterIds = array_values(array_unique(array_map('intval', $characterIds)));
        $to = min($to, time());
        if ($characterIds === [] || $to <= $from) {
            return [];
        }
        $in = implode(',', array_fill(0, count($characterIds), '?'));
        $shifts = Database::fetchAll(
            "SELECT id, character_id, started_at, ended_at FROM shifts
             WHERE deleted_at IS NULL AND character_id IN ($in) AND started_at < ? AND (ended_at IS NULL OR ended_at > ?)",
            array_merge($characterIds, [date('Y-m-d H:i:s', $to), date('Y-m-d H:i:s', $from)])
        );
        return self::sumShifts($shifts, $from, $to, true);
    }

    /** Durée travaillée d'un pointage (pauses déduites), en secondes. */
    public static function shiftSeconds(int $shiftId): int
    {
        $shift = Database::fetch('SELECT id, character_id, started_at, ended_at FROM shifts WHERE id = ?', [$shiftId]);
        if ($shift === null) {
            return 0;
        }
        return array_sum(self::sumShifts([$shift], 0, PHP_INT_MAX, false));
    }

    /** Additionne des pointages découpés sur [from, to], pauses déduites. */
    private static function sumShifts(array $shifts, int $from, int $to, bool $byCharacter): array
    {
        if ($shifts === []) {
            return [];
        }
        $ids = array_map(fn ($s) => (int) $s['id'], $shifts);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pauses = [];
        foreach (Database::fetchAll("SELECT shift_id, started_at, ended_at FROM shift_pauses WHERE deleted_at IS NULL AND shift_id IN ($in)", $ids) as $p) {
            $pauses[(int) $p['shift_id']][] = $p;
        }
        $now = time();
        $out = [];
        foreach ($shifts as $s) {
            $start = max($from, (int) self::ts($s['started_at']));
            $end = min($to, self::ts($s['ended_at']) ?? $now);
            if ($end <= $start) {
                continue;
            }
            $total = $end - $start;
            foreach ($pauses[(int) $s['id']] ?? [] as $p) {
                $ps = max($start, (int) self::ts($p['started_at']));
                $pe = min($end, self::ts($p['ended_at']) ?? $now);
                if ($pe > $ps) {
                    $total -= $pe - $ps;
                }
            }
            $key = $byCharacter ? (int) $s['character_id'] : (int) $s['id'];
            $out[$key] = ($out[$key] ?? 0) + max(0, $total);
        }
        return $out;
    }

    // =========================================================================
    // Semaines (la compta crée les semaines ; en attendant : lundi 0 h)
    // =========================================================================

    /**
     * Début de la semaine en cours pour les heures : début de la semaine
     * ouverte, ou heure de coupure si elle est coupée (les heures d'après
     * comptent pour la suivante). Sans semaine en base : lundi 0 h.
     */
    public static function weekStart(): string
    {
        $week = Database::fetch('SELECT * FROM weeks ORDER BY starts_at DESC, id DESC LIMIT 1');
        if ($week === null) {
            return date('Y-m-d 00:00:00', strtotime('monday this week'));
        }
        if ($week['status'] === 'open' || $week['cut_at'] === null) {
            return (string) $week['starts_at'];
        }
        return (string) $week['cut_at'];
    }

    /** L'instant tombe-t-il dans une semaine clôturée (donc figée) ? */
    public static function isLocked(string $datetime): bool
    {
        return (bool) Database::value(
            "SELECT COUNT(*) FROM weeks WHERE status = 'closed' AND starts_at <= ? AND cut_at > ?",
            [$datetime, $datetime]
        );
    }

    private static function assertNotLocked(string ...$datetimes): void
    {
        foreach ($datetimes as $dt) {
            if (self::isLocked($dt)) {
                throw new DomainException('Ce pointage touche une semaine clôturée : rouvre d\'abord la semaine dans la Compta.');
            }
        }
    }

    // =========================================================================
    // Attendus sur le créneau en cours
    // =========================================================================

    /**
     * Employés soumis au créneau dont le créneau du jour est en cours, qui ne
     * sont pas en service et n'ont pas encore fait leur quota dans ce créneau.
     * Le créneau du jour est celui en vigueur à 00 h (voir Hours).
     */
    public static function expected(array $staff, array $open): array
    {
        $now = time();
        $today = date('Y-m-d', $now);
        $subject = [];
        foreach ($staff as $cid => $p) {
            if ((int) $p['subject_to_slot'] === 1 && !isset($open[$cid])) {
                $subject[] = (int) $cid;
            }
        }
        if ($subject === []) {
            return [];
        }
        $absent = [];
        foreach (Database::fetchAll("SELECT character_id FROM justified_absences WHERE day = ? AND deleted_at IS NULL AND status = 'approved'", [$today]) as $a) {
            $absent[(int) $a['character_id']] = true;
        }
        $slots = Hours::allSlots();
        $daySlots = Hours::slotsForDay($subject, $today);
        $quota = self::dailyQuotaMinutes() * 60;
        $out = [];
        foreach ($subject as $cid) {
            $slot = isset($daySlots[$cid]) ? ($slots[$daySlots[$cid]] ?? null) : null;
            if ($slot === null || isset($absent[$cid])) {
                continue;
            }
            [$from, $to] = Hours::slotBounds($today, $slot);
            if ($now < $from || $now >= $to) {
                continue;
            }
            $seconds = self::workedSeconds([$cid], $from, $to)[$cid] ?? 0;
            if ($seconds >= $quota) {
                continue;
            }
            $out[] = ['cid' => $cid, 'slot' => $slot['label'], 'doneMinutes' => intdiv($seconds, 60)];
        }
        return $out;
    }

    // =========================================================================
    // Vérifier une couverture (contrats « on nous paie »)
    // =========================================================================

    private const COVERAGE_LABELS = [
        'company'       => 'Véhicules de l\'entreprise seulement',
        'company_staff' => 'Entreprise et personnel couverts',
    ];

    /** Recherche d'un nom d'entreprise ou de client. */
    public static function coverage(string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) > 64) {
            $query = mb_substr($query, 0, 64);
        }
        if ($query === '') {
            $rows = Database::fetchAll(
                "SELECT * FROM contracts WHERE deleted_at IS NULL AND direction = 'incoming' AND status = 'active'
                   AND start_date <= ? AND (end_date IS NULL OR end_date >= ?)
                 ORDER BY party_name LIMIT 5",
                [date('Y-m-d'), date('Y-m-d')]
            );
        } else {
            $like = '%' . addcslashes($query, '%_\\') . '%';
            $rows = Database::fetchAll(
                "SELECT * FROM contracts WHERE deleted_at IS NULL AND direction = 'incoming' AND party_name ILIKE ?
                 ORDER BY (party_name ILIKE ?) DESC, party_name, start_date DESC LIMIT 20",
                [$like, addcslashes($query, '%_\\') . '%']
            );
        }
        $today = date('Y-m-d');
        $results = [];
        foreach ($rows as $c) {
            $status = 'covered';
            $note = '';
            if ($c['status'] === 'ended' || ($c['end_date'] !== null && $c['end_date'] < $today)) {
                $status = 'expired';
                $note = $c['end_date'] !== null ? 'expiré le ' . date('d/m', strtotime($c['end_date'])) : 'contrat terminé';
            } elseif ($c['status'] === 'suspended') {
                $status = 'not_covered';
                $note = 'contrat suspendu';
            } elseif ($c['start_date'] > $today) {
                $status = 'not_covered';
                $note = 'commence le ' . date('d/m', strtotime($c['start_date']));
            } elseif ($c['end_date'] !== null) {
                $note = 'du ' . date('d/m', strtotime($c['start_date'])) . ' au ' . date('d/m', strtotime($c['end_date']));
            } else {
                $note = 'depuis le ' . date('d/m/Y', strtotime($c['start_date']));
            }
            $individual = $c['party_type'] === 'individual';
            $results[] = [
                'name'   => $c['party_name'],
                'kind'   => $individual ? 'VIP' : 'Entreprise',
                'status' => $status,
                'detail' => ($individual ? 'Particulier' : (self::COVERAGE_LABELS[$c['coverage']] ?? '')) . ' · ' . $note,
            ];
        }
        return ['query' => $query, 'results' => $results];
    }

    /** Contrats et VIP couvrant aujourd'hui. */
    public static function coverageCounts(): array
    {
        $rows = Database::fetchAll(
            "SELECT party_type, COUNT(*) AS n FROM contracts
             WHERE deleted_at IS NULL AND direction = 'incoming' AND status = 'active'
               AND start_date <= ? AND (end_date IS NULL OR end_date >= ?)
             GROUP BY party_type",
            [date('Y-m-d'), date('Y-m-d')]
        );
        $counts = ['company' => 0, 'individual' => 0];
        foreach ($rows as $r) {
            $counts[$r['party_type']] = (int) $r['n'];
        }
        return $counts;
    }

    // =========================================================================
    // État complet de la page (JSON interrogé toutes les quelques secondes)
    // =========================================================================

    public static function state(array $actor): array
    {
        self::expirePauses();
        $now = time();
        $staff = self::staff();
        $open = self::openShifts();
        $zones = self::zones();
        $defaultZone = self::defaultZoneId();
        $zoneIds = array_map(fn ($z) => (int) $z['id'], $zones);
        $mine = self::myPerson($actor);

        $people = [];
        $off = [];
        $byZone = [];
        $paused = 0;
        foreach ($staff as $cid => $p) {
            $name = self::fullName($p);
            $item = [
                'cid'     => $cid,
                'name'    => $name,
                'ini'     => self::initials($name),
                'avatar'  => $p['avatar_url'],
                'grade'   => $p['grade_name'],
                'color'   => $p['grade_color'],
                'mine'    => $mine !== null && (int) $mine['id'] === $cid,
                'correct' => self::canCorrect($actor, $p),
            ];
            $shift = $open[$cid] ?? null;
            if ($shift === null) {
                $off[] = $item;
                continue;
            }
            $zone = $shift['zone_id'] !== null && in_array((int) $shift['zone_id'], $zoneIds, true) ? (int) $shift['zone_id'] : $defaultZone;
            $item += [
                'zone'    => $zone,
                'started' => self::ts($shift['started_at']),
                'paused'  => (int) $shift['paused_seconds'],
                'pause'   => self::ts($shift['pause_started']),
                'move'    => self::canMove($actor, $p),
                'end'     => self::canEnd($actor, $p),
            ];
            if ($item['pause'] !== null) {
                $paused++;
            }
            $people[$cid] = $item;
            $byZone[$zone][] = $cid;
        }

        $outZones = [];
        $intervention = 0;
        foreach ($zones as $z) {
            $zid = (int) $z['id'];
            $ids = $byZone[$zid] ?? [];
            if ($z['zone_type'] === 'intervention') {
                // Une personne en pause n'est pas en intervention.
                foreach ($ids as $pid) {
                    if ($people[$pid]['pause'] === null) {
                        $intervention++;
                    }
                }
            }
            $outZones[] = [
                'id'      => $zid,
                'name'    => $z['name'],
                'type'    => $z['zone_type'],
                'image'   => $z['image_url'],
                'default' => (int) $z['is_default'] === 1,
                'people'  => $ids,
            ];
        }

        $me = null;
        if ($mine !== null) {
            $cid = (int) $mine['id'];
            $weekStart = self::weekStart();
            $me = [
                'cid'         => $cid,
                'clock'       => Permissions::can('garage.clock'),
                'status'      => isset($people[$cid]) ? ($people[$cid]['pause'] !== null ? 'pause' : 'on') : 'off',
                'weekSeconds' => self::workedSeconds([$cid], (int) self::ts($weekStart), $now)[$cid] ?? 0,
                'weekStart'   => self::ts($weekStart),
            ];
        }

        $counts = self::coverageCounts();

        return [
            'now'          => $now,
            'poll'         => self::pollSeconds(),
            'pauseTimeout' => self::pauseTimeoutMinutes() * 60,
            'me'           => $me,
            // « en service » = au travail en ce moment : les personnes en pause sont comptées à part.
            'stats'        => ['on' => count($people) - $paused, 'intervention' => $intervention, 'pause' => $paused],
            'radio'        => ['value' => self::radio(), 'edit' => Permissions::can('garage.edit_radio')],
            'zones'        => $outZones,
            'people'       => (object) $people,
            'off'          => $off,
            'expected'     => self::expected($staff, $open),
            'coverage'     => Permissions::can('garage.check_coverage') ? $counts : null,
        ];
    }

    // =========================================================================
    // Corrections (garage.correct_shift, motif obligatoire)
    // =========================================================================

    /** Personne visée par une correction, avec contrôle de la permission. */
    public static function correctionTarget(array $actor, int $characterId): array
    {
        $person = self::person($characterId);
        if ($person === null && self::$correctionPermission === 'hours.correct') {
            // Depuis le tableau des heures, on corrige aussi les pointages d'un employé parti.
            $person = self::anyPerson($characterId);
        }
        if ($person === null) {
            throw new DomainException('Cette personne n\'est plus employée : ses pointages se corrigent depuis le tableau des heures.');
        }
        if (!self::canCorrect($actor, $person)) {
            throw new DomainException('Ton grade ne te permet pas de corriger les pointages de ' . self::fullName($person) . '.');
        }
        return $person;
    }

    public static function checkReason(string $reason): string
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new DomainException('Le motif est obligatoire pour une correction.');
        }
        if (mb_strlen($reason) > 500) {
            throw new DomainException('Le motif ne doit pas dépasser 500 caractères.');
        }
        return $reason;
    }

    /** Valeur d'un champ datetime-local (AAAA-MM-JJTHH:MM) → date SQL (AAAA-MM-JJ HH:MM:SS). */
    public static function parseDateTime(string $raw, string $label): string
    {
        $raw = trim($raw);
        $d = DateTime::createFromFormat('!Y-m-d\TH:i', $raw) ?: DateTime::createFromFormat('!Y-m-d\TH:i:s', $raw);
        if ($d === false) {
            throw new DomainException('L\'heure de ' . $label . ' est invalide.');
        }
        $value = $d->format('Y-m-d H:i:s');
        if (strtotime($value) > time() + 60) {
            throw new DomainException('L\'heure de ' . $label . ' ne peut pas être dans le futur.');
        }
        return $value;
    }

    /** Un autre pointage de la personne chevauche-t-il [start, end] ? (end null = jusqu'à maintenant) */
    private static function assertNoOverlap(int $characterId, string $start, ?string $end, int $excludeShiftId = 0): void
    {
        $end ??= now();
        $clash = Database::fetch(
            'SELECT started_at, ended_at FROM shifts
             WHERE character_id = ? AND deleted_at IS NULL AND id <> ?
               AND started_at < ? AND COALESCE(ended_at, ?) > ?
             LIMIT 1',
            [$characterId, $excludeShiftId, $end, now(), $start]
        );
        if ($clash !== null) {
            throw new DomainException(
                'Ce créneau chevauche un autre pointage (' . fmt_datetime($clash['started_at']) . ' → '
                . ($clash['ended_at'] ? substr((string) $clash['ended_at'], 11, 5) : 'en cours') . ').'
            );
        }
    }

    /** Pauses hors de [start, end] : coupées à la limite, ou mises à la corbeille si elles sont entièrement dehors. */
    private static function clipPauses(int $shiftId, string $start, ?string $end): void
    {
        $now = now();
        foreach (Database::fetchAll('SELECT * FROM shift_pauses WHERE shift_id = ? AND deleted_at IS NULL', [$shiftId]) as $p) {
            $ps = (string) $p['started_at'];
            $pe = $p['ended_at'] === null ? null : (string) $p['ended_at'];
            $outside = $ps < $start && ($pe !== null && $pe <= $start) || ($end !== null && $ps >= $end);
            if ($outside) {
                Database::query('UPDATE shift_pauses SET deleted_at = ? WHERE id = ?', [$now, (int) $p['id']]);
                continue;
            }
            $newStart = max($ps, $start);
            $newEnd = $end === null ? $pe : ($pe === null ? $end : min($pe, $end));
            if ($newStart !== $ps || $newEnd !== $pe) {
                Database::query('UPDATE shift_pauses SET started_at = ?, ended_at = ? WHERE id = ?', [$newStart, $newEnd, (int) $p['id']]);
            }
        }
    }

    /** Lance un service pour quelqu'un, avec une heure de début éventuellement passée. */
    public static function startFor(array $actor, int $characterId, string $startRaw, int $zoneId, string $reason): string
    {
        $person = self::correctionTarget($actor, $characterId);
        if ($person['status'] !== 'active') {
            throw new DomainException(self::fullName($person) . ' ne fait plus partie du Benny\'s : impossible de lancer son service.');
        }
        $reason = self::checkReason($reason);
        $start = self::parseDateTime($startRaw, 'début');
        self::assertNotLocked($start);
        $zone = $zoneId > 0 ? self::zone($zoneId) : null;
        $zoneId = $zone !== null ? (int) $zone['id'] : self::startZoneFor($person);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::fetch('SELECT id FROM characters WHERE id = ? FOR UPDATE', [$characterId]);
            if (self::openShiftOf($characterId) !== null) {
                throw new DomainException(self::fullName($person) . ' est déjà en service.');
            }
            self::assertNoOverlap($characterId, $start, null);
            Database::query(
                'INSERT INTO shifts (character_id, employment_period_id, zone_id, started_at, started_by, is_correction, correction_reason, created_at)
                 VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
                [$characterId, self::currentPeriodId($characterId), $zoneId, $start, (int) $actor['id'], $reason, now()]
            );
            $id = Database::lastId();
            ActivityLog::record('shift.correct_start', 'shifts', $id, null, ['started_at' => $start, 'zone_id' => $zoneId], 'Service lancé pour ' . self::fullName($person) . ' (début ' . fmt_datetime($start) . ')', $reason);
            $pdo->commit();
            return 'Service lancé pour ' . self::fullName($person) . '.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Termine le service en cours de quelqu'un, à l'heure donnée (maintenant par défaut). */
    public static function endFor(array $actor, int $characterId, ?string $endRaw, string $reason): string
    {
        $person = self::correctionTarget($actor, $characterId);
        $reason = self::checkReason($reason);
        $end = $endRaw === null || trim($endRaw) === '' ? now() : self::parseDateTime($endRaw, 'fin');
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $shift = self::openShiftOf($characterId, true);
            if ($shift === null) {
                throw new DomainException(self::fullName($person) . ' n\'est plus en service.');
            }
            if ($end <= (string) $shift['started_at']) {
                throw new DomainException('La fin doit être après le début du service (' . fmt_datetime($shift['started_at']) . ').');
            }
            self::assertNotLocked($end);
            self::clipPauses((int) $shift['id'], (string) $shift['started_at'], $end);
            Database::query(
                "UPDATE shifts SET ended_at = ?, end_reason = 'forced', ended_by = ?, is_correction = 1, correction_reason = ?, updated_at = ? WHERE id = ?",
                [$end, (int) $actor['id'], $reason, now(), (int) $shift['id']]
            );
            ActivityLog::record(
                'shift.force_end', 'shifts', (int) $shift['id'],
                ['ended_at' => null], ['ended_at' => $end, 'end_reason' => 'forced'],
                'Service de ' . self::fullName($person) . ' terminé par un gradé (' . substr($end, 11, 5) . ')', $reason
            );
            $pdo->commit();
            return 'Service de ' . self::fullName($person) . ' terminé.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Ajoute un pointage oublié (début et fin passés). */
    public static function addShift(array $actor, int $characterId, string $startRaw, string $endRaw, int $zoneId, string $reason): string
    {
        $person = self::correctionTarget($actor, $characterId);
        $reason = self::checkReason($reason);
        $start = self::parseDateTime($startRaw, 'début');
        $end = self::parseDateTime($endRaw, 'fin');
        if ($end <= $start) {
            throw new DomainException('La fin doit être après le début.');
        }
        self::assertNotLocked($start, $end);
        $zone = $zoneId > 0 ? self::zone($zoneId) : null;
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::fetch('SELECT id FROM characters WHERE id = ? FOR UPDATE', [$characterId]);
            self::assertNoOverlap($characterId, $start, $end);
            Database::query(
                "INSERT INTO shifts (character_id, employment_period_id, zone_id, started_at, ended_at, end_reason, started_by, ended_by, is_correction, correction_reason, created_at)
                 VALUES (?, ?, ?, ?, ?, 'correction', ?, ?, 1, ?, ?)",
                [$characterId, self::currentPeriodId($characterId), $zone ? (int) $zone['id'] : null, $start, $end, (int) $actor['id'], (int) $actor['id'], $reason, now()]
            );
            $id = Database::lastId();
            ActivityLog::record('shift.add', 'shifts', $id, null, ['started_at' => $start, 'ended_at' => $end], 'Pointage ajouté pour ' . self::fullName($person) . ' (' . fmt_datetime($start) . ' → ' . substr($end, 11, 5) . ')', $reason);
            $pdo->commit();
            return 'Pointage ajouté (' . fmt_minutes(intdiv(strtotime($end) - strtotime($start), 60)) . ').';
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Modifie le début et/ou la fin d'un pointage (fin vide = le service reste en cours). */
    public static function editShift(array $actor, int $shiftId, string $startRaw, string $endRaw, string $reason): string
    {
        $shift = Database::fetch('SELECT * FROM shifts WHERE id = ? AND deleted_at IS NULL', [$shiftId]);
        if ($shift === null) {
            throw new DomainException('Ce pointage n\'existe plus.');
        }
        $cid = (int) $shift['character_id'];
        $person = self::correctionTarget($actor, $cid);
        $reason = self::checkReason($reason);
        $start = self::parseDateTime($startRaw, 'début');
        $wasOpen = $shift['ended_at'] === null;
        $end = trim($endRaw) === '' ? null : self::parseDateTime($endRaw, 'fin');
        if (!$wasOpen && $end === null) {
            throw new DomainException('Indique l\'heure de fin.');
        }
        if ($end !== null && $end <= $start) {
            throw new DomainException('La fin doit être après le début.');
        }
        if ($start === (string) $shift['started_at'] && $end === ($shift['ended_at'] === null ? null : (string) $shift['ended_at'])) {
            return 'Aucun changement.';
        }
        self::assertNotLocked((string) $shift['started_at'], $start);
        if ($shift['ended_at'] !== null) {
            self::assertNotLocked((string) $shift['ended_at']);
        }
        if ($end !== null) {
            self::assertNotLocked($end);
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::fetch('SELECT id FROM shifts WHERE id = ? FOR UPDATE', [$shiftId]);
            self::assertNoOverlap($cid, $start, $end, $shiftId);
            self::clipPauses($shiftId, $start, $end);
            $endReason = $end === null ? null : ($wasOpen ? 'forced' : $shift['end_reason']);
            Database::query(
                'UPDATE shifts SET started_at = ?, ended_at = ?, end_reason = ?, ended_by = ?, is_correction = 1, correction_reason = ?, updated_at = ? WHERE id = ?',
                [$start, $end, $endReason, $end === null ? null : ($wasOpen ? (int) $actor['id'] : $shift['ended_by']), $reason, now(), $shiftId]
            );
            ActivityLog::record(
                'shift.edit', 'shifts', $shiftId,
                ['started_at' => $shift['started_at'], 'ended_at' => $shift['ended_at']],
                ['started_at' => $start, 'ended_at' => $end],
                'Pointage corrigé : ' . self::fullName($person), $reason
            );
            $pdo->commit();
            return 'Pointage corrigé.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Met un pointage à la corbeille. */
    public static function deleteShift(array $actor, int $shiftId, string $reason): string
    {
        $shift = Database::fetch('SELECT * FROM shifts WHERE id = ? AND deleted_at IS NULL', [$shiftId]);
        if ($shift === null) {
            throw new DomainException('Ce pointage n\'existe plus.');
        }
        $person = self::correctionTarget($actor, (int) $shift['character_id']);
        $reason = self::checkReason($reason);
        self::assertNotLocked((string) $shift['started_at']);
        $now = now();
        Database::query('UPDATE shifts SET deleted_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $shiftId]);
        ActivityLog::record('shift.delete', 'shifts', $shiftId, ['deleted_at' => null], ['deleted_at' => $now], 'Pointage supprimé : ' . self::fullName($person) . ' (' . fmt_datetime($shift['started_at']) . ')', $reason);
        return 'Pointage mis à la corbeille : il reste restaurable en bas du panneau.';
    }

    public static function restoreShift(array $actor, int $shiftId): string
    {
        $shift = Database::fetch('SELECT * FROM shifts WHERE id = ? AND deleted_at IS NOT NULL', [$shiftId]);
        if ($shift === null) {
            throw new DomainException('Ce pointage n\'est pas dans la corbeille.');
        }
        $person = self::correctionTarget($actor, (int) $shift['character_id']);
        self::assertNotLocked((string) $shift['started_at']);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::fetch('SELECT id FROM characters WHERE id = ? FOR UPDATE', [(int) $shift['character_id']]);
            if ($shift['ended_at'] === null && self::openShiftOf((int) $shift['character_id']) !== null) {
                throw new DomainException(self::fullName($person) . ' est déjà en service : termine d\'abord ce service.');
            }
            self::assertNoOverlap((int) $shift['character_id'], (string) $shift['started_at'], $shift['ended_at'] === null ? null : (string) $shift['ended_at'], $shiftId);
            Database::query('UPDATE shifts SET deleted_at = NULL, updated_at = ? WHERE id = ?', [now(), $shiftId]);
            ActivityLog::record('shift.restore', 'shifts', $shiftId, ['deleted_at' => $shift['deleted_at']], ['deleted_at' => null], 'Pointage restauré : ' . self::fullName($person));
            $pdo->commit();
            return 'Pointage restauré.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Pointages récents d'une personne (panneau des corrections), avec leurs pauses et durées. */
    public static function history(int $characterId, bool $deleted = false): array
    {
        $since = date('Y-m-d 00:00:00', strtotime('-' . self::HISTORY_DAYS . ' days'));
        $shifts = Database::fetchAll(
            'SELECT s.*, z.name AS zone_name,
                    COALESCE(a1.discord_global_name, a1.discord_username) AS started_by_name,
                    COALESCE(a2.discord_global_name, a2.discord_username) AS ended_by_name
             FROM shifts s
             LEFT JOIN zones z ON z.id = s.zone_id
             LEFT JOIN accounts a1 ON a1.id = s.started_by
             LEFT JOIN accounts a2 ON a2.id = s.ended_by
             WHERE s.character_id = ? AND s.deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . ' AND (s.started_at >= ? OR s.ended_at IS NULL)
             ORDER BY s.started_at DESC',
            [$characterId, $since]
        );
        if ($shifts === []) {
            return [];
        }
        $ids = array_map(fn ($s) => (int) $s['id'], $shifts);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $pauses = [];
        foreach (Database::fetchAll("SELECT * FROM shift_pauses WHERE deleted_at IS NULL AND shift_id IN ($in) ORDER BY started_at", $ids) as $p) {
            $pauses[(int) $p['shift_id']][] = $p;
        }
        $seconds = self::sumShifts($shifts, 0, PHP_INT_MAX, false);
        foreach ($shifts as &$s) {
            $s['pauses'] = $pauses[(int) $s['id']] ?? [];
            $s['seconds'] = $seconds[(int) $s['id']] ?? 0;
            $s['locked'] = self::isLocked((string) $s['started_at']);
        }
        unset($s);
        return $shifts;
    }
}
