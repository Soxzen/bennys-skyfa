<?php
/**
 * Réglages → Corbeille (trash.view pour voir, trash.restore pour restaurer).
 *
 * Rien n'est réellement supprimé : tout ce qui a été mis à la corbeille
 * (pointages, avertissements, félicitations, absences, contrats, dépenses,
 * paliers, grades, pôles, niveaux, créneaux, zones, types d'avertissement…)
 * se restaure d'un bouton. Les dossiers d'inscription refusés peuvent être
 * remis en attente.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('trash.view');

$self = url('reglages/corbeille.php');
$q    = trim((string) ($_GET['q'] ?? ''));
$back = $self . ($q !== '' ? '?q=' . rawurlencode($q) : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($back);
    }
    try {
        flash('success', Trash::restore($account, (string) ($_POST['source'] ?? ''), (int) ($_POST['id'] ?? 0)));
    } catch (DomainException $e) {
        flash('error', 'Restauration impossible : ' . $e->getMessage());
    }
    redirect($back);
}

$contents   = Trash::contents($q);
$canRestore = Permissions::can('trash.restore');

settings_page_start($account, 'Corbeille', 'corbeille');
?>
<div class="section-head">
    <div>
        <h1>Corbeille</h1>
        <p class="hint">Rien n'est réellement supprimé. <?= $canRestore ? 'Restaurer remet l\'élément à sa place, avec les mêmes contrôles qu\'au quotidien (semaine clôturée, pointages qui se chevauchent…).' : 'La restauration demande la permission « Restaurer depuis la corbeille ».' ?></p>
    </div>
    <?php if (Permissions::can('log.view')): ?><a class="btn" href="<?= e(url('reglages/journal.php')) ?>">Journal d'activité</a><?php endif; ?>
</div>

<form class="form log-filters" method="get" action="<?= e($self) ?>" role="search">
    <label>Rechercher
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Nom, libellé, motif…">
    </label>
    <div class="actions">
        <button class="btn btn-primary" type="submit">Filtrer</button>
        <?php if ($q !== ''): ?><a class="btn" href="<?= e($self) ?>">Effacer</a><?php endif; ?>
    </div>
</form>

<?php if ($contents === []): ?>
    <section class="card"><p class="hint"><?= $q !== '' ? 'Rien ne correspond dans la corbeille.' : 'La corbeille est vide.' ?></p></section>
<?php endif; ?>

<?php foreach ($contents as $source => [$title, $rows]): ?>
    <section class="card trash-block" id="<?= e($source) ?>">
        <h2><?= e($title) ?> <span class="hint-inline"><?= count($rows) ?></span></h2>
        <ul class="trash-list">
            <?php foreach ($rows as $r): ?>
                <li>
                    <span>
                        <strong><?= e($r['name']) ?></strong>
                        <?php if ($r['detail'] !== ''): ?><span class="hint-inline"><?= e($r['detail']) ?></span><?php endif; ?>
                        <span class="hint-inline">· <?= $source === 'refused' ? 'refusé le ' : 'supprimé le ' ?><?= e(fmt_datetime($r['deleted_at'])) ?></span>
                    </span>
                    <?php if ($canRestore): ?>
                        <form method="post" action="<?= e($back) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="source" value="<?= e($source) ?>">
                            <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                            <button class="btn btn-small" type="submit"><?= $source === 'refused' ? 'Remettre en attente' : 'Restaurer' ?></button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endforeach; ?>
<?php
settings_page_end();
