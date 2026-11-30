<?php
/**
 * Fiches contrat et impayés (compta.view ; gestion : compta.contracts_manage).
 *
 *   - Fiche créée une fois : entreprise ou particulier (VIP), montant par semaine,
 *     sens (on nous paie / on paie), couverture, dates de début et de fin
 *     facultative, statut. Elle alimente le panneau « Vérifier une couverture »
 *     du Garage et la liste des contrats de chaque semaine.
 *   - Impayés : semaines dues sans paiement coché, avec le nombre de semaines
 *     de retard (semaines clôturées non payées). On peut cocher un arriéré :
 *     il compte dans la semaine en cours.
 *
 * Paramètres : ?contrat=ID ou ?contrat=nouveau (panneau), ?vue=tous.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('compta.view');

$self    = url('compta/contrats.php');
$action  = url('compta/actions.php');
$current = Compta::current();
$old     = take_old();
$oldIn   = $old['input'];
$errors  = $old['errors'];
$showAll = ($_GET['vue'] ?? '') === 'tous';
$listUrl = $self . ($showAll ? '?vue=tous' : '');
$canManage = Permissions::can('compta.contracts_manage');
$canPay = $current !== null && Compta::isEditable($current) && Permissions::can('compta.contracts_pay');

$drawerId = $_GET['contrat'] ?? null;
$drawerFlashes = $drawerId !== null ? take_flashes() : [];

$contracts = Compta::contracts();
$unpaid = Compta::unpaid();
$today = date('Y-m-d');

/** État d'un contrat aujourd'hui. */
function contract_state(array $c, string $today): array
{
    if ($c['status'] === 'ended' || ($c['end_date'] !== null && $c['end_date'] < $today)) {
        return ['ended', 'Terminé'];
    }
    if ($c['status'] === 'suspended') {
        return ['suspended', 'Suspendu'];
    }
    if ($c['start_date'] > $today) {
        return ['future', 'À venir'];
    }
    return ['active', 'Actif'];
}

