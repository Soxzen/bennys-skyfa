<?php
/**
 * Règles fiscales paramétrables : tout ce qui décide de l'impôt (et de la base
 * du plafond de salaire, et des champs du formulaire d'impôts) se règle depuis
 * le site, sans toucher au code.
 *
 * Un « jeu de règles » (table tax_regimes) a un nom, une date d'entrée en
 * vigueur et une configuration JSON :
 *
 *   taxes : un ou plusieurs impôts, additionnés. Chacun a :
 *     - base       : la somme imposée, composée librement (+ / − / ignoré) à
 *                    partir des montants de la semaine (CA, contrats, dépenses,
 *                    dons, salaires, compte de début…). Des préréglages donnent
 *                    les bases courantes (CA, bénéfice, solde B, C, D…).
 *     - lookup     : la somme sur laquelle on lit le palier (par défaut la même
 *                    que la base imposée ; ex. palier lu sur le CA, taux
 *                    appliqué au bénéfice).
 *     - reading    : seuils « jusqu'à » (upto) ou « à partir de » (from).
 *     - method     : « single » = un seul taux, celui du palier atteint, sur
 *                    toute la base ; « progressive » = par tranches, chaque
 *                    tranche de la base à son propre taux.
 *     - outside    : hors barème (au-delà du dernier seuil « jusqu'à », sous le
 *                    premier seuil « à partir de ») : « nearest » = palier le
 *                    plus proche, « none » = 0 %.
 *     - brackets   : [threshold, rate (%), fixed ($)] ; le montant fixe du
 *                    palier atteint s'ajoute (forfait).
 *     - allowance  : abattement retiré de la base imposée avant calcul.
 *     - min / max  : impôt minimum / maximum ; min_always : le minimum est dû
 *                    même si la base est nulle ou négative.
 *     - rounding / round_to : arrondi au plus proche, au-dessus ou en dessous,
 *                    à 1, 10, 100 ou 1 000 $ près.
 *   cap : base du plafond de salaire (composée de la même façon, sans les
 *         salaires ni les impôts), lecture « à partir de » ou « jusqu'à », et
 *         ce qu'on fait hors barème (palier le plus proche, pas de plafond,
 *         plafond à 0).
 *   kpi : les champs du formulaire d'impôts affichés en haut de la Compta
 *         (libellé, aide, somme composée).
 *
 * Une semaine applique le jeu de règles en vigueur à sa fin (coupure, ou
 * maintenant si elle n'est pas coupée), sauf si un gradé en choisit un autre
 * pour elle. À la clôture, les règles sont figées dans la semaine.
 * Montants : entiers, sans décimales.
 */

declare(strict_types=1);

final class TaxRules
{
    /** Montants de la semaine utilisables dans une base : clé => [libellé, aide]. */
    public const COMPONENTS = [
        'A'              => ['Compte début de semaine (A)', 'solde à l\'ouverture de la semaine'],
        'invoices'       => ['CA des factures', 'le CA saisi à la main'],
        'contracts_in'   => ['Contrats reçus payés', 'contrats « on nous paie » cochés payés'],
        'cash_error'     => ['Erreur de caisse', 'écart appliqué quand le solde réel en jeu remplace B'],
        'contracts_out'  => ['Contrats versés payés', 'contrats « on paie » cochés payés'],
        'fixed'          => ['Dépenses fixes payées', ''],
        'exceptional'    => ['Dépenses exceptionnelles payées', ''],
        'donations'      => ['Dons versés', ''],
        'salaries_dir'   => ['Salaires versés — direction', 'après plafond'],
        'salaries_staff' => ['Salaires versés — salariés', 'après plafond'],
        'taxes_before'   => ['Impôts calculés avant celui-ci', 'impôts placés plus haut dans la liste'],
        'taxes_total'    => ['Total des impôts', ''],
    ];

    /** Composants autorisés selon l'usage (la base du plafond est lue avant les salaires et les impôts). */
    public const USES = [
        'tax' => ['A', 'invoices', 'contracts_in', 'cash_error', 'contracts_out', 'fixed', 'exceptional', 'donations', 'salaries_dir', 'salaries_staff', 'taxes_before'],
        'cap' => ['A', 'invoices', 'contracts_in', 'cash_error', 'contracts_out', 'fixed', 'exceptional', 'donations'],
        'kpi' => ['A', 'invoices', 'contracts_in', 'cash_error', 'contracts_out', 'fixed', 'exceptional', 'donations', 'salaries_dir', 'salaries_staff', 'taxes_total'],
    ];

    /** Bases toutes faites : clé => [libellé, composants]. */
    public const PRESETS = [
        'ca'              => ['Chiffre d\'affaires (CA factures + contrats reçus)', ['invoices' => 1, 'contracts_in' => 1]],
        'ca_invoices'     => ['CA des factures seul', ['invoices' => 1]],
        'profit_gross'    => ['Bénéfice avant salaires (recettes − dépenses)', ['invoices' => 1, 'contracts_in' => 1, 'contracts_out' => -1, 'fixed' => -1, 'exceptional' => -1, 'donations' => -1]],
        'profit_net'      => ['Bénéfice après salaires (recettes − dépenses − salaires)', ['invoices' => 1, 'contracts_in' => 1, 'contracts_out' => -1, 'fixed' => -1, 'exceptional' => -1, 'donations' => -1, 'salaries_dir' => -1, 'salaries_staff' => -1]],
        'C'               => ['Compte avant frais (C = A + recettes)', ['A' => 1, 'invoices' => 1, 'contracts_in' => 1, 'cash_error' => 1]],
        'B'               => ['Solde après frais, avant salaires (B)', ['A' => 1, 'invoices' => 1, 'contracts_in' => 1, 'cash_error' => 1, 'contracts_out' => -1, 'fixed' => -1, 'exceptional' => -1, 'donations' => -1]],
        'D'               => ['Solde après frais et salaires (D)', ['A' => 1, 'invoices' => 1, 'contracts_in' => 1, 'cash_error' => 1, 'contracts_out' => -1, 'fixed' => -1, 'exceptional' => -1, 'donations' => -1, 'salaries_dir' => -1, 'salaries_staff' => -1]],
        'salaries'        => ['Total des salaires versés', ['salaries_dir' => 1, 'salaries_staff' => 1]],
        'salaries_dir'    => ['Salaires versés — direction', ['salaries_dir' => 1]],
        'salaries_staff'  => ['Salaires versés — salariés', ['salaries_staff' => 1]],
        'expenses'        => ['Dépenses payées, hors dons', ['contracts_out' => 1, 'fixed' => 1, 'exceptional' => 1]],
        'expenses_all'    => ['Dépenses payées, dons compris', ['contracts_out' => 1, 'fixed' => 1, 'exceptional' => 1, 'donations' => 1]],
        'donations'       => ['Dons versés', ['donations' => 1]],
        'taxes_total'     => ['Total des impôts', ['taxes_total' => 1]],
    ];

