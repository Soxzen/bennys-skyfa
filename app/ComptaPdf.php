<?php
/**
 * Export PDF d'une semaine clôturée : formulaire d'impôts, indicateurs A → F,
 * salaires, contrats et dépenses. Nom du fichier : Compta::pdfName().
 */

declare(strict_types=1);

final class ComptaPdf
{
    private const MARGIN = 40;
    private const BOTTOM = 790;
    // Charte du Benny's : noir, rouge, blanc.
    private const RED = '#d10500';
    private const BLACK = '#111113';
    private const INK = '#1b1b1e';
    private const MUTED = '#6b6b72';
    private const ZEBRA = '#f3f3f1';
    private const WHITE = '#ffffff';

    private Pdf $pdf;
    private float $y = 0;

    public static function build(array $r): string
    {
        return (new self())->render($r);
    }

    private static function amount(?int $v): string
    {
        return $v === null ? '—' : number_format($v, 0, ',', "\u{00A0}") . ' $';
    }

    private static function signed(int $v): string
    {
        return ($v < 0 ? '-' : '') . self::amount(abs($v));
    }

    private function render(array $r): string
    {
        $w = $r['week'];
        $this->pdf = new Pdf('Compta Benny\'s ' . Compta::label($w));
        $this->newPage();

        // --- En-tête : bandeau noir, filet rouge -------------------------------------
        $p = $this->pdf;
        $closedBy = $w['closed_by'] ? Database::fetch('SELECT discord_global_name, discord_username FROM accounts WHERE id = ?', [(int) $w['closed_by']]) : null;
        $p->rect(0, 0, Pdf::WIDTH, 104, self::BLACK);
        $p->rect(0, 104, Pdf::WIDTH, 5, self::RED);
        $p->rect(self::MARGIN, 30, 5, 42, self::RED);
        $p->text(self::MARGIN + 14, 52, 'BENNY\'S', 26, true, self::WHITE);
        $p->text(self::MARGIN + 14, 68, 'COMPTA DE LA SEMAINE', 9, true, self::RED);
        $p->text(self::MARGIN + 14, 86, 'Du ' . date('d/m/Y à H:i', strtotime((string) $w['starts_at'])) . ' au ' . date('d/m/Y à H:i', strtotime((string) $w['cut_at'])), 9.5, true, self::WHITE);
        // Solde final mis en avant à droite.
        $bx = Pdf::WIDTH - self::MARGIN - 170;
        $p->rect($bx, 28, 170, 52, self::RED);
        $p->text($bx + 12, 44, 'SOLDE FINAL', 7.5, true, self::WHITE);
        $p->text($bx + 12, 68, self::signed((int) $r['F']), 17, true, self::WHITE);
        $p->text($bx + 170, 94, 'Variation du compte : ' . self::signed((int) $r['kpi']['variation']), 7.5, false, '#d4d4d8', 'R');
        $this->y = 128;
        $p->text(self::MARGIN, $this->y, 'Clôturée le ' . fmt_datetime($w['closed_at']) . ($closedBy ? ' par ' . account_name($closedBy) : '') . ' · exporté le ' . fmt_datetime(now()), 8, false, self::MUTED);
        $this->y += 24;

        // --- Formulaire d'impôts -----------------------------------------------------
        $k = $r['kpi'];
        $this->heading('Formulaire d\'impôts');
        // Champs paramétrés dans les règles fiscales de la semaine.
        $fields = array_map(fn ($f) => [$f['label'], $f['value']], $r['kpi_fields']);
        $colW = (Pdf::WIDTH - 2 * self::MARGIN - 12) / 2;
        foreach ($fields as $i => [$label, $value]) {
            $col = $i % 2;
            $x = self::MARGIN + $col * ($colW + 12);
            if ($col === 0 && $i > 0) {
                $this->y += 34;
            }
            $p->rect($x, $this->y - 2, $colW, 30, self::ZEBRA);
            $p->rect($x, $this->y - 2, 3, 30, self::RED);
            $p->text($x + 11, $this->y + 9, mb_strtoupper($label), 6.5, true, self::MUTED);
            $p->text($x + 11, $this->y + 22, self::signed((int) $value), 12, true, self::INK);
        }
        $this->y += 44;
        $avg = $k['workers'] > 0 ? fmt_minutes($k['average']) : '—';
        $p->text(self::MARGIN, $this->y, 'Heures : ' . fmt_minutes($k['minutes']) . ' · ' . $k['workers'] . ' employé(s) ayant pointé · moyenne ' . $avg
            . ' · impôt ' . self::amount($k['tax']) . ' · variation du compte ' . self::signed($k['variation']), 8, false, self::MUTED);
        $this->y += 20;

        // --- Indicateurs ----------------------------------------------------------------
        $this->heading('Calcul de la semaine');
        $m = $r['money'];
        $fiscal = $r['params']['fiscal'];
        $capWord = ($fiscal['cap']['reading'] ?? 'from') === 'upto' ? 'jusqu\'à ' : 'dès ';
        $capTxt = TaxRules::describeBase($fiscal['cap']['base'], true) . ' ; '
            . ($r['cap_bracket'] === null ? 'aucun palier : pas de plafond'
                : ($r['cap_bracket']['threshold'] === null ? 'hors barème : plafond à 0' : 'palier ' . $capWord . self::amount((int) $r['cap_bracket']['threshold']) . (!empty($r['cap_bracket']['outside']) ? ' (hors barème : le plus proche)' : '')));
        $taxConf = [];
        foreach ($fiscal['taxes'] as $t) {
            $taxConf[$t['key']] = $t;
        }
        $taxLines = [];
        foreach ($r['taxes'] as $d) {
            $conf = $taxConf[$d['key']] ?? null;
            $taxLines[] = ['   ' . $d['name'], self::amount((int) $d['amount']),
                'base ' . self::signed((int) $d['base']) . ($conf !== null ? ' ; ' . TaxRules::describeResult($d, $conf) : '')];
        }
        $regimeTxt = 'règles fiscales : ' . (string) ($r['params']['regime']['name'] ?? '?');
        $lines = [
            ['A. Compte début de semaine', self::signed($r['A']), $r['a_source'] === 'manual' ? 'saisi à la main : ' . (string) ($r['week']['opening_balance_reason'] ?? '') : ''],
            ['Recettes', self::amount($m['revenue']), 'CA ' . self::amount($m['invoices']) . ' + contrats reçus ' . self::amount($m['contracts_in'])],
            ['Dépenses', self::amount($m['expenses']), 'contrats ' . self::amount($m['contracts_out']) . ' + fixes ' . self::amount($m['fixed']) . ' + exceptionnelles ' . self::amount($m['exceptional']) . ' + dons ' . self::amount($m['donations'])],
        ];
        if ($r['real_applied']) {
            $lines[] = ['Erreur de caisse', self::signed((int) $r['cash_error']), 'solde réel en jeu - solde calculé ' . self::signed((int) $r['B_calc']) . ' ; ' . (string) $w['real_balance_reason']];
        }
        $lines = array_merge($lines, [
            ['B. Solde théorique', self::signed($r['B']), ($r['real_applied'] ? 'solde réel en jeu appliqué (calculé ' . self::signed((int) $r['B_calc']) . ')' : 'A + recettes - dépenses') . ($w['real_balance'] !== null ? ' ; solde réel en jeu ' . self::signed((int) $w['real_balance']) . ', écart ' . self::signed((int) $r['gap']) : '')],
            ['C. Base du plafond', self::signed($r['C']), $capTxt],
            ['Salaires versés', self::amount($r['salaries_paid']), 'surplus resté dans le compte : ' . self::amount($r['surplus'])],
            ['D. Solde après frais et salaires', self::signed($r['D']), ''],
            ['E. Impôts', self::amount($r['E']), $regimeTxt],
        ], count($taxLines) > 1 || ($taxLines !== [] && $r['E'] > 0) ? $taxLines : [], [
            ['F. Solde final', self::signed($r['F']), 'D - impôts'],
        ]);
        $fullW = Pdf::WIDTH - 2 * self::MARGIN;
        foreach ($lines as $i => [$label, $value, $note]) {
            $this->ensure(18);
            $final = str_starts_with($label, 'F.');
            $key = in_array($label[0], ['B', 'C', 'D'], true) && $label[1] === '.';
            $cash = $label === 'Erreur de caisse';
            if ($final) {
                $this->y += 3;
                $p->rect(self::MARGIN, $this->y - 12, $fullW, 20, self::BLACK);
                $p->rect(self::MARGIN, $this->y - 12, 4, 20, self::RED);
                $p->text(self::MARGIN + 12, $this->y + 1.5, mb_strtoupper($label), 9.5, true, self::WHITE);
                $p->text(self::MARGIN + 300, $this->y + 1.5, $value, 10.5, true, self::WHITE, 'R');
                $this->y += 18;
                continue;
            }
            if ($i % 2 === 0) {
                $p->rect(self::MARGIN, $this->y - 10, $fullW, 15, self::ZEBRA);
            }
            if ($key) {
                $p->rect(self::MARGIN, $this->y - 10, 3, 15, self::RED);
            }
            $p->text(self::MARGIN + 8, $this->y, $label, 9, $key || $cash, $cash ? self::RED : self::INK);
            $p->text(self::MARGIN + 300, $this->y, $value, 9, true, $cash ? self::RED : self::INK, 'R');
            $p->text(self::MARGIN + 312, $this->y, $p->fit($note, $fullW - 318, 7.5), 7.5, false, self::MUTED);
            $this->y += 15;
        }
        $this->y += 14;

        // --- Salaires ----------------------------------------------------------------------
        $this->heading('Salaires');
        $cols = [
            ['Employé', 104, 'L'], ['Statut', 40, 'L'], ['Heures', 42, 'R'], ['Prime', 50, 'R'], ['Bonus', 42, 'R'],
            ['Félic.', 42, 'R'], ['Malus', 46, 'R'], ['Calculé', 50, 'R'], ['Plafond', 50, 'R'], ['Versé', 49, 'R'],
        ];
        $this->tableHead($cols);
        $i = 0;
        foreach ($r['rows'] as $row) {
            $this->ensure(22, fn () => $this->tableHead($cols));
            if ($i++ % 2 === 0) {
                $p->rect(self::MARGIN, $this->y - 10, Pdf::WIDTH - 2 * self::MARGIN, 21, self::ZEBRA);
            }
            $status = Compta::STAFF_STATUS[$row['staff_status']] ?? $row['staff_status'];
            if ($row['cancelled']) {
                $status .= ' (annulé)';
            }
            $calc = self::amount($row['gross']) . ($row['forced'] !== null ? '*' : '');
            $cells = [
                $row['name'], $status, fmt_minutes($row['minutes']), self::amount($row['prime']), self::amount($row['bonus']),
                self::amount($row['commendation']), $row['malus_warnings'] + $row['malus_quota'] > 0 ? '-' . self::amount($row['malus_warnings'] + $row['malus_quota']) : '—',
                $calc, $row['cap'] === null ? '—' : self::amount($row['cap']), self::amount($row['paid']),
            ];
            $this->tableRow($cols, $cells, [9 => true], [6 => $row['malus_warnings'] + $row['malus_quota'] > 0 ? self::RED : null]);
            $p->text(self::MARGIN + 4, $this->y + 9, $p->fit($row['grade_name'] . ($row['pay_mode'] === 'fixed' ? ' · prime fixe' : ''), 96, 6.5), 6.5, false, self::MUTED);
            $this->y += 21;
        }
        $this->ensure(18);
        $p->rect(self::MARGIN, $this->y - 9, Pdf::WIDTH - 2 * self::MARGIN, 17, self::BLACK);
        $p->text(self::MARGIN + 8, $this->y + 2, 'TOTAL VERSÉ', 8.5, true, self::WHITE);
        $p->text(Pdf::WIDTH - self::MARGIN - 6, $this->y + 2, self::amount($r['salaries_paid']), 9.5, true, self::WHITE, 'R');
        $this->y += 22;
        $nForced = count(array_filter($r['rows'], fn ($row) => $row['forced'] !== null));
        if ($nForced > 0) {
            $this->ensure(10 + min($nForced, 6) * 10);
            $p->text(self::MARGIN, $this->y, '* montant forcé à la main :', 7.5, true, self::MUTED);
            $this->y += 10;
            foreach ($r['rows'] as $row) {
                if ($row['forced'] !== null) {
                    $this->ensure(10);
                    $p->text(self::MARGIN + 8, $this->y, $p->fit($row['name'] . ' — calculé ' . self::amount($row['calculated']) . ' — ' . $row['forced_reason'], 500, 7.5), 7.5, false, self::MUTED);
                    $this->y += 10;
                }
            }
        }
        $this->y += 14;

        // --- Contrats -----------------------------------------------------------------------
        $contracts = Compta::weekContracts($w);
        $arrears = Compta::arrearsPaidIn($w);
        $this->heading('Contrats');
        if ($contracts === [] && $arrears === []) {
            $p->text(self::MARGIN, $this->y, 'Aucun contrat cette semaine.', 9, false, self::MUTED);
            $this->y += 16;
        } else {
            $cols = [['Contrat', 200, 'L'], ['Sens', 90, 'L'], ['Montant', 80, 'R'], ['Paiement', 145, 'L']];
            $this->tableHead($cols);
            $i = 0;
            foreach ($contracts as $c) {
                $this->ensure(15, fn () => $this->tableHead($cols));
                if ($i++ % 2 === 0) {
                    $p->rect(self::MARGIN, $this->y - 10, Pdf::WIDTH - 2 * self::MARGIN, 15, self::ZEBRA);
                }
                $pay = $c['payment'];
                $paid = $pay !== null && (int) $pay['is_paid'] === 1;
                $state = $paid
                    ? 'payé le ' . date('d/m', strtotime((string) $pay['paid_at'])) . ((int) $pay['counted_week_id'] !== (int) $w['id'] ? ' (compté sem. suiv.)' : '')
                    : 'non payé';
                $this->tableRow($cols, [
                    $c['contract']['party_name'],
                    Compta::CONTRACT_DIRECTIONS[$c['contract']['direction']],
                    self::amount($paid ? (int) $pay['amount'] : (int) $c['contract']['amount_per_week']),
                    $state,
                ], [], [3 => $paid ? null : self::RED]);
                $this->y += 15;
            }
            foreach ($arrears as $a) {
                $this->ensure(15, fn () => $this->tableHead($cols));
                $this->tableRow($cols, [
                    $a['party_name'] . ' (arriéré)',
                    Compta::CONTRACT_DIRECTIONS[$a['direction']],
                    self::amount((int) $a['amount']),
                    'dû semaine du ' . date('d/m', strtotime((string) $a['due_starts_at'])) . ', payé ici',
                ]);
                $this->y += 15;
            }
            $this->y += 10;
        }

        // --- Dépenses -------------------------------------------------------------------------
        $exp = Compta::weekExpenses($w);
        $this->heading('Dépenses et dons');
        $all = array_merge($exp['fixed'], $exp['exceptional'], $exp['donation']);
        if ($all === []) {
            $p->text(self::MARGIN, $this->y, 'Aucune dépense cette semaine.', 9, false, self::MUTED);
            $this->y += 16;
        } else {
            $cols = [['Libellé', 230, 'L'], ['Type', 120, 'L'], ['Montant', 80, 'R'], ['Payé', 85, 'L']];
            $this->tableHead($cols);
            $i = 0;
            foreach ($all as $e) {
                $this->ensure(15, fn () => $this->tableHead($cols));
                if ($i++ % 2 === 0) {
                    $p->rect(self::MARGIN, $this->y - 10, Pdf::WIDTH - 2 * self::MARGIN, 15, self::ZEBRA);
                }
                $this->tableRow($cols, [
                    $e['label'],
                    Compta::EXPENSE_TYPES[$e['expense_type']],
                    self::amount((int) $e['amount']),
                    (int) $e['is_paid'] === 1 ? 'oui' : 'non (non compté)',
                ], [], [3 => (int) $e['is_paid'] === 1 ? null : self::RED]);
                $this->y += 15;
            }
        }

        // --- Numéros de page ---------------------------------------------------------------------
        $n = $p->pageCount();
        for ($i = 0; $i < $n; $i++) {
            $p->setPage($i);
            if ($i > 0) {
                // Rappel de la charte en haut des pages suivantes.
                $p->rect(0, 0, Pdf::WIDTH, 26, self::BLACK);
                $p->rect(0, 26, Pdf::WIDTH, 3, self::RED);
                $p->text(self::MARGIN, 17, 'BENNY\'S', 10, true, self::WHITE);
                $p->text(self::MARGIN + 52, 17, 'Compta ' . Compta::label($w), 8, false, '#d4d4d8');
            }
            $p->rect(self::MARGIN, 808, Pdf::WIDTH - 2 * self::MARGIN, 1.2, self::RED);
            $p->text(self::MARGIN, 822, 'BENNY\'S', 7.5, true, self::BLACK);
            $p->text(self::MARGIN + 38, 822, Compta::pdfName($w), 7.5, false, self::MUTED);
            $p->text(Pdf::WIDTH - self::MARGIN, 822, 'Page ' . ($i + 1) . ' / ' . $n, 7.5, true, self::BLACK, 'R');
        }
        return $p->output();
    }

