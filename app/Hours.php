<?php
/**
 * Créneaux horaires et tableau des heures de la semaine.
 *
 * Règles (cahier des charges, « Créneaux horaires et tableau des heures ») :
 *   - chaque employé soumis au créneau doit faire 1 h 30 par jour (réglable)
 *     à l'intérieur du créneau qui lui est attribué ce jour-là ;
 *   - exactement un créneau par jour, qui peut varier selon le jour ;
 *   - changement de créneau : demande de l'employé, en attente jusqu'à
 *     validation (team.validate_slot_change). L'ancien reste en vigueur ;
 *   - on ne compte que le temps pointé dans le créneau, pauses déduites.
 *     Le temps hors créneau compte pour la prime, pas pour le quota ;
 *   - absence justifiée (team.justify_absence) : le jour n'est pas raté ;
 *   - grades non soumis au créneau : aucun quota.
 *
 * Quel créneau vaut pour un jour ? Celui qui était en vigueur au début du
 * jour (00 h). Un changement validé en cours de journée compte donc à partir
 * du lendemain : on ne change pas les règles d'une journée déjà commencée.
 *
 * Rien n'est stocké tant que la semaine n'est pas clôturée : tout est
 * recalculé à partir des pointages (la compta figera week_day_stats).
 *
 * Période affichée : les jours d'une semaine de la Compta (de son début à
 * sa coupure « Arrêt du pointage »). Un jour appartient à la semaine qui
 * contient son midi. Une semaine clôturée s'affiche avec ses cases figées
 * (week_day_stats) et le quota de l'époque : changer les réglages ne la
 * modifie pas. Avant le démarrage de la Compta : semaines du lundi au dimanche.
 */

declare(strict_types=1);

