<?php
/**
 * Réglages → Garage et pointeuse.
 *
 *   - Pointeuse (settings.general) : délai de pause avant fin automatique,
 *     fréquence de mise à jour de la page, zone d'arrivée des gradés de direction.
 *   - Fréquence radio (garage.edit_radio ou settings.general), aussi modifiable
 *     directement depuis la page Garage.
 *   - Zones et stands (settings.zones) : créer, renommer, photo, ordre,
 *     zone d'arrivée, corbeille.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();

$canZones   = Permissions::can('settings.zones');
$canGeneral = Permissions::can('settings.general');
$canRadio   = Permissions::can('garage.edit_radio') || $canGeneral;
if (!$canZones && !$canGeneral && !$canRadio) {
    Permissions::require('settings.zones');
}

$self = url('reglages/garage.php');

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
    // Stand créé depuis la page Garage : on y revient, succès ou erreur.
    $fromGarage = ($_POST['return_to'] ?? '') === 'garage' && $action === 'create';
    if ($fromGarage) {
        $self = url('');
        $back = url('') . '?nouveau_stand=1';
    }

    try {
        if (in_array($action, ['create', 'update', 'delete', 'restore', 'reorder'], true) && !$canZones) {
            throw new DomainException('Ton grade ne te permet pas de gérer les zones.');
        }
        switch ($action) {
            case 'general':
                if (!$canGeneral) {
                    throw new DomainException('Ton grade ne te permet pas de modifier ces réglages.');
                }
                $pause = (int) ($_POST['pause_timeout_minutes'] ?? 0);
                $poll  = (int) ($_POST['garage_poll_seconds'] ?? 0);
                $errors = [];
                if ($pause < 1 || $pause > 240) {
                    $errors['pause_timeout_minutes'] = 'Entre 1 et 240 minutes.';
                }
                if ($poll < 3 || $poll > 60) {
                    $errors['garage_poll_seconds'] = 'Entre 3 et 60 secondes.';
                }
                if ($errors !== []) {
                    throw new FormError($errors);
                }
                $new = [
                    'pause_timeout_minutes'         => (string) $pause,
                    'garage_poll_seconds'           => (string) $poll,
                    'garage_direction_to_high_rank' => !empty($_POST['garage_direction_to_high_rank']) ? '1' : '0',
                ];
                $before = [];
                $after  = [];
                foreach ($new as $key => $value) {
                    $old = Settings::get($key);
                    if ($old !== $value) {
                        $before[$key] = $old;
                        $after[$key]  = $value;
                        Settings::set($key, $value, (int) $account['id']);
                    }
                }
                if ($after !== []) {
                    ActivityLog::record('settings.garage', 'settings', null, $before, $after, 'Réglages de la pointeuse modifiés');
                }
                flash('success', $after === [] ? 'Aucun changement.' : 'Réglages de la pointeuse enregistrés.');
                break;

            case 'radio':
                if (!$canRadio) {
                    throw new DomainException('Ton grade ne te permet pas de changer la fréquence radio.');
                }
                $value = (string) ($_POST['radio_frequency'] ?? '');
                if (Permissions::can('garage.edit_radio')) {
                    Garage::setRadio($account, $value);
                } else {
                    // settings.general sans garage.edit_radio : même contrôle, même journal.
                    $value = trim($value);
                    if (!preg_match('/^[0-9A-Za-z.,\- ]{0,20}$/u', $value)) {
                        throw new FormError(['radio_frequency' => '20 caractères au maximum (chiffres, lettres, point, virgule).']);
                    }
                    $old = Garage::radio();
                    if ($old !== $value) {
                        Settings::set('radio_frequency', $value, (int) $account['id']);
                        ActivityLog::record('garage.radio', 'settings', null, ['radio_frequency' => $old], ['radio_frequency' => $value], 'Fréquence radio : ' . ($value ?: 'effacée'));
                    }
                }
                flash('success', 'Fréquence radio enregistrée.');
                break;

            case 'create':
                if (!$fromGarage) {
                    $back = $self . '?nouveau=1';
                }
                Garage::createZone($account, Garage::zoneInput($_POST));
                flash('success', 'Zone « ' . trim((string) $_POST['name']) . ' » créée.');
                break;

            case 'update':
                $back = $self . '?modifier=' . $id;
                $n = Garage::updateZone($account, $id, Garage::zoneInput($_POST));
                flash('success', $n > 0 ? 'Zone enregistrée.' : 'Aucun changement.');
                break;

            case 'reorder':
                Garage::reorderZones($account, array_filter(explode(',', (string) ($_POST['order'] ?? ''))));
                flash('success', 'Ordre des zones enregistré : c\'est l\'ordre d\'affichage sur la page Garage.');
                break;

            case 'delete':
                $back = $self . '?modifier=' . $id;
                $name = Garage::deleteZone($account, $id);
                flash('success', 'Zone « ' . $name . ' » supprimée. Elle reste restaurable en bas de la page.');
                break;

            case 'restore':
                $name = Garage::restoreZone($account, $id);
                flash('success', 'Zone « ' . $name . ' » restaurée.');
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
$zones    = Garage::zones();
$deleted  = Garage::zones(true);
$old      = take_old();
$oldIn    = $old['input'];
$errors   = $old['errors'];
$editZone = $canZones && isset($_GET['modifier']) ? Garage::zone((int) $_GET['modifier']) : null;
$creating = $canZones && isset($_GET['nouveau']);

$occupancy = [];
foreach (Database::fetchAll('SELECT zone_id, COUNT(*) AS n FROM shifts WHERE ended_at IS NULL AND deleted_at IS NULL GROUP BY zone_id') as $r) {
    $occupancy[(int) $r['zone_id']] = (int) $r['n'];
}

$val = function (string $key, string $current) use ($oldIn): string {
    return array_key_exists($key, $oldIn) ? (string) $oldIn[$key] : $current;
};

$zoneForm = function (?array $zone) use ($self, $old): void {
    $in = $old['input'];
    $v = $in !== [] && in_array($in['action'] ?? '', ['create', 'update'], true) ? [
        'name'       => (string) ($in['name'] ?? ''),
        'zone_type'  => (string) ($in['zone_type'] ?? 'other'),
        'image_url'  => (string) ($in['image_url'] ?? ''),
        'is_default' => !empty($in['is_default']),
    ] : [
        'name'       => (string) ($zone['name'] ?? ''),
        'zone_type'  => (string) ($zone['zone_type'] ?? 'workshop'),
        'image_url'  => (string) ($zone['image_url'] ?? ''),
        'is_default' => (int) ($zone['is_default'] ?? 0) === 1,
    ];
    $errors = $old['errors'];
    ?>
    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="<?= $zone ? 'update' : 'create' ?>">
        <?php if ($zone): ?><input type="hidden" name="id" value="<?= (int) $zone['id'] ?>"><?php endif; ?>
        <label<?= error_class($errors, 'name') ?>>Nom
            <input type="text" name="name" maxlength="64" required value="<?= e($v['name']) ?>" autofocus>
            <?= field_error($errors, 'name') ?>
        </label>
        <label<?= error_class($errors, 'zone_type') ?>>Type
            <select name="zone_type">
                <?php foreach (Garage::ZONE_TYPES as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $v['zone_type'] === $key ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <small>« Stand » s'affiche en tuile avec photo, sous les autres zones. « Interventions » compte dans le bandeau « en intervention ». « Haut gradé » accueille les gradés de direction à leur prise de service (si l'option est cochée).</small>
            <?= field_error($errors, 'zone_type') ?>
        </label>
        <label<?= error_class($errors, 'image_url') ?>>Photo (lien direct vers une image)
            <input type="url" name="image_url" maxlength="500" value="<?= e($v['image_url']) ?>" placeholder="https://i.imgur.com/…png">
            <small>Surtout pour les stands. Le site n'héberge aucun fichier : mets l'image sur un hébergeur (pas Discord, les liens expirent).</small>
            <?= field_error($errors, 'image_url') ?>
        </label>
        <label class="check<?= isset($errors['is_default']) ? ' has-error' : '' ?>">
            <input type="checkbox" name="is_default" value="1"<?= $v['is_default'] ? ' checked' : '' ?>>
            <span>Zone d'arrivée<small>La pastille arrive ici quand on prend son service. Une seule zone d'arrivée : cocher celle-ci décoche l'ancienne.</small></span>
        </label>
        <?= field_error($errors, 'is_default') ?>
        <div class="actions">
            <button class="btn btn-primary" type="submit"><?= $zone ? 'Enregistrer' : 'Créer la zone' ?></button>
        </div>
    </form>
    <?php
};

settings_page_start($account, 'Garage et pointeuse', 'garage');
?>
<div class="section-head">
    <div>
        <h1>Garage et pointeuse</h1>
        <p class="hint">Ce qui s'affiche sur la page Garage et comment fonctionne la pointeuse.</p>
    </div>
</div>

<?php if ($canGeneral): ?>
    <section class="card">
        <h2>Pointeuse</h2>
        <form class="form" method="post" action="<?= e($self) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="general">
            <div class="grid-2">
                <label<?= error_class($errors, 'pause_timeout_minutes') ?>>Fin automatique après une pause de (minutes)
                    <input type="number" name="pause_timeout_minutes" min="1" max="240" required value="<?= e($val('pause_timeout_minutes', (string) Garage::pauseTimeoutMinutes())) ?>">
                    <small>Au-delà, le service se termine tout seul, arrêté à l'heure du début de la pause.</small>
                    <?= field_error($errors, 'pause_timeout_minutes') ?>
                </label>
                <label<?= error_class($errors, 'garage_poll_seconds') ?>>Mise à jour de la page Garage toutes les (secondes)
                    <input type="number" name="garage_poll_seconds" min="3" max="60" required value="<?= e($val('garage_poll_seconds', (string) Garage::pollSeconds())) ?>">
                    <small>Plus court = plus réactif, mais plus de requêtes vers l'hébergement. 5 secondes conviennent.</small>
                    <?= field_error($errors, 'garage_poll_seconds') ?>
                </label>
            </div>
            <label class="check">
                <input type="checkbox" name="garage_direction_to_high_rank" value="1"<?= Garage::directionToHighRank() ? ' checked' : '' ?>>
                <span>Les grades d'un pôle de direction arrivent dans la zone « Haut gradé »<small>Sinon, tout le monde arrive dans la zone d'arrivée. Sans zone de type « Haut gradé », c'est aussi la zone d'arrivée.</small></span>
            </label>
            <div class="actions">
                <button class="btn btn-primary" type="submit">Enregistrer</button>
            </div>
        </form>
    </section>
<?php endif; ?>

<?php if ($canRadio): ?>
    <section class="card">
        <h2>Fréquence radio</h2>
        <form class="form inline-form" method="post" action="<?= e($self) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="radio">
            <label<?= error_class($errors, 'radio_frequency') ?>>Fréquence affichée dans le bandeau
                <input type="text" name="radio_frequency" maxlength="20" value="<?= e($val('radio_frequency', Garage::radio())) ?>" placeholder="ex. 67.70">
                <?= field_error($errors, 'radio_frequency') ?>
            </label>
            <button class="btn btn-primary" type="submit">Enregistrer</button>
        </form>
        <p class="hint">Elle se modifie aussi d'un clic sur la tuile « radio » de la page Garage.</p>
    </section>
<?php endif; ?>

<?php if ($canZones): ?>
    <div class="section-head">
        <div>
            <h2 class="section-title">Zones et stands</h2>
            <p class="hint">L'ordre ci-dessous est l'ordre d'affichage sur la page Garage (glisser ou flèches). Supprimer une zone renvoie les personnes présentes vers la zone d'arrivée.</p>
        </div>
        <a class="btn btn-primary" href="<?= e($self) ?>?nouveau=1">Nouvelle zone</a>
    </div>

    <?php render_reorder_form($self); ?>

    <div class="card card-flush">
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th class="col-handle"><span class="sr-only">Ordre</span></th>
                        <th>Zone</th>
                        <th>Type</th>
                        <th class="hide-sm">Photo</th>
                        <th class="num">En service</th>
                        <th class="col-actions"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody data-sortable>
                    <?php foreach ($zones as $z): ?>
                        <?php $zid = (int) $z['id']; ?>
                        <tr data-id="<?= $zid ?>">
                            <td class="col-handle"><?= sort_handle(false, $z['name']) ?></td>
                            <td>
                                <strong><?= e($z['name']) ?></strong>
                                <?php if ((int) $z['is_default'] === 1): ?> <span class="tag">zone d'arrivée</span><?php endif; ?>
                            </td>
                            <td><?= e(Garage::ZONE_TYPES[$z['zone_type']] ?? $z['zone_type']) ?></td>
                            <td class="hide-sm"><?= $z['image_url'] ? '<a href="' . e($z['image_url']) . '" target="_blank" rel="noopener noreferrer">voir</a>' : '<span class="hint-inline">—</span>' ?></td>
                            <td class="num"><?= $occupancy[$zid] ?? 0 ?></td>
                            <td class="col-actions"><a class="btn btn-small" href="<?= e($self) ?>?modifier=<?= $zid ?>">Modifier</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php
    render_trash_section(
        'Zones supprimées',
        $self,
        array_map(fn ($z) => [(int) $z['id'], '<strong>' . e($z['name']) . '</strong> <span class="hint-inline">' . e(Garage::ZONE_TYPES[$z['zone_type']] ?? '') . '</span>', $z['deleted_at']], $deleted)
    );
endif;

if ($creating) {
    drawer_start('Nouvelle zone', $self);
    $zoneForm(null);
    drawer_end();
} elseif ($editZone !== null) {
    $zid = (int) $editZone['id'];
    drawer_start('Modifier la zone', $self, e($editZone['name']));
    $zoneForm($editZone);
    echo '<div class="drawer-danger">';
    if ((int) $editZone['is_default'] === 1) {
        echo '<small class="hint">C\'est la zone d\'arrivée : pour la supprimer, coche d\'abord « zone d\'arrivée » sur une autre zone.</small>';
    } else {
        $n = $occupancy[$zid] ?? 0;
        echo '<form method="post" action="' . e($self) . '">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . $zid . '">'
            . '<button class="btn btn-small btn-ghost-danger" type="submit">Supprimer cette zone</button></form>';
        echo '<small class="hint">' . ($n > 0 ? e($n . ' personne' . ($n > 1 ? 's' : '') . ' en service ici ' . ($n > 1 ? 'iront' : 'ira') . ' dans la zone d\'arrivée. ') : '') . 'Elle reste restaurable.</small>';
    }
    echo '</div>';
    drawer_end();
}

settings_page_end();
