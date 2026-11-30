<?php
/**
 * Page Équipe (remplace Notion) : tableau des employés et fiche en panneau latéral.
 *
 *   - Tableau filtrable par statut (actif, en attente, parti), pôle, grade,
 *     créneau, avec une recherche. Les inscriptions en attente sont en tête,
 *     avec un badge, pour ceux qui peuvent les valider.
 *   - ?fiche=ID : fiche dans un panneau latéral. Informations, créneaux,
 *     heures de la semaine, historique des primes (team.view_pay_history),
 *     historique des périodes, des grades et des personnages du même compte.
 *   - Actions depuis la fiche : modifier les informations (team.edit, l'employé
 *     pour lui-même), demander / valider / modifier un créneau, changer de grade,
 *     déclarer un départ, annuler un départ, réembaucher, valider une inscription.
 *   - &modifier=1 : ouvre directement le formulaire des informations
 *     (lien du bandeau « Passez votre visite médicale »).
 *
 *   - Discipline (section « Avertissements et félicitations ») : poser un
 *     avertissement (team.warn) ou une félicitation (team.commend), passer un
 *     avertissement en inactif (proposé au bout du délai), proposition de
 *     licenciement à partir du seuil (on peut passer outre), corbeille.
 *     L'employé voit son historique, sans les montants.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require BASE_PATH . '/app/settings_views.php';

$account = Auth::requireAccess();
if (!Team::canOpenPage($account)) {
    render_message('Accès refusé', 'Ton grade ne te permet pas d\'ouvrir la page Équipe.', 403, url(''), 'Retour à l\'accueil');
}

$self    = url('equipe/');
$filters = Team::filtersFrom($_GET);

/** Adresse de la liste (filtres conservés), avec d'éventuels paramètres en plus. */
$listUrl = function (array $extra = []) use ($self, $filters): string {
    $q = Team::filtersQuery($filters);
    $more = http_build_query($extra);
    $all = trim($q . ($q !== '' && $more !== '' ? '&' : '') . $more, '&');
    return $self . ($all !== '' ? '?' . $all : '');
};
$ficheUrl = fn (int $cid, string $anchor = '', array $extra = []) => $listUrl(['fiche' => $cid] + $extra) . ($anchor !== '' ? '#' . $anchor : '');

// -----------------------------------------------------------------------------
// Actions
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Les filtres de la liste reviennent dans un champ caché.
    parse_str((string) ($_POST['back'] ?? ''), $backQuery);
    $filters = Team::filtersFrom(is_array($backQuery) ? $backQuery : []);

    $cid    = (int) ($_POST['character_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $back   = $cid > 0 ? $ficheUrl($cid) : $listUrl();

    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($back);
    }

    try {
        switch ($action) {
            case 'profile':
                $back = $ficheUrl($cid, 'infos', ['modifier' => 1]);
                flash('success', Team::updateProfile($account, $cid, $_POST));
                $back = $ficheUrl($cid, 'infos');
                break;

            case 'avatar':
                $back = $ficheUrl($cid, 'photo');
                $target = Team::visible($cid);
                if ($target['account_id'] === null) {
                    throw new DomainException('Cette fiche n\'est liée à aucun compte Discord.');
                }
                flash('success', Auth::setCustomAvatar($account, (int) $target['account_id'], (string) ($_POST['photo_url'] ?? '')));
                break;

            case 'grade':
                $back = $ficheUrl($cid, 'actions');
                flash('success', Team::changeGrade($account, $cid, (int) ($_POST['grade_id'] ?? 0), (string) ($_POST['grade_reason'] ?? '')));
                break;

            case 'depart':
                $back = $ficheUrl($cid, 'actions');
                flash('success', Team::declareDeparture($account, $cid, $_POST));
                break;

            case 'cancel_departure':
                $back = $ficheUrl($cid, 'actions');
                flash('success', Team::cancelDeparture($account, $cid, (string) ($_POST['cancel_reason'] ?? '')));
                break;

            case 'rehire':
                $back = $ficheUrl($cid, 'actions');
                flash('success', Team::rehire($account, $cid, (int) ($_POST['rehire_grade'] ?? 0), (string) ($_POST['rehire_note'] ?? '')));
                break;

            case 'approve':
            case 'refuse':
                if (!Permissions::can('team.validate_signup')) {
                    throw new DomainException('Ton grade ne te permet pas de traiter les inscriptions.');
                }
                if ($action === 'approve') {
                    $done = Signup::approve($cid, (int) ($_POST['grade_id'] ?? 0), $account);
                    flash('success', 'Dossier de ' . $done['first_name'] . ' ' . $done['last_name'] . ' validé : ' . $done['grade_name'] . '.');
                } else {
                    $done = Signup::refuse($cid, (string) ($_POST['review_note'] ?? ''), $account);
                    flash('success', 'Dossier de ' . $done['first_name'] . ' ' . $done['last_name'] . ' refusé.');
                    $back = $listUrl();
                }
                break;

            case 'link':
                $importedId = (int) ($_POST['imported_id'] ?? 0);
                flash('success', NotionImport::link($account, $cid, $importedId));
                $back = $ficheUrl($importedId);
                break;

            case 'slot_request':
                $back = $ficheUrl($cid, 'creneaux');
                flash('success', Hours::requestChange($account, $_POST));
                break;

            case 'slot_cancel':
                $back = $ficheUrl($cid, 'creneaux');
                flash('success', Hours::cancelRequest($account, (int) ($_POST['request_id'] ?? 0)));
                break;

            case 'slot_approve':
            case 'slot_reject':
                $back = $ficheUrl($cid, 'creneaux');
                flash('success', Hours::reviewRequest($account, (int) ($_POST['request_id'] ?? 0), $action === 'slot_approve', (string) ($_POST['note'] ?? '')));
                break;

            case 'slot_assign':
                $back = $ficheUrl($cid, 'creneaux');
                flash('success', Hours::assignSlots($account, $cid, $_POST));
                break;

            // --- Discipline ---------------------------------------------------
            case 'warn':
                $back = $ficheUrl($cid, 'discipline');
                flash_undo(...Discipline::addWarning($account, $cid, $_POST));
                break;

            case 'warn_inactive':
            case 'warn_active':
                $back = $ficheUrl($cid, 'discipline');
                flash_undo(...Discipline::setWarningStatus($account, (int) ($_POST['item_id'] ?? 0), $action === 'warn_active'));
                break;

            case 'warn_stale':
                $back = $ficheUrl($cid, 'discipline');
                flash_undo(...Discipline::inactivateStale($account, $cid));
                break;

            case 'warn_delete':
                $back = $ficheUrl($cid, 'discipline');
                flash_undo(...Discipline::deleteWarning($account, (int) ($_POST['item_id'] ?? 0)));
                break;

            case 'warn_restore':
                $back = $ficheUrl($cid, 'discipline');
                flash('success', Discipline::restoreWarning($account, (int) ($_POST['item_id'] ?? 0)));
                break;

            case 'dismissal_skip':
                $back = $ficheUrl($cid, 'discipline');
                flash_undo(...Discipline::skipDismissal($account, $cid, (string) ($_POST['skip_note'] ?? '')));
                break;

            case 'commend':
                $back = $ficheUrl($cid, 'discipline');
                flash_undo(...Discipline::addCommendation($account, $cid, $_POST));
                break;

            case 'commend_delete':
                $back = $ficheUrl($cid, 'discipline');
                flash_undo(...Discipline::deleteCommendation($account, (int) ($_POST['item_id'] ?? 0)));
                break;

            case 'commend_restore':
                $back = $ficheUrl($cid, 'discipline');
                flash('success', Discipline::restoreCommendation($account, (int) ($_POST['item_id'] ?? 0)));
                break;

            default:
                throw new DomainException('Action inconnue.');
        }
    } catch (FormError $e) {
        keep_old($_POST, $e->errors);
        flash('error', $e->getMessage() !== '' ? $e->getMessage() : 'Vérifie les champs signalés.');
        redirect($back);
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
        redirect($back);
    }
    redirect($back);
}

