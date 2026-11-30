<?php
/**
 * Réglages → Départs (settings.general).
 *
 * Salaire de la semaine en cas de départ, par motif :
 *   - licenciement et démission : versé ou annulé par défaut (modifiable au
 *     cas par cas au moment de déclarer le départ, sur la fiche) ;
 *   - mort RP : toujours annulé (non réglable, cahier des charges).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('settings.general');

$self = url('reglages/departs.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }
    try {
        flash('success', Team::saveDepartureSettings($account, $_POST));
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
    }
    redirect($self);
}

$firedPay    = Team::defaultPay('fired');
$resignedPay = Team::defaultPay('resigned');

settings_page_start($account, 'Départs', 'departs');
?>
<div class="section-head">
    <div>
        <h1>Départs</h1>
        <p class="hint">Un départ se déclare depuis la fiche de l'employé (page Équipe). Rien n'est supprimé : le personnage passe en archive, son accès est désactivé, et le départ reste annulable.</p>
    </div>
</div>

<section class="card">
    <h2>Salaire de la semaine du départ</h2>
    <p class="hint">Valeur proposée par défaut quand on déclare un départ. On peut toujours la changer pour un départ précis.</p>
    <form class="form" method="post" action="<?= e($self) ?>">
        <?= csrf_field() ?>
        <label class="check">
            <input type="checkbox" name="fired_pay" value="1"<?= $firedPay ? ' checked' : '' ?>>
            <span>Licenciement : verser le salaire de la semaine<small>Décoché : le salaire de la semaine est annulé.</small></span>
        </label>
        <label class="check">
            <input type="checkbox" name="resigned_pay" value="1"<?= $resignedPay ? ' checked' : '' ?>>
            <span>Démission : verser le salaire de la semaine<small>Décoché : le salaire de la semaine est annulé.</small></span>
        </label>
        <label class="check">
            <input type="checkbox" disabled>
            <span>Mort RP : salaire toujours annulé<small>Non réglable. Le personnage est clos ; le joueur peut déposer un nouveau dossier.</small></span>
        </label>
        <div class="actions">
            <button class="btn btn-primary" type="submit">Enregistrer</button>
        </div>
    </form>
</section>

<section class="card">
    <h2>Rappel des règles</h2>
    <table class="table">
        <thead><tr><th>Motif</th><th>Salaire de la semaine</th><th>Suite</th></tr></thead>
        <tbody>
            <tr><td>Licenciement</td><td><?= $firedPay ? 'Versé' : 'Annulé' ?> par défaut</td><td class="wrap">Le personnage peut être réembauché.</td></tr>
            <tr><td>Démission</td><td><?= $resignedPay ? 'Versé' : 'Annulé' ?> par défaut</td><td class="wrap">Le personnage peut être réembauché.</td></tr>
            <tr><td>Mort RP</td><td>Toujours annulé</td><td class="wrap">Personnage clos définitivement ; nouveau dossier possible.</td></tr>
        </tbody>
    </table>
</section>
<?php
settings_page_end();
