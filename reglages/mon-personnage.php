<?php
/**
 * Réglages → Mon personnage (super-administrateur uniquement).
 *
 * Le super-administrateur n'a pas besoin de personnage pour gérer le site,
 * mais il peut en avoir un s'il travaille aussi au Benny's :
 *   - rattacher son compte à une fiche existante sans compte Discord
 *     (par exemple une fiche importée de Notion) ;
 *   - ou se créer un personnage embauché, au grade choisi.
 * S'il quitte l'entreprise (départ déclaré sur sa fiche), il garde son accès
 * de super-administrateur.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
if ((int) $account['is_superadmin'] !== 1) {
    render_message('Accès refusé', 'Cette page est réservée au super-administrateur.', 403, url('reglages/'), 'Retour aux réglages');
}

$self = url('reglages/mon-personnage.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }
    try {
        $action = (string) ($_POST['action'] ?? '');
        $message = match ($action) {
            'link'   => Team::linkSuperAdmin($account, (int) ($_POST['character_id'] ?? 0)),
            'create' => Team::createSuperAdminCharacter($account, $_POST),
            default  => throw new DomainException('Action inconnue.'),
        };
        flash('success', $message);
    } catch (FormError $e) {
        keep_old($_POST, $e->errors);
        flash('error', 'Vérifie les champs signalés.');
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
    }
    redirect($self);
}

$current  = Signup::currentCharacter((int) $account['id']);
$last     = $current === null ? Signup::lastCharacter((int) $account['id']) : null;
$unlinked = $current === null ? Team::unlinkedActive() : [];
$grades   = Organization::grades(false);
$old      = take_old();
$errors   = $old['errors'];
$in       = $old['input'];

settings_page_start($account, 'Mon personnage', 'personnage');
?>
<div class="section-head">
    <div>
        <h1>Mon personnage</h1>
        <p class="hint">Tu es super-administrateur : tu as accès à tout le site, avec ou sans personnage. Si tu travailles aussi au Benny's, lie ton compte à ta fiche pour pointer, apparaître dans l'équipe et dans la compta. Si tu quittes l'entreprise, tu gardes ton accès de super-administrateur.</p>
    </div>
</div>

<?php if ($current !== null): ?>
    <div class="card">
        <h2><?= e($current['first_name'] . ' ' . $current['last_name']) ?></h2>
        <p>Ton compte est lié à cette fiche<?= $current['status'] === 'pending' ? ' (dossier en attente)' : '' ?>.</p>
        <a class="btn btn-primary" href="<?= e(url('equipe/?fiche=' . (int) $current['id'])) ?>">Ouvrir ma fiche</a>
        <p class="hint">Pour quitter l'entreprise, déclare ton départ depuis ta fiche : ton personnage passe en archive, ton accès de super-administrateur reste.</p>
    </div>
<?php else: ?>
    <?php if ($last !== null): ?>
        <p class="hint">Ton dernier personnage, <?= e($last['first_name'] . ' ' . $last['last_name']) ?>, est parti de l'entreprise. Tu peux le réembaucher depuis sa fiche (page Équipe, filtre « Partis »), ou repartir ci-dessous.</p>
    <?php endif; ?>

    <div class="card">
        <h2>Lier mon compte à une fiche existante</h2>
        <?php if ($unlinked === []): ?>
            <p class="hint">Aucune fiche active sans compte Discord (les fiches importées de Notion apparaissent ici tant que personne ne les a prises).</p>
        <?php else: ?>
            <form class="form inline-form" method="post" action="<?= e($self) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="link">
                <label>Fiche
                    <select name="character_id" required>
                        <option value="">— Choisir —</option>
                        <?php foreach ($unlinked as $c): ?>
                            <option value="<?= (int) $c['id'] ?>"><?= e($c['first_name'] . ' ' . $c['last_name']) ?><?= $c['grade_name'] ? ' — ' . e($c['grade_name']) : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="btn btn-primary" type="submit">Lier mon compte</button>
            </form>
            <p class="hint">Tu reprends la fiche telle quelle : grade, date d'arrivée, heures et historique.</p>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>Créer mon personnage</h2>
        <form class="form" method="post" action="<?= e($self) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="grid-2">
                <label<?= error_class($errors, 'first_name') ?>>Prénom
                    <input type="text" name="first_name" maxlength="64" required value="<?= e((string) ($in['first_name'] ?? '')) ?>">
                    <?= field_error($errors, 'first_name') ?>
                </label>
                <label<?= error_class($errors, 'last_name') ?>>Nom
                    <input type="text" name="last_name" maxlength="64" required value="<?= e((string) ($in['last_name'] ?? '')) ?>">
                    <?= field_error($errors, 'last_name') ?>
                </label>
            </div>
            <label<?= error_class($errors, 'grade_id') ?>>Grade
                <select name="grade_id" required>
                    <option value="">— Choisir —</option>
                    <?php foreach ($grades as $g): ?>
                        <option value="<?= (int) $g['id'] ?>"<?= (int) ($in['grade_id'] ?? 0) === (int) $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= field_error($errors, 'grade_id') ?>
            </label>
            <p class="hint">Le personnage est embauché tout de suite, sans passer par la validation. Complète ensuite ta fiche (téléphone, UUID, RIB, permis, créneaux) depuis la page Équipe.</p>
            <button class="btn btn-primary" type="submit">Créer mon personnage</button>
        </form>
    </div>
<?php endif; ?>
<?php
settings_page_end();