    public const READINGS = [
        'upto' => '« Jusqu\'à » : le premier palier dont le seuil atteint la somme',
        'from' => '« À partir de » : le dernier palier dont le seuil est dépassé',
    ];

    public const METHODS = [
        'single'      => 'Un seul taux, celui du palier atteint, sur toute la base',
        'progressive' => 'Par tranches : chaque tranche de la base à son propre taux',
    ];

    public const ROUNDINGS = ['nearest' => 'au plus proche', 'up' => 'au-dessus', 'down' => 'en dessous'];
    public const ROUND_TO = [1, 10, 100, 1000];

    public const CAP_OUTSIDE = [
        'nearest' => 'Palier le plus proche (plus petite tranche, ou dernière)',
        'none'    => 'Pas de plafond',
        'zero'    => 'Plafond à 0 $ (rien n\'est versé)',
    ];

    // =========================================================================
    // Configuration par défaut et anciens réglages
    // =========================================================================

    /** Champs du formulaire d'impôts d'origine. */
    public static function defaultKpi(): array
    {
        return [
            ['label' => 'Chiffre d\'affaires de la semaine', 'hint' => 'CA saisi + contrats reçus payés', 'base' => self::PRESETS['ca'][1]],
            ['label' => 'Compte bancaire avant frais', 'hint' => 'C = compte début + recettes', 'base' => self::PRESETS['C'][1]],
            ['label' => 'Salaires payés — direction', 'hint' => 'pôles de direction, primes incluses', 'base' => self::PRESETS['salaries_dir'][1]],
            ['label' => 'Salaires payés — salariés', 'hint' => 'autres pôles, primes incluses', 'base' => self::PRESETS['salaries_staff'][1]],
            ['label' => 'Total des dépenses', 'hint' => 'dépenses payées, hors dons', 'base' => self::PRESETS['expenses'][1]],
            ['label' => 'Dons versés', 'hint' => 'dons payés', 'base' => self::PRESETS['donations'][1]],
        ];
    }

    public static function defaultCap(): array
    {
        return ['base' => self::PRESETS['C'][1], 'reading' => 'from', 'outside' => 'nearest'];
    }

    /** Un impôt vide, prêt à remplir (valeurs par défaut du formulaire). */
    public static function blankTax(int $n = 1): array
    {
        return [
            'key'        => 'impot' . $n,
            'name'       => $n === 1 ? 'Impôt' : 'Impôt ' . $n,
            'enabled'    => true,
            'base'       => self::PRESETS['D'][1],
            'lookup'     => null,
            'reading'    => 'upto',
            'method'     => 'single',
            'outside'    => 'nearest',
            'brackets'   => [],
            'allowance'  => 0,
            'min'        => null,
            'min_always' => false,
            'max'        => null,
            'rounding'   => 'nearest',
            'round_to'   => 1,
        ];
    }

    /** Règles d'origine du site : un impôt lu « jusqu'à » sur D, un seul taux. */
    public static function legacyConfig(array $brackets): array
    {
        $taxes = [];
        if ($brackets !== []) {
            $t = self::blankTax(1);
            $t['name'] = 'Impôt';
            $t['brackets'] = array_map(fn ($b) => ['threshold' => (int) $b['threshold'], 'rate' => (float) $b['rate'], 'fixed' => 0], $brackets);
            usort($t['brackets'], fn ($a, $b) => $a['threshold'] <=> $b['threshold']);
            $taxes[] = $t;
        }
        return ['taxes' => $taxes, 'cap' => self::defaultCap(), 'kpi' => self::defaultKpi()];
    }

    /** Aucune règle enregistrée : pas d'impôt, plafond lu sur C, formulaire d'origine. */
    public static function emptyConfig(): array
    {
        return ['taxes' => [], 'cap' => self::defaultCap(), 'kpi' => self::defaultKpi()];
    }

    /** Complète une configuration lue en base (clés manquantes, types). */
    public static function hydrate(?array $config): array
    {
        $config ??= [];
        $out = [
            'taxes' => [],
            'cap'   => array_merge(self::defaultCap(), is_array($config['cap'] ?? null) ? $config['cap'] : []),
            'kpi'   => is_array($config['kpi'] ?? null) ? array_values($config['kpi']) : self::defaultKpi(),
        ];
        $out['cap']['base'] = self::cleanBase((array) $out['cap']['base'], 'cap');
        foreach ((array) ($config['taxes'] ?? []) as $i => $t) {
            if (!is_array($t)) {
                continue;
            }
            $tax = array_merge(self::blankTax($i + 1), $t);
            $tax['enabled'] = (bool) $tax['enabled'];
            $tax['min_always'] = (bool) $tax['min_always'];
            $tax['base'] = self::cleanBase((array) $tax['base'], 'tax');
            $tax['lookup'] = is_array($tax['lookup']) ? self::cleanBase($tax['lookup'], 'tax') : null;
            $tax['brackets'] = array_values(array_map(fn ($b) => [
                'threshold' => (int) ($b['threshold'] ?? 0),
                'rate'      => (float) ($b['rate'] ?? 0),
                'fixed'     => (int) ($b['fixed'] ?? 0),
            ], (array) $tax['brackets']));
            usort($tax['brackets'], fn ($a, $b) => $a['threshold'] <=> $b['threshold']);
            $tax['allowance'] = (int) $tax['allowance'];
            $tax['min'] = $tax['min'] === null || $tax['min'] === '' ? null : (int) $tax['min'];
            $tax['max'] = $tax['max'] === null || $tax['max'] === '' ? null : (int) $tax['max'];
            $tax['round_to'] = in_array((int) $tax['round_to'], self::ROUND_TO, true) ? (int) $tax['round_to'] : 1;
            $out['taxes'][] = $tax;
        }
        foreach ($out['kpi'] as &$k) {
            $k = [
                'label' => (string) ($k['label'] ?? ''),
                'hint'  => (string) ($k['hint'] ?? ''),
                'base'  => self::cleanBase((array) ($k['base'] ?? []), 'kpi'),
            ];
        }
        unset($k);
        return $out;
    }

