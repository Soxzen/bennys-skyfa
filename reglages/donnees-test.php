<?php
/**
 * Réglages → Données de test (testdata.manage).
 * Un clic pour charger un jeu de fausses données, un clic pour tout supprimer.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('testdata.manage');

$self = url('reglages/donnees-test.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }
    @set_time_limit(120);
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'load') {
            flash('success', TestData::load($account));
        } elseif ($action === 'clear') {
            if (empty($_POST['confirm'])) {
                throw new DomainException('Coche la case pour confirmer la suppression.');
            }
            flash('success', TestData::clear($account));
        } else {
            throw new DomainException('Action inconnue.');
        }
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
    }
    redirect($self);
}

$loaded  = TestData::isLoaded();
$summary = TestData::summary();
$hasWeeks = Compta::current() !== null;
$labels = [
    'accounts' => 'faux comptes Discord', 'characters' => 'employés', 'employment_periods' => 'périodes d\'embauche',
    'shifts' => 'pointages', 'shift_pauses' => 'pauses', 'weeks' => 'semaines de compta', 'contracts' => 'contrats',
    'contract_payments' => 'paiements de contrat', 'week_expenses' => 'dépenses', 'fixed_expenses' => 'dépenses fixes',
    'warnings' => 'avertissements', 'commendations' => 'félicitations', 'justified_absences' => 'absences justifiées',
    'week_salaries' => 'lignes de salaire', 'activity_log' => 'lignes du journal', 'tax_brackets' => 'paliers d\'impôt',
    'cap_brackets' => 'paliers de plafond', 'tax_regimes' => 'règles fiscales', 'slot_change_requests' => 'demandes de créneau',
];

settings_page_start($account, 'Données de test', 'test');
?>
<div class="section-head">
    <div>
        <h1>Données de test</h1>
        <p class="hint">Un jeu de fausses données pour essayer le site : il se charge d'un clic et se supprime d'un clic. À supprimer avant de passer en production.</p>
    </div>
</div>

<?php if (!$loaded): ?>
    <section class="card">
        <h2>Charger les données de test</h2>
        <ul class="undo-notes">
            <li>Des employés de tous les grades (avec un faux compte Discord), leurs créneaux, un licenciement, une mort RP et un dossier en attente.</li>
            <li>Des pointages sur plusieurs semaines (pauses, jours ratés, absences justifiées) et trois personnes en service en ce moment, dont une en pause.</li>
            <li>Des contrats payés et impayés, des dépenses fixes, exceptionnelles et des dons, des avertissements et des félicitations (dont un employé à qui le site propose le licenciement).</li>
            <?php if ($hasWeeks): ?>
                <li><strong>La compta est déjà démarrée</strong> : les données vont dans la semaine en cours, sans toucher à tes saisies. Les semaines clôturées ne bougent pas.</li>
            <?php else: ?>
                <li>La compta démarre 3 semaines en arrière : 3 semaines remplies et clôturées, plus la semaine en cours. Des paliers d'impôt et de plafond de test sont ajoutés s'il n'y en a pas.</li>
            <?php endif; ?>
        </ul>
        <form method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="load">
            <button class="btn btn-primary" type="submit">Charger les données de test</button>
        </form>
    </section>
<?php else: ?>
    <section class="card">
        <h2>Données de test chargées</h2>
        <p>
            <?php $parts = []; foreach ($summary as $t => $n) { if (isset($labels[$t])) { $parts[] = $n . ' ' . $labels[$t]; } } ?>
            <?= e(implode(' · ', $parts)) ?>
        </p>
        <p class="hint">Tout ce qui est rattaché à ces fausses données (même créé ensuite à la main : un avertissement posé sur un faux employé, une ligne du journal sur un faux contrat…) part avec elles. Tes vraies données restent.</p>
        <form class="form" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="clear">
            <label class="check">
                <input type="checkbox" name="confirm" value="1" required>
                <span>Je confirme : supprimer toutes les données de test<small>Suppression définitive (ce ne sont pas de vraies données, elles ne vont pas à la corbeille).</small></span>
            </label>
            <div class="actions"><button class="btn btn-danger" type="submit">Supprimer les données de test</button></div>
        </form>
    </section>
<?php endif; ?>
<?php
settings_page_end();
