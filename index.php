<?php
/**
 * Page d'accueil = page Garage (direction B « tableau de dispatch »).
 *   - Non connecté : bouton de connexion Discord.
 *   - Connecté sans accès (pas de dossier, dossier en attente, refusé, parti) :
 *     direction inscription/.
 *   - Connecté avec garage.view : tableau de dispatch et pointeuse, mis à jour
 *     en direct par assets/js/garage.js (garage/api.php).
 *   - ?pointages=ID : panneau latéral des pointages et corrections d'une personne.
 */

declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::account();

// --- Non connecté : page de connexion -----------------------------------------
if ($account === null) {
    render_header('Connexion');
    ?>
    <main class="center-box">
        <div class="card login-card">
            <?php $logo = brand_logo('logo'); if ($logo !== ''): ?>
                <?= $logo ?>
            <?php else: ?>
                <h1 class="brand-title">Benny's<span>.</span></h1>
            <?php endif; ?>
            <p>Espace interne du garage. Connecte-toi avec le compte Discord que tu utilises sur le serveur du Benny's.</p>
            <p><a class="btn btn-discord" href="<?= e(url('auth/login.php')) ?>">Se connecter avec Discord</a></p>
        </div>
    </main>
    <?php
    render_footer();
    exit;
}

// --- Connecté : dossier validé obligatoire --------------------------------------
$account   = Auth::requireAccess();
$state     = Signup::state($account);
$character = Signup::currentCharacter((int) $account['id']);
$pending   = Permissions::can('team.validate_signup') ? Signup::pendingCount() : 0;

// --- Sans accès au Garage : accueil simple --------------------------------------
if (!Permissions::can('garage.view')) {
    render_header('Accueil', ['theme' => $account['theme']]);
    render_topbar($account, 'home');
    ?>
    <main class="page">
        <div class="card">
            <h1>Bonjour <?= e($character !== null && $character['status'] === 'active' ? $character['first_name'] : account_name($account)) ?></h1>
            <p>Ton grade ne donne pas accès à la page Garage.</p>
            <?php if (settings_sections() !== []): ?>
                <p><a class="btn" href="<?= e(url('reglages/')) ?>">Ouvrir les réglages</a></p>
            <?php endif; ?>
        </div>
        <?php if ($pending > 0): ?>
            <div class="card card-highlight">
                <h2><?= $pending ?> inscription<?= $pending > 1 ? 's' : '' ?> en attente</h2>
                <p><a class="btn btn-primary" href="<?= e(url('equipe/?statut=attente')) ?>">Voir les inscriptions</a></p>
            </div>
        <?php endif; ?>
    </main>
    <?php
    render_footer();
    exit;
}

// --- Page Garage ---------------------------------------------------------------
$initial = Garage::state($account);

// Panneau des pointages d'une personne.
$drawerPerson = null;
$drawerError  = null;
if (isset($_GET['pointages'])) {
    try {
        $drawerPerson = Garage::correctionTarget($account, (int) $_GET['pointages']);
    } catch (DomainException $e) {
        $drawerError = $e->getMessage();
    }
}
// Les messages s'affichent dans le panneau quand il est ouvert.
$drawerFlashes = isset($_GET['pointages']) ? take_flashes() : [];
if ($drawerError !== null) {
    flash('error', $drawerError);
}

