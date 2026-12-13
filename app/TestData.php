<?php
/**
 * Données de test (cahier des charges, « Données et documentation ») :
 * un jeu de fausses données se charge d'un clic et se supprime d'un clic,
 * pour qu'il ne reste rien en production. Permission testdata.manage.
 *
 * Contenu : des employés de tous les grades (avec un faux compte Discord),
 * leurs créneaux, plusieurs semaines de pointages (avec des pauses, des jours
 * ratés, des absences justifiées), des personnes en service et en pause en ce
 * moment, un licenciement, une mort RP, un dossier en attente, une demande de
 * changement de créneau, des contrats payés et impayés, des dépenses fixes,
 * exceptionnelles et des dons, des avertissements et des félicitations.
 *
 * Compta :
 *   - si la compta n'est pas démarrée, elle démarre 3 semaines en arrière ;
 *     les 3 semaines passées sont remplies puis clôturées, la semaine en cours
 *     reste ouverte ;
 *   - si elle est déjà démarrée, les données vont dans la semaine en cours
 *     (les semaines clôturées ne sont jamais touchées).
 *
 * Suppression : chaque ligne créée est notée dans test_data_registry. Le
 * bouton « Supprimer » efface ces lignes ET tout ce qui s'y rattache (même
 * créé ensuite à la main : un avertissement posé sur un faux employé, une
 * ligne du journal sur un faux contrat…). Les vraies données restent.
 */

declare(strict_types=1);

final class TestData
{
    /** Tables à id auto-incrémenté dont les nouvelles lignes sont notées au registre. */
    private const TABLES = [
        'accounts', 'characters', 'character_grade_history', 'employment_periods',
        'character_slot_assignments', 'slot_change_requests', 'justified_absences',
        'shifts', 'shift_pauses', 'weeks', 'week_salaries', 'contracts', 'contract_payments',
        'fixed_expenses', 'week_expenses', 'tax_brackets', 'cap_brackets', 'tax_regimes',
        'warnings', 'commendations', 'activity_log',
    ];

    private const FIRST = ['Tony', 'Lola', 'Marco', 'Inès', 'Kevin', 'Sarah', 'Jordan', 'Nadia', 'Hugo', 'Maya',
        'Enzo', 'Chloé', 'Rayan', 'Léa', 'Malik', 'Jade', 'Yanis', 'Zoé', 'Nolan', 'Lina'];
    private const LAST = ['Moretti', 'Vasquez', 'Kowalski', 'Benali', 'Durand', 'Okafor', 'Lambert', 'Rossi',
        'Fontaine', 'Navarro', 'Petrov', 'Garnier', 'Diallo', 'Marchand', 'Costa', 'Leroy', 'Silva', 'Martin', 'Roux', 'Weber'];

    public static function isLoaded(): bool
    {
        return (int) Database::value('SELECT COUNT(*) FROM test_data_registry') > 0;
    }

