<?php
/**
 * Fiche employé → section « Avertissements et félicitations ».
 * Inclus par equipe/index.php (variables : $account, $p, $cid, $mine, $status,
 * $self, $backField, $ficheUrl, $oldFor, $val, $errors).
 */

declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

$canWarn    = Discipline::canWarn($account, $p);
$canCommend = Discipline::canCommend($account, $p);
$showMoney  = Discipline::canSeeAmounts($account, $p);
$warnings   = Discipline::warningsOf($cid);
$comms      = Discipline::commendationsOf($cid);
$active     = count(array_filter($warnings, fn ($w) => $w['status'] === 'active'));
$stale      = array_filter($warnings, [Discipline::class, 'isStale']);
$proposal   = $canWarn ? Discipline::dismissalProposal($p) : null;
$types      = Discipline::types();
$delay      = Discipline::inactiveAfterDays();

// Historique commun, du plus récent au plus ancien.
$items = [];
foreach ($warnings as $w) {
    $items[] = ['kind' => 'warning', 'at' => (string) $w['created_at'], 'row' => $w];
}
foreach ($comms as $c) {
    $items[] = ['kind' => 'commendation', 'at' => (string) $c['created_at'], 'row' => $c];
}
usort($items, fn ($a, $b) => [$b['at'], $b['row']['id']] <=> [$a['at'], $a['row']['id']]);

$weekText = function (array $r): string {
    if ($r['week_starts_at'] === null) {
        return '';
    }
    return 'semaine du ' . date('d/m', strtotime((string) $r['week_starts_at']))
        . ($r['week_status'] === 'closed' ? ' (clôturée)' : '');
};

