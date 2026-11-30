<?php
/**
 * Page Équipe : effectif, fiche employé, modification des informations,
 * changement de grade, départs, annulation d'un départ et réembauche.
 *
 * Règles (cahier des charges, « Page Équipe » et « Comptes, personnages et embauche ») :
 *   - le tableau ne montre que les personnes que la permission team.view couvre
 *     (portée : soi-même, son pôle, tout). Les inscriptions en attente
 *     apparaissent en tête pour ceux qui peuvent les valider ;
 *   - l'employé modifie lui-même tous les champs qui le concernent (team.edit),
 *     sauf son créneau, qui passe par une demande validée ;
 *   - la visite médicale est un lien d'image renseigné après l'embauche ;
 *   - départ (team.declare_departure) : licenciement, démission ou mort RP.
 *     Rien n'est supprimé : le personnage passe en archive et son accès est
 *     désactivé. Salaire de la semaine : valeur par défaut des Réglages,
 *     modifiable au cas par cas ; toujours annulé pour une mort RP ;
 *   - un départ est annulable (team.cancel_departure) : la période d'embauche
 *     reprend comme si de rien n'était ;
 *   - réembauche d'un personnage licencié ou démissionnaire (team.validate_signup,
 *     comme une embauche) : une nouvelle période commence, sa date devient la
 *     date d'arrivée affichée. Les périodes, heures et primes précédentes restent.
 *     Un personnage mort RP est clos : le joueur dépose un nouveau dossier.
 *
 * Hiérarchie : on ne change le grade, ne déclare le départ, n'annule le départ
 * et ne réembauche que des personnes dont le grade est strictement sous le sien
 * (le super-administrateur et les grades externes ne sont pas limités), et
 * jamais pour soi-même.
 */

declare(strict_types=1);

final class Team
{
    public const STATUS_LABELS = [
        'pending'  => 'En attente',
        'active'   => 'Actif',
        'departed' => 'Parti',
        'dead'     => 'Mort RP',
        'refused'  => 'Refusé',
    ];

    public const DEPARTURE_LABELS = ['fired' => 'Licenciement', 'resigned' => 'Démission', 'dead' => 'Mort RP'];

    /** Mêmes motifs, en milieu de phrase. */
    public const DEPARTURE_WORDS = ['fired' => 'licenciement', 'resigned' => 'démission', 'dead' => 'mort RP'];

    /** Filtres de statut du tableau : clé d'URL => [libellé, statuts]. */
    public const STATUS_FILTERS = [
        ''        => ['Actifs et en attente', ['pending', 'active']],
        'actif'   => ['Actifs', ['active']],
        'attente' => ['En attente', ['pending']],
        'parti'   => ['Partis', ['departed', 'dead']],
        'tous'    => ['Tous', ['pending', 'active', 'departed', 'dead']],
    ];

    /** Champs modifiables de la fiche (le créneau passe par une demande). */
    public const PROFILE_FIELDS = [
        'first_name'  => 'Prénom',
        'last_name'   => 'Nom',
        'phone'       => 'Téléphone',
        'birth_date'  => 'Date de naissance',
        'game_uuid'   => 'UUID',
        'rib'         => 'RIB',
        'license_url' => 'Permis',
        'medical_url' => 'Visite médicale',
    ];

    private const SELECT = "
        SELECT c.*,
               g.name AS grade_name, g.color AS grade_color, g.position AS grade_position,
               g.pole_id, g.subject_to_slot, g.pay_mode, g.deleted_at AS grade_deleted_at,
               p.name AS pole_name, p.color AS pole_color,
               a.discord_id, a.discord_username, a.discord_global_name, a.avatar_url,
               ep.id AS period_id, ep.hired_at, ep.left_at, ep.departure_reason,
               ep.departure_note, ep.pay_last_week
        FROM characters c
        LEFT JOIN grades g ON g.id = c.grade_id
        LEFT JOIN poles p ON p.id = g.pole_id
        LEFT JOIN accounts a ON a.id = c.account_id
        LEFT JOIN employment_periods ep ON ep.id = (
            SELECT ep2.id FROM employment_periods ep2
            WHERE ep2.character_id = c.id AND ep2.deleted_at IS NULL
            ORDER BY ep2.hired_at DESC, ep2.id DESC LIMIT 1
        )";

    // =========================================================================
    // Accès
    // =========================================================================

    /** Le compte connecté peut-il ouvrir la page Équipe ? */
    public static function canOpenPage(array $account): bool
    {
        return Permissions::can('team.view')
            || Permissions::can('team.validate_signup')
            || Permissions::can('team.validate_slot_change')
            || Signup::state($account) === Signup::STATE_ACTIVE;
    }

    /** La permission couvre-t-elle cette personne (portée soi-même / pôle / tout) ? */
    public static function allows(string $key, array $person): bool
    {
        return Permissions::allows(
            $key,
            $person['account_id'] === null ? null : (int) $person['account_id'],
            $person['pole_id'] === null ? null : (int) $person['pole_id']
        );
    }

    public static function isMine(array $person): bool
    {
        return $person['account_id'] !== null && (int) $person['account_id'] === Auth::id();
    }

    /** Le compte connecté peut-il voir cette fiche ? Sa propre fiche est toujours visible. */
    public static function canSee(array $person): bool
    {
        if (self::isMine($person)) {
            return true;
        }
        if ($person['status'] === 'pending') {
            return Permissions::can('team.validate_signup');
        }
        return self::allows('team.view', $person);
    }