// -----------------------------------------------------------------------------
// Données de la liste
// -----------------------------------------------------------------------------
$people     = Team::everyone();
$shown      = Team::filter($people, $filters);
$counts     = Team::statusCounts($people, $filters);
$allSlots   = Hours::allSlots();
$slotLabel  = fn (?int $id) => $id !== null && isset($allSlots[$id]) ? $allSlots[$id]['label'] : '—';
$canSignups = Permissions::can('team.validate_signup');
$myCharacter = Signup::currentCharacter((int) $account['id']);

// Celui qui ne voit que lui-même arrive directement sur sa fiche
// (sauf s'il vient de la fermer : ?liste=1 garde la liste affichée).
$ficheId = isset($_GET['fiche']) ? (int) $_GET['fiche'] : 0;
$onlyMe = count($people) === 1 && Team::isMine(reset($people));
if ($ficheId === 0 && $onlyMe && !isset($_GET['liste'])) {
    $ficheId = (int) array_key_first($people);
}

$fiche      = null;
$ficheError = null;
if ($ficheId > 0) {
    try {
        $fiche = Team::visible($ficheId);
    } catch (DomainException $e) {
        $ficheError = $e->getMessage();
    }
}
// Les messages s'affichent dans le panneau quand il est ouvert.
$drawerFlashes = $fiche !== null ? take_flashes() : [];
if ($ficheError !== null) {
    flash('error', $ficheError);
}

$old    = take_old();
$oldIn  = $old['input'];
$errors = $old['errors'];
/** Valeur d'un champ : saisie gardée après une erreur, sinon valeur actuelle. */
$val = function (string $action, string $field, string $current) use ($oldIn, $fiche): string {
    if (($oldIn['action'] ?? '') === $action && (int) ($oldIn['character_id'] ?? 0) === (int) ($fiche['id'] ?? -1) && array_key_exists($field, $oldIn) && is_string($oldIn[$field])) {
        return $oldIn[$field];
    }
    return $current;
};
$oldFor = fn (string $action) => ($oldIn['action'] ?? '') === $action && (int) ($oldIn['character_id'] ?? 0) === (int) ($fiche['id'] ?? -1);

$filterPoles  = Organization::poles();
$filterGrades = Organization::grades();
$filterSlots  = Hours::slots();
$showFilters  = count($people) > 1;
$backField    = '<input type="hidden" name="back" value="' . e(Team::filtersQuery($filters)) . '">';

/** Pastille de statut. */
function team_status(array $p): string
{
    $cls = match ($p['status']) {
        'pending'  => 'pill-pending',
        'active'   => 'pill-active',
        'dead'     => 'pill-departed pill-dead',
        default    => 'pill-departed',
    };
    $label = Team::STATUS_LABELS[$p['status']] ?? $p['status'];
    if ($p['status'] === 'departed' && $p['departure_reason']) {
        $label = Hours::DEPARTURE_LABELS[$p['departure_reason']] ?? $label;
    }
    return '<span class="pill ' . $cls . '">' . e($label) . '</span>';
}

/** Image (permis, visite médicale) cliquable, ou case vide. */
function team_image(?string $url, string $label, string $emptyText): string
{
    if ($url === null || $url === '') {
        return '<div class="team-img team-img-empty"><span>' . e($label) . '</span><small>' . e($emptyText) . '</small></div>';
    }
    return '<a class="team-img" href="' . e($url) . '" target="_blank" rel="noopener noreferrer" title="Ouvrir : ' . e($label) . '">'
        . '<img src="' . e($url) . '" alt="' . e($label) . '" loading="lazy" referrerpolicy="no-referrer">'
        . '<span>' . e($label) . ' · ouvrir</span></a>';
}

/** Valeur avec bouton « copier ». */
function team_copy(?string $value): string
{
    if ($value === null || $value === '') {
        return '<span class="hint-inline">—</span>';
    }
    return '<span class="copy-value">' . e($value) . '</span> <button class="btn btn-small btn-copy" type="button" data-copy="' . e($value) . '">Copier</button>';
}

/** Sept listes de créneaux (slot[1..7]) + « même créneau tous les jours ». */
function team_slot_selects(array $slots, array $values, string $prefix): void
{
    ?>
    <div class="slot-all">
        <label for="<?= e($prefix) ?>-all">Même créneau tous les jours</label>
        <select id="<?= e($prefix) ?>-all" data-slot-all="<?= e($prefix) ?>">
            <option value="">—</option>
            <?php foreach ($slots as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['label']) ?></option><?php endforeach; ?>
        </select>
    </div>
    <table class="slot-table">
        <tbody>
            <?php foreach (Hours::DAYS as $day => $dayLabel): ?>
                <tr>
                    <th><label for="<?= e($prefix) ?>-<?= $day ?>"><?= e($dayLabel) ?></label></th>
                    <td>
                        <select id="<?= e($prefix) ?>-<?= $day ?>" name="slot[<?= $day ?>]" data-slot-day="<?= e($prefix) ?>" required>
                            <option value="">— Choisir —</option>
                            <?php foreach ($slots as $s): ?>
                                <option value="<?= (int) $s['id'] ?>"<?= (int) ($values[$day] ?? 0) === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php
}