    /** Garde seulement les composants autorisés, avec un coefficient −1 ou +1. */
    public static function cleanBase(array $base, string $use): array
    {
        $out = [];
        foreach (self::USES[$use] as $key) {
            $v = (int) ($base[$key] ?? 0);
            if ($v !== 0) {
                $out[$key] = $v > 0 ? 1 : -1;
            }
        }
        return $out;
    }

    // =========================================================================
    // Bases
    // =========================================================================

    /** Valeur d'une base : somme des composants × coefficient. */
    public static function evaluate(array $base, array $values): int
    {
        $sum = 0;
        foreach ($base as $key => $coef) {
            $sum += (int) $coef * (int) ($values[$key] ?? 0);
        }
        return $sum;
    }

    /** Clé du préréglage qui correspond exactement à cette base, ou null (personnalisée). */
    public static function presetOf(array $base, string $use): ?string
    {
        $clean = self::cleanBase($base, $use);
        ksort($clean);
        foreach (self::PRESETS as $key => [, $comps]) {
            if (array_diff_key($comps, array_flip(self::USES[$use])) !== []) {
                continue;
            }
            $c = $comps;
            ksort($c);
            if ($c === $clean) {
                return $key;
            }
        }
        return null;
    }

    /** Préréglages utilisables pour un usage. */
    public static function presetsFor(string $use): array
    {
        $allowed = array_flip(self::USES[$use]);
        return array_filter(self::PRESETS, fn ($p) => array_diff_key($p[1], $allowed) === []);
    }

    /** « CA des factures + Contrats reçus payés − Dons versés ». */
    public static function describeBase(array $base, bool $short = false): string
    {
        $preset = null;
        foreach (['tax', 'kpi', 'cap'] as $use) {
            $preset ??= self::presetOf($base, $use);
        }
        if ($preset !== null && $short) {
            return self::PRESETS[$preset][0];
        }
        if ($base === []) {
            return '0';
        }
        $parts = [];
        foreach ($base as $key => $coef) {
            $label = self::COMPONENTS[$key][0] ?? $key;
            $parts[] = ($parts === [] ? ($coef < 0 ? '− ' : '') : ($coef < 0 ? ' − ' : ' + ')) . $label;
        }
        return implode('', $parts);
    }

    // =========================================================================
    // Calcul d'un impôt
    // =========================================================================

    /**
     * Intervalles du barème : [[lo, hi, rate, fixed, index|null], …], lo exclu
     * pour « jusqu'à » (seuil inclus en haut), hi exclu pour « à partir de ».
     * index null = hors barème.
     */
    public static function intervals(array $tax): array
    {
        $b = $tax['brackets'];
        $n = count($b);
        if ($n === 0) {
            return [];
        }
        $out = [];
        $near = $tax['outside'] === 'nearest';
        if ($tax['reading'] === 'upto') {
            $lo = null;
            foreach ($b as $i => $br) {
                $out[] = [$lo, $br['threshold'], $br['rate'], $br['fixed'], $i];
                $lo = $br['threshold'];
            }
            $last = $b[$n - 1];
            $out[] = [$lo, null, $near ? $last['rate'] : 0.0, $near ? $last['fixed'] : 0, $near ? $n - 1 : null];
        } else {
            $first = $b[0];
            $out[] = [null, $first['threshold'], $near ? $first['rate'] : 0.0, $near ? $first['fixed'] : 0, $near ? 0 : null];
            foreach ($b as $i => $br) {
                $out[] = [$br['threshold'], $b[$i + 1]['threshold'] ?? null, $br['rate'], $br['fixed'], $i];
            }
        }
        return $out;
    }

    /** Intervalle qui contient $v (« jusqu'à » : lo < v ≤ hi ; « à partir de » : lo ≤ v < hi). */
    private static function intervalOf(array $intervals, string $reading, int $v): ?int
    {
        foreach ($intervals as $k => [$lo, $hi]) {
            if ($reading === 'upto') {
                if (($lo === null || $v > $lo) && ($hi === null || $v <= $hi)) {
                    return $k;
                }
            } elseif (($lo === null || $v >= $lo) && ($hi === null || $v < $hi)) {
                return $k;
            }
        }
        return null;
    }

    public static function roundAmount(float $raw, string $mode, int $to): int
    {
        $to = max(1, $to);
        $x = $raw / $to;
        $r = match ($mode) {
            'up'   => ceil($x - 1e-9),
            'down' => floor($x + 1e-9),
            default => round($x),
        };
        return (int) $r * $to;
    }

