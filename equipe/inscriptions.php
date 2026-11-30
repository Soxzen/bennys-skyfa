<?php
/**
 * Validation des inscriptions (permission team.validate_signup).
 *
 * Pour chaque dossier en attente : le compte Discord, le dossier complet,
 * les créneaux choisis et les anciens personnages du même compte.
 * Valider = attribuer un grade et ouvrir une période d'embauche.
 * Refuser = motif facultatif, visible du joueur, qui peut renvoyer un dossier.
 *
 * Les inscriptions apparaissent aussi en tête de la page Équipe (equipe/),
 * où chaque dossier s'ouvre et se traite dans la fiche. Cette page reste
 * la vue « tout d'un coup » pour traiter plusieurs dossiers à la suite.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('team.validate_signup');

$self = url('equipe/inscriptions.php');

// -----------------------------------------------------------------------------
// Actions
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }

    $characterId = (int) ($_POST['character_id'] ?? 0);
    $action      = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'approve') {
            $done = Signup::approve($characterId, (int) ($_POST['grade_id'] ?? 0), $account);
            flash('success', 'Dossier de ' . $done['first_name'] . ' ' . $done['last_name'] . ' validé : ' . $done['grade_name'] . '.');
        } elseif ($action === 'link') {
            flash('success', NotionImport::link($account, $characterId, (int) ($_POST['imported_id'] ?? 0)));
        } elseif ($action === 'refuse') {
            $done = Signup::refuse($characterId, (string) ($_POST['review_note'] ?? ''), $account);
            flash('success', 'Dossier de ' . $done['first_name'] . ' ' . $done['last_name'] . ' refusé.');
        }
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
    }
    redirect($self);
}

// -----------------------------------------------------------------------------
// Données
// -----------------------------------------------------------------------------
$pending    = Signup::pending();
$slotsMap   = Signup::currentSlotsFor(array_column($pending, 'id'));
$slotLabels = Signup::slotLabels();
$grades     = Signup::assignableGrades($account);
$default    = $grades === [] ? null : (int) end($grades)['id']; // le plus bas grade par défaut

$statusLabels = [
    'pending'  => 'En attente',
    'active'   => 'Actif',
    'refused'  => 'Refusé',
    'departed' => 'Parti',
    'dead'     => 'Mort RP',
];
$reasonLabels = ['fired' => 'licenciement', 'resigned' => 'démission', 'dead' => 'mort RP'];

render_header('Inscriptions', ['theme' => $account['theme']]);
render_topbar($account, 'team');
?>
<main class="page">
    <h1>Inscriptions en attente <?php if ($pending): ?><span class="count"><?= count($pending) ?></span><?php endif; ?></h1>

    <?php if ($pending === []): ?>
        <div class="card"><p>Aucun dossier en attente.</p></div>
    <?php endif; ?>

    <?php foreach ($pending as $c): ?>
        <?php
        $cid      = (int) $c['id'];
        $own      = (int) $c['account_id'] === (int) $account['id'];
        $history  = Signup::previousCharacters((int) $c['account_id'], $cid);
        $days     = $slotsMap[$cid] ?? [];
        $age      = $c['birth_date'] ? date_diff(date_create($c['birth_date']), date_create('today'))->y : null;
        ?>
        <article class="card dossier" id="dossier-<?= $cid ?>">
            <header class="dossier-head">
                <?= avatar_img($c['avatar_url'], 48) ?>
                <div>
                    <h2><?= e($c['first_name'] . ' ' . $c['last_name']) ?></h2>
                    <div class="hint">
                        Discord : <strong><?= e(account_name($c)) ?></strong>
                        (@<?= e($c['discord_username']) ?> · ID <?= e($c['discord_id']) ?>)
                        · dossier déposé le <?= e(fmt_datetime($c['created_at'])) ?>
                        <?php if ($c['updated_at']): ?>, modifié le <?= e(fmt_datetime($c['updated_at'])) ?><?php endif; ?>
                    </div>
                </div>
            </header>

            <?php if ($history): ?>
                <div class="notice">
                    <strong>Même compte Discord : <?= count($history) ?> ancien<?= count($history) > 1 ? 's' : '' ?> dossier<?= count($history) > 1 ? 's' : '' ?></strong>
                    <ul>
                        <?php foreach ($history as $h): ?>
                            <li>
                                <?= e($h['first_name'] . ' ' . $h['last_name']) ?>
                                — <?= e($statusLabels[$h['status']] ?? $h['status']) ?>
                                <?php if ($h['grade_name']): ?>· <?= e($h['grade_name']) ?><?php endif; ?>
                                <?php if ($h['hired_at']): ?>· embauché le <?= e(fmt_date($h['hired_at'])) ?><?php endif; ?>
                                <?php if ($h['left_at']): ?>· parti le <?= e(fmt_date($h['left_at'])) ?><?= $h['departure_reason'] ? ' (' . e($reasonLabels[$h['departure_reason']] ?? $h['departure_reason']) . ')' : '' ?><?php endif; ?>
                                <?php if ($h['status'] === 'refused' && $h['review_note']): ?>· motif : <?= e($h['review_note']) ?><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div class="dossier-body">
                <dl class="kv">
                    <dt>Téléphone</dt><dd><?= e($c['phone']) ?></dd>
                    <dt>Date de naissance</dt><dd><?= e(fmt_date($c['birth_date'])) ?><?= $age !== null ? ' (' . $age . ' ans)' : '' ?></dd>
                    <dt>UUID</dt><dd><?= e($c['game_uuid']) ?></dd>
                    <dt>RIB</dt><dd><?= e($c['rib']) ?></dd>
                </dl>

                <table class="slot-table slot-table-compact">
                    <?php foreach (Signup::WEEKDAYS as $day => $label): ?>
                        <tr><th><?= e($label) ?></th><td><?= e($slotLabels[$days[$day] ?? 0] ?? '—') ?></td></tr>
                    <?php endforeach; ?>
                </table>

                <a class="license" href="<?= e($c['license_url']) ?>" target="_blank" rel="noopener noreferrer" title="Ouvrir le permis">
                    <img src="<?= e($c['license_url']) ?>" alt="Permis de <?= e($c['first_name']) ?>" loading="lazy" referrerpolicy="no-referrer">
                    <span>Permis · ouvrir</span>
                </a>
            </div>

            <?php if ($own && (int) $account['is_superadmin'] !== 1): ?>
                <p class="hint">C'est ton propre dossier : un autre gradé doit le traiter.</p>
            <?php elseif ($grades === []): ?>
                <p class="hint">Aucun grade attribuable : vérifie les grades dans les réglages.</p>
            <?php else: ?>
                <?= render_import_link($c, $self) ?>
                <div class="dossier-actions">
                    <form class="form inline-form" method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="approve">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <label>Grade attribué
                            <select name="grade_id" required>
                                <?php foreach ($grades as $g): ?>
                                    <option value="<?= (int) $g['id'] ?>"<?= (int) $g['id'] === $default ? ' selected' : '' ?>>
                                        <?= e($g['name']) ?><?= $g['pole_name'] ? ' · ' . e($g['pole_name']) : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button class="btn btn-primary" type="submit">Valider l'inscription</button>
                    </form>

                    <details class="refuse">
                        <summary class="btn">Refuser…</summary>
                        <form class="form" method="post" action="<?= e($self) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="refuse">
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <label>Motif (facultatif, visible par le joueur)
                                <textarea name="review_note" rows="3" maxlength="500" placeholder="Ex. : le lien du permis ne fonctionne pas, UUID incorrect…"></textarea>
                            </label>
                            <button class="btn btn-danger" type="submit">Confirmer le refus</button>
                        </form>
                    </details>
                </div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</main>
<?php
render_footer();