    /** Résumé du registre : [table => nombre]. */
    public static function summary(): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT table_name, COUNT(*) AS n FROM test_data_registry GROUP BY table_name ORDER BY table_name') as $r) {
            $out[$r['table_name']] = (int) $r['n'];
        }
        return $out;
    }

    private static function assertAllowed(): void
    {
        if (!Permissions::can('testdata.manage')) {
            throw new DomainException('Ton grade ne te permet pas de gérer les données de test.');
        }
    }

    // =========================================================================
    // Chargement
    // =========================================================================

    public static function load(array $actor): string
    {
        self::assertAllowed();
        if (self::isLoaded()) {
            throw new DomainException('Les données de test sont déjà chargées : supprime-les d\'abord pour les recharger.');
        }
        $grades = array_values(array_filter(Organization::grades(), fn ($g) => (int) $g['is_external'] === 0));
        $slots = Hours::slots();
        if ($grades === []) {
            throw new DomainException('Aucun grade interne : crée d\'abord les grades dans les Réglages.');
        }

        // Point de départ de chaque table : tout ce qui dépasse sera noté au registre.
        $marks = [];
        foreach (self::TABLES as $t) {
            $marks[$t] = (int) Database::value("SELECT COALESCE(MAX(id), 0) FROM \"$t\"");
        }

        $report = [];
        try {
            Permissions::elevate(function () use ($actor, $grades, $slots, &$report): void {
                self::build($actor, $grades, $slots, $report);
            });
        } finally {
            // Même en cas d'erreur, tout ce qui a été créé est noté : le bouton
            // « Supprimer » peut alors nettoyer.
            $now = now();
            foreach (self::TABLES as $t) {
                Database::query(
                    "INSERT INTO test_data_registry (table_name, row_id, created_at)
                     SELECT CAST(? AS VARCHAR), id, CAST(? AS TIMESTAMP) FROM \"$t\" WHERE id > ?
                     ON CONFLICT DO NOTHING",
                    [$t, $now, $marks[$t]]
                );
            }
            Compta::forget();
        }

        ActivityLog::record('test.load', null, null, null, $report, 'Données de test chargées');
        return 'Données de test chargées : ' . implode(', ', array_map(fn ($k, $v) => $v . ' ' . $k, array_keys($report), $report)) . '.';
    }

    private static function rnd(int $min, int $max): int
    {
        return random_int($min, $max);
    }

    private static function build(array $actor, array $grades, array $slots, array &$report): void
    {
        $now = now();
        $nowTs = time();
        $actorId = (int) $actor['id'];

        // --- Compta : démarrée 3 semaines en arrière si besoin ----------------
        $startedHere = false;
        if (Compta::current() === null) {
            $start = date('Y-m-d 00:00', strtotime('-21 days', strtotime('today')));
            Compta::start($actor, ['starts_at' => str_replace(' ', 'T', $start), 'opening_balance' => '2500000']);
            $startedHere = true;
        }
        $from = $startedHere ? strtotime((string) Compta::current()['starts_at']) : strtotime(Garage::weekStart());
        $from = max($from, $nowTs - 30 * 86400);

        // --- Paliers (seulement s'il n'y en a aucun) -------------------------
        // Règles fiscales : si aucun impôt n'est actif, des règles de test (supprimées avec les données de test).
        $inForce = TaxRules::inForceAt(now());
        if ($inForce === null || array_filter($inForce['config']['taxes'], fn ($t) => $t['enabled']) === []) {
            $post = [
                'name' => 'Règles de test', 'effective_from' => '2000-01-01T00:01',
                'notes' => 'Créées par les données de test : supprimées avec elles.',
                'taxes' => [[
                    'name' => 'Impôt (test)', 'enabled' => '1', 'base_preset' => 'D', 'lookup_mode' => 'same',
                    'reading' => 'upto', 'method' => 'single', 'outside' => 'nearest',
                    'brackets' => [
                        ['threshold' => '1000000', 'rate' => '5'], ['threshold' => '3000000', 'rate' => '10'],
                        ['threshold' => '6000000', 'rate' => '15'], ['threshold' => '10000000', 'rate' => '20'],
                    ],
                    'rounding' => 'nearest', 'round_to' => '1',
                ]],
                'cap' => ['base_preset' => 'C', 'reading' => 'from', 'outside' => 'nearest'],
                'kpi' => array_map(fn ($k) => ['label' => $k['label'], 'hint' => $k['hint'], 'base_preset' => (string) TaxRules::presetOf($k['base'], 'kpi')], TaxRules::defaultKpi()),
            ];
            TaxRules::save($actor, 0, $post);
        }
        if (Compta::capBrackets() === []) {
            $levels = Organization::levels();
            foreach ([[0, 0.6], [1500000, 1.0], [4000000, 1.5]] as [$th, $k]) {
                $cap = [];
                foreach ($levels as $i => $l) {
                    $base = $i === 0 ? 150000 : ($i === 1 ? 120000 : 80000);
                    $cap[(int) $l['id']] = (string) (int) round($base * $k);
                }
                Compta::saveCapBracket($actor, 0, ['threshold_min' => (string) $th, 'cap' => $cap]);
            }
        }

        // --- Dépenses fixes ---------------------------------------------------
        Compta::saveFixedExpense($actor, 0, ['label' => 'Loyer du garage (test)', 'amount' => '150000', 'is_active' => '1']);
        Compta::saveFixedExpense($actor, 0, ['label' => 'Stock de pièces (test)', 'amount' => '80000', 'is_active' => '1']);

        // --- Employés ---------------------------------------------------------
        $names = [];
        $f = self::FIRST;
        $l = self::LAST;
        shuffle($f);
        shuffle($l);
        $pick = function () use (&$f, &$l): array {
            return [array_pop($f) ?? 'Test', array_pop($l) ?? 'Test'];
        };
        $people = [];  // [cid => ['grade' => …, 'hired' => ts, 'left' => ?ts, 'slots' => [jour => slot]]]
        $makePerson = function (array $grade, string $status, int $hiredTs, ?int $leftTs = null, ?string $reason = null) use ($pick, $slots, $actorId, &$people, $now): int {
            static $n = 0;
            $n++;
            [$first, $last] = $pick();
            Database::query(
                'INSERT INTO accounts (discord_id, discord_username, discord_global_name, avatar_url, created_at) VALUES (?, ?, ?, ?, ?)',
                ['test' . str_pad((string) $n, 6, '0', STR_PAD_LEFT) . random_int(1000, 9999), mb_strtolower($first) . '.' . mb_strtolower($last) . '.test',
                 $first . ' (test)', 'https://cdn.discordapp.com/embed/avatars/' . ($n % 6) . '.png', $now]
            );
            $accountId = Database::lastId();
            $hired = date('Y-m-d H:i:s', $hiredTs);
            Database::query(
                "INSERT INTO characters (account_id, first_name, last_name, phone, birth_date, game_uuid, rib, license_url, status, grade_id, reviewed_by, reviewed_at, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$accountId, $first, $last, '555-' . random_int(1000, 9999), date('Y-m-d', strtotime('-' . random_int(20, 45) . ' years')),
                 (string) random_int(10000, 99999), (string) random_int(10000000, 99999999), 'https://i.imgur.com/test' . $n . '.png',
                 $status, $status === 'pending' ? null : (int) $grade['id'], $status === 'pending' ? null : $actorId, $status === 'pending' ? null : $hired, $hired]
            );
            $cid = Database::lastId();
            if ($status !== 'pending') {
                Database::query(
                    'INSERT INTO employment_periods (character_id, hired_at, hired_by, left_at, departure_reason, pay_last_week, departed_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$cid, $hired, $actorId, $leftTs === null ? null : date('Y-m-d H:i:s', $leftTs), $reason, $reason === null ? null : ($reason === 'dead' ? 0 : 1), $reason === null ? null : $actorId, $now]
                );
                Database::query(
                    'INSERT INTO character_grade_history (character_id, grade_id, starts_at, ends_at, changed_by) VALUES (?, ?, ?, ?, ?)',
                    [$cid, (int) $grade['id'], $hired, $leftTs === null ? null : date('Y-m-d H:i:s', $leftTs), $actorId]
                );
            }
            // Créneaux : un par jour (souvent le même toute la semaine).
            $days = [];
            if ($slots !== [] && ((int) $grade['subject_to_slot'] === 1 || $status === 'pending')) {
                $main = $slots[array_rand($slots)];
                $other = $slots[array_rand($slots)];
                foreach (range(1, 7) as $d) {
                    $days[$d] = (int) (($d >= 6 && random_int(0, 2) === 0) ? $other['id'] : $main['id']);
                    Database::query(
                        'INSERT INTO character_slot_assignments (character_id, weekday, slot_id, valid_from, created_by) VALUES (?, ?, ?, ?, ?)',
                        [$cid, $d, $days[$d], $hired, $actorId]
                    );
                }
            }
            $people[$cid] = ['grade' => $grade, 'hired' => $hiredTs, 'left' => $leftTs, 'slots' => $days, 'status' => $status];
            return $cid;
        };

        $hiredBase = $from - 20 * 86400;
        foreach ($grades as $i => $g) {
            $count = (int) $g['subject_to_slot'] === 1 && $i >= count($grades) - 3 ? 2 : 1;
            for ($k = 0; $k < $count; $k++) {
                $makePerson($g, 'active', $hiredBase + random_int(0, 10) * 86400);
            }
        }
        // Une recrue arrivée en cours de route.
        $low = end($grades);
        $makePerson($low, 'active', $from + 6 * 86400 + 3600 * 14);
        // Départs : un licenciement, une mort RP.
        $mid = $grades[(int) floor(count($grades) * 0.7)] ?? $low;
        $fired = $makePerson($mid, 'departed', $hiredBase, $from + 9 * 86400 + 3600 * 18, 'fired');
        $dead = $makePerson($low, 'dead', $hiredBase, $from + 13 * 86400 + 3600 * 2, 'dead');
        // Dossier en attente.
        $makePerson($low, 'pending', $nowTs - 3 * 3600);
        $report['employés'] = count($people);

        // --- Pointages --------------------------------------------------------
        $zones = Garage::zones();
        $defaultZone = Garage::defaultZoneId();
        $zoneIds = array_map(fn ($z) => (int) $z['id'], $zones);
        $slotById = [];
        foreach ($slots as $s) {
            $slotById[(int) $s['id']] = $s;
        }
        $shiftCount = 0;
        $insertShift = function (int $cid, int $startTs, int $endTs, bool $withPause, ?int $periodId) use (&$shiftCount, $defaultZone, $now): void {
            $reason = 'manual';
            Database::query(
                'INSERT INTO shifts (character_id, employment_period_id, zone_id, started_at, ended_at, end_reason, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$cid, $periodId, $defaultZone, date('Y-m-d H:i:s', $startTs), date('Y-m-d H:i:s', $endTs), $reason, $now]
            );
            $sid = Database::lastId();
            if ($withPause && $endTs - $startTs > 3600) {
                $p = $startTs + random_int(20, 40) * 60;
                Database::query('INSERT INTO shift_pauses (shift_id, started_at, ended_at, created_at) VALUES (?, ?, ?, ?)',
                    [$sid, date('Y-m-d H:i:s', $p), date('Y-m-d H:i:s', $p + random_int(4, 9) * 60), $now]);
            }
            $shiftCount++;
        };
        $periodOf = fn (int $cid) => (int) Database::value('SELECT id FROM employment_periods WHERE character_id = ? ORDER BY id DESC LIMIT 1', [$cid]) ?: null;

        $today = strtotime('today');
        foreach ($people as $cid => $p) {
            if ($p['status'] === 'pending') {
                continue;
            }
            $pid = $periodOf($cid);
            for ($day = strtotime(date('Y-m-d', $from)); $day <= $today; $day += 86400) {
                $day = strtotime(date('Y-m-d', $day)); // passages à l'heure d'été / d'hiver
                if ($day < strtotime(date('Y-m-d', $p['hired'])) + 86400 || ($p['left'] !== null && $day >= strtotime(date('Y-m-d', $p['left'])))) {
                    continue;
                }
                if (random_int(1, 100) <= 18) {
                    continue; // jour sans pointage (quota raté)
                }
                $wd = (int) date('N', $day);
                if ($p['slots'] !== [] && isset($slotById[$p['slots'][$wd] ?? 0])) {
                    $s = $slotById[$p['slots'][$wd]];
                    $slotStart = $day + (int) $s['start_minute'] * 60;
                    $slotEnd = $day + (int) $s['end_minute'] * 60;
                    $late = random_int(1, 100) <= 15;
                    $startTs = $slotStart + random_int(0, $late ? 200 : 60) * 60;
                    $endTs = $startTs + random_int($late ? 30 : 95, 210) * 60;
                    $endTs = min($endTs, $day + 86400 - 60, max($slotEnd, $startTs + 3600));
                } else {
                    $startTs = $day + random_int(10, 21) * 3600 + random_int(0, 59) * 60;
                    $endTs = min($startTs + random_int(60, 240) * 60, $day + 86400 - 60);
                }
                if ($p['left'] !== null && $endTs >= $p['left']) {
                    $endTs = $p['left'] - 60;
                }
                if ($endTs > $nowTs - 3 * 3600 || $endTs - $startTs < 600) {
                    continue; // aujourd'hui : on garde de la place pour les services en cours
                }
                $insertShift($cid, $startTs, $endTs, random_int(1, 100) <= 30, $pid);
            }
        }

        // En service maintenant : trois personnes, dont une en pause et une en intervention.
        $actives = array_keys(array_filter($people, fn ($p) => $p['status'] === 'active'));
        shuffle($actives);
        $interv = null;
        foreach ($zones as $z) {
            if ($z['zone_type'] === 'intervention') {
                $interv = (int) $z['id'];
            }
        }
        foreach (array_slice($actives, 0, 3) as $i => $cid) {
            $startTs = $nowTs - random_int(25, 120) * 60;
            Database::query(
                'INSERT INTO shifts (character_id, employment_period_id, zone_id, started_at, created_at) VALUES (?, ?, ?, ?, ?)',
                [$cid, $periodOf($cid), $i === 1 && $interv !== null ? $interv : $defaultZone, date('Y-m-d H:i:s', $startTs), $now]
            );
            $sid = Database::lastId();
            if ($i === 2) {
                Database::query('INSERT INTO shift_pauses (shift_id, started_at, created_at) VALUES (?, ?, ?)', [$sid, date('Y-m-d H:i:s', $nowTs - 120), $now]);
            }
            $shiftCount++;
        }
        $report['pointages'] = $shiftCount;

        // Absences justifiées, demande de créneau.
        $slotPeople = array_keys(array_filter($people, fn ($p) => $p['status'] === 'active' && $p['slots'] !== []));
        foreach (array_slice($slotPeople, 0, 2) as $cid) {
            $day = date('Y-m-d', $today - random_int(1, 5) * 86400);
            if (!Garage::isLocked($day . ' 12:00:00')) {
                Database::query('INSERT INTO justified_absences (character_id, day, reason, created_by, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$cid, $day, 'Rendez-vous RP prévenu à l\'avance (test)', $actorId, $now]);
            }
        }
        if ($slotPeople !== [] && count($slots) > 1) {
            $cid = end($slotPeople);
            Database::query("INSERT INTO slot_change_requests (character_id, status, note, requested_at) VALUES (?, 'pending', ?, ?)", [$cid, 'Je travaille en journée IRL (test)', $now]);
            $rid = Database::lastId();
            $target = $slots[count($slots) - 1];
            foreach (range(1, 7) as $d) {
                Database::query('INSERT INTO slot_change_request_items (request_id, weekday, slot_id) VALUES (?, ?, ?)', [$rid, $d, (int) $target['id']]);
            }
        }

        // --- Contrats ---------------------------------------------------------
        $contractStart = date('Y-m-d', $from - 7 * 86400);
        $contracts = [];
        foreach ([
            ['company', 'Bahama Mamas (test)', '120000', 'incoming', 'company_staff'],
            ['company', 'Pacific Bluffs Taxi (test)', '75000', 'incoming', 'company'],
            ['individual', 'Vito Scaletta (test)', '40000', 'incoming', 'company'],
            ['company', 'LS Customs Pièces (test)', '60000', 'outgoing', 'company'],
        ] as [$type, $name, $amount, $dir, $cov]) {
            $contracts[] = Compta::createContract($actor, [
                'party_type' => $type, 'party_name' => $name, 'amount_per_week' => $amount, 'direction' => $dir,
                'coverage' => $cov, 'start_date' => $contractStart, 'end_date' => '', 'status' => 'active', 'notes' => 'Contrat de test',
            ]);
        }
        $report['contrats'] = count($contracts);

        // --- Semaines ---------------------------------------------------------
        $weeksDone = 0;
        if ($startedHere) {
            for ($w = 0; $w < 3; $w++) {
                $week = Compta::current();
                $wid = (int) $week['id'];
                $cutTs = strtotime((string) $week['starts_at']) + 7 * 86400;
                if ($cutTs > $nowTs - 3600) {
                    break;
                }
                self::fillWeek($actor, $week, $contracts, $w, $people);
                Compta::cut($actor, $wid, date('Y-m-d\TH:i', $cutTs));
                // Solde réel en jeu : calculé APRÈS la coupure (avant, la semaine
                // compte les heures jusqu'à maintenant), avec parfois un petit écart.
                Compta::forget();
                $f = (int) Compta::compute(Compta::week($wid))['F'];
                Compta::setRealBalance($actor, $wid, (string) ($f + (random_int(0, 2) === 0 ? random_int(-3, 3) * 1000 : 0)));
                Compta::startVerify($actor, $wid);
                Compta::close($actor, $wid, true);
                $weeksDone++;
            }
        }
        $current = Compta::current();
        if ($current !== null && Compta::isEditable($current)) {
            self::fillWeek($actor, $current, $contracts, 3, $people, true, $startedHere);
        }
        $report['semaines clôturées'] = $weeksDone;

        // --- Discipline -------------------------------------------------------
        $types = Discipline::types();
        $weekIds = array_map(fn ($w) => (int) $w['id'], Compta::weeks());
        $nWarn = 0;
        $nComm = 0;
        $reasons = ['40 minutes de retard sur son créneau', 'Comportement limite avec un client', 'Absent sans prévenir', 'Véhicule de service laissé ouvert', 'Ne répond pas à la radio'];
        foreach ($people as $cid => $p) {
            if ($p['status'] === 'pending') {
                continue;
            }
            $n = $cid === $fired ? 3 : (random_int(1, 100) <= 35 ? random_int(1, 2) : 0);
            for ($k = 0; $k < $n && $types !== []; $k++) {
                $t = $types[array_rand($types)];
                $at = max($p['hired'] + 86400, $nowTs - random_int(1, 40) * 86400);
                if ($p['left'] !== null) {
                    $at = min($at, $p['left'] - 3600);
                }
                $weekId = self::weekAt($at);
                $old = $at < $nowTs - Discipline::inactiveAfterDays() * 86400 && random_int(0, 1) === 1;
                Database::query(
                    "INSERT INTO warnings (character_id, warning_type_id, week_id, reason, malus_amount, status, inactivated_at, inactivated_by, created_by, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$cid, (int) $t['id'], $weekId, $reasons[array_rand($reasons)] . ' (test)', $weekId === null ? 0 : (int) $t['malus_amount'],
                     $old ? 'inactive' : 'active', $old ? $now : null, $old ? $actorId : null, $actorId, date('Y-m-d H:i:s', $at)]
                );
                $nWarn++;
            }
            if (random_int(1, 100) <= 30) {
                $at = max($p['hired'] + 86400, $nowTs - random_int(1, 20) * 86400);
                $weekId = self::weekAt($at, true);
                $bonus = $weekId !== null && random_int(0, 1) === 1 ? 5000 * random_int(1, 4) : 0;
                Database::query('INSERT INTO commendations (character_id, week_id, reason, bonus_amount, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                    [$cid, $weekId, 'A sauvé une intervention compliquée (test)', $bonus, $actorId, date('Y-m-d H:i:s', $at)]);
                $nComm++;
            }
        }
        // Un employé actif à 3 avertissements : le site propose son licenciement.
        $target = $actives[3] ?? null;
        if ($target !== null && $types !== []) {
            $cw = Compta::current();
            for ($k = 0; $k < 3; $k++) {
                Database::query(
                    "INSERT INTO warnings (character_id, warning_type_id, week_id, reason, malus_amount, status, created_by, created_at) VALUES (?, ?, ?, ?, 0, 'active', ?, ?)",
                    [$target, (int) $types[$k % count($types)]['id'], $cw !== null && Compta::isEditable($cw) ? (int) $cw['id'] : null, $reasons[$k] . ' (test)', $actorId, date('Y-m-d H:i:s', $nowTs - (3 - $k) * 86400)]
                );
                $nWarn++;
            }
        }
        $report['avertissements'] = $nWarn;
        $report['félicitations'] = $nComm;
    }

    /** Semaine (non clôturée si $editable) qui contient l'instant $ts, ou null. */
    private static function weekAt(int $ts, bool $editable = false): ?int
    {
        $at = date('Y-m-d H:i:s', $ts);
        $w = Database::fetch(
            'SELECT * FROM weeks WHERE starts_at <= ? AND (cut_at IS NULL OR cut_at > ?) ORDER BY starts_at DESC LIMIT 1',
            [$at, $at]
        );
        if ($w === null) {
            return null;
        }
        if ($w['status'] === 'closed' || $w['status'] === 'verifying') {
            return null; // une semaine figée ne reçoit plus de montant
        }
        return (int) $w['id'];
    }

    /** CA, dépenses, contrats, primes fixes d'une semaine (ouverte). */
    private static function fillWeek(array $actor, array $week, array $contracts, int $index, array $people, bool $current = false, bool $own = true): void
    {
        $wid = (int) $week['id'];
        Compta::ensureFixedLines($wid);
        // Semaine réelle (compta déjà démarrée) : on n'écrit que des lignes de test,
        // jamais sur les saisies existantes (CA, solde réel, vraies dépenses).
        if ($own) {
            Compta::setRevenue($actor, $wid, (string) (random_int(14, 26) * 100000));
        }
        $testFixed = array_map('intval', array_column(Database::fetchAll("SELECT id FROM fixed_expenses WHERE label LIKE '%(test)'"), 'id'));
        foreach (Compta::weekExpenses($week)['fixed'] as $e) {
            if (!in_array((int) $e['fixed_expense_id'], $testFixed, true)) {
                continue;
            }
            if ((int) $e['is_paid'] === 0 && !($current && random_int(0, 1) === 0)) {
                Compta::setExpensePaid($actor, (int) $e['id'], true);
            }
        }
        Compta::addExpense($actor, $wid, ['expense_type' => 'exceptional', 'label' => 'Réparation dépanneuse (test)', 'amount' => (string) (random_int(2, 9) * 10000), 'is_paid' => '1']);
        if ($index % 2 === 0) {
            Compta::addExpense($actor, $wid, ['expense_type' => 'donation', 'label' => 'Don à l\'hôpital (test)', 'amount' => '25000', 'is_paid' => '1']);
        }
        // Contrats : le taxi paie une semaine sur deux (impayés visibles), le reste paie.
        foreach ($contracts as $i => $cid) {
            if ($i === 1 && $index % 2 === 1) {
                continue;
            }
            if ($current && $i >= 2) {
                continue; // semaine en cours : il reste des cases à cocher
            }
            try {
                Compta::setContractPaid($actor, $wid, $cid, $wid, true);
            } catch (DomainException) {
                // pas dû cette semaine-là
            }
        }
        // Primes fixes et quelques bonus.
        $rows = Compta::compute(Compta::week($wid))['rows'];
        foreach ($rows as $cid => $r) {
            if (!isset($people[$cid])) {
                continue;
            }
            $post = [];
            if ($r['pay_mode'] === 'fixed' && !$current) {
                $post['fixed_amount'] = (string) (random_int(6, 12) * 10000);
            }
            if (random_int(1, 100) <= 20) {
                $post['bonus_amount'] = (string) (random_int(1, 5) * 2000);
                $post['bonus_note'] = 'Rush du week-end (test)';
            }
            if ($post !== []) {
                Compta::saveSalaryInputs($actor, $wid, $cid, $post);
            }
        }
    }

    // =========================================================================
    // Suppression
    // =========================================================================

    public static function clear(array $actor): string
    {
        self::assertAllowed();
        $reg = [];
        foreach (Database::fetchAll('SELECT table_name, row_id FROM test_data_registry') as $r) {
            $reg[$r['table_name']][] = (int) $r['row_id'];
        }
        if ($reg === []) {
            return 'Aucune donnée de test à supprimer.';
        }
        $ids = fn (string $t): array => $reg[$t] ?? [0];
        $in = fn (array $list): string => implode(',', array_map('intval', $list ?: [0]));

        $chars = $in($ids('characters'));
        $accounts = $in($ids('accounts'));
        $weeks = $in($ids('weeks'));
        $contracts = $in($ids('contracts'));
        $fixed = $in($ids('fixed_expenses'));
        $shifts = "SELECT id FROM shifts WHERE character_id IN ($chars) OR id IN (" . $in($ids('shifts')) . ')';

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            // Journal : lignes notées, lignes sur des éléments de test, lignes des faux comptes.
            foreach ($reg as $table => $list) {
                if ($table === 'activity_log') {
                    continue;
                }
                Database::query("DELETE FROM activity_log WHERE entity_type = ? AND entity_id IN (" . $in($list) . ')', [$table]);
            }
            Database::query("DELETE FROM activity_log WHERE id IN (" . $in($ids('activity_log')) . ") OR account_id IN ($accounts) OR undone_by IN ($accounts)");

            // Compta.
            Database::query("DELETE FROM contract_payments WHERE id IN (" . $in($ids('contract_payments')) . ") OR contract_id IN ($contracts) OR due_week_id IN ($weeks) OR counted_week_id IN ($weeks)");
            Database::query("DELETE FROM week_expenses WHERE id IN (" . $in($ids('week_expenses')) . ") OR week_id IN ($weeks) OR fixed_expense_id IN ($fixed)");
            Database::query("DELETE FROM week_salaries WHERE week_id IN ($weeks) OR character_id IN ($chars)");
            Database::query("DELETE FROM week_day_stats WHERE week_id IN ($weeks) OR character_id IN ($chars)");

            // Discipline : celles des faux employés partent ; les vraies qui
            // pointaient une semaine de test perdent ce rattachement.
            Database::query("DELETE FROM warnings WHERE character_id IN ($chars) OR id IN (" . $in($ids('warnings')) . ')');
            Database::query("DELETE FROM commendations WHERE character_id IN ($chars) OR id IN (" . $in($ids('commendations')) . ')');
            Database::query("UPDATE warnings SET week_id = NULL WHERE week_id IN ($weeks)");
            Database::query("UPDATE commendations SET week_id = NULL WHERE week_id IN ($weeks)");

            // Pointeuse, créneaux, absences.
            Database::query("DELETE FROM shift_pauses WHERE shift_id IN ($shifts) OR id IN (" . $in($ids('shift_pauses')) . ')');
            Database::query("DELETE FROM shifts WHERE character_id IN ($chars) OR id IN (" . $in($ids('shifts')) . ')');
            Database::query("DELETE FROM justified_absences WHERE character_id IN ($chars) OR id IN (" . $in($ids('justified_absences')) . ')');
            Database::query("DELETE FROM slot_change_requests WHERE character_id IN ($chars)");
            Database::query("DELETE FROM character_slot_assignments WHERE character_id IN ($chars)");

            // Personnes.
            Database::query("DELETE FROM character_grade_history WHERE character_id IN ($chars)");
            Database::query("DELETE FROM employment_periods WHERE character_id IN ($chars)");
            Database::query("DELETE FROM characters WHERE id IN ($chars)");
            Database::query("UPDATE characters SET reviewed_by = NULL WHERE reviewed_by IN ($accounts)");
            Database::query("DELETE FROM accounts WHERE id IN ($accounts)");

            // Le reste.
            Database::query("DELETE FROM contracts WHERE id IN ($contracts)");
            Database::query("DELETE FROM fixed_expenses WHERE id IN ($fixed)");
            Database::query("DELETE FROM tax_brackets WHERE id IN (" . $in($ids('tax_brackets')) . ')');
            Database::query("UPDATE weeks SET tax_regime_id = NULL WHERE tax_regime_id IN (" . $in($ids('tax_regimes')) . ')');
            Database::query("DELETE FROM tax_regimes WHERE id IN (" . $in($ids('tax_regimes')) . ')');
            Database::query("DELETE FROM cap_brackets WHERE id IN (" . $in($ids('cap_brackets')) . ')');
            Database::query("DELETE FROM weeks WHERE id IN ($weeks)");
            if ((int) Database::value('SELECT COUNT(*) FROM weeks') === 0) {
                Settings::set('starting_balance', '0', (int) $actor['id']);
            }
            Database::query('DELETE FROM test_data_registry');
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Compta::forget();
        Permissions::forget();
        ActivityLog::record('test.clear', null, null, null, null, 'Données de test supprimées');
        return 'Données de test supprimées : il ne reste que les vraies données.'
            . ((int) Database::value('SELECT COUNT(*) FROM weeks') === 0 ? ' La compta est revenue à zéro : tu pourras la démarrer pour de vrai.' : '');
    }
}
