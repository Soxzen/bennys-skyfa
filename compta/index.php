<?php
/**
 * Page Compta (compta.view) : une semaine à la fois.
 *
 *   - En haut : les étapes (ouverte → coupée → vérification → clôturée) et
 *     l'action de l'étape en cours ; puis les champs du formulaire d'impôts
 *     en couleur vive, chacun avec un bouton « copier ».
 *   - Calcul A → F, saisie du CA (seul chiffre saisi à la main) et du solde réel.
 *   - Salaires : un clic ouvre le détail (prime fixe, bonus, montant forcé).
 *   - Contrats de la semaine et dépenses (fixes, exceptionnelles, dons) avec la case « payé ».
 *
 * Paramètres : ?semaine=ID, ?salaire=ID (panneau), ?paliers=1, ?depenses_fixes=1, ?rouvrir=1.
 * Les actions passent par compta/actions.php.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account = Auth::requireAccess();
Permissions::require('compta.view');

$self    = url('compta/');
$action  = url('compta/actions.php');
$current = Compta::current();
$old     = take_old();
$oldIn   = $old['input'];
$errors  = $old['errors'];

/** Valeur gardée d'un formulaire en erreur, sinon valeur par défaut. */
$oldVal = function (string $act, string $field, string $default = '', int $id = 0) use ($oldIn): string {
    if (($oldIn['action'] ?? '') === $act && (int) ($oldIn['id'] ?? 0) === $id && isset($oldIn[$field]) && is_string($oldIn[$field])) {
        return $oldIn[$field];
    }
    return $default;
};
$err = fn (string $field): string => isset($errors[$field]) ? '<span class="field-error">' . e($errors[$field]) . '</span>' : '';
$hasErr = fn (string $field): string => isset($errors[$field]) ? ' class="has-error"' : '';

// =============================================================================
// Compta pas encore démarrée
// =============================================================================
if ($current === null) {
    render_header('Compta', ['theme' => $account['theme']]);
    render_topbar($account, 'compta');
    $defStart = date('Y-m-d\T00:00', strtotime('monday this week'));
    ?>
    <main class="page page-narrow">
        <div class="card">
            <h1>Démarrer la compta</h1>
            <p>Les anciennes semaines du tableur ne sont pas reprises : on démarre avec le solde du compte au début de la première semaine.</p>
            <?php if (Permissions::can('compta.close_week')): ?>
                <form class="form" method="post" action="<?= e($action) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="start">
                    <input type="hidden" name="back" value="<?= e($self) ?>">
                    <label<?= $hasErr('starts_at') ?>>Début de la première semaine
                        <input type="datetime-local" name="starts_at" required value="<?= e($oldVal('start', 'starts_at', $defStart)) ?>" max="<?= e(date('Y-m-d\TH:i')) ?>">
                        <small>Les heures pointées à partir de ce moment comptent pour cette semaine.</small>
                        <?= $err('starts_at') ?>
                    </label>
                    <label<?= $hasErr('opening_balance') ?>>Solde du compte à ce moment-là
                        <input type="text" name="opening_balance" inputmode="numeric" required value="<?= e($oldVal('start', 'opening_balance', Settings::get('starting_balance', '0') ?? '0')) ?>" placeholder="ex. 1 230 515">
                        <?= $err('opening_balance') ?>
                    </label>
                    <button class="btn btn-primary" type="submit">Ouvrir la première semaine</button>
                </form>
            <?php else: ?>
                <p class="hint">Un gradé qui peut clôturer les semaines doit démarrer la compta.</p>
            <?php endif; ?>
        </div>
    </main>
    <?php
    render_footer();
    exit;
}

// =============================================================================
// Semaine affichée
// =============================================================================
$week = isset($_GET['semaine']) ? (Compta::week((int) $_GET['semaine']) ?? $current) : $current;
$wid = (int) $week['id'];
if (!Compta::isClosed($week)) {
    Compta::ensureFixedLines($wid);
}
$r        = Compta::compute($week);
$status   = (string) $week['status'];
$editable = Compta::isEditable($week);
$prev     = Compta::previous($week);
$next     = Compta::next($week);
$weekUrl  = fn (int $id, array $extra = []) => $self . '?' . http_build_query(['semaine' => $id] + $extra);
$back     = $weekUrl($wid);
$hidden   = csrf_field() . '<input type="hidden" name="week_id" value="' . $wid . '"><input type="hidden" name="back" value="' . e($back) . '">';
$money    = $r['money'];
$kpi      = $r['kpi'];
$nowLocal = date('Y-m-d\TH:i');
$local    = fn (?string $dt) => $dt ? date('Y-m-d\TH:i', strtotime($dt)) : '';
$who      = fn (?array $row) => $row === null ? '' : (string) (($row['discord_global_name'] ?? '') ?: ($row['discord_username'] ?? ''));
$fmtS     = fn (int $v) => Compta::fmtSigned($v);

$canEdit      = $editable && Permissions::can('compta.edit');
$canPayC      = $editable && Permissions::can('compta.contracts_pay');
$canPayE      = $editable && Permissions::can('compta.expenses_pay');
$canManageE   = $editable && Permissions::can('compta.expenses_manage');
$canBrackets  = Compta::canManageBrackets();
$canFixed     = Compta::canManageFixed();

// Panneaux.
$drawer = null;
if (isset($_GET['salaire'])) {
    $drawer = 'salary';
} elseif (isset($_GET['paliers'])) {
    $drawer = 'brackets';
} elseif (isset($_GET['depenses_fixes'])) {
    $drawer = 'fixed';
} elseif (isset($_GET['rouvrir']) && Compta::isClosed($week)) {
    $drawer = 'reopen';
}
$drawerFlashes = $drawer !== null ? take_flashes() : [];

/** Bouton « payé » / « non payé » d'une ligne. */
function compta_paid_button(bool $paid, bool $can, string $form, string $title = ''): string
{
    if (!$can) {
        return $paid
            ? '<span class="paid-state is-paid" title="' . e($title) . '">Payé</span>'
            : '<span class="paid-state">Non payé</span>';
    }
    return $form;
}

/** Montant affiché, ou tiret si nul. */
function compta_amount_or_dash(int $v): string
{
    return $v === 0 ? '<span class="muted">—</span>' : e(fmt_amount($v));
}

