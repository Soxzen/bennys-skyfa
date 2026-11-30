<?php
/**
 * Réglages → Niveaux de plafond (permission settings.levels).
 *
 * Indépendants des pôles. Le tableau des paliers de plafond (page Compta)
 * aura une colonne par niveau : en ajouter un ne demande aucun code.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('settings.levels');

$self = url('reglages/niveaux.php');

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
                Organization::createLevel($account, Organization::levelInput($_POST));
                flash('success', 'Niveau « ' . trim((string) $_POST['name']) . ' » créé. Il aura sa colonne dans les paliers de plafond.');
                break;

            case 'update':
                $back = $self . '?modifier=' . $id;
                $n = Organization::updateLevel($account, $id, Organization::levelInput($_POST));
                flash('success', $n > 0 ? 'Niveau renommé.' : 'Aucun changement.');
                break;

            case 'reorder':
                Organization::reorder('salary_levels', array_filter(explode(',', (string) ($_POST['order'] ?? ''))));
                flash('success', 'Ordre des niveaux enregistré.');
                break;

            case 'delete':
                $back = $self . '?supprimer=' . $id;
                $name = Organization::deleteLevel($account, $id, (int) ($_POST['target_id'] ?? 0));
                flash('success', 'Niveau « ' . $name . ' » supprimé. Il reste restaurable en bas de la page.');
                break;

            case 'grade_levels':
                $wanted = [];
                foreach ((array) ($_POST['level'] ?? []) as $gid => $lid) {
                    $wanted[(int) $gid] = (int) $lid;
                }
                $n = Organization::setGradeLevels($account, $wanted);
                flash('success', $n > 0 ? $n . ' grade' . ($n > 1 ? 's' : '') . ' déplacé' . ($n > 1 ? 's' : '') . ' de niveau. Les semaines déjà clôturées gardent les niveaux de l\'époque.' : 'Aucun changement.');
                break;

            case 'restore':
                $name = Organization::restoreLevel($account, $id);
                flash('success', 'Niveau « ' . $name . ' » restauré, avec ses plafonds.');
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
$levels  = Organization::levels();
$deleted = Organization::levels(true);
$grades  = Organization::grades(false);
$old     = take_old();

$byLevel = [];
foreach ($grades as $g) {
    $byLevel[(int) $g['salary_level_id']][] = $g;
}

$editLevel   = isset($_GET['modifier']) ? Organization::level((int) $_GET['modifier']) : null;
$deleteLevel = isset($_GET['supprimer']) ? Organization::level((int) $_GET['supprimer']) : null;
$creating    = isset($_GET['nouveau']);

$levelForm = function (?array $level) use ($self, $old): void {
    $name = $old['input'] !== [] ? (string) ($old['input']['name'] ?? '') : (string) ($level['name'] ?? '');
    ?>
    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $level ? 'update' : 'create' ?>">
        <?php if ($level): ?><input type="hidden" name="id" value="<?= (int) $level['id'] ?>"><?php endif; ?>
        <label<?= error_class($old['errors'], 'name') ?>>Nom
            <input type="text" name="name" maxlength="64" required value="<?= e($name) ?>" autofocus>
            <?= field_error($old['errors'], 'name') ?>
        </label>
        <div class="actions">
            <button class="btn btn-primary" type="submit"><?= $level ? 'Enregistrer' : 'Créer le niveau' ?></button>
        </div>
    </form>
    <?php
};

settings_page_start($account, 'Niveaux de plafond', 'niveaux');
?>
<div class="section-head">
    <div>
        <h1>Niveaux de plafond</h1>
        <p class="hint">Chaque grade a un niveau, qui fixe son plafond de salaire selon le palier de la semaine. Indépendants des pôles : un Manager de la direction peut être plafonné comme « Employés ». Les montants se règlent dans les paliers de plafond (page Compta), une colonne par niveau.</p>
    </div>
    <a class="btn btn-primary" href="<?= e($self) ?>?nouveau=1">Nouveau niveau</a>
</div>

<?php render_reorder_form($self); ?>

<div class="card card-flush">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th class="col-handle"><span class="sr-only">Ordre</span></th>
                    <th>Niveau</th>
                    <th>Grades plafonnés à ce niveau</th>
                    <th class="col-actions"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody data-sortable>
                <?php foreach ($levels as $l): ?>
                    <?php $lid = (int) $l['id']; ?>
                    <tr data-id="<?= $lid ?>">
                        <td class="col-handle"><?= sort_handle(false, $l['name']) ?></td>
                        <td><strong><?= e($l['name']) ?></strong></td>
                        <td class="wrap">
                            <?php foreach ($byLevel[$lid] ?? [] as $g): ?><?= grade_chip($g['name'], $g['color']) ?> <?php endforeach; ?>
                            <?php if (empty($byLevel[$lid])): ?><span class="hint-inline">Aucun grade</span><?php endif; ?>
                        </td>
                        <td class="col-actions">
                            <a class="btn btn-small" href="<?= e($self) ?>?modifier=<?= $lid ?>">Renommer</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<h2 class="section-title">Niveau de chaque grade</h2>
<p class="hint">Choisis dans quel niveau de plafond est rangé chaque grade, puis enregistre. Tu ne peux changer que les grades sous le tien.</p>
<form class="form" method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="grade_levels">
    <div class="card card-flush">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Grade</th><th>Niveau de plafond</th></tr></thead>
                <tbody>
                    <?php foreach ($grades as $g): ?>
                        <?php $locked = !Organization::canControlGrade($account, $g); ?>
                        <tr>
                            <td><?= grade_chip($g['name'], $g['color']) ?></td>
                            <td>
                                <select name="level[<?= (int) $g['id'] ?>]"<?= $locked ? ' disabled title="' . e(Organization::lockReason($account, $g)) . '"' : '' ?>>
                                    <?php foreach ($levels as $l): ?>
                                        <option value="<?= (int) $l['id'] ?>"<?= (int) $l['id'] === (int) $g['salary_level_id'] ? ' selected' : '' ?>><?= e($l['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if ($locked): ?><span class="hint-inline">verrouillé</span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="actions"><button class="btn btn-primary" type="submit">Enregistrer les niveaux</button></div>
</form>

<?php
render_trash_section(
    'Niveaux supprimés',
    $self,
    array_map(fn ($l) => [(int) $l['id'], '<strong>' . e($l['name']) . '</strong>', $l['deleted_at']], $deleted),
    'Les plafonds déjà saisis pour un niveau sont conservés et reviennent avec lui.'
);

if ($creating) {
    drawer_start('Nouveau niveau de plafond', $self);
    $levelForm(null);
    drawer_end();
} elseif ($editLevel !== null) {
    drawer_start('Renommer le niveau', $self);
    $levelForm($editLevel);
    if (count($levels) > 1) {
        echo '<div class="drawer-danger"><a class="btn btn-small btn-ghost-danger" href="' . e($self) . '?supprimer=' . (int) $editLevel['id'] . '">Supprimer ce niveau…</a><small class="hint">Il reste restaurable.</small></div>';
    }
    drawer_end();
} elseif ($deleteLevel !== null) {
    $lid = (int) $deleteLevel['id'];
    $levelGrades = $byLevel[$lid] ?? [];
    drawer_start('Supprimer le niveau', $self, e($deleteLevel['name']));
    ?>
    <form class="form" method="post" action="<?= e($self) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="id" value="<?= $lid ?>">
        <?php if ($levelGrades === []): ?>
            <p>Aucun grade n'utilise ce niveau. Sa colonne disparaît des paliers de plafond ; il reste restaurable.</p>
        <?php else: ?>
            <p><strong><?= count($levelGrades) ?> grade<?= count($levelGrades) > 1 ? 's utilisent' : ' utilise' ?> ce niveau :</strong>
                <?php foreach ($levelGrades as $g): ?><?= grade_chip($g['name'], $g['color']) ?> <?php endforeach; ?></p>
            <label<?= error_class($old['errors'], 'target_id') ?>>Les plafonner désormais au niveau
                <select name="target_id" required>
                    <option value="">— Choisir —</option>
                    <?php foreach ($levels as $l): ?>
                        <?php if ((int) $l['id'] === $lid) { continue; } ?>
                        <option value="<?= (int) $l['id'] ?>"><?= e($l['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= field_error($old['errors'], 'target_id') ?>
            </label>
        <?php endif; ?>
        <div class="actions">
            <a class="btn" href="<?= e($self) ?>">Annuler</a>
            <button class="btn btn-danger" type="submit">Supprimer le niveau</button>
        </div>
    </form>
    <?php
    drawer_end();
}

settings_page_end();
