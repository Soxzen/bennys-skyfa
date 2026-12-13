<?php
/**
 * Page Impôts (compta.view ; modification : compta.brackets_manage).
 *
 * Tout le système d'impôt se règle ici, sans toucher au code :
 *   - plusieurs jeux de règles, chacun avec sa date d'entrée en vigueur
 *     (on prépare une réforme à l'avance, elle s'applique toute seule) ;
 *   - dans chaque jeu : un ou plusieurs impôts (base au choix : CA, bénéfice,
 *     solde avant / après frais, avant / après salaires, ou somme composée),
 *     palier lu sur la même somme ou une autre, seuils « jusqu'à » ou « à partir
 *     de », un seul taux ou par tranches, montant fixe par palier, abattement,
 *     minimum, maximum, arrondi ;
 *   - la base et la lecture des paliers de plafond de salaire ;
 *   - les champs du formulaire d'impôts affichés en haut de la Compta ;
 *   - une simulation : ce que donnerait ce jeu de règles sur la semaine en
 *     cours, ou sur des montants saisis.
 *
 * Paramètres : ?regle=ID, ?nouveau=1, ?sim[...]= (simulation).
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('compta.view');

$self      = url('compta/impots.php');
$action    = url('compta/actions.php');
$canManage = TaxRules::canManage();
$old       = take_old();
$oldIn     = $old['input'];
$errors    = $old['errors'];

$regimes = TaxRules::regimes();
$inForce = TaxRules::inForceAt(now());
$isNew   = isset($_GET['nouveau']) && $canManage;
$sel     = null;
if (!$isNew) {
    $sel = isset($_GET['regle']) ? TaxRules::regime((int) $_GET['regle']) : null;
    $sel ??= $inForce ?? ($regimes[0] ?? null);
}
$selId = $sel !== null ? (int) $sel['id'] : 0;

// --- Modèle du formulaire (mêmes champs que ce qui est envoyé) ---------------------
if ($isNew) {
    $base = $inForce !== null ? $inForce['config'] : TaxRules::emptyConfig();
    $model = TaxRules::toForm(['taxes' => [TaxRules::blankTax(1)], 'cap' => $base['cap'], 'kpi' => $base['kpi']]);
    $model += ['name' => '', 'effective_from' => date('Y-m-d\T00:00', strtotime('next monday')), 'notes' => ''];
} elseif ($sel !== null) {
    $model = TaxRules::toForm($sel['config']);
    $model += ['name' => (string) $sel['name'], 'effective_from' => date('Y-m-d\TH:i', strtotime((string) $sel['effective_from'])), 'notes' => (string) ($sel['notes'] ?? '')];
} else {
    $model = null;
}
$fromOld = ($oldIn['action'] ?? '') === 'regime_save' && (int) ($oldIn['id'] ?? -1) === $selId;
if ($fromOld) {
    $model = [
        'name'           => (string) ($oldIn['name'] ?? ''),
        'effective_from' => (string) ($oldIn['effective_from'] ?? ''),
        'notes'          => (string) ($oldIn['notes'] ?? ''),
        'taxes'          => array_filter((array) ($oldIn['taxes'] ?? []), fn ($t) => is_array($t) && empty($t['_removed'])),
        'cap'            => (array) ($oldIn['cap'] ?? []),
        'kpi'            => array_filter((array) ($oldIn['kpi'] ?? []), fn ($k) => is_array($k) && empty($k['_removed'])),
    ];
}

// =============================================================================
// Morceaux de formulaire
// =============================================================================

/** Valeur texte d'un tableau de saisie. */
function tx_v(array $a, string $k, string $default = ''): string
{
    return isset($a[$k]) && is_scalar($a[$k]) ? (string) $a[$k] : $default;
}

/** Erreurs dont la clé commence par $prefix. */
function tx_errs(array $errors, string $prefix): array
{
    return array_filter($errors, fn ($k) => str_starts_with((string) $k, $prefix), ARRAY_FILTER_USE_KEY);
}

/**
 * Choix d'une somme : préréglage, ou composition libre (+ / − / ignoré).
 * $prefix : « taxes[0] », « cap », « kpi[2] » ; $field : « base » ou « lookup ».
 */
