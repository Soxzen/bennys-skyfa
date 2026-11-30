<?php
/**
 * Réglages → Grades internes (permission settings.grades).
 *
 *   - liste dans l'ordre de la hiérarchie, glisser-déposer pour réordonner ;
 *   - création / modification dans un panneau latéral (?nouveau, ?modifier=ID) ;
 *   - suppression avec bascule des employés vers un autre grade (?supprimer=ID) ;
 *   - grades supprimés restaurables.
 * Les grades externes ont leur propre page (externes.php).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('settings.grades');

$self = url('reglages/grades.php');

// -----------------------------------------------------------------------------
// Actions
// -----------------------------------------------------------------------------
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
            case 'create':
                $back = $self . '?nouveau=1';
                $newId = Organization::createGrade($account, Organization::gradeInput($_POST, false), false);
                flash('success', 'Grade « ' . trim((string) $_POST['name']) . ' » créé, en bas de la hiérarchie. Glisse-le à sa place.');
                redirect($self . '#grade-' . $newId);

            case 'update':
                $back = $self . '?modifier=' . $id;
                $n = Organization::updateGrade($account, $id, Organization::gradeInput($_POST, false));
                flash('success', $n > 0 ? 'Grade enregistré.' : 'Aucun changement.');
                redirect($self . '#grade-' . $id);

            case 'reorder':
                Organization::reorderGrades($account, array_filter(explode(',', (string) ($_POST['order'] ?? ''))), false);
                flash('success', 'Hiérarchie enregistrée.');
                break;

            case 'delete':
                $back = $self . '?supprimer=' . $id;
                $name = Organization::deleteGrade($account, $id, (int) ($_POST['target_id'] ?? 0));
                flash('success', 'Grade « ' . $name . ' » supprimé. Il reste restaurable en bas de la page.');
                break;

            case 'restore':
                $name = Organization::restoreGrade($account, $id);
                flash('success', 'Grade « ' . $name . ' » restauré, en bas de la hiérarchie. Ses anciens employés n\'y reviennent pas automatiquement.');
                redirect($self . '#grade-' . $id);
        }
    } catch (FormError $e) {
        keep_old($_POST, $e->errors);
        redirect($back);
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
        redirect($back);
    }
    redirect($self);
}

// -----------------------------------------------------------------------------
// Données
// -----------------------------------------------------------------------------
$grades  = Organization::grades(false);
$deleted = Organization::grades(false, true);
$old     = take_old();

$editId   = (int) ($_GET['modifier'] ?? 0);
$deleteId = (int) ($_GET['supprimer'] ?? 0);
$creating = isset($_GET['nouveau']);

$editGrade   = $editId > 0 ? Organization::grade($editId) : null;
$deleteGrade = $deleteId > 0 ? Organization::grade($deleteId) : null;
if (($editGrade && (int) $editGrade['is_external'] === 1) || ($deleteGrade && (int) $deleteGrade['is_external'] === 1)) {
    redirect(url('reglages/externes.php') . '?' . http_build_query($_GET));
}

settings_page_start($account, 'Grades', 'grades');
?>
<div class="section-head">
    <div>
        <h1>Grades</h1>
        <p class="hint">Du plus haut au plus bas. L'ordre sert partout : Garage, équipe, compta. Glisse une ligne (ou utilise les flèches) puis enregistre.</p>
    </div>
    <a class="btn btn-primary" href="<?= e($self) ?>?nouveau=1">Nouveau grade</a>
</div>

<?php render_reorder_form($self, 'Enregistrer la hiérarchie'); ?>

<div class="card card-flush">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th class="col-handle"><span class="sr-only">Ordre</span></th>
                    <th>Grade</th>
                    <th class="hide-sm">Pôle · plafond</th>
                    <th class="hide-sm">Rémunération</th>
                    <th class="hide-sm">Créneau</th>
                    <th class="num">Effectif</th>
                    <th class="col-actions"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody data-sortable>
                <?php foreach ($grades as $g): ?>
                    <?php
                    $gid      = (int) $g['id'];
                    $canEdit  = Organization::canEditGrade($account, $g);
                    $canCtrl  = Organization::canControlGrade($account, $g);
                    ?>
                    <tr id="grade-<?= $gid ?>" data-id="<?= $gid ?>"<?= $canCtrl ? '' : ' data-locked' ?>>
                        <td class="col-handle"><?= sort_handle(!$canCtrl, $g['name']) ?></td>
                        <td>
                            <span class="rank"><?= (int) $g['position'] ?></span>
                            <?= grade_chip($g['name'], $g['color']) ?>
                            <?php if (!$canCtrl): ?><span class="hint-inline" title="<?= e(Organization::lockReason($account, $g)) ?>">verrouillé</span><?php endif; ?>
                        </td>
                        <td class="pay hide-sm">
                            <span class="pay-mode"><?= $g['pole_name'] && !$g['pole_deleted_at'] ? color_dot($g['pole_color']) . e($g['pole_name']) : '<span class="text-danger">Aucun pôle</span>' ?></span>
                            <span class="pay-detail">Plafond <?= $g['level_name'] && !$g['level_deleted_at'] ? e($g['level_name']) : '<span class="text-danger">aucun</span>' ?></span>
                        </td>
                        <td class="pay hide-sm"><?= pay_summary($g) ?></td>
                        <td class="hide-sm"><?= (int) $g['subject_to_slot'] === 1 ? 'Oui' : '<span class="hint-inline">Non</span>' ?></td>
                        <td class="num"><?= (int) $g['member_count'] ?></td>
                        <td class="col-actions">
                            <?php if ($canEdit): ?><a class="btn btn-small" href="<?= e($self) ?>?modifier=<?= $gid ?>">Modifier</a><?php endif; ?>
                            <?php if (Permissions::can('settings.permissions')): ?>
                                <a class="btn btn-small" href="<?= e(url('reglages/permissions.php')) ?>?grade=<?= $gid ?>">Droits</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<p class="hint">Les grades externes (staff du serveur, développeur) se gèrent dans <a href="<?= e(url('reglages/externes.php')) ?>">Grades externes</a>.</p>

<?php
render_trash_section(
    'Grades supprimés',
    $self,
    array_map(fn ($g) => [(int) $g['id'], grade_chip($g['name'], $g['color']), $g['deleted_at']], $deleted),
    'Un grade restauré revient en bas de la hiérarchie, avec ses permissions. Ses anciens employés restent dans le grade vers lequel ils ont été basculés.'
);

// -----------------------------------------------------------------------------
// Panneaux latéraux
// -----------------------------------------------------------------------------
if ($creating) {
    drawer_start('Nouveau grade', $self);
    render_grade_form($self, grade_form_with_old(null, $old['input']), $old['errors'], false, null, 'Créer le grade');
    drawer_end();
} elseif ($editGrade !== null) {
    if (!Organization::canEditGrade($account, $editGrade)) {
        drawer_start($editGrade['name'], $self);
        echo '<p>' . e(Organization::lockReason($account, $editGrade)) . '</p>';
        drawer_end();
    } else {
        $values = grade_form_with_old($editGrade, $old['input']);
        drawer_start('Modifier le grade', $self, grade_chip($editGrade['name'], $editGrade['color']));
        render_grade_form($self, $values, $old['errors'], false, (int) $editGrade['id'], 'Enregistrer');
        render_drawer_danger($account, $editGrade, $self . '?supprimer=' . (int) $editGrade['id'], 'Supprimer ce grade…');
        drawer_end();
    }
} elseif ($deleteGrade !== null) {
    $members = Organization::gradeMembers($deleteGrade);
    drawer_start('Supprimer le grade', $self, grade_chip($deleteGrade['name'], $deleteGrade['color']));
    if (!Organization::canControlGrade($account, $deleteGrade)) {
        echo '<p>' . e(Organization::lockReason($account, $deleteGrade)) . '</p>';
    } else {
        $targets = Organization::transferTargets($account, $deleteGrade);
        ?>
        <form class="form" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int) $deleteGrade['id'] ?>">
            <?php if ($members === []): ?>
                <p>Aucun employé n'a ce grade. Il part dans les grades supprimés et reste restaurable.</p>
            <?php else: ?>
                <p><strong><?= count($members) ?> employé<?= count($members) > 1 ? 's ont' : ' a' ?> encore ce grade.</strong> Choisis vers quel grade <?= count($members) > 1 ? 'les' : 'le' ?> basculer :</p>
                <ul class="member-list">
                    <?php foreach ($members as $m): ?>
                        <li><?= avatar_img($m['avatar_url'], 24) ?> <?= e($m['display_name']) ?></li>
                    <?php endforeach; ?>
                </ul>
                <label<?= error_class($old['errors'], 'target_id') ?>>Nouveau grade
                    <select name="target_id" required>
                        <option value="">— Choisir —</option>
                        <?php foreach ($targets as $t): ?>
                            <option value="<?= (int) $t['id'] ?>"<?= (string) ($old['input']['target_id'] ?? '') === (string) $t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_error($old['errors'], 'target_id') ?>
                    <small>Le changement est noté dans l'historique des grades de chaque employé.</small>
                </label>
            <?php endif; ?>
            <div class="actions">
                <a class="btn" href="<?= e($self) ?>">Annuler</a>
                <button class="btn btn-danger" type="submit">Supprimer le grade</button>
            </div>
        </form>
        <?php
    }
    drawer_end();
}

settings_page_end();