    /**
     * Calcule un impôt. $values : montants de la semaine (+ taxes_before).
     * Renvoie le détail : bases, palier, tranches, montant.
     */
    public static function computeTax(array $tax, array $values): array
    {
        $base = self::evaluate($tax['base'], $values);
        $lookup = $tax['lookup'] === null || $tax['method'] === 'progressive' ? $base : self::evaluate($tax['lookup'], $values);
        $taxed = $base - max(0, (int) $tax['allowance']);
        $out = [
            'key'         => $tax['key'],
            'name'        => $tax['name'],
            'base'        => $base,
            'lookup_base' => $lookup,
            'taxed_base'  => $taxed,
            'bracket'     => null,   // palier atteint [threshold, rate, fixed] (null : hors barème à 0 %)
            'outside'     => false,
            'rate'        => null,   // taux appliqué (un seul taux) ou taux moyen (par tranches)
            'slices'      => [],     // tranches : [lo, hi, rate, montant]
            'fixed'       => 0,
            'raw'         => 0.0,
            'amount'      => 0,
            'notes'       => [],
        ];
        $iv = self::intervals($tax);
        if ($iv === []) {
            $out['notes'][] = 'aucun palier : 0';
        }
        $k = $iv === [] ? null : self::intervalOf($iv, $tax['reading'], $tax['method'] === 'progressive' ? max(0, $taxed) : $lookup);
        if ($k !== null) {
            [$lo, $hi, $rate, $fixed, $idx] = $iv[$k];
            $out['outside'] = $idx === null || ($tax['reading'] === 'upto' ? $hi === null : $lo === null);
            if ($idx !== null) {
                $br = $tax['brackets'][$idx];
                $out['bracket'] = ['threshold' => $br['threshold'], 'rate' => (float) $rate, 'fixed' => (int) $fixed, 'index' => $idx];
            }
            $out['fixed'] = (int) $fixed;
        }

        if ($taxed <= 0) {
            $out['notes'][] = $base <= 0 ? 'base nulle ou négative : pas d\'impôt' : 'base entièrement couverte par l\'abattement';
            $out['fixed'] = 0;
            $out['rate'] = null;
        } elseif ($iv !== []) {
            if ($tax['method'] === 'progressive') {
                $raw = 0.0;
                foreach ($iv as [$lo, $hi, $rate]) {
                    $from = max(0, $lo ?? 0);
                    $to = $hi === null ? $taxed : min($taxed, $hi);
                    if ($to <= $from) {
                        continue;
                    }
                    $part = ($to - $from) * $rate / 100;
                    $out['slices'][] = [$from, $to, (float) $rate, (int) round($part)];
                    $raw += $part;
                }
                $out['raw'] = $raw + $out['fixed'];
                $out['rate'] = $taxed > 0 ? round($raw * 100 / $taxed, 3) : null;
            } else {
                $rate = $k !== null ? (float) $iv[$k][2] : 0.0;
                $out['raw'] = $taxed * $rate / 100 + $out['fixed'];
                $out['rate'] = $rate;
            }
        }

        $amount = self::roundAmount((float) $out['raw'], (string) $tax['rounding'], (int) $tax['round_to']);
        if ($tax['min'] !== null && ($taxed > 0 || $tax['min_always']) && $amount < $tax['min']) {
            $amount = (int) $tax['min'];
            $out['notes'][] = 'impôt minimum appliqué';
        }
        if ($tax['max'] !== null && $amount > $tax['max']) {
            $amount = (int) $tax['max'];
            $out['notes'][] = 'impôt maximum appliqué';
        }
        $out['amount'] = max(0, $amount);
        return $out;
    }

    /**
     * Calcule tous les impôts actifs, dans l'ordre. Chacun peut déduire ceux
     * calculés avant lui (composant taxes_before). Renvoie [total, détails].
     */
    public static function computeAll(array $config, array $values): array
    {
        $total = 0;
        $details = [];
        foreach ($config['taxes'] as $tax) {
            if (!$tax['enabled']) {
                continue;
            }
            $d = self::computeTax($tax, $values + ['taxes_before' => $total]);
            $total += $d['amount'];
            $details[] = $d;
        }
        return [$total, $details];
    }

    // =========================================================================
    // Plafond de salaire
    // =========================================================================

    /**
     * Palier de plafond lu sur $base selon les règles. $brackets :
     * [['threshold' => int, 'values' => [level => montant|null]], …].
     * Renvoie null (pas de plafond) ou le palier, avec 'outside' => bool.
     */
    public static function pickCap(array $rules, array $brackets, int $base, array $levelIds): ?array
    {
        if ($brackets === []) {
            return null;
        }
        usort($brackets, fn ($a, $b) => $a['threshold'] <=> $b['threshold']);
        $found = null;
        if (($rules['reading'] ?? 'from') === 'upto') {
            foreach ($brackets as $b) {
                if ($b['threshold'] >= $base) {
                    $found = $b;
                    break;
                }
            }
            $nearest = $brackets[count($brackets) - 1];
        } else {
            foreach ($brackets as $b) {
                if ($b['threshold'] <= $base) {
                    $found = $b;
                }
            }
            $nearest = $brackets[0];
        }
        if ($found !== null) {
            return $found + ['outside' => false];
        }
        return match ($rules['outside'] ?? 'nearest') {
            'none'  => null,
            'zero'  => ['threshold' => null, 'values' => array_fill_keys(array_map('strval', $levelIds), 0), 'outside' => true],
            default => $nearest + ['outside' => true],
        };
    }

    // =========================================================================
    // Textes
    // =========================================================================

    public static function fmtRate(?float $rate): string
    {
        if ($rate === null) {
            return '—';
        }
        return rtrim(rtrim(number_format($rate, 3, ',', ''), '0'), ',') . "\u{00A0}%";
    }

    private static function money(int $v): string
    {
        return function_exists('fmt_amount') ? fmt_amount($v) : number_format($v, 0, ',', ' ') . ' $';
    }

    /** Résumé lisible d'un impôt (page Compta, PDF, liste des règles). */
    public static function describeTax(array $tax): string
    {
        $parts = [];
        $parts[] = 'base : ' . self::describeBase($tax['base'], true);
        if ($tax['lookup'] !== null && $tax['method'] === 'single') {
            $parts[] = 'palier lu sur : ' . self::describeBase($tax['lookup'], true);
        }
        $parts[] = $tax['method'] === 'progressive' ? 'par tranches' : 'un seul taux sur toute la base';
        $parts[] = 'seuils « ' . ($tax['reading'] === 'upto' ? 'jusqu\'à' : 'à partir de') . ' »';
        $parts[] = ($tax['reading'] === 'upto' ? 'au-delà du dernier seuil' : 'sous le premier seuil') . ' : '
            . ($tax['outside'] === 'nearest' ? ($tax['reading'] === 'upto' ? 'taux du dernier palier' : 'taux du premier palier') : '0 %');
        if ($tax['allowance'] > 0) {
            $parts[] = 'abattement ' . self::money((int) $tax['allowance']);
        }
        if ($tax['min'] !== null) {
            $parts[] = 'minimum ' . self::money((int) $tax['min']) . ($tax['min_always'] ? ' (même sans bénéfice)' : '');
        }
        if ($tax['max'] !== null) {
            $parts[] = 'maximum ' . self::money((int) $tax['max']);
        }
        if ($tax['round_to'] > 1 || $tax['rounding'] !== 'nearest') {
            $parts[] = 'arrondi ' . self::ROUNDINGS[$tax['rounding']] . ($tax['round_to'] > 1 ? ' à ' . self::money((int) $tax['round_to']) . ' près' : '');
        }
        return implode(' · ', $parts);
    }

