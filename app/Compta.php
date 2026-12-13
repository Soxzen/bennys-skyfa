<?php
/**
 * Compta : semaines, salaires, contrats, dépenses, paliers d'impôt et de plafond,
 * KPI du formulaire d'impôts, coupure, vérification, clôture et réouverture.
 *
 * Règles (cahier des charges, « Compta », et document « Système d'impôts et de
 * plafonds de salaire par paliers ») :
 *
 *   - Une semaine va de son début (= heure de coupure de la précédente) à sa
 *     propre coupure (bouton « Arrêt du pointage »). Étapes : ouverte → coupée
 *     → vérification → clôturée. La clôture crée la semaine suivante.
 *   - Seul le CA des factures clients est saisi à la main ; tout le reste est calculé.
 *   - Prime variable (H heures, quota Q, base B, taux T) :
 *         H < Q : B / Q × H        H ≥ Q : B + (H − Q) × T
 *     Prime fixe : montant saisi chaque semaine (pré-rempli par le grade).
 *   - Salaire calculé = prime + bonus + primes de félicitations − malus
 *     (avertissements, quota raté). Le malus s'applique avant le plafond.
 *     Un montant peut être forcé à la main (motif obligatoire) : il remplace
 *     le salaire calculé, et le plafond s'applique ensuite.
 *   - Départ dans la semaine : salaire versé ou annulé selon la période
 *     d'embauche (pay_last_week) ; toujours annulé pour une mort RP.
 *   - Recettes = CA + contrats « on nous paie » payés.
 *     Dépenses = contrats « on paie » payés + dépenses fixes et exceptionnelles payées + dons.
 *     Seul ce qui est coché « payé » compte, dans la semaine où c'est coché.
 *   - A = solde final de la semaine précédente ; B = A + recettes − dépenses ;
 *     C = base du plafond (par défaut B + dépenses) ; D = B − salaires versés ;
 *     E = total des impôts ; F = D − E. Le surplus au-delà du plafond reste
 *     dans le compte.
 *   - Impôts, base et lecture du plafond, champs du formulaire d'impôts :
 *     entièrement paramétrables depuis le site (voir TaxRules). Une semaine
 *     applique les règles en vigueur à sa fin, sauf choix contraire.
 *   - Une semaine clôturée garde ses réglages de l'époque (settings_snapshot) et
 *     ses montants figés. Rouverte, elle se recalcule avec ces mêmes réglages,
 *     sauf si l'on choisit de reprendre les réglages actuels.
 *   - Réouverture dans l'ordre : seule la dernière semaine clôturée. À la
 *     nouvelle clôture, le compte de début de la semaine suivante est mis à jour.
 *   - Montants : entiers, sans décimales.
 */

declare(strict_types=1);

final class Compta
{
    public const STATUS_LABELS = [
        'open'      => 'Ouverte',
        'cut'       => 'Coupée',
        'verifying' => 'Vérification',
        'closed'    => 'Clôturée',
    ];

    public const STAFF_STATUS = [
        'active'   => 'Actif',
        'fired'    => 'Licencié',
        'resigned' => 'Démission',
        'dead'     => 'Mort RP',
    ];

    public const EXPENSE_TYPES = [
        'fixed'       => 'Dépense fixe',
        'exceptional' => 'Dépense exceptionnelle',
        'donation'    => 'Don versé',
    ];

    public const CONTRACT_DIRECTIONS = ['incoming' => 'On nous paie', 'outgoing' => 'On paie'];
    public const CONTRACT_PARTIES    = ['company' => 'Entreprise', 'individual' => 'Particulier (VIP)'];
    public const CONTRACT_COVERAGES  = ['company' => 'Entreprise seulement', 'company_staff' => 'Entreprise et personnel'];
    public const CONTRACT_STATUSES   = ['active' => 'Actif', 'suspended' => 'Suspendu', 'ended' => 'Terminé'];

    /** Résultats de compute() déjà calculés pendant la requête. */
    private static array $computed = [];

    // =========================================================================
    // Saisie des montants
    // =========================================================================

    /** Montant entier, éventuellement négatif (« -12 000 »), ou null si vide/invalide. */
    public static function parseSigned(string $raw): ?int
    {
        $s = trim($raw);
        $negative = false;
        if (preg_match('/^(?:-|\x{2212})\s*/u', $s, $m)) {
            $negative = true;
            $s = substr($s, strlen($m[0]));
        }
        $value = parse_amount($s);
        return $value === null ? null : ($negative ? -$value : $value);
    }

    /** Pourcentage (« 10 », « 12,5 », « 7.25 % ») → float, ou null. */
    public static function parseRate(string $raw): ?float
    {
        $s = str_replace([',', '%', ' ', "\u{00A0}", "\u{202F}"], ['.', '', '', '', ''], trim($raw));
        if ($s === '' || !preg_match('/^\d{1,3}(\.\d{1,3})?$/', $s)) {
            return null;
        }
        $v = (float) $s;
        return $v > 100 ? null : $v;
    }

    /** Taux affiché : « 10 % », « 12,5 % ». */
    public static function fmtRate(?float $rate): string
    {
        if ($rate === null) {
            return '—';
        }
        $txt = rtrim(rtrim(number_format($rate, 3, ',', ''), '0'), ',');
        return $txt . "\u{00A0}%";
    }

    /** Montant signé : « −12 000 $ ». */
    public static function fmtSigned(int $amount): string
    {
        return ($amount < 0 ? '−' : '') . fmt_amount(abs($amount));
    }

    // =========================================================================
    // Semaines
    // =========================================================================

    public static function week(int $id): ?array
    {
        return Database::fetch('SELECT * FROM weeks WHERE id = ?', [$id]);
    }

    /** Semaine la plus récente (celle qui est en cours). */
    public static function current(): ?array
    {
        return Database::fetch('SELECT * FROM weeks ORDER BY starts_at DESC, id DESC LIMIT 1');
    }

    /** Toutes les semaines, de la plus récente à la plus ancienne. */
    public static function weeks(): array
    {
        return Database::fetchAll('SELECT * FROM weeks ORDER BY starts_at DESC, id DESC');
    }

    public static function previous(array $week): ?array
    {
        return Database::fetch(
            'SELECT * FROM weeks WHERE starts_at < ? OR (starts_at = ? AND id < ?) ORDER BY starts_at DESC, id DESC LIMIT 1',
            [$week['starts_at'], $week['starts_at'], (int) $week['id']]
        );
    }

    public static function next(array $week): ?array
    {
        return Database::fetch(
            'SELECT * FROM weeks WHERE starts_at > ? OR (starts_at = ? AND id > ?) ORDER BY starts_at, id LIMIT 1',
            [$week['starts_at'], $week['starts_at'], (int) $week['id']]
        );
    }

    /** Fin de la semaine pour les calculs : coupure, ou maintenant si elle n'est pas coupée. */
    public static function endOf(array $week): string
    {
        return $week['cut_at'] !== null && $week['status'] !== 'open' ? (string) $week['cut_at'] : now();
    }

    public static function isClosed(array $week): bool
    {
        return $week['status'] === 'closed';
    }

    /** Saisie possible (CA, primes, cases payées…) : semaine ouverte ou coupée. */
    public static function isEditable(array $week): bool
    {
        return in_array($week['status'], ['open', 'cut'], true);
    }

    private static function assertEditable(array $week): void
    {
        if ($week['status'] === 'closed') {
            throw new DomainException('Cette semaine est clôturée : tout est figé. Rouvre-la pour la modifier.');
        }
        if ($week['status'] === 'verifying') {
            throw new DomainException('La semaine est en vérification : reviens à la saisie pour la modifier.');
        }
    }

    /** Recharge une semaine sous verrou (transaction en cours). */
    private static function lockWeek(int $id): array
    {
        $week = Database::fetch('SELECT * FROM weeks WHERE id = ? FOR UPDATE', [$id]);
        if ($week === null) {
            throw new DomainException('Semaine introuvable.');
        }
        return $week;
    }

    /** « 09/11/2026 00:00 → 15/11/2026 23:00 » (ou « → en cours »). */
    public static function label(array $week): string
    {
        $from = date('d/m/Y H:i', strtotime((string) $week['starts_at']));
        $to = $week['cut_at'] !== null && $week['status'] !== 'open' ? date('d/m/Y H:i', strtotime((string) $week['cut_at'])) : 'en cours';
        return $from . ' → ' . $to;
    }

    /** Libellé court : « du 09/11 au 15/11 ». */
    public static function shortLabel(array $week): string
    {
        $from = date('d/m', strtotime((string) $week['starts_at']));
        $to = $week['cut_at'] !== null && $week['status'] !== 'open' ? date('d/m', strtotime((string) $week['cut_at'])) : '…';
        return 'du ' . $from . ' au ' . $to;
    }

    /** Nom du fichier PDF : compta-bennys-JJ-MM-AAAA-au-JJ-MM-AAAA.pdf */
    public static function pdfName(array $week): string
    {
        $from = date('d-m-Y', strtotime((string) $week['starts_at']));
        $to = date('d-m-Y', strtotime((string) ($week['cut_at'] ?? now())));
        return 'compta-bennys-' . $from . '-au-' . $to . '.pdf';
    }

    /**
     * Démarre la compta : première semaine, avec son heure de début et le
     * solde de départ (les anciennes semaines du tableur ne sont pas reprises).
     */
    public static function start(array $actor, array $post): string
    {
        if (self::current() !== null) {
            throw new DomainException('La compta est déjà démarrée.');
        }
        $errors = [];
        $startsAt = null;
        try {
            $startsAt = Garage::parseDateTime((string) ($post['starts_at'] ?? ''), 'début de la semaine');
        } catch (DomainException $e) {
            $errors['starts_at'] = $e->getMessage();
        }
        if ($startsAt !== null && $startsAt > now()) {
            $errors['starts_at'] = 'Le début de la semaine ne peut pas être dans le futur.';
        }
        $balance = self::parseSigned((string) ($post['opening_balance'] ?? ''));
        if ($balance === null) {
            $errors['opening_balance'] = 'Indique le solde du compte au début de la semaine (un nombre entier, 0 si vide).';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        Database::query(
            "INSERT INTO weeks (starts_at, status, opening_balance, created_at) VALUES (?, 'open', ?, ?)",
            [$startsAt, $balance, now()]
        );
        $id = Database::lastId();
        Settings::set('starting_balance', (string) $balance, (int) $actor['id']);
        self::ensureFixedLines($id);
        ActivityLog::record(
            'compta.start', 'weeks', $id, null, ['starts_at' => $startsAt, 'opening_balance' => $balance],
            'Compta démarrée : semaine du ' . fmt_datetime($startsAt) . ', solde de départ ' . self::fmtSigned($balance)
        );
        return 'Compta démarrée. Première semaine ouverte depuis le ' . fmt_datetime($startsAt) . '.';
    }

    // =========================================================================
    // Réglages utilisés par le calcul (actuels ou figés)
    // =========================================================================

    /** Réglages actuels : grades, niveaux, règles fiscales, paliers, quota journalier, malus. */
    public static function liveParams(?array $week = null): array
    {
        $grades = [];
        foreach (Database::fetchAll(
            'SELECT g.*, p.is_direction, p.name AS pole_name FROM grades g LEFT JOIN poles p ON p.id = g.pole_id WHERE g.is_external = 0'
        ) as $g) {
            $grades[(int) $g['id']] = [
                'name'           => (string) $g['name'],
                'color'          => (string) $g['color'],
                'position'       => (int) $g['position'],
                'pole_id'        => $g['pole_id'] === null ? null : (int) $g['pole_id'],
                'pole_name'      => $g['pole_name'],
                'is_direction'   => (int) ($g['is_direction'] ?? 0),
                'level_id'       => $g['salary_level_id'] === null ? null : (int) $g['salary_level_id'],
                'pay_mode'       => (string) $g['pay_mode'],
                'quota_minutes'  => (int) $g['quota_minutes'],
                'base_amount'    => (int) $g['base_amount'],
                'rate_per_hour'  => (int) $g['rate_per_hour'],
                'default_fixed'  => $g['default_fixed_amount'] === null ? null : (int) $g['default_fixed_amount'],
                'subject_to_slot'=> (int) $g['subject_to_slot'],
            ];
        }
        $levels = [];
        foreach (Organization::levels() as $l) {
            $levels[(int) $l['id']] = (string) $l['name'];
        }
        [$regime, $source] = $week !== null ? TaxRules::forWeek($week) : [TaxRules::inForceAt(now()), 'auto'];
        $cap = [];
        foreach (self::capBrackets() as $b) {
            $values = [];
            foreach ($b['values'] as $levelId => $amount) {
                $values[(string) $levelId] = $amount;
            }
            $cap[] = ['threshold' => (int) $b['threshold_min'], 'values' => $values];
        }
        return [
            'grades'        => $grades,
            'levels'        => $levels,
            'fiscal'        => $regime !== null ? $regime['config'] : TaxRules::emptyConfig(),
            'regime'        => [
                'id'             => $regime !== null ? (int) $regime['id'] : null,
                'name'           => $regime !== null ? (string) $regime['name'] : 'Aucune règle enregistrée',
                'effective_from' => $regime['effective_from'] ?? null,
                'source'         => $source,
            ],
            'cap'           => $cap,
            'daily_quota'   => Hours::quotaMinutes(),
            'malus_enabled' => Hours::malusEnabled(),
            'malus_amount'  => Hours::malusAmount(),
            'taken_at'      => now(),
        ];
    }

    /** Réglages qui s'appliquent à une semaine : figés si elle a déjà été clôturée, sinon actuels. */
    public static function params(array $week): array
    {
        if (!empty($week['settings_snapshot'])) {
            $live = self::liveParams();
            $snap = json_decode((string) $week['settings_snapshot'], true);
            if (is_array($snap) && isset($snap['grades'])) {
                // Grades et niveaux créés depuis : réglages actuels pour eux.
                $grades = $live['grades'];
                foreach ($snap['grades'] as $gid => $g) {
                    $grades[(int) $gid] = $g;
                }
                $levels = $live['levels'];
                foreach (($snap['levels'] ?? []) as $lid => $name) {
                    $levels[(int) $lid] = $name;
                }
                $snap['grades'] = $grades;
                $snap['levels'] = $levels;
                $snap['cap'] ??= [];
                // Semaines clôturées avant les règles paramétrables : un impôt lu « jusqu'à » sur D.
                if (!isset($snap['fiscal'])) {
                    $snap['fiscal'] = TaxRules::legacyConfig((array) ($snap['tax'] ?? []));
                    $snap['regime'] = ['id' => null, 'name' => 'Règles de l\'époque (paliers d\'impôt sur D)', 'effective_from' => null, 'source' => 'frozen'];
                }
                $snap['fiscal'] = TaxRules::hydrate($snap['fiscal']);
                $snap['regime'] = (array) ($snap['regime'] ?? []) + ['id' => null, 'name' => 'Règles de l\'époque', 'effective_from' => null];
                $snap['regime']['source'] = 'frozen';
                unset($snap['tax']);
                $snap['frozen'] = true;
                return $snap;
            }
        }
        $live = self::liveParams($week);
        $live['frozen'] = false;
        return $live;
    }

    // =========================================================================
    // Paliers d'impôt et de plafond
    // =========================================================================

    /** Paliers de plafond avec 'values' => [level_id => montant|null]. */
    public static function capBrackets(bool $deleted = false): array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM cap_brackets WHERE deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . ' ORDER BY threshold_min, id'
        );
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn ($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $values = [];
        foreach (Database::fetchAll("SELECT * FROM cap_bracket_values WHERE bracket_id IN ($in)", $ids) as $v) {
            $values[(int) $v['bracket_id']][(int) $v['salary_level_id']] = $v['cap_amount'] === null ? null : (int) $v['cap_amount'];
        }
        foreach ($rows as &$r) {
            $r['values'] = $values[(int) $r['id']] ?? [];
        }
        unset($r);
        return $rows;
    }