render_header('Garage', ['theme' => $account['theme']]);
render_topbar($account, 'garage');
?>
<main class="garage" data-garage
      data-api="<?= e(url('garage/api.php')) ?>"
      data-csrf="<?= e(csrf_token()) ?>"
      data-pointages="<?= e(url('?pointages=')) ?>">

    <script type="application/json" id="garage-state"><?= json_encode($initial, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

    <div class="g-head">
        <span class="eyebrow">Tableau de dispatch · mise à jour automatique</span>
        <h1 class="page-title">Garage</h1>
    </div>

    <section class="g-bar" aria-label="Mon service et état du garage">
        <div class="g-me" data-me></div>
        <div class="g-stats" data-stats aria-live="polite"></div>
    </section>

    <?php if ($pending > 0): ?>
        <p class="g-notice"><a href="<?= e(url('equipe/?statut=attente')) ?>"><strong><?= $pending ?> inscription<?= $pending > 1 ? 's' : '' ?> en attente</strong> · voir les dossiers</a></p>
    <?php endif; ?>

    <noscript><p class="g-notice">La page Garage a besoin de JavaScript pour se mettre à jour en direct.</p></noscript>

    <div class="g-layout">
        <div class="g-main">
            <div class="g-zones" data-zones></div>
            <div class="g-stands" data-stands></div>
            <section class="g-off" data-off aria-label="Hors service"></section>
        </div>

        <aside class="g-side">
            <?php if (Permissions::can('garage.check_coverage')): ?>
                <section class="g-card g-coverage" aria-labelledby="cover-title">
                    <h2 id="cover-title" class="g-title">Vérifier une couverture</h2>
                    <label for="cover-q" class="g-label">Nom d'une entreprise ou d'un client</label>
                    <div class="g-search">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"></circle><path d="M20 20l-3.5-3.5"></path></svg>
                        <input id="cover-q" type="search" autocomplete="off" placeholder="ex. Yellow Jack, Mackenzie…" data-cover-input>
                    </div>
                    <div class="g-cover-results" data-cover-results aria-live="polite"></div>
                    <div class="g-cover-foot" data-cover-foot></div>
                </section>
            <?php endif; ?>

            <?php if (Permissions::can('settings.zones')): ?>
                <?php $nsOld = isset($_GET['nouveau_stand']) ? take_old() : ['input' => [], 'errors' => []]; ?>
                <details class="g-card g-newstand"<?= isset($_GET['nouveau_stand']) ? ' open' : '' ?>>
                    <summary class="g-title">Nouveau stand</summary>
                    <form class="form" method="post" action="<?= e(url('reglages/garage.php')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="create">
                        <input type="hidden" name="zone_type" value="stand">
                        <input type="hidden" name="return_to" value="garage">
                        <label<?= error_class($nsOld['errors'], 'name') ?>>Nom du stand
                            <input type="text" name="name" maxlength="64" required value="<?= e((string) ($nsOld['input']['name'] ?? '')) ?>" placeholder="ex. Vinewood Bowl">
                            <?= field_error($nsOld['errors'], 'name') ?>
                        </label>
                        <label<?= error_class($nsOld['errors'], 'image_url') ?>>Photo <span class="hint-inline">(lien direct, facultatif)</span>
                            <input type="url" name="image_url" maxlength="500" value="<?= e((string) ($nsOld['input']['image_url'] ?? '')) ?>" placeholder="https://i.imgur.com/…png">
                            <?= field_error($nsOld['errors'], 'image_url') ?>
                        </label>
                        <button class="btn btn-primary btn-small" type="submit">Créer le stand</button>
                        <p class="g-hint">Il apparaît tout de suite dans les tuiles. Pour le renommer, changer sa photo ou le supprimer : <a href="<?= e(url('reglages/garage.php')) ?>">Réglages → Garage</a>.</p>
                    </form>
                </details>
            <?php endif; ?>

            <section class="g-card" aria-labelledby="expected-title">
                <h2 id="expected-title" class="g-title">Attendus sur le créneau</h2>
                <p class="g-hint">Qui devrait être là et n'a pas encore pointé.</p>
                <div data-expected></div>
            </section>
        </aside>
    </div>

    <div class="g-menu" data-menu hidden role="dialog" aria-modal="false" aria-label="Actions"></div>

    <dialog class="g-dialog" data-confirm>
        <form method="dialog">
            <h2 data-confirm-title>Confirmer</h2>
            <p data-confirm-text></p>
            <label class="g-reason" data-confirm-reason hidden>Motif (obligatoire)
                <textarea name="reason" rows="2" maxlength="500"></textarea>
            </label>
            <p class="field-error" data-confirm-error hidden></p>
            <div class="actions">
                <button class="btn" value="cancel" type="submit">Annuler</button>
                <button class="btn btn-danger" value="ok" type="submit" data-confirm-ok>Confirmer</button>
            </div>
        </form>
    </dialog>

    <div class="g-toast" data-toast hidden role="status" aria-live="polite">
        <span data-toast-text></span>
        <button type="button" class="g-toast-undo" data-toast-undo hidden>Annuler</button>
    </div>
</main>
<script src="<?= e(asset_url('assets/js/garage.js')) ?>" defer></script>
<?php

// =============================================================================
// Panneau latéral : pointages et corrections d'une personne
// =============================================================================
if ($drawerPerson !== null) {
    $cid      = (int) $drawerPerson['id'];
    $name     = Garage::fullName($drawerPerson);
    $openRow  = Garage::openShiftOf($cid);
    $history  = Garage::history($cid);
    $deleted  = Garage::history($cid, true);
    $zones    = Garage::zones();
    $old      = take_old();
    $oldIn    = $old['input'];
    $action   = url('garage/corrections.php');
    $close    = url('');
    $nowLocal = date('Y-m-d\TH:i');
    $week     = Garage::workedSeconds([$cid], (int) strtotime(Garage::weekStart()), time())[$cid] ?? 0;
    $local    = fn (?string $dt) => $dt ? date('Y-m-d\TH:i', strtotime($dt)) : '';
    $reasonOf = fn (string $act, int $sid = 0) => ($oldIn['action'] ?? '') === $act && (int) ($oldIn['shift_id'] ?? 0) === $sid ? (string) ($oldIn['reason'] ?? '') : '';
    $endLabels = ['manual' => '', 'pause_timeout' => 'fin auto (pause)', 'forced' => 'terminé par un gradé', 'correction' => 'ajouté à la main'];

    $subtitle = grade_chip($drawerPerson['grade_name'], $drawerPerson['grade_color'])
        . ' · ' . ($openRow ? 'en service depuis ' . e(substr((string) $openRow['started_at'], 11, 5)) : 'hors service')
        . ' · cette semaine : <strong>' . e(fmt_minutes(intdiv($week, 60))) . '</strong>';

    drawer_start('Pointages de ' . $name, $close, $subtitle);

    foreach ($drawerFlashes as $f) {
        echo render_flash($f);
    }
    ?>
    <p class="hint">Chaque correction demande un motif et apparaît dans le journal d'activité. Les pauses ne comptent pas dans les heures.</p>

    <?php if ($openRow): ?>
        <form class="form g-form" method="post" action="<?= e($action) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="end">
            <input type="hidden" name="character_id" value="<?= $cid ?>">
            <h3>Terminer le service</h3>
            <label>Heure de fin
                <input type="datetime-local" name="ended_at" value="<?= e($nowLocal) ?>" max="<?= e($nowLocal) ?>" min="<?= e($local($openRow['started_at'])) ?>" required>
            </label>
            <label>Motif
                <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('end')) ?>" placeholder="ex. a oublié de pointer en partant">
            </label>
            <button class="btn btn-danger" type="submit">Terminer le service</button>
        </form>
    <?php else: ?>
        <form class="form g-form" method="post" action="<?= e($action) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="start">
            <input type="hidden" name="character_id" value="<?= $cid ?>">
            <h3>Lancer le service</h3>
            <div class="grid-2">
                <label>Heure de début
                    <input type="datetime-local" name="started_at" value="<?= e($nowLocal) ?>" max="<?= e($nowLocal) ?>" required>
                </label>
                <label>Zone
                    <select name="zone_id">
                        <option value="0">Zone d'arrivée habituelle</option>
                        <?php foreach ($zones as $z): ?><option value="<?= (int) $z['id'] ?>"><?= e($z['name']) ?></option><?php endforeach; ?>
                    </select>
                </label>
            </div>
            <label>Motif
                <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('start')) ?>" placeholder="ex. a pris son service sans pointer">
            </label>
            <button class="btn btn-primary" type="submit">Lancer le service</button>
        </form>
    <?php endif; ?>

    <details class="g-form g-details"<?= ($oldIn['action'] ?? '') === 'add' ? ' open' : '' ?>>
        <summary><strong>Ajouter un pointage oublié</strong></summary>
        <form class="form" method="post" action="<?= e($action) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <input type="hidden" name="character_id" value="<?= $cid ?>">
            <div class="grid-2">
                <label>Début
                    <input type="datetime-local" name="started_at" max="<?= e($nowLocal) ?>" required value="<?= e(($oldIn['action'] ?? '') === 'add' ? (string) ($oldIn['started_at'] ?? '') : '') ?>">
                </label>
                <label>Fin
                    <input type="datetime-local" name="ended_at" max="<?= e($nowLocal) ?>" required value="<?= e(($oldIn['action'] ?? '') === 'add' ? (string) ($oldIn['ended_at'] ?? '') : '') ?>">
                </label>
            </div>
            <label>Zone
                <select name="zone_id">
                    <option value="0">—</option>
                    <?php foreach ($zones as $z): ?><option value="<?= (int) $z['id'] ?>"><?= e($z['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label>Motif
                <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('add')) ?>">
            </label>
            <button class="btn btn-primary" type="submit">Ajouter le pointage</button>
        </form>
    </details>

    <h3 class="section-title">Pointages des <?= Garage::HISTORY_DAYS ?> derniers jours</h3>
    <?php if ($history === []): ?>
        <p class="hint">Aucun pointage.</p>
    <?php endif; ?>
    <ul class="g-history">
        <?php foreach ($history as $s): ?>
            <?php
            $sid     = (int) $s['id'];
            $isOpen  = $s['ended_at'] === null;
            $endNote = $isOpen ? '' : ($endLabels[$s['end_reason'] ?? ''] ?? '');
            ?>
            <li class="g-shift<?= $isOpen ? ' is-open' : '' ?>">
                <div class="g-shift-head">
                    <strong><?= e(fmt_date($s['started_at'])) ?></strong>
                    <span><?= e(substr((string) $s['started_at'], 11, 5)) ?> → <?= $isOpen ? '<em>en cours</em>' : e(substr((string) $s['ended_at'], 11, 5)) ?></span>
                    <span class="g-shift-dur"><?= e(fmt_minutes(intdiv((int) $s['seconds'], 60))) ?></span>
                </div>
                <div class="g-shift-meta">
                    <?php if ($s['zone_name']): ?><span class="tag"><?= e($s['zone_name']) ?></span><?php endif; ?>
                    <?php if ($endNote !== ''): ?><span class="tag"><?= e($endNote) ?></span><?php endif; ?>
                    <?php if ((int) $s['is_correction'] === 1): ?><span class="tag tag-warn" title="<?= e((string) $s['correction_reason']) ?>">corrigé : <?= e(mb_strimwidth((string) $s['correction_reason'], 0, 60, '…')) ?></span><?php endif; ?>
                    <?php foreach ($s['pauses'] as $p): ?>
                        <span class="hint-inline">pause <?= e(substr((string) $p['started_at'], 11, 5)) ?>–<?= $p['ended_at'] ? e(substr((string) $p['ended_at'], 11, 5)) : 'en cours' ?></span>
                    <?php endforeach; ?>
                </div>
                <?php if ($s['locked']): ?>
                    <p class="hint">Semaine clôturée : ce pointage est figé.</p>
                <?php else: ?>
                    <details class="g-details"<?= (int) ($oldIn['shift_id'] ?? 0) === $sid ? ' open' : '' ?>>
                        <summary>Corriger</summary>
                        <form class="form" method="post" action="<?= e($action) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="edit">
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <input type="hidden" name="shift_id" value="<?= $sid ?>">
                            <div class="grid-2">
                                <label>Début
                                    <input type="datetime-local" name="started_at" value="<?= e($local($s['started_at'])) ?>" max="<?= e($nowLocal) ?>" required>
                                </label>
                                <label>Fin
                                    <input type="datetime-local" name="ended_at" value="<?= e($local($s['ended_at'])) ?>" max="<?= e($nowLocal) ?>"<?= $isOpen ? '' : ' required' ?>>
                                    <?php if ($isOpen): ?><small>Laisse vide : le service reste en cours.</small><?php endif; ?>
                                </label>
                            </div>
                            <label>Motif
                                <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('edit', $sid)) ?>">
                            </label>
                            <button class="btn btn-primary btn-small" type="submit">Enregistrer la correction</button>
                        </form>
                        <form class="form g-delete" method="post" action="<?= e($action) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <input type="hidden" name="shift_id" value="<?= $sid ?>">
                            <label>Motif de la suppression
                                <input type="text" name="reason" maxlength="500" required value="<?= e($reasonOf('delete', $sid)) ?>">
                            </label>
                            <button class="btn btn-small btn-ghost-danger" type="submit">Mettre ce pointage à la corbeille</button>
                        </form>
                    </details>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php if ($deleted !== []): ?>
        <details class="trash g-details">
            <summary><strong>Pointages supprimés</strong> <span class="hint-inline"><?= count($deleted) ?></span></summary>
            <ul class="trash-list">
                <?php foreach ($deleted as $s): ?>
                    <li>
                        <span><?= e(fmt_datetime($s['started_at'])) ?> → <?= $s['ended_at'] ? e(substr((string) $s['ended_at'], 11, 5)) : 'en cours' ?>
                            <span class="hint-inline">supprimé le <?= e(fmt_datetime($s['deleted_at'])) ?></span></span>
                        <form method="post" action="<?= e($action) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <input type="hidden" name="shift_id" value="<?= (int) $s['id'] ?>">
                            <button class="btn btn-small" type="submit">Restaurer</button>
                        </form>
                    </li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php endif; ?>
    <?php
    drawer_end();
    echo '<script>document.addEventListener("keydown",function(e){if(e.key==="Escape"&&!document.querySelector("dialog[open]")){location.href=' . json_encode($close) . ';}});document.body.classList.add("has-drawer");</script>';
}

render_footer();
