<?php
/**
 * Annulation depuis le journal d'activité (cahier des charges, « Fiabilité et
 * retour en arrière ») : tout ce qui est fait sur le site peut être défait par
 * un utilisateur autorisé (log.undo), même après confirmation, sans SQL.
 *
 * Principe
 *   1. Undo::plan($ligne) regarde ce que l'annulation ferait, sans rien
 *      écrire : ce qui va changer (avant → après), les effets en cascade,
 *      ou pourquoi c'est impossible (élément modifié depuis, semaine clôturée…).
 *      La page du journal l'affiche avant de confirmer.
 *   2. Undo::apply() refait le plan (l'état a pu changer) puis l'applique,
 *      marque la ligne comme annulée (undone_at, undone_by) et écrit une ligne
 *      « log.undo » qui pointe vers elle (undo_of_id).
 *
 * Stratégies
 *   - columns : la ligne du journal donne la valeur avant et après de colonnes
 *     d'une table. On vérifie que l'élément n'a pas bougé depuis (valeurs
 *     actuelles = « après »), puis on remet « avant ». La ligne « log.undo »
 *     garde les deux valeurs : annuler l'annulation refait l'action.
 *   - create : création d'un élément → mis à la corbeille (s'il n'est pas utilisé).
 *   - restore : une suppression → on passe par la fonction « restaurer » de la
 *     page concernée (mêmes contrôles qu'au quotidien).
 *   - handler : actions métier (coupure, clôture, départ, grade, créneaux…) →
 *     on appelle la fonction inverse de la page concernée.
 *   - none : impossible ici, avec l'endroit où le faire.
 *
 * Lots (batch_id) : une action en cascade écrit plusieurs lignes. Si le lot a
 * une ligne « principale » (ex. clôture, départ, coupure modifiée), annuler
 * n'importe quelle ligne du lot annule l'action principale. Sinon, les lignes
 * du lot sont annulées une par une, de la plus récente à la plus ancienne.
 *
 * Les fonctions appelées vérifient leurs propres permissions : elles tournent
 * sous Permissions::elevate(), car log.undo suffit à autoriser l'annulation.
 * La hiérarchie (pas d'action sur un grade égal ou supérieur) reste vérifiée.
 */

declare(strict_types=1);

final class Undo
{
    /** Délai pendant lequel l'auteur d'une petite action peut l'annuler lui-même (« Action faite · Annuler »). */
    public const QUICK_SECONDS = 600;

    /** Petites actions annulables par leur auteur, même sans la permission log.undo. */
    public const QUICK_ACTIONS = [
        'warning.create', 'warning.inactivate', 'warning.reactivate', 'warning.delete',
        'commendation.create', 'commendation.delete', 'discipline.dismissal_skip',
        'team.update', 'absence.create', 'absence.delete', 'absence.request', 'absence.approve', 'absence.reject',
        'compta.revenue', 'compta.real_balance', 'compta.real_balance_apply', 'compta.opening_balance', 'compta.salary_inputs', 'compta.contract_paid', 'compta.contract_unpaid',
        'compta.expense_paid', 'compta.expense_unpaid', 'compta.expense_add', 'compta.expense_update', 'compta.expense_delete',
        'compta.week_regime', 'compta.tax_regime_delete',
        'shift.add', 'shift.edit', 'shift.delete', 'shift.force_end',
    ];

    /** Tables que l'annulation générique a le droit de toucher. */
    private const TABLES = [
        'characters', 'accounts', 'weeks', 'week_salaries', 'week_expenses', 'contracts',
        'contract_payments', 'fixed_expenses', 'tax_brackets', 'cap_brackets', 'tax_regimes', 'shifts',
        'justified_absences', 'grades', 'poles', 'salary_levels', 'slots', 'zones',
        'warnings', 'commendations', 'warning_types', 'slot_change_requests',
    ];

    /** Lignes « principales » d'un lot : leur annulation couvre tout le lot. */
    private const BATCH_MAIN = [
        'compta.close', 'compta.cut_update', 'team.departure',
        'grade.delete', 'pole.delete', 'level.delete', 'slot.delete',
    ];

    /** Actions impossibles à annuler ici, avec ce qu'il faut faire à la place. */
    private const NOT_UNDOABLE = [
        'install.first_admin'       => 'L\'installation ne s\'annule pas. Pour changer le super-administrateur, relance l\'assistant d\'installation.',
        'compta.start'              => 'Le démarrage de la compta ne s\'annule pas : corrige le solde de départ ou l\'heure de début depuis la Compta.',
        'compta.week_create'        => 'La semaine suivante est créée par la clôture : annule la clôture (rouvrir la semaine) à la place.',
        'compta.week_opening'       => 'Le compte de début suit le solde final de la semaine précédente : rouvre cette semaine-là à la place.',
        'compta.week_start_follow'  => 'Le début de la semaine suit l\'heure de coupure : modifie la coupure à la place.',
        'compta.reopen'             => 'Pour annuler une réouverture, clôture de nouveau la semaine depuis la Compta (vérification puis clôture).',
        'signup.submit'             => 'Un dossier déposé ne s\'annule pas : refuse-le depuis la page Équipe.',
        'signup.update'             => 'Le joueur modifie lui-même son dossier tant qu\'il est en attente.',
        'shift.resume'              => 'Pour remettre quelqu\'un en pause, il appuie de nouveau sur « Pause » au Garage.',
        'shift.pause_timeout'       => 'Le service s\'est terminé tout seul après la pause. Pour le prolonger, corrige l\'heure de fin depuis le tableau des heures (motif obligatoire).',
        'grade.restore'             => 'Pour annuler la restauration, supprime de nouveau le grade dans les Réglages.',
        'pole.restore'              => 'Pour annuler la restauration, supprime de nouveau le pôle dans les Réglages.',
        'level.restore'             => 'Pour annuler la restauration, supprime de nouveau le niveau dans les Réglages.',
        'slot.restore'              => 'Pour annuler la restauration, supprime de nouveau le créneau dans les Réglages.',
        'zone.restore'              => 'Pour annuler la restauration, supprime de nouveau la zone dans les Réglages.',
        'test.load'                 => 'Les données de test se suppriment d\'un clic depuis la page prévue à cet effet.',
        'test.clear'                => 'Les données de test supprimées se rechargent d\'un clic.',
    ];

    /** Libellés lisibles des colonnes (aperçu avant / après). */
    private const LABELS = [
        'deleted_at' => 'Corbeille', 'status' => 'Statut', 'name' => 'Nom', 'label' => 'Libellé',
        'amount' => 'Montant', 'amount_per_week' => 'Montant par semaine', 'is_paid' => 'Payé',
        'paid_by' => 'Coché par', 'paid_at' => 'Coché le', 'counted_week_id' => 'Semaine comptée',
        'revenue_invoices' => 'CA des factures', 'real_balance' => 'Solde réel en jeu', 'real_balance_reason' => 'Solde réel appliqué (motif)',
        'opening_balance_forced' => 'Compte de début saisi à la main', 'opening_balance_reason' => 'Motif du compte de début',
        'fixed_amount' => 'Prime fixe', 'bonus_amount' => 'Bonus', 'bonus_note' => 'Note du bonus',
        'forced_amount' => 'Montant forcé', 'forced_reason' => 'Motif du montant forcé', 'forced_over_cap' => 'Hors plafond',
        'started_at' => 'Début', 'ended_at' => 'Fin', 'zone_id' => 'Zone', 'grade_id' => 'Grade',
        'pole_id' => 'Pôle', 'salary_level_id' => 'Niveau de plafond', 'color' => 'Couleur',
        'position' => 'Position', 'threshold_min' => 'Seuil', 'rate_percent' => 'Taux (%)',
        'config' => 'Règles (impôts, plafond, formulaire)', 'effective_from' => 'En vigueur à partir du', 'tax_regime_id' => 'Règles fiscales de la semaine',
        'first_name' => 'Prénom', 'last_name' => 'Nom', 'phone' => 'Téléphone', 'birth_date' => 'Date de naissance',
        'game_uuid' => 'UUID', 'rib' => 'RIB', 'license_url' => 'Permis', 'medical_url' => 'Visite médicale',
        'external_grade_id' => 'Grade externe', 'malus_amount' => 'Malus', 'inactivated_at' => 'Passé en inactif le',
        'inactivated_by' => 'Passé en inactif par', 'is_active' => 'Active', 'party_name' => 'Nom',
        'party_type' => 'Type', 'direction' => 'Sens', 'coverage' => 'Couverture', 'start_date' => 'Début',
        'end_date' => 'Fin', 'notes' => 'Notes', 'pay_mode' => 'Rémunération', 'quota_minutes' => 'Quota (min)',
        'base_amount' => 'Base', 'rate_per_hour' => 'Taux par heure en plus', 'subject_to_slot' => 'Soumis au créneau',
        'is_direction' => 'Pôle de direction', 'start_minute' => 'Début (min)', 'end_minute' => 'Fin (min)',
        'zone_type' => 'Type de zone', 'image_url' => 'Photo', 'is_default' => 'Zone d\'arrivée',
        'cut_at' => 'Heure de coupure', 'final_balance' => 'Solde final', 'salaries_paid' => 'Salaires versés',
        'tax_amount' => 'Impôt', 'opening_balance' => 'Compte de début', 'starts_at' => 'Début de la semaine',
        'left_at' => 'Date de départ', 'departure_reason' => 'Motif du départ', 'departure_note' => 'Précisions du départ',
        'pay_last_week' => 'Salaire de la semaine versé', 'employment_period_id' => 'Période d\'embauche', 'period_id' => 'Période d\'embauche',
        'end_reason' => 'Fin du service', 'pause_started' => 'Début de la pause', 'pause_ended' => 'Fin de la pause',
        'slots' => 'Créneaux', 'type' => 'Type', 'week_id' => 'Semaine', 'character_id' => 'Personne', 'active_count' => 'Avertissements actifs',
        'threshold' => 'Seuil', 'values' => 'Plafonds', 'positions' => 'Ordre', 'order' => 'Ordre', 'note' => 'Note',
        'settings_snapshot_kept' => 'Réglages de l\'époque gardés', 'moved' => 'Éléments basculés', 'moved_to' => 'Basculés vers', 'review_note' => 'Motif du refus', 'default_fixed_amount' => 'Prime fixe par défaut',
        'account_id' => 'Compte Discord', 'characters' => 'Fiches créées (n°)', 'names' => 'Employés importés', 'file' => 'Fichier',
        'dossier_id' => 'Dossier d\'inscription rattaché (n°)', 'slot_assignment_ids' => 'Créneaux repris du dossier (n°)',
    ];

