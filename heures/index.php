<?php
/**
 * Tableau des heures de la semaine (hours.view, avec portée).
 *
 *   - Grille employés × jours + total, groupée par créneau, avec une section
 *     pour les grades non soumis au créneau. Les jours sont ceux d'une semaine
 *     de la Compta (de son début à sa coupure) ; avant la Compta, lundi → dimanche.
 *     Une semaine clôturée s'affiche figée, avec le quota de l'époque.
 *   - Couleurs : vert = quota atteint, rouge = raté, jaune = absence justifiée,
 *     violet = parti. Le service en cours est visible en direct.
 *   - Un clic sur une case ouvre le panneau des pointages du jour : corrections
 *     (hours.correct) et absence justifiée (team.justify_absence).
 *
 * Paramètres : ?semaine=AAAA-MM-JJ (n'importe quel jour de la semaine de compta),
 *              ?case=ID&jour=AAAA-MM-JJ (panneau), ?partial=1 (grille seule, pour le direct).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('hours.view');

$period   = Hours::period(isset($_GET['semaine']) ? (string) $_GET['semaine'] : null);
$isLive   = $period['live'];
$self     = url('heures/');
$weekUrl  = fn (string $d) => $self . '?semaine=' . $d;
$cellUrl  = fn (int $cid, string $day) => $self . '?semaine=' . $day . '&case=' . $cid . '&jour=' . $day;
$canMoney = Permissions::can('compta.view');

$grid = Hours::grid($period);

/** Contenu d'une case. */
function hours_cell(array $c, array $slots, string $href): string
{
    $status = $c['status'];
    $label = Hours::STATUS_LABELS[$status] ?? '';
    $cls = 'hc hc-' . $status . ($c['live'] ? ' is-live' : '') . ($c['today'] ? ' is-today' : '');
    $title = $label;
    $inner = '';

    if ($status === 'none') {
        $inner = '<span class="hc-empty">·</span>';
    } elseif ($status === 'departed') {
        $dep = Hours::DEPARTURE_LABELS[$c['departure'] ?? ''] ?? 'Parti';
        $title = $dep;
        $inner = '<span class="hc-main">' . e($dep) . '</span>';
        if ($c['total'] > 0) {
            $inner .= '<span class="hc-sub">' . e(fmt_minutes($c['total'])) . '</span>';
        }
    } elseif ($status === 'not_subject') {
        $inner = '<span class="hc-main">' . ($c['total'] > 0 ? e(fmt_minutes($c['total'])) : '—') . '</span>';
    } else {
        $sym = ['met' => '✓', 'missed' => '✗', 'justified' => 'J'][$status] ?? '';
        $main = $status === 'justified' && $c['inSlot'] === 0 ? 'Absence' : ($c['inSlot'] > 0 ? fmt_minutes($c['inSlot']) : ($status === 'future' ? '' : '0'));
        $inner = '<span class="hc-main">' . e($main) . '</span>';
        if ($c['total'] > $c['inSlot']) {
            $inner .= '<span class="hc-sub">' . e(fmt_minutes($c['total'])) . ' au total</span>';
        }
        if ($sym !== '') {
            $inner .= '<span class="hc-sym" aria-hidden="true">' . $sym . '</span>';
        }
        if ($status === 'justified' && $c['justified'] !== null) {
            $title .= ' : ' . $c['justified'];
        }
    }
    if ($c['otherSlot'] && $c['slot'] !== null) {
        $inner .= '<span class="hc-slot">' . e($slots[$c['slot']]['label'] ?? '') . '</span>';
        $title .= ' · créneau ' . ($slots[$c['slot']]['label'] ?? '');
    }
    if ($c['live']) {
        $inner .= '<span class="hc-live" aria-hidden="true"></span>';
        $title .= ' · en service';
    }
    return '<td class="' . e($cls) . '"><a href="' . e($href) . '" title="' . e($title) . '">'
        . $inner . '<span class="sr-only">' . e($title) . '</span></a></td>';
}

