<?php
/**
 * Réglages → Avertissements (settings.warning_types).
 *
 *   - Règles : délai après lequel le site propose de passer un avertissement
 *     en inactif, nombre d'avertissements actifs à partir duquel il propose
 *     le licenciement (0 = jamais pour les deux).
 *   - Types : nom et malus (0 = ne retire pas d'argent), ordre, corbeille.
 *     Changer le malus d'un type ne touche pas aux avertissements déjà posés.
 *
 * Les avertissements eux-mêmes se posent depuis la fiche de l'employé (Équipe).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('settings.warning_types');

$self = url('reglages/avertissements.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }
    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);
    $back   = $self;
    try {
        switch ($action) {
            case 'settings':
                $back = $self . '#regles';
                flash('success', Discipline::saveSettings($account, $_POST));
                break;
            case 'create':
                $back = $self . '?nouveau=1';
                flash('success', Discipline::saveType($account, 0, $_POST));
                $back = $self;
                break;
            case 'update':
                $back = $self . '?modifier=' . $id;
                flash('success', Discipline::saveType($account, $id, $_POST));
                $back = $self;
                break;
            case 'up':
            case 'down':
                Discipline::moveType($account, $id, $action);
                break;
            case 'delete':
                flash('success', Discipline::deleteType($account, $id));
                break;
            case 'restore':
                flash('success', Discipline::restoreType($account, $id));
                break;
            default:
                throw new DomainException('Action inconnue.');
        }
    } catch (FormError $e) {
        keep_old($_POST, $e->errors);
        flash('error', 'Vérifie les champs signalés.');
        redirect($back);
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
        redirect($back);
    }
    redirect($back);
}

$types   = Discipline::types();
$deleted = Discipline::types(true);
$old     = take_old();
$oldIn   = $old['input'];
$errors  = $old['errors'];
$delay     = Discipline::inactiveAfterDays();
$threshold = Discipline::dismissalThreshold();

$editId  = isset($_GET['modifier']) ? (int) $_GET['modifier'] : 0;
$editing = $editId > 0 ? Discipline::type($editId) : null;
$creating = isset($_GET['nouveau']);

$used = [];
foreach (Database::fetchAll('SELECT warning_type_id, COUNT(*) AS n FROM warnings WHERE deleted_at IS NULL GROUP BY warning_type_id') as $r) {
    $used[(int) $r['warning_type_id']] = (int) $r['n'];
}

settings_page_start($account, 'Avertissements', 'avertissements');
?>
<div class="section-head">
    <div>
        <h1>Avertissements</h1>
        <p class="hint">Les avertissements et les félicitations se posent depuis la fiche de l'employé (page Équipe). Le malus s'applique au salaire de la semaine en cours, avant le plafond.</p>
    </div>
    <a class="btn btn-primary" href="<?= e($self . '?nouveau=1') ?>">Nouveau type</a>
</div>

<section class="card" id="regles">
    <h2>Règles</h2>
    <?php $sOld = ($oldIn['action'] ?? '') === 'settings'; ?>
    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="settings">
        <div class="grid-2">
            <label<?= $sOld ? error_class($errors, 'delay') : '' ?>>Proposer de passer un avertissement en inactif après (jours)
                <input type="number" name="delay" min="0" max="9999" step="1" inputmode="numeric" value="<?= e($sOld ? (string) ($oldIn['delay'] ?? '') : (string) $delay) ?>">
                <small>Le site propose, un gradé confirme. 0 = jamais.</small>
                <?= $sOld ? field_error($errors, 'delay') : '' ?>
            </label>
            <label<?= $sOld ? error_class($errors, 'threshold') : '' ?>>Proposer le licenciement à partir de (avertissements actifs)
                <input type="number" name="threshold" min="0" max="9999" step="1" inputmode="numeric" value="<?= e($sOld ? (string) ($oldIn['threshold'] ?? '') : (string) $threshold) ?>">
                <small>Le site propose, on peut passer outre. 0 = jamais.</small>
                <?= $sOld ? field_error($errors, 'threshold') : '' ?>
            </label>
        </div>
        <div class="actions"><button class="btn btn-primary" type="submit">Enregistrer</button></div>
    </form>
</section>

<section class="card">
    <h2>Types d'avertissement</h2>
    <?php if ($types === []): ?>
        <p class="hint">Aucun type : crée-en au moins un pour pouvoir poser des avertissements.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Ordre</th><th>Type</th><th class="num">Malus</th><th class="num">Posés</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($types as $i => $t): ?>
                        <tr id="type-<?= (int) $t['id'] ?>">
                            <td>
                                <form class="inline-buttons" method="post" action="<?= e($self) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                                    <button class="move-btn" type="submit" name="action" value="up" aria-label="Monter <?= e($t['name']) ?>"<?= $i === 0 ? ' disabled' : '' ?>>▲</button>
                                    <button class="move-btn" type="submit" name="action" value="down" aria-label="Descendre <?= e($t['name']) ?>"<?= $i === count($types) - 1 ? ' disabled' : '' ?>>▼</button>
                                </form>
                            </td>
                            <td><strong><?= e($t['name']) ?></strong></td>
                            <td class="num"><?= (int) $t['malus_amount'] > 0 ? e(fmt_amount((int) $t['malus_amount'])) : '<span class="hint-inline">sans malus</span>' ?></td>
                            <td class="num"><?= (int) ($used[(int) $t['id']] ?? 0) ?></td>
                            <td class="num"><a class="btn btn-small" href="<?= e($self . '?modifier=' . (int) $t['id']) ?>">Modifier</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php
$rows = [];
foreach ($deleted as $t) {
    $rows[] = [(int) $t['id'], '<strong>' . e($t['name']) . '</strong> <span class="hint-inline">' . ((int) $t['malus_amount'] > 0 ? 'malus ' . e(fmt_amount((int) $t['malus_amount'])) : 'sans malus') . '</span>', $t['deleted_at']];
}
render_trash_section('Types supprimés', $self, $rows, 'Les avertissements déjà posés gardent leur type, même supprimé.');

// Panneau de création / modification.
if ($creating || $editing !== null) {
    $isEdit = $editing !== null;
    $formOld = in_array($oldIn['action'] ?? '', ['create', 'update'], true);
    $vName  = $formOld ? (string) ($oldIn['name'] ?? '') : ($editing['name'] ?? '');
    $vMalus = $formOld ? (string) ($oldIn['malus_amount'] ?? '') : ($isEdit ? (string) (int) $editing['malus_amount'] : '0');
    drawer_start($isEdit ? 'Modifier « ' . $editing['name'] . ' »' : 'Nouveau type d\'avertissement', $self);
    ?>
    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $isEdit ? 'update' : 'create' ?>">
        <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
        <label<?= $formOld ? error_class($errors, 'name') : '' ?>>Nom
            <input type="text" name="name" maxlength="64" required value="<?= e($vName) ?>" placeholder="ex. Retard, Comportement, Absence" autofocus>
            <?= $formOld ? field_error($errors, 'name') : '' ?>
        </label>
        <label<?= $formOld ? error_class($errors, 'malus_amount') : '' ?>>Malus retiré du salaire de la semaine
            <input type="text" name="malus_amount" inputmode="numeric" value="<?= e($vMalus) ?>" placeholder="0">
            <small>0 : ce type ne retire pas d'argent. Le malus s'applique avant le plafond.</small>
            <?= $formOld ? field_error($errors, 'malus_amount') : '' ?>
        </label>
        <?php if ($isEdit): ?>
            <p class="hint">Les avertissements déjà posés gardent le malus de l'époque.</p>
        <?php endif; ?>
        <div class="actions"><button class="btn btn-primary" type="submit"><?= $isEdit ? 'Enregistrer' : 'Créer' ?></button></div>
    </form>
    <?php if ($isEdit): ?>
        <div class="drawer-danger">
            <form method="post" action="<?= e($self) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int) $editing['id'] ?>">
                <button class="btn btn-small btn-ghost-danger" type="submit">Supprimer ce type</button>
            </form>
            <small class="hint">Il part dans les types supprimés et reste restaurable.</small>
        </div>
    <?php endif; ?>
    <?php
    drawer_end();
}

settings_page_end();