    /** Détail d'un impôt calculé, en une ligne. */
    public static function describeResult(array $d, array $tax): string
    {
        if ($d['taxed_base'] <= 0) {
            return implode(' · ', $d['notes']);
        }
        $txt = [];
        if ($tax['method'] === 'progressive') {
            $txt[] = count($d['slices']) . ' tranche(s), taux moyen ' . self::fmtRate($d['rate']);
        } else {
            $txt[] = 'taux ' . self::fmtRate($d['rate']);
            if ($d['bracket'] !== null) {
                $word = $tax['reading'] === 'upto' ? 'jusqu\'à ' : 'dès ';
                $txt[] = $d['outside']
                    ? ($tax['reading'] === 'upto' ? 'au-delà du dernier palier (' : 'sous le premier palier (') . $word . self::money((int) $d['bracket']['threshold']) . ')'
                    : 'palier ' . $word . self::money((int) $d['bracket']['threshold']);
            } elseif ($d['outside']) {
                $txt[] = 'hors barème';
            }
            if ($tax['lookup'] !== null) {
                $txt[] = 'lu sur ' . self::money($d['lookup_base']);
            }
        }
        if ($d['fixed'] > 0) {
            $txt[] = '+ forfait ' . self::money($d['fixed']);
        }
        if ($d['taxed_base'] !== $d['base']) {
            $txt[] = 'base après abattement ' . self::money($d['taxed_base']);
        }
        foreach ($d['notes'] as $n) {
            $txt[] = $n;
        }
        return implode(' · ', $txt);
    }

    // =========================================================================
    // Formulaire : configuration → champs (même forme que ce que le formulaire envoie)
    // =========================================================================

    private static function baseToForm(?array $base, string $use): array
    {
        $base ??= [];
        $preset = self::presetOf($base, $use);
        $comps = [];
        foreach (self::USES[$use] as $k) {
            $comps[$k] = (string) ($base[$k] ?? 0);
        }
        return [$preset ?? 'custom', $comps];
    }

    private static function amountToForm(?int $v): string
    {
        return $v === null ? '' : number_format($v, 0, ',', ' ');
    }

    public static function toForm(array $config): array
    {
        $form = ['taxes' => [], 'cap' => [], 'kpi' => []];
        foreach ($config['taxes'] as $t) {
            [$bp, $bc] = self::baseToForm($t['base'], 'tax');
            [$lp, $lc] = self::baseToForm($t['lookup'] ?? $t['base'], 'tax');
            $form['taxes'][] = [
                'key' => $t['key'], 'name' => $t['name'], 'enabled' => $t['enabled'] ? '1' : '',
                'base_preset' => $bp, 'base' => $bc,
                'lookup_mode' => $t['lookup'] === null ? 'same' : 'other', 'lookup_preset' => $lp, 'lookup' => $lc,
                'reading' => $t['reading'], 'method' => $t['method'], 'outside' => $t['outside'],
                'brackets' => array_map(fn ($b) => [
                    'threshold' => self::amountToForm($b['threshold']),
                    'rate'      => str_replace('.', ',', rtrim(rtrim(number_format($b['rate'], 3, '.', ''), '0'), '.')),
                    'fixed'     => $b['fixed'] === 0 ? '' : self::amountToForm($b['fixed']),
                ], $t['brackets']),
                'allowance' => $t['allowance'] === 0 ? '' : self::amountToForm($t['allowance']),
                'min' => self::amountToForm($t['min']), 'min_always' => $t['min_always'] ? '1' : '',
                'max' => self::amountToForm($t['max']),
                'rounding' => $t['rounding'], 'round_to' => (string) $t['round_to'],
            ];
        }
        [$cp, $cc] = self::baseToForm($config['cap']['base'], 'cap');
        $form['cap'] = ['base_preset' => $cp, 'base' => $cc, 'reading' => $config['cap']['reading'], 'outside' => $config['cap']['outside']];
        foreach ($config['kpi'] as $k) {
            [$kp, $kc] = self::baseToForm($k['base'], 'kpi');
            $form['kpi'][] = ['label' => $k['label'], 'hint' => $k['hint'], 'base_preset' => $kp, 'base' => $kc];
        }
        return $form;
    }

    // =========================================================================
    // Lecture du formulaire
    // =========================================================================

    /** Base saisie : préréglage, ou composants cochés (+1 / −1). */
    private static function baseFromPost(array $p, string $prefix, string $use): array
    {
        $preset = (string) ($p[$prefix . '_preset'] ?? '');
        if ($preset !== '' && $preset !== 'custom' && isset(self::presetsFor($use)[$preset])) {
            return self::PRESETS[$preset][1];
        }
        return self::cleanBase((array) ($p[$prefix] ?? []), $use);
    }

    private static function intOrNull(mixed $raw): array
    {
        $s = trim((string) $raw);
        if ($s === '') {
            return [true, null];
        }
        $v = parse_amount($s);
        return [$v !== null, $v];
    }