/** La grille (aussi renvoyée seule pour la mise à jour en direct). */
function render_hours_grid(array $grid, callable $cellUrl, bool $canMoney): void
{
    $slots = $grid['slots'];
    $todayStr = date('Y-m-d');
    if ($grid['sections'] === []) {
        echo '<div class="card"><p class="hint">Personne à afficher pour cette semaine.</p></div>';
        return;
    }
    $malus = Hours::malusEnabled() && empty($grid['period']['frozen']) ? Hours::malusAmount() : 0;
    $cols = count($grid['days']) + 2;
    ?>
    <div class="card card-flush">
        <div class="table-wrap hours-wrap">
            <table class="hours-table">
                <thead>
                    <tr>
                        <th class="hours-name" scope="col">Employé</th>
                        <?php foreach ($grid['days'] as $day): ?>
                            <th scope="col" class="<?= $day === $todayStr ? 'is-today' : '' ?>">
                                <span class="hd-day"><?= e(Hours::DAYS_SHORT[(int) date('N', strtotime($day . ' 12:00:00'))]) ?></span>
                                <span class="hd-date"><?= e(date('d/m', strtotime($day))) ?></span>
                            </th>
                        <?php endforeach; ?>
                        <th scope="col" class="hours-total">Total</th>
                    </tr>
                </thead>
                <?php foreach ($grid['sections'] as $section): ?>
                    <tbody class="hours-section" data-section="<?= e($section['key']) ?>">
                        <tr class="hours-section-head">
                            <th colspan="<?= $cols ?>" scope="rowgroup">
                                <?= e($section['title']) ?>
                                <span class="hint-inline"><?= e($section['hint']) ?> · <?= count($section['rows']) ?></span>
                            </th>
                        </tr>
                        <?php foreach ($section['rows'] as $row): ?>
                            <?php
                            $p = $row['person'];
                            $cid = (int) $p['id'];
                            $name = trim($p['first_name'] . ' ' . $p['last_name']);
                            $gone = in_array($p['status'], ['departed', 'dead'], true);
                            ?>
                            <tr class="<?= $gone ? 'is-departed' : '' ?>">
                                <th scope="row" class="hours-name">
                                    <span class="hours-person">
                                        <?= avatar_img($p['avatar_url'], 28) ?>
                                        <span>
                                            <strong><?= e($name) ?></strong>
                                            <span class="hours-grade"><?= color_dot($p['grade_color']) ?><?= e($p['grade_name']) ?><?php if ($gone): ?> · <?= e(Hours::DEPARTURE_LABELS[$row['departure'] ?? ''] ?? 'parti') ?><?php endif; ?></span>
                                        </span>
                                        <?php if ($row['live']): ?><span class="hours-live-tag">en service</span><?php endif; ?>
                                    </span>
                                </th>
                                <?php foreach ($row['cells'] as $c): ?>
                                    <?= hours_cell($c, $slots, $cellUrl($cid, $c['day'])) ?>
                                <?php endforeach; ?>
                                <td class="hours-total">
                                    <strong><?= e(fmt_minutes($row['total'])) ?></strong>
                                    <?php if ((int) $p['subject_to_slot'] === 1): ?>
                                        <span class="hc-sub"><?= $row['met'] ?> ✓<?= $row['missed'] > 0 ? ' · ' . $row['missed'] . ' ✗' : '' ?><?= $row['justified'] > 0 ? ' · ' . $row['justified'] . ' J' : '' ?></span>
                                        <?php if ($canMoney && $malus > 0 && $row['missed'] > 0): ?>
                                            <span class="hc-sub hc-malus">malus −<?= e(fmt_amount($malus * $row['missed'])) ?></span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
                <tfoot>
                    <tr>
                        <th scope="row" class="hours-name">Quotas atteints</th>
                        <?php foreach ($grid['dayStats'] as $st): ?>
                            <td><?= $st['expected'] > 0 ? $st['met'] . ' / ' . $st['expected'] : '—' ?></td>
                        <?php endforeach; ?>
                        <td class="hours-total"><strong><?= e(fmt_minutes($grid['total'])) ?></strong></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
    <?php
}

// --- Mise à jour en direct : la grille seule --------------------------------------
if (isset($_GET['partial'])) {
    header('Cache-Control: no-store');
    render_hours_grid($grid, $cellUrl, $canMoney);
    exit;
}

// --- Panneau d'une case -------------------------------------------------------------
$detail = null;
if (isset($_GET['case'], $_GET['jour'])) {
    try {
        $detail = Hours::dayDetail((int) $_GET['case'], (string) $_GET['jour']);
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
    }
}
$drawerFlashes = $detail !== null ? take_flashes() : [];