    /**
     * L'acteur est-il au-dessus de cette personne dans la hiérarchie ?
     * Faux pour soi-même. Vrai pour le super-administrateur et pour un grade
     * externe (qui n'a pas de place dans la hiérarchie interne).
     */
    public static function outranks(array $actor, array $person): bool
    {
        if ((int) $actor['is_superadmin'] === 1) {
            return true;
        }
        if ($person['account_id'] !== null && (int) $person['account_id'] === (int) $actor['id']) {
            return false;
        }
        $own = Signup::ownGradePosition($actor);
        if ($own === null) {
            return true;
        }
        return $person['grade_position'] !== null && (int) $person['grade_position'] > $own;
    }

    private static function assertOutranks(array $actor, array $person, string $what): void
    {
        if (self::isMine($person) && (int) $actor['is_superadmin'] !== 1) {
            throw new DomainException('Tu ne peux pas ' . $what . ' pour toi-même : un autre gradé doit s\'en charger.');
        }
        if (!self::outranks($actor, $person)) {
            throw new DomainException(self::fullName($person) . ' a un grade égal ou supérieur au tien : tu ne peux pas ' . $what . '.');
        }
    }

    // =========================================================================
    // Lecture
    // =========================================================================

    public static function fullName(array $person): string
    {
        return trim($person['first_name'] . ' ' . $person['last_name']);
    }

    /** Une fiche (tous statuts sauf refusé), ou null. */
    public static function find(int $characterId): ?array
    {
        return Database::fetch(
            self::SELECT . " WHERE c.id = ? AND c.deleted_at IS NULL AND c.status IN ('pending','active','departed','dead')",
            [$characterId]
        );
    }

    /** Une fiche visible par le compte connecté (ou exception). */
    public static function visible(int $characterId): array
    {
        $person = self::find($characterId);
        if ($person === null || !self::canSee($person)) {
            throw new DomainException('Cette fiche n\'existe pas ou n\'est pas visible avec ton grade.');
        }
        return $person;
    }

    /**
     * Toutes les personnes visibles, avec leurs créneaux en vigueur et leur
     * créneau principal : [character_id => ligne].
     */
    public static function everyone(): array
    {
        $rows = Database::fetchAll(
            self::SELECT . "
            WHERE c.deleted_at IS NULL
              AND c.status IN ('pending','active','departed','dead')
              AND (c.status <> 'pending' OR c.account_id IS NOT NULL)"
        );
        $rows = array_values(array_filter($rows, [self::class, 'canSee']));
        $slots = Signup::currentSlotsFor(array_column($rows, 'id'));
        $order = array_keys(Hours::allSlots());
        $out = [];
        foreach ($rows as $r) {
            $cid = (int) $r['id'];
            $r['slots'] = $slots[$cid] ?? [];
            $r['main_slot'] = self::mainSlot($r['slots'], $order);
            $out[$cid] = $r;
        }
        uasort($out, [self::class, 'compare']);
        return $out;
    }

    /** En attente d'abord (plus ancien en tête), puis actifs par grade, puis partis (plus récent en tête). */
    private static function compare(array $a, array $b): int
    {
        $rank = ['pending' => 0, 'active' => 1, 'departed' => 2, 'dead' => 2];
        $ra = $rank[$a['status']] ?? 3;
        $rb = $rank[$b['status']] ?? 3;
        if ($ra !== $rb) {
            return $ra <=> $rb;
        }
        if ($ra === 0) {
            return [(string) $a['created_at'], (int) $a['id']] <=> [(string) $b['created_at'], (int) $b['id']];
        }
        if ($ra === 2) {
            return [(string) $b['left_at'], (int) $b['id']] <=> [(string) $a['left_at'], (int) $a['id']];
        }
        return [(int) ($a['grade_position'] ?? 999), mb_strtolower(self::fullName($a)), (int) $a['id']]
            <=> [(int) ($b['grade_position'] ?? 999), mb_strtolower(self::fullName($b)), (int) $b['id']];
    }

    /** Créneau le plus fréquent de la semaine (ordre des réglages pour départager). */
    public static function mainSlot(array $days, array $order): ?int
    {
        if ($days === []) {
            return null;
        }
        $count = array_count_values(array_map('intval', $days));
        $best = max($count);
        foreach ($order as $sid) {
            if (($count[$sid] ?? 0) === $best) {
                return (int) $sid;
            }
        }
        return (int) array_key_first($count);
    }

    /**
     * Filtres lus dans l'URL, nettoyés : statut, pole, grade, creneau, q.
     */
    public static function filtersFrom(array $get): array
    {
        $status = is_string($get['statut'] ?? null) && isset(self::STATUS_FILTERS[$get['statut']]) ? $get['statut'] : '';
        $q = is_string($get['q'] ?? null) ? trim(mb_substr($get['q'], 0, 64)) : '';
        return [
            'statut'  => $status,
            'pole'    => max(0, (int) ($get['pole'] ?? 0)),
            'grade'   => max(0, (int) ($get['grade'] ?? 0)),
            'creneau' => max(0, (int) ($get['creneau'] ?? 0)),
            'q'       => $q,
        ];
    }

    /** Chaîne de requête des filtres non vides (pour les liens et retours). */
    public static function filtersQuery(array $filters): string
    {
        return http_build_query(array_filter($filters, fn ($v) => $v !== '' && $v !== 0));
    }

