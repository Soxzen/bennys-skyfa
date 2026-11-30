<?php
/**
 * Inscriptions : dossier du joueur, attente, validation ou refus.
 *
 * Parcours :
 *   1. Le joueur se connecte avec Discord (compte créé ou mis à jour).
 *   2. Il remplit son dossier → personnage en statut « pending » + un créneau par jour.
 *   3. Un gradé ayant la permission team.validate_signup valide (grade attribué,
 *      période d'embauche ouverte) ou refuse (motif facultatif, visible du joueur).
 *
 * Les super-administrateurs et les comptes à grade externe (staff, développeur)
 * accèdent au site sans dossier.
 */

declare(strict_types=1);

final class Signup
{
    public const STATE_ACTIVE   = 'active';    // personnage embauché : accès au site
    public const STATE_STAFF    = 'staff';     // super-admin ou grade externe : accès sans dossier
    public const STATE_PENDING  = 'pending';   // dossier en attente de validation
    public const STATE_REFUSED  = 'refused';   // dernier dossier refusé
    public const STATE_DEPARTED = 'departed';  // dernier personnage parti (licencié, démission, mort RP)
    public const STATE_NONE     = 'none';      // aucun dossier

    public const WEEKDAYS = [
        1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi',
        5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche',
    ];

    public const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

    /** Les liens Discord expirent : refusés pour le permis (cahier des charges). */
    private const BLOCKED_IMAGE_HOSTS = ['cdn.discordapp.com', 'media.discordapp.net', 'discord.com', 'discordapp.com'];

    /** Champs texte du dossier (ordre du formulaire). */
    private const FIELDS = ['first_name', 'last_name', 'phone', 'birth_date', 'game_uuid', 'rib', 'license_url'];

    private static array $stateCache = [];

    // =========================================================================
    // État d'un compte
    // =========================================================================

    /** Personnage en cours (en attente ou actif) du compte, ou null. */
    public static function currentCharacter(int $accountId): ?array
    {
        return Database::fetch(
            "SELECT * FROM characters
             WHERE account_id = ? AND status IN ('pending','active') AND deleted_at IS NULL
             LIMIT 1",
            [$accountId]
        );
    }

    /** Dernier personnage du compte (tous statuts), ou null. */
    public static function lastCharacter(int $accountId): ?array
    {
        return Database::fetch(
            'SELECT * FROM characters WHERE account_id = ? AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 1',
            [$accountId]
        );
    }

    /** Super-administrateur, ou grade externe valide (staff serveur, développeur). */
    public static function isStaff(array $account): bool
    {
        if ((int) $account['is_superadmin'] === 1) {
            return true;
        }
        if (!empty($account['external_grade_id'])) {
            return (bool) Database::value(
                'SELECT 1 FROM grades WHERE id = ? AND is_external = 1 AND deleted_at IS NULL',
                [(int) $account['external_grade_id']]
            );
        }
        return false;
    }

    /** État du compte vis-à-vis de l'inscription (voir les constantes STATE_*). */
    public static function state(array $account): string
    {
        $id = (int) $account['id'];
        if (isset(self::$stateCache[$id])) {
            return self::$stateCache[$id];
        }

        $current = self::currentCharacter($id);
        if ($current !== null && $current['status'] === 'active') {
            $state = self::STATE_ACTIVE;
        } elseif (self::isStaff($account)) {
            $state = self::STATE_STAFF;
        } elseif ($current !== null) {
            $state = self::STATE_PENDING;
        } else {
            $last  = self::lastCharacter($id);
            $state = match ($last['status'] ?? null) {
                'refused'          => self::STATE_REFUSED,
                'departed', 'dead' => self::STATE_DEPARTED,
                default            => self::STATE_NONE,
            };
        }
        return self::$stateCache[$id] = $state;
    }

    /** Le compte a-t-il accès aux pages du site ? */
    public static function hasAccess(array $account): bool
    {
        return in_array(self::state($account), [self::STATE_ACTIVE, self::STATE_STAFF], true);
    }