render_header('Équipe', ['theme' => $account['theme']]);
render_topbar($account, 'team');
?>
<main class="page page-wide">
    <div class="section-head">
        <div>
            <h1>Équipe</h1>
            <p class="hint">Clique sur une ligne pour ouvrir la fiche de la personne. Rien n'est supprimé : les départs restent consultables dans « Partis ».</p>
        </div>
        <div class="team-head-links">
            <?php if (Permissions::can('team.validate_slot_change')): ?>
                <?php $nReq = Hours::pendingCount(); ?>
                <a class="btn" href="<?= e(url('equipe/creneaux.php')) ?>">Demandes de créneau<?php if ($nReq > 0): ?> <span class="count"><?= $nReq ?></span><?php endif; ?></a>
            <?php endif; ?>
            <?php if (Permissions::can('team.justify_absence') || ($myCharacter !== null && $myCharacter['status'] === 'active')): ?>
                <?php $nAbs = Hours::pendingAbsenceCount(); ?>
                <a class="btn" href="<?= e(url('equipe/absences.php')) ?>">Absences<?php if ($nAbs > 0): ?> <span class="count"><?= $nAbs ?></span><?php endif; ?></a>
            <?php endif; ?>
            <?php if ($myCharacter !== null && $myCharacter['status'] === 'active'): ?>
                <a class="btn btn-primary" href="<?= e($ficheUrl((int) $myCharacter['id'])) ?>">Ma fiche</a>
            <?php endif; ?>
        </div>
    </div>

    <?php $proposals = Discipline::proposals($account); ?>
    <?php if ($proposals !== []): ?>
        <section class="notice discipline-todo" aria-label="Discipline à traiter">
            <strong>Discipline à traiter</strong>
            <ul>
                <?php foreach ($proposals as $pcid => $prop): ?>
                    <li>
                        <a href="<?= e($ficheUrl((int) $pcid, 'discipline')) ?>"><?= e(Team::fullName($prop['person'])) ?></a>
                        <?php if ($prop['dismissal'] !== null): ?>
                            — <strong><?= (int) $prop['dismissal']['count'] ?> avertissements actifs</strong> : licenciement proposé
                        <?php endif; ?>
                        <?php if ($prop['stale'] > 0): ?>
                            <?= $prop['dismissal'] !== null ? '·' : '—' ?> <?= (int) $prop['stale'] ?> avertissement<?= $prop['stale'] > 1 ? 's' : '' ?> à passer en inactif (plus de <?= e(Discipline::daysText(Discipline::inactiveAfterDays())) ?>)
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <?php if ($showFilters): ?>
        <nav class="team-tabs" aria-label="Statut">
            <?php foreach (Team::STATUS_FILTERS as $key => [$label]): ?>
                <?php if ($key === 'attente' && !$canSignups && $counts['attente'] === 0) { continue; } ?>
                <?php $tmp = ['statut' => $key] + $filters; $q = Team::filtersQuery($tmp); $href = $self . ($q !== '' ? '?' . $q : ''); ?>
                <a href="<?= e($href) ?>"<?= $filters['statut'] === $key ? ' class="active" aria-current="page"' : '' ?>>
                    <?= e($label) ?> <span class="team-tab-count<?= $key === 'attente' && $counts['attente'] > 0 ? ' is-alert' : '' ?>"><?= (int) $counts[$key] ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <form class="form team-filters" method="get" action="<?= e($self) ?>" role="search">
            <?php if ($filters['statut'] !== ''): ?><input type="hidden" name="statut" value="<?= e($filters['statut']) ?>"><?php endif; ?>
            <label>Rechercher
                <input type="search" name="q" value="<?= e($filters['q']) ?>" placeholder="Nom, Discord, téléphone, UUID…" autocomplete="off">
            </label>
            <label>Pôle
                <select name="pole" data-autosubmit-any>
                    <option value="0">Tous</option>
                    <?php foreach ($filterPoles as $po): ?>
                        <option value="<?= (int) $po['id'] ?>"<?= $filters['pole'] === (int) $po['id'] ? ' selected' : '' ?>><?= e($po['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Grade
                <select name="grade" data-autosubmit-any>
                    <option value="0">Tous</option>
                    <?php foreach ($filterGrades as $g): ?>
                        <option value="<?= (int) $g['id'] ?>"<?= $filters['grade'] === (int) $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Créneau
                <select name="creneau" data-autosubmit-any>
                    <option value="0">Tous</option>
                    <?php foreach ($filterSlots as $s): ?>
                        <option value="<?= (int) $s['id'] ?>"<?= $filters['creneau'] === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="team-filter-actions">
                <button class="btn" type="submit">Filtrer</button>
                <?php if ($filters['q'] !== '' || $filters['pole'] || $filters['grade'] || $filters['creneau']): ?>
                    <a class="btn btn-small" href="<?= e($self . ($filters['statut'] !== '' ? '?statut=' . $filters['statut'] : '')) ?>">Effacer</a>
                <?php endif; ?>
            </div>
        </form>
    <?php endif; ?>

    <div class="card card-flush">
        <?php if ($shown === []): ?>
            <p class="team-empty">Personne ne correspond à ces filtres.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table team-table">
                    <thead>
                        <tr>
                            <th>Personne</th>
                            <th>Grade</th>
                            <th class="hide-sm">Pôle</th>
                            <th>Créneau</th>
                            <th class="hide-sm">Arrivée</th>
                            <th class="hide-sm">Téléphone</th>
                            <th>Statut</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($shown as $cid => $p): ?>
                            <?php
                            $href    = $ficheUrl((int) $cid);
                            $uniform = count(array_unique($p['slots'])) <= 1;
                            $isOpen  = $fiche !== null && (int) $fiche['id'] === (int) $cid;
                            ?>
                            <tr class="team-row team-row-<?= e($p['status']) ?><?= $isOpen ? ' is-open' : '' ?>" data-href="<?= e($href) ?>">
                                <td class="wrap">
                                    <a class="team-person" href="<?= e($href) ?>">
                                        <?= avatar_img($p['avatar_url'], 32) ?>
                                        <span>
                                            <strong><?= e(Team::fullName($p)) ?></strong>
                                            <?php if ($p['status'] === 'pending'): ?><span class="badge badge-new">Inscription</span><?php endif; ?>
                                            <?php if ($p['status'] === 'active' && ($p['medical_url'] ?? '') === '' && !Team::isMine($p)): ?><span class="tag tag-warn tag-mini" title="Visite médicale non renseignée">Visite médicale</span><?php endif; ?>
                                            <small><?= $p['account_id'] !== null ? '@' . e($p['discord_username']) : 'pas encore connecté' ?></small>
                                        </span>
                                    </a>
                                </td>
                                <td><?= $p['grade_name'] ? grade_chip($p['grade_name'], $p['grade_color']) : '<span class="hint-inline">à attribuer</span>' ?></td>
                                <td class="hide-sm"><?= $p['pole_name'] ? e($p['pole_name']) : '—' ?></td>
                                <td><?= e($slotLabel($p['main_slot'])) ?><?php if (!$uniform): ?> <span class="hint-inline">(variable)</span><?php endif; ?></td>
                                <td class="hide-sm">
                                    <?php if ($p['status'] === 'pending'): ?>
                                        <span class="hint-inline">déposé le <?= e(fmt_date($p['created_at'])) ?></span>
                                    <?php elseif (in_array($p['status'], ['departed', 'dead'], true)): ?>
                                        <?= e(fmt_date($p['hired_at'])) ?> <span class="hint-inline">→ <?= e(fmt_date($p['left_at'])) ?></span>
                                    <?php else: ?>
                                        <?= e(fmt_date($p['hired_at'])) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="hide-sm"><?= e($p['phone'] ?: '—') ?></td>
                                <td><?= team_status($p) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
    <p class="hint"><?= count($shown) ?> personne<?= count($shown) > 1 ? 's' : '' ?> affichée<?= count($shown) > 1 ? 's' : '' ?>.</p>
</main>
<?php
// =============================================================================
// Fiche
// =============================================================================
if ($fiche !== null) {
    $p        = $fiche;
    $cid      = (int) $p['id'];
    $mine     = Team::isMine($p);
    $status   = $p['status'];
    $closeUrl = $onlyMe ? $listUrl(['liste' => 1]) : $listUrl();
    $canEdit  = Team::allows('team.edit', $p) && !($status === 'pending' && $mine);
    $editOpen = isset($_GET['modifier']) || $oldFor('profile');
    $slots    = Signup::currentSlots($cid);
    $request  = $status === 'active' ? Hours::pendingRequestOf($cid) : null;
    $manage   = $status === 'active' && Hours::canManageSlots($p);
    $age      = Team::age($p['birth_date']);

    $subtitle = ($p['grade_name'] ? grade_chip($p['grade_name'], $p['grade_color']) . ' ' : '') . team_status($p);
    drawer_start(Team::fullName($p), $closeUrl, $subtitle, 'drawer-wide');

    foreach ($drawerFlashes as $f) {
        echo render_flash($f);
    }
    ?>
    <div class="team-id">
        <?= avatar_img($p['avatar_url'], 56) ?>
        <div>
            <?php if ($p['account_id'] !== null): ?>
                <strong><?= e(account_name($p)) ?></strong> <span class="hint-inline">@<?= e($p['discord_username']) ?> · ID Discord <?= e($p['discord_id']) ?></span>
            <?php else: ?>
                <strong>Aucun compte Discord rattaché</strong> <span class="hint-inline">(employé importé, pas encore connecté)</span>
            <?php endif; ?>
            <div class="hint">
                <?php if ($status === 'pending'): ?>
                    Dossier déposé le <?= e(fmt_datetime($p['created_at'])) ?><?= $p['updated_at'] ? ', modifié le ' . e(fmt_datetime($p['updated_at'])) : '' ?>
                <?php elseif ($p['hired_at']): ?>
                    Arrivée le <?= e(fmt_date($p['hired_at'])) ?><?php if ($p['left_at']): ?> · départ le <?= e(fmt_date($p['left_at'])) ?><?php endif; ?>
                    <?php if ($p['pole_name']): ?> · pôle <?= e($p['pole_name']) ?><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($status === 'active' && ($p['medical_url'] ?? '') === ''): ?>
        <div class="notice notice-med">
            <?php if ($mine): ?>
                <strong>Passe ta visite médicale.</strong> Une fois faite, colle ici le lien de l'image (hébergée sur un site d'images, pas sur Discord).
                <?php if ($canEdit && !$editOpen): ?> <a href="<?= e($ficheUrl($cid, 'infos', ['modifier' => 1])) ?>">Ajouter le lien</a><?php endif; ?>
            <?php else: ?>
                <strong>Visite médicale non renseignée.</strong>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($status === 'dead'): ?>
        <div class="notice">Personnage clos (mort RP). Le joueur peut déposer un nouveau dossier avec un autre personnage.</div>
    <?php endif; ?>

    <nav class="team-anchors" aria-label="Sections de la fiche">
        <a href="#infos">Infos</a>
        <?php if ($status !== 'pending'): ?><a href="#creneaux">Créneaux</a><a href="#heures">Heures</a><a href="#discipline">Discipline</a><?php endif; ?>
        <a href="#historique">Historique</a>
        <a href="#actions">Actions</a>
    </nav>

    <!-- ============================== Infos ============================== -->
    <section class="team-section" id="infos">
        <div class="team-section-head">
            <h3>Informations</h3>
            <?php if ($canEdit && !$editOpen): ?><a class="btn btn-small" href="<?= e($ficheUrl($cid, 'infos', ['modifier' => 1])) ?>">Modifier</a><?php endif; ?>
        </div>

        <?php if (!$editOpen): ?>
            <dl class="kv">
                <dt>Grade</dt><dd><?= $p['grade_name'] ? grade_chip($p['grade_name'], $p['grade_color']) : '<span class="hint-inline">à attribuer à la validation</span>' ?></dd>
                <dt>Arrivée</dt><dd><?= $status === 'pending' ? '<span class="hint-inline">pas encore embauché</span>' : e(fmt_date($p['hired_at'])) ?></dd>
                <dt>Téléphone</dt><dd><?= team_copy($p['phone']) ?></dd>
                <dt>Naissance</dt><dd><?= e(fmt_date($p['birth_date'])) ?><?= $age !== null ? ' <span class="hint-inline">(' . $age . ' ans)</span>' : '' ?></dd>
                <dt>UUID</dt><dd><?= team_copy($p['game_uuid']) ?></dd>
                <dt>RIB</dt><dd><?= team_copy($p['rib']) ?></dd>
            </dl>
            <div class="team-images">
                <?= team_image($p['license_url'], 'Permis', 'Non renseigné') ?>
                <?= team_image($p['medical_url'], 'Visite médicale', $status === 'pending' ? 'Après l\'embauche' : 'Non renseignée') ?>
            </div>
            <?php
            $photoAcc = $p['account_id'] !== null ? Database::fetch('SELECT avatar_url, discord_avatar_url, custom_avatar_url FROM accounts WHERE id = ?', [(int) $p['account_id']]) : null;
            $canPhoto = $photoAcc !== null && ($mine || (int) $account['is_superadmin'] === 1);
            ?>
            <?php if ($canPhoto): ?>
                <details class="g-form g-details" id="photo"<?= $oldFor('avatar') || isset($errors['photo_url']) ? ' open' : '' ?>>
                    <summary><?= avatar_img((string) $photoAcc['avatar_url'], 28) ?> <strong>Photo de profil</strong> <span class="hint-inline"><?= ($photoAcc['custom_avatar_url'] ?? '') !== '' ? 'personnalisée' : 'photo Discord' ?></span></summary>
                    <form class="form" method="post" action="<?= e($self) ?>" novalidate>
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="avatar">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <label<?= error_class($errors, 'photo_url') ?>>Lien de l'image
                            <input type="url" name="photo_url" maxlength="500" value="<?= e($val('avatar', 'photo_url', (string) ($photoAcc['custom_avatar_url'] ?? ''))) ?>" placeholder="vide = photo Discord">
                            <small>Lien https vers une image (pas Discord : ses liens expirent). Laisse vide pour reprendre ta photo Discord, mise à jour à chaque connexion.</small>
                            <?= field_error($errors, 'photo_url') ?>
                        </label>
                        <button class="btn btn-primary btn-small" type="submit">Enregistrer la photo</button>
                    </form>
                </details>
            <?php endif; ?>
        <?php else: ?>
            <form class="form" method="post" action="<?= e($self) ?>" novalidate>
                <?= csrf_field() ?><?= $backField ?>
                <input type="hidden" name="action" value="profile">
                <input type="hidden" name="character_id" value="<?= $cid ?>">
                <div class="grid-2">
                    <?php foreach (['first_name' => 'Prénom', 'last_name' => 'Nom'] as $f => $label): ?>
                        <label<?= error_class($errors, $f) ?>><?= e($label) ?>
                            <input type="text" name="<?= $f ?>" maxlength="64" required value="<?= e($val('profile', $f, (string) $p[$f])) ?>">
                            <?= field_error($errors, $f) ?>
                        </label>
                    <?php endforeach; ?>
                    <label<?= error_class($errors, 'phone') ?>>Téléphone
                        <input type="tel" name="phone" maxlength="32" required value="<?= e($val('profile', 'phone', (string) $p['phone'])) ?>">
                        <?= field_error($errors, 'phone') ?>
                    </label>
                    <label<?= error_class($errors, 'birth_date') ?>>Date de naissance
                        <input type="date" name="birth_date" required value="<?= e($val('profile', 'birth_date', (string) $p['birth_date'])) ?>">
                        <?= field_error($errors, 'birth_date') ?>
                    </label>
                    <label<?= error_class($errors, 'game_uuid') ?>>UUID
                        <input type="text" name="game_uuid" inputmode="numeric" maxlength="20" required value="<?= e($val('profile', 'game_uuid', (string) $p['game_uuid'])) ?>">
                        <small>C'est ton ID Skyfa, visible en bas à droite de ton écran en jeu ou dans le F4. Chiffres uniquement.</small>
                        <?= field_error($errors, 'game_uuid') ?>
                    </label>
                    <label<?= error_class($errors, 'rib') ?>>RIB
                        <input type="text" name="rib" inputmode="numeric" maxlength="64" required value="<?= e($val('profile', 'rib', (string) $p['rib'])) ?>">
                        <small>Chiffres uniquement.</small>
                        <?= field_error($errors, 'rib') ?>
                    </label>
                    <label class="span-2<?= isset($errors['license_url']) ? ' has-error' : '' ?>">Permis (lien de l'image)
                        <input type="url" name="license_url" maxlength="500" required value="<?= e($val('profile', 'license_url', (string) $p['license_url'])) ?>" placeholder="https://i.imgur.com/….png">
                        <small>Lien direct vers l'image (.png, .jpg, .jpeg, .webp ou .gif), hébergée hors de Discord.</small>
                        <?= field_error($errors, 'license_url') ?>
                    </label>
                    <label class="span-2<?= isset($errors['medical_url']) ? ' has-error' : '' ?>">Visite médicale (lien de l'image)
                        <input type="url" name="medical_url" maxlength="500" value="<?= e($val('profile', 'medical_url', (string) $p['medical_url'])) ?>" placeholder="https://i.imgur.com/….png"<?= $mine && ($p['medical_url'] ?? '') === '' ? ' autofocus' : '' ?>>
                        <small>Facultatif à l'inscription, à renseigner après la visite. Même format que le permis.</small>
                        <?= field_error($errors, 'medical_url') ?>
                    </label>
                </div>
                <?php if ($mine): ?><p class="hint">Ton créneau ne se modifie pas ici : fais une demande dans la section Créneaux.</p><?php endif; ?>
                <div class="actions">
                    <button class="btn btn-primary" type="submit">Enregistrer</button>
                    <a class="btn" href="<?= e($ficheUrl($cid, 'infos')) ?>">Annuler</a>
                </div>
            </form>
        <?php endif; ?>

        <?php if ($status === 'pending'): ?>
            <h4 class="team-sub">Créneaux choisis</h4>
            <table class="slot-table slot-table-compact">
                <?php foreach (Hours::DAYS as $day => $dayLabel): ?>
                    <tr><th><?= e($dayLabel) ?></th><td><?= e($slotLabel($slots[$day] ?? null)) ?></td></tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </section>

    <?php if ($status !== 'pending'): ?>
        <!-- ============================ Créneaux ============================= -->
        <?php $subject = (int) ($p['subject_to_slot'] ?? 0) === 1; ?>
        <section class="team-section" id="creneaux">
            <div class="team-section-head"><h3>Créneaux</h3>
                <?php if ($mine && $status === 'active' && $subject): ?><a class="btn btn-small" href="<?= e(url('equipe/absences.php#demande')) ?>">Demander une absence</a><?php endif; ?>
            </div>
            <?php if (!$subject): ?><p class="hint">Grade non soumis au créneau : aucun quota journalier. Les créneaux servent seulement d'indication.</p><?php endif; ?>
            <table class="slot-table">
                <tbody>
                    <?php foreach (Hours::DAYS as $day => $dayLabel): ?>
                        <?php $asked = $request['days'][$day] ?? null; ?>
                        <tr>
                            <th><?= e($dayLabel) ?></th>
                            <td>
                                <?= e($slotLabel($slots[$day] ?? null)) ?>
                                <?php if ($asked !== null && $asked !== ($slots[$day] ?? null)): ?>
                                    <span class="slot-change">→ <?= e($slotLabel($asked)) ?> <span class="tag">demandé</span></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <?php if ($request !== null): ?>
                <div class="slot-pending">
                    <p><strong>Demande de changement en attente</strong> depuis le <?= e(fmt_datetime($request['requested_at'])) ?>. Le créneau actuel reste en vigueur en attendant.</p>
                    <?php if ($request['note']): ?><p class="hint">Message : « <?= e($request['note']) ?> »</p><?php endif; ?>
                    <?php if ($mine): ?>
                        <form method="post" action="<?= e($self) ?>">
                            <?= csrf_field() ?><?= $backField ?>
                            <input type="hidden" name="action" value="slot_cancel">
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                            <button class="btn btn-small" type="submit">Retirer ma demande</button>
                        </form>
                    <?php elseif ($manage): ?>
                        <form class="form inline-form" method="post" action="<?= e($self) ?>">
                            <?= csrf_field() ?><?= $backField ?>
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                            <label>Commentaire (facultatif)
                                <input type="text" name="note" maxlength="500" placeholder="Visible dans le journal">
                            </label>
                            <button class="btn btn-primary" type="submit" name="action" value="slot_approve">Valider le changement</button>
                            <button class="btn" type="submit" name="action" value="slot_reject">Refuser</button>
                        </form>
                        <p class="hint">Validé, il compte à partir de demain : la journée en cours garde l'ancien créneau.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($mine && $status === 'active'): ?>
                <details class="g-details slot-request"<?= $oldFor('slot_request') ? ' open' : '' ?>>
                    <summary><strong><?= $request !== null ? 'Modifier ma demande' : 'Demander un changement de créneau' ?></strong></summary>
                    <form class="form" method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="slot_request">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <?php team_slot_selects($filterSlots, $oldFor('slot_request') && is_array($oldIn['slot'] ?? null) ? array_map('intval', $oldIn['slot']) : ($request['days'] ?? $slots), 'req'); ?>
                        <?= $oldFor('slot_request') ? field_error($errors, 'slot') : '' ?>
                        <label>Message pour la direction (facultatif)
                            <input type="text" name="note" maxlength="500" value="<?= e($val('slot_request', 'note', '')) ?>" placeholder="ex. je travaille le matin en semaine">
                        </label>
                        <button class="btn btn-primary" type="submit">Envoyer la demande</button>
                    </form>
                </details>
            <?php endif; ?>

            <?php if ($manage && !$mine): ?>
                <details class="g-details slot-request"<?= $oldFor('slot_assign') ? ' open' : '' ?>>
                    <summary><strong>Modifier directement ses créneaux</strong></summary>
                    <form class="form" method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="slot_assign">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <?php team_slot_selects($filterSlots, $oldFor('slot_assign') && is_array($oldIn['slot'] ?? null) ? array_map('intval', $oldIn['slot']) : $slots, 'asg'); ?>
                        <?= $oldFor('slot_assign') ? field_error($errors, 'slot') : '' ?>
                        <label<?= $oldFor('slot_assign') ? error_class($errors, 'reason') : '' ?>>Motif
                            <input type="text" name="reason" maxlength="500" required value="<?= e($val('slot_assign', 'reason', '')) ?>" placeholder="ex. demandé en réunion">
                            <?= $oldFor('slot_assign') ? field_error($errors, 'reason') : '' ?>
                        </label>
                        <p class="hint">Sans demande, motif obligatoire, tracé dans le journal. Compte à partir de demain pour la journée en cours.</p>
                        <button class="btn btn-primary" type="submit">Enregistrer les créneaux</button>
                    </form>
                </details>
            <?php endif; ?>
        </section>

        <!-- ============================== Heures ============================= -->
        <?php $week = Team::weekHours($p); ?>
        <section class="team-section" id="heures">
            <div class="team-section-head">
                <h3>Heures de la semaine</h3>
                <?php if (Permissions::can('hours.view') && $week !== null): ?><a class="btn btn-small" href="<?= e(url('heures/')) ?>">Tableau des heures</a><?php endif; ?>
            </div>
            <?php if ($week === null): ?>
                <p class="hint">Les heures ne sont pas visibles avec ton grade.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table hours-table team-week">
                        <thead>
                            <tr>
                                <?php foreach ($week['cells'] as $hc): ?>
                                    <th><?= e(Hours::DAYS_SHORT[$hc['weekday']]) ?> <span class="hint-inline"><?= e(date('d/m', strtotime($hc['day'] . ' 12:00:00'))) ?></span></th>
                                <?php endforeach; ?>
                                <th class="num">Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <?php foreach ($week['cells'] as $wd => $c): ?>
                                    <?php
                                    $st = $c['status'];
                                    $title = Hours::STATUS_LABELS[$st] ?? '';
                                    if ($st === 'departed') {
                                        $main = Hours::DEPARTURE_LABELS[$c['departure'] ?? ''] ?? 'Parti';
                                    } elseif ($st === 'not_subject' || $st === 'none') {
                                        $main = $c['total'] > 0 ? fmt_minutes($c['total']) : '—';
                                    } elseif ($st === 'justified' && $c['inSlot'] === 0) {
                                        $main = 'Absence';
                                    } else {
                                        $main = $c['inSlot'] > 0 ? fmt_minutes($c['inSlot']) : ($st === 'future' ? '' : '0');
                                    }
                                    $sym = ['met' => '✓', 'missed' => '✗', 'justified' => 'J'][$st] ?? '';
                                    $href = Permissions::can('hours.view') ? url('heures/?semaine=' . $c['day'] . '&case=' . $cid . '&jour=' . $c['day']) : '#heures';
                                    ?>
                                    <td class="hc hc-<?= e($st) ?><?= $c['today'] ? ' is-today' : '' ?>">
                                        <a href="<?= e($href) ?>" title="<?= e($title . ($c['slot'] !== null ? ' · créneau ' . $slotLabel($c['slot']) : '')) ?>">
                                            <span class="hc-main"><?= e($main) ?></span>
                                            <?php if (!in_array($st, ['departed', 'not_subject', 'none'], true) && $c['total'] > $c['inSlot']): ?><span class="hc-sub"><?= e(fmt_minutes($c['total'])) ?> au total</span><?php endif; ?>
                                            <?php if ($sym !== ''): ?><span class="hc-sym" aria-hidden="true"><?= $sym ?></span><?php endif; ?>
                                            <?php if ($c['live']): ?><span class="hc-live" aria-hidden="true"></span><?php endif; ?>
                                            <span class="sr-only"><?= e($title) ?></span>
                                        </a>
                                    </td>
                                <?php endforeach; ?>
                                <td class="num"><strong><?= e(fmt_minutes($week['total'])) ?></strong><span class="hc-sub"><?= $week['met'] ?> ✓<?= $week['missed'] > 0 ? ' · ' . $week['missed'] . ' ✗' : '' ?></span></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="hint">
                    Semaine de compta du <?= e(fmt_date($week['period']['first'])) ?> au <?= e(fmt_date($week['period']['last'])) ?>. Dans la case : temps fait dans le créneau du jour (<?= e(fmt_minutes((int) $week['period']['quota'])) ?> pour valider le quota).
                    <?php if ($status === 'active'): ?>Depuis le début de la semaine de compta : <strong><?= e(fmt_minutes(Team::minutesSinceWeekStart($cid))) ?></strong>.<?php endif; ?>
                </p>
            <?php endif; ?>

            <?php if (Team::allows('team.view_pay_history', $p)): ?>
                <?php $pays = Team::payHistory($cid); ?>
                <h4 class="team-sub">Historique des primes</h4>
                <?php if ($pays === []): ?>
                    <p class="hint">Aucune semaine enregistrée par la compta pour l'instant.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th>Semaine</th><th>Grade</th><th class="num">Heures</th><th class="num">Calculé</th><th class="num">Versé</th></tr></thead>
                            <tbody>
                                <?php foreach ($pays as $w): ?>
                                    <tr>
                                        <td><?= e(fmt_date($w['starts_at'])) ?> → <?= e(fmt_date($w['cut_at'])) ?><?= $w['week_status'] !== 'closed' ? ' <span class="tag">en cours</span>' : '' ?></td>
                                        <td><?= e($w['grade_name'] ?? '—') ?></td>
                                        <td class="num"><?= e(fmt_minutes((int) $w['minutes_worked'])) ?></td>
                                        <td class="num"><?= e(fmt_amount($w['forced_amount'] !== null ? (int) $w['forced_amount'] : (int) $w['calculated_amount'])) ?></td>
                                        <td class="num"><strong><?= e(fmt_amount((int) $w['paid_amount'])) ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <!-- ===================== Avertissements et félicitations ============= -->
    <?php if ($status !== 'pending'): ?>
        <?php require BASE_PATH . '/equipe/_discipline.php'; ?>
    <?php endif; ?>

    <!-- ============================ Historique =========================== -->
    <?php
    $periods = Team::periods($cid);
    $gradesH = Team::gradeHistory($cid);
    $others  = $p['account_id'] !== null ? Signup::previousCharacters((int) $p['account_id'], $cid) : [];
    ?>
    <section class="team-section" id="historique">
        <div class="team-section-head"><h3>Historique</h3></div>

        <?php if ($others !== []): ?>
            <div class="notice">
                <strong>Même compte Discord : <?= count($others) ?> autre<?= count($others) > 1 ? 's' : '' ?> personnage<?= count($others) > 1 ? 's' : '' ?></strong>
                <ul>
                    <?php foreach ($others as $o): ?>
                        <?php $oFiche = Team::find((int) $o['id']); $oLink = $oFiche !== null && Team::canSee($oFiche); ?>
                        <li>
                            <?php if ($oLink): ?><a href="<?= e($ficheUrl((int) $o['id'])) ?>"><?= e($o['first_name'] . ' ' . $o['last_name']) ?></a><?php else: ?><?= e($o['first_name'] . ' ' . $o['last_name']) ?><?php endif; ?>
                            — <?= e(Team::STATUS_LABELS[$o['status']] ?? $o['status']) ?>
                            <?php if ($o['grade_name']): ?>· <?= e($o['grade_name']) ?><?php endif; ?>
                            <?php if ($o['hired_at']): ?>· arrivé le <?= e(fmt_date($o['hired_at'])) ?><?php endif; ?>
                            <?php if ($o['left_at']): ?>· parti le <?= e(fmt_date($o['left_at'])) ?><?= $o['departure_reason'] ? ' (' . e(Team::DEPARTURE_WORDS[$o['departure_reason']] ?? $o['departure_reason']) . ')' : '' ?><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <h4 class="team-sub">Périodes d'embauche</h4>
        <?php if ($periods === []): ?>
            <p class="hint"><?= $status === 'pending' ? 'Pas encore embauché.' : 'Aucune période enregistrée.' ?></p>
        <?php else: ?>
            <ul class="team-timeline">
                <?php foreach ($periods as $i => $per): ?>
                    <li class="<?= $per['left_at'] === null ? 'is-current' : '' ?>">
                        <strong><?= e(fmt_date($per['hired_at'])) ?> → <?= $per['left_at'] ? e(fmt_date($per['left_at'])) : 'en cours' ?></strong>
                        <?php if ($per['left_at'] === null && $i === 0): ?><span class="tag">période en cours</span><?php endif; ?>
                        <?php if ($per['departure_reason']): ?>
                            <span class="pill pill-departed"><?= e(Team::DEPARTURE_LABELS[$per['departure_reason']] ?? $per['departure_reason']) ?></span>
                        <?php endif; ?>
                        <div class="hint">
                            <?= $per['hired_by_name'] ? 'Embauché par ' . e($per['hired_by_name']) : 'Embauche' ?>
                            <?php if ($per['left_at']): ?>
                                · départ déclaré par <?= e($per['departed_by_name'] ?? '—') ?>
                                · salaire de la semaine <?= (int) $per['pay_last_week'] === 1 ? 'versé' : 'annulé' ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($per['departure_note']): ?><div class="hint">« <?= e($per['departure_note']) ?> »</div><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($gradesH !== []): ?>
            <h4 class="team-sub">Grades</h4>
            <ul class="team-timeline">
                <?php foreach ($gradesH as $h): ?>
                    <li class="<?= $h['ends_at'] === null ? 'is-current' : '' ?>">
                        <?= grade_chip((string) ($h['grade_name'] ?? '?'), $h['grade_color']) ?>
                        <span class="hint-inline">du <?= e(fmt_date($h['starts_at'])) ?><?= $h['ends_at'] ? ' au ' . e(fmt_date($h['ends_at'])) : ' à aujourd\'hui' ?><?= $h['changed_by_name'] ? ' · par ' . e($h['changed_by_name']) : '' ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <!-- ============================== Actions ============================ -->
    <section class="team-section" id="actions">
        <div class="team-section-head"><h3>Actions</h3></div>
        <?php $anyAction = false; ?>

        <?php if ($status === 'pending'): ?>
            <?php
            $assignable = Signup::assignableGrades($account);
            $default = $assignable === [] ? null : (int) end($assignable)['id'];
            ?>
            <?php if (!$canSignups): ?>
            <?php elseif ($mine && (int) $account['is_superadmin'] !== 1): ?>
                <?php $anyAction = true; ?>
                <p class="hint">C'est ton propre dossier : un autre gradé doit le traiter.</p>
            <?php elseif ($assignable === []): ?>
                <?php $anyAction = true; ?>
                <p class="hint">Aucun grade attribuable : vérifie les grades dans les réglages.</p>
            <?php else: ?>
                <?php $anyAction = true; ?>
                <?= render_import_link($p, $self, $backField) ?>
                <div class="team-action">
                    <h4>Valider l'inscription</h4>
                    <form class="form inline-form" method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="approve">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <label>Grade attribué
                            <select name="grade_id" required>
                                <?php foreach ($assignable as $g): ?>
                                    <option value="<?= (int) $g['id'] ?>"<?= (int) $g['id'] === $default ? ' selected' : '' ?>><?= e($g['name']) ?><?= $g['pole_name'] ? ' · ' . e($g['pole_name']) : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button class="btn btn-primary" type="submit">Valider</button>
                    </form>
                </div>
                <details class="team-action refuse">
                    <summary class="btn">Refuser le dossier…</summary>
                    <form class="form" method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="refuse">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <label>Motif (facultatif, visible par le joueur)
                            <textarea name="review_note" rows="3" maxlength="500" placeholder="Ex. : le lien du permis ne fonctionne pas, UUID incorrect…"></textarea>
                        </label>
                        <button class="btn btn-danger" type="submit">Confirmer le refus</button>
                    </form>
                </details>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($status === 'active'): ?>
            <?php $choices = Team::gradeChoices($account, $p); ?>
            <?php if ($choices !== []): ?>
                <?php $anyAction = true; ?>
                <div class="team-action">
                    <h4>Changer de grade</h4>
                    <form class="form inline-form" method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="grade">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <label>Nouveau grade
                            <select name="grade_id" required>
                                <?php foreach ($choices as $g): ?>
                                    <option value="<?= (int) $g['id'] ?>"<?= (int) $g['id'] === (int) $p['grade_id'] ? ' selected' : '' ?>><?= e($g['name']) ?><?= $g['pole_name'] ? ' · ' . e($g['pole_name']) : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Commentaire (facultatif)
                            <input type="text" name="grade_reason" maxlength="500" placeholder="ex. promotion du mois">
                        </label>
                        <button class="btn btn-primary" type="submit">Changer</button>
                    </form>
                </div>
            <?php endif; ?>

            <?php if (Team::canDepart($account, $p)): ?>
                <?php
                $anyAction = true;
                $depSuggested = ($_GET['motif'] ?? '') === 'licenciement';
                $depOpen = $oldFor('depart') || $depSuggested;
                $depReason = $val('depart', 'departure_reason', $depSuggested ? 'fired' : '');
                $payChecked = $depOpen ? !empty($oldIn['pay_last_week']) : Team::defaultPay($depReason !== '' ? $depReason : 'fired');
                ?>
                <details class="team-action team-danger" id="depart"<?= $depOpen ? ' open' : '' ?>>
                    <summary class="btn btn-danger-outline">Déclarer un départ…</summary>
                    <form class="form" method="post" action="<?= e($self) ?>" novalidate data-departure-form
                          data-pay-fired="<?= Team::defaultPay('fired') ? '1' : '0' ?>" data-pay-resigned="<?= Team::defaultPay('resigned') ? '1' : '0' ?>">
                        <?= csrf_field() ?><?= $backField ?>
                        <input type="hidden" name="action" value="depart">
                        <input type="hidden" name="character_id" value="<?= $cid ?>">
                        <fieldset class="team-choices<?= $depOpen && isset($errors['departure_reason']) ? ' has-error' : '' ?>">
                            <legend>Motif</legend>
                            <?php foreach (Team::DEPARTURE_LABELS as $key => $label): ?>
                                <label class="check">
                                    <input type="radio" name="departure_reason" value="<?= e($key) ?>"<?= $depReason === $key ? ' checked' : '' ?> required>
                                    <span><?= e($label) ?><small><?= $key === 'dead' ? 'Personnage clos définitivement, salaire de la semaine toujours annulé. Le joueur pourra déposer un nouveau dossier.' : 'Le personnage pourra être réembauché.' ?></small></span>
                                </label>
                            <?php endforeach; ?>
                            <?= $depOpen ? field_error($errors, 'departure_reason') : '' ?>
                        </fieldset>
                        <div class="grid-2">
                            <label<?= $depOpen ? error_class($errors, 'left_at') : '' ?>>Date et heure du départ
                                <input type="datetime-local" name="left_at" value="<?= e($val('depart', 'left_at', '')) ?>">
                                <small>Vide = maintenant. Un service en cours est terminé à cette heure.</small>
                                <?= $depOpen ? field_error($errors, 'left_at') : '' ?>
                            </label>
                            <label<?= $depOpen ? error_class($errors, 'departure_note') : '' ?>>Précisions (facultatif)
                                <input type="text" name="departure_note" maxlength="500" value="<?= e($val('depart', 'departure_note', '')) ?>" placeholder="ex. absences répétées">
                                <?= $depOpen ? field_error($errors, 'departure_note') : '' ?>
                            </label>
                        </div>
                        <label class="check">
                            <input type="checkbox" name="pay_last_week" value="1"<?= $payChecked && $depReason !== 'dead' ? ' checked' : '' ?><?= $depReason === 'dead' ? ' disabled' : '' ?> data-pay-box>
                            <span>Verser le salaire de la semaine<small>Valeur par défaut des Réglages selon le motif, modifiable ici au cas par cas.</small></span>
                        </label>
                        <label class="check<?= $depOpen && isset($errors['confirm']) ? ' has-error' : '' ?>">
                            <input type="checkbox" name="confirm" value="1" required>
                            <span>Je confirme le départ de <?= e(Team::fullName($p)) ?><small>Son accès au site sera désactivé. Rien n'est supprimé, et le départ reste annulable.</small></span>
                        </label>
                        <?= $depOpen ? field_error($errors, 'confirm') : '' ?>
                        <div class="actions">
                            <button class="btn btn-danger" type="submit">Enregistrer le départ</button>
                        </div>
                    </form>
                </details>
            <?php elseif ($mine): ?>
                <?php $anyAction = true; ?>
                <p class="hint">Pour une démission, préviens la direction : c'est elle qui l'enregistre.</p>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (in_array($status, ['departed', 'dead'], true)): ?>
            <?php
            $blocker   = Team::reinstateBlocker($p);
            $canCancel = Team::canCancelDeparture($account, $p);
            $canRehire = Team::canRehire($account, $p);
            ?>
            <?php if (($canCancel || $canRehire) && $blocker !== null): ?>
                <?php $anyAction = true; ?>
                <div class="notice"><?= e($blocker) ?></div>
            <?php elseif ($canCancel || $canRehire): ?>
                <?php $anyAction = true; ?>
                <?php if ($canRehire): ?>
                    <?php $rehireGrades = Signup::assignableGrades($account); $rOpen = $oldFor('rehire'); ?>
                    <div class="team-action">
                        <h4>Réembaucher</h4>
                        <p class="hint">Une nouvelle période d'embauche commence aujourd'hui : c'est la date d'arrivée affichée. Les périodes, heures et primes précédentes restent.</p>
                        <form class="form inline-form" method="post" action="<?= e($self) ?>">
                            <?= csrf_field() ?><?= $backField ?>
                            <input type="hidden" name="action" value="rehire">
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <label<?= $rOpen ? error_class($errors, 'rehire_grade') : '' ?>>Grade
                                <select name="rehire_grade" required>
                                    <?php $sel = (int) $val('rehire', 'rehire_grade', (string) ($p['grade_id'] ?? 0)); ?>
                                    <?php foreach ($rehireGrades as $g): ?>
                                        <option value="<?= (int) $g['id'] ?>"<?= (int) $g['id'] === $sel ? ' selected' : '' ?>><?= e($g['name']) ?><?= $g['pole_name'] ? ' · ' . e($g['pole_name']) : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?= $rOpen ? field_error($errors, 'rehire_grade') : '' ?>
                            </label>
                            <label<?= $rOpen ? error_class($errors, 'rehire_note') : '' ?>>Commentaire (facultatif)
                                <input type="text" name="rehire_note" maxlength="500" value="<?= e($val('rehire', 'rehire_note', '')) ?>">
                            </label>
                            <button class="btn btn-primary" type="submit">Réembaucher</button>
                        </form>
                    </div>
                <?php endif; ?>
                <?php if ($canCancel): ?>
                    <?php $cOpen = $oldFor('cancel_departure'); ?>
                    <details class="team-action"<?= $cOpen ? ' open' : '' ?>>
                        <summary class="btn">Annuler le départ (erreur de saisie)…</summary>
                        <p class="hint">Le départ du <?= e(fmt_date($p['left_at'])) ?> est effacé : la période d'embauche du <?= e(fmt_date($p['hired_at'])) ?> reprend, avec le grade <?= e($p['grade_name'] ?? '—') ?>. Le service terminé au départ n'est pas rouvert.</p>
                        <form class="form" method="post" action="<?= e($self) ?>">
                            <?= csrf_field() ?><?= $backField ?>
                            <input type="hidden" name="action" value="cancel_departure">
                            <input type="hidden" name="character_id" value="<?= $cid ?>">
                            <label<?= $cOpen ? error_class($errors, 'cancel_reason') : '' ?>>Motif
                                <input type="text" name="cancel_reason" maxlength="500" required value="<?= e($val('cancel_departure', 'cancel_reason', '')) ?>" placeholder="ex. mauvais employé sélectionné">
                                <?= $cOpen ? field_error($errors, 'cancel_reason') : '' ?>
                            </label>
                            <button class="btn btn-primary" type="submit">Annuler le départ</button>
                        </form>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <?php if (!$anyAction): ?>
            <p class="hint">Aucune action possible sur cette fiche avec ton grade.</p>
        <?php endif; ?>
    </section>
    <?php
    drawer_end();
}
?>
<script src="<?= e(asset_url('assets/js/equipe.js')) ?>" defer></script>
<?php
render_footer();