$week = $period['week'];
$periodLabel = 'Du ' . fmt_date($period['first']) . ' au ' . fmt_date($period['last']);
render_header('Heures', ['theme' => $account['theme']]);
render_topbar($account, 'hours');
?>
<main class="page page-wide hours-page"<?= $isLive ? ' data-hours-live="' . e($self . '?semaine=' . $period['key'] . '&partial=1') . '" data-refresh="' . Hours::REFRESH_SECONDS . '"' : '' ?>>
    <div class="section-head">
        <div>
            <h1>Tableau des heures</h1>
            <p class="hint">Quota : <strong><?= e(fmt_minutes((int) $period['quota'])) ?> par jour dans son créneau</strong>, pauses non comptées. Les heures hors créneau comptent pour la prime, pas pour le quota. Clique sur une case pour voir les pointages du jour.</p>
        </div>
        <?php if (Permissions::can('team.validate_slot_change') || Signup::state($account) === Signup::STATE_ACTIVE): ?>
            <a class="btn" href="<?= e(url('equipe/creneaux.php')) ?>">Créneaux</a>
        <?php endif; ?>
    </div>

    <nav class="hours-nav" aria-label="Semaine">
        <a class="btn btn-small" href="<?= e($weekUrl($period['prev'])) ?>" aria-label="Semaine précédente">‹</a>
        <strong class="hours-week"><?= e($periodLabel) ?></strong>
        <?php if ($week !== null): ?>
            <span class="tag"><?= e(Compta::STATUS_LABELS[$week['status']] ?? '') ?></span>
        <?php elseif (!empty($period['provisional'])): ?>
            <span class="tag">après la coupure · semaine suivante</span>
        <?php else: ?>
            <span class="tag">avant la compta</span>
        <?php endif; ?>
        <?php if ($period['next'] !== null): ?>
            <a class="btn btn-small" href="<?= e($weekUrl($period['next'])) ?>" aria-label="Semaine suivante">›</a>
            <a class="btn btn-small" href="<?= e($self) ?>">Cette semaine</a>
        <?php endif; ?>
        <form class="hours-jump" method="get" action="<?= e($self) ?>">
            <label class="sr-only" for="hours-date">Aller à la semaine du</label>
            <input id="hours-date" type="date" name="semaine" value="<?= e($period['key']) ?>" max="<?= e(date('Y-m-d')) ?>" data-autosubmit-date>
            <noscript><button class="btn btn-small" type="submit">Voir</button></noscript>
        </form>
        <span class="hint-inline hours-updated"<?= $isLive ? ' data-hours-updated' : '' ?>><?= $grid['count'] ?> employé<?= $grid['count'] > 1 ? 's' : '' ?><?= $isLive ? ' · en direct' : '' ?></span>
    </nav>

    <ul class="hours-legend" aria-label="Légende">
        <li><span class="hl hl-met"></span>Quota atteint</li>
        <li><span class="hl hl-missed"></span>Raté</li>
        <li><span class="hl hl-justified"></span>Absence justifiée</li>
        <li><span class="hl hl-departed"></span>Parti</li>
        <li><span class="hl hl-pending"></span>En cours / à venir</li>
        <li><span class="hc-live hc-live-legend"></span>En service</li>
    </ul>

    <div data-hours-grid>
        <?php render_hours_grid($grid, $cellUrl, $canMoney); ?>
    </div>

    <p class="hint">Les jours affichés sont ceux de la semaine de compta (de son début à sa coupure « Arrêt du pointage ») ; un jour appartient à la semaine qui contient son midi.<?= !empty($period['frozen']) ? ' Semaine clôturée : cases figées à la clôture, avec le quota de l\'époque.' : '' ?> Une case affichant un autre créneau signale un jour où l'employé n'a pas son créneau habituel.</p>
</main>
<script src="<?= e(asset_url('assets/js/heures.js')) ?>" defer></script>
<?php