    /**
     * Construit la configuration depuis le formulaire. Lève FormError avec la
     * liste des problèmes (clés : « tax.N.champ », « cap.champ », « kpi.N.champ »).
     */
    public static function fromPost(array $post): array
    {
        $errors = [];
        $taxes = [];
        $names = [];
        $n = 0;
        foreach ((array) ($post['taxes'] ?? []) as $i => $p) {
            if (!is_array($p) || !empty($p['_removed'])) {
                continue;
            }
            $n++;
            $label = 'Impôt n° ' . $n;
            $t = self::blankTax($n);
            $t['key'] = preg_match('/^[a-z0-9_]{1,32}$/', (string) ($p['key'] ?? '')) ? (string) $p['key'] : 'impot' . $n . '_' . substr(bin2hex(random_bytes(3)), 0, 6);
            $t['name'] = trim((string) ($p['name'] ?? ''));
            if ($t['name'] === '') {
                $errors["tax.$i.name"] = "$label : donne-lui un nom (ex. « Impôt sur le bénéfice »).";
            } elseif (mb_strlen($t['name']) > 80) {
                $errors["tax.$i.name"] = "$label : nom trop long (80 caractères au plus).";
            } else {
                $label = '« ' . $t['name'] . ' »';
                if (isset($names[mb_strtolower($t['name'])])) {
                    $errors["tax.$i.name"] = "Deux impôts s'appellent $label : donne-leur des noms différents.";
                }
                $names[mb_strtolower($t['name'])] = true;
            }
            $t['enabled'] = !empty($p['enabled']);
            $t['base'] = self::baseFromPost($p, 'base', 'tax');
            if ($t['base'] === []) {
                $errors["tax.$i.base"] = "$label : choisis sur quelle somme porte l'impôt (au moins un montant).";
            }
            $t['lookup'] = null;
            if (($p['lookup_mode'] ?? 'same') === 'other') {
                $lk = self::baseFromPost($p, 'lookup', 'tax');
                if ($lk === []) {
                    $errors["tax.$i.lookup"] = "$label : choisis sur quelle somme on lit le palier, ou « la même que la base ».";
                }
                $t['lookup'] = $lk === $t['base'] ? null : $lk;
            }
            $t['reading'] = ($p['reading'] ?? '') === 'from' ? 'from' : 'upto';
            $t['method'] = ($p['method'] ?? '') === 'progressive' ? 'progressive' : 'single';
            if ($t['method'] === 'progressive') {
                $t['lookup'] = null; // par tranches : on découpe la base imposée elle-même
            }
            $t['outside'] = ($p['outside'] ?? '') === 'none' ? 'none' : 'nearest';

            $seen = [];
            foreach ((array) ($p['brackets'] ?? []) as $j => $b) {
                $th = trim((string) ($b['threshold'] ?? ''));
                $rt = trim((string) ($b['rate'] ?? ''));
                $fx = trim((string) ($b['fixed'] ?? ''));
                if ($th === '' && $rt === '' && $fx === '') {
                    continue; // ligne vide
                }
                $row = 'ligne ' . (count($t['brackets']) + 1);
                $threshold = parse_amount($th);
                if ($threshold === null) {
                    $errors["tax.$i.brackets.$j.threshold"] = "$label, $row : seuil invalide (un nombre entier, 0 pour « dès le premier dollar »).";
                }
                $rate = $rt === '' ? 0.0 : (class_exists('Compta') ? Compta::parseRate($rt) : (is_numeric(str_replace(',', '.', $rt)) ? (float) str_replace(',', '.', $rt) : null));
                if ($rate === null) {
                    $errors["tax.$i.brackets.$j.rate"] = "$label, $row : taux invalide (entre 0 et 100, ex. 10 ou 12,5).";
                }
                [$ok, $fixed] = self::intOrNull($fx);
                if (!$ok) {
                    $errors["tax.$i.brackets.$j.fixed"] = "$label, $row : montant fixe invalide (un nombre entier, ou vide).";
                }
                if ($threshold !== null && isset($seen[$threshold])) {
                    $errors["tax.$i.brackets.$j.threshold"] = "$label : deux paliers ont le seuil " . self::money($threshold) . '.';
                }
                if ($threshold !== null) {
                    $seen[$threshold] = true;
                }
                $t['brackets'][] = ['threshold' => (int) $threshold, 'rate' => (float) $rate, 'fixed' => (int) ($fixed ?? 0)];
            }
            usort($t['brackets'], fn ($a, $b) => $a['threshold'] <=> $b['threshold']);
            if ($t['brackets'] === []) {
                $errors["tax.$i.brackets"] = "$label : ajoute au moins un palier (pour un taux unique : seuil 0, et « au-delà : taux du dernier palier »).";
            }

            [$ok, $allow] = self::intOrNull($p['allowance'] ?? '');
            if (!$ok) {
                $errors["tax.$i.allowance"] = "$label : abattement invalide (un nombre entier, ou vide).";
            }
            $t['allowance'] = (int) ($allow ?? 0);
            [$ok, $t['min']] = self::intOrNull($p['min'] ?? '');
            if (!$ok) {
                $errors["tax.$i.min"] = "$label : impôt minimum invalide (un nombre entier, ou vide).";
            }
            [$ok, $t['max']] = self::intOrNull($p['max'] ?? '');
            if (!$ok) {
                $errors["tax.$i.max"] = "$label : impôt maximum invalide (un nombre entier, ou vide).";
            }
            if ($t['min'] !== null && $t['max'] !== null && $t['min'] > $t['max']) {
                $errors["tax.$i.max"] = "$label : le maximum est plus petit que le minimum.";
            }
            $t['min_always'] = !empty($p['min_always']) && $t['min'] !== null;
            $t['rounding'] = isset(self::ROUNDINGS[$p['rounding'] ?? '']) ? (string) $p['rounding'] : 'nearest';
            $t['round_to'] = in_array((int) ($p['round_to'] ?? 1), self::ROUND_TO, true) ? (int) ($p['round_to'] ?? 1) : 1;
            if (isset(array_flip(array_keys($t['base']))['taxes_before']) && $n === 1) {
                $errors["tax.$i.base"] = "$label : c'est le premier impôt, « Impôts calculés avant celui-ci » vaut toujours 0.";
            }
            $taxes[] = $t;
        }
        // Clés uniques.
        $keys = [];
        foreach ($taxes as &$t) {
            while (isset($keys[$t['key']])) {
                $t['key'] .= 'x';
            }
            $keys[$t['key']] = true;
        }
        unset($t);

        $c = (array) ($post['cap'] ?? []);
        $cap = [
            'base'    => self::baseFromPost($c, 'base', 'cap'),
            'reading' => ($c['reading'] ?? '') === 'upto' ? 'upto' : 'from',
            'outside' => isset(self::CAP_OUTSIDE[$c['outside'] ?? '']) ? (string) $c['outside'] : 'nearest',
        ];
        if ($cap['base'] === []) {
            $errors['cap.base'] = 'Plafond de salaire : choisis sur quelle somme on lit le palier.';
        }

        $kpi = [];
        foreach ((array) ($post['kpi'] ?? []) as $i => $k) {
            if (!is_array($k) || !empty($k['_removed'])) {
                continue;
            }
            $lbl = trim((string) ($k['label'] ?? ''));
            $base = self::baseFromPost($k, 'base', 'kpi');
            if ($lbl === '' && $base === []) {
                continue;
            }
            if ($lbl === '') {
                $errors["kpi.$i.label"] = 'Formulaire d\'impôts, champ n° ' . (count($kpi) + 1) . ' : donne-lui un libellé.';
            }
            if ($base === []) {
                $errors["kpi.$i.base"] = 'Formulaire d\'impôts, « ' . $lbl . ' » : choisis le montant à afficher.';
            }
            $kpi[] = ['label' => mb_substr($lbl, 0, 80), 'hint' => mb_substr(trim((string) ($k['hint'] ?? '')), 0, 120), 'base' => $base];
        }

        if ($errors !== []) {
            throw new FormError($errors);
        }
        return ['taxes' => $taxes, 'cap' => $cap, 'kpi' => $kpi];
    }

