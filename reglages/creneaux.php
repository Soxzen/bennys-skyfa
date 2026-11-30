<?php
/**
 * Réglages → Créneaux et quotas (settings.slots).
 *
 *   - Quota journalier (1 h 30 par défaut) à faire dans son créneau.
 *   - Malus pour quota raté : désactivé par défaut, activable avec un montant.
 *   - Créneaux : créer, modifier les horaires, ordre, corbeille. Supprimer un
 *     créneau encore utilisé demande vers quel créneau basculer les employés.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
Permissions::require('settings.slots');

$self = url('reglages/creneaux.php');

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
            case 'quota':
                flash('success', Hours::saveQuotaSettings($account, $_POST));
                break;

            case 'create':
                $back = $self . '?nouveau=1';
                $data = Hours::slotInput($_POST);
                Hours::createSlot($account, $data);
                flash('success', 'Créneau « ' . $data['label'] . ' » créé. Les employés peuvent le choisir dès maintenant.');
                break;

            case 'update':
                $back = $self . '?modifier=' . $id;
                $n = Hours::updateSlot($account, $id, Hours::slotInput($_POST, $id));
                flash('success', $n > 0 ? 'Créneau enregistré. Les semaines non clôturées sont recalculées avec les nouveaux horaires.' : 'Aucun changement.');
                break;

            case 'reorder':
                Hours::reorderSlots($account, array_filter(explode(',', (string) ($_POST['order'] ?? ''))));
                flash('success', 'Ordre des créneaux enregistré : c\'est l\'ordre des sections du tableau des heures.');
                break;

            case 'delete':
                $back = $self . '?modifier=' . $id;
                $name = Hours::deleteSlot($account, $id, (int) ($_POST['replacement_id'] ?? 0));
                flash('success', 'Créneau « ' . $name . ' » supprimé. Il reste restaurable en bas de la page.');
                break;

            case 'restore':
                flash('success', 'Créneau restauré : ' . Hours::restoreSlot($account, $id) . '.');
                break;

            default:
                throw new DomainException('Action inconnue.');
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
$slots    = Hours::slots();
$deleted  = Hours::slots(true);
$usage    = Hours::slotUsageAll();
$old      = take_old();
$oldIn    = $old['input'];
$errors   = $old['errors'];
$editSlot = isset($_GET['modifier']) ? Hours::slot((int) $_GET['modifier']) : null;
$creating = isset($_GET['nouveau']);

$val = function (string $key, string $current) use ($oldIn): string {
    return ($oldIn['action'] ?? '') === 'quota' && array_key_exists($key, $oldIn) ? (string) $oldIn[$key] : $current;
};
$malusOn = ($oldIn['action'] ?? '') === 'quota' ? !empty($oldIn['quota_malus_enabled']) : Hours::malusEnabled();

$slotForm = function (?array $slot) use ($self, $old): void {
    $in = $old['input'];
    $fromOld = $in !== [] && in_array($in['action'] ?? '', ['create', 'update'], true);
    $v = $fromOld ? [
        'label' => (string) ($in['label'] ?? ''),
        'start' => (string) ($in['start'] ?? ''),
        'end'   => (string) ($in['end'] ?? ''),
    ] : [
        'label' => (string) ($slot['label'] ?? ''),
        'start' => $slot ? Hours::timeInput((int) $slot['start_minute']) : '',
        'end'   => $slot ? Hours::timeInput((int) $slot['end_minute']) : '',
    ];
    $errors = $old['errors'];
    ?>
    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $slot ? 'update' : 'create' ?>">
        <?php if ($slot): ?><input type="hidden" name="id" value="<?= (int) $slot['id'] ?>"><?php endif; ?>
        <div class="grid-2">
            <label<?= error_class($errors, 'start') ?>>Début
                <input type="time" name="start" required value="<?= e($v['start']) ?>" step="300" autofocus>
                <?= field_error($errors, 'start') ?>
            </label>
            <label<?= error_class($errors, 'end') ?>>Fin
                <input type="time" name="end" required value="<?= e($v['end']) ?>" step="300">
                <small>00:00 = minuit (fin de journée). Un créneau ne passe pas minuit.</small>
                <?= field_error($errors, 'end') ?>
            </label>
        </div>
        <label<?= error_class($errors, 'label') ?>>Nom affiché (facultatif)
            <input type="text" name="label" maxlength="32" value="<?= e($v['label']) ?>" placeholder="Vide = les horaires, ex. « 06h – 12h »">
            <?= field_error($errors, 'label') ?>
        </label>
        <?php if ($slot): ?>
            <p class="hint">Changer les horaires recalcule les jours des semaines non clôturées. Les semaines clôturées gardent leurs résultats.</p>
        <?php endif; ?>
        <div class="actions">
            <button class="btn btn-primary" type="submit"><?= $slot ? 'Enregistrer' : 'Créer le créneau' ?></button>
        </div>
    </form>
    <?php
};

settings_page_start($account, 'Créneaux et quotas', 'creneaux');
?>
<div class="section-head">
    <div>
        <h1>Créneaux et quotas</h1>
        <p class="hint">Chaque employé soumis au créneau doit faire le quota journalier à l'intérieur du créneau qui lui est attribué ce jour-là. Les heures hors créneau comptent pour la prime, pas pour le quota.</p>
    </div>
</div>

<section class="card">
    <h2>Quota journalier</h2>
    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="quota">
        <div class="grid-2">
            <label<?= error_class($errors, 'daily_quota') ?>>Temps à faire dans son créneau, chaque jour
                <input type="text" name="daily_quota" inputmode="decimal" required value="<?= e($val('daily_quota', fmt_hours_input(Hours::quotaMinutes()))) ?>" placeholder="1h30">
                <small>Ex. « 1h30 », « 1,5 ». Pauses non comptées. À partir de ce temps, la case passe au vert.</small>
                <?= field_error($errors, 'daily_quota') ?>
            </label>
            <label<?= error_class($errors, 'quota_malus_amount') ?>>Malus par jour raté ($)
                <input type="text" name="quota_malus_amount" inputmode="numeric" value="<?= e($val('quota_malus_amount', (string) Hours::malusAmount())) ?>" placeholder="0">
                <small>Retiré du salaire de la semaine, avant le plafond. Une absence justifiée n'est pas un jour raté.</small>
                <?= field_error($errors, 'quota_malus_amount') ?>
            </label>
        </div>
        <label class="check">
            <input type="checkbox" name="quota_malus_enabled" value="1"<?= $malusOn ? ' checked' : '' ?>>
            <span>Appliquer un malus pour chaque quota raté<small>Désactivé par défaut. Les grades non soumis au créneau n'ont jamais de malus.</small></span>
        </label>
        <div class="actions">
            <button class="btn btn-primary" type="submit">Enregistrer</button>
        </div>
    </form>
</section>

<div class="section-head">
    <div>
        <h2 class="section-title">Créneaux</h2>
        <p class="hint">Proposés à l'inscription et dans les demandes de changement. L'ordre ci-dessous est l'ordre des sections du tableau des heures (glisser ou flèches).</p>
    </div>
    <a class="btn btn-primary" href="<?= e($self) ?>?nouveau=1">Nouveau créneau</a>
</div>

<?php render_reorder_form($self); ?>

<div class="card card-flush">
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th class="col-handle"><span class="sr-only">Ordre</span></th>
                    <th>Créneau</th>
                    <th>Horaires</th>
                    <th class="num">Durée</th>
                    <th class="num">Employés</th>
                    <th class="col-actions"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody data-sortable>
                <?php foreach ($slots as $s): ?>
                    <?php $sid = (int) $s['id']; ?>
                    <tr data-id="<?= $sid ?>">
                        <td class="col-handle"><?= sort_handle(false, $s['label']) ?></td>
                        <td><strong><?= e($s['label']) ?></strong></td>
                        <td><?= e(Hours::rangeLabel((int) $s['start_minute'], (int) $s['end_minute'])) ?></td>
                        <td class="num"><?= e(fmt_minutes((int) $s['end_minute'] - (int) $s['start_minute'])) ?></td>
                        <td class="num"><?= $usage[$sid] ?? 0 ?></td>
                        <td class="col-actions"><a class="btn btn-small" href="<?= e($self) ?>?modifier=<?= $sid ?>">Modifier</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<p class="hint">« Employés » : personnes (embauchées ou en attente) qui ont ce créneau au moins un jour de la semaine.</p>

<?php
render_trash_section(
    'Créneaux supprimés',
    $self,
    array_map(fn ($s) => [(int) $s['id'], '<strong>' . e($s['label']) . '</strong> <span class="hint-inline">' . e(Hours::rangeLabel((int) $s['start_minute'], (int) $s['end_minute'])) . '</span>', $s['deleted_at']], $deleted),
    'Restaurer un créneau le rend à nouveau disponible ; les employés basculés ailleurs gardent leur nouveau créneau.'
);

if ($creating) {
    drawer_start('Nouveau créneau', $self);
    $slotForm(null);
    drawer_end();
} elseif ($editSlot !== null) {
    $sid = (int) $editSlot['id'];
    $n = $usage[$sid] ?? 0;
    drawer_start('Modifier le créneau', $self, e($editSlot['label']));
    $slotForm($editSlot);
    echo '<div class="drawer-danger">';
    if (count($slots) <= 1) {
        echo '<small class="hint">C\'est le seul créneau : crée d\'abord un autre créneau pour pouvoir supprimer celui-ci.</small>';
    } else {
        echo '<form class="form inline-form" method="post" action="' . e($self) . '">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . $sid . '">';
        if ($n > 0) {
            echo '<label>Basculer ses ' . $n . ' employé' . ($n > 1 ? 's' : '') . ' vers<select name="replacement_id" required><option value="">— Choisir —</option>';
            foreach ($slots as $o) {
                if ((int) $o['id'] !== $sid) {
                    echo '<option value="' . (int) $o['id'] . '">' . e($o['label']) . '</option>';
                }
            }
            echo '</select></label>';
        } else {
            // Aucun employé : un remplacement n'est utile que pour les demandes en attente.
            echo '<input type="hidden" name="replacement_id" value="' . (int) ($slots[0]['id'] === $editSlot['id'] ? ($slots[1]['id'] ?? 0) : $slots[0]['id']) . '">';
        }
        echo '<button class="btn btn-small btn-ghost-danger" type="submit">Supprimer ce créneau</button></form>';
        echo '<small class="hint">Les demandes de changement en attente qui le visent basculent aussi. Les jours passés gardent leur calcul. Il reste restaurable.</small>';
    }
    echo '</div>';
    drawer_end();
}

settings_page_end();