    /**
     * Palier de plafond lu sur la base du plafond, selon les règles fiscales
     * (« à partir de » ou « jusqu'à », et ce qu'on fait hors barème).
     * Aucun palier configuré : null (pas de plafond).
     */
    public static function pickCap(array $params, int $base): ?array
    {
        return TaxRules::pickCap($params['fiscal']['cap'] ?? TaxRules::defaultCap(), $params['cap'], $base, array_keys($params['levels']));
    }

    public static function canManageBrackets(): bool
    {
        return Permissions::can('compta.brackets_manage');
    }

    private static function assertBrackets(): void
    {
        if (!self::canManageBrackets()) {
            throw new DomainException('Ton grade ne te permet pas de configurer les paliers.');
        }
    }

    private static function thresholdInput(array $post, array &$errors): ?int
    {
        $threshold = parse_amount((string) ($post['threshold_min'] ?? ''));
        if ($threshold === null) {
            $errors['threshold_min'] = 'Indique le seuil (un nombre entier, 0 pour « dès le premier dollar »).';
        }
        return $threshold;
    }

    /** Ajoute (id 0) ou modifie un palier de plafond (une valeur par niveau, vide = pas de plafond). */
    public static function saveCapBracket(array $actor, int $id, array $post): string
    {
        self::assertBrackets();
        $errors = [];
        $threshold = self::thresholdInput($post, $errors);
        $values = [];
        foreach (Organization::levels() as $l) {
            $lid = (int) $l['id'];
            $raw = trim((string) ($post['cap'][$lid] ?? ''));
            if ($raw === '') {
                $values[$lid] = null;
                continue;
            }
            $v = parse_amount($raw);
            if ($v === null) {
                $errors['cap_' . $lid] = 'Plafond « ' . $l['name'] . ' » : un nombre entier, ou vide pour « pas de plafond ».';
            }
            $values[$lid] = $v;
        }
        if ($threshold !== null && Database::value(
            'SELECT COUNT(*) FROM cap_brackets WHERE deleted_at IS NULL AND threshold_min = ? AND id <> ?',
            [$threshold, $id]
        )) {
            $errors['threshold_min'] = 'Un palier de plafond a déjà ce seuil : deux paliers ne peuvent pas avoir le même seuil.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $now = now();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $before = null;
            if ($id === 0) {
                Database::query('INSERT INTO cap_brackets (threshold_min, created_at) VALUES (?, ?)', [$threshold, $now]);
                $id = Database::lastId();
            } else {
                $old = Database::fetch('SELECT * FROM cap_brackets WHERE id = ? AND deleted_at IS NULL', [$id]);
                if ($old === null) {
                    throw new DomainException('Palier introuvable.');
                }
                $before = ['threshold_min' => (int) $old['threshold_min'], 'values' => self::capValues($id)];
                Database::query('UPDATE cap_brackets SET threshold_min = ?, updated_at = ? WHERE id = ?', [$threshold, $now, $id]);
            }
            Database::query('DELETE FROM cap_bracket_values WHERE bracket_id = ?', [$id]);
            foreach ($values as $lid => $v) {
                Database::query('INSERT INTO cap_bracket_values (bracket_id, salary_level_id, cap_amount) VALUES (?, ?, ?)', [$id, $lid, $v]);
            }
            ActivityLog::record(
                $before === null ? 'compta.cap_bracket_add' : 'compta.cap_bracket_edit', 'cap_brackets', $id,
                $before, ['threshold_min' => $threshold, 'values' => $values],
                'Palier de plafond ' . ($before === null ? 'ajouté' : 'modifié') . ' : dès ' . fmt_amount($threshold)
            );
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $before === null ? 'Palier de plafond ajouté.' : 'Palier de plafond modifié.';
    }

    private static function capValues(int $bracketId): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT * FROM cap_bracket_values WHERE bracket_id = ?', [$bracketId]) as $v) {
            $out[(int) $v['salary_level_id']] = $v['cap_amount'] === null ? null : (int) $v['cap_amount'];
        }
        return $out;
    }

    /** Met un palier de plafond à la corbeille ($kind : cap ; « tax » : ancien barème). */
    public static function deleteBracket(array $actor, string $kind, int $id): string
    {
        self::assertBrackets();
        $table = $kind === 'tax' ? 'tax_brackets' : 'cap_brackets';
        $row = Database::fetch("SELECT * FROM $table WHERE id = ? AND deleted_at IS NULL", [$id]);
        if ($row === null) {
            throw new DomainException('Palier introuvable.');
        }
        Database::query("UPDATE $table SET deleted_at = ? WHERE id = ?", [now(), $id]);
        ActivityLog::record('compta.' . $kind . '_bracket_delete', $table, $id, ['deleted_at' => null], ['deleted_at' => now()],
            'Palier ' . ($kind === 'tax' ? 'd\'impôt' : 'de plafond') . ' supprimé (' . ($kind === 'tax' ? 'jusqu\'à ' : 'dès ') . fmt_amount((int) $row['threshold_min']) . ')');
        return 'Palier supprimé. Il reste restaurable en bas du panneau.';
    }

    public static function restoreBracket(array $actor, string $kind, int $id): string
    {
        self::assertBrackets();
        $table = $kind === 'tax' ? 'tax_brackets' : 'cap_brackets';
        $row = Database::fetch("SELECT * FROM $table WHERE id = ? AND deleted_at IS NOT NULL", [$id]);
        if ($row === null) {
            throw new DomainException('Palier introuvable dans la corbeille.');
        }
        if (Database::value("SELECT COUNT(*) FROM $table WHERE deleted_at IS NULL AND threshold_min = ?", [(int) $row['threshold_min']])) {
            throw new DomainException('Un autre palier a déjà le seuil de ' . fmt_amount((int) $row['threshold_min']) . ' : modifie-le ou supprime-le d\'abord.');
        }
        Database::query("UPDATE $table SET deleted_at = NULL, updated_at = ? WHERE id = ?", [now(), $id]);
        ActivityLog::record('compta.' . $kind . '_bracket_restore', $table, $id, ['deleted_at' => $row['deleted_at']], ['deleted_at' => null],
            'Palier ' . ($kind === 'tax' ? 'd\'impôt' : 'de plafond') . ' restauré (' . ($kind === 'tax' ? 'jusqu\'à ' : 'dès ') . fmt_amount((int) $row['threshold_min']) . ')');
        return 'Palier restauré.';
    }

    // =========================================================================
    // Calcul d'une semaine
    // =========================================================================

    /** Prime variable : B/Q × H sous le quota, B + (H − Q) × T au-delà. Minutes → entier arrondi. */
    public static function variablePrime(int $minutes, int $quota, int $base, int $rate): int
    {
        if ($quota > 0 && $minutes < $quota) {
            return (int) round($base * $minutes / $quota);
        }
        return $base + (int) round(($minutes - $quota) * $rate / 60);
    }

    /**
     * Calcul complet d'une semaine. Semaine clôturée : valeurs figées.
     * Sinon : recalculé à partir des pointages, des saisies et des réglages.
     */
    public static function compute(array $week): array
    {
        $id = (int) $week['id'];
        $key = $id . '|' . $week['status'] . '|' . ($week['updated_at'] ?? '');
        if (isset(self::$computed[$key])) {
            return self::$computed[$key];
        }
        $result = self::isClosed($week) ? self::computeClosed($week) : self::computeLive($week);
        return self::$computed[$key] = $result;
    }

    /** Oublie les calculs gardés en mémoire (après une écriture). */
    public static function forget(): void
    {
        self::$computed = [];
    }

    /** Contrats et dépenses comptés dans la semaine (payés, cochés pendant cette semaine). */
    private static function money(array $week): array
    {
        $id = (int) $week['id'];
        $contracts = Database::fetchAll(
            'SELECT cp.*, c.party_name, c.party_type, c.direction, c.amount_per_week, c.deleted_at AS contract_deleted,
                    dw.starts_at AS due_starts_at, dw.cut_at AS due_cut_at, dw.status AS due_status,
                    a.discord_global_name, a.discord_username
             FROM contract_payments cp
             JOIN contracts c ON c.id = cp.contract_id
             JOIN weeks dw ON dw.id = cp.due_week_id
             LEFT JOIN accounts a ON a.id = cp.paid_by
             WHERE cp.is_paid = 1 AND cp.counted_week_id = ?
             ORDER BY c.direction, c.party_name',
            [$id]
        );
        $incoming = 0;
        $outgoing = 0;
        foreach ($contracts as $c) {
            if ($c['direction'] === 'incoming') {
                $incoming += (int) $c['amount'];
            } else {
                $outgoing += (int) $c['amount'];
            }
        }
        $sums = ['fixed' => 0, 'exceptional' => 0, 'donation' => 0];
        foreach (Database::fetchAll(
            'SELECT expense_type, SUM(amount) AS total FROM week_expenses
             WHERE week_id = ? AND deleted_at IS NULL AND is_paid = 1 GROUP BY expense_type',
            [$id]
        ) as $r) {
            $sums[$r['expense_type']] = (int) $r['total'];
        }
        $revenueInvoices = (int) $week['revenue_invoices'];
        return [
            'invoices'          => $revenueInvoices,
            'contracts_in'      => $incoming,
            'contracts_out'     => $outgoing,
            'fixed'             => $sums['fixed'],
            'exceptional'       => $sums['exceptional'],
            'donations'         => $sums['donation'],
            'revenue'           => $revenueInvoices + $incoming,
            'expenses_no_gifts' => $outgoing + $sums['fixed'] + $sums['exceptional'],
            'expenses'          => $outgoing + $sums['fixed'] + $sums['exceptional'] + $sums['donation'],
        ];
    }

    /** Le compte de début (A) a-t-il été saisi à la main pour cette semaine ? */
    public static function openingForced(array $week): bool
    {
        return ($week['opening_balance_forced'] ?? null) !== null;
    }

    /** Compte de début de semaine (A) et son origine (saisie manuelle prioritaire). */
    private static function openingBalance(array $week): array
    {
        [$auto, $source, $prev] = self::openingBalanceAuto($week);
        if (self::openingForced($week)) {
            return [(int) $week['opening_balance_forced'], 'manual', $prev];
        }
        return [$auto, $source, $prev];
    }

    /** Compte de début calculé automatiquement (sans la saisie manuelle). */
    public static function openingBalanceAuto(array $week): array
    {
        $prev = self::previous($week);
        if ($prev === null) {
            return [(int) $week['opening_balance'], 'start', null];
        }
        if (self::isClosed($prev)) {
            return [(int) $prev['final_balance'], 'previous', $prev];
        }
        // Semaine précédente rouverte : solde provisoire, recalculé.
        return [self::compute($prev)['F'], 'provisional', $prev];
    }

    /** Personnes concernées par la semaine [from, to[ (hors grades externes). */
    private static function weekPeopleIds(int $weekId, string $from, string $to): array
    {
        $ids = [];
        foreach (Database::fetchAll(
            "SELECT c.id FROM characters c
             JOIN grades g ON g.id = c.grade_id AND g.is_external = 0
             WHERE c.deleted_at IS NULL AND c.status IN ('active','departed','dead')
               AND (
                    EXISTS (SELECT 1 FROM employment_periods ep
                            WHERE ep.character_id = c.id AND ep.deleted_at IS NULL
                              AND ep.hired_at < ? AND (ep.left_at IS NULL OR ep.left_at >= ?))
                 OR (c.status = 'active' AND NOT EXISTS (SELECT 1 FROM employment_periods ep2 WHERE ep2.character_id = c.id AND ep2.deleted_at IS NULL))
               )",
            [$to, $from]
        ) as $r) {
            $ids[(int) $r['id']] = true;
        }
        // Quelqu'un qui a pointé dans la semaine, ou qui a déjà une ligne de salaire.
        foreach (Database::fetchAll(
            "SELECT DISTINCT s.character_id AS id FROM shifts s
             JOIN characters c ON c.id = s.character_id AND c.deleted_at IS NULL
             JOIN grades g ON g.id = c.grade_id AND g.is_external = 0
             WHERE s.deleted_at IS NULL AND s.started_at < ? AND (s.ended_at IS NULL OR s.ended_at > ?)
             UNION
             SELECT character_id AS id FROM week_salaries WHERE week_id = ?",
            [$to, $from, $weekId]
        ) as $r) {
            $ids[(int) $r['id']] = true;
        }
        return array_keys($ids);
    }

    /** Calcul en direct d'une semaine non clôturée. */
    private static function computeLive(array $week): array
    {
        $id = (int) $week['id'];
        $params = self::params($week);
        $from = (string) $week['starts_at'];
        $to = self::endOf($week);
        $fromTs = (int) strtotime($from);
        $toTs = (int) strtotime($to);

        // --- Argent de la semaine ------------------------------------------
        $money = self::money($week);
        [$A, $aSource, $prevWeek] = self::openingBalance($week);
        $B = $A + $money['revenue'] - $money['expenses'];
        // Solde réel appliqué (motif obligatoire) : B prend la valeur du compte en jeu.
        if (self::realApplied($week)) {
            $B = (int) $week['real_balance'];
        }
        // Base du plafond (C) : paramétrable, lue avant les salaires et les impôts.
        $C = TaxRules::evaluate($params['fiscal']['cap']['base'], self::componentValues($money, $A, self::realApplied($week) ? $B - ($A + $money['revenue'] - $money['expenses']) : 0));
        $capBracket = self::pickCap($params, $C);

        // --- Personnes ---------------------------------------------------------
        $cids = self::weekPeopleIds($id, $from, $to);
        $chars = [];
        if ($cids !== []) {
            $in = implode(',', array_fill(0, count($cids), '?'));
            foreach (Database::fetchAll(
                "SELECT c.id, c.account_id, c.first_name, c.last_name, c.status, c.grade_id, a.avatar_url
                 FROM characters c LEFT JOIN accounts a ON a.id = c.account_id WHERE c.id IN ($in)",
                $cids
            ) as $c) {
                $chars[(int) $c['id']] = $c;
            }
        }
        $inputs = [];
        foreach (Database::fetchAll('SELECT * FROM week_salaries WHERE week_id = ?', [$id]) as $r) {
            $inputs[(int) $r['character_id']] = $r;
        }
        $seconds = Garage::workedSeconds($cids, $fromTs, $toTs);

        $periods = [];
        $history = [];
        $commend = [];
        $warnMalus = [];
        if ($cids !== []) {
            $in = implode(',', array_fill(0, count($cids), '?'));
            foreach (Database::fetchAll(
                "SELECT * FROM employment_periods WHERE deleted_at IS NULL AND character_id IN ($in) ORDER BY hired_at, id",
                $cids
            ) as $p) {
                $periods[(int) $p['character_id']][] = $p;
            }
            foreach (Database::fetchAll(
                "SELECT character_id, grade_id, starts_at FROM character_grade_history WHERE character_id IN ($in) ORDER BY starts_at, id",
                $cids
            ) as $h) {
                $history[(int) $h['character_id']][] = $h;
            }
            foreach (Database::fetchAll(
                "SELECT character_id, SUM(bonus_amount) AS total, COUNT(*) AS n FROM commendations
                 WHERE week_id = ? AND deleted_at IS NULL AND bonus_amount <> 0 AND character_id IN ($in) GROUP BY character_id",
                array_merge([$id], $cids)
            ) as $r) {
                $commend[(int) $r['character_id']] = (int) $r['total'];
            }
            foreach (Database::fetchAll(
                "SELECT character_id, SUM(malus_amount) AS total FROM warnings
                 WHERE week_id = ? AND deleted_at IS NULL AND malus_amount <> 0 AND character_id IN ($in) GROUP BY character_id",
                array_merge([$id], $cids)
            ) as $r) {
                $warnMalus[(int) $r['character_id']] = (int) $r['total'];
            }
        }

        // Jours ratés (malus de quota), seulement si le malus est activé.
        $missed = [];
        if (!empty($params['malus_enabled']) && (int) $params['malus_amount'] > 0 && $cids !== []) {
            foreach (Hours::cellsBetween(Hours::peopleByIds($cids), $from, $to, isset($params['daily_quota']) ? (int) $params['daily_quota'] : null) as $cid => $cells) {
                $missed[$cid] = count(array_filter($cells, fn ($c) => $c['status'] === 'missed'));
            }
        }

        $rows = [];
        foreach ($cids as $cid) {
            $c = $chars[$cid] ?? null;
            if ($c === null) {
                continue;
            }
            // Situation d'embauche sur la semaine.
            $staffStatus = 'active';
            $payDeparture = null;
            $leftAt = null;
            $periodId = null;
            $list = $periods[$cid] ?? [];
            if ($list !== []) {
                $latest = null;
                foreach ($list as $per) {
                    if ((string) $per['hired_at'] < $to) {
                        $latest = $per;
                    }
                }
                if ($latest === null && !isset($inputs[$cid]) && ($seconds[$cid] ?? 0) === 0) {
                    continue; // embauché après la coupure
                }
                if ($latest !== null) {
                    $periodId = (int) $latest['id'];
                    if ($latest['left_at'] !== null && (string) $latest['left_at'] < $to) {
                        if ((string) $latest['left_at'] < $from && !isset($inputs[$cid]) && ($seconds[$cid] ?? 0) === 0) {
                            continue; // parti avant la semaine
                        }
                        $leftAt = (string) $latest['left_at'];
                        $staffStatus = (string) ($latest['departure_reason'] ?? 'fired');
                        $payDeparture = $staffStatus === 'dead' ? false : ((int) ($latest['pay_last_week'] ?? 1) === 1);
                    }
                }
            }

            // Grade en vigueur à la fin de la semaine (ou au départ).
            $ref = $leftAt !== null && $leftAt < $to ? $leftAt : $to;
            $gradeId = $c['grade_id'] === null ? null : (int) $c['grade_id'];
            foreach ($history[$cid] ?? [] as $h) {
                if ((string) $h['starts_at'] <= $ref) {
                    $gradeId = (int) $h['grade_id'];
                }
            }
            $g = $gradeId !== null ? ($params['grades'][$gradeId] ?? null) : null;
            if ($g === null) {
                continue; // grade externe ou inconnu : hors compta
            }

            $minutes = intdiv($seconds[$cid] ?? 0, 60);
            $in = $inputs[$cid] ?? null;
            $fixedAmount = null;
            $fixedSource = null;
            if ($g['pay_mode'] === 'fixed') {
                if ($in !== null && $in['fixed_amount'] !== null) {
                    $fixedAmount = (int) $in['fixed_amount'];
                    $fixedSource = 'input';
                } elseif ($g['default_fixed'] !== null) {
                    $fixedAmount = (int) $g['default_fixed'];
                    $fixedSource = 'default';
                }
                $prime = $fixedAmount ?? 0;
            } else {
                $prime = self::variablePrime($minutes, $g['quota_minutes'], $g['base_amount'], $g['rate_per_hour']);
            }
            $bonus = $in !== null ? (int) $in['bonus_amount'] : 0;
            $comm = $commend[$cid] ?? 0;
            $malusW = $warnMalus[$cid] ?? 0;
            $missedDays = $missed[$cid] ?? 0;
            $malusQ = $g['subject_to_slot'] === 1 && !empty($params['malus_enabled']) ? $missedDays * (int) $params['malus_amount'] : 0;
            $calculated = max(0, $prime + $bonus + $comm - $malusW - $malusQ);
            $forced = $in !== null && $in['forced_amount'] !== null ? (int) $in['forced_amount'] : null;
            $gross = $forced ?? $calculated;

            $cap = null;
            if ($capBracket !== null && $g['level_id'] !== null) {
                $cap = $capBracket['values'][(string) $g['level_id']] ?? null;
            }
            $cancelled = $payDeparture === false;
            // Montant forcé « hors plafond » : versé tel quel, même au-dessus du plafond.
            $overCap = $forced !== null && (int) ($in['forced_over_cap'] ?? 0) === 1;
            $paid = $cancelled ? 0 : ($cap === null || $overCap ? $gross : min($gross, (int) $cap));
            $surplus = $cancelled ? 0 : $gross - $paid;

            $rows[$cid] = [
                'cid'           => $cid,
                'name'          => trim($c['first_name'] . ' ' . $c['last_name']),
                'account_id'    => $c['account_id'] === null ? null : (int) $c['account_id'],
                'avatar_url'    => $c['avatar_url'],
                'period_id'     => $periodId,
                'grade_id'      => $gradeId,
                'grade_name'    => $g['name'],
                'grade_color'   => $g['color'],
                'grade_position'=> $g['position'],
                'pole_id'       => $g['pole_id'],
                'is_direction'  => (int) $g['is_direction'],
                'level_id'      => $g['level_id'],
                'level_name'    => $g['level_id'] !== null ? ($params['levels'][$g['level_id']] ?? '') : '',
                'pay_mode'      => $g['pay_mode'],
                'minutes'       => $minutes,
                'quota'         => $g['quota_minutes'],
                'base'          => $g['base_amount'],
                'rate'          => $g['rate_per_hour'],
                'fixed_amount'  => $fixedAmount,
                'fixed_source'  => $fixedSource,
                'prime'         => $prime,
                'bonus'         => $bonus,
                'bonus_note'    => $in['bonus_note'] ?? null,
                'commendation'  => $comm,
                'malus_warnings'=> $malusW,
                'malus_quota'   => $malusQ,
                'missed_days'   => $missedDays,
                'calculated'    => $calculated,
                'forced'        => $forced,
                'forced_reason' => $in['forced_reason'] ?? null,
                'forced_over_cap' => $overCap,
                'gross'         => $gross,
                'cap'           => $cap === null ? null : (int) $cap,
                'paid'          => $paid,
                'surplus'       => $surplus,
                'staff_status'  => $staffStatus,
                'pay_departure' => $payDeparture,
                'cancelled'     => $cancelled,
                'left_at'       => $leftAt,
            ];
        }
        uasort($rows, fn ($a, $b) => [$a['grade_position'], $a['name']] <=> [$b['grade_position'], $b['name']]);

        return self::finish($week, $params, $money, $A, $aSource, $prevWeek, $B, $C, $capBracket, $rows);
    }

    /** Calcul d'une semaine clôturée : relu tel qu'il a été figé. */
    private static function computeClosed(array $week): array
    {
        $params = self::params($week);
        $money = self::money($week);
        $rows = [];
        foreach (Database::fetchAll(
            'SELECT ws.*, c.first_name, c.last_name, c.account_id, a.avatar_url
             FROM week_salaries ws
             JOIN characters c ON c.id = ws.character_id
             LEFT JOIN accounts a ON a.id = c.account_id
             WHERE ws.week_id = ?',
            [(int) $week['id']]
        ) as $r) {
            $gid = $r['grade_id'] === null ? null : (int) $r['grade_id'];
            $g = $gid !== null ? ($params['grades'][$gid] ?? null) : null;
            $cancelled = $r['pay_departure_week'] !== null && (int) $r['pay_departure_week'] === 0;
            $rows[(int) $r['character_id']] = [
                'cid'           => (int) $r['character_id'],
                'name'          => trim($r['first_name'] . ' ' . $r['last_name']),
                'account_id'    => $r['account_id'] === null ? null : (int) $r['account_id'],
                'avatar_url'    => $r['avatar_url'],
                'period_id'     => $r['employment_period_id'] === null ? null : (int) $r['employment_period_id'],
                'grade_id'      => $gid,
                'grade_name'    => $g['name'] ?? '—',
                'grade_color'   => $g['color'] ?? '#6b7280',
                'grade_position'=> $g['position'] ?? 999,
                'pole_id'       => $r['pole_id'] === null ? null : (int) $r['pole_id'],
                'is_direction'  => (int) $r['is_direction'],
                'level_id'      => $r['salary_level_id'] === null ? null : (int) $r['salary_level_id'],
                'level_name'    => $r['salary_level_id'] !== null ? ($params['levels'][(int) $r['salary_level_id']] ?? '') : '',
                'pay_mode'      => (string) $r['pay_mode'],
                'minutes'       => (int) $r['minutes_worked'],
                'quota'         => (int) $r['quota_minutes'],
                'base'          => (int) $r['base_amount'],
                'rate'          => (int) $r['rate_per_hour'],
                'fixed_amount'  => $r['fixed_amount'] === null ? null : (int) $r['fixed_amount'],
                'fixed_source'  => $r['fixed_amount'] === null ? null : 'input',
                'prime'         => (int) $r['prime_amount'],
                'bonus'         => (int) $r['bonus_amount'],
                'bonus_note'    => $r['bonus_note'],
                'commendation'  => (int) $r['commendation_amount'],
                'malus_warnings'=> (int) $r['malus_warnings'],
                'malus_quota'   => (int) $r['malus_quota'],
                'missed_days'   => (int) ($params['malus_amount'] ?? 0) > 0 ? intdiv((int) $r['malus_quota'], max(1, (int) $params['malus_amount'])) : 0,
                'calculated'    => (int) $r['calculated_amount'],
                'forced'        => $r['forced_amount'] === null ? null : (int) $r['forced_amount'],
                'forced_reason' => $r['forced_reason'],
                'forced_over_cap' => $r['forced_amount'] !== null && (int) ($r['forced_over_cap'] ?? 0) === 1,
                'gross'         => $r['forced_amount'] === null ? (int) $r['calculated_amount'] : (int) $r['forced_amount'],
                'cap'           => $r['cap_amount'] === null ? null : (int) $r['cap_amount'],
                'paid'          => (int) $r['paid_amount'],
                'surplus'       => (int) $r['surplus_amount'],
                'staff_status'  => (string) $r['staff_status'],
                'pay_departure' => $r['pay_departure_week'] === null ? null : (int) $r['pay_departure_week'] === 1,
                'cancelled'     => $cancelled,
                'left_at'       => null,
            ];
        }
        uasort($rows, fn ($a, $b) => [$a['grade_position'], $a['name']] <=> [$b['grade_position'], $b['name']]);

        $A = self::openingForced($week) ? (int) $week['opening_balance_forced'] : (int) $week['opening_balance'];
        $B = (int) $week['balance_theoretical'];
        $C = (int) $week['cap_base'];
        $capBracket = self::pickCap($params, $C);
        $result = self::finish($week, $params, $money, $A, self::openingForced($week) ? 'manual' : 'frozen', self::previous($week), $B, $C, $capBracket, $rows);
        // Valeurs figées : elles font foi même si un calcul refait donnerait autre chose.
        $result['D'] = (int) $week['balance_after_salaries'];
        $result['tax_rate'] = $week['tax_rate'] === null ? null : (float) $week['tax_rate'];
        $result['E'] = (int) $week['tax_amount'];
        $result['F'] = (int) $week['final_balance'];
        $result['salaries_paid'] = (int) $week['salaries_paid'];
        $result['surplus'] = (int) $week['salaries_surplus'];
        // Détail des impôts figé à la clôture ; avant les règles paramétrables : une seule ligne.
        $detail = !empty($week['tax_detail']) ? json_decode((string) $week['tax_detail'], true) : null;
        if (is_array($detail)) {
            $result['taxes'] = $detail;
        } elseif (array_sum(array_column($result['taxes'], 'amount')) !== $result['E']) {
            $result['taxes'] = [[
                'key' => 'legacy', 'name' => 'Impôt', 'base' => $result['D'], 'lookup_base' => $result['D'], 'taxed_base' => $result['D'],
                'bracket' => null, 'outside' => false, 'rate' => $result['tax_rate'], 'slices' => [], 'fixed' => 0, 'raw' => 0,
                'amount' => $result['E'], 'notes' => ['valeur figée à la clôture'],
            ]];
        }
        $result['values']['taxes_total'] = $result['E'];
        $result['kpi']['tax'] = $result['E'];
        $result['kpi']['final'] = $result['F'];
        $result['kpi']['variation'] = $result['F'] - $A;
        $result['kpi_fields'] = self::kpiFields($params, $result['values']);
        // L'écart se mesure sur B (solde théorique : avant salaires et impôt), c'est ce que montre le compte en jeu.
        return $result;
    }

    /** Le solde réel en jeu remplace-t-il le solde théorique B pour cette semaine ? */
    public static function realApplied(array $week): bool
    {
        return $week['real_balance'] !== null && ($week['real_balance_reason'] ?? null) !== null;
    }

    /** Montants de la semaine utilisables dans les bases (avant salaires et impôts). */
    public static function componentValues(array $money, int $A, int $cashError): array
    {
        return [
            'A'             => $A,
            'invoices'      => (int) $money['invoices'],
            'contracts_in'  => (int) $money['contracts_in'],
            'cash_error'    => $cashError,
            'contracts_out' => (int) $money['contracts_out'],
            'fixed'         => (int) $money['fixed'],
            'exceptional'   => (int) $money['exceptional'],
            'donations'     => (int) $money['donations'],
        ];
    }

    /** Champs du formulaire d'impôts : [[label, hint, value, base], …]. */
    public static function kpiFields(array $params, array $values): array
    {
        $out = [];
        foreach ($params['fiscal']['kpi'] as $k) {
            $out[] = ['label' => $k['label'], 'hint' => $k['hint'] !== '' ? $k['hint'] : TaxRules::describeBase($k['base']), 'value' => TaxRules::evaluate($k['base'], $values), 'base' => $k['base']];
        }
        return $out;
    }

    /** Termine le calcul : salaires versés, D, impôt, F, KPI. */
    private static function finish(array $week, array $params, array $money, int $A, string $aSource, ?array $prevWeek, int $B, int $C, ?array $capBracket, array $rows): array
    {
        $paid = 0;
        $surplus = 0;
        $dir = 0;
        $staff = 0;
        $minutes = 0;
        $worked = 0;
        foreach ($rows as $r) {
            $paid += $r['paid'];
            $surplus += $r['surplus'];
            if ($r['is_direction'] === 1) {
                $dir += $r['paid'];
            } else {
                $staff += $r['paid'];
            }
            $minutes += $r['minutes'];
            if ($r['minutes'] > 0) {
                $worked++;
            }
        }
        $D = $B - $paid;
        // Impôts : bases, barèmes et modes de lecture paramétrables (TaxRules).
        $cashError = self::realApplied($week) ? (int) $week['real_balance'] - ($A + $money['revenue'] - $money['expenses']) : 0;
        $values = self::componentValues($money, $A, $cashError) + ['salaries_dir' => $dir, 'salaries_staff' => $staff];
        [$E, $taxes] = TaxRules::computeAll($params['fiscal'], $values);
        $values['taxes_total'] = $E;
        $F = $D - $E;
        $single = count($taxes) === 1 ? $taxes[0] : null;
        $taxBracket = $single !== null && $single['bracket'] !== null ? ['threshold' => $single['bracket']['threshold'], 'rate' => $single['rate']] : null;

        return [
            'week'          => $week,
            'params'        => $params,
            'money'         => $money,
            'rows'          => $rows,
            'A'             => $A,
            'a_source'      => $aSource,
            'prev'          => $prevWeek,
            'B'             => $B,
            'C'             => $C,
            'cap_bracket'   => $capBracket,
            'salaries_paid' => $paid,
            'surplus'       => $surplus,
            'D'             => $D,
            'tax_bracket'   => $taxBracket,
            // Taux affiché : celui de l'impôt quand il n'y en a qu'un, sinon aucun (voir le détail).
            'tax_rate'      => $single !== null && $single['rate'] !== null ? (float) $single['rate'] : null,
            'taxes'         => $taxes,
            'values'        => $values,
            'kpi_fields'    => self::kpiFields($params, $values),
            'E'             => $E,
            'F'             => $F,
            // Écart : solde réel − solde théorique calculé (A + recettes − dépenses), même si le réel a été appliqué.
            'B_calc'        => $A + $money['revenue'] - $money['expenses'],
            'real_applied'  => self::realApplied($week),
            // Erreur de caisse : différence entre le solde réel appliqué et le solde calculé (0 sinon).
            'cash_error'    => self::realApplied($week) ? (int) $week['real_balance'] - ($A + $money['revenue'] - $money['expenses']) : 0,
            'gap'           => $week['real_balance'] === null ? null : (int) $week['real_balance'] - ($A + $money['revenue'] - $money['expenses']),
            'kpi'           => [
                'revenue'          => $money['revenue'],
                'bank_before'      => $C,
                'salaries_dir'     => $dir,
                'salaries_staff'   => $staff,
                'expenses'         => $money['expenses_no_gifts'],
                'donations'        => $money['donations'],
                'minutes'          => $minutes,
                'workers'          => $worked,
                'average'          => $worked > 0 ? intdiv($minutes, $worked) : 0,
                'tax'              => $E,
                'final'            => $F,
                'variation'        => $F - $A,
            ],
        ];
    }

    // =========================================================================
    // Saisies de la semaine (CA, solde réel, primes, bonus, montant forcé)
    // =========================================================================

    private static function touch(int $weekId): void
    {
        Database::query('UPDATE weeks SET updated_at = ? WHERE id = ?', [now(), $weekId]);
        self::forget();
    }

    public static function setRevenue(array $actor, int $weekId, string $raw): string
    {
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if (!Permissions::can('compta.edit')) {
            throw new DomainException('Ton grade ne te permet pas de saisir le CA.');
        }
        $amount = parse_amount($raw);
        if ($amount === null) {
            throw new FormError(['revenue_invoices' => 'Le CA est un nombre entier (ex. 2 200 000).']);
        }
        $old = (int) $week['revenue_invoices'];
        if ($old === $amount) {
            return 'Aucun changement.';
        }
        Database::query('UPDATE weeks SET revenue_invoices = ?, updated_at = ? WHERE id = ?', [$amount, now(), $weekId]);
        self::forget();
        ActivityLog::record('compta.revenue', 'weeks', $weekId, ['revenue_invoices' => $old], ['revenue_invoices' => $amount],
            'CA des factures (' . self::shortLabel($week) . ') : ' . fmt_amount($old) . ' → ' . fmt_amount($amount));
        return 'CA des factures enregistré : ' . fmt_amount($amount) . '.';
    }

    public static function setRealBalance(array $actor, int $weekId, string $raw): string
    {
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if (!Permissions::can('compta.edit')) {
            throw new DomainException('Ton grade ne te permet pas de modifier la compta.');
        }
        $value = trim($raw) === '' ? null : self::parseSigned($raw);
        if (trim($raw) !== '' && $value === null) {
            throw new FormError(['real_balance' => 'Un nombre entier, ou vide.']);
        }
        $old = $week['real_balance'] === null ? null : (int) $week['real_balance'];
        if ($old === $value) {
            return 'Aucun changement.';
        }
        $oldReason = $week['real_balance_reason'] ?? null;
        $newReason = $value === null ? null : $oldReason;
        Database::query('UPDATE weeks SET real_balance = ?, real_balance_reason = ?, updated_at = ? WHERE id = ?', [$value, $newReason, now(), $weekId]);
        self::forget();
        ActivityLog::record('compta.real_balance', 'weeks', $weekId, ['real_balance' => $old, 'real_balance_reason' => $oldReason], ['real_balance' => $value, 'real_balance_reason' => $newReason],
            'Solde réel en jeu (' . self::shortLabel($week) . ') : ' . ($value === null ? 'effacé' : self::fmtSigned($value)));
        return $value === null ? 'Solde réel effacé.' : 'Solde réel enregistré.' . ($newReason !== null ? ' Il reste appliqué comme solde théorique B.' : '');
    }

    /**
     * Applique (ou retire) le solde réel en jeu comme solde théorique B : en cas
     * d'écart, la compta repart du vrai montant du compte. Motif obligatoire.
     */
    public static function applyRealBalance(array $actor, int $weekId, bool $apply, string $reason): string
    {
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if (!Permissions::can('compta.force_amount')) {
            throw new DomainException('Ton grade ne te permet pas de forcer un montant.');
        }
        if ($apply && $week['real_balance'] === null) {
            throw new DomainException('Saisis d\'abord le solde réel en jeu.');
        }
        $old = $week['real_balance_reason'] ?? null;
        if ($apply) {
            $reason = trim($reason);
            if ($reason === '') {
                throw new FormError(['real_reason' => 'Le motif est obligatoire.']);
            }
            if (mb_strlen($reason) > 500) {
                throw new FormError(['real_reason' => '500 caractères au maximum.']);
            }
            $new = $reason;
        } else {
            if ($old === null) {
                return 'Aucun changement.';
            }
            $new = null;
        }
        Database::query('UPDATE weeks SET real_balance_reason = ?, updated_at = ? WHERE id = ?', [$new, now(), $weekId]);
        self::forget();
        ActivityLog::record('compta.real_balance_apply', 'weeks', $weekId, ['real_balance_reason' => $old], ['real_balance_reason' => $new],
            $apply
                ? 'Solde réel appliqué comme solde théorique B (' . self::shortLabel($week) . ') : ' . self::fmtSigned((int) $week['real_balance'])
                : 'Retour au solde théorique calculé (' . self::shortLabel($week) . ')',
            $apply ? $new : null
        );
        return $apply
            ? 'Solde réel appliqué : B = ' . self::fmtSigned((int) $week['real_balance']) . '. Salaires plafonnés, impôt et solde final sont recalculés à partir de ce montant.'
            : 'Retour au solde théorique calculé.';
    }

    /**
     * Modifie (ou remet en automatique) le compte de début de semaine A.
     * Par défaut, A suit le solde final de la semaine précédente ; une saisie
     * manuelle (motif obligatoire) le remplace. Valeur vide = retour au calcul.
     */
    public static function setOpeningBalance(array $actor, int $weekId, string $raw, string $reason): string
    {
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if (!Permissions::can('compta.force_amount')) {
            throw new DomainException('Ton grade ne te permet pas de modifier le compte de début de semaine.');
        }
        $old = self::openingForced($week) ? (int) $week['opening_balance_forced'] : null;
        $oldReason = $week['opening_balance_reason'] ?? null;
        if (trim($raw) === '') {
            $value = null;
            $reason = null;
        } else {
            $value = self::parseSigned($raw);
            if ($value === null) {
                throw new FormError(['opening_balance_forced' => 'Un nombre entier (ex. 1 230 515), ou vide pour revenir au calcul.']);
            }
            $reason = trim($reason);
            if ($reason === '') {
                throw new FormError(['opening_reason' => 'Le motif est obligatoire.']);
            }
            if (mb_strlen($reason) > 500) {
                throw new FormError(['opening_reason' => '500 caractères au maximum.']);
            }
        }
        if ($old === $value && $oldReason === $reason) {
            return 'Aucun changement.';
        }
        Database::query('UPDATE weeks SET opening_balance_forced = ?, opening_balance_reason = ?, updated_at = ? WHERE id = ?', [$value, $reason, now(), $weekId]);
        self::forget();
        $auto = self::openingBalanceAuto($week)[0];
        ActivityLog::record('compta.opening_balance', 'weeks', $weekId,
            ['opening_balance_forced' => $old, 'opening_balance_reason' => $oldReason],
            ['opening_balance_forced' => $value, 'opening_balance_reason' => $reason],
            $value === null
                ? 'Compte de début (' . self::shortLabel($week) . ') : retour au calcul (' . self::fmtSigned($auto) . ')'
                : 'Compte de début (' . self::shortLabel($week) . ') modifié : ' . self::fmtSigned($value) . ' au lieu de ' . self::fmtSigned($auto),
            $reason
        );
        return $value === null
            ? 'Compte de début remis en automatique : ' . self::fmtSigned($auto) . '.'
            : 'Compte de début modifié : A = ' . self::fmtSigned($value) . '. Toute la semaine est recalculée à partir de ce montant.';
    }

    /** Ligne de salaire d'un personnage pour la semaine (créée vide si besoin). */
    private static function salaryRow(int $weekId, int $characterId): array
    {
        $row = Database::fetch('SELECT * FROM week_salaries WHERE week_id = ? AND character_id = ?', [$weekId, $characterId]);
        if ($row !== null) {
            return $row;
        }
        $c = Database::fetch(
            'SELECT c.grade_id, g.pay_mode FROM characters c LEFT JOIN grades g ON g.id = c.grade_id WHERE c.id = ?',
            [$characterId]
        ) ?? throw new DomainException('Employé introuvable.');
        Database::query(
            'INSERT INTO week_salaries (week_id, character_id, grade_id, pay_mode, created_at) VALUES (?, ?, ?, ?, ?)',
            [$weekId, $characterId, $c['grade_id'], $c['pay_mode'] ?? 'variable', now()]
        );
        return Database::fetch('SELECT * FROM week_salaries WHERE id = ?', [Database::lastId()]);
    }

    /** L'employé fait-il partie de la semaine ? Renvoie sa ligne calculée. */
    public static function personRow(array $week, int $characterId): array
    {
        $row = self::compute($week)['rows'][$characterId] ?? null;
        if ($row === null) {
            throw new DomainException('Cet employé ne fait pas partie de cette semaine.');
        }
        return $row;
    }

    /** Prime fixe, bonus et sa note (compta.edit). */
    public static function saveSalaryInputs(array $actor, int $weekId, int $characterId, array $post): string
    {
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if (!Permissions::can('compta.edit')) {
            throw new DomainException('Ton grade ne te permet pas de saisir les primes et bonus.');
        }
        $person = self::personRow($week, $characterId);
        $errors = [];
        $fixed = null;
        if ($person['pay_mode'] === 'fixed') {
            $raw = trim((string) ($post['fixed_amount'] ?? ''));
            $fixed = $raw === '' ? null : parse_amount($raw);
            if ($raw !== '' && $fixed === null) {
                $errors['fixed_amount'] = 'La prime fixe est un nombre entier.';
            }
        }
        $rawBonus = trim((string) ($post['bonus_amount'] ?? ''));
        $bonus = $rawBonus === '' ? 0 : parse_amount($rawBonus);
        if ($bonus === null) {
            $errors['bonus_amount'] = 'Le bonus est un nombre entier.';
        }
        $note = trim((string) ($post['bonus_note'] ?? ''));
        if (mb_strlen($note) > 255) {
            $errors['bonus_note'] = '255 caractères au maximum.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $row = self::salaryRow($weekId, $characterId);
        $before = ['fixed_amount' => $row['fixed_amount'] === null ? null : (int) $row['fixed_amount'], 'bonus_amount' => (int) $row['bonus_amount'], 'bonus_note' => $row['bonus_note']];
        $after = ['fixed_amount' => $person['pay_mode'] === 'fixed' ? $fixed : $before['fixed_amount'], 'bonus_amount' => $bonus, 'bonus_note' => $note === '' ? null : $note];
        if ($before === $after) {
            return 'Aucun changement.';
        }
        Database::query(
            'UPDATE week_salaries SET fixed_amount = ?, bonus_amount = ?, bonus_note = ?, updated_at = ? WHERE id = ?',
            [$after['fixed_amount'], $after['bonus_amount'], $after['bonus_note'], now(), (int) $row['id']]
        );
        self::touch($weekId);
        ActivityLog::record('compta.salary_inputs', 'week_salaries', (int) $row['id'], $before, $after,
            'Prime / bonus de ' . $person['name'] . ' (' . self::shortLabel($week) . ')');
        return 'Saisie enregistrée pour ' . $person['name'] . '.';
    }

    /** Force (ou rétablit, montant vide) le salaire d'un employé. Motif obligatoire. */
    public static function forceAmount(array $actor, int $weekId, int $characterId, string $raw, string $reason, bool $overCap = false): string
    {
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if (!Permissions::can('compta.force_amount')) {
            throw new DomainException('Ton grade ne te permet pas de forcer un montant.');
        }
        $person = self::personRow($week, $characterId);
        $raw = trim($raw);
        $amount = $raw === '' ? null : parse_amount($raw);
        $errors = [];
        if ($raw !== '' && $amount === null) {
            $errors['forced_amount'] = 'Un nombre entier, ou vide pour revenir au montant calculé.';
        }
        $reason = trim($reason);
        if ($reason === '') {
            $errors['forced_reason'] = 'Le motif est obligatoire.';
        } elseif (mb_strlen($reason) > 500) {
            $errors['forced_reason'] = '500 caractères au maximum.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $row = self::salaryRow($weekId, $characterId);
        $old = $row['forced_amount'] === null ? null : (int) $row['forced_amount'];
        $oldOver = (int) ($row['forced_over_cap'] ?? 0);
        $newOver = $amount !== null && $overCap ? 1 : 0;
        if ($old === $amount && $oldOver === $newOver) {
            return 'Aucun changement.';
        }
        Database::query(
            'UPDATE week_salaries SET forced_amount = ?, forced_reason = ?, forced_over_cap = ?, updated_at = ? WHERE id = ?',
            [$amount, $amount === null ? null : $reason, $newOver, now(), (int) $row['id']]
        );
        self::touch($weekId);
        ActivityLog::record('compta.force_amount', 'week_salaries', (int) $row['id'],
            ['forced_amount' => $old, 'forced_reason' => $row['forced_reason'], 'forced_over_cap' => $oldOver],
            ['forced_amount' => $amount, 'forced_reason' => $amount === null ? null : $reason, 'forced_over_cap' => $newOver],
            'Salaire de ' . $person['name'] . ' ' . ($amount === null ? 'rétabli au montant calculé' : 'forcé à ' . fmt_amount($amount) . ($newOver === 1 ? ' hors plafond' : '')),
            $reason
        );
        if ($amount === null) {
            return 'Le salaire de ' . $person['name'] . ' revient au montant calculé.';
        }
        return 'Salaire de ' . $person['name'] . ' forcé à ' . fmt_amount($amount)
            . ($newOver === 1 ? ', versé en entier même au-dessus du plafond.' : ' (le plafond s\'applique toujours).');
    }

    // =========================================================================
    // Contrats
    // =========================================================================

    public static function contract(int $id, bool $withDeleted = false): ?array
    {
        return Database::fetch('SELECT * FROM contracts WHERE id = ?' . ($withDeleted ? '' : ' AND deleted_at IS NULL'), [$id]);
    }

    public static function contracts(bool $deleted = false): array
    {
        return Database::fetchAll(
            'SELECT * FROM contracts WHERE deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . "
             ORDER BY CASE status WHEN 'active' THEN 1 WHEN 'suspended' THEN 2 WHEN 'ended' THEN 3 ELSE 4 END, direction, party_name"
        );
    }

    /** Le contrat est-il dû pour cette semaine (actif sur une partie de la semaine) ? */
    public static function isDue(array $contract, array $week): bool
    {
        if ($contract['deleted_at'] !== null || $contract['status'] === 'suspended') {
            return false;
        }
        $first = substr((string) $week['starts_at'], 0, 10);
        $last = substr(self::endOf($week), 0, 10);
        if ((string) $contract['start_date'] > $last) {
            return false;
        }
        return $contract['end_date'] === null || (string) $contract['end_date'] >= $first;
    }

    /** Contrats dus pour la semaine, avec leur échéance (payée ou non). */
    public static function weekContracts(array $week): array
    {
        $out = [];
        $payments = [];
        foreach (Database::fetchAll(
            'SELECT cp.*, cw.starts_at AS counted_starts_at, cw.cut_at AS counted_cut_at, cw.status AS counted_status,
                    a.discord_global_name, a.discord_username
             FROM contract_payments cp
             LEFT JOIN weeks cw ON cw.id = cp.counted_week_id
             LEFT JOIN accounts a ON a.id = cp.paid_by
             WHERE cp.due_week_id = ?',
            [(int) $week['id']]
        ) as $p) {
            $payments[(int) $p['contract_id']] = $p;
        }
        foreach (Database::fetchAll('SELECT * FROM contracts ORDER BY direction, party_name') as $c) {
            $p = $payments[(int) $c['id']] ?? null;
            if (!self::isDue($c, $week) && !($p !== null && (int) $p['is_paid'] === 1)) {
                continue;
            }
            $out[] = ['contract' => $c, 'payment' => $p];
        }
        return $out;
    }

    /** Arriérés réglés cette semaine : paiements cochés ici pour une autre semaine due. */
    public static function arrearsPaidIn(array $week): array
    {
        return Database::fetchAll(
            'SELECT cp.*, c.party_name, c.direction, dw.starts_at AS due_starts_at, dw.cut_at AS due_cut_at, dw.status AS due_status
             FROM contract_payments cp
             JOIN contracts c ON c.id = cp.contract_id
             JOIN weeks dw ON dw.id = cp.due_week_id
             WHERE cp.is_paid = 1 AND cp.counted_week_id = ? AND cp.due_week_id <> ?
             ORDER BY dw.starts_at, c.party_name',
            [(int) $week['id'], (int) $week['id']]
        );
    }

    /**
     * Impayés : pour chaque contrat, les semaines dues sans paiement coché.
     * 'late' = semaines clôturées non payées (retard), 'current' = semaine en cours non payée.
     */
    public static function unpaid(): array
    {
        $weeks = Database::fetchAll('SELECT * FROM weeks ORDER BY starts_at, id');
        if ($weeks === []) {
            return [];
        }
        $paid = [];
        foreach (Database::fetchAll('SELECT contract_id, due_week_id FROM contract_payments WHERE is_paid = 1') as $p) {
            $paid[(int) $p['contract_id']][(int) $p['due_week_id']] = true;
        }
        $out = [];
        foreach (self::contracts() as $c) {
            $list = [];
            $late = 0;
            foreach ($weeks as $w) {
                if (!self::isDue($c, $w) || isset($paid[(int) $c['id']][(int) $w['id']])) {
                    continue;
                }
                $list[] = $w;
                if (self::isClosed($w)) {
                    $late++;
                }
            }
            if ($list !== []) {
                $out[] = ['contract' => $c, 'weeks' => $list, 'late' => $late, 'amount' => count($list) * (int) $c['amount_per_week']];
            }
        }
        usort($out, fn ($a, $b) => [$b['late'], $a['contract']['party_name']] <=> [$a['late'], $b['contract']['party_name']]);
        return $out;
    }

    /**
     * Coche (ou décoche) le paiement d'un contrat pour une semaine due.
     * Le paiement compte dans la semaine où il est coché : $countedWeekId,
     * qui doit être ouverte ou coupée.
     */
    public static function setContractPaid(array $actor, int $countedWeekId, int $contractId, int $dueWeekId, bool $paid): string
    {
        if (!Permissions::can('compta.contracts_pay')) {
            throw new DomainException('Ton grade ne te permet pas de cocher un contrat payé.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $counted = self::lockWeek($countedWeekId);
            $due = self::week($dueWeekId) ?? throw new DomainException('Semaine introuvable.');
            $contract = self::contract($contractId, true) ?? throw new DomainException('Contrat introuvable.');
            $payment = Database::fetch('SELECT * FROM contract_payments WHERE contract_id = ? AND due_week_id = ? FOR UPDATE', [$contractId, $dueWeekId]);
            $now = now();
            if ($paid) {
                self::assertEditable($counted);
                if ($payment !== null && (int) $payment['is_paid'] === 1) {
                    throw new DomainException('Ce paiement est déjà coché.');
                }
                if (!self::isDue($contract, $due)) {
                    throw new DomainException('Ce contrat n\'est pas dû pour cette semaine.');
                }
                $amount = (int) $contract['amount_per_week'];
                if ($payment === null) {
                    Database::query(
                        'INSERT INTO contract_payments (contract_id, due_week_id, counted_week_id, amount, is_paid, paid_by, paid_at, created_at)
                         VALUES (?, ?, ?, ?, 1, ?, ?, ?)',
                        [$contractId, $dueWeekId, $countedWeekId, $amount, (int) $actor['id'], $now, $now]
                    );
                    $pid = Database::lastId();
                } else {
                    $pid = (int) $payment['id'];
                    Database::query(
                        'UPDATE contract_payments SET is_paid = 1, counted_week_id = ?, amount = ?, paid_by = ?, paid_at = ? WHERE id = ?',
                        [$countedWeekId, $amount, (int) $actor['id'], $now, $pid]
                    );
                }
                ActivityLog::record('compta.contract_paid', 'contract_payments', $pid,
                    ['is_paid' => 0], ['is_paid' => 1, 'counted_week_id' => $countedWeekId, 'amount' => $amount],
                    'Contrat ' . $contract['party_name'] . ' payé (' . fmt_amount($amount) . ', dû ' . self::shortLabel($due) . ')');
                $msg = 'Contrat ' . $contract['party_name'] . ' coché payé (' . fmt_amount($amount) . ').'
                    . ($dueWeekId !== $countedWeekId ? ' Il compte dans la semaine ' . self::shortLabel($counted) . '.' : '');
            } else {
                if ($payment === null || (int) $payment['is_paid'] === 0) {
                    throw new DomainException('Ce paiement n\'est pas coché.');
                }
                $cw = $payment['counted_week_id'] !== null ? self::lockWeek((int) $payment['counted_week_id']) : $counted;
                self::assertEditable($cw);
                Database::query(
                    'UPDATE contract_payments SET is_paid = 0, counted_week_id = NULL, paid_by = NULL, paid_at = NULL WHERE id = ?',
                    [(int) $payment['id']]
                );
                ActivityLog::record('compta.contract_unpaid', 'contract_payments', (int) $payment['id'],
                    ['is_paid' => 1, 'counted_week_id' => $payment['counted_week_id'], 'paid_by' => $payment['paid_by'], 'paid_at' => $payment['paid_at']],
                    ['is_paid' => 0],
                    'Paiement du contrat ' . $contract['party_name'] . ' décoché (dû ' . self::shortLabel($due) . ')');
                $msg = 'Paiement du contrat ' . $contract['party_name'] . ' décoché.';
            }
            Database::query('UPDATE weeks SET updated_at = ? WHERE id IN (?, ?)', [$now, $countedWeekId, $dueWeekId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::forget();
        return $msg;
    }

    private static function assertContracts(): void
    {
        if (!Permissions::can('compta.contracts_manage')) {
            throw new DomainException('Ton grade ne te permet pas de gérer les contrats.');
        }
    }

    /** Champs d'une fiche contrat. Lève FormError. */
    public static function contractInput(array $post): array
    {
        $errors = [];
        $type = (string) ($post['party_type'] ?? '');
        if (!isset(self::CONTRACT_PARTIES[$type])) {
            $errors['party_type'] = 'Choisis entreprise ou particulier.';
        }
        $name = trim((string) ($post['party_name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 128) {
            $errors['party_name'] = 'Indique le nom (128 caractères au maximum).';
        }
        $amount = parse_amount((string) ($post['amount_per_week'] ?? ''));
        if ($amount === null || $amount === 0) {
            $errors['amount_per_week'] = 'Indique le montant par semaine (nombre entier).';
        }
        $direction = (string) ($post['direction'] ?? '');
        if (!isset(self::CONTRACT_DIRECTIONS[$direction])) {
            $errors['direction'] = 'Choisis le sens du contrat.';
        }
        $coverage = (string) ($post['coverage'] ?? 'company');
        if ($type === 'individual') {
            $coverage = 'company';
        } elseif (!isset(self::CONTRACT_COVERAGES[$coverage])) {
            $errors['coverage'] = 'Choisis la couverture.';
        }
        $start = trim((string) ($post['start_date'] ?? ''));
        $startOk = DateTime::createFromFormat('!Y-m-d', $start);
        if ($startOk === false || $startOk->format('Y-m-d') !== $start) {
            $errors['start_date'] = 'Indique la date de début.';
        }
        $end = trim((string) ($post['end_date'] ?? ''));
        if ($end !== '') {
            $endOk = DateTime::createFromFormat('!Y-m-d', $end);
            if ($endOk === false || $endOk->format('Y-m-d') !== $end) {
                $errors['end_date'] = 'Date de fin invalide.';
            } elseif (!isset($errors['start_date']) && $end < $start) {
                $errors['end_date'] = 'La fin ne peut pas précéder le début.';
            }
        }
        $status = (string) ($post['status'] ?? 'active');
        if (!isset(self::CONTRACT_STATUSES[$status])) {
            $errors['status'] = 'Statut invalide.';
        }
        $notes = trim((string) ($post['notes'] ?? ''));
        if (mb_strlen($notes) > 2000) {
            $errors['notes'] = '2 000 caractères au maximum.';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        return [
            'party_type'      => $type,
            'party_name'      => $name,
            'amount_per_week' => $amount,
            'direction'       => $direction,
            'coverage'        => $coverage,
            'start_date'      => $start,
            'end_date'        => $end === '' ? null : $end,
            'status'          => $status,
            'notes'           => $notes === '' ? null : $notes,
        ];
    }

    public static function createContract(array $actor, array $post): int
    {
        self::assertContracts();
        $d = self::contractInput($post);
        Database::query(
            'INSERT INTO contracts (party_type, party_name, amount_per_week, direction, coverage, start_date, end_date, status, notes, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$d['party_type'], $d['party_name'], $d['amount_per_week'], $d['direction'], $d['coverage'], $d['start_date'], $d['end_date'], $d['status'], $d['notes'], (int) $actor['id'], now()]
        );
        $id = Database::lastId();
        ActivityLog::record('compta.contract_create', 'contracts', $id, null, $d,
            'Contrat créé : ' . $d['party_name'] . ' (' . mb_strtolower(self::CONTRACT_DIRECTIONS[$d['direction']]) . ', ' . fmt_amount($d['amount_per_week']) . ' / semaine)');
        self::forget();
        return $id;
    }

    public static function updateContract(array $actor, int $id, array $post): string
    {
        self::assertContracts();
        $old = self::contract($id) ?? throw new DomainException('Contrat introuvable.');
        $d = self::contractInput($post);
        $before = array_intersect_key($old, $d);
        if ($before == $d) {
            return 'Aucun changement.';
        }
        Database::query(
            'UPDATE contracts SET party_type = ?, party_name = ?, amount_per_week = ?, direction = ?, coverage = ?, start_date = ?, end_date = ?, status = ?, notes = ?, updated_at = ?
             WHERE id = ?',
            [$d['party_type'], $d['party_name'], $d['amount_per_week'], $d['direction'], $d['coverage'], $d['start_date'], $d['end_date'], $d['status'], $d['notes'], now(), $id]
        );
        ActivityLog::record('compta.contract_update', 'contracts', $id, $before, $d, 'Contrat modifié : ' . $d['party_name']);
        self::forget();
        return 'Contrat ' . $d['party_name'] . ' enregistré. Les paiements déjà cochés gardent leur montant.';
    }

    public static function deleteContract(array $actor, int $id): string
    {
        self::assertContracts();
        $c = self::contract($id) ?? throw new DomainException('Contrat introuvable.');
        Database::query('UPDATE contracts SET deleted_at = ? WHERE id = ?', [now(), $id]);
        ActivityLog::record('compta.contract_delete', 'contracts', $id, ['deleted_at' => null], ['deleted_at' => now()], 'Contrat mis à la corbeille : ' . $c['party_name']);
        self::forget();
        return 'Contrat ' . $c['party_name'] . ' mis à la corbeille. Les paiements déjà cochés restent comptés.';
    }

    public static function restoreContract(array $actor, int $id): string
    {
        self::assertContracts();
        $c = Database::fetch('SELECT * FROM contracts WHERE id = ? AND deleted_at IS NOT NULL', [$id]) ?? throw new DomainException('Contrat introuvable dans la corbeille.');
        Database::query('UPDATE contracts SET deleted_at = NULL, updated_at = ? WHERE id = ?', [now(), $id]);
        ActivityLog::record('compta.contract_restore', 'contracts', $id, ['deleted_at' => $c['deleted_at']], ['deleted_at' => null], 'Contrat restauré : ' . $c['party_name']);
        self::forget();
        return 'Contrat ' . $c['party_name'] . ' restauré.';
    }

    // =========================================================================
    // Dépenses
    // =========================================================================

    public static function fixedExpenses(bool $deleted = false): array
    {
        return Database::fetchAll('SELECT * FROM fixed_expenses WHERE deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . ' ORDER BY position, label, id');
    }

    public static function canManageFixed(): bool
    {
        return Permissions::can('compta.expenses_manage') || Permissions::can('settings.fixed_expenses');
    }

    /** Ajoute à une semaine non clôturée les dépenses fixes actives qui n'y sont pas encore. */
    public static function ensureFixedLines(int $weekId): void
    {
        $week = self::week($weekId);
        if ($week === null || self::isClosed($week)) {
            return;
        }
        $present = [];
        foreach (Database::fetchAll('SELECT fixed_expense_id FROM week_expenses WHERE week_id = ? AND fixed_expense_id IS NOT NULL', [$weekId]) as $r) {
            $present[(int) $r['fixed_expense_id']] = true; // même supprimée de la semaine : on ne la remet pas
        }
        $now = now();
        foreach (self::fixedExpenses() as $f) {
            if ((int) $f['is_active'] !== 1 || isset($present[(int) $f['id']])) {
                continue;
            }
            Database::query(
                "INSERT INTO week_expenses (week_id, expense_type, fixed_expense_id, label, amount, created_at) VALUES (?, 'fixed', ?, ?, ?, ?)",
                [$weekId, (int) $f['id'], $f['label'], (int) $f['amount'], $now]
            );
        }
    }

    /** Lignes de dépense d'une semaine : ['fixed' => […], 'exceptional' => […], 'donation' => […], 'deleted' => […]]. */
    public static function weekExpenses(array $week): array
    {
        $out = ['fixed' => [], 'exceptional' => [], 'donation' => [], 'deleted' => []];
        foreach (Database::fetchAll(
            'SELECT e.*, a.discord_global_name, a.discord_username FROM week_expenses e
             LEFT JOIN accounts a ON a.id = e.paid_by
             WHERE e.week_id = ? ORDER BY e.expense_type, e.id',
            [(int) $week['id']]
        ) as $e) {
            if ($e['deleted_at'] !== null) {
                $out['deleted'][] = $e;
            } else {
                $out[$e['expense_type']][] = $e;
            }
        }
        return $out;
    }

    private static function expenseOf(int $id): array
    {
        $e = Database::fetch('SELECT * FROM week_expenses WHERE id = ?', [$id]) ?? throw new DomainException('Dépense introuvable.');
        return $e;
    }

    public static function setExpensePaid(array $actor, int $expenseId, bool $paid): string
    {
        if (!Permissions::can('compta.expenses_pay')) {
            throw new DomainException('Ton grade ne te permet pas de cocher une dépense payée.');
        }
        $e = self::expenseOf($expenseId);
        $week = self::week((int) $e['week_id']) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if ($e['deleted_at'] !== null) {
            throw new DomainException('Cette dépense est à la corbeille.');
        }
        if ((int) $e['is_paid'] === ($paid ? 1 : 0)) {
            return 'Aucun changement.';
        }
        $now = now();
        Database::query(
            'UPDATE week_expenses SET is_paid = ?, paid_by = ?, paid_at = ?, updated_at = ? WHERE id = ?',
            [$paid ? 1 : 0, $paid ? (int) $actor['id'] : null, $paid ? $now : null, $now, $expenseId]
        );
        self::touch((int) $week['id']);
        ActivityLog::record($paid ? 'compta.expense_paid' : 'compta.expense_unpaid', 'week_expenses', $expenseId,
            ['is_paid' => (int) $e['is_paid'], 'paid_by' => $e['paid_by'], 'paid_at' => $e['paid_at']],
            ['is_paid' => $paid ? 1 : 0],
            self::EXPENSE_TYPES[$e['expense_type']] . ' « ' . $e['label'] . ' » ' . ($paid ? 'cochée payée' : 'décochée') . ' (' . fmt_amount((int) $e['amount']) . ')');
        return '« ' . $e['label'] . ' » ' . ($paid ? 'cochée payée.' : 'décochée.');
    }

    private static function assertExpenses(): void
    {
        if (!Permissions::can('compta.expenses_manage')) {
            throw new DomainException('Ton grade ne te permet pas de gérer les dépenses.');
        }
    }

    /** Ajoute une dépense exceptionnelle ou un don à la semaine. */
    public static function addExpense(array $actor, int $weekId, array $post): string
    {
        self::assertExpenses();
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        $type = (string) ($post['expense_type'] ?? '');
        if (!in_array($type, ['exceptional', 'donation'], true)) {
            throw new DomainException('Type de dépense invalide.');
        }
        $errors = [];
        $label = trim((string) ($post['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 128) {
            $errors['label'] = 'Indique le libellé (128 caractères au maximum).';
        }
        $amount = parse_amount((string) ($post['amount'] ?? ''));
        if ($amount === null || $amount === 0) {
            $errors['amount'] = 'Indique le montant (nombre entier).';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $paid = !empty($post['is_paid']) && Permissions::can('compta.expenses_pay');
        $now = now();
        Database::query(
            'INSERT INTO week_expenses (week_id, expense_type, label, amount, is_paid, paid_by, paid_at, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$weekId, $type, $label, $amount, $paid ? 1 : 0, $paid ? (int) $actor['id'] : null, $paid ? $now : null, (int) $actor['id'], $now]
        );
        $id = Database::lastId();
        self::touch($weekId);
        ActivityLog::record('compta.expense_add', 'week_expenses', $id, null,
            ['expense_type' => $type, 'label' => $label, 'amount' => $amount, 'is_paid' => $paid ? 1 : 0],
            self::EXPENSE_TYPES[$type] . ' ajoutée : ' . $label . ' (' . fmt_amount($amount) . ')');
        return self::EXPENSE_TYPES[$type] . ' « ' . $label . ' » ajoutée' . ($paid ? ' et cochée payée.' : '. Coche-la quand elle est payée.');
    }

    /** Modifie le libellé et le montant d'une ligne de la semaine. */
    public static function updateExpense(array $actor, int $expenseId, array $post): string
    {
        self::assertExpenses();
        $e = self::expenseOf($expenseId);
        $week = self::week((int) $e['week_id']) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        $errors = [];
        $label = trim((string) ($post['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 128) {
            $errors['label'] = 'Indique le libellé (128 caractères au maximum).';
        }
        $amount = parse_amount((string) ($post['amount'] ?? ''));
        if ($amount === null || $amount === 0) {
            $errors['amount'] = 'Indique le montant (nombre entier).';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        if ($label === $e['label'] && $amount === (int) $e['amount']) {
            return 'Aucun changement.';
        }
        Database::query('UPDATE week_expenses SET label = ?, amount = ?, updated_at = ? WHERE id = ?', [$label, $amount, now(), $expenseId]);
        self::touch((int) $week['id']);
        ActivityLog::record('compta.expense_update', 'week_expenses', $expenseId,
            ['label' => $e['label'], 'amount' => (int) $e['amount']], ['label' => $label, 'amount' => $amount],
            'Dépense modifiée : ' . $label . ' (' . fmt_amount((int) $e['amount']) . ' → ' . fmt_amount($amount) . ')');
        return '« ' . $label . ' » modifiée.';
    }

    public static function deleteExpense(array $actor, int $expenseId): string
    {
        self::assertExpenses();
        $e = self::expenseOf($expenseId);
        $week = self::week((int) $e['week_id']) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if ($e['deleted_at'] !== null) {
            return 'Déjà à la corbeille.';
        }
        Database::query('UPDATE week_expenses SET deleted_at = ? WHERE id = ?', [now(), $expenseId]);
        self::touch((int) $week['id']);
        ActivityLog::record('compta.expense_delete', 'week_expenses', $expenseId, ['deleted_at' => null], ['deleted_at' => now()],
            'Dépense retirée de la semaine : ' . $e['label'] . ' (' . fmt_amount((int) $e['amount']) . ')');
        return '« ' . $e['label'] . ' » retirée de la semaine. Elle reste restaurable en bas de la liste.';
    }

    public static function restoreExpense(array $actor, int $expenseId): string
    {
        self::assertExpenses();
        $e = self::expenseOf($expenseId);
        $week = self::week((int) $e['week_id']) ?? throw new DomainException('Semaine introuvable.');
        self::assertEditable($week);
        if ($e['deleted_at'] === null) {
            return 'Cette dépense n\'est pas à la corbeille.';
        }
        Database::query('UPDATE week_expenses SET deleted_at = NULL, updated_at = ? WHERE id = ?', [now(), $expenseId]);
        self::touch((int) $week['id']);
        ActivityLog::record('compta.expense_restore', 'week_expenses', $expenseId, ['deleted_at' => $e['deleted_at']], ['deleted_at' => null],
            'Dépense restaurée : ' . $e['label']);
        return '« ' . $e['label'] . ' » restaurée.';
    }

    /** Modèles de dépenses fixes : création (id 0) ou modification. */
    public static function saveFixedExpense(array $actor, int $id, array $post): string
    {
        if (!self::canManageFixed()) {
            throw new DomainException('Ton grade ne te permet pas de gérer les dépenses fixes.');
        }
        $errors = [];
        $label = trim((string) ($post['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 128) {
            $errors['label'] = 'Indique le libellé (128 caractères au maximum).';
        }
        $amount = parse_amount((string) ($post['amount'] ?? ''));
        if ($amount === null || $amount === 0) {
            $errors['amount'] = 'Indique le montant par semaine (nombre entier).';
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $active = !empty($post['is_active']) ? 1 : 0;
        $now = now();
        if ($id === 0) {
            $pos = (int) Database::value('SELECT COALESCE(MAX(position), 0) + 1 FROM fixed_expenses');
            Database::query(
                'INSERT INTO fixed_expenses (label, amount, is_active, position, created_at) VALUES (?, ?, ?, ?, ?)',
                [$label, $amount, $active, $pos, $now]
            );
            $id = Database::lastId();
            ActivityLog::record('compta.fixed_create', 'fixed_expenses', $id, null, ['label' => $label, 'amount' => $amount, 'is_active' => $active],
                'Dépense fixe créée : ' . $label . ' (' . fmt_amount($amount) . ' / semaine)');
            $current = self::current();
            if ($current !== null) {
                self::ensureFixedLines((int) $current['id']);
            }
            self::forget();
            return 'Dépense fixe « ' . $label . ' » créée. Elle apparaît dans la semaine en cours, à cocher quand elle est payée.';
        }
        $old = Database::fetch('SELECT * FROM fixed_expenses WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new DomainException('Dépense fixe introuvable.');
        Database::query('UPDATE fixed_expenses SET label = ?, amount = ?, is_active = ?, updated_at = ? WHERE id = ?', [$label, $amount, $active, $now, $id]);
        // Les lignes non payées des semaines non clôturées suivent le modèle.
        Database::query(
            "UPDATE week_expenses e SET label = ?, amount = ?, updated_at = ?
             FROM weeks w
             WHERE w.id = e.week_id AND e.fixed_expense_id = ? AND e.is_paid = 0 AND e.deleted_at IS NULL AND w.status IN ('open','cut')",
            [$label, $amount, $now, $id]
        );
        if ($active === 1) {
            $current = self::current();
            if ($current !== null) {
                self::ensureFixedLines((int) $current['id']);
            }
        }
        ActivityLog::record('compta.fixed_update', 'fixed_expenses', $id,
            ['label' => $old['label'], 'amount' => (int) $old['amount'], 'is_active' => (int) $old['is_active']],
            ['label' => $label, 'amount' => $amount, 'is_active' => $active],
            'Dépense fixe modifiée : ' . $label);
        self::forget();
        return 'Dépense fixe « ' . $label . ' » enregistrée. Les lignes non payées des semaines en cours suivent.';
    }

    public static function deleteFixedExpense(array $actor, int $id): string
    {
        if (!self::canManageFixed()) {
            throw new DomainException('Ton grade ne te permet pas de gérer les dépenses fixes.');
        }
        $f = Database::fetch('SELECT * FROM fixed_expenses WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new DomainException('Dépense fixe introuvable.');
        Database::query('UPDATE fixed_expenses SET deleted_at = ? WHERE id = ?', [now(), $id]);
        ActivityLog::record('compta.fixed_delete', 'fixed_expenses', $id, ['deleted_at' => null], ['deleted_at' => now()], 'Dépense fixe supprimée : ' . $f['label']);
        return 'Dépense fixe « ' . $f['label'] . ' » supprimée : elle ne sera plus ajoutée aux prochaines semaines. La ligne de la semaine en cours reste (retire-la si besoin).';
    }

    public static function restoreFixedExpense(array $actor, int $id): string
    {
        if (!self::canManageFixed()) {
            throw new DomainException('Ton grade ne te permet pas de gérer les dépenses fixes.');
        }
        $f = Database::fetch('SELECT * FROM fixed_expenses WHERE id = ? AND deleted_at IS NOT NULL', [$id]) ?? throw new DomainException('Dépense fixe introuvable dans la corbeille.');
        Database::query('UPDATE fixed_expenses SET deleted_at = NULL, updated_at = ? WHERE id = ?', [now(), $id]);
        ActivityLog::record('compta.fixed_restore', 'fixed_expenses', $id, ['deleted_at' => $f['deleted_at']], ['deleted_at' => null], 'Dépense fixe restaurée : ' . $f['label']);
        $current = self::current();
        if ($current !== null) {
            self::ensureFixedLines((int) $current['id']);
        }
        return 'Dépense fixe « ' . $f['label'] . ' » restaurée.';
    }

    // =========================================================================
    // Coupure, vérification, clôture, réouverture
    // =========================================================================

    /** « Arrêt du pointage » : enregistre l'heure de coupure (maintenant par défaut). */
    public static function cut(array $actor, int $weekId, string $raw): string
    {
        if (!Permissions::can('compta.cut_week')) {
            throw new DomainException('Ton grade ne te permet pas de couper la semaine.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $week = self::lockWeek($weekId);
            if ($week['status'] !== 'open') {
                throw new DomainException('La semaine est déjà coupée.');
            }
            $cutAt = self::checkCut($week, $raw);
            Database::query("UPDATE weeks SET status = 'cut', cut_at = ?, cut_by = ?, updated_at = ? WHERE id = ?", [$cutAt, (int) $actor['id'], now(), $weekId]);
            ActivityLog::record('compta.cut', 'weeks', $weekId, ['status' => 'open', 'cut_at' => null], ['status' => 'cut', 'cut_at' => $cutAt],
                'Arrêt du pointage à ' . fmt_datetime($cutAt) . ' (semaine du ' . fmt_date($week['starts_at']) . ')');
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::forget();
        return 'Pointage arrêté à ' . fmt_datetime($cutAt) . '. Les heures d\'après comptent pour la semaine suivante ; les employés restent en service sans rien faire. Remplis maintenant primes et bonus.';
    }

    /** Heure de coupure valide pour cette semaine. */
    private static function checkCut(array $week, string $raw): string
    {
        $cutAt = trim($raw) === '' ? now() : Garage::parseDateTime($raw, 'coupure');
        if ($cutAt <= (string) $week['starts_at']) {
            throw new FormError(['cut_at' => 'La coupure doit être après le début de la semaine (' . fmt_datetime($week['starts_at']) . ').']);
        }
        if ($cutAt > now()) {
            throw new FormError(['cut_at' => 'La coupure ne peut pas être dans le futur.']);
        }
        $next = self::next($week);
        if ($next !== null && $next['cut_at'] !== null && $next['status'] !== 'open' && $cutAt >= (string) $next['cut_at']) {
            throw new FormError(['cut_at' => 'La coupure doit rester avant celle de la semaine suivante (' . fmt_datetime($next['cut_at']) . ').']);
        }
        return $cutAt;
    }

    /** Modifie l'heure de coupure d'une semaine coupée (la semaine suivante suit). */
    public static function updateCut(array $actor, int $weekId, string $raw): string
    {
        if (!Permissions::can('compta.cut_week')) {
            throw new DomainException('Ton grade ne te permet pas de modifier la coupure.');
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $week = self::lockWeek($weekId);
            if ($week['status'] !== 'cut') {
                throw new DomainException('Seule une semaine coupée (pas en vérification ni clôturée) peut changer d\'heure de coupure.');
            }
            $cutAt = self::checkCut($week, $raw);
            if ($cutAt === (string) $week['cut_at']) {
                $pdo->rollBack();
                return 'Aucun changement.';
            }
            ActivityLog::beginBatch();
            Database::query('UPDATE weeks SET cut_at = ?, updated_at = ? WHERE id = ?', [$cutAt, now(), $weekId]);
            ActivityLog::record('compta.cut_update', 'weeks', $weekId, ['cut_at' => $week['cut_at']], ['cut_at' => $cutAt],
                'Heure de coupure modifiée : ' . fmt_datetime($week['cut_at']) . ' → ' . fmt_datetime($cutAt));
            $next = self::next($week);
            if ($next !== null && !self::isClosed($next)) {
                Database::query('UPDATE weeks SET starts_at = ?, updated_at = ? WHERE id = ?', [$cutAt, now(), (int) $next['id']]);
                ActivityLog::record('compta.week_start_follow', 'weeks', (int) $next['id'], ['starts_at' => $next['starts_at']], ['starts_at' => $cutAt],
                    'Début de la semaine suivante aligné sur la coupure');
            }
            ActivityLog::endBatch();
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            ActivityLog::endBatch();
            throw $e;
        }
        self::forget();
        return 'Heure de coupure modifiée : ' . fmt_datetime($cutAt) . '.';
    }

    /** Annule la coupure : la semaine redevient ouverte (les saisies restent). */
    public static function cancelCut(array $actor, int $weekId): string
    {
        if (!Permissions::can('compta.cut_week')) {
            throw new DomainException('Ton grade ne te permet pas d\'annuler la coupure.');
        }
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        if ($week['status'] !== 'cut') {
            throw new DomainException('Seule une semaine coupée peut revenir à l\'état ouvert.');
        }
        if (self::next($week) !== null) {
            throw new DomainException('Cette semaine a déjà une semaine suivante (elle a été clôturée puis rouverte) : modifie l\'heure de coupure au lieu de l\'annuler.');
        }
        Database::query("UPDATE weeks SET status = 'open', cut_at = NULL, cut_by = NULL, updated_at = ? WHERE id = ?", [now(), $weekId]);
        ActivityLog::record('compta.cut_cancel', 'weeks', $weekId, ['status' => 'cut', 'cut_at' => $week['cut_at']], ['status' => 'open', 'cut_at' => null],
            'Coupure annulée (semaine du ' . fmt_date($week['starts_at']) . ')');
        self::forget();
        return 'Coupure annulée : la semaine est de nouveau ouverte et compte les heures jusqu\'à maintenant.';
    }

    /**
     * Ce qui cloche avant la clôture : [['level' => error|warn|ok, 'text' => …, 'items' => […]], …].
     * Les erreurs bloquent la clôture ; les avertissements demandent seulement confirmation.
     */
    public static function checks(array $week): array
    {
        $out = [];
        $r = self::compute($week);
        $prev = self::previous($week);
        if ($prev !== null && !self::isClosed($prev)) {
            $out[] = ['level' => 'error', 'text' => 'La semaine précédente (' . self::shortLabel($prev) . ') n\'est pas clôturée : clôture-la d\'abord.', 'items' => []];
        }
        if ($week['cut_at'] === null) {
            $out[] = ['level' => 'error', 'text' => 'La semaine n\'est pas coupée : fais d\'abord « Arrêt du pointage ».', 'items' => []];
        }
        $out[] = (int) $week['revenue_invoices'] === 0
            ? ['level' => 'warn', 'text' => 'CA des factures non saisi (0 $).', 'items' => []]
            : ['level' => 'ok', 'text' => 'CA des factures saisi : ' . fmt_amount((int) $week['revenue_invoices']) . '.', 'items' => []];

        $missingFixed = [];
        $prefilled = [];
        $zeroFixed = [];
        foreach ($r['rows'] as $row) {
            if ($row['pay_mode'] === 'fixed' && !$row['cancelled']) {
                if ($row['fixed_source'] === null) {
                    $missingFixed[] = $row['name'] . ' (' . $row['grade_name'] . ')';
                } elseif ((int) $row['fixed_amount'] === 0) {
                    $zeroFixed[] = $row['name'] . ' (' . $row['grade_name'] . ')';
                } elseif ($row['fixed_source'] === 'default') {
                    $prefilled[] = $row['name'] . ' : ' . fmt_amount($row['fixed_amount']);
                }
            }
        }
        if ($missingFixed !== []) {
            $out[] = ['level' => 'warn', 'text' => count($missingFixed) . ' prime' . (count($missingFixed) > 1 ? 's' : '') . ' fixe' . (count($missingFixed) > 1 ? 's' : '') . ' non remplie' . (count($missingFixed) > 1 ? 's' : '') . ' (comptée' . (count($missingFixed) > 1 ? 's' : '') . ' 0 $).', 'items' => $missingFixed];
        }
        if ($prefilled !== []) {
            $out[] = ['level' => 'warn', 'text' => 'Primes fixes reprises du montant par défaut du grade, non confirmées.', 'items' => $prefilled];
        }
        if ($zeroFixed !== []) {
            $out[] = ['level' => 'warn', 'text' => count($zeroFixed) . ' prime' . (count($zeroFixed) > 1 ? 's' : '') . ' fixe' . (count($zeroFixed) > 1 ? 's' : '') . ' à 0 $ : vérifie que c\'est voulu.', 'items' => $zeroFixed];
        }
        if ($missingFixed === [] && $prefilled === [] && $zeroFixed === []) {
            $out[] = ['level' => 'ok', 'text' => 'Toutes les primes fixes sont remplies.', 'items' => []];
        }

        $unpaidFixed = [];
        foreach (self::weekExpenses($week)['fixed'] as $e) {
            if ((int) $e['is_paid'] === 0) {
                $unpaidFixed[] = $e['label'] . ' (' . fmt_amount((int) $e['amount']) . ')';
            }
        }
        $out[] = $unpaidFixed !== []
            ? ['level' => 'warn', 'text' => 'Dépenses fixes non cochées payées (non comptées).', 'items' => $unpaidFixed]
            : ['level' => 'ok', 'text' => 'Dépenses fixes toutes cochées.', 'items' => []];

        $unpaidContracts = [];
        foreach (self::weekContracts($week) as $c) {
            if ($c['payment'] === null || (int) $c['payment']['is_paid'] === 0) {
                $unpaidContracts[] = $c['contract']['party_name'] . ' — ' . mb_strtolower(self::CONTRACT_DIRECTIONS[$c['contract']['direction']]) . ' ' . fmt_amount((int) $c['contract']['amount_per_week']);
            }
        }
        $out[] = $unpaidContracts !== []
            ? ['level' => 'warn', 'text' => 'Contrats de la semaine non cochés payés (non comptés, ils passeront en impayés).', 'items' => $unpaidContracts]
            : ['level' => 'ok', 'text' => 'Contrats de la semaine tous cochés.', 'items' => []];

        if ($week['real_balance'] === null) {
            $out[] = ['level' => 'warn', 'text' => 'Solde réel en jeu non renseigné : impossible de vérifier l\'écart.', 'items' => []];
        } elseif ($r['gap'] !== 0 && $r['real_applied']) {
            $out[] = ['level' => 'warn', 'text' => 'Solde réel appliqué comme B : ' . self::fmtSigned((int) $week['real_balance']) . ' au lieu de ' . self::fmtSigned((int) $r['B_calc']) . ' calculés (écart ' . self::fmtSigned((int) $r['gap']) . ').', 'items' => [(string) $week['real_balance_reason']]];
        } elseif ($r['gap'] !== 0) {
            $out[] = ['level' => 'warn', 'text' => 'Écart avec le solde réel en jeu : ' . self::fmtSigned((int) $r['gap']) . ' (réel ' . self::fmtSigned((int) $week['real_balance']) . ', solde théorique B ' . self::fmtSigned($r['B']) . '). Tu peux appliquer le solde réel dans la saisie.', 'items' => []];
        } else {
            $out[] = ['level' => 'ok', 'text' => 'Le solde théorique (B) correspond au solde réel en jeu.', 'items' => []];
        }

        $forced = [];
        foreach ($r['rows'] as $row) {
            if ($row['forced'] !== null) {
                $forced[] = $row['name'] . ' : ' . fmt_amount($row['forced']) . ($row['forced_over_cap'] ? ' hors plafond' : '') . ' (calculé ' . fmt_amount($row['calculated']) . ') — ' . $row['forced_reason'];
            }
        }
        if ($forced !== []) {
            $out[] = ['level' => 'warn', 'text' => 'Montants forcés à la main.', 'items' => $forced];
        }
        if ($r['params']['cap'] === []) {
            $out[] = ['level' => 'warn', 'text' => 'Aucun palier de plafond configuré : les salaires ne sont pas plafonnés.', 'items' => []];
        }
        $fiscal = $r['params']['fiscal'];
        $regime = $r['params']['regime'] ?? [];
        $activeTaxes = array_filter($fiscal['taxes'], fn ($t) => $t['enabled']);
        if ($activeTaxes === []) {
            $out[] = ['level' => 'warn', 'text' => 'Aucun impôt actif dans les règles fiscales « ' . ($regime['name'] ?? '?') . ' » : l\'impôt vaut 0.', 'items' => []];
        } else {
            $items = [];
            foreach ($r['taxes'] as $d) {
                $items[] = $d['name'] . ' : ' . fmt_amount((int) $d['amount']) . ' (base ' . self::fmtSigned((int) $d['base']) . ')';
            }
            $out[] = ['level' => 'ok', 'text' => 'Impôts calculés avec les règles « ' . ($regime['name'] ?? '?') . ' »'
                . (($regime['source'] ?? '') === 'forced' ? ' (choisies pour cette semaine)' : (($regime['source'] ?? '') === 'frozen' ? ' (règles de l\'époque)' : '')) . '.', 'items' => $items];
        }
        if (($regime['source'] ?? '') === 'missing_forced') {
            $out[] = ['level' => 'warn', 'text' => 'Les règles fiscales choisies pour cette semaine ont été supprimées : la semaine applique celles en vigueur à sa fin.', 'items' => []];
        }
        if (($regime['source'] ?? '') === 'none') {
            $out[] = ['level' => 'warn', 'text' => 'Aucune règle fiscale en vigueur à la fin de cette semaine : pas d\'impôt, plafond lu sur C.', 'items' => []];
        }
        if (empty($r['params']['frozen'])) {
            $changed = TaxRules::changedDuring($week);
            if ($changed !== null && ($regime['source'] ?? '') === 'auto') {
                $out[] = ['level' => 'warn', 'text' => 'Les règles « ' . $changed['name'] . ' » sont entrées en vigueur pendant cette semaine (' . fmt_datetime($changed['effective_from']) . ') : la semaine entière les applique. Tu peux en choisir d\'autres dans le calcul de la semaine.', 'items' => []];
            }
        }
        if ($r['D'] < 0) {
            $out[] = ['level' => 'warn', 'text' => 'Le solde après frais et salaires est négatif (' . self::fmtSigned($r['D']) . ').', 'items' => []];
        }
        if ($r['a_source'] === 'manual') {
            $out[] = ['level' => 'warn', 'text' => 'Compte de début saisi à la main : ' . self::fmtSigned($r['A']) . ' au lieu de ' . self::fmtSigned(self::openingBalanceAuto($week)[0]) . ' calculés.', 'items' => [(string) ($week['opening_balance_reason'] ?? '')]];
        }
        if ($r['a_source'] === 'provisional') {
            $out[] = ['level' => 'error', 'text' => 'Le compte de début de semaine est provisoire : la semaine précédente est rouverte.', 'items' => []];
        }
        return $out;
    }

    public static function hasBlocking(array $checks): bool
    {
        foreach ($checks as $c) {
            if ($c['level'] === 'error') {
                return true;
            }
        }
        return false;
    }

    /** Passe en vérification (fige la saisie le temps de relire). */
    public static function startVerify(array $actor, int $weekId): string
    {
        if (!Permissions::can('compta.close_week')) {
            throw new DomainException('Ton grade ne te permet pas de clôturer la semaine.');
        }
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        if ($week['status'] !== 'cut') {
            throw new DomainException($week['status'] === 'open' ? 'Coupe d\'abord la semaine (« Arrêt du pointage »).' : 'La semaine n\'est pas à l\'étape « coupée ».');
        }
        Database::query("UPDATE weeks SET status = 'verifying', updated_at = ? WHERE id = ?", [now(), $weekId]);
        ActivityLog::record('compta.verify', 'weeks', $weekId, ['status' => 'cut'], ['status' => 'verifying'], 'Vérification avant clôture (semaine du ' . fmt_date($week['starts_at']) . ')');
        self::forget();
        return 'Vérification : relis les points signalés et le récapitulatif, puis confirme la clôture.';
    }

    public static function backToCut(array $actor, int $weekId): string
    {
        if (!Permissions::can('compta.close_week') && !Permissions::can('compta.cut_week')) {
            throw new DomainException('Ton grade ne te permet pas de faire ça.');
        }
        $week = self::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        if ($week['status'] !== 'verifying') {
            throw new DomainException('La semaine n\'est pas en vérification.');
        }
        Database::query("UPDATE weeks SET status = 'cut', updated_at = ? WHERE id = ?", [now(), $weekId]);
        ActivityLog::record('compta.verify_back', 'weeks', $weekId, ['status' => 'verifying'], ['status' => 'cut'], 'Retour à la saisie (semaine du ' . fmt_date($week['starts_at']) . ')');
        self::forget();
        return 'Retour à la saisie : la semaine est coupée, tu peux corriger.';
    }

    /**
     * Clôture : fige les montants, les réglages et les cases du tableau des heures,
     * puis crée la semaine suivante (début = heure de coupure), qui récupère les
     * heures déjà pointées après la coupure. Si la semaine suivante existe déjà
     * (réouverture), son compte de début est mis à jour.
     */
    public static function close(array $actor, int $weekId, bool $confirmed): string
    {
        if (!Permissions::can('compta.close_week')) {
            throw new DomainException('Ton grade ne te permet pas de clôturer la semaine.');
        }
        if (!$confirmed) {
            throw new FormError(['confirm' => 'Coche la case pour confirmer la clôture.']);
        }
        $pdo = Database::pdo();
        ActivityLog::beginBatch();
        $pdo->beginTransaction();
        try {
            $week = self::lockWeek($weekId);
            if ($week['status'] !== 'verifying') {
                throw new DomainException('Passe d\'abord par la vérification.');
            }
            self::forget();
            $checks = self::checks($week);
            if (self::hasBlocking($checks)) {
                throw new DomainException('Clôture impossible : ' . implode(' ', array_map(fn ($c) => $c['text'], array_filter($checks, fn ($c) => $c['level'] === 'error'))));
            }
            $r = self::compute($week);
            $now = now();
            $snapshot = $week['settings_snapshot'] !== null && $week['settings_snapshot'] !== ''
                ? (string) $week['settings_snapshot']
                : json_encode(self::stripParams($r['params']), JSON_UNESCAPED_UNICODE);

            // 1. Lignes de salaire figées.
            $keep = [];
            foreach ($r['rows'] as $row) {
                $existing = Database::fetch('SELECT id FROM week_salaries WHERE week_id = ? AND character_id = ?', [$weekId, $row['cid']]);
                $values = [
                    $row['period_id'], $row['grade_id'], $row['pole_id'], $row['level_id'], $row['is_direction'], $row['pay_mode'],
                    $row['minutes'], $row['quota'], $row['base'], $row['rate'], $row['fixed_amount'], $row['prime'],
                    $row['bonus'], $row['bonus_note'], $row['commendation'], $row['malus_warnings'], $row['malus_quota'],
                    $row['calculated'], $row['forced'], $row['forced_reason'], $row['forced_over_cap'] ? 1 : 0, $row['cap'], $row['paid'], $row['surplus'],
                    $row['staff_status'], $row['pay_departure'] === null ? null : ($row['pay_departure'] ? 1 : 0),
                ];
                if ($existing === null) {
                    Database::query(
                        'INSERT INTO week_salaries (employment_period_id, grade_id, pole_id, salary_level_id, is_direction, pay_mode,
                            minutes_worked, quota_minutes, base_amount, rate_per_hour, fixed_amount, prime_amount,
                            bonus_amount, bonus_note, commendation_amount, malus_warnings, malus_quota,
                            calculated_amount, forced_amount, forced_reason, forced_over_cap, cap_amount, paid_amount, surplus_amount,
                            staff_status, pay_departure_week, week_id, character_id, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        array_merge($values, [$weekId, $row['cid'], $now])
                    );
                    $keep[] = Database::lastId();
                } else {
                    Database::query(
                        'UPDATE week_salaries SET employment_period_id = ?, grade_id = ?, pole_id = ?, salary_level_id = ?, is_direction = ?, pay_mode = ?,
                            minutes_worked = ?, quota_minutes = ?, base_amount = ?, rate_per_hour = ?, fixed_amount = ?, prime_amount = ?,
                            bonus_amount = ?, bonus_note = ?, commendation_amount = ?, malus_warnings = ?, malus_quota = ?,
                            calculated_amount = ?, forced_amount = ?, forced_reason = ?, forced_over_cap = ?, cap_amount = ?, paid_amount = ?, surplus_amount = ?,
                            staff_status = ?, pay_departure_week = ?, updated_at = ?
                         WHERE id = ?',
                        array_merge($values, [$now, (int) $existing['id']])
                    );
                    $keep[] = (int) $existing['id'];
                }
            }
            // Lignes de personnes qui ne font plus partie de la semaine : retirées.
            if ($keep === []) {
                Database::query('DELETE FROM week_salaries WHERE week_id = ?', [$weekId]);
            } else {
                $in = implode(',', array_fill(0, count($keep), '?'));
                Database::query("DELETE FROM week_salaries WHERE week_id = ? AND id NOT IN ($in)", array_merge([$weekId], $keep));
            }

            // 2. Cases du tableau des heures figées.
            Database::query('DELETE FROM week_day_stats WHERE week_id = ?', [$weekId]);
            $people = Hours::peopleByIds(array_keys($r['rows']));
            $map = ['met' => 'met', 'missed' => 'missed', 'justified' => 'justified', 'not_subject' => 'not_subject', 'departed' => 'departed'];
            $closeParams = self::params($week);
            foreach (Hours::cellsBetween($people, (string) $week['starts_at'], (string) $week['cut_at'], isset($closeParams['daily_quota']) ? (int) $closeParams['daily_quota'] : null) as $cid => $cells) {
                foreach ($cells as $day => $cell) {
                    $status = $map[$cell['status']] ?? null;
                    if ($status === null) {
                        continue;
                    }
                    Database::query(
                        'INSERT INTO week_day_stats (week_id, character_id, day, slot_id, minutes_total, minutes_in_slot, quota_status) VALUES (?, ?, ?, ?, ?, ?, ?)',
                        [$weekId, $cid, $day, $cell['slot'], $cell['total'], $cell['inSlot'], $status]
                    );
                }
            }

            // 3. Semaine figée.
            Database::query(
                "UPDATE weeks SET status = 'closed', opening_balance = ?, total_revenue = ?, total_expenses = ?, balance_theoretical = ?,
                    cap_base = ?, salaries_paid = ?, salaries_surplus = ?, balance_after_salaries = ?, tax_rate = ?, tax_amount = ?,
                    final_balance = ?, settings_snapshot = ?, tax_detail = ?, closed_at = ?, closed_by = ?, updated_at = ?
                 WHERE id = ?",
                [
                    self::openingForced($week) ? self::openingBalanceAuto($week)[0] : $r['A'], $r['money']['revenue'], $r['money']['expenses'], $r['B'], $r['C'], $r['salaries_paid'], $r['surplus'],
                    $r['D'], $r['tax_rate'], $r['E'], $r['F'], $snapshot, json_encode($r['taxes'], JSON_UNESCAPED_UNICODE), $now, (int) $actor['id'], $now, $weekId,
                ]
            );
            ActivityLog::record('compta.close', 'weeks', $weekId, ['status' => 'verifying'],
                ['status' => 'closed', 'final_balance' => $r['F'], 'salaries_paid' => $r['salaries_paid'], 'tax_amount' => $r['E']],
                'Semaine clôturée : ' . self::label($week) . ' — solde final ' . self::fmtSigned($r['F']));

            // 4. Semaine suivante : créée, ou mise à jour après une réouverture.
            $next = self::next($week);
            if ($next === null) {
                Database::query(
                    "INSERT INTO weeks (starts_at, status, opening_balance, created_at) VALUES (?, 'open', ?, ?)",
                    [$week['cut_at'], $r['F'], $now]
                );
                $nextId = Database::lastId();
                ActivityLog::record('compta.week_create', 'weeks', $nextId, null, ['starts_at' => $week['cut_at'], 'opening_balance' => $r['F']],
                    'Nouvelle semaine ouverte depuis le ' . fmt_datetime($week['cut_at']));
            } else {
                $nextId = (int) $next['id'];
                if ((int) $next['opening_balance'] !== $r['F'] || (string) $next['starts_at'] !== (string) $week['cut_at']) {
                    Database::query('UPDATE weeks SET opening_balance = ?, starts_at = ?, updated_at = ? WHERE id = ?', [$r['F'], $week['cut_at'], $now, $nextId]);
                    ActivityLog::record('compta.week_opening', 'weeks', $nextId,
                        ['opening_balance' => (int) $next['opening_balance'], 'starts_at' => $next['starts_at']],
                        ['opening_balance' => $r['F'], 'starts_at' => $week['cut_at']],
                        'Compte de début de la semaine suivante mis à jour : ' . self::fmtSigned((int) $next['opening_balance']) . ' → ' . self::fmtSigned($r['F']));
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            ActivityLog::endBatch();
            self::forget();
            throw $e;
        }
        ActivityLog::endBatch();
        self::forget();
        self::ensureFixedLines($nextId);
        return 'Semaine clôturée. Solde final : ' . self::fmtSigned($r['F']) . '. La semaine suivante est ouverte.';
    }

    /** Réglages à figer (sans les clés de travail). */
    private static function stripParams(array $params): array
    {
        unset($params['frozen']);
        return $params;
    }

    /** Peut-on rouvrir cette semaine ? Renvoie null si oui, sinon la raison. */
    public static function reopenBlocker(array $week): ?string
    {
        if (!self::isClosed($week)) {
            return 'Cette semaine n\'est pas clôturée.';
        }
        $later = Database::fetch(
            "SELECT * FROM weeks WHERE status = 'closed' AND (starts_at > ? OR (starts_at = ? AND id > ?)) ORDER BY starts_at LIMIT 1",
            [$week['starts_at'], $week['starts_at'], (int) $week['id']]
        );
        if ($later !== null) {
            return 'Rouvre d\'abord la semaine la plus récente (' . self::shortLabel($later) . ') : on rouvre dans l\'ordre.';
        }
        $next = self::next($week);
        if ($next !== null && $next['status'] === 'verifying') {
            return 'La semaine suivante est en vérification : reviens d\'abord à sa saisie.';
        }
        return null;
    }

    /** Ce qui va changer si on rouvre (affiché avant d'appliquer). */
    public static function reopenPreview(array $week): array
    {
        $next = self::next($week);
        $items = [
            'La semaine repasse à l\'étape « coupée » : CA, primes, bonus, cases payées et heure de coupure redeviennent modifiables.',
            'Les pointages de la semaine (du ' . fmt_datetime($week['starts_at']) . ' au ' . fmt_datetime($week['cut_at']) . ') redeviennent corrigeables.',
            'Les montants figés (solde final ' . self::fmtSigned((int) $week['final_balance']) . ') seront recalculés à la nouvelle clôture.',
        ];
        if ($next !== null) {
            $items[] = 'La semaine suivante (' . self::shortLabel($next) . ') ne pourra pas être clôturée tant que celle-ci ne l\'est pas à nouveau ; son compte de début sera mis à jour à ce moment-là.';
        }
        return $items;
    }

    /** Rouvre la dernière semaine clôturée. $reload : reprendre les réglages actuels. */
    public static function reopen(array $actor, int $weekId, bool $reload, string $reason): string
    {
        if (!Permissions::can('compta.reopen_week')) {
            throw new DomainException('Ton grade ne te permet pas de rouvrir une semaine.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new FormError(['reason' => 'Le motif est obligatoire.']);
        }
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $week = self::lockWeek($weekId);
            $blocker = self::reopenBlocker($week);
            if ($blocker !== null) {
                throw new DomainException($blocker);
            }
            $now = now();
            Database::query(
                "UPDATE weeks SET status = 'cut', reopened_at = ?, reopened_by = ?, updated_at = ?" . ($reload ? ', settings_snapshot = NULL' : '') . ' WHERE id = ?',
                [$now, (int) $actor['id'], $now, $weekId]
            );
            ActivityLog::record('compta.reopen', 'weeks', $weekId,
                ['status' => 'closed', 'final_balance' => (int) $week['final_balance'], 'settings_snapshot_kept' => true],
                ['status' => 'cut', 'settings_snapshot_kept' => !$reload],
                'Semaine rouverte : ' . self::label($week) . ($reload ? ' (réglages actuels repris)' : ''), $reason);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        self::forget();
        return 'Semaine rouverte. Corrige ce qu\'il faut, puis repasse par la vérification et la clôture.'
            . ($reload ? ' Elle se calcule maintenant avec les réglages actuels.' : ' Elle garde les réglages de l\'époque.');
    }
}