function tx_base_picker(string $prefix, string $field, string $use, array $data, bool $error = false): string
{
    $preset = tx_v($data, $field . '_preset', 'custom');
    $comps = is_array($data[$field] ?? null) ? $data[$field] : [];
    $presets = TaxRules::presetsFor($use);
    if ($preset !== 'custom' && isset($presets[$preset])) {
        $comps = [];
        foreach (TaxRules::USES[$use] as $k) {
            $comps[$k] = (string) ($presets[$preset][1][$k] ?? 0);
        }
    }
    $json = [];
    foreach ($presets as $key => [, $c]) {
        $json[$key] = $c;
    }
    $h = '<div class="tx-base' . ($error ? ' has-error' : '') . '">';
    $h .= '<select class="tx-preset" name="' . e($prefix . '[' . $field . '_preset]') . '" data-presets="' . e(json_encode($json)) . '">';
    foreach ($presets as $key => [$label]) {
        $h .= '<option value="' . e($key) . '"' . ($preset === $key ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    $h .= '<option value="custom"' . ($preset === 'custom' || !isset($presets[$preset]) ? ' selected' : '') . '>Personnalisée : je compose la somme…</option>';
    $h .= '</select>';
    $h .= '<div class="tx-comps"' . ($preset === 'custom' || !isset($presets[$preset]) ? '' : ' hidden') . '>';
    foreach (TaxRules::USES[$use] as $k) {
        [$label, $hint] = TaxRules::COMPONENTS[$k];
        $v = (int) ($comps[$k] ?? 0);
        $h .= '<label class="tx-comp" title="' . e($hint) . '"><span>' . e($label) . '</span>'
            . '<select name="' . e($prefix . '[' . $field . '][' . $k . ']') . '">'
            . '<option value="0"' . ($v === 0 ? ' selected' : '') . '>—</option>'
            . '<option value="1"' . ($v > 0 ? ' selected' : '') . '>+ ajouter</option>'
            . '<option value="-1"' . ($v < 0 ? ' selected' : '') . '>− retirer</option>'
            . '</select></label>';
    }
    $h .= '</div></div>';
    return $h;
}

function tx_select(string $name, array $options, string $value, string $class = ''): string
{
    $h = '<select name="' . e($name) . '"' . ($class !== '' ? ' class="' . e($class) . '"' : '') . '>';
    foreach ($options as $k => $label) {
        $h .= '<option value="' . e((string) $k) . '"' . ((string) $k === $value ? ' selected' : '') . '>' . e($label) . '</option>';
    }
    return $h . '</select>';
}

function tx_bracket_row(string $ti, string $bi, array $b, array $errors): string
{
    $p = 'taxes[' . $ti . '][brackets][' . $bi . ']';
    $err = fn (string $f) => isset($errors["tax.$ti.brackets.$bi.$f"]) ? ' class="has-error"' : '';
    return '<tr class="tx-bracket">'
        . '<td' . $err('threshold') . '><input type="text" inputmode="numeric" name="' . e($p . '[threshold]') . '" value="' . e(tx_v($b, 'threshold')) . '" placeholder="ex. 1 000 000"></td>'
        . '<td' . $err('rate') . '><input type="text" inputmode="decimal" name="' . e($p . '[rate]') . '" value="' . e(tx_v($b, 'rate')) . '" placeholder="ex. 10"></td>'
        . '<td' . $err('fixed') . '><input type="text" inputmode="numeric" name="' . e($p . '[fixed]') . '" value="' . e(tx_v($b, 'fixed')) . '" placeholder="0"></td>'
        . '<td class="col-actions"><button type="button" class="btn btn-small btn-ghost-danger" data-tx-remove-row>Retirer</button></td>'
        . '</tr>';
}

/** Carte d'un impôt. $i : index du formulaire (« __T__ » pour le modèle). */
function tx_tax_card(string $i, array $t, array $errors, int $n): string
{
    $p = 'taxes[' . $i . ']';
    $mine = tx_errs($errors, "tax.$i.");
    $reading = tx_v($t, 'reading', 'upto');
    $method = tx_v($t, 'method', 'single');
    $lookupOther = tx_v($t, 'lookup_mode', 'same') === 'other';
    $enabled = $i === '__T__' ? true : tx_v($t, 'enabled') === '1';
    $brackets = is_array($t['brackets'] ?? null) ? array_filter($t['brackets'], 'is_array') : [];
    $nextRow = $brackets === [] ? 0 : max(array_map('intval', array_keys($brackets))) + 1;
    ob_start();
    ?>
    <fieldset class="tx-tax card<?= $mine !== [] ? ' has-error' : '' ?>" data-tx-tax>
        <input type="hidden" name="<?= e($p) ?>[key]" value="<?= e(tx_v($t, 'key')) ?>">
        <input type="hidden" name="<?= e($p) ?>[_removed]" value="" data-tx-removed>
        <div class="tx-tax-head">
            <span class="tx-num" data-tx-num><?= $n ?></span>
            <label class="tx-name"><span class="sr-only">Nom de l'impôt</span>
                <input type="text" name="<?= e($p) ?>[name]" value="<?= e(tx_v($t, 'name')) ?>" placeholder="Nom (ex. Impôt sur le bénéfice)" maxlength="80"<?= isset($errors["tax.$i.name"]) ? ' class="has-error"' : '' ?>>
            </label>
            <label class="check tx-enabled"><input type="checkbox" name="<?= e($p) ?>[enabled]" value="1"<?= $enabled ? ' checked' : '' ?>><span>Actif</span></label>
            <span class="tx-tools">
                <button type="button" class="btn btn-small" data-tx-move="-1" title="Monter (les impôts se calculent dans l'ordre)">↑</button>
                <button type="button" class="btn btn-small" data-tx-move="1" title="Descendre">↓</button>
                <button type="button" class="btn btn-small btn-ghost-danger" data-tx-remove-card>Retirer l'impôt</button>
            </span>
        </div>
        <?php if ($mine !== []): ?>
            <ul class="tx-errors"><?php foreach ($mine as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul>
        <?php endif; ?>

        <div class="tx-grid">
            <div class="tx-block">
                <h4>1. Sur quelle somme porte l'impôt ?</h4>
                <?= tx_base_picker($p, 'base', 'tax', $t, isset($errors["tax.$i.base"])) ?>
                <p class="hint">C'est la somme multipliée par le taux. « Impôts calculés avant celui-ci » permet de déduire un impôt placé plus haut.</p>
            </div>

            <div class="tx-block" data-tx-lookup-block<?= $method === 'progressive' ? ' hidden' : '' ?>>
                <h4>2. Sur quelle somme lit-on le palier ?</h4>
                <label class="check"><input type="radio" name="<?= e($p) ?>[lookup_mode]" value="same"<?= $lookupOther ? '' : ' checked' ?> data-tx-lookup-mode><span>La même que la base imposée</span></label>
                <label class="check"><input type="radio" name="<?= e($p) ?>[lookup_mode]" value="other"<?= $lookupOther ? ' checked' : '' ?> data-tx-lookup-mode><span>Une autre somme <small>ex. le palier dépend du CA, le taux s'applique au bénéfice</small></span></label>
                <div data-tx-lookup<?= $lookupOther ? '' : ' hidden' ?>><?= tx_base_picker($p, 'lookup', 'tax', $t, isset($errors["tax.$i.lookup"])) ?></div>
            </div>

            <div class="tx-block">
                <h4><span data-tx-step-num><?= $method === 'progressive' ? '2' : '3' ?></span>. Comment se lit le barème ?</h4>
                <label>Seuils
                    <?= tx_select($p . '[reading]', TaxRules::READINGS, $reading, 'tx-reading') ?>
                </label>
                <label>Calcul
                    <?= tx_select($p . '[method]', TaxRules::METHODS, $method, 'tx-method') ?>
                </label>
                <label><span data-tx-outside-label><?= $reading === 'upto' ? 'Au-delà du dernier seuil' : 'Sous le premier seuil' ?></span>
                    <?= tx_select($p . '[outside]', ['nearest' => 'Taux du palier le plus proche', 'none' => '0 % (pas d\'impôt sur cette partie)'], tx_v($t, 'outside', 'nearest')) ?>
                </label>
            </div>
        </div>

        <div class="tx-block">
            <h4>Paliers <span class="hint-inline" data-tx-brackets-hint><?= $reading === 'upto' ? '« jusqu\'à » ce seuil (inclus)' : '« à partir de » ce seuil (inclus)' ?> · taux en % · montant fixe ajouté (forfait), facultatif · lignes vides ignorées</span></h4>
            <div class="table-wrap<?= isset($errors["tax.$i.brackets"]) ? ' has-error' : '' ?>">
                <table class="table tx-brackets">
                    <thead><tr><th data-tx-threshold-head><?= $reading === 'upto' ? 'Jusqu\'à ($)' : 'À partir de ($)' ?></th><th>Taux (%)</th><th>Montant fixe ($)</th><th class="col-actions"></th></tr></thead>
                    <tbody data-tx-brackets>
                        <?php foreach ($brackets as $j => $b): ?>
                            <?= tx_bracket_row($i, (string) $j, $b, $errors) ?>
                        <?php endforeach; ?>
                        <?= tx_bracket_row($i, (string) $nextRow, [], $errors) ?>
                    </tbody>
                </table>
            </div>
            <button type="button" class="btn btn-small" data-tx-add-row>+ Ajouter un palier</button>
        </div>

        <details class="tx-block tx-options"<?= tx_v($t, 'allowance') !== '' || tx_v($t, 'min') !== '' || tx_v($t, 'max') !== '' || tx_v($t, 'round_to', '1') !== '1' || tx_v($t, 'rounding', 'nearest') !== 'nearest' ? ' open' : '' ?>>
            <summary>Options : abattement, minimum, maximum, arrondi</summary>
            <div class="tx-grid">
                <label<?= isset($errors["tax.$i.allowance"]) ? ' class="has-error"' : '' ?>>Abattement ($)
                    <input type="text" inputmode="numeric" name="<?= e($p) ?>[allowance]" value="<?= e(tx_v($t, 'allowance')) ?>" placeholder="aucun">
                    <small>Retiré de la base avant de calculer (ex. les 500 000 premiers $ ne sont pas imposés).</small>
                </label>
                <label<?= isset($errors["tax.$i.min"]) ? ' class="has-error"' : '' ?>>Impôt minimum ($)
                    <input type="text" inputmode="numeric" name="<?= e($p) ?>[min]" value="<?= e(tx_v($t, 'min')) ?>" placeholder="aucun">
                    <span class="check"><input type="checkbox" name="<?= e($p) ?>[min_always]" value="1"<?= tx_v($t, 'min_always') === '1' ? ' checked' : '' ?>><small>Dû même si la base est nulle ou négative</small></span>
                </label>
                <label<?= isset($errors["tax.$i.max"]) ? ' class="has-error"' : '' ?>>Impôt maximum ($)
                    <input type="text" inputmode="numeric" name="<?= e($p) ?>[max]" value="<?= e(tx_v($t, 'max')) ?>" placeholder="aucun">
                </label>
                <label>Arrondi
                    <span class="input-row">
                        <?= tx_select($p . '[rounding]', TaxRules::ROUNDINGS, tx_v($t, 'rounding', 'nearest')) ?>
                        <?= tx_select($p . '[round_to]', ['1' => 'au dollar', '10' => 'à 10 $', '100' => 'à 100 $', '1000' => 'à 1 000 $'], tx_v($t, 'round_to', '1')) ?>
                    </span>
                </label>
            </div>
        </details>
    </fieldset>
    <?php
    return (string) ob_get_clean();
}

function tx_kpi_row(string $i, array $k, array $errors): string
{
    $p = 'kpi[' . $i . ']';
    $err = tx_errs($errors, "kpi.$i.") !== [];
    return '<div class="tx-kpi' . ($err ? ' has-error' : '') . '" data-tx-kpi>'
        . '<input type="hidden" name="' . e($p . '[_removed]') . '" value="" data-tx-removed>'
        . '<label>Libellé<input type="text" name="' . e($p . '[label]') . '" value="' . e(tx_v($k, 'label')) . '" maxlength="80" placeholder="ex. Bénéfice de la semaine"></label>'
        . '<label>Aide (facultatif)<input type="text" name="' . e($p . '[hint]') . '" value="' . e(tx_v($k, 'hint')) . '" maxlength="120" placeholder="petit texte sous le montant"></label>'
        . '<div class="tx-kpi-base"><span class="tx-label">Montant</span>' . tx_base_picker($p, 'base', 'kpi', $k, $err) . '</div>'
        . '<span class="tx-tools"><button type="button" class="btn btn-small" data-tx-move="-1">↑</button><button type="button" class="btn btn-small" data-tx-move="1">↓</button>'
        . '<button type="button" class="btn btn-small btn-ghost-danger" data-tx-remove-card>Retirer</button></span>'
        . '</div>';
}

// =============================================================================
// Simulation : semaine en cours et montants saisis
// =============================================================================
$week = Compta::current();
$weekR = $week !== null ? Compta::compute($week) : null;
$weekValues = $weekR !== null ? array_diff_key($weekR['values'], ['taxes_total' => true]) : array_fill_keys(TaxRules::USES['tax'], 0);
unset($weekValues['taxes_before']);
$simInput = is_array($_GET['sim'] ?? null) ? $_GET['sim'] : null;
$simValues = $weekValues;
if ($simInput !== null) {
    foreach (array_keys($simValues) as $k) {
        $raw = trim((string) ($simInput[$k] ?? ''));
        $simValues[$k] = $raw === '' ? 0 : (Compta::parseSigned($raw) ?? 0);
    }
}

render_header('Impôts', ['theme' => $account['theme']]);
render_topbar($account, 'taxes');
$statusTag = [
    'current'  => '<span class="tag tag-ok">En vigueur</span>',
    'upcoming' => '<span class="tag tag-warn">À venir</span>',
    'past'     => '<span class="tag">Ancien</span>',
];
?>
<main class="page page-wide tx-page">
    <div class="section-head">
        <div>
            <h1>Impôts et règles fiscales</h1>
            <p class="hint">Tout le calcul de l'impôt se règle ici : sur quelle somme il porte (CA, bénéfice, solde avant ou après frais et salaires…), comment se lit le barème (« jusqu'à », « à partir de », un seul taux ou par tranches), plusieurs impôts si besoin. Quand les règles du serveur changent, <strong>copie les règles actuelles, modifie la copie et donne-lui sa date d'entrée en vigueur</strong> : elle s'appliquera toute seule. Les semaines clôturées gardent leurs règles de l'époque.</p>
        </div>
        <div class="compta-head-links">
            <a class="btn" href="<?= e(url('compta/')) ?>">Retour à la semaine</a>
            <?php if ($canManage): ?>
                <a class="btn" href="<?= e(url('compta/?paliers=1')) ?>">Paliers de plafond</a>
            <?php endif; ?>
        </div>
    </div>

    <?php // --- Liste des jeux de règles ------------------------------------------------- ?>
    <section class="card">
        <div class="tx-list-head">
            <h2>Jeux de règles</h2>
            <?php if ($canManage): ?>
                <span class="tx-tools">
                    <?php if ($inForce !== null): ?>
                        <form method="post" action="<?= e($action) ?>" class="inline">
                            <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($self) ?>">
                            <input type="hidden" name="action" value="regime_duplicate"><input type="hidden" name="id" value="<?= (int) $inForce['id'] ?>">
                            <button class="btn btn-primary" type="submit">Préparer un changement (copier les règles en vigueur)</button>
                        </form>
                    <?php endif; ?>
                    <a class="btn" href="<?= e($self . '?nouveau=1') ?>">Nouvelles règles vides</a>
                </span>
            <?php endif; ?>
        </div>
        <p class="hint">Une semaine applique les règles en vigueur <strong>à sa fin</strong> (heure de coupure, ou maintenant si elle n'est pas coupée). On peut en choisir d'autres pour une semaine précise depuis son calcul.</p>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Nom</th><th>En vigueur à partir du</th><th>Statut</th><th>Impôts</th><th class="col-actions"></th></tr></thead>
                <tbody>
                    <?php if ($regimes === []): ?><tr><td colspan="5" class="hint">Aucune règle : pas d'impôt, plafond lu sur C.</td></tr><?php endif; ?>
                    <?php foreach ($regimes as $rg): ?>
                        <?php $st = TaxRules::status($rg); $taxes = array_filter($rg['config']['taxes'], fn ($t) => $t['enabled']); ?>
                        <tr<?= (int) $rg['id'] === $selId ? ' class="is-editing"' : '' ?>>
                            <td><a href="<?= e($self . '?regle=' . (int) $rg['id']) ?>"><strong><?= e($rg['name']) ?></strong></a></td>
                            <td><?= e(fmt_datetime($rg['effective_from'])) ?></td>
                            <td><?= $statusTag[$st] ?></td>
                            <td class="hint-inline wrap"><?= $taxes === [] ? 'aucun impôt' : e(implode(' · ', array_map(fn ($t) => $t['name'], $taxes))) ?></td>
                            <td class="col-actions">
                                <a class="btn btn-small" href="<?= e($self . '?regle=' . (int) $rg['id']) ?>"><?= $canManage ? 'Modifier' : 'Voir' ?></a>
                                <?php if ($canManage): ?>
                                    <form method="post" action="<?= e($action) ?>" class="inline">
                                        <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($self) ?>">
                                        <input type="hidden" name="action" value="regime_duplicate"><input type="hidden" name="id" value="<?= (int) $rg['id'] ?>">
                                        <button class="btn btn-small" type="submit">Copier</button>
                                    </form>
                                    <form method="post" action="<?= e($action) ?>" class="inline">
                                        <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($self) ?>">
                                        <input type="hidden" name="action" value="regime_delete"><input type="hidden" name="id" value="<?= (int) $rg['id'] ?>">
                                        <button class="btn btn-small btn-ghost-danger" type="submit">Supprimer</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php $trash = $canManage ? TaxRules::regimes(true) : []; ?>
        <?php if ($trash !== []): ?>
            <details class="trash">
                <summary>Règles supprimées (<?= count($trash) ?>)</summary>
                <ul class="trash-list">
                    <?php foreach ($trash as $rg): ?>
                        <li><span><?= e($rg['name']) ?> <span class="hint-inline">en vigueur à partir du <?= e(fmt_datetime($rg['effective_from'])) ?></span></span>
                            <form method="post" action="<?= e($action) ?>"><?= csrf_field() ?><input type="hidden" name="back" value="<?= e($self) ?>">
                                <input type="hidden" name="action" value="regime_restore"><input type="hidden" name="id" value="<?= (int) $rg['id'] ?>">
                                <button class="btn btn-small" type="submit">Restaurer</button></form></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </section>

    <?php if ($model !== null): ?>
        <?php
        $formErrs = $fromOld ? $errors : [];
        $taxesModel = array_values($model['taxes']);
        $taxKeys = array_keys($model['taxes']);
        ?>
        <?php // --- Éditeur --------------------------------------------------------------------- ?>
        <form class="form tx-editor" method="post" action="<?= e($action) ?>" id="tx-editor">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="regime_save">
            <input type="hidden" name="id" value="<?= $selId ?>">
            <input type="hidden" name="back" value="<?= e($isNew ? $self . '?nouveau=1' : $self . '?regle=' . $selId) ?>">

            <section class="card">
                <h2><?= $isNew ? 'Nouvelles règles' : ($canManage ? 'Modifier « ' . e($sel['name']) . ' »' : e($sel['name'])) ?>
                    <?php if ($sel !== null): ?> <?= $statusTag[TaxRules::status($sel)] ?><?php endif; ?></h2>
                <?php if ($formErrs !== []): ?>
                    <div class="notice notice-error"><strong>Les règles n'ont pas été enregistrées :</strong>
                        <ul><?php foreach ($formErrs as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul></div>
                <?php endif; ?>
                <fieldset class="tx-plain"<?= $canManage ? '' : ' disabled' ?>>
                    <div class="tx-grid">
                        <label<?= isset($formErrs['name']) ? ' class="has-error"' : '' ?>>Nom
                            <input type="text" name="name" value="<?= e($model['name']) ?>" maxlength="100" required placeholder="ex. Réforme fiscale de décembre 2026">
                        </label>
                        <label<?= isset($formErrs['effective_from']) ? ' class="has-error"' : '' ?>>En vigueur à partir du
                            <input type="datetime-local" name="effective_from" value="<?= e($model['effective_from']) ?>" required>
                            <small>S'applique aux semaines qui se terminent (coupure) après cette date.</small>
                        </label>
                    </div>
                    <label>Notes (facultatif)
                        <textarea name="notes" rows="2" maxlength="2000" placeholder="ex. annonce du gouvernement, lien vers le texte officiel…"><?= e($model['notes']) ?></textarea>
                    </label>
                </fieldset>
            </section>

            <fieldset class="tx-plain"<?= $canManage ? '' : ' disabled' ?>>
                <h2 class="section-title">Impôts <span class="hint-inline">calculés dans l'ordre puis additionnés ; l'impôt total est retiré de D pour donner le solde final</span></h2>
                <div data-tx-taxes>
                    <?php foreach ($taxesModel as $n => $t): ?>
                        <?= tx_tax_card((string) $taxKeys[$n], $t, $formErrs, $n + 1) ?>
                    <?php endforeach; ?>
                </div>
                <?php if ($taxesModel === []): ?><p class="hint" data-tx-empty>Aucun impôt : l'impôt vaut 0.</p><?php endif; ?>
                <button type="button" class="btn" data-tx-add-tax>+ Ajouter un impôt</button>

                <h2 class="section-title">Plafond de salaire <span class="hint-inline">les montants par niveau se règlent dans « Paliers de plafond »</span></h2>
                <section class="card">
                    <?php $cap = $model['cap']; ?>
                    <div class="tx-grid">
                        <div class="tx-block">
                            <h4>Somme sur laquelle on lit le palier</h4>
                            <?= tx_base_picker('cap', 'base', 'cap', $cap, isset($formErrs['cap.base'])) ?>
                            <p class="hint">Lue avant les salaires et les impôts. Par défaut : C = compte début + recettes (le solde comme si rien n'avait été dépensé).</p>
                        </div>
                        <div class="tx-block">
                            <label>Seuils des paliers de plafond
                                <?= tx_select('cap[reading]', ['from' => '« À partir de » (le dernier seuil dépassé)', 'upto' => '« Jusqu\'à » (le premier seuil atteint)'], tx_v($cap, 'reading', 'from')) ?>
                            </label>
                            <label>Hors barème (sous le premier seuil, ou au-delà du dernier)
                                <?= tx_select('cap[outside]', TaxRules::CAP_OUTSIDE, tx_v($cap, 'outside', 'nearest')) ?>
                            </label>
                        </div>
                    </div>
                </section>

                <h2 class="section-title">Formulaire d'impôts <span class="hint-inline">les champs en couleur en haut de la Compta, chacun avec son bouton « Copier »</span></h2>
                <section class="card">
                    <div data-tx-kpis>
                        <?php foreach ($model['kpi'] as $ki => $k): ?>
                            <?= tx_kpi_row((string) $ki, is_array($k) ? $k : [], $formErrs) ?>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="btn btn-small" data-tx-add-kpi>+ Ajouter un champ</button>
                </section>
            </fieldset>

            <?php if ($canManage): ?>
                <div class="tx-savebar">
                    <button class="btn btn-primary" type="submit">Enregistrer les règles</button>
                    <?php if (!$isNew): ?><a class="btn" href="<?= e($self . '?regle=' . $selId) ?>">Annuler les modifications</a><?php endif; ?>
                    <span class="hint-inline">Les semaines déjà clôturées ne changent pas. La semaine en cours se recalcule tout de suite si ces règles s'y appliquent.</span>
                </div>
            <?php endif; ?>
        </form>

        <?php // Modèles pour l'ajout de lignes (JavaScript). ?>
        <template id="tx-tpl-tax"><?= tx_tax_card('__T__', ['name' => '', 'enabled' => '1', 'base_preset' => 'D', 'reading' => 'upto', 'method' => 'single', 'outside' => 'nearest', 'brackets' => []], [], 0) ?></template>
        <template id="tx-tpl-row"><?= tx_bracket_row('__T__', '__B__', [], []) ?></template>
        <template id="tx-tpl-kpi"><?= tx_kpi_row('__K__', ['base_preset' => 'custom'], []) ?></template>

        <?php // --- Résumé et simulation (règles enregistrées) ------------------------------- ?>
        <?php if ($sel !== null && !$fromOld): ?>
            <?php
            $cfg = $sel['config'];
            [$simE, $simD] = TaxRules::computeAll($cfg, $simValues);
            $simCap = TaxRules::evaluate($cfg['cap']['base'], $simValues);
            $Dsim = TaxRules::evaluate(TaxRules::PRESETS['D'][1], $simValues);
            $byKey = [];
            foreach ($cfg['taxes'] as $t) {
                $byKey[$t['key']] = $t;
            }
            ?>
            <section class="card tx-sim" id="simulation">
                <h2>Simulation avec « <?= e($sel['name']) ?> »</h2>
                <p class="hint">Rien n'est enregistré. Les montants sont pré-remplis avec la semaine en cours<?= $week !== null ? ' (' . e(Compta::shortLabel($week)) . ')' : '' ?> ; change-les pour tester un autre cas. Les salaires sont pris tels quels : le plafond n'est pas recalculé.</p>
                <form method="get" action="<?= e($self) ?>#simulation" class="form">
                    <input type="hidden" name="regle" value="<?= $selId ?>">
                    <div class="tx-sim-grid">
                        <?php foreach ($simValues as $k => $v): ?>
                            <label><?= e(TaxRules::COMPONENTS[$k][0]) ?>
                                <input type="text" inputmode="numeric" name="sim[<?= e($k) ?>]" value="<?= e((string) $v) ?>">
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <button class="btn" type="submit">Calculer</button>
                    <?php if ($simInput !== null): ?><a class="btn" href="<?= e($self . '?regle=' . $selId) ?>#simulation">Reprendre la semaine en cours</a><?php endif; ?>
                </form>
                <div class="table-wrap">
                    <table class="table calc-table">
                        <tbody>
                            <tr><th>Base du plafond</th><td class="num"><?= e(Compta::fmtSigned($simCap)) ?></td><td class="hint-inline wrap"><?= e(TaxRules::describeBase($cfg['cap']['base'], true)) ?></td></tr>
                            <tr><th>D. Solde après frais et salaires</th><td class="num"><?= e(Compta::fmtSigned($Dsim)) ?></td><td class="hint-inline"></td></tr>
                            <?php if ($simD === []): ?>
                                <tr><th>Impôts</th><td class="num">0 $</td><td class="hint-inline">aucun impôt actif</td></tr>
                            <?php endif; ?>
                            <?php foreach ($simD as $d): ?>
                                <tr><th><?= e($d['name']) ?></th><td class="num"><?= e(fmt_amount($d['amount'])) ?></td>
                                    <td class="hint-inline wrap">base <?= e(Compta::fmtSigned($d['base'])) ?> · <?= e(TaxRules::describeResult($d, $byKey[$d['key']])) ?></td></tr>
                                <?php foreach ($d['slices'] as [$lo, $hi, $rate, $amt]): ?>
                                    <tr class="tx-slice"><th>tranche <?= e(fmt_amount($lo)) ?> → <?= e(fmt_amount($hi)) ?></th><td class="num"><?= e(fmt_amount($amt)) ?></td><td class="hint-inline"><?= e(TaxRules::fmtRate($rate)) ?></td></tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            <tr class="calc-key"><th>Total des impôts</th><td class="num"><?= e(fmt_amount($simE)) ?></td><td class="hint-inline"></td></tr>
                            <tr class="calc-final"><th>Solde final</th><td class="num"><?= e(Compta::fmtSigned($Dsim - $simE)) ?></td><td class="hint-inline">D − impôts</td></tr>
                        </tbody>
                    </table>
                </div>
                <?php if ($weekR !== null && $simInput === null): ?>
                    <p class="hint">Règles appliquées en ce moment à la semaine en cours : « <?= e((string) ($weekR['params']['regime']['name'] ?? '?')) ?> » — impôt <?= e(fmt_amount($weekR['E'])) ?>.
                        <?php if (($weekR['params']['regime']['id'] ?? null) !== $selId): ?>Avec ces règles-ci : <strong><?= e(fmt_amount($simE)) ?></strong> (<?= $simE - $weekR['E'] >= 0 ? '+' : '−' ?><?= e(fmt_amount(abs($simE - $weekR['E']))) ?>).<?php endif; ?></p>
                <?php endif; ?>
                <h3>Résumé des règles</h3>
                <ul class="tx-summary">
                    <?php foreach ($cfg['taxes'] as $t): ?>
                        <li><strong><?= e($t['name']) ?></strong><?= $t['enabled'] ? '' : ' <span class="tag tag-mini">désactivé</span>' ?> — <?= e(TaxRules::describeTax($t)) ?></li>
                    <?php endforeach; ?>
                    <li><strong>Plafond de salaire</strong> — lu sur : <?= e(TaxRules::describeBase($cfg['cap']['base'], true)) ?> · seuils « <?= $cfg['cap']['reading'] === 'upto' ? 'jusqu\'à' : 'à partir de' ?> » · hors barème : <?= e(mb_strtolower(TaxRules::CAP_OUTSIDE[$cfg['cap']['outside']])) ?></li>
                </ul>
            </section>
        <?php endif; ?>
    <?php endif; ?>

    <section class="card tx-help">
        <h2>Aide : les différents systèmes</h2>
        <dl class="kv">
            <dt>« Jusqu'à »</dt><dd>Paliers 10 000 → 5 %, 25 000 → 10 %. Une base de 20 000 tombe dans « jusqu'à 25 000 » : 10 %.</dd>
            <dt>« À partir de »</dt><dd>Paliers 0 → 5 %, 10 000 → 10 %. Une base de 20 000 a dépassé 10 000 : 10 %.</dd>
            <dt>Un seul taux</dt><dd>Le taux du palier atteint s'applique à toute la base : 20 000 × 10 % = 2 000.</dd>
            <dt>Par tranches</dt><dd>Chaque tranche à son taux (comme l'impôt sur le revenu) : avec 0 → 5 % et 10 000 → 10 %, une base de 20 000 donne 10 000 × 5 % + 10 000 × 10 % = 1 500.</dd>
            <dt>Montant fixe</dt><dd>Ajouté à l'impôt quand le palier est atteint. Pour un forfait pur : taux 0 et un montant fixe.</dd>
            <dt>Taux unique</dt><dd>Un seul palier : seuil 0, le taux, et « au-delà : palier le plus proche ».</dd>
            <dt>Palier lu ailleurs</dt><dd>Ex. le taux dépend du CA mais s'applique au bénéfice : base = bénéfice, palier lu sur le CA.</dd>
            <dt>Plusieurs impôts</dt><dd>Ex. une taxe sur le CA et un impôt sur le bénéfice : ajoute deux impôts. Le second peut déduire le premier (« Impôts calculés avant celui-ci »).</dd>
        </dl>
    </section>
</main>
<script src="<?= e(asset_url('assets/js/impots.js')) ?>" defer></script>
<?php
render_footer();
