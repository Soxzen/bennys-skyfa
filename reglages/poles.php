<?php
/**
 * Réglages → Pôles (permission settings.poles).
 *
 * Un pôle regroupe des grades, donne des permissions par défaut aux nouveaux
 * grades, et répartit les salaires « direction » / « salariés » dans le
 * formulaire d'impôts (case « pôle de direction »).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('settings.poles');

$self = url('reglages/poles.php');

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
                Organization::createPole($account, Organization::poleInput($_POST), (int) ($_POST['copy_from'] ?? 0));
                flash('success', 'Pôle « ' . trim((string) $_POST['name']) . ' » créé.');
                break;

            case 'update':
                $back = $self . '?modifier=' . $id;
                $n = Organization::updatePole($account, $id, Organization::poleInput($_POST));
                flash('success', $n > 0 ? 'Pôle enregistré.' : 'Aucun changement.');
                break;

            case 'reorder':
                Organization::reorder('poles', array_filter(explode(',', (string) ($_POST['order'] ?? ''))));
                flash('success', 'Ordre des pôles enregistré.');
                break;

            case 'delete':
                $back = $self . '?supprimer=' . $id;
                $name = Organization::deletePole($account, $id, (int) ($_POST['target_id'] ?? 0));
                flash('success', 'Pôle « ' . $name . ' » supprimé. Il reste restaurable en bas de la page.');
                break;

            case 'restore':
                $name = Organization::restorePole($account, $id);
                flash('success', 'Pôle « ' . $name . ' » restauré, avec ses permissions par défaut. Ses anciens grades restent dans leur nouveau pôle.');
                break;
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
$poles   = Organization::poles();
$deleted = Organization::poles(true);
$grades  = Organization::grades(false);
$old     = take_old();

$byPole = [];
foreach ($grades as $g) {
    $byPole[(int) $g['pole_id']][] = $g;
}

$editPole   = isset($_GET['modifier']) ? Organization::pole((int) $_GET['modifier']) : null;
$deletePole = isset($_GET['supprimer']) ? Organization::pole((int) $_GET['supprimer']) : null;
$creating   = isset($_GET['nouveau']);

/** Formulaire de pôle. */
$poleForm = function (?array $pole) use ($self, $old, $poles): void {
    $v = [
        'name' => $pole['name'] ?? '',
        'color' => $pole['color'] ?? '#6b7280',
        'is_direction' => (string) ($pole['is_direction'] ?? '0'),
        'copy_from' => '',
    ];
    if ($old['input'] !== []) {
        $v['name'] = (string) ($old['input']['name'] ?? '');
        $v['color'] = (string) ($old['input']['color'] ?? $v['color']);
        $v['is_direction'] = !empty($old['input']['is_direction']) ? '1' : '0';
        $v['copy_from'] = (string) ($old['input']['copy_from'] ?? '');
    }
    $errors = $old['errors'];
    ?>
    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $pole ? 'update' : 'create' ?>">
        <?php if ($pole): ?><input type="hidden" name="id" value="<?= (int) $pole['id'] ?>"><?php endif; ?>
        <div class="grid-2">
            <label<?= error_class($errors, 'name') ?>>Nom
                <input type="text" name="name" maxlength="64" required value="<?= e($v['name']) ?>" autofocus>
                <?= field_error($errors, 'name') ?>
            </label>
            <label<?= error_class($errors, 'color') ?>>Couleur
                <span class="color-field"><input type="color" name="color" value="<?= e($v['color']) ?>"></span>
                <?= field_error($errors, 'color') ?>
            </label>
        </div>
        <label class="check">
            <input type="checkbox" name="is_direction" value="1"<?= $v['is_direction'] === '1' ? ' checked' : '' ?>>
            <span>Pôle de direction <small>Les salaires de ce pôle comptent dans « Salaires payés — direction » du formulaire d'impôts. Les autres pôles comptent dans « salariés ».</small></span>
        </label>
        <?php if (!$pole): ?>
            <label>Permissions par défaut
                <select name="copy_from">
                    <option value="0">Aucune (à régler ensuite)</option>
                    <?php foreach ($poles as $p): ?>
                        <option value="<?= (int) $p['id'] ?>"<?= $v['copy_from'] === (string) $p['id'] ? ' selected' : '' ?>>Copier celles du pôle <?= e($p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <small>Elles sont données aux nouveaux grades de ce pôle.</small>
            </label>
        <?php endif; ?>
        <div class="actions">
            <button class="btn btn-primary" type="submit"><?= $pole ? 'Enregistrer' : 'Créer le pôle' ?></button>
        </div>
    </form>
    <?php
};

settings_page_start($account, 'Pôles', 'poles');
?>
<div class="section-head">
    <div>
        <h1>Pôles</h1>
        <p class="hint">Un pôle range les grades, donne des permissions par défaut aux nouveaux grades et sert au formulaire d'impôts (direction / salariés).</p>
    </div>
    <a class="btn btn-primary" href="<?= e($self) ?>?nouveau=1">Nouveau pôle</a>
</div>

<?php render_reorder_form($self); ?>

<div class="card card-flush">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th class="col-handle"><span class="sr-only">Ordre</span></th>
                    <th>Pôle</th>
                    <th>Impôts</th>
                    <th>Grades</th>
                    <th class="col-actions"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody data-sortable>
                <?php foreach ($poles as $p): ?>
                    <?php $pid = (int) $p['id']; ?>
                    <tr data-id="<?= $pid ?>">
                        <td class="col-handle"><?= sort_handle(false, $p['name']) ?></td>
                        <td><?= grade_chip($p['name'], $p['color']) ?></td>
                        <td><?= (int) $p['is_direction'] === 1 ? '<span class="tag">Direction</span>' : '<span class="hint-inline">Salariés</span>' ?></td>
                        <td class="wrap">
                            <?php foreach ($byPole[$pid] ?? [] as $g): ?><?= grade_chip($g['name'], $g['color']) ?> <?php endforeach; ?>
                            <?php if (empty($byPole[$pid])): ?><span class="hint-inline">Aucun grade</span><?php endif; ?>
                        </td>
                        <td class="col-actions">
                            <a class="btn btn-small" href="<?= e($self) ?>?modifier=<?= $pid ?>">Modifier</a>
                            <?php if (Permissions::can('settings.permissions')): ?>
                                <a class="btn btn-small" href="<?= e(url('reglages/permissions.php')) ?>?pole=<?= $pid ?>">Permissions par défaut</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (!array_filter($poles, fn ($p) => (int) $p['is_direction'] === 1)): ?>
    <div class="notice">Aucun pôle n'est marqué « direction » : dans le formulaire d'impôts, tous les salaires compteront comme « salariés ».</div>
<?php endif; ?>

<?php
render_trash_section(
    'Pôles supprimés',
    $self,
    array_map(fn ($p) => [(int) $p['id'], grade_chip($p['name'], $p['color']), $p['deleted_at']], $deleted)
);

// -----------------------------------------------------------------------------
// Panneaux latéraux
// -----------------------------------------------------------------------------
if ($creating) {
    drawer_start('Nouveau pôle', $self);
    $poleForm(null);
    drawer_end();
} elseif ($editPole !== null) {
    drawer_start('Modifier le pôle', $self, grade_chip($editPole['name'], $editPole['color']));
    $poleForm($editPole);
    if (count($poles) > 1) {
        echo '<div class="drawer-danger"><a class="btn btn-small btn-ghost-danger" href="' . e($self) . '?supprimer=' . (int) $editPole['id'] . '">Supprimer ce pôle…</a><small class="hint">Il reste restaurable.</small></div>';
    }
    drawer_end();
} elseif ($deletePole !== null) {
    $pid = (int) $deletePole['id'];
    $poleGrades = $byPole[$pid] ?? [];
    drawer_start('Supprimer le pôle', $self, grade_chip($deletePole['name'], $deletePole['color']));
    ?>
    <form class="form" method="post" action="<?= e($self) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= $pid ?>">
        <?php if ($poleGrades === []): ?>
            <p>Ce pôle ne contient aucun grade. Il part dans les pôles supprimés et reste restaurable.</p>
        <?php else: ?>
            <p><strong><?= count($poleGrades) ?> grade<?= count($poleGrades) > 1 ? 's sont' : ' est' ?> dans ce pôle :</strong>
                <?php foreach ($poleGrades as $g): ?><?= grade_chip($g['name'], $g['color']) ?> <?php endforeach; ?></p>
            <label<?= error_class($old['errors'], 'target_id') ?>>Les déplacer vers le pôle
                <select name="target_id" required>
                    <option value="">— Choisir —</option>
                    <?php foreach ($poles as $p): ?>
                        <?php if ((int) $p['id'] === $pid) { continue; } ?>
                        <option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= field_error($old['errors'], 'target_id') ?>
                <small>Les permissions des grades ne changent pas. Pour leur donner celles du nouveau pôle, utilise « Appliquer aux grades du pôle » dans Permissions.</small>
            </label>
        <?php endif; ?>
        <div class="actions">
            <a class="btn" href="<?= e($self) ?>">Annuler</a>
            <button class="btn btn-danger" type="submit">Supprimer le pôle</button>
        </div>
    </form>
    <?php
    drawer_end();
}

settings_page_end();