    /** Applique les filtres (sauf le statut si $withStatus = false). */
    public static function filter(array $people, array $f, bool $withStatus = true): array
    {
        $statuses = self::STATUS_FILTERS[$f['statut']][1];
        $q = mb_strtolower($f['q']);
        return array_filter($people, function (array $p) use ($f, $statuses, $q, $withStatus): bool {
            if ($withStatus && !in_array($p['status'], $statuses, true)) {
                return false;
            }
            if ($f['pole'] > 0 && (int) $p['pole_id'] !== $f['pole']) {
                return false;
            }
            if ($f['grade'] > 0 && (int) $p['grade_id'] !== $f['grade']) {
                return false;
            }
            if ($f['creneau'] > 0 && !in_array($f['creneau'], array_map('intval', $p['slots']), true)) {
                return false;
            }
            if ($q !== '') {
                $hay = mb_strtolower(self::fullName($p) . ' ' . ($p['discord_username'] ?? '') . ' ' . ($p['discord_global_name'] ?? '') . ' ' . ($p['phone'] ?? '') . ' ' . ($p['game_uuid'] ?? ''));
                if (!str_contains($hay, $q)) {
                    return false;
                }
            }
            return true;
        });
    }

    /** Nombre de personnes par filtre de statut (les autres filtres appliqués). */
    public static function statusCounts(array $people, array $f): array
    {
        $base = self::filter($people, $f, false);
        $counts = [];
        foreach (self::STATUS_FILTERS as $key => [, $statuses]) {
            $counts[$key] = count(array_filter($base, fn ($p) => in_array($p['status'], $statuses, true)));
        }
        return $counts;
    }

    /** Âge en années à partir d'une date de naissance, ou null. */
    public static function age(?string $birth): ?int
    {
        if (!$birth) {
            return null;
        }
        $d = date_create($birth);
        return $d ? date_diff($d, date_create('today'))->y : null;
    }