    // =========================================================================
    // Jeux de règles (base de données)
    // =========================================================================

    public static function canManage(): bool
    {
        return Permissions::can('compta.brackets_manage');
    }

    private static function assertManage(): void
    {
        if (!self::canManage()) {
            throw new DomainException('Ton grade ne te permet pas de configurer les impôts.');
        }
    }

    /** Tous les jeux de règles, du plus récent (date d'effet) au plus ancien. */
    public static function regimes(bool $deleted = false): array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM tax_regimes WHERE deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL') . ' ORDER BY effective_from DESC, id DESC'
        );
        foreach ($rows as &$r) {
            $r['config'] = self::hydrate(json_decode((string) $r['config'], true) ?: []);
        }
        unset($r);
        return $rows;
    }

    public static function regime(int $id, bool $withDeleted = false): ?array
    {
        $r = Database::fetch('SELECT * FROM tax_regimes WHERE id = ?' . ($withDeleted ? '' : ' AND deleted_at IS NULL'), [$id]);
        if ($r !== null) {
            $r['config'] = self::hydrate(json_decode((string) $r['config'], true) ?: []);
        }
        return $r;
    }

    /** Jeu de règles en vigueur à une date (le plus récent dont la date d'effet est passée). */
    public static function inForceAt(string $at): ?array
    {
        $id = Database::value(
            'SELECT id FROM tax_regimes WHERE deleted_at IS NULL AND effective_from <= ? ORDER BY effective_from DESC, id DESC LIMIT 1',
            [$at]
        );
        return $id === null ? null : self::regime((int) $id);
    }

    /**
     * Jeu de règles d'une semaine non clôturée : celui choisi pour elle, sinon
     * celui en vigueur à sa fin (coupure, ou maintenant). Renvoie [regime|null, source]
     * avec source : forced | auto | missing_forced | none.
     */
    public static function forWeek(array $week): array
    {
        if (!empty($week['tax_regime_id'])) {
            $r = self::regime((int) $week['tax_regime_id']);
            if ($r !== null) {
                return [$r, 'forced'];
            }
            $auto = self::inForceAt(Compta::endOf($week));
            return [$auto, 'missing_forced'];
        }
        $auto = self::inForceAt(Compta::endOf($week));
        return [$auto, $auto === null ? 'none' : 'auto'];
    }

    /** Jeu de règles qui entre en vigueur pendant la semaine (entre son début et sa fin), s'il y en a un. */
    public static function changedDuring(array $week): ?array
    {
        $id = Database::value(
            'SELECT id FROM tax_regimes WHERE deleted_at IS NULL AND effective_from > ? AND effective_from <= ? ORDER BY effective_from DESC LIMIT 1',
            [$week['starts_at'], Compta::endOf($week)]
        );
        return $id === null ? null : self::regime((int) $id);
    }

    /** Statut d'un jeu de règles : current | upcoming | past. */
    public static function status(array $regime): string
    {
        if ((string) $regime['effective_from'] > now()) {
            return 'upcoming';
        }
        $cur = self::inForceAt(now());
        return $cur !== null && (int) $cur['id'] === (int) $regime['id'] ? 'current' : 'past';
    }

    private static function parseEffective(string $raw, array &$errors): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            $errors['effective_from'] = 'Indique la date d\'entrée en vigueur.';
            return null;
        }
        $ts = strtotime(str_replace('T', ' ', $raw));
        if ($ts === false) {
            $errors['effective_from'] = 'Date d\'entrée en vigueur invalide.';
            return null;
        }
        return date('Y-m-d H:i:00', $ts);
    }

    /** Crée (id 0) ou modifie un jeu de règles. Renvoie [message, id]. */
    public static function save(array $actor, int $id, array $post): array
    {
        self::assertManage();
        $errors = [];
        $name = trim((string) ($post['name'] ?? ''));
        if ($name === '') {
            $errors['name'] = 'Donne un nom à ce jeu de règles (ex. « Réforme de décembre 2026 »).';
        } elseif (mb_strlen($name) > 100) {
            $errors['name'] = 'Nom trop long (100 caractères au plus).';
        }
        $effective = self::parseEffective((string) ($post['effective_from'] ?? ''), $errors);
        if ($effective !== null && Database::value(
            'SELECT COUNT(*) FROM tax_regimes WHERE deleted_at IS NULL AND effective_from = ? AND id <> ?',
            [$effective, $id]
        )) {
            $errors['effective_from'] = 'Un autre jeu de règles entre déjà en vigueur à cette date : choisis une autre heure, ou modifie l\'autre.';
        }
        $notes = mb_substr(trim((string) ($post['notes'] ?? '')), 0, 2000);
        try {
            $config = self::fromPost($post);
        } catch (FormError $e) {
            $errors += $e->errors;
            $config = null;
        }
        if ($errors !== []) {
            throw new FormError($errors);
        }
        $json = json_encode($config, JSON_UNESCAPED_UNICODE);
        $now = now();
        if ($id === 0) {
            Database::query(
                'INSERT INTO tax_regimes (name, effective_from, config, notes, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                [$name, $effective, $json, $notes === '' ? null : $notes, $now, (int) $actor['id']]
            );
            $id = Database::lastId();
            ActivityLog::record('compta.tax_regime_add', 'tax_regimes', $id, null,
                ['name' => $name, 'effective_from' => $effective],
                'Règles fiscales ajoutées : « ' . $name . ' », en vigueur à partir du ' . fmt_datetime($effective));
            Compta::forget();
            return ['Règles « ' . $name . ' » enregistrées. Elles s\'appliquent aux semaines qui se terminent après le ' . fmt_datetime($effective) . '.', $id];
        }
        $old = Database::fetch('SELECT * FROM tax_regimes WHERE id = ? AND deleted_at IS NULL', [$id]);
        if ($old === null) {
            throw new DomainException('Jeu de règles introuvable.');
        }
        Database::query(
            'UPDATE tax_regimes SET name = ?, effective_from = ?, config = ?, notes = ?, updated_at = ?, updated_by = ? WHERE id = ?',
            [$name, $effective, $json, $notes === '' ? null : $notes, $now, (int) $actor['id'], $id]
        );
        ActivityLog::record('compta.tax_regime_edit', 'tax_regimes', $id,
            ['name' => $old['name'], 'effective_from' => $old['effective_from'], 'config' => $old['config'], 'notes' => $old['notes']],
            ['name' => $name, 'effective_from' => $effective, 'config' => $json, 'notes' => $notes === '' ? null : $notes],
            'Règles fiscales modifiées : « ' . $name . ' »');
        Compta::forget();
        return ['Règles « ' . $name . ' » enregistrées. Les semaines déjà clôturées gardent leurs règles de l\'époque.', $id];
    }

    /** Copie un jeu de règles (point de départ d'une réforme). Renvoie [message, id]. */
    public static function duplicate(array $actor, int $id): array
    {
        self::assertManage();
        $r = self::regime($id) ?? throw new DomainException('Jeu de règles introuvable.');
        $name = mb_substr('Copie de ' . $r['name'], 0, 100);
        // Date d'effet : lundi prochain à minuit, décalée d'une minute si elle est prise.
        $ts = strtotime('next monday 00:00');
        while (Database::value('SELECT COUNT(*) FROM tax_regimes WHERE deleted_at IS NULL AND effective_from = ?', [date('Y-m-d H:i:00', $ts)])) {
            $ts += 60;
        }
        $effective = date('Y-m-d H:i:00', $ts);
        Database::query(
            'INSERT INTO tax_regimes (name, effective_from, config, notes, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$name, $effective, json_encode($r['config'], JSON_UNESCAPED_UNICODE), $r['notes'], now(), (int) $actor['id']]
        );
        $newId = Database::lastId();
        ActivityLog::record('compta.tax_regime_add', 'tax_regimes', $newId, null, ['name' => $name, 'effective_from' => $effective],
            'Règles fiscales copiées : « ' . $r['name'] . ' » → « ' . $name . ' »');
        Compta::forget();
        return ['Copie créée, en vigueur à partir du ' . fmt_datetime($effective) . ' : modifie-la puis enregistre.', $newId];
    }

    public static function delete(array $actor, int $id): string
    {
        self::assertManage();
        $r = Database::fetch('SELECT * FROM tax_regimes WHERE id = ? AND deleted_at IS NULL', [$id]) ?? throw new DomainException('Jeu de règles introuvable.');
        $now = now();
        Database::query('UPDATE tax_regimes SET deleted_at = ? WHERE id = ?', [$now, $id]);
        ActivityLog::record('compta.tax_regime_delete', 'tax_regimes', $id, ['deleted_at' => null], ['deleted_at' => $now],
            'Règles fiscales supprimées : « ' . $r['name'] . ' »');
        Compta::forget();
        return 'Règles « ' . $r['name'] . ' » mises à la corbeille. Les semaines ouvertes reprennent les règles en vigueur avant elles.';
    }

    public static function restore(array $actor, int $id): string
    {
        self::assertManage();
        $r = Database::fetch('SELECT * FROM tax_regimes WHERE id = ? AND deleted_at IS NOT NULL', [$id]) ?? throw new DomainException('Jeu de règles introuvable dans la corbeille.');
        if (Database::value('SELECT COUNT(*) FROM tax_regimes WHERE deleted_at IS NULL AND effective_from = ?', [$r['effective_from']])) {
            throw new DomainException('Un autre jeu de règles entre en vigueur à la même date (' . fmt_datetime($r['effective_from']) . ') : change sa date d\'abord.');
        }
        Database::query('UPDATE tax_regimes SET deleted_at = NULL, updated_at = ? WHERE id = ?', [now(), $id]);
        ActivityLog::record('compta.tax_regime_restore', 'tax_regimes', $id, ['deleted_at' => $r['deleted_at']], ['deleted_at' => null],
            'Règles fiscales restaurées : « ' . $r['name'] . ' »');
        Compta::forget();
        return 'Règles « ' . $r['name'] . ' » restaurées.';
    }

    /** Choisit les règles d'une semaine non clôturée (0 = automatique). */
    public static function setWeekRegime(array $actor, int $weekId, int $regimeId): string
    {
        self::assertManage();
        $week = Compta::week($weekId) ?? throw new DomainException('Semaine introuvable.');
        if (!Compta::isEditable($week)) {
            throw new DomainException('Cette semaine n\'est plus modifiable : ' . ($week['status'] === 'closed' ? 'rouvre-la d\'abord.' : 'reviens d\'abord à la saisie.'));
        }
        if (!empty($week['settings_snapshot'])) {
            throw new DomainException('Cette semaine rouverte garde les règles de l\'époque. Pour lui appliquer d\'autres règles, clôture-la puis rouvre-la en cochant « Reprendre les réglages actuels ».');
        }
        if ($regimeId !== 0 && self::regime($regimeId) === null) {
            throw new DomainException('Jeu de règles introuvable.');
        }
        $old = $week['tax_regime_id'] === null ? null : (int) $week['tax_regime_id'];
        $new = $regimeId === 0 ? null : $regimeId;
        if ($old === $new) {
            return 'Aucun changement.';
        }
        Database::query('UPDATE weeks SET tax_regime_id = ?, updated_at = ? WHERE id = ?', [$new, now(), $weekId]);
        Compta::forget();
        $label = $new === null ? 'automatique (en vigueur à la fin de la semaine)' : '« ' . self::regime($new)['name'] . ' »';
        ActivityLog::record('compta.week_regime', 'weeks', $weekId, ['tax_regime_id' => $old], ['tax_regime_id' => $new],
            'Règles fiscales de la semaine ' . Compta::shortLabel($week) . ' : ' . $label);
        return 'Règles fiscales de la semaine : ' . $label . '.';
    }
}