    private function newPage(): void
    {
        $this->pdf->addPage();
        $this->y = $this->pdf->pageCount() > 1 ? 56 : 52;
    }

    /** Nouvelle page si la place manque ; $onNew redessine l'en-tête d'un tableau. */
    private function ensure(float $height, ?callable $onNew = null): void
    {
        if ($this->y + $height > self::BOTTOM) {
            $this->newPage();
            if ($onNew !== null) {
                $onNew();
            }
        }
    }

    private function heading(string $title): void
    {
        $this->ensure(44);
        $this->pdf->rect(self::MARGIN, $this->y - 9, 8, 11, self::RED);
        $this->pdf->text(self::MARGIN + 14, $this->y, mb_strtoupper($title), 11, true, self::BLACK);
        $this->pdf->line(self::MARGIN, $this->y + 6, Pdf::WIDTH - self::MARGIN, $this->y + 6, self::BLACK, 1);
        $this->y += 22;
    }

    private function tableHead(array $cols): void
    {
        $x = self::MARGIN;
        $this->pdf->rect(self::MARGIN, $this->y - 10, Pdf::WIDTH - 2 * self::MARGIN, 15, self::BLACK);
        foreach ($cols as [$label, $width, $align]) {
            $this->pdf->text($align === 'R' ? $x + $width - 4 : $x + 4, $this->y, mb_strtoupper($label), 6.8, true, self::WHITE, $align);
            $x += $width;
        }
        $this->y += 17;
    }

    private function tableRow(array $cols, array $cells, array $bold = [], array $colors = []): void
    {
        $x = self::MARGIN;
        foreach ($cols as $i => [, $width, $align]) {
            $isBold = !empty($bold[$i]);
            $txt = $this->pdf->fit((string) ($cells[$i] ?? ''), $width - 8, 8.5, $isBold);
            $this->pdf->text($align === 'R' ? $x + $width - 4 : $x + 4, $this->y, $txt, 8.5, $isBold, $colors[$i] ?? self::INK, $align);
            $x += $width;
        }
    }
}
