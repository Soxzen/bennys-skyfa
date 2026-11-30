<?php
/**
 * Créneaux horaires des employés.
 *
 *   - « Mes créneaux » : l'employé voit son créneau de chaque jour et demande
 *     un changement. L'ancien créneau reste en vigueur jusqu'à la validation.
 *   - « Demandes en attente » (team.validate_slot_change, avec portée) :
 *     valider ou refuser, avec un commentaire facultatif.
 *   - « Modifier les créneaux d'un employé » (même permission) : attribution
 *     directe par un gradé, motif obligatoire.
 * Tout est tracé dans le journal d'activité.
 *
 * Les mêmes actions existent dans la fiche employé (page Équipe). Cette page
 * reste la vue « toutes les demandes » pour les traiter à la suite.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$account     = Auth::requireAccess();
$mine        = Signup::currentCharacter((int) $account['id']);
$mine        = $mine !== null && $mine['status'] === 'active' ? $mine : null;
$canValidate = Permissions::can('team.validate_slot_change');
if ($mine === null && !$canValidate) {
    render_message('Accès refusé', 'Cette page concerne les employés embauchés.', 403, url(''), 'Retour à l\'accueil');
}

$self = url('equipe/creneaux.php');

// -----------------------------------------------------------------------------
// Actions
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('error', 'Le formulaire a expiré. Recommence.');
        redirect($self);
    }
    $action = (string) ($_POST['action'] ?? '');
    $back = $self;
    try {
        switch ($action) {
            case 'request':
                $back = $self . '#demande';
                flash('success', Hours::requestChange($account, $_POST));
                break;
            case 'cancel':
                flash('success', Hours::cancelRequest($account, (int) ($_POST['request_id'] ?? 0)));
                break;
            case 'approve':
            case 'reject':
                $back = $self . '#demandes';
                flash('success', Hours::reviewRequest($account, (int) ($_POST['request_id'] ?? 0), $action === 'approve', (string) ($_POST['note'] ?? '')));
                break;
            case 'assign':
                $cid = (int) ($_POST['character_id'] ?? 0);
                $back = $self . '?employe=' . $cid;
                flash('success', Hours::assignSlots($account, $cid, $_POST));
                break;
            default:
                throw new DomainException('Action inconnue.');
        }
    } catch (FormError $e) {
        keep_old($_POST, $e->errors);
        flash('error', $e->getMessage());
        redirect($back);
    } catch (DomainException $e) {
        flash('error', $e->getMessage());
        redirect($back);
    }
    redirect($back === $self . '#demande' ? $self : $back);
}

// -----------------------------------------------------------------------------
// Données
// -----------------------------------------------------------------------------
$slots    = Hours::slots();
$all      = Hours::allSlots();
$old      = take_old();
$oldIn    = $old['input'];
$errors   = $old['errors'];
$requests = Hours::pendingRequests();
$label    = fn (?int $id) => $id !== null && isset($all[$id]) ? $all[$id]['label'] : '—';

// Employés dont le compte connecté peut modifier les créneaux.
$manageable = [];
if ($canValidate) {
    foreach (Garage::staff() as $cid => $p) {
        if (Hours::canManageSlots($p)) {
            $manageable[$cid] = $p;
        }
    }
}
$editPerson = isset($_GET['employe']) ? ($manageable[(int) $_GET['employe']] ?? null) : null;

/** Sept listes de créneaux (slot[1..7]) + « même créneau tous les jours ». */
function slot_selects(array $slots, array $values, string $prefix): void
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

$oldDays = function (string $action, array $fallback) use ($oldIn): array {
    if (($oldIn['action'] ?? '') !== $action || !isset($oldIn['slot']) || !is_array($oldIn['slot'])) {
        return $fallback;
    }
    return array_map('intval', $oldIn['slot']);
};