render_header('Contrats', ['theme' => $account['theme']]);
render_topbar($account, 'compta');
?>
<main class="page page-wide compta-page">
    <div class="section-head">
        <div>
            <p class="crumbs"><a href="<?= e(url('compta/')) ?>">Compta</a> ›</p>
            <h1>Contrats</h1>
            <p class="hint">Une fiche par entreprise ou client VIP. Chaque semaine, les contrats actifs apparaissent dans la compta avec une case « payé ». Les contrats « on nous paie » alimentent le panneau « Vérifier une couverture » du Garage.</p>
        </div>
        <?php if ($canManage): ?>
            <a class="btn btn-primary" href="<?= e($self . '?contrat=nouveau') ?>">Nouveau contrat</a>
        <?php endif; ?>
    </div>

    <?php // --- Impayés ------------------------------------------------------------------- ?>
    <section class="card card-flush">
        <div class="card-head">
            <h2>Impayés</h2>
            <p class="hint">Semaines dues sans paiement coché. « Retard » = semaines déjà clôturées. Cocher un arriéré le compte dans la semaine en cours<?= $current !== null ? ' (' . e(Compta::shortLabel($current)) . ')' : '' ?>.</p>
        </div>
        <?php if ($unpaid === []): ?>
            <p class="hint card-pad">Aucun impayé.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th>Contrat</th><th>Sens</th><th class="num">Retard</th><th class="num">Montant dû</th><th>Semaines</th></tr></thead>
                    <tbody>
                        <?php foreach ($unpaid as $u): ?>
                            <?php $c = $u['contract']; ?>
                            <tr class="<?= $u['late'] > 0 ? 'is-late' : '' ?>">
                                <td class="wrap"><a href="<?= e($self . '?contrat=' . (int) $c['id']) ?>"><strong><?= e($c['party_name']) ?></strong></a></td>
                                <td><span class="dir dir-<?= e($c['direction']) ?>"><?= e(Compta::CONTRACT_DIRECTIONS[$c['direction']]) ?></span></td>
                                <td class="num"><?= $u['late'] > 0 ? '<strong class="text-danger">' . $u['late'] . ' sem.</strong>' : '<span class="muted">—</span>' ?></td>
                                <td class="num"><?= e(fmt_amount($u['amount'])) ?></td>
                                <td class="wrap">
                                    <ul class="unpaid-weeks">
                                        <?php foreach ($u['weeks'] as $w): ?>
                                            <li>
                                                <a href="<?= e(url('compta/?semaine=' . (int) $w['id'])) ?>"><?= e(Compta::shortLabel($w)) ?></a>
                                                <span class="wk-status wk-<?= e($w['status']) ?>"><?= e(Compta::STATUS_LABELS[$w['status']]) ?></span>
                                                <?php if ($canPay): ?>
                                                    <form method="post" action="<?= e($action) ?>" class="inline">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="back" value="<?= e($listUrl) ?>">
                                                        <input type="hidden" name="action" value="contract_pay">
                                                        <input type="hidden" name="week_id" value="<?= (int) $current['id'] ?>">
                                                        <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                                        <input type="hidden" name="due_week_id" value="<?= (int) $w['id'] ?>">
                                                        <button class="btn btn-small" type="submit">Marquer payé</button>
                                                    </form>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <?php // --- Fiches ------------------------------------------------------------------------ ?>
    <section class="card card-flush">
        <div class="card-head card-head-row">
            <h2>Fiches contrat</h2>
            <nav class="team-tabs">
                <a href="<?= e($self) ?>"<?= $showAll ? '' : ' class="active"' ?>>En cours</a>
                <a href="<?= e($self . '?vue=tous') ?>"<?= $showAll ? ' class="active"' : '' ?>>Tous</a>
            </nav>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Nom</th><th>Type</th><th>Sens</th><th class="num">Par semaine</th><th>Couverture</th><th>Période</th><th>État</th></tr></thead>
                <tbody>
                    <?php $shown = 0; ?>
                    <?php foreach ($contracts as $c): ?>
                        <?php [$st, $stLabel] = contract_state($c, $today); if (!$showAll && $st === 'ended') { continue; } $shown++; ?>
                        <tr>
                            <td class="wrap"><a href="<?= e($self . '?contrat=' . (int) $c['id'] . ($showAll ? '&vue=tous' : '')) ?>"><strong><?= e($c['party_name']) ?></strong></a></td>
                            <td><?= e(Compta::CONTRACT_PARTIES[$c['party_type']]) ?></td>
                            <td><span class="dir dir-<?= e($c['direction']) ?>"><?= e(Compta::CONTRACT_DIRECTIONS[$c['direction']]) ?></span></td>
                            <td class="num"><?= e(fmt_amount((int) $c['amount_per_week'])) ?></td>
                            <td><?= $c['party_type'] === 'individual' ? 'Particulier' : e(Compta::CONTRACT_COVERAGES[$c['coverage']]) ?></td>
                            <td>du <?= e(fmt_date($c['start_date'])) ?><?= $c['end_date'] ? ' au ' . e(fmt_date($c['end_date'])) : '' ?></td>
                            <td><span class="ct-state ct-<?= e($st) ?>"><?= e($stLabel) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($shown === 0): ?><tr><td colspan="7" class="hint">Aucun contrat<?= $showAll ? '' : ' en cours' ?>.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php $trash = $canManage ? Compta::contracts(true) : []; ?>
        <?php if ($trash !== []): ?>
            <details class="trash compta-trash">
                <summary>Contrats à la corbeille (<?= count($trash) ?>)</summary>
                <ul class="trash-list">
                    <?php foreach ($trash as $c): ?>
                        <li><span><?= e($c['party_name']) ?> · <?= e(fmt_amount((int) $c['amount_per_week'])) ?> / sem.</span>
                            <form method="post" action="<?= e($action) ?>"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($listUrl) ?>"><input type="hidden" name="action" value="contract_restore"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button class="btn btn-small" type="submit">Restaurer</button></form></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </section>
</main>
<?php