    private static array $columnCache = [];

    // =========================================================================
    // Lecture du journal
    // =========================================================================

    private const SELECT = "
        SELECT l.*, COALESCE(NULLIF(a.discord_global_name, ''), a.discord_username) AS author_name, a.avatar_url,
               COALESCE(NULLIF(u.discord_global_name, ''), u.discord_username) AS undone_by_name
        FROM activity_log l
        LEFT JOIN accounts a ON a.id = l.account_id
        LEFT JOIN accounts u ON u.id = l.undone_by";

    public static function entry(int $id): ?array
    {
        $row = Database::fetch(self::SELECT . ' WHERE l.id = ?', [$id]);
        return $row === null ? null : self::decode($row);
    }

    private static function decode(array $row): array
    {
        $row['before'] = $row['before_data'] === null ? null : json_decode((string) $row['before_data'], true);
        $row['after'] = $row['after_data'] === null ? null : json_decode((string) $row['after_data'], true);
        return $row;
    }

    /** Familles d'actions pour le filtre du journal : préfixe => libellé. */
    public const FAMILIES = [
        'shift'        => 'Pointages',
        'garage'       => 'Garage',
        'zone'         => 'Zones et stands',
        'team'         => 'Équipe (fiches, départs, grades)',
        'signup'       => 'Inscriptions',
        'slot'         => 'Créneaux',
        'absence'      => 'Absences justifiées',
        'warning'      => 'Avertissements',
        'commendation' => 'Félicitations',
        'compta'       => 'Compta',
        'grade'        => 'Grades et permissions',
        'pole'         => 'Pôles',
        'level'        => 'Niveaux de plafond',
        'settings'     => 'Réglages généraux',
        'trash'        => 'Corbeille',
        'log'          => 'Annulations',
    ];

