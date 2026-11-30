<?php
/**
 * Réglages → Journal d'activité (log.view pour voir, log.undo pour annuler).
 *
 *   - Chaque action du site : qui, quand, quoi, valeur avant et après, motif.
 *   - Filtres : texte, famille d'actions, auteur, période, état.
 *   - ?ligne=ID : détail dans un panneau latéral, avec l'aperçu de ce que
 *     l'annulation va changer (effets en cascade compris) et le bouton pour
 *     confirmer.
 *   - POST action=undo : annule la ligne. Sert aussi au bouton « Annuler » des
 *     messages « Action faite » : l'auteur d'une petite action peut l'annuler
 *     lui-même pendant quelques minutes, même sans log.undo.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
$self    = url('reglages/journal.php');

// -----------------------------------------------------------------------------
// Annulation
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id   = (int) ($_POST['id'] ?? 0);
    $back = (string) ($_POST['back'] ?? '');
    // Retour uniquement vers une page du site.
    $base = parse_url(url(''), PHP_URL_PATH) ?: '/';
    if (str_starts_with($back, url(''))) {
        $back = $base . substr($back, strlen(url('')));
    }
    if ($back === '' || !str_starts_with($back, $base) || str_contains($back, '//') || preg_match('/[\r\n]/', $back)) {
        $back = $self . '?ligne=' . $id;
    }
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($back);
    }
    try {
        if (($_POST['action'] ?? '') !== 'undo') {
            throw new DomainException('Action inconnue.');
        }
        flash('success', Undo::apply($account, $id, (string) ($_POST['note'] ?? '')));
    } catch (DomainException $e) {
        flash('error', 'Annulation impossible : ' . $e->getMessage());
    }
    redirect($back);
}

Permissions::require('log.view');

// -----------------------------------------------------------------------------
// Filtres
// -----------------------------------------------------------------------------
$f = [
    'q'      => trim((string) ($_GET['q'] ?? '')),
    'family' => (string) ($_GET['famille'] ?? ''),
    'author' => (string) ($_GET['auteur'] ?? ''),
    'from'   => (string) ($_GET['du'] ?? ''),
    'to'     => (string) ($_GET['au'] ?? ''),
    'state'  => (string) ($_GET['etat'] ?? ''),
];
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;
[$rows, $total] = Undo::search($f, $page, $perPage);
$pages = max(1, (int) ceil($total / $perPage));

$query = array_filter([
    'q' => $f['q'], 'famille' => $f['family'], 'auteur' => $f['author'],
    'du' => $f['from'], 'au' => $f['to'], 'etat' => $f['state'],
], fn ($v) => $v !== '');
$listUrl = fn (array $extra = []) => $self . (($q = http_build_query($query + $extra)) !== '' ? '?' . $q : '');

$detailId = (int) ($_GET['ligne'] ?? 0);
$detail   = $detailId > 0 ? Undo::entry($detailId) : null;
$drawerFlashes = $detail !== null ? take_flashes() : [];
$canUndoAny = Permissions::can('log.undo');

/** Tableau avant / après d'une ligne. */
function journal_diff(array $row): string
{
    $before = is_array($row['before']) ? $row['before'] : [];
    $after  = is_array($row['after']) ? $row['after'] : [];
    $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
    if ($keys === []) {
        return '<p class="hint">Aucune valeur enregistrée pour cette action.</p>';
    }
    $table = (string) ($row['entity_type'] ?? '');
    $html = '<div class="table-wrap"><table class="table log-diff"><thead><tr><th>Champ</th><th>Avant</th><th>Après</th></tr></thead><tbody>';
    foreach ($keys as $k) {
        $b = array_key_exists($k, $before) ? Undo::show($table, (string) $k, $before[$k]) : '';
        $a = array_key_exists($k, $after) ? Undo::show($table, (string) $k, $after[$k]) : '';
        $html .= '<tr><th>' . e(Undo::label((string) $k)) . '</th><td class="wrap">' . e($b) . '</td><td class="wrap">' . e($a) . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

render_header('Journal d\'activité · Réglages', ['theme' => $account['theme']]);
render_topbar($account, 'settings');
?>
<main class="page page-wide settings-layout">
    <nav class="settings-nav" aria-label="Réglages">
        <a class="settings-nav-title" href="<?= e(url('reglages/')) ?>">Réglages</a>
        <?php foreach (settings_sections() as $sid => [$label, $path]): ?>
            <a href="<?= e(url($path)) ?>"<?= $sid === 'journal' ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <div class="settings-main">
        <div class="section-head">
            <div>
                <h1>Journal d'activité</h1>
                <p class="hint">Chaque action est enregistrée avec son auteur, l'heure, la valeur avant et après. <?= $canUndoAny ? 'Ouvre une ligne pour voir ce que l\'annulation va changer, puis confirme.' : 'L\'annulation demande la permission « Annuler depuis le journal ».' ?></p>
            </div>
            <?php if (Permissions::can('trash.view')): ?><a class="btn" href="<?= e(url('reglages/corbeille.php')) ?>">Corbeille</a><?php endif; ?>
        </div>

        <form class="form log-filters" method="get" action="<?= e($self) ?>" role="search">
            <label>Rechercher
                <input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Nom, montant, motif…">
            </label>
            <label>Type d'action
                <select name="famille">
                    <option value="">Toutes</option>
                    <?php foreach (Undo::FAMILIES as $key => $label): ?>
                        <option value="<?= e($key) ?>"<?= $f['family'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Auteur
                <select name="auteur">
                    <option value="">Tous</option>
                    <option value="site"<?= $f['author'] === 'site' ? ' selected' : '' ?>>Le site (automatique)</option>
                    <?php foreach (Undo::authors() as $au): ?>
                        <option value="<?= (int) $au['id'] ?>"<?= $f['author'] === (string) $au['id'] ? ' selected' : '' ?>><?= e($au['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Du <input type="date" name="du" value="<?= e($f['from']) ?>"></label>
            <label>Au <input type="date" name="au" value="<?= e($f['to']) ?>"></label>
            <label>État
                <select name="etat">
                    <option value="">Tout</option>
                    <option value="active"<?= $f['state'] === 'active' ? ' selected' : '' ?>>Non annulées</option>
                    <option value="undone"<?= $f['state'] === 'undone' ? ' selected' : '' ?>>Annulées</option>
                </select>
            </label>
            <div class="actions">
                <button class="btn btn-primary" type="submit">Filtrer</button>
                <?php if ($query !== []): ?><a class="btn" href="<?= e($self) ?>">Effacer</a><?php endif; ?>
            </div>
        </form>

        <?php if ($rows === []): ?>
            <p class="hint">Aucune action ne correspond.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table log-table">
                    <thead><tr><th>Quand</th><th>Qui</th><th>Action</th><th></th></tr></thead>
                    <tbody>
                        <?php foreach ($rows as $r): ?>
                            <?php $undone = $r['undone_at'] !== null; ?>
                            <tr class="<?= $undone ? 'is-undone' : '' ?>">
                                <td class="nowrap"><?= e(fmt_datetime($r['created_at'])) ?></td>
                                <td class="nowrap">
                                    <?php if ($r['account_id'] !== null): ?>
                                        <?= avatar_img($r['avatar_url'], 22) ?> <?= e($r['author_name'] ?? '?') ?>
                                    <?php else: ?>
                                        <span class="hint-inline">Le site</span>
                                    <?php endif; ?>
                                </td>
                                <td class="wrap">
                                    <?= e($r['summary'] ?? $r['action']) ?>
                                    <?php if ($r['reason']): ?><div class="hint">Motif : <?= e($r['reason']) ?></div><?php endif; ?>
                                    <?php if ($undone): ?><div class="hint"><span class="tag">Annulée</span> le <?= e(fmt_datetime($r['undone_at'])) ?><?= $r['undone_by_name'] ? ' par ' . e($r['undone_by_name']) : '' ?></div><?php endif; ?>
                                    <?php if ($r['undo_of_id'] !== null): ?><div class="hint"><a href="<?= e($listUrl(['ligne' => (int) $r['undo_of_id'], 'page' => $page])) ?>">Voir l'action annulée</a></div><?php endif; ?>
                                </td>
                                <td class="num"><a class="btn btn-small" href="<?= e($listUrl(['ligne' => (int) $r['id'], 'page' => $page])) ?>"><?= !$undone && $canUndoAny ? 'Détail · Annuler' : 'Détail' ?></a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pages > 1): ?>
                <nav class="pager" aria-label="Pages">
                    <?php if ($page > 1): ?><a class="btn btn-small" href="<?= e($listUrl(['page' => $page - 1])) ?>">← Plus récentes</a><?php endif; ?>
                    <span class="hint-inline">Page <?= $page ?> / <?= $pages ?> · <?= $total ?> actions</span>
                    <?php if ($page < $pages): ?><a class="btn btn-small" href="<?= e($listUrl(['page' => $page + 1])) ?>">Plus anciennes →</a><?php endif; ?>
                </nav>
            <?php else: ?>
                <p class="hint"><?= $total ?> action<?= $total > 1 ? 's' : '' ?>.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>
<?php
// -----------------------------------------------------------------------------
// Détail d'une ligne + aperçu de l'annulation
// -----------------------------------------------------------------------------
if ($detail !== null) {
    $closeUrl = $listUrl(['page' => $page]);
    $who = $detail['account_id'] !== null ? e($detail['author_name'] ?? '?') : 'le site (automatique)';
    drawer_start($detail['summary'] ?? $detail['action'], $closeUrl, e(fmt_datetime($detail['created_at'])) . ' · par ' . $who, 'drawer-wide');
    foreach ($drawerFlashes as $fl) {
        echo render_flash($fl);
    }
    ?>
    <dl class="kv">
        <dt>Action</dt><dd><code><?= e($detail['action']) ?></code></dd>
        <?php if ($detail['reason']): ?><dt>Motif</dt><dd><?= e($detail['reason']) ?></dd><?php endif; ?>
        <?php if ($detail['undone_at'] !== null): ?><dt>Annulée</dt><dd>le <?= e(fmt_datetime($detail['undone_at'])) ?><?= $detail['undone_by_name'] ? ' par ' . e($detail['undone_by_name']) : '' ?></dd><?php endif; ?>
        <?php if ($detail['undo_of_id'] !== null): ?><dt>Annule</dt><dd><a href="<?= e($listUrl(['ligne' => (int) $detail['undo_of_id'], 'page' => $page])) ?>">l'action n° <?= (int) $detail['undo_of_id'] ?></a></dd><?php endif; ?>
    </dl>

    <h3>Avant / après</h3>
    <?= journal_diff($detail) ?>

    <?php $batch = Undo::batchLines($detail); ?>
    <?php if (count($batch) > 1): ?>
        <h3>Même action, en plusieurs étapes</h3>
        <ul class="team-timeline">
            <?php foreach ($batch as $b): ?>
                <li class="<?= (int) $b['id'] === (int) $detail['id'] ? 'is-current' : '' ?>">
                    <a href="<?= e($listUrl(['ligne' => (int) $b['id'], 'page' => $page])) ?>"><?= e($b['summary'] ?? $b['action']) ?></a>
                    <?php if ($b['undone_at'] !== null): ?><span class="tag">Annulée</span><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?php if (Undo::canUndo($detail)): ?>
        <?php $plan = Undo::plan($detail); ?>
        <section class="undo-box<?= $plan['ok'] ? '' : ' is-blocked' ?>">
            <h3>Annuler cette action</h3>
            <?php if (!$plan['ok']): ?>
                <p><?= e($plan['why']) ?></p>
            <?php else: ?>
                <?php if ($plan['changes'] !== []): ?>
                    <p>Ce qui va changer :</p>
                    <div class="table-wrap">
                        <table class="table log-diff">
                            <thead><tr><th>Élément</th><th>Champ</th><th>Maintenant</th><th>Après l'annulation</th></tr></thead>
                            <tbody>
                                <?php foreach ($plan['changes'] as [$what, $field, $now, $then]): ?>
                                    <tr><td class="wrap"><?= e($what) ?></td><th><?= e($field) ?></th><td class="wrap"><?= e($now) ?></td><td class="wrap"><strong><?= e($then) ?></strong></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <?php if ($plan['notes'] !== []): ?>
                    <ul class="undo-notes">
                        <?php foreach ($plan['notes'] as $n): ?><li><?= e($n) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <form class="form" method="post" action="<?= e($self) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="undo">
                    <input type="hidden" name="id" value="<?= (int) $detail['id'] ?>">
                    <input type="hidden" name="back" value="<?= e($listUrl(['ligne' => (int) $detail['id'], 'page' => $page])) ?>">
                    <label>Commentaire (facultatif, gardé dans le journal)
                        <input type="text" name="note" maxlength="500" placeholder="ex. erreur de saisie">
                    </label>
                    <div class="actions"><button class="btn btn-danger" type="submit">Confirmer l'annulation</button></div>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php
    drawer_end();
}
?>
<script src="<?= e(asset_url('assets/js/settings.js')) ?>" defer></script>
<?php
render_footer();
