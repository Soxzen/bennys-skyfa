<?php
/**
 * Réglages → Permissions (permission settings.permissions).
 *
 *   ?grade=ID : tableau pages × actions du grade, avec une portée par permission
 *               (rien, soi-même, son pôle, tout ; ou rien / tout pour les permissions sans portée).
 *   ?pole=ID  : permissions par défaut du pôle (données aux nouveaux grades du pôle),
 *               avec « Appliquer aux grades du pôle » (&appliquer=1).
 *
 * Garde-fous : on ne règle que les grades sous le sien, et on ne donne jamais
 * une portée plus large que la sienne (voir Organization).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('settings.permissions');

$self = url('reglages/permissions.php');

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
    $input  = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];

    try {
        if ($action === 'save_grade') {
            $back = $self . '?grade=' . $id;
            $n = Organization::saveGradePermissions($account, $id, $input);
            flash('success', $n > 0 ? 'Permissions enregistrées (' . $n . ' changement' . ($n > 1 ? 's' : '') . ').' : 'Aucun changement.');
        } elseif ($action === 'save_pole') {
            $back = $self . '?pole=' . $id;
            $n = Organization::savePoleDefaults($account, $id, $input);
            flash('success', $n > 0 ? 'Permissions par défaut enregistrées (' . $n . ' changement' . ($n > 1 ? 's' : '') . '). Elles s\'appliquent aux prochains grades du pôle.' : 'Aucun changement.');
        } elseif ($action === 'apply_pole') {
            $back = $self . '?pole=' . $id;
            $ids  = is_array($_POST['grade_ids'] ?? null) ? $_POST['grade_ids'] : [];
            if ($ids === []) {
                throw new DomainException('Coche au moins un grade.');
            }
            $done = Organization::applyPoleDefaults($account, $id, $ids);
            flash('success', $done ? 'Permissions par défaut appliquées à : ' . implode(', ', $done) . '.' : 'Ces grades avaient déjà les permissions par défaut.');
        } else {
            $back = $self;
        }
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
    }
    redirect($back);
}

// -----------------------------------------------------------------------------
// Cible affichée
// -----------------------------------------------------------------------------
// Le sélecteur envoie target=grade:ID ou target=pole:ID : on redirige vers l'URL propre.
if (isset($_GET['target'])) {
    [$kind, $tid] = array_pad(explode(':', (string) $_GET['target'], 2), 2, '0');
    redirect($self . '?' . ($kind === 'pole' ? 'pole' : 'grade') . '=' . (int) $tid);
}

$internal = Organization::grades(false);
$external = Organization::grades(true);
$poles    = Organization::poles();
$catalog  = Organization::catalog();

$grade = isset($_GET['grade']) ? Organization::grade((int) $_GET['grade']) : null;
$pole  = isset($_GET['pole']) ? Organization::pole((int) $_GET['pole']) : null;
if ($grade === null && $pole === null) {
    // Par défaut : le premier grade que l'on peut régler, sinon le premier grade.
    foreach (array_merge($internal, $external) as $g) {
        if (Organization::canControlGrade($account, $g)) {
            $grade = $g;
            break;
        }
    }
    $grade ??= $internal[0] ?? null;
}

if ($grade !== null) {
    $targetKey = 'grade:' . $grade['id'];
    $current   = Organization::gradePermissions((int) $grade['id']);
    $locked    = !Organization::canControlGrade($account, $grade);
    $lockText  = $locked ? Organization::lockReason($account, $grade) : '';
    $saveAction = 'save_grade';
    $targetId  = (int) $grade['id'];
} elseif ($pole !== null) {
    $targetKey = 'pole:' . $pole['id'];
    $current   = Organization::poleDefaults((int) $pole['id']);
    $locked    = false;
    $lockText  = '';
    $saveAction = 'save_pole';
    $targetId  = (int) $pole['id'];
} else {
    render_message('Aucun grade', 'Crée d\'abord un grade dans les réglages.', 200, url('reglages/grades.php'), 'Aller aux grades');
}

$isSuper = Organization::isSuperAdmin($account);

// Modèles pour « Copier depuis » (lus par settings.js).
$presets = ['none' => []];
foreach (Organization::allGradePermissions() as $gid => $map) {
    $presets['grade:' . $gid] = $map;
}
foreach (Organization::allPoleDefaults() as $pid => $map) {
    $presets['pole:' . $pid] = $map;
}

$applyPreview = ($pole !== null && isset($_GET['appliquer'])) ? Organization::previewPoleDefaults($account, (int) $pole['id']) : null;

settings_page_start($account, 'Permissions', 'permissions');
?>
<div class="section-head">
    <div>
        <h1>Permissions</h1>
        <p class="hint">Chaque permission a une portée : <strong>Rien</strong>, <strong>Soi-même</strong> (ses propres données), <strong>Son pôle</strong> (les personnes de son pôle) ou <strong>Tout</strong>. Les permissions sans portée sont simplement oui (Tout) ou non (Rien).</p>
    </div>
</div>

<form class="card target-picker" method="get" action="<?= e($self) ?>" data-target-picker>
    <label for="target">Régler
        <select id="target" name="target" data-autosubmit>
            <optgroup label="Grades">
                <?php foreach ($internal as $g): ?>
                    <option value="grade:<?= (int) $g['id'] ?>"<?= $targetKey === 'grade:' . $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?><?= Organization::canControlGrade($account, $g) ? '' : ' 🔒' ?></option>
                <?php endforeach; ?>
            </optgroup>
            <?php if ($external): ?>
                <optgroup label="Grades externes">
                    <?php foreach ($external as $g): ?>
                        <option value="grade:<?= (int) $g['id'] ?>"<?= $targetKey === 'grade:' . $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?><?= Organization::canControlGrade($account, $g) ? '' : ' 🔒' ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
            <optgroup label="Permissions par défaut des pôles">
                <?php foreach ($poles as $p): ?>
                    <option value="pole:<?= (int) $p['id'] ?>"<?= $targetKey === 'pole:' . $p['id'] ? ' selected' : '' ?>>Pôle <?= e($p['name']) ?></option>
                <?php endforeach; ?>
            </optgroup>
        </select>
    </label>
    <noscript><button class="btn" type="submit">Afficher</button></noscript>
</form>

<form class="perm-form" method="post" action="<?= e($self) ?>" data-perm-form data-presets="<?= e(json_encode($presets, JSON_UNESCAPED_UNICODE)) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="<?= $saveAction ?>">
    <input type="hidden" name="id" value="<?= $targetId ?>">

    <div class="card perm-head">
        <div>
            <?php if ($grade !== null): ?>
                <h2><?= grade_chip($grade['name'], $grade['color']) ?></h2>
                <p class="hint">
                    <?php if ((int) $grade['is_external'] === 1): ?>Grade externe.<?php else: ?>Pôle <?= e((string) $grade['pole_name']) ?> · position <?= (int) $grade['position'] ?> dans la hiérarchie.<?php endif; ?>
                </p>
            <?php else: ?>
                <h2>Pôle <?= grade_chip($pole['name'], $pole['color']) ?> · permissions par défaut</h2>
                <p class="hint">Données aux nouveaux grades créés dans ce pôle. Les grades existants ne changent pas, sauf si tu les appliques.</p>
            <?php endif; ?>
        </div>
        <?php if (!$locked): ?>
            <div class="perm-tools">
                <label>Copier depuis
                    <select data-preset-select>
                        <option value="">— Choisir —</option>
                        <?php if ($grade !== null && (int) $grade['is_external'] === 0 && $grade['pole_id']): ?>
                            <option value="pole:<?= (int) $grade['pole_id'] ?>">Défauts du pôle <?= e((string) $grade['pole_name']) ?></option>
                        <?php endif; ?>
                        <?php foreach (array_merge($internal, $external) as $g): ?>
                            <?php if ('grade:' . $g['id'] === $targetKey) { continue; } ?>
                            <option value="grade:<?= (int) $g['id'] ?>">Grade <?= e($g['name']) ?></option>
                        <?php endforeach; ?>
                        <?php foreach ($poles as $p): ?>
                            <?php if ('pole:' . $p['id'] === $targetKey) { continue; } ?>
                            <option value="pole:<?= (int) $p['id'] ?>">Défauts du pôle <?= e($p['name']) ?></option>
                        <?php endforeach; ?>
                        <option value="none">Tout à « Rien »</option>
                    </select>
                </label>
                <?php if ($pole !== null): ?>
                    <a class="btn btn-small" href="<?= e($self) ?>?pole=<?= (int) $pole['id'] ?>&amp;appliquer=1">Appliquer aux grades du pôle…</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($locked): ?>
        <div class="notice"><?= e($lockText) ?> Tu peux consulter ses permissions, pas les modifier.</div>
    <?php elseif (!$isSuper): ?>
        <p class="hint">Les portées plus larges que les tiennes sont grisées : on ne donne pas plus que ce qu'on a.</p>
    <?php endif; ?>

    <?php foreach ($catalog as $page => $perms): ?>
        <section class="card card-flush perm-group">
            <h3><?= e(Organization::PAGE_LABELS[$page] ?? ucfirst($page)) ?></h3>
            <table class="table perm-table">
                <tbody>
                    <?php foreach ($perms as $perm): ?>
                        <?php
                        $key     = $perm['permission_key'];
                        $value   = $current[$key] ?? 'none';
                        $allowed = Organization::allowedScopes($perm);
                        $ownRank = $isSuper ? 3 : Permissions::rank(Permissions::scope($key));
                        ?>
                        <tr data-perm-row data-initial="<?= e($value) ?>">
                            <th scope="row">
                                <?= e($perm['label']) ?>
                                <code class="perm-key"><?= e($key) ?></code>
                            </th>
                            <td>
                                <div class="segmented segmented-scope" role="radiogroup" aria-label="<?= e($perm['label']) ?>">
                                    <?php foreach ($allowed as $scope): ?>
                                        <?php
                                        $disabled = $locked || (Permissions::rank($scope) > $ownRank && $scope !== $value);
                                        $label = count($allowed) === 2 ? ($scope === 'all' ? 'Oui' : 'Non') : Organization::SCOPE_LABELS[$scope];
                                        ?>
                                        <label class="scope-<?= $scope ?>">
                                            <input type="radio" name="perm[<?= e($key) ?>]" value="<?= $scope ?>"<?= $scope === $value ? ' checked' : '' ?><?= $disabled ? ' disabled' : '' ?>>
                                            <span><?= e($label) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php endforeach; ?>

    <?php if (!$locked): ?>
        <div class="save-bar" data-save-bar>
            <span data-change-count>Aucun changement</span>
            <a class="btn btn-small" href="<?= e($self . '?' . ($grade !== null ? 'grade=' . $targetId : 'pole=' . $targetId)) ?>">Annuler</a>
            <button class="btn btn-primary" type="submit">Enregistrer</button>
        </div>
    <?php endif; ?>
</form>

<details class="card overview">
    <summary><strong>Vue d'ensemble</strong> <span class="hint-inline">toutes les permissions de tous les grades</span></summary>
    <div class="table-wrap">
        <?php $all = Organization::allGradePermissions(); $short = ['none' => '·', 'self' => 'S', 'pole' => 'P', 'all' => 'T']; ?>
        <table class="table overview-table">
            <thead>
                <tr>
                    <th>Permission</th>
                    <?php foreach (array_merge($internal, $external) as $g): ?>
                        <th class="vertical" title="<?= e($g['name']) ?>"><span><?= color_dot($g['color']) . e($g['name']) ?></span></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($catalog as $page => $perms): ?>
                    <tr class="overview-page"><th colspan="<?= 1 + count($internal) + count($external) ?>"><?= e(Organization::PAGE_LABELS[$page] ?? $page) ?></th></tr>
                    <?php foreach ($perms as $perm): ?>
                        <tr>
                            <td><?= e($perm['label']) ?></td>
                            <?php foreach (array_merge($internal, $external) as $g): ?>
                                <?php $s = $all[(int) $g['id']][$perm['permission_key']] ?? 'none'; ?>
                                <td class="ov ov-<?= $s ?>" title="<?= e($g['name'] . ' : ' . Organization::SCOPE_LABELS[$s]) ?>"><?= $short[$s] ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <p class="hint">T = tout · P = son pôle · S = soi-même · « · » = rien. Le super-administrateur a toujours tout.</p>
</details>

<?php
if ($applyPreview !== null) {
    $closeUrl = $self . '?pole=' . (int) $pole['id'];
    drawer_start('Appliquer aux grades du pôle', $closeUrl, 'Pôle ' . e($pole['name']));
    ?>
    <p>Les grades cochés reçoivent exactement les permissions par défaut du pôle. Leurs réglages actuels sont remplacés (le changement est noté dans le journal).</p>
    <?php if ($applyPreview === []): ?>
        <p class="hint">Ce pôle ne contient aucun grade.</p>
    <?php else: ?>
        <form class="form" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="apply_pole">
            <input type="hidden" name="id" value="<?= (int) $pole['id'] ?>">
            <ul class="apply-list">
                <?php foreach ($applyPreview as $g): ?>
                    <li>
                        <label class="check">
                            <input type="checkbox" name="grade_ids[]" value="<?= (int) $g['id'] ?>"<?= $g['allowed'] && $g['loss'] === 0 && $g['gain'] > 0 ? ' checked' : '' ?><?= $g['allowed'] ? '' : ' disabled' ?>>
                            <span>
                                <?= grade_chip($g['name'], $g['color']) ?>
                                <?php if (!$g['allowed']): ?>
                                    <small>Tu ne peux pas régler ce grade.</small>
                                <?php elseif ($g['gain'] === 0 && $g['loss'] === 0): ?>
                                    <small>Déjà identique aux défauts.</small>
                                <?php else: ?>
                                    <small>
                                        <?php if ($g['gain'] > 0): ?><span class="text-success">+<?= $g['gain'] ?> droit<?= $g['gain'] > 1 ? 's' : '' ?> ajouté<?= $g['gain'] > 1 ? 's' : '' ?> ou élargi<?= $g['gain'] > 1 ? 's' : '' ?></span><?php endif; ?>
                                        <?php if ($g['gain'] > 0 && $g['loss'] > 0): ?> · <?php endif; ?>
                                        <?php if ($g['loss'] > 0): ?><span class="text-danger">−<?= $g['loss'] ?> droit<?= $g['loss'] > 1 ? 's' : '' ?> retiré<?= $g['loss'] > 1 ? 's' : '' ?> ou réduit<?= $g['loss'] > 1 ? 's' : '' ?></span><?php endif; ?>
                                    </small>
                                <?php endif; ?>
                            </span>
                        </label>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="hint">Les grades qui perdraient des droits ne sont pas cochés d'office (ex. Patron et Co-Patron, qui ont tout).</p>
            <div class="actions">
                <a class="btn" href="<?= e($closeUrl) ?>">Annuler</a>
                <button class="btn btn-primary" type="submit">Appliquer</button>
            </div>
        </form>
    <?php endif; ?>
    <?php
    drawer_end();
}

settings_page_end();