// =============================================================================
// Panneau : pointages du jour d'un employé
// =============================================================================
if ($detail !== null) {
    $p        = $detail['person'];
    $cid      = (int) $p['id'];
    $day      = $detail['day'];
    $cell     = $detail['cell'];
    $slot     = $detail['slot'];
    $name     = trim($p['first_name'] . ' ' . $p['last_name']);
    $close    = $weekUrl($day);
    $action   = url('heures/actions.php');
    $canFix   = Hours::canCorrect($p) && !$detail['locked'];
    $canAbs   = Hours::canJustify($p) && !$detail['locked'];
    $old      = take_old();
    $oldIn    = $old['input'];
    $nowLocal = date('Y-m-d\TH:i');
    $local    = fn (?string $dt) => $dt ? date('Y-m-d\TH:i', strtotime($dt)) : '';
    $reasonOf = fn (string $act, int $sid = 0) => ($oldIn['action'] ?? '') === $act && (int) ($oldIn['shift_id'] ?? 0) === $sid ? (string) ($oldIn['reason'] ?? '') : '';
    $endLabels = ['manual' => '', 'pause_timeout' => 'fin auto (pause)', 'forced' => 'terminé par un gradé', 'correction' => 'ajouté à la main'];
    $dayLabel = Hours::DAYS[(int) date('N', strtotime($day . ' 12:00'))] . ' ' . fmt_date($day);
    $prevDay  = date('Y-m-d', strtotime($day . ' 12:00 -1 day'));
    $nextDay  = date('Y-m-d', strtotime($day . ' 12:00 +1 day'));
    $hidden   = '<input type="hidden" name="character_id" value="' . $cid . '"><input type="hidden" name="day" value="' . e($day) . '">';
    $status   = $cell['status'];
    $statusLabel = $status === 'departed' ? (Hours::DEPARTURE_LABELS[$cell['departure'] ?? ''] ?? 'Parti') : (Hours::STATUS_LABELS[$status] ?? '');

    $subtitle = grade_chip($p['grade_name'], $p['grade_color']) . ' · ' . e($dayLabel)
        . ' · créneau : <strong>' . e($slot ? $slot['label'] : ((int) $p['subject_to_slot'] === 1 ? 'aucun' : 'non soumis')) . '</strong>';

    drawer_start($name, $close, $subtitle);
    foreach ($drawerFlashes as $f) {
        echo render_flash($f);
    }
    ?>
    <nav class="hours-daynav">
        <a class="btn btn-small" href="<?= e($cellUrl($cid, $prevDay)) ?>">‹ <?= e(Hours::DAYS_SHORT[(int) date('N', strtotime($prevDay . ' 12:00'))]) ?></a>
        <span class="tag hd-status hd-<?= e($status) ?>"><?= e($statusLabel) ?></span>
        <?php if ($nextDay <= date('Y-m-d')): ?>
            <a class="btn btn-small" href="<?= e($cellUrl($cid, $nextDay)) ?>"><?= e(Hours::DAYS_SHORT[(int) date('N', strtotime($nextDay . ' 12:00'))]) ?> ›</a>
        <?php endif; ?>
    </nav>

    <div class="hours-kpis">
        <div><span>Dans le créneau</span><strong><?= e(fmt_minutes($cell['inSlot'])) ?></strong><?php if ((int) $p['subject_to_slot'] === 1): ?><small>sur <?= e(fmt_minutes($detail['quota'])) ?></small><?php endif; ?></div>
        <div><span>Total du jour</span><strong><?= e(fmt_minutes($cell['total'])) ?></strong><small>compte pour la prime</small></div>
        <div><span>Semaine</span><strong><?= e(fmt_minutes($detail['week'])) ?></strong><small>du <?= e(date('d/m', strtotime($detail['period']['first']))) ?> au <?= e(date('d/m', strtotime($detail['period']['last']))) ?></small></div>
    </div>

    <?php if ($detail['locked']): ?>
        <p class="flash flash-error">Ce jour est dans une semaine clôturée : tout est figé. Rouvre la semaine dans la Compta pour corriger.</p>
    <?php endif; ?>

    <?php // --- Absence justifiée / demandes d'absence --- ?>
    <?php
    $mineHere = $p['account_id'] !== null && (int) $p['account_id'] === (int) $account['id'];
    $live = array_values(array_filter($detail['absences'], fn ($a) => in_array($a['status'], ['pending', 'approved'], true)));
    $rejected = array_values(array_filter($detail['absences'], fn ($a) => $a['status'] === 'rejected'));
    ?>
    <?php foreach ($live as $a): ?>
        <div class="g-form hours-absence<?= $a['status'] === 'pending' ? ' is-pending' : '' ?>">
            <h3><?= $a['status'] === 'pending' ? 'Demande d\'absence en attente' : 'Absence justifiée' ?></h3>
            <?php $groupLabel = Hours::absenceGroupLabel($a); ?>
            <?php if ($groupLabel !== null): ?><p class="hint">Fait partie d'une absence <?= e($groupLabel) ?><?= $a['status'] === 'pending' ? ' : valider ou refuser traite tous ces jours.' : '.' ?></p><?php endif; ?>
            <p><?= e($a['reason']) ?></p>
            <p class="hint"><?= $a['status'] === 'pending' ? 'Demandée' : 'Posée' ?> le <?= e(fmt_datetime($a['created_at'])) ?><?= $a['author'] ? ' par ' . e($a['author']) : '' ?><?= $a['status'] === 'approved' && $a['reviewer'] ? ', validée par ' . e($a['reviewer']) . ' le ' . e(fmt_datetime((string) $a['reviewed_at'])) : '' ?>.<?= $a['status'] === 'pending' ? ' Elle ne compte qu\'une fois validée.' : '' ?></p>
            <?php if ($a['status'] === 'pending' && $canAbs && (!$mineHere || (int) $account['is_superadmin'] === 1)): ?>
                <form class="form" method="post" action="<?= e($action) ?>">
                    <?= csrf_field() ?><?= $hidden ?>
                    <input type="hidden" name="absence_id" value="<?= (int) $a['id'] ?>">
                    <label>Commentaire <span class="hint-inline">(facultatif)</span>
                        <input type="text" name="note" maxlength="500">
                    </label>
                    <div class="actions">
                        <button class="btn btn-primary btn-small" type="submit" name="action" value="absence_approve">Valider l'absence</button>
                        <button class="btn btn-small btn-ghost-danger" type="submit" name="action" value="absence_reject">Refuser</button>
                    </div>
                </form>
            <?php elseif ($a['status'] === 'pending' && $mineHere): ?>
                <form method="post" action="<?= e($action) ?>">
                    <?= csrf_field() ?><?= $hidden ?>
                    <input type="hidden" name="action" value="absence_cancel">
                    <input type="hidden" name="absence_id" value="<?= (int) $a['id'] ?>">
                    <button class="btn btn-small btn-ghost-danger" type="submit">Retirer ma demande</button>
                </form>
            <?php elseif ($a['status'] === 'approved' && $canAbs): ?>
                <form method="post" action="<?= e($action) ?>">
                    <?= csrf_field() ?><?= $hidden ?>
                    <input type="hidden" name="action" value="absence_remove">
                    <input type="hidden" name="absence_id" value="<?= (int) $a['id'] ?>">
                    <button class="btn btn-small btn-ghost-danger" type="submit">Retirer l'absence</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php foreach ($rejected as $a): ?>
        <p class="hint">Demande d'absence refusée<?= $a['reviewer'] ? ' par ' . e($a['reviewer']) : '' ?><?= $a['review_note'] ? ' : « ' . e($a['review_note']) . ' »' : '' ?>.</p>
    <?php endforeach; ?>
    <?php if ($live === [] && (int) $p['subject_to_slot'] === 1 && $status !== 'departed'): ?>
        <?php if ($canAbs): ?>
            <details class="g-form g-details"<?= ($oldIn['action'] ?? '') === 'absence_add' ? ' open' : '' ?>>
                <summary><strong>Poser une absence justifiée</strong></summary>
                <form class="form" method="post" action="<?= e($action) ?>">
                    <?= csrf_field() ?><?= $hidden ?>
                    <input type="hidden" name="action" value="absence_add">
                    <label>Motif
                        <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('absence_add')) ?>" placeholder="ex. prévenu à l'avance, raison personnelle">
                    </label>
                    <label>Jusqu'au <span class="hint-inline">(facultatif, pour plusieurs jours)</span>
                        <input type="date" name="day_to" min="<?= e($day) ?>" value="<?= e((string) (($oldIn['action'] ?? '') === 'absence_add' ? ($oldIn['day_to'] ?? '') : '')) ?>">
                    </label>
                    <p class="hint">À partir du <?= e(fmt_date($day)) ?>. Les jours ne comptent pas comme ratés (pas de malus). Les cases passent en jaune.</p>
                    <button class="btn btn-primary btn-small" type="submit">Poser l'absence</button>
                </form>
            </details>
        <?php elseif ($mineHere && $p['status'] === 'active' && $day > date('Y-m-d') && !$detail['locked']): ?>
            <details class="g-form g-details"<?= ($oldIn['action'] ?? '') === 'absence_request' ? ' open' : '' ?>>
                <summary><strong>Demander une absence à partir de ce jour</strong></summary>
                <form class="form" method="post" action="<?= e($action) ?>">
                    <?= csrf_field() ?><?= $hidden ?>
                    <input type="hidden" name="action" value="absence_request">
                    <label>Motif
                        <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('absence_request')) ?>" placeholder="ex. rendez-vous, indisponible ce soir-là">
                    </label>
                    <label>Jusqu'au <span class="hint-inline">(facultatif, pour plusieurs jours)</span>
                        <input type="date" name="day_to" min="<?= e($day) ?>" value="<?= e((string) (($oldIn['action'] ?? '') === 'absence_request' ? ($oldIn['day_to'] ?? '') : '')) ?>">
                    </label>
                    <p class="hint">Un gradé doit la valider. Tant qu'elle n'est pas validée, le quota du jour reste dû.</p>
                    <button class="btn btn-primary btn-small" type="submit">Envoyer la demande</button>
                </form>
            </details>
        <?php endif; ?>
    <?php endif; ?>

    <?php // --- Pointages du jour --- ?>
    <h3 class="section-title">Pointages du jour</h3>
    <?php if ($detail['shifts'] === []): ?>
        <p class="hint">Aucun pointage ce jour-là.</p>
    <?php endif; ?>
    <ul class="g-history">
        <?php foreach ($detail['shifts'] as $s): ?>
            <?php
            $sid     = (int) $s['id'];
            $isOpen  = $s['ended_at'] === null;
            $endNote = $isOpen ? '' : ($endLabels[$s['end_reason'] ?? ''] ?? '');
            $multi   = substr((string) $s['started_at'], 0, 10) !== $day || (!$isOpen && substr((string) $s['ended_at'], 0, 10) !== $day);
            ?>
            <li class="g-shift<?= $isOpen ? ' is-open' : '' ?>">
                <div class="g-shift-head">
                    <span><?= e($multi ? fmt_datetime($s['started_at']) : substr((string) $s['started_at'], 11, 5)) ?> → <?= $isOpen ? '<em>en cours</em>' : e($multi ? fmt_datetime($s['ended_at']) : substr((string) $s['ended_at'], 11, 5)) ?></span>
                    <span class="g-shift-dur"><?= e(fmt_minutes(intdiv((int) $s['seconds'], 60))) ?></span>
                </div>
                <div class="g-shift-meta">
                    <?php if ($multi): ?><span class="tag">à cheval sur deux jours</span><?php endif; ?>
                    <?php if ($s['zone_name']): ?><span class="tag"><?= e($s['zone_name']) ?></span><?php endif; ?>
                    <?php if ($endNote !== ''): ?><span class="tag"><?= e($endNote) ?></span><?php endif; ?>
                    <?php if ((int) $s['is_correction'] === 1): ?><span class="tag tag-warn" title="<?= e((string) $s['correction_reason']) ?>">corrigé : <?= e(mb_strimwidth((string) $s['correction_reason'], 0, 60, '…')) ?></span><?php endif; ?>
                    <?php foreach ($s['pauses'] as $pz): ?>
                        <span class="hint-inline">pause <?= e(substr((string) $pz['started_at'], 11, 5)) ?>–<?= $pz['ended_at'] ? e(substr((string) $pz['ended_at'], 11, 5)) : 'en cours' ?></span>
                    <?php endforeach; ?>
                </div>
                <?php if ($canFix && !$s['locked']): ?>
                    <details class="g-details"<?= (int) ($oldIn['shift_id'] ?? 0) === $sid ? ' open' : '' ?>>
                        <summary>Corriger</summary>
                        <?php if ($isOpen && $p['status'] === 'active'): ?>
                            <form class="form" method="post" action="<?= e($action) ?>">
                                <?= csrf_field() ?><?= $hidden ?>
                                <input type="hidden" name="action" value="end">
                                <input type="hidden" name="shift_id" value="<?= $sid ?>">
                                <label>Terminer le service à
                                    <input type="datetime-local" name="ended_at" value="<?= e($nowLocal) ?>" max="<?= e($nowLocal) ?>" min="<?= e($local($s['started_at'])) ?>" required>
                                </label>
                                <label>Motif
                                    <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('end', $sid)) ?>" placeholder="ex. a oublié de pointer en partant">
                                </label>
                                <button class="btn btn-danger btn-small" type="submit">Terminer le service</button>
                            </form>
                            <hr class="g-sep">
                        <?php endif; ?>
                        <form class="form" method="post" action="<?= e($action) ?>">
                            <?= csrf_field() ?><?= $hidden ?>
                            <input type="hidden" name="action" value="edit">
                            <input type="hidden" name="shift_id" value="<?= $sid ?>">
                            <div class="grid-2">
                                <label>Début
                                    <input type="datetime-local" name="started_at" value="<?= e($local($s['started_at'])) ?>" max="<?= e($nowLocal) ?>" required>
                                </label>
                                <label>Fin
                                    <input type="datetime-local" name="ended_at" value="<?= e($local($s['ended_at'])) ?>" max="<?= e($nowLocal) ?>"<?= $isOpen ? '' : ' required' ?>>
                                    <?php if ($isOpen): ?><small>Laisse vide : le service reste en cours.</small><?php endif; ?>
                                </label>
                            </div>
                            <label>Motif
                                <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('edit', $sid)) ?>">
                            </label>
                            <button class="btn btn-primary btn-small" type="submit">Enregistrer la correction</button>
                        </form>
                        <form class="form g-delete" method="post" action="<?= e($action) ?>">
                            <?= csrf_field() ?><?= $hidden ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="shift_id" value="<?= $sid ?>">
                            <label>Motif de la suppression
                                <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('delete', $sid)) ?>">
                            </label>
                            <button class="btn btn-small btn-ghost-danger" type="submit">Mettre ce pointage à la corbeille</button>
                        </form>
                    </details>
                <?php elseif ($s['locked']): ?>
                    <p class="hint">Semaine clôturée : ce pointage est figé.</p>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php if ($canFix && $day <= date('Y-m-d')): ?>
        <?php
        $defStart = ($oldIn['action'] ?? '') === 'add' ? (string) ($oldIn['started_at'] ?? '') : ($slot ? date('Y-m-d\TH:i', Hours::slotBounds($day, $slot)[0]) : $day . 'T12:00');
        $defEnd   = ($oldIn['action'] ?? '') === 'add' ? (string) ($oldIn['ended_at'] ?? '') : '';
        ?>
        <details class="g-form g-details"<?= ($oldIn['action'] ?? '') === 'add' ? ' open' : '' ?>>
            <summary><strong>Ajouter un pointage oublié</strong></summary>
            <form class="form" method="post" action="<?= e($action) ?>">
                <?= csrf_field() ?><?= $hidden ?>
                <input type="hidden" name="action" value="add">
                <div class="grid-2">
                    <label>Début
                        <input type="datetime-local" name="started_at" max="<?= e($nowLocal) ?>" required value="<?= e($defStart) ?>">
                    </label>
                    <label>Fin
                        <input type="datetime-local" name="ended_at" max="<?= e($nowLocal) ?>" required value="<?= e($defEnd) ?>">
                    </label>
                </div>
                <label>Motif
                    <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('add')) ?>">
                </label>
                <button class="btn btn-primary btn-small" type="submit">Ajouter le pointage</button>
            </form>
        </details>
    <?php endif; ?>

    <?php if ($canFix && $detail['deleted'] !== []): ?>
        <details class="trash g-details">
            <summary><strong>Pointages supprimés ce jour</strong> <span class="hint-inline"><?= count($detail['deleted']) ?></span></summary>
            <ul class="trash-list">
                <?php foreach ($detail['deleted'] as $s): ?>
                    <li>
                        <span><?= e(fmt_datetime($s['started_at'])) ?> → <?= $s['ended_at'] ? e(substr((string) $s['ended_at'], 11, 5)) : 'en cours' ?>
                            <span class="hint-inline">supprimé le <?= e(fmt_datetime($s['deleted_at'])) ?></span></span>
                        <form method="post" action="<?= e($action) ?>">
                            <?= csrf_field() ?><?= $hidden ?>
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="shift_id" value="<?= (int) $s['id'] ?>">
                            <button class="btn btn-small" type="submit">Restaurer</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>

    <?php if (!$canFix && !$detail['locked']): ?>
        <p class="hint">Une erreur dans tes pointages ? Préviens un gradé : il peut la corriger d'ici.</p>
    <?php else: ?>
        <p class="hint">Chaque correction demande un motif et apparaît dans le journal d'activité.</p>
    <?php endif; ?>
    <?php
    drawer_end();
}

render_footer();
