<?php
/**
 * Corbeille (cahier des charges, « Fiabilité et retour en arrière ») :
 * rien n'est réellement supprimé. Employés, contrats, dépenses, pointages,
 * avertissements… se restaurent d'ici (trash.view pour voir, trash.restore
 * pour restaurer).
 *
 * La restauration passe par la fonction « restaurer » de la page concernée
 * (mêmes contrôles qu'au quotidien : semaine clôturée, chevauchement de
 * pointages, seuil déjà pris…), sous Permissions::elevate() : la permission
 * trash.restore suffit.
 */

declare(strict_types=1);

final class Trash
{
    /**
     * Rubriques de la corbeille : clé => [titre, table, SQL de la liste].
     * Chaque requête renvoie id, name (libellé), detail, deleted_at.
     */
    private static function sources(): array
    {
        $person = "TRIM(CONCAT(c.first_name, ' ', c.last_name))";
        // Montant entier avec espaces entre les milliers (« 55 000 »).
        $money = static fn (string $col): string => "REPLACE(TO_CHAR($col, 'FM999G999G999G999G990'), ',', ' ')";
        return [
            'shifts' => ['Pointages', 'shifts',
                "SELECT s.id, $person AS name, CONCAT(TO_CHAR(s.started_at, 'DD/MM/YYYY HH24:MI'), ' → ', COALESCE(TO_CHAR(s.ended_at, 'HH24:MI'), 'en cours')) AS detail, s.deleted_at
                 FROM shifts s JOIN characters c ON c.id = s.character_id WHERE s.deleted_at IS NOT NULL"],
            'warnings' => ['Avertissements', 'warnings',
                "SELECT w.id, $person AS name, CONCAT(COALESCE(t.name, 'Avertissement libre'), ' du ', TO_CHAR(w.created_at, 'DD/MM/YYYY'), ' — ', w.reason) AS detail, w.deleted_at
                 FROM warnings w JOIN characters c ON c.id = w.character_id LEFT JOIN warning_types t ON t.id = w.warning_type_id WHERE w.deleted_at IS NOT NULL"],
            'commendations' => ['Félicitations', 'commendations',
                "SELECT f.id, $person AS name, CONCAT('Du ', TO_CHAR(f.created_at, 'DD/MM/YYYY'), ' — ', f.reason) AS detail, f.deleted_at
                 FROM commendations f JOIN characters c ON c.id = f.character_id WHERE f.deleted_at IS NOT NULL"],
            'absences' => ['Absences justifiées', 'justified_absences',
                "SELECT a.id, $person AS name, CONCAT('Le ', TO_CHAR(a.day, 'DD/MM/YYYY'), ' — ', a.reason) AS detail, a.deleted_at
                 FROM justified_absences a JOIN characters c ON c.id = a.character_id WHERE a.deleted_at IS NOT NULL"],
            'characters' => ['Employés', 'characters',
                "SELECT c.id, $person AS name, CONCAT('Dossier du ', TO_CHAR(c.created_at, 'DD/MM/YYYY')) AS detail, c.deleted_at
                 FROM characters c WHERE c.deleted_at IS NOT NULL"],
            'refused' => ['Dossiers refusés', 'characters',
                "SELECT c.id, $person AS name, CONCAT('Refusé', COALESCE(' — ' || c.review_note, '')) AS detail, c.reviewed_at AS deleted_at
                 FROM characters c WHERE c.status = 'refused' AND c.deleted_at IS NULL"],
            'contracts' => ['Contrats', 'contracts',
                "SELECT id, party_name AS name, CONCAT(CASE WHEN direction = 'incoming' THEN 'On nous paie' ELSE 'On paie' END, ' ', {$money('amount_per_week')}, ' $ / semaine') AS detail, deleted_at
                 FROM contracts WHERE deleted_at IS NOT NULL"],
            'week_expenses' => ['Dépenses de la semaine', 'week_expenses',
                "SELECT e.id, e.label AS name, CONCAT({$money('e.amount')}, ' $ — semaine du ', TO_CHAR(w.starts_at, 'DD/MM/YYYY')) AS detail, e.deleted_at
                 FROM week_expenses e JOIN weeks w ON w.id = e.week_id WHERE e.deleted_at IS NOT NULL"],
            'fixed_expenses' => ['Dépenses fixes', 'fixed_expenses',
                "SELECT id, label AS name, CONCAT({$money('amount')}, ' $ / semaine') AS detail, deleted_at FROM fixed_expenses WHERE deleted_at IS NOT NULL"],
            'tax_regimes' => ['Règles fiscales', 'tax_regimes',
                "SELECT id, name, CONCAT('En vigueur à partir du ', TO_CHAR(effective_from, 'DD/MM/YYYY HH24:MI')) AS detail, deleted_at FROM tax_regimes WHERE deleted_at IS NOT NULL"],
            'cap_brackets' => ['Paliers de plafond', 'cap_brackets',
                "SELECT id, CONCAT('Dès ', {$money('threshold_min')}, ' $') AS name, '' AS detail, deleted_at FROM cap_brackets WHERE deleted_at IS NOT NULL"],
            'grades' => ['Grades', 'grades',
                "SELECT id, name, CASE WHEN is_external = 1 THEN 'Grade externe' ELSE '' END AS detail, deleted_at FROM grades WHERE deleted_at IS NOT NULL"],
            'poles' => ['Pôles', 'poles', "SELECT id, name, '' AS detail, deleted_at FROM poles WHERE deleted_at IS NOT NULL"],
            'salary_levels' => ['Niveaux de plafond', 'salary_levels', "SELECT id, name, '' AS detail, deleted_at FROM salary_levels WHERE deleted_at IS NOT NULL"],
            'slots' => ['Créneaux', 'slots', "SELECT id, label AS name, '' AS detail, deleted_at FROM slots WHERE deleted_at IS NOT NULL"],
            'zones' => ['Zones et stands', 'zones', "SELECT id, name, '' AS detail, deleted_at FROM zones WHERE deleted_at IS NOT NULL"],
            'warning_types' => ['Types d\'avertissement', 'warning_types',
                "SELECT id, name, CASE WHEN malus_amount > 0 THEN CONCAT('Malus ', {$money('malus_amount')}, ' $') ELSE 'Sans malus' END AS detail, deleted_at FROM warning_types WHERE deleted_at IS NOT NULL"],
        ];
    }

    /** Contenu de la corbeille : [clé => [titre, lignes]] (rubriques vides omises). */
    public static function contents(string $q = ''): array
    {
        $out = [];
        foreach (self::sources() as $key => [$title, , $sql]) {
            $rows = Database::fetchAll("SELECT * FROM ($sql) t ORDER BY deleted_at DESC, id DESC LIMIT 200");
            if ($q !== '') {
                $needle = mb_strtolower($q);
                $rows = array_values(array_filter($rows, fn ($r) => str_contains(mb_strtolower($r['name'] . ' ' . $r['detail']), $needle)));
            }
            if ($rows !== []) {
                $out[$key] = [$title, $rows];
            }
        }
        return $out;
    }

    public static function count(): int
    {
        $n = 0;
        foreach (self::contents() as [, $rows]) {
            $n += count($rows);
        }
        return $n;
    }

    /**
     * Fonction qui restaure l'élément $id de la table $table, ou null si la
     * table ne se restaure pas. Utilisée par la corbeille et par le journal.
     */
    public static function restorer(string $table, int $id): ?callable
    {
        $actor = fn (): array => Auth::account() ?? throw new DomainException('Connexion requise.');
        return match ($table) {
            'shifts'             => fn () => Garage::restoreShift($actor(), $id),
            'warnings'           => fn () => Discipline::restoreWarning($actor(), $id),
            'commendations'      => fn () => Discipline::restoreCommendation($actor(), $id),
            'justified_absences' => fn () => self::restoreAbsence($actor(), $id),
            'characters'         => fn () => self::restoreCharacter($actor(), $id),
            'contracts'          => fn () => Compta::restoreContract($actor(), $id),
            'week_expenses'      => fn () => Compta::restoreExpense($actor(), $id),
            'fixed_expenses'     => fn () => Compta::restoreFixedExpense($actor(), $id),
            'tax_brackets'       => fn () => Compta::restoreBracket($actor(), 'tax', $id),
            'tax_regimes'        => fn () => TaxRules::restore($actor(), $id),
            'cap_brackets'       => fn () => Compta::restoreBracket($actor(), 'cap', $id),
            'grades'             => fn () => 'Grade ' . Organization::restoreGrade($actor(), $id) . ' restauré.',
            'poles'              => fn () => 'Pôle ' . Organization::restorePole($actor(), $id) . ' restauré.',
            'salary_levels'      => fn () => 'Niveau ' . Organization::restoreLevel($actor(), $id) . ' restauré.',
            'slots'              => fn () => 'Créneau ' . Hours::restoreSlot($actor(), $id) . ' restauré.',
            'zones'              => fn () => 'Zone ' . Garage::restoreZone($actor(), $id) . ' restaurée.',
            'warning_types'      => fn () => Discipline::restoreType($actor(), $id),
            default              => null,
        };
    }

    /** Restaure depuis la page Corbeille. $key : rubrique (voir sources()). */
    public static function restore(array $actor, string $key, int $id): string
    {
        if (!Permissions::can('trash.restore')) {
            throw new DomainException('Ton grade ne te permet pas de restaurer depuis la corbeille.');
        }
        $sources = self::sources();
        if (!isset($sources[$key])) {
            throw new DomainException('Rubrique inconnue.');
        }
        if ($key === 'refused') {
            return Permissions::elevate(fn () => self::reopenRefused($actor, $id));
        }
        $fn = self::restorer($sources[$key][1], $id) ?? throw new DomainException('Cet élément ne se restaure pas d\'ici.');
        $msg = Permissions::elevate($fn);
        return is_string($msg) && $msg !== '' ? $msg : 'Élément restauré.';
    }

    // =========================================================================
    // Restaurations qui n'existaient pas encore ailleurs
    // =========================================================================

    public static function restoreAbsence(array $actor, int $id): string
    {
        $abs = Database::fetch('SELECT * FROM justified_absences WHERE id = ? AND deleted_at IS NOT NULL', [$id]);
        if ($abs === null) {
            throw new DomainException('Cette absence n\'est pas dans la corbeille.');
        }
        $person = Garage::anyPerson((int) $abs['character_id']);
        if ($person === null) {
            throw new DomainException('Personne introuvable.');
        }
        if (!Team::allows('team.justify_absence', $person)) {
            throw new DomainException('Ton grade ne te permet pas de gérer les absences de ' . Garage::fullName($person) . '.');
        }
        if (Garage::isLocked($abs['day'] . ' 12:00:00')) {
            throw new DomainException('Ce jour est dans une semaine clôturée : rouvre d\'abord la semaine dans la Compta.');
        }
        if (Database::value("SELECT COUNT(*) FROM justified_absences WHERE character_id = ? AND day = ? AND deleted_at IS NULL AND status IN ('pending','approved')", [(int) $abs['character_id'], $abs['day']])) {
            throw new DomainException('Une autre absence justifiée existe déjà ce jour-là.');
        }
        Database::query('UPDATE justified_absences SET deleted_at = NULL WHERE id = ?', [$id]);
        ActivityLog::record('absence.restore', 'justified_absences', $id, ['deleted_at' => $abs['deleted_at']], ['deleted_at' => null],
            'Absence justifiée restaurée : ' . Garage::fullName($person) . ' le ' . fmt_date($abs['day']));
        return 'Absence du ' . fmt_date($abs['day']) . ' restaurée.';
    }

    public static function restoreCharacter(array $actor, int $id): string
    {
        $c = Database::fetch('SELECT * FROM characters WHERE id = ? AND deleted_at IS NOT NULL', [$id]);
        if ($c === null) {
            throw new DomainException('Ce personnage n\'est pas dans la corbeille.');
        }
        try {
            Database::query('UPDATE characters SET deleted_at = NULL, updated_at = ? WHERE id = ?', [now(), $id]);
        } catch (PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw new DomainException('Ce joueur a déjà un autre personnage en cours : un seul à la fois.');
            }
            throw $e;
        }
        ActivityLog::record('character.restore', 'characters', $id, ['deleted_at' => $c['deleted_at']], ['deleted_at' => null],
            'Personnage restauré : ' . trim($c['first_name'] . ' ' . $c['last_name']));
        return trim($c['first_name'] . ' ' . $c['last_name']) . ' restauré.';
    }

    /** Un dossier refusé repasse « en attente ». */
    public static function reopenRefused(array $actor, int $id): string
    {
        $c = Database::fetch("SELECT * FROM characters WHERE id = ? AND status = 'refused' AND deleted_at IS NULL", [$id]);
        if ($c === null) {
            throw new DomainException('Ce dossier n\'est plus refusé.');
        }
        try {
            Database::query("UPDATE characters SET status = 'pending', reviewed_by = NULL, reviewed_at = NULL, updated_at = ? WHERE id = ?", [now(), $id]);
        } catch (PDOException $e) {
            if (Database::isDuplicate($e)) {
                throw new DomainException('Ce joueur a déjà déposé un autre dossier ou a un personnage actif : un seul à la fois.');
            }
            throw $e;
        }
        $name = trim($c['first_name'] . ' ' . $c['last_name']);
        ActivityLog::record('signup.reopen', 'characters', $id,
            ['status' => 'refused', 'reviewed_by' => $c['reviewed_by'] === null ? null : (int) $c['reviewed_by'], 'reviewed_at' => $c['reviewed_at']],
            ['status' => 'pending', 'reviewed_by' => null, 'reviewed_at' => null],
            'Dossier refusé remis en attente : ' . $name);
        return 'Dossier de ' . $name . ' remis en attente : il revient dans les inscriptions à valider.';
    }
}