final class Hours
{
    public const DAYS = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];
    public const DAYS_SHORT = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];

    public const STATUS_LABELS = [
        'met'         => 'Quota atteint',
        'missed'      => 'Quota raté',
        'justified'   => 'Absence justifiée',
        'departed'    => 'Parti',
        'pending'     => 'En cours',
        'future'      => 'À venir',
        'not_subject' => 'Non soumis au créneau',
        'no_slot'     => 'Sans créneau',
        'none'        => 'Pas encore embauché',
        'hired_today' => 'Embauché pendant le créneau',
    ];

    public const DEPARTURE_LABELS = ['fired' => 'Licencié', 'resigned' => 'Démission', 'dead' => 'Mort RP'];

    /** Rafraîchissement automatique du tableau de la semaine en cours. */
    public const REFRESH_SECONDS = 30;

    // =========================================================================
    // Réglages
    // =========================================================================

    public static function quotaMinutes(): int
    {
        return Garage::dailyQuotaMinutes();
    }

    public static function malusEnabled(): bool
    {
        return Settings::bool('quota_malus_enabled', false);
    }

    public static function malusAmount(): int
    {
        return max(0, Settings::int('quota_malus_amount', 0));
    }

    /** Enregistre le quota journalier et le malus (settings.slots). */
    public static function saveQuotaSettings(array $actor, array $post): string
    {
        $errors = [];
        $quota = parse_hours((string) ($post['daily_quota'] ?? ''));
        if ($quota === null || $quota < 1 || $quota > 1440) {
            $errors['daily_quota'] = 'Indique une durée entre 1 min et 24 h (ex. 1h30, 1,5).';
        }
        $malusOn = !empty($post['quota_malus_enabled']);
        $amountRaw = trim((string) ($post['quota_malus_amount'] ?? ''));
        $amount = $amountRaw === '' ? 0 : parse_amount($amountRaw);
        if ($amount === null) {
            $errors['quota_malus_amount'] = 'Montant entier, sans décimales.';
        } elseif ($malusOn && $amount <= 0) {
            $errors['quota_malus_amount'] = 'Indique le montant retiré par jour raté.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $new = [
            'daily_quota_minutes' => (string) $quota,
            'quota_malus_enabled' => $malusOn ? '1' : '0',
            'quota_malus_amount'  => (string) $amount,
        ];
        $before = [];
        $after = [];
        foreach ($new as $key => $value) {
            $old = Settings::get($key);
            if ($old !== $value) {
                $before[$key] = $old;
                $after[$key] = $value;
                Settings::set($key, $value, (int) $actor['id']);
            }
        }
        if ($after === []) {
            return 'Aucun changement.';
        }
        ActivityLog::record('settings.quota', 'settings', null, $before, $after, 'Quota journalier : ' . fmt_minutes($quota) . ($malusOn ? ', malus ' . fmt_amount($amount) . ' par jour raté' : ', sans malus'));
        return 'Quota et malus enregistrés.';
    }

    // =========================================================================
    // Créneaux : lecture
    // =========================================================================

    /** Créneaux actifs (ordre des réglages), ou supprimés. */
    public static function slots(bool $deleted = false): array
    {
        return $deleted
            ? Database::fetchAll('SELECT * FROM slots WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC')
            : Database::fetchAll('SELECT * FROM slots WHERE deleted_at IS NULL ORDER BY position, start_minute, id');
    }

    /** Tous les créneaux, même supprimés : [id => ligne] (actifs d'abord, dans l'ordre). */
    public static function allSlots(): array
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            foreach (Database::fetchAll('SELECT * FROM slots ORDER BY deleted_at IS NOT NULL, position, start_minute, id') as $r) {
                $cache[(int) $r['id']] = $r;
            }
        }
        return $cache;
    }

    public static function slot(int $id, bool $withDeleted = false): ?array
    {
        return Database::fetch('SELECT * FROM slots WHERE id = ?' . ($withDeleted ? '' : ' AND deleted_at IS NULL'), [$id]);
    }

    /** Minute du jour → « 06h », « 06h30 », 1440 → « 00h ». */
    public static function fmtMinute(int $minute): string
    {
        $minute %= 1440;
        $h = intdiv($minute, 60);
        $m = $minute % 60;
        return $m === 0 ? sprintf('%02dh', $h) : sprintf('%02dh%02d', $h, $m);
    }

    /** « 06h – 12h » à partir des minutes. */
    public static function rangeLabel(int $start, int $end): string
    {
        return self::fmtMinute($start) . ' – ' . self::fmtMinute($end);
    }

    /** Minutes → valeur d'un champ type="time" (1440 → « 00:00 »). */
    public static function timeInput(int $minute): string
    {
        $minute %= 1440;
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }

    /** Nombre d'employés (en attente ou actifs) qui ont ce créneau au moins un jour. */
    public static function slotUsage(int $slotId): int
    {
        return (int) Database::value(
            "SELECT COUNT(DISTINCT csa.character_id)
             FROM character_slot_assignments csa
             JOIN characters c ON c.id = csa.character_id AND c.status IN ('pending','active') AND c.deleted_at IS NULL
             WHERE csa.slot_id = ? AND csa.valid_to IS NULL",
            [$slotId]
        );
    }

    /** Utilisation de tous les créneaux : [slot_id => nombre d'employés]. */
    public static function slotUsageAll(): array
    {
        $out = [];
        foreach (Database::fetchAll(
            "SELECT csa.slot_id, COUNT(DISTINCT csa.character_id) AS n
             FROM character_slot_assignments csa
             JOIN characters c ON c.id = csa.character_id AND c.status IN ('pending','active') AND c.deleted_at IS NULL
             WHERE csa.valid_to IS NULL
             GROUP BY csa.slot_id"
        ) as $r) {
            $out[(int) $r['slot_id']] = (int) $r['n'];
        }
        return $out;
    }

    // =========================================================================
    // Créneaux : écriture (settings.slots)
    // =========================================================================

    /** Heure saisie (« 06:00 », « 6h », « 6h30 », « 24 ») → minutes, ou null. */
    private static function parseTime(string $raw): ?int
    {
        $s = strtolower(preg_replace('/\s+/u', '', $raw) ?? '');
        if (!preg_match('/^(\d{1,2})(?:[h:](\d{2})?)?$/', $s, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = (int) ($m[2] ?? 0);
        if ($min > 59 || $h > 24 || ($h === 24 && $min > 0)) {
            return null;
        }
        return $h * 60 + $min;
    }

    /** Champs du formulaire de créneau → données validées (FormError sinon). */
    public static function slotInput(array $post, int $excludeId = 0): array
    {
        $errors = [];
        $start = self::parseTime((string) ($post['start'] ?? ''));
        $end = self::parseTime((string) ($post['end'] ?? ''));
        if ($start === null || $start >= 1440) {
            $errors['start'] = 'Heure de début invalide (ex. 06:00).';
        }
        if ($end === null) {
            $errors['end'] = 'Heure de fin invalide (ex. 12:00, ou 00:00 pour minuit).';
        } elseif ($end === 0) {
            $end = 1440; // 00:00 en fin = minuit
        }
        if ($start !== null && $end !== null && !isset($errors['start']) && !isset($errors['end']) && $end <= $start) {
            $errors['end'] = 'La fin doit être après le début. Un créneau ne passe pas minuit : coupe-le en deux (ex. 22h – 00h et 00h – 02h).';
        }
        $label = trim((string) ($post['label'] ?? ''));
        if ($label === '' && $errors === []) {
            $label = self::rangeLabel($start, $end);
        }
        if (mb_strlen($label) > 32) {
            $errors['label'] = '32 caractères au maximum.';
        }
        if ($errors === [] && Database::value(
            'SELECT COUNT(*) FROM slots WHERE deleted_at IS NULL AND id <> ? AND start_minute = ? AND end_minute = ?',
            [$excludeId, $start, $end]
        )) {
            $errors['start'] = 'Un créneau a déjà exactement ces horaires.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        return ['label' => $label, 'start_minute' => $start, 'end_minute' => $end];
    }

    public static function createSlot(array $actor, array $data): int
    {
        $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM slots WHERE deleted_at IS NULL');
        Database::query(
            'INSERT INTO slots (label, start_minute, end_minute, position, created_at) VALUES (?, ?, ?, ?, ?)',
            [$data['label'], $data['start_minute'], $data['end_minute'], $position, now()]
        );
        $id = Database::lastId();
        ActivityLog::record('slot.create', 'slots', $id, null, $data, 'Créneau créé : ' . $data['label']);
        return $id;
    }

    public static function updateSlot(array $actor, int $id, array $data): int
    {
        $slot = self::slot($id);
        if ($slot === null) {
            throw new DomainException('Ce créneau n\'existe plus.');
        }
        $before = [];
        $after = [];
        foreach ($data as $key => $value) {
            if ((string) $slot[$key] !== (string) $value) {
                $before[$key] = $slot[$key];
                $after[$key] = $value;
            }
        }
        if ($after === []) {
            return 0;
        }
        Database::query(
            'UPDATE slots SET label = ?, start_minute = ?, end_minute = ?, updated_at = ? WHERE id = ?',
            [$data['label'], $data['start_minute'], $data['end_minute'], now(), $id]
        );
        ActivityLog::record('slot.update', 'slots', $id, $before, $after, 'Créneau modifié : ' . $data['label']);
        return count($after);
    }

    public static function reorderSlots(array $actor, array $ids): void
    {
        $ids = array_values(array_map('intval', $ids));
        $current = array_map(fn ($s) => (int) $s['id'], self::slots());
        $sorted = $ids;
        sort($sorted);
        $check = $current;
        sort($check);
        if ($sorted !== $check) {
            throw new DomainException('La liste des créneaux a changé entre-temps : recharge la page.');
        }
        if ($ids === $current) {
            return;
        }
        foreach ($ids as $i => $id) {
            Database::query('UPDATE slots SET position = ?, updated_at = ? WHERE id = ?', [$i + 1, now(), $id]);
        }
        ActivityLog::record('slot.reorder', 'slots', null, ['order' => $current], ['order' => $ids], 'Ordre des créneaux modifié');
    }

    /**
     * Met un créneau à la corbeille. Les employés qui l'ont (et les demandes
     * en attente qui le visent) basculent sur le créneau de remplacement.
     */
    public static function deleteSlot(array $actor, int $id, int $replacementId): string
    {
        $slot = self::slot($id);
        if ($slot === null) {
            throw new DomainException('Ce créneau n\'existe plus.');
        }
        if (count(self::slots()) <= 1) {
            throw new DomainException('Il faut garder au moins un créneau.');
        }
        $usage = self::slotUsage($id);
        $pendingItems = (int) Database::value(
            "SELECT COUNT(*) FROM slot_change_request_items i JOIN slot_change_requests r ON r.id = i.request_id
             WHERE r.status = 'pending' AND i.slot_id = ?",
            [$id]
        );
        $replacement = null;
        if ($usage > 0 || $pendingItems > 0) {
            $replacement = $replacementId > 0 && $replacementId !== $id ? self::slot($replacementId) : null;
            if ($replacement === null) {
                throw new DomainException('Choisis vers quel créneau basculer les employés qui ont « ' . $slot['label'] . ' ».');
            }
        }

        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        ActivityLog::beginBatch();
        try {
            $moved = [];
            if ($replacement !== null) {
                $rows = Database::fetchAll(
                    "SELECT csa.id, csa.character_id, csa.weekday FROM character_slot_assignments csa
                     JOIN characters c ON c.id = csa.character_id AND c.status IN ('pending','active') AND c.deleted_at IS NULL
                     WHERE csa.slot_id = ? AND csa.valid_to IS NULL FOR UPDATE",
                    [$id]
                );
                foreach ($rows as $r) {
                    Database::query('UPDATE character_slot_assignments SET valid_to = ? WHERE id = ?', [$now, (int) $r['id']]);
                    self::insertAssignment((int) $r['character_id'], (int) $r['weekday'], (int) $replacement['id'], $now, (int) $actor['id']);
                    $moved[(int) $r['character_id']][] = (int) $r['weekday'];
                }
                Database::query(
                    "UPDATE slot_change_request_items i SET slot_id = ?
                     FROM slot_change_requests r
                     WHERE r.id = i.request_id AND r.status = 'pending' AND i.slot_id = ?",
                    [(int) $replacement['id'], $id]
                );
            }
            Database::query('UPDATE slots SET deleted_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $id]);
            ActivityLog::record(
                'slot.delete', 'slots', $id,
                ['deleted_at' => null],
                ['deleted_at' => $now, 'replacement_id' => $replacement ? (int) $replacement['id'] : null, 'moved' => $moved],
                'Créneau supprimé : ' . $slot['label'] . ($replacement ? ' (' . count($moved) . ' employé' . (count($moved) > 1 ? 's' : '') . ' basculé' . (count($moved) > 1 ? 's' : '') . ' sur ' . $replacement['label'] . ')' : '')
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        } finally {
            ActivityLog::endBatch();
        }
        return $slot['label'];
    }

    public static function restoreSlot(array $actor, int $id): string
    {
        $slot = self::slot($id, true);
        if ($slot === null || $slot['deleted_at'] === null) {
            throw new DomainException('Ce créneau n\'est pas dans la corbeille.');
        }
        $position = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM slots WHERE deleted_at IS NULL');
        Database::query('UPDATE slots SET deleted_at = NULL, position = ?, updated_at = ? WHERE id = ?', [$position, now(), $id]);
        ActivityLog::record('slot.restore', 'slots', $id, ['deleted_at' => $slot['deleted_at']], ['deleted_at' => null], 'Créneau restauré : ' . $slot['label']);
        return $slot['label'] . ' (les employés basculés ailleurs à la suppression ne reviennent pas tout seuls)';
    }

    // =========================================================================
    // Attribution des créneaux
    // =========================================================================

    private static function insertAssignment(int $characterId, int $day, int $slotId, string $now, ?int $by): void
    {
        Database::query(
            'INSERT INTO character_slot_assignments (character_id, weekday, slot_id, valid_from, created_by) VALUES (?, ?, ?, ?, ?)',
            [$characterId, $day, $slotId, $now, $by]
        );
    }

    /** Bornes d'un créneau un jour donné : [début, fin] en timestamps (fin 1440 = minuit suivant). */
    public static function slotBounds(string $day, array $slot): array
    {
        return [self::at($day, (int) $slot['start_minute']), self::at($day, (int) $slot['end_minute'])];
    }

    /** Timestamp d'une minute d'un jour (AAAA-MM-JJ), fiable aux changements d'heure. */
    public static function at(string $day, int $minute): int
    {
        if ($minute >= 1440) {
            return (int) strtotime($day . ' 00:00:00 +1 day');
        }
        return (int) strtotime(sprintf('%s %02d:%02d:00', $day, intdiv($minute, 60), $minute % 60));
    }

    /** Lignes d'attribution qui touchent [from, to[ : [character_id => lignes]. */
    private static function assignmentRows(array $characterIds, string $from, string $to): array
    {
        $characterIds = array_values(array_unique(array_map('intval', $characterIds)));
        if ($characterIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($characterIds), '?'));
        $out = [];
        foreach (Database::fetchAll(
            "SELECT character_id, weekday, slot_id, valid_from, valid_to FROM character_slot_assignments
             WHERE character_id IN ($in) AND valid_from < ? AND (valid_to IS NULL OR valid_to > ?)
             ORDER BY valid_from, id",
            array_merge($characterIds, [$to, $from])
        ) as $r) {
            $out[(int) $r['character_id']][] = $r;
        }
        return $out;
    }

    /**
     * Créneau d'un jour : celui en vigueur à 00 h ; à défaut (premier créneau
     * posé dans la journée), celui en vigueur à la fin du jour.
     */
    private static function pickSlot(array $rows, int $weekday, string $dayStart, string $dayEnd): ?int
    {
        $late = null;
        foreach ($rows as $r) {
            if ((int) $r['weekday'] !== $weekday) {
                continue;
            }
            $from = (string) $r['valid_from'];
            $to = $r['valid_to'] === null ? null : (string) $r['valid_to'];
            if ($from <= $dayStart && ($to === null || $to > $dayStart)) {
                return (int) $r['slot_id'];
            }
            if ($from < $dayEnd && ($to === null || $to >= $dayEnd)) {
                $late = (int) $r['slot_id'];
            }
        }
        return $late;
    }

    /** Créneau de chacun pour un jour : [character_id => slot_id]. */
    public static function slotsForDay(array $characterIds, string $day): array
    {
        $dayStart = $day . ' 00:00:00';
        $dayEnd = date('Y-m-d 00:00:00', strtotime($day . ' +1 day'));
        $weekday = (int) date('N', strtotime($day));
        $out = [];
        foreach (self::assignmentRows($characterIds, $dayStart, $dayEnd) as $cid => $rows) {
            $slot = self::pickSlot($rows, $weekday, $dayStart, $dayEnd);
            if ($slot !== null) {
                $out[$cid] = $slot;
            }
        }
        return $out;
    }

    /** Créneaux saisis dans un formulaire (slot[1..7]) → [jour => slot_id] validé. */
    public static function daysInput(array $post): array
    {
        $valid = array_map(fn ($s) => (int) $s['id'], self::slots());
        $days = [];
        $missing = [];
        foreach (self::DAYS as $day => $label) {
            $id = (int) ($post['slot'][$day] ?? 0);
            if (!in_array($id, $valid, true)) {
                $missing[] = mb_strtolower($label);
                continue;
            }
            $days[$day] = $id;
        }
        if ($missing !== []) {
            throw new FormError(['slot' => 'Choisis un créneau pour : ' . implode(', ', $missing) . '.']);
        }
        return $days;
    }

    /** Remplace les créneaux qui changent. Renvoie [avant, après] des jours modifiés. */
    private static function applySlots(int $characterId, array $days, ?int $by): array
    {
        $now = now();
        $current = Signup::currentSlots($characterId);
        $before = [];
        $after = [];
        foreach ($days as $day => $slotId) {
            if (($current[$day] ?? null) === (int) $slotId) {
                continue;
            }
            Database::query(
                'UPDATE character_slot_assignments SET valid_to = ? WHERE character_id = ? AND weekday = ? AND valid_to IS NULL',
                [$now, $characterId, (int) $day]
            );
            self::insertAssignment($characterId, (int) $day, (int) $slotId, $now, $by);
            $before[$day] = $current[$day] ?? null;
            $after[$day] = (int) $slotId;
        }
        return [$before, $after];
    }

    /** Résumé lisible d'une semaine de créneaux (« 06h – 12h tous les jours », ou jour par jour). */
    public static function summary(array $days): string
    {
        $labels = self::allSlots();
        $ids = array_values(array_unique(array_values($days)));
        if (count($days) === 7 && count($ids) === 1) {
            return ($labels[$ids[0]]['label'] ?? '?') . ' tous les jours';
        }
        $parts = [];
        foreach (self::DAYS_SHORT as $day => $short) {
            if (isset($days[$day])) {
                $parts[] = $short . ' ' . ($labels[$days[$day]]['label'] ?? '?');
            }
        }
        return implode(', ', $parts);
    }

    // =========================================================================
    // Demandes de changement de créneau
    // =========================================================================

    /** Demande en attente d'un personnage, avec ses jours : [..., 'days' => [jour => slot_id]]. */
    public static function pendingRequestOf(int $characterId): ?array
    {
        $req = Database::fetch(
            "SELECT * FROM slot_change_requests WHERE character_id = ? AND status = 'pending' ORDER BY requested_at DESC, id DESC LIMIT 1",
            [$characterId]
        );
        if ($req === null) {
            return null;
        }
        $req['days'] = self::requestDays((int) $req['id']);
        return $req;
    }

    private static function requestDays(int $requestId): array
    {
        $days = [];
        foreach (Database::fetchAll('SELECT weekday, slot_id FROM slot_change_request_items WHERE request_id = ?', [$requestId]) as $r) {
            $days[(int) $r['weekday']] = (int) $r['slot_id'];
        }
        ksort($days);
        return $days;
    }

    /** Personnage actif du compte (pour une demande sur soi-même). */
    private static function ownActiveCharacter(array $actor): array
    {
        $mine = Signup::currentCharacter((int) $actor['id']);
        if ($mine === null || $mine['status'] !== 'active') {
            throw new DomainException('Tu n\'as pas de personnage embauché.');
        }
        return $mine;
    }

    /** L'employé demande un changement (remplace sa demande en attente éventuelle). */
    public static function requestChange(array $actor, array $post): string
    {
        $mine = self::ownActiveCharacter($actor);
        $cid = (int) $mine['id'];
        $days = self::daysInput($post);
        $note = trim((string) ($post['note'] ?? ''));
        if (mb_strlen($note) > 500) {
            throw new FormError(['note' => '500 caractères au maximum.']);
        }
        $current = Signup::currentSlots($cid);
        if ($current == $days) {
            throw new FormError(['slot' => 'Ce sont déjà tes créneaux actuels : change au moins un jour.']);
        }
        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        try {
            Database::fetch('SELECT id FROM characters WHERE id = ? FOR UPDATE', [$cid]);
            $old = self::pendingRequestOf($cid);
            if ($old !== null) {
                Database::query("UPDATE slot_change_requests SET status = 'cancelled', reviewed_at = ? WHERE id = ?", [$now, (int) $old['id']]);
            }
            Database::query(
                "INSERT INTO slot_change_requests (character_id, status, note, requested_at) VALUES (?, 'pending', ?, ?)",
                [$cid, $note === '' ? null : $note, $now]
            );
            $rid = Database::lastId();
            foreach ($days as $day => $slotId) {
                Database::query('INSERT INTO slot_change_request_items (request_id, weekday, slot_id) VALUES (?, ?, ?)', [$rid, $day, $slotId]);
            }
            ActivityLog::record(
                'slot_request.create', 'slot_change_requests', $rid,
                ['slots' => $current, 'replaced_request' => $old ? (int) $old['id'] : null],
                ['slots' => $days, 'note' => $note],
                'Demande de changement de créneau : ' . $mine['first_name'] . ' ' . $mine['last_name'] . ' → ' . self::summary($days)
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $old !== null
            ? 'Demande envoyée : elle remplace ta demande précédente. Ton créneau actuel reste en vigueur en attendant.'
            : 'Demande envoyée. Ton créneau actuel reste en vigueur jusqu\'à la validation.';
    }

    /** L'employé retire sa demande en attente. */
    public static function cancelRequest(array $actor, int $requestId): string
    {
        $mine = self::ownActiveCharacter($actor);
        $req = Database::fetch("SELECT * FROM slot_change_requests WHERE id = ? AND character_id = ? AND status = 'pending'", [$requestId, (int) $mine['id']]);
        if ($req === null) {
            throw new DomainException('Cette demande n\'est plus en attente.');
        }
        Database::query("UPDATE slot_change_requests SET status = 'cancelled', reviewed_at = ? WHERE id = ?", [now(), $requestId]);
        ActivityLog::record('slot_request.cancel', 'slot_change_requests', $requestId, ['status' => 'pending'], ['status' => 'cancelled'], 'Demande de créneau retirée : ' . $mine['first_name'] . ' ' . $mine['last_name']);
        return 'Demande retirée.';
    }

    /** Le compte connecté peut-il valider / attribuer les créneaux de cette personne ? */
    public static function canManageSlots(array $person): bool
    {
        return Permissions::allows(
            'team.validate_slot_change',
            $person['account_id'] === null ? null : (int) $person['account_id'],
            $person['pole_id'] === null ? null : (int) $person['pole_id']
        );
    }

    /** Demandes en attente que le compte connecté peut traiter, avec la personne et les jours. */
    public static function pendingRequests(): array
    {
        if (!Permissions::can('team.validate_slot_change')) {
            return [];
        }
        $rows = Database::fetchAll(
            "SELECT r.*, c.account_id, c.first_name, c.last_name, c.grade_id,
                    g.name AS grade_name, g.color AS grade_color, g.pole_id, g.subject_to_slot, a.avatar_url
             FROM slot_change_requests r
             JOIN characters c ON c.id = r.character_id AND c.status = 'active' AND c.deleted_at IS NULL
             LEFT JOIN grades g ON g.id = c.grade_id
             LEFT JOIN accounts a ON a.id = c.account_id
             WHERE r.status = 'pending'
             ORDER BY r.requested_at"
        );
        $out = [];
        foreach ($rows as $r) {
            if (!self::canManageSlots($r)) {
                continue;
            }
            $r['days'] = self::requestDays((int) $r['id']);
            $r['current'] = Signup::currentSlots((int) $r['character_id']);
            $out[] = $r;
        }
        return $out;
    }

    public static function pendingCount(): int
    {
        static $count = null;
        return $count ??= count(self::pendingRequests());
    }

    /** Valide ou refuse une demande (team.validate_slot_change). */
    public static function reviewRequest(array $actor, int $requestId, bool $approve, string $note): string
    {
        $note = trim($note);
        if (mb_strlen($note) > 500) {
            throw new DomainException('Le commentaire ne doit pas dépasser 500 caractères.');
        }
        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        try {
            $req = Database::fetch("SELECT * FROM slot_change_requests WHERE id = ? AND status = 'pending' FOR UPDATE", [$requestId]);
            if ($req === null) {
                throw new DomainException('Cette demande a déjà été traitée ou retirée.');
            }
            $cid = (int) $req['character_id'];
            $person = Garage::person($cid);
            if ($person === null) {
                throw new DomainException('Cette personne n\'est plus employée.');
            }
            if (!self::canManageSlots($person)) {
                throw new DomainException('Ton grade ne te permet pas de valider les créneaux de ' . Garage::fullName($person) . '.');
            }
            $days = self::requestDays($requestId);
            $name = Garage::fullName($person);
            if ($approve) {
                $active = array_map(fn ($s) => (int) $s['id'], self::slots());
                foreach ($days as $slotId) {
                    if (!in_array($slotId, $active, true)) {
                        throw new DomainException('Un des créneaux demandés a été supprimé : refuse la demande ou modifie les créneaux à la main.');
                    }
                }
                [$before, $after] = self::applySlots($cid, $days, (int) $actor['id']);
                Database::query(
                    "UPDATE slot_change_requests SET status = 'approved', reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE id = ?",
                    [(int) $actor['id'], $now, $note === '' ? null : $note, $requestId]
                );
                ActivityLog::record(
                    'slot_request.approve', 'slot_change_requests', $requestId,
                    ['status' => 'pending', 'slots' => $before], ['status' => 'approved', 'slots' => $after],
                    'Créneau validé pour ' . $name . ' : ' . self::summary($days), $note === '' ? null : $note
                );
                $msg = 'Créneau de ' . $name . ' validé. Il compte à partir de demain : la journée en cours garde l\'ancien créneau.';
            } else {
                Database::query(
                    "UPDATE slot_change_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE id = ?",
                    [(int) $actor['id'], $now, $note === '' ? null : $note, $requestId]
                );
                ActivityLog::record(
                    'slot_request.reject', 'slot_change_requests', $requestId,
                    ['status' => 'pending'], ['status' => 'rejected'],
                    'Demande de créneau refusée : ' . $name, $note === '' ? null : $note
                );
                $msg = 'Demande de ' . $name . ' refusée.';
            }
            $pdo->commit();
            return $msg;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Un gradé modifie directement les créneaux de quelqu'un (motif obligatoire). */
    public static function assignSlots(array $actor, int $characterId, array $post): string
    {
        $person = Garage::person($characterId);
        if ($person === null) {
            throw new DomainException('Cette personne n\'est plus employée.');
        }
        if (!self::canManageSlots($person)) {
            throw new DomainException('Ton grade ne te permet pas de modifier les créneaux de ' . Garage::fullName($person) . '.');
        }
        $days = self::daysInput($post);
        $reason = trim((string) ($post['reason'] ?? ''));
        if (mb_strlen($reason) < 3) {
            throw new FormError(['reason' => 'Le motif est obligatoire.']);
        }
        if (mb_strlen($reason) > 500) {
            throw new FormError(['reason' => '500 caractères au maximum.']);
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::fetch('SELECT id FROM characters WHERE id = ? FOR UPDATE', [$characterId]);
            [$before, $after] = self::applySlots($characterId, $days, (int) $actor['id']);
            if ($after === []) {
                $pdo->rollBack();
                return 'Aucun changement.';
            }
            ActivityLog::record(
                'slot.assign', 'characters', $characterId, ['slots' => $before], ['slots' => $after],
                'Créneaux modifiés pour ' . Garage::fullName($person) . ' : ' . self::summary($days), $reason
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $pending = self::pendingRequestOf($characterId);
        return 'Créneaux de ' . Garage::fullName($person) . ' modifiés (à partir de demain pour la journée en cours).'
            . ($pending !== null ? ' Sa demande en attente reste à traiter.' : '');
    }

    // =========================================================================
    // Absences justifiées (team.justify_absence)
    // =========================================================================

    public static function canJustify(array $person): bool
    {
        return Permissions::allows(
            'team.justify_absence',
            $person['account_id'] === null ? null : (int) $person['account_id'],
            $person['pole_id'] === null ? null : (int) $person['pole_id']
        );
    }

    /**
     * Absences d'un personnage un jour donné (non supprimées) : posées par un
     * gradé ou validées (approved), demandes en attente (pending) ou refusées (rejected).
     */
    public static function absencesOf(int $characterId, string $day): array
    {
        return Database::fetchAll(
            'SELECT ja.*, COALESCE(a.discord_global_name, a.discord_username) AS author,
                    COALESCE(r.discord_global_name, r.discord_username) AS reviewer
             FROM justified_absences ja
             LEFT JOIN accounts a ON a.id = ja.created_by
             LEFT JOIN accounts r ON r.id = ja.reviewed_by
             WHERE ja.character_id = ? AND ja.day = ? AND ja.deleted_at IS NULL ORDER BY ja.created_at',
            [$characterId, $day]
        );
    }

    /** Une absence (posée ou demandée, pas refusée) existe-t-elle déjà ce jour-là ? */
    private static function hasLiveAbsence(int $characterId, string $day): bool
    {
        return (int) Database::value(
            "SELECT COUNT(*) FROM justified_absences WHERE character_id = ? AND day = ? AND deleted_at IS NULL AND status IN ('pending','approved')",
            [$characterId, $day]
        ) > 0;
    }

    private static function absenceReason(string $raw): string
    {
        $reason = trim($raw);
        if (mb_strlen($reason) < 3) {
            throw new DomainException('Le motif de l\'absence est obligatoire (3 caractères au minimum).');
        }
        if (mb_strlen($reason) > 500) {
            throw new DomainException('Le motif ne doit pas dépasser 500 caractères.');
        }
        return $reason;
    }

    /** Plus longue absence d'un seul tenant (jours) et horizon des absences à venir. */
    public const ABSENCE_MAX_DAYS = 31;
    public const ABSENCE_HORIZON_DAYS = 62;

    /**
     * Jours d'une période « du … au … » (le « au » vide = un seul jour), contrôlés.
     * $future : le premier jour doit être demain au plus tôt (demande d'un employé).
     */
    private static function absenceDays(string $from, string $to, bool $future): array
    {
        $from = self::checkDay($from);
        $to = trim($to) === '' ? $from : self::checkDay($to);
        if ($to < $from) {
            throw new DomainException('La date de fin est avant la date de début.');
        }
        if ($future && $from <= date('Y-m-d')) {
            throw new DomainException('Une demande d\'absence se fait à l\'avance, à partir de demain. Pour un jour passé ou aujourd\'hui, préviens un gradé : il peut la poser lui-même.');
        }
        if ($to > date('Y-m-d', strtotime('+' . self::ABSENCE_HORIZON_DAYS . ' days'))) {
            throw new DomainException('Une absence se ' . ($future ? 'demande' : 'pose') . ' au plus deux mois à l\'avance.');
        }
        $days = [];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' 12:00:00 +1 day'))) {
            $days[] = $d;
            if (count($days) > self::ABSENCE_MAX_DAYS) {
                throw new DomainException('Une absence dure au plus ' . self::ABSENCE_MAX_DAYS . ' jours d\'affilée : fais plusieurs demandes si besoin.');
            }
        }
        return $days;
    }

    /** « le lundi 23/11/2026 » ou « du lundi 23/11/2026 au dimanche 06/12/2026 (14 jours) ». */
    public static function dayRangeLabel(string $first, string $last): string
    {
        $label = fn (string $d) => mb_strtolower(self::DAYS[(int) date('N', strtotime($d . ' 12:00:00'))]) . ' ' . fmt_date($d);
        if ($first === $last) {
            return 'le ' . $label($first);
        }
        $n = (int) round((strtotime($last . ' 12:00:00') - strtotime($first . ' 12:00:00')) / 86400) + 1;
        return 'du ' . $label($first) . ' au ' . $label($last) . ' (' . $n . ' jours)';
    }

    /**
     * Regroupe des lignes d'absence par demande (request_group, et statut si
     * $byStatus) : une entrée par demande, avec 'ids', 'first', 'last', 'count'.
     */
    private static function groupAbsences(array $rows, bool $byStatus): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $key = $r['character_id'] . '|' . ($r['request_group'] ?? ('id' . $r['id'])) . ($byStatus ? '|' . $r['status'] : '');
            if (!isset($groups[$key])) {
                $groups[$key] = $r + ['ids' => [], 'first' => $r['day'], 'last' => $r['day'], 'count' => 0];
            }
            $g = &$groups[$key];
            $g['ids'][] = (int) $r['id'];
            $g['count']++;
            $g['first'] = min($g['first'], (string) $r['day']);
            $g['last'] = max($g['last'], (string) $r['day']);
            unset($g);
        }
        $out = array_values($groups);
        usort($out, fn ($a, $b) => [$a['first'], $a['created_at']] <=> [$b['first'], $b['created_at']]);
        return $out;
    }

    /** Période de la demande dont fait partie $abs : « du … au … (N jours) », ou null si un seul jour. */
    public static function absenceGroupLabel(array $abs): ?string
    {
        if (($abs['request_group'] ?? null) === null) {
            return null;
        }
        $r = Database::fetch(
            'SELECT MIN(day) AS first, MAX(day) AS last, COUNT(*) AS n FROM justified_absences
             WHERE character_id = ? AND request_group = ? AND status = ? AND deleted_at IS NULL',
            [(int) $abs['character_id'], $abs['request_group'], $abs['status']]
        );
        return $r === null || (int) $r['n'] < 2 ? null : self::dayRangeLabel((string) $r['first'], (string) $r['last']);
    }

    /** Lignes encore en attente de la même demande que $abs (lui compris). */
    private static function pendingGroupRows(array $abs): array
    {
        if ($abs['request_group'] === null) {
            return [$abs];
        }
        return Database::fetchAll(
            "SELECT * FROM justified_absences WHERE character_id = ? AND request_group = ? AND status = 'pending' AND deleted_at IS NULL ORDER BY day",
            [(int) $abs['character_id'], $abs['request_group']]
        );
    }

    /**
     * L'employé demande une absence pour un jour ou une période à venir (de
     * demain à deux mois à l'avance, 31 jours d'affilée au plus). Elle compte
     * seulement une fois validée par un gradé qui a la permission team.justify_absence.
     * Les jours déjà couverts par une absence sont sautés.
     */
    public static function requestAbsence(array $actor, string $from, string $reason, string $to = ''): string
    {
        $mine = self::ownActiveCharacter($actor);
        $cid = (int) $mine['id'];
        $days = self::absenceDays($from, $to, true);
        $reason = self::absenceReason($reason);
        $free = array_values(array_filter($days, fn ($d) => !self::hasLiveAbsence($cid, $d)));
        if ($free === []) {
            throw new DomainException('Une absence est déjà demandée ou posée pour ' . (count($days) === 1 ? 'ce jour-là' : 'tous ces jours') . '.');
        }
        $group = bin2hex(random_bytes(8));
        $now = now();
        ActivityLog::beginBatch();
        try {
            foreach ($free as $day) {
                Database::query(
                    "INSERT INTO justified_absences (character_id, day, reason, status, request_group, created_by, created_at) VALUES (?, ?, ?, 'pending', ?, ?, ?)",
                    [$cid, $day, $reason, $group, (int) $actor['id'], $now]
                );
                $id = Database::lastId();
                ActivityLog::record('absence.request', 'justified_absences', $id, null, ['day' => $day, 'reason' => $reason, 'status' => 'pending'],
                    'Demande d\'absence : ' . Garage::fullName($mine) . ' le ' . fmt_date($day), $reason);
            }
        } finally {
            ActivityLog::endBatch();
        }
        $skipped = count($days) - count($free);
        return 'Demande d\'absence envoyée ' . self::dayRangeLabel($free[0], $free[count($free) - 1]) . '.'
            . ($skipped > 0 ? ' ' . $skipped . ' jour' . ($skipped > 1 ? 's' : '') . ' déjà couvert' . ($skipped > 1 ? 's' : '') . ' par une absence : sauté' . ($skipped > 1 ? 's' : '') . '.' : '')
            . ' Elle comptera une fois validée par un gradé.';
    }

    /** L'employé retire sa demande encore en attente (tous ses jours). */
    public static function cancelAbsenceRequest(array $actor, int $absenceId): string
    {
        $mine = self::ownActiveCharacter($actor);
        $abs = Database::fetch(
            "SELECT * FROM justified_absences WHERE id = ? AND character_id = ? AND status = 'pending' AND deleted_at IS NULL",
            [$absenceId, (int) $mine['id']]
        );
        if ($abs === null) {
            throw new DomainException('Cette demande n\'est plus en attente.');
        }
        $rows = self::pendingGroupRows($abs);
        $now = now();
        ActivityLog::beginBatch();
        try {
            foreach ($rows as $r) {
                Database::query('UPDATE justified_absences SET deleted_at = ? WHERE id = ?', [$now, (int) $r['id']]);
                ActivityLog::record('absence.delete', 'justified_absences', (int) $r['id'], ['deleted_at' => null], ['deleted_at' => $now],
                    'Demande d\'absence retirée : ' . Garage::fullName($mine) . ' le ' . fmt_date($r['day']));
            }
        } finally {
            ActivityLog::endBatch();
        }
        return 'Demande d\'absence retirée : ' . self::dayRangeLabel((string) $rows[0]['day'], (string) $rows[count($rows) - 1]['day']) . '.';
    }

    /** Un gradé (team.justify_absence) valide ou refuse une demande d'absence, tous ses jours d'un coup. */
    public static function reviewAbsence(array $actor, int $absenceId, bool $approve, string $note): string
    {
        $abs = Database::fetch("SELECT * FROM justified_absences WHERE id = ? AND status = 'pending' AND deleted_at IS NULL", [$absenceId]);
        if ($abs === null) {
            throw new DomainException('Cette demande n\'est plus en attente.');
        }
        $person = Garage::anyPerson((int) $abs['character_id']);
        if ($person === null || !self::canJustify($person)) {
            throw new DomainException('Ton grade ne te permet pas de traiter cette demande.');
        }
        if ($person['account_id'] !== null && (int) $person['account_id'] === (int) $actor['id'] && (int) $actor['is_superadmin'] !== 1) {
            throw new DomainException('Tu ne peux pas valider ta propre demande : un autre gradé doit s\'en charger.');
        }
        $rows = self::pendingGroupRows($abs);
        foreach ($rows as $r) {
            if (Garage::isLocked($r['day'] . ' 12:00:00')) {
                throw new DomainException('Le ' . fmt_date($r['day']) . ' est dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.');
            }
        }
        $note = trim($note);
        if (mb_strlen($note) > 500) {
            throw new DomainException('Le commentaire ne doit pas dépasser 500 caractères.');
        }
        $now = now();
        $status = $approve ? 'approved' : 'rejected';
        ActivityLog::beginBatch();
        try {
            foreach ($rows as $r) {
                Database::query(
                    'UPDATE justified_absences SET status = ?, reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE id = ?',
                    [$status, (int) $actor['id'], $now, $note === '' ? null : $note, (int) $r['id']]
                );
                ActivityLog::record(
                    $approve ? 'absence.approve' : 'absence.reject', 'justified_absences', (int) $r['id'],
                    ['status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null],
                    ['status' => $status, 'reviewed_by' => (int) $actor['id'], 'reviewed_at' => $now, 'review_note' => $note === '' ? null : $note],
                    'Demande d\'absence ' . ($approve ? 'validée' : 'refusée') . ' : ' . Garage::fullName($person) . ' le ' . fmt_date($r['day']),
                    $note === '' ? null : $note
                );
            }
        } finally {
            ActivityLog::endBatch();
        }
        $range = self::dayRangeLabel((string) $rows[0]['day'], (string) $rows[count($rows) - 1]['day']);
        return $approve
            ? 'Absence validée ' . $range . ' : ' . (count($rows) > 1 ? 'ces jours ne compteront pas' : 'ce jour ne comptera pas') . ' comme ratés pour ' . Garage::fullName($person) . '.'
            : 'Demande refusée : ' . $range . '.';
    }

    /** Demandes d'absence en attente que le compte connecté peut traiter (une entrée par demande). */
    public static function pendingAbsences(): array
    {
        if (!Permissions::can('team.justify_absence')) {
            return [];
        }
        $rows = Database::fetchAll(
            "SELECT ja.*, c.account_id, c.first_name, c.last_name, c.grade_id,
                    g.name AS grade_name, g.color AS grade_color, g.pole_id, a.avatar_url
             FROM justified_absences ja
             JOIN characters c ON c.id = ja.character_id AND c.status = 'active' AND c.deleted_at IS NULL
             LEFT JOIN grades g ON g.id = c.grade_id
             LEFT JOIN accounts a ON a.id = c.account_id
             WHERE ja.status = 'pending' AND ja.deleted_at IS NULL
             ORDER BY ja.day, ja.created_at"
        );
        return self::groupAbsences(array_values(array_filter($rows, fn ($r) => self::canJustify($r))), false);
    }

    public static function pendingAbsenceCount(): int
    {
        static $count = null;
        return $count ??= count(self::pendingAbsences());
    }

    /** Demandes d'absence d'un personnage (à venir et récentes), pour « Mes absences » : une entrée par demande. */
    public static function absenceRequestsOf(int $characterId): array
    {
        $rows = Database::fetchAll(
            "SELECT ja.*, COALESCE(r.discord_global_name, r.discord_username) AS reviewer
             FROM justified_absences ja LEFT JOIN accounts r ON r.id = ja.reviewed_by
             WHERE ja.character_id = ? AND ja.deleted_at IS NULL AND ja.day >= ?
             ORDER BY ja.day",
            [$characterId, date('Y-m-d', strtotime('-14 days'))]
        );
        return self::groupAbsences($rows, true);
    }

    /** Un gradé pose une absence justifiée sur un jour ou une période (« au » vide = un seul jour). */
    public static function addAbsence(array $actor, int $characterId, string $from, string $reason, string $to = ''): string
    {
        $person = Garage::anyPerson($characterId);
        if ($person === null) {
            throw new DomainException('Cette personne est introuvable.');
        }
        if (!self::canJustify($person)) {
            throw new DomainException('Ton grade ne te permet pas de poser une absence pour ' . Garage::fullName($person) . '.');
        }
        $days = self::absenceDays($from, $to, false);
        foreach ($days as $day) {
            if (Garage::isLocked($day . ' 12:00:00')) {
                throw new DomainException('Le ' . fmt_date($day) . ' est dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.');
            }
        }
        $reason = self::absenceReason($reason);
        $free = array_values(array_filter($days, fn ($d) => !self::hasLiveAbsence($characterId, $d)));
        if ($free === []) {
            throw new DomainException(count($days) === 1
                ? 'Une absence est déjà posée ou demandée ce jour-là : valide ou refuse la demande.'
                : 'Une absence est déjà posée ou demandée sur tous ces jours.');
        }
        $group = count($free) > 1 ? bin2hex(random_bytes(8)) : null;
        $now = now();
        ActivityLog::beginBatch();
        try {
            foreach ($free as $day) {
                Database::query(
                    'INSERT INTO justified_absences (character_id, day, reason, request_group, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                    [$characterId, $day, $reason, $group, (int) $actor['id'], $now]
                );
                $id = Database::lastId();
                ActivityLog::record('absence.create', 'justified_absences', $id, null, ['day' => $day, 'reason' => $reason], 'Absence justifiée : ' . Garage::fullName($person) . ' le ' . fmt_date($day), $reason);
            }
        } finally {
            ActivityLog::endBatch();
        }
        $skipped = count($days) - count($free);
        return 'Absence justifiée posée ' . self::dayRangeLabel($free[0], $free[count($free) - 1]) . ' : ' . (count($free) > 1 ? 'ces jours ne comptent' : 'ce jour ne compte') . ' pas comme ratés.'
            . ($skipped > 0 ? ' ' . $skipped . ' jour' . ($skipped > 1 ? 's' : '') . ' déjà couvert' . ($skipped > 1 ? 's' : '') . ' : sauté' . ($skipped > 1 ? 's' : '') . '.' : '');
    }

    public static function removeAbsence(array $actor, int $absenceId): string
    {
        $abs = Database::fetch('SELECT * FROM justified_absences WHERE id = ? AND deleted_at IS NULL', [$absenceId]);
        if ($abs === null) {
            throw new DomainException('Cette absence n\'existe plus.');
        }
        $person = Garage::anyPerson((int) $abs['character_id']);
        if ($person === null || !self::canJustify($person)) {
            throw new DomainException('Ton grade ne te permet pas de retirer cette absence.');
        }
        if (Garage::isLocked($abs['day'] . ' 12:00:00')) {
            throw new DomainException('Ce jour est dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.');
        }
        $now = now();
        Database::query('UPDATE justified_absences SET deleted_at = ? WHERE id = ?', [$now, $absenceId]);
        ActivityLog::record('absence.delete', 'justified_absences', $absenceId, ['deleted_at' => null, 'reason' => $abs['reason']], ['deleted_at' => $now], 'Absence justifiée retirée : ' . Garage::fullName($person) . ' le ' . fmt_date($abs['day']));
        return 'Absence retirée.';
    }

    /** Date AAAA-MM-JJ valide (ou exception). */
    public static function checkDay(string $raw): string
    {
        $d = DateTime::createFromFormat('!Y-m-d', trim($raw));
        if ($d === false || $d->format('Y-m-d') !== trim($raw)) {
            throw new DomainException('Date invalide.');
        }
        return $d->format('Y-m-d');
    }

    // =========================================================================
    // Tableau des heures
    // =========================================================================

    /** Lundi (AAAA-MM-JJ) de la semaine qui contient la date donnée (aujourd'hui par défaut). */
    public static function mondayOf(?string $raw = null): string
    {
        $t = $raw !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? strtotime($raw . ' 12:00:00') : time();
        if ($t === false) {
            $t = time();
        }
        return date('Y-m-d', strtotime('monday this week', $t));
    }

    /** Les 7 jours d'une semaine : [1 => 'AAAA-MM-JJ', …, 7 => …]. */
    public static function weekDays(string $monday): array
    {
        $days = [];
        foreach (array_keys(self::DAYS) as $i) {
            $days[$i] = date('Y-m-d', strtotime($monday . ' 12:00:00 +' . ($i - 1) . ' days'));
        }
        return $days;
    }

    /** Semaines de la Compta, de la plus ancienne à la plus récente (cache de la requête). */
    private static ?array $weeksCache = null;

    private static function comptaWeeks(): array
    {
        if (self::$weeksCache === null) {
            self::$weeksCache = Database::fetchAll(
                'SELECT id, starts_at, cut_at, status, settings_snapshot FROM weeks ORDER BY starts_at, id'
            );
        }
        return self::$weeksCache;
    }

    /** Oublie le cache des semaines (après une coupure, une clôture…). */
    public static function forgetWeeks(): void
    {
        self::$weeksCache = null;
    }

    private static function addDays(string $day, int $n): string
    {
        return date('Y-m-d', strtotime($day . ' 12:00:00 ' . ($n >= 0 ? '+' : '') . $n . ' days'));
    }

    /** Premier jour dont le midi tombe à partir de ce moment (AAAA-MM-JJ HH:MM:SS). */
    public static function firstDayOf(string $datetime): string
    {
        $day = substr($datetime, 0, 10);
        return ($day . ' 12:00:00') < $datetime ? self::addDays($day, 1) : $day;
    }

    /** Jours consécutifs de $first à $last inclus : [1 => AAAA-MM-JJ, …]. */
    private static function dayRange(string $first, string $last): array
    {
        $days = [];
        $i = 1;
        for ($d = $first; $d <= $last; $d = self::addDays($d, 1)) {
            $days[$i++] = $d;
        }
        return $days;
    }

    /**
     * Période du tableau des heures qui contient un jour (aujourd'hui par défaut) :
     * les jours d'une semaine de la Compta, de son début à sa coupure.
     * Renvoie key (premier jour, sert dans les liens), days, week (ligne de la
     * semaine de compta ou null), quota (minutes), frozen (cases figées), prev, next.
     */
    public static function period(?string $raw = null): array
    {
        $today = date('Y-m-d');
        $ref = $raw !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) && strtotime($raw) !== false ? $raw : $today;
        $weeks = self::comptaWeeks();

        // Bornes (premier et dernier jour) de chaque semaine de compta.
        $spans = [];
        foreach ($weeks as $i => $w) {
            $first = self::firstDayOf((string) $w['starts_at']);
            $end = $w['cut_at'] ?? ($weeks[$i + 1]['starts_at'] ?? null);
            if ($end !== null) {
                $last = self::addDays(self::firstDayOf((string) $end), -1);
            } else {
                // Semaine ouverte, pas encore coupée : 7 jours, ou jusqu'à aujourd'hui si elle dure plus.
                $last = max(self::addDays($first, 6), $today);
            }
            if ($last < $first) {
                $last = $first;
            }
            $spans[] = [$first, $last, $w];
        }
        // Dernière semaine coupée mais pas encore clôturée : les jours après la coupure
        // forment la semaine suivante, qui ne sera créée qu'à la clôture.
        $lastWeek = $weeks === [] ? null : $weeks[count($weeks) - 1];
        if ($lastWeek !== null && $lastWeek['cut_at'] !== null && $lastWeek['status'] !== 'closed') {
            $first = self::firstDayOf((string) $lastWeek['cut_at']);
            $spans[] = [$first, max(self::addDays($first, 6), $today), null];
        }

        $found = null;
        $provisional = false;
        foreach ($spans as $sp) {
            if ($sp[0] <= $ref && $ref <= $sp[1]) {
                $found = $sp;
            }
        }
        if ($found === null && $spans !== [] && $ref > $spans[count($spans) - 1][1]) {
            $found = $spans[count($spans) - 1]; // après la dernière semaine : on reste sur elle
        }

        if ($found !== null) {
            [$first, $last, $week] = $found;
            $provisional = $week === null;
        } else {
            // Avant la Compta (ou Compta pas démarrée) : semaine du lundi au dimanche.
            $week = null;
            $first = self::mondayOf($ref);
            $last = self::addDays($first, 6);
            if ($spans !== [] && $last >= $spans[0][0]) {
                $last = self::addDays($spans[0][0], -1);
            }
        }

        $quota = self::quotaMinutes();
        $frozen = [];
        if ($week !== null && $week['status'] === 'closed') {
            $snap = json_decode((string) ($week['settings_snapshot'] ?? ''), true);
            if (is_array($snap) && isset($snap['daily_quota'])) {
                $quota = (int) $snap['daily_quota'];
            }
            foreach (Database::fetchAll('SELECT * FROM week_day_stats WHERE week_id = ?', [(int) $week['id']]) as $st) {
                $frozen[(int) $st['character_id']][(string) $st['day']] = $st;
            }
        } elseif ($week !== null && !empty($week['settings_snapshot'])) {
            // Semaine rouverte qui garde les réglages de l'époque.
            $snap = json_decode((string) $week['settings_snapshot'], true);
            if (is_array($snap) && isset($snap['daily_quota'])) {
                $quota = (int) $snap['daily_quota'];
            }
        }

        $days = self::dayRange($first, $last);
        $prevKey = self::addDays($first, -1);
        return [
            'key'    => $first,
            'days'   => $days,
            'first'  => $first,
            'last'   => $last,
            'week'   => $week,
            'quota'  => $quota,
            'frozen' => $frozen,
            'prev'   => $prevKey,
            'next'   => $last < $today ? self::addDays($last, 1) : null,
            'live'   => $first <= $today && $today <= $last,
            'provisional' => $provisional,
        ];
    }

    private const PEOPLE_SELECT = "
        SELECT c.id, c.account_id, c.first_name, c.last_name, c.status, c.grade_id,
               g.name AS grade_name, g.color AS grade_color, g.position AS grade_position,
               g.pole_id, g.subject_to_slot, a.avatar_url
        FROM characters c
        JOIN grades g ON g.id = c.grade_id AND g.is_external = 0
        LEFT JOIN accounts a ON a.id = c.account_id";

    /** Employés concernés par la semaine (actifs, ou partis pendant / après), visibles par le compte connecté. */
    private static function weekPeople(string $from, string $to): array
    {
        $rows = Database::fetchAll(
            self::PEOPLE_SELECT . "
            WHERE c.deleted_at IS NULL
              AND c.status IN ('active','departed','dead')
              AND (
                    EXISTS (SELECT 1 FROM employment_periods ep
                            WHERE ep.character_id = c.id AND ep.deleted_at IS NULL
                              AND ep.hired_at < ? AND (ep.left_at IS NULL OR ep.left_at > ?))
                 OR (c.status = 'active' AND NOT EXISTS (SELECT 1 FROM employment_periods ep2 WHERE ep2.character_id = c.id AND ep2.deleted_at IS NULL))
              )
            ORDER BY g.position, c.first_name, c.last_name, c.id",
            [$to, $from]
        );
        return array_values(array_filter($rows, fn ($p) => self::canView($p)));
    }

    public static function canView(array $person): bool
    {
        return Permissions::allows(
            'hours.view',
            $person['account_id'] === null ? null : (int) $person['account_id'],
            $person['pole_id'] === null ? null : (int) $person['pole_id']
        );
    }

    public static function canCorrect(array $person): bool
    {
        return Permissions::allows(
            'hours.correct',
            $person['account_id'] === null ? null : (int) $person['account_id'],
            $person['pole_id'] === null ? null : (int) $person['pole_id']
        );
    }

    /**
     * Intervalles réellement travaillés (pauses déduites) par personnage sur
     * [from, to[ : [character_id => [[début, fin], …]]. Services en cours : jusqu'à maintenant.
     * Renvoie aussi les personnages en service en ce moment.
     */
    private static function workedIntervals(array $characterIds, int $from, int $to): array
    {
        $characterIds = array_values(array_unique(array_map('intval', $characterIds)));
        $now = time();
        $intervals = [];
        $live = [];
        if ($characterIds === []) {
            return [$intervals, $live];
        }
        $in = implode(',', array_fill(0, count($characterIds), '?'));
        $shifts = Database::fetchAll(
            "SELECT id, character_id, started_at, ended_at FROM shifts
             WHERE deleted_at IS NULL AND character_id IN ($in) AND started_at < ? AND (ended_at IS NULL OR ended_at > ?)",
            array_merge($characterIds, [date('Y-m-d H:i:s', $to), date('Y-m-d H:i:s', $from)])
        );
        if ($shifts === []) {
            return [$intervals, $live];
        }
        $ids = array_map(fn ($s) => (int) $s['id'], $shifts);
        $inS = implode(',', array_fill(0, count($ids), '?'));
        $pauses = [];
        foreach (Database::fetchAll("SELECT shift_id, started_at, ended_at FROM shift_pauses WHERE deleted_at IS NULL AND shift_id IN ($inS) ORDER BY started_at", $ids) as $p) {
            $pauses[(int) $p['shift_id']][] = [(int) strtotime((string) $p['started_at']), $p['ended_at'] === null ? $now : (int) strtotime((string) $p['ended_at'])];
        }
        foreach ($shifts as $s) {
            $cid = (int) $s['character_id'];
            $start = max($from, (int) strtotime((string) $s['started_at']));
            $end = min($to, $s['ended_at'] === null ? $now : (int) strtotime((string) $s['ended_at']));
            if ($s['ended_at'] === null) {
                $live[$cid] = true;
            }
            if ($end <= $start) {
                continue;
            }
            // Le service moins ses pauses = une suite d'intervalles.
            $cursor = $start;
            foreach ($pauses[(int) $s['id']] ?? [] as [$ps, $pe]) {
                $ps = max($ps, $start);
                $pe = min($pe, $end);
                if ($pe <= $ps) {
                    continue;
                }
                if ($ps > $cursor) {
                    $intervals[$cid][] = [$cursor, $ps];
                }
                $cursor = max($cursor, $pe);
            }
            if ($end > $cursor) {
                $intervals[$cid][] = [$cursor, $end];
            }
        }
        return [$intervals, $live];
    }

    /** Secondes d'une liste d'intervalles comprises dans [a, b[. */
    private static function overlap(array $intervals, int $a, int $b): int
    {
        $total = 0;
        foreach ($intervals as [$s, $e]) {
            $x = max($s, $a);
            $y = min($e, $b);
            if ($y > $x) {
                $total += $y - $x;
            }
        }
        return $total;
    }

    /**
     * Calcule chaque case d'une liste de jours ([1 => AAAA-MM-JJ, …]) pour une liste de personnes.
     * $quotaMinutes : quota journalier à appliquer (réglage actuel par défaut).
     * $frozen : cases figées d'une semaine clôturée [character_id => [jour => week_day_stats]].
     * Renvoie [character_id => ligne] avec 'cells' (1..n), 'total', 'met', 'missed', 'mainSlot', 'live', 'departure'.
     */
    private static function computeRows(array $people, array $days, ?int $quotaMinutes = null, array $frozen = []): array
    {
        if ($people === [] || $days === []) {
            return [];
        }
        $lastIdx = array_key_last($days);
        $firstIdx = array_key_first($days);
        $weekStartTs = self::at($days[$firstIdx], 0);
        $weekEndTs = self::at($days[$lastIdx], 1440);
        $from = date('Y-m-d H:i:s', $weekStartTs);
        $to = date('Y-m-d H:i:s', $weekEndTs);
        $now = time();
        $quota = ($quotaMinutes ?? self::quotaMinutes()) * 60;
        $slots = self::allSlots();
        $cids = array_map(fn ($p) => (int) $p['id'], $people);
        $in = implode(',', array_fill(0, count($cids), '?'));

        $assignments = self::assignmentRows($cids, $from, $to);
        [$intervals, $live] = self::workedIntervals($cids, $weekStartTs, $weekEndTs);

        $periods = [];
        foreach (Database::fetchAll(
            "SELECT character_id, hired_at, left_at, departure_reason FROM employment_periods
             WHERE deleted_at IS NULL AND character_id IN ($in) ORDER BY hired_at",
            $cids
        ) as $p) {
            $periods[(int) $p['character_id']][] = $p;
        }

        $absences = [];
        foreach (Database::fetchAll(
            "SELECT character_id, day, reason FROM justified_absences
             WHERE deleted_at IS NULL AND status = 'approved' AND character_id IN ($in) AND day BETWEEN ? AND ?",
            array_merge($cids, [$days[$firstIdx], $days[$lastIdx]])
        ) as $a) {
            $absences[(int) $a['character_id']][(string) $a['day']] = (string) $a['reason'];
        }

        $out = [];
        foreach ($people as $p) {
            $cid = (int) $p['id'];
            $subject = (int) $p['subject_to_slot'] === 1;
            $row = ['person' => $p, 'cells' => [], 'total' => 0, 'met' => 0, 'missed' => 0, 'justified' => 0, 'live' => isset($live[$cid]), 'departure' => null];
            $slotCount = [];

            foreach ($days as $idx => $day) {
                $wd = (int) date('N', strtotime($day . ' 12:00:00'));
                $dayStartTs = self::at($day, 0);
                $dayEndTs = self::at($day, 1440);
                $dayStart = date('Y-m-d H:i:s', $dayStartTs);
                $dayEnd = date('Y-m-d H:i:s', $dayEndTs);
                $slotId = self::pickSlot($assignments[$cid] ?? [], $wd, $dayStart, $dayEnd);
                $slot = $slotId !== null ? ($slots[$slotId] ?? null) : null;
                $work = $intervals[$cid] ?? [];
                $totalSec = self::overlap($work, $dayStartTs, $dayEndTs);
                $inSec = 0;
                $slotEndTs = null;
                $slotStartTs = null;
                if ($slot !== null) {
                    [$slotStartTs, $slotEndTs] = self::slotBounds($day, $slot);
                    $inSec = self::overlap($work, $slotStartTs, $slotEndTs);
                    $slotCount[$slotId] = ($slotCount[$slotId] ?? 0) + 1;
                }

                // Situation d'embauche ce jour-là.
                $employment = 'employed';
                $departure = null;
                $hiredAt = null;
                $list = $periods[$cid] ?? [];
                if ($list !== []) {
                    $latest = null;
                    foreach ($list as $per) {
                        if ((string) $per['hired_at'] < $dayEnd) {
                            $latest = $per;
                        }
                    }
                    if ($latest === null) {
                        $employment = 'none';
                    } elseif ($latest['left_at'] !== null && (string) $latest['left_at'] < $dayEnd) {
                        $employment = 'departed';
                        $departure = (string) ($latest['departure_reason'] ?? '');
                        $row['departure'] = $departure;
                    } else {
                        $hiredAt = (int) strtotime((string) $latest['hired_at']);
                    }
                }

                $isToday = $dayStartTs <= $now && $now < $dayEndTs;
                $cellLive = $isToday && isset($live[$cid]);
                $justified = $absences[$cid][$day] ?? null;

                if ($employment === 'none') {
                    $status = 'none';
                } elseif ($employment === 'departed') {
                    $status = 'departed';
                } elseif (!$subject) {
                    $status = 'not_subject';
                } elseif ($slot !== null && $inSec >= $quota) {
                    $status = 'met';
                } elseif ($justified !== null) {
                    $status = 'justified';
                } elseif ($slot === null) {
                    $status = 'no_slot';
                } elseif ($hiredAt !== null && $hiredAt > $slotStartTs) {
                    $status = 'hired_today';
                } elseif ($now < $dayStartTs) {
                    $status = 'future';
                } elseif ($now < $slotEndTs) {
                    $status = 'pending';
                } else {
                    $status = 'missed';
                }

                $cell = [
                    'day'       => $day,
                    'weekday'   => $wd,
                    'slot'      => $slotId,
                    'total'     => intdiv($totalSec, 60),
                    'inSlot'    => intdiv($inSec, 60),
                    'status'    => $status,
                    'live'      => $cellLive,
                    'today'     => $isToday,
                    'justified' => $justified,
                    'departure' => $departure,
                    'frozen'    => false,
                ];
                // Semaine clôturée : la case figée à la clôture fait foi.
                if (isset($frozen[$cid][$day])) {
                    $st = $frozen[$cid][$day];
                    $cell['status'] = (string) $st['quota_status'];
                    $cell['total'] = (int) $st['minutes_total'];
                    $cell['inSlot'] = (int) $st['minutes_in_slot'];
                    $cell['slot'] = $st['slot_id'] === null ? null : (int) $st['slot_id'];
                    $cell['live'] = false;
                    $cell['frozen'] = true;
                    $status = $cell['status'];
                    $totalSec = $cell['total'] * 60;
                }
                $row['cells'][$idx] = $cell;
                $row['total'] += $totalSec;
                if ($status === 'met') {
                    $row['met']++;
                } elseif ($status === 'missed') {
                    $row['missed']++;
                } elseif ($status === 'justified') {
                    $row['justified']++;
                }
            }
            $row['total'] = intdiv($row['total'], 60);

            // Créneau principal (le plus fréquent de la semaine) : il range la ligne dans sa section.
            $main = null;
            if ($slotCount !== []) {
                $best = max($slotCount);
                foreach (array_keys($slots) as $sid) { // ordre des réglages pour départager
                    if (($slotCount[$sid] ?? 0) === $best) {
                        $main = $sid;
                        break;
                    }
                }
            }
            $row['mainSlot'] = $main;
            foreach ($row['cells'] as &$c) {
                $c['otherSlot'] = $subject && $c['slot'] !== null && $main !== null && $c['slot'] !== $main
                    && !in_array($c['status'], ['departed', 'none'], true);
            }
            unset($c);
            $out[$cid] = $row;
        }
        return $out;
    }

    /**
     * Tableau complet d'une semaine, groupé par section :
     *   'not_subject' (haut gradés) → un bloc par créneau → 'no_slot'.
     */
    public static function grid(array $period): array
    {
        $days = $period['days'];
        $from = date('Y-m-d H:i:s', self::at($days[array_key_first($days)], 0));
        $to = date('Y-m-d H:i:s', self::at($days[array_key_last($days)], 1440));
        $rows = self::computeRows(self::weekPeople($from, $to), $days, $period['quota'], $period['frozen']);
        $slots = self::allSlots();
        $quotaMin = (int) $period['quota'];

        $sections = ['not_subject' => ['key' => 'not_subject', 'title' => 'Non soumis au créneau', 'hint' => 'aucun quota', 'rows' => []]];
        foreach ($slots as $sid => $s) {
            $range = self::rangeLabel((int) $s['start_minute'], (int) $s['end_minute']);
            $hint = $range !== $s['label'] ? $range : 'quota ' . fmt_minutes($quotaMin) . ' par jour';
            $sections['slot-' . $sid] = [
                'key'   => 'slot-' . $sid,
                'title' => $s['label'],
                'hint'  => $hint . ($s['deleted_at'] !== null ? ' · créneau supprimé' : ''),
                'rows'  => [],
            ];
        }
        $sections['no_slot'] = ['key' => 'no_slot', 'title' => 'Sans créneau', 'hint' => 'à attribuer', 'rows' => []];

        foreach ($rows as $cid => $row) {
            if ((int) $row['person']['subject_to_slot'] !== 1) {
                $key = 'not_subject';
            } elseif ($row['mainSlot'] !== null) {
                $key = 'slot-' . $row['mainSlot'];
            } else {
                $key = 'no_slot';
            }
            $sections[$key]['rows'][] = $row;
        }

        // Bilan par jour : quotas atteints / attendus.
        $dayStats = [];
        foreach (array_keys($days) as $wd) {
            $dayStats[$wd] = ['met' => 0, 'expected' => 0];
        }
        $totalMinutes = 0;
        foreach ($rows as $row) {
            $totalMinutes += $row['total'];
            foreach ($row['cells'] as $wd => $c) {
                if (in_array($c['status'], ['met', 'missed', 'pending'], true)) {
                    $dayStats[$wd]['expected']++;
                }
                if ($c['status'] === 'met') {
                    $dayStats[$wd]['met']++;
                }
            }
        }

        return [
            'period'   => $period,
            'days'     => $days,
            'sections' => array_values(array_filter($sections, fn ($s) => $s['rows'] !== [])),
            'count'    => count($rows),
            'total'    => $totalMinutes,
            'dayStats' => $dayStats,
            'slots'    => $slots,
        ];
    }

    /** Personnes (colonnes de PEOPLE_SELECT) par identifiant, sans filtre de permission (compta). */
    public static function peopleByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return Database::fetchAll(self::PEOPLE_SELECT . " WHERE c.id IN ($in)", $ids);
    }

    /**
     * Cases du tableau des heures pour les jours dont midi tombe dans [from, to[ :
     * [character_id => [AAAA-MM-JJ => case]]. Une semaine de compta va d'une
     * coupure à la suivante : chaque jour est rattaché à la semaine qui contient
     * son midi. Sert à la compta (malus de quota raté, cases figées à la clôture).
     */
    public static function cellsBetween(array $people, string $from, string $to, ?int $quotaMinutes = null): array
    {
        if ($people === [] || $to <= $from) {
            return [];
        }
        $days = [];
        $i = 1;
        for ($d = self::firstDayOf($from); ($d . ' 12:00:00') < $to; $d = self::addDays($d, 1)) {
            $days[$i++] = $d;
        }
        $out = [];
        foreach (self::computeRows($people, $days, $quotaMinutes) as $cid => $row) {
            foreach ($row['cells'] as $cell) {
                $out[$cid][$cell['day']] = $cell;
            }
        }
        return $out;
    }

    /**
     * Ligne d'une seule personne pour la période qui contient un jour (semaine
     * de compta en cours par défaut) : mêmes cases que le tableau des heures.
     * Sert à la fiche employé. $person doit contenir les colonnes de PEOPLE_SELECT
     * (id, account_id, status, grade_id, grade_name, grade_color, grade_position, pole_id, subject_to_slot…).
     */
    public static function weekRow(array $person, ?string $day = null): array
    {
        $period = self::period($day);
        $row = self::computeRows([$person], $period['days'], $period['quota'], $period['frozen'])[(int) $person['id']];
        $row['period'] = $period;
        return $row;
    }

    /** Détail d'une case (un employé, un jour) : calcul, pointages du jour, absences. */
    public static function dayDetail(int $characterId, string $day): array
    {
        $day = self::checkDay($day);
        $person = Database::fetch(self::PEOPLE_SELECT . ' WHERE c.id = ? AND c.deleted_at IS NULL', [$characterId]);
        if ($person === null || !self::canView($person)) {
            throw new DomainException('Ces heures ne sont pas visibles avec ton grade.');
        }
        $period = self::period($day);
        $row = self::computeRows([$person], $period['days'], $period['quota'], $period['frozen'])[$characterId];
        $idx = array_search($day, $period['days'], true);
        if ($idx === false) {
            throw new DomainException('Ce jour n\'est pas dans une semaine affichable.');
        }
        $cell = $row['cells'][$idx];

        $from = date('Y-m-d H:i:s', self::at($day, 0));
        $to = date('Y-m-d H:i:s', self::at($day, 1440));
        $shiftsOf = function (bool $deleted) use ($characterId, $from, $to): array {
            $shifts = Database::fetchAll(
                'SELECT s.*, z.name AS zone_name FROM shifts s LEFT JOIN zones z ON z.id = s.zone_id
                 WHERE s.character_id = ? AND s.deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . '
                   AND s.started_at < ? AND (s.ended_at IS NULL OR s.ended_at > ?)
                 ORDER BY s.started_at',
                [$characterId, $to, $from]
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
            foreach ($shifts as &$s) {
                $s['pauses'] = $pauses[(int) $s['id']] ?? [];
                $s['seconds'] = Garage::shiftSeconds((int) $s['id']);
                $s['locked'] = Garage::isLocked((string) $s['started_at']);
            }
            unset($s);
            return $shifts;
        };

        return [
            'person'   => $person,
            'day'      => $day,
            'cell'     => $cell,
            'slot'     => $cell['slot'] !== null ? (self::allSlots()[$cell['slot']] ?? null) : null,
            'shifts'   => $shiftsOf(false),
            'deleted'  => $shiftsOf(true),
            'absences' => self::absencesOf($characterId, $day),
            'week'     => $row['total'],
            'period'   => $period,
            'quota'    => (int) $period['quota'],
            'locked'   => Garage::isLocked($day . ' 12:00:00'),
        ];
    }
}