render_header('Compta', ['theme' => $account['theme']]);
render_topbar($account, 'compta');
$steps = ['open' => 'Ouverte', 'cut' => 'Coupée', 'verifying' => 'Vérification', 'closed' => 'Clôturée'];
$stepKeys = array_keys($steps);
$stepIndex = array_search($status, $stepKeys, true);
$unpaid = Compta::unpaid();
$lateCount = array_sum(array_map(fn ($u) => $u['late'], $unpaid));
?>
<main class="page page-wide compta-page">
    <div class="section-head">
        <div>
            <h1>Compta</h1>
            <p class="hint">Le seul chiffre saisi à la main est le <strong>CA des factures clients</strong> ; tout le reste est calculé. Seul ce qui est coché « payé » compte, dans la semaine où c'est coché.</p>
        </div>
        <div class="compta-head-links">
            <a class="btn" href="<?= e(url('compta/contrats.php')) ?>">Contrats<?php if ($lateCount > 0): ?> <span class="count count-alert"><?= $lateCount ?></span><?php endif; ?></a>
            <a class="btn" href="<?= e(url('compta/impots.php')) ?>">Impôts</a>
            <a class="btn" href="<?= e($weekUrl($wid, ['paliers' => 1])) ?>">Paliers de plafond</a>
            <?php if ($canFixed): ?>
                <a class="btn" href="<?= e($weekUrl($wid, ['depenses_fixes' => 1])) ?>">Dépenses fixes</a>
            <?php endif; ?>
        </div>
    </div>

    <?php // --- Navigation entre semaines ------------------------------------------ ?>
    <nav class="hours-nav compta-nav" aria-label="Semaine">
        <?php if ($prev !== null): ?>
            <a class="btn btn-small" href="<?= e($weekUrl((int) $prev['id'])) ?>" aria-label="Semaine précédente">‹</a>
        <?php endif; ?>
        <strong class="hours-week"><?= e(Compta::label($week)) ?></strong>
        <span class="wk-status wk-<?= e($status) ?>"><?= e(Compta::STATUS_LABELS[$status]) ?></span>
        <?php if ($next !== null): ?>
            <a class="btn btn-small" href="<?= e($weekUrl((int) $next['id'])) ?>" aria-label="Semaine suivante">›</a>
            <a class="btn btn-small" href="<?= e($self) ?>">Semaine en cours</a>
        <?php endif; ?>
        <details class="compta-weeks">
            <summary class="btn btn-small">Toutes les semaines</summary>
            <ul>
                <?php foreach (Compta::weeks() as $w): ?>
                    <li<?= (int) $w['id'] === $wid ? ' class="active"' : '' ?>>
                        <a href="<?= e($weekUrl((int) $w['id'])) ?>"><?= e(Compta::label($w)) ?></a>
                        <span class="wk-status wk-<?= e($w['status']) ?>"><?= e(Compta::STATUS_LABELS[$w['status']]) ?></span>
                        <?php if ($w['status'] === 'closed'): ?><span class="hint-inline"><?= e($fmtS((int) $w['final_balance'])) ?></span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    </nav>

    <?php // --- Étapes et action de l'étape -------------------------------------------- ?>
    <section class="card compta-stage">
        <ol class="steps compta-steps">
            <?php foreach ($stepKeys as $i => $k): ?>
                <li class="<?= $i < $stepIndex || $status === 'closed' ? 'done' : ($i === $stepIndex ? 'current' : '') ?>"><span><?= $i + 1 ?></span><?= e($steps[$k]) ?></li>
            <?php endforeach; ?>
        </ol>

        <?php if ($status === 'open'): ?>
            <div class="stage-body">
                <div>
                    <h2>Semaine ouverte</h2>
                    <p class="hint">Les heures pointées depuis le <?= e(fmt_datetime($week['starts_at'])) ?> comptent pour cette semaine. Quand le pointage s'arrête, appuie sur « Arrêt du pointage » : les heures d'après compteront pour la semaine suivante, et les employés peuvent rester en service sans rien faire.</p>
                </div>
                <?php if (Permissions::can('compta.cut_week')): ?>
                    <form class="form inline-form" method="post" action="<?= e($action) ?>">
                        <?= $hidden ?>
                        <input type="hidden" name="action" value="cut">
                        <label<?= $hasErr('cut_at') ?>>Heure de coupure
                            <input type="datetime-local" name="cut_at" value="<?= e($oldVal('cut', 'cut_at', $nowLocal)) ?>" max="<?= e($nowLocal) ?>" min="<?= e($local($week['starts_at'])) ?>">
                            <?= $err('cut_at') ?>
                        </label>
                        <button class="btn btn-primary" type="submit">Arrêt du pointage</button>
                    </form>
                <?php endif; ?>
            </div>

        <?php elseif ($status === 'cut'): ?>
            <div class="stage-body">
                <div>
                    <h2>Pointage arrêté le <?= e(fmt_datetime($week['cut_at'])) ?></h2>
                    <p class="hint">Remplis maintenant les primes fixes, les bonus, les cases « payé », le CA et le solde réel. L'heure de coupure reste modifiable.<?= $week['reopened_at'] ? ' <strong>Semaine rouverte le ' . e(fmt_datetime($week['reopened_at'])) . '.</strong>' : '' ?></p>
                </div>
                <div class="stage-actions">
                    <?php if (Permissions::can('compta.cut_week')): ?>
                        <details class="g-details stage-details"<?= ($oldIn['action'] ?? '') === 'cut_update' ? ' open' : '' ?>>
                            <summary class="btn btn-small">Modifier l'heure de coupure</summary>
                            <form class="form" method="post" action="<?= e($action) ?>">
                                <?= $hidden ?>
                                <input type="hidden" name="action" value="cut_update">
                                <label<?= $hasErr('cut_at') ?>>Nouvelle heure
                                    <input type="datetime-local" name="cut_at" required value="<?= e($oldVal('cut_update', 'cut_at', $local($week['cut_at']))) ?>" max="<?= e($nowLocal) ?>" min="<?= e($local($week['starts_at'])) ?>">
                                    <?= $err('cut_at') ?>
                                </label>
                                <button class="btn btn-primary btn-small" type="submit">Enregistrer</button>
                            </form>
                            <?php if ($next === null): ?>
                                <form method="post" action="<?= e($action) ?>" class="stage-cancel">
                                    <?= $hidden ?>
                                    <input type="hidden" name="action" value="cut_cancel">
                                    <button class="btn btn-small btn-ghost-danger" type="submit">Annuler la coupure</button>
                                    <small class="hint">La semaine redevient ouverte ; les saisies restent.</small>
                                </form>
                            <?php endif; ?>
                        </details>
                    <?php endif; ?>
                    <?php if (Permissions::can('compta.close_week')): ?>
                        <form method="post" action="<?= e($action) ?>">
                            <?= $hidden ?>
                            <input type="hidden" name="action" value="verify">
                            <button class="btn btn-primary" type="submit">Vérifier avant de clôturer</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

        <?php elseif ($status === 'verifying'): ?>
            <?php $checks = Compta::checks($week); $blocking = Compta::hasBlocking($checks); ?>
            <div class="stage-verify">
                <div>
                    <h2>Vérification avant clôture</h2>
                    <ul class="checklist">
                        <?php foreach ($checks as $c): ?>
                            <li class="<?= $c['level'] === 'ok' ? 'ok' : ($c['level'] === 'error' ? 'ko' : 'warn') ?>">
                                <strong><?= $c['level'] === 'ok' ? '✓' : ($c['level'] === 'error' ? '✗' : '!') ?></strong><?= e($c['text']) ?>
                                <?php foreach ($c['items'] as $item): ?><small><?= e($item) ?></small><?php endforeach; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <div class="recap">
                    <h3>Récapitulatif</h3>
                    <dl class="kv">
                        <dt>Période</dt><dd><?= e(Compta::label($week)) ?></dd>
                        <dt>Recettes</dt><dd><?= e(fmt_amount($money['revenue'])) ?></dd>
                        <dt>Dépenses</dt><dd><?= e(fmt_amount($money['expenses'])) ?></dd>
                        <dt>Salaires versés</dt><dd><?= e(fmt_amount($r['salaries_paid'])) ?> <span class="hint-inline">(<?= count($r['rows']) ?> employés)</span></dd>
                        <dt>Impôt<?= count($r['taxes']) > 1 ? 's' : '' ?></dt><dd><?= e(fmt_amount($r['E'])) ?> <span class="hint-inline"><?= count($r['taxes']) > 1 ? e(implode(' + ', array_map(fn ($d) => $d['name'] . ' ' . fmt_amount((int) $d['amount']), $r['taxes']))) : e(Compta::fmtRate($r['tax_rate'])) ?></span></dd>
                        <dt>Règles fiscales</dt><dd><?= e((string) ($r['params']['regime']['name'] ?? '—')) ?></dd>
                        <dt>Solde final</dt><dd class="big"><?= e($fmtS($r['F'])) ?></dd>
                    </dl>
                    <?php if (Permissions::can('compta.close_week')): ?>
                        <form class="form" method="post" action="<?= e($action) ?>">
                            <?= $hidden ?>
                            <input type="hidden" name="action" value="close">
                            <label class="check<?= isset($errors['confirm']) ? ' has-error' : '' ?>">
                                <input type="checkbox" name="confirm" value="1"<?= $blocking ? ' disabled' : '' ?>>
                                <span>J'ai relu : je clôture la semaine. Tout sera figé et la semaine suivante s'ouvrira.</span>
                            </label>
                            <?= $err('confirm') ?>
                            <div class="stage-actions">
                                <button class="btn btn-primary" type="submit"<?= $blocking ? ' disabled' : '' ?>>Clôturer la semaine</button>
                            </div>
                        </form>
                    <?php endif; ?>
                    <form method="post" action="<?= e($action) ?>">
                        <?= $hidden ?>
                        <input type="hidden" name="action" value="verify_back">
                        <button class="btn btn-small" type="submit">Revenir à la saisie</button>
                    </form>
                </div>
            </div>

        <?php else: ?>
            <?php
            $closer = $week['closed_by'] ? Database::fetch('SELECT discord_global_name, discord_username FROM accounts WHERE id = ?', [(int) $week['closed_by']]) : null;
            $blocker = Compta::reopenBlocker($week);
            ?>
            <div class="stage-body">
                <div>
                    <h2>Semaine clôturée</h2>
                    <p class="hint">Clôturée le <?= e(fmt_datetime($week['closed_at'])) ?><?= $closer ? ' par ' . e($who($closer)) : '' ?>. Tout est figé, avec les réglages de l'époque (taux, quotas, paliers).</p>
                </div>
                <div class="stage-actions">
                    <?php if (Permissions::can('compta.export_pdf')): ?>
                        <a class="btn btn-primary" href="<?= e(url('compta/pdf.php?semaine=' . $wid)) ?>">Exporter en PDF</a>
                    <?php endif; ?>
                    <?php if (Permissions::can('compta.reopen_week')): ?>
                        <?php if ($blocker === null): ?>
                            <a class="btn" href="<?= e($weekUrl($wid, ['rouvrir' => 1])) ?>">Rouvrir…</a>
                        <?php else: ?>
                            <span class="hint-inline" title="<?= e($blocker) ?>">Réouverture : <?= e($blocker) ?></span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($r['a_source'] === 'provisional'): ?>
        <p class="notice">La semaine précédente est rouverte : le compte de début de semaine est <strong>provisoire</strong> (<?= e($fmtS($r['A'])) ?>). Il sera mis à jour quand elle sera de nouveau clôturée.</p>
    <?php endif; ?>
    <?php if ($r['params']['frozen'] && !Compta::isClosed($week)): ?>
        <p class="notice">Semaine rouverte : elle se calcule avec les réglages de l'époque (<?= e(fmt_datetime($r['params']['taken_at'] ?? null)) ?>), pas avec les réglages actuels.</p>
    <?php endif; ?>

    <?php // --- KPI : formulaire d'impôts ------------------------------------------------- ?>
    <section class="kpi-band" aria-label="Formulaire d'impôts">
        <?php
        // Champs paramétrés dans les règles fiscales (page Impôts → Formulaire d'impôts).
        $fields = array_map(fn ($f) => [$f['label'], $f['value'], $f['hint']], $r['kpi_fields']);
        foreach ($fields as [$label, $value, $hint]):
        ?>
            <div class="kpi">
                <span class="kpi-label"><?= e($label) ?></span>
                <strong class="kpi-value"><?= e($fmtS((int) $value)) ?></strong>
                <span class="kpi-foot">
                    <small><?= e($hint) ?></small>
                    <button class="btn btn-small btn-copy" type="button" data-copy="<?= e((string) $value) ?>">Copier</button>
                </span>
            </div>
        <?php endforeach; ?>
    </section>
    <ul class="kpi-stats">
        <li><span>Total d'heures</span><strong><?= e(fmt_minutes($kpi['minutes'])) ?></strong></li>
        <li><span>Employés ayant pointé</span><strong><?= (int) $kpi['workers'] ?></strong></li>
        <li><span>Moyenne par employé</span><strong><?= $kpi['workers'] > 0 ? e(fmt_minutes($kpi['average'])) : '—' ?></strong></li>
        <li><span>Impôt</span><strong><?= e(fmt_amount($kpi['tax'])) ?></strong></li>
        <li><span>Solde final</span><strong><?= e($fmtS($kpi['final'])) ?></strong></li>
        <li><span>Variation du compte</span><strong class="<?= $kpi['variation'] < 0 ? 'text-danger' : 'text-success' ?>"><?= ($kpi['variation'] > 0 ? '+' : '') . e($fmtS($kpi['variation'])) ?></strong></li>
    </ul>

    <?php // --- Calcul et saisie --------------------------------------------------------------- ?>
    <div class="compta-grid">
        <section class="card">
            <h2>Calcul de la semaine</h2>
            <table class="table calc-table">
                <tbody>
                    <tr><th>A. Compte début de semaine<?= $r['a_source'] === 'manual' ? ' <span class="tag tag-warn tag-mini">manuel</span>' : '' ?></th><td class="num"><?= e($fmtS($r['A'])) ?></td>
                        <td class="hint-inline wrap"><?= $r['a_source'] === 'manual' ? 'saisi à la main (calculé : ' . e($fmtS((int) Compta::openingBalanceAuto($week)[0])) . ') · ' . e((string) ($week['opening_balance_reason'] ?? '')) : ($r['a_source'] === 'start' ? 'solde de départ' : ($r['a_source'] === 'provisional' ? 'provisoire' : 'solde final de la semaine précédente')) ?></td></tr>
                    <tr><th>+ Recettes</th><td class="num"><?= e(fmt_amount($money['revenue'])) ?></td>
                        <td class="hint-inline">CA <?= e(fmt_amount($money['invoices'])) ?> + contrats reçus <?= e(fmt_amount($money['contracts_in'])) ?></td></tr>
                    <tr><th>− Dépenses</th><td class="num"><?= e(fmt_amount($money['expenses'])) ?></td>
                        <td class="hint-inline">contrats <?= e(fmt_amount($money['contracts_out'])) ?> · fixes <?= e(fmt_amount($money['fixed'])) ?> · exceptionnelles <?= e(fmt_amount($money['exceptional'])) ?> · dons <?= e(fmt_amount($money['donations'])) ?></td></tr>
                    <?php if ($r['real_applied']): ?>
                        <tr class="calc-cash-error"><th><?= $r['cash_error'] >= 0 ? '+' : '−' ?> Erreur de caisse</th><td class="num"><?= e(fmt_amount(abs((int) $r['cash_error']))) ?></td>
                            <td class="hint-inline wrap">solde réel en jeu − solde calculé (<?= e($fmtS((int) $r['B_calc'])) ?>) · <?= e((string) $week['real_balance_reason']) ?></td></tr>
                    <?php endif; ?>
                    <tr class="calc-key"><th>B. Solde théorique<?= $r['real_applied'] ? ' <span class="tag tag-warn tag-mini">solde réel</span>' : '' ?></th><td class="num"><?= e($fmtS($r['B'])) ?></td><td class="hint-inline"><?= $r['real_applied'] ? 'solde réel en jeu appliqué (calculé : ' . e($fmtS((int) $r['B_calc'])) . ')' : 'sans les salaires' ?></td></tr>
                    <?php
                    $fiscal = $r['params']['fiscal'];
                    $capUpto = ($fiscal['cap']['reading'] ?? 'from') === 'upto';
                    $cb = $r['cap_bracket'];
                    $capHint = $cb === null ? 'aucun palier : pas de plafond'
                        : ($cb['threshold'] === null ? 'hors barème : plafond à 0 $'
                            : 'palier ' . ($capUpto ? 'jusqu\'à ' : 'dès ') . fmt_amount((int) $cb['threshold']) . (!empty($cb['outside']) ? ($capUpto ? ' (au-delà du dernier seuil : le plus proche)' : ' (sous le premier seuil : plus petite tranche)') : ''));
                    $capBaseTxt = TaxRules::describeBase($fiscal['cap']['base'], true);
                    ?>
                    <tr class="calc-key"><th>C. Base du plafond</th><td class="num"><?= e($fmtS($r['C'])) ?></td>
                        <td class="hint-inline wrap"><?= e($capHint) ?><?= TaxRules::presetOf($fiscal['cap']['base'], 'cap') !== 'C' ? ' · lue sur : ' . e($capBaseTxt) : '' ?></td></tr>
                    <tr><th>− Salaires versés</th><td class="num"><?= e(fmt_amount($r['salaries_paid'])) ?></td>
                        <td class="hint-inline"><?= $r['surplus'] > 0 ? 'surplus au-delà des plafonds, resté dans le compte : ' . e(fmt_amount($r['surplus'])) : 'aucun surplus' ?></td></tr>
                    <tr class="calc-key"><th>D. Solde après frais et salaires</th><td class="num"><?= e($fmtS($r['D'])) ?></td>
                        <td class="hint-inline">B − salaires versés</td></tr>
                    <?php
                    $regime = $r['params']['regime'];
                    $taxConf = [];
                    foreach ($fiscal['taxes'] as $t) {
                        $taxConf[$t['key']] = $t;
                    }
                    $canPickRegime = $canBrackets && $editable && empty($r['params']['frozen']);
                    ?>
                    <tr><th>− E. Impôt<?= count($r['taxes']) > 1 ? 's' : '' ?></th><td class="num"><?= e(fmt_amount($r['E'])) ?></td>
                        <td class="hint-inline wrap">
                            <?php if ($canPickRegime): ?>
                                <form method="post" action="<?= e($action) ?>" class="regime-pick">
                                    <?= $hidden ?><input type="hidden" name="action" value="week_regime">
                                    <span>Règles :</span>
                                    <select name="tax_regime_id" onchange="this.form.submit()" aria-label="Règles fiscales de la semaine">
                                        <?php $autoR = TaxRules::inForceAt(Compta::endOf($week)); ?>
                                        <option value="0"<?= ($regime['source'] ?? '') !== 'forced' ? ' selected' : '' ?>>Automatique<?= $autoR !== null ? ' (' . e($autoR['name']) . ')' : '' ?></option>
                                        <?php foreach (TaxRules::regimes() as $rg): ?>
                                            <option value="<?= (int) $rg['id'] ?>"<?= ($regime['source'] ?? '') === 'forced' && (int) $regime['id'] === (int) $rg['id'] ? ' selected' : '' ?>><?= e($rg['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <noscript><button class="btn btn-small" type="submit">OK</button></noscript>
                                </form>
                            <?php else: ?>
                                règles : <a href="<?= e(url('compta/impots.php' . (!empty($regime['id']) ? '?regle=' . (int) $regime['id'] : ''))) ?>"><?= e((string) ($regime['name'] ?? '—')) ?></a><?= ($regime['source'] ?? '') === 'frozen' ? ' (de l\'époque)' : (($regime['source'] ?? '') === 'forced' ? ' (choisies pour cette semaine)' : '') ?>
                            <?php endif; ?>
                            <?php if ($r['taxes'] === []): ?> · aucun impôt actif<?php endif; ?>
                        </td></tr>
                    <?php foreach ($r['taxes'] as $d): ?>
                        <tr class="compta-taxline"><th><?= e($d['name']) ?></th><td class="num"><?= e(fmt_amount((int) $d['amount'])) ?></td>
                            <td class="hint-inline wrap">base <?= e($fmtS((int) $d['base'])) ?><?= isset($taxConf[$d['key']]) ? ' · ' . e(TaxRules::describeResult($d, $taxConf[$d['key']])) : (empty($d['notes']) ? '' : ' · ' . e(implode(' · ', $d['notes']))) ?></td></tr>
                    <?php endforeach; ?>
                    <tr class="calc-final"><th>F. Solde final</th><td class="num"><?= e($fmtS($r['F'])) ?></td><td class="hint-inline">D − impôt<?= count($r['taxes']) > 1 ? 's' : '' ?></td></tr>
                </tbody>
            </table>
        </section>

        <section class="card">
            <h2>Saisie</h2>
            <?php if ($canEdit): ?>
                <form class="form" method="post" action="<?= e($action) ?>">
                    <?= $hidden ?>
                    <input type="hidden" name="action" value="revenue">
                    <label<?= $hasErr('revenue_invoices') ?>>CA des factures clients
                        <span class="input-row">
                            <input type="text" name="revenue_invoices" inputmode="numeric" required value="<?= e($oldVal('revenue', 'revenue_invoices', (string) $week['revenue_invoices'])) ?>">
                            <button class="btn btn-primary" type="submit">Enregistrer</button>
                        </span>
                        <?= $err('revenue_invoices') ?>
                    </label>
                </form>
                <form class="form" method="post" action="<?= e($action) ?>">
                    <?= $hidden ?>
                    <input type="hidden" name="action" value="real_balance">
                    <label<?= $hasErr('real_balance') ?>>Solde réel en jeu <span class="hint-inline">(facultatif)</span>
                        <span class="input-row">
                            <input type="text" name="real_balance" inputmode="numeric" value="<?= e($oldVal('real_balance', 'real_balance', $week['real_balance'] === null ? '' : (string) $week['real_balance'])) ?>" placeholder="ce qu'affiche le compte en jeu">
                            <button class="btn" type="submit">Enregistrer</button>
                        </span>
                        <?= $err('real_balance') ?>
                    </label>
                </form>
                <?php if (Permissions::can('compta.force_amount')): ?>
                    <?php $openingForced = Compta::openingForced($week); $openingAuto = Compta::openingBalanceAuto($week)[0]; ?>
                    <details class="g-form g-details"<?= in_array($oldIn['action'] ?? '', ['opening_set', 'opening_reset'], true) ? ' open' : '' ?>>
                        <summary><strong>Modifier le compte de début de semaine</strong>
                            <span class="hint-inline"><?= $openingForced ? 'A saisi à la main : ' . e($fmtS($r['A'])) : 'A = ' . e($fmtS($r['A'])) . ' (automatique)' ?></span></summary>
                        <form class="form" method="post" action="<?= e($action) ?>">
                            <?= $hidden ?>
                            <input type="hidden" name="action" value="opening_set">
                            <label<?= $hasErr('opening_balance_forced') ?>>Compte de début (A)
                                <input type="text" name="opening_balance_forced" inputmode="numeric" required value="<?= e($oldVal('opening_set', 'opening_balance_forced', $openingForced ? (string) $week['opening_balance_forced'] : (string) $openingAuto)) ?>">
                                <small>Calculé automatiquement : <?= e($fmtS((int) $openingAuto)) ?>. Le montant saisi remplace ce calcul ; toute la semaine est recalculée à partir de lui.</small>
                                <?= $err('opening_balance_forced') ?>
                            </label>
                            <label<?= $hasErr('opening_reason') ?>>Motif
                                <input type="text" name="opening_reason" maxlength="500" required value="<?= e($oldVal('opening_set', 'opening_reason', (string) ($week['opening_balance_reason'] ?? ''))) ?>" placeholder="ex. retrait en jeu entre deux semaines, erreur de report">
                                <?= $err('opening_reason') ?>
                            </label>
                            <button class="btn btn-primary btn-small" type="submit">Enregistrer</button>
                        </form>
                        <?php if ($openingForced): ?>
                            <form class="form" method="post" action="<?= e($action) ?>">
                                <?= $hidden ?>
                                <input type="hidden" name="action" value="opening_reset">
                                <button class="btn btn-small" type="submit">Revenir au calcul automatique (<?= e($fmtS((int) $openingAuto)) ?>)</button>
                            </form>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
            <?php else: ?>
                <dl class="kv">
                    <dt>CA des factures</dt><dd><?= e(fmt_amount((int) $week['revenue_invoices'])) ?></dd>
                    <dt>Solde réel en jeu</dt><dd><?= $week['real_balance'] === null ? '—' : e($fmtS((int) $week['real_balance'])) ?></dd>
                </dl>
            <?php endif; ?>
            <?php if ($r['gap'] !== null): ?>
                <p class="gap <?= $r['gap'] === 0 || $r['real_applied'] ? 'gap-ok' : 'gap-ko' ?>">
                    Écart avec le solde théorique calculé : <strong><?= $r['gap'] > 0 ? '+' : '' ?><?= e($fmtS((int) $r['gap'])) ?></strong>
                    <?= $r['gap'] === 0 ? '— tout correspond.' : ($r['gap'] > 0 ? '— il y a plus d\'argent en jeu que prévu.' : '— il manque de l\'argent en jeu.') ?>
                    <?php if ($r['real_applied']): ?><br>Le solde réel est appliqué comme B : <?= e((string) $week['real_balance_reason']) ?><?php endif; ?>
                </p>
                <?php if ($canEdit && Permissions::can('compta.force_amount') && ($r['gap'] !== 0 || $r['real_applied'])): ?>
                    <?php if ($r['real_applied']): ?>
                        <form class="form" method="post" action="<?= e($action) ?>">
                            <?= $hidden ?>
                            <input type="hidden" name="action" value="real_unapply">
                            <button class="btn btn-small" type="submit">Revenir au solde calculé</button>
                        </form>
                    <?php else: ?>
                        <details class="g-form g-details"<?= ($oldIn['action'] ?? '') === 'real_apply' ? ' open' : '' ?>>
                            <summary><strong>Appliquer le solde réel</strong> <span class="hint-inline">B = <?= e($fmtS((int) $week['real_balance'])) ?></span></summary>
                            <form class="form" method="post" action="<?= e($action) ?>">
                                <?= $hidden ?>
                                <input type="hidden" name="action" value="real_apply">
                                <label<?= $hasErr('real_reason') ?>>Motif
                                    <input type="text" name="real_reason" maxlength="500" required value="<?= e($oldVal('real_apply', 'real_reason')) ?>" placeholder="ex. facture saisie en double, retrait en jeu non noté">
                                    <small>Le solde théorique B prend la valeur du compte en jeu. Plafonds, salaires versés, impôt et solde final sont recalculés à partir de ce montant.</small>
                                    <?= $err('real_reason') ?>
                                </label>
                                <button class="btn btn-primary btn-small" type="submit">Appliquer</button>
                            </form>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>

    <?php // --- Salaires --------------------------------------------------------------------------------- ?>
    <section class="card card-flush">
        <div class="card-head">
            <h2>Salaires <span class="hint-inline"><?= count($r['rows']) ?> employés</span></h2>
            <p class="hint">Prime + bonus + primes de félicitations − malus, puis plafond du niveau (palier lu sur C). Clique sur une ligne pour le détail<?= $canEdit ? ', la prime fixe, le bonus, un avertissement ou une félicitation' : '' ?>.</p>
        </div>
        <div class="table-wrap">
            <table class="table salary-table">
                <thead>
                    <tr>
                        <th>Employé</th><th>Statut</th><th class="num">Heures</th><th class="num">Prime</th><th class="num">Bonus</th>
                        <th class="num">Félic.</th><th class="num">Malus</th><th class="num">Calculé</th><th class="num">Plafond</th><th class="num">Versé</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($r['rows'] === []): ?>
                        <tr><td colspan="10" class="hint">Personne dans cette semaine pour l'instant.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($r['rows'] as $row): ?>
                        <?php
                        $href = $weekUrl($wid, ['salaire' => $row['cid']]);
                        $malus = $row['malus_warnings'] + $row['malus_quota'];
                        ?>
                        <tr class="salary-row<?= $row['staff_status'] !== 'active' ? ' is-departed' : '' ?>" data-href="<?= e($href) ?>">
                            <td>
                                <a class="salary-person" href="<?= e($href) ?>">
                                    <?= avatar_img($row['avatar_url'], 28) ?>
                                    <span><strong><?= e($row['name']) ?></strong>
                                        <span class="hours-grade"><?= color_dot($row['grade_color']) ?><?= e($row['grade_name']) ?></span></span>
                                </a>
                            </td>
                            <td>
                                <span class="staff-status st-<?= e($row['staff_status']) ?>"><?= e(Compta::STAFF_STATUS[$row['staff_status']] ?? $row['staff_status']) ?></span>
                                <?php if ($row['cancelled']): ?><span class="tag tag-mini">salaire annulé</span><?php endif; ?>
                            </td>
                            <td class="num"><?= e(fmt_minutes($row['minutes'])) ?></td>
                            <td class="num">
                                <?= e(fmt_amount($row['prime'])) ?>
                                <?php if ($row['pay_mode'] === 'fixed'): ?>
                                    <span class="pay-detail"><?= $row['fixed_source'] === null ? '<span class="tag tag-warn tag-mini">à remplir</span>' : ($row['fixed_source'] === 'default' ? 'fixe · par défaut' : 'fixe') ?></span>
                                <?php else: ?>
                                    <span class="pay-detail"><?= $row['minutes'] >= $row['quota'] ? 'quota atteint' : 'sous le quota' ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="num"><?= compta_amount_or_dash($row['bonus']) ?></td>
                            <td class="num"><?= compta_amount_or_dash($row['commendation']) ?></td>
                            <td class="num"><?= $malus > 0 ? '<span class="text-danger">−' . e(fmt_amount($malus)) . '</span>' : '<span class="muted">—</span>' ?></td>
                            <td class="num">
                                <?= e(fmt_amount($row['gross'])) ?>
                                <?php if ($row['forced'] !== null): ?><span class="pay-detail"><span class="tag tag-warn tag-mini" title="<?= e((string) $row['forced_reason']) ?>"><?= $row['forced_over_cap'] ? 'forcé · hors plafond' : 'forcé' ?></span> calculé <?= e(fmt_amount($row['calculated'])) ?></span><?php endif; ?>
                            </td>
                            <td class="num"><?= $row['cap'] === null ? '<span class="muted">—</span>' : e(fmt_amount($row['cap'])) ?></td>
                            <td class="num">
                                <strong><?= e(fmt_amount($row['paid'])) ?></strong>
                                <?php if ($row['surplus'] > 0): ?><span class="pay-detail">surplus <?= e(fmt_amount($row['surplus'])) ?></span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th colspan="2">Total</th>
                        <td class="num"><?= e(fmt_minutes($kpi['minutes'])) ?></td>
                        <td colspan="6" class="num hint-inline"><?= $r['surplus'] > 0 ? 'surplus total resté dans le compte : ' . e(fmt_amount($r['surplus'])) : '' ?></td>
                        <td class="num"><strong><?= e(fmt_amount($r['salaries_paid'])) ?></strong></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    <?php // --- Contrats -------------------------------------------------------------------------------- ?>
    <?php $contracts = Compta::weekContracts($week); $arrears = Compta::arrearsPaidIn($week); ?>
    <section class="card card-flush">
        <div class="card-head">
            <h2>Contrats de la semaine</h2>
            <p class="hint">Un paiement compte dans la semaine où il est coché. <a href="<?= e(url('compta/contrats.php')) ?>">Fiches contrat et impayés<?= $lateCount > 0 ? ' (' . $lateCount . ' semaine' . ($lateCount > 1 ? 's' : '') . ' de retard)' : '' ?></a></p>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Contrat</th><th>Sens</th><th class="num">Montant</th><th>Paiement</th></tr></thead>
                <tbody>
                    <?php if ($contracts === [] && $arrears === []): ?>
                        <tr><td colspan="4" class="hint">Aucun contrat actif cette semaine.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($contracts as $c): ?>
                        <?php
                        $ct = $c['contract'];
                        $pay = $c['payment'];
                        $isPaid = $pay !== null && (int) $pay['is_paid'] === 1;
                        $countedElsewhere = $isPaid && (int) $pay['counted_week_id'] !== $wid;
                        $canToggle = $canPayC && (!$isPaid || !$countedElsewhere || ($pay['counted_status'] ?? '') !== 'closed');
                        $form = '<form method="post" action="' . e($action) . '">' . $hidden
                            . '<input type="hidden" name="action" value="' . ($isPaid ? 'contract_unpay' : 'contract_pay') . '">'
                            . '<input type="hidden" name="id" value="' . (int) $ct['id'] . '"><input type="hidden" name="due_week_id" value="' . $wid . '">'
                            . '<button class="paid-toggle' . ($isPaid ? ' is-paid' : '') . '" type="submit" aria-pressed="' . ($isPaid ? 'true' : 'false') . '">'
                            . '<span class="box" aria-hidden="true"></span>' . ($isPaid ? 'Payé' : 'Marquer payé') . '</button></form>';
                        ?>
                        <tr>
                            <td class="wrap"><strong><?= e($ct['party_name']) ?></strong>
                                <span class="pay-detail"><?= e(Compta::CONTRACT_PARTIES[$ct['party_type']]) ?><?= $ct['deleted_at'] !== null ? ' · à la corbeille' : '' ?></span></td>
                            <td><span class="dir dir-<?= e($ct['direction']) ?>"><?= e(Compta::CONTRACT_DIRECTIONS[$ct['direction']]) ?></span></td>
                            <td class="num"><?= e(fmt_amount($isPaid ? (int) $pay['amount'] : (int) $ct['amount_per_week'])) ?></td>
                            <td>
                                <?= compta_paid_button($isPaid, $canToggle, $form) ?>
                                <?php if ($isPaid): ?>
                                    <span class="pay-detail">par <?= e($who($pay) ?: '—') ?> le <?= e(fmt_datetime($pay['paid_at'])) ?><?= $countedElsewhere ? ' · compté dans la semaine ' . e(Compta::shortLabel(['starts_at' => $pay['counted_starts_at'], 'cut_at' => $pay['counted_cut_at'], 'status' => $pay['counted_status']])) : '' ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($arrears as $a): ?>
                        <tr class="is-arrear">
                            <td class="wrap"><strong><?= e($a['party_name']) ?></strong> <span class="tag tag-mini">arriéré</span>
                                <span class="pay-detail">dû la semaine <?= e(Compta::shortLabel(['starts_at' => $a['due_starts_at'], 'cut_at' => $a['due_cut_at'], 'status' => $a['due_status']])) ?>, réglé cette semaine</span></td>
                            <td><span class="dir dir-<?= e($a['direction']) ?>"><?= e(Compta::CONTRACT_DIRECTIONS[$a['direction']]) ?></span></td>
                            <td class="num"><?= e(fmt_amount((int) $a['amount'])) ?></td>
                            <td>
                                <?php if ($canPayC): ?>
                                    <form method="post" action="<?= e($action) ?>"><?= $hidden ?>
                                        <input type="hidden" name="action" value="contract_unpay">
                                        <input type="hidden" name="id" value="<?= (int) $a['contract_id'] ?>">
                                        <input type="hidden" name="due_week_id" value="<?= (int) $a['due_week_id'] ?>">
                                        <button class="paid-toggle is-paid" type="submit" aria-pressed="true"><span class="box" aria-hidden="true"></span>Payé</button>
                                    </form>
                                <?php else: ?>
                                    <span class="paid-state is-paid">Payé</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php // --- Dépenses -------------------------------------------------------------------------------- ?>
    <?php $exp = Compta::weekExpenses($week); ?>
    <section class="card card-flush">
        <div class="card-head">
            <h2>Dépenses et dons</h2>
            <p class="hint">Seules les lignes cochées « payé » comptent dans les totaux.<?php if ($canFixed): ?> <a href="<?= e($weekUrl($wid, ['depenses_fixes' => 1])) ?>">Gérer les dépenses fixes</a><?php endif; ?></p>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Libellé</th><th>Type</th><th class="num">Montant</th><th>Payé</th><?php if ($canManageE): ?><th class="col-actions"><span class="sr-only">Actions</span></th><?php endif; ?></tr></thead>
                <?php foreach (['fixed' => 'Dépenses fixes', 'exceptional' => 'Dépenses exceptionnelles', 'donation' => 'Dons versés'] as $type => $title): ?>
                    <tbody>
                        <tr class="table-group"><th colspan="<?= $canManageE ? 5 : 4 ?>"><?= e($title) ?>
                            <span class="hint-inline">payé : <?= e(fmt_amount(array_sum(array_map(fn ($e) => (int) $e['is_paid'] === 1 ? (int) $e['amount'] : 0, $exp[$type])))) ?></span></th></tr>
                        <?php if ($exp[$type] === []): ?>
                            <tr><td colspan="<?= $canManageE ? 5 : 4 ?>" class="hint"><?= $type === 'fixed' ? 'Aucune dépense fixe.' : 'Aucune ligne.' ?></td></tr>
                        <?php endif; ?>
                        <?php foreach ($exp[$type] as $e): ?>
                            <?php
                            $eid = (int) $e['id'];
                            $isPaid = (int) $e['is_paid'] === 1;
                            $form = '<form method="post" action="' . e($action) . '">' . $hidden
                                . '<input type="hidden" name="action" value="' . ($isPaid ? 'expense_unpay' : 'expense_pay') . '"><input type="hidden" name="id" value="' . $eid . '">'
                                . '<button class="paid-toggle' . ($isPaid ? ' is-paid' : '') . '" type="submit" aria-pressed="' . ($isPaid ? 'true' : 'false') . '">'
                                . '<span class="box" aria-hidden="true"></span>' . ($isPaid ? 'Payé' : 'Marquer payé') . '</button></form>';
                            ?>
                            <tr>
                                <td class="wrap"><?= e($e['label']) ?></td>
                                <td><?= e(Compta::EXPENSE_TYPES[$e['expense_type']]) ?></td>
                                <td class="num"><?= e(fmt_amount((int) $e['amount'])) ?></td>
                                <td>
                                    <?= compta_paid_button($isPaid, $canPayE, $form) ?>
                                    <?php if ($isPaid && $e['paid_at']): ?><span class="pay-detail">par <?= e($who($e) ?: '—') ?> le <?= e(fmt_datetime($e['paid_at'])) ?></span><?php endif; ?>
                                </td>
                                <?php if ($canManageE): ?>
                                    <td class="col-actions">
                                        <details class="row-edit"<?= ($oldIn['action'] ?? '') === 'expense_update' && (int) ($oldIn['id'] ?? 0) === $eid ? ' open' : '' ?>>
                                            <summary class="btn btn-small">Modifier</summary>
                                            <div class="row-edit-box">
                                                <form class="form" method="post" action="<?= e($action) ?>">
                                                    <?= $hidden ?>
                                                    <input type="hidden" name="action" value="expense_update">
                                                    <input type="hidden" name="id" value="<?= $eid ?>">
                                                    <label>Libellé <input type="text" name="label" maxlength="128" required value="<?= e($oldVal('expense_update', 'label', (string) $e['label'], $eid)) ?>"></label>
                                                    <label>Montant <input type="text" name="amount" inputmode="numeric" required value="<?= e($oldVal('expense_update', 'amount', (string) $e['amount'], $eid)) ?>"></label>
                                                    <button class="btn btn-primary btn-small" type="submit">Enregistrer</button>
                                                </form>
                                                <form method="post" action="<?= e($action) ?>">
                                                    <?= $hidden ?>
                                                    <input type="hidden" name="action" value="expense_delete">
                                                    <input type="hidden" name="id" value="<?= $eid ?>">
                                                    <button class="btn btn-small btn-ghost-danger" type="submit">Retirer de la semaine</button>
                                                </form>
                                            </div>
                                        </details>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
            </table>
        </div>
        <?php if ($canManageE): ?>
            <form class="form expense-add" method="post" action="<?= e($action) ?>">
                <?= $hidden ?>
                <input type="hidden" name="action" value="expense_add">
                <label>Type
                    <select name="expense_type">
                        <option value="exceptional"<?= $oldVal('expense_add', 'expense_type') === 'donation' ? '' : ' selected' ?>>Dépense exceptionnelle</option>
                        <option value="donation"<?= $oldVal('expense_add', 'expense_type') === 'donation' ? ' selected' : '' ?>>Don versé</option>
                    </select>
                </label>
                <label<?= ($oldIn['action'] ?? '') === 'expense_add' ? $hasErr('label') : '' ?>>Libellé
                    <input type="text" name="label" maxlength="128" required value="<?= e($oldVal('expense_add', 'label')) ?>" placeholder="ex. Véhicule tombola">
                </label>
                <label<?= ($oldIn['action'] ?? '') === 'expense_add' ? $hasErr('amount') : '' ?>>Montant
                    <input type="text" name="amount" inputmode="numeric" required value="<?= e($oldVal('expense_add', 'amount')) ?>">
                </label>
                <?php if ($canPayE): ?>
                    <label class="check"><input type="checkbox" name="is_paid" value="1"> <span>Déjà payée</span></label>
                <?php endif; ?>
                <button class="btn btn-primary" type="submit">Ajouter</button>
            </form>
        <?php endif; ?>
        <?php if ($canManageE && $exp['deleted'] !== []): ?>
            <details class="trash compta-trash">
                <summary>Lignes retirées de la semaine (<?= count($exp['deleted']) ?>)</summary>
                <ul class="trash-list">
                    <?php foreach ($exp['deleted'] as $e): ?>
                        <li>
                            <span><?= e($e['label']) ?> · <?= e(Compta::EXPENSE_TYPES[$e['expense_type']]) ?> · <?= e(fmt_amount((int) $e['amount'])) ?></span>
                            <form method="post" action="<?= e($action) ?>">
                                <?= $hidden ?>
                                <input type="hidden" name="action" value="expense_restore">
                                <input type="hidden" name="id" value="<?= (int) $e['id'] ?>">
                                <button class="btn btn-small" type="submit">Restaurer</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </section>
</main>
<?php

// =============================================================================
// Panneaux latéraux
// =============================================================================
$close = $back;
$showFlashes = function () use ($drawerFlashes): void {
    foreach ($drawerFlashes as $f) {
        echo render_flash($f);
    }
};

// --- Détail d'un salaire ---------------------------------------------------------
if ($drawer === 'salary') {
    $row = $r['rows'][(int) $_GET['salaire']] ?? null;
    if ($row === null) {
        drawer_start('Salaire', $close);
        echo '<p class="hint">Cet employé ne fait pas partie de cette semaine.</p>';
        drawer_end();
    } else {
        $cid = $row['cid'];
        $h = $row['minutes'] / 60;
        $q = $row['quota'] / 60;
        $subtitle = grade_chip($row['grade_name'], $row['grade_color']) . ' · ' . e(Compta::shortLabel($week))
            . ($row['level_name'] !== '' ? ' · plafond « ' . e($row['level_name']) . ' »' : '');
        drawer_start($row['name'], $close, $subtitle);
        $showFlashes();
        $hiddenP = $hidden . '<input type="hidden" name="character_id" value="' . $cid . '">'
            . '<input type="hidden" name="back_error" value="' . e($weekUrl($wid, ['salaire' => $cid])) . '">';
        $hoursLink = url('heures/?semaine=' . Hours::firstDayOf((string) $week['starts_at']));
        ?>
        <dl class="kv">
            <dt>Statut</dt><dd><?= e(Compta::STAFF_STATUS[$row['staff_status']] ?? '') ?><?= $row['cancelled'] ? ' — salaire de la semaine annulé (règle du départ)' : ($row['pay_departure'] === true ? ' — salaire de la semaine versé' : '') ?></dd>
            <dt>Heures</dt><dd><?= e(fmt_minutes($row['minutes'])) ?> <a class="hint-inline" href="<?= e($hoursLink) ?>">tableau des heures</a></dd>
            <dt>Rémunération</dt><dd><?= $row['pay_mode'] === 'fixed' ? 'Prime fixe' : 'Prime variable' ?></dd>
        </dl>

        <h3 class="section-title">Calcul</h3>
        <table class="table calc-table">
            <tbody>
                <?php if ($row['pay_mode'] === 'variable'): ?>
                    <tr><th>Prime</th><td class="num"><?= e(fmt_amount($row['prime'])) ?></td>
                        <td class="hint-inline"><?php if ($row['minutes'] < $row['quota']): ?>
                            <?= e(fmt_amount($row['base'])) ?> ÷ <?= e(fmt_minutes($row['quota'])) ?> × <?= e(fmt_minutes($row['minutes'])) ?> (sous le quota)
                        <?php else: ?>
                            <?= e(fmt_amount($row['base'])) ?> + (<?= e(fmt_minutes($row['minutes'])) ?> − <?= e(fmt_minutes($row['quota'])) ?>) × <?= e(fmt_amount($row['rate'])) ?> / h
                        <?php endif; ?></td></tr>
                <?php else: ?>
                    <tr><th>Prime fixe</th><td class="num"><?= e(fmt_amount($row['prime'])) ?></td>
                        <td class="hint-inline"><?= $row['fixed_source'] === null ? 'non remplie' : ($row['fixed_source'] === 'default' ? 'montant par défaut du grade' : 'saisie') ?></td></tr>
                <?php endif; ?>
                <tr><th>+ Bonus</th><td class="num"><?= e(fmt_amount($row['bonus'])) ?></td><td class="hint-inline"><?= e((string) $row['bonus_note']) ?></td></tr>
                <tr><th>+ Félicitations</th><td class="num"><?= e(fmt_amount($row['commendation'])) ?></td><td class="hint-inline">primes liées aux félicitations de la semaine</td></tr>
                <tr><th>− Avertissements</th><td class="num"><?= e(fmt_amount($row['malus_warnings'])) ?></td><td class="hint-inline">malus des avertissements de la semaine</td></tr>
                <tr><th>− Quota raté</th><td class="num"><?= e(fmt_amount($row['malus_quota'])) ?></td><td class="hint-inline"><?= $row['missed_days'] > 0 ? $row['missed_days'] . ' jour' . ($row['missed_days'] > 1 ? 's' : '') . ' raté' . ($row['missed_days'] > 1 ? 's' : '') : (!empty($r['params']['malus_enabled']) ? 'aucun jour raté' : 'malus désactivé') ?></td></tr>
                <tr class="calc-key"><th>= Calculé</th><td class="num"><?= e(fmt_amount($row['calculated'])) ?></td><td class="hint-inline">jamais négatif</td></tr>
                <?php if ($row['forced'] !== null): ?>
                    <tr class="calc-key"><th>Forcé<?= $row['forced_over_cap'] ? ' (hors plafond)' : '' ?></th><td class="num"><?= e(fmt_amount($row['forced'])) ?></td><td class="hint-inline wrap"><?= e((string) $row['forced_reason']) ?></td></tr>
                <?php endif; ?>
                <tr><th>Plafond</th><td class="num"><?= $row['cap'] === null ? '—' : e(fmt_amount($row['cap'])) ?></td><td class="hint-inline"><?= $row['cap'] === null ? 'pas de plafond' : 'niveau « ' . e($row['level_name']) . ' »' ?></td></tr>
                <tr class="calc-final"><th>Versé</th><td class="num"><?= e(fmt_amount($row['paid'])) ?></td><td class="hint-inline"><?= $row['surplus'] > 0 ? 'surplus ' . e(fmt_amount($row['surplus'])) . ' resté dans le compte' : '' ?></td></tr>
            </tbody>
        </table>

        <?php if ($canEdit): ?>
            <h3 class="section-title">Prime<?= $row['pay_mode'] === 'fixed' ? ' fixe' : '' ?> et bonus</h3>
            <form class="form" method="post" action="<?= e($action) ?>">
                <?= $hiddenP ?>
                <input type="hidden" name="action" value="salary_inputs">
                <?php if ($row['pay_mode'] === 'fixed'): ?>
                    <label<?= $hasErr('fixed_amount') ?>>Prime fixe de la semaine
                        <input type="text" name="fixed_amount" inputmode="numeric" value="<?= e($oldVal('salary_inputs', 'fixed_amount', $row['fixed_amount'] === null ? '' : (string) $row['fixed_amount'])) ?>">
                        <?php if ($row['fixed_source'] === 'default'): ?><small>Pré-rempli avec le montant par défaut du grade : enregistre pour confirmer.</small><?php endif; ?>
                        <?= $err('fixed_amount') ?>
                    </label>
                <?php endif; ?>
                <div class="grid-2">
                    <label<?= $hasErr('bonus_amount') ?>>Bonus
                        <input type="text" name="bonus_amount" inputmode="numeric" value="<?= e($oldVal('salary_inputs', 'bonus_amount', $row['bonus'] === 0 ? '' : (string) $row['bonus'])) ?>" placeholder="0">
                        <?= $err('bonus_amount') ?>
                    </label>
                    <label<?= $hasErr('bonus_note') ?>>Raison du bonus <span class="hint-inline">(facultatif)</span>
                        <input type="text" name="bonus_note" maxlength="255" value="<?= e($oldVal('salary_inputs', 'bonus_note', (string) $row['bonus_note'])) ?>">
                        <?= $err('bonus_note') ?>
                    </label>
                </div>
                <button class="btn btn-primary" type="submit">Enregistrer</button>
            </form>
        <?php endif; ?>

        <?php if ($editable && Permissions::can('compta.force_amount')): ?>
            <details class="g-form g-details"<?= in_array($oldIn['action'] ?? '', ['force_amount', 'unforce'], true) ? ' open' : '' ?>>
                <summary><strong>Forcer le montant</strong></summary>
                <form class="form" method="post" action="<?= e($action) ?>">
                    <?= $hiddenP ?>
                    <input type="hidden" name="action" value="force_amount">
                    <label<?= $hasErr('forced_amount') ?>>Montant à verser
                        <input type="text" name="forced_amount" inputmode="numeric" value="<?= e($oldVal('force_amount', 'forced_amount', $row['forced'] === null ? '' : (string) $row['forced'])) ?>" placeholder="vide = montant calculé">
                        <small>Remplace le salaire calculé. Le plafond s'applique ensuite, sauf si tu coches la case ci-dessous.</small>
                        <?= $err('forced_amount') ?>
                    </label>
                    <?php $overOld = $oldIn !== [] && ($oldIn['action'] ?? '') === 'force_amount' ? !empty($oldIn['forced_over_cap']) : !empty($row['forced_over_cap']); ?>
                    <label class="check">
                        <input type="checkbox" name="forced_over_cap" value="1"<?= $overOld ? ' checked' : '' ?>>
                        <span>Ignorer le plafond : verser ce montant en entier<small><?= $row['cap'] !== null ? 'Plafond actuel : ' . e(fmt_amount($row['cap'])) . '. ' : '' ?>Le surplus n'est alors plus gardé dans le compte.</small></span>
                    </label>
                    <label<?= $hasErr('forced_reason') ?>>Motif
                        <input type="text" name="forced_reason" maxlength="500" required value="<?= e($oldVal('force_amount', 'forced_reason')) ?>">
                        <?= $err('forced_reason') ?>
                    </label>
                    <button class="btn btn-primary btn-small" type="submit"><?= $row['forced'] === null ? 'Forcer' : 'Enregistrer' ?></button>
                </form>
            </details>
        <?php endif; ?>
        <?php
        // --- Avertissement / félicitation sans quitter la compta ---------------
        $cur = Compta::current();
        $isCurrent = $cur !== null && (int) $cur['id'] === $wid && $editable;
        $person = null;
        if ($row['staff_status'] === 'active' && $isCurrent) {
            try {
                $person = Team::visible($cid);
            } catch (DomainException) {
                $person = null;
            }
        }
        $canWarnHere = $person !== null && Team::allows('team.warn', $person) && !(Team::isMine($person) && (int) $account['is_superadmin'] !== 1) && Team::outranks($account, $person);
        $canCommendHere = $person !== null && Team::allows('team.commend', $person) && !(Team::isMine($person) && (int) $account['is_superadmin'] !== 1);
        $panelUrl = $weekUrl($wid, ['salaire' => $cid]);
        $hiddenD = csrf_field() . '<input type="hidden" name="week_id" value="' . $wid . '"><input type="hidden" name="character_id" value="' . $cid . '">'
            . '<input type="hidden" name="back" value="' . e($panelUrl) . '"><input type="hidden" name="back_error" value="' . e($panelUrl) . '">';
        ?>
        <?php if ($canWarnHere || $canCommendHere): ?>
            <h3 class="section-title">Avertissement et félicitation</h3>
            <?php if ($canWarnHere): ?>
                <?php $types = Discipline::types(); ?>
                <details class="g-form g-details"<?= ($oldIn['action'] ?? '') === 'warn' ? ' open' : '' ?>>
                    <summary><strong>Poser un avertissement</strong></summary>
                    <?php if ($types === []): ?>
                        <p class="hint">Aucun type d'avertissement n'est configuré (Réglages → Avertissements) : motif libre uniquement.</p>
                    <?php endif; ?>
                        <form class="form" method="post" action="<?= e($action) ?>">
                            <?= $hiddenD ?>
                            <input type="hidden" name="action" value="warn">
                            <label<?= $hasErr('warning_type_id') ?>>Type
                                <select name="warning_type_id" required>
                                    <option value="">— Choisir —</option>
                                    <?php $sel = (string) $oldVal('warn', 'warning_type_id', ''); ?>
                                    <?php foreach ($types as $t): ?>
                                        <option value="<?= (int) $t['id'] ?>"<?= (string) $t['id'] === $sel ? ' selected' : '' ?>><?= e($t['name']) ?> — <?= (int) $t['malus_amount'] > 0 ? 'malus ' . e(fmt_amount((int) $t['malus_amount'])) : 'sans malus' ?></option>
                                    <?php endforeach; ?>
                                    <option value="free"<?= $sel === 'free' ? ' selected' : '' ?>>Autre (motif libre)</option>
                                </select>
                                <?= $err('warning_type_id') ?>
                            </label>
                            <label<?= $hasErr('warning_malus') ?>>Malus <span class="hint-inline">(facultatif)</span>
                                <input type="text" name="warning_malus" inputmode="numeric" value="<?= e($oldVal('warn', 'warning_malus')) ?>" placeholder="vide = malus du type">
                                <small>Un montant remplace le malus du type (0 = aucun malus).</small>
                                <?= $err('warning_malus') ?>
                            </label>
                            <label<?= $hasErr('warning_reason') ?>>Motif
                                <textarea name="warning_reason" rows="2" maxlength="500" required placeholder="ex. 40 minutes de retard sur son créneau"><?= e($oldVal('warn', 'warning_reason')) ?></textarea>
                                <small><?= e($row['name']) ?> verra ce motif sur sa fiche. Le malus s'applique à cette semaine, avant le plafond.</small>
                                <?= $err('warning_reason') ?>
                            </label>
                            <button class="btn btn-danger btn-small" type="submit">Poser l'avertissement</button>
                        </form>
                </details>
            <?php endif; ?>
            <?php if ($canCommendHere): ?>
                <details class="g-form g-details"<?= ($oldIn['action'] ?? '') === 'commend' ? ' open' : '' ?>>
                    <summary><strong>Poser une félicitation</strong></summary>
                    <form class="form" method="post" action="<?= e($action) ?>">
                        <?= $hiddenD ?>
                        <input type="hidden" name="action" value="commend">
                        <label<?= $hasErr('commend_reason') ?>>Motif
                            <textarea name="commend_reason" rows="2" maxlength="500" required placeholder="ex. a géré seul trois interventions pendant le rush"><?= e($oldVal('commend', 'commend_reason')) ?></textarea>
                            <?= $err('commend_reason') ?>
                        </label>
                        <label<?= ($oldIn['action'] ?? '') === 'commend' ? $hasErr('bonus_amount') : '' ?>>Prime (facultatif)
                            <input type="text" name="bonus_amount" inputmode="numeric" value="<?= e($oldVal('commend', 'bonus_amount')) ?>" placeholder="vide = simple trace">
                            <small>Ajoutée au salaire de cette semaine.</small>
                        </label>
                        <button class="btn btn-primary btn-small" type="submit">Enregistrer la félicitation</button>
                    </form>
                </details>
            <?php endif; ?>
            <p class="hint">Tout reste aussi visible et modifiable sur la <a href="<?= e(url('equipe/?fiche=' . $cid . '#discipline')) ?>">fiche de l'employé</a>.</p>
        <?php else: ?>
            <p class="hint">Les avertissements et les félicitations s'ajoutent à la semaine en cours ; ils se posent ici ou depuis la fiche de l'employé.</p>
        <?php endif; ?>
        <?php
        drawer_end();
    }
}

// --- Paliers -------------------------------------------------------------------------
if ($drawer === 'brackets') {
    $levels = Organization::levels();
    $cap = Compta::capBrackets();
    $editCap = (int) ($_GET['plafond'] ?? 0);
    $bUrl = fn (array $extra = []) => $weekUrl($wid, ['paliers' => 1] + $extra);
    $hiddenB = csrf_field() . '<input type="hidden" name="back" value="' . e($bUrl()) . '">';
    drawer_start('Paliers de plafond', $close, 'Réglages actuels' . ($r['params']['frozen'] ? ' · cette semaine utilise les réglages de l\'époque' : ''), 'drawer-wide');
    $showFlashes();
    ?>
    <p class="hint">Les paliers sont triés par seuil. Deux paliers ne peuvent pas avoir le même seuil. Une semaine clôturée garde les paliers de l'époque.</p>
    <p class="notice">Les <strong>impôts</strong> (base, barème, mode de lecture, plusieurs impôts, date d'entrée en vigueur) se règlent sur la page <a href="<?= e(url('compta/impots.php')) ?>">Impôts</a>, tout comme la somme sur laquelle on lit le palier de plafond.</p>
    <?php $capRules = $r['params']['fiscal']['cap']; $capUptoD = $capRules['reading'] === 'upto'; ?>

    <h3 class="section-title">Plafond de salaire <span class="hint-inline">lu sur : <?= e(TaxRules::describeBase($capRules['base'], true)) ?> ; seuils « <?= $capUptoD ? 'jusqu\'à' : 'à partir de' ?> » ; hors barème : <?= e(mb_strtolower(TaxRules::CAP_OUTSIDE[$capRules['outside']])) ?> ; case vide = pas de plafond</span></h3>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th class="num"><?= $capUptoD ? 'Jusqu\'à' : 'À partir de' ?> (C)</th><?php foreach ($levels as $l): ?><th class="num"><?= e($l['name']) ?></th><?php endforeach; ?><?php if ($canBrackets): ?><th class="col-actions"></th><?php endif; ?></tr></thead>
            <tbody>
                <?php if ($cap === []): ?><tr><td colspan="<?= count($levels) + 2 ?>" class="hint">Aucun palier : les salaires ne sont pas plafonnés.</td></tr><?php endif; ?>
                <?php foreach ($cap as $b): ?>
                    <tr<?= $editCap === (int) $b['id'] ? ' class="is-editing"' : '' ?>>
                        <td class="num"><?= e(fmt_amount((int) $b['threshold_min'])) ?></td>
                        <?php foreach ($levels as $l): ?>
                            <?php $v = $b['values'][(int) $l['id']] ?? null; ?>
                            <td class="num"><?= $v === null ? '<span class="muted">pas de plafond</span>' : e(fmt_amount($v)) ?></td>
                        <?php endforeach; ?>
                        <?php if ($canBrackets): ?>
                            <td class="col-actions">
                                <a class="btn btn-small" href="<?= e($bUrl(['plafond' => (int) $b['id']])) ?>#form-plafond">Modifier</a>
                                <form method="post" action="<?= e($action) ?>" class="inline">
                                    <?= $hiddenB ?><input type="hidden" name="action" value="cap_delete"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                                    <button class="btn btn-small btn-ghost-danger" type="submit">Supprimer</button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($canBrackets): ?>
        <?php
        $cur = $editCap > 0 ? (array_values(array_filter($cap, fn ($b) => (int) $b['id'] === $editCap))[0] ?? null) : null;
        $kid = $cur ? (int) $cur['id'] : 0;
        $oldCap = ($oldIn['action'] ?? '') === 'cap_save' && is_array($oldIn['cap'] ?? null) ? $oldIn['cap'] : null;
        ?>
        <form id="form-plafond" class="form g-form" method="post" action="<?= e($action) ?>">
            <?= $hiddenB ?>
            <input type="hidden" name="action" value="cap_save">
            <input type="hidden" name="id" value="<?= $kid ?>">
            <div class="cap-grid">
                <label<?= ($oldIn['action'] ?? '') === 'cap_save' ? $hasErr('threshold_min') : '' ?>><?= $capUptoD ? 'Jusqu\'à' : 'À partir de' ?>
                    <input type="text" name="threshold_min" inputmode="numeric" required value="<?= e($oldVal('cap_save', 'threshold_min', $cur ? (string) $cur['threshold_min'] : '', $kid)) ?>" placeholder="ex. 1 000 000">
                </label>
                <?php foreach ($levels as $l): ?>
                    <?php $lid = (int) $l['id']; $v = $oldCap !== null ? (string) ($oldCap[$lid] ?? '') : ($cur && ($cur['values'][$lid] ?? null) !== null ? (string) $cur['values'][$lid] : ''); ?>
                    <label<?= isset($errors['cap_' . $lid]) ? ' class="has-error"' : '' ?>><?= e($l['name']) ?>
                        <input type="text" name="cap[<?= $lid ?>]" inputmode="numeric" value="<?= e($v) ?>" placeholder="pas de plafond">
                    </label>
                <?php endforeach; ?>
            </div>
            <button class="btn btn-primary" type="submit"><?= $cur ? 'Enregistrer le palier' : 'Ajouter un palier' ?></button>
            <?php if ($cur): ?><a class="btn" href="<?= e($bUrl()) ?>">Annuler</a><?php endif; ?>
        </form>
        <p class="hint">Un nouveau niveau de plafond (Réglages → Niveaux) ajoute une colonne ici.</p>

        <?php $trashC = Compta::capBrackets(true); ?>
        <?php if ($trashC !== []): ?>
            <details class="trash">
                <summary>Paliers supprimés (<?= count($trashC) ?>)</summary>
                <ul class="trash-list">
                    <?php foreach ($trashC as $b): ?>
                        <li><span>Plafond dès <?= e(fmt_amount((int) $b['threshold_min'])) ?></span>
                            <form method="post" action="<?= e($action) ?>"><?= $hiddenB ?><input type="hidden" name="action" value="cap_restore"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>"><button class="btn btn-small" type="submit">Restaurer</button></form></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    <?php endif; ?>
    <?php
    drawer_end();
}

// --- Dépenses fixes ---------------------------------------------------------------------
if ($drawer === 'fixed') {
    $fUrl = $weekUrl($wid, ['depenses_fixes' => 1]);
    $hiddenF = csrf_field() . '<input type="hidden" name="back" value="' . e($fUrl) . '">';
    drawer_start('Dépenses fixes', $close, 'Créées une fois, elles réapparaissent chaque semaine avec une case « payée ».');
    $showFlashes();
    $fixed = Compta::fixedExpenses();
    ?>
    <?php if (!$canFixed): ?>
        <p class="hint">Ton grade ne permet pas de gérer les dépenses fixes.</p>
    <?php else: ?>
        <?php if ($fixed === []): ?><p class="hint">Aucune dépense fixe pour l'instant.</p><?php endif; ?>
        <ul class="g-history">
            <?php foreach ($fixed as $f): ?>
                <?php $fid = (int) $f['id']; ?>
                <li class="g-shift">
                    <div class="g-shift-head">
                        <span><strong><?= e($f['label']) ?></strong><?= (int) $f['is_active'] === 0 ? ' <span class="tag tag-mini">en pause</span>' : '' ?></span>
                        <span class="g-shift-dur"><?= e(fmt_amount((int) $f['amount'])) ?> / sem.</span>
                    </div>
                    <details class="g-details"<?= ($oldIn['action'] ?? '') === 'fixed_save' && (int) ($oldIn['id'] ?? 0) === $fid ? ' open' : '' ?>>
                        <summary>Modifier</summary>
                        <form class="form" method="post" action="<?= e($action) ?>">
                            <?= $hiddenF ?>
                            <input type="hidden" name="action" value="fixed_save">
                            <input type="hidden" name="id" value="<?= $fid ?>">
                            <div class="grid-2">
                                <label>Libellé <input type="text" name="label" maxlength="128" required value="<?= e($oldVal('fixed_save', 'label', (string) $f['label'], $fid)) ?>"></label>
                                <label>Montant par semaine <input type="text" name="amount" inputmode="numeric" required value="<?= e($oldVal('fixed_save', 'amount', (string) $f['amount'], $fid)) ?>"></label>
                            </div>
                            <label class="check"><input type="checkbox" name="is_active" value="1"<?= (int) $f['is_active'] === 1 ? ' checked' : '' ?>><span>Active <small>Décochée : elle n'est plus ajoutée aux nouvelles semaines.</small></span></label>
                            <button class="btn btn-primary btn-small" type="submit">Enregistrer</button>
                        </form>
                        <form method="post" action="<?= e($action) ?>">
                            <?= $hiddenF ?>
                            <input type="hidden" name="action" value="fixed_delete">
                            <input type="hidden" name="id" value="<?= $fid ?>">
                            <button class="btn btn-small btn-ghost-danger" type="submit">Supprimer</button>
                        </form>
                    </details>
                </li>
            <?php endforeach; ?>
        </ul>
        <h3 class="section-title">Nouvelle dépense fixe</h3>
        <form class="form" method="post" action="<?= e($action) ?>">
            <?= $hiddenF ?>
            <input type="hidden" name="action" value="fixed_save">
            <input type="hidden" name="id" value="0">
            <div class="grid-2">
                <label<?= ($oldIn['action'] ?? '') === 'fixed_save' && (int) ($oldIn['id'] ?? 0) === 0 ? $hasErr('label') : '' ?>>Libellé
                    <input type="text" name="label" maxlength="128" required value="<?= e($oldVal('fixed_save', 'label')) ?>" placeholder="ex. Loyer du garage">
                </label>
                <label<?= ($oldIn['action'] ?? '') === 'fixed_save' && (int) ($oldIn['id'] ?? 0) === 0 ? $hasErr('amount') : '' ?>>Montant par semaine
                    <input type="text" name="amount" inputmode="numeric" required value="<?= e($oldVal('fixed_save', 'amount')) ?>">
                </label>
            </div>
            <input type="hidden" name="is_active" value="1">
            <button class="btn btn-primary" type="submit">Créer</button>
        </form>
        <?php $trash = Compta::fixedExpenses(true); ?>
        <?php if ($trash !== []): ?>
            <details class="trash">
                <summary>Dépenses fixes supprimées (<?= count($trash) ?>)</summary>
                <ul class="trash-list">
                    <?php foreach ($trash as $f): ?>
                        <li><span><?= e($f['label']) ?> · <?= e(fmt_amount((int) $f['amount'])) ?></span>
                            <form method="post" action="<?= e($action) ?>"><?= $hiddenF ?><input type="hidden" name="action" value="fixed_restore"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><button class="btn btn-small" type="submit">Restaurer</button></form></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    <?php endif; ?>
    <?php
    drawer_end();
}

// --- Réouverture -----------------------------------------------------------------------------
if ($drawer === 'reopen') {
    $blocker = Compta::reopenBlocker($week);
    drawer_start('Rouvrir la semaine', $close, e(Compta::label($week)));
    $showFlashes();
    if (!Permissions::can('compta.reopen_week')) {
        echo '<p class="hint">Ton grade ne permet pas de rouvrir une semaine.</p>';
    } elseif ($blocker !== null) {
        echo '<p class="flash flash-error">' . e($blocker) . '</p>';
    } else {
        ?>
        <h3>Ce qui va changer</h3>
        <ul class="checklist">
            <?php foreach (Compta::reopenPreview($week) as $item): ?><li class="warn"><strong>!</strong><?= e($item) ?></li><?php endforeach; ?>
        </ul>
        <form class="form" method="post" action="<?= e($action) ?>">
            <?= $hidden ?>
            <input type="hidden" name="action" value="reopen">
            <input type="hidden" name="back_error" value="<?= e($weekUrl($wid, ['rouvrir' => 1])) ?>">
            <label class="check"><input type="checkbox" name="reload_settings" value="1"><span>Reprendre les réglages actuels <small>Par défaut, la semaine garde les taux, quotas et paliers de l'époque.</small></span></label>
            <label<?= $hasErr('reason') ?>>Motif
                <input type="text" name="reason" maxlength="500" required value="<?= e($oldVal('reopen', 'reason')) ?>" placeholder="ex. contrat Pizzeria oublié">
                <?= $err('reason') ?>
            </label>
            <button class="btn btn-danger" type="submit">Rouvrir la semaine</button>
        </form>
        <?php
    }
    drawer_end();
}
?>
<script src="<?= e(asset_url('assets/js/compta.js')) ?>" defer></script>
<?php
render_footer();