render_header('Créneaux', ['theme' => $account['theme']]);
render_topbar($account, 'team');
?>
<main class="page">
    <div class="section-head">
        <div>
            <h1>Créneaux horaires</h1>
            <p class="hint">Chaque jour, <?= e(fmt_minutes(Hours::quotaMinutes())) ?> de service à faire dans son créneau. Un changement de créneau passe par une validation ; une fois validé, il compte à partir du lendemain.</p>
        </div>
        <?php if (Permissions::can('hours.view')): ?><a class="btn" href="<?= e(url('heures/')) ?>">Tableau des heures</a><?php endif; ?>
    </div>

    <?php if ($mine !== null): ?>
        <?php
        $myCid     = (int) $mine['id'];
        $mySlots   = Signup::currentSlots($myCid);
        $myRequest = Hours::pendingRequestOf($myCid);
        $mySubject = (bool) Database::value('SELECT subject_to_slot FROM grades WHERE id = ?', [(int) $mine['grade_id']]);
        ?>
        <section class="card" id="demande">
            <h2>Mes créneaux</h2>
            <?php if (!$mySubject): ?>
                <p class="hint">Ton grade n'est pas soumis au créneau : tu n'as aucun quota journalier. Tes créneaux servent seulement d'indication.</p>
            <?php endif; ?>
            <table class="slot-table">
                <tbody>
                    <?php foreach (Hours::DAYS as $day => $dayLabel): ?>
                        <?php $asked = $myRequest['days'][$day] ?? null; ?>
                        <tr>
                            <th><?= e($dayLabel) ?></th>
                            <td>
                                <?= e($label($mySlots[$day] ?? null)) ?>
                                <?php if ($asked !== null && $asked !== ($mySlots[$day] ?? null)): ?>
                                    <span class="slot-change">→ <?= e($label($asked)) ?> <span class="tag">demandé</span></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <?php if ($myRequest !== null): ?>
                <div class="slot-pending">
                    <p><strong>Demande en attente</strong> depuis le <?= e(fmt_datetime($myRequest['requested_at'])) ?>. Ton créneau actuel reste en vigueur en attendant.</p>
                    <?php if ($myRequest['note']): ?><p class="hint">Ton message : <?= e($myRequest['note']) ?></p><?php endif; ?>
                    <form method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="cancel">
                        <input type="hidden" name="request_id" value="<?= (int) $myRequest['id'] ?>">
                        <button class="btn btn-small" type="submit">Retirer ma demande</button>
                    </form>
                </div>
            <?php endif; ?>

            <details class="g-details slot-request"<?= ($oldIn['action'] ?? '') === 'request' ? ' open' : '' ?>>
                <summary><strong><?= $myRequest !== null ? 'Modifier ma demande' : 'Demander un changement de créneau' ?></strong></summary>
                <form class="form" method="post" action="<?= e($self) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="request">
                    <?php slot_selects($slots, $oldDays('request', $myRequest['days'] ?? $mySlots), 'req'); ?>
                    <?php if (isset($errors['slot'])): ?><span class="field-error"><?= e($errors['slot']) ?></span><?php endif; ?>
                    <label>Message pour la direction (facultatif)
                        <input type="text" name="note" maxlength="500" value="<?= e(($oldIn['action'] ?? '') === 'request' ? (string) ($oldIn['note'] ?? '') : '') ?>" placeholder="ex. je travaille le matin en semaine">
                    </label>
                    <button class="btn btn-primary" type="submit">Envoyer la demande</button>
                </form>
            </details>
        </section>
    <?php endif; ?>

    <?php if ($canValidate): ?>
        <section id="demandes">
            <h2 class="section-title">Demandes en attente <?php if ($requests !== []): ?><span class="count"><?= count($requests) ?></span><?php endif; ?></h2>
            <?php if ($requests === []): ?>
                <p class="hint">Aucune demande à traiter.</p>
            <?php endif; ?>
            <?php foreach ($requests as $r): ?>
                <?php $own = $mine !== null && (int) $r['character_id'] === (int) $mine['id']; ?>
                <article class="card slot-req">
                    <header class="slot-req-head">
                        <?= avatar_img($r['avatar_url'], 36) ?>
                        <div>
                            <strong><?= e($r['first_name'] . ' ' . $r['last_name']) ?></strong>
                            <?= grade_chip((string) $r['grade_name'], $r['grade_color']) ?>
                            <div class="hint">Demandé le <?= e(fmt_datetime($r['requested_at'])) ?><?= (int) $r['subject_to_slot'] === 1 ? '' : ' · grade non soumis au créneau' ?></div>
                        </div>
                    </header>
                    <?php if ($r['note']): ?><p class="slot-req-note">« <?= e($r['note']) ?> »</p><?php endif; ?>
                    <table class="slot-table slot-diff">
                        <thead><tr><th></th><th>Actuel</th><th>Demandé</th></tr></thead>
                        <tbody>
                            <?php foreach (Hours::DAYS as $day => $dayLabel): ?>
                                <?php $cur = $r['current'][$day] ?? null; $new = $r['days'][$day] ?? null; ?>
                                <tr class="<?= $cur !== $new ? 'is-changed' : '' ?>">
                                    <th><?= e($dayLabel) ?></th>
                                    <td><?= e($label($cur)) ?></td>
                                    <td><?= $cur !== $new ? '<strong>' . e($label($new)) . '</strong>' : '<span class="hint-inline">inchangé</span>' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <form class="form inline-form" method="post" action="<?= e($self) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                        <label>Commentaire (facultatif)
                            <input type="text" name="note" maxlength="500" placeholder="Visible dans le journal">
                        </label>
                        <button class="btn btn-primary" type="submit" name="action" value="approve">Valider</button>
                        <button class="btn" type="submit" name="action" value="reject">Refuser</button>
                    </form>
                    <?php if ($own): ?><p class="hint">C'est ta propre demande.</p><?php endif; ?>
                </article>
            <?php endforeach; ?>
        </section>

        <?php if ($manageable !== []): ?>
            <section class="card">
                <h2>Modifier les créneaux d'un employé</h2>
                <p class="hint">Attribution directe, sans demande. Motif obligatoire, tracé dans le journal.</p>
                <form class="form inline-form" method="get" action="<?= e($self) ?>">
                    <label>Employé
                        <select name="employe" data-autosubmit>
                            <option value="">— Choisir —</option>
                            <?php foreach ($manageable as $cid => $p): ?>
                                <option value="<?= (int) $cid ?>"<?= $editPerson !== null && (int) $editPerson['id'] === (int) $cid ? ' selected' : '' ?>><?= e(Garage::fullName($p) . ' · ' . $p['grade_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <noscript><button class="btn" type="submit">Ouvrir</button></noscript>
                </form>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</main>
<?php
if ($editPerson !== null) {
    $cid     = (int) $editPerson['id'];
    $current = Signup::currentSlots($cid);
    $pending = Hours::pendingRequestOf($cid);
    drawer_start('Créneaux de ' . Garage::fullName($editPerson), $self, grade_chip($editPerson['grade_name'], $editPerson['grade_color']) . ' · actuellement : ' . e(Hours::summary($current) ?: 'aucun'));
    foreach (take_flashes() as $f) {
        echo render_flash($f);
    }
    if ($pending !== null) {
        echo '<p class="flash flash-error">Une demande de changement est en attente (' . e(Hours::summary($pending['days'])) . ') : tu peux aussi la traiter plus haut.</p>';
    }
    ?>
    <form class="form" method="post" action="<?= e($self) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="assign">
        <input type="hidden" name="character_id" value="<?= $cid ?>">
        <?php slot_selects($slots, $oldDays('assign', $current), 'asg'); ?>
        <?php if (isset($errors['slot'])): ?><span class="field-error"><?= e($errors['slot']) ?></span><?php endif; ?>
        <label<?= isset($errors['reason']) ? ' class="has-error"' : '' ?>>Motif
            <input type="text" name="reason" maxlength="500" required value="<?= e(($oldIn['action'] ?? '') === 'assign' ? (string) ($oldIn['reason'] ?? '') : '') ?>" placeholder="ex. demandé en réunion">
            <?php if (isset($errors['reason'])): ?><span class="field-error"><?= e($errors['reason']) ?></span><?php endif; ?>
        </label>
        <p class="hint">Le changement compte à partir de demain pour la journée en cours. L'employé passe automatiquement dans la bonne section du tableau des heures.</p>
        <button class="btn btn-primary" type="submit">Enregistrer les créneaux</button>
    </form>
    <?php
    drawer_end();
}
?>
<script src="<?= e(asset_url('assets/js/heures.js')) ?>" defer></script>
<?php
render_footer();