// =============================================================================
// Panneau : fiche contrat
// =============================================================================
if ($drawerId !== null) {
    $isNew = $drawerId === 'nouveau';
    $c = $isNew ? null : Compta::contract((int) $drawerId);
    if (!$isNew && $c === null) {
        drawer_start('Contrat', $listUrl);
        echo '<p class="hint">Contrat introuvable.</p>';
        drawer_end();
    } else {
        $cid = $c ? (int) $c['id'] : 0;
        $act = $isNew ? 'contract_create' : 'contract_update';
        $fresh = ($oldIn['action'] ?? '') === $act && (int) ($oldIn['id'] ?? 0) === $cid;
        $val = fn (string $f, string $default = '') => $fresh && isset($oldIn[$f]) ? (string) $oldIn[$f] : ($c !== null ? (string) ($c[$f] ?? '') : $default);
        $err = fn (string $f) => $fresh && isset($errors[$f]) ? '<span class="field-error">' . e($errors[$f]) . '</span>' : '';
        $cls = fn (string $f) => $fresh && isset($errors[$f]) ? ' class="has-error"' : '';
        $selfUrl = $self . '?contrat=' . ($isNew ? 'nouveau' : $cid);
        drawer_start($isNew ? 'Nouveau contrat' : $c['party_name'], $listUrl, $isNew ? '' : e(Compta::CONTRACT_DIRECTIONS[$c['direction']]) . ' · ' . e(fmt_amount((int) $c['amount_per_week'])) . ' / semaine');
        foreach ($drawerFlashes as $f) {
            echo render_flash($f);
        }
        if (!$canManage && $c === null) {
            echo '<p class="hint">Ton grade ne permet pas de créer un contrat.</p>';
        } elseif (!$canManage) {
            ?>
            <dl class="kv">
                <dt>Type</dt><dd><?= e(Compta::CONTRACT_PARTIES[$c['party_type']]) ?></dd>
                <dt>Sens</dt><dd><?= e(Compta::CONTRACT_DIRECTIONS[$c['direction']]) ?></dd>
                <dt>Montant</dt><dd><?= e(fmt_amount((int) $c['amount_per_week'])) ?> / semaine</dd>
                <dt>Couverture</dt><dd><?= e(Compta::CONTRACT_COVERAGES[$c['coverage']]) ?></dd>
                <dt>Période</dt><dd>du <?= e(fmt_date($c['start_date'])) ?><?= $c['end_date'] ? ' au ' . e(fmt_date($c['end_date'])) : '' ?></dd>
                <dt>Statut</dt><dd><?= e(Compta::CONTRACT_STATUSES[$c['status']]) ?></dd>
                <?php if ($c['notes']): ?><dt>Notes</dt><dd><?= nl2br(e($c['notes'])) ?></dd><?php endif; ?>
            </dl>
            <?php
        } else {
            $type = $val('party_type', 'company');
            ?>
            <form class="form" method="post" action="<?= e($action) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $act ?>">
                <input type="hidden" name="id" value="<?= $cid ?>">
                <input type="hidden" name="back" value="<?= e($isNew ? $listUrl : $selfUrl) ?>">
                <input type="hidden" name="back_error" value="<?= e($selfUrl) ?>">
                <fieldset class="fieldset">
                    <legend>Qui</legend>
                    <div class="segmented">
                        <?php foreach (Compta::CONTRACT_PARTIES as $k => $label): ?>
                            <label><input type="radio" name="party_type" value="<?= e($k) ?>"<?= $type === $k ? ' checked' : '' ?> data-party-type><span><?= e($label) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                    <label<?= $cls('party_name') ?>>Nom de l'entreprise ou du client
                        <input type="text" name="party_name" maxlength="128" required value="<?= e($val('party_name')) ?>">
                        <?= $err('party_name') ?>
                    </label>
                </fieldset>
                <div class="grid-2">
                    <label<?= $cls('amount_per_week') ?>>Montant par semaine
                        <input type="text" name="amount_per_week" inputmode="numeric" required value="<?= e($val('amount_per_week')) ?>">
                        <?= $err('amount_per_week') ?>
                    </label>
                    <label<?= $cls('direction') ?>>Sens
                        <select name="direction" required>
                            <?php foreach (Compta::CONTRACT_DIRECTIONS as $k => $label): ?>
                                <option value="<?= e($k) ?>"<?= $val('direction', 'incoming') === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= $err('direction') ?>
                    </label>
                </div>
                <label<?= $cls('coverage') ?> data-coverage<?= $type === 'individual' ? ' hidden' : '' ?>>Couverture
                    <select name="coverage">
                        <?php foreach (Compta::CONTRACT_COVERAGES as $k => $label): ?>
                            <option value="<?= e($k) ?>"<?= $val('coverage', 'company') === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small>Affichée dans « Vérifier une couverture » sur la page Garage.</small>
                    <?= $err('coverage') ?>
                </label>
                <div class="grid-2">
                    <label<?= $cls('start_date') ?>>Début
                        <input type="date" name="start_date" required value="<?= e($val('start_date', $today)) ?>">
                        <?= $err('start_date') ?>
                    </label>
                    <label<?= $cls('end_date') ?>>Fin <span class="hint-inline">(facultative)</span>
                        <input type="date" name="end_date" value="<?= e($val('end_date')) ?>">
                        <?= $err('end_date') ?>
                    </label>
                </div>
                <label<?= $cls('status') ?>>Statut
                    <select name="status">
                        <?php foreach (Compta::CONTRACT_STATUSES as $k => $label): ?>
                            <option value="<?= e($k) ?>"<?= $val('status', 'active') === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small>Suspendu : n'apparaît plus dans les semaines et ne couvre plus.</small>
                </label>
                <label<?= $cls('notes') ?>>Notes <span class="hint-inline">(facultatif)</span>
                    <textarea name="notes" rows="3" maxlength="2000"><?= e($val('notes')) ?></textarea>
                    <?= $err('notes') ?>
                </label>
                <button class="btn btn-primary" type="submit"><?= $isNew ? 'Créer le contrat' : 'Enregistrer' ?></button>
            </form>
            <?php if (!$isNew): ?>
                <?php
                $history = Database::fetchAll(
                    'SELECT cp.*, w.starts_at, w.cut_at, w.status, cw.starts_at AS c_starts, cw.cut_at AS c_cut, cw.status AS c_status
                     FROM contract_payments cp JOIN weeks w ON w.id = cp.due_week_id LEFT JOIN weeks cw ON cw.id = cp.counted_week_id
                     WHERE cp.contract_id = ? AND cp.is_paid = 1 ORDER BY w.starts_at DESC LIMIT 20',
                    [$cid]
                );
                ?>
                <h3 class="section-title">Paiements cochés</h3>
                <?php if ($history === []): ?>
                    <p class="hint">Aucun paiement coché pour l'instant.</p>
                <?php else: ?>
                    <ul class="g-history">
                        <?php foreach ($history as $h): ?>
                            <li class="g-shift"><div class="g-shift-head">
                                <span>Semaine <?= e(Compta::shortLabel($h)) ?><?= (int) $h['counted_week_id'] !== (int) $h['due_week_id'] ? ' · compté ' . e(Compta::shortLabel(['starts_at' => $h['c_starts'], 'cut_at' => $h['c_cut'], 'status' => $h['c_status']])) : '' ?></span>
                                <span class="g-shift-dur"><?= e(fmt_amount((int) $h['amount'])) ?></span>
                            </div></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <div class="drawer-danger">
                    <form method="post" action="<?= e($action) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="back" value="<?= e($listUrl) ?>">
                        <input type="hidden" name="action" value="contract_delete">
                        <input type="hidden" name="id" value="<?= $cid ?>">
                        <button class="btn btn-ghost-danger" type="submit">Mettre à la corbeille</button>
                    </form>
                    <p class="hint">Pour un contrat fini, préfère le statut « Terminé » ou une date de fin : il reste dans l'historique.</p>
                </div>
            <?php endif; ?>
            <?php
        }
        drawer_end();
    }
}
?>
<script src="<?= e(asset_url('assets/js/compta.js')) ?>" defer></script>
<?php
render_footer();