    /** Périodes d'embauche, de la plus récente à la plus ancienne, avec les auteurs. */
    public static function periods(int $characterId): array
    {
        return Database::fetchAll(
            'SELECT ep.*,
                    COALESCE(NULLIF(h.discord_global_name, \'\'), h.discord_username) AS hired_by_name,
                    COALESCE(NULLIF(d.discord_global_name, \'\'), d.discord_username) AS departed_by_name
             FROM employment_periods ep
             LEFT JOIN accounts h ON h.id = ep.hired_by
             LEFT JOIN accounts d ON d.id = ep.departed_by
             WHERE ep.character_id = ? AND ep.deleted_at IS NULL
             ORDER BY ep.hired_at DESC, ep.id DESC',
            [$characterId]
        );
    }

    /** Historique des grades, du plus récent au plus ancien. */
    public static function gradeHistory(int $characterId): array
    {
        return Database::fetchAll(
            'SELECT h.*, g.name AS grade_name, g.color AS grade_color,
                    COALESCE(NULLIF(a.discord_global_name, \'\'), a.discord_username) AS changed_by_name
             FROM character_grade_history h
             LEFT JOIN grades g ON g.id = h.grade_id
             LEFT JOIN accounts a ON a.id = h.changed_by
             WHERE h.character_id = ?
             ORDER BY h.starts_at DESC, h.id DESC',
            [$characterId]
        );
    }

    /** Lignes de salaire des semaines clôturées (les montants d'une semaine en cours ne sont pas définitifs). */
    public static function payHistory(int $characterId): array
    {
        return Database::fetchAll(
            'SELECT ws.*, w.starts_at, w.cut_at, w.status AS week_status, g.name AS grade_name
             FROM week_salaries ws
             JOIN weeks w ON w.id = ws.week_id
             LEFT JOIN grades g ON g.id = ws.grade_id
             WHERE ws.character_id = ? AND w.status = \'closed\'
             ORDER BY w.starts_at DESC
             LIMIT 26',
            [$characterId]
        );
    }

    // =========================================================================
    // Super-administrateur : son personnage au Benny's
    // =========================================================================

    /** Fiches actives sans compte Discord (importées de Notion), que le super-admin peut prendre. */
    public static function unlinkedActive(): array
    {
        return Database::fetchAll(
            "SELECT c.id, c.first_name, c.last_name, g.name AS grade_name, g.color AS grade_color
             FROM characters c LEFT JOIN grades g ON g.id = c.grade_id
             WHERE c.account_id IS NULL AND c.status = 'active' AND c.deleted_at IS NULL
             ORDER BY g.position, c.first_name, c.last_name"
        );
    }

    private static function assertSuperAdminWithoutCharacter(array $actor): void
    {
        if ((int) ($actor['is_superadmin'] ?? 0) !== 1) {
            throw new DomainException('Réservé au super-administrateur.');
        }
        $current = Signup::currentCharacter((int) $actor['id']);
        if ($current !== null) {
            throw new DomainException('Ton compte a déjà un personnage (' . $current['first_name'] . ' ' . $current['last_name'] . ').');
        }
    }

    /** Le super-admin rattache son compte à une fiche existante sans compte. */
    public static function linkSuperAdmin(array $actor, int $characterId): string
    {
        self::assertSuperAdminWithoutCharacter($actor);
        $c = Database::fetch("SELECT * FROM characters WHERE id = ? AND account_id IS NULL AND status = 'active' AND deleted_at IS NULL", [$characterId]);
        if ($c === null) {
            throw new DomainException('Cette fiche n\'est plus libre.');
        }
        Database::query('UPDATE characters SET account_id = ?, updated_at = ? WHERE id = ?', [(int) $actor['id'], now(), $characterId]);
        ActivityLog::record('character.link_admin', 'characters', $characterId, ['account_id' => null], ['account_id' => (int) $actor['id']],
            'Super-administrateur rattaché à la fiche de ' . $c['first_name'] . ' ' . $c['last_name']);
        return 'Ton compte est maintenant lié à la fiche de ' . $c['first_name'] . ' ' . $c['last_name'] . '. Tu restes super-administrateur.';
    }

    /** Le super-admin se crée un personnage embauché, au grade choisi. */
    public static function createSuperAdminCharacter(array $actor, array $post): string
    {
        self::assertSuperAdminWithoutCharacter($actor);
        $first = trim((string) ($post['first_name'] ?? ''));
        $last = trim((string) ($post['last_name'] ?? ''));
        $errors = [];
        if ($first === '' || mb_strlen($first) > 64) {
            $errors['first_name'] = 'Prénom obligatoire (64 caractères au plus).';
        }
        if ($last === '' || mb_strlen($last) > 64) {
            $errors['last_name'] = 'Nom obligatoire (64 caractères au plus).';
        }
        $grade = Organization::grade((int) ($post['grade_id'] ?? 0));
        if ($grade === null || (int) $grade['is_external'] === 1) {
            $errors['grade_id'] = 'Choisis un grade du Benny\'s.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $now = now();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            Database::query(
                "INSERT INTO characters (account_id, first_name, last_name, status, grade_id, reviewed_by, reviewed_at, imported, created_at)
                 VALUES (?, ?, ?, 'active', ?, ?, ?, 0, ?)",
                [(int) $actor['id'], $first, $last, (int) $grade['id'], (int) $actor['id'], $now, $now]
            );
            $cid = Database::lastId();
            Database::query('INSERT INTO employment_periods (character_id, hired_at, hired_by, created_at) VALUES (?, ?, ?, ?)', [$cid, $now, (int) $actor['id'], $now]);
            Database::query('INSERT INTO character_grade_history (character_id, grade_id, starts_at, changed_by) VALUES (?, ?, ?, ?)', [$cid, (int) $grade['id'], $now, (int) $actor['id']]);
            ActivityLog::record('character.create_admin', 'characters', $cid, null,
                ['first_name' => $first, 'last_name' => $last, 'grade_id' => (int) $grade['id'], 'status' => 'active'],
                'Personnage du super-administrateur créé : ' . $first . ' ' . $last . ' (' . $grade['name'] . ')');
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return 'Personnage créé : ' . $first . ' ' . $last . ', ' . $grade['name'] . '. Complète ta fiche (téléphone, UUID, RIB, permis) depuis la page Équipe.';
    }

    /** Heures de la semaine de compta en cours, au format du tableau des heures. */
    public static function weekHours(array $person): ?array
    {
        if ($person['status'] === 'pending' || $person['grade_id'] === null || !Hours::canView($person)) {
            return null;
        }
        return Hours::weekRow($person);
    }

    /** Total pointé depuis le début de la semaine de compta en cours (pauses déduites), en minutes. */
    public static function minutesSinceWeekStart(int $characterId): int
    {
        $from = (int) strtotime(Garage::weekStart());
        return intdiv(Garage::workedSeconds([$characterId], $from, time())[$characterId] ?? 0, 60);
    }

    /** Autre personnage « en cours » (en attente ou actif) sur le même compte, ou null. */
    private static function otherCurrent(array $person): ?array
    {
        if ($person['account_id'] === null) {
            return null;
        }
        return Database::fetch(
            "SELECT id, first_name, last_name, status FROM characters
             WHERE account_id = ? AND id <> ? AND status IN ('pending','active') AND deleted_at IS NULL LIMIT 1",
            [(int) $person['account_id'], (int) $person['id']]
        );
    }

    /** Bloque une réintégration si le joueur a déjà un autre personnage en cours. */
    private static function assertNoOtherCurrent(array $person): void
    {
        $other = self::otherCurrent($person);
        if ($other !== null) {
            throw new DomainException(
                'Ce joueur a déjà un autre personnage ' . ($other['status'] === 'pending' ? 'en attente' : 'actif')
                . ' (' . $other['first_name'] . ' ' . $other['last_name'] . ') : un seul personnage en cours à la fois. '
                . ($other['status'] === 'pending' ? 'Refuse d\'abord ce dossier, ou valide-le à la place.' : 'Déclare d\'abord son départ.')
            );
        }
    }

    /** Raisons pour lesquelles le personnage ne peut pas être réintégré (affichage). */
    public static function reinstateBlocker(array $person): ?string
    {
        $other = self::otherCurrent($person);
        if ($other === null) {
            return null;
        }
        return 'Le joueur a un autre personnage ' . ($other['status'] === 'pending' ? 'en attente' : 'actif') . ' : '
            . $other['first_name'] . ' ' . $other['last_name'] . '. Un seul personnage en cours à la fois.';
    }

    // =========================================================================
    // Réglages des départs
    // =========================================================================

    /** Salaire de la semaine versé par défaut pour ce motif ? (Mort RP : jamais.) */
    public static function defaultPay(string $reason): bool
    {
        return match ($reason) {
            'fired'    => Settings::bool('departure_fired_pay_week', true),
            'resigned' => Settings::bool('departure_resigned_pay_week', true),
            default    => false,
        };
    }

    /** Enregistre les règles de départ (settings.general). */
    public static function saveDepartureSettings(array $actor, array $post): string
    {
        $new = [
            'departure_fired_pay_week'    => !empty($post['fired_pay']) ? '1' : '0',
            'departure_resigned_pay_week' => !empty($post['resigned_pay']) ? '1' : '0',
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
        $txt = fn (string $v) => $v === '1' ? 'versé' : 'annulé';
        ActivityLog::record(
            'settings.departures', 'settings', null, $before, $after,
            'Règles de départ : licenciement → salaire ' . $txt($new['departure_fired_pay_week'])
            . ', démission → salaire ' . $txt($new['departure_resigned_pay_week'])
        );
        return 'Règles de départ enregistrées. Elles s\'appliquent aux prochains départs (chaque départ reste modifiable au cas par cas).';
    }

    // =========================================================================
    // Modification des informations
    // =========================================================================

    /** Valeurs du formulaire de la fiche. */
    public static function profileValues(array $person): array
    {
        $out = [];
        foreach (array_keys(self::PROFILE_FIELDS) as $field) {
            $out[$field] = (string) ($person[$field] ?? '');
        }
        return $out;
    }

    /**
     * Modifie les informations d'une fiche (team.edit, avec portée).
     * Mêmes règles que le dossier d'inscription ; la visite médicale est facultative.
     */
    public static function updateProfile(array $actor, int $characterId, array $post): string
    {
        $person = self::visible($characterId);
        if (!self::allows('team.edit', $person)) {
            throw new DomainException('Ton grade ne te permet pas de modifier cette fiche.');
        }
        if ($person['status'] === 'pending' && self::isMine($person)) {
            throw new DomainException('Ton dossier est en attente : modifie-le depuis la page d\'inscription.');
        }

        // Validation commune avec l'inscription (le créneau ne se modifie pas ici).
        $input = $post;
        $input['slot'] = Signup::currentSlots($characterId);
        [$data, $errors] = Signup::validate($input, (int) ($person['account_id'] ?? 0));
        unset($errors['slot'], $data['slot']);

        $medical = is_string($post['medical_url'] ?? null) ? trim($post['medical_url']) : '';
        $medicalError = Signup::checkImageUrl($medical);
        if ($medicalError !== null) {
            $errors['medical_url'] = $medicalError;
        }
        $data['medical_url'] = $medical === '' ? null : $medical;

        if ($errors !== []) {
            throw new FormError($errors);
        }

        $before = [];
        $after = [];
        foreach (array_keys(self::PROFILE_FIELDS) as $field) {
            $old = $person[$field] === null ? null : (string) $person[$field];
            $new = $data[$field] === null || $data[$field] === '' ? null : (string) $data[$field];
            if ($old !== $new) {
                $before[$field] = $old;
                $after[$field] = $new;
            }
        }
        if ($after === []) {
            return 'Aucun changement.';
        }

        $sets = implode(', ', array_map(fn ($f) => $f . ' = ?', array_keys($after)));
        Database::query(
            "UPDATE characters SET $sets, updated_at = ? WHERE id = ?",
            array_merge(array_values($after), [now(), $characterId])
        );

        $labels = array_map(fn ($f) => mb_strtolower(self::PROFILE_FIELDS[$f]), array_keys($after));
        ActivityLog::record(
            'team.update', 'characters', $characterId, $before, $after,
            'Fiche modifiée : ' . self::fullName($person) . ' (' . implode(', ', $labels) . ')'
        );

        if (array_key_exists('medical_url', $after) && $after['medical_url'] !== null && $before['medical_url'] === null) {
            return self::isMine($person)
                ? 'Visite médicale enregistrée : le bandeau disparaît. Merci !'
                : 'Fiche enregistrée : visite médicale ajoutée.';
        }
        return 'Fiche enregistrée (' . implode(', ', $labels) . ').';
    }

    // =========================================================================
    // Grade
    // =========================================================================

    /** Grades que l'acteur peut attribuer à cette personne (vide s'il ne peut pas). */
    public static function gradeChoices(array $actor, array $person): array
    {
        if ($person['status'] !== 'active' || !self::allows('team.change_grade', $person) || !self::outranks($actor, $person)) {
            return [];
        }
        return Signup::assignableGrades($actor);
    }

    /** Change le grade d'un employé actif (team.change_grade). */
    public static function changeGrade(array $actor, int $characterId, int $gradeId, string $reason): string
    {
        $person = self::visible($characterId);
        if ($person['status'] !== 'active') {
            throw new DomainException('Le grade ne se change que pour un employé actif.');
        }
        if (!self::allows('team.change_grade', $person)) {
            throw new DomainException('Ton grade ne te permet pas de changer le grade de ' . self::fullName($person) . '.');
        }
        self::assertOutranks($actor, $person, 'changer son grade');

        $grade = null;
        foreach (Signup::assignableGrades($actor) as $g) {
            if ((int) $g['id'] === $gradeId) {
                $grade = $g;
                break;
            }
        }
        if ($grade === null) {
            throw new DomainException('Tu ne peux pas attribuer ce grade.');
        }
        if ((int) $person['grade_id'] === $gradeId) {
            throw new DomainException(self::fullName($person) . ' a déjà ce grade.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) > 500) {
            throw new DomainException('Le commentaire ne doit pas dépasser 500 caractères.');
        }

        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        try {
            $locked = Database::fetch("SELECT grade_id, status FROM characters WHERE id = ? FOR UPDATE", [$characterId]);
            if ($locked === null || $locked['status'] !== 'active' || (int) $locked['grade_id'] !== (int) $person['grade_id']) {
                throw new DomainException('La fiche vient d\'être modifiée par quelqu\'un d\'autre : recharge la page.');
            }
            Database::query('UPDATE characters SET grade_id = ?, updated_at = ? WHERE id = ?', [$gradeId, $now, $characterId]);
            Database::query('UPDATE character_grade_history SET ends_at = ? WHERE character_id = ? AND ends_at IS NULL', [$now, $characterId]);
            Database::query(
                'INSERT INTO character_grade_history (character_id, grade_id, starts_at, changed_by) VALUES (?, ?, ?, ?)',
                [$characterId, $gradeId, $now, (int) $actor['id']]
            );
            $up = (int) $grade['position'] < (int) $person['grade_position'];
            ActivityLog::record(
                'team.grade', 'characters', $characterId,
                ['grade_id' => (int) $person['grade_id'], 'grade' => $person['grade_name']],
                ['grade_id' => $gradeId, 'grade' => $grade['name']],
                ($up ? 'Promotion' : 'Changement de grade') . ' : ' . self::fullName($person) . ' — ' . $person['grade_name'] . ' → ' . $grade['name'],
                $reason === '' ? null : $reason
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Permissions::forget();
        return self::fullName($person) . ' passe ' . $grade['name'] . '.';
    }

    // =========================================================================
    // Départ
    // =========================================================================

    /** L'acteur peut-il déclarer le départ de cette personne ? */
    public static function canDepart(array $actor, array $person): bool
    {
        return $person['status'] === 'active' && self::allows('team.declare_departure', $person) && self::outranks($actor, $person);
    }

    /**
     * Déclare un départ : licenciement, démission ou mort RP.
     * Le service en cours éventuel est terminé à l'heure du départ, les
     * demandes de créneau en attente sont retirées, l'accès est désactivé.
     */
    public static function declareDeparture(array $actor, int $characterId, array $post): string
    {
        $person = self::visible($characterId);
        if ($person['status'] !== 'active') {
            throw new DomainException(self::fullName($person) . ' n\'est pas un employé actif.');
        }
        if (!self::allows('team.declare_departure', $person)) {
            throw new DomainException('Ton grade ne te permet pas de déclarer le départ de ' . self::fullName($person) . '.');
        }
        self::assertOutranks($actor, $person, 'déclarer son départ');

        $errors = [];
        $reason = (string) ($post['departure_reason'] ?? '');
        if (!isset(self::DEPARTURE_LABELS[$reason])) {
            $errors['departure_reason'] = 'Choisis le motif du départ.';
        }
        $note = trim((string) ($post['departure_note'] ?? ''));
        if (mb_strlen($note) > 500) {
            $errors['departure_note'] = '500 caractères au maximum.';
        }
        $rawDate = trim((string) ($post['left_at'] ?? ''));
        $leftAt = now();
        if ($rawDate !== '') {
            try {
                $leftAt = Garage::parseDateTime($rawDate, 'départ');
            } catch (DomainException $e) {
                $errors['left_at'] = $e->getMessage();
            }
        }
        if (!isset($errors['left_at']) && $person['hired_at'] !== null && $leftAt < (string) $person['hired_at']) {
            $errors['left_at'] = 'Le départ ne peut pas précéder l\'embauche (' . fmt_datetime($person['hired_at']) . ').';
        }
        if (!isset($errors['left_at']) && Garage::isLocked($leftAt)) {
            $errors['left_at'] = 'Cette date tombe dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.';
        }
        if (empty($post['confirm'])) {
            $errors['confirm'] = 'Coche la case pour confirmer le départ.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $pay = $reason === 'dead' ? false : !empty($post['pay_last_week']);

        // Des pointages après la date de départ : à corriger d'abord.
        $after = Database::fetch(
            'SELECT started_at FROM shifts WHERE character_id = ? AND deleted_at IS NULL AND started_at > ? ORDER BY started_at LIMIT 1',
            [$characterId, $leftAt]
        );
        if ($after !== null) {
            throw new FormError(['left_at' => 'Un pointage commence après cette date (' . fmt_datetime($after['started_at']) . ') : choisis une date plus tardive ou corrige d\'abord le pointage.']);
        }

        $pdo = Database::pdo();
        $now = now();
        $actorId = (int) $actor['id'];
        $name = self::fullName($person);
        ActivityLog::beginBatch();
        $pdo->beginTransaction();
        try {
            $locked = Database::fetch('SELECT status FROM characters WHERE id = ? FOR UPDATE', [$characterId]);
            if ($locked === null || $locked['status'] !== 'active') {
                throw new DomainException('Le départ de ' . $name . ' vient d\'être déclaré par quelqu\'un d\'autre.');
            }

            // 1. Service en cours : terminé à l'heure du départ.
            $endedShift = null;
            $shift = Garage::openShiftOf($characterId, true);
            if ($shift !== null) {
                $end = max((string) $shift['started_at'], $leftAt);
                Database::query(
                    'UPDATE shift_pauses SET ended_at = GREATEST(started_at, ?) WHERE shift_id = ? AND ended_at IS NULL AND deleted_at IS NULL',
                    [$end, (int) $shift['id']]
                );
                Database::query(
                    "UPDATE shifts SET ended_at = ?, end_reason = 'forced', ended_by = ?, updated_at = ? WHERE id = ?",
                    [$end, $actorId, $now, (int) $shift['id']]
                );
                $endedShift = (int) $shift['id'];
                ActivityLog::record(
                    'shift.end_for', 'shifts', $endedShift,
                    ['ended_at' => null], ['ended_at' => $end, 'end_reason' => 'forced'],
                    'Service de ' . $name . ' terminé (départ)', 'Départ : ' . self::DEPARTURE_LABELS[$reason]
                );
            }

            // 2. Demandes de créneau en attente : retirées.
            $requests = Database::fetchAll("SELECT id FROM slot_change_requests WHERE character_id = ? AND status = 'pending'", [$characterId]);
            foreach ($requests as $r) {
                Database::query(
                    "UPDATE slot_change_requests SET status = 'cancelled', reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE id = ?",
                    [$actorId, $now, 'Retirée automatiquement : départ', (int) $r['id']]
                );
            }

            // 3. Période d'embauche close.
            $periodId = $person['period_id'] !== null && $person['left_at'] === null ? (int) $person['period_id'] : null;
            if ($periodId === null) {
                // Personnage actif sans période (cas d'un import) : on en crée une.
                Database::query(
                    'INSERT INTO employment_periods (character_id, hired_at, created_at) VALUES (?, ?, ?)',
                    [$characterId, min((string) $person['created_at'], $leftAt), $now]
                );
                $periodId = Database::lastId();
            }
            Database::query(
                'UPDATE employment_periods
                 SET left_at = ?, departure_reason = ?, departure_note = ?, pay_last_week = ?, departed_by = ?, updated_at = ?
                 WHERE id = ?',
                [$leftAt, $reason, $note === '' ? null : $note, $pay ? 1 : 0, $actorId, $now, $periodId]
            );

            // 4. Personnage archivé, grade en cours clos.
            $newStatus = $reason === 'dead' ? 'dead' : 'departed';
            Database::query('UPDATE characters SET status = ?, updated_at = ? WHERE id = ?', [$newStatus, $now, $characterId]);
            Database::query('UPDATE character_grade_history SET ends_at = ? WHERE character_id = ? AND ends_at IS NULL', [$leftAt, $characterId]);

            ActivityLog::record(
                'team.departure', 'characters', $characterId,
                ['status' => 'active', 'employment_period_id' => $periodId, 'left_at' => null],
                [
                    'status' => $newStatus, 'employment_period_id' => $periodId, 'left_at' => $leftAt,
                    'departure_reason' => $reason, 'pay_last_week' => $pay, 'ended_shift_id' => $endedShift,
                    'cancelled_slot_requests' => array_map(fn ($r) => (int) $r['id'], $requests),
                ],
                'Départ : ' . $name . ' (' . self::DEPARTURE_LABELS[$reason] . ')',
                $note === '' ? null : $note
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            ActivityLog::endBatch();
            throw $e;
        }
        ActivityLog::endBatch();

        $msg = 'Départ de ' . $name . ' enregistré (' . self::DEPARTURE_WORDS[$reason] . ', salaire de la semaine ' . ($pay ? 'versé' : 'annulé') . '). Son accès au site est désactivé.';
        if ($reason === 'dead') {
            $msg .= ' Le personnage est clos : le joueur peut déposer un nouveau dossier.';
        }
        return $msg;
    }

    // =========================================================================
    // Annulation d'un départ et réembauche
    // =========================================================================

    public static function canCancelDeparture(array $actor, array $person): bool
    {
        return in_array($person['status'], ['departed', 'dead'], true)
            && self::allows('team.cancel_departure', $person)
            && self::outranks($actor, $person);
    }

    public static function canRehire(array $actor, array $person): bool
    {
        return $person['status'] === 'departed'
            && Permissions::can('team.validate_signup')
            && self::outranks($actor, $person);
    }

    /**
     * Annule le dernier départ : la période d'embauche reprend, le personnage
     * redevient actif avec son grade. Le service terminé au départ n'est pas rouvert.
     */
    public static function cancelDeparture(array $actor, int $characterId, string $reason): string
    {
        $person = self::visible($characterId);
        if (!in_array($person['status'], ['departed', 'dead'], true) || $person['left_at'] === null) {
            throw new DomainException(self::fullName($person) . ' n\'a pas de départ à annuler.');
        }
        if (!self::allows('team.cancel_departure', $person)) {
            throw new DomainException('Ton grade ne te permet pas d\'annuler un départ.');
        }
        self::assertOutranks($actor, $person, 'annuler son départ');
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new FormError(['cancel_reason' => 'Indique pourquoi le départ est annulé.']);
        }
        if (mb_strlen($reason) > 500) {
            throw new FormError(['cancel_reason' => '500 caractères au maximum.']);
        }
        if (Garage::isLocked((string) $person['left_at'])) {
            throw new DomainException('Ce départ est dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.');
        }
        if ($person['grade_id'] === null || $person['grade_deleted_at'] !== null) {
            throw new DomainException('Le grade de ce personnage a été supprimé : réembauche-le avec un autre grade.');
        }
        self::assertNoOtherCurrent($person);

        $pdo = Database::pdo();
        $now = now();
        $name = self::fullName($person);
        $pdo->beginTransaction();
        try {
            $locked = Database::fetch('SELECT status FROM characters WHERE id = ? FOR UPDATE', [$characterId]);
            if ($locked === null || $locked['status'] !== $person['status']) {
                throw new DomainException('La fiche vient d\'être modifiée par quelqu\'un d\'autre : recharge la page.');
            }
            $before = [
                'status'           => $person['status'],
                'period_id'        => (int) $person['period_id'],
                'left_at'          => $person['left_at'],
                'departure_reason' => $person['departure_reason'],
                'departure_note'   => $person['departure_note'],
                'pay_last_week'    => $person['pay_last_week'],
            ];
            Database::query(
                'UPDATE employment_periods
                 SET left_at = NULL, departure_reason = NULL, departure_note = NULL, pay_last_week = NULL, departed_by = NULL, updated_at = ?
                 WHERE id = ?',
                [$now, (int) $person['period_id']]
            );
            Database::query("UPDATE characters SET status = 'active', updated_at = ? WHERE id = ?", [$now, $characterId]);

            // Le grade reprend : on rouvre la ligne close au départ (sinon, nouvelle ligne).
            $reopened = Database::query(
                'UPDATE character_grade_history SET ends_at = NULL
                 WHERE id = (SELECT id FROM character_grade_history
                             WHERE character_id = ? AND grade_id = ? AND ends_at = ?
                             ORDER BY starts_at DESC, id DESC LIMIT 1)',
                [$characterId, (int) $person['grade_id'], (string) $person['left_at']]
            )->rowCount();
            if ($reopened === 0) {
                Database::query(
                    'INSERT INTO character_grade_history (character_id, grade_id, starts_at, changed_by) VALUES (?, ?, ?, ?)',
                    [$characterId, (int) $person['grade_id'], $now, (int) $actor['id']]
                );
            }

            ActivityLog::record(
                'team.departure_cancel', 'characters', $characterId, $before,
                ['status' => 'active', 'period_id' => (int) $person['period_id'], 'left_at' => null],
                'Départ annulé : ' . $name . ' réintégré (' . $person['grade_name'] . ')', $reason
            );
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if (Database::isDuplicate($e)) {
                throw new DomainException('Ce joueur a déjà un autre personnage en cours.');
            }
            throw $e;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return 'Départ annulé : ' . $name . ' est de nouveau actif (' . $person['grade_name'] . '), avec sa période d\'embauche du ' . fmt_date($person['hired_at']) . '.';
    }

    /**
     * Réembauche d'un personnage parti (licenciement ou démission) :
     * nouvelle période d'embauche, dont la date devient la date d'arrivée.
     */
    public static function rehire(array $actor, int $characterId, int $gradeId, string $note): string
    {
        $person = self::visible($characterId);
        if ($person['status'] === 'dead') {
            throw new DomainException('Un personnage mort RP est clos : le joueur doit déposer un nouveau dossier.');
        }
        if ($person['status'] !== 'departed') {
            throw new DomainException(self::fullName($person) . ' n\'est pas parti.');
        }
        if (!Permissions::can('team.validate_signup')) {
            throw new DomainException('Ton grade ne te permet pas d\'embaucher.');
        }
        self::assertOutranks($actor, $person, 'le réembaucher');

        $grade = null;
        foreach (Signup::assignableGrades($actor) as $g) {
            if ((int) $g['id'] === $gradeId) {
                $grade = $g;
                break;
            }
        }
        if ($grade === null) {
            throw new FormError(['rehire_grade' => 'Tu ne peux pas attribuer ce grade.']);
        }
        $note = trim($note);
        if (mb_strlen($note) > 500) {
            throw new FormError(['rehire_note' => '500 caractères au maximum.']);
        }
        self::assertNoOtherCurrent($person);

        $pdo = Database::pdo();
        $now = now();
        $actorId = (int) $actor['id'];
        $name = self::fullName($person);
        $pdo->beginTransaction();
        try {
            $locked = Database::fetch('SELECT status FROM characters WHERE id = ? FOR UPDATE', [$characterId]);
            if ($locked === null || $locked['status'] !== 'departed') {
                throw new DomainException('La fiche vient d\'être modifiée par quelqu\'un d\'autre : recharge la page.');
            }
            Database::query(
                "UPDATE characters SET status = 'active', grade_id = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?",
                [$gradeId, $actorId, $now, $now, $characterId]
            );
            Database::query(
                'INSERT INTO employment_periods (character_id, hired_at, hired_by, created_at) VALUES (?, ?, ?, ?)',
                [$characterId, $now, $actorId, $now]
            );
            $periodId = Database::lastId();
            Database::query('UPDATE character_grade_history SET ends_at = ? WHERE character_id = ? AND ends_at IS NULL', [$now, $characterId]);
            Database::query(
                'INSERT INTO character_grade_history (character_id, grade_id, starts_at, changed_by) VALUES (?, ?, ?, ?)',
                [$characterId, $gradeId, $now, $actorId]
            );
            ActivityLog::record(
                'team.rehire', 'characters', $characterId,
                ['status' => 'departed', 'grade_id' => $person['grade_id'] === null ? null : (int) $person['grade_id']],
                ['status' => 'active', 'grade_id' => $gradeId, 'employment_period_id' => $periodId],
                'Réembauche : ' . $name . ' (' . $grade['name'] . ')', $note === '' ? null : $note
            );
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if (Database::isDuplicate($e)) {
                throw new DomainException('Ce joueur a déjà un autre personnage en cours.');
            }
            throw $e;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $name . ' est réembauché (' . $grade['name'] . ') : son arrivée est au ' . fmt_date($now) . '. Ses anciennes périodes restent dans l\'historique.';
    }

    // =========================================================================
    // Visite médicale
    // =========================================================================

    /** Personnage actif du compte connecté sans visite médicale, ou null (pour le bandeau). */
    public static function missingMedical(array $account): ?array
    {
        static $cache = [];
        $id = (int) $account['id'];
        if (!array_key_exists($id, $cache)) {
            $c = Signup::currentCharacter($id);
            $cache[$id] = ($c !== null && $c['status'] === 'active' && ($c['medical_url'] ?? '') === '') ? $c : null;
        }
        return $cache[$id];
    }
}
