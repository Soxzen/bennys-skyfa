<?php
/**
 * Réglages → Grades externes.
 *
 *   - Grades externes (permission settings.grades) : staff du serveur, développeur…
 *     Ils n'apparaissent ni dans l'effectif, ni dans la compta, ni dans les heures.
 *   - Comptes (permission settings.external) : attribuer ou retirer un grade
 *     externe à un compte Discord. Un compte à grade externe accède au site
 *     sans dossier d'inscription.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account     = Auth::requireAccess();
$canGrades   = Permissions::can('settings.grades');
$canAssign   = Permissions::can('settings.external');
if (!$canGrades && !$canAssign) {
    Permissions::require('settings.external');
}

$self = url('reglages/externes.php');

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
        if (in_array($action, ['create', 'update', 'reorder', 'delete', 'restore'], true) && !$canGrades) {
            throw new DomainException('Ton grade ne te permet pas de gérer les grades.');
        }
        if ($action === 'assign' && !$canAssign) {
            throw new DomainException('Ton grade ne te permet pas d\'attribuer les grades externes.');
        }

        switch ($action) {
            case 'create':
                $back = $self . '?nouveau=1';
                Organization::createGrade($account, Organization::gradeInput($_POST, true), true);
                flash('success', 'Grade externe « ' . trim((string) $_POST['name']) . ' » créé. Règle ses permissions avant de l\'attribuer.');
                break;

            case 'update':
                $back = $self . '?modifier=' . $id;
                $n = Organization::updateGrade($account, $id, Organization::gradeInput($_POST, true));
                flash('success', $n > 0 ? 'Grade externe enregistré.' : 'Aucun changement.');
                break;

            case 'reorder':
                Organization::reorderGrades($account, array_filter(explode(',', (string) ($_POST['order'] ?? ''))), true);
                flash('success', 'Ordre enregistré.');
                break;

            case 'delete':
                $back = $self . '?supprimer=' . $id;
                $name = Organization::deleteGrade($account, $id, (int) ($_POST['target_id'] ?? 0));
                flash('success', 'Grade externe « ' . $name . ' » supprimé. Il reste restaurable en bas de la page.');
                break;

            case 'restore':
                $name = Organization::restoreGrade($account, $id);
                flash('success', 'Grade externe « ' . $name . ' » restauré. Les comptes qui l\'avaient ne le récupèrent pas automatiquement.');
                break;

            case 'assign':
                $gradeId = (int) ($_POST['grade_id'] ?? 0);
                [$target, $grade] = Organization::setExternalGrade($account, (int) ($_POST['account_id'] ?? 0), $gradeId);
                $name = account_name($target);
                flash('success', $grade ? $name . ' a maintenant le grade externe « ' . $grade['name'] . ' ».' : 'Grade externe retiré à ' . $name . '.');
                redirect($self . '#comptes');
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
$grades  = Organization::grades(true);
$deleted = Organization::grades(true, true);
$old     = take_old();

$editGrade   = $canGrades && isset($_GET['modifier']) ? Organization::grade((int) $_GET['modifier']) : null;
$deleteGrade = $canGrades && isset($_GET['supprimer']) ? Organization::grade((int) $_GET['supprimer']) : null;
$creating    = $canGrades && isset($_GET['nouveau']);
if (($editGrade && (int) $editGrade['is_external'] === 0) || ($deleteGrade && (int) $deleteGrade['is_external'] === 0)) {
    redirect(url('reglages/grades.php') . '?' . http_build_query($_GET));
}

$accounts = $canAssign ? Organization::accounts() : [];
$withExternal = array_values(array_filter($accounts, fn ($a) => $a['external_grade_name'] !== null));

settings_page_start($account, 'Grades externes', 'externes');
?>
<div class="section-head">
    <div>
        <h1>Grades externes</h1>
        <p class="hint">Pour le staff du serveur et le développeur. Ils donnent accès au site sans dossier d'inscription, et n'apparaissent ni dans l'effectif, ni dans la compta, ni dans le tableau des heures.</p>
    </div>
    <?php if ($canGrades): ?><a class="btn btn-primary" href="<?= e($self) ?>?nouveau=1">Nouveau grade externe</a><?php endif; ?>
</div>

<?php if ($canGrades): ?>
    <?php render_reorder_form($self); ?>
    <div class="card card-flush">
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="col-handle"><span class="sr-only">Ordre</span></th>
                        <th>Grade externe</th>
                        <th class="num">Comptes</th>
                        <th class="col-actions"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody data-sortable>
                    <?php foreach ($grades as $g): ?>
                        <?php $gid = (int) $g['id']; $canCtrl = Organization::canControlGrade($account, $g); ?>
                        <tr data-id="<?= $gid ?>"<?= $canCtrl ? '' : ' data-locked' ?>>
                            <td class="col-handle"><?= sort_handle(!$canCtrl, $g['name']) ?></td>
                            <td><?= grade_chip($g['name'], $g['color']) ?><?php if (!$canCtrl): ?> <span class="hint-inline">ton grade</span><?php endif; ?></td>
                            <td class="num"><?= (int) $g['member_count'] ?></td>
                            <td class="col-actions">
                                <?php if (Organization::canEditGrade($account, $g)): ?><a class="btn btn-small" href="<?= e($self) ?>?modifier=<?= $gid ?>">Modifier</a><?php endif; ?>
                                <?php if (Permissions::can('settings.permissions')): ?>
                                    <a class="btn btn-small" href="<?= e(url('reglages/permissions.php')) ?>?grade=<?= $gid ?>">Permissions</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($grades === []): ?>
                        <tr><td colspan="4" class="hint">Aucun grade externe.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php if ($canAssign): ?>
    <h2 id="comptes" class="section-title">Comptes avec un grade externe</h2>
    <div class="card">
        <?php if ($withExternal === []): ?>
            <p class="hint">Aucun compte n'a de grade externe pour l'instant.</p>
        <?php else: ?>
            <ul class="account-list">
                <?php foreach ($withExternal as $a): ?>
                    <li>
                        <?= avatar_img($a['avatar_url'], 32) ?>
                        <div class="account-info">
                            <strong><?= e($a['display_name']) ?></strong>
                            <span class="hint-inline">@<?= e($a['discord_username']) ?><?= $a['character_name'] ? ' · personnage : ' . e($a['character_name']) : ' · sans personnage' ?></span>
                        </div>
                        <?= grade_chip($a['external_grade_name'], $a['external_grade_color']) ?>
                        <?php if ((int) $a['id'] !== (int) $account['id'] || (int) $account['is_superadmin'] === 1): ?>
                            <form method="post" action="<?= e($self) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="assign">
                                <input type="hidden" name="account_id" value="<?= (int) $a['id'] ?>">
                                <input type="hidden" name="grade_id" value="0">
                                <button class="btn btn-small" type="submit"<?= $a['character_name'] === null && (int) $a['is_superadmin'] !== 1 ? ' title="Sans personnage ni grade externe, ce compte n\'aura plus accès au site."' : '' ?>>Retirer</button>
                            </form>
                        <?php else: ?>
                            <span class="hint-inline">toi</span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($grades !== []): ?>
            <form class="form inline-form assign-form" method="post" action="<?= e($self) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="assign">
                <label>Compte Discord
                    <select name="account_id" required>
                        <option value="">— Choisir un compte —</option>
                        <?php foreach ($accounts as $a): ?>
                            <?php if ((int) $a['id'] === (int) $account['id'] && (int) $account['is_superadmin'] !== 1) { continue; } ?>
                            <option value="<?= (int) $a['id'] ?>">
                                <?= e($a['display_name']) ?> (@<?= e($a['discord_username']) ?>)<?= $a['character_name'] ? ' — ' . e($a['character_name']) : '' ?><?= $a['external_grade_name'] ? ' · ' . e($a['external_grade_name']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Grade externe
                    <select name="grade_id" required>
                        <?php foreach ($grades as $g): ?>
                            <option value="<?= (int) $g['id'] ?>"><?= e($g['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="btn btn-primary" type="submit">Attribuer</button>
            </form>
            <p class="hint">Seuls les comptes qui se sont déjà connectés au moins une fois au site apparaissent dans la liste.</p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php
if ($canGrades) {
    render_trash_section(
        'Grades externes supprimés',
        $self,
        array_map(fn ($g) => [(int) $g['id'], grade_chip($g['name'], $g['color']), $g['deleted_at']], $deleted)
    );
}

// -----------------------------------------------------------------------------
// Panneaux latéraux
// -----------------------------------------------------------------------------
if ($creating) {
    drawer_start('Nouveau grade externe', $self);
    render_grade_form($self, grade_form_with_old(null, $old['input']), $old['errors'], true, null, 'Créer le grade externe');
    echo '<p class="hint">Un nouveau grade externe n\'a aucune permission. Règle-les ensuite dans Permissions.</p>';
    drawer_end();
} elseif ($editGrade !== null) {
    drawer_start('Modifier le grade externe', $self, grade_chip($editGrade['name'], $editGrade['color']));
    if (Organization::canEditGrade($account, $editGrade)) {
        render_grade_form($self, grade_form_with_old($editGrade, $old['input']), $old['errors'], true, (int) $editGrade['id'], 'Enregistrer');
        render_drawer_danger($account, $editGrade, $self . '?supprimer=' . (int) $editGrade['id'], 'Supprimer ce grade externe…');
    } else {
        echo '<p>' . e(Organization::lockReason($account, $editGrade)) . '</p>';
    }
    drawer_end();
} elseif ($deleteGrade !== null) {
    $members = Organization::gradeMembers($deleteGrade);
    drawer_start('Supprimer le grade externe', $self, grade_chip($deleteGrade['name'], $deleteGrade['color']));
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
                <p>Aucun compte n'a ce grade. Il part dans les grades supprimés et reste restaurable.</p>
            <?php else: ?>
                <p><strong><?= count($members) ?> compte<?= count($members) > 1 ? 's ont' : ' a' ?> ce grade :</strong></p>
                <ul class="member-list">
                    <?php foreach ($members as $m): ?>
                        <li><?= avatar_img($m['avatar_url'], 24) ?> <?= e($m['display_name']) ?></li>
                    <?php endforeach; ?>
                </ul>
                <label>Que deviennent ces comptes ?
                    <select name="target_id">
                        <option value="0">Retirer le grade externe</option>
                        <?php foreach ($targets as $t): ?>
                            <option value="<?= (int) $t['id'] ?>">Passer en « <?= e($t['name']) ?> »</option>
                        <?php endforeach; ?>
                    </select>
                    <small>Un compte sans personnage actif ni grade externe n'a plus accès au site.</small>
                </label>
            <?php endif; ?>
            <div class="actions">
                <a class="btn" href="<?= e($self) ?>">Annuler</a>
                <button class="btn btn-danger" type="submit">Supprimer le grade externe</button>
            </div>
        </form>
        <?php
    }
    drawer_end();
}

settings_page_end();