    // =========================================================================
    // Créneaux
    // =========================================================================

    /** Créneaux proposés (non supprimés), dans l'ordre des réglages. */
    public static function slots(): array
    {
        return Database::fetchAll(
            'SELECT id, label, start_minute, end_minute FROM slots WHERE deleted_at IS NULL ORDER BY position, start_minute'
        );
    }

    /** Libellés de tous les créneaux, même supprimés (pour l'affichage) : [id => libellé]. */
    public static function slotLabels(): array
    {
        $labels = [];
        foreach (Database::fetchAll('SELECT id, label FROM slots') as $row) {
            $labels[(int) $row['id']] = $row['label'];
        }
        return $labels;
    }

    /** Créneaux en vigueur d'un personnage : [jour (1-7) => slot_id]. */
    public static function currentSlots(int $characterId): array
    {
        return self::currentSlotsFor([$characterId])[$characterId] ?? [];
    }

    /** Créneaux en vigueur de plusieurs personnages : [character_id => [jour => slot_id]]. */
    public static function currentSlotsFor(array $characterIds): array
    {
        $characterIds = array_values(array_unique(array_map('intval', $characterIds)));
        if ($characterIds === []) {
            return [];
        }
        $in   = implode(',', array_fill(0, count($characterIds), '?'));
        $rows = Database::fetchAll(
            "SELECT character_id, weekday, slot_id FROM character_slot_assignments
             WHERE character_id IN ($in) AND valid_to IS NULL",
            $characterIds
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['character_id']][(int) $row['weekday']] = (int) $row['slot_id'];
        }
        return $map;
    }

    // =========================================================================
    // Dossier : valeurs du formulaire et validation
    // =========================================================================

    /** Valeurs de formulaire à partir d'un personnage existant (pré-remplissage). */
    public static function valuesFromCharacter(array $character): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = (string) ($character[$field] ?? '');
        }
        $values['slot'] = self::currentSlots((int) $character['id']);
        return $values;
    }

    /** Valeurs envoyées (pour réafficher le formulaire après une erreur). */
    public static function valuesFromPost(array $post): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = is_string($post[$field] ?? null) ? $post[$field] : '';
        }
        $values['slot'] = [];
        foreach (self::WEEKDAYS as $day => $label) {
            $values['slot'][$day] = (int) ($post['slot'][$day] ?? 0);
        }
        return $values;
    }

    /** Formulaire vide. */
    public static function emptyValues(): array
    {
        return array_fill_keys(self::FIELDS, '') + ['slot' => []];
    }

    /**
     * Vérifie et normalise le dossier envoyé.
     * Renvoie [données propres, liste d'erreurs par champ].
     */
    public static function validate(array $post, int $accountId): array
    {
        $errors = [];
        $str = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';

        // Prénom et nom : lettres, espaces, tirets, apostrophes.
        $data = [];
        foreach (['first_name' => 'Le prénom', 'last_name' => 'Le nom'] as $field => $label) {
            $value = preg_replace('/\s+/u', ' ', $str($field)) ?? '';
            if ($value === '') {
                $errors[$field] = "{$label} est obligatoire.";
            } elseif (!preg_match('/^.{1,64}$/u', $value)) {
                $errors[$field] = "{$label} ne doit pas dépasser 64 caractères.";
            } elseif (!preg_match("/^\\p{L}[\\p{L}\\p{M}'’ .-]*$/u", $value)) {
                $errors[$field] = "{$label} ne doit contenir que des lettres, des espaces, des tirets ou des apostrophes.";
            }
            $data[$field] = $value;
        }

        // Téléphone (numéro en jeu).
        $phone = preg_replace('/\s+/', ' ', $str('phone')) ?? '';
        if ($phone === '') {
            $errors['phone'] = 'Le téléphone est obligatoire.';
        } elseif (!preg_match('/^[0-9+().\s-]{3,32}$/', $phone) || preg_match_all('/\d/', $phone) < 3) {
            $errors['phone'] = 'Numéro de téléphone invalide (chiffres, espaces, tirets, + et parenthèses).';
        }
        $data['phone'] = $phone;

        // Date de naissance.
        $birth = $str('birth_date');
        $date  = DateTimeImmutable::createFromFormat('!Y-m-d', $birth);
        if ($birth === '') {
            $errors['birth_date'] = 'La date de naissance est obligatoire.';
        } elseif ($date === false || $date->format('Y-m-d') !== $birth) {
            $errors['birth_date'] = 'Date de naissance invalide.';
        } elseif ($date > new DateTimeImmutable('today') || (int) $date->format('Y') < 1900) {
            $errors['birth_date'] = 'Date de naissance hors limites.';
        }
        $data['birth_date'] = $birth;

        // UUID (ID Skyfa) : chiffres uniquement. Les espaces collés par erreur sont retirés.
        $uuid = preg_replace('/\s+/', '', $str('game_uuid')) ?? '';
        if ($uuid === '') {
            $errors['game_uuid'] = 'L\'UUID est obligatoire.';
        } elseif (!preg_match('/^\d{1,20}$/', $uuid)) {
            $errors['game_uuid'] = 'L\'UUID ne contient que des chiffres (20 au maximum).';
        } else {
            // Pas deux dossiers en cours avec le même UUID sur deux comptes différents.
            // (Les employés importés depuis Notion, sans compte, seront rattachés à l'étape d'import.)
            $taken = Database::value(
                "SELECT 1 FROM characters
                 WHERE game_uuid = ? AND status IN ('pending','active') AND deleted_at IS NULL
                   AND account_id IS NOT NULL AND account_id <> ?
                 LIMIT 1",
                [$uuid, $accountId]
            );
            if ($taken) {
                $errors['game_uuid'] = 'Cet UUID est déjà utilisé par un autre dossier en cours. Vérifie ton ID Skyfa ; si c\'est bien le tien, préviens la direction.';
            }
        }
        $data['game_uuid'] = $uuid;

        // RIB : chiffres uniquement, longueur libre, stocké comme du texte.
        $rib = preg_replace('/\s+/', '', $str('rib')) ?? '';
        if ($rib === '') {
            $errors['rib'] = 'Le RIB est obligatoire.';
        } elseif (!preg_match('/^\d{1,64}$/', $rib)) {
            $errors['rib'] = 'Le RIB ne contient que des chiffres.';
        }
        $data['rib'] = $rib;

        // Permis : lien direct vers une image hébergée hors de Discord.
        $license = $str('license_url');
        $licenseError = self::checkImageUrl($license);
        if ($license === '') {
            $errors['license_url'] = 'Le lien du permis est obligatoire.';
        } elseif ($licenseError !== null) {
            $errors['license_url'] = $licenseError;
        }
        $data['license_url'] = $license;

        // Un créneau pour chaque jour de la semaine.
        $validSlots = array_map('intval', array_column(self::slots(), 'id'));
        $data['slot'] = [];
        $missing = [];
        foreach (self::WEEKDAYS as $day => $label) {
            $slotId = (int) ($post['slot'][$day] ?? 0);
            if (!in_array($slotId, $validSlots, true)) {
                $missing[] = $label;
            }
            $data['slot'][$day] = $slotId;
        }
        if ($missing !== []) {
            $errors['slot'] = 'Choisis un créneau pour : ' . implode(', ', $missing) . '.';
        }

        return [$data, $errors];
    }

    /**
     * Vérifie un lien d'image (permis, visite médicale).
     * Renvoie null si le lien est correct, sinon le message d'erreur.
     */
    public static function checkImageUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        if (strlen($url) > 500) {
            return 'Le lien est trop long (500 caractères au maximum).';
        }
        $parts = parse_url($url);
        if ($parts === false || !filter_var($url, FILTER_VALIDATE_URL) || empty($parts['host'])) {
            return 'Ce n\'est pas un lien valide.';
        }
        if (strtolower($parts['scheme'] ?? '') !== 'https') {
            return 'Le lien doit commencer par https://.';
        }
        $host = strtolower($parts['host']);
        foreach (self::BLOCKED_IMAGE_HOSTS as $blocked) {
            if ($host === $blocked || str_ends_with($host, '.' . $blocked)) {
                return 'Les liens Discord expirent : héberge l\'image sur un site d\'images (Imgur par exemple).';
            }
        }
        $ext = strtolower(pathinfo($parts['path'] ?? '', PATHINFO_EXTENSION));
        if (!in_array($ext, self::IMAGE_EXTENSIONS, true)) {
            return 'Le lien doit pointer directement vers l\'image et se terminer par .png, .jpg, .jpeg, .webp ou .gif.';
        }
        return null;
    }

    // =========================================================================
    // Dépôt et modification du dossier par le joueur
    // =========================================================================

    /** Crée un dossier en attente. Renvoie l'id du personnage. */
    public static function create(int $accountId, array $data): int
    {
        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        try {
            Database::query(
                "INSERT INTO characters
                    (account_id, first_name, last_name, phone, birth_date, game_uuid, rib, license_url, status, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?)",
                [
                    $accountId, $data['first_name'], $data['last_name'], $data['phone'],
                    $data['birth_date'], $data['game_uuid'], $data['rib'], $data['license_url'], $now,
                ]
            );
            $characterId = Database::lastId();

            foreach ($data['slot'] as $day => $slotId) {
                self::insertSlot($characterId, (int) $day, (int) $slotId, $now, $accountId);
            }

            ActivityLog::record(
                'signup.submit', 'characters', $characterId, null,
                self::logData($data),
                'Dossier d\'inscription déposé : ' . $data['first_name'] . ' ' . $data['last_name']
            );
            $pdo->commit();
            self::$stateCache = [];
            return $characterId;
        } catch (PDOException $e) {
            $pdo->rollBack();
            // Index unique uq_characters_one_current : un seul dossier en cours par compte.
            if (Database::isDuplicate($e)) {
                throw new DomainException('Tu as déjà un dossier en cours.');
            }
            throw $e;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Modifie un dossier encore en attente (par son auteur). */
    public static function update(int $characterId, int $accountId, array $data): void
    {
        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        try {
            $before = Database::fetch(
                "SELECT * FROM characters WHERE id = ? AND account_id = ? AND status = 'pending' AND deleted_at IS NULL FOR UPDATE",
                [$characterId, $accountId]
            );
            if ($before === null) {
                throw new DomainException('Ton dossier vient d\'être traité : il ne peut plus être modifié.');
            }
            $beforeSlots = self::currentSlots($characterId);

            Database::query(
                'UPDATE characters
                 SET first_name = ?, last_name = ?, phone = ?, birth_date = ?, game_uuid = ?, rib = ?, license_url = ?, updated_at = ?
                 WHERE id = ?',
                [
                    $data['first_name'], $data['last_name'], $data['phone'], $data['birth_date'],
                    $data['game_uuid'], $data['rib'], $data['license_url'], $now, $characterId,
                ]
            );

            // Seuls les jours modifiés changent : l'ancienne ligne est close, une nouvelle commence.
            foreach ($data['slot'] as $day => $slotId) {
                if (($beforeSlots[$day] ?? null) === (int) $slotId) {
                    continue;
                }
                Database::query(
                    'UPDATE character_slot_assignments SET valid_to = ? WHERE character_id = ? AND weekday = ? AND valid_to IS NULL',
                    [$now, $characterId, $day]
                );
                self::insertSlot($characterId, (int) $day, (int) $slotId, $now, $accountId);
            }

            $beforeData = [];
            foreach (self::FIELDS as $field) {
                $beforeData[$field] = $before[$field];
            }
            $beforeData['slot'] = $beforeSlots;

            ActivityLog::record(
                'signup.update', 'characters', $characterId,
                self::logData($beforeData), self::logData($data),
                'Dossier d\'inscription modifié : ' . $data['first_name'] . ' ' . $data['last_name']
            );
            $pdo->commit();
            self::$stateCache = [];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function insertSlot(int $characterId, int $day, int $slotId, string $now, ?int $by): void
    {
        Database::query(
            'INSERT INTO character_slot_assignments (character_id, weekday, slot_id, valid_from, created_by)
             VALUES (?, ?, ?, ?, ?)',
            [$characterId, $day, $slotId, $now, $by]
        );
    }

    /** Données du dossier telles qu'enregistrées dans le journal. */
    private static function logData(array $data): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            $out[$field] = $data[$field] ?? null;
        }
        $out['slots'] = $data['slot'] ?? [];
        return $out;
    }

    // =========================================================================
    // Validation par les gradés
    // =========================================================================

    /** Nombre de dossiers en attente. */
    public static function pendingCount(): int
    {
        return (int) Database::value(
            "SELECT COUNT(*) FROM characters WHERE status = 'pending' AND deleted_at IS NULL AND account_id IS NOT NULL"
        );
    }

    /** Dossiers en attente, du plus ancien au plus récent, avec le compte Discord. */
    public static function pending(): array
    {
        return Database::fetchAll(
            "SELECT c.*, a.discord_id, a.discord_username, a.discord_global_name, a.avatar_url
             FROM characters c
             JOIN accounts a ON a.id = c.account_id
             WHERE c.status = 'pending' AND c.deleted_at IS NULL
             ORDER BY c.created_at, c.id"
        );
    }

    /**
     * Anciens personnages d'un compte (même compte Discord), avec leur
     * dernier grade et leur dernière période d'embauche.
     */
    public static function previousCharacters(int $accountId, int $excludeCharacterId): array
    {
        return Database::fetchAll(
            "SELECT c.id, c.first_name, c.last_name, c.status, c.review_note, c.created_at,
                    g.name AS grade_name,
                    ep.hired_at, ep.left_at, ep.departure_reason
             FROM characters c
             LEFT JOIN grades g ON g.id = c.grade_id
             LEFT JOIN employment_periods ep ON ep.id = (
                 SELECT ep2.id FROM employment_periods ep2
                 WHERE ep2.character_id = c.id AND ep2.deleted_at IS NULL
                 ORDER BY ep2.hired_at DESC, ep2.id DESC LIMIT 1
             )
             WHERE c.account_id = ? AND c.id <> ? AND c.deleted_at IS NULL
             ORDER BY c.created_at DESC",
            [$accountId, $excludeCharacterId]
        );
    }

    /** Position hiérarchique du grade interne actif du compte (1 = plus haut), ou null. */
    public static function ownGradePosition(array $account): ?int
    {
        $position = Database::value(
            "SELECT g.position FROM characters c
             JOIN grades g ON g.id = c.grade_id AND g.deleted_at IS NULL
             WHERE c.account_id = ? AND c.status = 'active' AND c.deleted_at IS NULL
             LIMIT 1",
            [(int) $account['id']]
        );
        return $position === null ? null : (int) $position;
    }

    /**
     * Grades qu'un gradé peut attribuer à la validation : les grades internes,
     * sauf ceux placés au-dessus du sien (le super-administrateur peut tout attribuer).
     */
    public static function assignableGrades(array $reviewer): array
    {
        $grades = Database::fetchAll(
            'SELECT g.id, g.name, g.color, g.position, p.name AS pole_name
             FROM grades g
             LEFT JOIN poles p ON p.id = g.pole_id
             WHERE g.is_external = 0 AND g.deleted_at IS NULL
             ORDER BY g.position'
        );
        if ((int) $reviewer['is_superadmin'] === 1) {
            return $grades;
        }
        $own = self::ownGradePosition($reviewer);
        if ($own === null) {
            return $grades; // grade externe ayant reçu la permission : pas de hiérarchie interne
        }
        return array_values(array_filter($grades, fn ($g) => (int) $g['position'] >= $own));
    }

    /** Valide un dossier : grade attribué, période d'embauche ouverte. */
    public static function approve(int $characterId, int $gradeId, array $reviewer): array
    {
        $grade = null;
        foreach (self::assignableGrades($reviewer) as $g) {
            if ((int) $g['id'] === $gradeId) {
                $grade = $g;
                break;
            }
        }
        if ($grade === null) {
            throw new DomainException('Tu ne peux pas attribuer ce grade.');
        }

        $reviewerId = (int) $reviewer['id'];
        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        try {
            $character = self::lockPending($characterId, $reviewer);

            Database::query(
                "UPDATE characters
                 SET status = 'active', grade_id = ?, review_note = NULL, reviewed_by = ?, reviewed_at = ?, updated_at = ?
                 WHERE id = ?",
                [$gradeId, $reviewerId, $now, $now, $characterId]
            );
            Database::query(
                'INSERT INTO employment_periods (character_id, hired_at, hired_by, created_at) VALUES (?, ?, ?, ?)',
                [$characterId, $now, $reviewerId, $now]
            );
            $periodId = Database::lastId();
            Database::query(
                'INSERT INTO character_grade_history (character_id, grade_id, starts_at, changed_by) VALUES (?, ?, ?, ?)',
                [$characterId, $gradeId, $now, $reviewerId]
            );

            ActivityLog::record(
                'signup.approve', 'characters', $characterId,
                ['status' => 'pending', 'grade_id' => null],
                ['status' => 'active', 'grade_id' => $gradeId, 'employment_period_id' => $periodId],
                'Inscription validée : ' . $character['first_name'] . ' ' . $character['last_name'] . ' (' . $grade['name'] . ')'
            );
            $pdo->commit();
            self::$stateCache = [];
            return $character + ['grade_name' => $grade['name']];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Refuse un dossier, avec un motif facultatif montré au joueur. */
    public static function refuse(int $characterId, string $note, array $reviewer): array
    {
        $note = trim($note);
        if (!preg_match('/^.{0,500}$/us', $note)) {
            throw new DomainException('Le motif ne doit pas dépasser 500 caractères.');
        }

        $pdo = Database::pdo();
        $now = now();
        $pdo->beginTransaction();
        try {
            $character = self::lockPending($characterId, $reviewer);

            Database::query(
                "UPDATE characters
                 SET status = 'refused', review_note = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ?
                 WHERE id = ?",
                [$note === '' ? null : $note, (int) $reviewer['id'], $now, $now, $characterId]
            );

            ActivityLog::record(
                'signup.refuse', 'characters', $characterId,
                ['status' => 'pending'],
                ['status' => 'refused', 'review_note' => $note === '' ? null : $note],
                'Inscription refusée : ' . $character['first_name'] . ' ' . $character['last_name'],
                $note === '' ? null : $note
            );
            $pdo->commit();
            self::$stateCache = [];
            return $character;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Verrouille un dossier en attente (dans une transaction ouverte). */
    private static function lockPending(int $characterId, array $reviewer): array
    {
        $character = Database::fetch(
            'SELECT * FROM characters WHERE id = ? AND deleted_at IS NULL FOR UPDATE',
            [$characterId]
        );
        if ($character === null || $character['status'] !== 'pending') {
            throw new DomainException('Ce dossier a déjà été traité par quelqu\'un d\'autre.');
        }
        if ((int) $character['account_id'] === (int) $reviewer['id'] && (int) $reviewer['is_superadmin'] !== 1) {
            throw new DomainException('Tu ne peux pas traiter ton propre dossier.');
        }
        return $character;
    }
}