$itemForm = function (string $action, int $itemId, string $label, string $class = 'btn btn-small') use ($self, $backField, $cid): string {
    return '<form method="post" action="' . e($self) . '">' . csrf_field() . $backField
        . '<input type="hidden" name="action" value="' . e($action) . '">'
        . '<input type="hidden" name="character_id" value="' . $cid . '">'
        . '<input type="hidden" name="item_id" value="' . $itemId . '">'
        . '<button class="' . e($class) . '" type="submit">' . e($label) . '</button></form>';
};
?>
<section class="team-section" id="discipline">
    <div class="team-section-head">
        <h3>Avertissements et félicitations</h3>
        <span class="hint-inline"><?= $active ?> avertissement<?= $active > 1 ? 's' : '' ?> actif<?= $active > 1 ? 's' : '' ?> · <?= count($comms) ?> félicitation<?= count($comms) > 1 ? 's' : '' ?></span>
    </div>

    <?php if ($proposal !== null): ?>
        <div class="notice notice-danger">
            <strong><?= (int) $proposal['count'] ?> avertissements actifs</strong> (seuil : <?= (int) $proposal['threshold'] ?>) : le site propose le licenciement de <?= e(Team::fullName($p)) ?>.
            <div class="notice-actions">
                <?php if (Team::canDepart($account, $p)): ?>
                    <a class="btn btn-small btn-danger" href="<?= e($ficheUrl($cid, 'depart', ['motif' => 'licenciement'])) ?>">Déclarer le licenciement…</a>
                <?php endif; ?>
                <details class="inline-details">
                    <summary class="btn btn-small">Passer outre…</summary>
                    <form class="form inline-form" method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="dismissal_skip">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <label>Pourquoi (facultatif)
                            <input type="text" name="skip_note" maxlength="500" placeholder="ex. dernière chance accordée">
                        </label>
                        <button class="btn btn-small" type="submit">Ne pas licencier</button>
                    </form>
                    <p class="hint">La proposition reviendra au prochain avertissement actif.</p>
                </details>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($canWarn && $stale !== []): ?>
        <div class="notice">
            <strong><?= count($stale) ?> avertissement<?= count($stale) > 1 ? 's ont' : ' a' ?> plus de <?= e(Discipline::daysText($delay)) ?></strong> : le site propose de <?= count($stale) > 1 ? 'les' : 'le' ?> passer en inactif.
            <form class="notice-actions" method="post" action="<?= e($self) ?>">
                <?= csrf_field() ?><?= $backField ?>
                <input type="hidden" name="action" value="warn_stale">
                <input type="hidden" name="character_id" value="<?= $cid ?>">
                <button class="btn btn-small btn-primary" type="submit">Confirmer : passer en inactif</button>
            </form>
        </div>
    <?php endif; ?>

    <?php if ($items === []): ?>
        <p class="hint"><?= $mine ? 'Aucun avertissement ni félicitation pour l\'instant.' : 'Aucun avertissement ni félicitation.' ?></p>
    <?php else: ?>
        <ul class="discipline-list">
            <?php foreach ($items as $it): ?>
                <?php $r = $it['row']; ?>
                <?php if ($it['kind'] === 'warning'): ?>
                    <?php $isActive = $r['status'] === 'active'; ?>
                    <li class="discipline-item is-warning<?= $isActive ? '' : ' is-inactive' ?>">
                        <div class="discipline-main">
                            <span class="pill <?= $isActive ? 'pill-refused' : '' ?>"><?= $isActive ? 'Avertissement actif' : 'Avertissement inactif' ?></span>
                            <strong><?= e($r['type_name'] ?? Discipline::FREE_LABEL) ?></strong>
                            <?php if ((int) $r['malus_amount'] > 0): ?>
                                <span class="tag"><?= $showMoney ? 'malus ' . e(fmt_amount((int) $r['malus_amount'])) : 'avec malus' ?></span>
                            <?php endif; ?>
                            <?php if ($canWarn && Discipline::isStale($r)): ?><span class="tag tag-warn">à passer inactif ?</span><?php endif; ?>
                            <div class="discipline-reason">« <?= e($r['reason']) ?> »</div>
                            <div class="hint">
                                Le <?= e(fmt_datetime($r['created_at'])) ?> par <?= e($r['author_name'] ?? '—') ?>
                                <?php if ($showMoney && (int) $r['malus_amount'] > 0 && ($wt = $weekText($r)) !== ''): ?> · <?= e($wt) ?><?php endif; ?>
                                <?php if (!$isActive && $r['inactivated_at']): ?> · inactif depuis le <?= e(fmt_date($r['inactivated_at'])) ?><?= $r['inactivated_by_name'] ? ' (' . e($r['inactivated_by_name']) . ')' : '' ?><?php endif; ?>
                            </div>
                        </div>
                        <?php if ($canWarn): ?>
                            <div class="discipline-actions">
                                <?= $isActive ? $itemForm('warn_inactive', (int) $r['id'], 'Passer en inactif') : $itemForm('warn_active', (int) $r['id'], 'Réactiver') ?>
                                <?= $itemForm('warn_delete', (int) $r['id'], 'Corbeille', 'btn btn-small btn-ghost-danger') ?>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php else: ?>
                    <li class="discipline-item is-commendation">
                        <div class="discipline-main">
                            <span class="pill pill-active">Félicitation</span>
                            <?php if ((int) $r['bonus_amount'] > 0): ?>
                                <span class="tag"><?= $showMoney ? 'prime ' . e(fmt_amount((int) $r['bonus_amount'])) : 'avec prime' ?></span>
                            <?php endif; ?>
                            <div class="discipline-reason">« <?= e($r['reason']) ?> »</div>
                            <div class="hint">
                                Le <?= e(fmt_datetime($r['created_at'])) ?> par <?= e($r['author_name'] ?? '—') ?>
                                <?php if ($showMoney && (int) $r['bonus_amount'] > 0 && ($wt = $weekText($r)) !== ''): ?> · <?= e($wt) ?><?php endif; ?>
                            </div>
                        </div>
                        <?php if ($canCommend): ?>
                            <div class="discipline-actions">
                                <?= $itemForm('commend_delete', (int) $r['id'], 'Corbeille', 'btn btn-small btn-ghost-danger') ?>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if ($status === 'active' && ($canWarn || $canCommend)): ?>
        <div class="discipline-forms">
            <?php if ($canWarn): ?>
                <?php $wOpen = $oldFor('warn'); ?>
                <details class="team-action"<?= $wOpen ? ' open' : '' ?>>
                    <summary class="btn btn-danger-outline">Poser un avertissement…</summary>
                    <?php if ($types === []): ?>
                        <p class="hint">Aucun type d'avertissement n'est configuré<?= Discipline::canManageTypes() ? ' (<a href="' . e(url('reglages/avertissements.php')) . '">Réglages</a>)' : '' ?> : tu peux poser un avertissement à motif libre.</p>
                    <?php endif; ?>
                        <form class="form" method="post" action="<?= e($self) ?>" novalidate>
                            <?= csrf_field() ?><?= $backField ?>
                            <input type="hidden" name="action" value="warn">
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <label<?= $wOpen ? error_class($errors, 'warning_type_id') : '' ?>>Type
                                <select name="warning_type_id" required>
                                    <option value="">— Choisir —</option>
                                    <?php $sel = (string) $val('warn', 'warning_type_id', ''); ?>
                                    <?php foreach ($types as $t): ?>
                                        <option value="<?= (int) $t['id'] ?>"<?= (string) $t['id'] === $sel ? ' selected' : '' ?>><?= e($t['name']) ?> — <?= (int) $t['malus_amount'] > 0 ? 'malus ' . e(fmt_amount((int) $t['malus_amount'])) : 'sans malus' ?></option>
                                    <?php endforeach; ?>
                                    <option value="free"<?= $sel === 'free' ? ' selected' : '' ?>>Autre (motif libre)</option>
                                </select>
                                <?= $wOpen ? field_error($errors, 'warning_type_id') : '' ?>
                            </label>
                            <label<?= $wOpen ? error_class($errors, 'warning_malus') : '' ?>>Malus <span class="hint-inline">(facultatif)</span>
                                <input type="text" name="warning_malus" inputmode="numeric" value="<?= e($val('warn', 'warning_malus', '')) ?>" placeholder="vide = malus du type">
                                <small>Un montant remplace le malus du type (0 = aucun malus). Il s'applique au salaire de la semaine en cours, avant le plafond.</small>
                                <?= $wOpen ? field_error($errors, 'warning_malus') : '' ?>
                            </label>
                            <label<?= $wOpen ? error_class($errors, 'warning_reason') : '' ?>>Motif
                                <textarea name="warning_reason" rows="2" maxlength="500" required placeholder="ex. 40 minutes de retard sur son créneau du lundi"><?= e($val('warn', 'warning_reason', '')) ?></textarea>
                                <small><?= e(Team::fullName($p)) ?> verra ce motif sur sa fiche.</small>
                                <?= $wOpen ? field_error($errors, 'warning_reason') : '' ?>
                            </label>
                            <div class="actions"><button class="btn btn-danger" type="submit">Poser l'avertissement</button></div>
                        </form>
                </details>
            <?php endif; ?>

            <?php if ($canCommend): ?>
                <?php $cOpenC = $oldFor('commend'); ?>
                <details class="team-action"<?= $cOpenC ? ' open' : '' ?>>
                    <summary class="btn">Poser une félicitation…</summary>
                    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="commend">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <label<?= $cOpenC ? error_class($errors, 'commend_reason') : '' ?>>Motif
                            <textarea name="commend_reason" rows="2" maxlength="500" required placeholder="ex. a géré seul trois interventions pendant le rush"><?= e($val('commend', 'commend_reason', '')) ?></textarea>
                            <?= $cOpenC ? field_error($errors, 'commend_reason') : '' ?>
                        </label>
                        <label<?= $cOpenC ? error_class($errors, 'bonus_amount') : '' ?>>Prime (facultatif)
                            <input type="text" name="bonus_amount" inputmode="numeric" value="<?= e($val('commend', 'bonus_amount', '')) ?>" placeholder="vide = simple trace">
                            <small>Ajoutée au salaire de la semaine en cours.</small>
                            <?= $cOpenC ? field_error($errors, 'bonus_amount') : '' ?>
                        </label>
                        <div class="actions"><button class="btn btn-primary" type="submit">Enregistrer la félicitation</button></div>
                    </form>
                </details>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php
    $trashW = $canWarn ? Discipline::warningsOf($cid, true) : [];
    $trashC = $canCommend ? Discipline::commendationsOf($cid, true) : [];
    ?>
    <?php if ($trashW !== [] || $trashC !== []): ?>
        <details class="trash">
            <summary>À la corbeille (<?= count($trashW) + count($trashC) ?>)</summary>
            <ul class="trash-list">
                <?php foreach ($trashW as $r): ?>
                    <li>
                        <span>Avertissement <?= e($r['type_name'] ?? '') ?> du <?= e(fmt_date($r['created_at'])) ?> <span class="hint-inline">supprimé le <?= e(fmt_datetime($r['deleted_at'])) ?></span></span>
                        <?= $itemForm('warn_restore', (int) $r['id'], 'Restaurer') ?>
                    </li>
                <?php endforeach; ?>
                <?php foreach ($trashC as $r): ?>
                    <li>
                        <span>Félicitation du <?= e(fmt_date($r['created_at'])) ?> <span class="hint-inline">supprimée le <?= e(fmt_datetime($r['deleted_at'])) ?></span></span>
                        <?= $itemForm('commend_restore', (int) $r['id'], 'Restaurer') ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
</section>