    /**
     * Lignes du journal, filtrées et paginées.
     * $f : q (texte), family (préfixe), author (account id), from / to (AAAA-MM-JJ), state (''|active|undone).
     * Renvoie [lignes, total].
     */
    public static function search(array $f, int $page, int $perPage = 50): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(l.summary ILIKE ? OR l.reason ILIKE ? OR l.action ILIKE ?)';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $f['q']) . '%';
            array_push($params, $like, $like, $like);
        }
        if (($f['family'] ?? '') !== '' && isset(self::FAMILIES[$f['family']])) {
            if ($f['family'] === 'slot') {
                $where[] = "(l.action LIKE 'slot.%' OR l.action LIKE 'slot\\_request.%')";
            } elseif ($f['family'] === 'warning') {
                $where[] = "(l.action LIKE 'warning.%' OR l.action LIKE 'warning\\_type.%' OR l.action LIKE 'discipline.%')";
            } elseif ($f['family'] === 'grade') {
                $where[] = "(l.action LIKE 'grade.%' OR l.action LIKE 'character.%' OR l.action LIKE 'account.%')";
            } else {
                $where[] = 'l.action LIKE ?';
                $params[] = $f['family'] . '.%';
            }
        }
        if ((int) ($f['author'] ?? 0) > 0) {
            $where[] = 'l.account_id = ?';
            $params[] = (int) $f['author'];
        } elseif (($f['author'] ?? '') === 'site') {
            $where[] = 'l.account_id IS NULL';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['from'] ?? ''))) {
            $where[] = 'l.created_at >= ?';
            $params[] = $f['from'] . ' 00:00:00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['to'] ?? ''))) {
            $where[] = 'l.created_at <= ?';
            $params[] = $f['to'] . ' 23:59:59';
        }
        if (($f['state'] ?? '') === 'undone') {
            $where[] = 'l.undone_at IS NOT NULL';
        } elseif (($f['state'] ?? '') === 'active') {
            $where[] = 'l.undone_at IS NULL';
        }
        $sqlWhere = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM activity_log l WHERE $sqlWhere", $params);
        $offset = max(0, ($page - 1) * $perPage);
        $rows = Database::fetchAll(self::SELECT . " WHERE $sqlWhere ORDER BY l.id DESC LIMIT $perPage OFFSET $offset", $params);
        return [array_map([self::class, 'decode'], $rows), $total];
    }

    /** Comptes qui apparaissent dans le journal (filtre « auteur »). */
    public static function authors(): array
    {
        return Database::fetchAll(
            "SELECT a.id, COALESCE(NULLIF(a.discord_global_name, ''), a.discord_username) AS name
             FROM accounts a WHERE EXISTS (SELECT 1 FROM activity_log l WHERE l.account_id = a.id)
             ORDER BY name"
        );
    }

    /** Autres lignes du même lot. */
    public static function batchLines(array $row): array
    {
        if ($row['batch_id'] === null) {
            return [$row];
        }
        $rows = Database::fetchAll(self::SELECT . ' WHERE l.batch_id = ? ORDER BY l.id', [$row['batch_id']]);
        return array_map([self::class, 'decode'], $rows);
    }

    // =========================================================================
    // Droits
    // =========================================================================

    /** Le compte connecté peut-il annuler cette ligne ? */
    public static function canUndo(array $row): bool
    {
        if (Permissions::can('log.undo')) {
            return true;
        }
        return self::isQuick($row);
    }

    /** Petite action de l'utilisateur lui-même, encore dans le délai. */
    public static function isQuick(array $row): bool
    {
        return $row['account_id'] !== null
            && (int) $row['account_id'] === Auth::id()
            && in_array($row['action'], self::QUICK_ACTIONS, true)
            && strtotime((string) $row['created_at']) >= time() - self::QUICK_SECONDS;
    }

    // =========================================================================
    // Plan
    // =========================================================================

    /**
     * Ce que ferait l'annulation.
     * ['ok' => bool, 'why' => texte si impossible, 'main' => ligne réellement annulée,
     *  'lines' => [ids marqués annulés], 'changes' => [[élément, champ, avant, après]],
     *  'notes' => [textes : cascade, limites], 'steps' => [callable]]
     */
    public static function plan(array $row): array
    {
        if ($row['undone_at'] !== null) {
            return self::no('Cette action a déjà été annulée le ' . fmt_datetime($row['undone_at']) . ($row['undone_by_name'] ? ' par ' . $row['undone_by_name'] : '') . '.');
        }

        // Lot : ligne principale ?
        $lines = self::batchLines($row);
        if (count($lines) > 1) {
            $active = array_values(array_filter($lines, fn ($l) => $l['undone_at'] === null));
            foreach ($active as $l) {
                if (in_array($l['action'], self::BATCH_MAIN, true)) {
                    $plan = self::planOne($l);
                    $plan['lines'] = array_map(fn ($x) => (int) $x['id'], $active);
                    if ((int) $l['id'] !== (int) $row['id']) {
                        array_unshift($plan['notes'], 'Cette ligne fait partie d\'une action en plusieurs étapes : c\'est l\'action « ' . ($l['summary'] ?? $l['action']) . ' » qui sera annulée en entier.');
                    }
                    return $plan;
                }
            }
            // Pas de ligne principale : on annule chaque ligne, la plus récente d'abord.
            $merged = ['ok' => true, 'why' => null, 'main' => $row, 'lines' => [], 'changes' => [], 'notes' => [], 'steps' => []];
            $merged['notes'][] = 'Cette action a modifié ' . count($active) . ' éléments en une fois : tout est annulé ensemble.';
            foreach (array_reverse($active) as $l) {
                $p = self::planOne($l);
                if (!$p['ok']) {
                    return self::no('Une partie de cette action ne peut pas être annulée (« ' . ($l['summary'] ?? $l['action']) . ' ») : ' . $p['why']);
                }
                $merged['lines'][] = (int) $l['id'];
                $merged['changes'] = array_merge($merged['changes'], $p['changes']);
                $merged['notes'] = array_merge($merged['notes'], $p['notes']);
                $merged['steps'] = array_merge($merged['steps'], $p['steps']);
            }
            return $merged;
        }

        $plan = self::planOne($row);
        $plan['lines'] = [(int) $row['id']];
        return $plan;
    }

    private static function no(string $why): array
    {
        return ['ok' => false, 'why' => $why, 'main' => null, 'lines' => [], 'changes' => [], 'notes' => [], 'steps' => []];
    }

    private static function yes(array $row, array $changes, array $notes, callable ...$steps): array
    {
        return ['ok' => true, 'why' => null, 'main' => $row, 'lines' => [(int) $row['id']], 'changes' => $changes, 'notes' => $notes, 'steps' => $steps];
    }

    /** Plan d'une seule ligne. */
    private static function planOne(array $row): array
    {
        $action = (string) $row['action'];
        if (isset(self::NOT_UNDOABLE[$action])) {
            return self::no(self::NOT_UNDOABLE[$action]);
        }
        if ($action === 'log.undo' && ($row['entity_type'] === null || $row['before'] === null)) {
            return self::no('Pour revenir sur cette annulation, annule plutôt la ligne qu\'elle a produite (juste au-dessus dans le journal).');
        }

        $handler = self::handler($row);
        if ($handler !== null) {
            return $handler;
        }

        $table = (string) ($row['entity_type'] ?? '');
        if ($table === 'settings') {
            return self::planSettings($row);
        }
        if (!in_array($table, self::TABLES, true) || $row['entity_id'] === null) {
            return self::no('Cette action ne peut pas être annulée automatiquement. Refais la modification inverse à la main, depuis la page concernée.');
        }
        $before = is_array($row['before']) ? $row['before'] : null;
        $after = is_array($row['after']) ? $row['after'] : [];

        if ($before === null) {
            return self::planCreate($row, $table);
        }
        // Suppression → restauration par la page concernée.
        if (array_key_exists('deleted_at', $before) && $before['deleted_at'] === null && array_key_exists('deleted_at', $after) && $after['deleted_at'] !== null) {
            return self::planRestore($row, $table);
        }
        return self::planColumns($row, $table);
    }

    // =========================================================================
    // Stratégie « columns »
    // =========================================================================

    private static function columns(string $table): array
    {
        if (!isset(self::$columnCache[$table])) {
            $cols = [];
            foreach (Database::fetchAll(
                'SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?',
                [$table]
            ) as $c) {
                $cols[$c['column_name']] = true;
            }
            unset($cols['id'], $cols['created_at'], $cols['current_account_id'], $cols['active_threshold']);
            self::$columnCache[$table] = $cols;
        }
        return self::$columnCache[$table];
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }
        if (is_bool($a)) {
            $a = (int) $a;
        }
        if (is_bool($b)) {
            $b = (int) $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        return (string) $a === (string) $b;
    }

    private static function planColumns(array $row, string $table, ?array $restoreOverride = null): array
    {
        $cols = self::columns($table);
        $restore = array_intersect_key($restoreOverride ?? $row['before'], $cols);
        $check = array_intersect_key(is_array($row['after']) ? $row['after'] : [], $cols);
        if ($restore === []) {
            return self::no('Cette action ne peut pas être annulée automatiquement. Refais la modification inverse à la main, depuis la page concernée.');
        }
        $id = (int) $row['entity_id'];
        $current = Database::fetch("SELECT * FROM \"$table\" WHERE id = ?", [$id]);
        if ($current === null) {
            return self::no('L\'élément concerné n\'existe plus.');
        }
        foreach ($check as $k => $v) {
            if (!self::same($current[$k] ?? null, $v)) {
                return self::no('L\'élément a été modifié depuis (' . self::label($k) . ' : ' . self::show($table, $k, $current[$k] ?? null)
                    . ' au lieu de ' . self::show($table, $k, $v) . '). Annule d\'abord les actions plus récentes sur cet élément.');
            }
        }

        // Remettre un service en cours : fin, motif et auteur de la fin effacés ensemble.
        if ($table === 'shifts' && array_key_exists('ended_at', $restore) && $restore['ended_at'] === null) {
            $restore['end_reason'] = null;
            $restore['ended_by'] = null;
            $why = self::canReopenShift($current);
            if ($why !== null) {
                return self::no($why);
            }
        }
        $why = self::guard($table, $current, $restore);
        if ($why !== null) {
            return self::no($why);
        }

        $changes = [];
        $currentValues = [];
        foreach ($restore as $k => $v) {
            $currentValues[$k] = $current[$k] ?? null;
            if (!self::same($current[$k] ?? null, $v)) {
                $changes[] = [self::entityName($table, $current), self::label($k), self::show($table, $k, $current[$k] ?? null), self::show($table, $k, $v)];
            }
        }
        $notes = self::notesFor($table, $restore, $current);

        $step = function () use ($table, $id, $restore, $cols): void {
            $sets = [];
            $params = [];
            foreach ($restore as $k => $v) {
                $sets[] = "\"$k\" = ?";
                $params[] = is_bool($v) ? (int) $v : $v;
            }
            if (isset($cols['updated_at']) && !array_key_exists('updated_at', $restore)) {
                $sets[] = 'updated_at = ?';
                $params[] = now();
            }
            $params[] = $id;
            try {
                Database::query("UPDATE \"$table\" SET " . implode(', ', $sets) . ' WHERE id = ?', $params);
            } catch (PDOException $e) {
                if (Database::isDuplicate($e)) {
                    throw new DomainException('Impossible : un autre élément occupe déjà cette valeur (ex. même seuil, autre personnage en cours pour ce joueur).');
                }
                throw $e;
            }
            self::after($table, $id);
        };
        $plan = self::yes($row, $changes, $notes, $step);
        $plan['redo'] = [$table, $id, $currentValues, $restore];
        return $plan;
    }

    /** Peut-on remettre ce service « en cours » ? */
    private static function canReopenShift(array $shift): ?string
    {
        if ($shift['deleted_at'] !== null) {
            return 'Ce pointage est à la corbeille.';
        }
        $open = Database::fetch(
            'SELECT id FROM shifts WHERE character_id = ? AND ended_at IS NULL AND deleted_at IS NULL AND id <> ?',
            [(int) $shift['character_id'], (int) $shift['id']]
        );
        if ($open !== null) {
            return 'La personne est de nouveau en service depuis : termine d\'abord ce service-là.';
        }
        $later = Database::fetch(
            'SELECT started_at FROM shifts WHERE character_id = ? AND deleted_at IS NULL AND id <> ? AND started_at >= ? ORDER BY started_at LIMIT 1',
            [(int) $shift['character_id'], (int) $shift['id'], (string) $shift['started_at']]
        );
        if ($later !== null) {
            return 'Un autre pointage a commencé après celui-ci (' . fmt_datetime($later['started_at']) . ') : remettre ce service en cours le ferait chevaucher. Corrige plutôt l\'heure de fin depuis le tableau des heures.';
        }
        $person = Database::fetch("SELECT status FROM characters WHERE id = ?", [(int) $shift['character_id']]);
        if ($person === null || $person['status'] !== 'active') {
            return 'La personne n\'est plus employée : son service ne peut pas être remis en cours.';
        }
        return null;
    }

    /** Contrôles communs : semaine clôturée, pointage figé… Renvoie un texte si c'est bloqué. */
    private static function guard(string $table, array $current, array $restore = []): ?string
    {
        $weekIds = [];
        switch ($table) {
            case 'weeks':
                $weekIds[] = (int) $current['id'];
                break;
            case 'week_salaries':
            case 'week_expenses':
                $weekIds[] = (int) $current['week_id'];
                break;
            case 'warnings':
                if ((int) $current['malus_amount'] !== 0 && $current['week_id'] !== null) {
                    $weekIds[] = (int) $current['week_id'];
                }
                break;
            case 'commendations':
                if ((int) $current['bonus_amount'] !== 0 && $current['week_id'] !== null) {
                    $weekIds[] = (int) $current['week_id'];
                }
                break;
            case 'contract_payments':
                foreach ([$current['counted_week_id'] ?? null, $restore['counted_week_id'] ?? null] as $w) {
                    if ($w !== null) {
                        $weekIds[] = (int) $w;
                    }
                }
                break;
            case 'shifts':
                foreach ([$current['started_at'], $current['ended_at'], $restore['started_at'] ?? null, $restore['ended_at'] ?? null] as $dt) {
                    if ($dt !== null && Garage::isLocked((string) $dt)) {
                        return 'Ce pointage est dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.';
                    }
                }
                break;
            case 'justified_absences':
                if (Garage::isLocked($current['day'] . ' 12:00:00')) {
                    return 'Ce jour est dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.';
                }
                break;
        }
        foreach (array_unique($weekIds) as $wid) {
            $week = Compta::week($wid);
            if ($week === null) {
                continue;
            }
            if ($week['status'] === 'closed') {
                return 'La semaine ' . Compta::shortLabel($week) . ' est clôturée : tout y est figé. Rouvre-la d\'abord dans la Compta.';
            }
            if ($week['status'] === 'verifying') {
                return 'La semaine ' . Compta::shortLabel($week) . ' est en vérification : reviens d\'abord à la saisie dans la Compta.';
            }
        }
        return null;
    }

    /** Après une écriture générique : caches et semaines à rafraîchir. */
    private static function after(string $table, int $id): void
    {
        $weekId = match ($table) {
            'weeks'             => $id,
            'week_salaries', 'week_expenses', 'warnings', 'commendations'
                                => (int) (Database::value("SELECT week_id FROM \"$table\" WHERE id = ?", [$id]) ?? 0),
            'contract_payments' => (int) (Database::value('SELECT COALESCE(counted_week_id, due_week_id) FROM contract_payments WHERE id = ?', [$id]) ?? 0),
            default             => 0,
        };
        if ($weekId > 0) {
            Database::query('UPDATE weeks SET updated_at = ? WHERE id = ?', [now(), $weekId]);
        }
        Compta::forget();
        Permissions::forget();
    }

    private static function notesFor(string $table, array $restore, array $current): array
    {
        $notes = [];
        if ($table === 'shifts' && array_key_exists('ended_at', $restore) && $restore['ended_at'] === null) {
            $notes[] = 'Le service redevient « en cours » depuis le ' . fmt_datetime($current['started_at']) . ' : il comptera jusqu\'à la prochaine fin de service.';
        }
        if ($table === 'shifts' && (array_key_exists('started_at', $restore) || array_key_exists('ended_at', $restore))) {
            $notes[] = 'Le tableau des heures et la compta de la semaine se recalculent tout seuls.';
        }
        if (in_array($table, ['weeks', 'week_salaries', 'week_expenses', 'contract_payments'], true)) {
            $notes[] = 'Les totaux de la semaine se recalculent tout seuls.';
        }
        return $notes;
    }

    // =========================================================================
    // Stratégie « create » : une création part à la corbeille
    // =========================================================================

    private static function planCreate(array $row, string $table): array
    {
        $cols = self::columns($table);
        if (!isset($cols['deleted_at'])) {
            return self::no('Cette création ne peut pas être annulée automatiquement.');
        }
        $id = (int) $row['entity_id'];
        $current = Database::fetch("SELECT * FROM \"$table\" WHERE id = ?", [$id]);
        if ($current === null) {
            return self::no('L\'élément concerné n\'existe plus.');
        }
        if ($current['deleted_at'] !== null) {
            return self::no('L\'élément est déjà à la corbeille (depuis le ' . fmt_datetime($current['deleted_at']) . ').');
        }
        $why = self::guard($table, $current) ?? self::inUse($table, $current);
        if ($why !== null) {
            return self::no($why);
        }
        $name = self::entityName($table, $current);
        $notes = ['L\'élément part à la corbeille : il reste restaurable.'];
        if ($table === 'shifts') {
            $notes[] = 'Les heures de ce pointage ne comptent plus (tableau des heures et compta).';
        }
        if ($table === 'warnings' && (int) $current['malus_amount'] > 0) {
            $notes[] = 'Son malus de ' . fmt_amount((int) $current['malus_amount']) . ' est retiré de la semaine.';
        }
        if ($table === 'commendations' && (int) $current['bonus_amount'] > 0) {
            $notes[] = 'Sa prime de ' . fmt_amount((int) $current['bonus_amount']) . ' est retirée de la semaine.';
        }
        $step = function () use ($table, $id, $cols): void {
            $now = now();
            Database::query("UPDATE \"$table\" SET deleted_at = ?" . (isset($cols['updated_at']) ? ', updated_at = ?' : '') . ' WHERE id = ?',
                isset($cols['updated_at']) ? [$now, $now, $id] : [$now, $id]);
            if ($table === 'shifts') {
                Database::query('UPDATE shift_pauses SET deleted_at = ? WHERE shift_id = ? AND deleted_at IS NULL', [$now, $id]);
            }
            self::after($table, $id);
        };
        $plan = self::yes($row, [[$name, 'Corbeille', 'non', 'oui']], $notes, $step);
        $plan['redo'] = [$table, $id, ['deleted_at' => null], ['deleted_at' => '@now']];
        return $plan;
    }

    /** L'élément est-il encore utilisé (on ne le met pas à la corbeille en cachette) ? */
    private static function inUse(string $table, array $row): ?string
    {
        $id = (int) $row['id'];
        switch ($table) {
            case 'grades':
                $n = (int) Database::value("SELECT COUNT(*) FROM characters WHERE grade_id = ? AND status IN ('pending','active') AND deleted_at IS NULL", [$id])
                   + (int) Database::value('SELECT COUNT(*) FROM accounts WHERE external_grade_id = ?', [$id]);
                return $n > 0 ? 'Ce grade a ' . $n . ' membre' . ($n > 1 ? 's' : '') . ' : supprime-le depuis les Réglages, qui demandent vers quel grade les basculer.' : null;
            case 'poles':
                $n = (int) Database::value('SELECT COUNT(*) FROM grades WHERE pole_id = ? AND deleted_at IS NULL', [$id]);
                return $n > 0 ? 'Ce pôle contient ' . $n . ' grade' . ($n > 1 ? 's' : '') . ' : supprime-le depuis les Réglages.' : null;
            case 'salary_levels':
                $n = (int) Database::value('SELECT COUNT(*) FROM grades WHERE salary_level_id = ? AND deleted_at IS NULL', [$id]);
                return $n > 0 ? 'Ce niveau est utilisé par ' . $n . ' grade' . ($n > 1 ? 's' : '') . ' : supprime-le depuis les Réglages.' : null;
            case 'slots':
                $n = (int) Database::value('SELECT COUNT(DISTINCT character_id) FROM character_slot_assignments WHERE slot_id = ? AND valid_to IS NULL', [$id]);
                return $n > 0 ? 'Ce créneau est attribué à ' . $n . ' personne' . ($n > 1 ? 's' : '') . ' : supprime-le depuis les Réglages, qui demandent un créneau de remplacement.' : null;
            case 'zones':
                if ((int) $row['is_default'] === 1) {
                    return 'C\'est la zone d\'arrivée : choisis-en une autre dans les Réglages avant de la supprimer.';
                }
                $n = (int) Database::value('SELECT COUNT(*) FROM shifts WHERE zone_id = ? AND ended_at IS NULL AND deleted_at IS NULL', [$id]);
                return $n > 0 ? $n . ' personne' . ($n > 1 ? 's sont' : ' est') . ' dans cette zone : supprime-la depuis les Réglages.' : null;
            case 'shifts':
                return null;
        }
        return null;
    }

    // =========================================================================
    // Stratégie « restore » : une suppression est annulée par la page concernée
    // =========================================================================

    private static function planRestore(array $row, string $table): array
    {
        $id = (int) $row['entity_id'];
        $current = Database::fetch("SELECT * FROM \"$table\" WHERE id = ?", [$id]);
        if ($current === null) {
            return self::no('L\'élément concerné n\'existe plus.');
        }
        if ($current['deleted_at'] === null) {
            return self::no('L\'élément n\'est plus à la corbeille : il a déjà été restauré.');
        }
        $why = self::guard($table, $current);
        if ($why !== null) {
            return self::no($why);
        }
        $name = self::entityName($table, $current);
        $notes = [];
        $after = is_array($row['after']) ? $row['after'] : [];
        if (!empty($after['moved']) || !empty($after['grades']) || !empty($after['shifts_in_zone'])) {
            $notes[] = 'Ce qui avait été basculé ailleurs au moment de la suppression (membres, grades, créneaux, personnes en service) y reste : déplace-le à la main si besoin.';
        }
        $step = Trash::restorer($table, $id);
        if ($step === null) {
            return self::no('Cet élément se restaure depuis la corbeille.');
        }
        return self::yes($row, [[$name, 'Corbeille', 'oui', 'non (restauré)']], $notes, $step);
    }

    // =========================================================================
    // Réglages (table settings)
    // =========================================================================

    private static function planSettings(array $row): array
    {
        $before = is_array($row['before']) ? $row['before'] : [];
        $after = is_array($row['after']) ? $row['after'] : [];
        if ($before === []) {
            return self::no('Cette action ne peut pas être annulée automatiquement.');
        }
        $changes = [];
        foreach ($before as $key => $value) {
            $now = Settings::get((string) $key);
            if (array_key_exists($key, $after) && !self::same($now, $after[$key])) {
                return self::no('Ce réglage a été modifié depuis : annule d\'abord les changements plus récents.');
            }
            $changes[] = ['Réglages', self::settingLabel((string) $key), self::showSetting($now), self::showSetting($value)];
        }
        $step = function () use ($before): void {
            foreach ($before as $key => $value) {
                Settings::set((string) $key, $value === null ? null : (string) (is_bool($value) ? (int) $value : $value), Auth::id());
            }
        };
        $plan = self::yes($row, $changes, [], $step);
        $plan['redo_settings'] = [$after, $before];
        return $plan;
    }

    private static function settingLabel(string $key): string
    {
        return [
            'radio_frequency'               => 'Fréquence radio',
            'pause_timeout_minutes'         => 'Délai de pause (min)',
            'daily_quota_minutes'           => 'Quota journalier (min)',
            'quota_malus_enabled'           => 'Malus pour quota raté',
            'quota_malus_amount'            => 'Montant du malus de quota',
            'departure_fired_pay_week'      => 'Licenciement : salaire de la semaine versé',
            'departure_resigned_pay_week'   => 'Démission : salaire de la semaine versé',
            'warning_inactive_after_days'   => 'Avertissement : inactif proposé après (jours)',
            'warning_dismissal_threshold'   => 'Licenciement proposé à partir de (avertissements)',
            'garage_poll_seconds'           => 'Rafraîchissement du Garage (s)',
            'garage_direction_to_high_rank' => 'Direction vers « Haut gradé »',
            'logo_light_url'                => 'Logo (jour)',
            'logo_dark_url'                 => 'Logo (nuit)',
        ][$key] ?? $key;
    }

    private static function showSetting(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        return (string) (is_bool($v) ? (int) $v : $v);
    }

    // =========================================================================
    // Actions métier
    // =========================================================================

    /** Plan d'une action qui a une fonction inverse dédiée, ou null. */
    private static function handler(array $row): ?array
    {
        $a = (string) $row['action'];
        $id = $row['entity_id'] === null ? 0 : (int) $row['entity_id'];
        $before = is_array($row['before']) ? $row['before'] : [];
        $after = is_array($row['after']) ? $row['after'] : [];
        $reason = 'Annulation depuis le journal';

        switch ($a) {
            // --- Compta : étapes de la semaine -------------------------------
            case 'compta.cut':
                $week = Compta::week($id);
                if ($week === null || $week['status'] !== 'cut') {
                    return self::no('La semaine n\'est plus à l\'étape « coupée » : annule d\'abord les étapes suivantes.');
                }
                return self::yes($row, [['Semaine ' . Compta::shortLabel($week), 'Étape', 'coupée', 'ouverte']],
                    ['La semaine redevient ouverte et compte de nouveau les heures jusqu\'à maintenant. Les saisies (CA, primes, bonus…) restent.'],
                    fn () => Compta::cancelCut(Auth::account(), $id));

            case 'compta.cut_cancel':
                $week = Compta::week($id);
                if ($week === null || $week['status'] !== 'open' || empty($before['cut_at'])) {
                    return self::no('La semaine n\'est plus ouverte : rien à remettre.');
                }
                return self::yes($row, [['Semaine ' . Compta::shortLabel($week), 'Heure de coupure', '—', fmt_datetime($before['cut_at'])]],
                    ['La semaine est de nouveau coupée à cette heure : les heures pointées après comptent pour la semaine suivante.'],
                    fn () => Compta::cut(Auth::account(), $id, str_replace(' ', 'T', (string) $before['cut_at'])));

            case 'compta.cut_update':
                $week = Compta::week($id);
                if ($week === null || $week['status'] !== 'cut' || (string) $week['cut_at'] !== (string) ($after['cut_at'] ?? '')) {
                    return self::no('L\'heure de coupure a changé depuis, ou la semaine n\'est plus à l\'étape « coupée ».');
                }
                return self::yes($row, [['Semaine ' . Compta::shortLabel($week), 'Heure de coupure', fmt_datetime($week['cut_at']), fmt_datetime($before['cut_at'] ?? null)]],
                    ['Le début de la semaine suivante suit la coupure, s\'il y en a une.'],
                    fn () => Compta::updateCut(Auth::account(), $id, str_replace(' ', 'T', (string) $before['cut_at'])));

            case 'compta.verify':
                $week = Compta::week($id);
                if ($week === null || $week['status'] !== 'verifying') {
                    return self::no('La semaine n\'est plus en vérification.');
                }
                return self::yes($row, [['Semaine ' . Compta::shortLabel($week), 'Étape', 'vérification', 'coupée (saisie)']], [],
                    fn () => Compta::backToCut(Auth::account(), $id));

            case 'compta.verify_back':
                $week = Compta::week($id);
                if ($week === null || $week['status'] !== 'cut') {
                    return self::no('La semaine n\'est plus à l\'étape « coupée ».');
                }
                return self::yes($row, [['Semaine ' . Compta::shortLabel($week), 'Étape', 'coupée (saisie)', 'vérification']], [],
                    fn () => Compta::startVerify(Auth::account(), $id));

            case 'compta.close':
                $week = Compta::week($id);
                if ($week === null) {
                    return self::no('Semaine introuvable.');
                }
                $blocker = Compta::reopenBlocker($week);
                if ($blocker !== null) {
                    return self::no($blocker);
                }
                return self::yes($row, [['Semaine ' . Compta::shortLabel($week), 'Étape', 'clôturée', 'coupée (rouverte)']],
                    array_merge(['Annuler une clôture = rouvrir la semaine. Voici ce qui va changer :'], Compta::reopenPreview($week)),
                    fn () => Compta::reopen(Auth::account(), $id, false, self::reasonText()));

            case 'compta.cap_bracket_edit':
                if (!isset($before['threshold_min'])) {
                    return self::no('Données insuffisantes pour annuler ce changement.');
                }
                $current = Database::fetch('SELECT * FROM cap_brackets WHERE id = ? AND deleted_at IS NULL', [$id]);
                if ($current === null) {
                    return self::no('Ce palier n\'existe plus ou est à la corbeille.');
                }
                if ((int) $current['threshold_min'] !== (int) ($after['threshold_min'] ?? -1)) {
                    return self::no('Ce palier a été modifié depuis : annule d\'abord les changements plus récents.');
                }
                $post = ['threshold_min' => (string) $before['threshold_min'], 'cap' => []];
                foreach ((array) ($before['values'] ?? []) as $lid => $v) {
                    $post['cap'][(int) $lid] = $v === null ? '' : (string) $v;
                }
                return self::yes($row, [['Palier de plafond', 'Seuil et plafonds', 'dès ' . fmt_amount((int) $current['threshold_min']), 'dès ' . fmt_amount((int) $before['threshold_min']) . ' (plafonds d\'avant)']],
                    ['Les semaines déjà clôturées gardent leurs paliers de l\'époque.'],
                    fn () => Compta::saveCapBracket(Auth::account(), $id, $post));

            // --- Équipe ------------------------------------------------------
            case 'team.grade':
            case 'character.grade_change':
                $oldGrade = (int) ($before['grade_id'] ?? 0);
                $person = Team::find($id);
                if ($person === null || $person['status'] !== 'active') {
                    return self::no('La personne n\'est plus un employé actif.');
                }
                if ((int) $person['grade_id'] !== (int) ($after['grade_id'] ?? 0)) {
                    return self::no('Le grade a changé depuis : annule d\'abord les changements plus récents.');
                }
                $grade = Organization::grade($oldGrade);
                if ($grade === null) {
                    return self::no('L\'ancien grade a été supprimé : restaure-le d\'abord depuis la corbeille.');
                }
                return self::yes($row, [[Team::fullName($person), 'Grade', (string) $person['grade_name'], $grade['name']]],
                    ['Le changement est daté de maintenant dans l\'historique des grades.'],
                    fn () => Team::changeGrade(Auth::account(), $id, $oldGrade, self::reasonText()));

            case 'team.departure':
                $person = Team::find($id);
                if ($person === null || !in_array($person['status'], ['departed', 'dead'], true)) {
                    return self::no('Ce départ a déjà été annulé ou la personne a été réembauchée.');
                }
                if ((int) $person['period_id'] !== (int) ($after['employment_period_id'] ?? 0)) {
                    return self::no('Une autre période d\'embauche a commencé depuis : ce départ ne peut plus être annulé.');
                }
                $blocker = Team::reinstateBlocker($person);
                if ($blocker !== null) {
                    return self::no($blocker);
                }
                return self::yes($row, [[Team::fullName($person), 'Statut', Team::STATUS_LABELS[$person['status']] ?? $person['status'], 'Actif']],
                    ['La période d\'embauche du ' . fmt_date($person['hired_at']) . ' reprend, avec le grade ' . ($person['grade_name'] ?? '—') . '.', 'Le service terminé au moment du départ n\'est pas rouvert.'],
                    fn () => Team::cancelDeparture(Auth::account(), $id, self::reasonText()));

            case 'team.departure_cancel':
                return self::planRedepart($row, $id, $before);

            case 'team.rehire':
            case 'signup.approve':
                return self::planUnhire($row, $id, $before, $after);

            // --- Import Notion -----------------------------------------------
            case 'import.notion':
                [$trash, $kept] = NotionImport::undoImportPlan($after);
                if ($trash === []) {
                    return self::no($kept !== []
                        ? 'Tous les employés de cet import sont déjà rattachés à un compte Discord : retire-les un par un depuis la page Équipe (déclarer un départ) si besoin.'
                        : 'Les employés de cet import sont déjà à la corbeille.');
                }
                $changes = array_map(fn ($c) => [trim($c['first_name'] . ' ' . $c['last_name']), 'Corbeille', 'non', 'oui'], $trash);
                $notes = ['Les fiches importées partent à la corbeille : elles se restaurent une par une depuis la corbeille.'];
                if ($kept !== []) {
                    $notes[] = 'Déjà rattachés à un compte Discord, donc gardés : ' . implode(', ', $kept) . '.';
                }
                return self::yes($row, $changes, $notes, fn () => NotionImport::undoImport($trash));

            case 'import.link':
                $person = Team::find($id);
                if ($person === null || (int) ($person['account_id'] ?? 0) !== (int) ($after['account_id'] ?? -1)) {
                    return self::no('Cette fiche n\'est plus rattachée à ce compte Discord.');
                }
                return self::yes($row, [[Team::fullName($person), 'Compte Discord', account_name($person), 'aucun (employé importé)']],
                    ['Le joueur perd l\'accès au site et son dossier d\'inscription repasse en attente.',
                     'Les champs complétés avec le dossier reprennent leur valeur d\'avant (s\'ils n\'ont pas été modifiés depuis). Les pointages faits entre-temps restent sur la fiche.'],
                    fn () => NotionImport::unlink($id, $before, $after));

            // --- Créneaux ----------------------------------------------------
            case 'slot.assign':
                return self::planSlots($row, $id, (array) ($before['slots'] ?? []), (array) ($after['slots'] ?? []), null);

            case 'slot_request.approve':
                $req = Database::fetch('SELECT * FROM slot_change_requests WHERE id = ?', [$id]);
                if ($req === null || $req['status'] !== 'approved') {
                    return self::no('Cette demande n\'est plus validée.');
                }
                return self::planSlots($row, (int) $req['character_id'], (array) ($before['slots'] ?? []), (array) ($after['slots'] ?? []), $id);

            case 'slot_request.create':
                $req = Database::fetch('SELECT * FROM slot_change_requests WHERE id = ?', [$id]);
                if ($req === null || $req['status'] !== 'pending') {
                    return self::no('Cette demande a déjà été traitée.');
                }
                return self::yes($row, [['Demande de créneau', 'Statut', 'en attente', 'retirée']], [],
                    function () use ($id): void {
                        Database::query("UPDATE slot_change_requests SET status = 'cancelled', reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE id = ? AND status = 'pending'",
                            [Auth::id(), now(), 'Retirée depuis le journal', $id]);
                    });

            case 'slot_request.reject':
            case 'slot_request.cancel':
                $req = Database::fetch('SELECT * FROM slot_change_requests WHERE id = ?', [$id]);
                if ($req !== null && Database::value("SELECT COUNT(*) FROM slot_change_requests WHERE character_id = ? AND status = 'pending' AND id <> ?", [(int) $req['character_id'], $id])) {
                    return self::no('Une autre demande est en attente pour cette personne : traite-la d\'abord.');
                }
                return self::planColumns($row, 'slot_change_requests', ['status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null]);

            // --- Pointeuse ---------------------------------------------------
            case 'shift.pause':
                $pause = Database::fetch(
                    'SELECT * FROM shift_pauses WHERE shift_id = ? AND started_at = ? AND deleted_at IS NULL',
                    [$id, (string) ($after['pause_started'] ?? '')]
                );
                if ($pause === null) {
                    return self::no('Cette pause n\'existe plus.');
                }
                if ($pause['ended_at'] !== null) {
                    return self::no('Cette pause est terminée : corrige le pointage depuis le tableau des heures si elle ne devait pas compter.');
                }
                return self::yes($row, [['Pause', 'Corbeille', 'non', 'oui']], ['La personne n\'est plus en pause : le temps compte de nouveau comme du service.'],
                    function () use ($pause): void {
                        Database::query('UPDATE shift_pauses SET deleted_at = ? WHERE id = ?', [now(), (int) $pause['id']]);
                    });

            // --- Réglages : ordres et permissions ----------------------------
            case 'grade.reorder':
            case 'pole.reorder':
            case 'level.reorder':
            case 'zone.reorder':
            case 'warning_type.reorder':
                $table = ['grade' => 'grades', 'pole' => 'poles', 'level' => 'salary_levels', 'zone' => 'zones', 'warning_type' => 'warning_types'][strstr($a, '.', true)];
                return self::planPositions($row, $table, (array) ($before['positions'] ?? []), (array) ($after['positions'] ?? []));

            case 'slot.reorder':
                $b = [];
                foreach ((array) ($before['order'] ?? []) as $i => $sid) {
                    $b[(int) $sid] = $i + 1;
                }
                $c = [];
                foreach ((array) ($after['order'] ?? []) as $i => $sid) {
                    $c[(int) $sid] = $i + 1;
                }
                return self::planPositions($row, 'slots', $b, $c);

            case 'grade.permissions':
            case 'pole.defaults':
                return self::planScopes($row, $a === 'grade.permissions' ? 'grade_permissions' : 'pole_default_permissions', $a === 'grade.permissions' ? 'grade_id' : 'pole_id', $id, $before, $after);

            // --- Discipline --------------------------------------------------
            case 'discipline.dismissal_skip':
                return self::yes($row, [], ['La proposition de licenciement réapparaît sur la fiche si le nombre d\'avertissements actifs atteint toujours le seuil.'], fn () => null);

            case 'warning.delete':
            case 'commendation.delete':
                // Passe par la stratégie « restore » (corbeille), avec les contrôles de la discipline.
                return null;
        }
        return null;
    }

    private static function reasonText(): string
    {
        return 'Annulé depuis le journal d\'activité';
    }

    /** Annuler l'annulation d'un départ : le départ est remis tel qu'il était. */
    private static function planRedepart(array $row, int $cid, array $before): array
    {
        $person = Team::find($cid);
        if ($person === null || $person['status'] !== 'active') {
            return self::no('La personne n\'est plus active : rien à remettre.');
        }
        $periodId = (int) ($before['period_id'] ?? 0);
        if ($periodId === 0 || (int) $person['period_id'] !== $periodId || $person['left_at'] !== null) {
            return self::no('Une autre période d\'embauche a commencé depuis : déclare plutôt un nouveau départ depuis la fiche.');
        }
        if (Garage::openShiftOf($cid) !== null) {
            return self::no(Team::fullName($person) . ' est en service : termine d\'abord son service.');
        }
        $leftAt = (string) ($before['left_at'] ?? '');
        if ($leftAt === '') {
            return self::no('Données insuffisantes pour remettre ce départ.');
        }
        $later = Database::value('SELECT COUNT(*) FROM shifts WHERE character_id = ? AND deleted_at IS NULL AND started_at > ?', [$cid, $leftAt]);
        if ($later) {
            return self::no('La personne a pointé après la date de départ : déclare plutôt un nouveau départ depuis la fiche.');
        }
        if (Garage::isLocked($leftAt)) {
            return self::no('Ce départ est dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.');
        }
        $status = (string) ($before['status'] ?? 'departed');
        $reasonKey = (string) ($before['departure_reason'] ?? 'fired');
        return self::yes($row, [[Team::fullName($person), 'Statut', 'Actif', Team::STATUS_LABELS[$status] ?? $status . ' (' . (Team::DEPARTURE_WORDS[$reasonKey] ?? $reasonKey) . ', le ' . fmt_datetime($leftAt) . ')']],
            ['Son accès au site est de nouveau désactivé.'],
            function () use ($cid, $periodId, $before, $status, $leftAt): void {
                $pdo = Database::pdo();
                $now = now();
                $pdo->beginTransaction();
                try {
                    Database::query(
                        'UPDATE employment_periods SET left_at = ?, departure_reason = ?, departure_note = ?, pay_last_week = ?, departed_by = ?, updated_at = ? WHERE id = ?',
                        [$leftAt, $before['departure_reason'] ?? 'fired', $before['departure_note'] ?? null, $before['pay_last_week'] ?? null, Auth::id(), $now, $periodId]
                    );
                    Database::query('UPDATE characters SET status = ?, updated_at = ? WHERE id = ?', [$status, $now, $cid]);
                    Database::query('UPDATE character_grade_history SET ends_at = ? WHERE character_id = ? AND ends_at IS NULL', [$leftAt, $cid]);
                    Database::query("UPDATE slot_change_requests SET status = 'cancelled', reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE character_id = ? AND status = 'pending'",
                        [Auth::id(), $now, 'Retirée automatiquement : départ', $cid]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    throw $e;
                }
            });
    }

    /** Annuler une embauche (validation d'inscription ou réembauche). */
    private static function planUnhire(array $row, int $cid, array $before, array $after): array
    {
        $person = Team::find($cid);
        $periodId = (int) ($after['employment_period_id'] ?? 0);
        if ($person === null || $person['status'] !== 'active' || (int) $person['period_id'] !== $periodId) {
            return self::no('La situation de cette personne a changé depuis (départ, autre embauche…).');
        }
        $period = Database::fetch('SELECT * FROM employment_periods WHERE id = ?', [$periodId]);
        if ($period === null) {
            return self::no('Période d\'embauche introuvable.');
        }
        if (Database::value('SELECT COUNT(*) FROM shifts WHERE character_id = ? AND deleted_at IS NULL AND started_at >= ?', [$cid, (string) $period['hired_at']])) {
            return self::no(Team::fullName($person) . ' a déjà pointé depuis son embauche : déclare plutôt un départ depuis sa fiche.');
        }
        $toStatus = $row['action'] === 'signup.approve' ? 'pending' : 'departed';
        $oldGrade = $before['grade_id'] ?? null;
        return self::yes($row, [[Team::fullName($person), 'Statut', 'Actif (' . ($person['grade_name'] ?? '—') . ')', $toStatus === 'pending' ? 'En attente (dossier à valider)' : 'Parti']],
            [$toStatus === 'pending' ? 'Le dossier revient dans les inscriptions en attente.' : 'La période d\'embauche du ' . fmt_date($period['hired_at']) . ' part à la corbeille ; l\'ancienne période reste.'],
            function () use ($cid, $periodId, $toStatus, $oldGrade, $period): void {
                $pdo = Database::pdo();
                $now = now();
                $pdo->beginTransaction();
                try {
                    Database::query('UPDATE employment_periods SET deleted_at = ?, updated_at = ? WHERE id = ?', [$now, $now, $periodId]);
                    // La ligne d'historique de grade ouverte à l'embauche est refermée tout de suite.
                    Database::query('UPDATE character_grade_history SET ends_at = starts_at WHERE character_id = ? AND ends_at IS NULL AND starts_at >= ?', [$cid, (string) $period['hired_at']]);
                    if ($toStatus === 'pending') {
                        Database::query("UPDATE characters SET status = 'pending', grade_id = NULL, reviewed_by = NULL, reviewed_at = NULL, updated_at = ? WHERE id = ?", [$now, $cid]);
                    } else {
                        Database::query("UPDATE characters SET status = 'departed', grade_id = ?, updated_at = ? WHERE id = ?", [$oldGrade, $now, $cid]);
                        // La période précédente reste close : rien à rouvrir.
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    throw $e;
                }
            });
    }

    /** Remettre des créneaux comme avant. $requestId : demande validée à repasser « en attente ». */
    private static function planSlots(array $row, int $cid, array $before, array $after, ?int $requestId): array
    {
        $person = Garage::person($cid);
        if ($person === null) {
            return self::no('Cette personne n\'est plus employée.');
        }
        $current = Signup::currentSlots($cid);
        foreach ($after as $day => $sid) {
            if ((int) ($current[(int) $day] ?? 0) !== (int) $sid) {
                return self::no('Les créneaux ont changé depuis : annule d\'abord les changements plus récents.');
            }
        }
        $slots = Hours::allSlots();
        $wanted = $current;
        $changes = [];
        foreach ($before as $day => $sid) {
            if ($sid === null) {
                continue;
            }
            if (Hours::slot((int) $sid) === null) {
                return self::no('Un ancien créneau (' . ($slots[(int) $sid]['label'] ?? '?') . ') a été supprimé : restaure-le d\'abord.');
            }
            $wanted[(int) $day] = (int) $sid;
            $changes[] = [Garage::fullName($person), 'Créneau du ' . mb_strtolower(Hours::DAYS[(int) $day] ?? (string) $day),
                $slots[(int) ($current[(int) $day] ?? 0)]['label'] ?? '—', $slots[(int) $sid]['label'] ?? '?'];
        }
        $notes = ['Comme tout changement de créneau, il compte à partir de maintenant : les jours passés gardent le créneau de l\'époque.'];
        if ($requestId !== null) {
            $notes[] = 'La demande repasse « en attente » : un gradé pourra la valider ou la refuser de nouveau.';
        }
        return self::yes($row, $changes, $notes, function () use ($cid, $wanted, $requestId): void {
            Hours::assignSlots(Auth::account(), $cid, ['slot' => $wanted, 'reason' => self::reasonText()]);
            if ($requestId !== null) {
                Database::query("UPDATE slot_change_requests SET status = 'pending', reviewed_by = NULL, reviewed_at = NULL, review_note = NULL WHERE id = ?", [$requestId]);
            }
        });
    }

    /** Remettre un ordre (positions) d'avant. */
    private static function planPositions(array $row, string $table, array $before, array $after): array
    {
        if ($before === []) {
            return self::no('Données insuffisantes pour remettre l\'ordre d\'avant.');
        }
        foreach ($after as $rid => $pos) {
            $now = Database::value("SELECT position FROM \"$table\" WHERE id = ? AND deleted_at IS NULL", [(int) $rid]);
            if ($now !== null && (int) $now !== (int) $pos) {
                return self::no('L\'ordre a été modifié depuis : annule d\'abord les changements plus récents.');
            }
        }
        return self::yes($row, [['Ordre', 'Positions', 'ordre actuel', 'ordre d\'avant']], [],
            function () use ($table, $before): void {
                foreach ($before as $rid => $pos) {
                    Database::query("UPDATE \"$table\" SET position = ?, updated_at = ? WHERE id = ? AND deleted_at IS NULL", [(int) $pos, now(), (int) $rid]);
                }
                Permissions::forget();
            });
    }

    /** Remettre des permissions (grade ou défauts de pôle) comme avant. */
    private static function planScopes(array $row, string $table, string $col, int $id, array $before, array $after): array
    {
        if ($before === []) {
            return self::no('Données insuffisantes.');
        }
        $current = [];
        foreach (Database::fetchAll("SELECT permission_key, scope FROM \"$table\" WHERE \"$col\" = ?", [$id]) as $r) {
            $current[$r['permission_key']] = $r['scope'];
        }
        foreach ($after as $key => $scope) {
            if (($current[$key] ?? 'none') !== $scope) {
                return self::no('Ces permissions ont été modifiées depuis : annule d\'abord les changements plus récents.');
            }
        }
        $labels = [];
        foreach (Database::fetchAll('SELECT permission_key, label FROM permissions') as $p) {
            $labels[$p['permission_key']] = $p['label'];
        }
        $scopeLabels = ['none' => 'rien', 'self' => 'soi-même', 'pole' => 'son pôle', 'all' => 'tout'];
        $changes = [];
        foreach ($before as $key => $scope) {
            $changes[] = ['Permission', $labels[$key] ?? $key, $scopeLabels[$current[$key] ?? 'none'] ?? '?', $scopeLabels[$scope] ?? $scope];
        }
        return self::yes($row, $changes, [], function () use ($table, $col, $id, $before): void {
            foreach ($before as $key => $scope) {
                if ($scope === 'none') {
                    Database::query("DELETE FROM \"$table\" WHERE \"$col\" = ? AND permission_key = ?", [$id, $key]);
                } else {
                    Database::query("INSERT INTO \"$table\" (\"$col\", permission_key, scope) VALUES (?, ?, ?) ON CONFLICT (\"$col\", permission_key) DO UPDATE SET scope = EXCLUDED.scope", [$id, $key, $scope]);
                }
            }
            Permissions::forget();
        });
    }

    // =========================================================================
    // Application
    // =========================================================================

    /** Annule la ligne $id. Renvoie le message à afficher. */
    public static function apply(array $actor, int $id, string $note = ''): string
    {
        $row = self::entry($id) ?? throw new DomainException('Ligne du journal introuvable.');
        if (!self::canUndo($row)) {
            throw new DomainException('Ton grade ne te permet pas d\'annuler depuis le journal.');
        }
        $note = trim($note);
        if (mb_strlen($note) > 500) {
            throw new DomainException('Le commentaire ne doit pas dépasser 500 caractères.');
        }
        $plan = self::plan($row);
        if (!$plan['ok']) {
            throw new DomainException($plan['why']);
        }
        $main = $plan['main'];

        // Les fonctions des pages tournent avec toutes les permissions : log.undo suffit.
        Permissions::elevate(function () use ($plan): void {
            foreach ($plan['steps'] as $step) {
                $step();
            }
        });

        $now = now();
        $in = implode(',', array_fill(0, count($plan['lines']), '?'));
        Database::query(
            "UPDATE activity_log SET undone_at = ?, undone_by = ? WHERE id IN ($in) AND undone_at IS NULL",
            array_merge([$now, (int) $actor['id']], $plan['lines'])
        );

        // Ligne « annulation » : garde avant / après quand c'est possible (annuler l'annulation = refaire).
        $entityType = null;
        $entityId = null;
        $b = null;
        $af = null;
        if (isset($plan['redo'])) {
            [$entityType, $entityId, $b, $af] = $plan['redo'];
            if (($af['deleted_at'] ?? null) === '@now') {
                $af['deleted_at'] = Database::value("SELECT deleted_at FROM \"$entityType\" WHERE id = ?", [$entityId]);
            }
        } elseif (isset($plan['redo_settings'])) {
            $entityType = 'settings';
            [$b, $af] = $plan['redo_settings'];
        }
        $logId = ActivityLog::record(
            'log.undo', $entityType, $entityId, $b, $af,
            ($main['action'] === 'log.undo' ? 'Refait : ' . preg_replace('/^Annulé : /u', '', (string) $main['summary']) : 'Annulé : ' . ($main['summary'] ?? $main['action'])),
            $note === '' ? null : $note
        );
        Database::query('UPDATE activity_log SET undo_of_id = ? WHERE id = ?', [(int) $main['id'], $logId]);

        if ($main['action'] === 'log.undo') {
            return 'Annulation défaite : ' . preg_replace('/^Annulé : /u', '', (string) $main['summary']) . ' est de nouveau en place.';
        }
        return 'Action annulée : ' . rtrim((string) ($main['summary'] ?? $main['action']), '.') . '.';
    }

    // =========================================================================
    // Affichage
    // =========================================================================

    public static function label(string $col): string
    {
        return self::LABELS[$col] ?? $col;
    }

    /** Valeur lisible d'une colonne. */
    public static function show(string $table, string $col, mixed $v): string
    {
        if ($v === null || $v === '') {
            return '—';
        }
        if (is_bool($v)) {
            $v = (int) $v;
        }
        if ($col === 'config' && is_string($v)) {
            $c = json_decode($v, true);
            if (is_array($c)) {
                $names = array_map(fn ($t) => (string) ($t['name'] ?? '?') . (empty($t['enabled']) ? ' (désactivé)' : ''), (array) ($c['taxes'] ?? []));
                return $names === [] ? 'aucun impôt' : count($names) . ' impôt(s) : ' . implode(', ', $names);
            }
        }
        if ($col === 'tax_regime_id') {
            return (string) (Database::value('SELECT name FROM tax_regimes WHERE id = ?', [(int) $v]) ?? ('règles n° ' . (int) $v));
        }
        if (is_array($v)) {
            if ($v !== [] && array_is_list($v) && count(array_filter($v, 'is_scalar')) === count($v)) {
                return implode(', ', array_map('strval', $v)); // liste simple (ex. noms des employés importés)
            }
            return json_encode($v, JSON_UNESCAPED_UNICODE) ?: '…';
        }
        $words = [
            'open' => 'ouverte', 'cut' => 'coupée', 'verifying' => 'en vérification', 'closed' => 'clôturée',
            'active' => 'actif', 'inactive' => 'inactif', 'pending' => 'en attente', 'refused' => 'refusé',
            'departed' => 'parti', 'dead' => 'mort RP', 'fired' => 'licenciement', 'resigned' => 'démission',
            'approved' => 'validée', 'rejected' => 'refusée', 'cancelled' => 'retirée', 'manual' => 'bouton',
            'forced' => 'par un gradé', 'pause_timeout' => 'pause trop longue', 'correction' => 'correction',
            'incoming' => 'on nous paie', 'outgoing' => 'on paie', 'fixed' => 'prime fixe', 'variable' => 'prime variable',
        ];
        if (in_array($col, ['status', 'departure_reason', 'end_reason', 'direction', 'pay_mode'], true) && is_string($v) && isset($words[$v])) {
            return $words[$v];
        }
        if (in_array($col, ['is_paid', 'is_active', 'subject_to_slot', 'is_direction', 'is_default', 'pay_last_week', 'settings_snapshot_kept'], true)) {
            return (int) $v === 1 ? 'oui' : 'non';
        }
        if (in_array($col, ['amount', 'amount_per_week', 'revenue_invoices', 'real_balance', 'fixed_amount', 'bonus_amount',
            'forced_amount', 'threshold_min', 'malus_amount', 'base_amount', 'rate_per_hour', 'default_fixed_amount',
            'final_balance', 'salaries_paid', 'tax_amount', 'opening_balance', 'opening_balance_forced'], true) && is_numeric($v)) {
            return fmt_amount((int) $v);
        }
        if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) {
            return fmt_datetime($v);
        }
        if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return fmt_date($v);
        }
        $ref = match ($col) {
            'grade_id', 'external_grade_id' => Database::value('SELECT name FROM grades WHERE id = ?', [(int) $v]),
            'pole_id'                       => Database::value('SELECT name FROM poles WHERE id = ?', [(int) $v]),
            'salary_level_id'               => Database::value('SELECT name FROM salary_levels WHERE id = ?', [(int) $v]),
            'zone_id'                       => Database::value('SELECT name FROM zones WHERE id = ?', [(int) $v]),
            'character_id'                  => Database::value("SELECT TRIM(CONCAT(first_name, ' ', last_name)) FROM characters WHERE id = ?", [(int) $v]),
            'paid_by', 'inactivated_by', 'reviewed_by'
                                            => Database::value("SELECT COALESCE(NULLIF(discord_global_name, ''), discord_username) FROM accounts WHERE id = ?", [(int) $v]),
            default                         => null,
        };
        if ($ref !== null) {
            return (string) $ref;
        }
        $s = (string) $v;
        return mb_strlen($s) > 80 ? mb_substr($s, 0, 77) . '…' : $s;
    }

    /** Nom lisible d'un élément. */
    public static function entityName(string $table, array $r): string
    {
        $person = function (int $cid): string {
            $c = Database::fetch('SELECT first_name, last_name FROM characters WHERE id = ?', [$cid]);
            return $c === null ? '?' : trim($c['first_name'] . ' ' . $c['last_name']);
        };
        return match ($table) {
            'characters'         => trim($r['first_name'] . ' ' . $r['last_name']),
            'accounts'           => (string) (($r['discord_global_name'] ?? '') ?: $r['discord_username']),
            'weeks'              => 'Semaine ' . Compta::shortLabel($r),
            'week_salaries'      => 'Salaire de ' . $person((int) $r['character_id']),
            'week_expenses'      => 'Dépense « ' . $r['label'] . ' »',
            'contracts'          => 'Contrat ' . $r['party_name'],
            'contract_payments'  => 'Paiement du contrat ' . (string) Database::value('SELECT party_name FROM contracts WHERE id = ?', [(int) $r['contract_id']]),
            'fixed_expenses'     => 'Dépense fixe « ' . $r['label'] . ' »',
            'tax_brackets'       => 'Palier d\'impôt dès ' . fmt_amount((int) $r['threshold_min']),
            'cap_brackets'       => 'Palier de plafond dès ' . fmt_amount((int) $r['threshold_min']),
            'tax_regimes'        => 'Règles fiscales « ' . $r['name'] . ' »',
            'shifts'             => 'Pointage de ' . $person((int) $r['character_id']) . ' (' . fmt_datetime($r['started_at']) . ')',
            'justified_absences' => 'Absence de ' . $person((int) $r['character_id']) . ' le ' . fmt_date($r['day']),
            'grades'             => 'Grade ' . $r['name'],
            'poles'              => 'Pôle ' . $r['name'],
            'salary_levels'      => 'Niveau ' . $r['name'],
            'slots'              => 'Créneau ' . $r['label'],
            'zones'              => 'Zone ' . $r['name'],
            'warnings'           => 'Avertissement de ' . $person((int) $r['character_id']) . ' (' . fmt_date($r['created_at']) . ')',
            'commendations'      => 'Félicitation de ' . $person((int) $r['character_id']) . ' (' . fmt_date($r['created_at']) . ')',
            'warning_types'      => 'Type « ' . $r['name'] . ' »',
            'slot_change_requests' => 'Demande de créneau de ' . $person((int) $r['character_id']),
            default              => $table . ' #' . $r['id'],
        };
    }
}
